<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Report_Delegates;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Self_Reports;
use PHPUnit\Framework\TestCase;

/** In-memory wpdb double for self-reporting and report permissions. */
final class SelfReportsWpdb {
	public string $prefix     = 'wp_';
	public string $users      = 'wp_users';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var list<int> */
	public array $userGroups = array( 3 );
	/** @var list<int> */
	public array $activeGroups = array( 3 );
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,array<string,mixed>> Keyed by participant|year|month. */
	public array $reports = array();
	/** @var array<string,array<string,mixed>> */
	public array $delegates = array();
	/** @var list<array{family_id:string,participant_id:string,can_report_for_family:int}> */
	public array $familyMembers = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var list<array{op:string,table:string,data:array<string,mixed>}> */
	public array $writes = array();
	/** Times a report alert looked for the notifications table (the table is never found here). */
	public int $notificationChecks = 0;
	/** @var list<array{participant_id:string,year:int,month:int,status:string,continuous?:int,continuous_applied_at?:?string}> Auxiliary pioneer applications. */
	public array $auxiliaryApplications = array();
	/** Whether reading the applications fails, as a database error would. */
	public bool $failAuxiliaryRead = false;
	/** Whether reading the months continuous service began with fails. */
	public bool $failContinuousRead = false;
	/** @var list<list<string>> The publishers each read of those months asked about. */
	public array $continuousReads = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'self_reports_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		if ( str_contains( $prepared['query'], 'd.subject_participant_id' ) ) {
			[ , , $delegate, $today ] = $prepared['args'];
			$current                  = fn( string $id ): bool => is_array( $this->participants[ $id ] ?? null )
				&& 1 === $this->participants[ $id ]['active']
				&& ( null === $this->participants[ $id ]['leave_date'] || $this->participants[ $id ]['leave_date'] >= $today );
			$out                      = array();
			foreach ( $this->delegates as $row ) {
				if ( $delegate === $row['delegate_participant_id'] && null === $row['revoked_at'] && $current( $row['subject_participant_id'] ) ) {
					$out[] = $row['subject_participant_id'];
				}
			}
			// The family half of the UNION: everyone else in a family the delegate reports for.
			if ( str_contains( $prepared['query'], 'me.can_report_for_family = 1' ) ) {
				foreach ( $this->familyMembers as $me ) {
					if ( $delegate !== $me['participant_id'] || 1 !== $me['can_report_for_family'] ) {
						continue;
					}
					foreach ( $this->familyMembers as $other ) {
						if ( $other['family_id'] === $me['family_id'] && $other['participant_id'] !== $delegate && $current( $other['participant_id'] ) ) {
							$out[] = $other['participant_id'];
						}
					}
				}
			}
			$out = array_values( array_unique( $out ) );
			usort(
				$out,
				fn( string $a, string $b ): int => array( $this->participants[ $a ]['last_name'], $this->participants[ $a ]['first_name'], $a )
					<=> array( $this->participants[ $b ]['last_name'], $this->participants[ $b ]['first_name'], $b )
			);
			return $out;
		}
		$haystack = $prepared['query'] . ' ' . implode( ' ', array_map( 'strval', $prepared['args'] ) );
		return str_contains( $haystack, 'overseer_groups' ) ? $this->userGroups : $this->activeGroups;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return array();
		}
		$query = $prepared['query'];
		$args  = $prepared['args'];
		if ( str_contains( $query, "WHERE status = 'approved' AND continuous = 1 AND continuous_applied_at IS NOT NULL AND participant_id IN (" ) ) {
			// The latest approved continuous application that was dealt with, per publisher.
			$ids                     = array_slice( $args, 1 );
			$this->continuousReads[] = $ids;
			$this->last_error        = $this->failContinuousRead ? 'forced failure' : '';
			$latest                  = array();
			foreach ( $this->failContinuousRead ? array() : $this->auxiliaryApplications as $row ) {
				if ( 'approved' === $row['status'] && 1 === ( $row['continuous'] ?? 0 ) && null !== ( $row['continuous_applied_at'] ?? null ) && in_array( $row['participant_id'], $ids, true ) ) {
					$latest[ $row['participant_id'] ] = max( $latest[ $row['participant_id'] ] ?? 0, $row['year'] * 100 + $row['month'] );
				}
			}
			$out = array();
			foreach ( $latest as $id => $period ) {
				$out[] = array(
					'participant_id' => $id,
					'period'         => (string) $period,
				);
			}
			return $out;
		}
		if ( str_contains( $query, "WHERE status = 'approved' AND participant_id IN (" ) ) {
			$this->last_error = $this->failAuxiliaryRead ? 'forced failure' : '';
			$count            = substr_count( explode( ') AND (', $query )[0], '%s' );
			$ids              = array_slice( $args, 1, $count );
			$codes            = array_slice( $args, 1 + $count, -1 );
			return array_values(
				array_filter(
					$this->auxiliaryApplications,
					fn ( array $row ): bool => ! $this->failAuxiliaryRead && 'approved' === $row['status'] && in_array( $row['participant_id'], $ids, true ) && in_array( $row['year'] * 100 + $row['month'], $codes, true )
				)
			);
		}
		if ( str_contains( $query, 'participant_id IN (' ) ) {
			$count   = substr_count( explode( ') AND (', $query )[0], '%s' );
			$ids     = array_slice( $args, 1, $count );
			$pairs   = array_chunk( array_slice( $args, 1 + $count, -1 ), 2 );
			$matches = array();
			foreach ( $this->reports as $row ) {
				foreach ( $pairs as [ $year, $month ] ) {
					if ( in_array( $row['participant_id'], $ids, true ) && $year === $row['year'] && $month === $row['month'] ) {
						$matches[] = $row;
					}
				}
			}
			return $matches;
		}
		if ( str_contains( $query, 'WHERE id IN (' ) ) {
			return array_values( array_filter( array_map( fn( $id ) => $this->participants[ $id ] ?? null, array_slice( $args, 1 ) ) ) );
		}
		if ( str_contains( $query, 'd.revoked_at IS NULL' ) && str_contains( $query, 'delegate_first' ) ) {
			$out = array();
			foreach ( $this->delegates as $row ) {
				if ( null !== $row['revoked_at'] ) {
					continue;
				}
				$delegate = $this->participants[ $row['delegate_participant_id'] ];
				$subject  = $this->participants[ $row['subject_participant_id'] ];
				$out[]    = $row + array(
					'delegate_first' => $delegate['first_name'],
					'delegate_last'  => $delegate['last_name'],
					'subject_first'  => $subject['first_name'],
					'subject_last'   => $subject['last_name'],
				);
			}
			return $out;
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
		$query = $prepared['query'];
		$args  = $prepared['args'];
		if ( str_contains( $query, 'month = %d AND year = %d FOR UPDATE' ) ) {
			return $this->reports[ $args[1] . '|' . $args[3] . '|' . $args[2] ] ?? null;
		}
		if ( str_contains( (string) $args[0], 'participants' ) ) {
			return $this->participants[ $args[1] ] ?? null;
		}
		return null;
	}

	public function esc_like( string $text ): string {
		return $text;
	}

	public function get_var( string $token ): mixed {
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null !== $prepared && str_starts_with( $prepared['query'], 'SHOW TABLES LIKE' ) && str_contains( (string) ( $prepared['args'][0] ?? '' ), 'notifications' ) ) {
			++$this->notificationChecks;
			return null;
		}
		if ( null === $prepared || ! str_contains( (string) ( $prepared['args'][0] ?? '' ), 'report_delegates' ) ) {
			return null;
		}
		$args = $prepared['args'];
		foreach ( $this->delegates as $row ) {
			if ( null !== $row['revoked_at'] ) {
				continue;
			}
			if ( str_contains( $prepared['query'], 'delegate_participant_id = %s' ) && $row['delegate_participant_id'] === $args[1] && $row['subject_participant_id'] === $args[2] ) {
				return $row['id'];
			}
			if ( str_contains( $prepared['query'], 'WHERE id = %s' ) && $row['id'] === $args[1] ) {
				return $row['id'];
			}
		}
		return null;
	}

	public function query( string $query ): int {
		unset( $query );
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'audit' ) ) {
			$this->auditRows[] = $data;
			return 1;
		}
		$this->writes[] = array(
			'op'    => 'insert',
			'table' => $table,
			'data'  => $data,
		);
		if ( str_contains( $table, 'field_service_reports' ) ) {
			$this->reports[ $data['participant_id'] . '|' . $data['year'] . '|' . $data['month'] ] = $data;
		}
		if ( str_contains( $table, 'report_delegates' ) ) {
			$this->delegates[ $data['id'] ] = $data;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int {
		$this->writes[] = array(
			'op'    => 'update',
			'table' => $table,
			'data'  => $data + array( 'where' => $where['id'] ),
		);
		if ( str_contains( $table, 'field_service_reports' ) ) {
			foreach ( $this->reports as $key => $row ) {
				if ( $row['id'] === $where['id'] ) {
					$this->reports[ $key ] = array_replace( $row, $data );
				}
			}
		}
		if ( str_contains( $table, 'report_delegates' ) && isset( $this->delegates[ $where['id'] ] ) ) {
			$this->delegates[ $where['id'] ] = array_replace( $this->delegates[ $where['id'] ], $data );
		}
		return 1;
	}
}

