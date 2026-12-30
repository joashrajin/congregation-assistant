<?php
/**
 * Canonical schedule-month ownership for workbook meeting weeks.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve the schedule period that owns a workbook week.
 *
 * Workbook rows are stored under their configured midweek-meeting month, but
 * schedule months are made of Monday-start weeks. Keeping that distinction here
 * ensures the board, month actions, archives, imports, and S-140 exports agree.
 */
final class Schedule_Period {
	/**
	 * Resolve one stored or importer-shaped week.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 * @return array{key:string,month:int,year:int,start:string,end:string,meeting:string,weekend:string,sunday:string}|null
	 */
	public static function for_week( array $week ): ?array {
		if ( ! isset( $week['week_date'] ) && isset( $week['weekDate'] ) ) {
			$week['week_date'] = $week['weekDate'];
		}
		$dates = Support_Digests::resolved_dates( $week );
		if ( null === $dates ) {
			return null;
		}

		$start = $dates['start'];
		$end   = $dates['end'];
		$year  = (int) substr( $start, 0, 4 );
		$month = (int) substr( $start, 5, 2 );
		return array(
			'key'     => sprintf( '%04d-%02d', $year, $month ),
			'month'   => $month,
			'year'    => $year,
			'start'   => $start,
			'end'     => $end,
			'meeting' => $dates['meeting'],
			'weekend' => $dates['weekend'],
			'sunday'  => $dates['sunday'],
		);
	}

	/**
	 * Whether a week belongs to a requested Monday-start schedule period.
	 *
	 * @param array<string,mixed> $week  Meeting-week row.
	 * @param int                 $month Requested schedule month.
	 * @param int                 $year  Requested schedule year.
	 */
	public static function contains( array $week, int $month, int $year ): bool {
		$period = self::for_week( $week );
		return null !== $period
			&& $period['month'] === $month
			&& $period['year'] === $year;
	}

	/**
	 * Return the stored-year window that can resolve into one schedule year.
	 *
	 * Canonical writes store the configured midweek-meeting month and year. Older
	 * manual rows may instead contain the schedule month/year, though, and the
	 * shared resolver can shift a stored year by at most one across a boundary.
	 * Reading this bounded window keeps those rows visible until they are edited.
	 *
	 * @param int $year Schedule year.
	 * @return array{min:int,max:int}
	 */
	public static function storage_year_window( int $year ): array {
		return array(
			'min' => $year - 1,
			'max' => $year + 1,
		);
	}
}
