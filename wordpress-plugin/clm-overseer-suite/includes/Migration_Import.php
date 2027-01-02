<?php
/**
 * Encrypted migration bundle importer (clm-migration-v1).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Csv_Import;
use CLM\OverseerSuite\Domain\Database_Write_Failed;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Privacy_Notice;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Tables;
use CLM\OverseerSuite\Domain\Transaction_State_Uncertain;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic messages, never rendered as HTML.
/**
 * Imports an authenticated encrypted `clm-migration-v1` envelope
 * (`HKDF-SHA256` + `AES-256-GCM`) exported from Congregation Assistant Platform
 * (`/workspace/export`) or `Migration_Export`.
 *
 * It only adds. What WordPress already has is never changed: the dry run says
 * where it differs from the bundle. A dry run and a real run make the same plan
 * (plan()); the real run makes it again under the plugin's locks and then
 * stores it in one transaction. Nothing of the bundle is left out silently.
 *
 * Contract: congregation-assistant-platform/docs/MIGRATION-BUNDLE-V1.md, with
 * one optional field of our own, `participants[].gender` ('M' or 'F').
 *
 * @phpstan-type Options array{default_group?:string,people_file?:string,write_people_file?:string,allow_same_names?:bool,skip_unknown?:bool}
 * @phpstan-type Person array{id:string,groupId:int|null,groupKey:string|null}
 * @phpstan-type Plan array{problems:list<string>,differences:list<string>,notes:list<string>,existing:array<string,int>,settings:array<string,mixed>,groupIds:array<string,int>,groups:array<string,string>,people:list<array<string,mixed>>,peopleRows:list<array{string,string,string}>,weeks:array<string,array<string,mixed>>,parts:list<array<string,mixed>>,names:list<array{partId:string,person:Person,role:string,createdAt:string}>}
 */
final class Migration_Import {
	public const FORMAT = 'clm-migration-v1';
	public const ALG    = 'A256GCM';
	public const KDF    = 'hkdf-sha256';
	public const INFO   = 'clm-migration-v1:bundle';
	public const AAD    = 'clm-migration-v1|A256GCM';

	public const MAX_BUNDLE_BYTES     = 5242880; // 5 MiB.
	public const MAX_PARTICIPANTS     = 2000;
	public const MAX_WEEKS            = 500;
	public const MAX_PARTS            = 5000;
	public const MAX_DEVICES          = 500;
	public const MAX_DEFERRED_MODULES = 50;

	/** Settings row that remembers the last import, in the manner of Migration_State. */
	private const RECORD_KEY = 'migration.bundle_import.v1';

	private const DATABASE_GONE = 'The database stopped answering. Nothing was imported.';

	private const UID_PATTERN      = '/\A[A-Za-z0-9_-]{8,64}\z/';
	private const DATE_PATTERN     = '/\A\d{4}-\d{2}-\d{2}\z/';
	private const TIMEZONE_PATTERN = '/\A(UTC|[A-Za-z_]+\/[A-Za-z0-9_+-]+(\/[A-Za-z0-9_+-]+)?)\z/';

	/** The roleKind values that say what a login may do, not whether somebody is appointed. */
	private const ACCESS_ROLES = array( 'group_overseer', 'secretary', 'coordinator' );

	private const ALLOWED_ROLES = array( 'publisher', 'ministerial_servant', 'elder', ...self::ACCESS_ROLES );
	private const MIDWEEK_DAYS  = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday' );
	private const WEEKEND_DAYS  = array( 'saturday', 'sunday' );

	/** The platform's other name for the same part. */
	private const PART_TYPE_NAMES = array( 'bibleStudy' => 'cbs' );

	private const GENDER_WORDS = array(
		'M' => 'brother',
		'F' => 'sister',
	);

	/** What the importer reads. Anything else in a bundle is named in the summary. */
	private const KNOWN_KEYS = array(
		'bundle'       => array( 'schemaVersion', 'exportedAt', 'sourceSite', 'participants', 'meetingWeeks', 'meetingParts', 'mobileDevices', 'deferredModules', 'extended' ),
		'sourceSite'   => array( 'congregationName', 'timezone', 'midweekMeetingDay', 'weekendMeetingDay', 'publicTalkLabel', 'privacyNoticeEnabled', 'privacyNoticeRevision', 'privacyNoticeText', 'privacyNoticeButtonLabel' ),
		'participants' => array( 'participantUid', 'displayName', 'groupLabel', 'roleKind', 'active', 'privacyNoticeRevisionAck', 'gender' ),
		'meetingWeeks' => array( 'weekUid', 'weekDate', 'bibleReading', 'meetingDate', 'weekendDate', 'scheduleMonth', 'cancelled', 'circuitVisit', 'rescheduled', 'archived', 'rowVersion' ),
		'meetingParts' => array( 'partUid', 'weekUid', 'section', 'partNumber', 'title', 'duration', 'partType', 'requiresAssistant', 'assignedParticipantUid', 'assistantParticipantUid' ),
	);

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
	 * Enforces bounds, UID patterns, uniqueness, references within the bundle
	 * and date syntax before any database operation occurs. Phones and web apps
	 * are only counted: they are never taken over.
	 *
	 * @param array<string,mixed> $payload Raw decoded inner JSON object.
	 * @return array<string,mixed> Validated normalized bundle.
	 * @throws \RuntimeException When any field violates the clm-migration-v1 contract.
	 */
	public static function validate_bundle( array $payload ): array {
		if ( 1 !== ( $payload['schemaVersion'] ?? null ) ) {
			throw new \RuntimeException( 'Unsupported migration bundle schemaVersion; expected integer 1.' );
		}
		$unknown = self::unknown_keys( 'bundle', array( $payload ) );

		$participants = array();
		$people       = array();
		foreach ( self::entries( $payload, 'participants', self::MAX_PARTICIPANTS ) as $idx => $entry ) {
			$at  = sprintf( 'participants[%d]', $idx );
			$uid = self::unique_uid( $entry, 'participantUid', $at, $people );
			if ( ! in_array( $entry['roleKind'] ?? null, self::ALLOWED_ROLES, true ) ) {
				throw new \RuntimeException( sprintf( 'Invalid roleKind at %s.', $at ) );
			}
			if ( ! is_bool( $entry['active'] ?? null ) ) {
				throw new \RuntimeException( $at . '.active must be a boolean.' );
			}
			$ack = $entry['privacyNoticeRevisionAck'] ?? 0;
			if ( ! is_int( $ack ) || $ack < 0 || $ack > Privacy_Notice::REVISION_MAX ) {
				throw new \RuntimeException( sprintf( '%s.privacyNoticeRevisionAck must be an integer between 0 and %d.', $at, Privacy_Notice::REVISION_MAX ) );
			}
			if ( ! in_array( $entry['gender'] ?? null, array( null, 'M', 'F' ), true ) ) {
				throw new \RuntimeException( $at . '.gender must be M or F.' );
			}
			$participants[] = array(
				'participantUid'           => $uid,
				'displayName'              => self::require_string_length( $entry['displayName'] ?? null, 2, 120, $at . '.displayName' ),
				'groupLabel'               => self::optional_string_max( $entry['groupLabel'] ?? null, 60, $at . '.groupLabel' ),
				'roleKind'                 => $entry['roleKind'],
				'active'                   => $entry['active'],
				'privacyNoticeRevisionAck' => $ack,
				'gender'                   => $entry['gender'] ?? null,
			);
		}

		$weeks      = array();
		$seen_weeks = array();
		foreach ( self::entries( $payload, 'meetingWeeks', self::MAX_WEEKS ) as $idx => $entry ) {
			$at   = sprintf( 'meetingWeeks[%d]', $idx );
			$week = array(
				'weekUid'      => self::unique_uid( $entry, 'weekUid', $at, $seen_weeks ),
				'weekDate'     => self::require_string_length( $entry['weekDate'] ?? null, 2, 60, $at . '.weekDate' ),
				'bibleReading' => self::optional_string_max( $entry['bibleReading'] ?? null, 120, $at . '.bibleReading' ),
				'meetingDate'  => self::require_date( $entry['meetingDate'] ?? null, $at . '.meetingDate' ),
			);
			self::require_date( $entry['weekendDate'] ?? null, $at . '.weekendDate' );
			self::require_date( self::require_string_length( $entry['scheduleMonth'] ?? null, 7, 7, $at . '.scheduleMonth' ) . '-01', $at . '.scheduleMonth' );
			self::require_string_length( $entry['rowVersion'] ?? null, 8, 64, $at . '.rowVersion' );
			foreach ( array( 'cancelled', 'circuitVisit', 'rescheduled', 'archived' ) as $flag ) {
				if ( ! is_bool( $entry[ $flag ] ?? null ) ) {
					throw new \RuntimeException( sprintf( '%s.%s must be a boolean.', $at, $flag ) );
				}
				$week[ $flag ] = $entry[ $flag ];
			}
			$weeks[] = $week;
		}

		$parts      = array();
		$seen_parts = array();
		foreach ( self::entries( $payload, 'meetingParts', self::MAX_PARTS ) as $idx => $entry ) {
			$at       = sprintf( 'meetingParts[%d]', $idx );
			$part_uid = self::unique_uid( $entry, 'partUid', $at, $seen_parts );
			$number   = $entry['partNumber'] ?? null;
			if ( ! is_int( $number ) || $number < 0 || $number > 500 ) {
				throw new \RuntimeException( $at . '.partNumber must be an integer between 0 and 500.' );
			}
			$duration = $entry['duration'] ?? null;
			if ( null !== $duration && ( ! is_int( $duration ) || $duration < 0 || $duration > 300 ) ) {
				throw new \RuntimeException( $at . '.duration must be null or an integer between 0 and 300.' );
			}
			if ( ! is_bool( $entry['requiresAssistant'] ?? null ) ) {
				throw new \RuntimeException( $at . '.requiresAssistant must be a boolean.' );
			}
			$parts[] = array(
				'partUid'                 => $part_uid,
				'weekUid'                 => self::reference( $entry, 'weekUid', $at, $seen_weeks ),
				'section'                 => self::require_string_length( $entry['section'] ?? null, 1, 32, $at . '.section' ),
				'partNumber'              => $number,
				'title'                   => self::require_string_length( $entry['title'] ?? null, 1, 160, $at . '.title' ),
				'duration'                => $duration,
				'partType'                => self::require_string_length( $entry['partType'] ?? 'standard', 1, 60, $at . '.partType' ),
				'requiresAssistant'       => $entry['requiresAssistant'],
				'assignedParticipantUid'  => isset( $entry['assignedParticipantUid'] ) ? self::reference( $entry, 'assignedParticipantUid', $at, $people ) : null,
				'assistantParticipantUid' => isset( $entry['assistantParticipantUid'] ) ? self::reference( $entry, 'assistantParticipantUid', $at, $people ) : null,
			);
		}

		$extended = array();
		foreach ( is_array( $payload['extended'] ?? null ) ? $payload['extended'] : array() as $module => $rows ) {
			if ( array() !== $rows ) {
				$extended[] = self::printable_key( $module ) . ' ' . ( is_array( $rows ) ? count( $rows ) : 1 );
			}
		}

		return array(
			'schemaVersion'   => 1,
			'exportedAt'      => self::require_timestamp_mysql( $payload['exportedAt'] ?? null, 'exportedAt' ),
			'sourceSite'      => self::validate_source_site( $payload['sourceSite'] ?? null ),
			'participants'    => $participants,
			'meetingWeeks'    => $weeks,
			'meetingParts'    => $parts,
			'mobileDevices'   => count( self::entries( $payload, 'mobileDevices', self::MAX_DEVICES ) ),
			'deferredModules' => self::normalize_deferred_modules( $payload['deferredModules'] ?? null ),
			'extended'        => $extended,
			'unknownKeys'     => array_merge(
				$unknown,
				self::unknown_keys( 'sourceSite', array( (array) $payload['sourceSite'] ) ),
				self::unknown_keys( 'participants', $payload['participants'] ),
				self::unknown_keys( 'meetingWeeks', $payload['meetingWeeks'] ),
				self::unknown_keys( 'meetingParts', $payload['meetingParts'] )
			),
		);
	}

