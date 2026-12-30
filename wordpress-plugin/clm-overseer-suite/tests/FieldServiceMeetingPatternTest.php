<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern as Pattern;
use PHPUnit\Framework\TestCase;

/**
 * When a repeating meeting for field service is held and whose turn a date
 * is: the contract's monthly vectors (which the Android app and the WordPress
 * console run too), and proof that weekly meetings are computed exactly as
 * before the pattern class existed.
 */
final class FieldServiceMeetingPatternTest extends TestCase {
	/** @var array<string,mixed> */
	private array $monthly;

	protected function setUp(): void {
		$fixture       = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-field-service-meetings-v1.json' ),
			true,
			64,
			JSON_THROW_ON_ERROR
		);
		$this->monthly = $fixture['monthly'];
	}

	public function test_the_constants_name_two_repeats_and_the_last_week(): void {
		self::assertSame( array( 'weekly', 'monthly' ), Pattern::REPEATS );
		self::assertSame( 'weekly', Pattern::WEEKLY );
		self::assertSame( 'monthly', Pattern::MONTHLY );
		self::assertSame( 5, Pattern::LAST );
		self::assertSame( array( '1', '2', '3', '4', '5' ), array_map( 'strval', array_keys( $this->monthly['monthWeekLabels'] ) ) );
	}

	public function test_a_stored_row_reads_as_weekly_unless_it_is_a_complete_monthly_pattern(): void {
		$weekly = array( 'repeat' => 'weekly', 'weekday' => 6, 'monthWeek' => 0 );
		self::assertSame( $weekly, Pattern::of( array( 'weekday' => 6 ) ), 'A row from before the columns existed.' );
		self::assertSame( $weekly, Pattern::of( array( 'weekday' => '6', 'repeat_kind' => 'weekly', 'month_week' => '0' ) ) );
		self::assertSame( $weekly, Pattern::of( array( 'weekday' => 6, 'repeat_kind' => 'fortnightly', 'month_week' => 2 ) ), 'An unknown repeat.' );
		self::assertSame( $weekly, Pattern::of( array( 'weekday' => 6, 'repeat_kind' => 'monthly', 'month_week' => 0 ) ), 'Monthly without its week.' );
		self::assertSame( $weekly, Pattern::of( array( 'weekday' => 6, 'repeat_kind' => 'monthly', 'month_week' => 9 ) ), 'Monthly with a week out of range.' );
		self::assertSame( $weekly, Pattern::of( array( 'weekday' => 6, 'repeat_kind' => 'weekly', 'month_week' => 3 ) ), 'A weekly row never has a week.' );
		self::assertSame( array( 'repeat' => 'monthly', 'weekday' => 6, 'monthWeek' => 5 ), Pattern::of( array( 'weekday' => '6', 'repeat_kind' => 'monthly', 'month_week' => '5' ) ) );
		self::assertSame( $weekly, Pattern::make( 'weekly', 6, 4 ) );
		self::assertSame( array( 'repeat' => 'monthly', 'weekday' => 6, 'monthWeek' => 4 ), Pattern::make( 'monthly', 6, 4 ) );
		self::assertTrue( Pattern::same( Pattern::make( 'weekly', 6, 2 ), Pattern::make( 'weekly', 6, 0 ) ) );
		self::assertTrue( Pattern::same( Pattern::make( 'monthly', 6, 2 ), Pattern::make( 'monthly', 6, 2 ) ) );
		self::assertFalse( Pattern::same( Pattern::make( 'monthly', 6, 2 ), Pattern::make( 'monthly', 6, 3 ) ) );
		self::assertFalse( Pattern::same( Pattern::make( 'monthly', 6, 2 ), Pattern::make( 'monthly', 7, 2 ) ) );
		self::assertFalse( Pattern::same( Pattern::make( 'monthly', 6, 1 ), Pattern::make( 'weekly', 6, 0 ) ) );
	}

	public function test_the_dates_in_a_range_are_the_fixtures_and_no_other_day_is_an_occurrence(): void {
		self::assertGreaterThanOrEqual( 14, count( $this->monthly['occurrences'] ) );
		foreach ( $this->monthly['occurrences'] as $index => $case ) {
			$pattern = $this->pattern( $case );
			self::assertSame( $case['dates'], Pattern::between( $pattern, $case['from'], $case['to'] ), "occurrences[{$index}]" );
			// Every day of the range, and a week on either side of it.
			for ( $date = $this->addDays( $case['from'], -7 ); $date <= $this->addDays( $case['to'], 7 ); $date = $this->addDays( $date, 1 ) ) {
				if ( $date < $case['from'] || $date > $case['to'] ) {
					// Outside the range a date is an occurrence exactly when a wider range lists it.
					self::assertSame( in_array( $date, Pattern::between( $pattern, $date, $date ), true ), Pattern::is_occurrence( $pattern, $date ), "occurrences[{$index}] {$date}" );
					continue;
				}
				self::assertSame( in_array( $date, $case['dates'], true ), Pattern::is_occurrence( $pattern, $date ), "occurrences[{$index}] {$date}" );
			}
			foreach ( $case['dates'] as $date ) {
				self::assertSame( $date, Pattern::next_on_or_after( $pattern, $date ), "occurrences[{$index}] {$date} is its own next date" );
				self::assertFalse( Pattern::is_occurrence( $pattern, $this->addDays( $date, 1 ) ) );
				self::assertFalse( Pattern::is_occurrence( $pattern, $this->addDays( $date, -1 ) ) );
				if ( 'monthly' === $case['repeat'] ) {
					self::assertFalse( Pattern::is_occurrence( $pattern, $this->addDays( $date, 7 ) ), 'The same weekday a week later is another week of the month.' );
					self::assertFalse( Pattern::is_occurrence( $pattern, $this->addDays( $date, -7 ) ) );
				}
			}
		}
		// A reversed range holds nothing.
		self::assertSame( array(), Pattern::between( Pattern::make( 'monthly', 6, 1 ), '2027-03-01', '2027-01-01' ) );
		self::assertSame( array(), Pattern::between( Pattern::make( 'weekly', 6, 0 ), '2027-03-01', '2027-01-01' ) );
	}

	public function test_the_next_date_and_the_meeting_numbers_are_the_fixtures(): void {
		foreach ( $this->monthly['next'] as $index => $case ) {
			self::assertSame( $case['date'], Pattern::next_on_or_after( $this->pattern( $case ), $case['from'] ), "next[{$index}]" );
		}
		$default = $this->monthly['firstTurnDefault'];
		self::assertSame( $default['rotationStartDate'], Pattern::next_on_or_after( $this->pattern( $default ), $default['today'] ) );
		foreach ( $this->monthly['numbers'] as $index => $case ) {
			self::assertSame( $case['number'], Pattern::number( $this->pattern( $case ), $case['start'], $case['date'] ), "numbers[{$index}]" );
		}
		$with_number = 0;
		foreach ( $this->monthly['turns'] as $index => $case ) {
			if ( null === $case['index'] ) {
				// "No brother before the first turn" is the callers' rule; the date is before the first turn.
				self::assertLessThan( $case['rotationStartDate'], $case['date'], "turns[{$index}]" );
				continue;
			}
			++$with_number;
			self::assertSame( $case['index'], Pattern::turn( $case['brothers'], $this->pattern( $case ), $case['rotationStartDate'], $case['date'] ), "turns[{$index}]" );
		}
		self::assertGreaterThanOrEqual( 8, $with_number );
		self::assertSame( 0, Pattern::turn( 0, Pattern::make( 'monthly', 6, 1 ), '2027-02-06', '2027-03-06' ) );
	}

	public function test_a_month_never_skips_or_repeats_a_turn_and_a_month_is_never_added_to_a_date(): void {
		foreach ( array( 1, 2, 3, 4, 5 ) as $week ) {
			foreach ( range( 1, 7 ) as $weekday ) {
				$pattern = Pattern::make( 'monthly', $weekday, $week );
				$dates   = Pattern::between( $pattern, '2026-01-01', '2029-12-31' );
				self::assertCount( 48, $dates, "One date in each of 48 months for week {$week}, weekday {$weekday}." );
				foreach ( $dates as $at => $date ) {
					self::assertSame( sprintf( '%04d-%02d', 2026 + intdiv( $at, 12 ), 1 + $at % 12 ), substr( $date, 0, 7 ) );
					self::assertSame( $weekday, (int) ( new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ) )->format( 'N' ) );
					self::assertSame( $at, Pattern::number( $pattern, $dates[0], $date ), 'One brother per month.' );
					// The day before a meeting still belongs to the meeting before it.
					self::assertSame( $at - 1, Pattern::number( $pattern, $dates[0], $this->addDays( $date, -1 ) ) );
					if ( $at > 0 ) {
						self::assertSame( $date, Pattern::next_on_or_after( $pattern, $this->addDays( $dates[ $at - 1 ], 1 ) ) );
						self::assertLessThanOrEqual( 35, ( strtotime( $date . ' UTC' ) - strtotime( $dates[ $at - 1 ] . ' UTC' ) ) / 86400, 'Two meetings are at most five weeks apart.' );
					}
					$day = (int) substr( $date, 8, 2 );
					if ( 5 === $week ) {
						self::assertGreaterThan( (int) ( new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ) )->format( 't' ) - 7, $day );
					} else {
						self::assertGreaterThan( 7 * ( $week - 1 ), $day );
						self::assertLessThanOrEqual( 7 * $week, $day );
					}
				}
			}
		}
		// From 30 or 31 January the next month is February, not March.
		self::assertSame( '2027-02-27', Pattern::next_on_or_after( Pattern::make( 'monthly', 6, 5 ), '2027-01-31' ) );
		self::assertSame( '2027-02-06', Pattern::next_on_or_after( Pattern::make( 'monthly', 6, 1 ), '2027-01-30' ) );
		self::assertSame( '2028-02-29', Pattern::in_month( Pattern::make( 'monthly', 2, 5 ), 2028, 2 ) );
		self::assertSame( '2027-01-02', Pattern::next_on_or_after( Pattern::make( 'monthly', 6, 1 ), '2026-12-06' ), 'December goes on to January of the next year.' );
	}

	/**
	 * Weekly meetings are computed exactly as before: the three formulas that
	 * the pattern class replaced are kept below, word for word, and compared
	 * with it over every weekday, six weeks of dates around a year end and a
	 * leap day, every rotation size and offsets from two months before to more
	 * than a year after the first turn.
	 */
	public function test_weekly_results_equal_the_formulas_the_pattern_class_replaced(): void {
		$starts = array();
		foreach ( array( array( '2026-12-20', '2027-01-10' ), array( '2028-02-20', '2028-03-05' ) ) as [ $first, $last ] ) {
			for ( $date = $first; $date <= $last; $date = $this->addDays( $date, 1 ) ) {
				$starts[] = $date;
			}
		}
		self::assertCount( 37, $starts );
		$different = array();
		$compared  = 0;
		foreach ( $starts as $from ) {
			foreach ( range( 1, 7 ) as $weekday ) {
				$pattern = Pattern::make( 'weekly', $weekday, 0 );
				$next    = self::legacyNextWeekday( $weekday, $from );
				if ( Pattern::next_on_or_after( $pattern, $from ) !== $next ) {
					$different[] = "next {$weekday} {$from}";
				}
				if ( Pattern::is_occurrence( $pattern, $from ) !== ( $next === $from ) ) {
					$different[] = "is {$weekday} {$from}";
				}
				foreach ( array( 0, 6, 41, 119 ) as $days ) {
					$to = $this->addDays( $from, $days );
					if ( Pattern::between( $pattern, $from, $to ) !== self::legacyDates( $weekday, $from, $to ) ) {
						$different[] = "between {$weekday} {$from} {$to}";
					}
				}
			}
			for ( $offset = -60; $offset <= 400; $offset++ ) {
				$date = $this->addDays( $from, $offset );
				for ( $count = 2; $count <= 12; $count++ ) {
					$legacy = self::legacyRotationIndex( $count, $from, $date );
					foreach ( range( 1, 7 ) as $weekday ) {
						++$compared;
						if ( Pattern::turn( $count, Pattern::make( 'weekly', $weekday, 0 ), $from, $date ) !== $legacy ) {
							$different[] = "turn {$count} {$weekday} {$from} {$date}";
						}
					}
				}
			}
		}
		self::assertSame( 37 * 461 * 11 * 7, $compared );
		self::assertSame( array(), array_slice( $different, 0, 10 ) );
	}

	/** Field_Service_Meetings::next_weekday() as it was before the pattern class. */
	private static function legacyNextWeekday( int $weekday, string $from ): string {
		return self::legacyAddDays( $from, ( $weekday - self::legacyIsoWeekday( $from ) + 7 ) % 7 );
	}

	/**
	 * The loop of Field_Service_Meetings::occurrences() as it was before the pattern class.
	 *
	 * @return list<string>
	 */
	private static function legacyDates( int $weekday, string $from, string $to ): array {
		$dates = array();
		for ( $date = self::legacyNextWeekday( $weekday, $from ); $date <= $to; $date = self::legacyAddDays( $date, 7 ) ) {
			$dates[] = $date;
		}
		return $dates;
	}

	/** Field_Service_Meetings::rotation_index() as it was before the pattern class. */
	private static function legacyRotationIndex( int $count, string $start, string $date ): int {
		if ( $count < 1 ) {
			return 0;
		}
		$utc   = new \DateTimeZone( 'UTC' );
		$diff  = ( new \DateTimeImmutable( $start, $utc ) )->diff( new \DateTimeImmutable( $date, $utc ) );
		$days  = (int) $diff->days * ( 1 === $diff->invert ? -1 : 1 );
		$weeks = (int) floor( $days / 7 );
		return ( ( $weeks % $count ) + $count ) % $count;
	}

	private static function legacyIsoWeekday( string $date ): int {
		return (int) ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->format( 'N' );
	}

	private static function legacyAddDays( string $date, int $days ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( '+' . $days . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * @param array<string,mixed> $case A fixture vector.
	 * @return array{repeat:string,weekday:int,monthWeek:int}
	 */
	private function pattern( array $case ): array {
		return Pattern::make( (string) $case['repeat'], (int) $case['weekday'], (int) ( $case['monthWeek'] ?? 0 ) );
	}

	private function addDays( string $date, int $days ): string {
		return ( new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ) )->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' )->format( 'Y-m-d' );
	}
}
