<?php
defined( 'ABSPATH' ) || exit;

/**
 * HTTP client for the FileReducer API. The whole wire contract lives here.
 * Every method returns an array or WP_Error with a
 * machine-readable code: fr_auth, fr_credits, fr_rate_limit, fr_unsupported,
 * fr_too_large, fr_http, fr_network, fr_bad_response.
 */
class Filereducer_Api_Client {

	private $key;

	public function __construct( $key = null ) {
		$this->key = null === $key ? Filereducer_Credentials::key() : $key;
	}

	/**
	 * One site address for connect, exchange, and every API call.
	 * home_url( '/' ) keeps a trailing slash, and a WP_HOME that already ends
	 * in / becomes //, which the API would treat as a different site.
	 */
	public static function site() {
		$url = untrailingslashit( home_url( '/' ) );
		$url = preg_replace( '#(?<!:)/{2,}#', '/', $url );
		return is_string( $url ) && '' !== $url ? $url : untrailingslashit( home_url( '/' ) );
	}

	private function url( $path ) {
		return rtrim( FILEREDUCER_API_BASE, '/' ) . '/' . ltrim( $path, '/' );
	}

	private function headers( array $extra = array() ) {
		$h = array(
			'Accept'               => 'application/json',
			'User-Agent'           => 'FileReducer-WP/' . FILEREDUCER_VERSION . '; ' . home_url( '/' ),
			'X-FileReducer-Plugin' => FILEREDUCER_VERSION,
			'X-FileReducer-Site'   => self::site(),
		);
		if ( $this->key ) {
			$h['Authorization'] = 'Bearer ' . $this->key;
		}
		return array_merge( $h, $extra );
	}