	/**
	 * Work out what an import would add, without writing anything.
	 *
	 * A dry run reports this plan and a real run stores it, so a dry run finds
	 * everything that would stop the real one: each of `problems`.
	 *
	 * @param array<string,mixed> $bundle  Validated bundle from validate_bundle().
	 * @param array<string,mixed> $options Operator's choices.
	 * @return array<string,mixed> Plan.
	 * @phpstan-param Options $options
	 * @phpstan-return Plan
	 */
	private static function plan( array $bundle, array $options ): array {
		$plan   = array(
			'problems'    => array(),
			'differences' => array(),
			'notes'       => array(),
			'existing'    => array(
				'participants' => 0,
				'meetingWeeks' => 0,
				'meetingParts' => 0,
			),
			'settings'    => array(),
			'groupIds'    => array(),
			'groups'      => array(),
			'people'      => array(),
			'peopleRows'  => array(),
			'weeks'       => array(),
			'parts'       => array(),
			'names'       => array(),
		);
		$record = self::import_record();
		if ( null !== $record && $bundle['exportedAt'] <= $record['exportedAt'] ) {
			$plan['problems'][] = sprintf(
				'A bundle exported on %s (UTC) was already imported on %s (UTC), and this one is not newer. Importing it could bring back what was deleted since. Make a new export first.',
				$record['exportedAt'],
				$record['importedAt']
			);
		}
		if ( $bundle['exportedAt'] > gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) {
			$plan['problems'][] = 'The bundle says that it was exported in the future. Check the clock of the site that made it.';
		}

		$profile = self::plan_settings( $bundle['sourceSite'], $plan );
		$people  = self::plan_people( $bundle['participants'], $options, $plan );
		self::plan_schedule( $bundle, $profile, $people, $options, $plan );
		foreach ( array(
			array( $plan['people'], Capabilities::MANAGE_GROUP_MEMBERS, 'add people' ),
			array( $plan['groups'], Capabilities::MANAGE_ACCESS, 'create groups' ),
			array( $plan['weeks'], Capabilities::MANAGE_MEETING_PROGRAM, 'add meeting weeks' ),
		) as [ $rows, $capability, $what ] ) {
			// Without any group nobody has a scope yet: the first group brings it.
			$allowed = array() === $plan['groupIds'] ? true === Access::refresh_current_user_capability( $capability ) : Security::can( $capability );
			if ( array() !== $rows && ! $allowed ) {
				$plan['problems'][] = sprintf( 'The selected WordPress user lacks %s, which is needed to %s.', $capability, $what );
			}
		}
		if ( array() !== $plan['groups'] && ! self::gets_new_groups() ) {
			$plan['problems'][] = 'The selected WordPress user would not get access to the new groups. Run the import as the Congregation Assistant Coordinator, or make the groups in WordPress first.';
		}
		$plan['notes'] = array_merge( $plan['notes'], self::left_out( $bundle ) );
		return $plan;
	}

	/**
	 * Plan the congregation's name and meeting days, where WordPress has none stored.
	 *
	 * @param array<string,mixed> $site Validated sourceSite.
	 * @param array<string,mixed> $plan Plan to add to.
	 * @phpstan-param Plan $plan
	 * @return array<string,mixed> The congregation profile as it will be.
	 */
	private static function plan_settings( array $site, array &$plan ): array {
		$keys    = array( 'congregationName', 'midweekMeetingDay', 'weekendMeetingDay' );
		$stored  = array_column( self::rows( 'SELECT setting_key FROM %i WHERE setting_key IN (%s,%s,%s)', Tables::name( 'settings' ), $keys ), 'setting_key' );
		$profile = Congregation_Profile::values();
		$new     = array();
		foreach ( $keys as $key ) {
			$value = Congregation_Profile::validate( $key, $site[ $key ] );
			if ( ! in_array( $key, $stored, true ) ) {
				$new[ $key ] = $value;
			} elseif ( $value !== $profile[ $key ] ) {
				$plan['differences'][] = 'setting ' . $key;
			}
		}
		$days = array_diff_key( $new, array( 'congregationName' => true ) );
		try {
			Settings::assert_calendar_day_change_allowed( $days, Tables::name( 'settings' ) );
		} catch ( Domain_Error ) {
			// The weeks WordPress has were planned on its usual days.
			$new             = array_diff_key( $new, $days );
			$plan['notes'][] = 'The meeting days were not taken over, because WordPress already has schedules.';
		}
		$profile = array_replace( $profile, $new );
		try {
			Congregation_Profile::assert_invariants( $profile );
		} catch ( Domain_Error $error ) {
			$plan['problems'][] = 'The meeting days of the bundle do not fit the ones in WordPress. ' . $error->getMessage();
		}
		$plan['settings'] = $new;
		return $profile;
	}

