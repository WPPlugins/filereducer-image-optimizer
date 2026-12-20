<?php
/**
 * Plugin Name:       FileReducer – Image Optimizer
 * Plugin URI:        https://filereducer.com/en/docs/wordpress-plugin
 * Description:       Official plugin for the FileReducer service. Compress Media Library images with your FileReducer account.
 * Version:           1.0.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            FileReducer
 * Author URI:        https://filereducer.com/en
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       filereducer-image-optimizer
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'FILEREDUCER_VERSION', '1.0.2' );
define( 'FILEREDUCER_FILE', __FILE__ );
define( 'FILEREDUCER_DIR', plugin_dir_path( __FILE__ ) );
define( 'FILEREDUCER_URL', plugin_dir_url( __FILE__ ) );
define( 'FILEREDUCER_DB_VERSION', '1' );

if ( ! defined( 'FILEREDUCER_API_BASE' ) ) {
	define( 'FILEREDUCER_API_BASE', 'https://api.filereducer.com/v1' );
}
if ( ! defined( 'FILEREDUCER_APP_BASE' ) ) {
	define( 'FILEREDUCER_APP_BASE', 'https://filereducer.com' );
}
if ( ! defined( 'FILEREDUCER_ACCOUNT_BASE' ) ) {
	define( 'FILEREDUCER_ACCOUNT_BASE', 'https://app.filereducer.com' );
}

require_once FILEREDUCER_DIR . 'includes/class-fr-settings.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-credentials.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-history.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-api-client.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-account.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-plans.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-optimizer.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-bulk.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-media.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-webp.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-rest.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-admin.php';
require_once FILEREDUCER_DIR . 'includes/class-fr-installer.php';

register_activation_hook( __FILE__, array( 'Filereducer_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Filereducer_Installer', 'deactivate' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once FILEREDUCER_DIR . 'includes/class-fr-cli.php';
	WP_CLI::add_command( 'filereducer', 'Filereducer_CLI' );
}

add_action(
	'plugins_loaded',
	function () {
		Filereducer_Installer::maybe_upgrade();
		add_action( Filereducer_Optimizer::SERVE_HOOK, array( 'Filereducer_Optimizer', 'serve_cron' ) );
		add_action( Filereducer_Optimizer::WEBP_HOOK, array( 'Filereducer_Optimizer', 'webp_cron' ) );
		Filereducer_Bulk::init();
		Filereducer_Media::init();
		Filereducer_WebP::init();
		Filereducer_Rest::init();
		if ( is_admin() ) {
			Filereducer_Admin::init();
		}
	}
);
