<?php
/**
 * Privacy-minimized weekly support-assignment digests.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Support_Digest_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Build copy-ready support messages and validate their WordPress recipient. */
final class Support_Digests {
	private const MONTHS = array(
		'JANUARY'   => 1,
		'FEBRUARY'  => 2,
		'MARCH'     => 3,
		'APRIL'     => 4,
		'MAY'       => 5,
		'JUNE'      => 6,
		'JULY'      => 7,
		'AUGUST'    => 8,
		'SEPTEMBER' => 9,
		'OCTOBER'   => 10,
		'NOVEMBER'  => 11,
		'DECEMBER'  => 12,
	);

	/**
	 * Request-local event rows keyed by database, relevant event types, and range.
	 *
	 * Entries retain their database object so a recycled object ID cannot reuse
	 * another connection's rows. Event writers must reset this cache after a
	 * successful mutation when they project dates again in the same request.
	 *
	 * @var array<string,array{database:object,events:list<array<string,mixed>>}>
	 */
	private static array $operational_event_cache = array();

	/**
	 * Create an authorized REST preview for one meeting week.
	 *
	 * @param array<string,mixed> $input Preview request.
	 * @return array<string,mixed> Copy-ready projection.
	 * @throws Domain_Error When the caller lacks whole-congregation scope or the request is invalid.
	 */
	public static function preview( array $input ): array {
		// The route enforces clm_manage_support_roster, but that capability is
		// grantable per group. A digest spans every active group, so previewing
		// it requires whole-congregation scope — mirroring the recipient gate.
		// Without this a single-group overseer could read other groups'
		// participant names. This check subsumes the capability requirement.
		if ( ! self::user_has_full_active_scope( get_current_user_id() ) ) {
			throw new Domain_Error( 'You are not allowed to preview the whole-congregation support digest.', 403, 'forbidden' );
		}
		$week_id  = Input::id( $input['weekId'] ?? '', 'weekId' );
		$sections = self::normalize_sections( $input['sections'] ?? Support_Roles::digest_section_keys() );
		$snapshot = Support_Digest_Lock::with(
			static fn(): array => self::load_snapshot( $week_id, $sections )
		);
		Security::require_audit(
			'support.digest_preview',
			'meeting_week',
			$week_id,
			null,
			'success',
			array(
				'sections' => $sections,
				'assigned' => $snapshot['assigned'],
				'total'    => $snapshot['total'],
			)
		);
		unset( $snapshot['contentHash'] );
		return $snapshot;
	}

	/**
	 * Whether the current user may read whole-congregation digest text.
	 *
	 * The mobile schedule uses this to decide whether to attach copy blocks, so
	 * the apps follow the same gate as the WordPress preview above.
	 */
	public static function current_user_may_copy(): bool {
		return self::user_has_full_active_scope( get_current_user_id() );
	}

	/**
	 * Build the WordPress "Weekly assignment message" text for one week from rows
	 * the caller already loaded, one block per digest section plus the combined
	 * message. The mobile administrator apps copy exactly this text, so every
	 * client shares one format. Callers must check current_user_may_copy() first.
	 *
	 * @param array<string,mixed>  $week        Meeting-week row.
	 * @param array<string,mixed>  $calendar    One operational_week_states() entry.
	 * @param array<string,string> $assignments Role-to-name map.
	 * @param string[]             $waiting     Roles whose name waits to be published: a message with one says so on top.
	 * @return array{sections:list<array{key:string,label:string,message:string,assigned:int,total:int}>,message:string,assigned:int,total:int,complete:bool}
	 */
	public static function copy_blocks( array $week, array $calendar, array $assignments, array $waiting = array() ): array {
		$dates    = array(
			'start'   => (string) $calendar['start'],
			'end'     => (string) $calendar['end'],
			'meeting' => (string) $calendar['meeting'],
			'weekend' => (string) $calendar['weekend'],
			'sunday'  => (string) $calendar['sunday'],
		);
		$snapshot = self::compose( $week, $dates, $assignments, Support_Roles::digest_section_keys(), self::cancelled_meetings( $calendar ), $waiting );
		$sections = array();
		foreach ( $snapshot['sections'] as $section ) {
			$sections[] = array(
				'key'      => (string) $section['key'],
				'label'    => (string) $section['label'],
				'message'  => (string) $section['message'],
				'assigned' => (int) $section['assigned'],
				'total'    => (int) $section['total'],
			);
		}
		return array(
			'sections' => $sections,
			'message'  => (string) $snapshot['message'],
			'assigned' => (int) $snapshot['assigned'],
			'total'    => (int) $snapshot['total'],
			'complete' => true === $snapshot['complete'],
		);
	}

	/**
	 * Normalize a bounded section list into canonical display order.
	 *
	 * @param mixed $value Candidate section list.
	 * @return list<string> Canonical section keys.
	 * @throws Domain_Error When the list is empty or contains an unknown section.
	 */
	public static function normalize_sections( mixed $value ): array {
		$section_keys = Support_Roles::digest_section_keys();
		$requested    = Input::array( $value, count( $section_keys ), 'supportDigestSections' );
		$selected     = array();
		foreach ( $requested as $section ) {
			$selected[ Input::enum( $section, $section_keys, 'support digest section' ) ] = true;
		}
		$out = array_values( array_filter( $section_keys, static fn( string $section ): bool => isset( $selected[ $section ] ) ) );
		if ( ! $out ) {
			throw new Domain_Error( 'At least one support digest section is required.' );
		}
		return $out;
	}