	/**
	 * Plan the people WordPress does not have yet, and the groups they need.
	 *
	 * @param array<int,array<string,mixed>> $participants Validated people.
	 * @param array<string,mixed>            $options      Operator's choices.
	 * @param array<string,mixed>            $plan         Plan to add to.
	 * @phpstan-param Options $options
	 * @phpstan-param Plan $plan
	 * @return array<string,array<string,mixed>> Everybody in the bundle, by lowercase participantUid.
	 * @phpstan-return array<string,Person>
	 */
	private static function plan_people( array $participants, array $options, array &$plan ): array {
		$labels    = array();
		$ambiguous = array();
		foreach ( self::rows( 'SELECT id,label FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id', Tables::name( 'groups' ) ) as $row ) {
			$key = Csv_Import::name_key( (string) $row['label'] );
			if ( isset( $labels[ $key ] ) ) {
				$ambiguous[ $key ] = true;
			}
			$labels[ $key ]           = (string) $row['label'];
			$plan['groupIds'][ $key ] = (int) $row['id'];
		}
		$offered  = $labels;
		$existing = array();
		$names    = array();
		foreach ( self::rows( 'SELECT id,group_id,first_name,last_name,gender,active,is_elder,is_ministerial_servant FROM %i ORDER BY id FOR UPDATE', Tables::name( 'participants' ) ) as $row ) {
			$existing[ strtolower( (string) $row['id'] ) ] = $row;

			$names[ Csv_Import::name_key( $row['first_name'] . ' ' . $row['last_name'] ) ][] = (string) $row['id'];
		}
		foreach ( $participants as $index => $person ) {
			if ( null !== $person['groupLabel'] ) {
				$label = self::group_label( $person['groupLabel'] );

				$participants[ $index ]['groupLabel'] = $label;
				if ( '' !== $label ) {
					$offered += array( Csv_Import::name_key( $label ) => $label );
				}
			}
		}
		$default = Csv_Import::name_key( $options['default_group'] ?? '' );
		if ( '' !== $default && ! isset( $offered[ $default ] ) ) {
			$plan['problems'][] = 'The group of --default-group is neither an active group in WordPress nor a group in the bundle.';
		}
		$genders = self::people_file( $options['people_file'] ?? '', $participants );

		$people  = array();
		$stops   = array();
		$access  = 0;
		$guessed = array();
		foreach ( $participants as $person ) {
			$uid = (string) $person['participantUid'];
			$key = strtolower( $uid );
			$row = $existing[ $key ] ?? null;
			if ( null !== $row ) {
				++$plan['existing']['participants'];
				$people[ $key ] = array(
					'id'       => (string) $row['id'],
					'groupId'  => (int) $row['group_id'],
					'groupKey' => null,
				);

				$appointment = in_array( $person['roleKind'], self::ACCESS_ROLES, true ) ? null : $person['roleKind'];
				$group       = null === $person['groupLabel'] ? null : ( $plan['groupIds'][ Csv_Import::name_key( $person['groupLabel'] ) ] ?? 0 );
				self::compare(
					'person ' . $row['id'],
					array(
						'name'               => Csv_Import::name_key( $person['displayName'] ) !== Csv_Import::name_key( $row['first_name'] . ' ' . $row['last_name'] ),
						'group'              => null !== $group && $group !== (int) $row['group_id'],
						'active'             => (int) $person['active'] !== (int) $row['active'],
						'gender'             => null !== $person['gender'] && $person['gender'] !== $row['gender'],
						'elder'              => null !== $appointment && ( 'elder' === $appointment ) !== ( 1 === (int) $row['is_elder'] ),
						'ministerialServant' => null !== $appointment && ( 'ministerial_servant' === $appointment ) !== ( 1 === (int) $row['is_ministerial_servant'] ),
					),
					$plan
				);
				continue;
			}

			$label = null === $person['groupLabel'] ? $default : Csv_Import::name_key( $person['groupLabel'] );
			// The operator may have corrected the bundle in the list.
			$gender    = $genders[ $key ] ?? $person['gender'] ?? '';
			$split     = mb_strrpos( $person['displayName'], ' ' );
			$same      = $names[ Csv_Import::name_key( $person['displayName'] ) ] ?? array();
			$appointed = in_array( $person['roleKind'], array( 'elder', 'ministerial_servant' ), true );
			$access   += (int) in_array( $person['roleKind'], self::ACCESS_ROLES, true );

			$plan['peopleRows'][] = array( $uid, (string) $person['displayName'], self::GENDER_WORDS[ $gender ] ?? '' );
			$people[ $key ]       = array(
				'id'       => $uid,
				'groupId'  => null,
				'groupKey' => $label,
			);
			if ( '' === $label && null !== $person['groupLabel'] ) {
				$stops['belong to a group whose name WordPress would change, because of signs like < in it. Rename the group where the bundle comes from and export again'][] = $uid;
			} elseif ( '' === $label ) {
				$stops['have no group. Name one for them with --default-group=<name>'][] = $uid;
			} elseif ( isset( $ambiguous[ $label ] ) ) {
				$stops['belong to a group whose name two active groups in WordPress have'][] = $uid;
			} elseif ( ! isset( $plan['groupIds'][ $label ] ) && isset( $offered[ $label ] ) ) {
				$plan['groups'][ $label ] = $offered[ $label ];
			}
			if ( '' === $gender ) {
				$stops['are not marked brother or sister. A dry run with --write-people-file=<file> writes a list to fill in; give it back with --people-file=<file>'][] = $uid;
			} elseif ( $appointed && 'M' !== $gender ) {
				$stops['are an elder or ministerial servant in the bundle but marked sister'][] = $uid;
			}
			if ( array() !== $same && true !== ( $options['allow_same_names'] ?? false ) ) {
				$stops['have the name of somebody WordPress has under another id (in brackets). Check whether they are the same person; --allow-same-names adds them all the same'][] = $uid . ' (' . implode( ', ', $same ) . ')';
			}
			if ( false === $split ) {
				$stops['have only one name. WordPress needs a first and a last name: correct it where the bundle comes from and export again'][] = $uid;
				continue;
			}
			if ( substr_count( $person['displayName'], ' ' ) > 1 ) {
				$guessed[] = $uid;
			}
			if ( '' === $gender ) {
				continue;
			}
			try {
				$plan['people'][] = array(
					'id'       => $uid,
					'groupKey' => $label,
				) + Participants::prepare_import_record(
					array(
						'firstName'            => mb_substr( $person['displayName'], 0, $split ),
						'lastName'             => mb_substr( $person['displayName'], $split + 1 ),
						'gender'               => $gender,
						'active'               => $person['active'],
						'isElder'              => 'elder' === $person['roleKind'],
						'isMinisterialServant' => 'ministerial_servant' === $person['roleKind'],
					)
				);
			} catch ( Domain_Error $error ) {
				$plan['problems'][] = sprintf( 'Person %s: %s', $uid, $error->getMessage() );
			}
		}
		foreach ( $stops as $why => $ids ) {
			$plan['problems'][] = sprintf( 'New people (%d): they %s: %s.', count( $ids ), $why, self::id_list( $ids ) );
		}
		if ( $access > 0 ) {
			$plan['notes'][] = sprintf( 'New people who are coordinator, secretary or group overseer in the bundle: %d. That is a login role: the bundle does not say whether they are elders or ministerial servants, so that is left empty. Set it, and their access, in WordPress.', $access );
		}
		if ( array() !== $guessed ) {
			$plan['notes'][] = sprintf( 'New people with more than two names (%d), whose last word was taken as the last name: %s.', count( $guessed ), self::id_list( $guessed ) );
		}
		if ( array() !== $plan['people'] ) {
			$plan['notes'][] = 'New people are added as baptized publishers without approvals for parts, as when you add them in WordPress. Correct what is different.';
		}
		return $people;
	}

