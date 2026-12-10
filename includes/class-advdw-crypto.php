<?php
/**
 * Signing and encoding helpers for connections to Advanced Dashboard Dashboard.
 *
 * Ed25519 signatures via libsodium (WordPress ships sodium_compat when the
 * PHP extension is missing). See docs/connection-protocol.md.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Crypto {

	const PROTOCOL   = 1;
	const SIG_PREFIX = 'ADVDW-SIG-1';

	/** Max clock difference allowed on signed requests, in seconds. */
	const WINDOW = 300;

	const PUBLIC_KEY_BYTES = 32;
	const SECRET_KEY_BYTES = 64;
	const SIGNATURE_BYTES  = 64;

	/** @return bool Whether signing is available on this server. */
	public static function available() {
		return function_exists( 'sodium_crypto_sign_detached' ) && function_exists( 'random_bytes' );
	}

	public static function b64url_encode( $binary ) {
		return rtrim( strtr( base64_encode( $binary ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding keys and signatures, not obfuscation.
	}

	/**
	 * @param string $text b64url text.
	 * @return string Binary, or '' if invalid.
	 */
	public static function b64url_decode( $text ) {
		$text = (string) $text;
		if ( '' === $text || preg_match( '/[^A-Za-z0-9\-_]/', $text ) ) {
			return '';
		}
		$text = strtr( $text, '-_', '+/' );
		$pad  = strlen( $text ) % 4;
		if ( $pad ) {
			$text .= str_repeat( '=', 4 - $pad );
		}
		$binary = base64_decode( $text, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding keys and signatures, not obfuscation.
		return false === $binary ? '' : $binary;
	}

	/** @return string Random token, b64url. */
	public static function random( $bytes = 32 ) {
		return self::b64url_encode( random_bytes( $bytes ) );
	}

	/** @return string PKCE challenge for a verifier. */
	public static function challenge( $verifier ) {
		return self::b64url_encode( hash( 'sha256', (string) $verifier, true ) );
	}

	/** @return string Lookup key for a one-time code (codes are never stored as-is). */
	public static function code_hash( $code ) {
		return hash( 'sha256', 'advdw-code|' . (string) $code );
	}

	/** @return array{public:string,secret:string} New Ed25519 key pair, b64url. */
	public static function keypair() {
		$pair = sodium_crypto_sign_keypair();
		return array(
			'public' => self::b64url_encode( sodium_crypto_sign_publickey( $pair ) ),
			'secret' => self::b64url_encode( sodium_crypto_sign_secretkey( $pair ) ),
		);
	}

	/** @return bool Whether a value looks like a b64url Ed25519 public key. */
	public static function is_public_key( $key ) {
		return self::PUBLIC_KEY_BYTES === strlen( self::b64url_decode( $key ) );
	}

	/**
	 * The string that is signed for a request.
	 *
	 * @param string $method    HTTP method.
	 * @param string $route     REST route, e.g. /advdw/v1/summary.
	 * @param array  $query     Query parameters (rest_route is ignored).
	 * @param string $key_id    Connection ID.
	 * @param string $audience  Receiver's host.
	 * @param int    $timestamp Unix time.
	 * @param string $nonce     Random nonce.
	 * @param string $body      Raw body.
	 * @return string
	 */
	public static function canonical( $method, $route, $query, $key_id, $audience, $timestamp, $nonce, $body ) {
		$query = is_array( $query ) ? $query : array();
		unset( $query['rest_route'] );
		$query = array_map( 'strval', array_filter( $query, 'is_scalar' ) );
		ksort( $query, SORT_STRING );

		return implode(
			"\n",
			array(
				self::SIG_PREFIX,
				strtoupper( (string) $method ),
				'/' . ltrim( (string) $route, '/' ),
				http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ),
				(string) $key_id,
				strtolower( (string) $audience ),
				(string) (int) $timestamp,
				(string) $nonce,
				hash( 'sha256', (string) $body ),
			)
		);
	}

	/** @return string Signature, b64url. */
	public static function sign( $message, $secret_key ) {
		$secret = self::b64url_decode( $secret_key );
		if ( self::SECRET_KEY_BYTES !== strlen( $secret ) ) {
			return '';
		}
		return self::b64url_encode( sodium_crypto_sign_detached( (string) $message, $secret ) );
	}

	/** @return bool */
	public static function verify( $message, $signature, $public_key ) {
		$sig = self::b64url_decode( $signature );
		$key = self::b64url_decode( $public_key );
		if ( self::SIGNATURE_BYTES !== strlen( $sig ) || self::PUBLIC_KEY_BYTES !== strlen( $key ) ) {
			return false;
		}
		try {
			return sodium_crypto_sign_verify_detached( $sig, (string) $message, $key );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * Headers for an outgoing signed request.
	 *
	 * @param string $secret_key Sender's secret key.
	 * @param string $key_id     Connection ID.
	 * @param string $method     HTTP method.
	 * @param string $route      REST route.
	 * @param array  $query      Query parameters.
	 * @param string $audience   Receiver's host.
	 * @param string $body       Raw body.
	 * @return array
	 */
	public static function signed_headers( $secret_key, $key_id, $method, $route, $query, $audience, $body ) {
		$timestamp = time();
		$nonce     = self::random( 16 );
		return array(
			'X-ADVDW-Key-Id'    => $key_id,
			'X-ADVDW-Timestamp' => (string) $timestamp,
			'X-ADVDW-Nonce'     => $nonce,
			'X-ADVDW-Signature' => self::sign( self::canonical( $method, $route, $query, $key_id, $audience, $timestamp, $nonce, $body ), $secret_key ),
		);
	}

	/* ------------------------------------------------------------------
	 * Secret keys at rest
	 *
	 * The site's secret key is encrypted with a key derived from the auth
	 * salts in wp-config.php, so a copy of the database alone doesn't
	 * contain it. If the salts change, the connection needs re-pairing.
	 * ------------------------------------------------------------------ */

	private static function storage_key() {
		return hash_hmac( 'sha256', 'advdw-connection-key', wp_salt( 'auth' ), true );
	}

	/** @return string Encrypted secret, b64url. */
	public static function seal( $plain ) {
		$nonce = random_bytes( 24 );
		return self::b64url_encode( $nonce . sodium_crypto_secretbox( (string) $plain, $nonce, self::storage_key() ) );
	}

	/** @return string Decrypted secret, or '' if it can't be opened. */
	public static function unseal( $sealed ) {
		$raw = self::b64url_decode( $sealed );
		if ( strlen( $raw ) < 25 ) {
			return '';
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), self::storage_key() );
		} catch ( Throwable $e ) {
			return '';
		}
		return false === $plain ? '' : $plain;
	}
}
