<?php
/**
 * Group-scoped monthly field-service reports.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Abuse_Control_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/** Manages encrypted monthly field-service reports within overseer scope. */
final class Field_Service {
	private const MAX_LIST_ROWS = 5000;

	/** Most credit hours one month's report can hold: every hour of a month, as for the hours of a report sent from an app. */
	public const MAX_CREDIT_HOURS = 744;

	/**
	 * Whose report has a box for credit hours: regular pioneers, special
	 * pioneers and field missionaries (participants.pioneer_status). An
	 * auxiliary pioneer reports hours but no credit, as in Pioneer hours.
	 */
	public const CREDIT_PIONEER_STATUSES = array( 'regular', 'special', 'field_missionary' );

	/**
	 * The group leader's connected device while as_device_leader() runs, or null.
	 *
	 * @var array{deviceId:string,participantId:string,roles:array<int,string>}|null
	 */
	private static ?array $device_leader = null;

	/**
	 * Run field-service work for a publisher's phone or web app that Mobile
	 * has verified as a group overseer's or assistant's device.
	 *
	 * A publisher's device has no WordPress account, so the capability and
	 * group-scope checks would refuse it. While the callback runs, list(),
	 * put() and the printable sheets (through scope_groups()) use exactly the
	 * given groups instead of the WordPress account's, and:
	 * - groupId, and every report written, must be in one of those groups
	 *   (403 group_leader_outside_group); a publisher who does not exist or
	 *   has no valid group is refused the same way, so the answer tells him
	 *   nothing about anyone outside his groups;
	 * - put() fills in reports only for last month or this month in the site's
	 *   time zone, the months a publisher's own app may send (409
	 *   report_month_closed for any other month, before anything is read);
	 * - put() only fills in a report for a publisher with none saved for the
	 *   month; it never changes or clears a saved one (409
	 *   report_already_sent), except that an item matching a saved report
	 *   exactly is skipped as before;
	 * - a report he fills in meets the rules of a report sent from an app
	 *   (PUT /reports): ministry ticked when anything is reported, hours only
	 *   from a pioneer or an auxiliary pioneer, at most 744 hours;
	 * - a report he fills in carries no remarks (400 remarks_not_allowed):
	 *   anything for the secretary he tells the secretary directly;
	 * - a report filled in is recorded as sent by the leader
	 *   (submitted_by_participant_id), and the group's other leader is told,
	 *   in words that name him unless it is his own report or one he may send
	 *   from his own app (Report_Delegates), which reads as an ordinary report sent;
	 * - list() shows the remarks on his own row, and on the rows of the people
	 *   he may report for from his own app, by GET /reports' rule: only for a
	 *   report sent from an app, never notes the secretary recorded;
	 * - every audit event carries the device ID and the leader's role, because
	 *   the audit actor is empty for a device without a WordPress account.
	 * Every other integrity check stays. The flag is cleared when the callback
	 * returns or throws.
	 *
	 * Only Mobile calls this, after reading the device's led groups live and,
	 * for writes, again under the access-provisioning lock.
	 *
	 * @template T
	 * @param string            $device_id      Verified device identifier.
	 * @param string            $participant_id The device's publisher (the leader).
	 * @param array<int,string> $roles          Led group ID => overseer or assistant.
	 * @param callable(): T     $callback       Field-service work.
	 * @return T
	 * @throws \InvalidArgumentException When the device, the leader or the groups are missing.
	 */
	public static function as_device_leader( string $device_id, string $participant_id, array $roles, callable $callback ): mixed {
		if ( '' === $device_id || '' === $participant_id || array() === $roles ) {
			throw new \InvalidArgumentException( 'A group leader device is required.' );
		}
		$clean = array();
		foreach ( $roles as $group_id => $role ) {
			if ( (int) $group_id < 1 || ! in_array( $role, array( 'overseer', 'assistant' ), true ) ) {
				throw new \InvalidArgumentException( 'A group leader device is required.' );
			}
			$clean[ (int) $group_id ] = $role;
		}
		ksort( $clean, SORT_NUMERIC );
		$previous            = self::$device_leader;
		self::$device_leader = array(
			'deviceId'      => $device_id,
			'participantId' => $participant_id,
			'roles'         => $clean,
		);
		try {
			return $callback();
		} finally {
			self::$device_leader = $previous;
		}
	}

	/**
	 * Whether a publisher with this pioneer status reports credit hours.
	 *
	 * @param mixed $pioneer_status Stored participants.pioneer_status.
	 */
	public static function reports_credit( mixed $pioneer_status ): bool {
		return in_array( $pioneer_status, self::CREDIT_PIONEER_STATUSES, true );
	}

	/**
	 * The groups this request may read reports for: the leader's groups while
	 * as_device_leader() runs, otherwise the WordPress account's groups.
	 *
	 * @return list<int> Group identifiers.
	 */
	public static function scope_groups(): array {
		if ( null !== self::$device_leader ) {
			return array_keys( self::$device_leader['roles'] );
		}
		return Security::current_user_groups();
	}

	/**
	 * Require a group the current caller may report on.
	 *
	 * @param int $group_id Group identifier.
	 * @throws Domain_Error When the group is outside the leader's groups or the account's scope.
	 */
	private static function require_report_group( int $group_id ): void {
		if ( null === self::$device_leader ) {
			Security::require_group( $group_id, 'clm_manage_field_service' );
			return;
		}
		if ( ! isset( self::$device_leader['roles'][ $group_id ] ) ) {
			throw self::outside_led_groups();
		}
	}

	/** The refusal a leader gets for anything outside the groups he leads. */
	private static function outside_led_groups(): Domain_Error {
		return new Domain_Error( 'You can only see and fill in reports for a group you lead.', 403, 'group_leader_outside_group' );
	}

	/**
	 * Audit metadata naming the leader's device and role, or nothing for an account.
	 *
	 * @param array<int,int> $group_ids Groups the event covers.
	 * @return array<string,mixed>
	 */
	private static function leader_audit_metadata( array $group_ids ): array {
		if ( null === self::$device_leader ) {
			return array();
		}
		$roles = array();
		foreach ( $group_ids as $group_id ) {
			if ( isset( self::$device_leader['roles'][ $group_id ] ) ) {
				$roles[] = self::$device_leader['roles'][ $group_id ];
			}
		}
		$roles = array_values( array_unique( $roles ) );
		return array(
			'deviceId'   => self::$device_leader['deviceId'],
			// One role in practice (a leader leads his own group); "overseer/assistant" if he ever leads two groups in different roles.
			'leaderRole' => implode( '/', $roles ),
		);
	}