	/**
	 * Load the current authoritative roster snapshot without relying on a client copy.
	 *
	 * This intentionally spans every active group. Both entry points gate on
	 * whole-congregation scope first: cron via recipient(), REST via preview() —
	 * so this method is never reached by a partial-group overseer.
	 *
	 * @param string   $week_id  Meeting-week identifier.
	 * @param string[] $sections Canonical section keys.
	 * @return array<string,mixed> Digest snapshot.
	 * @throws Domain_Error When the week, date, or section list is invalid.
	 * @throws \RuntimeException When an authoritative database read fails.
	 */
	public static function load_snapshot( string $week_id, array $sections ): array {
		global $wpdb;
		$week_id  = Input::id( $week_id, 'weekId' );
		$sections = self::normalize_sections( $sections );
		Db::clear_error();
		$week = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1', Tables::name( 'meeting_weeks' ), $week_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The meeting week could not be read safely.' );
		}
		if ( ! is_array( $week ) ) {
			throw new Domain_Error( 'Meeting week not found.', 404, 'not_found' );
		}
		$nominal_dates = self::resolved_dates( $week );
		if ( null === $nominal_dates ) {
			throw new Domain_Error( 'The meeting-week date could not be resolved safely.', 409, 'week_date_unresolved' );
		}
		$calendar = self::operational_week_states( array( 'week' => $nominal_dates ) )['week'];
		$dates    = array(
			'start'   => $calendar['start'],
			'end'     => $calendar['end'],
			'meeting' => $calendar['meeting'],
			'weekend' => $calendar['weekend'],
			'sunday'  => $calendar['sunday'],
		);

		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT sa.role, sa.is_draft, p.first_name, p.last_name
				 FROM %i sa
				 INNER JOIN %i p ON p.id = sa.participant_id
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 WHERE sa.meeting_week_id = %s',
				Tables::name( 'support_assignments' ),
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The support assignments could not be read safely.' );
		}
		$assignments = array();
		$waiting     = array();
		foreach ( $rows as $row ) {
			$role = (string) ( $row['role'] ?? '' );
			if ( '' !== $role ) {
				$assignments[ $role ] = self::plain_text( trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ), 240 );
				if ( ! empty( $row['is_draft'] ) ) {
					$waiting[] = $role;
				}
			}
		}

		$cancelled                        = self::cancelled_meetings( $calendar );
		$snapshot                         = self::compose( $week, $dates, $assignments, $sections, $cancelled, $waiting );
		$snapshot['nominalMeetingDate']   = $calendar['nominalMeeting'];
		$snapshot['circuitVisit']         = $calendar['circuitVisit'];
		$snapshot['circuitVisitConflict'] = $calendar['circuitVisitConflict'];
		$snapshot['rescheduled']          = $calendar['rescheduled'];
		$snapshot['circuitVisitLabels']   = $calendar['circuitVisitLabels'];
		Db::clear_error();
		$delivery = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT recipient_user_id, section_keys, state, sent_at, content_hash
				 FROM %i
				 WHERE notification_kind = %s AND object_id = %s
				 ORDER BY CASE state
					WHEN 'sent' THEN 0
					WHEN 'manual_review' THEN 1
					WHEN 'sending' THEN 2
					ELSE 3
				 END, updated_at DESC, id DESC
				 LIMIT 1",
				Tables::name( 'notification_log' ),
				'support_digest',
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The notification state could not be read safely.' );
		}
		if ( is_array( $delivery ) ) {
			$delivered_sections   = self::stored_sections( $delivery['section_keys'] ?? null );
			$comparison           = $sections === $delivered_sections || ! $delivered_sections
				? $snapshot
				: self::compose( $week, $dates, $assignments, $delivered_sections, $cancelled, $waiting );
			$current_recipient    = self::stored_recipient_id();
			$snapshot['delivery'] = array(
				'state'                   => (string) $delivery['state'],
				'sentAt'                  => $delivery['sent_at'],
				'sections'                => $delivered_sections,
				'matchesPreview'          => $sections === $delivered_sections,
				'recipientMatchesCurrent' => $current_recipient > 0 && $current_recipient === (int) $delivery['recipient_user_id'],
				'changedSinceSent'        => 'sent' === $delivery['state'] && (bool) $delivered_sections && ! hash_equals( (string) $delivery['content_hash'], (string) $comparison['contentHash'] ),
			);
		} else {
			$snapshot['delivery'] = null;
		}
		return $snapshot;
	}

	/**
	 * Find the unique meeting week for an actual configured midweek date, or for
	 * the weekend date of a week whose midweek meeting alone is cancelled.
	 *
	 * @param string $meeting_date ISO date.
	 * @return array<string,mixed>|null Unique week row or null.
	 * @throws \RuntimeException When meeting weeks cannot be read safely.
	 */
	public static function week_for_meeting_date( string $meeting_date ): ?array {
		global $wpdb;
		$meeting_date = Input::date( $meeting_date, 'meetingDate' );
		$year         = (int) substr( $meeting_date, 0, 4 );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE year BETWEEN %d AND %d ORDER BY year, month, week_date LIMIT 1000',
				Tables::name( 'meeting_weeks' ),
				$year - 1,
				$year + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Meeting weeks could not be resolved safely.' );
		}
		$dates_by_id = array();
		$rows_by_id  = array();
		foreach ( $rows as $week ) {
			$id    = (string) ( $week['id'] ?? '' );
			$dates = self::resolved_dates( $week );
			if ( '' !== $id && null !== $dates ) {
				$dates_by_id[ $id ] = $dates;
				$rows_by_id[ $id ]  = $week;
			}
		}
		$matches = array();
		foreach ( self::operational_week_states( $dates_by_id ) as $id => $state ) {
			if ( ( $state['effectiveMeeting'] ?? ( $state['weekendCancelled'] ? null : $state['weekend'] ) ) === $meeting_date ) {
				$matches[] = $rows_by_id[ $id ];
			}
		}
		if ( count( $matches ) > 1 ) {
			do_action( 'clm_overseer_internal_error', 'support_digest_week_resolution', 'duplicate_meeting_date' );
			return null;
		}
		if ( ! $matches ) {
			return null;
		}
		return $matches[0];
	}

	/**
	 * Resolve the complete Monday-start week and its configured meeting dates.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 * @return array{start:string,end:string,meeting:string,weekend:string,sunday:string}|null Resolved dates.
	 */
	public static function resolved_dates( array $week ): ?array {
		$label        = trim( (string) ( $week['week_date'] ?? '' ) );
		$record_year  = (int) ( $week['year'] ?? 0 );
		$record_month = (int) ( $week['month'] ?? 0 );
		if ( $record_year < 2000 || $record_year > 2200 || '' === $label ) {
			return null;
		}
		$month_pattern = implode( '|', array_keys( self::MONTHS ) );
		$timezone      = new \DateTimeZone( 'UTC' );
		if ( 1 === preg_match( '/(' . $month_pattern . ')\s*(\d{1,2})\s*[-\x{2013}\x{2014}]\s*(?:(' . $month_pattern . ')\s*)?(\d{1,2})/iu', $label, $match ) ) {
			$start_month = self::MONTHS[ strtoupper( $match[1] ) ];
			$end_month   = '' === $match[3] ? $start_month : self::MONTHS[ strtoupper( $match[3] ) ];
			$start_year  = $record_year;
			if ( $end_month < $start_month && $record_month === $end_month ) {
				--$start_year;
			}
			$end_year = $end_month < $start_month ? $start_year + 1 : $start_year;
			$start    = self::strict_date( $start_year, $start_month, (int) $match[2], $timezone );
			$end      = self::strict_date( $end_year, $end_month, (int) $match[4], $timezone );
			if ( ! $start || ! $end || $end < $start || (int) $start->diff( $end )->days > 7 ) {
				return null;
			}
			$profile         = Congregation_Profile::values();
			$meeting_weekday = Congregation_Profile::weekday_iso( (string) $profile['midweekMeetingDay'] );
			$meeting         = $start;
			while ( $meeting <= $end && (string) $meeting_weekday !== $meeting->format( 'N' ) ) {
				$meeting = $meeting->modify( '+1 day' );
			}
			if ( $meeting > $end ) {
				return null;
			}
			return Congregation_Profile::week_dates( $meeting->format( 'Y-m-d' ) );
		}

		if ( 1 !== preg_match( '/(' . $month_pattern . ')\s*(\d{1,2})/iu', $label, $match ) ) {
			return null;
		}
		$month = self::MONTHS[ strtoupper( $match[1] ) ];
		$year  = $record_year;
		if ( $record_month > 0 && $month - $record_month > 6 ) {
			--$year;
		} elseif ( $record_month > 0 && $record_month - $month > 6 ) {
			++$year;
		}
		$meeting = self::strict_date( $year, $month, (int) $match[2], $timezone );
		$profile = Congregation_Profile::values();
		if (
			! $meeting
			|| (string) Congregation_Profile::weekday_iso( (string) $profile['midweekMeetingDay'] ) !== $meeting->format( 'N' )
		) {
			return null;
		}
		return Congregation_Profile::week_dates( $meeting->format( 'Y-m-d' ) );
	}

	/**
	 * Return eligible overseer accounts for the sensitive settings screen.
	 *
	 * @return list<array{id:int,displayName:string,userLogin:string,email:string}> Recipient options.
	 */
	public static function recipient_options(): array {
		$options    = array();
		$page       = 1;
		$batch_size = 100;
		do {
			$ids = get_users(
				array(
					'blog_id'     => get_current_blog_id(),
					'fields'      => 'ID',
					'number'      => $batch_size,
					'paged'       => $page,
					'orderby'     => 'ID',
					'order'       => 'ASC',
					'count_total' => false,
				)
			);
			$ids = is_array( $ids ) ? $ids : array();
			foreach ( $ids as $id ) {
				$recipient = self::recipient( absint( $id ) );
				if ( null !== $recipient ) {
					$options[] = array(
						'id'          => $recipient['id'],
						'displayName' => $recipient['displayName'],
						'userLogin'   => $recipient['userLogin'],
						'email'       => $recipient['email'],
					);
				}
			}
			$id_count = count( $ids );
			++$page;
		} while ( $id_count === $batch_size );
		return $options;
	}

	/**
	 * Resolve and reauthorize one configured WordPress recipient.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{id:int,email:string,displayName:string,userLogin:string}|null Authorized recipient.
	 */
	public static function recipient( int $user_id ): ?array {
		if ( ! self::user_has_full_active_scope( $user_id ) || self::linked_participant_has_left( $user_id ) ) {
			return null;
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			return null;
		}
		$email = sanitize_email( (string) $user->user_email );
		if ( ! is_email( $email ) ) {
			return null;
		}
		return array(
			'id'          => $user_id,
			'email'       => $email,
			'displayName' => self::plain_text( (string) $user->display_name, 160 ),
			'userLogin'   => self::plain_text( (string) $user->user_login, 60 ),
		);
	}

	/**
	 * Whether the account's linked participant has departed or been deactivated.
	 *
	 * Someone who has left stops appearing as a recipient and stops receiving the
	 * digest, even while their WordPress role is still being tidied up. The last
	 * day counts, as for connected devices. An unlinked account has no departure
	 * to check. A read error counts as left, so delivery fails closed.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	private static function linked_participant_has_left( int $user_id ): bool {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT p.active, p.leave_date FROM %i l INNER JOIN %i p ON p.id = l.participant_id WHERE l.wp_user_id = %d LIMIT 1',
				Tables::name( 'user_links' ),
				Tables::name( 'participants' ),
				$user_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			return true;
		}
		if ( ! is_array( $row ) ) {
			return false;
		}
		$leave_date = is_string( $row['leave_date'] ?? null ) ? $row['leave_date'] : '';
		return 1 !== (int) ( $row['active'] ?? 0 ) || ( '' !== $leave_date && $leave_date < Input::today() );
	}

	/**
	 * Whether a WordPress user may see the whole-congregation support digest.
	 *
	 * A support digest lists assignments across every active group, so only a
	 * user who holds both mail capabilities AND is scoped to every active group
	 * may receive it (cron) or preview it (REST). A partial-group overseer must
	 * never obtain participants outside their own groups through the digest — the
	 * group-scoped /support endpoint is their boundary. Fails closed on any
	 * database read error.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool Whether the user is authorized for whole-congregation digest data.
	 */
	private static function user_has_full_active_scope( int $user_id ): bool {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return false;
		}
		$user = get_user_by( 'id', $user_id );
		if (
			! $user instanceof \WP_User
			|| ! user_can( $user, Capabilities::ACCESS_CONSOLE )
			|| ! user_can( $user, Capabilities::MANAGE_SUPPORT_ROSTER )
		) {
			return false;
		}
		Db::clear_error();
		$active_groups = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL ORDER BY id', Tables::name( 'groups' ) )
		);
		if ( Db::has_error() || ! is_array( $active_groups ) ) {
			return false;
		}
		Db::clear_error();
		$scoped_groups = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT og.group_id FROM %i og
				 INNER JOIN %i g ON g.id = og.group_id AND g.active = 1 AND g.deleted_at IS NULL
				 WHERE og.user_id = %d AND og.revoked_at IS NULL ORDER BY og.group_id',
				Tables::name( 'overseer_groups' ),
				Tables::name( 'groups' ),
				$user_id
			)
		);
		if ( Db::has_error() || ! is_array( $scoped_groups ) ) {
			return false;
		}
		$active_groups = array_values( array_map( 'absint', $active_groups ) );
		$scoped_groups = array_values( array_map( 'absint', $scoped_groups ) );
		return array() !== $active_groups && $active_groups === $scoped_groups;
	}

	/**
	 * Clear request-local operational-calendar event rows after an event mutation.
	 */
	public static function reset_operational_week_cache(): void {
		self::$operational_event_cache = array();
	}

	/**
	 * Project nominal Monday-start weeks through authoritative congregation events.
	 *
	 * Workbook parsing and persisted week identity remain nominal. A circuit visit
	 * moves a non-cancelled midweek meeting to the configured circuit-visit day; a
	 * cancelling event suppresses that move and wins for the week. Circuit visits
	 * never cancel, even when a legacy profile still lists that type as cancelling.
	 *
	 * Since schema 1.0.85 an event can cancel only one of the week's two meetings
	 * (Events::cancels()). `cancelled` still says that neither is held; code that
	 * is about one meeting reads midweekCancelled or weekendCancelled.
	 *
	 * The event query is bounded and shared for the complete supplied range.
	 *
	 * @param array<string|int,array<string,mixed>> $dates_by_key Nominal week dates keyed by a caller-owned identifier.
	 * @return array<string,array{
	 *   start:string,
	 *   end:string,
	 *   nominalMeeting:string,
	 *   meeting:string,
	 *   effectiveMeeting:?string,
	 *   weekend:string,
	 *   sunday:string,
	 *   cancelled:bool,
	 *   midweekCancelled:bool,
	 *   weekendCancelled:bool,
	 *   circuitVisit:bool,
	 *   circuitVisitConflict:bool,
	 *   rescheduled:bool,
	 *   eventLabels:list<string>,
	 *   cancellingEventLabels:list<string>,
	 *   midweekCancellingLabels:list<string>,
	 *   weekendCancellingLabels:list<string>,
	 *   circuitVisitLabels:list<string>,
	 *   circuitVisitProgram:?array<string,mixed>
	 * }> Operational states keyed by the supplied identifier.
	 * @throws \RuntimeException When week dates, profile state, or event rows cannot be read safely.
	 */
	public static function operational_week_states( array $dates_by_key ): array {
		if ( array() === $dates_by_key ) {
			return array();
		}
		if ( count( $dates_by_key ) > 1000 ) {
			throw new \RuntimeException( 'Too many meeting weeks were supplied for operational calendar evaluation.' );
		}

		$dates_by_key                           = self::normalize_operational_week_dates( $dates_by_key );
		list( $event_types, $cancelling_types ) = self::operational_event_types();
		$events                                 = self::operational_events( $dates_by_key, $event_types );
		$profile                                = Congregation_Profile::values();
		$circuit_visit_day                      = $profile['circuitVisitMeetingDay'] ?? null;
		if ( ! is_string( $circuit_visit_day ) ) {
			throw new \RuntimeException( 'Circuit-visit meeting-day configuration could not be read safely.' );
		}
		$circuit_visit_offset = Congregation_Profile::weekday_iso( $circuit_visit_day ) - 1;
		$states               = array();

		foreach ( $dates_by_key as $key => $dates ) {
			$event_labels      = array();
			$cancelling_labels = array();
			$midweek_labels    = array();
			$weekend_labels    = array();
			$circuit_labels    = array();
			$circuit_event     = null;
			$circuit_conflict  = false;
			foreach ( $events as $event ) {
				if ( $event['start_date'] > $dates['end'] || $event['end_date'] < $dates['start'] ) {
					continue;
				}
				if ( 'circuit-visit' === $event['type'] ) {
					$event_start = self::strict_operational_date( $event['start_date'], 'circuit-visit start date' );
					$event_week  = $event_start
						->modify( sprintf( '-%d days', (int) $event_start->format( 'N' ) - 1 ) )
						->format( 'Y-m-d' );
					// Legacy multi-week rows are projected only into their starting
					// Monday-start week. New writes reject such ranges entirely.
					if ( $event_week !== $dates['start'] ) {
						continue;
					}
				}
				$label_key                  = hash( 'sha256', $event['label'] );
				$event_labels[ $label_key ] = $event['label'];
				if ( 'circuit-visit' === $event['type'] ) {
					if ( null !== $circuit_event ) {
						// Releases before 0.1.120 could contain duplicate legacy rows.
						// Keep the first row from the stable start/end/id ordering so the
						// schedule remains available while the Events page is used to
						// resolve the explicit conflict. New writes and imports reject it.
						$circuit_conflict = true;
					} else {
						$circuit_event = $event;
					}
					$circuit_labels[ $label_key ] = $event['label'];
					continue;
				}
				$cancels = Events::cancels( $event, $cancelling_types );
				if ( $cancels['midweek'] ) {
					$midweek_labels[ $label_key ] = $event['label'];
				}
				if ( $cancels['weekend'] ) {
					$weekend_labels[ $label_key ] = $event['label'];
				}
				if ( $cancels['midweek'] || $cancels['weekend'] ) {
					$cancelling_labels[ $label_key ] = $event['label'];
				}
			}

			$midweek_cancelled = array() !== $midweek_labels;
			$weekend_cancelled = array() !== $weekend_labels;
			$circuit_visit     = array() !== $circuit_labels;
			$meeting           = $dates['meeting'];
			$effective_meeting = $midweek_cancelled ? null : $meeting;
			$rescheduled       = false;
			if ( ! $midweek_cancelled && $circuit_visit ) {
				$circuit_meeting = self::strict_operational_date( $dates['start'], 'meeting-week start' )
					->modify( sprintf( '+%d days', $circuit_visit_offset ) )
					->format( 'Y-m-d' );
				if ( $circuit_meeting === $dates['weekend'] ) {
					throw new \RuntimeException( 'A circuit-visit meeting cannot share the configured weekend meeting date.' );
				}
				$meeting           = $circuit_meeting;
				$effective_meeting = $circuit_meeting;
				$rescheduled       = $meeting !== $dates['meeting'];
			}

			$circuit_program = null;
			if ( is_array( $circuit_event ) ) {
				$circuit_program = array(
					'id'                       => $circuit_event['id'],
					'eventId'                  => $circuit_event['id'],
					'type'                     => 'circuit-visit',
					'label'                    => $circuit_event['label'],
					'startDate'                => $circuit_event['start_date'],
					'endDate'                  => $circuit_event['end_date'],
					'weekStart'                => $dates['start'],
					'weekEnd'                  => $dates['end'],
					'nominalMeetingDate'       => $dates['meeting'],
					'meetingDate'              => $effective_meeting,
					'circuitOverseerName'      => $circuit_event['circuit_overseer_name'],
					'serviceTalkTitle'         => $circuit_event['service_talk_title'],
					'closingSongNumber'        => $circuit_event['closing_song_number'],
					'publicTalkTitle'          => $circuit_event['public_talk_title'],
					'concludingTalkTitle'      => $circuit_event['concluding_talk_title'],
					'weekendClosingSongNumber' => $circuit_event['weekend_closing_song_number'],
				);
			}

			$states[ $key ] = array(
				'start'                   => $dates['start'],
				'end'                     => $dates['end'],
				'nominalMeeting'          => $dates['meeting'],
				'meeting'                 => $meeting,
				'effectiveMeeting'        => $effective_meeting,
				'weekend'                 => $dates['weekend'],
				'sunday'                  => $dates['sunday'],
				'cancelled'               => $midweek_cancelled && $weekend_cancelled,
				'midweekCancelled'        => $midweek_cancelled,
				'weekendCancelled'        => $weekend_cancelled,
				'circuitVisit'            => $circuit_visit,
				'circuitVisitConflict'    => $circuit_conflict,
				'rescheduled'             => $rescheduled,
				'eventLabels'             => array_values( $event_labels ),
				'cancellingEventLabels'   => array_values( $cancelling_labels ),
				'midweekCancellingLabels' => array_values( $midweek_labels ),
				'weekendCancellingLabels' => array_values( $weekend_labels ),
				'circuitVisitLabels'      => array_values( $circuit_labels ),
				'circuitVisitProgram'     => $circuit_program,
			);
		}
		return $states;
	}

	/**
	 * Which of a duty's meetings are held in one week.
	 *
	 * A duty of both meetings becomes one of the meeting that is still held, so
	 * nobody has to be free, or is reminded, for the cancelled one.
	 *
	 * @param string              $scope    Configured meeting scope: midweek, weekend or both.
	 * @param array<string,mixed> $calendar One operational_week_states() entry.
	 * @return string|null midweek, weekend or both, or null when none of them is held.
	 */
	public static function held_scope( string $scope, array $calendar ): ?string {
		$midweek = 'weekend' !== $scope && true !== ( $calendar['midweekCancelled'] ?? false );
		$weekend = 'midweek' !== $scope && true !== ( $calendar['weekendCancelled'] ?? false );
		if ( $midweek && $weekend ) {
			return 'both';
		}
		if ( $midweek ) {
			return 'midweek';
		}
		return $weekend ? 'weekend' : null;
	}

	/**
	 * The cancelled meetings of one week, as compose() and message() read them.
	 *
	 * @param array<string,mixed> $calendar One operational_week_states() entry.
	 * @return array{midweekCancelled:bool,weekendCancelled:bool}
	 */
	private static function cancelled_meetings( array $calendar ): array {
		return array(
			'midweekCancelled' => true === ( $calendar['midweekCancelled'] ?? false ),
			'weekendCancelled' => true === ( $calendar['weekendCancelled'] ?? false ),
		);
	}

	/**
	 * Whether a configured cancelling event overlaps any day covered by the roster.
	 *
	 * @param array{start:string,end:string,meeting:string,weekend?:string,sunday?:string} $dates Week dates.
	 * @throws \RuntimeException When event state cannot be read safely.
	 */
	public static function has_cancelling_event( array $dates ): bool {
		$states = self::operational_week_states( array( 'week' => $dates ) );
		return true === $states['week']['cancelled'];
	}

	/**
	 * Resolve cancellation state for a bounded collection of meeting weeks.
	 *
	 * @param array<string|int,array<string,mixed>> $dates_by_key Week dates keyed by caller-owned identifier.
	 * @param string                                $meeting      midweek or weekend for that meeting alone; both for weeks without either.
	 * @phpstan-param 'midweek'|'weekend'|'both'    $meeting
	 * @return array<string,bool> Keys whose week overlaps an event that cancels it.
	 * @throws \RuntimeException When the complete bounded event state cannot be read.
	 */
	public static function cancelling_event_keys( array $dates_by_key, string $meeting = 'both' ): array {
		$field     = 'both' === $meeting ? 'cancelled' : $meeting . 'Cancelled';
		$cancelled = array();
		foreach ( self::operational_week_states( $dates_by_key ) as $key => $state ) {
			if ( true === $state[ $field ] ) {
				$cancelled[ (string) $key ] = true;
			}
		}
		return $cancelled;
	}

	/**
	 * Normalize and verify nominal weeks against the active congregation profile.
	 *
	 * @param array<string|int,array<string,mixed>> $dates_by_key Candidate dates.
	 * @return array<string,array{start:string,end:string,meeting:string,weekend:string,sunday:string}>
	 * @throws \RuntimeException When a week is malformed or disagrees with the active profile.
	 */
	private static function normalize_operational_week_dates( array $dates_by_key ): array {
		$normalized = array();
		foreach ( $dates_by_key as $key => $dates ) {
			$key = (string) $key;
			if ( '' === $key || strlen( $key ) > 190 || ! is_array( $dates ) ) {
				throw new \RuntimeException( 'Meeting-week identifiers and dates are invalid for operational calendar evaluation.' );
			}
			$start   = self::strict_operational_date( $dates['start'] ?? null, 'meeting-week start' );
			$end     = self::strict_operational_date( $dates['end'] ?? null, 'meeting-week end' );
			$meeting = self::strict_operational_date( $dates['meeting'] ?? null, 'nominal meeting date' );
			$weekend = self::strict_operational_date( $dates['weekend'] ?? ( $dates['sunday'] ?? null ), 'weekend meeting date' );
			$sunday  = self::strict_operational_date( $dates['sunday'] ?? ( $dates['weekend'] ?? null ), 'legacy weekend meeting date' );
			if (
				'1' !== $start->format( 'N' )
				|| $end->format( 'Y-m-d' ) !== $start->modify( '+6 days' )->format( 'Y-m-d' )
				|| $weekend->format( 'Y-m-d' ) !== $sunday->format( 'Y-m-d' )
			) {
				throw new \RuntimeException( 'Meeting-week dates are invalid for operational calendar evaluation.' );
			}
			$expected = Congregation_Profile::week_dates( $start->format( 'Y-m-d' ) );
			if (
				$expected['start'] !== $start->format( 'Y-m-d' )
				|| $expected['end'] !== $end->format( 'Y-m-d' )
				|| $expected['meeting'] !== $meeting->format( 'Y-m-d' )
				|| $expected['weekend'] !== $weekend->format( 'Y-m-d' )
			) {
				throw new \RuntimeException( 'Meeting-week dates do not match the active congregation calendar.' );
			}
			$normalized[ $key ] = array(
				'start'   => $start->format( 'Y-m-d' ),
				'end'     => $end->format( 'Y-m-d' ),
				'meeting' => $meeting->format( 'Y-m-d' ),
				'weekend' => $weekend->format( 'Y-m-d' ),
				'sunday'  => $sunday->format( 'Y-m-d' ),
			);
		}
		return $normalized;
	}

	/**
	 * Return canonical query types and configured cancellation types.
	 *
	 * Circuit visits are queried for rescheduling but are deliberately absent
	 * from the second list, including for legacy saved profiles.
	 *
	 * @return array{0:list<string>,1:list<string>}
	 * @throws \RuntimeException When cancellation configuration cannot be read safely.
	 */
	private static function operational_event_types(): array {
		$configured = Congregation_Profile::values()['cancellingEventTypes'] ?? null;
		if ( ! is_array( $configured ) ) {
			throw new \RuntimeException( 'Cancelling event configuration could not be read safely.' );
		}
		$requested = array();
		foreach ( $configured as $type ) {
			if ( ! is_string( $type ) || ! in_array( $type, Events::TYPES, true ) ) {
				throw new \RuntimeException( 'Cancelling event configuration could not be read safely.' );
			}
			if ( 'circuit-visit' !== $type ) {
				$requested[ $type ] = true;
			}
		}

		$query_types      = array();
		$cancelling_types = array();
		foreach ( Events::TYPES as $type ) {
			if ( 'circuit-visit' === $type || isset( $requested[ $type ] ) ) {
				$query_types[] = $type;
			}
			if ( isset( $requested[ $type ] ) ) {
				$cancelling_types[] = $type;
			}
		}
		return array( $query_types, $cancelling_types );
	}

	/**
	 * Read and validate the bounded event range, using a resettable request cache.
	 *
	 * @param array<string,array{start:string,end:string,meeting:string,weekend:string,sunday:string}> $dates_by_key Normalized dates.
	 * @param string[]                                                                                 $event_types Event types needed by the projection.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When event storage or a stored event row is invalid.
	 */
	private static function operational_events( array $dates_by_key, array $event_types ): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			throw new \RuntimeException( 'Congregation events could not be checked safely.' );
		}
		$range_start = min( array_column( $dates_by_key, 'start' ) );
		$range_end   = max( array_column( $dates_by_key, 'end' ) );
		$cache_state = wp_json_encode(
			array(
				spl_object_id( $wpdb ),
				(string) ( $wpdb->prefix ?? '' ),
				Tables::name( 'congregation_events' ),
				$event_types,
				$range_start,
				$range_end,
			)
		);
		if ( ! is_string( $cache_state ) ) {
			throw new \RuntimeException( 'Operational calendar cache state could not be encoded safely.' );
		}
		$cache_key = hash( 'sha256', $cache_state );
		if (
			isset( self::$operational_event_cache[ $cache_key ] )
			&& self::$operational_event_cache[ $cache_key ]['database'] === $wpdb
		) {
			return self::$operational_event_cache[ $cache_key ]['events'];
		}

		$type_in = implode( ',', array_fill( 0, count( $event_types ), '%s' ) );
		Db::clear_error();
		$events = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the relevant event types.
			$wpdb->prepare(
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolation contains only a generated list of %s placeholders.
				"SELECT id,type,label,start_date,end_date,circuit_overseer_name,service_talk_title,closing_song_number,public_talk_title,concluding_talk_title,weekend_closing_song_number,cancels_midweek,cancels_weekend
				 FROM %i
				 WHERE (type IN ({$type_in}) OR cancels_midweek = 1 OR cancels_weekend = 1)
				   AND end_date >= %s
				   AND start_date <= %s
				 ORDER BY start_date,end_date,id
				 LIMIT 1001",
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...array_merge( array( Tables::name( 'congregation_events' ) ), $event_types, array( $range_start, $range_end ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $events ) ) {
			throw new \RuntimeException( 'Congregation events could not be checked safely.' );
		}
		if ( count( $events ) > 1000 ) {
			throw new \RuntimeException( 'Congregation event history is too large to evaluate safely.' );
		}

		$type_lookup = array_fill_keys( Events::TYPES, true );
		$validated   = array();
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) ) {
				throw new \RuntimeException( 'Congregation event history contains invalid rows.' );
			}
			$id    = $event['id'] ?? null;
			$type  = $event['type'] ?? null;
			$label = $event['label'] ?? null;
			if (
				! is_string( $id )
				|| '' === $id
				|| strlen( $id ) > 64
				|| 1 !== preg_match( '/^[A-Za-z0-9_-]+$/D', $id )
				|| ! is_string( $type )
				|| ! isset( $type_lookup[ $type ] )
				|| ! is_string( $label )
				|| '' === trim( $label )
				|| strlen( $label ) > 760
			) {
				throw new \RuntimeException( 'Congregation event history contains invalid rows.' );
			}
			$start = self::strict_operational_date( $event['start_date'] ?? null, 'event start date' );
			$end   = self::strict_operational_date( $event['end_date'] ?? null, 'event end date' );
			if ( $end < $start ) {
				throw new \RuntimeException( 'Congregation event history contains invalid date ranges.' );
			}
			$circuit_overseer_name = '';
			$service_talk_title    = '';
			$closing_song_number   = null;
			$public_talk_title     = '';
			$concluding_talk_title = '';
			$weekend_closing_song  = null;
			if ( 'circuit-visit' === $type ) {
				$stored_overseer = $event['circuit_overseer_name'] ?? null;
				$stored_title    = $event['service_talk_title'] ?? null;
				if (
					( null !== $stored_overseer && ( ! is_string( $stored_overseer ) || strlen( $stored_overseer ) > 760 ) )
					|| ( null !== $stored_title && ( ! is_string( $stored_title ) || strlen( $stored_title ) > 2000 ) )
				) {
					throw new \RuntimeException( 'Congregation event history contains invalid circuit-visit program text.' );
				}
				$circuit_overseer_name = null === $stored_overseer ? '' : $stored_overseer;
				$service_talk_title    = null === $stored_title ? '' : $stored_title;
				$closing_song_number   = self::operational_song( $event['closing_song_number'] ?? null );
				$public_talk_title     = self::operational_talk_title( $event['public_talk_title'] ?? null );
				$concluding_talk_title = self::operational_talk_title( $event['concluding_talk_title'] ?? null );
				$weekend_closing_song  = self::operational_song( $event['weekend_closing_song_number'] ?? null );
			}
			$validated[] = array(
				'id'                          => $id,
				'type'                        => $type,
				'label'                       => trim( $label ),
				'start_date'                  => $start->format( 'Y-m-d' ),
				'end_date'                    => $end->format( 'Y-m-d' ),
				'cancels_midweek'             => $event['cancels_midweek'] ?? null,
				'cancels_weekend'             => $event['cancels_weekend'] ?? null,
				'circuit_overseer_name'       => $circuit_overseer_name,
				'service_talk_title'          => $service_talk_title,
				'closing_song_number'         => $closing_song_number,
				'public_talk_title'           => $public_talk_title,
				'concluding_talk_title'       => $concluding_talk_title,
				'weekend_closing_song_number' => $weekend_closing_song,
			);
		}

		if ( count( self::$operational_event_cache ) >= 64 ) {
			array_shift( self::$operational_event_cache );
		}
		self::$operational_event_cache[ $cache_key ] = array(
			'database' => $wpdb,
			'events'   => $validated,
		);
		return $validated;
	}

	/**
	 * Read one stored closing song of a circuit visit.
	 *
	 * @param mixed $value Stored value.
	 * @throws \RuntimeException When it is no song number.
	 */
	private static function operational_song( mixed $value ): ?int {
		if ( null === $value ) {
			return null;
		}
		$song = filter_var( $value, FILTER_VALIDATE_INT );
		if ( false === $song || $song < 1 || $song > 999 ) {
			throw new \RuntimeException( 'Congregation event history contains an invalid circuit-visit closing song.' );
		}
		return $song;
	}

	/**
	 * Read one stored weekend talk title of a circuit visit.
	 *
	 * @param mixed $value Stored value.
	 * @throws \RuntimeException When it is no title.
	 */
	private static function operational_talk_title( mixed $value ): string {
		if ( null !== $value && ( ! is_string( $value ) || strlen( $value ) > 2000 ) ) {
			throw new \RuntimeException( 'Congregation event history contains invalid circuit-visit program text.' );
		}
		return (string) $value;
	}

	/**
	 * Parse one strict ISO date used by the operational calendar.
	 *
	 * @param mixed  $value Candidate date.
	 * @param string $field Failure context.
	 * @throws \RuntimeException When the candidate is not a real strict ISO date.
	 */
	private static function strict_operational_date( mixed $value, string $field ): \DateTimeImmutable {
		$value = is_string( $value ) ? $value : '';
		$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if (
			1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value )
			|| false === $date
			|| $date->format( 'Y-m-d' ) !== $value
		) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field labels are never rendered as HTML.
			throw new \RuntimeException( sprintf( 'Invalid %s in operational calendar state.', $field ) );
		}
		return $date;
	}

	/**
	 * Compose stable role ordering and the exact text used by UI and email.
	 *
	 * @param array<string,mixed>                                         $week        Meeting-week row.
	 * @param array{start:string,end:string,meeting:string,sunday:string} $dates       Resolved dates.
	 * @param array<string,string>                                        $assignments Role-to-name map.
	 * @param string[]                                                    $sections    Canonical sections.
	 * @param array{midweekCancelled:bool,weekendCancelled:bool}          $cancelled   Which meetings an event cancels.
	 * @param string[]                                                    $waiting     Roles whose name waits to be published.
	 * @return array<string,mixed> Snapshot projection.
	 * @throws Domain_Error When a requested section is not configured.
	 */
	private static function compose( array $week, array $dates, array $assignments, array $sections, array $cancelled, array $waiting = array() ): array {
		$definitions     = Support_Roles::digest_sections( array_keys( $assignments ) );
		$section_rows    = array();
		$assigned        = 0;
		$total           = 0;
		$render_sections = $sections;
		$removed_roles   = isset( $definitions['removed'] );
		$one_meeting     = $cancelled['midweekCancelled'] !== $cancelled['weekendCancelled'];
		if ( $removed_roles ) {
			$render_sections[] = 'removed';
		}
		foreach ( $render_sections as $section ) {
			if ( ! isset( $definitions[ $section ] ) ) {
				throw new Domain_Error( 'Support digest section is not configured.' );
			}
			$rows    = array();
			$missing = array();
			foreach ( $definitions[ $section ]['roles'] as $role => $label ) {
				$name  = self::plain_text( $assignments[ $role ] ?? '', 240 );
				$scope = (string) ( Support_Roles::definition( (string) $role )['meetingScope'] ?? 'both' );
				if ( '' === $name && $one_meeting && null === self::held_scope( $scope, $cancelled ) ) {
					// Nobody is missing for a meeting that is not held.
					continue;
				}
				if ( '' === $name ) {
					$name      = 'UNASSIGNED';
					$missing[] = $role;
				} else {
					++$assigned;
				}
				++$total;
				$row = array(
					'role'        => $role,
					'label'       => $label,
					'name'        => $name,
					'removedRole' => 'removed' === $section,
				);
				if ( in_array( (string) $role, $waiting, true ) ) {
					$row['draft'] = true;
				}
				$rows[] = $row;
			}
			$section_rows[] = array(
				'key'          => $section,
				'label'        => $definitions[ $section ]['label'],
				'rows'         => $rows,
				'assigned'     => count( $rows ) - count( $missing ),
				'total'        => count( $rows ),
				'missingRoles' => $missing,
			);
		}

		$message_sections = array();
		foreach ( $section_rows as &$section_row ) {
			$section_row['message'] = self::message( $week, $dates, array( $section_row ), $cancelled );
			$message_sections[]     = $section_row;
		}
		unset( $section_row );
		$message      = self::message( $week, $dates, $message_sections, $cancelled );
		$content_hash = Crypto::token_hash( $message, 'support.digest.content' );

		return array(
			'weekId'      => (string) $week['id'],
			'weekDate'    => self::plain_text( (string) $week['week_date'], 100 ),
			'meetingDate' => $dates['meeting'],
			'sundayDate'  => $dates['sunday'],
			'sections'    => $message_sections,
			'message'     => $message,
			'assigned'    => $assigned,
			'total'       => $total,
			'complete'    => $assigned === $total && ! $removed_roles,
			'cancelled'   => $cancelled['midweekCancelled'] && $cancelled['weekendCancelled'],
			'contentHash' => $content_hash,
		);
	}

	/**
	 * Build one messaging-provider-neutral plain-text message.
	 *
	 * @param array<string,mixed>                                         $week      Meeting-week row.
	 * @param array{start:string,end:string,meeting:string,sunday:string} $dates     Resolved dates.
	 * @param array<int,array<string,mixed>>                              $sections  Prepared section rows.
	 * @param array{midweekCancelled:bool,weekendCancelled:bool}          $cancelled Which meetings an event cancels.
	 */
	private static function message( array $week, array $dates, array $sections, array $cancelled ): string {
		$site_name = self::plain_text( wp_specialchars_decode( Congregation_Profile::congregation_name(), ENT_QUOTES ), 160 );
		$site_name = '' === $site_name ? 'Congregation Assistant' : $site_name;
		$when      = 'Meeting dates: ' . self::format_date( $dates['meeting'] ) . ' and ' . self::format_date( $dates['sunday'] );
		if ( $cancelled['midweekCancelled'] !== $cancelled['weekendCancelled'] ) {
			$when = $cancelled['midweekCancelled']
				? 'Meeting date: ' . self::format_date( $dates['sunday'] ) . ' (no midweek meeting this week)'
				: 'Meeting date: ' . self::format_date( $dates['meeting'] ) . ' (no weekend meeting this week)';
		}
		$lines       = array(
			'*' . $site_name . '*',
			'*Support assignments — week of ' . self::plain_text( (string) $week['week_date'], 100 ) . '*',
			$when,
			'',
		);
		$has_missing = false;
		$has_removed = false;
		$has_draft   = false;
		foreach ( $sections as $section ) {
			$lines[] = '*' . strtoupper( (string) $section['label'] ) . '*';
			foreach ( $section['rows'] as $row ) {
				$lines[]     = '- ' . $row['label'] . ': ' . $row['name'];
				$has_missing = $has_missing || 'UNASSIGNED' === $row['name'];
				$has_removed = $has_removed || true === ( $row['removedRole'] ?? false );
				$has_draft   = $has_draft || true === ( $row['draft'] ?? false );
			}
			$lines[] = '';
		}
		if ( $has_missing ) {
			$lines[] = 'REVIEW REQUIRED: Complete UNASSIGNED roles before sharing.';
		}
		if ( $has_removed ) {
			$lines[] = 'REVIEW REQUIRED: This roster contains duties whose role configuration was removed.';
		}
		if ( $cancelled['midweekCancelled'] && $cancelled['weekendCancelled'] ) {
			$lines[] = 'REVIEW REQUIRED: A configured cancelling event overlaps this week.';
		}
		if ( $has_draft ) {
			array_unshift( $lines, Exports::DRAFT_LINE, '' );
		}
		return trim( implode( "\n", $lines ) );
	}

	/**
	 * Format a date-only value using the WordPress site format and timezone.
	 *
	 * @param string $iso ISO calendar date.
	 */
	public static function format_date( string $iso ): string {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $iso, wp_timezone() );
		if ( false === $date ) {
			return $iso;
		}
		$format = (string) get_option( 'date_format', 'F j, Y' );
		return wp_date( '' === $format ? 'F j, Y' : $format, $date->getTimestamp(), wp_timezone() );
	}

	/**
	 * Parse and validate one calendar date without rollover normalization.
	 *
	 * @param int           $year     Calendar year.
	 * @param int           $month    Calendar month.
	 * @param int           $day      Calendar day.
	 * @param \DateTimeZone $timezone Date timezone.
	 */
	private static function strict_date( int $year, int $month, int $day, \DateTimeZone $timezone ): ?\DateTimeImmutable {
		$date = \DateTimeImmutable::createFromFormat( '!Y-n-j', sprintf( '%d-%d-%d', $year, $month, $day ), $timezone );
		return $date && (int) $date->format( 'Y' ) === $year && (int) $date->format( 'n' ) === $month && (int) $date->format( 'j' ) === $day ? $date : null;
	}

	/**
	 * Decode the exact canonical section keys recorded at delivery claim time.
	 *
	 * @param mixed $value Stored comma-separated keys.
	 * @return list<string> Recorded canonical section keys, or an empty list when absent.
	 * @throws \RuntimeException When non-empty stored metadata is malformed.
	 */
	private static function stored_sections( mixed $value ): array {
		if ( null === $value || '' === $value ) {
			return array();
		}
		if ( ! is_string( $value ) ) {
			throw new \RuntimeException( 'The stored support-digest sections are invalid.' );
		}
		try {
			return self::normalize_sections( explode( ',', $value ) );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text; the prior throwable is preserved only for diagnostics.
			throw new \RuntimeException( 'The stored support-digest sections are invalid.', 0, $error );
		}
	}

	/**
	 * Return the currently configured recipient ID without exposing it to the UI.
	 *
	 * @throws \RuntimeException When the setting cannot be read safely.
	 */
	private static function stored_recipient_id(): int {
		global $wpdb;
		Db::clear_error();
		$encoded = $wpdb->get_var(
			$wpdb->prepare( 'SELECT setting_value FROM %i WHERE setting_key = %s LIMIT 1', Tables::name( 'settings' ), 'supportDigestRecipientUserId' )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The digest recipient setting could not be read safely.' );
		}
		if ( null === $encoded ) {
			return 0;
		}
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'The stored digest recipient is invalid.' );
		}
		try {
			$value = json_decode( $encoded, true, 2, JSON_THROW_ON_ERROR );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text; the prior throwable is preserved only for diagnostics.
			throw new \RuntimeException( 'The stored digest recipient is invalid.', 0, $error );
		}
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}
		throw new \RuntimeException( 'The stored digest recipient is invalid.' );
	}

	/**
	 * Strip formatting/control characters before embedding text in a message.
	 *
	 * @param string $value Candidate text.
	 * @param int    $max   Maximum output length.
	 */
	private static function plain_text( string $value, int $max ): string {
		$value = preg_replace( '/[\p{Cc}\p{Cf}*_~`]+/u', ' ', $value ) ?? '';
		$value = preg_replace( '/\s+/u', ' ', trim( $value ) ) ?? '';
		return mb_substr( $value, 0, $max );
	}
}
