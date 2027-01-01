<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * The weeks a phone is sent for a date range, on the plugin's own tables and SQL.
 *
 * What is read is bounded, so each answer is compared with one worked out from
 * every stored week and every event: a bound may never hide a week.
 */
final class MobileScheduleWindowTest extends TestCase {
	private const GLOBALS = array( 'wpdb', 'clm_test_congregation_profile' );

	private SqliteWpdb $db;
	/** @var array<string,mixed> */
	private array $before = array();

	protected function setUp(): void {
		foreach ( self::GLOBALS as $key ) {
			$this->before[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay'      => 'thursday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
		);
		$this->db        = new SqliteWpdb();
		$GLOBALS['wpdb'] = $this->db;
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
	}

	protected function tearDown(): void {
		foreach ( $this->before as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
	}

	public function test_every_range_gets_the_weeks_and_calendar_of_an_unbounded_read(): void {
		// Three years of workbook weeks, under the month and year of their Thursday.
		for ( $monday = new DateTimeImmutable( '2028-12-04' ); $monday->format( 'Y-m-d' ) < '2031-02-01'; $monday = $monday->modify( '+7 days' ) ) {
			$sunday   = $monday->modify( '+6 days' );
			$thursday = $monday->modify( '+3 days' );
			$label    = strtoupper( $monday->format( 'F j' ) ) . '-' . ( $monday->format( 'n' ) === $sunday->format( 'n' ) ? '' : strtoupper( $sunday->format( 'F ' ) ) ) . $sunday->format( 'j' );
			if ( ! in_array( $monday->format( 'Y-m-d' ), array( '2029-12-10', '2030-01-21' ), true ) ) {
				$this->week( $monday->format( 'Y-m-d' ), $label, (int) $thursday->format( 'n' ), (int) $thursday->format( 'Y' ) );
			}
		}
		// Two older rows, stored under the year on the other side of New Year.
		$this->week( '2029-12-10', 'DECEMBER 13', 1, 2030 );
		$this->week( '2030-01-21', 'JANUARY 24', 12, 2029 );

		$this->event( 'circuit-visit', '2030-01-01', '2030-01-06' );
		$this->event( 'circuit-visit', '2030-06-04', '2030-06-09' );
		$this->event( 'memorial', '2030-04-17', '2030-04-17' );
		$this->event( 'assembly', '2029-12-22', '2029-12-23', array( 'cancels_midweek' => 0, 'cancels_weekend' => 1 ) );
		$this->event( 'convention', '2030-05-03', '2030-05-19' );

		$weeks  = Schedule::sort_week_rows( $this->db->get_results( 'SELECT * FROM wp_clm_meeting_weeks' ) );
		$dates  = array_map( array( Support_Digests::class, 'resolved_dates' ), array_column( $weeks, null, 'id' ) );
		$states = Support_Digests::operational_week_states( $dates );
		self::assertSame( '2029-12-13', $states['2029-12-10']['meeting'] );
		self::assertSame( '2030-01-24', $states['2030-01-21']['meeting'] );
		self::assertSame( '2030-01-01', $states['2029-12-31']['meeting'] );

		// From every day around New Year: one day, a week, and the longest range a phone may ask for.
		for ( $from = new DateTimeImmutable( '2029-12-01' ); $from->format( 'Y-m-d' ) < '2030-02-12'; $from = $from->modify( '+1 day' ) ) {
			foreach ( array( 0, 6, 120 ) as $length ) {
				$first    = $from->format( 'Y-m-d' );
				$last     = $from->modify( "+{$length} days" )->format( 'Y-m-d' );
				$expected = array();
				foreach ( $states as $id => $state ) {
					$midweek = $state['meeting'] >= $first && $state['meeting'] <= $last;
					if ( $midweek || ( $state['weekend'] >= $first && $state['weekend'] <= $last ) ) {
						$expected[] = array( (string) $id, $state, $midweek );
					}
				}
				self::assertSame( $expected, $this->read( $first, $last, 120 === $length ), "{$first} to {$last}" );
			}
		}
	}

	/**
	 * The weeks of a range, as array( id, calendar state, midweek meeting in range ).
	 *
	 * @return list<array{string,array<string,mixed>,bool}>
	 */
	private function read( string $from, string $to, bool $full_rows ): array {
		[$weeks] = ( new ReflectionMethod( Mobile::class, 'schedule_weeks_in_range' ) )->invoke( null, $from, $to, $full_rows );
		return array_map( static fn ( array $week ): array => array( $week['id'], $week['_calendar'], $week['_meeting_in_range'] ), $weeks );
	}

	private function week( string $id, string $label, int $month, int $year ): void {
		$stamps = array( 'created_at' => '2028-01-01 00:00:00', 'updated_at' => '2028-01-01 00:00:00' );
		self::assertNotFalse( $this->db->insert( 'wp_clm_meeting_weeks', array( 'id' => $id, 'week_date' => $label, 'bible_reading' => 'PSALM 1', 'month' => $month, 'year' => $year ) + $stamps ), $this->db->last_error );
	}

	/** @param array<string,mixed> $columns */
	private function event( string $type, string $start, string $end, array $columns = array() ): void {
		$stamps = array( 'created_at' => '2028-01-01 00:00:00', 'updated_at' => '2028-01-01 00:00:00' );
		self::assertNotFalse( $this->db->insert( 'wp_clm_congregation_events', $columns + array( 'id' => $type . $start, 'type' => $type, 'label' => ucfirst( $type ), 'start_date' => $start, 'end_date' => $end ) + $stamps ), $this->db->last_error );
	}
}
