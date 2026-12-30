<?php
/**
 * The congregation's monthly report to the branch (S-1).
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
 * The numbers of a month's S-1, and which reports each S-1 has counted.
 *
 * Only a report that says the publisher shared in the ministry is counted. The
 * category is the one of the apps' "Monthly summary (S-1)" card (see
 * category()): a regular or special pioneer, else the month's auxiliary pioneer
 * tick, else a publisher.
 *
 * Marking a month as sent writes one entry for every report it counted. A
 * shared report without an entry, for a month before the next S-1, is a late
 * one, and that next S-1 counts it: nobody ticks anything. An entry belongs to
 * the publisher and the month of service, so a report is counted once, whatever
 * happens to it later, and the numbers that were sent never change.
 *
 * Months are sent in order. The first one may be the last month that ended or
 * the one before it, and every earlier month counts as sent: the reports then
 * held for the BASELINE_MONTHS before it get an entry of no S-1 (0/0), so only
 * one that comes in afterwards is late. Older months are history and are never
 * counted, nor are months before the publisher joined (see joined_index()).
 * Opening that first S-1 again keeps those entries and marks the months they
 * cover (an entry of no publisher, with the time it was marked in `category`),
 * so what came in since is still late when a first S-1 is marked anew, for the
 * same month or another.
 *
 * Months are indexes, year * 12 + (month - 1). Access follows Congregation
 * Records; only the Coordinator and the Secretary mark a month as sent or open
 * it again. The audit log holds the period and counts, never a name.
 */
final class Branch_Report {
	/** Categories in the order of the branch's form. */
	public const CATEGORIES = array( 'publishers', 'auxiliaryPioneers', 'regularPioneers' );

	/** Months before the first S-1 marked here whose reports can still come in late. */
	private const BASELINE_MONTHS = 6;

	private const MAX_REPORTS = 5000;

	/**
	 * The S-1 page of one month, for the console.
	 *
	 * @param int|null $month Calendar month; with no year, the month the page opens on.
	 * @param int|null $year  Calendar year.
	 * @return array<string,mixed>
	 */
	public static function get( ?int $month = null, ?int $year = null ): array {
		self::require_access();
		// Names of who has not reported are as private as the field-service list.
		Security::require_browser_session();
		if ( null === $month && null === $year ) {
			$index = self::opening_index( self::sent_months() );
		} else {
			$index = self::index( $month, $year );
		}
		$out = self::answer( $index );
		Security::require_audit( 'branch_report.view', 'branch_report', self::period_text( $index ), null, 'success', array( 'period' => self::period_text( $index ) ) );
		return $out;
	}

	/**
	 * The numbers alone, without a name, for the PDF.
	 *
	 * Exports::authorize_context() verifies the access first.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array<string,mixed>
	 */
	public static function summary( int $month, int $year ): array {
		$index  = self::index( $month, $year );
		$sent   = self::sent_months();
		$stored = $sent[ $index ] ?? null;
		return self::period( $index ) + array(
			'state'            => self::state( $index, $sent ),
			'sentAt'           => null === $stored ? null : $stored['sentAt'],
			'numbers'          => null === $stored ? self::numbers( $index, self::collect( $index, $sent ) ) : $stored['numbers'],
			'congregationName' => (string) ( Congregation_Profile::values()['congregationName'] ?? '' ),
		);
	}