	/**
	 * List reports and eligible participants for a month.
	 *
	 * @param int      $month    Calendar month.
	 * @param int      $year     Calendar year.
	 * @param int|null $group_id Optional group filter.
	 * @param bool     $mobile   Whether the caller is a signed-device request.
	 *                           Signed devices prove key possession with a
	 *                           per-request capability recheck, so they carry
	 *                           no browser cookie session. Group scope,
	 *                           capability, and audit checks still apply.
	 * @param int|null $max_rows         A lower row bound than the default; a larger result is refused
	 *                                   before any report is decrypted or audited.
	 * @param bool     $appointments     Whether to add isElder and isMinisterialServant to each row.
	 * @param bool     $include_inactive Whether to include inactive non-departed publishers without a saved report
	 *                                   and list every inactive publisher after the active ones; otherwise
	 *                                   rows stay in surname order.
	 * @return list<array<string,mixed>> Report projections.
	 * @throws Domain_Error When the authorized result exceeds its safety bound.
	 * @throws \RuntimeException When the authoritative report query fails.
	 */
	public static function list( int $month, int $year, ?int $group_id = null, bool $mobile = false, ?int $max_rows = null, bool $appointments = false, bool $include_inactive = true ): array {
		global $wpdb;
		$month = Input::integer( $month, 1, 12, 'month' );
		$year  = Input::integer( $year, 2000, 2200, 'year' );

		[ $month_start, $month_end ] = self::month_bounds( $month, $year );
		if ( ! $mobile ) {
			Security::require_browser_session();
		}
		$groups = self::scope_groups();
		if ( null !== $group_id ) {
			self::require_report_group( $group_id );
			$groups = array( $group_id );
		}
		if ( array() === $groups ) {
			return array();
		}
		foreach ( $groups as $id ) {
			self::require_report_group( $id );
		}
		$reports        = Tables::name( 'field_service_reports' );
		$participants   = Tables::name( 'participants' );
		$where          = self::month_rows_where( implode( ',', array_fill( 0, count( $groups ), '%d' ) ), $include_inactive );
		$inactive_first = $include_inactive ? 'p.active DESC, ' : ''; // Printed sheets keep plain surname order.
		$row_limit      = null === $max_rows ? self::MAX_LIST_ROWS : max( 1, min( self::MAX_LIST_ROWS, $max_rows ) );
		$args           = array_merge( array( $participants, $reports, $month, $year ), $groups, $groups, array( $month_end, $month_start, $row_limit + 1 ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $where and $inactive_first are hardcoded SQL fragments, $where with %d tokens for the groups, and values remain prepare arguments.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, p.id participant_id,
				 CASE WHEN r.id IS NULL THEN p.group_id ELSE r.group_id END group_id,
				 r.month, r.year, r.ministry,
				 r.bible_studies, r.hours, r.credit_hours, r.pioneer_aux, r.remarks,
				 r.private_payload_encrypted, r.submitted_by_participant_id, r.created_at, r.updated_at,
				 p.first_name, p.last_name, p.pioneer_status, p.active AS participant_active, p.is_elder, p.is_ministerial_servant
				 FROM %i p
				 LEFT JOIN %i r ON r.participant_id = p.id AND r.month = %d AND r.year = %d
				 WHERE {$where}
			 ORDER BY {$inactive_first}p.last_name, p.first_name, p.id LIMIT %d",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Field-service reports could not be loaded safely.' );
		}
		if ( count( $rows ) > $row_limit ) {
			throw new Domain_Error( 'There are too many field-service rows to display safely.', 413, 'too_many_field_service_rows' );
		}
		$required = array( 'id', 'participant_id', 'group_id', 'month', 'year', 'ministry', 'bible_studies', 'hours', 'pioneer_aux', 'remarks', 'private_payload_encrypted', 'created_at', 'updated_at', 'first_name', 'last_name' );
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || array_diff( $required, array_keys( $row ) ) ) {
				throw new \RuntimeException( 'Field-service reports could not be loaded safely.' );
			}
			$owner_group_id = self::is_valid_stored_integer( $row['group_id'], 1, 65535 ) ? (int) $row['group_id'] : 0;
			if (
				$owner_group_id <= 0
				|| ! in_array( $owner_group_id, $groups, true )
				|| ! self::is_valid_stored_id( $row['participant_id'] )
				|| ! is_string( $row['first_name'] )
				|| ! is_string( $row['last_name'] )
			) {
				throw new \RuntimeException( 'Field-service reports could not be loaded safely.' );
			}
			if ( ! self::has_valid_report_storage_shape( $row, $month, $year ) ) {
				throw new \RuntimeException( 'Field-service reports could not be loaded safely.' );
			}
			if ( array_key_exists( 'participant_active', $row ) && ! self::is_valid_stored_integer( $row['participant_active'], 0, 1 ) ) {
				throw new \RuntimeException( 'Field-service reports could not be loaded safely.' );
			}
		}
		// On a leader's device his own rows, and those of the people he may report
		// for from his own app, follow GET /reports' remarks rule (reports_for()).
		$own_ids = null === self::$device_leader ? array() : Self_Reports::reporting_ids( self::$device_leader['participantId'] );
		$out     = array_map(
			static function ( array $row ) use ( $month, $year, $appointments, $own_ids ): array {
				$shaped = self::shape( $row, $month, $year, $appointments );
				if ( in_array( (string) $row['participant_id'], $own_ids, true ) && null === ( $row['submitted_by_participant_id'] ?? null ) ) {
					$shaped['remarks'] = null;
				}
				return $shaped;
			},
			$rows
		);
		// A month an approved auxiliary pioneer application covers (since
		// plugin 0.1.240): the row says so, so the screens where staff enter the
		// report can tick "Auxiliary pioneer" for it. Left out everywhere else,
		// and when it cannot be read: the list must still load.
		try {
			$approved = array() === $out ? array() : Auxiliary_Pioneer::approved_for_month( $month, $year );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'field_service', 'auxiliary_pioneer_unreadable' );
			$approved = array();
		}
		foreach ( $out as $index => $shaped ) {
			if ( isset( $approved[ (string) $shaped['participantId'] ] ) ) {
				$out[ $index ]['auxiliaryApproved'] = true;
			}
		}
		Security::require_audit(
			'field_service.list_sensitive',
			'field_service_collection',
			hash( 'sha256', sprintf( '%04d-%02d', $year, $month ) . '|' . implode( '|', $groups ) ),
			null,
			'success',
			array(
				'groups' => $groups,
				'count'  => count( $out ),
			) + self::leader_audit_metadata( $groups )
		);
		return $out;
	}

	/**
	 * How many of a month's reports are in, without reading a report.
	 *
	 * For an administrator's phone or web app (GET /overview/admin), which
	 * proves itself per request and has no browser session. The same groups and
	 * the same people as list(), but active publishers only, because the "x of
	 * y" on the Field service screens leaves the others out. Nothing personal is
	 * read, decrypted or answered, so there is no audit record.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array{received:int,expected:int} Active publishers with a saved report, and all of them.
	 * @throws \RuntimeException When the reports cannot be counted safely.
	 */
	public static function month_progress( int $month, int $year ): array {
		global $wpdb;
		$month = Input::integer( $month, 1, 12, 'month' );
		$year  = Input::integer( $year, 2000, 2200, 'year' );

		[ $month_start, $month_end ] = self::month_bounds( $month, $year );
		$groups                      = self::scope_groups();
		if ( array() === $groups ) {
			return array(
				'received' => 0,
				'expected' => 0,
			);
		}
		foreach ( $groups as $id ) {
			self::require_report_group( $id );
		}
		$where = self::month_rows_where( implode( ',', array_fill( 0, count( $groups ), '%d' ) ), false );
		$args  = array_merge( array( Tables::name( 'participants' ), Tables::name( 'field_service_reports' ), $month, $year ), $groups, $groups, array( $month_end, $month_start ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $where is a hardcoded SQL fragment with %d tokens for the groups, and values remain prepare arguments.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(r.id) received, COUNT(*) expected
				 FROM %i p
				 LEFT JOIN %i r ON r.participant_id = p.id AND r.month = %d AND r.year = %d
				 WHERE p.active = 1 AND {$where}",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $row ) || ! is_numeric( $row['received'] ?? null ) || ! is_numeric( $row['expected'] ?? null ) ) {
			throw new \RuntimeException( 'Field-service reports could not be counted safely.' );
		}
		return array(
			'received' => (int) $row['received'],
			'expected' => (int) $row['expected'],
		);
	}

	/**
	 * Whose rows a month has: everyone with a report saved in one of the
	 * groups, and the groups' own publishers without one who belonged to the
	 * congregation that month.
	 *
	 * The values follow in this order: the groups, the groups again, the last
	 * day of the month, the first day of the month.
	 *
	 * @param string $in               One %d token per group.
	 * @param bool   $include_inactive Whether inactive non-departed publishers without a report belong too.
	 */
	private static function month_rows_where( string $in, bool $include_inactive ): string {
		$blank_eligibility = $include_inactive ? '(p.active = 1 OR p.leave_date IS NULL)' : 'p.active = 1';
		return "(
			   (r.id IS NOT NULL AND r.group_id IN ({$in}))
			   OR (
			     r.id IS NULL AND {$blank_eligibility} AND p.group_id IN ({$in})
			     AND (p.join_date IS NULL OR p.join_date <= %s)
			     AND (p.leave_date IS NULL OR p.leave_date >= %s)
			   )
			 )";
	}

	/**
	 * Save or clear a bounded batch of monthly reports.
	 *
	 * `creditHours` is optional (since schema 1.0.86). An item that leaves the
	 * key out, as every app and page from before it does, keeps the credit
	 * hours the report holds; only a sent value, null, "" and 0 included,
	 * changes them. For the same reason a clear without the key is refused
	 * (409 report_has_credit) when the report holds credit hours, so that
	 * nobody deletes hours their page does not show.
	 *
	 * `expectedUpdatedAt` is optional too: the `updatedAt` the row was shown with,
	 * null when it showed no report. If one of the reports was sent, changed or
	 * cleared since, nothing is saved (409 report_changed, with the
	 * `participantIds`), so a page left open never replaces a report it has not
	 * shown. An item without the key saves over whatever is there, as before.
	 *
	 * @param int              $month   Calendar month.
	 * @param int              $year    Calendar year.
	 * @param array<int,mixed> $reports Report payloads.
	 * @param bool             $mobile  Whether the caller is a signed-device request.
	 * @return array{saved:int,cleared:int} Batch result.
	 * @throws Domain_Error When a group leader's month is not last month or this month (409 report_month_closed), a report changed since it was read (409 report_changed), or an item is refused.
	 */
	public static function put( int $month, int $year, array $reports, bool $mobile = false ): array {
		global $wpdb;
		$month = Input::integer( $month, 1, 12, 'month' );
		$year  = Input::integer( $year, 2000, 2200, 'year' );

		[ $month_start, $month_end ] = self::month_bounds( $month, $year );
		if ( ! $mobile ) {
			Security::require_browser_session();
		}
		if ( null !== self::$device_leader && ! Self_Reports::is_open_period( $month, $year ) ) {
			// A leader fills in only the months a publisher's own app may send,
			// before anything is read or written; older months stay with the secretary.
			throw new Domain_Error( 'Missing reports can be filled in only for last month or this month. Ask the secretary to change an older month.', 409, 'report_month_closed' );
		}
		$reports        = Input::array( $reports, 250, 'reports' );
		$table          = Tables::name( 'field_service_reports' );
		$participants   = Tables::name( 'participants' );
		$saved          = 0;
		$cleared        = 0;
		$touched_groups = array();
		$leader         = self::$device_leader;
		$filled_in      = array();
		// The people he may already report for from his own app: his fill-in for
		// one of them is an ordinary report sent, and the alert says so.
		$own_ids = null === $leader ? array() : Self_Reports::reporting_ids( $leader['participantId'] );

		Db::transaction(
			static function () use ( $wpdb, $month, $year, $month_start, $month_end, $reports, $table, $participants, $leader, $own_ids, &$saved, &$cleared, &$touched_groups, &$filled_in ): void {
				$parsed_items    = array();
				$participant_ids = array();
				foreach ( $reports as $raw ) {
					$item = Input::object( $raw );
					Input::assert_exact_keys( $item, array( 'participantId', 'groupId', 'ministry', 'bibleStudies', 'hours', 'creditHours', 'pioneerAux', 'remarks', 'clear', 'expectedUpdatedAt' ), 'report' );
					$clear                              = self::clear_requested( $item );
					$participant_id                     = Input::id( $item['participantId'] ?? '', 'participantId' );
					$parsed_items[]                     = array(
						'item'           => $item,
						'clear'          => $clear,
						'participant_id' => $participant_id,
					);
					$participant_ids[ $participant_id ] = true;
				}

				$participants_by_id  = array();
				$reports_by_id       = array();
				$original_report_ids = array();
				if ( array() !== $participant_ids ) {
					$sorted_ids = array_keys( $participant_ids );
					sort( $sorted_ids, SORT_STRING );
					$placeholders = implode( ',', array_fill( 0, count( $sorted_ids ), '%s' ) );

					Db::clear_error();
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains one %s per participant ID.
					$participant_rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT id, group_id, active, join_date, leave_date, pioneer_status FROM %i WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE",
							$participants,
							...$sorted_ids
						),
						ARRAY_A
					);
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
					if ( Db::has_error() || ! is_array( $participant_rows ) ) {
						throw new \RuntimeException( 'The field-service participant could not be read safely.' );
					}
					foreach ( $participant_rows as $row ) {
						if ( ! is_array( $row ) || ! isset( $row['id'] ) ) {
							throw new \RuntimeException( 'The field-service participant could not be read safely.' );
						}
						$participants_by_id[ (string) $row['id'] ] = $row;
					}

					Db::clear_error();
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains one %s per participant ID.
					$existing_rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT * FROM %i WHERE participant_id IN ({$placeholders}) AND month = %d AND year = %d ORDER BY participant_id ASC FOR UPDATE",
							$table,
							...array_merge( $sorted_ids, array( $month, $year ) )
						),
						ARRAY_A
					);
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
					if ( Db::has_error() || ! is_array( $existing_rows ) ) {
						throw new \RuntimeException( 'The existing field-service report could not be read safely.' );
					}
					foreach ( $existing_rows as $row ) {
						// The id columns are byte-exact (ascii_bin), so every row read carries a
						// publisher id spelt exactly as asked for. One that does not (a column
						// whose collation was changed by hand, say) is refused: the maps below
						// are exact, and it must never be mistaken for a missing report.
						if ( ! is_array( $row ) || ! isset( $row['participant_id'], $row['id'] ) || ! isset( $participant_ids[ (string) $row['participant_id'] ] ) ) {
							throw new \RuntimeException( 'The existing field-service report could not be read safely.' );
						}
						$reports_by_id[ (string) $row['participant_id'] ] = $row;
						$original_report_ids[ (string) $row['id'] ]       = true;
					}
				}

				$delete_ids             = array();
				$upserts_by_participant = array();
				$audit_events           = array();
				$read_reports           = $reports_by_id;
				$changed_since_read     = array();
				$period_label           = sprintf( '%04d-%02d', $year, $month );

				foreach ( $parsed_items as $parsed ) {
					$item           = $parsed['item'];
					$clear          = $parsed['clear'];
					$participant_id = $parsed['participant_id'];
					$participant    = $participants_by_id[ $participant_id ] ?? null;
					if ( null === $participant ) {
						if ( null !== $leader ) {
							// A leader learns nothing about a publisher outside his groups, not even whether one exists.
							throw self::outside_led_groups();
						}
						throw new Domain_Error( 'Participant not found or inactive.', 404, 'participant_not_found' );
					}
					$existing = $reports_by_id[ $participant_id ] ?? null;
					if ( null !== $leader ) {
						// A leader learns nothing about a publisher outside his groups: one
						// with no valid group is outside them too, so it is refused alike
						// before any other check can tell it apart.
						try {
							$leader_group = self::report_owner_group_id( $participant, $existing );
						} catch ( \RuntimeException ) {
							throw self::outside_led_groups();
						}
						self::require_report_group( $leader_group );
					}
					self::assert_report_write_allowed( $participant, $existing, $month_start, $month_end );
					$group_id = self::report_owner_group_id( $participant, $existing );
					self::require_report_group( $group_id );
					$touched_groups[ $group_id ] = true;
					if ( isset( $item['groupId'] ) && (int) $item['groupId'] !== $group_id ) {
						throw new Domain_Error( 'A report group cannot be changed.', 409, 'immutable_group' );
					}
					if ( null !== $leader && $clear ) {
						// A leader never clears a report; with none saved there is nothing to do.
						if ( $existing ) {
							throw new Domain_Error( 'This publisher\'s report for that month is already saved. Ask the secretary to change it.', 409, 'report_already_sent' );
						}
						continue;
					}
					$is_stale = self::changed_since_read( $item, $read_reports[ $participant_id ] ?? null );
					if ( $clear ) {
						if ( $existing && $is_stale ) {
							$changed_since_read[] = $participant_id;
							continue;
						}
						if ( $existing ) {
							if ( ! array_key_exists( 'creditHours', $item ) && (float) ( $existing['credit_hours'] ?? 0 ) > 0 ) {
								throw new Domain_Error( 'A report you are clearing also holds credit hours, which this page does not show. Load the page again or update the app, then clear it again.', 409, 'report_has_credit' );
							}
							$existing_id = (string) $existing['id'];
							if ( isset( $original_report_ids[ $existing_id ] ) ) {
								$delete_ids[ $existing_id ] = true;
							}
							unset( $upserts_by_participant[ $participant_id ], $reports_by_id[ $participant_id ] );
							++$cleared;
							$audit_events[] = array(
								'action'      => 'field_service.delete',
								'object_type' => 'field_service_report',
								'object_id'   => $existing_id,
								'group_id'    => $group_id,
								'outcome'     => 'success',
								'metadata'    => array(),
							);
						}
						continue;
					}
					$id      = $existing ? (string) $existing['id'] : Input::uuid();
					$remarks = Input::textarea( $item['remarks'] ?? '', 1000, 'remarks' );
					$report  = array(
						'ministry'      => (int) Input::boolean( $item['ministry'] ?? false, 'ministry' ),
						'bible_studies' => Input::integer( $item['bibleStudies'] ?? 0, 0, 999, 'bibleStudies' ),
						'hours'         => null === ( $item['hours'] ?? null ) || '' === ( $item['hours'] ?? '' ) ? null : Input::decimal( $item['hours'], 0, 999999.99, 2, 'hours' ),
						'pioneer_aux'   => (int) Input::boolean( $item['pioneerAux'] ?? false, 'pioneerAux' ),
						'credit_hours'  => array_key_exists( 'creditHours', $item ) ? self::credit_hours_value( $item['creditHours'] ) : self::stored_credit_hours( $existing ),
					);
					// A row that already holds these values is left alone: saving it would only take it
					// over from the publisher's app and change its time and audit trail. A page that
					// sends every row (the iPhone/iPad web app before 0.1.186) must not do that.
					if ( is_array( $existing ) && self::stored_report_matches( $existing, $report, $remarks ) ) {
						continue;
					}
					if ( null !== $leader && $existing ) {
						// A leader only fills in a missing report; a saved one stays with the secretary.
						throw new Domain_Error( 'This publisher\'s report for that month is already saved. Ask the secretary to change it.', 409, 'report_already_sent' );
					}
					if ( $is_stale ) {
						$changed_since_read[] = $participant_id;
						continue;
					}
					if ( null !== $leader ) {
						if ( '' !== $remarks ) {
							// Comments go to the secretary directly, never through a fill-in.
							throw new Domain_Error( 'Comments can\'t be added to a report you fill in. Tell the secretary directly.', 400, 'remarks_not_allowed' );
						}
						// His fill-in is a report sent from an app, so it meets the rules
						// PUT /reports applies to every other report sent from one.
						$report['hours'] = self::app_report_hours( $item['hours'] ?? null );
						self::assert_app_report_ministry( (bool) $report['ministry'], $report['bible_studies'], (bool) $report['pioneer_aux'], $report['hours'] );
						self::assert_app_report_hours_allowed( $participant, $report['hours'], (bool) $report['pioneer_aux'] );
						self::assert_app_report_credit_allowed( $participant, $report['credit_hours'] );
					}
					$now    = Input::now_after( $existing ? ( $existing['updated_at'] ?? null ) : null );
					$staged = array(
						'id'                          => $id,
						'participant_id'              => $participant_id,
						'group_id'                    => $group_id,
						'month'                       => $month,
						'year'                        => $year,
						'ministry'                    => $report['ministry'],
						'bible_studies'               => $report['bible_studies'],
						'hours'                       => $report['hours'],
						'credit_hours'                => $report['credit_hours'],
						'pioneer_aux'                 => $report['pioneer_aux'],
						'remarks'                     => null,
						'private_payload_encrypted'   => Security::encrypt_json( array( 'remarks' => $remarks ), 'field_service.private', $id, $group_id ),
						// A congregation save takes the report over from the publisher's app.
						// A leader's fill-in is recorded as sent by him, as a report sent for
						// someone else from an app is.
						'submitted_by_participant_id' => null === $leader ? null : $leader['participantId'],
						'updated_at'                  => $now,
						'created_at'                  => $existing ? (string) ( $existing['created_at'] ?? $now ) : $now,
					);
					$upserts_by_participant[ $participant_id ] = $staged;
					$reports_by_id[ $participant_id ]          = $staged;
					++$saved;
					if ( null !== $leader ) {
						$filled_in[] = array(
							'participantId' => $participant_id,
							'groupId'       => $group_id,
							'own'           => in_array( $participant_id, $own_ids, true ),
						);
					}
					$audit_events[] = array(
						'action'      => 'field_service.write',
						'object_type' => 'field_service_report',
						'object_id'   => $id,
						'group_id'    => $group_id,
						'outcome'     => 'success',
						'metadata'    => array( 'period' => $period_label ) + self::leader_audit_metadata( array( $group_id ) ),
					);
				}

				if ( array() !== $changed_since_read ) {
					throw new Domain_Error(
						'A report was sent or changed after you opened this page, so nothing was saved. Load the month again, then enter your change.',
						409,
						'report_changed',
						array( 'participantIds' => array_values( array_unique( $changed_since_read ) ) ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Ids already checked by Input::id(), serialized as JSON.
					);
				}

				if ( array() !== $delete_ids ) {
					$delete_id_list      = array_keys( $delete_ids );
					$delete_placeholders = implode( ',', array_fill( 0, count( $delete_id_list ), '%s' ) );
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $delete_placeholders contains one %s per report ID.
					Db::assert_write(
						$wpdb->query(
							$wpdb->prepare(
								"DELETE FROM %i WHERE id IN ({$delete_placeholders})",
								$table,
								...$delete_id_list
							)
						)
					);
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				}

				// A report that was read and locked above is changed in place, found by
				// its own id. A new report is a plain insert: if a row this request did
				// not read already holds that publisher's month, the insert is refused
				// (409 slot_conflict) and everything rolls back, instead of that row
				// being overwritten through its unique key.
				$changed_rows = array();
				$new_rows     = array();
				foreach ( $upserts_by_participant as $row ) {
					if ( isset( $original_report_ids[ $row['id'] ] ) ) {
						$changed_rows[] = $row;
					} else {
						$new_rows[] = $row;
					}
				}
				if ( array() !== $changed_rows ) {
					[ $values_sql, $values_args ] = self::report_values_sql( $changed_rows );
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no multi-row update helper; $values_sql contains only literal NULL and counted %s/%d tokens matching $values_args.
					Db::assert_write(
						$wpdb->query(
							$wpdb->prepare(
								"INSERT INTO %i (id, participant_id, group_id, month, year, ministry, bible_studies, hours, credit_hours, pioneer_aux, remarks, private_payload_encrypted, submitted_by_participant_id, created_at, updated_at)
								 VALUES {$values_sql}
								 ON DUPLICATE KEY UPDATE
									ministry = VALUES(ministry),
									bible_studies = VALUES(bible_studies),
									hours = VALUES(hours),
									credit_hours = VALUES(credit_hours),
									pioneer_aux = VALUES(pioneer_aux),
									remarks = VALUES(remarks),
									private_payload_encrypted = VALUES(private_payload_encrypted),
									submitted_by_participant_id = VALUES(submitted_by_participant_id),
									updated_at = VALUES(updated_at)",
								$table,
								...$values_args
							)
						)
					);
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				}
				if ( array() !== $new_rows ) {
					[ $values_sql, $values_args ] = self::report_values_sql( $new_rows );
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no multi-row insert helper; $values_sql contains only literal NULL and counted %s/%d tokens matching $values_args.
					Db::assert_write(
						$wpdb->query(
							$wpdb->prepare(
								"INSERT INTO %i (id, participant_id, group_id, month, year, ministry, bible_studies, hours, credit_hours, pioneer_aux, remarks, private_payload_encrypted, submitted_by_participant_id, created_at, updated_at)
								 VALUES {$values_sql}",
								$table,
								...$values_args
							)
						)
					);
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				}

				$group_ids = array_map( 'intval', array_keys( $touched_groups ) );
				sort( $group_ids, SORT_NUMERIC );
				$audit_events[] = array(
					'action'      => 'field_service.batch_write',
					'object_type' => 'field_service_collection',
					'object_id'   => hash( 'sha256', $period_label . '|' . implode( '|', $group_ids ) ),
					'group_id'    => null,
					'outcome'     => 'success',
					'metadata'    => array(
						'groups'  => $group_ids,
						'saved'   => $saved,
						'cleared' => $cleared,
					) + self::leader_audit_metadata( $group_ids ),
				);
				Security::require_audit_batch( $audit_events );
			}
		);
		if ( null !== $leader && array() !== $filled_in ) {
			// The group's other leader is told, as for a report sent from a publisher's
			// app, in words that name the leader who filled it in; his own report, or
			// one he may send from his own app, reads as an ordinary report sent.
			Db::after_commit(
				static function () use ( $filled_in, $month, $year, $leader ): void {
					foreach ( $filled_in as $report ) {
						Notifications::record_report_submitted( $report['participantId'], $report['groupId'], $month, $year, $leader['participantId'], false, ! $report['own'] );
					}
				}
			);
		}
		return array(
			'saved'   => $saved,
			'cleared' => $cleared,
		);
	}

	/**
	 * Remind publishers of the report that is due and not in yet, in their Inbox.
	 *
	 * Enforces group boundaries through require_report_group() (returning 403
	 * group_leader_outside_group for unauthorized or unknown targets on the
	 * device-leader path). Only the month that is due can be asked for
	 * (is_reminder_period()). Nobody is reminded who has a report, is inactive
	 * or has left, or has no connected app (`no_app`): an Inbox nobody opens is
	 * no reminder, and whoever asked for it must know that. One reminder per
	 * publisher and month in 24 hours, whoever sends it, via
	 * Abuse_Control_Store::reserve().
	 *
	 * @param int              $month           Calendar month.
	 * @param int              $year            Calendar year.
	 * @param array<int,mixed> $participant_ids Target publisher IDs.
	 * @param bool             $mobile          Whether the caller is a signed-device request.
	 * @param string|null      $own_id          Caller's own participant ID when known.
	 * @return array{sent:int,skipped:int,rateLimited:int,results:list<array{participantId:string,status:string}>}
	 * @throws Domain_Error When the month is not the due one, a target is unauthorized, or inputs are invalid.
	 * @throws \RuntimeException When database reads fail.
	 * @throws \Throwable When a reminder could not be reserved or recorded: nobody was told, and nobody counts as reminded.
	 */
	public static function remind( int $month, int $year, array $participant_ids, bool $mobile = false, ?string $own_id = null ): array {
		global $wpdb;
		$month = Input::integer( $month, 1, 12, 'month' );
		$year  = Input::integer( $year, 2000, 2200, 'year' );

		$month_end = self::month_bounds( $month, $year )[1];
		if ( ! $mobile ) {
			Security::require_browser_session();
		}
		if ( ! self::is_reminder_period( $month, $year ) ) {
			throw new Domain_Error( 'Reminders can be sent only for last month, the month whose reports are due.', 409, 'report_month_closed' );
		}

		$raw_ids    = Input::array( $participant_ids, 250, 'participantIds' );
		$unique_ids = array();
		foreach ( $raw_ids as $raw_id ) {
			$pid = Input::id( $raw_id, 'participantId' );
			if ( ! isset( $unique_ids[ $pid ] ) ) {
				$unique_ids[ $pid ] = true;
			}
		}
		$ordered_ids = array_keys( $unique_ids );
		if ( array() === $ordered_ids ) {
			return array(
				'sent'        => 0,
				'skipped'     => 0,
				'rateLimited' => 0,
				'results'     => array(),
			);
		}

		$sorted_ids = $ordered_ids;
		sort( $sorted_ids, SORT_STRING );
		$placeholders = implode( ',', array_fill( 0, count( $sorted_ids ), '%s' ) );
		$participants = Tables::name( 'participants' );
		$table        = Tables::name( 'field_service_reports' );

		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains one %s per participant ID.
		$participant_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, group_id, active, join_date, leave_date, pioneer_status FROM %i WHERE id IN ({$placeholders}) ORDER BY id ASC",
				$participants,
				...$sorted_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $participant_rows ) ) {
			throw new \RuntimeException( 'The field-service participant could not be read safely.' );
		}
		$participants_by_id = array();
		foreach ( $participant_rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'] ) ) {
				throw new \RuntimeException( 'The field-service participant could not be read safely.' );
			}
			$participants_by_id[ (string) $row['id'] ] = $row;
		}

		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains one %s per participant ID.
		$existing_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE participant_id IN ({$placeholders}) AND month = %d AND year = %d ORDER BY participant_id ASC",
				$table,
				...array_merge( $sorted_ids, array( $month, $year ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $existing_rows ) ) {
			throw new \RuntimeException( 'The existing field-service report could not be read safely.' );
		}
		$reports_by_id = array();
		foreach ( $existing_rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['participant_id'], $row['id'] ) || ! isset( $unique_ids[ (string) $row['participant_id'] ] ) ) {
				throw new \RuntimeException( 'The existing field-service report could not be read safely.' );
			}
			$reports_by_id[ (string) $row['participant_id'] ] = $row;
		}

		$connected      = self::connected_participants( $ordered_ids );
		$today          = current_datetime()->format( 'Y-m-d' );
		$leader         = self::$device_leader;
		$self_id        = null !== $leader
			? $leader['participantId']
			: ( is_string( $own_id ) && '' !== $own_id ? $own_id : self::current_user_participant_id() );
		$period_label   = sprintf( '%04d-%02d', $year, $month );
		$touched_groups = array();
		$skipped_status = array();

		// Validate authorization for every requested target before mutating any rate-limit state.
		foreach ( $ordered_ids as $participant_id ) {
			$participant = $participants_by_id[ $participant_id ] ?? null;
			if ( null === $participant ) {
				if ( null !== $leader ) {
					self::require_report_group( 0 );
				}
				throw new Domain_Error( 'Participant not found or inactive.', 404, 'participant_not_found' );
			}
			$existing = $reports_by_id[ $participant_id ] ?? null;
			if ( null !== $leader ) {
				try {
					$leader_group = self::report_owner_group_id( $participant, $existing );
				} catch ( \RuntimeException ) {
					$leader_group = 0;
				}
				self::require_report_group( $leader_group );
			}
			$group_id = self::report_owner_group_id( $participant, $existing );
			self::require_report_group( $group_id );
			$touched_groups[ $group_id ] = true;

			if ( null !== $existing ) {
				$skipped_status[ $participant_id ] = 'already_reported';
				continue;
			}
			$join_date  = is_string( $participant['join_date'] ?? null ) ? $participant['join_date'] : null;
			$leave_date = is_string( $participant['leave_date'] ?? null ) ? $participant['leave_date'] : null;
			$active     = 1 === (int) ( $participant['active'] ?? 0 );
			$in_window  = ( null === $join_date || $join_date <= $month_end ) && ( null === $leave_date || $leave_date >= $today );
			if ( ! $active || ! $in_window ) {
				$skipped_status[ $participant_id ] = 'inactive';
				continue;
			}
			if ( null !== $self_id && $participant_id === $self_id ) {
				$skipped_status[ $participant_id ] = 'self';
				continue;
			}
			if ( ! isset( $connected[ $participant_id ] ) ) {
				$skipped_status[ $participant_id ] = 'no_app';
			}
		}

		$sent         = 0;
		$skipped      = 0;
		$rate_limited = 0;
		$to_notify    = array();
		$results      = array();
		$reserved     = array();

		try {
			foreach ( $ordered_ids as $participant_id ) {
				if ( isset( $skipped_status[ $participant_id ] ) ) {
					++$skipped;
					$results[] = array(
						'participantId' => $participant_id,
						'status'        => $skipped_status[ $participant_id ],
					);
					continue;
				}
				$reservation = Abuse_Control_Store::reserve(
					'field_service_report_nudge',
					$participant_id . ':' . $period_label,
					1,
					DAY_IN_SECONDS,
					60,
					5
				);
				if ( false === $reservation ) {
					++$rate_limited;
					$results[] = array(
						'participantId' => $participant_id,
						'status'        => 'rate_limited',
					);
					continue;
				}
				$reserved[ $participant_id ] = $reservation;
				++$sent;
				$to_notify[] = $participant_id;
				$results[]   = array(
					'participantId' => $participant_id,
					'status'        => 'sent',
				);
			}

			$group_ids = array_map( 'intval', array_keys( $touched_groups ) );
			sort( $group_ids, SORT_NUMERIC );
			Security::require_audit(
				'field_service.remind',
				'field_service_collection',
				hash( 'sha256', $period_label . '|' . implode( '|', $group_ids ) ),
				null,
				'success',
				array(
					'groups'  => $group_ids,
					'period'  => $period_label,
					'count'   => $sent,
					'skipped' => $skipped + $rate_limited,
				) + self::leader_audit_metadata( $group_ids )
			);
		} catch ( \Throwable $error ) {
			// Nobody was told yet, so nobody may count as reminded for the next 24 hours.
			self::release_reminders( $reserved, $period_label );
			throw $error;
		}

		// Only once the event is recorded.
		if ( array() !== $to_notify ) {
			Db::after_commit(
				static function () use ( $to_notify, $month, $year ): void {
					Notifications::record_report_reminder_nudge( $to_notify, $month, $year );
				}
			);
		}

		return array(
			'sent'        => $sent,
			'skipped'     => $skipped,
			'rateLimited' => $rate_limited,
			'results'     => $results,
		);
	}

	/**
	 * Give back the 24-hour slots of a request that failed before anybody was told.
	 *
	 * Best effort: the caller reports its own error, and a slot that cannot be
	 * given back ends by itself. Once the store is busy or fails, the others are
	 * tried without waiting, so a long list cannot hold up the answer.
	 *
	 * @param array<string,string> $reserved     Publisher ID => reservation ID.
	 * @param string               $period_label Report month, as YYYY-MM.
	 */
	private static function release_reminders( array $reserved, string $period_label ): void {
		$lock_timeout = 5;
		foreach ( $reserved as $participant_id => $reservation ) {
			try {
				Abuse_Control_Store::release(
					'field_service_report_nudge',
					$participant_id . ':' . $period_label,
					$reservation,
					1,
					DAY_IN_SECONDS,
					60,
					$lock_timeout
				);
			} catch ( \Throwable ) {
				$lock_timeout = 0;
			}
		}
	}

	/**
	 * Whether publishers can be reminded of this month's report: only the month
	 * whose reports are due, as for the monthly reminders. The running month is
	 * not over yet, and an older one is the secretary's.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 */
	private static function is_reminder_period( int $month, int $year ): bool {
		return Self_Reports::latest_due_period() === array(
			'month' => $month,
			'year'  => $year,
		);
	}

	/**
	 * Which of these publishers have a connected app or web app, where the Inbox is.
	 *
	 * @param array<int,string> $participant_ids Publisher IDs.
	 * @return array<string,true>
	 * @throws \RuntimeException When the connections cannot be read.
	 */
	private static function connected_participants( array $participant_ids ): array {
		Db::clear_error();
		$connected = Schedule::connected_participant_map( array_map( static fn ( string $id ): array => array( 'participant_id' => $id ), $participant_ids ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The publishers\' app connections could not be read safely.' );
		}
		return $connected;
	}

	/**
	 * Resolve the signed-in WordPress user's active linked participant ID, or null.
	 */
	public static function current_user_participant_id(): ?string {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return null;
		}
		$link = User_Links::active_for_user( $user_id );
		if ( ! is_array( $link ) ) {
			return null;
		}
		$participant_id = $link['participantId'] ?? null;
		return is_string( $participant_id ) && '' !== $participant_id ? $participant_id : null;
	}

	/**
	 * Add server-authoritative `remindStatus` (`ready`, `reminded`, or `no_app`) and
	 * `canRemind: true` (only when `ready`) to eligible unreported due-period rows.
	 * Both keys are absent on every other row (reported, inactive, departed, self, or
	 * non-due month), and `canRemind` is never false so older clients stop offering
	 * Remind on offline and cooled-down rows without breaking JSON parsing.
	 *
	 * @param array<int,array<string,mixed>> $reports Rows of list().
	 * @param int                            $month   Calendar month.
	 * @param int                            $year    Calendar year.
	 * @param string|null                    $own_id  The caller's own publisher, who is never reminded.
	 * @return array<int,array<string,mixed>>
	 * @throws \RuntimeException When departure, app connections, or cooldowns cannot be read.
	 */
	public static function mark_remindable( array $reports, int $month, int $year, ?string $own_id = null ): array {
		if ( array() === $reports || ! self::is_reminder_period( $month, $year ) ) {
			return $reports;
		}
		$departed          = self::departed_participants();
		$candidate_indices = array();
		$candidate_ids     = array();
		foreach ( $reports as $index => $report ) {
			$participant_id = (string) ( $report['participantId'] ?? '' );
			if (
				'' !== $participant_id
				&& null === ( $report['id'] ?? null )
				&& true === ( $report['participantActive'] ?? null )
				&& $own_id !== $participant_id
				&& ! isset( $departed[ $participant_id ] )
			) {
				$candidate_indices[ $index ] = $participant_id;
				$candidate_ids[]             = $participant_id;
			}
		}
		if ( array() === $candidate_indices ) {
			return $reports;
		}

		$connected     = self::connected_participants( array_values( array_unique( $candidate_ids ) ) );
		$period_label  = sprintf( '%04d-%02d', $year, $month );
		$cooldown_keys = array();
		foreach ( $candidate_indices as $participant_id ) {
			if ( isset( $connected[ $participant_id ] ) ) {
				$cooldown_keys[] = $participant_id . ':' . $period_label;
			}
		}
		$cooldown_counts = array() === $cooldown_keys
			? array()
			: Abuse_Control_Store::active_counts(
				'field_service_report_nudge',
				array_values( array_unique( $cooldown_keys ) ),
				1,
				DAY_IN_SECONDS,
				60
			);

		foreach ( $candidate_indices as $index => $participant_id ) {
			if ( ! isset( $connected[ $participant_id ] ) ) {
				$reports[ $index ]['remindStatus'] = 'no_app';
				continue;
			}
			$cooldown_key = $participant_id . ':' . $period_label;
			if ( ( $cooldown_counts[ $cooldown_key ] ?? 0 ) > 0 ) {
				$reports[ $index ]['remindStatus'] = 'reminded';
				continue;
			}
			$reports[ $index ]['remindStatus'] = 'ready';
			$reports[ $index ]['canRemind']    = true;
		}
		return $reports;
	}

	/**
	 * The publishers still marked active whose last day has passed: remind()
	 * refuses them as inactive.
	 *
	 * @return array<string,true>
	 * @throws \RuntimeException When they cannot be read.
	 */
	private static function departed_participants(): array {
		global $wpdb;
		Db::clear_error();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE active = 1 AND leave_date IS NOT NULL AND leave_date < %s',
				Tables::name( 'participants' ),
				current_datetime()->format( 'Y-m-d' )
			)
		);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new \RuntimeException( 'It could not be read safely who has left.' );
		}
		return array_fill_keys( array_map( 'strval', $ids ), true );
	}

	/**
	 * The VALUES list of a batched report write: one tuple per row, with a
	 * literal NULL where a value is null and a placeholder everywhere else.
	 * The values are in the column order both statements in put() name: id,
	 * participant_id, group_id, month, year, ministry, bible_studies, hours,
	 * credit_hours, pioneer_aux, remarks, private_payload_encrypted,
	 * submitted_by_participant_id, created_at, updated_at.
	 *
	 * @param list<array<string,mixed>> $rows Staged report rows.
	 * @return array{0:string,1:list<int|string>} The tuples, and the values for their placeholders in order.
	 */
	private static function report_values_sql( array $rows ): array {
		$tuples = array();
		$args   = array();
		foreach ( $rows as $row ) {
			$tokens = array();
			foreach (
				array(
					array( '%s', (string) $row['id'] ),
					array( '%s', (string) $row['participant_id'] ),
					array( '%d', (int) $row['group_id'] ),
					array( '%d', (int) $row['month'] ),
					array( '%d', (int) $row['year'] ),
					array( '%d', (int) $row['ministry'] ),
					array( '%d', (int) $row['bible_studies'] ),
					array( '%s', null === $row['hours'] ? null : sprintf( '%.2F', (float) $row['hours'] ) ),
					array( '%s', null === $row['credit_hours'] ? null : sprintf( '%.2F', (float) $row['credit_hours'] ) ),
					array( '%d', (int) $row['pioneer_aux'] ),
					// Remarks are kept only inside the encrypted payload.
					array( '%s', null ),
					array( '%s', (string) $row['private_payload_encrypted'] ),
					array( '%s', null === $row['submitted_by_participant_id'] ? null : (string) $row['submitted_by_participant_id'] ),
					array( '%s', (string) $row['created_at'] ),
					array( '%s', (string) $row['updated_at'] ),
				) as [ $placeholder, $value ]
			) {
				if ( null === $value ) {
					$tokens[] = 'NULL';
				} else {
					$tokens[] = $placeholder;
					$args[]   = $value;
				}
			}
			$tuples[] = '(' . implode( ', ', $tokens ) . ')';
		}
		return array( implode( ', ', $tuples ), $args );
	}

	/**
	 * Whether a report is no longer the one the page that sends this item was showing.
	 *
	 * @param array<string,mixed>      $item     Sent report item; without expectedUpdatedAt it never is.
	 * @param array<string,mixed>|null $existing Stored report row, as locked for this save.
	 * @throws Domain_Error When expectedUpdatedAt is neither a stored time nor null.
	 */
	private static function changed_since_read( array $item, ?array $existing ): bool {
		if ( ! array_key_exists( 'expectedUpdatedAt', $item ) ) {
			return false;
		}
		$expected = Input::expected_updated_at( $item['expectedUpdatedAt'] );
		$stored   = null === $existing ? null : ( $existing['updated_at'] ?? null );
		return ( null === $stored ? null : (string) $stored ) !== $expected;
	}

	/**
	 * Whether a stored report already holds exactly these values.
	 *
	 * @param array<string,mixed>                                                                            $existing Stored report row.
	 * @param array{ministry:int,bible_studies:int,hours:float|null,pioneer_aux:int,credit_hours:float|null} $report   Validated new values.
	 * @param string                                                                                         $remarks  Validated new remarks.
	 */
	private static function stored_report_matches( array $existing, array $report, string $remarks ): bool {
		$stored_hours = $existing['hours'] ?? null;
		$hours_match  = null === $stored_hours || null === $report['hours']
			? null === $stored_hours && null === $report['hours']
			: round( (float) $stored_hours, 2 ) === round( $report['hours'], 2 );
		if ( ! $hours_match
			|| self::stored_credit_hours( $existing ) !== $report['credit_hours']
			|| (int) ( $existing['ministry'] ?? 0 ) !== $report['ministry']
			|| (int) ( $existing['bible_studies'] ?? 0 ) !== $report['bible_studies']
			|| (int) ( $existing['pioneer_aux'] ?? 0 ) !== $report['pioneer_aux'] ) {
			return false;
		}
		try {
			$private = ! empty( $existing['private_payload_encrypted'] )
				? Security::decrypt_json( (string) $existing['private_payload_encrypted'], 'field_service.private', (string) $existing['id'], (int) $existing['group_id'] )
				: array( 'remarks' => (string) ( $existing['remarks'] ?? '' ) );
		} catch ( \Throwable ) {
			// A stored row that cannot be read is simply written again, as it always was.
			return false;
		}
		return isset( $private['remarks'] ) && $private['remarks'] === $remarks;
	}

	/**
	 * Read a few publishers' reports for given months, for their own devices.
	 *
	 * No staff capability applies: Self_Reports has already limited the
	 * publishers to the device's own publisher and the people it reports for.
	 * Remarks are returned only for reports sent from the app, so private
	 * notes a secretary recorded never reach a publisher's device.
	 *
	 * @param array<int,string>                    $participant_ids Authorized publishers.
	 * @param array<int,array{month:int,year:int}> $periods         Requested months.
	 * @return array<string,array<string,array<string,mixed>>> Reports keyed by participant, then YYYY-MM.
	 * @throws \RuntimeException When stored reports cannot be read safely.
	 */
	public static function reports_for( array $participant_ids, array $periods ): array {
		global $wpdb;
		if ( array() === $participant_ids || array() === $periods ) {
			return array();
		}
		$ids_in  = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$periods = array_values( $periods );
		$months  = implode( ' OR ', array_fill( 0, count( $periods ), '(year = %d AND month = %d)' ) );
		$args    = array( Tables::name( 'field_service_reports' ) );
		foreach ( $participant_ids as $participant_id ) {
			$args[] = $participant_id;
		}
		foreach ( $periods as $period ) {
			$args[] = (int) $period['year'];
			$args[] = (int) $period['month'];
		}
		$limit  = count( $participant_ids ) * count( $periods );
		$args[] = $limit + 1;
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $ids_in and $months contain counted %s and %d tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, participant_id, group_id, month, year, ministry, bible_studies, hours, credit_hours, pioneer_aux, remarks,
					private_payload_encrypted, submitted_by_participant_id, created_at, updated_at
				 FROM %i WHERE participant_id IN ({$ids_in}) AND ({$months}) LIMIT %d",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > $limit ) {
			throw new \RuntimeException( 'Field-service reports could not be loaded safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if (
				! is_array( $row )
				|| ! in_array( $row['participant_id'] ?? null, $participant_ids, true )
				|| ! self::is_valid_stored_integer( $row['group_id'] ?? null, 1, 65535 )
				|| ! self::has_valid_report_storage_shape( $row, (int) $row['month'], (int) $row['year'] )
				|| ( null !== $row['submitted_by_participant_id'] && ! self::is_valid_stored_id( $row['submitted_by_participant_id'] ) )
			) {
				throw new \RuntimeException( 'Field-service reports could not be loaded safely.' );
			}
			$from_app = null !== $row['submitted_by_participant_id'];
			$remarks  = null;
			if ( $from_app ) {
				$remarks = self::shape(
					$row + array(
						'first_name' => '',
						'last_name'  => '',
					),
					(int) $row['month'],
					(int) $row['year']
				)['remarks'];
			}
			$out[ (string) $row['participant_id'] ][ sprintf( '%04d-%02d', (int) $row['year'], (int) $row['month'] ) ] = array(
				'ministry'     => 1 === (int) $row['ministry'],
				'bibleStudies' => (int) $row['bible_studies'],
				'hours'        => null === $row['hours'] ? null : (float) $row['hours'],
				'creditHours'  => self::stored_credit_hours( $row ),
				'pioneerAux'   => 1 === (int) $row['pioneer_aux'],
				'remarks'      => $remarks,
				'submittedBy'  => $from_app ? (string) $row['submitted_by_participant_id'] : null,
			);
		}
		return $out;
	}

	/**
	 * Save one publisher's monthly report from a connected device.
	 *
	 * The caller (Self_Reports) has already checked that the device may report
	 * for this publisher and that the month is open. Membership, report-group
	 * ownership, and encryption follow put(). A month the congregation has
	 * recorded or corrected in WordPress stays with the secretary. A report
	 * that already holds the same values is not written again, and nobody is
	 * told about it; when someone else sent it, only the sender is updated
	 * (and audited).
	 *
	 * Credit hours are changed only when `$values` carries the creditHours key:
	 * a report from an app that does not know them keeps what is stored.
	 *
	 * @param string              $participant_id Publisher the report is for.
	 * @param int                 $month          Calendar month.
	 * @param int                 $year           Calendar year.
	 * @param array<string,mixed> $values         ministry, bibleStudies, hours, pioneerAux, remarks, and creditHours when the app sent it.
	 * @param string              $submitted_by   Publisher whose device sent the report.
	 * @throws Domain_Error When the values, the publisher, or the month cannot be accepted.
	 */
	public static function submit_for_participant( string $participant_id, int $month, int $year, array $values, string $submitted_by ): void {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$submitted_by   = Input::id( $submitted_by, 'submittedBy' );
		$month          = Input::integer( $month, 1, 12, 'month' );
		$year           = Input::integer( $year, 2000, 2200, 'year' );
		$ministry       = Input::boolean( $values['ministry'] ?? false, 'sharedInMinistry' );
		$studies        = Input::integer( $values['bibleStudies'] ?? 0, 0, 999, 'bibleStudies' );
		$pioneer_aux    = Input::boolean( $values['pioneerAux'] ?? false, 'auxiliaryPioneer' );
		$hours          = self::app_report_hours( $values['hours'] ?? null );
		$remarks        = Input::textarea( $values['remarks'] ?? '', 1000, 'remarks' );
		$sends_credit   = array_key_exists( 'creditHours', $values );
		$sent_credit    = $sends_credit ? self::credit_hours_value( $values['creditHours'] ) : null;
		self::assert_app_report_ministry( $ministry, $studies, $pioneer_aux, $hours );

		[ $month_start, $month_end ] = self::month_bounds( $month, $year );
		$table                       = Tables::name( 'field_service_reports' );
		$notify_group_id             = 0;
		$was_existing                = false;
		$changed                     = true;
		Db::transaction(
			static function () use ( $wpdb, $table, $participant_id, $submitted_by, $month, $year, $month_start, $month_end, $ministry, $studies, $pioneer_aux, $hours, $sends_credit, $sent_credit, $remarks, &$notify_group_id, &$was_existing, &$changed ): void {
				Db::clear_error();
				$participant = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT group_id, active, join_date, leave_date, pioneer_status FROM %i WHERE id = %s FOR UPDATE',
						Tables::name( 'participants' ),
						$participant_id
					),
					ARRAY_A
				);
				if ( Db::has_error() || ( null !== $participant && ! is_array( $participant ) ) ) {
					throw new \RuntimeException( 'The field-service participant could not be read safely.' );
				}
				if ( null === $participant ) {
					throw new Domain_Error( 'Participant not found or inactive.', 404, 'participant_not_found' );
				}
				self::assert_app_report_hours_allowed( $participant, $hours, $pioneer_aux );
				self::assert_app_report_credit_allowed( $participant, $sent_credit );
				Db::clear_error();
				$existing = $wpdb->get_row(
					$wpdb->prepare( 'SELECT * FROM %i WHERE participant_id = %s AND month = %d AND year = %d FOR UPDATE', $table, $participant_id, $month, $year ),
					ARRAY_A
				);
				if ( Db::has_error() || ( null !== $existing && ! is_array( $existing ) ) ) {
					throw new \RuntimeException( 'The existing field-service report could not be read safely.' );
				}
				if ( is_array( $existing ) && null === ( $existing['submitted_by_participant_id'] ?? null ) ) {
					throw new Domain_Error( 'The secretary has already recorded this month. Ask the secretary to change it.', 409, 'report_recorded_by_congregation' );
				}
				if ( 1 !== (int) ( $participant['active'] ?? 0 ) ) {
					throw new Domain_Error( 'Participant not found or inactive.', 404, 'participant_not_found' );
				}
				if ( ! self::membership_overlaps_month( $participant, $month_start, $month_end ) ) {
					// For example last month's form, offered to someone who joined this month.
					throw new Domain_Error( 'This publisher was not in the congregation in that month. Ask the secretary to record it if it should be reported.', 409, 'report_outside_membership' );
				}
				$group_id        = self::report_owner_group_id( $participant, $existing );
				$notify_group_id = $group_id;
				$was_existing    = is_array( $existing );
				$credit_hours    = $sends_credit ? $sent_credit : self::stored_credit_hours( $existing );
				// Sending the same report again (a retry after a lost answer, or Send
				// tapped twice) tells nobody it was updated. From the same sender the
				// row stays as it is; from someone else only the sender changes.
				$same_values = is_array( $existing ) && self::stored_report_matches(
					$existing,
					array(
						'ministry'      => (int) $ministry,
						'bible_studies' => $studies,
						'hours'         => $hours,
						'pioneer_aux'   => (int) $pioneer_aux,
						'credit_hours'  => $credit_hours,
					),
					$remarks
				);
				if ( $same_values ) {
					$changed = false;
					if ( is_array( $existing ) && (string) $existing['submitted_by_participant_id'] === $submitted_by ) {
						return;
					}
				}
				$id  = $was_existing ? (string) $existing['id'] : Input::uuid();
				$now = Input::now_after( $was_existing ? ( $existing['updated_at'] ?? null ) : null );
				$row = $same_values ? array(
					'submitted_by_participant_id' => $submitted_by,
					'updated_at'                  => $now,
				) : array(
					'ministry'                    => (int) $ministry,
					'bible_studies'               => $studies,
					'hours'                       => $hours,
					'credit_hours'                => $credit_hours,
					'pioneer_aux'                 => (int) $pioneer_aux,
					'remarks'                     => null,
					'private_payload_encrypted'   => Security::encrypt_json( array( 'remarks' => $remarks ), 'field_service.private', $id, $group_id ),
					'submitted_by_participant_id' => $submitted_by,
					'updated_at'                  => $now,
				);
				if ( is_array( $existing ) ) {
					Db::assert_write( $wpdb->update( $table, $row, array( 'id' => $id ) ) );
				} else {
					$row += array(
						'id'             => $id,
						'participant_id' => $participant_id,
						'group_id'       => $group_id,
						'month'          => $month,
						'year'           => $year,
						'created_at'     => $now,
					);
					Db::assert_write( $wpdb->insert( $table, $row ) );
				}
				Security::require_audit(
					'field_service.self_report',
					'field_service_report',
					$id,
					$group_id,
					'success',
					array(
						'period' => sprintf( '%04d-%02d', $year, $month ),
						'kind'   => $submitted_by === $participant_id ? 'for-self' : 'for-someone-else',
						'source' => 'participant-app',
					)
				);
			}
		);
		if ( ! $changed ) {
			return;
		}
		Db::after_commit(
			static function () use ( $participant_id, $notify_group_id, $month, $year, $submitted_by, $was_existing ): void {
				Notifications::record_report_submitted(
					$participant_id,
					$notify_group_id,
					$month,
					$year,
					$submitted_by,
					$was_existing
				);
			}
		);
	}

	/**
	 * Forget a participant as the sender of other people's reports before they are deleted.
	 *
	 * The reports stay, and become the congregation's records (locked against
	 * further changes from a device) because nobody is left to correct them from
	 * an app. Runs inside the caller's participant-deletion transaction.
	 *
	 * @param string $participant_id Participant being deleted.
	 */
	public static function release_sender( string $participant_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'field_service_reports' ),
				array( 'submitted_by_participant_id' => null ),
				array( 'submitted_by_participant_id' => $participant_id )
			),
			'Field-service report senders could not be released.'
		);
	}

	/**
	 * Describe who sent a report: the publisher, someone reporting for them, or the congregation.
	 *
	 * @param array<string,mixed> $row Report row.
	 */
	private static function submitted_by_label( array $row ): ?string {
		$sender = $row['submitted_by_participant_id'] ?? null;
		if ( null === $sender || null === ( $row['id'] ?? null ) ) {
			return null;
		}
		return (string) $sender === (string) $row['participant_id'] ? 'self' : 'someone-else';
	}

	/**
	 * Return an explicit report-clear decision.
	 *
	 * Destructive requests must not rely on PHP truthiness: values such as the
	 * string "false", non-zero integers, arrays, or objects could otherwise be
	 * interpreted as permission to delete an existing report.
	 *
	 * @param array<string,mixed> $item Validated report object.
	 * @return bool Whether the existing report should be removed.
	 */
	private static function clear_requested( array $item ): bool {
		return array_key_exists( 'clear', $item )
			? Input::boolean( $item['clear'], 'clear' )
			: false;
	}

	/**
	 * Read the hours of a report sent from an app: none, or at most a month's 744.
	 *
	 * @param mixed $hours Submitted hours, null or empty for none.
	 * @throws Domain_Error When the hours are not a bounded number.
	 */
	private static function app_report_hours( mixed $hours ): ?float {
		return null === $hours || '' === $hours ? null : Input::decimal( $hours, 0, 744, 2, 'hours' );
	}

	/**
	 * Read submitted credit hours: null for none, or a number up to a month's
	 * 744 with at most two decimals, as for hours. 0 is stored as none.
	 *
	 * @param mixed $credit Submitted credit hours, null or empty for none.
	 * @throws Domain_Error When the credit hours are not a bounded number.
	 */
	private static function credit_hours_value( mixed $credit ): ?float {
		if ( null === $credit || '' === $credit ) {
			return null;
		}
		$value = round( Input::decimal( $credit, 0, self::MAX_CREDIT_HOURS, 2, 'creditHours' ), 2 );
		return $value > 0 ? $value : null;
	}

	/**
	 * The credit hours a stored report holds, or null for none.
	 *
	 * @param array<string,mixed>|null $row Stored report row, or null when there is none.
	 */
	private static function stored_credit_hours( ?array $row ): ?float {
		$value = round( (float) ( $row['credit_hours'] ?? 0 ), 2 );
		return $value > 0 ? $value : null;
	}

	/**
	 * Allow credit hours on a report sent from an app only from those who report them.
	 *
	 * @param array<string,mixed> $participant Locked participant row with pioneer_status.
	 * @param float|null          $credit      Credit hours sent, or null for none.
	 * @throws Domain_Error When a publisher who does not report credit hours sends some.
	 */
	private static function assert_app_report_credit_allowed( array $participant, ?float $credit ): void {
		if ( null !== $credit && ! self::reports_credit( $participant['pioneer_status'] ?? 'none' ) ) {
			throw new Domain_Error( 'Only regular pioneers, special pioneers and field missionaries report credit hours.', 400, 'credit_not_reported' );
		}
	}

	/**
	 * Require "Shared in the ministry" on a report sent from an app that reports anything.
	 *
	 * @param bool       $ministry    Shared in the ministry.
	 * @param int        $studies     Bible studies.
	 * @param bool       $pioneer_aux Auxiliary pioneer.
	 * @param float|null $hours       Hours, or null for none.
	 * @throws Domain_Error When studies, hours or auxiliary pioneering come without ministry.
	 */
	private static function assert_app_report_ministry( bool $ministry, int $studies, bool $pioneer_aux, ?float $hours ): void {
		if ( ! $ministry && ( $studies > 0 || $pioneer_aux || ( null !== $hours && $hours > 0 ) ) ) {
			throw new Domain_Error( 'Tick “Shared in the ministry” when reporting Bible studies, hours, or auxiliary pioneering.', 400, 'report_needs_ministry' );
		}
	}

	/**
	 * Allow hours on a report sent from an app only from a pioneer or an auxiliary pioneer.
	 *
	 * @param array<string,mixed> $participant Locked participant row with pioneer_status.
	 * @param float|null          $hours       Hours, or null for none.
	 * @param bool                $pioneer_aux Auxiliary pioneer this month.
	 * @throws Domain_Error When a publisher who does not report hours sends some.
	 */
	private static function assert_app_report_hours_allowed( array $participant, ?float $hours, bool $pioneer_aux ): void {
		if ( null !== $hours && 'none' === (string) ( $participant['pioneer_status'] ?? 'none' ) && ! $pioneer_aux ) {
			throw new Domain_Error( 'Only pioneers and auxiliary pioneers report hours.', 400, 'hours_not_reported' );
		}
	}

	/**
	 * Allow historical report maintenance and recording reports for inactive non-departed publishers.
	 *
	 * Departed publishers without an existing report, and publishers whose membership does not
	 * overlap the month, remain rejected.
	 *
	 * @param array<string,mixed>      $participant Participant row.
	 * @param array<string,mixed>|null $existing    Existing monthly report, if any.
	 * @param string                   $month_start Requested month's first day, inclusive.
	 * @param string                   $month_end   Requested month's last day, inclusive.
	 * @throws Domain_Error When a departed or out-of-window participant has no existing report.
	 */
	private static function assert_report_write_allowed( array $participant, ?array $existing, string $month_start, string $month_end ): void {
		if ( null !== $existing ) {
			return;
		}
		$is_active = 1 === (int) ( $participant['active'] ?? 0 );
		$has_left  = null !== ( $participant['leave_date'] ?? null ) && '' !== (string) $participant['leave_date'];
		if ( ( ! $is_active && $has_left ) || ! self::membership_overlaps_month( $participant, $month_start, $month_end ) ) {
			throw new Domain_Error( 'Participant not found or inactive.', 404, 'participant_not_found' );
		}
	}

	/**
	 * Say whether a publisher was in the congregation during one month.
	 *
	 * The same rule submit_for_participant() applies, so a publisher's device
	 * is never asked for a month it could not send.
	 *
	 * @param array<string,mixed> $participant Participant row with join_date and leave_date.
	 * @param int                 $month       Calendar month.
	 * @param int                 $year        Calendar year.
	 * @throws \RuntimeException When stored membership dates are invalid.
	 */
	public static function was_member_during( array $participant, int $month, int $year ): bool {
		[ $month_start, $month_end ] = self::month_bounds( $month, $year );
		return self::membership_overlaps_month( $participant, $month_start, $month_end );
	}

	/**
	 * Check an authoritative participant membership window against one month.
	 *
	 * @param array<string,mixed> $participant Locked participant row.
	 * @param string              $month_start Requested month's first day, inclusive.
	 * @param string              $month_end   Requested month's last day, inclusive.
	 * @throws \RuntimeException When stored membership dates are invalid.
	 */
	private static function membership_overlaps_month( array $participant, string $month_start, string $month_end ): bool {
		try {
			$join  = Input::date( $participant['join_date'] ?? null, 'stored participant join date', true );
			$leave = Input::date( $participant['leave_date'] ?? null, 'stored participant leave date', true );
		} catch ( Domain_Error $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal integrity failure; never rendered directly.
			throw new \RuntimeException( 'A stored participant membership date is invalid.', 0, $error );
		}
		if ( null !== $join && null !== $leave && $join > $leave ) {
			throw new \RuntimeException( 'A stored participant membership range is invalid.' );
		}
		return ( null === $join || $join <= $month_end )
			&& ( null === $leave || $leave >= $month_start );
	}

	/**
	 * Return the inclusive ISO-date bounds for one validated calendar month.
	 *
	 * @param int $month Validated calendar month.
	 * @param int $year  Validated calendar year.
	 * @return array{0:string,1:string} First and last date of the month.
	 */
	private static function month_bounds( int $month, int $year ): array {
		$start = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new \DateTimeZone( 'UTC' ) );
		return array( $start->format( 'Y-m-d' ), $start->modify( 'last day of this month' )->format( 'Y-m-d' ) );
	}

	/**
	 * Validate an opaque identifier returned from plugin-owned storage.
	 *
	 * @param mixed $value Raw database value.
	 */
	private static function is_valid_stored_id( mixed $value ): bool {
		return is_string( $value )
			&& '' !== $value
			&& trim( $value ) === $value
			&& strlen( $value ) <= 64
			&& 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $value );
	}

	/**
	 * Validate a bounded integer returned from plugin-owned storage losslessly.
	 *
	 * @param mixed $value Raw database value.
	 * @param int   $min   Inclusive minimum.
	 * @param int   $max   Inclusive maximum.
	 */
	private static function is_valid_stored_integer( mixed $value, int $min, int $max ): bool {
		if ( ! is_int( $value ) && ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9]+$/', $value ) ) ) {
			return false;
		}
		$integer = (int) $value;
		return $integer >= $min && $integer <= $max;
	}

	/**
	 * Validate every stored report scalar before the REST projection can coerce it.
	 *
	 * A LEFT JOIN placeholder has a null id and must contain no report data. An
	 * existing row must remain within the same domains accepted by the write API;
	 * otherwise an unrelated browser edit could normalize and overwrite corrupt
	 * authoritative values.
	 *
	 * @param array<string,mixed> $row   Joined report row.
	 * @param int                 $month Requested month.
	 * @param int                 $year  Requested year.
	 */
	private static function has_valid_report_storage_shape( array $row, int $month, int $year ): bool {
		if ( null === $row['id'] ) {
			foreach ( array( 'month', 'year', 'ministry', 'bible_studies', 'hours', 'pioneer_aux', 'remarks', 'private_payload_encrypted', 'created_at', 'updated_at' ) as $field ) {
				if ( null !== $row[ $field ] ) {
					return false;
				}
			}
			return null === ( $row['credit_hours'] ?? null );
		}

		if (
			! self::is_valid_stored_id( $row['id'] )
			|| ! self::is_valid_stored_integer( $row['month'], 1, 12 )
			|| ! self::is_valid_stored_integer( $row['year'], 2000, 2200 )
			|| $month !== (int) $row['month']
			|| $year !== (int) $row['year']
			|| ! self::is_valid_stored_integer( $row['ministry'], 0, 1 )
			|| ! self::is_valid_stored_integer( $row['bible_studies'], 0, 999 )
			|| ( null !== $row['hours'] && ! self::is_valid_stored_decimal( $row['hours'], 0.0, 999999.99, 2 ) )
			|| ( null !== ( $row['credit_hours'] ?? null ) && ! self::is_valid_stored_decimal( $row['credit_hours'], 0.0, 999999.99, 2 ) )
			|| ! self::is_valid_stored_integer( $row['pioneer_aux'], 0, 1 )
			|| ( null !== $row['remarks'] && ! is_string( $row['remarks'] ) )
			|| ( null !== $row['private_payload_encrypted'] && ( ! is_string( $row['private_payload_encrypted'] ) || '' === $row['private_payload_encrypted'] ) )
			|| ! self::is_valid_stored_datetime( $row['created_at'] )
			|| ! self::is_valid_stored_datetime( $row['updated_at'] )
		) {
			return false;
		}
		return true;
	}

	/**
	 * Validate a bounded decimal returned from storage without lossy coercion.
	 *
	 * @param mixed $value Raw database value.
	 * @param float $min   Inclusive minimum.
	 * @param float $max   Inclusive maximum.
	 * @param int   $scale Maximum decimal places.
	 */
	private static function is_valid_stored_decimal( mixed $value, float $min, float $max, int $scale ): bool {
		if ( is_string( $value ) ) {
			if ( trim( $value ) !== $value || 1 !== preg_match( '/^[0-9]+(?:\.[0-9]{1,' . $scale . '})?$/', $value ) ) {
				return false;
			}
		} elseif ( ! is_int( $value ) && ! is_float( $value ) ) {
			return false;
		}
		$number = (float) $value;
		return is_finite( $number )
			&& $number >= $min
			&& $number <= $max
			&& abs( $number - round( $number, $scale ) ) <= 1e-9;
	}

	/**
	 * Validate one canonical UTC database timestamp returned from storage.
	 *
	 * @param mixed $value Raw database value.
	 */
	private static function is_valid_stored_datetime( mixed $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$datetime = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return false !== $datetime && $datetime->format( 'Y-m-d H:i:s' ) === $value;
	}

	/**
	 * Resolve the immutable owner of an existing report or the current owner of a new one.
	 *
	 * Moving a participant changes only current membership. A saved monthly report
	 * remains encrypted and authorized under the group that owned it when created.
	 *
	 * @param array<string,mixed>      $participant Locked participant row.
	 * @param array<string,mixed>|null $existing    Locked monthly report, if any.
	 * @return int Positive report owner group identifier.
	 * @throws \RuntimeException When a stored ownership relationship is invalid.
	 */
	private static function report_owner_group_id( array $participant, ?array $existing ): int {
		$stored_group = null !== $existing
			? ( $existing['group_id'] ?? null )
			: ( $participant['group_id'] ?? null );
		if ( ! self::is_valid_stored_integer( $stored_group, 1, 65535 ) ) {
			throw new \RuntimeException( 'This field-service report has invalid group ownership.' );
		}
		return (int) $stored_group;
	}

	/**
	 * Shape a report row for REST output.
	 *
	 * @param array<string,mixed> $row   Joined report row.
	 * @param int                 $month Requested month.
	 * @param int                 $year  Requested year.
	 * @param bool                $appointments Whether to add isElder and isMinisterialServant.
	 * @return array<string,mixed> Report projection.
	 * @throws \RuntimeException When decrypted private data is malformed.
	 */
	private static function shape( array $row, int $month, int $year, bool $appointments = false ): array {
		$private = ! empty( $row['private_payload_encrypted'] )
			? Security::decrypt_json( (string) $row['private_payload_encrypted'], 'field_service.private', (string) $row['id'], (int) $row['group_id'] )
			: array( 'remarks' => (string) ( $row['remarks'] ?? '' ) );
		if ( ! array_key_exists( 'remarks', $private ) || ! is_string( $private['remarks'] ) ) {
			throw new \RuntimeException( 'Field-service report private data is invalid.' );
		}
		$shaped = array(
			'id'                => $row['id'] ?? null,
			'participantId'     => $row['participant_id'],
			'groupId'           => (int) $row['group_id'],
			'participant'       => array(
				'firstName' => $row['first_name'],
				'lastName'  => $row['last_name'],
			),
			// Only pioneers, and a publisher auxiliary pioneering that month, report
			// hours; the forms offer Hours from this. Null where it wasn't read.
			'pioneerStatus'     => array_key_exists( 'pioneer_status', $row ) ? (string) $row['pioneer_status'] : null,
			'participantActive' => ! array_key_exists( 'participant_active', $row ) || 1 === (int) $row['participant_active'],
			'month'             => null === $row['month'] ? $month : (int) $row['month'],
			'year'              => null === $row['year'] ? $year : (int) $row['year'],
			'ministry'          => (bool) ( $row['ministry'] ?? false ),
			'bibleStudies'      => (int) ( $row['bible_studies'] ?? 0 ),
			'hours'             => null === $row['hours'] ? null : (float) $row['hours'],
			// Never part of hours. The key itself tells an app that this plugin keeps credit hours.
			'creditHours'       => self::stored_credit_hours( $row ),
			'pioneerAux'        => (bool) ( $row['pioneer_aux'] ?? false ),
			'remarks'           => '' === (string) ( $private['remarks'] ?? '' ) ? null : (string) $private['remarks'],
			'submittedBy'       => self::submitted_by_label( $row ),
			'createdAt'         => $row['created_at'] ?? null,
			'updatedAt'         => $row['updated_at'] ?? null,
		);
		if ( $appointments ) {
			// Only the printable report sheets ask for these; no API response carries them.
			$shaped['isElder']              = 1 === (int) ( $row['is_elder'] ?? 0 );
			$shaped['isMinisterialServant'] = 1 === (int) ( $row['is_ministerial_servant'] ?? 0 );
		}
		return $shaped;
	}
}
