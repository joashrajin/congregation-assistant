<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DatabaseScalingTest extends TestCase {
	public function test_unfiltered_schedule_lists_select_the_newest_bounded_window(): void {
		$plugin = dirname(__DIR__);
		$schedule = (string) file_get_contents($plugin . '/includes/Domain/Schedule.php');
		$support = (string) file_get_contents($plugin . '/includes/Domain/Support_Roster.php');

		self::assertStringContainsString(
			'ORDER BY year DESC,month DESC,week_date DESC,id DESC LIMIT 1000',
			$schedule
		);
		self::assertStringContainsString(
			'ORDER BY w.year DESC,w.month DESC,w.week_date DESC,w.id DESC LIMIT 1000',
			$support
		);
		self::assertStringContainsString(
			'self::sort_week_rows( $rows )',
			$schedule
		);
		self::assertStringContainsString(
			'Schedule::sort_week_rows( $week_rows )',
			$support
		);
	}

	public function test_event_list_selects_newest_rows_then_restores_chronological_order(): void {
		$events = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Events.php');

		self::assertStringContainsString(
			'ORDER BY start_date DESC,end_date DESC,id DESC LIMIT 1000',
			$events
		);
		self::assertStringContainsString(
			'$date_order = strcmp( (string) $a[\'start_date\'], (string) $b[\'start_date\'] );',
			$events
		);
		self::assertStringContainsString(
			'$label_order = strcmp( (string) $a[\'label\'], (string) $b[\'label\'] );',
			$events
		);
		self::assertStringNotContainsString(
			'ORDER BY start_date, label LIMIT 1000',
			$events
		);
	}

	public function test_public_session_cleanup_is_bounded_and_deterministic_on_every_path(): void {
		$forms = (string) file_get_contents(dirname(__DIR__) . '/includes/Public_Forms.php');

		self::assertStringContainsString(
			'(expires_at <= %s OR consumed_at IS NOT NULL) ORDER BY expires_at,id LIMIT 100',
			$forms
		);
		self::assertStringContainsString(
			'WHERE expires_at < %s ORDER BY expires_at,id LIMIT 100',
			$forms
		);
	}

	/** Runs the overview's own SQL against real rows: ties, moved groups and omitted territories. */
	public function test_territory_overview_reports_each_territory_latest_assignment(): void {
		$previous = $GLOBALS['wpdb'];
		$sqlite   = new SQLite3( ':memory:' );
		$sqlite->exec( 'CREATE TABLE wp_clm_territories (id TEXT PRIMARY KEY, status TEXT, is_exception INTEGER)' );
		$sqlite->exec( 'CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, display_name TEXT)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_territory_assignments (id TEXT PRIMARY KEY, territory_id TEXT, group_id INTEGER, participant_id TEXT, assignee_type TEXT, overseer_user_id INTEGER, overseer_name TEXT, allocation_purpose TEXT, service_year TEXT, date_assigned TEXT, date_completed TEXT)' );
		$sqlite->exec( "INSERT INTO wp_users VALUES (10, 'Account Name')" );
		$sqlite->exec( "INSERT INTO wp_clm_territories VALUES ('tie','active',0), ('account','active',0), ('moved','active',0), ('never','active',0), ('retired','inactive',0), ('exception','active',1), ('personal','active',0), ('returned','active',0), ('personal-tie','active',0), ('personal-then-group','active',0)" );
		$insert = static function ( string $id, string $territory, int $group, ?int $user, string $name, string $date, ?string $publisher = null, ?string $returned = null ) use ( $sqlite ): void {
			$user_sql      = null === $user ? 'NULL' : (string) $user;
			$publisher_sql = null === $publisher ? 'NULL' : "'$publisher'";
			$type          = null === $publisher ? 'overseer' : 'publisher';
			$returned_sql  = null === $returned ? 'NULL' : "'$returned'";
			$sqlite->exec( "INSERT INTO wp_clm_territory_assignments VALUES ('$id','$territory',$group,$publisher_sql,'$type',$user_sql,'$name','field_service','2030','$date',$returned_sql)" );
		};
		// Same newest date twice: the higher id wins, whatever order the rows were saved in.
		$insert( 'b', 'tie', 1, null, 'Higher id', '2029-12-31' );
		$insert( 'a', 'tie', 1, null, 'Lower id', '2029-12-31' );
		$insert( 'z', 'tie', 1, null, 'Older', '2029-01-01' );
		$insert( 'c', 'account', 2, 10, 'Typed Name', '2030-01-01' );
		// The newest assignment is in another group, so the older one must not stand in for it.
		$insert( 'd', 'moved', 1, null, 'Old group', '2028-01-01' );
		$insert( 'e', 'moved', 9, null, 'New group', '2029-01-01' );
		$insert( 'f', 'retired', 1, null, 'Retired', '2030-01-01' );
		$insert( 'g', 'exception', 1, null, 'Exception', '2030-01-01' );
		// A card held by one publisher is stored under the card's group with the publisher's name.
		$insert( 'h', 'personal', 1, 10, 'Group Overseer', '2029-01-01', null, '2029-03-01' );
		$insert( 'i', 'personal', 1, null, 'Ann Publisher', '2030-02-01', 'p-ann' );
		// A returned personal card is still the latest assignment.
		$insert( 'j', 'returned', 2, null, 'Bob Publisher', '2030-02-01', 'p-bob', '2030-03-01' );
		// Same day, a publisher and an overseer: the higher id wins, whoever holds it.
		$insert( 'k', 'personal-tie', 2, null, 'Cat Publisher', '2030-04-01', 'p-cat', '2030-04-01' );
		$insert( 'l', 'personal-tie', 2, 10, 'Typed Name', '2030-04-01' );
		$insert( 'm', 'personal-then-group', 1, null, 'Dan Publisher', '2029-05-01', 'p-dan', '2029-06-01' );
		$insert( 'n', 'personal-then-group', 1, null, 'Group 1', '2030-05-01' );

		$GLOBALS['wpdb'] = new class( $sqlite ) {
			public string $prefix     = 'wp_';
			public string $users      = 'wp_users';
			public string $last_error = '';

			public function __construct( private SQLite3 $sqlite ) {}

			public function prepare( string $query, mixed ...$args ): string {
				return (string) preg_replace_callback(
					'/%[ids]/',
					static function ( array $token ) use ( &$args ): string {
						$value = array_shift( $args );
						return '%i' === $token[0] ? (string) $value : ( '%d' === $token[0] ? (string) (int) $value : "'" . SQLite3::escapeString( (string) $value ) . "'" );
					},
					$query
				);
			}

			/** @return list<array<string,mixed>> */
			public function get_results( string $query, string $output ): array {
				$result = $this->sqlite->query( $query );
				$rows   = array();
				while ( false !== ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) ) {
					$rows[] = $row;
				}
				return $rows;
			}
		};

		try {
			$state = ( new ReflectionMethod( \CLM\OverseerSuite\Domain\Territories::class, 'overview_assignment_state' ) )->invoke( null, array( 1, 2 ), '2030' );
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		$latest = array_map( static fn( array $item ): array => array( $item['lastAssigned'], $item['lastOverseer'] ), $state );
		self::assertSame( array( '2029-12-31', 'Higher id' ), $latest['tie'] );
		self::assertSame( array( '2030-01-01', 'Account Name' ), $latest['account'] );
		self::assertSame( array( null, null ), $latest['moved'] );
		self::assertSame( array( '2030-02-01', 'Ann Publisher' ), $latest['personal'] );
		self::assertTrue( $state['personal']['isCurrentlyAssigned'] );
		self::assertSame( array( '2030-02-01', 'Bob Publisher' ), $latest['returned'] );
		self::assertFalse( $state['returned']['isCurrentlyAssigned'] );
		self::assertSame( '2030-03-01', $state['returned']['lastCompleted'] );
		self::assertSame( array( '2030-04-01', 'Account Name' ), $latest['personal-tie'] );
		self::assertSame( array( '2030-05-01', 'Group 1' ), $latest['personal-then-group'] );
		self::assertArrayNotHasKey( 'never', $state );
		self::assertArrayNotHasKey( 'retired', $state );
		self::assertArrayNotHasKey( 'exception', $state );
	}

	/** Verifies Move_Out reminder queries use indexed branches instead of cross-table OR joins. */
	public function test_move_out_reminders_use_indexed_branch_queries_without_cross_table_or_joins(): void {
		$move_out = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Move_Out.php' );

		self::assertStringNotContainsString( 'a.conductor_participant_id = %s OR r.participant_id IS NOT NULL', $move_out );
		self::assertStringNotContainsString( "OR (a.assignee_type = 'overseer' AND l.participant_id IS NOT NULL)", $move_out );
		self::assertStringNotContainsString( 'v.id IS NOT NULL OR h.id IS NOT NULL OR c.household_participant_id = %s', $move_out );

		$previous = $GLOBALS['wpdb'];
		$sqlite   = new SQLite3( ':memory:' );
		$sqlite->exec( 'CREATE TABLE wp_clm_groups (id INTEGER PRIMARY KEY, label TEXT)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_field_service_meeting_arrangements (id TEXT PRIMARY KEY, group_id INTEGER, weekday INTEGER, meeting_type TEXT, repeat_kind TEXT, month_week INTEGER, start_time TEXT, conductor_participant_id TEXT)' );
		$sqlite->exec( 'CREATE INDEX idx_fsma_conductor ON wp_clm_field_service_meeting_arrangements (conductor_participant_id)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_field_service_meeting_rotations (arrangement_id TEXT, position INTEGER, participant_id TEXT, PRIMARY KEY (arrangement_id, position))' );
		$sqlite->exec( 'CREATE INDEX idx_fsmr_participant ON wp_clm_field_service_meeting_rotations (participant_id)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_field_service_meeting_occurrences (id TEXT PRIMARY KEY, occurrence_date TEXT, start_time TEXT, group_id INTEGER, status TEXT, meeting_type TEXT, conductor_participant_id TEXT)' );
		$sqlite->exec( 'CREATE INDEX idx_fsmo_conductor ON wp_clm_field_service_meeting_occurrences (conductor_participant_id)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_territories (id TEXT PRIMARY KEY, number INTEGER, locality TEXT)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_territory_assignments (id TEXT PRIMARY KEY, territory_id TEXT, participant_id TEXT, assignee_type TEXT, overseer_user_id INTEGER, date_assigned TEXT, date_completed TEXT)' );
		$sqlite->exec( 'CREATE INDEX idx_ta_participant ON wp_clm_territory_assignments (participant_id)' );
		$sqlite->exec( 'CREATE INDEX idx_ta_overseer ON wp_clm_territory_assignments (overseer_user_id)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_user_links (id TEXT PRIMARY KEY, wp_user_id INTEGER, participant_id TEXT)' );
		$sqlite->exec( 'CREATE UNIQUE INDEX uniq_participant ON wp_clm_user_links (participant_id)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_shepherding_calls (id TEXT PRIMARY KEY, visit_date TEXT, household_participant_id TEXT, status TEXT)' );
		$sqlite->exec( 'CREATE INDEX idx_sc_household ON wp_clm_shepherding_calls (household_participant_id)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_shepherding_call_visitors (id TEXT PRIMARY KEY, call_id TEXT, participant_id TEXT)' );
		$sqlite->exec( 'CREATE INDEX idx_scv_participant ON wp_clm_shepherding_call_visitors (participant_id)' );
		$sqlite->exec( 'CREATE TABLE wp_clm_shepherding_call_households (id TEXT PRIMARY KEY, call_id TEXT, participant_id TEXT)' );
		$sqlite->exec( 'CREATE INDEX idx_sch_participant ON wp_clm_shepherding_call_households (participant_id)' );

		$captured = array();
		$GLOBALS['wpdb'] = new class( $sqlite, $captured ) {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			/** @var list<string> */
			public array $queries = array();

			/** @param list<string> $captured */
			public function __construct( private SQLite3 $sqlite, array &$captured ) {
				$this->queries = &$captured;
			}

			public function prepare( string $query, mixed ...$args ): string {
				return (string) preg_replace_callback(
					'/%[ids]/',
					static function ( array $token ) use ( &$args ): string {
						$value = array_shift( $args );
						return '%i' === $token[0] ? (string) $value : ( '%d' === $token[0] ? (string) (int) $value : "'" . SQLite3::escapeString( (string) $value ) . "'" );
					},
					$query
				);
			}

			/** @return list<array<string,mixed>> */
			public function get_results( string $query, string $output ): array {
				unset( $output );
				$this->queries[] = $query;
				$result          = $this->sqlite->query( $query );
				$rows            = array();
				while ( false !== ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) ) {
					$rows[] = $row;
				}
				return $rows;
			}
		};

		try {
			( new ReflectionMethod( \CLM\OverseerSuite\Domain\Move_Out::class, 'field_service_meetings' ) )->invoke( null, 'p-leo', '2030-01-11' );
			( new ReflectionMethod( \CLM\OverseerSuite\Domain\Move_Out::class, 'territories' ) )->invoke( null, 'p-leo' );
			( new ReflectionMethod( \CLM\OverseerSuite\Domain\Move_Out::class, 'shepherding' ) )->invoke( null, 'p-leo', '2030-01-11' );
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}

		// 3 queries for field_service_meetings (conductor, rotation, occurrences), 2 for territories, 3 for shepherding.
		self::assertCount( 8, $captured );
		foreach ( $captured as $sql ) {
			$plan_result = $sqlite->query( 'EXPLAIN QUERY PLAN ' . $sql );
			$details     = array();
			while ( false !== ( $step = $plan_result->fetchArray( SQLITE3_ASSOC ) ) ) {
				$details[] = (string) $step['detail'];
			}
			$plan = implode( ' | ', $details );
			self::assertStringNotContainsString( 'SCAN ', $plan, 'Query performed a full table scan: ' . $sql . ' => ' . $plan );
			self::assertStringContainsString( 'USING INDEX', $plan, 'Query did not use a secondary index: ' . $sql . ' => ' . $plan );
		}
	}
}
