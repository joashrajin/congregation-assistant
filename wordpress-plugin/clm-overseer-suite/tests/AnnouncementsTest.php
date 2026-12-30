<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Private_Media;
use CLM\OverseerSuite\Domain\Announcements;
use CLM\OverseerSuite\Domain\Domain_Error;
use PHPUnit\Framework\TestCase;

/** In-memory wpdb double for Notice Board notices, participants, devices, and attachments. */
final class AnnouncementsWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<string,array<string,mixed>> */
	public array $messages = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var list<array{id:int,label:string,active:int,display_order:int}> */
	public array $groups = array(
		array(
			'id'            => 1,
			'label'         => 'Group 1',
			'active'        => 1,
			'display_order' => 1,
		),
		array(
			'id'            => 2,
			'label'         => 'Group 2',
			'active'        => 1,
			'display_order' => 2,
		),
	);
	/** @var array<string,array<string,mixed>> */
	public array $privateMedia = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var list<string> */
	public array $deletes = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();
	/** @var array{0:array<string,array<string,mixed>>,1:array<string,array<string,mixed>>}|null */
	private ?array $snapshot = null;

	/**
	 * Fail for a column the real table doesn't have: this double once had an
	 * invented one, and the group list was empty on every real site.
	 *
	 * @param list<mixed> $args
	 */
	private static function assertRealColumns( string $query, array $args ): void {
		static $installer = null;
		$installer ??= (string) file_get_contents( __DIR__ . '/../src/Installer.php' );
		if ( 1 !== preg_match( '/^SELECT ([a-z_, ]+) FROM %i(?: WHERE .*?)?(?: ORDER BY ([a-zA-Z_, ]+?))?(?: LIMIT .*)?(?: FOR UPDATE)?$/s', $query, $match ) ) {
			return;
		}
		$table = str_replace( 'wp_clm_', '', (string) $args[0] );
		if ( 1 !== preg_match( "/CREATE TABLE \\{\\\$tables\\['" . preg_quote( $table, '/' ) . "'\\]\\} \\((.*?)\\n\\t\\t\\) /s", $installer, $create ) ) {
			TestCase::fail( "No such table: $table" );
		}
		$names = array_map( 'trim', explode( ',', $match[1] . ',' . preg_replace( '/ (ASC|DESC)/', '', $match[2] ?? '' ) ) );
		foreach ( array_filter( $names ) as $name ) {
			TestCase::assertMatchesRegularExpression( '/^\s*' . $name . ' /m', $create[1], "The table $table has no column $name." );
		}
	}

	/**
	 * What the query itself asks: a query without the leave date finds people who have left.
	 *
	 * @param array<string,mixed>                   $row
	 * @param array{query:string,args:list<mixed>} $prepared
	 */
	private static function isWithTheCongregation( array $row, array $prepared ): bool {
		return ! str_contains( $prepared['query'], 'active = 1 AND (leave_date IS NULL OR leave_date >= %s)' )
			|| null === ( $row['leave_date'] ?? null )
			|| $row['leave_date'] >= $prepared['args'][ count( $prepared['args'] ) - 1 ];
	}

	public function prepare( string $query, mixed ...$args ): string {
		self::assertRealColumns( $query, $args );
		$token                    = 'announcements_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return array();
		}
		$table = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'participants' ) ) {
			return array_values( array_filter( $this->participants, static fn( array $row ): bool => self::isWithTheCongregation( $row, $prepared ) ) );
		}
		if ( str_contains( $table, 'groups' ) ) {
			return array_values(
				array_filter(
					$this->groups,
					static fn( array $g ): bool => 1 === (int) $g['active']
				)
			);
		}
		if ( str_contains( $table, 'private_media' ) ) {
			$query = $prepared['query'];
			$args  = $prepared['args'];
			if ( str_contains( $query, 'owner_id IN (' ) ) {
				$owner_type = (string) ( $args[1] ?? '' );
				$owner_ids  = array_map( 'strval', array_slice( $args, 2 ) );
				$matched    = array();
				foreach ( $this->privateMedia as $row ) {
					if ( ( $row['owner_type'] ?? '' ) === $owner_type && in_array( (string) ( $row['owner_id'] ?? '' ), $owner_ids, true ) && null === ( $row['deleted_at'] ?? null ) ) {
						$matched[] = $row;
					}
				}
				return $matched;
			}
			if ( str_contains( $query, 'owner_type = %s AND owner_id = %s' ) ) {
				$owner_type = (string) ( $args[1] ?? '' );
				$owner_id   = (string) ( $args[2] ?? '' );
				$matched    = array();
				foreach ( $this->privateMedia as $row ) {
					if ( ( $row['owner_type'] ?? '' ) === $owner_type && (string) ( $row['owner_id'] ?? '' ) === $owner_id && null === ( $row['deleted_at'] ?? null ) ) {
						$matched[] = $row;
					}
				}
				return $matched;
			}
			return array();
		}
		if ( ! str_contains( $table, 'announcements' ) ) {
			return array();
		}
		$pinned_first = str_contains( $prepared['query'], 'ORDER BY is_pinned DESC' );
		$rows         = array_values( $this->showing( (string) $prepared['args'][1] ) );
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( $pinned_first ? (int) ( $b['is_pinned'] ?? 0 ) : 0, $b['created_at'], $b['id'] )
				<=> array( $pinned_first ? (int) ( $a['is_pinned'] ?? 0 ) : 0, $a['created_at'], $a['id'] )
		);
		return array_slice( $rows, 0, isset( $prepared['args'][2] ) ? (int) $prepared['args'][2] : null );
	}

	/** @return list<string> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return array();
		}
		$table = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'announcements' ) && str_contains( $prepared['query'], 'id IN (SELECT owner_id' ) ) {
			$cutoff = (string) ( $prepared['args'][1] ?? '' );
			$owners = array();
			foreach ( $this->privateMedia as $row ) {
				if ( null === ( $row['deleted_at'] ?? null ) ) {
					$owners[] = (string) $row['owner_id'];
				}
			}
			$ids = array();
			foreach ( $this->messages as $row ) {
				$expired  = null !== ( $row['expires_at'] ?? null ) && (string) $row['expires_at'] < $cutoff;
				$disabled = null !== ( $row['disabled_at'] ?? null ) && (string) $row['disabled_at'] < $cutoff;
				if ( ( $expired || $disabled ) && in_array( (string) $row['id'], $owners, true ) ) {
					$ids[] = (string) $row['id'];
				}
			}
			return $ids;
		}
		if ( str_contains( $table, 'private_media' ) ) {
			$owner_ids = array_slice( $prepared['args'], 2 );
			if ( str_contains( $prepared['query'], 'created_by <> %d' ) ) {
				$user_id = array_pop( $owner_ids );
				return array_column( array_filter( $this->privateMedia, static fn( array $row ): bool => null === ( $row['deleted_at'] ?? null ) && in_array( $row['owner_id'], $owner_ids, true ) && $user_id !== $row['created_by'] ), 'id' );
			}
			return array_column( array_filter( $this->privateMedia, static fn( array $row ): bool => null === ( $row['deleted_at'] ?? null ) && in_array( $row['owner_id'], $owner_ids, true ) ), 'id' );
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return null;
		}
		$table = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'announcements' ) ) {
			$id      = (string) ( $prepared['args'][1] ?? '' );
			$now     = (string) ( $prepared['args'][2] ?? '' );
			$showing = $this->showing( $now );
			return $showing[ $id ] ?? null;
		}
		if ( str_contains( $table, 'participants' ) ) {
			$row = $this->participants[ (string) ( $prepared['args'][1] ?? '' ) ] ?? null;
			return null !== $row && self::isWithTheCongregation( $row, $prepared ) ? $row : null;
		}
		return null;
	}

	public function get_var( string $token ): mixed {
		if ( 'SELECT DATABASE()' === $token ) {
			return 'announcements_test';
		}
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return null;
		}
		if ( str_contains( $prepared['query'], 'GET_LOCK' ) || str_contains( $prepared['query'], 'RELEASE_LOCK' ) ) {
			return '1';
		}
		$table = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'groups' ) ) {
			$group_id = (int) ( $prepared['args'][1] ?? 0 );
			foreach ( $this->groups as $group ) {
				if ( $group['id'] === $group_id && 1 === $group['active'] ) {
					return (string) $group_id;
				}
			}
			return null;
		}
		if ( ! str_contains( $table, 'announcements' ) ) {
			return null;
		}
		$args = $prepared['args'];
		if ( str_contains( $prepared['query'], 'COUNT(*)' ) ) {
			return (string) count( $this->showing( (string) $args[1] ) );
		}
		$showing = $this->showing( (string) $args[2] );
		return isset( $showing[ $args[1] ] ) ? $args[1] : null;
	}

	public function query( string $query ): int {
		if ( 'START TRANSACTION' === $query ) {
			$this->snapshot = array( $this->messages, $this->privateMedia );
		} elseif ( 'ROLLBACK' === $query && null !== $this->snapshot ) {
			[ $this->messages, $this->privateMedia ] = $this->snapshot;
		}
		if ( isset( $this->prepared[ $query ] ) ) {
			$entry = $this->prepared[ $query ];
			$table = (string) ( $entry['args'][0] ?? '' );
			if ( str_contains( $table, 'private_media' ) && str_contains( $entry['query'], 'deleted_at = %s' ) ) {
				$now = (string) ( $entry['args'][2] ?? '' );
				$id  = (string) ( $entry['args'][4] ?? '' );
				if ( isset( $this->privateMedia[ $id ] ) && null === ( $this->privateMedia[ $id ]['deleted_at'] ?? null ) ) {
					$this->privateMedia[ $id ]['deleted_at'] = $now;
				}
				return 1;
			}
			$this->deletes[] = $entry['query'] . ' ' . implode( ' ', array_map( 'strval', $entry['args'] ) );
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'audit' ) ) {
			$this->auditRows[] = $data;
			return 1;
		}
		if ( str_contains( $table, 'private_media' ) ) {
			$this->privateMedia[ (string) $data['id'] ] = $data;
			return 1;
		}
		$this->messages[ (string) $data['id'] ] = $data;
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int {
		if ( str_contains( $table, 'private_media' ) ) {
			$id = (string) $where['id'];
			if ( isset( $this->privateMedia[ $id ] ) ) {
				$this->privateMedia[ $id ] = array_replace( $this->privateMedia[ $id ], $data );
			}
			return 1;
		}
		$this->messages[ (string) $where['id'] ] = array_replace( $this->messages[ (string) $where['id'] ], $data );
		return 1;
	}

	/** @return array<string,array<string,mixed>> */
	private function showing( string $now ): array {
		return array_filter(
			$this->messages,
			static fn( array $row ): bool => null === ( $row['disabled_at'] ?? null )
				&& ( null === ( $row['expires_at'] ?? null ) || (string) $row['expires_at'] > $now )
		);
	}
}

