<?php
/**
 * Local credential encryption helper for ForgeHub SMTP Mailer.
 *
 * @package ForgeHub_SMTP_Mailer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles AES-256-CBC encryption and decryption for stored SMTP passwords.
 */
class WPFH_SMTP_Crypto {

	/**
	 * Prefix identifying encrypted payloads.
	 *
	 * @var string
	 */
	const PREFIX = 'wpfh_enc_v1:';

	/**
	 * Derive a 32-byte key from WordPress auth salt.
	 *
	 * @return string
	 */
	private static function get_key() {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : ( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'wpfh-smtp-fallback-key' );
		return hash( 'sha256', $salt . '|forgehub-smtp-mailer', true );
	}

	/**
	 * Encrypt a plaintext secret.
	 *
	 * @param string $plaintext Secret to encrypt.
	 * @return string
	 */
	public static function encrypt( $plaintext ) {
		$plaintext = (string) $plaintext;
		if ( '' === $plaintext ) {
			return '';
		}
		if ( 0 === strpos( $plaintext, self::PREFIX ) ) {
			return $plaintext;
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return self::PREFIX . 'b64:' . base64_encode( $plaintext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$cipher = 'aes-256-cbc';
		$iv_len = openssl_cipher_iv_length( $cipher );
		if ( ! $iv_len || $iv_len < 1 ) {
			return self::PREFIX . 'b64:' . base64_encode( $plaintext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		try {
			$iv = random_bytes( $iv_len );
		} catch ( Exception $e ) {
			$iv = substr( hash( 'sha256', uniqid( '', true ), true ), 0, $iv_len );
		}

		$encrypted = openssl_encrypt( $plaintext, $cipher, self::get_key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $encrypted ) {
			return self::PREFIX . 'b64:' . base64_encode( $plaintext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$hmac = hash_hmac( 'sha256', $iv . $encrypted, self::get_key(), true );
		return self::PREFIX . base64_encode( $iv . $hmac . $encrypted ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored secret.
	 *
	 * @param string $stored Encrypted or legacy plaintext value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( '' === $stored ) {
			return '';
		}
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return $stored;
		}

		$payload = substr( $stored, strlen( self::PREFIX ) );
		if ( 0 === strpos( $payload, 'b64:' ) ) {
			$decoded = base64_decode( substr( $payload, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			return false !== $decoded ? $decoded : '';
		}

		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}

		$raw = base64_decode( $payload, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw ) {
			return '';
		}

		$cipher = 'aes-256-cbc';
		$iv_len = openssl_cipher_iv_length( $cipher );
		if ( strlen( $raw ) <= $iv_len + 32 ) {
			return '';
		}

		$iv        = substr( $raw, 0, $iv_len );
		$hmac      = substr( $raw, $iv_len, 32 );
		$encrypted = substr( $raw, $iv_len + 32 );
		$expected  = hash_hmac( 'sha256', $iv . $encrypted, self::get_key(), true );

		if ( ! hash_equals( $expected, $hmac ) ) {
			return '';
		}

		$decrypted = openssl_decrypt( $encrypted, $cipher, self::get_key(), OPENSSL_RAW_DATA, $iv );
		return false !== $decrypted ? $decrypted : '';
	}
}