final class SelfReportsTest extends TestCase {
	private mixed $originalWpdb;
	private mixed $originalSsl;
	private string $originalNow;
	private string $originalTimezone;
	private string $originalSession;
	private SelfReportsWpdb $db;
	private static int $nextUserId = 987900;

	protected function setUp(): void {
		$this->originalWpdb           = $GLOBALS['wpdb'];
		$this->originalSsl            = $GLOBALS['clm_test_ssl'] ?? null;
		$this->originalNow            = (string) $GLOBALS['clm_test_now'];
		$this->originalTimezone       = (string) $GLOBALS['clm_test_timezone'];
		$this->originalSession        = (string) ( $GLOBALS['clm_test_session_token'] ?? '' );
		$GLOBALS['clm_test_ssl']      = true;
		$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
		$GLOBALS['clm_test_now']      = '2030-03-10 10:00:00';
		$this->db                     = new SelfReportsWpdb();
		$GLOBALS['wpdb']              = $this->db;
		$this->db->participants       = array(
			'parent' => self::participant( 'parent', 'Ruth', 'Moyo', 'regular' ),
			'child'  => self::participant( 'child', 'Anele', 'Moyo' ),
			'other'  => self::participant( 'other', 'Sipho', 'Dlamini' ),
			'gone'   => array_replace( self::participant( 'gone', 'Former', 'Member' ), array( 'active' => 0 ) ),
		);
		$this->db->delegates          = array(
			'grant-child'   => self::delegate( 'grant-child', 'parent', 'child' ),
			'grant-gone'    => self::delegate( 'grant-gone', 'parent', 'gone' ),
			'grant-revoked' => array_replace( self::delegate( 'grant-revoked', 'parent', 'other' ), array( 'revoked_at' => '2030-01-01 00:00:00' ) ),
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_ssl']             = $this->originalSsl;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_timezone']        = $this->originalTimezone;
		$GLOBALS['clm_test_session_token']   = $this->originalSession;
		$GLOBALS['clm_test_current_user_id'] = 0;
	}

	public function test_open_months_are_last_month_and_this_month_in_site_time(): void {
		self::assertSame(
			array(
				array(
					'month' => 2,
					'year'  => 2030,
				),
				array(
					'month' => 3,
					'year'  => 2030,
				),
			),
			Self_Reports::open_periods()
		);
		$GLOBALS['clm_test_now'] = '2031-01-01 00:30:00';
		self::assertSame(
			array(
				array(
					'month' => 12,
					'year'  => 2030,
				),
				array(
					'month' => 1,
					'year'  => 2031,
				),
			),
			Self_Reports::open_periods()
		);
	}

	public function test_a_month_is_asked_for_only_from_the_first_of_the_next_month_in_site_time(): void {
		$months = static fn( array $overview ): array => array_map(
			static fn( array $entry ): array => array( $entry['month'], $entry['due'], $entry['dueFrom'] ),
			$overview['people'][0]['reports']
		);

		// 10 March: February is due; March is still running, so it is open but not asked for.
		self::assertSame( array( array( 2, true, '2030-03-01' ), array( 3, false, '2030-04-01' ) ), $months( Self_Reports::overview( 'parent' ) ) );

		// The last evening of March in the congregation's time zone is still March.
		$GLOBALS['clm_test_now'] = '2030-03-31 23:59:00';
		self::assertSame( array( array( 2, true, '2030-03-01' ), array( 3, false, '2030-04-01' ) ), $months( Self_Reports::overview( 'parent' ) ) );

		// From 1 April March is asked for, even when it was never sent, and April is not.
		$GLOBALS['clm_test_now'] = '2030-04-01 00:00:00';
		self::assertSame( array( array( 3, true, '2030-04-01' ), array( 4, false, '2030-05-01' ) ), $months( Self_Reports::overview( 'parent' ) ) );

		// A new year rolls the months over.
		$GLOBALS['clm_test_now'] = '2031-01-01 00:30:00';
		self::assertSame( array( array( 12, true, '2031-01-01' ), array( 1, false, '2031-02-01' ) ), $months( Self_Reports::overview( 'parent' ) ) );
		self::assertSame( '2030-03-01', Self_Reports::due_from( 2, 2030 ) );
		self::assertSame( '2031-01-01', Self_Reports::due_from( 12, 2030 ) );
	}

	public function test_staff_screens_open_on_the_latest_month_whose_reports_are_due(): void {
		// 10 March: February is the latest month due; March is still running.
		self::assertSame(
			array(
				'month' => 2,
				'year'  => 2030,
			),
			Self_Reports::latest_due_period()
		);

		// The last evening of March in the congregation's time zone is still March.
		$GLOBALS['clm_test_now'] = '2030-03-31 23:59:00';
		self::assertSame(
			array(
				'month' => 2,
				'year'  => 2030,
			),
			Self_Reports::latest_due_period()
		);

		// From 1 April, March.
		$GLOBALS['clm_test_now'] = '2030-04-01 00:00:00';
		self::assertSame(
			array(
				'month' => 3,
				'year'  => 2030,
			),
			Self_Reports::latest_due_period()
		);

		// A new year: December.
		$GLOBALS['clm_test_now'] = '2031-01-01 00:30:00';
		self::assertSame(
			array(
				'month' => 12,
				'year'  => 2030,
			),
			Self_Reports::latest_due_period()
		);

		// Always the one month the publisher's report form says is due.
		foreach ( array( '2030-03-10 10:00:00', '2030-04-01 00:00:00', '2030-12-31 23:59:00', '2031-01-01 00:00:00' ) as $now ) {
			$GLOBALS['clm_test_now'] = $now;
			$due                     = array_values(
				array_filter(
					Self_Reports::overview( 'parent' )['people'][0]['reports'],
					static fn( array $month ): bool => $month['due']
				)
			);
			self::assertCount( 1, $due, $now );
			self::assertSame(
				Self_Reports::latest_due_period(),
				array(
					'month' => $due[0]['month'],
					'year'  => $due[0]['year'],
				),
				$now
			);
		}
	}

