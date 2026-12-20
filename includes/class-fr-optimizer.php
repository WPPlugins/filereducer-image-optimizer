<?php
defined( 'ABSPATH' ) || exit;

/**
 * Single-attachment pipeline: compress the full image → validate → write
 * under uploads/FileReducer/YYYY/MM/. The original upload stays in place.
 * When "Use compressed URLs" is on, WordPress and existing content point at
 * that copy. Any failure leaves the Media Library file untouched.
 *
 * Meta: _filereducer (array) + _filereducer_status (queryable string:
 * none|processing|done|failed|skipped).
 */
class Filereducer_Optimizer {
	const META        = '_filereducer';
	const META_STATUS = '_filereducer_status';
	const LOCK        = 'filereducer_lock_';
	const SUPPORTED   = array( 'image/jpeg', 'image/png', 'image/webp' );
	const SERVE_QUEUE = 'filereducer_serve_queue';
	const SERVE_HOOK  = 'filereducer_serve_tick';
	const SERVE_LOCK  = 'filereducer_serve_lock';
	const WEBP_QUEUE  = 'filereducer_webp_queue';
	const WEBP_HOOK   = 'filereducer_webp_tick';
	const WEBP_LOCK   = 'filereducer_webp_lock';

	public static function meta( $id ) {
		$m = get_post_meta( $id, self::META, true );
		return is_array( $m ) ? $m : array( 'status' => 'none' );
	}

	public static function set_meta( $id, array $m ) {
		update_post_meta( $id, self::META, $m );
		update_post_meta( $id, self::META_STATUS, isset( $m['status'] ) ? $m['status'] : 'none' );
	}

	/** A second try can succeed: the service was unreachable, busy, or the file did not save. */
	public static function retryable_code( $code ) {
		return in_array( (string) $code, array( 'fr_network', 'fr_rate_limit', 'fr_bad_response', 'fr_io', 'fr_http' ), true );
	}

	/** Retry stays off for credits and auth. Older failures without a flag stay retryable. */
	public static function can_retry( array $meta ) {
		if ( empty( $meta['status'] ) || 'failed' !== $meta['status'] ) {
			return false;
		}
		if ( array_key_exists( 'retryable', $meta ) ) {
			return (bool) $meta['retryable'];
		}
		return true;
	}

	/** Older installs may already have copies here. New installs do not create this folder. */
	public static function backup_dir() {
		$u = wp_get_upload_dir();
		return trailingslashit( $u['basedir'] ) . 'filereducer-backups';
	}

	/** Compressed files the Media Library serves: uploads/FileReducer/YYYY/MM/. */
	public static function output_root() {
		$u = wp_get_upload_dir();
		return trailingslashit( $u['basedir'] ) . 'FileReducer';
	}

	public static function is_output_path( $path ) {
		$root = wp_normalize_path( self::output_root() );
		$norm = wp_normalize_path( (string) $path );
		return $norm === $root || 0 === strpos( $norm, $root . '/' );
	}

	/** Year/month from the original upload path, otherwise the attachment date. */
	private static function output_dir_for( $id, $main ) {
		$rel = self::rel( $main );
		if ( preg_match( '#^(?:FileReducer/)?(\d{4})/(\d{2})/#', $rel, $m ) ) {
			return self::output_root() . '/' . $m[1] . '/' . $m[2];
		}
		$post = get_post( $id );
		$ym   = ( $post && $post->post_date ) ? mysql2date( 'Y/m', $post->post_date ) : current_time( 'Y/m' );
		if ( ! is_string( $ym ) || ! preg_match( '#^\d{4}/\d{2}$#', $ym ) ) {
			$ym = current_time( 'Y/m' );
		}
		return self::output_root() . '/' . $ym;
	}

