<?php
/**
 * When a repeating meeting for field service is held: weekly or monthly.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The dates and turns of a repeating meeting for field service.
 *
 * A pattern is array{repeat:string,weekday:int,monthWeek:int}: a weekly
 * meeting is held on every ISO weekday (1 Monday to 7 Sunday) and has
 * monthWeek 0; a monthly meeting is held once in every calendar month, on the
 * first, second, third, fourth (monthWeek 1 to 4) or last (5) such weekday.
 * Every month has exactly one such date, so a rotation moves one brother per
 * month.
 *
 * Pure: no database and no clock. Dates are Y-m-d, handled in UTC. Months are
 * stepped as whole numbers (12 * year + month - 1), never by adding a month
 * to a date: 30 January plus one month is 2 March, which would skip February.
 * Nothing else in the plugin computes a meeting date or a brother's turn
 * (Field_Service_Group_Turns counts the turns of groups, on these dates); the Android
 * app and the WordPress console have twins of these rules, tested with the
 * same vectors (contracts/fixtures/mobile-field-service-meetings-v1.json,
 * "monthly").
 */
final class Field_Service_Meeting_Pattern {
	public const WEEKLY  = 'weekly';
	public const MONTHLY = 'monthly';
	public const REPEATS = array( self::WEEKLY, self::MONTHLY );

	/** The month week that means the last such weekday of the month. */
	public const LAST = 5;

	/**
	 * The pattern stored on an arrangement row. A missing or unknown
	 * repeat_kind, or a monthly row whose month_week is not 1 to 5, reads as
	 * weekly, so a bad row is weekly everywhere.
	 *
	 * @param array<string,mixed> $row Arrangement row.
	 * @return array{repeat:string,weekday:int,monthWeek:int}
	 */
	public static function of( array $row ): array {
		$month_week = (int) ( $row['month_week'] ?? 0 );
		$monthly    = self::MONTHLY === (string) ( $row['repeat_kind'] ?? '' ) && $month_week >= 1 && $month_week <= self::LAST;
		return self::make( $monthly ? self::MONTHLY : self::WEEKLY, (int) ( $row['weekday'] ?? 0 ), $month_week );
	}

	/**
	 * A pattern from its parts. A weekly pattern has no month week.
	 *
	 * @param string $repeat     Weekly or monthly.
	 * @param int    $weekday    ISO weekday.
	 * @param int    $month_week 1 to 4, or 5 for the last; ignored for weekly.
	 * @return array{repeat:string,weekday:int,monthWeek:int}
	 */
	public static function make( string $repeat, int $weekday, int $month_week ): array {
		$monthly = self::MONTHLY === $repeat;
		return array(
			'repeat'    => $monthly ? self::MONTHLY : self::WEEKLY,
			'weekday'   => $weekday,
			'monthWeek' => $monthly ? $month_week : 0,
		);
	}

	/**
	 * Whether two patterns give the same dates.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int} $left  One pattern.
	 * @param array{repeat:string,weekday:int,monthWeek:int} $right Another.
	 */
	public static function same( array $left, array $right ): bool {
		return $left['repeat'] === $right['repeat'] && $left['weekday'] === $right['weekday'] && $left['monthWeek'] === $right['monthWeek'];
	}

	/**
	 * Whether the meeting is held on a date.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern The pattern.
	 * @param string                                         $date    Y-m-d.
	 */
	public static function is_occurrence( array $pattern, string $date ): bool {
		if ( self::MONTHLY !== $pattern['repeat'] ) {
			return self::iso_weekday( $date ) === $pattern['weekday'];
		}
		[ $year, $month ] = self::parts( $date );
		return self::in_month( $pattern, $year, $month ) === $date;
	}

	/**
	 * The first date on or after $date on which the meeting is held.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern The pattern.
	 * @param string                                         $date    Y-m-d.
	 */
	public static function next_on_or_after( array $pattern, string $date ): string {
		if ( self::MONTHLY !== $pattern['repeat'] ) {
			return self::next_weekday( $pattern['weekday'], $date );
		}
		[ $year, $month ] = self::parts( $date );
		$in_month         = self::in_month( $pattern, $year, $month );
		if ( $in_month >= $date ) {
			return $in_month;
		}
		[ $year, $month ] = self::year_month( self::month_number( $date ) + 1 );
		return self::in_month( $pattern, $year, $month );
	}

	/**
	 * Every date from $from to $to (both included) on which the meeting is
	 * held, soonest first.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern The pattern.
	 * @param string                                         $from    First date, Y-m-d.
	 * @param string                                         $to      Last date, Y-m-d.
	 * @return list<string>
	 */
	public static function between( array $pattern, string $from, string $to ): array {
		$dates = array();
		if ( self::MONTHLY !== $pattern['repeat'] ) {
			for ( $date = self::next_weekday( $pattern['weekday'], $from ); $date <= $to; $date = self::add_days( $date, 7 ) ) {
				$dates[] = $date;
			}
			return $dates;
		}
		$last = self::month_number( $to );
		for ( $number = self::month_number( $from ); $number <= $last; $number++ ) {
			[ $year, $month ] = self::year_month( $number );
			$date             = self::in_month( $pattern, $year, $month );
			if ( $date >= $from && $date <= $to ) {
				$dates[] = $date;
			}
		}
		return $dates;
	}

