<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;

final class SundayAssignmentFoundationTest extends TestCase {
	private mixed $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	public function test_schema_adds_opt_in_sunday_eligibility_and_nullable_talk_roles(): void {
		$install = new ReflectionMethod( Installer::class, 'install_schema' );
		try {
			$install->invoke( null );
			self::fail( 'The test dbDelta capture did not stop schema installation.' );
		} catch ( ReflectionException $exception ) {
			throw $exception;
		} catch ( Throwable $exception ) {
			self::assertSame( 'clm-test-dbdelta-captured', $exception->getMessage() );
		}

		$statements = $GLOBALS['clm_test_dbdelta_queries'] ?? null;
		self::assertIsArray( $statements );
		$manifest_method = new ReflectionMethod( Installer::class, 'schema_manifest_from_statements' );
		$manifest        = $manifest_method->invoke( null, $statements );
		$participants    = $manifest['wp_clm_participants']['columnContracts'];
		$talks           = $manifest['wp_clm_public_talks'];

		foreach ( array( 'is_approved_sunday_chairman', 'is_approved_watchtower_reader' ) as $column ) {
			self::assertSame( '0', $participants[ $column ]['default'] );
			self::assertFalse( $participants[ $column ]['nullable'] );
			self::assertTrue( $participants[ $column ]['unsigned'] );
		}
		self::assertSame( '0', $participants['is_approved_what_would_you_say']['default'] );
		self::assertFalse( $participants['is_approved_what_would_you_say']['nullable'] );
		self::assertTrue( $participants['is_approved_what_would_you_say']['unsigned'] );
		foreach ( array( 'chairman_participant_id', 'watchtower_reader_participant_id', 'opening_prayer_participant_id', 'closing_prayer_participant_id' ) as $column ) {
			self::assertTrue( $talks['columnContracts'][ $column ]['nullable'] );
			self::assertSame(
				array( 'unique' => false, 'columns' => array( $column ) ),
				$talks['indexes'][ $column ]
			);
		}

		$source = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertMatchesRegularExpression(
			"/'public_talks'\\s+=> array\\( 'id', 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id', 'opening_prayer_participant_id', 'closing_prayer_participant_id', 'speaker_payload_key_id', 'media_id', 'confirmation_key_id', 'outline_id', 'visiting_speaker_id' \\)/",
			$source
		);
	}

	public function test_new_participant_approvals_default_false_and_shape_independently(): void {
		$validated = new ReflectionMethod( Participants::class, 'validated' );
		$data      = $validated->invoke(
			null,
			array(
				'firstName' => 'Test',
				'lastName'  => 'Brother',
				'gender'    => 'M',
			),
			true
		);
		self::assertSame( 0, $data['is_approved_sunday_chairman'] );
		self::assertSame( 0, $data['is_approved_watchtower_reader'] );
		self::assertSame( 0, $data['is_approved_what_would_you_say'] );

		$shape = new ReflectionMethod( Participants::class, 'shape_summary' );
		$row   = array(
			'id'                              => 'participant-1',
			'group_id'                        => 1,
			'first_name'                      => 'Test',
			'last_name'                       => 'Brother',
			'gender'                          => 'M',
			'rating'                          => 3,
			'is_approved_chairman'            => 1,
			'is_approved_reader'              => 1,
			'is_approved_sunday_chairman'     => 0,
			'is_approved_watchtower_reader'   => 1,
			'is_approved_what_would_you_say'  => 1,
			'recommendation_percentage'       => 100,
		);
		$summary = $shape->invoke( null, $row );

		self::assertTrue( $summary['isApprovedChairman'] );
		self::assertFalse( $summary['isApprovedSundayChairman'] );
		self::assertTrue( $summary['isApprovedReader'] );
		self::assertTrue( $summary['isApprovedWatchtowerReader'] );
		self::assertTrue( $summary['isApprovedWhatWouldYouSay'] );
	}

