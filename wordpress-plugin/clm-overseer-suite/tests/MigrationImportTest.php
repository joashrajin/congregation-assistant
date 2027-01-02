<?php
/**
 * Unit tests for Migration_Import (clm-migration-v1).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Tests;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Migration_Export;
use CLM\OverseerSuite\Migration_Import;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * The importer on the plugin's own tables and SQL (SqliteWpdb).
 *
 * The bundle is tests/fixtures/platform-migration-bundle.json, which has the
 * shape of what the hosted platform exports: seven people in two groups, a week
 * that is over and one that is not, two phones, and modules the import does not read.
 */
#[RunTestsInSeparateProcesses]
final class MigrationImportTest extends TestCase {
	private const ALEX = '00000001-0000-4000-8000-000000000001';
	private const BEN  = '00000002-0000-4000-8000-000000000002';
	private const CARL = '00000003-0000-4000-8000-000000000003';
	private const EVA  = '00000005-0000-4000-8000-000000000005';
	private const FAY  = '00000006-0000-4000-8000-000000000006';
	private const GUS  = '00000007-0000-4000-8000-000000000007';

	/** Which people are brothers and sisters: the platform does not say. */
	private const GENDERS = array( 'M', 'M', 'M', 'M', 'F', 'F', 'M' );

	private const MUTATED_GLOBALS = array(
		'wpdb',
		'clm_test_congregation_profile',
		'clm_test_current_user_id',
		'clm_test_filters',
		'clm_test_now',
		'clm_test_options',
		'clm_test_timezone',
		'clm_test_user_can_overrides',
		'clm_test_users',
		'clm_test_uuid_counter',
	);

	/**
	 * Saved global state for restoration in tearDown.
	 *
	 * @var array<string,mixed>
	 */
	private array $previous_globals = array();

	private string $temp_dir = '';
	private string $key      = '';
	private \SqliteWpdb $db;

