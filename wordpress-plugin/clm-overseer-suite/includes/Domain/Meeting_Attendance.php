<?php
/**
 * Meeting attendance and the Congregation Meeting Attendance Record (S-88).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One headcount per midweek and weekend meeting, keyed by Monday-start week.
 *
 * Meeting dates come from the congregation profile and the same operational
 * week state the schedule uses, so a circuit-visit week records its moved
 * midweek date and a week with a cancelling event (for example a convention)
 * is skipped automatically. A recorded headcount always wins over an
 * automatic skip, and any meeting can be skipped by hand with a reason.
 * Access follows Congregation Records (roster and field-service management in
 * every active group: Secretary, Coordinator) or, from a connected device, any
 * active elder.
 *
 * Since plugin 0.1.307 a count can be split: people in person and people
 * online, whose sum is always the stored total that the S-88 and the averages
 * read. From a connected device a current publisher approved as hall attendant
 * or sound operator may also enter counts, but only this week's and last
 * week's, from the day of the meeting, and only in an empty box or over a
 * count from the same publisher (see require_attendant_may_write()).
 */
final class Meeting_Attendance {
	public const KINDS = array( 'midweek', 'weekend' );

	/**
	 * Months of meetings recent() covers, up to the congregation's today.
	 *
	 * About 56 weeks, so at most about 112 meetings: well inside the 200 rows
	 * meetings_between() reads at once.
	 */
	public const RECENT_MONTHS = 12;

	private const MAX_ATTENDANCE = 9999;

	/** How long after its latest headcount a kind of meeting still counts as kept here, in months. */
	private const KEPT_MONTHS = 6;

	/**
	 * A meeting asks for an online count when anyone was counted online on it or
	 * in this many days before it, so a congregation without anyone online is
	 * never told that a count is missing.
	 */
	private const ONLINE_RECENT_DAYS = 56;

	/** The two counts of one meeting: answer key => stored count and who entered it. */
	private const COUNTS = array(
		'inPerson' => array( 'in_person_attendance', 'in_person_participant_id' ),
		'online'   => array( 'online_attendance', 'online_participant_id' ),
	);

	/** The same two in summary()'s answer: its key => the count's key on a meeting. */
	private const SPLIT_COUNTS = array(
		'inPerson' => 'inPersonAttendance',
		'online'   => 'onlineAttendance',
	);

	/**
	 * Device ID verified by Mobile for the current request, if any.
	 *
	 * @var string|null
	 */
	private static ?string $authorized_device_id = null;

	/**
	 * The publisher behind that device, if known.
	 *
	 * @var string|null
	 */
	private static ?string $authorized_participant_id = null;

	/**
	 * Whether that publisher only has an attendant's rights (see the class note).
	 *
	 * @var bool
	 */
	private static bool $authorized_as_attendant = false;

	/**
	 * Run an attendance read or write on behalf of a signed device that Mobile
	 * has already verified: an active elder's, or an approved attendant's.
	 *
	 * @template T
	 * @param string        $device_id      Signed mobile device ID.
	 * @param callable(): T $operation      Callback performing the read or save.
	 * @param string|null   $participant_id The publisher behind the device, when known.
	 * @param bool          $attendant      Whether only an attendant's rights apply.
	 * @return T
	 * @throws \InvalidArgumentException When the device ID, or an attendant's publisher ID, is empty.
	 */
	public static function as_mobile_device( string $device_id, callable $operation, ?string $participant_id = null, bool $attendant = false ): mixed {
		if ( '' === $device_id ) {
			throw new \InvalidArgumentException( 'A mobile device ID is required.' );
		}
		if ( $attendant && ( null === $participant_id || '' === $participant_id ) ) {
			throw new \InvalidArgumentException( 'An attendant needs a publisher ID.' );
		}
		$previous                        = array( self::$authorized_device_id, self::$authorized_participant_id, self::$authorized_as_attendant );
		self::$authorized_device_id      = $device_id;
		self::$authorized_participant_id = '' === $participant_id ? null : $participant_id;
		self::$authorized_as_attendant   = $attendant;
		try {
			return $operation();
		} finally {
			list( self::$authorized_device_id, self::$authorized_participant_id, self::$authorized_as_attendant ) = $previous;
		}
	}

	/**
	 * Who is asking, once they may see attendance at all: for Memorial_Attendance,
	 * which goes by the same rights.
	 *
	 * @return array{deviceId:string|null,participantId:string|null,attendant:bool}
	 */
	public static function caller(): array {
		self::require_access();
		return array(
			'deviceId'      => self::$authorized_device_id,
			'participantId' => self::$authorized_participant_id,
			'attendant'     => self::$authorized_as_attendant,
		);
	}

	/**
	 * Whether the current WordPress user holds Congregation Records attendance access.
	 */
	public static function current_user_has_access(): bool {
		return true === \CLM\OverseerSuite\Access::permission( \CLM\OverseerSuite\Capabilities::MANAGE_GROUP_MEMBERS )
			&& true === \CLM\OverseerSuite\Access::permission( \CLM\OverseerSuite\Capabilities::MANAGE_FIELD_SERVICE )
			&& Security::can_all_active_groups( \CLM\OverseerSuite\Capabilities::MANAGE_GROUP_MEMBERS )
			&& Security::can_all_active_groups( \CLM\OverseerSuite\Capabilities::MANAGE_FIELD_SERVICE );
	}

