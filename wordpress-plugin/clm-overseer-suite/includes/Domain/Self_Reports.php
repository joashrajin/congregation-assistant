<?php
/**
 * Publisher self-reporting and "Report for someone else".
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Monthly reports sent from a publisher's own connected device.
 *
 * A device linked to a publisher may report for that publisher and for
 * anyone a Secretary or Coordinator has allowed it to report for (see
 * Report_Delegates). Only last month and this month are open, so a publisher
 * cannot rewrite older history, and a month the congregation has recorded in
 * WordPress stays with the secretary. Writes go through
 * Field_Service::submit_for_participant() so membership, report-group
 * ownership, encryption, and audit rules match the WordPress screens.
 *
 * A month's report is due from the 1st of the next month in the
 * congregation's time zone, and only from a publisher who was in the
 * congregation that month. The apps ask only for due reports that were not
 * sent; this month stays open for an early report but is not asked for.
 */
final class Self_Reports {
	private const INPUT_KEYS = array( 'participantId', 'month', 'year', 'sharedInMinistry', 'bibleStudies', 'auxiliaryPioneer', 'hours', 'creditHours', 'remarks' );

	/**
	 * Return the open months, the people this device may report for, and their reports.
	 *
	 * Each month says whether its report is `due` now and the day it is due
	 * from (`dueFrom`), or null there when the publisher was not in the
	 * congregation that month and no report is expected. A month an approved
	 * auxiliary pioneer application covers also carries `auxiliaryApproved`
	 * true (since plugin 0.1.240); the key is left out everywhere else.
	 *
	 * `reportsCredit` true marks a person whose report has a box for credit
	 * hours (Field_Service::reports_credit()); the key is left out for everyone
	 * else, and older plugins never send it, so an app shows the box from this
	 * alone. A report's `creditHours` are never part of its `hours`.
	 *
	 * `isContinuousAuxiliary` is the tick on the record, except while an open
	 * month lies before the month an approved continuous application began
	 * with: the tick is per person and is set on the first day of that month,
	 * the day the month before falls due, and the forms would tick "Auxiliary
	 * pioneer" for that earlier month too. Until every open month is that month
	 * or a later one, the person is answered false and the open months from
	 * that month on carry `auxiliaryApproved` instead. A tick set by hand in
	 * WordPress has no such application and is answered as it is stored; so is
	 * one that was there before an application for a month still to come.
	 *
	 * @param string $device_participant_id Participant bound to the device.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When a stored membership date is invalid.
	 */
	public static function overview( string $device_participant_id ): array {
		$periods = self::open_periods();
		$today   = current_datetime()->format( 'Y-m-d' );
		$people  = self::people( $device_participant_id );
		$reports = Field_Service::reports_for( array_column( $people, 'id' ), $periods );
		// Months an approved auxiliary pioneer application covers (since plugin
		// 0.1.240). The forms tick "Auxiliary pioneer" for them; nothing is
		// written to the report. Months that cannot be read are left unmarked:
		// the report form must still load.
		try {
			$approved = Auxiliary_Pioneer::approved_periods( array_column( $people, 'id' ), $periods );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'self_reports', 'auxiliary_pioneer_unreadable' );
			$approved = array();
		}
		// The month each ticked person's continuous service began with, when an
		// approved application set the tick (one read for everyone in the
		// answer, and none when nobody is ticked). When it cannot be read the
		// stored tick is answered as before: the report form must still load.
		$ticked = array();
		foreach ( $people as $person ) {
			if ( $person['isContinuousAuxiliary'] ) {
				$ticked[] = $person['id'];
			}
		}
		try {
			$continuous_since = Auxiliary_Pioneer::continuous_since( $ticked );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'self_reports', 'auxiliary_pioneer_unreadable' );
			$continuous_since = array();
		}
		$open_codes    = array_map( static fn ( array $period ): int => $period['year'] * 100 + $period['month'], $periods );
		$earliest_open = min( $open_codes );
		$latest_open   = max( $open_codes );
		$out           = array();
		foreach ( $people as $person ) {
			// Set only while an open month lies before the first continuous
			// month. An application for a month still to come did not set the
			// tick (it was on the record already), so the tick stands.
			$since = $continuous_since[ $person['id'] ] ?? null;
			if ( null !== $since && ( $since <= $earliest_open || $since > $latest_open ) ) {
				$since = null;
			}
			$entry = array(
				'participantId'         => $person['id'],
				'displayName'           => $person['displayName'],
				'isSelf'                => $person['id'] === $device_participant_id,
				'pioneerStatus'         => $person['pioneerStatus'],
				'isContinuousAuxiliary' => $person['isContinuousAuxiliary'] && null === $since,
				'reports'               => array(),
			);
			if ( Field_Service::reports_credit( $person['pioneerStatus'] ) ) {
				$entry['reportsCredit'] = true;
			}
			foreach ( $periods as $period ) {
				$period_key = sprintf( '%04d-%02d', $period['year'], $period['month'] );
				$report     = $reports[ $person['id'] ][ $period_key ] ?? null;
				$expected   = Field_Service::was_member_during( $person['membership'], $period['month'], $period['year'] );
				$due_from   = self::due_from( $period['month'], $period['year'] );
				$month      = array(
					'month'   => $period['month'],
					'year'    => $period['year'],
					'due'     => $expected && $today >= $due_from,
					'dueFrom' => $expected ? $due_from : null,
					'report'  => null === $report ? null : array(
						'sharedInMinistry' => $report['ministry'],
						'bibleStudies'     => $report['bibleStudies'],
						'auxiliaryPioneer' => $report['pioneerAux'],
						'hours'            => $report['hours'],
						'creditHours'      => $report['creditHours'],
						'remarks'          => $report['remarks'],
						'sentBy'           => self::sent_by( $report['submittedBy'], $person['id'], $device_participant_id ),
						'locked'           => null === $report['submittedBy'],
					),
				);
				// Only on an approved month, never false. The open months from the
				// first continuous month on count as approved while the person's
				// own flag is held back.
				$continuous_month = null !== $since && $person['isContinuousAuxiliary'] && $period['year'] * 100 + $period['month'] >= $since;
				if ( isset( $approved[ $person['id'] ][ $period_key ] ) || $continuous_month ) {
					$month['auxiliaryApproved'] = true;
				}
				$entry['reports'][] = $month;
			}
			$out[] = $entry;
		}
		return array(
			'periods' => $periods,
			'people'  => $out,
		);
	}

	/**
	 * Save one person's report for an open month.
	 *
	 * `creditHours` is optional: an app from before it leaves the key out, and
	 * the credit hours the report holds then stay as they are.
	 *
	 * @param string              $device_participant_id Participant bound to the device.
	 * @param array<string,mixed> $input                 Exact report values.
	 * @return array<string,mixed> Updated overview.
	 * @throws Domain_Error When the person or month is not open to this device.
	 */
	public static function submit( string $device_participant_id, array $input ): array {
		Input::assert_exact_keys( $input, self::INPUT_KEYS, 'report' );
		$participant_id = Input::id( $input['participantId'] ?? '', 'participantId' );
		$month          = Input::integer( $input['month'] ?? 0, 1, 12, 'month' );
		$year           = Input::integer( $input['year'] ?? 0, 2000, 2200, 'year' );
		if ( ! self::is_open_period( $month, $year ) ) {
			throw new Domain_Error( 'Reports can be sent only for last month or this month. Ask the secretary to change an older month.', 409, 'report_month_closed' );
		}
		if ( ! in_array( $participant_id, array_column( self::people( $device_participant_id ), 'id' ), true ) ) {
			throw new Domain_Error( 'This device cannot report for that publisher.', 403, 'report_not_allowed' );
		}
		$values = array(
			'ministry'     => $input['sharedInMinistry'] ?? false,
			'bibleStudies' => $input['bibleStudies'] ?? 0,
			'hours'        => $input['hours'] ?? null,
			'pioneerAux'   => $input['auxiliaryPioneer'] ?? false,
			'remarks'      => $input['remarks'] ?? '',
		);
		if ( array_key_exists( 'creditHours', $input ) ) {
			$values['creditHours'] = $input['creditHours'];
		}
		Field_Service::submit_for_participant( $participant_id, $month, $year, $values, $device_participant_id );
		return self::overview( $device_participant_id );
	}

	/**
	 * Return last month and this month in the congregation's timezone.
	 *
	 * @return array<int,array{month:int,year:int}>
	 */
	public static function open_periods(): array {
		$today    = current_datetime();
		$previous = $today->modify( 'first day of last month' );
		return array(
			array(
				'month' => (int) $previous->format( 'n' ),
				'year'  => (int) $previous->format( 'Y' ),
			),
			array(
				'month' => (int) $today->format( 'n' ),
				'year'  => (int) $today->format( 'Y' ),
			),
		);
	}

	/**
	 * Whether a month is one of open_periods(): last month or this month in the
	 * congregation's timezone. Publishers' apps send reports only for these, and
	 * a group leader fills in missing reports only for these.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 */
	public static function is_open_period( int $month, int $year ): bool {
		foreach ( self::open_periods() as $period ) {
			if ( $period['month'] === $month && $period['year'] === $year ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Return the day a month's report is due from: the 1st of the next month.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return string Y-m-d date, compared with the congregation's own date.
	 */
	public static function due_from( int $month, int $year ): string {
		return ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new \DateTimeZone( 'UTC' ) ) )
			->modify( 'first day of next month' )
			->format( 'Y-m-d' );
	}

	/**
	 * Return the latest month whose reports are due today, in the congregation's
	 * time zone: last month, because a month is due from the 1st of the next
	 * month (due_from()) and the running month is not due until it is over. It is
	 * the open month that overview() marks due. The staff Field service screens
	 * (WordPress, the administrator phones and the iPhone/iPad web app) open on it.
	 *
	 * @return array{month:int,year:int}
	 */
	public static function latest_due_period(): array {
		return self::open_periods()[0];
	}

	/**
	 * Say who sent a report, from this device's point of view.
	 *
	 * @param string|null $sender                Publisher whose device sent it, or null when the congregation recorded it.
	 * @param string      $person_id             Publisher the report is for.
	 * @param string      $device_participant_id Publisher bound to this device.
	 */
	private static function sent_by( ?string $sender, string $person_id, string $device_participant_id ): string {
		if ( null === $sender ) {
			return 'congregation';
		}
		if ( $sender === $device_participant_id ) {
			return 'you';
		}
		return $sender === $person_id ? 'publisher' : 'someone-else';
	}

	/**
	 * The publishers a device may report for: its own publisher, then the
	 * people Report_Delegates lets it report for (current publishers only).
	 *
	 * The same people GET /reports shows. A group leader's device uses it to
	 * show these people's remarks by GET /reports' rule in his group's list,
	 * and to send the ordinary report alert when he fills in one of their reports.
	 *
	 * @param string $device_participant_id Participant bound to the device.
	 * @return list<string> Participant identifiers.
	 * @throws \RuntimeException When report permissions cannot be read safely.
	 */
	public static function reporting_ids( string $device_participant_id ): array {
		return array_values( array_unique( array_merge( array( $device_participant_id ), Report_Delegates::subjects_for( $device_participant_id ) ) ) );
	}

	/**
	 * Return the device's own publisher followed by the people it may report for.
	 *
	 * @param string $device_participant_id Participant bound to the device.
	 * @return array<int,array{id:string,displayName:string,pioneerStatus:string,isContinuousAuxiliary:bool,membership:array{join_date:mixed,leave_date:mixed}}>
	 * @throws Domain_Error When the device's publisher is not current.
	 * @throws \RuntimeException When publishers cannot be read safely.
	 */
	private static function people( string $device_participant_id ): array {
		global $wpdb;
		$ids = self::reporting_ids( $device_participant_id );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in contains counted %s tokens and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, first_name, last_name, active, join_date, leave_date, pioneer_status, is_continuous_auxiliary FROM %i WHERE id IN ({$in})",
				Tables::name( 'participants' ),
				...$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Publishers could not be read safely.' );
		}
		$by_id = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$by_id[ (string) $row['id'] ] = $row;
			}
		}
		$today = current_datetime()->format( 'Y-m-d' );
		$out   = array();
		foreach ( $ids as $id ) {
			$row = $by_id[ $id ] ?? null;
			if ( ! is_array( $row ) || 1 !== (int) $row['active'] || ( null !== $row['leave_date'] && (string) $row['leave_date'] < $today ) ) {
				if ( $id === $device_participant_id ) {
					throw new Domain_Error( 'This device is not linked to an active publisher.', 403, 'participant_required' );
				}
				continue;
			}
			$out[] = array(
				'id'                    => $id,
				'displayName'           => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
				'pioneerStatus'         => (string) ( $row['pioneer_status'] ?? 'none' ),
				'isContinuousAuxiliary' => 1 === (int) ( $row['is_continuous_auxiliary'] ?? 0 ),
				// Only for deciding which months are due; never sent to the device.
				'membership'            => array(
					'join_date'  => $row['join_date'] ?? null,
					'leave_date' => $row['leave_date'],
				),
			);
		}
		return $out;
	}
}
