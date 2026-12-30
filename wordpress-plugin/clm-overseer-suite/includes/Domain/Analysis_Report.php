<?php
/**
 * Congregation Analysis Report (S-10).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Yearly S-10 figures calculated from attendance, field service, publisher
 * records, and territories, with optional per-figure overrides and the
 * secretary's submission details stored per service year.
 *
 * Access follows Congregation Records: roster and field-service management in
 * every active group (Secretary, Coordinator). Only aggregate counts leave
 * this class; no publisher is identified.
 */
final class Analysis_Report {
	/** Numeric S-10 figures in form order. */
	public const FIGURES = array(
		'averageWeekendAttendance',
		'averageMidweekAttendance',
		'activePublishers',
		'inactivePublishers',
		'reactivatedPublishers',
		'deafPublishers',
		'blindPublishers',
		'incarceratedPublishers',
		'totalTerritories',
		'unworkedTerritories',
	);

	private const ASSISTANCE = array( 'na', 'yes', 'no' );

	private const MAX_PARTICIPANTS = 5000;

	/**
	 * Return the calculated, overridden, and effective S-10 for one service year.
	 *
	 * @param int $service_year Service year.
	 * @return array<string,mixed>
	 */
	public static function get( int $service_year ): array {
		self::require_access();
		return self::report( Input::integer( $service_year, 2000, 2200, 'serviceYear' ) );
	}

	/**
	 * Build the report without the access check, for the export builder.
	 *
	 * Exports::authorize_context() verifies congregation scope first.
	 *
	 * @param int $service_year Service year.
	 * @return array<string,mixed>
	 */
	public static function report( int $service_year ): array {
		$computed = self::compute( $service_year );
		$stored   = self::stored( $service_year );
		$values   = array();
		foreach ( self::FIGURES as $figure ) {
			$values[ $figure ] = $stored['overrides'][ $figure ] ?? $computed[ $figure ];
		}
		$profile_name = (string) ( Congregation_Profile::values()['congregationName'] ?? '' );
		return array(
			'serviceYear'        => $service_year,
			'computed'           => $computed,
			'overrides'          => $stored['overrides'],
			'values'             => $values,
			'congregationNumber' => $stored['congregationNumber'],
			'congregationName'   => $stored['congregationName'] ?? ( '' === $profile_name ? null : $profile_name ),
			'acceptAssistance'   => $stored['acceptAssistance'],
			'secretaryName'      => $stored['secretaryName'],
			'dateSubmitted'      => $stored['dateSubmitted'],
			'updatedAt'          => $stored['updatedAt'],
		);
	}

