<?php

declare(strict_types=1);

use CLM\OverseerSuite\Hall_Rota_Link;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Hall_Duties;
use PHPUnit\Framework\TestCase;

/** In-memory wpdb double for the hall cleaning plan. */
final class HallDutiesWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/**
	 * Keyed by "week|duty": a group id, or ['c' => congregation id].
	 *
	 * @var array<string,int|array{c:int}>
	 */
	public array $duties = array();
	/** @var list<array<string,mixed>> */
	public array $groups = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<int,string> */
	public array $links = array();
	/** @var array<string,array{setting_value:string,is_encrypted:int}> */
	public array $settings = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var list<string> */
	public array $writes = array();
	/** @var list<string> Every query prepared, in order. */
	public array $queries = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$this->queries[]          = $query;
		$token                    = 'hall_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return array{group_id:?string,congregation_id:?string} */
	private static function columns( int|array $holder ): array {
		return is_int( $holder )
			? array( 'group_id' => (string) $holder, 'congregation_id' => null )
			: array( 'group_id' => null, 'congregation_id' => (string) $holder['c'] );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return array();
		}
		$table = (string) $prepared['args'][0];
		if ( str_ends_with( $table, 'clm_groups' ) ) {
			return $this->groups;
		}
		if ( str_ends_with( $table, 'clm_hall_duties' ) ) {
			$args = $prepared['args'];
			$rows = array();
			if ( str_contains( $prepared['query'], 'week_start IN' ) ) {
				foreach ( $this->duties as $key => $holder ) {
					[ $week, $duty ] = explode( '|', $key );
					if ( in_array( $week, array_slice( $args, 1 ), true ) ) {
						$rows[] = array( 'week_start' => $week, 'duty' => $duty ) + self::columns( $holder );
					}
				}
				return $rows;
			}
			foreach ( $this->duties as $key => $holder ) {
				[ $week, $duty ] = explode( '|', $key );
				if ( str_contains( $prepared['query'], 'group_id = %d' ) ) {
					if ( $holder === $args[1] && $week >= $args[2] && $week <= $args[3] ) {
						$rows[] = array( 'week_start' => $week, 'duty' => $duty );
					}
				} elseif ( $week >= $args[1] && $week <= $args[2] ) {
					$rows[] = array( 'week_start' => $week, 'duty' => $duty ) + self::columns( $holder );
				}
			}
			usort( $rows, static fn( array $a, array $b ): int => array( $a['week_start'], $a['duty'] ) <=> array( $b['week_start'], $b['duty'] ) );
			return $rows;
		}
		return array();
	}

	/** @return list<string> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared || ! str_contains( $prepared['query'], 'DISTINCT congregation_id' ) ) {
			return array();
		}
		$ids = array();
		foreach ( $this->duties as $holder ) {
			if ( is_array( $holder ) ) {
				$ids[ $holder['c'] ] = (string) $holder['c'];
			}
		}
		return array_values( $ids );
	}

	public function get_var( string $token ): mixed {
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return null;
		}
		$table = (string) $prepared['args'][0];
		if ( str_ends_with( $table, 'clm_settings' ) ) {
			return isset( $this->settings[ (string) $prepared['args'][1] ] ) ? (string) $prepared['args'][1] : null;
		}
		if ( str_ends_with( $table, 'clm_user_links' ) ) {
			return $this->links[ (int) $prepared['args'][1] ] ?? null;
		}
		if ( str_ends_with( $table, 'clm_participants' ) ) {
			$row = $this->participants[ (string) $prepared['args'][1] ] ?? null;
			if ( null === $row || 1 !== $row['active'] ) {
				return null;
			}
			// Honour the leave-date clause only when the query carries it, so a
			// query without one would still find someone who has left.
			if ( str_contains( $prepared['query'], 'leave_date' ) && ! self::withinLastDay( $prepared['query'], $row['leave_date'] ?? null, (string) $prepared['args'][2] ) ) {
				return null;
			}
			return (string) ( str_contains( $prepared['query'], 'is_cleaning_coordinator' ) ? $row['is_cleaning_coordinator'] : $row['group_id'] );
		}
		return null;
	}

	/**
	 * Apply a query's leave-date clause as MySQL would: the leave date is the
	 * inclusive last day, compared with the date bound third (the site's today).
	 */
	private static function withinLastDay( string $query, ?string $leave_date, string $today ): bool {
		if ( ! str_contains( $query, '(leave_date IS NULL OR leave_date >= %s)' ) ) {
			throw new LogicException( 'Unexpected leave-date clause: ' . $query );
		}
		return null === $leave_date || $leave_date >= $today;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return null;
		}
		$table = (string) $prepared['args'][0];
		if ( str_ends_with( $table, 'clm_settings' ) ) {
			return $this->settings[ (string) $prepared['args'][1] ] ?? null;
		}
		if ( str_ends_with( $table, 'clm_hall_duties' ) && str_contains( $prepared['query'], 'COUNT(*)' ) ) {
			$weeks = array();
			foreach ( $this->duties as $key => $holder ) {
				[ $week ] = explode( '|', $key );
				if ( is_array( $holder ) && $holder['c'] === $prepared['args'][1] && $week >= $prepared['args'][2] ) {
					$weeks[] = $week;
				}
			}
			return array( 'weeks' => (string) count( $weeks ), 'first_week' => array() === $weeks ? null : min( $weeks ) );
		}
		return null;
	}

	public function query( string $query ): int {
		$prepared = $this->prepared[ $query ] ?? null;
		if ( null === $prepared ) {
			return 1;
		}
		$args  = $prepared['args'];
		$table = (string) $args[0];
		if ( str_ends_with( $table, 'clm_hall_duties' ) && str_starts_with( $prepared['query'], 'INSERT IGNORE' ) ) {
			preg_match_all( '/\((%s, %s, (?:NULL, %d|%d, NULL), %s)\)/', $prepared['query'], $rows );
			$values = array_slice( $args, 1 );
			$filled = 0;
			foreach ( $rows[1] as $index => $shape ) {
				[ $week, $duty, $holder ] = array_slice( $values, $index * 4, 3 );
				$key = $week . '|' . $duty;
				if ( array_key_exists( $key, $this->duties ) ) {
					continue;
				}
				$this->duties[ $key ] = str_contains( $shape, 'NULL, %d' ) ? array( 'c' => $holder ) : $holder;
				$this->writes[]       = 'fill ' . $week . ' ' . $duty;
				++$filled;
			}
			return $filled;
		}
		if ( str_ends_with( $table, 'clm_hall_duties' ) && str_starts_with( $prepared['query'], 'DELETE' ) ) {
			$removed = 0;
			foreach ( $this->duties as $key => $holder ) {
				if ( is_array( $holder ) && $holder['c'] === $args[1] ) {
					unset( $this->duties[ $key ] );
					$this->writes[] = 'clear ' . $key;
					++$removed;
				}
			}
			return $removed;
		}
		if ( str_ends_with( $table, 'clm_settings' ) && str_starts_with( $prepared['query'], 'INSERT INTO' ) ) {
			$this->settings[ (string) $args[1] ] = array(
				'setting_value' => (string) $args[2],
				'is_encrypted'  => 0,
			);
			return 1;
		}
		if ( str_ends_with( $table, 'clm_settings' ) && str_starts_with( $prepared['query'], 'DELETE' ) ) {
			$existed = isset( $this->settings[ (string) $args[1] ] );
			unset( $this->settings[ (string) $args[1] ] );
			return $existed ? 1 : 0;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param list<string>|null   $format
	 */
	public function replace( string $table, array $data, ?array $format = null ): int {
		unset( $table, $format );
		$this->duties[ $data['week_start'] . '|' . $data['duty'] ] = null === $data['group_id'] ? array( 'c' => $data['congregation_id'] ) : $data['group_id'];
		$this->writes[] = 'replace ' . $data['week_start'] . ' ' . $data['duty'] . ' ' . ( null === $data['group_id'] ? 'congregation ' . $data['congregation_id'] : (string) $data['group_id'] );
		return 1;
	}

	/**
	 * @param array<string,mixed> $where
	 * @param list<string>|null   $format
	 */
	public function delete( string $table, array $where, ?array $format = null ): int {
		unset( $table, $format );
		$key = $where['week_start'] . '|' . $where['duty'];
		$this->writes[] = 'delete ' . $where['week_start'] . ' ' . $where['duty'];
		if ( ! array_key_exists( $key, $this->duties ) ) {
			return 0;
		}
		unset( $this->duties[ $key ] );
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'audit' ) ) {
			$this->auditRows[] = $data;
		}
		return 1;
	}
}

