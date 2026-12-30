<?php
/**
 * Territory Assignment Record (S-13).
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
 * A read model of territory assignments laid out like the S-13.
 *
 * Each active, non-exception territory lists the date it was last completed
 * before the service year, then every assignment that was open at some point
 * during the year, oldest first. The service year follows the congregation's
 * territory service-year start month (September by default). Assignments are
 * still edited in Territory Admin; this view only reads them. Access requires
 * territory management in every active group (Coordinator, Service Overseer).
 */
final class Territory_Assignment_Record {
	private const MAX_TERRITORIES = 2000;
	private const MAX_ASSIGNMENTS = 20000;

	/**
	 * Return the S-13 for one service year.
	 *
	 * @param int $service_year Service year.
	 * @return array<string,mixed>
	 */
	public static function get( int $service_year ): array {
		self::require_access();
		return self::record( Input::integer( $service_year, 2000, 2200, 'serviceYear' ) );
	}

	/**
	 * Gate the S-13 screen: territory management across the congregation.
	 *
	 * @return true|\WP_Error
	 */
	public static function screen_permission(): bool|\WP_Error {
		$permission = \CLM\OverseerSuite\Access::permission( Capabilities::MANAGE_TERRITORIES );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		return Security::can_all_active_groups( Capabilities::MANAGE_TERRITORIES )
			? true
			: new \WP_Error( 'clm_congregation_scope_required', __( 'The territory assignment record requires access to every active group.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
	}

	/** Return the territory service year containing the congregation's current date. */
	public static function current_service_year(): int {
		$now   = current_datetime();
		$start = self::start_month();
		$year  = (int) $now->format( 'Y' );
		return $start > 1 && (int) $now->format( 'n' ) >= $start ? $year + 1 : $year;
	}

	/**
	 * Return the inclusive date range of a territory service year.
	 *
	 * @param int $service_year Service year.
	 * @return array{start:string,end:string}
	 */
	public static function range( int $service_year ): array {
		$start_month = self::start_month();
		$first_year  = $start_month > 1 ? $service_year - 1 : $service_year;
		$start       = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $first_year, $start_month ), new \DateTimeZone( 'UTC' ) );
		return array(
			'start' => $start->format( 'Y-m-d' ),
			'end'   => $start->modify( '+1 year' )->modify( '-1 day' )->format( 'Y-m-d' ),
		);
	}

	/**
	 * Build the record without the access check, for the export builder.
	 *
	 * Exports::authorize_context() verifies congregation scope first.
	 *
	 * @param int $service_year Service year.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When territories or assignments cannot be read safely.
	 */
	public static function record( int $service_year ): array {
		global $wpdb;
		$range = self::range( $service_year );
		Db::clear_error();
		$territories = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, t.number, t.locality,
					(SELECT MAX(a.date_completed) FROM %i a WHERE a.territory_id = t.id AND a.date_completed < %s) last_completed
				 FROM %i t WHERE t.status = 'active' AND t.is_exception = 0
				 ORDER BY t.number, t.id LIMIT %d",
				Tables::name( 'territory_assignments' ),
				$range['start'],
				Tables::name( 'territories' ),
				self::MAX_TERRITORIES + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $territories ) || count( $territories ) > self::MAX_TERRITORIES ) {
			throw new \RuntimeException( 'Territories could not be read safely.' );
		}
		Db::clear_error();
		$assignments = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, territory_id, assignee_type, overseer_name, date_assigned, date_completed, allocation_purpose
				 FROM %i
				 WHERE date_assigned <= %s AND (date_completed IS NULL OR date_completed >= %s)
					AND territory_id IN (SELECT id FROM %i WHERE status = \'active\' AND is_exception = 0)
				 ORDER BY date_assigned, id LIMIT %d',
				Tables::name( 'territory_assignments' ),
				$range['end'],
				$range['start'],
				Tables::name( 'territories' ),
				self::MAX_ASSIGNMENTS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $assignments ) || count( $assignments ) > self::MAX_ASSIGNMENTS ) {
			throw new \RuntimeException( 'Territory assignments could not be read safely.' );
		}
		$by_territory = array();
		foreach ( $assignments as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Territory assignments could not be read safely.' );
			}
			$name = trim( (string) ( $row['overseer_name'] ?? '' ) );
			$by_territory[ (string) $row['territory_id'] ][] = array(
				'id'            => (string) $row['id'],
				'assigneeType'  => (string) $row['assignee_type'],
				'assignedTo'    => '' === $name ? null : $name,
				'dateAssigned'  => (string) $row['date_assigned'],
				'dateCompleted' => null === $row['date_completed'] ? null : (string) $row['date_completed'],
				'campaign'      => 'field_service' !== (string) ( $row['allocation_purpose'] ?? 'field_service' ),
			);
		}
		$out = array();
		foreach ( $territories as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Territories could not be read safely.' );
			}
			$out[] = array(
				'territoryId'       => (string) $row['id'],
				'number'            => (int) $row['number'],
				'locality'          => null === $row['locality'] || '' === trim( (string) $row['locality'] ) ? null : (string) $row['locality'],
				'lastDateCompleted' => null === $row['last_completed'] ? null : (string) $row['last_completed'],
				'assignments'       => $by_territory[ (string) $row['id'] ] ?? array(),
			);
		}
		return array(
			'serviceYear' => $service_year,
			'start'       => $range['start'],
			'end'         => $range['end'],
			'territories' => $out,
		);
	}

	/** Return the configured territory service-year start month. */
	private static function start_month(): int {
		$month = (int) ( Congregation_Profile::values()['territoryServiceYearStartMonth'] ?? 9 );
		return $month >= 1 && $month <= 12 ? $month : 9;
	}

	/**
	 * Require territory management across the congregation.
	 *
	 * @throws Domain_Error When the caller lacks congregation-wide territory access.
	 */
	private static function require_access(): void {
		Security::require_cap( Capabilities::MANAGE_TERRITORIES );
		if ( ! Security::can_all_active_groups( Capabilities::MANAGE_TERRITORIES ) ) {
			throw new Domain_Error( 'The territory assignment record requires access to every active group.', 403, 'congregation_scope_required' );
		}
	}
}
