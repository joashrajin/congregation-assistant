<?php
/**
 * Stateless RFC 4648 URL-safe base64 encoding and strict decoding helpers.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stateless RFC 4648 base64url codec shared across plugin modules.
 */
final class Base64Url {
	/**
	 * Encode raw binary bytes as unpadded RFC 4648 URL-safe base64.
	 *
	 * @param string $bytes Binary input bytes.
	 * @return string Unpadded base64url text.
	 */
	public static function encode( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes binary protocol, token, and envelope data as RFC 4648 base64url, never executable code.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Strictly decode RFC 4648 URL-safe base64 text.
	 *
	 * @param string $value         Encoded base64url text.
	 * @param bool   $allow_padding Whether to accept up to two trailing `=` padding characters.
	 * @return string|false Decoded binary bytes, or false when empty or malformed.
	 */
	public static function decode( string $value, bool $allow_padding = false ): string|false {
		// \z, not $: in PCRE `$` also matches before a final "\n", and the
		// strict base64_decode() below skips whitespace, so a trailing newline
		// would otherwise decode as if it were not there.
		$pattern = $allow_padding ? '/^[A-Za-z0-9_-]+={0,2}\z/' : '/^[A-Za-z0-9_-]+\z/';
		if ( '' === $value || 1 !== preg_match( $pattern, $value ) ) {
			return false;
		}
		$unpadded = $allow_padding ? rtrim( $value, '=' ) : $value;
		$padding  = ( 4 - ( strlen( $unpadded ) % 4 ) ) % 4;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Strictly decodes allowlist-validated RFC 4648 base64url data, never executable code.
		return base64_decode( strtr( $unpadded, '-_', '+/' ) . str_repeat( '=', $padding ), true );
	}
}
