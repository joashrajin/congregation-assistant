<?php
/**
 * Unit tests for Migration_Import (clm-migration-v1).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Tests;

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Migration_Export;
use CLM\OverseerSuite\Migration_Import;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Unit tests for encrypted clm-migration-v1 import, validation, path safety, dry-run, rollback, and audit hygiene. */
#[RunTestsInSeparateProcesses]
final class MigrationImportTest extends TestCase {
	/**
	 * Valid 91-byte uncompressed P-256 SPKI DER key encoded as canonical base64 (all-zero public point fixture).
	 */
	private const TEST_SPKI_B64 = 'MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA==';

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
		'clm_test_options',
		'clm_test_now',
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

		$this->temp_dir = sys_get_temp_dir() . '/clm-migration-import-test-' . bin2hex( random_bytes( 6 ) );
		if ( ! mkdir( $this->temp_dir, 0700, true ) && ! is_dir( $this->temp_dir ) ) {
			self::fail( 'Could not create temporary test directory.' );
		}

		$GLOBALS['clm_test_now']                = '2026-12-28 12:00:00';
		$GLOBALS['clm_test_current_user_id']    = 10;
		$GLOBALS['clm_test_users']              = array();
		$GLOBALS['clm_test_user_can_overrides'] = array();
		$GLOBALS['clm_test_options']            = array(
			'clm_overseer_suite_site_uuid' => '123e4567-e89b-42d3-a456-426614174000',
		);
		$this->register_test_user( 10, array( Capabilities::MANAGE_SECURITY => true ), array( Capabilities::ROLE_COORDINATOR ) );
		$this->register_test_user( 11, array( Capabilities::MANAGE_GROUP_MEMBERS => true ), array( Capabilities::ROLE_SECRETARY ) );
	}

	/** Restore globals and clean up temporary test directory. */
	protected function tearDown(): void {
		$this->remove_directory( $this->temp_dir );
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
	 * @param int                $id    User ID.
	 * @param array<string,bool> $caps  Capability map.
	 * @param list<string>       $roles Role slugs.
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
				unlink( $path );
			} elseif ( is_dir( $path ) ) {
				$this->remove_directory( $path );
			}
		}
		rmdir( $dir );
	}

	/**
	 * Build a minimal valid MigrationBundleV1 payload using generic test data.
	 *
	 * @return array<string,mixed>
	 */
	private function sample_bundle(): array {
		return array(
			'schemaVersion'   => 1,
			'exportedAt'      => '2026-12-28T12:00:00.000Z',
			'sourceSite'      => array(
				'congregationName'         => 'Riverside',
				'timezone'                 => 'UTC',
				'midweekMeetingDay'        => 'wednesday',
				'weekendMeetingDay'        => 'saturday',
				'publicTalkLabel'          => 'Public talk',
				'privacyNoticeEnabled'     => true,
				'privacyNoticeRevision'    => 2,
				'privacyNoticeText'        => 'Generic privacy notice text.',
				'privacyNoticeButtonLabel' => 'I understand',
			),
			'participants'    => array(
				array(
					'participantUid'           => 'part_uid_0001',
					'displayName'              => 'Jordan Lee',
					'groupLabel'               => 'Group North',
					'roleKind'                 => 'coordinator',
					'active'                   => true,
					'privacyNoticeRevisionAck' => 2,
				),
				array(
					'participantUid'           => 'part_uid_0002',
					'displayName'              => 'Samira Patel',
					'groupLabel'               => 'Group North',
					'roleKind'                 => 'publisher',
					'active'                   => true,
					'privacyNoticeRevisionAck' => 0,
				),
			),
			'meetingWeeks'    => array(
				array(
					'weekUid'       => 'week_uid_0001',
					'weekDate'      => '2026-12-28',
					'bibleReading'  => 'Isaiah 1-2',
					'meetingDate'   => '2026-12-30',
					'weekendDate'   => '2027-01-02',
					'scheduleMonth' => '2026-12',
					'cancelled'     => false,
					'circuitVisit'  => false,
					'rescheduled'   => false,
					'archived'      => false,
					'rowVersion'    => 'sp-v1-abcd1234',
				),
			),
			'meetingParts'    => array(
				array(
					'partUid'                 => 'mpt_uid_0001',
					'weekUid'                 => 'week_uid_0001',
					'section'                 => 'ministry',
					'partNumber'              => 1,
					'title'                   => 'Starting a conversation',
					'duration'                => 3,
					'partType'                => 'student',
					'requiresAssistant'       => true,
					'assignedParticipantUid'  => 'part_uid_0001',
					'assistantParticipantUid' => 'part_uid_0002',
				),
			),
			'mobileDevices'   => array(
				array(
					'deviceUid'             => 'dev_uid_0001',
					'participantUid'        => 'part_uid_0001',
					'mode'                  => 'admin',
					'platform'              => 'android',
					'deviceName'            => 'Demo Handset',
					'appVersion'            => '0.101.2',
					'publicKeySpkiB64'      => self::TEST_SPKI_B64,
					'scopes'                => array( 'schedule:read', 'assignments:self' ),
					'accessTokenHash'       => str_repeat( 'a', 64 ),
					'accessExpiresAt'       => '2027-01-28T12:00:00.000Z',
					'refreshTokenHash'      => str_repeat( 'b', 64 ),
					'refreshExpiresAt'      => '9999-12-31T23:59:59.000Z',
					'inboxVersionTokenHash' => str_repeat( 'c', 64 ),
					'lastSeenAt'            => '2026-12-28T11:30:00.000Z',
				),
			),
			'deferredModules' => array(
				array(
					'module' => 'shepherding_calls_encrypted',
					'count'  => 4,
				),
			),
		);
	}

	/**
	 * Install an in-memory stub $wpdb supporting transactions, rollback, and optional mid-import write failure.
	 *
	 * @param array<string,mixed> $options Optional failure simulation flags.
	 */
	private function install_in_memory_wpdb( array $options = array() ): object {
		$wpdb = new class( $options ) {
			public string $prefix = 'wp_';
			public string $options = 'wp_options';
			public string $last_error = '';
			public int $insert_id = 0;

			/** @var array<string,list<array<string,mixed>>> */
			public array $tables = array(
				'wp_clm_groups'         => array(),
				'wp_clm_participants'   => array(),
				'wp_clm_meeting_weeks'  => array(),
				'wp_clm_meeting_parts'  => array(),
				'wp_clm_assignments'    => array(),
				'wp_clm_mobile_devices' => array(),
				'wp_clm_settings'       => array(),
				'wp_clm_audit_log'      => array(),
			);

			/** @var list<string> */
			public array $tx_log = array();

			/** @var array<string,list<array<string,mixed>>>|null */
			private ?array $snapshot = null;

			/** @var array<string,mixed> */
			private array $sim_options;

			private int $auto_group_id = 1;

			/** @param array<string,mixed> $sim_options Simulation flags. */
			public function __construct( array $sim_options ) {
				$this->sim_options = $sim_options;
			}

			/** Substitute %i, %s, and %d placeholders. */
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

			/** Handle transaction control statements. */
			public function query( string $query ): int|bool {
				$trimmed = trim( $query );
				if ( 'START TRANSACTION' === $trimmed ) {
					$this->tx_log[] = 'BEGIN';
					$this->snapshot = $this->tables;
					return true;
				}
				if ( 'COMMIT' === $trimmed ) {
					$this->tx_log[] = 'COMMIT';
					$this->snapshot = null;
					return true;
				}
				if ( 'ROLLBACK' === $trimmed ) {
					$this->tx_log[] = 'ROLLBACK';
					if ( is_array( $this->snapshot ) ) {
						$this->tables   = $this->snapshot;
						$this->snapshot = null;
					}
					return true;
				}
				return true;
			}

			/** Insert row into in-memory table. */
			public function insert( string $table, array $data, array $format = array() ): int|false {
				unset( $format );
				if (
					isset( $this->sim_options['fail_insert_table'] )
					&& $table === $this->sim_options['fail_insert_table']
				) {
					$this->last_error = 'Simulated insert failure';
					return false;
				}
				if ( ! isset( $this->tables[ $table ] ) ) {
					$this->tables[ $table ] = array();
				}
				if ( 'wp_clm_groups' === $table && ! isset( $data['id'] ) ) {
					$data['id']      = $this->auto_group_id++;
					$this->insert_id = (int) $data['id'];
				} elseif ( 'wp_clm_audit_log' === $table ) {
					$this->insert_id = count( $this->tables[ $table ] ) + 1;
					$data['id']      = $this->insert_id;
				}
				$this->tables[ $table ][] = $data;
				return 1;
			}

			/** Update matching rows in in-memory table. */
			public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ): int|false {
				unset( $format, $where_format );
				if ( ! isset( $this->tables[ $table ] ) ) {
					return 0;
				}
				$updated = 0;
				foreach ( $this->tables[ $table ] as $idx => $row ) {
					$match = true;
					foreach ( $where as $col => $val ) {
						if ( ( $row[ $col ] ?? null ) !== $val ) {
							$match = false;
							break;
						}
					}
					if ( $match ) {
						$this->tables[ $table ][ $idx ] = array_merge( $row, $data );
						++$updated;
					}
				}
				return $updated;
			}

			/** Handle SHOW TABLES LIKE. */
			public function get_var( string $query ): mixed {
				if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $m ) ) {
					return array_key_exists( $m[1], $this->tables ) ? $m[1] : null;
				}
				return null;
			}

			/** Handle SELECT id FROM table. */
			public function get_col( string $query ): array {
				if ( preg_match( '/SELECT id FROM (\S+)/', $query, $m ) && isset( $this->tables[ $m[1] ] ) ) {
					return array_values(
						array_map(
							static fn( array $r ): mixed => $r['id'] ?? '',
							$this->tables[ $m[1] ]
						)
					);
				}
				return array();
			}

			/** Handle basic SELECT queries used by Migration_Import. */
			public function get_results( string $query, string $output = ARRAY_A ): array {
				unset( $output );
				if ( str_contains( $query, 'FROM wp_clm_groups WHERE deleted_at IS NULL' ) ) {
					return array_values(
						array_filter(
							$this->tables['wp_clm_groups'],
							static fn( array $r ): bool => null === ( $r['deleted_at'] ?? null )
						)
					);
				}
				if ( str_contains( $query, 'SELECT id, revoked_at FROM wp_clm_mobile_devices' ) ) {
					return $this->tables['wp_clm_mobile_devices'];
				}
				return array();
			}

			/** Handle basic single-row SELECT queries used by Migration_Import. */
			public function get_row( string $query, string $output = ARRAY_A ): ?array {
				unset( $output );
				if ( preg_match( "/FROM (\S+) WHERE id = '([^']+)' LIMIT 1/", $query, $m ) ) {
					foreach ( $this->tables[ $m[1] ] ?? array() as $row ) {
						if ( (string) ( $row['id'] ?? '' ) === $m[2] ) {
							return $row;
						}
					}
					return null;
				}
				if ( preg_match( "/FROM wp_clm_meeting_weeks WHERE year = (\d+) AND week_date = '([^']+)' AND id != '([^']+)' LIMIT 1/", $query, $m ) ) {
					foreach ( $this->tables['wp_clm_meeting_weeks'] as $row ) {
						if (
							(int) ( $row['year'] ?? 0 ) === (int) $m[1]
							&& (string) ( $row['week_date'] ?? '' ) === $m[2]
							&& (string) ( $row['id'] ?? '' ) !== $m[3]
						) {
							return $row;
						}
					}
					return null;
				}
				if ( preg_match( "/FROM wp_clm_assignments WHERE meeting_part_id = '([^']+)' AND classroom = 'main' AND role = '([^']+)' LIMIT 1/", $query, $m ) ) {
					foreach ( $this->tables['wp_clm_assignments'] as $row ) {
						if (
							(string) ( $row['meeting_part_id'] ?? '' ) === $m[1]
							&& 'main' === (string) ( $row['classroom'] ?? '' )
							&& (string) ( $row['role'] ?? '' ) === $m[2]
						) {
							return $row;
						}
					}
					return null;
				}
				if ( preg_match( "/FROM wp_clm_mobile_devices WHERE id != '([^']+)' AND \(public_key_fingerprint = '([^']+)' OR access_token_hash = '([^']+)' OR refresh_token_hash = '([^']+)'\) LIMIT 1/", $query, $m ) ) {
					foreach ( $this->tables['wp_clm_mobile_devices'] as $row ) {
						if ( (string) ( $row['id'] ?? '' ) === $m[1] ) {
							continue;
						}
						if (
							(string) ( $row['public_key_fingerprint'] ?? '' ) === $m[2]
							|| (string) ( $row['access_token_hash'] ?? '' ) === $m[3]
							|| (string) ( $row['refresh_token_hash'] ?? '' ) === $m[4]
						) {
							return $row;
						}
					}
					return null;
				}
				if ( preg_match( "/FROM wp_clm_settings WHERE setting_key = '([^']+)' LIMIT 1/", $query, $m ) ) {
					foreach ( $this->tables['wp_clm_settings'] as $row ) {
						if ( (string) ( $row['setting_key'] ?? '' ) === $m[1] ) {
							return $row;
						}
					}
					return null;
				}
				return null;
			}
		};

		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	/** Verify decode_transfer_key accepts hex, base64, hex:, and base64: and rejects invalid values without echoing secrets. */
	public function test_decode_transfer_key_formats_and_rejection(): void {
		$raw = random_bytes( 32 );
		$hex = bin2hex( $raw );
		$b64 = base64_encode( $raw );

		self::assertSame( $raw, Migration_Import::decode_transfer_key( $hex ) );
		self::assertSame( $raw, Migration_Import::decode_transfer_key( strtoupper( $hex ) ) );
		self::assertSame( $raw, Migration_Import::decode_transfer_key( 'hex:' . $hex ) );
		self::assertSame( $raw, Migration_Import::decode_transfer_key( $b64 ) );
		self::assertSame( $raw, Migration_Import::decode_transfer_key( 'base64:' . $b64 ) );

		$bad = 'secret-not-a-valid-key-value';
		try {
			Migration_Import::decode_transfer_key( $bad );
			self::fail( 'Expected invalid key to throw InvalidArgumentException.' );
		} catch ( \InvalidArgumentException $error ) {
			self::assertStringNotContainsString( $bad, $error->getMessage() );
		}
	}

	/** Verify round-trip encryption with Migration_Export and decryption/validation with Migration_Import. */
	public function test_round_trip_seal_open_and_validate(): void {
		$key      = random_bytes( 32 );
		$payload  = $this->sample_bundle();
		$envelope = Migration_Export::seal_bundle( $payload, $key );

		$opened    = Migration_Import::open_bundle( $envelope, $key );
		$validated = Migration_Import::validate_bundle( $opened );

		self::assertSame( 1, $validated['schemaVersion'] );
		self::assertSame( 'Riverside', $validated['sourceSite']['congregationName'] );
		self::assertCount( 2, $validated['participants'] );
		self::assertCount( 1, $validated['meetingWeeks'] );
		self::assertCount( 1, $validated['meetingParts'] );
		self::assertCount( 1, $validated['mobileDevices'] );
		self::assertSame(
			hash( 'sha256', (string) base64_decode( self::TEST_SPKI_B64, true ) ),
			$validated['mobileDevices'][0]['publicKeyFingerprint']
		);
	}

	/** Verify wrong key, tampered ciphertext, tampered header/AAD, and non-canonical base64url are rejected. */
	public function test_open_bundle_rejects_wrong_key_and_tampering(): void {
		$key      = random_bytes( 32 );
		$envelope = Migration_Export::seal_bundle( $this->sample_bundle(), $key );

		// Wrong key.
		try {
			Migration_Import::open_bundle( $envelope, random_bytes( 32 ) );
			self::fail( 'Expected wrong key to fail decryption.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'decrypt', strtolower( $error->getMessage() ) );
		}

		// Tampered ciphertext.
		$tampered_ct       = $envelope;
		$last_char         = substr( $tampered_ct['ct'], -1 );
		$replacement       = 'A' === $last_char ? 'B' : 'A';
		$tampered_ct['ct'] = substr( $tampered_ct['ct'], 0, -1 ) . $replacement;
		try {
			Migration_Import::open_bundle( $tampered_ct, $key );
			self::fail( 'Expected tampered ciphertext to fail.' );
		} catch ( \RuntimeException ) {
			self::assertTrue( true );
		}

		// Tampered alg (AAD mismatch).
		$tampered_alg        = $envelope;
		$tampered_alg['alg'] = 'A128GCM';
		try {
			Migration_Import::open_bundle( $tampered_alg, $key );
			self::fail( 'Expected tampered alg to fail.' );
		} catch ( \RuntimeException ) {
			self::assertTrue( true );
		}

		// Non-canonical base64url padding.
		$padded_salt         = $envelope;
		$padded_salt['salt'] = $envelope['salt'] . '=';
		try {
			Migration_Import::open_bundle( $padded_salt, $key );
			self::fail( 'Expected padded base64url salt to fail.' );
		} catch ( \RuntimeException ) {
			self::assertTrue( true );
		}
	}

	/** Verify oversized files, symlinks, web-root paths, and insecure key-file permissions are rejected. */
	public function test_input_path_and_size_safeguards(): void {
		$key = random_bytes( 32 );

		// Symlink rejection.
		$target = $this->temp_dir . '/real.enc';
		$link   = $this->temp_dir . '/link.enc';
		file_put_contents( $target, '{}' );
		chmod( $target, 0600 );
		symlink( $target, $link );
		try {
			Migration_Import::import_from_file( $link, bin2hex( $key ), true );
			self::fail( 'Expected symlink input path to be rejected.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'symlink', strtolower( $error->getMessage() ) );
		}

		// Oversized (> 5 MiB) envelope rejection.
		$big = $this->temp_dir . '/big.enc';
		file_put_contents( $big, str_repeat( ' ', Migration_Import::MAX_BUNDLE_BYTES + 1 ) );
		chmod( $big, 0600 );
		try {
			Migration_Import::import_from_file( $big, bin2hex( $key ), true );
			self::fail( 'Expected oversized bundle file to be rejected.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'maximum allowed size', strtolower( $error->getMessage() ) );
		}

		// Insecure key file permissions (0644) rejected.
		$key_file = $this->temp_dir . '/insecure.key';
		file_put_contents( $key_file, bin2hex( $key ) );
		chmod( $key_file, 0644 );
		try {
			Migration_Import::validate_input_path( $key_file, 'Key file path', true );
			self::fail( 'Expected world-readable key file to be rejected.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'chmod 0600', $error->getMessage() );
		}

		// Path inside ABSPATH rejected.
		$web_path = rtrim( ABSPATH, '/' ) . '/clm-overseer-suite.php';
		if ( is_file( $web_path ) ) {
			try {
				Migration_Import::validate_input_path( $web_path, 'Input bundle path' );
				self::fail( 'Expected path inside ABSPATH to be rejected.' );
			} catch ( \RuntimeException $error ) {
				self::assertStringContainsString( 'ABSPATH', $error->getMessage() );
			}
		}
	}

	/** Verify unauthorized and anonymous operators cannot run import_from_file. */
	public function test_operator_authorization_required(): void {
		$key      = random_bytes( 32 );
		$bundle   = $this->temp_dir . '/auth.enc';
		$envelope = Migration_Export::seal_bundle( $this->sample_bundle(), $key );
		file_put_contents( $bundle, (string) wp_json_encode( $envelope ) );
		chmod( $bundle, 0600 );

		$GLOBALS['clm_test_current_user_id'] = 0;
		try {
			Migration_Import::import_from_file( $bundle, bin2hex( $key ), true );
			self::fail( 'Expected anonymous user to be rejected.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( '--user=', $error->getMessage() );
		}

		$GLOBALS['clm_test_current_user_id'] = 11;
		try {
			Migration_Import::import_from_file( $bundle, bin2hex( $key ), true );
			self::fail( 'Expected user without manage_security to be rejected.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( Capabilities::MANAGE_SECURITY, $error->getMessage() );
		}
	}

	/** Verify validation catches role/scope escalation and unknown foreign keys. */
	public function test_validate_bundle_rejects_escalation_and_bad_fks(): void {
		$escalated                              = $this->sample_bundle();
		$escalated['participants'][0]['roleKind'] = 'publisher';
		try {
			Migration_Import::validate_bundle( $escalated );
			self::fail( 'Expected admin device for publisher role to be rejected.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'role plan', $error->getMessage() );
		}

		$bad_fk                                       = $this->sample_bundle();
		$bad_fk['meetingParts'][0]['weekUid']         = 'missing_week_01';
		try {
			Migration_Import::validate_bundle( $bad_fk );
			self::fail( 'Expected unknown weekUid FK to be rejected.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'unknown weekUid', $error->getMessage() );
		}

		// deferredModules map form normalizes cleanly.
		$with_map                    = $this->sample_bundle();
		$with_map['deferredModules'] = array(
			'field_service_reports' => 12,
		);
		$validated                   = Migration_Import::validate_bundle( $with_map );
		self::assertSame(
			array(
				array(
					'module' => 'field_service_reports',
					'count'  => 12,
				),
			),
			$validated['deferredModules']
		);
	}

	/** Verify dry-run writes zero rows, apply is idempotent, existing gender is preserved, revoked devices are skipped, and audit log leaks no secrets. */
	public function test_dry_run_apply_idempotency_and_audit_hygiene(): void {
		$wpdb     = $this->install_in_memory_wpdb();
		$key      = random_bytes( 32 );
		$key_hex  = bin2hex( $key );
		$bundle   = $this->temp_dir . '/import.enc';
		$envelope = Migration_Export::seal_bundle( $this->sample_bundle(), $key );
		file_put_contents( $bundle, (string) wp_json_encode( $envelope ) );
		chmod( $bundle, 0600 );

		// Dry-run: zero writes.
		$dry = Migration_Import::import_from_file( $bundle, $key_hex, true );
		self::assertTrue( $dry['dryRun'] );
		self::assertSame( 2, $dry['counts']['participants']['create'] );
		self::assertSame( 2, $dry['newParticipantsDefaultGender'] );
		self::assertCount( 0, $wpdb->tables['wp_clm_participants'] );
		self::assertCount( 0, $wpdb->tables['wp_clm_audit_log'] );

		// First apply: creates all rows.
		$applied = Migration_Import::import_from_file( $bundle, $key_hex, false );
		self::assertFalse( $applied['dryRun'] );
		self::assertSame( 2, $applied['counts']['participants']['create'] );
		self::assertSame( 1, $applied['counts']['meetingWeeks']['create'] );
		self::assertSame( 1, $applied['counts']['meetingParts']['create'] );
		self::assertSame( 1, $applied['counts']['mobileDevices']['create'] );
		self::assertCount( 1, $wpdb->tables['wp_clm_groups'] );
		self::assertCount( 2, $wpdb->tables['wp_clm_assignments'] );
		self::assertSame( 'M', $wpdb->tables['wp_clm_participants'][1]['gender'] );
		self::assertSame(
			hash( 'sha256', (string) base64_decode( self::TEST_SPKI_B64, true ) ),
			$wpdb->tables['wp_clm_mobile_devices'][0]['public_key_fingerprint']
		);
		self::assertSame( 'COMMIT', end( $wpdb->tx_log ) );

		// Verify audit log contains no secrets, token hashes, or PII.
		self::assertCount( 1, $wpdb->tables['wp_clm_audit_log'] );
		$audit_json = (string) wp_json_encode( $wpdb->tables['wp_clm_audit_log'][0] );
		self::assertStringContainsString( Migration_Import::AUDIT_ACTION, $audit_json );
		self::assertStringNotContainsString( $key_hex, $audit_json );
		self::assertStringNotContainsString( str_repeat( 'a', 64 ), $audit_json );
		self::assertStringNotContainsString( str_repeat( 'b', 64 ), $audit_json );
		self::assertStringNotContainsString( 'Samira Patel', $audit_json );

		// Simulate operator setting gender 'F' and revoking the device; second import must preserve gender and skip revoked device.
		$wpdb->tables['wp_clm_participants'][1]['gender']   = 'F';
		$wpdb->tables['wp_clm_mobile_devices'][0]['revoked_at'] = '2026-12-28 12:30:00';

		$second = Migration_Import::import_from_file( $bundle, $key_hex, false );
		self::assertSame( 2, $second['counts']['participants']['update'] );
		self::assertSame( 1, $second['counts']['meetingWeeks']['update'] );
		self::assertSame( 1, $second['counts']['meetingParts']['update'] );
		self::assertSame( 1, $second['counts']['mobileDevices']['skip'] );
		self::assertSame( 'F', $wpdb->tables['wp_clm_participants'][1]['gender'] );
		self::assertCount( 2, $wpdb->tables['wp_clm_participants'] );
		self::assertCount( 1, $wpdb->tables['wp_clm_mobile_devices'] );
	}

	/** Verify Db::transaction() rolls back all prior writes if a mid-import insert fails. */
	public function test_rollback_on_mid_import_write_failure(): void {
		$wpdb      = $this->install_in_memory_wpdb( array( 'fail_insert_table' => 'wp_clm_mobile_devices' ) );
		$validated = Migration_Import::validate_bundle( $this->sample_bundle() );

		try {
			Migration_Import::apply_bundle( $validated, 10, false );
			self::fail( 'Expected mid-import DB failure to throw RuntimeException.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'mobile device', strtolower( $error->getMessage() ) );
		}

		self::assertContains( 'ROLLBACK', $wpdb->tx_log );
		self::assertCount( 0, $wpdb->tables['wp_clm_groups'] );
		self::assertCount( 0, $wpdb->tables['wp_clm_participants'] );
		self::assertCount( 0, $wpdb->tables['wp_clm_meeting_weeks'] );
		self::assertCount( 0, $wpdb->tables['wp_clm_meeting_parts'] );
		self::assertCount( 0, $wpdb->tables['wp_clm_mobile_devices'] );
		self::assertCount( 0, $wpdb->tables['wp_clm_audit_log'] );
	}
}
