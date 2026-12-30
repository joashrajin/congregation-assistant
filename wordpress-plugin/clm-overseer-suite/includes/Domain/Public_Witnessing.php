<?php
/**
 * Public witnessing: locations, shifts, and the publishers who book them.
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
 * Shifts at a public witnessing location that approved publishers book
 * themselves, one place each.
 *
 * This is not Cart Witnessing under Field Service Meetings, which stays for a
 * field service group going out together: that has one group, no named people
 * and no places. A shift limited to a group that has such a meeting at the
 * same time is saved only after a question.
 *
 * Who may do what:
 * - Whoever holds clm_manage_service_schedule makes locations and shifts, sees
 *   every name, and books or removes other people.
 * - A current publisher with "Public witnessing" ticked books up to four weeks
 *   ahead and cancels until the shift starts. visible_names() alone decides
 *   which names a publisher sees; the apps show what it returns.
 *
 * A booking holds its place only while its person is still entitled to it
 * (entitled()). Losing the tick, leaving or changing group ends the bookings
 * from now on, at the save (Participants::update_row()) and again hourly.
 * Past bookings stay as they were, with the times they had, until
 * purge_retention() deletes them 12 months after the shift.
 *
 * A change that touches people's bookings asks first: it answers with a
 * question and a token and changes nothing. The same request with that token
 * goes through only while the question would still read the same, so nobody
 * confirms a number of people that has changed since.
 *
 * Contract: contracts/fixtures/mobile-public-witnessing-v1.json.
 */
final class Public_Witnessing {
	public const WEEKLY  = 'weekly';
	public const ONE_OFF = 'one_off';

	public const STATUS_SCHEDULED = 'scheduled';
	/** A one-off shift that was cancelled, or the marker for one cancelled date of a weekly shift. */
	public const STATUS_CANCELLED = 'cancelled';
	/** A weekly shift that was ended. */
	public const STATUS_ENDED = 'ended';

	/** How many days ahead publishers see and book shifts. */
	public const BOOKING_DAYS = 28;
	/** The longest range the WordPress page reads, and how far ahead a manager books for someone. */
	public const MAX_RANGE_DAYS = 90;
	/** Cancelling closer to the start than this tells the Service Overseer and Coordinator. */
	public const LATE_NOTICE_HOURS = 48;
	/** How long after its date a booking is kept. */
	public const RETENTION_MONTHS = 12;

	public const NAME_MAX    = 120;
	public const ADDRESS_MAX = 200;
	public const NOTES_MAX   = 1000;
	public const MAX_PLACES  = 20;

	/** The most dates one publisher answer holds, which the limits below keep it under. */
	public const MAX_SHIFT_DATES = 1000;

	/** The most own shifts the Overview answer holds. */
	public const MAX_OWN_SHIFTS = 120;

	private const MAX_LOCATIONS     = 100;
	private const MAX_WEEKLY_SHIFTS = 100;
	private const MAX_ONE_OFFS      = 200;
	private const MAX_ROW_VERSION   = 4294967295;

	private const CAPABILITY             = Capabilities::MANAGE_SERVICE_SCHEDULE;
	private const LOCATION_NOTES_PURPOSE = 'public_witnessing.location_notes';
	private const SHIFT_NOTES_PURPOSE    = 'public_witnessing.shift_notes';

	/** Participant columns that decide whether a booking holds its place, and the name. */
	private const PERSON_COLUMNS = 'p.first_name, p.last_name, p.active, p.leave_date, p.group_id AS person_group_id, p.is_approved_public_witnessing';

	// ------------------------------------------------------------------
	// Publishers.
	// ------------------------------------------------------------------

	/**
	 * Whether a publisher may see and book shifts now.
	 *
	 * @param string $participant_id Participant identifier.
	 * @throws \RuntimeException When the record cannot be read safely.
	 */
	public static function is_participant_approved( string $participant_id ): bool {
		$person = '' === trim( $participant_id ) ? null : self::person( $participant_id, false );
		return null !== $person && self::person_entitled( $person, Input::today(), null );
	}

	/**
	 * The shifts a publisher may book, from today for four weeks.
	 *
	 * @param string $participant_id The device's publisher.
	 * @return array{today:string,to:string,lateNoticeHours:int,shifts:list<array<string,mixed>>}
	 * @throws Domain_Error When the publisher is not approved.
	 */
	public static function publisher_bundle( string $participant_id ): array {
		$person = self::approved_person( $participant_id, false );
		$today  = Input::today();
		$to     = self::add_days( $today, self::BOOKING_DAYS );
		return array(
			'today'           => $today,
			'to'              => $to,
			'lateNoticeHours' => self::LATE_NOTICE_HOURS,
			// Someone may have booked them further ahead; they can see and cancel that.
			'shifts'          => array_slice( self::publisher_shifts( $person, $today, self::add_days( $today, self::MAX_RANGE_DAYS ) ), 0, self::MAX_SHIFT_DATES ),
		);
	}

	/**
	 * Book a place for the device's publisher. Booking a shift they already
	 * have answers with it, so a repeated request is harmless.
	 *
	 * @param string              $participant_id The device's publisher.
	 * @param string              $shift_id       Shift identifier.
	 * @param array<string,mixed> $input          {date, awayConfirmed?}.
	 * @return array{shift:array<string,mixed>|null}
	 * @throws Domain_Error When the shift cannot be booked.
	 */
	public static function book( string $participant_id, string $shift_id, array $input ): array {
		$date           = self::date( $input['date'] ?? null, 'date' );
		$away_confirmed = array_key_exists( 'awayConfirmed', $input ) && Input::boolean( $input['awayConfirmed'], 'awayConfirmed' );
		self::write_booking( Input::id( $participant_id, 'participantId' ), Input::id( $shift_id, 'shiftId' ), $date, false, $away_confirmed );
		return array( 'shift' => self::publisher_shift( $participant_id, $shift_id, $date ) );
	}

	/**
	 * Cancel the publisher's own booking, until the shift starts. Works
	 * without the approval too, and when the booking is already gone.
	 *
	 * @param string              $participant_id The device's publisher.
	 * @param string              $shift_id       Shift identifier.
	 * @param array<string,mixed> $input          {date}.
	 * @return array{shift:array<string,mixed>|null} The shift as the publisher now sees it, if they still do.
	 * @throws Domain_Error When the shift has started.
	 */
	public static function cancel( string $participant_id, string $shift_id, array $input ): array {
		$participant_id = Input::id( $participant_id, 'participantId' );
		$shift_id       = Input::id( $shift_id, 'shiftId' );
		$date           = self::date( $input['date'] ?? null, 'date' );
		Db::transaction(
			static function () use ( $participant_id, $shift_id, $date ): void {
				$shift   = self::shift_row( $shift_id, true );
				$booking = null === $shift ? null : self::booking_of( $participant_id, $shift_id, $date );
				if ( null === $shift || null === $booking ) {
					return;
				}
				if ( self::has_started( $date, (string) $booking['start_time'] ) ) {
					throw new Domain_Error( 'This shift has started, so the booking can’t be cancelled any more.', 409, 'public_witnessing_started' );
				}
				self::delete_booking( $booking, 'public_witnessing.booking.cancel' );
				if ( ! self::is_late( $date, (string) $booking['start_time'] ) ) {
					return;
				}
				$person   = self::person( $participant_id, false );
				$location = self::location_row( (string) $shift['location_id'], false );
				$event    = array(
					'participantId' => $participant_id,
					'name'          => null === $person ? '' : self::full_name( $person ),
					'place'         => (string) ( $location['name'] ?? '' ),
					'date'          => $date,
					'startTime'     => (string) $booking['start_time'],
					'endTime'       => (string) $booking['end_time'],
				);
				Db::after_commit(
					static function () use ( $event ): void {
						Notifications::record_public_witnessing_late_cancel( $event, static fn (): array => Request_Notices::overseers_who_can( self::CAPABILITY, $event['participantId'] ) );
					}
				);
			}
		);
		return array( 'shift' => self::publisher_shift( $participant_id, $shift_id, $date ) );
	}

	/**
	 * A publisher's own booked shifts that are not over, for the Overview and
	 * the reminders on their phone.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param string $today          The congregation's today.
	 * @return list<array{shiftId:string,date:string,startTime:string,endTime:string,locationName:string,locationAddress:string,away:bool}>
	 * @throws \RuntimeException When the bookings cannot be read safely.
	 */
	public static function own_shifts( string $participant_id, string $today ): array {
		$out = array();
		foreach ( self::bookings( $today, self::add_days( $today, self::MAX_RANGE_DAYS ), $participant_id ) as $booking ) {
			if ( self::has_started( (string) $booking['shift_date'], (string) $booking['end_time'] ) ) {
				continue;
			}
			$out[] = array(
				'shiftId'         => (string) $booking['shift_id'],
				'date'            => (string) $booking['shift_date'],
				'startTime'       => (string) $booking['start_time'],
				'endTime'         => (string) $booking['end_time'],
				'locationName'    => (string) $booking['location_name'],
				'locationAddress' => (string) $booking['location_address'],
				'away'            => false,
			);
		}
		if ( array() === $out ) {
			return array();
		}
		$person = self::person( $participant_id, false );
		$away   = null === $person ? array() : self::away_dates( $person, array_column( $out, 'date' ) );
		foreach ( $out as $index => $shift ) {
			$out[ $index ]['away'] = isset( $away[ $shift['date'] ] );
		}
		return array_slice( $out, 0, self::MAX_OWN_SHIFTS );
	}

	/**
	 * Everyone who has a shift today or tomorrow, for the push reminders.
	 *
	 * @param string $today    Site date.
	 * @param string $tomorrow Site date.
	 * @return list<string> Participant identifiers.
	 * @throws \RuntimeException When the bookings cannot be read safely.
	 */
	public static function people_booked_between( string $today, string $tomorrow ): array {
		$ids = array();
		foreach ( self::bookings( $today, $tomorrow ) as $booking ) {
			if ( ! self::has_started( (string) $booking['shift_date'], (string) $booking['start_time'] ) ) {
				$ids[ (string) $booking['participant_id'] ] = true;
			}
		}
		return array_map( 'strval', array_keys( $ids ) );
	}

	// ------------------------------------------------------------------
	// Managers (the WordPress page).
	// ------------------------------------------------------------------

