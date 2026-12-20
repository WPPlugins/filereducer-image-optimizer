<?php
defined( 'ABSPATH' ) || exit;

/**
 * WebP delivery. Each optimized JPG/PNG gets a .webp copy in the same
 * uploads/FileReducer/YYYY/MM/ folder as the compressed file, named after the
 * full file name (photo.jpg → photo.jpg.webp) so photo.jpg and photo.png in
 * one month never share a copy. Front-end <img> tags are wrapped in <picture>.
 * Restore deletes the copy, including copies written by older versions.
 */
class Filereducer_WebP {

	public static function init() {
		if ( is_admin() ) {
			return;
		}
		add_filter( 'wp_content_img_tag', array( __CLASS__, 'content_img' ), 20, 3 );
		add_filter( 'wp_get_attachment_image', array( __CLASS__, 'attachment_img' ), 20, 2 );
	}

	/** Same uploads folder the compressed file uses. Never a hard-coded absolute path. */
	public static function root() {
		return untrailingslashit( Filereducer_Optimizer::output_root() );
	}

	/**
	 * WebP path beside the compressed file.
	 * uploads/FileReducer/2026/11/photo.jpg → uploads/FileReducer/2026/11/photo.jpg.webp
	 * uploads/2026/11/photo.jpg → uploads/FileReducer/2026/11/photo.jpg.webp
	 */
	public static function sibling( $path ) {
		$path    = wp_normalize_path( (string) $path );
		$uploads = wp_get_upload_dir();
		$basedir = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$root    = untrailingslashit( wp_normalize_path( self::root() ) );
		$rel     = Filereducer_Optimizer::is_output_path( $path ) ? self::relative( $path, $root ) : self::relative( $path, $basedir );
		if ( '' === $rel ) {
			$rel = wp_basename( $path );
		}
		$dir  = dirname( $rel );
		$file = ( '.' === $dir ? '' : $dir . '/' ) . wp_basename( $rel ) . '.webp';
		return $root . '/' . $file;
	}

	/** Name used by earlier builds (photo.webp). Only removed, never served: it may belong to photo.png. */
	private static function legacy_sibling( $path ) {
		if ( 'webp' === strtolower( pathinfo( (string) $path, PATHINFO_EXTENSION ) ) ) {
			return ''; // For a WebP upload, photo.webp is the image itself, not a copy.
		}
		$new = self::sibling( $path );
		$dir = dirname( $new );
		return $dir . '/' . pathinfo( wp_basename( $path ), PATHINFO_FILENAME ) . '.webp';
	}

	/** Public URL for a WebP file stored under uploads. */
	public static function url_for( $path ) {
		$uploads = wp_get_upload_dir();
		$basedir = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$rel     = self::relative( wp_normalize_path( (string) $path ), $basedir );
		if ( '' === $rel ) {
			return '';
		}
		return trailingslashit( $uploads['baseurl'] ) . $rel;
	}

	public static function delete_sibling( $path ) {
		$paths   = self::known_paths( $path );
		$paths[] = self::legacy_sibling( $path );
		foreach ( array_unique( $paths ) as $file ) {
			if ( $file && file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/** New WebP path, the previous slug folder, and a copy written beside the upload. */
	private static function known_paths( $path ) {
		$path    = wp_normalize_path( (string) $path );
		$uploads = wp_get_upload_dir();
		$basedir = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$rel     = self::relative( $path, $basedir );
		$paths   = array( self::sibling( $path ), $path . '.webp' );
		if ( '' !== $rel ) {
			$paths[] = $basedir . '/filereducer-image-optimizer/' . $rel . '.webp';
		}
		return array_values( array_unique( $paths ) );
	}

	/** First WebP file that exists, including copies from older plugin versions. */
	private static function existing( $path ) {
		foreach ( self::known_paths( $path ) as $file ) {
			if ( $file && file_exists( $file ) ) {
				return $file;
			}
		}
		return '';
	}

	public static function content_img( $html, $context, $id ) {
		return $id ? self::wrap( $html, (int) $id ) : $html;
	}

	public static function attachment_img( $html, $id ) {
		return self::wrap( $html, (int) $id );
	}

	private static function wrap( $html, $id ) {
		if ( false !== strpos( $html, 'data-fr-webp' ) ) {
			return $html;
		}
		$m = Filereducer_Optimizer::meta( $id );
		if ( empty( $m['webp'] ) || 'done' !== $m['status'] || ! Filereducer_Settings::get( 'webp' ) ) {
			return $html;
		}
		$u       = wp_get_upload_dir();
		$baseurl = $u['baseurl'];
		$basedir = $u['basedir'];
		$map     = function ( $url ) use ( $baseurl, $basedir ) {
			$url = trim( $url );
			if ( 0 !== strpos( $url, $baseurl ) ) {
				return null;
			}
			$clean = strtok( $url, '?' );
			$path  = $basedir . substr( $clean, strlen( $baseurl ) );
			$webp  = self::existing( $path );
			if ( '' === $webp ) {
				return null;
			}
			$out = self::url_for( $webp );
			return $out ? $out : null;
		};
		if ( ! preg_match( '/\ssrc="([^"]+)"/', $html, $src ) ) {
			return $html;
		}
		$set = array();
		if ( preg_match( '/\ssrcset="([^"]+)"/', $html, $ss ) ) {
			foreach ( explode( ',', $ss[1] ) as $cand ) {
				$parts = preg_split( '/\s+/', trim( $cand ) );
				$w     = $map( $parts[0] );
				if ( $w ) {
					$set[] = $w . ( isset( $parts[1] ) ? ' ' . $parts[1] : '' );
				}
			}
		}
		if ( ! $set ) {
			$w = $map( $src[1] );
			if ( ! $w ) {
				return $html;
			}
			$set[] = $w;
		}
		$sizes = preg_match( '/\ssizes="([^"]+)"/', $html, $sz ) ? ' sizes="' . esc_attr( $sz[1] ) . '"' : '';
		// Mark the <img> itself. Content filters can run more than once (block
		// render + the_content) and only pass the <img> tag, so a mark on the
		// <picture> alone is not seen on the second pass.
		$img = preg_replace( '/^\s*<img\b/i', '<img data-fr-webp', $html, 1 );
		return '<picture data-fr-webp><source type="image/webp" srcset="' . esc_attr( implode( ', ', $set ) ) . '"' . $sizes . '>' . $img . '</picture>';
	}

	/** Path relative to the uploads basedir, or empty when it would leave that tree. */
	private static function relative( $path, $basedir ) {
		if ( ! $basedir || 0 !== strpos( $path, $basedir . '/' ) ) {
			return '';
		}
		$rel = substr( $path, strlen( $basedir ) + 1 );
		if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
			return '';
		}
		return $rel;
	}
}
