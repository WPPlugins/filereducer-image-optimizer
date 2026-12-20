<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plan and credit-pack catalog for the upgrade modal.
 * Live numbers come from the same public GET /api/plans the website uses.
 * The last good copy is kept, and a small built-in list is only a fallback.
 */
class Filereducer_Plans {
	const CACHE = 'filereducer_catalog';
	const LAST  = 'filereducer_catalog_last';

	/** Used when the API has not sent a rate. */
	const CREDIT_MB = 50;

	public static function catalog() {
		if ( ! Filereducer_Credentials::get() ) {
			$last = get_option( self::LAST );
			return is_array( $last ) && ! empty( $last['plans'] ) ? $last : self::fallback();
		}
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) && ! empty( $cached['plans'] ) ) {
			return $cached;
		}
		$live = self::fetch();
		if ( $live ) {
			set_transient( self::CACHE, $live, HOUR_IN_SECONDS );
			update_option( self::LAST, $live, false );
			return $live;
		}
		$last = get_option( self::LAST );
		return is_array( $last ) && ! empty( $last['plans'] ) ? $last : self::fallback();
	}

	private static function endpoint() {
		$parts = wp_parse_url( FILEREDUCER_API_BASE );
		if ( empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] : 'https';
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return $scheme . '://' . $parts['host'] . $port . '/api/plans';
	}

	private static function fetch() {
		$url = self::endpoint();
		if ( '' === $url ) {
			return null;
		}
		$res = wp_remote_get(
			$url,
			array(
				'timeout' => 8,
				'headers' => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'FileReducer-WP/' . FILEREDUCER_VERSION,
				),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $json ) || empty( $json['plans'] ) || ! is_array( $json['plans'] ) ) {
			return null;
		}
		$plans = array();
		foreach ( $json['plans'] as $plan ) {
			$row = self::plan_row( $plan );
			if ( $row ) {
				$plans[] = $row;
			}
		}
		if ( ! $plans ) {
			return null;
		}
		$packs = array();
		foreach ( isset( $json['creditPacks'] ) && is_array( $json['creditPacks'] ) ? $json['creditPacks'] : array() as $pack ) {
			$row = self::pack_row( $pack );
			if ( $row ) {
				$packs[] = $row;
			}
		}
		return array(
			'plans' => $plans,
			'packs' => $packs,
			'credit_mb' => self::credit_mb( isset( $json['creditCostRules'] ) ? $json['creditCostRules'] : array() ),
		);
	}

	/** MB of images one credit covers. FileReducer charges by file size, not per image. */
	private static function credit_mb( $rules ) {
		foreach ( is_array( $rules ) ? $rules : array() as $rule ) {
			if ( ! is_array( $rule ) || ! isset( $rule['fileType'], $rule['maxMb'], $rule['credits'] ) || 'image' !== $rule['fileType'] ) {
				continue;
			}
			if ( (float) $rule['maxMb'] > 0 && (float) $rule['credits'] > 0 ) {
				return round( (float) $rule['maxMb'] / (float) $rule['credits'], 2 );
			}
		}
		return self::CREDIT_MB;
	}

	private static function plan_row( $plan ) {
		if ( ! is_array( $plan ) ) {
			return null;
		}
		$slug = isset( $plan['slug'] ) ? sanitize_key( $plan['slug'] ) : '';
		if ( '' === $slug || 'guest' === $slug ) {
			return null;
		}
		$price = isset( $plan['priceMonthly'] ) ? (float) $plan['priceMonthly'] : 0;
		$sold  = ! empty( $plan['pricingEnabled'] ) && $price > 0;
		if ( ! $sold && 'free' !== $slug ) {
			return null;
		}
		$credits = 0;
		if ( isset( $plan['creditLimit'] ) ) {
			$credits = (int) $plan['creditLimit'];
		} elseif ( isset( $plan['monthlyCredits'] ) ) {
			$credits = (int) $plan['monthlyCredits'];
		}
		return array(
			'slug'     => $slug,
			'name'     => isset( $plan['name'] ) ? sanitize_text_field( $plan['name'] ) : $slug,
			'credits'  => max( 0, $credits ),
			'price'    => $sold ? $price : 0,
			'currency' => isset( $plan['currency'] ) ? sanitize_text_field( $plan['currency'] ) : 'USD',
			'popular'  => ! empty( $plan['popular'] ),
		);
	}

	private static function pack_row( $pack ) {
		if ( ! is_array( $pack ) ) {
			return null;
		}
		$id      = isset( $pack['id'] ) ? sanitize_text_field( $pack['id'] ) : '';
		$credits = isset( $pack['credits'] ) ? (int) $pack['credits'] : 0;
		$price   = isset( $pack['price'] ) ? (float) $pack['price'] : 0;
		if ( '' === $id || $credits < 1 || $price <= 0 ) {
			return null;
		}
		return array(
			'id'       => $id,
			'name'     => isset( $pack['name'] ) ? sanitize_text_field( $pack['name'] ) : $id,
			'credits'  => $credits,
			'price'    => $price,
			'popular'  => ! empty( $pack['popular'] ),
		);
	}

	/** Used only when the API has never answered. */
	private static function fallback() {
		return array(
			'plans' => array(
				array( 'slug' => 'free', 'name' => 'Free', 'credits' => 50, 'price' => 0, 'currency' => 'USD', 'popular' => false ),
				array( 'slug' => 'pro', 'name' => 'Pro', 'credits' => 1500, 'price' => 3.99, 'currency' => 'USD', 'popular' => true ),
				array( 'slug' => 'business', 'name' => 'Business', 'credits' => 7500, 'price' => 9.99, 'currency' => 'USD', 'popular' => false ),
			),
			'packs' => array(
				array( 'id' => 'cp1', 'name' => 'Starter', 'credits' => 200, 'price' => 4.99, 'popular' => false ),
				array( 'id' => 'cp2', 'name' => 'Standard', 'credits' => 500, 'price' => 9.99, 'popular' => false ),
				array( 'id' => 'cp3', 'name' => 'Saver', 'credits' => 1500, 'price' => 24.99, 'popular' => true ),
				array( 'id' => 'cp4', 'name' => 'Bulk', 'credits' => 5000, 'price' => 69.99, 'popular' => false ),
			),
			'credit_mb' => self::CREDIT_MB,
		);
	}
}
