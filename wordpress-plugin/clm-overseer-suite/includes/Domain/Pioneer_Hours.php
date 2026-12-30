<?php
/**
 * A regular or auxiliary pioneer's own day-by-day hours.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A regular pioneer keeps their hours day by day on their own connected
 * device, to see how the service year is going. One entry per day: time in
 * the ministry, credit time, and an optional short note. Credit time is for
 * an approved assignment, so a day with credit also says which kind of
 * assignment it was, from a short closed list. The credit time of one
 * calendar month can be at most 55 hours; time in the ministry has no such
 * limit.
 *
 * A current publisher whose record says "Regular pioneer" has it for the
 * whole service year. A current publisher who is not a pioneer has it for
 * the months they are approved to auxiliary pioneer (an approved application,
 * or continuous auxiliary service from the month it began): time in the
 * ministry only, no credit time, and a goal of 30 or 15 hours for each
 * month. A month that is no longer approved but still holds their own time
 * can be read and its days deleted, and nothing else. A special pioneer or a
 * field missionary keeps the whole service year too, with credit time, but
 * has no goal: they see totals only, and the 55-hour limit, which goes with a
 * regular pioneer's goal, is not theirs. Everyone else is told they are not
 * eligible and nothing else. The log is the pioneer's own: only the device's own
 * publisher is ever read or written, nobody can keep it for someone else,
 * and no WordPress screen, administrator, group leader or export reads it.
 * It never changes the monthly field service report.
 *
 * Apps from before plugin 0.1.269 know only the regular pioneer's answer,
 * so the auxiliary one is given only to a client that asks for it
 * (`auxiliary=1` on GET /pioneer-hours), and GET /me announces it under its
 * own key. The same goes for the answer without a goal (`totals=1`).
 *
 * The current service year (1 September to 31 August) and the one before
 * can be read and changed, up to the congregation's today. Older entries are
 * deleted by the daily job, and all of a person's entries go when the person
 * is deleted. The note is encrypted for its row.
 */
final class Pioneer_Hours {
	public const CONTRACT_VERSION = 1;

	/** The hour requirement of a regular pioneer for a service year. */
	public const YEAR_GOAL_HOURS = 600;

	/** The hours a regular pioneer plans for each month. */
	public const MONTH_GOAL_HOURS = 50;

	/** The default monthly hour goal for an approved auxiliary pioneer. */
	public const AUXILIARY_MONTH_GOAL_HOURS = 30;

	/** Selectable monthly hour goals for an approved auxiliary pioneer (Memorial, CO visit, special or convention campaigns). */
	public const AUXILIARY_MONTH_GOAL_OPTIONS = array( 30, 15 );

	/** The key a saved monthly goal carries. */
	public const GOAL_INPUT_KEYS = array( 'goalHours' );

	/**
	 * Most hours of credit time the days of one calendar month can hold
	 * together, whatever the assignments. Time in the ministry is not limited.
	 */
	public const MONTH_CREDIT_LIMIT_HOURS = 55;

	/** Most minutes one day's time, or one day's credit, can hold. */
	public const MAX_MINUTES = 1440;

	/** Most characters in the optional note. */
	public const NOTE_MAX_LENGTH = 190;

	/**
	 * The keys a saved day may carry. `creditKind` is needed only with credit
	 * time; the other three are always required.
	 */
	public const INPUT_KEYS = array( 'minutes', 'creditMinutes', 'creditKind', 'note' );

	/**
	 * The keys a carry-forward request carries: the source calendar month, and
	 * `separateCredit` true from an app that reports credit hours in their own
	 * box. See carry_forward().
	 */
	public const CARRY_FORWARD_INPUT_KEYS = array( 'year', 'month', 'separateCredit' );

	/** Whose hours have totals and no goal (participants.pioneer_status). */
	private const TOTALS_STATUSES = array( 'special', 'field_missionary' );

	/**
	 * The approved assignments credit time can be for, in the order the apps
	 * show them, each with its label. A closed list: the stored value is the
	 * key. The apps keep their own copy of the labels and show a kind they do
	 * not know as the last one.
	 */
	public const CREDIT_KINDS = array(
		'ldc'      => 'LDC (construction or maintenance)',
		'bethel'   => 'Bethel service',
		'assembly' => 'Assembly or convention work',
		'school'   => 'Theocratic school',
		'hlc'      => 'Hospital Liaison Committee',
		'other'    => 'Other approved assignment',
	);

	/**
	 * What a stored day with credit time answers with when its stored kind is
	 * missing or not one of the kinds above. Must be a key of CREDIT_KINDS.
	 */
	public const UNKNOWN_CREDIT_KIND = 'other';

	private const REQUIRED_KEYS = array( 'minutes', 'creditMinutes', 'note' );

	private const NOTE_PURPOSE = 'pioneer_hours.note';

	/** Two service years hold at most 731 days. */
	private const YEAR_ROW_LIMIT = 400;

