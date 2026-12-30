<?php
/**
 * Directory of current publishers (phone, iPad and the console's directory).
 *
 * A leave date is the inclusive last day in site time, and nothing clears the
 * Active tick when it passes. So the directory itself leaves out anyone whose
 * last day is over, while someone leaving today, or later, is still listed.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

/**
 * In-memory database double that runs the bound SQL against fixture rows.
 *
 * prepare() binds placeholders in order, as wpdb::prepare does, and fails
 * loudly when the placeholder and argument counts differ. get_results() then
 * applies every condition of the bound WHERE clause, the ORDER BY and the
 * LIMIT; a condition it does not understand fails instead of being ignored,
 * so a test sees the rows the database would really return.
 */
final class ParticipantDirectoryTestWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 0;
	/** @var array<string,list<array<string,mixed>>> Rows by full table name. */
	public array $tables = array();
	/** @var array<int,list<int>> Active group scopes by WordPress user ID. */
	public array $scopes = array();
	/** @var list<string> Bound SQL given to get_results(), in order. */
	public array $queries = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();

	public function prepare( string $query, mixed ...$args ): string {
		if ( preg_match_all( '/%[isd]/', $query ) !== count( $args ) ) {
			throw new LogicException( 'Placeholder and argument counts differ.' );
		}
		$index = 0;
		return (string) preg_replace_callback(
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
	}

	/**
	 * Answer Access's authoritative group-scope lookups.
	 *
	 * @return list<string>
	 */
	public function get_col( string $query ): array {
		if ( 1 === preg_match( '/FROM\s+`[^`]*clm_overseer_groups`.*\bog\.user_id\s*=\s*(\d+)\s+AND\s+og\.revoked_at\s+IS\s+NULL/s', $query, $match ) ) {
			return array_map( 'strval', $this->scopes[ (int) $match[1] ] ?? array() );
		}
		throw new LogicException( 'Unexpected get_col query: ' . $query );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		$this->queries[] = $query;
		if (
			1 !== preg_match( '/^\s*SELECT\s+(?<columns>.+?)\s+FROM\s+`(?<table>[^`]+)`\s+WHERE\s+(?<where>.+?)\s+ORDER BY\s+(?<order>.+?)(?:\s+LIMIT\s+(?<limit>\d+))?\s*$/s', $query, $parts )
			|| ! isset( $this->tables[ $parts['table'] ] )
		) {
			throw new LogicException( 'Unexpected get_results query: ' . $query );
		}
		$rows = $this->tables[ $parts['table'] ];
		// Top-level ANDs only: the AND must not sit inside parentheses.
		foreach ( (array) preg_split( '/\s+AND\s+(?![^()]*\))/', $parts['where'] ) as $condition ) {
			$rows = array_values( array_filter( $rows, self::condition( trim( (string) $condition ) ) ) );
		}
		$order = array_map( 'trim', explode( ',', $parts['order'] ) );
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $order ): int {
				foreach ( $order as $column ) {
					$compared = strcmp( (string) self::value( $a, $column ), (string) self::value( $b, $column ) );
					if ( 0 !== $compared ) {
						return $compared;
					}
				}
				return 0;
			}
		);
		if ( isset( $parts['limit'] ) && '' !== $parts['limit'] ) {
			$rows = array_slice( $rows, 0, (int) $parts['limit'] );
		}
		$columns = array_map( 'trim', explode( ',', $parts['columns'] ) );
		return array_map(
			static function ( array $row ) use ( $columns ): array {
				$out = array();
				foreach ( $columns as $column ) {
					$out[ $column ] = self::value( $row, $column );
				}
				return $out;
			},
			$rows
		);
	}

	public function get_var( string $query ): mixed {
		throw new LogicException( 'Unexpected get_var query: ' . $query );
	}

	public function get_row( string $query, mixed $output = null ): mixed {
		unset( $output );
		throw new LogicException( 'Unexpected get_row query: ' . $query );
	}

	/**
	 * Record an insert, such as an audit event.
	 *
	 * @param array<string,mixed> $data
	 */
	public function insert( string $table, array $data, mixed $format = null ): int {
		unset( $format );
		$this->inserts[] = array(
			'table' => $table,
			'data'  => $data,
		);
		++$this->insert_id;
		return 1;
	}

	/**
	 * Turn one WHERE condition into a row filter, refusing anything unknown.
	 *
	 * @return callable(array<string,mixed>):bool
	 */
	private static function condition( string $condition ): callable {
		if ( 1 === preg_match( '/^(\w+)\s*=\s*(\d+)$/', $condition, $match ) ) {
			return static fn ( array $row ): bool => (int) self::value( $row, $match[1] ) === (int) $match[2];
		}
		if ( 1 === preg_match( '/^(\w+)\s+IN\s*\(\s*(\d+(?:\s*,\s*\d+)*)\s*\)$/', $condition, $match ) ) {
			$ids = array_map( 'intval', explode( ',', $match[2] ) );
			return static fn ( array $row ): bool => in_array( (int) self::value( $row, $match[1] ), $ids, true );
		}
		if ( 1 === preg_match( '/^(\w+)\s+IS\s+NULL$/', $condition, $match ) ) {
			return static fn ( array $row ): bool => null === self::value( $row, $match[1] );
		}
		if (
			1 === preg_match( "/^\\(\\s*(\\w+)\\s+IS\\s+NULL\\s+OR\\s+(\\w+)\\s*(>=|<=|>|<|=)\\s*'([^']*)'\\s*\\)$/", $condition, $match )
			&& $match[1] === $match[2]
		) {
			return static function ( array $row ) use ( $match ): bool {
				$value = self::value( $row, $match[1] );
				if ( null === $value ) {
					return true;
				}
				$compared = strcmp( (string) $value, $match[4] );
				return match ( $match[3] ) {
					'>=' => $compared >= 0,
					'<=' => $compared <= 0,
					'>' => $compared > 0,
					'<' => $compared < 0,
					default => 0 === $compared,
				};
			};
		}
		throw new LogicException( 'Unsupported WHERE condition: ' . $condition );
	}

	/**
	 * Read one column of a fixture row, refusing a column the table lacks.
	 *
	 * @param array<string,mixed> $row
	 */
	private static function value( array $row, string $column ): mixed {
		if ( ! array_key_exists( $column, $row ) ) {
			throw new LogicException( 'Unknown column: ' . $column );
		}
		return $row[ $column ];
	}
}

