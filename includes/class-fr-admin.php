<?php
defined( 'ABSPATH' ) || exit;

class Filereducer_Admin {
	const SLUG = 'filereducer';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_connect_return' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FILEREDUCER_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'revoked_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'connect_notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'dismiss_connect_notice' ) );
	}

	/**
	 * One notice on the Plugins screen until the site is connected.
	 * Admins only, and each admin can dismiss it for good.
	 */
	public static function connect_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( Filereducer_Credentials::get() || get_user_meta( get_current_user_id(), 'filereducer_connect_notice_dismissed', true ) ) {
			return;
		}
		$dismiss = wp_nonce_url( add_query_arg( 'filereducer_dismiss_connect', 1, admin_url( 'plugins.php' ) ), 'filereducer_dismiss_connect' );
		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p><p style="display:flex;align-items:center;gap:12px"><a class="button button-primary" href="%3$s">%4$s</a><a href="%5$s">%6$s</a></p></div>',
			esc_html__( 'FileReducer is installed.', 'filereducer-image-optimizer' ),
			esc_html__( 'Connect your account to start compressing your images.', 'filereducer-image-optimizer' ),
			esc_url( admin_url( 'options-general.php?page=' . self::SLUG . '&tab=account' ) ),
			esc_html__( 'Connect FileReducer', 'filereducer-image-optimizer' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'filereducer-image-optimizer' )
		);
	}

	public static function dismiss_connect_notice() {
		if ( ! isset( $_GET['filereducer_dismiss_connect'] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
			return;
		}
		check_admin_referer( 'filereducer_dismiss_connect' );
		update_user_meta( get_current_user_id(), 'filereducer_connect_notice_dismissed', 1 );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	public static function menu() {
		add_options_page( __( 'FileReducer', 'filereducer-image-optimizer' ), __( 'FileReducer', 'filereducer-image-optimizer' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::SLUG . '&tab=settings' ) ) . '">' . esc_html__( 'Settings', 'filereducer-image-optimizer' ) . '</a>' );
		return $links;
	}

	public static function handle_connect_return() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified via one-time state.
		$returning = isset( $_GET['fr_connect'] ) || isset( $_GET['fr_code'] ) || isset( $_GET['code'] );
		if ( ! isset( $_GET['page'] ) || self::SLUG !== $_GET['page'] || ! $returning || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$code = '';
		if ( isset( $_GET['fr_code'] ) ) {
			$code = sanitize_text_field( wp_unslash( $_GET['fr_code'] ) );
		} elseif ( isset( $_GET['code'] ) ) {
			$code = sanitize_text_field( wp_unslash( $_GET['code'] ) );
		}
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable
		$flag = 'connected';
		if ( $error || ! $code ) {
			$flag = 'cancelled';
		} else {
			$r = Filereducer_Rest::finish_connect( $code, $state );
			if ( is_wp_error( $r ) ) {
				$flag = 'error';
				set_transient( 'filereducer_connect_error', $r->get_error_message(), 60 );
			}
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::SLUG . '&tab=account&fr_notice=' . $flag ) );
		exit;
	}

	public static function revoked_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'upload' !== $screen->id || ! get_option( 'filereducer_revoked' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'FileReducer could not authenticate this site. Reconnect to resume optimization.', 'filereducer-image-optimizer' ),
			esc_url( admin_url( 'options-general.php?page=' . self::SLUG . '&fr_reconnect=1' ) ),
			esc_html__( 'Reconnect', 'filereducer-image-optimizer' )
		);
	}

	/**
	 * Asset version: plugin version plus the file's change time, so browsers
	 * load a changed file even when the plugin version stays the same.
	 *
	 * @param string $rel Path relative to the plugin folder.
	 * @return string
	 */
	public static function asset_ver( $rel ) {
		$file = FILEREDUCER_DIR . $rel;
		$time = file_exists( $file ) ? filemtime( $file ) : false;
		return $time ? FILEREDUCER_VERSION . '.' . $time : FILEREDUCER_VERSION;
	}

	public static function assets( $hook ) {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'filereducer-admin', FILEREDUCER_URL . 'assets/css/admin.css', array(), self::asset_ver( 'assets/css/admin.css' ) );
		wp_enqueue_script( 'filereducer-ui', FILEREDUCER_URL . 'assets/js/admin-ui.js', array( 'wp-i18n' ), self::asset_ver( 'assets/js/admin-ui.js' ), true );
		wp_enqueue_script( 'filereducer-views', FILEREDUCER_URL . 'assets/js/admin-views.js', array( 'filereducer-ui' ), self::asset_ver( 'assets/js/admin-views.js' ), true );
		wp_enqueue_script( 'filereducer-views-2', FILEREDUCER_URL . 'assets/js/admin-views-2.js', array( 'filereducer-views' ), self::asset_ver( 'assets/js/admin-views-2.js' ), true );
		wp_enqueue_script( 'filereducer-app', FILEREDUCER_URL . 'assets/js/admin-app.js', array( 'filereducer-views-2' ), self::asset_ver( 'assets/js/admin-app.js' ), true );
		foreach ( array( 'filereducer-ui', 'filereducer-views', 'filereducer-views-2', 'filereducer-app' ) as $fr_handle ) {
			wp_set_script_translations( $fr_handle, 'filereducer-image-optimizer', FILEREDUCER_DIR . 'languages' );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab       = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dash';
		$notice    = isset( $_GET['fr_notice'] ) ? sanitize_key( wp_unslash( $_GET['fr_notice'] ) ) : '';
		$reconnect = isset( $_GET['fr_reconnect'] );
		// phpcs:enable
		$err = get_transient( 'filereducer_connect_error' );
		delete_transient( 'filereducer_connect_error' );

		wp_localize_script(
			'filereducer-app',
			'FileReducerBoot',
			array(
				'root'    => esc_url_raw( rest_url( Filereducer_Rest::NS . '/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'logo'    => FILEREDUCER_URL . 'assets/img/logo-icon.png',
				'tab'     => $tab,
				'notice'    => $notice,
				'reconnect' => $reconnect,
				'error'   => $err ? $err : '',
				'pageUrl' => admin_url( 'options-general.php?page=' . self::SLUG ),
				'version' => FILEREDUCER_VERSION,
				'state'   => Filereducer_Rest::payload(),
			)
		);
	}

	public static function render() {
		echo '<div class="wrap fr-wrap"><h1 class="screen-reader-text">' . esc_html__( 'FileReducer', 'filereducer-image-optimizer' ) . '</h1><div id="filereducer-app" class="fr-app"><div class="fr-container fr-content"><span class="fr-spinner fr-spinner--lg"></span></div></div>';
		echo '<noscript><p>' . esc_html__( 'FileReducer needs JavaScript enabled.', 'filereducer-image-optimizer' ) . '</p></noscript></div>';
	}
}