	private function request( $method, $path, $body = null, array $args = array() ) {
		$params = array_merge(
			array(
				'method'  => $method,
				'timeout' => 20,
				'headers' => $this->headers( isset( $args['headers'] ) ? $args['headers'] : array() ),
			),
			array_diff_key( $args, array( 'headers' => 1 ) )
		);
		if ( null !== $body ) {
			if ( is_array( $body ) ) {
				$params['headers']['Content-Type'] = 'application/json';
				$params['body']                    = wp_json_encode( $body );
			} else {
				$params['body'] = $body;
			}
		}
		$started = microtime( true );
		$res     = wp_remote_request( $this->url( $path ), $params );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'fr_network', __( 'Could not reach FileReducer. The original was not changed.', 'filereducer-image-optimizer' ), array( 'detail' => $res->get_error_message() ) );
		}
		$code     = (int) wp_remote_retrieve_response_code( $res );
		$json     = json_decode( wp_remote_retrieve_body( $res ), true );
		$ms       = (int) round( ( microtime( true ) - $started ) * 1000 );
		$err_code = is_array( $json ) && isset( $json['error']['code'] ) ? sanitize_key( $json['error']['code'] ) : '';

		if ( $code >= 200 && $code < 300 ) {
			if ( $this->key ) {
				delete_option( 'filereducer_revoked' );
			}
			$out          = is_array( $json ) ? $json : array();
			$out['_ms']   = $ms;
			$out['_code'] = $code;
			return $out;
		}
		$msg = '';
		if ( is_array( $json ) ) {
			if ( ! empty( $json['error']['message'] ) ) {
				$msg = sanitize_text_field( $json['error']['message'] );
			} elseif ( ! empty( $json['message'] ) ) {
				$msg = sanitize_text_field( $json['message'] );
			}
		}
		switch ( $code ) {
			case 401:
			case 403:
				if ( 401 === $code || in_array( $err_code, array( 'unauthorized', 'forbidden', 'key_suspended', 'site_mismatch' ), true ) ) {
					update_option( 'filereducer_revoked', 1, false );
				}
				return new WP_Error( 'fr_auth', $msg ? $msg : __( 'FileReducer could not authenticate this site.', 'filereducer-image-optimizer' ), array( 'status' => $code ) );
			case 402:
				delete_transient( Filereducer_Account::CACHE );
				return new WP_Error( 'fr_credits', __( 'Monthly credits used up. Nothing was changed.', 'filereducer-image-optimizer' ), array( 'status' => 402 ) );
			case 413:
				return new WP_Error( 'fr_too_large', __( 'File is larger than your plan allows. Skipped, no credit used.', 'filereducer-image-optimizer' ), array( 'status' => 413 ) );
			case 415:
				return new WP_Error( 'fr_unsupported', __( 'Format isn’t supported — skipped, no credit used.', 'filereducer-image-optimizer' ), array( 'status' => 415 ) );
			case 429:
				$retry = (int) wp_remote_retrieve_header( $res, 'retry-after' );
				return new WP_Error( 'fr_rate_limit', __( 'FileReducer is busy (429). Retry in a moment.', 'filereducer-image-optimizer' ), array( 'status' => 429, 'retry_after' => $retry ? $retry : 30 ) );
		}
		/* translators: %d HTTP status code */
		return new WP_Error( 'fr_http', $msg ? $msg : sprintf( __( 'FileReducer returned an error (%d). The original was not changed.', 'filereducer-image-optimizer' ), $code ), array( 'status' => $code ) );
	}

	/**
	 * POST {account}/api/connect/exchange — one-time code from the account app
	 * becomes the site key. This is not on the public API host.
	 */
	public function connect_exchange( $code ) {
		$endpoint = rtrim( FILEREDUCER_ACCOUNT_BASE, '/' ) . '/api/connect/exchange';
		$res      = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 20,
				'headers' => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
					'User-Agent'   => 'FileReducer-WP/' . FILEREDUCER_VERSION . '; ' . home_url( '/' ),
				),
				'body'    => wp_json_encode(
					array(
						'code'    => $code,
						'siteUrl' => self::site(),
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'fr_network', __( 'Could not reach FileReducer. The original was not changed.', 'filereducer-image-optimizer' ), array( 'detail' => $res->get_error_message() ) );
		}
		$code_http = (int) wp_remote_retrieve_response_code( $res );
		$json      = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code_http >= 200 && $code_http < 300 && is_array( $json ) ) {
			if ( empty( $json['email'] ) && ! empty( $json['accountEmail'] ) ) {
				$json['email'] = $json['accountEmail'];
			}
			return $json;
		}
		$msg = is_array( $json ) && ! empty( $json['error']['message'] ) ? sanitize_text_field( $json['error']['message'] ) : __( 'This connect code is invalid or already used.', 'filereducer-image-optimizer' );
		return new WP_Error( 'fr_auth', $msg, array( 'status' => $code_http ? $code_http : 400 ) );
	}

	/** GET /usage — a valid key returns the same plan, credits, and email as the account app. */
	public function verify_key() {
		$res = $this->usage();
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['email'] ) ) {
			if ( ! empty( $res['accountEmail'] ) ) {
				$res['email'] = $res['accountEmail'];
			} elseif ( ! empty( $res['account_email'] ) ) {
				$res['email'] = $res['account_email'];
			}
		}
		return $res;
	}

	/** DELETE /keys/self — revoke this site's key on disconnect. */
	public function revoke_self() {
		return $this->request( 'DELETE', 'keys/self' );
	}

	/** GET /usage — plan, credits, features. */
	public function usage() {
		return $this->request( 'GET', 'usage', null, array( 'timeout' => 10 ) );
	}

	/** GET /status — unauthenticated health check. */
	public function status() {
		return $this->request( 'GET', 'status', null, array( 'timeout' => 8 ) );
	}

	/**
	 * POST /compress — multipart upload of one file.
	 *
	 * @param string $path    Absolute local path.
	 * @param array  $opts    quality, preset
	 * @param string $idem    Idempotency key (same key within 24h = no second charge).
	 */
	public function compress( $path, array $opts, $idem ) {
		if ( ! $this->key ) {
			return new WP_Error( 'fr_connect', __( 'Not connected. Original unchanged.', 'filereducer-image-optimizer' ) );
		}
		$boundary = wp_generate_password( 24, false );
		$body     = '';
		foreach ( $opts as $k => $v ) {
			if ( null === $v ) {
				continue;
			}
			$v     = is_bool( $v ) ? ( $v ? '1' : '0' ) : (string) $v;
			$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
		}
		$mime  = wp_check_filetype( $path );
		$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"" . basename( $path ) . "\"\r\nContent-Type: " . ( $mime['type'] ? $mime['type'] : 'application/octet-stream' ) . "\r\n\r\n";
		$body .= file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$body .= "\r\n--{$boundary}--\r\n";

		$res = $this->request(
			'POST',
			'compress',
			$body,
			array(
				'timeout' => 60,
				'headers' => array(
					'Content-Type'    => 'multipart/form-data; boundary=' . $boundary,
					'Idempotency-Key' => $idem,
				),
			)
		);
		if ( is_wp_error( $res ) || ! empty( $res['download_url'] ) ) {
			return $res;
		}
		$id = '';
		if ( ! empty( $res['id'] ) ) {
			$id = (string) $res['id'];
		} elseif ( ! empty( $res['job_id'] ) ) {
			$id = (string) $res['job_id'];
		}
		if ( '' === $id ) {
			return new WP_Error( 'fr_bad_response', __( 'FileReducer returned no file. The original was not changed.', 'filereducer-image-optimizer' ) );
		}
		$job = $this->wait_for_job( $id );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$job['job_id'] = $id;
		if ( isset( $res['credits_remaining'] ) ) {
			$job['credits_remaining'] = $res['credits_remaining'];
		}
		if ( isset( $res['credits_limit'] ) ) {
			$job['credits_limit'] = $res['credits_limit'];
		}
		return $job;
	}

	/**
	 * POST /compress answers 202 with a job id. The file is GET /jobs/:id/result
	 * after status is succeeded.
	 */
	private function wait_for_job( $id ) {
		$deadline = time() + 90;
		$delay    = 1;
		while ( time() <= $deadline ) {
			$job = $this->request( 'GET', 'jobs/' . rawurlencode( $id ), null, array( 'timeout' => 20 ) );
			if ( is_wp_error( $job ) ) {
				$data   = $job->get_error_data();
				$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
				if ( 'fr_rate_limit' === $job->get_error_code() || 429 === $status ) {
					sleep( min( 8, $delay ) );
					$delay = min( 4, $delay + 1 );
					continue;
				}
				return $job;
			}
			$state = isset( $job['status'] ) ? (string) $job['status'] : '';
			if ( in_array( $state, array( 'succeeded', 'completed' ), true ) ) {
				return $job;
			}
			if ( in_array( $state, array( 'failed', 'canceled', 'cancelled', 'expired' ), true ) ) {
				$msg = ! empty( $job['error'] ) ? sanitize_text_field( $job['error'] ) : __( 'Compression failed. The original was not changed.', 'filereducer-image-optimizer' );
				return new WP_Error( 'fr_http', $msg, array( 'status' => 409 ) );
			}
			sleep( $delay );
			$delay = min( 3, $delay + 1 );
		}
		return new WP_Error( 'fr_http', __( 'Compression is still running. The original was not changed.', 'filereducer-image-optimizer' ) );
	}

	/** GET /jobs/:id/result — bytes of a finished job on this API host. */
	public function download_result( $job_id, $dest ) {
		$job_id = is_string( $job_id ) ? $job_id : '';
		if ( ! preg_match( '/^job_[A-Za-z0-9_-]{8,80}$/', $job_id ) ) {
			return new WP_Error( 'fr_bad_response', __( 'FileReducer returned no file. The original was not changed.', 'filereducer-image-optimizer' ) );
		}
		$url      = $this->url( 'jobs/' . rawurlencode( $job_id ) . '/result' );
		$last_msg = '';
		$code     = 0;
		for ( $attempt = 1; $attempt <= 5; $attempt++ ) {
			wp_delete_file( $dest );
			$res = wp_remote_get(
				$url,
				array(
					'timeout'     => 60,
					'stream'      => true,
					'filename'    => $dest,
					'redirection' => 2,
					'headers'     => $this->headers(),
				)
			);
			if ( is_wp_error( $res ) ) {
				$last_msg = $res->get_error_message();
				if ( $attempt < 5 ) {
					sleep( $attempt );
					continue;
				}
				break;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( 200 === $code && $this->is_image_file( $dest ) ) {
				return true;
			}
			$last_msg = $this->response_message( $dest );
			wp_delete_file( $dest );
			if ( 200 === $code ) {
				// The service answered, but not with an image: retrying gets the same file.
				return new WP_Error( 'fr_bad_response', $last_msg ? $last_msg : __( 'FileReducer returned a file that is not a valid image. The original was not changed.', 'filereducer-image-optimizer' ) );
			}
			if ( 401 === $code || 403 === $code ) {
				update_option( 'filereducer_revoked', 1, false );
				return new WP_Error( 'fr_auth', $last_msg ? $last_msg : __( 'FileReducer could not authenticate this site.', 'filereducer-image-optimizer' ), array( 'status' => $code ) );
			}
			// 409: not finished yet. 410/404: result file is not visible yet. 429: slow down.
			if ( in_array( $code, array( 404, 409, 410, 429, 503 ), true ) && $attempt < 5 ) {
				sleep( 429 === $code ? 2 : $attempt );
				continue;
			}
			break;
		}
		if ( $last_msg ) {
			return new WP_Error( 'fr_network', $last_msg );
		}
		/* translators: %d HTTP status code */
		return new WP_Error( 'fr_network', sprintf( __( 'Download failed (%d). The original was not changed.', 'filereducer-image-optimizer' ), $code ) );
	}

	/** A saved response is usable only when PHP can read it as an image. */
	private function is_image_file( $path ) {
		if ( ! is_string( $path ) || ! file_exists( $path ) || filesize( $path ) < 32 ) {
			return false;
		}
		$info = wp_getimagesize( $path );
		return is_array( $info ) && ! empty( $info['mime'] ) && 0 === strpos( (string) $info['mime'], 'image/' );
	}

	/** Error text from a streamed JSON body, if the result was not an image. */
	private function response_message( $path ) {
		if ( ! is_string( $path ) || ! is_readable( $path ) ) {
			return '';
		}
		$raw  = file_get_contents( $path, false, null, 0, 600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$json = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( is_array( $json ) && ! empty( $json['error']['message'] ) ) {
			return sanitize_text_field( $json['error']['message'] );
		}
		return '';
	}

	/**
	 * Downloads the optimized file. Only HTTPS URLs on the API host (or a
	 * subdomain of filereducer.com) are accepted to avoid SSRF.
	 */
	public function download( $url, $dest ) {
		$host     = wp_parse_url( $url, PHP_URL_HOST );
		$api_host = wp_parse_url( FILEREDUCER_API_BASE, PHP_URL_HOST );
		$ok_host  = $host && ( $host === $api_host || preg_match( '/(^|\.)filereducer\.com$/', $host ) );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! $ok_host ) {
			return new WP_Error( 'fr_bad_response', __( 'Unexpected download location. The original was not changed.', 'filereducer-image-optimizer' ) );
		}
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'  => 60,
				'stream'   => true,
				'filename' => $dest,
				'headers'  => $this->headers(),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			wp_delete_file( $dest );
			return new WP_Error( 'fr_network', __( 'Download failed. The original was not changed.', 'filereducer-image-optimizer' ) );
		}
		return true;
	}
}
