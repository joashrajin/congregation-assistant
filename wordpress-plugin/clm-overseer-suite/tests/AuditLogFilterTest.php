<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Audit_Labels;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Rest\Oversight;
use PHPUnit\Framework\TestCase;

/** A wpdb on SQLite, so that the queries of Oversight::audit() really run. */
final class AuditLogSqliteWpdb {
	public string $prefix     = 'wp_';
	public string $users      = 'wp_users';
	public string $last_error = '';
	public bool $broken       = false;
	public \PDO $pdo;
	/** @var list<int> */
	public array $user_groups = array( 1 );
	/** @var list<string> */
	public array $queries = array();

	public function __construct() {
		$this->pdo = new \PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec(
			'CREATE TABLE wp_users (
				ID INTEGER PRIMARY KEY,
				display_name TEXT NOT NULL
			)'
		);
		$this->pdo->exec(
			'CREATE TABLE wp_clm_groups (
				id INTEGER PRIMARY KEY,
				label TEXT NOT NULL,
				display_order INTEGER NOT NULL DEFAULT 0,
				active INTEGER NOT NULL DEFAULT 1,
				deleted_at TEXT NULL,
				merged_into_group_id INTEGER NULL
			)'
		);
		$this->pdo->exec(
			'CREATE TABLE wp_clm_audit_log (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				event_uuid TEXT NOT NULL,
				occurred_at TEXT NOT NULL,
				actor_user_id INTEGER NULL,
				actor_group_id INTEGER NULL,
				action_name TEXT NOT NULL,
				object_type TEXT NULL,
				object_id TEXT NULL,
				outcome TEXT NOT NULL DEFAULT \'success\'
			)'
		);
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, mixed ...$args ): string {
		if ( preg_match_all( '/%[isd]/', $query ) !== count( $args ) ) {
			throw new \LogicException( 'Placeholder and argument counts differ.' );
		}
		$index = 0;
		$sql   = (string) preg_replace_callback(
			'/%[isd]/',
			function ( array $match ) use ( &$index, $args ): string {
				$value = $args[ $index++ ];
				return match ( $match[0] ) {
					'%i' => '`' . (string) $value . '`',
					'%d' => (string) (int) $value,
					default => $this->pdo->quote( (string) $value ),
				};
			},
			$query
		);
		return trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
	}

	/** @return list<string> */
	public function get_col( string $sql ): array {
		if ( str_contains( $sql, 'wp_clm_overseer_groups' ) ) {
			return array_map( 'strval', $this->user_groups );
		}
		return array();
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $sql, mixed $output = null ): array {
		unset( $output );
		$this->queries[] = $sql;
		// As wpdb on a table with ASCII columns, and as a database that is away.
		if ( 1 === preg_match( '/[^\x00-\x7F]/', $sql ) || $this->broken ) {
			$this->last_error = 'refused';
			return array();
		}
		$stmt            = $this->pdo->query( $sql );
		if ( false === $stmt ) {
			return array();
		}
		$rows = $stmt->fetchAll( \PDO::FETCH_ASSOC );
		return is_array( $rows ) ? $rows : array();
	}
}

final class AuditLogFilterTest extends TestCase {
	private AuditLogSqliteWpdb $db;
	private mixed $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new AuditLogSqliteWpdb();
		$GLOBALS['wpdb']     = $this->db;

