<?php
/**
 * Congregation statistics for record keepers.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Service-year statistics from field-service reports: monthly totals, pioneer
 * progress, auxiliary pioneers, and irregular and inactive publishers.
 *
 * Months are counted as index = year * 12 + (month - 1). A report counts as
 * "shared" when its ministry flag is set. Report rows decide whether a month
 * was auxiliary pioneering (flag) or pioneering (hours without the flag), so
 * monthly totals stay right when someone's pioneer status changed during the
 * year; the pioneer list uses each publisher's current status.
 *
 * Access follows Congregation Records: roster and field-service management in
 * every active group (Secretary, Coordinator). The Service Overseer reads the
 * same page, and nothing else of Congregation Records. Nothing is written here,
 * and every read is audited.
 */
final class Congregation_Statistics {
	private const MAX_PARTICIPANTS = 5000;
	private const MAX_REPORTS      = 120000;
	private const ACTIVITY_MONTHS  = 6;

	/**
	 * Return statistics for one service year.
	 *
	 * @param int $service_year Service year (September to August, named for the year it ends).
	 * @return array<string,mixed>
	 */
	public static function get( int $service_year ): array {
		self::require_access();
		// Names with regularity and hours are as private as the field-service list.
		Security::require_browser_session();
		$service_year = Input::integer( $service_year, 2000, 2200, 'serviceYear' );
		$out          = self::compute( $service_year, current_datetime() );
		Security::require_audit( 'statistics.view', 'congregation_statistics', 'service-year-' . $service_year, null, 'success', array( 'year' => $service_year ) );
		return $out;
	}

	/**
	 * Calculate statistics as of a given moment.
	 *
	 * @param int                $service_year Service year.
	 * @param \DateTimeImmutable $now          Current site time.
	 * @return array<string,mixed>
	 */
	public static function compute( int $service_year, \DateTimeImmutable $now ): array {
		$first = ( $service_year - 1 ) * 12 + 8;
		$last  = $first + 11;
		// Reports for the current month are usually still coming in, so the
		// activity window ends with the last completed month.
		$completed = ( (int) $now->format( 'Y' ) ) * 12 + (int) $now->format( 'n' ) - 2;
		$as_of     = min( $last, $completed );
		$people    = self::participants();
		$reports   = self::reports( $first - ( self::ACTIVITY_MONTHS - 1 ), $last );
		$today     = $now->format( 'Y-m-d' );

		return array(
			'serviceYear' => $service_year,
			'asOf'        => $as_of >= $first ? self::period( $as_of ) : null,
			'months'      => self::monthly_totals( $reports, $first ),
			'pioneers'    => self::pioneers( $people, $reports, $first, $as_of, $today ),
			'auxiliary'   => self::auxiliary( $people, $reports, $first ),
			'activity'    => $as_of >= $first ? self::activity( $people, $reports, self::last_shared( $as_of ), $as_of, $today ) : null,
		);
	}

	/**
	 * Sum each service-year month.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $reports Reports by participant and month index.
	 * @param int                                          $first   First month index of the service year.
	 * @return array<int,array<string,mixed>>
	 */
	private static function monthly_totals( array $reports, int $first ): array {
		$months = array();
		for ( $index = $first; $index < $first + 12; $index++ ) {
			$months[ $index ] = self::period( $index ) + array(
				'publishers'        => 0,
				'bibleStudies'      => 0,
				'auxiliaryPioneers' => 0,
				'auxiliaryHours'    => 0.0,
				'pioneers'          => 0,
				'pioneerHours'      => 0.0,
				// Beside the hours above, never part of them.
				'creditHours'       => 0.0,
			);
		}
		foreach ( $reports as $by_month ) {
			foreach ( $by_month as $index => $report ) {
				if ( ! isset( $months[ $index ] ) ) {
					continue;
				}
				$months[ $index ]['creditHours'] += $report['credit'];
				if ( ! $report['ministry'] ) {
					continue;
				}
				++$months[ $index ]['publishers'];
				$months[ $index ]['bibleStudies'] += $report['bibleStudies'];
				if ( $report['auxiliary'] ) {
					++$months[ $index ]['auxiliaryPioneers'];
					$months[ $index ]['auxiliaryHours'] += $report['hours'] ?? 0.0;
				} elseif ( null !== $report['hours'] ) {
					++$months[ $index ]['pioneers'];
					$months[ $index ]['pioneerHours'] += $report['hours'];
				}
			}
		}
		return array_map(
			static function ( array $month ): array {
				$month['auxiliaryHours'] = round( $month['auxiliaryHours'], 2 );
				$month['pioneerHours']   = round( $month['pioneerHours'], 2 );
				$month['creditHours']    = round( $month['creditHours'], 2 );
				return $month;
			},
			array_values( $months )
		);
	}