	public function test_bible_reading_and_student_talk_approvals_are_male_only(): void {
		$validated = new ReflectionMethod( Participants::class, 'validated' );
		$base      = array(
			'firstName' => 'Test',
			'lastName'  => 'Student',
			'gender'    => 'F',
		);

		$this->assert_domain_error(
			static fn() => $validated->invoke( null, $base + array( 'isApprovedBibleReading' => true ), true ),
			'male_only_student_approval'
		);
		$this->assert_domain_error(
			static fn() => $validated->invoke( null, $base + array( 'isApprovedTalk' => true ), true ),
			'male_only_student_approval'
		);

		$female_student = $validated->invoke(
			null,
			$base + array(
				'isApprovedConversation'      => true,
				'isApprovedFollowUp'          => true,
				'isApprovedMakingDisciples'   => true,
				'isApprovedExplainingBeliefs' => true,
			),
			true
		);
		self::assertSame( 1, $female_student['is_approved_conversation'] );
		self::assertSame( 1, $female_student['is_approved_follow_up'] );
		self::assertSame( 1, $female_student['is_approved_making_disciples'] );
		self::assertSame( 1, $female_student['is_approved_explaining_beliefs'] );

		$this->assert_domain_error(
			static fn() => $validated->invoke(
				null,
				array( 'gender' => 'F' ),
				false,
				array( 'gender' => 'M', 'is_approved_bible_reading' => 1, 'is_approved_talk' => 0 )
			),
			'male_only_student_approval'
		);
	}

	public function test_what_would_you_say_approval_requires_an_appointed_brother(): void {
		$validated = new ReflectionMethod( Participants::class, 'validated' );
		$base      = array(
			'firstName' => 'Test',
			'lastName'  => 'Brother',
			'gender'    => 'M',
		);

		$this->assert_domain_error(
			static fn() => $validated->invoke( null, $base + array( 'isApprovedWhatWouldYouSay' => true ), true ),
			'appointed_servant_only_approval'
		);
		$elder = $validated->invoke(
			null,
			$base + array( 'isElder' => true, 'isApprovedWhatWouldYouSay' => true ),
			true
		);
		$ministerial_servant = $validated->invoke(
			null,
			$base + array( 'isMinisterialServant' => true, 'isApprovedWhatWouldYouSay' => true ),
			true
		);
		self::assertSame( 1, $elder['is_approved_what_would_you_say'] );
		self::assertSame( 1, $ministerial_servant['is_approved_what_would_you_say'] );

		$this->assert_domain_error(
			static fn() => $validated->invoke(
				null,
				array( 'gender' => 'F' ),
				false,
				array( 'gender' => 'M', 'is_elder' => 1, 'is_ministerial_servant' => 0, 'is_approved_what_would_you_say' => 1 )
			),
			'appointed_servant_only_approval'
		);
		$this->assert_domain_error(
			static fn() => $validated->invoke(
				null,
				array( 'isElder' => false ),
				false,
				array( 'gender' => 'M', 'is_elder' => 1, 'is_ministerial_servant' => 0, 'is_approved_what_would_you_say' => 1 )
			),
			'appointed_servant_only_approval'
		);
		$cleared = $validated->invoke(
			null,
			array( 'isElder' => false, 'isApprovedWhatWouldYouSay' => false ),
			false,
			array( 'gender' => 'M', 'is_elder' => 1, 'is_ministerial_servant' => 0, 'is_approved_what_would_you_say' => 1 )
		);
		self::assertSame( 0, $cleared['is_elder'] );
		self::assertSame( 0, $cleared['is_approved_what_would_you_say'] );
	}

