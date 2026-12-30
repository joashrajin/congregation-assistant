<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Rest\Oversight;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Binds placeholders in order, as wpdb::prepare does, and answers simple reads
 * of the participants table by evaluating the WHERE clause it is given, so a
 * test sees the people the database itself would return or count. A condition
 * it does not understand fails loudly instead of matching everyone.
 */
final class OversightCurrentParticipantsWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var list<int> Groups assigned to the acting user. */
	public array $user_groups = array( 1, 2 );
	/** @var list<int> Every active group. */
	public array $active_groups = array( 1, 2 );
	/** @var list<array<string,string|null>> Participant rows, with the strings and nulls wpdb returns. */
	public array $participants = array();
	/** @var list<array{sql:string,args:list<mixed>,columns:string,conditions:list<string>,ids:list<string>}> */
	public array $participant_reads = array();
	/** @var array<string,list<mixed>> Bound arguments keyed by the SQL they produced. */
	private array $args_by_sql = array();

	public function prepare( string $query, mixed ...$args ): string {
		if ( preg_match_all( '/%[isd]/', $query ) !== count( $args ) ) {
			throw new LogicException( 'Placeholder and argument counts differ.' );
		}
		$index = 0;
		$sql   = (string) preg_replace_callback(
			'/%[isd]/',
			static function ( array $match ) use ( &$index, $args ): string {
				$value = $args[ $index++ ];
				return match ( $match[0] ) {
					'%i' => '`' . (string) $value . '`',
					'%d' => (string) (int) $value,
					default => "'" . addslashes( (string) $value ) . "'",
				};
			},
			$query
		);
		$sql                       = trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
		$this->args_by_sql[ $sql ] = $args;
		return $sql;
	}

	/** @return list<string> */
	public function get_col( string $sql ): array {
		if ( str_contains( $sql, 'FROM `wp_clm_overseer_groups` og' ) ) {
			return array_map( 'strval', $this->user_groups );
		}
		if ( str_starts_with( $sql, 'SELECT id FROM `wp_clm_groups` WHERE active = 1 ' ) ) {
			return array_map( 'strval', $this->active_groups );
		}
		return array();
	}

	/** @return list<array<string,string|null>> */
	public function get_results( string $sql, mixed $output = null ): array {
		unset( $output );
		$read = $this->read_participants( $sql );
		if ( null === $read || 'COUNT(*)' === $read['columns'] ) {
			return array();
		}
		$columns = array_map( 'trim', explode( ',', $read['columns'] ) );
		return array_map(
			static function ( array $row ) use ( $columns ): array {
				$projected = array();
				foreach ( $columns as $column ) {
					if ( 1 !== preg_match( '/^(?:\w+\.)?(\w+)(?: AS (\w+))?$/', $column, $match ) || ! array_key_exists( $match[1], $row ) ) {
						throw new LogicException( 'The participants double has no column ' . $column . '.' );
					}
					$projected[ $match[2] ?? $match[1] ] = $row[ $match[1] ];
				}
				return $projected;
			},
			$read['rows']
		);
	}

	public function get_var( string $sql ): ?string {
		$read = $this->read_participants( $sql );
		return null !== $read && 'COUNT(*)' === $read['columns'] ? (string) count( $read['rows'] ) : null;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $sql, mixed $output = null ): ?array {
		unset( $sql, $output );
		return null;
	}

	public function query( string $sql ): int {
		unset( $sql );
		return 0;
	}

	/**
	 * Answer "SELECT ... FROM participants WHERE ..." by applying its conditions.
	 *
	 * @return array{columns:string,rows:list<array<string,string|null>>}|null Null for any other query.
	 */
	private function read_participants( string $sql ): ?array {
		if ( 1 !== preg_match( '/^SELECT (.+?) FROM `wp_clm_participants` WHERE (.+?)(?: ORDER BY [\w, ]+?)?(?: LIMIT \d+)?$/', $sql, $match ) ) {
			return null;
		}
		$conditions = self::conditions( $match[2] );
		$rows       = $this->participants;
		foreach ( $conditions as $condition ) {
			$rows = array_values( array_filter( $rows, self::predicate( $condition ) ) );
		}
		$this->participant_reads[] = array(
			'sql'        => $sql,
			'args'       => $this->args_by_sql[ $sql ] ?? array(),
			'columns'    => $match[1],
			'conditions' => $conditions,
			'ids'        => array_map( static fn ( array $row ): string => (string) $row['id'], $rows ),
		);
		return array(
			'columns' => $match[1],
			'rows'    => $rows,
		);
	}

	/**
	 * Split a WHERE clause into its top-level AND terms.
	 *
	 * @return list<string>
	 */
	private static function conditions( string $where ): array {
		$terms  = array();
		$depth  = 0;
		$start  = 0;
		$length = strlen( $where );
		for ( $i = 0; $i < $length; ++$i ) {
			if ( '(' === $where[ $i ] ) {
				++$depth;
			} elseif ( ')' === $where[ $i ] ) {
				--$depth;
			} elseif ( 0 === $depth && ' AND ' === substr( $where, $i, 5 ) ) {
				$terms[] = substr( $where, $start, $i - $start );
				$start   = $i + 5;
				$i      += 4;
			}
		}
		$terms[] = substr( $where, $start );
		return $terms;
	}

	/** @return callable(array<string,string|null>):bool */
	private static function predicate( string $condition ): callable {
		if ( 1 === preg_match( '/^(?:\w+\.)?active = (\d)$/', $condition, $match ) ) {
			$wanted = $match[1];
			return static fn ( array $row ): bool => $wanted === (string) $row['active'];
		}
		if ( 1 === preg_match( '/^(?:\w+\.)?group_id IN \(([\d, ]+)\)$/', $condition, $match ) ) {
			$groups = array_map( 'intval', explode( ',', $match[1] ) );
			return static fn ( array $row ): bool => in_array( (int) $row['group_id'], $groups, true );
		}
		if ( 1 === preg_match( "/^\((?:\w+\.)?leave_date IS NULL OR (?:\w+\.)?leave_date (>=|>) '(\d{4}-\d{2}-\d{2})'\)$/", $condition, $match ) ) {
			[ , $operator, $date ] = $match;
			return static fn ( array $row ): bool => null === $row['leave_date']
				|| ( '>=' === $operator ? $row['leave_date'] >= $date : $row['leave_date'] > $date );
		}
		throw new LogicException( 'The participants double does not understand the condition ' . $condition . '.' );
	}
}