final class HallDutiesTest extends TestCase {
	private mixed $originalWpdb;
	private string $originalNow;
	private HallDutiesWpdb $db;

	protected function setUp(): void {
		$this->originalWpdb      = $GLOBALS['wpdb'];
		$this->originalNow       = (string) $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_now'] = '2026-10-14 09:00:00';
		$this->db                = new HallDutiesWpdb();
		$this->db->groups        = array(
			array( 'id' => '1', 'label' => 'Group 1', 'active' => '1', 'deleted_at' => null ),
			array( 'id' => '2', 'label' => 'Group 2', 'active' => '1', 'deleted_at' => null ),
			array( 'id' => '3', 'label' => 'Old group', 'active' => '0', 'deleted_at' => null ),
		);
		$GLOBALS['wpdb']         = $this->db;
		Congregation_Profile::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_congregation_profile'] = array();
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		Congregation_Profile::reset();
	}

	public function test_the_table_and_the_flag_are_part_of_the_schema(): void {
		self::assertSame( 'wp_clm_hall_duties', Installer::table( 'hall_duties' ) );
		$installer = (string) file_get_contents( __DIR__ . '/../src/Installer.php' );
		self::assertStringContainsString( "CREATE TABLE {\$tables['hall_duties']} (", $installer );
		self::assertStringContainsString( 'PRIMARY KEY  (week_start,duty)', $installer );
		self::assertStringContainsString( 'congregation_id tinyint(3) unsigned NULL,', $installer );
		self::assertStringContainsString( 'KEY congregation_week (congregation_id,week_start)', $installer );
		self::assertStringContainsString( 'is_cleaning_coordinator tinyint(1) unsigned NOT NULL DEFAULT 0,', $installer );
	}