	/**
	 * Hours by month for each current regular pioneer, special pioneer, and field missionary.
	 *
	 * Credit hours stand beside the hours (`creditHours`, `totalCreditHours`) and
	 * are part of neither `totalHours` nor the average.
	 *
	 * @param array<string,array<string,mixed>>            $people  Current publishers.
	 * @param array<string,array<int,array<string,mixed>>> $reports Reports by participant and month index.
	 * @param int                                          $first   First month index of the service year.
	 * @param int                                          $as_of   Last completed month index.
	 * @param string                                       $today   Site date.
	 * @return array<int,array<string,mixed>>
	 */
	private static function pioneers( array $people, array $reports, int $first, int $as_of, string $today ): array {
		$out = array();
		foreach ( $people as $id => $person ) {
			if ( 'none' === $person['pioneerStatus'] || ! self::is_current( $person, $today ) ) {
				continue;
			}
			$hours    = array();
			$credits  = array();
			$total    = 0.0;
			$credit   = 0.0;
			$reported = 0;
			for ( $index = $first; $index < $first + 12; $index++ ) {
				$report  = $reports[ $id ][ $index ] ?? null;
				$hours[] = null === $report ? null : $report['hours'];
				// Null for no credit hours, as in the reports themselves.
				$credits[] = null === $report || $report['credit'] <= 0 ? null : $report['credit'];
				$credit   += null === $report ? 0.0 : $report['credit'];
				if ( null !== $report && null !== $report['hours'] ) {
					$total += $report['hours'];
					++$reported;
				}
			}
			$elapsed = max( 0, min( 12, $as_of - $first + 1 ) );
			$out[]   = self::identity( $id, $person ) + array(
				'status'           => $person['pioneerStatus'],
				'hours'            => $hours,
				'totalHours'       => round( $total, 2 ),
				'creditHours'      => $credits,
				'totalCreditHours' => round( $credit, 2 ),
				'monthsReported'   => $reported,
				'averageHours'     => $reported > 0 ? round( $total / $reported, 1 ) : null,
				'monthsRemaining'  => 12 - $elapsed,
			);
		}
		return $out;
	}

	/**
	 * Everyone who auxiliary pioneered during the service year.
	 *
	 * @param array<string,array<string,mixed>>            $people  Publishers.
	 * @param array<string,array<int,array<string,mixed>>> $reports Reports by participant and month index.
	 * @param int                                          $first   First month index of the service year.
	 * @return array<int,array<string,mixed>>
	 */
	private static function auxiliary( array $people, array $reports, int $first ): array {
		$out = array();
		foreach ( $reports as $id => $by_month ) {
			$months = array();
			$total  = 0.0;
			foreach ( $by_month as $index => $report ) {
				if ( $index >= $first && $index < $first + 12 && $report['auxiliary'] ) {
					$months[] = self::period( $index );
					$total   += $report['hours'] ?? 0.0;
				}
			}
			if ( array() === $months || ! isset( $people[ $id ] ) ) {
				continue;
			}
			$out[] = self::identity( $id, $people[ $id ] ) + array(
				'continuous' => $people[ $id ]['continuous'],
				'months'     => $months,
				'totalHours' => round( $total, 2 ),
			);
		}
		usort( $out, static fn( array $a, array $b ): int => array( $a['lastName'], $a['firstName'] ) <=> array( $b['lastName'], $b['firstName'] ) );
		return $out;
	}

