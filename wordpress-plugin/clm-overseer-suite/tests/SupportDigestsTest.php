<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Capabilities;
use PHPUnit\Framework\TestCase;

final class SupportDigestsTest extends TestCase {
	private mixed $originalWpdb;

	protected function setUp(): void {
		$this->originalWpdb                     = $GLOBALS['wpdb'];
		$GLOBALS['clm_test_users']              = array();
		$GLOBALS['clm_test_user_can_overrides'] = array();
		$GLOBALS['clm_test_congregation_profile'] = array();
		Support_Digests::reset_operational_week_cache();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_users']           = array();
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_congregation_profile'] = array();
		Support_Digests::reset_operational_week_cache();
	}

	public function test_cross_month_range_resolves_to_the_actual_thursday(): void {
		self::assertSame(
			array(
				'start'   => '2026-06-29',
				'end'     => '2026-07-05',
				'meeting' => '2026-07-02',
				'weekend' => '2026-07-05',
				'sunday'  => '2026-07-05',
			),
			Support_Digests::resolved_dates(
				array(
					'week_date' => 'JUNE 29–JULY 5',
					'month'     => 6,
					'year'      => 2026,
				)
			)
		);
		self::assertSame(
			'2026-07-02',
			Schedule::week_iso_for_rules(
				array(
					'week_date' => 'JUNE 29–JULY 5',
					'month'     => 6,
					'year'      => 2026,
				)
			)
		);
	}

	public function test_december_range_can_resolve_into_the_next_record_year(): void {
		self::assertSame(
			array(
				'start'   => '2025-12-29',
				'end'     => '2026-01-04',
				'meeting' => '2026-01-01',
				'weekend' => '2026-01-04',
				'sunday'  => '2026-01-04',
			),
			Support_Digests::resolved_dates(
				array(
					'week_date' => 'DECEMBER 29–JANUARY 4',
					'month'     => 1,
					'year'      => 2026,
				)
			)
		);
	}

	public function test_configured_meeting_days_resolve_with_the_legacy_sunday_alias(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay' => 'tuesday',
			'weekendMeetingDay' => 'saturday',
		);

