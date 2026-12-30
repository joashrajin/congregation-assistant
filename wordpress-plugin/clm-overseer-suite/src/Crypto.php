<?php
/**
 * Authenticated encryption and domain-separated key services.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Authenticated encryption for emergency records, integration credentials,
 * public-session transport keys, and private-media metadata.
 *
 * Define CLM_DATA_KEY in wp-config.php or an environment-specific secrets
 * include. Accepted encodings are `base64:<32 decoded bytes>`, `hex:<64 hex
 * characters>`, or an exact 32-byte binary string. A passphrase is rejected:
 * callers must provision a cryptographically random 256-bit key.
 *
 * No WordPress salt, default, generated key, or previous key is tried. Losing
 * this key makes encrypted data unrecoverable; changing it requires an explicit
 * decrypt/re-encrypt migration while the old key is still available.
 * Public credential hashes separately require an equally strict CLM_TOKEN_KEY;
 * compromise of a database alone must not permit offline invite-token checks.
 * The two keys must contain different bytes; sensitive operations fail closed
 * if they are equal, even when key material has already been cached.
 */
final class Crypto {
	// Version 2 introduced per-purpose HKDF key separation in addition to AAD.
	private const ENVELOPE_VERSION   = 2;
	private const ALGORITHM          = 'A256GCM';
	private const MAX_ENVELOPE_BYTES = 16_777_216;

	/**
	 * Decoded data-encryption root key.
	 *
	 * @var string|null
	 */
	private static ?string $key = null;

	/**
	 * Validated data-key identifier stored in encrypted envelopes.
	 *
	 * @var string|null
	 */
	private static ?string $key_id = null;

	/**
	 * Decoded public-credential hashing key.
	 *
	 * @var string|null
	 */
	private static ?string $token_key = null;

	/** Determine whether valid, distinct encryption keys are configured. */
	public static function is_configured(): bool {
		try {
			self::key();
			return true;
		} catch ( CryptoException ) {
			return false;
		}
	}

	/**
	 * Return a strictly decoded plugin key for other security subsystems.
	 * Keeping this decoder here prevents a key accepted by Site Health from
	 * being rejected by invitations, privacy tools, or browser-session checks.
	 *
	 * @param string $constant_name Allowlisted key constant name.
	 *
	 * @return string Exactly 32 decoded key bytes.
	 * @throws CryptoException When the constant is unsupported or invalid.
	 */
	public static function configured_key( string $constant_name ): string {
		if ( ! in_array( $constant_name, array( 'CLM_DATA_KEY', 'CLM_TOKEN_KEY' ), true ) ) {
			throw new CryptoException( 'Unsupported Congregation Assistant key constant.' );
		}
		if ( ! defined( $constant_name ) || ! is_string( constant( $constant_name ) ) || '' === constant( $constant_name ) ) {
			throw new CryptoException( 'The requested Congregation Assistant key is not configured.' );
		}
		return self::decode_key( (string) constant( $constant_name ), $constant_name );
	}

	/**
	 * Return the validated public-credential hashing key.
	 *
	 * @return string Exactly 32 decoded key bytes.
	 * @throws CryptoException When key configuration is invalid.
	 */
	public static function token_key_material(): string {
		return self::token_key();
	}

	/**
	 * Derive stable, purpose-separated key material for a data-bound subsystem.
	 *
	 * This is intentionally rooted in CLM_DATA_KEY, not CLM_TOKEN_KEY. It is for
	 * persistent encrypted-data support such as private-media namespaces and
	 * keyed fingerprints that must survive routine invite/session-key rotation.
	 *
	 * @param string $purpose Stable subsystem purpose.
	 *
	 * @return string Purpose-separated 32-byte key.
	 * @throws CryptoException When the purpose or root keys are invalid.
	 */
	public static function data_subkey( string $purpose ): string {
		if ( ! preg_match( '/^[a-z0-9._:-]{1,100}$/', $purpose ) ) {
			throw new CryptoException( 'Data subkey purpose is invalid.' );
		}

		return hash_hkdf(
			'sha256',
			self::key(),
			32,
			'clm/subsystem/' . $purpose . '/v1',
			self::site_uuid()
		);
	}

	/**
	 * Return the validated data-key identifier.
	 *
	 * @return string Stable key identifier.
	 * @throws CryptoException When key configuration is invalid.
	 */
	public static function key_id(): string {
		self::key();
		return (string) self::$key_id;
	}