	/**
	 * Whether a publisher is a current active elder in an active group.
	 *
	 * A departed or inactive elder loses attendance access without changing
	 * any WordPress role or mobile scopes.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	public static function participant_is_elder( string $participant_id ): bool {
		global $wpdb;
		if ( '' === $participant_id ) {
			return false;
		}
		Db::clear_error();
		$flag = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT p.is_elder FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE p.id = %s AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 LIMIT 1',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$participant_id,
				Input::today()
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The elder status could not be read safely.' );
		}
		return null !== $flag && 1 === (int) $flag;
	}

	/**
	 * Whether a publisher may enter counts as an attendant: current, in an
	 * active group, and approved as hall attendant or sound operator.
	 *
	 * Read on every request, so it ends as soon as the publisher leaves,
	 * becomes inactive, or loses both approvals.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	public static function participant_is_attendant( string $participant_id ): bool {
		global $wpdb;
		if ( '' === $participant_id ) {
			return false;
		}
		Db::clear_error();
		$approved = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT p.is_approved_hall_attendant + p.is_approved_sound_control FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE p.id = %s AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 LIMIT 1',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$participant_id,
				Input::today()
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The attendant approval could not be read safely.' );
		}
		return null !== $approved && (int) $approved > 0;
	}

	/**
	 * The meetings an attendant may see and enter: from last week's Monday to
	 * the congregation's today (site time), so never a meeting still to come.
	 *
	 * @return array{from:string,to:string}
	 */
	public static function entry_window(): array {
		$today  = Input::today();
		$monday = new \DateTimeImmutable( $today, new \DateTimeZone( 'UTC' ) );
		return array(
			'from' => $monday->modify( sprintf( '-%d days', (int) $monday->format( 'N' ) + 6 ) )->format( 'Y-m-d' ),
			'to'   => $today,
		);
	}

