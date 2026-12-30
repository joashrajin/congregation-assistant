<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Admin;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Domain\Territory_Assignment_Record;
use PHPUnit\Framework\TestCase;

/** wpdb double for special-assignment, scope, link, and office reads. */
final class SpecialAssignmentsWpdb {
	public string $prefix     = 'wp_';
	public string $users      = 'wp_users';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var array<int,list<int>> */
	public array $groupsByUser = array();
	/** @var list<int> */
	public array $activeGroups = array( 3, 4 );
	/** @var array<string,array<string,mixed>> Keyed by user_id|assignment. */
	public array $assignments = array();
	/** @var array<int,array<string,mixed>> User-link rows keyed by user ID. */
	public array $links = array();
	/** @var array<string,array<string,mixed>> Office rows keyed by participant ID. */
	public array $offices = array();
	/** @var array<string,string|null> Each stored phone's revoked_at, keyed by device ID. */
	public array $deviceRevokedAt = array();
	/** @var array<string,bool> Publishers ticked "Territory servant", keyed by participant ID. */
	public array $servants = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'special_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return list<int> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		$args     = $prepared['args'] ?? array();
		if ( str_contains( (string) ( $prepared['query'] ?? '' ), 'is_territory_servant = 1' ) ) {
			// Accounts whose linked publisher is ticked.
			$ids = array();
			foreach ( $this->links as $user_id => $link ) {
				if ( in_array( $user_id, $args, true ) && ( $this->servants[ (string) $link['participant_id'] ] ?? false ) ) {
					$ids[] = $user_id;
				}
			}
			return $ids;
		}
		foreach ( $args as $arg ) {
			if ( is_string( $arg ) && str_contains( $arg, 'overseer_groups' ) ) {
				$user_id = 0;
				foreach ( array_reverse( $args ) as $candidate ) {
					if ( is_int( $candidate ) || ( is_string( $candidate ) && ctype_digit( $candidate ) ) ) {
						$user_id = (int) $candidate;
						break;
					}
				}
				return $this->groupsByUser[ $user_id ] ?? array();
			}
		}
		return $this->activeGroups;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? array(
			'query' => '',
			'args'  => array(),
		);
		$query    = (string) ( $prepared['query'] ?? '' );
		$args     = $prepared['args'] ?? array();
		$table    = (string) ( $args[0] ?? '' );
		if ( str_contains( $table, 'special_assignments' ) ) {
			if ( str_contains( $query, 'WHERE user_id = %d' ) ) {
				$user_id = (int) ( $args[1] ?? 0 );
				return array_values(
					array_filter(
						$this->assignments,
						static fn ( array $row ): bool => (int) ( $row['user_id'] ?? 0 ) === $user_id
					)
				);
			}
			return array_values( $this->assignments );
		}
		if ( str_contains( $table, 'participants' ) ) {
			if ( str_contains( $query, 'WHERE p.id IN (' ) ) {
				$rows = array();
				foreach ( array_slice( $args, 2 ) as $participant_id ) {
					$participant_id = (string) $participant_id;
					if ( isset( $this->offices[ $participant_id ] ) ) {
						$rows[] = array( 'id' => $participant_id ) + $this->offices[ $participant_id ];
					}
				}
				return $rows;
			}
			$participant_id = (string) ( $args[ count( $args ) - 1 ] ?? '' );
			return isset( $this->offices[ $participant_id ] ) ? array( $this->offices[ $participant_id ] ) : array();
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$prepared       = $this->prepared[ $token ] ?? array(
			'query' => '',
			'args'  => array(),
		);
		$args           = $prepared['args'] ?? array();
		if ( str_contains( (string) ( $prepared['query'] ?? '' ), 'SELECT revoked_at FROM %i WHERE id = %s' ) ) {
			$device_id = (string) ( $args[1] ?? '' );
			return array_key_exists( $device_id, $this->deviceRevokedAt )
				? array( 'revoked_at' => $this->deviceRevokedAt[ $device_id ] )
				: null;
		}
		$has_user_links = false;
		foreach ( $args as $arg ) {
			if ( is_string( $arg ) && str_contains( $arg, 'user_links' ) ) {
				$has_user_links = true;
				break;
			}
		}
		if ( $has_user_links ) {
			$user_id = 0;
			foreach ( array_reverse( $args ) as $arg ) {
				if ( is_int( $arg ) || ( is_string( $arg ) && ctype_digit( $arg ) ) ) {
					$user_id = (int) $arg;
					break;
				}
			}
			return $this->links[ $user_id ] ?? null;
		}
		return null;
	}

	public function get_var( string $token ): mixed {
		$query = (string) ( $this->prepared[ $token ]['query'] ?? $token );
		if ( 'SELECT DATABASE()' === $query ) {
			return 'clm_test';
		}
		// The territory servant tick on one current publisher.
		if ( str_contains( $query, 'SELECT p.is_territory_servant FROM' ) ) {
			$participant_id = (string) ( $this->prepared[ $token ]['args'][2] ?? '' );
			return ( $this->servants[ $participant_id ] ?? false ) ? '1' : '0';
		}
		// The access-provisioning lock is always free in these tests.
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		// The group an export's authorization is bound to.
		if ( str_contains( $query, 'SELECT label FROM %i WHERE id = %d AND active = 1' ) ) {
			$group_id = (int) ( $this->prepared[ $token ]['args'][1] ?? 0 );
			return in_array( $group_id, $this->activeGroups, true ) ? 'Group ' . $group_id : null;
		}
		return null;
	}

	public function query( string $token ): int {
		$prepared = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		$query    = (string) ( $prepared['query'] ?? '' );
		$args     = $prepared['args'] ?? array();
		if ( str_starts_with( ltrim( $query ), 'INSERT INTO' ) ) {
			$user_id    = (int) ( $args[1] ?? 0 );
			$assignment = (string) ( $args[2] ?? '' );
			if ( $user_id > 0 && '' !== $assignment ) {
				$this->assignments[ $user_id . '|' . $assignment ] = array(
					'user_id'     => $user_id,
					'assignment'  => $assignment,
					'assigned_by' => (int) ( $args[3] ?? 0 ),
					'created_at'  => (string) ( $args[4] ?? '' ),
				);
			}
			return 1;
		}
		if ( str_starts_with( ltrim( $query ), 'DELETE FROM' ) ) {
			$user_id    = (int) ( $args[1] ?? 0 );
			$assignment = (string) ( $args[2] ?? '' );
			$key        = $user_id . '|' . $assignment;
			if ( isset( $this->assignments[ $key ] ) ) {
				unset( $this->assignments[ $key ] );
				return 1;
			}
			return 0;
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		unset( $table, $data );
		return 1;
	}
}

final class SpecialAssignmentsTest extends TestCase {
	private mixed $originalWpdb;
	private mixed $originalSsl;
	private SpecialAssignmentsWpdb $db;
	private static int $nextUserId = 987400;

