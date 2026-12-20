<?php
defined( 'ABSPATH' ) || exit;

/**
 * Account state shown in the UI: plan, credits, features. Server values
 * only — the plugin never decides quota locally.
 */
class Filereducer_Account {
	const CACHE = 'filereducer_usage_4';

	public static function plan_names() {
		return array(
			'guest'         => __( 'Guest', 'filereducer-image-optimizer' ),
			'free'          => __( 'Free', 'filereducer-image-optimizer' ),
			'pro'           => __( 'Pro', 'filereducer-image-optimizer' ),
			'business'      => __( 'Business', 'filereducer-image-optimizer' ),
			'pack'          => __( 'Credit pack', 'filereducer-image-optimizer' ),
			'pack_pro'      => __( 'Pro + credit pack', 'filereducer-image-optimizer' ),
			'pack_business' => __( 'Business + credit pack', 'filereducer-image-optimizer' ),
		);
	}

	/** Normalized usage, cached 5 minutes. No site key means no API request. */
	public static function usage( $force = false ) {
		$type = Filereducer_Credentials::type();
		if ( 'none' === $type ) {
			return self::disconnected();
		}
		if ( ! $force ) {
			$cached = get_transient( self::CACHE );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$res = ( new Filereducer_Api_Client() )->usage();
		if ( is_wp_error( $res ) ) {
			$stale = get_option( 'filereducer_usage_last' );
			return is_array( $stale ) ? array_merge( $stale, array( 'stale' => true, 'error' => $res->get_error_code() ) ) : array(
				'plan'    => 'account' === $type ? 'free' : 'guest',
				'limit'   => 0,
				'used'    => 0,
				'stale'   => true,
				'error'   => $res->get_error_code(),
				'buckets' => array(),
			);
		}
		$plan  = isset( $res['plan'] ) ? sanitize_key( $res['plan'] ) : ( 'account' === $type ? 'free' : 'guest' );
		$names = self::plan_names();
		$plan_allowance = (float) self::pick( $res, 'credits_limit', 'creditsLimit', 0 );
		$used_raw = (float) self::pick( $res, 'credits_used', 'creditsUsed', 0 );
		$plan_left = self::pick( $res, 'plan_credits', 'planCredits', null );
		$bought    = (float) self::pick( $res, 'purchased_credits', 'purchasedCredits', 0 );
		$bought_all = (float) self::pick( $res, 'purchased_credits_total', 'purchasedCreditsTotal', $bought );
		// Free + a purchased pack is a credit pack, not the Free plan. The account app
		// hides the empty plan row and uses the pack's full size as the meter.
		$pack_only = in_array( $plan, array( 'free', 'guest' ), true ) && $bought > 0;
		if ( $pack_only ) {
			$plan_left = 0;
			$plan_allowance = 0;
		} elseif ( null === $plan_left ) {
			$plan_left = max( 0, $plan_allowance - $used_raw );
		} else {
			$plan_left = (float) $plan_left;
		}
		// A pack is active only while purchased credits remain. The API keeps the
		// lifetime total after the pack is spent or expires; the account app hides it.
		$has_pack  = $bought > 0;
		$pack_limit = $has_pack ? max( $bought, $bought_all ) : 0;
		$limit = $plan_allowance + $pack_limit;
		$used  = max( 0, $limit - ( (float) $plan_left + $bought ) );
		$max_mb = isset( $res['features']['max_file_mb'] ) ? (int) $res['features']['max_file_mb'] : 0;
		if ( ! $max_mb && ! empty( $res['limits']['maxUploadBytes'] ) ) {
			$max_mb = (int) max( 1, round( (float) $res['limits']['maxUploadBytes'] / MB_IN_BYTES ) );
		}
		$cycle = self::pick( $res, 'billing_cycle', 'billingCycle', '' );
		$cycle = in_array( $cycle, array( 'monthly', 'yearly' ), true ) ? $cycle : '';
		$email = sanitize_email( (string) self::pick( $res, 'account_email', 'accountEmail', '' ) );
		$plan_name = $pack_only
			? __( 'Credits', 'filereducer-image-optimizer' )
			: ( self::pick( $res, 'plan_name', 'planName', '' ) ? sanitize_text_field( (string) self::pick( $res, 'plan_name', 'planName', '' ) ) : ( isset( $names[ $plan ] ) ? $names[ $plan ] : ucfirst( $plan ) ) );
		$out   = array(
			'plan'           => $plan,
			'plan_name'      => $plan_name,
			'pack_only'      => $pack_only,
			'has_pack'       => $has_pack,
			'purchased_expires' => sanitize_text_field( (string) self::pick( $res, 'purchased_credits_expire_at', 'purchasedCreditsExpireAt', '' ) ),
			'used'           => $used,
			'limit'          => $limit,
			'period_end'     => sanitize_text_field( (string) self::pick( $res, 'period_end', 'periodEnd', '' ) ),
			'billing_cycle'  => $cycle,
			'email'          => $email,
			'since'          => sanitize_text_field( (string) self::pick( $res, 'account_since', 'accountSince', '' ) ),
			'features'       => array(
				'bulk'        => ! isset( $res['features']['bulk'] ) || (bool) $res['features']['bulk'],
				'api'         => ! isset( $res['features']['api'] ) || (bool) $res['features']['api'],
				'max_file_mb' => $max_mb,
				'webp'        => ! isset( $res['features']['webp'] ) || (bool) $res['features']['webp'],
			),
			'buckets'        => array(),
			'stale'          => false,
		);
		if ( ! empty( $res['buckets'] ) && is_array( $res['buckets'] ) ) {
			foreach ( $res['buckets'] as $b ) {
				$out['buckets'][] = array(
					'label' => sanitize_text_field( isset( $b['label'] ) ? $b['label'] : '' ),
					'note'  => sanitize_text_field( isset( $b['note'] ) ? $b['note'] : '' ),
					'left'  => (float) ( isset( $b['remaining'] ) ? $b['remaining'] : ( isset( $b['left'] ) ? $b['left'] : 0 ) ),
					'limit' => (float) ( isset( $b['limit'] ) ? $b['limit'] : 0 ),
				);
			}
		} else {
			if ( $plan_allowance > 0 ) {
				$out['buckets'][] = array(
					'label' => __( 'Plan credits', 'filereducer-image-optimizer' ),
					'note'  => 'yearly' === $cycle ? __( 'Yearly plan', 'filereducer-image-optimizer' ) : __( 'Included with your plan', 'filereducer-image-optimizer' ),
					'left'  => (float) $plan_left,
					'limit' => $plan_allowance,
				);
			}
			if ( $has_pack ) {
				$out['buckets'][] = array(
					'label' => __( 'Purchased credits', 'filereducer-image-optimizer' ),
					'note'  => __( 'Credit pack', 'filereducer-image-optimizer' ),
					'left'  => $bought,
					'limit' => $pack_limit,
				);
			}
		}
		if ( $pack_only ) {
			$out['buckets'] = array_values( array_filter( $out['buckets'], function ( $b ) {
				return $b['limit'] > 0 || $b['left'] > 0;
			} ) );
		}
		set_transient( self::CACHE, $out, 5 * MINUTE_IN_SECONDS );
		update_option( 'filereducer_usage_last', $out, false );
		return $out;
	}

	/** Local meter used before a site key exists. No API call. */
	private static function disconnected() {
		return array(
			'plan'          => 'guest',
			'plan_name'     => __( 'Guest', 'filereducer-image-optimizer' ),
			'used'          => 0,
			'limit'         => 0,
			'period_end'    => '',
			'billing_cycle' => '',
			'email'         => '',
			'since'         => '',
			'features'      => array(
				'bulk'        => true,
				'api'         => false,
				'max_file_mb' => 0,
				'webp'        => true,
			),
			'buckets'       => array(),
			'stale'         => false,
		);
	}

	/** Apply a credit balance returned by /compress without another request. */
	public static function apply_remaining( $remaining, $limit = null ) {
		$u = get_transient( self::CACHE );
		if ( ! is_array( $u ) ) {
			return;
		}
		$lim       = null !== $limit ? (float) $limit : $u['limit'];
		$u['limit'] = $lim;
		$u['used']  = max( 0, $lim - (float) $remaining );
		set_transient( self::CACHE, $u, 5 * MINUTE_IN_SECONDS );
		update_option( 'filereducer_usage_last', $u, false );
	}

	/** First present value. The public API uses camelCase; older payloads use snake_case. */
	private static function pick( array $res, $snake, $camel, $default ) {
		if ( array_key_exists( $snake, $res ) && null !== $res[ $snake ] && '' !== $res[ $snake ] ) {
			return $res[ $snake ];
		}
		if ( array_key_exists( $camel, $res ) && null !== $res[ $camel ] && '' !== $res[ $camel ] ) {
			return $res[ $camel ];
		}
		return $default;
	}
}
