<?php
defined( 'ABSPATH' ) || exit;

/**
 * Stores the per-site key encrypted with a key derived from WP salts.
 * A key defined as FILEREDUCER_API_KEY in wp-config.php always wins.
 */
class Filereducer_Credentials {
	const OPTION = 'filereducer_credentials';

	private static function secret() {
		$material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' );
		if ( '' === $material ) {
			$material = wp_salt( 'auth' );
		}
		return hash( 'sha256', 'filereducer|' . $material, true );
	}

	public static function can_encrypt() {
		return self::can_openssl() || self::can_sodium();
	}

	private static function can_openssl() {
		return function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
	}

	private static function can_sodium() {
		return function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_KEYBYTES' );
	}

	/**
	 * Encrypt the key. Returns an empty string when neither OpenSSL nor Sodium
	 * is available — the key is never stored as plain base64.
	 */
	private static function encrypt( $plain ) {
		if ( self::can_openssl() ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, $iv, $tag );
			if ( false === $ct ) {
				return '';
			}
			return 'gcm:' . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		if ( self::can_sodium() && strlen( self::secret() ) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ct    = sodium_crypto_secretbox( $plain, $nonce, self::secret() );
			return 'box:' . base64_encode( $nonce . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		return '';
	}

	private static function decrypt( $stored ) {
		if ( 0 === strpos( $stored, 'box:' ) ) {
			if ( ! self::can_sodium() ) {
				return '';
			}
			$raw = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			if ( ! is_string( $raw ) || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
				return '';
			}
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::secret() );
			return is_string( $plain ) ? $plain : '';
		}
		// Older installs stored the key as base64 when OpenSSL was missing. Read it once, then rewrite it encrypted.
		if ( 0 === strpos( $stored, 'b64:' ) ) {
			$plain = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			return is_string( $plain ) ? $plain : '';
		}
		if ( 0 !== strpos( $stored, 'gcm:' ) || ! self::can_openssl() ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 4 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( strlen( $raw ) < 29 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}

	/**
	 * @return array{type:string,key:string,email:string,since:string}|null  type = guest|account
	 */
	public static function get() {
		if ( defined( 'FILEREDUCER_API_KEY' ) && FILEREDUCER_API_KEY ) {
			return array(
				'type'  => 'account',
				'key'   => FILEREDUCER_API_KEY,
				'email' => '',
				'since' => '',
				'const' => true,
			);
		}
		$row = get_option( self::OPTION );
		if ( ! is_array( $row ) || empty( $row['key'] ) ) {
			return null;
		}
		$key = self::decrypt( $row['key'] );
		if ( '' === $key ) {
			return null;
		}
		if ( 0 === strpos( (string) $row['key'], 'b64:' ) ) {
			$stored = self::encrypt( $key );
			if ( '' !== $stored ) {
				$row['key'] = $stored;
				update_option( self::OPTION, $row, false );
			}
		}
		return array(
			'type'  => $row['type'],
			'key'   => $key,
			'email' => isset( $row['email'] ) ? $row['email'] : '',
			'since' => isset( $row['since'] ) ? $row['since'] : '',
			'const' => false,
		);
	}

	public static function key() {
		$c = self::get();
		return $c ? $c['key'] : '';
	}

	public static function type() {
		$c = self::get();
		return $c ? $c['type'] : 'none';
	}

	public static function save( $type, $key, $email = '' ) {
		$stored = self::encrypt( $key );
		if ( '' === $stored ) {
			return false;
		}
		update_option(
			self::OPTION,
			array(
				'type'  => 'guest' === $type ? 'guest' : 'account',
				'key'   => $stored,
				'email' => sanitize_email( $email ),
				'since' => current_time( 'mysql' ),
			),
			false
		);
		delete_option( 'filereducer_revoked' );
		delete_transient( Filereducer_Account::CACHE );
		if ( class_exists( 'Filereducer_Media' ) ) {
			Filereducer_Media::release_unconnected();
		}
		return true;
	}

	public static function clear() {
		delete_option( self::OPTION );
		delete_option( 'filereducer_revoked' );
		delete_transient( Filereducer_Account::CACHE );
	}

	public static function is_valid_format( $key ) {
		return (bool) preg_match( '/^fr_(live|test)_[A-Za-z0-9_-]{16,}$/', $key );
	}
}