	/**
	 * Classify current publishers by the six months ending with the last completed month.
	 *
	 * Irregular: shared in some but not all of the months they belonged to the
	 * congregation. Inactive: shared in none of them, but reported before.
	 * People with no shared month on record at all are listed separately: they
	 * may be new, or not publishers, and are not counted as inactive.
	 *
	 * @param array<string,array<string,mixed>>            $people      Current publishers.
	 * @param array<string,array<int,array<string,mixed>>> $reports     Reports by participant and month index.
	 * @param array<string,int>                            $last_shared Latest shared month index per participant.
	 * @param int                                          $as_of       Last completed month index.
	 * @param string                                       $today       Site date.
	 * @return array<string,mixed>
	 */
	private static function activity( array $people, array $reports, array $last_shared, int $as_of, string $today ): array {
		$start     = $as_of - self::ACTIVITY_MONTHS + 1;
		$regular   = 0;
		$irregular = array();
		$inactive  = array();
		$never     = array();
		foreach ( $people as $id => $person ) {
			if ( ! self::is_current( $person, $today ) ) {
				continue;
			}
			$joined = null === $person['joinIndex'] ? $start : max( $start, $person['joinIndex'] );
			if ( $joined > $as_of ) {
				continue;
			}
			$expected = $as_of - $joined + 1;
			$shared   = 0;
			$last     = $last_shared[ $id ] ?? null;
			foreach ( $reports[ $id ] ?? array() as $index => $report ) {
				if ( $report['ministry'] && $index >= $joined && $index <= $as_of ) {
					++$shared;
				}
			}
			$row = self::identity( $id, $person ) + array(
				'monthsShared'   => $shared,
				'monthsExpected' => $expected,
				'lastShared'     => null === $last ? null : self::period( $last ),
			);
			if ( $shared === $expected ) {
				++$regular;
			} elseif ( 0 === $shared && null === $last ) {
				$never[] = $row;
			} elseif ( 0 === $shared ) {
				$inactive[] = $row;
			} else {
				$irregular[] = $row;
			}
		}
		return array(
			'from'      => self::period( $start ),
			'to'        => self::period( $as_of ),
			'regular'   => $regular,
			'irregular' => $irregular,
			'inactive'  => $inactive,
			'never'     => $never,
		);
	}

	/**
	 * Whether a publisher is active and has not departed.
	 *
	 * @param array<string,mixed> $person Publisher.
	 * @param string              $today  Site date.
	 */
	private static function is_current( array $person, string $today ): bool {
		return $person['active'] && ( null === $person['leaveDate'] || $person['leaveDate'] >= $today );
	}

	/**
	 * Name fields shared by every list.
	 *
	 * @param string              $id     Participant identifier.
	 * @param array<string,mixed> $person Publisher.
	 * @return array<string,mixed>
	 */
	private static function identity( string $id, array $person ): array {
		return array(
			'id'        => $id,
			'firstName' => $person['firstName'],
			'lastName'  => $person['lastName'],
			'groupId'   => $person['groupId'],
		);
	}

	/**
	 * Convert a month index to month and year.
	 *
	 * @param int $index Month index.
	 * @return array{month:int,year:int}
	 */
	private static function period( int $index ): array {
		return array(
			'month' => $index % 12 + 1,
			'year'  => intdiv( $index, 12 ),
		);
	}

	/**
	 * Read every publisher with the fields statistics need, sorted by name.
	 *
	 * @return array<string,array<string,mixed>>
	 * @throws \RuntimeException When publishers cannot be read safely.
	 */
	private static function participants(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, group_id, first_name, last_name, active, join_date, leave_date, pioneer_status, is_continuous_auxiliary
				 FROM %i ORDER BY last_name, first_name, id LIMIT %d',
				Tables::name( 'participants' ),
				self::MAX_PARTICIPANTS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( 'Publishers could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$join                       = null === $row['join_date'] ? null : (string) $row['join_date'];
			$out[ (string) $row['id'] ] = array(
				'groupId'       => (int) $row['group_id'],
				'firstName'     => (string) $row['first_name'],
				'lastName'      => (string) $row['last_name'],
				'active'        => 1 === (int) $row['active'],
				'leaveDate'     => null === $row['leave_date'] ? null : (string) $row['leave_date'],
				'joinIndex'     => null === $join ? null : (int) substr( $join, 0, 4 ) * 12 + (int) substr( $join, 5, 2 ) - 1,
				'pioneerStatus' => in_array( (string) $row['pioneer_status'], array( 'regular', 'special', 'field_missionary' ), true ) ? (string) $row['pioneer_status'] : 'none',
				'continuous'    => 1 === (int) $row['is_continuous_auxiliary'],
			);
		}
		return $out;
	}