final class AnnouncementsTest extends TestCase {
	private const COORDINATOR      = 991001;
	private const SECRETARY        = 991002;
	private const SERVICE_OVERSEER = 991003;
	private const GROUP_OVERSEER   = 991004;
	private const DRIFTED          = 991005;

	private mixed $originalWpdb;
	private mixed $originalUsers;
	private mixed $originalSsl;
	private AnnouncementsWpdb $db;

	protected function setUp(): void {
		$this->originalWpdb  = $GLOBALS['wpdb'];
		$this->originalUsers = $GLOBALS['clm_test_users'] ?? array();
		$this->originalSsl   = $GLOBALS['clm_test_ssl'] ?? false;
		$this->db            = new AnnouncementsWpdb();
		$GLOBALS['wpdb']     = $this->db;
		// Distinct message identifiers.
		$GLOBALS['clm_test_uuid_counter'] = 0;
		$this->addAccount( self::COORDINATOR, Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults(), 'Josh Rowan' );
		$this->addAccount( self::SECRETARY, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults(), 'Sam Secretary' );
		$this->addAccount( self::SERVICE_OVERSEER, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults(), 'Sol Overseer' );
		$this->addAccount( self::GROUP_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults(), 'Gail Group' );
		// A Coordinator whose account no longer matches the fixed profile.
		$this->addAccount( self::DRIFTED, Capabilities::ROLE_COORDINATOR, array_slice( Capabilities::coordinator_defaults(), 1 ), 'Drift' );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_ssl']             = $this->originalSsl;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset( $GLOBALS['clm_test_uuid_counter'] );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
	}

	public function test_the_table_is_part_of_the_schema(): void {
		self::assertSame( 'wp_clm_announcements', Installer::table( 'announcements' ) );
		$installer = (string) file_get_contents( __DIR__ . '/../src/Installer.php' );
		self::assertStringContainsString( "CREATE TABLE {\$tables['announcements']} (", $installer );
		self::assertStringContainsString( 'KEY active_until (disabled_at,expires_at)', $installer );
		self::assertStringContainsString( 'KEY pinned_created (is_pinned,created_at)', $installer );
		self::assertStringContainsString( 'KEY audience_scope (audience_type,audience_group_id)', $installer );
	}