	/**
	 * How a publisher may use Pioneer hours today: 'regular' for a current
	 * regular pioneer; 'totals' for a current special pioneer or field
	 * missionary; 'auxiliary' for a current publisher who is not a
	 * pioneer and has, in this or the previous service year, a month they are
	 * approved to auxiliary pioneer or a month that still holds their own
	 * time; null for everyone else.
	 *
	 * @param string $participant_id Publisher identifier, or '' for none.
	 * @return 'regular'|'totals'|'auxiliary'|null
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	public static function access_mode( string $participant_id ): ?string {
		$row = self::participant_row( $participant_id );
		if ( null === $row ) {
			return null;
		}
		$status = (string) ( $row['pioneer_status'] ?? '' );
		if ( 'regular' === $status ) {
			return 'regular';
		}
		if ( in_array( $status, self::TOTALS_STATUSES, true ) ) {
			return 'totals';
		}
		if ( 'none' !== $status ) {
			return null;
		}
		$participant_id = Input::id( $participant_id, 'participantId' );
		if ( array() !== self::auxiliary_approved_months( $participant_id, $row ) ) {
			return 'auxiliary';
		}
		return array() !== self::months_with_own_time( $participant_id ) ? 'auxiliary' : null;
	}

	/**
	 * One service year of the device's own pioneer hours.
	 *
	 * A regular pioneer always gets the full service year with credit hours,
	 * exactly as before plugin 0.1.269, whatever `$auxiliary` says. Someone
	 * who is not a regular pioneer gets `eligible: false` and nothing else,
	 * unless the client asked for the auxiliary answer: then an auxiliary
	 * pioneer gets the service year with `mode: "auxiliary"`. Its approved
	 * months carry time in the ministry only and the month's goal (30 or 15
	 * hours). A month that is no longer approved but still holds the person's
	 * own time is marked `readOnly: true` and keeps its entries; every other
	 * month is empty and `approved: false`.
	 *
	 * A special pioneer or field missionary gets `eligible: false` too, unless
	 * the client asked for the answer without a goal: the same full service
	 * year with credit hours, `mode: "totals"`, null goals and no
	 * `monthCreditLimitHours`.
	 *
	 * @param string $participant_id     The device's publisher.
	 * @param mixed  $service_year_input Service year; the current one when omitted.
	 * @param bool   $auxiliary          Whether the client can read the auxiliary answer.
	 * @param bool   $totals             Whether the client can read the answer without a goal.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the service year is not open for this pioneer.
	 */
	public static function overview( string $participant_id, mixed $service_year_input = null, bool $auxiliary = false, bool $totals = false ): array {
		$participant_id = Input::id( $participant_id, 'participantId' );
		$row            = self::participant_row( $participant_id );
		if ( null === $row ) {
			return array(
				'contractVersion' => self::CONTRACT_VERSION,
				'eligible'        => false,
			);
		}
		$status = (string) ( $row['pioneer_status'] ?? '' );
		// An older app cannot read the auxiliary answer, or the one without a goal, and never asks for it.
		$no_goal = in_array( $status, self::TOTALS_STATUSES, true );
		if ( 'regular' !== $status && ! ( 'none' === $status && $auxiliary ) && ! ( $no_goal && $totals ) ) {
			return array(
				'contractVersion' => self::CONTRACT_VERSION,
				'eligible'        => false,
			);
		}
		$current = Publisher_Records::current_service_year();
		if ( 'regular' === $status || $no_goal ) {
			$service_year = null === $service_year_input || '' === $service_year_input
				? $current
				: Input::integer( $service_year_input, 2000, 2200, 'serviceYear' );
			if ( $service_year !== $current && $service_year !== $current - 1 ) {
				throw new Domain_Error( 'Pioneer hours are kept for this service year and the last one only.', 400, 'pioneer_hours_year_out_of_range' );
			}
			$months = self::months( $participant_id, $service_year );
			if ( $no_goal ) {
				return array(
					'contractVersion'    => self::CONTRACT_VERSION,
					'eligible'           => true,
					'mode'               => 'totals',
					'serviceYear'        => $service_year,
					'serviceYears'       => array( $current, $current - 1 ),
					'yearGoalHours'      => null,
					'monthGoalHours'     => null,
					'allowCredit'        => true,
					'creditKinds'        => self::credit_kinds(),
					'today'              => Input::today(),
					'months'             => $months,
					'totalMinutes'       => array_sum( array_column( $months, 'minutes' ) ),
					'totalCreditMinutes' => array_sum( array_column( $months, 'creditMinutes' ) ),
				);
			}
			return array(
				'contractVersion'       => self::CONTRACT_VERSION,
				'eligible'              => true,
				'serviceYear'           => $service_year,
				'serviceYears'          => array( $current, $current - 1 ),
				'yearGoalHours'         => self::YEAR_GOAL_HOURS,
				'monthGoalHours'        => self::MONTH_GOAL_HOURS,
				'monthCreditLimitHours' => self::MONTH_CREDIT_LIMIT_HOURS,
				'creditKinds'           => self::credit_kinds(),
				'today'                 => Input::today(),
				'months'                => $months,
				'totalMinutes'          => array_sum( array_column( $months, 'minutes' ) ),
				'totalCreditMinutes'    => array_sum( array_column( $months, 'creditMinutes' ) ),
			);
		}

		$approved = self::auxiliary_approved_months( $participant_id, $row );
		$open     = $approved + self::months_with_own_time( $participant_id );
		if ( array() === $open ) {
			return array(
				'contractVersion' => self::CONTRACT_VERSION,
				'eligible'        => false,
			);
		}
		$service_years = array();
		foreach ( array( $current, $current - 1 ) as $candidate_year ) {
			if ( self::has_month_in_year( $open, $candidate_year ) ) {
				$service_years[] = $candidate_year;
			}
		}
		$service_year = null === $service_year_input || '' === $service_year_input
			? $service_years[0]
			: Input::integer( $service_year_input, 2000, 2200, 'serviceYear' );
		if ( ! in_array( $service_year, $service_years, true ) ) {
			throw new Domain_Error( 'Pioneer hours are kept for this service year and the last one only.', 400, 'pioneer_hours_year_out_of_range' );
		}
		$months = self::auxiliary_months(
			self::months( $participant_id, $service_year ),
			$approved,
			self::month_goals( $participant_id, $service_year )
		);
		return array(
			'contractVersion'    => self::CONTRACT_VERSION,
			'eligible'           => true,
			'mode'               => 'auxiliary',
			'serviceYear'        => $service_year,
			'serviceYears'       => $service_years,
			'yearGoalHours'      => null,
			'monthGoalHours'     => self::AUXILIARY_MONTH_GOAL_HOURS,
			'monthGoalOptions'   => self::AUXILIARY_MONTH_GOAL_OPTIONS,
			'allowCredit'        => false,
			'today'              => Input::today(),
			'months'             => $months,
			'totalMinutes'       => array_sum( array_column( $months, 'minutes' ) ),
			'totalCreditMinutes' => 0,
		);
	}

