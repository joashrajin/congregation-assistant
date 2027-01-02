<?php
/**
 * Away dates a publisher adds or removes from their own phone.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A publisher can add their own away dates from the app at any time so
 * schedulers see unavailability before assigning new parts. If an absence
 * covers a date where they already hold a part it would rule them out of
 * (using the schedulers' own rules: a weekend-only absence doesn't clash with
 * a midweek part, and field-service leads only count absences from both
 * meetings), the away period is still saved immediately and the overlapping
 * parts are returned as non-blocking clashes. Existing published parts are
 * never unassigned or altered; the publisher can send a "can't do this part"
 * notice for eligible clashes or withdraw hospitality on a talk. Saving the
 * dates tells nobody, so an app that can't show the clashes (an older one)
 * still gets a refusal that names the parts.
 *
 * Periods are stored exactly as WordPress stores them, through the same
 * validation. The publisher can remove only the periods they added in the
 * app; the secretary's entries show without their notes.
 */
final class Away_Self_Service {
	/** Longest absence the app accepts, in days; longer ones go through the secretary. */
	public const MAX_LENGTH_DAYS = 366;

	/** How far ahead an absence may start, in days. */
	public const MAX_START_AHEAD_DAYS = 730;

	/** Most assignment rows one clash check reads per schedule. */
	private const CLASH_ROW_LIMIT = 1000;

	/** Most clashing parts named in the refusal an older app gets. */
	private const CLASH_NAMES = 4;

	/** A clash that is hosting a visiting speaker, named as on the Overview. */
	private const HOST_LABEL = 'Hospitality host';

	/**
	 * The publisher's current and upcoming away dates.
	 *
	 * @param string $participant_id The device's publisher.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the stored availability cannot be read.
	 */
	public static function overview( string $participant_id ): array {
		$row   = Participants::row_for_self_service( $participant_id );
		$state = Participants::self_away_state( $row );
		$today = Input::today();
		$out   = array();
		foreach ( $state['periods'] as $index => $period ) {
			if ( $period['end'] < $today ) {
				continue;
			}
			$own   = true === $state['addedInApp'][ $index ];
			$out[] = array(
				// Only the publisher's own periods can be removed, so only they carry a key.
				'key'        => $own ? Participants::away_period_key( $period ) : null,
				'start'      => $period['start'],
				'end'        => $period['end'],
				'days'       => Congregation_Profile::normalize_away_scope( $period['days'] ),
				// The secretary's notes about a publisher stay in WordPress.
				'note'       => $own ? $period['note'] : '',
				'addedInApp' => $own,
			);
		}
		usort( $out, static fn( array $left, array $right ): int => array( $left['start'], $left['end'], $left['days'] ) <=> array( $right['start'], $right['end'], $right['days'] ) );
		return array(
			'today'         => $today,
			'periods'       => $out,
			'canAdd'        => count( $state['periods'] ) < Participants::MAX_AWAY_PERIODS,
			'maxLengthDays' => self::MAX_LENGTH_DAYS,
			'latestStart'   => self::shift( $today, self::MAX_START_AHEAD_DAYS ),
			'noteMaxLength' => Participants::MAX_AWAY_NOTE_LENGTH,
		);
	}