	/**
	 * Plan the midweek weeks WordPress does not have yet, with their parts and names.
	 *
	 * @param array<string,mixed>               $bundle  Validated bundle.
	 * @param array<string,mixed>               $profile The congregation profile as it will be.
	 * @param array<string,array<string,mixed>> $people  From plan_people().
	 * @param array<string,mixed>               $options Operator's choices.
	 * @param array<string,mixed>               $plan    Plan to add to.
	 * @phpstan-param array<string,Person> $people
	 * @phpstan-param Options $options
	 * @phpstan-param Plan $plan
	 */
	private static function plan_schedule( array $bundle, array $profile, array $people, array $options, array &$plan ): void {
		$now      = Input::now();
		$weekday  = Congregation_Profile::weekday_iso( (string) $profile['midweekMeetingDay'] );
		$archived = array_merge( Settings::archived_months( 'scheduleArchivedMonths' ), Settings::archived_months( 'supportArchivedMonths' ) );
		$by_id    = array();
		$mondays  = array();
		foreach ( self::rows( 'SELECT id,week_date,month,year,bible_reading FROM %i ORDER BY id', Tables::name( 'meeting_weeks' ) ) as $row ) {
			$first         = Migration_Export::first_date_of_label( (string) $row['week_date'], (int) $row['year'], (int) $row['month'] );
			$row['monday'] = Support_Digests::resolved_dates( $row )['start'] ?? ( null === $first ? null : self::monday_of( $first->format( 'Y-m-d' ) )->format( 'Y-m-d' ) );

			$by_id[ strtolower( (string) $row['id'] ) ] = $row;
			if ( null !== $row['monday'] ) {
				$mondays[ $row['monday'] ] = $row;
			}
		}

		$new    = array();
		$labels = array();
		$lists  = array();
		// What WordPress has no place for: it stops the import, or --skip-unknown leaves it out.
		$unknown       = array();
		$unknown_weeks = array();
		$unknown_parts = 0;
		$unknown_names = 0;
		foreach ( $bundle['meetingWeeks'] as $week ) {
			$key            = strtolower( $week['weekUid'] );
			$labels[ $key ] = sprintf( 'Week "%s" (%s)', self::printable_key( $week['weekDate'] ), $week['meetingDate'] );
			$monday         = self::monday_of( $week['meetingDate'] );
			$row            = $by_id[ $key ] ?? $mondays[ $monday->format( 'Y-m-d' ) ] ?? null;
			if ( null !== $row ) {
				++$plan['existing']['meetingWeeks'];
				self::compare(
					'week ' . $row['id'],
					array(
						'weekDate'     => $row['monday'] !== $monday->format( 'Y-m-d' ),
						'bibleReading' => null !== $week['bibleReading'] && mb_substr( (string) $row['bible_reading'], 0, 120 ) !== $week['bibleReading'],
					),
					$plan
				);
				continue;
			}
			if ( ! self::label_is_in_week( $week['weekDate'], $monday ) ) {
				$unknown_weeks[ $key ] = true;
				$unknown[]             = $labels[ $key ] . ': the heading must be a date like "JANUARY 4" or "JANUARY 4-10" in the week of the meeting date.';
				continue;
			}
			if ( in_array( $monday->format( 'Y-m' ), $archived, true ) ) {
				$lists['not added, because their month is archived in WordPress'][] = $week['weekDate'];
				continue;
			}
			if ( isset( $new[ $monday->format( 'Y-m-d' ) ] ) ) {
				$unknown_weeks[ $key ] = true;
				$unknown[]             = $labels[ $key ] . ': the bundle has another week with the same dates.';
				continue;
			}
			foreach ( array(
				'cancelled'    => 'cancelled',
				'circuitVisit' => 'a circuit visit',
				'rescheduled'  => 'moved to another day',
				'archived'     => 'archived',
			) as $flag => $word ) {
				if ( $week[ $flag ] ) {
					$lists[ sprintf( 'added without the mark "%s" (WordPress keeps that as an event or an archived month)', $word ) ][] = $week['weekDate'];
				}
			}
			// The workbook import's own form: the day of this congregation's midweek meeting.
			$meeting = $monday->modify( sprintf( '+%d days', $weekday - 1 ) );

			$new[ $monday->format( 'Y-m-d' ) ] = true;
			$plan['weeks'][ $key ]             = array(
				'id'            => $week['weekUid'],
				'week_date'     => strtoupper( $meeting->format( 'F j' ) ),
				'bible_reading' => Input::text( $week['bibleReading'], 200, 'bibleReading' ),
				'month'         => (int) $meeting->format( 'n' ),
				'year'          => (int) $meeting->format( 'Y' ),
				'created_at'    => $now,
				'updated_at'    => $now,
			);
			// A part that is over counts from its own day, so auto-fill does not think that everybody had a turn today.
			$assigned_at[ $key ] = min( $now, $meeting->format( 'Y-m-d 00:00:00' ) );
		}
		foreach ( $lists as $why => $weeks ) {
			$plan['notes'][] = sprintf( 'Weeks (%d) %s: %s.', count( $weeks ), $why, self::id_list( $weeks ) );
		}

		$stored  = self::stored_parts( array_column( $bundle['meetingParts'], 'partUid' ) );
		$skipped = 0;
		$weekend = 0;
		$no_slot = array();
		$derived = array();
		$chairs  = array();
		foreach ( $bundle['meetingParts'] as $part ) {
			$week_key = strtolower( $part['weekUid'] );
			$row      = $stored[ strtolower( $part['partUid'] ) ] ?? null;
			$type     = self::PART_TYPE_NAMES[ $part['partType'] ] ?? $part['partType'];
			$given    = array(
				null === $part['assignedParticipantUid'] ? null : $people[ strtolower( $part['assignedParticipantUid'] ) ],
				null === $part['assistantParticipantUid'] ? null : $people[ strtolower( $part['assistantParticipantUid'] ) ],
			);
			$input    = array(
				'section'           => $part['section'],
				'partNumber'        => $part['partNumber'],
				'title'             => $part['title'],
				'partType'          => $type,
				// The reader of the Congregation Bible Study is no assistant here.
				'requiresAssistant' => $part['requiresAssistant'] && 'cbs' !== $type,
				'duration'          => $part['duration'],
			);
			if ( isset( $unknown_weeks[ $week_key ] ) ) {
				++$unknown_parts;
				$unknown_names += count( array_filter( $given ) );
				continue;
			}
			if ( ! isset( $plan['weeks'][ $week_key ] ) ) {
				if ( null === $row ) {
					++$skipped;
					continue;
				}
				++$plan['existing']['meetingParts'];
				$wanted = array();
				foreach ( self::roles_for( $input ) as $index => $role ) {
					if ( null !== ( $given[ $index ] ?? null ) ) {
						$wanted[ $role ] = $given[ $index ]['id'];
					}
				}
				self::compare(
					'part ' . $row['id'],
					array(
						'section'           => $row['section'] !== $input['section'],
						'partNumber'        => (int) $row['part_number'] !== $input['partNumber'],
						'title'             => mb_substr( (string) $row['title'], 0, 160 ) !== $input['title'],
						'partType'          => $row['part_type'] !== $type,
						'duration'          => ( null === $row['duration'] ? null : (int) $row['duration'] ) !== $input['duration'],
						'requiresAssistant' => (int) $input['requiresAssistant'] !== (int) $row['requires_assistant'],
						'names'             => array() !== array_diff_assoc( $wanted, $row['names'] ),
					),
					$plan
				);
				continue;
			}
			if ( 'weekend' === $part['section'] ) {
				++$weekend;
				continue;
			}
			$where = sprintf( '%s, part %d', $labels[ $week_key ], $part['partNumber'] );
			try {
				$values = Schedule::prepare_import_part( $input + array( 'minRating' => Workbook_Parser::rating( $type ) ) );
			} catch ( Domain_Error $error ) {
				++$unknown_parts;
				$unknown_names += count( array_filter( $given ) );
				$unknown[]      = sprintf( '%s, type "%s" in "%s": WordPress does not know this part. %s', $where, self::printable_key( $part['partType'] ), self::printable_key( $part['section'] ), $error->getMessage() );
				continue;
			}
			if ( null !== $row ) {
				$plan['problems'][] = $where . ': WordPress already uses the id of this part in another week.';
				continue;
			}
			$plan['parts'][] = array(
				'id'              => $part['partUid'],
				'meeting_week_id' => $plan['weeks'][ $week_key ]['id'],
				'created_at'      => $now,
				'updated_at'      => $now,
			) + $values;
			if ( in_array( $type, Schedule::CHAIRMAN_DERIVED_TYPES, true ) ) {
				$derived[] = array( $week_key, (string) $part['partUid'], $given[0], $where );
				if ( null !== $given[1] ) {
					$no_slot[] = $where;
				}
				continue;
			}
			$roles = self::roles_for( $input );
			foreach ( array_filter( $given ) as $index => $person ) {
				if ( ! isset( $roles[ $index ] ) ) {
					$no_slot[] = $where;
					continue;
				}
				if ( 0 === $person['groupId'] ) {
					$plan['problems'][] = sprintf( 'Person %s has a part in the bundle but no group in WordPress. Give them a group first.', $person['id'] );
				}
				if ( 'chairman' === $roles[ $index ] ) {
					$chairs[ $week_key ] = $person;
				}
				$plan['names'][] = array(
					'partId'    => (string) $part['partUid'],
					'person'    => $person,
					'role'      => $roles[ $index ],
					'createdAt' => $assigned_at[ $week_key ] ?? $now,
				);
			}
		}
		// The opening and concluding comments always have the chairman's name.
		foreach ( $derived as [ $week_key, $part_id, $given, $where ] ) {
			$chairman = $chairs[ $week_key ] ?? null;
			if ( null !== $given && $given !== $chairman ) {
				$no_slot[] = $where;
			}
			if ( null !== $chairman ) {
				$plan['names'][] = array(
					'partId'    => $part_id,
					'person'    => $chairman,
					'role'      => 'derived',
					'createdAt' => $assigned_at[ $week_key ] ?? $now,
				);
			}
		}
		if ( array() !== $unknown && true === ( $options['skip_unknown'] ?? false ) ) {
			$plan['notes'][] = sprintf( 'Left out with --skip-unknown: weeks %d, parts %d, names %d. Add what you need in WordPress.', count( $unknown_weeks ), $unknown_parts, $unknown_names );
			foreach ( $unknown as $line ) {
				$plan['notes'][] = 'Left out: ' . $line;
			}
		} elseif ( array() !== $unknown ) {
			array_push( $plan['problems'], ...$unknown );
			$plan['problems'][] = 'If you cannot correct these weeks and parts where the bundle comes from, --skip-unknown imports the rest without them and names each one.';
		}
		if ( $skipped > 0 ) {
			$plan['notes'][] = sprintf( 'Parts not added, because WordPress already has their week or the week was not added: %d.', $skipped );
		}
		if ( $weekend > 0 ) {
			$plan['notes'][] = sprintf( 'Weekend parts not taken over: %d. WordPress plans the weekend meeting with the public talks.', $weekend );
		}
		if ( array() !== $no_slot ) {
			$plan['notes'][] = sprintf( 'Names not taken over, because the part has no place for them in WordPress (%d): %s.', count( $no_slot ), implode( '; ', array_slice( $no_slot, 0, 20 ) ) . ( count( $no_slot ) > 20 ? '; and more' : '' ) );
		}
		if ( array() !== $plan['names'] ) {
			$plan['notes'][] = 'The names in the added weeks are a draft, also in months that are over. Nobody sees them or is told before you publish each month under Meeting schedule in WordPress.';
		}
	}

	/**
	 * Say what the bundle has that an import never takes over.
	 *
	 * @param array<string,mixed> $bundle Validated bundle.
	 * @return list<string>
	 */
	private static function left_out( array $bundle ): array {
		$site  = $bundle['sourceSite'];
		$notes = array( 'The privacy notice was not taken over. Set it in WordPress.' );
		$acks  = count( array_filter( array_column( $bundle['participants'], 'privacyNoticeRevisionAck' ) ) );
		if ( $acks > 0 ) {
			$notes[] = sprintf( 'People who had read the privacy notice: %d. That was not taken over: they are asked again when the notice is on.', $acks );
		}
		if ( $bundle['mobileDevices'] > 0 ) {
			$notes[] = sprintf( '%d phones and web apps were not taken over: connect them again.', $bundle['mobileDevices'] );
		}
		if ( wp_timezone_string() !== $site['timezone'] ) {
			$notes[] = sprintf( 'The time zone was not taken over. The bundle has %s, WordPress has %s.', $site['timezone'], wp_timezone_string() );
		}
		if ( 'Public talk' !== $site['publicTalkLabel'] ) {
			$notes[] = 'The congregation\'s own word for the public talk was not taken over.';
		}
		foreach ( $bundle['deferredModules'] as $module ) {
			if ( $module['count'] > 0 ) {
				$notes[] = sprintf( 'Not in the import: %s, records: %d.', self::printable_key( $module['module'] ), $module['count'] );
			}
		}
		if ( array() !== $bundle['extended'] ) {
			$notes[] = sprintf( 'The bundle also holds data this import does not read: %s.', implode( ', ', $bundle['extended'] ) );
		}
		if ( array() !== $bundle['unknownKeys'] ) {
			$notes[] = sprintf( 'The bundle has fields this version does not know, and they were not taken over: %s.', implode( ', ', $bundle['unknownKeys'] ) );
		}
		return $notes;
	}