	public function test_weeks_run_monday_to_sunday(): void {
		$week = static fn( string $date ): string => Hall_Duties::week_start( new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d' );
		self::assertSame( '2026-10-12', $week( '2026-10-12' ) );
		self::assertSame( '2026-10-12', $week( '2026-10-14' ) );
		self::assertSame( '2026-10-12', $week( '2026-10-18' ) );
		self::assertSame( '2026-10-19', $week( '2026-10-19' ) );
		// Across a year end, by ISO week.
		self::assertSame( '2026-12-28', $week( '2027-01-02' ) );
	}

	public function test_a_phone_reads_the_plan_exactly_as_the_contract_fixture_says(): void {
		$fixture = $this->fixture();
		$this->useFixture( $fixture );
		$this->db->participants = array(
			'ticked' => array( 'active' => 1, 'leave_date' => null, 'is_cleaning_coordinator' => 1, 'group_id' => 1 ),
		);
		$this->useDevice( 'participant', 'ticked' );

		self::assertSame( $fixture['plan'], Mobile::hall_duties( null, 4 ) );
	}

	public function test_a_congregation_week_keeps_the_shape_older_apps_read(): void {
		$this->useFixture( $this->fixture() );
		$plan = Hall_Duties::plan( null, 2 );
		// Apps before 0.42.0 show another congregation's week by its label, with
		// groupId null and shared true; they ignore congregationId.
		foreach ( array( $plan['weeks'][0]['gardening'], $plan['weeks'][1]['cleaning'] ) as $assignee ) {
			self::assertNull( $assignee['groupId'] );
			self::assertTrue( $assignee['shared'] );
		}
		self::assertSame( 'Lakeside Demo Congregation', $plan['weeks'][0]['gardening']['label'] );
		self::assertSame( 'Hillview Demo Congregation', $plan['weeks'][1]['cleaning']['label'] );
	}

	public function test_the_older_apps_single_choice_is_named_for_the_hall(): void {
		self::assertSame( 'Other congregation', Hall_Duties::plan( null, 1 )['sharedCongregation'] );
		$this->profile( array( array( 'id' => 4, 'name' => 'Lakeside Demo Congregation' ) ) );
		self::assertSame( 'Lakeside Demo Congregation', Hall_Duties::plan( null, 1 )['sharedCongregation'] );
		$this->profile( array( array( 'id' => 4, 'name' => 'Lakeside Demo Congregation' ), array( 'id' => 5, 'name' => 'Hillview Demo Congregation' ) ) );
		self::assertSame( Hall_Duties::SEVERAL_CONGREGATIONS_LABEL, Hall_Duties::plan( null, 1 )['sharedCongregation'] );
	}

	public function test_a_later_start_snaps_to_its_monday_and_an_unlisted_congregation_has_a_fallback(): void {
		$this->db->duties = array( '2026-11-02|cleaning' => array( 'c' => 7 ) );
		$plan             = Hall_Duties::plan( '2026-11-05', 2 );
		self::assertSame( '2026-11-02', $plan['from'] );
		self::assertSame( array( '2026-11-02', '2026-11-09' ), array_column( $plan['weeks'], 'weekStart' ) );
		self::assertSame( array( 'groupId' => null, 'shared' => true, 'label' => 'Other congregation', 'congregationId' => 7 ), $plan['weeks'][0]['cleaning'] );
		self::assertSame( array(), $plan['congregations'] );

		$this->expectException( Domain_Error::class );
		Hall_Duties::plan( null, Hall_Duties::MAX_WEEKS + 1 );
	}

	public function test_saving_sets_groups_congregations_or_clears_a_duty(): void {
		$fixture = $this->fixture();
		$this->useFixture( $fixture );

		self::assertSame( 2, Hall_Duties::save( $fixture['save'] ) );

		self::assertSame( 2, $this->db->duties['2026-11-02|cleaning'] );
		self::assertSame( array( 'c' => 2 ), $this->db->duties['2026-11-02|gardening'] );
		// Old group 3 has closed but may stay where it already is.
		self::assertSame( 3, $this->db->duties['2026-10-26|cleaning'] );
		self::assertArrayNotHasKey( '2026-10-26|gardening', $this->db->duties );
		self::assertCount( 1, $this->db->auditRows );
	}

	public function test_an_older_apps_shared_choice_only_keeps_or_names_the_one_congregation(): void {
		$fixture = $this->fixture();
		$this->useFixture( $fixture );

		// Unchanged: the week stays with the congregation that has it.
		Hall_Duties::save( $fixture['legacy']['keepsTheCongregation'] );
		self::assertSame( array( 'c' => 1 ), $this->db->duties['2026-10-12|gardening'] );
		$this->db->duties['2026-10-19|gardening'] = array( 'c' => 2 );
		Hall_Duties::save( array( 'weeks' => array( array( 'weekStart' => '2026-10-19', 'cleaning' => 'shared', 'gardening' => 1 ) ) ) );
		self::assertSame( array( 'c' => 2 ), $this->db->duties['2026-10-19|cleaning'] );

		// A change with several congregations listed: the app must say which.
		$writes = $this->db->writes;
		try {
			Hall_Duties::save( $fixture['legacy']['refused']['request'] );
			self::fail( 'An unclear "shared" choice must be refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( $fixture['legacy']['refused']['status'], $error->status() );
			self::assertSame( $fixture['legacy']['refused']['code'], 'clm_' . $error->error_code() );
			self::assertStringContainsString( 'Update Congregation Assistant', $error->getMessage() );
		}
		self::assertSame( $writes, $this->db->writes );

		// Exactly one listed: "shared" means that one.
		$this->profile( array( array( 'id' => 2, 'name' => 'Hillview Demo Congregation' ) ) );
		Hall_Duties::save( $fixture['legacy']['refused']['request'] );
		self::assertSame( array( 'c' => 2 ), $this->db->duties['2026-11-02|cleaning'] );

		// None listed: nothing to choose.
		$this->profile( array() );
		try {
			Hall_Duties::save( array( 'weeks' => array( array( 'weekStart' => '2026-11-09', 'cleaning' => 'shared', 'gardening' => null ) ) ) );
			self::fail( 'With no other congregation listed, "shared" must be refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'no_hall_congregation', $error->error_code() );
		}
	}

	public function test_saving_refuses_anything_but_a_monday_and_a_known_choice(): void {
		$this->profile( array( array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ) ) );
		foreach (
			array(
				'no weeks'            => array(),
				'empty weeks'         => array( 'weeks' => array() ),
				'extra field'         => array( 'weeks' => array(), 'note' => 'x' ),
				'not a Monday'        => array( 'weeks' => array( array( 'weekStart' => '2026-10-14', 'cleaning' => 1, 'gardening' => 2 ) ) ),
				'missing duty'        => array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 1 ) ) ),
				'unknown duty'        => array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 1, 'gardening' => 2, 'lawn' => 1 ) ) ),
				'closed group'        => array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 3, 'gardening' => 2 ) ) ),
				'unknown group'       => array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 9, 'gardening' => 2 ) ) ),
				'group as text'       => array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => '1', 'gardening' => 2 ) ) ),
				'other text'          => array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 'Riverton South', 'gardening' => 2 ) ) ),
				'unlisted congregation' => array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => array( 'congregationId' => 9 ), 'gardening' => 2 ) ) ),
				'congregation as text' => array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => array( 'congregationId' => '1' ), 'gardening' => 2 ) ) ),
				'congregation and more' => array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => array( 'congregationId' => 1, 'groupId' => 1 ), 'gardening' => 2 ) ) ),
				'a list, not a week'  => array( 'weeks' => array( array( '2026-10-12', 1, 2 ) ) ),
				'the same week twice' => array(
					'weeks' => array(
						array( 'weekStart' => '2026-10-12', 'cleaning' => 1, 'gardening' => 2 ),
						array( 'weekStart' => '2026-10-12', 'cleaning' => 2, 'gardening' => 1 ),
					),
				),
			) as $case => $input
		) {
			try {
				Hall_Duties::save( $input );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status(), $case );
			}
		}
		self::assertSame( array(), $this->db->writes );
	}

	public function test_the_rotation_helper_fills_only_unplanned_duties_in_calendar_order(): void {
		$fixture = $this->fixture();
		$this->useFixture( $fixture );
		$before = $this->db->duties;

		self::assertSame( $fixture['fill']['filled'], Hall_Duties::fill( $fixture['fill']['request'] ) );

		// Planned duties keep their holder.
		foreach ( $before as $key => $holder ) {
			self::assertSame( $holder, $this->db->duties[ $key ], $key );
		}
		// Week n gets the pattern's n-th entry: Group 2, Lakeside, Group 2, Lakeside.
		self::assertSame( 2, $this->db->duties['2026-10-26|gardening'] );
		self::assertSame( array( 'c' => 1 ), $this->db->duties['2026-11-02|cleaning'] );
		self::assertSame( array( 'c' => 1 ), $this->db->duties['2026-11-02|gardening'] );
		self::assertSame( 2, $this->db->duties['2026-11-09|cleaning'] );
		self::assertSame( array( 'c' => 1 ), $this->db->duties['2026-11-16|gardening'] );
		self::assertSame( 'hall_duties.fill', $this->db->auditRows[0]['action_name'] ?? null );

		// One duty only.
		Hall_Duties::fill( array( 'from' => '2026-11-23', 'weeks' => 2, 'duties' => array( 'gardening' ), 'pattern' => array( array( 'congregationId' => 2 ) ) ) );
		self::assertSame( array( 'c' => 2 ), $this->db->duties['2026-11-23|gardening'] );
		self::assertArrayNotHasKey( '2026-11-23|cleaning', $this->db->duties );
	}

	public function test_the_rotation_helper_refuses_an_unclear_request(): void {
		$this->useFixture( $this->fixture() );
		$valid = array( 'from' => '2026-11-02', 'weeks' => 4, 'duties' => array( 'cleaning' ), 'pattern' => array( 1 ) );
		foreach (
			array(
				'not a Monday'         => array( 'from' => '2026-11-04' ) + $valid,
				'no weeks'             => array( 'weeks' => 0 ) + $valid,
				'too many weeks'       => array( 'weeks' => Hall_Duties::MAX_WEEKS + 1 ) + $valid,
				'no duty'              => array( 'duties' => array() ) + $valid,
				'a duty twice'         => array( 'duties' => array( 'cleaning', 'cleaning' ) ) + $valid,
				'an unknown duty'      => array( 'duties' => array( 'lawn' ) ) + $valid,
				'an empty pattern'     => array( 'pattern' => array() ) + $valid,
				'a long pattern'       => array( 'pattern' => array_fill( 0, Hall_Duties::MAX_PATTERN + 1, 1 ) ) + $valid,
				'nobody in a pattern'  => array( 'pattern' => array( 1, null ) ) + $valid,
				'shared in a pattern'  => array( 'pattern' => array( 'shared' ) ) + $valid,
				'a closed group'       => array( 'pattern' => array( 3 ) ) + $valid,
				'an unlisted congregation' => array( 'pattern' => array( array( 'congregationId' => 9 ) ) ) + $valid,
				'an extra field'       => array( 'note' => 'x' ) + $valid,
				'a missing field'      => array_diff_key( $valid, array( 'duties' => true ) ),
			) as $case => $input
		) {
			try {
				Hall_Duties::fill( $input );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertContains( $error->status(), array( 400, 413 ), $case );
			}
		}
		self::assertSame( array(), $this->db->writes );
	}

	public function test_the_rota_for_other_congregations_names_congregations_never_groups(): void {
		$fixture = $this->fixture();
		$this->useFixture( $fixture );
		$rota = Hall_Duties::rota( null, 4 );
		self::assertSame( $fixture['view']['response'], $rota );
		self::assertStringNotContainsString( 'Group', (string) wp_json_encode( $rota ) );
		self::assertStringNotContainsString( 'Old group', (string) wp_json_encode( $rota ) );
	}

	public function test_settings_give_new_congregations_an_id_and_keep_renamed_ones(): void {
		$this->profile( array( array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ) ) );
		// An earlier week still carries ID 3 from a congregation removed long ago.
		$this->db->duties = array( '2026-01-05|cleaning' => array( 'c' => 3 ) );

		$settled = Hall_Duties::settle_congregations(
			array(
				array( 'id' => 1, 'name' => 'Lakeside Congregation' ),
				array( 'name' => 'Hillview Demo Congregation' ),
				array( 'id' => null, 'name' => 'Valley Demo Congregation' ),
			)
		);
		self::assertSame(
			array(
				array( 'id' => 1, 'name' => 'Lakeside Congregation' ),
				array( 'id' => 4, 'name' => 'Hillview Demo Congregation' ),
				array( 'id' => 5, 'name' => 'Valley Demo Congregation' ),
			),
			$settled
		);

		try {
			Hall_Duties::settle_congregations( array( array( 'id' => 2, 'name' => 'Made up' ) ) );
			self::fail( 'An ID that is not listed must be refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'stale_hall_congregation', $error->error_code() );
		}
	}

	public function test_a_removed_congregations_id_is_never_given_out_again(): void {
		$this->profile(
			array(
				array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ),
				array( 'id' => 2, 'name' => 'Hillview Demo Congregation' ),
			)
		);
		// Hillview has only an earlier week, so it can go, and that week with it.
		$this->db->duties = array( '2026-09-07|cleaning' => array( 'c' => 2 ) );
		$kept             = array( array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ) );
		self::assertSame( $kept, Hall_Duties::settle_congregations( $kept ) );
		self::assertSame( array(), $this->db->duties );
		self::assertSame( '2', $this->db->settings[ Hall_Duties::LAST_CONGREGATION_ID_KEY ]['setting_value'] );

		// A later save that adds a congregation does not hand it Hillview's ID,
		// which a screen still showing the old list could send.
		$this->profile( $kept );
		self::assertSame(
			array(
				array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ),
				array( 'id' => 3, 'name' => 'Valley Demo Congregation' ),
			),
			Hall_Duties::settle_congregations( array( $kept[0], array( 'name' => 'Valley Demo Congregation' ) ) )
		);
		self::assertSame( '3', $this->db->settings[ Hall_Duties::LAST_CONGREGATION_ID_KEY ]['setting_value'] );
		try {
			Hall_Duties::settle_congregations( array( $kept[0], array( 'id' => 2, 'name' => 'Hillview Demo Congregation' ) ) );
			self::fail( 'The removed ID must stay unlisted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'stale_hall_congregation', $error->error_code() );
		}
	}

	public function test_plan_saves_and_removals_take_the_congregation_lists_lock_first(): void {
		$this->useFixture( $this->fixture() );
		$lock = 'SELECT setting_key FROM %i WHERE setting_key = %s FOR UPDATE';
		foreach (
			array(
				'save'   => static fn() => Hall_Duties::save( array( 'weeks' => array( array( 'weekStart' => '2026-11-02', 'cleaning' => 1, 'gardening' => array( 'congregationId' => 2 ) ) ) ) ),
				'fill'   => static fn() => Hall_Duties::fill( array( 'from' => '2026-12-07', 'weeks' => 2, 'duties' => array( 'cleaning' ), 'pattern' => array( array( 'congregationId' => 1 ) ) ) ),
				'settle' => fn() => Hall_Duties::settle_congregations( $this->fixture()['plan']['congregations'] ),
			) as $case => $run
		) {
			$this->db->queries = array();
			$run();
			self::assertSame( $lock, $this->db->queries[0] ?? null, $case );
		}
		// The check that a removed congregation has no weeks ahead is a locking read.
		$this->db->queries = array();
		$this->db->duties  = array();
		Hall_Duties::settle_congregations( array( array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ) ) );
		self::assertNotEmpty( array_filter( $this->db->queries, static fn( string $query ): bool => str_contains( $query, 'COUNT(*)' ) && str_ends_with( $query, 'FOR UPDATE' ) ) );
	}

	public function test_a_congregation_with_weeks_ahead_cannot_be_removed(): void {
		$this->useFixture( $this->fixture() );
		$this->db->duties['2026-09-07|cleaning'] = array( 'c' => 2 );
		try {
			Hall_Duties::settle_congregations( array( array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ) ) );
			self::fail( 'Hillview still has weeks from this week on.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'hall_congregation_has_weeks', $error->error_code() );
			self::assertStringContainsString( 'Hillview Demo Congregation still has 2 duties from the week of 2026-10-19', $error->getMessage() );
		}
		self::assertSame( array( 'c' => 2 ), $this->db->duties['2026-09-07|cleaning'] );

		// Once its weeks have moved, it goes, and its earlier weeks are cleared.
		Hall_Duties::save( array( 'weeks' => array( array( 'weekStart' => '2026-10-19', 'cleaning' => 1, 'gardening' => null ) ) ) );
		self::assertSame(
			array( array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ) ),
			Hall_Duties::settle_congregations( array( array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ) ) )
		);
		self::assertArrayNotHasKey( '2026-09-07|cleaning', $this->db->duties );
		self::assertSame( array( 'c' => 1 ), $this->db->duties['2026-10-12|gardening'] );
	}

	public function test_the_hall_list_is_validated_as_a_profile_setting(): void {
		$valid = array( array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ) );
		self::assertSame( $valid, Congregation_Profile::validate( 'hallCongregations', $valid ) );
		self::assertSame( array(), Congregation_Profile::validate( 'hallCongregations', array() ) );
		foreach (
			array(
				'five congregations' => array_map( static fn( int $id ): array => array( 'id' => $id, 'name' => 'Congregation ' . $id ), range( 1, 5 ) ),
				'a name twice'       => array( array( 'id' => 1, 'name' => 'Lakeside' ), array( 'id' => 2, 'name' => 'lakeside' ) ),
				'an ID twice'        => array( array( 'id' => 1, 'name' => 'Lakeside' ), array( 'id' => 1, 'name' => 'Hillview' ) ),
				'no name'            => array( array( 'id' => 1, 'name' => ' ' ) ),
				'a long name'        => array( array( 'id' => 1, 'name' => str_repeat( 'x', 121 ) ) ),
				'no ID'              => array( array( 'name' => 'Lakeside' ) ),
				'an extra field'     => array( array( 'id' => 1, 'name' => 'Lakeside', 'groups' => 2 ) ),
				'not a list'         => array( 'a' => array( 'id' => 1, 'name' => 'Lakeside' ) ),
				'a name only'        => 'Riverton South',
			) as $case => $value
		) {
			try {
				Congregation_Profile::validate( 'hallCongregations', $value );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertGreaterThanOrEqual( 400, $error->status(), $case );
			}
		}
	}

	public function test_the_view_only_link_shows_the_rota_to_its_key_only(): void {
		$fixture = $this->fixture();
		$this->useFixture( $fixture );
		$key = $fixture['view']['request']['key'];

		try {
			Hall_Rota_Link::view( array( 'key' => $key ) );
			self::fail( 'With the link off, nothing is shown.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 404, $error->status() );
		}

		$this->db->settings[ Hall_Rota_Link::SETTING_KEY ] = array(
			'setting_value' => \CLM\OverseerSuite\Crypto::encrypt( (string) wp_json_encode( array( 'key' => $key, 'createdAt' => '2026-10-01 08:00:00' ) ), 'setting.private', Hall_Rota_Link::SETTING_KEY, null ),
			'is_encrypted'  => 1,
		);
		$rota = Hall_Rota_Link::view( $fixture['view']['request'] );
		self::assertSame( Hall_Rota_Link::WEEKS, count( $rota['weeks'] ) );
		self::assertSame( array_slice( $fixture['view']['response']['weeks'], 0, 4 ), array_slice( $rota['weeks'], 0, 4 ) );
		self::assertSame( $fixture['view']['response']['congregations'], $rota['congregations'] );

		foreach ( array( substr( $key, 0, 42 ) . 'X', substr( $key, 0, 42 ), $key . 'A', '', 42 ) as $wrong ) {
			try {
				Hall_Rota_Link::view( array( 'key' => $wrong ) );
				self::fail( 'A wrong key must show nothing.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 404, $error->status() );
			}
		}
		try {
			Hall_Rota_Link::view( array( 'key' => $key, 'weeks' => 60 ) );
			self::fail( 'The view takes exactly its key.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
		}
		// A key stored without encryption is not trusted.
		$this->db->settings[ Hall_Rota_Link::SETTING_KEY ]['is_encrypted'] = 0;
		$this->expectException( RuntimeException::class );
		Hall_Rota_Link::view( array( 'key' => $key ) );
	}

	public function test_only_the_coordinator_controls_the_view_only_link(): void {
		foreach ( array( 'renew', 'turn_off' ) as $method ) {
			try {
				Hall_Rota_Link::$method();
				self::fail( "$method needs the Coordinator." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status() );
			}
		}
		self::assertSame( array(), $this->db->settings );
		self::assertSame( array(), $this->db->auditRows );
	}

	public function test_a_closed_group_already_chosen_may_stay_while_the_other_duty_changes(): void {
		// Group 3 has closed since it was chosen to clean that week.
		$this->db->duties = array( '2026-10-12|cleaning' => 3 );
		Hall_Duties::save( array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 3, 'gardening' => 2 ) ) ) );
		self::assertSame( array( '2026-10-12|cleaning' => 3, '2026-10-12|gardening' => 2 ), $this->db->duties );

		// It still cannot be chosen anew, for another duty or week.
		foreach ( array(
			array( 'weekStart' => '2026-10-12', 'cleaning' => 3, 'gardening' => 3 ),
			array( 'weekStart' => '2026-10-19', 'cleaning' => 3, 'gardening' => null ),
		) as $week ) {
			try {
				Hall_Duties::save( array( 'weeks' => array( $week ) ) );
				self::fail( 'A closed group must not be chosen anew.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'invalid_hall_duty', $error->error_code() );
			}
		}
	}

	public function test_a_group_sees_only_its_own_duties(): void {
		$this->db->duties = array(
			'2026-10-12|cleaning'  => 1,
			'2026-10-12|gardening' => 2,
			'2026-10-19|cleaning'  => array( 'c' => 1 ),
			'2026-10-26|gardening' => 1,
		);
		self::assertSame(
			array(
				array( 'weekStart' => '2026-10-12', 'duty' => 'cleaning' ),
				array( 'weekStart' => '2026-10-26', 'duty' => 'gardening' ),
			),
			Hall_Duties::for_group( 1, '2026-10-12', '2026-11-02' )
		);
	}

	public function test_only_a_current_publisher_ticked_as_coordinator_counts(): void {
		$this->db->participants = array(
			'ticked'   => array( 'active' => 1, 'leave_date' => null, 'is_cleaning_coordinator' => 1, 'group_id' => 1 ),
			'unticked' => array( 'active' => 1, 'leave_date' => null, 'is_cleaning_coordinator' => 0, 'group_id' => 1 ),
			'departed' => array( 'active' => 1, 'leave_date' => '2026-10-01', 'is_cleaning_coordinator' => 1, 'group_id' => 1 ),
			'inactive' => array( 'active' => 0, 'leave_date' => null, 'is_cleaning_coordinator' => 1, 'group_id' => 1 ),
		);
		self::assertTrue( Hall_Duties::participant_is_coordinator( 'ticked' ) );
		self::assertFalse( Hall_Duties::participant_is_coordinator( 'unticked' ) );
		self::assertFalse( Hall_Duties::participant_is_coordinator( 'departed' ) );
		self::assertFalse( Hall_Duties::participant_is_coordinator( 'inactive' ) );
		self::assertFalse( Hall_Duties::participant_is_coordinator( 'missing' ) );
	}

	public function test_phones_see_the_plan_their_group_and_whether_they_may_edit(): void {
		$this->db->participants = array(
			'ticked'   => array( 'active' => 1, 'leave_date' => null, 'is_cleaning_coordinator' => 1, 'group_id' => 2 ),
			'unticked' => array( 'active' => 1, 'leave_date' => null, 'is_cleaning_coordinator' => 0, 'group_id' => 1 ),
		);
		$this->db->duties       = array( '2026-10-12|cleaning' => 1 );

		$this->useDevice( 'participant', 'unticked' );
		$plan = Mobile::hall_duties( null, 2 );
		self::assertFalse( $plan['canEdit'] );
		self::assertSame( 1, $plan['ownGroupId'] );
		self::assertSame( 'Group 1', $plan['weeks'][0]['cleaning']['label'] );
		try {
			Mobile::save_hall_duties( array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 2, 'gardening' => null ) ) ) );
			self::fail( 'A publisher who is not a cleaning coordinator must not change the plan.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
		self::assertSame( array(), $this->db->writes );

		$this->useDevice( 'participant', 'ticked' );
		$this->profile( array( array( 'id' => 1, 'name' => 'Lakeside Demo Congregation' ) ) );
		$saved = Mobile::save_hall_duties( array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 2, 'gardening' => 'shared' ) ) ) );
		self::assertTrue( $saved['canEdit'] );
		self::assertSame( 2, $saved['ownGroupId'] );
		self::assertSame( 'Group 2', $saved['weeks'][0]['cleaning']['label'] );
		self::assertTrue( $saved['weeks'][0]['gardening']['shared'] );
		self::assertSame( 1, $saved['weeks'][0]['gardening']['congregationId'] );

		// An administrator phone without the support roster and no linked publisher.
		$this->useDevice( 'admin', null );
		$admin = Mobile::hall_duties( null, 1 );
		self::assertFalse( $admin['canEdit'] );
		self::assertNull( $admin['ownGroupId'] );
	}

	public function test_a_phone_bound_to_a_publisher_past_the_last_day_has_no_group(): void {
		// Today is 2026-10-14 in site time. The leave date is the inclusive last
		// day, and nothing clears the Active tick once it has passed.
		$this->db->participants = array(
			'left-yesterday' => array( 'active' => 1, 'leave_date' => '2026-10-13', 'is_cleaning_coordinator' => 0, 'group_id' => 2 ),
			'leaves-today'   => array( 'active' => 1, 'leave_date' => '2026-10-14', 'is_cleaning_coordinator' => 0, 'group_id' => 2 ),
			'leaves-later'   => array( 'active' => 1, 'leave_date' => '2026-10-15', 'is_cleaning_coordinator' => 0, 'group_id' => 1 ),
		);
		$this->db->duties       = array( '2026-10-12|cleaning' => 2 );

		$this->useDevice( 'admin', 'left-yesterday' );
		$left = Mobile::hall_duties( null, 1 );
		self::assertNull( $left['ownGroupId'] );
		// The plan itself is still there; only the group is gone.
		self::assertSame( 'Group 2', $left['weeks'][0]['cleaning']['label'] );

		$this->useDevice( 'admin', 'leaves-today' );
		self::assertSame( 2, Mobile::hall_duties( null, 1 )['ownGroupId'] );

		$this->useDevice( 'admin', 'leaves-later' );
		self::assertSame( 1, Mobile::hall_duties( null, 1 )['ownGroupId'] );
	}

	public function test_a_group_overseer_phone_follows_its_account_link(): void {
		$this->db->participants = array(
			'ticked'   => array( 'active' => 1, 'leave_date' => null, 'is_cleaning_coordinator' => 1, 'group_id' => 2 ),
			'unticked' => array( 'active' => 1, 'leave_date' => null, 'is_cleaning_coordinator' => 0, 'group_id' => 1 ),
		);
		// A Group Overseer's territory-only phone never carries a publisher of its own.
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'             => 'device-group-overseer',
				'mode'           => 'admin',
				'scopes'         => 'session:self territories:cards:read territories:request territories:complete field-service:read field-service:write',
				'participant_id' => null,
				'wp_user_id'     => 4401,
			)
		);
		self::assertFalse( Mobile::hall_duties( null, 1 )['canEdit'] );
		$this->db->links = array( 4401 => 'unticked' );
		self::assertFalse( Mobile::hall_duties( null, 1 )['canEdit'] );
		try {
			Mobile::save_hall_duties( array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 1, 'gardening' => null ) ) ) );
			self::fail( 'An account linked to a publisher who is not a cleaning coordinator must not change the plan.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
		self::assertSame( array(), $this->db->writes );

		// Ticked: the phone plans, as the same account does in WordPress.
		$this->db->links = array( 4401 => 'ticked' );
		$plan            = Mobile::hall_duties( null, 1 );
		self::assertTrue( $plan['canEdit'] );
		self::assertNull( $plan['ownGroupId'] );
		$saved = Mobile::save_hall_duties( array( 'weeks' => array( array( 'weekStart' => '2026-10-12', 'cleaning' => 1, 'gardening' => null ) ) ) );
		self::assertTrue( $saved['canEdit'] );
		self::assertContains( 'replace 2026-10-12 cleaning 1', $this->db->writes );

		// A phone bound to a publisher goes by that publisher, never by an account link.
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'             => 'device-linked-admin',
				'mode'           => 'admin',
				'scopes'         => 'schedule:read assignments:self',
				'participant_id' => 'unticked',
				'wp_user_id'     => 4401,
			)
		);
		self::assertFalse( Mobile::hall_duties( null, 1 )['canEdit'] );
	}

	public function test_a_linked_wordpress_account_follows_its_publisher(): void {
		$this->db->participants = array(
			'ticked' => array( 'active' => 1, 'leave_date' => null, 'is_cleaning_coordinator' => 1, 'group_id' => 2 ),
		);
		$this->db->links        = array( 4401 => 'ticked' );
		$GLOBALS['clm_test_current_user_id'] = 4401;
		self::assertTrue( Hall_Duties::current_user_can_edit() );
		$GLOBALS['clm_test_current_user_id'] = 4402;
		self::assertFalse( Hall_Duties::current_user_can_edit() );
		$GLOBALS['clm_test_current_user_id'] = 0;
		self::assertFalse( Hall_Duties::current_user_can_edit() );
	}

	public function test_the_routes_reuse_existing_scopes_and_take_exactly_weeks(): void {
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertMatchesRegularExpression( "#'/hall-duties',\\s*'GET',\\s*array\\( 'schedule:read', 'session:self' \\),#", $mobile );
		self::assertMatchesRegularExpression( "#'/hall-duties',\\s*'PUT',\\s*array\\( 'schedule:read', 'session:self' \\),#", $mobile );
		self::assertStringContainsString( "Mobile::save_hall_duties( Controller::body( \$request, array( 'weeks' ), 65536 ) )", $mobile );
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "Hall_Duties::save( Controller::body( \$r, array( 'weeks' ), 65536 ) )", $admin );
		self::assertStringContainsString( "Controller::permission_with( 'clm_access_console', \$hall_duties_editor )", $admin );
		// The rotation helper and the rota PDF reuse the same scopes; the view-only
		// page's read is unsigned and takes exactly its key.
		self::assertMatchesRegularExpression( "#'/hall-duties/fill',\\s*'POST',\\s*array\\( 'schedule:read', 'session:self' \\),#", $mobile );
		self::assertMatchesRegularExpression( "#'/hall-duties/rota-pdf',\\s*'GET',\\s*array\\( 'schedule:read', 'session:self' \\),#", $mobile );
		self::assertStringContainsString( "Mobile::fill_hall_duties( Controller::body( \$request, array( 'from', 'weeks', 'duties', 'pattern' ), 8192 ) )", $mobile );
		self::assertStringContainsString( "Mobile::hall_rota_view( Controller::body( \$request, array( 'key' ), 1024 ) )", $mobile );
		self::assertMatchesRegularExpression( "#'/hall-rota',\\s*array\\(\\s*'methods'\\s*=> 'POST',\\s*'permission_callback' => array\\( Mobile::class, 'public_permission' \\),#", $mobile );
		self::assertStringContainsString( "Hall_Duties::fill( Controller::body( \$r, array( 'from', 'weeks', 'duties', 'pattern' ), 8192 ) )", $admin );
		$fixture = $this->fixture();
		foreach ( array( 'plan', 'save', 'fill', 'rotaPdf', 'view' ) as $route ) {
			self::assertStringContainsString( "'" . substr( $fixture['routes'][ $route ]['path'], strlen( '/clm-mobile/v1' ) ) . "'", $mobile, $route );
		}
		self::assertMatchesRegularExpression( '/' . $fixture['routes']['rotaPdf']['fileNamePattern'] . '/', \CLM\OverseerSuite\Hall_Rota_Export::file_name( '2026-11-16', 26 ) );
		self::assertMatchesRegularExpression( '/' . $fixture['routes']['rotaPdf']['fileNamePattern'] . '/', \CLM\OverseerSuite\Hall_Rota_Export::file_name( '2026-11-16', 1 ) );
	}

	public function test_wordpress_has_a_hall_cleaning_screen_and_a_coordinator_only_checkbox(): void {
		$modules = ( new ReflectionClass( \CLM\OverseerSuite\Admin::class ) )->getConstant( 'MODULES' );
		self::assertSame( 'Hall Cleaning', $modules['hall-duties']['title'] );
		self::assertSame( 'clm_access_console', $modules['hall-duties']['capability'] );
		self::assertSame( array( Hall_Duties::class, 'screen_permission' ), $modules['hall-duties']['permission'] );
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "'hall-duties': renderHallDuties", $admin );
		self::assertStringContainsString( "checkbox('isCleaningCoordinator', 'Cleaning coordinator'", $admin );
		self::assertStringContainsString( 'if (config.caps?.clm_manage_support_roster !== true) {', $admin );
		self::assertStringContainsString( '...(hallCongregationsChanged(data.hallCongregations, hallCongregations) ? { hallCongregations } : {}),', $admin );
	}

	public function test_only_the_coordinator_may_tick_a_cleaning_coordinator(): void {
		$validated = new ReflectionMethod( \CLM\OverseerSuite\Domain\Participants::class, 'validated' );
		$current   = array( 'is_cleaning_coordinator' => '1' );
		// Sending the same value back is fine for anyone who edits the publisher.
		self::assertSame( 1, $validated->invoke( null, array( 'isCleaningCoordinator' => true ), false, $current )['is_cleaning_coordinator'] );
		self::assertArrayNotHasKey( 'is_cleaning_coordinator', $validated->invoke( null, array( 'firstName' => 'Ann' ), false, $current ) );
		try {
			$validated->invoke( null, array( 'isCleaningCoordinator' => false ), false, $current );
			self::fail( 'Clearing the box needs the Coordinator.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
	}

	/** @return array<string,mixed> */
	private function fixture(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-hall-duties-v2.json' ), true, 64, JSON_THROW_ON_ERROR );
	}

	/** @param array<string,mixed> $fixture */
	private function useFixture( array $fixture ): void {
		$GLOBALS['clm_test_now'] = $fixture['today'] . ' 09:00:00';
		$this->profile( $fixture['plan']['congregations'], $fixture['ownCongregation'] );
		$this->db->duties = array();
		foreach ( $fixture['stored'] as $row ) {
			$this->db->duties[ $row['weekStart'] . '|' . $row['duty'] ] = null === $row['groupId'] ? array( 'c' => $row['congregationId'] ) : $row['groupId'];
		}
	}

	/** @param list<array{id:int,name:string}> $congregations */
	private function profile( array $congregations, string $name = 'Riverside Demo Congregation' ): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'congregationName'  => $name,
			'hallCongregations' => $congregations,
		);
		Congregation_Profile::reset();
	}

	private function useDevice( string $mode, ?string $participant_id ): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'             => 'device-' . $mode,
				'mode'           => $mode,
				'scopes'         => 'participant' === $mode ? 'schedule:read assignments:self' : 'schedule:read',
				'participant_id' => $participant_id,
			)
		);
	}
}
