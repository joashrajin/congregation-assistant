<?php
/**
 * Congregation calendar events.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/** Manages congregation-wide scheduling exceptions and special dates. */
final class Events {
	/** Supported event types. */
	public const TYPES = array( 'assembly', 'convention', 'circuit-visit', 'memorial', 'branch-visit', 'other' );

	/** Days of past events included on the Coordinator mobile management screen. */
	public const MOBILE_PAST_DAYS = 365;

	/** Maximum events returned in one Coordinator mobile bundle or public list. */
	public const MOBILE_MAX_EVENTS = 200;

	/**
	 * Most characters an event's notes may hold. The Pi migration imports notes
	 * up to this length, so writes and every client accept the same maximum.
	 */
	public const NOTES_MAX = 2000;

	/**
	 * Public events overlapping [from, to], ordered by startDate, endDate, id.
	 * Every connected publisher sees these: id, type, label, dates and (since schema
	 * 1.0.85) which meetings the event cancels. Notes and circuit-visit programme
	 * fields are never returned here.
	 *
	 * @param string $from  First date (Y-m-d).
	 * @param string $to    Last date (Y-m-d).
	 * @param int    $limit Maximum rows to return (1..200).
	 * @return list<array{id:string,type:string,label:string,startDate:string,endDate:string,cancelsMidweek:bool,cancelsWeekend:bool}>
	 * @throws \RuntimeException When event storage cannot be read safely.
	 */
	public static function public_events_between( string $from, string $to, int $limit = 60 ): array {
		global $wpdb;
		$from  = Input::date( $from, 'from' );
		$to    = Input::date( $to, 'to' );
		$limit = max( 1, min( self::MOBILE_MAX_EVENTS, $limit ) );
		if ( $to < $from ) {
			return array();
		}
		$table = Tables::name( 'congregation_events' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, type, label, start_date, end_date, cancels_midweek, cancels_weekend FROM %i WHERE end_date >= %s AND start_date <= %s ORDER BY start_date ASC, end_date ASC, id ASC LIMIT %d',
				$table,
				$from,
				$to,
				$limit
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Congregation events could not be read safely.' );
		}
		$cancelling = self::cancelling_types();
		return array_map(
			static function ( array $row ) use ( $cancelling ): array {
				$cancels = self::cancels( $row, $cancelling );
				return array(
					'id'             => (string) $row['id'],
					'type'           => (string) $row['type'],
					'label'          => (string) $row['label'],
					'startDate'      => (string) $row['start_date'],
					'endDate'        => (string) $row['end_date'],
					'cancelsMidweek' => $cancels['midweek'],
					'cancelsWeekend' => $cancels['weekend'],
				);
			},
			$rows
		);
	}

	/**
	 * Event types whose events cancel both meetings unless an event says otherwise.
	 *
	 * This is the congregation's own setting, and what a form offers for a new
	 * event. A circuit visit never cancels: it moves the midweek meeting.
	 *
	 * @return list<string>
	 */
	public static function cancelling_types(): array {
		$types = Congregation_Profile::values()['cancellingEventTypes'] ?? null;
		return is_array( $types )
			? array_values( array_diff( array_intersect( self::TYPES, $types ), array( 'circuit-visit' ) ) )
			: array();
	}

	/**
	 * Which of its week's meetings one event cancels.
	 *
	 * The event's own choice (schema 1.0.85) decides. An event saved before that,
	 * or by an older app, has none and follows the setting for its type, which
	 * cancels both meetings.
	 *
	 * @param array<string,mixed> $event            Database-style event row.
	 * @param string[]            $cancelling_types Event types that cancel by default.
	 * @return array{midweek:bool,weekend:bool}
	 */
	public static function cancels( array $event, array $cancelling_types ): array {
		if ( 'circuit-visit' === ( $event['type'] ?? null ) ) {
			return array(
				'midweek' => false,
				'weekend' => false,
			);
		}
		$default = in_array( $event['type'] ?? null, $cancelling_types, true );
		$midweek = $event['cancels_midweek'] ?? null;
		$weekend = $event['cancels_weekend'] ?? null;
		return array(
			'midweek' => null === $midweek ? $default : 1 === (int) $midweek,
			'weekend' => null === $weekend ? $default : 1 === (int) $weekend,
		);
	}

