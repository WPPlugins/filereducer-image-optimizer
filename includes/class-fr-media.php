<?php
defined( 'ABSPATH' ) || exit;

/**
 * Media Library integration: "FileReducer" column (list mode), attachment
 * details field (grid mode / edit screen) and auto-optimize on upload.
 * Uploads are never blocked: optimization is queued via WP-Cron.
 */
class Filereducer_Media {
	const AUTO_HOOK = 'filereducer_auto_optimize';

	/** One sweep per request after the site key exists. */
	private static $released = false;

	public static function init() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_upload' ), 99, 2 );
		add_action( self::AUTO_HOOK, array( __CLASS__, 'run_auto' ) );
		add_action( 'delete_attachment', array( 'Filereducer_Optimizer', 'delete_attachment_files' ) );
		add_action( 'add_attachment', array( __CLASS__, 'flush_stats' ) );
		add_action( 'deleted_post', array( __CLASS__, 'flush_stats' ) );
		if ( is_admin() ) {
			add_filter( 'manage_media_columns', array( __CLASS__, 'column' ) );
			add_action( 'manage_media_custom_column', array( __CLASS__, 'column_cell' ), 10, 2 );
			add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'fields' ), 10, 2 );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		}
	}

	/** Library totals are cached for a minute; a new or deleted image changes them. */
	public static function flush_stats() {
		delete_transient( 'filereducer_stats' );
	}

	public static function on_upload( $metadata, $id ) {
		$s = Filereducer_Settings::all();
		if ( $s['auto'] && '' !== Filereducer_Credentials::key() && in_array( get_post_mime_type( $id ), Filereducer_Optimizer::SUPPORTED, true ) ) {
			$m = Filereducer_Optimizer::meta( $id );
			if ( 'none' === $m['status'] ) {
				$m['status'] = 'queued';
				Filereducer_Optimizer::set_meta( $id, $m );
				wp_schedule_single_event( time() + 5, self::AUTO_HOOK, array( (int) $id ) );
			}
		}
		return $metadata;
	}

	public static function run_auto( $id ) {
		$id = (int) $id;
		$m  = Filereducer_Optimizer::meta( $id );
		if ( 'queued' === $m['status'] ) {
			$m['status'] = 'none';
			Filereducer_Optimizer::set_meta( $id, $m );
		}
		Filereducer_Optimizer::optimize( $id, 'auto' );
	}

	public static function column( $cols ) {
		$cols['filereducer'] = esc_html__( 'FileReducer', 'filereducer-image-optimizer' );
		return $cols;
	}

	public static function column_cell( $col, $id ) {
		if ( 'filereducer' !== $col ) {
			return;
		}
		echo self::cell_html( $id ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
	}

	public static function fields( $fields, $post ) {
		if ( 0 === strpos( (string) $post->post_mime_type, 'image/' ) ) {
			$fields['filereducer'] = array(
				'label' => __( 'FileReducer', 'filereducer-image-optimizer' ),
				'input' => 'html',
				'html'  => self::cell_html( $post->ID ),
			);
		}
		return $fields;
	}

	public static function fmt( $b ) {
		return $b >= 1048576 ? number_format_i18n( $b / 1048576, 1 ) . ' MB' : max( 1, round( $b / 1024 ) ) . ' KB';
	}

	/** No site key yet, including rows saved before the shorter copy. */
	private static function needs_connect( array $m ) {
		$code = isset( $m['error_code'] ) ? (string) $m['error_code'] : '';
		if ( 'fr_connect' === $code ) {
			return true;
		}
		$error = isset( $m['error'] ) ? (string) $m['error'] : '';
		return 'fr_auth' === $code && 'Connect this site to FileReducer to save the compressed image. The original was not changed.' === $error;
	}

	/**
	 * A failed row keeps its error until something clears it. Connecting the
	 * site does that: auto-optimize queues the image, otherwise it becomes
	 * Not optimized so the button shows.
	 */
	public static function release_unconnected() {
		if ( self::$released || '' === Filereducer_Credentials::key() ) {
			return;
		}
		self::$released = true;
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'failed'", Filereducer_Optimizer::META_STATUS ) );
		$auto = (bool) Filereducer_Settings::get( 'auto' );
		foreach ( $ids as $raw ) {
			$id = (int) $raw;
			$m  = Filereducer_Optimizer::meta( $id );
			if ( ! self::needs_connect( $m ) ) {
				continue;
			}
			if ( $auto && in_array( get_post_mime_type( $id ), Filereducer_Optimizer::SUPPORTED, true ) ) {
				$m['status']     = 'queued';
				$m['error']      = '';
				$m['error_code'] = '';
				Filereducer_Optimizer::set_meta( $id, $m );
				wp_schedule_single_event( time() + 5, self::AUTO_HOOK, array( $id ) );
				continue;
			}
			Filereducer_Optimizer::set_meta(
				$id,
				array(
					'status'   => 'none',
					'attempts' => isset( $m['attempts'] ) ? $m['attempts'] : 0,
				)
			);
		}
	}

	/** Renders the status cell. Same markup is returned by REST after actions. */
	public static function cell_html( $id ) {
		self::release_unconnected();
		$id   = (int) $id;
		$m    = Filereducer_Optimizer::meta( $id );
		$st   = $m['status'];
		$mime = get_post_mime_type( $id );
		$out  = '<div class="fr-media-cell" data-fr-id="' . esc_attr( $id ) . '" data-fr-status="' . esc_attr( $st ) . '">';
		if ( 0 !== strpos( (string) $mime, 'image/' ) ) {
			return $out . '<span class="fr-mc-muted">—</span></div>';
		}
		if ( ! in_array( $mime, Filereducer_Optimizer::SUPPORTED, true ) && 'skipped' !== $st ) {
			$st         = 'skipped';
			$m['error'] = __( 'Format isn’t supported.', 'filereducer-image-optimizer' );
		}
		switch ( $st ) {
			case 'queued':
			case 'processing':
				$out .= '<span class="fr-mc-busy"><span class="fr-mc-spin"></span>' . esc_html( 'queued' === $st ? __( 'Queued…', 'filereducer-image-optimizer' ) : __( 'Optimizing…', 'filereducer-image-optimizer' ) ) . '</span>';
				break;
			case 'done':
				$orig = isset( $m['orig'] ) ? (int) $m['orig'] : 0;
				$opt  = isset( $m['opt'] ) ? (int) $m['opt'] : 0;
				$pct  = $orig ? round( ( 1 - $opt / $orig ) * 100 ) : 0;
				$out .= '<span class="fr-mc-row"><span class="fr-mc-pill">−' . esc_html( $pct ) . '%</span><span class="fr-mc-sizes">' . esc_html( self::fmt( $orig ) . ' → ' . self::fmt( $opt ) ) . '</span></span>';
				if ( ! empty( $m['webp'] ) && Filereducer_Settings::get( 'webp' ) ) {
					$out .= '<span class="fr-mc-muted">' . esc_html__( 'WebP copy served', 'filereducer-image-optimizer' ) . '</span>';
				}
				if ( Filereducer_Optimizer::original_ready( $m ) ) {
					$out .= '<button type="button" class="fr-mc-link" data-fr-action="restore">' . esc_html__( 'Restore', 'filereducer-image-optimizer' ) . '</button>';
				}
				break;
			case 'failed':
				$connect = self::needs_connect( $m );
				$out    .= '<span class="fr-mc-err">' . esc_html( $connect ? __( 'Not connected. Original unchanged.', 'filereducer-image-optimizer' ) : $m['error'] );
				// Plugin screen only. An external link in the Media Library is not allowed.
				if ( $connect && current_user_can( 'manage_options' ) ) {
					$out .= ' <a class="fr-mc-link" href="' . esc_url( admin_url( 'options-general.php?page=filereducer&tab=account' ) ) . '">' . esc_html__( 'Connect', 'filereducer-image-optimizer' ) . '</a>';
				}
				$out .= '</span>';
				if ( Filereducer_Optimizer::can_retry( $m ) ) {
					$out .= '<button type="button" class="button button-small" data-fr-action="optimize">' . esc_html__( 'Retry', 'filereducer-image-optimizer' ) . '</button>';
				}
				break;
			case 'skipped':
				$out .= '<span class="fr-mc-muted">' . esc_html( $m['error'] ) . '</span>';
				break;
			default:
				$out .= '<span class="fr-mc-muted">' . esc_html__( 'Not optimized', 'filereducer-image-optimizer' ) . '</span><button type="button" class="button button-small" data-fr-action="optimize">' . esc_html__( 'Optimize', 'filereducer-image-optimizer' ) . '</button>';
		}
		return $out . '</div>';
	}

	public static function assets( $hook ) {
		if ( ! in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'filereducer-media', FILEREDUCER_URL . 'assets/css/media.css', array(), Filereducer_Admin::asset_ver( 'assets/css/media.css' ) );
		wp_enqueue_script( 'filereducer-media', FILEREDUCER_URL . 'assets/js/media.js', array( 'wp-i18n' ), Filereducer_Admin::asset_ver( 'assets/js/media.js' ), true );
		wp_set_script_translations( 'filereducer-media', 'filereducer-image-optimizer', FILEREDUCER_DIR . 'languages' );
		wp_localize_script(
			'filereducer-media',
			'FileReducerMedia',
			array(
				'root'      => esc_url_raw( rest_url( 'filereducer/v1/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'started'   => true,
				'dashboard' => admin_url( 'options-general.php?page=filereducer' ),
				'i18n'      => array(
					'optimizing' => __( 'Optimizing…', 'filereducer-image-optimizer' ),
					'restoring'  => __( 'Restoring…', 'filereducer-image-optimizer' ),
					'start'      => __( 'Start FileReducer on its Dashboard to optimize images. Open it now?', 'filereducer-image-optimizer' ),
					'error'      => __( 'Something went wrong. Please try again.', 'filereducer-image-optimizer' ),
					'session'    => __( 'The admin session expired. Reload this page and try again.', 'filereducer-image-optimizer' ),
					'timeout'    => __( 'The server stopped the request before it finished. Try again.', 'filereducer-image-optimizer' ),
					'notJson'    => __( 'WordPress returned a page instead of data. Reload this page and try again.', 'filereducer-image-optimizer' ),
					'more'       => __( 'Open FileReducer to get more credits?', 'filereducer-image-optimizer' ),
				),
			)
		);
	}
}