	/**
	 * Add one away period, returning any overlapping published parts as non-blocking clashes.
	 *
	 * The same period with the same note again (the first answer was lost) gives
	 * the same answer, clashes included, and writes nothing.
	 *
	 * @param string              $participant_id The device's publisher.
	 * @param array<string,mixed> $input          Exactly start, end, days and note.
	 * @param bool                $shows_clashes  Whether the app shows the `clashes` of the answer. One that doesn't is refused instead, with the parts in the message.
	 * @return array<string,mixed> The away dates after the change, plus an additive `clashes` list.
	 * @throws Domain_Error When the period is invalid or already saved, or covers a part and the app can't show that.
	 */
	public static function add( string $participant_id, array $input, bool $shows_clashes = true ): array {
		Input::assert_exact_keys( $input, array( 'start', 'end', 'days', 'note' ), 'away period' );
		foreach ( array( 'start', 'end', 'days', 'note' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				throw new Domain_Error( 'An away period needs exactly start, end, days and note.' );
			}
		}
		$participant_id = Input::id( $participant_id, 'participantId' );
		$period         = array(
			'start' => (string) Input::date( $input['start'], 'start' ),
			'end'   => (string) Input::date( $input['end'], 'end' ),
			'days'  => Input::enum( $input['days'], array( 'both', 'midweek', 'weekend' ), 'days' ),
			'note'  => Input::text( $input['note'], Participants::MAX_AWAY_NOTE_LENGTH, 'note' ),
		);
		$today          = Input::today();
		if ( $period['start'] < $today ) {
			throw new Domain_Error( 'Away dates can’t start in the past.', 400, 'away_start_past' );
		}
		if ( $period['end'] < $period['start'] ) {
			throw new Domain_Error( 'The last day can’t be before the first day.', 400, 'away_end_before_start' );
		}
		if ( $period['end'] > self::shift( $period['start'], self::MAX_LENGTH_DAYS - 1 ) ) {
			throw new Domain_Error( 'Away dates in the app can cover at most a year. For a longer time away, talk to the secretary.', 400, 'away_period_too_long' );
		}
		if ( $period['start'] > self::shift( $today, self::MAX_START_AHEAD_DAYS ) ) {
			throw new Domain_Error( 'Away dates in the app can start at most two years ahead.', 400, 'away_start_too_far' );
		}
		$clashes = array();
		Access::with_provisioning_lock(
			static function () use ( $participant_id, $period, $shows_clashes, &$clashes ): void {
				Db::transaction(
					static function () use ( $participant_id, $period, $shows_clashes, &$clashes ): void {
						$row      = Participants::lock_for_self_service( $participant_id );
						$state    = Participants::self_away_state( $row );
						$saved    = false;
						$repeated = false;
						foreach ( $state['periods'] as $index => $existing ) {
							if (
								$existing['start'] === $period['start'] && $existing['end'] === $period['end']
								&& Congregation_Profile::normalize_away_scope( $existing['days'] ) === $period['days']
							) {
								$saved    = true;
								$repeated = $repeated || ( true === $state['addedInApp'][ $index ] && $existing['note'] === $period['note'] );
							}
						}
						if ( $saved && $repeated && $shows_clashes ) {
							$clashes = self::clashes( $participant_id, $period['start'], $period['end'], $period['days'] );
							return;
						}
						if ( $saved ) {
							throw new Domain_Error( 'These away dates are already saved.', 409, 'away_period_exists' );
						}
						if ( count( $state['periods'] ) >= Participants::MAX_AWAY_PERIODS ) {
							throw new Domain_Error( 'You have too many away dates saved. Ask the secretary to remove old ones.', 409, 'away_period_limit' );
						}
						$clashes = self::clashes( $participant_id, $period['start'], $period['end'], $period['days'] );
						if ( ! $shows_clashes && array() !== $clashes ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
							throw new Domain_Error( self::clash_message( $clashes ), 409, 'away_period_clashes' );
						}
						$periods   = $state['periods'];
						$periods[] = $period;
						Participants::write_self_away_periods( $row, $periods, array_merge( $state['addedInApp'], array( true ) ) );
						// The dates are private: the audit names only the publisher.
						Security::require_audit( 'participant.away_self_add', 'participant', $participant_id, (int) $row['group_id'], 'success', array( 'count' => count( $periods ) ) );
					}
				);
			}
		);
		return self::overview( $participant_id ) + array( 'clashes' => $clashes );
	}

