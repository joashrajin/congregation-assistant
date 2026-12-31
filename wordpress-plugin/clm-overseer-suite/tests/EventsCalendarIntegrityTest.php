<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Events;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Support_Roles;
use PHPUnit\Framework\TestCase;

final class EventsCalendarIntegrityWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var list<string> Dates with a public talk. */
	public array $talk_dates = array();
	/** @var list<array<string,mixed>> Public talks with their hospitality host. */
	public array $talks = array();
	/** @var list<array<string,mixed>> */
	public array $notifications = array();
	/** @var list<array<string,mixed>> */
	public array $events = array();
	/** @var list<array<string,mixed>> */
	public array $assigned_weeks = array();
	/** @var list<array<string,mixed>> */
	public array $support_rows = array();
	/** @var array<string,mixed> */
	public array $profile_settings = array();
	public int $locked_schedule_weeks = 0;
	public int $locked_support_weeks  = 0;
	public int $locked_events         = 0;
	/** @var list<string> */
	public array $lock_queries = array();
	/** @var list<mixed> */
	private array $prepared_args = array();

	public function reset_lock_metrics(): void {
		$this->locked_schedule_weeks = 0;
		$this->locked_support_weeks  = 0;
		$this->locked_events         = 0;
		$this->lock_queries          = array();
	}

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared_args = $args;
		return $query;
	}

	public function esc_like( string $text ): string {
		return $text;
	}

	public function query( string $query ): int {
		unset( $query );
		return 1;
	}

	public function get_var( string $query ): mixed {
		if ( 'SELECT DATABASE()' === $query ) {
			return 'events_calendar_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'SHOW TABLES LIKE' ) ) {
			return str_ends_with( (string) $this->prepared_args[0], 'notifications' ) ? $this->prepared_args[0] : null;
		}
		return null;
	}

	/** @return list<int|string> */
	public function get_col( string $query ): array {
		unset( $query );
		return array( 1 );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		if ( str_contains( $query, 'AS hospitality_host_participant_id' ) ) {
			$ids = array_slice( $this->prepared_args, 2 );
			return array_values( array_filter( $this->talks, static fn( array $talk ): bool => 'cancelled' !== $talk['status'] && in_array( $talk['id'], $ids, true ) ) );
		}
		if ( str_contains( $query, 'date > %s AND date BETWEEN' ) ) {
			list( , $today, $from, $to ) = $this->prepared_args;
			return array_values( array_filter( $this->talks, static fn( array $talk ): bool => 'cancelled' !== $talk['status'] && $talk['date'] > $today && $talk['date'] >= $from && $talk['date'] <= $to ) );
		}
		if ( str_contains( $query, 'SELECT id,date,kind,is_local FROM' ) ) {
			return array_map( static fn( string $date ): array => array( 'id' => 'talk-' . $date, 'date' => $date, 'kind' => 'talk', 'is_local' => 1 ), $this->talk_dates );
		}
		if ( str_contains( $query, 'setting_key,setting_value,is_encrypted' ) ) {
			$rows = array();
			foreach ( array_slice( $this->prepared_args, 1 ) as $key ) {
				if ( is_string( $key ) && array_key_exists( $key, $this->profile_settings ) ) {
					$rows[] = array(
						'setting_key'   => $key,
						'setting_value' => wp_json_encode( $this->profile_settings[ $key ], JSON_THROW_ON_ERROR ),
						'is_encrypted'  => 0,
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'AS support_midweek' ) ) {
			$this->lock_queries[] = $query;
			$weeks                = array();
			foreach ( $this->support_rows as $row ) {
				if ( ! $this->matches_year_windows( (int) ( $row['year'] ?? 0 ), $query ) ) {
					continue;
				}
				$id = (string) ( $row['id'] ?? '' );
				if ( ! isset( $weeks[ $id ] ) ) {
					$weeks[ $id ] = array(
						'id'              => $id,
						'week_date'       => $row['week_date'] ?? '',
						'month'           => $row['month'] ?? 0,
						'year'            => $row['year'] ?? 0,
						'support_midweek' => 0,
					);
				}
				if ( Support_Roles::applies_to( (string) ( $row['role'] ?? '' ), 'midweek' ) ) {
					$weeks[ $id ]['support_midweek'] = 1;
				}
			}
			ksort( $weeks, SORT_STRING );
			$matched                     = array_slice( array_values( $weeks ), 0, 1001 );
			$this->locked_support_weeks += count( $matched );
			return $matched;
		}
		if ( str_contains( $query, 'INNER JOIN %i sa' ) ) {
			return array_slice( $this->support_rows, 0, 3001 );
		}
		if ( str_contains( $query, 'WHERE EXISTS' ) ) {
			$this->lock_queries[] = $query;
			$matched              = array_values(
				array_filter(
					$this->assigned_weeks,
					fn( array $row ): bool => $this->matches_year_windows( (int) ( $row['year'] ?? 0 ), $query )
				)
			);
			usort(
				$matched,
				static fn( array $a, array $b ): int => strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) )
			);
			$matched                      = array_slice( $matched, 0, 1001 );
			$this->locked_schedule_weeks += count( $matched );
			return $matched;
		}
		if ( str_contains( $query, 'SELECT id,start_date FROM' ) && str_contains( $query, 'WHERE type = %s' ) ) {
			$type  = (string) ( $this->prepared_args[1] ?? '' );
			$start = (string) ( $this->prepared_args[2] ?? '' );
			$end   = (string) ( $this->prepared_args[3] ?? '' );
			return array_values(
				array_map(
					static fn( array $event ): array => array(
						'id'         => $event['id'],
						'start_date' => $event['start_date'],
					),
					array_filter(
						$this->events,
						static fn( array $event ): bool => (string) ( $event['type'] ?? '' ) === $type
							&& (string) $event['end_date'] >= $start
							&& (string) $event['start_date'] <= $end
					)
				)
			);
		}
		if ( str_contains( $query, 'OR cancels_midweek = 1 OR cancels_weekend = 1' ) ) {
			return $this->events;
		}
		if ( str_contains( $query, 'WHERE end_date >= %s' ) || str_contains( $query, 'WHERE (end_date >= %s' ) ) {
			if ( str_contains( $query, 'FOR UPDATE' ) ) {
				$this->lock_queries[] = $query;
			}
			$window_count = substr_count( $query, 'end_date >= %s AND start_date <= %s' );
			$windows      = array();
			for ( $index = 0; $index < $window_count; ++$index ) {
				$windows[] = array(
					'start' => (string) ( $this->prepared_args[ 1 + ( $index * 2 ) ] ?? '' ),
					'end'   => (string) ( $this->prepared_args[ 2 + ( $index * 2 ) ] ?? '' ),
				);
			}
			$matched = array_values(
				array_filter(
					$this->events,
					static function ( array $event ) use ( $windows ): bool {
						foreach ( $windows as $window ) {
							if ( (string) $event['end_date'] >= $window['start'] && (string) $event['start_date'] <= $window['end'] ) {
								return true;
							}
						}
						return false;
					}
				)
			);
			usort(
				$matched,
				static fn( array $a, array $b ): int => array( $a['start_date'], $a['end_date'], $a['id'] ) <=> array( $b['start_date'], $b['end_date'], $b['id'] )
			);
			$matched = array_slice( $matched, 0, 1001 );
			if ( str_contains( $query, 'FOR UPDATE' ) ) {
				$this->locked_events += count( $matched );
			}
			return $matched;
		}
		return array();
	}

	private function matches_year_windows( int $year, string $query ): bool {
		$window_count = substr_count( $query, 'mw.year BETWEEN %d AND %d' );
		if ( 0 === $window_count ) {
			return true;
		}
		$bounds = array_slice( $this->prepared_args, -( $window_count * 2 ) );
		for ( $index = 0; $index < $window_count; ++$index ) {
			$start = (int) ( $bounds[ $index * 2 ] ?? 0 );
			$end   = (int) ( $bounds[ ( $index * 2 ) + 1 ] ?? 0 );
			if ( $year >= $start && $year <= $end ) {
				return true;
			}
		}
		return false;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $query, $output );
		$id = (string) ( $this->prepared_args[1] ?? '' );
		foreach ( $this->events as $event ) {
			if ( (string) $event['id'] === $id ) {
				return $event;
			}
		}
		return null;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		if ( str_ends_with( $table, 'congregation_events' ) ) {
			$this->events[] = $data;
		}
		if ( str_ends_with( $table, 'notifications' ) ) {
			$this->notifications[] = $data;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int|false {
		if ( ! str_ends_with( $table, 'congregation_events' ) ) {
			return 1;
		}
		foreach ( $this->events as &$event ) {
			if ( (string) $event['id'] === (string) ( $where['id'] ?? '' ) ) {
				$event = array_replace( $event, $data );
				unset( $event );
				return 1;
			}
		}
		unset( $event );
		return false;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, array $formats = array() ): int|false {
		unset( $formats );
		if ( ! str_ends_with( $table, 'congregation_events' ) ) {
			return 1;
		}
		$before       = count( $this->events );
		$this->events = array_values(
			array_filter(
				$this->events,
				static fn( array $event ): bool => (string) $event['id'] !== (string) ( $where['id'] ?? '' )
			)
		);
		return count( $this->events ) < $before ? 1 : 0;
	}
}

