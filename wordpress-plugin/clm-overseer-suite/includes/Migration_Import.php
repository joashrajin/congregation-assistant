<?php
/**
 * Encrypted migration bundle importer (clm-migration-v1).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Privacy_Notice;
use CLM\OverseerSuite\Domain\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic messages, never rendered as HTML.
/**
 * Imports an authenticated encrypted `clm-migration-v1` envelope
 * (`HKDF-SHA256` + `AES-256-GCM`) exported from Congregation Assistant Platform
 * (`/workspace/export`) or `Migration_Export`.
 *
 * Contract: congregation-assistant-platform/docs/MIGRATION-BUNDLE-V1.md.
 */
final class Migration_Import {
	public const FORMAT = 'clm-migration-v1';
	public const ALG    = 'A256GCM';
	public const KDF    = 'hkdf-sha256';
	public const INFO   = 'clm-migration-v1:bundle';
	public const AAD    = 'clm-migration-v1|A256GCM';

	public const AUDIT_ACTION = 'migration.bundle_imported';

	public const MAX_BUNDLE_BYTES      = 5242880; // 5 MiB.
	public const MAX_PARTICIPANTS      = 2000;
	public const MAX_WEEKS             = 500;
	public const MAX_PARTS             = 5000;
	public const MAX_DEVICES           = 500;
	public const MAX_DEFERRED_MODULES  = 50;
	public const MAX_SCOPES_PER_DEVICE = 40;

	private const UID_PATTERN            = '/\A[A-Za-z0-9_-]{8,64}\z/';
	private const HEX64_PATTERN          = '/\A[0-9a-f]{64}\z/';
	private const SCOPE_PATTERN          = '/\A[a-z0-9-]+:[a-z0-9-]+\z/';
	private const DATE_PATTERN           = '/\A\d{4}-\d{2}-\d{2}\z/';
	private const MONTH_PATTERN          = '/\A\d{4}-\d{2}\z/';
	private const TIMEZONE_PATTERN       = '/\A(UTC|[A-Za-z_]+\/[A-Za-z0-9_+-]+(\/[A-Za-z0-9_+-]+)?)\z/';
	private const NEVER_EXPIRES_DATETIME = '9999-12-31 23:59:59';

	/**
	 * Default gender assigned only when inserting a new participant row.
	 *
	 * `clm-migration-v1` does not export participant gender, while WordPress
	 * enforces `gender` NOT NULL in `array( 'M', 'F' )`. Existing rows keep
	 * their stored gender unchanged on update.
	 */
	private const DEFAULT_NEW_PARTICIPANT_GENDER = 'M';

	/**
	 * Fixed 27-byte ASN.1 DER header for an uncompressed P-256 SubjectPublicKeyInfo.
	 *
	 * @var string
	 */
	private const P256_SPKI_DER_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d03010703420004';

	/**
	 * Allowed participant roleKind values in MigrationBundleV1.
	 *
	 * @var list<string>
	 */
	private const ALLOWED_ROLES = array(
		'publisher',
		'group_overseer',
		'ministerial_servant',
		'elder',
		'secretary',
		'coordinator',
	);

	/**
	 * Allowed midweek meeting day slugs.
	 *
	 * @var list<string>
	 */
	private const MIDWEEK_DAYS = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday' );

	/**
	 * Allowed weekend meeting day slugs.
	 *
	 * @var list<string>
	 */
	private const WEEKEND_DAYS = array( 'saturday', 'sunday' );

	/**
	 * Allowed meeting part section slugs.
	 *
	 * @var list<string>
	 */
	private const ALLOWED_SECTIONS = array( 'treasures', 'ministry', 'living', 'weekend' );

	/**
	 * Parse a 32-byte transfer key encoded as raw hex, canonical base64,
	 * `hex:<hex>`, or `base64:<base64>`.
	 *
	 * Never includes the raw key value in thrown exception messages.
	 *
	 * @param string $raw Operator-supplied transfer key string.
	 * @return string Raw 32-byte binary key.
	 * @throws \InvalidArgumentException When the key format or length is invalid.
	 */
	public static function decode_transfer_key( string $raw ): string {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			throw new \InvalidArgumentException( 'Transfer key is required.' );
		}

		$mode  = 'auto';
		$value = $trimmed;
		if ( str_starts_with( strtolower( $trimmed ), 'hex:' ) ) {
			$mode  = 'hex';
			$value = substr( $trimmed, 4 );
		} elseif ( str_starts_with( strtolower( $trimmed ), 'base64:' ) ) {
			$mode  = 'base64';
			$value = substr( $trimmed, 7 );
		}

		if ( 'hex' === $mode || ( 'auto' === $mode && 1 === preg_match( '/\A[0-9a-fA-F]{64}\z/', $value ) ) ) {
			if ( 1 !== preg_match( '/\A[0-9a-fA-F]{64}\z/', $value ) ) {
				throw new \InvalidArgumentException( 'Hex transfer key must be exactly 64 hexadecimal characters (32 bytes).' );
			}
			$decoded = hex2bin( $value );
			if ( false === $decoded || 32 !== strlen( $decoded ) ) {
				throw new \InvalidArgumentException( 'Hex transfer key could not be decoded to 32 bytes.' );
			}
			return $decoded;
		}

		if ( 44 !== strlen( $value ) ) {
			throw new \InvalidArgumentException( 'Transfer key must be 32 bytes encoded as 64-char hex or canonical 44-char base64.' );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding 32-byte cryptographic transfer key.
		$decoded = base64_decode( $value, true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Enforcing canonical base64 encoding.
		if ( false === $decoded || 32 !== strlen( $decoded ) || base64_encode( $decoded ) !== $value ) {
			throw new \InvalidArgumentException( 'Base64 transfer key must be canonical 44-char base64 encoding of 32 bytes.' );
		}
		return $decoded;
	}

	/**
	 * Verify the outer `clm-migration-v1` envelope and decrypt its payload using
	 * `HKDF-SHA256` and `AES-256-GCM`.
	 *
	 * @param array<string,mixed> $envelope     Decoded outer JSON envelope.
	 * @param string              $transfer_key Raw 32-byte binary transfer key.
	 * @return array<string,mixed> Decoded inner JSON payload array.
	 * @throws \InvalidArgumentException When the transfer key is not 32 raw bytes.
	 * @throws \RuntimeException         When envelope validation, decryption, or JSON decoding fails.
	 */
	public static function open_bundle( array $envelope, string $transfer_key ): array {
		if ( 32 !== strlen( $transfer_key ) ) {
			throw new \InvalidArgumentException( 'Transfer key must be exactly 32 raw bytes.' );
		}

		$format = $envelope['format'] ?? null;
		$alg    = $envelope['alg'] ?? null;
		$kdf    = $envelope['kdf'] ?? null;
		if ( self::FORMAT !== $format || self::ALG !== $alg || self::KDF !== $kdf ) {
			throw new \RuntimeException( 'Unsupported migration envelope format, algorithm, or KDF.' );
		}

		$salt = self::strict_base64url_decode( $envelope['salt'] ?? null, 'salt' );
		$iv   = self::strict_base64url_decode( $envelope['iv'] ?? null, 'iv' );
		$tag  = self::strict_base64url_decode( $envelope['tag'] ?? null, 'tag' );
		$ct   = self::strict_base64url_decode( $envelope['ct'] ?? null, 'ct' );

		if ( 16 !== strlen( $salt ) ) {
			throw new \RuntimeException( 'Migration envelope salt must be exactly 16 bytes.' );
		}
		if ( 12 !== strlen( $iv ) ) {
			throw new \RuntimeException( 'Migration envelope IV must be exactly 12 bytes.' );
		}
		if ( 16 !== strlen( $tag ) ) {
			throw new \RuntimeException( 'Migration envelope authentication tag must be exactly 16 bytes.' );
		}
		if ( '' === $ct ) {
			throw new \RuntimeException( 'Migration envelope ciphertext must not be empty.' );
		}

		$subkey    = hash_hkdf( 'sha256', $transfer_key, 32, self::INFO, $salt );
		$plaintext = openssl_decrypt( $ct, 'aes-256-gcm', $subkey, OPENSSL_RAW_DATA, $iv, $tag, self::AAD );
		if ( false === $plaintext || '' === $plaintext ) {
			throw new \RuntimeException( 'Could not decrypt migration bundle: invalid transfer key or tampered envelope.' );
		}

		$payload = json_decode( $plaintext, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) ) {
			throw new \RuntimeException( 'Decrypted migration bundle is not a valid JSON object.' );
		}

		return $payload;
	}