	protected function setUp(): void {
		$this->originalWpdb      = $GLOBALS['wpdb'];
		$this->originalSsl       = $GLOBALS['clm_test_ssl'] ?? null;
		$GLOBALS['clm_test_ssl'] = true;
		$this->db                = new SpecialAssignmentsWpdb();
		$GLOBALS['wpdb']         = $this->db;
		Special_Assignments::clear_cache();
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_ssl']             = $this->originalSsl;
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = 0;
		Special_Assignments::clear_cache();
	}

	public function test_assign_grants_a_talk_coordinator_to_an_elder_with_every_group(): void {
		$actor                             = $this->signInManager();
		$target                            = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $target ] = array( 3, 4 );
		$this->db->links[ $target ]        = $this->linkRow( $target, 'p-elder', 3 );
		$this->db->offices['p-elder']      = $this->officeRow( true, true );

		$GLOBALS['clm_test_current_user_id'] = $actor;
		$result                              = Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );

		self::assertSame(
			array(
				'userId'     => $target,
				'assignment' => Special_Assignments::TALK_COORDINATOR,
			),
			$result
		);
		self::assertTrue( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );
		$GLOBALS['clm_test_current_user_id'] = $target;
		self::assertTrue( true === Access::permission( Capabilities::MANAGE_PUBLIC_TALKS ) );
	}

	public function test_assign_rejects_unknown_duties_partial_scope_missing_links_and_offices(): void {
		$actor                               = $this->signInManager();
		$GLOBALS['clm_test_current_user_id'] = $actor;

		$target                            = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $target ] = array( 3, 4 );
		$this->db->links[ $target ]        = $this->linkRow( $target, 'p-elder', 3 );
		$this->db->offices['p-elder']      = $this->officeRow( true, true );
		try {
			Special_Assignments::assign( $target, 'choir_director' );
			self::fail( 'An unknown duty was granted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'invalid_assignment', $error->error_code() );
		}

		$partial                            = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $partial ] = array( 3 );
		$this->db->links[ $partial ]        = $this->linkRow( $partial, 'p-elder', 3 );
		try {
			Special_Assignments::assign( $partial, Special_Assignments::TALK_COORDINATOR );
			self::fail( 'A partial-scope duty was granted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'assignment_scope_required', $error->error_code() );
		}

		$unlinked                            = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $unlinked ] = array( 3, 4 );
		try {
			Special_Assignments::assign( $unlinked, Special_Assignments::TALK_COORDINATOR );
			self::fail( 'An unlinked duty was granted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'assignment_link_required', $error->error_code() );
		}

		$publisher                            = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $publisher ] = array( 3, 4 );
		$this->db->links[ $publisher ]        = $this->linkRow( $publisher, 'p-helper', 3 );
		$this->db->offices['p-helper']        = $this->officeRow( false, false );
		try {
			Special_Assignments::assign( $publisher, Special_Assignments::TALK_COORDINATOR );
			self::fail( 'A talk duty was granted without the elder office.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'assignment_office_required', $error->error_code() );
		}
		// Territory servant is a tick on the publisher record now, never a duty row.
		$GLOBALS['clm_test_current_user_id'] = $actor;
		foreach ( array( 'assign', 'unassign' ) as $change ) {
			try {
				Special_Assignments::$change( $publisher, Special_Assignments::TERRITORY_SERVANT );
				self::fail( "Territory servant must not be {$change}ed as a special duty." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 409, $error->status() );
				self::assertSame( 'assignment_moved_to_publisher', $error->error_code() );
				self::assertSame( 'Territory servant is now a tick on the publisher record.', $error->getMessage() );
			}
		}
		self::assertSame( array(), array_filter( $this->db->assignments, static fn ( array $row ): bool => Special_Assignments::TERRITORY_SERVANT === $row['assignment'] ) );

		$roleless                            = $this->makeUser( array(), array( Capabilities::ACCESS_CONSOLE => true ) );
		$this->db->groupsByUser[ $roleless ] = array( 3, 4 );
		$this->db->links[ $roleless ]        = $this->linkRow( $roleless, 'p-elder', 3 );
		try {
			Special_Assignments::assign( $roleless, Special_Assignments::TALK_COORDINATOR );
			self::fail( 'A duty was granted without a fixed role.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'assignment_role_required', $error->error_code() );
		}
	}

	public function test_ministerial_servants_may_coordinate_talks(): void {
		$actor                               = $this->signInManager();
		$GLOBALS['clm_test_current_user_id'] = $actor;
		$target                              = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $target ]   = array( 3, 4 );
		$this->db->links[ $target ]          = $this->linkRow( $target, 'p-ms', 4 );
		$this->db->offices['p-ms']           = $this->officeRow( false, true );

		$result = Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );
		self::assertSame( $target, $result['userId'] );
	}

	public function test_duties_lapse_when_scope_link_or_office_lapses(): void {
		$actor                               = $this->signInManager();
		$GLOBALS['clm_test_current_user_id'] = $actor;
		$target                              = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $target ]   = array( 3, 4 );
		$this->db->links[ $target ]          = $this->linkRow( $target, 'p-elder', 3 );
		$this->db->offices['p-elder']        = $this->officeRow( true, false );
		Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );
		self::assertTrue( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );

		$this->db->groupsByUser[ $target ] = array( 3 );
		Special_Assignments::clear_cache();
		self::assertFalse( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );

		$this->db->groupsByUser[ $target ] = array( 3, 4 );
		unset( $this->db->links[ $target ] );
		Special_Assignments::clear_cache();
		self::assertFalse( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );

		$this->db->links[ $target ]   = $this->linkRow( $target, 'p-elder', 3 );
		$this->db->offices['p-elder'] = $this->officeRow( false, false );
		Special_Assignments::clear_cache();
		self::assertFalse( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );
	}

	public function test_unassign_revokes_and_second_revoke_reports_not_found(): void {
		$actor                               = $this->signInManager();
		$GLOBALS['clm_test_current_user_id'] = $actor;
		$target                              = $this->makeElderGroupOverseer();
		Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );
		self::assertTrue( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );

		$result = Special_Assignments::unassign( $target, Special_Assignments::TALK_COORDINATOR );
		self::assertSame( $target, $result['userId'] );
		self::assertFalse( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );
		try {
			Special_Assignments::unassign( $target, Special_Assignments::TALK_COORDINATOR );
			self::fail( 'A missing duty revoked without an error.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'assignment_not_found', $error->error_code() );
		}
	}

	public function test_assignment_grants_only_its_two_duties(): void {
		$this->signInManager();
		$target                              = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $target ]   = array( 3, 4 );
		$this->db->links[ $target ]          = $this->linkRow( $target, 'p-elder', 3 );
		$this->db->offices['p-elder']        = $this->officeRow( true, false );
		$GLOBALS['clm_test_current_user_id'] = $target;

		self::assertFalse( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );
		self::assertTrue( true !== Access::permission( Capabilities::MANAGE_PUBLIC_TALKS ) );

		$GLOBALS['clm_test_current_user_id'] = $this->signInManager();
		Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );
		$GLOBALS['clm_test_current_user_id'] = $target;

		self::assertTrue( true === Access::permission( Capabilities::MANAGE_PUBLIC_TALKS ) );
		self::assertTrue( true !== Access::permission( Capabilities::MANAGE_TERRITORIES ) );
		self::assertTrue( true !== Access::permission( Capabilities::MANAGE_SUPPORT_ROSTER ) );
		self::assertTrue( Special_Assignments::can_manage_public_talks() );
		self::assertFalse( Special_Assignments::can_manage_territories() );
	}

	public function test_territory_servant_opens_the_s13_and_territory_admin(): void {
		$this->signInManager();
		$target                            = $this->makeUser( array( Capabilities::ROLE_SECRETARY ), $this->secretaryCaps() );
		$this->db->groupsByUser[ $target ] = array( 3, 4 );
		$this->db->links[ $target ]        = $this->linkRow( $target, 'p-sec', 4 );

		$GLOBALS['clm_test_current_user_id'] = $target;
		self::assertInstanceOf( \WP_Error::class, Territories::assigned_cards_permission() );

		// The Coordinator ticks the Secretary's publisher as a territory servant.
		$this->db->servants['p-sec'] = true;
		Special_Assignments::clear_cache();
		$GLOBALS['clm_test_current_user_id'] = $target;

		self::assertTrue( true === Territories::assigned_cards_permission() );
		self::assertTrue( true === Territory_Assignment_Record::screen_permission() );
		self::assertTrue( Territories::assigned_cards_permission() === true );
		self::assertTrue( Special_Assignments::current_user_can_export( Capabilities::MANAGE_TERRITORIES ) );
		self::assertFalse( Special_Assignments::current_user_can_export( Capabilities::EXPORT_GROUP_DATA ) );
	}

	public function test_servant_phone_scopes_follow_the_canonical_contract(): void {
		$this->signInManager();
		$target                            = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $target ] = array( 3, 4 );
		$this->db->links[ $target ]        = $this->linkRow( $target, 'p-elder', 3 );
		$this->db->offices['p-elder']      = $this->officeRow( true, false );

		$GLOBALS['clm_test_current_user_id'] = $this->signInManager();
		Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );
		$this->db->servants['p-elder'] = true;
		Special_Assignments::clear_cache();

		$user = get_user_by( 'id', $target );
		self::assertInstanceOf( \WP_User::class, $user );
		$method = new \ReflectionMethod( Mobile::class, 'admin_scopes_for_user' );
		$method->setAccessible( true );
		$scopes = $method->invoke( null, $user, true );

		self::assertSame(
			array(
				'schedule:read',
				'assignments:self',
				'public-talks:candidates',
				'public-talks:swap',
				'field-service:read',
				'field-service:write',
				'territories:cards:read',
				'territories:request',
				'territories:complete',
				'territories:manage',
				'participants:read',
			),
			array_values( $scopes )
		);
		$contract = new \ReflectionMethod( Mobile::class, 'admin_scope_contract_is_valid' );
		$contract->setAccessible( true );
		self::assertTrue( $contract->invoke( null, array_values( $scopes ) ) );
	}

	/**
	 * A Group Overseer's phone reads only his groups' cards. Coordinating public
	 * talks adds the schedule and the talk scopes, keeps his groups' cards, and
	 * never adds territory management.
	 */
	public function test_a_group_overseer_who_coordinates_talks_gets_a_schedule_phone_with_his_groups_cards(): void {
		$manager                           = $this->signInManager();
		$target                            = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->exactCaps( Capabilities::ROLE_GROUP_OVERSEER ) );
		$this->db->groupsByUser[ $target ] = array( 3, 4 );
		$this->db->links[ $target ]        = $this->linkRow( $target, 'p-elder', 3 );
		$this->db->offices['p-elder']      = $this->officeRow( true, false );
		$admin_scopes                      = new \ReflectionMethod( Mobile::class, 'admin_scopes' );
		$for_user                          = new \ReflectionMethod( Mobile::class, 'admin_scopes_for_user' );
		$cards                             = new \ReflectionMethod( Mobile::class, 'territory_device_access_for_user' );
		$contract                          = new \ReflectionMethod( Mobile::class, 'admin_scope_contract_is_valid' );
		$territory_only                    = ( new \ReflectionClass( Mobile::class ) )->getConstant( 'GROUP_OVERSEER_DEVICE_SCOPES' );

		$GLOBALS['clm_test_current_user_id'] = $target;
		self::assertSame( $territory_only, $admin_scopes->invoke( null, true ) );
		self::assertSame( $territory_only, array_values( $for_user->invoke( null, get_user_by( 'id', $target ), false ) ) );

		$GLOBALS['clm_test_current_user_id'] = $manager;
		Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );
		$expected = array(
			'schedule:read',
			'assignments:self',
			'public-talks:candidates',
			'public-talks:swap',
			'field-service:read',
			'field-service:write',
			'territories:cards:read',
			'territories:request',
			'territories:complete',
			'participants:read',
		);
		$GLOBALS['clm_test_current_user_id'] = $target;
		self::assertSame( $expected, $admin_scopes->invoke( null, true ) );
		self::assertSame( $expected, array_values( $for_user->invoke( null, get_user_by( 'id', $target ), true ) ) );
		self::assertTrue( $contract->invoke( null, $expected ) );

		// His groups' cards stay readable on that phone, as allocated access ...
		$context = $cards->invoke( null, get_user_by( 'id', $target ), $expected );
		self::assertIsArray( $context );
		self::assertSame( Capabilities::ROLE_GROUP_OVERSEER, $context['role'] );
		self::assertSame( 'allocated', $context['accessMode'] );
		// ... but never with territory management, and a territory-only phone still works.
		self::assertNull( $cards->invoke( null, get_user_by( 'id', $target ), array_merge( $expected, array( 'territories:manage' ) ) ) );
		self::assertIsArray( $cards->invoke( null, get_user_by( 'id', $target ), $territory_only ) );

		// Once the duty lapses, his schedule phone no longer reads cards; he pairs again.
		$GLOBALS['clm_test_current_user_id'] = $manager;
		Special_Assignments::unassign( $target, Special_Assignments::TALK_COORDINATOR );
		$GLOBALS['clm_test_current_user_id'] = $target;
		self::assertNull( $cards->invoke( null, get_user_by( 'id', $target ), $expected ) );
		self::assertSame( $territory_only, $admin_scopes->invoke( null, true ) );
	}

	/**
	 * A Group Overseer with a servant duty pairs with his participant link like
	 * any administrator, so WordPress's device list must judge his phone with
	 * that link too. It used to drop the link, so a territory servant's phone
	 * read as inactive while it worked.
	 */
	public function test_a_group_overseer_servant_phone_is_judged_with_his_participant_link(): void {
		$state = new \ReflectionMethod( Mobile::class, 'admin_device_user_state' );
		foreach ( array( Special_Assignments::TALK_COORDINATOR, Special_Assignments::TERRITORY_SERVANT ) as $duty ) {
			$manager                           = $this->signInManager();
			$target                            = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->exactCaps( Capabilities::ROLE_GROUP_OVERSEER ) );
			$this->db->groupsByUser[ $target ] = array( 3, 4 );
			$this->db->links[ $target ]        = $this->linkRow( $target, 'p-elder-' . $target, 3 );
			$this->db->offices[ 'p-elder-' . $target ] = $this->officeRow( true, false );

			$GLOBALS['clm_test_current_user_id'] = $target;
			$context                             = array(
				'active_groups' => null,
				'admin_users'   => array(),
				'admin_targets' => array(),
			);
			$plain                               = $state->invokeArgs( null, array( $target, &$context ) );
			// Without a duty, the territory-only phone has no participant binding.
			self::assertNull( $plain['link'], $duty );
			self::assertSame( ( new \ReflectionClass( Mobile::class ) )->getConstant( 'GROUP_OVERSEER_DEVICE_SCOPES' ), array_values( $plain['available_scopes'] ), $duty );

			$GLOBALS['clm_test_current_user_id'] = $manager;
			if ( Special_Assignments::TERRITORY_SERVANT === $duty ) {
				// A tick on his publisher, not a duty row.
				$this->db->servants[ 'p-elder-' . $target ] = true;
				Special_Assignments::clear_cache();
			} else {
				Special_Assignments::assign( $target, $duty );
			}
			$GLOBALS['clm_test_current_user_id'] = $target;
			$context                             = array(
				'active_groups' => null,
				'admin_users'   => array(),
				'admin_targets' => array(),
			);
			$servant                             = $state->invokeArgs( null, array( $target, &$context ) );
			self::assertTrue( $servant['valid'], $duty );
			self::assertSame( 'p-elder-' . $target, $servant['link']['participantId'] ?? null, $duty );
			self::assertContains( 'assignments:self', $servant['available_scopes'], $duty );
			self::assertContains( 'schedule:read', $servant['available_scopes'], $duty );
		}
	}

	/**
	 * A territory-only phone can outlive the moment its Group Overseer gains
	 * the talk duty (his link re-added, his office restored). Its requests
	 * still pass on the territory-only rule, so WordPress lists it connected
	 * by that rule too, not inactive.
	 */
	public function test_a_talk_coordinator_s_territory_only_phone_is_listed_as_it_works(): void {
		$manager   = $this->signInManager();
		$target    = $this->makeElderGroupOverseer();
		$territory = $this->adminDeviceRow( $target, $manager, ( new \ReflectionClass( Mobile::class ) )->getConstant( 'GROUP_OVERSEER_DEVICE_SCOPES' ), null );
		$check     = new \ReflectionMethod( Mobile::class, 'assert_device_target_active' );
		Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );
		$GLOBALS['clm_test_current_user_id'] = $target;
		$schedule                            = $this->adminDeviceRow( $target, $manager, $this->adminScopesFor( $target ), 'p-elder-' . $target );

		foreach ( array( 'session:self', 'territories:cards:read', 'territories:complete' ) as $scope ) {
			Special_Assignments::clear_cache();
			$check->invoke( null, $territory, $scope );
		}
		self::assertSame( 'connected', $this->listedStatus( $territory ) );
		self::assertSame( 'connected', $this->listedStatus( $schedule ) );

		// Once the duty lapses, the schedule phone's talks and cards stop and
		// it is listed inactive; the territory-only phone stays connected.
		$this->db->activeGroups = array( 3, 4, 5 );
		self::assertSame( 'connected', $this->listedStatus( $territory ) );
		self::assertSame( 'inactive', $this->listedStatus( $schedule ) );
	}

	/**
	 * Authentication caches duties before a phone write takes the provisioning
	 * lock, and a Coordinator removing the duty commits under that same lock.
	 * So the lock, and the fresh capability check, read duties again.
	 */
	public function test_the_lock_and_the_fresh_check_read_duties_again(): void {
		$this->signInManager();
		$target = $this->makeElderGroupOverseer();
		Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );
		$key = $target . '|' . Special_Assignments::TALK_COORDINATOR;
		$row = $this->db->assignments[ $key ];

		$GLOBALS['clm_test_current_user_id'] = $target;
		self::assertTrue( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );
		// The Coordinator's change commits in another request; this one still holds the old answer.
		unset( $this->db->assignments[ $key ] );
		self::assertTrue( Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR ) );
		self::assertFalse(
			Access::with_provisioning_lock(
				static fn (): bool => Special_Assignments::user_has_valid_assignment( $target, Special_Assignments::TALK_COORDINATOR )
			)
		);

		$this->db->assignments[ $key ] = $row;
		Special_Assignments::clear_cache();
		self::assertTrue( true === Access::refresh_current_user_permission( Capabilities::MANAGE_PUBLIC_TALKS ) );
		unset( $this->db->assignments[ $key ] );
		$fresh = Access::refresh_current_user_permission( Capabilities::MANAGE_PUBLIC_TALKS );
		self::assertInstanceOf( \WP_Error::class, $fresh );
		self::assertSame( 'clm_forbidden', $fresh->get_error_code() );
	}

	/** A phone revoked while its delete waited for the lock is refused there. */
	public function test_a_phone_is_read_again_before_it_deletes(): void {
		$device  = new \ReflectionProperty( Mobile::class, 'device' );
		$recheck = new \ReflectionMethod( Mobile::class, 'require_device_still_connected' );
		$cases   = array(
			'revoked meanwhile' => '2030-01-01 00:00:00',
			'no longer stored'  => false,
		);
		try {
			$device->setValue( null, array( 'id' => 'phone-1' ) );
			$this->db->deviceRevokedAt['phone-1'] = null;
			$recheck->invoke( null );
			foreach ( $cases as $case => $revoked_at ) {
				if ( false === $revoked_at ) {
					unset( $this->db->deviceRevokedAt['phone-1'] );
				} else {
					$this->db->deviceRevokedAt['phone-1'] = $revoked_at;
				}
				try {
					$recheck->invoke( null );
					self::fail( "A phone $case must be refused." );
				} catch ( Domain_Error $error ) {
					self::assertSame( 401, $error->status(), $case );
				}
			}
		} finally {
			$device->setValue( null, null );
		}
	}

	public function test_directory_and_module_and_route_contracts(): void {
		$this->signInManager();
		$target                            = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->overseerCaps() );
		$this->db->groupsByUser[ $target ] = array( 3, 4 );
		$this->db->links[ $target ]        = $this->linkRow( $target, 'p-elder', 3 );
		$this->db->offices['p-elder']      = $this->officeRow( true, false );

		$GLOBALS['clm_test_current_user_id'] = $this->signInManager();
		Special_Assignments::assign( $target, Special_Assignments::TALK_COORDINATOR );

		$directory = Special_Assignments::assignments_for_users( array( $target, 424242 ) );
		self::assertSame( array( Special_Assignments::TALK_COORDINATOR ), $directory[ $target ] ?? null );
		self::assertArrayNotHasKey( 424242, $directory );

		$modules = ( new \ReflectionClass( Admin::class ) )->getConstant( 'MODULES' );
		self::assertSame( array( Special_Assignments::class, 'talks_module_permission' ), $modules['talks']['permission'] );
		self::assertSame( array( Special_Assignments::class, 'territory_module_permission' ), $modules['territory-dashboard']['permission'] );
		self::assertSame( array( Special_Assignments::class, 'territory_module_permission' ), $modules['territory-progress']['permission'] );

		$GLOBALS['clm_test_current_user_id'] = $target;
		self::assertTrue( true === Special_Assignments::talks_module_permission() );
		self::assertInstanceOf( \WP_Error::class, Special_Assignments::territory_module_permission() );

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "self::route( '/access/special-assignments', 'GET', 'clm_manage_access'", $routes );
		self::assertStringContainsString( "self::route( '/access/users/(?P<user_id>\\d+)/special-assignment', 'PUT', 'clm_manage_access'", $routes );
		$exports = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Exports.php' );
		self::assertStringContainsString( 'Special_Assignments::current_user_can_export', $exports );
	}

	/**
	 * The Coordinator and an elder with the Public Talk Coordinator duty both
	 * add, edit and export talks, in WordPress and on the phone. The Secretary
	 * does not, unless he is given the duty (the user's choice, 2026-11-14).
	 */
	public function test_a_talk_coordinator_exports_the_talk_schedule_and_a_secretary_does_not(): void {
		$coordinator = $this->signInManager();
		$elder       = $this->makeElderGroupOverseer();
		Special_Assignments::assign( $elder, Special_Assignments::TALK_COORDINATOR );
		$secretary                            = $this->makeUser( array( Capabilities::ROLE_SECRETARY ), $this->exactCaps( Capabilities::ROLE_SECRETARY ) );
		$this->db->groupsByUser[ $secretary ] = array( 3, 4 );

		$original_session                  = $GLOBALS['clm_test_session_token'];
		$original_options                  = $GLOBALS['clm_test_options'];
		$GLOBALS['clm_test_session_token'] = 'talk-schedule-export-session';
		unset( $GLOBALS['clm_test_options'][ Installer::BOOTSTRAP_ACCESS_OPTION ] );
		$context = new \ReflectionMethod( Exports::class, 'authorize_context' );
		$request = array(
			'type'    => 'public-talks-pdf',
			'groupId' => 3,
			'month'   => 12,
			'year'    => 2026,
			'months'  => 2,
		);
		try {
			foreach ( array( 'Coordinator' => $coordinator, 'talk coordinator' => $elder ) as $who => $user_id ) {
				$GLOBALS['clm_test_current_user_id'] = $user_id;
				Special_Assignments::clear_cache();
				self::assertTrue( true === Access::permission( Capabilities::MANAGE_PUBLIC_TALKS ), $who . ' adds and edits talks.' );
				$authorized = $context->invoke( null, $request );
				self::assertIsArray( $authorized, $who . ' exports the schedule.' );
				self::assertSame( array( 12, 2026, 2 ), array( $authorized['month'], $authorized['year'], $authorized['months'] ), $who );
				self::assertContains( 'public-talks:swap', $this->adminScopesFor( $user_id ), $who . "'s phone adds, edits and shares it." );
			}
			$GLOBALS['clm_test_current_user_id'] = $elder;
			self::assertTrue( Special_Assignments::current_user_can_export( Capabilities::MANAGE_PUBLIC_TALKS ) );
			// Only 1, 2 or 3 months; the old "next 6 months" is gone.
			$error = $context->invoke( null, array( 'months' => 6 ) + $request );
			self::assertInstanceOf( \WP_Error::class, $error );
			self::assertSame( 'clm_invalid_export_period', $error->get_error_code() );
			$error = $context->invoke( null, array_diff_key( $request, array( 'month' => true ) ) );
			self::assertInstanceOf( \WP_Error::class, $error );
			self::assertSame( 'clm_invalid_export_period', $error->get_error_code() );

			$GLOBALS['clm_test_current_user_id'] = $secretary;
			Special_Assignments::clear_cache();
			self::assertTrue( true !== Access::permission( Capabilities::MANAGE_PUBLIC_TALKS ) );
			self::assertFalse( Special_Assignments::current_user_can_export( Capabilities::MANAGE_PUBLIC_TALKS ) );
			$error = $context->invoke( null, $request );
			self::assertInstanceOf( \WP_Error::class, $error );
			self::assertSame( 'clm_export_forbidden', $error->get_error_code() );
			self::assertNotContains( 'public-talks:swap', $this->adminScopesFor( $secretary ) );
		} finally {
			$GLOBALS['clm_test_session_token'] = $original_session;
			$GLOBALS['clm_test_options']       = $original_options;
		}
	}

	/**
	 * Every phone that manages public talks sees who offered hospitality:
	 * the Coordinator's, and an elder Secretary's or Group Overseer's once he
	 * has the Public Talk Coordinator duty, their web apps too. A publisher's
	 * device never does, and neither does a phone whose duty lapsed.
	 */
	public function test_every_talk_coordinator_device_sees_who_offered_hospitality_and_no_other(): void {
		$manage    = new \ReflectionMethod( Mobile::class, 'device_can_manage' );
		$sees_host = static function ( int $user_id, array $device ) use ( $manage ): bool {
			$GLOBALS['clm_test_current_user_id'] = $user_id;
			Special_Assignments::clear_cache();
			return $manage->invoke( null, $device, 'public-talks:swap', Capabilities::MANAGE_PUBLIC_TALKS );
		};
		$coordinator = $this->signInManager();
		$scopes      = $this->adminScopesFor( $coordinator );
		self::assertContains( 'public-talks:swap', $scopes );
		$phone = $this->adminDeviceRow( $coordinator, $coordinator, $scopes, null );
		self::assertTrue( $sees_host( $coordinator, $phone ), 'The Coordinator’s phone.' );
		self::assertTrue( $sees_host( $coordinator, array( 'platform' => 'web' ) + $phone ), 'The Coordinator’s iPhone or iPad web app.' );
		self::assertFalse( $sees_host( $coordinator, array( 'mode' => 'participant' ) + $phone ), 'A publisher’s device, whatever its scopes say.' );

		$secretary                            = $this->makeUser( array( Capabilities::ROLE_SECRETARY ), $this->exactCaps( Capabilities::ROLE_SECRETARY ) );
		$this->db->groupsByUser[ $secretary ] = array( 3, 4 );
		$this->db->links[ $secretary ]        = $this->linkRow( $secretary, 'p-secretary', 3 );
		$this->db->offices['p-secretary']     = $this->officeRow( true, false );
		$before                               = $this->adminScopesFor( $secretary );
		self::assertNotContains( 'public-talks:swap', $before );
		// Without the duty even a phone holding the talk scope can't see who hosts.
		self::assertFalse( $sees_host( $secretary, $this->adminDeviceRow( $secretary, $secretary, array_merge( $before, array( 'public-talks:swap' ) ), 'p-secretary' ) ) );

		$elder                               = $this->makeElderGroupOverseer();
		$GLOBALS['clm_test_current_user_id'] = $coordinator;
		Special_Assignments::assign( $secretary, Special_Assignments::TALK_COORDINATOR );
		Special_Assignments::assign( $elder, Special_Assignments::TALK_COORDINATOR );
		foreach ( array( 'Secretary' => $secretary, 'Group Overseer' => $elder ) as $who => $user_id ) {
			$scopes = $this->adminScopesFor( $user_id );
			self::assertContains( 'schedule:read', $scopes, $who );
			self::assertContains( 'public-talks:swap', $scopes, $who );
			$phone = $this->adminDeviceRow( $user_id, $user_id, $scopes, null );
			self::assertTrue( $sees_host( $user_id, $phone ), $who . ' with the Public Talk Coordinator duty.' );
			self::assertTrue( $sees_host( $user_id, array( 'platform' => 'web' ) + $phone ), $who . '’s web app.' );
		}

		// The duty lapses: the same phone stops seeing who hosts at once.
		$phone                               = $this->adminDeviceRow( $elder, $elder, $this->adminScopesFor( $elder ), null );
		$GLOBALS['clm_test_current_user_id'] = $coordinator;
		Special_Assignments::unassign( $elder, Special_Assignments::TALK_COORDINATOR );
		self::assertFalse( $sees_host( $elder, $phone ) );

		// The schedule, an offer's answer and the Overview's next talk all use that one test.
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( "\$can_manage_public_talks = self::device_can_manage( \$device, 'public-talks:swap', Capabilities::MANAGE_PUBLIC_TALKS );", $mobile );
		self::assertStringContainsString( "self::public_talk_schedule( \$from, \$to, \$can_manage_public_talks, null, false, \$sees_drafts ),\n\t\t\tempty( \$device['participant_id'] ) ? null : (string) \$device['participant_id'],\n\t\t\t\$can_manage_public_talks", $mobile );
		self::assertStringContainsString( "\$manager = self::device_can_manage( \$device, 'public-talks:swap', Capabilities::MANAGE_PUBLIC_TALKS );", $mobile );
	}

	/**
	 * The Coordinator stays the Coordinator when his own publisher is ticked as
	 * territory servant: he still manages every administrator's devices (the
	 * Mobile App page, his phone's Connect screen, pairing for others and
	 * clearing disconnected phones). A ticked Group Overseer does not.
	 */
	public function test_a_coordinator_ticked_as_territory_servant_still_manages_every_device(): void {
		$manager    = new \ReflectionMethod( Mobile::class, 'current_user_is_operational_access_manager' );
		$may_manage = new \ReflectionMethod( Mobile::class, 'may_manage_device_row' );
		$other      = array(
			'mode'       => 'admin',
			'wp_user_id' => 1,
			'group_id'   => null,
		);

		$coordinator                            = $this->makeUser( array( Capabilities::ROLE_COORDINATOR ), $this->exactCaps( Capabilities::ROLE_COORDINATOR ) );
		$this->db->groupsByUser[ $coordinator ] = array( 3, 4 );
		$this->db->links[ $coordinator ]        = $this->linkRow( $coordinator, 'p-coordinator', 3 );
		$GLOBALS['clm_test_current_user_id']    = $coordinator;
		Special_Assignments::clear_cache();
		self::assertTrue( $manager->invoke( null ) );

		$this->db->servants['p-coordinator'] = true;
		Special_Assignments::clear_cache();
		self::assertTrue( Special_Assignments::user_has_valid_assignment( $coordinator, Special_Assignments::TERRITORY_SERVANT ), 'The tick is in force.' );
		self::assertTrue( $manager->invoke( null ), 'Still the Coordinator with his publisher ticked.' );
		self::assertTrue( $may_manage->invoke( null, $other ), 'He still manages another administrator\'s phone.' );

		$overseer                            = $this->makeElderGroupOverseer();
		$this->db->servants[ 'p-elder-' . $overseer ] = true;
		$GLOBALS['clm_test_current_user_id'] = $overseer;
		Special_Assignments::clear_cache();
		self::assertTrue( Special_Assignments::user_has_valid_assignment( $overseer, Special_Assignments::TERRITORY_SERVANT ) );
		self::assertFalse( $manager->invoke( null ), 'A ticked Group Overseer is not the Coordinator.' );
		self::assertFalse( $may_manage->invoke( null, $other ) );
	}

	/** @param array<string,bool> $caps */
	private function makeUser( array $roles, array $caps ): int {
		$user_id                               = ++self::$nextUserId;
		$GLOBALS['clm_test_users'][ $user_id ] = new \WP_User( $user_id, $roles, $caps );
		// Group fixtures are attached after creation; the first authoritative
		// scope read lazily picks them up, so nothing is cached here.
		return $user_id;
	}

	private function signInManager(): int {
		$manager                             = $this->makeUser( array( Capabilities::ROLE_COORDINATOR ), $this->managerCaps() );
		$this->db->groupsByUser[ $manager ]  = array( 3, 4 );
		$GLOBALS['clm_test_current_user_id'] = $manager;
		return $manager;
	}

	/** @return array<string,bool> */
	private function managerCaps(): array {
		return array(
			Capabilities::ACCESS_CONSOLE       => true,
			Capabilities::MANAGE_ACCESS        => true,
			Capabilities::MANAGE_GROUP_MEMBERS => true,
			Capabilities::MANAGE_FIELD_SERVICE => true,
			Capabilities::MANAGE_PUBLIC_TALKS  => true,
			Capabilities::MANAGE_TERRITORIES   => true,
		);
	}

	/** @return array<string,bool> */
	private function overseerCaps(): array {
		return array(
			Capabilities::ACCESS_CONSOLE       => true,
			Capabilities::VIEW_GROUP_MEMBERS   => true,
			Capabilities::MANAGE_FIELD_SERVICE => true,
		);
	}

	/**
	 * The exact stored profile Roles & Access writes for one role: every plugin
	 * capability true or false, which the mobile territory role requires.
	 *
	 * @return array<string,bool>
	 */
	private function exactCaps( string $role ): array {
		$caps = array( $role => true );
		foreach ( Capabilities::all() as $capability ) {
			$caps[ $capability ] = in_array( $capability, Capabilities::role_defaults( $role ), true );
		}
		return $caps;
	}

	/** An exact Group Overseer of groups 3 and 4, linked to an elder publisher. */
	private function makeElderGroupOverseer(): int {
		$target                                    = $this->makeUser( array( Capabilities::ROLE_GROUP_OVERSEER ), $this->exactCaps( Capabilities::ROLE_GROUP_OVERSEER ) );
		$this->db->groupsByUser[ $target ]         = array( 3, 4 );
		$this->db->links[ $target ]                = $this->linkRow( $target, 'p-elder-' . $target, 3 );
		$this->db->offices[ 'p-elder-' . $target ] = $this->officeRow( true, false );
		return $target;
	}

	/**
	 * The scope set a phone pairs with for this account now, as the current user.
	 *
	 * @return list<string>
	 */
	private function adminScopesFor( int $user_id ): array {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		return array_values( ( new \ReflectionMethod( Mobile::class, 'admin_scopes' ) )->invoke( null, true ) );
	}

	/**
	 * A stored, unrevoked Android administrator phone.
	 *
	 * @param list<string> $scopes Its canonical scope set.
	 * @return array<string,mixed>
	 */
	private function adminDeviceRow( int $user_id, int $issuer, array $scopes, ?string $participant_id ): array {
		return array(
			'id'                  => 'device-' . $user_id . '-' . count( $scopes ),
			'mode'                => 'admin',
			'platform'            => 'android',
			'participant_id'      => $participant_id,
			'wp_user_id'          => $user_id,
			'created_by'          => $issuer,
			'issuer_session_hash' => str_repeat( 'a', 64 ),
			'scopes'              => implode( ' ', $scopes ),
			'refresh_expires_at'  => '2031-01-01 00:00:00',
			'revoked_at'          => null,
		);
	}

	/**
	 * The connection state WordPress's device list shows for one phone.
	 *
	 * @param array<string,mixed> $row Stored device row.
	 */
	private function listedStatus( array $row ): string {
		Special_Assignments::clear_cache();
		$context = array();
		$args    = array( $row, '2030-06-01 00:00:00', &$context );
		return ( new \ReflectionMethod( Mobile::class, 'device_connection_status' ) )->invokeArgs( null, $args );
	}

	/** @return array<string,bool> */
	private function secretaryCaps(): array {
		return array(
			Capabilities::ACCESS_CONSOLE       => true,
			Capabilities::VIEW_GROUP_MEMBERS   => true,
			Capabilities::MANAGE_GROUP_MEMBERS => true,
			Capabilities::MANAGE_FIELD_SERVICE => true,
		);
	}

	/** @return array<string,mixed> */
	private function linkRow( int $user_id, string $participant_id, int $group_id ): array {
		return array(
			'id'                 => 'link-' . $user_id,
			'wp_user_id'         => $user_id,
			'participant_id'     => $participant_id,
			'updated_at'         => '2030-01-01 12:00:00',
			'group_id'           => $group_id,
			'first_name'         => 'Test',
			'last_name'          => 'Elder',
			'participant_active' => 1,
			'group_label'        => 'Group ' . $group_id,
			'group_active'       => 1,
			'group_deleted_at'   => null,
		);
	}

	/** @return array<string,mixed> */
	private function officeRow( bool $elder, bool $ministerial ): array {
		return array(
			'active'                 => 1,
			'group_active'           => 1,
			'is_elder'               => $elder ? 1 : 0,
			'is_ministerial_servant' => $ministerial ? 1 : 0,
		);
	}

	public function test_only_the_stored_capability_changes_the_congregation_boundary(): void {
		$territories = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Territories.php' );
		self::assertSame( 3, substr_count( $territories, "Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );\n\t\tself::require_boundary_editor();" ) );
		self::assertStringContainsString( "if ( ! current_user_can( Capabilities::MANAGE_TERRITORIES ) ) {", $territories );
	}

	public function test_valid_assignments_for_users_matches_single_user_validity_in_batch(): void {
		$coordinator = $this->signInManager();
		$talk_elder  = $this->makeElderGroupOverseer();
		$territory   = $this->makeElderGroupOverseer();
		$both        = $this->makeElderGroupOverseer();
		$partial     = $this->makeElderGroupOverseer();
		$inactive    = $this->makeElderGroupOverseer();
		$non_elder   = $this->makeElderGroupOverseer();

		$GLOBALS['clm_test_current_user_id'] = $coordinator;
		Special_Assignments::assign( $talk_elder, Special_Assignments::TALK_COORDINATOR );
		Special_Assignments::assign( $both, Special_Assignments::TALK_COORDINATOR );
		Special_Assignments::assign( $partial, Special_Assignments::TALK_COORDINATOR );
		Special_Assignments::assign( $inactive, Special_Assignments::TALK_COORDINATOR );
		Special_Assignments::assign( $non_elder, Special_Assignments::TALK_COORDINATOR );

		$this->db->servants[ 'p-elder-' . $territory ] = true;
		$this->db->servants[ 'p-elder-' . $both ]      = true;
		$this->db->servants[ 'p-elder-' . $partial ]   = true;

		// Break one requirement on each negative case.
		$this->db->groupsByUser[ $partial ]             = array( 3 );
		$this->db->links[ $inactive ]['participant_active'] = 0;
		$this->db->offices[ 'p-elder-' . $non_elder ]   = $this->officeRow( false, false );

		$user_ids = array( $talk_elder, $territory, $both, $partial, $inactive, $non_elder );
		$links    = array();
		foreach ( $user_ids as $uid ) {
			$row          = $this->db->links[ $uid ];
			$links[ $uid ] = array(
				'wpUserId'      => $uid,
				'participantId' => (string) $row['participant_id'],
				'groupId'       => (int) $row['group_id'],
				'active'        => 1 === (int) $row['participant_active'] && 1 === (int) $row['group_active'],
			);
		}

		$batched = Special_Assignments::valid_assignments_for_users(
			$user_ids,
			$this->db->activeGroups,
			$this->db->groupsByUser,
			$links
		);

		Special_Assignments::clear_cache();
		foreach ( $user_ids as $uid ) {
			self::assertSame(
				Special_Assignments::user_has_valid_assignment( $uid, Special_Assignments::TALK_COORDINATOR ),
				$batched[ $uid ][ Special_Assignments::TALK_COORDINATOR ],
				'TALK_COORDINATOR parity for user ' . $uid
			);
			self::assertSame(
				Special_Assignments::user_has_valid_assignment( $uid, Special_Assignments::TERRITORY_SERVANT ),
				$batched[ $uid ][ Special_Assignments::TERRITORY_SERVANT ],
				'TERRITORY_SERVANT parity for user ' . $uid
			);
		}
		self::assertTrue( $batched[ $talk_elder ][ Special_Assignments::TALK_COORDINATOR ] );
		self::assertFalse( $batched[ $talk_elder ][ Special_Assignments::TERRITORY_SERVANT ] );
		self::assertTrue( $batched[ $territory ][ Special_Assignments::TERRITORY_SERVANT ] );
		self::assertFalse( $batched[ $territory ][ Special_Assignments::TALK_COORDINATOR ] );
		self::assertTrue( $batched[ $both ][ Special_Assignments::TALK_COORDINATOR ] );
		self::assertTrue( $batched[ $both ][ Special_Assignments::TERRITORY_SERVANT ] );
		self::assertFalse( $batched[ $partial ][ Special_Assignments::TALK_COORDINATOR ] );
		self::assertFalse( $batched[ $partial ][ Special_Assignments::TERRITORY_SERVANT ] );
		self::assertFalse( $batched[ $inactive ][ Special_Assignments::TALK_COORDINATOR ] );
		self::assertFalse( $batched[ $non_elder ][ Special_Assignments::TALK_COORDINATOR ] );

		// Empty active groups short-circuits to all false.
		$empty_active = Special_Assignments::valid_assignments_for_users( $user_ids, array(), $this->db->groupsByUser, $links );
		self::assertFalse( $empty_active[ $talk_elder ][ Special_Assignments::TALK_COORDINATOR ] );
		self::assertFalse( $empty_active[ $territory ][ Special_Assignments::TERRITORY_SERVANT ] );

		// Over-500 bound fails closed.
		try {
			Special_Assignments::valid_assignments_for_users( range( 1, 501 ), $this->db->activeGroups, array(), array() );
			self::fail( 'Expected >500 user IDs to fail closed.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'too large', $error->getMessage() );
		}
	}
}