	/**
	 * Congregation events for the Coordinator mobile screen (since 1 year before $today).
	 *
	 * At most MOBILE_MAX_EVENTS rows. Upcoming events (ending today or later)
	 * are kept first; past events fill what is left, most recent first. The
	 * answer is ordered by start date, end date and id.
	 *
	 * @param string $today Congregation site date (Y-m-d).
	 * @return list<array<string,mixed>> Event projections.
	 * @throws \RuntimeException When event storage cannot be read safely.
	 */
	public static function list_for_mobile( string $today ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$today = Input::date( $today, 'today' );
		$since = self::strict_date( $today, 'today' )->modify( '-' . self::MOBILE_PAST_DAYS . ' days' )->format( 'Y-m-d' );
		$table = Tables::name( 'congregation_events' );
		Db::clear_error();
		$upcoming = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE end_date >= %s ORDER BY start_date ASC, end_date ASC, id ASC LIMIT %d',
				$table,
				$today,
				self::MOBILE_MAX_EVENTS
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $upcoming ) ) {
			throw new \RuntimeException( 'Congregation events could not be read safely.' );
		}
		$past = array();
		$room = self::MOBILE_MAX_EVENTS - count( $upcoming );
		if ( $room > 0 ) {
			Db::clear_error();
			$past = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE end_date >= %s AND end_date < %s ORDER BY start_date DESC, end_date DESC, id DESC LIMIT %d',
					$table,
					$since,
					$today,
					$room
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $past ) ) {
				throw new \RuntimeException( 'Congregation events could not be read safely.' );
			}
		}
		$rows = array_merge( $past, $upcoming );
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( (string) $a['start_date'], (string) $a['end_date'], (string) $a['id'] )
				<=> array( (string) $b['start_date'], (string) $b['end_date'], (string) $b['id'] )
		);
		return array_map( array( self::class, 'shape' ), $rows );
	}

	/**
	 * List congregation events.
	 *
	 * @return list<array<string,mixed>> Event projections.
	 * @throws \RuntimeException When event storage cannot be read safely.
	 */
	public static function list(): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$table = Tables::name( 'congregation_events' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY start_date DESC,end_date DESC,id DESC LIMIT 1000', $table ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Congregation events could not be read safely.' );
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$date_order = strcmp( (string) $a['start_date'], (string) $b['start_date'] );
				if ( 0 !== $date_order ) {
					return $date_order;
				}
				$label_order = strcmp( (string) $a['label'], (string) $b['label'] );
				return 0 !== $label_order ? $label_order : strcmp( (string) $a['id'], (string) $b['id'] );
			}
		);
		return array_map( array( self::class, 'shape' ), $rows ? $rows : array() );
	}

	/**
	 * Create an event.
	 *
	 * @param array<string,mixed> $input Event values.
	 * @return array<string,mixed> Created event.
	 */
	public static function create( array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$id = Input::uuid();
		return \CLM\OverseerSuite\Support_Digest_Lock::with(
			static function () use ( $wpdb, $input, $id ): array {
				// Settings writes use the same mutex. Resolve the default circuit
				// overseer only after acquiring it so the immutable event snapshot is
				// linearizable with a concurrent profile change.
				Congregation_Profile::reset();
				$data  = self::values( $input, true );
				$data += array(
					'id'         => $id,
					'created_at' => Input::now(),
					'updated_at' => Input::now(),
				);
				Db::transaction(
					static function () use ( $wpdb, $data ): void {
						self::assert_unique_circuit_visit_week( $data );
						self::assert_operational_change_allowed( null, $data );
						Db::assert_write( $wpdb->insert( Tables::name( 'congregation_events' ), $data ) );
					}
				);
				Support_Digests::reset_operational_week_cache();
				Security::audit( 'event.create', 'congregation_event', $id );
				return self::with_talk_notice( self::get( $id ) );
			}
		);
	}

	/**
	 * Update an event.
	 *
	 * @param string              $id    Event identifier.
	 * @param array<string,mixed> $input Changed values.
	 * @return array<string,mixed> Updated event.
	 * @throws Domain_Error When the resulting date range is invalid.
	 */
	public static function update( string $id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$id   = Input::id( $id );
		$data = self::values( $input, false );
		return \CLM\OverseerSuite\Support_Digest_Lock::with(
			static function () use ( $wpdb, $id, $data ): array {
				$not_held = array( array(), array() );
				Db::transaction(
					static function () use ( $wpdb, $id, $data, &$not_held ): void {
						$current      = self::row( $id, true );
						$data         = self::cancellation_write_values( $data, $current );
						$prospective  = array_replace( $current, $data );
						$merged_start = $prospective['start_date'];
						$merged_end   = $prospective['end_date'];
						if ( $merged_end < $merged_start ) {
							throw new Domain_Error( 'endDate cannot be before startDate.' );
						}
						self::assert_circuit_visit_range( $prospective );
						self::assert_unique_circuit_visit_week( $prospective, $id );
						self::assert_operational_change_allowed( $current, $prospective );
						$not_held                 = self::not_held( $current );
						$write_data               = self::program_write_values( $data, $prospective );
						$write_data['updated_at'] = Input::now();
						Db::assert_write( $wpdb->update( Tables::name( 'congregation_events' ), $write_data, array( 'id' => $id ) ) );
					}
				);
				Support_Digests::reset_operational_week_cache();
				Public_Talks::announce_held_again( $not_held[0] );
				Watchtower_Conductors::announce_held_again( $not_held[1] );
				Security::audit( 'event.update', 'congregation_event', $id );
				return self::with_talk_notice( self::get( $id ) );
			}
		);
	}

	/**
	 * What has no meeting before an event changes: the talks, and the weekends
	 * with a Watchtower conductor chosen for them. Whatever is held after the
	 * change is told to its people.
	 *
	 * @param array<string,mixed> $row Stored event.
	 * @return array{0:array<string,string>,1:list<string>} Public_Talks::coming_talks_not_held() and Watchtower_Conductors::chosen_not_held().
	 */
	private static function not_held( array $row ): array {
		// Another request may have changed the calendar while this one waited for the lock.
		Support_Digests::reset_operational_week_cache();
		$from = Congregation_Profile::week_dates( (string) $row['start_date'] )['start'];
		$to   = Congregation_Profile::week_dates( (string) $row['end_date'] )['end'];
		return array( Public_Talks::coming_talks_not_held( $from, $to ), Watchtower_Conductors::chosen_not_held( $from, $to ) );
	}

	/**
	 * Tell whoever saved an event that a public talk is still planned for a
	 * weekend meeting it cancels, or on which the circuit overseer gives the
	 * talk. The planned talk is kept, and has to be moved.
	 *
	 * @param array<string,mixed> $event Saved event projection.
	 * @return array<string,mixed> The event, with `talkNotice` when there is such a talk.
	 */
	private static function with_talk_notice( array $event ): array {
		global $wpdb;
		$visit = 'circuit-visit' === $event['type'];
		if ( true !== $event['cancelsWeekend'] && ! $visit ) {
			return $event;
		}
		try {
			$from = max( Input::today(), Congregation_Profile::week_dates( (string) $event['startDate'] )['start'] );
			$to   = Congregation_Profile::week_dates( (string) $event['endDate'] )['end'];
			Db::clear_error();
			$talks = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,date,kind,is_local FROM %i WHERE status <> 'cancelled' AND date BETWEEN %s AND %s ORDER BY date,id LIMIT 100",
					Tables::name( 'public_talks' ),
					$from,
					$to
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $talks ) ) {
				return $event;
			}
			$streams  = array_values( array_filter( $talks, array( Public_Talks::class, 'is_livestream' ) ) );
			$parts    = Weekend_Meetings::talks_not_held( $talks );
			$wanted   = $visit ? Weekend_Meetings::SPEAKER_ONLY : Weekend_Meetings::WHOLE_MEETING;
			$talks    = array_filter( $talks, static fn( array $talk ): bool => ( $parts[ (string) $talk['id'] ] ?? null ) === $wanted );
			$planned  = array_values( array_unique( array_map( 'strval', array_column( $talks, 'date' ) ) ) );
			$own_talk = $visit && array() !== array_filter( array_column( Weekend_Meetings::visits( $planned, true ), 'talkId' ) );
		} catch ( \Throwable ) {
			// The event is saved, and the list of talks says it too.
			return $event;
		}
		if ( array() !== $streams && count( $talks ) === ( $visit ? 0 : count( $streams ) ) ) {
			return $event + array(
				'talkNotice' => sprintf(
					$visit
						? 'A livestream from the branch office is planned for %s, so the circuit overseer gives no public talk that day. If he does, change the livestream to a public talk.'
						: 'A livestream from the branch office is planned for %s. The weekend meeting is cancelled, so its two prayers fall away.',
					self::spoken_date( (string) $streams[0]['date'] )
				),
			);
		}
		if ( array() === $planned ) {
			return $event;
		}
		$named = implode( ', ', array_map( array( self::class, 'spoken_date' ), array_slice( $planned, 0, 3 ) ) );
		$more  = count( $planned ) - 3;
		if ( $visit ) {
			// A visit is within one week, so there is one weekend.
			$visiting = in_array( 0, array_map( 'intval', array_column( $talks, 'is_local' ) ), true );
			return $event + array(
				'talkNotice' => sprintf( 'A public talk is planned for %s. The circuit overseer gives the talk that weekend, so move the planned talk to another date. Its chairman and reader move with it', $named )
					. ( $own_talk ? '.' : ', so choose them again for the visit weekend.' . ( $visiting ? ' ' . Weekend_Meetings::OWN_TALK_HINT : '' ) ),
			);
		}
		return $event + array(
			'talkNotice' => 1 === count( $planned )
				? sprintf( 'A public talk is planned for %s. The weekend meeting is cancelled, so move the talk to another date.', $named )
				: sprintf( 'Public talks are planned for %s. Those weekend meetings are cancelled, so move the talks to other dates.', $named . ( $more > 0 ? sprintf( ' and %d more', $more ) : '' ) ),
		);
	}

	/**
	 * A date as a sentence says it, such as "Sunday 27 December 2026".
	 *
	 * @param string $date ISO date.
	 */
	private static function spoken_date( string $date ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->format( 'l j F Y' );
	}

	/**
	 * Return one event.
	 *
	 * @param string $id Event identifier.
	 * @return array<string,mixed> Event projection.
	 */
	public static function get( string $id ): array {
		Security::require_cap( 'clm_manage_meeting_program' );
		return self::shape( self::row( $id ) );
	}

	/**
	 * Delete an event after sensitive confirmation.
	 *
	 * @param string $id Event identifier.
	 */
	public static function delete( string $id ): void {
		Security::require_cap( 'clm_manage_meeting_program' );
		Security::require_browser_session();
		self::delete_row_locked( $id );
	}

	/**
	 * Delete an event for a verified mobile administrator device.
	 *
	 * @param string $id Event identifier.
	 */
	public static function delete_for_mobile( string $id ): void {
		Security::require_cap( 'clm_manage_meeting_program' );
		self::delete_row_locked( $id );
	}

	/**
	 * Delete an event inside the digest lock and DB transaction after caller auth checks.
	 *
	 * @param string $id Event identifier.
	 */
	private static function delete_row_locked( string $id ): void {
		global $wpdb;
		\CLM\OverseerSuite\Support_Digest_Lock::with(
			static function () use ( $wpdb, $id ): void {
				$not_held = array( array(), array() );
				Db::transaction(
					static function () use ( $wpdb, $id, &$not_held ): void {
						$current = self::row( $id, true );
						self::assert_operational_change_allowed( $current, null );
						$not_held = self::not_held( $current );
						Db::assert_write( $wpdb->delete( Tables::name( 'congregation_events' ), array( 'id' => $id ), array( '%s' ) ) );
					}
				);
				Support_Digests::reset_operational_week_cache();
				Public_Talks::announce_held_again( $not_held[0] );
				Watchtower_Conductors::announce_held_again( $not_held[1] );
				Security::audit( 'event.delete', 'congregation_event', $id );
			}
		);
	}

	/**
	 * Prevent profile changes from silently moving saved assignments.
	 *
	 * The caller holds the provisioning and support-digest mutexes and a database
	 * transaction. Only weeks containing real assignments participate, so a newly
	 * introduced circuit-visit weekday remains configurable on upgraded sites
	 * unless changing it would reinterpret already assigned data.
	 *
	 * @param string   $current_circuit_day        Current circuit-visit weekday.
	 * @param string   $proposed_circuit_day       Proposed circuit-visit weekday.
	 * @param string[] $current_cancelling_types   Current cancelling event types.
	 * @param string[] $proposed_cancelling_types  Proposed cancelling event types.
	 * @throws Domain_Error When saved assignments would change operational dates.
	 * @throws \RuntimeException When assignment or event state cannot be read safely.
	 */
	public static function assert_profile_calendar_change_allowed(
		string $current_circuit_day,
		string $proposed_circuit_day,
		array $current_cancelling_types,
		array $proposed_cancelling_types
	): void {
		if (
			$current_circuit_day === $proposed_circuit_day
			&& $current_cancelling_types === $proposed_cancelling_types
		) {
			return;
		}
		// The caller may have populated the request cache before waiting on the
		// provisioning/digest mutexes. Re-read committed profile state before
		// resolved_dates() participates in the locked projection.
		Congregation_Profile::reset();
		$assigned_weeks = self::locked_assigned_weeks();
		if ( array() === $assigned_weeks ) {
			return;
		}
		$assigned_weeks = self::resolve_assigned_weeks( $assigned_weeks );
		$events         = self::locked_events_for_weeks( $assigned_weeks );
		self::assert_week_projections_compatible(
			$assigned_weeks,
			$events,
			$events,
			$current_circuit_day,
			$proposed_circuit_day,
			$current_cancelling_types,
			$proposed_cancelling_types
		);
	}

	/**
	 * Validate event persistence values.
	 *
	 * @param array<string,mixed> $input    Event values.
	 * @param bool                $creating Whether required create fields apply.
	 * @return array<string,mixed> Database values.
	 * @throws Domain_Error When the date range is invalid.
	 */
	private static function values( array $input, bool $creating ): array {
		$data = array();
		if ( $creating || array_key_exists( 'type', $input ) ) {
			$data['type'] = Input::enum( $input['type'] ?? '', self::TYPES, 'type' );
		}
		if ( $creating || array_key_exists( 'label', $input ) ) {
			$data['label'] = Input::text( $input['label'] ?? '', 190, 'label', true );
		}
		if ( $creating || array_key_exists( 'startDate', $input ) ) {
			$data['start_date'] = Input::date( $input['startDate'] ?? '', 'startDate' );
		}
		if ( $creating || array_key_exists( 'endDate', $input ) ) {
			$data['end_date'] = Input::date( $input['endDate'] ?? '', 'endDate' );
		}
		if ( array_key_exists( 'notes', $input ) ) {
			$data['notes'] = Input::textarea( $input['notes'], self::NOTES_MAX, 'notes' );
		}
		if ( array_key_exists( 'circuitOverseerName', $input ) ) {
			$data['circuit_overseer_name'] = Input::text( $input['circuitOverseerName'], 190, 'circuitOverseerName' );
		}
		if ( array_key_exists( 'serviceTalkTitle', $input ) ) {
			$data['service_talk_title'] = Input::text( $input['serviceTalkTitle'], 500, 'serviceTalkTitle' );
		}
		if ( array_key_exists( 'publicTalkTitle', $input ) ) {
			$data['public_talk_title'] = Input::text( $input['publicTalkTitle'], 500, 'publicTalkTitle' );
		}
		if ( array_key_exists( 'concludingTalkTitle', $input ) ) {
			$data['concluding_talk_title'] = Input::text( $input['concludingTalkTitle'], 500, 'concludingTalkTitle' );
		}
		foreach (
			array(
				'closingSongNumber'        => 'closing_song_number',
				'weekendClosingSongNumber' => 'weekend_closing_song_number',
			) as $field => $column
		) {
			if ( array_key_exists( $field, $input ) ) {
				$data[ $column ] = null === $input[ $field ] || '' === $input[ $field ]
					? null
					: Input::integer( $input[ $field ], 1, 999, $field );
			}
		}
		foreach (
			array(
				'cancelsMidweek' => 'cancels_midweek',
				'cancelsWeekend' => 'cancels_weekend',
			) as $field => $column
		) {
			if ( array_key_exists( $field, $input ) ) {
				$data[ $column ] = Input::boolean( $input[ $field ], $field ) ? 1 : 0;
			}
		}
		if ( isset( $data['start_date'], $data['end_date'] ) && $data['end_date'] < $data['start_date'] ) {
			throw new Domain_Error( 'endDate cannot be before startDate.' );
		}
		if ( $creating ) {
			$data = self::cancellation_write_values( $data, null );
			self::assert_circuit_visit_range( $data );
			if ( 'circuit-visit' === $data['type'] ) {
				if ( ! array_key_exists( 'circuit_overseer_name', $data ) ) {
					$profile                       = Congregation_Profile::values();
					$data['circuit_overseer_name'] = (string) ( $profile['circuitOverseerName'] ?? '' );
				}
				$data['service_talk_title']  ??= '';
				$data['closing_song_number'] ??= null;
			} else {
				$data = self::program_write_values( $data, $data );
			}
		}
		return $data;
	}

	/**
	 * Settle which meetings a write says the event cancels.
	 *
	 * A choice belongs to the type it was made for: an older app that changes the
	 * type without sending one puts the event back on the setting for its new type.
	 *
	 * @param array<string,mixed>      $changed Validated changed database values.
	 * @param array<string,mixed>|null $current Stored event, or null on create.
	 * @return array<string,mixed> Values safe to persist.
	 * @throws Domain_Error When a circuit visit is asked to cancel a meeting.
	 */
	private static function cancellation_write_values( array $changed, ?array $current ): array {
		$type = $changed['type'] ?? ( $current['type'] ?? null );
		if ( 'circuit-visit' === $type ) {
			if ( 1 === ( $changed['cancels_midweek'] ?? 0 ) || 1 === ( $changed['cancels_weekend'] ?? 0 ) ) {
				throw new Domain_Error( 'A circuit visit does not cancel meetings.' );
			}
			$changed['cancels_midweek'] = null;
			$changed['cancels_weekend'] = null;
		} elseif ( null !== $current && $type !== $current['type'] ) {
			$changed += array(
				'cancels_midweek' => null,
				'cancels_weekend' => null,
			);
		}
		return $changed;
	}

	/**
	 * Clear circuit-program fields when an event is changed to another type.
	 *
	 * Program data belongs to one circuit-visit snapshot and must not remain
	 * latent on an assembly, convention, or generic event row.
	 *
	 * @param array<string,mixed> $changed     Validated changed database values.
	 * @param array<string,mixed> $prospective Complete prospective event row.
	 * @return array<string,mixed> Values safe to persist.
	 */
	private static function program_write_values( array $changed, array $prospective ): array {
		if ( 'circuit-visit' !== ( $prospective['type'] ?? null ) ) {
			$changed['circuit_overseer_name'] = null;
			$changed['service_talk_title']    = null;
			$changed['closing_song_number']   = null;
			$changed['public_talk_title']     = null;
			$changed['concluding_talk_title'] = null;

			$changed['weekend_closing_song_number'] = null;
		}
		return $changed;
	}

	/**
	 * Load an event row.
	 *
	 * @param string $id         Event identifier.
	 * @param bool   $for_update Whether to lock the row.
	 * @return array<string,mixed> Database row.
	 * @throws Domain_Error When the event does not exist.
	 */
	private static function row( string $id, bool $for_update = false ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'congregation_events' );
		$query = $for_update
			? 'SELECT * FROM %i WHERE id = %s FOR UPDATE'
			: 'SELECT * FROM %i WHERE id = %s';
		$row   = $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Selected from two fixed internal query literals.
			$wpdb->prepare( $query, $table, $id ),
			ARRAY_A
		);
		if ( ! $row ) {
			throw new Domain_Error( 'Event not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Require a circuit visit to stay inside one Monday-start week.
	 *
	 * @param array<string,mixed> $event Complete database-style event values.
	 * @throws Domain_Error When a circuit visit spans a Monday boundary.
	 */
	private static function assert_circuit_visit_range( array $event ): void {
		if ( 'circuit-visit' !== ( $event['type'] ?? null ) ) {
			return;
		}
		$start = self::strict_date( $event['start_date'] ?? null, 'startDate' );
		$end   = self::strict_date( $event['end_date'] ?? null, 'endDate' );
		if ( self::monday_for( $start ) !== self::monday_for( $end ) ) {
			throw new Domain_Error(
				'A circuit visit must start and end within one Monday-to-Sunday meeting week.',
				409,
				'circuit_visit_week_span'
			);
		}
	}

	/**
	 * Keep one unambiguous circuit-program snapshot per Monday-start week.
	 *
	 * Event writers already hold the cross-request support-digest mutex. The row
	 * locks here therefore protect updates while the mutex serializes otherwise
	 * empty-range creates which cannot be guarded by a database uniqueness key.
	 *
	 * @param array<string,mixed> $event      Complete prospective event row.
	 * @param string|null         $exclude_id Existing event being updated.
	 * @throws Domain_Error When another circuit visit owns the same week.
	 * @throws \RuntimeException When existing event state cannot be checked.
	 */
	private static function assert_unique_circuit_visit_week( array $event, ?string $exclude_id = null ): void {
		global $wpdb;
		if ( 'circuit-visit' !== ( $event['type'] ?? null ) ) {
			return;
		}
		$start      = self::strict_date( $event['start_date'] ?? null, 'startDate' );
		$week_start = self::monday_for( $start );
		$week_end   = $start
			->modify( sprintf( '-%d days', (int) $start->format( 'N' ) - 1 ) )
			->modify( '+6 days' )
			->format( 'Y-m-d' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,start_date FROM %i WHERE type = %s AND end_date >= %s AND start_date <= %s ORDER BY start_date,id LIMIT 1001 FOR UPDATE',
				Tables::name( 'congregation_events' ),
				'circuit-visit',
				$week_start,
				$week_end
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 1000 ) {
			throw new \RuntimeException( 'Circuit-visit events could not be checked safely.' );
		}
		foreach ( $rows as $row ) {
			$id = Input::id( $row['id'] ?? '', 'eventId' );
			if ( null !== $exclude_id && $id === $exclude_id ) {
				continue;
			}
			$stored_start = self::strict_date( $row['start_date'] ?? null, 'stored startDate' );
			if ( self::monday_for( $stored_start ) === $week_start ) {
				throw new Domain_Error(
					'Only one circuit visit can be defined for a meeting week.',
					409,
					'circuit_visit_week_conflict'
				);
			}
		}
	}

	/**
	 * Reject an event mutation that changes an assigned week's operational state.
	 *
	 * @param array<string,mixed>|null $current     Current event, or null on create.
	 * @param array<string,mixed>|null $prospective Proposed event, or null on delete.
	 * @throws \RuntimeException When assignment, event, or profile state cannot be read safely.
	 */
	private static function assert_operational_change_allowed( ?array $current, ?array $prospective ): void {
		// Event mutations acquire the digest mutex before reaching this method.
		// Discard profile state read before that wait so both nominal week dates
		// and the operational policy come from the same committed configuration.
		Congregation_Profile::reset();
		$profile        = Congregation_Profile::values();
		$affected_spans = self::affected_date_spans( $current, $prospective );
		if ( array() === $affected_spans ) {
			return;
		}
		$year_ranges     = self::year_ranges_for_spans( $affected_spans );
		$candidate_weeks = self::locked_assigned_weeks( $year_ranges );
		if ( array() === $candidate_weeks ) {
			return;
		}
		$resolved_weeks = self::resolve_assigned_weeks( $candidate_weeks );
		$assigned_weeks = array();
		foreach ( $resolved_weeks as $id => $state ) {
			if ( self::range_overlaps_any( $state['dates']['start'], $state['dates']['end'], $affected_spans ) ) {
				$assigned_weeks[ $id ] = $state;
			}
		}
		if ( array() === $assigned_weeks ) {
			return;
		}
		$current_events = self::locked_events_for_weeks( $assigned_weeks );
		$next_events    = self::replace_event( $current_events, $current, $prospective );
		$circuit_day    = $profile['circuitVisitMeetingDay'] ?? null;
		$cancelling     = $profile['cancellingEventTypes'] ?? null;
		if ( ! is_string( $circuit_day ) || ! is_array( $cancelling ) ) {
			throw new \RuntimeException( 'Operational calendar configuration could not be read safely.' );
		}
		self::assert_week_projections_compatible(
			$assigned_weeks,
			$current_events,
			$next_events,
			$circuit_day,
			$circuit_day,
			$cancelling,
			$cancelling
		);
	}

	/**
	 * Extract validated date spans from the old and/or new event rows.
	 *
	 * @param array<string,mixed>|null $current     Current event, or null on create.
	 * @param array<string,mixed>|null $prospective Proposed event, or null on delete.
	 * @return list<array{start:string,end:string}>
	 * @throws \RuntimeException When an event date range is inverted.
	 */
	private static function affected_date_spans( ?array $current, ?array $prospective ): array {
		$spans = array();
		foreach ( array( $current, $prospective ) as $event ) {
			if ( null === $event ) {
				continue;
			}
			$start = self::strict_date( $event['start_date'] ?? null, 'startDate' );
			$end   = self::strict_date( $event['end_date'] ?? null, 'endDate' );
			if ( $end < $start ) {
				throw new \RuntimeException( 'Congregation event history contains an invalid date range.' );
			}
			$spans[] = array(
				'start' => $start->format( 'Y-m-d' ),
				'end'   => $end->format( 'Y-m-d' ),
			);
		}
		return $spans;
	}

	/**
	 * Map event date spans to merged inclusive year windows matching week resolution.
	 *
	 * @param array<int,array{start:string,end:string}> $spans Event date spans.
	 * @phpstan-param list<array{start:string,end:string}> $spans
	 * @return list<array{start:int,end:int}>
	 */
	private static function year_ranges_for_spans( array $spans ): array {
		$ranges = array();
		foreach ( $spans as $span ) {
			$ranges[] = array(
				'start' => (int) substr( $span['start'], 0, 4 ) - 1,
				'end'   => (int) substr( $span['end'], 0, 4 ) + 1,
			);
		}
		usort(
			$ranges,
			static fn( array $a, array $b ): int => array( $a['start'], $a['end'] ) <=> array( $b['start'], $b['end'] )
		);
		$merged = array();
		foreach ( $ranges as $range ) {
			$last_index = count( $merged ) - 1;
			if ( $last_index >= 0 && $range['start'] <= $merged[ $last_index ]['end'] + 1 ) {
				$merged[ $last_index ]['end'] = max( $merged[ $last_index ]['end'], $range['end'] );
				continue;
			}
			$merged[] = $range;
		}
		return $merged;
	}

	/**
	 * Resolve each assigned week once and fail closed if any candidate cannot resolve.
	 *
	 * @param array<string,array{week:array<string,mixed>,schedule:bool,supportMidweek:bool,supportWeekend:bool}> $assigned_weeks Assigned week metadata.
	 * @return array<string,array{week:array<string,mixed>,dates:array{start:string,end:string,meeting:string,weekend:string,sunday:string},schedule:bool,supportMidweek:bool,supportWeekend:bool}>
	 * @throws \RuntimeException When any assigned meeting week cannot be resolved safely.
	 */
	private static function resolve_assigned_weeks( array $assigned_weeks ): array {
		$resolved = array();
		foreach ( $assigned_weeks as $id => $state ) {
			$dates = Support_Digests::resolved_dates( $state['week'] );
			if ( null === $dates ) {
				throw new \RuntimeException( 'An assigned meeting week could not be resolved safely.' );
			}
			$resolved[ $id ] = $state + array( 'dates' => $dates );
		}
		return $resolved;
	}

	/**
	 * Check whether an inclusive date range overlaps any target span.
	 *
	 * @param string                                    $start Range start ISO date.
	 * @param string                                    $end   Range end ISO date.
	 * @param array<int,array{start:string,end:string}> $spans Target ISO date spans.
	 * @phpstan-param list<array{start:string,end:string}> $spans
	 */
	private static function range_overlaps_any( string $start, string $end, array $spans ): bool {
		foreach ( $spans as $span ) {
			if ( $start <= $span['end'] && $end >= $span['start'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Merge overlapping or contiguous inclusive ISO date ranges into minimal windows.
	 *
	 * @param array<int,array{start:string,end:string}> $ranges Inclusive ISO date ranges.
	 * @phpstan-param list<array{start:string,end:string}> $ranges
	 * @return list<array{start:string,end:string}>
	 */
	private static function merge_date_ranges( array $ranges ): array {
		usort(
			$ranges,
			static fn( array $a, array $b ): int => array( $a['start'], $a['end'] ) <=> array( $b['start'], $b['end'] )
		);
		$merged = array();
		foreach ( $ranges as $range ) {
			$last_index = count( $merged ) - 1;
			if ( $last_index >= 0 ) {
				$next_day = self::strict_date( $merged[ $last_index ]['end'], 'meeting week end' )
					->modify( '+1 day' )
					->format( 'Y-m-d' );
				if ( $range['start'] <= $next_day ) {
					$merged[ $last_index ]['end'] = max( $merged[ $last_index ]['end'], $range['end'] );
					continue;
				}
			}
			$merged[] = $range;
		}
		return $merged;
	}

	/**
	 * Lock assigned meeting weeks and record which assignment domains they use.
	 *
	 * @param array<int,array{start:int,end:int}>|null $year_ranges Optional inclusive year windows.
	 * @phpstan-param list<array{start:int,end:int}>|null $year_ranges
	 * @return array<string,array{week:array<string,mixed>,schedule:bool,supportMidweek:bool,supportWeekend:bool}>
	 * @throws \RuntimeException When assignment state cannot be read completely.
	 */
	private static function locked_assigned_weeks( ?array $year_ranges = null ): array {
		global $wpdb;
		if ( array() === $year_ranges ) {
			return array();
		}
		$weeks       = Tables::name( 'meeting_weeks' );
		$parts       = Tables::name( 'meeting_parts' );
		$assignments = Tables::name( 'assignments' );
		$support     = Tables::name( 'support_assignments' );
		$year_clause = '';
		$year_args   = array();
		if ( null !== $year_ranges ) {
			$year_predicates = array();
			foreach ( $year_ranges as $range ) {
				$year_predicates[] = 'mw.year BETWEEN %d AND %d';
				$year_args[]       = $range['start'];
				$year_args[]       = $range['end'];
			}
			$year_clause = 1 === count( $year_predicates )
				? ' AND ' . $year_predicates[0]
				: ' AND (' . implode( ' OR ', $year_predicates ) . ')';
		}

		$schedule_args = array_merge( array( $weeks, $parts, $assignments ), $year_args );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The optional year clause contains only fixed SQL predicates and %d placeholders.
		$schedule_rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain fixed table identifiers plus optional year-window bounds.
			$wpdb->prepare(
				"SELECT mw.id,mw.week_date,mw.month,mw.year
				 FROM %i mw
				 WHERE EXISTS (
					SELECT 1 FROM %i mp INNER JOIN %i a ON a.meeting_part_id = mp.id
					WHERE mp.meeting_week_id = mw.id
				 ){$year_clause}
				 ORDER BY BINARY mw.id LIMIT 1001 FOR UPDATE",
				...$schedule_args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $schedule_rows ) ) {
			throw new \RuntimeException( 'Assigned meeting weeks could not be checked safely.' );
		}
		if ( count( $schedule_rows ) > 1000 ) {
			throw new \RuntimeException( 'The assigned meeting-week set is too large to validate safely.' );
		}

		$one_meeting_roles = array(
			'midweek' => array(),
			'weekend' => array(),
		);
		foreach ( Support_Roles::all() as $role => $definition ) {
			$scope = $definition['meetingScope'] ?? null;
			if ( 'midweek' === $scope || 'weekend' === $scope ) {
				$one_meeting_roles[ $scope ][] = (string) $role;
			}
		}
		$support_args      = array();
		$scope_expressions = array();
		// A week has a midweek duty when any of its roles is not weekend-only, and
		// a weekend duty when any of them is not midweek-only.
		foreach ( array( 'weekend', 'midweek' ) as $scope ) {
			$roles = $one_meeting_roles[ $scope ];
			if ( array() === $roles ) {
				$scope_expressions[] = '1';
				continue;
			}
			sort( $roles, SORT_STRING );
			$role_placeholders   = implode( ',', array_fill( 0, count( $roles ), '%s' ) );
			$scope_expressions[] = "EXISTS (
				SELECT 1 FROM %i sm
				WHERE sm.meeting_week_id = mw.id
				AND (sm.role IS NULL OR BINARY sm.role NOT IN ($role_placeholders))
			)";
			$support_args[]      = $support;
			array_push( $support_args, ...$roles );
		}
		list( $midweek_expression, $weekend_expression ) = $scope_expressions;
		$support_args[]                                  = $weeks;
		$support_args[]                                  = $support;
		array_push( $support_args, ...$year_args );

		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The expressions contain only fixed query fragments and generated placeholders; role IDs and year bounds remain prepared values.
		$support_rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the optional generated role list, fixed table identifiers, and optional year-window bounds.
			$wpdb->prepare(
				"SELECT mw.id,mw.week_date,mw.month,mw.year,$midweek_expression AS support_midweek,$weekend_expression AS support_weekend
				 FROM %i mw
				 WHERE EXISTS (
					SELECT 1 FROM %i sa WHERE sa.meeting_week_id = mw.id
				 ){$year_clause}
				 ORDER BY BINARY mw.id LIMIT 1001 FOR UPDATE",
				...$support_args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $support_rows ) ) {
			throw new \RuntimeException( 'Assigned support weeks could not be checked safely.' );
		}
		if ( count( $support_rows ) > 1000 ) {
			throw new \RuntimeException( 'The assigned support-week set is too large to validate safely.' );
		}

		$out = array();
		foreach ( $schedule_rows as $row ) {
			$id         = Input::id( $row['id'] ?? '', 'meetingWeekId' );
			$out[ $id ] = array(
				'week'           => $row,
				'schedule'       => true,
				'supportMidweek' => false,
				'supportWeekend' => false,
			);
		}
		foreach ( $support_rows as $row ) {
			$id              = Input::id( $row['id'] ?? '', 'meetingWeekId' );
			$support_midweek = $row['support_midweek'] ?? null;
			$support_weekend = $row['support_weekend'] ?? 1;
			if (
				! in_array( $support_midweek, array( 0, 1, '0', '1' ), true )
				|| ! in_array( $support_weekend, array( 0, 1, '0', '1' ), true )
			) {
				throw new \RuntimeException( 'Assigned support-week scope could not be checked safely.' );
			}
			$out[ $id ]                 ??= array(
				'week'     => $row,
				'schedule' => false,
			);
			$out[ $id ]['supportMidweek'] = 1 === (int) $support_midweek;
			$out[ $id ]['supportWeekend'] = 1 === (int) $support_weekend;
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Lock and validate events overlapping the resolved assigned-week windows.
	 *
	 * @param array<string,array{week:array<string,mixed>,dates:array{start:string,end:string,meeting:string,weekend:string,sunday:string},schedule:bool,supportMidweek:bool,supportWeekend:bool}> $assigned_weeks Resolved assigned week metadata.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When event state cannot be read completely.
	 */
	private static function locked_events_for_weeks( array $assigned_weeks ): array {
		global $wpdb;
		if ( array() === $assigned_weeks ) {
			return array();
		}
		$week_ranges = array();
		foreach ( $assigned_weeks as $state ) {
			$week_ranges[] = array(
				'start' => $state['dates']['start'],
				'end'   => $state['dates']['end'],
			);
		}
		$windows    = self::merge_date_ranges( $week_ranges );
		$query_args = array( Tables::name( 'congregation_events' ) );
		if ( 1 === count( $windows ) ) {
			$where_clause = 'end_date >= %s AND start_date <= %s';
			$query_args[] = $windows[0]['start'];
			$query_args[] = $windows[0]['end'];
		} else {
			$predicates = array();
			foreach ( $windows as $window ) {
				$predicates[] = '(end_date >= %s AND start_date <= %s)';
				$query_args[] = $window['start'];
				$query_args[] = $window['end'];
			}
			$where_clause = implode( ' OR ', $predicates );
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The WHERE clause contains only fixed date-window predicates and %s placeholders.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the table identifier plus start/end bounds for each merged date window.
			$wpdb->prepare(
				"SELECT id,type,label,start_date,end_date,cancels_midweek,cancels_weekend
				 FROM %i
				 WHERE {$where_clause}
				 ORDER BY start_date,end_date,id LIMIT 1001 FOR UPDATE",
				...$query_args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Congregation events could not be locked safely.' );
		}
		if ( count( $rows ) > 1000 ) {
			throw new \RuntimeException( 'Congregation event history is too large to validate safely.' );
		}
		$events = array();
		foreach ( $rows as $row ) {
			$events[] = self::normalized_event( $row );
		}
		return $events;
	}

	/**
	 * Replace one event in a locked in-memory event set.
	 *
	 * @param list<array<string,mixed>> $events      Existing events.
	 * @param array<string,mixed>|null  $current     Current event.
	 * @param array<string,mixed>|null  $prospective Proposed event.
	 * @return list<array<string,mixed>>
	 * @throws Domain_Error When the proposed event is invalid.
	 * @throws \RuntimeException When the proposed event range is invalid.
	 */
	private static function replace_event( array $events, ?array $current, ?array $prospective ): array {
		$current_id = null === $current ? null : (string) ( $current['id'] ?? '' );
		$out        = array();
		foreach ( $events as $event ) {
			if ( null !== $current_id && $current_id === (string) $event['id'] ) {
				continue;
			}
			$out[] = $event;
		}
		if ( null !== $prospective ) {
			$out[] = self::normalized_event( $prospective );
		}
		return $out;
	}

	/**
	 * Compare operational projections only for weeks containing saved duties.
	 *
	 * @param array<string,array{week:array<string,mixed>,dates:array{start:string,end:string,meeting:string,weekend:string,sunday:string},schedule:bool,supportMidweek:bool,supportWeekend:bool}> $assigned_weeks          Resolved assigned week metadata.
	 * @param list<array<string,mixed>>                                                                                                                                                            $current_events          Current events.
	 * @param list<array<string,mixed>>                                                                                                                                                            $next_events             Proposed events.
	 * @param string                                                                                                                                                                               $current_circuit_day      Current circuit weekday.
	 * @param string                                                                                                                                                                               $next_circuit_day         Proposed circuit weekday.
	 * @param string[]                                                                                                                                                                             $current_cancelling_types Current cancelling types.
	 * @param string[]                                                                                                                                                                             $next_cancelling_types    Proposed cancelling types.
	 * @throws Domain_Error When one assignment domain would be reinterpreted.
	 */
	private static function assert_week_projections_compatible(
		array $assigned_weeks,
		array $current_events,
		array $next_events,
		string $current_circuit_day,
		string $next_circuit_day,
		array $current_cancelling_types,
		array $next_cancelling_types
	): void {
		foreach ( $assigned_weeks as $state ) {
			$current = self::operational_projection( $state['dates'], $current_events, $current_circuit_day, $current_cancelling_types );
			$next    = self::operational_projection( $state['dates'], $next_events, $next_circuit_day, $next_cancelling_types );
			if ( $current === $next ) {
				continue;
			}
			$blocked = array();
			if ( $current['meeting'] !== $next['meeting'] && ( $state['schedule'] || $state['supportMidweek'] ) ) {
				$blocked[] = self::blocked_meeting(
					'midweek',
					(string) ( $current['meeting'] ?? $next['meeting'] ),
					match ( true ) {
						null === $next['meeting']    => 'would be cancelled',
						null === $current['meeting'] => 'would be held again',
						default                      => 'would move to ' . self::spoken_date( $next['meeting'] ),
					},
					implode(
						' and ',
						array_keys(
							array_filter(
								array(
									'programme'    => $state['schedule'],
									'support team' => $state['supportMidweek'],
								)
							)
						)
					)
				);
			}
			if ( $current['weekendCancelled'] !== $next['weekendCancelled'] && $state['supportWeekend'] ) {
				$blocked[] = self::blocked_meeting(
					'weekend',
					$state['dates']['weekend'],
					$next['weekendCancelled'] ? 'would be cancelled' : 'would be held again',
					'support team'
				);
			}
			if ( array() !== $blocked ) {
				throw new Domain_Error(
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
					implode( ' ', $blocked ) . ' Remove them there first, then try again.',
					409,
					'calendar_assignments_locked'
				);
			}
		}
	}

	/**
	 * Say which meeting would change while people are still assigned to it.
	 *
	 * @param string $meeting midweek or weekend.
	 * @param string $date    The meeting's date.
	 * @param string $change  What would happen to it.
	 * @param string $where   Where its names are.
	 */
	private static function blocked_meeting( string $meeting, string $date, string $change, string $where ): string {
		return sprintf( 'The %1$s meeting on %2$s %3$s, but people are still assigned in its %4$s.', $meeting, self::spoken_date( $date ), $change, $where );
	}

	/**
	 * Project one week using pre-resolved week dates, an explicit event set, and profile values.
	 *
	 * @param array{start:string,end:string,meeting:string,weekend:string,sunday:string} $dates            Pre-resolved meeting-week dates.
	 * @param list<array<string,mixed>>                                                  $events           Event rows.
	 * @param string                                                                     $circuit_day      Circuit-visit weekday.
	 * @param string[]                                                                   $cancelling_types Cancelling event types.
	 * @return array{weekendCancelled:bool,meeting:?string} The midweek date is null when that meeting is cancelled.
	 */
	private static function operational_projection( array $dates, array $events, string $circuit_day, array $cancelling_types ): array {
		$midweek_cancelled = false;
		$weekend_cancelled = false;
		$circuit           = false;
		foreach ( $events as $event ) {
			if ( $event['start_date'] > $dates['end'] || $event['end_date'] < $dates['start'] ) {
				continue;
			}
			if ( 'circuit-visit' === $event['type'] ) {
				$circuit = $circuit
					|| self::monday_for( self::strict_date( $event['start_date'], 'startDate' ) ) === $dates['start'];
				continue;
			}
			$cancels           = self::cancels( $event, $cancelling_types );
			$midweek_cancelled = $midweek_cancelled || $cancels['midweek'];
			$weekend_cancelled = $weekend_cancelled || $cancels['weekend'];
		}
		if ( $midweek_cancelled ) {
			return array(
				'weekendCancelled' => $weekend_cancelled,
				'meeting'          => null,
			);
		}
		$meeting = $dates['meeting'];
		if ( $circuit ) {
			$meeting = self::strict_date( $dates['start'], 'meeting week start' )
				->modify( sprintf( '+%d days', Congregation_Profile::weekday_iso( $circuit_day ) - 1 ) )
				->format( 'Y-m-d' );
		}
		return array(
			'weekendCancelled' => $weekend_cancelled,
			'meeting'          => $meeting,
		);
	}

	/**
	 * Validate one database-style event row used for an integrity projection.
	 *
	 * @param array<string,mixed> $event Candidate row.
	 * @return array{id:string,type:string,label:string,start_date:string,end_date:string,cancels_midweek:mixed,cancels_weekend:mixed}
	 * @throws \RuntimeException When the stored event range is inverted.
	 */
	private static function normalized_event( array $event ): array {
		$id    = Input::id( $event['id'] ?? '', 'eventId' );
		$type  = Input::enum( $event['type'] ?? '', self::TYPES, 'type' );
		$label = Input::text( $event['label'] ?? '', 190, 'label', true );
		$start = self::strict_date( $event['start_date'] ?? null, 'startDate' );
		$end   = self::strict_date( $event['end_date'] ?? null, 'endDate' );
		if ( $end < $start ) {
			throw new \RuntimeException( 'Congregation event history contains an invalid date range.' );
		}
		return array(
			'id'              => $id,
			'type'            => $type,
			'label'           => $label,
			'start_date'      => $start->format( 'Y-m-d' ),
			'end_date'        => $end->format( 'Y-m-d' ),
			'cancels_midweek' => $event['cancels_midweek'] ?? null,
			'cancels_weekend' => $event['cancels_weekend'] ?? null,
		);
	}

	/**
	 * Parse one strict date.
	 *
	 * @param mixed  $value Candidate ISO date.
	 * @param string $field Internal field label.
	 * @throws Domain_Error When the value is not an ISO calendar date.
	 */
	private static function strict_date( mixed $value, string $field ): \DateTimeImmutable {
		$value = is_string( $value ) ? $value : '';
		$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field labels are never rendered directly.
			throw new Domain_Error( $field . ' must be a valid ISO date.' );
		}
		return $date;
	}

	/**
	 * Return the ISO Monday containing a date.
	 *
	 * @param \DateTimeImmutable $date Calendar date.
	 */
	private static function monday_for( \DateTimeImmutable $date ): string {
		return $date->modify( sprintf( '-%d days', (int) $date->format( 'N' ) - 1 ) )->format( 'Y-m-d' );
	}

	/**
	 * Shape a database row for REST output.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed> Event projection.
	 */
	private static function shape( array $row ): array {
		$cancels = self::cancels( $row, self::cancelling_types() );
		return array(
			'id'                       => $row['id'],
			'type'                     => $row['type'],
			'label'                    => $row['label'],
			'startDate'                => $row['start_date'],
			'endDate'                  => $row['end_date'],
			'notes'                    => $row['notes'] ?? null,
			'circuitOverseerName'      => null === ( $row['circuit_overseer_name'] ?? null ) ? null : (string) $row['circuit_overseer_name'],
			'serviceTalkTitle'         => null === ( $row['service_talk_title'] ?? null ) ? null : (string) $row['service_talk_title'],
			'closingSongNumber'        => null === ( $row['closing_song_number'] ?? null ) ? null : (int) $row['closing_song_number'],
			// The weekend programme of the visit, since plugin 0.1.325. An app
			// sends these keys only to a server that answers with them.
			'publicTalkTitle'          => null === ( $row['public_talk_title'] ?? null ) ? null : (string) $row['public_talk_title'],
			'concludingTalkTitle'      => null === ( $row['concluding_talk_title'] ?? null ) ? null : (string) $row['concluding_talk_title'],
			'weekendClosingSongNumber' => null === ( $row['weekend_closing_song_number'] ?? null ) ? null : (int) $row['weekend_closing_song_number'],
			'cancelsMidweek'           => $cancels['midweek'],
			'cancelsWeekend'           => $cancels['weekend'],
			'createdAt'                => $row['created_at'],
			'updatedAt'                => $row['updated_at'] ?? null,
		);
	}
}
