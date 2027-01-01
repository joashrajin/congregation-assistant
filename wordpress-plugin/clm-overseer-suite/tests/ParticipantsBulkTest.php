<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\CryptoException;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Migration_State;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Rest\Controller;
use CLM\OverseerSuite\Rest\Routes;
use PHPUnit\Framework\TestCase;

/** Transaction-aware participant and audit database double. */
final class ParticipantsBulkWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var list<int> */
	public array $scopes = array(1, 2);
	/** @var list<int> */
	public array $activeGroups = array(1, 2);
	/** @var array<string,array<string,bool>> */
	public array $references = array();
	/** @var list<array<string,mixed>> */
	public array $revisions = array();
	/** @var list<array<string,mixed>> */
	public array $revisionAssignments = array();
	public array $territoryRequestDeletes = array();
	/** @var list<array<string,string>> */
	public array $reportDelegateDeletes = array();
	/** @var list<array<string,string>> */
	public array $hospitalityDeletes = array();
	/** @var list<array{0:string,1:array<string,string>}> */
	public array $outlineDeletes = array();
	/** @var list<array<string,string>> */
	public array $noticeDeletes = array();
	/** @var list<array{0:string,1:array<string,string>}> What they wrote for the Notice Board. */
	public array $boardDeletes = array();
	/** @var list<array{array<string,mixed>,array<string,mixed>}> Updates of the notices that are up: data and where. */
	public array $boardUpdates = array();
	/** @var list<array{array<string,mixed>,array<string,mixed>}> */
	public array $conductorUpdates = array();
	/** @var list<array<string,mixed>> Single weekends on which a deleted publisher only waited to conduct. */
	public array $conductorDeletes = array();
	/** @var list<array{0:string,1:array<string,string>}> */
	public array $pioneerDeletes = array();
	/** @var list<string> */
	public array $releasedReportSenders = array();
	/** @var list<array{array<string,mixed>,array<string,mixed>}> Attendance updates: data and where. */
	public array $attendanceUpdates = array();
	/** @var list<array<string,mixed>> */
	public array $departureMeetingRows = array();
	/** @var list<array<string,mixed>> */
	public array $departureSupportRows = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var array<string,mixed>|null */
	public ?array $migrationSetting = null;
	/** @var list<string> */
	public array $queries = array();
	public int $updateCalls = 0;
	public int $participantDeviceRevocations = 0;
	public bool $failAudit = false;
	public bool $failParticipantDeviceRevocation = false;
	public bool $revokeSessionOnNextAccessLock = false;
	public ?string $failReferenceTable = null;
	public ?string $referenceColumn = null;
	/** @var list<string> Dates of the talks whose visiting speaker the participant hosts, soonest first. */
	public array $hostedTalkDates = array();
	/** @var array{participants:array<string,array<string,mixed>>,revisions:list<array<string,mixed>>,revisionAssignments:list<array<string,mixed>>,auditRows:list<array<string,mixed>>,migrationSetting:array<string,mixed>|null,participantDeviceRevocations:int,insertId:int}|null */
	private ?array $transactionSnapshot = null;
	/** @var array<string,array{participants:array<string,array<string,mixed>>,revisions:list<array<string,mixed>>,revisionAssignments:list<array<string,mixed>>,auditRows:list<array<string,mixed>>,migrationSetting:array<string,mixed>|null,participantDeviceRevocations:int,insertId:int}> */
	private array $savepoints = array();

	public function prepare(string $query, mixed ...$args): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function (array $match) use ($args, &$index): string {
				if ('%%' === $match[0]) {
					return '%';
				}
				$value = $args[$index++] ?? '';
				return match ($match[0]) {
					'%i' => '`' . str_replace('`', '``', (string) $value) . '`',
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => "'" . str_replace("'", "''", (string) $value) . "'",
				};
			},
			$query
		);
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		return $this->scopes;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, mixed $output = null): array {
		unset($output);
		$this->queries[] = $query;
		if (str_contains($query, '`wp_clm_groups`') && str_contains($query, 'primary_participant_id,assistant_participant_id')) {
			if ('groups' === $this->failReferenceTable) {
				$this->last_error = 'forced group leadership read failure';
				return array();
			}
			$rows = array();
			foreach (($this->references['groups'] ?? array()) as $participantId => $referenced) {
				if (! $referenced) {
					continue;
				}
				$rows[] = array(
					'id' => count($rows) + 1,
					'primary_participant_id' => 'assistant_participant_id' === $this->referenceColumn ? null : $participantId,
					'assistant_participant_id' => 'assistant_participant_id' === $this->referenceColumn ? $participantId : null,
				);
			}
			return $rows;
		}
		if (str_contains($query, 'FROM `wp_clm_assignments` a') && str_contains($query, '`wp_clm_meeting_parts`')) {
			if ('assignments' === $this->failReferenceTable) {
				$this->last_error = 'forced departure meeting-assignment read failure';
				return array();
			}
			return $this->departureMeetingRows;
		}
		if (str_contains($query, 'FROM `wp_clm_support_assignments` a') && str_contains($query, '`wp_clm_meeting_weeks`')) {
			if ('support_assignments' === $this->failReferenceTable) {
				$this->last_error = 'forced departure support-assignment read failure';
				return array();
			}
			return $this->departureSupportRows;
		}
		if (str_contains($query, 'FROM `wp_clm_service_schedule_assignments`')) {
			if ('service_schedule_assignments' === $this->failReferenceTable) {
				$this->last_error = 'forced service-schedule read failure';
				return array();
			}
			$id = $this->queryId($query);
			if (null !== $id && true === ($this->references['service_schedule_assignments'][$id] ?? false)) {
				return array(
					array(
						'id'              => 'service-1',
						'kind'            => 'weekday_group_lead',
						'slot_key'        => '2030-05-05',
						'assignment_date' => '2030-05-05',
					),
				);
			}
			return array();
		}
		if (str_contains($query, '`wp_clm_public_talk_hosts`')) {
			if ('public_talk_hosts' === $this->failReferenceTable) {
				$this->last_error = 'forced public-talk host read failure';
				return array();
			}
			preg_match("/talk\.date > '([^']+)'(?: AND talk\.date >= '([^']+)')?/", $query, $dates);
			$rows = array();
			foreach ($this->hostedTalkDates as $date) {
				if ($date > ($dates[1] ?? '') && $date >= ($dates[2] ?? '')) {
					$rows[] = array('date' => $date);
				}
			}
			return $rows;
		}
		if (str_contains($query, 'FROM `wp_clm_public_talks`')) {
			if ('public_talks' === $this->failReferenceTable) {
				$this->last_error = 'forced public-talk read failure';
				return array();
			}
			$id = $this->queryId($query);
			if (null !== $id && true === ($this->references['public_talks'][$id] ?? false)) {
				return array(
					array(
						'id'                               => 'talk-1',
						'date'                             => '2030-05-12',
						'speaker_participant_id'           => $id,
						'chairman_participant_id'          => null,
						'watchtower_reader_participant_id' => null,
					),
				);
			}
			return array();
		}
		if (str_contains($query, '`wp_clm_congregation_events`')) {
			return array();
		}
		if (str_contains($query, '`wp_clm_maintenance_')) {
			return array();
		}
		if (str_contains($query, '`wp_clm_support_revision_assignments`')) {
			return array();
		}
		if (str_contains($query, '`wp_clm_service_schedule_revision_assignments`')) {
			return array();
		}
		if (str_contains($query, '`wp_clm_schedule_revision_assignments`')) {
			$participantId = $this->queryValue($query, 'participant_id');
			$revisionId = $this->queryValue($query, 'revision_id');
			$rows = array_values(
				array_filter(
					$this->revisionAssignments,
					static fn (array $row): bool =>
						(null === $participantId || (string) ($row['participant_id'] ?? '') === $participantId)
						&& (null === $revisionId || (string) ($row['revision_id'] ?? '') === $revisionId)
				)
			);
			if (1 === preg_match('/LIMIT ([0-9]+)/', $query, $match)) {
				$rows = array_slice($rows, 0, (int) $match[1]);
			}
			return $rows;
		}
		return array_values($this->participants);
	}

	public function esc_like(string $value): string {
		return addcslashes($value, '_%\\');
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, mixed $output = null): ?array {
		unset($output);
		$this->queries[] = $query;
		if (str_contains($query, '`wp_clm_settings`') && str_contains($query, 'migration.participant_group_stage.v1')) {
			return $this->migrationSetting;
		}
		if (str_contains($query, '`wp_clm_schedule_revisions`')) {
			$id = $this->queryValue($query, 'id');
			foreach ($this->revisions as $revision) {
				if ((string) ($revision['id'] ?? '') === $id) {
					return $revision;
				}
			}
			return null;
		}
		$id = $this->queryId($query);
		return null === $id ? null : ($this->participants[$id] ?? null);
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ('SELECT DATABASE()' === $query) {
			return 'participants_bulk_test';
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			if ($this->revokeSessionOnNextAccessLock && str_contains($query, 'clm_access_')) {
				$this->revokeSessionOnNextAccessLock = false;
				$GLOBALS['clm_test_invalid_session_tokens'][] = (string) $GLOBALS['clm_test_session_token'];
			}
			return '1';
		}
		if (str_contains($query, '`wp_clm_groups`') && str_contains($query, 'active = 1')) {
			if (1 === preg_match('/WHERE id = ([0-9]+)/', $query, $match)) {
				$groupId = (int) $match[1];
				return in_array($groupId, $this->activeGroups, true) ? (string) $groupId : null;
			}
		}
		if (1 !== preg_match('/FROM `wp_clm_([a-z_]+)`/', $query, $tableMatch)) {
			return null;
		}
		// Hosting a visiting speaker is kept in its own table, joined to the talk.
		if (str_contains($query, '`wp_clm_public_talk_hosts`')) {
			$tableMatch[1] = 'public_talk_hosts';
		}
		if ($this->failReferenceTable === $tableMatch[1] && str_contains($query, 'FOR UPDATE')) {
			$this->last_error = 'forced participant reference read failure';
			return false;
		}
		if ('public_talk_hosts' === $tableMatch[1]) {
			// The query's own date conditions decide which hosted talk it finds.
			preg_match("/talk\.date > '([^']+)'(?: AND talk\.date >= '([^']+)')?/", $query, $dates);
			foreach ($this->hostedTalkDates as $date) {
				if ($date > $dates[1] && $date >= ($dates[2] ?? '')) {
					return $date;
				}
			}
			return null;
		}
		$id = $this->queryId($query);
		if (null === $id) {
			return null;
		}
		if (null !== $this->referenceColumn && ! str_contains($query, '`' . $this->referenceColumn . '`')) {
			return null;
		}
		return true === ($this->references[$tableMatch[1]][$id] ?? false) ? 'reference-1' : null;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if ( str_contains( $query, 'UPDATE `wp_clm_mobile_devices`' ) && str_contains( $query, 'participant_id =' ) ) {
			if ( $this->failParticipantDeviceRevocation ) {
				$this->last_error = 'forced participant device revocation failure';
				return false;
			}
			++$this->participantDeviceRevocations;
			return 1;
		}
		if ('START TRANSACTION' === $query) {
			$this->transactionSnapshot = $this->snapshot();
			return 1;
		}
		if ('COMMIT' === $query) {
			$this->transactionSnapshot = null;
			$this->savepoints = array();
			return 1;
		}
		if ('ROLLBACK' === $query) {
			if (null !== $this->transactionSnapshot) {
				$this->restore($this->transactionSnapshot);
			}
			$this->transactionSnapshot = null;
			$this->savepoints = array();
			return 1;
		}
		if (1 === preg_match('/^SAVEPOINT `?([A-Za-z0-9_]+)`?$/', $query, $match)) {
			$this->savepoints[$match[1]] = $this->snapshot();
			return 1;
		}
		if (1 === preg_match('/^ROLLBACK TO SAVEPOINT `?([A-Za-z0-9_]+)`?$/', $query, $match)) {
			if (isset($this->savepoints[$match[1]])) {
				$this->restore($this->savepoints[$match[1]]);
			}
			return 1;
		}
		if (1 === preg_match('/^RELEASE SAVEPOINT `?([A-Za-z0-9_]+)`?$/', $query, $match)) {
			unset($this->savepoints[$match[1]]);
			return 1;
		}
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int|false {
		unset($formats, $whereFormats);
		if (str_ends_with($table, 'clm_settings') && isset($where['setting_key']) && null !== $this->migrationSetting) {
			$this->migrationSetting = array_merge($this->migrationSetting, $data);
			return 1;
		}
		if (str_ends_with($table, 'clm_field_service_reports') && array_key_exists('submitted_by_participant_id', $where)) {
			$this->releasedReportSenders[] = $where['submitted_by_participant_id'];
			return 0;
		}
		if (str_ends_with($table, 'clm_meeting_attendance') || str_ends_with($table, 'clm_memorial_attendance')) {
			$this->attendanceUpdates[] = array($data, $where);
			return 0;
		}
		if (str_ends_with($table, 'clm_announcements')) {
			$this->boardUpdates[] = array($data, $where);
			return 0;
		}
		if (str_ends_with($table, 'clm_watchtower_conductors')) {
			$this->conductorUpdates[] = array($data, $where);
			return 0;
		}
		if (str_ends_with($table, 'clm_schedule_revisions')) {
			$updated = 0;
			foreach ($this->revisions as &$revision) {
				$matches = true;
				foreach ($where as $key => $value) {
					if ((string) ($revision[$key] ?? '') !== (string) $value) {
						$matches = false;
						break;
					}
				}
				if ($matches) {
					$revision = array_merge($revision, $data);
					++$updated;
				}
			}
			unset($revision);
			return $updated;
		}
		$id = (string) ($where['id'] ?? '');
		if (! isset($this->participants[$id])) {
			$this->last_error = 'missing participant';
			return false;
		}
		++$this->updateCalls;
		$this->participants[$id] = array_merge($this->participants[$id], $data);
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete(string $table, array $where, array $whereFormats = array()): int|false {
		unset($whereFormats);
		if (str_ends_with($table, 'clm_mobile_pairing_grants') || str_ends_with($table, 'clm_mobile_devices')) {
			return 0;
		}
		if (str_ends_with($table, 'clm_territory_requests')) {
			$this->territoryRequestDeletes[] = $where;
			return 0;
		}
		if (str_ends_with($table, 'clm_report_delegates')) {
			$this->reportDelegateDeletes[] = $where;
			return 0;
		}
		if (str_ends_with($table, 'clm_public_talk_hosts')) {
			$this->hospitalityDeletes[] = $where;
			return 0;
		}
		if (str_ends_with($table, 'clm_watchtower_conductors')) {
			$this->conductorDeletes[] = $where;
			return 0;
		}
		if (str_ends_with($table, 'clm_assignment_notices')) {
			$this->noticeDeletes[] = $where;
			return 0;
		}
		if (str_ends_with($table, 'clm_announcement_proposals') || str_ends_with($table, 'clm_announcements')) {
			$this->boardDeletes[] = array($table, $where);
			return 0;
		}
		if (str_ends_with($table, 'clm_pioneer_hours') || str_ends_with($table, 'clm_pioneer_hours_goals') || str_ends_with($table, 'clm_auxiliary_pioneer_applications') || str_ends_with($table, 'clm_public_witnessing_reservations') || str_ends_with($table, 'clm_branch_report_entries')) {
			$this->pioneerDeletes[] = array($table, $where);
			return 0;
		}
		if (str_ends_with($table, 'clm_public_talk_speaker_outlines') || str_ends_with($table, 'clm_public_talk_outline_suggestions')) {
			$this->outlineDeletes[] = array($table, $where);
			return 0;
		}
		if (str_ends_with($table, 'clm_schedule_revision_assignments')) {
			$before = count($this->revisionAssignments);
			$this->revisionAssignments = array_values(
				array_filter(
					$this->revisionAssignments,
					static function (array $row) use ($where): bool {
						foreach ($where as $key => $value) {
							if ((string) ($row[$key] ?? '') !== (string) $value) {
								return true;
							}
						}
						return false;
					}
				)
			);
			return $before - count($this->revisionAssignments);
		}
		$id = (string) ($where['id'] ?? '');
		if (! isset($this->participants[$id])) {
			$this->last_error = 'missing participant';
			return false;
		}
		unset($this->participants[$id]);
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		if (str_ends_with($table, 'clm_settings')) {
			if (null !== $this->migrationSetting) {
				$this->last_error = 'duplicate setting';
				return false;
			}
			$this->migrationSetting = $data;
			return 1;
		}
		if (! str_ends_with($table, 'clm_audit_log')) {
			return 1;
		}
		if ($this->failAudit) {
			$this->last_error = 'forced audit failure';
			return false;
		}
		$this->auditRows[] = $data;
		$this->insert_id = count($this->auditRows);
		return 1;
	}

	/** @return array{participants:array<string,array<string,mixed>>,revisions:list<array<string,mixed>>,revisionAssignments:list<array<string,mixed>>,auditRows:list<array<string,mixed>>,migrationSetting:array<string,mixed>|null,participantDeviceRevocations:int,insertId:int} */
	private function snapshot(): array {
		return array(
			'participants'                 => $this->participants,
			'revisions'                    => $this->revisions,
			'revisionAssignments'          => $this->revisionAssignments,
			'auditRows'                    => $this->auditRows,
			'migrationSetting'             => $this->migrationSetting,
			'participantDeviceRevocations' => $this->participantDeviceRevocations,
			'insertId'                     => $this->insert_id,
		);
	}

	/** @param array{participants:array<string,array<string,mixed>>,revisions:list<array<string,mixed>>,revisionAssignments:list<array<string,mixed>>,auditRows:list<array<string,mixed>>,migrationSetting:array<string,mixed>|null,participantDeviceRevocations:int,insertId:int} $snapshot */
	private function restore(array $snapshot): void {
		$this->participants                 = $snapshot['participants'];
		$this->revisions                    = $snapshot['revisions'];
		$this->revisionAssignments          = $snapshot['revisionAssignments'];
		$this->auditRows                    = $snapshot['auditRows'];
		$this->migrationSetting             = $snapshot['migrationSetting'];
		$this->participantDeviceRevocations = $snapshot['participantDeviceRevocations'];
		$this->insert_id                    = $snapshot['insertId'];
	}

	private function queryId(string $query): ?string {
		if (1 !== preg_match("/`?[a-z_]+`? = '([^']+)'/", $query, $match)) {
			return null;
		}
		return str_replace("''", "'", $match[1]);
	}

	private function queryValue(string $query, string $column): ?string {
		if (1 !== preg_match("/`?" . preg_quote($column, '/') . "`? = '([^']+)'/", $query, $match)) {
			return null;
		}
		return str_replace("''", "'", $match[1]);
	}
}

final class ParticipantsBulkTest extends TestCase {
	private mixed $originalWpdb;
	private ParticipantsBulkWpdb $db;
	private static int $nextUserId = 5000;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->db = new ParticipantsBulkWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_filters'] = array();
		$GLOBALS['clm_test_user_meta'] = array();
		$GLOBALS['clm_test_user_meta_updates'] = array();
		$GLOBALS['clm_test_current_user_id'] = ++self::$nextUserId;
		$GLOBALS['clm_test_session_token'] = 'participant-bulk-session';
		$GLOBALS['clm_test_auth_cookie_user_id'] = null;
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_ssl'] = true;
		$userId = (int) $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['clm_test_users'][$userId] = new WP_User(
			$userId,
			array(Capabilities::ROLE_OVERSEER),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
				Capabilities::MANAGE_GROUP_MEMBERS => true,
			)
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_session_token'] = '';
		$GLOBALS['clm_test_auth_cookie_user_id'] = null;
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_filters'] = array();
	}

	public function test_bulk_update_deduplicates_ids_and_returns_only_an_audited_count(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);

		$result = Participants::bulk(
			array(
				'ids' => array('person-1', 'person-1'),
				'operation' => 'update',
				'patch' => array('active' => false),
			)
		);

		self::assertSame(array('updated' => 1), $result);
		self::assertSame(0, $this->db->participants['person-1']['active']);
		self::assertSame(1, $this->db->updateCalls);
		self::assertCount(1, $this->db->auditRows);
		$audit = $this->db->auditRows[0];
		self::assertSame('participant.bulk_update', $audit['action_name']);
		self::assertSame('participant_collection', $audit['object_type']);
		self::assertNotSame('person-1', $audit['object_id']);
		self::assertSame(array('count' => 1, 'groups' => array(1)), json_decode((string) $audit['metadata'], true));
		self::assertNotContains('participant.reveal', array_column($this->db->auditRows, 'action_name'));
	}

	public function test_bulk_update_supports_frequency_and_meeting_part_eligibility_controls(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-2'] = self::participant('person-2', 1);

		$result = Participants::bulk(
			array(
				'ids' => array('person-1', 'person-2'),
				'operation' => 'update',
				'patch' => array(
					'isExcludedFromMeetingParts' => true,
					'recommendationPercentage' => 25,
				),
			)
		);

		self::assertSame(array('updated' => 2), $result);
		self::assertSame(array(1), array_values(array_unique(array_column($this->db->participants, 'is_excluded_from_meeting_parts'))));
		self::assertSame(array(0), array_values(array_unique(array_column($this->db->participants, 'recommendation_percentage'))), '“Do not use” wins over a frequency sent with it.');
		self::assertCount(1, $this->db->auditRows);
		self::assertSame('participant.bulk_update', $this->db->auditRows[0]['action_name']);
	}

	/** “Do not use for meeting parts” keeps auto-fill at 0%; clearing it brings back the normal 100%. */
	public function test_bulk_do_not_use_and_frequency_stay_together(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = array('recommendation_percentage' => 50) + self::participant('person-1', 1);
		$this->db->participants['person-2'] = array('is_excluded_from_meeting_parts' => 1, 'recommendation_percentage' => 0) + self::participant('person-2', 1);
		$frequencies = function (array $patch): array {
			Participants::bulk(array('ids' => array('person-1', 'person-2'), 'operation' => 'update', 'patch' => $patch));
			return array_map('intval', array_column($this->db->participants, 'recommendation_percentage', 'id'));
		};

		self::assertSame(array('person-1' => 75, 'person-2' => 0), $frequencies(array('recommendationPercentage' => 75)), 'A frequency changes only who may be used.');
		self::assertSame(array('person-1' => 75, 'person-2' => 100), $frequencies(array('isExcludedFromMeetingParts' => false)), 'Who was never excluded keeps the frequency they have.');
		self::assertSame(array('person-1' => 0, 'person-2' => 0), $frequencies(array('isExcludedFromMeetingParts' => true)));
	}

	public function test_baptism_status_defaults_true_round_trips_and_supports_bulk_updates(): void {
		$validated = new ReflectionMethod(Participants::class, 'validated');
		$created = $validated->invoke(
			null,
			array(
				'firstName' => 'Test',
				'lastName' => 'Participant',
				'gender' => 'M',
			),
			true
		);
		self::assertSame(1, $created['is_baptized']);
		self::assertSame(
			array('is_baptized' => 0),
			$validated->invoke(null, array('isBaptized' => false), false)
		);

		$shape = new ReflectionMethod(Participants::class, 'shape_summary');
		$legacyRow = array(
			'id' => 'legacy-person',
			'group_id' => 1,
			'first_name' => 'Legacy',
			'last_name' => 'Publisher',
			'gender' => 'F',
			'rating' => 1,
		);
		$legacy = $shape->invoke(null, $legacyRow);
		self::assertTrue($legacy['isBaptized']);
		self::assertFalse($shape->invoke(null, array_merge($legacyRow, array('is_baptized' => 0)))['isBaptized']);

		$fields = new ReflectionMethod(Routes::class, 'participant_fields');
		self::assertContains('isBaptized', $fields->invoke(null));
		self::assertContains('isBaptized', $fields->invoke(null, true));
		self::assertContains('isApprovedWhatWouldYouSay', $fields->invoke(null));
		self::assertContains('isApprovedWhatWouldYouSay', $fields->invoke(null, true));

		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$result = Participants::bulk(
			array(
				'ids' => array('person-1'),
				'operation' => 'update',
				'patch' => array('isBaptized' => false),
			)
		);
		self::assertSame(array('updated' => 1), $result);
		self::assertSame(0, $this->db->participants['person-1']['is_baptized']);
	}

	public function test_bulk_unbaptized_update_rejects_appointed_participants_atomically(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-2'] = self::participant('person-2', 1);
		$this->db->participants['person-2']['is_elder'] = 1;

		try {
			Participants::bulk(
				array(
					'ids' => array('person-1', 'person-2'),
					'operation' => 'update',
					'patch' => array('isBaptized' => false),
				)
			);
			self::fail('Expected an appointed participant to remain baptized.');
		} catch (Domain_Error $error) {
			self::assertSame('appointed_participant_must_be_baptized', $error->error_code());
			self::assertSame(400, $error->status());
		}

		self::assertSame(1, $this->db->participants['person-1']['is_baptized']);
		self::assertSame(1, $this->db->participants['person-2']['is_baptized']);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_bulk_update_handles_all_fifty_five_legacy_participants_in_one_atomic_request(): void {
		$this->db->scopes = array(1);
		$ids = array();
		for ($index = 1; $index <= 55; ++$index) {
			$id = 'legacy-person-' . $index;
			$ids[] = $id;
			$this->db->participants[$id] = self::participant($id, 1);
		}

		$result = Participants::bulk(
			array(
				'ids' => $ids,
				'operation' => 'update',
				'patch' => array('active' => false),
			)
		);

		self::assertSame(array('updated' => 55), $result);
		self::assertSame(55, $this->db->updateCalls);
		self::assertSame(array(0), array_values(array_unique(array_column($this->db->participants, 'active'))));
		self::assertCount(1, $this->db->auditRows);
		self::assertSame(55, json_decode((string) $this->db->auditRows[0]['metadata'], true)['count']);
		self::assertSame(
			array(),
			array_values(array_filter($this->db->queries, static fn (string $query): bool => str_starts_with($query, 'SAVEPOINT ') || str_starts_with($query, 'RELEASE SAVEPOINT ')))
		);
	}

	public function test_cross_group_move_writes_a_mandatory_summary_for_each_group(): void {
		$this->db->participants['person-1'] = self::participant('person-1', 1, 'private note');

		$result = Participants::bulk(
			array(
				'ids' => array('person-1'),
				'operation' => 'update',
				'patch' => array('groupId' => 2),
			)
		);

		self::assertSame(array('updated' => 1), $result);
		self::assertCount(2, $this->db->auditRows);
		self::assertSame(array(1, 2), array_column($this->db->auditRows, 'actor_group_id'));
		self::assertSame(array('participant.bulk_update'), array_values(array_unique(array_column($this->db->auditRows, 'action_name'))));
		self::assertSame($this->db->auditRows[0]['object_id'], $this->db->auditRows[1]['object_id']);
		foreach ($this->db->auditRows as $audit) {
			self::assertSame(array('count' => 1, 'groups' => array(1, 2)), json_decode((string) $audit['metadata'], true));
		}
	}

	public function test_status_only_bulk_update_does_not_decrypt_or_confirm_an_encrypted_participant(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['private_payload_encrypted'] = 'not-a-valid-encrypted-envelope';
		$this->stageParticipantReview(array('person-1'), array(1), 1);

		$result = Participants::bulk(
			array(
				'ids' => array('person-1'),
				'operation' => 'update',
				'patch' => array('active' => false),
			)
		);

		self::assertSame(array('updated' => 1), $result);
		self::assertSame(0, $this->db->participants['person-1']['active']);
		self::assertSame('not-a-valid-encrypted-envelope', $this->db->participants['person-1']['private_payload_encrypted']);
		self::assertSame(array('person-1' => true), Migration_State::pending_for_ids(array('person-1')));
	}

	public function test_availability_repair_intent_is_allowlisted_only_for_participant_updates(): void {
		$fields = new ReflectionMethod(Routes::class, 'participant_fields');
		$routes = (string) file_get_contents(__DIR__ . '/../includes/Rest/Routes.php');
		$repairBody = wp_json_encode(array('repairAvailability' => true), JSON_THROW_ON_ERROR);
		$createRequest = new WP_REST_Request('POST', '/clm/v1/participants');
		$createRequest->set_header('content-type', 'application/json');
		$createRequest->set_body($repairBody);
		$updateRequest = new WP_REST_Request('PATCH', '/clm/v1/participants/person-1');
		$updateRequest->set_header('content-type', 'application/json');
		$updateRequest->set_body($repairBody);

		self::assertNotContains('repairAvailability', $fields->invoke(null));
		self::assertNotContains('resetUnreadablePrivatePayload', $fields->invoke(null));
		self::assertContains('repairAvailability', $fields->invoke(null, true));
		self::assertContains('resetUnreadablePrivatePayload', $fields->invoke(null, true));
		try {
			Controller::body($createRequest, $fields->invoke(null), 32768);
			self::fail('Expected create input to reject update-only availability repair intent.');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('Unknown field: repairAvailability', $error->getMessage());
		}
		self::assertSame(array('repairAvailability' => true), Controller::body($updateRequest, $fields->invoke(null, true), 32768));
		self::assertStringContainsString('Participants::create( Controller::body( $r, self::participant_fields(), 32768 ) )', $routes);
		self::assertStringContainsString("Participants::update( (string) \$r['id'], Controller::body( \$r, self::participant_fields( true ), 32768 ) )", $routes);
	}

	public function test_group_confirmation_locks_sorted_participants_and_audits_each_current_group(): void {
		$this->db->participants['person-2'] = self::participant('person-2', 2);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->stageParticipantReview(array('person-1', 'person-2'), array(1, 2), 1);
		$this->db->queries = array();

		$result = Participants::bulk(
			array(
				'ids' => array('person-2', 'person-1'),
				'operation' => 'confirm_group',
			)
		);

		self::assertSame(array('confirmed' => 2), $result);
		self::assertSame(array(), Migration_State::pending_for_ids(array('person-1', 'person-2')));
		self::assertCount(2, $this->db->auditRows);
		self::assertSame(array(1, 2), array_column($this->db->auditRows, 'actor_group_id'));
		self::assertSame(array('participant.bulk_confirm_group'), array_values(array_unique(array_column($this->db->auditRows, 'action_name'))));

		$participantLocks = array_values(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, '`wp_clm_participants`') && str_contains($query, 'FOR UPDATE')
		));
		self::assertCount(2, $participantLocks);
		self::assertStringContainsString("'person-1'", $participantLocks[0]);
		self::assertStringContainsString("'person-2'", $participantLocks[1]);
	}

	public function test_group_confirmation_accepts_the_current_wordpress_browser_session(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->stageParticipantReview(array('person-1'), array(1), 1);
		$this->db->queries = array();

		$result = Participants::bulk(array('ids' => array('person-1'), 'operation' => 'confirm_group'));

		self::assertSame(array('confirmed' => 1), $result);
		self::assertNotEmpty($this->db->queries);
		self::assertSame(array('participant.bulk_confirm_group'), array_column($this->db->auditRows, 'action_name'));
	}

	public function test_group_confirmation_rejects_an_invalid_cookie_before_database_work(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->stageParticipantReview(array('person-1'), array(1), 1);
		$this->db->queries = array();
		$this->db->auditRows = array();
		$GLOBALS['clm_test_auth_cookie_user_id'] = 0;

		try {
			Participants::bulk(array('ids' => array('person-1'), 'operation' => 'confirm_group'));
			self::fail('Expected an invalid WordPress cookie to be rejected.');
		} catch (Sensitive_Domain_Error $error) {
			self::assertSame(403, $error->wp_error()->get_error_data()['status']);
			self::assertSame('clm_cookie_session_required', $error->wp_error()->get_error_code());
		}

		self::assertSame(array(), $this->db->queries);
		self::assertSame(array(), $this->db->auditRows);
	}

	public function test_group_confirmation_rejects_a_participant_outside_the_active_source_scope(): void {
		$this->db->scopes = array(1);
		$this->db->participants['outside'] = self::participant('outside', 2);

		try {
			Participants::bulk(array('ids' => array('outside'), 'operation' => 'confirm_group'));
			self::fail('Expected source group scope to be enforced during confirmation.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
		}

		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_recording_a_departure_revokes_mobile_devices_without_requiring_deactivation(): void {
		$this->db->scopes = array( 1 );
		$this->db->participants['person-1']               = self::participant( 'person-1', 1 );
		$this->db->participants['person-1']['leave_date'] = null;

		$result = Participants::update( 'person-1', array( 'leaveDate' => '2030-05-01' ) );

		self::assertSame( '2030-05-01', $result['leaveDate'] );
		self::assertSame( 1, $this->db->participants['person-1']['active'] );
		self::assertSame( 0, $this->db->participantDeviceRevocations, 'A future departure date stays connected through its grace period.' );

		Participants::update( 'person-1', array( 'leaveDate' => '2030-06-01' ) );
		self::assertSame( 0, $this->db->participantDeviceRevocations, 'Editing a future departure date must not revoke.' );

		Participants::update( 'person-1', array( 'leaveDate' => current_datetime()->format( 'Y-m-d' ) ) );
		self::assertSame( 0, $this->db->participantDeviceRevocations, 'The inclusive last day stays connected.' );

		Participants::update( 'person-1', array( 'leaveDate' => current_datetime()->modify( '-1 day' )->format( 'Y-m-d' ) ) );
		self::assertSame( 1, $this->db->participantDeviceRevocations, 'A past departure date revokes immediately.' );
	}

	public function test_departure_revocation_uses_the_congregation_local_date(): void {
		$previous_timezone = $GLOBALS['clm_test_timezone'];
		$previous_now      = $GLOBALS['clm_test_now'];
		try {
			// 01:00 on 2 May in Johannesburg is still 1 May in UTC.
			$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
			$GLOBALS['clm_test_now']      = '2030-05-02 01:00:00';
			$this->db->scopes = array( 1 );
			$this->db->participants['person-1']               = self::participant( 'person-1', 1 );
			$this->db->participants['person-1']['leave_date'] = null;

			Participants::update( 'person-1', array( 'leaveDate' => '2030-05-02' ) );
			self::assertSame( 0, $this->db->participantDeviceRevocations, 'The local last day stays connected.' );

			Participants::update( 'person-1', array( 'leaveDate' => '2030-05-01' ) );
			self::assertSame( 1, $this->db->participantDeviceRevocations, 'A departure that ended yesterday locally revokes even while UTC is still on that day.' );
		} finally {
			$GLOBALS['clm_test_timezone'] = $previous_timezone;
			$GLOBALS['clm_test_now']      = $previous_now;
		}
	}

	public function test_publisher_record_details_are_encrypted_and_returned_to_roster_managers(): void {
		$this->db->scopes = array( 1 );
		$this->db->activeGroups = array( 1 );
		$this->db->participants['person-1'] = self::participant( 'person-1', 1 );

		$result = Participants::update(
			'person-1',
			array(
				'dateOfBirth'   => '1990-04-12',
				'baptismDate'   => '2005-07-02',
				'hope'          => 'other_sheep',
				'isDeaf'        => true,
				'pioneerStatus' => 'regular',
			)
		);

		self::assertTrue( $result['publisherRecordVisible'] );
		self::assertSame( '1990-04-12', $result['dateOfBirth'] );
		self::assertSame( '2005-07-02', $result['baptismDate'] );
		self::assertSame( 'other_sheep', $result['hope'] );
		self::assertTrue( $result['isDeaf'] );
		self::assertFalse( $result['isBlind'] );
		self::assertSame( 'regular', $result['pioneerStatus'] );
		self::assertFalse( $result['isContinuousAuxiliary'] );
		self::assertSame( 'regular', $this->db->participants['person-1']['pioneer_status'] );
		$stored = Security::decrypt_json( (string) $this->db->participants['person-1']['private_payload_encrypted'], 'participant.private', 'person-1', 1 );
		self::assertSame( '1990-04-12', $stored['dateOfBirth'] );
		self::assertSame( 'other_sheep', $stored['hope'] );
		self::assertTrue( $stored['isDeaf'] );
		self::assertArrayNotHasKey( 'date_of_birth', $this->db->participants['person-1'], 'Birth dates are never stored in plain columns.' );

		$fields = new ReflectionMethod( Routes::class, 'participant_fields' );
		foreach ( array( 'pioneerStatus', 'isContinuousAuxiliary', 'dateOfBirth', 'baptismDate', 'hope', 'isDeaf', 'isBlind', 'isIncarcerated' ) as $key ) {
			self::assertContains( $key, $fields->invoke( null ) );
			self::assertContains( $key, $fields->invoke( null, true ) );
		}
	}

	public function test_publisher_record_details_are_hidden_from_roster_viewers(): void {
		$this->db->scopes = array( 1 );
		$this->db->activeGroups = array( 1 );
		$this->db->participants['person-1'] = self::participant( 'person-1', 1 );
		$this->db->participants['person-1']['private_payload_encrypted'] = Security::encrypt_json(
			array(
				'notes'       => '',
				'awayPeriods' => array(),
				'dateOfBirth' => '1990-04-12',
				'isBlind'     => true,
			),
			'participant.private',
			'person-1',
			1
		);
		$userId = (int) $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User(
			$userId,
			array( Capabilities::ROLE_OVERSEER ),
			array(
				Capabilities::ACCESS_CONSOLE      => true,
				Capabilities::VIEW_GROUP_MEMBERS  => true,
			)
		);

		$result = Participants::get( 'person-1' );

		self::assertFalse( $result['publisherRecordVisible'] );
		self::assertNull( $result['dateOfBirth'] );
		self::assertNull( $result['isBlind'] );
	}

	public function test_publisher_record_rules_reject_inconsistent_details(): void {
		$this->db->scopes = array( 1 );
		$this->db->activeGroups = array( 1 );
		$cases = array(
			'future birth date'        => array( array( 'dateOfBirth' => '2999-01-01' ), 'publisher_record_future_date', 1 ),
			'future baptism date'      => array( array( 'baptismDate' => '2999-01-01' ), 'publisher_record_future_date', 1 ),
			'baptism before birth'     => array( array( 'dateOfBirth' => '2000-01-01', 'baptismDate' => '1999-12-31' ), 'publisher_record_baptism_before_birth', 1 ),
			'unknown hope'             => array( array( 'hope' => 'heavenly' ), null, 1 ),
			'unknown pioneer status'   => array( array( 'pioneerStatus' => 'auxiliary' ), null, 1 ),
			'baptism date unbaptized'  => array( array( 'baptismDate' => '2005-07-02' ), 'baptism_date_requires_baptized', 0 ),
			'pioneer unbaptized'       => array( array( 'pioneerStatus' => 'regular' ), 'pioneer_must_be_baptized', 0 ),
			'continuous aux unbaptized' => array( array( 'isContinuousAuxiliary' => true ), 'pioneer_must_be_baptized', 0 ),
			'pioneer and continuous'   => array( array( 'pioneerStatus' => 'special', 'isContinuousAuxiliary' => true ), 'pioneer_status_conflict', 1 ),
		);
		foreach ( $cases as $label => [ $input, $code, $baptized ] ) {
			$this->db->participants['person-1'] = self::participant( 'person-1', 1 );
			$this->db->participants['person-1']['is_baptized'] = $baptized;
			try {
				Participants::update( 'person-1', $input );
				self::fail( "Accepted {$label}." );
			} catch ( Domain_Error $error ) {
				if ( null !== $code ) {
					self::assertSame( $code, $error->error_code(), $label );
				}
			}
		}
	}

	public function test_unmarking_baptism_requires_clearing_a_recorded_baptism_date(): void {
		$this->db->scopes = array( 1 );
		$this->db->activeGroups = array( 1 );
		$this->db->participants['person-1'] = self::participant( 'person-1', 1 );
		$this->db->participants['person-1']['private_payload_encrypted'] = Security::encrypt_json(
			array(
				'notes'       => '',
				'awayPeriods' => array(),
				'baptismDate' => '2005-07-02',
			),
			'participant.private',
			'person-1',
			1
		);

		try {
			Participants::update( 'person-1', array( 'isBaptized' => false ) );
			self::fail( 'A baptism date was left on an unbaptized publisher.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'baptism_date_requires_baptized', $error->error_code() );
		}
		self::assertSame( 1, $this->db->participants['person-1']['is_baptized'] );

		$result = Participants::update( 'person-1', array( 'isBaptized' => false, 'baptismDate' => null ) );
		self::assertFalse( $result['isBaptized'] );
		self::assertNull( $result['baptismDate'] );
	}

	public function test_departure_update_rolls_back_when_mobile_device_revocation_fails(): void {
		$this->db->scopes = array( 1 );
		$this->db->participants['person-1']               = self::participant( 'person-1', 1 );
		$this->db->participants['person-1']['leave_date'] = null;
		$this->db->failParticipantDeviceRevocation        = true;

		try {
			Participants::update( 'person-1', array( 'leaveDate' => current_datetime()->modify( '-1 day' )->format( 'Y-m-d' ) ) );
			self::fail( 'A departure was committed without revoking the participant mobile devices.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Participant mobile devices could not be revoked.', $error->getMessage() );
		}

		self::assertNull( $this->db->participants['person-1']['leave_date'] );
		self::assertSame( 1, $this->db->participants['person-1']['active'] );
		self::assertSame( 0, $this->db->participantDeviceRevocations );
		self::assertContains( 'ROLLBACK', $this->db->queries );
	}

	public function test_departure_requires_future_midweek_and_support_duties_to_be_reassigned(): void {
		$this->db->scopes = array( 1 );
		$this->db->participants['person-1']               = self::participant( 'person-1', 1 );
		$this->db->participants['person-1']['leave_date'] = null;
		$future_week = array(
			'week_id'   => 'future-week',
			'week_date' => 'May 6-12',
			'month'     => 5,
			'year'      => 2030,
		);

		foreach ( array( 'midweek', 'support' ) as $kind ) {
			$this->db->departureMeetingRows = 'midweek' === $kind
				? array( array_merge( $future_week, array( 'id' => 'assignment-1' ) ) )
				: array();
			$this->db->departureSupportRows = 'support' === $kind
				? array( array_merge( $future_week, array( 'id' => 'support-1', 'role' => 'legacyRole' ) ) )
				: array();

			try {
				Participants::update( 'person-1', array( 'leaveDate' => '2030-05-01' ) );
				self::fail( 'Expected a future ' . $kind . ' duty to block departure.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'participant_has_future_assignments', $error->error_code() );
				self::assertSame( 409, $error->status() );
			}

			self::assertNull( $this->db->participants['person-1']['leave_date'] );
			self::assertSame( 0, $this->db->participantDeviceRevocations );
			self::assertContains( 'ROLLBACK', $this->db->queries );
			$this->db->queries = array();
		}
	}

	public function test_departure_checks_a_cross_month_weekend_duty_stored_in_the_previous_month(): void {
		$this->db->scopes = array( 1 );
		$this->db->participants['person-1']               = self::participant( 'person-1', 1 );
		$this->db->participants['person-1']['leave_date'] = null;
		$this->db->departureSupportRows                   = array(
			array(
				'id'        => 'support-cross-month',
				'role'      => 'legacyRole',
				'week_id'   => 'january-week',
				'week_date' => 'JANUARY 28-FEBRUARY 3',
				'month'     => 1,
				'year'      => 2030,
			),
		);

		try {
			Participants::update( 'person-1', array( 'leaveDate' => '2030-02-01' ) );
			self::fail( 'Expected the February weekend duty stored under January to block departure.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'participant_has_future_assignments', $error->error_code() );
			self::assertSame( 409, $error->status() );
		}

		$support_query = current(
			array_filter(
				$this->db->queries,
				static fn ( string $query ): bool => str_contains( $query, 'FROM `wp_clm_support_assignments` a' )
			)
		);
		self::assertIsString( $support_query );
		self::assertStringContainsString(
			'(w.year > 2030 OR (w.year = 2030 AND w.month >= 1))',
			$support_query
		);
		self::assertNull( $this->db->participants['person-1']['leave_date'] );
		self::assertSame( 0, $this->db->participantDeviceRevocations );
		self::assertContains( 'ROLLBACK', $this->db->queries );
	}

	public function test_departure_requires_future_service_and_public_talk_duties_to_be_reassigned(): void {
		$this->db->scopes = array( 1 );
		$this->db->participants['person-1']               = self::participant( 'person-1', 1 );
		$this->db->participants['person-1']['leave_date'] = null;

		foreach ( array( 'service_schedule_assignments', 'public_talks' ) as $table ) {
			$this->db->references = array( $table => array( 'person-1' => true ) );

			try {
				Participants::update( 'person-1', array( 'leaveDate' => '2030-05-01' ) );
				self::fail( 'Expected a future ' . $table . ' duty to block departure.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'participant_has_future_assignments', $error->error_code() );
				self::assertSame( 409, $error->status() );
			}

			self::assertNull( $this->db->participants['person-1']['leave_date'] );
			self::assertSame( 0, $this->db->participantDeviceRevocations );
			self::assertContains( 'ROLLBACK', $this->db->queries );
			$this->db->queries = array();
		}
	}

	public function test_departure_before_a_talk_to_come_whose_speaker_they_host_names_its_date(): void {
		$now     = $GLOBALS['clm_test_now'];
		$options = $GLOBALS['clm_test_options'];
		// The secretary records it days later, as the dialog takes today or an earlier last day.
		$GLOBALS['clm_test_now'] = '2030-05-12 09:00:00';
		$this->db->scopes        = array( 1 );
		$depart                  = function ( string $last_day ): ?Domain_Error {
			$this->db->participants['person-1']               = self::participant( 'person-1', 1 );
			$this->db->participants['person-1']['leave_date'] = null;
			$this->db->queries                                = array();
			try {
				Participants::update( 'person-1', array( 'leaveDate' => $last_day ) );
			} catch ( Domain_Error $error ) {
				self::assertNull( $this->db->participants['person-1']['leave_date'] );
				self::assertContains( 'ROLLBACK', $this->db->queries );
				return $error;
			}
			self::assertSame( $last_day, $this->db->participants['person-1']['leave_date'] );
			return null;
		};
		try {
			$this->db->hostedTalkDates = array( '2030-05-05', '2030-05-19', '2030-05-26' );
			$message                   = 'This participant is hosting the visiting speaker on %s. Choose another hospitality host for that public talk, or Unassigned, before recording departure.';
			$refusal                   = $depart( '2030-05-01' );
			self::assertNotNull( $refusal );
			self::assertSame( array( 409, 'participant_has_future_assignments' ), array( $refusal->status(), $refusal->error_code() ) );
			self::assertSame( sprintf( $message, 'May 19, 2030' ), $refusal->getMessage() );
			$GLOBALS['clm_test_options']['date_format'] = 'j F Y';
			self::assertSame( sprintf( $message, '19 May 2030' ), $depart( '2030-05-01' )?->getMessage() );

			// Today's talk still needs a host, but one that is over can't get another.
			$this->db->hostedTalkDates = array( '2030-05-05', '2030-05-12' );
			self::assertSame( sprintf( $message, '12 May 2030' ), $depart( '2030-05-11' )?->getMessage() );
			self::assertNull( $depart( '2030-05-12' ) );
			$this->db->hostedTalkDates = array( '2030-05-05' );
			self::assertNull( $depart( '2030-05-01' ) );
		} finally {
			$GLOBALS['clm_test_now']     = $now;
			$GLOBALS['clm_test_options'] = $options;
		}
	}

	public function test_departure_counts_only_a_visiting_talk_still_on_after_the_last_day_and_locks_it_before_its_host(): void {
		$this->db->scopes = array( 1 );
		$this->db->participants['person-1']               = self::participant( 'person-1', 1 );
		$this->db->participants['person-1']['leave_date'] = null;

		Participants::update( 'person-1', array( 'leaveDate' => '2030-05-01' ) );

		self::assertSame( '2030-05-01', $this->db->participants['person-1']['leave_date'] );
		$host_queries = array_values( array_filter( $this->db->queries, static fn ( string $query ): bool => str_contains( $query, '`wp_clm_public_talk_hosts`' ) ) );
		self::assertCount( 1, $host_queries );
		foreach ( array( "host.participant_id = 'person-1'", "talk.date > '2030-05-01'", "talk.status <> 'cancelled'", 'talk.is_local = 0', 'FOR UPDATE' ) as $condition ) {
			self::assertStringContainsString( $condition, $host_queries[0] );
		}
		// An offer, a withdrawal and a coordinator's save lock the talk first, so the database must keep this order.
		self::assertStringContainsString( 'FROM `wp_clm_public_talks` talk STRAIGHT_JOIN `wp_clm_public_talk_hosts` host', (string) preg_replace( '/\s+/', ' ', $host_queries[0] ) );
	}

	public function test_departure_fails_closed_when_future_duties_cannot_be_read(): void {
		$this->db->scopes = array( 1 );
		foreach ( array(
			'assignments'       => 'Meeting assignments could not be checked before recording departure.',
			'public_talk_hosts' => 'Hospitality for visiting speakers could not be checked before recording departure.',
		) as $table => $message ) {
			$this->db->participants['person-1']               = self::participant( 'person-1', 1 );
			$this->db->participants['person-1']['leave_date'] = null;
			$this->db->failReferenceTable                     = $table;

			try {
				Participants::update( 'person-1', array( 'leaveDate' => '2030-05-01' ) );
				self::fail( 'Expected an unreadable future-duty check to reject departure.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( $message, $error->getMessage() );
			}

			self::assertNull( $this->db->participants['person-1']['leave_date'] );
			self::assertSame( 0, $this->db->participantDeviceRevocations );
			self::assertContains( 'ROLLBACK', $this->db->queries );
			$this->db->queries = array();
		}
	}

	public function test_single_group_update_confirms_the_staged_assignment_atomically(): void {
		$this->db->participants['person-1'] = self::participant('person-1', 1, 'private note');
		$this->stageParticipantReview(array('person-1'), array(1, 2), 1);

		$result = Participants::update('person-1', array('groupId' => 2));

		self::assertSame(2, $result['groupId']);
		self::assertSame(array(), Migration_State::pending_for_ids(array('person-1')));
		self::assertSame(
			array('participant.group_confirmation', 'participant.group_confirmation', 'participant.reveal'),
			array_column($this->db->auditRows, 'action_name')
		);
		self::assertSame(array(1, 2, 2), array_column($this->db->auditRows, 'actor_group_id'));
	}

	public function test_single_move_and_confirmation_roll_back_when_mandatory_audit_fails(): void {
		$this->db->participants['person-1'] = self::participant('person-1', 1, 'private note');
		$this->stageParticipantReview(array('person-1'), array(1, 2), 1);
		$this->db->failAudit = true;

		try {
			Participants::update('person-1', array('groupId' => 2));
			self::fail('Expected the mandatory confirmation audit to reject the move.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit trail', $error->getMessage());
		}

		self::assertSame(1, $this->db->participants['person-1']['group_id']);
		self::assertSame(array('person-1' => true), Migration_State::pending_for_ids(array('person-1')));
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_ordinary_edit_does_not_confirm_an_unchanged_group(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1, 'private note');
		$this->stageParticipantReview(array('person-1'), array(1), 1);

		$result = Participants::update('person-1', array('firstName' => 'Updated', 'groupId' => 1));

		self::assertSame('Updated', $result['firstName']);
		self::assertSame(1, $result['groupId']);
		self::assertSame(array('person-1' => true), Migration_State::pending_for_ids(array('person-1')));
	}

	public function test_ordinary_edit_rolls_back_when_its_mandatory_audit_fails(): void {
		$this->db->scopes = array( 1 );
		$this->db->activeGroups = array( 1 );
		$this->db->participants['person-1'] = self::participant( 'person-1', 1, 'private note' );
		$this->db->failAudit = true;

		try {
			Participants::update( 'person-1', array( 'firstName' => 'Updated' ) );
			self::fail( 'Expected the unavailable mandatory audit trail to reject the participant edit.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'audit trail', $error->getMessage() );
		}

		self::assertSame( 'Test', $this->db->participants['person-1']['first_name'] );
		self::assertSame( array(), $this->db->auditRows );
		self::assertContains( 'ROLLBACK', $this->db->queries );
	}

	public function test_single_update_round_trips_a_cross_month_period_with_two_hundred_unicode_characters(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$periods = array(
			array(
				'start' => '2026-08-04',
				'end' => '2026-09-01',
				'days' => 'both',
				'note' => str_repeat('😀', 200),
			),
		);

		$result = Participants::update('person-1', array('awayPeriods' => $periods));

		self::assertTrue($result['availabilityReadable']);
		self::assertSame($periods, $result['awayPeriods']);
		$row = $this->db->participants['person-1'];
		self::assertNull($row['notes']);
		self::assertNull($row['away_periods']);
		self::assertSame(
			array('notes' => '', 'awayPeriods' => $periods),
			Security::decrypt_json((string) $row['private_payload_encrypted'], 'participant.private', 'person-1', 1)
		);
	}

	public function test_a_form_opened_before_the_publisher_added_dates_in_the_app_cannot_remove_them(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$secretary = array('start' => '2026-08-04', 'end' => '2026-08-05', 'days' => 'both', 'note' => 'Holiday');
		$opened = Participants::update('person-1', array('awayPeriods' => array($secretary)));
		self::assertIsString($opened['awayPeriodsVersion']);
		self::assertSame(array(false), $opened['awayPeriodsAddedInApp']);

		// The publisher adds dates from the phone, as Away_Self_Service does.
		$app = array('start' => '2026-09-01', 'end' => '2026-09-02', 'days' => 'weekend', 'note' => 'Wedding');
		Participants::write_self_away_periods($this->db->participants['person-1'], array($secretary, $app), array(false, true));

		// The form still holds the version it was opened with: refused, nothing lost.
		try {
			Participants::update('person-1', array('awayPeriods' => array(), 'expectedAwayPeriodsVersion' => $opened['awayPeriodsVersion']));
			self::fail('A form opened before the app added dates must not remove them.');
		} catch (Domain_Error $error) {
			self::assertSame('away_periods_changed', $error->error_code());
		}
		$current = Participants::get('person-1');
		self::assertSame(array($secretary, $app), $current['awayPeriods']);
		self::assertSame(array(false, true), $current['awayPeriodsAddedInApp']);

		// Opened again, the change goes through and the app's dates stay the publisher's.
		$saved = Participants::update('person-1', array('awayPeriods' => array($app), 'expectedAwayPeriodsVersion' => $current['awayPeriodsVersion']));
		self::assertSame(array($app), $saved['awayPeriods']);
		self::assertSame(array(true), $saved['awayPeriodsAddedInApp']);

		// A page loaded before plugin 0.1.177 sends no version: while the publisher
		// has dates from the app, it is refused instead of removing them.
		try {
			Participants::update('person-1', array('awayPeriods' => array()));
			self::fail('A page without the away-date version must not remove dates added in the app.');
		} catch (Domain_Error $error) {
			self::assertSame('away_periods_changed', $error->error_code());
			self::assertStringContainsString('Reload the page', $error->getMessage());
		}
		self::assertSame(array($app), Participants::get('person-1')['awayPeriods']);

		// Once the secretary changes their note, they are the secretary's: the phone never sees that note.
		$edited = Participants::update('person-1', array('awayPeriods' => array(array_merge($app, array('note' => 'Secretary note'))), 'expectedAwayPeriodsVersion' => $saved['awayPeriodsVersion']));
		self::assertSame(array(false), $edited['awayPeriodsAddedInApp']);
		// With no dates from the app left, a save without the version goes through again.
		self::assertSame(array(), Participants::update('person-1', array('awayPeriods' => array()))['awayPeriods']);
	}

	public function test_private_note_update_preserves_unreadable_encrypted_availability_verbatim(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$private = array('notes' => 'Before', 'awayPeriods' => 'not-a-list');
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$this->db->participants['person-1']['private_payload_encrypted'] = Security::encrypt_json($private, 'participant.private', 'person-1', 1);

		$result = Participants::update('person-1', array('notes' => 'After'));

		self::assertFalse($result['availabilityReadable']);
		self::assertNull($result['awayPeriods']);
		self::assertSame(
			array('notes' => 'After', 'awayPeriods' => 'not-a-list'),
			Security::decrypt_json((string) $this->db->participants['person-1']['private_payload_encrypted'], 'participant.private', 'person-1', 1)
		);
	}

	public function test_explicit_availability_repair_preserves_readable_private_values_and_is_audited(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$private = array(
			'notes' => 'Keep this note',
			'awayPeriods' => 'not-a-list',
			'availabilityV2' => array('source' => 'future-client'),
		);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$this->db->participants['person-1']['private_payload_encrypted'] = Security::encrypt_json($private, 'participant.private', 'person-1', 1);

		$result = Participants::update('person-1', array('repairAvailability' => true));

		self::assertTrue($result['privateFieldsReadable']);
		self::assertTrue($result['availabilityReadable']);
		self::assertSame(array(), $result['awayPeriods']);
		self::assertSame(
			array(
				'notes' => 'Keep this note',
				'awayPeriods' => array(),
				'availabilityV2' => array('source' => 'future-client'),
			),
			Security::decrypt_json((string) $this->db->participants['person-1']['private_payload_encrypted'], 'participant.private', 'person-1', 1)
		);
		self::assertSame(array('participant.availability_repair', 'participant.update', 'participant.reveal'), array_column($this->db->auditRows, 'action_name'));
		self::assertSame(array('privatePayloadReset' => false), json_decode((string) $this->db->auditRows[0]['metadata'], true));
	}

	public function test_explicit_availability_repair_migrates_malformed_legacy_storage_without_losing_notes(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1, 'Keep the legacy note');
		$this->db->participants['person-1']['away_periods'] = '[{"start":"broken"';

		$result = Participants::update('person-1', array('repairAvailability' => true));

		self::assertTrue($result['privateFieldsReadable']);
		self::assertTrue($result['availabilityReadable']);
		self::assertSame('Keep the legacy note', $result['notes']);
		self::assertSame(array(), $result['awayPeriods']);
		self::assertSame(
			array('notes' => 'Keep the legacy note', 'awayPeriods' => array()),
			Security::decrypt_json((string) $this->db->participants['person-1']['private_payload_encrypted'], 'participant.private', 'person-1', 1)
		);
		self::assertNull($this->db->participants['person-1']['notes']);
		self::assertNull($this->db->participants['person-1']['away_periods']);
		self::assertSame(array('participant.availability_repair', 'participant.update', 'participant.reveal'), array_column($this->db->auditRows, 'action_name'));
		self::assertSame(array('privatePayloadReset' => false), json_decode((string) $this->db->auditRows[0]['metadata'], true));
	}

	public function test_explicit_availability_repair_can_reset_an_undecryptable_private_payload(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$this->db->participants['person-1']['private_payload_encrypted'] = 'not-an-encrypted-envelope';

		$result = Participants::update(
			'person-1',
			array(
				'repairAvailability' => true,
				'resetUnreadablePrivatePayload' => true,
			)
		);

		self::assertTrue($result['privateFieldsReadable']);
		self::assertTrue($result['availabilityReadable']);
		self::assertSame(array(), $result['awayPeriods']);
		self::assertSame(
			array('notes' => '', 'awayPeriods' => array()),
			Security::decrypt_json((string) $this->db->participants['person-1']['private_payload_encrypted'], 'participant.private', 'person-1', 1)
		);
		self::assertSame(array('participant.availability_repair', 'participant.update', 'participant.reveal'), array_column($this->db->auditRows, 'action_name'));
		self::assertSame(array('privatePayloadReset' => true), json_decode((string) $this->db->auditRows[0]['metadata'], true));
	}

	public function test_undecryptable_private_payload_requires_explicit_destructive_reset_consent(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$this->db->participants['person-1']['private_payload_encrypted'] = 'not-an-encrypted-envelope';

		try {
			Participants::update('person-1', array('repairAvailability' => true));
			self::fail('Expected unreadable ciphertext to require explicit destructive consent.');
		} catch (Domain_Error $error) {
			self::assertSame('private_payload_reset_confirmation_required', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertSame('not-an-encrypted-envelope', $this->db->participants['person-1']['private_payload_encrypted']);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_availability_repair_rolls_back_when_its_mandatory_audit_fails(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$private = array('notes' => 'Keep this note', 'awayPeriods' => 'not-a-list');
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$encrypted = Security::encrypt_json($private, 'participant.private', 'person-1', 1);
		$this->db->participants['person-1']['private_payload_encrypted'] = $encrypted;
		$this->db->failAudit = true;

		try {
			Participants::update('person-1', array('repairAvailability' => true));
			self::fail('Expected the unavailable mandatory audit trail to reject repair.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit trail', $error->getMessage());
		}

		self::assertSame($encrypted, $this->db->participants['person-1']['private_payload_encrypted']);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_availability_repair_rejects_a_readable_record_without_overwriting_it(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1, 'Keep this note');
		$encrypted = $this->db->participants['person-1']['private_payload_encrypted'];

		try {
			Participants::update('person-1', array('repairAvailability' => true));
			self::fail('Expected readable availability to reject a repair request.');
		} catch (Domain_Error $error) {
			self::assertSame('availability_repair_not_needed', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertSame($encrypted, $this->db->participants['person-1']['private_payload_encrypted']);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_unreadable_availability_keeps_schedule_rules_operational_and_fails_closed(): void {
		$private = array('notes' => 'Private', 'awayPeriods' => 'not-a-list');
		$row = self::participant('person-1', 1);
		$row['away_periods'] = null;
		$row['private_payload_encrypted'] = Security::encrypt_json($private, 'participant.private', 'person-1', 1);

		$rules = Participants::rules_row($row);

		self::assertFalse($rules['availabilityReadable']);
		self::assertFalse(Schedule::available_on_date_for_rules($rules, '2026-08-10', 'midweek'));
		self::assertFalse(Schedule::available_on_date_for_rules($rules, '2026-08-16', 'weekend'));
	}

	public function test_decrypted_non_json_availability_keeps_schedule_rules_operational_and_fails_closed(): void {
		$row = self::participant('person-1', 1);
		$row['away_periods'] = null;
		$row['private_payload_encrypted'] = Crypto::encrypt('not-json', 'participant.private', 'person-1', 1);

		$rules = Participants::rules_row($row);

		self::assertFalse($rules['availabilityReadable']);
		self::assertFalse(Schedule::available_on_date_for_rules($rules, '2026-08-10', 'midweek'));
		self::assertFalse(Schedule::available_on_date_for_rules($rules, '2026-08-16', 'weekend'));
	}

	public function test_private_note_update_preserves_a_forward_compatible_private_map_without_inventing_legacy_availability(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$private = array(
			'notes' => 'Before',
			'availabilityV2' => array(
				'periods' => array(
					array('from' => '2026-08-04', 'until' => '2026-09-01', 'scope' => 'all'),
				),
			),
		);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$this->db->participants['person-1']['private_payload_encrypted'] = Security::encrypt_json($private, 'participant.private', 'person-1', 1);

		$result = Participants::update('person-1', array('notes' => 'After'));

		self::assertTrue($result['privateFieldsReadable']);
		self::assertFalse($result['availabilityReadable']);
		self::assertNull($result['awayPeriods']);
		self::assertSame(
			array(
				'notes' => 'After',
				'availabilityV2' => $private['availabilityV2'],
			),
			Security::decrypt_json((string) $this->db->participants['person-1']['private_payload_encrypted'], 'participant.private', 'person-1', 1)
		);
	}

	public function test_unrelated_update_returns_a_fail_closed_shape_for_an_undecryptable_private_payload(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$this->db->participants['person-1']['private_payload_encrypted'] = 'not-an-encrypted-envelope';

		$result = Participants::update('person-1', array('firstName' => 'Updated'));

		self::assertSame('Updated', $result['firstName']);
		self::assertFalse($result['privateFieldsReadable']);
		self::assertFalse($result['availabilityReadable']);
		self::assertNull($result['notes']);
		self::assertNull($result['awayPeriods']);
		self::assertSame('not-an-encrypted-envelope', $this->db->participants['person-1']['private_payload_encrypted']);
	}

	public function test_private_update_of_an_undecryptable_payload_rolls_back_without_overwriting_it(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$this->db->participants['person-1']['private_payload_encrypted'] = 'not-an-encrypted-envelope';

		try {
			Participants::update('person-1', array('notes' => 'Must not be saved'));
			self::fail('Expected an unreadable private payload to reject a private-field update.');
		} catch (CryptoException) {
			self::assertSame('not-an-encrypted-envelope', $this->db->participants['person-1']['private_payload_encrypted']);
		}

		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_unrelated_update_preserves_encrypted_availability_with_an_unknown_scope(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$private = array(
			'notes' => 'Private',
			'awayPeriods' => array(
				array(
					'start' => '2026-08-04',
					'end' => '2026-09-01',
					'days' => 'future-scope',
					'note' => 'Holiday',
				),
			),
		);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$encrypted = Security::encrypt_json($private, 'participant.private', 'person-1', 1);
		$this->db->participants['person-1']['private_payload_encrypted'] = $encrypted;

		$result = Participants::update('person-1', array('firstName' => 'Updated'));

		self::assertSame('Updated', $result['firstName']);
		self::assertFalse($result['availabilityReadable']);
		self::assertNull($result['awayPeriods']);
		self::assertSame($encrypted, $this->db->participants['person-1']['private_payload_encrypted']);
		self::assertSame(
			$private,
			Security::decrypt_json((string) $this->db->participants['person-1']['private_payload_encrypted'], 'participant.private', 'person-1', 1)
		);
	}

	public function test_private_update_preserves_malformed_legacy_availability_as_unreadable(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['away_periods'] = '[{"start":"broken"';

		$result = Participants::update('person-1', array('notes' => 'Updated private note'));

		self::assertFalse($result['availabilityReadable']);
		self::assertNull($result['awayPeriods']);
		self::assertSame(
			array('notes' => 'Updated private note', 'awayPeriods' => '[{"start":"broken"'),
			Security::decrypt_json((string) $this->db->participants['person-1']['private_payload_encrypted'], 'participant.private', 'person-1', 1)
		);
	}

	public function test_unrelated_update_does_not_encrypt_or_clear_malformed_legacy_availability(): void {
		$this->db->scopes = array(1);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1, 'Legacy private note');
		$this->db->participants['person-1']['away_periods'] = '[{"start":"broken"';

		$result = Participants::update('person-1', array('firstName' => 'Updated'));

		self::assertSame('Updated', $result['firstName']);
		self::assertFalse($result['availabilityReadable']);
		self::assertNull($this->db->participants['person-1']['private_payload_encrypted']);
		self::assertSame('Legacy private note', $this->db->participants['person-1']['notes']);
		self::assertSame('[{"start":"broken"', $this->db->participants['person-1']['away_periods']);
	}

	public function test_bulk_move_confirms_only_participants_whose_group_changed(): void {
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-2'] = self::participant('person-2', 2);
		$this->stageParticipantReview(array('person-1', 'person-2'), array(1, 2), 1);

		$result = Participants::bulk(
			array(
				'ids' => array('person-1', 'person-2'),
				'operation' => 'update',
				'patch' => array('groupId' => 2),
			)
		);

		self::assertSame(array('updated' => 2), $result);
		self::assertSame(2, $this->db->participants['person-1']['group_id']);
		self::assertSame(2, $this->db->participants['person-2']['group_id']);
		self::assertSame(array('person-2' => true), Migration_State::pending_for_ids(array('person-1', 'person-2')));
	}

	public function test_participant_list_projects_pending_group_confirmation_state(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-2'] = self::participant('person-2', 1);
		$this->stageParticipantReview(array('person-1'), array(1), 1);

		$rows = Participants::list(array('limit' => 200, 'offset' => 0));
		$pendingById = array_column($rows, 'groupConfirmationPending', 'id');

		self::assertSame(array('person-1' => true, 'person-2' => false), $pendingById);
		$participantQueries = array_values(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, '`wp_clm_participants`')
		));
		self::assertNotEmpty($participantQueries);
		self::assertStringContainsString('is_excluded_from_meeting_parts', $participantQueries[0]);
		self::assertStringContainsString('is_approved_what_would_you_say', $participantQueries[0]);
		self::assertStringNotContainsString('private_payload_encrypted', $participantQueries[0]);
		self::assertStringNotContainsString('notes', $participantQueries[0]);
		self::assertStringNotContainsString('away_periods', $participantQueries[0]);
	}

	public function test_participant_list_shows_pioneer_service_on_the_roster(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['pioneer_status'] = 'regular';
		$this->db->participants['person-1']['is_continuous_auxiliary'] = 0;
		$this->db->participants['person-2'] = self::participant('person-2', 1);
		$this->db->participants['person-2']['pioneer_status'] = 'none';
		$this->db->participants['person-2']['is_continuous_auxiliary'] = 1;

		$rows = Participants::list(array('limit' => 200, 'offset' => 0));

		self::assertSame(array('person-1' => 'regular', 'person-2' => 'none'), array_column($rows, 'pioneerStatus', 'id'));
		self::assertSame(array('person-1' => false, 'person-2' => true), array_column($rows, 'isContinuousAuxiliary', 'id'));
		$participantQueries = array_values(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, '`wp_clm_participants`')
		));
		self::assertNotEmpty($participantQueries);
		self::assertStringContainsString('pioneer_status', $participantQueries[0], 'The roster badge needs the stored pioneer status.');
		self::assertStringContainsString('is_continuous_auxiliary', $participantQueries[0], 'The roster badge needs the continuous auxiliary flag.');
	}

	public function test_meeting_parts_exclusion_is_validated_projected_and_allowlisted(): void {
		$validated = new ReflectionMethod(Participants::class, 'validated');
		$created = $validated->invoke(
			null,
			array(
				'firstName' => 'Test',
				'lastName' => 'Participant',
				'gender' => 'M',
				'isExcludedFromMeetingParts' => true,
			),
			true
		);

		self::assertSame(1, $created['is_excluded_from_meeting_parts']);
		self::assertSame(1, $created['rating']);
		self::assertSame(0, $created['recommendation_percentage']);
		self::assertSame(
			array('is_excluded_from_meeting_parts' => 0),
			$validated->invoke(null, array('isExcludedFromMeetingParts' => false), false)
		);
		$excluded = array('gender' => 'F', 'is_baptized' => 1, 'is_excluded_from_meeting_parts' => 1, 'recommendation_percentage' => 0);
		self::assertSame(
			array('recommendation_percentage' => 40, 'is_excluded_from_meeting_parts' => 0),
			$validated->invoke(null, array('isExcludedFromMeetingParts' => false, 'recommendationPercentage' => 40), false, $excluded),
			'A frequency chosen while clearing the tick is kept.'
		);
		self::assertSame(
			array('rating' => 4, 'recommendation_percentage' => 0),
			$validated->invoke(null, array('rating' => 4), false, $excluded),
			'Another edit, also from a phone, leaves both as they are.'
		);

		$summary = (new ReflectionMethod(Participants::class, 'shape_summary'))->invoke(
			null,
			array(
				'id' => 'person-1',
				'group_id' => 1,
				'first_name' => 'Test',
				'last_name' => 'Participant',
				'gender' => 'M',
				'rating' => 3,
				'is_excluded_from_meeting_parts' => 1,
			)
		);
		self::assertTrue($summary['isExcludedFromMeetingParts']);

		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertStringContainsString("'isExcludedFromMeetingParts'", $routes);
	}

	public function test_bulk_rejects_more_than_two_hundred_ids_before_database_work(): void {
		$ids = array_map(static fn (int $index): string => 'person-' . $index, range(1, 201));

		try {
			Participants::bulk(array('ids' => $ids, 'operation' => 'update', 'patch' => array('active' => false)));
			self::fail('Expected an oversized bulk request to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame(413, $error->status());
			self::assertSame('too_large', $error->error_code());
		}

		self::assertSame(array(), $this->db->queries);
		self::assertSame(array(), $this->db->auditRows);
	}

	public function test_bulk_update_accepts_the_current_wordpress_browser_session(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);

		$result = Participants::bulk(array('ids' => array('person-1'), 'operation' => 'update', 'patch' => array('active' => false)));

		self::assertSame(array('updated' => 1), $result);
		self::assertSame(0, $this->db->participants['person-1']['active']);
		self::assertNotEmpty($this->db->queries);
	}

	public function test_bulk_update_rejects_an_invalid_cookie_before_database_work(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$GLOBALS['clm_test_auth_cookie_user_id'] = 0;

		try {
			Participants::bulk(array('ids' => array('person-1'), 'operation' => 'update', 'patch' => array('active' => false)));
			self::fail('Expected an invalid WordPress cookie to be rejected.');
		} catch (Sensitive_Domain_Error $error) {
			self::assertSame(403, $error->wp_error()->get_error_data()['status']);
			self::assertSame('clm_cookie_session_required', $error->wp_error()->get_error_code());
		}

		self::assertSame(1, $this->db->participants['person-1']['active']);
		self::assertSame(0, $this->db->updateCalls);
		self::assertSame(array(), $this->db->queries);
		self::assertSame(array(), $this->db->auditRows);
	}

	public function test_availability_list_accepts_the_current_wordpress_browser_session(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);

		$result = Participants::availability_list(array());

		self::assertCount(1, $result);
		self::assertSame('person-1', $result[0]['id']);
		self::assertNotEmpty($this->db->queries);
		self::assertSame(array('participant.availability_list_sensitive'), array_column($this->db->auditRows, 'action_name'));
	}

	public function test_availability_list_rejects_an_invalid_cookie_before_database_work(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$GLOBALS['clm_test_auth_cookie_user_id'] = 0;

		try {
			Participants::availability_list(array());
			self::fail('Expected an invalid WordPress cookie to be rejected.');
		} catch (Sensitive_Domain_Error $error) {
			self::assertSame(403, $error->wp_error()->get_error_data()['status']);
			self::assertSame('clm_cookie_session_required', $error->wp_error()->get_error_code());
		}

		self::assertSame(array(), $this->db->queries);
		self::assertSame(array(), $this->db->auditRows);
	}

	public function test_availability_list_decrypts_only_the_bounded_projection_and_audits_it(): void {
		$this->db->scopes = array(1);
		$private = array(
			'notes' => 'Must stay out of the dates projection',
			'awayPeriods' => array(
				array('start' => '2026-08-31', 'end' => '2026-09-13', 'days' => 'both', 'note' => 'Holiday'),
			),
		);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['first_name'] = 'Ada';
		$this->db->participants['person-1']['last_name'] = 'Example';
		$this->db->participants['person-1']['join_date'] = '2025-01-01';
		$this->db->participants['person-1']['leave_date'] = null;
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$this->db->participants['person-1']['private_payload_encrypted'] = Security::encrypt_json($private, 'participant.private', 'person-1', 1);

		$result = Participants::availability_list(array('limit' => 25, 'offset' => 7));

		self::assertSame(
			array(
				array(
					'id' => 'person-1',
					'groupId' => 1,
					'firstName' => 'Ada',
					'lastName' => 'Example',
					'active' => true,
					'joinDate' => '2025-01-01',
					'leaveDate' => null,
					'availabilityReadable' => true,
					'awayPeriods' => $private['awayPeriods'],
					'awayPeriodsAddedInApp' => array(false),
				),
			),
			$result
		);
		self::assertArrayNotHasKey('notes', $result[0]);
		self::assertStringContainsString('LIMIT 25 OFFSET 7', $this->db->queries[1]);
		self::assertCount(1, $this->db->auditRows);
		self::assertSame('participant.availability_list_sensitive', $this->db->auditRows[0]['action_name']);
		self::assertSame(64, strlen((string) $this->db->auditRows[0]['object_id']));
		self::assertStringNotContainsString('person-1', (string) $this->db->auditRows[0]['object_id']);
		self::assertSame(
			array('groups' => array(1), 'count' => 1, 'offset' => 7, 'limit' => 25),
			json_decode((string) $this->db->auditRows[0]['metadata'], true)
		);

		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertStringContainsString("'/participants/availability'", $routes);
		self::assertStringContainsString("'clm_view_group_members'", $routes);
	}

	public function test_availability_audit_fingerprint_is_stable_for_reordered_ids_and_changes_with_the_set(): void {
		$this->db->scopes = array(1);
		$this->db->participants = array(
			'person-b' => self::participant('person-b', 1),
			'person-a' => self::participant('person-a', 1),
		);

		Participants::availability_list(array('limit' => 50, 'offset' => 0));
		$firstFingerprint = (string) $this->db->auditRows[0]['object_id'];
		$firstMetadata = (string) $this->db->auditRows[0]['metadata'];

		$this->db->auditRows = array();
		$this->db->participants = array(
			'person-a' => self::participant('person-a', 1),
			'person-b' => self::participant('person-b', 1),
		);
		Participants::availability_list(array('limit' => 50, 'offset' => 0));
		$reorderedFingerprint = (string) $this->db->auditRows[0]['object_id'];

		$this->db->auditRows = array();
		$this->db->participants = array(
			'person-a' => self::participant('person-a', 1),
			'person-c' => self::participant('person-c', 1),
		);
		Participants::availability_list(array('limit' => 50, 'offset' => 0));
		$changedFingerprint = (string) $this->db->auditRows[0]['object_id'];

		self::assertSame($firstFingerprint, $reorderedFingerprint);
		self::assertNotSame($firstFingerprint, $changedFingerprint);
		self::assertStringNotContainsString('person-a', $firstMetadata);
		self::assertStringNotContainsString('person-b', $firstMetadata);
	}

	public function test_availability_list_marks_only_an_undecryptable_row_unreadable(): void {
		$this->db->scopes = array(1);
		$this->db->participants['readable'] = self::participant('readable', 1);
		$this->db->participants['readable']['private_payload_encrypted'] = Security::encrypt_json(
			array(
				'notes' => '',
				'awayPeriods' => array(
					array('start' => '2026-09-01', 'end' => '2026-09-02', 'days' => 'both', 'note' => ''),
				),
			),
			'participant.private',
			'readable',
			1
		);
		$this->db->participants['corrupt'] = self::participant('corrupt', 1);
		$this->db->participants['corrupt']['private_payload_encrypted'] = 'not-an-encrypted-envelope';

		$result = Participants::availability_list(array());
		$byId = array_column($result, null, 'id');

		self::assertTrue($byId['readable']['availabilityReadable']);
		self::assertCount(1, $byId['readable']['awayPeriods']);
		self::assertFalse($byId['corrupt']['availabilityReadable']);
		self::assertNull($byId['corrupt']['awayPeriods']);
		self::assertCount(1, $this->db->auditRows);
		self::assertSame(2, json_decode((string) $this->db->auditRows[0]['metadata'], true)['count']);
	}

	public function test_availability_list_safely_returns_and_audits_an_all_corrupt_page(): void {
		$this->db->scopes = array(1);
		foreach (array('corrupt-1', 'corrupt-2') as $id) {
			$this->db->participants[$id] = self::participant($id, 1);
			$this->db->participants[$id]['private_payload_encrypted'] = 'not-an-encrypted-envelope';
		}

		$result = Participants::availability_list(array());

		self::assertCount(2, $result);
		self::assertSame(array(false, false), array_column($result, 'availabilityReadable'));
		self::assertSame(array(null, null), array_column($result, 'awayPeriods'));
		self::assertCount(1, $this->db->auditRows);
		self::assertSame(2, json_decode((string) $this->db->auditRows[0]['metadata'], true)['count']);
	}

	public function test_availability_list_marks_malformed_legacy_and_decrypted_periods_unreadable(): void {
		$this->db->scopes = array(1);

		$this->db->participants['legacy-shape'] = self::participant('legacy-shape', 1);
		$this->db->participants['legacy-shape']['away_periods'] = '[{"from":"2026-09-01","to":"2026-09-02"}]';

		$this->db->participants['legacy-nul'] = self::participant('legacy-nul', 1);
		$this->db->participants['legacy-nul']['away_periods'] = '[{"start":"2026-09-01\u0000","end":"2026-09-02","days":"both","note":""}]';

		$this->db->participants['encrypted-shape'] = self::participant('encrypted-shape', 1);
		$this->db->participants['encrypted-shape']['private_payload_encrypted'] = Security::encrypt_json(
			array(
				'notes' => '',
				'awayPeriods' => 'not-a-list',
			),
			'participant.private',
			'encrypted-shape',
			1
		);

		$result = Participants::availability_list(array());

		self::assertCount(3, $result);
		self::assertSame(array(false, false, false), array_column($result, 'availabilityReadable'));
		self::assertSame(array(null, null, null), array_column($result, 'awayPeriods'));
		self::assertCount(1, $this->db->auditRows);
		self::assertSame(3, json_decode((string) $this->db->auditRows[0]['metadata'], true)['count']);
	}

	public function test_availability_list_marks_out_of_bounds_period_counts_and_notes_unreadable(): void {
		$this->db->scopes = array(1);
		$period = array('start' => '2026-09-01', 'end' => '2026-09-02', 'days' => 'both', 'note' => '');

		$this->db->participants['too-many'] = self::participant('too-many', 1);
		$this->db->participants['too-many']['private_payload_encrypted'] = Security::encrypt_json(
			array('notes' => '', 'awayPeriods' => array_fill(0, 101, $period)),
			'participant.private',
			'too-many',
			1
		);

		$this->db->participants['long-note'] = self::participant('long-note', 1);
		$period['note'] = str_repeat('😀', 201);
		$this->db->participants['long-note']['private_payload_encrypted'] = Security::encrypt_json(
			array('notes' => '', 'awayPeriods' => array($period)),
			'participant.private',
			'long-note',
			1
		);

		$result = Participants::availability_list(array());

		self::assertCount(2, $result);
		self::assertSame(array(false, false), array_column($result, 'availabilityReadable'));
		self::assertSame(array(null, null), array_column($result, 'awayPeriods'));
		self::assertCount(1, $this->db->auditRows);
	}

	public function test_participant_routes_preserve_explicit_zero_paging_parameters(): void {
		$paramOrDefault = new ReflectionMethod(Routes::class, 'param_or_default');
		$request = new WP_REST_Request('GET', '/clm/v1/participants');
		$request->set_query_params(array('limit' => 0, 'offset' => 0));

		self::assertSame(0, $paramOrDefault->invoke(null, $request, 'limit', 200));
		self::assertSame(0, $paramOrDefault->invoke(null, $request, 'offset', 99));
		self::assertSame(200, $paramOrDefault->invoke(null, new WP_REST_Request(), 'limit', 200));

		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertSame(2, substr_count($routes, "self::param_or_default( \$r, 'limit', 200 )"));
		self::assertSame(2, substr_count($routes, "self::param_or_default( \$r, 'offset', 0 )"));
	}

	public function test_availability_list_fails_closed_if_a_database_row_exceeds_scope(): void {
		$this->db->scopes = array(1);
		$this->db->participants['outside'] = self::participant('outside', 2);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('exceeded the authorized group scope');
		try {
			Participants::availability_list(array());
		} finally {
			self::assertSame(array(), $this->db->auditRows);
		}
	}

	public function test_single_delete_revalidates_the_browser_session_after_waiting_for_access_lock(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->revokeSessionOnNextAccessLock = true;

		try {
			Participants::delete('person-1');
			self::fail('Expected a browser session that expired while waiting for the access lock to reject deletion.');
		} catch (Sensitive_Domain_Error $error) {
			self::assertSame(403, $error->wp_error()->get_error_data()['status']);
			self::assertSame('clm_cookie_session_required', $error->wp_error()->get_error_code());
		}

		self::assertArrayHasKey('person-1', $this->db->participants);
		self::assertNotContains('START TRANSACTION', $this->db->queries);
	}

	public function test_bulk_delete_revalidates_the_browser_session_after_waiting_for_access_lock(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->revokeSessionOnNextAccessLock = true;

		try {
			Participants::bulk(array('ids' => array('person-1'), 'operation' => 'delete'));
			self::fail('Expected a browser session that expired while waiting for the access lock to reject bulk deletion.');
		} catch (Sensitive_Domain_Error $error) {
			self::assertSame(403, $error->wp_error()->get_error_data()['status']);
			self::assertSame('clm_cookie_session_required', $error->wp_error()->get_error_code());
		}

		self::assertArrayHasKey('person-1', $this->db->participants);
		self::assertNotContains('START TRANSACTION', $this->db->queries);
	}

	public function test_bulk_rejects_unauthorized_source_and_destination_groups(): void {
		$this->db->scopes = array(1);
		$this->db->participants['outside'] = self::participant('outside', 2);

		try {
			Participants::bulk(array('ids' => array('outside'), 'operation' => 'update', 'patch' => array('active' => false)));
			self::fail('Expected the source group scope to be enforced.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
		}
		self::assertSame(1, $this->db->participants['outside']['active']);

		$this->db->participants['inside'] = self::participant('inside', 1);
		try {
			Participants::bulk(array('ids' => array('inside'), 'operation' => 'update', 'patch' => array('groupId' => 2)));
			self::fail('Expected the destination group scope to be enforced.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
		}
		self::assertSame(1, $this->db->participants['inside']['group_id']);
		self::assertGreaterThanOrEqual(2, count(array_filter($this->db->queries, static fn (string $query): bool => 'ROLLBACK' === $query)));
	}

	public function test_bulk_move_rechecks_an_inactive_destination_inside_the_transaction(): void {
		$this->db->scopes = array(1, 2);
		$this->db->activeGroups = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);

		try {
			Participants::bulk(array('ids' => array('person-1'), 'operation' => 'update', 'patch' => array('groupId' => 2)));
			self::fail('Expected the deactivated destination to reject the move.');
		} catch (Domain_Error $error) {
			self::assertSame('group_inactive', $error->error_code());
		}

		self::assertSame(1, $this->db->participants['person-1']['group_id']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_failed_second_move_rolls_back_the_first_move_and_summary_audit(): void {
		$this->db->participants['person-1'] = self::participant('person-1', 1, 'first private note');
		$this->db->participants['person-2'] = self::participant('person-2', 1, 'second private note');
		$this->db->references['assignments']['person-2'] = true;

		try {
			Participants::bulk(
				array(
					'ids' => array('person-1', 'person-2'),
					'operation' => 'update',
					'patch' => array('groupId' => 2),
				)
			);
			self::fail('Expected the history-bound second participant to reject the batch.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_has_history', $error->error_code());
		}

		self::assertSame(1, $this->db->participants['person-1']['group_id']);
		self::assertSame('first private note', $this->db->participants['person-1']['notes']);
		self::assertSame(1, $this->db->participants['person-2']['group_id']);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_participant_move_rolls_back_when_reference_absence_cannot_be_proven(): void {
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->failReferenceTable = 'emergency_family_members';

		try {
			Participants::bulk(
				array(
					'ids' => array('person-1'),
					'operation' => 'update',
					'patch' => array('groupId' => 2),
				)
			);
			self::fail('Expected an unreadable reference check to reject the group move.');
		} catch (RuntimeException $error) {
			self::assertSame('Participant references could not be verified safely.', $error->getMessage());
		}

		self::assertSame(1, $this->db->participants['person-1']['group_id']);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_participant_move_is_blocked_while_the_person_is_a_group_assistant(): void {
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->references['groups']['person-1'] = true;
		$this->db->referenceColumn = 'assistant_participant_id';

		try {
			Participants::bulk(
				array(
					'ids' => array('person-1'),
					'operation' => 'update',
					'patch' => array('groupId' => 2),
				)
			);
			self::fail('Expected a group assistant assignment to block the move.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_assistant', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertSame(1, $this->db->participants['person-1']['group_id']);
		self::assertNotEmpty(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, 'primary_participant_id,assistant_participant_id')
		));
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_single_update_cannot_demote_a_live_group_overseer(): void {
		$this->db->participants['person-1'] = array_merge(
			self::participant('person-1', 1),
			array('is_elder' => 1, 'is_ministerial_servant' => 0)
		);
		$this->db->references['groups']['person-1'] = true;
		$this->db->referenceColumn = 'primary_participant_id';

		try {
			Participants::update('person-1', array('isElder' => false));
			self::fail('Expected the group overseer assignment to block demotion.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_primary', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertSame(1, $this->db->participants['person-1']['is_elder']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_single_update_cannot_record_a_departure_for_a_live_group_overseer(): void {
		$this->db->participants['person-1'] = array_merge(
			self::participant('person-1', 1),
			array('is_elder' => 1, 'is_ministerial_servant' => 0, 'leave_date' => null)
		);
		$this->db->references['groups']['person-1'] = true;
		$this->db->referenceColumn = 'primary_participant_id';

		try {
			Participants::update('person-1', array('leaveDate' => '2030-05-01'));
			self::fail('Expected the group overseer assignment to block departure.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_primary', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertNull($this->db->participants['person-1']['leave_date']);
		self::assertSame(0, $this->db->participantDeviceRevocations);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_single_update_cannot_remove_the_only_appointment_from_a_ministerial_servant_group_overseer(): void {
		$this->db->participants['person-1'] = array_merge(
			self::participant('person-1', 1),
			array('is_elder' => 0, 'is_ministerial_servant' => 1)
		);
		$this->db->references['groups']['person-1'] = true;
		$this->db->referenceColumn = 'primary_participant_id';

		try {
			Participants::update('person-1', array('isMinisterialServant' => false));
			self::fail('Expected the group overseer assignment to block removal of the only appointment.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_primary', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertSame(1, $this->db->participants['person-1']['is_ministerial_servant']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_group_overseer_can_transition_atomically_from_elder_to_ministerial_servant(): void {
		$this->db->participants['person-1'] = array_merge(
			self::participant('person-1', 1),
			array('is_elder' => 1, 'is_ministerial_servant' => 0)
		);
		$this->db->references['groups']['person-1'] = true;
		$this->db->referenceColumn = 'primary_participant_id';

		Participants::update(
			'person-1',
			array(
				'isElder' => false,
				'isMinisterialServant' => true,
			)
		);

		self::assertSame(0, $this->db->participants['person-1']['is_elder']);
		self::assertSame(1, $this->db->participants['person-1']['is_ministerial_servant']);
		self::assertNotContains('ROLLBACK', $this->db->queries);
	}

	public function test_single_update_cannot_demote_a_live_group_assistant_below_appointed_status(): void {
		$this->db->participants['person-1'] = array_merge(
			self::participant('person-1', 1),
			array('is_elder' => 0, 'is_ministerial_servant' => 1)
		);
		$this->db->references['groups']['person-1'] = true;
		$this->db->referenceColumn = 'assistant_participant_id';

		try {
			Participants::update('person-1', array('isMinisterialServant' => false));
			self::fail('Expected the group assistant assignment to block demotion.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_assistant', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertSame(1, $this->db->participants['person-1']['is_ministerial_servant']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_single_update_cannot_record_a_departure_for_a_live_group_assistant(): void {
		$this->db->participants['person-1'] = array_merge(
			self::participant('person-1', 1),
			array('is_elder' => 0, 'is_ministerial_servant' => 1, 'leave_date' => null)
		);
		$this->db->references['groups']['person-1'] = true;
		$this->db->referenceColumn = 'assistant_participant_id';

		try {
			Participants::update('person-1', array('leaveDate' => '2030-05-01'));
			self::fail('Expected the group assistant assignment to block departure.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_assistant', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertNull($this->db->participants['person-1']['leave_date']);
		self::assertSame(0, $this->db->participantDeviceRevocations);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_bulk_deactivation_rolls_back_when_a_live_group_overseer_is_included(): void {
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-2'] = array_merge(
			self::participant('person-2', 1),
			array('is_elder' => 1, 'is_ministerial_servant' => 0)
		);
		$this->db->references['groups']['person-2'] = true;
		$this->db->referenceColumn = 'primary_participant_id';

		try {
			Participants::bulk(
				array(
					'ids' => array('person-1', 'person-2'),
					'operation' => 'update',
					'patch' => array('active' => false),
				)
			);
			self::fail('Expected the group overseer assignment to reject the batch.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_primary', $error->error_code());
		}

		self::assertSame(1, $this->db->participants['person-1']['active']);
		self::assertSame(1, $this->db->participants['person-2']['active']);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
		$groupLocks = array_keys(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, 'primary_participant_id,assistant_participant_id') && str_contains($query, 'FOR UPDATE')
		));
		$participantLocks = array_keys(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, 'SELECT * FROM `wp_clm_participants`') && str_contains($query, 'FOR UPDATE')
		));
		self::assertCount(1, $groupLocks, 'Bulk status changes must lock the group collection only once.');
		self::assertNotEmpty($participantLocks);
		self::assertLessThan($participantLocks[0], $groupLocks[0], 'Groups must be locked before the first participant.');
	}

	public function test_bulk_deactivation_rejects_a_live_group_assistant(): void {
		$this->db->participants['person-1'] = array_merge(
			self::participant('person-1', 1),
			array('is_elder' => 0, 'is_ministerial_servant' => 1)
		);
		$this->db->references['groups']['person-1'] = true;
		$this->db->referenceColumn = 'assistant_participant_id';

		try {
			Participants::bulk(
				array(
					'ids' => array('person-1'),
					'operation' => 'update',
					'patch' => array('active' => false),
				)
			);
			self::fail('Expected the group assistant assignment to reject deactivation.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_assistant', $error->error_code());
		}

		self::assertSame(1, $this->db->participants['person-1']['active']);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_status_change_fails_closed_when_the_bounded_group_lock_cannot_be_read(): void {
		$this->db->participants['person-1'] = array_merge(
			self::participant('person-1', 1),
			array('is_elder' => 1, 'is_ministerial_servant' => 0)
		);
		$this->db->failReferenceTable = 'groups';

		try {
			Participants::update('person-1', array('isElder' => false));
			self::fail('Expected an unreadable leadership collection to reject the update.');
		} catch (RuntimeException $error) {
			self::assertSame('Group leadership references could not be locked within their safe limit.', $error->getMessage());
		}

		self::assertSame(1, $this->db->participants['person-1']['is_elder']);
		self::assertNotEmpty(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, 'ORDER BY id LIMIT 501 FOR UPDATE')
		));
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_successful_bulk_move_reencrypts_private_data_for_the_destination_group(): void {
		$this->db->participants['person-1'] = self::participant('person-1', 1, 'private note');

		$result = Participants::bulk(
			array(
				'ids' => array('person-1'),
				'operation' => 'update',
				'patch' => array('groupId' => 2),
			)
		);

		self::assertSame(array('updated' => 1), $result);
		$row = $this->db->participants['person-1'];
		self::assertSame(2, $row['group_id']);
		self::assertNull($row['notes']);
		self::assertSame('private note', Security::decrypt_json((string) $row['private_payload_encrypted'], 'participant.private', 'person-1', 2)['notes']);
		$this->expectException(CryptoException::class);
		Security::decrypt_json((string) $row['private_payload_encrypted'], 'participant.private', 'person-1', 1);
	}

	public function test_bulk_move_reencrypts_an_existing_private_envelope_and_preserves_every_value(): void {
		$private = array(
			'notes' => 'encrypted private note',
			'awayPeriods' => array(
				array('start' => '2026-08-01', 'end' => '2026-08-03', 'days' => 'both', 'note' => 'Away'),
			),
			'availabilityV2' => array('revision' => 2, 'opaque' => array('future' => true)),
		);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-1']['notes'] = null;
		$this->db->participants['person-1']['away_periods'] = null;
		$this->db->participants['person-1']['private_payload_encrypted'] = Security::encrypt_json($private, 'participant.private', 'person-1', 1);

		$result = Participants::bulk(
			array(
				'ids' => array('person-1'),
				'operation' => 'update',
				'patch' => array('groupId' => 2),
			)
		);

		self::assertSame(array('updated' => 1), $result);
		$envelope = (string) $this->db->participants['person-1']['private_payload_encrypted'];
		self::assertSame($private, Security::decrypt_json($envelope, 'participant.private', 'person-1', 2));
		$this->expectException(CryptoException::class);
		Security::decrypt_json($envelope, 'participant.private', 'person-1', 1);
	}

	public function test_bulk_delete_is_atomic_when_a_later_participant_has_history(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-2'] = self::participant('person-2', 1);
		$this->db->references['assignments']['person-2'] = true;
		$this->db->revisions[] = array(
			'id' => 'revision-1',
			'month' => 7,
			'year' => 2026,
			'action' => 'before_reset',
			'format_version' => 3,
			'assignment_count' => 2,
			'structure_hash' => str_repeat('a', 64),
			'state_token' => str_repeat('b', 64),
			'restored_from_revision_id' => null,
			'created_at' => '2026-07-25 12:00:00',
		);
		$this->db->revisionAssignments = array(
			self::revisionAssignment('saved-1', 'revision-1', 'person-1', 'part-1'),
			self::revisionAssignment('saved-2', 'revision-1', 'person-3', 'part-2'),
		);
		$originalRevision = $this->db->revisions[0];
		$originalAssignments = $this->db->revisionAssignments;

		try {
			Participants::bulk(array('ids' => array('person-1', 'person-2'), 'operation' => 'delete'));
			self::fail('Expected the history-bound second deletion to reject the batch.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_has_history', $error->error_code());
		}

		self::assertArrayHasKey('person-1', $this->db->participants);
		self::assertArrayHasKey('person-2', $this->db->participants);
		self::assertSame($originalRevision, $this->db->revisions[0]);
		self::assertSame($originalAssignments, $this->db->revisionAssignments);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_participant_delete_rolls_back_when_reference_absence_cannot_be_proven(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->failReferenceTable = 'assignments';

		try {
			Participants::delete('person-1');
			self::fail('Expected an unreadable reference check to reject deletion.');
		} catch (RuntimeException $error) {
			self::assertSame('Participant references could not be verified safely.', $error->getMessage());
		}

		self::assertArrayHasKey('person-1', $this->db->participants);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_participant_delete_is_blocked_while_the_person_is_a_group_assistant(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->references['groups']['person-1'] = true;
		$this->db->referenceColumn = 'assistant_participant_id';

		try {
			Participants::delete('person-1');
			self::fail('Expected a group assistant assignment to block deletion.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_has_history', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertArrayHasKey('person-1', $this->db->participants);
		self::assertNotEmpty(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, 'primary_participant_id,assistant_participant_id')
		));
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_single_delete_keeps_its_own_transaction_without_a_nested_savepoint(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);

		Participants::delete('person-1');

		self::assertArrayNotHasKey('person-1', $this->db->participants);
		self::assertContains('START TRANSACTION', $this->db->queries);
		self::assertContains('COMMIT', $this->db->queries);
		self::assertSame(
			array(),
			array_values(array_filter($this->db->queries, static fn (string $query): bool => str_contains($query, 'SAVEPOINT')))
		);
		$groupLock = array_key_first(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, 'primary_participant_id,assistant_participant_id') && str_contains($query, 'FOR UPDATE')
		));
		$participantLock = array_key_first(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, 'SELECT id, group_id FROM `wp_clm_participants`') && str_contains($query, 'FOR UPDATE')
		));
		self::assertIsInt($groupLock);
		self::assertIsInt($participantLock);
		self::assertLessThan($participantLock, $groupLock, 'Single delete must lock groups before its participant.');
		self::assertSame(array('participant.delete'), array_column($this->db->auditRows, 'action_name'));
		self::assertSame(
			array(array('delegate_participant_id' => 'person-1'), array('subject_participant_id' => 'person-1')),
			$this->db->reportDelegateDeletes,
			'A deleted publisher keeps no report-for-someone-else permissions.'
		);
		self::assertSame(array('person-1'), $this->db->releasedReportSenders, 'Reports they sent for others no longer name them.');
		self::assertSame(
			array(
				array(array('in_person_participant_id' => null), array('in_person_participant_id' => 'person-1')),
				array(array('online_participant_id' => null), array('online_participant_id' => 'person-1')),
				// The Memorial's.
				array(array('in_person_participant_id' => null), array('in_person_participant_id' => 'person-1')),
				array(array('online_participant_id' => null), array('online_participant_id' => 'person-1')),
				array(array('partakers_participant_id' => null), array('partakers_participant_id' => 'person-1')),
			),
			$this->db->attendanceUpdates,
			'Attendance they counted stays, without them.'
		);
		self::assertSame(
			array(array('participant_id' => 'person-1')),
			$this->db->hospitalityDeletes,
			'A deleted publisher no longer holds a hospitality offer.'
		);
		self::assertSame(
			array(
				array(array('participant_id' => 'person-1', 'is_draft' => 1)),
				array(array(array('participant_id' => null), array('participant_id' => 'person-1'))),
			),
			array($this->db->conductorDeletes, $this->db->conductorUpdates),
			'Where he only waited to conduct, his row goes and the regular conductor stays; the other weekends need a conductor.'
		);
		self::assertSame(
			array(array('participant_id' => 'person-1')),
			$this->db->noticeDeletes,
			'A deleted publisher leaves no "can\'t do this part" notices or reasons behind.'
		);
		self::assertSame(
			array(array('wp_clm_announcement_proposals', array('author_participant_id' => 'person-1'))),
			$this->db->boardDeletes,
			'What they wrote for the Notice Board and what waits there goes; no notice that is up does.'
		);
		self::assertSame(
			array(array(array('author_participant_id' => null), array('author_participant_id' => 'person-1'))),
			$this->db->boardUpdates,
			'A notice of theirs that is up stays, without them.'
		);
		self::assertSame(
			array(
				array('wp_clm_pioneer_hours', array('participant_id' => 'person-1')),
				array('wp_clm_pioneer_hours_goals', array('participant_id' => 'person-1')),
				array('wp_clm_auxiliary_pioneer_applications', array('participant_id' => 'person-1')),
				array('wp_clm_branch_report_entries', array('participant_id' => 'person-1')),
				array('wp_clm_public_witnessing_reservations', array('participant_id' => 'person-1')),
			),
			$this->db->pioneerDeletes,
			'A deleted publisher leaves no pioneer hours log, monthly goals, auxiliary pioneer applications, or entries of a sent S-1 behind.'
		);
		self::assertSame(
			array(
				array('wp_clm_public_talk_speaker_outlines', array('participant_id' => 'person-1')),
				array('wp_clm_public_talk_outline_suggestions', array('participant_id' => 'person-1')),
			),
			$this->db->outlineDeletes,
			'A deleted publisher leaves no public-talk outline links or suggestions behind.'
		);
		// Their own requests for a territory card go with them; a card held keeps them.
		self::assertCount(1, $GLOBALS['wpdb']->territoryRequestDeletes);
		self::assertContains('participant_id', array_keys($GLOBALS['wpdb']->territoryRequestDeletes[0]));
		self::assertStringContainsString(
			"array( 'territory_assignments', 'participant_id' )",
			(string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Participants.php')
		);
	}

	public function test_participant_delete_wires_privacy_scrubbing_for_every_revision_domain(): void {
		$deleteRow = new ReflectionMethod(Participants::class, 'delete_row');
		$lines = file($deleteRow->getFileName());
		self::assertIsArray($lines);
		$source = implode('', array_slice(
			$lines,
			$deleteRow->getStartLine() - 1,
			$deleteRow->getEndLine() - $deleteRow->getStartLine() + 1
		));

		self::assertStringContainsString(
			'Schedule::scrub_participant_revisions_for_delete( $id )',
			$source
		);
		self::assertStringContainsString(
			'Support_Roster::scrub_participant_revisions_for_delete( $id )',
			$source
		);
		self::assertStringContainsString(
			'Service_Schedule::scrub_participant_revisions_for_delete( $id )',
			$source
		);
		self::assertStringContainsString("'supportRevisionIdsScrubbed'", $source);
		self::assertStringContainsString("'serviceScheduleRevisionIdsScrubbed'", $source);

		$participantSource = (string) file_get_contents($deleteRow->getFileName());
		self::assertStringContainsString(
			"+ count( \$result['supportRevisionIdsScrubbed'] )",
			$participantSource
		);
		self::assertStringContainsString(
			'+ count( $support_revision_ids_scrubbed )',
			$participantSource
		);
		self::assertStringContainsString(
			"+ count( \$result['serviceScheduleRevisionIdsScrubbed'] )",
			$participantSource
		);
		self::assertStringContainsString(
			'+ count( $service_schedule_revision_ids_scrubbed )',
			$participantSource
		);
	}

	public function test_delete_scrubs_only_the_participant_from_saved_schedule_versions(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$weeks = array(
			array(
				'id' => 'week-1',
				'week_date' => '2026-07-09',
				'bible_reading' => 'Jeremiah 13-15',
				'month' => 7,
				'year' => 2026,
			),
		);
		$parts = array(
			array('id' => 'part-1', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 1, 'title' => 'Bible Reading'),
			array('id' => 'part-2', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 2, 'title' => 'Following Up'),
		);
		$revisionAssignments = array(
			self::revisionAssignment('saved-1', 'revision-1', 'person-1', 'part-1'),
			self::revisionAssignment('saved-2', 'revision-1', 'person-2', 'part-2'),
		);
		$hashes = self::scheduleHashes($weeks, $parts, $revisionAssignments);
		$this->db->revisions[] = array(
			'id' => 'revision-1',
			'month' => 7,
			'year' => 2026,
			'action' => 'before_reset',
			'assignment_count' => 2,
			'structure_hash' => $hashes['structureHash'],
			'state_token' => $hashes['stateToken'],
			'restored_from_revision_id' => null,
			'created_at' => '2026-07-25 12:00:00',
		);
		$this->db->revisionAssignments = $revisionAssignments;

		Participants::delete('person-1');

		self::assertArrayNotHasKey('person-1', $this->db->participants);
		self::assertSame(array('person-2'), array_column($this->db->revisionAssignments, 'participant_id'));
		self::assertSame(1, $this->db->revisions[0]['assignment_count']);
		self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $this->db->revisions[0]['state_token']);
		self::assertNotSame($hashes['stateToken'], $this->db->revisions[0]['state_token']);
		$integrity = new ReflectionMethod(Schedule::class, 'assert_revision_integrity');
		$integrity->invoke(
			null,
			$this->db->revisions[0],
			$this->db->revisionAssignments,
			array('weeks' => $weeks, 'parts' => $parts)
		);
		self::assertSame(
			1,
			json_decode((string) $this->db->auditRows[0]['metadata'], true)['revision_count']
		);
	}

	public function test_delete_scrubs_lifetime_revision_history_in_bounded_batches(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		for ($index = 1; $index <= 101; ++$index) {
			$revisionId = sprintf('revision-%03d', $index);
			$this->db->revisions[] = array(
				'id' => $revisionId,
				'month' => (($index - 1) % 12) + 1,
				'year' => 2020 + intdiv($index - 1, 12),
				'action' => 'before_reset',
				'assignment_count' => 1,
				'structure_hash' => str_repeat('a', 64),
				'state_token' => str_repeat('b', 64),
				'restored_from_revision_id' => null,
				'created_at' => '2026-07-25 12:00:00',
			);
			$this->db->revisionAssignments[] = self::revisionAssignment(
				'saved-' . $index,
				$revisionId,
				'person-1',
				'part-' . $index
			);
		}

		Participants::delete('person-1');

		self::assertSame(array(), $this->db->revisionAssignments);
		self::assertSame(array(0), array_values(array_unique(array_column($this->db->revisions, 'assignment_count'))));
		self::assertSame(
			101,
			json_decode((string) $this->db->auditRows[0]['metadata'], true)['revision_count']
		);
		self::assertGreaterThanOrEqual(
			3,
			count(
				array_filter(
					$this->db->queries,
					static fn (string $query): bool =>
						str_contains($query, '`wp_clm_schedule_revision_assignments`')
						&& str_contains($query, "participant_id = 'person-1'")
						&& str_contains($query, 'LIMIT 100')
				)
			)
		);
	}

	public function test_bulk_delete_counts_each_scrubbed_revision_once(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-2'] = self::participant('person-2', 1);
		$this->db->revisions[] = array(
			'id' => 'revision-1',
			'month' => 7,
			'year' => 2026,
			'action' => 'before_reset',
			'assignment_count' => 3,
			'structure_hash' => str_repeat('a', 64),
			'state_token' => str_repeat('b', 64),
			'restored_from_revision_id' => null,
			'created_at' => '2026-07-25 12:00:00',
		);
		$this->db->revisionAssignments = array(
			self::revisionAssignment('saved-1', 'revision-1', 'person-1', 'part-1'),
			self::revisionAssignment('saved-2', 'revision-1', 'person-2', 'part-2'),
			self::revisionAssignment('saved-3', 'revision-1', 'person-3', 'part-3'),
		);

		$result = Participants::bulk(array('ids' => array('person-1', 'person-2'), 'operation' => 'delete'));

		self::assertSame(array('deleted' => 2), $result);
		self::assertSame(array('person-3'), array_column($this->db->revisionAssignments, 'participant_id'));
		self::assertSame(1, $this->db->revisions[0]['assignment_count']);
		self::assertSame(
			1,
			json_decode((string) $this->db->auditRows[0]['metadata'], true)['revision_count']
		);
		$groupLocks = array_keys(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, 'primary_participant_id,assistant_participant_id') && str_contains($query, 'FOR UPDATE')
		));
		$participantLocks = array_keys(array_filter(
			$this->db->queries,
			static fn (string $query): bool => str_contains($query, 'SELECT id, group_id FROM `wp_clm_participants`') && str_contains($query, 'FOR UPDATE')
		));
		self::assertCount(1, $groupLocks, 'Bulk delete must lock the group collection only once.');
		self::assertCount(2, $participantLocks);
		self::assertLessThan($participantLocks[0], $groupLocks[0], 'Bulk delete must lock groups before its first participant.');
	}

	public function test_mandatory_summary_audit_failure_rolls_back_every_bulk_write(): void {
		$this->db->scopes = array(1);
		$this->db->participants['person-1'] = self::participant('person-1', 1);
		$this->db->participants['person-2'] = self::participant('person-2', 1);
		$this->db->failAudit = true;

		try {
			Participants::bulk(
				array(
					'ids' => array('person-1', 'person-2'),
					'operation' => 'update',
					'patch' => array('isExcludedFromMeetingParts' => true, 'recommendationPercentage' => 25),
				)
			);
			self::fail('Expected the mandatory audit failure to reject the batch.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit trail', $error->getMessage());
		}

		self::assertSame(0, $this->db->participants['person-1']['is_excluded_from_meeting_parts']);
		self::assertSame(0, $this->db->participants['person-2']['is_excluded_from_meeting_parts']);
		self::assertSame(100, $this->db->participants['person-1']['recommendation_percentage']);
		self::assertSame(100, $this->db->participants['person-2']['recommendation_percentage']);
		self::assertSame(array(), $this->db->auditRows);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	/** @param list<string> $participantIds @param list<int> $groups */
	private function stageParticipantReview(array $participantIds, array $groups, int $defaultGroup): void {
		Db::transaction(
			static fn (): array => Migration_State::stage(str_repeat('a', 64), $groups, $defaultGroup, $participantIds)
		);
	}

	/** @return array<string,mixed> */
	private static function participant(string $id, int $groupId, string $notes = ''): array {
		return array(
			'id' => $id,
			'group_id' => $groupId,
			'first_name' => 'Test',
			'last_name' => 'Participant',
			'gender' => 'M',
			'rating' => 1,
			'active' => 1,
			'is_baptized' => 1,
			'is_excluded_from_meeting_parts' => 0,
			'recommendation_percentage' => 100,
			'notes' => $notes,
			'away_periods' => '[]',
			'private_payload_encrypted' => null,
			'updated_at' => '2026-07-13 00:00:00',
		);
	}

	/**
	 * @param list<array<string,mixed>> $weeks
	 * @param list<array<string,mixed>> $parts
	 * @param list<array<string,mixed>> $revisionAssignments
	 * @return array{structureHash:string,stateToken:string}
	 */
	private static function scheduleHashes(array $weeks, array $parts, array $revisionAssignments): array {
		$assignments = array_map(
			static fn (array $row): array => array(
				'meeting_part_id' => $row['meeting_part_id'],
				'participant_id' => $row['participant_id'],
				'group_id' => $row['group_id'],
				'role' => $row['role'],
				'created_by' => $row['assignment_created_by'],
				'created_at' => $row['assignment_created_at'],
				'updated_at' => $row['assignment_updated_at'],
			),
			$revisionAssignments
		);
		$hashes = new ReflectionMethod(Schedule::class, 'month_state_hashes');
		/** @var array{structureHash:string,stateToken:string} $result */
		$result = $hashes->invoke(null, $weeks, $parts, $assignments);
		return $result;
	}

	/** @return array<string,mixed> */
	private static function revisionAssignment(string $id, string $revisionId, string $participantId, string $partId): array {
		return array(
			'id' => $id,
			'revision_id' => $revisionId,
			'assignment_id' => 'assignment-' . $id,
			'meeting_part_id' => $partId,
			'participant_id' => $participantId,
			'group_id' => 1,
			'role' => 'student',
			'assignment_created_by' => 1,
			'assignment_created_at' => '2026-07-01 12:00:00',
			'assignment_updated_at' => null,
		);
	}
}