	public function test_phones_asking_for_no_month_get_the_latest_month_whose_reports_are_due(): void {
		$device   = new ReflectionProperty( Mobile::class, 'device' );
		$previous = $device->getValue();
		try {
			// An administrator phone with no groups: the answer still names its month.
			$device->setValue(
				null,
				array(
					'participant_id' => null,
					'mode'           => 'admin',
					'scopes'         => 'field-service:read field-service:write',
				)
			);
			$GLOBALS['clm_test_now'] = '2030-04-01 00:30:00';
			$period                  = static fn( array $answer ): array => array( $answer['month'], $answer['year'] );

			self::assertSame( array( 3, 2030 ), $period( Mobile::field_service() ) );
			self::assertSame( array( 3, 2030 ), $period( Mobile::field_service( '', '' ) ) );
			self::assertSame( array(), Mobile::field_service()['reports'] );

			// A month that is asked for is answered as before, this month included: older apps always ask.
			self::assertSame( array( 4, 2030 ), $period( Mobile::field_service( '4', '2030' ) ) );
			self::assertSame( array( 11, 2029 ), $period( Mobile::field_service( 11, 2029 ) ) );

			// Half a month is still refused.
			foreach ( array( array( null, '2030' ), array( '4', null ), array( '', '2030' ), array( '13', null ) ) as [ $month, $year ] ) {
				try {
					Mobile::field_service( $month, $year );
					self::fail( 'A month without a year (or a year without a month) was accepted.' );
				} catch ( Domain_Error $error ) {
					self::assertSame( array( 400, 'invalid_request' ), array( $error->status(), $error->error_code() ) );
				}
			}
		} finally {
			$device->setValue( null, $previous );
		}
	}

	public function test_no_report_is_asked_for_a_month_before_the_publisher_joined(): void {
		$this->db->participants['child']['join_date'] = '2030-03-05';
		$this->db->participants['other']['join_date'] = '2030-02-28';

		$child = Self_Reports::overview( 'parent' )['people'][1];

		self::assertSame( 'child', $child['participantId'] );
		self::assertFalse( $child['reports'][0]['due'], 'February is before Anele joined.' );
		self::assertNull( $child['reports'][0]['dueFrom'], 'No February report is expected at all.' );
		self::assertSame( array( false, '2030-04-01' ), array( $child['reports'][1]['due'], $child['reports'][1]['dueFrom'] ) );
		// Joining on the last day of a month still makes that month due.
		self::assertTrue( Self_Reports::overview( 'other' )['people'][0]['reports'][0]['due'] );
		self::assertArrayNotHasKey( 'membership', $child, 'Membership dates never reach the device.' );
	}

	public function test_report_form_matches_the_shared_contract_fixture(): void {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-self-reports-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			32,
			JSON_THROW_ON_ERROR
		);
		self::assertIsArray( $fixture );
		self::assertSame( array( 'description', 'today', 'timezone', 'joinDates', 'reminderSchedule', 'overview' ), array_keys( $fixture ) );
		$GLOBALS['clm_test_timezone'] = $fixture['timezone'];
		$GLOBALS['clm_test_now']      = $fixture['today'] . ' 09:00:00';
		$this->db->participants       = array(
			'p-ruth'  => self::participant( 'p-ruth', 'Ruth', 'Moyo', 'regular' ),
			'p-sipho' => self::participant( 'p-sipho', 'Sipho', 'Dlamini' ),
			'p-anele' => self::participant( 'p-anele', 'Anele', 'Moyo' ),
			'p-thabo' => array_replace( self::participant( 'p-thabo', 'Thabo', 'Nkosi' ), array( 'join_date' => $fixture['joinDates']['p-thabo'] ) ),
		);
		$this->db->delegates          = array(
			'grant-sipho' => self::delegate( 'grant-sipho', 'p-ruth', 'p-sipho' ),
			'grant-anele' => self::delegate( 'grant-anele', 'p-ruth', 'p-anele' ),
			'grant-thabo' => self::delegate( 'grant-thabo', 'p-ruth', 'p-thabo' ),
		);
		$this->db->reports            = array(
			'p-ruth|2026|10'  => array_replace( self::report( 'r-ruth-oct', 'p-ruth', 10, 2026, 'Pioneer school week', 'p-ruth', '50.5' ), array( 'bible_studies' => 2, 'credit_hours' => '12.50' ) ),
			'p-sipho|2026|10' => self::report( 'r-sipho-oct', 'p-sipho', 10, 2026, 'Secretary note', null ),
		);

		self::assertSame( $fixture['overview'], Self_Reports::overview( 'p-ruth' ) );

		// The phone's answer is the same with the reminder settings beside it.
		$device   = new ReflectionProperty( Mobile::class, 'device' );
		$previous = $device->getValue();
		try {
			$device->setValue(
				null,
				array(
					'participant_id' => 'p-ruth',
					'mode'           => 'participant',
				)
			);
			self::assertSame( $fixture['overview'] + array( 'reminderSchedule' => $fixture['reminderSchedule'] ), Mobile::self_reports() );
		} finally {
			$device->setValue( null, $previous );
		}

