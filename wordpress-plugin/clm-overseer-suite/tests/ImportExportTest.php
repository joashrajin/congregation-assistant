<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Import_Export;
use PHPUnit\Framework\TestCase;

if (! function_exists('sanitize_textarea_field')) {
	function sanitize_textarea_field(mixed $value): string {
		return trim(strip_tags((string) $value));
	}
}

if (! function_exists('wp_normalize_path')) {
	function wp_normalize_path(string $path): string {
		return str_replace('\\', '/', $path);
	}
}

final class ImportExportWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var list<array<string,mixed>> */
	public array $rows = array();
	/** @var list<list<array<string,mixed>>> */
	public array $resultSets = array();
	/** @var array<string,mixed>|null */
	public ?array $row = null;
	/** @var list<array<string,mixed>|null> */
	public array $rowResults = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<string> */
	public array $resultEntryErrors = array();
	/** @var list<array<mixed>> */
	public array $preparedArgs = array();
	/** @var list<string> */
	public array $transactionStates = array();
	/** @var list<int|false> */
	public array $queryResults = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var list<array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();
	/** @var list<array{table:string,where:array<string,mixed>}> */
	public array $deletes = array();
	/** @var list<array{operation:string,table:string,data:array<string,mixed>}> */
	public array $writeEvents = array();
	public bool $failResults = false;
	/** @var list<int> */
	public array $userGroupIds = array();
	/** @var list<int> */
	public array $activeGroupIds = array();
	public bool $failUserGroupRead = false;
	public bool $failActiveGroupRead = false;
	public int $getColCalls = 0;
	public mixed $varResult = null;
	/** @var array<string,mixed>|null */
	public ?array $lastTerritoryState = null;
	/** @var array<string,mixed>|null */
	public ?array $currentCycle = null;

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedArgs[] = $args;
		return $query;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results(string $query, string $output): ?array {
		unset($output);
		$this->queries[] = $query;
		$this->resultEntryErrors[] = $this->last_error;
		$this->last_error = $this->failResults ? 'forced export failure' : '';
		return $this->failResults ? null : (array_shift($this->resultSets) ?? $this->rows);
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output): ?array {
		unset($output);
		$this->queries[] = $query;
		$this->last_error = '';
		$args = $this->preparedArgs[array_key_last($this->preparedArgs)] ?? array();
		$table = (string) ($args[0] ?? '');
		if (str_contains($query, 'SELECT id,group_id,allocation_type,allocation_group_id,allocation_purpose')) {
			return $this->lastTerritoryState;
		}
		if (str_contains($query, 'SELECT id, group_id, status, is_exception') && str_contains($table, 'territories')) {
			return $this->lastTerritoryState;
		}
		if (str_contains($table, 'territory_allocation_cycles')) {
			return $this->currentCycle;
		}
		if (str_contains($table, 'territory_map_cards') && str_contains($query, 'card_payload_encrypted')) {
			return null;
		}
		if ($this->rowResults !== array()) {
			$row = array_shift($this->rowResults);
			if (is_array($row) && str_contains($table, 'territories') && isset($row['id'])) {
				$this->lastTerritoryState = array_merge(
					array(
						'group_id' => 7,
						'allocation_type' => 'unassigned',
						'allocation_group_id' => null,
						'allocation_purpose' => 'field_service',
						'allocation_assigned_date' => null,
						'allocation_estimated_completion_date' => null,
						'number' => 1,
						'locality' => 'Imported territory',
						'status' => 'active',
						'is_exception' => 0,
					),
					$row
				);
			}
			return $row;
		}
		return $this->row;
	}

	/** @return list<int>|null */
	public function get_col(string $query): ?array {
		$this->queries[] = $query;
		++$this->getColCalls;
		$this->last_error = '';
		if (str_contains($query, 'SELECT og.group_id')) {
			if ($this->failUserGroupRead) {
				$this->last_error = 'forced user scope read failure';
				return null;
			}
			return $this->userGroupIds;
		}
		if (str_contains($query, 'SELECT id FROM %i WHERE active = 1')) {
			if ($this->failActiveGroupRead) {
				$this->last_error = 'forced active group read failure';
				return null;
			}
			return $this->activeGroupIds;
		}
		if (str_contains($query, 'SELECT id FROM %i WHERE id IN (') && str_contains($query, 'FOR UPDATE')) {
			return $this->activeGroupIds;
		}
		return array();
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		$args = $this->preparedArgs[array_key_last($this->preparedArgs)] ?? array();
		if (str_contains($query, 'UPDATE %i SET status = %s,current_slot = NULL') && is_array($this->currentCycle)) {
			$this->currentCycle['status'] = (string) ($args[1] ?? 'cancelled');
			$this->currentCycle['current_slot'] = null;
			$this->currentCycle['row_version'] = (int) ($this->currentCycle['row_version'] ?? 1) + 1;
			return 1;
		}
		return array_shift($this->queryResults) ?? 0;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		$this->last_error = '';
		if (str_contains($query, 'in_transaction')) {
			return array_shift($this->transactionStates) ?? '1';
		}
		return $this->varResult;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data): int {
		$this->inserts[] = array('table' => $table, 'data' => $data);
		$this->writeEvents[] = array('operation' => 'insert', 'table' => $table, 'data' => $data);
		if (str_contains($table, 'territories') && ! str_contains($table, 'territory_')) {
			$this->lastTerritoryState = array_merge(array('allocation_estimated_completion_date' => null), $data);
		}
		if (str_contains($table, 'territory_allocation_cycles')) {
			$this->currentCycle = $data;
		}
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int {
		unset($formats, $whereFormats);
		$this->updates[] = array('table' => $table, 'data' => $data, 'where' => $where);
		$this->writeEvents[] = array('operation' => 'update', 'table' => $table, 'data' => array_merge($data, $where));
		if (str_contains($table, 'territories') && ! str_contains($table, 'territory_')) {
			$this->lastTerritoryState = array_merge($this->lastTerritoryState ?? array(), $data, $where);
		}
		if (str_contains($table, 'territory_allocation_cycles') && is_array($this->currentCycle)) {
			$this->currentCycle = array_merge($this->currentCycle, $data);
		}
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete(string $table, array $where): int {
		$this->deletes[] = array('table' => $table, 'where' => $where);
		$this->writeEvents[] = array('operation' => 'delete', 'table' => $table, 'data' => $where);
		return 1;
	}
}

final class ImportExportTest extends TestCase {
	private static string $migrationDirectory;
	private static bool $ownsMigrationDirectory = false;
	private mixed $originalWpdb;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private int $originalUserId;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalUsers = $GLOBALS['clm_test_users'];
		$this->originalUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['clm_test_current_user_id'] = 950039;
		$GLOBALS['clm_test_users'][950039] = new WP_User(
			950039,
			array(Capabilities::ROLE_COORDINATOR),
			array_fill_keys(Capabilities::coordinator_defaults(), true)
		);
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	protected function tearDown(): void {
		(new ReflectionMethod(Import_Export::class, 'reset_support_import_touches'))->invoke(null);
		$groupCache = new ReflectionProperty(Access::class, 'group_cache');
		$cachedGroups = $groupCache->getValue();
		unset($cachedGroups[950039]);
		$groupCache->setValue(null, $cachedGroups);
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_users'] = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = $this->originalUserId;
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if (defined('CLM_PRIVATE_MIGRATION_DIR')) {
			self::$migrationDirectory = (string) constant('CLM_PRIVATE_MIGRATION_DIR');
			return;
		}
		self::$migrationDirectory = sys_get_temp_dir() . '/clm-private-migration-' . bin2hex(random_bytes(8));
		self::assertTrue(mkdir(self::$migrationDirectory, 0700));
		self::$ownsMigrationDirectory = true;
		define('CLM_PRIVATE_MIGRATION_DIR', self::$migrationDirectory);
	}

	public static function tearDownAfterClass(): void {
		if (self::$ownsMigrationDirectory) {
			foreach (array('legacy.sqlite', 'report.csv') as $filename) {
				$path = self::$migrationDirectory . '/' . $filename;
				if (file_exists($path) || is_link($path)) {
					unlink($path);
				}
			}
			rmdir(self::$migrationDirectory);
		}
		parent::tearDownAfterClass();
	}

	public function test_public_talk_import_uses_the_configured_weekend_day(): void {
		$GLOBALS['clm_test_congregation_profile'] = array('weekendMeetingDay' => 'saturday');
		$method = new ReflectionMethod(Import_Export::class, 'is_weekend_date');

		self::assertTrue($method->invoke(null, '2030-07-06'));
		self::assertFalse($method->invoke(null, '2030-07-07'));
	}

	public function test_support_import_accepts_configurable_stable_role_ids_but_rejects_malformed_values(): void {
		$method = new ReflectionMethod(Import_Export::class, 'support_role');
		self::assertSame('welcomeDesk', $method->invoke(null, 'welcomeDesk'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Support role has an unsupported value.');
		$method->invoke(null, 'not a role');
	}

	public function test_schedule_import_persists_historical_assignment_group_ownership(): void {
		$method = new ReflectionMethod( Import_Export::class, 'import_schedule' );
		$lines  = file( (string) $method->getFileName() );
		self::assertIsArray( $lines );
		$source = implode(
			'',
			array_slice(
				$lines,
				$method->getStartLine() - 1,
				$method->getEndLine() - $method->getStartLine() + 1
			)
		);

		self::assertSame( 2, substr_count( $source, "self::\$known_groups['participants'][ \$participant_id ]" ) );
		self::assertSame( 2, substr_count( $source, "'group_id'" ) );

		$property = new ReflectionClassConstant( Import_Export::class, 'DIRECT_GROUP_TABLES' );
		$direct   = $property->getValue();
		self::assertContains( 'assignments', $direct );
		self::assertContains( 'support_assignments', $direct );
	}

	public function test_legacy_emergency_envelope_is_decrypted_with_node_compatible_derivation(): void {
		$material = 'legacy-test-key-material';
		$key = hash('sha256', 'clm-tool/emergency' . $material, true);
		$iv = str_repeat("\x07", 12);
		$tag = '';
		$ciphertext = openssl_encrypt(
			'{"contactName":"Test","consentAccepted":true}',
			'aes-256-gcm',
			$key,
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			'clm-tool-emergency-v1',
			16
		);
		self::assertIsString($ciphertext);
		$encode = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
		$envelope = json_encode(
			array('v' => 1, 'alg' => 'A256GCM', 'iv' => $encode($iv), 'tag' => $encode($tag), 'data' => $encode($ciphertext)),
			JSON_THROW_ON_ERROR
		);

		$method = new ReflectionMethod(Import_Export::class, 'legacy_decrypt_json');
		$payload = $method->invoke(null, $envelope, $material);

		self::assertSame('Test', $payload['contactName']);
		self::assertTrue($payload['consentAccepted']);
	}

	public function test_legacy_emergency_envelope_is_rejected_before_oversized_json_is_decoded(): void {
		$method = new ReflectionMethod(Import_Export::class, 'legacy_decrypt_json');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('envelope exceeds its byte bound');
		$method->invoke(null, str_repeat('x', 704513), 'legacy-key');
	}

	public function test_legacy_schedule_import_rejects_an_unresolved_week_before_writing(): void {
		if (! class_exists(SQLite3::class)) {
			$this->markTestSkipped('SQLite3 is unavailable.');
		}
		$source = new SQLite3(':memory:');
		self::assertTrue($source->exec('CREATE TABLE meeting_weeks (id TEXT, week_date TEXT, bible_reading TEXT, month INTEGER, year INTEGER, created_at TEXT)'));
		self::assertTrue($source->exec("INSERT INTO meeting_weeks VALUES ('week-bad','not a real week','Psalm 1',7,2030,'2030-01-01 00:00:00')"));
		$db = new ImportExportWpdb();
		$GLOBALS['wpdb'] = $db;

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('has an unresolved date label');
			(new ReflectionMethod(Import_Export::class, 'import_schedule'))->invoke(null, $source, 'error', true);
		} finally {
			$source->close();
			self::assertSame(array(), $db->inserts);
			self::assertSame(array(), $db->updates);
		}
	}

	public function test_legacy_schedule_import_uses_monday_start_support_archive_at_month_boundary(): void {
		if (! class_exists(SQLite3::class)) {
			$this->markTestSkipped('SQLite3 is unavailable.');
		}
		$source = new SQLite3(':memory:');
		self::assertTrue($source->exec('CREATE TABLE meeting_weeks (id TEXT, week_date TEXT, bible_reading TEXT, month INTEGER, year INTEGER, created_at TEXT)'));
		self::assertTrue($source->exec("INSERT INTO meeting_weeks VALUES ('week-archived','SEPTEMBER 3','Ezekiel 1-3',9,2026,'2026-01-01 00:00:00')"));
		$db = new ImportExportWpdb();
		$db->row = array(
			'setting_value' => '["2026-08"]',
			'is_encrypted' => 0,
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('Restore the archived support roster month');
			(new ReflectionMethod(Import_Export::class, 'import_schedule'))->invoke(null, $source, 'error', true);
		} finally {
			$source->close();
			self::assertSame(array(), $db->inserts);
			self::assertSame(array(), $db->updates);
		}
	}

	public function test_legacy_schedule_import_uses_monday_start_support_archive_across_new_year(): void {
		if (! class_exists(SQLite3::class)) {
			$this->markTestSkipped('SQLite3 is unavailable.');
		}
		$source = new SQLite3(':memory:');
		self::assertTrue($source->exec('CREATE TABLE meeting_weeks (id TEXT, week_date TEXT, bible_reading TEXT, month INTEGER, year INTEGER, created_at TEXT)'));
		self::assertTrue($source->exec("INSERT INTO meeting_weeks VALUES ('week-archived','JANUARY 1','Isaiah 1-2',1,2026,'2026-01-01 00:00:00')"));
		$db = new ImportExportWpdb();
		$db->row = array(
			'setting_value' => '["2025-12"]',
			'is_encrypted' => 0,
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('Restore the archived support roster month');
			(new ReflectionMethod(Import_Export::class, 'import_schedule'))->invoke(null, $source, 'error', true);
		} finally {
			$source->close();
			self::assertSame(array(), $db->inserts);
			self::assertSame(array(), $db->updates);
		}
	}

	public function test_preflight_and_merged_validation_surround_the_destination_write_boundary(): void {
		$method = new ReflectionMethod(Import_Export::class, 'import_command');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

		$preflight = strpos($source, 'self::preflight_legacy_support_conflicts( $clm )');
		$fingerprint = strpos($source, 'self::require_unchanged_source_fingerprint( $clm_path, $source_fingerprint )', $preflight ?: 0);
		$access = strpos($source, 'Access::with_provisioning_lock(', $fingerprint ?: 0);
		$support = strpos($source, 'Support_Digest_Lock::with(', $access ?: 0);
		$begin = strpos($source, 'self::begin_destination_transaction()', $support ?: 0);
		$validate = strpos($source, 'self::assert_touched_destination_support_integrity()', $begin ?: 0);
		$commit = strpos($source, 'self::commit_destination_transaction()', $validate ?: 0);
		foreach (array($preflight, $fingerprint, $access, $support, $begin, $validate, $commit) as $position) {
			self::assertIsInt($position);
		}
		self::assertLessThan($fingerprint, $preflight);
		self::assertLessThan($access, $fingerprint);
		self::assertLessThan($support, $access);
		self::assertLessThan($begin, $support);
		self::assertLessThan($validate, $begin);
		self::assertLessThan($commit, $validate);
	}

	public function test_destination_integrity_tracks_updates_and_inserts_but_not_skipped_rows(): void {
		$reset = new ReflectionMethod(Import_Export::class, 'reset_support_import_touches');
		$record = new ReflectionMethod(Import_Export::class, 'record_support_import_touch');
		$touches = new ReflectionProperty(Import_Export::class, 'support_import_touches');
		$reset->invoke(null);
		$record->invoke(null, 'support', 'support-skipped', 'skipped');
		$record->invoke(null, 'support', 'support-updated', 'updated');
		$record->invoke(null, 'talks', 'talk-inserted', 'inserted');

		self::assertSame(array('support-updated' => true), $touches->getValue()['support']);
		self::assertSame(array('talk-inserted' => true), $touches->getValue()['talks']);
	}

	public function test_destination_integrity_rejects_touched_duplicate_support_and_meeting_overlap(): void {
		$this->setDestinationSupportState(
			array('support' => array('support-new' => true)),
			$this->destinationMeetingWeeks(),
			array(
				array('id' => 'support-old', 'meeting_week_id' => 'week-1', 'role' => 'hallAttendant', 'participant_id' => 'participant-1'),
				array('id' => 'support-new', 'meeting_week_id' => 'week-1', 'role' => 'platform', 'participant_id' => 'participant-1'),
			),
			array(),
			array()
		);
		try {
			(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);
			self::fail('Expected the touched duplicate support duty to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('more than one support role', $error->getMessage());
			self::assertStringNotContainsString('week-1', $error->getMessage());
		}

		$this->setDestinationSupportState(
			array('assignments' => array('assignment-new' => true)),
			$this->destinationMeetingWeeks(),
			array(array('id' => 'support-old', 'meeting_week_id' => 'week-1', 'role' => 'platform', 'participant_id' => 'participant-1')),
			array(array('id' => 'assignment-new', 'meeting_part_id' => 'part-old', 'meeting_week_id' => 'week-1', 'participant_id' => 'participant-1', 'role' => 'speaker', 'part_type' => 'talk')),
			array()
		);
		(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);

		$this->setDestinationSupportState(
			array('assignments' => array('assignment-new' => true)),
			$this->destinationMeetingWeeks(),
			array(array('id' => 'support-old', 'meeting_week_id' => 'week-1', 'role' => 'platform', 'participant_id' => 'participant-1')),
			array(array('id' => 'assignment-new', 'meeting_part_id' => 'part-old', 'meeting_week_id' => 'week-1', 'participant_id' => 'participant-1', 'role' => 'chairman', 'part_type' => 'chairman')),
			array()
		);
		try {
			(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);
			self::fail('Expected the touched chairman/support overlap to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('meeting chairman a support duty', $error->getMessage());
			self::assertStringNotContainsString('week-1', $error->getMessage());
		}
	}

	public function test_destination_integrity_rejects_touched_talk_conflicts_and_week_date_changes(): void {
		$this->setDestinationSupportState(
			array('talks' => array('talk-new' => true)),
			$this->destinationMeetingWeeks(),
			array(array('id' => 'support-old', 'meeting_week_id' => 'week-1', 'role' => 'soundControl1', 'participant_id' => 'participant-1')),
			array(),
			array(array('id' => 'talk-new', 'date' => '2030-07-07', 'speaker_participant_id' => 'participant-1', 'status' => 'confirmed', 'is_local' => 1))
		);
		try {
			(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);
			self::fail('Expected the touched talk/support overlap to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('public-talk duty participant a support duty on weekend meeting date 2030-07-07', $error->getMessage());
		}

		$this->setDestinationSupportState(
			array('weeks' => array('week-new' => true)),
			array(
				array('id' => 'week-old', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030),
				array('id' => 'week-new', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030),
			),
			array(),
			array(),
			array()
		);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('more than one meeting week to date 2030-07-04');
		(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);
	}

	public function test_destination_integrity_honors_support_role_meeting_scope(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => $this->scopedSupportRoles(),
		);
		$validate = new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity');

		$this->setDestinationSupportState(
			array('assignments' => array('assignment-new' => true)),
			$this->destinationMeetingWeeks(),
			array(array('id' => 'support-old', 'meeting_week_id' => 'week-1', 'role' => 'weekendonly', 'participant_id' => 'participant-1')),
			array(array('id' => 'assignment-new', 'meeting_part_id' => 'part-1', 'meeting_week_id' => 'week-1', 'participant_id' => 'participant-1')),
			array()
		);
		$validate->invoke(null);
		self::assertCount(4, $GLOBALS['wpdb']->queries);

		$this->setDestinationSupportState(
			array('talks' => array('talk-new' => true)),
			$this->destinationMeetingWeeks(),
			array(array('id' => 'support-old', 'meeting_week_id' => 'week-1', 'role' => 'midweekonly', 'participant_id' => 'participant-1')),
			array(),
			array(array('id' => 'talk-new', 'date' => '2030-07-07', 'speaker_participant_id' => 'participant-1', 'status' => 'confirmed', 'is_local' => 1))
		);
		$validate->invoke(null);
		self::assertCount(4, $GLOBALS['wpdb']->queries);
	}

	public function test_destination_integrity_enforces_public_talk_structure_and_same_date_uniqueness(): void {
		$this->setDestinationSupportState(
			array('talks' => array('talk-bad' => true)),
			$this->destinationMeetingWeeks(),
			array(),
			array(),
			array(array(
				'id' => 'talk-bad',
				'date' => '2030-07-08',
				'speaker_participant_id' => null,
				'chairman_participant_id' => 'participant-1',
				'watchtower_reader_participant_id' => null,
				'status' => 'cancelled',
				'is_local' => 0,
			))
		);
		try {
			(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);
			self::fail('Expected a non-Sunday internal role to fail even when cancelled.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('not the configured weekend meeting day', $error->getMessage());
		}

		$this->setDestinationSupportState(
			array('talks' => array('talk-new' => true)),
			$this->destinationMeetingWeeks(),
			array(),
			array(),
			array(
				array('id' => 'talk-old', 'date' => '2030-07-07', 'speaker_participant_id' => 'participant-1', 'status' => 'confirmed', 'is_local' => 1),
				array('id' => 'talk-new', 'date' => '2030-07-07', 'speaker_participant_id' => null, 'chairman_participant_id' => 'participant-1', 'status' => 'planned', 'is_local' => 0),
			)
		);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('more than one public-talk duty on weekend meeting date 2030-07-07');
		(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);
	}

	public function test_destination_integrity_ignores_cancelled_talks_and_unrelated_existing_defects(): void {
		$this->setDestinationSupportState(
			array('talks' => array('talk-cancelled' => true)),
			$this->destinationMeetingWeeks(),
			array(
				array('id' => 'support-old-a', 'meeting_week_id' => 'week-1', 'role' => 'hallAttendant', 'participant_id' => 'participant-old'),
				array('id' => 'support-old-b', 'meeting_week_id' => 'week-1', 'role' => 'platform', 'participant_id' => 'participant-old'),
				array('id' => 'support-current', 'meeting_week_id' => 'week-2', 'role' => 'soundControl1', 'participant_id' => 'participant-current'),
			),
			array(array('id' => 'assignment-old', 'meeting_part_id' => 'part-old', 'meeting_week_id' => 'week-1', 'participant_id' => 'participant-old')),
			array(array('id' => 'talk-cancelled', 'date' => '2030-07-14', 'speaker_participant_id' => 'participant-current', 'status' => 'cancelled', 'is_local' => 1))
		);

		(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);
		self::assertCount(4, $GLOBALS['wpdb']->queries);
		self::assertContains('wp_clm_public_talks', $GLOBALS['wpdb']->preparedArgs[3]);
	}

	public function test_destination_integrity_fails_closed_on_read_error_and_truncation(): void {
		$this->setDestinationSupportState(
			array('assignments' => array('assignment-new' => true)),
			array(),
			array(),
			array(array('id' => 'assignment-new', 'meeting_part_id' => 'part-skipped', 'meeting_week_id' => 'week-missing', 'participant_id' => 'participant-1')),
			array()
		);
		try {
			(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);
			self::fail('Expected a touched relationship with a missing destination week to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('meeting week that does not exist', $error->getMessage());
			self::assertStringNotContainsString('week-missing', $error->getMessage());
		}

		(new ReflectionProperty(Import_Export::class, 'support_import_touches'))->setValue(null, array(
			'weeks' => array('week-new' => true), 'parts' => array(), 'assignments' => array(), 'support' => array(), 'talks' => array(),
		));
		$db = new ImportExportWpdb();
		$db->failResults = true;
		$GLOBALS['wpdb'] = $db;
		try {
			(new ReflectionMethod(Import_Export::class, 'assert_touched_destination_support_integrity'))->invoke(null);
			self::fail('Expected a failed destination read to abort validation.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('could not be inspected safely', $error->getMessage());
		}

		$db = new ImportExportWpdb();
		$db->resultSets[] = array_fill(0, 50001, array('id' => 'week'));
		$GLOBALS['wpdb'] = $db;
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('exceeds the migration safety bound');
		(new ReflectionMethod(Import_Export::class, 'destination_import_rows'))->invoke(null, 'SELECT bounded rows', 'meeting weeks');
	}

	public function test_source_preflight_rejects_duplicate_week_dates_and_same_week_support_conflicts(): void {
		$source = $this->legacySupportFixture();
		$source->exec("INSERT INTO meeting_weeks VALUES ('week-duplicate','JULY 4',7,2030)");
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::fail('Expected duplicate resolved source dates to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('more than one meeting week to a midweek or weekend meeting date 2030-07-04', $error->getMessage());
		} finally {
			$source->close();
		}

		$source = $this->legacySupportFixture();
		$source->exec("INSERT INTO support_assignments VALUES ('support-1','week-1','hallAttendant','participant-1')");
		$source->exec("INSERT INTO support_assignments VALUES ('support-2','week-1','platform','participant-1')");
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::fail('Expected duplicate same-week support duties to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('more than one support role for the meeting on 2030-07-04', $error->getMessage());
			self::assertStringNotContainsString('week-1', $error->getMessage());
		} finally {
			$source->close();
		}
	}

	public function test_source_preflight_rejects_duplicate_circuit_programs_in_one_monday_start_week(): void {
		$source = $this->legacySupportFixture();
		$source->exec( 'CREATE TABLE congregation_events (id TEXT, type TEXT, start_date TEXT, end_date TEXT)' );
		$source->exec( "INSERT INTO congregation_events VALUES ('visit-1','circuit-visit','2030-08-05','2030-08-07')" );
		$source->exec( "INSERT INTO congregation_events VALUES ('visit-2','circuit-visit','2030-08-11','2030-08-11')" );
		try {
			( new ReflectionMethod( Import_Export::class, 'preflight_legacy_support_conflicts' ) )->invoke( null, $source );
			self::fail( 'Expected duplicate circuit programs in one meeting week to fail.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'More than one legacy circuit visit starts in the meeting week of 2030-08-05', $error->getMessage() );
		} finally {
			$source->close();
		}
	}

	public function test_destination_event_check_rejects_source_to_destination_circuit_week_conflicts(): void {
		$db              = new ImportExportWpdb();
		$db->rows        = array(
			array(
				'id'         => 'destination-visit',
				'start_date' => '2030-08-05',
			),
			array(
				'id'         => 'imported-visit',
				'start_date' => '2030-08-11',
			),
		);
		$GLOBALS['wpdb'] = $db;

		try {
			( new ReflectionMethod( Import_Export::class, 'assert_destination_circuit_visit_integrity' ) )->invoke( null );
			self::fail( 'Expected the merged destination event set to reject a circuit-week conflict.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'More than one destination circuit visit owns the meeting week of 2030-08-05', $error->getMessage() );
		}
		self::assertStringContainsString( 'FOR UPDATE', $db->queries[0] );
	}

	public function test_event_import_defaults_legacy_circuit_program_columns_and_preserves_new_snapshots(): void {
		$import                 = new ReflectionMethod( Import_Export::class, 'import_events' );
		$stats                  = new ReflectionProperty( Import_Export::class, 'stats' );
		$knownIds               = new ReflectionProperty( Import_Export::class, 'known_ids' );
		$affectedGroups         = new ReflectionProperty( Import_Export::class, 'affected_groups' );
		$previousStats          = $stats->getValue();
		$previousKnownIds       = $knownIds->getValue();
		$previousAffectedGroups = $affectedGroups->getValue();
		$legacy                 = new SQLite3( ':memory:' );
		$current                = new SQLite3( ':memory:' );
		$legacy->enableExceptions( true );
		$current->enableExceptions( true );

		try {
			$legacy->exec(
				'CREATE TABLE congregation_events ('
				. 'id TEXT, type TEXT, label TEXT, start_date TEXT, end_date TEXT, notes TEXT, created_at TEXT'
				. ')'
			);
			$legacy->exec(
				'INSERT INTO congregation_events VALUES ('
				. "'legacy-visit','circuit-visit','Legacy visit','2030-08-05','2030-08-11','Legacy notes','2030-01-01 00:00:00'"
				. ')'
			);
			$legacyDestination = new ImportExportWpdb();
			$GLOBALS['wpdb']   = $legacyDestination;
			$import->invoke( null, $legacy, 'error', false );

			self::assertCount( 1, $legacyDestination->inserts );
			self::assertSame( 'legacy-visit', $legacyDestination->inserts[0]['data']['id'] );
			self::assertNull( $legacyDestination->inserts[0]['data']['circuit_overseer_name'] );
			self::assertNull( $legacyDestination->inserts[0]['data']['service_talk_title'] );
			self::assertNull( $legacyDestination->inserts[0]['data']['closing_song_number'] );

			$current->exec(
				'CREATE TABLE congregation_events ('
				. 'id TEXT, type TEXT, label TEXT, start_date TEXT, end_date TEXT, notes TEXT, '
				. 'circuit_overseer_name TEXT, service_talk_title TEXT, closing_song_number INTEGER, created_at TEXT'
				. ')'
			);
			$current->exec(
				'INSERT INTO congregation_events VALUES ('
				. "'current-visit','circuit-visit','Current visit','2030-08-12','2030-08-18','Current notes',"
				. "'Morgan Example','Remain Spiritually Awake',147,'2030-01-02 00:00:00'"
				. ')'
			);
			$currentDestination = new ImportExportWpdb();
			$GLOBALS['wpdb']    = $currentDestination;
			$import->invoke( null, $current, 'error', false );

			self::assertCount( 1, $currentDestination->inserts );
			self::assertSame( 'current-visit', $currentDestination->inserts[0]['data']['id'] );
			self::assertSame( 'Morgan Example', $currentDestination->inserts[0]['data']['circuit_overseer_name'] );
			self::assertSame( 'Remain Spiritually Awake', $currentDestination->inserts[0]['data']['service_talk_title'] );
			self::assertSame( 147, $currentDestination->inserts[0]['data']['closing_song_number'] );
		} finally {
			$stats->setValue( null, $previousStats );
			$knownIds->setValue( null, $previousKnownIds );
			$affectedGroups->setValue( null, $previousAffectedGroups );
			$legacy->close();
			$current->close();
		}
	}

	public function test_source_preflight_rejects_meeting_support_and_public_talk_support_overlaps(): void {
		$source = $this->legacySupportFixture();
		$source->exec("INSERT INTO meeting_parts VALUES ('part-1','week-1','talk')");
		$source->exec("INSERT INTO assignments VALUES ('assignment-1','part-1','participant-1','speaker')");
		$source->exec("INSERT INTO support_assignments VALUES ('support-1','week-1','platform','participant-1')");
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::assertSame(1, $source->querySingle("SELECT COUNT(*) FROM assignments WHERE role = 'speaker'"));
		} finally {
			$source->close();
		}

		$source = $this->legacySupportFixture();
		$source->exec("INSERT INTO meeting_parts VALUES ('part-1','week-1','chairman')");
		$source->exec("INSERT INTO assignments VALUES ('assignment-1','part-1','participant-1','chairman')");
		$source->exec("INSERT INTO support_assignments VALUES ('support-1','week-1','platform','participant-1')");
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::fail('Expected a chairman/support overlap to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('meeting chairman a support duty for the meeting on 2030-07-04', $error->getMessage());
		} finally {
			$source->close();
		}

		$source = $this->legacySupportFixture();
		$source->exec("INSERT INTO support_assignments VALUES ('support-1','week-1','soundControl1','participant-1')");
		$source->exec("INSERT INTO public_talks VALUES ('talk-1','2030-07-07','participant-1','confirmed',1)");
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::fail('Expected a linked local speaker/support overlap to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('public-talk duty participant a support duty on the weekend meeting date 2030-07-07', $error->getMessage());
		} finally {
			$source->close();
		}
	}

	public function test_source_preflight_honors_support_role_meeting_scope(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => $this->scopedSupportRoles(),
		);
		$preflight = new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts');

		$source = $this->legacySupportFixture();
		$source->exec("INSERT INTO meeting_parts VALUES ('part-1','week-1','chairman')");
		$source->exec("INSERT INTO assignments VALUES ('assignment-1','part-1','participant-1','chairman')");
		$source->exec("INSERT INTO support_assignments VALUES ('support-1','week-1','weekendonly','participant-1')");
		try {
			$preflight->invoke(null, $source);
			self::assertSame(1, $source->querySingle("SELECT COUNT(*) FROM support_assignments WHERE role = 'weekendonly'"));
		} finally {
			$source->close();
		}

		$source = $this->legacySupportFixture();
		$source->exec("INSERT INTO support_assignments VALUES ('support-1','week-1','midweekonly','participant-1')");
		$source->exec("INSERT INTO public_talks VALUES ('talk-1','2030-07-07','participant-1','confirmed',1)");
		try {
			$preflight->invoke(null, $source);
			self::assertSame(1, $source->querySingle("SELECT COUNT(*) FROM support_assignments WHERE role = 'midweekonly'"));
		} finally {
			$source->close();
		}
	}

	public function test_source_preflight_enforces_public_talk_structure_before_cancelled_filtering(): void {
		$source = $this->legacySupportFixture();
		$source->exec('ALTER TABLE public_talks ADD COLUMN chairman_participant_id TEXT');
		$source->exec(
			"INSERT INTO public_talks
			 (id,date,speaker_participant_id,status,is_local,chairman_participant_id)
			 VALUES ('talk-1','2030-07-08',NULL,'cancelled',0,'participant-1')"
		);
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::fail('Expected a non-Sunday internal role to fail even when cancelled.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('not the configured weekend meeting day', $error->getMessage());
		} finally {
			$source->close();
		}

		$source = $this->legacySupportFixture();
		$source->exec('ALTER TABLE public_talks ADD COLUMN chairman_participant_id TEXT');
		$source->exec(
			"INSERT INTO public_talks
			 (id,date,speaker_participant_id,status,is_local,chairman_participant_id)
			 VALUES ('talk-1','2030-07-07','participant-1','confirmed',1,'participant-1')"
		);
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::fail('Expected duplicate roles inside one talk to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('more than one duty on 2030-07-07', $error->getMessage());
		} finally {
			$source->close();
		}
	}

	public function test_source_preflight_rejects_same_participant_across_talks_but_cancelled_talks_do_not_block(): void {
		$source = $this->legacySupportFixture();
		$source->exec('ALTER TABLE public_talks ADD COLUMN chairman_participant_id TEXT');
		$source->exec("INSERT INTO public_talks VALUES ('talk-1','2030-07-07','participant-1','confirmed',1,NULL)");
		$source->exec("INSERT INTO public_talks VALUES ('talk-2','2030-07-07',NULL,'planned',0,'participant-1')");
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::fail('Expected duplicate same-date public-talk duties to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('more than one record on weekend meeting date 2030-07-07', $error->getMessage());
		} finally {
			$source->close();
		}

		$source = $this->legacySupportFixture();
		$source->exec("INSERT INTO support_assignments VALUES ('support-1','week-1','soundControl1','participant-1')");
		$source->exec("INSERT INTO public_talks VALUES ('talk-1','2030-07-07','participant-1','cancelled',1)");
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::assertSame(
				1,
				$source->querySingle("SELECT COUNT(*) FROM public_talks WHERE status = 'cancelled'")
			);
		} finally {
			$source->close();
		}
	}

	public function test_source_preflight_ignores_visiting_speaker_links_but_keeps_internal_roles(): void {
		$duties = (new ReflectionMethod(Import_Export::class, 'public_talk_duty_participant_ids'))->invoke(
			null,
			array(
				'is_local' => 0,
				'speaker_participant_id' => 'stale-visiting-link',
				'chairman_participant_id' => 'chairman-1',
				'watchtower_reader_participant_id' => 'reader-1',
			),
			false
		);
		self::assertSame(array('chairman-1', 'reader-1'), $duties);

		$source = $this->legacySupportFixture();
		$source->exec('ALTER TABLE public_talks ADD COLUMN chairman_participant_id TEXT');
		$source->exec("INSERT INTO support_assignments VALUES ('support-1','week-1','soundControl1','participant-1')");
		$source->exec("INSERT INTO public_talks VALUES ('talk-1','2030-07-07','not-a-valid-source-id','confirmed',0,'participant-1')");
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::fail('Expected the visiting talk internal chairman/support overlap to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('public-talk duty participant a support duty', $error->getMessage());
			self::assertStringNotContainsString('not-a-valid-source-id', $error->getMessage());
		} finally {
			$source->close();
		}
	}

	public function test_source_preflight_restores_stats_for_talk_only_and_support_archives(): void {
		$source = $this->legacySupportFixture();
		$source->exec("INSERT INTO public_talks VALUES ('talk-1','2030-07-07','stale-visiting-link','confirmed',0)");
		$stats = new ReflectionProperty(Import_Export::class, 'stats');
		$initial = array('participants' => array('read' => 2, 'inserted' => 0, 'updated' => 0, 'skipped' => 0, 'excluded' => 0));
		$stats->setValue(null, $initial);
		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::assertSame($initial, $stats->getValue());
		} finally {
			$stats->setValue(null, array());
			$source->close();
		}
	}

	public function test_source_preflight_rejects_an_oversized_archive_before_building_maps(): void {
		$source = new SQLite3(':memory:');
		$source->enableExceptions(true);
		$source->exec('CREATE TABLE digits (n INTEGER)');
		$source->exec('INSERT INTO digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
		$source->exec('CREATE TABLE support_assignments (id TEXT, meeting_week_id TEXT, role TEXT, participant_id TEXT)');
		$source->exec(
			"INSERT INTO support_assignments
			 SELECT 'support-' || (a.n + 10*b.n + 100*c.n + 1000*d.n + 10000*e.n),
			        'week','hallAttendant','participant-' || (a.n + 10*b.n + 100*c.n + 1000*d.n + 10000*e.n)
			 FROM digits a CROSS JOIN digits b CROSS JOIN digits c CROSS JOIN digits d CROSS JOIN digits e
			 LIMIT 50001"
		);

		try {
			(new ReflectionMethod(Import_Export::class, 'preflight_legacy_support_conflicts'))->invoke(null, $source);
			self::fail('Expected an oversized source archive to fail with a controlled error.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('50000-row support-integrity memory bound', $error->getMessage());
		} finally {
			$source->close();
		}
	}

	public function test_talk_import_normalizes_visiting_links_and_supports_optional_internal_roles(): void {
		$source = $this->legacyTalkImportFixture(true);
		$source->exec(
			"INSERT INTO public_talks VALUES (
			 'talk-1','2030-07-07',12,'A talk','Visiting Speaker','Elsewhere',0,'stale-visiting-link',
			 1,0,'',0,'planned','','',NULL,NULL,'2030-01-01 00:00:00','2030-01-01 00:00:00','',
			 'chairman-1','reader-1')"
		);
		$db = new ImportExportWpdb();
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(1));
		(new ReflectionProperty(Import_Export::class, 'known_ids'))->setValue(null, array(
			'participants' => array('chairman-1' => true, 'reader-1' => true),
		));
		(new ReflectionProperty(Import_Export::class, 'known_groups'))->setValue(null, array(
			'participants' => array('chairman-1' => 1, 'reader-1' => 1),
		));

		try {
			(new ReflectionMethod(Import_Export::class, 'import_talks'))->invoke(null, $source, 'error', false);
			self::assertCount(1, $db->inserts);
			$talk = $db->inserts[0]['data'];
			self::assertNull($talk['speaker_participant_id']);
			self::assertSame('chairman-1', $talk['chairman_participant_id']);
			self::assertSame('reader-1', $talk['watchtower_reader_participant_id']);
			self::assertSame(0, $talk['is_local']);
		} finally {
			$this->resetImportGroupState(array());
			$source->close();
		}
	}

	public function test_talk_update_preserves_destination_roles_when_legacy_columns_are_absent(): void {
		$source = $this->legacyTalkImportFixture(false);
		$source->exec(
			"INSERT INTO public_talks VALUES (
			 'talk-legacy','2030-07-07',12,'A talk','Local Speaker','Local',1,NULL,
			 1,0,'',0,'planned','','',NULL,NULL,'2030-01-01 00:00:00','2030-01-01 00:00:00','')"
		);
		$db = new ImportExportWpdb();
		$db->row = array(
			'id' => 'talk-legacy',
			'chairman_participant_id' => 'existing-chairman',
			'watchtower_reader_participant_id' => 'existing-reader',
		);
		$GLOBALS['wpdb'] = $db;
		try {
			(new ReflectionMethod(Import_Export::class, 'import_talks'))->invoke(null, $source, 'update', false);
			self::assertCount(1, $db->updates);
			self::assertArrayNotHasKey('chairman_participant_id', $db->updates[0]['data']);
			self::assertArrayNotHasKey('watchtower_reader_participant_id', $db->updates[0]['data']);
		} finally {
			$source->close();
		}
	}

	public function test_talk_update_applies_explicit_null_when_optional_columns_exist(): void {
		$source = $this->legacyTalkImportFixture(true);
		$source->exec(
			"INSERT INTO public_talks VALUES (
			 'talk-modern','2030-07-07',12,'A talk','Speaker','Local',0,NULL,
			 1,0,'',0,'planned','','',NULL,NULL,'2030-01-01 00:00:00','2030-01-01 00:00:00','',
			 NULL,NULL)"
		);
		$db = new ImportExportWpdb();
		$db->row = array(
			'id' => 'talk-modern',
			'chairman_participant_id' => 'existing-chairman',
			'watchtower_reader_participant_id' => 'existing-reader',
		);
		$GLOBALS['wpdb'] = $db;
		try {
			(new ReflectionMethod(Import_Export::class, 'import_talks'))->invoke(null, $source, 'update', false);
			self::assertCount(1, $db->updates);
			self::assertArrayHasKey('chairman_participant_id', $db->updates[0]['data']);
			self::assertArrayHasKey('watchtower_reader_participant_id', $db->updates[0]['data']);
			self::assertNull($db->updates[0]['data']['chairman_participant_id']);
			self::assertNull($db->updates[0]['data']['watchtower_reader_participant_id']);
		} finally {
			$source->close();
		}
	}

	public function test_talk_import_validates_optional_internal_participant_references(): void {
		$source = $this->legacyTalkImportFixture(true);
		$source->exec(
			"INSERT INTO public_talks VALUES (
			 'talk-1','2030-07-07',12,'A talk','Speaker','Local',0,NULL,
			 1,0,'',0,'planned','','',NULL,NULL,'2030-01-01 00:00:00','2030-01-01 00:00:00','',
			 '0',NULL)"
		);
		$db = new ImportExportWpdb();
		$GLOBALS['wpdb'] = $db;
		try {
			(new ReflectionMethod(Import_Export::class, 'import_talks'))->invoke(null, $source, 'error', false);
			self::fail('Expected the missing optional participant reference to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('references a missing or unscoped participants row', $error->getMessage());
			self::assertSame(array(), $db->inserts);
			self::assertContains('0', array_merge(...$db->preparedArgs));
		} finally {
			$source->close();
		}
	}

	public function test_assignment_cache_reconciliation_uses_complete_destination_history(): void {
		$db = new ImportExportWpdb();
		$db->resultSets = array(
			array(
				array('id' => 'p-newer'),
				array('id' => 'p-none'),
			),
			array(
				array(
					'participant_id' => 'p-newer',
					'last_assigned_date' => '2030-02-01 10:00:00',
				),
			),
		);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'recompute_participant_assignment_caches');

		$method->invoke(null, array('p-none', 'p-newer', 'p-newer'));

		self::assertCount(2, $db->updates);
		self::assertSame('p-newer', $db->updates[0]['where']['id']);
		self::assertSame('2030-02-01 10:00:00', $db->updates[0]['data']['last_assigned_date']);
		self::assertSame('p-none', $db->updates[1]['where']['id']);
		self::assertNull($db->updates[1]['data']['last_assigned_date']);
		self::assertStringContainsString('MAX(created_at)', $db->queries[1]);
	}

	public function test_conflict_update_tracks_both_displaced_and_new_assignment_participants(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Import_Export.php');
		$start = (int) strpos($source, "foreach ( self::source_rows( \$db, 'assignments'");
		$end = (int) strpos($source, "if ( self::table_exists( \$db, 'support_assignments' )", $start);
		$assignmentImport = substr($source, $start, $end - $start);

		self::assertStringContainsString('locked_destination_assignment_participant( $id )', $assignmentImport);
		self::assertStringContainsString('$cache_participants[ $previous_participant_id ] = true;', $assignmentImport);
		self::assertStringContainsString('$cache_participants[ $participant_id ] = true;', $assignmentImport);
		self::assertStringContainsString("'same_week_conflict_override' => 0", $assignmentImport);
	}

	public function test_csv_formula_markers_are_neutralized_after_whitespace(): void {
		$stream = fopen('php://memory', 'w+');
		self::assertIsResource($stream);
		$method = new ReflectionMethod(Import_Export::class, 'write_csv_row');
		$method->invoke(null, $stream, array('=1+1', " \t@SUM(A1)", '-2', "\u{FEFF}\u{00A0}=3", "\u{2003}@SUM(A1)", 'safe'));
		rewind($stream);
		$csv = stream_get_contents($stream);
		fclose($stream);

		self::assertIsString($csv);
		self::assertStringContainsString("'=1+1", $csv);
		self::assertStringContainsString("' \t@SUM(A1)", $csv);
		self::assertStringContainsString("'-2", $csv);
		self::assertStringContainsString("'\u{FEFF}\u{00A0}=3", $csv);
		self::assertStringContainsString("'\u{2003}@SUM(A1)", $csv);
		self::assertStringContainsString('safe', $csv);
	}

	public function test_csv_rejects_invalid_utf8_instead_of_bypassing_formula_detection(): void {
		$stream = fopen('php://memory', 'w+');
		self::assertIsResource($stream);
		$method = new ReflectionMethod(Import_Export::class, 'write_csv_row');

		try {
			$this->expectException(RuntimeException::class);
			$method->invoke(null, $stream, array("\xFF=1+1"));
		} finally {
			fclose($stream);
		}
	}

	public function test_group_owned_identifier_collisions_cannot_move_between_groups(): void {
		$method = new ReflectionMethod(Import_Export::class, 'assert_same_group');
		$method->invoke(null, 'participants', 7, 7);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('would move data between groups');
		$method->invoke(null, 'participants', 7, 8);
	}

	public function test_safe_rotation_settings_import_bounded_known_participant_orders(): void {
		$this->resetImportGroupState(array(1));
		(new ReflectionProperty(Import_Export::class, 'known_ids'))->setValue(null, array(
			'participants' => array('person-a' => true, 'person-b' => true),
		));
		(new ReflectionProperty(Import_Export::class, 'known_groups'))->setValue(null, array(
			'participants' => array('person-a' => 1, 'person-b' => 1),
		));
		$method = new ReflectionMethod(Import_Export::class, 'safe_setting_value');

		try {
			self::assertSame(
				array('person-a', 'person-b'),
				$method->invoke(null, 'cbsConductorOrder', '["person-a","person-b","person-a"]')
			);
			self::assertSame(
				array('person-b', 'person-a'),
				$method->invoke(null, 'chairmanOrder', '["person-b","person-a"]')
			);
		} finally {
			$this->resetImportGroupState(array());
		}
	}

	public function test_group_plan_ignores_blank_fixed_five_scaffolding_and_keeps_evidenced_groups(): void {
		$db = new SQLite3(':memory:');
		$db->exec('CREATE TABLE app_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at TEXT)');
		$db->exec('CREATE TABLE participants (id TEXT PRIMARY KEY, service_group INTEGER)');
		$config = json_encode(
			array(
				array('group' => 1, 'label' => null, 'overseerParticipantId' => null),
				array('group' => 2, 'label' => null, 'overseerParticipantId' => null),
				array('group' => 3, 'label' => 'North', 'overseerParticipantId' => null),
				array('group' => 4, 'label' => null, 'overseerParticipantId' => null, 'assistantParticipantId' => 'p-4'),
				array('group' => 5, 'label' => null, 'overseerParticipantId' => null),
			),
			JSON_THROW_ON_ERROR
		);
		$stmt = $db->prepare('INSERT INTO app_settings VALUES (:key,:value,:updated)');
		$stmt->bindValue(':key', 'serviceGroups.config', SQLITE3_TEXT);
		$stmt->bindValue(':value', $config, SQLITE3_TEXT);
		$stmt->bindValue(':updated', '2026-07-12T10:00:00Z', SQLITE3_TEXT);
		self::assertInstanceOf(SQLite3Result::class, $stmt->execute());
		$db->exec("INSERT INTO participants VALUES ('p-1',2),('p-2',7),('p-3',NULL),('p-4',''),('p-5','   '),('p-6',char(9)),('p-7',char(10))");

		$method = new ReflectionMethod(Import_Export::class, 'source_group_plan');
		$plan = $method->invoke(null, $db, 1, null, null);

		self::assertSame(array(1, 2, 3, 4, 7), array_keys($plan));
		self::assertSame('Group 1', $plan[1]['label']);
		self::assertSame('North', $plan[3]['label']);
		self::assertSame('p-4', $plan[4]['assistant_participant_id']);
		self::assertSame('Group 7', $plan[7]['label']);
		$db->close();
	}

	public function test_explicit_source_groups_cannot_omit_a_used_group(): void {
		$db = new SQLite3(':memory:');
		$db->exec('CREATE TABLE participants (id TEXT PRIMARY KEY, service_group INTEGER)');
		$db->exec("INSERT INTO participants VALUES ('p-1',7)");
		$method = new ReflectionMethod(Import_Export::class, 'source_group_plan');

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('omits a group required');
			$method->invoke(null, $db, 1, null, '1,2');
		} finally {
			$db->close();
		}
	}

	public function test_new_non_contiguous_group_is_inserted_with_complete_required_columns(): void {
		$db = new ImportExportWpdb();
		$db->varResult = '11';
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(7));
		$method = new ReflectionMethod(Import_Export::class, 'import_groups');
		$states = $method->invoke(
			null,
			array(7 => array('id' => 7, 'label' => 'Remote', 'primary_participant_id' => null, 'updated_at' => '2026-07-12 10:00:00')),
			'skip',
			false
		);

		self::assertSame(array(7 => 'inserted'), $states);
		self::assertCount(1, $db->inserts);
		self::assertSame(
			array(
				'id' => 7,
				'public_id' => 'group-7',
				'label' => 'Remote',
				'setup_placeholder' => 0,
				'display_order' => 12,
				'active' => 1,
				'created_at' => '2026-07-12 10:00:00',
				'updated_at' => '2026-07-12 10:00:00',
			),
			$db->inserts[0]['data']
		);
	}

	public function test_default_skip_adopts_only_an_explicit_pristine_placeholder(): void {
		$db = new ImportExportWpdb();
		$db->row = array('id' => 2, 'setup_placeholder' => 1);
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(2));
		$method = new ReflectionMethod(Import_Export::class, 'import_groups');
		$states = $method->invoke(
			null,
			array(2 => array('id' => 2, 'label' => 'South', 'primary_participant_id' => null, 'updated_at' => '2026-07-12 10:00:00')),
			'skip',
			false
		);

		self::assertSame(array(2 => 'updated'), $states);
		self::assertCount(1, $db->updates);
		self::assertSame('South', $db->updates[0]['data']['label']);
		self::assertSame(0, $db->updates[0]['data']['setup_placeholder']);
		self::assertArrayNotHasKey('display_order', $db->updates[0]['data']);
	}

	public function test_placeholder_group_guard_counts_territory_responsibility_and_fails_closed(): void {
		$original = $GLOBALS['wpdb'];
		$method = new ReflectionMethod(Import_Export::class, 'destination_group_has_domain_data');
		$db = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public bool $failAllocationRead = false;
			public bool $returnAllocation = true;
			public bool $failCycleRead = false;
			public bool $returnCycle = false;
			public string $preparedTable = '';
			/** @var list<string> */
			public array $queries = array();

			public function prepare(string $query, mixed ...$args): string {
				$this->preparedTable = (string) ($args[0] ?? '');
				return $query;
			}

			public function get_var(string $query): ?string {
				$this->queries[] = $query;
				if (str_contains($query, 'allocation_group_id')) {
					if ($this->failAllocationRead) {
						$this->last_error = 'forced responsibility read failure';
						return null;
					}
					return $this->returnAllocation ? '1' : null;
				}
				if (str_contains($this->preparedTable, 'territory_allocation_cycles')) {
					if ($this->failCycleRead) {
						$this->last_error = 'forced cycle history read failure';
						return null;
					}
					return $this->returnCycle ? '1' : null;
				}
				return null;
			}
		};

		try {
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($method->invoke(null, 5));
			self::assertTrue((bool) array_filter(
				$db->queries,
				static fn(string $query): bool => str_contains($query, 'allocation_group_id = %d')
			));

			$db->failAllocationRead = true;
			try {
				$method->invoke(null, 5);
				self::fail('An unreadable responsibility reference was treated as an empty placeholder group.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('responsibility could not be verified', $error->getMessage());
			}

			$db->failAllocationRead = false;
			$db->returnAllocation = false;
			$db->returnCycle = true;
			self::assertTrue($method->invoke(null, 5));
			self::assertSame('wp_clm_territory_allocation_cycles', $db->preparedTable);

			$db->returnCycle = false;
			$db->failCycleRead = true;
			try {
				$method->invoke(null, 5);
				self::fail('Unreadable allocation-cycle history was treated as an empty placeholder group.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('allocation-cycle history could not be verified', $error->getMessage());
			}
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_retiring_setup_placeholders_prunes_the_territory_allocation_lock_set(): void {
		$db = new ImportExportWpdb();
		$db->rows = array(array('id' => 2), array('id' => 3));
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(1, 2, 3));
		$db->activeGroupIds = array(1);
		$retire = new ReflectionMethod(Import_Export::class, 'retire_unused_setup_placeholders');
		$lock = new ReflectionMethod(Import_Export::class, 'lock_territory_allocation_groups');
		$authorized = new ReflectionProperty(Import_Export::class, 'authorized_groups');

		self::assertTrue($retire->invoke(null, array(1)));
		self::assertSame(array(1), $authorized->getValue());
		self::assertCount(2, $db->updates);
		self::assertSame(array(2, 3), array_column(array_column($db->updates, 'where'), 'id'));
		self::assertTrue((bool) array_filter(
			$db->preparedArgs,
			static fn (array $args): bool => 'wp_clm_territory_allocation_cycles' === ($args[0] ?? null)
		));

		$lock->invoke(null);
		self::assertSame(array(1), $db->activeGroupIds);
	}

	public function test_import_locks_all_existing_authorized_groups_before_any_source_group_write(): void {
		$method = new ReflectionMethod(Import_Export::class, 'import_command');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

		$begin = strpos($source, 'self::begin_destination_transaction()');
		$lock = strpos($source, 'self::lock_existing_import_groups( $new_scope_groups )', $begin ?: 0);
		$import = strpos($source, 'self::import_groups( $source_groups', $lock ?: 0);
		self::assertIsInt($begin);
		self::assertIsInt($lock);
		self::assertIsInt($import);
		self::assertLessThan($lock, $begin);
		self::assertLessThan($import, $lock);

		$db = new ImportExportWpdb();
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(1, 7, 9));
		$db->activeGroupIds = array(1, 9);
		(new ReflectionMethod(Import_Export::class, 'lock_existing_import_groups'))->invoke(null, array(7));

		$lockArguments = array_values(
			array_filter(
				$db->preparedArgs,
				static fn(array $args): bool => 'wp_clm_groups' === ($args[0] ?? null)
			)
		);
		self::assertSame(array(array('wp_clm_groups', 1, 9)), $lockArguments);
		$lockQueries = array_values(
			array_filter(
				$db->queries,
				static fn(string $query): bool => str_contains($query, 'SELECT id FROM %i WHERE id IN (')
			)
		);
		self::assertCount(1, $lockQueries);
		self::assertStringContainsString('ORDER BY id FOR UPDATE', $lockQueries[0]);
	}

	public function test_deleted_group_identity_cannot_be_reused_by_import(): void {
		$db = new ImportExportWpdb();
		$db->row = array(
			'id' => 2,
			'setup_placeholder' => 0,
			'deleted_at' => '2026-07-13 10:00:00',
		);
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(2));
		$method = new ReflectionMethod(Import_Export::class, 'import_groups');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('audited identity cannot be reused');
		$method->invoke(
			null,
			array(2 => array('id' => 2, 'label' => 'Replacement', 'primary_participant_id' => null, 'updated_at' => '2026-07-12 10:00:00')),
			'update',
			false
		);
	}

	public function test_default_skip_preserves_a_real_existing_group(): void {
		$db = new ImportExportWpdb();
		$db->row = array('id' => 2, 'setup_placeholder' => 0);
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(2));
		$method = new ReflectionMethod(Import_Export::class, 'import_groups');
		$states = $method->invoke(
			null,
			array(2 => array('id' => 2, 'label' => 'Source label', 'primary_participant_id' => null, 'updated_at' => '2026-07-12 10:00:00')),
			'skip',
			false
		);

		self::assertSame(array(2 => 'skipped'), $states);
		self::assertSame(array(), $db->updates);
	}

	public function test_group_primary_is_linked_only_after_same_group_participant_validation(): void {
		$db = new ImportExportWpdb();
		$db->rowResults = array(
			array('id' => 'p-2', 'group_id' => 2, 'active' => 1, 'is_elder' => 1, 'is_ministerial_servant' => 0),
			array('primary_participant_id' => null, 'assistant_participant_id' => null),
		);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(2 => array('id' => 2, 'label' => 'South', 'primary_participant_id' => 'p-2', 'updated_at' => '2026-07-12 10:00:00'));

		$method->invoke(null, $groups, array(2 => 'updated'), array('p-2' => 2), false);
		self::assertSame('p-2', $db->updates[0]['data']['primary_participant_id']);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('belongs to a different group');
		$method->invoke(null, $groups, array(2 => 'updated'), array('p-2' => 7), false);
	}

	public function test_imported_group_leadership_is_applied_together_from_effective_eligible_participants(): void {
		$db = new ImportExportWpdb();
		$db->rowResults = array(
			array('id' => 'servant-2', 'group_id' => 2, 'active' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 1),
			array('id' => 'elder-2', 'group_id' => 2, 'active' => 1, 'is_elder' => 1, 'is_ministerial_servant' => 0),
			array('primary_participant_id' => null, 'assistant_participant_id' => null),
		);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(
			2 => array(
				'id' => 2,
				'label' => 'South',
				'primary_participant_id' => 'servant-2',
				'assistant_participant_id' => 'elder-2',
				'updated_at' => '2026-07-12 10:00:00',
			),
		);

		$method->invoke(null, $groups, array(2 => 'updated'), array('elder-2' => 2, 'servant-2' => 2), false);

		self::assertCount(1, $db->updates);
		self::assertSame('servant-2', $db->updates[0]['data']['primary_participant_id']);
		self::assertSame('elder-2', $db->updates[0]['data']['assistant_participant_id']);
	}

	public function test_imported_group_primary_must_be_an_effective_active_elder_or_servant(): void {
		$db = new ImportExportWpdb();
		$db->row = array('id' => 'publisher-2', 'group_id' => 2, 'active' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 0);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(
			2 => array(
				'id' => 2,
				'label' => 'South',
				'primary_participant_id' => 'publisher-2',
				'assistant_participant_id' => null,
				'updated_at' => '2026-07-12 10:00:00',
			),
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('overseer must be an active elder or ministerial servant');
		$method->invoke(null, $groups, array(2 => 'updated'), array('publisher-2' => 2), false);
	}

	public function test_imported_group_assistant_must_be_an_effective_active_elder_or_servant(): void {
		$db = new ImportExportWpdb();
		$db->row = array('id' => 'publisher-2', 'group_id' => 2, 'active' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 0);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(
			2 => array(
				'id' => 2,
				'label' => 'South',
				'primary_participant_id' => null,
				'assistant_participant_id' => 'publisher-2',
				'updated_at' => '2026-07-12 10:00:00',
			),
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('assistant must be an active elder or ministerial servant');
		$method->invoke(null, $groups, array(2 => 'updated'), array('publisher-2' => 2), false);
	}

	public function test_imported_leadership_cannot_duplicate_a_preserved_assignment(): void {
		$db = new ImportExportWpdb();
		$db->rowResults = array(
			array('id' => 'leader-2', 'group_id' => 2, 'active' => 1, 'is_elder' => 1, 'is_ministerial_servant' => 0),
			array('primary_participant_id' => null, 'assistant_participant_id' => 'leader-2'),
		);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(
			2 => array(
				'id' => 2,
				'label' => 'South',
				'primary_participant_id' => 'leader-2',
				'assistant_participant_id' => null,
				'updated_at' => '2026-07-12 10:00:00',
			),
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('same participant as overseer and assistant');
		$method->invoke(null, $groups, array(2 => 'updated'), array('leader-2' => 2), false);
	}

	public function test_participant_stage_defers_an_ambiguous_primary_until_manual_grouping(): void {
		$db = new ImportExportWpdb();
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(1 => array('id' => 1, 'label' => 'Fallback', 'primary_participant_id' => 'p-2', 'updated_at' => '2026-07-12 10:00:00'));

		$method->invoke(null, $groups, array(1 => 'updated'), array('p-2' => 1), false, array('p-2' => true));

		self::assertSame(array(), $db->updates);
	}

	public function test_full_skip_resume_fills_only_a_missing_safe_group_primary(): void {
		$db = new ImportExportWpdb();
		$db->rowResults = array(
			array('primary_participant_id' => null, 'assistant_participant_id' => null),
			array('id' => 'p-2', 'group_id' => 2, 'active' => 1, 'is_elder' => 1, 'is_ministerial_servant' => 0),
		);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(2 => array('id' => 2, 'label' => 'South', 'primary_participant_id' => 'p-2', 'updated_at' => '2026-07-12 10:00:00'));

		$method->invoke(null, $groups, array(2 => 'skipped'), array('p-2' => 2), false, array('p-2' => true), true);

		self::assertCount(1, $db->updates);
		self::assertSame('p-2', $db->updates[0]['data']['primary_participant_id']);
	}

	public function test_full_skip_resume_does_not_fill_an_unambiguous_preserved_primary(): void {
		$db = new ImportExportWpdb();
		$db->row = array('primary_participant_id' => null);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(2 => array('id' => 2, 'label' => 'South', 'primary_participant_id' => 'source-primary', 'updated_at' => '2026-07-12 10:00:00'));

		$method->invoke(null, $groups, array(2 => 'skipped'), array('source-primary' => 2), false, array(), true);

		self::assertSame(array(), $db->updates);
		self::assertSame(array(), $db->queries);
	}

	public function test_full_skip_resume_never_overwrites_a_configured_group_primary(): void {
		$db = new ImportExportWpdb();
		$db->row = array('primary_participant_id' => 'destination-primary');
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(2 => array('id' => 2, 'label' => 'South', 'primary_participant_id' => 'source-primary', 'updated_at' => '2026-07-12 10:00:00'));

		$method->invoke(null, $groups, array(2 => 'skipped'), array('source-primary' => 2), false, array('source-primary' => true), true);

		self::assertSame(array(), $db->updates);
	}

	public function test_completed_checkpoint_retry_does_not_refill_a_cleared_primary(): void {
		$db = new ImportExportWpdb();
		$db->row = array('primary_participant_id' => null);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'apply_group_leadership');
		$groups = array(2 => array('id' => 2, 'label' => 'South', 'primary_participant_id' => 'source-primary', 'updated_at' => '2026-07-12 10:00:00'));

		$method->invoke(null, $groups, array(2 => 'skipped'), array('source-primary' => 2), false);

		self::assertSame(array(), $db->updates);
		self::assertSame(array(), $db->queries);
	}

	public function test_unassigned_detection_includes_null_and_blank_participants_without_history(): void {
		$db = new SQLite3(':memory:');
		$db->exec('CREATE TABLE participants (id TEXT PRIMARY KEY, service_group INTEGER)');
		$db->exec("INSERT INTO participants VALUES ('p-null',NULL),('p-grouped',7),('p-empty',''),('p-space','   '),('p-tab',char(9)),('p-line',char(10))");
		$method = new ReflectionMethod(Import_Export::class, 'source_unassigned_participant_ids');

		try {
			self::assertSame(array('p-empty', 'p-line', 'p-null', 'p-space', 'p-tab'), $method->invoke(null, $db));
		} finally {
			$db->close();
		}
	}

	public function test_source_participant_ids_are_complete_sorted_and_do_not_load_pii(): void {
		$db = new SQLite3(':memory:');
		$db->exec('CREATE TABLE participants (id TEXT PRIMARY KEY, first_name TEXT, service_group INTEGER)');
		$db->exec("INSERT INTO participants VALUES ('p-z','Private Z',NULL),('p-a','Private A',7)");
		$method = new ReflectionMethod(Import_Export::class, 'source_participant_ids');

		try {
			self::assertSame(array('p-a', 'p-z'), $method->invoke(null, $db));
		} finally {
			$db->close();
		}
	}

	public function test_source_fingerprint_hashes_main_and_wal_but_never_shm(): void {
		$base = self::$migrationDirectory . '/fingerprint-' . bin2hex(random_bytes(8)) . '.sqlite';
		$wal = $base . '-wal';
		$shm = $base . '-shm';
		$method = new ReflectionMethod(Import_Export::class, 'source_fingerprint');
		self::assertNotFalse(file_put_contents($base, 'main database bytes'));
		self::assertTrue(chmod($base, 0600));

		try {
			$mainOnly = $method->invoke(null, $base);
			self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $mainOnly);

			self::assertNotFalse(file_put_contents($shm, 'transient shared-memory bytes'));
			self::assertTrue(chmod($shm, 0600));
			self::assertSame($mainOnly, $method->invoke(null, $base));

			self::assertNotFalse(file_put_contents($wal, 'committed wal bytes'));
			self::assertTrue(chmod($wal, 0600));
			$withWal = $method->invoke(null, $base);
			self::assertNotSame($mainOnly, $withWal);

			self::assertNotFalse(file_put_contents($wal, 'different committed wal bytes'));
			self::assertNotSame($withWal, $method->invoke(null, $base));
		} finally {
			foreach (array($shm, $wal, $base) as $file) {
				if (file_exists($file) || is_link($file)) {
					unlink($file);
				}
			}
		}
	}

	public function test_source_fingerprint_rejects_unsafe_or_linked_input(): void {
		$base = self::$migrationDirectory . '/unsafe-fingerprint-' . bin2hex(random_bytes(8)) . '.sqlite';
		$link = $base . '.link';
		$method = new ReflectionMethod(Import_Export::class, 'source_fingerprint');
		self::assertNotFalse(file_put_contents($base, 'main database bytes'));

		try {
			self::assertTrue(chmod($base, 0644));
			try {
				$method->invoke(null, $base);
				self::fail('An input readable by other users must be rejected.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('owner-only regular file', $error->getMessage());
			}

			self::assertTrue(chmod($base, 0600));
			self::assertTrue(symlink($base, $link));
			try {
				$method->invoke(null, $link);
				self::fail('A symlinked fingerprint input must be rejected.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('safe readable file', $error->getMessage());
			}
		} finally {
			foreach (array($link, $base) as $file) {
				if (file_exists($file) || is_link($file)) {
					unlink($file);
				}
			}
		}
	}

	public function test_initial_stage_locks_in_order_and_allows_missing_inserts(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->varResult = '1';
		$wpdb->rows = array(array('id' => 'p-existing', 'group_id' => '7'));
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(1, 7));
		$method = new ReflectionMethod(Import_Export::class, 'lock_ambiguous_participant_groups');

		$groups = $method->invoke(null, array('p-missing', 'p-existing'), array(7, 1), true);

		self::assertSame(array('p-existing' => 7), $groups);
		self::assertSame(array('wp_clm_participants', 'p-existing', 'p-missing'), $wpdb->preparedArgs[0]);
		self::assertStringContainsString('ORDER BY BINARY id FOR UPDATE', $wpdb->queries[0]);
	}

	public function test_import_prelocks_explicit_and_ambiguous_participants_in_one_global_order(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->varResult = '1';
		$wpdb->rows = array(
			array('id' => 'p-a-explicit', 'group_id' => '99'),
			array('id' => 'p-z-ambiguous', 'group_id' => '7'),
		);
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(1, 7));
		$method = new ReflectionMethod(Import_Export::class, 'lock_ambiguous_participant_groups');

		$groups = $method->invoke(
			null,
			array('p-z-ambiguous'),
			array(7, 1),
			false,
			array('p-z-ambiguous', 'p-a-explicit')
		);

		self::assertSame(array('p-z-ambiguous' => 7), $groups);
		self::assertSame(array('wp_clm_participants', 'p-a-explicit', 'p-z-ambiguous'), $wpdb->preparedArgs[0]);
		self::assertStringContainsString('ORDER BY BINARY id FOR UPDATE', $wpdb->queries[0]);
	}

	public function test_only_a_missing_checkpoint_allows_initial_stage_fallback(): void {
		$method = new ReflectionMethod(Import_Export::class, 'participant_stage_allows_missing');

		self::assertTrue($method->invoke(null, array('status' => 'missing', 'pending' => 0)));
		self::assertFalse($method->invoke(null, array('status' => 'pending', 'pending' => 2)));
		self::assertFalse($method->invoke(null, array('status' => 'pending', 'pending' => 0)));
		self::assertFalse($method->invoke(null, array('status' => 'complete', 'pending' => 0)));
	}

	public function test_matching_participant_stage_retry_rejects_a_deleted_participant(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->varResult = '1';
		$wpdb->rows = array(array('id' => 'p-existing', 'group_id' => '7'));
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(1, 7));
		$method = new ReflectionMethod(Import_Export::class, 'lock_ambiguous_participant_groups');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('deleted or is missing');
		$method->invoke(null, array('p-existing', 'p-deleted'), array(1, 7), false);
	}

	public function test_full_resume_rejects_a_deleted_participant_instead_of_using_fallback(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->varResult = '1';
		$wpdb->rows = array(array('id' => 'p-existing', 'group_id' => '7'));
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(1, 7));
		$method = new ReflectionMethod(Import_Export::class, 'lock_ambiguous_participant_groups');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('fallback group');
		$method->invoke(null, array('p-existing', 'p-deleted'), array(1, 7), false);
	}

	public function test_locked_participant_outside_exact_plan_fails_closed(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->varResult = '1';
		$wpdb->rows = array(array('id' => 'p-existing', 'group_id' => '9'));
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(1, 7, 9));
		$method = new ReflectionMethod(Import_Export::class, 'lock_ambiguous_participant_groups');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('outside the exact migration plan');
		$method->invoke(null, array('p-existing'), array(1, 7), false);
	}

	public function test_import_checkpoint_lock_and_completion_order_is_fail_closed(): void {
		$method = new ReflectionMethod(Import_Export::class, 'import_command');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

		$fingerprint = strpos($source, '$source_fingerprint = self::source_fingerprint(');
		$sourceOpen = strpos($source, '$clm                = self::open_source(');
		$sourceBinding = strpos($source, 'self::require_unchanged_source_fingerprint(');
		$groupPlan = strpos($source, 'self::source_group_plan(');
		$inspect = strpos($source, 'Migration_State::inspect(');
		$stagePolicy = strpos($source, 'self::participant_stage_allows_missing(');
		$participantLock = strpos($source, 'self::lock_ambiguous_participant_groups(');
		$ready = strpos($source, 'Migration_State::require_ready(');
		$participantImport = strpos($source, 'self::import_participants(');
		$audit = strpos($source, "'migration.import'");
		$complete = strpos($source, 'Migration_State::complete(');
		$commit = strpos($source, 'self::commit_destination_transaction()');
		self::assertIsInt($fingerprint);
		self::assertIsInt($sourceOpen);
		self::assertIsInt($sourceBinding);
		self::assertIsInt($groupPlan);
		self::assertIsInt($inspect);
		self::assertIsInt($stagePolicy);
		self::assertIsInt($participantLock);
		self::assertIsInt($ready);
		self::assertIsInt($participantImport);
		self::assertIsInt($audit);
		self::assertIsInt($complete);
		self::assertIsInt($commit);
		self::assertLessThan($sourceOpen, $fingerprint);
		self::assertLessThan($sourceBinding, $sourceOpen);
		self::assertLessThan($groupPlan, $sourceBinding);
		self::assertLessThan($participantLock, $inspect);
		self::assertLessThan($stagePolicy, $inspect);
		self::assertLessThan($participantLock, $stagePolicy);
		self::assertLessThan($ready, $participantLock);
		self::assertLessThan($participantImport, $ready);
		self::assertLessThan($complete, $audit);
		self::assertLessThan($commit, $complete);
	}

	public function test_participant_stage_marks_relationship_tables_as_deferred(): void {
		$db = new SQLite3(':memory:');
		$db->exec('CREATE TABLE assignments (id TEXT PRIMARY KEY)');
		$db->exec('CREATE TABLE field_service_reports (id TEXT PRIMARY KEY)');
		$db->exec("INSERT INTO assignments VALUES ('a-1'),('a-2')");
		$db->exec("INSERT INTO field_service_reports VALUES ('r-1')");
		$stats = new ReflectionProperty(Import_Export::class, 'stats');
		$stats->setValue(null, array());
		$method = new ReflectionMethod(Import_Export::class, 'exclude_participant_stage_tables');

		try {
			$method->invoke(null, $db);
			$value = $stats->getValue();
			self::assertSame(2, $value['assignments']['excluded']);
			self::assertSame(1, $value['field_service_reports']['excluded']);
		} finally {
			$stats->setValue(null, array());
			$db->close();
		}
	}

	public function test_private_export_is_exclusively_created_with_owner_only_permissions(): void {
		$directory = sys_get_temp_dir() . '/clm-private-export-' . bin2hex(random_bytes(8));
		self::assertTrue(mkdir($directory, 0700));
		$path = $directory . '/report.csv';
		$open = new ReflectionMethod(Import_Export::class, 'open_private_export');
		$identity = new ReflectionMethod(Import_Export::class, 'export_identity');
		$remove = new ReflectionMethod(Import_Export::class, 'remove_private_export');

		try {
			$handle = $open->invoke(null, $path);
			self::assertIsResource($handle);
			self::assertSame(0600, fileperms($path) & 0777);
			self::assertSame(1, fstat($handle)['nlink']);
			$fileIdentity = $identity->invoke(null, $handle);
			fclose($handle);
			self::assertTrue($remove->invoke(null, $path, $fileIdentity));
			self::assertFileDoesNotExist($path);
		} finally {
			if (file_exists($path)) {
				unlink($path);
			}
			rmdir($directory);
		}
	}

	public function test_private_export_uses_the_canonical_coordinator_export_authority(): void {
		$previousUserId = $GLOBALS['clm_test_current_user_id'];
		$previousUsers = $GLOBALS['clm_test_users'];
		$authority = new ReflectionMethod(Import_Export::class, 'current_operator_can_include_private_export');
		$command = new ReflectionMethod(Import_Export::class, 'export_command');
		$lines = file($command->getFileName());
		self::assertIsArray($lines);
		$source = implode('', array_slice($lines, $command->getStartLine() - 1, $command->getEndLine() - $command->getStartLine() + 1));

		try {
			$coordinator = new WP_User(
				9101,
				array(Capabilities::ROLE_COORDINATOR),
				array_fill_keys(Capabilities::coordinator_defaults(), true)
			);
			$retiredOnly = new WP_User(
				9102,
				array('subscriber'),
				array(Capabilities::EXPORT_SENSITIVE => true)
			);
			$GLOBALS['clm_test_users'] = array(
				$coordinator->ID => $coordinator,
				$retiredOnly->ID => $retiredOnly,
			);

			wp_set_current_user($coordinator->ID);
			self::assertTrue($authority->invoke(null));

			wp_set_current_user($retiredOnly->ID);
			self::assertFalse($authority->invoke(null));
			self::assertStringContainsString('self::current_operator_can_include_private_export()', $source);
			self::assertStringNotContainsString('Capabilities::EXPORT_SENSITIVE', $source);
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $previousUserId;
			$GLOBALS['clm_test_users'] = $previousUsers;
		}
	}

	public function test_private_cleanup_refuses_to_unlink_a_replaced_inode(): void {
		$directory = sys_get_temp_dir() . '/clm-private-replacement-' . bin2hex(random_bytes(8));
		self::assertTrue(mkdir($directory, 0700));
		$path = $directory . '/report.csv';
		$original = $directory . '/original.csv';
		$open = new ReflectionMethod(Import_Export::class, 'open_private_export');
		$identity = new ReflectionMethod(Import_Export::class, 'export_identity');
		$remove = new ReflectionMethod(Import_Export::class, 'remove_private_export');

		try {
			$handle = $open->invoke(null, $path);
			self::assertIsResource($handle);
			$fileIdentity = $identity->invoke(null, $handle);
			fclose($handle);
			self::assertTrue(rename($path, $original));
			self::assertNotFalse(file_put_contents($path, 'replacement'));
			self::assertTrue(chmod($path, 0600));

			self::assertFalse($remove->invoke(null, $path, $fileIdentity));
			self::assertFileExists($path);
			self::assertFileExists($original);
		} finally {
			foreach (array($path, $original) as $file) {
				if (file_exists($file) || is_link($file)) {
					unlink($file);
				}
			}
			rmdir($directory);
		}
	}

	public function test_configured_migration_root_scopes_sources_and_outputs_to_direct_children(): void {
		$validate = new ReflectionMethod(Import_Export::class, 'validate_private_directory');
		$sourcePath = new ReflectionMethod(Import_Export::class, 'source_path');
		$exportPath = new ReflectionMethod(Import_Export::class, 'export_path');
		$source = self::$migrationDirectory . '/legacy.sqlite';

		self::assertSame(realpath(self::$migrationDirectory), $validate->invoke(null, self::$migrationDirectory));
		self::assertNotFalse(file_put_contents($source, "SQLite format 3\0"));
		self::assertTrue(chmod($source, 0600));
		try {
			self::assertSame(realpath($source), $sourcePath->invoke(null, 'legacy.sqlite', '--clm-db'));
			self::assertSame(realpath(self::$migrationDirectory) . '/report.csv', $exportPath->invoke(null, 'report.csv'));
		} finally {
			unlink($source);
		}
	}

	public function test_configured_migration_root_rejects_group_access(): void {
		if (! self::$ownsMigrationDirectory) {
			$this->markTestSkipped('The process supplied an external migration directory.');
		}
		$validate = new ReflectionMethod(Import_Export::class, 'validate_private_directory');
		self::assertTrue(chmod(self::$migrationDirectory, 0770));

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('mode 0700');
			$validate->invoke(null, self::$migrationDirectory);
		} finally {
			chmod(self::$migrationDirectory, 0700);
		}
	}

	public function test_export_queries_authorize_immutable_owner_rows_after_current_membership_changes(): void {
		$original = $GLOBALS['wpdb'];
		$wpdb = new ImportExportWpdb();
		$wpdb->resultSets = array(
			array(),
			array(
				array(
					'id' => 'assignment-1',
					'territory_id' => 'territory-1',
					'number' => '12',
					'overseer_name' => 'Group Seven',
					'service_year' => '2030',
					'date_assigned' => '2030-01-01',
					'date_completed' => null,
					'assignee_type' => 'group',
					'allocation_purpose' => 'memorial_campaign',
				),
			),
		);
		$GLOBALS['wpdb'] = $wpdb;
		$fieldService = new ReflectionMethod(Import_Export::class, 'export_field_service');
		$assignments = new ReflectionMethod(Import_Export::class, 'export_territory_assignments');

		try {
			$fieldService->invoke(null, 7, 6, 2026, false);
			$territoryExport = $assignments->invoke(null, 7);
			self::assertStringContainsString('p.id = r.participant_id', $wpdb->queries[0]);
			self::assertStringContainsString('WHERE r.group_id = %d', $wpdb->queries[0]);
			self::assertStringNotContainsString('p.group_id', $wpdb->queries[0]);
			self::assertStringContainsString('t.id = a.territory_id', $wpdb->queries[1]);
			self::assertStringNotContainsString('t.group_id = a.group_id', $wpdb->queries[1]);
			self::assertStringContainsString('a.group_id = %d', $wpdb->queries[1]);
			self::assertSame(
				array('id', 'territory_id', 'territory_number', 'overseer_name', 'service_year', 'date_assigned', 'date_completed', 'assignee_type', 'allocation_purpose'),
				$territoryExport[0]
			);
			self::assertSame(
				array('assignment-1', 'territory-1', 12, 'Group Seven', '2030', '2030-01-01', null, 'group', 'memorial_campaign'),
				iterator_to_array($territoryExport[1], false)[0]
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_export_query_clears_stale_errors_but_fails_closed_on_a_fresh_error(): void {
		$original = $GLOBALS['wpdb'];
		$wpdb = new ImportExportWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$method = new ReflectionMethod(Import_Export::class, 'export_rows');

		try {
			$wpdb->last_error = 'stale export error';
			self::assertSame(array(), $method->invoke(null, 'SELECT prepared'));
			self::assertSame(array(''), $wpdb->resultEntryErrors);

			$wpdb->last_error = 'another stale export error';
			$wpdb->failResults = true;
			try {
				$method->invoke(null, 'SELECT prepared');
				self::fail('Expected a fresh export read error to fail closed.');
			} catch (ReflectionException $error) {
				self::assertInstanceOf(RuntimeException::class, $error->getPrevious());
				self::assertStringContainsString('export query failed', (string) $error->getPrevious()?->getMessage());
			} catch (RuntimeException $error) {
				self::assertStringContainsString('export query failed', $error->getMessage());
			}
			self::assertSame(array('', ''), $wpdb->resultEntryErrors);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_export_rejects_more_than_the_explicit_row_bound(): void {
		$original = $GLOBALS['wpdb'];
		$wpdb = new ImportExportWpdb();
		$wpdb->rows = array_fill(0, 250001, array());
		$GLOBALS['wpdb'] = $wpdb;
		$method = new ReflectionMethod(Import_Export::class, 'export_rows');

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('250000-row safety bound');
			$method->invoke(null, 'SELECT prepared LIMIT 250001');
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_private_exports_preserve_legacy_cleartext_fallbacks(): void {
		$original = $GLOBALS['wpdb'];
		$wpdb = new ImportExportWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$participants = new ReflectionMethod(Import_Export::class, 'export_participants');
		$territories = new ReflectionMethod(Import_Export::class, 'export_territories');

		try {
			$wpdb->rows = array(array(
				'id' => 'p-1', 'first_name' => 'Legacy', 'last_name' => 'Person', 'gender' => 'M',
				'active' => 1, 'rating' => 3, 'recommendation_percentage' => 25,
				'is_excluded_from_meeting_parts' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 1,
				'is_baptized' => 1,
				'join_date' => null, 'leave_date' => null, 'notes' => 'legacy note',
				'away_periods' => '[{"from":"2026-01-01","to":"2026-01-02"}]',
				'private_payload_encrypted' => '',
			));
			$participantExport = $participants->invoke(null, 7, true);
			self::assertIsArray($participantExport);
			self::assertContains('recommendation_percentage', $participantExport[0]);
			self::assertContains('is_excluded_from_meeting_parts', $participantExport[0]);
			$participantRows = iterator_to_array($participantExport[1], false);
			self::assertSame(25, $participantRows[0][6]);
			self::assertSame(1, $participantRows[0][7]);
			self::assertSame(1, $participantRows[0][10]);
			self::assertSame('legacy note', $participantRows[0][13]);
			self::assertSame('[{"from":"2026-01-01","to":"2026-01-02"}]', $participantRows[0][14]);

			$wpdb->rows = array(array(
				'id' => 'territory-1', 'number' => 1, 'locality' => 'Local', 'territory_type' => 'business', 'status' => 'active',
				'is_exception' => 1, 'boundaries_drawn' => 1, 'allocation_type' => 'service_group',
				'allocation_group_id' => 4, 'allocation_purpose' => 'memorial_campaign',
				'allocation_assigned_date' => '2026-08-04', 'allocation_estimated_completion_date' => '2026-09-30',
				'coordinates' => '[{"lat":-26.1,"lng":28.1}]',
				'highlighted_roads' => '[{"name":"Road","coordinates":[]}]', 'notes' => 'territory note',
				'exception_reason' => 'legacy reason', 'geometry_encrypted' => '', 'private_payload_encrypted' => '',
			));
			$territoryExport = $territories->invoke(null, 7, true);
			self::assertIsArray($territoryExport);
			self::assertSame(
				array(
					'id',
					'number',
					'locality',
					'status',
					'is_exception',
					'boundaries_drawn',
					'allocation_type',
					'allocation_group_id',
					'allocation_purpose',
					'allocation_assigned_date',
					'allocation_estimated_completion_date',
					'coordinates_json',
					'highlighted_roads_json',
					'notes',
					'exception_reason',
					'territory_type',
				),
				$territoryExport[0]
			);
			self::assertNotContains('purpose_regular_ministry', $territoryExport[0]);
			self::assertNotContains('purpose_convention_invites', $territoryExport[0]);
			self::assertNotContains('purpose_memorial_invites', $territoryExport[0]);
			$territoryRows = iterator_to_array($territoryExport[1], false);
			self::assertSame(1, $territoryRows[0][5]);
			self::assertSame('business', $territoryRows[0][15]);
			self::assertSame('service_group', $territoryRows[0][6]);
			self::assertSame(4, $territoryRows[0][7]);
			self::assertSame('memorial_campaign', $territoryRows[0][8]);
			self::assertSame('2026-08-04', $territoryRows[0][9]);
			self::assertSame('2026-09-30', $territoryRows[0][10]);
			self::assertSame('[{"lat":-26.1,"lng":28.1}]', $territoryRows[0][11]);
			self::assertSame('[{"name":"Road","coordinates":[]}]', $territoryRows[0][12]);
			self::assertSame('territory note', $territoryRows[0][13]);
			self::assertSame('legacy reason', $territoryRows[0][14]);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_participant_import_rejects_availability_outside_the_runtime_storage_contract(): void {
		$period = array(
			'start' => '2026-08-10',
			'end' => '2026-08-11',
			'days' => 'both',
			'note' => '',
		);

		$this->assertParticipantAvailabilityImportRejected(
			array($period + array('unexpected' => 'value')),
			'invalid period'
		);
		$this->assertParticipantAvailabilityImportRejected(
			array_fill(0, 101, $period),
			'too many periods'
		);
		$period['note'] = str_repeat('😀', 201);
		$this->assertParticipantAvailabilityImportRejected(
			array($period),
			'invalid note'
		);
	}

	public function test_repeat_territory_import_preserves_manager_selected_allocation(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->row = array(
			'id' => 'territory-10',
			'group_id' => 7,
			'allocation_type' => 'service_group',
			'allocation_group_id' => 4,
			'allocation_purpose' => 'convention_campaign',
		);
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(7));
		$allocation = new ReflectionMethod(Import_Export::class, 'existing_territory_allocation');
		$write = new ReflectionMethod(Import_Export::class, 'write_row');

		try {
			$write->invoke(
				null,
				'territories',
				'territory-10',
				array(
					'group_id' => 7,
					'allocation_type' => 'unassigned',
					'allocation_group_id' => null,
					'allocation_purpose' => 'field_service',
				),
				'update',
				false,
				static fn(array $existing): array => $allocation->invoke(null, $existing)
			);
			self::assertCount(1, $wpdb->updates);
			self::assertSame(7, $wpdb->updates[0]['data']['group_id']);
			self::assertSame('service_group', $wpdb->updates[0]['data']['allocation_type']);
			self::assertSame(4, $wpdb->updates[0]['data']['allocation_group_id']);
			self::assertSame('convention_campaign', $wpdb->updates[0]['data']['allocation_purpose']);
		} finally {
			$this->resetImportGroupState(array());
		}
	}

	public function test_repeat_field_service_import_leaves_the_stored_credit_hours(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->row = array('id' => 'r-1', 'group_id' => 7, 'participant_id' => 'p-1', 'credit_hours' => '12.50');
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(7));
		$db = new SQLite3(':memory:');
		$db->exec('CREATE TABLE field_service_reports (id TEXT, participant_id TEXT, month INT, year INT, ministry INT, bible_studies INT, hours REAL, pioneer_aux INT, remarks TEXT, created_at TEXT, updated_at TEXT)');
		$db->exec("INSERT INTO field_service_reports VALUES ('r-1','p-1',6,2026,1,0,40,0,'','2026-07-01 08:00:00','2026-07-01 08:00:00')");

		try {
			(new ReflectionMethod(Import_Export::class, 'import_field_service'))->invoke(null, $db, array('p-1' => 7), 'update', false);
			self::assertCount(1, $wpdb->updates);
			self::assertSame(40.0, (float) $wpdb->updates[0]['data']['hours']);
			self::assertArrayNotHasKey('credit_hours', $wpdb->updates[0]['data'], 'The old database has no credit hours, so an import never touches them.');
		} finally {
			$db->close();
			$this->resetImportGroupState(array());
		}
	}

	public function test_repeat_territory_dry_run_validates_allocation_without_running_update_effects(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->row = array(
			'id' => 'territory-10',
			'group_id' => 7,
			'allocation_type' => 'service_group',
			'allocation_group_id' => null,
			'allocation_purpose' => 'field_service',
		);
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(7));
		$allocation = new ReflectionMethod(Import_Export::class, 'existing_territory_allocation');
		$write = new ReflectionMethod(Import_Export::class, 'write_row');
		$effectRan = false;

		try {
			try {
				$write->invoke(
					null,
					'territories',
					'territory-10',
					array('group_id' => 7),
					'update',
					true,
					static fn(array $existing): array => $allocation->invoke(null, $existing),
					static function (array $existing) use (&$effectRan): void {
						unset($existing);
						$effectRan = true;
					}
				);
				self::fail('A dry run accepted destination allocation that the real import would reject.');
			} catch (RuntimeException $error) {
				self::assertSame('The existing territory allocation group is inconsistent.', $error->getMessage());
			}
			self::assertFalse($effectRan);
			self::assertCount(0, $wpdb->updates);

			$wpdb->row['allocation_group_id'] = 4;
			$outcome = $write->invoke(
				null,
				'territories',
				'territory-10',
				array('group_id' => 7),
				'update',
				true,
				static fn(array $existing): array => $allocation->invoke(null, $existing),
				static function (array $existing) use (&$effectRan): void {
					unset($existing);
					$effectRan = true;
				}
			);
			self::assertSame('updated', $outcome);
			self::assertFalse($effectRan, 'Dry-run validation must not invalidate map cards or perform other effects.');
			self::assertCount(0, $wpdb->updates);
		} finally {
			$this->resetImportGroupState(array());
		}
	}

	public function test_repeat_territory_import_defaults_missing_legacy_allocation_to_unassigned_field_service(): void {
		$method = new ReflectionMethod(Import_Export::class, 'existing_territory_allocation');

		self::assertSame(
			array(
				'allocation_type' => 'unassigned',
				'allocation_group_id' => null,
				'allocation_purpose' => 'field_service',
			),
			$method->invoke(null, array())
		);
	}

	public function test_repeat_territory_import_rejects_invalid_allocation_invariants(): void {
		$method = new ReflectionMethod(Import_Export::class, 'existing_territory_allocation');
		$invalid = array(
			array('allocation_type' => 'service_group', 'allocation_group_id' => null),
			array('allocation_type' => 'unassigned', 'allocation_group_id' => 4),
			array('allocation_type' => 'midweek_group', 'allocation_group_id' => 4),
			array('allocation_type' => 'circuit_overseer', 'allocation_group_id' => 4),
		);

		foreach ($invalid as $row) {
			try {
				$method->invoke(null, $row);
				self::fail('Expected an inconsistent territory allocation group to be rejected.');
			} catch (RuntimeException $error) {
				self::assertSame('The existing territory allocation group is inconsistent.', $error->getMessage());
			}
		}
	}

	public function test_repeat_territory_import_rejects_invalid_allocation_type_and_purpose(): void {
		$method = new ReflectionMethod(Import_Export::class, 'existing_territory_allocation');

		try {
			$method->invoke(null, array('allocation_type' => 'group_4'));
			self::fail('Expected an unsupported territory allocation type to be rejected.');
		} catch (RuntimeException $error) {
			self::assertSame('The existing territory allocation is invalid.', $error->getMessage());
		}

		foreach (array(0, 65536) as $invalidGroup) {
			try {
				$method->invoke(
					null,
					array(
						'allocation_type' => 'service_group',
						'allocation_group_id' => $invalidGroup,
					)
				);
				self::fail('Expected an out-of-range territory allocation group to be rejected.');
			} catch (RuntimeException $error) {
				self::assertSame('existing territory allocation group must be between 1 and 65535.', $error->getMessage());
			}
		}

		try {
			$method->invoke(
				null,
				array(
					'allocation_type' => 'unassigned',
					'allocation_group_id' => null,
					'allocation_purpose' => 'special_campaign',
				)
			);
			self::fail('Expected an unsupported territory allocation purpose to be rejected.');
		} catch (RuntimeException $error) {
			self::assertSame('The existing territory allocation purpose is invalid.', $error->getMessage());
		}
	}

	public function test_frozen_legacy_support_approvals_preserve_granular_overrides(): void {
		$method = new ReflectionMethod(Import_Export::class, 'participant_boolean_values');
		$legacy = $method->invoke(null, array('is_approved_sound' => 1, 'is_approved_attendant' => 1));
		self::assertSame(1, $legacy['is_approved_sound_control']);
		self::assertSame(1, $legacy['is_approved_platform']);
		self::assertSame(1, $legacy['is_approved_roving_mic']);
		self::assertSame(1, $legacy['is_approved_hall_attendant']);
		self::assertSame(1, $legacy['is_approved_parking_attendant']);

		$granular = $method->invoke(
			null,
			array(
				'is_approved_sound' => 1,
				'is_approved_attendant' => 1,
				'is_approved_sound_control' => 0,
				'is_approved_platform' => 0,
				'is_approved_roving_mic' => 0,
				'is_approved_hall_attendant' => 0,
				'is_approved_parking_attendant' => 0,
			)
		);
		foreach (array('is_approved_sound_control', 'is_approved_platform', 'is_approved_roving_mic', 'is_approved_hall_attendant', 'is_approved_parking_attendant') as $column) {
			self::assertSame(0, $granular[$column]);
		}

		self::assertArrayNotHasKey('is_approved_sunday_chairman', $legacy);
		self::assertArrayNotHasKey('is_approved_watchtower_reader', $legacy);
		self::assertArrayNotHasKey('is_approved_what_would_you_say', $legacy);
		self::assertArrayNotHasKey('is_elder', $legacy);
		self::assertArrayNotHasKey('is_ministerial_servant', $legacy);
		self::assertArrayNotHasKey('is_baptized', $legacy);
		$modern = $method->invoke(null, array(
			'is_approved_sunday_chairman' => 0,
			'is_approved_watchtower_reader' => 1,
			'is_approved_what_would_you_say' => 1,
			'is_baptized' => 0,
		));
		self::assertSame(0, $modern['is_approved_sunday_chairman']);
		self::assertSame(1, $modern['is_approved_watchtower_reader']);
		self::assertSame(1, $modern['is_approved_what_would_you_say']);
		self::assertSame(0, $modern['is_baptized']);
	}

	public function test_frozen_schedule_import_normalizes_only_the_exact_legacy_what_would_you_say_shape(): void {
		$normalize = new ReflectionMethod(Import_Export::class, 'normalize_legacy_what_would_you_say_part');
		$legacy = array(
			'section' => 'ministry',
			'title' => '  WHAT WOULD YOU SAY?  ',
			'duration' => 6,
			'part_type' => 'talk',
			'requires_assistant' => 0,
			'min_rating' => 4,
			'is_placeholder' => 0,
		);

		$normalized = $normalize->invoke(null, $legacy);
		self::assertSame('What Would You Say?', $normalized['title']);
		self::assertSame('whatWouldYouSay', $normalized['part_type']);
		self::assertSame(1, $normalized['min_rating']);

		$custom = $legacy;
		$custom['min_rating'] = 3;
		self::assertSame(3, $normalize->invoke(null, $custom)['min_rating']);

		foreach (array(
			array('section' => 'living'),
			array('title' => 'What Would You Do?'),
			array('duration' => 5),
			array('part_type' => 'discussion'),
			array('requires_assistant' => 1),
			array('is_placeholder' => 1),
		) as $difference) {
			$near_miss = array_replace($legacy, $difference);
			self::assertSame($near_miss, $normalize->invoke(null, $near_miss));
		}

		$setting = new ReflectionMethod(Import_Export::class, 'safe_setting_value');
		self::assertSame(
			array('whatWouldYouSay' => 3),
			$setting->invoke(null, 'partTypeMinRatings', '{"whatWouldYouSay":3}')
		);
	}

	public function test_participant_import_baptism_invariant_uses_insert_defaults_and_effective_updates(): void {
		$validate = new ReflectionMethod(Import_Export::class, 'assert_imported_participant_baptism_state');
		$validate->invoke(null, array('is_elder' => 1, 'is_ministerial_servant' => 0));
		$validate->invoke(null, array('is_baptized' => 0, 'is_elder' => 0, 'is_ministerial_servant' => 0));

		$import = new ReflectionMethod(Import_Export::class, 'import_participants');
		$lines = file((string) $import->getFileName());
		self::assertIsArray($lines);
		$source = implode('', array_slice($lines, $import->getStartLine() - 1, $import->getEndLine() - $import->getStartLine() + 1));
		self::assertStringContainsString("'skip' === \$conflict ? \$existing : array_replace( \$existing, \$values )", $source);
		self::assertStringContainsString('self::assert_imported_participant_baptism_state( $candidate )', $source);
		self::assertStringContainsString("if ( array_key_exists( 'active', \$row ) )", $source);
		self::assertStringContainsString('self::assert_imported_participant_leadership_state( $id, $candidate )', $source);
	}

	public function test_participant_import_rejects_an_explicit_unbaptized_appointment(): void {
		$validate = new ReflectionMethod(Import_Export::class, 'assert_imported_participant_baptism_state');
		foreach (
			array(
				array('is_baptized' => 0, 'is_elder' => 1, 'is_ministerial_servant' => 0),
				array('is_baptized' => 0, 'is_elder' => 0, 'is_ministerial_servant' => 1),
			) as $row
		) {
			try {
				$validate->invoke(null, $row);
				self::fail('Expected an unbaptized appointment to be rejected.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('must be a baptized publisher', $error->getMessage());
			}
		}
	}

	public function test_conflict_update_cannot_demote_or_deactivate_current_group_leadership(): void {
		$cases = array(
			array(
				'source' => array('active' => 0, 'is_elder' => 1, 'is_ministerial_servant' => 0),
				'group' => array('id' => 2, 'primary_participant_id' => 'leader-2', 'assistant_participant_id' => null),
				'existing' => array('active' => 1, 'is_elder' => 1, 'is_ministerial_servant' => 0),
				'message' => 'current group overseer',
			),
			array(
				'source' => array('active' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 0),
				'group' => array('id' => 2, 'primary_participant_id' => 'leader-2', 'assistant_participant_id' => null),
				'existing' => array('active' => 1, 'is_elder' => 1, 'is_ministerial_servant' => 0),
				'message' => 'current group overseer',
			),
			array(
				'source' => array('active' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 0),
				'group' => array('id' => 2, 'primary_participant_id' => 'leader-2', 'assistant_participant_id' => null),
				'existing' => array('active' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 1),
				'message' => 'current group overseer',
			),
			array(
				'source' => array('active' => 0, 'is_elder' => 0, 'is_ministerial_servant' => 1),
				'group' => array('id' => 2, 'primary_participant_id' => null, 'assistant_participant_id' => 'leader-2'),
				'existing' => array('active' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 1),
				'message' => 'current group assistant',
			),
			array(
				'source' => array('active' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 0),
				'group' => array('id' => 2, 'primary_participant_id' => null, 'assistant_participant_id' => 'leader-2'),
				'existing' => array('active' => 1, 'is_elder' => 0, 'is_ministerial_servant' => 1),
				'message' => 'current group assistant',
			),
		);

		foreach ($cases as $case) {
			$source = new SQLite3(':memory:');
			$source->enableExceptions(true);
			$source->exec(
				'CREATE TABLE participants ('
				. 'id TEXT, first_name TEXT, last_name TEXT, gender TEXT, service_group INTEGER, '
				. 'active INTEGER, is_elder INTEGER, is_ministerial_servant INTEGER)'
			);
			$statement = $source->prepare('INSERT INTO participants VALUES (:id,:first,:last,:gender,:group_id,:active,:elder,:servant)');
			$statement->bindValue(':id', 'leader-2', SQLITE3_TEXT);
			$statement->bindValue(':first', 'Current', SQLITE3_TEXT);
			$statement->bindValue(':last', 'Leader', SQLITE3_TEXT);
			$statement->bindValue(':gender', 'M', SQLITE3_TEXT);
			$statement->bindValue(':group_id', 2, SQLITE3_INTEGER);
			$statement->bindValue(':active', $case['source']['active'], SQLITE3_INTEGER);
			$statement->bindValue(':elder', $case['source']['is_elder'], SQLITE3_INTEGER);
			$statement->bindValue(':servant', $case['source']['is_ministerial_servant'], SQLITE3_INTEGER);
			$statement->execute()?->finalize();
			$statement->close();

			$db = new ImportExportWpdb();
			$db->varResult = '1';
			$db->row = array_merge(
				array(
					'id' => 'leader-2',
					'group_id' => 2,
					'is_baptized' => 1,
				),
				$case['existing']
			);
			$db->rows = array($case['group']);
			$GLOBALS['wpdb'] = $db;
			$this->resetImportGroupState(array(2));

			try {
				(new ReflectionMethod(Import_Export::class, 'import_participants'))->invoke(null, $source, 2, 'update', false, array(), true);
				self::fail('Expected reconciliation to preserve current group leadership eligibility.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString($case['message'], $error->getMessage());
				self::assertSame(array(), $db->updates);
			} finally {
				$source->close();
			}
		}
	}

	public function test_reconciliation_allows_a_current_group_overseer_to_remain_an_appointed_servant(): void {
		$db = new ImportExportWpdb();
		$db->rows = array(
			array('id' => 2, 'primary_participant_id' => 'leader-2', 'assistant_participant_id' => null),
		);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Import_Export::class, 'assert_imported_participant_leadership_state');

		$method->invoke(
			null,
			'leader-2',
			array(
				'group_id' => 2,
				'active' => 1,
				'is_elder' => 0,
				'is_ministerial_servant' => 1,
			)
		);

		self::assertCount(1, $db->queries);
		self::assertStringContainsString('ORDER BY id FOR UPDATE', $db->queries[0]);
	}

	public function test_conflict_update_preserves_omitted_current_leadership_eligibility_fields(): void {
		$source = new SQLite3(':memory:');
		$source->enableExceptions(true);
		$source->exec('CREATE TABLE participants (id TEXT, first_name TEXT, last_name TEXT, gender TEXT, service_group INTEGER)');
		$source->exec("INSERT INTO participants VALUES ('leader-2','Current','Leader','M',2)");

		$db = new ImportExportWpdb();
		$db->varResult = '1';
		$db->row = array(
			'id' => 'leader-2',
			'group_id' => 2,
			'active' => 1,
			'is_elder' => 1,
			'is_ministerial_servant' => 0,
			'is_baptized' => 1,
		);
		$db->rows = array(array('id' => 2, 'primary_participant_id' => 'leader-2', 'assistant_participant_id' => null));
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(2));

		try {
			(new ReflectionMethod(Import_Export::class, 'import_participants'))->invoke(null, $source, 2, 'update', false, array(), true);
			self::assertCount(1, $db->updates);
			self::assertArrayNotHasKey('active', $db->updates[0]['data']);
			self::assertArrayNotHasKey('is_elder', $db->updates[0]['data']);
			self::assertArrayNotHasKey('is_ministerial_servant', $db->updates[0]['data']);
		} finally {
			$source->close();
		}
	}

	public function test_conflict_update_keeps_do_not_use_publishers_at_zero_percent(): void {
		foreach (array(1 => 0, 0 => 80) as $excluded => $expected) {
			$source = new SQLite3(':memory:');
			$source->enableExceptions(true);
			$source->exec('CREATE TABLE participants (id TEXT, first_name TEXT, last_name TEXT, gender TEXT, service_group INTEGER, recommendation_percentage INTEGER)');
			$source->exec("INSERT INTO participants VALUES ('person-1','Test','Person','F',2,80)");

			$db = new ImportExportWpdb();
			$db->varResult = '1';
			$db->row = array(
				'id' => 'person-1',
				'group_id' => 2,
				'active' => 1,
				'is_elder' => 0,
				'is_ministerial_servant' => 0,
				'is_baptized' => 1,
				'is_excluded_from_meeting_parts' => $excluded,
				'recommendation_percentage' => 0,
			);
			$db->rows = array();
			$GLOBALS['wpdb'] = $db;
			$this->resetImportGroupState(array(2));

			try {
				(new ReflectionMethod(Import_Export::class, 'import_participants'))->invoke(null, $source, 2, 'update', false, array(), true);
				self::assertCount(1, $db->updates);
				self::assertSame($expected, $db->updates[0]['data']['recommendation_percentage']);
			} finally {
				$source->close();
			}
		}
	}

	public function test_deletion_request_references_must_resolve_to_one_group(): void {
		$method = new ReflectionMethod(Import_Export::class, 'validated_deletion_request_group');
		self::assertSame(7, $method->invoke(null, 'family', 7, 'record', 7, 'family', 9));
		self::assertSame(9, $method->invoke(null, null, null, null, null, null, 9));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('different groups');
		$method->invoke(null, 'family', 7, 'record', 8, 'family', 9);
	}

	public function test_deletion_request_rejects_each_dangling_reference(): void {
		$method = new ReflectionMethod(Import_Export::class, 'validated_deletion_request_group');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('unknown emergency family');
		$method->invoke(null, 'missing-family', null, null, null, null, 9);
	}

	public function test_deletion_request_rejects_same_group_record_from_other_family(): void {
		$method = new ReflectionMethod(Import_Export::class, 'validated_deletion_request_group');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('different family');
		$method->invoke(null, 'family-a', 7, 'record', 7, 'family-b', 9);
	}

	public function test_destination_record_context_includes_authoritative_family(): void {
		$original = $GLOBALS['wpdb'];
		$wpdb = new ImportExportWpdb();
		$wpdb->row = array('group_id' => '7', 'family_id' => 'family-a');
		$GLOBALS['wpdb'] = $wpdb;
		$method = new ReflectionMethod(Import_Export::class, 'target_record_context');

		try {
			self::assertSame(
				array('group_id' => 7, 'family_id' => 'family-a'),
				$method->invoke(null, 'record-a')
			);
			self::assertStringContainsString('SELECT group_id,family_id', $wpdb->queries[0]);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_dry_run_transaction_helpers_verify_start_and_rollback(): void {
		$original = $GLOBALS['wpdb'];
		$wpdb = new ImportExportWpdb();
		$wpdb->queryResults = array(0, 0);
		$wpdb->transactionStates = array('1', '0');
		$GLOBALS['wpdb'] = $wpdb;
		$begin = new ReflectionMethod(Import_Export::class, 'begin_destination_transaction');
		$rollback = new ReflectionMethod(Import_Export::class, 'rollback_destination_transaction');

		try {
			$begin->invoke(null);
			$rollback->invoke(null);
			self::assertSame(array('START TRANSACTION', 'SELECT @@SESSION.in_transaction', 'ROLLBACK', 'SELECT @@SESSION.in_transaction'), $wpdb->queries);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_failed_dry_run_rollback_cannot_report_success(): void {
		$original = $GLOBALS['wpdb'];
		$wpdb = new ImportExportWpdb();
		$wpdb->queryResults = array(false);
		$GLOBALS['wpdb'] = $wpdb;
		$rollback = new ReflectionMethod(Import_Export::class, 'rollback_destination_transaction');

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('Could not roll back and verify');
			$rollback->invoke(null);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_import_audit_scope_includes_group_and_congregation_wide_changes(): void {
		$authorized = new ReflectionProperty(Import_Export::class, 'authorized_groups');
		$affected = new ReflectionProperty(Import_Export::class, 'affected_groups');
		$mark = new ReflectionMethod(Import_Export::class, 'mark_affected_scope');
		$ids = new ReflectionMethod(Import_Export::class, 'affected_group_ids');
		$authorized->setValue(null, array(2, 1));
		$affected->setValue(null, array());

		try {
			$mark->invoke(null, 'participants', 7);
			$mark->invoke(null, 'meeting_weeks', null);
			self::assertSame(array(1, 2, 7), $ids->invoke(null));
		} finally {
			$authorized->setValue(null, array());
			$affected->setValue(null, array());
		}
	}

	public function test_congregation_boundary_skip_resolves_the_existing_singleton_by_scope_not_source_id(): void {
		$method = new ReflectionMethod(Import_Export::class, 'write_congregation_boundary');
		$coordinates = array(
			array('lat' => -29.8, 'lng' => 10.7),
			array('lat' => -29.7, 'lng' => 10.8),
			array('lat' => -29.9, 'lng' => 10.9),
		);

		try {
			foreach (array(false, true) as $dryRun) {
				$wpdb = new ImportExportWpdb();
				$wpdb->resultSets = array(array(array(
					'id' => 'destination-boundary',
					'scope_key' => 'congregation',
					'name' => 'Keep destination',
				)));
				$GLOBALS['wpdb'] = $wpdb;
				$this->resetImportGroupState(array(2, 1));

				self::assertSame(
					'skipped',
					$method->invoke(
						null,
						'territory-boundary-9',
						'Source boundary',
						$coordinates,
						'2026-01-01 00:00:00',
						'skip',
						$dryRun
					)
				);
				self::assertSame(array(), $wpdb->inserts);
				self::assertSame(array(), $wpdb->updates);
				self::assertStringContainsString('WHERE scope_key = %s', $wpdb->queries[0]);
				self::assertStringContainsString('FOR UPDATE', $wpdb->queries[0]);
				$stats = (new ReflectionProperty(Import_Export::class, 'stats'))->getValue();
				self::assertSame(1, $stats['congregation_boundaries']['skipped']);
				self::assertSame(array(), (new ReflectionProperty(Import_Export::class, 'affected_groups'))->getValue());
			}
		} finally {
			$this->resetImportGroupState(array());
		}
	}

	public function test_optional_boundary_import_requires_security_capability_and_every_active_group(): void {
		if (! class_exists(SQLite3::class)) {
			$this->markTestSkipped('SQLite3 is unavailable.');
		}
		$source = $this->legacyBoundaryImportFixture(1);
		$method = new ReflectionMethod(Import_Export::class, 'authorize_congregation_boundary_import');
		$previousUserId = $GLOBALS['clm_test_current_user_id'];
		$previousUsers = $GLOBALS['clm_test_users'];

		try {
			$userId = 9201;
			$user = new WP_User($userId);
			$user->roles = array(Capabilities::ROLE_COORDINATOR);
			$user->caps = array(Capabilities::MANAGE_SECURITY => true);
			$user->allcaps = $user->caps;
			$GLOBALS['clm_test_users'][$userId] = $user;
			wp_set_current_user($userId);

			$db = new ImportExportWpdb();
			$db->userGroupIds = array(1);
			$db->activeGroupIds = array(1, 2);
			$GLOBALS['wpdb'] = $db;
			try {
				$method->invoke(null, $source);
				self::fail('Expected a partially scoped operator to be denied the congregation boundary import.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('requires access to every active group', $error->getMessage());
			}

			$db->userGroupIds = array(1, 2);
			self::assertTrue($method->invoke(null, $source));

			$user = new WP_User($userId);
			$user->roles = array(Capabilities::ROLE_COORDINATOR);
			$user->caps = array();
			$user->allcaps = array();
			$GLOBALS['clm_test_users'][$userId] = $user;
			try {
				$method->invoke(null, $source);
				self::fail('Expected an operator without security authority to be denied the congregation boundary import.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('requires the congregation security capability', $error->getMessage());
			}
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $previousUserId;
			$GLOBALS['clm_test_users'] = $previousUsers;
			$source->close();
		}
	}

	public function test_optional_boundary_import_scope_check_fails_closed_on_authoritative_read_errors(): void {
		if (! class_exists(SQLite3::class)) {
			$this->markTestSkipped('SQLite3 is unavailable.');
		}
		$source = $this->legacyBoundaryImportFixture(1);
		$method = new ReflectionMethod(Import_Export::class, 'authorize_congregation_boundary_import');
		$previousUserId = $GLOBALS['clm_test_current_user_id'];
		$previousUsers = $GLOBALS['clm_test_users'];

		try {
			$userId = 9202;
			$user = new WP_User($userId);
			$user->roles = array(Capabilities::ROLE_COORDINATOR);
			$user->caps = array(Capabilities::MANAGE_SECURITY => true);
			$user->allcaps = $user->caps;
			$GLOBALS['clm_test_users'][$userId] = $user;
			wp_set_current_user($userId);

			foreach (
				array(
					'failUserGroupRead' => 'Authoritative user scopes could not be read',
					'failActiveGroupRead' => 'Active groups could not be read',
				) as $failure => $message
			) {
				$db = new ImportExportWpdb();
				$db->userGroupIds = array(1, 2);
				$db->activeGroupIds = array(1, 2);
				$db->{$failure} = true;
				$GLOBALS['wpdb'] = $db;
				try {
					$method->invoke(null, $source);
					self::fail('Expected an authoritative scope read failure to abort the boundary import.');
				} catch (RuntimeException $error) {
					self::assertStringContainsString($message, $error->getMessage());
				}
				self::assertSame(array(), $db->inserts);
				self::assertSame(array(), $db->updates);
			}
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $previousUserId;
			$GLOBALS['clm_test_users'] = $previousUsers;
			$source->close();
		}
	}

	public function test_territory_import_without_a_source_boundary_does_not_require_global_scope(): void {
		if (! class_exists(SQLite3::class)) {
			$this->markTestSkipped('SQLite3 is unavailable.');
		}
		$method = new ReflectionMethod(Import_Export::class, 'authorize_congregation_boundary_import');
		$db = new ImportExportWpdb();
		$db->failUserGroupRead = true;
		$db->failActiveGroupRead = true;
		$GLOBALS['wpdb'] = $db;
		$source = $this->legacyBoundaryImportFixture(0, false);

		try {
			self::assertFalse($method->invoke(null, $source));
			self::assertTrue($source->exec('CREATE TABLE congregation_boundaries (id INTEGER PRIMARY KEY)'));
			self::assertTrue($method->invoke(null, $source));
			self::assertSame(0, $db->getColCalls);
		} finally {
			$source->close();
		}
	}

	public function test_congregation_boundary_update_retains_the_destination_id_and_global_encryption_context(): void {
		$method = new ReflectionMethod(Import_Export::class, 'write_congregation_boundary');
		$coordinates = array(
			array('lat' => -29.8, 'lng' => 10.7),
			array('lat' => -29.7, 'lng' => 10.8),
			array('lat' => -29.9, 'lng' => 10.9),
		);

		try {
			foreach (array(true, false) as $dryRun) {
				$wpdb = new ImportExportWpdb();
				$wpdb->resultSets = array(array(array(
					'id' => 'destination-boundary',
					'scope_key' => 'congregation',
					'name' => 'Old boundary',
				)));
				$GLOBALS['wpdb'] = $wpdb;
				$this->resetImportGroupState(array(2, 1));

				self::assertSame(
					'updated',
					$method->invoke(
						null,
						'territory-boundary-9',
						'Imported boundary',
						$coordinates,
						'2026-01-01 00:00:00',
						'update',
						$dryRun
					)
				);
				$stats = (new ReflectionProperty(Import_Export::class, 'stats'))->getValue();
				self::assertSame(1, $stats['congregation_boundaries']['updated']);
				self::assertSame(array(1, 2), (new ReflectionMethod(Import_Export::class, 'affected_group_ids'))->invoke(null));

				if ($dryRun) {
					self::assertSame(array(), $wpdb->updates);
					continue;
				}

				self::assertCount(1, $wpdb->updates);
				self::assertSame(
					array('id' => 'destination-boundary', 'scope_key' => 'congregation'),
					$wpdb->updates[0]['where']
				);
				self::assertSame('Imported boundary', $wpdb->updates[0]['data']['name']);
				self::assertNull($wpdb->updates[0]['data']['group_id']);
				self::assertSame(
					array('coordinates' => $coordinates),
					json_decode(
						Crypto::decrypt(
							(string) $wpdb->updates[0]['data']['geometry_encrypted'],
							'territory.geometry',
							'destination-boundary',
							null
						),
						true,
						8,
						JSON_THROW_ON_ERROR
					)
				);
			}
		} finally {
			$this->resetImportGroupState(array());
		}
	}

	public function test_congregation_boundary_insert_uses_the_source_id_for_dry_run_and_commit(): void {
		$method = new ReflectionMethod(Import_Export::class, 'write_congregation_boundary');
		$coordinates = array(
			array('lat' => -29.8, 'lng' => 10.7),
			array('lat' => -29.7, 'lng' => 10.8),
			array('lat' => -29.9, 'lng' => 10.9),
		);

		try {
			foreach (array(true, false) as $dryRun) {
				$wpdb = new ImportExportWpdb();
				$wpdb->resultSets = array(array());
				$GLOBALS['wpdb'] = $wpdb;
				$this->resetImportGroupState(array(1, 2));

				self::assertSame(
					'inserted',
					$method->invoke(
						null,
						'territory-boundary-9',
						'Imported boundary',
						$coordinates,
						'2026-01-01 00:00:00',
						'skip',
						$dryRun
					)
				);
				$stats = (new ReflectionProperty(Import_Export::class, 'stats'))->getValue();
				self::assertSame(1, $stats['congregation_boundaries']['inserted']);
				self::assertSame(array(1, 2), (new ReflectionMethod(Import_Export::class, 'affected_group_ids'))->invoke(null));

				if ($dryRun) {
					self::assertSame(array(), $wpdb->inserts);
					continue;
				}

				self::assertCount(1, $wpdb->inserts);
				self::assertSame('territory-boundary-9', $wpdb->inserts[0]['data']['id']);
				self::assertSame('congregation', $wpdb->inserts[0]['data']['scope_key']);
			}
		} finally {
			$this->resetImportGroupState(array());
		}
	}

	public function test_congregation_boundary_import_rejects_an_ambiguous_destination_scope(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->resultSets = array(array(
			array('id' => 'boundary-a', 'scope_key' => 'congregation'),
			array('id' => 'boundary-b', 'scope_key' => 'congregation'),
		));
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(1, 2));

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('more than one congregation-wide boundary');
			(new ReflectionMethod(Import_Export::class, 'write_congregation_boundary'))->invoke(
				null,
				'territory-boundary-9',
				'Imported boundary',
				array(
					array('lat' => -29.8, 'lng' => 10.7),
					array('lat' => -29.7, 'lng' => 10.8),
					array('lat' => -29.9, 'lng' => 10.9),
				),
				'2026-01-01 00:00:00',
				'update',
				false
			);
		} finally {
			self::assertSame(array(), $wpdb->inserts);
			self::assertSame(array(), $wpdb->updates);
			$this->resetImportGroupState(array());
		}
	}

	public function test_congregation_boundary_import_rejects_an_ambiguous_source(): void {
		if (! class_exists(SQLite3::class)) {
			$this->markTestSkipped('SQLite3 is unavailable.');
		}
		$source = new SQLite3(':memory:');
		$source->enableExceptions(true);
		$source->exec('CREATE TABLE territories (id INTEGER PRIMARY KEY, number INTEGER)');
		$source->exec('CREATE TABLE congregation_boundaries (id INTEGER PRIMARY KEY, name TEXT, coordinates TEXT, created_at TEXT)');
		$coordinates = '[{"lat":-29.8,"lng":10.7},{"lat":-29.7,"lng":10.8},{"lat":-29.9,"lng":10.9}]';
		$stmt = $source->prepare('INSERT INTO congregation_boundaries VALUES (:id,:name,:coordinates,:created_at)');
		foreach (array(1, 2) as $id) {
			$stmt->bindValue(':id', $id, SQLITE3_INTEGER);
			$stmt->bindValue(':name', 'Boundary ' . $id, SQLITE3_TEXT);
			$stmt->bindValue(':coordinates', $coordinates, SQLITE3_TEXT);
			$stmt->bindValue(':created_at', '2026-01-01', SQLITE3_TEXT);
			self::assertInstanceOf(SQLite3Result::class, $stmt->execute());
		}
		$stmt->close();
		$wpdb = new ImportExportWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(1, 2));

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('more than one congregation boundary');
			(new ReflectionMethod(Import_Export::class, 'import_territory'))->invoke(null, $source, 1, 'update', false);
		} finally {
			self::assertSame(array(), $wpdb->inserts);
			self::assertSame(array(), $wpdb->updates);
			$this->resetImportGroupState(array());
			$source->close();
		}
	}

	public function test_import_holds_the_access_mutex_from_authorization_through_commit(): void {
		$method = new ReflectionMethod(Import_Export::class, 'import_command');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode(
			'',
			array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)
		);

		$lock = strpos($source, 'Access::with_provisioning_lock(');
		$freshIdentity = strpos($source, 'self::refresh_importer_authorization_boundary()', $lock ?: 0);
		$supportLock = strpos($source, 'Support_Digest_Lock::with(', $freshIdentity ?: 0);
		$authorize = strpos($source, 'self::authorize_import_groups(');
		$begin = strpos($source, 'self::begin_destination_transaction()');
		$commit = strpos($source, 'self::commit_destination_transaction()');
		$close = strpos($source, 'self::close_source( $territory )', $commit ?: 0);
		self::assertIsInt($lock);
		self::assertIsInt($freshIdentity);
		self::assertIsInt($supportLock);
		self::assertIsInt($authorize);
		self::assertIsInt($begin);
		self::assertIsInt($commit);
		self::assertIsInt($close);
		self::assertLessThan($freshIdentity, $lock);
		self::assertLessThan($supportLock, $freshIdentity);
		self::assertLessThan($authorize, $supportLock);
		self::assertLessThan($begin, $authorize);
		self::assertLessThan($commit, $begin);
		self::assertLessThan($close, $commit);
	}

	public function test_import_scope_refresh_surrounds_territory_sync_and_every_rollback_path(): void {
		$method = new ReflectionMethod(Import_Export::class, 'import_command');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

		$grant = strpos($source, 'self::grant_import_group_scopes(');
		$transactionRefresh = strpos($source, 'self::refresh_importer_scope_cache( self::$authorized_groups )', $grant ?: 0);
		$territorySync = strpos($source, 'self::import_territory( $territory', $transactionRefresh ?: 0);
		$dryRunRollback = strpos($source, 'self::rollback_destination_transaction()', $territorySync ?: 0);
		$dryRunRestore = strpos($source, 'self::refresh_importer_scope_cache( $original_scope_groups )', $dryRunRollback ?: 0);
		$catch = strpos($source, '} catch ( \\Throwable $error )', $dryRunRestore ?: 0);
		$failureRollback = strpos($source, 'self::rollback_destination_transaction()', $catch ?: 0);
		$failureRestore = strpos($source, 'self::refresh_importer_scope_cache( $original_scope_groups )', $failureRollback ?: 0);

		foreach (array($grant, $transactionRefresh, $territorySync, $dryRunRollback, $dryRunRestore, $catch, $failureRollback, $failureRestore) as $position) {
			self::assertIsInt($position);
		}
		self::assertLessThan($transactionRefresh, $grant);
		self::assertLessThan($territorySync, $transactionRefresh);
		self::assertLessThan($dryRunRollback, $territorySync);
		self::assertLessThan($dryRunRestore, $dryRunRollback);
		self::assertLessThan($catch, $dryRunRestore);
		self::assertLessThan($failureRollback, $catch);
		self::assertLessThan($failureRestore, $failureRollback);
	}

	public function test_import_authorization_boundary_rejects_a_fresh_capability_revocation(): void {
		$db = new ImportExportWpdb();
		$db->userGroupIds = array(7);
		$db->activeGroupIds = array(7);
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(7));
		$user = $GLOBALS['clm_test_users'][950039];
		$user->caps[Capabilities::MANAGE_SECURITY] = false;
		$user->allcaps[Capabilities::MANAGE_SECURITY] = false;

		try {
			(new ReflectionMethod(Import_Export::class, 'refresh_importer_authorization_boundary'))->invoke(null);
			self::fail('A freshly revoked import capability remained authorized after the mutex boundary.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('no longer has permission', $error->getMessage());
		} finally {
			$this->resetImportGroupState(array());
		}
	}

	public function test_import_authorization_boundary_replaces_a_stale_prelock_scope_cache(): void {
		$db = new ImportExportWpdb();
		$db->rows = array(array('id' => 7, 'active' => 1, 'deleted_at' => null));
		$GLOBALS['wpdb'] = $db;
		$this->resetImportGroupState(array(7));
		$db->userGroupIds = array();
		$db->activeGroupIds = array(7);

		$boundary = new ReflectionMethod(Import_Export::class, 'refresh_importer_authorization_boundary');
		$authorize = new ReflectionMethod(Import_Export::class, 'authorize_import_groups');
		try {
			self::assertSame(array(), $boundary->invoke(null));
			self::assertSame(array(), Access::current_user_groups());
			$authorize->invoke(null, array(7));
			self::fail('A stale pre-lock group cache authorized a freshly revoked destination scope.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('does not satisfy the active Congregation Assistant group-scope policy', $error->getMessage());
		} finally {
			$this->resetImportGroupState(array());
		}
	}

	public function test_text_limit_is_applied_after_normalization_without_truncation(): void {
		$method = new ReflectionMethod(Import_Export::class, 'text');
		self::assertSame('12345', $method->invoke(null, '<b>12345</b>', 5, true, 'probe'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('exceeds the 5-character limit');
		$method->invoke(null, '<b>123456</b>', 5, true, 'probe');
	}

	public function test_emergency_source_column_bound_is_checked_before_row_fetch(): void {
		if (! class_exists(SQLite3::class)) {
			$this->markTestSkipped('SQLite3 is unavailable.');
		}
		$db = new SQLite3(':memory:');
		$db->enableExceptions(true);
		$db->exec('CREATE TABLE emergency_records (encrypted_payload TEXT NOT NULL)');
		$db->exec("INSERT INTO emergency_records VALUES ('1234')");
		$method = new ReflectionMethod(Import_Export::class, 'assert_source_column_bytes');

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('exceeds its 3-byte safety bound');
			$method->invoke(null, $db, 'emergency_records', 'encrypted_payload', 3);
		} finally {
			$db->close();
		}
	}

	public function test_out_of_range_territory_coordinate_is_rejected(): void {
		$method = new ReflectionMethod(Import_Export::class, 'coordinates');

		$this->expectException(RuntimeException::class);
		$method->invoke(null, array(array('lat' => 91, 'lng' => 30)), 'coordinates', 1);
	}

	public function test_territory_import_treats_tab_and_newline_completion_as_open_before_any_destination_write(): void {
		$db = $this->territoryImportFixture(true);
		$method = new ReflectionMethod(Import_Export::class, 'import_territory');

		try {
			foreach (array('skip', 'update') as $conflict) {
				foreach (array(false, true) as $dryRun) {
					$wpdb = new ImportExportWpdb();
					$GLOBALS['wpdb'] = $wpdb;
					$this->resetImportGroupState(array(7));

					try {
						$method->invoke(null, $db, 7, $conflict, $dryRun);
						self::fail('Expected ambiguous open territory assignments to be rejected.');
					} catch (RuntimeException $error) {
						self::assertStringContainsString('more than one open assignment', $error->getMessage());
					}

					self::assertSame(array(), $wpdb->inserts);
					self::assertSame(array(), $wpdb->updates);
					self::assertSame(array(), $wpdb->queries);
				}
			}
		} finally {
			$this->resetImportGroupState(array());
			$db->close();
		}
	}

	public function test_territory_import_preserves_completed_history_and_one_open_assignment(): void {
		$db = $this->territoryImportFixture(false);
		$method = new ReflectionMethod(Import_Export::class, 'import_territory');

		try {
			foreach (array('skip', 'update') as $conflict) {
				$wpdb = new ImportExportWpdb();
				$wpdb->rowResults = array(
					null,
					null,
					array('id' => 'territory-10', 'status' => 'active', 'is_exception' => 0, 'allocation_type' => 'service_group', 'allocation_group_id' => 7, 'allocation_purpose' => 'field_service'),
					null,
					null,
				);
				$GLOBALS['wpdb'] = $wpdb;
				$this->resetImportGroupState(array(7));
				$method->invoke(null, $db, 7, $conflict, false);

				$assignments = array_values(array_filter(
					$wpdb->inserts,
					static fn(array $insert): bool => 'wp_clm_territory_assignments' === $insert['table']
				));
				$territories = array_values(array_filter(
					$wpdb->inserts,
					static fn(array $insert): bool => 'wp_clm_territories' === $insert['table']
				));
				self::assertCount(1, $territories);
				self::assertSame('service_group', $territories[0]['data']['allocation_type']);
				self::assertSame(7, $territories[0]['data']['allocation_group_id']);
				self::assertSame('field_service', $territories[0]['data']['allocation_purpose']);
				self::assertSame('2026-02-01', $territories[0]['data']['allocation_assigned_date']);
				self::assertCount(2, $assignments);
				$cycles = array_values(array_filter(
					$wpdb->inserts,
					static fn(array $insert): bool => 'wp_clm_territory_allocation_cycles' === $insert['table']
				));
				self::assertCount(1, $cycles);
				self::assertSame('service_group', $cycles[0]['data']['allocation_type']);
				self::assertSame(7, $cycles[0]['data']['group_id']);
				self::assertSame('field_service', $cycles[0]['data']['allocation_purpose']);
				self::assertSame('2026-02-01', $cycles[0]['data']['assigned_date']);
				self::assertSame(1, $cycles[0]['data']['current_slot']);
				$actions = array_column(array_column($wpdb->inserts, 'data'), 'action_name');
				self::assertContains('territory.map_card.progress_source.reveal', $actions);
				self::assertContains('territory.allocation_cycle.create', $actions);
				self::assertSame('overseer', $assignments[0]['data']['assignee_type']);
				self::assertSame('overseer', $assignments[1]['data']['assignee_type']);
				self::assertSame('field_service', $assignments[0]['data']['allocation_purpose']);
				self::assertSame('field_service', $assignments[1]['data']['allocation_purpose']);
				self::assertNull($assignments[0]['data']['overseer_user_id']);
				self::assertNull($assignments[1]['data']['overseer_user_id']);
				self::assertSame('2026-01-31', $assignments[0]['data']['date_completed']);
				self::assertNull($assignments[1]['data']['date_completed']);
				$stats = (new ReflectionProperty(Import_Export::class, 'stats'))->getValue();
				self::assertSame(2, $stats['assignments']['read']);
			}

			foreach (array('skip', 'update') as $conflict) {
				$wpdb = new ImportExportWpdb();
				$GLOBALS['wpdb'] = $wpdb;
				$this->resetImportGroupState(array(7));
				$method->invoke(null, $db, 7, $conflict, true);
				self::assertSame(array(), $wpdb->inserts);
				self::assertSame(array(), $wpdb->updates);
				$stats = (new ReflectionProperty(Import_Export::class, 'stats'))->getValue();
				self::assertSame(2, $stats['territory_assignments']['inserted']);
			}
		} finally {
			$this->resetImportGroupState(array());
			$db->close();
		}
	}

	public function test_newly_provisioned_group_scope_is_refreshed_for_territory_cycle_sync_and_restored_after_rollback(): void {
		$db = $this->territoryImportFixture(false);
		$wpdb = new ImportExportWpdb();
		$wpdb->rowResults = array(
			null,
			null,
			array('id' => 'territory-10', 'status' => 'active', 'is_exception' => 0, 'allocation_type' => 'service_group', 'allocation_group_id' => 7, 'allocation_purpose' => 'field_service'),
			null,
			null,
		);
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array());
		(new ReflectionProperty(Import_Export::class, 'authorized_groups'))->setValue(null, array(7));

		$refresh = new ReflectionMethod(Import_Export::class, 'refresh_importer_scope_cache');
		$import = new ReflectionMethod(Import_Export::class, 'import_territory');
		try {
			// The command authorized a missing group while the Access cache still
			// represented the pre-transaction empty destination. Its uncommitted group
			// and scope rows are now authoritative on this connection.
			$wpdb->userGroupIds = array(7);
			$wpdb->activeGroupIds = array(7);
			$refresh->invoke(null, array(7));
			self::assertSame(array(7), Access::current_user_groups());

			$import->invoke(null, $db, 7, 'update', false);
			self::assertCount(
				1,
				array_filter(
					$wpdb->inserts,
					static fn(array $insert): bool => 'wp_clm_territory_allocation_cycles' === $insert['table']
				)
			);

			// A dry-run or failed import rolls those rows back. Re-reading durable
			// state must remove the transactional grant from the request cache too.
			$wpdb->userGroupIds = array();
			$wpdb->activeGroupIds = array();
			$refresh->invoke(null, array());
			self::assertSame(array(), Access::current_user_groups());
		} finally {
			$this->resetImportGroupState(array());
			$db->close();
		}
	}

	public function test_territory_import_streams_assignment_history_in_two_bounded_passes(): void {
		$method = new ReflectionMethod(Import_Export::class, 'import_territory');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode(
			'',
			array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)
		);

		self::assertStringNotContainsString('iterator_to_array', $source);
		self::assertSame(2, substr_count($source, "self::source_rows( \$db, 'assignments'"));
		self::assertStringContainsString("array( 'territory_id', 'date_assigned', 'date_completed' )", $source);
		self::assertStringContainsString("\$assignment_columns, array(), true, false", $source);
		$territoryWrite = strpos($source, 'self::write_row(', strpos($source, "self::source_rows( \$db, 'territories'"));
		$cycleSync = strpos($source, 'self::synchronize_imported_territory_cycle( $id, $dry_run )', $territoryWrite ?: 0);
		$assignmentStream = strpos($source, "self::source_rows( \$db, 'assignments', \$assignment_columns", $cycleSync ?: 0);
		self::assertIsInt($territoryWrite);
		self::assertIsInt($cycleSync);
		self::assertIsInt($assignmentStream);
		self::assertLessThan($cycleSync, $territoryWrite);
		self::assertLessThan($assignmentStream, $cycleSync);
	}

	public function test_completed_import_history_does_not_allocate_the_territory(): void {
		$db = $this->territoryImportFixture(false);
		$db->exec("UPDATE assignments SET date_completed = '2026-02-28' WHERE id = 1");
		$wpdb = new ImportExportWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(7));

		try {
			(new ReflectionMethod(Import_Export::class, 'import_territory'))->invoke(null, $db, 7, 'update', false);
			$territories = array_values(array_filter(
				$wpdb->inserts,
				static fn(array $insert): bool => 'wp_clm_territories' === $insert['table']
			));
			self::assertCount(1, $territories);
			self::assertSame('unassigned', $territories[0]['data']['allocation_type']);
			self::assertNull($territories[0]['data']['allocation_group_id']);
			self::assertSame('field_service', $territories[0]['data']['allocation_purpose']);
			self::assertNull($territories[0]['data']['allocation_assigned_date']);
			self::assertSame(
				array(),
				array_values(array_filter(
					$wpdb->inserts,
					static fn(array $insert): bool => 'wp_clm_territory_allocation_cycles' === $insert['table']
				))
			);
		} finally {
			$this->resetImportGroupState(array());
			$db->close();
		}
	}

	public function test_open_import_allocation_reconciles_only_neutral_destination_metadata(): void {
		$method = new ReflectionMethod(Import_Export::class, 'reconcile_imported_territory_allocation');
		$expected = array(
			'allocation_type' => 'service_group',
			'allocation_group_id' => 7,
			'allocation_purpose' => 'field_service',
		);
		$neutral = array(
			'allocation_type' => 'unassigned',
			'allocation_group_id' => null,
			'allocation_purpose' => 'field_service',
		);

		self::assertSame($expected, $method->invoke(null, $neutral, $expected, true, 'update'));
		self::assertSame($neutral, $method->invoke(null, $neutral, $expected, false, 'update'));
		self::assertSame($expected, $method->invoke(null, $expected, $expected, true, 'skip'));

		foreach (
			array(
				array($neutral, 'skip', '--conflict=update'),
				array(
					array(
						'allocation_type' => 'circuit_overseer',
						'allocation_group_id' => null,
						'allocation_purpose' => 'field_service',
					),
					'update',
					'explicit destination territory responsibility',
				),
			) as $case
		) {
			try {
				$method->invoke(null, $case[0], $expected, true, $case[1]);
				self::fail('An unsafe imported open-assignment allocation was accepted.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString($case[2], $error->getMessage());
			}
		}
	}

	public function test_repeat_import_synchronizes_the_existing_cycle_schedule_without_creating_a_duplicate(): void {
		$wpdb = new ImportExportWpdb();
		$wpdb->lastTerritoryState = array(
			'id' => 'territory-10',
			'group_id' => 7,
			'allocation_type' => 'service_group',
			'allocation_group_id' => 7,
			'allocation_purpose' => 'field_service',
			'allocation_assigned_date' => '2026-02-01',
			'allocation_estimated_completion_date' => '2026-02-20',
			'number' => 10,
			'locality' => 'Imported territory',
			'status' => 'active',
			'is_exception' => 0,
		);
		$wpdb->currentCycle = array(
			'id' => 'cycle-10',
			'territory_id' => 'territory-10',
			'group_id' => 7,
			'allocation_type' => 'service_group',
			'allocation_purpose' => 'field_service',
			'assigned_date' => '2026-01-31',
			'estimated_completion_date' => null,
			'status' => 'in_progress',
			'date_completed' => null,
			'current_slot' => 1,
			'row_version' => 3,
		);
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(7));

		(new ReflectionMethod(Import_Export::class, 'synchronize_imported_territory_cycle'))->invoke(null, 'territory-10', false);

		self::assertSame('2026-02-01', $wpdb->currentCycle['assigned_date']);
		self::assertSame('2026-02-20', $wpdb->currentCycle['estimated_completion_date']);
		self::assertSame(4, $wpdb->currentCycle['row_version']);
		self::assertSame(
			array(),
			array_values(array_filter(
				$wpdb->inserts,
				static fn(array $insert): bool => 'wp_clm_territory_allocation_cycles' === $insert['table']
			))
		);
		self::assertContains(
			'territory.allocation_cycle.schedule_update',
			array_column(array_column($wpdb->inserts, 'data'), 'action_name')
		);
	}

	public function test_repeat_legacy_assignment_import_preserves_the_field_service_snapshot(): void {
		$method = new ReflectionMethod(Import_Export::class, 'validate_imported_assignment_purpose');

		self::assertSame(
			array('allocation_purpose' => 'field_service'),
			$method->invoke(null, array('allocation_purpose' => 'field_service'))
		);
		self::assertSame(
			array('allocation_purpose' => 'field_service'),
			$method->invoke(null, array())
		);

		try {
			$method->invoke(null, array('allocation_purpose' => 'convention_campaign'));
			self::fail('A repeat legacy import overwrote a different purpose snapshot.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('stored purpose snapshot', $error->getMessage());
		}
	}

	public function test_changed_imported_territory_geometry_invalidates_and_audits_the_saved_card_before_overwrite(): void {
		$db = $this->territoryGeometryImportFixture();
		$method = new ReflectionMethod(Import_Export::class, 'import_territory');
		$existing = array(
			'id' => 'territory-10',
			'group_id' => 7,
			'geometry_encrypted' => $this->encryptedTerritoryGeometry(array(
				'coordinates' => array(
					array('lat' => -25.1, 'lng' => 27.1),
					array('lat' => -25.2, 'lng' => 27.2),
					array('lat' => -25.3, 'lng' => 27.3),
				),
				'highlightedRoads' => array(),
			)),
		);
		$wpdb = new ImportExportWpdb();
		$wpdb->rowResults = array($existing, array('territory_id' => 'territory-10', 'group_id' => 7));
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(7));

		try {
			$method->invoke(null, $db, 7, 'update', false);
			self::assertSame(
				array(array(
					'table' => 'wp_clm_territory_map_cards',
					'where' => array('territory_id' => 'territory-10', 'group_id' => 7),
				)),
				$wpdb->deletes
			);
			$audit = array_values(array_filter(
				$wpdb->inserts,
				static fn(array $insert): bool => 'wp_clm_audit_log' === $insert['table']
			));
			self::assertCount(1, $audit);
			self::assertSame('territory.map_card.invalidate_geometry', $audit[0]['data']['action_name']);
			self::assertSame('territory_map_card', $audit[0]['data']['object_type']);
			self::assertSame('territory-10', $audit[0]['data']['object_id']);
			self::assertSame(7, $audit[0]['data']['actor_group_id']);
			self::assertSame(array('deleted' => true), json_decode((string) $audit[0]['data']['metadata'], true, 8, JSON_THROW_ON_ERROR));

			$operations = array_column($wpdb->writeEvents, 'operation');
			self::assertSame(array('delete', 'insert', 'update'), $operations);
			self::assertSame('wp_clm_territories', $wpdb->updates[0]['table']);
		} finally {
			$this->resetImportGroupState(array());
			$db->close();
		}
	}

	public function test_territory_import_keeps_cards_for_unchanged_skipped_and_validation_only_geometry(): void {
		$method = new ReflectionMethod(Import_Export::class, 'import_territory');
		$sourceGeometry = array(
			'coordinates' => array(
				array('lat' => -26.1, 'lng' => 28.1),
				array('lat' => -26.2, 'lng' => 28.2),
				array('lat' => -26.3, 'lng' => 28.3),
			),
			'highlightedRoads' => array(),
		);
		$changedGeometry = array(
			'coordinates' => array(
				array('lat' => -25.1, 'lng' => 27.1),
				array('lat' => -25.2, 'lng' => 27.2),
				array('lat' => -25.3, 'lng' => 27.3),
			),
			'highlightedRoads' => array(),
		);

		foreach (
			array(
				array('update', false, $sourceGeometry),
				array('skip', false, $changedGeometry),
				array('update', true, $changedGeometry),
			) as $case
		) {
			$db = $this->territoryGeometryImportFixture();
			$wpdb = new ImportExportWpdb();
			$wpdb->rowResults = array(array(
				'id' => 'territory-10',
				'group_id' => 7,
				'geometry_encrypted' => $this->encryptedTerritoryGeometry($case[2]),
			));
			$GLOBALS['wpdb'] = $wpdb;
			$this->resetImportGroupState(array(7));

			try {
				$method->invoke(null, $db, 7, $case[0], $case[1]);
				self::assertSame(array(), $wpdb->deletes);
				self::assertFalse((bool) array_filter(
					$wpdb->inserts,
					static fn(array $insert): bool => 'territory.map_card.invalidate_geometry' === ($insert['data']['action_name'] ?? null)
				));
			} finally {
				$this->resetImportGroupState(array());
				$db->close();
			}
		}
	}

	public function test_territory_import_rejects_an_open_assignment_for_a_hidden_source_territory(): void {
		foreach (
			array(
				array("status = 'retired'", array('id' => 'territory-10', 'status' => 'retired', 'is_exception' => 0)),
				array('is_exception = 1', array('id' => 'territory-10', 'status' => 'active', 'is_exception' => 1)),
			) as $case
		) {
			$change = $case[0];
			$hidden = $case[1];
			foreach (array(true, false) as $dryRun) {
				$db = $this->territoryImportFixture(false);
				$db->exec('UPDATE territories SET ' . $change . ' WHERE id = 10');
				$wpdb = new ImportExportWpdb();
				$wpdb->rowResults = array(null, null, $dryRun ? null : $hidden);
				$GLOBALS['wpdb'] = $wpdb;
				$this->resetImportGroupState(array(7));

				try {
					$method = new ReflectionMethod(Import_Export::class, 'import_territory');
					$method->invoke(null, $db, 7, 'skip', $dryRun);
					self::fail('Expected an open assignment for a hidden source territory to be rejected.');
				} catch (RuntimeException $error) {
					self::assertStringContainsString('retired, transferred, or exception destination territory', $error->getMessage());
					self::assertFalse((bool) array_filter(
						$wpdb->writeEvents,
						static fn(array $event): bool => 'territory-assignment-1' === ($event['data']['id'] ?? null)
					));
				} finally {
					$this->resetImportGroupState(array());
					$db->close();
				}
			}
		}
	}

	public function test_destination_open_assignment_check_preserves_skip_and_blocks_unsafe_writes(): void {
		$method = new ReflectionMethod(Import_Export::class, 'assert_destination_open_assignment_slot');
		$wpdb = new ImportExportWpdb();
		$active = array('id' => 'territory-10', 'status' => 'active', 'is_exception' => 0);
		$existing = array('id' => 'territory-assignment-1');
		$wpdb->rowResults = array($active, $existing);
		$wpdb->varResult = 'open-peer';
		$GLOBALS['wpdb'] = $wpdb;

		$method->invoke(null, 'territory-10', 'territory-assignment-1', null, 'skip');
		self::assertCount(2, $wpdb->queries);

		$wpdb->queries = array();
		$wpdb->rowResults = array($active, $existing);
		try {
			$method->invoke(null, 'territory-10', 'territory-assignment-1', null, 'update');
			self::fail('Expected an unsafe update to be rejected.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('already has an open assignment', $error->getMessage());
		}
		self::assertCount(3, $wpdb->queries);

		$wpdb->queries = array();
		$method->invoke(null, 'territory-10', 'territory-assignment-1', '2026-01-31', 'update');
		self::assertSame(array(), $wpdb->queries);
	}

	public function test_destination_open_assignment_check_rejects_hidden_territories_before_skip_handling(): void {
		$method = new ReflectionMethod(Import_Export::class, 'assert_destination_open_assignment_slot');

		foreach (
			array(
				array('id' => 'territory-10', 'status' => 'retired', 'is_exception' => 0),
				array('id' => 'territory-10', 'status' => 'active', 'is_exception' => 1),
			) as $territory
		) {
			foreach (array('skip', 'update') as $conflict) {
				$wpdb = new ImportExportWpdb();
				$wpdb->rowResults = array($territory);
				$GLOBALS['wpdb'] = $wpdb;

				try {
					$method->invoke(null, 'territory-10', 'territory-assignment-1', null, $conflict);
					self::fail('Expected a hidden destination territory to require reconciliation.');
				} catch (RuntimeException $error) {
					self::assertStringContainsString('retired, transferred, or exception destination territory', $error->getMessage());
					self::assertCount(1, $wpdb->queries);
					self::assertStringContainsString('FOR UPDATE', $wpdb->queries[0]);
				}
			}
		}
	}

	public function test_destination_open_assignment_check_uses_planned_dry_run_visibility_except_for_skips(): void {
		$method = new ReflectionMethod(Import_Export::class, 'assert_destination_open_assignment_slot');
		$hiddenPlan = array('status' => 'retired', 'is_exception' => 0, 'dry_run' => true);
		$active = array('id' => 'territory-10', 'status' => 'active', 'is_exception' => 0);

		foreach (array('inserted', 'updated') as $outcome) {
			$wpdb = new ImportExportWpdb();
			$wpdb->rowResults = array('inserted' === $outcome ? null : $active);
			$GLOBALS['wpdb'] = $wpdb;

			try {
				$method->invoke(null, 'territory-10', 'territory-assignment-1', null, 'update', array_merge($hiddenPlan, array('outcome' => $outcome)));
				self::fail('Expected planned hidden dry-run state to reject an open assignment.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('retired, transferred, or exception destination territory', $error->getMessage());
			}
		}

		$wpdb = new ImportExportWpdb();
		$wpdb->rowResults = array($active, array('id' => 'territory-assignment-1'));
		$GLOBALS['wpdb'] = $wpdb;
		$method->invoke(
			null,
			'territory-10',
			'territory-assignment-1',
			null,
			'skip',
			array_merge($hiddenPlan, array('outcome' => 'skipped'))
		);
		self::assertCount(2, $wpdb->queries);
	}

	public function test_territory_update_completes_existing_history_before_opening_its_successor(): void {
		$db = $this->territoryImportFixture(false);
		$method = new ReflectionMethod(Import_Export::class, 'import_territory');
		$wpdb = new ImportExportWpdb();
		$wpdb->rowResults = array(
			null,
			array(
				'id' => 'territory-assignment-2',
				'territory_id' => 'territory-10',
				'group_id' => 7,
				'date_completed' => null,
			),
			array('id' => 'territory-10', 'status' => 'active', 'is_exception' => 0, 'allocation_type' => 'service_group', 'allocation_group_id' => 7, 'allocation_purpose' => 'field_service'),
			null,
			null,
		);
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(7));

		try {
			$method->invoke(null, $db, 7, 'update', false);
			$assignmentWrites = array_values(array_filter(
				$wpdb->writeEvents,
				static fn(array $event): bool => 'wp_clm_territory_assignments' === $event['table']
			));
			self::assertCount(2, $assignmentWrites);
			self::assertSame('update', $assignmentWrites[0]['operation']);
			self::assertSame('territory-assignment-2', $assignmentWrites[0]['data']['id']);
			self::assertSame('2026-01-31', $assignmentWrites[0]['data']['date_completed']);
			self::assertSame('insert', $assignmentWrites[1]['operation']);
			self::assertSame('territory-assignment-1', $assignmentWrites[1]['data']['id']);
			self::assertNull($assignmentWrites[1]['data']['date_completed']);
		} finally {
			$this->resetImportGroupState(array());
			$db->close();
		}
	}

	public function test_territory_skip_keeps_an_existing_matching_open_assignment_as_a_no_op(): void {
		$db = $this->territoryImportFixture(false);
		$method = new ReflectionMethod(Import_Export::class, 'import_territory');
		$existing = array(
			'id' => 'territory-assignment-1',
			'territory_id' => 'territory-10',
			'group_id' => 7,
			'date_completed' => null,
		);
		$wpdb = new ImportExportWpdb();
		$wpdb->rowResults = array(
			null,
			null,
			array('id' => 'territory-10', 'status' => 'active', 'is_exception' => 0, 'allocation_type' => 'service_group', 'allocation_group_id' => 7, 'allocation_purpose' => 'field_service'),
			$existing,
			$existing,
		);
		$wpdb->varResult = 'unexpected-open-peer';
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(7));

		try {
			$method->invoke(null, $db, 7, 'skip', false);
			$openWrites = array_values(array_filter(
				$wpdb->writeEvents,
				static fn(array $event): bool => 'territory-assignment-1' === ($event['data']['id'] ?? null)
			));
			self::assertSame(array(), $openWrites);
			self::assertFalse((bool) array_filter(
				$wpdb->queries,
				static fn(string $query): bool => str_contains($query, 'territory_id = %s AND id <> %s')
			));
			self::assertCount(
				1,
				array_filter(
					$wpdb->inserts,
					static fn(array $insert): bool => 'wp_clm_territory_allocation_cycles' === $insert['table']
				)
			);
		} finally {
			$this->resetImportGroupState(array());
			$db->close();
		}
	}

	public function test_territory_import_rejects_an_existing_open_peer_before_the_open_write(): void {
		$db = $this->territoryImportFixture(false);
		$method = new ReflectionMethod(Import_Export::class, 'import_territory');

		try {
			foreach (array('skip', 'update') as $conflict) {
				foreach (array(false, true) as $dryRun) {
					$wpdb = new ImportExportWpdb();
					$wpdb->rowResults = array(
						null,
						null,
						array('id' => 'territory-10', 'status' => 'active', 'is_exception' => 0, 'allocation_type' => 'service_group', 'allocation_group_id' => 7, 'allocation_purpose' => 'field_service'),
						null,
					);
					$wpdb->varResult = 'existing-open-peer';
					$GLOBALS['wpdb'] = $wpdb;
					$this->resetImportGroupState(array(7));

					try {
						$method->invoke(null, $db, 7, $conflict, $dryRun);
						self::fail('Expected an existing destination open assignment to be rejected.');
					} catch (RuntimeException $error) {
						self::assertStringContainsString('already has an open assignment', $error->getMessage());
					}

					$openWrites = array_values(array_filter(
						$wpdb->inserts,
						static fn(array $insert): bool => 'territory-assignment-1' === ($insert['data']['id'] ?? null)
					));
					self::assertSame(array(), $openWrites);
				}
			}
		} finally {
			$this->resetImportGroupState(array());
			$db->close();
		}
	}

	private function legacySupportFixture(): SQLite3 {
		$db = new SQLite3(':memory:');
		$db->enableExceptions(true);
		$db->exec('CREATE TABLE meeting_weeks (id TEXT, week_date TEXT, month INTEGER, year INTEGER)');
		$db->exec("INSERT INTO meeting_weeks VALUES ('week-1','JULY 4',7,2030),('week-2','JULY 11',7,2030),('week-3','JULY 18',7,2030)");
		$db->exec('CREATE TABLE meeting_parts (id TEXT, meeting_week_id TEXT, part_type TEXT)');
		$db->exec('CREATE TABLE assignments (id TEXT, meeting_part_id TEXT, participant_id TEXT, role TEXT)');
		$db->exec('CREATE TABLE support_assignments (id TEXT, meeting_week_id TEXT, role TEXT, participant_id TEXT)');
		$db->exec('CREATE TABLE public_talks (id TEXT, date TEXT, speaker_participant_id TEXT, status TEXT, is_local INTEGER)');
		return $db;
	}

	private function legacyTalkImportFixture(bool $withInternalRoles): SQLite3 {
		$db = new SQLite3(':memory:');
		$db->enableExceptions(true);
		$optional = $withInternalRoles ? ', chairman_participant_id TEXT, watchtower_reader_participant_id TEXT' : '';
		$db->exec(
			'CREATE TABLE public_talks ('
			. 'id TEXT, date TEXT, talk_number INTEGER, title TEXT, speaker_name TEXT, speaker_congregation TEXT, '
			. 'is_local INTEGER, speaker_participant_id TEXT, song_number INTEGER, has_media INTEGER, media_notes TEXT, '
			. 'hospitality INTEGER, status TEXT, notes TEXT, speaker_email TEXT, reminded7_at TEXT, reminded1_at TEXT, '
			. 'created_at TEXT, updated_at TEXT, media_file TEXT'
			. $optional
			. ')'
		);
		return $db;
	}

	/** @return list<array<string,mixed>> */
	private function destinationMeetingWeeks(): array {
		return array(
			array('id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030),
			array('id' => 'week-2', 'week_date' => 'JULY 11', 'month' => 7, 'year' => 2030),
			array('id' => 'week-3', 'week_date' => 'JULY 18', 'month' => 7, 'year' => 2030),
		);
	}

	/**
	 * @param array<string,array<string,bool>> $touches Changed destination IDs by category.
	 * @param list<array<string,mixed>> $weeks Destination meeting weeks.
	 * @param list<array<string,mixed>> $support Destination support assignments.
	 * @param list<array<string,mixed>> $meeting Destination meeting assignments.
	 * @param list<array<string,mixed>> $talks Destination public talks.
	 */
	private function setDestinationSupportState(array $touches, array $weeks, array $support, array $meeting, array $talks): void {
		$state = array(
			'weeks' => array(),
			'parts' => array(),
			'assignments' => array(),
			'support' => array(),
			'talks' => array(),
		);
		foreach ($touches as $kind => $ids) {
			$state[$kind] = $ids;
		}
		(new ReflectionProperty(Import_Export::class, 'support_import_touches'))->setValue(null, $state);
		$db = new ImportExportWpdb();
		$db->resultSets = array($weeks, $support, $meeting, $talks);
		$GLOBALS['wpdb'] = $db;
	}

	/** @return array<string,array<string,mixed>> */
	private function scopedSupportRoles(): array {
		$base = array(
			'label' => 'Scoped support role',
			'enabled' => true,
			'approvalField' => 'is_approved_hall_attendant',
			'kind' => 'hall',
			'section' => 'security',
			'genders' => array('M', 'F'),
			'cooldownWeeks' => 1,
		);
		return array(
			'midweekonly' => $base + array('meetingScope' => 'midweek'),
			'weekendonly' => $base + array('meetingScope' => 'weekend'),
		);
	}

	private function territoryImportFixture(bool $ambiguous): SQLite3 {
		$db = new SQLite3(':memory:');
		$db->enableExceptions(true);
		$db->exec(
			'CREATE TABLE territories ('
			. 'id INTEGER PRIMARY KEY, number INTEGER, locality TEXT, coordinates TEXT, highlighted_roads TEXT, '
			. 'status TEXT, is_exception INTEGER, exception_reason TEXT, notes TEXT, created_at TEXT, updated_at TEXT)'
		);
		$db->exec(
			"INSERT INTO territories VALUES (10,101,'North','[{\"lat\":-26.1,\"lng\":28.1},{\"lat\":-26.2,\"lng\":28.2},{\"lat\":-26.3,\"lng\":28.3}]','[]','active',0,'','Private notes','2026-01-01','2026-01-01')"
		);
		$db->exec(
			'CREATE TABLE assignments ('
			. 'id INTEGER PRIMARY KEY, territory_id INTEGER, overseer_id INTEGER, service_year TEXT, '
			. 'date_assigned TEXT, date_completed TEXT, created_at TEXT)'
		);
		$db->exec("INSERT INTO assignments VALUES (1,10,2,'2026','2026-02-01',char(9) || char(10),'2026-02-01')");
		$db->exec("INSERT INTO assignments VALUES (2,10,1,'2026','2026-01-01','2026-01-31','2026-01-01')");
		if ($ambiguous) {
			$db->exec("INSERT INTO assignments VALUES (3,10,3,'2026','2026-03-01',NULL,'2026-03-01')");
		}

		return $db;
	}

	private function territoryGeometryImportFixture(): SQLite3 {
		$db = new SQLite3(':memory:');
		$db->enableExceptions(true);
		$db->exec(
			'CREATE TABLE territories ('
			. 'id INTEGER PRIMARY KEY, number INTEGER, locality TEXT, coordinates TEXT, highlighted_roads TEXT, '
			. 'status TEXT, is_exception INTEGER, exception_reason TEXT, notes TEXT, created_at TEXT, updated_at TEXT)'
		);
		$db->exec(
			"INSERT INTO territories VALUES (10,101,'North','[{\"lat\":-26.1,\"lng\":28.1},{\"lat\":-26.2,\"lng\":28.2},{\"lat\":-26.3,\"lng\":28.3}]','[]','active',0,'','Private notes','2026-01-01','2026-01-01')"
		);
		return $db;
	}

	private function legacyBoundaryImportFixture(int $count, bool $createTable = true): SQLite3 {
		$db = new SQLite3(':memory:');
		$db->enableExceptions(true);
		if (! $createTable) {
			return $db;
		}
		$db->exec('CREATE TABLE congregation_boundaries (id INTEGER PRIMARY KEY)');
		for ($id = 1; $id <= $count; ++$id) {
			$db->exec('INSERT INTO congregation_boundaries (id) VALUES (' . $id . ')');
		}
		return $db;
	}

	/** @param array<string,mixed> $geometry */
	private function encryptedTerritoryGeometry(array $geometry): string {
		return Crypto::encrypt(
			(string) wp_json_encode($geometry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
			'territory.geometry',
			'territory-10',
			7
		);
	}

	/** @param list<array<string,mixed>> $periods */
	private function assertParticipantAvailabilityImportRejected(array $periods, string $message): void {
		$source = new SQLite3(':memory:');
		$source->enableExceptions(true);
		$source->exec('CREATE TABLE participants (id TEXT, first_name TEXT, last_name TEXT, gender TEXT, away_periods TEXT, service_group INTEGER)');
		$statement = $source->prepare('INSERT INTO participants VALUES (:id,:first,:last,:gender,:away,:group_id)');
		$statement->bindValue(':id', 'participant-1', SQLITE3_TEXT);
		$statement->bindValue(':first', 'Ada', SQLITE3_TEXT);
		$statement->bindValue(':last', 'Example', SQLITE3_TEXT);
		$statement->bindValue(':gender', 'F', SQLITE3_TEXT);
		$statement->bindValue(':away', wp_json_encode($periods, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), SQLITE3_TEXT);
		$statement->bindValue(':group_id', 1, SQLITE3_INTEGER);
		$statement->execute()?->finalize();
		$statement->close();

		$wpdb = new ImportExportWpdb();
		$wpdb->varResult = '1';
		$GLOBALS['wpdb'] = $wpdb;
		$this->resetImportGroupState(array(1));

		try {
			(new ReflectionMethod(Import_Export::class, 'import_participants'))->invoke(null, $source, 1, 'error', false, array(), true);
			self::fail('Expected invalid participant availability to be rejected before persistence.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString($message, $error->getMessage());
			self::assertSame(array(), $wpdb->inserts);
		} finally {
			$this->resetImportGroupState(array());
			$source->close();
		}
	}

	/** @param list<int> $authorizedGroups */
	private function resetImportGroupState(array $authorizedGroups): void {
		(new ReflectionProperty(Import_Export::class, 'authorized_groups'))->setValue(null, $authorizedGroups);
		if ($GLOBALS['wpdb'] instanceof ImportExportWpdb) {
			$GLOBALS['wpdb']->userGroupIds = $authorizedGroups;
			$GLOBALS['wpdb']->activeGroupIds = $authorizedGroups;
		}
		$groupCache = new ReflectionProperty(Access::class, 'group_cache');
		$cachedGroups = $groupCache->getValue();
		$cachedGroups[950039] = $authorizedGroups;
		$groupCache->setValue(null, $cachedGroups);
		(new ReflectionProperty(Import_Export::class, 'known_ids'))->setValue(null, array());
		(new ReflectionProperty(Import_Export::class, 'known_groups'))->setValue(null, array());
		(new ReflectionProperty(Import_Export::class, 'affected_groups'))->setValue(null, array());
		(new ReflectionProperty(Import_Export::class, 'stats'))->setValue(null, array());
	}
}
