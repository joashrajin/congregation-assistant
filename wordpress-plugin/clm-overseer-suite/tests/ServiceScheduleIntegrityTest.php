<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Service_Schedule;
use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;

final class ServiceScheduleIntegrityTest extends TestCase {
	protected function tearDown(): void {
		unset($GLOBALS['clm_test_users'][501], $GLOBALS['clm_test_user_can_overrides'][501]);
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	public function test_service_role_and_schema_are_least_privilege_and_versioned(): void {
		self::assertSame(
			array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::VIEW_GROUP_MEMBERS,
				Capabilities::MANAGE_FIELD_SERVICE,
				Capabilities::MANAGE_TERRITORIES,
				Capabilities::MANAGE_SERVICE_SCHEDULE,
			),
			Capabilities::service_overseer_defaults()
		);
		self::assertNotContains(Capabilities::MANAGE_MEETING_PROGRAM, Capabilities::service_overseer_defaults());
		self::assertNotContains(Capabilities::MANAGE_SUPPORT_ROSTER, Capabilities::service_overseer_defaults());
		self::assertSame('1.0.95', Installer::SCHEMA_VERSION);
		self::assertContains('service_schedule_assignments', Installer::group_owned_tables());
		self::assertContains('service_schedule_revision_assignments', Installer::group_owned_tables());
		self::assertSame('wp_clm_service_schedule_assignments', Installer::table('service_schedule_assignments'));
		self::assertSame('wp_clm_service_schedule_revisions', Installer::table('service_schedule_revisions'));
		self::assertSame('wp_clm_service_schedule_revision_assignments', Installer::table('service_schedule_revision_assignments'));
	}

	public function test_exact_access_persistence_round_trips_service_and_group_roles(): void {
		$user = new WP_User(501, array('subscriber'), array('subscriber' => true));
		$GLOBALS['clm_test_users'][501] = $user;

		self::assertTrue(CLM\OverseerSuite\Access::persist_exact_user_access_state(
			501,
			array('subscriber'),
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			Capabilities::service_overseer_defaults()
		));
		self::assertSame(array('subscriber', Capabilities::ROLE_SERVICE_OVERSEER), $user->roles);
		self::assertTrue($user->caps[Capabilities::MANAGE_SERVICE_SCHEDULE]);

		self::assertTrue(CLM\OverseerSuite\Access::persist_exact_user_access_state(
			501,
			array('subscriber'),
			array(Capabilities::ROLE_OVERSEER),
			Capabilities::overseer_defaults()
		));
		self::assertSame(array('subscriber', Capabilities::ROLE_OVERSEER), $user->roles);
		self::assertFalse($user->caps[Capabilities::MANAGE_SERVICE_SCHEDULE]);
	}

	public function test_stored_slot_shape_rejects_key_date_and_assignee_corruption(): void {
		$this->assertShapeRuntimeError(
			$this->row(array('slot_key' => '2030-W28')),
			'slot key'
		);
		$this->assertShapeRuntimeError(
			$this->row(array(
				'kind' => Service_Schedule::WEEKDAY_GROUP_LEAD,
				'assignment_date' => '2030-07-06',
				'participant_id' => 'elder-1',
				'is_elder' => 1,
			)),
			'weekend'
		);
		$this->assertShapeRuntimeError(
			$this->row(array(
				'kind' => Service_Schedule::FIRST_WEEK_AFTERNOON_LEAD,
				'slot_key' => '2030-07',
				'assignment_date' => '2030-07-08',
				'participant_id' => 'elder-1',
				'is_elder' => 1,
			)),
			'first seven days'
		);
		$this->assertShapeRuntimeError(
			$this->row(array('participant_id' => 'elder-1')),
			'assignee relationship'
		);
	}

	public function test_stored_person_assignment_is_flagged_outside_membership_dates(): void {
		$method = new ReflectionMethod(Service_Schedule::class, 'shape');
		$row = $this->row(array(
			'kind' => Service_Schedule::WEEKDAY_GROUP_LEAD,
			'assignment_date' => '2030-07-01',
			'participant_id' => 'elder-1',
			'is_elder' => 1,
			'join_date' => '2030-07-02',
		));

		$result = $method->invoke(null, $row);

		self::assertTrue($result['needsReview']);
		self::assertArrayNotHasKey('joinDate', $result);
		self::assertArrayNotHasKey('leaveDate', $result);
	}

