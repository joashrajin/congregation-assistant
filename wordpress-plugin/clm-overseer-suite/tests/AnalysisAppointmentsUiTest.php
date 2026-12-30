<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Domain\Analysis;
use PHPUnit\Framework\TestCase;

final class AnalysisWindowWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared = array();
	public string $fail_results_matching = '';
	public int $var_calls = 0;
	public int $query_count = 0;
	/** @var list<int> */
	public array $group_ids = array( 7 );
	/** @var list<array<string,mixed>> */
	public array $group_rows = array();
	/** @var list<array{group_id:int,active:int,leave_date:string|null}> Members the group-count query aggregates, when set. */
	public array $members = array();
	/** @var list<array<string,mixed>> */
	public array $participant_rows = array();
	/** @var list<array<string,mixed>> */
	public array $assignment_rows = array();
	/** @var list<array<string,mixed>> */
	public array $emergency_family_rows = array();
	/** @var list<array<string,mixed>> */
	public array $emergency_record_rows = array();

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared[] = compact( 'query', 'args' );
		return $query;
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		unset( $query );
		++$this->query_count;
		return $this->group_ids;
	}

	public function get_var( string $query ): int|null {
		unset( $query );
		++$this->query_count;
		++$this->var_calls;
		return 0;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, string $output ): ?array {
		unset( $output );
		++$this->query_count;
		$last_prepared = end( $this->prepared );
		$table         = is_array( $last_prepared ) && isset( $last_prepared['args'][0] ) && is_string( $last_prepared['args'][0] )
			? $last_prepared['args'][0]
			: '';
		if (
			'' !== $this->fail_results_matching
			&& ( str_contains( $query, $this->fail_results_matching ) || str_contains( $table, $this->fail_results_matching ) )
		) {
			$this->last_error = 'forced analysis read failure';
			return null;
		}
		if ( str_contains( $query, 'COUNT(p.id) total' ) ) {
			if ( array() !== $this->members ) {
				return $this->group_counts( $query );
			}
			if ( array() !== $this->group_rows ) {
				return $this->group_rows;
			}
			return array(
				array(
					'id'                    => 7,
					'public_id'             => 'group-seven',
					'label'                 => 'Group Seven',
					'total'                 => 0,
					'active'                => 0,
					'elders'                => 0,
					'ministerial_servants'  => 0,
				),
			);
		}
		if ( str_contains( $query, 'SELECT id participant_id' ) ) {
			return $this->participant_rows;
		}
		if ( str_contains( $query, 'SELECT a.id,a.group_id assignment_group_id' ) ) {
			return $this->assignment_rows;
		}
		if ( str_contains( $query, 'SUM(COALESCE(hours,0)) hours' ) ) {
			return array(
				array(
					'group_id'       => 7,
					'reports'        => 2,
					'ministry_yes'   => 2,
					'bible_studies'  => 1,
					'hours'          => '3.50',
					'pioneer_aux'    => 1,
				),
			);
		}
		if ( str_contains( $query, 'SELECT group_id, COUNT(*) total FROM %i WHERE group_id IN' ) ) {
			if ( str_contains( $table, 'emergency_families' ) ) {
				return $this->emergency_family_rows;
			}
			if ( str_contains( $table, 'emergency_records' ) ) {
				return $this->emergency_record_rows;
			}
		}
		return array();
	}

	/**
	 * Aggregate $members per scoped group as the group-count query would. Its
	 * "active" sum honours the inclusive last-day clause only when the query
	 * carries it, comparing with the argument bound to that clause's
	 * placeholder; any other leave-date clause is refused.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function group_counts( string $query ): array {
		$calls  = array_values( array_filter( $this->prepared, static fn( array $call ): bool => $call['query'] === $query ) );
		$args   = end( $calls )['args'];
		$clause = '(p.leave_date IS NULL OR p.leave_date >= %s)';
		$bound  = null;
		$at     = strpos( $query, $clause );
		if ( false !== $at ) {
			$bound = (string) $args[ preg_match_all( '/%[dsfi]/', substr( $query, 0, $at + strlen( $clause ) ) ) - 1 ];
		} elseif ( str_contains( $query, 'leave_date' ) ) {
			throw new LogicException( 'Unexpected leave-date clause: ' . $query );
		}
		$rows = array();
		foreach ( $this->group_ids as $group_id ) {
			$members = array_filter( $this->members, static fn( array $member ): bool => $group_id === $member['group_id'] );
			$current = array_filter(
				$members,
				static fn( array $member ): bool => 1 === $member['active']
					&& ( null === $bound || null === $member['leave_date'] || $member['leave_date'] >= $bound )
			);
			$rows[]  = array(
				'id'                   => $group_id,
				'public_id'            => 'group-' . $group_id,
				'label'                => 'Group ' . $group_id,
				'total'                => count( $members ),
				'active'               => count( $current ),
				'elders'               => 0,
				'ministerial_servants' => 0,
			);
		}
		return $rows;
	}
}

final class AnalysisAppointmentsUiTest extends TestCase {
	private string $client;
	private string $styles;
	private string $domain;
	private string $analysis;

	protected function setUp(): void {
		$plugin         = dirname( __DIR__ );
		$this->client   = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		$this->styles   = (string) file_get_contents( $plugin . '/assets/admin.css' );
		$this->domain   = (string) file_get_contents( $plugin . '/includes/Domain/Analysis.php' );
		$this->analysis = $this->section( 'function analysisParticipantName', 'async function renderSettings' );
	}

	public function test_analysis_projection_includes_appointment_flags_and_server_usage_signal(): void {
		self::assertStringContainsString( 'first_name,last_name,gender,is_elder,is_ministerial_servant', $this->domain );
		self::assertStringContainsString( "'isElder'", $this->domain );
		self::assertStringContainsString( "(bool) \$r['is_elder']", $this->domain );
		self::assertStringContainsString( "'isMinisterialServant'", $this->domain );
		self::assertStringContainsString( "(bool) \$r['is_ministerial_servant']", $this->domain );
		self::assertStringContainsString( "'isCurrentGroupMember'", $this->domain );
		self::assertStringContainsString( "! empty( \$r['is_current_group_member'] )", $this->domain );
		self::assertStringContainsString( 'active,recommendation_percentage,is_excluded_from_meeting_parts', $this->domain );
		self::assertStringContainsString( "'usage'", $this->domain );
		self::assertStringContainsString( "'usage_status'", $this->domain );
		self::assertStringContainsString( "'observed'", $this->domain );
		self::assertStringContainsString( "(int) \$r['usage_total']", $this->domain );
		self::assertStringContainsString( "'windowStart'", $this->domain );
		self::assertStringContainsString( "'windowEnd'", $this->domain );
		self::assertStringContainsString( 'participant_usage_rows', $this->domain );
		self::assertStringContainsString( 'WHERE a.group_id IN ({$in})', $this->domain );
		self::assertStringNotContainsString( 'WHERE p.group_id IN ({$in}) AND w.year', $this->domain );
	}

	public function test_frequency_names_show_one_effective_appointment_badge(): void {
		self::assertStringContainsString( "if (participant.isCurrentGroupMember === false) markers.push(badge('Historical owner', 'inactive'))", $this->analysis );
		self::assertStringContainsString( "else if (participant.isElder) markers.push(badge('Elder'))", $this->analysis );
		self::assertStringContainsString( "else if (participant.isMinisterialServant) markers.push(badge('Ministerial servant'))", $this->analysis );
		self::assertStringContainsString( "class: 'clm-analysis-participant-markers'", $this->analysis );
		self::assertStringNotContainsString( 'innerHTML', $this->analysis );
	}

	public function test_frequency_table_filters_by_appointment_without_an_extra_request(): void {
		foreach ( array( 'All participants', 'Elders', 'Ministerial servants', 'No appointment' ) as $label ) {
			self::assertStringContainsString( $label, $this->analysis );
		}
		self::assertStringContainsString( "appointment === 'all' || (participant.isCurrentGroupMember !== false && analysisParticipantAppointmentKey(participant) === appointment)", $this->analysis );
		self::assertStringContainsString( "appointmentFilter.addEventListener('change', renderParticipantFrequency)", $this->analysis );
		self::assertStringContainsString( "field('Appointment', appointmentFilter)", $this->analysis );
		self::assertSame( 1, substr_count( $this->analysis, 'api(`analysis?windowMonths=' ) );
	}

	public function test_usage_signal_is_conservative_and_filterable(): void {
		self::assertStringContainsString( 'participant.usage', $this->analysis );
		self::assertStringContainsString( "['above-share', 'Above current share']", $this->analysis );
		self::assertStringContainsString( "['within-share', 'Within current share']", $this->analysis );
		self::assertStringContainsString( "['below-share', 'Below current share']", $this->analysis );
		self::assertStringContainsString( "['not-assessed', 'Not assessed']", $this->analysis );
		self::assertStringContainsString( "usageFilter.addEventListener('change', renderParticipantFrequency)", $this->analysis );
		self::assertStringContainsString( "field('Usage', usageFilter)", $this->analysis );
		self::assertStringContainsString( 'Observed ${observed} · expected ${expected}', $this->analysis );
		self::assertStringContainsString( 'Total covers the whole selected window', $this->analysis );
		self::assertStringContainsString( 'not a finding that someone is overused or underused', $this->analysis );
		self::assertStringContainsString( 'part eligibility, approvals, availability, manual assignments, and past settings', $this->analysis );
		self::assertStringContainsString( 'Historical-owner rows retain assignment counts for their original group but do not expose current-group attributes and are not assessed.', $this->analysis );
	}

	public function test_field_service_window_keeps_group_year_month_index_usable(): void {
		self::assertStringNotContainsString( 'STR_TO_DATE', $this->domain );
		self::assertStringContainsString( 'year > %d OR (year = %d AND month >= %d)', $this->domain );
	}

	public function test_field_service_window_binds_the_year_boundary_in_placeholder_order(): void {
		$original_wpdb    = $GLOBALS['wpdb'];
		$original_user_id = $GLOBALS['clm_test_current_user_id'];
		$original_users   = $GLOBALS['clm_test_users'];
		$original_now     = $GLOBALS['clm_test_now'];
		$original_timezone = $GLOBALS['clm_test_timezone'];
		$cache            = new ReflectionProperty( Access::class, 'group_cache' );
		$original_cache   = $cache->getValue();
		$user_id          = 9917;
		$db               = new AnalysisWindowWpdb();
		$GLOBALS['wpdb']  = $db;
		$GLOBALS['clm_test_now'] = '2030-01-15 12:00:00';
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array(
				'clm_access_console'       => true,
				'clm_view_group_members'  => true,
				'clm_manage_field_service' => true,
			)
		);

		try {
			$result = Analysis::summary( 6 );
			$calls  = array_values(
				array_filter(
					$db->prepared,
					static fn( array $call ): bool => str_contains( $call['query'], 'SUM(COALESCE(hours,0)) hours' )
				)
			);

			self::assertCount( 1, $calls );
			self::assertSame(
				array( 'wp_clm_field_service_reports', 7, 2029, 2029, 7 ),
				$calls[0]['args']
			);
			self::assertSame( '2029-07-15', $result['windowStart'] );
			self::assertSame( 7, $result['fieldService'][0]['groupId'] );
			self::assertSame( 3.5, $result['fieldService'][0]['hours'] );
		} finally {
			$GLOBALS['wpdb']                     = $original_wpdb;
			$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			$GLOBALS['clm_test_users']           = $original_users;
			$GLOBALS['clm_test_now']             = $original_now;
			$GLOBALS['clm_test_timezone']        = $original_timezone;
			$cache->setValue( null, $original_cache );
		}
	}

	public function test_partial_scope_retains_current_zero_rows_and_separates_historical_assignment_owners(): void {
		$original_wpdb     = $GLOBALS['wpdb'];
		$original_user_id  = $GLOBALS['clm_test_current_user_id'];
		$original_users    = $GLOBALS['clm_test_users'];
		$original_now      = $GLOBALS['clm_test_now'];
		$original_timezone = $GLOBALS['clm_test_timezone'];
		$cache             = new ReflectionProperty( Access::class, 'group_cache' );
		$original_cache    = $cache->getValue();
		$user_id           = 9921;
		$db                = new AnalysisWindowWpdb();
		$db->group_ids     = array( 7, 9 );
		$db->group_rows    = array(
			array(
				'id'                   => 7,
				'public_id'            => 'group-seven',
				'label'                => 'Group Seven',
				'total'                => 2,
				'active'               => 2,
				'elders'               => 0,
				'ministerial_servants' => 0,
			),
			array(
				'id'                   => 9,
				'public_id'            => 'group-nine',
				'label'                => 'Group Nine',
				'total'                => 0,
				'active'               => 0,
				'elders'               => 0,
				'ministerial_servants' => 0,
			),
		);
		$db->participant_rows = array(
			$this->analysis_projection( 'shared', 7, 'Shared', 'Publisher' ),
			$this->analysis_projection( 'zero', 7, 'Zero', 'Publisher' ),
		);
		$db->assignment_rows = array(
			$this->assignment_projection( 'assignment-seven', 'shared', 7, 7, 'Shared', 'Publisher', 'AUGUST 6-12' ),
			$this->assignment_projection( 'assignment-nine', 'shared', 9, 7, 'Shared', 'Publisher', 'SEPTEMBER 3-9' ),
			$this->assignment_projection( 'assignment-moved', 'moved', 7, 8, 'Moved', 'Publisher', 'OCTOBER 1-7' ),
		);
		$GLOBALS['wpdb']                     = $db;
		$GLOBALS['clm_test_now']             = '2030-01-15 12:00:00';
		$GLOBALS['clm_test_timezone']        = 'UTC';
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array(
				'clm_access_console'      => true,
				'clm_view_group_members' => true,
			)
		);

		try {
			$result   = Analysis::summary( 6 );
			$by_owner = array();
			foreach ( $result['participants'] as $participant ) {
				$by_owner[ $participant['groupId'] . ':' . $participant['id'] ] = $participant;
			}

			self::assertCount( 4, $by_owner );
			self::assertSame( 1, $by_owner['7:shared']['total'] );
			self::assertSame( 1, $by_owner['9:shared']['total'] );
			self::assertSame( 1, $by_owner['7:moved']['total'] );
			self::assertSame( 0, $by_owner['7:zero']['total'] );
			self::assertSame( 'Historical group ownership', $by_owner['9:shared']['usage']['reason'] );
			self::assertSame( 'Historical group ownership', $by_owner['7:moved']['usage']['reason'] );
			self::assertNotSame( 'Historical group ownership', $by_owner['7:shared']['usage']['reason'] );
			self::assertFalse( $by_owner['9:shared']['isCurrentGroupMember'] );
			self::assertFalse( $by_owner['7:moved']['isCurrentGroupMember'] );
			self::assertTrue( $by_owner['7:shared']['isCurrentGroupMember'] );
			self::assertSame( '', $by_owner['9:shared']['gender'] );
			self::assertFalse( $by_owner['9:shared']['isElder'] );
			self::assertFalse( $by_owner['9:shared']['isMinisterialServant'] );

			$assignment_call = array_values(
				array_filter(
					$db->prepared,
					static fn( array $call ): bool => str_contains( $call['query'], 'SELECT a.id,a.group_id assignment_group_id' )
				)
			)[0] ?? null;
			self::assertIsArray( $assignment_call );
			self::assertStringContainsString( 'WHERE a.group_id IN (%d,%d)', $assignment_call['query'] );
			self::assertSame(
				array( 'wp_clm_assignments', 'wp_clm_meeting_parts', 'wp_clm_meeting_weeks', 'wp_clm_participants', 7, 9, 2028, 2031 ),
				$assignment_call['args']
			);
		} finally {
			$GLOBALS['wpdb']                     = $original_wpdb;
			$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			$GLOBALS['clm_test_users']           = $original_users;
			$GLOBALS['clm_test_now']             = $original_now;
			$GLOBALS['clm_test_timezone']        = $original_timezone;
			$cache->setValue( null, $original_cache );
		}
	}

	public function test_group_active_counts_leave_out_people_past_their_last_day(): void {
		$original_wpdb     = $GLOBALS['wpdb'];
		$original_user_id  = $GLOBALS['clm_test_current_user_id'];
		$original_users    = $GLOBALS['clm_test_users'];
		$original_now      = $GLOBALS['clm_test_now'];
		$original_timezone = $GLOBALS['clm_test_timezone'];
		$cache             = new ReflectionProperty( Access::class, 'group_cache' );
		$original_cache    = $cache->getValue();
		$user_id           = 9922;
		$db                = new AnalysisWindowWpdb();
		$db->group_ids     = array( 7, 9 );
		// Today is 2030-01-15 in site time. The leave date is the inclusive last
		// day, and nothing clears the Active tick once it has passed.
		$db->members       = array(
			array( 'group_id' => 7, 'active' => 1, 'leave_date' => null ),
			array( 'group_id' => 7, 'active' => 1, 'leave_date' => '2030-01-15' ),
			array( 'group_id' => 7, 'active' => 1, 'leave_date' => '2030-01-14' ),
			array( 'group_id' => 7, 'active' => 0, 'leave_date' => null ),
			array( 'group_id' => 9, 'active' => 1, 'leave_date' => '2029-12-31' ),
			array( 'group_id' => 9, 'active' => 1, 'leave_date' => '2030-02-01' ),
		);
		$GLOBALS['wpdb']                     = $db;
		$GLOBALS['clm_test_now']             = '2030-01-15 12:00:00';
		$GLOBALS['clm_test_timezone']        = 'UTC';
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array(
				'clm_access_console'      => true,
				'clm_view_group_members' => true,
			)
		);

		try {
			$result = Analysis::summary( 6 );
			$calls  = array_values(
				array_filter(
					$db->prepared,
					static fn( array $call ): bool => str_contains( $call['query'], 'COUNT(p.id) total' )
				)
			);

			self::assertCount( 1, $calls );
			self::assertStringContainsString(
				'SUM(CASE WHEN p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s) THEN 1 ELSE 0 END) active',
				$calls[0]['query']
			);
			// The site's date first, for that clause, then the tables and the scope.
			self::assertSame( array( '2030-01-15', 'wp_clm_groups', 'wp_clm_participants', 7, 9 ), $calls[0]['args'] );
			// Every member still counts in the total; "active" keeps whoever leaves
			// today or later and drops whoever left yesterday or before.
			self::assertSame( array( 7 => 4, 9 => 2 ), array_column( $result['groups'], 'total', 'id' ) );
			self::assertSame( array( 7 => 2, 9 => 1 ), array_column( $result['groups'], 'active', 'id' ) );
		} finally {
			$GLOBALS['wpdb']                     = $original_wpdb;
			$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			$GLOBALS['clm_test_users']           = $original_users;
			$GLOBALS['clm_test_now']             = $original_now;
			$GLOBALS['clm_test_timezone']        = $original_timezone;
			$cache->setValue( null, $original_cache );
		}
	}

	public function test_group_aggregate_read_fails_closed(): void {
		$error = $this->summary_failure_for_query( 'COUNT(p.id) total' );
		self::assertInstanceOf( RuntimeException::class, $error );
		self::assertSame( 'Analysis groups could not be read.', $error->getMessage() );
	}

	public function test_field_service_aggregate_read_fails_closed(): void {
		$error = $this->summary_failure_for_query( 'SUM(COALESCE(hours,0)) hours' );
		self::assertInstanceOf( RuntimeException::class, $error );
		self::assertSame( 'Field-service analysis could not be read.', $error->getMessage() );
	}

	public function test_emergency_aggregate_reads_fail_closed(): void {
		$family_error = $this->summary_failure_for_query( 'emergency_families', true );
		self::assertInstanceOf( RuntimeException::class, $family_error );
		self::assertSame( 'Emergency-family analysis could not be read.', $family_error->getMessage() );

		$record_error = $this->summary_failure_for_query( 'emergency_records', true );
		self::assertInstanceOf( RuntimeException::class, $record_error );
		self::assertSame( 'Emergency-record analysis could not be read.', $record_error->getMessage() );
	}

	public function test_emergency_coverage_batches_mixed_and_zero_counts_and_ignores_rows_for_other_groups(): void {
		$original_wpdb     = $GLOBALS['wpdb'];
		$original_user_id  = $GLOBALS['clm_test_current_user_id'];
		$original_users    = $GLOBALS['clm_test_users'];
		$original_now      = $GLOBALS['clm_test_now'];
		$original_timezone = $GLOBALS['clm_test_timezone'];
		$cache             = new ReflectionProperty( Access::class, 'group_cache' );
		$original_cache    = $cache->getValue();
		$user_id           = 9923;
		$db                = new AnalysisWindowWpdb();
		$db->group_ids     = array( 11, 7, 15 );
		$db->emergency_family_rows = array(
			array( 'group_id' => '7', 'total' => '4' ),
			array( 'group_id' => '11', 'total' => '2' ),
			array( 'group_id' => '99', 'total' => '5' ),
		);
		$db->emergency_record_rows = array(
			array( 'group_id' => '11', 'total' => '3' ),
			array( 'group_id' => '99', 'total' => '8' ),
		);
		$GLOBALS['wpdb']                     = $db;
		$GLOBALS['clm_test_now']             = '2030-01-15 12:00:00';
		$GLOBALS['clm_test_timezone']        = 'UTC';
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array(
				'clm_access_console'     => true,
				'clm_view_group_members' => true,
				'clm_view_emergency'     => true,
			)
		);

		try {
			$result          = Analysis::summary( 6 );
			$emergency_calls = array_values(
				array_filter(
					$db->prepared,
					static fn( array $call ): bool => str_contains( $call['query'], 'SELECT group_id, COUNT(*) total FROM %i WHERE group_id IN' )
				)
			);

			self::assertCount( 2, $emergency_calls );
			self::assertSame(
				'SELECT group_id, COUNT(*) total FROM %i WHERE group_id IN (%d,%d,%d) GROUP BY group_id',
				$emergency_calls[0]['query']
			);
			self::assertSame(
				array( 'wp_clm_emergency_families', 11, 7, 15 ),
				$emergency_calls[0]['args']
			);
			self::assertSame(
				'SELECT group_id, COUNT(*) total FROM %i WHERE group_id IN (%d,%d,%d) GROUP BY group_id',
				$emergency_calls[1]['query']
			);
			self::assertSame(
				array( 'wp_clm_emergency_records', 11, 7, 15 ),
				$emergency_calls[1]['args']
			);
			self::assertSame( 0, $db->var_calls );
			self::assertSame(
				array(
					11 => array( 'families' => 2, 'records' => 3 ),
					7  => array( 'families' => 4, 'records' => 0 ),
					15 => array( 'families' => 0, 'records' => 0 ),
				),
				$result['emergencyCoverage']
			);
		} finally {
			$GLOBALS['wpdb']                     = $original_wpdb;
			$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			$GLOBALS['clm_test_users']           = $original_users;
			$GLOBALS['clm_test_now']             = $original_now;
			$GLOBALS['clm_test_timezone']        = $original_timezone;
			$cache->setValue( null, $original_cache );
		}
	}

	public function test_emergency_coverage_skips_queries_when_no_groups_are_authorized(): void {
		$original_wpdb     = $GLOBALS['wpdb'];
		$original_user_id  = $GLOBALS['clm_test_current_user_id'];
		$original_users    = $GLOBALS['clm_test_users'];
		$original_now      = $GLOBALS['clm_test_now'];
		$original_timezone = $GLOBALS['clm_test_timezone'];
		$cache             = new ReflectionProperty( Access::class, 'group_cache' );
		$original_cache    = $cache->getValue();
		$user_id           = 9924;
		$db                = new AnalysisWindowWpdb();
		$db->group_ids     = array( 7, 9, 11 );
		$GLOBALS['wpdb']                     = $db;
		$GLOBALS['clm_test_now']             = '2030-01-15 12:00:00';
		$GLOBALS['clm_test_timezone']        = 'UTC';
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array(
				'clm_access_console'     => true,
				'clm_view_group_members' => true,
				'clm_view_emergency'     => false,
			)
		);

		try {
			$result          = Analysis::summary( 6 );
			$emergency_calls = array_values(
				array_filter(
					$db->prepared,
					static fn( array $call ): bool => isset( $call['args'][0] )
						&& is_string( $call['args'][0] )
						&& ( str_contains( $call['args'][0], 'emergency_families' ) || str_contains( $call['args'][0], 'emergency_records' ) )
				)
			);

			self::assertSame( array(), $result['emergencyCoverage'] );
			self::assertCount( 0, $emergency_calls );
			self::assertSame( 0, $db->var_calls );
		} finally {
			$GLOBALS['wpdb']                     = $original_wpdb;
			$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			$GLOBALS['clm_test_users']           = $original_users;
			$GLOBALS['clm_test_now']             = $original_now;
			$GLOBALS['clm_test_timezone']        = $original_timezone;
			$cache->setValue( null, $original_cache );
		}
	}

	public function test_analysis_summary_uses_constant_query_count_for_ten_emergency_authorized_groups(): void {
		$original_wpdb     = $GLOBALS['wpdb'];
		$original_user_id  = $GLOBALS['clm_test_current_user_id'];
		$original_users    = $GLOBALS['clm_test_users'];
		$original_now      = $GLOBALS['clm_test_now'];
		$original_timezone = $GLOBALS['clm_test_timezone'];
		$cache             = new ReflectionProperty( Access::class, 'group_cache' );
		$original_cache    = $cache->getValue();
		$user_id           = 9925;
		$db                = new AnalysisWindowWpdb();
		$db->group_ids     = range( 1, 10 );
		$db->emergency_family_rows = array(
			array( 'group_id' => 1, 'total' => 3 ),
			array( 'group_id' => 10, 'total' => 2 ),
		);
		$db->emergency_record_rows = array(
			array( 'group_id' => 1, 'total' => 5 ),
		);
		$GLOBALS['wpdb']                     = $db;
		$GLOBALS['clm_test_now']             = '2030-01-15 12:00:00';
		$GLOBALS['clm_test_timezone']        = 'UTC';
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array(
				'clm_access_console'       => true,
				'clm_view_group_members'   => true,
				'clm_manage_field_service' => true,
				'clm_view_emergency'       => true,
			)
		);

		try {
			$result = Analysis::summary( 6 );

			self::assertSame( 7, $db->query_count );
			self::assertSame( 0, $db->var_calls );
			self::assertCount( 10, $result['emergencyCoverage'] );
			self::assertSame( array( 'families' => 3, 'records' => 5 ), $result['emergencyCoverage'][1] );
			self::assertSame( array( 'families' => 0, 'records' => 0 ), $result['emergencyCoverage'][5] );
			self::assertSame( array( 'families' => 2, 'records' => 0 ), $result['emergencyCoverage'][10] );
		} finally {
			$GLOBALS['wpdb']                     = $original_wpdb;
			$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			$GLOBALS['clm_test_users']           = $original_users;
			$GLOBALS['clm_test_now']             = $original_now;
			$GLOBALS['clm_test_timezone']        = $original_timezone;
			$cache->setValue( null, $original_cache );
		}
	}

	public function test_badges_wrap_cleanly_beside_long_names(): void {
		self::assertMatchesRegularExpression(
			'/\.clm-analysis-participant\s*\{[^}]*display:\s*flex;[^}]*flex-wrap:\s*wrap;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-analysis-participant-name\s*\{[^}]*overflow-wrap:\s*anywhere;/s',
			$this->styles
		);
		foreach ( array( 'above-share', 'below-share', 'within-share' ) as $status ) {
			self::assertStringContainsString( ".clm-badge.is-{$status}", $this->styles );
		}
	}

	/** @return array<string,mixed> */
	private function analysis_projection( string $id, int $group_id, string $first_name, string $last_name ): array {
		return array(
			'participant_id'                 => $id,
			'group_id'                       => $group_id,
			'first_name'                     => $first_name,
			'last_name'                      => $last_name,
			'gender'                         => 'M',
			'is_elder'                       => 0,
			'is_ministerial_servant'         => 0,
			'active'                         => 1,
			'recommendation_percentage'      => 100,
			'is_excluded_from_meeting_parts' => 0,
			'join_date'                      => '2028-01-01',
			'leave_date'                     => null,
			'created_at'                     => '2028-01-01 09:00:00',
		);
	}

	/** @return array<string,mixed> */
	private function assignment_projection(
		string $id,
		string $participant_id,
		int $owner_group_id,
		int $current_group_id,
		string $first_name,
		string $last_name,
		string $week_date
	): array {
		$month = array(
			'AUGUST'    => 8,
			'SEPTEMBER' => 9,
			'OCTOBER'   => 10,
		)[ explode( ' ', $week_date )[0] ];
		return array_merge(
			$this->analysis_projection( $participant_id, $current_group_id, $first_name, $last_name ),
			array(
				'id'                           => $id,
				'assignment_group_id'          => $owner_group_id,
				'participant_current_group_id' => $current_group_id,
				'role'                         => 'speaker',
				'part_type'                    => 'talk',
				'section'                      => 'treasures',
				'meeting_week_id'              => 'week-' . $id,
				'week_date'                    => $week_date,
				'month'                        => $month,
				'year'                         => 2029,
			)
		);
	}

	private function section( string $start_marker, string $end_marker ): string {
		$start = strpos( $this->client, $start_marker );
		$end   = strpos( $this->client, $end_marker, false === $start ? 0 : $start );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		return substr( $this->client, (int) $start, (int) $end - (int) $start );
	}

	private function summary_failure_for_query( string $query_fragment, bool $emergency = false ): Throwable {
		$original_wpdb      = $GLOBALS['wpdb'];
		$original_user_id   = $GLOBALS['clm_test_current_user_id'];
		$original_users     = $GLOBALS['clm_test_users'];
		$original_now       = $GLOBALS['clm_test_now'];
		$original_timezone  = $GLOBALS['clm_test_timezone'];
		$cache              = new ReflectionProperty( Access::class, 'group_cache' );
		$original_cache     = $cache->getValue();
		$user_id            = 9918;
		$db                 = new AnalysisWindowWpdb();
		$db->fail_results_matching = $query_fragment;
		$GLOBALS['wpdb']             = $db;
		$GLOBALS['clm_test_now']     = '2030-01-15 12:00:00';
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array(
				'clm_access_console'        => true,
				'clm_view_group_members'   => true,
				'clm_manage_field_service' => true,
				'clm_view_emergency'       => $emergency,
			)
		);

		try {
			Analysis::summary( 6 );
			return new RuntimeException( 'Expected the analysis read to fail closed.' );
		} catch ( Throwable $error ) {
			return $error;
		} finally {
			$GLOBALS['wpdb']                     = $original_wpdb;
			$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			$GLOBALS['clm_test_users']           = $original_users;
			$GLOBALS['clm_test_now']             = $original_now;
			$GLOBALS['clm_test_timezone']        = $original_timezone;
			$cache->setValue( null, $original_cache );
		}
	}
}
