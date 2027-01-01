<?php
/**
 * Encrypted migration bundle exporter (clm-migration-v1).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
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

	/**
	 * Encrypt a decoded MigrationBundleV1 array into the outer JSON envelope.
	 *
	 * @param array<string,mixed> $bundle       Inner payload matching MigrationBundleV1.
	 * @param string              $transfer_key Raw 32-byte transfer key binary string.
	 * @return array{format:string,alg:string,kdf:string,salt:string,iv:string,tag:string,ct:string}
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
	 */
	public static function build_bundle(): array {
		global $wpdb;

		$participants_table = Tables::name( 'participants' );
		$groups_table       = Tables::name( 'groups' );
		$devices_table      = Tables::name( 'mobile_devices' );

		$group_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, label FROM %i WHERE deleted_at IS NULL AND setup_placeholder = 0',
				$groups_table
			),
			ARRAY_A
		);
		if ( '' !== (string) $wpdb->last_error || ! is_array( $group_rows ) ) {
			throw new \RuntimeException( 'Could not read congregation groups for migration export.' );
		}
		$group_map = array();
		foreach ( $group_rows as $row ) {
			$group_map[ (int) ( $row['id'] ?? 0 ) ] = (string) ( $row['label'] ?? '' );
		}

		$participant_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, first_name, last_name, group_id, active FROM %i ORDER BY id ASC LIMIT 2000',
				$participants_table
			),
			ARRAY_A
		);
		if ( '' !== (string) $wpdb->last_error || ! is_array( $participant_rows ) ) {
			throw new \RuntimeException( 'Could not read participants for migration export.' );
		}
		$participants = array();
		foreach ( $participant_rows as $row ) {
			$pid    = (string) ( $row['id'] ?? '' );
			$name   = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
			$gid    = (int) ( $row['group_id'] ?? 0 );
			$active = 1 === (int) ( $row['active'] ?? 0 );
			if ( '' === $pid || '' === $name ) {
				continue;
			}
			$participants[] = array(
				'participantUid'           => $pid,
				'displayName'              => $name,
				'groupLabel'               => $group_map[ $gid ] ?? null,
				'roleKind'                 => 'publisher',
				'active'                   => $active,
				'privacyNoticeRevisionAck' => 0,
			);
		}

		$device_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, participant_id, mode, platform, device_name, app_version, public_key_der, scopes, access_token_hash, access_expires_at, refresh_token_hash, refresh_expires_at FROM %i WHERE revoked_at IS NULL LIMIT 2000',
				$devices_table
			),
			ARRAY_A
		);
		if ( '' !== (string) $wpdb->last_error || ! is_array( $device_rows ) ) {
			throw new \RuntimeException( 'Could not read mobile devices for migration export.' );
		}
		$devices = array();
		foreach ( $device_rows as $row ) {
			$uid = (string) ( $row['id'] ?? '' );
			if ( '' === $uid ) {
				continue;
			}
			$decoded_scopes = json_decode( (string) ( $row['scopes'] ?? '[]' ), true );
			$devices[]      = array(
				'deviceUid'        => $uid,
				'participantUid'   => (string) ( $row['participant_id'] ?? '' ),
				'mode'             => 'admin' === ( $row['mode'] ?? '' ) ? 'admin' : 'participant',
				'platform'         => 'web' === ( $row['platform'] ?? '' ) ? 'web' : 'android',
				'deviceName'       => (string) ( $row['device_name'] ?? 'Device' ),
				'appVersion'       => (string) ( $row['app_version'] ?? '0.0.0' ),
				'publicKeySpkiB64' => (string) ( $row['public_key_der'] ?? '' ),
				'scopes'           => is_array( $decoded_scopes ) ? array_values( $decoded_scopes ) : array(),
				'accessTokenHash'  => (string) ( $row['access_token_hash'] ?? '' ),
				'accessExpiresAt'  => (string) ( $row['access_expires_at'] ?? '' ),
				'refreshTokenHash' => (string) ( $row['refresh_token_hash'] ?? '' ),
				'refreshExpiresAt' => (string) ( $row['refresh_expires_at'] ?? '' ),
			);
		}

		$timezone = wp_timezone_string();
		return array(
			'schemaVersion' => 1,
			'exportedAt'    => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			'sourceSite'    => array(
				'congregationName'         => Congregation_Profile::congregation_name(),
				'timezone'                 => '' !== $timezone ? $timezone : 'Africa/Johannesburg',
				'midweekMeetingDay'        => 'thursday',
				'weekendMeetingDay'        => 'sunday',
				'publicTalkLabel'          => 'Public talk',
				'privacyNoticeEnabled'     => false,
				'privacyNoticeRevision'    => 1,
				'privacyNoticeText'        => null,
				'privacyNoticeButtonLabel' => 'I have read and understand',
			),
			'participants'    => $participants,
			'meetingWeeks'    => array(),
			'mobileDevices'   => $devices,
			'deferredModules' => array(),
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

		$transfer_key = random_bytes( 32 );
		$envelope     = self::seal_bundle( self::build_bundle(), $transfer_key );
		$encoded      = wp_json_encode( $envelope, JSON_PRETTY_PRINT );
		if ( ! is_string( $encoded ) || false === file_put_contents( $out_path, $encoded, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI-only export outside web root.
			\WP_CLI::error( 'Could not write encrypted migration bundle to ' . $out_path );
		}

		\WP_CLI::success( 'Encrypted clm-migration-v1 bundle written to ' . $out_path );
		\WP_CLI::line( 'One-time transfer key (hex, copy into /workspace/import and discard after): ' . bin2hex( $transfer_key ) );
	}

	/** URL-safe base64 encoding without padding. */
	private static function base64url_encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary envelope encoding.
	}
}
