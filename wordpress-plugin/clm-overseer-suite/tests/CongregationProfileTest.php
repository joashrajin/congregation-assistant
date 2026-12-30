<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use PHPUnit\Framework\TestCase;

final class CongregationProfileTest extends TestCase {
	protected function tearDown(): void {
		$GLOBALS['clm_test_congregation_profile'] = array();
		Congregation_Profile::reset();
	}

	public function test_upgrade_defaults_are_legacy_compatible_but_jurisdiction_neutral(): void {
		$defaults = Congregation_Profile::defaults();

		self::assertSame( 'thursday', $defaults['midweekMeetingDay'] );
		self::assertSame( 'tuesday', $defaults['circuitVisitMeetingDay'] );
		self::assertSame( 'sunday', $defaults['weekendMeetingDay'] );
		self::assertSame( '19:00', $defaults['midweekStartTime'] );
		self::assertSame( '', $defaults['congregationName'] );
		self::assertSame( '', $defaults['circuitOverseerName'] );
		self::assertSame( '', $defaults['defaultCountry'] );
		self::assertSame( array( 7, 1 ), $defaults['talkReminderLeadDays'] );
		self::assertSame( array( 'assembly', 'convention' ), $defaults['cancellingEventTypes'] );
		self::assertArrayHasKey( 'hallAttendant', $defaults['supportRoles'] );
		self::assertSame( array( 'security' => 'Security', 'sound' => 'Microphones & Sound' ), $defaults['supportSectionLabels'] );
		self::assertArrayHasKey( 'cart_group', $defaults['serviceScheduleKinds'] );
		self::assertNull( $defaults['territoryMapDefaultView'], 'A new congregation must not inherit another congregation\'s map area.' );
	}

	public function test_territory_map_starting_view_is_optional_and_bounded_like_the_map(): void {
		self::assertNull( Congregation_Profile::validate( 'territoryMapDefaultView', null ) );
		self::assertSame(
			array( 'lat' => 51.5072, 'lng' => -0.1276, 'zoom' => 12 ),
			Congregation_Profile::validate( 'territoryMapDefaultView', array( 'lat' => 51.5072, 'lng' => -0.1276, 'zoom' => 12 ) )
		);
		self::assertSame(
			array( 'lat' => -85.0, 'lng' => 180.0, 'zoom' => 19 ),
			Congregation_Profile::validate( 'territoryMapDefaultView', array( 'lat' => '-85', 'lng' => ' 180 ', 'zoom' => '19' ) )
		);
		self::assertSame(
			array( 'lat' => 0.0, 'lng' => 0.0, 'zoom' => 2 ),
			Congregation_Profile::validate( 'territoryMapDefaultView', array( 'lat' => -0.0000001, 'lng' => 0, 'zoom' => 2 ) ),
			'Coordinates round to six places, and a rounded negative zero is stored as zero.'
		);
		self::assertSame(
			array( 'lat' => 40.689247, 'lng' => -74.044502, 'zoom' => 16 ),
			Congregation_Profile::validate( 'territoryMapDefaultView', array( 'lat' => 40.68924712345678, 'lng' => -74.04450212345678, 'zoom' => 16 ) ),
			'Long pasted coordinates are rounded rather than rejected.'
		);

		$invalid = array(
			'latitude beyond the map'  => array( 'lat' => 85.1, 'lng' => 0, 'zoom' => 12 ),
			'longitude beyond the map' => array( 'lat' => 0, 'lng' => -180.5, 'zoom' => 12 ),
			'zoom too wide'            => array( 'lat' => 0, 'lng' => 0, 'zoom' => 1 ),
			'zoom too close'           => array( 'lat' => 0, 'lng' => 0, 'zoom' => 20 ),
			'fractional zoom'          => array( 'lat' => 0, 'lng' => 0, 'zoom' => 12.5 ),
			'missing longitude'        => array( 'lat' => 0, 'zoom' => 12 ),
			'unknown field'            => array( 'lat' => 0, 'lng' => 0, 'zoom' => 12, 'rotation' => 0 ),
			'text latitude'            => array( 'lat' => 'north', 'lng' => 0, 'zoom' => 12 ),
			'boolean latitude'         => array( 'lat' => true, 'lng' => 0, 'zoom' => 12 ),
			'infinite longitude'       => array( 'lat' => 0, 'lng' => INF, 'zoom' => 12 ),
			'list instead of object'   => array( 0, 0, 12 ),
			'empty object'             => array(),
			'plain number'             => 12,
		);
		foreach ( $invalid as $label => $value ) {
			try {
				Congregation_Profile::validate( 'territoryMapDefaultView', $value );
				self::fail( "Expected the $label starting view to be rejected." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'invalid_request', $error->error_code(), $label );
			}
		}
	}

	public function test_saved_territory_map_starting_view_is_read_from_the_profile(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'territoryMapDefaultView' => array( 'lat' => '-1.2921', 'lng' => '36.8219', 'zoom' => 13 ),
		);