	private static function ensure_output_dir( $dir ) {
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$root = self::output_root();
		if ( ! file_exists( $root . '/index.php' ) ) {
			file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return is_dir( $dir ) && wp_is_writable( $dir );
	}

	/** All local files for an attachment: [ 'full' => path, size => path ]. */
	public static function files( $id ) {
		$main = get_attached_file( $id, true );
		if ( ! $main ) {
			return array();
		}
		$out  = array( 'full' => $main );
		$meta = wp_get_attachment_metadata( $id );
		$dir  = trailingslashit( dirname( $main ) );
		if ( ! empty( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size => $info ) {
				if ( ! empty( $info['file'] ) && ! in_array( $dir . $info['file'], $out, true ) ) {
					$out[ $size ] = $dir . $info['file'];
				}
			}
		}
		if ( ! empty( $meta['original_image'] ) ) {
			// Pre-scaled original (WP big-image handling) is left untouched; only the served files are optimized.
			unset( $out['original_image'] );
		}
		return $out;
	}

	private static function rel( $path ) {
		$u = wp_get_upload_dir();
		return ltrim( str_replace( wp_normalize_path( $u['basedir'] ), '', wp_normalize_path( $path ) ), '/' );
	}

	private static function source_label( $source ) {
		$map = array(
			'manual' => 'manual',
			'bulk'   => 'bulk',
			'auto'   => 'auto',
			'cli'    => 'cli',
		);
		return isset( $map[ $source ] ) ? $map[ $source ] : 'manual';
	}

	/**
	 * @return array{result:string,message:string,meta:array}
	 *   result: done|failed|no_credits|skipped|ignored|rate_limited
	 */
	public static function optimize( $id, $source = 'manual' ) {
		$id     = (int) $id;
		$source = self::source_label( $source );
		$post   = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return self::out( 'ignored', __( 'Attachment not found.', 'filereducer-image-optimizer' ), array() );
		}
		$meta = self::meta( $id );
		if ( in_array( $meta['status'], array( 'done', 'processing' ), true ) && ! ( 'processing' === $meta['status'] && ! empty( $meta['started'] ) && time() - $meta['started'] > 300 ) ) {
			return self::out( 'ignored', '', $meta ); // duplicate guard
		}
		if ( get_transient( self::LOCK . $id ) ) {
			return self::out( 'ignored', '', $meta );
		}
		set_transient( self::LOCK . $id, 1, 5 * MINUTE_IN_SECONDS );

		$files = self::files( $id );
		$main  = isset( $files['full'] ) ? $files['full'] : '';
		$name  = $main ? wp_basename( $main ) : $post->post_title;
		$mime  = get_post_mime_type( $id );

		if ( ! in_array( $mime, self::SUPPORTED, true ) ) {
			$ext = strtoupper( pathinfo( $name, PATHINFO_EXTENSION ) );
			/* translators: %s file extension */
			$err = sprintf( __( '%s isn’t supported — skipped, no credit used.', 'filereducer-image-optimizer' ), $ext ? $ext : $mime );
			return self::finish_skip( $id, $name, $err, $source, __( 'Unsupported format', 'filereducer-image-optimizer' ) );
		}
		if ( ! $main || ! file_exists( $main ) || ! is_readable( $main ) ) {
			return self::finish_skip( $id, $name, __( 'File is not stored on this server (offloaded?) — skipped.', 'filereducer-image-optimizer' ), $source, __( 'File not local', 'filereducer-image-optimizer' ) );
		}
		if ( '' === Filereducer_Credentials::key() ) {
			delete_transient( self::LOCK . $id );
			$m = array_merge(
				$meta,
				array(
					'status'     => 'failed',
					'error'      => __( 'Not connected. Original unchanged.', 'filereducer-image-optimizer' ),
					'error_code' => 'fr_connect',
					'retryable'  => false,
				)
			);
			self::set_meta( $id, $m );
			return self::out( 'failed', $m['error'], $m );
		}
		$relocating = ! self::is_output_path( $main );
		$out_dir    = $relocating ? self::output_dir_for( $id, $main ) : dirname( $main );
		if ( $relocating ) {
			if ( ! self::ensure_output_dir( $out_dir ) ) {
				return self::fail( $id, $name, filesize( $main ), __( 'Uploads folder is not writable. The original was not changed.', 'filereducer-image-optimizer' ), $source, $meta, 'fr_io' );
			}
		} elseif ( ! wp_is_writable( $out_dir ) ) {
			return self::fail( $id, $name, filesize( $main ), __( 'Uploads folder is not writable. The original was not changed.', 'filereducer-image-optimizer' ), $source, $meta, 'fr_io' );
		}

		$orig_size = (int) filesize( $main );
		$dims      = wp_getimagesize( $main );
		$settings  = Filereducer_Settings::all();
		self::set_meta( $id, array_merge( $meta, array( 'status' => 'processing', 'started' => time(), 'error' => '' ) ) );
		register_shutdown_function( array( __CLASS__, 'release_stuck' ), $id );

		$api     = new Filereducer_Api_Client();
		$attempt = isset( $meta['attempts'] ) ? (int) $meta['attempts'] : 0;
		// A failed try must not replay the same job: its result file may already be gone.
		$idem    = 'wp-' . md5( home_url() . '|' . $id . '|' . $orig_size . '|' . filemtime( $main ) . '|' . $settings['preset'] . '|' . $attempt );
		$opts = array(
			'quality' => Filereducer_Settings::quality( $settings['preset'] ),
			'preset'  => $settings['preset'],
		);

		// 2. Main file (charged). First optimize is written to uploads/FileReducer/YYYY/MM/.
		$main_dest = $relocating ? trailingslashit( $out_dir ) . wp_basename( $main ) : null;
		$res       = self::process_file( $api, $main, $opts, $idem, $main_dest, false );
		if ( is_wp_error( $res ) ) {
			delete_transient( self::LOCK . $id );
			$code = $res->get_error_code();
			if ( 'fr_credits' === $code ) {
				self::set_meta(
					$id,
					array_merge(
						$meta,
						array(
							'status'     => 'bulk' === $source ? 'none' : 'failed',
							'error'      => $res->get_error_message(),
							'error_code' => 'fr_credits',
							'retryable'  => false,
						)
					)
				);
				if ( 'bulk' !== $source ) {
					Filereducer_History::add( $id, 'failed', array( 'file_name' => $name, 'orig_size' => $orig_size, 'source' => $source, 'error' => $res->get_error_message() ) );
				}
				return self::out( 'no_credits', $res->get_error_message(), self::meta( $id ) );
			}
			if ( in_array( $code, array( 'fr_unsupported', 'fr_too_large' ), true ) ) {
				return self::finish_skip( $id, $name, $res->get_error_message(), $source, $res->get_error_message() );
			}
			$out = self::fail( $id, $name, $orig_size, $res->get_error_message(), $source, $meta, $code );
			if ( 'fr_rate_limit' === $code ) {
				$data                = $res->get_error_data();
				$out['result']       = 'rate_limited';
				$out['retry_after']  = isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 30;
			}
			return $out;
		}
		$job = isset( $res['job_id'] ) ? sanitize_text_field( $res['job_id'] ) : '';
		if ( isset( $res['credits_remaining'] ) ) {
			Filereducer_Account::apply_remaining( $res['credits_remaining'], isset( $res['credits_limit'] ) ? $res['credits_limit'] : null );
		}

		$served_main  = $main;
		$original_rel = self::rel( $main );
		$placed       = $relocating && ! empty( $res['_written'] ) && $main_dest && file_exists( $main_dest );
		$switch       = $placed && ! empty( $settings['serve'] );
		if ( $placed ) {
			$served_main = $main_dest;
		}

		// Thumbnails are rebuilt locally from the compressed file so only the
		// full image uses a credit. Existing content URLs are pointed at the
		// FileReducer copy when that setting is on.
		if ( $switch ) {
			if ( empty( $meta['library_meta'] ) || ! is_array( $meta['library_meta'] ) ) {
				$current = wp_get_attachment_metadata( $id );
				if ( is_array( $current ) ) {
					$meta['library_meta'] = $current;
				}
			}
			$served_rel = self::rel( $served_main );
			update_attached_file( $id, $served_rel );
			$generated = self::generated_metadata( $id, $served_main );
			if ( ! is_array( $generated ) ) {
				$generated = array();
			}
			$generated['file'] = $served_rel;
			wp_update_attachment_metadata( $id, $generated );
			$from_rels = array();
			foreach ( $files as $path ) {
				$from_rels[] = self::rel( $path );
			}
			self::point_urls( $from_rels, dirname( $served_rel ), $served_rel );
		}

		// 4. WebP copies are made on this server, under uploads/FileReducer/, with a .webp extension.
		// The API charges every upload, and it does not treat thumbnail calls as free.
		$webp         = false;
		$served_files = $switch ? self::files( $id ) : $files;
		if ( $switch ) {
			foreach ( $files as $path ) {
				Filereducer_WebP::delete_sibling( $path );
			}
		}
		if ( $settings['webp'] && 'image/webp' !== $mime ) {
			$quality = Filereducer_Settings::quality( $settings['preset'] );
			$full    = isset( $served_files['full'] ) ? $served_files['full'] : '';
			if ( $full && self::write_webp_sibling( self::webp_source( $id, $full ), $quality ) ) {
				$webp = true;
				foreach ( $served_files as $size => $path ) {
					if ( 'full' !== $size && $path !== $full ) {
						self::write_webp_sibling( self::webp_source( $id, $path ), $quality );
					}
				}
			}
		}

		// 5. Update dimensions if the main file was resized.
		clearstatcache();
		$new_size = file_exists( $served_main ) ? (int) filesize( $served_main ) : 0;
		$new_dims = $new_size ? wp_getimagesize( $served_main ) : false;
		if ( $new_dims && $dims && ( $new_dims[0] !== $dims[0] || $new_dims[1] !== $dims[1] ) ) {
			$wpmeta           = wp_get_attachment_metadata( $id );
			$wpmeta['width']  = $new_dims[0];
			$wpmeta['height'] = $new_dims[1];
			$wpmeta['filesize'] = $new_size;
			wp_update_attachment_metadata( $id, $wpmeta );
		}

		$hist = Filereducer_History::add( $id, 'optimized', array( 'file_name' => $name, 'orig_size' => $orig_size, 'opt_size' => $new_size, 'source' => $source, 'job_ref' => $job ) );
		$new  = array(
			'status'     => 'done',
			'orig'       => $orig_size,
			'opt'        => $new_size,
			'orig_w'     => $dims ? $dims[0] : 0,
			'orig_h'     => $dims ? $dims[1] : 0,
			'backup'        => ! empty( $meta['backup'] ),
			'backup_rels'   => isset( $meta['backup_rels'] ) && is_array( $meta['backup_rels'] ) ? $meta['backup_rels'] : array(),
			'original_file' => self::remember_original( $meta, $original_rel, $placed || $switch ),
			'library_meta'  => ( isset( $meta['library_meta'] ) && is_array( $meta['library_meta'] ) ) ? $meta['library_meta'] : array(),
			'webp'          => $webp,
			'preset'     => $settings['preset'],
			'job'        => $job,
			'time'       => time(),
			'error'      => '',
			'attempts'   => ( isset( $meta['attempts'] ) ? (int) $meta['attempts'] : 0 ) + 1,
			'history_id' => $hist,
		);
		self::set_meta( $id, $new );
		delete_transient( self::LOCK . $id );
		delete_transient( 'filereducer_stats' );
		return self::out( 'done', '', $new );
	}