	public function test_participant_dependencies_cover_every_public_talk_role(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' );
		foreach ( array( 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id', 'opening_prayer_participant_id', 'closing_prayer_participant_id' ) as $column ) {
			self::assertGreaterThanOrEqual( 2, substr_count( $source, "array( 'public_talks', '{$column}' )" ) );
		}
		self::assertStringContainsString( 'is_approved_sunday_chairman', $source );
		self::assertStringContainsString( 'is_approved_watchtower_reader', $source );
	}

	public function test_exact_date_availability_honors_only_the_requested_meeting_day(): void {
		$participant                                = array(
			'join_date'    => '2030-01-01',
			'leave_date'   => '2030-12-31',
			'away_periods' => wp_json_encode(
				array(
					array(
						'start' => '2030-07-07',
						'end'   => '2030-07-07',
						'days'  => 'thursday',
					),
				)
			),
		);

		self::assertTrue( Schedule::available_on_date_for_rules( $participant, '2030-07-07', 'sunday' ) );
		$participant['away_periods'] = str_replace( 'thursday', 'sunday', (string) $participant['away_periods'] );
			self::assertFalse( Schedule::available_on_date_for_rules( $participant, '2030-07-07', 'sunday' ) );
			self::assertTrue( Schedule::available_on_date_for_rules( $participant, '2030-07-07', 'thursday' ) );
			self::assertTrue( Schedule::available_on_date_for_rules( $participant, '2030-07-07', 'midweek' ) );
			self::assertFalse( Schedule::available_on_date_for_rules( $participant, '2030-02-30', 'sunday' ) );
			self::assertFalse( Schedule::available_on_date_for_rules( $participant, '2030-07-07', 'weekend' ) );
		}

	public function test_existing_week_availability_still_checks_thursday_and_optional_sunday(): void {
		$week        = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 4',
			'month'     => 7,
			'year'      => 2030,
		);
		$participant = array(
			'away_periods' => '[{"start":"2030-07-07","end":"2030-07-07","days":"sunday"}]',
		);

		self::assertTrue( Schedule::available_for_rules( $participant, $week, false ) );
			self::assertFalse( Schedule::available_for_rules( $participant, $week, true ) );
		}

	public function test_configured_weekend_day_controls_availability_and_public_talk_structure(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay' => 'tuesday',
			'weekendMeetingDay' => 'saturday',
		);
		$week = array(
			'id'        => 'week-configured',
			'week_date' => 'JULY 1-7',
			'month'     => 7,
			'year'      => 2030,
		);
		$participant = array(
			'away_periods' => '[{"start":"2030-07-06","end":"2030-07-06","days":"weekend"}]',
		);

		self::assertTrue( Schedule::available_for_rules( $participant, $week, false ) );
		self::assertFalse( Schedule::available_for_rules( $participant, $week, true ) );