final class EventsCalendarIntegrityTest extends TestCase {
	private mixed $original_wpdb;
	private int $original_user_id;
	private bool $had_uuid_counter;
	private mixed $original_uuid_counter;
	private const USER_ID = 8831;

	protected function setUp(): void {
		$this->original_wpdb         = $GLOBALS['wpdb'];
		$this->original_user_id      = (int) ( $GLOBALS['clm_test_current_user_id'] ?? 0 );
		$this->had_uuid_counter      = array_key_exists( 'clm_test_uuid_counter', $GLOBALS );
		$this->original_uuid_counter = $GLOBALS['clm_test_uuid_counter'] ?? null;
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$GLOBALS['wpdb']        = new EventsCalendarIntegrityWpdb();
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User(
			self::USER_ID,
			array(),
			array( 'clm_manage_meeting_program' => true )
		);
		$GLOBALS['clm_test_current_user_id']       = self::USER_ID;
		$GLOBALS['clm_test_ssl']                   = true;
		$GLOBALS['clm_test_session_token']         = 'event-calendar-session';
		$GLOBALS['clm_test_auth_cookie_user_id']   = self::USER_ID;
		$GLOBALS['clm_test_congregation_profile']  = array(
			'circuitVisitMeetingDay' => 'tuesday',
			'cancellingEventTypes'   => array( 'assembly', 'convention' ),
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                         = $this->original_wpdb;
		$GLOBALS['clm_test_current_user_id']     = $this->original_user_id;
		$GLOBALS['clm_test_session_token']       = '';
		$GLOBALS['clm_test_auth_cookie_user_id'] = null;
		$GLOBALS['clm_test_congregation_profile'] = array();
		unset( $GLOBALS['clm_test_users'][ self::USER_ID ] );
		if ( $this->had_uuid_counter ) {
			$GLOBALS['clm_test_uuid_counter'] = $this->original_uuid_counter;
		} else {
			unset( $GLOBALS['clm_test_uuid_counter'] );
		}
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
	}

	public function test_circuit_visit_create_rejects_a_range_crossing_monday(): void {
		$this->expectException( Domain_Error::class );
		$this->expectExceptionMessage( 'one Monday-to-Sunday meeting week' );
		try {
			Events::create(
				array(
					'type'      => 'circuit-visit',
					'label'     => 'Circuit visit',
					'startDate' => '2030-08-11',
					'endDate'   => '2030-08-12',
				)
			);
		} catch ( Domain_Error $error ) {
			self::assertSame( 'circuit_visit_week_span', $error->error_code() );
			throw $error;
		}
	}

	public function test_circuit_visit_snapshots_the_current_overseer_and_explicit_program_details(): void {
		$GLOBALS['clm_test_congregation_profile']['circuitOverseerName'] = 'Current Overseer';
		Congregation_Profile::reset();

		$defaulted = Events::create(
			array(
				'type'      => 'circuit-visit',
				'label'     => 'August circuit visit',
				'startDate' => '2030-08-05',
				'endDate'   => '2030-08-11',
			)
		);
		self::assertSame( 'Current Overseer', $defaulted['circuitOverseerName'] );
		self::assertSame( '', $defaulted['serviceTalkTitle'] );
		self::assertNull( $defaulted['closingSongNumber'] );

		$explicit = Events::create(
			array(
				'type'                 => 'circuit-visit',
				'label'                => 'September circuit visit',
				'startDate'            => '2030-09-02',
				'endDate'              => '2030-09-08',
				'circuitOverseerName' => 'Visiting Overseer',
				'serviceTalkTitle'     => 'Remain Spiritually Awake',
				'closingSongNumber'    => 56,
			)
		);
		self::assertSame( 'Visiting Overseer', $explicit['circuitOverseerName'] );
		self::assertSame( 'Remain Spiritually Awake', $explicit['serviceTalkTitle'] );
		self::assertSame( 56, $explicit['closingSongNumber'] );
	}

	public function test_existing_circuit_visit_snapshot_is_stable_when_the_profile_name_changes(): void {
		$GLOBALS['clm_test_congregation_profile']['circuitOverseerName'] = 'Original Overseer';
		Congregation_Profile::reset();
		$created = Events::create(
			array(
				'type'      => 'circuit-visit',
				'label'     => 'Circuit visit',
				'startDate' => '2030-08-05',
				'endDate'   => '2030-08-11',
			)
		);

		$GLOBALS['clm_test_congregation_profile']['circuitOverseerName'] = 'Replacement Overseer';
		Congregation_Profile::reset();
		$updated = Events::update( (string) $created['id'], array( 'label' => 'Updated label only' ) );

		self::assertSame( 'Original Overseer', $updated['circuitOverseerName'] );
		self::assertSame( 'Updated label only', $updated['label'] );

		$new_visit = Events::create(
			array(
				'type'      => 'circuit-visit',
				'label'     => 'Later circuit visit',
				'startDate' => '2030-09-02',
				'endDate'   => '2030-09-08',
			)
		);
		self::assertSame( 'Replacement Overseer', $new_visit['circuitOverseerName'] );
	}

	public function test_circuit_visit_program_details_can_be_updated_without_rewriting_other_event_fields(): void {
		$created = Events::create(
			array(
				'type'                  => 'circuit-visit',
				'label'                 => 'Circuit visit',
				'startDate'             => '2030-08-05',
				'endDate'               => '2030-08-11',
				'notes'                 => 'Private coordinator note',
				'circuitOverseerName'  => 'Original Overseer',
				'serviceTalkTitle'      => 'Original title',
				'closingSongNumber'     => 56,
			)
		);

		$service_talk = Events::update(
			(string) $created['id'],
			array(
				'circuitOverseerName' => 'Replacement Overseer',
				'serviceTalkTitle'    => 'Updated title',
			)
		);
		self::assertSame( 'Circuit visit', $service_talk['label'] );
		self::assertSame( '2030-08-05', $service_talk['startDate'] );
		self::assertSame( '2030-08-11', $service_talk['endDate'] );
		self::assertSame( 'Private coordinator note', $service_talk['notes'] );
		self::assertSame( 'Replacement Overseer', $service_talk['circuitOverseerName'] );
		self::assertSame( 'Updated title', $service_talk['serviceTalkTitle'] );
		self::assertSame( 56, $service_talk['closingSongNumber'] );

		$closing_song = Events::update(
			(string) $created['id'],
			array( 'closingSongNumber' => null )
		);
		self::assertSame( 'Replacement Overseer', $closing_song['circuitOverseerName'] );
		self::assertSame( 'Updated title', $closing_song['serviceTalkTitle'] );
		self::assertNull( $closing_song['closingSongNumber'] );
	}

	public function test_only_one_circuit_visit_program_can_own_a_monday_start_week(): void {
		Events::create(
			array(
				'type'      => 'circuit-visit',
				'label'     => 'First circuit visit',
				'startDate' => '2030-08-05',
				'endDate'   => '2030-08-05',
			)
		);

		try {
			Events::create(
				array(
					'type'      => 'circuit-visit',
					'label'     => 'Conflicting circuit visit',
					'startDate' => '2030-08-11',
					'endDate'   => '2030-08-11',
				)
			);
			self::fail( 'Expected a duplicate circuit program in the same Monday-start week to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'circuit_visit_week_conflict', $error->error_code() );
		}
		self::assertCount( 1, $this->database()->events );
	}

	public function test_event_create_cannot_cancel_a_week_with_saved_assignments(): void {
		$db                 = $this->database();
		$db->assigned_weeks = array( $this->assigned_week() );

		try {
			Events::create(
				array(
					'type'      => 'convention',
					'label'     => 'Regional convention',
					'startDate' => '2030-08-09',
					'endDate'   => '2030-08-11',
				)
			);
			self::fail( 'A cancelling event must not reinterpret saved assignments.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
		}
		self::assertSame( array(), $db->events );
	}

	/** An event that cancels one meeting only collides with what is saved for that meeting. */
	public function test_event_that_cancels_one_meeting_is_checked_against_that_meeting_only(): void {
		$weekend_only = array(
			'type'           => 'assembly',
			'label'          => 'Circuit assembly',
			'startDate'      => '2030-08-10',
			'endDate'        => '2030-08-10',
			'cancelsMidweek' => false,
			'cancelsWeekend' => true,
		);
		$refused      = function ( array $event ): void {
			$before = count( $this->database()->events );
			try {
				Events::create( $event );
				self::fail( 'The event must not reinterpret saved assignments.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'calendar_assignments_locked', $error->error_code() );
			}
			self::assertCount( $before, $this->database()->events );
		};

		// A midweek programme is saved: the weekend may go, the midweek meeting not.
		$db                 = $this->database();
		$db->assigned_weeks = array( $this->assigned_week() );
		$refused( array( 'cancelsMidweek' => true, 'cancelsWeekend' => false ) + $weekend_only );
		self::assertTrue( Events::create( $weekend_only )['cancelsWeekend'] );

		// A duty that serves both meetings is saved: neither may go.
		$db->events         = array();
		$db->assigned_weeks = array();
		$db->support_rows   = array( $this->assigned_week() + array( 'role' => 'hallAttendant' ) );
		$refused( $weekend_only );
		$refused( array( 'cancelsMidweek' => true, 'cancelsWeekend' => false ) + $weekend_only );
		self::assertFalse( Events::create( array( 'cancelsWeekend' => false ) + $weekend_only )['cancelsWeekend'] );
	}

	/** The refusal names the meeting, its date and only what is saved for that meeting. */
	public function test_the_refusal_names_the_meeting_and_its_date(): void {
		$message            = static function ( array $event ): string {
			try {
				Events::create( $event + array( 'type' => 'other', 'label' => 'Hall floor repairs', 'startDate' => '2030-08-10', 'endDate' => '2030-08-10' ) );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'calendar_assignments_locked', $error->error_code() );
				return $error->getMessage();
			}
			self::fail( 'The event must not reinterpret saved assignments.' );
		};
		$db                 = $this->database();
		$db->assigned_weeks = array( $this->assigned_week() );
		self::assertSame(
			'The midweek meeting on Thursday 8 August 2030 would be cancelled, but people are still assigned in its programme. Remove them there first, then try again.',
			$message( array( 'cancelsMidweek' => true, 'cancelsWeekend' => true ) )
		);
		$db->support_rows = array( $this->assigned_week() + array( 'role' => 'hallAttendant' ) );
		self::assertSame(
			'The weekend meeting on Sunday 11 August 2030 would be cancelled, but people are still assigned in its support team. Remove them there first, then try again.',
			$message( array( 'cancelsMidweek' => false, 'cancelsWeekend' => true ) )
		);
		self::assertSame(
			'The midweek meeting on Thursday 8 August 2030 would be cancelled, but people are still assigned in its programme and support team. The weekend meeting on Sunday 11 August 2030 would be cancelled, but people are still assigned in its support team. Remove them there first, then try again.',
			$message( array( 'cancelsMidweek' => true, 'cancelsWeekend' => true ) )
		);

		// The meeting an event cancels can't quietly come back either.
		$db->support_rows   = array();
		$db->assigned_weeks = array();
		$event              = Events::create( array( 'type' => 'other', 'label' => 'Hall floor repairs', 'startDate' => '2030-08-10', 'endDate' => '2030-08-10', 'cancelsMidweek' => true, 'cancelsWeekend' => false ) );
		$db->assigned_weeks = array( $this->assigned_week() );
		try {
			Events::update( (string) $event['id'], array( 'cancelsMidweek' => false ) );
			self::fail( 'The event must not reinterpret saved assignments.' );
		} catch ( Domain_Error $error ) {
			self::assertStringStartsWith( 'The midweek meeting on Thursday 8 August 2030 would be held again, but', $error->getMessage() );
		}
	}

	/** Saving stays allowed with a talk planned that weekend, and the answer says that it has to be moved. */
	public function test_saving_an_event_says_that_a_talk_is_still_planned(): void {
		$db             = $this->database();
		$db->talk_dates = array( '2030-08-08', '2030-08-11' );
		$event          = array( 'type' => 'other', 'label' => 'Hall floor repairs', 'startDate' => '2030-08-10', 'endDate' => '2030-08-10', 'cancelsMidweek' => false, 'cancelsWeekend' => true );
		$saved          = Events::create( $event );
		$fixture        = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-special-events-v1.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
		self::assertSame( $fixture['talkNotice']['text'], $saved['talkNotice'] );
		self::assertArrayNotHasKey( 'talkNotice', Events::get( (string) $saved['id'] ) );
		self::assertArrayNotHasKey( 'talkNotice', Events::update( (string) $saved['id'], array( 'cancelsMidweek' => true, 'cancelsWeekend' => false ) ) );

		$db->talk_dates = array( '2030-08-11', '2030-08-18', '2030-08-25', '2030-09-01' );
		self::assertSame(
			'Public talks are planned for Sunday 11 August 2030, Sunday 18 August 2030, Sunday 25 August 2030 and 1 more. Those weekend meetings are cancelled, so move the talks to other dates.',
			Events::update( (string) $saved['id'], array( 'endDate' => '2030-09-01', 'cancelsWeekend' => true ) )['talkNotice']
		);

		$db->talk_dates = array();
		self::assertArrayNotHasKey( 'talkNotice', Events::update( (string) $saved['id'], array( 'label' => 'Repairs' ) ) );
	}

	/** The news of a part on a cancelled weekend was kept back, so it comes when the meeting is held again. */
	public function test_the_people_of_a_talk_hear_of_their_part_when_the_meeting_is_held_again(): void {
		$talk = static fn( string $date, array $values ): array => $values + array(
			'id'                               => md5( $date . implode( $values ) ),
			'date'                             => $date,
			'status'                           => 'confirmed',
			'title'                            => 'A Title',
			'talk_number'                      => 12,
			'is_local'                         => 1,
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
			'hospitality_host_participant_id'  => null,
		);
		$db        = $this->database();
		$db->talks = array(
			$talk( '2030-08-11', array( 'speaker_participant_id' => 'speaker', 'chairman_participant_id' => 'chairman', 'watchtower_reader_participant_id' => 'reader' ) ),
			$talk( '2030-08-18', array( 'is_local' => 0, 'hospitality_host_participant_id' => 'host' ) ),
			// Not on the weekend meeting's day, cancelled itself, in the past.
			$talk( '2030-08-14', array( 'chairman_participant_id' => 'other-day' ) ),
			$talk( '2030-08-18', array( 'status' => 'cancelled', 'chairman_participant_id' => 'cancelled-talk' ) ),
			$talk( '2030-08-04', array( 'chairman_participant_id' => 'past' ) ),
		);
		$news      = static function () use ( $db ): array {
			$news              = array_map( static fn( array $row ): array => array( $row['recipient_participant_id'], $row['kind'], $row['occurrence_date'] ), $db->notifications );
			$db->notifications = array();
			return $news;
		};
		$original_now            = $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_now'] = '2030-08-06 12:00:00';
		try {
			$event = array( 'type' => 'other', 'label' => 'Hall floor repairs', 'startDate' => '2030-07-30', 'endDate' => '2030-08-18', 'cancelsMidweek' => false, 'cancelsWeekend' => true );
			$id    = (string) Events::create( $event )['id'];
			Events::update( $id, array( 'label' => 'Repairs' ) );
			self::assertSame( array(), $news(), 'Nothing changed for any date.' );

			// Shortened by a week: only that weekend is held again.
			Events::update( $id, array( 'endDate' => '2030-08-11' ) );
			self::assertSame( array( array( 'host', 'assignment_assigned', '2030-08-18' ) ), $news() );

			// Another event still cancels the weekend, so taking this one away gives nothing back.
			$other = (string) Events::create( array( 'startDate' => '2030-08-10', 'endDate' => '2030-08-10' ) + $event )['id'];
			Events::update( $id, array( 'cancelsMidweek' => true, 'cancelsWeekend' => false ) );
			self::assertSame( array(), $news() );
			Events::delete_for_mobile( $other );
			self::assertSame(
				array(
					array( 'speaker', 'assignment_assigned', '2030-08-11' ),
					array( 'chairman', 'assignment_assigned', '2030-08-11' ),
					array( 'reader', 'assignment_assigned', '2030-08-11' ),
				),
				$news()
			);
			Events::delete( $id );
			self::assertSame( array(), $news() );
		} finally {
			$GLOBALS['clm_test_now'] = $original_now;
		}
	}

	public function test_event_guard_discards_profile_cached_before_the_digest_mutex(): void {
		$db                         = $this->database();
		$db->assigned_weeks        = array( $this->assigned_week() );
		$db->profile_settings      = array(
			'midweekMeetingDay'      => 'tuesday',
			'circuitVisitMeetingDay' => 'tuesday',
			'weekendMeetingDay'      => 'sunday',
		);
		unset( $GLOBALS['clm_test_congregation_profile'] );
		Congregation_Profile::reset();
		self::assertSame( 'tuesday', Congregation_Profile::values()['circuitVisitMeetingDay'] );

		// Simulate a settings transaction committing while this request waits to
		// acquire the digest mutex. With the stale Tuesday profile, adding this
		// visit would appear not to move the ordinary Tuesday meeting.
		$db->profile_settings['circuitVisitMeetingDay'] = 'wednesday';
		try {
			Events::create(
				array(
					'type'      => 'circuit-visit',
					'label'     => 'Circuit visit',
					'startDate' => '2030-08-05',
					'endDate'   => '2030-08-11',
				)
			);
			self::fail( 'The event guard must re-read profile settings after acquiring its mutex.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
		} finally {
			$GLOBALS['clm_test_congregation_profile'] = array(
				'circuitVisitMeetingDay' => 'tuesday',
				'cancellingEventTypes'   => array( 'assembly', 'convention' ),
			);
		}
		self::assertSame( array(), $db->events );
	}

	public function test_event_update_allows_metadata_but_not_an_operational_type_change(): void {
		$db                 = $this->database();
		$db->assigned_weeks = array( $this->assigned_week() );
		$db->events         = array( $this->event( 'other' ) );

		$updated = Events::update( 'event-1', array( 'label' => 'Updated notes-only label' ) );
		self::assertSame( 'Updated notes-only label', $updated['label'] );

		try {
			Events::update( 'event-1', array( 'type' => 'circuit-visit' ) );
			self::fail( 'Changing an overlapping event into a circuit visit must be blocked.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
		}
		self::assertSame( 'other', $db->events[0]['type'] );
	}

	public function test_event_delete_cannot_restore_a_different_date_for_saved_assignments(): void {
		$db                 = $this->database();
		$db->assigned_weeks = array( $this->assigned_week() );
		$db->events         = array( $this->event( 'circuit-visit' ) );

		try {
			Events::delete( 'event-1' );
			self::fail( 'Deleting an operational event must not reinterpret saved assignments.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
		}
		self::assertCount( 1, $db->events );
	}

	public function test_removed_support_role_still_blocks_a_midweek_operational_date_change(): void {
		$db               = $this->database();
		$db->support_rows = array(
			$this->assigned_week() + array( 'role' => 'removedrole' ),
		);

		try {
			Events::create(
				array(
					'type'      => 'circuit-visit',
					'label'     => 'Circuit visit',
					'startDate' => '2030-08-05',
					'endDate'   => '2030-08-11',
				)
			);
			self::fail( 'A removed support role must conservatively retain its midweek calendar conflict.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
		}
		self::assertSame( array(), $db->events );
	}

	public function test_event_guard_caps_distinct_support_weeks_instead_of_retained_duty_rows(): void {
		$db      = $this->database();
		$meeting = new DateTimeImmutable( '2030-01-03', new DateTimeZone( 'UTC' ) );
		for ( $week_index = 0; $week_index < 100; ++$week_index ) {
			$week_date = $meeting->modify( sprintf( '+%d weeks', $week_index ) );
			for ( $role_index = 0; $role_index < 31; ++$role_index ) {
				$db->support_rows[] = array(
					'id'        => sprintf( 'week-support-%03d', $week_index ),
					'week_date' => strtoupper( $week_date->format( 'F j' ) ),
					'month'     => (int) $week_date->format( 'n' ),
					'year'      => (int) $week_date->format( 'Y' ),
					'role'      => sprintf( 'removedrole%02d', $role_index ),
				);
			}
		}
		self::assertCount( 3100, $db->support_rows );

		$created = Events::create(
			array(
				'type'      => 'other',
				'label'     => 'Unrelated future event',
				'startDate' => '2040-01-01',
				'endDate'   => '2040-01-01',
			)
		);

		self::assertSame( 'Unrelated future event', $created['label'] );
		self::assertCount( 1, $db->events );
	}

	public function test_single_event_mutations_succeed_with_over_1000_historical_weeks_and_events(): void {
		$db    = $this->database();
		$start = new DateTimeImmutable( '2005-01-03', new DateTimeZone( 'UTC' ) );
		for ( $index = 0; $index < 1200; ++$index ) {
			$monday = $start->modify( sprintf( '+%d weeks', $index ) );
			$sunday = $monday->modify( '+6 days' );
			$label  = strtoupper( $monday->format( 'F j' ) ) . '-' . (
				$monday->format( 'n' ) === $sunday->format( 'n' )
					? $sunday->format( 'j' )
					: strtoupper( $sunday->format( 'F j' ) )
			);
			$week   = array(
				'id'        => sprintf( 'hist-week-%04d', $index ),
				'week_date' => $label,
				'month'     => (int) $monday->format( 'n' ),
				'year'      => (int) $monday->format( 'Y' ),
			);
			$db->assigned_weeks[] = $week;
			$db->support_rows[]   = $week + array( 'role' => 'hallAttendant' );
			$db->events[]         = array(
				'id'              => sprintf( 'hist-event-%04d', $index ),
				'type'            => 'other',
				'label'           => 'Historical event ' . $index,
				'start_date'      => $monday->format( 'Y-m-d' ),
				'end_date'        => $monday->format( 'Y-m-d' ),
				'cancels_midweek' => 0,
				'cancels_weekend' => 0,
				'notes'           => null,
				'created_at'      => '2005-01-01 00:00:00',
				'updated_at'      => '2005-01-01 00:00:00',
			);
		}
		$db->assigned_weeks[] = $this->assigned_week();

		$db->reset_lock_metrics();
		$created = Events::create(
			array(
				'type'      => 'other',
				'label'     => 'Current year notice',
				'startDate' => '2030-08-06',
				'endDate'   => '2030-08-06',
			)
		);
		self::assertSame( 'Current year notice', $created['label'] );
		self::assertSame( 1, $db->locked_schedule_weeks );
		self::assertSame( 0, $db->locked_support_weeks );
		self::assertSame( 0, $db->locked_events );

		$db->reset_lock_metrics();
		$updated = Events::update( (string) $created['id'], array( 'label' => 'Updated notice' ) );
		self::assertSame( 'Updated notice', $updated['label'] );
		self::assertSame( 1, $db->locked_schedule_weeks );
		self::assertSame( 1, $db->locked_events );

		$db->reset_lock_metrics();
		try {
			Events::create(
				array(
					'type'      => 'convention',
					'label'     => 'Blocking convention',
					'startDate' => '2030-08-09',
					'endDate'   => '2030-08-11',
				)
			);
			self::fail( 'Overlapping cancelling event must still be rejected with >1000 historical rows.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
		}
		self::assertSame( 1, $db->locked_schedule_weeks );
		self::assertSame( 1, $db->locked_events );

		$db->reset_lock_metrics();
		Events::delete( (string) $created['id'] );
		self::assertSame( 1, $db->locked_schedule_weeks );
		self::assertSame( 1, $db->locked_events );
	}

	public function test_multi_year_event_move_uses_disjoint_windows_without_locking_intervening_years(): void {
		$db = $this->database();
		// Seed 1,050 intervening weeks and events across 2025-2029 (well outside 2020-2022 and 2034-2036).
		$intervening = new DateTimeImmutable( '2025-01-06', new DateTimeZone( 'UTC' ) );
		for ( $index = 0; $index < 1050; ++$index ) {
			$monday = $intervening->modify( sprintf( '+%d days', $index ) );
			$week   = array(
				'id'        => sprintf( 'mid-week-%04d', $index ),
				'week_date' => 'AUGUST 4-10',
				'month'     => 8,
				'year'      => 2025 + ( $index % 5 ),
			);
			$db->assigned_weeks[] = $week;
			$db->events[]         = array(
				'id'              => sprintf( 'mid-event-%04d', $index ),
				'type'            => 'other',
				'label'           => 'Intervening event ' . $index,
				'start_date'      => $monday->format( 'Y-m-d' ),
				'end_date'        => $monday->format( 'Y-m-d' ),
				'cancels_midweek' => 0,
				'cancels_weekend' => 0,
				'notes'           => null,
				'created_at'      => '2025-01-01 00:00:00',
				'updated_at'      => '2025-01-01 00:00:00',
			);
		}
		$db->assigned_weeks[] = array(
			'id'        => 'week-2021',
			'week_date' => 'AUGUST 2-8',
			'month'     => 8,
			'year'      => 2021,
		);
		$db->assigned_weeks[] = array(
			'id'        => 'week-2035',
			'week_date' => 'AUGUST 6-12',
			'month'     => 8,
			'year'      => 2035,
		);
		$db->events[]         = array(
			'id'              => 'event-move',
			'type'            => 'other',
			'label'           => 'Movable event',
			'start_date'      => '2021-08-05',
			'end_date'        => '2021-08-05',
			'cancels_midweek' => 0,
			'cancels_weekend' => 0,
			'notes'           => null,
			'created_at'      => '2021-01-01 00:00:00',
			'updated_at'      => '2021-01-01 00:00:00',
		);

		$db->reset_lock_metrics();
		$moved = Events::update(
			'event-move',
			array(
				'startDate' => '2035-08-09',
				'endDate'   => '2035-08-09',
			)
		);
		self::assertSame( '2035-08-09', $moved['startDate'] );
		self::assertSame( 2, $db->locked_schedule_weeks );
		self::assertSame( 1, $db->locked_events );
		self::assertCount( 3, $db->lock_queries );
		self::assertSame( 2, substr_count( $db->lock_queries[0], 'mw.year BETWEEN %d AND %d' ) );
		self::assertSame( 2, substr_count( $db->lock_queries[1], 'mw.year BETWEEN %d AND %d' ) );
		self::assertSame( 2, substr_count( $db->lock_queries[2], '(end_date >= %s AND start_date <= %s)' ) );

		// Moving a cancelling event onto an assigned week across a multi-year gap must still be blocked.
		$db->events[] = array(
			'id'              => 'event-cancel',
			'type'            => 'convention',
			'label'           => 'Moved convention',
			'start_date'      => '2021-09-05',
			'end_date'        => '2021-09-07',
			'cancels_midweek' => null,
			'cancels_weekend' => null,
			'notes'           => null,
			'created_at'      => '2021-01-01 00:00:00',
			'updated_at'      => '2021-01-01 00:00:00',
		);
		try {
			Events::update(
				'event-cancel',
				array(
					'startDate' => '2035-08-09',
					'endDate'   => '2035-08-11',
				)
			);
			self::fail( 'Moving a cancelling event onto a distant assigned week must be blocked.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
		}
	}

	public function test_year_boundary_weeks_are_caught_regardless_of_stored_year_and_month(): void {
		$cases = array(
			array(
				'week'  => array(
					'id'        => 'boundary-dec-stored',
					'week_date' => 'DECEMBER 30-JANUARY 5',
					'month'     => 12,
					'year'      => 2030,
				),
				'event' => array(
					'type'      => 'convention',
					'label'     => 'New year convention',
					'startDate' => '2031-01-02',
					'endDate'   => '2031-01-04',
				),
			),
			array(
				'week'  => array(
					'id'        => 'boundary-jan-stored',
					'week_date' => 'DECEMBER 30-JANUARY 5',
					'month'     => 1,
					'year'      => 2031,
				),
				'event' => array(
					'type'      => 'convention',
					'label'     => 'Year-end convention',
					'startDate' => '2030-12-30',
					'endDate'   => '2030-12-31',
				),
			),
			array(
				'week'  => array(
					'id'        => 'boundary-single-date',
					'week_date' => 'JANUARY 2',
					'month'     => 12,
					'year'      => 2030,
				),
				'event' => array(
					'type'      => 'convention',
					'label'     => 'January convention',
					'startDate' => '2031-01-02',
					'endDate'   => '2031-01-02',
				),
			),
		);

		foreach ( $cases as $case ) {
			$db                 = $this->database();
			$db->events         = array();
			$db->assigned_weeks = array( $case['week'] );
			try {
				Events::create( $case['event'] );
				self::fail( 'Year-boundary assigned week must block overlapping cancelling event: ' . $case['week']['id'] );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'calendar_assignments_locked', $error->error_code() );
			}
		}
	}

	public function test_unresolvable_candidate_week_in_year_window_fails_closed(): void {
		$db                 = $this->database();
		$db->assigned_weeks = array(
			array(
				'id'        => 'week-corrupt',
				'week_date' => 'UNPARSEABLE WEEK LABEL',
				'month'     => 8,
				'year'      => 2030,
			),
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'An assigned meeting week could not be resolved safely.' );
		Events::create(
			array(
				'type'      => 'other',
				'label'     => 'Unrelated event in same year window',
				'startDate' => '2030-01-10',
				'endDate'   => '2030-01-10',
			)
		);
	}

	public function test_profile_calendar_change_still_validates_all_assigned_weeks_without_year_filter(): void {
		$db                 = $this->database();
		$db->assigned_weeks = array(
			array(
				'id'        => 'week-2020',
				'week_date' => 'AUGUST 3-9',
				'month'     => 8,
				'year'      => 2020,
			),
			array(
				'id'        => 'week-2035',
				'week_date' => 'AUGUST 6-12',
				'month'     => 8,
				'year'      => 2035,
			),
		);
		$db->events         = array(
			array(
				'id'              => 'visit-2020',
				'type'            => 'circuit-visit',
				'label'           => 'Historical circuit visit',
				'start_date'      => '2020-08-03',
				'end_date'        => '2020-08-09',
				'cancels_midweek' => null,
				'cancels_weekend' => null,
			),
		);

		$db->reset_lock_metrics();
		try {
			Events::assert_profile_calendar_change_allowed(
				'tuesday',
				'wednesday',
				array( 'assembly', 'convention' ),
				array( 'assembly', 'convention' )
			);
			self::fail( 'Profile calendar change must still validate all historical assigned weeks.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'calendar_assignments_locked', $error->error_code() );
		}
		self::assertSame( 2, $db->locked_schedule_weeks );
		self::assertStringNotContainsString( 'mw.year BETWEEN', $db->lock_queries[0] );
		self::assertStringNotContainsString( 'mw.year BETWEEN', $db->lock_queries[1] );
	}

	private function database(): EventsCalendarIntegrityWpdb {
		self::assertInstanceOf( EventsCalendarIntegrityWpdb::class, $GLOBALS['wpdb'] );
		return $GLOBALS['wpdb'];
	}

	/** @return array<string,mixed> */
	private function assigned_week(): array {
		return array(
			'id'        => 'week-assigned',
			'week_date' => 'AUGUST 5-11',
			'month'     => 8,
			'year'      => 2030,
		);
	}

	/** @return array<string,mixed> */
	private function event( string $type ): array {
		return array(
			'id'         => 'event-1',
			'type'       => $type,
			'label'      => 'Calendar event',
			'start_date' => '2030-08-05',
			'end_date'   => '2030-08-11',
			'notes'      => null,
			'created_at' => '2030-01-01 00:00:00',
			'updated_at' => '2030-01-01 00:00:00',
		);
	}
}