	/**
	 * Encrypt plaintext with purpose- and record-bound authentication.
	 *
	 * @param string   $plaintext Plaintext bytes.
	 * @param string   $purpose   Stable encryption purpose.
	 * @param string   $record_id Stable record identifier.
	 * @param int|null $group_id  Optional group context.
	 *
	 * @return string Serialized authenticated-encryption envelope.
	 * @throws CryptoException When the key/AAD is invalid or encryption fails.
	 */
	public static function encrypt(
		string $plaintext,
		string $purpose,
		string $record_id,
		?int $group_id = null
	): string {
		$aad        = self::aad( $purpose, $record_id, $group_id );
		$key        = self::purpose_key( $purpose );
		$iv         = random_bytes( 12 );
		$tag        = '';
		$ciphertext = openssl_encrypt(
			$plaintext,
			'aes-256-gcm',
			$key,
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			$aad,
			16
		);

		if ( ! is_string( $ciphertext ) || strlen( $tag ) !== 16 ) {
			throw new CryptoException( 'Sensitive data encryption failed.' );
		}

		try {
			return wp_json_encode(
				array(
					'v'   => self::ENVELOPE_VERSION,
					'alg' => self::ALGORITHM,
					'kid' => self::key_id(),
					'iv'  => self::base64url_encode( $iv ),
					'tag' => self::base64url_encode( $tag ),
					'ct'  => self::base64url_encode( $ciphertext ),
				),
				JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
			);
		} catch ( \JsonException $exception ) {
			throw new CryptoException( 'Encrypted envelope serialization failed.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception is chained as the previous throwable, not output.
		}
	}

	/**
	 * Authenticate and decrypt a record-bound envelope.
	 *
	 * @param string   $envelope  Serialized encrypted envelope.
	 * @param string   $purpose   Expected encryption purpose.
	 * @param string   $record_id Expected record identifier.
	 * @param int|null $group_id  Expected group context.
	 *
	 * @return string Authenticated plaintext bytes.
	 * @throws CryptoException On malformed/tampered data, wrong AAD, or key id.
	 */
	public static function decrypt(
		string $envelope,
		string $purpose,
		string $record_id,
		?int $group_id = null
	): string {
		if ( '' === $envelope || strlen( $envelope ) > self::MAX_ENVELOPE_BYTES ) {
			throw new CryptoException( 'Encrypted envelope has an invalid size.' );
		}

		try {
			$parsed = json_decode( $envelope, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			throw new CryptoException( 'Encrypted envelope is not valid JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception is chained as the previous throwable, not output.
		}

		if ( ! is_array( $parsed )
			|| ( $parsed['v'] ?? null ) !== self::ENVELOPE_VERSION
			|| ( $parsed['alg'] ?? null ) !== self::ALGORITHM
			|| ! is_string( $parsed['kid'] ?? null )
			|| 1 !== preg_match( '/^[A-Za-z0-9._:-]{1,64}$/', $parsed['kid'] )
			|| ! is_string( $parsed['iv'] ?? null )
			|| ! is_string( $parsed['tag'] ?? null )
			|| ! is_string( $parsed['ct'] ?? null )
		) {
			throw new CryptoException( 'Encrypted envelope format is unsupported.' );
		}

		$current_key_id = self::key_id();
		if ( ! hash_equals( $current_key_id, $parsed['kid'] ) ) {
			throw new CryptoException( 'Encrypted data was produced with a different configured key.' );
		}

		$iv         = self::base64url_decode( $parsed['iv'] );
		$tag        = self::base64url_decode( $parsed['tag'] );
		$ciphertext = self::base64url_decode( $parsed['ct'] );
		if ( strlen( $iv ) !== 12 || strlen( $tag ) !== 16 ) {
			throw new CryptoException( 'Encrypted envelope parameters are invalid.' );
		}

		$aad       = self::aad( $purpose, $record_id, $group_id );
		$plaintext = openssl_decrypt(
			$ciphertext,
			'aes-256-gcm',
			self::purpose_key( $purpose ),
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			$aad
		);
		if ( ! is_string( $plaintext ) ) {
			throw new CryptoException( 'Encrypted data authentication failed.' );
		}

		return $plaintext;
	}

	/**
	 * Domain-separated credential hash. Raw invite/session/CSRF tokens must
	 * never be stored, logged, or placed in audit metadata.
	 *
	 * @param string $raw_token Raw public credential.
	 * @param string $purpose   Stable credential purpose.
	 *
	 * @return string Lowercase hexadecimal credential hash.
	 * @throws CryptoException When the token or purpose is invalid.
	 */
	public static function token_hash( string $raw_token, string $purpose = 'generic' ): string {
		if ( '' === $raw_token ) {
			throw new CryptoException( 'A public token cannot be empty.' );
		}
		if ( ! preg_match( '/^[a-z0-9._:-]{1,100}$/', $purpose ) ) {
			throw new CryptoException( 'Token purpose is invalid.' );
		}
		// Keep byte-for-byte parity with the public-form credential verifier.
		return hash_hmac( 'sha256', $purpose . "\0" . $raw_token, self::token_key() );
	}

	/**
	 * Compare a raw public credential with a stored domain-separated hash.
	 *
	 * @param string $raw_token   Raw public credential.
	 * @param string $stored_hash Stored hexadecimal hash.
	 * @param string $purpose     Stable credential purpose.
	 *
	 * @return bool Whether the credential matches.
	 * @throws CryptoException When token-key configuration is invalid.
	 */
	public static function token_matches(
		string $raw_token,
		string $stored_hash,
		string $purpose = 'generic'
	): bool {
		if ( ! preg_match( '/^[a-f0-9]{64}$/i', $stored_hash ) ) {
			return false;
		}
		return hash_equals( strtolower( $stored_hash ), self::token_hash( $raw_token, $purpose ) );
	}

	/**
	 * Return the validated data-encryption root key.
	 *
	 * @return string Exactly 32 decoded key bytes.
	 * @throws CryptoException When key configuration is invalid.
	 */
	private static function key(): string {
		self::ensure_keys_loaded();
		self::assert_distinct_keys( (string) self::$key, (string) self::$token_key );
		return (string) self::$key;
	}

	/**
	 * Return the validated public-credential root key.
	 *
	 * @return string Exactly 32 decoded key bytes.
	 * @throws CryptoException When key configuration is invalid.
	 */
	private static function token_key(): string {
		self::ensure_keys_loaded();
		self::assert_distinct_keys( (string) self::$key, (string) self::$token_key );
		return (string) self::$token_key;
	}

	/**
	 * Load and validate both keys as a unit. Keeping the values local until all
	 * checks pass prevents one valid key from being cached when its peer is
	 * missing, malformed, or identical.
	 *
	 * @throws CryptoException When either key is missing, invalid, or identical.
	 */
	private static function ensure_keys_loaded(): void {
		if ( null !== self::$key && null !== self::$token_key && null !== self::$key_id ) {
			return;
		}

		if ( ! defined( 'CLM_DATA_KEY' ) || ! is_string( CLM_DATA_KEY ) || '' === CLM_DATA_KEY ) {
			throw new CryptoException(
				'CLM_DATA_KEY is required for sensitive Congregation Assistant operations and must be configured outside the database.'
			);
		}
		if ( ! defined( 'CLM_TOKEN_KEY' ) || ! is_string( CLM_TOKEN_KEY ) || '' === CLM_TOKEN_KEY ) {
			throw new CryptoException(
				'CLM_TOKEN_KEY is required before public invite or session tokens can be issued or verified.'
			);
		}

		$key       = self::configured_key( 'CLM_DATA_KEY' );
		$token_key = self::configured_key( 'CLM_TOKEN_KEY' );
		self::assert_distinct_keys( $key, $token_key );

		$key_id = defined( 'CLM_DATA_KEY_ID' ) && is_string( CLM_DATA_KEY_ID )
			? CLM_DATA_KEY_ID
			: 'sha256-' . substr( hash( 'sha256', $key ), 0, 16 );
		if ( ! preg_match( '/^[A-Za-z0-9._:-]{1,64}$/', $key_id ) ) {
			throw new CryptoException( 'CLM_DATA_KEY_ID contains unsupported characters.' );
		}

		self::$key       = $key;
		self::$token_key = $token_key;
		self::$key_id    = $key_id;
	}

	/**
	 * Require the data and token keys to contain different bytes.
	 *
	 * @param string $key       Decoded data key.
	 * @param string $token_key Decoded token key.
	 *
	 * @throws CryptoException When the keys are identical.
	 */
	private static function assert_distinct_keys( string $key, string $token_key ): void {
		if ( hash_equals( $key, $token_key ) ) {
			throw new CryptoException(
				'CLM_DATA_KEY and CLM_TOKEN_KEY must be different random 32-byte secrets.'
			);
		}
	}

	/**
	 * Derive an independent AES key for each data purpose. The purpose is also
	 * authenticated in the AAD, so a ciphertext cannot be moved between fields
	 * even when its record and group identifiers happen to match.
	 *
	 * @param string $purpose Stable encryption purpose.
	 *
	 * @return string Purpose-separated 32-byte AES key.
	 * @throws CryptoException When the purpose or root key is invalid.
	 */
	private static function purpose_key( string $purpose ): string {
		if ( ! preg_match( '/^[a-z0-9._:-]{1,100}$/', $purpose ) ) {
			throw new CryptoException( 'Encryption purpose is invalid.' );
		}

		return hash_hkdf(
			'sha256',
			self::key(),
			32,
			'clm/data/' . $purpose . '/v1',
			self::site_uuid()
		);
	}

	/**
	 * Decode one strictly formatted 256-bit key.
	 *
	 * @param string $configured    Configured encoded or raw key value.
	 * @param string $constant_name Allowlisted key constant name for context.
	 *
	 * @return string Exactly 32 decoded key bytes.
	 * @throws CryptoException When the configured value is not exactly 32 bytes.
	 */
	private static function decode_key( string $configured, string $constant_name ): string {
		if ( 1 !== preg_match( '/^[A-Z][A-Z0-9_]{0,99}$/', $constant_name ) ) {
			throw new CryptoException( 'The Congregation Assistant key identifier is invalid.' );
		}
		if ( str_starts_with( $configured, 'base64:' ) ) {
			$key = base64_decode( substr( $configured, 7 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes documented key material, never executable code.
		} elseif ( str_starts_with( $configured, 'hex:' ) ) {
			$hex = substr( $configured, 4 );
			$key = 64 === strlen( $hex ) && ctype_xdigit( $hex ) ? hex2bin( $hex ) : false;
		} else {
			$key = 32 === strlen( $configured ) ? $configured : false;
		}

		if ( ! is_string( $key ) || strlen( $key ) !== 32 ) {
			throw new CryptoException( 'A Congregation Assistant key must be exactly 32 random bytes encoded as base64:, hex:, or raw binary.' );
		}
		return $key;
	}

	/**
	 * Build canonical additional authenticated data for an envelope.
	 *
	 * @param string   $purpose   Stable encryption purpose.
	 * @param string   $record_id Stable record identifier.
	 * @param int|null $group_id  Optional group context.
	 *
	 * @return string Canonical JSON authentication context.
	 * @throws CryptoException When context input or serialization is invalid.
	 */
	private static function aad( string $purpose, string $record_id, ?int $group_id ): string {
		if ( ! preg_match( '/^[a-z0-9._:-]{1,100}$/', $purpose ) ) {
			throw new CryptoException( 'Encryption purpose is invalid.' );
		}
		if ( '' === $record_id || strlen( $record_id ) > 191 || preg_match( '/[\x00-\x1F\x7F]/', $record_id ) ) {
			throw new CryptoException( 'Encryption record id is invalid.' );
		}
		if ( null !== $group_id && ( $group_id < 1 || $group_id > 65535 ) ) {
			throw new CryptoException( 'Encryption group id is invalid.' );
		}

		try {
			return wp_json_encode(
				array(
					'namespace'        => 'clm-overseer-suite',
					'envelope_version' => self::ENVELOPE_VERSION,
					'key_id'           => self::key_id(),
					'site_uuid'        => self::site_uuid(),
					'purpose'          => $purpose,
					'record_id'        => $record_id,
					'group_id'         => $group_id,
				),
				JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
			);
		} catch ( \JsonException $exception ) {
			throw new CryptoException( 'Encryption context serialization failed.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception is chained as the previous throwable, not output.
		}
	}

	/**
	 * Return the immutable installation UUID used in key derivation and AAD.
	 *
	 * @return string Lowercase WordPress UUID.
	 * @throws CryptoException When site identity is missing or invalid.
	 */
	private static function site_uuid(): string {
		$site_uuid = get_option( Installer::SITE_UUID_OPTION, '' );
		if ( ! is_string( $site_uuid ) || ! wp_is_uuid( $site_uuid ) ) {
			throw new CryptoException(
				'Congregation Assistant site identity is missing or invalid; restore it from backup before using sensitive data.'
			);
		}
		return strtolower( $site_uuid );
	}

	/**
	 * Encode binary envelope material as unpadded base64url.
	 *
	 * @param string $value Binary bytes.
	 *
	 * @return string Unpadded base64url text.
	 */
	private static function base64url_encode( string $value ): string {
		return Base64Url::encode( $value );
	}

	/**
	 * Decode and validate unpadded base64url envelope material.
	 *
	 * @param string $value Unpadded base64url text.
	 *
	 * @return string Decoded binary bytes.
	 * @throws CryptoException When the value is empty or malformed.
	 */
	private static function base64url_decode( string $value ): string {
		$decoded = Base64Url::decode( $value );
		if ( false === $decoded ) {
			throw new CryptoException( 'Encrypted envelope contains invalid base64url data.' );
		}
		return $decoded;
	}
}