	public function test_stored_person_assignment_review_uses_private_availability_without_leaking_it(): void {
		$method = new ReflectionMethod( Service_Schedule::class, 'shape' );
		$base   = $this->row(
			array(
				'kind'                       => Service_Schedule::WEEKDAY_GROUP_LEAD,
				'assignment_date'            => '2030-07-01',
				'participant_id'             => 'elder-1',
				'is_elder'                   => 1,
				'away_periods'               => '[]',
				'private_payload_encrypted' => null,
			)
		);
		self::assertFalse( $method->invoke( null, $base )['needsReview'] );

		$period                 = array(
			'start' => '2030-07-01',
			'end'   => '2030-07-02',
			'days'  => 'both',
			'note'  => 'Never expose this absence',
		);
		$legacy                 = $base;
		$legacy['away_periods'] = wp_json_encode( array( $period ) );
		$legacy_projection      = $method->invoke( null, $legacy );
		self::assertTrue( $legacy_projection['needsReview'] );
		self::assertArrayNotHasKey( 'away_periods', $legacy_projection );
		self::assertArrayNotHasKey( 'private_payload_encrypted', $legacy_projection );
		self::assertStringNotContainsString( 'Never expose this absence', wp_json_encode( $legacy_projection ) );

		$encrypted                              = $base;
		$encrypted['private_payload_encrypted'] = Security::encrypt_json(
			array(
				'notes'       => 'Private participant note',
				'awayPeriods' => array( $period ),
			),
			'participant.private',
			'elder-1',
			7
		);
		$encrypted_projection = $method->invoke( null, $encrypted );
		self::assertTrue( $encrypted_projection['needsReview'] );
		self::assertStringNotContainsString( 'Private participant note', wp_json_encode( $encrypted_projection ) );

		$service = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Service_Schedule.php' );
		$mobile  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		$exports = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Exports.php' );
		foreach ( array( $service, $mobile, $exports ) as $source ) {
			self::assertStringContainsString( 'p.join_date,p.leave_date,p.away_periods,p.private_payload_encrypted', $source );
		}
	}