		self::assertSame( array( 'lat' => -1.2921, 'lng' => 36.8219, 'zoom' => 13 ), Congregation_Profile::values()['territoryMapDefaultView'] );
	}

	public function test_circuit_overseer_name_is_optional_normalized_text_with_a_strict_limit(): void {
		self::assertSame( '', Congregation_Profile::validate( 'circuitOverseerName', null ) );
		self::assertSame(
			'André Example',
			Congregation_Profile::validate( 'circuitOverseerName', "  André Example\n" )
		);

		try {
			Congregation_Profile::validate( 'circuitOverseerName', str_repeat( 'x', 191 ) );
			self::fail( 'Expected an overlong circuit-overseer name to be rejected instead of truncated.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'invalid_request', $error->error_code() );
		}
	}

	public function test_configured_congregation_and_support_section_names_are_authoritative(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'congregationName'     => 'Configured Congregation',
			'supportSectionLabels' => array(
				'security' => 'Welcome team',
				'sound'    => 'Production team',
			),
		);

		self::assertSame( 'Configured Congregation', Congregation_Profile::congregation_name() );
		self::assertSame(
			array( 'security' => 'Welcome team', 'sound' => 'Production team' ),
			Congregation_Profile::support_section_labels()
		);
	}

	public function test_custom_calendar_resolves_monday_week_with_legacy_weekend_alias(): void {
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
			Congregation_Profile::week_dates( '2030-07-02' )
		);
	}

	public function test_semantic_away_scopes_retain_legacy_aliases(): void {
		self::assertSame( 'midweek', Congregation_Profile::normalize_away_scope( 'midweek' ) );
		self::assertSame( 'midweek', Congregation_Profile::normalize_away_scope( 'thursday' ) );
		self::assertSame( 'weekend', Congregation_Profile::normalize_away_scope( 'weekend' ) );
		self::assertSame( 'weekend', Congregation_Profile::normalize_away_scope( 'sunday' ) );
		self::assertSame( 'both', Congregation_Profile::normalize_away_scope( 'both' ) );
	}

	public function test_support_roles_can_change_count_label_gender_scope_and_cooldown(): void {
		$roles = array(
			'welcomedesk' => array(
				'label'         => 'Welcome desk',
				'enabled'       => true,
				'approvalField' => 'is_approved_hall_attendant',
				'kind'          => 'welcome',
				'section'       => 'security',
				'genders'       => array( 'F', 'M' ),
				'meetingScope'  => 'weekend',
				'cooldownWeeks' => 0,
			),
		);

		self::assertSame( $roles, Congregation_Profile::validate( 'supportRoles', $roles ) );
	}

	public function test_event_types_are_deduplicated_and_returned_in_canonical_order(): void {
		self::assertSame(
			array( 'convention', 'other' ),
			Congregation_Profile::validate( 'cancellingEventTypes', array( 'other', 'convention', 'other', 'circuit-visit' ) )
		);
		self::assertSame( array(), Congregation_Profile::validate( 'cancellingEventTypes', array() ) );
	}

	/** Memorial and Special branch visit streaming can cancel a week (since plugin 0.1.234). */
	public function test_memorial_and_branch_visit_can_cancel_a_week(): void {
		self::assertSame(
			array( 'assembly', 'convention', 'memorial', 'branch-visit', 'other' ),
			Congregation_Profile::validate(
				'cancellingEventTypes',
				array( 'other', 'branch-visit', 'circuit-visit', 'memorial', 'convention', 'assembly' )
			)
		);
		$this->expectException( Domain_Error::class );
		Congregation_Profile::validate( 'cancellingEventTypes', array( 'pioneer-school' ) );
	}

	public function test_midweek_and_weekend_meetings_must_use_different_days(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay' => 'tuesday',
			'weekendMeetingDay' => 'tuesday',
		);

		try {
			Congregation_Profile::values();
			self::fail( 'Expected overlapping meeting weekdays to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'meeting_days_overlap', $error->error_code() );
		}
	}

	public function test_circuit_visit_day_is_configurable_but_cannot_match_the_weekend_day(): void {
		self::assertSame( 'wednesday', Congregation_Profile::validate( 'circuitVisitMeetingDay', 'wednesday' ) );
		$GLOBALS['clm_test_congregation_profile'] = array(
			'circuitVisitMeetingDay' => 'saturday',
			'weekendMeetingDay'      => 'saturday',
		);
		try {
			Congregation_Profile::values();
			self::fail( 'Expected the circuit-visit and weekend weekdays to be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'circuit_visit_weekend_overlap', $error->error_code() );
		}
	}

	public function test_legacy_profile_without_a_circuit_day_avoids_a_new_default_collision(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay' => 'thursday',
			'weekendMeetingDay' => 'tuesday',
		);

		self::assertSame( 'thursday', Congregation_Profile::values()['circuitVisitMeetingDay'] );
	}

	public function test_invalid_support_role_policy_is_rejected(): void {
		$this->expectException( Domain_Error::class );
		Congregation_Profile::validate(
			'supportRoles',
			array(
				'bad role' => array(),
			)
		);
	}
}