final class ParticipantDirectoryTest extends TestCase {
	/** An overseer of groups 1 and 2; group 3 is outside his scope. */
	private const USER_ID = 993417;

	private mixed $original_wpdb;
	/** @var array<int,mixed> */
	private array $original_users;
	private int $original_user_id;
	private mixed $original_now;
	private mixed $original_timezone;
	/** @var array<int,mixed> */
	private array $original_user_meta;
	/** @var list<mixed> */
	private array $original_user_meta_updates;
	private mixed $original_device;

	protected function setUp(): void {
		$this->original_wpdb              = $GLOBALS['wpdb'];
		$this->original_users             = $GLOBALS['clm_test_users'];
		$this->original_user_id           = (int) $GLOBALS['clm_test_current_user_id'];
		$this->original_now               = $GLOBALS['clm_test_now'];
		$this->original_timezone          = $GLOBALS['clm_test_timezone'];
		$this->original_user_meta         = $GLOBALS['clm_test_user_meta'];
		$this->original_user_meta_updates = $GLOBALS['clm_test_user_meta_updates'];
		$this->original_device            = ( new ReflectionProperty( Mobile::class, 'device' ) )->getValue();
		// Pin the clock the fixtures are written for, whatever an earlier test left.
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now']      = '2030-01-01 12:00:00';
	}

