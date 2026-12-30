<?php
/**
 * Applications for auxiliary pioneer service (the S-205b).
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
 * A publisher applies from their own connected device to auxiliary pioneer
 * for one month, and the Coordinator, the Secretary or the Service Overseer
 * answers, in WordPress or on an administrator device.
 *
 * Who may apply: a current, baptized publisher who is not a pioneer and is
 * not already a continuous auxiliary pioneer, for themselves only. Which
 * months: next month always, and this month while the congregation's date is
 * the 1st to the 7th. One application per month can be waiting or approved,
 * and a person can apply for the same month at most MAX_PER_MONTH times.
 *
 * An approved application makes that month an approved auxiliary pioneer
 * month for the person: the report forms tick "Auxiliary pioneer" for it
 * (`auxiliaryApproved`), and nothing is written to the field service report
 * itself. When the applicant asked to serve continuously, "Continuous
 * auxiliary pioneer" is ticked on their record when the approved month has
 * begun: at approval for the current month, otherwise by the daily job on
 * the first day of that month, if their record allows it then.
 *
 * Approving reads the applicant's record again: someone who is no longer a
 * current, baptized publisher, or is now a pioneer, cannot be approved, and
 * neither can a month that is over. Nobody answers their own application.
 * An application nobody answered is closed as withdrawn by the daily job
 * once its month is over.
 *
 * Only an open application's status is ever changed. Applications go when
 * the person is deleted, and two years after they were answered.
 */
final class Auxiliary_Pioneer {
	public const CONTRACT_VERSION = 1;

	public const STATUSES = array( 'open', 'approved', 'declined', 'withdrawn' );

	/** Why a publisher cannot apply. */
	public const REASONS = array( 'not_active', 'not_baptized', 'already_pioneer', 'already_continuous' );

	/** The keys an application carries, all four required. */
	public const INPUT_KEYS = array( 'year', 'month', 'continuous', 'declared' );

	/** This month can be applied for up to and including this day of it. */
	public const CURRENT_MONTH_LAST_DAY = 7;

	/** A person can apply for the same month this many times, withdrawn and declined ones included. */
	public const MAX_PER_MONTH = 3;

	/** Answered applications stay on the approvers' list this many days. */
	public const RECENT_DAYS = 60;

	/** An answered application is deleted this many days after the answer. */
	private const RETENTION_DAYS = 730;

	private const OPEN_LIST_LIMIT   = 500;
	private const RECENT_LIST_LIMIT = 50;
	private const OWN_LIST_LIMIT    = 50;
	private const MONTH_LIST_LIMIT  = 2000;
	private const DAILY_BATCH_LIMIT = 500;