/**
 * The leave date is a participant's inclusive last day in site time, and nothing
 * clears the Active tick when it passes. Oversight's "who is here now" reads
 * therefore also need the leave date, while someone leaving today is still here.
 */
final class OversightCurrentParticipantsTest extends TestCase {
	private const USER_ID = 7731;
	private const TODAY   = '2030-01-01';

	private OversightCurrentParticipantsWpdb $db;
	/** @var array<string,mixed> */
	private array $original_globals = array();
	/** @var array<int,list<int>> */
	private array $original_group_cache = array();

	protected function setUp(): void {
		foreach (
			array(
				'wpdb',
				'clm_test_users',
				'clm_test_current_user_id',
				'clm_test_user_meta',
				'clm_test_user_meta_updates',
				'clm_test_now',
				'clm_test_timezone',
			) as $key
		) {
			$this->original_globals[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$cache                      = new ReflectionProperty( Access::class, 'group_cache' );
		$this->original_group_cache = $cache->getValue();
		$cache->setValue( null, array() );
		Special_Assignments::clear_cache();

		$this->db                     = new OversightCurrentParticipantsWpdb();
		$this->db->participants       = self::participants();
		$GLOBALS['wpdb']              = $this->db;
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now']      = '2030-01-01 12:00:00';
	}

	protected function tearDown(): void {
		foreach ( $this->original_globals as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, $this->original_group_cache );
		Special_Assignments::clear_cache();
	}

	/** @return array<string,array{string}> */
	public static function assignment_capabilities(): array {
		return array(
			'meeting program' => array( Capabilities::MANAGE_MEETING_PROGRAM ),
			'support roster'  => array( Capabilities::MANAGE_SUPPORT_ROSTER ),
			'public talks'    => array( Capabilities::MANAGE_PUBLIC_TALKS ),
		);
	}

	/**
	 * Site clocks on 1 January 2030 where UTC's date is the same, a day behind
	 * or a day ahead: the site's own date is the one compared.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function site_clocks(): array {
		return array(
			'UTC at noon'                                         => array( 'UTC', '2030-01-01 12:00:00' ),
			'Auckland just after midnight, UTC still 31 Dec'      => array( 'Pacific/Auckland', '2030-01-01 00:30:00' ),
			'Los Angeles just before midnight, UTC already 2 Jan' => array( 'America/Los_Angeles', '2030-01-01 23:30:00' ),
		);
	}

	#[DataProvider( 'assignment_capabilities' )]
	public function test_assignment_directory_lists_active_people_with_their_last_day( string $capability ): void {
		$this->act_with( $capability );

		$directory = Oversight::participant_directory();

		// The support roster decides per week, from each week's meeting dates, so
		// Cal (last day yesterday, Active tick still on) is listed with his leave
		// date: a week before it can still be filled in for him. Inactive people
		// and other groups are not listed.
		self::assertSame( array( 'p-current', 'p-leaves-today', 'p-left-yesterday', 'p-leaves-later' ), array_column( $directory, 'id' ) );
		self::assertSame(
			array(
				'p-current'        => null,
				'p-leaves-today'   => self::TODAY,
				'p-left-yesterday' => '2029-12-31',
				'p-leaves-later'   => '2030-03-31',
			),
			array_column( $directory, 'leaveDate', 'id' )
		);
		self::assertSame(
			array(
				'id'        => 'p-left-yesterday',
				'groupId'   => 2,
				'firstName' => 'Cal',
				'lastName'  => 'Carter',
				'gender'    => 'M',
				'active'    => true,
				'leaveDate' => '2029-12-31',
			),
			$directory[2]
		);
		$read = $this->only_participant_read();
		self::assertSame( 'id, group_id, first_name, last_name, gender, leave_date', $read['columns'] );
		self::assertSame( array( 'active = 1', 'group_id IN (1,2)' ), $read['conditions'] );
		self::assertSame( array( 'wp_clm_participants', 1, 2 ), $read['args'] );
	}

	#[DataProvider( 'site_clocks' )]
	public function test_assignment_directory_leaves_the_date_comparison_to_each_week( string $timezone, string $now ): void {
		$GLOBALS['clm_test_timezone'] = $timezone;
		$GLOBALS['clm_test_now']      = $now;
		$this->act_with( Capabilities::MANAGE_SUPPORT_ROSTER );

		$directory = Oversight::participant_directory();

		// Whatever the site clock says, the list is the same and no date is bound.
		self::assertSame( array( 'p-current', 'p-leaves-today', 'p-left-yesterday', 'p-leaves-later' ), array_column( $directory, 'id' ) );
		self::assertSame( array( 'wp_clm_participants', 1, 2 ), $this->only_participant_read()['args'] );
	}

	public function test_dashboard_participant_count_leaves_out_people_past_their_last_day(): void {
		// No meeting program, emergency, public talk or territory capability, so the
		// participant count is the only statistic read.
		$this->act_with( Capabilities::ACCESS_CONSOLE, Capabilities::VIEW_GROUP_MEMBERS );

		$me = Oversight::me();

		self::assertSame( array( 1, 2 ), $me['groupIds'] );
		// Ann, Ben (last day today) and Dee; not Cal, whose last day was yesterday.
		self::assertSame( array( 'participants' => 3 ), $me['stats'] );
		$read = $this->only_participant_read();
		self::assertSame( 'COUNT(*)', $read['columns'] );
		self::assertSame( array( 'p-current', 'p-leaves-today', 'p-leaves-later' ), $read['ids'] );
		self::assertSame( array( 'wp_clm_participants', self::TODAY, 1, 2 ), $read['args'] );
		self::assertSame(
			array( 'active = 1', "(leave_date IS NULL OR leave_date >= '2030-01-01')", 'group_id IN (1,2)' ),
			$read['conditions']
		);
	}

	#[DataProvider( 'site_clocks' )]
	public function test_emergency_directory_keeps_everyone_and_shows_people_past_their_last_day_as_inactive( string $timezone, string $now ): void {
		$GLOBALS['clm_test_timezone'] = $timezone;
		$GLOBALS['clm_test_now']      = $now;
		$this->act_with( Capabilities::MANAGE_EMERGENCY );

		$directory = Oversight::emergency_participant_directory();

		// Everyone in the user's groups stays listed so a family can still be edited;
		// only Hal, in another group, is left out.
		self::assertSame(
			array(
				'p-current'               => true,
				'p-leaves-today'          => true,
				'p-left-yesterday'        => false,
				'p-leaves-later'          => true,
				'p-inactive'              => false,
				'p-inactive-leaves-later' => false,
				'p-inactive-left'         => false,
			),
			array_column( $directory, 'active', 'id' )
		);
		self::assertSame(
			array(
				'id'        => 'p-left-yesterday',
				'groupId'   => 2,
				'firstName' => 'Cal',
				'lastName'  => 'Carter',
				'active'    => false,
			),
			$directory[2]
		);
		$read = $this->only_participant_read();
		// No Active or leave-date condition, but the leave date is read for the projection.
		self::assertSame( array( 'group_id IN (1,2)' ), $read['conditions'] );
		self::assertSame( array( 'wp_clm_participants', 1, 2 ), $read['args'] );
		self::assertSame( 'id, group_id, first_name, last_name, active, leave_date', $read['columns'] );
	}

	private function act_with( string ...$capabilities ): void {
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User( self::USER_ID, array(), array_fill_keys( $capabilities, true ) );
		$GLOBALS['clm_test_current_user_id']        = self::USER_ID;
	}

	/** @return array{sql:string,args:list<mixed>,columns:string,conditions:list<string>,ids:list<string>} */
	private function only_participant_read(): array {
		self::assertCount( 1, $this->db->participant_reads, 'Expected exactly one read of the participants table.' );
		return $this->db->participant_reads[0];
	}

	/**
	 * Groups 1 and 2 are the user's; group 3 is not. Ordered by last name.
	 *
	 * @return list<array<string,string|null>>
	 */
	private static function participants(): array {
		return array(
			self::participant( 'p-current', 1, 'Ann', 'Able', 'F', true, null ),
			self::participant( 'p-leaves-today', 1, 'Ben', 'Baker', 'M', true, self::TODAY ),
			self::participant( 'p-left-yesterday', 2, 'Cal', 'Carter', 'M', true, '2029-12-31' ),
			self::participant( 'p-leaves-later', 2, 'Dee', 'Dunn', 'F', true, '2030-03-31' ),
			self::participant( 'p-inactive', 2, 'Eve', 'Evans', 'F', false, null ),
			self::participant( 'p-inactive-leaves-later', 1, 'Fay', 'Fox', 'F', false, '2030-06-30' ),
			self::participant( 'p-inactive-left', 1, 'Gus', 'Gray', 'M', false, '2029-06-30' ),
			self::participant( 'p-other-group', 3, 'Hal', 'Hill', 'M', true, null ),
		);
	}

	/** @return array<string,string|null> */
	private static function participant( string $id, int $group_id, string $first_name, string $last_name, string $gender, bool $active, ?string $leave_date ): array {
		return array(
			'id'         => $id,
			'group_id'   => (string) $group_id,
			'first_name' => $first_name,
			'last_name'  => $last_name,
			'gender'     => $gender,
			'active'     => $active ? '1' : '0',
			'leave_date' => $leave_date,
		);
	}
}
