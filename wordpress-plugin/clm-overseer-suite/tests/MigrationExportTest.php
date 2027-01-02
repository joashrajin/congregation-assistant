<?php
/**
 * Unit tests for Migration_Export (clm-migration-v1).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Tests;

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Migration_Export;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Unit tests for encrypted migration export safeguards, validation compliance, and data completeness. */
#[RunTestsInSeparateProcesses]
final class MigrationExportTest extends TestCase {
	/**
	 * Saved global state for restoration in tearDown.
	 *
	 * @var array<string,array{exists:bool,value:mixed}>
	 */
	private array $previous_globals = array();

	/**
	 * Temporary directory created for filesystem safeguard tests.
	 */
	private string $temp_dir = '';

	/**
	 * Global keys mutated by this test class.
	 *
	 * @var list<string>
	 */
	private const MUTATED_GLOBALS = array(
		'wpdb',
		'clm_test_current_user_id',
		'clm_test_users',
		'clm_test_user_can_overrides',
		'clm_test_congregation_profile',
		'clm_test_timezone',
		'clm_test_filters',
		'clm_test_options',
		'clm_test_now',
	);

	/**
	 * Saved $_SERVER['DOCUMENT_ROOT'] state.
	 *
	 * @var array{exists:bool,value:mixed}
	 */
	private array $previous_doc_root = array(
		'exists' => false,
		'value'  => null,
	);

	/** Save globals and initialize isolated test state. */
	protected function setUp(): void {
		parent::setUp();
		$this->previous_globals = array();
		foreach ( self::MUTATED_GLOBALS as $key ) {
			$this->previous_globals[ $key ] = array(
				'exists' => array_key_exists( $key, $GLOBALS ),
				'value'  => $GLOBALS[ $key ] ?? null,
			);
		}
		$this->previous_doc_root = array(
			'exists' => array_key_exists( 'DOCUMENT_ROOT', $_SERVER ),
			'value'  => $_SERVER['DOCUMENT_ROOT'] ?? null,
		);

		$this->temp_dir = sys_get_temp_dir() . '/clm-migration-export-test-' . bin2hex( random_bytes( 6 ) );
		if ( ! mkdir( $this->temp_dir, 0700, true ) && ! is_dir( $this->temp_dir ) ) {
			self::fail( 'Could not create temporary test directory.' );
		}

		$GLOBALS['clm_test_filters']              = array();
		$GLOBALS['clm_test_timezone']             = 'UTC';
		$GLOBALS['clm_test_now']                  = '2026-12-28 12:00:00';
		$GLOBALS['clm_test_current_user_id']      = 10;
		$GLOBALS['clm_test_users']                = array();
		$GLOBALS['clm_test_user_can_overrides']   = array();
		$GLOBALS['clm_test_congregation_profile'] = array(
			'congregationName'  => 'Riverside',
			'midweekMeetingDay' => 'wednesday',
			'weekendMeetingDay' => 'saturday',
		);
		$GLOBALS['clm_test_options']              = array(
			'clm_overseer_suite_site_uuid' => '123e4567-e89b-42d3-a456-426614174000',
		);
		$this->register_test_user( 10, array( Capabilities::MANAGE_SECURITY => true ), array( Capabilities::ROLE_COORDINATOR ) );
		$this->register_test_user( 11, array( Capabilities::MANAGE_GROUP_MEMBERS => true ), array( Capabilities::ROLE_SECRETARY ) );
		$this->register_test_user( 12, array( Capabilities::VIEW_GROUP_MEMBERS => true ), array( Capabilities::ROLE_GROUP_OVERSEER ) );
		$this->register_test_user( 13, array(), array() );
	}

