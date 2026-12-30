<?php
/**
 * Attendance and partakers at the Memorial, one record a year.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Memorial's counts, kept apart from the midweek and weekend meetings.
 *
 * They have a table and routes of their own (since schema 1.0.85), so they are
 * never part of a month's meetings, the averages, the S-88 or the graphs, and an
 * app from before this never meets a third kind of meeting. The date is the
 * Memorial's in the congregation events where there is one; otherwise it is
 * chosen with the counts.
 *
 * Access is Meeting_Attendance's: Congregation Records administrators and active
 * elders for every year, a hall attendant or sound operator only this and last
 * week's Memorial, without earlier years. Only the Coordinator and the Secretary
 * enter the number of partakers (since plugin 0.1.323): the others of that
 * access read it, an attendant is never told it. The audit log never holds a
 * figure.
 */
final class Memorial_Attendance {
	/** Earlier Memorials shown beside the one being entered. */
	private const PREVIOUS = 10;

	private const MAX_ATTENDANCE = 9999;

	/** The counts: answer key => stored count and who entered it. */
	private const COUNTS = array(
		'inPersonAttendance' => array( 'in_person_attendance', 'in_person_participant_id' ),
		'onlineAttendance'   => array( 'online_attendance', 'online_participant_id' ),
		'partakers'          => array( 'partakers', 'partakers_participant_id' ),
	);

	/**
	 * Whether this account enters the number of partakers: whoever runs the
	 * Notice Board, the Coordinator and the Secretary.
	 *
	 * @param \WP_User $user WordPress account to check.
	 */
	public static function may_write_partakers( \WP_User $user ): bool {
		return Announcements::can_send( $user );
	}

	/**
	 * One year's Memorial and, except for an attendant, the ones before it.
	 *
	 * `canWritePartakers` tells an app whether to offer the number of partakers;
	 * an attendant's answer has no `partakers` at all.
	 *
	 * @param int|null $year_input          Calendar year; this one when null.
	 * @param bool     $may_write_partakers See may_write_partakers().
	 * @return array<string,mixed>
	 * @throws Domain_Error When an attendant asks for a Memorial outside their days.
	 */
	public static function get( ?int $year_input, bool $may_write_partakers ): array {
		$caller = Meeting_Attendance::caller();
		$year   = null === $year_input ? (int) substr( Input::today(), 0, 4 ) : Input::integer( $year_input, 2000, 2200, 'year' );
		$row    = self::row( $year );
		$date   = self::event_date( $year );
		$answer = array(
			'today'         => Input::today(),
			'year'          => $year,
			'date'          => $date ?? ( null === $row ? null : (string) $row['memorial_date'] ),
			'dateFromEvent' => null !== $date,
		) + self::figures( $row ) + array( 'canWritePartakers' => $may_write_partakers && ! $caller['attendant'] );
		if ( ! $caller['attendant'] ) {
			return $answer + array( 'previous' => self::previous( $year ) );
		}
		self::require_entry_day( $answer['date'] );
		unset( $answer['partakers'] );
		foreach ( self::COUNTS as $key => list( , $participant_column ) ) {
			if ( 'partakers' === $key ) {
				continue;
			}
			$entered_by                       = $row[ $participant_column ] ?? null;
			$answer[ self::lock_key( $key ) ] = null !== $answer[ $key ] && $caller['participantId'] !== $entered_by;
		}
		return $answer + array( 'previous' => array() );
	}