	public function test_stored_person_assignment_fails_closed_for_corrupt_or_missing_availability(): void {
		$method = new ReflectionMethod( Service_Schedule::class, 'shape' );
		$base   = $this->row(
			array(
				'kind'                       => Service_Schedule::WEEKDAY_GROUP_LEAD,
				'assignment_date'            => '2030-07-01',
				'participant_id'             => 'elder-1',
				'is_elder'                   => 1,
				'away_periods'               => '{not-json',
				'private_payload_encrypted' => null,
			)
		);
		$corrupt = $method->invoke( null, $base );
		self::assertTrue( $corrupt['needsReview'] );
		self::assertTrue( $corrupt['canEdit'] );

		unset( $base['away_periods'] );
		try {
			$method->invoke( null, $base );
			self::fail( 'Expected an incomplete availability projection to fail closed.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'availability projection is incomplete', $error->getMessage() );
		}
	}

	public function test_moved_assignee_keeps_name_and_uses_current_group_for_private_availability(): void {
		$participant_id = 'elder-moved';
		$row            = $this->row(
			array(
				'kind'                        => Service_Schedule::WEEKDAY_GROUP_LEAD,
				'assignment_date'             => '2030-07-01',
				'participant_id'              => $participant_id,
				'participant_group_id'        => 8,
				'is_elder'                    => 1,
				'private_payload_encrypted'   => Security::encrypt_json(
					array( 'notes' => '', 'awayPeriods' => array() ),
					'participant.private',
					$participant_id,
					8
				),
			)
		);

		$is_away = new ReflectionMethod( Service_Schedule::class, 'is_away_on_date' );
		self::assertFalse( $is_away->invoke( null, $row, '2030-07-01' ) );

		$projection = ( new ReflectionMethod( Service_Schedule::class, 'shape' ) )->invoke( null, $row );
		self::assertSame( 'Able Elder', $projection['participantName'] );
		self::assertSame( 7, $projection['groupId'], 'The assignment retains its historical owner.' );
		self::assertTrue( $projection['needsReview'], 'A live assignment whose participant moved must remain visible but be flagged.' );

		$service = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Service_Schedule.php' );
		$mobile  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		$exports = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Exports.php' );
		foreach ( array( $service, $mobile, $exports ) as $source ) {
			self::assertStringContainsString( 'p.group_id AS participant_group_id', $source );
			self::assertStringContainsString( 'p.id = a.participant_id', $source );
			self::assertStringNotContainsString( 'p.id = a.participant_id AND p.group_id = a.group_id', $source );
		}
	}

	public function test_stored_cart_assignment_is_flagged_after_the_configured_day_changes(): void {
		$GLOBALS['clm_test_congregation_profile'] = array('serviceCartDay' => 'wednesday');
		$method = new ReflectionMethod(Service_Schedule::class, 'shape');

		$result = $method->invoke(null, $this->row(array(
			'assignment_date' => '2030-07-06',
		)));

		self::assertTrue($result['needsReview']);
		self::assertFalse($result['canEdit']);
	}

	public function test_cart_assignment_on_the_configured_day_remains_editable(): void {
		$GLOBALS['clm_test_congregation_profile'] = array('serviceCartDay' => 'saturday');
		$method = new ReflectionMethod(Service_Schedule::class, 'shape');

		$result = $method->invoke(null, $this->row(array(
			'assignment_date' => '2030-07-06',
		)));

		self::assertTrue($result['canEdit']);
	}

	public function test_membership_boundaries_are_inclusive_and_malformed_dates_fail_closed(): void {
		$method = new ReflectionMethod(Service_Schedule::class, 'membership_covers_date');
		self::assertTrue($method->invoke(null, array('join_date' => '2030-07-01', 'leave_date' => '2030-07-01'), '2030-07-01'));
		self::assertFalse($method->invoke(null, array('join_date' => '2030-07-02', 'leave_date' => null), '2030-07-01'));
		self::assertFalse($method->invoke(null, array('join_date' => null, 'leave_date' => '2030-06-30'), '2030-07-01'));

		$this->expectException(RuntimeException::class);
		$method->invoke(null, array('join_date' => 'not-a-date', 'leave_date' => null), '2030-07-01');
	}

	public function test_candidate_and_write_paths_enforce_membership_without_exposing_dates(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Service_Schedule.php');
		self::assertStringContainsString('p.join_date IS NULL OR p.join_date < %s', $source);
		self::assertStringContainsString('p.leave_date IS NULL OR p.leave_date >= %s', $source);
		self::assertStringContainsString("\$weekly_end,\n\t\t\t\t\$weekly_start,", $source);
		self::assertStringContainsString('self::membership_covers_date( $row, $date )', $source);
		self::assertStringContainsString("'participant_membership_date'", $source);
		self::assertStringNotContainsString("'joinDate'", $source);
		self::assertStringNotContainsString("'leaveDate'", $source);
	}

	public function test_candidate_windows_cover_both_iso_week_boundaries_without_leaking_outside_them(): void {
		$method = new ReflectionMethod(Service_Schedule::class, 'candidate_eligibility_window');

		self::assertSame(
			array('from' => '2029-12-31', 'through' => '2029-12-31'),
			$method->invoke(null, array('join_date' => null, 'leave_date' => '2029-12-31'), '2029-12-31', '2030-02-04')
		);
		self::assertSame(
			array('from' => '2030-02-01', 'through' => '2030-02-03'),
			$method->invoke(null, array('join_date' => '2030-02-01', 'leave_date' => null), '2029-12-31', '2030-02-04')
		);
		self::assertSame(
			array('from' => '2030-01-01', 'through' => '2030-02-03'),
			$method->invoke(null, array('join_date' => '2030-01-01', 'leave_date' => null), '2029-12-31', '2030-02-04')
		);
	}

	public function test_exact_date_candidates_omit_full_absence_without_exposing_private_data(): void {
		$method = new ReflectionMethod( Service_Schedule::class, 'exact_date_candidate_projection' );
		$base   = array(
			'id'                       => 'eligible-person',
			'group_id'                 => 7,
			'first_name'               => 'Able',
			'last_name'                => 'Elder',
			'join_date'                => null,
			'leave_date'               => null,
			'away_periods'             => '[]',
			'private_payload_encrypted' => null,
		);
		$private = static function ( string $id, array $periods ): string {
			return Security::encrypt_json(
				array(
					'notes'       => 'Never expose this note',
					'awayPeriods' => $periods,
				),
				'participant.private',
				$id,
				7
			);
		};
		$full_period = array(
			'start' => '2030-07-01',
			'end'   => '2030-07-03',
			'days'  => 'both',
			'note'  => 'Private holiday',
		);
		$full_row   = array_merge(
			$base,
			array(
				'id'                        => 'fully-away',
				'private_payload_encrypted' => $private( 'fully-away', array( $full_period ) ),
			)
		);
		self::assertNull( $method->invoke( null, $full_row, '2030-07-02' ) );

		$legacy_row                 = $base;
		$legacy_row['id']           = 'legacy-fully-away';
		$legacy_row['away_periods'] = wp_json_encode( array( $full_period ) );
		self::assertNull( $method->invoke( null, $legacy_row, '2030-07-02' ) );

		$meeting_only             = $full_period;
		$meeting_only['days']     = 'midweek';
		$meeting_row              = $base;
		$meeting_row['id']        = 'meeting-only-away';
		$meeting_row['private_payload_encrypted'] = $private( 'meeting-only-away', array( $meeting_only ) );
		$projection = $method->invoke( null, $meeting_row, '2030-07-02' );
		self::assertSame(
			array(
				'id'      => 'meeting-only-away',
				'groupId' => 7,
				'name'    => 'Able Elder',
			),
			$projection
		);
		self::assertArrayNotHasKey( 'awayPeriods', $projection );
		self::assertArrayNotHasKey( 'away_periods', $projection );
		self::assertArrayNotHasKey( 'private_payload_encrypted', $projection );
		self::assertStringNotContainsString( 'Private holiday', wp_json_encode( $projection ) );

		$service = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Service_Schedule.php' );
		self::assertStringContainsString(
			'join_date,leave_date,away_periods,private_payload_encrypted FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
			$service
		);
		self::assertStringContainsString(
			'p.join_date,p.leave_date,p.away_periods,p.private_payload_encrypted',
			$service
		);
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( 'Service_Schedule::eligible_candidates_for_date( $kind, $date )', $mobile );
	}

	public function test_exact_date_candidate_fails_closed_for_malformed_legacy_availability(): void {
		$method = new ReflectionMethod( Service_Schedule::class, 'exact_date_candidate_projection' );
		self::assertNull(
			$method->invoke(
				null,
				array(
					'id'                        => 'malformed-legacy',
					'group_id'                  => 7,
					'first_name'                => 'Unsafe',
					'last_name'                 => 'Availability',
					'join_date'                 => null,
					'leave_date'                => null,
					'away_periods'              => '{not-json',
					'private_payload_encrypted' => null,
				),
				'2030-07-02'
			)
		);
	}

	public function test_rest_registry_imports_the_capability_and_accepts_role_updates(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');

		self::assertStringContainsString('use CLM\\OverseerSuite\\Capabilities;', $source);
		// The month/year default is derived from a single timestamp (wp_date( 'n-Y' ))
		// so a New Year midnight request cannot straddle the year boundary.
		self::assertStringContainsString("wp_date( 'n-Y' )", $source);
		self::assertStringContainsString(
			"Controller::body( \$r, array( 'groups', 'capabilities', 'roles' ), 32768 )",
			$source
		);
		self::assertStringContainsString(
			"Controller::body( \$r, array( 'kind', 'date', 'groupId', 'participantId', 'expectedVersion', 'expectedToken', 'clear' ), 8192 )",
			$source
		);
	}

	public function test_purge_removes_stored_plugin_role_keys_before_definitions(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/src/Capabilities.php');
		$userRemoval = strpos($source, '$user->remove_role( $plugin_role );');
		$definitionRemoval = strrpos($source, 'remove_role( $role );');

		self::assertIsInt($userRemoval);
		self::assertIsInt($definitionRemoval);
		self::assertLessThan($definitionRemoval, $userRemoval);
	}

	public function test_view_audit_retains_only_the_privacy_safe_adjacent_count(): void {
		$service = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Service_Schedule.php');
		$audit = (string) file_get_contents(dirname(__DIR__) . '/src/Audit.php');

		self::assertStringContainsString("'adjacent_count' => count( \$adjacent_assignments )", $service);
		self::assertStringContainsString("'adjacent_count',", $audit);
		self::assertStringNotContainsString("'adjacentCount'", $service);
	}

	/** @param array<string,mixed> $row */
	private function assertShapeRuntimeError(array $row, string $message): void {
		$method = new ReflectionMethod(Service_Schedule::class, 'shape');
		try {
			$method->invoke(null, $row);
			self::fail('Expected a stored-shape integrity error.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString($message, $error->getMessage());
		}
	}

	/** @param array<string,mixed> $overrides @return array<string,mixed> */
	private function row(array $overrides = array()): array {
		return array_merge(array(
			'id' => 'assignment-1',
			'kind' => Service_Schedule::CART_GROUP,
			'slot_key' => '2030-W27',
			'assignment_date' => '2030-07-06',
			'group_id' => 7,
			'participant_id' => null,
			'row_version' => 1,
			'group_label' => 'North',
			'group_active' => 1,
			'group_deleted_at' => null,
			'first_name' => 'Able',
			'last_name' => 'Elder',
			'participant_active' => 1,
			'is_elder' => 0,
			'is_ministerial_servant' => 0,
			'join_date' => null,
			'leave_date' => null,
			'away_periods' => '[]',
			'private_payload_encrypted' => null,
		), $overrides);
	}
}