	protected function setUp(): void {
		parent::setUp();
		foreach ( self::MUTATED_GLOBALS as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->previous_globals[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->temp_dir = sys_get_temp_dir() . '/clm-migration-import-test-' . bin2hex( random_bytes( 6 ) );
		self::assertTrue( mkdir( $this->temp_dir, 0700, true ) );
		$this->key = random_bytes( 32 );

		$GLOBALS['clm_test_now']                = '2027-01-02 12:00:00';
		$GLOBALS['clm_test_timezone']           = 'Europe/Zurich';
		$GLOBALS['clm_test_uuid_counter']       = 1;
		$GLOBALS['clm_test_user_can_overrides'] = array();
		$GLOBALS['clm_test_options']            = array( 'clm_overseer_suite_site_uuid' => '123e4567-e89b-42d3-a456-426614174000' );
		unset( $GLOBALS['clm_test_congregation_profile'] );
		$this->new_site();
	}

	protected function tearDown(): void {
		$this->remove_directory( $this->temp_dir );
		foreach ( self::MUTATED_GLOBALS as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		foreach ( $this->previous_globals as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		Congregation_Profile::reset();
		parent::tearDown();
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

	/** A WordPress site without a group, whose Coordinator (10) runs the import. */
	private function new_site(): void {
		$this->db                            = new \SqliteWpdb();
		$GLOBALS['wpdb']                     = $this->db;
		$GLOBALS['clm_test_current_user_id'] = 10;
		$GLOBALS['clm_test_users']           = array(
			10 => new \WP_User( 10, array( Capabilities::ROLE_COORDINATOR ), array_merge( array_fill_keys( Capabilities::all(), false ), array_fill_keys( Capabilities::coordinator_defaults(), true ), array( Capabilities::ROLE_COORDINATOR => true ) ) ),
			11 => new \WP_User( 11, array( Capabilities::ROLE_SECRETARY ), array( Capabilities::MANAGE_GROUP_MEMBERS => true ) ),
			12 => new \WP_User( 12, array(), array_fill_keys( Capabilities::all(), true ) ),
		);
		$this->forget();
	}

	private function forget(): void {
		Congregation_Profile::reset();
		( new \ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	/** @return array<string,mixed> */
	private function platform_bundle(): array {
		return json_decode( (string) file_get_contents( __DIR__ . '/fixtures/platform-migration-bundle.json' ), true, 32, JSON_THROW_ON_ERROR );
	}

	/** @return array<string,mixed> The same with the optional field our own export has. */
	private function complete_bundle(): array {
		$bundle = $this->platform_bundle();
		foreach ( self::GENDERS as $index => $gender ) {
			$bundle['participants'][ $index ]['gender'] = $gender;
		}
		return $bundle;
	}

	/** @param array<string,mixed> $bundle */
	private function bundle_file( array $bundle ): string {
		$file = $this->temp_dir . '/' . bin2hex( random_bytes( 4 ) ) . '.enc';
		file_put_contents( $file, (string) wp_json_encode( Migration_Export::seal_bundle( $bundle, $this->key ) ) );
		chmod( $file, 0600 );
		return $file;
	}

	/**
	 * @param array<string,mixed> $bundle
	 * @param array<string,mixed> $options
	 * @return array<string,mixed>
	 */
	private function import( array $bundle, bool $dry_run = false, array $options = array() ): array {
		return Migration_Import::import_from_file( $this->bundle_file( $bundle ), bin2hex( $this->key ), $dry_run, $options );
	}

	/**
	 * The dry run and the real run both refuse, for the same reason, and nothing is stored.
	 *
	 * @param array<string,mixed> $bundle
	 * @param array<string,mixed> $options
	 */
	private function assert_refused( array $bundle, string $reason, array $options = array() ): void {
		$before = $this->everything();
		self::assertStringContainsString( $reason, implode( "\n", $this->import( $bundle, true, $options )['problems'] ) );
		try {
			$this->import( $bundle, false, $options );
			self::fail( 'The import should have been refused.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( $reason, $error->getMessage() );
			self::assertStringNotContainsString( 'Example', $error->getMessage() );
		}
		self::assertSame( $before, $this->everything() );
	}

	/** @return array<string,list<array<string,string|null>>> Every row of every table. */
	private function everything(): array {
		$rows = array();
		foreach ( $this->db->get_results( "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'wp_clm_%'" ) as $table ) {
			$rows[ (string) $table['name'] ] = $this->db->get_results( 'SELECT * FROM ' . $table['name'] );
		}
		return $rows;
	}

	/** @return array<string,array<string,string|null>> Rows of one table by id. */
	private function by_id( string $table ): array {
		return array_column( $this->db->get_results( 'SELECT * FROM wp_clm_' . $table . ' ORDER BY id' ), null, 'id' );
	}

	/** @param array<string,mixed> $row */
	private function put( string $table, array $row ): void {
		self::assertNotFalse(
			$this->db->insert(
				'wp_clm_' . $table,
				$row + array(
					'created_at' => '2026-01-01 00:00:00',
					'updated_at' => '2026-01-01 00:00:00',
				)
			),
			$this->db->last_error
		);
	}

	private function put_group( int $id, string $label ): void {
		$this->put(
			'groups',
			array(
				'id'            => $id,
				'public_id'     => 'group-' . $id,
				'label'         => $label,
				'display_order' => $id,
			)
		);
		$this->db->insert(
			'wp_clm_overseer_groups',
			array(
				'user_id'    => 10,
				'group_id'   => $id,
				'created_at' => '2026-01-01 00:00:00',
			)
		);
		$this->forget();
	}

	/** @return list<string> Names of a week as "part title: role name". */
	private function names( string $week ): array {
		return array_column(
			$this->db->get_results( "SELECT p.title || ': ' || a.role || ' ' || m.first_name AS line FROM wp_clm_assignments a JOIN wp_clm_meeting_parts p ON p.id = a.meeting_part_id JOIN wp_clm_participants m ON m.id = a.participant_id WHERE p.meeting_week_id = '{$week}' ORDER BY p.part_number, a.role" ),
			'line'
		);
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

	/** Verify wrong key, tampered ciphertext, tampered header/AAD, and non-canonical base64url are rejected. */
	public function test_open_bundle_rejects_wrong_key_and_tampering(): void {
		$key      = random_bytes( 32 );
		$envelope = Migration_Export::seal_bundle( $this->platform_bundle(), $key );

		// Wrong key.
		try {
			Migration_Import::open_bundle( $envelope, random_bytes( 32 ) );
			self::fail( 'Expected wrong key to fail decryption.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'invalid transfer key', $error->getMessage() );
		}

		// Tampered ciphertext.
		$tampered_ct       = $envelope;
		$last_char         = substr( $tampered_ct['ct'], -1 );
		$replacement       = 'A' === $last_char ? 'B' : 'A';
		$tampered_ct['ct'] = substr( $tampered_ct['ct'], 0, -1 ) . $replacement;
		try {
			Migration_Import::open_bundle( $tampered_ct, $key );
			self::fail( 'Expected tampered ciphertext to fail.' );
		} catch ( \RuntimeException $error ) {
			// PHPUnit's own failure is a RuntimeException too.
			self::assertStringNotContainsString( 'Expected', $error->getMessage() );
		}

		// Tampered alg (AAD mismatch).
		$tampered_alg        = $envelope;
		$tampered_alg['alg'] = 'A128GCM';
		try {
			Migration_Import::open_bundle( $tampered_alg, $key );
			self::fail( 'Expected tampered alg to fail.' );
		} catch ( \RuntimeException $error ) {
			// PHPUnit's own failure is a RuntimeException too.
			self::assertStringNotContainsString( 'Expected', $error->getMessage() );
		}

		// Non-canonical base64url padding.
		$padded_salt         = $envelope;
		$padded_salt['salt'] = $envelope['salt'] . '=';
		try {
			Migration_Import::open_bundle( $padded_salt, $key );
			self::fail( 'Expected padded base64url salt to fail.' );
		} catch ( \RuntimeException $error ) {
			// PHPUnit's own failure is a RuntimeException too.
			self::assertStringNotContainsString( 'Expected', $error->getMessage() );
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
			self::fail( 'This should have been refused.' );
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

	/** A key file for others to read, or of somebody else, is not used; a mistyped --key-env does not show the key. */
	public function test_keys_on_the_command_line(): void {
		$resolve = new \ReflectionMethod( Migration_Import::class, 'resolve_cli_key' );
		$file    = $this->temp_dir . '/transfer.key';
		file_put_contents( $file, bin2hex( $this->key ) . "\n" );
		chmod( $file, 0600 );
		self::assertSame( bin2hex( $this->key ), $resolve->invoke( null, array( 'key-file' => $file ) ) );

		chmod( $file, 0640 );
		$refused = array(
			'chmod 0600'         => array( 'key-file' => $file ),
			'name of a variable' => array( 'key-env' => bin2hex( $this->key ) ),
			'Specify only one'   => array(
				'key-env'  => 'HOME',
				'key-file' => $file,
			),
			'Provide a transfer key' => array(),
		);
		foreach ( $refused as $reason => $arguments ) {
			try {
				$resolve->invoke( null, $arguments );
				self::fail( 'This should have been refused.' );
			} catch ( \RuntimeException $error ) {
				self::assertStringContainsString( $reason, $error->getMessage() );
				self::assertStringNotContainsString( bin2hex( $this->key ), $error->getMessage() );
			}
		}
	}

	/** Only somebody with the rights of a congregation-wide administrator may import. */
	public function test_operator_authorization_required(): void {
		$file    = $this->bundle_file( $this->complete_bundle() );
		$refused = function ( int $user, string $reason ) use ( $file ): void {
			$GLOBALS['clm_test_current_user_id'] = $user;
			foreach ( array( true, false ) as $dry_run ) {
				try {
					Migration_Import::import_from_file( $file, bin2hex( $this->key ), $dry_run );
					self::fail( 'This should have been refused.' );
				} catch ( \RuntimeException $error ) {
					self::assertStringContainsString( $reason, $error->getMessage() );
				}
			}
		};
		$refused( 0, '--user=' );
		$refused( 11, Capabilities::MANAGE_SECURITY );
		// No group yet: this account would not get the first one.
		$refused( 12, 'no group yet' );

		$this->put_group( 1, 'Riverside North' );
		// Every group, but no exact role: a new group would not be theirs.
		$GLOBALS['clm_test_current_user_id'] = 12;
		$this->db->insert(
			'wp_clm_overseer_groups',
			array(
				'user_id'    => 12,
				'group_id'   => 1,
				'created_at' => '2026-01-01 00:00:00',
			)
		);
		$this->forget();
		$this->assert_refused( $this->complete_bundle(), 'would not get access to the new groups' );

		$this->put_group( 2, 'Riverside South' );
		$this->db->query( 'DELETE FROM wp_clm_overseer_groups WHERE group_id = 2' );
		$this->forget();
		$refused( 10, 'every active group' );
	}

	public function test_validate_bundle_rejects_bad_references_and_doubles(): void {
		$changes = array(
			'unknown weekUid'            => static function ( array &$bundle ): void {
				$bundle['meetingParts'][0]['weekUid'] = 'missing_week_01';
			},
			'unknown participant'        => static function ( array &$bundle ): void {
				$bundle['meetingParts'][0]['assignedParticipantUid'] = 'missing_person_01';
			},
			'Duplicate participantUid'   => static function ( array &$bundle ): void {
				$bundle['participants'][1]['participantUid'] = strtoupper( $bundle['participants'][0]['participantUid'] );
			},
			'gender must be M or F'      => static function ( array &$bundle ): void {
				$bundle['participants'][0]['gender'] = 'X';
			},
			'exportedAt must be a valid' => static function ( array &$bundle ): void {
				$bundle['exportedAt'] = 'tomorrow';
			},
			'scheduleMonth-01'           => static function ( array &$bundle ): void {
				unset( $bundle['meetingWeeks'][0]['scheduleMonth'] );
			},
		);
		foreach ( $changes as $reason => $change ) {
			$bundle = $this->platform_bundle();
			$change( $bundle );
			try {
				Migration_Import::validate_bundle( $bundle );
				self::fail( 'This should have been refused.' );
			} catch ( \RuntimeException $error ) {
				self::assertStringContainsString( str_replace( '-01', '', $reason ), $error->getMessage() );
			}
		}

		// The platform sends deferredModules as a list; a map means the same.
		$bundle                    = $this->platform_bundle();
		$bundle['deferredModules'] = array( 'notices' => 12 );
		self::assertSame(
			array(
				array(
					'module' => 'notices',
					'count'  => 12,
				),
			),
			Migration_Import::validate_bundle( $bundle )['deferredModules']
		);
	}

	/** The platform does not say who is a brother: the dry run writes a list, and the import uses it. */
	public function test_a_platform_bundle_on_a_new_site(): void {
		$bundle = $this->platform_bundle();
		$list   = $this->temp_dir . '/people.csv';
		$before = $this->everything();
		$this->assert_refused( $bundle, 'New people (7): they are not marked brother or sister' );

		$dry = $this->import( $bundle, true, array( 'write_people_file' => $list ) );
		self::assertSame( $before, $this->everything() );
		self::assertSame( 0600, fileperms( $list ) & 0777 );
		$csv = (string) file_get_contents( $list );
		self::assertSame( "\xEF\xBB\xBFid,name,gender", strtok( $csv, "\n" ) );
		self::assertStringContainsString( self::EVA . ',"Eva Example",' . "\n", $csv );
		self::assertSame( $list, $dry['peopleFile'] );

		$lines = explode( "\n", trim( $csv ) );
		foreach ( self::GENDERS as $index => $gender ) {
			$lines[ $index + 1 ] .= 'M' === $gender ? 'brother' : 'sister';
		}
		file_put_contents( $list, implode( "\n", $lines ) );
		$options = array( 'people_file' => $list );
		$dry     = $this->import( $bundle, true, $options );
		self::assertSame( array(), $dry['problems'] );
		self::assertSame( $before, $this->everything() );

		$done = $this->import( $bundle, false, $options );
		self::assertSame( $dry['added'], $done['added'] );
		self::assertSame( $dry['notes'], $done['notes'] );
		self::assertSame(
			array(
				'settings'     => 3,
				'groups'       => 2,
				'participants' => 7,
				'meetingWeeks' => 2,
				'meetingParts' => 16,
				'names'        => 15,
			),
			$done['added']
		);

		Congregation_Profile::reset();
		self::assertSame( array( 'Riverside', 'thursday', 'sunday' ), array( Congregation_Profile::values()['congregationName'], Congregation_Profile::values()['midweekMeetingDay'], Congregation_Profile::values()['weekendMeetingDay'] ) );

		// The Coordinator has both groups, as after Groups::create().
		self::assertSame( array( 'Riverside North', 'Riverside South' ), array_column( $this->by_id( 'groups' ), 'label' ) );
		self::assertSame( '2', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_overseer_groups WHERE user_id = 10' ) );

		$people = $this->by_id( 'participants' );
		self::assertSame( self::GENDERS, array_values( array_column( $people, 'gender' ) ) );
		self::assertSame( array( 'Fay van', 'Example' ), array( $people[ self::FAY ]['first_name'], $people[ self::FAY ]['last_name'] ) );
		self::assertSame( '0', $people[ self::GUS ]['active'] );
		// Coordinator is what a login may do. Only Ben and Carl are appointed in the bundle.
		self::assertSame( array( '0', '1', '0' ), array( $people[ self::ALEX ]['is_elder'], $people[ self::BEN ]['is_elder'], $people[ self::CARL ]['is_elder'] ) );
		self::assertSame( '1', $people[ self::CARL ]['is_ministerial_servant'] );
		self::assertIsArray( Security::decrypt_json( (string) $people[ self::EVA ]['private_payload_encrypted'], 'participant.private', self::EVA, (int) $people[ self::EVA ]['group_id'] ) );

		$weeks = array_values( $this->by_id( 'meeting_weeks' ) );
		self::assertSame( array( 'DECEMBER 31', '12', '2026', 'ISAIAH 11-13' ), array( $weeks[0]['week_date'], $weeks[0]['month'], $weeks[0]['year'], $weeks[0]['bible_reading'] ) );
		self::assertSame( array( 'JANUARY 7', '1', '2027', '' ), array( $weeks[1]['week_date'], $weeks[1]['month'], $weeks[1]['year'], $weeks[1]['bible_reading'] ) );
		self::assertSame(
			array(
				'Chairman: chairman Alex',
				'Opening Comments: chairman Alex',
				'Treasures From God’s Word: speaker Ben',
				'Spiritual Gems: speaker Carl',
				'Bible Reading: student Dan',
				'Starting a Conversation: assistant Fay van',
				'Starting a Conversation: student Eva',
				'Congregation Bible Study: conductor Ben',
				'Congregation Bible Study: reader Carl',
			),
			$this->names( (string) $weeks[0]['id'] )
		);

		// Nothing is published: not the coming month, and not the month that is over.
		self::assertSame( array( '1' ), $this->db->get_col( 'SELECT DISTINCT is_draft FROM wp_clm_assignments' ) );
		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_schedule_publications' ) );
		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_notifications' ) );
		// Eva's last turn was in the week that is over. A turn that is to come counts from today, as when it is given in WordPress.
		self::assertSame( min( $people[ self::BEN ]['created_at'], '2027-01-07 00:00:00' ), $people[ self::BEN ]['last_assigned_date'] );
		self::assertSame( '2026-12-31 00:00:00', $people[ self::EVA ]['last_assigned_date'] );

		self::assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_clm_mobile_devices' ) );
		$notes = implode( "\n", $done['notes'] );
		foreach ( array(
			'privacy notice was not taken over',
			'People who had read the privacy notice: 3.',
			'2 phones and web apps were not taken over: connect them again.',
			'field_service_reports, records: 12',
			'emergency_records_encrypted, records: 4',
			'does not read: fieldServiceReports 2, notices 1.',
			'Weekend parts not taken over: 2.',
			'coordinator, secretary or group overseer in the bundle: 1.',
			'more than two names (1), whose last word was taken as the last name: ' . self::FAY,
			'are a draft',
		) as $note ) {
			self::assertStringContainsString( $note, $notes );
		}

		$audits = $this->db->get_results( 'SELECT * FROM wp_clm_audit_log' );
		self::assertCount( 7, array_keys( array_column( $audits, 'action_name' ), 'participant.create', true ) );
		self::assertCount( 2, array_keys( array_column( $audits, 'action_name' ), 'group.create', true ) );
		self::assertCount( 1, array_keys( array_column( $audits, 'action_name' ), 'migration.bundle_imported', true ) );
		foreach ( array( bin2hex( $this->key ), str_repeat( 'a', 64 ), 'Eva Example' ) as $private ) {
			self::assertStringNotContainsString( $private, (string) wp_json_encode( array( $audits, $done ) ) );
		}
		self::assertFalse( $this->db->suppressed );
	}

	/** What this site has stays as it is; a newer bundle adds only what is new. */
	public function test_a_newer_bundle_only_adds(): void {
		$bundle = $this->complete_bundle();
		$this->import( $bundle );
		// Since then, in WordPress: Eva became a brother's helper in the other group, Ben lost a part and the name was corrected.
		$this->db->query( "UPDATE wp_clm_participants SET gender = 'M', last_name = 'Sample', group_id = 2 WHERE id = '" . self::EVA . "'" );
		$this->db->query( "DELETE FROM wp_clm_assignments WHERE participant_id = '" . self::BEN . "'" );
		$this->db->query( "UPDATE wp_clm_settings SET setting_value = '\"Riverside West\"' WHERE setting_key = 'congregationName'" );
		$this->db->query( "UPDATE wp_clm_meeting_parts SET title = 'Local Needs: Kindness' WHERE title = 'Local Needs'" );
		$before = $this->everything();

		// The same bundle again, and an older one.
		$this->assert_refused( $bundle, 'is not newer' );
		$bundle['exportedAt'] = '2027-01-01T00:00:00.000Z';
		$this->assert_refused( $bundle, 'is not newer' );

		$bundle['exportedAt']                   = '2027-01-02T11:00:00.000Z';
		$bundle['participants'][1]['active']    = false;
		$bundle['participants'][1]['roleKind']  = 'publisher';
		$bundle['participants'][]               = array(
			'participantUid' => 'new-person-0001',
			'displayName'    => 'Hal Example',
			'gender'         => 'M',
			'groupLabel'     => ' riverside  NORTH ',
		) + $bundle['participants'][3];
		$week                                   = array(
			'weekUid'     => 'new-week-000001',
			'weekDate'    => 'January 11–17',
			'meetingDate' => '2027-01-14',
			'weekendDate' => '2027-01-17',
		) + $bundle['meetingWeeks'][1];
		$bundle['meetingWeeks'][]               = $week;
		$bundle['meetingParts'][]               = array(
			'partUid'                => 'new-part-000001',
			'weekUid'                => 'new-week-000001',
			'assignedParticipantUid' => 'new-person-0001',
		) + $bundle['meetingParts'][4];
		$dry = $this->import( $bundle, true );
		self::assertSame( array(), $dry['problems'] );
		self::assertSame(
			array(
				'setting congregationName',
				'person ' . self::BEN . ': active, elder',
				'person ' . self::EVA . ': name, group, gender',
			),
			array_slice( $dry['differences'], 0, 3 )
		);
		self::assertStringContainsString( 'part ', $dry['differences'][3] );
		self::assertStringNotContainsString( 'Kindness', implode( '', $dry['differences'] ) );
		self::assertSame( $before, $this->everything() );

		$done = $this->import( $bundle );
		self::assertSame( array( 0, 0, 1, 1, 1, 1 ), array_values( $done['added'] ) );
		$after = $this->everything();
		foreach ( array( 'participants', 'groups', 'meeting_weeks', 'meeting_parts', 'assignments' ) as $table ) {
			self::assertSame( $before[ 'wp_clm_' . $table ], array_slice( $after[ 'wp_clm_' . $table ], 0, count( $before[ 'wp_clm_' . $table ] ) ), $table );
		}
		self::assertSame( '1', $this->by_id( 'participants' )['new-person-0001']['group_id'] );
		self::assertSame( array( 'Bible Reading: student Hal' ), $this->names( 'new-week-000001' ) );
	}

	/** What an existing site has decides, and the same checks stop a dry run and a real one. */
	public function test_what_stops_an_import(): void {
		$bundle = $this->complete_bundle();
		$week   = 'Week "JANUARY 4" (2027-01-07), part 4';

		$unknown = $bundle;
		$unknown['meetingParts'][13]['partType'] = 'standard';
		$this->assert_refused( $unknown, $week . ', type "standard" in "treasures": WordPress does not know this part.' );
		$unknown = $bundle;
		$unknown['meetingParts'][13]['section'] = 'songs';
		$this->assert_refused( $unknown, $week . ', type "bibleReading" in "songs"' );

		$future               = $bundle;
		$future['exportedAt'] = gmdate( 'Y-m-d\TH:i:s\Z', time() + 2 * DAY_IN_SECONDS );
		$this->assert_refused( $future, 'exported in the future' );

		$label                                = $bundle;
		$label['meetingWeeks'][1]['weekDate'] = 'JANUARY 11';
		$this->assert_refused( $label, 'Week "JANUARY 11" (2027-01-07): the heading' );

		$double                                   = $bundle;
		$double['meetingWeeks'][1]['meetingDate'] = '2026-12-30';
		$double['meetingWeeks'][1]['weekDate']    = 'DECEMBER 28';
		$this->assert_refused( $double, 'another week with the same dates' );

		$sister                              = $bundle;
		$sister['participants'][1]['gender'] = 'F';
		$this->assert_refused( $sister, 'New people (1): they are an elder or ministerial servant in the bundle but marked sister: ' . self::BEN );

		$one                                   = $bundle;
		$one['participants'][3]['displayName'] = 'Dan';
		$this->assert_refused( $one, 'have only one name' );

		$loose                                  = $bundle;
		$loose['participants'][4]['groupLabel'] = null;
		$this->assert_refused( $loose, 'New people (1): they have no group. Name one for them with --default-group=<name>: ' . self::EVA );
		$this->assert_refused( $loose, '--default-group is neither', array( 'default_group' => 'Somewhere' ) );
		self::assertSame( array(), $this->import( $loose, true, array( 'default_group' => 'riverside north' ) )['problems'] );

		$this->db->engine = 'MyISAM';
		try {
			$this->import( $bundle, true );
			self::fail( 'Tables that cannot roll back should stop a dry run too.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'InnoDB', $error->getMessage() );
		}
	}

	/** What the platform cannot correct can be left out, and everything that was is named. */
	public function test_skip_unknown(): void {
		$bundle = $this->complete_bundle();
		$hint   = '--skip-unknown imports the rest without them';
		// On the platform, every part that was added by hand is a "standard" one.
		$bundle['meetingParts'][5]['partType'] = 'standard';
		$this->assert_refused( $bundle, 'Week "DECEMBER 28" (2026-12-31), part 5, type "standard" in "ministry": WordPress does not know this part.' );
		$this->assert_refused( $bundle, $hint );

		$bundle['meetingWeeks'][1]['weekDate'] = 'Week of 4 January';
		$bundle['meetingWeeks'][]              = array(
			'weekUid'     => 'same-dates-0001',
			'meetingDate' => '2026-12-30',
		) + $bundle['meetingWeeks'][0];
		$this->assert_refused( $bundle, 'Week "Week of 4 January" (2027-01-07): the heading' );
		self::assertSame( array(), preg_grep( '/--skip-unknown/', $this->import( $this->complete_bundle(), true )['notes'] ) );

		$options = array( 'skip_unknown' => true );
		$dry     = $this->import( $bundle, true, $options );
		$done    = $this->import( $bundle, false, $options );
		self::assertSame( array(), $dry['problems'] );
		self::assertSame( $dry['notes'], $done['notes'] );
		self::assertSame( array( 3, 2, 7, 1, 7, 7 ), array_values( $done['added'] ) );
		self::assertSame( array( $bundle['meetingWeeks'][0]['weekUid'] ), array_keys( $this->by_id( 'meeting_weeks' ) ) );
		$notes = implode( "\n", $done['notes'] );
		foreach ( array(
			// The part with two names, and the nine parts and six names of the week in January.
			'Left out with --skip-unknown: weeks 2, parts 10, names 8.',
			'Left out: Week "DECEMBER 28" (2026-12-31), part 5, type "standard" in "ministry"',
			'Left out: Week "Week of 4 January" (2027-01-07): the heading',
			'Left out: Week "DECEMBER 28" (2026-12-30): the bundle has another week with the same dates.',
		) as $note ) {
			self::assertStringContainsString( $note, $notes );
		}
	}

	/** Auto-fill must not offer a part to somebody the congregation's own ratings keep from it. */
	public function test_parts_have_the_rating_of_their_type(): void {
		$this->db->insert(
			'wp_clm_settings',
			array(
				'setting_key'   => 'partTypeMinRatings',
				'setting_value' => '{"gems":5,"conversation":3}',
				'is_encrypted'  => 0,
				'updated_by'    => 10,
				'updated_at'    => '2026-12-31 00:00:00',
			)
		);
		$this->import( $this->complete_bundle() );
		$ratings = array_column( $this->by_id( 'meeting_parts' ), 'min_rating', 'part_type' );
		ksort( $ratings );
		self::assertSame(
			array(
				'bibleReading'    => '2',
				'cbs'             => '5',
				'chairman'        => '4',
				'conversation'    => '3',
				'gems'            => '5',
				'localNeeds'      => '4',
				'openingComments' => '3',
				'talk'            => '4',
			),
			$ratings
		);
	}

	/** Somebody WordPress has keeps every value, also with a name in a week that is added. */
	public function test_existing_people_in_an_added_week(): void {
		$this->put_group( 1, 'Riverside North' );
		$this->put_group( 2, 'Riverside South' );
		foreach ( array(
			array( self::BEN, 'Ben', 'F', 1, 0 ),
			array( self::CARL, 'Carl', 'M', 0, 1 ),
			array( self::EVA, 'Eva', 'F', 0, 0 ),
			array( self::ALEX, 'Alex', 'M', 1, 0 ),
			array( '00000004-0000-4000-8000-000000000004', 'Dan', 'M', 0, 1 ),
		) as [ $id, $name, $gender, $elder, $servant ] ) {
			$this->put(
				'participants',
				array(
					'id'                     => $id,
					'group_id'               => in_array( $name, array( 'Carl', 'Dan' ), true ) ? 2 : 1,
					'first_name'             => $name,
					'last_name'              => 'Example',
					'gender'                 => $gender,
					'is_elder'               => $elder,
					'is_ministerial_servant' => $servant,
					'last_assigned_date'     => '2026-01-01 00:00:00',
				)
			);
		}
		$before = $this->by_id( 'participants' );
		$dry    = $this->import( $this->complete_bundle(), true );
		self::assertSame(
			array(
				// Alex is coordinator in the bundle, which says nothing about being an elder.
				'person ' . self::BEN . ': gender',
				'person 00000004-0000-4000-8000-000000000004: ministerialServant',
			),
			$dry['differences']
		);
		$this->import( $this->complete_bundle() );
		self::assertContains( 'Spiritual Gems: speaker Carl', $this->names( '00000065-0000-4000-8000-000000000065' ) );
		$after = $this->by_id( 'participants' );
		self::assertSame( $before, array_intersect_key( $after, $before ) );
		self::assertSame( '2026-12-31 00:00:00', $after[ self::FAY ]['last_assigned_date'] );
	}

	/** The operator's list corrects what the bundle says. */
	public function test_the_people_file_wins_over_the_bundle(): void {
		$bundle                              = $this->complete_bundle();
		$bundle['participants'][4]['gender'] = 'M';

		$list = $this->temp_dir . '/people.csv';
		file_put_contents( $list, "id,name,gender\n" . self::EVA . ",Eva Example,sister\n" );
		chmod( $list, 0600 );
		$this->import( $bundle, false, array( 'people_file' => $list ) );
		self::assertSame( self::GENDERS, array_values( array_column( $this->by_id( 'participants' ), 'gender' ) ) );
	}

	/** A group name is checked in the dry run too, and never cut: two groups could become one. */
	public function test_group_names(): void {
		foreach ( array( '<North>', 'North <1>' ) as $label ) {
			$bundle                                  = $this->complete_bundle();
			$bundle['participants'][4]['groupLabel'] = $label;
			$this->assert_refused( $bundle, 'New people (1): they belong to a group whose name WordPress would change' );
		}
		// A mark nobody can see is no other group.
		$bundle['participants'][4]['groupLabel'] = "Riverside\u{200E} North";
		self::assertSame( 2, $this->import( $bundle )['added']['groups'] );
		self::assertSame( array( 'Riverside North', 'Riverside South' ), array_column( $this->by_id( 'groups' ), 'label' ) );
	}

	/** What a part or a week has in the bundle and not in WordPress is said. */
	public function test_notes_about_marks_and_names_without_a_place(): void {
		$bundle = $this->complete_bundle();
		foreach ( array( 'cancelled', 'circuitVisit', 'rescheduled', 'archived' ) as $index => $flag ) {
			$bundle['meetingWeeks'][ $index % 2 ][ $flag ] = true;
		}
		// Opening comments with a second name, a Bible reading with one, and comments by somebody other than the chairman.
		$bundle['meetingParts'][1]['assistantParticipantUid'] = self::GUS;
		$bundle['meetingParts'][4]['assistantParticipantUid'] = self::GUS;
		$bundle['meetingParts'][10]['assignedParticipantUid'] = self::GUS;

		$notes = implode( "\n", $this->import( $bundle )['notes'] );
		foreach ( array(
			'Weeks (1) added without the mark "cancelled"',
			'Weeks (1) added without the mark "a circuit visit"',
			'Weeks (1) added without the mark "moved to another day"',
			'Weeks (1) added without the mark "archived"',
			'no place for them in WordPress (3): ',
			'Week "DECEMBER 28" (2026-12-31), part 1;',
			'Week "DECEMBER 28" (2026-12-31), part 4',
			'Week "JANUARY 4" (2027-01-07), part 1',
		) as $note ) {
			self::assertStringContainsString( $note, $notes );
		}
	}

	/** What is wrong in WordPress itself stops both runs. */
	public function test_what_wordpress_has_can_stop_an_import(): void {
		$bundle = $this->complete_bundle();
		$this->put_group( 1, 'Riverside North' );
		$this->put_group( 2, 'riverside  NORTH' );
		$this->assert_refused( $bundle, 'New people (3): they belong to a group whose name two active groups in WordPress have' );

		$this->db->query( "UPDATE wp_clm_groups SET label = 'Riverside South' WHERE id = 2" );
		$this->put(
			'participants',
			array(
				'id'         => self::BEN,
				'group_id'   => 0,
				'first_name' => 'Ben',
				'last_name'  => 'Example',
				'gender'     => 'M',
			)
		);
		$this->assert_refused( $bundle, 'Person ' . self::BEN . ' has a part in the bundle but no group in WordPress.' );
		$this->db->query( 'UPDATE wp_clm_participants SET group_id = 1' );

		$this->put(
			'meeting_weeks',
			array(
				'id'            => 'own-week',
				'week_date'     => 'MARCH 4',
				'bible_reading' => '',
				'month'         => 3,
				'year'          => 2027,
			)
		);
		$this->put(
			'meeting_parts',
			array(
				'id'              => $bundle['meetingParts'][4]['partUid'],
				'meeting_week_id' => 'own-week',
				'section'         => 'treasures',
				'part_number'     => 4,
				'title'           => 'Bible Reading',
				'part_type'       => 'bibleReading',
			)
		);
		$this->assert_refused( $bundle, 'part 4: WordPress already uses the id of this part in another week.' );
	}

	/** Each kind of record needs the right that its own screen needs. */
	public function test_each_record_needs_its_right(): void {
		$this->put_group( 1, 'Riverside North' );
		$this->db->query( 'UPDATE wp_clm_overseer_groups SET user_id = 12' );
		$GLOBALS['clm_test_current_user_id'] = 12;
		foreach ( array(
			Capabilities::MANAGE_GROUP_MEMBERS   => 'add people',
			Capabilities::MANAGE_ACCESS          => 'create groups',
			Capabilities::MANAGE_MEETING_PROGRAM => 'add meeting weeks',
		) as $capability => $what ) {
			$GLOBALS['clm_test_user_can_overrides'] = array( 12 => array_fill_keys( array( $capability, ...Capabilities::aliases_for( $capability ) ), false ) );
			$this->forget();
			$this->assert_refused( $this->complete_bundle(), sprintf( 'lacks %s, which is needed to %s.', $capability, $what ) );
		}
	}

	/** A right that is taken away while the import waits for its turn no longer counts. */
	public function test_a_right_taken_away_meanwhile(): void {
		$before                 = $this->everything();
		$this->db->before_query = static function ( string $sql ): void {
			if ( 'BEGIN' === $sql ) {
				$GLOBALS['clm_test_user_can_overrides'] = array( 10 => array( Capabilities::MANAGE_SECURITY => false ) );
			}
		};
		try {
			$this->import( $this->complete_bundle() );
			self::fail( 'The import should have been refused.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'lacks ' . Capabilities::MANAGE_SECURITY, $error->getMessage() );
		}
		self::assertSame( $before, $this->everything() );
	}

	/** The file that was checked is the file that is read, and a key file belongs to the operator. */
	public function test_the_opened_file_is_the_checked_one(): void {
		$read = new \ReflectionMethod( Migration_Import::class, 'read_file' );
		$file = $this->temp_dir . '/transfer.key';
		file_put_contents( $file, 'checked' );
		file_put_contents( $file . '.other', 'another' );
		chmod( $file, 0600 );
		chmod( $file . '.other', 0600 );
		// Stand-ins for two PHP functions, in the plugin's namespace and this process only.
		// phpcs:ignore Squiz.PHP.Eval.Discouraged
		eval( 'namespace CLM\OverseerSuite; function posix_geteuid(): int { return \posix_geteuid() + ( $GLOBALS["clm_test_other_user"] ?? 0 ); } function fopen( string $path, string $mode ) { if ( isset( $GLOBALS["clm_test_swap"] ) ) { rename( $GLOBALS["clm_test_swap"], $path ); } return \fopen( $path, $mode ); }' );
		self::assertSame( 'checked', $read->invoke( null, $file, 100, 'Key file', true ) );

		$refused = static function ( string $reason ) use ( $read, $file ): void {
			try {
				$read->invoke( null, $file, 100, 'Key file', true );
				self::fail( 'This should have been refused.' );
			} catch ( \RuntimeException $error ) {
				self::assertStringContainsString( $reason, $error->getMessage() );
			}
		};
		$GLOBALS['clm_test_other_user'] = 1;
		$refused( 'must belong to the account that runs this command' );
		$GLOBALS['clm_test_other_user'] = 0;
		$GLOBALS['clm_test_swap']       = $file . '.other';
		$refused( 'changed while it was being opened' );
		unset( $GLOBALS['clm_test_other_user'], $GLOBALS['clm_test_swap'] );
	}

	/** The same name under another id may be the same person typed in by hand. */
	public function test_people_with_the_same_name(): void {
		$this->put_group( 4, 'RIVERSIDE north' );
		$this->put(
			'participants',
			array(
				'id'         => 'typed-by-hand',
				'group_id'   => 4,
				'first_name' => 'eva',
				'last_name'  => 'EXAMPLE',
				'gender'     => 'F',
			)
		);
		$bundle = $this->complete_bundle();
		$this->assert_refused( $bundle, self::EVA . ' (typed-by-hand)' );
		$done = $this->import( $bundle, false, array( 'allow_same_names' => true ) );
		self::assertSame( 7, $done['added']['participants'] );
		// The group with that name is used, not a second one.
		self::assertSame( 1, $done['added']['groups'] );
		self::assertSame( '4', $this->by_id( 'participants' )[ self::ALEX ]['group_id'] );
	}

	/** A list that belongs to another bundle, or to somebody else, changes nobody. */
	#[DataProvider( 'bad_people_files' )]
	public function test_bad_people_files( string $contents, int $mode, string $reason ): void {
		$list = $this->temp_dir . '/people.csv';
		file_put_contents( $list, $contents );
		chmod( $list, $mode );
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( $reason );
		$this->import( $this->platform_bundle(), true, array( 'people_file' => $list ) );
	}

	/** @return array<string,array{string,int,string}> */
	public static function bad_people_files(): array {
		$eva = self::EVA . ',Eva Example,';
		return array(
			'for others to read' => array( "id,name,gender\n{$eva}sister\n", 0644, 'chmod 0600' ),
			'other columns'      => array( "id,gender,name\n", 0600, 'id,name,gender' ),
			'unknown person'     => array( "id,name,gender\nsomebody-else,Eva Example,sister\n", 0600, 'Line 2' ),
			'lines mixed up'     => array( "id,name,gender\n" . self::BEN . ",Eva Example,sister\n", 0600, 'Line 2' ),
			'twice'              => array( "id,name,gender\n{$eva}sister\n{$eva}brother\n", 0600, 'Line 3' ),
			'another word'       => array( "id,name,gender\n{$eva}yes\n", 0600, 'brother or sister' ),
		);
	}

	/** Settings that are stored stay, a week is known by its dates also under the heading of another weekday, and days do not move under schedules WordPress has. */
	public function test_settings_and_weeks_wordpress_has(): void {
		$this->put(
			'meeting_weeks',
			array(
				'id'            => 'own-week',
				'week_date'     => 'JANUARY 5',
				'bible_reading' => 'ISAIAH 14-16',
				'month'         => 1,
				'year'          => 2027,
			)
		);
		$this->db->insert(
			'wp_clm_settings',
			array(
				'setting_key'   => 'scheduleArchivedMonths',
				'setting_value' => '["2026-12"]',
				'is_encrypted'  => 0,
				'updated_by'    => 10,
				'updated_at'    => '2026-12-31 00:00:00',
			)
		);
		$midweek = Congregation_Profile::values()['midweekMeetingDay'];
		$bundle  = $this->complete_bundle();

		$bundle['sourceSite']['midweekMeetingDay'] = 'friday';
		$done                                      = $this->import( $bundle );
		Congregation_Profile::reset();
		self::assertSame( $midweek, Congregation_Profile::values()['midweekMeetingDay'] );
		self::assertSame( 'Riverside', Congregation_Profile::values()['congregationName'] );
		self::assertSame( array( 'own-week' ), array_keys( $this->by_id( 'meeting_weeks' ) ) );
		self::assertSame( array( 'week own-week: bibleReading' ), array_values( array_filter( $this->import( array( 'exportedAt' => '2027-01-02T10:00:00Z' ) + $this->with_reading( $bundle ), true )['differences'], static fn( string $line ): bool => str_starts_with( $line, 'week' ) ) ) );
		$notes = implode( "\n", $done['notes'] );
		self::assertStringContainsString( 'meeting days were not taken over', $notes );
		self::assertStringContainsString( 'Weeks (1) not added, because their month is archived in WordPress: DECEMBER 28.', $notes );
	}

	/**
	 * @param array<string,mixed> $bundle
	 * @return array<string,mixed>
	 */
	private function with_reading( array $bundle ): array {
		$bundle['meetingWeeks'][1]['bibleReading'] = 'JEREMIAH 1-3';
		return $bundle;
	}

	/** A refused write undoes everything, and no row reaches the message or the log. */
	#[DataProvider( 'tables_written' )]
	public function test_nothing_half_done( string $table ): void {
		$before                 = $this->everything();
		$this->db->failWritesTo = $table;
		$this->db->writeError   = "Data too long: 'Eva Example'";
		$written                = 0;
		$this->db->before_query = function ( string $sql ) use ( &$written ): void {
			if ( 1 === preg_match( '/^\s*(?:INSERT|UPDATE)\b/', $sql ) ) {
				++$written;
				self::assertTrue( $this->db->suppressed, 'wpdb would put the row in the error log.' );
				self::assertCount( 2, $this->db->locks, 'The access lock and the lock of the support lists.' );
			}
		};
		try {
			$this->import( $this->complete_bundle() );
			self::fail( 'The refused write should have stopped the import.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringNotContainsString( 'Example', $error->getMessage() );
		}
		self::assertGreaterThan( 0, $written );
		self::assertSame( array(), $this->db->locks );
		$this->db->failWritesTo = '';
		self::assertSame( $before, $this->everything() );
		self::assertFalse( $this->db->suppressed );
		// A second try works.
		self::assertSame( 7, $this->import( $this->complete_bundle() )['added']['participants'] );
	}

	/** A connection that is lost takes the whole import with it: wpdb must not go on with the rest on a new one. */
	#[DataProvider( 'moments_of_loss' )]
	public function test_a_lost_connection( string $at, string $message ): void {
		$before                     = $this->everything();
		$this->db->dbh              = new \stdClass();
		$this->db->dropConnectionAt = $at;
		try {
			$this->import( $this->complete_bundle() );
			self::fail( 'The import should have stopped.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( $message, $error->getMessage() );
		}
		self::assertSame( '', $this->db->dropConnectionAt, 'The connection dropped.' );
		self::assertSame( $before, $this->everything() );
		// Later commands connect again as always, and a second try is not refused.
		self::assertSame( 5, $this->db->reconnect_retries );
		self::assertFalse( has_filter( 'wp_die_handler' ) );
		self::assertSame( 7, $this->import( $this->complete_bundle() )['added']['participants'] );
	}

	/** @return array<string,array{string,string}> */
	public static function moments_of_loss(): array {
		return array(
			'looking'   => array( '/SELECT id,label FROM/', 'Nothing was imported.' ),
			'a name'    => array( '/INSERT INTO wp_clm_assignments /', 'Nothing was imported.' ),
			'the audit' => array( "/INSERT INTO wp_clm_audit_log .*bundle_imported/", 'Nothing was imported.' ),
			'the end'   => array( '/^COMMIT/', 'did not confirm the end of the import' ),
		);
	}

	/** Where WordPress connects again all the same, nothing more is written, so the bundle can be imported again. */
	public function test_a_replaced_connection(): void {
		foreach ( array(
			'SELECT id,label FROM'            => 0,
			'INSERT INTO wp_clm_settings '    => 1,
			'INSERT INTO wp_clm_assignments ' => 1,
		) as $at => $stored ) {
			$this->new_site();
			$this->db->dbh               = new \stdClass();
			$this->db->always_reconnects = true;
			$before                      = array_sum( array_map( 'count', $this->everything() ) );
			$this->db->dropConnectionAt  = '/' . $at . '/';
			try {
				$this->import( $this->complete_bundle() );
				self::fail( 'The import should have stopped.' );
			} catch ( \RuntimeException $error ) {
				self::assertStringContainsString( 'Look in WordPress whether something was saved', $error->getMessage() );
			}
			self::assertSame( $before + $stored, array_sum( array_map( 'count', $this->everything() ) ), $at );
			self::assertNull( $this->db->get_var( "SELECT setting_key FROM wp_clm_settings WHERE setting_key LIKE 'migration%'" ) );
		}
	}

	/** @return array<string,array{string}> */
	public static function tables_written(): array {
		return array(
			'people' => array( 'clm_participants' ),
			'names'  => array( 'clm_assignments' ),
			'audit'  => array( 'clm_audit_log' ),
		);
	}

	/** What the plugin exports, another site of the plugin imports without questions. */
	public function test_export_of_one_site_into_another(): void {
		$this->import( $this->complete_bundle() );
		$people = $this->by_id( 'participants' );
		$weeks  = $this->by_id( 'meeting_weeks' );
		$parts  = $this->by_id( 'meeting_parts' );
		$names  = array_map( array( $this, 'names' ), array_keys( $weeks ) );
		$file   = $this->temp_dir . '/export.enc';
		Migration_Export::export_to_file( $file, $this->key );

		$this->new_site();
		$done = Migration_Import::import_from_file( $file, bin2hex( $this->key ) );
		self::assertSame( array(), $done['problems'] );
		$bare = static fn( array $rows ): array => array_map( static fn( array $row ): array => array_diff_key( $row, array_flip( array( 'private_payload_encrypted', 'created_at', 'updated_at', 'group_id' ) ) ), $rows );
		self::assertSame( $bare( $people ), $bare( $this->by_id( 'participants' ) ) );
		self::assertSame( $bare( $weeks ), $bare( $this->by_id( 'meeting_weeks' ) ) );
		self::assertSame( $bare( $parts ), $bare( $this->by_id( 'meeting_parts' ) ) );
		self::assertSame( $names, array_map( array( $this, 'names' ), array_keys( $weeks ) ) );
		// A module without records was not left out.
		self::assertStringNotContainsString( 'records: 0', implode( "\n", $done['notes'] ) );
	}

	/** The command says what was left out, and a dry run that found a problem fails. */
	public function test_the_command(): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- A stand-in for WP-CLI, in this process only.
			eval( 'final class WP_CLI { public static array $said = array(); public static function __callStatic( string $kind, array $said ): void { self::$said[] = $kind . ": " . $said[0]; if ( "error" === $kind ) { throw new \LogicException( $said[0] ); } } }' );
		}
		$key = $this->temp_dir . '/transfer.key';
		file_put_contents( $key, bin2hex( $this->key ) );
		chmod( $key, 0600 );
		$run = static function ( array $arguments ): string {
			\WP_CLI::$said = array();
			try {
				Migration_Import::import_command( array(), $arguments );
			} catch ( \LogicException ) {
				// WP-CLI ends the process here.
			}
			return implode( "\n", \WP_CLI::$said );
		};

		$said = $run(
			array(
				'in'       => $this->bundle_file( $this->platform_bundle() ),
				'key-file' => $key,
				'dry-run'  => true,
			)
		);
		self::assertStringContainsString( 'nothing was changed', $said );
		self::assertStringContainsString( 'connect them again', $said );
		self::assertStringContainsString( 'error: The import cannot run yet.', $said );

		$said = $run(
			array(
				'in'       => $this->bundle_file( $this->complete_bundle() ),
				'key-file' => $key,
			)
		);
		self::assertStringContainsString( 'participants: 7', $said );
		self::assertStringContainsString( 'success: The bundle was imported.', $said );
		self::assertStringNotContainsString( 'Example', $said );
		$this->new_site();
		$bundle                                = $this->complete_bundle();
		$bundle['meetingParts'][5]['partType'] = 'standard';
		$said                                  = $run(
			array(
				'in'           => $this->bundle_file( $bundle ),
				'key-file'     => $key,
				'dry-run'      => true,
				'skip-unknown' => true,
			)
		);
		self::assertStringContainsString( 'Left out with --skip-unknown: weeks 0, parts 1, names 2.', $said );
		self::assertStringContainsString( 'success: The import can run.', $said );
		self::assertStringContainsString( 'error: Unknown option', $run( array( 'people' => 'x' ) ) );
	}
}