	/**
	 * Save one year's counts, or remove them when all are empty.
	 *
	 * `expected` holds the values the person saw: a value they left alone keeps
	 * what somebody else saved in the meantime, and one that both changed is
	 * refused, as Meeting_Attendance::save() does. `partakers` may be left out,
	 * and is then left alone.
	 *
	 * @param array<string,mixed> $input               Exact year, date, counts and expected values.
	 * @param bool                $may_write_partakers See may_write_partakers().
	 * @param bool                $mobile              Whether a signed phone, not a browser session, is saving.
	 * @return array<string,mixed> The year as get() answers it.
	 * @throws Domain_Error When a value is invalid, locked for this person, or changed meanwhile.
	 */
	public static function save( array $input, bool $may_write_partakers, bool $mobile = false ): array {
		$caller = Meeting_Attendance::caller();
		if ( ! $mobile ) {
			Security::require_browser_session();
		}
		$keys = array_merge( array( 'date' ), array_keys( self::COUNTS ) );
		Input::assert_exact_keys( $input, array_merge( array( 'year', 'expected' ), $keys ), 'Memorial attendance' );
		$year = Input::integer( $input['year'] ?? 0, 2000, 2200, 'year' );
		if ( ! is_array( $input['expected'] ?? null ) || array() !== array_diff( $keys, array_keys( $input ), array( 'date', 'partakers' ) ) ) {
			throw new Domain_Error( 'Every count is needed, with the counts that were shown.', 400, 'attendance_incomplete' );
		}
		Input::assert_exact_keys( $input['expected'], $keys, 'expected' );
		$wanted   = self::state( $input, $year );
		$expected = self::state( $input['expected'], null );
		if ( ! array_key_exists( 'partakers', $input ) ) {
			$wanted['partakers'] = $expected['partakers'];
		}
		// Before the stored number is looked at, so the answer never says whether a guess was right.
		if ( $wanted['partakers'] !== $expected['partakers'] && ( ! $may_write_partakers || $caller['attendant'] ) ) {
			throw new Domain_Error( 'Only the Coordinator or Secretary can enter the number of partakers.', 403, 'memorial_partakers_forbidden' );
		}
		$entered_by = $caller['participantId'] ?? ( null === $caller['deviceId'] ? Meeting_Attendance::linked_participant_id( get_current_user_id() ) : null );
		Db::transaction(
			static function () use ( $year, $wanted, $expected, $caller, $entered_by ): void {
				self::write( $year, $wanted, $expected, $caller['attendant'], $entered_by );
			}
		);
		$metadata = array();
		if ( null !== $caller['deviceId'] ) {
			$metadata['deviceId'] = $caller['deviceId'];
		}
		if ( $caller['attendant'] ) {
			$metadata['source'] = 'attendant';
		}
		Security::require_audit( 'memorial_attendance.save', 'memorial_attendance', (string) $year, null, 'success', $metadata );
		return self::get( $year, $may_write_partakers );
	}