	public function test_only_the_coordinator_and_secretary_may_send(): void {
		self::assertSame( Capabilities::ROLE_COORDINATOR, Capabilities::exact_messaging_role( $this->user( self::COORDINATOR ) ) );
		self::assertSame( Capabilities::ROLE_SECRETARY, Capabilities::exact_messaging_role( $this->user( self::SECRETARY ) ) );
		self::assertSame( Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::exact_messaging_role( $this->user( self::SERVICE_OVERSEER ) ) );
		self::assertNull( Capabilities::exact_messaging_role( $this->user( self::GROUP_OVERSEER ) ) );
		self::assertNull( Capabilities::exact_messaging_role( $this->user( self::DRIFTED ) ), 'A drifted account waits for Roles & Access to repair it.' );
		self::assertFalse( Announcements::can_send( new WP_User() ) );

		// The Service Overseer opens the page in WordPress and writes there, but posts nothing: the other two approve it.
		self::assertSame( Capabilities::ROLE_COORDINATOR, Capabilities::exact_notice_board_role( $this->user( self::COORDINATOR ) ) );
		self::assertSame( Capabilities::ROLE_SECRETARY, Capabilities::exact_notice_board_role( $this->user( self::SECRETARY ) ) );
		foreach ( array( self::SERVICE_OVERSEER, self::GROUP_OVERSEER, self::DRIFTED ) as $user_id ) {
			$user = $this->user( $user_id );
			self::assertNull( Capabilities::exact_notice_board_role( $user ), $user->display_name );
			self::assertFalse( Announcements::can_send( $user ), $user->display_name );
			try {
				Announcements::send( $user, 'Hello' );
				self::fail( $user->display_name . ' posted a notice.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( array( 403, 'forbidden' ), array( $error->status(), $error->error_code() ), $user->display_name );
			}
		}
		self::assertTrue( Announcements::can_open_board( $this->user( self::SERVICE_OVERSEER ) ) );
		self::assertFalse( Announcements::can_open_board( $this->user( self::GROUP_OVERSEER ) ) );
		self::assertSame( array(), $this->db->messages );
	}

	public function test_a_message_shows_for_seven_days_with_the_senders_name(): void {
		$id = Announcements::send( $this->user( self::SECRETARY ), "  Bring your Bibles on Sunday.\nThanks  " );

		$stored = $this->db->messages[ $id ];
		self::assertSame( "Bring your Bibles on Sunday.\nThanks", $stored['body'] );
		self::assertSame( 'Sam Secretary', $stored['author_name'] );
		self::assertSame( self::SECRETARY, $stored['author_user_id'] );
		self::assertSame( 7 * DAY_IN_SECONDS, strtotime( $stored['expires_at'] . ' UTC' ) - strtotime( $stored['created_at'] . ' UTC' ) );
		self::assertNull( $stored['disabled_at'] );
		self::assertSame( 'announcement.send', $this->db->auditRows[0]['action_name'] ?? null );

		$active = Announcements::active();
		self::assertCount( 1, $active );
		self::assertSame( $id, $active[0]['id'] );
		self::assertSame( 'Sam Secretary', $active[0]['authorName'] );
		self::assertSame( 'general', $active[0]['category'] );
		self::assertSame( 'all', $active[0]['audienceType'] );
		self::assertFalse( $active[0]['isPinned'] );
		self::assertFalse( $active[0]['isStanding'] );
	}

	public function test_structured_notice_fields_pinning_editing_and_standing_expiry(): void {
		$id = Announcements::send(
			$this->user( self::COORDINATOR ),
			'Please review the updated accounts report.',
			array(
				'title'        => 'Monthly Accounts Report',
				'category'     => 'accounts',
				'isPinned'     => true,
				'isStanding'   => true,
				'audienceType' => 'elders',
			)
		);

		$stored = $this->db->messages[ $id ];
		self::assertSame( 'Monthly Accounts Report', $stored['title'] );
		self::assertSame( 'accounts', $stored['category'] );
		self::assertSame( 1, $stored['is_pinned'] );
		self::assertNull( $stored['expires_at'] );
		self::assertSame( 'elders', $stored['audience_type'] );

		// Create a second non-pinned congregation-wide notice with 90-day expiry.
		$id2 = Announcements::send(
			$this->user( self::SECRETARY ),
			'Cleaning schedule posted.',
			array(
				'title'        => 'Kingdom Hall Cleaning',
				'category'     => 'schedules',
				'expiryDays'   => 90,
				'audienceType' => 'all',
			)
		);
		self::assertSame(
			90 * DAY_IN_SECONDS,
			strtotime( $this->db->messages[ $id2 ]['expires_at'] . ' UTC' ) - strtotime( $this->db->messages[ $id2 ]['created_at'] . ' UTC' )
		);

		// Managers see both, with pinned notice first regardless of creation order.
		$manager_list = Announcements::active( array( 'canManage' => true ) );
		self::assertSame( array( $id, $id2 ), array_column( $manager_list, 'id' ) );

		// Edit title/category/body and unpin.
		$this->change(
			$this->user( self::SECRETARY ),
			$id,
			array(
				'title'      => 'Updated Accounts Report',
				'category'   => 'letters',
				'isStanding' => false,
				'expiryDays' => 30,
			)
		);
		self::assertSame( 'Updated Accounts Report', $this->db->messages[ $id ]['title'] );
		self::assertSame( 'letters', $this->db->messages[ $id ]['category'] );
		self::assertNotNull( $this->db->messages[ $id ]['expires_at'] );

		Announcements::set_pinned( $this->user( self::COORDINATOR ), $id, false );
		self::assertSame( 0, $this->db->messages[ $id ]['is_pinned'] );
	}

	public function test_one_notice_is_pinned_at_a_time_however_it_is_pinned(): void {
		$coordinator = $this->user( self::COORDINATOR );
		$send        = static fn( string $title, bool $pinned ): string => Announcements::send( $coordinator, 'Words.', array( 'title' => $title, 'isPinned' => $pinned ) );
		$pinned      = fn(): array => array_values( array_column( array_filter( $this->db->messages, static fn( array $row ): bool => 1 === $row['is_pinned'] ), 'title' ) );
		$first       = $send( 'First', true );
		$second      = $send( 'Second', false );
		self::assertSame( array( 'First' ), $pinned() );

		// Posted with the pin, pinned on the board, and pinned while it is corrected.
		$third = $send( 'Third', true );
		self::assertSame( array( 'Third' ), $pinned() );
		Announcements::set_pinned( $coordinator, $second, true );
		self::assertSame( array( 'Second' ), $pinned() );
		$this->change( $coordinator, $first, array( 'title' => 'First, corrected', 'isPinned' => true ) );
		self::assertSame( array( 'First, corrected' ), $pinned() );
		self::assertCount( 3, Announcements::active(), 'the others stay on the board' );
		$unpinned = static fn( array $rows ): array => array_column( array_filter( $rows, static fn( array $row ): bool => 'announcement.unpin' === $row['action_name'] ), 'object_id' );
		self::assertSame( array( $first, $third, $second ), array_values( $unpinned( $this->db->auditRows ) ) );

		// A change that says nothing of the pin, and unpinning, leave the others as they are.
		$this->change( $coordinator, $second, array( 'title' => 'Second, corrected' ) );
		self::assertSame( array( 'First, corrected' ), $pinned() );
		Announcements::set_pinned( $coordinator, $second, false );
		self::assertSame( array( 'First, corrected' ), $pinned() );
		// Pinned again, it stays the only one; and a notice that has gone takes nobody's place.
		Announcements::set_pinned( $coordinator, $first, true );
		self::assertSame( array( 'First, corrected' ), $pinned() );
		Announcements::turn_off( $coordinator, $third );
		try {
			Announcements::set_pinned( $coordinator, $third, true );
			self::fail( 'A notice that is off the board was pinned.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 404, $error->status() );
		}
		self::assertSame( array( 'First, corrected' ), $pinned() );
	}

	public function test_the_upgrade_leaves_the_newest_pinned_notice_pinned(): void {
		$day = static fn( int $ago ): string => gmdate( 'Y-m-d H:i:s', time() - $ago * DAY_IN_SECONDS );
		foreach ( array( 'old' => 5, 'newest' => 2, 'older' => 3 ) as $id => $ago ) {
			$this->db->messages[ $id ] = array( 'is_pinned' => 1 ) + $this->row( $id, $day( $ago ) );
		}
		$this->db->messages['plain']   = $this->row( 'plain', $day( 1 ) );
		$this->db->messages['expired'] = array( 'is_pinned' => 1 ) + $this->row( 'expired', $day( 20 ) );
		for ( $run = 0; $run < 2; ++$run ) {
			Announcements::keep_newest_pin();
			self::assertSame( array( 'old' => 0, 'newest' => 1, 'older' => 0, 'plain' => 0, 'expired' => 1 ), array_map( static fn( array $row ): int => $row['is_pinned'], $this->db->messages ) );
		}
		self::assertSame( array(), $this->db->auditRows, 'nobody is signed in' );
	}

	public function test_audience_isolation_enforces_roles_and_groups(): void {
		$id_all      = Announcements::send( $this->user( self::COORDINATOR ), 'All body', array( 'title' => 'All', 'audienceType' => 'all' ) );
		$id_elders   = Announcements::send( $this->user( self::COORDINATOR ), 'Elders body', array( 'title' => 'Elders', 'audienceType' => 'elders' ) );
		$id_ms       = Announcements::send( $this->user( self::COORDINATOR ), 'MS body', array( 'title' => 'MS', 'audienceType' => 'ministerial_servants' ) );
		$id_pioneers = Announcements::send( $this->user( self::COORDINATOR ), 'Pioneers body', array( 'title' => 'Pioneers', 'audienceType' => 'pioneers' ) );
		$id_group1   = Announcements::send( $this->user( self::COORDINATOR ), 'Group 1 body', array( 'title' => 'Group 1', 'audienceType' => 'group', 'audienceGroupId' => 1 ) );
		$id_group2   = Announcements::send( $this->user( self::COORDINATOR ), 'Group 2 body', array( 'title' => 'Group 2', 'audienceType' => 'group', 'audienceGroupId' => 2 ) );

		// Regular publisher in group 1 sees only 'all' and 'group 1'.
		$pub_ctx = array(
			'canManage'            => false,
			'isElder'              => false,
			'isMinisterialServant' => false,
			'isPioneer'            => false,
			'groupId'              => 1,
		);
		$pub_ids = array_column( Announcements::active( $pub_ctx ), 'id' );
		self::assertContains( $id_all, $pub_ids );
		self::assertContains( $id_group1, $pub_ids );
		self::assertNotContains( $id_elders, $pub_ids );
		self::assertNotContains( $id_ms, $pub_ids );
		self::assertNotContains( $id_pioneers, $pub_ids );
		self::assertNotContains( $id_group2, $pub_ids );
		self::assertFalse( Announcements::can_access_notice( $id_elders, $pub_ctx ) );
		self::assertTrue( Announcements::can_access_notice( $id_group1, $pub_ctx ) );

		// Elder who is also a pioneer in group 2 sees all, elders, pioneers, group 2 (not MS or group 1).
		$elder_pioneer_ctx = array(
			'canManage'            => false,
			'isElder'              => true,
			'isMinisterialServant' => false,
			'isPioneer'            => true,
			'groupId'              => 2,
		);
		$ep_ids = array_column( Announcements::active( $elder_pioneer_ctx ), 'id' );
		self::assertContains( $id_all, $ep_ids );
		self::assertContains( $id_elders, $ep_ids );
		self::assertContains( $id_pioneers, $ep_ids );
		self::assertContains( $id_group2, $ep_ids );
		self::assertNotContains( $id_ms, $ep_ids );
		self::assertNotContains( $id_group1, $ep_ids );
	}

	public function test_every_phone_compares_the_same_version_and_hears_of_a_notice_for_some(): void {
		$this->db->participants['p-elder'] = array(
			'id'                     => 'p-elder',
			'is_elder'               => 1,
			'is_ministerial_servant' => 0,
			'group_id'               => 1,
		);
		$this->db->participants['p-pub']   = array(
			'id'                     => 'p-pub',
			'is_elder'               => 0,
			'is_ministerial_servant' => 0,
			'group_id'               => 2,
		);
		$before = Mobile::messages_version()['version'];

		$id    = Announcements::send( $this->user( self::COORDINATOR ), 'Elders meeting Tuesday', array( 'title' => 'Elders Meeting', 'audienceType' => 'elders' ) );
		$after = Mobile::messages_version()['version'];
		self::assertNotSame( $before, $after, 'The unsigned check must say that something changed, or an elder’s phone never looks.' );

		// The value with the list is the unsigned one for every reader. Otherwise that phone signs in on every check.
		foreach ( array( 'p-elder' => 1, 'p-pub' => 0 ) as $participant => $count ) {
			foreach ( array( '1', null ) as $board ) {
				$this->useDevice( 'participant', $participant );
				$list = Mobile::messages( $board );
				self::assertCount( $count, $list['messages'] );
				self::assertSame( $after, $list['version'] );
			}
		}

		// Someone who stops being an elder has a phone that must read its list again.
		$this->db->participants['p-elder']['is_elder'] = 0;
		$changed                                      = Mobile::messages_version()['version'];
		self::assertNotSame( $after, $changed );
		$this->useDevice( 'participant', 'p-elder' );
		self::assertSame( array(), Mobile::messages( '1' )['messages'] );

		// So does an elder's after their last day here; WordPress keeps such a person active until somebody completes the departure.
		$this->db->participants['p-elder']['is_elder']   = 1;
		$this->db->participants['p-elder']['leave_date'] = '2030-01-01';
		self::assertSame( $after, Mobile::messages_version()['version'] );
		self::assertCount( 1, Mobile::messages( '1' )['messages'] );
		$this->db->participants['p-elder']['leave_date'] = '2029-12-31';
		self::assertSame( $changed, Mobile::messages_version()['version'] );
		self::assertSame( array(), Mobile::messages( '1' )['messages'] );
		$this->db->participants['p-elder']['is_elder']   = 0;
		$this->db->participants['p-elder']['leave_date'] = null;

		// While every notice is for everyone, only the elders matter: they may send notices for approval.
		$this->change( $this->user( self::COORDINATOR ), $id, array( 'audienceType' => 'all' ) );
		$public                                       = Mobile::messages_version()['version'];
		$this->db->participants['p-elder']['is_ministerial_servant'] = 1;
		$this->db->participants['p-elder']['group_id']               = 2;
		self::assertSame( $public, Mobile::messages_version()['version'] );
		$this->db->participants['p-elder']['is_elder'] = 1;
		self::assertNotSame( $public, Mobile::messages_version()['version'] );
		$this->useDevice( 'participant', 'p-elder' );
		self::assertTrue( Mobile::messages( '1' )['canPropose'] );
	}

	public function test_apps_from_before_the_notice_board_get_a_list_they_accept(): void {
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		$this->useDevice( 'admin' );
		$long = Announcements::send( $this->user( self::COORDINATOR ), str_repeat( 'Long text 😀 ', 300 ), array( 'title' => 'A long letter' ) );
		$old  = Mobile::messages();
		self::assertSame( array( 'messages', 'canSend', 'version' ), array_keys( $old ) );
		self::assertSame( array( 'id', 'body', 'authorName', 'createdAt', 'expiresAt', 'mine' ), array_keys( $old['messages'][0] ) );
		self::assertStringStartsWith( 'A long letter: Long text', $old['messages'][0]['body'] );
		self::assertStringEndsWith( '… (Update the app to read the rest.)', $old['messages'][0]['body'] );
		self::assertLessThanOrEqual( 500, strlen( (string) mb_convert_encoding( $old['messages'][0]['body'], 'UTF-16LE', 'UTF-8' ) ) / 2 );
		self::assertGreaterThan( 3000, mb_strlen( Mobile::messages( '1' )['messages'][0]['body'], 'UTF-8' ) );
		Announcements::turn_off( $this->user( self::COORDINATOR ), $long );

		// A message as the old apps send it comes back as they wrote it.
		$sent = Mobile::send_message( array( 'body' => "Two\nlines" ) );
		self::assertSame( "Two\nlines", $sent['messages'][0]['body'] );

		for ( $i = 0; $i < 12; $i++ ) {
			Announcements::send( $this->user( self::COORDINATOR ), "Text $i", array( 'title' => "Title $i" ) );
		}
		$old = Mobile::messages();
		self::assertCount( 10, $old['messages'] );
		self::assertStringEndsWith( '(Update the app to see 3 more notices.)', $old['messages'][9]['body'] );
		self::assertStringNotContainsString( 'Update the app', $old['messages'][8]['body'] );
		self::assertCount( 13, Mobile::messages( '1' )['messages'] );

		// Those apps show every text in the phone's notification.
		Announcements::send( $this->user( self::COORDINATOR ), 'Private matter', array( 'title' => 'Judicial', 'audienceType' => 'elders', 'isPinned' => true ) );
		self::assertSame( 'There is a notice for the elders. (Update the app to read it.)', Mobile::messages()['messages'][0]['body'] );
	}

	public function test_the_board_has_the_shape_every_app_reads_in_the_shared_fixture(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-notice-board-v1.json' ), true );
		$routes  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		foreach ( $fixture['routes'] as $name => $route ) {
			$path = str_replace( array( '/clm-mobile/v1', '{id}', '{mediaId}' ), array( '', '(?P<id>[A-Za-z0-9_-]{1,64})', '(?P<mediaId>[A-Za-z0-9_-]{1,64})' ), $route['path'] );
			self::assertMatchesRegularExpression( '#' . preg_quote( "'$path',", '#' ) . "\\s*(array\\(\\s*'methods'\\s*=> )?'{$route['method']}',#", $routes, $name );
			if ( isset( $route['bodyKeys'] ) && 'pin' !== $name ) {
				self::assertMatchesRegularExpression( '#array\( ' . preg_quote( "'" . implode( "', '", $route['bodyKeys'] ) . "'", '#' ) . ' \)#', $routes, $name );
			}
		}

		$limits = $fixture['limits'];
		self::assertSame( Announcements::MAX_ACTIVE, $limits['messages'] );
		self::assertSame( Announcements::MAX_TITLE_CHARS, $limits['titleChars'] );
		self::assertSame( Announcements::MAX_BODY_CHARS, $limits['bodyChars'] );
		self::assertSame( Private_Media::MAX_ANNOUNCEMENT_ATTACHMENTS, $limits['files'] );
		self::assertSame( Private_Media::MAX_ANNOUNCEMENT_FILE_NAME, $limits['fileNameChars'] );
		self::assertSame( Private_Media::MAX_LIVE_BYTES_PER_ANNOUNCEMENT, $limits['filesTotalBytes'] );
		self::assertSame( Announcements::CATEGORIES, $limits['categories'] );
		self::assertSame( Announcements::AUDIENCE_TYPES, $limits['audienceTypes'] );
		$mobile = new ReflectionClass( Mobile::class );
		self::assertSame( $mobile->getConstant( 'OLDER_APP_MESSAGES' ), $limits['olderAppMessages'] );
		self::assertSame( $mobile->getConstant( 'OLDER_APP_MESSAGE_CHARS' ), $limits['olderAppMessageChars'] );
		$config = Private_Media::announcement_configuration();
		self::assertSame( $config['maxBytes'], $limits['fileBytes'] );
		self::assertSame( $config['acceptedTypes'], $limits['fileTypes'] );

		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		$this->useDevice( 'admin' );
		$board = Mobile::send_message( $fixture['postRequest'], '1' );
		self::assertSame( array_keys( $fixture['sender'] ), array_keys( $board ) );
		$expected = $fixture['sender']['messages'][0];
		self::assertSame( array_keys( $expected ), array_keys( $board['messages'][0] ) );
		foreach ( array( 'body', 'mine', 'title', 'category', 'isPinned', 'isStanding', 'audienceType', 'audienceGroupId', 'audienceLabel' ) as $key ) {
			self::assertSame( $expected[ $key ], $board['messages'][0][ $key ], $key );
		}
		$older = Mobile::messages();
		self::assertSame( array_keys( $fixture['olderApps'] ), array_keys( $older ) );
		self::assertSame( array_keys( $fixture['olderApps']['messages'][0] ), array_keys( $older['messages'][0] ) );
		self::assertSame( $fixture['olderApps']['messages'][0]['body'], $older['messages'][0]['body'] );
		$this->useDevice( 'participant' );
		self::assertSame( $fixture['publisherKeys'], array_keys( Mobile::messages( '1' ) ) );

		// An elder reads on their own phone that they can send one for approval; the Service Overseer on an administrator phone.
		$this->db->participants['p-elder'] = array( 'id' => 'p-elder', 'group_id' => 1, 'is_elder' => 1, 'is_ministerial_servant' => 0, 'is_regular_pioneer' => 0, 'active' => 1, 'leave_date' => null );
		foreach ( array( 'participant' => 'p-elder', 'admin' => null ) as $mode => $participant_id ) {
			$GLOBALS['clm_test_current_user_id'] = self::SERVICE_OVERSEER;
			$this->useDevice( $mode, $participant_id );
			$writer = Mobile::messages( '1' );
			self::assertSame( $fixture['elderKeys'], array_keys( $writer ), $mode );
			self::assertSame( array( false, true ), array( $writer['canSend'], $writer['canPropose'] ), $mode );
			self::assertSame( array( 'messages', 'canSend', 'version' ), array_keys( Mobile::messages() ), $mode );
		}
	}

	public function test_a_refused_file_posts_nothing(): void {
		$GLOBALS['clm_test_ssl']             = false;
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		$this->useDevice( 'admin' );
		$file = array(
			'fileName'      => 'letter.pdf',
			'mimeType'      => 'application/pdf',
			'contentBase64' => base64_encode( "%PDF-1.7\n%%EOF" ),
		);
		foreach ( array( 503 => array( $file ), 400 => array( $file, $file, $file, $file ) ) as $status => $files ) {
			try {
				Mobile::send_message( array( 'title' => 'Letter', 'body' => 'Please read', 'attachments' => $files ) );
				self::fail( 'A notice was posted without its file.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( $status, $error->status() );
			}
			self::assertSame( array(), $this->db->messages, 'Trying again must not post it twice.' );
		}
	}

	public function test_an_account_without_a_group_cannot_open_the_board_in_wordpress(): void {
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		$groups                              = new ReflectionProperty( Access::class, 'group_cache' );
		$before                              = $groups->getValue();
		try {
			$groups->setValue( null, array( self::COORDINATOR => array( 1 ) ) );
			self::assertTrue( Announcements::screen_permission() );

			// The role stays after the last assignment is taken away; the console is closed to it.
			$groups->setValue( null, array( self::COORDINATOR => array() ) );
			$refused = Announcements::screen_permission();
			self::assertInstanceOf( WP_Error::class, $refused );
			self::assertSame( 'clm_group_scope_required', $refused->get_error_code() );

			$GLOBALS['clm_test_current_user_id'] = self::GROUP_OVERSEER;
			$groups->setValue( null, array( self::GROUP_OVERSEER => array( 1 ) ) );
			self::assertInstanceOf( WP_Error::class, Announcements::screen_permission() );
		} finally {
			$groups->setValue( null, $before );
		}

		// Every console route asks that, and so does a file's download.
		$routes = (string) file_get_contents( __DIR__ . '/../includes/Rest/Routes.php' );
		self::assertStringContainsString( "\$board_permission = Controller::permission_with( 'clm_access_console', array( Announcements::class, 'screen_permission' ) );", $routes );
		self::assertSame( substr_count( $routes, "'/announcements" ), substr_count( $routes, '$board_permission' ) - 1 );
		$media = (string) file_get_contents( __DIR__ . '/../includes/Private_Media.php' );
		self::assertStringContainsString( 'true !== Domain\Announcements::screen_permission()', $media );
	}

	public function test_correcting_a_word_keeps_the_end_date(): void {
		$user = $this->user( self::COORDINATOR );
		$id   = Announcements::send( $user, 'Meetng at 7', array( 'title' => 'Meeting', 'expiryDays' => 14 ) );
		$end  = gmdate( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS );
		$this->db->messages[ $id ]['expires_at'] = $end;

		$this->change( $user, $id, array( 'body' => 'Meeting at 7' ) );
		$this->change( $user, $id, array( 'body' => 'Meeting at 7 pm', 'isStanding' => false ) );
		self::assertSame( $end, $this->db->messages[ $id ]['expires_at'] );

		$this->change( $user, $id, array( 'isStanding' => true ) );
		self::assertNull( $this->db->messages[ $id ]['expires_at'] );
		try {
			$this->change( $user, $id, array( 'isStanding' => false ) );
			self::fail( 'A standing notice got an end date nobody chose.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
		}
	}

	public function test_a_page_opened_before_a_notice_was_limited_cannot_show_it_to_everyone_again(): void {
		$stale                               = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-notice-board-v1.json' ), true )['staleChange'];
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		$this->useDevice( 'admin' );
		$id = Announcements::send( $this->user( self::SECRETARY ), 'About the visit', array( 'title' => 'Visit' ) );
		// Two people opened it. The console and the apps are given the same revision.
		$opened = Mobile::messages( '1' )['messages'][0]['revision'];
		self::assertSame( $opened, Announcements::console()['notices'][0]['revision'] );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $opened );

		// The first limits it to the elders, without another word changed.
		$first = Mobile::update_message( $id, array( 'title' => 'Visit', 'body' => 'About the visit', 'category' => 'general', 'audienceType' => 'elders', 'audienceGroupId' => null, 'revision' => $opened ) );
		self::assertSame( 'elders', $first['messages'][0]['audienceType'] );
		$stored = $this->db->messages[ $id ];

		// The other one's page still says "All publishers", and sends that with their correction.
		$late  = array( 'title' => 'Visit', 'body' => 'About the visit in May', 'category' => 'general', 'audienceType' => 'all', 'audienceGroupId' => null );
		$file  = array( 'fileName' => 'a.pdf', 'mimeType' => 'application/pdf', 'contentBase64' => base64_encode( '%PDF-1.7' ) );
		$tries = array(
			array( 'WordPress', $stale['status'], $stale['code'], fn() => Announcements::admin_update( $this->user( self::SECRETARY ), $id, $late + array( 'revision' => $opened ) ) ),
			array( 'an app', $stale['status'], $stale['code'], static fn() => Mobile::update_message( $id, $late + array( 'revision' => $opened ) ) ),
			array( 'a page from before this check', 400, 'clm_revision_required', static fn() => Mobile::update_message( $id, $late ) ),
			array( 'a revision that is no text', 400, 'clm_revision_required', static fn() => Mobile::update_message( $id, $late + array( 'revision' => 1 ) ) ),
			array( 'a file from WordPress', $stale['status'], $stale['code'], fn() => Announcements::admin_upload_attachment( $this->user( self::SECRETARY ), $id, $file + array( 'revision' => $opened ) ) ),
			array( 'a file from an app', 400, 'clm_revision_required', static fn() => Mobile::upload_message_attachment( $id, $file ) ),
		);
		foreach ( $tries as [ $from, $status, $code, $try ] ) {
			try {
				$try();
				self::fail( "The change from $from was saved." );
			} catch ( Domain_Error $error ) {
				self::assertSame( array( $status, $code ), array( $error->status(), 'clm_' . $error->error_code() ), $from );
				if ( 409 === $status ) {
					// The same words answer a correction and a file, so they must fit who wrote nothing too.
					self::assertStringContainsString( 'nothing was saved. If you wrote something, copy it first. Then close the notice', $error->getMessage(), $from );
				}
			}
			self::assertSame( $stored, $this->db->messages[ $id ], $from );
		}
		self::assertSame( array(), $this->db->privateMedia );

		// Opened again, it is saved, and stays with the elders.
		$again = Mobile::messages( '1' )['messages'][0];
		Mobile::update_message( $id, array( 'body' => 'About the visit in May', 'audienceType' => $again['audienceType'], 'revision' => $again['revision'] ) );
		self::assertSame( array( 'elders', 'About the visit in May' ), array( $this->db->messages[ $id ]['audience_type'], $this->db->messages[ $id ]['body'] ) );

		// Who only reads the board has no use for it.
		$this->db->participants['p-elder'] = array( 'id' => 'p-elder', 'is_elder' => 1, 'is_ministerial_servant' => 0, 'group_id' => 1 );
		$this->useDevice( 'participant', 'p-elder' );
		self::assertArrayNotHasKey( 'revision', Mobile::messages( '1' )['messages'][0] );
	}

	public function test_a_file_somebody_added_meanwhile_is_not_shown_to_others_than_it_was_for(): void {
		$file = function ( string $id, string $notice, ?int $by ): void {
			$this->db->privateMedia[ $id ] = array(
				'id'                 => $id,
				'owner_type'         => Private_Media::OWNER_TYPE_ANNOUNCEMENT,
				'owner_id'           => $notice,
				'group_id'           => null,
				'created_by'         => $by,
				'metadata_encrypted' => Crypto::encrypt( '{"fileName":"Letter.pdf"}', 'announcement_media.metadata', $id, null ),
				'mime_type'          => 'application/pdf',
				'byte_size'          => 8,
				'created_at'         => '2030-01-10 09:00:00',
				'deleted_at'         => null,
			);
		};
		$user = $this->user( self::SECRETARY );
		$id   = Announcements::send( $user, 'Text', array( 'title' => 'Title', 'audienceType' => 'elders' ) );
		$file( 'f-1', $id, self::COORDINATOR );
		$opened = $this->revision( $id );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{32}-[0-9a-f]{8}$/', $opened );
		$all = array( 'title' => 'Title', 'body' => 'Text', 'category' => 'general', 'audienceType' => 'all', 'audienceGroupId' => null );

		// The Coordinator adds a second file for the elders while the Secretary has the notice open.
		$file( 'f-2', $id, self::COORDINATOR );
		self::assertSame( $opened . '-', substr( $this->revision( $id ), 0, -8 ) );
		$stored = $this->db->messages[ $id ];
		foreach ( array( $all, array( 'audienceType' => 'ministerial_servants' ) + $all, array( 'audienceType' => 'group', 'audienceGroupId' => 1 ) + $all ) as $change ) {
			try {
				Announcements::update( $user, $id, $change + array( 'revision' => $opened ) );
				self::fail( 'The file for the elders went to: ' . $change['audienceType'] );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'stale_row', $error->error_code() );
			}
			self::assertSame( $stored, $this->db->messages[ $id ] );
		}
		// The words can still be corrected, and an own file or one that opens for nobody asks nothing.
		Announcements::update( $user, $id, array( 'body' => 'Text', 'audienceType' => 'elders', 'audienceGroupId' => null, 'title' => 'Title', 'category' => 'general', 'revision' => $opened ) );
		$this->db->privateMedia['f-2']['created_by'] = self::SECRETARY;
		$file( 'f-3', $id, self::COORDINATOR );
		$this->db->privateMedia['f-3']['metadata_encrypted'] = 'not-an-envelope';
		Announcements::update( $user, $id, $all + array( 'revision' => $opened ) );
		self::assertSame( 'all', $this->db->messages[ $id ]['audience_type'] );

		// Opened again, with the files in view, it is the person's own decision.
		$this->change( $user, $id, array( 'audienceType' => 'elders', 'audienceGroupId' => null ) );
		$this->db->privateMedia['f-2']['created_by'] = self::COORDINATOR;
		$file( 'f-3', $id, null );
		$this->change( $user, $id, $all );
		self::assertSame( 'all', $this->db->messages[ $id ]['audience_type'] );
		self::assertLessThanOrEqual( 64, strlen( $this->revision( $id ) ), 'The apps take no more.' );
	}

	public function test_a_change_sent_again_after_a_lost_answer_is_saved_already(): void {
		$user = $this->user( self::COORDINATOR );
		$id   = Announcements::send( $user, 'Text', array( 'title' => 'Title', 'expiryDays' => 14 ) );
		$sent = array( 'title' => 'Other', 'body' => 'Other text', 'category' => 'letters', 'isStanding' => false, 'expiryDays' => 30, 'audienceType' => 'group', 'audienceGroupId' => 2, 'revision' => $this->revision( $id ) );
		Announcements::update( $user, $id, $sent );
		// The answer never came: the same form is sent once more, a minute later by the notice's clock.
		$this->db->messages[ $id ]['expires_at'] = gmdate( 'Y-m-d H:i:s', strtotime( $this->db->messages[ $id ]['expires_at'] . ' UTC' ) - 60 );
		$stored                                  = $this->db->messages[ $id ];
		Announcements::update( $user, $id, $sent );
		self::assertSame( $stored, $this->db->messages[ $id ] );
		Announcements::update( $user, $id, array( 'isPinned' => true ) + $sent );
		self::assertSame( 1, $this->db->messages[ $id ]['is_pinned'] );
		self::assertSame( array_diff_key( $stored, array_flip( array( 'is_pinned', 'updated_at' ) ) ), array_diff_key( $this->db->messages[ $id ], array_flip( array( 'is_pinned', 'updated_at' ) ) ) );

		// Anything else than what the notice says by now is still refused, and so is what would not be valid anyway.
		$stored = $this->db->messages[ $id ];
		foreach ( array( array( 'title' => 'Third' ), array( 'body' => 'Third' ), array( 'category' => 'general' ), array( 'expiryDays' => 60 ), array( 'expiryDays' => 7 ), array( 'isStanding' => true ), array( 'audienceType' => 'all', 'audienceGroupId' => null ), array( 'audienceGroupId' => 1 ), array( 'body' => '' ) ) as $change ) {
			try {
				Announcements::update( $user, $id, $change + $sent );
				self::fail( 'A change of an older notice was saved: ' . (string) wp_json_encode( $change ) );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'stale_row', $error->error_code() );
			}
			self::assertSame( $stored, $this->db->messages[ $id ] );
		}
	}

	public function test_every_part_of_a_notice_counts_but_its_pin_and_its_files_do_not(): void {
		$user = $this->user( self::COORDINATOR );
		$id   = Announcements::send( $user, 'Text', array( 'title' => 'Title', 'expiryDays' => 14 ) );
		$seen = array( $this->revision( $id ) );
		foreach ( array( array( 'title' => 'Other' ), array( 'body' => 'Other' ), array( 'category' => 'letters' ), array( 'isStanding' => true ), array( 'audienceType' => 'group', 'audienceGroupId' => 1 ), array( 'audienceGroupId' => 2 ) ) as $change ) {
			$this->change( $user, $id, $change );
			$seen[] = $this->revision( $id );
		}
		self::assertCount( 7, array_unique( $seen ) );
		// The same person pins it, or a file is added, while the form is open: their change is still saved.
		Announcements::set_pinned( $user, $id, true );
		$this->db->messages[ $id ]['updated_at'] = '2031-01-01 00:00:00';
		Announcements::update( $user, $id, array( 'title' => 'Third', 'revision' => $seen[6] ) );
		self::assertSame( array( 'Third', 1 ), array( $this->db->messages[ $id ]['title'], $this->db->messages[ $id ]['is_pinned'] ) );
	}

	public function test_a_group_notice_needs_an_active_group_and_follows_a_combined_one(): void {
		$user = $this->user( self::COORDINATOR );
		self::assertSame( array( array( 'id' => 1, 'label' => 'Group 1' ), array( 'id' => 2, 'label' => 'Group 2' ) ), Announcements::audience_groups() );
		try {
			Announcements::send( $user, 'Hello', array( 'title' => 'Hi', 'audienceType' => 'group', 'audienceGroupId' => 9 ) );
			self::fail( 'A notice went to a group that does not exist.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
		}
		$id = Announcements::send( $user, 'Hello', array( 'title' => 'Hi', 'audienceType' => 'group', 'audienceGroupId' => 2 ) );
		// The group was closed since: the text can still be corrected.
		$this->db->groups[1]['active'] = 0;
		$this->change( $user, $id, array( 'title' => 'Hello', 'audienceType' => 'group', 'audienceGroupId' => 2 ) );
		self::assertSame( 'Hello', $this->db->messages[ $id ]['title'] );

		$this->db->deletes = array();
		Announcements::move_group_audience( 2, 1, '2026-12-22 10:00:00' );
		self::assertSame( "UPDATE %i SET audience_group_id = %d, updated_at = %s WHERE audience_type = 'group' AND audience_group_id = %d wp_clm_announcements 1 2026-12-22 10:00:00 2", $this->db->deletes[0] );
		self::assertStringContainsString( 'Announcements::move_group_audience( $source_id, $target_id, $now );', (string) file_get_contents( __DIR__ . '/../includes/Domain/Groups.php' ) );
	}

	public function test_an_audience_this_version_does_not_know_is_not_everyone(): void {
		$this->db->messages['odd'] = array_replace( $this->row( 'odd', gmdate( 'Y-m-d H:i:s' ) ), array( 'audience_type' => 'overseers' ) );
		self::assertSame( array(), Announcements::active( array( 'groupId' => 1, 'isPioneer' => true ) ) );
		self::assertFalse( Announcements::can_access_notice( 'odd', array( 'groupId' => 1 ) ) );
		self::assertCount( 1, Announcements::active( array( 'canManage' => true ) ) );
	}

	public function test_file_names_are_cut_to_what_every_app_accepts(): void {
		$clean = new ReflectionMethod( Private_Media::class, 'clean_announcement_file_name' );
		self::assertSame( 'Brief für März.pdf', $clean->invoke( null, "C:\\Docs\\Brief f\u{200E}ür März.pdf" ) );
		foreach ( array( str_repeat( 'a', 230 ) . '.pdf', str_repeat( 'é', 230 ) . '.pdf', str_repeat( '😀', 150 ) . '.pdf' ) as $long ) {
			$name = $clean->invoke( null, $long );
			self::assertStringEndsWith( '.pdf', $name );
			self::assertTrue( mb_check_encoding( $name, 'UTF-8' ) );
			self::assertLessThanOrEqual( 200, strlen( (string) mb_convert_encoding( $name, 'UTF-16LE', 'UTF-8' ) ) / 2 );
			self::assertGreaterThan( 190, strlen( (string) mb_convert_encoding( $name, 'UTF-16LE', 'UTF-8' ) ) / 2 );
		}
	}

	public function test_a_file_is_sent_by_the_same_filter_as_the_other_downloads(): void {
		$mobile = (string) file_get_contents( __DIR__ . '/../includes/Mobile.php' );
		self::assertSame( 1, preg_match( "/preg_match\( '(#\^\/clm-mobile.*?#D)', \\\$request->get_route\(\) \)/", $mobile, $match ) );
		self::assertSame( 1, preg_match( $match[1], '/clm-mobile/v1/messages/ab12-cd/attachments/ef34-gh' ), 'Without its route here a download answers 200 with no bytes.' );
		self::assertSame( 0, preg_match( $match[1], '/clm-mobile/v1/messages/ab12-cd' ) );
	}

	public function test_blank_and_overlong_messages_are_refused(): void {
		foreach ( array( '', "  \n ", str_repeat( 'a', Announcements::MAX_BODY_CHARS + 1 ), array( 'x' ) ) as $body ) {
			try {
				Announcements::send( $this->user( self::COORDINATOR ), $body );
				self::fail( 'An invalid message was sent.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status() );
			}
		}
		// Overlong title (>120 chars), invalid category, out-of-range lifetimeDays.
		try {
			Announcements::send( $this->user( self::COORDINATOR ), 'Valid body', array( 'title' => str_repeat( 't', Announcements::MAX_TITLE_CHARS + 1 ) ) );
			self::fail( 'An overlong title was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
		}
		try {
			Announcements::send( $this->user( self::COORDINATOR ), 'Valid body', array( 'title' => 'Title', 'category' => 'invalid_cat' ) );
			self::fail( 'An invalid category was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
		}
		try {
			Announcements::send( $this->user( self::COORDINATOR ), 'Valid body', array( 'title' => 'Title', 'expiryDays' => 3 ) );
			self::fail( 'A lifetime below 7 days was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
		}
		self::assertSame( array(), $this->db->messages );
		Announcements::send( $this->user( self::COORDINATOR ), str_repeat( 'a', Announcements::MAX_BODY_CHARS ) );
		self::assertCount( 1, $this->db->messages );
	}

	public function test_messages_are_plain_text_the_phones_can_always_show(): void {
		// Pasted from Word (vertical tab line breaks), WhatsApp (direction marks) and a form feed.
		$id = Announcements::send( $this->user( self::COORDINATOR ), "\u{200E}Arrive < 7pm\x0Bbring <family> & friends\r\nThanks\x0C\u{202E}" );

		self::assertSame( "Arrive < 7pm\nbring <family> & friends\nThanks", $this->db->messages[ $id ]['body'], 'Plain text stays as typed: line breaks of every kind become "\n" and only characters the apps refuse are removed.' );
		self::assertDoesNotMatchRegularExpression( '/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}]/u', $this->db->messages[ $id ]['body'] );

		// Only removed characters, so nothing is left to send.
		try {
			Announcements::send( $this->user( self::COORDINATOR ), "\u{200F}\x0B" );
			self::fail( 'A message of invisible characters was sent.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
		}
		self::assertSame( 'Two names', Announcements::plain_text( "Two\nnames\u{2066}", false ) );
		try {
			Announcements::plain_text( "bad \xC3\x28", true );
			self::fail( 'Invalid UTF-8 was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
		}
	}

	public function test_expired_and_turned_off_messages_stop_showing(): void {
		$this->db->messages = array(
			'old'     => $this->row( 'old', '2020-01-01 00:00:00', '2020-01-08 00:00:00' ),
			'off'     => array_replace( $this->row( 'off', gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'disabled_at' => gmdate( 'Y-m-d H:i:s' ) ) ),
			'older'   => $this->row( 'older', gmdate( 'Y-m-d H:i:s', time() - 120 ) ),
			'current' => $this->row( 'current', gmdate( 'Y-m-d H:i:s', time() - 30 ) ),
		);
		self::assertSame( array( 'current', 'older' ), array_column( Announcements::active(), 'id' ), 'Newest first.' );

		Announcements::turn_off( $this->user( self::SECRETARY ), 'older' );

		self::assertSame( array( 'current' ), array_column( Announcements::active(), 'id' ) );
		self::assertSame( self::SECRETARY, $this->db->messages['older']['disabled_by'], 'Anyone who may send may turn off any message.' );
		self::assertSame( 'announcement.turn_off', $this->db->auditRows[0]['action_name'] ?? null );

		foreach ( array( 'older', 'old', 'missing' ) as $id ) {
			try {
				Announcements::turn_off( $this->user( self::COORDINATOR ), $id );
				self::fail( "Turned off $id, which is not showing." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 404, $error->status() );
			}
		}
		foreach ( array( self::SERVICE_OVERSEER, self::GROUP_OVERSEER ) as $user_id ) {
			try {
				Announcements::turn_off( $this->user( $user_id ), 'current' );
				self::fail( $this->user( $user_id )->display_name . ' turned a message off.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status() );
			}
		}
		self::assertNull( $this->db->messages['current']['disabled_at'] );
	}

	public function test_at_most_max_active_messages_show_at_once(): void {
		for ( $i = 0; $i < Announcements::MAX_ACTIVE; $i++ ) {
			Announcements::send( $this->user( self::COORDINATOR ), "Message $i" );
		}
		try {
			Announcements::send( $this->user( self::COORDINATOR ), 'One too many' );
			self::fail( 'An excess message was sent.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
		}
		self::assertCount( Announcements::MAX_ACTIVE, $this->db->messages );
	}

	public function test_the_version_changes_with_the_showing_messages_and_reveals_nothing(): void {
		$empty = Announcements::version();
		self::assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $empty );
		self::assertSame( $empty, Announcements::version() );

		$id    = Announcements::send( $this->user( self::COORDINATOR ), 'Hello' );
		$after = Announcements::version();
		self::assertNotSame( $empty, $after );
		self::assertStringNotContainsString( substr( $id, 0, 8 ), $after );
		self::assertSame( $after, Mobile::messages_version()['version'] );

		Announcements::turn_off( $this->user( self::COORDINATOR ), $id );
		self::assertSame( $empty, Announcements::version() );
	}

	public function test_only_an_administrator_device_learns_it_can_send_and_which_messages_are_its_own(): void {
		$this->db->messages = array(
			'mine'   => array_replace( $this->row( 'mine', gmdate( 'Y-m-d H:i:s', time() - 30 ) ), array( 'author_user_id' => self::COORDINATOR ) ),
			'theirs' => array_replace( $this->row( 'theirs', gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'author_user_id' => self::SECRETARY ) ),
		);
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;

		$this->useDevice( 'admin' );
		$admin = Mobile::messages( '1' );
		self::assertTrue( $admin['canSend'] );
		self::assertSame( array( 1, 2 ), array_column( $admin['groups'], 'id' ) );
		self::assertSame( array( true, false ), array_column( $admin['messages'], 'mine' ) );
		self::assertSame( Announcements::version(), $admin['version'] );
		foreach ( array( 'id', 'body', 'authorName', 'createdAt', 'expiresAt', 'mine', 'title', 'category', 'isPinned', 'isStanding', 'audienceType', 'audienceGroupId', 'updatedAt', 'attachments' ) as $key ) {
			self::assertArrayHasKey( $key, $admin['messages'][0] );
		}

		// A participant device never acts as the ambient WordPress account.
		$this->useDevice( 'participant' );
		$participant = Mobile::messages( '1' );
		self::assertFalse( $participant['canSend'] );
		self::assertSame( array( 'messages', 'canSend', 'version' ), array_keys( $participant ), 'How the site stores files is only for those who add them.' );
		self::assertSame( array( false, false ), array_column( $participant['messages'], 'mine' ) );
		try {
			Mobile::send_message( array( 'body' => 'Hello' ) );
			self::fail( 'A participant device sent a congregation message.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}

		$this->useDevice( 'admin' );
		$sent = Mobile::send_message( array( 'title' => 'Meeting Change', 'body' => 'Meeting moved to 7 pm', 'isStanding' => true ), '1' );
		self::assertSame( 'Meeting moved to 7 pm', $sent['messages'][0]['body'] );
		self::assertSame( Announcements::STANDING_EXPIRES_AT_FALLBACK, $sent['messages'][0]['expiresAt'], 'Backward-compatible non-null expiresAt for older apps.' );
		self::assertTrue( $sent['messages'][0]['isStanding'] );
		self::assertTrue( $sent['messages'][0]['mine'] );
		$off = Mobile::turn_off_message( $sent['messages'][0]['id'] );
		self::assertSame( array( 'mine', 'theirs' ), array_column( $off['messages'], 'id' ) );
	}

	public function test_attachments_fail_closed_without_https_and_validate_pdf_mime(): void {
		$GLOBALS['clm_test_ssl'] = false;
		$config                  = Private_Media::announcement_configuration();
		self::assertFalse( $config['enabled'] );
		self::assertNotSame( '', $config['message'] );

		// Text notices still work when files cannot be added.
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		$this->useDevice( 'admin' );
		$sent = Mobile::send_message( array( 'title' => 'Text Notice', 'body' => 'Works without files.' ) );
		self::assertCount( 1, $sent['messages'] );

		// Uploading an attachment fails closed with 503.
		try {
			Mobile::upload_message_attachment(
				$sent['messages'][0]['id'],
				array(
					'fileName'      => 'letter.pdf',
					'mimeType'      => 'application/pdf',
					'contentBase64' => base64_encode( "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF" ),
					'revision'      => $this->revision( $sent['messages'][0]['id'] ),
				)
			);
			self::fail( 'Attachment upload succeeded without HTTPS.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 503, $error->status() );
			self::assertSame( 'attachments_unavailable', $error->error_code() );
		}

		// Public talk allowlist remains strictly image-only (no PDF).
		$talk_types = ( new ReflectionClass( Private_Media::class ) )->getConstant( 'ALLOWED_TYPES' );
		self::assertIsArray( $talk_types );
		self::assertArrayNotHasKey( 'application/pdf', $talk_types );

		// Announcement attachment validation accepts real PDF and rejects spoofed PDF.
		$validate = new ReflectionMethod( Private_Media::class, 'validate_announcement_file' );
		$valid    = $validate->invoke( null, 'letter.pdf', 'application/pdf', "%PDF-1.7\n%test\n%%EOF" );
		self::assertSame( 'application/pdf', $valid['mime'] );

		try {
			$validate->invoke( null, 'evil.pdf', 'application/pdf', '<html><script>alert(1)</script></html>' );
			self::fail( 'Spoofed PDF was accepted.' );
		} catch ( RuntimeException $error ) {
			self::assertContains( $error->getMessage(), array( 'media-type-invalid', 'media-signature-invalid' ) );
		}

		// Download headers enforce Content-Disposition: attachment and X-Content-Type-Options: nosniff.
		$headers = Private_Media::download_headers( 'Monthly Letter.pdf', 'application/pdf', 1234 );
		self::assertStringStartsWith( 'attachment; filename="', $headers['Content-Disposition'] );
		self::assertSame( 'nosniff', $headers['X-Content-Type-Options'] );
	}

	public function test_routes_read_on_every_device_and_send_only_on_administrator_devices(): void {
		$routes = (string) file_get_contents( __DIR__ . '/../includes/Rest/Mobile_Routes.php' );

		self::assertStringContainsString( "self::mobile_route( '/messages', 'GET', array( 'schedule:read', 'session:self' ), static fn( \\WP_REST_Request \$request ) => Controller::run( static fn(): array => Mobile::messages( \$request->get_query_params()['board'] ?? null ) ) );", $routes );
		self::assertMatchesRegularExpression( "#'/messages',\\s*'POST',\\s*'schedule:read',\\s*static fn\\( \\\\WP_REST_Request \\\$request \\) => Controller::run\\(\\s*static fn\\(\\): array => Mobile::send_message\\(#", $routes );
		self::assertMatchesRegularExpression( "#'/messages/\\(\\?P<id>\\[A-Za-z0-9_-\\]\\{1,64\\}\\)/turn-off',\\s*'POST',\\s*'schedule:read',#", $routes );
		self::assertMatchesRegularExpression( "#'/messages/\\(\\?P<id>\\[A-Za-z0-9_-\\]\\{1,64\\}\\)/pin',\\s*'POST',\\s*'schedule:read',#", $routes );
		self::assertMatchesRegularExpression( "#'/messages/\\(\\?P<id>\\[A-Za-z0-9_-\\]\\{1,64\\}\\)/attachments',\\s*'POST',\\s*'schedule:read',#", $routes );
		// The background check is unsigned, HTTPS-only, and answers only "did anything change?".
		self::assertMatchesRegularExpression( "#'/messages/version',\\s*array\\(\\s*'methods'\\s*=> 'GET',\\s*'permission_callback' => array\\( Mobile::class, 'public_permission' \\),\\s*'callback'\\s*=> static fn\\( \\\\WP_REST_Request \\\$request \\) => Controller::run\\( static fn\\(\\): array => Mobile::messages_version\\(\\) \\),#", $routes );
		self::assertStringNotContainsString( "'messages:", $routes, 'Older apps reject refreshed credentials that carry an unknown scope.' );
	}

	public function test_old_messages_are_deleted_30_days_after_they_stop_showing_and_attachments_tombstoned(): void {
		$jobs = (string) file_get_contents( __DIR__ . '/../includes/Jobs.php' );
		self::assertStringContainsString( "if ( self::cleanup_table_exists( Installer::table( 'announcements' ) ) ) {\n\t\t\t\t\t\tAnnouncements::purge_retention();", $jobs );

		$this->db->messages['expired-old'] = $this->row( 'expired-old', '2020-01-01 00:00:00', '2020-01-08 00:00:00' );
		$this->db->privateMedia['att-1']   = array(
			'id'         => 'att-1',
			'owner_type' => Private_Media::OWNER_TYPE_ANNOUNCEMENT,
			'owner_id'   => 'expired-old',
			'deleted_at' => null,
		);

		Announcements::purge_retention();

		self::assertNotNull( $this->db->privateMedia['att-1']['deleted_at'], 'Expired notice attachments are tombstoned during retention purge.' );
		self::assertCount( 2, $this->db->deletes );
		self::assertStringContainsString( 'DELETE FROM %i WHERE id = %s wp_clm_announcements expired-old', $this->db->deletes[0], 'A notice goes together with its files.' );
		self::assertStringContainsString( 'DELETE FROM %i WHERE ((expires_at IS NOT NULL AND expires_at < %s) OR (disabled_at IS NOT NULL AND disabled_at < %s)) AND id NOT IN (SELECT owner_id', $this->db->deletes[1] );
		self::assertStringContainsString( gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ), $this->db->deletes[1] );
	}

	/** @return array<string,mixed> */
	private function row( string $id, string $created_at, ?string $expires_at = null ): array {
		return array(
			'id'                => $id,
			'title'             => "Title $id",
			'body'              => "Body $id",
			'category'          => 'general',
			'is_pinned'         => 0,
			'audience_type'     => 'all',
			'audience_group_id' => null,
			'author_user_id'    => self::COORDINATOR,
			'author_name'       => 'Josh Rowan',
			'created_at'        => $created_at,
			'updated_at'        => null,
			'expires_at'        => $expires_at ?? gmdate( 'Y-m-d H:i:s', strtotime( $created_at . ' UTC' ) + 7 * DAY_IN_SECONDS ),
			'disabled_at'       => null,
			'disabled_by'       => null,
		);
	}

	private function useDevice( string $mode, ?string $participant_id = null ): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'             => 'device-' . $mode,
				'mode'           => $mode,
				'participant_id' => $participant_id,
			)
		);
	}

	/** @param array<string,mixed> $input A change made on the notice as it is now. */
	private function change( WP_User $user, string $id, array $input ): void {
		Announcements::update( $user, $id, $input + array( 'revision' => $this->revision( $id ) ) );
	}

	private function revision( string $id ): string {
		return array_column( Announcements::active(), 'revision', 'id' )[ $id ];
	}

	private function user( int $id ): WP_User {
		$user = $GLOBALS['clm_test_users'][ $id ] ?? null;
		self::assertInstanceOf( WP_User::class, $user );
		return $user;
	}

	/** @param list<string> $defaults */
	private function addAccount( int $user_id, string $role, array $defaults, string $name ): void {
		$caps = array_fill_keys( Capabilities::all(), false );
		foreach ( $defaults as $capability ) {
			$caps[ $capability ] = true;
		}
		$GLOBALS['clm_test_users'][ $user_id ]               = new WP_User( $user_id, array( $role ), $caps );
		$GLOBALS['clm_test_users'][ $user_id ]->display_name = $name;
	}
}
