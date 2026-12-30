<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Meeting_Attendance;
use CLM\OverseerSuite\Domain\Memorial_Attendance;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

/** The statements of Memorial_Attendance over arrays; every other table is empty. */
final class MemorialAttendanceWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var array<int,array<string,mixed>> Keyed by year. */
	public array $rows = array();
	/** @var list<string> Dates of Memorial events. */
	public array $memorials = array();
	/** @var array<string,array<string,mixed>> Keyed by participant id. */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** Whether reading the congregation events' Memorial fails. */
	public bool $failEvents = false;
	/** @var array<int,array<string,mixed>> */
	private array $saved = array();
	/** @var array<string,array{0:string,1:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'memorial_' . count( $this->prepared );
		$this->prepared[ $token ] = array( $query, $args );
		return $token;
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolve( string $token ): array {
		return $this->prepared[ $token ] ?? array( $token, array() );
	}

	public function get_var( string $token ): mixed {
		if ( 'SELECT DATABASE()' === $token ) {
			return 'clm_test';
		}
		list( $query, $args ) = $this->resolve( $token );
		if ( str_contains( $query, '_LOCK' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'MIN(start_date)' ) ) {
			if ( $this->failEvents ) {
				$this->last_error = 'forced events failure';
				return null;
			}
			$dates = array_filter( $this->memorials, static fn( string $date ): bool => 'memorial' === $args[1] && $date >= $args[2] && $date <= $args[3] );
			return array() === $dates ? null : min( $dates );
		}
		if ( str_ends_with( (string) ( $args[0] ?? '' ), 'participants' ) ) {
			$person = $this->participants[ (string) $args[2] ] ?? array();
			return str_contains( $query, 'is_approved_hall_attendant' ) ? ( $person['attendant'] ?? null ) : ( $person['elder'] ?? null );
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, mixed $output = null ): ?array {
		unset( $output );
		list( $query, $args ) = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT revoked_at' ) ) {
			return array( 'revoked_at' => null );
		}
		return str_contains( $query, 'WHERE memorial_year = %d' ) ? ( $this->rows[ (int) $args[1] ] ?? null ) : null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, mixed $output = null ): array {
		unset( $output );
		list( $query, $args ) = $this->resolve( $token );
		if ( str_contains( $query, 'WHERE memorial_year < %d' ) ) {
			$rows = array_filter( $this->rows, static fn( int $year ): bool => $year < $args[1], ARRAY_FILTER_USE_KEY );
			krsort( $rows );
			return array_slice( array_values( $rows ), 0, (int) $args[2] );
		}
		if ( str_contains( $query, 'partakers_participant_id = %s' ) ) {
			return array_values( array_filter( $this->rows, static fn( array $row ): bool => in_array( $args[1], array( $row['in_person_participant_id'], $row['online_participant_id'], $row['partakers_participant_id'] ), true ) ) );
		}
		return array();
	}

	/** @return list<int> */
	public function get_col( string $token ): array {
		$groups = $this->resolve( $token )[0];
		return str_contains( $groups, 'group' ) || str_contains( $groups, 'active' ) ? array( 3 ) : array();
	}

	public function query( string $token ): int {
		if ( 'START TRANSACTION' === $token ) {
			$this->saved = $this->rows;
		} elseif ( 'ROLLBACK' === $token ) {
			$this->rows = $this->saved;
		}
		list( $query, $args ) = $this->resolve( $token );
		if ( str_contains( $query, 'ON DUPLICATE KEY UPDATE id = id' ) && ! isset( $this->rows[ (int) $args[2] ] ) ) {
			$this->rows[ (int) $args[2] ] = self::row( (int) $args[2], (string) $args[3] );
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int {
		unset( $format );
		if ( str_ends_with( $table, 'audit_log' ) ) {
			$this->audits[] = $data;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int {
		if ( str_ends_with( $table, 'memorial_attendance' ) ) {
			foreach ( $this->rows as $year => $row ) {
				if ( $row[ array_key_first( $where ) ] === $where[ array_key_first( $where ) ] ) {
					$this->rows[ $year ] = $data + $row;
				}
			}
		}
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, mixed $format = null ): int {
		unset( $table, $format );
		$this->rows = array_filter( $this->rows, static fn( array $row ): bool => $row['id'] !== $where['id'] );
		return 1;
	}

	/** @return array<string,mixed> */
	public static function row( int $year, string $date, ?int $in_person = null, ?int $online = null, ?int $partakers = null, ?string $by = null ): array {
		return array(
			'id'                       => "memorial-$year",
			'memorial_year'            => $year,
			'memorial_date'            => $date,
			'in_person_attendance'     => $in_person,
			'online_attendance'        => $online,
			'partakers'                => $partakers,
			'in_person_participant_id' => null === $in_person ? null : $by,
			'online_participant_id'    => null === $online ? null : $by,
			'partakers_participant_id' => null === $partakers ? null : $by,
			'recorded_by'              => null,
		);
	}
}

final class MemorialAttendanceTest extends TestCase {
	private const ACCOUNT = 986701;

	private mixed $originalWpdb;
	private mixed $originalSsl;
	private string $originalNow;
	private MemorialAttendanceWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->originalWpdb      = $GLOBALS['wpdb'];
		$this->originalSsl       = $GLOBALS['clm_test_ssl'] ?? null;
		$this->originalNow       = (string) $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_now'] = '2027-03-24 19:00:00';
		$this->db                = new MemorialAttendanceWpdb();
		$GLOBALS['wpdb']         = $this->db;
		$this->fixture           = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-memorial-attendance-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			32,
			JSON_THROW_ON_ERROR
		);
		$this->db->memorials     = array( '2027-03-22' );
		$this->db->participants  = array(
			'p-hall'  => array( 'attendant' => 1, 'elder' => 0 ),
			'p-sound' => array( 'attendant' => 1, 'elder' => 0 ),
			'p-elder' => array( 'attendant' => 0, 'elder' => 1 ),
			'p-other' => array( 'attendant' => 0, 'elder' => 0 ),
		);
		$this->db->rows          = array(
			2025 => MemorialAttendanceWpdb::row( 2025, '2025-04-12', 140, null, 0 ),
			2026 => MemorialAttendanceWpdb::row( 2026, '2026-04-02', 128, 21, 2 ),
			2027 => MemorialAttendanceWpdb::row( 2027, '2027-03-22', 131, null, null, 'p-hall' ),
		);
		Support_Digests::reset_operational_week_cache();
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_ssl']             = $this->originalSsl;
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_session_token']   = '';
		unset( $GLOBALS['clm_test_users'][ self::ACCOUNT ] );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		Support_Digests::reset_operational_week_cache();
	}

	public function test_the_answers_and_saves_match_the_shared_fixture(): void {
		self::sign( 'p-elder' );
		self::assertSame( $this->fixture['elder'], Mobile::memorial_attendance( '2027' ) );
		self::assertSame( $this->fixture['elder'], Mobile::memorial_attendance(), 'This year is the one asked for by default.' );
		self::sign( 'p-sound' );
		self::assertSame( $this->fixture['attendant'], Mobile::memorial_attendance( '2027' ) );

		$saved = Mobile::save_memorial_attendance( $this->fixture['attendantSave'] );
		self::assertSame( array( 131, 17, 148 ), array( $saved['inPersonAttendance'], $saved['onlineAttendance'], $saved['attendance'] ) );
		self::assertSame(
			array( 'p-hall', 'p-sound', null ),
			array( $this->db->rows[2027]['in_person_participant_id'], $this->db->rows[2027]['online_participant_id'], $this->db->rows[2027]['partakers_participant_id'] )
		);

		self::signAccount( Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults() );
		self::assertSame( $this->fixture['withoutDate'], Mobile::memorial_attendance( 2024 ) );
		$saved = Mobile::save_memorial_attendance( $this->fixture['coordinatorSave'] );
		self::assertSame( array( '2024-03-24', false, 155, 1 ), array( $saved['date'], $saved['dateFromEvent'], $saved['attendance'], $saved['partakers'] ) );

		// The audit log says who saved which year, never a figure.
		self::assertSame( array( 'memorial_attendance.save', 'memorial_attendance.save' ), array_column( $this->db->audits, 'action_name' ) );
		foreach ( $this->db->audits as $audit ) {
			self::assertStringNotContainsStringIgnoringCase( 'partakers', (string) wp_json_encode( $audit ) );
			self::assertDoesNotMatchRegularExpression( '/\b(?:131|17|148|125|155)\b/', (string) $audit['metadata'] );
		}
	}

	public function test_only_the_coordinator_and_the_secretary_enter_the_partakers(): void {
		$with = fn( array $change, string $body = 'partakersSave' ): array => Mobile::save_memorial_attendance( $change + $this->fixture[ $body ] );
		foreach (
			array(
				'elder'            => static fn() => self::sign( 'p-elder' ),
				'attendant'        => static fn() => self::sign( 'p-sound' ),
				'Service Overseer' => static fn() => self::signAccount( Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults() ),
				// A Secretary whose rights were changed is not one until Roles & Access repairs the account.
				'changed account'  => static fn() => self::signAccount( Capabilities::ROLE_SECRETARY, array_slice( Capabilities::secretary_defaults(), 0, -1 ) ),
				// The Coordinator's own publisher phone has no account behind it.
				'publisher phone'  => static fn() => self::signAccount( Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults(), 'participant' ),
			) as $who => $sign
		) {
			$sign();
			self::assertFalse( Mobile::memorial_attendance( '2027' )['canWritePartakers'], $who );
			$before = $this->db->rows;
			$this->refused( 'memorial_partakers_forbidden', static fn(): array => $with( array() ) );
			self::assertSame( $before, $this->db->rows, "$who: the attendance beside it is not saved either." );
		}

		foreach (
			array(
				Capabilities::ROLE_COORDINATOR => Capabilities::coordinator_defaults(),
				Capabilities::ROLE_SECRETARY   => Capabilities::secretary_defaults(),
			) as $role => $defaults
		) {
			$this->db->rows[2027] = MemorialAttendanceWpdb::row( 2027, '2027-03-22', 131, null, null, 'p-hall' );
			self::signAccount( $role, $defaults );
			$saved = $with( array() );
			self::assertSame( array( 148, 2, true ), array( $saved['attendance'], $saved['partakers'], $saved['canWritePartakers'] ), $role );
		}

		// Everybody else reads the number, but an attendant; and saves the attendance beside it, sent unchanged or left out.
		self::sign( 'p-elder' );
		$seen = array( 'date' => '2027-03-22', 'inPersonAttendance' => 131, 'onlineAttendance' => 17, 'partakers' => 2 );
		self::assertSame( 2, Mobile::memorial_attendance( '2027' )['partakers'] );
		self::assertSame( array( 151, 2 ), self::totals( $with( array( 'onlineAttendance' => 20, 'expected' => $seen ) ) ) );
		$body = array( 'year' => 2027, 'inPersonAttendance' => 131, 'onlineAttendance' => 21, 'expected' => array( 'onlineAttendance' => 20 ) + $seen );
		self::assertSame( array( 152, 2 ), self::totals( Mobile::save_memorial_attendance( $body ) ) );
		self::assertSame( 2, $this->db->rows[2027]['partakers'] );
	}

	public function test_an_attendant_never_learns_the_number_of_partakers(): void {
		$this->db->rows[2027] = MemorialAttendanceWpdb::row( 2027, '2027-03-22', 131, null, 7, 'p-sound' );
		self::sign( 'p-sound' );
		$answer = Mobile::memorial_attendance( '2027' );
		self::assertStringNotContainsStringIgnoringCase( '"partakers', (string) wp_json_encode( $answer ) );
		self::assertArrayNotHasKey( 'partakers', Mobile::save_memorial_attendance( $this->fixture['attendantSave'] ) );
		self::assertSame( 7, $this->db->rows[2027]['partakers'], 'Saving the attendance leaves the partakers alone.' );

		// A right guess is refused as a wrong one is.
		$this->refused( 'memorial_partakers_forbidden', fn(): array => Mobile::save_memorial_attendance( array( 'partakers' => 7 ) + $this->fixture['partakersSave'] ) );
		$this->refused( 'memorial_partakers_forbidden', fn(): array => Mobile::save_memorial_attendance( array( 'partakers' => 6 ) + $this->fixture['partakersSave'] ) );

		// Fewer people than partakers stays impossible, in words that do not say why.
		$seen = array( 'date' => '2027-03-22', 'inPersonAttendance' => 131, 'onlineAttendance' => 17 );
		try {
			Mobile::save_memorial_attendance( array( 'year' => 2027, 'inPersonAttendance' => 6, 'onlineAttendance' => null, 'expected' => $seen ) );
			self::fail( 'The attendance cannot go below the partakers.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( array( 'memorial_attendance_too_low', $this->fixture['errors']['memorial_attendance_too_low'] ), array( $error->error_code(), $error->status() ) );
			self::assertDoesNotMatchRegularExpression( '/partaker|\d/i', $error->getMessage() );
		}
		self::assertSame( 131, $this->db->rows[2027]['in_person_attendance'] );
	}

	/** The month answer that older apps read keeps its two kinds of meeting in the Memorial's own month. */
	public function test_the_month_answer_only_gains_an_optional_key(): void {
		self::sign( 'p-elder' );
		$month = Mobile::attendance( '3', '2027' );
		self::assertSame( $this->fixture['month'], $month['memorial'] );
		self::assertSame( array( 'midweek', 'weekend' ), Meeting_Attendance::KINDS );
		self::assertSame( array(), array_diff( array_column( $month['meetings'], 'kind' ), array( 'midweek', 'weekend' ) ) );
		self::assertSame( array( 'month', 'year', 'meetings', 'graphs', 'split', 'memorial' ), array_keys( $month ) );

		// Nothing of the Memorial reaches the S-88 or the graphs.
		self::assertSame( array(), array_filter( array_column( Mobile::attendance_recent()['meetings'], 'attendance' ) ) );
		self::assertStringNotContainsString( '131', (string) wp_json_encode( Mobile::attendance_service_year( '2027' ) ) );

		// A Memorial that cannot be read never keeps a month from opening.
		$this->db->failEvents = true;
		$month                = Mobile::attendance( '3', '2027' );
		self::assertArrayNotHasKey( 'memorial', $month );
		self::assertNotSame( array(), $month['meetings'] );
	}

	/** The apps offer the Memorial from the Monday of its week, in its own month only. */
	public function test_a_month_offers_the_memorial_from_the_monday_of_its_week(): void {
		self::sign( 'p-elder' );
		// Date in the events => the last moment without it, and the first with it.
		$cases = array(
			'2027-03-22' => array( '2027-03-21 23:59:59', '2027-03-22 00:00:00' ),
			'2026-04-02' => array( '2026-03-29 23:59:59', '2026-03-30 00:00:00' ),
			'2025-04-13' => array( '2025-04-06 23:59:59', '2025-04-07 00:00:00' ),
		);
		foreach ( $cases as $date => list( $before, $from ) ) {
			$this->db->memorials = array( $date );
			$year                = substr( $date, 0, 4 );
			$month               = (int) substr( $date, 5, 2 );
			$offered             = static fn( int $in_month ): ?array => Mobile::attendance( (string) $in_month, $year )['memorial'] ?? null;

			$GLOBALS['clm_test_now'] = $before;
			self::assertNull( $offered( $month ), $before );
			// Much later too, for a correction.
			foreach ( array( $from, $year . '-12-30 12:00:00', '2028-06-01 12:00:00' ) as $now ) {
				$GLOBALS['clm_test_now'] = $now;
				self::assertSame( array( 'year' => (int) $year, 'date' => $date ), $offered( $month ), $now );
				foreach ( array( $month - 1, $month + 1, 12 ) as $other ) {
					self::assertNull( $offered( $other ), $date . ' in month ' . $other );
				}
			}
		}
	}

	/** Without a Memorial in the events its week is not known; a count saved with a date is still found by it. */
	public function test_a_memorial_without_an_event_is_offered_only_by_its_saved_date(): void {
		self::sign( 'p-elder' );
		$this->db->memorials = array();
		$this->db->rows      = array( 2027 => array( 'memorial_date' => '2027-03-22' ) + $this->db->rows[2027] );
		self::assertSame( $this->fixture['month'], Mobile::attendance( '3', '2027' )['memorial'] );
		$this->db->rows = array();
		self::assertArrayNotHasKey( 'memorial', Mobile::attendance( '3', '2027' ) );
	}

	public function test_an_attendant_only_has_this_and_last_weeks_memorial(): void {
		self::sign( 'p-sound' );
		self::assertSame( $this->fixture['month'], Mobile::attendance( '3', '2027' )['memorial'] );
		// Another person's count, an earlier year, and any year without a known date.
		$this->refused( 'attendance_locked', fn(): array => Mobile::save_memorial_attendance( array( 'inPersonAttendance' => 130 ) + $this->fixture['attendantSave'] ) );
		$this->refused( 'attendance_outside_days', static fn(): array => Mobile::memorial_attendance( '2026' ) );
		$this->refused( 'attendance_outside_days', fn(): array => Mobile::save_memorial_attendance( array( 'year' => 2026, 'partakers' => null, 'date' => '2026-04-02' ) + $this->fixture['coordinatorSave'] ) );

		foreach ( array( '2027-03-21 19:00:00', '2027-04-05 09:00:00' ) as $now ) {
			$GLOBALS['clm_test_now'] = $now;
			self::assertArrayNotHasKey( 'memorial', Mobile::attendance( '3', '2027' ), $now );
			$this->refused( 'attendance_outside_days', static fn(): array => Mobile::memorial_attendance( '2027' ) );
			$this->refused( 'attendance_outside_days', fn(): array => Mobile::save_memorial_attendance( $this->fixture['attendantSave'] ) );
		}
		self::assertNull( $this->db->rows[2027]['partakers'] );

		// Everyone else gets nothing at all.
		$GLOBALS['clm_test_now'] = '2027-03-24 19:00:00';
		self::sign( 'p-other' );
		$this->refused( 'forbidden', static fn(): array => Mobile::memorial_attendance( '2027' ), 403 );
		$this->refused( 'forbidden', fn(): array => Mobile::save_memorial_attendance( $this->fixture['attendantSave'] ), 403 );
	}

	public function test_figures_that_cannot_be_right_are_refused(): void {
		self::signAccount( Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults() );
		$save = fn( array $change ): callable => fn(): array => Mobile::save_memorial_attendance( $change + $this->fixture['coordinatorSave'] );
		$this->refused( 'memorial_partakers_too_many', $save( array( 'partakers' => 156 ) ) );
		$this->refused( 'memorial_partakers_too_many', $save( array( 'inPersonAttendance' => null, 'onlineAttendance' => null ) ) );
		$this->refused( 'memorial_date_required', $save( array( 'date' => null ) ) );
		$this->refused( 'memorial_date_outside_year', $save( array( 'date' => '2025-03-24' ) ) );
		$this->refused( 'memorial_not_held_yet', $save( array( 'year' => 2028, 'date' => '2028-04-09' ) ) );
		$this->refused( 'attendance_total_too_high', $save( array( 'inPersonAttendance' => 9990 ) ) );
		$this->refused( 'invalid_request', $save( array( 'partakers' => -1 ) ), 400 );
		$this->refused( 'invalid_request', $save( array( 'present' => 5 ) ), 400 );
		$this->refused( 'attendance_incomplete', static fn(): array => Mobile::save_memorial_attendance( array( 'year' => 2024, 'partakers' => 1, 'expected' => array() ) ), 400 );
		self::assertArrayNotHasKey( 2024, $this->db->rows );
		// Everyone who attended may partake.
		self::assertSame( 155, $save( array( 'partakers' => 155 ) )()['partakers'] );
	}

	public function test_two_people_never_overwrite_each_other_unseen(): void {
		self::signAccount( Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults() );
		$seen = array( 'date' => '2027-03-22', 'inPersonAttendance' => 131, 'onlineAttendance' => null, 'partakers' => null );
		// Somebody entered the partakers in the meantime: the online count joins it, another number of partakers does not.
		$this->db->rows[2027]['partakers'] = 3;
		$saved                             = Mobile::save_memorial_attendance( array( 'year' => 2027, 'expected' => $seen, 'onlineAttendance' => 17 ) + $seen );
		self::assertSame( array( 148, 3 ), array( $saved['attendance'], $saved['partakers'] ) );
		$this->refused( 'attendance_changed', static fn(): array => Mobile::save_memorial_attendance( array( 'year' => 2027, 'expected' => $seen, 'partakers' => 2 ) + $seen ) );
		self::assertSame( 3, $this->db->rows[2027]['partakers'] );

		// Emptying every count takes the year away again.
		$now   = array( 'date' => '2027-03-22', 'inPersonAttendance' => 131, 'onlineAttendance' => 17, 'partakers' => 3 );
		$empty = array( 'date' => '2027-03-22', 'inPersonAttendance' => null, 'onlineAttendance' => null, 'partakers' => null );
		Mobile::save_memorial_attendance( array( 'year' => 2027, 'expected' => $now ) + $empty );
		self::assertArrayNotHasKey( 2027, $this->db->rows );
	}

	public function test_the_date_follows_the_event_and_is_the_persons_only_without_one(): void {
		self::signAccount( Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults() );
		// The event wins over whatever is sent; the first one of the year counts.
		$this->db->memorials = array( '2027-03-24', '2027-03-23' );
		$seen                = array( 'date' => '2027-03-22', 'inPersonAttendance' => 131, 'onlineAttendance' => null, 'partakers' => null );
		$saved               = Mobile::save_memorial_attendance( array( 'year' => 2027, 'expected' => $seen, 'partakers' => 2, 'date' => '2027-01-05' ) + $seen );
		self::assertSame( array( '2027-03-23', true ), array( $saved['date'], $saved['dateFromEvent'] ) );
		self::assertSame( '2027-03-23', $this->db->rows[2027]['memorial_date'] );
		// Without the event the recorded date stays, and can be corrected.
		$this->db->memorials = array();
		self::assertSame( array( '2027-03-23', false ), array( Mobile::memorial_attendance( '2027' )['date'], Mobile::memorial_attendance( '2027' )['dateFromEvent'] ) );
		$seen = array( 'date' => '2027-03-23', 'inPersonAttendance' => 131, 'onlineAttendance' => null, 'partakers' => 2 );
		self::assertSame( '2027-03-22', Mobile::save_memorial_attendance( array( 'year' => 2027, 'expected' => $seen, 'date' => '2027-03-22' ) + $seen )['date'] );
	}

	public function test_wordpress_asks_for_access_to_every_group_and_a_browser_session(): void {
		$account = static function ( array $caps ): void {
			$GLOBALS['clm_test_users'][ self::ACCOUNT ] = new WP_User( self::ACCOUNT, array( Capabilities::ROLE_SECRETARY ), $caps + array( Capabilities::ACCESS_CONSOLE => true ) );
			$GLOBALS['clm_test_current_user_id']        = self::ACCOUNT;
			Access::refresh_user_groups( self::ACCOUNT );
		};
		$account( array( Capabilities::MANAGE_GROUP_MEMBERS => true ) );
		try {
			Memorial_Attendance::get( 2027, false );
			self::fail( 'Attendance needs both rights.' );
		} catch ( Throwable $error ) {
			self::assertNotSame( 'Attendance needs both rights.', $error->getMessage() );
		}
		$account( array( Capabilities::MANAGE_GROUP_MEMBERS => true, Capabilities::MANAGE_FIELD_SERVICE => true ) );
		self::assertSame( $this->fixture['elder'], Memorial_Attendance::get( 2027, Memorial_Attendance::may_write_partakers( wp_get_current_user() ) ) );
	}

	public function test_a_publisher_who_goes_is_forgotten_and_the_counts_stay(): void {
		self::assertSame( array( 'count' => 1, 'first' => '2027-03-22', 'last' => '2027-03-22' ), Memorial_Attendance::counts_entered_by( 'p-hall' ) );
		Memorial_Attendance::release_counts( 'p-hall' );
		self::assertSame( array( 131, null ), array( $this->db->rows[2027]['in_person_attendance'], $this->db->rows[2027]['in_person_participant_id'] ) );
		self::assertSame( array( 'count' => 0, 'first' => null, 'last' => null ), Memorial_Attendance::counts_entered_by( 'p-hall' ) );
	}

	/**
	 * Connect as the administrator phone of an elder's WordPress account.
	 *
	 * @param list<string> $capabilities The rights the account has.
	 */
	private static function signAccount( string $role, array $capabilities, string $mode = 'admin' ): void {
		$GLOBALS['clm_test_users'][ self::ACCOUNT ] = new WP_User( self::ACCOUNT, array( $role ), array_fill_keys( $capabilities, true ) + array_fill_keys( Capabilities::all(), false ) );
		$GLOBALS['clm_test_current_user_id']        = self::ACCOUNT;
		Access::refresh_user_groups( self::ACCOUNT );
		self::sign( 'p-elder', $mode );
	}

	/**
	 * @param array<string,mixed> $answer
	 * @return array{0:int|null,1:int|null}
	 */
	private static function totals( array $answer ): array {
		return array( $answer['attendance'], $answer['partakers'] );
	}

	/** Connect as a publisher's own phone. */
	private static function sign( string $participant_id, string $mode = 'participant' ): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'             => 'device-' . $participant_id,
				'participant_id' => $participant_id,
				'mode'           => $mode,
				'scopes'         => 'schedule:read assignments:self',
			)
		);
	}

	private function refused( string $code, callable $attempt, ?int $status = null ): void {
		try {
			$attempt();
		} catch ( Domain_Error $error ) {
			self::assertSame( array( $code, $status ?? $this->fixture['errors'][ $code ] ), array( $error->error_code(), $error->status() ) );
			return;
		}
		self::fail( "Expected $code." );
	}
}
