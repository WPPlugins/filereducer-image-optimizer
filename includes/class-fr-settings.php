<?php
defined( 'ABSPATH' ) || exit;

class Filereducer_Settings {
	const OPTION  = 'filereducer_settings';
	const PRESETS = array( 'best', 'balanced', 'smaller' );

	public static function defaults() {
		return array(
			'auto'    => true,
			'preset'  => 'balanced',
			'serve'   => true,
			'webp'    => false,
			'cleanup' => false,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$all   = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		unset( $all['backup'], $all['max_w'], $all['max_h'], $all['strip'] );
		return $all;
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function sanitize( array $input ) {
		$out = self::all();
		foreach ( array( 'auto', 'serve', 'webp', 'cleanup' ) as $b ) {
			if ( array_key_exists( $b, $input ) ) {
				$out[ $b ] = (bool) rest_sanitize_boolean( $input[ $b ] );
			}
		}
		if ( isset( $input['preset'] ) && in_array( $input['preset'], self::PRESETS, true ) ) {
			$out['preset'] = $input['preset'];
		}
		return $out;
	}

	public static function update( array $input ) {
		$clean = self::sanitize( $input );
		update_option( self::OPTION, $clean, false );
		return $clean;
	}

	/** Server-side quality per preset (sent to API). */
	public static function quality( $preset ) {
		$map = array(
			'best'     => 92,
			'balanced' => 80,
			'smaller'  => 68,
		);
		return isset( $map[ $preset ] ) ? $map[ $preset ] : 80;
	}
}
