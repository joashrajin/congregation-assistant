<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Support_Roster;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';

/**
 * The months that people of a retired or deactivated group already have a part
 * in stay whole: read, changed, cleared, auto-filled and restored as before.
 * On the plugin's own tables and SQL.
 *
 * Ann and Ben are in Group 2, the others in Group 1. Group 3 exists too.
 */
final class GroupDeactivationSchedulesTest extends TestCase {
	use DraftScheduleSite;

	private const HALL = 'hallAttendant';

	protected function setUp(): void {
		$this->openSite( Capabilities::MANAGE_MEETING_PROGRAM, Capabilities::MANAGE_SUPPORT_ROSTER, Capabilities::MANAGE_ACCESS );
		foreach ( array( 2, 3 ) as $group ) {
			$this->put( 'groups', array( 'id' => $group, 'public_id' => 'g' . $group, 'label' => 'Group ' . $group, 'display_order' => $group ) );
			$this->db->insert( 'wp_clm_overseer_groups', array( 'user_id' => self::SITE_USER, 'group_id' => $group, 'created_at' => '2030-01-01 00:00:00' ) );
		}
		$this->db->query( "UPDATE wp_clm_participants SET group_id = 2 WHERE id IN ('ann','ben')" );
		Access::refresh_user_group_cache( self::SITE_USER );
		foreach ( array( self::FIRST => 'one', self::SECOND => 'two' ) as $week => $key ) {
			$this->put( 'meeting_parts', array( 'id' => $key . '-reading', 'meeting_week_id' => $week, 'section' => 'treasures', 'part_number' => 4, 'title' => 'Bible Reading', 'part_type' => 'bibleReading', 'requires_assistant' => 0 ) );
		}
		$roles = Congregation_Profile::support_roles();
		foreach ( $roles as $role => $definition ) {
			$roles[ $role ] = array( 'enabled' => self::HALL === $role, 'meetingScope' => 'both' ) + $definition;
		}
		$GLOBALS['clm_test_congregation_profile'] = array( 'supportRoles' => $roles );
		Congregation_Profile::reset();
	}

	protected function tearDown(): void {
		$this->closeSite();
	}

	/** @return array<string,array{0:string,1:array<string,int>,2:array{0:int,1:int}}> How the group stops, where its people are then, and who has Ann's and Ben's parts. */
	public static function ways(): array {
		return array(
			'retired in Group builder'           => array( 'builder', array( 'ann' => 1, 'ben' => 3 ), array( 1, 3 ) ),
			'deactivated after everybody moved'  => array( 'deactivate', array( 'ann' => 1, 'ben' => 3 ), array( 1, 3 ) ),
			'deactivated with somebody still in' => array( 'deactivate', array( 'ann' => 3 ), array( 3, 1 ) ),
			'removed from the list'              => array( 'delete', array( 'ann' => 1, 'ben' => 3 ), array( 1, 3 ) ),
		);
	}

	/**
	 * @param array<string,int>      $moves
	 * @param array{0:int,1:int}     $owners
	 */
	#[DataProvider( 'ways' )]
	public function test_the_midweek_month_stays_whole( string $way, array $moves, array $owners ): void {
		$this->choose( 'one-reading', 'ann' );
		$this->choose( 'two-reading', 'ben' );
		$saved = Schedule::reset_month_assignments( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $this->midweekToken() ) );
		Schedule::restore_month_revision( (string) $saved['revisionId'], array( 'expectedToken' => $saved['stateToken'] ) );
		self::assertSame( array( 'one-reading' => 'ann/2', 'two-reading' => 'ben/2' ), $this->parts() );

		$this->stop( $way, $moves );
		self::assertSame( array( 'one-reading' => 'ann/' . $owners[0], 'two-reading' => 'ben/' . $owners[1] ), $this->parts() );

