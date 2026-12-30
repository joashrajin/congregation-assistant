<?php
/**
 * Whose turn it is when groups take turns on a repeating meeting.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern as Pattern;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The turns of the groups on a repeating Cart Witnessing meeting.
 *
 * Turns are counted, not stored. Every date of the meeting from the first
 * turn on either uses a turn or is skipped and moves the turn on to the next
 * date, and the turn's group of a date is the group at (number of earlier
 * dates that use a turn) mod n:
 * - a date that is held uses a turn, also when another group was chosen for
 *   it, so nobody else's turn moves;
 * - a date cancelled by hand moves the turn on, unless its group misses its
 *   turn: then it uses the turn;
 * - a date in a special week with nothing stored is skipped by itself and
 *   moves the turn on. A stored scheduled date is always held.
 * There are no dates before the first turn, and a stored date there or off the
 * meeting's pattern is not counted.
 *
 * Pure: no database and no clock. Field_Service_Meeting_Pattern gives the
 * dates; unlike its turn(), which counts the brothers' turns by calendar, a
 * skipped date here is not a turn. The caller passes everything stored since
 * the first turn, never only the range it asks for. Tested with the contract's
 * vectors (contracts/fixtures/mobile-field-service-meetings-v1.json,
 * "groupTurns").
 */
final class Field_Service_Group_Turns {
	public const NOT_SKIPPED  = 'none';
	public const CANCELLED    = 'cancelled';
	public const SPECIAL_WEEK = 'special_week';

	/**
	 * Every date from $from to $to (both included) on which the meeting falls,
	 * skipped ones too, soonest first. No groups or no date gives an empty list.
	 *
	 * The turnGroupId of a skipped date is the group that then goes on the next
	 * date (movesOn) or misses its turn. groupId is the group chosen for the
	 * date, also when it was cancelled, else the turn's group.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int}                    $pattern       The meeting's pattern.
	 * @param string                                                            $start         The first turn, Y-m-d.
	 * @param int[]                                                             $groups        The active groups in order, the first turn's first.
	 * @param array<string,array{status:string,groupId?:int,turnMovesOn?:bool}> $stored        Stored dates by Y-m-d, all since the first turn; see stored().
	 * @param string[]                                                          $special_dates The dates, since the first turn, that fall in a special week.
	 * @param string                                                            $from          First date asked, Y-m-d.
	 * @param string                                                            $to            Last date asked, Y-m-d.
	 * @phpstan-param list<int> $groups
	 * @phpstan-param list<string> $special_dates
	 * @return list<array{date:string,turnGroupId:int,groupId:int,chosen:bool,skipped:string,movesOn:bool}>
	 */
	public static function dates( array $pattern, string $start, array $groups, array $stored, array $special_dates, string $from, string $to ): array {
		$count = count( $groups );
		if ( 0 === $count ) {
			return array();
		}
		$special = array_fill_keys( $special_dates, true );
		$used    = 0;
		$dates   = array();
		foreach ( Pattern::between( $pattern, $start, $to ) as $date ) {
			$row      = $stored[ $date ] ?? null;
			$skipped  = self::NOT_SKIPPED;
			$moves_on = false;
			if ( null === $row && isset( $special[ $date ] ) ) {
				$skipped  = self::SPECIAL_WEEK;
				$moves_on = true;
			} elseif ( null !== $row && 'cancelled' === $row['status'] ) {
				$skipped  = self::CANCELLED;
				$moves_on = $row['turnMovesOn'] ?? false;
			}
			if ( $date >= $from ) {
				$turn_group = $groups[ $used % $count ];
				$chosen     = $row['groupId'] ?? 0;
				$dates[]    = array(
					'date'        => $date,
					'turnGroupId' => $turn_group,
					'groupId'     => $chosen > 0 ? $chosen : $turn_group,
					'chosen'      => $chosen > 0,
					'skipped'     => $skipped,
					'movesOn'     => $moves_on,
				);
			}
			if ( ! $moves_on ) {
				++$used;
			}
		}
		return $dates;
	}

	/**
	 * The same turns with everything before a day left behind: the first turn
	 * is the meeting's next date on or after $day, and the group whose turn that
	 * is comes first. Every date from then on keeps its group. A first turn on
	 * or after $day stays as it is.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int}                    $pattern       The meeting's pattern.
	 * @param string                                                            $start         The first turn, Y-m-d.
	 * @param int[]                                                             $groups        The active groups in order, the first turn's first.
	 * @param array<string,array{status:string,groupId?:int,turnMovesOn?:bool}> $stored        Stored dates by Y-m-d, all since the first turn.
	 * @param string[]                                                          $special_dates The dates, since the first turn, that fall in a special week.
	 * @param string                                                            $day           The congregation's today, or a later day to start from, Y-m-d.
	 * @phpstan-param list<int> $groups
	 * @phpstan-param list<string> $special_dates
	 * @return array{startDate:string,groups:list<int>}
	 */
	public static function rolled( array $pattern, string $start, array $groups, array $stored, array $special_dates, string $day ): array {
		if ( $start >= $day ) {
			return array(
				'startDate' => $start,
				'groups'    => $groups,
			);
		}
		$next = Pattern::next_on_or_after( $pattern, $day );
		$due  = self::dates( $pattern, $start, $groups, $stored, $special_dates, $next, $next );
		return array(
			'startDate' => $next,
			'groups'    => array() === $due ? $groups : self::turned( $groups, $due[0]['turnGroupId'] ),
		);
	}

