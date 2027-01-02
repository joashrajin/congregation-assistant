<?php
/**
 * Encrypted migration bundle exporter (clm-migration-v1).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Privacy_Notice;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * Exports a congregation's data into an authenticated encrypted
 * `clm-migration-v1` envelope (`HKDF-SHA256` + `AES-256-GCM`) ready for
 * `/workspace/import` on Congregation Assistant Platform.
 *
 * Contract: congregation-assistant-platform/docs/MIGRATION-BUNDLE-V1.md.
 */
final class Migration_Export {
	public const FORMAT = 'clm-migration-v1';
	public const ALG    = 'A256GCM';
	public const KDF    = 'hkdf-sha256';
	public const INFO   = 'clm-migration-v1:bundle';
	public const AAD    = 'clm-migration-v1|A256GCM';

	public const MAX_PARTICIPANTS = 2000;
	public const MAX_WEEKS        = 500;
	public const MAX_PARTS        = 5000;
	public const MAX_DEVICES      = 500;

	/**
	 * Mapping from WordPress plugin table suffixes to platform deferredModules names.
	 *
	 * @var array<string,string>
	 */
	private const DEFERRED_MODULE_TABLES = array(
		'field_service_reports'              => 'field_service_reports',
		'meeting_attendance'                 => 'meeting_attendance',
		'announcements'                      => 'notices',
		'congregation_events'                => 'special_events',
		'public_talks'                       => 'public_talks',
		'territories'                        => 'territories',
		'field_service_meeting_arrangements' => 'field_service_arrangements',
		'service_overseer_group_visits'      => 'group_visits',
		'web_push_subscriptions'             => 'web_push_subscriptions',
		'shepherding_calls'                  => 'shepherding_calls_encrypted',
		'emergency_records'                  => 'emergency_records_encrypted',
	);

	/**
	 * Encrypt a decoded MigrationBundleV1 array into the outer JSON envelope.
	 *
	 * @param array<string,mixed> $bundle       Inner payload matching MigrationBundleV1.
	 * @param string              $transfer_key Raw 32-byte transfer key binary string.
	 * @return array{format:string,alg:string,kdf:string,salt:string,iv:string,tag:string,ct:string}
	 * @throws \InvalidArgumentException When the transfer key is not 32 raw bytes.
	 * @throws \RuntimeException         When JSON encoding or AES-256-GCM encryption fails.
	 */
	public static function seal_bundle( array $bundle, string $transfer_key ): array {
		if ( 32 !== strlen( $transfer_key ) ) {
			throw new \InvalidArgumentException( 'Transfer key must be exactly 32 raw bytes.' );
		}
		$plaintext = wp_json_encode( $bundle );
		if ( ! is_string( $plaintext ) || '' === $plaintext ) {
			throw new \RuntimeException( 'Could not encode migration bundle JSON.' );
		}

		$salt   = random_bytes( 16 );
		$iv     = random_bytes( 12 );
		$subkey = hash_hkdf( 'sha256', $transfer_key, 32, self::INFO, $salt );
		$tag    = '';
		$ct     = openssl_encrypt( $plaintext, 'aes-256-gcm', $subkey, OPENSSL_RAW_DATA, $iv, $tag, self::AAD, 16 );
		if ( false === $ct || 16 !== strlen( $tag ) ) {
			throw new \RuntimeException( 'AES-256-GCM encryption failed.' );
		}

		return array(
			'format' => self::FORMAT,
			'alg'    => self::ALG,
			'kdf'    => self::KDF,
			'salt'   => self::base64url_encode( $salt ),
			'iv'     => self::base64url_encode( $iv ),
			'tag'    => self::base64url_encode( $tag ),
			'ct'     => self::base64url_encode( $ct ),
		);
	}