	/**
	 * What the month answer of the apps says about the Memorial: the year to
	 * open, and its date. Null in every month but the Memorial's own, and there
	 * too until the Monday of its week (since plugin 0.1.327), so the apps offer
	 * it only when it is due and later for a correction. Null as well when no
	 * date is known, or when this person may not enter it now.
	 *
	 * @param int  $month     Calendar month.
	 * @param int  $year      Calendar year.
	 * @param bool $attendant Whether only an attendant's rights apply.
	 * @return array{year:int,date:string}|null
	 */
	public static function for_month( int $month, int $year, bool $attendant ): ?array {
		$date = self::event_date( $year );
		if ( null === $date ) {
			$row  = self::row( $year );
			$date = null === $row ? null : (string) $row['memorial_date'];
		}
		if ( null === $date || sprintf( '%04d-%02d', $year, $month ) !== substr( $date, 0, 7 ) ) {
			return null;
		}
		$day    = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );
		$monday = $day->modify( sprintf( '-%d days', (int) $day->format( 'N' ) - 1 ) )->format( 'Y-m-d' );
		if ( Input::today() < $monday || ( $attendant && ! self::in_entry_window( $date ) ) ) {
			return null;
		}
		return array(
			'year' => $year,
			'date' => $date,
		);
	}

	/**
	 * Forget a publisher as the one who entered counts; the counts stay.
	 *
	 * @param string $participant_id Publisher identifier.
	 */
	public static function release_counts( string $participant_id ): void {
		global $wpdb;
		foreach ( self::COUNTS as list( , $participant_column ) ) {
			Db::assert_write(
				$wpdb->update(
					Tables::name( 'memorial_attendance' ),
					array( $participant_column => null ),
					array( $participant_column => $participant_id )
				),
				'The publisher could not be removed from the Memorial attendance they entered.'
			);
		}
	}

	/**
	 * How many Memorial counts a publisher entered, and for which dates.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @return array{count:int,first:string|null,last:string|null}
	 * @throws \RuntimeException When stored attendance cannot be read safely.
	 */
	public static function counts_entered_by( string $participant_id ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT memorial_date, in_person_participant_id, online_participant_id, partakers_participant_id
				 FROM %i WHERE in_person_participant_id = %s OR online_participant_id = %s OR partakers_participant_id = %s ORDER BY memorial_date LIMIT 201',
				Tables::name( 'memorial_attendance' ),
				$participant_id,
				$participant_id,
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Memorial attendance could not be read safely.' );
		}
		$count = 0;
		$dates = array();
		foreach ( $rows as $row ) {
			$dates[] = (string) $row['memorial_date'];
			foreach ( self::COUNTS as list( , $participant_column ) ) {
				$count += $participant_id === $row[ $participant_column ] ? 1 : 0;
			}
		}
		return array(
			'count' => $count,
			'first' => $dates[0] ?? null,
			'last'  => array() === $dates ? null : $dates[ count( $dates ) - 1 ],
		);
	}

	/**
	 * Lock the year's row, settle what it becomes, and write it.
	 *
	 * The row is made first when there is none, so two people saving the same
	 * Memorial wait for each other: the second then sees the first's counts.
	 *
	 * @param int                 $year       Calendar year.
	 * @param array<string,mixed> $wanted     What the person saves.
	 * @param array<string,mixed> $expected   What the person saw.
	 * @param bool                $attendant  Whether only an attendant's rights apply.
	 * @param string|null         $entered_by The publisher saving, when known.
	 * @throws Domain_Error When a value is invalid, locked for this person, or changed meanwhile.
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	private static function write( int $year, array $wanted, array $expected, bool $attendant, ?string $entered_by ): void {
		global $wpdb;
		$table      = Tables::name( 'memorial_attendance' );
		$now        = Input::now();
		$event_date = self::event_date( $year );
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (id, memorial_year, memorial_date, created_at, updated_at) VALUES (%s, %d, %s, %s, %s) ON DUPLICATE KEY UPDATE id = id',
					$table,
					Input::uuid(),
					$year,
					$event_date ?? $wanted['date'] ?? sprintf( '%04d-01-01', $year ),
					$now,
					$now
				)
			)
		);
		$row = self::row( $year, true );
		if ( null === $row ) {
			throw new \RuntimeException( 'Memorial attendance could not be read safely.' );
		}
		$stored = self::figures( $row );
		unset( $stored['attendance'] );
		$empty = null === $stored['inPersonAttendance'] && null === $stored['onlineAttendance'] && null === $stored['partakers'];
		// The date of an event is not the person's to change, and a row made just now has none yet.
		$stored['date'] = $event_date ?? ( $empty ? null : (string) $row['memorial_date'] );
		if ( null !== $event_date ) {
			$wanted['date']   = $event_date;
			$expected['date'] = $event_date;
		}
		if ( $attendant ) {
			// First, so a refusal says nothing of the counts of another year.
			self::require_entry_day( $stored['date'] );
		}
		$settled = $stored;
		foreach ( array_keys( $stored ) as $key ) {
			if ( $wanted[ $key ] === $expected[ $key ] || $wanted[ $key ] === $stored[ $key ] ) {
				continue;
			}
			if ( $stored[ $key ] !== $expected[ $key ] ) {
				throw new Domain_Error( 'Someone else changed the Memorial attendance in the meantime. Refresh to see what is saved now.', 409, 'attendance_changed' );
			}
			$settled[ $key ] = $wanted[ $key ];
		}
		if ( $attendant ) {
			self::require_attendant_may_write( $row, $stored, $settled, (string) $entered_by );
		}
		if ( null === $settled['inPersonAttendance'] && null === $settled['onlineAttendance'] && null === $settled['partakers'] ) {
			Db::assert_write( $wpdb->delete( $table, array( 'id' => $row['id'] ), array( '%s' ) ) );
			return;
		}
		self::require_possible( $settled, $attendant );
		$values = array(
			'memorial_date' => $settled['date'],
			'recorded_by'   => get_current_user_id() > 0 ? get_current_user_id() : null,
			'updated_at'    => $now,
		);
		foreach ( self::COUNTS as $key => list( $column, $participant_column ) ) {
			$values[ $column ] = $settled[ $key ];
			// Who entered a count changes only with the count itself.
			$values[ $participant_column ] = null === $settled[ $key ] ? null : ( $settled[ $key ] === $stored[ $key ] ? $row[ $participant_column ] : $entered_by );
		}
		Db::assert_write( $wpdb->update( $table, $values, array( 'id' => $row['id'] ) ) );
	}

	/**
	 * Refuse figures no Memorial can have.
	 *
	 * @param array<string,mixed> $settled   What would be stored.
	 * @param bool                $attendant Whether only an attendant's rights apply.
	 * @throws Domain_Error When there is no date, it is still to come, or the counts cannot be right.
	 */
	private static function require_possible( array $settled, bool $attendant ): void {
		if ( null === $settled['date'] ) {
			throw new Domain_Error( 'Choose the date of the Memorial.', 400, 'memorial_date_required' );
		}
		if ( $settled['date'] > Input::today() ) {
			throw new Domain_Error( 'Counts can be entered from the day of the Memorial.', 400, 'memorial_not_held_yet' );
		}
		$total = (int) $settled['inPersonAttendance'] + (int) $settled['onlineAttendance'];
		if ( $total > self::MAX_ATTENDANCE ) {
			throw new Domain_Error( 'In person and online together cannot be more than 9999.', 400, 'attendance_total_too_high' );
		}
		if ( (int) $settled['partakers'] > $total ) {
			if ( $attendant ) {
				// An attendant is not told that there is a number of partakers, or which.
				throw new Domain_Error( 'The attendance cannot be this low with what is already saved for this Memorial. Ask the Coordinator or Secretary to check it.', 400, 'memorial_attendance_too_low' );
			}
			throw new Domain_Error( 'There cannot be more partakers than people who attended.', 400, 'memorial_partakers_too_many' );
		}
	}

	/**
	 * Refuse an attendant's change to a count that came from somebody else.
	 *
	 * @param array<string,mixed> $row        Locked row.
	 * @param array<string,mixed> $stored     Its values.
	 * @param array<string,mixed> $settled    What they would become.
	 * @param string              $entered_by The attendant.
	 * @throws Domain_Error When the change is not the attendant's to make.
	 */
	private static function require_attendant_may_write( array $row, array $stored, array $settled, string $entered_by ): void {
		$locked = $settled['date'] !== $stored['date'];
		foreach ( self::COUNTS as $key => list( , $participant_column ) ) {
			$locked = $locked || ( $settled[ $key ] !== $stored[ $key ] && null !== $stored[ $key ] && $entered_by !== $row[ $participant_column ] );
		}
		if ( $locked ) {
			throw new Domain_Error( 'Only the person who entered it, an elder, the Secretary or the Coordinator can change this count.', 403, 'attendance_locked' );
		}
	}

	/**
	 * Refuse an attendant a Memorial that is not this week's or last week's.
	 *
	 * @param string|null $date Memorial date, when known.
	 * @throws Domain_Error When it is outside their days.
	 */
	private static function require_entry_day( ?string $date ): void {
		if ( ! self::in_entry_window( $date ) ) {
			throw new Domain_Error( 'You can enter counts for this week and last week, from the day of the meeting.', 403, 'attendance_outside_days' );
		}
	}

	/**
	 * Whether a date is one an attendant may enter counts for now.
	 *
	 * @param string|null $date Memorial date, when known.
	 */
	private static function in_entry_window( ?string $date ): bool {
		$window = Meeting_Attendance::entry_window();
		return null !== $date && $date >= $window['from'] && $date <= $window['to'];
	}

	/**
	 * Read the date and counts from a request, in one shape.
	 *
	 * @param array<string,mixed> $item Request values.
	 * @param int|null            $year Year the date must fall in; null for the values that were shown.
	 * @return array{inPersonAttendance:int|null,onlineAttendance:int|null,partakers:int|null,date:string|null}
	 * @throws Domain_Error When a value is invalid.
	 */
	private static function state( array $item, ?int $year ): array {
		$state = array();
		foreach ( array_keys( self::COUNTS ) as $key ) {
			$state[ $key ] = null === ( $item[ $key ] ?? null ) || '' === $item[ $key ] ? null : Input::integer( $item[ $key ], 0, self::MAX_ATTENDANCE, $key );
		}
		$state['date'] = null === ( $item['date'] ?? null ) || '' === $item['date'] ? null : Input::date( $item['date'], 'date' );
		if ( null !== $year && null !== $state['date'] && (int) substr( $state['date'], 0, 4 ) !== $year ) {
			throw new Domain_Error( 'Choose a date in the selected year.', 400, 'memorial_date_outside_year' );
		}
		return $state;
	}

	/**
	 * A stored row's counts and their total, all null without one.
	 *
	 * @param array<string,mixed>|null $row Stored row.
	 * @return array{inPersonAttendance:int|null,onlineAttendance:int|null,attendance:int|null,partakers:int|null}
	 */
	private static function figures( ?array $row ): array {
		$count     = static fn( string $column ): ?int => null === ( $row[ $column ] ?? null ) ? null : (int) $row[ $column ];
		$in_person = $count( 'in_person_attendance' );
		$online    = $count( 'online_attendance' );
		return array(
			'inPersonAttendance' => $in_person,
			'onlineAttendance'   => $online,
			'attendance'         => null === $in_person && null === $online ? null : (int) $in_person + (int) $online,
			'partakers'          => $count( 'partakers' ),
		);
	}

	/**
	 * The latest recorded Memorials before a year, newest first.
	 *
	 * @param int $year Calendar year.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When stored attendance cannot be read safely.
	 */
	private static function previous( int $year ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT memorial_year, memorial_date, in_person_attendance, online_attendance, partakers FROM %i WHERE memorial_year < %d ORDER BY memorial_year DESC LIMIT %d',
				Tables::name( 'memorial_attendance' ),
				$year,
				self::PREVIOUS
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Memorial attendance could not be read safely.' );
		}
		return array_map(
			static fn( array $row ): array => array(
				'year' => (int) $row['memorial_year'],
				'date' => (string) $row['memorial_date'],
			) + self::figures( $row ),
			array_values( $rows )
		);
	}

	/**
	 * One year's stored row, or null.
	 *
	 * @param int  $year Calendar year.
	 * @param bool $lock Whether to lock it for a save.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When stored attendance cannot be read safely.
	 */
	private static function row( int $year, bool $lock = false ): ?array {
		global $wpdb;
		Db::clear_error();
		$table = Tables::name( 'memorial_attendance' );
		$row   = $lock
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE memorial_year = %d FOR UPDATE', $table, $year ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE memorial_year = %d', $table, $year ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Memorial attendance could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The Memorial's date in the congregation events; the first when a year has
	 * more than one, null when it has none.
	 *
	 * @param int $year Calendar year.
	 * @throws \RuntimeException When events cannot be read safely.
	 */
	private static function event_date( int $year ): ?string {
		global $wpdb;
		Db::clear_error();
		$date = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MIN(start_date) FROM %i WHERE type = %s AND start_date BETWEEN %s AND %s',
				Tables::name( 'congregation_events' ),
				'memorial',
				sprintf( '%04d-01-01', $year ),
				sprintf( '%04d-12-31', $year )
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Congregation events could not be read safely.' );
		}
		return null === $date ? null : (string) $date;
	}

	/**
	 * The answer key that says whether a count is locked for an attendant.
	 *
	 * @param string $key Answer key of a count.
	 */
	private static function lock_key( string $key ): string {
		return str_replace( 'Attendance', '', $key ) . 'Locked';
	}
}
