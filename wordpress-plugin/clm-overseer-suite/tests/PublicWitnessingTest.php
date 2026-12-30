<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Public_Witnessing;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Jobs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * Public witnessing on the plugin's own tables and SQL (SqliteWpdb).
 *
 * The site's clock stands at Monday 8 April 2030, 08:00.
 */
final class PublicWitnessingTest extends TestCase {
	private const MANAGER = 42;
	private const HANNAH  = 'p-hannah';
	private const DANIEL  = 'p-daniel';
	private const MIRIAM  = 'p-miriam';
	private const LUKE    = 'p-luke';
	private const OSCAR   = 'p-oscar';

	private SqliteWpdb $db;
	/** @var array<string,mixed> */
	private array $before = array();

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'clm_test_now', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_user_can_overrides', 'clm_test_user_meta', 'clm_test_uuid_counter', 'clm_test_actions' ) as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->db                               = new SqliteWpdb();
		$GLOBALS['wpdb']                        = $this->db;
		$GLOBALS['clm_test_uuid_counter']       = 1;
		$GLOBALS['clm_test_now']                = '2030-04-08 08:00:00';
		$GLOBALS['clm_test_current_user_id']    = self::MANAGER;
		$GLOBALS['clm_test_users']              = array(
			self::MANAGER => new WP_User( self::MANAGER ),
			// The Service Overseer, linked to Oscar.
			50            => new WP_User( 50, array( Capabilities::ROLE_SERVICE_OVERSEER ) ),
		);
		$GLOBALS['clm_test_user_can_overrides'] = array(
			self::MANAGER => array(
				Capabilities::MANAGE_SERVICE_SCHEDULE => true,
				Capabilities::MANAGE_GROUP_MEMBERS    => true,
			),
			50            => array( Capabilities::MANAGE_SERVICE_SCHEDULE => true ),
		);
		Notifications::reset_table_exists_cache();
		foreach ( array( 1 => 'North', 2 => 'South' ) as $id => $label ) {
			$this->db->insert(
				'wp_clm_groups',
				array(
					'id'         => $id,
					'public_id'  => 'g' . $id,
					'label'      => $label,
					'created_at' => '2030-01-01 00:00:00',
					'updated_at' => '2030-01-01 00:00:00',
				)
			);
			foreach ( array( self::MANAGER, 50 ) as $user_id ) {
				$this->db->insert(
					'wp_clm_overseer_groups',
					array(
						'user_id'    => $user_id,
						'group_id'   => $id,
						'created_at' => '2030-01-01 00:00:00',
					)
				);
			}
		}
		Access::refresh_user_group_cache( self::MANAGER );
		$this->person( self::HANNAH, 'Hannah', 'Mercer', 1 );
		$this->person( self::DANIEL, 'Daniel', 'Osei', 1 );
		$this->person( self::MIRIAM, 'Miriam', 'Khoury', 2 );
		$this->person( self::LUKE, 'Luke', 'Pending', 1, array( 'is_approved_public_witnessing' => 0 ) );
		$this->person( self::OSCAR, 'Oscar', 'Lind', 2, array( 'is_approved_public_witnessing' => 0 ) );
		$this->link( 50, self::OSCAR );
	}

	protected function tearDown(): void {
		foreach ( array( 'wpdb', 'clm_test_now', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_user_can_overrides', 'clm_test_user_meta', 'clm_test_uuid_counter', 'clm_test_actions' ) as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		Notifications::reset_table_exists_cache();
	}

	/** @param array<string,mixed> $columns */
	private function person( string $id, string $first, string $last, int $group, array $columns = array() ): void {
		$this->db->insert(
			'wp_clm_participants',
			$columns + array(
				'id'                            => $id,
				'group_id'                      => $group,
				'first_name'                    => $first,
				'last_name'                     => $last,
				'gender'                        => 'F',
				'is_approved_public_witnessing' => 1,
				'created_at'                    => '2030-01-01 00:00:00',
				'updated_at'                    => '2030-01-01 00:00:00',
			)
		);
	}

	private function link( int $user_id, string $participant_id ): void {
		$this->db->insert(
			'wp_clm_user_links',
			array(
				'id'             => 'link-' . $user_id,
				'wp_user_id'     => $user_id,
				'participant_id' => $participant_id,
				'created_at'     => '2030-01-01 00:00:00',
				'updated_at'     => '2030-01-01 00:00:00',
			)
		);
	}

	private function away( string $id, string $from, string $to, string $days = 'both' ): void {
		$group   = (int) $this->db->get_var( "SELECT group_id FROM wp_clm_participants WHERE id = '{$id}'" );
		$private = array(
			'notes'       => '',
			'awayPeriods' => array(
				array(
					'start' => $from,
					'end'   => $to,
					'days'  => $days,
					'note'  => '',
				),
			),
		);
		$this->db->update( 'wp_clm_participants', array( 'private_payload_encrypted' => Security::encrypt_json( $private, 'participant.private', $id, $group ) ), array( 'id' => $id ) );
	}

	private function location( string $name = 'Station', array $input = array() ): string {
		return Public_Witnessing::create_location( $input + array( 'name' => $name ) )['id'];
	}

	/**
	 * A weekly shift on Wednesdays from 09:30 to 11:00 for two.
	 *
	 * @param array<string,mixed> $input
	 */
	private function shift( string $location, array $input = array() ): string {
		$answer = Public_Witnessing::create_shift(
			$input + array(
				'locationId' => $location,
				'recurrence' => 'weekly',
				'weekday'    => 3,
				'startTime'  => '09:30',
				'endTime'    => '11:00',
				'capacity'   => 2,
				'groupId'    => null,
			)
		);
		self::assertTrue( $answer['saved'] );
		return $answer['id'];
	}

	/** @param array<string,mixed> $input */
	private function oneOff( string $location, string $date, array $input = array() ): string {
		return $this->shift( $location, $input + array( 'recurrence' => 'one_off', 'date' => $date ) );
	}

	/** @return array<string,mixed>|null */
	private function book( string $who, string $shift, string $date, array $input = array() ): ?array {
		$GLOBALS['clm_test_current_user_id'] = 0;
		try {
			return Public_Witnessing::book( $who, $shift, $input + array( 'date' => $date ) )['shift'];
		} finally {
			$GLOBALS['clm_test_current_user_id'] = self::MANAGER;
		}
	}

	/** @return array<string,mixed>|null */
	private function cancel( string $who, string $shift, string $date ): ?array {
		$GLOBALS['clm_test_current_user_id'] = 0;
		try {
			return Public_Witnessing::cancel( $who, $shift, array( 'date' => $date ) )['shift'];
		} finally {
			$GLOBALS['clm_test_current_user_id'] = self::MANAGER;
		}
	}

	private function assertRefused( string $code, int $status, callable $call ): Domain_Error {
		try {
			$call();
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code() );
			self::assertSame( $status, $error->status() );
			return $error;
		}
		self::fail( 'Expected a refusal with ' . $code . '.' );
	}

	/** @return list<string> Who is booked, as participant|date|start-end. */
	private function booked(): array {
		return array_map(
			static fn ( array $row ): string => $row['participant_id'] . '|' . $row['shift_date'] . '|' . $row['start_time'] . '-' . $row['end_time'],
			$this->db->get_results( 'SELECT * FROM wp_clm_public_witnessing_reservations ORDER BY shift_date, participant_id, start_time' )
		);
	}

	/** @return list<array{to:string,kind:string,title:string,body:string}> */
	private function notices(): array {
		return array_map(
			static function ( array $row ): array {
				$payload = Security::decrypt_json( $row['payload_encrypted'], Notifications::AEAD_PURPOSE, $row['id'], null );
				return array(
					'to'    => $row['recipient_participant_id'],
					'kind'  => $row['kind'],
					'title' => $payload['title'],
					'body'  => $payload['body'],
				);
			},
			$this->db->get_results( 'SELECT * FROM wp_clm_notifications ORDER BY rowid' )
		);
	}

	private function version( string $table, string $id ): int {
		return (int) $this->db->get_var( "SELECT row_version FROM wp_clm_public_witnessing_{$table} WHERE id = '{$id}'" );
	}

	/**
	 * Answer the question a change asks, and return its lines.
	 *
	 * @param callable(array<string,mixed>): array<string,mixed> $change
	 * @return list<string>
	 */
	private function confirm( callable $change ): array {
		$asked = $change( array() );
		self::assertFalse( $asked['saved'] );
		self::assertTrue( $change( array( 'questionToken' => $asked['question']['token'] ) )['saved'] );
		return $asked['question']['lines'];
	}

	/** @return array<string,mixed> */
	private function dateOf( string $shift, string $date ): array {
		foreach ( Public_Witnessing::bundle( $date, $date )['dates'] as $row ) {
			if ( $shift === $row['id'] ) {
				return $row;
			}
		}
		self::fail( 'The shift is not listed on ' . $date . '.' );
	}

	// ----- What a publisher sees. -----

	public function test_a_publisher_sees_four_weeks_of_shifts_with_free_places_and_names(): void {
		$shift = $this->shift( $this->location( 'Station', array( 'address' => '1 Rail Rd', 'notes' => 'Key at the kiosk' ) ), array( 'notes' => 'Bring the banner' ) );
		$this->book( self::DANIEL, $shift, '2030-04-10' );

		$bundle = Public_Witnessing::publisher_bundle( self::HANNAH );

		self::assertSame( '2030-04-08', $bundle['today'] );
		self::assertSame( '2030-05-06', $bundle['to'] );
		self::assertSame( array( '2030-04-10', '2030-04-17', '2030-04-24', '2030-05-01' ), array_column( $bundle['shifts'], 'date' ) );
		self::assertSame(
			array(
				'shiftId'         => $shift,
				'date'            => '2030-04-10',
				'startTime'       => '09:30',
				'endTime'         => '11:00',
				'locationName'    => 'Station',
				'locationAddress' => '1 Rail Rd',
				'locationNotes'   => 'Key at the kiosk',
				'shiftNotes'      => 'Bring the banner',
				'groupName'       => null,
				'freePlaces'      => 1,
				'booked'          => false,
				'names'           => array( 'Daniel Osei' ),
				'overlapsOwn'     => false,
				'away'            => false,
				'canBook'         => true,
				'canCancel'       => false,
				'lateToCancel'    => false,
			),
			$bundle['shifts'][0]
		);
		self::assertSame( array( array( 'Daniel Osei' ), array(), array(), array() ), array_column( $bundle['shifts'], 'names' ) );
		self::assertStringNotContainsString( self::DANIEL, (string) json_encode( $bundle ) );
	}

	public function test_names_are_the_others_on_a_shift_whether_or_not_the_publisher_is_booked(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::DANIEL, $shift, '2030-04-10' );

		self::assertSame( array( 'Daniel Osei' ), $this->book( self::HANNAH, $shift, '2030-04-10' )['names'] ?? null );
		self::assertSame( array( 'Daniel Osei' ), $this->cancel( self::HANNAH, $shift, '2030-04-10' )['names'] );
		self::assertSame( array(), $this->cancel( self::DANIEL, $shift, '2030-04-10' )['names'] );
	}

	public function test_a_shift_for_a_group_is_seen_and_booked_only_by_that_group(): void {
		$shift = $this->shift( $this->location(), array( 'groupId' => 2 ) );

		self::assertSame( array(), Public_Witnessing::publisher_bundle( self::HANNAH )['shifts'] );
		self::assertSame( 'South', Public_Witnessing::publisher_bundle( self::MIRIAM )['shifts'][0]['groupName'] );
		$this->assertRefused( 'public_witnessing_group_only', 409, fn () => $this->book( self::HANNAH, $shift, '2030-04-10' ) );
	}

	public function test_someone_without_the_approval_sees_and_books_nothing(): void {
		$shift = $this->shift( $this->location() );
		foreach ( array( self::LUKE, 'p-nobody' ) as $who ) {
			self::assertFalse( Public_Witnessing::is_participant_approved( $who ) );
			$this->assertRefused( 'public_witnessing_not_approved', 403, static fn () => Public_Witnessing::publisher_bundle( $who ) );
			$this->assertRefused( 'public_witnessing_not_approved', 403, fn () => $this->book( $who, $shift, '2030-04-10' ) );
		}
		$this->db->update( 'wp_clm_participants', array( 'leave_date' => '2030-04-07' ), array( 'id' => self::HANNAH ) );
		self::assertFalse( Public_Witnessing::is_participant_approved( self::HANNAH ) );
	}

	public function test_the_service_overseer_approves_a_publisher_and_takes_it_back(): void {
		$GLOBALS['clm_test_current_user_id'] = 50;
		$shift  = $this->shift( $this->location() );
		$before = $this->db->get_row( "SELECT * FROM wp_clm_participants WHERE id = 'p-luke'" );
		self::assertSame( array( 'saved' => true ), Public_Witnessing::set_approval( self::LUKE, array( 'approved' => true ) ) );
		self::assertContains( 'Luke Pending', array_column( Public_Witnessing::bundle()['people'], 'name' ) );
		self::assertTrue( $this->book( self::LUKE, $shift, '2030-04-10' )['booked'] ?? null );
		$this->book( self::LUKE, $shift, '2030-04-17' );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$after = $this->db->get_row( "SELECT * FROM wp_clm_participants WHERE id = 'p-luke'" );
		self::assertEqualsCanonicalizing( array( 'is_approved_public_witnessing', 'updated_at' ), array_keys( array_diff_assoc( $after, $before ) ), 'Nothing else on the record changes.' );

		$lines = $this->confirm( static fn ( array $more ): array => Public_Witnessing::set_approval( self::LUKE, $more + array( 'approved' => false ) ) );
		self::assertSame( array( 'They are booked on 2 coming shifts. Their bookings will end, and they will be told.' ), $lines );
		self::assertFalse( Public_Witnessing::is_participant_approved( self::LUKE ) );
		self::assertSame( array( self::HANNAH . '|2030-04-10|09:30-11:00' ), $this->booked() );
		self::assertSame( array( self::LUKE ), array_unique( array_column( $this->notices(), 'to' ) ) );
		self::assertSame( array( 'saved' => true ), Public_Witnessing::set_approval( self::LUKE, array( 'approved' => false ) ), 'Twice changes nothing.' );
		$audit = $this->db->get_results( "SELECT * FROM wp_clm_audit_log WHERE action_name LIKE 'public_witnessing.approval.%' ORDER BY rowid" );
		self::assertSame( array( 'public_witnessing.approval.give', 'public_witnessing.approval.remove' ), array_column( $audit, 'action_name' ) );
		self::assertSame( array( self::LUKE, self::LUKE ), array_column( $audit, 'object_id' ) );

		// Taking it back asks also when nothing is booked.
		Public_Witnessing::set_approval( self::OSCAR, array( 'approved' => true ) );
		self::assertSame( array( 'Nothing is booked for them.' ), Public_Witnessing::set_approval( self::OSCAR, array( 'approved' => false ) )['question']['lines'] );
	}

	public function test_only_a_manager_approves_and_only_someone_in_the_congregation(): void {
		$approve = static fn ( string $id ): Closure => static fn () => Public_Witnessing::set_approval( $id, array( 'approved' => true ) );
		$this->db->update( 'wp_clm_participants', array( 'leave_date' => '2030-04-07' ), array( 'id' => self::LUKE ) );
		$this->assertRefused( 'public_witnessing_left', 409, $approve( self::LUKE ) );
		$this->db->update( 'wp_clm_participants', array( 'active' => 0 ), array( 'id' => self::OSCAR ) );
		$this->assertRefused( 'public_witnessing_left', 409, $approve( self::OSCAR ) );
		$this->assertRefused( 'not_found', 404, $approve( 'p-nobody' ) );
		$GLOBALS['clm_test_user_can_overrides'][ self::MANAGER ][ Capabilities::MANAGE_SERVICE_SCHEDULE ] = false;
		$this->db->update( 'wp_clm_participants', array( 'leave_date' => null ), array( 'id' => self::LUKE ) );
		$this->assertRefused( 'forbidden', 403, $approve( self::LUKE ) );
		self::assertSame( '0', (string) $this->db->get_var( "SELECT is_approved_public_witnessing FROM wp_clm_participants WHERE id = 'p-luke'" ) );
	}

	public function test_notes_are_encrypted_and_bound_to_their_row(): void {
		$location = $this->location( 'Station', array( 'notes' => 'Key at the kiosk' ) );
		$this->shift( $location, array( 'notes' => 'Bring the banner' ) );
		foreach ( array( 'locations' => 'Key at the kiosk', 'shifts' => 'Bring the banner' ) as $table => $words ) {
			$stored = $this->db->get_var( "SELECT notes_encrypted FROM wp_clm_public_witnessing_{$table}" );
			self::assertIsString( $stored );
			self::assertStringNotContainsString( $words, $stored );
		}
		$other = $this->location( 'Market' );
		$this->db->update( 'wp_clm_public_witnessing_locations', array( 'notes_encrypted' => $this->db->get_var( "SELECT notes_encrypted FROM wp_clm_public_witnessing_locations WHERE id = '{$location}'" ) ), array( 'id' => $other ) );
		self::assertSame( array( 'Market' => null, 'Station' => 'Key at the kiosk' ), array_column( Public_Witnessing::bundle()['locations'], 'notes', 'name' ) );
	}

	// ----- Booking. -----

	public function test_the_last_place_goes_once_and_booking_again_changes_nothing(): void {
		$shift = $this->shift( $this->location(), array( 'capacity' => 1 ) );
		self::assertSame( 0, $this->book( self::HANNAH, $shift, '2030-04-10' )['freePlaces'] ?? null );
		self::assertTrue( $this->book( self::HANNAH, $shift, '2030-04-10' )['booked'] ?? null );
		$this->assertRefused( 'public_witnessing_full', 409, fn () => $this->book( self::DANIEL, $shift, '2030-04-10' ) );
		self::assertSame( array( self::HANNAH . '|2030-04-10|09:30-11:00' ), $this->booked() );
		self::assertSame( array(), $this->notices(), 'Nobody is told about what they booked themselves.' );
	}

	public function test_two_shifts_that_overlap_are_refused_and_two_that_touch_are_not(): void {
		$first   = $this->shift( $this->location() );
		$overlap = $this->shift( $this->location( 'Market' ), array( 'startTime' => '10:30', 'endTime' => '12:00' ) );
		$touch   = $this->shift( $this->location( 'Park' ), array( 'startTime' => '11:00', 'endTime' => '12:00' ) );
		$this->book( self::HANNAH, $first, '2030-04-10' );

		$this->assertRefused( 'public_witnessing_overlap', 409, fn () => $this->book( self::HANNAH, $overlap, '2030-04-10' ) );
		$seen = array_column( array_filter( Public_Witnessing::publisher_bundle( self::HANNAH )['shifts'], static fn ( array $row ): bool => '2030-04-10' === $row['date'] ), null, 'shiftId' );
		self::assertSame( array( true, false ), array( $seen[ $overlap ]['overlapsOwn'], $seen[ $overlap ]['canBook'] ) );
		self::assertTrue( $this->book( self::HANNAH, $touch, '2030-04-10' )['booked'] ?? null );
		self::assertTrue( $this->book( self::HANNAH, $overlap, '2030-04-17' )['booked'] ?? null );
	}

	public function test_a_booking_in_the_group_someone_left_does_not_stand_in_the_way(): void {
		$old = $this->shift( $this->location(), array( 'groupId' => 1 ) );
		$new = $this->shift( $this->location( 'Market' ), array( 'groupId' => 2, 'startTime' => '10:00', 'endTime' => '11:30' ) );
		$any = $this->shift( $this->location( 'Park' ), array( 'startTime' => '12:00', 'endTime' => '13:00' ) );
		$this->book( self::HANNAH, $old, '2030-04-10' );
		$this->book( self::HANNAH, $old, '2030-04-17' );
		// Moved to the other group, and the clean-up has not run yet.
		$this->db->update( 'wp_clm_participants', array( 'group_id' => 2 ), array( 'id' => self::HANNAH ) );
		self::assertTrue( $this->book( self::HANNAH, $new, '2030-04-10' )['booked'] ?? null );
		self::assertSame( array( self::HANNAH . '|2030-04-10|10:00-11:30', self::HANNAH . '|2030-04-17|09:30-11:00' ), $this->booked() );
		self::assertCount( 1, $this->notices(), 'She is told that the old one ended.' );

		// Nor does it end another booking when that shift moves to its time.
		$this->book( self::HANNAH, $any, '2030-04-17' );
		$lines = $this->confirm( static fn ( array $more ): array => Public_Witnessing::update_shift( $any, $more + array( 'rowVersion' => 1, 'startTime' => '09:00', 'endTime' => '10:30' ) ) );
		self::assertSame( array( '1 person is booked on this shift from now on. They keep their bookings and will be told the new time.' ), $lines );
		self::assertContains( self::HANNAH . '|2030-04-17|09:00-10:30', $this->booked() );
	}

	public function test_a_shift_can_be_booked_until_it_starts_and_up_to_four_weeks_ahead(): void {
		$shift = $this->shift( $this->location(), array( 'weekday' => 1 ) );

		self::assertTrue( $this->book( self::HANNAH, $shift, '2030-04-08' )['booked'] ?? null );
		self::assertTrue( $this->book( self::HANNAH, $shift, '2030-05-06' )['booked'] ?? null );
		$this->assertRefused( 'public_witnessing_too_early', 409, fn () => $this->book( self::HANNAH, $shift, '2030-05-13' ) );
		$this->assertRefused( 'public_witnessing_started', 409, fn () => $this->book( self::HANNAH, $shift, '2030-04-01' ) );
		$this->assertRefused( 'public_witnessing_unavailable', 409, fn () => $this->book( self::HANNAH, $shift, '2030-04-09' ) );
		$GLOBALS['clm_test_now'] = '2030-04-08 09:30:00';
		$this->assertRefused( 'public_witnessing_started', 409, fn () => $this->book( self::DANIEL, $shift, '2030-04-08' ) );
		self::assertFalse( Public_Witnessing::publisher_bundle( self::DANIEL )['shifts'][0]['canBook'] );
		$GLOBALS['clm_test_now'] = '2030-04-08 11:00:00';
		self::assertSame( '2030-04-15', Public_Witnessing::publisher_bundle( self::DANIEL )['shifts'][0]['date'], 'A shift that is over is not listed.' );
	}

	public function test_booking_during_ones_own_away_dates_asks_first(): void {
		$shift = $this->shift( $this->location() );
		$this->away( self::HANNAH, '2030-04-09', '2030-04-11' );

		self::assertSame( array( true, false, false, false ), array_column( Public_Witnessing::publisher_bundle( self::HANNAH )['shifts'], 'away' ) );
		$this->assertRefused( 'public_witnessing_away', 409, fn () => $this->book( self::HANNAH, $shift, '2030-04-10' ) );
		self::assertSame( array(), $this->booked() );
		self::assertTrue( $this->book( self::HANNAH, $shift, '2030-04-10', array( 'awayConfirmed' => true ) )['booked'] ?? null );
	}

	public function test_away_dates_added_after_booking_keep_the_booking_and_show_the_clash(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$this->away( self::HANNAH, '2030-04-09', '2030-04-11' );

		self::assertTrue( Public_Witnessing::own_shifts( self::HANNAH, '2030-04-08' )[0]['away'] );
		self::assertSame( array( array( 'participantId' => self::HANNAH, 'name' => 'Hannah Mercer', 'away' => true ) ), $this->dateOf( $shift, '2030-04-10' )['people'] );
		self::assertSame( 0, Public_Witnessing::end_unentitled() );
	}

	// ----- Cancelling. -----

	public function test_a_publisher_cancels_until_the_shift_starts_and_twice_is_harmless(): void {
		$shift = $this->shift( $this->location(), array( 'weekday' => 1 ) );
		$this->book( self::HANNAH, $shift, '2030-04-08' );
		$this->book( self::HANNAH, $shift, '2030-04-15' );

		$after = $this->cancel( self::HANNAH, $shift, '2030-04-15' );
		self::assertSame( array( false, 2, true ), array( $after['booked'] ?? null, $after['freePlaces'] ?? null, $after['canBook'] ?? null ) );
		self::assertFalse( $this->cancel( self::HANNAH, $shift, '2030-04-15' )['booked'] ?? null );
		$GLOBALS['clm_test_now'] = '2030-04-08 09:30:00';
		$this->assertRefused( 'public_witnessing_started', 409, fn () => $this->cancel( self::HANNAH, $shift, '2030-04-08' ) );
		self::assertCount( 1, $this->booked() );
	}

	public function test_a_late_cancellation_tells_the_service_overseer(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$this->book( self::HANNAH, $shift, '2030-04-17' );

		$this->cancel( self::HANNAH, $shift, '2030-04-17' );
		self::assertSame( array(), $this->notices(), 'Nine days ahead is not short notice.' );
		$GLOBALS['clm_test_now'] = '2030-04-08 09:30:00';
		self::assertFalse( Public_Witnessing::publisher_bundle( self::HANNAH )['shifts'][0]['lateToCancel'], 'Exactly 48 hours is not short notice.' );
		$GLOBALS['clm_test_now'] = '2030-04-08 09:31:00';
		self::assertTrue( Public_Witnessing::publisher_bundle( self::HANNAH )['shifts'][0]['lateToCancel'] );
		$this->cancel( self::HANNAH, $shift, '2030-04-10' );

		self::assertSame(
			array(
				array(
					'to'    => self::OSCAR,
					'kind'  => 'public_witnessing_late_cancel',
					'title' => 'Public witnessing place free',
					'body'  => 'Hannah Mercer can’t come to public witnessing at Station on Wed 10 Apr 2030, 09:30–11:00. Their place is free again.',
				),
			),
			$this->notices()
		);
	}

	public function test_a_service_overseer_who_cancels_late_is_not_told_about_themselves(): void {
		$this->db->update( 'wp_clm_participants', array( 'is_approved_public_witnessing' => 1 ), array( 'id' => self::OSCAR ) );
		$shift = $this->shift( $this->location(), array( 'weekday' => 1 ) );
		$this->book( self::OSCAR, $shift, '2030-04-08' );
		$this->cancel( self::OSCAR, $shift, '2030-04-08' );
		self::assertSame( array(), $this->notices() );
	}

	public function test_a_shift_booked_further_ahead_by_a_manager_is_seen_and_cancelled_by_its_publisher(): void {
		$shift = $this->shift( $this->location() );
		Public_Witnessing::assign( $shift, array( 'date' => '2030-06-05', 'participantId' => self::HANNAH ) );

		$seen = array_values( array_filter( Public_Witnessing::publisher_bundle( self::HANNAH )['shifts'], static fn ( array $row ): bool => $row['date'] > '2030-05-06' ) );
		self::assertSame( array( '2030-06-05' ), array_column( $seen, 'date' ) );
		self::assertTrue( $seen[0]['canCancel'] );
		self::assertSame( '2030-06-05', Public_Witnessing::own_shifts( self::HANNAH, '2030-04-08' )[0]['date'] );
		self::assertNull( $this->cancel( self::HANNAH, $shift, '2030-06-05' ), 'It is too far ahead to see once it is not theirs.' );
		self::assertSame( array(), $this->booked() );
	}

	// ----- Managers book and remove people. -----

	public function test_a_manager_books_and_removes_people_who_are_told(): void {
		$shift = $this->shift( $this->location() );
		Public_Witnessing::assign( $shift, array( 'date' => '2030-04-10', 'participantId' => self::HANNAH ) );
		Public_Witnessing::remove( $shift, array( 'date' => '2030-04-10', 'participantId' => self::HANNAH ) );

		self::assertSame(
			array(
				array( 'to' => self::HANNAH, 'kind' => 'public_witnessing_assigned', 'title' => 'Public witnessing shift', 'body' => 'You are booked for public witnessing at Station on Wed 10 Apr 2030, 09:30–11:00.' ),
				array( 'to' => self::HANNAH, 'kind' => 'public_witnessing_cancelled', 'title' => 'Public witnessing shift cancelled', 'body' => 'Your booking for public witnessing at Station on Wed 10 Apr 2030, 09:30–11:00, was cancelled.' ),
			),
			$this->notices()
		);
		foreach ( Notifications::KINDS as $kind ) {
			self::assertLessThanOrEqual( 32, strlen( $kind ) );
		}
	}

	public function test_a_manager_is_not_told_about_their_own_booking(): void {
		$this->link( self::MANAGER, self::DANIEL );
		$shift = $this->shift( $this->location() );
		Public_Witnessing::assign( $shift, array( 'date' => '2030-04-10', 'participantId' => self::DANIEL ) );
		self::assertSame( array(), $this->notices() );
	}

	public function test_a_manager_cannot_book_someone_away_unapproved_or_from_another_group(): void {
		$shift = $this->shift( $this->location(), array( 'groupId' => 1 ) );
		$this->away( self::HANNAH, '2030-04-09', '2030-04-11' );
		$assign = static fn ( string $who, string $date = '2030-04-10' ): callable => static fn () => Public_Witnessing::assign( $shift, array( 'date' => $date, 'participantId' => $who ) );

		$this->assertRefused( 'participant_away', 409, $assign( self::HANNAH ) );
		$this->assertRefused( 'public_witnessing_person_not_approved', 409, $assign( self::LUKE ) );
		$this->assertRefused( 'public_witnessing_group_only', 409, $assign( self::MIRIAM ) );
		$this->assertRefused( 'public_witnessing_too_early', 409, $assign( self::DANIEL, '2030-07-10' ) );
		$this->db->update( 'wp_clm_participants', array( 'leave_date' => '2030-04-12' ), array( 'id' => self::DANIEL ) );
		$this->assertRefused( 'public_witnessing_left', 409, $assign( self::DANIEL, '2030-04-17' ) );
		self::assertSame( array( 'saved' => true ), $assign( self::DANIEL )() );
	}

	public function test_nobody_is_removed_from_a_shift_that_has_started(): void {
		$shift = $this->shift( $this->location(), array( 'weekday' => 1 ) );
		$this->book( self::HANNAH, $shift, '2030-04-08' );
		$GLOBALS['clm_test_now'] = '2030-04-08 10:00:00';
		$this->assertRefused( 'public_witnessing_started', 409, static fn () => Public_Witnessing::remove( $shift, array( 'date' => '2030-04-08', 'participantId' => self::HANNAH ) ) );
	}

	/** @return array<string,array{0:callable}> */
	public static function managerCalls(): array {
		return array(
			'read'            => array( static fn () => Public_Witnessing::bundle() ),
			'add a location'  => array( static fn () => Public_Witnessing::create_location( array( 'name' => 'A' ) ) ),
			'edit a location' => array( static fn () => Public_Witnessing::update_location( 'a', array( 'rowVersion' => 1 ) ) ),
			'edit a shift'    => array( static fn () => Public_Witnessing::update_shift( 'a', array( 'rowVersion' => 1 ) ) ),
			'cancel a date'   => array( static fn () => Public_Witnessing::set_date_cancelled( 'a', array( 'date' => '2030-04-10', 'cancelled' => true, 'rowVersion' => 1 ) ) ),
			'book someone'    => array( static fn () => Public_Witnessing::assign( 'a', array( 'date' => '2030-04-10', 'participantId' => 'p' ) ) ),
			'remove someone'  => array( static fn () => Public_Witnessing::remove( 'a', array( 'date' => '2030-04-10', 'participantId' => 'p' ) ) ),
		);
	}

	#[DataProvider( 'managerCalls' )]
	public function test_managing_needs_the_service_schedule_permission( callable $call ): void {
		$GLOBALS['clm_test_user_can_overrides'][ self::MANAGER ] = array( Capabilities::MANAGE_FIELD_SERVICE => true );
		try {
			$call();
			self::fail( 'Expected a refusal.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
	}

	// ----- Changing shifts. -----

	public function test_moving_the_time_asks_then_moves_the_bookings_and_tells_the_people(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$this->book( self::HANNAH, $shift, '2030-04-17' );
		$this->book( self::DANIEL, $shift, '2030-04-10' );
		$move = static fn ( array $more ): array => Public_Witnessing::update_shift( $shift, $more + array( 'rowVersion' => 1, 'startTime' => '10:00', 'endTime' => '11:30' ) );

		$asked = $move( array() );
		self::assertFalse( $asked['saved'] );
		self::assertSame( array( '2 people are booked on this shift from now on (3 bookings). They keep their bookings and will be told the new time.' ), $asked['question']['lines'] );
		self::assertSame( '09:30', $this->dateOf( $shift, '2030-04-10' )['startTime'], 'Nothing changes before the answer.' );
		self::assertSame( array(), $this->notices() );

		// Someone books meanwhile: the answer was to another question.
		$this->book( self::MIRIAM, $shift, '2030-04-24' );
		$again = $move( array( 'questionToken' => $asked['question']['token'] ) );
		self::assertFalse( $again['saved'] );
		self::assertStringStartsWith( '3 people are booked', $again['question']['lines'][0] );
		self::assertTrue( $move( array( 'questionToken' => $again['question']['token'] ) )['saved'] );

		self::assertSame(
			array( self::DANIEL . '|2030-04-10|10:00-11:30', self::HANNAH . '|2030-04-10|10:00-11:30', self::HANNAH . '|2030-04-17|10:00-11:30', self::MIRIAM . '|2030-04-24|10:00-11:30' ),
			$this->booked()
		);
		$bodies = array_column( $this->notices(), 'body', 'to' );
		self::assertSame( 'Your public witnessing at Station on Wed 10 Apr 2030 and Wed 17 Apr 2030 is now 10:00–11:30 instead of 09:30–11:00.', $bodies[ self::HANNAH ] );
		self::assertCount( 3, $this->notices(), 'One notice for each person, however many dates.' );
	}

	public function test_a_new_time_that_overlaps_another_booking_ends_it_and_names_the_person(): void {
		$shift = $this->shift( $this->location() );
		$other = $this->shift( $this->location( 'Market' ), array( 'startTime' => '12:00', 'endTime' => '13:00' ) );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$this->book( self::HANNAH, $other, '2030-04-10' );
		$this->book( self::DANIEL, $shift, '2030-04-10' );

		$lines = $this->confirm( static fn ( array $more ): array => Public_Witnessing::update_shift( $shift, $more + array( 'rowVersion' => 1, 'startTime' => '11:30', 'endTime' => '12:30' ) ) );

		self::assertSame(
			array(
				'Already on another shift at the new time: Hannah Mercer. Those bookings here will end, and they will be told.',
				'1 person is booked on this shift from now on. They keep their bookings and will be told the new time.',
			),
			$lines
		);
		self::assertSame( array( self::DANIEL . '|2030-04-10|11:30-12:30', self::HANNAH . '|2030-04-10|12:00-13:00' ), $this->booked() );
		self::assertSame( array( self::DANIEL => 'public_witnessing_changed', self::HANNAH => 'public_witnessing_cancelled' ), array_reverse( array_column( $this->notices(), 'kind', 'to' ) ) );
	}

	public function test_places_cannot_go_below_the_number_booked(): void {
		$shift = $this->shift( $this->location(), array( 'capacity' => 3 ) );
		foreach ( array( self::HANNAH, self::DANIEL ) as $who ) {
			$this->book( $who, $shift, '2030-04-10' );
		}
		$error = $this->assertRefused( 'public_witnessing_places_booked', 409, static fn () => Public_Witnessing::update_shift( $shift, array( 'rowVersion' => 1, 'capacity' => 1 ) ) );
		self::assertStringContainsString( '2 people are booked on Wed 10 Apr 2030', $error->getMessage() );
		self::assertTrue( Public_Witnessing::update_shift( $shift, array( 'rowVersion' => 1, 'capacity' => 2 ) )['saved'] );
		self::assertSame( 2, $this->version( 'shifts', $shift ) );
	}

	public function test_a_new_group_ends_the_bookings_of_people_outside_it(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$this->book( self::MIRIAM, $shift, '2030-04-10' );

		$lines = $this->confirm( static fn ( array $more ): array => Public_Witnessing::update_shift( $shift, $more + array( 'rowVersion' => 1, 'groupId' => 1 ) ) );

		self::assertSame( array( 'Not in that group: Miriam Khoury. Their bookings here will end, and they will be told.' ), $lines );
		self::assertSame( array( self::HANNAH . '|2030-04-10|09:30-11:00' ), $this->booked() );
	}

	public function test_only_an_existing_active_group_can_be_chosen(): void {
		$location = $this->location();
		$this->db->update( 'wp_clm_groups', array( 'active' => 0 ), array( 'id' => 2 ) );
		foreach ( array( 9999, 70000, 2, 0, '1' ) as $group ) {
			$this->assertRefused( 'invalid_group', 400, fn () => $this->shift( $location, array( 'groupId' => $group ) ) );
		}
	}

	/** @return array<string,array{0:array<string,mixed>,1:string}> */
	public static function badShifts(): array {
		return array(
			'a decimal number of places' => array( array( 'capacity' => 2.9 ), 'invalid_capacity' ),
			'places as text'             => array( array( 'capacity' => '2' ), 'invalid_capacity' ),
			'no places'                  => array( array( 'capacity' => 0 ), 'invalid_capacity' ),
			'too many places'            => array( array( 'capacity' => 21 ), 'invalid_capacity' ),
			'an unreadable time'         => array( array( 'startTime' => '9:30' ), 'invalid_time' ),
			'an end before the start'    => array( array( 'endTime' => '09:00' ), 'invalid_time_range' ),
			'an eighth weekday'          => array( array( 'weekday' => 8 ), 'invalid_weekday' ),
			'a one-off without a date'   => array( array( 'recurrence' => 'one_off' ), 'invalid_date' ),
			'a one-off in the past'      => array( array( 'recurrence' => 'one_off', 'date' => '2030-04-07' ), 'public_witnessing_started' ),
			'a one-off earlier today'    => array( array( 'recurrence' => 'one_off', 'date' => '2030-04-08', 'startTime' => '07:00' ), 'public_witnessing_started' ),
		);
	}

	/** @param array<string,mixed> $input */
	#[DataProvider( 'badShifts' )]
	public function test_a_shift_that_makes_no_sense_is_refused( array $input, string $code ): void {
		$location = $this->location();
		try {
			$this->shift( $location, $input );
			self::fail( 'Expected a refusal.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code() );
		}
		self::assertSame( array(), Public_Witnessing::bundle()['weeklyShifts'] );
	}

	public function test_ending_a_weekly_shift_asks_and_ends_the_bookings_from_now_on(): void {
		$shift = $this->shift( $this->location(), array( 'weekday' => 1 ) );
		$this->book( self::HANNAH, $shift, '2030-04-08' );
		$this->book( self::HANNAH, $shift, '2030-04-15' );
		$GLOBALS['clm_test_now'] = '2030-04-08 10:00:00';

		$lines = $this->confirm( static fn ( array $more ): array => Public_Witnessing::update_shift( $shift, $more + array( 'rowVersion' => 1, 'ended' => true ) ) );

		self::assertSame( array( '1 person is booked on this shift from now on. The booking will end, and they will be told.' ), $lines );
		self::assertSame( array( self::HANNAH . '|2030-04-08|09:30-11:00' ), $this->booked(), 'The shift under way stays.' );
		self::assertSame( array(), Public_Witnessing::bundle()['weeklyShifts'] );
		self::assertSame( array( '2030-04-08' ), array_column( Public_Witnessing::bundle()['dates'], 'date' ) );
		$this->assertRefused( 'public_witnessing_unavailable', 409, fn () => $this->book( self::DANIEL, $shift, '2030-04-15' ) );
		$this->assertRefused( 'not_found', 404, static fn () => Public_Witnessing::update_shift( $shift, array( 'rowVersion' => 2, 'capacity' => 5 ) ) );
	}

	public function test_a_cancelled_date_can_come_back_without_its_bookings(): void {
		$location = $this->location();
		$weekly   = $this->shift( $location );
		$one_off  = $this->oneOff( $location, '2030-04-12' );
		foreach ( array( $weekly => '2030-04-10', $one_off => '2030-04-12' ) as $shift => $date ) {
			$this->book( self::HANNAH, $shift, $date );
			$lines = $this->confirm( static fn ( array $more ): array => Public_Witnessing::set_date_cancelled( $shift, $more + array( 'rowVersion' => 1, 'date' => $date, 'cancelled' => true ) ) );
			self::assertSame( sprintf( '1 person is booked on %s Apr 2030. The booking will end, and they will be told.', '2030-04-10' === $date ? 'Wed 10' : 'Fri 12' ), $lines[0] );
			self::assertTrue( $this->dateOf( $shift, $date )['cancelled'] );
			$this->assertRefused( 'public_witnessing_unavailable', 409, fn () => $this->book( self::HANNAH, $shift, $date ) );
			self::assertNotContains( $date, array_column( Public_Witnessing::publisher_bundle( self::HANNAH )['shifts'], 'date' ) );
			self::assertTrue( Public_Witnessing::set_date_cancelled( $shift, array( 'rowVersion' => $this->version( 'shifts', $shift ), 'date' => $date, 'cancelled' => false ) )['saved'] );
			self::assertSame( array( false, array() ), array( $this->dateOf( $shift, $date )['cancelled'], $this->dateOf( $shift, $date )['people'] ) );
		}
		self::assertSame( array(), $this->booked() );
		$this->assertRefused( 'public_witnessing_unavailable', 409, static fn () => Public_Witnessing::set_date_cancelled( $weekly, array( 'rowVersion' => 1, 'date' => '2030-04-11', 'cancelled' => true ) ) );
	}

	public function test_archiving_a_location_asks_and_ends_the_bookings_there(): void {
		$location = $this->location();
		$shift    = $this->shift( $location );
		$this->book( self::HANNAH, $shift, '2030-04-10' );

		$lines = $this->confirm( static fn ( array $more ): array => Public_Witnessing::update_location( $location, $more + array( 'rowVersion' => 1, 'active' => false ) ) );

		self::assertSame( array( '1 person is booked at this location from now on. The booking will end, and they will be told.' ), $lines );
		self::assertSame( array( 'public_witnessing_cancelled' ), array_column( $this->notices(), 'kind' ) );
		self::assertSame( array(), Public_Witnessing::publisher_bundle( self::HANNAH )['shifts'] );
		self::assertNull( $this->cancel( self::HANNAH, $shift, '2030-04-10' ), 'Cancelling what is already gone is no error.' );
		$this->assertRefused( 'location_archived', 409, fn () => $this->shift( $location ) );
		self::assertTrue( Public_Witnessing::update_location( $location, array( 'rowVersion' => 2, 'active' => true ) )['saved'] );
		self::assertCount( 4, Public_Witnessing::publisher_bundle( self::HANNAH )['shifts'] );
	}

	public function test_a_change_made_on_an_old_page_is_refused(): void {
		$location = $this->location();
		$shift    = $this->shift( $location );
		self::assertTrue( Public_Witnessing::update_location( $location, array( 'rowVersion' => 1, 'name' => 'Station Square' ) )['saved'] );
		$this->assertRefused( 'stale_row', 409, static fn () => Public_Witnessing::update_location( $location, array( 'rowVersion' => 1, 'name' => 'Old' ) ) );
		self::assertTrue( Public_Witnessing::update_shift( $shift, array( 'rowVersion' => 1, 'capacity' => 4 ) )['saved'] );
		$this->assertRefused( 'stale_row', 409, static fn () => Public_Witnessing::update_shift( $shift, array( 'rowVersion' => 1, 'capacity' => 3 ) ) );
		$this->assertRefused( 'stale_row', 409, static fn () => Public_Witnessing::set_date_cancelled( $shift, array( 'rowVersion' => 1, 'date' => '2030-04-10', 'cancelled' => true ) ) );
	}

	public function test_a_time_change_waits_until_todays_shift_is_over(): void {
		$shift = $this->shift( $this->location(), array( 'weekday' => 1 ) );
		$this->book( self::HANNAH, $shift, '2030-04-08' );
		$this->assertRefused( 'public_witnessing_started', 409, static fn () => Public_Witnessing::update_shift( $shift, array( 'rowVersion' => 1, 'startTime' => '07:00' ) ) );
		$GLOBALS['clm_test_now'] = '2030-04-08 10:00:00';
		$this->assertRefused( 'public_witnessing_started', 409, static fn () => Public_Witnessing::update_shift( $shift, array( 'rowVersion' => 1, 'startTime' => '10:30' ) ) );
	}

	// ----- Past dates. -----

	public function test_past_dates_show_only_who_was_booked_with_the_times_they_had(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$GLOBALS['clm_test_now'] = '2030-04-18 08:00:00';
		Public_Witnessing::update_shift( $shift, array( 'rowVersion' => 1, 'startTime' => '14:00', 'endTime' => '15:00' ) );
		$this->confirm( static fn ( array $more ): array => Public_Witnessing::update_shift( $shift, $more + array( 'rowVersion' => 2, 'ended' => true ) ) );

		$past = Public_Witnessing::bundle( '2030-04-01', '2030-04-17' )['dates'];

		self::assertSame( array( '2030-04-10' ), array_column( $past, 'date' ), 'Nobody was booked on the 17th.' );
		self::assertSame( array( '09:30', '11:00', true ), array( $past[0]['startTime'], $past[0]['endTime'], $past[0]['started'] ) );
		self::assertSame( array( 'Hannah Mercer' ), array_column( $past[0]['people'], 'name' ) );
		$this->db->update( 'wp_clm_participants', array( 'is_approved_public_witnessing' => 0 ), array( 'id' => self::HANNAH ) );
		self::assertSame( 0, Public_Witnessing::end_unentitled() );
		self::assertCount( 1, Public_Witnessing::bundle( '2030-04-01', '2030-04-17' )['dates'][0]['people'] );
	}

	public function test_bookings_are_deleted_twelve_months_after_the_shift(): void {
		$location = $this->location();
		$weekly   = $this->shift( $location );
		$one_off  = $this->oneOff( $location, '2030-04-12' );
		$this->book( self::HANNAH, $weekly, '2030-04-10' );
		$this->book( self::HANNAH, $weekly, '2030-04-17' );
		$this->book( self::HANNAH, $one_off, '2030-04-12' );
		$this->confirm( static fn ( array $more ): array => Public_Witnessing::set_date_cancelled( $weekly, $more + array( 'rowVersion' => 1, 'date' => '2030-04-24', 'cancelled' => true ) ) );
		$GLOBALS['clm_test_now'] = '2030-04-20 08:00:00';
		$this->confirm( static fn ( array $more ): array => Public_Witnessing::update_shift( $weekly, $more + array( 'rowVersion' => 1, 'ended' => true ) ) );

		$GLOBALS['clm_test_now'] = '2031-04-10 03:00:00';
		self::assertSame( 0, Public_Witnessing::purge_retention() );
		$GLOBALS['clm_test_now'] = '2031-04-13 03:00:00';
		self::assertSame( 2, Public_Witnessing::purge_retention() );
		self::assertSame( array( self::HANNAH . '|2030-04-17|09:30-11:00' ), $this->booked() );
		$GLOBALS['clm_test_now'] = '2031-04-25 03:00:00';
		self::assertSame( 1, Public_Witnessing::purge_retention() );
		self::assertSame( array(), $this->db->get_results( 'SELECT id FROM wp_clm_public_witnessing_shifts' ), 'The ended shift, the one-off and the cancelled date went too.' );
	}

	// ----- People who lose the approval, leave or move. -----

	/** @return array<string,array{0:array<string,mixed>,1:list<string>}> Change, and the dates that stay. */
	public static function recordChanges(): array {
		return array(
			'approval removed'          => array( array( 'isApprovedPublicWitnessing' => false ), array() ),
			'moved to another group'    => array( array( 'groupId' => 2 ), array( '2030-04-12' ) ),
			'last day between two dates' => array( array( 'leaveDate' => '2030-04-15' ), array( '2030-04-10', '2030-04-12' ) ),
			'something else changed'    => array( array( 'rating' => 2 ), array( '2030-04-10', '2030-04-12', '2030-04-17' ) ),
		);
	}

	/**
	 * @param array<string,mixed> $input
	 * @param list<string>        $kept
	 */
	#[DataProvider( 'recordChanges' )]
	public function test_saving_a_publisher_ends_the_bookings_they_may_no_longer_have( array $input, array $kept ): void {
		$location = $this->location();
		$group    = $this->shift( $location, array( 'groupId' => 1 ) );
		$everyone = $this->oneOff( $location, '2030-04-12' );
		$this->book( self::HANNAH, $group, '2030-04-10' );
		$this->book( self::HANNAH, $everyone, '2030-04-12' );
		$this->book( self::HANNAH, $group, '2030-04-17' );
		$_SERVER['REQUEST_METHOD'] = 'PATCH';

		( new ReflectionMethod( Participants::class, 'update_row' ) )->invoke( null, self::HANNAH, $input );

		self::assertSame( $kept, array_values( array_map( static fn ( string $row ): string => explode( '|', $row )[1], $this->booked() ) ) );
		self::assertSame( 3 === count( $kept ) ? 0 : 1, count( array_unique( array_column( $this->notices(), 'to' ) ) ), 'They are told once something ended.' );
	}

	public function test_a_record_changed_in_another_way_frees_the_place_at_once_and_is_ended_hourly(): void {
		$shift = $this->shift( $this->location(), array( 'capacity' => 1 ) );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$this->db->update( 'wp_clm_participants', array( 'is_approved_public_witnessing' => 0 ), array( 'id' => self::HANNAH ) );

		self::assertSame( 1, Public_Witnessing::publisher_bundle( self::DANIEL )['shifts'][0]['freePlaces'] );
		self::assertSame( array(), Public_Witnessing::own_shifts( self::HANNAH, '2030-04-08' ) );
		self::assertTrue( $this->book( self::DANIEL, $shift, '2030-04-10' )['booked'] ?? null );
		self::assertSame( array( self::DANIEL . '|2030-04-10|09:30-11:00' ), $this->booked() );
		self::assertSame( array( self::HANNAH ), array_column( $this->notices(), 'to' ) );

		$this->db->update( 'wp_clm_participants', array( 'active' => 0 ), array( 'id' => self::DANIEL ) );
		self::assertSame( 1, Public_Witnessing::end_unentitled() );
		self::assertSame( array(), $this->booked() );
	}

	public function test_a_publisher_who_lost_the_approval_can_still_cancel(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$this->db->update( 'wp_clm_participants', array( 'is_approved_public_witnessing' => 0 ), array( 'id' => self::HANNAH ) );
		self::assertNull( $this->cancel( self::HANNAH, $shift, '2030-04-10' ) );
		self::assertSame( array(), $this->booked() );
	}

	public function test_combining_two_groups_moves_their_shifts(): void {
		$shift = $this->shift( $this->location(), array( 'groupId' => 1 ) );
		$moved = ( new ReflectionMethod( Groups::class, 'move_versioned_group_rows' ) )->invoke( null, 'public_witnessing_shifts', 1, 2, '2030-04-08 08:00:00' );
		self::assertSame( 1, $moved );
		self::assertSame( array( '2', '2' ), array_values( (array) $this->db->get_row( "SELECT group_id, row_version FROM wp_clm_public_witnessing_shifts WHERE id = '{$shift}'" ) ) );
		self::assertStringContainsString( "move_versioned_group_rows( 'public_witnessing_shifts'", (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Groups.php' ) );
	}

	public function test_deleting_a_participant_deletes_every_booking(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$this->book( self::DANIEL, $shift, '2030-04-10' );
		Public_Witnessing::delete_for_participant( self::HANNAH );
		self::assertSame( array( self::DANIEL . '|2030-04-10|09:30-11:00' ), $this->booked() );
	}

	// ----- Cart Witnessing under Field Service Meetings. -----

	public function test_a_shift_at_the_time_of_the_groups_cart_witnessing_asks_first(): void {
		$this->db->insert(
			'wp_clm_field_service_meeting_arrangements',
			array(
				'id'             => 'cart',
				'group_id'       => 1,
				'weekday'        => 3,
				'meeting_type'   => 'cart_witnessing',
				'start_time'     => '10:00',
				'location_label' => 'Market gate',
				'created_at'     => '2030-01-01 00:00:00',
				'updated_at'     => '2030-01-01 00:00:00',
			)
		);
		$location = $this->location();
		$create   = static fn ( array $more ): array => Public_Witnessing::create_shift(
			$more + array( 'locationId' => $location, 'recurrence' => 'weekly', 'weekday' => 3, 'startTime' => '09:30', 'endTime' => '11:00', 'capacity' => 2, 'groupId' => 1 )
		);

		self::assertSame( array( 'North already has Cart Witnessing at 10:00 on Wed 10 Apr 2030 (Market gate), under Field Service Meetings.' ), $this->confirm( $create ) );
		self::assertSame( 'Wed 10 Apr 2030, 10:00 (Market gate)', Public_Witnessing::bundle()['weeklyShifts'][0]['cartMeeting'] );
		self::assertTrue( $create( array( 'groupId' => null ) )['saved'], 'A shift for everyone has no group to clash with.' );
		self::assertTrue( $create( array( 'groupId' => 2 ) )['saved'] );
		self::assertTrue( $create( array( 'startTime' => '08:00', 'endTime' => '10:00' ) )['saved'], 'It ends as the meeting begins.' );
	}

	// ----- The Overview and reminders. -----

	public function test_the_overview_lists_own_shifts_until_they_are_over(): void {
		$shift = $this->shift( $this->location( 'Station', array( 'address' => '1 Rail Rd' ) ), array( 'weekday' => 1 ) );
		$this->book( self::HANNAH, $shift, '2030-04-08' );
		$this->book( self::HANNAH, $shift, '2030-04-15' );
		$GLOBALS['clm_test_now'] = '2030-04-08 10:59:00';
		self::assertSame(
			array( 'shiftId' => $shift, 'date' => '2030-04-08', 'startTime' => '09:30', 'endTime' => '11:00', 'locationName' => 'Station', 'locationAddress' => '1 Rail Rd', 'away' => false ),
			Public_Witnessing::own_shifts( self::HANNAH, '2030-04-08' )[0]
		);
		$GLOBALS['clm_test_now'] = '2030-04-08 11:00:00';
		self::assertSame( array( '2030-04-15' ), array_column( Public_Witnessing::own_shifts( self::HANNAH, '2030-04-08' ), 'date' ) );
	}

	public function test_the_push_reminder_reaches_people_with_a_shift_today_or_tomorrow(): void {
		$tomorrow = $this->shift( $this->location(), array( 'weekday' => 2 ) );
		$later    = $this->shift( $this->location( 'Market' ) );
		$this->book( self::HANNAH, $tomorrow, '2030-04-09' );
		$this->book( self::DANIEL, $later, '2030-04-10' );
		$people = ( new ReflectionMethod( \CLM\OverseerSuite\Web_Push::class, 'upcoming_assigned_participants' ) )->invoke( null, '2030-04-08', '2030-04-09' );
		self::assertSame( array( self::HANNAH => true ), $people );
	}

	// ----- The shared contract with the apps. -----

	/**
	 * What the apps are sent, as contracts/fixtures/mobile-public-witnessing-v1.json
	 * holds it: Hannah is booked on Wednesday with Daniel and away on the 17th.
	 *
	 * @return array<string,mixed>
	 */
	private function contract(): array {
		$station = $this->location( 'Station Square', array( 'address' => '1 Rail Road', 'notes' => 'The key is at the kiosk.' ) );
		$market  = $this->location( 'Market Hall' );
		$weekly  = $this->shift( $station, array( 'notes' => 'Bring the banner.' ) );
		$group   = $this->shift( $market, array( 'weekday' => 3, 'startTime' => '10:30', 'endTime' => '12:00', 'capacity' => 1, 'groupId' => 1 ) );
		$one_off = $this->oneOff( $market, '2030-04-12', array( 'startTime' => '14:00', 'endTime' => '16:00', 'capacity' => 1 ) );
		$this->away( self::HANNAH, '2030-04-16', '2030-04-18' );
		$this->book( self::DANIEL, $weekly, '2030-04-10' );
		$this->book( self::DANIEL, $one_off, '2030-04-12' );
		$booked = array( 'shift' => $this->book( self::HANNAH, $weekly, '2030-04-10' ) );
		$list   = Public_Witnessing::publisher_bundle( self::HANNAH );
		$own    = Public_Witnessing::own_shifts( self::HANNAH, '2030-04-08' );
		$errors = array();
		foreach (
			array(
				array( self::HANNAH, $group, '2030-04-10' ),
				array( self::MIRIAM, $one_off, '2030-04-12' ),
				array( self::HANNAH, $weekly, '2030-04-17' ),
				array( self::MIRIAM, $group, '2030-04-10' ),
				array( self::HANNAH, $weekly, '2030-04-11' ),
				array( self::HANNAH, $weekly, '2030-05-15' ),
				array( self::HANNAH, $weekly, '2030-04-03' ),
				array( self::LUKE, $weekly, '2030-04-10' ),
			) as $attempt
		) {
			try {
				$this->book( ...$attempt );
				self::fail( 'Expected a refusal.' );
			} catch ( Domain_Error $error ) {
				$errors[] = array(
					'status'  => $error->status(),
					'code'    => 'clm_' . $error->error_code(),
					'message' => $error->getMessage(),
				);
			}
		}
		$cancelled = array( 'shift' => $this->cancel( self::HANNAH, $weekly, '2030-04-10' ) );
		return array(
			'list'         => $list,
			'bookRequest'  => array( 'date' => '2030-04-10' ),
			'awayRequest'  => array( 'date' => '2030-04-17', 'awayConfirmed' => true ),
			'booked'       => $booked,
			'cancelled'    => $cancelled,
			'gone'         => array( 'shift' => null ),
			'witnessingShifts' => $own,
			'errors'       => $errors,
		);
	}

	/**
	 * What the WordPress page is sent, as tests/fixtures/public-witnessing-page.json holds it.
	 *
	 * @return array<string,mixed>
	 */
	private function page(): array {
		$station = $this->location( 'Station Square', array( 'address' => '1 Rail Road', 'notes' => 'The key is at the kiosk.' ) );
		$market  = $this->location( 'Market Hall' );
		$weekly  = $this->shift( $station, array( 'notes' => 'Bring the banner.' ) );
		$one_off = $this->oneOff( $market, '2030-04-12', array( 'startTime' => '14:00', 'endTime' => '16:00', 'capacity' => 1, 'groupId' => 1 ) );
		$this->book( self::HANNAH, $weekly, '2030-04-10' );
		$this->book( self::DANIEL, $one_off, '2030-04-12' );
		$this->away( self::HANNAH, '2030-04-10', '2030-04-10' );
		$cancel = static fn ( array $more ): array => Public_Witnessing::set_date_cancelled( $weekly, $more + array( 'rowVersion' => 1, 'date' => '2030-04-24', 'cancelled' => true ) );
		$this->confirm( $cancel );
		$archive = $this->location( 'Old Library' );
		$this->confirm( static fn ( array $more ): array => Public_Witnessing::update_location( $archive, $more + array( 'rowVersion' => 1, 'active' => false ) ) );
		return array(
			'bundle'   => Public_Witnessing::bundle(),
			'question' => Public_Witnessing::update_shift( $weekly, array( 'rowVersion' => $this->version( 'shifts', $weekly ), 'startTime' => '10:00' ) ),
		);
	}

	public function test_the_answers_to_the_page_equal_its_fixture(): void {
		self::assertSame( $this->page(), json_decode( (string) file_get_contents( __DIR__ . '/fixtures/public-witnessing-page.json' ), true, 32, JSON_THROW_ON_ERROR ) );
	}

	public function test_the_answers_to_the_apps_equal_the_shared_fixture(): void {
		$fixture = dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-public-witnessing-v1.json';
		self::assertSame( $this->contract(), json_decode( (string) file_get_contents( $fixture ), true, 32, JSON_THROW_ON_ERROR ) );
	}

	// ----- What the page gets, the audit and failures. -----

	public function test_the_page_lists_who_can_be_booked_and_the_groups(): void {
		$bundle = Public_Witnessing::bundle();
		self::assertSame( array( 'Miriam Khoury', 'Hannah Mercer', 'Daniel Osei' ), array_column( $bundle['people'], 'name' ) );
		self::assertSame( array( 'Oscar Lind', 'Luke Pending' ), array_column( $bundle['notApproved'], 'name' ) );
		self::assertSame( array( 'North', 'South' ), array_column( $bundle['groups'], 'label' ) );
		self::assertSame( array( '2030-04-08', '2030-05-06', '2030-07-07' ), array( $bundle['from'], $bundle['to'], $bundle['lastDate'] ) );
		$this->assertRefused( 'invalid_date_range', 400, static fn () => Public_Witnessing::bundle( '2030-04-08', '2030-07-08' ) );
		$this->assertRefused( 'invalid_date_range', 400, static fn () => Public_Witnessing::bundle( '2030-04-08', '2030-04-07' ) );
	}

	public function test_bundle_includes_in_range_away_dates_and_optional_leave_date(): void {
		$this->away( self::HANNAH, '2030-04-06', '2030-04-10', 'both' );
		$this->away( self::DANIEL, '2030-04-09', '2030-04-11', 'midweek' );
		$this->away( self::MIRIAM, '2030-05-10', '2030-05-12', 'both' );
		$this->db->update( 'wp_clm_participants', array( 'leave_date' => '2030-04-15' ), array( 'id' => self::DANIEL ) );

		$bundle = Public_Witnessing::bundle( '2030-04-08', '2030-04-20' );
		$by_id  = array_column( $bundle['people'], null, 'participantId' );

		self::assertSame( array( '2030-04-08', '2030-04-09', '2030-04-10' ), $by_id[ self::HANNAH ]['awayDates'] );
		self::assertArrayNotHasKey( 'leaveDate', $by_id[ self::HANNAH ] );
		self::assertSame( array(), $by_id[ self::DANIEL ]['awayDates'], 'Midweek-only away periods do not block public witnessing.' );
		self::assertSame( '2030-04-15', $by_id[ self::DANIEL ]['leaveDate'] );
		self::assertSame( array(), $by_id[ self::MIRIAM ]['awayDates'], 'Away dates outside the requested range are not exposed.' );
		self::assertArrayNotHasKey( 'leaveDate', $by_id[ self::MIRIAM ] );
		foreach ( $bundle['notApproved'] as $person ) {
			self::assertArrayNotHasKey( 'awayDates', $person );
			self::assertArrayNotHasKey( 'leaveDate', $person );
		}
	}

	public function test_bookings_are_audited_by_shift_date_and_person_without_names(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$row = $this->db->get_row( "SELECT * FROM wp_clm_audit_log WHERE action_name = 'public_witnessing.booking.create'" );
		self::assertSame( $shift, $row['object_id'] ?? null );
		self::assertSame( array( 'shiftDate' => '2030-04-10', 'witnessingParticipantId' => self::HANNAH ), json_decode( (string) ( $row['metadata'] ?? '' ), true ) );
		self::assertStringNotContainsString( 'Hannah', (string) json_encode( $this->db->get_results( 'SELECT * FROM wp_clm_audit_log' ) ) );
	}

	public function test_a_notice_that_fails_does_not_undo_the_booking(): void {
		$shift                  = $this->shift( $this->location() );
		$this->db->failWritesTo = 'notifications';
		self::assertTrue( Public_Witnessing::assign( $shift, array( 'date' => '2030-04-10', 'participantId' => self::HANNAH ) )['saved'] );
		self::assertCount( 1, $this->booked() );
	}

	public function test_a_change_that_fails_half_way_leaves_everything_as_it_was(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$move                   = static fn ( array $more ): array => Public_Witnessing::update_shift( $shift, $more + array( 'rowVersion' => 1, 'startTime' => '10:00' ) );
		$asked                  = $move( array() );
		$this->db->failWritesTo = 'reservations';
		try {
			$move( array( 'questionToken' => $asked['question']['token'] ) );
			self::fail( 'Expected the write to fail.' );
		} catch ( RuntimeException ) {
			$this->db->failWritesTo = '';
		}
		self::assertSame( 1, $this->version( 'shifts', $shift ) );
		self::assertSame( array( self::HANNAH . '|2030-04-10|09:30-11:00' ), $this->booked() );
		self::assertSame( array(), $this->notices() );
	}

	public function test_the_jobs_end_and_delete_bookings(): void {
		$shift = $this->shift( $this->location() );
		$this->book( self::HANNAH, $shift, '2030-04-10' );
		$jobs = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Jobs.php' );
		self::assertMatchesRegularExpression( "/'public_witnessing' .*?end_unentitled\\(\\).*?'web_push_reminders'/s", $jobs );
		self::assertStringContainsString( 'Public_Witnessing::purge_retention()', $jobs );
		self::assertTrue( method_exists( Jobs::class, 'run_daily' ) );
	}
}
