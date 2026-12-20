<?php
defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI: wp filereducer <connect|status|optimize|bulk|restore|disconnect>
 */
class Filereducer_CLI {

	/**
	 * Connect this site with an API key.
	 *
	 * ## OPTIONS
	 * <key>
	 * : fr_live_… or fr_test_… key from filereducer.com → API Keys.
	 */
	public function connect( $args ) {
		$key = trim( $args[0] );
		if ( ! Filereducer_Credentials::is_valid_format( $key ) ) {
			WP_CLI::error( 'Keys start with fr_live_ followed by the secret from API Keys.' );
		}
		$res = ( new Filereducer_Api_Client( $key ) )->verify_key();
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		if ( ! Filereducer_Credentials::save( 'account', $key, isset( $res['email'] ) ? $res['email'] : '' ) ) {
			WP_CLI::error( 'OpenSSL or Sodium is required to store the API key.' );
		}
		WP_CLI::success( 'Connected to FileReducer.' );
	}

	/** Show plan, credits and library stats. */
	public function status() {
		$u = Filereducer_Account::usage( true );
		$s = Filereducer_Optimizer::stats();
		WP_CLI::line( 'Key:        ' . Filereducer_Credentials::type() );
		if ( $u ) {
			WP_CLI::line( 'Plan:       ' . $u['plan_name'] );
			WP_CLI::line( 'Credits:    ' . ( $u['limit'] - $u['used'] ) . ' / ' . $u['limit'] );
		}
		WP_CLI::line( sprintf( 'Library:    %d optimized, %d ready, %d failed, %d unsupported', $s['done'], $s['eligible'], $s['failed'], $s['unsupported'] ) );
	}

	/**
	 * Optimize one or more attachments.
	 *
	 * ## OPTIONS
	 * <id>...
	 * : Attachment IDs.
	 */
	public function optimize( $args ) {
		foreach ( $args as $id ) {
			$r = Filereducer_Optimizer::optimize( (int) $id, 'cli' );
			WP_CLI::line( "#{$id}: {$r['result']} {$r['message']}" );
			if ( 'no_credits' === $r['result'] ) {
				WP_CLI::error( 'Out of credits.' );
			}
		}
	}

	/** Optimize every eligible image (runs in the foreground). */
	public function bulk() {
		Filereducer_Bulk::start();
		$b = Filereducer_Bulk::get();
		if ( 'running' !== $b['state'] ) {
			WP_CLI::success( 'Nothing to optimize.' );
			return;
		}
		$bar = \WP_CLI\Utils\make_progress_bar( 'Optimizing', $b['total'] );
		$done = 0;
		while ( 'running' === $b['state'] ) {
			if ( $b['next_at'] > time() ) {
				sleep( max( 1, $b['next_at'] - time() ) );
			}
			$b = Filereducer_Bulk::tick( 0 );
			for ( ; $done < $b['processed']; $done++ ) {
				$bar->tick();
			}
		}
		$bar->finish();
		WP_CLI::success( sprintf( '%d optimized, %d failed. State: %s', $b['ok'], $b['failed'], $b['state'] ) );
	}

	/**
	 * Restore originals.
	 *
	 * ## OPTIONS
	 * <id>...
	 * : Attachment IDs.
	 */
	public function restore( $args ) {
		foreach ( $args as $id ) {
			$r = Filereducer_Optimizer::restore( (int) $id );
			WP_CLI::line( "#{$id}: " . ( is_wp_error( $r ) ? $r->get_error_message() : 'restored' ) );
		}
	}

	/** Remove the stored key. */
	public function disconnect() {
		Filereducer_Bulk::cancel();
		Filereducer_Credentials::clear();
		WP_CLI::success( 'Disconnected. Optimized images and backups were kept.' );
	}
}
