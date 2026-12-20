<?php
defined( 'ABSPATH' ) || exit;

class Filereducer_History {
	const STATUSES = array( 'optimized', 'failed', 'restored', 'skipped' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'filereducer_history';
	}

	/**
	 * One row per image. A retry updates that row instead of adding another
	 * Failed line for the same attachment.
	 */
	public static function add( $attachment_id, $status, array $data = array() ) {
		global $wpdb;
		$attachment_id = (int) $attachment_id;
		$table         = $wpdb->prefix . 'filereducer_history';
		$row           = array(
			'attachment_id' => $attachment_id,
			'file_name'     => isset( $data['file_name'] ) ? substr( (string) $data['file_name'], 0, 255 ) : '',
			'status'        => $status,
			'source'        => isset( $data['source'] ) ? $data['source'] : 'manual',
			'orig_size'     => isset( $data['orig_size'] ) ? (int) $data['orig_size'] : 0,
			'opt_size'      => isset( $data['opt_size'] ) ? (int) $data['opt_size'] : 0,
			'job_ref'       => isset( $data['job_ref'] ) ? substr( (string) $data['job_ref'], 0, 64 ) : '',
			'error'         => isset( $data['error'] ) ? (string) $data['error'] : '',
			'created_at'    => current_time( 'mysql', true ),
		);
		$latest = $attachment_id > 0 ? self::latest_id( $attachment_id ) : 0;
		if ( $latest ) {
			$wpdb->update( $table, $row, array( 'id' => $latest ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}filereducer_history WHERE attachment_id = %d AND id <> %d", $attachment_id, $latest ) );
			return $latest;
		}
		$wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->insert_id;
	}

	public static function query( $status = 'all', $page = 1, $per_page = 50 ) {
		global $wpdb;
		$offset = max( 0, ( (int) $page - 1 ) * (int) $per_page );
		if ( 'all' !== $status && in_array( $status, self::STATUSES, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT h.* FROM {$wpdb->prefix}filereducer_history h INNER JOIN (SELECT MAX(id) id FROM {$wpdb->prefix}filereducer_history GROUP BY attachment_id) latest ON latest.id = h.id WHERE h.status = %s ORDER BY h.id DESC LIMIT %d OFFSET %d", $status, $per_page, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT h.* FROM {$wpdb->prefix}filereducer_history h INNER JOIN (SELECT MAX(id) id FROM {$wpdb->prefix}filereducer_history GROUP BY attachment_id) latest ON latest.id = h.id ORDER BY h.id DESC LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A );
		}
		return array_map( array( __CLASS__, 'format' ), $rows ? $rows : array() );
	}

	public static function counts() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( "SELECT h.status, COUNT(*) n FROM {$wpdb->prefix}filereducer_history h INNER JOIN (SELECT MAX(id) id FROM {$wpdb->prefix}filereducer_history GROUP BY attachment_id) latest ON latest.id = h.id GROUP BY h.status", ARRAY_A );
		$out  = array_fill_keys( self::STATUSES, 0 );
		$all  = 0;
		foreach ( (array) $rows as $r ) {
			$out[ $r['status'] ] = (int) $r['n'];
			$all                += (int) $r['n'];
		}
		$out['all'] = $all;
		return $out;
	}

	/** Latest history id per attachment, used to decide where Restore/Retry shows. */
	public static function latest_id( $attachment_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}filereducer_history WHERE attachment_id = %d", $attachment_id ) );
	}

	public static function format( $r ) {
		$id   = (int) $r['attachment_id'];
		$meta = $id ? Filereducer_Optimizer::meta( $id ) : array();
		$st   = isset( $meta['status'] ) ? $meta['status'] : 'none';
		$last = $id ? self::latest_id( $id ) === (int) $r['id'] : false;
		return array(
			'id'          => (int) $r['id'],
			'attachment'  => $id,
			'name'        => $r['file_name'],
			'status'      => $r['status'],
			'source'      => $r['source'],
			'orig'        => (int) $r['orig_size'],
			'opt'         => (int) $r['opt_size'],
			'job'         => $r['job_ref'] ? $r['job_ref'] : '—',
			'error'       => (string) $r['error'],
			'time'        => gmdate( 'c', strtotime( $r['created_at'] . ' UTC' ) ),
			'can_retry'   => 'failed' === $r['status'] && 'failed' === $st && $last && Filereducer_Optimizer::can_retry( $meta ),
			'can_restore' => 'optimized' === $r['status'] && 'done' === $st && $last && Filereducer_Optimizer::original_ready( $meta ),
		);
	}
}