		// Ruth sent October and November is still running, so only Anele's unsent October is asked for.
		$asked = array();
		foreach ( Self_Reports::overview( 'p-ruth' )['people'] as $person ) {
			foreach ( $person['reports'] as $entry ) {
				if ( $entry['due'] && null === $entry['report'] ) {
					$asked[] = $person['participantId'] . ' ' . $entry['month'];
				}
			}
		}
		self::assertSame( array( 'p-anele 10' ), $asked );
	}

	public function test_an_approved_auxiliary_pioneer_month_is_marked_and_every_other_month_is_unchanged(): void {
		$plain                           = Self_Reports::overview( 'parent' );
		$application                     = static fn ( string $person, int $month, string $status ): array => array(
			'participant_id' => $person,
			'year'           => 2030,
			'month'          => $month,
			'status'         => $status,
		);
		$this->db->auxiliaryApplications = array(
			$application( 'child', 3, 'approved' ),
			// Waiting, declined and withdrawn applications approve nothing; neither does a month that is not open.
			$application( 'child', 2, 'open' ),
			$application( 'parent', 2, 'declined' ),
			$application( 'parent', 3, 'withdrawn' ),
			$application( 'child', 4, 'approved' ),
			// Someone this device does not report for.
			$application( 'other', 3, 'approved' ),
		);

		$marked = Self_Reports::overview( 'parent' );
		$child  = $marked['people'][1];
		self::assertSame( 'child', $child['participantId'] );
		self::assertSame( array( 'month', 'year', 'due', 'dueFrom', 'report', 'auxiliaryApproved' ), array_keys( $child['reports'][1] ) );
		self::assertTrue( $child['reports'][1]['auxiliaryApproved'] );
		self::assertNull( $child['reports'][1]['report'], 'Approval never writes the report: the publisher still sends it.' );
		self::assertArrayNotHasKey( 'auxiliaryApproved', $child['reports'][0], 'Left out, never false.' );
		foreach ( $marked['people'][0]['reports'] as $entry ) {
			self::assertArrayNotHasKey( 'auxiliaryApproved', $entry );
		}
		// Nothing else in the form changed, and nothing was written.
		unset( $child['reports'][1]['auxiliaryApproved'] );
		$marked['people'][1] = $child;
		self::assertSame( $plain, $marked );
		self::assertSame( array(), $this->db->writes );

		// The form still loads when the applications cannot be read.
		$this->db->failAuxiliaryRead = true;
		$logged                      = array();
		add_action(
			'clm_overseer_internal_error',
			static function ( string $area, string $detail ) use ( &$logged ): void {
				$logged[] = array( $area, $detail );
			},
			10,
			2
		);
		self::assertSame( $plain, Self_Reports::overview( 'parent' ) );
		self::assertContains( array( 'self_reports', 'auxiliary_pioneer_unreadable' ), $logged );
	}

	public function test_a_continuous_approval_does_not_tick_the_month_before_it_began(): void {
		// The tick on the record is per person and is set on the first day of
		// the approved month: the day the month before falls due.
		$this->db->participants['child']['is_continuous_auxiliary'] = 1;
		$this->db->auxiliaryApplications                            = array(
			// An earlier single month, and an earlier continuous one: the latest decides.
			self::application( 'child', 2026, 9, 'approved' ),
			self::application( 'child', 2026, 10, 'approved', '2026-10-01 00:05:00' ),
			self::application( 'child', 2027, 1, 'approved', '2027-01-01 00:05:00' ),
		);
		$child = static fn (): array => Self_Reports::overview( 'parent' )['people'][1];

		// 1 January: December is due and open, and it was not an auxiliary pioneer month.
		$GLOBALS['clm_test_now'] = '2027-01-01 10:00:00';
		$january                 = $child();
		self::assertSame( 'child', $january['participantId'] );
		self::assertFalse( $january['isContinuousAuxiliary'], 'The per-person flag would tick December too.' );
		self::assertSame( array( 12, 2026, true ), array( $january['reports'][0]['month'], $january['reports'][0]['year'], $january['reports'][0]['due'] ) );
		self::assertArrayNotHasKey( 'auxiliaryApproved', $january['reports'][0], 'December is not pre-ticked.' );
		self::assertSame( 1, $january['reports'][1]['month'] );
		self::assertTrue( $january['reports'][1]['auxiliaryApproved'], 'January is.' );
		self::assertSame( array( array( 'child' ) ), $this->db->continuousReads, 'One read, for the ticked people only.' );
		// The month is marked from the continuous application itself, not only as the approved month.
		$this->db->failAuxiliaryRead = true;
		self::assertTrue( $child()['reports'][1]['auxiliaryApproved'] );
		self::assertArrayNotHasKey( 'auxiliaryApproved', $child()['reports'][0] );
		$this->db->failAuxiliaryRead = false;
		// Still so on the last day of January.
		$GLOBALS['clm_test_now'] = '2027-01-31 21:00:00';
		self::assertFalse( $child()['isContinuousAuxiliary'] );

		// February: both open months are January or later, so they follow the flag again.
		$GLOBALS['clm_test_now'] = '2027-02-01 10:00:00';
		$february                = $child();
		self::assertTrue( $february['isContinuousAuxiliary'] );
		self::assertSame( array( 1, 2 ), array_column( $february['reports'], 'month' ) );
		self::assertTrue( $february['reports'][0]['auxiliaryApproved'], 'January is still its approved month.' );
		self::assertArrayNotHasKey( 'auxiliaryApproved', $february['reports'][1], 'February follows the flag alone.' );
		self::assertSame( array(), $this->db->writes );
	}

	public function test_a_current_month_continuous_approval_does_not_tick_the_previous_month(): void {
		// Approved on 5 December for December: the record is ticked at once, while November is still open and due.
		$this->db->participants['child']['is_continuous_auxiliary'] = 1;
		$this->db->auxiliaryApplications                            = array(
			self::application( 'child', 2026, 12, 'approved', '2026-12-05 09:00:00' ),
		);
		$GLOBALS['clm_test_now']                                    = '2026-12-05 10:00:00';
		$child = Self_Reports::overview( 'parent' )['people'][1];
		self::assertFalse( $child['isContinuousAuxiliary'] );
		self::assertSame( array( 11, 12 ), array_column( $child['reports'], 'month' ) );
		self::assertTrue( $child['reports'][0]['due'] );
		self::assertArrayNotHasKey( 'auxiliaryApproved', $child['reports'][0], 'November is not pre-ticked.' );
		self::assertTrue( $child['reports'][1]['auxiliaryApproved'] );

		$GLOBALS['clm_test_now'] = '2027-01-01 10:00:00';
		$child                   = Self_Reports::overview( 'parent' )['people'][1];
		self::assertTrue( $child['isContinuousAuxiliary'], 'December and January both follow the flag.' );
		self::assertArrayNotHasKey( 'auxiliaryApproved', $child['reports'][1] );
	}

	public function test_a_continuous_tick_set_by_hand_is_answered_as_it_is_stored(): void {
		$GLOBALS['clm_test_now'] = '2027-01-01 10:00:00';
		$plain                   = Self_Reports::overview( 'parent' );
		self::assertSame( array(), $this->db->continuousReads, 'Nobody is ticked: the applications are not read for it.' );
		self::assertFalse( $plain['people'][1]['isContinuousAuxiliary'] );

		$this->db->participants['child']['is_continuous_auxiliary'] = 1;
		$expected                                       = $plain;
		$expected['people'][1]['isContinuousAuxiliary'] = true;
		// No application at all.
		self::assertSame( $expected, Self_Reports::overview( 'parent' ) );
		// Applications that did not set the tick: declined, waiting for the month to start, or someone else's.
		$this->db->auxiliaryApplications = array(
			self::application( 'child', 2027, 1, 'declined', null, 1 ),
			self::application( 'child', 2027, 1, 'withdrawn', '2027-01-01 00:05:00' ),
			self::application( 'other', 2027, 1, 'approved', '2027-01-01 00:05:00' ),
		);
		self::assertSame( $expected, Self_Reports::overview( 'parent' ) );
		// Ticked already when an application for a month still to come was approved: that application did not set it.
		$this->db->auxiliaryApplications = array(
			self::application( 'child', 2027, 2, 'approved', '2027-01-20 09:00:00' ),
		);
		$GLOBALS['clm_test_now']         = '2027-01-20 10:00:00';
		self::assertSame( $expected, Self_Reports::overview( 'parent' ) );

		// A held-back tick is answered as stored when the applications cannot be read, and the form still loads.
		$this->db->auxiliaryApplications = array(
			self::application( 'child', 2027, 1, 'approved', '2027-01-01 00:05:00' ),
		);
		$this->db->failContinuousRead    = true;
		$logged                          = array();
		add_action(
			'clm_overseer_internal_error',
			static function ( string $area, string $detail ) use ( &$logged ): void {
				$logged[] = array( $area, $detail );
			},
			10,
			2
		);
		$unreadable = Self_Reports::overview( 'parent' )['people'][1];
		self::assertTrue( $unreadable['isContinuousAuxiliary'] );
		self::assertArrayNotHasKey( 'auxiliaryApproved', $unreadable['reports'][0] );
		self::assertContains( array( 'self_reports', 'auxiliary_pioneer_unreadable' ), $logged );
	}

	public function test_overview_lists_the_device_publisher_then_people_they_report_for(): void {
		$this->db->reports = array(
			'parent|2030|2' => self::report( 'r-parent-feb', 'parent', 2, 2030, 'Thanks', 'parent', '42' ),
			'child|2030|2'  => self::report( 'r-child-feb', 'child', 2, 2030, 'Private secretary note', null ),
			'child|2030|3'  => self::report( 'r-child-mar', 'child', 3, 2030, 'From my phone', 'child' ),
		);

		$overview = Self_Reports::overview( 'parent' );

		self::assertSame( array( 'parent', 'child' ), array_column( $overview['people'], 'participantId' ), 'Inactive people and revoked permissions are left out.' );
		self::assertTrue( $overview['people'][0]['isSelf'] );
		self::assertSame( 'regular', $overview['people'][0]['pioneerStatus'] );
		self::assertSame( 'Anele Moyo', $overview['people'][1]['displayName'] );

		$parent_feb = $overview['people'][0]['reports'][0]['report'];
		self::assertSame( 'you', $parent_feb['sentBy'] );
		self::assertFalse( $parent_feb['locked'] );
		self::assertSame( 'Thanks', $parent_feb['remarks'] );
		self::assertSame( 42.0, $parent_feb['hours'] );
		self::assertNull( $overview['people'][0]['reports'][1]['report'] );

		$child_feb = $overview['people'][1]['reports'][0]['report'];
		self::assertSame( 'congregation', $child_feb['sentBy'] );
		self::assertTrue( $child_feb['locked'] );
		self::assertNull( $child_feb['remarks'], 'Remarks the secretary recorded never reach a phone.' );
		self::assertSame( 'publisher', $overview['people'][1]['reports'][1]['report']['sentBy'] );
	}

	public function test_a_family_member_ticked_to_report_reports_for_the_rest_of_the_family(): void {
		$this->db->delegates     = array();
		$this->db->participants += array(
			'spouse' => self::participant( 'spouse', 'Thabo', 'Moyo' ),
			'baby'   => self::participant( 'baby', 'Zola', 'Moyo' ),
		);
		$this->db->familyMembers = array(
			array(
				'family_id'             => 'moyo',
				'participant_id'        => 'parent',
				'can_report_for_family' => 1,
			),
			array(
				'family_id'             => 'moyo',
				'participant_id'        => 'spouse',
				'can_report_for_family' => 0,
			),
			array(
				'family_id'             => 'moyo',
				'participant_id'        => 'child',
				'can_report_for_family' => 0,
			),
			array(
				'family_id'             => 'moyo',
				'participant_id'        => 'gone',
				'can_report_for_family' => 0,
			),
			array(
				'family_id'             => 'dlamini',
				'participant_id'        => 'other',
				'can_report_for_family' => 0,
			),
		);

		self::assertSame(
			array( 'parent', 'child', 'spouse' ),
			array_column( Self_Reports::overview( 'parent' )['people'], 'participantId' ),
			'The ticked member reports for every current member of their own family, and no one else.'
		);
		self::assertSame(
			array( 'spouse' ),
			array_column( Self_Reports::overview( 'spouse' )['people'], 'participantId' ),
			'A member who is not ticked reports only for themselves.'
		);

		// A one-to-one permission still works alongside the family, without duplicates.
		$this->db->delegates = array(
			'grant-child' => self::delegate( 'grant-child', 'parent', 'child' ),
			'grant-other' => self::delegate( 'grant-other', 'parent', 'other' ),
		);
		self::assertSame(
			array( 'parent', 'other', 'child', 'spouse' ),
			array_column( Self_Reports::overview( 'parent' )['people'], 'participantId' )
		);
	}

	public function test_overview_requires_an_active_device_publisher(): void {
		$this->db->participants['parent']['leave_date'] = '2030-03-09';

		try {
			Self_Reports::overview( 'parent' );
			self::fail( 'A departed publisher kept a report form.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'participant_required', $error->error_code() );
		}
	}

	public function test_sending_a_report_records_who_sent_it(): void {
		$this->db->reports['child|2030|3'] = self::report( 'r-child-mar', 'child', 3, 2030, '', 'child' );

		$overview = Self_Reports::submit(
			'parent',
			self::input(
				'parent',
				3,
				array(
					'hours'   => 51.5,
					'remarks' => 'Pioneer school week',
				)
			)
		);

		$saved = $this->db->reports['parent|2030|3'];
		self::assertSame( 'parent', $saved['submitted_by_participant_id'] );
		self::assertSame( 3, $saved['group_id'] );
		self::assertNull( $saved['remarks'], 'Remarks are only stored encrypted.' );
		self::assertSame( 'Pioneer school week', Security::decrypt_json( (string) $saved['private_payload_encrypted'], 'field_service.private', (string) $saved['id'], 3 )['remarks'] );
		self::assertSame( 'you', $overview['people'][0]['reports'][1]['report']['sentBy'] );

		Self_Reports::submit( 'parent', self::input( 'child', 3, array( 'bibleStudies' => 1 ) ) );

		self::assertSame( 'parent', $this->db->reports['child|2030|3']['submitted_by_participant_id'] );
		self::assertSame( 'r-child-mar', $this->db->reports['child|2030|3']['id'], 'Correcting a report keeps the same row.' );
		$audits = array_values( array_filter( $this->db->auditRows, static fn( array $row ): bool => 'field_service.self_report' === ( $row['action_name'] ?? '' ) ) );
		self::assertCount( 2, $audits );
		self::assertStringContainsString( '"kind":"for-self"', (string) $audits[0]['metadata'] );
		self::assertStringContainsString( '"kind":"for-someone-else"', (string) $audits[1]['metadata'] );
		self::assertStringContainsString( '"source":"participant-app"', (string) $audits[1]['metadata'] );
	}

	public function test_sending_the_same_report_again_writes_nothing_and_tells_nobody(): void {
		$this->db->reports['parent|2030|3'] = self::report( 'r-parent-mar', 'parent', 3, 2030, 'Pioneer school week', 'parent', '51.50' );

		// A retry after a lost answer, or Send tapped again: the stored DECIMAL "51.50" is the same 51.5 hours.
		Self_Reports::submit(
			'parent',
			self::input(
				'parent',
				3,
				array(
					'hours'   => 51.5,
					'remarks' => 'Pioneer school week',
				)
			)
		);

		self::assertSame( array(), $this->db->writes );
		self::assertSame( 0, $this->db->notificationChecks, 'An unchanged report must not tell the group overseer it was updated.' );
		self::assertSame( '2030-02-28 10:00:00', $this->db->reports['parent|2030|3']['updated_at'] );
		self::assertSame( array(), array_filter( $this->db->auditRows, static fn( array $row ): bool => 'field_service.self_report' === ( $row['action_name'] ?? '' ) ) );

		// A real change (here only the remarks) is saved and reported once.
		Self_Reports::submit(
			'parent',
			self::input(
				'parent',
				3,
				array(
					'hours'   => 51.5,
					'remarks' => 'Two pioneer school weeks',
				)
			)
		);

		self::assertCount( 1, $this->db->writes );
		self::assertSame( 'update', $this->db->writes[0]['op'] );
		self::assertSame( 1, $this->db->notificationChecks );
		$saved = $this->db->reports['parent|2030|3'];
		self::assertSame( 'Two pioneer school weeks', Security::decrypt_json( (string) $saved['private_payload_encrypted'], 'field_service.private', 'r-parent-mar', 3 )['remarks'] );
	}

	public function test_a_report_from_an_older_app_keeps_the_stored_credit_hours(): void {
		$this->db->reports['parent|2030|3'] = array_replace( self::report( 'r-parent-mar', 'parent', 3, 2030, 'Cart', 'parent', '51.50' ), array( 'credit_hours' => '12.50' ) );
		$credit                             = fn(): mixed => $this->db->reports['parent|2030|3']['credit_hours'];

		// The same report again, without the key: nothing changed, so nothing is written.
		Self_Reports::submit( 'parent', self::input( 'parent', 3, array( 'hours' => 51.5, 'remarks' => 'Cart' ) ) );
		self::assertSame( array(), $this->db->writes );

		// A correction from the older app changes what it knows and leaves the credit hours.
		$overview = Self_Reports::submit( 'parent', self::input( 'parent', 3, array( 'hours' => 40, 'remarks' => 'Cart' ) ) );
		self::assertSame( 12.5, (float) $credit() );
		self::assertSame( 12.5, $overview['people'][0]['reports'][1]['report']['creditHours'] );
		self::assertSame( 40.0, $overview['people'][0]['reports'][1]['report']['hours'], 'Credit hours are never part of the hours.' );

		// Someone who no longer reports credit hours sends from the older app: the stored ones still stay.
		$this->db->participants['parent']['pioneer_status'] = 'none';
		Self_Reports::submit( 'parent', self::input( 'parent', 3, array( 'bibleStudies' => 1 ) ) );
		self::assertSame( 12.5, (float) $credit() );
		$this->db->participants['parent']['pioneer_status'] = 'regular';

		// Only a sent value changes them.
		Self_Reports::submit( 'parent', self::input( 'parent', 3, array( 'creditHours' => 3.25 ) ) );
		self::assertSame( 3.25, (float) $credit() );
		foreach ( array( null, '', 0 ) as $none ) {
			$this->db->reports['parent|2030|3']['credit_hours'] = '12.50';
			Self_Reports::submit( 'parent', self::input( 'parent', 3, array( 'creditHours' => $none ) ) );
			self::assertNull( $credit(), var_export( $none, true ) );
		}

		// The audit trail never holds the figures.
		foreach ( $this->db->auditRows as $row ) {
			self::assertStringNotContainsStringIgnoringCase( 'credit', (string) json_encode( $row ) );
		}
	}

	public function test_credit_hours_are_checked_like_hours_and_only_from_those_who_report_them(): void {
		foreach ( array( -1, 744.01, 1.234, 'abc', array( 1 ), true ) as $bad ) {
			try {
				Self_Reports::submit( 'parent', self::input( 'parent', 3, array( 'creditHours' => $bad ) ) );
				self::fail( 'Accepted credit hours: ' . var_export( $bad, true ) );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status() );
			}
		}
		try {
			Self_Reports::submit( 'child', self::input( 'child', 3, array( 'creditHours' => 2 ) ) );
			self::fail( 'A publisher who is not a pioneer sent credit hours.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( array( 400, 'credit_not_reported' ), array( $error->status(), $error->error_code() ) );
		}
		// Auxiliary pioneering brings hours, not credit hours.
		try {
			Self_Reports::submit( 'child', self::input( 'child', 3, array( 'auxiliaryPioneer' => true, 'hours' => 30, 'creditHours' => 2 ) ) );
			self::fail( 'An auxiliary pioneer sent credit hours.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'credit_not_reported', $error->error_code() );
		}
		self::assertSame( array(), $this->db->writes );
		Self_Reports::submit( 'child', self::input( 'child', 3, array( 'creditHours' => null ) ) );
		self::assertNull( $this->db->reports['child|2030|3']['credit_hours'] );

		foreach ( array( 'regular' => true, 'special' => true, 'field_missionary' => true, 'none' => false ) as $status => $reports ) {
			$this->db->participants['parent']['pioneer_status'] = $status;
			$person = Self_Reports::overview( 'parent' )['people'][0];
			self::assertSame( $reports, $person['reportsCredit'] ?? false, $status );
			self::assertSame( $reports, array_key_exists( 'reportsCredit', $person ), $status . ': left out, never false.' );
		}
		// A month of credit alone is a report too, and needs no "Shared in the ministry".
		$this->db->participants['parent']['pioneer_status'] = 'special';
		Self_Reports::submit( 'parent', self::input( 'parent', 3, array( 'sharedInMinistry' => false, 'creditHours' => 744 ) ) );
		self::assertSame( 744.0, (float) $this->db->reports['parent|2030|3']['credit_hours'] );
	}

	public function test_confirming_a_report_someone_else_sent_records_the_new_sender_without_telling_anyone(): void {
		$values      = array(
			'bibleStudies' => 1,
			'remarks'      => 'Visited grandma',
		);
		$self_audits = fn(): array => array_values( array_filter( $this->db->auditRows, static fn( array $row ): bool => 'field_service.self_report' === ( $row['action_name'] ?? '' ) ) );

		// The parent sends Anele's report for her.
		Self_Reports::submit( 'parent', self::input( 'child', 3, $values ) );
		self::assertSame( 1, $this->db->notificationChecks );
		self::assertCount( 1, $self_audits() );
		$this->db->reports['child|2030|3']['updated_at'] = '2030-03-01 08:00:00';
		$sent = $this->db->reports['child|2030|3'];

		// Anele opens her own report, sees the same values and taps Send.
		$overview = Self_Reports::submit( 'child', self::input( 'child', 3, $values ) );

		self::assertSame( 'you', $overview['people'][0]['reports'][1]['report']['sentBy'] );
		$saved = $this->db->reports['child|2030|3'];
		self::assertSame( 'child', $saved['submitted_by_participant_id'] );
		self::assertNotSame( $sent['updated_at'], $saved['updated_at'] );
		self::assertSame( $sent['id'], $saved['id'] );
		self::assertSame( $sent['private_payload_encrypted'], $saved['private_payload_encrypted'], 'Only the sender changes.' );
		self::assertCount( 2, $this->db->writes );
		self::assertSame( array( 'submitted_by_participant_id', 'updated_at', 'where' ), array_keys( $this->db->writes[1]['data'] ) );
		$audits = $self_audits();
		self::assertCount( 2, $audits, 'The audit trail records her send.' );
		self::assertStringContainsString( '"kind":"for-self"', (string) $audits[1]['metadata'] );
		self::assertSame( 1, $this->db->notificationChecks, 'Unchanged values tell the group overseer nothing.' );

		// Sending it again from her own device stays a no-op.
		Self_Reports::submit( 'child', self::input( 'child', 3, $values ) );
		self::assertCount( 2, $this->db->writes );
		self::assertCount( 2, $self_audits() );
		self::assertSame( 1, $this->db->notificationChecks );
	}

	public function test_sending_is_refused_for_closed_months_strangers_and_secretary_months(): void {
		$this->db->reports['child|2030|2'] = self::report( 'r-child-feb', 'child', 2, 2030, '', null );
		$cases                             = array(
			'older month'     => array( self::input( 'parent', 1 ), 'report_month_closed' ),
			'revoked person'  => array( self::input( 'other', 3 ), 'report_not_allowed' ),
			'inactive child'  => array( self::input( 'gone', 3 ), 'report_not_allowed' ),
			'secretary month' => array( self::input( 'child', 2 ), 'report_recorded_by_congregation' ),
		);
		foreach ( $cases as $label => [ $input, $code ] ) {
			try {
				Self_Reports::submit( 'parent', $input );
				self::fail( "Accepted {$label}." );
			} catch ( Domain_Error $error ) {
				self::assertSame( $code, $error->error_code(), $label );
			}
		}
		$this->expectException( Domain_Error::class );
		Self_Reports::submit( 'parent', self::input( 'parent', 3 ) + array( 'groupId' => 3 ) );
	}

	public function test_last_month_is_refused_with_a_clear_message_before_the_publisher_joined(): void {
		$this->db->participants['child']['join_date'] = '2030-03-05';

		try {
			Self_Reports::submit( 'parent', self::input( 'child', 2 ) );
			self::fail( 'A report was accepted for a month before the publisher joined.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'report_outside_membership', $error->error_code() );
			self::assertSame( 409, $error->status() );
		}
		Self_Reports::submit( 'parent', self::input( 'child', 3 ) );
		self::assertArrayHasKey( 'child|2030|3', $this->db->reports );
	}

	public function test_report_values_follow_the_publisher_record_rules(): void {
		$cases = array(
			'hours without pioneering'    => array( self::input( 'child', 3, array( 'hours' => 5 ) ), 'hours_not_reported' ),
			'pioneering without ministry' => array(
				self::input(
					'child',
					3,
					array(
						'sharedInMinistry' => false,
						'auxiliaryPioneer' => true,
					)
				),
				'report_needs_ministry',
			),
		);
		foreach ( $cases as $label => [ $input, $code ] ) {
			try {
				Self_Reports::submit( 'parent', $input );
				self::fail( "Accepted {$label}." );
			} catch ( Domain_Error $error ) {
				self::assertSame( $code, $error->error_code(), $label );
			}
		}
		Self_Reports::submit(
			'parent',
			self::input(
				'child',
				3,
				array(
					'auxiliaryPioneer' => true,
					'hours'            => 30,
				)
			)
		);
		self::assertSame( 1, $this->db->reports['child|2030|3']['pioneer_aux'] );
	}

	public function test_congregation_saves_take_reports_over_and_are_labelled(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Field_Service.php' );
		// A congregation save has no sender; only a group leader's fill-in from his
		// publisher connection names him (GroupLeaderReportsTest).
		self::assertMatchesRegularExpression( "/'submitted_by_participant_id' => null === \\\$leader \\? null : \\\$leader\\['participantId'\\],\\s+'updated_at'/", $source );
		$shape = new ReflectionMethod( Field_Service::class, 'submitted_by_label' );
		self::assertSame(
			'self',
			$shape->invoke(
				null,
				array(
					'id'                          => 'r',
					'participant_id'              => 'child',
					'submitted_by_participant_id' => 'child',
				)
			)
		);
		self::assertSame(
			'someone-else',
			$shape->invoke(
				null,
				array(
					'id'                          => 'r',
					'participant_id'              => 'child',
					'submitted_by_participant_id' => 'parent',
				)
			)
		);
		self::assertNull(
			$shape->invoke(
				null,
				array(
					'id'                          => 'r',
					'participant_id'              => 'child',
					'submitted_by_participant_id' => null,
				)
			)
		);
		self::assertNull(
			$shape->invoke(
				null,
				array(
					'id'                          => null,
					'participant_id'              => 'child',
					'submitted_by_participant_id' => null,
				)
			)
		);
	}

	public function test_report_permissions_need_congregation_wide_record_access(): void {
		$this->signIn();
		$this->db->activeGroups = array( 3, 4 );
		Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );

		try {
			Report_Delegates::list();
			self::fail( 'A group-scoped overseer managed report permissions.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'congregation_scope_required', $error->error_code() );
		}
	}

	public function test_secretaries_add_and_remove_report_permissions(): void {
		$this->signIn();
		$GLOBALS['clm_test_session_token'] = 'self-reports-session';

		$GLOBALS['clm_test_ssl'] = false;
		try {
			Report_Delegates::list();
			self::fail( 'Report permissions were read without HTTPS.' );
		} catch ( \Throwable $error ) {
			self::assertStringContainsString( 'HTTPS', $error->getMessage() );
		} finally {
			$GLOBALS['clm_test_ssl'] = true;
		}

		$listed = Report_Delegates::create(
			array(
				'delegateId' => 'other',
				'subjectId'  => 'child',
			)
		);

		self::assertContains( 'Sipho Dlamini', array_column( $listed, 'delegateName' ) );
		$created = array_values( array_filter( $this->db->delegates, static fn( array $row ): bool => 'other' === $row['delegate_participant_id'] ) );
		self::assertCount( 1, $created );
		$cases = array(
			'same person' => array(
				array(
					'delegateId' => 'child',
					'subjectId'  => 'child',
				),
				'report_delegate_self',
			),
			'duplicate'   => array(
				array(
					'delegateId' => 'other',
					'subjectId'  => 'child',
				),
				'report_delegate_exists',
			),
			'inactive'    => array(
				array(
					'delegateId' => 'other',
					'subjectId'  => 'gone',
				),
				'report_delegate_inactive',
			),
		);
		foreach ( $cases as $label => [ $input, $code ] ) {
			try {
				Report_Delegates::create( $input );
				self::fail( "Accepted {$label}." );
			} catch ( Domain_Error $error ) {
				self::assertSame( $code, $error->error_code(), $label );
			}
		}

		Report_Delegates::revoke( (string) $created[0]['id'] );

		self::assertNotNull( $this->db->delegates[ $created[0]['id'] ]['revoked_at'], 'Removed permissions are kept for the audit trail.' );
		self::assertSame( array( 'report_delegate.create', 'report_delegate.revoke' ), array_column( $this->db->auditRows, 'action_name' ) );
		$this->expectException( Domain_Error::class );
		Report_Delegates::revoke( (string) $created[0]['id'] );
	}

	public function test_signed_devices_report_only_when_linked_to_a_publisher(): void {
		$device   = new ReflectionProperty( Mobile::class, 'device' );
		$previous = $device->getValue();
		try {
			$device->setValue(
				null,
				array(
					'participant_id' => null,
					'mode'           => 'admin',
				)
			);
			try {
				Mobile::self_reports();
				self::fail( 'An unlinked administrator device received a report form.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'participant_required', $error->error_code() );
			}
			$device->setValue(
				null,
				array(
					'participant_id' => 'parent',
					'mode'           => 'participant',
				)
			);
			self::assertSame( 'parent', Mobile::self_reports()['people'][0]['participantId'] );
		} finally {
			$device->setValue( null, $previous );
		}

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertMatchesRegularExpression( "#'/reports',\\s+'GET',\\s+'assignments:self',#", $routes );
		self::assertMatchesRegularExpression( "#'/reports',\\s+'PUT',\\s+'assignments:self',#", $routes );
	}

	/**
	 * The server accepts exactly these keys, so both clients must send exactly these.
	 * `creditHours` is the one optional key: a client adds it only when it shows the box.
	 */
	public function test_clients_send_exactly_the_keys_the_server_requires(): void {
		$required = ( new ReflectionClass( Self_Reports::class ) )->getReflectionConstant( 'INPUT_KEYS' )->getValue();
		sort( $required );
		$always = array_values( array_diff( $required, array( 'creditHours' ) ) );

		$android = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt' );
		$start   = strpos( $android, 'suspend fun submitSelfReport' );
		self::assertIsInt( $start, 'The Android report request moved; update this contract test.' );
		$block = substr( $android, $start, 1800 );
		preg_match_all( '/"(\w+)" to input\./', $block, $android_keys );
		sort( $android_keys[1] );
		self::assertSame( $always, $android_keys[1], 'Android PUT /reports body keys' );
		self::assertStringContainsString( 'body["creditHours"]', $block );

		$web   = (string) file_get_contents( dirname( __DIR__ ) . '/assets/participant-web-app.mjs' );
		$start = strpos( $web, 'authenticatedJson("PUT", "reports"' );
		self::assertIsInt( $start, 'The web report request moved; update this contract test.' );
		$body_start = strrpos( substr( $web, 0, $start ), 'const body = {' );
		self::assertIsInt( $body_start );
		$block = substr( $web, $body_start, $start - $body_start );
		preg_match_all( '/^\s+(\w+):/m', $block, $web_keys );
		sort( $web_keys[1] );
		self::assertSame( $always, $web_keys[1], 'Web PUT /reports body keys' );
		self::assertStringContainsString( 'body.creditHours =', $block );

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		foreach ( $required as $key ) {
			self::assertStringContainsString( "'" . $key . "'", $routes );
		}
	}

	public function test_schema_and_clients_carry_self_reporting(): void {
		self::assertSame( '1.0.94', Installer::SCHEMA_VERSION );
		self::assertSame( 'wp_clm_report_delegates', Installer::table( 'report_delegates' ) );
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertStringContainsString( 'submitted_by_participant_id varchar(64) NULL,', $installer );
		self::assertStringContainsString( "'report_delegates'                      => array( 'id', 'delegate_participant_id', 'subject_participant_id' ),", $installer );

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "self::route( '/report-delegates', 'POST', 'clm_manage_group_members'", $routes );
		self::assertStringContainsString( "self::route( '/report-delegates/(?P<id>[A-Za-z0-9_-]{1,64})', 'DELETE', 'clm_manage_group_members'", $routes );

		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "tab('delegates', 'Report for someone else')", $admin );
		self::assertStringContainsString( "if (recordsView === 'delegates' && config.canManageCongregationRecords === true) return renderReportDelegates();", $admin );
		self::assertStringContainsString( "row.submittedBy === 'self' ? 'Sent by publisher'", $admin );

		$app      = (string) file_get_contents( dirname( __DIR__ ) . '/assets/participant-web-app.mjs' );
		$template = (string) file_get_contents( dirname( __DIR__ ) . '/templates/participant-web-app.php' );
		self::assertStringContainsString( 'authenticatedJson("PUT", "reports", {}, body)', $app );
		self::assertStringContainsString( 'if (report?.locked) {', $app );
		self::assertStringContainsString( 'for (const content of [overviewContent, scheduleContent, scheduleAnnouncer, settingsContent, reportContent, territoriesContent]) {', $app, 'Report details are cleared with the other views.' );
		self::assertSame( 6, substr_count( $app, 'clearPrivateViews();' ), 'A disconnect, a reset, the administrator handover, a schedule load that finds the connection gone (recovery or 401), and an administrator connection WordPress ended all clear every view.' );
		self::assertSame( 2, substr_count( $app, 'clearPrivateViews({ keepGroupReports });' ), 'A failed load and the privacy notice step (since plugin 0.1.239) clear every view too; only while the same connection lasts do they hold a group overseer\'s group card, hidden, until a refresh succeeds.' );
		self::assertStringNotContainsString( 'settingsContent.replaceChildren();', substr( $app, (int) strpos( $app, 'async function disconnect(' ) ), 'No path clears only some of the views.' );
		self::assertStringContainsString( 'data-clm-view="report"', $template );
		self::assertStringContainsString( 'id="clm-report-content"', $template );
	}

	/**
	 * Both "Report for someone else" pickers offer only current publishers, as
	 * Report_Delegates::create() requires. The leave date is the inclusive last
	 * day in site time, so someone whose last day is today is still offered.
	 */
	public function test_report_permission_pickers_leave_out_people_past_their_last_day(): void {
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		$start = strpos( $admin, 'async function renderReportDelegates() {' );
		self::assertIsInt( $start, 'The report-permissions tab moved; update this test.' );
		$end = strpos( $admin, 'async function exportAttendanceRecord(', $start );
		self::assertIsInt( $end, 'The report-permissions tab moved; update this test.' );
		$delegates = substr( $admin, $start, $end - $start );

		self::assertStringContainsString( 'const today = participantSiteDate(config.siteDate);', $delegates );
		self::assertStringContainsString( '.filter((person) => {', $delegates );
		self::assertStringContainsString( 'const leaveDate = participantSiteDate(person.leaveDate);', $delegates );
		self::assertStringContainsString( 'return !(today && leaveDate && leaveDate < today);', $delegates );
		// The date filter is part of the chain that builds `people`, after the
		// Active tick check and before sorting, and `today` is read before it.
		self::assertMatchesRegularExpression(
			'/const people = listOf\(directory, \'records\'\)\s*'
				. '\.filter\(\(person\) => person && person\.id && person\.active !== false\)\s*'
				. '\.filter\(\(person\) => \{\s*'
				. 'const leaveDate = participantSiteDate\(person\.leaveDate\);\s*'
				. 'return !\(today && leaveDate && leaveDate < today\);\s*'
				. '\}\)\s*'
				. '\.sort\(/',
			$delegates
		);
		self::assertLessThan(
			strpos( $delegates, 'const people = listOf(directory' ),
			strpos( $delegates, 'const today = participantSiteDate(config.siteDate);' )
		);
		// `people` feeds both pickers.
		self::assertStringContainsString( "const options = [['', 'Choose a publisher'], ...people.map((person) => [person.id, fullName(person) || 'Unnamed publisher'])];", $delegates );
		self::assertStringContainsString( "const delegateSelect = select('delegateId', options, '', { required: true });", $delegates );
		self::assertStringContainsString( "const subjectSelect = select('subjectId', options, '', { required: true });", $delegates );
		// Only a last day strictly before today leaves someone out.
		self::assertStringNotContainsString( 'leaveDate <= today', $delegates );
	}

	private function signIn(): void {
		$userId                               = ++self::$nextUserId;
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User(
			$userId,
			array( Capabilities::ROLE_SECRETARY ),
			array(
				Capabilities::ACCESS_CONSOLE       => true,
				Capabilities::VIEW_GROUP_MEMBERS   => true,
				Capabilities::MANAGE_GROUP_MEMBERS => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
			)
		);
		$GLOBALS['clm_test_current_user_id']  = $userId;
		Access::refresh_user_groups( $userId );
	}

	/**
	 * @param array<string,mixed> $overrides
	 * @return array<string,mixed>
	 */
	private static function input( string $participant_id, int $month, array $overrides = array() ): array {
		return array_replace(
			array(
				'participantId'    => $participant_id,
				'month'            => $month,
				'year'             => 2030,
				'sharedInMinistry' => true,
				'bibleStudies'     => 0,
				'auxiliaryPioneer' => false,
				'hours'            => null,
				'remarks'          => '',
			),
			$overrides
		);
	}

	/** @return array<string,mixed> */
	private static function participant( string $id, string $first, string $last, string $pioneer = 'none' ): array {
		return array(
			'id'                      => $id,
			'group_id'                => 3,
			'first_name'              => $first,
			'last_name'               => $last,
			'active'                  => 1,
			'join_date'               => null,
			'leave_date'              => null,
			'pioneer_status'          => $pioneer,
			'is_continuous_auxiliary' => 0,
		);
	}

	/**
	 * An auxiliary pioneer application; one that asked for continuous service
	 * and was dealt with carries the time that happened.
	 *
	 * @return array{participant_id:string,year:int,month:int,status:string,continuous:int,continuous_applied_at:?string}
	 */
	private static function application( string $person, int $year, int $month, string $status, ?string $continuous_applied_at = null, ?int $continuous = null ): array {
		return array(
			'participant_id'        => $person,
			'year'                  => $year,
			'month'                 => $month,
			'status'                => $status,
			'continuous'            => $continuous ?? ( null === $continuous_applied_at ? 0 : 1 ),
			'continuous_applied_at' => $continuous_applied_at,
		);
	}

	/** @return array<string,mixed> */
	private static function delegate( string $id, string $delegate, string $subject ): array {
		return array(
			'id'                      => $id,
			'delegate_participant_id' => $delegate,
			'subject_participant_id'  => $subject,
			'created_by'              => 1,
			'created_at'              => '2030-01-01 00:00:00',
			'revoked_at'              => null,
		);
	}

	/** @return array<string,mixed> */
	private static function report( string $id, string $participant_id, int $month, int $year, string $remarks, ?string $sender, ?string $hours = null ): array {
		return array(
			'id'                          => $id,
			'participant_id'              => $participant_id,
			'group_id'                    => 3,
			'month'                       => $month,
			'year'                        => $year,
			'ministry'                    => 1,
			'bible_studies'               => 0,
			'hours'                       => $hours,
			'pioneer_aux'                 => 0,
			'remarks'                     => null,
			'private_payload_encrypted'   => Security::encrypt_json( array( 'remarks' => $remarks ), 'field_service.private', $id, 3 ),
			'submitted_by_participant_id' => $sender,
			'created_at'                  => '2030-02-28 10:00:00',
			'updated_at'                  => '2030-02-28 10:00:00',
		);
	}
}
