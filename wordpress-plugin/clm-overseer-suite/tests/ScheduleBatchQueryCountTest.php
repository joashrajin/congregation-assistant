<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Schedule;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';

/**
 * Query-count and SQL-correctness regression tests for batched last-assigned
 * recomputes and multi-row revision restore inserts on the real plugin schema.
 */
final class ScheduleBatchQueryCountTest extends TestCase {
	use DraftScheduleSite;

	protected function setUp(): void {
		$this->openSite( Capabilities::MANAGE_MEETING_PROGRAM, Capabilities::MANAGE_SUPPORT_ROSTER );
	}

	protected function tearDown(): void {
		$this->closeSite();
	}

	public function test_full_month_reset_and_restore_execute_constant_factor_batch_queries_and_preserve_metadata(): void {
		// Create 5 weeks in April 2030 with 8 parts per week (40 assignments across 40 participants).
		$april_weeks = array(
			'week-apr-1' => 'APRIL 1-7',
			'week-apr-2' => 'APRIL 8-14',
			'week-apr-3' => 'APRIL 15-21',
			'week-apr-4' => 'APRIL 22-28',
			'week-apr-5' => 'APRIL 29-MAY 5',
		);
		foreach ( $april_weeks as $week_id => $label ) {
			$this->week( $week_id, $label, 4 );
		}

		// Prior-month parts in March to verify qualifying vs derived-chairman exclusion on recompute.
		$this->part( 'mar-reading', self::MARCH, 4, 'Bible Reading', 'bibleReading', 'treasures' );
		$this->part( 'mar-opening', self::MARCH, 1, 'Opening Comments', 'openingComments', 'treasures' );
		$this->part( 'mar-chair-talk', self::MARCH, 7, 'Talk by chairman', 'chairmanTalk', 'christianLife' );

		$participant_ids = array();
		for ( $i = 1; $i <= 40; $i++ ) {
			$pid               = sprintf( 'pub-%02d', $i );
			$participant_ids[] = $pid;
			$this->person( $pid, array( 'last_assigned_date' => '2030-03-20 09:00:00' ) );
		}

		// pub-01 has a qualifying assignment in March; pub-02 has only a derived chairman projection in March.
		$this->db->insert(
			'wp_clm_assignments',
			array(
				'id'                          => 'assign-mar-qualifying',
				'meeting_part_id'             => 'mar-reading',
				'participant_id'              => 'pub-01',
				'group_id'                    => 1,
				'classroom'                   => 'main',
				'role'                        => 'student',
				'same_week_conflict_override' => 0,
				'is_draft'                    => 0,
				'created_by'                  => null,
				'created_at'                  => '2030-01-15 10:00:00',
				'updated_at'                  => null,
			)
		);
		$this->db->insert(
			'wp_clm_assignments',
			array(
				'id'                          => 'assign-mar-derived',
				'meeting_part_id'             => 'mar-opening',
				'participant_id'              => 'pub-02',
				'group_id'                    => 1,
				'classroom'                   => 'main',
				'role'                        => 'chairman',
				'same_week_conflict_override' => 0,
				'is_draft'                    => 0,
				'created_by'                  => null,
				'created_at'                  => '2030-01-18 10:00:00',
				'updated_at'                  => null,
			)
		);
		// pub-03 has only the "Talk by chairman" in March, which only follows the chairman.
		$this->db->insert(
			'wp_clm_assignments',
			array(
				'id'                          => 'assign-mar-chair-talk',
				'meeting_part_id'             => 'mar-chair-talk',
				'participant_id'              => 'pub-03',
				'group_id'                    => 1,
				'classroom'                   => 'main',
				'role'                        => 'chairman',
				'same_week_conflict_override' => 0,
				'is_draft'                    => 0,
				'created_by'                  => null,
				'created_at'                  => '2030-01-18 10:00:00',
				'updated_at'                  => null,
			)
		);

		$expected_assignments = array();
		$index                = 0;
		foreach ( array_keys( $april_weeks ) as $week_index => $week_id ) {
			for ( $slot = 1; $slot <= 8; $slot++ ) {
				$part_id = sprintf( 'apr-w%d-p%d', $week_index + 1, $slot );
				$this->part( $part_id, $week_id, $slot, 'Talk ' . $slot, 'talk', 'treasures' );
				$pid         = $participant_ids[ $index ];
				$assign_id   = sprintf( 'apr-assign-%02d', $index + 1 );
				$has_meta    = ( 0 === $index % 2 );
				$created_by  = $has_meta ? self::SITE_USER : null;
				$updated_at  = $has_meta ? sprintf( '2030-03-21 10:%02d:00', $index ) : null;
				$override    = ( 0 === $index % 5 ) ? 1 : 0;
				$created_at  = sprintf( '2030-03-20 09:%02d:00', $index );
				$this->db->insert(
					'wp_clm_assignments',
					array(
						'id'                          => $assign_id,
						'meeting_part_id'             => $part_id,
						'participant_id'              => $pid,
						'group_id'                    => 1,
						'classroom'                   => 'main',
						'role'                        => 'speaker',
						'same_week_conflict_override' => $override,
						'is_draft'                    => 0,
						'created_by'                  => $created_by,
						'created_at'                  => $created_at,
						'updated_at'                  => $updated_at,
					)
				);
				$expected_assignments[ $assign_id ] = array(
					'meeting_part_id'             => $part_id,
					'participant_id'              => $pid,
					'created_by'                  => null === $created_by ? null : (string) $created_by,
					'created_at'                  => $created_at,
					'updated_at'                  => $updated_at,
					'same_week_conflict_override' => (string) $override,
				);
				++$index;
			}
		}

		// 1. Reset full month: recompute must be 1 grouped SELECT + 1 CASE UPDATE (not 2 * 40 = 80).
		$token                = Schedule::month_revisions( 4, 2030 )['stateToken'];
		$this->db->statements = array();
		$reset                = Schedule::reset_month_assignments(
			array(
				'month'         => 4,
				'year'          => 2030,
				'expectedToken' => $token,
			)
		);
		self::assertSame( 40, $reset['removed'] );
		self::assertNotNull( $reset['revisionId'] );

		$reset_recompute_selects = $this->countStatementsMatching( '/SELECT a\.participant_id,\s*MAX\(a\.created_at\) AS last_assigned_date/i' );
		$reset_recompute_updates = $this->countStatementsMatching( '/UPDATE wp_clm_participants SET last_assigned_date = CASE id/i' );
		$reset_serial_updates    = $this->countStatementsMatching( '/UPDATE wp_clm_participants SET last_assigned_date = (?!CASE)/i' );
		self::assertSame( 1, $reset_recompute_selects );
		self::assertSame( 1, $reset_recompute_updates );
		self::assertSame( 0, $reset_serial_updates );

		// Verify recency cache semantics after reset.
		$pub01_last = $this->db->get_var( "SELECT last_assigned_date FROM wp_clm_participants WHERE id = 'pub-01'" );
		$pub02_last = $this->db->get_var( "SELECT last_assigned_date FROM wp_clm_participants WHERE id = 'pub-02'" );
		$pub03_last = $this->db->get_var( "SELECT last_assigned_date FROM wp_clm_participants WHERE id = 'pub-03'" );
		self::assertSame( '2030-01-15 10:00:00', $pub01_last );
		self::assertNull( $pub02_last );
		self::assertNull( $pub03_last );

		// 2. Restore full month: 1 multi-row INSERT + 1 grouped SELECT + 1 CASE UPDATE.
		$this->db->statements = array();
		$restored             = Schedule::restore_month_revision(
			(string) $reset['revisionId'],
			array( 'expectedToken' => $reset['stateToken'] )
		);
		self::assertSame( 40, $restored['restored'] );

		$restore_inserts           = $this->countStatementsMatching( '/INSERT INTO wp_clm_assignments\b/i' );
		$restore_recompute_selects = $this->countStatementsMatching( '/SELECT a\.participant_id,\s*MAX\(a\.created_at\) AS last_assigned_date/i' );
		$restore_recompute_updates = $this->countStatementsMatching( '/UPDATE wp_clm_participants SET last_assigned_date = CASE id/i' );
		$restore_serial_updates    = $this->countStatementsMatching( '/UPDATE wp_clm_participants SET last_assigned_date = (?!CASE)/i' );
		self::assertSame( 1, $restore_inserts );
		self::assertSame( 1, $restore_recompute_selects );
		self::assertSame( 1, $restore_recompute_updates );
		self::assertSame( 0, $restore_serial_updates );

		// Verify every restored assignment preserved exact IDs, nullable metadata, and override flags.
		$rows = $this->db->get_results(
			"SELECT id, meeting_part_id, participant_id, created_by, created_at, updated_at, same_week_conflict_override
			 FROM wp_clm_assignments
			 WHERE id LIKE 'apr-assign-%'
			 ORDER BY id",
			ARRAY_A
		);
		self::assertCount( 40, $rows );
		foreach ( $rows as $row ) {
			$expected = $expected_assignments[ (string) $row['id'] ];
			self::assertSame( $expected['meeting_part_id'], $row['meeting_part_id'] );
			self::assertSame( $expected['participant_id'], $row['participant_id'] );
			self::assertSame( $expected['created_by'], $row['created_by'] );
			self::assertSame( $expected['created_at'], $row['created_at'] );
			self::assertSame( $expected['updated_at'], $row['updated_at'] );
			self::assertSame( $expected['same_week_conflict_override'], $row['same_week_conflict_override'] );
		}

		// Verify recency cache was restored for all participants.
		self::assertSame( '2030-03-20 09:00:00', $this->db->get_var( "SELECT last_assigned_date FROM wp_clm_participants WHERE id = 'pub-01'" ) );
		self::assertSame( '2030-03-20 09:01:00', $this->db->get_var( "SELECT last_assigned_date FROM wp_clm_participants WHERE id = 'pub-02'" ) );
		self::assertSame( '2030-03-20 09:39:00', $this->db->get_var( "SELECT last_assigned_date FROM wp_clm_participants WHERE id = 'pub-40'" ) );

		// 3. Restore a single week revision: 1 multi-row INSERT + 1 recompute SELECT + 1 recompute UPDATE.
		$week_revisions = Schedule::week_revisions( 'week-apr-1' );
		self::assertNotEmpty( $week_revisions['revisions'] );
		$before_restore_week_rev = (string) $week_revisions['revisions'][0]['id'];
		$this->db->statements    = array();
		$week_restored           = Schedule::restore_week_revision(
			'week-apr-1',
			$before_restore_week_rev,
			array( 'expectedToken' => $week_revisions['stateToken'] )
		);
		// Restoring the empty before-restore snapshot clears the 8 assignments without inserting rows,
		// then restoring back inserts all 8 rows in one batch statement.
		self::assertSame( 0, $week_restored['restored'] );
		self::assertNotNull( $week_restored['checkpointRevisionId'] );
		self::assertSame( 1, $this->countStatementsMatching( '/SELECT a\.participant_id,\s*MAX\(a\.created_at\) AS last_assigned_date/i' ) );
		self::assertSame( 1, $this->countStatementsMatching( '/UPDATE wp_clm_participants SET last_assigned_date = CASE id/i' ) );

		$this->db->statements = array();
		$week_restored_back   = Schedule::restore_week_revision(
			'week-apr-1',
			(string) $week_restored['checkpointRevisionId'],
			array( 'expectedToken' => $week_restored['stateToken'] )
		);
		self::assertSame( 8, $week_restored_back['restored'] );
		self::assertSame( 1, $this->countStatementsMatching( '/INSERT INTO wp_clm_assignments\b/i' ) );
		self::assertSame( 1, $this->countStatementsMatching( '/SELECT a\.participant_id,\s*MAX\(a\.created_at\) AS last_assigned_date/i' ) );
		self::assertSame( 1, $this->countStatementsMatching( '/UPDATE wp_clm_participants SET last_assigned_date = CASE id/i' ) );
	}

