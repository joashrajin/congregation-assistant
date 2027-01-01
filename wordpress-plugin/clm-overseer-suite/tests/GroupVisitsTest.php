<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Group_Visits;
use CLM\OverseerSuite\Domain\Shepherding_Calls;
use CLM\OverseerSuite\Group_Visits_Export;
use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;

final class GroupVisitsWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	/** @var array<int,array<string,mixed>> */
	public array $groups = array();
	/** @var array<int,list<int>> */
	public array $userGroups = array();
	/** @var list<array{wp_user_id:int,participant_id:string}> */
	public array $userLinks = array();
	/** @var list<array<string,mixed>> */
	public array $events = array();
	/** @var array<string,array<string,mixed>> */
	public array $visits = array();
	/** @var list<array<string,mixed>> */
	public array $audit = array();
	public int $insert_id = 0;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();
	/** @var array{visits:array<string,array<string,mixed>>,audit:list<array<string,mixed>>}|null */
	private ?array $snapshot = null;

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'gv_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => array_values( $args ),
		);
		return $token;
	}

	public function get_var( string $token ): mixed {
		if ( 'SELECT DATABASE()' === $token ) {
			return 'clm_test';
		}
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'id = %d AND active = 1 AND deleted_at IS NULL LIMIT 1 FOR UPDATE' ) ) {
			$g = $this->groups[ (int) $args[1] ] ?? null;
			return is_array( $g ) && 1 === (int) $g['active'] && null === ( $g['deleted_at'] ?? null ) ? (string) $g['id'] : null;
		}
		if ( str_contains( $query, 'SELECT COUNT(*) FROM %i WHERE end_date >= %s AND start_date <= %s' ) ) {
			$from = (string) $args[1];
			$to   = (string) $args[2];
			return (string) count(
				array_filter(
					$this->visits,
					static fn( array $row ): bool => $row['end_date'] >= $from && $row['start_date'] <= $to
				)
			);
		}
		throw new LogicException( 'Unexpected get_var: ' . $query );
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT og.group_id' ) ) {
			$uid = (int) end( $args );
			return array_values(
				array_filter(
					$this->userGroups[ $uid ] ?? array(),
					fn( int $id ): bool => isset( $this->groups[ $id ] ) && 1 === (int) $this->groups[ $id ]['active'] && null === ( $this->groups[ $id ]['deleted_at'] ?? null )
				)
			);
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id' ) ) {
			$ids = array();
			foreach ( $this->groups as $g ) {
				if ( 1 === (int) $g['active'] && null === ( $g['deleted_at'] ?? null ) && null === ( $g['merged_into_group_id'] ?? null ) ) {
					$ids[] = (string) $g['id'];
				}
			}
			return $ids;
		}
		if ( str_contains( $query, 'primary_participant_id = %s OR assistant_participant_id = %s' ) ) {
			$pid = (string) $args[1];
			$ids = array();
			foreach ( $this->groups as $g ) {
				if ( 1 !== (int) $g['active'] || null !== ( $g['deleted_at'] ?? null ) ) {
					continue;
				}
				if ( ( $g['primary_participant_id'] ?? null ) === $pid || ( $g['assistant_participant_id'] ?? null ) === $pid ) {
					$ids[] = (string) $g['id'];
				}
			}
			return $ids;
		}
		if ( str_contains( $query, 'SELECT wp_user_id FROM %i WHERE participant_id = %s' ) ) {
			$pid = (string) $args[1];
			$out = array();
			foreach ( $this->userLinks as $link ) {
				if ( $link['participant_id'] === $pid ) {
					$out[] = (string) $link['wp_user_id'];
				}
			}
			return $out;
		}
		throw new LogicException( 'Unexpected get_col: ' . $query );
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, mixed $output = ARRAY_A ): ?array {
		unset( $output );
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT v.*, g.label AS group_label FROM %i v' ) ) {
			$row = $this->visits[ (string) $args[2] ] ?? null;
			if ( ! is_array( $row ) ) {
				return null;
			}
			$row['group_label'] = $this->groups[ (int) $row['group_id'] ]['label'] ?? null;
			return $row;
		}
		throw new LogicException( 'Unexpected get_row: ' . $query );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, mixed $output = ARRAY_A ): array {
		unset( $output );
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT id, label FROM %i WHERE id IN' ) ) {
			$ids = array_map( 'intval', array_slice( $args, 1 ) );
			$out = array();
			foreach ( $this->groups as $g ) {
				if ( in_array( (int) $g['id'], $ids, true ) && 1 === (int) $g['active'] && null === ( $g['deleted_at'] ?? null ) ) {
					$out[] = array(
						'id'            => $g['id'],
						'label'         => $g['label'],
						'display_order' => $g['display_order'],
					);
				}
			}
			usort( $out, static fn( array $a, array $b ): int => ( $a['display_order'] <=> $b['display_order'] ) ?: ( $a['id'] <=> $b['id'] ) );
			return $out;
		}
		if ( str_contains( $query, "WHERE type IN ('assembly','convention','circuit-visit')" ) ) {
			$from = (string) $args[1];
			$to   = (string) $args[2];
			$out  = array_values(
				array_filter(
					$this->events,
					static fn( array $ev ): bool => in_array( $ev['type'], array( 'assembly', 'convention', 'circuit-visit' ), true )
						&& $ev['end_date'] >= $from
						&& $ev['start_date'] <= $to
				)
			);
			usort( $out, static fn( array $a, array $b ): int => strcmp( $a['start_date'], $b['start_date'] ) );
			return $out;
		}
		if ( str_contains( $query, 'SELECT group_id, start_date, end_date' ) ) {
			$from = (string) $args[1];
			$to   = (string) $args[2];
			$out  = array();
			foreach ( $this->visits as $row ) {
				if ( in_array( $row['status'], array( 'planned', 'postponed' ), true ) && $row['end_date'] >= $from && $row['start_date'] <= $to ) {
					$out[] = $row;
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'SELECT v.*, g.label AS group_label' ) ) {
			$from        = (string) $args[2];
			$to          = (string) $args[3];
			$limit       = (int) $args[4];
			$active_only = str_contains( $query, 'INNER JOIN' );
			$out         = array();
			foreach ( $this->visits as $row ) {
				$g = $this->groups[ (int) $row['group_id'] ] ?? null;
				if ( $active_only && ( ! is_array( $g ) || 1 !== (int) $g['active'] || null !== ( $g['deleted_at'] ?? null ) ) ) {
					continue;
				}
				if ( ! is_array( $g ) ) {
					$g = array( 'label' => null );
				}
				if ( $row['end_date'] >= $from && $row['start_date'] <= $to ) {
					$row['group_label'] = $g['label'];
					$out[]              = $row;
				}
			}
			usort( $out, static fn( array $a, array $b ): int => strcmp( $a['start_date'], $b['start_date'] ) ?: strcmp( $a['id'], $b['id'] ) );
			return array_slice( $out, 0, $limit );
		}
		if ( str_contains( $query, "WHERE v.status IN ('planned','postponed')" ) || str_contains( $query, "AND v.status IN ('planned','postponed')" ) ) {
			$has_group_filter = str_contains( $query, 'WHERE v.group_id IN' );
			if ( $has_group_filter ) {
				$limit     = (int) array_pop( $args );
				$horizon   = (string) array_pop( $args );
				$today     = (string) array_pop( $args );
				$group_ids = array_map( 'intval', array_slice( $args, 2 ) );
			} else {
				$today     = (string) $args[2];
				$horizon   = (string) $args[3];
				$limit     = (int) $args[4];
				$group_ids = null;
			}
			$out = array();
			foreach ( $this->visits as $row ) {
				$g = $this->groups[ (int) $row['group_id'] ] ?? null;
				if ( ! is_array( $g ) || 1 !== (int) $g['active'] || null !== ( $g['deleted_at'] ?? null ) ) {
					continue;
				}
				if ( null !== $group_ids && ! in_array( (int) $row['group_id'], $group_ids, true ) ) {
					continue;
				}
				if ( ! in_array( $row['status'], array( 'planned', 'postponed' ), true ) ) {
					continue;
				}
				if ( $row['end_date'] >= $today && $row['start_date'] <= $horizon ) {
					$row['group_label'] = $g['label'];
					$out[]              = $row;
				}
			}
			usort( $out, static fn( array $a, array $b ): int => strcmp( $a['start_date'], $b['start_date'] ) ?: strcmp( $a['id'], $b['id'] ) );
			return array_slice( $out, 0, $limit );
		}
		throw new LogicException( 'Unexpected get_results: ' . $query );
	}

	public function query( string $sql ): int {
		if ( 'START TRANSACTION' === $sql || 'START TRANSACTION READ ONLY' === $sql ) {
			$this->snapshot = array(
				'visits' => $this->visits,
				'audit'  => $this->audit,
			);
			return 0;
		}
		if ( 'COMMIT' === $sql ) {
			$this->snapshot = null;
			return 0;
		}
		if ( 'ROLLBACK' === $sql ) {
			if ( null !== $this->snapshot ) {
				$this->visits = $this->snapshot['visits'];
				$this->audit  = $this->snapshot['audit'];
			}
			$this->snapshot = null;
			return 0;
		}
		throw new LogicException( 'Unexpected query: ' . $sql );
	}

	/** @param array<string,mixed> $data @param array<int,string> $format */
	public function insert( string $table, array $data, array $format = array() ): int {
		unset( $format );
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			$this->audit[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_service_overseer_group_visits' ) ) {
			$this->visits[ (string) $data['id'] ] = $data;
			return 1;
		}
		throw new LogicException( 'Unexpected insert: ' . $table );
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update( string $table, array $data, array $where ): int {
		if ( str_ends_with( $table, 'clm_service_overseer_group_visits' ) ) {
			$id = (string) $where['id'];
			if ( ! isset( $this->visits[ $id ] ) ) {
				return 0;
			}
			$this->visits[ $id ] = array_merge( $this->visits[ $id ], $data );
			return 1;
		}
		throw new LogicException( 'Unexpected update: ' . $table );
	}

	/** @param array<string,mixed> $where @param array<int,string> $format */
	public function delete( string $table, array $where, array $format = array() ): int {
		unset( $format );
		if ( str_ends_with( $table, 'clm_service_overseer_group_visits' ) ) {
			$id = (string) $where['id'];
			if ( ! isset( $this->visits[ $id ] ) ) {
				return 0;
			}
			unset( $this->visits[ $id ] );
			return 1;
		}
		throw new LogicException( 'Unexpected delete: ' . $table );
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolve( string $token ): array {
		$entry = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		return array( $entry['query'], $entry['args'] );
	}
}

final class GroupVisitsTest extends TestCase {
	private const COORDINATOR      = 901;
	private const SERVICE_OVERSEER = 902;
	private const SECRETARY        = 903;
	private const GROUP_OVERSEER   = 904;

	private mixed $originalWpdb;
	private string $originalNow;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private GroupVisitsWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->originalWpdb               = $GLOBALS['wpdb'];
		$this->originalNow                = (string) $GLOBALS['clm_test_now'];
		$this->originalUsers              = $GLOBALS['clm_test_users'];
		$GLOBALS['clm_test_now']          = '2026-11-24 09:00:00';
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$this->db                         = new GroupVisitsWpdb();
		$this->db->groups                 = array(
			1 => array( 'id' => 1, 'label' => 'Group 1', 'display_order' => 1, 'active' => 1, 'deleted_at' => null, 'merged_into_group_id' => null, 'primary_participant_id' => 'p-go-1', 'assistant_participant_id' => null ),
			2 => array( 'id' => 2, 'label' => 'Group 2', 'display_order' => 2, 'active' => 1, 'deleted_at' => null, 'merged_into_group_id' => null, 'primary_participant_id' => null, 'assistant_participant_id' => null ),
			3 => array( 'id' => 3, 'label' => 'Group 3', 'display_order' => 3, 'active' => 1, 'deleted_at' => null, 'merged_into_group_id' => null, 'primary_participant_id' => null, 'assistant_participant_id' => null ),
			4 => array( 'id' => 4, 'label' => 'Group 4', 'display_order' => 4, 'active' => 1, 'deleted_at' => null, 'merged_into_group_id' => null, 'primary_participant_id' => 'p-go-4', 'assistant_participant_id' => null ),
		);
		$this->db->userGroups             = array(
			self::COORDINATOR      => array( 1, 2, 3, 4 ),
			self::SERVICE_OVERSEER => array( 1, 2, 3, 4 ),
			self::SECRETARY        => array( 1, 2, 3, 4 ),
			self::GROUP_OVERSEER   => array( 4 ),
		);
		$this->db->userLinks              = array(
			array( 'wp_user_id' => self::SERVICE_OVERSEER, 'participant_id' => 'p-so' ),
			array( 'wp_user_id' => self::SECRETARY, 'participant_id' => 'p-sec' ),
			array( 'wp_user_id' => self::GROUP_OVERSEER, 'participant_id' => 'p-go-wp' ),
		);
		$GLOBALS['wpdb']                                     = $this->db;
		$GLOBALS['clm_test_users'][ self::COORDINATOR ]      = $this->account( self::COORDINATOR, Capabilities::ROLE_COORDINATOR );
		$GLOBALS['clm_test_users'][ self::SERVICE_OVERSEER ] = $this->account( self::SERVICE_OVERSEER, Capabilities::ROLE_SERVICE_OVERSEER );
		$GLOBALS['clm_test_users'][ self::SECRETARY ]        = $this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY );
		$GLOBALS['clm_test_users'][ self::GROUP_OVERSEER ]   = $this->account( self::GROUP_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER );
		$this->signIn( self::SERVICE_OVERSEER );
		$this->fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-group-visits-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Shared contract fixture.
			true,
			64,
			JSON_THROW_ON_ERROR
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset( $GLOBALS['clm_test_uuid_counter'] );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	public function test_schema_routes_and_limits_match_the_fixture(): void {
		self::assertSame( '1.0.95', Installer::SCHEMA_VERSION );
		self::assertSame( 'wp_clm_service_overseer_group_visits', Installer::table( 'service_overseer_group_visits' ) );
		self::assertContains( 'service_overseer_group_visits', Installer::group_owned_tables() );
		$groups_source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Groups.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source contract.
		self::assertStringContainsString( "self::move_versioned_group_rows( 'service_overseer_group_visits', \$source_id, \$target_id, \$now );", $groups_source );

		$limits = $this->fixture['limits'];
		self::assertSame( $limits['maxRangeDays'], Group_Visits::MAX_RANGE_DAYS );
		self::assertSame( $limits['defaultPastDays'], Group_Visits::DEFAULT_PAST_DAYS );
		self::assertSame( $limits['defaultFutureDays'], Group_Visits::DEFAULT_FUTURE_DAYS );
		self::assertSame( $limits['maxSpanDays'], Group_Visits::MAX_SPAN_DAYS );
		self::assertSame( $limits['maxVisits'], Group_Visits::MAX_VISITS );
		self::assertSame( $limits['maxGenerateCount'], Group_Visits::MAX_GENERATE_COUNT );
		self::assertSame( $limits['notesMaxChars'], Group_Visits::NOTES_MAX );
		self::assertSame( $limits['statuses'], Group_Visits::STATUSES );
		self::assertSame( $limits['intervals'], Group_Visits::INTERVALS );
		self::assertSame( $limits['overviewStatuses'], Group_Visits::OVERVIEW_STATUSES );
		self::assertSame( $limits['overviewDays'], Group_Visits::OVERVIEW_DAYS );
		self::assertSame( $limits['overviewMaxVisits'], Group_Visits::OVERVIEW_MAX_VISITS );
		self::assertSame( $limits['reminderRoles'], Group_Visits::REMINDER_ROLES );
		self::assertSame( $this->fixture['routes']['save']['bodyKeys'], Group_Visits::SAVE_KEYS );
		self::assertSame( $this->fixture['routes']['generate']['bodyKeys'], Group_Visits::GENERATE_KEYS );
	}

	public function test_coordinator_and_service_overseer_manage_visits_while_others_are_refused(): void {
		$this->signIn( self::SERVICE_OVERSEER );
		self::assertTrue( Group_Visits::can_manage_current_user() );
		self::assertTrue( Shepherding_Calls::screen_permission() );

		$this->signIn( self::COORDINATOR );
		self::assertTrue( Group_Visits::can_manage_current_user() );
		self::assertTrue( Shepherding_Calls::screen_permission() );

		foreach ( array( self::SECRETARY, self::GROUP_OVERSEER ) as $uid ) {
			$this->signIn( $uid );
			self::assertFalse( Group_Visits::can_manage_current_user() );
			try {
				Group_Visits::bundle();
				self::fail( 'Expected 403 group_visits_forbidden' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status() );
				self::assertSame( 'group_visits_forbidden', $error->error_code() );
			}
		}
	}

	public function test_crud_encrypted_notes_and_optimistic_locking(): void {
		$this->signIn( self::COORDINATOR );
		$created = Group_Visits::save(
			array(
				'groupId'   => 4,
				'startDate' => '2026-12-05',
				'endDate'   => '2026-12-06',
				'status'    => 'planned',
				'notes'     => 'Private preparation note',
			)
		);
		self::assertSame( 1, $created['rowVersion'] );
		self::assertSame( 'Group 4', $created['groupName'] );
		self::assertSame( 'Private preparation note', $created['notes'] );
		// Stored notes are encrypted and never plain text.
		$stored = $this->db->visits[ $created['id'] ];
		self::assertNotEmpty( $stored['notes_encrypted'] );
		self::assertStringNotContainsString( 'Private preparation note', (string) $stored['notes_encrypted'] );

		// Service Overseer updates status and clears notes.
		$this->signIn( self::SERVICE_OVERSEER );
		$updated = Group_Visits::save(
			array(
				'id'         => $created['id'],
				'rowVersion' => 1,
				'status'     => 'completed',
				'notes'      => '',
			)
		);
		self::assertSame( 2, $updated['rowVersion'] );
		self::assertSame( 'completed', $updated['status'] );
		self::assertNull( $updated['notes'] );

		// Stale row version is refused.
		try {
			Group_Visits::save(
				array(
					'id'         => $created['id'],
					'rowVersion' => 1,
					'status'     => 'postponed',
				)
			);
			self::fail( 'Expected 409 stale_row' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'stale_row', $error->error_code() );
		}

		// Delete succeeds with current rowVersion.
		Group_Visits::delete( $created['id'], array( 'rowVersion' => 2 ) );
		self::assertSame( array(), $this->db->visits );
	}

	public function test_generate_rotation_skips_congregation_events_and_saves_atomically(): void {
		$this->db->events[] = array(
			'id'         => 'ev-assembly-jan',
			'type'       => 'assembly',
			'label'      => 'Circuit Assembly',
			'start_date' => '2027-01-02',
			'end_date'   => '2027-01-03',
		);

		// Preview does not write rows.
		$preview = Group_Visits::generate(
			array(
				'startDate'              => '2026-12-05',
				'interval'               => 'monthly',
				'count'                  => 4,
				'groupIds'               => array( 4, 3, 2, 1 ),
				'skipCongregationEvents' => true,
				'save'                   => false,
			)
		);
		self::assertFalse( $preview['saved'] );
		self::assertCount( 4, $preview['visits'] );
		self::assertSame( array(), $this->db->visits );
		self::assertSame( 4, $preview['visits'][0]['groupId'] );
		self::assertSame( '2026-12-05', $preview['visits'][0]['startDate'] );
		self::assertSame( '2026-12-06', $preview['visits'][0]['endDate'] );
		// January 2027 1st weekend (2027-01-02) clashed with Circuit Assembly -> shifted to 2027-01-09.
		self::assertSame( 3, $preview['visits'][1]['groupId'] );
		self::assertSame( '2027-01-09', $preview['visits'][1]['startDate'] );
		self::assertSame( '2027-01-10', $preview['visits'][1]['endDate'] );
		self::assertCount( 1, $preview['skippedEvents'] );
		self::assertSame( 'Circuit Assembly', $preview['skippedEvents'][0]['label'] );

		// Save persists all 4 visits.
		$saved = Group_Visits::generate(
			array(
				'startDate'              => '2026-12-05',
				'interval'               => 'monthly',
				'count'                  => 4,
				'groupIds'               => array( 4, 3, 2, 1 ),
				'skipCongregationEvents' => true,
				'save'                   => true,
			)
		);
		self::assertTrue( $saved['saved'] );
		self::assertCount( 4, $this->db->visits );
		self::assertSame( array(), $saved['alreadyPlanned'] );

		// Generating the same rotation again adds nothing: every group already
		// has a planned visit on those dates, and the answer says so.
		$again = Group_Visits::generate(
			array(
				'startDate'              => '2026-12-05',
				'interval'               => 'monthly',
				'count'                  => 4,
				'groupIds'               => array( 4, 3, 2, 1 ),
				'skipCongregationEvents' => true,
				'save'                   => true,
			)
		);
		self::assertTrue( $again['saved'] );
		self::assertSame( array(), $again['visits'] );
		self::assertCount( 4, $again['alreadyPlanned'] );
		self::assertSame( '2027-01-09', $again['alreadyPlanned'][1]['startDate'] );
		self::assertCount( 4, $this->db->visits );
	}

	public function test_generate_keeps_the_interval_after_a_skipped_event(): void {
		$this->db->events[] = array(
			'id'         => 'ev-cv-dec',
			'type'       => 'circuit-visit',
			'label'      => 'Circuit overseer visit',
			'start_date' => '2026-12-15',
			'end_date'   => '2026-12-20',
		);
		$preview = Group_Visits::generate(
			array(
				'startDate' => '2026-12-05',
				'interval'  => 'every_2_weeks',
				'count'     => 4,
				'groupIds'  => array( 1, 2, 3, 4 ),
			)
		);
		// 19 Dec clashes and moves to 26 Dec; the later visits stay two weeks apart.
		self::assertSame(
			array( '2026-12-05', '2026-12-26', '2027-01-09', '2027-01-23' ),
			array_column( $preview['visits'], 'startDate' )
		);
	}

	public function test_generate_refuses_when_no_free_weekend_is_near(): void {
		foreach ( array( '2026-12-05', '2026-12-12', '2026-12-19', '2026-12-26', '2027-01-02' ) as $index => $saturday ) {
			$this->db->events[] = array(
				'id'         => 'ev-' . $index,
				'type'       => 'convention',
				'label'      => 'Convention ' . $index,
				'start_date' => $saturday,
				'end_date'   => $saturday,
			);
		}
		try {
			Group_Visits::generate(
				array(
					'startDate' => '2026-12-05',
					'count'     => 1,
				)
			);
			self::fail( 'Expected 409 no_free_date' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'no_free_date', $error->error_code() );
		}
	}

	public function test_bundle_lists_an_inactive_groups_visits(): void {
		$created = Group_Visits::save(
			array(
				'groupId'   => 2,
				'startDate' => '2026-12-12',
				'endDate'   => '2026-12-13',
			)
		);
		$this->db->groups[2]['active'] = 0;
		$bundle                        = Group_Visits::bundle();
		self::assertSame( array( $created['id'] ), array_column( $bundle['visits'], 'id' ) );
		self::assertSame( 'Group 2', $bundle['visits'][0]['groupName'] );
		self::assertNotContains( 2, array_column( $bundle['groups'], 'id' ) );
		// It can still be removed.
		Group_Visits::delete( $created['id'], array( 'rowVersion' => 1 ) );
		self::assertSame( array(), $this->db->visits );
	}

	public function test_overview_audience_and_reminders_never_leak_notes(): void {
		Group_Visits::save(
			array(
				'groupId'   => 4,
				'startDate' => '2026-12-05',
				'endDate'   => '2026-12-06',
				'status'    => 'planned',
				'notes'     => 'Secret note for Group 4',
			)
		);
		Group_Visits::save(
			array(
				'groupId'   => 1,
				'startDate' => '2027-01-16',
				'endDate'   => '2027-01-17',
				'status'    => 'planned',
				'notes'     => 'Secret note for Group 1',
			)
		);
		// Cancelled visit is excluded from Overview.
		Group_Visits::save(
			array(
				'groupId'   => 4,
				'startDate' => '2027-02-13',
				'endDate'   => '2027-02-14',
				'status'    => 'cancelled',
			)
		);

		// Regular publisher in Group 4 sees only Group 4's planned visit, no reminders, no notes.
		$pub = Group_Visits::overview_for_participant( 'p-pub-4', 4, '2026-11-24' );
		self::assertCount( 1, $pub );
		self::assertSame( 4, $pub[0]['groupId'] );
		self::assertTrue( $pub[0]['forOwnGroup'] );
		self::assertSame( array(), $pub[0]['reminders'] );
		self::assertArrayNotHasKey( 'notes', $pub[0] );

		// Group Overseer of Group 4 (primary_participant_id) gets group_overseer reminder.
		$go = Group_Visits::overview_for_participant( 'p-go-4', 4, '2026-11-24' );
		self::assertCount( 1, $go );
		self::assertSame( array( Group_Visits::REMINDER_GROUP_OVERSEER ), $go[0]['reminders'] );

		// Secretary sees ALL groups with the secretary reminder.
		$sec = Group_Visits::overview_for_participant( 'p-sec', 2, '2026-11-24' );
		self::assertCount( 2, $sec );
		self::assertSame( array( Group_Visits::REMINDER_SECRETARY ), $sec[0]['reminders'] );
		self::assertSame( array( Group_Visits::REMINDER_SECRETARY ), $sec[1]['reminders'] );

		// Service Overseer sees ALL groups (because he conducts every visit).
		$so = Group_Visits::overview_for_participant( 'p-so', 2, '2026-11-24' );
		self::assertCount( 2, $so );
		self::assertSame( array(), $so[0]['reminders'] );
		self::assertSame( array(), $so[1]['reminders'] );
	}

	public function test_notice_board_export_html_and_date_formatting(): void {
		self::assertSame( '05 – 06 December 2026', Group_Visits_Export::date_range_label( '2026-12-05', '2026-12-06' ) );
		self::assertSame( '05 December 2026', Group_Visits_Export::date_range_label( '2026-12-05', '2026-12-05' ) );
		self::assertSame( '30 November – 01 December 2026', Group_Visits_Export::date_range_label( '2026-11-30', '2026-12-01' ) );
		self::assertSame( 'clm-group-visits-2026-12-to-2027-03.pdf', Group_Visits_Export::file_name( '2026-12-05', '2027-03-14' ) );

		$html = Group_Visits_Export::html(
			'Northbridge Congregation',
			array(
				array(
					'id'        => 'gv-1',
					'groupId'   => 4,
					'groupName' => 'Group 4',
					'startDate' => '2026-12-05',
					'endDate'   => '2026-12-06',
					'status'    => 'planned',
				),
			)
		);
		self::assertStringContainsString( 'Northbridge Congregation', $html );
		self::assertStringContainsString( 'Group Visits', $html );
		self::assertStringContainsString( 'Group 4', $html );
		self::assertStringContainsString( '05 – 06 December 2026', $html );
		self::assertStringContainsString( 'NOTE TO GROUP OVERSEERS', $html );
		self::assertStringContainsString( 'Secretary', $html );
	}

	public function test_mobile_schedule_pdf_streams_binary_once_on_its_exact_route_with_rate_limit(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertSame(
			1,
			preg_match( "/'\\/group-visits\\/schedule-pdf',\\s*'GET',\\s*'schedule:read',/", $routes ),
			'Group visits PDF uses existing schedule:read scope.'
		);
		self::assertStringContainsString(
			"Mobile::group_visits_schedule_pdf( \$request->get_param( 'from' ), \$request->get_param( 'to' ) )",
			$routes
		);

		$mobile  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		$handler = substr( $mobile, (int) strpos( $mobile, 'public static function group_visits_schedule_pdf(' ) );
		self::assertStringContainsString( 'Group_Visits_Export::build( $from, $to );', $handler );
		self::assertStringContainsString( "'mobile.group_visits.schedule_pdf'", $handler );
		self::assertLessThan(
			strpos( $handler, 'Group_Visits_Export::build(' ),
			strpos( $handler, 'self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device[\'id\'] ), self::REPORT_PDF_LIMIT )' ),
			'The PDF rate-limit allowance is spent before rendering starts.'
		);

		$binary   = new ReflectionProperty( \CLM\OverseerSuite\Mobile::class, 'binary_response' );
		$owner    = new ReflectionProperty( \CLM\OverseerSuite\Mobile::class, 'binary_response_owner' );
		$bytes    = "%PDF-1.7\ngroup-visits\n%%EOF";
		$response = new WP_REST_Response( null, 200 );
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		try {
			$served = \CLM\OverseerSuite\Mobile::remove_mobile_cors_headers(
				false,
				$response,
				new WP_REST_Request( 'GET', '/clm-mobile/v1/group-visits/schedule-pdf' ),
				null
			);
			$output = ob_get_clean();
		} catch ( Throwable $error ) {
			ob_end_clean();
			$binary->setValue( null, null );
			$owner->setValue( null, null );
			throw $error;
		}
		self::assertTrue( $served );
		self::assertSame( $bytes, $output );
		self::assertNull( $binary->getValue() );

		// Pending bytes are never echoed for other group-visits routes.
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		self::assertFalse(
			\CLM\OverseerSuite\Mobile::remove_mobile_cors_headers(
				false,
				$response,
				new WP_REST_Request( 'GET', '/clm-mobile/v1/group-visits' ),
				null
			)
		);
		self::assertSame( '', ob_get_clean() );
		self::assertNull( $binary->getValue() );
	}

	private function signIn( int $user_id ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	private function account( int $id, string $role ): WP_User {
		$caps = array( $role => true );
		foreach ( Capabilities::all() as $cap ) {
			$caps[ $cap ] = in_array( $cap, Capabilities::role_defaults( $role ), true );
		}
		return new WP_User( $id, array( $role ), $caps );
	}
}