	/**
	 * The publisher a WordPress account is linked to, or null.
	 *
	 * @param int $user_id WordPress user ID.
	 * @throws \RuntimeException When the link cannot be read safely.
	 */
	public static function linked_participant_id( int $user_id ): ?string {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return null;
		}
		Db::clear_error();
		$participant_id = $wpdb->get_var(
			$wpdb->prepare( 'SELECT participant_id FROM %i WHERE wp_user_id = %d LIMIT 1', Tables::name( 'user_links' ), $user_id )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The account link could not be read safely.' );
		}
		return is_string( $participant_id ) && '' !== $participant_id ? $participant_id : null;
	}

	/**
	 * Return every meeting whose date falls in one calendar month.
	 *
	 * Each meeting says whether an online count is expected on it. An attendant
	 * gets only the meetings of entry_window(), each count with whether it is
	 * locked, and never the reason a meeting was not held.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array{month:int,year:int,meetings:list<array<string,mixed>>}
	 */
	public static function month( int $month, int $year ): array {
		self::require_access();
		$month    = Input::integer( $month, 1, 12, 'month' );
		$year     = Input::integer( $year, 2000, 2200, 'year' );
		$start    = self::month_start( $month, $year );
		$end      = self::month_end( $month, $year );
		$online   = self::online_dates( $start, $end );
		$meetings = array();
		foreach ( self::meetings_between( $start, $end ) as $meeting ) {
			$entered_by = $meeting['enteredBy'];
			unset( $meeting['enteredBy'] );
			$meeting['onlineExpected'] = self::online_expected( (string) $meeting['date'], $online );
			if ( self::$authorized_as_attendant ) {
				if ( ! self::in_entry_window( $meeting ) ) {
					continue;
				}
				$closed                     = true === $meeting['skipped'] || self::is_total_only( $meeting );
				$meeting['skipReason']      = null;
				$meeting['automaticReason'] = null;
				$meeting['inPersonLocked']  = $closed || self::is_someone_elses( $meeting['inPersonAttendance'], $entered_by['inPerson'] );
				$meeting['onlineLocked']    = $closed || self::is_someone_elses( $meeting['onlineAttendance'], $entered_by['online'] );
			}
			$meetings[] = $meeting;
		}
		return array(
			'month'    => $month,
			'year'     => $year,
			'meetings' => $meetings,
		);
	}

	/**
	 * Record, skip, or clear a bounded batch of meetings in one month.
	 *
	 * A meeting comes in one of two forms. The split form (since plugin
	 * 0.1.307) has both counts and `expected`, the values the person saw when
	 * they started typing: a count they left alone keeps what somebody else
	 * saved in the meantime, and one that both changed is refused, so nobody's
	 * count is overwritten without a word. The older form has only a total and
	 * comes from older apps: the same total leaves a stored split alone, another
	 * total replaces it, so a total never disagrees with its split.
	 *
	 * @param array<string,mixed> $input  Exact month, year, and meetings values.
	 * @param bool                $mobile Whether a signed phone, not a browser session, is saving.
	 * @return array{month:int,year:int,meetings:list<array<string,mixed>>}
	 * @throws Domain_Error When a meeting is outside the month, invalid, locked for this person, or changed meanwhile.
	 */
	public static function save( array $input, bool $mobile = false ): array {
		global $wpdb;
		self::require_access();
		if ( ! $mobile ) {
			Security::require_browser_session();
		}
		Input::assert_exact_keys( $input, array( 'month', 'year', 'meetings' ), 'attendance batch' );
		$month    = Input::integer( $input['month'] ?? 0, 1, 12, 'month' );
		$year     = Input::integer( $input['year'] ?? 0, 2000, 2200, 'year' );
		$entries  = Input::array( $input['meetings'] ?? array(), 20, 'meetings' );
		$meetings = array();
		foreach ( self::meetings_between( self::month_start( $month, $year ), self::month_end( $month, $year ) ) as $meeting ) {
			$meetings[ $meeting['kind'] . '|' . $meeting['weekStart'] ] = $meeting;
		}
		$writes = array();
		foreach ( $entries as $raw ) {
			$item = Input::object( $raw );
			Input::assert_exact_keys( $item, array( 'kind', 'weekStart', 'attendance', 'inPersonAttendance', 'onlineAttendance', 'skipped', 'skipReason', 'expected' ), 'attendance' );
			$kind       = Input::enum( $item['kind'] ?? '', self::KINDS, 'kind' );
			$week_start = Input::date( $item['weekStart'] ?? '', 'weekStart' );
			$key        = $kind . '|' . $week_start;
			if ( ! isset( $meetings[ $key ] ) ) {
				throw new Domain_Error( 'That meeting is not in the selected month.', 400, 'meeting_outside_month' );
			}
			if ( isset( $writes[ $key ] ) ) {
				throw new Domain_Error( 'A meeting appears more than once.', 400, 'duplicate_meeting' );
			}
			$split = array_key_exists( 'inPersonAttendance', $item ) || array_key_exists( 'onlineAttendance', $item ) || array_key_exists( 'expected', $item );
			if ( $split && ( ! array_key_exists( 'inPersonAttendance', $item ) || ! array_key_exists( 'onlineAttendance', $item ) || ! is_array( $item['expected'] ?? null ) ) ) {
				throw new Domain_Error( 'In person and online counts need each other and the counts that were shown.', 400, 'attendance_incomplete' );
			}
			if ( self::$authorized_as_attendant && ! $split ) {
				throw new Domain_Error( 'Update the app to enter attendance.', 400, 'attendance_split_required' );
			}
			if ( self::$authorized_as_attendant && ! self::in_entry_window( $meetings[ $key ] ) ) {
				throw new Domain_Error( 'You can enter counts for this week and last week, from the day of the meeting.', 403, 'attendance_outside_days' );
			}
			$expected = null;
			if ( $split ) {
				Input::assert_exact_keys( $item['expected'], array( 'attendance', 'inPersonAttendance', 'onlineAttendance', 'skipped', 'skipReason' ), 'expected' );
				$expected = self::entry_state( $item['expected'] );
			}
			$writes[ $key ] = array(
				'kind'     => $kind,
				'week'     => $week_start,
				'date'     => (string) $meetings[ $key ]['date'],
				'closed'   => true === $meetings[ $key ]['automaticSkip'],
				'state'    => self::entry_state( $item ),
				'expected' => $expected,
			);
		}
		// One order for every save, so two that overlap wait for each other instead of deadlocking.
		ksort( $writes );
		$entered_by = self::$authorized_participant_id ?? ( null === self::$authorized_device_id ? self::linked_participant_id( get_current_user_id() ) : null );
		$table      = Tables::name( 'meeting_attendance' );
		$now        = Input::now();
		Db::transaction(
			static function () use ( $table, $writes, $entered_by, $now ): void {
				foreach ( $writes as $write ) {
					self::write_meeting( $table, $write, $entered_by, $now );
				}
			}
		);
		$audit_metadata = array( 'count' => count( $writes ) );
		if ( null !== self::$authorized_device_id ) {
			$audit_metadata['deviceId'] = self::$authorized_device_id;
		}
		if ( self::$authorized_as_attendant ) {
			$audit_metadata['source'] = 'attendant';
		}
		Security::require_audit(
			'attendance.save',
			'attendance_month',
			sprintf( '%04d-%02d', $year, $month ),
			null,
			'success',
			$audit_metadata
		);
		return self::month( $month, $year );
	}

	/**
	 * Lock one meeting's row, settle what it becomes, and write it.
	 *
	 * The row is made first when there is none, so two people saving the same
	 * new meeting wait for each other: the second then sees the first's counts.
	 *
	 * @param string              $table      Attendance table.
	 * @param array<string,mixed> $write      One validated meeting of save().
	 * @param string|null         $entered_by The publisher saving, when known.
	 * @param string              $now        Current UTC time.
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	private static function write_meeting( string $table, array $write, ?string $entered_by, string $now ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (id, meeting_kind, week_start, meeting_date, skipped, created_at, updated_at) VALUES (%s, %s, %s, %s, 0, %s, %s) ON DUPLICATE KEY UPDATE id = id',
					$table,
					Input::uuid(),
					$write['kind'],
					$write['week'],
					$write['date'],
					$now,
					$now
				)
			)
		);
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, attendance, in_person_attendance, online_attendance, in_person_participant_id, online_participant_id, skipped, skip_reason
				 FROM %i WHERE meeting_kind = %s AND week_start = %s FOR UPDATE',
				$table,
				$write['kind'],
				$write['week']
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			throw new \RuntimeException( 'Meeting attendance could not be read safely.' );
		}
		$stored  = self::stored_state( $row );
		$settled = self::settle( $stored, $write['state'], $write['expected'], $write['kind'], $write['date'] );
		if ( self::$authorized_as_attendant ) {
			self::require_attendant_may_write( $row, $stored, $settled, $write['closed'], (string) $entered_by );
		}
		if ( null === $settled['total'] && null === $settled['inPerson'] && null === $settled['online'] && ! $settled['skipped'] ) {
			Db::assert_write( $wpdb->delete( $table, array( 'id' => $row['id'] ), array( '%s' ) ) );
			return;
		}
		$values = array(
			'meeting_date' => $write['date'],
			'attendance'   => self::state_total( $settled ),
			'skipped'      => $settled['skipped'] ? 1 : 0,
			'skip_reason'  => $settled['reason'],
			'recorded_by'  => get_current_user_id() > 0 ? get_current_user_id() : null,
			'updated_at'   => $now,
		);
		foreach ( self::COUNTS as $count => list( $column, $participant_column ) ) {
			$values[ $column ] = $settled[ $count ];
			// Who entered a count changes only with the count itself.
			$values[ $participant_column ] = null === $settled[ $count ] ? null : ( $settled[ $count ] === $stored[ $count ] ? $row[ $participant_column ] : $entered_by );
		}
		Db::assert_write( $wpdb->update( $table, $values, array( 'id' => $row['id'] ) ) );
	}

	/**
	 * What a meeting becomes when `$wanted` is saved over `$stored`.
	 *
	 * @param array{total:int|null,inPerson:int|null,online:int|null,skipped:bool,reason:string|null}      $stored   What WordPress holds now.
	 * @param array{total:int|null,inPerson:int|null,online:int|null,skipped:bool,reason:string|null}      $wanted   What the person saves.
	 * @param array{total:int|null,inPerson:int|null,online:int|null,skipped:bool,reason:string|null}|null $expected What the person saw; null from an older app.
	 * @param string                                                                                       $kind     Meeting kind, for the refusal.
	 * @param string                                                                                       $date     Meeting date, for the refusal.
	 * @return array{total:int|null,inPerson:int|null,online:int|null,skipped:bool,reason:string|null}
	 * @throws Domain_Error When somebody else changed the same count meanwhile.
	 */
	private static function settle( array $stored, array $wanted, ?array $expected, string $kind, string $date ): array {
		if ( null === $expected ) {
			$same_total = ! $wanted['skipped'] && ! $stored['skipped'] && self::is_split( $stored ) && self::state_total( $stored ) === $wanted['total'];
			return $same_total ? $stored : $wanted;
		}
		if ( $stored === $expected ) {
			return $wanted;
		}
		if ( $stored === $wanted || $wanted === $expected ) {
			return $stored;
		}
		$settled = $stored;
		$plain   = static fn( array $state ): bool => ! $state['skipped'] && null === $state['total'];
		$clash   = ! $plain( $stored ) || ! $plain( $wanted ) || ! $plain( $expected );
		foreach ( array_keys( self::COUNTS ) as $count ) {
			if ( $wanted[ $count ] === $expected[ $count ] || $wanted[ $count ] === $stored[ $count ] ) {
				continue;
			}
			$clash             = $clash || $stored[ $count ] !== $expected[ $count ];
			$settled[ $count ] = $wanted[ $count ];
		}
		if ( $clash ) {
			throw new Domain_Error(
				sprintf(
					'Someone else changed the attendance of the %1$s meeting of %2$s in the meantime. Refresh to see what is saved now.',
					esc_html( $kind ),
					esc_html( ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->format( 'j F Y' ) )
				),
				409,
				'attendance_changed'
			);
		}
		self::require_total_in_range( $settled );
		return $settled;
	}

	/**
	 * Refuse an attendant's change to anything but an empty count or a count
	 * from the same publisher. "No meeting held" and a total without a split
	 * belong to the elders, the Secretary and the Coordinator.
	 *
	 * @param array<string,mixed> $row         Locked attendance row.
	 * @param array<string,mixed> $stored      Its state.
	 * @param array<string,mixed> $settled     What it would become.
	 * @param bool                $closed      Whether an event such as a convention cancels that week.
	 * @param string              $entered_by  The attendant.
	 * @throws Domain_Error When the change is not the attendant's to make.
	 */
	private static function require_attendant_may_write( array $row, array $stored, array $settled, bool $closed, string $entered_by ): void {
		$locked = $settled['skipped'] || null !== $settled['total'] || $stored['skipped'] || null !== $stored['total']
			|| ( $closed && ! self::is_split( $stored ) );
		foreach ( self::COUNTS as $count => list( , $participant_column ) ) {
			$locked = $locked || ( $settled[ $count ] !== $stored[ $count ] && null !== $stored[ $count ] && $entered_by !== $row[ $participant_column ] );
		}
		if ( $locked ) {
			throw new Domain_Error( 'Only the person who entered it, an elder, the Secretary or the Coordinator can change this count.', 403, 'attendance_locked' );
		}
	}

	/**
	 * Read one meeting's counts or skip from a request, in one shape.
	 *
	 * `total` is set only for a total without a split: with a split the total
	 * is always the sum, whatever the request says.
	 *
	 * @param array<string,mixed> $item Request values.
	 * @return array{total:int|null,inPerson:int|null,online:int|null,skipped:bool,reason:string|null}
	 * @throws Domain_Error When a value is invalid or a skipped meeting has a count.
	 */
	private static function entry_state( array $item ): array {
		$count   = static fn( string $field ): ?int => null === ( $item[ $field ] ?? null ) || '' === $item[ $field ]
			? null
			: Input::integer( $item[ $field ], 0, self::MAX_ATTENDANCE, $field );
		$total   = $count( 'attendance' );
		$skipped = Input::boolean( $item['skipped'] ?? false, 'skipped' );
		$reason  = Input::text( $item['skipReason'] ?? '', 200, 'skipReason' );
		$state   = array(
			'total'    => null,
			'inPerson' => $count( 'inPersonAttendance' ),
			'online'   => $count( 'onlineAttendance' ),
			'skipped'  => $skipped,
			'reason'   => $skipped && '' !== $reason ? $reason : null,
		);
		if ( ! self::is_split( $state ) ) {
			$state['total'] = $total;
		}
		if ( $skipped && null !== self::state_total( $state ) ) {
			throw new Domain_Error( 'A skipped meeting cannot also have an attendance count.', 400, 'skipped_with_attendance' );
		}
		self::require_total_in_range( $state );
		return $state;
	}

	/**
	 * A stored row in the shape of entry_state().
	 *
	 * @param array<string,mixed> $row Attendance row.
	 * @return array{total:int|null,inPerson:int|null,online:int|null,skipped:bool,reason:string|null}
	 */
	private static function stored_state( array $row ): array {
		$count = static fn( string $column ): ?int => null === ( $row[ $column ] ?? null ) ? null : (int) $row[ $column ];
		$state = array(
			'total'    => null,
			'inPerson' => $count( 'in_person_attendance' ),
			'online'   => $count( 'online_attendance' ),
			'skipped'  => 1 === (int) $row['skipped'],
			'reason'   => null === ( $row['skip_reason'] ?? null ) || '' === $row['skip_reason'] ? null : (string) $row['skip_reason'],
		);
		if ( ! self::is_split( $state ) ) {
			$state['total'] = $count( 'attendance' );
		}
		return $state;
	}

	/**
	 * Whether a state has at least one of the two counts.
	 *
	 * @param array<string,mixed> $state State of entry_state().
	 */
	private static function is_split( array $state ): bool {
		return null !== $state['inPerson'] || null !== $state['online'];
	}

	/**
	 * Everyone counted: the sum of the split, or the total without one.
	 *
	 * @param array<string,mixed> $state State of entry_state().
	 */
	private static function state_total( array $state ): ?int {
		return self::is_split( $state ) ? (int) $state['inPerson'] + (int) $state['online'] : $state['total'];
	}

	/**
	 * Refuse two counts whose sum is more than one meeting can have.
	 *
	 * @param array<string,mixed> $state State of entry_state().
	 * @throws Domain_Error When the sum is too high.
	 */
	private static function require_total_in_range( array $state ): void {
		if ( self::state_total( $state ) > self::MAX_ATTENDANCE ) {
			throw new Domain_Error( 'In person and online together cannot be more than 9999.', 400, 'attendance_total_too_high' );
		}
	}

	/**
	 * Whether an attendant may see and enter a meeting now.
	 *
	 * @param array<string,mixed> $meeting Meeting of meetings_between().
	 */
	private static function in_entry_window( array $meeting ): bool {
		$window = self::entry_window();
		return $meeting['weekStart'] >= $window['from'] && $meeting['date'] <= $window['to'];
	}

	/**
	 * Whether a meeting has a total but neither of the two counts.
	 *
	 * @param array<string,mixed> $meeting Meeting of meetings_between().
	 */
	private static function is_total_only( array $meeting ): bool {
		return null !== $meeting['attendance'] && null === $meeting['inPersonAttendance'] && null === $meeting['onlineAttendance'];
	}

	/**
	 * Whether a saved count came from anyone but the publisher asking.
	 *
	 * @param int|null    $count      Saved count.
	 * @param string|null $entered_by The publisher who entered it, when known.
	 */
	private static function is_someone_elses( ?int $count, ?string $entered_by ): bool {
		return null !== $count && ( null === $entered_by || self::$authorized_participant_id !== $entered_by );
	}

	/**
	 * Dates on which people were counted online, from shortly before a range to its end.
	 *
	 * @param string $start First date of the range.
	 * @param string $end   Last date of the range.
	 * @return list<string>
	 * @throws \RuntimeException When stored attendance cannot be read safely.
	 */
	private static function online_dates( string $start, string $end ): array {
		global $wpdb;
		Db::clear_error();
		$dates = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT meeting_date FROM %i WHERE online_attendance > 0 AND meeting_date BETWEEN %s AND %s ORDER BY meeting_date LIMIT 200',
				Tables::name( 'meeting_attendance' ),
				self::days_before( $start, self::ONLINE_RECENT_DAYS ),
				$end
			)
		);
		if ( Db::has_error() || ! is_array( $dates ) ) {
			throw new \RuntimeException( 'Meeting attendance could not be read safely.' );
		}
		return array_values( array_map( 'strval', $dates ) );
	}

	/**
	 * Whether people were counted online on a date or in the weeks before it.
	 *
	 * @param string            $date   Meeting date.
	 * @param array<int,string> $online Dates of online_dates().
	 */
	private static function online_expected( string $date, array $online ): bool {
		$from = self::days_before( $date, self::ONLINE_RECENT_DAYS );
		foreach ( $online as $counted ) {
			if ( $counted >= $from && $counted <= $date ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A date some days earlier.
	 *
	 * @param string $date Date (YYYY-MM-DD).
	 * @param int    $days Days to go back.
	 */
	private static function days_before( string $date, int $days ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '-%d days', $days ) )->format( 'Y-m-d' );
	}

	/**
	 * Forget a publisher as the one who entered counts, before they are deleted
	 * or their account's data is erased. The counts stay, and nobody but an
	 * elder, the Secretary or the Coordinator can change them any more.
	 *
	 * @param string $participant_id Publisher identifier.
	 */
	public static function release_counts( string $participant_id ): void {
		global $wpdb;
		if ( '' === $participant_id ) {
			return;
		}
		foreach ( self::COUNTS as list( , $participant_column ) ) {
			Db::assert_write(
				$wpdb->update(
					Tables::name( 'meeting_attendance' ),
					array( $participant_column => null ),
					array( $participant_column => $participant_id )
				),
				'The publisher could not be removed from the attendance they entered.'
			);
		}
		Memorial_Attendance::release_counts( $participant_id );
	}

	/**
	 * How many counts a publisher entered, the Memorial's included, and on which
	 * meeting dates, for a personal data export.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @return array{count:int,first:string|null,last:string|null}
	 * @throws \RuntimeException When stored attendance cannot be read safely.
	 */
	public static function counts_entered_by( string $participant_id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COALESCE(SUM((in_person_participant_id <=> %s) + (online_participant_id <=> %s)), 0) AS counts, MIN(meeting_date) AS first_date, MAX(meeting_date) AS last_date
				 FROM %i WHERE in_person_participant_id = %s OR online_participant_id = %s',
				$participant_id,
				$participant_id,
				Tables::name( 'meeting_attendance' ),
				$participant_id,
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			throw new \RuntimeException( 'Meeting attendance could not be read safely.' );
		}
		$memorial = Memorial_Attendance::counts_entered_by( $participant_id );
		$dates    = array_filter( array( $row['first_date'], $row['last_date'], $memorial['first'], $memorial['last'] ) );
		return array(
			'count' => (int) $row['counts'] + $memorial['count'],
			'first' => array() === $dates ? null : (string) min( $dates ),
			'last'  => array() === $dates ? null : (string) max( $dates ),
		);
	}

	/**
	 * Summarize one service year in S-88 form.
	 *
	 * @param int $service_year Service year (September of N-1 through August of N).
	 * @return array<string,mixed>
	 */
	public static function service_year( int $service_year ): array {
		self::require_access();
		return self::summary( Input::integer( $service_year, 2000, 2200, 'serviceYear' ) );
	}

	/**
	 * Every meeting's headcount over the last 12 months, for the apps' graphs.
	 *
	 * The window ends on the congregation's today (site time) and starts the
	 * day after the same date 12 months earlier, the day clamped to that
	 * month's length (2026-11-15 gives 2025-11-16, 2028-02-29 gives
	 * 2027-03-01). Clients cut 3 or 6 months from this one answer by the same
	 * rule rather than asking again. Each meeting carries only what a graph
	 * needs: no skip reasons, event labels or who entered a count. A count that
	 * was not entered is null, never nought, also beside the other one.
	 *
	 * @return array{today:string,from:string,to:string,meetings:list<array{kind:string,weekStart:string,date:string,attendance:int|null,inPersonAttendance:int|null,onlineAttendance:int|null,skipped:bool,circuitVisit:bool}>}
	 */
	public static function recent(): array {
		self::require_access();
		$today    = Input::today();
		$from     = self::recent_window_start( $today, self::RECENT_MONTHS );
		$meetings = array();
		foreach ( self::meetings_between( $from, $today ) as $meeting ) {
			$meetings[] = array(
				'kind'               => (string) $meeting['kind'],
				'weekStart'          => (string) $meeting['weekStart'],
				'date'               => (string) $meeting['date'],
				'attendance'         => null === $meeting['attendance'] ? null : (int) $meeting['attendance'],
				'inPersonAttendance' => null === $meeting['inPersonAttendance'] ? null : (int) $meeting['inPersonAttendance'],
				'onlineAttendance'   => null === $meeting['onlineAttendance'] ? null : (int) $meeting['onlineAttendance'],
				'skipped'            => true === $meeting['skipped'],
				'circuitVisit'       => true === $meeting['circuitVisit'],
			);
		}
		return array(
			'today'    => $today,
			'from'     => $from,
			'to'       => $today,
			'meetings' => $meetings,
		);
	}

	/**
	 * The meetings whose attendance has not been entered yet, or only one of its
	 * two counts, for an administrator's Overview: how many, and which was the
	 * latest.
	 *
	 * From the first day of last month to yesterday: today's meeting may not be
	 * over yet. A meeting marked as not held, or in a cancelled week, needs
	 * nothing. Neither does a kind of meeting whose attendance is not kept here
	 * (see kept_since()), nor a meeting from before it was.
	 *
	 * @return array{toEnter:int,latestDate:string|null,latestWeekStart:string|null}
	 */
	public static function to_enter(): array {
		self::require_access();
		$today    = new \DateTimeImmutable( Input::today(), new \DateTimeZone( 'UTC' ) );
		$start    = $today->modify( 'first day of last month' )->format( 'Y-m-d' );
		$end      = $today->modify( '-1 day' )->format( 'Y-m-d' );
		$kept     = self::kept_since( $today->format( 'Y-m-d' ) );
		$online   = self::online_dates( $start, $end );
		$to_enter = 0;
		$latest   = null;
		foreach ( self::meetings_between( $start, $end ) as $meeting ) {
			$since = $kept[ $meeting['kind'] ] ?? null;
			if ( null === $since || $meeting['weekStart'] < $since || true === $meeting['skipped'] || ! self::misses_a_count( $meeting, $online ) ) {
				continue;
			}
			++$to_enter;
			// The meetings come in date order.
			$latest = $meeting;
		}
		return array(
			'toEnter'         => $to_enter,
			'latestDate'      => null === $latest ? null : (string) $latest['date'],
			'latestWeekStart' => null === $latest ? null : (string) $latest['weekStart'],
		);
	}

	/**
	 * Whether a meeting still misses a count: it has none, or only one of the two.
	 *
	 * A count online misses the one in person, 0 online included. A count in
	 * person misses the one online only where people were counted online lately
	 * (see online_expected()). A total without the two, as every one from before
	 * plugin 0.1.307, misses nothing. The attendance pages go by the same rule
	 * ("In person not entered yet", "Online not entered yet").
	 *
	 * @param array<string,mixed> $meeting Meeting of meetings_between().
	 * @param array<int,string>   $online  Dates of online_dates().
	 */
	private static function misses_a_count( array $meeting, array $online ): bool {
		if ( null === $meeting['attendance'] ) {
			return true;
		}
		$has_in_person = null !== $meeting['inPersonAttendance'];
		if ( ( null !== $meeting['onlineAttendance'] ) === $has_in_person ) {
			return false;
		}
		return ! $has_in_person || self::online_expected( (string) $meeting['date'], $online );
	}

	/**
	 * The kinds of meeting whose attendance is kept here, each with the week of
	 * its first headcount.
	 *
	 * Kept means a headcount in the last 6 months, which is longer than to_enter()
	 * looks back: a congregation that enters a whole month from paper afterwards
	 * has none in that time when it is due.
	 *
	 * @param string $today The congregation's date (YYYY-MM-DD).
	 * @return array<string,string> Monday of the first week, by kind.
	 * @throws \RuntimeException When stored attendance cannot be read safely.
	 */
	private static function kept_since( string $today ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT meeting_kind, MIN(week_start) AS first_week, MAX(week_start) AS last_week FROM %i WHERE attendance IS NOT NULL GROUP BY meeting_kind',
				Tables::name( 'meeting_attendance' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Meeting attendance could not be read safely.' );
		}
		$oldest = self::recent_window_start( $today, self::KEPT_MONTHS );
		$kept   = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Meeting attendance could not be read safely.' );
			}
			if ( (string) $row['last_week'] >= $oldest ) {
				$kept[ (string) $row['meeting_kind'] ] = (string) $row['first_week'];
			}
		}
		return $kept;
	}

	/**
	 * Summarize a service year without the access check, for the export builder.
	 *
	 * Exports::authorize_context() verifies congregation scope first.
	 *
	 * A month's meetings, total and average of each kind are the S-88's. Beside
	 * them, for the graphs only, inPerson and online each carry the same three
	 * for the meetings where that count was entered. They leave out the others,
	 * so their averages need not add up to the S-88's.
	 *
	 * @param int $service_year Service year.
	 * @return array<string,mixed>
	 */
	public static function summary( int $service_year ): array {
		$start    = sprintf( '%04d-09-01', $service_year - 1 );
		$end      = sprintf( '%04d-08-31', $service_year );
		$meetings = self::meetings_between( $start, $end );
		$months   = array();
		$nothing  = array(
			'meetings' => 0,
			'total'    => 0,
			'average'  => null,
		);
		foreach ( Publisher_Records::service_year_months( $service_year ) as $period ) {
			$months[ sprintf( '%04d-%02d', $period['year'], $period['month'] ) ] = array(
				'month' => $period['month'],
				'year'  => $period['year'],
			) + array_fill_keys(
				self::KINDS,
				$nothing + array(
					'inPerson' => $nothing,
					'online'   => $nothing,
				)
			);
		}
		foreach ( $meetings as $meeting ) {
			if ( null === $meeting['attendance'] ) {
				continue;
			}
			$key = substr( (string) $meeting['date'], 0, 7 );
			if ( ! isset( $months[ $key ] ) ) {
				continue;
			}
			$kind = $meeting['kind'];
			++$months[ $key ][ $kind ]['meetings'];
			$months[ $key ][ $kind ]['total'] += (int) $meeting['attendance'];
			foreach ( self::SPLIT_COUNTS as $part => $count ) {
				if ( null !== $meeting[ $count ] ) {
					++$months[ $key ][ $kind ][ $part ]['meetings'];
					$months[ $key ][ $kind ][ $part ]['total'] += (int) $meeting[ $count ];
				}
			}
		}
		$out    = array();
		$totals = array(
			'midweek' => array(),
			'weekend' => array(),
		);
		foreach ( $months as $row ) {
			foreach ( self::KINDS as $kind ) {
				$row[ $kind ]['average'] = self::average( $row[ $kind ] );
				foreach ( array_keys( self::SPLIT_COUNTS ) as $part ) {
					$row[ $kind ][ $part ]['average'] = self::average( $row[ $kind ][ $part ] );
				}
				if ( null !== $row[ $kind ]['average'] ) {
					$totals[ $kind ][] = $row[ $kind ]['average'];
				}
			}
			$out[] = $row;
		}
		return array(
			'serviceYear'            => $service_year,
			'months'                 => $out,
			'averageAttendanceMonth' => array(
				'midweek' => array() === $totals['midweek'] ? null : (int) round( array_sum( $totals['midweek'] ) / count( $totals['midweek'] ) ),
				'weekend' => array() === $totals['weekend'] ? null : (int) round( array_sum( $totals['weekend'] ) / count( $totals['weekend'] ) ),
			),
		);
	}

	/**
	 * The rounded average of one month's counted meetings, or null without any.
	 *
	 * @param array<string,mixed> $counted Its meetings and total.
	 */
	private static function average( array $counted ): ?int {
		return $counted['meetings'] > 0 ? (int) round( $counted['total'] / $counted['meetings'] ) : null;
	}

	/**
	 * Gate attendance like Congregation Records (unless already authorized by Mobile).
	 *
	 * @throws Domain_Error When the caller lacks congregation-wide record access.
	 */
	private static function require_access(): void {
		if ( null !== self::$authorized_device_id ) {
			return;
		}
		Security::require_cap( 'clm_manage_group_members' );
		Security::require_cap( 'clm_manage_field_service' );
		if ( ! Security::can_all_active_groups( 'clm_manage_group_members' ) || ! Security::can_all_active_groups( 'clm_manage_field_service' ) ) {
			throw new Domain_Error( 'Meeting attendance requires access to every active group.', 403, 'congregation_scope_required' );
		}
	}

	/**
	 * Build every midweek and weekend meeting dated within an inclusive range.
	 *
	 * @param string $start First date (YYYY-MM-DD).
	 * @param string $end   Last date (YYYY-MM-DD).
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When stored attendance cannot be read safely.
	 */
	private static function meetings_between( string $start, string $end ): array {
		global $wpdb;
		$utc   = new \DateTimeZone( 'UTC' );
		$first = new \DateTimeImmutable( $start, $utc );
		// Begin one week early so a moved or late-week meeting is not missed.
		$cursor = $first->modify( sprintf( '-%d days', (int) $first->format( 'N' ) - 1 ) )->modify( '-7 days' );
		$last   = new \DateTimeImmutable( $end, $utc );
		$weeks  = array();
		while ( $cursor <= $last->modify( '+7 days' ) ) {
			$weeks[ $cursor->format( 'Y-m-d' ) ] = Congregation_Profile::week_dates( $cursor->format( 'Y-m-d' ) );
			$cursor                              = $cursor->modify( '+7 days' );
		}
		$states = Support_Digests::operational_week_states( $weeks );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT meeting_kind, week_start, attendance, in_person_attendance, online_attendance, in_person_participant_id, online_participant_id, skipped, skip_reason
				 FROM %i WHERE week_start BETWEEN %s AND %s LIMIT 200',
				Tables::name( 'meeting_attendance' ),
				array_key_first( $weeks ),
				array_key_last( $weeks )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Meeting attendance could not be read safely.' );
		}
		$stored = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Meeting attendance could not be read safely.' );
			}
			$stored[ $row['meeting_kind'] . '|' . $row['week_start'] ] = $row;
		}
		$out = array();
		foreach ( $states as $week_start => $state ) {
			foreach ( self::KINDS as $kind ) {
				$date = 'midweek' === $kind ? (string) $state['meeting'] : (string) $state['weekend'];
				if ( $date < $start || $date > $end ) {
					continue;
				}
				$row        = $stored[ $kind . '|' . $week_start ] ?? null;
				$attendance = is_array( $row ) && null !== $row['attendance'] ? (int) $row['attendance'] : null;
				$manual     = is_array( $row ) && 1 === (int) $row['skipped'];
				$automatic  = true === $state[ $kind . 'Cancelled' ];
				$out[]      = array(
					'kind'               => $kind,
					'weekStart'          => (string) $week_start,
					'date'               => $date,
					'attendance'         => $attendance,
					'inPersonAttendance' => is_array( $row ) && null !== ( $row['in_person_attendance'] ?? null ) ? (int) $row['in_person_attendance'] : null,
					'onlineAttendance'   => is_array( $row ) && null !== ( $row['online_attendance'] ?? null ) ? (int) $row['online_attendance'] : null,
					'skipped'            => $manual || ( $automatic && null === $attendance ),
					'manualSkip'         => $manual,
					'skipReason'         => $manual ? ( null === $row['skip_reason'] ? null : (string) $row['skip_reason'] ) : null,
					'automaticSkip'      => $automatic,
					'automaticReason'    => $automatic ? implode( ', ', $state[ $kind . 'CancellingLabels' ] ) : null,
					'circuitVisit'       => 'midweek' === $kind && true === $state['circuitVisit'],
					// Internal: who entered each count. month() removes it from every answer.
					'enteredBy'          => array(
						'inPerson' => is_array( $row ) ? ( $row['in_person_participant_id'] ?? null ) : null,
						'online'   => is_array( $row ) ? ( $row['online_participant_id'] ?? null ) : null,
					),
				);
			}
		}
		usort(
			$out,
			static fn( array $a, array $b ): int => array( $a['date'], $a['kind'] ) <=> array( $b['date'], $b['kind'] )
		);
		return $out;
	}

	/**
	 * First day of a month.
	 *
	 * @param int $month Month.
	 * @param int $year  Year.
	 */
	private static function month_start( int $month, int $year ): string {
		return sprintf( '%04d-%02d-01', $year, $month );
	}

	/**
	 * Last day of a month.
	 *
	 * @param int $month Month.
	 * @param int $year  Year.
	 */
	private static function month_end( int $month, int $year ): string {
		return ( new \DateTimeImmutable( self::month_start( $month, $year ), new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-t' );
	}

	/**
	 * The first day of a window of whole months ending on a date.
	 *
	 * The same date that many months earlier, the day clamped to that month's
	 * length, plus one day (Java's LocalDate.minusMonths(n).plusDays(1)), so
	 * 2026-05-31 and 3 months gives 2026-03-01. PHP's "-3 months" would
	 * overflow 31 February into March instead.
	 *
	 * @param string $end    Last date of the window (YYYY-MM-DD).
	 * @param int    $months Whole months in the window.
	 */
	private static function recent_window_start( string $end, int $months ): string {
		$last  = new \DateTimeImmutable( $end, new \DateTimeZone( 'UTC' ) );
		$month = $last->modify( 'first day of this month' )->modify( sprintf( '-%d months', $months ) );
		$day   = min( (int) $last->format( 'j' ), (int) $month->format( 't' ) );
		return $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $day )->modify( '+1 day' )->format( 'Y-m-d' );
	}
}
