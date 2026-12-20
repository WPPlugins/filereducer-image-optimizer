<?php
defined( 'ABSPATH' ) || exit;

class Filereducer_Installer {

	public static function activate() {
		self::create_tables();
		if ( false === get_option( Filereducer_Settings::OPTION ) ) {
			add_option( Filereducer_Settings::OPTION, Filereducer_Settings::defaults(), '', false );
		}
		update_option( 'filereducer_db_version', FILEREDUCER_DB_VERSION, false );
	}

	public static function deactivate() {
		// wp_unschedule_hook() also removes events scheduled with arguments
		// (auto-optimize is queued once per attachment ID).
		wp_unschedule_hook( Filereducer_Bulk::CRON_HOOK );
		wp_unschedule_hook( Filereducer_Media::AUTO_HOOK );
		wp_unschedule_hook( Filereducer_Optimizer::SERVE_HOOK );
		wp_unschedule_hook( Filereducer_Optimizer::WEBP_HOOK );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'filereducer_db_version' ) !== FILEREDUCER_DB_VERSION ) {
			self::create_tables();
			update_option( 'filereducer_db_version', FILEREDUCER_DB_VERSION, false );
		}
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = Filereducer_History::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			file_name varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT '',
			source varchar(20) NOT NULL DEFAULT 'manual',
			orig_size bigint(20) unsigned NOT NULL DEFAULT 0,
			opt_size bigint(20) unsigned NOT NULL DEFAULT 0,
			job_ref varchar(64) NOT NULL DEFAULT '',
			error text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY attachment_id (attachment_id),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset};";
		dbDelta( $sql );
	}
}