	/**
	 * Write a WebP copy into uploads/FileReducer/ (photo.jpg → photo.jpg.webp).
	 * No API request, so no credit is used.
	 */
	private static function write_webp_sibling( $path, $quality ) {
		if ( ! is_string( $path ) || ! is_readable( $path ) ) {
			return false;
		}
		if ( ! function_exists( 'wp_get_image_editor' ) || ! function_exists( 'wp_image_editor_supports' ) ) {
			return false;
		}
		if ( ! wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) ) {
			return false;
		}
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return false;
		}
		$editor->set_quality( max( 1, min( 100, (int) $quality ) ) );
		$dest = Filereducer_WebP::sibling( $path );
		if ( ! wp_mkdir_p( dirname( $dest ) ) ) {
			return false;
		}
		if ( $editor instanceof WP_Image_Editor_GD && self::is_palette_png( $path ) ) {
			// GD's imagewebp() rejects palette (indexed) PNGs with a warning.
			$saved = self::gd_truecolor_webp( $path, $dest, $quality ) ? array( 'path' => $dest ) : new WP_Error( 'fr_webp', 'webp' );
		} else {
			$saved = $editor->save( $dest, 'image/webp' );
		}
		if ( is_wp_error( $saved ) ) {
			wp_delete_file( $dest );
			return false;
		}
		$out = ! empty( $saved['path'] ) ? $saved['path'] : $dest;
		if ( wp_normalize_path( $out ) !== wp_normalize_path( $dest ) && file_exists( $out ) ) {
			wp_delete_file( $dest );
			if ( ! rename( $out, $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				wp_delete_file( $out );
				return false;
			}
		}
		if ( ! file_exists( $dest ) || ! filesize( $dest ) ) {
			wp_delete_file( $dest );
			return false;
		}
		$legacy = wp_normalize_path( $path ) . '.webp';
		if ( wp_normalize_path( $legacy ) !== wp_normalize_path( $dest ) && file_exists( $legacy ) ) {
			wp_delete_file( $legacy );
		}
		return true;
	}

	/** PNG colour type 3 (indexed palette), read from the IHDR header. */
	private static function is_palette_png( $path ) {
		if ( 'image/png' !== wp_get_image_mime( $path ) ) {
			return false;
		}
		$head = file_get_contents( $path, false, null, 0, 26 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return is_string( $head ) && 26 === strlen( $head ) && 3 === ord( $head[25] );
	}

	/** Palette PNG → true colour → WebP with GD, keeping transparency. */
	private static function gd_truecolor_webp( $path, $dest, $quality ) {
		if ( ! function_exists( 'imagecreatefrompng' ) || ! function_exists( 'imagepalettetotruecolor' ) || ! function_exists( 'imagewebp' ) ) {
			return false;
		}
		$img = imagecreatefrompng( $path );
		if ( ! $img ) {
			return false;
		}
		imagepalettetotruecolor( $img );
		imagealphablending( $img, false );
		imagesavealpha( $img, true );
		$ok = imagewebp( $img, $dest, max( 1, min( 100, (int) $quality ) ) );
		unset( $img );
		return $ok && file_exists( $dest ) && filesize( $dest ) > 0;
	}

	/**
	 * WebP is made from the compressed copy when one exists, even while the
	 * Media Library still serves the upload. Both map to the same .webp path.
	 */
	private static function webp_source( $id, $path ) {
		if ( self::is_output_path( $path ) ) {
			return $path;
		}
		$main = get_attached_file( $id, true );
		if ( ! $main ) {
			return $path;
		}
		$copy = trailingslashit( self::output_dir_for( $id, $main ) ) . wp_basename( $path );
		return ( self::is_output_path( $copy ) && is_readable( $copy ) ) ? $copy : $path;
	}

	/**
	 * Compress one file and replace it (or write to $dest) only if valid and smaller.
	 *
	 * @return array|WP_Error API response.
	 */
	private static function process_file( Filereducer_Api_Client $api, $path, array $opts, $idem, $dest = null, $expect_webp = false ) {
		$res = $api->compress( $path, $opts, $idem );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$job_id = '';
		if ( ! empty( $res['job_id'] ) ) {
			$job_id = (string) $res['job_id'];
		} elseif ( ! empty( $res['id'] ) ) {
			$job_id = (string) $res['id'];
		}
		if ( empty( $res['download_url'] ) && '' === $job_id ) {
			return new WP_Error( 'fr_bad_response', __( 'FileReducer returned no file. The original was not changed.', 'filereducer-image-optimizer' ) );
		}
		$tmp = self::temp_file();
		$dl  = ! empty( $res['download_url'] ) ? $api->download( $res['download_url'], $tmp ) : $api->download_result( $job_id, $tmp );
		if ( is_wp_error( $dl ) ) {
			return $dl;
		}
		$info     = wp_getimagesize( $tmp );
		$expected = $expect_webp ? 'image/webp' : wp_get_image_mime( $path );
		if ( ! $info || ! filesize( $tmp ) || ( $expected && $info['mime'] !== $expected ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'fr_bad_response', __( 'Optimized file failed validation. The original was not changed.', 'filereducer-image-optimizer' ) );
		}
		$target = $dest ? $dest : $path;
		if ( ! self::is_output_path( $target ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'fr_io', __( 'Could not write the optimized file. The original was not changed.', 'filereducer-image-optimizer' ) );
		}
		if ( ! $expect_webp && file_exists( $path ) && filesize( $tmp ) >= filesize( $path ) ) {
			wp_delete_file( $tmp ); // already optimal — keep the source file
			$res['_written'] = false;
			return $res;
		}
		if ( ! wp_mkdir_p( dirname( $target ) ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'fr_io', __( 'Could not write the optimized file. The original was not changed.', 'filereducer-image-optimizer' ) );
		}
		// Atomic-ish replace: write next to target then rename.
		$stage = $target . '.fr-tmp';
		if ( ! copy( $tmp, $stage ) || ! rename( $stage, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			wp_delete_file( $stage );
			wp_delete_file( $tmp );
			return new WP_Error( 'fr_io', __( 'Could not write the optimized file. The original was not changed.', 'filereducer-image-optimizer' ) );
		}
		wp_delete_file( $tmp );
		$res['_written'] = true;
		return $res;
	}

	/**
	 * Temporary download target. Uses only wp-includes functions, so it works
	 * in REST requests, WP-Cron and WP-CLI where wp-admin files are not loaded.
	 */
	private static function temp_file() {
		return trailingslashit( get_temp_dir() ) . 'filereducer-' . wp_generate_password( 16, false ) . '.tmp';
	}

	/**
	 * Point saved post content from one uploads path to another.
	 * Only post content and excerpts are changed. Serialized post meta is left
	 * alone because a longer path would break it.
	 *
	 * @param string[] $from_rels Paths relative to the uploads directory.
	 * @param string   $to_dir    Destination directory, relative to uploads.
	 * @param string   $fallback  Relative path used when a resized file is missing.
	 */
	private static function point_urls( array $from_rels, $to_dir, $fallback = '' ) {
		$uploads = wp_get_upload_dir();
		$to_dir  = trim( str_replace( '\\', '/', (string) $to_dir ), '/' );
		$basedir = trailingslashit( $uploads['basedir'] );
		$bases   = array_unique(
			array_filter(
				array(
					$uploads['baseurl'],
					set_url_scheme( $uploads['baseurl'], 'https' ),
					set_url_scheme( $uploads['baseurl'], 'http' ),
				)
			)
		);
		$path_prefix = wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		$path_prefix = is_string( $path_prefix ) ? untrailingslashit( $path_prefix ) : '';
		$fallback    = ltrim( str_replace( '\\', '/', (string) $fallback ), '/' );

		foreach ( $from_rels as $rel ) {
			$rel = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
			if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
				continue;
			}
			$to = $to_dir . '/' . wp_basename( $rel );
			if ( ! file_exists( $basedir . $to ) ) {
				$to = $fallback;
			}
			if ( '' === $to || $to === $rel || ! file_exists( $basedir . $to ) ) {
				continue;
			}
			foreach ( $bases as $base ) {
				self::replace_in_posts( $base . '/' . $rel, $base . '/' . $to );
			}
			if ( $path_prefix ) {
				self::replace_in_posts( $path_prefix . '/' . $rel, $path_prefix . '/' . $to );
			}
		}
	}

	private static function replace_in_posts( $from, $to ) {
		global $wpdb;
		if ( $from === $to || strlen( $from ) < 12 ) {
			return;
		}
		$like = '%' . $wpdb->esc_like( $from ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, %s, %s) WHERE post_content LIKE %s", $from, $to, $like ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_excerpt = REPLACE(post_excerpt, %s, %s) WHERE post_excerpt LIKE %s", $from, $to, $like ) );
		// phpcs:enable
	}

	public static function restore( $id ) {
		$id       = (int) $id;
		$meta     = self::meta( $id );
		$original = isset( $meta['original_file'] ) ? ltrim( str_replace( '\\', '/', (string) $meta['original_file'] ), '/' ) : '';
		if ( 'done' !== $meta['status'] || '' === $original || false !== strpos( $original, '..' ) ) {
			return new WP_Error( 'fr_no_backup', __( 'The original file is not available to restore.', 'filereducer-image-optimizer' ) );
		}
		$files     = self::files( $id );
		$uploads   = wp_get_upload_dir();
		$orig_path = trailingslashit( $uploads['basedir'] ) . $original;
		// The original is left in the Media Library during optimize. Restore only
		// points the attachment back at that file. It never copies bytes into
		// wp-content/uploads/YYYY/MM/.
		if ( ! is_readable( $orig_path ) ) {
			return new WP_Error( 'fr_io', __( 'Could not restore the original file.', 'filereducer-image-optimizer' ) );
		}
		$from_rels = array();
		foreach ( $files as $path ) {
			if ( self::is_output_path( $path ) ) {
				$from_rels[] = self::rel( $path );
			}
		}
		foreach ( $files as $path ) {
			if ( ! self::is_output_path( $path ) ) {
				continue;
			}
			Filereducer_WebP::delete_sibling( $path );
			if ( wp_normalize_path( $path ) !== wp_normalize_path( $orig_path ) ) {
				wp_delete_file( $path );
			}
		}
		$was_served = ! empty( $from_rels );
		if ( ! $was_served ) {
			self::delete_compressed_copies( $id );
		}
		update_attached_file( $id, $original );
		if ( $was_served && ! empty( $meta['library_meta'] ) && is_array( $meta['library_meta'] ) ) {
			$restored         = $meta['library_meta'];
			$restored['file'] = $original;
			wp_update_attachment_metadata( $id, $restored );
		} else {
			$wpmeta = wp_get_attachment_metadata( $id );
			if ( is_array( $wpmeta ) ) {
				$wpmeta['file'] = $original;
				if ( ! empty( $meta['orig_w'] ) ) {
					$wpmeta['width']    = (int) $meta['orig_w'];
					$wpmeta['height']   = (int) $meta['orig_h'];
					$wpmeta['filesize'] = (int) $meta['orig'];
				}
				wp_update_attachment_metadata( $id, $wpmeta );
			}
		}
		if ( $was_served ) {
			self::point_urls( $from_rels, dirname( $original ), $original );
		}
		self::delete_backup( $id );
		$name = isset( $files['full'] ) ? wp_basename( $files['full'] ) : '';
		Filereducer_History::add( $id, 'restored', array( 'file_name' => $name, 'orig_size' => (int) $meta['orig'], 'opt_size' => (int) $meta['orig'] ) );
		self::set_meta( $id, array( 'status' => 'none', 'attempts' => isset( $meta['attempts'] ) ? $meta['attempts'] : 0 ) );
		delete_transient( 'filereducer_stats' );
		return true;
	}

	/**
	 * delete_attachment: WordPress removes the files the attachment points at.
	 * Remove the other set too, so no orphan stays in the uploads folder.
	 */
	public static function delete_attachment_files( $id ) {
		$id   = (int) $id;
		$meta = self::meta( $id );
		$main = get_attached_file( $id, true );
		if ( $main && self::is_output_path( $main ) ) {
			$original = isset( $meta['original_file'] ) ? ltrim( str_replace( '\\', '/', (string) $meta['original_file'] ), '/' ) : '';
			if ( self::rel_ok( $original ) ) {
				$orig_path = self::path_from_rel( $original );
				if ( ! self::is_output_path( $orig_path ) ) {
					$dir   = trailingslashit( dirname( $orig_path ) );
					$paths = array( $orig_path );
					$lib   = ( isset( $meta['library_meta'] ) && is_array( $meta['library_meta'] ) ) ? $meta['library_meta'] : array();
					if ( ! empty( $lib['sizes'] ) && is_array( $lib['sizes'] ) ) {
						foreach ( $lib['sizes'] as $info ) {
							if ( ! empty( $info['file'] ) ) {
								$paths[] = $dir . wp_basename( $info['file'] );
							}
						}
					}
					if ( ! empty( $lib['original_image'] ) ) {
						$paths[] = $dir . wp_basename( $lib['original_image'] );
					}
					foreach ( array_unique( $paths ) as $path ) {
						Filereducer_WebP::delete_sibling( $path );
						if ( file_exists( $path ) ) {
							wp_delete_file( $path );
						}
					}
				}
			}
		} else {
			self::delete_compressed_copies( $id );
		}
		self::delete_backup( $id );
	}

	/** Compressed copy (and thumbnails made from it) in uploads/FileReducer/ while the upload is served. */
	private static function delete_compressed_copies( $id ) {
		$main = get_attached_file( $id, true );
		if ( ! $main || self::is_output_path( $main ) ) {
			return;
		}
		$dir   = trailingslashit( self::output_dir_for( $id, $main ) );
		$names = array();
		foreach ( self::files( $id ) as $path ) {
			$names[] = wp_basename( $path );
		}
		// Thumbnails made from the compressed copy while it was served keep its
		// name (huge-scaled-300x200.jpg), which can differ from the upload's own.
		$stem = pathinfo( wp_basename( $main ), PATHINFO_FILENAME );
		$ext  = pathinfo( wp_basename( $main ), PATHINFO_EXTENSION );
		$pattern = '/^' . preg_quote( $stem, '/' ) . '-\d+x\d+\.' . preg_quote( $ext, '/' ) . '$/i';
		$found   = is_dir( $dir ) ? scandir( $dir ) : array();
		foreach ( (array) $found as $name ) {
			if ( preg_match( $pattern, $name ) ) {
				$names[] = $name;
			}
		}
		foreach ( array_unique( $names ) as $name ) {
			$copy = $dir . $name;
			if ( self::is_output_path( $copy ) && file_exists( $copy ) ) {
				Filereducer_WebP::delete_sibling( $copy );
				wp_delete_file( $copy );
			}
		}
	}

	public static function delete_backup( $id ) {
		foreach ( self::files( $id ) as $path ) {
			Filereducer_WebP::delete_sibling( $path );
		}
		$meta = self::meta( $id );
		$rels = ! empty( $meta['backup_rels'] ) && is_array( $meta['backup_rels'] ) ? $meta['backup_rels'] : array();
		if ( ! $rels ) {
			foreach ( self::files( $id ) as $path ) {
				$rels[] = self::rel( $path );
			}
		}
		foreach ( $rels as $rel ) {
			$rel = ltrim( (string) $rel, '/' );
			if ( $rel ) {
				wp_delete_file( self::backup_dir() . '/' . $rel );
			}
		}
	}

	/**
	 * Shutdown guard: a fatal or a killed request used to leave the row on "Optimizing…".
	 *
	 * @param int $id Attachment ID.
	 */
	public static function release_stuck( $id ) {
		$id      = (int) $id;
		$current = self::meta( $id );
		if ( empty( $current['status'] ) || 'processing' !== $current['status'] ) {
			return;
		}
		$last = error_get_last();
		$dead = is_array( $last ) && in_array( $last['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true );
		$current['status']     = 'failed';
		$current['error']      = $dead ? __( 'Optimization stopped unexpectedly. The original was not changed.', 'filereducer-image-optimizer' ) : __( 'Optimization did not finish. The original was not changed.', 'filereducer-image-optimizer' );
		$current['error_code'] = 'fr_http';
		$current['retryable']  = true;
		self::set_meta( $id, $current );
		delete_transient( self::LOCK . $id );
	}

	private static function fail( $id, $name, $orig, $err, $source, $meta, $code = '' ) {
		$retryable = self::retryable_code( $code );
		$m         = array_merge(
			$meta,
			array(
				'status'     => 'failed',
				'error'      => $err,
				'error_code' => $code,
				'retryable'  => $retryable,
				'attempts'   => ( isset( $meta['attempts'] ) ? (int) $meta['attempts'] : 0 ) + 1,
			)
		);
		self::set_meta( $id, $m );
		Filereducer_History::add( $id, 'failed', array( 'file_name' => $name, 'orig_size' => $orig, 'source' => $source, 'error' => $err ) );
		delete_transient( self::LOCK . $id );
		return self::out( 'failed', $err, $m, $retryable );
	}

	private static function finish_skip( $id, $name, $err, $source, $hist_err ) {
		$m    = array( 'status' => 'skipped', 'error' => $err );
		$file = get_attached_file( $id );
		self::set_meta( $id, $m );
		Filereducer_History::add( $id, 'skipped', array( 'file_name' => $name, 'orig_size' => ( $file && file_exists( $file ) ) ? (int) filesize( $file ) : 0, 'source' => $source, 'error' => $hist_err ) );
		delete_transient( self::LOCK . $id );
		return self::out( 'skipped', $err, $m );
	}

	private static function out( $result, $message, $meta, $retryable = false ) {
		return array(
			'result'    => $result,
			'message'   => $message,
			'meta'      => $meta,
			'retryable' => (bool) $retryable,
		);
	}

	/** Library totals for the dashboard + bulk overview (cached 60s). */
	public static function stats() {
		$cached = get_transient( 'filereducer_stats' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_mime_type mime, COALESCE(m.meta_value,'none') st, COUNT(*) n
				 FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s
				 GROUP BY mime, st",
				self::META_STATUS,
				$wpdb->esc_like( 'image/' ) . '%'
			),
			ARRAY_A
		);
		$sizes = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->postmeta} s ON s.post_id = m.post_id AND s.meta_key = %s AND s.meta_value = 'done' WHERE m.meta_key = %s", self::META_STATUS, self::META ), ARRAY_A );
		$out = array( 'done' => 0, 'eligible' => 0, 'failed' => 0, 'unsupported' => 0, 'skipped' => 0, 'supported' => 0, 'orig' => 0, 'opt' => 0 );
		foreach ( (array) $rows as $r ) {
			$n = (int) $r['n'];
			if ( ! in_array( $r['mime'], self::SUPPORTED, true ) ) {
				$out['unsupported'] += $n;
				continue;
			}
			$out['supported'] += $n;
			if ( 'done' === $r['st'] ) {
				$out['done'] += $n;
			} elseif ( 'failed' === $r['st'] ) {
				$out['failed'] += $n;
			} elseif ( 'skipped' === $r['st'] ) {
				$out['skipped'] += $n;
			} else {
				$out['eligible'] += $n;
			}
		}
		foreach ( (array) $sizes as $s ) {
			$m = maybe_unserialize( $s['meta_value'] );
			if ( is_array( $m ) ) {
				$out['orig'] += isset( $m['orig'] ) ? (int) $m['orig'] : 0;
				$out['opt']  += isset( $m['opt'] ) ? (int) $m['opt'] : 0;
			}
		}
		if ( 0 === $out['orig'] && 0 === $out['opt'] && $out['done'] > 0 ) {
			$sum = $wpdb->get_row( "SELECT COALESCE(SUM(h.orig_size),0) AS orig, COALESCE(SUM(h.opt_size),0) AS opt FROM {$wpdb->prefix}filereducer_history h INNER JOIN (SELECT MAX(id) AS id FROM {$wpdb->prefix}filereducer_history GROUP BY attachment_id) latest ON latest.id = h.id WHERE h.status = 'optimized'", ARRAY_A );
			if ( is_array( $sum ) ) {
				$out['orig'] = (int) $sum['orig'];
				$out['opt']  = (int) $sum['opt'];
			}
		}
		// phpcs:enable
		$out['est'] = self::estimate( $out );
		set_transient( 'filereducer_stats', $out, MINUTE_IN_SECONDS );
		return $out;
	}

	/** Estimated bytes for not-yet-optimized images. */
	private static function estimate( array $stats ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN (%s, %s, %s) AND (m.meta_value IS NULL OR m.meta_value IN ('none','processing')) LIMIT 2000",
				self::META_STATUS,
				self::SUPPORTED[0],
				self::SUPPORTED[1],
				self::SUPPORTED[2]
			)
		);
		$bytes = 0;
		foreach ( $ids as $id ) {
			$f = get_attached_file( $id );
			$bytes += ( $f && file_exists( $f ) ) ? (int) filesize( $f ) : 0;
		}
		return array(
			'before'  => $bytes,
			'counted' => count( $ids ),
		);
	}

	/** IDs ready for bulk, newest first. Already optimized images are left out. $limit 0 means no practical cap. */
	public static function eligible_ids( $include_failed = false, $limit = 0 ) {
		global $wpdb;
		$cap  = $limit > 0 ? (int) $limit : 1000000;
		$jpeg = self::SUPPORTED[0];
		$png  = self::SUPPORTED[1];
		$webp = self::SUPPORTED[2];
		if ( $include_failed ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN (%s, %s, %s) AND (m.meta_value IS NULL OR m.meta_value IN (%s, %s, %s)) ORDER BY p.ID DESC LIMIT %d", self::META_STATUS, $jpeg, $png, $webp, 'none', 'failed', 'processing', $cap ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN (%s, %s, %s) AND (m.meta_value IS NULL OR m.meta_value IN (%s, %s)) ORDER BY p.ID DESC LIMIT %d", self::META_STATUS, $jpeg, $png, $webp, 'none', 'processing', $cap ) );
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Keep the upload path. A later toggle must not treat the FileReducer copy as the original.
	 *
	 * @param array  $meta     Meta from before this optimize.
	 * @param string $current  Relative path of the file that was just read.
	 * @param bool   $placed   A compressed copy was written on this run.
	 */
	private static function remember_original( array $meta, $current, $placed ) {
		$saved = isset( $meta['original_file'] ) ? ltrim( str_replace( '\\', '/', (string) $meta['original_file'] ), '/' ) : '';
		if ( '' !== $saved && self::rel_ok( $saved ) && ! self::is_output_path( self::path_from_rel( $saved ) ) ) {
			return $saved;
		}
		$current = ltrim( str_replace( '\\', '/', (string) $current ), '/' );
		if ( $placed && self::rel_ok( $current ) && ! self::is_output_path( self::path_from_rel( $current ) ) ) {
			return $current;
		}
		return '';
	}

	private static function rel_ok( $rel ) {
		return '' !== $rel && false === strpos( $rel, '..' );
	}

	private static function path_from_rel( $rel ) {
		$uploads = wp_get_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
	}

	/**
	 * Point already compressed images at the compressed file, or back at the original.
	 * No API request and no extra file is written over the upload.
	 *
	 * @param bool $serve True when "Use compressed URLs" is on.
	 */
	public static function apply_serving( $serve ) {
		update_option(
			self::SERVE_QUEUE,
			array(
				'serve' => (bool) $serve,
				'ids'   => self::done_ids(),
			),
			false
		);
		if ( ! wp_next_scheduled( self::SERVE_HOOK ) ) {
			wp_schedule_event( time() + 15, 'filereducer_minute', self::SERVE_HOOK );
		}
		return self::serve_tick( 8 );
	}

	/** Continue a URL toggle that did not finish in the settings request. */
	public static function serve_cron() {
		$state = self::serve_tick( 20 );
		if ( empty( $state['left'] ) ) {
			wp_clear_scheduled_hook( self::SERVE_HOOK );
		}
	}

	/**
	 * Point a time-boxed batch at the compressed URL or back at the original.
	 *
	 * @param int $budget Seconds. At least one image is handled.
	 * @return array{left:int}
	 */
	public static function serve_tick( $budget = 8 ) {
		if ( get_transient( self::SERVE_LOCK ) ) {
			return array( 'left' => self::serve_left() );
		}
		set_transient( self::SERVE_LOCK, 1, 60 );
		$queue = get_option( self::SERVE_QUEUE );
		$ids   = ( is_array( $queue ) && isset( $queue['ids'] ) && is_array( $queue['ids'] ) ) ? $queue['ids'] : array();
		$serve = is_array( $queue ) && ! empty( $queue['serve'] );
		$start = time();
		$done  = 0;
		while ( $ids && $done < 25 && ( 0 === $done || time() - $start < $budget ) ) {
			$id = (int) array_shift( $ids );
			if ( $serve ) {
				self::serve_compressed( $id );
			} else {
				self::serve_original( $id );
			}
			$done++;
		}
		if ( $ids ) {
			update_option( self::SERVE_QUEUE, array( 'serve' => $serve, 'ids' => array_values( $ids ) ), false );
		} else {
			delete_option( self::SERVE_QUEUE );
			wp_clear_scheduled_hook( self::SERVE_HOOK );
		}
		delete_transient( self::SERVE_LOCK );
		delete_transient( 'filereducer_stats' );
		return array( 'left' => count( $ids ) );
	}

	public static function serve_left() {
		$queue = get_option( self::SERVE_QUEUE );
		return ( is_array( $queue ) && ! empty( $queue['ids'] ) && is_array( $queue['ids'] ) ) ? count( $queue['ids'] ) : 0;
	}

	/** True when the original upload is still on disk and Restore can point at it. */
	public static function original_ready( array $meta ) {
		$original = isset( $meta['original_file'] ) ? ltrim( str_replace( '\\', '/', (string) $meta['original_file'] ), '/' ) : '';
		if ( ! self::rel_ok( $original ) ) {
			return false;
		}
		$path = self::path_from_rel( $original );
		return ! self::is_output_path( $path ) && is_readable( $path );
	}

	/**
	 * Thumbnail metadata is built in wp-admin. Cron and the settings request do not load that file.
	 * The include stays next to the only function this plugin calls from it.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $file Absolute path of the image to read.
	 * @return array|false
	 */
	private static function generated_metadata( $id, $file ) {
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		return wp_generate_attachment_metadata( $id, $file );
	}

	/** Point one finished image at its compressed copy. The upload stays in place. */
	private static function serve_compressed( $id ) {
		$meta = self::meta( $id );
		if ( 'done' !== $meta['status'] ) {
			return;
		}
		$main = get_attached_file( $id, true );
		if ( ! $main || self::is_output_path( $main ) ) {
			return;
		}
		$original = self::rel( $main );
		if ( ! self::rel_ok( $original ) ) {
			return;
		}
		$compressed = trailingslashit( self::output_dir_for( $id, $main ) ) . wp_basename( $main );
		if ( ! self::is_output_path( $compressed ) || ! is_readable( $compressed ) ) {
			return;
		}
		if ( empty( $meta['library_meta'] ) || ! is_array( $meta['library_meta'] ) ) {
			$current = wp_get_attachment_metadata( $id );
			if ( is_array( $current ) ) {
				$meta['library_meta'] = $current;
			}
		}
		$meta['original_file'] = $original;
		$from                  = array();
		foreach ( self::files( $id ) as $path ) {
			$from[] = self::rel( $path );
		}
		$generated = self::generated_metadata( $id, $compressed );
		if ( ! is_array( $generated ) ) {
			return;
		}
		$served            = self::rel( $compressed );
		$generated['file'] = $served;
		update_attached_file( $id, $served );
		wp_update_attachment_metadata( $id, $generated );
		self::point_urls( $from, dirname( $served ), $served );
		if ( ! empty( Filereducer_Settings::all()['webp'] ) ) {
			$meta['webp'] = self::refresh_webp( $id );
		}
		self::set_meta( $id, $meta );
	}

	/** Point one finished image back at the file that was uploaded. The compressed copy stays. */
	private static function serve_original( $id ) {
		$meta     = self::meta( $id );
		$original = isset( $meta['original_file'] ) ? ltrim( str_replace( '\\', '/', (string) $meta['original_file'] ), '/' ) : '';
		$main     = get_attached_file( $id, true );
		if ( 'done' !== $meta['status'] || ! $main || ! self::is_output_path( $main ) || ! self::rel_ok( $original ) ) {
			return;
		}
		$orig_path = self::path_from_rel( $original );
		if ( self::is_output_path( $orig_path ) || ! is_readable( $orig_path ) ) {
			return;
		}
		$from = array();
		foreach ( self::files( $id ) as $path ) {
			if ( self::is_output_path( $path ) ) {
				$from[] = self::rel( $path );
			}
		}
		update_attached_file( $id, $original );
		if ( ! empty( $meta['library_meta'] ) && is_array( $meta['library_meta'] ) ) {
			$restored         = $meta['library_meta'];
			$restored['file'] = $original;
			wp_update_attachment_metadata( $id, $restored );
		} else {
			$wpmeta = wp_get_attachment_metadata( $id );
			if ( is_array( $wpmeta ) ) {
				$wpmeta['file'] = $original;
				if ( ! empty( $meta['orig_w'] ) ) {
					$wpmeta['width']    = (int) $meta['orig_w'];
					$wpmeta['height']   = (int) $meta['orig_h'];
					$wpmeta['filesize'] = (int) $meta['orig'];
				}
				if ( ! empty( $wpmeta['sizes'] ) && is_array( $wpmeta['sizes'] ) ) {
					$dir = trailingslashit( dirname( $orig_path ) );
					foreach ( $wpmeta['sizes'] as $size => $info ) {
						if ( empty( $info['file'] ) || ! is_readable( $dir . $info['file'] ) ) {
							unset( $wpmeta['sizes'][ $size ] );
						}
					}
				}
				wp_update_attachment_metadata( $id, $wpmeta );
			}
		}
		self::point_urls( $from, dirname( $original ), $original );
		if ( ! empty( Filereducer_Settings::all()['webp'] ) ) {
			$meta['webp'] = self::refresh_webp( $id );
		}
		self::set_meta( $id, $meta );
	}

	/** Rebuild the local WebP copies for whatever file the attachment points at now. */
	private static function refresh_webp( $id ) {
		$settings = Filereducer_Settings::all();
		if ( empty( $settings['webp'] ) || 'image/webp' === get_post_mime_type( $id ) ) {
			return false;
		}
		$files   = self::files( $id );
		$quality = Filereducer_Settings::quality( $settings['preset'] );
		$full    = isset( $files['full'] ) ? $files['full'] : '';
		if ( ! $full || ! self::write_webp_sibling( self::webp_source( $id, $full ), $quality ) ) {
			return false;
		}
		foreach ( $files as $size => $path ) {
			if ( 'full' !== $size && $path !== $full ) {
				self::write_webp_sibling( self::webp_source( $id, $path ), $quality );
			}
		}
		return true;
	}

	/**
	 * WebP turned on after images were compressed: build their WebP copies on
	 * this server (no API request, no credit). Turned off: nothing is served,
	 * the files stay so turning it on again is instant.
	 *
	 * @param bool $on New WebP setting.
	 * @return array{left:int}
	 */
	public static function apply_webp( $on ) {
		if ( ! $on ) {
			delete_option( self::WEBP_QUEUE );
			wp_clear_scheduled_hook( self::WEBP_HOOK );
			return array( 'left' => 0 );
		}
		$ids = array();
		foreach ( self::done_ids() as $id ) {
			if ( self::webp_missing( $id ) ) {
				$ids[] = $id;
			}
		}
		if ( ! $ids ) {
			return array( 'left' => 0 );
		}
		update_option( self::WEBP_QUEUE, $ids, false );
		if ( ! wp_next_scheduled( self::WEBP_HOOK ) ) {
			wp_schedule_event( time() + 15, 'filereducer_minute', self::WEBP_HOOK );
		}
		return self::webp_tick( 8 );
	}

	/** Continue a WebP backfill that did not finish in the settings request. */
	public static function webp_cron() {
		$state = self::webp_tick( 20 );
		if ( empty( $state['left'] ) ) {
			wp_clear_scheduled_hook( self::WEBP_HOOK );
		}
	}

	/**
	 * Build WebP copies for a time-boxed batch.
	 *
	 * @param int $budget Seconds. At least one image is handled.
	 * @return array{left:int}
	 */
	public static function webp_tick( $budget = 8 ) {
		if ( get_transient( self::WEBP_LOCK ) ) {
			return array( 'left' => self::webp_left() );
		}
		set_transient( self::WEBP_LOCK, 1, 60 );
		$queue = get_option( self::WEBP_QUEUE );
		$ids   = is_array( $queue ) ? array_values( $queue ) : array();
		$on    = (bool) Filereducer_Settings::get( 'webp' );
		$start = time();
		$done  = 0;
		while ( $on && $ids && $done < 25 && ( 0 === $done || time() - $start < $budget ) ) {
			$id = (int) array_shift( $ids );
			$m  = self::meta( $id );
			if ( 'done' === $m['status'] && self::webp_missing( $id ) ) {
				$m['webp'] = self::refresh_webp( $id );
				self::set_meta( $id, $m );
			}
			$done++;
		}
		if ( $on && $ids ) {
			update_option( self::WEBP_QUEUE, $ids, false );
		} else {
			$ids = array();
			delete_option( self::WEBP_QUEUE );
			wp_clear_scheduled_hook( self::WEBP_HOOK );
		}
		delete_transient( self::WEBP_LOCK );
		return array( 'left' => count( $ids ) );
	}

	/** No WebP copy yet, or none under the current file name. */
	private static function webp_missing( $id ) {
		if ( 'image/webp' === get_post_mime_type( $id ) ) {
			return false;
		}
		$m = self::meta( $id );
		if ( empty( $m['webp'] ) ) {
			return true;
		}
		$files = self::files( $id );
		return empty( $files['full'] ) || ! file_exists( Filereducer_WebP::sibling( $files['full'] ) );
	}

	public static function webp_left() {
		$queue = get_option( self::WEBP_QUEUE );
		return is_array( $queue ) ? count( $queue ) : 0;
	}

	/** Attachments that finished optimization. */
	public static function done_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'done'", self::META_STATUS ) );
		return array_map( 'intval', $ids );
	}

	public static function failed_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'failed'", self::META_STATUS ) ) );
	}
}
