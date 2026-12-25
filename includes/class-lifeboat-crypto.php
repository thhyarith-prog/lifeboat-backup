<?php
/**
 * Encrypts cloud credentials (tokens, client secrets, MEGA keys) at rest.
 *
 * @package Lifeboat_Backup
 */

defined( 'ABSPATH' ) || exit;

class Lifeboat_Crypto {

	/** WordPress's security keys are missing, or still the text of the sample file. */
	private static function no_salts() {
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_SALT' ) as $c ) {
			if ( defined( $c ) && strlen( constant( $c ) ) >= 16 && 'put your unique phrase here' !== constant( $c ) ) {
				return false;
			}
		}
		return ! defined( 'LIFEBOAT_ENCRYPTION_KEY' );
	}

	/** Without security keys, use a random one kept in a file: never in the database, next to what it protects. */
	private static function key() {
		if ( self::no_salts() ) {
			$file = Lifeboat_Util::backup_dir() . '/.key.php';
			$k    = Lifeboat_Util::read_json( $file );
			if ( ! $k ) {
				$k = array( 'key' => bin2hex( random_bytes( 32 ) ) );
				if ( ! Lifeboat_Util::write_json( $file, $k ) ) {
					return self::salt_key();
				}
			}
			return hash( 'sha256', 'lifeboat|' . $k['key'], true );
		}
		return self::salt_key();
	}

	private static function salt_key() {
		$material = defined( 'LIFEBOAT_ENCRYPTION_KEY' ) ? LIFEBOAT_ENCRYPTION_KEY : ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' );
		return hash( 'sha256', 'lifeboat|' . $material, true );
	}

	public static function encrypt( $plain ) {
		if ( '' === (string) $plain ) {
			return '';
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return 'p:' . base64_encode( $plain ); // phpcs:ignore
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( (string) $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		return 'g:' . base64_encode( $iv . $tag . $ct ); // phpcs:ignore
	}

	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( '' === $stored ) {
			return '';
		}
		if ( 0 === strpos( $stored, 'p:' ) ) {
			return (string) base64_decode( substr( $stored, 2 ) ); // phpcs:ignore
		}
		if ( 0 !== strpos( $stored, 'g:' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 2 ), true ); // phpcs:ignore
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		if ( false === $out && self::no_salts() ) { // Saved before 1.1.1.
			$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::salt_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		}
		return false === $out ? '' : $out;
	}

	/** Lock everything saved with the old, guessable key again with the random one. */
	public static function relock() {
		if ( ! self::no_salts() ) {
			return;
		}
		foreach ( array( 'lifeboat_dest_gdrive', 'lifeboat_dest_onedrive', 'lifeboat_dest_dropbox', 'lifeboat_dest_box', 'lifeboat_dest_mega', 'lifeboat_encryption' ) as $name ) {
			$v = get_option( $name );
			if ( ! is_array( $v ) ) {
				continue;
			}
			foreach ( $v as $k => $text ) {
				$plain = is_string( $text ) && 0 === strpos( $text, 'g:' ) ? self::decrypt( $text ) : '';
				if ( '' !== $plain ) {
					$v[ $k ] = self::encrypt( $plain );
				}
			}
			update_option( $name, $v, false );
		}
	}
}
