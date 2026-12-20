<?php
defined( 'ABSPATH' ) || exit;

/**
 * Bulk queue stored in one option. Processed by WP-Cron (every minute,
 * time-boxed) and by the open admin page polling /bulk/tick, so it keeps
 * moving on hosts with unreliable cron. A transient lock prevents overlap.
 */
class Filereducer_Bulk {
	const OPTION    = 'filereducer_bulk';
	const CRON_HOOK = 'filereducer_bulk_tick';
	const LOCK      = 'filereducer_bulk_lock';
	const STOP      = 'filereducer_bulk_stop';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron' ) );
	}

	public static function schedule( $s ) {
		$s['filereducer_minute'] = array(
			'interval' => 60,
			'display'  => __( 'Every minute (FileReducer)', 'filereducer-image-optimizer' ),
		);
		return $s;
	}

	public static function blank() {
		return array(
			'state'     => 'idle',
			'queue'     => array(),
			'total'     => 0,
			'processed' => 0,
			'ok'        => 0,
			'failed'    => 0,
			'saved'     => 0,
			'log'       => array(),
			'current'   => '',
			'next_at'   => 0,
		);
	}

	public static function get() {
		$b = get_option( self::OPTION );
		return is_array( $b ) ? array_merge( self::blank(), $b ) : self::blank();
	}

	/**
	 * Read the queue from the database. A tick stays in PHP for the whole
	 * compress, so its option cache would hide a cancel from another request.
	 */
	private static function fresh() {
		wp_cache_delete( self::OPTION, 'options' );
		return self::get();
	}

	/**
	 * True when this run must not continue. The stop flag is set by cancel
	 * and cleared only when a new run starts.
	 */
	private static function stopped() {
		wp_cache_delete( '_transient_' . self::STOP, 'options' );
		wp_cache_delete( '_transient_timeout_' . self::STOP, 'options' );
		wp_cache_delete( Filereducer_Credentials::OPTION, 'options' );
		return (bool) get_transient( self::STOP ) || ! Filereducer_Credentials::get();
	}

	private static function put( array $b ) {
		// A tick that loaded "running" before disconnect must not write it back.
		if ( self::stopped() && in_array( $b['state'], array( 'running', 'paused', 'blocked' ), true ) ) {
			$b['state']   = 'cancelled';
			$b['queue']   = array();
			$b['current'] = '';
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		update_option( self::OPTION, $b, false );
		return $b;
	}

	public static function public_state() {
		$b = self::get();
		unset( $b['queue'] );
		$b['left'] = max( 0, $b['total'] - $b['processed'] );
		return $b;
	}

	public static function start( ?array $ids = null ) {
		if ( ! Filereducer_Credentials::get() ) {
			return self::cancel();
		}
		delete_transient( self::STOP );
		$cur = self::fresh();
		if ( in_array( $cur['state'], array( 'running', 'paused' ), true ) ) {
			return $cur;
		}
		$ids = null === $ids ? Filereducer_Optimizer::eligible_ids() : array_map( 'intval', $ids );
		if ( ! $ids ) {
			return self::put( self::blank() );
		}
		$b          = self::blank();
		$b['state'] = 'running';
		$b['queue'] = array_values( $ids );
		$b['total'] = count( $ids );
		self::put( $b );
		self::ensure_cron();
		return $b;
	}

	public static function retry_failed() {
		$ids = Filereducer_Optimizer::failed_ids();
		foreach ( $ids as $id ) {
			$m           = Filereducer_Optimizer::meta( $id );
			$m['status'] = 'none';
			Filereducer_Optimizer::set_meta( $id, $m );
		}
		delete_transient( 'filereducer_stats' );
		self::put( self::blank() );
		return self::start( $ids );
	}

	public static function pause() {
		$b = self::get();
		if ( 'running' === $b['state'] ) {
			$b['state']   = 'paused';
			$b['current'] = '';
			self::put( $b );
		}
		return $b;
	}

	public static function resume() {
		if ( self::stopped() ) {
			return self::cancel();
		}
		delete_transient( self::STOP );
		$b = self::fresh();
		if ( in_array( $b['state'], array( 'paused', 'blocked' ), true ) && $b['queue'] ) {
			$b['state'] = 'running';
			self::put( $b );
			self::ensure_cron();
		}
		return $b;
	}

	public static function cancel() {
		set_transient( self::STOP, 1, 15 * MINUTE_IN_SECONDS );
		$b = self::fresh();
		if ( in_array( $b['state'], array( 'running', 'paused', 'blocked' ), true ) ) {
			$b['state']   = 'cancelled';
			$b['queue']   = array();
			$b['current'] = '';
			self::put( $b );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
		delete_transient( self::LOCK );
		return self::fresh();
	}

	private static function ensure_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 5, 'filereducer_minute', self::CRON_HOOK );
		}
	}

	public static function cron() {
		self::tick( 45 );
		$b = self::get();
		if ( 'running' !== $b['state'] ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Process images until the time budget (seconds) runs out.
	 * $budget = 0 processes exactly one image (admin polling).
	 */
	public static function tick( $budget = 0 ) {
		if ( self::stopped() ) {
			delete_transient( self::LOCK );
			return self::cancel();
		}
		if ( get_transient( self::LOCK ) ) {
			return self::fresh();
		}
		set_transient( self::LOCK, 1, max( 30, $budget + 30 ) );
		$start = time();
		do {
			if ( self::stopped() ) {
				break;
			}
			$b = self::fresh();
			if ( 'running' !== $b['state'] ) {
				break;
			}
			if ( $b['next_at'] > time() ) {
				break; // rate-limit backoff
			}
			if ( ! $b['queue'] ) {
				$b['state']   = 'done';
				$b['current'] = '';
				self::put( $b );
				break;
			}
			$id           = (int) $b['queue'][0];
			$file         = get_attached_file( $id );
			$b['current'] = $file ? wp_basename( $file ) : '#' . $id;
			self::put( $b );
			if ( self::stopped() ) {
				break;
			}

			$r = Filereducer_Optimizer::optimize( $id, 'bulk' );

			if ( self::stopped() ) {
				break; // disconnected or cancelled while this image was compressing
			}
			$b = self::fresh();
			if ( 'running' !== $b['state'] && 'paused' !== $b['state'] ) {
				break; // cancelled meanwhile
			}
			if ( 'no_credits' === $r['result'] ) {
				$b['state']   = 'blocked';
				$b['current'] = '';
				self::put( $b );
				break;
			}
			if ( 'rate_limited' === $r['result'] ) {
				$b['next_at'] = time() + ( isset( $r['retry_after'] ) ? (int) $r['retry_after'] : 30 );
			}
			array_shift( $b['queue'] );
			$b['processed']++;
			$m     = $r['meta'];
			$entry = array(
				'id'        => $id,
				'name'      => $b['current'],
				'orig'      => isset( $m['orig'] ) ? (int) $m['orig'] : ( $file && file_exists( $file ) ? (int) filesize( $file ) : 0 ),
				'opt'       => isset( $m['opt'] ) ? (int) $m['opt'] : 0,
				'result'    => $r['result'],
				'error'     => isset( $r['message'] ) ? (string) $r['message'] : '',
				'can_retry' => ! empty( $r['retryable'] ),
			);
			if ( 'done' === $r['result'] ) {
				$b['ok']++;
				$b['saved'] += max( 0, $entry['orig'] - $entry['opt'] );
			} elseif ( in_array( $r['result'], array( 'failed', 'rate_limited' ), true ) ) {
				$b['failed']++;
			}
			array_unshift( $b['log'], $entry );
			$b['log'] = array_slice( $b['log'], 0, 5 );
			if ( ! $b['queue'] ) {
				$b['state']   = 'done';
				$b['current'] = '';
			}
			self::put( $b );
		} while ( $budget > 0 && time() - $start < $budget );
		delete_transient( self::LOCK );
		if ( self::stopped() ) {
			return self::cancel();
		}
		return self::fresh();
	}
}
