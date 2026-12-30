<?php
/**
 * Congregation's Publisher Record (S-21) read model and editor.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One publisher's monthly field-service record for a September-August service year.
 *
 * The card is a view over field_service_reports plus the participant's
 * publisher-record details. Saving a card delegates every month to
 * Field_Service::put(), so ownership, membership-date, and audit rules stay in
 * one place. Only accounts that both manage group members and field service
 * for the relevant groups (Secretary, Coordinator) can read or edit cards.
 */
final class Publisher_Records {
	/** Service-year month order as printed on the S-21. */
	public const MONTH_ORDER = array( 9, 10, 11, 12, 1, 2, 3, 4, 5, 6, 7, 8 );

	private const MAX_LIST_ROWS = 2000;

	/**
	 * Return the calendar months of one service year in S-21 order.
	 *
	 * Service year N runs from September of N-1 through August of N.
	 *
	 * @param int $service_year Service year.
	 * @return list<array{month:int,year:int}>
	 */
	public static function service_year_months( int $service_year ): array {
		$out = array();
		foreach ( self::MONTH_ORDER as $month ) {
			$out[] = array(
				'month' => $month,
				'year'  => $month >= 9 ? $service_year - 1 : $service_year,
			);
		}
		return $out;
	}

	/**
	 * Gate the Congregation Records screen: roster and field-service managers only.
	 *
	 * @return true|\WP_Error
	 */
	public static function records_permission(): bool|\WP_Error {
		$members = Access::permission( Capabilities::MANAGE_GROUP_MEMBERS );
		if ( is_wp_error( $members ) ) {
			return $members;
		}
		$service = Access::permission( Capabilities::MANAGE_FIELD_SERVICE );
		return is_wp_error( $service ) ? $service : true;
	}

	/** Return the service year containing the congregation's current date. */
	public static function current_service_year(): int {
		$today = current_datetime();
		$year  = (int) $today->format( 'Y' );
		return (int) $today->format( 'n' ) >= 9 ? $year + 1 : $year;
	}