	/**
	 * Read reports between two month indexes, keyed by participant and month index.
	 *
	 * @param int $from First month index.
	 * @param int $to   Last month index.
	 * @return array<string,array<int,array<string,mixed>>>
	 * @throws \RuntimeException When reports cannot be read safely.
	 */
	private static function reports( int $from, int $to ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id, year, month, ministry, bible_studies, hours, credit_hours, pioneer_aux FROM %i
				 WHERE (year * 12 + month - 1) BETWEEN %d AND %d LIMIT %d',
				Tables::name( 'field_service_reports' ),
				$from,
				$to,
				self::MAX_REPORTS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_REPORTS ) {
			throw new \RuntimeException( 'Field-service reports could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['participant_id'] ][ (int) $row['year'] * 12 + (int) $row['month'] - 1 ] = array(
				'ministry'     => 1 === (int) $row['ministry'],
				'bibleStudies' => (int) $row['bible_studies'],
				'hours'        => null === $row['hours'] ? null : (float) $row['hours'],
				'credit'       => (float) ( $row['credit_hours'] ?? 0 ),
				'auxiliary'    => 1 === (int) $row['pioneer_aux'],
			);
		}
		return $out;
	}

	/**
	 * Return each publisher's latest month with a shared-in-ministry report, up to a month.
	 *
	 * @param int $as_of Last month index to consider.
	 * @return array<string,int>
	 * @throws \RuntimeException When reports cannot be read safely.
	 */
	private static function last_shared( int $as_of ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id, MAX(year * 12 + month - 1) last_index FROM %i
				 WHERE ministry = 1 AND (year * 12 + month - 1) <= %d GROUP BY participant_id LIMIT %d',
				Tables::name( 'field_service_reports' ),
				$as_of,
				self::MAX_PARTICIPANTS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( 'Field-service history could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['participant_id'] ] = (int) $row['last_index'];
		}
		return $out;
	}

	/**
	 * Gate statistics like Congregation Records.
	 *
	 * @throws Domain_Error When the caller lacks congregation-wide record access.
	 */
	private static function require_access(): void {
		Security::require_cap( Capabilities::MANAGE_FIELD_SERVICE );
		if (
			! Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE )
			|| ! ( Security::can( Capabilities::MANAGE_GROUP_MEMBERS ) || self::current_user_is_service_overseer() )
		) {
			throw new Domain_Error( 'Only the Coordinator, the Secretary and the Service Overseer can open the congregation statistics, and only with access to every active group.', 403, 'congregation_scope_required' );
		}
	}

	/**
	 * Whether the current account is exactly a Service Overseer's. The
	 * capabilities alone do not tell it from a group overseer's with every group.
	 */
	private static function current_user_is_service_overseer(): bool {
		return Capabilities::ROLE_SERVICE_OVERSEER === Capabilities::exact_plugin_role( wp_get_current_user() );
	}

	/**
	 * Gate the Statistics hub tab: Coordinator, Secretary, and Service Overseer
	 * with access to every active group.
	 *
	 * @return true|\WP_Error
	 */
	public static function screen_permission(): bool|\WP_Error {
		$permission = \CLM\OverseerSuite\Access::permission( Capabilities::MANAGE_FIELD_SERVICE );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$allowed = Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE )
			&& ( Security::can( Capabilities::MANAGE_GROUP_MEMBERS ) || self::current_user_is_service_overseer() );
		return $allowed
			? true
			: new \WP_Error(
				'clm_congregation_scope_required',
				__( 'Only the Coordinator, the Secretary and the Service Overseer can open the congregation statistics, and only with access to every active group.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
	}
}