	/**
	 * Mark a month's S-1 as sent.
	 *
	 * `reports` are the refs of the reports the page counted. One that came in
	 * after the page was opened is not in the numbers the person typed, so it is
	 * left for the next S-1; one that changed or went away stops the request.
	 *
	 * @param array<string,mixed> $input Exact month, year and reports.
	 * @return array<string,mixed> The month as get() answers it.
	 * @throws Domain_Error When this account or month cannot be marked, or a report changed.
	 */
	public static function send( array $input ): array {
		self::require_sender();
		Input::assert_exact_keys( $input, array( 'month', 'year', 'reports' ), 'branch report' );
		$index = self::index( $input['month'] ?? null, $input['year'] ?? null );
		$shown = Input::array( $input['reports'] ?? null, self::MAX_REPORTS, 'reports' );
		foreach ( $shown as $ref ) {
			if ( ! is_string( $ref ) || 1 !== preg_match( '/\A[a-f0-9]{16}\z/', $ref ) ) {
				throw new Domain_Error( 'The counted reports are not valid. Open the page again.' );
			}
		}
		$shown = array_fill_keys( $shown, true );
		self::exclusively(
			static function () use ( $index, $shown ): void {
				global $wpdb;
				$sent  = self::sent_months();
				$state = self::state( $index, $sent );
				if ( 'sent' === $state ) {
					throw new Domain_Error( 'This S-1 is already marked as sent.', 409, 'branch_report_sent' );
				}
				if ( 'open' !== $state ) {
					throw new Domain_Error( 'This month cannot be marked as sent now. Mark the earlier month first.', 409, 'branch_report_not_open' );
				}
				$found            = self::collect( $index, $sent );
				$found['counted'] = array_filter( $found['counted'], static fn( array $report ): bool => isset( $shown[ $report['ref'] ] ) );
				if ( count( $found['counted'] ) !== count( $shown ) ) {
					throw new Domain_Error( 'A report changed while this page was open. Check the numbers again.', 409, 'branch_report_changed' );
				}
				$period  = self::period( $index );
				$numbers = self::numbers( $index, $found );
				if ( array() === $sent ) {
					// Before the entries below: a report has one entry, and this S-1 counts it now.
					self::write_baseline( $index );
				}
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'branch_reports' ),
						array(
							'report_year'  => $period['year'],
							'report_month' => $period['month'],
							'numbers'      => wp_json_encode( $numbers, JSON_THROW_ON_ERROR ),
							'sent_by'      => get_current_user_id() > 0 ? get_current_user_id() : null,
							'sent_at'      => Input::now(),
						)
					)
				);
				foreach ( $found['counted'] as $report ) {
					$of = self::period( $report['index'] );
					Db::assert_write(
						$wpdb->insert(
							Tables::name( 'branch_report_entries' ),
							array(
								'participant_id' => $report['participantId'],
								'report_year'    => $of['year'],
								'report_month'   => $of['month'],
								'sent_year'      => $period['year'],
								'sent_month'     => $period['month'],
								'category'       => $report['category'],
								'bible_studies'  => $report['bibleStudies'],
								'hours'          => $report['hours'],
							)
						)
					);
				}
				Security::require_audit(
					'branch_report.sent',
					'branch_report',
					self::period_text( $index ),
					null,
					'success',
					array(
						'period' => self::period_text( $index ),
						'count'  => count( $found['counted'] ),
					)
				);
			}
		);
		return self::answer( $index );
	}

	/**
	 * Open the last sent S-1 again, as if it had not been marked.
	 *
	 * @param array<string,mixed> $input Exact month and year.
	 * @return array<string,mixed> The month as get() answers it.
	 * @throws Domain_Error When this account may not, or the month is not the last one sent.
	 */
	public static function reopen( array $input ): array {
		self::require_sender();
		Input::assert_exact_keys( $input, array( 'month', 'year' ), 'branch report' );
		$index = self::index( $input['month'] ?? null, $input['year'] ?? null );
		self::exclusively(
			static function () use ( $index ): void {
				global $wpdb;
				$sent = self::sent_months();
				if ( array_key_last( $sent ) !== $index ) {
					throw new Domain_Error( 'Only the last S-1 marked as sent can be opened again.', 409, 'branch_report_not_last' );
				}
				if ( ! self::may_reopen( $index, $sent ) ) {
					throw new Domain_Error( 'This was the first S-1 marked here, and it is too long ago to open it again.', 409, 'branch_report_first_too_old' );
				}
				$period = self::period( $index );
				if ( 1 === count( $sent ) ) {
					self::keep_baseline( $index, $sent[ $index ]['sentAt'] );
				} else {
					Db::assert_write(
						$wpdb->delete(
							Tables::name( 'branch_report_entries' ),
							array(
								'sent_year'  => $period['year'],
								'sent_month' => $period['month'],
							),
							array( '%d', '%d' )
						)
					);
				}
				Db::assert_write(
					$wpdb->delete(
						Tables::name( 'branch_reports' ),
						array(
							'report_year'  => $period['year'],
							'report_month' => $period['month'],
						),
						array( '%d', '%d' )
					)
				);
				Security::require_audit( 'branch_report.reopened', 'branch_report', self::period_text( $index ), null, 'success', array( 'period' => self::period_text( $index ) ) );
			}
		);
		return self::answer( $index );
	}

	/**
	 * What the apps' "Monthly summary (S-1)" card adds for the whole
	 * congregation: a finished sentence, so an app shows it as it is. Null when
	 * there is nothing to add, or this account does not see every group.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array{state:string,lateReports:int,note:string}|null
	 */
	public static function card( int $month, int $year ): ?array {
		if ( ! Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE ) ) {
			return null;
		}
		$index = self::index( $month, $year );
		$sent  = self::sent_months();
		$state = self::state( $index, $sent );
		if ( 'sent' === $state ) {
			$late  = (int) $sent[ $index ]['numbers']['lateReports'];
			$total = (int) $sent[ $index ]['numbers']['total']['reports'];
			// The card adds up the month's reports as they are now, so it says what was sent.
			$note = sprintf( 'S-1 sent on %s with %s', wp_date( 'j F Y', (int) strtotime( (string) $sent[ $index ]['sentAt'] ) ), 1 === $total ? '1 report' : $total . ' reports' );
			if ( $late > 0 ) {
				$note .= 1 === $late ? ', 1 of them a late report from an earlier month' : sprintf( ', %d of them late reports from earlier months', $late );
			}
			$note .= '. The numbers above are today’s and can differ. A report that comes in now counts in the next S-1.';
		} else {
			$counted = array_filter( self::collect( $index, $sent )['counted'], static fn( array $report ): bool => $report['index'] < $index );
			$late    = count( $counted );
			if ( 0 === $late ) {
				return null;
			}
			$parts  = array();
			$labels = array(
				'publishers'        => 'publishers',
				'auxiliaryPioneers' => 'auxiliary pioneers',
				'regularPioneers'   => 'regular pioneers',
			);
			$tally  = self::tally( $counted );
			foreach ( $labels as $category => $label ) {
				$figures = $tally[ $category ];
				if ( $figures['reports'] > 0 ) {
					$parts[] = sprintf( '%s %d (hours %s, Bible studies %d)', $label, $figures['reports'], (string) $figures['hours'], $figures['bibleStudies'] );
				}
			}
			$note = ( 1 === $late ? '1 late report from an earlier month also counts in this S-1' : sprintf( '%d late reports from earlier months also count in this S-1', $late ) )
				. ', not in the numbers above: ' . implode( '; ', $parts ) . '.';
		}
		return array(
			'state'       => $state,
			'lateReports' => $late,
			'note'        => $note,
		);
	}

	/**
	 * Where a report belongs on the S-1: the same rule as the apps' card.
	 *
	 * @param string $pioneer_status The publisher's pioneer status now.
	 * @param bool   $auxiliary      The report's auxiliary pioneer tick.
	 */
	public static function category( string $pioneer_status, bool $auxiliary ): string {
		if ( in_array( $pioneer_status, array( 'regular', 'special' ), true ) ) {
			return 'regularPioneers';
		}
		return $auxiliary ? 'auxiliaryPioneers' : 'publishers';
	}

	/**
	 * Forget which reports of a deleted publisher were counted. The numbers that
	 * were sent stay; they name nobody.
	 *
	 * Runs inside the caller's transaction.
	 *
	 * @param string $participant_id Publisher identifier.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->delete( Tables::name( 'branch_report_entries' ), array( 'participant_id' => $participant_id ), array( '%s' ) ),
			'The publisher\'s counted reports could not be removed.'
		);
	}

	/**
	 * One month as the page shows it.
	 *
	 * @param int $index Month index.
	 * @return array<string,mixed>
	 */
	private static function answer( int $index ): array {
		$sent   = self::sent_months();
		$state  = self::state( $index, $sent );
		$stored = $sent[ $index ] ?? null;
		$found  = self::collect( $index, $sent );
		$first  = array_key_first( $sent );
		$last   = array_key_last( $sent );
		$sender = null !== Capabilities::exact_notice_board_role( wp_get_current_user() );
		$by     = $stored['sentBy'] ?? 0;
		$late   = null === $stored
			? array_filter( $found['counted'], static fn( array $report ): bool => $report['index'] < $index )
			: self::late_entries( $index );
		return self::period( $index ) + array(
			'state'          => $state,
			// Null until a first S-1 is marked: then the one being marked is the start.
			'start'          => null === $first ? null : self::period( $first ),
			// The S-1 that counts what comes in late now.
			'next'           => null === $last ? null : self::period( $last + 1 ),
			'numbers'        => null === $stored ? self::numbers( $index, $found ) : $stored['numbers'],
			'late'           => array_map( array( self::class, 'shape' ), array_values( $late ) ),
			'leftOut'        => $found['leftOut'],
			'checkStatus'    => null === $stored && 'before' !== $state ? $found['checkStatus'] : array(),
			'missing'        => 'before' === $state ? array() : self::missing( $index ),
			'cameLater'      => null === $first ? array() : self::came_later( $index, $first ),
			'changed'        => null === $stored ? array() : self::changed( $index ),
			'sentAt'         => $stored['sentAt'] ?? null,
			'sentBy'         => $by > 0 ? ( User_Display_Names::by_ids( array( $by ) )[ $by ] ?? null ) : null,
			'canMarkSent'    => $sender && 'open' === $state,
			'canReopen'      => $sender && self::may_reopen( $index, $sent ),
			'countedReports' => $sender && 'open' === $state ? array_column( $found['counted'], 'ref' ) : array(),
		);
	}

	/**
	 * Where a month stands: `sent`; `open` (ended, and the next to be sent);
	 * `waiting` (ended, but an earlier month is not sent); `running` (not
	 * ended); `before` (counts as sent, from before the first one marked here).
	 *
	 * @param int              $index Month index.
	 * @param array<int,mixed> $sent  Sent months by index, in order.
	 */
	private static function state( int $index, array $sent ): string {
		$ended = self::last_ended_index();
		if ( isset( $sent[ $index ] ) ) {
			return 'sent';
		}
		if ( array() === $sent ) {
			if ( $index > $ended ) {
				return 'running';
			}
			return $index >= $ended - 1 ? 'open' : 'before';
		}
		if ( $index < array_key_first( $sent ) ) {
			return 'before';
		}
		if ( $index > $ended ) {
			return 'running';
		}
		return array_key_last( $sent ) + 1 === $index ? 'open' : 'waiting';
	}

	/**
	 * Whether a month's S-1 can be opened again: the last one sent. The very
	 * first one only while it could still be marked anew; otherwise it would
	 * become a month from before the start, and the reports that came in late
	 * for it would never be counted.
	 *
	 * @param int              $index Month index.
	 * @param array<int,mixed> $sent  Sent months by index, in order.
	 */
	private static function may_reopen( int $index, array $sent ): bool {
		return array_key_last( $sent ) === $index
			&& ( count( $sent ) > 1 || 'open' === self::state( $index, array() ) );
	}

	/**
	 * The month the page opens on: the next to be sent, or the last sent one
	 * while that month still runs.
	 *
	 * @param array<int,mixed> $sent Sent months by index, in order.
	 */
	private static function opening_index( array $sent ): int {
		return array() === $sent ? self::last_ended_index() : min( self::last_ended_index(), array_key_last( $sent ) + 1 );
	}

	/** The last calendar month that is over, in the site's time zone. */
	private static function last_ended_index(): int {
		$today = Input::today();
		return (int) substr( $today, 0, 4 ) * 12 + (int) substr( $today, 5, 2 ) - 2;
	}

	/**
	 * Every S-1 marked as sent, by month index, oldest first.
	 *
	 * @return array<int,array{sentAt:string,sentBy:int,numbers:array<string,mixed>}>
	 * @throws \RuntimeException When the sent months cannot be read safely.
	 */
	private static function sent_months(): array {
		$sent = array();
		foreach ( self::rows( 'SELECT report_year, report_month, numbers, sent_by, sent_at FROM %i ORDER BY report_year, report_month', array( Tables::name( 'branch_reports' ) ) ) as $row ) {
			$numbers = json_decode( (string) $row['numbers'], true );
			if ( ! is_array( $numbers ) || ! isset( $numbers['lateReports'] ) ) {
				throw new \RuntimeException( 'A sent branch report could not be read safely.' );
			}
			$sent[ (int) $row['report_year'] * 12 + (int) $row['report_month'] - 1 ] = array(
				'sentAt'  => str_replace( ' ', 'T', (string) $row['sent_at'] ) . 'Z',
				'sentBy'  => (int) $row['sent_by'],
				'numbers' => $numbers,
			);
		}
		return $sent;
	}

	/**
	 * What an S-1 that is not sent counts: the month's own reports and, when it
	 * is the next one to be sent, the late ones.
	 *
	 * `leftOut` are the reports that are not counted, because they are too old or
	 * from before the publisher joined: the month's own, until it is sent, and
	 * those for earlier months that came in since the last S-1.
	 * `checkStatus` are counted reports that do not fit the pioneer status of
	 * today, which is the only one there is; see status_doubt().
	 *
	 * @param int              $index Month index.
	 * @param array<int,mixed> $sent  Sent months by index, in order.
	 * @return array{counted:list<array<string,mixed>>,notShared:int,notSharedCredit:float,leftOut:list<array<string,mixed>>,checkStatus:list<array<string,mixed>>}
	 */
	private static function collect( int $index, array $sent ): array {
		$last     = array_key_last( $sent );
		$from     = null === $last ? 0 : self::late_from( array_key_first( $sent ) );
		$started  = null === $last ? null : self::started( $sent );
		$since    = null === $last ? '9999-12-31 23:59:59' : str_replace( array( 'T', 'Z' ), array( ' ', '' ), (string) $sent[ $last ]['sentAt'] );
		$collects = null !== $last && $last + 1 === $index;
		$period   = self::period( $index );
		$rows     = self::rows(
			'SELECT r.participant_id, r.year, r.month, r.ministry, r.bible_studies, r.hours, r.credit_hours, r.pioneer_aux, r.created_at,
			 p.first_name, p.last_name, p.pioneer_status, p.join_date, p.created_at added_at
			 FROM %i r
			 JOIN %i p ON p.id = r.participant_id
			 LEFT JOIN %i e ON e.participant_id = r.participant_id AND e.report_year = r.year AND e.report_month = r.month
			 WHERE (r.year = %d AND r.month = %d)
			   OR (e.participant_id IS NULL AND r.ministry = 1 AND (r.year * 12 + r.month - 1) < %d
			     AND ((r.year * 12 + r.month - 1) >= %d OR r.created_at >= %s))
			 ORDER BY r.year, r.month, p.last_name, p.first_name, p.id',
			array( Tables::name( 'field_service_reports' ), Tables::name( 'participants' ), Tables::name( 'branch_report_entries' ), $period['year'], $period['month'], $collects ? $index : 0, $from, $since )
		);
		$out      = array(
			'counted'         => array(),
			'notShared'       => 0,
			'notSharedCredit' => 0.0,
			'leftOut'         => array(),
			'checkStatus'     => array(),
		);
		$left_out = array();
		foreach ( $rows as $row ) {
			$of     = (int) $row['year'] * 12 + (int) $row['month'] - 1;
			$own    = $of === $index;
			$shared = 1 === (int) $row['ministry'];
			// A report for this month itself is only kept out by a Join date after it.
			$history = $own ? self::joined_index( $row, null ) > $of : ( $of < $from || self::joined_index( $row, $started ) > $of );
			if ( $history ) {
				if ( $own ? $shared && ! isset( $sent[ $index ] ) : (string) $row['created_at'] >= $since ) {
					$left_out[ (string) $row['participant_id'] ][] = array(
						'participantId' => (string) $row['participant_id'],
						'index'         => $of,
						'firstName'     => (string) $row['first_name'],
						'lastName'      => (string) $row['last_name'],
					);
				}
				continue;
			}
			if ( ! $shared ) {
				++$out['notShared'];
				$out['notSharedCredit'] += (float) $row['credit_hours'];
				continue;
			}
			$report = array(
				'participantId'   => (string) $row['participant_id'],
				'firstName'       => (string) $row['first_name'],
				'lastName'        => (string) $row['last_name'],
				'index'           => $of,
				'fieldMissionary' => 'field_missionary' === $row['pioneer_status'],
				'creditHours'     => round( (float) $row['credit_hours'], 2 ),
			) + self::figures( $row, self::category( (string) $row['pioneer_status'], 1 === (int) $row['pioneer_aux'] ) );

			$report['ref']    = substr( hash( 'sha256', implode( '|', array( $report['participantId'], $of, $report['category'], $report['bibleStudies'], (string) $report['hours'], (string) $report['creditHours'] ) ) ), 0, 16 );
			$out['counted'][] = $report;
			$doubt            = self::status_doubt( (string) $row['pioneer_status'], 1 === (int) $row['pioneer_aux'], (float) $report['hours'] );
			if ( null !== $doubt ) {
				$out['checkStatus'][] = self::shape( $report ) + array( 'reason' => $doubt );
			}
		}
		foreach ( $left_out as $reports ) {
			$out['leftOut'][] = array(
				'participantId' => $reports[0]['participantId'],
				'firstName'     => $reports[0]['firstName'],
				'lastName'      => $reports[0]['lastName'],
				'reports'       => count( $reports ),
				'from'          => self::period( $reports[0]['index'] ),
				'to'            => self::period( $reports[ count( $reports ) - 1 ]['index'] ),
			);
		}
		return $out;
	}

	/**
	 * Everything the page and the PDF print for a month that is not sent, and
	 * what is stored when it is.
	 *
	 * @param int                 $index Month index.
	 * @param array<string,mixed> $found See collect().
	 * @return array<string,mixed>
	 */
	private static function numbers( int $index, array $found ): array {
		$period  = self::period( $index );
		$weekend = null;
		foreach ( Meeting_Attendance::summary( $period['month'] >= 9 ? $period['year'] + 1 : $period['year'] )['months'] as $month ) {
			if ( (int) $month['month'] === $period['month'] && (int) $month['year'] === $period['year'] ) {
				$weekend = $month['weekend']['average'];
			}
		}
		// As the S-10 counts them: whoever shared in at least one of the last six months.
		// Somebody who joined after this month was still active in the former congregation.
		$last_day = ( new \DateTimeImmutable( self::period_text( $index ) . '-01', new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-t' );
		$active   = self::rows(
			'SELECT COUNT(DISTINCT r.participant_id) publishers
			 FROM %i r
			 JOIN %i p ON p.id = r.participant_id
			 WHERE r.ministry = 1 AND (r.year * 12 + r.month - 1) BETWEEN %d AND %d
			   AND (p.join_date IS NULL OR p.join_date <= %s)',
			array( Tables::name( 'field_service_reports' ), Tables::name( 'participants' ), $index - 5, $index, $last_day )
		);
		return self::tally( $found['counted'] ) + array(
			'lateReports'       => count( array_filter( $found['counted'], static fn( array $report ): bool => $report['index'] < $index ) ),
			'fieldMissionaries' => count( array_filter( $found['counted'], static fn( array $report ): bool => $report['fieldMissionary'] && 'publishers' === $report['category'] ) ),
			'notShared'         => $found['notShared'],
			'creditHours'       => round( $found['notSharedCredit'] + array_sum( array_column( $found['counted'], 'creditHours' ) ), 2 ),
			'missing'           => count( self::missing( $index ) ),
			'activePublishers'  => (int) ( $active[0]['publishers'] ?? 0 ),
			'weekendAttendance' => null === $weekend ? null : (int) $weekend,
		);
	}

	/**
	 * Add reports up by category, and all together.
	 *
	 * @param array<int,array<string,mixed>> $reports Counted reports.
	 * @return array<string,array{reports:int,bibleStudies:int,hours:float}>
	 */
	private static function tally( array $reports ): array {
		$out = array_fill_keys(
			array_merge( self::CATEGORIES, array( 'total' ) ),
			array(
				'reports'      => 0,
				'bibleStudies' => 0,
				'hours'        => 0.0,
			)
		);
		foreach ( $reports as $report ) {
			foreach ( array( $report['category'], 'total' ) as $key ) {
				++$out[ $key ]['reports'];
				$out[ $key ]['bibleStudies'] += $report['bibleStudies'];
				$out[ $key ]['hours']         = round( $out[ $key ]['hours'] + (float) $report['hours'], 2 );
			}
		}
		return $out;
	}

	/**
	 * Active publishers of the month without a saved report, as the Field
	 * Service page lists them.
	 *
	 * @param int $index Month index.
	 * @return list<array{participantId:string,firstName:string,lastName:string,group:string}>
	 */
	private static function missing( int $index ): array {
		$period = self::period( $index );
		$first  = new \DateTimeImmutable( self::period_text( $index ) . '-01', new \DateTimeZone( 'UTC' ) );
		return array_map(
			static fn( array $row ): array => array(
				'participantId' => (string) $row['id'],
				'firstName'     => (string) $row['first_name'],
				'lastName'      => (string) $row['last_name'],
				'group'         => (string) $row['label'],
			),
			self::rows(
				'SELECT p.id, p.first_name, p.last_name, g.label
				 FROM %i p
				 JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 LEFT JOIN %i r ON r.participant_id = p.id AND r.year = %d AND r.month = %d
				 WHERE r.id IS NULL AND p.active = 1
				   AND (p.join_date IS NULL OR p.join_date <= %s)
				   AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY g.display_order, g.label, p.last_name, p.first_name, p.id',
				array( Tables::name( 'participants' ), Tables::name( 'groups' ), Tables::name( 'field_service_reports' ), $period['year'], $period['month'], $first->format( 'Y-m-t' ), $first->format( 'Y-m-d' ) )
			)
		);
	}

	/**
	 * The late reports a sent S-1 counted, as it counted them.
	 *
	 * @param int $index Month index of the S-1.
	 * @return list<array<string,mixed>>
	 */
	private static function late_entries( int $index ): array {
		$period = self::period( $index );
		$late   = array();
		foreach ( self::rows(
			'SELECT e.participant_id, e.report_year, e.report_month, e.category, e.bible_studies, e.hours, p.first_name, p.last_name
			 FROM %i e JOIN %i p ON p.id = e.participant_id
			 WHERE e.sent_year = %d AND e.sent_month = %d AND NOT (e.report_year = e.sent_year AND e.report_month = e.sent_month)
			 ORDER BY e.report_year, e.report_month, p.last_name, p.first_name, p.id',
			array( Tables::name( 'branch_report_entries' ), Tables::name( 'participants' ), $period['year'], $period['month'] )
		) as $row ) {
			$late[] = array(
				'participantId' => (string) $row['participant_id'],
				'firstName'     => (string) $row['first_name'],
				'lastName'      => (string) $row['last_name'],
				'index'         => (int) $row['report_year'] * 12 + (int) $row['report_month'] - 1,
			) + self::figures( $row, (string) $row['category'] );
		}
		return $late;
	}

	/**
	 * The reports a sent S-1 counted that say something else now. Nothing is
	 * carried over; the page only shows them. A later change of the publisher's
	 * pioneer status is not a change of the report.
	 *
	 * @param int $index Month index of the S-1.
	 * @return list<array<string,mixed>>
	 */
	private static function changed( int $index ): array {
		$period  = self::period( $index );
		$changed = array();
		foreach ( self::rows(
			'SELECT e.participant_id, e.report_year, e.report_month, e.category, e.bible_studies, e.hours, p.first_name, p.last_name,
			 r.ministry, r.pioneer_aux, r.bible_studies now_studies, r.hours now_hours
			 FROM %i e
			 JOIN %i p ON p.id = e.participant_id
			 LEFT JOIN %i r ON r.participant_id = e.participant_id AND r.year = e.report_year AND r.month = e.report_month
			 WHERE e.sent_year = %d AND e.sent_month = %d
			 ORDER BY p.last_name, p.first_name, p.id, e.report_year, e.report_month',
			array( Tables::name( 'branch_report_entries' ), Tables::name( 'participants' ), Tables::name( 'field_service_reports' ), $period['year'], $period['month'] )
		) as $row ) {
			$old = self::figures( $row, (string) $row['category'] );
			$now = null;
			if ( null !== $row['ministry'] && 1 === (int) $row['ministry'] ) {
				$now = self::figures(
					array(
						'bible_studies' => $row['now_studies'],
						'hours'         => $row['now_hours'],
					),
					'regularPioneers' === $old['category'] ? $old['category'] : self::category( 'none', 1 === (int) $row['pioneer_aux'] )
				);
				if ( array( $old['category'], $old['bibleStudies'], (float) $old['hours'] ) === array( $now['category'], $now['bibleStudies'], (float) $now['hours'] ) ) {
					continue;
				}
			}
			$changed[] = self::period( (int) $row['report_year'] * 12 + (int) $row['report_month'] - 1 ) + array(
				'participantId' => (string) $row['participant_id'],
				'firstName'     => (string) $row['first_name'],
				'lastName'      => (string) $row['last_name'],
				'sent'          => $old,
				// Null when the report says now that the publisher did not share, or is gone.
				'now'           => $now,
				'deleted'       => null === $row['ministry'],
			);
		}
		return $changed;
	}

	/**
	 * This month's reports that came in after its S-1, and which S-1 counted
	 * them. `countedIn` is null while the next one is not sent.
	 *
	 * @param int $index Month index.
	 * @param int $first Month index of the first S-1 marked here.
	 * @return list<array<string,mixed>>
	 */
	private static function came_later( int $index, int $first ): array {
		if ( $index < self::late_from( $first ) ) {
			return array();
		}
		$period = self::period( $index );
		$sent   = self::sent_months();
		if ( $index > array_key_last( $sent ) ) {
			return array();
		}
		$later = array();
		foreach ( self::rows(
			'SELECT r.participant_id, p.first_name, p.last_name, p.join_date, p.created_at added_at, e.participant_id counted, e.sent_year, e.sent_month
			 FROM %i r
			 JOIN %i p ON p.id = r.participant_id
			 LEFT JOIN %i e ON e.participant_id = r.participant_id AND e.report_year = r.year AND e.report_month = r.month
			 WHERE r.year = %d AND r.month = %d AND r.ministry = 1
			   AND (e.participant_id IS NULL OR (e.sent_year > 0 AND NOT (e.sent_year = r.year AND e.sent_month = r.month)))
			 ORDER BY p.last_name, p.first_name, p.id',
			array( Tables::name( 'field_service_reports' ), Tables::name( 'participants' ), Tables::name( 'branch_report_entries' ), $period['year'], $period['month'] )
		) as $row ) {
			if ( null === $row['counted'] && self::joined_index( $row, self::started( $sent ) ) > $index ) {
				continue;
			}
			$later[] = array(
				'participantId' => (string) $row['participant_id'],
				'firstName'     => (string) $row['first_name'],
				'lastName'      => (string) $row['last_name'],
				'countedIn'     => null === $row['counted'] ? null : array(
					'month' => (int) $row['sent_month'],
					'year'  => (int) $row['sent_year'],
				),
			);
		}
		return $later;
	}

	/**
	 * When a first S-1 was marked here for the first time, also if that one was
	 * opened again since.
	 *
	 * @param array<int,array<string,mixed>> $sent Sent months by index, in order; at least one.
	 * @return string UTC, as in sent_months().
	 */
	private static function started( array $sent ): string {
		$marked = array_column(
			self::rows( 'SELECT category FROM %i WHERE participant_id = %s AND category <> %s', array( Tables::name( 'branch_report_entries' ), '', '' ) ),
			'category'
		);
		return min( array( (string) $sent[ array_key_first( $sent ) ]['sentAt'], ...$marked ) );
	}

	/**
	 * The first month a publisher's reports belong to this congregation.
	 *
	 * The Join date says it. Without one, somebody added after the first S-1 was
	 * marked counts from the month before that: old months on the record come from
	 * the former congregation, which reported them. Anybody who was here already
	 * then has no such month (0).
	 *
	 * @param array<string,mixed> $row     Row with join_date and added_at.
	 * @param string|null         $started When the first S-1 was marked, in UTC; null before that.
	 */
	private static function joined_index( array $row, ?string $started ): int {
		if ( null !== $row['join_date'] ) {
			return self::date_index( (string) $row['join_date'] );
		}
		if ( null === $started ) {
			return 0;
		}
		$utc   = new \DateTimeZone( 'UTC' );
		$added = new \DateTimeImmutable( (string) $row['added_at'], $utc );
		if ( $added <= new \DateTimeImmutable( $started, $utc ) ) {
			return 0;
		}
		return self::date_index( $added->setTimezone( wp_timezone() )->format( 'Y-m-d' ) ) - 1;
	}

	/**
	 * Why a report may be in the wrong row: only today's pioneer status is known.
	 *
	 * @param string $pioneer_status The publisher's pioneer status now.
	 * @param bool   $auxiliary      The report's auxiliary pioneer tick.
	 * @param float  $hours          The report's hours; 0 for none.
	 * @return 'noHours'|'auxiliary'|'hours'|null
	 */
	private static function status_doubt( string $pioneer_status, bool $auxiliary, float $hours ): ?string {
		if ( 'regularPioneers' === self::category( $pioneer_status, $auxiliary ) ) {
			return $auxiliary ? 'auxiliary' : ( $hours > 0 ? null : 'noHours' );
		}
		return 'none' === $pioneer_status && ! $auxiliary && $hours > 0 ? 'hours' : null;
	}

	/**
	 * The first month whose reports can still come in late.
	 *
	 * @param int $first Month index of the first S-1.
	 */
	private static function late_from( int $first ): int {
		return min( array( $first - self::BASELINE_MONTHS, ...self::covered_months() ) );
	}

	/**
	 * The months whose reports were given an entry when a first S-1 was marked
	 * that was opened again. The entry of no publisher marks such a month, also
	 * one without any report.
	 *
	 * @return list<int> Month indexes.
	 */
	private static function covered_months(): array {
		return array_map(
			static fn( array $row ): int => (int) $row['covered'],
			self::rows( 'SELECT report_year * 12 + report_month - 1 covered FROM %i WHERE participant_id = %s', array( Tables::name( 'branch_report_entries' ), '' ) )
		);
	}

	/**
	 * Give the reports held from before the first S-1 an entry of no S-1.
	 *
	 * It reaches back as far as a report can be late; see late_from(). In a month
	 * that an earlier first S-1 covered, what has no entry came in
	 * since then: it stays without one, and so late.
	 *
	 * @param int $first Month index of the first S-1.
	 */
	private static function write_baseline( int $first ): void {
		self::write_entries( 'DELETE FROM %i WHERE sent_year = 0 AND (report_year * 12 + report_month - 1) >= %d', array( $first ) );
		foreach ( array_diff( range( self::late_from( $first ), $first - 1 ), self::covered_months() ) as $index ) {
			$of = self::period( $index );
			self::write_entries(
				'INSERT INTO %i (participant_id, report_year, report_month)
				 SELECT participant_id, year, month FROM %i WHERE ministry = 1 AND year = %d AND month = %d',
				array( Tables::name( 'field_service_reports' ), $of['year'], $of['month'] )
			);
		}
	}

	/**
	 * Open the first S-1 again without forgetting what it counted: its reports
	 * become ones from before a first S-1, in case a later month is chosen for
	 * that now. Marking the same or an earlier month takes them back.
	 *
	 * @param int    $first   Month index of the first S-1.
	 * @param string $sent_at When it was marked; see started().
	 */
	private static function keep_baseline( int $first, string $sent_at ): void {
		$period = self::period( $first );
		self::write_entries(
			'UPDATE %i SET sent_year = 0, sent_month = 0, category = %s, bible_studies = 0, hours = NULL WHERE sent_year = %d AND sent_month = %d',
			array( '', $period['year'], $period['month'] )
		);
		foreach ( array_diff( range( self::late_from( $first ), $first ), self::covered_months() ) as $index ) {
			$of = self::period( $index );
			self::write_entries( 'INSERT INTO %i (participant_id, report_year, report_month, category) VALUES (%s, %d, %d, %s)', array( '', $of['year'], $of['month'], $sent_at ) );
		}
	}

	/**
	 * Change the entries, or refuse.
	 *
	 * @param string           $sql  Query with placeholders; the first is the entries table.
	 * @param array<int,mixed> $args Values for the others.
	 * @throws \RuntimeException When they cannot be stored.
	 */
	private static function write_entries( string $sql, array $args ): void {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller passes a fixed query; its values are prepared here.
		$written = $wpdb->query( $wpdb->prepare( $sql, Tables::name( 'branch_report_entries' ), ...$args ) );
		if ( false === $written || Db::has_error() ) {
			throw new \RuntimeException( 'The counted reports could not be stored.' );
		}
	}

	/**
	 * A late report as the page lists it.
	 *
	 * @param array<string,mixed> $report Counted report.
	 * @return array<string,mixed>
	 */
	private static function shape( array $report ): array {
		return self::period( $report['index'] ) + array(
			'participantId' => (string) $report['participantId'],
			'firstName'     => $report['firstName'],
			'lastName'      => $report['lastName'],
			'category'      => $report['category'],
			'bibleStudies'  => $report['bibleStudies'],
			'hours'         => $report['hours'],
		);
	}

	/**
	 * What a report adds to an S-1.
	 *
	 * @param array<string,mixed> $row      Row with bible_studies and hours.
	 * @param string              $category See category().
	 * @return array{category:string,bibleStudies:int,hours:float|null}
	 */
	private static function figures( array $row, string $category ): array {
		return array(
			'category'     => $category,
			'bibleStudies' => (int) $row['bible_studies'],
			'hours'        => null === $row['hours'] ? null : round( (float) $row['hours'], 2 ),
		);
	}

	/**
	 * Read rows, or refuse.
	 *
	 * @param string           $sql  Query with placeholders.
	 * @param array<int,mixed> $args Values for them.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the rows cannot be read safely.
	 */
	private static function rows( string $sql, array $args ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller passes a fixed query; its values are prepared here.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The branch report could not be read safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * One change at a time: two people pressing the button together get one S-1.
	 *
	 * @param callable(): void $write Work in one transaction.
	 */
	private static function exclusively( callable $write ): void {
		Db::with_advisory_lock(
			Db::advisory_lock_name( 'clm_branch_report_', 32, 'branch-report' ),
			5,
			static fn() => Db::transaction( $write ),
			static function (): void {
				throw new Domain_Error( 'Somebody else is changing this S-1. Try again.', 409, 'branch_report_busy' );
			}
		);
	}

	/**
	 * Check a month and year, and answer their index.
	 *
	 * @param mixed $month Calendar month.
	 * @param mixed $year  Calendar year.
	 */
	private static function index( mixed $month, mixed $year ): int {
		return Input::integer( $year, 2000, 2200, 'year' ) * 12 + Input::integer( $month, 1, 12, 'month' ) - 1;
	}

	/**
	 * The month index a stored date falls in.
	 *
	 * @param string $date Y-m-d.
	 */
	private static function date_index( string $date ): int {
		return (int) substr( $date, 0, 4 ) * 12 + (int) substr( $date, 5, 2 ) - 1;
	}

	/**
	 * A month index as month and year.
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
	 * A month index as Y-m.
	 *
	 * @param int $index Month index.
	 */
	private static function period_text( int $index ): string {
		return sprintf( '%04d-%02d', intdiv( $index, 12 ), $index % 12 + 1 );
	}

	/**
	 * Require congregation-wide roster and field-service management.
	 *
	 * @throws Domain_Error When the account does not manage every active group.
	 */
	private static function require_access(): void {
		Security::require_cap( Capabilities::MANAGE_GROUP_MEMBERS );
		Security::require_cap( Capabilities::MANAGE_FIELD_SERVICE );
		if ( ! Security::can_all_active_groups( Capabilities::MANAGE_GROUP_MEMBERS ) || ! Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE ) ) {
			throw new Domain_Error( 'The branch report requires access to every active group.', 403, 'congregation_scope_required' );
		}
	}

	/**
	 * Require the Coordinator or the Secretary, in a browser session.
	 *
	 * @throws Domain_Error When the account has another role.
	 */
	private static function require_sender(): void {
		self::require_access();
		Security::require_browser_session();
		if ( null === Capabilities::exact_notice_board_role( wp_get_current_user() ) ) {
			throw new Domain_Error( 'Only the Coordinator or Secretary can do this.', 403, 'branch_report_forbidden' );
		}
	}
}
