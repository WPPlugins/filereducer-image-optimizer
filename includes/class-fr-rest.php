<?php
defined( 'ABSPATH' ) || exit;

/**
 * REST API used by the admin app and the Media Library buttons.
 * Namespace: filereducer/v1. Nonce via X-WP-Nonce (wp_rest).
 * manage_options for account/settings/bulk, upload_files for per-image actions.
 */
class Filereducer_Rest {
	const NS = 'filereducer/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function admin_ok() {
		return current_user_can( 'manage_options' );
	}

	public static function media_ok( $req ) {
		$id = (int) $req['id'];
		return current_user_can( 'upload_files' ) && ( ! $id || current_user_can( 'edit_post', $id ) );
	}

	private static function r( $route, $methods, $cb, $perm = 'admin_ok', $args = array() ) {
		register_rest_route(
			self::NS,
			$route,
			array(
				'methods'             => $methods,
				'callback'            => array( __CLASS__, $cb ),
				'permission_callback' => array( __CLASS__, $perm ),
				'args'                => $args,
			)
		);
	}

	public static function routes() {
		// WordPress calls validate_callback with ($value, $request, $key).
		// is_numeric() accepts one argument, so PHP 8 throws ArgumentCountError.
		$id = array(
			'id' => array(
				'validate_callback' => static function ( $value ) {
					return is_numeric( $value );
				},
			),
		);
		self::r( '/state', 'GET', 'state' );
		self::r( '/settings', 'POST', 'save_settings' );
		self::r( '/serve/tick', 'POST', 'serve_tick' );
		self::r( '/guest', 'DELETE', 'remove_guest' );
		self::r( '/connect', 'POST', 'connect_url' );
		self::r( '/connect/key', 'POST', 'connect_key' );
		self::r( '/disconnect', 'POST', 'disconnect' );
		self::r( '/dismiss-banner', 'POST', 'dismiss_banner' );
		self::r( '/history', 'GET', 'history' );
		self::r( '/diagnostics', 'GET', 'diagnostics' );
		self::r( '/bulk', 'GET', 'bulk_state' );
		self::r( '/bulk/(?P<action>start|pause|resume|cancel|retry|tick)', 'POST', 'bulk_action' );
		self::r( '/optimize/(?P<id>\d+)', 'POST', 'optimize', 'media_ok', $id );
		self::r( '/restore/(?P<id>\d+)', 'POST', 'restore', 'media_ok', $id );
		self::r( '/media/(?P<id>\d+)', 'GET', 'media_cell', 'media_ok', $id );
		// The only public route. Read-only: it changes nothing and returns no account,
		// key, or user data.
		register_rest_route(
			self::NS,
			'/ping',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'ping' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** Public so the account app can see the plugin without a WordPress login. */
	public static function ping() {
		return rest_ensure_response(
			array(
				'ok'      => true,
				'plugin'  => 'filereducer',
				'version' => FILEREDUCER_VERSION,
				'site'    => Filereducer_Api_Client::site(),
			)
		);
	}

	public static function links() {
		$site    = rtrim( FILEREDUCER_APP_BASE, '/' );
		$account = rtrim( FILEREDUCER_ACCOUNT_BASE, '/' );
		return array(
			'terms'   => $site . '/en/legal/terms',
			'privacy' => $site . '/en/legal/privacy-policy',
			'pricing'  => $account . '/en/plans',
			'checkout' => $account . '/en/checkout',
			'wp_return'=> admin_url( 'options-general.php?page=filereducer' ),
			'manage'   => $account . '/en',
			'apikeys' => $account . '/en/api-keys',
			'account' => $account,
			'signup'  => $site . '/en/signup',
		);
	}

	public static function payload( $force_usage = false ) {
		$cred  = Filereducer_Credentials::get();
		$type  = $cred ? $cred['type'] : 'none';
		$usage = Filereducer_Account::usage( $force_usage );
		return array(
			'site'          => wp_parse_url( home_url(), PHP_URL_HOST ),
			'type'          => $type,
			'const_key'     => $cred && ! empty( $cred['const'] ),
			'email'         => $cred ? ( $cred['email'] ? $cred['email'] : ( $usage && $usage['email'] ? $usage['email'] : '' ) ) : '',
			'since'         => $cred ? ( $usage && $usage['since'] ? $usage['since'] : $cred['since'] ) : '',
			'revoked'       => (bool) get_option( 'filereducer_revoked' ),
			'banner_hidden' => (bool) get_option( 'filereducer_guest_banner_hidden' ),
			'usage'         => $usage,
			'settings'      => Filereducer_Settings::all(),
			'stats'         => Filereducer_Optimizer::stats(),
			'recent'        => Filereducer_History::query( 'all', 1, 6 ),
			'bulk'          => Filereducer_Bulk::public_state(),
			'links'         => self::links(),
			'catalog'       => Filereducer_Plans::catalog(),
			'media_url'     => admin_url( 'upload.php?mode=list' ),
			'serve_left'    => Filereducer_Optimizer::serve_left() + Filereducer_Optimizer::webp_left(),
		);
	}

	public static function state( $req ) {
		return rest_ensure_response( self::payload( (bool) $req->get_param( 'refresh' ) ) );
	}

	public static function save_settings( $req ) {
		$before = Filereducer_Settings::all();
		$after  = Filereducer_Settings::update( (array) $req->get_json_params() );
		if ( (bool) $before['serve'] !== (bool) $after['serve'] ) {
			Filereducer_Optimizer::apply_serving( (bool) $after['serve'] );
		}
		if ( (bool) $before['webp'] !== (bool) $after['webp'] ) {
			Filereducer_Optimizer::apply_webp( (bool) $after['webp'] );
		}
		return rest_ensure_response( self::payload() );
	}

	/** Continues a compressed-URL or WebP toggle that still has images left. */
	public static function serve_tick() {
		if ( Filereducer_Optimizer::serve_left() ) {
			Filereducer_Optimizer::serve_tick( 8 );
		} else {
			Filereducer_Optimizer::webp_tick( 8 );
		}
		return rest_ensure_response( self::payload() );
	}

	public static function remove_guest() {
		if ( 'guest' === Filereducer_Credentials::type() ) {
			( new Filereducer_Api_Client() )->revoke_self();
			Filereducer_Credentials::clear();
			Filereducer_Bulk::cancel();
		}
		return rest_ensure_response( self::payload() );
	}

	/** Builds the filereducer.com approve/signup URL. The site gets a one-time code back. */
	public static function connect_url( $req ) {
		$mode  = 'signup' === $req->get_param( 'mode' ) ? 'signup' : 'login';
		$state = wp_generate_password( 32, false );
		update_option( 'filereducer_connect_state', array( 'state' => $state, 'time' => time(), 'user' => get_current_user_id() ), false );
		$return  = admin_url( 'options-general.php?page=filereducer&fr_connect=1' );
		// add_query_arg() does not encode values, and these are addresses with their own query.
		$connect = add_query_arg(
			array(
				'site'   => rawurlencode( Filereducer_Api_Client::site() ),
				'return' => rawurlencode( $return ),
				'state'  => $state,
			),
			rtrim( FILEREDUCER_ACCOUNT_BASE, '/' ) . '/en/connect'
		);
		if ( 'signup' === $mode ) {
			$connect = add_query_arg( array( 'redirect' => rawurlencode( $connect ) ), rtrim( FILEREDUCER_APP_BASE, '/' ) . '/en/signup' );
		}
		return rest_ensure_response( array( 'url' => $connect ) );
	}

	/**
	 * Called from the admin page when filereducer.com redirects back. Only an
	 * administrator can finish, and only the one who started the connection.
	 */
	public static function finish_connect( $code, $state ) {
		if ( ! self::admin_ok() ) {
			return new WP_Error( 'fr_forbidden', __( 'You are not allowed to connect this site.', 'filereducer-image-optimizer' ), array( 'status' => 403 ) );
		}
		$saved = get_option( 'filereducer_connect_state' );
		delete_option( 'filereducer_connect_state' );
		$saved_state = ( is_array( $saved ) && isset( $saved['state'] ) ) ? (string) $saved['state'] : '';
		$saved_time  = ( is_array( $saved ) && isset( $saved['time'] ) ) ? (int) $saved['time'] : 0;
		$saved_user  = ( is_array( $saved ) && isset( $saved['user'] ) ) ? (int) $saved['user'] : 0;
		if ( '' === $saved_state || ! hash_equals( $saved_state, (string) $state ) || get_current_user_id() !== $saved_user || time() - $saved_time > HOUR_IN_SECONDS ) {
			return new WP_Error( 'fr_state', __( 'The connection link expired. Please try again.', 'filereducer-image-optimizer' ) );
		}
		$res = ( new Filereducer_Api_Client( '' ) )->connect_exchange( $code );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['key'] ) ) {
			return new WP_Error( 'fr_bad_response', __( 'FileReducer did not return a key.', 'filereducer-image-optimizer' ) );
		}
		if ( ! Filereducer_Credentials::save( 'account', sanitize_text_field( $res['key'] ), isset( $res['email'] ) ? $res['email'] : '' ) ) {
			return new WP_Error( 'fr_encrypt', __( 'OpenSSL or Sodium is required to store the API key.', 'filereducer-image-optimizer' ) );
		}
		delete_option( 'filereducer_guest_banner_hidden' );
		return true;
	}

	public static function connect_key( $req ) {
		$key = trim( (string) $req->get_param( 'key' ) );
		if ( ! Filereducer_Credentials::is_valid_format( $key ) ) {
			return new WP_Error( 'fr_key_format', __( 'Keys start with fr_live_ followed by the secret from API Keys.', 'filereducer-image-optimizer' ), array( 'status' => 400 ) );
		}
		$res = ( new Filereducer_Api_Client( $key ) )->verify_key();
		if ( is_wp_error( $res ) ) {
			delete_option( 'filereducer_revoked' );
			return self::err( $res, 'fr_auth' === $res->get_error_code() ? __( 'This API key was not accepted.', 'filereducer-image-optimizer' ) : '' );
		}
		if ( ! Filereducer_Credentials::save( 'account', $key, isset( $res['email'] ) ? $res['email'] : '' ) ) {
			return new WP_Error( 'fr_encrypt', __( 'OpenSSL or Sodium is required to store the API key.', 'filereducer-image-optimizer' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( self::payload( true ) );
	}

	public static function disconnect() {
		if ( Filereducer_Credentials::get() && ! defined( 'FILEREDUCER_API_KEY' ) ) {
			( new Filereducer_Api_Client() )->revoke_self();
		}
		Filereducer_Bulk::cancel();
		Filereducer_Credentials::clear();
		return rest_ensure_response( self::payload() );
	}

	public static function dismiss_banner() {
		update_option( 'filereducer_guest_banner_hidden', 1, false );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function history( $req ) {
		$status = sanitize_key( $req->get_param( 'status' ) ? $req->get_param( 'status' ) : 'all' );
		$page   = max( 1, (int) $req->get_param( 'page' ) );
		$per    = 20;
		$counts = Filereducer_History::counts();
		$total  = ( 'all' === $status || ! isset( $counts[ $status ] ) ) ? (int) $counts['all'] : (int) $counts[ $status ];
		$pages  = max( 1, (int) ceil( $total / $per ) );
		if ( $page > $pages ) {
			$page = $pages;
		}
		return rest_ensure_response(
			array(
				'rows'   => Filereducer_History::query( $status, $page, $per ),
				'counts' => $counts,
				'page'   => $page,
				'pages'  => $pages,
			)
		);
	}

	public static function bulk_state() {
		return rest_ensure_response( array( 'bulk' => Filereducer_Bulk::public_state(), 'stats' => Filereducer_Optimizer::stats(), 'usage' => Filereducer_Account::usage() ) );
	}

	public static function bulk_action( $req ) {
		switch ( $req['action'] ) {
			case 'start':
				Filereducer_Bulk::start();
				break;
			case 'pause':
				Filereducer_Bulk::pause();
				break;
			case 'resume':
				Filereducer_Bulk::resume();
				break;
			case 'cancel':
				Filereducer_Bulk::cancel();
				break;
			case 'retry':
				Filereducer_Bulk::retry_failed();
				break;
			case 'tick':
				Filereducer_Bulk::tick( 0 );
				break;
		}
		delete_transient( 'filereducer_stats' );
		return self::bulk_state();
	}

	public static function optimize( $req ) {
		$id = (int) $req['id'];
		$m = Filereducer_Optimizer::meta( $id );
		if ( 'failed' === $m['status'] ) {
			$m['status'] = 'none';
			Filereducer_Optimizer::set_meta( $id, $m );
		}
		$r = Filereducer_Optimizer::optimize( $id, 'manual' );
		return rest_ensure_response( array( 'result' => $r['result'], 'message' => $r['message'], 'html' => Filereducer_Media::cell_html( $id ), 'usage' => Filereducer_Account::usage() ) );
	}

	public static function restore( $req ) {
		$id = (int) $req['id'];
		$r  = Filereducer_Optimizer::restore( $id );
		if ( is_wp_error( $r ) ) {
			return self::err( $r );
		}
		return rest_ensure_response( array( 'result' => 'restored', 'html' => Filereducer_Media::cell_html( $id ), 'name' => wp_basename( (string) get_attached_file( $id ) ) ) );
	}

	public static function media_cell( $req ) {
		$id = (int) $req['id'];
		return rest_ensure_response( array( 'status' => Filereducer_Optimizer::meta( $id )['status'], 'html' => Filereducer_Media::cell_html( $id ) ) );
	}

	public static function diagnostics() {
		$api    = ( new Filereducer_Api_Client( Filereducer_Credentials::key() ) )->status();
		$type   = Filereducer_Credentials::type();
		$editor = wp_image_editor_supports( array( 'mime_type' => 'image/jpeg' ) );
		$u      = wp_get_upload_dir();
		$cron   = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$rows   = array(
			array( 'k' => __( 'API endpoint', 'filereducer-image-optimizer' ), 'v' => FILEREDUCER_API_BASE, 'ok' => null ),
			array( 'k' => __( 'Reachable', 'filereducer-image-optimizer' ), 'v' => is_wp_error( $api ) ? __( 'No', 'filereducer-image-optimizer' ) . ' (' . $api->get_error_code() . ')' : sprintf( /* translators: %d ms */ __( 'Yes (%d ms)', 'filereducer-image-optimizer' ), $api['_ms'] ), 'ok' => ! is_wp_error( $api ) ),
			array( 'k' => __( 'Site key', 'filereducer-image-optimizer' ), 'v' => 'account' === $type ? __( 'Account', 'filereducer-image-optimizer' ) : ( 'guest' === $type ? __( 'Guest', 'filereducer-image-optimizer' ) : __( 'Not started', 'filereducer-image-optimizer' ) ), 'ok' => 'none' !== $type && ! get_option( 'filereducer_revoked' ) ),
			array( 'k' => __( 'PHP / WordPress', 'filereducer-image-optimizer' ), 'v' => PHP_VERSION . ' / ' . get_bloginfo( 'version' ), 'ok' => null ),
			array( 'k' => __( 'Credential encryption', 'filereducer-image-optimizer' ), 'v' => Filereducer_Credentials::can_encrypt() ? __( 'OpenSSL or Sodium available', 'filereducer-image-optimizer' ) : __( 'OpenSSL and Sodium are missing', 'filereducer-image-optimizer' ), 'ok' => Filereducer_Credentials::can_encrypt() ),
			array( 'k' => __( 'Background tasks', 'filereducer-image-optimizer' ), 'v' => $cron ? __( 'WP-Cron disabled — use a server cron', 'filereducer-image-optimizer' ) : __( 'WP-Cron enabled', 'filereducer-image-optimizer' ), 'ok' => ! $cron ),
			array( 'k' => __( 'Image editor', 'filereducer-image-optimizer' ), 'v' => $editor ? __( 'Available (thumbnails)', 'filereducer-image-optimizer' ) : __( 'None', 'filereducer-image-optimizer' ), 'ok' => $editor ),
			array( 'k' => __( 'Uploads folder writable', 'filereducer-image-optimizer' ), 'v' => wp_is_writable( $u['basedir'] ) ? __( 'Yes', 'filereducer-image-optimizer' ) : __( 'No', 'filereducer-image-optimizer' ), 'ok' => wp_is_writable( $u['basedir'] ) ),
		);
		return rest_ensure_response( array( 'rows' => $rows ) );
	}

	private static function err( WP_Error $e, $msg = '' ) {
		$data = $e->get_error_data();
		$code = is_array( $data ) && ! empty( $data['status'] ) && $data['status'] >= 400 ? (int) $data['status'] : 502;
		return new WP_Error( $e->get_error_code(), $msg ? $msg : $e->get_error_message(), array( 'status' => $code ) );
	}
}