	/**
	 * Store a plan. The caller holds the plugin's locks and the transaction.
	 *
	 * @param array<string,mixed> $plan       Plan without problems.
	 * @param array<string,mixed> $bundle     Validated bundle.
	 * @param object|null         $connection Connection the transaction started on.
	 * @phpstan-param Plan $plan
	 * @return int Audit entry.
	 * @throws \RuntimeException When the audit entry cannot be written or the connection was replaced.
	 */
	private static function store( array $plan, array $bundle, ?object $connection ): int {
		global $wpdb;
		$now   = Input::now();
		$actor = get_current_user_id();
		// Called before every write: on a new connection there is no transaction around it.
		$same_connection = static function () use ( $connection ): void {
			if ( Db::connection_was_replaced( $connection ) ) {
				throw new \RuntimeException( 'The database connection was replaced during the import.' );
			}
		};
		$put             = static function ( string $table, array $row ) use ( $wpdb, $same_connection ): void {
			$same_connection();
			Db::clear_error();
			Db::assert_write( $wpdb->insert( $table, $row ) );
		};
		foreach ( $plan['settings'] as $key => $value ) {
			$put( Tables::name( 'settings' ), self::setting_row( $key, $value, $now ) );
		}
		Congregation_Profile::reset();
		Congregation_Profile::values();

		$group_ids = $plan['groupIds'];
		foreach ( $plan['groups'] as $key => $label ) {
			$same_connection();
			$group_ids[ $key ] = (int) Groups::create_by_operator( array( 'label' => $label ) )['id'];
			Security::require_group( $group_ids[ $key ], Capabilities::MANAGE_GROUP_MEMBERS );
		}
		$target_ids = array_unique( array_map( static fn( array $person ): int => $group_ids[ $person['groupKey'] ], $plan['people'] ) );
		sort( $target_ids, SORT_NUMERIC );
		foreach ( $target_ids as $group_id ) {
			Security::lock_active_group_for_write( $group_id, Capabilities::MANAGE_GROUP_MEMBERS );
		}

		// The last turn of the people who are added. Whoever WordPress had keeps the date WordPress has.
		$last = array();
		foreach ( $plan['names'] as $name ) {
			if ( 'derived' !== $name['role'] ) {
				$last[ $name['person']['id'] ] = max( $last[ $name['person']['id'] ] ?? '', $name['createdAt'] );
			}
		}
		$events = array();
		foreach ( $plan['people'] as $person ) {
			$id       = (string) $person['id'];
			$group_id = $group_ids[ $person['groupKey'] ];
			$put(
				Tables::name( 'participants' ),
				array(
					'id'                        => $id,
					'group_id'                  => $group_id,
					'private_payload_encrypted' => Security::encrypt_json( $person['private'], 'participant.private', $id, $group_id ),
					'notes'                     => null,
					'away_periods'              => null,
					'last_assigned_date'        => $last[ $id ] ?? null,
					'created_at'                => $now,
					'updated_at'                => $now,
				) + $person['data']
			);
			$events[] = array(
				'action'      => 'participant.create',
				'object_type' => 'participant',
				'object_id'   => $id,
				'group_id'    => $group_id,
			);
		}
		foreach ( array_chunk( $events, 500 ) as $chunk ) {
			$same_connection();
			Security::require_audit_batch( $chunk );
		}

		foreach ( $plan['weeks'] as $week ) {
			$put( Tables::name( 'meeting_weeks' ), $week );
		}
		foreach ( $plan['parts'] as $part ) {
			$put( Tables::name( 'meeting_parts' ), $part );
		}
		foreach ( $plan['names'] as $name ) {
			$person = $name['person'];
			$put(
				Tables::name( 'assignments' ),
				array(
					'id'              => Input::uuid(),
					'meeting_part_id' => $name['partId'],
					'participant_id'  => $person['id'],
					'group_id'        => $person['groupId'] ?? $group_ids[ (string) $person['groupKey'] ],
					'classroom'       => 'main',
					'role'            => 'derived' === $name['role'] ? 'chairman' : $name['role'],
					// Like a name auto-fill chose: it waits for Publish, whatever its month. An import tells nobody.
					'is_draft'        => 1,
					'created_by'      => $actor,
					'created_at'      => $name['createdAt'],
					'updated_at'      => $now,
				)
			);
		}

		$record = self::setting_row(
			self::RECORD_KEY,
			array(
				'sha256'     => hash( 'sha256', (string) wp_json_encode( $bundle ) ),
				'exportedAt' => $bundle['exportedAt'],
				'importedAt' => $now,
				'importedBy' => $actor,
			),
			$now
		);
		$same_connection();
		if ( null === self::import_record() ) {
			$put( Tables::name( 'settings' ), $record );
		} else {
			Db::assert_write( $wpdb->update( Tables::name( 'settings' ), $record, array( 'setting_key' => self::RECORD_KEY ) ) );
		}

		$same_connection();
		$audit_id = Audit::log(
			'migration.bundle_imported',
			'migration',
			self::FORMAT,
			null,
			'success',
			array(
				'format'       => self::FORMAT,
				'created'      => count( $plan['people'] ),
				'group_count'  => count( $plan['groups'] ),
				'weeks'        => count( $plan['weeks'] ),
				'record_count' => count( $plan['parts'] ) + count( $plan['names'] ),
				'skipped'      => array_sum( $plan['existing'] ),
			)
		);
		if ( false === $audit_id ) {
			throw new \RuntimeException( 'The required audit event could not be written. Nothing was imported.' );
		}
		return $audit_id;
	}