	/**
	 * Whether the current WordPress account answers applications: exactly a
	 * Coordinator, Secretary or Service Overseer, read fresh.
	 */
	public static function can_decide_current_user(): bool {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}
		clean_user_cache( $user_id );
		$user = get_user_by( 'id', $user_id );
		return $user instanceof \WP_User && null !== Capabilities::exact_messaging_role( $user );
	}

	/**
	 * REST permission callback for the WordPress routes.
	 */
	public static function browser_permission(): bool|\WP_Error {
		if ( self::can_decide_current_user() ) {
			return true;
		}
		return new \WP_Error(
			'clm_auxiliary_pioneer_forbidden',
			__( 'Only the Coordinator, Secretary or Service Overseer can answer auxiliary pioneer applications.', 'clm-overseer-suite' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The device's own form: whether its publisher may apply, the months
	 * offered now, and their recent applications.
	 *
	 * @param string $participant_id The device's publisher.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the device's publisher no longer exists.
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	public static function overview( string $participant_id ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		Db::clear_error();
		$person = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, first_name, last_name, active, leave_date, is_baptized, pioneer_status, is_continuous_auxiliary FROM %i WHERE id = %s',
				Tables::name( 'participants' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The publisher could not be read safely.' );
		}
		if ( ! is_array( $person ) ) {
			throw new Domain_Error( 'This device is not linked to a participant.', 403, 'participant_required' );
		}
		$applications = self::own_applications( $participant_id );
		$reason       = self::ineligible_reason( $person );
		$open_months  = array();
		if ( null === $reason ) {
			// Read from the table, not from the list shown below: that list is cut off at OWN_LIST_LIMIT rows.
			$offered = self::offered_months();
			$counts  = self::month_counts( $participant_id, $offered );
			foreach ( $offered as $period ) {
				$count = $counts[ $period['year'] * 100 + $period['month'] ] ?? array(
					'total'    => 0,
					'covering' => 0,
				);
				if ( 0 === $count['covering'] && $count['total'] < self::MAX_PER_MONTH ) {
					$open_months[] = $period;
				}
			}
		}
		$answer = array(
			'contractVersion' => self::CONTRACT_VERSION,
			'eligible'        => null === $reason,
		);
		if ( null !== $reason ) {
			$answer['reason'] = $reason;
		}
		return $answer + array(
			'openMonths'    => $open_months,
			'applicantName' => trim( (string) ( $person['first_name'] ?? '' ) . ' ' . (string) ( $person['last_name'] ?? '' ) ),
			'today'         => Input::today(),
			'applications'  => $applications,
		);
	}

	/**
	 * Send an application for one offered month.
	 *
	 * Sending the same application again while it is still waiting answers
	 * with it and writes nothing. The caller holds the access lock
	 * (Mobile::as_connected_device()); the publisher's row is locked here.
	 *
	 * @param string              $participant_id The device's publisher.
	 * @param array<string,mixed> $input          Exactly `year`, `month`, `continuous` and `declared`.
	 * @return array<string,mixed> The form after the change, with the `application`.
	 * @throws Domain_Error When the publisher may not apply, the month is not offered, one already covers it, or they applied for it too often.
	 */
	public static function apply( string $participant_id, array $input ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		Input::assert_exact_keys( $input, self::INPUT_KEYS, 'application' );
		foreach ( self::INPUT_KEYS as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				throw new Domain_Error( 'An application needs exactly year, month, continuous and declared.' );
			}
		}
		if ( ! is_int( $input['year'] ) || ! is_int( $input['month'] ) ) {
			throw new Domain_Error( 'year and month must be whole numbers.' );
		}
		$year  = Input::integer( $input['year'], 2000, 2200, 'year' );
		$month = Input::integer( $input['month'], 1, 12, 'month' );
		if ( ! is_bool( $input['continuous'] ) ) {
			throw new Domain_Error( 'continuous must be true or false.' );
		}
		$continuous = $input['continuous'];
		if ( true !== $input['declared'] ) {
			throw new Domain_Error( 'Tick the box to confirm the declaration.', 400, 'auxiliary_pioneer_declaration_required' );
		}
		$id = Db::transaction(
			static function () use ( $wpdb, $participant_id, $year, $month, $continuous ): string {
				$person = Participants::lock_for_self_service( $participant_id );
				$reason = self::ineligible_reason( $person );
				if ( null !== $reason ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
					throw new Domain_Error( self::reason_message( $reason ), 409, 'auxiliary_pioneer_not_eligible' );
				}
				$offered = false;
				foreach ( self::offered_months() as $period ) {
					$offered = $offered || ( $period['year'] === $year && $period['month'] === $month );
				}
				if ( ! $offered ) {
					throw new Domain_Error( 'You can apply for next month, or for this month during its first week.', 409, 'auxiliary_pioneer_month_closed' );
				}
				$table = Tables::name( 'auxiliary_pioneer_applications' );
				Db::clear_error();
				$existing = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT id, continuous, status FROM %i WHERE participant_id = %s AND year = %d AND month = %d AND status IN ('open','approved') ORDER BY created_at, id LIMIT 1 FOR UPDATE",
						$table,
						$participant_id,
						$year,
						$month
					),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The applications could not be read safely.' );
				}
				if ( is_array( $existing ) ) {
					if ( 'open' === (string) $existing['status'] && ( 1 === (int) $existing['continuous'] ) === $continuous ) {
						// The same application again, for example after an answer that never arrived.
						return (string) $existing['id'];
					}
					throw new Domain_Error( 'You have already applied for this month.', 409, 'auxiliary_pioneer_exists' );
				}
				// The publisher's row is locked, so no second request of theirs can be counting at the same time.
				$counts = self::month_counts(
					$participant_id,
					array(
						array(
							'year'  => $year,
							'month' => $month,
						),
					)
				);
				if ( ( $counts[ $year * 100 + $month ]['total'] ?? 0 ) >= self::MAX_PER_MONTH ) {
					throw new Domain_Error( 'You have applied for this month too many times. Speak to the secretary.', 409, 'auxiliary_pioneer_too_many' );
				}
				$id = Input::uuid();
				Db::assert_write(
					$wpdb->insert(
						$table,
						array(
							'id'             => $id,
							'participant_id' => $participant_id,
							'year'           => $year,
							'month'          => $month,
							'continuous'     => $continuous ? 1 : 0,
							'status'         => 'open',
							'created_at'     => Input::now(),
						),
						array( '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
					),
					'The application could not be saved.'
				);
				Security::require_audit(
					'auxiliary_pioneer.apply',
					'auxiliary_pioneer_application',
					$id,
					null,
					'success',
					array(
						'month' => $month,
						'year'  => $year,
					)
				);
				Db::after_commit(
					static function () use ( $participant_id, $month, $year ): void {
						Notifications::record_auxiliary_pioneer_application( $participant_id, $month, $year, self::decider_participant_ids() );
					}
				);
				return $id;
			}
		);
		return self::overview_with_application( $participant_id, $id );
	}

	/**
	 * Withdraw one of the publisher's own applications while it is waiting.
	 *
	 * One already withdrawn answers quietly, so a retry is never refused.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param string $application_id Application identifier.
	 * @return array<string,mixed> The form after the change, with the `application`.
	 * @throws Domain_Error When the application is not theirs or was already answered.
	 */
	public static function withdraw( string $participant_id, string $application_id ): array {
		$participant_id = Input::id( $participant_id, 'participantId' );
		$application_id = Input::id( $application_id, 'applicationId' );
		Db::transaction(
			static function () use ( $participant_id, $application_id ): void {
				// The same order as apply(): the publisher first, then the application.
				Participants::lock_for_self_service( $participant_id );
				$row = self::locked_row( $application_id );
				if ( null === $row || $participant_id !== (string) $row['participant_id'] ) {
					throw new Domain_Error( 'Application not found.', 404, 'not_found' );
				}
				$status = (string) $row['status'];
				if ( 'withdrawn' === $status ) {
					return;
				}
				if ( 'open' !== $status ) {
					throw new Domain_Error( 'This application has already been answered.', 409, 'auxiliary_pioneer_not_open' );
				}
				self::resolve_open_row( $application_id, 'withdrawn', null );
				Security::require_audit(
					'auxiliary_pioneer.withdraw',
					'auxiliary_pioneer_application',
					$application_id,
					null,
					'success',
					array(
						'month' => (int) $row['month'],
						'year'  => (int) $row['year'],
					)
				);
			}
		);
		return self::overview_with_application( $participant_id, $application_id );
	}

	/**
	 * The approvers' lists: applications waiting for an answer, oldest first,
	 * and those answered in the last RECENT_DAYS days, newest answer first.
	 *
	 * @return array<string,mixed>
	 * @throws Domain_Error When the account does not answer applications.
	 */
	public static function applications(): array {
		self::require_decider();
		return self::lists();
	}

	/**
	 * Approve or decline one waiting application.
	 *
	 * Answering the same way twice is quiet, so a retry is never refused. The
	 * account is read again under the access lock, and nobody answers the
	 * application of the publisher linked to their own account. Approving
	 * reads the applicant's record again and refuses someone who may no
	 * longer auxiliary pioneer, and a month that is over; "Not approved"
	 * stays possible. For an application that asked for continuous service
	 * the answer says what happened to "Continuous auxiliary pioneer" on the
	 * record: `continuousSet` true when it is ticked now (the approved month
	 * has begun), `continuousPending` true when the daily job will tick it
	 * when that month starts, and `continuousSet` false when the record does
	 * not hold it.
	 *
	 * @param string $application_id Application identifier.
	 * @param bool   $approve        True to approve, false to decline.
	 * @return array<string,mixed> The lists after the change, with the `application`.
	 * @throws Domain_Error When the account may not answer, the application is missing, their own or no longer waiting, or it can no longer be approved.
	 */
	public static function decide( string $application_id, bool $approve ): array {
		$application_id = Input::id( $application_id, 'applicationId' );
		return Access::with_provisioning_lock(
			static function () use ( $application_id, $approve ): array {
				self::require_decider();
				$continuous  = Db::transaction( static fn (): ?string => self::decide_locked( $application_id, $approve ) );
				$answer      = self::lists();
				$application = self::approver_rows( 'a.id = %s', array( $application_id ), 'a.id', 1 );
				if ( array() === $application ) {
					throw new \RuntimeException( 'The answered application could not be read.' );
				}
				$answer['application'] = self::shape_for_approver( $application[0], true, User_Display_Names::by_ids( array( (int) ( $application[0]['resolved_by'] ?? 0 ) ) ) );
				if ( 'pending' === $continuous ) {
					$answer['continuousPending'] = true;
				} elseif ( null !== $continuous ) {
					$answer['continuousSet'] = 'set' === $continuous;
				}
				return $answer;
			}
		);
	}

	/**
	 * How many applications are waiting for an answer: open ones for this
	 * month (the congregation's) or a later one, like the approvers' list.
	 *
	 * @throws \RuntimeException When the count cannot be read safely.
	 */
	public static function open_count(): int {
		global $wpdb;
		Db::clear_error();
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'open' AND (year * 100 + month) >= %d", Tables::name( 'auxiliary_pioneer_applications' ), self::current_period_code() ) );
		if ( Db::has_error() || ! is_numeric( $count ) ) {
			throw new \RuntimeException( 'The applications could not be counted safely.' );
		}
		return (int) $count;
	}

	/**
	 * The approved auxiliary pioneer months of some publishers, among some months.
	 *
	 * @param string[]                             $participant_ids Publisher identifiers.
	 * @param array<int,array{month:int,year:int}> $periods         Months to look at.
	 * @return array<string,array<string,true>> Approved months as 'YYYY-MM', by publisher.
	 * @throws \RuntimeException When the applications cannot be read safely.
	 */
	public static function approved_periods( array $participant_ids, array $periods ): array {
		global $wpdb;
		if ( array() === $participant_ids || array() === $periods ) {
			return array();
		}
		$ids_in       = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$periods_in   = implode( ',', array_fill( 0, count( $periods ), '%d' ) );
		$period_codes = array_map( static fn ( array $period ): int => $period['year'] * 100 + $period['month'], $periods );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; both lists contain counted placeholder tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT participant_id, year, month FROM %i WHERE status = 'approved' AND participant_id IN ({$ids_in}) AND (year * 100 + month) IN ({$periods_in}) LIMIT %d",
				Tables::name( 'auxiliary_pioneer_applications' ),
				...array_merge( $participant_ids, $period_codes, array( self::MONTH_LIST_LIMIT ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Approved auxiliary pioneer months could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[ (string) $row['participant_id'] ][ sprintf( '%04d-%02d', (int) $row['year'], (int) $row['month'] ) ] = true;
			}
		}
		return $out;
	}

	/**
	 * The month from which each of some publishers serves continuously by an
	 * approved application: the latest approved application that asked for it
	 * and was dealt with (`continuous_applied_at`). Someone whose record was
	 * ticked by hand in WordPress has no such application and is left out.
	 *
	 * The tick on the record is per person, not per month, and it is set on the
	 * first day of the approved month: the very day the month before falls due.
	 * The report form uses this month so that it does not tick "Auxiliary
	 * pioneer" for a month before the service began.
	 *
	 * @param string[] $participant_ids Publisher identifiers.
	 * @return array<string,int> First continuous month as year * 100 + month, by publisher.
	 * @throws \RuntimeException When the applications cannot be read safely.
	 */
	public static function continuous_since( array $participant_ids ): array {
		global $wpdb;
		if ( array() === $participant_ids ) {
			return array();
		}
		$ids_in = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $ids_in contains counted %s tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT participant_id, MAX(year * 100 + month) AS period FROM %i WHERE status = 'approved' AND continuous = 1 AND continuous_applied_at IS NOT NULL AND participant_id IN ({$ids_in}) GROUP BY participant_id",
				Tables::name( 'auxiliary_pioneer_applications' ),
				...$participant_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Continuous auxiliary pioneer months could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && is_numeric( $row['period'] ?? null ) ) {
				$out[ (string) $row['participant_id'] ] = (int) $row['period'];
			}
		}
		return $out;
	}

	/**
	 * The publishers with an approved application for one month.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array<string,true> Keyed by publisher identifier.
	 * @throws \RuntimeException When the applications cannot be read safely.
	 */
	public static function approved_for_month( int $month, int $year ): array {
		global $wpdb;
		Db::clear_error();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT participant_id FROM %i WHERE year = %d AND month = %d AND status = 'approved' LIMIT %d",
				Tables::name( 'auxiliary_pioneer_applications' ),
				$year,
				$month,
				self::MONTH_LIST_LIMIT
			)
		);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new \RuntimeException( 'Approved auxiliary pioneer months could not be read safely.' );
		}
		return array_fill_keys( array_map( 'strval', $ids ), true );
	}

	/**
	 * Drop every application of a deleted publisher.
	 *
	 * Runs inside the caller's transaction.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @throws \RuntimeException When the applications cannot be removed.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		Db::clear_error();
		$deleted = $wpdb->delete( Tables::name( 'auxiliary_pioneer_applications' ), array( 'participant_id' => $participant_id ), array( '%s' ) );
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'The auxiliary pioneer applications could not be removed.' );
		}
	}

	/**
	 * Delete applications two years after they were answered or withdrawn,
	 * and ones nobody answered two years after they were sent.
	 *
	 * @throws \RuntimeException When the cleanup query fails.
	 */
	public static function purge_retention(): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', current_datetime()->getTimestamp() - self::RETENTION_DAYS * DAY_IN_SECONDS );
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE (resolved_at IS NOT NULL AND resolved_at < %s) OR (status = 'open' AND created_at < %s)",
				Tables::name( 'auxiliary_pioneer_applications' ),
				$cutoff,
				$cutoff
			)
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Old auxiliary pioneer applications could not be removed.' );
		}
	}

	/**
	 * Close the applications nobody answered whose month is over, as
	 * withdrawn. Each is audited and nobody is told: the applicant can no
	 * longer see it, and it must not wait on the approvers' list for good.
	 *
	 * @return int How many were closed.
	 * @phpstan-impure Reads and changes stored applications; the count differs from run to run.
	 * @throws \RuntimeException When the applications cannot be read or closed safely.
	 */
	public static function close_lapsed(): int {
		global $wpdb;
		Db::clear_error();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE status = 'open' AND (year * 100 + month) < %d ORDER BY created_at, id LIMIT %d",
				Tables::name( 'auxiliary_pioneer_applications' ),
				self::current_period_code(),
				self::DAILY_BATCH_LIMIT
			)
		);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new \RuntimeException( 'Lapsed auxiliary pioneer applications could not be read safely.' );
		}
		$closed = 0;
		foreach ( $ids as $id ) {
			$closed += Db::transaction(
				static function () use ( $id ): int {
					$row = self::locked_row( (string) $id );
					// Read again under the lock: it may have been answered or withdrawn meanwhile.
					if ( null === $row || 'open' !== (string) $row['status'] || (int) $row['year'] * 100 + (int) $row['month'] >= self::current_period_code() ) {
						return 0;
					}
					self::resolve_open_row( (string) $id, 'withdrawn', null );
					Security::require_audit(
						'auxiliary_pioneer.lapse',
						'auxiliary_pioneer_application',
						(string) $id,
						null,
						'success',
						array(
							'month' => (int) $row['month'],
							'year'  => (int) $row['year'],
						)
					);
					return 1;
				}
			);
		}
		return $closed;
	}

	/**
	 * Tick "Continuous auxiliary pioneer" for the approved applications that
	 * asked for it and whose month has begun, by the same rules as at
	 * approval. Each application is handled once: when the record does not
	 * allow the tick on that day, it is left for WordPress.
	 *
	 * @return int How many records were ticked.
	 * @phpstan-impure Reads and changes stored applications and records; the count differs from run to run.
	 * @throws \RuntimeException When the applications or a record cannot be read or changed safely.
	 */
	public static function apply_due_continuous(): int {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, participant_id FROM %i WHERE status = 'approved' AND continuous = 1 AND continuous_applied_at IS NULL AND (year * 100 + month) <= %d ORDER BY year, month, id LIMIT %d",
				Tables::name( 'auxiliary_pioneer_applications' ),
				self::current_period_code(),
				self::DAILY_BATCH_LIMIT
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Approved continuous auxiliary pioneer applications could not be read safely.' );
		}
		$ticked = 0;
		foreach ( $rows as $due ) {
			$application_id = (string) ( $due['id'] ?? '' );
			$participant_id = (string) ( $due['participant_id'] ?? '' );
			if ( '' === $application_id || '' === $participant_id ) {
				continue;
			}
			$ticked += Db::transaction(
				static function () use ( $application_id, $participant_id ): int {
					// The same order as every other change: the person first, then the application.
					$person = self::locked_person( $participant_id );
					$row    = self::locked_row( $application_id );
					if (
						null === $row
						|| 'approved' !== (string) $row['status']
						|| 1 !== (int) $row['continuous']
						|| ! empty( $row['continuous_applied_at'] )
						|| (int) $row['year'] * 100 + (int) $row['month'] > self::current_period_code()
					) {
						return 0;
					}
					$already = null !== $person && 1 === (int) ( $person['is_continuous_auxiliary'] ?? 0 );
					$set     = null !== $person && self::set_continuous( $person, (int) $row['year'] * 100 + (int) $row['month'] );
					self::mark_continuous_applied( $application_id );
					return $set && ! $already ? 1 : 0;
				}
			);
		}
		return $ticked;
	}

	/**
	 * The months that can be applied for today, in the congregation's time:
	 * this month up to its 7th day, then next month.
	 *
	 * @return list<array{year:int,month:int}>
	 */
	public static function offered_months(): array {
		$today = current_datetime();
		$out   = array();
		if ( (int) $today->format( 'j' ) <= self::CURRENT_MONTH_LAST_DAY ) {
			$out[] = array(
				'year'  => (int) $today->format( 'Y' ),
				'month' => (int) $today->format( 'n' ),
			);
		}
		$next  = $today->modify( 'first day of next month' );
		$out[] = array(
			'year'  => (int) $next->format( 'Y' ),
			'month' => (int) $next->format( 'n' ),
		);
		return $out;
	}

	/**
	 * Why a publisher cannot apply, or null when they can.
	 *
	 * @param array<string,mixed> $person Participant row.
	 */
	private static function ineligible_reason( array $person ): ?string {
		$leave_date = (string) ( $person['leave_date'] ?? '' );
		if ( 1 !== (int) ( $person['active'] ?? 0 ) || ( '' !== $leave_date && $leave_date < Input::today() ) ) {
			return 'not_active';
		}
		if ( 1 !== (int) ( $person['is_baptized'] ?? 1 ) ) {
			return 'not_baptized';
		}
		if ( 'none' !== (string) ( $person['pioneer_status'] ?? 'none' ) ) {
			return 'already_pioneer';
		}
		if ( 1 === (int) ( $person['is_continuous_auxiliary'] ?? 0 ) ) {
			return 'already_continuous';
		}
		return null;
	}

	/**
	 * The sentence shown when an application is refused for that reason.
	 *
	 * @param string $reason One of REASONS.
	 */
	private static function reason_message( string $reason ): string {
		return match ( $reason ) {
			'not_baptized'       => 'Only baptized publishers can apply to auxiliary pioneer.',
			'already_pioneer'    => 'You are already a pioneer, so you do not need to apply.',
			'already_continuous' => 'You are already a continuous auxiliary pioneer, so you do not need to apply.',
			default              => 'Only current publishers can apply to auxiliary pioneer.',
		};
	}

	/**
	 * The sentence an approver reads when an application can no longer be
	 * approved for that reason.
	 *
	 * @param string $reason One of REASONS, never `already_continuous`.
	 */
	private static function approver_reason_message( string $reason ): string {
		return match ( $reason ) {
			'not_baptized'    => 'This application cannot be approved: the person is not a baptized publisher.',
			'already_pioneer' => 'This application cannot be approved: the person is now a pioneer.',
			default           => 'This application cannot be approved: the person is no longer a current publisher.',
		};
	}

	/** This month in the congregation's time, as year * 100 + month. */
	public static function current_period_code(): int {
		$today = current_datetime();
		return (int) $today->format( 'Y' ) * 100 + (int) $today->format( 'n' );
	}

	/**
	 * How many applications a publisher has for some months: all of them,
	 * and the waiting or approved ones that cover the month.
	 *
	 * @param string                               $participant_id The publisher.
	 * @param array<int,array{year:int,month:int}> $periods        Months to look at.
	 * @return array<int,array{total:int,covering:int}> By year * 100 + month; a month with none is left out.
	 * @throws \RuntimeException When the applications cannot be counted safely.
	 */
	private static function month_counts( string $participant_id, array $periods ): array {
		global $wpdb;
		if ( array() === $periods ) {
			return array();
		}
		$periods_in   = implode( ',', array_fill( 0, count( $periods ), '%d' ) );
		$period_codes = array_map( static fn ( array $period ): int => $period['year'] * 100 + $period['month'], array_values( $periods ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; the list contains counted placeholder tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT year, month, COUNT(*) AS total, SUM(CASE WHEN status IN ('open','approved') THEN 1 ELSE 0 END) AS covering FROM %i WHERE participant_id = %s AND (year * 100 + month) IN ({$periods_in}) GROUP BY year, month",
				Tables::name( 'auxiliary_pioneer_applications' ),
				$participant_id,
				...$period_codes
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The applications could not be counted safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['year'] * 100 + (int) $row['month'] ] = array(
					'total'    => (int) $row['total'],
					'covering' => (int) $row['covering'],
				);
			}
		}
		return $out;
	}

	/**
	 * The publisher's applications for last month and later, latest month first.
	 *
	 * @param string $participant_id The publisher.
	 * @return list<array{id:string,year:int,month:int,continuous:bool,status:string,createdAt:string,resolvedAt:?string}>
	 * @throws \RuntimeException When the applications cannot be read safely.
	 */
	private static function own_applications( string $participant_id ): array {
		global $wpdb;
		$since = current_datetime()->modify( 'first day of last month' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, year, month, continuous, status, created_at, resolved_at FROM %i WHERE participant_id = %s AND (year * 100 + month) >= %d ORDER BY year DESC, month DESC, created_at DESC, id DESC LIMIT %d',
				Tables::name( 'auxiliary_pioneer_applications' ),
				$participant_id,
				(int) $since->format( 'Y' ) * 100 + (int) $since->format( 'n' ),
				self::OWN_LIST_LIMIT
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The applications could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = self::shape_own( self::valid_row( $row ) );
		}
		return $out;
	}

	/**
	 * The form after a change, with the application that was sent or withdrawn.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param string $application_id Application identifier.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the application cannot be read.
	 */
	private static function overview_with_application( string $participant_id, string $application_id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, year, month, continuous, status, created_at, resolved_at FROM %i WHERE id = %s AND participant_id = %s',
				Tables::name( 'auxiliary_pioneer_applications' ),
				$application_id,
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			throw new \RuntimeException( 'The application could not be read.' );
		}
		return self::overview( $participant_id ) + array( 'application' => self::shape_own( self::valid_row( $row ) ) );
	}

	/**
	 * Check a stored application before it is shown.
	 *
	 * @param mixed $row Stored row.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the row is not a valid application.
	 */
	private static function valid_row( mixed $row ): array {
		if (
			! is_array( $row )
			|| '' === (string) ( $row['id'] ?? '' )
			|| ! in_array( (string) ( $row['status'] ?? '' ), self::STATUSES, true )
			|| (int) ( $row['month'] ?? 0 ) < 1
			|| (int) ( $row['month'] ?? 0 ) > 12
			|| (int) ( $row['year'] ?? 0 ) < 2000
			|| '' === (string) ( $row['created_at'] ?? '' )
		) {
			throw new \RuntimeException( 'A stored auxiliary pioneer application is invalid.' );
		}
		return $row;
	}

	/**
	 * Shape an application for the publisher who sent it.
	 *
	 * @param array<string,mixed> $row Valid stored row.
	 * @return array{id:string,year:int,month:int,continuous:bool,status:string,createdAt:string,resolvedAt:?string}
	 */
	private static function shape_own( array $row ): array {
		return array(
			'id'         => (string) $row['id'],
			'year'       => (int) $row['year'],
			'month'      => (int) $row['month'],
			'continuous' => 1 === (int) $row['continuous'],
			'status'     => (string) $row['status'],
			'createdAt'  => self::iso_utc( (string) $row['created_at'] ),
			'resolvedAt' => empty( $row['resolved_at'] ) ? null : self::iso_utc( (string) $row['resolved_at'] ),
		);
	}

	/**
	 * Both approver lists. A waiting application of the publisher linked to
	 * the reading account carries `own`: another approver must answer it.
	 *
	 * @return array<string,mixed>
	 */
	private static function lists(): array {
		// The waiting list holds this month and later only: an application whose month is over can no longer be approved, and the daily job closes it.
		$since  = gmdate( 'Y-m-d H:i:s', current_datetime()->getTimestamp() - self::RECENT_DAYS * DAY_IN_SECONDS );
		$open   = self::approver_rows( "a.status = 'open' AND (a.year * 100 + a.month) >= %d", array( self::current_period_code() ), 'a.created_at, a.id', self::OPEN_LIST_LIMIT );
		$own    = self::own_participant_id();
		$recent = self::approver_rows( "a.status IN ('approved','declined') AND a.resolved_at >= %s", array( $since ), 'a.resolved_at DESC, a.id', self::RECENT_LIST_LIMIT );
		$names  = User_Display_Names::by_ids( array_map( static fn ( array $row ): int => (int) ( $row['resolved_by'] ?? 0 ), $recent ) );
		return array(
			'contractVersion' => self::CONTRACT_VERSION,
			'recentDays'      => self::RECENT_DAYS,
			'open'            => array_map( static fn ( array $row ): array => self::shape_for_approver( $row, false, array(), $own ), $open ),
			'recent'          => array_map( static fn ( array $row ): array => self::shape_for_approver( $row, true, $names ), $recent ),
		);
	}

	/**
	 * Read applications with the applicant's name and group.
	 *
	 * @param string           $where A fixed condition on alias `a`, with placeholders for $args.
	 * @param array<int,mixed> $args  Values for the condition's placeholders.
	 * @param string           $order A fixed ORDER BY list.
	 * @param int              $limit Most rows to read.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the applications cannot be read safely.
	 */
	private static function approver_rows( string $where, array $args, string $order, int $limit ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where and $order are fixed fragments written in this class; every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.participant_id, a.year, a.month, a.continuous, a.status, a.created_at, a.resolved_at, a.resolved_by, p.first_name, p.last_name, g.label AS group_label FROM %i a LEFT JOIN %i p ON p.id = a.participant_id LEFT JOIN %i g ON g.id = p.group_id WHERE {$where} ORDER BY {$order} LIMIT %d",
				...array_merge(
					array( Tables::name( 'auxiliary_pioneer_applications' ), Tables::name( 'participants' ), Tables::name( 'groups' ) ),
					$args,
					array( $limit )
				)
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The applications could not be read safely.' );
		}
		return array_map( static fn ( mixed $row ): array => self::valid_row( $row ), array_values( $rows ) );
	}

	/**
	 * Shape an application for the people who answer it.
	 *
	 * @param array<string,mixed> $row      Valid stored row joined with the applicant.
	 * @param bool                $answered Whether to add the answer: status, when and by whom.
	 * @param array<int,string>   $names    Display names of the answering accounts, by user id.
	 * @param string|null         $own      The publisher linked to the reading account, to mark their waiting application.
	 * @return array<string,mixed>
	 */
	private static function shape_for_approver( array $row, bool $answered, array $names, ?string $own = null ): array {
		$name   = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
		$shaped = array(
			'id'            => (string) $row['id'],
			'participantId' => (string) $row['participant_id'],
			'displayName'   => '' === $name ? 'Unnamed publisher' : $name,
			'groupName'     => (string) ( $row['group_label'] ?? '' ),
			'year'          => (int) $row['year'],
			'month'         => (int) $row['month'],
			'continuous'    => 1 === (int) $row['continuous'],
			'createdAt'     => self::iso_utc( (string) $row['created_at'] ),
		);
		if ( $answered ) {
			$shaped['status']         = (string) $row['status'];
			$shaped['resolvedAt']     = empty( $row['resolved_at'] ) ? null : self::iso_utc( (string) $row['resolved_at'] );
			$shaped['resolvedByName'] = $names[ (int) ( $row['resolved_by'] ?? 0 ) ] ?? null;
		} elseif ( null !== $own && $own === $shaped['participantId'] ) {
			$shaped['own'] = true;
		}
		return $shaped;
	}

	/**
	 * Answer one application inside the caller's transaction.
	 *
	 * @param string $application_id Application identifier.
	 * @param bool   $approve        True to approve, false to decline.
	 * @return string|null What happened to "Continuous auxiliary pioneer": `set` (ticked now), `pending` (the daily job ticks it when the month starts), `not_set` (the record does not hold it), or null when the application did not ask for it or was declined.
	 * @throws Domain_Error When the application is missing, the approver's own, no longer waiting, or can no longer be approved.
	 * @throws \RuntimeException When the application or the applicant cannot be read safely.
	 */
	private static function decide_locked( string $application_id, bool $approve ): ?string {
		global $wpdb;
		$table = Tables::name( 'auxiliary_pioneer_applications' );
		Db::clear_error();
		$participant_id = $wpdb->get_var( $wpdb->prepare( 'SELECT participant_id FROM %i WHERE id = %s', $table, $application_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The application could not be read safely.' );
		}
		if ( ! is_string( $participant_id ) || '' === $participant_id ) {
			throw new Domain_Error( 'Application not found.', 404, 'not_found' );
		}
		// Nobody answers their own application, either way: a second person is always involved.
		if ( self::own_participant_id() === $participant_id ) {
			throw new Domain_Error( 'Another approver must answer your own application.', 403, 'auxiliary_pioneer_own_application' );
		}
		// The same order as the publisher's own changes: the person first, then the application.
		$person = self::locked_person( $participant_id );
		$row    = self::locked_row( $application_id );
		if ( null === $row || $participant_id !== (string) $row['participant_id'] ) {
			throw new Domain_Error( 'Application not found.', 404, 'not_found' );
		}
		$target     = $approve ? 'approved' : 'declined';
		$status     = (string) $row['status'];
		$continuous = $approve && 1 === (int) $row['continuous'];
		if ( $status === $target ) {
			// The same answer again, for example after an answer that never arrived.
			if ( ! $continuous ) {
				return null;
			}
			if ( empty( $row['continuous_applied_at'] ) ) {
				return 'pending';
			}
			return null !== $person && 1 === (int) ( $person['is_continuous_auxiliary'] ?? 0 ) ? 'set' : 'not_set';
		}
		if ( 'open' !== $status ) {
			throw new Domain_Error( 'This application is no longer waiting for an answer.', 409, 'auxiliary_pioneer_not_open' );
		}
		$month   = (int) $row['month'];
		$year    = (int) $row['year'];
		$started = $year * 100 + $month <= self::current_period_code();
		if ( $approve ) {
			// The record and the calendar are read again now: weeks may have passed since the application was sent.
			if ( $year * 100 + $month < self::current_period_code() ) {
				throw new Domain_Error( 'This application cannot be approved: the month applied for is over.', 409, 'auxiliary_pioneer_month_passed' );
			}
			$reason = null === $person ? 'not_active' : self::ineligible_reason( $person );
			if ( null !== $reason && 'already_continuous' !== $reason ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( self::approver_reason_message( $reason ), 409, 'auxiliary_pioneer_not_eligible' );
			}
		}
		$user_id = get_current_user_id();
		self::resolve_open_row( $application_id, $target, $user_id > 0 ? $user_id : null );
		$outcome = null;
		if ( $continuous ) {
			if ( null !== $person && ( $started || 1 === (int) ( $person['is_continuous_auxiliary'] ?? 0 ) ) ) {
				// The approved month has begun, or the record is ticked already: nothing is left for later.
				$outcome = self::set_continuous( $person, $year * 100 + $month ) ? 'set' : 'not_set';
				self::mark_continuous_applied( $application_id );
			} else {
				// The flag is per person, not per month: ticking it before the month begins would mark earlier months too.
				$outcome = 'pending';
			}
		}
		Security::require_audit(
			$approve ? 'auxiliary_pioneer.approve' : 'auxiliary_pioneer.decline',
			'auxiliary_pioneer_application',
			$application_id,
			null,
			'success',
			array(
				'month' => $month,
				'year'  => $year,
			)
		);
		Db::after_commit(
			static function () use ( $participant_id, $month, $year, $approve ): void {
				Notifications::record_auxiliary_pioneer_decision( $participant_id, $month, $year, $approve );
			}
		);
		return $outcome;
	}

	/**
	 * Lock the applicant's record.
	 *
	 * @param string $participant_id The applicant.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the applicant cannot be read safely.
	 */
	private static function locked_person( string $participant_id ): ?array {
		global $wpdb;
		Db::clear_error();
		$person = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, group_id, active, leave_date, is_baptized, pioneer_status, is_continuous_auxiliary FROM %i WHERE id = %s FOR UPDATE',
				Tables::name( 'participants' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The applicant could not be read safely.' );
		}
		return is_array( $person ) ? $person : null;
	}

	/**
	 * Note that an approved application's wish to serve continuously was
	 * dealt with, so the daily job does not look at it again.
	 *
	 * @param string $application_id Application identifier.
	 * @throws \RuntimeException When the note cannot be saved.
	 */
	private static function mark_continuous_applied( string $application_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'auxiliary_pioneer_applications' ),
				array( 'continuous_applied_at' => Input::now() ),
				array(
					'id'         => $application_id,
					'status'     => 'approved',
					'continuous' => 1,
				),
				array( '%s' ),
				array( '%s', '%s', '%d' )
			),
			'The application could not be updated.'
		);
	}

	/**
	 * The publisher linked to the current WordPress account, or null.
	 *
	 * @throws \RuntimeException When the link cannot be read safely.
	 */
	private static function own_participant_id(): ?string {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return null;
		}
		$link = User_Links::for_user( $user_id );
		$id   = is_array( $link ) ? (string) ( $link['participantId'] ?? '' ) : '';
		return '' === $id ? null : $id;
	}

	/**
	 * Tick "Continuous auxiliary pioneer" on an approved applicant's record,
	 * by the rules WordPress applies there: a current, baptized publisher
	 * who is not a regular or special pioneer or field missionary.
	 *
	 * The month the continuous service begins is stored with the tick
	 * (`continuous_auxiliary_since`): Pioneer hours opens the months from it. A
	 * record that is ticked already keeps the start it has.
	 *
	 * @param array<string,mixed> $person Locked participant row.
	 * @param int                 $since  The approved month, as year * 100 + month.
	 * @return bool Whether the tick is set now.
	 */
	private static function set_continuous( array $person, int $since ): bool {
		global $wpdb;
		if ( 1 === (int) ( $person['is_continuous_auxiliary'] ?? 0 ) ) {
			return true;
		}
		$reason = self::ineligible_reason( $person );
		if ( null !== $reason ) {
			return false;
		}
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'participants' ),
				array(
					'is_continuous_auxiliary'    => 1,
					'continuous_auxiliary_since' => min( $since, self::current_period_code() ),
					'updated_at'                 => Input::now(),
				),
				array( 'id' => (string) $person['id'] ),
				array( '%d', '%d', '%s' ),
				array( '%s' )
			),
			'The publisher record could not be updated.'
		);
		$group_id = (int) ( $person['group_id'] ?? 0 );
		Security::require_audit(
			'participant.update',
			'participant',
			(string) $person['id'],
			$group_id > 0 ? $group_id : null,
			'success',
			array(
				'updated_fields' => array( 'isContinuousAuxiliary' ),
				'source'         => 'auxiliary-pioneer-approval',
			)
		);
		return true;
	}

	/**
	 * Move one application out of `open`, and only out of `open`.
	 *
	 * @param string   $application_id Application identifier.
	 * @param string   $status         New status.
	 * @param int|null $resolved_by    Answering WordPress account, or null when the publisher withdrew.
	 * @throws Domain_Error When the application changed meanwhile.
	 * @throws \RuntimeException When the change cannot be saved safely.
	 */
	private static function resolve_open_row( string $application_id, string $status, ?int $resolved_by ): void {
		global $wpdb;
		Db::clear_error();
		$updated = $wpdb->update(
			Tables::name( 'auxiliary_pioneer_applications' ),
			array(
				'status'      => $status,
				'resolved_at' => Input::now(),
				'resolved_by' => $resolved_by,
			),
			array(
				'id'     => $application_id,
				'status' => 'open',
			)
		);
		if ( Db::has_error() || 1 !== $updated ) {
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The application could not be saved safely.' );
			}
			throw new Domain_Error( 'The application changed while it was being answered.', 409, 'auxiliary_pioneer_changed' );
		}
	}

	/**
	 * Lock one application row.
	 *
	 * @param string $application_id Application identifier.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the application cannot be read safely.
	 */
	private static function locked_row( string $application_id ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, participant_id, year, month, continuous, status, continuous_applied_at FROM %i WHERE id = %s FOR UPDATE',
				Tables::name( 'auxiliary_pioneer_applications' ),
				$application_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The application could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Require an account that answers applications.
	 *
	 * @throws Domain_Error When the account may not (403 auxiliary_pioneer_forbidden).
	 */
	private static function require_decider(): void {
		if ( ! self::can_decide_current_user() ) {
			throw new Domain_Error( 'Only the Coordinator, Secretary or Service Overseer can answer auxiliary pioneer applications.', 403, 'auxiliary_pioneer_forbidden' );
		}
	}

	/**
	 * The publishers linked to the accounts that answer applications, to tell
	 * them one is waiting. Empty when they cannot be read: an application is
	 * never refused because nobody could be told.
	 *
	 * @return list<string>
	 */
	private static function decider_participant_ids(): array {
		try {
			return User_Links::publishers_of_roles(
				array( Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY, Capabilities::ROLE_SERVICE_OVERSEER ),
				static fn ( \WP_User $user ): bool => null !== Capabilities::exact_messaging_role( $user )
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'auxiliary_pioneer', 'approvers_unreadable' );
			return array();
		}
	}

	/**
	 * Convert a stored UTC MySQL datetime into ISO-8601 UTC.
	 *
	 * @param string $value MySQL UTC datetime.
	 */
	private static function iso_utc( string $value ): string {
		$time = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return false === $time ? $value : $time->format( 'Y-m-d\TH:i:s\Z' );
	}
}