	/**
	 * Save one day's entry, replacing what the day held.
	 *
	 * Sending the same day with the same values again writes nothing. A day
	 * that would bring its calendar month's credit time over the limit is
	 * refused; less credit time than the day held, or the same, is always
	 * accepted, also when the month is already over the limit. The
	 * caller holds the access lock (Mobile::as_connected_device()); the
	 * pioneer's row is locked here, so two of their devices are answered one
	 * at a time.
	 *
	 * @param string              $participant_id The device's publisher.
	 * @param string              $date           The day, Y-m-d.
	 * @param array<string,mixed> $input          `minutes`, `creditMinutes` and `note`, and `creditKind` when there is credit time.
	 * @return array<string,mixed> The changed month and the service year's totals.
	 * @throws Domain_Error When the person is not a regular pioneer, the day or the values are refused, or the month's credit time would pass the limit.
	 */
	public static function save( string $participant_id, string $date, array $input ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		Input::assert_exact_keys( $input, self::INPUT_KEYS, 'pioneer hours' );
		foreach ( self::REQUIRED_KEYS as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				throw new Domain_Error( 'A day needs minutes, creditMinutes and note.' );
			}
		}
		$date           = (string) Input::date( $date, 'date' );
		$minutes        = self::minutes_value( $input['minutes'], 'minutes' );
		$credit_minutes = self::minutes_value( $input['creditMinutes'], 'creditMinutes' );
		$note           = self::note_text( $input['note'] );
		if ( 0 === $minutes + $credit_minutes ) {
			// Someone who is not a pioneer has no credit hours to enter.
			$own     = self::participant_row( $participant_id );
			$message = null !== $own && 'none' === (string) ( $own['pioneer_status'] ?? '' )
				? 'Enter the hours for this day.'
				: 'Enter the hours or the credit hours for this day.';
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $message, 400, 'pioneer_hours_empty' );
		}
		$credit_kind = self::credit_kind_value( $input['creditKind'] ?? null, $credit_minutes );
		$changed     = Db::transaction(
			static function () use ( $wpdb, $participant_id, $date, $minutes, $credit_minutes, $credit_kind, $note ): array {
				$context      = self::lock_pioneer( $participant_id );
				$service_year = self::open_service_year( $date, true );
				if ( 'auxiliary' === $context['mode'] ) {
					if ( ! isset( $context['approved'][ substr( $date, 0, 7 ) ] ) ) {
						throw new Domain_Error( 'You can only enter hours for months you are approved to auxiliary pioneer.', 403, 'pioneer_hours_month_not_approved' );
					}
					if ( $credit_minutes > 0 || null !== $credit_kind ) {
						throw new Domain_Error( 'Auxiliary pioneers do not enter credit hours.', 400, 'pioneer_hours_credit_not_allowed' );
					}
				}
				$table    = Tables::name( 'pioneer_hours' );
				$existing = self::locked_entry( $participant_id, $date );
				$now      = Input::now();
				if ( 'regular' === $context['mode'] ) {
					self::assert_month_credit( $participant_id, $date, $credit_minutes, null === $existing ? 0 : (int) $existing['credit_minutes'] );
				}
				if ( null === $existing ) {
					$id = Input::uuid();
					Db::assert_write(
						$wpdb->insert(
							$table,
							array(
								'id'             => $id,
								'participant_id' => $participant_id,
								'service_date'   => $date,
								'minutes'        => $minutes,
								'credit_minutes' => $credit_minutes,
								'credit_kind'    => $credit_kind,
								'note_encrypted' => self::encrypted_note( $note, $id ),
								'created_at'     => $now,
								'updated_at'     => $now,
							),
							array( '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
						),
						'The pioneer hours could not be saved.'
					);
				} else {
					$id         = (string) $existing['id'];
					$auxiliary  = 'auxiliary' === $context['mode'];
					$same_entry = (int) $existing['minutes'] === $minutes && self::decrypted_note( $existing ) === $note;
					// Credit time kept from when the person was a regular pioneer is not shown in
					// auxiliary mode, so a save there neither compares nor changes it.
					if (
						$same_entry
						&& (
							$auxiliary
							|| (
								(int) $existing['credit_minutes'] === $credit_minutes
								&& ( $existing['credit_kind'] ?? null ) === $credit_kind
							)
						)
					) {
						// The same day again, for example after an answer that never arrived.
						return array(
							'serviceYear' => $service_year,
							'context'     => $context,
						);
					}
					Db::assert_write(
						$auxiliary
							? $wpdb->update(
								$table,
								array(
									'minutes'        => $minutes,
									'note_encrypted' => self::encrypted_note( $note, $id ),
									'updated_at'     => $now,
								),
								array( 'id' => $id ),
								array( '%d', '%s', '%s' ),
								array( '%s' )
							)
							: $wpdb->update(
								$table,
								array(
									'minutes'        => $minutes,
									'credit_minutes' => $credit_minutes,
									'credit_kind'    => $credit_kind,
									'note_encrypted' => self::encrypted_note( $note, $id ),
									'updated_at'     => $now,
								),
								array( 'id' => $id ),
								array( '%d', '%d', '%s', '%s', '%s' ),
								array( '%s' )
							),
						'The pioneer hours could not be saved.'
					);
				}
				// No day, hours, assignment or note: the audit trail says only that the pioneer changed their own log.
				Security::require_audit( 'pioneer_hours.save', 'pioneer_hours', $participant_id, null, 'success', array( 'source' => 'participant-app' ) );
				return array(
					'serviceYear' => $service_year,
					'context'     => $context,
				);
			}
		);
		return self::changed_month( $participant_id, $changed['serviceYear'], $date, $changed['context'] );
	}

	/**
	 * Delete one day's entry. A day with no entry answers the same way.
	 *
	 * An auxiliary pioneer can delete a day in an approved month, and a day
	 * that holds their own time in a month that is no longer approved; any
	 * other day of a month that is not approved is refused. A day that also
	 * holds credit time from when they were a regular pioneer keeps its row:
	 * only the time in the ministry and the note are cleared.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param string $date           The day, Y-m-d.
	 * @return array<string,mixed> The changed month and the service year's totals.
	 * @throws Domain_Error When the person is not eligible, the month is not approved, or the day is outside the two service years.
	 */
	public static function delete( string $participant_id, string $date ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$date           = (string) Input::date( $date, 'date' );
		$changed        = Db::transaction(
			static function () use ( $wpdb, $participant_id, $date ): array {
				$context      = self::lock_pioneer( $participant_id );
				$service_year = self::open_service_year( $date, false );
				$auxiliary    = 'auxiliary' === $context['mode'];
				$existing     = self::locked_entry( $participant_id, $date );
				if (
					$auxiliary
					&& ! isset( $context['approved'][ substr( $date, 0, 7 ) ] )
					&& ( null === $existing || (int) $existing['minutes'] <= 0 )
				) {
					throw new Domain_Error( 'You can only enter hours for months you are approved to auxiliary pioneer.', 403, 'pioneer_hours_month_not_approved' );
				}
				$unchanged = array(
					'serviceYear' => $service_year,
					'context'     => $context,
				);
				if ( null === $existing ) {
					return $unchanged;
				}
				if ( $auxiliary && (int) $existing['credit_minutes'] > 0 ) {
					// Credit time from when the person was a regular pioneer stays; only what auxiliary mode shows goes.
					if ( 0 === (int) $existing['minutes'] && '' === (string) ( $existing['note_encrypted'] ?? '' ) ) {
						return $unchanged;
					}
					Db::assert_write(
						$wpdb->update(
							Tables::name( 'pioneer_hours' ),
							array(
								'minutes'        => 0,
								'note_encrypted' => null,
								'updated_at'     => Input::now(),
							),
							array( 'id' => (string) $existing['id'] ),
							array( '%d', '%s', '%s' ),
							array( '%s' )
						),
						'The pioneer hours could not be deleted.'
					);
				} else {
					Db::clear_error();
					$deleted = $wpdb->delete( Tables::name( 'pioneer_hours' ), array( 'id' => (string) $existing['id'] ), array( '%s' ) );
					if ( false === $deleted || Db::has_error() ) {
						throw new \RuntimeException( 'The pioneer hours could not be deleted.' );
					}
				}
				Security::require_audit( 'pioneer_hours.delete', 'pioneer_hours', $participant_id, null, 'success', array( 'source' => 'participant-app' ) );
				return array(
					'serviceYear' => $service_year,
					'context'     => $context,
				);
			}
		);
		return self::changed_month( $participant_id, $changed['serviceYear'], $date, $changed['context'] );
	}

	/**
	 * Choose the monthly hour goal (15 or 30 hours) for one approved auxiliary
	 * pioneer month (Memorial, CO visit, special or convention campaigns).
	 *
	 * @param string              $participant_id The device's publisher.
	 * @param string              $period         The month, Y-m.
	 * @param array<string,mixed> $input          Exactly `goalHours`.
	 * @return array<string,mixed> The changed month and the service year's totals.
	 * @throws Domain_Error When the person is not an auxiliary pioneer, the month is not approved, or the goal is invalid.
	 */
	public static function save_month_goal( string $participant_id, string $period, array $input ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		Input::assert_exact_keys( $input, self::GOAL_INPUT_KEYS, 'pioneer hours goal' );
		if ( ! array_key_exists( 'goalHours', $input ) || ! is_int( $input['goalHours'] ) ) {
			throw new Domain_Error( 'goalHours must be a whole number of hours.' );
		}
		$goal_hours = $input['goalHours'];
		if ( ! in_array( $goal_hours, self::AUXILIARY_MONTH_GOAL_OPTIONS, true ) ) {
			throw new Domain_Error( 'Choose a monthly goal of 15 or 30 hours.', 400, 'pioneer_hours_invalid_goal' );
		}
		if ( 1 !== preg_match( '/\A(\d{4})-(\d{2})\z/', $period, $matches ) ) {
			throw new Domain_Error( 'period must be YYYY-MM.' );
		}
		$year  = (int) $matches[1];
		$month = (int) $matches[2];
		if ( $year < 2000 || $year > 2200 || $month < 1 || $month > 12 ) {
			throw new Domain_Error( 'period must be a valid calendar month.' );
		}
		$changed = Db::transaction(
			static function () use ( $wpdb, $participant_id, $period, $year, $month, $goal_hours ): array {
				$context = self::lock_pioneer( $participant_id );
				if ( 'auxiliary' !== $context['mode'] ) {
					throw new Domain_Error( 'Only auxiliary pioneers can choose between 15 and 30 hours.', 400, 'pioneer_hours_goal_not_changeable' );
				}
				$service_year = self::open_service_year( $period . '-01', false );
				if ( ! isset( $context['approved'][ $period ] ) ) {
					throw new Domain_Error( 'You can only enter hours for months you are approved to auxiliary pioneer.', 403, 'pioneer_hours_month_not_approved' );
				}
				$table = Tables::name( 'pioneer_hours_goals' );
				Db::clear_error();
				$existing = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, goal_hours FROM %i WHERE participant_id = %s AND year = %d AND month = %d FOR UPDATE',
						$table,
						$participant_id,
						$year,
						$month
					),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The pioneer hours goal could not be read safely.' );
				}
				$now = Input::now();
				if ( ! is_array( $existing ) ) {
					Db::assert_write(
						$wpdb->insert(
							$table,
							array(
								'id'             => Input::uuid(),
								'participant_id' => $participant_id,
								'year'           => $year,
								'month'          => $month,
								'goal_hours'     => $goal_hours,
								'created_at'     => $now,
								'updated_at'     => $now,
							),
							array( '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
						),
						'The pioneer hours goal could not be saved.'
					);
				} else {
					if ( (int) ( $existing['goal_hours'] ?? 0 ) === $goal_hours ) {
						return array(
							'serviceYear' => $service_year,
							'context'     => $context,
						);
					}
					Db::assert_write(
						$wpdb->update(
							$table,
							array(
								'goal_hours' => $goal_hours,
								'updated_at' => $now,
							),
							array( 'id' => (string) $existing['id'] ),
							array( '%d', '%s' ),
							array( '%s' )
						),
						'The pioneer hours goal could not be saved.'
					);
				}
				Security::require_audit( 'pioneer_hours.goal', 'pioneer_hours', $participant_id, null, 'success', array( 'source' => 'participant-app' ) );
				return array(
					'serviceYear' => $service_year,
					'context'     => $context,
				);
			}
		);
		return self::changed_month( $participant_id, $changed['serviceYear'], $period . '-01', $changed['context'] );
	}

	/**
	 * Carry a month's left-over minutes (what does not make a whole hour) to the 1st of the next month.
	 *
	 * The minutes are moved, not copied: they come off the source month's time in
	 * the ministry, latest day first, and are added to the 1st of the next month,
	 * so the service year's total stays the same and asking again finds nothing
	 * left. Credit time is never turned into time in the ministry. A day with a
	 * note keeps at least one minute, so no note is lost. An auxiliary pioneer
	 * needs both months approved. Runs under the pioneer's row lock.
	 *
	 * What is left over depends on how the app fills the monthly report. An app
	 * with a separate box for credit hours (`$separate_credit`) reports the time
	 * in the ministry alone, so only its odd minutes move. An older app adds a
	 * regular pioneer's credit time to the hours, and the odd minutes of the two
	 * together move, as before.
	 *
	 * @param string $participant_id  The device's publisher.
	 * @param int    $year            Source calendar year.
	 * @param int    $month           Source calendar month (1-12).
	 * @param bool   $separate_credit Whether the app reports credit hours in their own box.
	 * @return array<string,mixed> The changed target month, service year totals, `carriedMinutes`, and `targetDate`.
	 * @throws Domain_Error When the person is not eligible, a month is not open, there is nothing to carry, or the target day is full.
	 * @throws \RuntimeException When the hours cannot be read or written safely.
	 */
	public static function carry_forward( string $participant_id, int $year, int $month, bool $separate_credit = false ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$year           = Input::integer( $year, 2000, 2200, 'year' );
		$month          = Input::integer( $month, 1, 12, 'month' );

		$source_first = sprintf( '%04d-%02d-01', $year, $month );
		$source_last  = ( new \DateTimeImmutable( $source_first, new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-t' );
		$target_date  = sprintf( '%04d-%02d-01', 12 === $month ? $year + 1 : $year, 12 === $month ? 1 : $month + 1 );

		$result = Db::transaction(
			static function () use ( $wpdb, $participant_id, $source_first, $source_last, $target_date, $separate_credit ): array {
				$context = self::lock_pioneer( $participant_id );
				self::open_service_year( $source_first, false );
				$service_year = self::open_service_year( $target_date, true );
				$auxiliary    = 'auxiliary' === $context['mode'];
				if ( $auxiliary && ( ! isset( $context['approved'][ substr( $source_first, 0, 7 ) ] ) || ! isset( $context['approved'][ substr( $target_date, 0, 7 ) ] ) ) ) {
					throw new Domain_Error( 'You can only enter hours for months you are approved to auxiliary pioneer.', 403, 'pioneer_hours_month_not_approved' );
				}
				$table = Tables::name( 'pioneer_hours' );
				Db::clear_error();
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT id, service_date, minutes, credit_minutes, note_encrypted FROM %i WHERE participant_id = %s AND service_date >= %s AND service_date <= %s ORDER BY service_date FOR UPDATE',
						$table,
						$participant_id,
						$source_first,
						$source_last
					),
					ARRAY_A
				);
				if ( Db::has_error() || ! is_array( $rows ) ) {
					throw new \RuntimeException( 'The pioneer hours could not be read safely.' );
				}
				$total       = 0;
				$with_credit = 'regular' === $context['mode'] && ! $separate_credit;
				foreach ( $rows as $row ) {
					$total += (int) $row['minutes'] + ( $with_credit ? (int) $row['credit_minutes'] : 0 );
				}
				$leftover = $total % 60;

				// Plan the whole move before writing any of it.
				$now       = Input::now();
				$remaining = $leftover;
				$changes   = array();
				foreach ( array_reverse( $rows ) as $row ) {
					$minutes = (int) $row['minutes'];
					$credit  = (int) $row['credit_minutes'];
					$noted   = null !== ( $row['note_encrypted'] ?? null ) && '' !== $row['note_encrypted'];
					$take    = min( $remaining, max( 0, $minutes - ( $noted && 0 === $credit ? 1 : 0 ) ) );
					if ( $take <= 0 ) {
						continue;
					}
					$changes[]  = array( (string) $row['id'], $minutes - $take, $credit );
					$remaining -= $take;
					if ( 0 === $remaining ) {
						break;
					}
				}
				if ( 0 === $leftover || $remaining > 0 ) {
					throw new Domain_Error( 'There are no leftover minutes to carry forward for this month.', 400, 'pioneer_hours_no_leftover' );
				}

				$existing    = self::locked_entry( $participant_id, $target_date );
				$new_minutes = ( null === $existing ? 0 : (int) $existing['minutes'] ) + $leftover;
				if ( $new_minutes > self::MAX_MINUTES ) {
					throw new Domain_Error( 'Carrying these minutes forward would pass 24 hours on the 1st of the next month.', 409, 'pioneer_hours_day_limit' );
				}

				foreach ( $changes as [ $id, $minutes, $credit ] ) {
					Db::assert_write(
						0 === $minutes + $credit
							? $wpdb->delete( $table, array( 'id' => $id ), array( '%s' ) )
							: $wpdb->update(
								$table,
								array(
									'minutes'    => $minutes,
									'updated_at' => $now,
								),
								array( 'id' => $id ),
								array( '%d', '%s' ),
								array( '%s' )
							),
						'The pioneer hours could not be saved.'
					);
				}
				if ( null === $existing ) {
					Db::assert_write(
						$wpdb->insert(
							$table,
							array(
								'id'             => Input::uuid(),
								'participant_id' => $participant_id,
								'service_date'   => $target_date,
								'minutes'        => $new_minutes,
								'credit_minutes' => 0,
								'credit_kind'    => null,
								'note_encrypted' => null,
								'created_at'     => $now,
								'updated_at'     => $now,
							),
							array( '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
						),
						'The pioneer hours could not be saved.'
					);
				} else {
					Db::assert_write(
						$wpdb->update(
							$table,
							array(
								'minutes'    => $new_minutes,
								'updated_at' => $now,
							),
							array( 'id' => (string) $existing['id'] ),
							array( '%d', '%s' ),
							array( '%s' )
						),
						'The pioneer hours could not be saved.'
					);
				}

				Security::require_audit( 'pioneer_hours.carry_forward', 'pioneer_hours', $participant_id, null, 'success', array( 'source' => 'participant-app' ) );
				return array(
					'serviceYear' => $service_year,
					'context'     => $context,
					'carried'     => $leftover,
				);
			}
		);

		return self::changed_month( $participant_id, $result['serviceYear'], $target_date, $result['context'] ) + array(
			'carriedMinutes' => $result['carried'],
			'targetDate'     => $target_date,
		);
	}

	/**
	 * Drop every entry and monthly goal of a deleted publisher.
	 *
	 * Runs inside the caller's transaction.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @throws \RuntimeException When the entries cannot be removed.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		Db::clear_error();
		$deleted = $wpdb->delete( Tables::name( 'pioneer_hours' ), array( 'participant_id' => $participant_id ), array( '%s' ) );
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'The pioneer hours could not be removed.' );
		}
		Db::clear_error();
		$deleted_goals = $wpdb->delete( Tables::name( 'pioneer_hours_goals' ), array( 'participant_id' => $participant_id ), array( '%s' ) );
		if ( false === $deleted_goals || Db::has_error() ) {
			throw new \RuntimeException( 'The pioneer hours goals could not be removed.' );
		}
	}

	/**
	 * Delete entries from before the previous service year.
	 *
	 * @throws \RuntimeException When the cleanup query fails.
	 */
	public static function purge_retention(): void {
		global $wpdb;
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE service_date < %s', Tables::name( 'pioneer_hours' ), self::retention_cutoff() )
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Old pioneer hours could not be removed.' );
		}
	}

	/**
	 * Delete monthly auxiliary pioneer goals from before the previous service year.
	 *
	 * @throws \RuntimeException When the cleanup query fails.
	 */
	public static function purge_goal_retention(): void {
		global $wpdb;
		$cutoff = ( Publisher_Records::current_service_year() - 2 ) * 100 + 9;
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE (year * 100 + month) < %d', Tables::name( 'pioneer_hours_goals' ), $cutoff )
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Old pioneer hours goals could not be removed.' );
		}
	}

	/**
	 * The first day still kept: 1 September at the start of the previous service year.
	 */
	public static function retention_cutoff(): string {
		return self::service_year_bounds( Publisher_Records::current_service_year() - 1 )[0];
	}

	/**
	 * The first and last day of a service year.
	 *
	 * @param int $service_year Service year: September of the year before through August.
	 * @return array{0:string,1:string}
	 */
	public static function service_year_bounds( int $service_year ): array {
		return array( sprintf( '%04d-09-01', $service_year - 1 ), sprintf( '%04d-08-31', $service_year ) );
	}

	/**
	 * Lock the device's publisher and require someone who keeps Pioneer hours.
	 *
	 * `approved` holds the months an auxiliary pioneer may write. Someone with
	 * no approved month left is still let in while a month of the two open
	 * service years holds their own time: they can read and delete it.
	 *
	 * @param string $participant_id The device's publisher.
	 * @return array{mode:'regular'|'totals'|'auxiliary',approved:array<string,true>}
	 * @throws Domain_Error When the publisher is not current (403 participant_required) or not eligible.
	 */
	private static function lock_pioneer( string $participant_id ): array {
		$row    = Participants::lock_for_self_service( $participant_id );
		$status = (string) ( $row['pioneer_status'] ?? '' );
		if ( 'regular' === $status || in_array( $status, self::TOTALS_STATUSES, true ) ) {
			return array(
				'mode'     => 'regular' === $status ? 'regular' : 'totals',
				'approved' => array(),
			);
		}
		if ( 'none' === $status ) {
			$approved = self::auxiliary_approved_months( $participant_id, $row );
			if ( array() !== $approved || array() !== self::months_with_own_time( $participant_id ) ) {
				return array(
					'mode'     => 'auxiliary',
					'approved' => $approved,
				);
			}
		}
		throw new Domain_Error( 'Pioneer hours are for regular and special pioneers, field missionaries and approved auxiliary pioneers.', 403, 'pioneer_hours_forbidden' );
	}

	/**
	 * Read a current publisher's pioneer flags. Returns null when missing, inactive, or past leave_date.
	 *
	 * @param string $participant_id Publisher identifier, or '' for none.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	private static function participant_row( string $participant_id ): ?array {
		global $wpdb;
		if ( '' === $participant_id ) {
			return null;
		}
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT active, leave_date, pioneer_status, is_continuous_auxiliary, continuous_auxiliary_since FROM %i WHERE id = %s', Tables::name( 'participants' ), Input::id( $participant_id, 'participantId' ) ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The pioneer could not be read safely.' );
		}
		if ( ! is_array( $row ) || 1 !== (int) ( $row['active'] ?? 0 ) ) {
			return null;
		}
		$leave_date = (string) ( $row['leave_date'] ?? '' );
		if ( '' !== $leave_date && $leave_date < Input::today() ) {
			return null;
		}
		return $row;
	}

	/**
	 * The calendar months ('YYYY-MM' => true) of this and the previous service
	 * year in which a publisher who is not a pioneer is approved to auxiliary
	 * pioneer: each month with an approved application, and, while "Continuous
	 * auxiliary pioneer" is ticked on the record, every month from the one the
	 * continuous service began.
	 *
	 * That start is the month stored when the tick was set
	 * (`continuous_auxiliary_since`, since schema 1.0.73). For a record ticked
	 * before that column existed, the upgrade stored the month of the latest
	 * approved continuous application, or the month of the upgrade for someone
	 * ticked by hand. Should a row still have no stored start, the latest
	 * approved continuous application gives it. With no known start the tick
	 * approves nothing: months before the first known start are never open.
	 *
	 * @param string              $participant_id Publisher identifier.
	 * @param array<string,mixed> $row            The publisher's row, with `is_continuous_auxiliary` and `continuous_auxiliary_since`.
	 * @return array<string,true>
	 */
	private static function auxiliary_approved_months( string $participant_id, array $row ): array {
		$current     = Publisher_Records::current_service_year();
		$all_periods = array_merge(
			Publisher_Records::service_year_months( $current - 1 ),
			Publisher_Records::service_year_months( $current )
		);
		$approved    = Auxiliary_Pioneer::approved_periods( array( $participant_id ), $all_periods )[ $participant_id ] ?? array();
		if ( 1 !== (int) ( $row['is_continuous_auxiliary'] ?? 0 ) ) {
			return $approved;
		}
		$since = filter_var( $row['continuous_auxiliary_since'] ?? null, FILTER_VALIDATE_INT );
		if ( false === $since || $since <= 0 ) {
			$since = Auxiliary_Pioneer::continuous_since( array( $participant_id ) )[ $participant_id ] ?? null;
		}
		if ( null === $since ) {
			return $approved;
		}
		foreach ( $all_periods as $period ) {
			if ( $period['year'] * 100 + $period['month'] >= $since ) {
				$approved[ sprintf( '%04d-%02d', $period['year'], $period['month'] ) ] = true;
			}
		}
		return $approved;
	}

	/**
	 * The calendar months ('YYYY-MM' => true) of this and the previous service
	 * year that hold time in the ministry of this publisher. Someone who is
	 * not a pioneer can still read such a month, and delete its days, when it
	 * is not (or no longer) an approved auxiliary pioneer month. A day with
	 * credit time only is not shown in auxiliary mode and does not count.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @return array<string,true>
	 * @throws \RuntimeException When the entries cannot be read safely.
	 */
	private static function months_with_own_time( string $participant_id ): array {
		global $wpdb;
		$current = Publisher_Records::current_service_year();
		Db::clear_error();
		$dates = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT service_date FROM %i WHERE participant_id = %s AND minutes > 0 AND service_date >= %s AND service_date <= %s ORDER BY service_date LIMIT %d',
				Tables::name( 'pioneer_hours' ),
				$participant_id,
				self::service_year_bounds( $current - 1 )[0],
				self::service_year_bounds( $current )[1],
				2 * self::YEAR_ROW_LIMIT
			)
		);
		if ( Db::has_error() || ! is_array( $dates ) ) {
			throw new \RuntimeException( 'The pioneer hours could not be read safely.' );
		}
		$months = array();
		foreach ( $dates as $date ) {
			if ( is_string( $date ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $date ) ) {
				$months[ substr( $date, 0, 7 ) ] = true;
			}
		}
		return $months;
	}

	/**
	 * Whether any of some months falls inside the given service year.
	 *
	 * @param array<string,true> $months       Months as 'YYYY-MM'.
	 * @param int                $service_year Service year.
	 */
	private static function has_month_in_year( array $months, int $service_year ): bool {
		foreach ( Publisher_Records::service_year_months( $service_year ) as $period ) {
			if ( isset( $months[ sprintf( '%04d-%02d', $period['year'], $period['month'] ) ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Saved monthly hour goals ('YYYY-MM' => 15|30) for one service year.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @param int    $service_year   Service year.
	 * @return array<string,int>
	 * @throws \RuntimeException When the goals cannot be read safely.
	 */
	private static function month_goals( string $participant_id, int $service_year ): array {
		global $wpdb;
		$periods = Publisher_Records::service_year_months( $service_year );
		$codes   = array_map( static fn ( array $period ): int => $period['year'] * 100 + $period['month'], $periods );
		$in      = implode( ',', array_fill( 0, count( $codes ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in contains counted %d tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT year, month, goal_hours FROM %i WHERE participant_id = %s AND (year * 100 + month) IN ({$in})",
				Tables::name( 'pioneer_hours_goals' ),
				$participant_id,
				...$codes
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The pioneer hours goals could not be read safely.' );
		}
		$goals = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$goal = (int) ( $row['goal_hours'] ?? 0 );
			if ( in_array( $goal, self::AUXILIARY_MONTH_GOAL_OPTIONS, true ) ) {
				$goals[ sprintf( '%04d-%02d', (int) $row['year'], (int) $row['month'] ) ] = $goal;
			}
		}
		return $goals;
	}

	/**
	 * Shape a service year's twelve months for an auxiliary pioneer.
	 *
	 * An approved month carries `approved: true`, its time in the ministry
	 * (credit time is never shown) and its `goalHours` (30 by default, or 15).
	 * A month that is not approved but holds the person's own time in the
	 * ministry carries `approved: false` and `readOnly: true` with the same
	 * entries, total and goal: it can be read and its days deleted, and
	 * nothing in it can be added or changed. Every other month is empty and
	 * `approved: false`, without `readOnly` and `goalHours`.
	 *
	 * @param list<array{year:int,month:int,minutes:int,creditMinutes:int,entries:list<array{date:string,minutes:int,creditMinutes:int,creditKind:string|null,note:string}>}> $months   Raw months.
	 * @param array<string,true>                                                                                                                                              $approved Approved months as 'YYYY-MM'.
	 * @param array<string,int>                                                                                                                                               $goals    Saved goals as 'YYYY-MM' => 15|30.
	 * @return list<array<string,mixed>>
	 */
	private static function auxiliary_months( array $months, array $approved, array $goals ): array {
		$out = array();
		foreach ( $months as $month ) {
			$key     = sprintf( '%04d-%02d', $month['year'], $month['month'] );
			$entries = array();
			foreach ( $month['entries'] as $entry ) {
				if ( $entry['minutes'] > 0 ) {
					$entries[] = array(
						'date'          => $entry['date'],
						'minutes'       => $entry['minutes'],
						'creditMinutes' => 0,
						'creditKind'    => null,
						'note'          => $entry['note'],
					);
				}
			}
			$shaped = array(
				'year'          => $month['year'],
				'month'         => $month['month'],
				'minutes'       => 0,
				'creditMinutes' => 0,
				'entries'       => array(),
				'approved'      => isset( $approved[ $key ] ),
			);
			if ( $shaped['approved'] || array() !== $entries ) {
				$shaped['minutes'] = $month['minutes'];
				$shaped['entries'] = $entries;
				if ( ! $shaped['approved'] ) {
					$shaped['readOnly'] = true;
				}
				$shaped['goalHours'] = $goals[ $key ] ?? self::AUXILIARY_MONTH_GOAL_HOURS;
			}
			$out[] = $shaped;
		}
		return $out;
	}

	/**
	 * The open service year a day belongs to.
	 *
	 * @param string $date        The day, Y-m-d.
	 * @param bool   $not_future  Whether a day after the congregation's today is refused.
	 * @throws Domain_Error When the day has not come yet or is outside the two service years.
	 */
	private static function open_service_year( string $date, bool $not_future ): int {
		if ( $not_future && $date > Input::today() ) {
			throw new Domain_Error( 'You cannot enter hours for a day that has not come yet.', 400, 'pioneer_hours_future_date' );
		}
		$current = Publisher_Records::current_service_year();
		foreach ( array( $current, $current - 1 ) as $service_year ) {
			[ $first, $last ] = self::service_year_bounds( $service_year );
			if ( $date >= $first && $date <= $last ) {
				return $service_year;
			}
		}
		throw new Domain_Error( 'Pioneer hours are kept for this service year and the last one only.', 400, 'pioneer_hours_date_out_of_range' );
	}

	/**
	 * Refuse credit time that would bring the day's calendar month over the limit.
	 *
	 * The credit time of the month's other days is added to the day's new
	 * credit time. Only more credit time than the day held is checked, so
	 * lowering or removing credit, a retry of the same values, and a change of
	 * the hours, the assignment or the note are never refused, also when the
	 * stored month is already over the limit. The caller holds the pioneer's
	 * row lock, so two devices cannot both fill the last hours.
	 *
	 * @param string $participant_id The pioneer.
	 * @param string $date           The day, Y-m-d.
	 * @param int    $credit_minutes The day's new credit time.
	 * @param int    $stored_credit  The credit time the day holds now; 0 when it has no entry.
	 * @throws Domain_Error When the month's credit time would be more than the limit.
	 * @throws \RuntimeException When the month's credit time cannot be read safely.
	 */
	private static function assert_month_credit( string $participant_id, string $date, int $credit_minutes, int $stored_credit ): void {
		global $wpdb;
		if ( $credit_minutes <= $stored_credit ) {
			return;
		}
		$first = substr( $date, 0, 7 ) . '-01';
		$last  = ( new \DateTimeImmutable( $first, new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-t' );
		Db::clear_error();
		$others = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(credit_minutes), 0) FROM %i WHERE participant_id = %s AND service_date >= %s AND service_date <= %s AND service_date <> %s',
				Tables::name( 'pioneer_hours' ),
				$participant_id,
				$first,
				$last,
				$date
			)
		);
		$others = filter_var( $others, FILTER_VALIDATE_INT );
		if ( Db::has_error() || false === $others || $others < 0 ) {
			throw new \RuntimeException( 'The pioneer hours could not be read safely.' );
		}
		if ( $others + $credit_minutes > self::MONTH_CREDIT_LIMIT_HOURS * 60 ) {
			throw new Domain_Error( 'Credit hours cannot be more than 55 hours in a month.', 409, 'pioneer_hours_credit_limit' );
		}
	}

	/**
	 * One day's whole number of minutes.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param string $field Field label.
	 * @throws Domain_Error When the value is not a whole number from 0 to 1440.
	 */
	private static function minutes_value( mixed $value, string $field ): int {
		if ( ! is_int( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be a whole number of minutes.', $field ) );
		}
		return Input::integer( $value, 0, self::MAX_MINUTES, $field );
	}

	/**
	 * The approved assignments in display order, as the apps read them.
	 *
	 * @return list<array{kind:string,label:string}>
	 */
	private static function credit_kinds(): array {
		$kinds = array();
		foreach ( self::CREDIT_KINDS as $kind => $label ) {
			$kinds[] = array(
				'kind'  => $kind,
				'label' => $label,
			);
		}
		return $kinds;
	}

	/**
	 * The kind of assignment a day's credit time is for.
	 *
	 * Credit time needs one of the known kinds. A day with no credit time has
	 * none: the key is left out or null, and null is stored.
	 *
	 * @param mixed $value          Untrusted value; null when the key was left out.
	 * @param int   $credit_minutes The day's credit time.
	 * @throws Domain_Error When credit time has no kind, the kind is not a known one, or a kind comes with no credit time.
	 */
	private static function credit_kind_value( mixed $value, int $credit_minutes ): ?string {
		if ( 0 === $credit_minutes ) {
			if ( null !== $value ) {
				throw new Domain_Error( 'creditKind must be left out when there are no credit hours.' );
			}
			return null;
		}
		if ( null === $value ) {
			throw new Domain_Error( 'Choose the assignment for the credit hours.', 400, 'pioneer_hours_credit_kind_required' );
		}
		if ( ! is_string( $value ) || ! isset( self::CREDIT_KINDS[ $value ] ) ) {
			throw new Domain_Error( 'creditKind is not a known assignment.' );
		}
		return $value;
	}

	/**
	 * The kind a stored row answers with.
	 *
	 * The server only ever stores a known kind with credit time. A day that
	 * still has credit time and no kind, or a kind this version does not know
	 * (a row written by a newer version before a rollback), is answered as
	 * "other": the credit time stays in the totals, and the pioneer can open
	 * the day and choose the assignment. Refusing the whole service year for
	 * one such day would leave no way to correct it from the apps.
	 *
	 * @param array<string,mixed> $row            Stored row.
	 * @param int                 $credit_minutes The row's credit time.
	 */
	private static function stored_credit_kind( array $row, int $credit_minutes ): ?string {
		if ( 0 === $credit_minutes ) {
			return null;
		}
		$kind = $row['credit_kind'] ?? null;
		if ( ! is_string( $kind ) || ! isset( self::CREDIT_KINDS[ $kind ] ) ) {
			return self::UNKNOWN_CREDIT_KIND;
		}
		return $kind;
	}

	/**
	 * The optional note as one line of plain text.
	 *
	 * @param mixed $value Untrusted value; null and '' mean no note.
	 * @throws Domain_Error When the note is not text or is too long.
	 */
	private static function note_text( mixed $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			throw new Domain_Error( 'The note must be text.' );
		}
		$note = Announcements::plain_text( $value, false );
		if ( mb_strlen( $note, 'UTF-8' ) > self::NOTE_MAX_LENGTH ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'The note can be at most %d characters.', self::NOTE_MAX_LENGTH ), 400, 'pioneer_hours_note_too_long' );
		}
		return $note;
	}

	/**
	 * The stored form of a note: encrypted for that row, or null when empty.
	 *
	 * @param string $note Plain-text note.
	 * @param string $id   Row identifier.
	 */
	private static function encrypted_note( string $note, string $id ): ?string {
		return '' === $note ? null : Security::encrypt_json( array( 'note' => $note ), self::NOTE_PURPOSE, $id, null );
	}

	/**
	 * Read a row's note.
	 *
	 * @param array<string,mixed> $row Stored row with `id` and `note_encrypted`.
	 * @throws \RuntimeException When the stored note is not a note.
	 */
	private static function decrypted_note( array $row ): string {
		$envelope = (string) ( $row['note_encrypted'] ?? '' );
		if ( '' === $envelope ) {
			return '';
		}
		$payload = Security::decrypt_json( $envelope, self::NOTE_PURPOSE, (string) $row['id'], null );
		if ( ! is_string( $payload['note'] ?? null ) ) {
			throw new \RuntimeException( 'A stored pioneer hours note is invalid.' );
		}
		return $payload['note'];
	}

	/**
	 * Lock one day's entry.
	 *
	 * @param string $participant_id The pioneer.
	 * @param string $date           The day, Y-m-d.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the entry cannot be read safely.
	 */
	private static function locked_entry( string $participant_id, string $date ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, minutes, credit_minutes, credit_kind, note_encrypted FROM %i WHERE participant_id = %s AND service_date = %s FOR UPDATE',
				Tables::name( 'pioneer_hours' ),
				$participant_id,
				$date
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The pioneer hours could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The twelve months of a service year, September first, with their entries.
	 *
	 * @param string $participant_id The pioneer.
	 * @param int    $service_year   Service year.
	 * @return list<array{year:int,month:int,minutes:int,creditMinutes:int,entries:list<array{date:string,minutes:int,creditMinutes:int,creditKind:string|null,note:string}>}>
	 * @throws \RuntimeException When the entries cannot be read safely.
	 */
	private static function months( string $participant_id, int $service_year ): array {
		global $wpdb;
		[ $first, $last ] = self::service_year_bounds( $service_year );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, service_date, minutes, credit_minutes, credit_kind, note_encrypted FROM %i WHERE participant_id = %s AND service_date >= %s AND service_date <= %s ORDER BY service_date LIMIT %d',
				Tables::name( 'pioneer_hours' ),
				$participant_id,
				$first,
				$last,
				self::YEAR_ROW_LIMIT + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::YEAR_ROW_LIMIT ) {
			throw new \RuntimeException( 'The pioneer hours could not be read safely.' );
		}
		$months = array();
		foreach ( Publisher_Records::service_year_months( $service_year ) as $period ) {
			$months[ sprintf( '%04d-%02d', $period['year'], $period['month'] ) ] = array(
				'year'          => $period['year'],
				'month'         => $period['month'],
				'minutes'       => 0,
				'creditMinutes' => 0,
				'entries'       => array(),
			);
		}
		foreach ( $rows as $row ) {
			$date           = is_array( $row ) ? (string) ( $row['service_date'] ?? '' ) : '';
			$key            = substr( $date, 0, 7 );
			$minutes        = is_array( $row ) ? filter_var( $row['minutes'] ?? null, FILTER_VALIDATE_INT ) : false;
			$credit_minutes = is_array( $row ) ? filter_var( $row['credit_minutes'] ?? null, FILTER_VALIDATE_INT ) : false;
			if (
				! is_array( $row )
				|| 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $date )
				|| ! isset( $months[ $key ] )
				|| false === $minutes
				|| false === $credit_minutes
				|| $minutes < 0
				|| $minutes > self::MAX_MINUTES
				|| $credit_minutes < 0
				|| $credit_minutes > self::MAX_MINUTES
			) {
				throw new \RuntimeException( 'Stored pioneer hours are invalid.' );
			}
			$months[ $key ]['minutes']       += $minutes;
			$months[ $key ]['creditMinutes'] += $credit_minutes;
			$months[ $key ]['entries'][]      = array(
				'date'          => $date,
				'minutes'       => $minutes,
				'creditMinutes' => $credit_minutes,
				'creditKind'    => self::stored_credit_kind( $row, $credit_minutes ),
				'note'          => self::decrypted_note( $row ),
			);
		}
		return array_values( $months );
	}

	/**
	 * The answer to a save, delete, or goal change: the day's month and the year's totals.
	 *
	 * @param string                                                                 $participant_id The pioneer.
	 * @param int                                                                    $service_year   The day's service year.
	 * @param string                                                                 $date           The day, Y-m-d.
	 * @param array{mode:'regular'|'totals'|'auxiliary',approved:array<string,true>} $context       Locked pioneer context.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the day's month is not in its service year.
	 */
	private static function changed_month( string $participant_id, int $service_year, string $date, array $context ): array {
		$months = self::months( $participant_id, $service_year );
		if ( 'auxiliary' === $context['mode'] ) {
			$months = self::auxiliary_months(
				$months,
				$context['approved'],
				self::month_goals( $participant_id, $service_year )
			);
		}
		$year  = (int) substr( $date, 0, 4 );
		$month = (int) substr( $date, 5, 2 );
		foreach ( $months as $candidate ) {
			if ( $candidate['year'] === $year && $candidate['month'] === $month ) {
				return array(
					'contractVersion'    => self::CONTRACT_VERSION,
					'serviceYear'        => $service_year,
					// The congregation's date now: a page left open overnight learns the new day from any answer.
					'today'              => Input::today(),
					'month'              => $candidate,
					'totalMinutes'       => array_sum( array_column( $months, 'minutes' ) ),
					'totalCreditMinutes' => 'auxiliary' === $context['mode'] ? 0 : array_sum( array_column( $months, 'creditMinutes' ) ),
				);
			}
		}
		throw new \RuntimeException( 'The changed month could not be read.' );
	}
}