	protected function tearDown(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, $this->original_device );
		$GLOBALS['wpdb']                       = $this->original_wpdb;
		$GLOBALS['clm_test_users']             = $this->original_users;
		$GLOBALS['clm_test_current_user_id']   = $this->original_user_id;
		$GLOBALS['clm_test_now']               = $this->original_now;
		$GLOBALS['clm_test_timezone']          = $this->original_timezone;
		$GLOBALS['clm_test_user_meta']         = $this->original_user_meta;
		$GLOBALS['clm_test_user_meta_updates'] = $this->original_user_meta_updates;
	}

	public function test_the_directory_lists_current_publishers_and_still_lists_someone_leaving_today(): void {
		$db = $this->signed_in();

		$directory = Participants::list( array( 'directory' => true ) );

		// Owen's last day (yesterday) is over although his Active tick is still
		// on; Tom's last day is today, so he is still here. Ivan is not active
		// and Elsa's group is outside the overseer's scope.
		self::assertSame( array( 'p-current', 'p-later', 'p-today' ), array_column( $directory, 'id' ) );
		self::assertSame(
			array(
				'id'        => 'p-today',
				'groupId'   => 1,
				'firstName' => 'Tom',
				'lastName'  => 'Today',
				'gender'    => 'M',
				'active'    => true,
			),
			$directory[2]
		);
		$queries = self::participant_queries( $db );
		self::assertCount( 1, $queries );
		self::assertStringContainsString(
			"FROM `wp_clm_participants` WHERE active = 1 AND group_id IN (1,2) AND (leave_date IS NULL OR leave_date >= '2030-01-01') ORDER BY ",
			$queries[0]
		);
	}

	public function test_the_last_day_ends_at_midnight_in_the_site_time_zone(): void {
		$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
		$db                           = $this->signed_in();

		// 23:30 on 31 December in Johannesburg: still Owen's last day.
		$GLOBALS['clm_test_now'] = '2029-12-31 23:30:00';
		self::assertSame(
			array( 'p-current', 'p-later', 'p-overdue', 'p-today' ),
			array_column( Participants::list( array( 'directory' => true ) ), 'id' )
		);

		// Half an hour after the site's midnight his day is over, although it is
		// still 31 December in UTC.
		$GLOBALS['clm_test_now'] = '2030-01-01 00:30:00';
		self::assertSame( '2029-12-31', current_datetime()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d' ) );
		self::assertSame(
			array( 'p-current', 'p-later', 'p-today' ),
			array_column( Participants::list( array( 'directory' => true ) ), 'id' )
		);

		$queries = self::participant_queries( $db );
		self::assertCount( 2, $queries );
		self::assertStringContainsString( "(leave_date IS NULL OR leave_date >= '2029-12-31')", $queries[0] );
		self::assertStringContainsString( "(leave_date IS NULL OR leave_date >= '2030-01-01')", $queries[1] );
	}

	public function test_the_phone_directory_sends_current_publishers_and_gender_only_to_an_editing_phone(): void {
		$db     = $this->signed_in();
		$device = new ReflectionProperty( Mobile::class, 'device' );

		$device->setValue(
			null,
			array(
				'id'     => 'directory-editor-phone',
				'mode'   => 'admin',
				'scopes' => 'participants:read participants:write',
			)
		);
		$editor = Mobile::participants();

		$device->setValue(
			null,
			array(
				'id'     => 'directory-reader-phone',
				'mode'   => 'admin',
				'scopes' => 'participants:read',
			)
		);
		$reader = Mobile::participants();

		// Labels of the overseer's own active groups only, ordered by label.
		$groups = array(
			array(
				'id'    => 2,
				'label' => 'East',
			),
			array(
				'id'    => 1,
				'label' => 'North',
			),
		);
		self::assertSame(
			array(
				'groups'       => $groups,
				'participants' => array(
					array( 'id' => 'p-current', 'groupId' => 1, 'firstName' => 'Carla', 'lastName' => 'Current', 'gender' => 'F' ),
					array( 'id' => 'p-later', 'groupId' => 2, 'firstName' => 'Lena', 'lastName' => 'Later', 'gender' => 'F' ),
					array( 'id' => 'p-today', 'groupId' => 1, 'firstName' => 'Tom', 'lastName' => 'Today', 'gender' => 'M' ),
				),
			),
			$editor
		);
		self::assertSame(
			array(
				'groups'       => $groups,
				'participants' => array(
					array( 'id' => 'p-current', 'groupId' => 1, 'firstName' => 'Carla', 'lastName' => 'Current' ),
					array( 'id' => 'p-later', 'groupId' => 2, 'firstName' => 'Lena', 'lastName' => 'Later' ),
					array( 'id' => 'p-today', 'groupId' => 1, 'firstName' => 'Tom', 'lastName' => 'Today' ),
				),
			),
			$reader
		);

		// One audit event per request, counting the people actually sent.
		$audits = self::audit_rows( $db );
		self::assertCount( 2, $audits );
		foreach ( $audits as $audit ) {
			self::assertSame( 'mobile.participants.list', $audit['action_name'] );
			self::assertSame( 'participant_collection', $audit['object_type'] );
			self::assertSame( hash( 'sha256', '1|2' ), $audit['object_id'] );
			self::assertSame( self::USER_ID, $audit['actor_user_id'] );
			self::assertSame( 'success', $audit['outcome'] );
			self::assertSame( array( 'count' => 3 ), json_decode( (string) $audit['metadata'], true ) );
		}
	}

	/** Sign in an overseer of groups 1 and 2 over the fixture congregation. */
	private function signed_in(): ParticipantDirectoryTestWpdb {
		$db         = new ParticipantDirectoryTestWpdb();
		$db->tables = array(
			'wp_clm_participants' => array(
				self::person( 'p-current', 1, 'Carla', 'Current', 'F', 1, null ),
				self::person( 'p-today', 1, 'Tom', 'Today', 'M', 1, '2030-01-01' ),
				self::person( 'p-later', 2, 'Lena', 'Later', 'F', 1, '2030-03-31' ),
				self::person( 'p-overdue', 1, 'Owen', 'Overdue', 'M', 1, '2029-12-31' ),
				self::person( 'p-inactive', 2, 'Ivan', 'Inactive', 'M', 0, null ),
				self::person( 'p-elsewhere', 3, 'Elsa', 'Elsewhere', 'F', 1, null ),
			),
			'wp_clm_groups'       => array(
				array( 'id' => '1', 'label' => 'North', 'active' => '1', 'deleted_at' => null ),
				array( 'id' => '2', 'label' => 'East', 'active' => '1', 'deleted_at' => null ),
				array( 'id' => '3', 'label' => 'West', 'active' => '1', 'deleted_at' => null ),
			),
		);
		$db->scopes = array( self::USER_ID => array( 1, 2 ) );
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User(
			self::USER_ID,
			array(),
			array(
				'clm_access_console'     => true,
				'clm_view_group_members' => true,
			)
		);
		$GLOBALS['clm_test_current_user_id'] = self::USER_ID;
		$GLOBALS['wpdb']                     = $db;
		Access::refresh_user_groups( self::USER_ID );
		return $db;
	}

	/**
	 * One participants row as wpdb returns it (numbers as strings).
	 *
	 * @return array<string,mixed>
	 */
	private static function person( string $id, int $group_id, string $first_name, string $last_name, string $gender, int $active, ?string $leave_date ): array {
		return array(
			'id'         => $id,
			'group_id'   => (string) $group_id,
			'first_name' => $first_name,
			'last_name'  => $last_name,
			'gender'     => $gender,
			'active'     => (string) $active,
			'leave_date' => $leave_date,
		);
	}

	/** @return list<string> */
	private static function participant_queries( ParticipantDirectoryTestWpdb $db ): array {
		return array_values(
			array_filter( $db->queries, static fn ( string $query ): bool => str_contains( $query, '`wp_clm_participants`' ) )
		);
	}

	/** @return list<array<string,mixed>> */
	private static function audit_rows( ParticipantDirectoryTestWpdb $db ): array {
		$rows = array();
		foreach ( $db->inserts as $insert ) {
			if ( str_ends_with( $insert['table'], 'clm_audit_log' ) ) {
				$rows[] = $insert['data'];
			}
		}
		return $rows;
	}
}