	/**
	 * Build a MigrationBundleV1 payload from the live WordPress database.
	 *
	 * Never exports WordPress passwords, raw pairing codes, raw access/refresh
	 * tokens, nonces, or unused pairing grants.
	 *
	 * @return array<string,mixed>
	 * @throws \RuntimeException When required congregation tables cannot be read safely.
	 */
	public static function build_bundle(): array {
		global $wpdb;

		$participants_table = Tables::name( 'participants' );
		$groups_table       = Tables::name( 'groups' );
		$devices_table      = Tables::name( 'mobile_devices' );

		$source_site = self::load_source_site();

		// Groups.
		Db::clear_error();
		$group_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, label FROM %i WHERE deleted_at IS NULL AND setup_placeholder = 0',
				$groups_table
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $group_rows ) ) {
			throw new \RuntimeException( 'Could not read congregation groups for migration export.' );
		}
		$group_map = array();
		foreach ( $group_rows as $row ) {
			$gid   = (int) ( $row['id'] ?? 0 );
			$label = trim( (string) ( $row['label'] ?? '' ) );
			if ( $gid > 0 && '' !== $label ) {
				$group_map[ $gid ] = mb_substr( $label, 0, 60 );
			}
		}

		// User links, overseer scopes, and privacy notice acknowledgements for real participant metadata.
		$user_link_map     = self::load_user_links();
		$overseer_user_ids = self::load_overseer_user_ids();
		$privacy_acks      = self::load_privacy_notice_acks();

		// Participants.
		Db::clear_error();
		$participant_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, first_name, last_name, gender, group_id, active, is_elder, is_ministerial_servant FROM %i ORDER BY id ASC LIMIT %d',
				$participants_table,
				self::MAX_PARTICIPANTS
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $participant_rows ) ) {
			throw new \RuntimeException( 'Could not read participants for migration export.' );
		}

		$participants         = array();
		$participant_uid_map  = array();
		$participant_role_map = array();
		$seen_participant     = array();
		foreach ( $participant_rows as $row ) {
			$raw_id = trim( (string) ( $row['id'] ?? '' ) );
			$name   = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
			$name   = mb_substr( $name, 0, 120 );
			if ( '' === $raw_id || mb_strlen( $name ) < 2 ) {
				continue;
			}
			$uid = self::normalize_uid( $raw_id, 'p' );
			if ( isset( $seen_participant[ strtolower( $uid ) ] ) ) {
				continue;
			}
			$seen_participant[ strtolower( $uid ) ] = true;
			$participant_uid_map[ $raw_id ]         = $uid;

			$gid                             = (int) ( $row['group_id'] ?? 0 );
			$active                          = 1 === (int) ( $row['active'] ?? 0 );
			$wp_user_id                      = $user_link_map[ $raw_id ] ?? 0;
			$role_kind                       = self::resolve_role_kind( $row, $wp_user_id, $overseer_user_ids );
			$participant_role_map[ $raw_id ] = $role_kind;
			$ack_rev                         = $privacy_acks[ $raw_id ] ?? 0;

			$participant = array(
				'participantUid'           => $uid,
				'displayName'              => $name,
				'groupLabel'               => $group_map[ $gid ] ?? null,
				'roleKind'                 => $role_kind,
				'active'                   => $active,
				'privacyNoticeRevisionAck' => max( 0, min( Privacy_Notice::REVISION_MAX, $ack_rev ) ),
			);
			// Not part of clm-migration-v1. The platform reads only the fields it
			// knows, and Migration_Import must never have to guess this one.
			if ( in_array( $row['gender'] ?? null, array( 'M', 'F' ), true ) ) {
				$participant['gender'] = $row['gender'];
			}
			$participants[] = $participant;
			if ( count( $participants ) >= self::MAX_PARTICIPANTS ) {
				break;
			}
		}

		// Meeting weeks & parts (with assignments).
		list( $meeting_weeks, $meeting_parts ) = self::load_meeting_schedule(
			$source_site['midweekMeetingDay'],
			$source_site['weekendMeetingDay'],
			$participant_uid_map
		);

		// Mobile devices (active, linked to an exported participant, capped at MAX_DEVICES = 500).
		Db::clear_error();
		$device_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, participant_id, mode, platform, device_name, app_version, public_key_der, scopes, access_token_hash, access_expires_at, refresh_token_hash, refresh_expires_at, inbox_check_token, last_seen_at FROM %i WHERE revoked_at IS NULL AND participant_id IS NOT NULL AND participant_id != '' ORDER BY id ASC LIMIT %d",
				$devices_table,
				self::MAX_DEVICES
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $device_rows ) ) {
			throw new \RuntimeException( 'Could not read mobile devices for migration export.' );
		}

		$devices     = array();
		$seen_device = array();
		foreach ( $device_rows as $row ) {
			$raw_device_id      = trim( (string) ( $row['id'] ?? '' ) );
			$raw_participant_id = trim( (string) ( $row['participant_id'] ?? '' ) );
			if ( '' === $raw_device_id || '' === $raw_participant_id || ! isset( $participant_uid_map[ $raw_participant_id ] ) ) {
				continue;
			}
			$device_uid = self::normalize_uid( $raw_device_id, 'd' );
			if ( isset( $seen_device[ strtolower( $device_uid ) ] ) ) {
				continue;
			}

			$access_hash  = strtolower( trim( (string) ( $row['access_token_hash'] ?? '' ) ) );
			$refresh_hash = strtolower( trim( (string) ( $row['refresh_token_hash'] ?? '' ) ) );
			if ( 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $access_hash ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $refresh_hash ) ) {
				continue;
			}

			$public_key = trim( (string) ( $row['public_key_der'] ?? '' ) );
			if ( '' === $public_key ) {
				continue;
			}

			$mode         = 'admin' === ( $row['mode'] ?? '' ) ? 'admin' : 'participant';
			$platform     = 'web' === ( $row['platform'] ?? '' ) ? 'web' : 'android';
			$allowed_plan = self::default_plan_for_participant( $participant_role_map[ $raw_participant_id ] ?? 'publisher', $platform );
			if ( $mode !== $allowed_plan['mode'] ) {
				continue;
			}

			$inbox_raw  = strtolower( trim( (string) ( $row['inbox_check_token'] ?? '' ) ) );
			$inbox_hash = 1 === preg_match( '/\A[0-9a-f]{64}\z/', $inbox_raw ) ? $inbox_raw : null;

			$last_seen_raw = trim( (string) ( $row['last_seen_at'] ?? '' ) );
			$last_seen_at  = '' !== $last_seen_raw ? self::format_timestamp_iso( $last_seen_raw ) : null;

			$decoded_scopes = json_decode( (string) ( $row['scopes'] ?? '[]' ), true );
			$scopes         = array();
			if ( is_array( $decoded_scopes ) ) {
				foreach ( $decoded_scopes as $scope ) {
					if (
						is_string( $scope )
						&& 1 === preg_match( '/\A[a-z0-9-]+:[a-z0-9-]+\z/', $scope )
						&& in_array( $scope, $allowed_plan['scopes'], true )
						&& ! in_array( $scope, $scopes, true )
					) {
						$scopes[] = $scope;
					}
				}
			}
			if ( array() === $scopes ) {
				continue;
			}

			$access_expires_at  = self::format_timestamp_iso( (string) ( $row['access_expires_at'] ?? '' ) ) ?? '';
			$refresh_expires_at = self::format_timestamp_iso( (string) ( $row['refresh_expires_at'] ?? '' ) ) ?? '';

			$seen_device[ strtolower( $device_uid ) ] = true;
			$device_name                              = trim( (string) ( $row['device_name'] ?? '' ) );
			$app_version                              = trim( (string) ( $row['app_version'] ?? '' ) );

			$devices[] = array(
				'deviceUid'             => $device_uid,
				'participantUid'        => $participant_uid_map[ $raw_participant_id ],
				'mode'                  => $mode,
				'platform'              => $platform,
				'deviceName'            => mb_substr( '' !== $device_name ? $device_name : 'Device', 0, 120 ),
				'appVersion'            => mb_substr( '' !== $app_version ? $app_version : '0.0.0', 0, 40 ),
				'publicKeySpkiB64'      => $public_key,
				'scopes'                => $scopes,
				'accessTokenHash'       => $access_hash,
				'accessExpiresAt'       => $access_expires_at,
				'refreshTokenHash'      => $refresh_hash,
				'refreshExpiresAt'      => $refresh_expires_at,
				'inboxVersionTokenHash' => $inbox_hash,
				'lastSeenAt'            => $last_seen_at,
			);
			if ( count( $devices ) >= self::MAX_DEVICES ) {
				break;
			}
		}

		$deferred_modules = self::load_deferred_modules();

		return array(
			'schemaVersion'   => 1,
			'exportedAt'      => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			'sourceSite'      => $source_site,
			'participants'    => $participants,
			'meetingWeeks'    => $meeting_weeks,
			'meetingParts'    => $meeting_parts,
			'mobileDevices'   => $devices,
			'deferredModules' => $deferred_modules,
		);
	}

	/**
	 * Authenticate the operator, validate the target path, write an exclusively
	 * created 0600 encrypted bundle, and record an audit event without secrets.
	 *
	 * @param string      $out_path     Absolute destination path outside web roots.
	 * @param string|null $transfer_key Optional raw 32-byte key (generated when null).
	 * @return array{path:string,transferKeyHex:string,auditId:int,counts:array{participants:int,meetingWeeks:int,meetingParts:int,mobileDevices:int,deferredModules:int}}
	 * @throws \InvalidArgumentException When an explicit transfer key is invalid.
	 * @throws \RuntimeException         When authorization, path validation, file write, or audit logging fails.
	 */
	public static function export_to_file( string $out_path, ?string $transfer_key = null ): array {
		self::require_operator();
		$path = self::validate_output_path( $out_path );

		$key = $transfer_key ?? random_bytes( 32 );
		if ( 32 !== strlen( $key ) ) {
			throw new \InvalidArgumentException( 'Transfer key must be exactly 32 raw bytes.' );
		}

		$bundle   = self::build_bundle();
		$envelope = self::seal_bundle( $bundle, $key );
		$encoded  = wp_json_encode( $envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $encoded ) || '' === $encoded ) {
			throw new \RuntimeException( 'Could not encode encrypted migration envelope JSON.' );
		}

		$identity = self::write_private_export( $path, $encoded );

		$counts = array(
			'participants'    => count( is_array( $bundle['participants'] ?? null ) ? $bundle['participants'] : array() ),
			'meetingWeeks'    => count( is_array( $bundle['meetingWeeks'] ?? null ) ? $bundle['meetingWeeks'] : array() ),
			'meetingParts'    => count( is_array( $bundle['meetingParts'] ?? null ) ? $bundle['meetingParts'] : array() ),
			'mobileDevices'   => count( is_array( $bundle['mobileDevices'] ?? null ) ? $bundle['mobileDevices'] : array() ),
			'deferredModules' => count( is_array( $bundle['deferredModules'] ?? null ) ? $bundle['deferredModules'] : array() ),
		);

		$record_count = $counts['participants'] + $counts['meetingWeeks'] + $counts['meetingParts'] + $counts['mobileDevices'];
		try {
			$audit_id = Audit::log(
				'migration.export',
				'migration',
				self::FORMAT,
				null,
				'success',
				array(
					'format'       => self::FORMAT,
					'kind'         => 'full',
					'record_count' => $record_count,
					'byte_size'    => strlen( $encoded ),
				)
			);
		} catch ( \Throwable $error ) {
			$removed = self::remove_private_export( $path, $identity );
			throw new \RuntimeException(
				$removed
					? 'The export was removed because its required audit event could not be written.'
					: 'The audit event failed and the export could not be removed automatically; securely delete the reported output path.',
				0,
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception passed for internal diagnostics only, not HTML output.
				$error
			);
		}
		if ( false === $audit_id ) {
			$removed = self::remove_private_export( $path, $identity );
			throw new \RuntimeException(
				$removed
					? 'The export was removed because its required audit event could not be written.'
					: 'The audit event failed and the export could not be removed automatically; securely delete the reported output path.'
			);
		}

		return array(
			'path'           => $path,
			'transferKeyHex' => bin2hex( $key ),
			'auditId'        => $audit_id,
			'counts'         => $counts,
		);
	}

	/**
	 * WP-CLI handler for `wp clm export-migration --out=<file>`.
	 *
	 * @param array<int,string>   $args       Unused positional args.
	 * @param array<string,mixed> $assoc_args Named options (`out`).
	 * @when after_wp_load
	 */
	public static function export_command( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		$out_path = isset( $assoc_args['out'] ) && is_string( $assoc_args['out'] ) ? trim( $assoc_args['out'] ) : '';
		if ( '' === $out_path ) {
			\WP_CLI::error( 'Provide --out=/path/outside/webroot/congregation.clm-migration.enc' );
		}

		try {
			$result = self::export_to_file( $out_path );
		} catch ( \Throwable $error ) {
			\WP_CLI::error( $error->getMessage() );
		}

		\WP_CLI::success( 'Encrypted clm-migration-v1 bundle written to ' . $result['path'] );
		\WP_CLI::line( 'One-time transfer key (hex, copy into /workspace/import and discard after): ' . $result['transferKeyHex'] );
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
	 * Validate an export target path: absolute, non-symlink, non-existing,
	 * outside known web roots, and inside CLM_PRIVATE_MIGRATION_DIR when set.
	 *
	 * @param string $input Candidate output path.
	 * @return string Canonical validated destination path.
	 * @throws \RuntimeException When the destination violates any safeguard.
	 */
	public static function validate_output_path( string $input ): string {
		$raw = trim( $input );
		if ( '' === $raw || 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
			throw new \RuntimeException( 'Output path is required and must not contain control characters.' );
		}
		$normalized = self::normalize_path( $raw );
		if ( ! str_starts_with( $normalized, '/' ) ) {
			throw new \RuntimeException( 'Output path must be an absolute path outside web roots.' );
		}
		if ( str_contains( $raw, '\\' ) ) {
			throw new \RuntimeException( 'Output path must not contain backslashes.' );
		}
		if ( is_link( $raw ) ) {
			throw new \RuntimeException( 'Output path must not be a symlink.' );
		}
		$filename = basename( $normalized );
		if ( '' === $filename || '.' === $filename || '..' === $filename ) {
			throw new \RuntimeException( 'Output path must specify a regular filename.' );
		}
		foreach ( explode( '/', $normalized ) as $segment ) {
			if ( '..' === $segment ) {
				throw new \RuntimeException( 'Output path must not contain parent-directory traversal segments.' );
			}
		}

		$parent_dir = dirname( $normalized );
		if ( is_link( $parent_dir ) ) {
			throw new \RuntimeException( 'Output directory must not be a symlink.' );
		}
		$real_parent = realpath( $parent_dir );
		if ( ! is_string( $real_parent ) || ! is_dir( $real_parent ) ) {
			throw new \RuntimeException( 'Output directory does not exist.' );
		}
		$real_parent = rtrim( self::normalize_path( $real_parent ), '/' );
		$path        = ( '' === $real_parent ? '' : $real_parent ) . DIRECTORY_SEPARATOR . $filename;

		if ( file_exists( $path ) || is_link( $path ) ) {
			throw new \RuntimeException( 'Output file already exists or is a symlink; existing files are never overwritten.' );
		}

		self::assert_outside_known_web_roots( $path );

		if ( defined( 'CLM_PRIVATE_MIGRATION_DIR' ) && is_string( CLM_PRIVATE_MIGRATION_DIR ) && '' !== trim( CLM_PRIVATE_MIGRATION_DIR ) ) {
			$private_dir = self::validate_private_directory( CLM_PRIVATE_MIGRATION_DIR );
			self::assert_outside_known_web_roots( $private_dir );
			$private_norm = rtrim( self::normalize_path( $private_dir ), '/' );
			if ( $real_parent !== $private_norm && ! str_starts_with( $real_parent . '/', $private_norm . '/' ) ) {
				throw new \RuntimeException( 'Output path must reside inside CLM_PRIVATE_MIGRATION_DIR.' );
			}
		}

		return $path;
	}

	/**
	 * Validate POSIX ownership, mode, and ancestor replacement resistance.
	 *
	 * @param string $input Configured directory path.
	 * @return string Canonical trusted directory path.
	 * @throws \RuntimeException When directory guarantees are unavailable.
	 */
	private static function validate_private_directory( string $input ): string {
		$normalized = self::normalize_path( trim( $input ) );
		if ( ! str_starts_with( $normalized, '/' ) ) {
			throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR must be an absolute POSIX path.' );
		}
		if ( is_link( $input ) || ! function_exists( 'posix_geteuid' ) ) {
			throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR requires a non-symlink POSIX directory with ownership checks.' );
		}
		$directory = realpath( $input );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Local POSIX check required.
		if ( ! is_string( $directory ) || ! is_dir( $directory ) || ! is_writable( $directory ) ) {
			throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR must already exist and be writable.' );
		}

		$effective_user = posix_geteuid();
		$current        = $directory;
		$leaf           = true;
		while ( true ) {
			clearstatcache( true, $current );
			$stat = lstat( $current );
			if ( ! is_array( $stat ) || is_link( $current ) || 0040000 !== ( (int) $stat['mode'] & 0170000 ) ) {
				throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR has an unsafe path component.' );
			}
			$owner = (int) $stat['uid'];
			$mode  = (int) $stat['mode'];
			if ( ( $leaf && $owner !== $effective_user ) || ( ! $leaf && $owner !== $effective_user && 0 !== $owner ) ) {
				throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR or an ancestor has an untrusted owner.' );
			}
			if ( $leaf && 0700 !== ( $mode & 0777 ) ) {
				throw new \RuntimeException( 'CLM_PRIVATE_MIGRATION_DIR must have mode 0700.' );
			}
			if ( ! $leaf && 0 !== ( $mode & 0022 ) && 0 === ( $mode & 01000 ) ) {
				throw new \RuntimeException( 'An ancestor of CLM_PRIVATE_MIGRATION_DIR is replaceable by another system user.' );
			}
			$parent = dirname( $current );
			if ( $parent === $current ) {
				break;
			}
			$current = $parent;
			$leaf    = false;
		}
		return $directory;
	}

	/**
	 * Reject paths located inside known served web roots.
	 *
	 * @param string $path Canonical candidate path.
	 * @throws \RuntimeException When the path falls within a web root.
	 */
	public static function assert_outside_known_web_roots( string $path ): void {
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
	public static function normalize_path( string $path ): string {
		if ( function_exists( 'wp_normalize_path' ) ) {
			return wp_normalize_path( $path );
		}
		return (string) preg_replace( '#/{2,}#', '/', str_replace( '\\', '/', $path ) );
	}

	/**
	 * Exclusively create an owner-only (0600) non-symlink regular export file.
	 *
	 * @param string $path Validated output path.
	 * @return resource Exclusive output handle.
	 * @throws \RuntimeException When creation or safety checks fail.
	 */
	private static function open_private_export( string $path ) {
		$previous_umask = umask( 0077 );
		$handle         = false;
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive creation prevents overwrites and symlink races.
			$handle = @fopen( $path, 'xb' );
		} finally {
			umask( $previous_umask );
		}
		if ( ! is_resource( $handle ) ) {
			throw new \RuntimeException( 'The output file already exists or cannot be created safely.' );
		}

		clearstatcache( true, $path );
		$path_stat   = lstat( $path );
		$handle_stat = fstat( $handle );
		$identity    = is_array( $handle_stat )
			? array(
				'dev' => (int) $handle_stat['dev'],
				'ino' => (int) $handle_stat['ino'],
			)
			: null;
		$valid       = is_array( $path_stat )
			&& is_array( $handle_stat )
			&& is_array( $identity )
			&& ! is_link( $path )
			&& 0100000 === ( (int) $handle_stat['mode'] & 0170000 )
			&& 0600 === ( (int) $handle_stat['mode'] & 0777 )
			&& 1 === (int) $handle_stat['nlink']
			&& (int) $handle_stat['dev'] === (int) $path_stat['dev']
			&& (int) $handle_stat['ino'] === (int) $path_stat['ino']
			&& function_exists( 'posix_geteuid' )
			&& posix_geteuid() === (int) $handle_stat['uid'];
		if ( ! $valid ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing failed exclusive handle.
			fclose( $handle );
			$removed = false;
			if ( is_array( $identity ) ) {
				$removed = self::remove_private_export( $path, $identity );
			}
			throw new \RuntimeException(
				$removed
					? 'The output file failed its ownership, mode, or regular-file safety check and was removed.'
					: 'The output file failed its safety check and could not be removed by verified inode.'
			);
		}
		return $handle;
	}

	/**
	 * Write a new owner-only file and remove it again when that fails halfway.
	 *
	 * @param string $path     Path from validate_output_path().
	 * @param string $contents What the file holds.
	 * @return array{dev:int,ino:int} Identity of the written file.
	 * @throws \RuntimeException When the file cannot be created or written.
	 */
	public static function write_private_export( string $path, string $contents ): array {
		$handle   = self::open_private_export( $path );
		$identity = self::export_identity( $handle );
		try {
			$total   = strlen( $contents );
			$written = 0;
			while ( $written < $total ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Exclusive local handle outside web roots.
				$chunk = fwrite( $handle, substr( $contents, $written ) );
				if ( false === $chunk || 0 === $chunk ) {
					throw new \RuntimeException( 'Could not write the output file.' );
				}
				$written += $chunk;
			}
			if ( ! fflush( $handle ) ) {
				throw new \RuntimeException( 'Could not flush the output file.' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Exclusive local handle outside web roots.
			if ( ! fclose( $handle ) ) {
				throw new \RuntimeException( 'Could not close the output file safely.' );
			}
		} catch ( \Throwable $error ) {
			if ( is_resource( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Cleanup of failed exclusive handle.
				fclose( $handle );
			}
			$removed = self::remove_private_export( $path, $identity );
			$prefix  = $removed
				? 'Export stopped safely and its partial file was removed: '
				: 'Export stopped, but its partial file could not be removed; delete it securely: ';
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal CLI diagnostic text, not HTML output.
			throw new \RuntimeException( $prefix . $error->getMessage(), 0, $error );
		}
		return $identity;
	}

	/**
	 * Capture the stable device and inode identity of an open private export.
	 *
	 * @param resource $handle Open export handle.
	 * @return array{dev:int,ino:int}
	 * @throws \RuntimeException When the handle cannot be inspected.
	 */
	private static function export_identity( $handle ): array {
		$stat = fstat( $handle );
		if ( ! is_array( $stat ) ) {
			throw new \RuntimeException( 'The private export identity could not be read.' );
		}
		return array(
			'dev' => (int) $stat['dev'],
			'ino' => (int) $stat['ino'],
		);
	}

	/**
	 * Remove a private export matching the verified device and inode identity.
	 *
	 * @param string                 $path     Private export path.
	 * @param array{dev:int,ino:int} $identity Expected device and inode.
	 * @return bool Whether the file is absent after the attempt.
	 */
	private static function remove_private_export( string $path, array $identity ): bool {
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return true;
		}
		clearstatcache( true, $path );
		$stat = lstat( $path );
		if ( ! is_array( $stat )
			|| is_link( $path )
			|| 0100000 !== ( (int) $stat['mode'] & 0170000 )
			|| 1 !== (int) $stat['nlink']
			|| $identity['dev'] !== (int) $stat['dev']
			|| $identity['ino'] !== (int) $stat['ino']
		) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup of exclusively created local export.
		if ( ! unlink( $path ) ) {
			return false;
		}
		clearstatcache( true, $path );
		return ! file_exists( $path ) && ! is_link( $path );
	}

	/**
	 * Load real sourceSite metadata from Congregation_Profile and Privacy_Notice settings.
	 *
	 * @return array{congregationName:string,timezone:string,midweekMeetingDay:string,weekendMeetingDay:string,publicTalkLabel:string,privacyNoticeEnabled:bool,privacyNoticeRevision:int,privacyNoticeText:?string,privacyNoticeButtonLabel:string}
	 */
	private static function load_source_site(): array {
		$profile = Congregation_Profile::values();
		$name    = trim( Congregation_Profile::congregation_name() );
		$name    = mb_substr( $name, 0, 120 );
		if ( mb_strlen( $name ) < 2 ) {
			$name = 'Congregation';
		}

		$tz_raw   = trim( wp_timezone_string() );
		$timezone = 1 === preg_match( '/^(UTC|[A-Za-z_]+\/[A-Za-z0-9_+-]+(\/[A-Za-z0-9_+-]+)?)$/', $tz_raw )
			? $tz_raw
			: 'UTC';

		$midweek_raw = strtolower( (string) ( $profile['midweekMeetingDay'] ?? 'thursday' ) );
		$midweek_day = in_array( $midweek_raw, array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday' ), true )
			? $midweek_raw
			: 'thursday';

		$weekend_raw = strtolower( (string) ( $profile['weekendMeetingDay'] ?? 'sunday' ) );
		$weekend_day = in_array( $weekend_raw, array( 'saturday', 'sunday' ), true )
			? $weekend_raw
			: 'sunday';

		$talk_label = trim( (string) apply_filters( 'clm_migration_public_talk_label', 'Public talk' ) );
		$talk_label = '' !== $talk_label ? mb_substr( $talk_label, 0, 60 ) : 'Public talk';

		$privacy = self::load_privacy_notice_setting();

		return array(
			'congregationName'         => $name,
			'timezone'                 => $timezone,
			'midweekMeetingDay'        => $midweek_day,
			'weekendMeetingDay'        => $weekend_day,
			'publicTalkLabel'          => $talk_label,
			'privacyNoticeEnabled'     => $privacy['enabled'],
			'privacyNoticeRevision'    => $privacy['revision'],
			'privacyNoticeText'        => $privacy['text'],
			'privacyNoticeButtonLabel' => $privacy['buttonLabel'],
		);
	}

	/**
	 * Read the stored privacy notice directly from the settings table without requiring a browser session.
	 *
	 * @return array{enabled:bool,revision:int,text:?string,buttonLabel:string}
	 */
	private static function load_privacy_notice_setting(): array {
		global $wpdb;
		$defaults = array(
			'enabled'     => false,
			'revision'    => 1,
			'text'        => null,
			'buttonLabel' => Privacy_Notice::DEFAULT_BUTTON_LABEL,
		);
		$table    = Tables::name( 'settings' );
		if ( ! self::table_exists( $table ) ) {
			return $defaults;
		}
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT setting_value, is_encrypted FROM %i WHERE setting_key = %s LIMIT 1',
				$table,
				Privacy_Notice::SETTING_KEY
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
			return $defaults;
		}
		$value = json_decode( (string) ( $row['setting_value'] ?? '' ), true );
		if ( ! is_array( $value ) ) {
			return $defaults;
		}

		$raw_text     = is_string( $value['text'] ?? null ) ? trim( $value['text'] ) : '';
		$raw_button   = is_string( $value['buttonLabel'] ?? null ) ? trim( $value['buttonLabel'] ) : '';
		$raw_revision = is_int( $value['revision'] ?? null ) ? $value['revision'] : 1;

		return array(
			'enabled'     => true === ( $value['enabled'] ?? false ),
			'revision'    => max( 1, min( Privacy_Notice::REVISION_MAX, $raw_revision ) ),
			'text'        => '' !== $raw_text ? mb_substr( $raw_text, 0, Privacy_Notice::TEXT_MAX_LENGTH ) : null,
			'buttonLabel' => '' !== $raw_button ? mb_substr( $raw_button, 0, Privacy_Notice::BUTTON_LABEL_MAX_LENGTH ) : Privacy_Notice::DEFAULT_BUTTON_LABEL,
		);
	}

	/**
	 * Load participant_id => wp_user_id links when user_links exists.
	 *
	 * @return array<string,int>
	 */
	private static function load_user_links(): array {
		global $wpdb;
		$table = Tables::name( 'user_links' );
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT participant_id, wp_user_id FROM %i WHERE participant_id IS NOT NULL AND participant_id != ''",
				$table
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			return array();
		}
		$map = array();
		foreach ( $rows as $row ) {
			$pid = trim( (string) ( $row['participant_id'] ?? '' ) );
			$uid = (int) ( $row['wp_user_id'] ?? 0 );
			if ( '' !== $pid && $uid > 0 ) {
				$map[ $pid ] = $uid;
			}
		}
		return $map;
	}

	/**
	 * Load active wp_user_id values assigned to at least one overseer group.
	 *
	 * @return array<int,bool>
	 */
	private static function load_overseer_user_ids(): array {
		global $wpdb;
		$table = Tables::name( 'overseer_groups' );
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT user_id FROM %i WHERE revoked_at IS NULL',
				$table
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			return array();
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$uid = (int) ( $row['user_id'] ?? 0 );
			if ( $uid > 0 ) {
				$ids[ $uid ] = true;
			}
		}
		return $ids;
	}

	/**
	 * Load highest acknowledged privacy notice revision per participant.
	 *
	 * @return array<string,int>
	 */
	private static function load_privacy_notice_acks(): array {
		global $wpdb;
		$table = Tables::name( 'privacy_notice_reads' );
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id, MAX(revision) AS max_revision FROM %i GROUP BY participant_id',
				$table
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			return array();
		}
		$acks = array();
		foreach ( $rows as $row ) {
			$pid = trim( (string) ( $row['participant_id'] ?? '' ) );
			$rev = (int) ( $row['max_revision'] ?? 0 );
			if ( '' !== $pid && $rev > 0 ) {
				$acks[ $pid ] = $rev;
			}
		}
		return $acks;
	}

	/**
	 * Map a participant row and optional linked WP user to one of the six platform roles.
	 *
	 * @param array<string,mixed> $row               Participant row.
	 * @param int                 $wp_user_id        Linked WP user ID (0 if unlinked).
	 * @param array<int,bool>     $overseer_user_ids Active overseer_groups user IDs.
	 * @return 'publisher'|'group_overseer'|'ministerial_servant'|'elder'|'secretary'|'coordinator'
	 */
	private static function resolve_role_kind( array $row, int $wp_user_id, array $overseer_user_ids ): string {
		if ( $wp_user_id > 0 ) {
			$roles = array();
			if ( function_exists( 'get_userdata' ) ) {
				$user = get_userdata( $wp_user_id );
				if ( $user instanceof \WP_User ) {
					$roles = $user->roles;
				}
			}

			if ( in_array( Capabilities::ROLE_COORDINATOR, $roles, true )
				|| user_can( $wp_user_id, Capabilities::MANAGE_SECURITY )
				|| user_can( $wp_user_id, Capabilities::EXPORT_GROUP_DATA ) ) {
				return 'coordinator';
			}
			if ( in_array( Capabilities::ROLE_SECRETARY, $roles, true )
				|| user_can( $wp_user_id, Capabilities::MANAGE_GROUP_MEMBERS ) ) {
				return 'secretary';
			}
			if ( in_array( Capabilities::ROLE_GROUP_OVERSEER, $roles, true )
				|| in_array( Capabilities::ROLE_SERVICE_OVERSEER, $roles, true )
				|| isset( $overseer_user_ids[ $wp_user_id ] ) ) {
				return 'group_overseer';
			}
		}

		if ( 1 === (int) ( $row['is_elder'] ?? 0 ) ) {
			return 'elder';
		}
		if ( 1 === (int) ( $row['is_ministerial_servant'] ?? 0 ) ) {
			return 'ministerial_servant';
		}
		return 'publisher';
	}

	/**
	 * Load meeting weeks (up to 500) and meeting parts (up to 5000) with main-hall assignments.
	 *
	 * @param string               $midweek_day         Congregation midweek meeting day slug.
	 * @param string               $weekend_day         Congregation weekend meeting day slug.
	 * @param array<string,string> $participant_uid_map Raw participant ID => normalized UID map.
	 * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>}
	 */
	private static function load_meeting_schedule( string $midweek_day, string $weekend_day, array $participant_uid_map ): array {
		global $wpdb;

		$weeks_table = Tables::name( 'meeting_weeks' );
		if ( ! self::table_exists( $weeks_table ) ) {
			return array( array(), array() );
		}

		Db::clear_error();
		$week_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, week_date, bible_reading, month, year, row_version FROM %i ORDER BY year ASC, month ASC, week_date ASC, id ASC LIMIT %d',
				$weeks_table,
				self::MAX_WEEKS
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $week_rows ) ) {
			return array( array(), array() );
		}

		$meeting_weeks = array();
		$week_uid_map  = array();
		$seen_weeks    = array();
		foreach ( $week_rows as $row ) {
			$raw_id    = trim( (string) ( $row['id'] ?? '' ) );
			$week_date = trim( (string) ( $row['week_date'] ?? '' ) );
			$week_date = mb_substr( $week_date, 0, 60 );
			if ( '' === $raw_id || mb_strlen( $week_date ) < 2 ) {
				continue;
			}
			$week_uid = self::normalize_uid( $raw_id, 'w' );
			if ( isset( $seen_weeks[ strtolower( $week_uid ) ] ) ) {
				continue;
			}
			$seen_weeks[ strtolower( $week_uid ) ] = true;
			$week_uid_map[ $raw_id ]               = $week_uid;

			$year  = max( 1970, min( 2200, (int) ( $row['year'] ?? gmdate( 'Y' ) ) ) );
			$month = max( 1, min( 12, (int) ( $row['month'] ?? 1 ) ) );
			$dates = self::resolve_week_dates( $week_date, $year, $month, $midweek_day, $weekend_day );
			$bible = trim( (string) ( $row['bible_reading'] ?? '' ) );
			$rver  = max( 1, (int) ( $row['row_version'] ?? 1 ) );

			$meeting_weeks[] = array(
				'weekUid'       => $week_uid,
				'weekDate'      => $week_date,
				'bibleReading'  => '' !== $bible ? mb_substr( $bible, 0, 120 ) : null,
				'meetingDate'   => $dates['meeting'],
				'weekendDate'   => $dates['weekend'],
				'scheduleMonth' => sprintf( '%04d-%02d', $year, $month ),
				'cancelled'     => false,
				'circuitVisit'  => false,
				'rescheduled'   => false,
				'archived'      => false,
				'rowVersion'    => 'wp-v' . $rver . '-' . substr( hash( 'sha256', $raw_id ), 0, 8 ),
			);
			if ( count( $meeting_weeks ) >= self::MAX_WEEKS ) {
				break;
			}
		}

		$parts_table = Tables::name( 'meeting_parts' );
		if ( array() === $week_uid_map || ! self::table_exists( $parts_table ) ) {
			return array( $meeting_weeks, array() );
		}

		$assignment_map = self::load_main_assignments( $participant_uid_map );

		Db::clear_error();
		$part_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, meeting_week_id, section, part_number, title, duration, part_type, requires_assistant FROM %i ORDER BY meeting_week_id ASC, part_number ASC, id ASC LIMIT %d',
				$parts_table,
				self::MAX_PARTS
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $part_rows ) ) {
			return array( $meeting_weeks, array() );
		}

		$meeting_parts = array();
		$seen_parts    = array();
		foreach ( $part_rows as $row ) {
			$raw_part_id = trim( (string) ( $row['id'] ?? '' ) );
			$raw_week_id = trim( (string) ( $row['meeting_week_id'] ?? '' ) );
			$title       = mb_substr( trim( (string) ( $row['title'] ?? '' ) ), 0, 160 );
			if ( '' === $raw_part_id || '' === $title || ! isset( $week_uid_map[ $raw_week_id ] ) ) {
				continue;
			}
			$part_uid = self::normalize_uid( $raw_part_id, 'pt' );
			if ( isset( $seen_parts[ strtolower( $part_uid ) ] ) ) {
				continue;
			}
			$seen_parts[ strtolower( $part_uid ) ] = true;

			$section_raw = strtolower( trim( (string) ( $row['section'] ?? '' ) ) );
			$section     = in_array( $section_raw, array( 'treasures', 'ministry', 'living', 'weekend' ), true )
				? $section_raw
				: 'living';

			$duration_raw = $row['duration'] ?? null;
			$duration     = null;
			if ( null !== $duration_raw && '' !== $duration_raw && is_numeric( $duration_raw ) ) {
				$duration = max( 0, min( 300, (int) $duration_raw ) );
			}

			$part_type   = trim( (string) ( $row['part_type'] ?? '' ) );
			$assignments = $assignment_map[ $raw_part_id ] ?? array(
				'assigned'  => null,
				'assistant' => null,
			);

			$meeting_parts[] = array(
				'partUid'                 => $part_uid,
				'weekUid'                 => $week_uid_map[ $raw_week_id ],
				'section'                 => $section,
				'partNumber'              => max( 0, min( 500, (int) ( $row['part_number'] ?? 0 ) ) ),
				'title'                   => $title,
				'duration'                => $duration,
				'partType'                => '' !== $part_type ? mb_substr( $part_type, 0, 60 ) : 'standard',
				'requiresAssistant'       => 1 === (int) ( $row['requires_assistant'] ?? 0 ),
				'assignedParticipantUid'  => $assignments['assigned'],
				'assistantParticipantUid' => $assignments['assistant'],
			);
			if ( count( $meeting_parts ) >= self::MAX_PARTS ) {
				break;
			}
		}

		return array( $meeting_weeks, $meeting_parts );
	}

	/**
	 * Load main-hall meeting assignments indexed by raw meeting_part_id.
	 *
	 * @param array<string,string> $participant_uid_map Raw participant ID => normalized UID map.
	 * @return array<string,array{assigned:?string,assistant:?string}>
	 */
	private static function load_main_assignments( array $participant_uid_map ): array {
		global $wpdb;
		$table = Tables::name( 'assignments' );
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meeting_part_id, participant_id, role FROM %i WHERE classroom = 'main' OR classroom = '' ORDER BY id ASC LIMIT 10000",
				$table
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			return array();
		}
		$map = array();
		foreach ( $rows as $row ) {
			$part_id = trim( (string) ( $row['meeting_part_id'] ?? '' ) );
			$raw_pid = trim( (string) ( $row['participant_id'] ?? '' ) );
			$role    = strtolower( trim( (string) ( $row['role'] ?? '' ) ) );
			if ( '' === $part_id || '' === $raw_pid || ! isset( $participant_uid_map[ $raw_pid ] ) ) {
				continue;
			}
			if ( ! isset( $map[ $part_id ] ) ) {
				$map[ $part_id ] = array(
					'assigned'  => null,
					'assistant' => null,
				);
			}
			// The second name of a part: the student's assistant, or the reader of the Congregation Bible Study.
			if ( in_array( $role, array( 'assistant', 'reader' ), true ) ) {
				if ( null === $map[ $part_id ]['assistant'] ) {
					$map[ $part_id ]['assistant'] = $participant_uid_map[ $raw_pid ];
				}
			} elseif ( null === $map[ $part_id ]['assigned'] ) {
				$map[ $part_id ]['assigned'] = $participant_uid_map[ $raw_pid ];
			}
		}
		return $map;
	}

	/**
	 * Resolve meetingDate and weekendDate (YYYY-MM-DD) for a meeting week row.
	 *
	 * @param string $week_date   Raw week_date string from DB.
	 * @param int    $year        Schedule year.
	 * @param int    $month       Schedule month (1..12).
	 * @param string $midweek_day Midweek weekday slug.
	 * @param string $weekend_day Weekend weekday slug.
	 * @return array{meeting:string,weekend:string}
	 */
	private static function resolve_week_dates( string $week_date, int $year, int $month, string $midweek_day, string $weekend_day ): array {
		$resolved = Support_Digests::resolved_dates(
			array(
				'week_date' => $week_date,
				'year'      => $year,
				'month'     => $month,
			)
		);
		if ( null !== $resolved ) {
			return array(
				'meeting' => $resolved['meeting'],
				'weekend' => $resolved['weekend'],
			);
		}
		$anchor      = self::first_date_of_label( $week_date, $year, $month ) ?? new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new \DateTimeZone( 'UTC' ) );
		$monday      = $anchor->modify( sprintf( '-%d days', (int) $anchor->format( 'N' ) - 1 ) );
		$midweek_iso = Congregation_Profile::weekday_iso( $midweek_day );
		$weekend_iso = Congregation_Profile::weekday_iso( $weekend_day );

		return array(
			'meeting' => $monday->modify( sprintf( '+%d days', $midweek_iso - 1 ) )->format( 'Y-m-d' ),
			'weekend' => $monday->modify( sprintf( '+%d days', $weekend_iso - 1 ) )->format( 'Y-m-d' ),
		);
	}

	/**
	 * Read the first date of a week heading Support_Digests::resolved_dates() does
	 * not resolve, as "JANUARY 5" where the meeting is on another weekday now.
	 *
	 * @param string $label Heading, or an ISO date.
	 * @param int    $year  Stored year.
	 * @param int    $month Stored month (1..12).
	 */
	public static function first_date_of_label( string $label, int $year, int $month ): ?\DateTimeImmutable {
		$utc = new \DateTimeZone( 'UTC' );
		if ( 1 === preg_match( '/\A(\d{4}-\d{2}-\d{2})/', $label, $match ) ) {
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $match[1], $utc );
			return $date instanceof \DateTimeImmutable && $date->format( 'Y-m-d' ) === $match[1] ? $date : null;
		}
		if ( 1 !== preg_match( '/\A\s*([A-Z]{3,9})\s*(\d{1,2})\b/i', $label, $match ) ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!F j Y', $match[1] . ' ' . $match[2] . ' ' . $year, $utc );
		if ( ! $date instanceof \DateTimeImmutable || (int) $date->format( 'j' ) !== (int) $match[2] ) {
			return null;
		}
		// The stored year belongs to the stored month; the heading can be across New Year.
		$apart = (int) $date->format( 'n' ) - $month;
		return abs( $apart ) > 6 ? $date->modify( $apart > 0 ? '-1 year' : '+1 year' ) : $date;
	}

	/**
	 * Query honest row counts for unexported/excluded modules whose tables exist.
	 *
	 * @return list<array{module:string,count:int}>
	 */
	private static function load_deferred_modules(): array {
		global $wpdb;
		$deferred = array();
		foreach ( self::DEFERRED_MODULE_TABLES as $table_key => $module_name ) {
			$table = Tables::name( $table_key );
			if ( ! self::table_exists( $table ) ) {
				continue;
			}
			Db::clear_error();
			$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			if ( Db::has_error() || ! is_numeric( $count ) ) {
				continue;
			}
			$deferred[] = array(
				'module' => $module_name,
				'count'  => max( 0, (int) $count ),
			);
		}
		return $deferred;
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
	 * Ensure a UID satisfies the platform UID_PATTERN (/^[A-Za-z0-9_-]{8,64}$/).
	 *
	 * @param string $raw    Original database identifier.
	 * @param string $prefix Short alphanumeric prefix for deterministic fallback UIDs.
	 */
	private static function normalize_uid( string $raw, string $prefix = 'id' ): string {
		$trimmed = trim( $raw );
		if ( 1 === preg_match( '/\A[A-Za-z0-9_-]{8,64}\z/', $trimmed ) ) {
			return $trimmed;
		}
		return $prefix . '_' . substr( hash( 'sha256', $trimmed ), 0, 24 );
	}

	/**
	 * Return the platform-allowed device mode and scopes for a participant role and client type.
	 *
	 * Mirrors defaultPlanForParticipant() in congregation-assistant-platform/sp/lib/mobile-auth.ts.
	 *
	 * @param string $role_kind Exported participant roleKind.
	 * @param string $platform  Client platform ('android' or 'web').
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

	/**
	 * Format a MySQL or ISO timestamp string as UTC ISO-8601 when parseable.
	 *
	 * @param string $raw Timestamp string from DB.
	 */
	private static function format_timestamp_iso( string $raw ): ?string {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return null;
		}
		try {
			$dt = new \DateTimeImmutable( $trimmed, new \DateTimeZone( 'UTC' ) );
			return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s.000\Z' );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * URL-safe base64 encoding without padding.
	 *
	 * @param string $bytes Raw binary bytes to encode.
	 */
	private static function base64url_encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary envelope encoding.
	}
}