	/** Restore globals and clean up temporary test directory. */
	protected function tearDown(): void {
		$this->remove_directory( $this->temp_dir );
		if ( $this->previous_doc_root['exists'] ) {
			$_SERVER['DOCUMENT_ROOT'] = $this->previous_doc_root['value'];
		} else {
			unset( $_SERVER['DOCUMENT_ROOT'] );
		}
		foreach ( $this->previous_globals as $key => $entry ) {
			if ( $entry['exists'] ) {
				$GLOBALS[ $key ] = $entry['value'];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$this->previous_globals = array();
		parent::tearDown();
	}

	/**
	 * Register a stub WP_User in $GLOBALS['clm_test_users'].
	 *
	 * @param int               $id    User ID.
	 * @param array<string,bool> $caps  Capability map.
	 * @param list<string>      $roles Role slugs.
	 */
	private function register_test_user( int $id, array $caps, array $roles ): void {
		$user          = new \WP_User( $id );
		$user->caps    = $caps;
		$user->allcaps = $caps;
		$user->roles   = $roles;

		$GLOBALS['clm_test_users'][ $id ] = $user;
	}

	/**
	 * Recursively remove a temporary test directory.
	 *
	 * @param string $dir Directory path.
	 */
	private function remove_directory( string $dir ): void {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$items = scandir( $dir );
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_link( $path ) || is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
				unlink( $path );
			} elseif ( is_dir( $path ) ) {
				$this->remove_directory( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
		rmdir( $dir );
	}

	/**
	 * Decode canonical unpadded base64url strictly matching platform validator rules.
	 *
	 * @param string $value Encoded base64url string.
	 */
	private function strict_base64url_decode( string $value ): string {
		self::assertDoesNotMatchRegularExpression( '/[=+\/]/', $value );
		$padded = $value . str_repeat( '=', ( 4 - ( strlen( $value ) % 4 ) ) % 4 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Crypto round-trip verification.
		$raw = base64_decode( strtr( $padded, '-_', '+/' ), true );
		self::assertIsString( $raw );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical round-trip check.
		$reencoded = rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
		self::assertSame( $value, $reencoded );
		return $raw;
	}

	/**
	 * Install a stub $wpdb fixture with configurable tables, rows, and audit behavior.
	 *
	 * @param array<string,mixed> $config Fixture configuration.
	 */
	private function install_stub_wpdb( array $config = array() ): object {
		$wpdb = new class( $config ) {
			public string $prefix = 'wp_';
			public string $options = 'wp_options';
			public string $last_error = '';
			public int $insert_id = 0;

			/** @var list<array{table:string,data:array<string,mixed>}> */
			public array $inserts = array();

			/** @var list<string> */
			public array $queries = array();

			/** @var array<string,mixed> */
			private array $config;

			/** @param array<string,mixed> $config Fixture configuration. */
			public function __construct( array $config ) {
				$this->config = $config;
			}

			/** Substitute %i, %s, and %d placeholders for query inspection. */
			public function prepare( string $query, mixed ...$args ): string {
				$index = 0;
				return (string) preg_replace_callback(
					'/%[isd]/',
					static function ( array $match ) use ( $args, &$index ): string {
						$val = $args[ $index++ ] ?? '';
						if ( '%d' === $match[0] ) {
							return (string) ( is_numeric( $val ) ? (int) $val : 0 );
						}
						if ( '%i' === $match[0] ) {
							return (string) ( is_scalar( $val ) ? $val : '' );
						}
						return "'" . (string) ( is_scalar( $val ) ? $val : '' ) . "'";
					},
					$query
				);
			}

			/** Record inserts and support simulated audit_log failure. */
			public function insert( string $table, array $data, array $format = array() ): int|false {
				unset( $format );
				$this->inserts[] = array(
					'table' => $table,
					'data'  => $data,
				);
				if ( true === ( $this->config['throw_audit_insert'] ?? false ) && str_ends_with( $table, 'audit_log' ) ) {
					throw new \RuntimeException( 'Simulated audit exception' );
				}
				if ( true === ( $this->config['fail_audit_insert'] ?? false ) && str_ends_with( $table, 'audit_log' ) ) {
					$this->last_error = 'Simulated audit failure';
					return false;
				}
				++$this->insert_id;
				return 1;
			}

			/** Handle SHOW TABLES LIKE and COUNT(*) queries. */
			public function get_var( string $query ): mixed {
				$this->queries[] = $query;
				if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $m ) ) {
					$tables = is_array( $this->config['existing_tables'] ?? null ) ? $this->config['existing_tables'] : array();
					return in_array( $m[1], $tables, true ) ? $m[1] : null;
				}
				if ( preg_match( '/SELECT COUNT\(\*\) FROM (\S+)/', $query, $m ) ) {
					$counts = is_array( $this->config['table_counts'] ?? null ) ? $this->config['table_counts'] : array();
					return $counts[ $m[1] ] ?? 0;
				}
				return null;
			}

			/** Handle single-row settings lookup for privacyNotice. */
			public function get_row( string $query, mixed $output = null ): ?array {
				unset( $output );
				$this->queries[] = $query;
				if ( str_contains( $query, 'privacyNotice' ) ) {
					$row = $this->config['privacy_notice_row'] ?? null;
					return is_array( $row ) ? $row : null;
				}
				return null;
			}

			/** Handle table SELECT queries. */
			public function get_results( string $query, mixed $output = null ): array {
				unset( $output );
				$this->queries[] = $query;
				$rows            = is_array( $this->config['rows'] ?? null ) ? $this->config['rows'] : array();
				foreach ( array(
					'groups',
					'user_links',
					'overseer_groups',
					'privacy_notice_reads',
					'participants',
					'meeting_weeks',
					'meeting_parts',
					'assignments',
					'mobile_devices',
				) as $key ) {
					if ( str_contains( $query, 'FROM wp_clm_' . $key . ' ' ) || str_ends_with( $query, 'FROM wp_clm_' . $key ) ) {
						$data = $rows[ $key ] ?? array();
						return is_array( $data ) ? $data : array();
					}
				}
				return array();
			}
		};

		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	/** Problem #8: seal_bundle produces canonical base64url envelope and decrypts cleanly with HKDF + AES-256-GCM AAD. */
	public function test_seal_bundle_round_trips_with_platform_crypto_contract(): void {
		$transfer_key = random_bytes( 32 );
		$bundle       = array(
			'schemaVersion' => 1,
			'exportedAt'    => '2026-12-28T12:00:00.000Z',
			'meetingParts'  => array(),
			'note'          => 'Riverside Kingdom Hall',
		);

		$envelope = Migration_Export::seal_bundle( $bundle, $transfer_key );

		self::assertSame( 'clm-migration-v1', $envelope['format'] );
		self::assertSame( 'A256GCM', $envelope['alg'] );
		self::assertSame( 'hkdf-sha256', $envelope['kdf'] );

		$salt = $this->strict_base64url_decode( $envelope['salt'] );
		$iv   = $this->strict_base64url_decode( $envelope['iv'] );
		$tag  = $this->strict_base64url_decode( $envelope['tag'] );
		$ct   = $this->strict_base64url_decode( $envelope['ct'] );

		self::assertSame( 16, strlen( $salt ) );
		self::assertSame( 12, strlen( $iv ) );
		self::assertSame( 16, strlen( $tag ) );
		self::assertNotEmpty( $ct );

		$subkey = hash_hkdf( 'sha256', $transfer_key, 32, 'clm-migration-v1:bundle', $salt );
		$plain  = openssl_decrypt( $ct, 'aes-256-gcm', $subkey, OPENSSL_RAW_DATA, $iv, $tag, 'clm-migration-v1|A256GCM' );

		self::assertIsString( $plain );
		self::assertSame( $bundle, json_decode( $plain, true ) );
	}

	/** Problem #8: seal_bundle rejects invalid key lengths. */
	public function test_seal_bundle_rejects_non_32_byte_key(): void {
		$this->expectException( \InvalidArgumentException::class );
		Migration_Export::seal_bundle( array( 'schemaVersion' => 1 ), 'too-short' );
	}

	/** Problems #8 & #9: build_bundle emits real sourceSite, roles, schedule, devices, and deferredModules. */
	public function test_build_bundle_exports_real_metadata_roles_schedule_devices_and_deferred_counts(): void {
		$GLOBALS['clm_test_timezone'] = 'America/New_York';
		$wpdb                         = $this->install_stub_wpdb(
			array(
				'existing_tables'    => array(
					'wp_clm_settings',
					'wp_clm_user_links',
					'wp_clm_overseer_groups',
					'wp_clm_privacy_notice_reads',
					'wp_clm_meeting_weeks',
					'wp_clm_meeting_parts',
					'wp_clm_assignments',
					'wp_clm_field_service_reports',
					'wp_clm_meeting_attendance',
					'wp_clm_announcements',
					'wp_clm_web_push_subscriptions',
					'wp_clm_shepherding_calls',
					'wp_clm_emergency_records',
				),
				'table_counts'       => array(
					'wp_clm_field_service_reports'  => 42,
					'wp_clm_meeting_attendance'     => 18,
					'wp_clm_announcements'          => 5,
					'wp_clm_web_push_subscriptions' => 9,
					'wp_clm_shepherding_calls'      => 3,
					'wp_clm_emergency_records'      => 7,
				),
				'privacy_notice_row' => array(
					'is_encrypted'  => 0,
					'setting_value' => wp_json_encode(
						array(
							'enabled'     => true,
							'revision'    => 3,
							'text'        => 'Please review our congregation privacy notice.',
							'buttonLabel' => 'Acknowledged',
						)
					),
				),
				'rows'               => array(
					'groups'               => array(
						array(
							'id'    => 1,
							'label' => 'North Group',
						),
						array(
							'id'    => 2,
							'label' => 'Lakeside South',
						),
					),
					'user_links'           => array(
						array(
							'participant_id' => 'p_coord_001',
							'wp_user_id'     => 10,
						),
						array(
							'participant_id' => 'p_secret_001',
							'wp_user_id'     => 11,
						),
						array(
							'participant_id' => 'p_over_001',
							'wp_user_id'     => 12,
						),
					),
					'overseer_groups'      => array(
						array( 'user_id' => 12 ),
					),
					'privacy_notice_reads' => array(
						array(
							'participant_id' => 'p_coord_001',
							'max_revision'   => 3,
						),
						array(
							'participant_id' => 'p_elder_001',
							'max_revision'   => 2,
						),
					),
					'participants'         => array(
						array(
							'id'                     => 'p_coord_001',
							'first_name'             => 'Alex',
							'last_name'              => 'Morgan',
							'group_id'               => 1,
							'active'                 => 1,
							'is_elder'               => 1,
							'is_ministerial_servant' => 0,
						),
						array(
							'id'                     => 'p_secret_001',
							'first_name'             => 'Jordan',
							'last_name'              => 'Lee',
							'group_id'               => 1,
							'active'                 => 1,
							'is_elder'               => 1,
							'is_ministerial_servant' => 0,
						),
						array(
							'id'                     => 'p_over_001',
							'first_name'             => 'Taylor',
							'last_name'              => 'Brooks',
							'group_id'               => 2,
							'active'                 => 1,
							'is_elder'               => 1,
							'is_ministerial_servant' => 0,
						),
						array(
							'id'                     => 'p_elder_001',
							'first_name'             => 'Casey',
							'last_name'              => 'Rivera',
							'group_id'               => 2,
							'active'                 => 1,
							'is_elder'               => 1,
							'is_ministerial_servant' => 0,
						),
						array(
							'id'                     => 'p_ms_001',
							'first_name'             => 'Sam',
							'last_name'              => 'Chen',
							'group_id'               => 1,
							'active'                 => 1,
							'is_elder'               => 0,
							'is_ministerial_servant' => 1,
						),
						array(
							'id'                     => 'p1',
							'first_name'             => 'Pat',
							'last_name'              => 'Hill',
							'group_id'               => 2,
							'active'                 => 0,
							'is_elder'               => 0,
							'is_ministerial_servant' => 0,
						),
					),
					'meeting_weeks'        => array(
						array(
							'id'            => 'wk1',
							'week_date'     => '2026-12-28',
							'bible_reading' => 'Isaiah 12-14',
							'month'         => 12,
							'year'          => 2026,
							'row_version'   => 4,
						),
					),
					'meeting_parts'        => array(
						array(
							'id'                 => 'pt1',
							'meeting_week_id'    => 'wk1',
							'section'            => 'ministry',
							'part_number'        => 3,
							'title'              => 'Starting a Conversation',
							'duration'           => 3,
							'part_type'          => 'conversation',
							'requires_assistant' => 1,
						),
						array(
							'id'                 => 'pt_orphan',
							'meeting_week_id'    => 'wk_missing',
							'section'            => 'living',
							'part_number'        => 1,
							'title'              => 'Orphan Part',
							'duration'           => 10,
							'part_type'          => 'standard',
							'requires_assistant' => 0,
						),
					),
					'assignments'          => array(
						array(
							'meeting_part_id' => 'pt1',
							'participant_id'  => 'p_ms_001',
							'role'            => 'student',
						),
						array(
							'meeting_part_id' => 'pt1',
							'participant_id'  => 'p1',
							'role'            => 'assistant',
						),
					),
					'mobile_devices'       => array(
						array(
							'id'                 => 'dev_admin_001',
							'participant_id'     => 'p_coord_001',
							'mode'               => 'admin',
							'platform'           => 'android',
							'device_name'        => 'Pixel Test',
							'app_version'        => '0.30.0',
							'public_key_der'     => 'MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA==',
							'scopes'             => '["schedule:read","assignments:self","participants:write"]',
							'access_token_hash'  => str_repeat( 'a', 64 ),
							'access_expires_at'  => '2027-01-01 00:00:00',
							'refresh_token_hash' => str_repeat( 'b', 64 ),
							'refresh_expires_at' => '2027-06-01 00:00:00',
							'inbox_check_token'  => str_repeat( 'C', 64 ),
							'last_seen_at'       => '2026-12-28 08:30:00',
						),
						array(
							'id'                 => 'dev_null_participant',
							'participant_id'     => null,
							'mode'               => 'admin',
							'platform'           => 'web',
							'device_name'        => 'Orphan Device',
							'app_version'        => '0.30.0',
							'public_key_der'     => 'MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB==',
							'scopes'             => '["session:self"]',
							'access_token_hash'  => str_repeat( 'd', 64 ),
							'access_expires_at'  => '2027-01-01 00:00:00',
							'refresh_token_hash' => str_repeat( 'e', 64 ),
							'refresh_expires_at' => '2027-06-01 00:00:00',
						),
					),
				),
			)
		);

		$bundle = Migration_Export::build_bundle();

		// Real sourceSite from Congregation_Profile + Privacy_Notice.
		self::assertSame( 'Riverside', $bundle['sourceSite']['congregationName'] );
		self::assertSame( 'America/New_York', $bundle['sourceSite']['timezone'] );
		self::assertSame( 'wednesday', $bundle['sourceSite']['midweekMeetingDay'] );
		self::assertSame( 'saturday', $bundle['sourceSite']['weekendMeetingDay'] );
		self::assertTrue( $bundle['sourceSite']['privacyNoticeEnabled'] );
		self::assertSame( 3, $bundle['sourceSite']['privacyNoticeRevision'] );
		self::assertSame( 'Please review our congregation privacy notice.', $bundle['sourceSite']['privacyNoticeText'] );
		self::assertSame( 'Acknowledged', $bundle['sourceSite']['privacyNoticeButtonLabel'] );

		// Real roleKind mapping for all 6 roles & valid UIDs.
		$by_name = array();
		foreach ( $bundle['participants'] as $participant ) {
			self::assertMatchesRegularExpression( '/\A[A-Za-z0-9_-]{8,64}\z/', $participant['participantUid'] );
			$by_name[ $participant['displayName'] ] = $participant;
		}
		self::assertSame( 'coordinator', $by_name['Alex Morgan']['roleKind'] );
		self::assertSame( 3, $by_name['Alex Morgan']['privacyNoticeRevisionAck'] );
		self::assertSame( 'secretary', $by_name['Jordan Lee']['roleKind'] );
		self::assertSame( 'group_overseer', $by_name['Taylor Brooks']['roleKind'] );
		self::assertSame( 'elder', $by_name['Casey Rivera']['roleKind'] );
		self::assertSame( 2, $by_name['Casey Rivera']['privacyNoticeRevisionAck'] );
		self::assertSame( 'ministerial_servant', $by_name['Sam Chen']['roleKind'] );
		self::assertSame( 'publisher', $by_name['Pat Hill']['roleKind'] );
		self::assertFalse( $by_name['Pat Hill']['active'] );

		// Real meetingWeeks & meetingParts with valid FK references and normalized short UIDs.
		self::assertCount( 1, $bundle['meetingWeeks'] );
		$week = $bundle['meetingWeeks'][0];
		self::assertMatchesRegularExpression( '/\A[A-Za-z0-9_-]{8,64}\z/', $week['weekUid'] );
		self::assertSame( '2026-12-30', $week['meetingDate'] );
		self::assertSame( '2027-01-02', $week['weekendDate'] );
		self::assertSame( '2026-12', $week['scheduleMonth'] );

		self::assertCount( 1, $bundle['meetingParts'] );
		$part = $bundle['meetingParts'][0];
		self::assertMatchesRegularExpression( '/\A[A-Za-z0-9_-]{8,64}\z/', $part['partUid'] );
		self::assertSame( $week['weekUid'], $part['weekUid'] );
		self::assertSame( $by_name['Sam Chen']['participantUid'], $part['assignedParticipantUid'] );
		self::assertSame( $by_name['Pat Hill']['participantUid'], $part['assistantParticipantUid'] );

		// Mobile devices: null participant filtered out, LIMIT 500 used, optional fields populated.
		self::assertCount( 1, $bundle['mobileDevices'] );
		$device = $bundle['mobileDevices'][0];
		self::assertSame( 'dev_admin_001', $device['deviceUid'] );
		self::assertSame( 'admin', $device['mode'] );
		self::assertSame( str_repeat( 'c', 64 ), $device['inboxVersionTokenHash'] );
		self::assertSame( '2026-12-28T08:30:00.000Z', $device['lastSeenAt'] );

		$device_queries = array_filter( $wpdb->queries, static fn ( string $q ): bool => str_contains( $q, 'FROM wp_clm_mobile_devices' ) );
		self::assertNotEmpty( $device_queries );
		self::assertStringContainsString( 'LIMIT 500', (string) reset( $device_queries ) );

		// Honest deferredModules counts only for existing tables.
		$deferred = array();
		foreach ( $bundle['deferredModules'] as $entry ) {
			$deferred[ $entry['module'] ] = $entry['count'];
		}
		self::assertSame( 42, $deferred['field_service_reports'] );
		self::assertSame( 18, $deferred['meeting_attendance'] );
		self::assertSame( 5, $deferred['notices'] );
		self::assertSame( 9, $deferred['web_push_subscriptions'] );
		self::assertSame( 3, $deferred['shepherding_calls_encrypted'] );
		self::assertSame( 7, $deferred['emergency_records_encrypted'] );
		self::assertArrayNotHasKey( 'territories', $deferred );
	}

	/** What Migration_Import needs to rebuild a week: the date of a heading as WordPress stores it, both names of a part, and who is a sister. */
	public function test_build_bundle_has_week_dates_both_names_and_gender(): void {
		$person = array(
			'group_id'               => 1,
			'active'                 => 1,
			'is_elder'               => 0,
			'is_ministerial_servant' => 0,
			'last_name'              => 'Example',
		);
		$this->install_stub_wpdb(
			array(
				'existing_tables' => array( 'wp_clm_meeting_weeks', 'wp_clm_meeting_parts', 'wp_clm_assignments' ),
				'rows'            => array(
					'groups'        => array(
						array(
							'id'    => 1,
							'label' => 'North Group',
						),
					),
					'participants'  => array(
						array(
							'id'         => 'person-0001',
							'first_name' => 'Ben',
							'gender'     => 'M',
						) + $person,
						array(
							'id'         => 'person-0002',
							'first_name' => 'Eva',
							'gender'     => 'F',
						) + $person,
						array(
							'id'         => 'person-0003',
							'first_name' => 'Sam',
							'gender'     => '',
						) + $person,
					),
					'meeting_weeks' => array(
						array(
							'id'        => 'week-wednesday',
							'week_date' => 'DECEMBER 30',
							'month'     => 12,
							'year'      => 2026,
						),
						// Made when the meeting was still on Tuesday.
						array(
							'id'        => 'week-tuesday',
							'week_date' => 'JANUARY 5',
							'month'     => 1,
							'year'      => 2027,
						),
					),
					'meeting_parts' => array(
						array(
							'id'                 => 'part-study',
							'meeting_week_id'    => 'week-wednesday',
							'section'            => 'living',
							'part_number'        => 8,
							'title'              => 'Congregation Bible Study',
							'duration'           => 30,
							'part_type'          => 'cbs',
							'requires_assistant' => 0,
						),
					),
					'assignments'   => array(
						array(
							'meeting_part_id' => 'part-study',
							'participant_id'  => 'person-0001',
							'role'            => 'conductor',
						),
						array(
							'meeting_part_id' => 'part-study',
							'participant_id'  => 'person-0003',
							'role'            => 'reader',
						),
					),
				),
			)
		);
		$bundle = Migration_Export::build_bundle();

		self::assertSame( array( '2026-12-30', '2027-01-06' ), array_column( $bundle['meetingWeeks'], 'meetingDate' ) );
		self::assertSame( array( 'person-0001', 'person-0003' ), array( $bundle['meetingParts'][0]['assignedParticipantUid'], $bundle['meetingParts'][0]['assistantParticipantUid'] ) );
		self::assertSame( array( 'M', 'F' ), array_column( $bundle['participants'], 'gender' ) );
		self::assertArrayNotHasKey( 'gender', $bundle['participants'][2] );
	}

	/** Problem #9: neutral UTC timezone fallback and empty meetingParts array always present. */
	public function test_build_bundle_uses_utc_fallback_and_always_includes_meeting_parts(): void {
		$GLOBALS['clm_test_timezone'] = '+02:00';
		$this->install_stub_wpdb();

		$bundle = Migration_Export::build_bundle();

		self::assertSame( 'UTC', $bundle['sourceSite']['timezone'] );
		self::assertArrayHasKey( 'meetingParts', $bundle );
		self::assertSame( array(), $bundle['meetingParts'] );
		self::assertSame( array(), $bundle['meetingWeeks'] );
		self::assertSame( array(), $bundle['deferredModules'] );
	}

	/** Problem #2: rejects anonymous and unauthorized CLI operators. */
	public function test_export_to_file_rejects_anonymous_and_unauthorized_users(): void {
		$this->install_stub_wpdb();
		$out_path = $this->temp_dir . '/bundle.clm-migration.enc';

		$GLOBALS['clm_test_current_user_id'] = 0;
		try {
			Migration_Export::export_to_file( $out_path );
			self::fail( 'Expected RuntimeException for anonymous operator.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( '--user=', $error->getMessage() );
		}

		$GLOBALS['clm_test_current_user_id'] = 13;
		try {
			Migration_Export::export_to_file( $out_path );
			self::fail( 'Expected RuntimeException for unauthorized operator.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( Capabilities::MANAGE_SECURITY, $error->getMessage() );
		}
		self::assertFileDoesNotExist( $out_path );
	}

	/** Problem #2: rejects paths inside ABSPATH or DOCUMENT_ROOT. */
	public function test_export_to_file_rejects_paths_inside_web_roots(): void {
		$this->install_stub_wpdb();

		$doc_root                 = $this->temp_dir . '/public_html';
		mkdir( $doc_root, 0700, true );
		$_SERVER['DOCUMENT_ROOT'] = $doc_root;

		try {
			Migration_Export::export_to_file( $doc_root . '/bundle.enc' );
			self::fail( 'Expected RuntimeException for DOCUMENT_ROOT path.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'DOCUMENT_ROOT', $error->getMessage() );
		}

		try {
			Migration_Export::export_to_file( ABSPATH . 'bundle.enc' );
			self::fail( 'Expected RuntimeException for ABSPATH path.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'ABSPATH', $error->getMessage() );
		}
	}

	/** Problem #2: rejects symlink destinations and refuses to overwrite existing files. */
	public function test_export_to_file_rejects_symlink_and_existing_file(): void {
		$this->install_stub_wpdb();

		$existing = $this->temp_dir . '/existing.enc';
		file_put_contents( $existing, 'keep-me' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

		try {
			Migration_Export::export_to_file( $existing );
			self::fail( 'Expected RuntimeException for existing file.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'already exists', $error->getMessage() );
		}
		self::assertSame( 'keep-me', file_get_contents( $existing ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test assertion.

		$link = $this->temp_dir . '/link.enc';
		symlink( $existing, $link );
		try {
			Migration_Export::export_to_file( $link );
			self::fail( 'Expected RuntimeException for symlink destination.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'symlink', $error->getMessage() );
		}
	}

	/** Problem #2: writes 0600 file and emits Audit::log without leaking transfer key. */
	public function test_export_to_file_creates_0600_file_and_logs_audit_without_key(): void {
		$wpdb = $this->install_stub_wpdb();
		$out  = $this->temp_dir . '/riverside.clm-migration.enc';
		$key  = random_bytes( 32 );

		$result = Migration_Export::export_to_file( $out, $key );

		self::assertFileExists( $out );
		clearstatcache( true, $out );
		self::assertSame( 0600, fileperms( $out ) & 0777 );
		self::assertSame( bin2hex( $key ), $result['transferKeyHex'] );
		self::assertGreaterThan( 0, $result['auditId'] );

		self::assertCount( 1, $wpdb->inserts );
		self::assertStringEndsWith( 'audit_log', $wpdb->inserts[0]['table'] );
		$audit_row = $wpdb->inserts[0]['data'];
		self::assertSame( 'migration.export', $audit_row['action_name'] );
		self::assertStringNotContainsString( bin2hex( $key ), (string) wp_json_encode( $audit_row ) );
	}

	/** Problem #2: removes newly created export file if audit logging fails. */
	public function test_export_to_file_deletes_file_when_audit_log_fails(): void {
		$this->install_stub_wpdb( array( 'fail_audit_insert' => true ) );
		$out = $this->temp_dir . '/must-be-removed.enc';

		try {
			Migration_Export::export_to_file( $out );
			self::fail( 'Expected RuntimeException when audit logging fails.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'audit event', $error->getMessage() );
		}
		self::assertFileDoesNotExist( $out );
	}

	/** Regression: removes newly created export file if Audit::log() throws an exception. */
	public function test_export_to_file_deletes_file_when_audit_log_throws(): void {
		$this->install_stub_wpdb( array( 'throw_audit_insert' => true ) );
		$out = $this->temp_dir . '/must-be-removed-on-throw.enc';

		try {
			Migration_Export::export_to_file( $out );
			self::fail( 'Expected RuntimeException when audit logging throws.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'audit event', $error->getMessage() );
		}
		self::assertFileDoesNotExist( $out );
	}

	/** Regression: mobileDevices enforces defaultPlanForParticipant() mode/scopes and normalizes expiry timestamps. */
	public function test_build_bundle_filters_mobile_devices_and_normalizes_expiry(): void {
		$hash_a = str_repeat( 'a', 64 );
		$hash_b = str_repeat( 'b', 64 );
		$this->install_stub_wpdb(
			array(
				'existing_tables' => array( 'wp_clm_user_links' ),
				'rows'            => array(
					'groups'         => array(
						array(
							'id'    => 1,
							'label' => 'Group 1',
						),
					),
					'user_links'     => array(
						array(
							'participant_id' => 'p_coord',
							'wp_user_id'     => 10,
						),
						array(
							'participant_id' => 'p_sec',
							'wp_user_id'     => 11,
						),
					),
					'participants'   => array(
						array(
							'id'                     => 'p_elder',
							'first_name'             => 'Sam',
							'last_name'              => 'Elder',
							'group_id'               => 1,
							'active'                 => 1,
							'is_elder'               => 1,
							'is_ministerial_servant' => 0,
						),
						array(
							'id'                     => 'p_coord',
							'first_name'             => 'Pat',
							'last_name'              => 'Coordinator',
							'group_id'               => 1,
							'active'                 => 1,
							'is_elder'               => 1,
							'is_ministerial_servant' => 0,
						),
						array(
							'id'                     => 'p_sec',
							'first_name'             => 'Lee',
							'last_name'              => 'Secretary',
							'group_id'               => 1,
							'active'                 => 1,
							'is_elder'               => 1,
							'is_ministerial_servant' => 0,
						),
					),
					'mobile_devices' => array(
						// Mismatched mode: elder cannot have admin mode -> skipped.
						array(
							'id'                 => 'dev_elder_admin',
							'participant_id'     => 'p_elder',
							'mode'               => 'admin',
							'platform'           => 'android',
							'device_name'        => 'Elder Admin',
							'app_version'        => '0.30.0',
							'public_key_der'     => 'PUBKEY1',
							'scopes'             => '["schedule:read","assignments:self"]',
							'access_token_hash'  => $hash_a,
							'access_expires_at'  => '2030-01-01 00:15:00',
							'refresh_token_hash' => $hash_b,
							'refresh_expires_at' => '9999-12-31 23:59:59',
							'inbox_check_token'  => '',
							'last_seen_at'       => '',
						),
						// Empty scopes -> skipped.
						array(
							'id'                 => 'dev_empty_scopes',
							'participant_id'     => 'p_coord',
							'mode'               => 'admin',
							'platform'           => 'android',
							'device_name'        => 'Empty Scopes',
							'app_version'        => '0.30.0',
							'public_key_der'     => 'PUBKEY2',
							'scopes'             => '[]',
							'access_token_hash'  => $hash_a,
							'access_expires_at'  => '2030-01-01 00:15:00',
							'refresh_token_hash' => $hash_b,
							'refresh_expires_at' => '9999-12-31 23:59:59',
							'inbox_check_token'  => '',
							'last_seen_at'       => '',
						),
						// Secretary holding only coordinator-only scope -> filtered empty -> skipped.
						array(
							'id'                 => 'dev_sec_unauth',
							'participant_id'     => 'p_sec',
							'mode'               => 'admin',
							'platform'           => 'android',
							'device_name'        => 'Sec Unauth',
							'app_version'        => '0.30.0',
							'public_key_der'     => 'PUBKEY3',
							'scopes'             => '["public-talks:candidates"]',
							'access_token_hash'  => $hash_a,
							'access_expires_at'  => '2030-01-01 00:15:00',
							'refresh_token_hash' => $hash_b,
							'refresh_expires_at' => '9999-12-31 23:59:59',
							'inbox_check_token'  => '',
							'last_seen_at'       => '',
						),
						// Valid coordinator android device with extra unknown scope and MySQL timestamps.
						array(
							'id'                 => 'dev_valid_coord',
							'participant_id'     => 'p_coord',
							'mode'               => 'admin',
							'platform'           => 'android',
							'device_name'        => 'Coord Phone',
							'app_version'        => '0.30.0',
							'public_key_der'     => 'PUBKEY4',
							'scopes'             => '["schedule:read","public-talks:candidates","unknown:scope"]',
							'access_token_hash'  => $hash_a,
							'access_expires_at'  => '2030-01-01 00:15:00',
							'refresh_token_hash' => $hash_b,
							'refresh_expires_at' => '9999-12-31 23:59:59',
							'inbox_check_token'  => '',
							'last_seen_at'       => '',
						),
						// Valid elder web participant device; android-only scope is filtered out.
						array(
							'id'                 => 'dev_valid_elder_web',
							'participant_id'     => 'p_elder',
							'mode'               => 'participant',
							'platform'           => 'web',
							'device_name'        => 'Elder Web',
							'app_version'        => '0.30.0',
							'public_key_der'     => 'PUBKEY5',
							'scopes'             => '["session:self","assignments:self","schedule:read"]',
							'access_token_hash'  => $hash_a,
							'access_expires_at'  => '2030-01-01T00:15:00.000Z',
							'refresh_token_hash' => $hash_b,
							'refresh_expires_at' => '9999-12-31T23:59:59.000Z',
							'inbox_check_token'  => '',
							'last_seen_at'       => '',
						),
					),
				),
			)
		);

		$bundle  = Migration_Export::build_bundle();
		$devices = $bundle['mobileDevices'];

		self::assertCount( 2, $devices );
		self::assertSame( 'dev_valid_coord', $devices[0]['deviceUid'] );
		self::assertSame( array( 'schedule:read', 'public-talks:candidates' ), $devices[0]['scopes'] );
		self::assertSame( '2030-01-01T00:15:00.000Z', $devices[0]['accessExpiresAt'] );
		self::assertSame( '9999-12-31T23:59:59.000Z', $devices[0]['refreshExpiresAt'] );

		self::assertSame( 'dev_valid_elder_web', $devices[1]['deviceUid'] );
		self::assertSame( array( 'session:self', 'assignments:self' ), $devices[1]['scopes'] );
		self::assertSame( '2030-01-01T00:15:00.000Z', $devices[1]['accessExpiresAt'] );
		self::assertSame( '9999-12-31T23:59:59.000Z', $devices[1]['refreshExpiresAt'] );
	}
}