		$this->seed_fixtures();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		unset(
			$GLOBALS['clm_test_users'],
			$GLOBALS['clm_test_current_user_id'],
			$GLOBALS['clm_test_user_meta']
		);
		parent::tearDown();
	}

	private function seed_fixtures(): void {
		$this->db->pdo->exec( "INSERT INTO wp_users (ID, display_name) VALUES (10, 'Sarah Chen'), (11, 'David Morales'), (12, 'Zoë Bell')" );
		$this->db->pdo->exec(
			"INSERT INTO wp_clm_groups (id, label, display_order, active, deleted_at, merged_into_group_id) VALUES
			(1, 'Group 1 - Bélair', 1, 1, NULL, NULL),
			(3, 'Group 3 - Northside', 3, 1, NULL, NULL),
			(9, 'Archived Group', 9, 0, '2026-01-01 00:00:00', NULL)"
		);
		$this->db->pdo->exec(
			"INSERT INTO wp_clm_audit_log (event_uuid, occurred_at, actor_user_id, actor_group_id, action_name, object_type, object_id, outcome) VALUES
			('evt-1', '2026-12-26 16:14:00', 10, 1, 'mobile.device.scopes_upgraded', 'mobile_device', 'dev-1', 'success'),
			('evt-2', '2026-12-26 15:52:00', 11, NULL, 'privacy.wordpress_access_erasure_started', 'wp_user', '99', 'success'),
			('evt-3', '2026-12-25 23:39:00', NULL, 3, 'mobile.refresh.reuse', 'mobile_device', 'dev-3', 'failure'),
			('evt-4', '2026-12-20 18:18:00', 12, 1, 'sensitive.bootstrap_legacy_binding_started', 'wp_session', '12', 'success'),
			('evt-5', '2026-11-01 09:00:00', 11, 3, 'mobile.device.disconnect', 'mobile_device', 'dev-9', 'success'),
			('evt-6', '2026-10-15 08:00:00', 10, NULL, 'custom.future_audit_event', 'custom_target', 'x-1', 'success')"
		);
	}

	/**
	 * @param list<int>    $groups
	 * @param list<string> $caps
	 */
	private function act_as( int $user_id, array $caps, array $groups ): void {
		$cap_map = array();
		foreach ( $caps as $cap ) {
			$cap_map[ $cap ] = true;
		}
		$GLOBALS['clm_test_users'][ $user_id ] = new \WP_User( $user_id, array( 'clm_coordinator' ), $cap_map );
		$GLOBALS['clm_test_current_user_id']   = $user_id;
		$this->db->user_groups                 = $groups;
		$GLOBALS['clm_test_user_meta'][ $user_id ][ Access::USER_META_GROUPS ] = $groups;
		Access::refresh_user_group_cache( $user_id );
	}

	/**
	 * @param array<string,mixed> $filters
	 * @return list<string>
	 */
	private static function found( array $filters ): array {
		$result = Oversight::audit( 50, 1, $filters );
		self::assertSame( count( $result['events'] ), $result['total'] );
		return array_column( $result['events'], 'id' );
	}

	private function as_access_manager(): void {
		$this->act_as( 10, array( Capabilities::VIEW_AUDIT, Capabilities::MANAGE_ACCESS ), array( 1 ) );
	}

	public function test_entries_read_as_plain_words(): void {
		$this->as_access_manager();
		$result = Oversight::audit( 50, 1 );

		self::assertSame( 6, $result['total'] );
		self::assertFalse( $result['moreThanTotal'] );
		self::assertFalse( $result['hasMore'] );
		self::assertSame(
			array(
				'id'            => 'evt-1',
				'createdAt'     => '2026-12-26 16:14:00',
				'userId'        => 10,
				'actorName'     => 'Sarah Chen',
				'groupId'       => 1,
				'groupLabel'    => 'Group 1 - Bélair',
				'action'        => 'mobile.device.scopes_upgraded',
				'objectType'    => 'mobile_device',
				'objectId'      => 'dev-1',
				'outcome'       => 'success',
				'actionLabel'   => 'Phone permissions updated',
				'category'      => 'mobile',
				'categoryLabel' => 'Mobile App',
				'objectLabel'   => 'Phone',
				'outcomeLabel'  => 'Done',
			),
			$result['events'][0]
		);
		self::assertSame( array( 'David Morales', 'No group' ), array( $result['events'][1]['actorName'], $result['events'][1]['groupLabel'] ) );
		self::assertSame( array( 'System', 'Failed' ), array( $result['events'][2]['actorName'], $result['events'][2]['outcomeLabel'] ) );
		self::assertSame( array( 'Custom future audit event', 'System' ), array( $result['events'][5]['actionLabel'], $result['events'][5]['categoryLabel'] ) );
		self::assertSame( array( 'global', '1', '3' ), array_column( $result['filterOptions']['groups'], 'value' ), 'A deleted group is no choice.' );
		self::assertSame( array( 'success', 'started', 'failure', 'rejected' ), array_column( $result['filterOptions']['outcomes'], 'value' ) );
		self::assertCount( 13, $result['filterOptions']['categories'] );
	}

	public function test_a_deleted_group_keeps_its_name_and_a_deleted_account_says_so(): void {
		$this->as_access_manager();
		$this->db->pdo->exec(
			"INSERT INTO wp_clm_audit_log (event_uuid, occurred_at, actor_user_id, actor_group_id, action_name, object_type, object_id, outcome) VALUES
			('evt-7', '2026-12-27 01:00:00', 44, 9, 'group.delete', 'group', '9', 'success'),
			('evt-8', '2026-12-27 02:00:00', 10, 77, 'group.delete', 'group', '77', 'success')"
		);
		$events = Oversight::audit( 2, 1 )['events'];
		self::assertSame( array( 'Sarah Chen', 'Deleted group' ), array( $events[0]['actorName'], $events[0]['groupLabel'] ) );
		self::assertSame( array( 'Deleted account', 'Archived Group' ), array( $events[1]['actorName'], $events[1]['groupLabel'] ) );
		self::assertSame( array( 'evt-7' ), self::found( array( 'q' => 'deleted account' ) ) );
		self::assertSame( array( 'evt-8' ), self::found( array( 'q' => 'chen deleted group' ) ) );
	}

	public function test_search_finds_people_and_groups_with_or_without_accents(): void {
		$this->as_access_manager();
		foreach ( array( 'Zoë', 'zoe', 'ZOË bell' ) as $search ) {
			self::assertSame( array( 'evt-4' ), self::found( array( 'q' => $search ) ), $search );
		}
		self::assertSame( array( 'evt-1', 'evt-4' ), self::found( array( 'q' => 'bélair' ) ) );
		self::assertSame( array( 'evt-1', 'evt-4' ), self::found( array( 'q' => 'Belair' ) ) );
		self::assertSame( array(), self::found( array( 'q' => 'José' ) ) );
	}

	public function test_search_finds_the_words_shown_and_the_codes(): void {
		$this->as_access_manager();
		$this->db->pdo->exec(
			"INSERT INTO wp_clm_audit_log (event_uuid, occurred_at, actor_user_id, actor_group_id, action_name, object_type, object_id, outcome) VALUES
			('evt-7', '2026-12-27 01:00:00', 11, 1, 'attendance.save', 'attendance_month', '2026-12', 'success')"
		);
		foreach (
			array(
				'Meeting attendance saved'     => array( 'evt-7' ),
				'attendance.save'              => array( 'evt-7' ),
				'attendance_month'             => array( 'evt-7' ),
				'permissions updated'          => array( 'evt-1' ),
				'chen phone'                   => array( 'evt-1' ),
				'mobile failed'                => array( 'evt-3' ),
				'group 3'                      => array( 'evt-3', 'evt-5' ),
				'custom future'                => array( 'evt-6' ),
				'100% _'                       => array(),
			) as $search => $expected
		) {
			self::assertSame( $expected, self::found( array( 'q' => $search ) ), $search );
		}
		self::assertContains( 'evt-3', self::found( array( 'q' => 'System' ) ), 'Entries nobody made are by System.' );
	}

	public function test_filters_narrow_the_log_together(): void {
		$this->as_access_manager();
		$this->db->pdo->exec(
			"INSERT INTO wp_clm_audit_log (event_uuid, occurred_at, actor_user_id, actor_group_id, action_name, object_type, object_id, outcome) VALUES
			('evt-7', '2026-09-02 01:00:00', 11, NULL, 'event.create', 'congregation_event', 'e', 'success'),
			('evt-8', '2026-09-01 01:00:00', 11, NULL, 'access.capabilities_change_compensated', 'wp_user', '3', 'error')"
		);
		self::assertSame( array( 'evt-1', 'evt-3', 'evt-5' ), self::found( array( 'category' => 'mobile' ) ) );
		self::assertSame( array( 'evt-7' ), self::found( array( 'category' => 'schedule' ) ) );
		self::assertSame( array( 'evt-6' ), self::found( array( 'category' => 'system' ) ), 'System holds what no other category has.' );
		self::assertSame( array(), self::found( array( 'category' => 'talks' ) ) );
		self::assertSame( array( 'evt-3', 'evt-8' ), self::found( array( 'outcome' => 'failure' ) ) );
		self::assertSame( array( 'evt-2', 'evt-6', 'evt-7', 'evt-8' ), self::found( array( 'group_id' => 'global' ) ) );
		self::assertSame( array( 'evt-3' ), self::found( array( 'group_id' => '3', 'outcome' => 'failure', 'category' => 'mobile', 'q' => 'phone' ) ) );

		// Every entry stands in exactly one category.
		$found = array();
		foreach ( Audit_Labels::category_options() as $option ) {
			$found = array_merge( $found, self::found( array( 'category' => $option['value'] ) ) );
		}
		sort( $found );
		self::assertSame( array( 'evt-1', 'evt-2', 'evt-3', 'evt-4', 'evt-5', 'evt-6', 'evt-7', 'evt-8' ), $found );

		$second = Oversight::audit( 1, 2, array( 'category' => 'mobile' ) );
		self::assertSame( array( 3, true, 'evt-3' ), array( $second['total'], $second['hasMore'], $second['events'][0]['id'] ) );
	}

	/** 25 December starts two hours earlier in South Africa, and five hours later in New York, than in UTC. */
	public function test_a_day_starts_at_the_congregations_midnight(): void {
		$this->as_access_manager();
		$this->db->pdo->exec(
			"INSERT INTO wp_clm_audit_log (event_uuid, occurred_at, actor_user_id, actor_group_id, action_name, object_type, object_id, outcome) VALUES
			('night-1', '2026-12-24 21:59:59', 10, 1, 'group.update', 'group', '1', 'success'),
			('night-2', '2026-12-24 22:00:00', 10, 1, 'group.update', 'group', '1', 'success'),
			('night-3', '2026-12-25 04:59:59', 10, 1, 'group.update', 'group', '1', 'success')"
		);
		$groups = array( 'category' => 'groups', 'from' => '2026-12-25' );
		try {
			$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
			self::assertSame( array( 'night-3', 'night-2' ), self::found( $groups ) );
			$GLOBALS['clm_test_timezone'] = 'America/New_York';
			self::assertSame( array(), self::found( $groups ) );
		} finally {
			$GLOBALS['clm_test_timezone'] = 'UTC';
		}
	}

	public function test_a_reader_sees_only_the_own_groups_whatever_is_asked(): void {
		$this->act_as( 10, array( Capabilities::VIEW_AUDIT ), array( 1 ) );
		self::assertSame( array( 'evt-1', 'evt-4', 'evt-6' ), self::found( array() ) );
		self::assertSame( array(), self::found( array( 'group_id' => '3' ) ) );
		self::assertSame( array( 'evt-6' ), self::found( array( 'group_id' => 'global' ) ) );
		self::assertSame( array(), self::found( array( 'q' => 'Morales' ) ) );
		self::assertSame( array( 'evt-1' ), self::found( array( 'q' => 'mobile' ) ) );
		self::assertSame( array( 'global', '1' ), array_column( Oversight::audit( 50, 1 )['filterOptions']['groups'], 'value' ) );
	}

	public function test_a_failed_read_is_an_error_and_not_an_empty_log(): void {
		$this->as_access_manager();
		$this->db->broken = true;
		$this->expectException( \RuntimeException::class );
		Oversight::audit( 50, 1 );
	}

	public function test_a_big_log_is_counted_only_so_far(): void {
		$this->as_access_manager();
		$this->db->pdo->exec(
			"WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 10100)
			INSERT INTO wp_clm_audit_log (event_uuid, occurred_at, actor_user_id, actor_group_id, action_name, object_type, object_id, outcome)
			SELECT 'n-' || i, '2026-01-01 00:00:00', 10, 1, 'group.update', 'group', '1', 'success' FROM n"
		);
		$result = Oversight::audit( 100, 1 );
		self::assertSame( array( 10000, true, true ), array( $result['total'], $result['moreThanTotal'], $result['hasMore'] ) );
		self::assertCount( 100, $result['events'] );
		self::assertCount( 6, Oversight::audit( 100, 102 )['events'], 'The entries beyond the count can still be reached.' );
	}

	public function test_invalid_filters_are_refused(): void {
		$this->as_access_manager();
		foreach (
			array(
				array( 'category' => 'nonexistent' ),
				array( 'group_id' => 'abc' ),
				array( 'group_id' => '0' ),
				array( 'outcome' => 'error' ),
				array( 'from' => '2026-02-31' ),
				array( 'from' => 'yesterday' ),
				array( 'q' => str_repeat( 'a', 101 ) ),
				array( 'q' => "\xC3\x28" ),
				array( 'q' => array( 'a' ) ),
			) as $filters
		) {
			try {
				Oversight::audit( 50, 1, $filters );
				self::fail( 'Expected a refusal of ' . print_r( $filters, true ) );
			} catch ( Domain_Error $error ) {
				self::assertSame( array( 400, 'invalid_audit_filter' ), array( $error->status(), $error->error_code() ) );
			}
		}
		self::assertSame( array(), self::found( array( 'q' => str_repeat( 'ë', 100 ) ) ), 'Letters are counted, not bytes.' );
	}

	public function test_the_route_passes_the_filters_on(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertSame( 1, preg_match( "~'/audit',.*?'/access/groups'~s", $routes, $match ) );
		self::assertStringContainsString( "'clm_view_audit'", $match[0] );
		foreach ( array( 'per_page', 'page', 'q', 'category', 'group_id', 'outcome', 'from' ) as $parameter ) {
			self::assertStringContainsString( "get_param( '{$parameter}' )", $match[0] );
		}
	}
}