		// The page still shows him, and his part can be given to somebody else.
		$shown = array_column( Schedule::week( self::FIRST )['parts'], 'assignments', 'id' )['one-reading'];
		self::assertSame( array( 'ann' ), array_column( $shown, 'participantId' ) );
		Schedule::update_assignment( $shown[0]['id'], array( 'participantId' => 'cal' ) );
		Schedule::auto_assign_month( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $this->midweekToken() ) );
		self::assertSame( 'cal/1', $this->parts()['one-reading'] );

		// A version saved while the group was there is still the one that was saved.
		$month = Schedule::month_revisions( 2, 2030 );
		self::assertContains( $saved['revisionId'], array_column( $month['revisions'], 'id' ) );
		if ( count( $moves ) === 2 ) {
			Schedule::restore_month_revision( (string) $saved['revisionId'], array( 'expectedToken' => $month['stateToken'] ) );
			self::assertSame( array( 'one-reading' => 'ann/' . $owners[0], 'two-reading' => 'ben/' . $owners[1] ), $this->parts() );
		}
		self::assertSame( 2, Schedule::reset_month_assignments( array( 'month' => 2, 'year' => 2030, 'expectedToken' => $this->midweekToken() ) )['removed'] );
	}

	/**
	 * @param array<string,int>      $moves
	 * @param array{0:int,1:int}     $owners
	 */
	#[DataProvider( 'ways' )]
	public function test_the_support_month_stays_whole( string $way, array $moves, array $owners ): void {
		$fill = fn (): array => Support_Roster::revisioned_auto_assign( array( 'month' => 2, 'year' => 2030, 'weekIds' => array( self::FIRST, self::SECOND ), 'expectedToken' => $this->supportToken() ) );
		$this->duty( self::FIRST, 'ann' );
		$saved = $fill();
		$this->duty( self::SECOND, 'ben' );
		self::assertSame( array( self::SECOND => 'ben/2', self::FIRST => 'ann/2' ), $this->duties() );

		$this->stop( $way, $moves );
		self::assertSame( array( self::SECOND => 'ben/' . $owners[1], self::FIRST => 'ann/' . $owners[0] ), $this->duties() );
		$shown = Support_Roster::list( 2, 2030 );
		self::assertSame( 'ann', $shown[0]['assignments'][ self::HALL ]['participantId'] );

		$this->duty( self::SECOND, null );
		$fill();
		self::assertCount( 2, $this->duties() );
		$month = Support_Roster::month_revisions( 2, 2030 );
		self::assertContains( $saved['revisionId'], array_column( $month['revisions'], 'id' ) );
		Support_Roster::restore_month_revision( (string) $saved['revisionId'], array( 'expectedToken' => $month['stateToken'] ) );
		self::assertSame( array( self::FIRST => 'ann/' . $owners[0] ), $this->duties() );
	}

	/** What an older plugin left behind. */
	public function test_a_month_that_is_already_stuck_opens_when_the_group_is_activated_and_deactivated_once_more(): void {
		$this->choose( 'one-reading', 'ann' );
		$this->db->query( "UPDATE wp_clm_participants SET group_id = 1 WHERE id IN ('ann','ben')" );
		$this->db->query( 'UPDATE wp_clm_groups SET active = 0 WHERE id = 2' );
		Access::refresh_user_group_cache( self::SITE_USER );
		try {
			$this->midweekToken();
			self::fail( 'The month was expected to be stuck.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'group_forbidden', $error->error_code() );
		}
		Groups::update( 'g2', array( 'active' => true ) );
		Groups::update( 'g2', array( 'active' => false ) );
		self::assertSame( array( 'one-reading' => 'ann/1' ), $this->parts() );
		self::assertNotSame( '', $this->midweekToken() );
	}

	public function test_the_last_active_group_keeps_its_parts(): void {
		$this->choose( 'one-reading', 'ann' );
		$this->db->query( 'UPDATE wp_clm_groups SET active = 0 WHERE id IN (1,3)' );
		Groups::update( 'g2', array( 'active' => false ) );
		self::assertSame( array( 'one-reading' => 'ann/2' ), $this->parts() );
		Groups::update( 'g2', array( 'active' => true ) );
		self::assertSame( array( 'one-reading' => 'ann/2' ), $this->parts() );
	}

	/** @param array<string,int> $moves */
	private function stop( string $way, array $moves ): void {
		foreach ( $moves as $person => $group ) {
			$this->db->query( "UPDATE wp_clm_participants SET group_id = {$group} WHERE id = '{$person}'" );
		}
		match ( $way ) {
			'builder'    => Access::with_provisioning_lock( fn () => Db::transaction( fn () => Groups::retire_locked_from_builder( $this->db->get_results( 'SELECT * FROM wp_clm_groups WHERE id = 2', ARRAY_A ) ) ) ),
			'deactivate' => Groups::update( 'g2', array( 'active' => false ) ),
			'delete'     => Groups::delete( 'g2' ),
		};
		self::assertSame( '0', (string) $this->db->get_var( 'SELECT active FROM wp_clm_groups WHERE id = 2' ) );
		// Whoever had the group signs in again.
		$GLOBALS['clm_test_sessions'] = array( self::SITE_USER => array( 'draft-session' => array( 'login' => time(), 'expiration' => time() + HOUR_IN_SECONDS ) ) );
		Access::refresh_user_group_cache( self::SITE_USER );
	}

	private function choose( string $part, string $person ): void {
		Schedule::create_assignment( array( 'meetingPartId' => $part, 'participantId' => $person, 'role' => 'student', 'classroom' => 'main' ) );
	}

	private function duty( string $week, ?string $person ): void {
		Support_Roster::set( array( 'meetingWeekId' => $week, 'role' => self::HALL, 'participantId' => $person ) );
	}

	private function midweekToken(): string {
		return Schedule::month_revisions( 2, 2030 )['stateToken'];
	}

	private function supportToken(): string {
		return Support_Roster::month_revisions( 2, 2030 )['stateToken'];
	}

	/** @return array<string,string> Who has each part, and the group that it belongs to. */
	private function parts(): array {
		return array_column( $this->db->get_results( "SELECT meeting_part_id place, participant_id || '/' || group_id name FROM wp_clm_assignments ORDER BY 1" ), 'name', 'place' );
	}

	/** @return array<string,string> Who has each duty, and the group that it belongs to. */
	private function duties(): array {
		return array_column( $this->db->get_results( "SELECT meeting_week_id place, participant_id || '/' || group_id name FROM wp_clm_support_assignments ORDER BY 1" ), 'name', 'place' );
	}
}