	/**
	 * The groups whose turns were used from $from to $to (both included), by
	 * date, soonest first. The first turn may by now have been moved on past
	 * $from (rolled()): the turns before it are then read back from the end of
	 * the list, which is where it put them.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int}                    $pattern       The meeting's pattern.
	 * @param string                                                            $start         The first turn, Y-m-d.
	 * @param int[]                                                             $groups        The active groups in order, the first turn's first.
	 * @param array<string,array{status:string,groupId?:int,turnMovesOn?:bool}> $stored        Stored dates by Y-m-d, all since $from or the first turn.
	 * @param string[]                                                          $special_dates The dates, since then, that fall in a special week.
	 * @param string                                                            $from          First date asked, Y-m-d.
	 * @param string                                                            $to            Last date asked, Y-m-d.
	 * @phpstan-param list<int> $groups
	 * @phpstan-param list<string> $special_dates
	 * @return array<string,int>
	 */
	public static function used( array $pattern, string $start, array $groups, array $stored, array $special_dates, string $from, string $to ): array {
		$count  = count( $groups );
		$since  = min( $from, $start );
		$dates  = array_column( array_filter( self::dates( $pattern, $since, $groups, $stored, $special_dates, $since, $to ), static fn( array $turn ): bool => ! $turn['movesOn'] ), 'date' );
		$before = count( array_filter( $dates, static fn( string $date ): bool => $date < $start ) );
		$used   = array();
		foreach ( $dates as $index => $date ) {
			if ( $date >= $from ) {
				$place         = ( $index - $before ) % $count;
				$used[ $date ] = $groups[ $place < 0 ? $place + $count : $place ];
			}
		}
		return $used;
	}

	/**
	 * How many turns of a list, round and round, are the last ones that were
	 * used: the most with which it can go on from them. 0 when it begins with
	 * another group than any of them did.
	 *
	 * @param int[] $groups Groups in order, at least one.
	 * @param int[] $went   The groups that went, soonest first.
	 * @phpstan-param non-empty-list<int> $groups
	 * @phpstan-param list<int> $went
	 */
	public static function already_used( array $groups, array $went ): int {
		$count = count( $groups );
		for ( $turns = count( $went ); $turns > 0; $turns-- ) {
			$last = array_slice( $went, -$turns );
			if ( array_map( static fn( int $index ): int => $groups[ $index % $count ], array_keys( $last ) ) === $last ) {
				return $turns;
			}
		}
		return 0;
	}

	/**
	 * A list turned round so that one of its groups comes first. A list that
	 * also holds deactivated groups keeps them in their places this way.
	 *
	 * @param int[] $groups Groups in order.
	 * @param int   $first  The group to come first; the list stays as it is when it is not in it.
	 * @phpstan-param list<int> $groups
	 * @return list<int>
	 */
	public static function turned( array $groups, int $first ): array {
		$place = array_search( $first, $groups, true );
		return false === $place ? $groups : array_merge( array_slice( $groups, $place ), array_slice( $groups, 0, $place ) );
	}

	/**
	 * A list after one group was combined into another: the kept group takes the
	 * old one's place, and only the earlier of the two places when both were
	 * listed. A list of one stays a list.
	 *
	 * @param int[] $groups Groups in order.
	 * @param int   $source The group that is no more.
	 * @param int   $target The group it was combined into.
	 * @phpstan-param list<int> $groups
	 * @return list<int>
	 */
	public static function combined( array $groups, int $source, int $target ): array {
		return array_values( array_unique( array_map( static fn( int $group_id ): int => $source === $group_id ? $target : $group_id, $groups ) ) );
	}

	/**
	 * Stored dates in the shape that is counted, by their date. A chosen group
	 * that is no longer active reads as whoever's turn it is; the status still
	 * counts.
	 *
	 * @param list<array<string,mixed>> $rows          Rows of field_service_meeting_occurrences of one meeting.
	 * @param int[]                     $active_groups Every active group, in the turns or not.
	 * @phpstan-param list<int> $active_groups
	 * @return array<string,array{status:string,groupId:int,turnMovesOn:bool}>
	 */
	public static function stored( array $rows, array $active_groups ): array {
		$stored = array();
		foreach ( $rows as $row ) {
			$cancelled = 'cancelled' === (string) ( $row['status'] ?? '' );
			$group_id  = (int) ( $row['group_id'] ?? 0 );

			$stored[ (string) ( $row['occurrence_date'] ?? '' ) ] = array(
				'status'      => $cancelled ? 'cancelled' : 'scheduled',
				'groupId'     => in_array( $group_id, $active_groups, true ) ? $group_id : 0,
				'turnMovesOn' => $cancelled && 1 === (int) ( $row['turn_moves_on'] ?? 0 ),
			);
		}
		return $stored;
	}
}