	/**
	 * Strictly validate and normalize a decrypted MigrationBundleV1 payload in memory.
	 *
	 * Enforces bounds, UID regexes, uniqueness, foreign keys within the bundle,
	 * role-plan device scopes/modes, P-256 SPKI DER format, and timestamp syntax
	 * before any database operation occurs.
	 *
	 * @param array<string,mixed> $payload Raw decoded inner JSON object.
	 * @return array<string,mixed> Validated normalized bundle.
	 * @throws \RuntimeException When any field violates the clm-migration-v1 contract.
	 */
	public static function validate_bundle( array $payload ): array {
		if ( 1 !== ( $payload['schemaVersion'] ?? null ) ) {
			throw new \RuntimeException( 'Unsupported migration bundle schemaVersion; expected integer 1.' );
		}

		$exported_at = self::require_timestamp_mysql( $payload['exportedAt'] ?? null, 'exportedAt' );
		$source_site = self::validate_source_site( $payload['sourceSite'] ?? null );

		// Participants.
		$raw_participants = $payload['participants'] ?? null;
		if ( ! is_array( $raw_participants ) || ! array_is_list( $raw_participants ) ) {
			throw new \RuntimeException( 'participants must be a JSON array.' );
		}
		if ( count( $raw_participants ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( sprintf( 'participants exceeds maximum of %d entries.', self::MAX_PARTICIPANTS ) );
		}

		$participants         = array();
		$participant_role_map = array();
		$seen_participants    = array();
		foreach ( $raw_participants as $idx => $entry ) {
			if ( ! is_array( $entry ) ) {
				throw new \RuntimeException( sprintf( 'participants[%d] must be an object.', $idx ) );
			}
			$uid = self::require_uid( $entry['participantUid'] ?? null, sprintf( 'participants[%d].participantUid', $idx ) );
			$key = strtolower( $uid );
			if ( isset( $seen_participants[ $key ] ) ) {
				throw new \RuntimeException( sprintf( 'Duplicate participantUid detected at participants[%d].', $idx ) );
			}
			$seen_participants[ $key ] = true;

			$display_name = self::require_string_length( $entry['displayName'] ?? null, 2, 120, sprintf( 'participants[%d].displayName', $idx ) );
			$group_label  = self::optional_string_max( $entry['groupLabel'] ?? null, 60, sprintf( 'participants[%d].groupLabel', $idx ) );
			$role_kind    = $entry['roleKind'] ?? null;
			if ( ! is_string( $role_kind ) || ! in_array( $role_kind, self::ALLOWED_ROLES, true ) ) {
				throw new \RuntimeException( sprintf( 'Invalid roleKind at participants[%d].', $idx ) );
			}
			if ( ! is_bool( $entry['active'] ?? null ) ) {
				throw new \RuntimeException( sprintf( 'participants[%d].active must be a boolean.', $idx ) );
			}
			$ack_raw = $entry['privacyNoticeRevisionAck'] ?? 0;
			if ( ! is_int( $ack_raw ) || $ack_raw < 0 || $ack_raw > Privacy_Notice::REVISION_MAX ) {
				throw new \RuntimeException( sprintf( 'participants[%d].privacyNoticeRevisionAck must be an integer between 0 and %d.', $idx, Privacy_Notice::REVISION_MAX ) );
			}

			$participant_role_map[ $uid ] = $role_kind;
			$participants[]               = array(
				'participantUid'           => $uid,
				'displayName'              => $display_name,
				'groupLabel'               => $group_label,
				'roleKind'                 => $role_kind,
				'active'                   => $entry['active'],
				'privacyNoticeRevisionAck' => $ack_raw,
			);
		}

		// Meeting weeks.
		$raw_weeks = $payload['meetingWeeks'] ?? null;
		if ( ! is_array( $raw_weeks ) || ! array_is_list( $raw_weeks ) ) {
			throw new \RuntimeException( 'meetingWeeks must be a JSON array.' );
		}
		if ( count( $raw_weeks ) > self::MAX_WEEKS ) {
			throw new \RuntimeException( sprintf( 'meetingWeeks exceeds maximum of %d entries.', self::MAX_WEEKS ) );
		}

		$meeting_weeks = array();
		$seen_weeks    = array();
		foreach ( $raw_weeks as $idx => $entry ) {
			if ( ! is_array( $entry ) ) {
				throw new \RuntimeException( sprintf( 'meetingWeeks[%d] must be an object.', $idx ) );
			}
			$week_uid = self::require_uid( $entry['weekUid'] ?? null, sprintf( 'meetingWeeks[%d].weekUid', $idx ) );
			$week_key = strtolower( $week_uid );
			if ( isset( $seen_weeks[ $week_key ] ) ) {
				throw new \RuntimeException( sprintf( 'Duplicate weekUid detected at meetingWeeks[%d].', $idx ) );
			}
			$seen_weeks[ $week_key ] = $week_uid;

			$week_date      = self::require_string_length( $entry['weekDate'] ?? null, 2, 60, sprintf( 'meetingWeeks[%d].weekDate', $idx ) );
			$bible_reading  = self::optional_string_max( $entry['bibleReading'] ?? null, 120, sprintf( 'meetingWeeks[%d].bibleReading', $idx ) );
			$meeting_date   = self::require_date( $entry['meetingDate'] ?? null, sprintf( 'meetingWeeks[%d].meetingDate', $idx ) );
			$weekend_date   = self::require_date( $entry['weekendDate'] ?? null, sprintf( 'meetingWeeks[%d].weekendDate', $idx ) );
			$schedule_month = self::require_month( $entry['scheduleMonth'] ?? null, sprintf( 'meetingWeeks[%d].scheduleMonth', $idx ) );
			$row_version    = self::require_string_length( $entry['rowVersion'] ?? null, 8, 64, sprintf( 'meetingWeeks[%d].rowVersion', $idx ) );

			foreach ( array( 'cancelled', 'circuitVisit', 'rescheduled', 'archived' ) as $flag ) {
				if ( ! is_bool( $entry[ $flag ] ?? null ) ) {
					throw new \RuntimeException( sprintf( 'meetingWeeks[%d].%s must be a boolean.', $idx, $flag ) );
				}
			}

			$meeting_weeks[] = array(
				'weekUid'       => $week_uid,
				'weekDate'      => $week_date,
				'bibleReading'  => $bible_reading,
				'meetingDate'   => $meeting_date,
				'weekendDate'   => $weekend_date,
				'scheduleMonth' => $schedule_month,
				'cancelled'     => $entry['cancelled'],
				'circuitVisit'  => $entry['circuitVisit'],
				'rescheduled'   => $entry['rescheduled'],
				'archived'      => $entry['archived'],
				'rowVersion'    => $row_version,
			);
		}

		// Meeting parts.
		$raw_parts = $payload['meetingParts'] ?? null;
		if ( ! is_array( $raw_parts ) || ! array_is_list( $raw_parts ) ) {
			throw new \RuntimeException( 'meetingParts must be a JSON array.' );
		}
		if ( count( $raw_parts ) > self::MAX_PARTS ) {
			throw new \RuntimeException( sprintf( 'meetingParts exceeds maximum of %d entries.', self::MAX_PARTS ) );
		}

		$meeting_parts = array();
		$seen_parts    = array();
		foreach ( $raw_parts as $idx => $entry ) {
			if ( ! is_array( $entry ) ) {
				throw new \RuntimeException( sprintf( 'meetingParts[%d] must be an object.', $idx ) );
			}
			$part_uid = self::require_uid( $entry['partUid'] ?? null, sprintf( 'meetingParts[%d].partUid', $idx ) );
			$part_key = strtolower( $part_uid );
			if ( isset( $seen_parts[ $part_key ] ) ) {
				throw new \RuntimeException( sprintf( 'Duplicate partUid detected at meetingParts[%d].', $idx ) );
			}
			$seen_parts[ $part_key ] = true;

			$week_uid = self::require_uid( $entry['weekUid'] ?? null, sprintf( 'meetingParts[%d].weekUid', $idx ) );
			if ( ! isset( $seen_weeks[ strtolower( $week_uid ) ] ) ) {
				throw new \RuntimeException( sprintf( 'meetingParts[%d].weekUid references an unknown weekUid.', $idx ) );
			}

			$section = $entry['section'] ?? null;
			if ( ! is_string( $section ) || ! in_array( $section, self::ALLOWED_SECTIONS, true ) ) {
				throw new \RuntimeException( sprintf( 'Invalid section at meetingParts[%d].', $idx ) );
			}
			$part_number = $entry['partNumber'] ?? null;
			if ( ! is_int( $part_number ) || $part_number < 0 || $part_number > 500 ) {
				throw new \RuntimeException( sprintf( 'meetingParts[%d].partNumber must be an integer between 0 and 500.', $idx ) );
			}
			$title        = self::require_string_length( $entry['title'] ?? null, 1, 160, sprintf( 'meetingParts[%d].title', $idx ) );
			$duration_raw = $entry['duration'] ?? null;
			if ( null !== $duration_raw && ( ! is_int( $duration_raw ) || $duration_raw < 0 || $duration_raw > 300 ) ) {
				throw new \RuntimeException( sprintf( 'meetingParts[%d].duration must be null or an integer between 0 and 300.', $idx ) );
			}
			$part_type_raw = $entry['partType'] ?? 'standard';
			$part_type     = self::require_string_length( $part_type_raw, 1, 60, sprintf( 'meetingParts[%d].partType', $idx ) );
			if ( ! is_bool( $entry['requiresAssistant'] ?? null ) ) {
				throw new \RuntimeException( sprintf( 'meetingParts[%d].requiresAssistant must be a boolean.', $idx ) );
			}

			$assigned_uid = null;
			if ( null !== ( $entry['assignedParticipantUid'] ?? null ) ) {
				$assigned_uid = self::require_uid( $entry['assignedParticipantUid'], sprintf( 'meetingParts[%d].assignedParticipantUid', $idx ) );
				if ( ! isset( $participant_role_map[ $assigned_uid ] ) ) {
					throw new \RuntimeException( sprintf( 'meetingParts[%d].assignedParticipantUid references an unknown participant.', $idx ) );
				}
			}

			$assistant_uid = null;
			if ( null !== ( $entry['assistantParticipantUid'] ?? null ) ) {
				$assistant_uid = self::require_uid( $entry['assistantParticipantUid'], sprintf( 'meetingParts[%d].assistantParticipantUid', $idx ) );
				if ( ! isset( $participant_role_map[ $assistant_uid ] ) ) {
					throw new \RuntimeException( sprintf( 'meetingParts[%d].assistantParticipantUid references an unknown participant.', $idx ) );
				}
			}

			$meeting_parts[] = array(
				'partUid'                 => $part_uid,
				'weekUid'                 => $week_uid,
				'section'                 => $section,
				'partNumber'              => $part_number,
				'title'                   => $title,
				'duration'                => $duration_raw,
				'partType'                => $part_type,
				'requiresAssistant'       => $entry['requiresAssistant'],
				'assignedParticipantUid'  => $assigned_uid,
				'assistantParticipantUid' => $assistant_uid,
			);
		}

		// Mobile devices.
		$raw_devices = $payload['mobileDevices'] ?? null;
		if ( ! is_array( $raw_devices ) || ! array_is_list( $raw_devices ) ) {
			throw new \RuntimeException( 'mobileDevices must be a JSON array.' );
		}
		if ( count( $raw_devices ) > self::MAX_DEVICES ) {
			throw new \RuntimeException( sprintf( 'mobileDevices exceeds maximum of %d entries.', self::MAX_DEVICES ) );
		}

		$mobile_devices = array();
		$seen_devices   = array();
		foreach ( $raw_devices as $idx => $entry ) {
			if ( ! is_array( $entry ) ) {
				throw new \RuntimeException( sprintf( 'mobileDevices[%d] must be an object.', $idx ) );
			}
			$device_uid = self::require_uid( $entry['deviceUid'] ?? null, sprintf( 'mobileDevices[%d].deviceUid', $idx ) );
			$device_key = strtolower( $device_uid );
			if ( isset( $seen_devices[ $device_key ] ) ) {
				throw new \RuntimeException( sprintf( 'Duplicate deviceUid detected at mobileDevices[%d].', $idx ) );
			}
			$seen_devices[ $device_key ] = true;

			$participant_uid = self::require_uid( $entry['participantUid'] ?? null, sprintf( 'mobileDevices[%d].participantUid', $idx ) );
			if ( ! isset( $participant_role_map[ $participant_uid ] ) ) {
				throw new \RuntimeException( sprintf( 'mobileDevices[%d].participantUid references an unknown participant.', $idx ) );
			}

			$mode     = $entry['mode'] ?? null;
			$platform = $entry['platform'] ?? null;
			if ( ! is_string( $mode ) || ! in_array( $mode, array( 'participant', 'admin' ), true ) ) {
				throw new \RuntimeException( sprintf( 'Invalid mode at mobileDevices[%d].', $idx ) );
			}
			if ( ! is_string( $platform ) || ! in_array( $platform, array( 'android', 'web' ), true ) ) {
				throw new \RuntimeException( sprintf( 'Invalid platform at mobileDevices[%d].', $idx ) );
			}

			$allowed_plan = self::default_plan_for_participant( $participant_role_map[ $participant_uid ], $platform );
			if ( $mode !== $allowed_plan['mode'] ) {
				throw new \RuntimeException( sprintf( 'mobileDevices[%d].mode does not match the participant role plan.', $idx ) );
			}

			$device_name = self::require_string_length( $entry['deviceName'] ?? null, 1, 120, sprintf( 'mobileDevices[%d].deviceName', $idx ) );
			$app_version = self::require_string_length( $entry['appVersion'] ?? null, 1, 40, sprintf( 'mobileDevices[%d].appVersion', $idx ) );
			$spki        = self::require_p256_spki_b64( $entry['publicKeySpkiB64'] ?? null, sprintf( 'mobileDevices[%d].publicKeySpkiB64', $idx ) );

			$raw_scopes = $entry['scopes'] ?? null;
			if ( ! is_array( $raw_scopes ) || ! array_is_list( $raw_scopes ) || array() === $raw_scopes || count( $raw_scopes ) > self::MAX_SCOPES_PER_DEVICE ) {
				throw new \RuntimeException( sprintf( 'mobileDevices[%d].scopes must be a non-empty array with at most %d items.', $idx, self::MAX_SCOPES_PER_DEVICE ) );
			}
			$scopes = array();
			foreach ( $raw_scopes as $scope ) {
				if ( ! is_string( $scope ) || 1 !== preg_match( self::SCOPE_PATTERN, $scope ) ) {
					throw new \RuntimeException( sprintf( 'Invalid scope entry at mobileDevices[%d].scopes.', $idx ) );
				}
				if ( ! in_array( $scope, $allowed_plan['scopes'], true ) ) {
					throw new \RuntimeException( sprintf( 'mobileDevices[%d].scopes exceeds the allowed scopes for this participant role.', $idx ) );
				}
				if ( ! in_array( $scope, $scopes, true ) ) {
					$scopes[] = $scope;
				}
			}

			$access_hash        = self::require_hex64( $entry['accessTokenHash'] ?? null, sprintf( 'mobileDevices[%d].accessTokenHash', $idx ) );
			$refresh_hash       = self::require_hex64( $entry['refreshTokenHash'] ?? null, sprintf( 'mobileDevices[%d].refreshTokenHash', $idx ) );
			$access_expires_at  = self::require_timestamp_mysql( $entry['accessExpiresAt'] ?? null, sprintf( 'mobileDevices[%d].accessExpiresAt', $idx ) );
			$refresh_expires_at = self::require_timestamp_mysql( $entry['refreshExpiresAt'] ?? null, sprintf( 'mobileDevices[%d].refreshExpiresAt', $idx ), true );

			$inbox_hash = null;
			if ( null !== ( $entry['inboxVersionTokenHash'] ?? null ) ) {
				$inbox_hash = self::require_hex64( $entry['inboxVersionTokenHash'], sprintf( 'mobileDevices[%d].inboxVersionTokenHash', $idx ) );
			}

			$last_seen_at = null;
			if ( null !== ( $entry['lastSeenAt'] ?? null ) ) {
				$last_seen_at = self::require_timestamp_mysql( $entry['lastSeenAt'], sprintf( 'mobileDevices[%d].lastSeenAt', $idx ) );
			}

			$mobile_devices[] = array(
				'deviceUid'             => $device_uid,
				'participantUid'        => $participant_uid,
				'mode'                  => $mode,
				'platform'              => $platform,
				'deviceName'            => $device_name,
				'appVersion'            => $app_version,
				'publicKeySpkiB64'      => $spki['b64'],
				'publicKeyFingerprint'  => hash( 'sha256', $spki['der'] ),
				'scopes'                => $scopes,
				'accessTokenHash'       => $access_hash,
				'accessExpiresAt'       => $access_expires_at,
				'refreshTokenHash'      => $refresh_hash,
				'refreshExpiresAt'      => $refresh_expires_at,
				'inboxVersionTokenHash' => $inbox_hash,
				'lastSeenAt'            => $last_seen_at,
			);
		}

		$deferred_modules = self::normalize_deferred_modules( $payload['deferredModules'] ?? array() );

		return array(
			'schemaVersion'   => 1,
			'exportedAt'      => $exported_at,
			'sourceSite'      => $source_site,
			'participants'    => $participants,
			'meetingWeeks'    => $meeting_weeks,
			'meetingParts'    => $meeting_parts,
			'mobileDevices'   => $mobile_devices,
			'deferredModules' => $deferred_modules,
		);
	}

	/**
	 * Produce a read-only create/update/skip plan against the live WordPress database.
	 *
	 * @param array<string,mixed> $bundle Validated bundle from `validate_bundle()`.
	 * @return array{sourceSite:array{congregationName:string,timezone:string},counts:array{participants:array{create:int,update:int,skip:int},meetingWeeks:array{create:int,update:int,skip:int},meetingParts:array{create:int,update:int,skip:int},mobileDevices:array{create:int,update:int,skip:int}},deferredModules:list<array{module:string,count:int}>,newParticipantsDefaultGender:int}
	 * @throws \RuntimeException When required tables cannot be queried.
	 */
	public static function plan_import( array $bundle ): array {
		global $wpdb;

		$participants_table = Tables::name( 'participants' );
		$weeks_table        = Tables::name( 'meeting_weeks' );
		$parts_table        = Tables::name( 'meeting_parts' );
		$devices_table      = Tables::name( 'mobile_devices' );

		$participant_counts  = array(
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
		);
		$existing_pids       = self::load_existing_ids( $participants_table );
		$bundle_participants = is_array( $bundle['participants'] ?? null ) ? $bundle['participants'] : array();
		foreach ( $bundle_participants as $entry ) {
			$uid = (string) ( $entry['participantUid'] ?? '' );
			if ( isset( $existing_pids[ $uid ] ) ) {
				++$participant_counts['update'];
			} else {
				++$participant_counts['create'];
			}
		}

		$week_counts   = array(
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
		);
		$existing_wids = self::table_exists( $weeks_table ) ? self::load_existing_ids( $weeks_table ) : array();
		$bundle_weeks  = is_array( $bundle['meetingWeeks'] ?? null ) ? $bundle['meetingWeeks'] : array();
		foreach ( $bundle_weeks as $entry ) {
			$uid = (string) ( $entry['weekUid'] ?? '' );
			if ( isset( $existing_wids[ $uid ] ) ) {
				++$week_counts['update'];
			} else {
				++$week_counts['create'];
			}
		}

		$part_counts    = array(
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
		);
		$existing_ptids = self::table_exists( $parts_table ) ? self::load_existing_ids( $parts_table ) : array();
		$bundle_parts   = is_array( $bundle['meetingParts'] ?? null ) ? $bundle['meetingParts'] : array();
		foreach ( $bundle_parts as $entry ) {
			$uid = (string) ( $entry['partUid'] ?? '' );
			if ( isset( $existing_ptids[ $uid ] ) ) {
				++$part_counts['update'];
			} else {
				++$part_counts['create'];
			}
		}

		$device_counts    = array(
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
		);
		$existing_devices = array();
		if ( self::table_exists( $devices_table ) ) {
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, revoked_at FROM %i', $devices_table ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'Could not inspect existing mobile devices for dry-run plan.' );
			}
			foreach ( $rows as $row ) {
				$did = (string) ( $row['id'] ?? '' );
				if ( '' !== $did ) {
					$existing_devices[ $did ] = null !== ( $row['revoked_at'] ?? null ) && '' !== (string) $row['revoked_at'];
				}
			}
		}
		$bundle_devices = is_array( $bundle['mobileDevices'] ?? null ) ? $bundle['mobileDevices'] : array();
		foreach ( $bundle_devices as $entry ) {
			$uid = (string) ( $entry['deviceUid'] ?? '' );
			if ( isset( $existing_devices[ $uid ] ) ) {
				if ( $existing_devices[ $uid ] ) {
					++$device_counts['skip'];
				} else {
					++$device_counts['update'];
				}
			} else {
				++$device_counts['create'];
			}
		}

		$source_site = is_array( $bundle['sourceSite'] ?? null ) ? $bundle['sourceSite'] : array();

		return array(
			'sourceSite'                   => array(
				'congregationName' => (string) ( $source_site['congregationName'] ?? '' ),
				'timezone'         => (string) ( $source_site['timezone'] ?? 'UTC' ),
			),
			'counts'                       => array(
				'participants'  => $participant_counts,
				'meetingWeeks'  => $week_counts,
				'meetingParts'  => $part_counts,
				'mobileDevices' => $device_counts,
			),
			'deferredModules'              => is_array( $bundle['deferredModules'] ?? null ) ? $bundle['deferredModules'] : array(),
			'newParticipantsDefaultGender' => $participant_counts['create'],
		);
	}