	/**
	 * Remove one away period the publisher added in the app.
	 *
	 * @param string              $participant_id The device's publisher.
	 * @param array<string,mixed> $input          Exactly `key`, from the publisher's own period in overview().
	 * @return array<string,mixed> The away dates after the change.
	 * @throws Domain_Error When the period is the secretary's or no longer saved.
	 */
	public static function remove( string $participant_id, array $input ): array {
		Input::assert_exact_keys( $input, array( 'key' ), 'away period' );
		$key = $input['key'] ?? null;
		if ( ! is_string( $key ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
			throw new Domain_Error( 'Invalid key.' );
		}
		$participant_id = Input::id( $participant_id, 'participantId' );
		Access::with_provisioning_lock(
			static function () use ( $participant_id, $key ): void {
				Db::transaction(
					static function () use ( $participant_id, $key ): void {
						$row   = Participants::lock_for_self_service( $participant_id );
						$state = Participants::self_away_state( $row );
						// Remove the publisher's own copy, never a matching one the secretary entered.
						$periods = array();
						$flags   = array();
						$removed = false;
						foreach ( $state['periods'] as $index => $period ) {
							$own = true === $state['addedInApp'][ $index ];
							if ( ! $removed && $own && Participants::away_period_key( $period ) === $key ) {
								$removed = true;
								continue;
							}
							$periods[] = $period;
							$flags[]   = $own;
						}
						if ( ! $removed ) {
							throw new Domain_Error( 'These away dates aren’t saved any more, or the secretary changed them. Ask the secretary to change them.', 409, 'away_period_not_yours' );
						}
						Participants::write_self_away_periods( $row, $periods, $flags );
						Security::require_audit( 'participant.away_self_remove', 'participant', $participant_id, (int) $row['group_id'], 'success', array( 'count' => count( $periods ) ) );
					}
				);
			}
		);
		return self::overview( $participant_id );
	}

	/**
	 * The parts this publisher holds that an absence would rule them out of.
	 *
	 * Uses the schedulers' rules: a midweek part on its meeting's actual date,
	 * a support duty on the meetings its role covers, a public-talk role (hosting
	 * a visiting speaker too) on the weekend meeting day, and a field-service
	 * lead only for an absence from both meetings. Cancelled meetings and talks
	 * don't count, nor do parts the publisher can't see: a Bible Study kept aside
	 * during a circuit visit, the opening and closing comments that follow from
	 * being chairman, and parts that wait to be published. Whoever publishes
	 * those is told that the publisher is away (Schedule_Drafts::detail()). Runs
	 * inside the caller's transaction, after the publisher's row is locked.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @param string $start          First day away.
	 * @param string $end            Last day away.
	 * @param string $days           both, midweek or weekend.
	 * @return array Soonest first.
	 * @phpstan-return list<array{date:string,label:string,noticeTarget:?string,canNotify:bool,alreadyNotified:bool,isHospitalityHost:bool}>
	 * @throws \RuntimeException When the parts cannot be read safely.
	 */
	public static function clashes( string $participant_id, string $start, string $end, string $days ): array {
		global $wpdb;
		$rules = array(
			'away_periods' => wp_json_encode(
				array(
					array(
						'start' => $start,
						'end'   => $end,
						'days'  => $days,
						'note'  => '',
					),
				)
			),
		);
		$away  = static fn( ?string $date, string $meeting ): bool => is_string( $date )
			&& $date >= $start && $date <= $end
			&& ! Schedule::available_on_date_for_rules( $rules, $date, $meeting );
		// Meeting weeks are filed by month, and a week can belong to the month
		// before or after the date its meeting is held.
		$from    = ( new \DateTimeImmutable( $start, new \DateTimeZone( 'UTC' ) ) )->modify( 'first day of -1 month' );
		$to      = ( new \DateTimeImmutable( $end, new \DateTimeZone( 'UTC' ) ) )->modify( 'first day of +1 month' );
		$window  = array( (int) $from->format( 'Y' ), (int) $from->format( 'Y' ), (int) $from->format( 'n' ), (int) $to->format( 'Y' ), (int) $to->format( 'Y' ), (int) $to->format( 'n' ) );
		$clashes = array();

		$meeting_rows = self::rows(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The month window and the limit are spread in.
			$wpdb->prepare(
				'SELECT a.id,a.role,p.title,p.part_type,p.delegated,w.id AS week_id,w.week_date,w.month,w.year
				 FROM %i a
				 INNER JOIN %i p ON p.id = a.meeting_part_id
				 INNER JOIN %i w ON w.id = p.meeting_week_id
				 WHERE a.participant_id = %s AND a.is_draft = 0
				   AND (w.year > %d OR (w.year = %d AND w.month >= %d))
				   AND (w.year < %d OR (w.year = %d AND w.month <= %d))
				 ORDER BY w.year,w.month,BINARY w.id,BINARY a.id LIMIT %d FOR UPDATE',
				Tables::name( 'assignments' ),
				Tables::name( 'meeting_parts' ),
				Tables::name( 'meeting_weeks' ),
				$participant_id,
				...array_merge( $window, array( self::CLASH_ROW_LIMIT + 1 ) )
			)
		);
		$support_rows = self::rows(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The month window and the limit are spread in.
			$wpdb->prepare(
				'SELECT a.id,a.role,w.id AS week_id,w.week_date,w.month,w.year
				 FROM %i a
				 INNER JOIN %i w ON w.id = a.meeting_week_id
				 WHERE a.participant_id = %s AND a.is_draft = 0
				   AND (w.year > %d OR (w.year = %d AND w.month >= %d))
				   AND (w.year < %d OR (w.year = %d AND w.month <= %d))
				 ORDER BY w.year,w.month,BINARY w.id,BINARY a.id LIMIT %d FOR UPDATE',
				Tables::name( 'support_assignments' ),
				Tables::name( 'meeting_weeks' ),
				$participant_id,
				...array_merge( $window, array( self::CLASH_ROW_LIMIT + 1 ) )
			)
		);
		$calendars = self::week_calendars( array_merge( $meeting_rows, $support_rows ) );
		foreach ( $meeting_rows as $row ) {
			$calendar = $calendars[ (string) $row['week_id'] ] ?? null;
			if ( null === $calendar || null === $calendar['effectiveMeeting'] ) {
				continue;
			}
			$part_type = (string) ( $row['part_type'] ?? '' );
			// A circuit visit keeps the Bible Study assignment aside, unseen, as
			// the scheduler does (Schedule::week_assignment_context()).
			if ( $calendar['circuitVisit'] && 'cbs' === $part_type ) {
				continue;
			}
			// The chairman's opening and closing comments follow from the chairman
			// part, which is checked on its own; the Overview leaves them out too.
			if (
				'chairman' === (string) $row['role']
				&& in_array( $part_type, Schedule::CHAIRMAN_DERIVED_TYPES, true )
				&& empty( $row['delegated'] )
			) {
				continue;
			}
			if ( $away( $calendar['effectiveMeeting'], 'midweek' ) ) {
				$title     = trim( Schedule::assignment_title( (string) $row['role'], (string) $row['title'] ) );
				$clashes[] = array(
					'date'              => (string) $calendar['effectiveMeeting'],
					'label'             => '' === $title ? 'Midweek meeting' : $title,
					'noticeTarget'      => 'meeting:' . (string) $row['id'],
					'isHospitalityHost' => false,
				);
			}
		}
		foreach ( $support_rows as $row ) {
			$calendar = $calendars[ (string) $row['week_id'] ] ?? null;
			if ( null === $calendar ) {
				continue;
			}
			$role       = (string) $row['role'];
			$definition = Support_Roles::definition( $role );
			$label      = null === $definition ? $role : (string) $definition['label'];
			if ( Support_Roles::applies_to( $role, 'midweek' ) && $away( $calendar['effectiveMeeting'], 'midweek' ) ) {
				$clashes[] = array(
					'date'              => (string) $calendar['effectiveMeeting'],
					'label'             => $label,
					'noticeTarget'      => 'support:' . (string) $row['id'] . ':midweek',
					'isHospitalityHost' => false,
				);
			}
			if ( Support_Roles::applies_to( $role, 'weekend' ) && $away( $calendar['weekend'], 'weekend' ) ) {
				$clashes[] = array(
					'date'              => (string) $calendar['weekend'],
					'label'             => $label,
					'noticeTarget'      => 'support:' . (string) $row['id'] . ':weekend',
					'isHospitalityHost' => false,
				);
			}
		}

		// Field-service leads count only an absence from both meetings, as
		// Service_Schedule does when it assigns them.
		if ( 'both' === $days ) {
			$service_kinds = Congregation_Profile::service_schedule_kinds();
			foreach ( self::rows(
				$wpdb->prepare(
					'SELECT id,kind,assignment_date FROM %i WHERE participant_id = %s AND assignment_date BETWEEN %s AND %s AND is_draft = 0
					 ORDER BY assignment_date,BINARY id LIMIT %d FOR UPDATE',
					Tables::name( 'service_schedule_assignments' ),
					$participant_id,
					$start,
					$end,
					self::CLASH_ROW_LIMIT + 1
				)
			) as $row ) {
				$kind      = (string) $row['kind'];
				$clashes[] = array(
					'date'              => (string) $row['assignment_date'],
					'label'             => is_array( $service_kinds[ $kind ] ?? null ) ? (string) ( $service_kinds[ $kind ]['label'] ?? $kind ) : $kind,
					'noticeTarget'      => Service_Schedule::CART_GROUP === $kind ? null : 'service:' . (string) $row['id'],
					'isHospitalityHost' => false,
				);
			}
		}

		$talk_rows = self::rows(
			$wpdb->prepare(
				'SELECT id,date,title,draft_roles,speaker_participant_id,chairman_participant_id,watchtower_reader_participant_id,
				        opening_prayer_participant_id,closing_prayer_participant_id
				 FROM %i
				 WHERE date BETWEEN %s AND %s AND status <> %s
				   AND (speaker_participant_id = %s OR chairman_participant_id = %s OR watchtower_reader_participant_id = %s
				     OR opening_prayer_participant_id = %s OR closing_prayer_participant_id = %s)
				 ORDER BY date,BINARY id LIMIT %d FOR UPDATE',
				Tables::name( 'public_talks' ),
				$start,
				$end,
				'cancelled',
				$participant_id,
				$participant_id,
				$participant_id,
				$participant_id,
				$participant_id,
				self::CLASH_ROW_LIMIT + 1
			)
		);
		// Nobody has to be here for a weekend meeting that an event cancels, nor a
		// speaker or his host when the circuit overseer speaks. The Watchtower
		// conductor may always go away: his weekend then shows "Conductor needed".
		$not_held = Weekend_Meetings::talks_not_held( $talk_rows );
		foreach ( $talk_rows as $row ) {
			$date  = (string) $row['date'];
			$parts = $not_held[ (string) $row['id'] ] ?? null;
			if ( Weekend_Meetings::WHOLE_MEETING === $parts || ! Public_Talks::is_weekend_date( $date ) || ! $away( $date, 'weekend' ) ) {
				continue;
			}
			$waiting = explode( ',', (string) ( $row['draft_roles'] ?? '' ) );
			foreach (
				array(
					'speaker'           => 'Public talk',
					'chairman'          => 'Chairman',
					'watchtower_reader' => 'Watchtower reader',
					'opening_prayer'    => 'Opening prayer',
					'closing_prayer'    => 'Closing prayer',
				) as $role => $label
			) {
				if ( (string) ( $row[ $role . '_participant_id' ] ?? '' ) === $participant_id && ! in_array( $role, $waiting, true ) && ( 'speaker' !== $role || null === $parts ) ) {
					$clashes[] = array(
						'date'              => $date,
						'label'             => $label,
						'noticeTarget'      => 'talk:' . (string) $row['id'] . ':' . $role,
						'isHospitalityHost' => false,
					);
				}
			}
		}

		// Hosting a visiting speaker is kept in its own table, not on the talk. STRAIGHT_JOIN
		// locks the talk before its host, as a withdrawal and every other change do.
		$host_rows = self::rows(
			$wpdb->prepare(
				'SELECT talk.id,talk.date
				 FROM %i talk
				 STRAIGHT_JOIN %i host ON host.talk_id = talk.id
				 WHERE host.participant_id = %s AND talk.date BETWEEN %s AND %s AND talk.status <> %s AND talk.is_local = 0
				   AND FIND_IN_SET(%s,talk.draft_roles) = 0
				 ORDER BY talk.date,BINARY talk.id LIMIT %d FOR UPDATE',
				Tables::name( 'public_talks' ),
				Tables::name( 'public_talk_hosts' ),
				$participant_id,
				$start,
				$end,
				'cancelled',
				'hospitality_host',
				self::CLASH_ROW_LIMIT + 1
			)
		);
		$not_held  = Weekend_Meetings::talks_not_held( $host_rows );
		foreach ( $host_rows as $row ) {
			$date = (string) $row['date'];
			if ( ! isset( $not_held[ (string) $row['id'] ] ) && Public_Talks::is_weekend_date( $date ) && $away( $date, 'weekend' ) ) {
				$clashes[] = array(
					'date'              => $date,
					'label'             => self::HOST_LABEL,
					'noticeTarget'      => null,
					'isHospitalityHost' => true,
				);
			}
		}

		if ( array() === $clashes ) {
			return array();
		}

		$notified_targets = array();
		foreach ( Assignment_Notices::own( $participant_id )['notices'] as $notice ) {
			if ( is_string( $notice['target'] ?? null ) ) {
				$notified_targets[ $notice['target'] ] = true;
			}
		}
		$today  = Input::today();
		$unique = array();
		foreach ( $clashes as $clash ) {
			$target = $clash['noticeTarget'];
			if ( is_string( $target ) && null === Assignment_Notices::parse_target( $target ) ) {
				$target = null;
			}
			$already_notified = is_string( $target ) && isset( $notified_targets[ $target ] );
			$last_notice_date = is_string( $target ) ? Assignment_Notices::last_notice_date( $clash['date'] ) : null;
			$can_notify       = ! $clash['isHospitalityHost']
				&& ! $already_notified
				&& is_string( $target )
				&& null !== $last_notice_date
				&& $today <= $last_notice_date;

			$key            = $clash['date'] . '|' . $clash['label'] . '|' . ( $target ?? '' );
			$unique[ $key ] = array(
				'date'              => $clash['date'],
				'label'             => $clash['label'],
				'noticeTarget'      => $target,
				'canNotify'         => $can_notify,
				'alreadyNotified'   => $already_notified,
				'isHospitalityHost' => $clash['isHospitalityHost'],
			);
		}
		ksort( $unique, SORT_STRING );
		return array_values( $unique );
	}

	/**
	 * The refusal that names the clashing parts, for an app that can't show them after saving.
	 *
	 * @param array<int,array<string,mixed>> $clashes Clashing parts, soonest first.
	 * @phpstan-param list<array{date:string,label:string,noticeTarget:?string,canNotify:bool,alreadyNotified:bool,isHospitalityHost:bool}> $clashes
	 */
	private static function clash_message( array $clashes ): string {
		$named = array();
		foreach ( array_slice( $clashes, 0, self::CLASH_NAMES ) as $clash ) {
			$day     = \DateTimeImmutable::createFromFormat( '!Y-m-d', $clash['date'], new \DateTimeZone( 'UTC' ) );
			$named[] = ( false === $day ? $clash['date'] : $day->format( 'D j M' ) ) . ' (' . $clash['label'] . ')';
		}
		$more = count( $clashes ) - count( $named );
		$list = implode( ', ', $named ) . ( $more > 0 ? sprintf( ' and %d more', $more ) : '' );
		// A host withdraws on the talk itself; the Overview's button is for the other parts.
		$hosting = in_array( true, array_column( $clashes, 'isHospitalityHost' ), true );
		$others  = in_array( false, array_column( $clashes, 'isHospitalityHost' ), true );
		return 'You already have parts on these dates: ' . $list . '. Choose other dates.'
			. ( $others ? ' If you can’t do one of those parts, tap “Can’t do this part?” on it in the Overview; once they’ve given it to someone else, you can add those days.' : '' )
			. ( $hosting ? ' If you can’t host the visiting speaker, withdraw your hospitality on that talk first.' : '' );
	}

	/**
	 * Run one prepared, bounded clash query.
	 *
	 * @param string $query Prepared query.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the read fails or exceeds its bound.
	 */
	private static function rows( string $query ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller prepares the query immediately before passing it here.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Your parts could not be checked against these away dates.' );
		}
		if ( count( $rows ) > self::CLASH_ROW_LIMIT ) {
			throw new \RuntimeException( 'Too many parts to check these away dates safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * The event-aware dates of each assigned meeting week; null for a meeting an
	 * event cancels.
	 *
	 * @param list<array<string,mixed>> $rows Rows with week_id, week_date, month and year.
	 * @return array<string,array{circuitVisit:bool,effectiveMeeting:string|null,weekend:string|null}> Keyed by week id.
	 * @throws \RuntimeException When a week cannot be resolved.
	 */
	private static function week_calendars( array $rows ): array {
		$dates = array();
		foreach ( $rows as $row ) {
			$week_id = (string) $row['week_id'];
			if ( isset( $dates[ $week_id ] ) ) {
				continue;
			}
			$resolved = Support_Digests::resolved_dates( $row );
			if ( null === $resolved ) {
				throw new \RuntimeException( 'An assigned meeting week could not be resolved.' );
			}
			$dates[ $week_id ] = $resolved;
		}
		$out = array();
		foreach ( array() === $dates ? array() : Support_Digests::operational_week_states( $dates ) as $week_id => $state ) {
			$out[ (string) $week_id ] = array(
				'circuitVisit'     => true === ( $state['circuitVisit'] ?? false ),
				'effectiveMeeting' => is_string( $state['effectiveMeeting'] ?? null ) ? $state['effectiveMeeting'] : null,
				'weekend'          => true !== ( $state['weekendCancelled'] ?? false ) && is_string( $state['weekend'] ?? null ) ? $state['weekend'] : null,
			);
		}
		return $out;
	}

	/**
	 * A date moved by whole days.
	 *
	 * @param string $date ISO date.
	 * @param int    $days Days to add.
	 */
	private static function shift( string $date, int $days ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}
}