	/**
	 * Save overrides and submission details for one service year.
	 *
	 * @param array<string,mixed> $input Exact S-10 values.
	 * @return array<string,mixed> Updated report.
	 * @throws Domain_Error When a value is invalid.
	 */
	public static function save( array $input ): array {
		global $wpdb;
		self::require_access();
		Security::require_browser_session();
		Input::assert_exact_keys( $input, array( 'serviceYear', 'overrides', 'congregationNumber', 'congregationName', 'acceptAssistance', 'secretaryName', 'dateSubmitted' ), 'analysis report' );
		$service_year = Input::integer( $input['serviceYear'] ?? 0, 2000, 2200, 'serviceYear' );
		$raw          = Input::object( $input['overrides'] ?? array() );
		Input::assert_exact_keys( $raw, self::FIGURES, 'analysis report overrides' );
		$overrides = array();
		foreach ( $raw as $figure => $value ) {
			if ( null === $value || '' === $value ) {
				continue;
			}
			$overrides[ $figure ] = Input::integer( $value, 0, 99999, $figure );
		}
		$assistance = null === ( $input['acceptAssistance'] ?? null ) || '' === ( $input['acceptAssistance'] ?? '' )
			? null
			: Input::enum( $input['acceptAssistance'], self::ASSISTANCE, 'acceptAssistance' );
		$values     = array(
			'service_year'        => $service_year,
			'congregation_number' => self::optional_text( $input['congregationNumber'] ?? null, 32, 'congregationNumber' ),
			'congregation_name'   => self::optional_text( $input['congregationName'] ?? null, 190, 'congregationName' ),
			'overrides'           => wp_json_encode( (object) $overrides, JSON_THROW_ON_ERROR ),
			'accept_assistance'   => $assistance,
			'secretary_name'      => self::optional_text( $input['secretaryName'] ?? null, 190, 'secretaryName' ),
			'date_submitted'      => Input::date( $input['dateSubmitted'] ?? null, 'dateSubmitted', true ),
			'updated_by'          => get_current_user_id() > 0 ? get_current_user_id() : null,
			'updated_at'          => Input::now(),
		);
		$table      = Tables::name( 'analysis_reports' );
		Db::transaction(
			static function () use ( $wpdb, $table, $values, $service_year ): void {
				Db::clear_error();
				$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT service_year FROM %i WHERE service_year = %d FOR UPDATE', $table, $service_year ) );
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The analysis report could not be read safely.' );
				}
				if ( null === $exists ) {
					Db::assert_write( $wpdb->insert( $table, $values + array( 'created_at' => $values['updated_at'] ) ) );
					return;
				}
				Db::assert_write( $wpdb->update( $table, $values, array( 'service_year' => $service_year ) ) );
			}
		);
		Security::require_audit( 'analysis_report.save', 'analysis_report', (string) $service_year, null, 'success', array( 'override_count' => count( $overrides ) ) );
		return self::report( $service_year );
	}

	/**
	 * Calculate every S-10 figure for one service year.
	 *
	 * @param int $service_year Service year.
	 * @return array<string,int|null>
	 */
	public static function compute( int $service_year ): array {
		$attendance = Meeting_Attendance::summary( $service_year );
		$publishers = self::publisher_figures( $service_year );
		return array(
			'averageWeekendAttendance' => self::yearly_average( $attendance, 'weekend' ),
			'averageMidweekAttendance' => self::yearly_average( $attendance, 'midweek' ),
			'activePublishers'         => $publishers['active'],
			'inactivePublishers'       => $publishers['inactive'],
			'reactivatedPublishers'    => $publishers['reactivated'],
			'deafPublishers'           => $publishers['deaf'],
			'blindPublishers'          => $publishers['blind'],
			'incarceratedPublishers'   => $publishers['incarcerated'],
		) + self::territory_figures( $service_year );
	}

	/**
	 * Average the S-88 weekly averages over the months that met.
	 *
	 * A congregation that met all year divides by 12; one formed during the year
	 * divides by the months it was active.
	 *
	 * @param array<string,mixed> $summary S-88 summary.
	 * @param string              $kind    midweek or weekend.
	 */
	private static function yearly_average( array $summary, string $kind ): ?int {
		$averages = array();
		foreach ( $summary['months'] as $month ) {
			if ( null !== $month[ $kind ]['average'] ) {
				$averages[] = (int) $month[ $kind ]['average'];
			}
		}
		return array() === $averages ? null : (int) round( array_sum( $averages ) / count( $averages ) );
	}

	/**
	 * Count active, inactive, reactivated, and special-need publishers.
	 *
	 * Months are indexed from September of the year before the service year
	 * (index 0) so a gap that began before the service year is visible; index
	 * 12 is the service year's first month (September).
	 *
	 * @param int $service_year Service year.
	 * @return array{active:int,inactive:int,reactivated:int,deaf:int,blind:int,incarcerated:int}
	 * @throws \RuntimeException When reports or publishers cannot be read safely.
	 */
	private static function publisher_figures( int $service_year ): array {
		global $wpdb;
		$origin = ( $service_year - 2 ) * 12 + 8; // September of service year - 2, as year*12 + (month-1).
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id, year, month FROM %i WHERE ministry = 1 AND (year * 12 + month - 1) BETWEEN %d AND %d LIMIT 200001',
				Tables::name( 'field_service_reports' ),
				$origin,
				$origin + 23
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 200000 ) {
			throw new \RuntimeException( 'Field-service reports could not be read safely.' );
		}
		$reported = array();
		foreach ( $rows as $row ) {
			$reported[ (string) $row['participant_id'] ][ ( (int) $row['year'] * 12 + (int) $row['month'] - 1 ) - $origin ] = true;
		}
		Db::clear_error();
		$first = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id, MIN(year * 12 + month - 1) first_index FROM %i WHERE ministry = 1 GROUP BY participant_id LIMIT %d',
				Tables::name( 'field_service_reports' ),
				self::MAX_PARTICIPANTS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $first ) || count( $first ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( 'Field-service history could not be read safely.' );
		}
		$first_index = array();
		foreach ( $first as $row ) {
			$first_index[ (string) $row['participant_id'] ] = (int) $row['first_index'] - $origin;
		}
		$leave = self::leave_indexes( $origin );

		$active      = 0;
		$inactive    = 0;
		$reactivated = 0;
		foreach ( $reported as $participant_id => $months ) {
			for ( $i = 18; $i <= 23; $i++ ) {
				if ( isset( $months[ $i ] ) ) {
					++$active;
					break;
				}
			}
		}
		foreach ( $first_index as $participant_id => $earliest ) {
			$months = $reported[ $participant_id ] ?? array();
			$left   = $leave[ $participant_id ] ?? null;
			// Inactive: a report, then six empty months whose sixth falls in the service year.
			for ( $start = 7; $start <= 18; $start++ ) {
				if ( ! isset( $months[ $start - 1 ] ) || ( null !== $left && $left <= $start + 5 ) ) {
					continue;
				}
				$gap = true;
				for ( $i = $start; $i <= $start + 5; $i++ ) {
					if ( isset( $months[ $i ] ) ) {
						$gap = false;
						break;
					}
				}
				if ( $gap ) {
					++$inactive;
					break;
				}
			}
			// Reactivated: a report in the service year after six or more empty months,
			// by someone who had reported before that gap.
			for ( $month = 12; $month <= 23; $month++ ) {
				if ( ! isset( $months[ $month ] ) || $earliest >= $month - 6 ) {
					continue;
				}
				$gap = true;
				for ( $i = $month - 6; $i < $month; $i++ ) {
					if ( isset( $months[ $i ] ) ) {
						$gap = false;
						break;
					}
				}
				if ( $gap ) {
					++$reactivated;
					break;
				}
			}
		}
		return array(
			'active'      => $active,
			'inactive'    => $inactive,
			'reactivated' => $reactivated,
		) + self::special_need_counts();
	}

	/**
	 * Map departed participants to the month index of their last day.
	 *
	 * @param int $origin Month index of window month 0.
	 * @return array<string,int>
	 * @throws \RuntimeException When participants cannot be read safely.
	 */
	private static function leave_indexes( int $origin ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, leave_date FROM %i WHERE leave_date IS NOT NULL LIMIT %d', Tables::name( 'participants' ), self::MAX_PARTICIPANTS + 1 ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( 'Publisher departures could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$date = (string) $row['leave_date'];
			if ( 1 === preg_match( '/^(\d{4})-(\d{2})-\d{2}$/', $date, $match ) ) {
				$out[ (string) $row['id'] ] = ( (int) $match[1] * 12 + (int) $match[2] - 1 ) - $origin;
			}
		}
		return $out;
	}

	/**
	 * Count current publishers recorded as deaf, blind, or incarcerated.
	 *
	 * @return array{deaf:int,blind:int,incarcerated:int}
	 * @throws \RuntimeException When publisher records cannot be read safely.
	 */
	private static function special_need_counts(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, group_id, private_payload_encrypted FROM %i WHERE active = 1 AND (leave_date IS NULL OR leave_date >= %s) AND private_payload_encrypted IS NOT NULL LIMIT %d',
				Tables::name( 'participants' ),
				current_datetime()->format( 'Y-m-d' ),
				self::MAX_PARTICIPANTS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( 'Publisher records could not be read safely.' );
		}
		$counts = array(
			'deaf'         => 0,
			'blind'        => 0,
			'incarcerated' => 0,
		);
		foreach ( $rows as $row ) {
			try {
				$private = Security::decrypt_json( (string) $row['private_payload_encrypted'], 'participant.private', (string) $row['id'], (int) $row['group_id'] );
			} catch ( \RuntimeException | \JsonException ) {
				continue;
			}
			$counts['deaf']         += true === ( $private['isDeaf'] ?? false ) ? 1 : 0;
			$counts['blind']        += true === ( $private['isBlind'] ?? false ) ? 1 : 0;
			$counts['incarcerated'] += true === ( $private['isIncarcerated'] ?? false ) ? 1 : 0;
		}
		return $counts;
	}

	/**
	 * Count active territories and those not worked during the service year.
	 *
	 * A territory counts as worked when any assignment, including a campaign,
	 * was made or completed during the year.
	 *
	 * @param int $service_year Service year.
	 * @return array{totalTerritories:int,unworkedTerritories:int}
	 * @throws \RuntimeException When territories cannot be read safely.
	 */
	private static function territory_figures( int $service_year ): array {
		global $wpdb;
		$start = sprintf( '%04d-09-01', $service_year - 1 );
		$end   = sprintf( '%04d-08-31', $service_year );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) total,
					SUM(CASE WHEN EXISTS (
						SELECT 1 FROM %i a WHERE a.territory_id = t.id
							AND ((a.date_assigned BETWEEN %s AND %s) OR (a.date_completed BETWEEN %s AND %s))
					) THEN 0 ELSE 1 END) unworked
				 FROM %i t WHERE t.status = 'active' AND t.is_exception = 0",
				Tables::name( 'territory_assignments' ),
				$start,
				$end,
				$start,
				$end,
				Tables::name( 'territories' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			throw new \RuntimeException( 'Territories could not be counted safely.' );
		}
		return array(
			'totalTerritories'    => (int) $row['total'],
			'unworkedTerritories' => (int) ( $row['unworked'] ?? 0 ),
		);
	}

	/**
	 * Read the stored overrides and submission details for one service year.
	 *
	 * @param int $service_year Service year.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the stored report cannot be read safely.
	 */
	private static function stored( int $service_year ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE service_year = %d', Tables::name( 'analysis_reports' ), $service_year ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The analysis report could not be read safely.' );
		}
		$overrides = array();
		if ( is_array( $row ) && is_string( $row['overrides'] ?? null ) && '' !== $row['overrides'] ) {
			$decoded = json_decode( $row['overrides'], true );
			if ( ! is_array( $decoded ) ) {
				throw new \RuntimeException( 'The analysis report overrides are invalid.' );
			}
			foreach ( self::FIGURES as $figure ) {
				if ( is_int( $decoded[ $figure ] ?? null ) ) {
					$overrides[ $figure ] = $decoded[ $figure ];
				}
			}
		}
		$text = static fn( string $column ): ?string => is_array( $row ) && is_string( $row[ $column ] ?? null ) && '' !== $row[ $column ] ? (string) $row[ $column ] : null;
		return array(
			'overrides'          => $overrides,
			'congregationNumber' => $text( 'congregation_number' ),
			'congregationName'   => $text( 'congregation_name' ),
			'acceptAssistance'   => $text( 'accept_assistance' ),
			'secretaryName'      => $text( 'secretary_name' ),
			'dateSubmitted'      => $text( 'date_submitted' ),
			'updatedAt'          => $text( 'updated_at' ),
		);
	}

	/**
	 * Validate optional single-line text, returning null when blank.
	 *
	 * @param mixed  $value Candidate value.
	 * @param int    $max   Maximum characters.
	 * @param string $field Field name.
	 */
	private static function optional_text( mixed $value, int $max, string $field ): ?string {
		$text = Input::text( $value ?? '', $max, $field );
		return '' === $text ? null : $text;
	}

	/**
	 * Gate the S-10 like Congregation Records.
	 *
	 * @throws Domain_Error When the caller lacks congregation-wide record access.
	 */
	private static function require_access(): void {
		Security::require_cap( 'clm_manage_group_members' );
		Security::require_cap( 'clm_manage_field_service' );
		if ( ! Security::can_all_active_groups( 'clm_manage_group_members' ) || ! Security::can_all_active_groups( 'clm_manage_field_service' ) ) {
			throw new Domain_Error( 'The analysis report requires access to every active group.', 403, 'congregation_scope_required' );
		}
	}
}