	/**
	 * Apply a validated MigrationBundleV1 atomically inside `Db::transaction()`.
	 *
	 * When `$dry_run` is true, returns the read-only plan with zero DB writes
	 * and zero audit writes.
	 *
	 * @param array<string,mixed> $bundle        Validated bundle from `validate_bundle()`.
	 * @param int                 $actor_user_id Authenticated WordPress user ID.
	 * @param bool                $dry_run       When true, skip all writes.
	 * @return array<string,mixed> Summary including `dryRun`, `counts`, `deferredModules`, `newParticipantsDefaultGender`, and `auditId` (when applied).
	 * @throws \RuntimeException When any database write, uniqueness check, or audit log fails.
	 */
	public static function apply_bundle( array $bundle, int $actor_user_id, bool $dry_run = false ): array {
		if ( $dry_run ) {
			$plan           = self::plan_import( $bundle );
			$plan['dryRun'] = true;
			return $plan;
		}

		$now                = gmdate( 'Y-m-d H:i:s' );
		$participant_counts = array(
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
		);
		$week_counts        = array(
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
		);
		$part_counts        = array(
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
		);
		$device_counts      = array(
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
		);
		$audit_id           = 0;

		Db::transaction(
			static function () use (
				$bundle,
				$actor_user_id,
				$now,
				&$participant_counts,
				&$week_counts,
				&$part_counts,
				&$device_counts,
				&$audit_id
			): void {
				global $wpdb;

				$groups_table       = Tables::name( 'groups' );
				$participants_table = Tables::name( 'participants' );
				$weeks_table        = Tables::name( 'meeting_weeks' );
				$parts_table        = Tables::name( 'meeting_parts' );
				$assignments_table  = Tables::name( 'assignments' );
				$devices_table      = Tables::name( 'mobile_devices' );
				$settings_table     = Tables::name( 'settings' );

				// 1. Groups (upsert by label).
				$group_id_by_label   = array();
				$bundle_participants = is_array( $bundle['participants'] ?? null ) ? $bundle['participants'] : array();
				if ( self::table_exists( $groups_table ) ) {
					Db::clear_error();
					$existing_groups = $wpdb->get_results(
						$wpdb->prepare( 'SELECT id, label FROM %i WHERE deleted_at IS NULL', $groups_table ),
						ARRAY_A
					);
					if ( Db::has_error() || ! is_array( $existing_groups ) ) {
						throw new \RuntimeException( 'Could not read existing congregation groups.' );
					}
					foreach ( $existing_groups as $row ) {
						$gid   = (int) ( $row['id'] ?? 0 );
						$label = trim( (string) ( $row['label'] ?? '' ) );
						if ( $gid > 0 && '' !== $label ) {
							$group_id_by_label[ $label ] = $gid;
						}
					}

					foreach ( $bundle_participants as $entry ) {
						$label = $entry['groupLabel'] ?? null;
						if ( ! is_string( $label ) || '' === $label || isset( $group_id_by_label[ $label ] ) ) {
							continue;
						}
						$public_id = 'grp_' . substr( hash( 'sha256', $label ), 0, 20 );
						Db::clear_error();
						$res = $wpdb->insert(
							$groups_table,
							array(
								'public_id'         => $public_id,
								'label'             => $label,
								'setup_placeholder' => 0,
								'active'            => 1,
								'created_at'        => $now,
								'updated_at'        => $now,
							)
						);
						Db::assert_write( $res, 'Could not insert congregation group during migration import.' );
						$new_gid                     = (int) $wpdb->insert_id;
						$group_id_by_label[ $label ] = $new_gid;
					}
				}

				// 2. Participants (preserve existing gender & name split when displayName unchanged).
				$participant_group_map = array();
				foreach ( $bundle_participants as $entry ) {
					$uid          = (string) $entry['participantUid'];
					$display_name = (string) $entry['displayName'];
					$group_label  = $entry['groupLabel'] ?? null;
					$group_id     = ( is_string( $group_label ) && isset( $group_id_by_label[ $group_label ] ) ) ? $group_id_by_label[ $group_label ] : null;
					$role_kind    = (string) $entry['roleKind'];
					$is_elder     = in_array( $role_kind, array( 'elder', 'secretary', 'coordinator' ), true ) ? 1 : 0;
					$is_ms        = 'ministerial_servant' === $role_kind ? 1 : 0;
					$active       = true === $entry['active'] ? 1 : 0;

					$participant_group_map[ $uid ] = $group_id;

					Db::clear_error();
					$existing = $wpdb->get_row(
						$wpdb->prepare(
							'SELECT id, first_name, last_name, gender, is_elder, is_ministerial_servant FROM %i WHERE id = %s LIMIT 1',
							$participants_table,
							$uid
						),
						ARRAY_A
					);
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'Could not read participant during migration import.' );
					}

					if ( is_array( $existing ) ) {
						$existing_name = trim( (string) ( $existing['first_name'] ?? '' ) . ' ' . (string) ( $existing['last_name'] ?? '' ) );
						if ( $existing_name === $display_name ) {
							$first_name = (string) ( $existing['first_name'] ?? '' );
							$last_name  = (string) ( $existing['last_name'] ?? '' );
						} else {
							list( $first_name, $last_name ) = self::split_display_name( $display_name );
						}

						$effective_elder = $is_elder || 1 === (int) ( $existing['is_elder'] ?? 0 ) ? 1 : 0;
						$effective_ms    = 1 === $effective_elder ? 0 : ( $is_ms || 1 === (int) ( $existing['is_ministerial_servant'] ?? 0 ) ? 1 : 0 );

						Db::clear_error();
						$res = $wpdb->update(
							$participants_table,
							array(
								'group_id'               => $group_id,
								'first_name'             => $first_name,
								'last_name'              => $last_name,
								'active'                 => $active,
								'is_elder'               => $effective_elder,
								'is_ministerial_servant' => $effective_ms,
								'updated_at'             => $now,
							),
							array( 'id' => $uid )
						);
						Db::assert_write( $res, 'Could not update participant during migration import.' );
						++$participant_counts['update'];
					} else {
						list( $first_name, $last_name ) = self::split_display_name( $display_name );
						Db::clear_error();
						$res = $wpdb->insert(
							$participants_table,
							array(
								'id'                     => $uid,
								'group_id'               => $group_id,
								'first_name'             => $first_name,
								'last_name'              => $last_name,
								'gender'                 => self::DEFAULT_NEW_PARTICIPANT_GENDER,
								'active'                 => $active,
								'is_elder'               => $is_elder,
								'is_ministerial_servant' => $is_ms,
								'created_at'             => $now,
								'updated_at'             => $now,
							)
						);
						Db::assert_write( $res, 'Could not insert participant during migration import.' );
						++$participant_counts['create'];
					}
				}

				// 3. Meeting weeks (check UNIQUE(year, week_date) collisions).
				$bundle_weeks = is_array( $bundle['meetingWeeks'] ?? null ) ? $bundle['meetingWeeks'] : array();
				if ( array() !== $bundle_weeks && self::table_exists( $weeks_table ) ) {
					foreach ( $bundle_weeks as $entry ) {
						$week_uid       = (string) $entry['weekUid'];
						$week_date      = (string) $entry['weekDate'];
						$bible_reading  = is_string( $entry['bibleReading'] ?? null ) ? $entry['bibleReading'] : '';
						$schedule_month = (string) $entry['scheduleMonth'];
						$year           = (int) substr( $schedule_month, 0, 4 );
						$month          = (int) substr( $schedule_month, 5, 2 );

						Db::clear_error();
						$existing_by_id = $wpdb->get_row(
							$wpdb->prepare( 'SELECT id, row_version FROM %i WHERE id = %s LIMIT 1', $weeks_table, $week_uid ),
							ARRAY_A
						);
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'Could not read meeting week during migration import.' );
						}

						Db::clear_error();
						$collision = $wpdb->get_row(
							$wpdb->prepare(
								'SELECT id FROM %i WHERE year = %d AND week_date = %s AND id != %s LIMIT 1',
								$weeks_table,
								$year,
								$week_date,
								$week_uid
							),
							ARRAY_A
						);
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'Could not check meeting week uniqueness during migration import.' );
						}
						if ( is_array( $collision ) ) {
							throw new \RuntimeException( sprintf( 'Meeting week (%04d, %s) collides with an existing week row having a different ID.', $year, $week_date ) );
						}

						if ( is_array( $existing_by_id ) ) {
							$next_ver = max( 1, (int) ( $existing_by_id['row_version'] ?? 1 ) ) + 1;
							Db::clear_error();
							$res = $wpdb->update(
								$weeks_table,
								array(
									'week_date'     => $week_date,
									'bible_reading' => $bible_reading,
									'month'         => $month,
									'year'          => $year,
									'row_version'   => $next_ver,
									'updated_at'    => $now,
								),
								array( 'id' => $week_uid )
							);
							Db::assert_write( $res, 'Could not update meeting week during migration import.' );
							++$week_counts['update'];
						} else {
							Db::clear_error();
							$res = $wpdb->insert(
								$weeks_table,
								array(
									'id'            => $week_uid,
									'week_date'     => $week_date,
									'bible_reading' => $bible_reading,
									'month'         => $month,
									'year'          => $year,
									'row_version'   => 1,
									'created_at'    => $now,
									'updated_at'    => $now,
								)
							);
							Db::assert_write( $res, 'Could not insert meeting week during migration import.' );
							++$week_counts['create'];
						}
					}
				}

				// 4. Meeting parts & 5. Main-hall assignments.
				$bundle_parts = is_array( $bundle['meetingParts'] ?? null ) ? $bundle['meetingParts'] : array();
				if ( array() !== $bundle_parts && self::table_exists( $parts_table ) ) {
					$has_assignments = self::table_exists( $assignments_table );
					foreach ( $bundle_parts as $entry ) {
						$part_uid = (string) $entry['partUid'];
						Db::clear_error();
						$existing_part = $wpdb->get_row(
							$wpdb->prepare( 'SELECT id, row_version FROM %i WHERE id = %s LIMIT 1', $parts_table, $part_uid ),
							ARRAY_A
						);
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'Could not read meeting part during migration import.' );
						}

						$part_data = array(
							'meeting_week_id'    => (string) $entry['weekUid'],
							'section'            => (string) $entry['section'],
							'part_number'        => (int) $entry['partNumber'],
							'title'              => (string) $entry['title'],
							'duration'           => $entry['duration'],
							'part_type'          => (string) $entry['partType'],
							'requires_assistant' => true === $entry['requiresAssistant'] ? 1 : 0,
							'updated_at'         => $now,
						);

						if ( is_array( $existing_part ) ) {
							$part_data['row_version'] = max( 1, (int) ( $existing_part['row_version'] ?? 1 ) ) + 1;
							Db::clear_error();
							$res = $wpdb->update( $parts_table, $part_data, array( 'id' => $part_uid ) );
							Db::assert_write( $res, 'Could not update meeting part during migration import.' );
							++$part_counts['update'];
						} else {
							$part_data['id']          = $part_uid;
							$part_data['row_version'] = 1;
							$part_data['created_at']  = $now;
							Db::clear_error();
							$res = $wpdb->insert( $parts_table, $part_data );
							Db::assert_write( $res, 'Could not insert meeting part during migration import.' );
							++$part_counts['create'];
						}

						if ( $has_assignments ) {
							$assigned_uid  = $entry['assignedParticipantUid'] ?? null;
							$assistant_uid = $entry['assistantParticipantUid'] ?? null;
							if ( is_string( $assigned_uid ) && '' !== $assigned_uid ) {
								self::upsert_assignment(
									$assignments_table,
									$part_uid,
									'student',
									$assigned_uid,
									$participant_group_map[ $assigned_uid ] ?? null,
									$actor_user_id,
									$now
								);
							}
							if ( is_string( $assistant_uid ) && '' !== $assistant_uid ) {
								self::upsert_assignment(
									$assignments_table,
									$part_uid,
									'assistant',
									$assistant_uid,
									$participant_group_map[ $assistant_uid ] ?? null,
									$actor_user_id,
									$now
								);
							}
						}
					}
				}

				// 6. Mobile devices.
				$bundle_devices = is_array( $bundle['mobileDevices'] ?? null ) ? $bundle['mobileDevices'] : array();
				if ( array() !== $bundle_devices && self::table_exists( $devices_table ) ) {
					foreach ( $bundle_devices as $entry ) {
						$device_uid   = (string) $entry['deviceUid'];
						$fingerprint  = (string) $entry['publicKeyFingerprint'];
						$access_hash  = (string) $entry['accessTokenHash'];
						$refresh_hash = (string) $entry['refreshTokenHash'];
						$scopes_json  = wp_json_encode( $entry['scopes'] );
						if ( ! is_string( $scopes_json ) ) {
							throw new \RuntimeException( 'Could not encode mobile device scopes JSON.' );
						}

						Db::clear_error();
						$existing_device = $wpdb->get_row(
							$wpdb->prepare( 'SELECT id, revoked_at FROM %i WHERE id = %s LIMIT 1', $devices_table, $device_uid ),
							ARRAY_A
						);
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'Could not read mobile device during migration import.' );
						}

						if ( is_array( $existing_device ) && null !== ( $existing_device['revoked_at'] ?? null ) && '' !== (string) $existing_device['revoked_at'] ) {
							++$device_counts['skip'];
							continue;
						}

						Db::clear_error();
						$conflict = $wpdb->get_row(
							$wpdb->prepare(
								'SELECT id FROM %i WHERE id != %s AND (public_key_fingerprint = %s OR access_token_hash = %s OR refresh_token_hash = %s) LIMIT 1',
								$devices_table,
								$device_uid,
								$fingerprint,
								$access_hash,
								$refresh_hash
							),
							ARRAY_A
						);
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'Could not check mobile device uniqueness during migration import.' );
						}
						if ( is_array( $conflict ) ) {
							throw new \RuntimeException( 'Mobile device conflicts with an existing device public key or token hash.' );
						}

						$device_data = array(
							'participant_id'         => (string) $entry['participantUid'],
							'mode'                   => (string) $entry['mode'],
							'scopes'                 => $scopes_json,
							'public_key_der'         => (string) $entry['publicKeySpkiB64'],
							'public_key_fingerprint' => $fingerprint,
							'access_token_hash'      => $access_hash,
							'access_expires_at'      => (string) $entry['accessExpiresAt'],
							'refresh_token_hash'     => $refresh_hash,
							'refresh_expires_at'     => (string) $entry['refreshExpiresAt'],
							'device_name'            => (string) $entry['deviceName'],
							'platform'               => (string) $entry['platform'],
							'app_version'            => (string) $entry['appVersion'],
							'inbox_check_token'      => $entry['inboxVersionTokenHash'],
							'last_seen_at'           => $entry['lastSeenAt'],
							'updated_at'             => $now,
						);

						if ( is_array( $existing_device ) ) {
							Db::clear_error();
							$res = $wpdb->update( $devices_table, $device_data, array( 'id' => $device_uid ) );
							Db::assert_write( $res, 'Could not update mobile device during migration import.' );
							++$device_counts['update'];
						} else {
							$device_data['id']         = $device_uid;
							$device_data['created_by'] = $actor_user_id;
							$device_data['created_at'] = $now;
							Db::clear_error();
							$res = $wpdb->insert( $devices_table, $device_data );
							Db::assert_write( $res, 'Could not insert mobile device during migration import.' );
							++$device_counts['create'];
						}
					}
				}

				// 7. Non-encrypted Congregation_Profile and Privacy_Notice settings.
				if ( self::table_exists( $settings_table ) && is_array( $bundle['sourceSite'] ?? null ) ) {
					$site = $bundle['sourceSite'];
					self::upsert_plain_setting( $settings_table, 'congregationName', (string) $site['congregationName'], $actor_user_id, $now );
					self::upsert_plain_setting( $settings_table, 'midweekMeetingDay', (string) $site['midweekMeetingDay'], $actor_user_id, $now );
					self::upsert_plain_setting( $settings_table, 'weekendMeetingDay', (string) $site['weekendMeetingDay'], $actor_user_id, $now );

					$privacy_json = wp_json_encode(
						array(
							'enabled'     => true === ( $site['privacyNoticeEnabled'] ?? false ),
							'revision'    => (int) ( $site['privacyNoticeRevision'] ?? 1 ),
							'text'        => is_string( $site['privacyNoticeText'] ?? null ) ? $site['privacyNoticeText'] : '',
							'buttonLabel' => is_string( $site['privacyNoticeButtonLabel'] ?? null ) ? $site['privacyNoticeButtonLabel'] : Privacy_Notice::DEFAULT_BUTTON_LABEL,
						)
					);
					if ( is_string( $privacy_json ) ) {
						self::upsert_plain_setting( $settings_table, Privacy_Notice::SETTING_KEY, $privacy_json, $actor_user_id, $now );
					}
				}

				// 8. Audit event (never stores transfer key, token hashes, or PII).
				$record_count = $participant_counts['create'] + $participant_counts['update']
					+ $week_counts['create'] + $week_counts['update']
					+ $part_counts['create'] + $part_counts['update']
					+ $device_counts['create'] + $device_counts['update'];

				$logged = Audit::log(
					'migration.bundle_imported',
					'migration',
					self::FORMAT,
					null,
					'success',
					array(
						'format'       => self::FORMAT,
						'record_count' => $record_count,
						'created'      => $participant_counts['create'] + $week_counts['create'] + $part_counts['create'] + $device_counts['create'],
						'updated'      => $participant_counts['update'] + $week_counts['update'] + $part_counts['update'] + $device_counts['update'],
						'skipped'      => $participant_counts['skip'] + $week_counts['skip'] + $part_counts['skip'] + $device_counts['skip'],
					)
				);
				if ( false === $logged ) {
					throw new \RuntimeException( 'Required migration import audit event could not be written.' );
				}
				$audit_id = $logged;
			}
		);

		$source_site = is_array( $bundle['sourceSite'] ?? null ) ? $bundle['sourceSite'] : array();

		return array(
			'dryRun'                       => false,
			'sourceSite'                   => array(
				'congregationName' => (string) ( $source_site['congregationName'] ?? '' ),
				'timezone'         => (string) ( $source_site['timezone'] ?? 'UTC' ),
			),
			'counts'                       => array(
				'participants'  => $participant_counts,
				'meetingWeeks'  => $week_counts,
				'meetingParts'  => $part_counts,
				'mobileDevices' => $device_counts,
			),
			'deferredModules'              => is_array( $bundle['deferredModules'] ?? null ) ? $bundle['deferredModules'] : array(),
			'newParticipantsDefaultGender' => $participant_counts['create'],
			'auditId'                      => $audit_id,
		);
	}

	/**
	 * Authorize the operator, validate and read an encrypted bundle file outside
	 * web roots, decrypt and validate it, then dry-run or apply it atomically.
	 *
	 * @param string $in_path          Absolute path to encrypted bundle JSON file.
	 * @param string $transfer_key_raw Encoded 32-byte transfer key (hex, base64, hex:, base64:).
	 * @param bool   $dry_run          When true, validate and diff without writing.
	 * @return array<string,mixed> Import or dry-run summary.
	 * @throws \RuntimeException When authorization, file validation, decryption, validation, or DB writes fail.
	 */
	public static function import_from_file( string $in_path, string $transfer_key_raw, bool $dry_run = false ): array {
		self::require_operator();
		$path = self::validate_input_path( $in_path, 'Input bundle path' );
		$key  = self::decode_transfer_key( $transfer_key_raw );

		$raw = self::read_bounded_regular_file( $path, self::MAX_BUNDLE_BYTES, 'Input bundle file' );
		if ( '' === trim( $raw ) ) {
			throw new \RuntimeException( 'Input bundle file is empty.' );
		}

		$envelope = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $envelope ) ) {
			throw new \RuntimeException( 'Input bundle file is not valid JSON.' );
		}

		$payload = self::open_bundle( $envelope, $key );
		$bundle  = self::validate_bundle( $payload );

		return self::apply_bundle( $bundle, get_current_user_id(), $dry_run );
	}

	/**
	 * WP-CLI handler for:
	 * `wp clm import-migration --in=<file> (--key-env=<VAR> | --key-file=<file> | --key=<value>) [--dry-run]`.
	 *
	 * @param array<int,string>   $args       Unused positional args.
	 * @param array<string,mixed> $assoc_args Named options.
	 * @when after_wp_load
	 */
	public static function import_command( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );

		$in_path = isset( $assoc_args['in'] ) && is_string( $assoc_args['in'] ) ? trim( $assoc_args['in'] ) : '';
		if ( '' === $in_path ) {
			\WP_CLI::error( 'Provide --in=/path/outside/webroot/congregation.clm-migration.enc' );
		}

		$dry_run = isset( $assoc_args['dry-run'] ) && false !== $assoc_args['dry-run'] && '0' !== (string) $assoc_args['dry-run'] && 'false' !== strtolower( (string) $assoc_args['dry-run'] );

		try {
			$transfer_key_raw = self::resolve_cli_key( $assoc_args );
			$result           = self::import_from_file( $in_path, $transfer_key_raw, $dry_run );
		} catch ( \Throwable $error ) {
			\WP_CLI::error( $error->getMessage() );
		}

		$counts = is_array( $result['counts'] ?? null ) ? $result['counts'] : array();
		if ( $dry_run ) {
			\WP_CLI::success( 'Dry-run complete. No database changes were written.' );
		} else {
			\WP_CLI::success( 'Encrypted clm-migration-v1 bundle imported successfully.' );
		}

		foreach ( array( 'participants', 'meetingWeeks', 'meetingParts', 'mobileDevices' ) as $bucket ) {
			$c = is_array( $counts[ $bucket ] ?? null ) ? $counts[ $bucket ] : array(
				'create' => 0,
				'update' => 0,
				'skip'   => 0,
			);
			\WP_CLI::line(
				sprintf(
					'%s: create=%d update=%d skip=%d',
					$bucket,
					(int) ( $c['create'] ?? 0 ),
					(int) ( $c['update'] ?? 0 ),
					(int) ( $c['skip'] ?? 0 )
				)
			);
		}

		$deferred = is_array( $result['deferredModules'] ?? null ) ? $result['deferredModules'] : array();
		if ( array() !== $deferred ) {
			\WP_CLI::line( sprintf( 'Deferred modules listed in bundle (not imported): %d', count( $deferred ) ) );
		}

		$default_gender_count = (int) ( $result['newParticipantsDefaultGender'] ?? 0 );
		if ( $default_gender_count > 0 ) {
			\WP_CLI::line(
				sprintf(
					'Note: %d new participant(s) defaulted to gender M because clm-migration-v1 does not export gender; review them in WordPress.',
					$default_gender_count
				)
			);
		}

		\WP_CLI::line( 'Note: CLM_TOKEN_KEY carryover is manual outside the bundle for existing mobile devices to keep authenticating without re-pairing.' );
	}

	/**
	 * Resolve the transfer key from CLI options, preferring `--key-env` or `--key-file`.
	 *
	 * @param array<string,mixed> $assoc_args Named WP-CLI options.
	 * @return string Raw encoded transfer key string.
	 * @throws \RuntimeException When zero or multiple key sources are provided or the source is unsafe.
	 */
	private static function resolve_cli_key( array $assoc_args ): string {
		$key_env  = isset( $assoc_args['key-env'] ) && is_string( $assoc_args['key-env'] ) ? trim( $assoc_args['key-env'] ) : '';
		$key_file = isset( $assoc_args['key-file'] ) && is_string( $assoc_args['key-file'] ) ? trim( $assoc_args['key-file'] ) : '';
		$key_arg  = isset( $assoc_args['key'] ) && is_string( $assoc_args['key'] ) ? trim( $assoc_args['key'] ) : '';

		$sources = ( '' !== $key_env ? 1 : 0 ) + ( '' !== $key_file ? 1 : 0 ) + ( '' !== $key_arg ? 1 : 0 );
		if ( 0 === $sources ) {
			throw new \RuntimeException( 'Provide a transfer key via --key-env=<VAR> or --key-file=<path> (preferred), or --key=<value>.' );
		}
		if ( $sources > 1 ) {
			throw new \RuntimeException( 'Specify only one of --key-env, --key-file, or --key.' );
		}

		if ( '' !== $key_env ) {
			if ( 1 !== preg_match( '/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key_env ) ) {
				throw new \RuntimeException( 'Invalid --key-env variable name.' );
			}
			$env_val = getenv( $key_env );
			if ( false === $env_val || '' === trim( $env_val ) ) {
				throw new \RuntimeException( sprintf( 'Environment variable %s is not set or is empty.', $key_env ) );
			}
			return trim( $env_val );
		}

		if ( '' !== $key_file ) {
			$validated = self::validate_input_path( $key_file, 'Key file path', true );
			return trim( self::read_bounded_regular_file( $validated, 4096, 'Key file' ) );
		}

		if ( class_exists( 'WP_CLI' ) ) {
			\WP_CLI::warning( 'Passing --key on the command line may expose it in shell history or process listings; prefer --key-env or --key-file.' );
		}
		return $key_arg;
	}

	/**
	 * Require an authenticated WordPress operator with security management authority.
	 *
	 * @throws \RuntimeException When anonymous or lacking Capabilities::MANAGE_SECURITY.
	 */
	private static function require_operator(): void {
		if ( get_current_user_id() <= 0 ) {
			throw new \RuntimeException( 'Use the WP-CLI global --user=<login|id> option; anonymous/root-only execution is not authorized.' );
		}
		if ( ! current_user_can( Capabilities::MANAGE_SECURITY ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal capability constant for CLI diagnostics, not HTML output.
			throw new \RuntimeException( sprintf( 'The selected WordPress user lacks %s.', Capabilities::MANAGE_SECURITY ) );
		}
	}

	/**
	 * Validate an input file path: absolute, non-symlink, regular readable file,
	 * outside known web roots, and optionally enforcing owner-only POSIX mode.
	 *
	 * @param string $input             Candidate file path.
	 * @param string $label             Human-readable label for errors.
	 * @param bool   $require_owner_only When true, reject group/world accessible POSIX modes.
	 * @return string Canonical validated file path.
	 * @throws \RuntimeException When any safeguard fails.
	 */
	public static function validate_input_path( string $input, string $label = 'Input path', bool $require_owner_only = false ): string {
		$raw = trim( $input );
		if ( '' === $raw || 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' is required and must not contain control characters.' );
		}
		$normalized = self::normalize_path( $raw );
		if ( ! str_starts_with( $normalized, '/' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' must be an absolute path outside web roots.' );
		}
		if ( str_contains( $raw, '\\' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' must not contain backslashes.' );
		}
		foreach ( explode( '/', $normalized ) as $segment ) {
			if ( '..' === $segment ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
				throw new \RuntimeException( $label . ' must not contain parent-directory traversal segments.' );
			}
		}
		if ( is_link( $raw ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' must not be a symlink.' );
		}

		$parent_dir = dirname( $normalized );
		if ( is_link( $parent_dir ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' directory must not be a symlink.' );
		}
		$real_parent = realpath( $parent_dir );
		if ( ! is_string( $real_parent ) || ! is_dir( $real_parent ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' directory does not exist.' );
		}
		$filename = basename( $normalized );
		if ( '' === $filename || '.' === $filename || '..' === $filename ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' must specify a regular filename.' );
		}

		$path = rtrim( self::normalize_path( $real_parent ), '/' ) . DIRECTORY_SEPARATOR . $filename;
		clearstatcache( true, $path );
		$stat = lstat( $path );
		if ( ! is_array( $stat ) || is_link( $path ) || 0100000 !== ( (int) $stat['mode'] & 0170000 ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' must be an existing regular non-symlink file.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable -- Local CLI file check outside web roots.
		if ( ! is_readable( $path ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' is not readable.' );
		}
		if ( $require_owner_only && 0 !== ( (int) $stat['mode'] & 0077 ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( $label . ' must not be readable or writable by group or others (use chmod 0600).' );
		}

		self::assert_outside_known_web_roots( $path );

		return $path;
	}

	/**
	 * Read a validated regular file up to `$max_bytes`.
	 *
	 * @param string $path      Validated canonical file path.
	 * @param int    $max_bytes Maximum allowed byte length.
	 * @param string $label     Human-readable label for errors.
	 * @throws \RuntimeException When the file exceeds bounds or cannot be read safely.
	 */
	private static function read_bounded_regular_file( string $path, int $max_bytes, string $label ): string {
		$size = filesize( $path );
		if ( false === $size || $size > $max_bytes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( sprintf( '%s exceeds maximum allowed size of %d bytes.', $label, $max_bytes ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading bounded validated CLI file outside web roots.
		$contents = file_get_contents( $path, false, null, 0, $max_bytes + 1 );
		if ( false === $contents || strlen( $contents ) > $max_bytes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text.
			throw new \RuntimeException( sprintf( '%s could not be read or exceeds %d bytes.', $label, $max_bytes ) );
		}
		return $contents;
	}

	/**
	 * Reject paths located inside known served web roots.
	 *
	 * @param string $path Canonical candidate path.
	 * @throws \RuntimeException When the path falls within a web root.
	 */
	private static function assert_outside_known_web_roots( string $path ): void {
		$path  = rtrim( self::normalize_path( $path ), '/' );
		$roots = array( ABSPATH );
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$roots[] = WP_PLUGIN_DIR;
		}
		if ( isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) && '' !== trim( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = wp_unslash( $_SERVER['DOCUMENT_ROOT'] );
		}
		foreach ( $roots as $root ) {
			$root_str = trim( (string) $root );
			if ( '' === $root_str ) {
				continue;
			}
			$candidates = array( rtrim( self::normalize_path( $root_str ), '/' ) );
			$real       = realpath( $root_str );
			if ( is_string( $real ) ) {
				$candidates[] = rtrim( self::normalize_path( $real ), '/' );
			}
			foreach ( array_unique( $candidates ) as $candidate ) {
				if ( '' !== $candidate && ( $path === $candidate || str_starts_with( $path . '/', $candidate . '/' ) ) ) {
					throw new \RuntimeException( 'Path must be outside ABSPATH, WP_CONTENT_DIR, WP_PLUGIN_DIR, and any detected DOCUMENT_ROOT.' );
				}
			}
		}
	}

	/**
	 * Normalize path separators using WordPress when loaded.
	 *
	 * @param string $path Filesystem path to normalize.
	 */
	private static function normalize_path( string $path ): string {
		if ( function_exists( 'wp_normalize_path' ) ) {
			return wp_normalize_path( $path );
		}
		return (string) preg_replace( '#/{2,}#', '/', str_replace( '\\', '/', $path ) );
	}

	/**
	 * Validate the `sourceSite` object from MigrationBundleV1.
	 *
	 * @param mixed $raw Raw sourceSite value.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When any sourceSite field is invalid.
	 */
	private static function validate_source_site( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			throw new \RuntimeException( 'sourceSite must be an object.' );
		}

		$congregation_name = self::require_string_length( $raw['congregationName'] ?? null, 2, 120, 'sourceSite.congregationName' );
		$timezone          = $raw['timezone'] ?? null;
		if ( ! is_string( $timezone ) || 1 !== preg_match( self::TIMEZONE_PATTERN, $timezone ) ) {
			throw new \RuntimeException( 'sourceSite.timezone is invalid.' );
		}
		$midweek_day = $raw['midweekMeetingDay'] ?? null;
		if ( ! is_string( $midweek_day ) || ! in_array( $midweek_day, self::MIDWEEK_DAYS, true ) ) {
			throw new \RuntimeException( 'sourceSite.midweekMeetingDay is invalid.' );
		}
		$weekend_day = $raw['weekendMeetingDay'] ?? null;
		if ( ! is_string( $weekend_day ) || ! in_array( $weekend_day, self::WEEKEND_DAYS, true ) ) {
			throw new \RuntimeException( 'sourceSite.weekendMeetingDay is invalid.' );
		}
		$talk_label = self::require_string_length( $raw['publicTalkLabel'] ?? null, 1, 60, 'sourceSite.publicTalkLabel' );
		if ( ! is_bool( $raw['privacyNoticeEnabled'] ?? null ) ) {
			throw new \RuntimeException( 'sourceSite.privacyNoticeEnabled must be a boolean.' );
		}
		$revision = $raw['privacyNoticeRevision'] ?? null;
		if ( ! is_int( $revision ) || $revision < 1 || $revision > Privacy_Notice::REVISION_MAX ) {
			throw new \RuntimeException( sprintf( 'sourceSite.privacyNoticeRevision must be an integer between 1 and %d.', Privacy_Notice::REVISION_MAX ) );
		}
		$text   = self::optional_string_max( $raw['privacyNoticeText'] ?? null, Privacy_Notice::TEXT_MAX_LENGTH, 'sourceSite.privacyNoticeText' );
		$button = self::optional_string_max( $raw['privacyNoticeButtonLabel'] ?? null, Privacy_Notice::BUTTON_LABEL_MAX_LENGTH, 'sourceSite.privacyNoticeButtonLabel' );

		return array(
			'congregationName'         => $congregation_name,
			'timezone'                 => $timezone,
			'midweekMeetingDay'        => $midweek_day,
			'weekendMeetingDay'        => $weekend_day,
			'publicTalkLabel'          => $talk_label,
			'privacyNoticeEnabled'     => $raw['privacyNoticeEnabled'],
			'privacyNoticeRevision'    => $revision,
			'privacyNoticeText'        => $text,
			'privacyNoticeButtonLabel' => null !== $button ? $button : Privacy_Notice::DEFAULT_BUTTON_LABEL,
		);
	}

	/**
	 * Normalize `deferredModules` from either a list of `{module,count}` objects or a map.
	 *
	 * @param mixed $raw Raw deferredModules field.
	 * @return list<array{module:string,count:int}>
	 * @throws \RuntimeException When bounds or types are invalid.
	 */
	private static function normalize_deferred_modules( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			throw new \RuntimeException( 'deferredModules must be an array or object.' );
		}
		if ( count( $raw ) > self::MAX_DEFERRED_MODULES ) {
			throw new \RuntimeException( sprintf( 'deferredModules exceeds maximum of %d entries.', self::MAX_DEFERRED_MODULES ) );
		}
		$normalized = array();
		if ( array_is_list( $raw ) ) {
			foreach ( $raw as $idx => $entry ) {
				if ( ! is_array( $entry ) ) {
					throw new \RuntimeException( sprintf( 'deferredModules[%d] must be an object.', $idx ) );
				}
				$module = self::require_string_length( $entry['module'] ?? null, 1, 80, sprintf( 'deferredModules[%d].module', $idx ) );
				$count  = $entry['count'] ?? null;
				if ( ! is_int( $count ) || $count < 0 ) {
					throw new \RuntimeException( sprintf( 'deferredModules[%d].count must be a non-negative integer.', $idx ) );
				}
				$normalized[] = array(
					'module' => $module,
					'count'  => $count,
				);
			}
			return $normalized;
		}
		foreach ( $raw as $module => $count ) {
			if ( ! is_string( $module ) || '' === trim( $module ) || ! is_int( $count ) || $count < 0 ) {
				throw new \RuntimeException( 'deferredModules map entries must have string keys and non-negative integer counts.' );
			}
			$normalized[] = array(
				'module' => trim( $module ),
				'count'  => $count,
			);
		}
		return $normalized;
	}

	/**
	 * Strictly decode canonical unpadded base64url.
	 *
	 * @param mixed  $value Candidate encoded string.
	 * @param string $field Field name for errors.
	 * @return string Raw decoded bytes.
	 * @throws \RuntimeException When the string is missing or non-canonical.
	 */
	private static function strict_base64url_decode( mixed $value, string $field ): string {
		if ( ! is_string( $value ) || '' === $value || 1 === preg_match( '/[=+\/]/', $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( 'Migration envelope %s must be canonical unpadded base64url.', $field ) );
		}
		$padded = $value . str_repeat( '=', ( 4 - ( strlen( $value ) % 4 ) ) % 4 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary envelope decoding.
		$raw = base64_decode( strtr( $padded, '-_', '+/' ), true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical round-trip check.
		if ( false === $raw || rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ) !== $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( 'Migration envelope %s is not canonical unpadded base64url.', $field ) );
		}
		return $raw;
	}

	/**
	 * Validate a UID matching `/^[A-Za-z0-9_-]{8,64}$/`.
	 *
	 * @param mixed  $value Candidate UID.
	 * @param string $field Field name for errors.
	 * @throws \RuntimeException When invalid.
	 */
	private static function require_uid( mixed $value, string $field ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( self::UID_PATTERN, $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must match /^[A-Za-z0-9_-]{8,64}$/.', $field ) );
		}
		return $value;
	}

	/**
	 * Validate a 64-character lowercase hex string.
	 *
	 * @param mixed  $value Candidate hex hash.
	 * @param string $field Field name for errors.
	 * @throws \RuntimeException When invalid.
	 */
	private static function require_hex64( mixed $value, string $field ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( self::HEX64_PATTERN, $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be a 64-character lowercase hex string.', $field ) );
		}
		return $value;
	}

	/**
	 * Validate a trimmed string within `[min, max]` characters.
	 *
	 * @param mixed  $value Candidate string.
	 * @param int    $min   Minimum length in characters.
	 * @param int    $max   Maximum length in characters.
	 * @param string $field Field name for errors.
	 * @throws \RuntimeException When invalid.
	 */
	private static function require_string_length( mixed $value, int $min, int $max, string $field ): string {
		if ( ! is_string( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be a string.', $field ) );
		}
		$trimmed = trim( $value );
		$len     = mb_strlen( $trimmed );
		if ( $len < $min || $len > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be between %d and %d characters.', $field, $min, $max ) );
		}
		return $trimmed;
	}

	/**
	 * Validate an optional nullable string up to `$max` characters.
	 *
	 * @param mixed  $value Candidate value.
	 * @param int    $max   Maximum length in characters.
	 * @param string $field Field name for errors.
	 * @throws \RuntimeException When invalid.
	 */
	private static function optional_string_max( mixed $value, int $max, string $field ): ?string {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be a string or null.', $field ) );
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			return null;
		}
		if ( mb_strlen( $trimmed ) > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s exceeds maximum of %d characters.', $field, $max ) );
		}
		return $trimmed;
	}

	/**
	 * Validate a `YYYY-MM-DD` calendar date.
	 *
	 * @param mixed  $value Candidate date string.
	 * @param string $field Field name for errors.
	 * @throws \RuntimeException When invalid.
	 */
	private static function require_date( mixed $value, string $field ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( self::DATE_PATTERN, $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be a valid YYYY-MM-DD date.', $field ) );
		}
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $dt instanceof \DateTimeImmutable || $dt->format( 'Y-m-d' ) !== $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s is not a real calendar date.', $field ) );
		}
		return $value;
	}

	/**
	 * Validate a `YYYY-MM` schedule month.
	 *
	 * @param mixed  $value Candidate month string.
	 * @param string $field Field name for errors.
	 * @throws \RuntimeException When invalid.
	 */
	private static function require_month( mixed $value, string $field ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( self::MONTH_PATTERN, $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be a valid YYYY-MM month.', $field ) );
		}
		$month = (int) substr( $value, 5, 2 );
		if ( $month < 1 || $month > 12 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must have a month between 01 and 12.', $field ) );
		}
		return $value;
	}

	/**
	 * Validate a timestamp string and normalize to MySQL UTC datetime.
	 *
	 * @param mixed  $value               Candidate timestamp string.
	 * @param string $field               Field name for errors.
	 * @param bool   $allow_never_expires Preserve `9999-12-31 23:59:59` sentinel.
	 * @throws \RuntimeException When invalid.
	 */
	private static function require_timestamp_mysql( mixed $value, string $field, bool $allow_never_expires = false ): string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be a valid ISO-8601 or MySQL timestamp string.', $field ) );
		}
		$trimmed = trim( $value );
		if ( $allow_never_expires && str_starts_with( $trimmed, '9999-12-31' ) ) {
			return self::NEVER_EXPIRES_DATETIME;
		}
		try {
			$dt = new \DateTimeImmutable( $trimmed, new \DateTimeZone( 'UTC' ) );
			return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s is not a valid timestamp.', $field ) );
		}
	}

	/**
	 * Validate a canonical base64-encoded 91-byte uncompressed P-256 SPKI DER public key.
	 *
	 * @param mixed  $value Candidate base64 SPKI string.
	 * @param string $field Field name for errors.
	 * @return array{b64:string,der:string}
	 * @throws \RuntimeException When invalid.
	 */
	private static function require_p256_spki_b64( mixed $value, string $field ): array {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be a canonical base64 P-256 SPKI DER key.', $field ) );
		}
		$trimmed = trim( $value );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Public-key DER transport decoding.
		$der = base64_decode( $trimmed, true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical round-trip check.
		if ( false === $der || base64_encode( $der ) !== $trimmed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be canonical base64.', $field ) );
		}
		$prefix = (string) hex2bin( self::P256_SPKI_DER_PREFIX_HEX );
		if ( 91 !== strlen( $der ) || ! str_starts_with( $der, $prefix ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field label.
			throw new \RuntimeException( sprintf( '%s must be a valid 91-byte P-256 SubjectPublicKeyInfo DER key.', $field ) );
		}
		return array(
			'b64' => $trimmed,
			'der' => $der,
		);
	}

	/**
	 * Split a display name on the last whitespace into `(first_name, last_name)`.
	 *
	 * @param string $display_name Validated display name.
	 * @return array{0:string,1:string}
	 */
	private static function split_display_name( string $display_name ): array {
		$trimmed = trim( $display_name );
		$pos     = strrpos( $trimmed, ' ' );
		if ( false === $pos ) {
			return array( mb_substr( $trimmed, 0, 100 ), '' );
		}
		$first = mb_substr( trim( substr( $trimmed, 0, $pos ) ), 0, 100 );
		$last  = mb_substr( trim( substr( $trimmed, $pos + 1 ) ), 0, 100 );
		return array( $first, $last );
	}

	/**
	 * Upsert a main-hall assignment row using `UNIQUE(meeting_part_id, classroom, role)`.
	 *
	 * @param string   $table          Full prefixed assignments table name.
	 * @param string   $part_id        Meeting part ID.
	 * @param string   $role           Assignment role (`student` or `assistant`).
	 * @param string   $participant_id Participant ID.
	 * @param int|null $group_id       Optional group ID.
	 * @param int      $actor_user_id  WordPress actor user ID.
	 * @param string   $now            UTC MySQL timestamp.
	 * @throws \RuntimeException When the write fails.
	 */
	private static function upsert_assignment(
		string $table,
		string $part_id,
		string $role,
		string $participant_id,
		?int $group_id,
		int $actor_user_id,
		string $now
	): void {
		global $wpdb;
		Db::clear_error();
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE meeting_part_id = %s AND classroom = 'main' AND role = %s LIMIT 1",
				$table,
				$part_id,
				$role
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Could not read existing assignment during migration import.' );
		}

		if ( is_array( $existing ) ) {
			Db::clear_error();
			$res = $wpdb->update(
				$table,
				array(
					'participant_id' => $participant_id,
					'group_id'       => $group_id,
					'is_draft'       => 0,
					'updated_at'     => $now,
				),
				array( 'id' => (string) $existing['id'] )
			);
			Db::assert_write( $res, 'Could not update assignment during migration import.' );
			return;
		}

		$assignment_id = 'asg_' . substr( hash( 'sha256', $part_id . '|main|' . $role ), 0, 24 );
		Db::clear_error();
		$res = $wpdb->insert(
			$table,
			array(
				'id'              => $assignment_id,
				'meeting_part_id' => $part_id,
				'participant_id'  => $participant_id,
				'group_id'        => $group_id,
				'classroom'       => 'main',
				'role'            => $role,
				'is_draft'        => 0,
				'created_by'      => $actor_user_id,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
		Db::assert_write( $res, 'Could not insert assignment during migration import.' );
	}

	/**
	 * Upsert a non-encrypted key/value row in the plugin settings table.
	 *
	 * @param string $table         Full prefixed settings table name.
	 * @param string $key           Setting key.
	 * @param string $value         Plaintext value (never secret).
	 * @param int    $actor_user_id WordPress actor user ID.
	 * @param string $now           UTC MySQL timestamp.
	 * @throws \RuntimeException When the write fails.
	 */
	private static function upsert_plain_setting( string $table, string $key, string $value, int $actor_user_id, string $now ): void {
		global $wpdb;
		Db::clear_error();
		$existing = $wpdb->get_row(
			$wpdb->prepare( 'SELECT setting_key FROM %i WHERE setting_key = %s LIMIT 1', $table, $key ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Could not read setting during migration import.' );
		}

		if ( is_array( $existing ) ) {
			Db::clear_error();
			$res = $wpdb->update(
				$table,
				array(
					'setting_value' => $value,
					'is_encrypted'  => 0,
					'updated_by'    => $actor_user_id,
					'updated_at'    => $now,
				),
				array( 'setting_key' => $key )
			);
			Db::assert_write( $res, 'Could not update setting during migration import.' );
			return;
		}

		Db::clear_error();
		$res = $wpdb->insert(
			$table,
			array(
				'setting_key'   => $key,
				'setting_value' => $value,
				'is_encrypted'  => 0,
				'updated_by'    => $actor_user_id,
				'updated_at'    => $now,
			)
		);
		Db::assert_write( $res, 'Could not insert setting during migration import.' );
	}

	/**
	 * Load existing string primary keys from a plugin table.
	 *
	 * @param string $table Full prefixed table name.
	 * @return array<string,bool>
	 * @throws \RuntimeException When the query fails.
	 */
	private static function load_existing_ids( string $table ): array {
		global $wpdb;
		Db::clear_error();
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i', $table ) );
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new \RuntimeException( 'Could not inspect existing table identifiers.' );
		}
		$map = array();
		foreach ( $ids as $id ) {
			$str = (string) $id;
			if ( '' !== $str ) {
				$map[ $str ] = true;
			}
		}
		return $map;
	}

	/**
	 * Check whether a plugin table exists in the current database.
	 *
	 * @param string $table Full prefixed table name.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		Db::clear_error();
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( Db::has_error() ) {
			return false;
		}
		return is_string( $found ) && $found === $table;
	}

	/**
	 * Return the platform-allowed device mode and scopes for a participant role and client type.
	 *
	 * Mirrors `Migration_Export::default_plan_for_participant()`.
	 *
	 * @param string $role_kind Exported participant roleKind.
	 * @param string $platform  Client platform (`android` or `web`).
	 * @return array{mode:string,scopes:list<string>}
	 */
	private static function default_plan_for_participant( string $role_kind, string $platform ): array {
		if ( 'coordinator' === $role_kind || 'secretary' === $role_kind ) {
			$admin_scopes = array(
				'schedule:read',
				'assignments:self',
				'schedule:candidates',
				'schedule:swap',
				'service-schedule:candidates',
				'service-schedule:swap',
				'field-service:read',
				'field-service:write',
				'attendance:read',
				'attendance:write',
				'participants:read',
				'participants:write',
			);
			if ( 'coordinator' === $role_kind ) {
				$admin_scopes[] = 'public-talks:candidates';
				$admin_scopes[] = 'public-talks:swap';
				$admin_scopes[] = 'support-roster:candidates';
				$admin_scopes[] = 'support-roster:swap';
			}
			if ( 'web' === $platform ) {
				array_unshift( $admin_scopes, 'session:self' );
			}
			return array(
				'mode'   => 'admin',
				'scopes' => $admin_scopes,
			);
		}

		if ( 'web' === $platform ) {
			return array(
				'mode'   => 'participant',
				'scopes' => array( 'session:self', 'assignments:self' ),
			);
		}

		return array(
			'mode'   => 'participant',
			'scopes' => array( 'schedule:read', 'assignments:self' ),
		);
	}
}