		self::assertSame(
			array(
				'start'   => '2030-07-01',
				'end'     => '2030-07-07',
				'meeting' => '2030-07-02',
				'weekend' => '2030-07-06',
				'sunday'  => '2030-07-06',
			),
			Support_Digests::resolved_dates(
				array(
					'week_date' => 'JULY 1-7',
					'month'     => 7,
					'year'      => 2030,
				)
			)
		);
		self::assertNull(
			Support_Digests::resolved_dates(
				array(
					'week_date' => 'JULY 4',
					'month'     => 7,
					'year'      => 2030,
				)
			)
		);
	}

	public function test_invalid_or_thursdayless_ranges_fail_closed(): void {
		self::assertNull(
			Support_Digests::resolved_dates(
				array(
					'week_date' => 'FEBRUARY 30',
					'month'     => 2,
					'year'      => 2026,
				)
			)
		);
		self::assertNull(
			Support_Digests::resolved_dates(
				array(
					'week_date' => 'JULY 3',
					'month'     => 7,
					'year'      => 2026,
				)
			)
		);
		self::assertNull(
			Support_Digests::resolved_dates(
				array(
					'week_date' => 'JULY 3-5',
					'month'     => 7,
					'year'      => 2026,
				)
			)
		);
	}

	public function test_sections_are_allowlisted_deduplicated_and_canonically_ordered(): void {
		self::assertSame( array( 'security', 'sound' ), Support_Digests::normalize_sections( array( 'sound', 'security' ) ) );
		$this->expectException( Domain_Error::class );
		Support_Digests::normalize_sections( array() );
	}

	public function test_digest_settings_are_strictly_bounded(): void {
		$validate = new ReflectionMethod( Settings::class, 'validate' );
		$validate->setAccessible( true );
		self::assertSame( 8, $validate->invoke( null, 'supportDigestHour', 8 ) );
		self::assertSame( 20, $validate->invoke( null, 'supportDigestHour', 20 ) );
		self::assertSame( 42, $validate->invoke( null, 'supportDigestRecipientUserId', 42 ) );
		self::assertSame( array( 'security', 'sound' ), $validate->invoke( null, 'supportDigestSections', array( 'security', 'sound' ) ) );

		$this->expectException( Domain_Error::class );
		$validate->invoke( null, 'supportDigestHour', 21 );
	}

	public function test_digest_hour_ui_preserves_the_same_day_retry_window(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );

		self::assertStringContainsString(
			"select('supportDigestHour', Array.from({ length: 21 }",
			$source
		);
		self::assertStringNotContainsString(
			"select('supportDigestHour', Array.from({ length: 24 }",
			$source
		);
	}

	public function test_cancellation_batch_reads_the_range_once_and_maps_overlaps(): void {
		$db               = new SupportDigestCancellationWpdb();
		$GLOBALS['wpdb']  = $db;
		$cancelled        = Support_Digests::cancelling_event_keys(
			array(
				'week-a' => array(
					'start'   => '2030-07-01',
					'end'     => '2030-07-07',
					'meeting' => '2030-07-04',
					'sunday'  => '2030-07-07',
				),
				'week-b' => array(
					'start'   => '2030-07-08',
					'end'     => '2030-07-14',
					'meeting' => '2030-07-11',
					'sunday'  => '2030-07-14',
				),
			)
		);

		self::assertSame( array( 'week-b' => true ), $cancelled );
		self::assertSame( 1, $db->resultCalls );
		self::assertSame( array( 'wp_clm_congregation_events', 'assembly', 'convention', 'circuit-visit', '2030-07-01', '2030-07-14' ), $db->preparedArgs );
	}

	public function test_cancellation_batch_uses_configured_event_types_and_can_be_disabled(): void {
		$db                                      = new SupportDigestCancellationWpdb();
		$GLOBALS['wpdb']                         = $db;
		$GLOBALS['clm_test_congregation_profile'] = array( 'cancellingEventTypes' => array( 'other' ) );
		$dates = array(
			'week-a' => array(
				'start'   => '2030-07-01',
				'end'     => '2030-07-07',
				'meeting' => '2030-07-04',
				'weekend' => '2030-07-07',
				'sunday'  => '2030-07-07',
			),
		);
		$db->events = array();
		Support_Digests::cancelling_event_keys( $dates );
		self::assertSame( array( 'wp_clm_congregation_events', 'circuit-visit', 'other', '2030-07-01', '2030-07-07' ), $db->preparedArgs );

		$GLOBALS['clm_test_congregation_profile'] = array( 'cancellingEventTypes' => array() );
		$db->resultCalls                         = 0;
		self::assertSame( array(), Support_Digests::cancelling_event_keys( $dates ) );
		self::assertSame( 1, $db->resultCalls );
		self::assertSame( array( 'wp_clm_congregation_events', 'circuit-visit', '2030-07-01', '2030-07-07' ), $db->preparedArgs );
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	/** Memorial and Special branch visit streaming events cancel a week when ticked (since plugin 0.1.234). */
	public function test_memorial_and_branch_visit_events_cancel_their_weeks_when_ticked(): void {
		$db                                       = new SupportDigestCancellationWpdb();
		$GLOBALS['wpdb']                          = $db;
		$GLOBALS['clm_test_congregation_profile'] = array( 'cancellingEventTypes' => array( 'memorial', 'branch-visit' ) );
		$db->events = array(
			array(
				'id'         => 'event-memorial',
				'type'       => 'memorial',
				'label'      => 'Memorial',
				'start_date' => '2030-07-03',
				'end_date'   => '2030-07-03',
			),
			array(
				'id'         => 'event-branch',
				'type'       => 'branch-visit',
				'label'      => 'Special branch visit streaming',
				'start_date' => '2030-07-14',
				'end_date'   => '2030-07-14',
			),
		);
		$dates = array(
			'week-a' => array(
				'start'   => '2030-07-01',
				'end'     => '2030-07-07',
				'meeting' => '2030-07-04',
				'weekend' => '2030-07-07',
				'sunday'  => '2030-07-07',
			),
			'week-b' => array(
				'start'   => '2030-07-08',
				'end'     => '2030-07-14',
				'meeting' => '2030-07-11',
				'weekend' => '2030-07-14',
				'sunday'  => '2030-07-14',
			),
		);

		self::assertSame( array( 'week-a' => true, 'week-b' => true ), Support_Digests::cancelling_event_keys( $dates ) );
		self::assertSame( array( 'wp_clm_congregation_events', 'circuit-visit', 'memorial', 'branch-visit', '2030-07-01', '2030-07-14' ), $db->preparedArgs );
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	/** Since schema 1.0.85 an event can cancel one of the two meetings; without its own choice it follows the setting. */
	public function test_an_events_own_choice_decides_which_meetings_are_cancelled(): void {
		$db              = new SupportDigestCancellationWpdb();
		$GLOBALS['wpdb'] = $db;
		$event           = static fn( string $id, string $type, string $label, string $date, mixed $midweek, mixed $weekend ): array => array(
			'id'              => $id,
			'type'            => $type,
			'label'           => $label,
			'start_date'      => $date,
			'end_date'        => $date,
			'cancels_midweek' => $midweek,
			'cancels_weekend' => $weekend,
		);
		$dates           = array();
		foreach ( array( 'older', 'weekend', 'midweek', 'none', 'two', 'visit' ) as $index => $key ) {
			$monday        = ( new DateTimeImmutable( '2030-07-01' ) )->modify( sprintf( '+%d weeks', $index ) );
			$day           = static fn( int $days ): string => $monday->modify( sprintf( '+%d days', $days ) )->format( 'Y-m-d' );
			$dates[ $key ] = array(
				'start'   => $day( 0 ),
				'end'     => $day( 6 ),
				'meeting' => $day( 3 ),
				'weekend' => $day( 6 ),
				'sunday'  => $day( 6 ),
			);
		}
		$db->events = array(
			$event( 'a', 'assembly', 'Saved before the choice', '2030-07-06', null, null ),
			$event( 'b', 'assembly', 'Assembly', '2030-07-13', '0', '1' ),
			$event( 'c', 'memorial', 'Memorial', '2030-07-17', '1', '0' ),
			$event( 'd', 'convention', 'Convention elsewhere', '2030-07-27', '0', '0' ),
			$event( 'e', 'memorial', 'Memorial', '2030-07-30', '1', '0' ),
			$event( 'f', 'other', 'Hall repairs', '2030-08-03', '0', '1' ),
			// Never stored so, and it still would not cancel.
			$event( 'g', 'circuit-visit', 'Circuit visit', '2030-08-06', '1', '1' ),
		);

		$states = Support_Digests::operational_week_states( $dates );
		self::assertSame(
			array(
				'older'   => array( true, true, true ),
				'weekend' => array( false, false, true ),
				'midweek' => array( false, true, false ),
				'none'    => array( false, false, false ),
				'two'     => array( true, true, true ),
				'visit'   => array( false, false, false ),
			),
			array_map( static fn( array $state ): array => array( $state['cancelled'], $state['midweekCancelled'], $state['weekendCancelled'] ), $states )
		);
		self::assertSame( '2030-07-11', $states['weekend']['effectiveMeeting'] );
		self::assertNull( $states['midweek']['effectiveMeeting'] );
		self::assertSame( '2030-07-18', $states['midweek']['meeting'] );
		self::assertSame( array( 'Assembly' ), $states['weekend']['weekendCancellingLabels'] );
		self::assertSame( array(), $states['weekend']['midweekCancellingLabels'] );
		self::assertSame( array( 'Memorial' ), $states['two']['midweekCancellingLabels'] );
		self::assertSame( array( 'Hall repairs' ), $states['two']['weekendCancellingLabels'] );

		self::assertSame( array( 'older', 'two' ), array_keys( Support_Digests::cancelling_event_keys( $dates ) ) );
		self::assertSame( array( 'older', 'midweek', 'two' ), array_keys( Support_Digests::cancelling_event_keys( $dates, 'midweek' ) ) );
		self::assertSame( array( 'older', 'weekend', 'two' ), array_keys( Support_Digests::cancelling_event_keys( $dates, 'weekend' ) ) );
		self::assertStringContainsString( 'OR cancels_midweek = 1 OR cancels_weekend = 1', $db->lastQuery );

		$held = static fn( string $key ): array => array_map(
			static fn( string $scope ): ?string => Support_Digests::held_scope( $scope, $states[ $key ] ),
			array( 'midweek', 'weekend', 'both' )
		);
		self::assertSame( array( 'midweek', 'weekend', 'both' ), $held( 'none' ) );
		self::assertSame( array( 'midweek', null, 'midweek' ), $held( 'weekend' ) );
		self::assertSame( array( null, 'weekend', 'weekend' ), $held( 'midweek' ) );
		self::assertSame( array( null, null, null ), $held( 'older' ) );

		// Nobody new for a duty none of whose meetings is held; the others can be filled.
		$roles                             = Congregation_Profile::defaults()['supportRoles'];
		$roles['platform']['meetingScope'] = 'midweek';
		$GLOBALS['clm_test_congregation_profile'] = array( 'supportRoles' => $roles );
		Congregation_Profile::reset();
		$assign = static fn( string $role, string $week_date ): mixed => ( new ReflectionMethod( Support_Roster::class, 'assignment_calendar' ) )->invoke(
			null,
			array(
				'id'        => 'week-1',
				'week_date' => $week_date,
				'month'     => 7,
				'year'      => 2030,
			),
			$role
		);
		try {
			self::assertFalse( $assign( 'platform', 'JULY 8-14' )['midweekCancelled'] );
			self::assertTrue( $assign( 'hallAttendant', 'JULY 15-21' )['midweekCancelled'] );
			foreach ( array( array( 'platform', 'JULY 15-21' ), array( 'hallAttendant', 'JULY 1-7' ) ) as $case ) {
				try {
					$assign( ...$case );
					self::fail( implode( ' ', $case ) . ' must be refused.' );
				} catch ( Domain_Error $error ) {
					self::assertSame( 'support_week_cancelled', $error->error_code() );
					self::assertSame( 409, $error->status() );
				}
			}
		} finally {
			$GLOBALS['clm_test_congregation_profile'] = array();
			Congregation_Profile::reset();
		}
	}

	public function test_operational_projection_batches_circuit_visits_and_inclusive_boundaries(): void {
		$db         = new SupportDigestCancellationWpdb();
		$db->events = array(
			array(
				'id'         => 'circuit-first-day',
				'type'       => 'circuit-visit',
				'label'      => 'First circuit visit',
				'start_date' => '2030-07-01',
				'end_date'   => '2030-07-01',
			),
			array(
				'id'         => 'circuit-last-day',
				'type'       => 'circuit-visit',
				'label'      => 'Second circuit visit',
				'start_date' => '2030-07-14',
				'end_date'   => '2030-07-14',
			),
		);
		$GLOBALS['wpdb'] = $db;

		self::assertSame( array(), Support_Digests::operational_week_states( array() ) );
		self::assertSame( 0, $db->resultCalls );
		$states = Support_Digests::operational_week_states(
			array(
				'week-a' => array(
					'start'   => '2030-07-01',
					'end'     => '2030-07-07',
					'meeting' => '2030-07-04',
					'sunday'  => '2030-07-07',
				),
				'week-b' => array(
					'start'   => '2030-07-08',
					'end'     => '2030-07-14',
					'meeting' => '2030-07-11',
					'sunday'  => '2030-07-14',
				),
			)
		);

		self::assertSame( 1, $db->resultCalls );
		self::assertSame( '2030-07-04', $states['week-a']['nominalMeeting'] );
		self::assertSame( '2030-07-02', $states['week-a']['meeting'] );
		self::assertSame( '2030-07-02', $states['week-a']['effectiveMeeting'] );
		self::assertTrue( $states['week-a']['circuitVisit'] );
		self::assertTrue( $states['week-a']['rescheduled'] );
		self::assertFalse( $states['week-a']['cancelled'] );
		self::assertSame( array( 'First circuit visit' ), $states['week-a']['circuitVisitLabels'] );
		self::assertSame( '2030-07-09', $states['week-b']['meeting'] );
		self::assertSame( array( 'Second circuit visit' ), $states['week-b']['eventLabels'] );
	}

	public function test_operational_projection_ignores_valid_legacy_multibyte_event_notes(): void {
		$db              = new SupportDigestCancellationWpdb();
		$legacy_notes    = str_repeat( '界', 2000 );
		$db->events      = array(
			array(
				'id'                    => 'multibyte-notes-visit',
				'type'                  => 'circuit-visit',
				'label'                 => 'Circuit visit with legacy notes',
				'start_date'            => '2030-07-01',
				'end_date'              => '2030-07-07',
				'notes'                 => $legacy_notes,
				'circuit_overseer_name' => 'Visiting Overseer',
				'service_talk_title'    => 'Remain Spiritually Awake',
				'closing_song_number'   => null,
			),
		);
		$GLOBALS['wpdb'] = $db;

		self::assertGreaterThan( 4000, strlen( $legacy_notes ) );
		$state = Support_Digests::operational_week_states(
			array(
				'week' => array(
					'start'   => '2030-07-01',
					'end'     => '2030-07-07',
					'meeting' => '2030-07-04',
					'sunday'  => '2030-07-07',
				),
			)
		)['week'];

		self::assertTrue( $state['circuitVisit'] );
		self::assertSame( 'Visiting Overseer', $state['circuitVisitProgram']['circuitOverseerName'] );
		self::assertArrayNotHasKey( 'notes', $state['circuitVisitProgram'] );
		self::assertStringNotContainsString( 'notes', $db->lastQuery );
	}

	public function test_legacy_duplicate_circuit_visits_keep_the_deterministic_first_program_and_report_conflict(): void {
		$db              = new SupportDigestCancellationWpdb();
		$db->events      = array(
			array(
				'id'                    => 'visit-a',
				'type'                  => 'circuit-visit',
				'label'                 => 'First stored visit',
				'start_date'            => '2030-07-01',
				'end_date'              => '2030-07-07',
				'circuit_overseer_name' => 'First Overseer',
				'service_talk_title'    => 'First Service Talk',
				'closing_song_number'   => 10,
			),
			array(
				'id'                    => 'visit-b',
				'type'                  => 'circuit-visit',
				'label'                 => 'Second stored visit',
				'start_date'            => '2030-07-01',
				'end_date'              => '2030-07-07',
				'circuit_overseer_name' => 'Second Overseer',
				'service_talk_title'    => 'Second Service Talk',
				'closing_song_number'   => 20,
			),
		);
		$GLOBALS['wpdb'] = $db;

		$state = Support_Digests::operational_week_states(
			array(
				'week' => array(
					'start'   => '2030-07-01',
					'end'     => '2030-07-07',
					'meeting' => '2030-07-04',
					'sunday'  => '2030-07-07',
				),
			)
		)['week'];

		self::assertTrue( $state['circuitVisit'] );
		self::assertTrue( $state['circuitVisitConflict'] );
		self::assertSame( array( 'First stored visit', 'Second stored visit' ), $state['circuitVisitLabels'] );
		self::assertSame( array( 'First stored visit', 'Second stored visit' ), $state['eventLabels'] );
		self::assertSame( 'visit-a', $state['circuitVisitProgram']['id'] );
		self::assertSame( 'First Overseer', $state['circuitVisitProgram']['circuitOverseerName'] );
		self::assertStringContainsString( 'ORDER BY start_date,end_date,id', $db->lastQuery );
	}

	public function test_legacy_multiweek_circuit_visit_reschedules_only_its_starting_week(): void {
		$db         = new SupportDigestCancellationWpdb();
		$db->events = array(
			array(
				'id'         => 'legacy-multiweek-visit',
				'type'       => 'circuit-visit',
				'label'      => 'Legacy circuit visit',
				'start_date' => '2030-07-05',
				'end_date'   => '2030-07-10',
			),
		);
		$GLOBALS['wpdb'] = $db;

		$states = Support_Digests::operational_week_states(
			array(
				'week-a' => array(
					'start'   => '2030-07-01',
					'end'     => '2030-07-07',
					'meeting' => '2030-07-04',
					'sunday'  => '2030-07-07',
				),
				'week-b' => array(
					'start'   => '2030-07-08',
					'end'     => '2030-07-14',
					'meeting' => '2030-07-11',
					'sunday'  => '2030-07-14',
				),
			)
		);

		self::assertTrue( $states['week-a']['rescheduled'] );
		self::assertSame( '2030-07-02', $states['week-a']['meeting'] );
		self::assertFalse( $states['week-b']['circuitVisit'] );
		self::assertFalse( $states['week-b']['rescheduled'] );
		self::assertSame( '2030-07-11', $states['week-b']['meeting'] );
	}

	public function test_cancellation_wins_over_a_circuit_visit_and_reports_both_labels(): void {
		$db         = new SupportDigestCancellationWpdb();
		$db->events = array(
			array(
				'id'         => 'circuit-visit',
				'type'       => 'circuit-visit',
				'label'      => 'Overseer visit',
				'start_date' => '2030-07-01',
				'end_date'   => '2030-07-07',
			),
			array(
				'id'         => 'convention',
				'type'       => 'convention',
				'label'      => 'Regional convention',
				'start_date' => '2030-07-05',
				'end_date'   => '2030-07-07',
			),
		);
		$GLOBALS['wpdb'] = $db;

		$states = Support_Digests::operational_week_states(
			array(
				'week-a' => array(
					'start'   => '2030-07-01',
					'end'     => '2030-07-07',
					'meeting' => '2030-07-04',
					'sunday'  => '2030-07-07',
				),
			)
		);
		$state = $states['week-a'];

		self::assertTrue( $state['cancelled'] );
		self::assertTrue( $state['circuitVisit'] );
		self::assertFalse( $state['rescheduled'] );
		self::assertSame( '2030-07-04', $state['meeting'] );
		self::assertNull( $state['effectiveMeeting'] );
		self::assertSame( array( 'Regional convention' ), $state['cancellingEventLabels'] );
		self::assertSame( array( 'Overseer visit' ), $state['circuitVisitLabels'] );
		self::assertSame( array( 'Overseer visit', 'Regional convention' ), $state['eventLabels'] );
		self::assertSame(
			array( 'week-a' => true ),
			Support_Digests::cancelling_event_keys(
				array(
					'week-a' => array(
						'start'   => '2030-07-01',
						'end'     => '2030-07-07',
						'meeting' => '2030-07-04',
						'sunday'  => '2030-07-07',
					),
				)
			)
		);
		self::assertSame( 1, $db->resultCalls );
	}

	public function test_legacy_circuit_visit_cancellation_setting_only_reschedules(): void {
		$GLOBALS['clm_test_congregation_profile'] = array( 'cancellingEventTypes' => array( 'circuit-visit' ) );
		$db                                      = new SupportDigestCancellationWpdb();
		$db->events                             = array(
			array(
				'id'         => 'legacy-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Legacy configured circuit visit',
				'start_date' => '2030-07-01',
				'end_date'   => '2030-07-07',
			),
		);
		$GLOBALS['wpdb'] = $db;
		$dates           = array(
			'start'   => '2030-07-01',
			'end'     => '2030-07-07',
			'meeting' => '2030-07-04',
			'sunday'  => '2030-07-07',
		);

		$state = Support_Digests::operational_week_states( array( 'week' => $dates ) )['week'];

		self::assertFalse( $state['cancelled'] );
		self::assertTrue( $state['rescheduled'] );
		self::assertSame( '2030-07-02', $state['meeting'] );
		self::assertFalse( Support_Digests::has_cancelling_event( $dates ) );
		self::assertSame( array( 'wp_clm_congregation_events', 'circuit-visit', '2030-07-01', '2030-07-07' ), $db->preparedArgs );
		self::assertSame( 1, $db->resultCalls );
	}

	public function test_operational_event_cache_is_profile_aware_and_explicitly_resettable(): void {
		$db         = new SupportDigestCancellationWpdb();
		$db->events = array(
			array(
				'id'         => 'initial-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Initial visit',
				'start_date' => '2030-07-01',
				'end_date'   => '2030-07-07',
			),
		);
		$GLOBALS['wpdb'] = $db;
		$dates           = array(
			'week' => array(
				'start'   => '2030-07-01',
				'end'     => '2030-07-07',
				'meeting' => '2030-07-04',
				'sunday'  => '2030-07-07',
			),
		);

		self::assertTrue( Support_Digests::operational_week_states( $dates )['week']['rescheduled'] );
		$db->events = array();
		self::assertTrue( Support_Digests::operational_week_states( $dates )['week']['rescheduled'] );
		self::assertSame( 1, $db->resultCalls );

		Support_Digests::reset_operational_week_cache();
		self::assertFalse( Support_Digests::operational_week_states( $dates )['week']['rescheduled'] );
		self::assertSame( 2, $db->resultCalls );

		$db->events = array(
			array(
				'id'         => 'moved-circuit',
				'type'       => 'circuit-visit',
				'label'      => 'Moved visit',
				'start_date' => '2030-07-01',
				'end_date'   => '2030-07-07',
			),
		);
		Support_Digests::reset_operational_week_cache();
		$GLOBALS['clm_test_congregation_profile'] = array( 'circuitVisitMeetingDay' => 'wednesday' );
		self::assertSame( '2030-07-03', Support_Digests::operational_week_states( $dates )['week']['meeting'] );
		self::assertSame( 3, $db->resultCalls );

		$GLOBALS['clm_test_congregation_profile'] = array( 'circuitVisitMeetingDay' => 'monday' );
		self::assertSame( '2030-07-01', Support_Digests::operational_week_states( $dates )['week']['meeting'] );
		self::assertSame( 3, $db->resultCalls );

		$GLOBALS['clm_test_congregation_profile'] = array(
			'circuitVisitMeetingDay' => 'monday',
			'cancellingEventTypes'   => array( 'other' ),
		);
		Support_Digests::operational_week_states( $dates );
		self::assertSame( 4, $db->resultCalls );
		self::assertSame( array( 'wp_clm_congregation_events', 'circuit-visit', 'other', '2030-07-01', '2030-07-07' ), $db->preparedArgs );
	}

	public function test_cancellation_batch_fails_closed_on_database_error(): void {
		$db              = new SupportDigestCancellationWpdb();
		$db->failRead    = true;
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Congregation events could not be checked safely.' );
		Support_Digests::cancelling_event_keys(
			array(
				'week-a' => array(
					'start'   => '2030-07-01',
					'end'     => '2030-07-07',
					'meeting' => '2030-07-04',
					'sunday'  => '2030-07-07',
				),
			)
		);
	}

	public function test_cancellation_batch_rejects_an_incomplete_event_overflow(): void {
		$db         = new SupportDigestCancellationWpdb();
		$db->events = array_fill(
			0,
			1001,
			array(
				'id'         => 'event-overflow',
				'type'       => 'convention',
				'label'      => 'Overflow convention',
				'start_date' => '2030-07-03',
				'end_date'   => '2030-07-05',
			)
		);
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Congregation event history is too large' );
		Support_Digests::cancelling_event_keys(
			array(
				'week-a' => array(
					'start'   => '2030-07-01',
					'end'     => '2030-07-07',
					'meeting' => '2030-07-04',
					'sunday'  => '2030-07-07',
				),
			)
		);
	}

	public function test_operational_projection_rejects_too_many_or_noncanonical_weeks(): void {
		$valid = array(
			'start'   => '2030-07-01',
			'end'     => '2030-07-07',
			'meeting' => '2030-07-04',
			'sunday'  => '2030-07-07',
		);

		try {
			Support_Digests::operational_week_states( array_fill( 0, 1001, $valid ) );
			self::fail( 'An unbounded operational projection must fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'Too many meeting weeks', $error->getMessage() );
		}

		$GLOBALS['wpdb'] = new SupportDigestCancellationWpdb();
		try {
			Support_Digests::operational_week_states(
				array(
					'bad-week' => array(
						'start'   => '2030-07-02',
						'end'     => '2030-07-08',
						'meeting' => '2030-07-04',
						'sunday'  => '2030-07-07',
					),
				)
			);
			self::fail( 'A non-Monday operational week must fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'Meeting-week dates are invalid', $error->getMessage() );
		}
	}

	public function test_operational_projection_rejects_malformed_authoritative_event_rows(): void {
		$db         = new SupportDigestCancellationWpdb();
		$db->events = array(
			array(
				'id'         => 'bad-event',
				'type'       => 'circuit-visit',
				'label'      => 'Invalid range',
				'start_date' => '2030-07-06',
				'end_date'   => '2030-07-05',
			),
		);
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'invalid date ranges' );
		Support_Digests::operational_week_states(
			array(
				'week-a' => array(
					'start'   => '2030-07-01',
					'end'     => '2030-07-07',
					'meeting' => '2030-07-04',
					'sunday'  => '2030-07-07',
				),
			)
		);
	}

	public function test_message_uses_stable_roles_marks_gaps_and_strips_formatting_controls(): void {
		$compose = new ReflectionMethod( Support_Digests::class, 'compose' );
		$compose->setAccessible( true );
		$result = $compose->invoke(
			null,
			array(
				'id'        => 'week-1',
				'week_date' => 'JULY 2',
			),
			array(
				'start'   => '2026-06-29',
				'end'     => '2026-07-05',
				'meeting' => '2026-07-02',
				'sunday'  => '2026-07-05',
			),
			array(
				'hallAttendant'     => "Jo*ash \u{202E}Raj_in",
				'parkingAttendant1' => 'One Person',
				'parkingAttendant2' => 'Two Person',
				'rovingMicLeft'     => 'Left Person',
				'rovingMicRight'    => 'Right Person',
				'platform'          => 'Platform Person',
				'soundControl1'     => 'Sound Person',
			),
			array( 'security', 'sound' ),
			array(
				'midweekCancelled' => false,
				'weekendCancelled' => false,
			)
		);

		$message = $result['message'];
		self::assertStringContainsString( '*SECURITY*', $message );
		self::assertStringContainsString( '*MICROPHONES & SOUND*', $message );
		self::assertLessThan( strpos( $message, '*MICROPHONES & SOUND*' ), strpos( $message, '*SECURITY*' ) );
		self::assertStringContainsString( 'Jo ash Raj in', $message );
		self::assertStringNotContainsString( "\u{202E}", $message );
		self::assertStringContainsString( 'Sound operator 2: UNASSIGNED', $message );
		self::assertStringContainsString( 'REVIEW REQUIRED', $message );
		self::assertFalse( $result['complete'] );
		self::assertSame( 7, $result['assigned'] );
		self::assertSame( 8, $result['total'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $result['contentHash'] );
		self::assertStringNotContainsString( 'Sound operator', $result['sections'][0]['message'] );
		self::assertStringNotContainsString( 'Hall attendant', $result['sections'][1]['message'] );
	}

	public function test_message_retains_saved_disabled_roles_with_a_clear_label(): void {
		$GLOBALS['clm_test_congregation_profile']['supportRoles'] = array(
			'hallAttendant' => array(
				'label'         => 'Lobby steward',
				'enabled'       => false,
				'approvalField' => 'is_approved_hall_attendant',
				'kind'          => 'hall',
				'section'       => 'security',
				'genders'       => array( 'M', 'F' ),
				'meetingScope'  => 'both',
				'cooldownWeeks' => 2,
			),
			'platform'      => array(
				'label'         => 'Stage attendant',
				'enabled'       => true,
				'approvalField' => 'is_approved_platform',
				'kind'          => 'platform',
				'section'       => 'sound',
				'genders'       => array( 'M' ),
				'meetingScope'  => 'midweek',
				'cooldownWeeks' => 1,
			),
		);
		$compose = new ReflectionMethod( Support_Digests::class, 'compose' );
		$result  = $compose->invoke(
			null,
			array(
				'id'        => 'week-1',
				'week_date' => 'JULY 2',
			),
			array(
				'start'   => '2026-06-29',
				'end'     => '2026-07-05',
				'meeting' => '2026-07-02',
				'sunday'  => '2026-07-05',
			),
			array(
				'hallAttendant' => 'Legacy Person',
				'platform'      => 'Current Person',
			),
			array( 'security', 'sound' ),
			array(
				'midweekCancelled' => false,
				'weekendCancelled' => false,
			)
		);

		self::assertSame( 2, $result['assigned'] );
		self::assertSame( 2, $result['total'] );
		self::assertSame( 'Lobby steward (disabled)', $result['sections'][0]['rows'][0]['label'] );
		self::assertSame( 'Legacy Person', $result['sections'][0]['rows'][0]['name'] );
		self::assertSame( 'Stage attendant', $result['sections'][1]['rows'][0]['label'] );
		self::assertSame( 'Current Person', $result['sections'][1]['rows'][0]['name'] );
		self::assertStringContainsString( 'Lobby steward (disabled): Legacy Person', $result['message'] );
	}

	public function test_snapshot_exposes_removed_roles_and_cannot_report_them_complete(): void {
		$rows = array();
		foreach (
			array(
				'hallAttendant',
				'parkingAttendant1',
				'parkingAttendant2',
				'rovingMicLeft',
				'rovingMicRight',
				'platform',
				'soundControl1',
				'soundControl2',
				'removedCustomRole',
			) as $index => $role
		) {
			$rows[] = array(
				'role'       => $role,
				'first_name' => 'Person',
				'last_name'  => (string) ( $index + 1 ),
			);
		}
		$GLOBALS['wpdb'] = new SupportDigestSnapshotWpdb( $rows );

		$result = Support_Digests::load_snapshot( 'week-1', array( 'security', 'sound' ) );

		self::assertSame( 9, $result['assigned'] );
		self::assertSame( 9, $result['total'] );
		self::assertFalse( $result['complete'] );
		self::assertSame( 'removed', $result['sections'][2]['key'] );
		self::assertSame( 'Removed roles', $result['sections'][2]['label'] );
		self::assertSame( 'removedCustomRole', $result['sections'][2]['rows'][0]['role'] );
		self::assertSame( 'Person 9', $result['sections'][2]['rows'][0]['name'] );
		self::assertTrue( $result['sections'][2]['rows'][0]['removedRole'] );
		self::assertStringContainsString( 'removedCustomRole (removed from configuration): Person 9', $result['message'] );
		self::assertStringContainsString( 'REVIEW REQUIRED: This roster contains duties whose role configuration was removed.', $result['message'] );
	}

	public function test_a_message_with_a_name_that_waits_to_be_published_says_so_on_top(): void {
		$rows = static fn( string ...$waiting ): array => array_map(
			static fn( string $role ): array => array(
				'role'       => $role,
				'is_draft'   => in_array( $role, $waiting, true ) ? '1' : '0',
				'first_name' => 'Person',
				'last_name'  => $role,
			),
			array( 'hallAttendant', 'platform' )
		);
		$read = static function ( array $rows ): array {
			$GLOBALS['wpdb'] = new SupportDigestSnapshotWpdb( $rows );
			return Support_Digests::load_snapshot( 'week-1', array( 'security', 'sound' ) );
		};

		$published = $read( $rows() );
		self::assertStringStartsWith( '*', $published['message'] );
		self::assertStringNotContainsString( 'Draft', wp_json_encode( $published['sections'] ) );
		self::assertArrayNotHasKey( 'draft', $published['sections'][0]['rows'][0] );

		$draft = $read( $rows( 'platform' ) );
		self::assertSame( "Draft, not published yet\n\n" . $published['message'], $draft['message'] );
		// The block without a waiting name can be sent by itself as it is.
		self::assertSame( $published['sections'][0], $draft['sections'][0] );
		self::assertStringStartsWith( 'Draft, not published yet', $draft['sections'][1]['message'] );
		self::assertSame( array( 'platform' ), array_column( array_filter( $draft['sections'][1]['rows'], static fn( array $row ): bool => ! empty( $row['draft'] ) ), 'role' ) );
	}

	public function test_snapshot_finds_legacy_delivery_after_operational_date_changes(): void {
		$delivery = array(
			'recipient_user_id' => 42,
			'section_keys' => 'security',
			'state' => 'sent',
			'sent_at' => '2030-07-01 08:00:00',
			'content_hash' => str_repeat( 'a', 64 ),
		);
		$wpdb = new SupportDigestSnapshotWpdb( array(), $delivery );
		$GLOBALS['wpdb'] = $wpdb;

		$result = Support_Digests::load_snapshot( 'week-1', array( 'security' ) );

		self::assertSame( 'sent', $result['delivery']['state'] );
		self::assertStringContainsString( 'object_id = %s', $wpdb->notificationQuery );
		self::assertStringNotContainsString( 'occurrence_date =', $wpdb->notificationQuery );
	}

	public function test_stored_digest_metadata_distinguishes_absence_from_corruption(): void {
		$sections = new ReflectionMethod( Support_Digests::class, 'stored_sections' );
		self::assertSame( array(), $sections->invoke( null, null ) );
		self::assertSame( array(), $sections->invoke( null, '' ) );
		self::assertSame( array( 'security', 'sound' ), $sections->invoke( null, 'sound,security' ) );
		try {
			$sections->invoke( null, 'security,unknown' );
			self::fail( 'Expected malformed stored digest sections to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'stored support-digest sections', $error->getMessage() );
		}

		$recipient = new ReflectionMethod( Support_Digests::class, 'stored_recipient_id' );
		$GLOBALS['wpdb'] = new SupportDigestStoredValueWpdb( null );
		self::assertSame( 0, $recipient->invoke( null ) );
		foreach ( array( '0' => 0, '42' => 42 ) as $stored => $expected ) {
			$GLOBALS['wpdb'] = new SupportDigestStoredValueWpdb( (string) $stored );
			self::assertSame( $expected, $recipient->invoke( null ) );
		}
		$GLOBALS['wpdb'] = new SupportDigestStoredValueWpdb( '{"not":"an id"}' );
		try {
			$recipient->invoke( null );
			self::fail( 'Expected malformed stored recipient metadata to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'stored digest recipient', $error->getMessage() );
		}
	}

	public function test_recipient_requires_mail_capabilities_and_every_active_group_scope(): void {
		$user                          = new WP_User(
			42,
			array(),
			array(
				Capabilities::ACCESS_CONSOLE        => true,
				Capabilities::MANAGE_SUPPORT_ROSTER => true,
			)
		);
		$user->user_email              = 'overseer@example.test';
		$user->display_name            = 'Support Overseer';
		$user->user_login              = 'support.overseer';
		$GLOBALS['clm_test_users'][42] = $user;
		$GLOBALS['wpdb']               = new SupportDigestRecipientWpdb( array( 1, 2 ), array( 1, 2 ) );

		$recipient = Support_Digests::recipient( 42 );
		self::assertSame( 42, $recipient['id'] );
		self::assertSame( 'overseer@example.test', $recipient['email'] );
		self::assertSame( 'support.overseer', $recipient['userLogin'] );

		$GLOBALS['wpdb'] = new SupportDigestRecipientWpdb( array( 1, 2 ), array( 1 ) );
		self::assertNull( Support_Digests::recipient( 42 ) );

		$GLOBALS['wpdb'] = new SupportDigestRecipientWpdb( array( 1, 2 ), array( 1, 2 ) );
		$GLOBALS['clm_test_user_can_overrides'][42][ Capabilities::MANAGE_SUPPORT_ROSTER ] = false;
		self::assertNull( Support_Digests::recipient( 42 ) );
	}

	public function test_an_overseer_whose_participant_has_left_is_not_a_recipient(): void {
		$user                          = new WP_User(
			42,
			array(),
			array(
				Capabilities::ACCESS_CONSOLE        => true,
				Capabilities::MANAGE_SUPPORT_ROSTER => true,
			)
		);
		$user->user_email              = 'overseer@example.test';
		$user->display_name            = 'Support Overseer';
		$user->user_login              = 'support.overseer';
		$GLOBALS['clm_test_users'][42] = $user;

		// The test clock's today is 2030-01-01; the last day itself still counts.
		$GLOBALS['wpdb'] = new SupportDigestRecipientWpdb( array( 1 ), array( 1 ), array( 'active' => 1, 'leave_date' => '2030-01-01' ) );
		self::assertSame( 42, Support_Digests::recipient( 42 )['id'] ?? null );
		$GLOBALS['wpdb'] = new SupportDigestRecipientWpdb( array( 1 ), array( 1 ), array( 'active' => 1, 'leave_date' => '2029-12-31' ) );
		self::assertNull( Support_Digests::recipient( 42 ) );
		$GLOBALS['wpdb'] = new SupportDigestRecipientWpdb( array( 1 ), array( 1 ), array( 'active' => 0, 'leave_date' => null ) );
		self::assertNull( Support_Digests::recipient( 42 ) );
		// The Settings list follows the same rule.
		self::assertSame( array(), array_column( Support_Digests::recipient_options(), 'id' ) );
		$GLOBALS['wpdb'] = new SupportDigestRecipientWpdb( array( 1 ), array( 1 ), array( 'active' => 1, 'leave_date' => null ) );
		self::assertSame( array( 42 ), array_column( Support_Digests::recipient_options(), 'id' ) );
	}

	public function test_preview_refuses_an_overseer_without_every_active_group_scope(): void {
		// A single-group overseer holds clm_manage_support_roster but is scoped to
		// only group 1 while groups 1 and 2 are active. Previewing the digest would
		// otherwise expose group 2's participant names, so it must fail closed
		// before any roster is read.
		$user                          = new WP_User(
			42,
			array(),
			array(
				Capabilities::ACCESS_CONSOLE        => true,
				Capabilities::MANAGE_SUPPORT_ROSTER => true,
			)
		);
		$user->user_email              = 'partial@example.test';
		$GLOBALS['clm_test_users'][42] = $user;
		$GLOBALS['clm_test_current_user_id'] = 42;
		$GLOBALS['wpdb']               = new SupportDigestRecipientWpdb( array( 1, 2 ), array( 1 ) );

		try {
			Support_Digests::preview( array( 'weekId' => 'week-1', 'sections' => array( 'security' ) ) );
			self::fail( 'preview() must reject an overseer lacking whole-congregation scope.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
			self::assertSame( 'forbidden', $error->error_code() );
		}
	}

	public function test_sensitive_recipient_options_identify_the_exact_wordpress_destination(): void {
		$user                         = new WP_User(
			7,
			array(),
			array(
				Capabilities::ACCESS_CONSOLE        => true,
				Capabilities::MANAGE_SUPPORT_ROSTER => true,
			)
		);
		$user->user_email             = 'private@example.test';
		$user->display_name           = 'Named Overseer';
		$user->user_login             = 'named.overseer';
		$GLOBALS['clm_test_users'][7] = $user;
		$GLOBALS['wpdb']              = new SupportDigestRecipientWpdb( array( 1 ), array( 1 ) );

		self::assertSame(
			array(
				array(
					'id'          => 7,
					'displayName' => 'Named Overseer',
					'userLogin'   => 'named.overseer',
					'email'       => 'private@example.test',
				),
			),
			Support_Digests::recipient_options()
		);
	}

	public function test_assignment_read_failure_cannot_become_an_unassigned_digest(): void {
		$GLOBALS['wpdb'] = new SupportDigestReadFailureWpdb('assignments');

		$this->expectException(RuntimeException::class);
		Support_Digests::load_snapshot('week-1', array('security'));
	}

	public function test_cancellation_read_failure_cannot_become_a_sendable_digest(): void {
		$GLOBALS['wpdb'] = new SupportDigestReadFailureWpdb('events');

		$this->expectException(RuntimeException::class);
		Support_Digests::load_snapshot('week-1', array('security'));
	}

	public function test_due_week_lookup_fails_closed_on_database_error(): void {
		$GLOBALS['wpdb'] = new SupportDigestReadFailureWpdb('weeks');

		$this->expectException(RuntimeException::class);
		Support_Digests::week_for_meeting_date('2030-01-10');
	}
}

final class SupportDigestCancellationWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public string $lastQuery = '';
	public int $resultCalls = 0;
	public bool $failRead = false;
	/** @var list<array<string,mixed>> */
	public array $events = array(
		array(
			'id'         => 'event-1',
			'type'       => 'convention',
			'label'      => 'Test convention',
			'start_date' => '2030-07-13',
			'end_date'   => '2030-07-13',
		),
	);
	/** @var list<mixed> */
	public array $preparedArgs = array();

	public function prepare( string $query, mixed ...$args ): string {
		$this->preparedArgs = $args;
		return $query;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, string $output ): ?array {
		unset( $output );
		$this->lastQuery = $query;
		++$this->resultCalls;
		if ( $this->failRead ) {
			$this->last_error = 'forced cancellation read failure';
			return null;
		}
		return $this->events;
	}
}

final class SupportDigestRecipientWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';

	/** @param list<int> $activeGroups @param list<int> $scopedGroups */
	/** @param array<string,mixed>|null $link Linked participant's active flag and leave date, or null when unlinked. */
	public function __construct(
		private readonly array $activeGroups,
		private readonly array $scopedGroups,
		private readonly ?array $link = null
	) {}

	public function prepare( string $query, mixed ...$args ): string {
		unset( $args );
		return $query;
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		return str_contains( $query, 'og.group_id' ) ? $this->scopedGroups : $this->activeGroups;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		return str_contains( $query, 'p.leave_date FROM' ) ? $this->link : null;
	}
}

final class SupportDigestReadFailureWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';

	public function __construct(private readonly string $failure) {}

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output): ?array {
		unset($query, $output);
		return array(
			'id' => 'week-1',
			'week_date' => 'JANUARY 10',
			'month' => 1,
			'year' => 2030,
		);
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results(string $query, string $output): ?array {
		unset($output);
		if (
			'weeks' === $this->failure
			|| ( 'assignments' === $this->failure && str_contains( $query, 'sa.role' ) )
			|| ( 'events' === $this->failure && str_contains( $query, 'SELECT id,type,label,start_date,end_date' ) )
		) {
			$this->last_error = 'forced read failure';
			return null;
		}
		return array();
	}
}

final class SupportDigestSnapshotWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public string $notificationQuery = '';
	private int $rowCalls = 0;
	private int $resultCalls = 0;

	/**
	 * @param list<array<string,string>> $assignments
	 * @param array<string,mixed>|null   $delivery
	 */
	public function __construct(
		private readonly array $assignments,
		private readonly ?array $delivery = null
	) {}

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output): ?array {
		unset($output);
		++$this->rowCalls;
		if (1 === $this->rowCalls) {
			return array(
				'id' => 'week-1',
				'week_date' => 'JULY 4',
				'month' => 7,
				'year' => 2030,
			);
		}
		$this->notificationQuery = $query;
		return $this->delivery;
	}

	/** @return list<array<string,string>> */
	public function get_results(string $query, string $output): array {
		unset($output);
		++$this->resultCalls;
		return str_contains( $query, 'sa.role' ) ? $this->assignments : array();
	}

	public function get_var(string $query): mixed {
		unset($query);
		return null;
	}
}

final class SupportDigestStoredValueWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';

	public function __construct(private readonly ?string $value) {}

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	public function get_var(string $query): ?string {
		unset($query);
		return $this->value;
	}
}