	/**
	 * Authorize the operator, read and check an encrypted bundle outside the web
	 * roots, then report what it would add (dry run) or add it in one transaction.
	 *
	 * @param string              $in_path          Absolute path to encrypted bundle JSON file.
	 * @param string              $transfer_key_raw Encoded 32-byte transfer key (hex, base64, hex:, base64:).
	 * @param bool                $dry_run          When true, plan without writing.
	 * @param array<string,mixed> $options          Operator's choices.
	 * @phpstan-param Options $options
	 * @return array{dryRun:bool,problems:list<string>,added:array<string,int>,existing:array<string,int>,differences:list<string>,notes:list<string>,peopleFile:string|null,auditId:int|null}
	 * @throws \RuntimeException When the import is refused or fails. Nothing is stored then.
	 * @throws \Throwable        The same, in the plugin's own words.
	 */
	public static function import_from_file( string $in_path, string $transfer_key_raw, bool $dry_run = false, array $options = array() ): array {
		global $wpdb;
		self::require_operator();
		$key = self::decode_transfer_key( $transfer_key_raw );
		$raw = self::read_file( $in_path, self::MAX_BUNDLE_BYTES, 'Input bundle file' );
		if ( '' === trim( $raw ) ) {
			throw new \RuntimeException( 'Input bundle file is empty.' );
		}
		$envelope = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $envelope ) ) {
			throw new \RuntimeException( 'Input bundle file is not valid JSON.' );
		}
		$bundle      = self::validate_bundle( self::open_bundle( $envelope, $key ) );
		$people_file = $options['write_people_file'] ?? '';
		if ( '' !== $people_file ) {
			if ( ! $dry_run ) {
				throw new \RuntimeException( '--write-people-file only works together with --dry-run.' );
			}
			$people_file = Migration_Export::validate_output_path( $people_file );
		}

		// A database error can quote the row, so it must not reach the error log.
		$suppressed = $wpdb->suppress_errors( true );
		// When a connection is lost, wpdb opens a new one and repeats the query
		// there, outside the transaction. Here it has to give up instead.
		$retries = $wpdb->reconnect_retries ?? null;
		if ( null !== $retries ) {
			$wpdb->reconnect_retries = 0;
		}
		$stop       = static function (): never {
			throw new \RuntimeException( self::DATABASE_GONE );
		};
		$give_up    = static fn(): callable => $stop;
		add_filter( 'wp_die_handler', $give_up, PHP_INT_MAX );
		$connection = Db::connection();
		$all_sent   = false;
		$import     = static function () use ( $bundle, $options, $connection, &$all_sent ): array {
			self::require_operator();
			$plan = self::plan( $bundle, $options );
			if ( array() !== $plan['problems'] ) {
				throw new \RuntimeException( "Nothing was imported.\n- " . implode( "\n- ", $plan['problems'] ) );
			}
			$audit_id = self::store( $plan, $bundle, $connection );
			$all_sent = true;
			return array( $plan, $audit_id );
		};
		try {
			Import_Export::assert_transactional_destination();
			$audit_id = null;
			if ( $dry_run ) {
				$plan = Db::read_snapshot( static fn(): array => self::plan( $bundle, $options ) );
				if ( '' !== $people_file ) {
					Migration_Export::write_private_export( $people_file, self::people_csv( $plan['peopleRows'] ) );
				}
			} else {
				[ $plan, $audit_id ] = Access::with_provisioning_lock(
					static fn(): array => Support_Digest_Lock::with( static fn(): array => Db::transaction( $import ) )
				);
			}
		} catch ( Transaction_State_Uncertain ) {
			// Before COMMIT was sent, a lost connection takes the whole import with it.
			throw new \RuntimeException(
				$all_sent || null === $connection || Db::connection_was_replaced( $connection )
					? 'The database did not confirm the end of the import. Look in WordPress whether something was saved before you run it again.'
					: self::DATABASE_GONE
			);
		} catch ( Database_Write_Failed $error ) {
			throw new \RuntimeException( sprintf( 'The database refused a record (%s). Nothing was imported.', $error->category() ) );
		} catch ( \Throwable $error ) {
			// These two carry only the plugin's own fixed texts.
			if ( \RuntimeException::class === get_class( $error ) || $error instanceof Domain_Error ) {
				throw $error;
			}
			throw new \RuntimeException( sprintf( 'The import stopped on an unexpected error (%s). Nothing was imported.', get_class( $error ) ) );
		} finally {
			remove_filter( 'wp_die_handler', $give_up, PHP_INT_MAX );
			if ( null !== $retries ) {
				$wpdb->reconnect_retries = $retries;
			}
			$wpdb->suppress_errors( $suppressed );
			Congregation_Profile::reset();
		}

		return array(
			'dryRun'      => $dry_run,
			'problems'    => $plan['problems'],
			'added'       => array(
				'settings'     => count( $plan['settings'] ),
				'groups'       => count( $plan['groups'] ),
				'participants' => count( $plan['people'] ),
				'meetingWeeks' => count( $plan['weeks'] ),
				'meetingParts' => count( $plan['parts'] ),
				'names'        => count( $plan['names'] ),
			),
			'existing'    => $plan['existing'],
			'differences' => $plan['differences'],
			'notes'       => $plan['notes'],
			'peopleFile'  => '' === $people_file ? null : $people_file,
			'auditId'     => $audit_id,
		);
	}

	/**
	 * WP-CLI handler for:
	 * `wp clm import-migration --in=<file> (--key-env=<VAR> | --key-file=<file> | --key=<value>) [--dry-run]
	 * [--default-group=<name>] [--people-file=<csv>] [--write-people-file=<csv>] [--allow-same-names] [--skip-unknown]`.
	 *
	 * @param array<int,string>   $args       Unused positional args.
	 * @param array<string,mixed> $assoc_args Named options.
	 * @when after_wp_load
	 */
	public static function import_command( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		$known = array( 'in', 'key-env', 'key-file', 'key', 'dry-run', 'default-group', 'people-file', 'write-people-file', 'allow-same-names', 'skip-unknown' );
		if ( array() !== array_diff( array_keys( $assoc_args ), $known ) ) {
			\WP_CLI::error( 'Unknown option. This command knows --' . implode( ', --', $known ) . '.' );
		}
		$text = static fn( string $name ): string => is_string( $assoc_args[ $name ] ?? null ) ? trim( $assoc_args[ $name ] ) : '';
		$flag = static fn( string $name ): bool => ! in_array( strtolower( (string) ( $assoc_args[ $name ] ?? '0' ) ), array( '', '0', 'false' ), true );
		if ( '' === $text( 'in' ) ) {
			\WP_CLI::error( 'Provide --in=/path/outside/webroot/congregation.clm-migration.enc' );
		}

		try {
			$result = self::import_from_file(
				$text( 'in' ),
				self::resolve_cli_key( $assoc_args ),
				$flag( 'dry-run' ),
				array(
					'default_group'     => $text( 'default-group' ),
					'people_file'       => $text( 'people-file' ),
					'write_people_file' => $text( 'write-people-file' ),
					'allow_same_names'  => $flag( 'allow-same-names' ),
					'skip_unknown'      => $flag( 'skip-unknown' ),
				)
			);
		} catch ( \Throwable $error ) {
			\WP_CLI::error( $error->getMessage() );
		}

		\WP_CLI::line( $result['dryRun'] ? 'Dry run: nothing was changed in WordPress. An import would add:' : 'Added:' );
		foreach ( $result['added'] as $what => $count ) {
			\WP_CLI::line( sprintf( '  %s: %d', $what, $count ) );
		}
		\WP_CLI::line( 'Already in WordPress and left as they are:' );
		foreach ( $result['existing'] as $what => $count ) {
			\WP_CLI::line( sprintf( '  %s: %d', $what, $count ) );
		}
		if ( array() !== $result['differences'] ) {
			\WP_CLI::line( sprintf( 'Different in the bundle: %d.%s', count( $result['differences'] ), $result['dryRun'] ? '' : ' A dry run lists which.' ) );
			foreach ( $result['dryRun'] ? $result['differences'] : array() as $line ) {
				\WP_CLI::line( '  ' . $line );
			}
		}
		foreach ( $result['notes'] as $line ) {
			\WP_CLI::line( '- ' . $line );
		}
		if ( null !== $result['peopleFile'] ) {
			\WP_CLI::line( sprintf( 'The list of new people is in %s. Write brother or sister in the last column, give it back with --people-file, and delete it afterwards: it has names.', $result['peopleFile'] ) );
		}
		if ( array() !== $result['problems'] ) {
			\WP_CLI::error( "The import cannot run yet.\n- " . implode( "\n- ", $result['problems'] ) );
		}
		\WP_CLI::success( $result['dryRun'] ? 'The import can run.' : 'The bundle was imported.' );
	}

	/**
	 * Resolve the transfer key from CLI options, preferring `--key-env` or `--key-file`.
	 *
	 * @param array<string,mixed> $assoc_args Named WP-CLI options.
	 * @return string Raw encoded transfer key string.
	 * @throws \RuntimeException When zero or multiple key sources are provided or the source is unsafe.
	 */
	private static function resolve_cli_key( array $assoc_args ): string {
		$sources = array_filter(
			array_map(
				static fn( string $name ): string => is_string( $assoc_args[ $name ] ?? null ) ? trim( $assoc_args[ $name ] ) : '',
				array(
					'env'  => 'key-env',
					'file' => 'key-file',
					'key'  => 'key',
				)
			),
			static fn( string $value ): bool => '' !== $value
		);
		if ( array() === $sources ) {
			throw new \RuntimeException( 'Provide a transfer key via --key-env=<VAR> or --key-file=<path> (preferred), or --key=<value>.' );
		}
		if ( count( $sources ) > 1 ) {
			throw new \RuntimeException( 'Specify only one of --key-env, --key-file, or --key.' );
		}
		if ( isset( $sources['env'] ) ) {
			$value = 1 === preg_match( '/\A[A-Za-z_][A-Za-z0-9_]*\z/', $sources['env'] ) ? getenv( $sources['env'] ) : false;
			if ( false === $value || '' === trim( $value ) ) {
				// Not repeated here: somebody may have typed the key itself.
				throw new \RuntimeException( 'The environment variable named by --key-env is not set or is empty. Give the name of a variable, without a dollar sign, not the key.' );
			}
			return trim( $value );
		}
		if ( isset( $sources['file'] ) ) {
			return trim( self::read_file( $sources['file'], 4096, 'Key file', true ) );
		}
		\WP_CLI::warning( 'Passing --key on the command line may expose it in shell history or process listings; prefer --key-env or --key-file.' );
		return $sources['key'];
	}

	/**
	 * Require an operator with the rights of a congregation-wide administrator.
	 *
	 * The plugin's own rule (Access::permission()): the capability, and every
	 * active group. A new site has no group yet: there the operator has to be
	 * somebody who gets the first one.
	 *
	 * @throws \RuntimeException When the selected user may not import.
	 */
	private static function require_operator(): void {
		if ( get_current_user_id() <= 0 ) {
			throw new \RuntimeException( 'Use the WP-CLI global --user=<login|id> option; anonymous/root-only execution is not authorized.' );
		}
		if ( true !== Access::refresh_current_user_capability( Capabilities::MANAGE_SECURITY ) ) {
			throw new \RuntimeException( sprintf( 'The selected WordPress user lacks %s.', Capabilities::MANAGE_SECURITY ) );
		}
		Access::refresh_user_group_cache( get_current_user_id() );
		if ( array() === Access::verified_active_group_ids() ) {
			if ( ! self::gets_new_groups() ) {
				throw new \RuntimeException( 'WordPress has no group yet. Run the import as the Congregation Assistant Coordinator, or make the first group in WordPress.' );
			}
			return;
		}
		if ( true !== Access::permission( Capabilities::MANAGE_SECURITY ) ) {
			throw new \RuntimeException( 'The selected WordPress user needs access to every active group.' );
		}
	}

	/**
	 * Whether Groups::create() gives the operator access to the groups it creates.
	 */
	private static function gets_new_groups(): bool {
		return null !== Capabilities::exact_congregation_wide_role( wp_get_current_user() );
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
			throw new \RuntimeException( $label . ' is required and must not contain control characters.' );
		}
		$normalized = Migration_Export::normalize_path( $raw );
		if ( ! str_starts_with( $normalized, '/' ) ) {
			throw new \RuntimeException( $label . ' must be an absolute path outside web roots.' );
		}
		if ( str_contains( $raw, '\\' ) ) {
			throw new \RuntimeException( $label . ' must not contain backslashes.' );
		}
		foreach ( explode( '/', $normalized ) as $segment ) {
			if ( '..' === $segment ) {
				throw new \RuntimeException( $label . ' must not contain parent-directory traversal segments.' );
			}
		}
		if ( is_link( $raw ) ) {
			throw new \RuntimeException( $label . ' must not be a symlink.' );
		}

		$parent_dir = dirname( $normalized );
		if ( is_link( $parent_dir ) ) {
			throw new \RuntimeException( $label . ' directory must not be a symlink.' );
		}
		$real_parent = realpath( $parent_dir );
		if ( ! is_string( $real_parent ) || ! is_dir( $real_parent ) ) {
			throw new \RuntimeException( $label . ' directory does not exist.' );
		}
		$filename = basename( $normalized );
		if ( '' === $filename || '.' === $filename || '..' === $filename ) {
			throw new \RuntimeException( $label . ' must specify a regular filename.' );
		}

		$path = rtrim( Migration_Export::normalize_path( $real_parent ), '/' ) . DIRECTORY_SEPARATOR . $filename;
		clearstatcache( true, $path );
		$stat = lstat( $path );
		if ( ! is_array( $stat ) || is_link( $path ) || 0100000 !== ( (int) $stat['mode'] & 0170000 ) ) {
			throw new \RuntimeException( $label . ' must be an existing regular non-symlink file.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable -- Local CLI file check outside web roots.
		if ( ! is_readable( $path ) ) {
			throw new \RuntimeException( $label . ' is not readable.' );
		}
		if ( $require_owner_only && 0 !== ( (int) $stat['mode'] & 0077 ) ) {
			throw new \RuntimeException( $label . ' must not be readable or writable by group or others (use chmod 0600).' );
		}

		Migration_Export::assert_outside_known_web_roots( $path );

		return $path;
	}

	/**
	 * Read a file the operator named, once, through one open handle.
	 *
	 * Type, owner, mode and size are checked on the opened file itself, so that
	 * nobody can put another one in its place between the check and the reading.
	 *
	 * @param string $input      Candidate file path.
	 * @param int    $max_bytes  Maximum allowed byte length.
	 * @param string $label      Human-readable label for errors.
	 * @param bool   $owner_only Whether only the operator may have access to it.
	 * @throws \RuntimeException When the file is unsafe, too large or unreadable.
	 */
	private static function read_file( string $input, int $max_bytes, string $label, bool $owner_only = false ): string {
		$path   = self::validate_input_path( $input, $label . ' path', $owner_only );
		$before = lstat( $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local CLI file outside web roots; the failure is reported below.
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			throw new \RuntimeException( $label . ' could not be opened.' );
		}
		try {
			$stat = fstat( $handle );
			if (
				! is_array( $stat ) || ! is_array( $before )
				|| 0100000 !== ( $stat['mode'] & 0170000 )
				|| $stat['dev'] !== $before['dev'] || $stat['ino'] !== $before['ino']
			) {
				throw new \RuntimeException( $label . ' changed while it was being opened.' );
			}
			if ( $owner_only && ( 0 !== ( $stat['mode'] & 0077 ) || ! function_exists( 'posix_geteuid' ) || posix_geteuid() !== $stat['uid'] ) ) {
				throw new \RuntimeException( $label . ' must belong to the account that runs this command and be closed to others (use chmod 0600).' );
			}
			$contents = $stat['size'] > $max_bytes ? false : stream_get_contents( $handle, $max_bytes + 1 );
			if ( false === $contents || strlen( $contents ) > $max_bytes ) {
				throw new \RuntimeException( sprintf( '%s exceeds maximum allowed size of %d bytes.', $label, $max_bytes ) );
			}
			return $contents;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local CLI file outside web roots.
			fclose( $handle );
		}
	}

	/**
	 * Read who is a brother and who a sister from the operator's list.
	 *
	 * @param string                         $path         CSV with the columns id, name and gender, or '' for none.
	 * @param array<int,array<string,mixed>> $participants Validated people.
	 * @return array<string,string> 'M' or 'F' by lowercase participantUid; people left blank are not in it.
	 * @throws \RuntimeException When the list does not belong to this bundle or cannot be understood.
	 */
	private static function people_file( string $path, array $participants ): array {
		if ( '' === $path ) {
			return array();
		}
		$table = Csv_Import::read_table( self::read_file( $path, self::MAX_BUNDLE_BYTES, 'People file', true ), true, self::MAX_BUNDLE_BYTES, self::MAX_PARTICIPANTS );
		if ( array( 'id', 'name', 'gender' ) !== $table['header'] ) {
			throw new \RuntimeException( 'The first line of the people file must be: id,name,gender' );
		}
		$names = array();
		foreach ( $participants as $person ) {
			$names[ strtolower( $person['participantUid'] ) ] = Csv_Import::name_key( self::spreadsheet_text( $person['displayName'] ) );
		}
		$genders = array();
		$seen    = array();
		foreach ( $table['rows'] as $row ) {
			$id     = strtolower( trim( (string) ( $row['cells'][0] ?? '' ) ) );
			$gender = strtolower( trim( (string) ( $row['cells'][2] ?? '' ) ) );
			if ( isset( $seen[ $id ] ) || ! isset( $names[ $id ] ) || Csv_Import::name_key( (string) ( $row['cells'][1] ?? '' ) ) !== $names[ $id ] ) {
				throw new \RuntimeException( sprintf( 'Line %d of the people file does not belong to one person of this bundle: the id or the name is different, or the id is there twice.', $row['line'] ) );
			}
			$seen[ $id ] = true;
			if ( '' === $gender ) {
				continue;
			}
			$genders[ $id ] = match ( $gender ) {
				'brother', 'm' => 'M',
				'sister', 'f'  => 'F',
				default        => throw new \RuntimeException( sprintf( 'Line %d of the people file must say brother or sister in the last column.', $row['line'] ) ),
			};
		}
		return $genders;
	}

	/**
	 * Make the list in which the operator marks each new person.
	 *
	 * @param array<int,array{string,string,string}> $rows Id, name and what is already known.
	 * @throws \RuntimeException When PHP has no memory for it.
	 */
	private static function people_csv( array $rows ): string {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
		$handle = fopen( 'php://temp', 'r+b' );
		if ( false === $handle ) {
			throw new \RuntimeException( 'The list of new people could not be made.' );
		}
		fputcsv( $handle, array( 'id', 'name', 'gender' ), ',', '"', '' );
		foreach ( $rows as [ $id, $name, $gender ] ) {
			fputcsv( $handle, array( $id, self::spreadsheet_text( $name ), $gender ), ',', '"', '' );
		}
		rewind( $handle );
		$csv = (string) stream_get_contents( $handle );
		fclose( $handle );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return "\xEF\xBB\xBF" . $csv;
	}

	/**
	 * Keep a spreadsheet from reading a name as a formula.
	 *
	 * @param string $value Name.
	 */
	private static function spreadsheet_text( string $value ): string {
		return 1 === preg_match( '/^[=+\-@]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Read and lock what is remembered of the last import.
	 *
	 * @return array{exportedAt:string,importedAt:string}|null Null before the first import.
	 * @throws \RuntimeException When it cannot be read safely.
	 */
	private static function import_record(): ?array {
		global $wpdb;
		Db::clear_error();
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT setting_value FROM %i WHERE setting_key = %s LIMIT 1 FOR UPDATE', Tables::name( 'settings' ), self::RECORD_KEY ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The record of the last import could not be read.' );
		}
		if ( null === $value ) {
			return null;
		}
		$record = json_decode( (string) $value, true );
		if ( ! is_array( $record ) || ! is_string( $record['exportedAt'] ?? null ) || ! is_string( $record['importedAt'] ?? null ) ) {
			throw new \RuntimeException( 'The record of the last import is damaged.' );
		}
		return array(
			'exportedAt' => $record['exportedAt'],
			'importedAt' => $record['importedAt'],
		);
	}

	/**
	 * Shape a plain settings row as Settings stores it.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Validated value.
	 * @param string $now   Current UTC time.
	 * @return array<string,mixed>
	 */
	private static function setting_row( string $key, mixed $value, string $now ): array {
		return array(
			'setting_key'   => $key,
			'setting_value' => Settings::stored_json( $value ),
			'is_encrypted'  => 0,
			'updated_by'    => get_current_user_id(),
			'updated_at'    => $now,
		);
	}

	/**
	 * Read every row of a query on one plugin table.
	 *
	 * @param string            $sql   Fixed query with %i for the table, then its values.
	 * @param string            $table Table name.
	 * @param array<int,string> $args  Values of the query.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the rows cannot be read.
	 */
	private static function rows( string $sql, string $table, array $args = array() ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each caller passes a fixed query, with one %s for each value.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $table, ...$args ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The data WordPress already has could not be read.' );
		}
		return array_values( $rows );
	}

	/**
	 * Read the parts of the bundle that WordPress has, with their names in the main hall.
	 *
	 * @param array<int,string> $ids partUid values of the bundle.
	 * @return array<string,array<string,mixed>> By lowercase id; `names` has the publisher of each role.
	 */
	private static function stored_parts( array $ids ): array {
		$parts = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			foreach ( self::rows( "SELECT id,section,part_number,title,duration,part_type,requires_assistant FROM %i WHERE id IN ($in)", Tables::name( 'meeting_parts' ), $chunk ) as $row ) {
				$parts[ strtolower( (string) $row['id'] ) ] = $row + array( 'names' => array() );
			}
			foreach ( self::rows( "SELECT meeting_part_id,role,participant_id FROM %i WHERE classroom = 'main' AND meeting_part_id IN ($in)", Tables::name( 'assignments' ), $chunk ) as $row ) {
				$key = strtolower( (string) $row['meeting_part_id'] );
				if ( isset( $parts[ $key ] ) ) {
					$parts[ $key ]['names'][ (string) $row['role'] ] = (string) $row['participant_id'];
				}
			}
		}
		return $parts;
	}

	/**
	 * The roles of a part in the main hall: of the first name, then of the second.
	 *
	 * @param array<string,mixed> $part Part as prepare_import_part() takes it.
	 * @return list<string>
	 */
	private static function roles_for( array $part ): array {
		return array_column( array_filter( Schedule::slots_for_part( $part, 1 ), static fn( array $slot ): bool => 'main' === $slot['classroom'] ), 'role' );
	}

	/**
	 * The Monday of the week a date is in.
	 *
	 * @param string $date Validated date (Y-m-d).
	 */
	private static function monday_of( string $date ): \DateTimeImmutable {
		$day = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );
		return $day->modify( sprintf( '-%d days', (int) $day->format( 'N' ) - 1 ) );
	}

	/**
	 * Whether a week's heading names days of that week, as "JANUARY 4" or "JANUARY 4-10".
	 *
	 * @param string             $label  Heading.
	 * @param \DateTimeImmutable $monday First day of the week.
	 */
	private static function label_is_in_week( string $label, \DateTimeImmutable $monday ): bool {
		if ( 1 !== preg_match( '/^([A-Z]+)\s*(\d{1,2})(?:\s*[-\x{2013}\x{2014}]\s*([A-Z]*)\s*(\d{1,2}))?$/u', strtoupper( $label ), $match ) ) {
			return false;
		}
		$days = array();
		for ( $day = 0; $day < 7; ++$day ) {
			$days[] = strtoupper( $monday->modify( sprintf( '+%d days', $day ) )->format( 'F j' ) );
		}
		$last = isset( $match[4] ) ? ( '' === $match[3] ? $match[1] : $match[3] ) . ' ' . (int) $match[4] : $days[0];
		return in_array( $match[1] . ' ' . (int) $match[2], $days, true ) && in_array( $last, $days, true );
	}

	/**
	 * A group's name as Groups stores it, or '' when WordPress would cut something out of it.
	 *
	 * Two groups could have the same name after such a cut.
	 *
	 * @param string $label Name in the bundle.
	 */
	private static function group_label( string $label ): string {
		try {
			$stored = Input::text( $label, 120, 'label', true );
		} catch ( Domain_Error ) {
			return '';
		}
		return Csv_Import::name_key( Input::without_invisible_marks( $label, false ) ) === Csv_Import::name_key( $stored ) ? $stored : '';
	}

	/**
	 * Note which fields of something WordPress has are different in the bundle.
	 *
	 * @param string              $what      What and which id.
	 * @param array<string,bool>  $different By field name, whether it differs.
	 * @param array<string,mixed> $plan      Plan to add to.
	 * @phpstan-param Plan $plan
	 */
	private static function compare( string $what, array $different, array &$plan ): void {
		$fields = array_keys( array_filter( $different ) );
		if ( array() !== $fields ) {
			$plan['differences'][] = $what . ': ' . implode( ', ', $fields );
		}
	}

	/**
	 * Name some ids without filling the screen.
	 *
	 * @param array<int,string> $ids Ids or week headings.
	 */
	private static function id_list( array $ids ): string {
		$more = count( $ids ) - 20;
		return implode( ', ', array_slice( $ids, 0, 20 ) ) . ( $more > 0 ? sprintf( ' and %d more', $more ) : '' );
	}

	/**
	 * Show a name from the bundle on a terminal: letters, digits and a few signs only.
	 *
	 * @param int|string $key Name.
	 */
	private static function printable_key( int|string $key ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9 _.-]+/', '?', (string) $key ), 0, 60 );
	}

	/**
	 * The fields of a list of the bundle that the importer does not know.
	 *
	 * @param string           $kind    Key of KNOWN_KEYS.
	 * @param array<int,mixed> $entries Validated list of objects.
	 * @return list<string>
	 */
	private static function unknown_keys( string $kind, array $entries ): array {
		$unknown = array();
		foreach ( $entries as $entry ) {
			$unknown += array_diff_key( (array) $entry, array_flip( self::KNOWN_KEYS[ $kind ] ) );
		}
		$prefix = 'bundle' === $kind ? '' : $kind . '.';
		return array_map( static fn( int|string $key ): string => $prefix . self::printable_key( $key ), array_slice( array_keys( $unknown ), 0, 20 ) );
	}

	/**
	 * Read one bounded list of objects from the payload.
	 *
	 * @param array<string,mixed> $payload Raw payload.
	 * @param string              $name    List name.
	 * @param int                 $max     Most entries allowed.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When it is no such list.
	 */
	private static function entries( array $payload, string $name, int $max ): array {
		$list = $payload[ $name ] ?? null;
		if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
			throw new \RuntimeException( $name . ' must be a JSON array.' );
		}
		if ( count( $list ) > $max ) {
			throw new \RuntimeException( sprintf( '%s exceeds maximum of %d entries.', $name, $max ) );
		}
		foreach ( $list as $idx => $entry ) {
			if ( ! is_array( $entry ) ) {
				throw new \RuntimeException( sprintf( '%s[%d] must be an object.', $name, $idx ) );
			}
		}
		return $list;
	}

	/**
	 * Read an entry's own id, which no other entry of its list may have.
	 *
	 * @param array<string,mixed> $entry Entry.
	 * @param string              $field Field of the id.
	 * @param string              $at    Where the entry is, for errors.
	 * @param array<string,true>  $seen  Lowercase ids so far.
	 * @throws \RuntimeException When it is invalid or repeated.
	 */
	private static function unique_uid( array $entry, string $field, string $at, array &$seen ): string {
		$uid = self::require_uid( $entry[ $field ] ?? null, $at . '.' . $field );
		if ( isset( $seen[ strtolower( $uid ) ] ) ) {
			throw new \RuntimeException( sprintf( 'Duplicate %s detected at %s.', $field, $at ) );
		}
		$seen[ strtolower( $uid ) ] = true;
		return $uid;
	}

	/**
	 * Read an id that must belong to another entry of the bundle.
	 *
	 * @param array<string,mixed> $entry Entry.
	 * @param string              $field Field of the id.
	 * @param string              $at    Where the entry is, for errors.
	 * @param array<string,true>  $seen  Lowercase ids it may be.
	 * @throws \RuntimeException When it is invalid or belongs to nothing.
	 */
	private static function reference( array $entry, string $field, string $at, array $seen ): string {
		$uid = self::require_uid( $entry[ $field ] ?? null, $at . '.' . $field );
		if ( ! isset( $seen[ strtolower( $uid ) ] ) ) {
			throw new \RuntimeException( sprintf( '%s.%s references an unknown %s.', $at, $field, 'weekUid' === $field ? 'weekUid' : 'participant' ) );
		}
		return $uid;
	}

	/**
	 * Validate the `sourceSite` object from MigrationBundleV1.
	 *
	 * @param mixed $raw Raw sourceSite value.
	 * @return array<string,mixed> What the import uses of it.
	 * @throws \RuntimeException When any sourceSite field is invalid.
	 */
	private static function validate_source_site( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			throw new \RuntimeException( 'sourceSite must be an object.' );
		}
		foreach ( array(
			'timezone'          => is_string( $raw['timezone'] ?? null ) && 1 === preg_match( self::TIMEZONE_PATTERN, $raw['timezone'] ),
			'midweekMeetingDay' => in_array( $raw['midweekMeetingDay'] ?? null, self::MIDWEEK_DAYS, true ),
			'weekendMeetingDay' => in_array( $raw['weekendMeetingDay'] ?? null, self::WEEKEND_DAYS, true ),
		) as $field => $valid ) {
			if ( ! $valid ) {
				throw new \RuntimeException( sprintf( 'sourceSite.%s is invalid.', $field ) );
			}
		}
		if ( ! is_bool( $raw['privacyNoticeEnabled'] ?? null ) ) {
			throw new \RuntimeException( 'sourceSite.privacyNoticeEnabled must be a boolean.' );
		}
		$revision = $raw['privacyNoticeRevision'] ?? null;
		if ( ! is_int( $revision ) || $revision < 1 || $revision > Privacy_Notice::REVISION_MAX ) {
			throw new \RuntimeException( sprintf( 'sourceSite.privacyNoticeRevision must be an integer between 1 and %d.', Privacy_Notice::REVISION_MAX ) );
		}
		self::optional_string_max( $raw['privacyNoticeText'] ?? null, Privacy_Notice::TEXT_MAX_LENGTH, 'sourceSite.privacyNoticeText' );
		self::optional_string_max( $raw['privacyNoticeButtonLabel'] ?? null, Privacy_Notice::BUTTON_LABEL_MAX_LENGTH, 'sourceSite.privacyNoticeButtonLabel' );

		return array(
			'congregationName'  => self::require_string_length( $raw['congregationName'] ?? null, 2, 120, 'sourceSite.congregationName' ),
			'timezone'          => $raw['timezone'],
			'midweekMeetingDay' => $raw['midweekMeetingDay'],
			'weekendMeetingDay' => $raw['weekendMeetingDay'],
			'publicTalkLabel'   => self::require_string_length( $raw['publicTalkLabel'] ?? null, 1, 60, 'sourceSite.publicTalkLabel' ),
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
		foreach ( $raw as $key => $entry ) {
			$module = is_string( $key ) ? $key : ( $entry['module'] ?? null );
			$count  = is_string( $key ) ? $entry : ( $entry['count'] ?? null );
			if ( ! is_int( $count ) || $count < 0 ) {
				throw new \RuntimeException( sprintf( 'deferredModules[%s].count must be a non-negative integer.', self::printable_key( $key ) ) );
			}
			$normalized[] = array(
				'module' => self::require_string_length( $module, 1, 80, sprintf( 'deferredModules[%s].module', self::printable_key( $key ) ) ),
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
			throw new \RuntimeException( sprintf( 'Migration envelope %s must be canonical unpadded base64url.', $field ) );
		}
		$padded = $value . str_repeat( '=', ( 4 - ( strlen( $value ) % 4 ) ) % 4 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary envelope decoding.
		$raw = base64_decode( strtr( $padded, '-_', '+/' ), true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical round-trip check.
		if ( false === $raw || rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ) !== $value ) {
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
			throw new \RuntimeException( sprintf( '%s must match /^[A-Za-z0-9_-]{8,64}$/.', $field ) );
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
			throw new \RuntimeException( sprintf( '%s must be a string.', $field ) );
		}
		$trimmed = trim( $value );
		$len     = mb_strlen( $trimmed );
		if ( $len < $min || $len > $max ) {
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
			throw new \RuntimeException( sprintf( '%s must be a string or null.', $field ) );
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			return null;
		}
		if ( mb_strlen( $trimmed ) > $max ) {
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
			throw new \RuntimeException( sprintf( '%s must be a valid YYYY-MM-DD date.', $field ) );
		}
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $dt instanceof \DateTimeImmutable || $dt->format( 'Y-m-d' ) !== $value ) {
			throw new \RuntimeException( sprintf( '%s is not a real calendar date.', $field ) );
		}
		return $value;
	}

	/**
	 * Validate a timestamp string and normalize to MySQL UTC datetime.
	 *
	 * @param mixed  $value Candidate timestamp string.
	 * @param string $field Field name for errors.
	 * @throws \RuntimeException When invalid.
	 */
	private static function require_timestamp_mysql( mixed $value, string $field ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A\s*\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value ) ) {
			throw new \RuntimeException( sprintf( '%s must be a valid ISO-8601 or MySQL timestamp string.', $field ) );
		}
		$trimmed = trim( $value );
		try {
			$dt = new \DateTimeImmutable( $trimmed, new \DateTimeZone( 'UTC' ) );
			return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable ) {
			throw new \RuntimeException( sprintf( '%s is not a valid timestamp.', $field ) );
		}
	}
}