	public function test_auto_assign_month_batches_participant_locks_and_reuses_week_history(): void {
		$april_weeks = array(
			'week-apr-1' => 'APRIL 1-7',
			'week-apr-2' => 'APRIL 8-14',
			'week-apr-3' => 'APRIL 15-21',
			'week-apr-4' => 'APRIL 22-28',
			'week-apr-5' => 'APRIL 29-MAY 5',
		);
		foreach ( $april_weeks as $week_id => $label ) {
			$this->week( $week_id, $label, 4 );
			$this->part( $week_id . '-p1', $week_id, 1, 'Treasures Talk', 'treasuresTalk', 'treasures' );
			$this->part( $week_id . '-p2', $week_id, 2, 'Spiritual Gems', 'spiritualGems', 'treasures' );
			$this->part( $week_id . '-p3', $week_id, 3, 'Bible Reading', 'bibleReading', 'treasures' );
			$this->part( $week_id . '-p4', $week_id, 4, 'Starting a Conversation', 'startingConversation', 'ministry', true );
			$this->part( $week_id . '-p5', $week_id, 5, 'Living as Christians', 'livingPart', 'christianLife' );
			$this->part( $week_id . '-p6', $week_id, 6, 'Congregation Bible Study', 'cbs', 'christianLife' );
		}

		for ( $i = 1; $i <= 40; $i++ ) {
			$this->person( sprintf( 'pub-%02d', $i ) );
		}

		// 1. Run auto_assign_month() across all 5 weeks and verify bounded SQL counts.
		$token                = Schedule::month_revisions( 4, 2030 )['stateToken'];
		$this->db->statements = array();
		$result               = Schedule::auto_assign_month(
			array(
				'month'         => 4,
				'year'          => 2030,
				'expectedToken' => $token,
			)
		);
		self::assertSame( 35, $result['assigned'] );
		self::assertSame( 0, $result['skipped'] );

		$single_participant_queries = $this->countStatementsMatching( '/FROM wp_clm_participants WHERE id = /i' );
		$batch_lock_queries         = $this->countStatementsMatching( '/SELECT \* FROM wp_clm_participants WHERE id IN \(.*ORDER BY BINARY id FOR UPDATE/is' );
		$three_year_history_scans   = $this->countStatementsMatching( '/SELECT id,week_date,month,year FROM wp_clm_meeting_weeks\s+WHERE year BETWEEN/i' );
		$recency_week_scans         = $this->countStatementsMatching( '/SELECT id,week_date,month,year FROM wp_clm_meeting_weeks ORDER BY year,month,id LIMIT 3001/i' );

		self::assertSame( 0, $single_participant_queries );
		self::assertSame( 5, $batch_lock_queries );
		self::assertSame( 1, $three_year_history_scans );
		self::assertSame( 1, $recency_week_scans );

		$month_assignments = $this->aprilAssignmentsSnapshot();
		self::assertCount( 35, $month_assignments );

		// 2. Reset the month and run standalone week-by-week revisioned_auto_assign()
		// without shared week history to verify identical cross-week assignments.
		Schedule::reset_month_assignments(
			array(
				'month'         => 4,
				'year'          => 2030,
				'expectedToken' => (string) $result['stateToken'],
			)
		);
		foreach ( array_keys( $april_weeks ) as $week_id ) {
			Schedule::revisioned_auto_assign( $week_id );
		}
		self::assertSame( $month_assignments, $this->aprilAssignmentsSnapshot() );
	}