		$is_weekend = new ReflectionMethod( Public_Talks::class, 'is_weekend_date' );
		self::assertTrue( $is_weekend->invoke( null, '2030-07-06' ) );
		self::assertFalse( $is_weekend->invoke( null, '2030-07-07' ) );
	}

	public function test_sunday_roles_have_independent_appointment_and_availability_rules(): void {
		$eligible    = new ReflectionMethod( Public_Talks::class, 'eligible_internal_assignment' );
		$participant = array(
			'active'                            => 1,
			'gender'                            => 'M',
			'is_elder'                          => 0,
			'is_ministerial_servant'            => 1,
			'is_approved_chairman'              => 1,
			'is_approved_sunday_chairman'       => 0,
			'is_approved_reader'                => 1,
			'is_approved_watchtower_reader'     => 0,
			'join_date'                         => '2030-01-01',
			'leave_date'                        => '2030-12-31',
			'away_periods'                      => '[]',
		);

		self::assertFalse( $eligible->invoke( null, $participant, 'chairman', '2030-07-07' ) );
		$participant['is_approved_sunday_chairman'] = 1;
		self::assertTrue( $eligible->invoke( null, $participant, 'chairman', '2030-07-07' ) );
		$participant['is_ministerial_servant'] = 0;
		self::assertFalse( $eligible->invoke( null, $participant, 'chairman', '2030-07-07' ) );
		$participant['is_elder'] = 1;
		$participant['gender']   = 'F';
		self::assertFalse( $eligible->invoke( null, $participant, 'chairman', '2030-07-07' ) );

		$participant['is_approved_watchtower_reader'] = 1;
		self::assertTrue( $eligible->invoke( null, $participant, 'watchtower_reader', '2030-07-07' ) );
		$participant['away_periods'] = '[{"start":"2030-07-07","end":"2030-07-07","days":"sunday"}]';
		self::assertFalse( $eligible->invoke( null, $participant, 'watchtower_reader', '2030-07-07' ) );
	}

	public function test_local_speakers_require_an_elder_or_ministerial_servant_appointment(): void {
		$eligible    = new ReflectionMethod( Public_Talks::class, 'eligible_local_speaker' );
		$participant = array(
			'active'                  => 1,
			'is_elder'                => 0,
			'is_ministerial_servant'  => 0,
			'join_date'               => '2030-01-01',
			'leave_date'              => '2030-12-31',
			'away_periods'            => '[]',
		);

		self::assertFalse( $eligible->invoke( null, $participant, null, true ) );
		$participant['is_ministerial_servant'] = 1;
		self::assertTrue( $eligible->invoke( null, $participant, null, true ) );
		$participant['is_ministerial_servant'] = 0;
		$participant['is_elder']                = 1;
		self::assertTrue( $eligible->invoke( null, $participant, '2030-07-07', true ) );
		$participant['away_periods'] = '[{"start":"2030-07-07","end":"2030-07-07","days":"sunday"}]';
		self::assertFalse( $eligible->invoke( null, $participant, '2030-07-07', true ) );
		$participant['active'] = 0;
		self::assertFalse( $eligible->invoke( null, $participant, null, true ) );

		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talks.php' );
		self::assertGreaterThanOrEqual( 2, substr_count( $source, 'self::eligible_local_speaker(' ) );
	}

	public function test_cancelled_talk_replacement_enforces_speaker_appointment_without_rechecking_retained_speaker(): void {
		$original_user_id = $GLOBALS['clm_test_current_user_id'];
		$user_id          = 9882;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array(), array( 'clm_manage_public_talks' => true ) );
		$GLOBALS['clm_test_current_user_id']    = $user_id;

		$participant = array(
			'id'                        => 'ordinary-participant',
			'group_id'                  => 1,
			'active'                    => 1,
			'is_elder'                  => 0,
			'is_ministerial_servant'    => 0,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => '[]',
			'private_payload_encrypted' => null,
		);
		$state = array(
			'id'                               => 'cancelled-talk',
			'date'                             => '2030-07-07',
			'status'                           => 'cancelled',
			'is_local'                         => 1,
			'speaker_participant_id'           => 'ordinary-participant',
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
		);
		$validate = new ReflectionMethod( Public_Talks::class, 'assert_internal_assignments_valid' );

		try {
			$db              = new SundayAssignmentWpdb();
			$db->column_sets = array( array( 1 ) );
			$db->row_sets    = array( $participant );
			$GLOBALS['wpdb'] = $db;
			self::assertSame( $participant['id'], $validate->invoke( null, $state, false, false, false )['id'] );

			$db              = new SundayAssignmentWpdb();
			$db->row_sets    = array( $participant );
			$GLOBALS['wpdb'] = $db;
			$this->assert_domain_error(
				static fn() => $validate->invoke( null, $state, false, false, true ),
				'talk_speaker_ineligible'
			);
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			unset( $GLOBALS['clm_test_users'][ $user_id ] );
		}
	}

	public function test_public_talk_assignment_structure_rejects_unlinked_local_weekday_and_duplicate_people(): void {
		$validate = new ReflectionMethod( Public_Talks::class, 'assert_internal_assignment_structure' );
		$base     = array(
			'date'                             => '2030-07-07',
			'is_local'                         => 1,
			'speaker_participant_id'           => 'speaker-1',
			'chairman_participant_id'          => 'chairman-1',
			'watchtower_reader_participant_id' => 'reader-1',
		);

		$validate->invoke( null, $base, false );
		$this->assert_domain_error(
			static fn() => $validate->invoke( null, array_replace( $base, array( 'speaker_participant_id' => '' ) ), false ),
			'local_speaker_required'
		);
		$this->assert_domain_error(
			static fn() => $validate->invoke( null, array_replace( $base, array( 'date' => '2030-07-08' ) ), false ),
			'talk_assignment_not_sunday'
		);
		$this->assert_domain_error(
			static fn() => $validate->invoke( null, array_replace( $base, array( 'watchtower_reader_participant_id' => 'chairman-1' ) ), false ),
			'talk_assignment_conflict'
		);
		$this->assert_domain_error(
			static fn() => $validate->invoke( null, array_replace( $base, array( 'is_local' => 0 ) ), false ),
			'visiting_speaker_link'
		);
	}

	public function test_partial_updates_revalidate_only_when_assignment_state_or_reactivation_changes(): void {
		$revalidate      = new ReflectionMethod( Public_Talks::class, 'internal_assignments_require_revalidation' );
		$speaker_changed = new ReflectionMethod( Public_Talks::class, 'local_speaker_assignment_changed' );
		$current         = array(
			'date'                             => '2030-07-07',
			'is_local'                         => 1,
			'speaker_participant_id'           => 'speaker-1',
			'chairman_participant_id'          => 'chairman-1',
			'watchtower_reader_participant_id' => 'reader-1',
			'status'                           => 'planned',
		);

		self::assertFalse( $revalidate->invoke( null, $current, array( 'title' => 'Updated title' ) ) );
		self::assertFalse( $revalidate->invoke( null, $current, array( 'chairman_participant_id' => 'chairman-1' ) ) );
		self::assertTrue( $revalidate->invoke( null, $current, array( 'date' => '2030-07-14' ) ) );
		self::assertTrue( $revalidate->invoke( null, $current, array( 'chairman_participant_id' => 'chairman-2' ) ) );
		$current['status'] = 'cancelled';
		self::assertTrue( $revalidate->invoke( null, $current, array( 'status' => 'planned' ) ) );
		self::assertFalse( $speaker_changed->invoke( null, $current, array_replace( $current, array( 'date' => '2030-07-14' ) ) ) );
		self::assertTrue( $speaker_changed->invoke( null, $current, array_replace( $current, array( 'speaker_participant_id' => 'speaker-2' ) ) ) );
	}

	public function test_same_date_duties_ignore_visiting_speakers_and_deduplicate_internal_people(): void {
		$db              = new SundayAssignmentWpdb();
		$db->result_sets = array(
			array(
				array(
					'is_local'                         => 1,
					'speaker_participant_id'           => 'speaker-1',
					'chairman_participant_id'          => 'chairman-1',
					'watchtower_reader_participant_id' => 'reader-1',
				),
				array(
					'is_local'                         => 0,
					'speaker_participant_id'           => 'visiting-link-must-be-ignored',
					'chairman_participant_id'          => 'chairman-1',
					'watchtower_reader_participant_id' => null,
				),
			),
		);
		$GLOBALS['wpdb'] = $db;

		$duties = ( new ReflectionMethod( Public_Talks::class, 'same_date_duty_participant_ids' ) )->invoke( null, '2030-07-07', 'talk-current', true );

		self::assertSame( array( 'speaker-1', 'chairman-1', 'reader-1' ), $duties );
		self::assertStringContainsString( 'status <> %s', $db->queries[0] );
		self::assertStringContainsString( 'id <> %s', $db->queries[0] );
		self::assertStringContainsString( 'FOR UPDATE', $db->queries[0] );
	}

	public function test_a_support_duty_no_longer_blocks_a_public_talk_duty(): void {
		// Since 0.1.159 the speaker, chairman or reader may also be on that Sunday's
		// support roster: the candidates mark him instead of leaving him out.
		$talks = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talks.php' );
		self::assertStringNotContainsString( 'assert_support_roster_compatible', $talks );
		self::assertStringNotContainsString( 'assert_public_talk_compatible', $talks );
		self::assertStringContainsString( "self::candidate_projection( \$row ) + array( 'onSupportRoster' => isset( \$on_support[ (string) \$row['id'] ] ) )", $talks );
		self::assertFalse( method_exists( Support_Roster::class, 'assert_public_talk_compatible' ) );
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "candidate?.onSupportRoster === true ? ' — on the support roster this Sunday' : ''", $admin );
	}

	public function test_meeting_scope_separates_midweek_and_weekend_support_conflicts(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => $this->scoped_support_roles(),
		);
		$db              = new SundayAssignmentWpdb();
		$db->result_sets = array(
			array(
				array( 'participant_id' => 'midweek-person', 'role' => 'midweekonly' ),
				array( 'participant_id' => 'weekend-person', 'role' => 'weekendonly' ),
				array( 'participant_id' => 'removed-person', 'role' => 'removedCustomRole' ),
			),
		);
		$GLOBALS['wpdb'] = $db;

		$support_participants = new ReflectionMethod( Schedule::class, 'support_participants' );
		self::assertSame(
			array(
				'midweek-person' => true,
				'removed-person' => true,
			),
			$support_participants->invoke( null, 'week-1' )
		);

		$has_support_duty = new ReflectionMethod( Schedule::class, 'has_support_duty' );
		$db->result_sets  = array(
			array( array( 'role' => 'weekendonly' ) ),
			array( array( 'role' => 'midweekonly' ) ),
			array( array( 'role' => 'removedCustomRole' ) ),
		);
		self::assertFalse( $has_support_duty->invoke( null, 'weekend-person', 'week-1' ) );
		self::assertTrue( $has_support_duty->invoke( null, 'midweek-person', 'week-1' ) );
		self::assertTrue( $has_support_duty->invoke( null, 'removed-person', 'week-1' ) );
	}

	public function test_manual_and_automatic_support_checks_cover_every_sunday_public_talk_duty(): void {
		$week = array(
			'id'        => 'week-1',
			'week_date' => 'JULY 4',
			'month'     => 7,
			'year'      => 2030,
		);
		$db            = new SundayAssignmentWpdb();
		$db->var_sets  = array( 'talk-1' );
		$GLOBALS['wpdb'] = $db;

		$has_duty = ( new ReflectionMethod( Support_Roster::class, 'has_public_talk_duty' ) )->invoke( null, 'participant-1', $week );
		self::assertTrue( $has_duty );
		self::assertStringContainsString( "status <> 'cancelled'", $db->queries[0] );
		self::assertStringContainsString( 'is_local = 1 AND speaker_participant_id = %s', $db->queries[0] );
		self::assertStringContainsString( 'chairman_participant_id = %s', $db->queries[0] );
		self::assertStringContainsString( 'watchtower_reader_participant_id = %s', $db->queries[0] );
		self::assertStringContainsString( 'FOR UPDATE', $db->queries[0] );

		// One week reads through the same three queries as a batch of weeks: the
		// rows carry their date, an away talk that day counts as well, and there
		// is no regular Watchtower conductor.
		$sunday          = (string) \CLM\OverseerSuite\Domain\Support_Digests::resolved_dates( $week )['sunday'];
		$db->queries     = array();
		$db->result_sets = array(
			array(
				array(
					'date'                             => $sunday,
					'is_local'                         => 1,
					'speaker_participant_id'           => 'speaker-1',
					'chairman_participant_id'          => 'chairman-1',
					'watchtower_reader_participant_id' => 'reader-1',
				),
				array(
					'date'                             => $sunday,
					'is_local'                         => 0,
					'speaker_participant_id'           => 'visiting-link-must-be-ignored',
					'chairman_participant_id'          => null,
					'watchtower_reader_participant_id' => null,
				),
			),
			array(
				array(
					'date'           => $sunday,
					'participant_id' => 'away-1',
				),
			),
		);
		$participants = ( new ReflectionMethod( Support_Roster::class, 'public_talk_participants' ) )->invoke( null, $week );
		self::assertSame(
			array(
				'speaker-1'  => true,
				'chairman-1' => true,
				'reader-1'   => true,
				'away-1'     => true,
			),
			$participants
		);
		self::assertCount( 3, $db->queries );
		self::assertStringContainsString( 'WHERE date IN (%s)', $db->queries[0] );
		self::assertStringContainsString( "status <> 'cancelled'", $db->queries[0] );
		self::assertStringNotContainsString( 'FOR UPDATE', implode( "\n", $db->queries ) );
	}

	public function test_duplicate_resolved_meeting_or_sunday_dates_are_rejected(): void {
		$validate    = new ReflectionMethod( Schedule::class, 'assert_unique_resolved_week_dates' );
		$prospective = array(
			'id'        => 'week-new',
			'week_date' => 'JULY 4',
			'month'     => 7,
			'year'      => 2030,
		);
		$validate->invoke(
			null,
			$prospective,
			array(
				array(
					'id'        => 'week-other',
					'week_date' => 'JULY 11',
					'month'     => 7,
					'year'      => 2030,
				),
			)
		);
		$this->assert_domain_error(
			static fn() => $validate->invoke(
				null,
				$prospective,
				array(
					array(
						'id'        => 'week-duplicate',
						'week_date' => 'JULY 4',
						'month'     => 7,
						'year'      => 2030,
					),
				)
			),
			'duplicate_week_date'
		);
	}

	public function test_meeting_week_date_changes_cannot_move_support_onto_public_talk_duties(): void {
		$db              = new SundayAssignmentWpdb();
		$db->var_sets    = array( 'talk-1' );
		$GLOBALS['wpdb'] = $db;
		$validate        = new ReflectionMethod( Schedule::class, 'assert_support_public_talk_compatible' );

		$this->assert_domain_error(
			static fn() => $validate->invoke(
				null,
				'week-1',
				'2030-07-07',
				array(
					array(
						'id'              => 'support-1',
						'meeting_week_id' => 'week-1',
						'participant_id'  => 'participant-1',
					),
				)
			),
			'public_talk_conflict'
		);
		self::assertStringContainsString( "status <> 'cancelled'", $db->queries[0] );
		self::assertStringContainsString( 'speaker_participant_id IN', $db->queries[0] );
		self::assertStringContainsString( 'chairman_participant_id IN', $db->queries[0] );
		self::assertStringContainsString( 'watchtower_reader_participant_id IN', $db->queries[0] );
		self::assertStringContainsString( 'FOR UPDATE', $db->queries[0] );
	}

	public function test_meeting_week_date_changes_only_check_weekend_scoped_support_roles(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => $this->scoped_support_roles(),
		);
		$db              = new SundayAssignmentWpdb();
		$GLOBALS['wpdb'] = $db;
		$validate        = new ReflectionMethod( Schedule::class, 'assert_support_public_talk_compatible' );

		$validate->invoke(
			null,
			'week-1',
			'2030-07-07',
			array(
				array(
					'id'              => 'support-midweek',
					'meeting_week_id' => 'week-1',
					'participant_id'  => 'participant-1',
					'role'            => 'midweekonly',
				),
			)
		);
		self::assertSame( array(), $db->queries );

		$db->var_sets = array( 'talk-1' );
		$this->assert_domain_error(
			static fn() => $validate->invoke(
				null,
				'week-1',
				'2030-07-07',
				array(
					array(
						'id'              => 'support-weekend',
						'meeting_week_id' => 'week-1',
						'participant_id'  => 'participant-1',
						'role'            => 'weekendonly',
					),
				)
			),
			'public_talk_conflict'
		);
		self::assertCount( 1, $db->queries );
	}

	public function test_candidate_projection_and_console_keep_the_assignment_boundary_minimal(): void {
		$projection = ( new ReflectionMethod( Public_Talks::class, 'candidate_projection' ) )->invoke(
			null,
			array(
				'id'                        => 'participant-1',
				'first_name'                => 'Test',
				'last_name'                 => 'Brother',
				'group_id'                  => 7,
				'group_label'               => 'Group 7',
				'private_payload_encrypted' => 'must-not-leak',
				'gender'                    => 'M',
			)
		);
		self::assertSame(
			array(
				'id'                  => 'participant-1',
				'name'                => 'Test Brother',
				'groupId'             => 7,
				'groupLabel'          => 'Group 7',
				'lastAssignedDate'    => null,
				'lastAssignedForRole' => null,
				'recentCount'         => 0,
			),
			$projection
		);

		$client = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "talkCandidateOptions(candidatePools.sundayChairmen, row?.chairmanParticipantId, row?.chairmanName)", $client );
		self::assertStringContainsString( "String(row?.date || '') !== date", $client );
		self::assertStringContainsString( 'saving is blocked until the date refresh succeeds', $client );
		self::assertStringContainsString( "button('Refresh assignment choices'", $client );
		// Rebuilt pickers keep the intended choice (blank for a new talk), not the last person.
		self::assertStringContainsString( "control.replaceChildren(...replacement.children);\n\t\t// Moved options keep their selectedness", $client );
		self::assertStringContainsString( "control.value = String(selectedId || '');", $client );
		// The dialog is three sections, and the help no longer sits in the field grid.
		self::assertStringContainsString( "talkSection('Talk', [", $client );
		self::assertStringContainsString( "talkSection('Speaker', [", $client );
		self::assertStringContainsString( 'talkSection(`${weekendDay} meeting`, [', $client );
		self::assertStringContainsString( 'visitingSpeakerFields.hidden = local;', $client );
		self::assertStringContainsString( 'mediaNotesField.hidden = !hasMediaControl.checked;', $client );
		self::assertStringContainsString( "const [data, weekendData] = await Promise.all([api('talks'), talkWeekends()]);", $client );
		self::assertStringContainsString( 'resetSpeakerBoundFields();', $client );
		self::assertStringContainsString( 'hasMediaControl.checked = details.hasMedia;', $client );
		self::assertStringContainsString( "messages.push('Date changed.');", $client );
		self::assertStringContainsString( 'Speaker changed. Media and hospitality were cleared for the new speaker', $client );
		self::assertStringNotContainsString( 'speakerEmailControl', $client );
		self::assertStringNotContainsString( "button('Create invite'", $client );
		self::assertStringContainsString( 'let desiredStatus = originalStatus', $client );
		self::assertStringContainsString( "resetRequired && desiredStatus !== 'cancelled' ? 'planned' : desiredStatus", $client );
		self::assertStringContainsString( 'Local speakers are limited to active elders and ministerial servants.', $client );
		self::assertStringContainsString( 'Choose local elder or ministerial servant', $client );
		self::assertStringNotContainsString( "Promise.all([api('talks'), api('talk-assignment-candidates')])", $client );
	}

	public function test_linked_local_speaker_and_internal_role_names_use_live_participant_rows(): void {
		$shape = new ReflectionMethod( Public_Talks::class, 'shape' );
		$talk  = $shape->invoke(
			null,
			array(
				'id'                               => 'talk-1',
				'date'                             => '2030-07-07',
				'talk_number'                      => 10,
				'title'                            => 'Test talk',
				'speaker_name'                     => 'Stale Local Name',
				'speaker_congregation'             => 'Test Site',
				'speaker_email'                    => '',
				'speaker_payload_encrypted'        => '',
				'media_notes'                      => '',
				'notes'                            => '',
				'is_local'                         => 1,
				'speaker_participant_id'           => 'speaker-1',
				'linked_speaker_first_name'        => 'Current',
				'linked_speaker_last_name'         => 'Speaker',
				'chairman_participant_id'          => 'chairman-1',
				'chairman_first_name'              => 'Sunday',
				'chairman_last_name'               => 'Chairman',
				'watchtower_reader_participant_id' => 'reader-1',
				'watchtower_reader_first_name'     => 'Watchtower',
				'watchtower_reader_last_name'      => 'Reader',
				'song_number'                      => null,
				'has_media'                        => 0,
				'hospitality'                      => 0,
				'status'                           => 'planned',
				'reminded7_at'                     => null,
				'reminded1_at'                     => null,
				'created_at'                       => '2030-01-01 00:00:00',
				'updated_at'                       => '2030-01-01 00:00:00',
			)
		);

		self::assertSame( 'Current Speaker', $talk['speakerName'] );
		self::assertSame( 'Sunday Chairman', $talk['chairmanName'] );
		self::assertSame( 'Watchtower Reader', $talk['watchtowerReaderName'] );
	}

	/**
	 * Assert a callback fails with the expected stable domain code.
	 *
	 * @param callable():mixed $callback Callback under test.
	 * @param string           $code     Expected domain code.
	 */
	private function assert_domain_error( callable $callback, string $code ): void {
		try {
			$callback();
			self::fail( 'Expected a domain error.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code() );
		}
	}

	/** @return array<string,array<string,mixed>> */
	private function scoped_support_roles(): array {
		$base = array(
			'label'         => 'Scoped support role',
			'enabled'       => true,
			'approvalField' => 'is_approved_hall_attendant',
			'kind'          => 'hall',
			'section'       => 'security',
			'genders'       => array( 'M', 'F' ),
			'cooldownWeeks' => 1,
		);
		return array(
			'midweekonly' => $base + array( 'meetingScope' => 'midweek' ),
			'weekendonly' => $base + array( 'meetingScope' => 'weekend' ),
		);
	}
}

final class SundayAssignmentWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<string> */
	public array $queries = array();
	/** @var list<list<array<string,mixed>>> */
	public array $result_sets = array();
	/** @var list<list<mixed>> */
	public array $column_sets = array();
	/** @var list<array<string,mixed>|null> */
	public array $row_sets = array();
	/** @var list<mixed> */
	public array $var_sets = array();

	public function prepare( string $query, mixed ...$args ): string {
		unset( $args );
		return $query;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		$this->queries[] = $query;
		return array_shift( $this->result_sets ) ?? array();
	}

	/** @return list<mixed> */
	public function get_col( string $query ): array {
		$this->queries[] = $query;
		return array_shift( $this->column_sets ) ?? array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		return array_shift( $this->row_sets );
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		return array_shift( $this->var_sets );
	}
}