	/**
	 * List publishers whose card belongs in a service year.
	 *
	 * A publisher appears when their membership overlaps the year or a report
	 * exists for one of its months, within groups the caller can manage.
	 *
	 * @param int      $service_year Service year.
	 * @param int|null $group_id     Optional current-group filter.
	 * @return list<array<string,mixed>>
	 */
	public static function list( int $service_year, ?int $group_id = null ): array {
		$service_year = Input::integer( $service_year, 2000, 2200, 'serviceYear' );
		$groups       = self::managed_groups();
		if ( null !== $group_id ) {
			self::require_group_access( $group_id );
			$groups = array( $group_id );
		}
		// Per-publisher hours are read like Field_Service::list, which needs a browser session.
		Security::require_browser_session();
		if ( array() === $groups ) {
			return array();
		}
		$out = array();
		foreach ( self::list_rows( $service_year, $groups, self::reads_every_group() ) as $row ) {
			$out[] = array(
				'id'                    => (string) $row['id'],
				'groupId'               => (int) $row['group_id'],
				'firstName'             => (string) $row['first_name'],
				'lastName'              => (string) $row['last_name'],
				'active'                => (bool) $row['active'],
				// The inclusive last day (site time), so the console can leave
				// people who have left out of its "Report for someone else" pickers.
				'leaveDate'             => null === ( $row['leave_date'] ?? null ) ? null : (string) $row['leave_date'],
				'isElder'               => (bool) $row['is_elder'],
				'isMinisterialServant'  => (bool) $row['is_ministerial_servant'],
				'isBaptized'            => (bool) $row['is_baptized'],
				'pioneerStatus'         => (string) $row['pioneer_status'],
				'isContinuousAuxiliary' => (bool) $row['is_continuous_auxiliary'],
				'reportedMonths'        => (int) $row['reported_months'],
				'sharedMonths'          => (int) $row['shared_months'],
				'totalHours'            => null === $row['total_hours'] ? 0.0 : (float) $row['total_hours'],
				// Beside the hours, never part of them (since schema 1.0.86).
				'totalCreditHours'      => (float) ( $row['total_credit_hours'] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * Return the IDs of every card in a service year for a congregation-wide export.
	 *
	 * The export path authorizes congregation scope before calling this.
	 *
	 * @param int      $service_year Service year.
	 * @param int|null $group_id     Optional current-group filter, to keep one PDF within the server's memory.
	 * @return list<string>
	 */
	public static function export_participant_ids( int $service_year, ?int $group_id = null ): array {
		$groups = self::managed_groups();
		if ( null !== $group_id ) {
			self::require_group_access( $group_id );
			$groups = array( $group_id );
		}
		if ( array() === $groups ) {
			return array();
		}
		return array_map( static fn( array $row ): string => (string) $row['id'], self::list_rows( $service_year, $groups, true ) );
	}

	/**
	 * Reveal one publisher's S-21 card for the browser editor.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param int    $service_year   Service year.
	 * @return array<string,mixed>
	 */
	public static function card( string $participant_id, int $service_year ): array {
		Security::require_browser_session();
		$card = self::load_card( $participant_id, $service_year );
		Security::require_audit(
			'publisher_record.reveal',
			'participant',
			(string) $card['participant']['id'],
			(int) $card['participant']['groupId'],
			'success',
			array( 'service_year' => $card['serviceYear'] )
		);
		return $card;
	}

	/**
	 * Load one card without auditing, for the browser editor and the export builder.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param int    $service_year   Service year.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the participant is outside scope.
	 * @throws \RuntimeException When stored reports cannot be read safely.
	 */
	public static function load_card( string $participant_id, int $service_year ): array {
		return self::load_cards( array( $participant_id ), $service_year )[0];
	}

	/**
	 * Load multiple cards without auditing in two batched SQL queries.
	 *
	 * Participant existence and group scope are verified in input order before
	 * any field-service reports are queried, and closed-group scope checks are
	 * memoized for the duration of the call.
	 *
	 * @param array<int,string> $participant_ids Participant identifiers, in caller order.
	 * @param int               $service_year    Service year.
	 * @return list<array<string,mixed>>
	 * @throws Domain_Error When any participant is invalid, missing, or outside scope.
	 * @throws \RuntimeException When stored participants or reports cannot be read safely.
	 */
	public static function load_cards( array $participant_ids, int $service_year ): array {
		global $wpdb;
		$service_year = Input::integer( $service_year, 2000, 2200, 'serviceYear' );
		$ordered_ids  = array();
		$unique_ids   = array();
		$seen         = array();
		foreach ( $participant_ids as $participant_id ) {
			$validated     = Input::id( $participant_id, 'participantId' );
			$ordered_ids[] = $validated;
			if ( ! isset( $seen[ $validated ] ) ) {
				$seen[ $validated ] = true;
				$unique_ids[]       = $validated;
			}
		}
		if ( array() === $unique_ids ) {
			return array();
		}

		$in = implode( ',', array_fill( 0, count( $unique_ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in contains counted %s tokens and every value remains a prepare argument.
		$participant_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id IN ({$in})",
				Tables::name( 'participants' ),
				...$unique_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $participant_rows ) ) {
			throw new \RuntimeException( 'The publisher could not be read safely.' );
		}
		$participants_by_id = array();
		foreach ( $participant_rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'], $row['group_id'] ) ) {
				throw new \RuntimeException( 'The publisher could not be read safely.' );
			}
			$participants_by_id[ (string) $row['id'] ] = $row;
		}

		$shaped_by_id = array();
		foreach ( $unique_ids as $participant_id ) {
			if ( ! isset( $participants_by_id[ $participant_id ] ) ) {
				throw new Domain_Error( 'Publisher not found.', 404, 'not_found' );
			}
			$row = $participants_by_id[ $participant_id ];
			self::require_group_access( (int) $row['group_id'] );
			$shaped_by_id[ $participant_id ] = Participants::shape( $row );
		}

		$months            = self::service_year_months( $service_year );
		$active_groups     = null;
		$reads_every_group = null;
		$reports_by_id     = self::batch_report_rows( $unique_ids, $service_year, $active_groups, $reads_every_group );

		$cards_by_id = array();
		foreach ( $unique_ids as $participant_id ) {
			$cards_by_id[ $participant_id ] = self::shape_card(
				$service_year,
				$shaped_by_id[ $participant_id ],
				$months,
				$reports_by_id[ $participant_id ] ?? array()
			);
		}
		$cards = array();
		foreach ( $ordered_ids as $participant_id ) {
			$cards[] = $cards_by_id[ $participant_id ];
		}
		return $cards;
	}

	/**
	 * The service years to send along when a publisher moves: the given one and
	 * the one before it. A year before they joined with no report in it is left
	 * out, as its card would be empty.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param int    $service_year   Service year of the last day.
	 * @return list<int> Earlier year first.
	 * @throws Domain_Error When the publisher is missing or outside scope.
	 * @throws \RuntimeException When it cannot be read safely.
	 */
	public static function transfer_years( string $participant_id, int $service_year ): array {
		global $wpdb;
		$id    = Input::id( $participant_id, 'participantId' );
		$prior = $service_year - 1;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT p.group_id, p.join_date,
					(SELECT COUNT(*) FROM %i r WHERE r.participant_id = p.id AND ((r.year = %d AND r.month >= 9) OR (r.year = %d AND r.month <= 8))) prior_reports
				 FROM %i p WHERE p.id = %s',
				Tables::name( 'field_service_reports' ),
				$prior - 1,
				$prior,
				Tables::name( 'participants' ),
				$id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The publisher could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Publisher not found.', 404, 'not_found' );
		}
		self::require_group_access( (int) $row['group_id'] );
		$joined = (string) ( $row['join_date'] ?? '' );
		if ( '' !== $joined && $joined > sprintf( '%04d-08-31', $prior ) && 0 === (int) $row['prior_reports'] ) {
			return array( $service_year );
		}
		return array( $prior, $service_year );
	}

	/**
	 * Shape one publisher's S-21 card from its participant record and service-year reports.
	 *
	 * @param int                                    $service_year Service year.
	 * @param array<string,mixed>                    $shaped       Shaped participant record.
	 * @param list<array{month:int,year:int}>        $months       Service-year months.
	 * @param array<string,array<string,mixed>|null> $reports      Reports keyed by YYYY-MM (null when restricted).
	 * @return array<string,mixed>
	 */
	private static function shape_card( int $service_year, array $shaped, array $months, array $reports ): array {
		$out    = array();
		$total  = 0.0;
		$credit = 0.0;
		$hidden = 0;
		foreach ( $months as $period ) {
			$key = sprintf( '%04d-%02d', $period['year'], $period['month'] );
			if ( ! array_key_exists( $key, $reports ) || null === $reports[ $key ] ) {
				$restricted = array_key_exists( $key, $reports );
				$hidden    += $restricted ? 1 : 0;
				$out[]      = array(
					'month'            => $period['month'],
					'year'             => $period['year'],
					'reported'         => $restricted,
					'restricted'       => $restricted,
					'editable'         => ! $restricted,
					'groupId'          => null,
					'sharedInMinistry' => false,
					'bibleStudies'     => null,
					'auxiliaryPioneer' => false,
					'hours'            => null,
					'creditHours'      => null,
					'remarks'          => null,
				);
				continue;
			}
			$report   = $reports[ $key ];
			$group_id = (int) $report['group_id'];
			$hours    = null === $report['hours'] ? null : (float) $report['hours'];
			$total   += $hours ?? 0.0;
			$credited = (float) ( $report['credit_hours'] ?? 0 );
			$credit  += $credited;
			$out[]    = array(
				'month'            => $period['month'],
				'year'             => $period['year'],
				'reported'         => true,
				'restricted'       => false,
				'editable'         => self::can_manage_group( $group_id ),
				'groupId'          => $group_id,
				'sharedInMinistry' => (bool) $report['ministry'],
				'bibleStudies'     => (int) $report['bible_studies'],
				'auxiliaryPioneer' => (bool) $report['pioneer_aux'],
				'hours'            => $hours,
				'creditHours'      => $credited > 0 ? $credited : null,
				'remarks'          => self::remarks( $report ),
			);
		}
		return array(
			'serviceYear'      => $service_year,
			'participant'      => array(
				'id'                    => $shaped['id'],
				'groupId'               => $shaped['groupId'],
				'firstName'             => $shaped['firstName'],
				'lastName'              => $shaped['lastName'],
				'gender'                => $shaped['gender'],
				'isElder'               => $shaped['isElder'],
				'isMinisterialServant'  => $shaped['isMinisterialServant'],
				'isBaptized'            => $shaped['isBaptized'],
				'pioneerStatus'         => $shaped['pioneerStatus'],
				'isContinuousAuxiliary' => $shaped['isContinuousAuxiliary'],
				'dateOfBirth'           => $shaped['dateOfBirth'],
				'baptismDate'           => $shaped['baptismDate'],
				'hope'                  => $shaped['hope'],
				'privateFieldsReadable' => $shaped['privateFieldsReadable'],
			),
			'months'           => $out,
			'totalHours'       => round( $total, 2 ),
			'totalCreditHours' => round( $credit, 2 ),
			'restrictedCount'  => $hidden,
		);
	}

	/**
	 * Save changed months of one card atomically.
	 *
	 * A month without `creditHours` (a page from before schema 1.0.86) keeps the
	 * credit hours it holds; see Field_Service::put().
	 *
	 * @param string              $participant_id Participant identifier.
	 * @param array<string,mixed> $input          Exact serviceYear and months values.
	 * @return array<string,mixed> Updated card.
	 * @throws Domain_Error When a month is outside the service year or repeated.
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	public static function save( string $participant_id, array $input ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'serviceYear', 'months' ), 'publisher record' );
		$service_year   = Input::integer( $input['serviceYear'] ?? 0, 2000, 2200, 'serviceYear' );
		$participant_id = Input::id( $participant_id, 'participantId' );
		$months         = Input::array( $input['months'] ?? array(), 12, 'months' );
		Security::require_browser_session();
		Db::clear_error();
		$group_id = $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE id = %s', Tables::name( 'participants' ), $participant_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The publisher could not be read safely.' );
		}
		if ( null === $group_id ) {
			throw new Domain_Error( 'Publisher not found.', 404, 'not_found' );
		}
		self::require_group_access( (int) $group_id );
		$allowed = array();
		foreach ( self::service_year_months( $service_year ) as $period ) {
			$allowed[ sprintf( '%04d-%02d', $period['year'], $period['month'] ) ] = true;
		}
		$seen  = array();
		$items = array();
		foreach ( $months as $raw ) {
			$item = Input::object( $raw );
			Input::assert_exact_keys( $item, array( 'month', 'year', 'sharedInMinistry', 'bibleStudies', 'auxiliaryPioneer', 'hours', 'creditHours', 'remarks', 'clear' ), 'publisher record month' );
			$month = Input::integer( $item['month'] ?? 0, 1, 12, 'month' );
			$year  = Input::integer( $item['year'] ?? 0, 2000, 2200, 'year' );
			$key   = sprintf( '%04d-%02d', $year, $month );
			if ( ! isset( $allowed[ $key ] ) ) {
				throw new Domain_Error( 'A month is outside this service year.', 400, 'month_outside_service_year' );
			}
			if ( isset( $seen[ $key ] ) ) {
				throw new Domain_Error( 'A month appears more than once.', 400, 'duplicate_month' );
			}
			$seen[ $key ] = true;
			$items[]      = array(
				'month'  => $month,
				'year'   => $year,
				'report' => array(
					'participantId' => $participant_id,
					'ministry'      => $item['sharedInMinistry'] ?? false,
					'bibleStudies'  => $item['bibleStudies'] ?? 0,
					'hours'         => $item['hours'] ?? null,
					'pioneerAux'    => $item['auxiliaryPioneer'] ?? false,
					'remarks'       => $item['remarks'] ?? '',
					'clear'         => $item['clear'] ?? false,
				) + ( array_key_exists( 'creditHours', $item ) ? array( 'creditHours' => $item['creditHours'] ) : array() ),
			);
		}
		Db::transaction(
			static function () use ( $items ): void {
				foreach ( $items as $item ) {
					Field_Service::put( $item['month'], $item['year'], array( $item['report'] ) );
				}
			}
		);
		return self::card( $participant_id, $service_year );
	}

	/**
	 * Require roster and field-service management for one group.
	 *
	 * @param int $group_id Group identifier.
	 */
	private static function require_group_access( int $group_id ): void {
		Security::require_group( $group_id, Capabilities::MANAGE_GROUP_MEMBERS );
		Security::require_group( $group_id, Capabilities::MANAGE_FIELD_SERVICE );
	}

	/**
	 * Whether the caller manages roster and field service for one group.
	 *
	 * @param int $group_id Group identifier.
	 */
	private static function can_manage_group( int $group_id ): bool {
		return Security::can_group( $group_id, Capabilities::MANAGE_GROUP_MEMBERS )
			&& Security::can_group( $group_id, Capabilities::MANAGE_FIELD_SERVICE );
	}

	/**
	 * Whether the caller may read a report recorded under one group.
	 *
	 * A publisher's history can include months recorded under a group that has
	 * since been closed or merged. No group overseer holds that history any
	 * more, so congregation-wide record keepers (Secretary, Coordinator) read
	 * it; Field_Service still refuses to change it.
	 *
	 * @param int            $group_id          Report owner group.
	 * @param list<int>|null $active_groups     Active groups, loaded on first use.
	 * @param bool|null      $reads_every_group Whether the caller reads every active group, loaded on first use.
	 */
	private static function can_read_report_group( int $group_id, ?array &$active_groups, ?bool &$reads_every_group ): bool {
		if ( self::can_manage_group( $group_id ) ) {
			return true;
		}
		$active_groups ??= Access::verified_active_group_ids();
		if ( in_array( $group_id, $active_groups, true ) ) {
			return false;
		}
		$reads_every_group ??= self::reads_every_group();
		return $reads_every_group;
	}

	/** Whether the caller manages roster and field service in every active group. */
	private static function reads_every_group(): bool {
		return Security::can_all_active_groups( Capabilities::MANAGE_GROUP_MEMBERS )
			&& Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE );
	}

	/**
	 * Return the caller's groups where both record capabilities apply.
	 *
	 * @return list<int>
	 */
	private static function managed_groups(): array {
		Security::require_cap( Capabilities::MANAGE_GROUP_MEMBERS );
		Security::require_cap( Capabilities::MANAGE_FIELD_SERVICE );
		return array_values(
			array_filter(
				Security::current_user_groups(),
				static fn( int $group_id ): bool => Security::can_group( $group_id, Capabilities::MANAGE_GROUP_MEMBERS )
					&& Security::can_group( $group_id, Capabilities::MANAGE_FIELD_SERVICE )
			)
		);
	}

	/**
	 * Read the bounded publisher list for one service year.
	 *
	 * @param int            $service_year Service year.
	 * @param array<int,int> $groups       Authorized groups.
	 * @param bool           $every_group  Whether the caller reads every active group. Others count only
	 *                                     reports recorded under their own groups, matching the card.
	 * @return list<array<string,mixed>>
	 * @throws Domain_Error When the result exceeds its bound.
	 * @throws \RuntimeException When the list cannot be read safely.
	 */
	private static function list_rows( int $service_year, array $groups, bool $every_group ): array {
		global $wpdb;
		$start = sprintf( '%04d-09-01', $service_year - 1 );
		$end   = sprintf( '%04d-08-31', $service_year );
		$in    = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		// Months recorded under a group the caller cannot read are hidden on the
		// card, so they must not feed the list's counts and hours either.
		$join_scope = $every_group ? '' : "AND r.group_id IN ({$in})";
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in contains counted %d tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id, p.group_id, p.first_name, p.last_name, p.active, p.is_elder, p.is_ministerial_servant,
					p.is_baptized, p.pioneer_status, p.is_continuous_auxiliary, p.join_date, p.leave_date,
					COUNT(r.id) reported_months, COALESCE(SUM(r.ministry), 0) shared_months, SUM(r.hours) total_hours, SUM(r.credit_hours) total_credit_hours
				 FROM %i p
				 LEFT JOIN %i r ON r.participant_id = p.id
					AND ((r.year = %d AND r.month >= 9) OR (r.year = %d AND r.month <= 8)) {$join_scope}
				 WHERE p.group_id IN ({$in})
				 GROUP BY p.id, p.group_id, p.first_name, p.last_name, p.active, p.is_elder, p.is_ministerial_servant,
					p.is_baptized, p.pioneer_status, p.is_continuous_auxiliary, p.join_date, p.leave_date
				 HAVING COUNT(r.id) > 0
					OR ( p.active = 1 AND (p.join_date IS NULL OR p.join_date <= %s) AND (p.leave_date IS NULL OR p.leave_date >= %s) )
				 ORDER BY p.last_name, p.first_name, p.id LIMIT %d",
				Tables::name( 'participants' ),
				Tables::name( 'field_service_reports' ),
				$service_year - 1,
				$service_year,
				...array_merge( $every_group ? array() : $groups, $groups, array( $end, $start, self::MAX_LIST_ROWS + 1 ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Publisher records could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_LIST_ROWS ) {
			throw new Domain_Error( 'There are too many publisher records to display safely.', 413, 'too_many_publisher_records' );
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'], $row['group_id'] ) ) {
				throw new \RuntimeException( 'Publisher records could not be read safely.' );
			}
		}
		return $rows;
	}

	/**
	 * Read reports for a batch of publishers in one service year, grouped by participant ID and YYYY-MM.
	 *
	 * Reports keep their historical group. A report the caller may not read is
	 * returned as null, so the card shows the month as recorded without
	 * revealing another group's figures.
	 *
	 * @param array<int,string> $participant_ids   Deduplicated participant identifiers.
	 * @param int               $service_year      Service year.
	 * @param list<int>|null    $active_groups     Active groups, memoized per call.
	 * @param bool|null         $reads_every_group Whether the caller reads every active group, memoized per call.
	 * @return array<string,array<string,array<string,mixed>|null>>
	 * @throws \RuntimeException When reports cannot be read safely.
	 */
	private static function batch_report_rows( array $participant_ids, int $service_year, ?array &$active_groups, ?bool &$reads_every_group ): array {
		global $wpdb;
		$max_rows = count( $participant_ids ) * 12;
		$in       = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in contains counted %s tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE participant_id IN ({$in}) AND ((year = %d AND month >= 9) OR (year = %d AND month <= 8)) LIMIT %d",
				Tables::name( 'field_service_reports' ),
				...array_merge(
					$participant_ids,
					array(
						$service_year - 1,
						$service_year,
						$max_rows + 1,
					)
				)
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > $max_rows ) {
			throw new \RuntimeException( 'Publisher reports could not be read safely.' );
		}
		$grouped = array();
		$counts  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['participant_id'], $row['year'], $row['month'], $row['group_id'] ) ) {
				throw new \RuntimeException( 'Publisher reports could not be read safely.' );
			}
			$pid            = (string) $row['participant_id'];
			$counts[ $pid ] = ( $counts[ $pid ] ?? 0 ) + 1;
			if ( $counts[ $pid ] > 12 ) {
				throw new \RuntimeException( 'Publisher reports could not be read safely.' );
			}
			// A month recorded under a group the caller cannot read stays on
			// the card as a hidden placeholder instead of blocking the whole card.
			$key                     = sprintf( '%04d-%02d', (int) $row['year'], (int) $row['month'] );
			$grouped[ $pid ][ $key ] = self::can_read_report_group( (int) $row['group_id'], $active_groups, $reads_every_group ) ? $row : null;
		}
		return $grouped;
	}

	/**
	 * Decrypt one report's remarks.
	 *
	 * @param array<string,mixed> $row Report row.
	 * @throws \RuntimeException When the encrypted remarks are malformed.
	 */
	private static function remarks( array $row ): ?string {
		$private = ! empty( $row['private_payload_encrypted'] )
			? Security::decrypt_json( (string) $row['private_payload_encrypted'], 'field_service.private', (string) $row['id'], (int) $row['group_id'] )
			: array( 'remarks' => (string) ( $row['remarks'] ?? '' ) );
		if ( ! is_string( $private['remarks'] ?? null ) ) {
			throw new \RuntimeException( 'Field-service report private data is invalid.' );
		}
		return '' === $private['remarks'] ? null : $private['remarks'];
	}
}