	public function test_with_week_revision_throws_404_on_missing_participant(): void {
		$this->part( 'feb-talk', self::FIRST, 1, 'Treasures Talk', 'treasuresTalk', 'treasures' );

		try {
			Schedule::set_assignment_slot(
				array(
					'meetingPartId' => 'feb-talk',
					'role'          => 'speaker',
					'participantId' => 'missing-publisher',
				)
			);
			self::fail( 'Expected Domain_Error 404 when assigning a missing participant.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 404, $error->status() );
			self::assertSame( 'not_found', $error->error_code() );
		}
	}

	/**
	 * @return array<string,string>
	 */
	private function aprilAssignmentsSnapshot(): array {
		$rows = $this->db->get_results(
			"SELECT a.meeting_part_id, a.classroom, a.role, a.participant_id
			 FROM wp_clm_assignments a
			 INNER JOIN wp_clm_meeting_parts p ON p.id = a.meeting_part_id
			 INNER JOIN wp_clm_meeting_weeks w ON w.id = p.meeting_week_id
			 WHERE w.month = 4 AND w.year = 2030
			 ORDER BY a.meeting_part_id, a.classroom, a.role",
			ARRAY_A
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$key         = $row['meeting_part_id'] . '|' . $row['classroom'] . '|' . $row['role'];
			$out[ $key ] = (string) $row['participant_id'];
		}
		return $out;
	}

	private function part( string $id, string $week, int $number, string $title, string $type, string $section, bool $assistant = false ): void {
		$this->put(
			'meeting_parts',
			array(
				'id'                 => $id,
				'meeting_week_id'    => $week,
				'section'            => $section,
				'part_number'        => $number,
				'title'              => $title,
				'part_type'          => $type,
				'requires_assistant' => $assistant,
			)
		);
	}

	private function countStatementsMatching( string $pattern ): int {
		$count = 0;
		foreach ( $this->db->statements as $statement ) {
			if ( 1 === preg_match( $pattern, $statement ) ) {
				++$count;
			}
		}
		return $count;
	}
}