	/**
	 * Everything the WordPress page shows for a range of dates.
	 *
	 * Dates before today list only shifts somebody was booked on, with the
	 * times they had: older dates are never made up from the shifts as they
	 * are now.
	 *
	 * @param mixed $from_input First date (Y-m-d), today when absent.
	 * @param mixed $to_input   Last date (Y-m-d), four weeks on when absent.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the range is invalid.
	 */
	public static function bundle( mixed $from_input = null, mixed $to_input = null ): array {
		return Access::with_provisioning_lock(
			static function () use ( $from_input, $to_input ): array {
				Security::require_fresh_cap( self::CAPABILITY );
				$today = Input::today();
				$from  = null === $from_input || '' === $from_input ? $today : self::date( $from_input, 'from' );
				$to    = null === $to_input || '' === $to_input ? self::add_days( $from, self::BOOKING_DAYS ) : self::date( $to_input, 'to' );
				if ( $to < $from || $to > self::add_days( $from, self::MAX_RANGE_DAYS ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
					throw new Domain_Error( sprintf( 'Choose a range of at most %d days.', self::MAX_RANGE_DAYS ), 400, 'invalid_date_range' );
				}
				$groups      = Groups::labels_and_choices();
				$locations   = self::location_rows();
				$weekly      = self::weekly_rows();
				$occurrences = self::occurrences( $from, $to, $weekly, $locations );
				$carts       = self::cart_meetings( array_merge( $weekly, array_column( $occurrences, 'shift' ) ), $today, max( $to, self::add_days( $today, self::BOOKING_DAYS ) ) );
				$away        = self::away_by_person( $occurrences );
				$dates       = array();
				foreach ( $occurrences as $occurrence ) {
					$dates[] = self::manager_date( $occurrence, $groups['labels'], $away, $carts );
				}
				return array(
					'today'        => $today,
					'from'         => $from,
					'to'           => $to,
					'lastDate'     => self::add_days( $today, self::MAX_RANGE_DAYS ),
					'maxPlaces'    => self::MAX_PLACES,
					'locations'    => array_values( array_map( array( self::class, 'shape_location' ), $locations ) ),
					'weeklyShifts' => array_map(
						static fn ( array $row ): array => self::shape_weekly( $row, $groups['labels'], $carts ),
						array_values( $weekly )
					),
					'dates'        => $dates,
					'people'       => self::people( true, $from, $to ),
					'notApproved'  => self::people( false ),
					'groups'       => $groups['choices'],
				);
			}
		);
	}

	/**
	 * Approve a publisher for public witnessing, or take the approval back.
	 * It is the tick on the publisher's record, and nothing else there
	 * changes. Taking it back ends their coming bookings and asks first.
	 *
	 * @param string              $participant_id Participant identifier.
	 * @param array<string,mixed> $input          {approved, questionToken?}.
	 * @return array<string,mixed> {saved:true} or {saved:false,question}.
	 * @throws Domain_Error When the publisher is no longer in the congregation or a field is invalid.
	 */
	public static function set_approval( string $participant_id, array $input ): array {
		$id       = Input::id( $participant_id, 'participantId' );
		$approved = Input::boolean( $input['approved'] ?? null, 'approved' );
		return self::as_manager(
			static function () use ( $id, $approved, $input ): array {
				global $wpdb;
				$person = self::person( $id, true );
				if ( null === $person ) {
					throw new Domain_Error( 'This publisher no longer exists. Reload the page.', 404, 'not_found' );
				}
				$column = 'is_approved_public_witnessing';
				if ( $approved && ! self::person_entitled( array( $column => 1 ) + $person, Input::today(), null ) ) {
					throw new Domain_Error( 'This person is no longer in the congregation. Reload the page.', 409, 'public_witnessing_left' );
				}
				if ( (int) $approved === (int) $person[ $column ] ) {
					return array( 'saved' => true );
				}
				$ending = $approved ? array() : self::upcoming_bookings( 'r.participant_id = %s', $id );
				if ( ! $approved ) {
					$count    = count( $ending );
					$line     = 0 === $count
						? 'Nothing is booked for them.'
						: sprintf( 'They are booked on %s. %s', 1 === $count ? '1 coming shift' : $count . ' coming shifts', 1 === $count ? 'The booking will end, and they will be told.' : 'Their bookings will end, and they will be told.' );
					$question = self::question( 'remove_approval', $id, array_column( $ending, 'id' ), array( $line ), $input );
					if ( null !== $question ) {
						return $question;
					}
				}
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'participants' ),
						array(
							$column      => (int) $approved,
							'updated_at' => Input::now(),
						),
						array( 'id' => $id )
					),
					'The approval could not be saved.'
				);
				Security::require_audit(
					$approved ? 'public_witnessing.approval.give' : 'public_witnessing.approval.remove',
					'participant',
					$id,
					(int) $person['group_id'],
					'success',
					array( 'removed_count' => count( $ending ) )
				);
				self::end_bookings( $ending );
				return array( 'saved' => true );
			}
		);
	}

	/**
	 * Add a location.
	 *
	 * @param array<string,mixed> $input {name, address?, notes?}.
	 * @return array{saved:true,id:string}
	 * @throws Domain_Error When a field is invalid or there are too many locations.
	 */
	public static function create_location( array $input ): array {
		$data = array(
			'name'    => Input::text( $input['name'] ?? null, self::NAME_MAX, 'Location name', true ),
			'address' => Input::text( $input['address'] ?? null, self::ADDRESS_MAX, 'Address' ),
		);
		$note = Input::textarea( $input['notes'] ?? null, self::NOTES_MAX, 'Notes' );
		$id   = Input::uuid();
		return self::as_manager(
			static function () use ( $data, $note, $id ): array {
				global $wpdb;
				if ( count( self::location_rows( true ) ) >= self::MAX_LOCATIONS ) {
					throw new Domain_Error( 'There are too many locations. Archive one you no longer use.', 409, 'too_many_locations' );
				}
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'public_witnessing_locations' ),
						$data + self::new_row( $id ) + array(
							'notes_encrypted' => self::encrypt_notes( $note, self::LOCATION_NOTES_PURPOSE, $id ),
							'active'          => 1,
							'archived_at'     => null,
						)
					),
					'The public witnessing location could not be saved.'
				);
				Security::require_audit( 'public_witnessing.location.create', 'public_witnessing_location', $id );
				return array(
					'saved' => true,
					'id'    => $id,
				);
			}
		);
	}

	/**
	 * Change, archive or restore a location. Archiving ends the bookings on
	 * its shifts from now on and asks first; restoring brings the shifts back
	 * without them.
	 *
	 * @param string              $id    Location identifier.
	 * @param array<string,mixed> $input {rowVersion, name?, address?, notes?, active?, questionToken?}.
	 * @return array<string,mixed> {saved:true} or {saved:false,question}.
	 * @throws Domain_Error When the location is gone, changed meanwhile, or a field is invalid.
	 */
	public static function update_location( string $id, array $input ): array {
		$id = Input::id( $id, 'locationId' );
		return self::as_manager(
			static function () use ( $id, $input ): array {
				global $wpdb;
				$row = self::location_row( $id, true );
				if ( null === $row ) {
					throw new Domain_Error( 'This location no longer exists. Reload the page.', 404, 'not_found' );
				}
				self::assert_row_version( $row, $input );
				$data = self::next_row( $row );
				if ( array_key_exists( 'name', $input ) ) {
					$data['name'] = Input::text( $input['name'], self::NAME_MAX, 'Location name', true );
				}
				if ( array_key_exists( 'address', $input ) ) {
					$data['address'] = Input::text( $input['address'], self::ADDRESS_MAX, 'Address' );
				}
				if ( array_key_exists( 'notes', $input ) ) {
					$data['notes_encrypted'] = self::encrypt_notes( Input::textarea( $input['notes'], self::NOTES_MAX, 'Notes' ), self::LOCATION_NOTES_PURPOSE, $id );
				}
				$was_active = 1 === (int) $row['active'];
				$active     = array_key_exists( 'active', $input ) ? Input::boolean( $input['active'], 'active' ) : $was_active;
				$ending     = array();
				if ( $was_active && ! $active ) {
					$ending   = self::upcoming_bookings( 's.location_id = %s', $id );
					$question = self::question( 'archive_location', $id, $row, array( self::ending_line( $ending, 'at this location from now on' ) ), $input );
					if ( null !== $question ) {
						return $question;
					}
					$data['active']      = 0;
					$data['archived_at'] = $data['updated_at'];
				} elseif ( ! $was_active && $active ) {
					if ( count( self::location_rows( true ) ) >= self::MAX_LOCATIONS ) {
						throw new Domain_Error( 'There are too many locations. Archive one you no longer use.', 409, 'too_many_locations' );
					}
					$data['active']      = 1;
					$data['archived_at'] = null;
				}
				Db::assert_write( $wpdb->update( Tables::name( 'public_witnessing_locations' ), $data, array( 'id' => $id ) ), 'The public witnessing location could not be saved.' );
				Security::require_audit(
					$active === $was_active ? 'public_witnessing.location.update' : ( $active ? 'public_witnessing.location.restore' : 'public_witnessing.location.archive' ),
					'public_witnessing_location',
					$id,
					null,
					'success',
					array( 'removed_count' => count( $ending ) )
				);
				self::end_bookings( $ending );
				return array( 'saved' => true );
			}
		);
	}

	/**
	 * Add a weekly or one-off shift.
	 *
	 * @param array<string,mixed> $input {locationId, recurrence, weekday|date, startTime, endTime, capacity, groupId?, notes?, questionToken?}.
	 * @return array<string,mixed> {saved:true,id} or {saved:false,question}.
	 * @throws Domain_Error When a field is invalid, the location is archived, or a one-off is in the past.
	 */
	public static function create_shift( array $input ): array {
		$location_id = Input::id( $input['locationId'] ?? null, 'locationId' );
		$recurrence  = Input::enum( is_string( $input['recurrence'] ?? null ) ? $input['recurrence'] : '', array( self::WEEKLY, self::ONE_OFF ), 'recurrence' );
		$weekly      = self::WEEKLY === $recurrence;
		$weekday     = $weekly ? self::whole_number( $input['weekday'] ?? null, 1, 7, 'Choose a weekday from Monday to Sunday.', 'invalid_weekday' ) : 0;
		$date        = $weekly ? null : self::date( $input['date'] ?? null, 'date' );
		$times       = self::times( $input['startTime'] ?? null, $input['endTime'] ?? null );
		$capacity    = self::capacity( $input['capacity'] ?? null );
		$note        = Input::textarea( $input['notes'] ?? null, self::NOTES_MAX, 'Notes' );
		$id          = Input::uuid();
		return self::as_manager(
			static function () use ( $input, $location_id, $recurrence, $weekly, $weekday, $date, $times, $capacity, $note, $id ): array {
				global $wpdb;
				$location = self::location_row( $location_id, true );
				if ( null === $location || 1 !== (int) $location['active'] ) {
					throw new Domain_Error( 'This location is archived. Restore it, or choose another.', 409, 'location_archived' );
				}
				if ( null !== $date ) {
					self::assert_upcoming( $date, $times[0] );
				}
				$group_id = self::group_id( $input['groupId'] ?? null );
				self::assert_room_for_shift( $weekly );
				$row      = array(
					'location_id'     => $location_id,
					'parent_shift_id' => null,
					'recurrence'      => $recurrence,
					'weekday'         => $weekday,
					'shift_date'      => $date,
					'start_time'      => $times[0],
					'end_time'        => $times[1],
					'capacity'        => $capacity,
					'group_id'        => $group_id,
					'status'          => self::STATUS_SCHEDULED,
				);
				$question = self::question( 'create_shift', '', $row, self::cart_lines( $row ), $input );
				if ( null !== $question ) {
					return $question;
				}
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'public_witnessing_shifts' ),
						$row + self::new_row( $id ) + array( 'notes_encrypted' => self::encrypt_notes( $note, self::SHIFT_NOTES_PURPOSE, $id ) )
					),
					'The public witnessing shift could not be saved.'
				);
				Security::require_audit( 'public_witnessing.shift.create', 'public_witnessing_shift', $id );
				return array(
					'saved' => true,
					'id'    => $id,
				);
			}
		);
	}

	/**
	 * Change a shift's times, places, group or notes, for every date from now
	 * on, or end a weekly shift.
	 *
	 * New times keep the bookings and tell the people, except someone whose
	 * other shift then overlaps: that booking ends, and the question names
	 * them. A new group ends the bookings of people outside it.
	 *
	 * @param string              $id    Shift identifier.
	 * @param array<string,mixed> $input {rowVersion, startTime?, endTime?, capacity?, groupId?, notes?, ended?, questionToken?}.
	 * @return array<string,mixed> {saved:true} or {saved:false,question}.
	 * @throws Domain_Error When the shift is gone, ended or changed meanwhile, or the change is not possible.
	 */
	public static function update_shift( string $id, array $input ): array {
		$id = Input::id( $id, 'shiftId' );
		return self::as_manager(
			static function () use ( $id, $input ): array {
				$row = self::open_shift( $id );
				self::assert_row_version( $row, $input );
				if ( array_key_exists( 'ended', $input ) && Input::boolean( $input['ended'], 'ended' ) ) {
					return self::end_shift( $row, $input );
				}
				$new                    = $row;
				$times                  = self::times( $input['startTime'] ?? $row['start_time'], $input['endTime'] ?? $row['end_time'] );
				$new['start_time']      = $times[0];
				$new['end_time']        = $times[1];
				$new['capacity']        = array_key_exists( 'capacity', $input ) ? self::capacity( $input['capacity'] ) : (int) $row['capacity'];
				$new['group_id']        = array_key_exists( 'groupId', $input ) ? self::group_id( $input['groupId'] ) : self::nullable_int( $row['group_id'] );
				$new['notes_encrypted'] = array_key_exists( 'notes', $input )
					? self::encrypt_notes( Input::textarea( $input['notes'], self::NOTES_MAX, 'Notes' ), self::SHIFT_NOTES_PURPOSE, $id )
					: $row['notes_encrypted'];
				return self::save_shift_change( $row, $new, $input );
			}
		);
	}

	/**
	 * Cancel one date of a shift, which ends its bookings and asks first, or
	 * put a cancelled date back without them.
	 *
	 * @param string              $id    Shift identifier.
	 * @param array<string,mixed> $input {date, cancelled, rowVersion, questionToken?}.
	 * @return array<string,mixed> {saved:true} or {saved:false,question}.
	 * @throws Domain_Error When the shift has no such date or it has started.
	 */
	public static function set_date_cancelled( string $id, array $input ): array {
		$id        = Input::id( $id, 'shiftId' );
		$date      = self::date( $input['date'] ?? null, 'date' );
		$cancelled = Input::boolean( $input['cancelled'] ?? null, 'cancelled' );
		return self::as_manager(
			static function () use ( $id, $date, $cancelled, $input ): array {
				$row    = self::shift_row( $id, true );
				$one_of = null !== $row && self::WEEKLY !== $row['recurrence'];
				if ( null === $row || self::STATUS_ENDED === $row['status'] ) {
					throw new Domain_Error( 'This shift no longer exists. Reload the page.', 404, 'not_found' );
				}
				self::assert_row_version( $row, $input );
				self::assert_on_date( $row, $date );
				self::assert_upcoming( $date, (string) $row['start_time'] );
				$marker = $one_of ? null : self::cancelled_marker( $id, $date );
				$now_is = $one_of ? self::STATUS_CANCELLED === $row['status'] : null !== $marker;
				if ( $now_is === $cancelled ) {
					return array( 'saved' => true );
				}
				$ending = array();
				if ( $cancelled ) {
					$ending   = self::upcoming_bookings( 'r.shift_id = %s AND r.shift_date = %s', $id, $date );
					$question = self::question( 'cancel_date', $id . '|' . $date, $row, array( self::ending_line( $ending, 'on ' . self::readable_date( $date ) ) ), $input );
					if ( null !== $question ) {
						return $question;
					}
				}
				self::write_date_status( $row, $date, $cancelled, $marker );
				Security::require_audit(
					$cancelled ? 'public_witnessing.shift.cancel_date' : 'public_witnessing.shift.restore_date',
					'public_witnessing_shift',
					$id,
					null,
					'success',
					array(
						'shiftDate'     => $date,
						'removed_count' => count( $ending ),
					)
				);
				self::end_bookings( $ending );
				return array( 'saved' => true );
			}
		);
	}

	/**
	 * Book a place for an approved publisher. Someone who is away then is
	 * refused, as in the Service Schedule.
	 *
	 * @param string              $id    Shift identifier.
	 * @param array<string,mixed> $input {date, participantId}.
	 * @return array{saved:true}
	 * @throws Domain_Error When the person cannot have the place.
	 */
	public static function assign( string $id, array $input ): array {
		$id             = Input::id( $id, 'shiftId' );
		$date           = self::date( $input['date'] ?? null, 'date' );
		$participant_id = Input::id( $input['participantId'] ?? null, 'participantId' );
		return self::as_manager(
			static function () use ( $id, $date, $participant_id ): array {
				self::write_booking( $participant_id, $id, $date, true, false );
				return array( 'saved' => true );
			}
		);
	}

	/**
	 * Take someone off a shift, until it starts.
	 *
	 * @param string              $id    Shift identifier.
	 * @param array<string,mixed> $input {date, participantId}.
	 * @return array{saved:true}
	 * @throws Domain_Error When the shift has started.
	 */
	public static function remove( string $id, array $input ): array {
		$id             = Input::id( $id, 'shiftId' );
		$date           = self::date( $input['date'] ?? null, 'date' );
		$participant_id = Input::id( $input['participantId'] ?? null, 'participantId' );
		return self::as_manager(
			static function () use ( $id, $date, $participant_id ): array {
				self::shift_row( $id, true );
				$booking = self::upcoming_bookings( 'r.shift_id = %s AND r.shift_date = %s AND r.participant_id = %s', $id, $date, $participant_id );
				if ( array() === $booking && null !== self::booking_of( $participant_id, $id, $date ) ) {
					throw new Domain_Error( 'This shift has started, so nobody can be taken off it any more.', 409, 'public_witnessing_started' );
				}
				self::end_bookings( $booking );
				return array( 'saved' => true );
			}
		);
	}

	// ------------------------------------------------------------------
	// Changes from elsewhere.
	// ------------------------------------------------------------------

	/**
	 * End the bookings from now on whose person may no longer have them: the
	 * approval is gone, they left or leave before the date, or the shift is
	 * for another group. They are told, and the places are free again.
	 *
	 * Runs in the transaction that changes a publisher, and hourly for
	 * everyone, which also catches a change made in another way.
	 *
	 * @param string|null $participant_id One publisher, or null for everyone.
	 * @return int How many bookings ended.
	 * @throws \RuntimeException When the bookings cannot be read or ended safely.
	 */
	public static function end_unentitled( ?string $participant_id = null ): int {
		$run = static function () use ( $participant_id ): int {
			$rows  = null === $participant_id
				? self::upcoming_bookings( '1 = %d', 1 )
				: self::upcoming_bookings( 'r.participant_id = %s', $participant_id );
			$ended = array_values( array_filter( $rows, static fn ( array $row ): bool => ! self::entitled( $row ) ) );
			self::end_bookings( $ended );
			return count( $ended );
		};
		return Db::in_transaction() ? $run() : Db::transaction( $run );
	}

	/**
	 * Remove every booking of a deleted participant, inside the caller's transaction.
	 *
	 * @param string $participant_id Participant identifier.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->delete( Tables::name( 'public_witnessing_reservations' ), array( 'participant_id' => $participant_id ), array( '%s' ) ),
			'The public witnessing bookings could not be removed.'
		);
	}

	/**
	 * Delete bookings 12 months after the shift, with the one-off shifts and
	 * cancelled dates of that time and weekly shifts that ended before it.
	 *
	 * @param int $limit The most rows deleted from each table in one pass.
	 * @return int How many bookings were deleted.
	 * @throws \RuntimeException When the clean-up fails.
	 */
	public static function purge_retention( int $limit = 5000 ): int {
		global $wpdb;
		$limit    = max( 1, min( 5000, $limit ) );
		$cutoff   = self::retention_cutoff( Input::today() );
		$bookings = Tables::name( 'public_witnessing_reservations' );
		$shifts   = Tables::name( 'public_witnessing_shifts' );
		$deleted  = Db::assert_write(
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE shift_date < %s ORDER BY shift_date, id LIMIT %d', $bookings, $cutoff, $limit ) ),
			'Old public witnessing bookings could not be deleted.'
		);
		Db::assert_write(
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE shift_date < %s ORDER BY shift_date, id LIMIT %d', $shifts, $cutoff, $limit ) ),
			'Old public witnessing shifts could not be deleted.'
		);
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE status = %s AND shift_date IS NULL AND updated_at < %s AND id NOT IN (SELECT shift_id FROM %i) ORDER BY id LIMIT %d',
					$shifts,
					self::STATUS_ENDED,
					$cutoff . ' 00:00:00',
					$bookings,
					$limit
				)
			),
			'Ended public witnessing shifts could not be deleted.'
		);
		return $deleted;
	}

	/**
	 * The first date whose bookings are kept.
	 *
	 * @param string $today Site date.
	 */
	private static function retention_cutoff( string $today ): string {
		return self::day( $today )->modify( '-' . self::RETENTION_MONTHS . ' months' )->format( 'Y-m-d' );
	}

	// ------------------------------------------------------------------
	// What a publisher sees.
	// ------------------------------------------------------------------

	/**
	 * Which names a publisher sees on a shift: everyone else booked on it, so
	 * that people can choose whom to go with (the user's decision, 2026-12-22).
	 * Names only. publisher_shifts() has already left out the shifts that are
	 * over, for another group, or not for this person at all.
	 *
	 * This is the only place that decides it. The apps show the names they are
	 * sent, and nothing for null, so changing the rule here changes it in every
	 * app version.
	 *
	 * @param list<array<string,mixed>> $bookings  The shift's bookings on that date.
	 * @param string                    $viewer_id The publisher looking.
	 * @return list<string>
	 */
	private static function visible_names( array $bookings, string $viewer_id ): array {
		$others = array_filter( $bookings, static fn ( array $booking ): bool => $viewer_id !== $booking['participant_id'] );
		return array_values( array_map( array( self::class, 'full_name' ), $others ) );
	}

	/**
	 * A publisher's view of the shifts between two dates, without those that
	 * are over, cancelled, for another group, or too far ahead to book unless
	 * they are booked on them.
	 *
	 * @param array<string,mixed> $person The approved publisher's row.
	 * @param string              $from   First date (Y-m-d).
	 * @param string              $to     Last date (Y-m-d).
	 * @return list<array<string,mixed>>
	 */
	private static function publisher_shifts( array $person, string $from, string $to ): array {
		$viewer_id   = (string) $person['id'];
		$last_day    = self::add_days( Input::today(), self::BOOKING_DAYS );
		$occurrences = array_values(
			array_filter(
				self::occurrences( $from, $to, self::weekly_rows(), self::location_rows() ),
				static fn ( array $occurrence ): bool => ! $occurrence['cancelled']
					&& ! self::has_started( $occurrence['date'], (string) $occurrence['shift']['end_time'] )
					&& ( $occurrence['date'] <= $last_day || in_array( $viewer_id, array_column( $occurrence['bookings'], 'participant_id' ), true ) )
					&& self::person_entitled( $person, $occurrence['date'], self::nullable_int( $occurrence['shift']['group_id'] ) )
			)
		);
		$own         = array();
		foreach ( $occurrences as $occurrence ) {
			foreach ( $occurrence['bookings'] as $booking ) {
				if ( $viewer_id === $booking['participant_id'] ) {
					$own[] = $booking;
				}
			}
		}
		$away   = self::away_dates( $person, array_column( $occurrences, 'date' ) );
		$labels = Groups::labels_and_choices()['labels'];
		$out    = array();
		foreach ( $occurrences as $occurrence ) {
			$shift    = $occurrence['shift'];
			$date     = $occurrence['date'];
			$start    = (string) $shift['start_time'];
			$end      = (string) $shift['end_time'];
			$group_id = self::nullable_int( $shift['group_id'] );
			$names    = self::visible_names( $occurrence['bookings'], $viewer_id );
			$booked   = in_array( $viewer_id, array_column( $occurrence['bookings'], 'participant_id' ), true );
			$free     = max( 0, (int) $shift['capacity'] - count( $occurrence['bookings'] ) );
			$started  = self::has_started( $date, $start );
			$overlap  = ! $booked && self::overlaps( $own, (string) $shift['id'], $date, $start, $end );
			$out[]    = array(
				'shiftId'         => (string) $shift['id'],
				'date'            => $date,
				'startTime'       => $start,
				'endTime'         => $end,
				'locationName'    => (string) $occurrence['location']['name'],
				'locationAddress' => (string) $occurrence['location']['address'],
				'locationNotes'   => self::decrypt_notes( $occurrence['location']['notes_encrypted'], self::LOCATION_NOTES_PURPOSE, (string) $occurrence['location']['id'] ),
				'shiftNotes'      => self::decrypt_notes( $shift['notes_encrypted'], self::SHIFT_NOTES_PURPOSE, (string) $shift['id'] ),
				'groupName'       => null === $group_id ? null : ( $labels[ $group_id ] ?? null ),
				'freePlaces'      => $free,
				'booked'          => $booked,
				'names'           => $names,
				'overlapsOwn'     => $overlap,
				'away'            => isset( $away[ $date ] ),
				'canBook'         => ! $booked && $free > 0 && ! $overlap && ! $started && $date <= $last_day,
				'canCancel'       => $booked && ! $started,
				'lateToCancel'    => $booked && ! $started && self::is_late( $date, $start ),
			);
		}
		return $out;
	}

	/**
	 * One shift as the publisher sees it now, or null when they no longer see it.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param string $shift_id       Shift identifier.
	 * @param string $date           Date (Y-m-d).
	 * @return array<string,mixed>|null
	 */
	private static function publisher_shift( string $participant_id, string $shift_id, string $date ): ?array {
		$person = self::person( $participant_id, false );
		if ( null === $person || ! self::person_entitled( $person, Input::today(), null ) ) {
			return null;
		}
		foreach ( self::publisher_shifts( $person, $date, $date ) as $shift ) {
			if ( $shift_id === $shift['shiftId'] ) {
				return $shift;
			}
		}
		return null;
	}

	// ------------------------------------------------------------------
	// Booking.
	// ------------------------------------------------------------------

	/**
	 * Take one place on a shift. The publisher, the shift, its location and
	 * its bookings are locked in that order, so two people never get the last
	 * place and nobody gets two shifts at the same time.
	 *
	 * @param string $participant_id Who gets the place.
	 * @param string $shift_id       Shift identifier.
	 * @param string $date           Date (Y-m-d).
	 * @param bool   $by_manager     Whether someone else books it for them.
	 * @param bool   $away_confirmed Whether the publisher was asked about their away dates and went on.
	 * @throws Domain_Error When they cannot have the place.
	 */
	private static function write_booking( string $participant_id, string $shift_id, string $date, bool $by_manager, bool $away_confirmed ): void {
		Db::transaction(
			static function () use ( $participant_id, $shift_id, $date, $by_manager, $away_confirmed ): void {
				global $wpdb;
				$person = $by_manager ? self::person( $participant_id, true ) : self::approved_person( $participant_id, true );
				if ( null === $person || ! self::person_entitled( $person, Input::today(), null ) ) {
					throw new Domain_Error( 'This person is no longer approved for public witnessing.', 409, 'public_witnessing_person_not_approved' );
				}
				$shift    = self::shift_row( $shift_id, true );
				$location = null === $shift ? null : self::location_row( (string) $shift['location_id'], true );
				if (
					null === $shift || null === $location || 1 !== (int) $location['active']
					|| self::STATUS_SCHEDULED !== $shift['status']
					|| ( self::WEEKLY === $shift['recurrence'] && null !== self::cancelled_marker( $shift_id, $date ) )
				) {
					throw new Domain_Error( 'This shift is no longer there. It may have been cancelled.', 409, 'public_witnessing_unavailable' );
				}
				self::assert_on_date( $shift, $date );
				if ( null !== self::booking_of( $participant_id, $shift_id, $date ) ) {
					return;
				}
				$start = (string) $shift['start_time'];
				$end   = (string) $shift['end_time'];
				if ( self::has_started( $date, $start ) ) {
					throw new Domain_Error( 'This shift has already started.', 409, 'public_witnessing_started' );
				}
				$days = $by_manager ? self::MAX_RANGE_DAYS : self::BOOKING_DAYS;
				if ( $date > self::add_days( Input::today(), $days ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
					throw new Domain_Error( sprintf( 'Shifts can be booked up to %d days ahead.', $days ), 409, 'public_witnessing_too_early' );
				}
				$group_id = self::nullable_int( $shift['group_id'] );
				if ( null !== $group_id && $group_id !== (int) $person['group_id'] ) {
					throw new Domain_Error( $by_manager ? 'This shift is only for another field service group.' : 'This shift is only for another field service group. Reload the shifts.', 409, 'public_witnessing_group_only' );
				}
				if ( ! self::person_entitled( $person, $date, $group_id ) ) {
					throw new Domain_Error( 'This person is no longer in the congregation on that date.', 409, 'public_witnessing_left' );
				}
				// Someone may have lost their place in a way that has not ended the booking yet.
				$booked = self::bookings( $date, $date, null, $shift_id, true );
				$held   = array_filter( $booked, array( self::class, 'entitled' ) );
				self::end_bookings( array_values( array_filter( $booked, static fn ( array $row ): bool => ! self::entitled( $row ) ) ) );
				if ( count( $held ) >= (int) $shift['capacity'] ) {
					throw new Domain_Error( 'This shift is full. Someone else took the last place.', 409, 'public_witnessing_full' );
				}
				// So may this person have, on a shift for the group they were in.
				$own = self::bookings( $date, $date, $participant_id, null, true );
				self::end_bookings( array_values( array_filter( $own, static fn ( array $row ): bool => ! self::entitled( $row ) ) ) );
				if ( self::overlaps( array_values( array_filter( $own, array( self::class, 'entitled' ) ) ), $shift_id, $date, $start, $end ) ) {
					throw new Domain_Error( $by_manager ? 'This person already has another shift at that time.' : 'You already have another shift at that time.', 409, 'public_witnessing_overlap' );
				}
				if ( ! $away_confirmed && Service_Schedule::is_away_on_date( $person, $date ) ) {
					throw $by_manager
						? new Domain_Error( 'The selected participant is recorded as away on that date.', 409, 'participant_away' )
						: new Domain_Error( 'Your away dates include this day. You can still book the shift.', 409, 'public_witnessing_away' );
				}
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'public_witnessing_reservations' ),
						array(
							'id'             => Input::uuid(),
							'shift_id'       => $shift_id,
							'shift_date'     => $date,
							'start_time'     => $start,
							'end_time'       => $end,
							'participant_id' => $participant_id,
							'assigned_by'    => $by_manager ? self::actor() : null,
							'created_at'     => Input::now(),
						)
					),
					'The public witnessing booking could not be saved.'
				);
				self::audit_booking( $by_manager ? 'public_witnessing.booking.assign' : 'public_witnessing.booking.create', $shift_id, $date, $participant_id );
				if ( $by_manager ) {
					self::queue_notices(
						'assigned',
						array(
							array(
								'participant_id' => $participant_id,
								'location_name'  => $location['name'],
								'shift_id'       => $shift_id,
								'shift_date'     => $date,
								'start_time'     => $start,
								'end_time'       => $end,
							),
						)
					);
				}
			}
		);
	}

	/**
	 * End some bookings that someone else's change ended, and tell the people.
	 *
	 * @param list<array<string,mixed>> $bookings Booking rows as bookings() reads them.
	 */
	private static function end_bookings( array $bookings ): void {
		foreach ( $bookings as $booking ) {
			self::delete_booking( $booking, 'public_witnessing.booking.remove' );
		}
		self::queue_notices( 'cancelled', $bookings );
	}

	/**
	 * Delete one booking and audit it.
	 *
	 * @param array<string,mixed> $booking Booking row.
	 * @param string              $action  Audit action.
	 */
	private static function delete_booking( array $booking, string $action ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->delete( Tables::name( 'public_witnessing_reservations' ), array( 'id' => (string) $booking['id'] ), array( '%s' ) ),
			'The public witnessing booking could not be ended.'
		);
		self::audit_booking( $action, (string) $booking['shift_id'], (string) $booking['shift_date'], (string) $booking['participant_id'] );
	}

	/**
	 * Audit a booking with its shift, date and person, by identifier only.
	 *
	 * @param string $action         Audit action.
	 * @param string $shift_id       Shift identifier.
	 * @param string $date           Date (Y-m-d).
	 * @param string $participant_id Participant identifier.
	 */
	private static function audit_booking( string $action, string $shift_id, string $date, string $participant_id ): void {
		Security::require_audit(
			$action,
			'public_witnessing_shift',
			$shift_id,
			null,
			'success',
			array(
				'shiftDate'               => $date,
				'witnessingParticipantId' => $participant_id,
			)
		);
	}

	/**
	 * Tell people about a change to their bookings once it is saved, one
	 * notice each however many dates it touched. Nobody is told about what
	 * they did themselves.
	 *
	 * @param string                    $change    assigned, changed or cancelled.
	 * @param list<array<string,mixed>> $bookings  Booking rows with location_name; for a new time, as they were.
	 * @param string|null               $new_start The new start time, for changed.
	 * @param string|null               $new_end   The new end time, for changed.
	 */
	private static function queue_notices( string $change, array $bookings, ?string $new_start = null, ?string $new_end = null ): void {
		if ( array() === $bookings ) {
			return;
		}
		$own    = self::actor_participant_id();
		$events = array();
		foreach ( $bookings as $booking ) {
			$participant_id = (string) $booking['participant_id'];
			if ( $participant_id === $own ) {
				continue;
			}
			$key = implode( '|', array( $participant_id, $booking['shift_id'], $booking['start_time'], $booking['end_time'] ) );
			if ( ! isset( $events[ $key ] ) ) {
				$events[ $key ] = array(
					'recipientId'  => $participant_id,
					'change'       => $change,
					'place'        => (string) $booking['location_name'],
					'dates'        => array(),
					'startTime'    => $new_start ?? (string) $booking['start_time'],
					'endTime'      => $new_end ?? (string) $booking['end_time'],
					'oldStartTime' => (string) $booking['start_time'],
					'oldEndTime'   => (string) $booking['end_time'],
				);
			}
			$events[ $key ]['dates'][] = (string) $booking['shift_date'];
		}
		$events = array_values( $events );
		Db::after_commit(
			static function () use ( $events ): void {
				Notifications::record_public_witnessing_changes( $events );
			}
		);
	}

	// ------------------------------------------------------------------
	// Changing a shift.
	// ------------------------------------------------------------------

	/**
	 * End a weekly shift, or cancel a one-off, with its bookings from now on.
	 *
	 * @param array<string,mixed> $row   Locked shift row.
	 * @param array<string,mixed> $input Request with the answer to the question.
	 * @return array<string,mixed>
	 */
	private static function end_shift( array $row, array $input ): array {
		global $wpdb;
		$id       = (string) $row['id'];
		$ending   = self::upcoming_bookings( 'r.shift_id = %s', $id );
		$question = self::question( 'end_shift', $id, $row, array( self::ending_line( $ending, 'on this shift from now on' ) ), $input );
		if ( null !== $question ) {
			return $question;
		}
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'public_witnessing_shifts' ),
				array( 'status' => self::WEEKLY === $row['recurrence'] ? self::STATUS_ENDED : self::STATUS_CANCELLED ) + self::next_row( $row ),
				array( 'id' => $id )
			),
			'The public witnessing shift could not be ended.'
		);
		Security::require_audit( 'public_witnessing.shift.end', 'public_witnessing_shift', $id, null, 'success', array( 'removed_count' => count( $ending ) ) );
		self::end_bookings( $ending );
		return array( 'saved' => true );
	}

	/**
	 * Save new times, places, group or notes, and what they do to bookings.
	 *
	 * @param array<string,mixed> $row   Locked shift row.
	 * @param array<string,mixed> $wanted The row as it should be.
	 * @param array<string,mixed> $input Request with the answer to the question.
	 * @return array<string,mixed>
	 * @throws Domain_Error When today's shift is under way or there are too few places.
	 */
	private static function save_shift_change( array $row, array $wanted, array $input ): array {
		global $wpdb;
		$id            = (string) $row['id'];
		$start         = (string) $wanted['start_time'];
		$end           = (string) $wanted['end_time'];
		$time_changed  = $start !== $row['start_time'] || $end !== $row['end_time'];
		$group_changed = self::nullable_int( $row['group_id'] ) !== $wanted['group_id'];
		if ( null !== $row['shift_date'] ) {
			self::assert_upcoming( (string) $row['shift_date'], (string) $row['start_time'] );
			self::assert_upcoming( (string) $row['shift_date'], $start );
		}
		$bookings = self::upcoming_bookings( 'r.shift_id = %s', $id );
		if ( $time_changed ) {
			self::assert_today_can_move( $id, $start );
		}
		$outside = $group_changed && null !== $wanted['group_id']
			? array_values( array_filter( $bookings, static fn ( array $booking ): bool => (int) $booking['person_group_id'] !== $wanted['group_id'] ) )
			: array();
		$kept    = self::without( $bookings, $outside );
		$clashes = $time_changed ? self::clashing( $kept, $id, $start, $end ) : array();
		$kept    = self::without( $kept, $clashes );
		self::assert_enough_places( (int) $wanted['capacity'], $kept );

		$lines = array();
		if ( array() !== $outside ) {
			$lines[] = sprintf( 'Not in that group: %s. Their bookings here will end, and they will be told.', self::names_of( $outside ) );
		}
		if ( array() !== $clashes ) {
			$lines[] = sprintf( 'Already on another shift at the new time: %s. Those bookings here will end, and they will be told.', self::names_of( $clashes ) );
		}
		if ( $time_changed && array() !== $kept ) {
			$lines[] = sprintf( '%s. They keep their bookings and will be told the new time.', self::booked_text( $kept, 'on this shift from now on' ) );
		}
		if ( $time_changed || $group_changed ) {
			$lines = array_merge( $lines, self::cart_lines( $wanted ) );
		}
		$question = self::question( 'change_shift', $id, array( $row['row_version'], $start, $end, $wanted['group_id'] ), $lines, $input );
		if ( null !== $question ) {
			return $question;
		}
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'public_witnessing_shifts' ),
				array_intersect_key( $wanted, array_flip( array( 'start_time', 'end_time', 'capacity', 'group_id', 'notes_encrypted' ) ) ) + self::next_row( $row ),
				array( 'id' => $id )
			),
			'The public witnessing shift could not be saved.'
		);
		Security::require_audit( 'public_witnessing.shift.update', 'public_witnessing_shift', $id, null, 'success', array( 'removed_count' => count( $outside ) + count( $clashes ) ) );
		self::end_bookings( array_merge( $outside, $clashes ) );
		if ( $time_changed ) {
			foreach ( $kept as $booking ) {
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'public_witnessing_reservations' ),
						array(
							'start_time' => $start,
							'end_time'   => $end,
						),
						array( 'id' => (string) $booking['id'] )
					),
					'A public witnessing booking could not be moved.'
				);
			}
			self::queue_notices( 'changed', $kept, $start, $end );
		}
		return array( 'saved' => true );
	}

	/**
	 * Refuse a new time while today's shift has begun, or when today's
	 * bookings would move to a time that has passed.
	 *
	 * @param string $shift_id  Shift identifier.
	 * @param string $new_start New start time.
	 * @throws Domain_Error When today's bookings stand in the way.
	 */
	private static function assert_today_can_move( string $shift_id, string $new_start ): void {
		$today = Input::today();
		foreach ( self::bookings( $today, $today, null, $shift_id, true ) as $booking ) {
			if ( self::has_started( $today, (string) $booking['start_time'] ) ) {
				throw new Domain_Error( 'Today’s shift has already started. Change the time tomorrow.', 409, 'public_witnessing_started' );
			}
			if ( self::has_started( $today, $new_start ) ) {
				throw new Domain_Error( 'Today’s shift has bookings and the new time has already passed. Cancel today’s date first, or change the time tomorrow.', 409, 'public_witnessing_started' );
			}
		}
	}

	/**
	 * Refuse fewer places than the number already booked on any date.
	 *
	 * @param int                       $capacity New number of places.
	 * @param list<array<string,mixed>> $bookings Bookings that stay.
	 * @throws Domain_Error When a date would be overbooked.
	 */
	private static function assert_enough_places( int $capacity, array $bookings ): void {
		foreach ( array_count_values( array_column( $bookings, 'shift_date' ) ) as $date => $count ) {
			if ( $count > $capacity ) {
				throw new Domain_Error(
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
					sprintf( '%d people are booked on %s, so this shift needs at least %d places. Take someone off first.', $count, self::readable_date( (string) $date ), $count ),
					409,
					'public_witnessing_places_booked'
				);
			}
		}
	}

	/**
	 * The bookings whose person has another shift that overlaps the new time.
	 * One they no longer have a right to, which has not ended yet, is no reason.
	 *
	 * @param list<array<string,mixed>> $bookings Bookings on this shift.
	 * @param string                    $shift_id This shift.
	 * @param string                    $start    New start time.
	 * @param string                    $end      New end time.
	 * @return list<array<string,mixed>>
	 */
	private static function clashing( array $bookings, string $shift_id, string $start, string $end ): array {
		if ( array() === $bookings ) {
			return array();
		}
		$dates = array_column( $bookings, 'shift_date' );
		$other = array();
		foreach ( self::bookings( (string) min( $dates ), (string) max( $dates ), null, null, true ) as $booking ) {
			if ( self::entitled( $booking ) ) {
				$other[ (string) $booking['participant_id'] ][] = $booking;
			}
		}
		return array_values(
			array_filter(
				$bookings,
				static fn ( array $booking ): bool => self::overlaps( $other[ (string) $booking['participant_id'] ] ?? array(), $shift_id, (string) $booking['shift_date'], $start, $end )
			)
		);
	}

	/**
	 * Whether any of a person's bookings is another shift that overlaps a time.
	 *
	 * @param list<array<string,mixed>> $bookings The person's bookings.
	 * @param string                    $shift_id The shift asked about, which never clashes with itself.
	 * @param string                    $date     Date (Y-m-d).
	 * @param string                    $start    Start time.
	 * @param string                    $end      End time.
	 */
	private static function overlaps( array $bookings, string $shift_id, string $date, string $start, string $end ): bool {
		foreach ( $bookings as $booking ) {
			if ( $shift_id !== $booking['shift_id'] && $date === $booking['shift_date'] && $booking['start_time'] < $end && $booking['end_time'] > $start ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Write that a date is cancelled, or no longer is. A one-off carries its
	 * own status; a date of a weekly shift has a marker row.
	 *
	 * @param array<string,mixed> $row       Locked shift row.
	 * @param string              $date      Date (Y-m-d).
	 * @param bool                $cancelled Whether it is cancelled now.
	 * @param string|null         $marker    The stored marker's id, for a weekly shift.
	 */
	private static function write_date_status( array $row, string $date, bool $cancelled, ?string $marker ): void {
		global $wpdb;
		$table = Tables::name( 'public_witnessing_shifts' );
		if ( self::WEEKLY !== $row['recurrence'] ) {
			$written = $wpdb->update( $table, array( 'status' => $cancelled ? self::STATUS_CANCELLED : self::STATUS_SCHEDULED ) + self::next_row( $row ), array( 'id' => (string) $row['id'] ) );
		} elseif ( null !== $marker ) {
			$written = $wpdb->delete( $table, array( 'id' => $marker ), array( '%s' ) );
		} else {
			$written = $wpdb->insert(
				$table,
				array(
					'location_id'     => (string) $row['location_id'],
					'parent_shift_id' => (string) $row['id'],
					'recurrence'      => self::ONE_OFF,
					'weekday'         => 0,
					'shift_date'      => $date,
					'start_time'      => (string) $row['start_time'],
					'end_time'        => (string) $row['end_time'],
					'capacity'        => (int) $row['capacity'],
					// The group stays on the shift itself, where combining groups moves it.
					'group_id'        => null,
					'status'          => self::STATUS_CANCELLED,
					'notes_encrypted' => null,
				) + self::new_row( Input::uuid() )
			);
		}
		Db::assert_write( $written, 'The public witnessing date could not be saved.' );
	}

	// ------------------------------------------------------------------
	// Asking first.
	// ------------------------------------------------------------------

	/**
	 * What to ask before a change, or null when there is nothing to ask or
	 * the request answers exactly this question.
	 *
	 * @param string              $action  What is about to happen.
	 * @param string              $subject What it happens to.
	 * @param array<mixed>        $state   What the answer depends on, such as the row.
	 * @param array               $lines   The question, a sentence or two for each thing that will happen.
	 * @param array<string,mixed> $input   Request, with questionToken when it was answered.
	 * @phpstan-param list<string> $lines
	 * @return array{saved:false,question:array{token:string,lines:list<string>}}|null
	 */
	private static function question( string $action, string $subject, array $state, array $lines, array $input ): ?array {
		if ( array() === $lines ) {
			return null;
		}
		$token  = substr( hash( 'sha256', (string) wp_json_encode( array( $action, $subject, $state, $lines ) ) ), 0, 40 );
		$answer = $input['questionToken'] ?? '';
		if ( is_string( $answer ) && hash_equals( $token, $answer ) ) {
			return null;
		}
		return array(
			'saved'    => false,
			'question' => array(
				'token' => $token,
				'lines' => $lines,
			),
		);
	}

	/**
	 * What ending some bookings means for people, also when nobody is booked.
	 *
	 * @param list<array<string,mixed>> $bookings Bookings that would end.
	 * @param string                    $where    Such as "on this shift from now on".
	 */
	private static function ending_line( array $bookings, string $where ): string {
		if ( array() === $bookings ) {
			return sprintf( 'Nobody is booked %s.', $where );
		}
		return sprintf( '%s. %s', self::booked_text( $bookings, $where ), 1 === count( $bookings ) ? 'The booking will end, and they will be told.' : 'Their bookings will end, and they will be told.' );
	}

	/**
	 * How many people are booked, and how many bookings that is.
	 *
	 * @param list<array<string,mixed>> $bookings Bookings.
	 * @param string                    $where    Such as "on this shift from now on".
	 */
	private static function booked_text( array $bookings, string $where ): string {
		$people = count( array_unique( array_column( $bookings, 'participant_id' ) ) );
		$count  = count( $bookings );
		return sprintf(
			'%s booked %s%s',
			1 === $people ? '1 person is' : $people . ' people are',
			$where,
			$count > $people ? sprintf( ' (%d bookings)', $count ) : ''
		);
	}

	/**
	 * The people behind some bookings, by name.
	 *
	 * @param list<array<string,mixed>> $bookings Bookings.
	 */
	private static function names_of( array $bookings ): string {
		$names = array();
		foreach ( $bookings as $booking ) {
			$names[ (string) $booking['participant_id'] ] = self::full_name( $booking );
		}
		return implode( ', ', $names );
	}

	/**
	 * That the shift's group already has Cart Witnessing at that time, once
	 * for each time and place.
	 *
	 * @param array<string,mixed> $shift Shift row.
	 * @return list<string>
	 */
	private static function cart_lines( array $shift ): array {
		$today = Input::today();
		$to    = null === $shift['shift_date'] ? self::add_days( $today, self::BOOKING_DAYS ) : (string) $shift['shift_date'];
		$seen  = array();
		foreach ( self::carts_for( $shift, null, self::cart_meetings( array( $shift ), $today, $to ) ) as $meeting ) {
			$seen[ $meeting['startTime'] . '|' . $meeting['locationLabel'] ] ??= $meeting;
		}
		$labels = array() === $seen ? array() : Groups::labels_and_choices()['labels'];
		return array_values(
			array_map(
				static fn ( array $meeting ): string => sprintf(
					'%s already has Cart Witnessing at %s on %s (%s), under Field Service Meetings.',
					$labels[ $meeting['groupId'] ] ?? 'This group',
					$meeting['startTime'],
					self::readable_date( $meeting['date'] ),
					$meeting['locationLabel']
				),
				$seen
			)
		);
	}

	/**
	 * The Cart Witnessing meetings of the groups some shifts are for.
	 *
	 * @param array<array-key,array<string,mixed>> $shifts Shift rows.
	 * @param string                               $from   First date (Y-m-d).
	 * @param string                               $to     Last date (Y-m-d).
	 * @return list<array{groupId:int,date:string,startTime:string,locationLabel:string}>
	 */
	private static function cart_meetings( array $shifts, string $from, string $to ): array {
		$groups = array();
		foreach ( $shifts as $shift ) {
			$group_id = self::nullable_int( $shift['group_id'] ?? null );
			if ( null !== $group_id ) {
				$groups[ $group_id ] = $group_id;
			}
		}
		return array() === $groups ? array() : Field_Service_Meetings::cart_meetings_for_groups( array_values( $groups ), $from, $to );
	}

	/**
	 * The Cart Witnessing meetings that begin during a shift.
	 *
	 * @param array<string,mixed> $shift Shift row.
	 * @param string|null         $date  One date of it, or null for all its dates.
	 * @param array               $carts Meetings to look in.
	 * @phpstan-param list<array{groupId:int,date:string,startTime:string,locationLabel:string}> $carts
	 * @return list<array{groupId:int,date:string,startTime:string,locationLabel:string}>
	 */
	private static function carts_for( array $shift, ?string $date, array $carts ): array {
		$group_id = self::nullable_int( $shift['group_id'] );
		return array_values(
			array_filter(
				$carts,
				static fn ( array $meeting ): bool => $group_id === $meeting['groupId']
					&& ( null === $date ? self::is_on_date( $shift, $meeting['date'] ) : $date === $meeting['date'] )
					&& $meeting['startTime'] >= $shift['start_time']
					&& $meeting['startTime'] < $shift['end_time']
			)
		);
	}

	// ------------------------------------------------------------------
	// Reading.
	// ------------------------------------------------------------------

	/**
	 * The dates of some shifts, with their bookings, in order.
	 *
	 * @param string                            $from      First date (Y-m-d).
	 * @param string                            $to        Last date (Y-m-d).
	 * @param array<string,array<string,mixed>> $weekly    Weekly shifts that have not ended, by id.
	 * @param array<string,array<string,mixed>> $locations Every location by id.
	 * @return list<array{shift:array<string,mixed>,location:array<string,mixed>,date:string,cancelled:bool,bookings:list<array<string,mixed>>}>
	 */
	private static function occurrences( string $from, string $to, array $weekly, array $locations ): array {
		$today     = Input::today();
		$one_offs  = array();
		$cancelled = array();
		foreach ( self::dated_rows( $from, $to ) as $row ) {
			if ( null !== $row['parent_shift_id'] ) {
				$cancelled[ $row['parent_shift_id'] . '|' . $row['shift_date'] ] = true;
			} else {
				$one_offs[ (string) $row['id'] ] = $row;
			}
		}
		$booked = array();
		foreach ( self::bookings( $from, $to ) as $booking ) {
			$booked[ $booking['shift_id'] . '|' . $booking['shift_date'] ][] = $booking;
		}
		$out = array();
		$add = static function ( array $shift, string $date ) use ( &$out, &$booked, $locations, $cancelled, $today ): void {
			$key      = $shift['id'] . '|' . $date;
			$bookings = $booked[ $key ] ?? array();
			unset( $booked[ $key ] );
			$location = $locations[ (string) $shift['location_id'] ] ?? null;
			$over     = $date < $today;
			if ( null === $location || ( array() === $bookings && ( $over || 1 !== (int) $location['active'] ) ) ) {
				return;
			}
			if ( array() !== $bookings && self::has_started( $date, (string) $bookings[0]['start_time'] ) ) {
				// What is under way or over keeps the times it had.
				$shift['start_time'] = $bookings[0]['start_time'];
				$shift['end_time']   = $bookings[0]['end_time'];
			}
			$out[] = array(
				'shift'     => $shift,
				'location'  => $location,
				'date'      => $date,
				'cancelled' => isset( $cancelled[ $key ] ) || self::STATUS_CANCELLED === $shift['status'],
				'bookings'  => $bookings,
			);
		};
		for ( $date = max( $from, $today ); $date <= $to; $date = self::add_days( $date, 1 ) ) {
			foreach ( $weekly as $shift ) {
				if ( self::is_on_date( $shift, $date ) ) {
					$add( $shift, $date );
				}
			}
		}
		foreach ( $one_offs as $shift ) {
			$add( $shift, (string) $shift['shift_date'] );
		}
		// What is left are past dates of weekly shifts, ended ones too.
		$rest = array_map( static fn ( string $key ): array => explode( '|', $key, 2 ), array_map( 'strval', array_keys( $booked ) ) );
		$more = self::shift_rows_by_id( array_values( array_unique( array_column( $rest, 0 ) ) ) );
		foreach ( $rest as [ $shift_id, $date ] ) {
			if ( isset( $more[ $shift_id ] ) ) {
				$add( $more[ $shift_id ], $date );
			}
		}
		usort(
			$out,
			static fn ( array $left, array $right ): int => array( $left['date'], $left['shift']['start_time'], $left['location']['name'], $left['shift']['id'] )
				<=> array( $right['date'], $right['shift']['start_time'], $right['location']['name'], $right['shift']['id'] )
		);
		return $out;
	}

	/**
	 * Bookings between two dates with the person, the shift's group and the
	 * location, in the order they were made. A booking from now on whose
	 * person may no longer have it is left out: it holds no place.
	 *
	 * @param string      $from           First date (Y-m-d).
	 * @param string      $to             Last date (Y-m-d).
	 * @param string|null $participant_id Only this person's.
	 * @param string|null $shift_id       Only this shift's.
	 * @param bool        $lock           Lock the rows, and leave nothing out.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function bookings( string $from, string $to, ?string $participant_id = null, ?string $shift_id = null, bool $lock = false ): array {
		$where = 'r.shift_date >= %s AND r.shift_date <= %s';
		$args  = array( $from, $to );
		if ( null !== $participant_id ) {
			$where .= ' AND r.participant_id = %s';
			$args[] = $participant_id;
		}
		if ( null !== $shift_id ) {
			$where .= ' AND r.shift_id = %s';
			$args[] = $shift_id;
		}
		$rows = self::booking_rows( $where, $args, $lock );
		return $lock ? $rows : array_values( array_filter( $rows, array( self::class, 'entitled' ) ) );
	}

	/**
	 * Locked bookings from now on: their shift has not started.
	 *
	 * @param string     $where   Fixed SQL condition on r (booking) and s (shift).
	 * @param string|int ...$args Its values.
	 * @return list<array<string,mixed>>
	 */
	private static function upcoming_bookings( string $where, string|int ...$args ): array {
		return array_values(
			array_filter(
				self::booking_rows( 'r.shift_date >= %s AND ' . $where, array( Input::today(), ...array_values( $args ) ), true ),
				static fn ( array $row ): bool => ! self::has_started( (string) $row['shift_date'], (string) $row['start_time'] )
			)
		);
	}

	/**
	 * Read booking rows with what decides whether they hold.
	 *
	 * @param string           $where Fixed SQL condition.
	 * @param list<string|int> $args  Its values.
	 * @param bool             $lock  Whether to lock the rows.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function booking_rows( string $where, array $args, bool $lock ): array {
		global $wpdb;
		$columns = self::PERSON_COLUMNS;
		$suffix  = $lock ? ' FOR UPDATE' : '';
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $columns, $where and $suffix are fixed strings of this class; every value stays a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.shift_id, r.shift_date, r.start_time, r.end_time, r.participant_id, r.assigned_by, s.group_id AS shift_group_id, l.name AS location_name, l.address AS location_address, {$columns}
				FROM %i r
				INNER JOIN %i s ON s.id = r.shift_id
				INNER JOIN %i l ON l.id = s.location_id
				INNER JOIN %i p ON p.id = r.participant_id
				WHERE {$where}
				ORDER BY r.shift_date, r.start_time, r.created_at, r.id{$suffix}",
				Tables::name( 'public_witnessing_reservations' ),
				Tables::name( 'public_witnessing_shifts' ),
				Tables::name( 'public_witnessing_locations' ),
				Tables::name( 'participants' ),
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The public witnessing bookings could not be read safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * One person's own booking, locked, or null.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param string $shift_id       Shift identifier.
	 * @param string $date           Date (Y-m-d).
	 * @return array<string,mixed>|null
	 */
	private static function booking_of( string $participant_id, string $shift_id, string $date ): ?array {
		return self::one_row( 'SELECT * FROM %i WHERE shift_id = %s AND shift_date = %s AND participant_id = %s FOR UPDATE', 'public_witnessing_reservations', $shift_id, $date, $participant_id );
	}

	/**
	 * A shift that is not a marker, or null.
	 *
	 * @param string $id   Shift identifier.
	 * @param bool   $lock Whether to lock it.
	 * @return array<string,mixed>|null
	 */
	private static function shift_row( string $id, bool $lock ): ?array {
		$sql = 'SELECT * FROM %i WHERE id = %s AND parent_shift_id IS NULL';
		return self::one_row( $lock ? $sql . ' FOR UPDATE' : $sql, 'public_witnessing_shifts', $id );
	}

	/**
	 * A locked shift that has not ended.
	 *
	 * @param string $id Shift identifier.
	 * @return array<string,mixed>
	 * @throws Domain_Error When it is gone, ended or cancelled.
	 */
	private static function open_shift( string $id ): array {
		$row = self::shift_row( $id, true );
		if ( null === $row || self::STATUS_SCHEDULED !== $row['status'] ) {
			throw new Domain_Error( 'This shift no longer exists. Reload the page.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * The marker that one date of a weekly shift is cancelled, by id.
	 *
	 * @param string $shift_id Weekly shift.
	 * @param string $date     Date (Y-m-d).
	 */
	private static function cancelled_marker( string $shift_id, string $date ): ?string {
		$row = self::one_row( 'SELECT id FROM %i WHERE parent_shift_id = %s AND shift_date = %s FOR UPDATE', 'public_witnessing_shifts', $shift_id, $date );
		return null === $row ? null : (string) $row['id'];
	}

	/**
	 * One location, or null.
	 *
	 * @param string $id   Location identifier.
	 * @param bool   $lock Whether to lock it.
	 * @return array<string,mixed>|null
	 */
	private static function location_row( string $id, bool $lock ): ?array {
		$sql = 'SELECT * FROM %i WHERE id = %s';
		return self::one_row( $lock ? $sql . ' FOR UPDATE' : $sql, 'public_witnessing_locations', $id );
	}

	/**
	 * One participant with what away dates need, or null.
	 *
	 * @param string $id   Participant identifier.
	 * @param bool   $lock Whether to lock the row.
	 * @return array<string,mixed>|null
	 */
	private static function person( string $id, bool $lock ): ?array {
		$sql = 'SELECT * FROM %i WHERE id = %s';
		return self::one_row( $lock ? $sql . ' FOR UPDATE' : $sql, 'participants', $id );
	}

	/**
	 * The publisher, when approved and current.
	 *
	 * @param string $id   Participant identifier.
	 * @param bool   $lock Whether to lock the row.
	 * @return array<string,mixed>
	 * @throws Domain_Error With 403 when they are not.
	 */
	private static function approved_person( string $id, bool $lock ): array {
		$person = self::person( Input::id( $id, 'participantId' ), $lock );
		if ( null === $person || ! self::person_entitled( $person, Input::today(), null ) ) {
			throw new Domain_Error( 'You are not approved for public witnessing. Ask the Service Overseer.', 403, 'public_witnessing_not_approved' );
		}
		return $person;
	}

	/**
	 * Read one row of one table.
	 *
	 * @param string $sql     Fixed query whose first placeholder is the table.
	 * @param string $table   Table without prefix.
	 * @param string ...$args Its values.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When it cannot be read safely.
	 */
	private static function one_row( string $sql, string $table, string ...$args ): ?array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is a fixed string of this class with one placeholder per value.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, Tables::name( $table ), ...$args ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The public witnessing records could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Read several rows of one table by id.
	 *
	 * @param string     $sql           Fixed query whose first placeholder is the table.
	 * @param string     $table         Table without prefix.
	 * @param string|int ...$args   Its values.
	 * @return array<string,array<string,mixed>>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function rows( string $sql, string $table, string|int ...$args ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is a fixed string of this class with one placeholder per value.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, Tables::name( $table ), ...$args ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The public witnessing records could not be read safely.' );
		}
		return array_column( $rows, null, 'id' );
	}

	/**
	 * Every location, or only those in use, in use first and by name.
	 *
	 * @param bool $active_only Whether to leave out archived ones.
	 * @return array<string,array<string,mixed>>
	 */
	private static function location_rows( bool $active_only = false ): array {
		return $active_only
			? self::rows( 'SELECT * FROM %i WHERE active = 1 ORDER BY name, id', 'public_witnessing_locations' )
			: self::rows( 'SELECT * FROM %i ORDER BY active DESC, name, id', 'public_witnessing_locations' );
	}

	/**
	 * Weekly shifts that have not ended.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function weekly_rows(): array {
		return self::rows( 'SELECT * FROM %i WHERE parent_shift_id IS NULL AND recurrence = %s AND status = %s ORDER BY weekday, start_time, id', 'public_witnessing_shifts', self::WEEKLY, self::STATUS_SCHEDULED );
	}

	/**
	 * One-off shifts, and markers of cancelled dates, between two dates.
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 * @return array<string,array<string,mixed>>
	 */
	private static function dated_rows( string $from, string $to ): array {
		return self::rows( 'SELECT * FROM %i WHERE shift_date >= %s AND shift_date <= %s ORDER BY shift_date, start_time, id', 'public_witnessing_shifts', $from, $to );
	}

	/**
	 * Some shifts by id, ended ones too.
	 *
	 * @param array $ids Shift identifiers.
	 * @phpstan-param list<string> $ids
	 * @return array<string,array<string,mixed>>
	 */
	private static function shift_rows_by_id( array $ids ): array {
		$out = array();
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$out += self::rows( 'SELECT * FROM %i WHERE parent_shift_id IS NULL AND id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', 'public_witnessing_shifts', ...$chunk );
		}
		return $out;
	}

	/**
	 * Refuse a shift beyond what the lists can hold.
	 *
	 * @param bool $weekly Whether it is a weekly shift.
	 * @throws Domain_Error When there are too many.
	 */
	private static function assert_room_for_shift( bool $weekly ): void {
		if ( $weekly ) {
			$count = count( self::weekly_rows() );
			$limit = self::MAX_WEEKLY_SHIFTS;
		} else {
			$count = count( self::rows( 'SELECT id FROM %i WHERE parent_shift_id IS NULL AND shift_date >= %s AND status = %s', 'public_witnessing_shifts', Input::today(), self::STATUS_SCHEDULED ) );
			$limit = self::MAX_ONE_OFFS;
		}
		if ( $count >= $limit ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'There are already %d %s shifts. End one you no longer need.', $limit, $weekly ? 'weekly' : 'one-off' ), 409, 'too_many_shifts' );
		}
	}

	/**
	 * Everyone in the congregation now who is approved and so can be booked,
	 * or everyone who is not and so can be approved, by surname.
	 *
	 * When approved publishers are listed for a date range, each entry also
	 * includes their away dates strictly inside that range and their optional
	 * leave date so the booking picker can show availability hints up front.
	 *
	 * @param bool        $approved Which of the two.
	 * @param string|null $from     First date (Y-m-d) for away-date hints, or null.
	 * @param string|null $to       Last date (Y-m-d) for away-date hints, or null.
	 * @return array<int,array<string,mixed>>
	 * @phpstan-return list<array<string,mixed>>
	 */
	private static function people( bool $approved, ?string $from = null, ?string $to = null ): array {
		$include_availability = $approved && null !== $from && null !== $to;
		$rows                 = $include_availability
			? self::rows( 'SELECT id, first_name, last_name, group_id, leave_date, away_periods, private_payload_encrypted FROM %i WHERE active = 1 AND is_approved_public_witnessing = %d AND (leave_date IS NULL OR leave_date >= %s) ORDER BY last_name, first_name, id', 'participants', 1, Input::today() )
			: self::rows( 'SELECT id, first_name, last_name, group_id FROM %i WHERE active = 1 AND is_approved_public_witnessing = %d AND (leave_date IS NULL OR leave_date >= %s) ORDER BY last_name, first_name, id', 'participants', (int) $approved, Input::today() );
		return array_values(
			array_map(
				static function ( array $row ) use ( $include_availability, $from, $to ): array {
					$entry = array(
						'participantId' => (string) $row['id'],
						'name'          => self::full_name( $row ),
						'groupId'       => (int) $row['group_id'],
					);
					if ( $include_availability ) {
						$entry['awayDates'] = self::away_dates_in_range( $row, (string) $from, (string) $to );
						$leave_date         = trim( (string) ( $row['leave_date'] ?? '' ) );
						if ( '' !== $leave_date ) {
							$entry['leaveDate'] = $leave_date;
						}
					}
					return $entry;
				},
				$rows
			)
		);
	}

	/**
	 * Sorted away dates (Y-m-d) for one participant strictly inside [$from, $to].
	 *
	 * Uses the same full-day ('both') availability rule as
	 * Service_Schedule::is_away_on_date() without exposing dates outside the
	 * requested bundle range.
	 *
	 * @param array<string,mixed> $person Participant row including availability columns.
	 * @param string              $from   First date (Y-m-d).
	 * @param string              $to     Last date (Y-m-d).
	 * @return array<int,string>
	 * @phpstan-return list<string>
	 */
	private static function away_dates_in_range( array $person, string $from, string $to ): array {
		$rules   = Participants::rules_row( $person );
		$periods = is_array( $rules['away_periods_parsed'] ?? null ) ? $rules['away_periods_parsed'] : array();
		$dates   = array();
		foreach ( $periods as $period ) {
			if ( ! is_array( $period ) ) {
				continue;
			}
			$scope = (string) ( $period['days'] ?? 'both' );
			if ( 'both' !== $scope ) {
				continue;
			}
			$start = (string) ( $period['start'] ?? '' );
			$end   = (string) ( $period['end'] ?? '' );
			if (
				1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start )
				|| 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end )
				|| $end < $start
				|| $end < $from
				|| $start > $to
			) {
				continue;
			}
			$cursor = self::day( $start < $from ? $from : $start );
			$limit  = self::day( $end > $to ? $to : $end );
			while ( $cursor <= $limit ) {
				$dates[ $cursor->format( 'Y-m-d' ) ] = true;
				$cursor                              = $cursor->modify( '+1 day' );
			}
		}
		ksort( $dates );
		return array_keys( $dates );
	}

	// ------------------------------------------------------------------
	// Shapes for the WordPress page.
	// ------------------------------------------------------------------

	/**
	 * A location for the WordPress page.
	 *
	 * @param array<string,mixed> $row Location row.
	 * @return array<string,mixed>
	 */
	private static function shape_location( array $row ): array {
		return array(
			'id'         => (string) $row['id'],
			'name'       => (string) $row['name'],
			'address'    => (string) $row['address'],
			'notes'      => self::decrypt_notes( $row['notes_encrypted'], self::LOCATION_NOTES_PURPOSE, (string) $row['id'] ),
			'active'     => 1 === (int) $row['active'],
			'rowVersion' => (int) $row['row_version'],
		);
	}

	/**
	 * A weekly shift for the WordPress page.
	 *
	 * @param array<string,mixed> $row    Shift row.
	 * @param array<int,string>   $labels Group names by id.
	 * @param array               $carts  Cart Witnessing meetings.
	 * @phpstan-param list<array{groupId:int,date:string,startTime:string,locationLabel:string}> $carts
	 * @return array<string,mixed>
	 */
	private static function shape_weekly( array $row, array $labels, array $carts ): array {
		return array(
			'weekday'     => (int) $row['weekday'],
			'cartMeeting' => self::cart_text( self::carts_for( $row, null, $carts ) ),
		) + self::shape_shift( $row, $labels );
	}

	/**
	 * What a weekly shift and one date share on the WordPress page.
	 *
	 * @param array<string,mixed> $row    Shift row.
	 * @param array<int,string>   $labels Group names by id.
	 * @return array<string,mixed>
	 */
	private static function shape_shift( array $row, array $labels ): array {
		$group_id = self::nullable_int( $row['group_id'] );
		return array(
			'id'         => (string) $row['id'],
			'locationId' => (string) $row['location_id'],
			'startTime'  => (string) $row['start_time'],
			'endTime'    => (string) $row['end_time'],
			'capacity'   => (int) $row['capacity'],
			'groupId'    => $group_id,
			'groupName'  => null === $group_id ? null : ( $labels[ $group_id ] ?? null ),
			'notes'      => self::decrypt_notes( $row['notes_encrypted'], self::SHIFT_NOTES_PURPOSE, (string) $row['id'] ),
			'rowVersion' => (int) $row['row_version'],
		);
	}

	/**
	 * One date of a shift for the WordPress page, with everyone on it.
	 *
	 * @param array                            $occurrence Date with its shift, location and bookings.
	 * @param array<int,string>                $labels     Group names by id.
	 * @param array<string,array<string,true>> $away     Away dates by participant id.
	 * @param array                            $carts      Cart Witnessing meetings.
	 * @phpstan-param array{shift:array<string,mixed>,location:array<string,mixed>,date:string,cancelled:bool,bookings:list<array<string,mixed>>} $occurrence
	 * @phpstan-param list<array{groupId:int,date:string,startTime:string,locationLabel:string}> $carts
	 * @return array<string,mixed>
	 */
	private static function manager_date( array $occurrence, array $labels, array $away, array $carts ): array {
		$shift = $occurrence['shift'];
		$date  = $occurrence['date'];
		return array(
			'date'         => $date,
			'weekly'       => self::WEEKLY === $shift['recurrence'],
			'locationName' => (string) $occurrence['location']['name'],
			'cancelled'    => $occurrence['cancelled'],
			'started'      => self::has_started( $date, (string) $shift['start_time'] ),
			'freePlaces'   => max( 0, (int) $shift['capacity'] - count( $occurrence['bookings'] ) ),
			'people'       => array_map(
				static fn ( array $booking ): array => array(
					'participantId' => (string) $booking['participant_id'],
					'name'          => self::full_name( $booking ),
					'away'          => isset( $away[ (string) $booking['participant_id'] ][ $date ] ),
				),
				$occurrence['bookings']
			),
			'cartMeeting'  => self::cart_text( self::carts_for( $shift, $date, $carts ) ),
		) + self::shape_shift( $shift, $labels );
	}

	/**
	 * The first Cart Witnessing meeting at the same time, in words.
	 *
	 * @param array $meetings Meetings.
	 * @phpstan-param list<array{groupId:int,date:string,startTime:string,locationLabel:string}> $meetings
	 */
	private static function cart_text( array $meetings ): ?string {
		return array() === $meetings ? null : sprintf( '%s, %s (%s)', self::readable_date( $meetings[0]['date'] ), $meetings[0]['startTime'], $meetings[0]['locationLabel'] );
	}

	// ------------------------------------------------------------------
	// People.
	// ------------------------------------------------------------------

	/**
	 * Whether a booking still holds its place. What has started stays as it was.
	 *
	 * @param array<string,mixed> $booking Booking row with its person and the shift's group.
	 */
	private static function entitled( array $booking ): bool {
		return self::has_started( (string) $booking['shift_date'], (string) $booking['start_time'] )
			|| self::person_entitled( array( 'group_id' => $booking['person_group_id'] ) + $booking, (string) $booking['shift_date'], self::nullable_int( $booking['shift_group_id'] ) );
	}

	/**
	 * Whether a publisher may have a shift on a date: active, approved, still
	 * in the congregation that day, and in the group the shift is for.
	 *
	 * @param array<string,mixed> $person   Participant columns.
	 * @param string              $date     Date (Y-m-d).
	 * @param int|null            $group_id The shift's group, or null for everyone.
	 */
	private static function person_entitled( array $person, string $date, ?int $group_id ): bool {
		$last_day = (string) ( $person['leave_date'] ?? '' );
		return 1 === (int) ( $person['active'] ?? 0 )
			&& 1 === (int) ( $person['is_approved_public_witnessing'] ?? 0 )
			&& ( '' === $last_day || $last_day >= $date )
			&& ( null === $group_id || (int) ( $person['group_id'] ?? 0 ) === $group_id );
	}

	/**
	 * Which of some dates a person is away on.
	 *
	 * @param array<string,mixed> $person Participant row.
	 * @param array               $dates  Dates (Y-m-d).
	 * @phpstan-param list<string> $dates
	 * @return array<string,true>
	 */
	private static function away_dates( array $person, array $dates ): array {
		$out = array();
		foreach ( array_unique( $dates ) as $date ) {
			if ( Service_Schedule::is_away_on_date( $person, $date ) ) {
				$out[ $date ] = true;
			}
		}
		return $out;
	}

	/**
	 * The away dates of everyone booked on dates that have not started.
	 *
	 * @param list<array<string,mixed>> $occurrences Dates with their bookings.
	 * @return array<string,array<string,true>> Away dates by participant id.
	 */
	private static function away_by_person( array $occurrences ): array {
		$dates = array();
		foreach ( $occurrences as $occurrence ) {
			if ( self::has_started( (string) $occurrence['date'], (string) $occurrence['shift']['start_time'] ) ) {
				continue;
			}
			foreach ( $occurrence['bookings'] as $booking ) {
				$dates[ (string) $booking['participant_id'] ][] = (string) $occurrence['date'];
			}
		}
		$out = array();
		foreach ( array_chunk( array_map( 'strval', array_keys( $dates ) ), 200 ) as $ids ) {
			$people = self::rows( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')', 'participants', ...$ids );
			foreach ( $people as $id => $person ) {
				$out[ (string) $id ] = self::away_dates( $person, $dates[ (string) $id ] );
			}
		}
		return $out;
	}

	/**
	 * A person's full name.
	 *
	 * @param array<string,mixed> $row Row with first_name and last_name.
	 */
	private static function full_name( array $row ): string {
		return trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
	}

	/** The WordPress account making the change, or null. */
	private static function actor(): ?int {
		$user_id = get_current_user_id();
		return $user_id > 0 ? $user_id : null;
	}

	/** The publisher behind the WordPress account making the change, or ''. */
	private static function actor_participant_id(): string {
		$user_id = self::actor();
		return null === $user_id ? '' : (string) ( User_Links::for_user( $user_id )['participantId'] ?? '' );
	}

	// ------------------------------------------------------------------
	// Dates, times and input.
	// ------------------------------------------------------------------

	/**
	 * Whether a time on a date has come, in site time.
	 *
	 * @param string $date Date (Y-m-d).
	 * @param string $time Time (HH:MM).
	 */
	private static function has_started( string $date, string $time ): bool {
		return $date . ' ' . $time <= current_datetime()->format( 'Y-m-d H:i' );
	}

	/**
	 * Whether a shift starts within the hours in which cancelling tells the overseers.
	 *
	 * @param string $date  Date (Y-m-d).
	 * @param string $start Start time (HH:MM).
	 */
	private static function is_late( string $date, string $start ): bool {
		$starts = new \DateTimeImmutable( $date . ' ' . $start . ':00', wp_timezone() );
		return $starts->getTimestamp() - current_datetime()->getTimestamp() < self::LATE_NOTICE_HOURS * HOUR_IN_SECONDS;
	}

	/**
	 * Refuse a date or time that has passed.
	 *
	 * @param string $date  Date (Y-m-d).
	 * @param string $start Start time (HH:MM).
	 * @throws Domain_Error When it has.
	 */
	private static function assert_upcoming( string $date, string $start ): void {
		if ( self::has_started( $date, $start ) ) {
			throw new Domain_Error( 'That date and time have already passed.', 409, 'public_witnessing_started' );
		}
	}

	/**
	 * Whether a shift takes place on a date, cancelled or not.
	 *
	 * @param array<string,mixed> $shift Shift row.
	 * @param string              $date  Date (Y-m-d).
	 */
	private static function is_on_date( array $shift, string $date ): bool {
		return self::WEEKLY === $shift['recurrence']
			? (int) self::day( $date )->format( 'N' ) === (int) $shift['weekday']
			: $date === $shift['shift_date'];
	}

	/**
	 * Refuse a date the shift does not have.
	 *
	 * @param array<string,mixed> $shift Shift row.
	 * @param string              $date  Date (Y-m-d).
	 * @throws Domain_Error When it does not.
	 */
	private static function assert_on_date( array $shift, string $date ): void {
		if ( ! self::is_on_date( $shift, $date ) ) {
			throw new Domain_Error( 'This shift is not on that date. Reload the shifts.', 409, 'public_witnessing_unavailable' );
		}
	}

	/**
	 * A date as a UTC midnight, for counting days.
	 *
	 * @param string $date Date (Y-m-d).
	 */
	private static function day( string $date ): \DateTimeImmutable {
		return new \DateTimeImmutable( $date . ' 00:00:00', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * A date some days later.
	 *
	 * @param string $date Date (Y-m-d).
	 * @param int    $days Days to add.
	 */
	private static function add_days( string $date, int $days ): string {
		return self::day( $date )->modify( '+' . $days . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * A date as people read it, such as "Sat 2 Jan 2027".
	 *
	 * @param string $date Date (Y-m-d).
	 */
	private static function readable_date( string $date ): string {
		return self::day( $date )->format( 'D j M Y' );
	}

	/**
	 * A required date.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param string $field Field name.
	 * @throws Domain_Error When it is missing or not a date.
	 */
	private static function date( mixed $value, string $field ): string {
		$date = is_string( $value ) && '' !== $value ? Input::date( $value, $field ) : null;
		if ( null === $date ) {
			throw new Domain_Error( 'Choose a date.', 400, 'invalid_date' );
		}
		return $date;
	}

	/**
	 * A start and an end time in order.
	 *
	 * @param mixed $start Untrusted start time.
	 * @param mixed $end   Untrusted end time.
	 * @return array{0:string,1:string}
	 * @throws Domain_Error When a time is invalid or the end is not after the start.
	 */
	private static function times( mixed $start, mixed $end ): array {
		foreach ( array( $start, $end ) as $time ) {
			if ( ! is_string( $time ) || 1 !== preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time ) ) {
				throw new Domain_Error( 'Enter the start and end times, for example 09:30.', 400, 'invalid_time' );
			}
		}
		if ( $end <= $start ) {
			throw new Domain_Error( 'The end time must be after the start time.', 400, 'invalid_time_range' );
		}
		return array( $start, $end );
	}

	/**
	 * The number of places.
	 *
	 * @param mixed $value Untrusted value.
	 */
	private static function capacity( mixed $value ): int {
		return self::whole_number( $value, 1, self::MAX_PLACES, sprintf( 'Enter how many places there are, from 1 to %d.', self::MAX_PLACES ), 'invalid_capacity' );
	}

	/**
	 * A whole number, as a number and nothing else.
	 *
	 * @param mixed  $value   Untrusted value.
	 * @param int    $min     Lowest value.
	 * @param int    $max     Highest value.
	 * @param string $message What to say otherwise.
	 * @param string $code    Error code.
	 * @throws Domain_Error When it is not one, or out of range.
	 */
	private static function whole_number( mixed $value, int $min, int $max, string $message, string $code ): int {
		if ( ! is_int( $value ) || $value < $min || $value > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $message, 400, $code );
		}
		return $value;
	}

	/**
	 * The active group a shift is for, or null for everyone.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When it is not an active group.
	 */
	private static function group_id( mixed $value ): ?int {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_int( $value ) || $value < 1 || array() === Groups::active_labels( array( $value ) ) ) {
			throw new Domain_Error( 'Choose one of the field service groups, or everyone.', 400, 'invalid_group' );
		}
		return $value;
	}

	/**
	 * A stored optional number.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function nullable_int( mixed $value ): ?int {
		return null === $value || (int) $value < 1 ? null : (int) $value;
	}

	/**
	 * Some bookings without others.
	 *
	 * @param list<array<string,mixed>> $bookings Bookings.
	 * @param list<array<string,mixed>> $others   Bookings to leave out.
	 * @return list<array<string,mixed>>
	 */
	private static function without( array $bookings, array $others ): array {
		$ids = array_column( $others, 'id' );
		return array_values( array_filter( $bookings, static fn ( array $booking ): bool => ! in_array( $booking['id'], $ids, true ) ) );
	}

	// ------------------------------------------------------------------
	// Writing.
	// ------------------------------------------------------------------

	/**
	 * Run a manager's change under the access lock, with the permission read
	 * again, in one transaction.
	 *
	 * @template T
	 * @param callable(): T $change The change.
	 * @return T
	 */
	private static function as_manager( callable $change ): mixed {
		return Access::with_provisioning_lock(
			static function () use ( $change ): mixed {
				Security::require_fresh_cap( self::CAPABILITY );
				return Db::transaction( $change );
			}
		);
	}

	/**
	 * What every new location and shift row has.
	 *
	 * @param string $id Row identifier.
	 * @return array<string,mixed>
	 */
	private static function new_row( string $id ): array {
		$now = Input::now();
		return array(
			'id'          => $id,
			'row_version' => 1,
			'created_by'  => self::actor(),
			'updated_by'  => self::actor(),
			'created_at'  => $now,
			'updated_at'  => $now,
		);
	}

	/**
	 * What every change to a location or shift row writes.
	 *
	 * @param array<string,mixed> $row Stored row.
	 * @return array{row_version:int,updated_by:int|null,updated_at:string}
	 */
	private static function next_row( array $row ): array {
		return array(
			'row_version' => (int) $row['row_version'] + 1,
			'updated_by'  => self::actor(),
			'updated_at'  => Input::now(),
		);
	}

	/**
	 * Require the row version the page read.
	 *
	 * @param array<string,mixed> $row   Stored row.
	 * @param array<string,mixed> $input Request.
	 * @throws Domain_Error When someone else changed the row since.
	 */
	private static function assert_row_version( array $row, array $input ): void {
		if ( Input::integer( $input['rowVersion'] ?? null, 1, self::MAX_ROW_VERSION, 'rowVersion' ) !== (int) $row['row_version'] ) {
			throw new Domain_Error( 'Someone else changed this. Reload the page and try again.', 409, 'stale_row' );
		}
	}

	/**
	 * Encrypt notes for their own row.
	 *
	 * @param string $notes   Notes, '' for none.
	 * @param string $purpose Encryption purpose.
	 * @param string $id      Row identifier.
	 */
	private static function encrypt_notes( string $notes, string $purpose, string $id ): ?string {
		return '' === $notes ? null : Security::encrypt_json( array( 'notes' => $notes ), $purpose, $id, null );
	}

	/**
	 * Read notes, or null when there are none or they cannot be read.
	 *
	 * @param mixed  $envelope Stored value.
	 * @param string $purpose  Encryption purpose.
	 * @param string $id       Row identifier.
	 */
	private static function decrypt_notes( mixed $envelope, string $purpose, string $id ): ?string {
		if ( ! is_string( $envelope ) || '' === $envelope ) {
			return null;
		}
		try {
			$notes = Security::decrypt_json( $envelope, $purpose, $id, null )['notes'] ?? null;
			return is_string( $notes ) && '' !== $notes ? $notes : null;
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'public_witnessing', 'notes_unreadable' );
			return null;
		}
	}
}