	/**
	 * How many meetings lie between a first turn and a date: 0 from the first
	 * meeting on or after $start, 1 from the one after it, and so on; negative
	 * before it. Weekly: whole weeks from $start. Monthly: months from the
	 * month of the first meeting on or after $start to the month of the last
	 * meeting on or before $date.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern The pattern.
	 * @param string                                         $start   The first turn, Y-m-d.
	 * @param string                                         $date    Y-m-d.
	 */
	public static function number( array $pattern, string $start, string $date ): int {
		if ( self::MONTHLY !== $pattern['repeat'] ) {
			return (int) floor( self::days_between( $start, $date ) / 7 );
		}
		[ $year, $month ] = self::parts( $date );
		$index            = self::month_number( $date ) - ( self::in_month( $pattern, $year, $month ) <= $date ? 0 : 1 );
		return $index - self::month_number( self::next_on_or_after( $pattern, $start ) );
	}

	/**
	 * Whose turn a date is, strictly by calendar: ((number mod n) + n) mod n,
	 * so a cancelled meeting still uses its turn. Always a position; whether
	 * a date before the first turn has a brother at all is the caller's rule.
	 *
	 * @param int                                            $count   How many brothers take turns.
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern The pattern.
	 * @param string                                         $start   The first turn, Y-m-d.
	 * @param string                                         $date    Y-m-d.
	 */
	public static function turn( int $count, array $pattern, string $start, string $date ): int {
		if ( $count < 1 ) {
			return 0;
		}
		return ( ( self::number( $pattern, $start, $date ) % $count ) + $count ) % $count;
	}

	/**
	 * The one date in a calendar month on which a monthly meeting is held.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern A monthly pattern.
	 * @param int                                            $year    Year.
	 * @param int                                            $month   Month, 1 to 12.
	 */
	public static function in_month( array $pattern, int $year, int $month ): string {
		$weekday = $pattern['weekday'];
		if ( self::LAST === $pattern['monthWeek'] ) {
			$days = (int) gmdate( 't', (int) gmmktime( 0, 0, 0, $month, 1, $year ) );
			$day  = $days - ( ( self::iso_weekday( self::ymd( $year, $month, $days ) ) - $weekday + 7 ) % 7 );
		} else {
			$day = 1 + ( ( $weekday - self::iso_weekday( self::ymd( $year, $month, 1 ) ) + 7 ) % 7 ) + 7 * ( $pattern['monthWeek'] - 1 );
		}
		return self::ymd( $year, $month, $day );
	}

	/**
	 * The first date on or after $from that falls on an ISO weekday.
	 *
	 * @param int    $weekday ISO weekday.
	 * @param string $from    Y-m-d.
	 */
	private static function next_weekday( int $weekday, string $from ): string {
		return self::add_days( $from, ( $weekday - self::iso_weekday( $from ) + 7 ) % 7 );
	}

	/**
	 * The ISO weekday of a date.
	 *
	 * @param string $date Y-m-d.
	 */
	private static function iso_weekday( string $date ): int {
		return (int) gmdate( 'N', self::timestamp( $date ) );
	}

	/**
	 * A date some days later.
	 *
	 * @param string $date Y-m-d.
	 * @param int    $days Days to add.
	 */
	private static function add_days( string $date, int $days ): string {
		[ $year, $month, $day ] = self::parts( $date );
		return gmdate( 'Y-m-d', (int) gmmktime( 0, 0, 0, $month, $day + $days, $year ) );
	}

	/**
	 * Whole days from one date to another; negative when $to is earlier.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 */
	private static function days_between( string $from, string $to ): int {
		return (int) round( ( self::timestamp( $to ) - self::timestamp( $from ) ) / 86400 );
	}

	/**
	 * A date's month as one number: 12 * year + (month - 1).
	 *
	 * @param string $date Y-m-d.
	 */
	private static function month_number( string $date ): int {
		[ $year, $month ] = self::parts( $date );
		return 12 * $year + ( $month - 1 );
	}

	/**
	 * The year and month of a month number.
	 *
	 * @param int $number 12 * year + (month - 1).
	 * @return array{0:int,1:int}
	 */
	private static function year_month( int $number ): array {
		return array( intdiv( $number, 12 ), ( $number % 12 ) + 1 );
	}

	/**
	 * The year, month and day of a Y-m-d date.
	 *
	 * @param string $date Y-m-d.
	 * @return array{0:int,1:int,2:int}
	 */
	private static function parts( string $date ): array {
		return array( (int) substr( $date, 0, 4 ), (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ) );
	}

	/**
	 * Midnight UTC of a Y-m-d date.
	 *
	 * @param string $date Y-m-d.
	 */
	private static function timestamp( string $date ): int {
		[ $year, $month, $day ] = self::parts( $date );
		return (int) gmmktime( 0, 0, 0, $month, $day, $year );
	}

	/**
	 * A Y-m-d date from its parts.
	 *
	 * @param int $year  Year.
	 * @param int $month Month, 1 to 12.
	 * @param int $day   Day of the month.
	 */
	private static function ymd( int $year, int $month, int $day ): string {
		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}
}
