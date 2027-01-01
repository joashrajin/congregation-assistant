<?php
/**
 * Meetings for field service: repeating arrangements, dated changes and one-offs.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Field_Service_Group_Turns as Group_Turns;
use CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern as Pattern;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Where and when each group meets for field service.
 *
 * An arrangement is one group's weekly meeting: an ISO weekday (1 Monday to
 * 7 Sunday), a site-local HH:MM start time, a location and an optional
 * conductor. Every matching weekday is a meeting. A dated row replaces one
 * date of an arrangement (a change, or a cancellation with status
 * "cancelled"), or is a one-off meeting with no arrangement. A dated row keeps
 * its own complete values, so removing it brings the weekly meeting back. Its
 * details_changed flag (detailsChanged in the bundle) says whether it changes
 * anything but the status: a weekly date that is only cancelled keeps
 * following its weekly meeting (a change to the meeting is copied into it),
 * and is restored by removing it; a date whose time, place, group, conductor,
 * Zoom link or notes were changed keeps them, and is restored by saving it
 * with status "scheduled". A one-off always counts as changed.
 *
 * Accounts with clm_manage_field_service manage the meetings of their own
 * groups (congregation-wide roles hold every active group); a write must be
 * allowed for both the stored row's group and the requested one, and a write
 * that removes or brings back another group's meeting as a side effect
 * (retiring a weekly meeting, moving its weekday, removing a date moved to
 * another group) needs that group too. Publishers
 * read their own group's meetings through GET /assignments. The Zoom link and
 * location notes are encrypted bound to the row id with no group, so moving a
 * meeting to another group never needs a rewrap. Each stored row carries a
 * row version that every write increases, and a change or removal must name
 * the version it read (409 stale_row otherwise).
 *
 * Since plugin 0.1.207 (schema 1.0.66) a meeting may be for the whole
 * congregation: it is stored with group_id 0, shown as "Whole congregation",
 * and only accounts that hold every active group may plan it. A weekly
 * meeting may also have a conductor rotation (field_service_meeting_rotations):
 * 2 to 12 brothers who take turns strictly by calendar from
 * rotation_start_date. An away brother is never replaced automatically; the
 * bundle flags the date and the manager changes it. Choosing another brother
 * for one date stores a dated row and never moves anyone's turn: every other
 * date is still counted from rotation_start_date.
 *
 * Since plugin 0.1.219 (schema 1.0.68) every meeting has a type (Midweek,
 * Cart Witnessing or Afternoon Witnessing) and an arrangement repeats weekly
 * or monthly (once a month on the first, second, third, fourth or last such
 * weekday). Field_Service_Meeting_Pattern alone computes a meeting's dates
 * and a rotation's turns, for both repeats. A repeating meeting's type lives
 * on the arrangement and its stored dates carry a copy kept equal to it
 * from today on (a past date keeps the type it had); a one-off has its own. Cart Witnessing is for one real group and has no
 * conductor and no rotation, whatever a save sends; the rules follow the
 * stored type when a save names none, so an older app is held to them too.
 * The bundle lists monthly meetings only to a client that asks (monthly=1),
 * because apps before 0.59.0 read every arrangement as weekly. Contract:
 * contracts/fixtures/mobile-field-service-meetings-v1.json.
 *
 * Since plugin 0.1.334 (schema 1.0.93) groups may take turns on a repeating
 * Cart Witnessing meeting: 2 to 12 groups in order
 * (field_service_meeting_group_turns) from group_turns_start_date. Such an
 * arrangement has group_id 0, which no other cart meeting has, and so has a
 * stored date of it unless a group was chosen for that date.
 * Field_Service_Group_Turns alone counts the turns, always from everything
 * stored since the first turn (counted_turns()), so every list, the Overview
 * and the PDF agree. What is over never moves a turn to come: the first turn
 * is moved forward on every save of the meeting or a date, when groups are
 * combined and hourly (roll_group_turns()), and every read counts as if that
 * was just done. Only an account that holds every active group may change such
 * a meeting or a date of it, whatever group the date shows. The bundle lists it
 * only to a client that asks (groupTurns=1).
 *
 * @phpstan-type Pattern_Shape array{repeat:string,weekday:int,monthWeek:int}
 * @phpstan-type Turn array{date:string,turnGroupId:int,groupId:int,chosen:bool,skipped:string,movesOn:bool,specialWeek:bool,events:list<array{type:string,label:string}>,row:?array<string,mixed>}
 * @phpstan-type Counted_Turns array{startDate:string,groups:list<int>,dates:array<string,Turn>}
 * @phpstan-type Occurrence array{date:string,arrangementId:?string,row:?array<string,mixed>,source:array<string,mixed>,arrangement:?array<string,mixed>,repeat:string,groupTurn:?Turn}
 */
final class Field_Service_Meetings {
	public const STATUS_SCHEDULED = 'scheduled';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUSES         = array( self::STATUS_SCHEDULED, self::STATUS_CANCELLED );

	public const MAX_RANGE_DAYS        = 120;
	public const DEFAULT_RANGE_DAYS    = 42;
	public const MAX_ARRANGEMENTS      = 60;
	public const MAX_MEETINGS          = 1000;
	public const LOCATION_LABEL_MAX    = 120;
	public const ZOOM_URL_MAX          = 500;
	public const LOCATION_NOTES_MAX    = 1000;
	public const OVERVIEW_DAYS         = 14;
	public const OVERVIEW_MAX_MEETINGS = 8;

	/** The group id a whole-congregation meeting is stored and sent with. */
	public const WHOLE_CONGREGATION      = 0;
	public const WHOLE_CONGREGATION_NAME = 'Whole congregation';
	public const MIN_ROTATION_CONDUCTORS = 2;
	public const MAX_ROTATION_CONDUCTORS = 12;

	public const TYPE_MIDWEEK   = 'midweek';
	public const TYPE_CART      = 'cart_witnessing';
	public const TYPE_AFTERNOON = 'afternoon_witnessing';

	/** The meeting types, in the order their headings are shown everywhere. */
	public const TYPES = array( self::TYPE_MIDWEEK, self::TYPE_CART, self::TYPE_AFTERNOON );

	/** The heading each type is shown under. */
	public const TYPE_LABELS = array(
		self::TYPE_MIDWEEK   => 'Midweek',
		self::TYPE_CART      => 'Cart Witnessing',
		self::TYPE_AFTERNOON => 'Afternoon Witnessing',
	);

	/** The repeat a one-off meeting is sent with (a repeating meeting's is weekly or monthly). */
	public const REPEAT_ONCE = 'once';

	/** How many groups can take turns on a repeating Cart Witnessing meeting. */
	public const MIN_GROUP_TURNS = 2;
	public const MAX_GROUP_TURNS = 12;

	/** How many of its next dates the bundle has for such a meeting, by its repeat. */
	public const GROUP_TURN_DATES = array(
		Pattern::WEEKLY  => 13,
		Pattern::MONTHLY => 6,
	);

	/** What such a meeting is called where another has its group's name. */
	public const GROUP_TURNS_NAME = 'Groups take turns';

	public const GROUP_TURNS_PROBLEM   = 'Choose 2 to 12 groups to take turns.';
	public const GROUP_TURNS_READ_ONLY = 'Groups take turns. Only the Coordinator, Service Overseer or Secretary can change it.';
	public const GROUP_TURN_NOT_YET    = 'There is no meeting before the first turn.';
	public const GROUP_TURN_OVER       = 'That date is over. If its group should still get a turn, move the group to the top of the list on the repeating meeting.';

	/** What the schedule PDF has for a date whose turn moved on, where another date has its group. */
	public const NOT_HELD       = 'Not held';
	public const NOT_HELD_EVENT = 'Not held: %s';

	/** Keys a saved arrangement may carry. */
	public const ARRANGEMENT_KEYS = array( 'id', 'rowVersion', 'groupId', 'weekday', 'startTime', 'locationLabel', 'conductorParticipantId', 'zoomUrl', 'locationNotes', 'conductorRotation', 'rotationStartDate', 'type', 'repeat', 'monthWeek', 'groupTurns', 'groupTurnsStartDate' );

	/** Keys a saved date may carry. */
	public const DATE_KEYS = array( 'overrideId', 'rowVersion', 'arrangementId', 'date', 'status', 'groupId', 'startTime', 'locationLabel', 'conductorParticipantId', 'zoomUrl', 'locationNotes', 'type', 'turnMovesOn', 'turnGroupId' );

	/** Keys of a request that removes a stored date. */
	public const REMOVE_DATE_KEYS = array( 'rowVersion', 'turnGroupId' );

	private const CAPABILITY      = Capabilities::MANAGE_FIELD_SERVICE;
	private const DETAILS_PURPOSE = 'field_service_meeting.details';
	private const MAX_CANDIDATES  = 500;
	private const OVERVIEW_ROWS   = 200;
	private const MAX_ROW_VERSION = 4294967295;

	/**
	 * Everything the manager screens need: the manageable groups, their
	 * repeating arrangements, every meeting from $from to $to (cancelled ones
	 * included, so they can be restored), and the brothers who may conduct.
	 *
	 * Whole-congregation meetings (group 0) are listed only when the request
	 * asks for them (wholeCongregation=1): apps before 0.47.0 reject group 0.
	 * Monthly meetings, with their generated and stored dates, are listed
	 * only when the request asks for them (monthly=1): apps before 0.59.0
	 * read every arrangement as weekly. Types are never hidden.
	 *
	 * Meetings whose groups take turns are group 0 too, and are listed, with
	 * all their dates, only when the request also asks for them (groupTurns=1):
	 * apps before 0.98.0 would show them as one group's. Without it nothing of
	 * them is listed, not even a date for which a group was chosen.
	 *
	 * @param mixed $from_input    First date (Y-m-d), the congregation's today when absent.
	 * @param mixed $to_input      Last date (Y-m-d), six weeks on when absent.
	 * @param mixed $whole_input   "1" to include whole-congregation meetings.
	 * @param mixed $monthly_input "1" to include monthly meetings.
	 * @param mixed $turns_input   "1" to include meetings whose groups take turns.
	 * @return array<string,mixed> The bundle in the contract shape.
	 * @throws Domain_Error When the range is invalid or holds too many meetings.
	 */
	public static function bundle( mixed $from_input = null, mixed $to_input = null, mixed $whole_input = null, mixed $monthly_input = null, mixed $turns_input = null ): array {
		return Access::with_provisioning_lock(
			static function () use ( $from_input, $to_input, $whole_input, $monthly_input, $turns_input ): array {
				Security::require_fresh_cap( self::CAPABILITY );
				$today         = Input::today();
				[ $from, $to ] = self::range( $from_input, $to_input, $today );
				$group_ids     = Security::current_user_groups();
				$groups        = array() === $group_ids ? array() : Groups::active_labels( $group_ids, true );
				$group_ids     = array_map( static fn( array $group ): int => $group['id'], $groups );
				$visible       = self::flag( $whole_input ) ? array_merge( $group_ids, array( self::WHOLE_CONGREGATION ) ) : $group_ids;
				$arrangements  = self::arrangement_rows( $visible, self::MAX_ARRANGEMENTS + 1 );
				if ( count( $arrangements ) > self::MAX_ARRANGEMENTS ) {
					throw new Domain_Error( 'There are too many field service meeting arrangements to show.', 409, 'too_many_arrangements' );
				}
				$arrangements = self::with_rotations( $arrangements );
				$dated        = self::dated_rows( $from, $to, $visible, self::row_ids( $arrangements ), self::MAX_MEETINGS + 1 );
				if ( count( $dated ) > self::MAX_MEETINGS ) {
					throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
				}
				$foreign         = self::foreign_arrangements( $arrangements, $dated );
				$foreign_repeats = array_map( static fn( array $row ): string => Pattern::of( $row )['repeat'], $foreign );
				if ( ! self::flag( $monthly_input ) ) {
					[ $arrangements, $dated ] = self::without_monthly( $arrangements, $dated, $foreign_repeats );
				}
				$turns_asked              = self::flag( $turns_input );
				[ $arrangements, $dated ] = self::without_group_turns( $arrangements, $dated, $foreign, $turns_asked );
				$arrangements             = self::with_counted_turns( $arrangements, $to, true );
				$occurrences              = self::occurrences( $arrangements, $dated, $from, $to, $visible, $foreign_repeats );
				if ( count( $occurrences ) > self::MAX_MEETINGS ) {
					throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
				}
				$labels = array( self::WHOLE_CONGREGATION => self::WHOLE_CONGREGATION_NAME );
				foreach ( $groups as $group ) {
					$labels[ $group['id'] ] = $group['label'];
				}
				$labels       += self::turn_labels( $arrangements );
				$people        = self::conductor_people( $arrangements, $occurrences );
				$names         = self::participant_names( array_merge( self::conductor_ids( $arrangements ), self::conductor_ids( array_column( $occurrences, 'source' ) ), self::rotation_ids( $arrangements ) ) );
				$meeting_dates = array_values( array_unique( array_column( $occurrences, 'date' ) ) );
				sort( $meeting_dates );
				return array(
					'today'              => $today,
					'from'               => $from,
					'to'                 => $to,
					'canManageAllGroups' => Security::can_all_active_groups( self::CAPABILITY ),
					'groups'             => array_map(
						static fn( array $group ): array => array(
							'id'   => $group['id'],
							'name' => $group['label'],
						),
						$groups
					),
					'arrangements'       => array_map(
						static fn( array $row ): array => self::shape_arrangement( $row, $labels, $names ),
						$arrangements
					),
					'meetings'           => array_map(
						static fn( array $occurrence ): array => self::shape_meeting( $occurrence, $labels, $names, $people ),
						$occurrences
					),
					'candidates'         => self::candidates( $today, $group_ids, $meeting_dates ),
				) + (
					$turns_asked ? array(
						// The congregation's time of day: whether a meeting a form describes has begun today.
						'now'                 => current_datetime()->format( 'H:i' ),
						'groupTurnsSupported' => true,
					) : array()
				);
			}
		);
	}

	/**
	 * The meetings from $from to $to for the schedule PDF: what the caller's
	 * managing screen lists (the caller's active groups and the whole
	 * congregation, monthly meetings included), one row per meeting date in
	 * date, time and group order, cancelled dates included. An account with
	 * no active group is refused (403 group_scope_required), as that screen
	 * is: it does not get the whole congregation's meetings on their own.
	 *
	 * It never lists the past, whoever calls it: a $from before the
	 * congregation's today is raised to today, because earlier dates would be
	 * invented from the meetings as they are now. The Zoom links and location
	 * notes are never read. A conductor's name is left out for Cart
	 * Witnessing, when none is chosen and when he is away on that date, as on
	 * the Overview.
	 *
	 * Where groups take turns each date has its own group, whoever looks after
	 * it. A date whose turn moved on is nobody's: it has no group name, and
	 * notHeld says why.
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 * @return array{from:string,to:string,rows:list<array{date:string,type:string,groupName:string,startTime:string,locationLabel:string,cancelled:bool,conductorName:?string,notHeld?:string}>}
	 * @throws Domain_Error When the range is invalid or holds too many meetings.
	 */
	public static function for_export( string $from, string $to ): array {
		return Access::with_provisioning_lock(
			static function () use ( $from, $to ): array {
				Security::require_fresh_cap( self::CAPABILITY );
				$today = Input::today();
				$from  = self::date( $from, 'from' );
				if ( $from < $today ) {
					$from = $today;
				}
				[ $from, $to ] = self::range( $from, $to, $today );
				$group_ids     = Security::current_user_groups();
				$groups        = array() === $group_ids ? array() : Groups::active_labels( $group_ids, true );
				$visible       = array_merge( array_map( static fn( array $group ): int => $group['id'], $groups ), array( self::WHOLE_CONGREGATION ) );
				$arrangements  = self::arrangement_rows( $visible, self::MAX_ARRANGEMENTS + 1 );
				if ( count( $arrangements ) > self::MAX_ARRANGEMENTS ) {
					throw new Domain_Error( 'There are too many field service meeting arrangements to show.', 409, 'too_many_arrangements' );
				}
				$arrangements = self::with_rotations( $arrangements );
				$dated        = self::dated_rows( $from, $to, $visible, self::row_ids( $arrangements ), self::MAX_MEETINGS + 1 );
				if ( count( $dated ) > self::MAX_MEETINGS ) {
					throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
				}
				$arrangements = self::with_counted_turns( $arrangements, $to );
				$occurrences  = self::occurrences( $arrangements, $dated, $from, $to, $visible );
				if ( count( $occurrences ) > self::MAX_MEETINGS ) {
					throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
				}
				$labels = array( self::WHOLE_CONGREGATION => self::WHOLE_CONGREGATION_NAME );
				foreach ( $groups as $group ) {
					$labels[ $group['id'] ] = $group['label'];
				}
				$labels    += self::turn_labels( $arrangements );
				$people     = self::conductor_people( $arrangements, $occurrences );
				$conductors = array();
				foreach ( $occurrences as $index => $occurrence ) {
					$conductor            = self::conductor_of( $occurrence, $people );
					$conductors[ $index ] = $conductor['away'] ? null : $conductor['id'];
				}
				$names = self::participant_names( array_values( array_filter( $conductors, 'is_string' ) ) );
				$rows  = array();
				foreach ( $occurrences as $index => $occurrence ) {
					$source   = $occurrence['source'];
					$group_id = (int) $source['group_id'];
					$not_held = self::not_held( $occurrence );
					$rows[]   = array(
						'date'          => $occurrence['date'],
						'type'          => self::type_of( $occurrence['arrangement'] ?? $source ),
						'groupName'     => null === $not_held ? ( $labels[ $group_id ] ?? '' ) : '',
						'startTime'     => (string) $source['start_time'],
						'locationLabel' => (string) $source['location_label'],
						'cancelled'     => self::is_cancelled( $occurrence ),
						'conductorName' => null === $conductors[ $index ] ? null : ( $names[ $conductors[ $index ] ] ?? null ),
					) + ( null === $not_held ? array() : array( 'notHeld' => $not_held ) );
				}
				return array(
					'from' => $from,
					'to'   => $to,
					'rows' => $rows,
				);
			}
		);
	}

	/**
	 * Add a repeating arrangement, or change one (id and rowVersion given).
	 *
	 * An absent key keeps the stored value; conductorParticipantId, zoomUrl and
	 * locationNotes sent as null or empty clear it. A new arrangement with no
	 * type is Midweek and with no repeat is weekly, which is what apps before
	 * 0.59.0 send.
	 *
	 * With groupTurns, a list of 2 to 12 groups, the groups take turns from
	 * groupTurnsStartDate: only for Cart Witnessing, and with no one group. A
	 * list sent for a meeting that has one names its first turn too, because
	 * the stored first turn may have moved on since the form was opened. An
	 * empty list, or another type, ends the turns and needs the one group the
	 * meeting is for from then on.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> The saved arrangement.
	 */
	public static function save_arrangement( array $input ): array {
		Input::assert_exact_keys( $input, self::ARRANGEMENT_KEYS, 'arrangement' );
		return Access::with_provisioning_lock(
			static function () use ( $input ): array {
				Security::require_fresh_cap( self::CAPABILITY );
				$id  = self::optional_id( $input, 'id' );
				$id  = Db::transaction(
					static fn(): string => null === $id ? self::create_arrangement( $input ) : self::update_arrangement( $id, $input )
				);
				$row = self::with_rotation( self::arrangement_row( $id, false ) );
				if ( null === $row ) {
					throw new \RuntimeException( 'The saved field service meeting could not be read back.' );
				}
				$row      = self::with_counted_turns( array( $row ), Input::today(), true )[0];
				$group_id = (int) $row['group_id'];
				$labels   = array( $group_id => self::group_label( $group_id ) ) + self::turn_labels( array( $row ) );
				return self::shape_arrangement( $row, $labels, self::participant_names( array_merge( self::conductor_ids( array( $row ) ), self::rotation_ids( array( $row ) ) ) ) );
			}
		);
	}

	/**
	 * Retire a repeating arrangement: it and every dated change to it are removed.
	 * A date of it moved to another active group is that group's meeting, so
	 * the manager needs that group too.
	 *
	 * @param string              $id    Arrangement id.
	 * @param array<string,mixed> $input Request body with rowVersion.
	 */
	public static function retire_arrangement( string $id, array $input ): void {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'rowVersion' ), 'request' );
		$id = Input::id( $id, 'id' );
		Access::with_provisioning_lock(
			static function () use ( $wpdb, $id, $input ): void {
				Security::require_fresh_cap( self::CAPABILITY );
				Db::transaction(
					static function () use ( $wpdb, $id, $input ): void {
						$row = self::with_rotation( self::arrangement_row( $id, true ) );
						if ( null === $row ) {
							throw new Domain_Error( 'That field service meeting no longer exists.', 404, 'not_found' );
						}
						$group_id = (int) $row['group_id'];
						self::require_arrangement( $row );
						self::assert_row_version( $row, $input );
						self::require_dated_row_groups( $id, null );
						$told      = self::conductor_list( self::nullable_text( $row['conductor_participant_id'] ?? null ), self::rotation_of( $row ) );
						$stand_ins = self::stand_ins( self::conducted_dates( $id, Input::today() ), $row, $told );
						Db::clear_error();
						$removed = $wpdb->query(
							$wpdb->prepare(
								'DELETE FROM %i WHERE arrangement_id = %s',
								Tables::name( 'field_service_meeting_occurrences' ),
								$id
							)
						);
						Db::assert_write( false === $removed ? false : (int) $removed, 'The changed dates could not be removed.' );
						self::replace_rotation( $id, array() );
						self::replace_group_turns( $id, array() );
						Db::assert_write(
							$wpdb->delete( Tables::name( 'field_service_meeting_arrangements' ), array( 'id' => $id ), array( '%s' ) ),
							'The field service meeting could not be removed.'
						);
						Security::require_audit(
							'field_service_meeting.arrangement_retire',
							'field_service_meeting_arrangement',
							$id,
							$group_id,
							'success',
							array( 'removed' => (int) $removed )
						);
						self::queue_arrangement_retire_notifications( $row );
						self::queue_events( self::stand_in_events( $stand_ins, array() ) );
					}
				);
			}
		);
	}

	/**
	 * Save one date: change or cancel a date of a repeating meeting, add a
	 * one-off meeting, or change a stored dated row (overrideId and rowVersion).
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> The saved meeting.
	 */
	public static function save_date( array $input ): array {
		Input::assert_exact_keys( $input, self::DATE_KEYS, 'meeting date' );
		return Access::with_provisioning_lock(
			static function () use ( $input ): array {
				Security::require_fresh_cap( self::CAPABILITY );
				$override_id = self::optional_id( $input, 'overrideId' );
				$before      = null === $override_id ? null : self::dated_row( $override_id, false );
				$id          = Db::transaction(
					static fn(): string => null === $override_id ? self::create_date( $input ) : self::update_date( $override_id, $input )
				);
				// A date that was given back to whoever's turn it is may have nothing stored any more.
				$row   = self::dated_row( $id, false );
				$saved = $row ?? $before;
				if ( null === $saved ) {
					throw new \RuntimeException( 'The saved field service meeting could not be read back.' );
				}
				$group_id       = (int) $saved['group_id'];
				$date           = (string) $saved['occurrence_date'];
				$arrangement_id = self::nullable_text( $saved['arrangement_id'] ?? null );
				$arrangement    = null === $arrangement_id ? null : self::with_rotation( self::arrangement_row( $arrangement_id, false ) );
				$arrangements   = null === $arrangement ? array() : self::with_counted_turns( array( $arrangement ), $date );
				$labels         = array( $group_id => self::group_label( $group_id ) ) + self::turn_labels( $arrangements );
				// Whose turn the date is, where groups take turns.
				$occurrence = array() === $arrangements ? null : ( self::turn_occurrences( $arrangements[0], $date, $date )[0] ?? null );
				if ( null === $row && null === $occurrence ) {
					throw new \RuntimeException( 'The saved field service meeting could not be read back.' );
				}
				$occurrence = $occurrence ?? array(
					'date'          => $date,
					'arrangementId' => $arrangement_id,
					'row'           => $row,
					'source'        => $saved,
					'arrangement'   => $arrangement,
					'repeat'        => null === $arrangement ? self::REPEAT_ONCE : Pattern::of( $arrangement )['repeat'],
					'groupTurn'     => null,
				);
				return self::shape_meeting(
					$occurrence,
					$labels,
					self::participant_names( array_merge( self::conductor_ids( array( $saved ) ), self::rotation_ids( $arrangements ) ) ),
					self::conductor_people( $arrangements, array( $occurrence ) )
				);
			}
		);
	}

	/**
	 * Remove a stored dated row: a repeating meeting's date comes back as it
	 * was, and a one-off meeting is deleted. Bringing a repeating meeting back
	 * needs that meeting's group as well as the dated row's. Where groups take
	 * turns every later turn is counted anew, and a date that is over stays.
	 *
	 * @param string              $id    Dated row id (overrideId).
	 * @param array<string,mixed> $input Request body with rowVersion, and turnGroupId as in save_date().
	 */
	public static function remove_date( string $id, array $input ): void {
		global $wpdb;
		Input::assert_exact_keys( $input, self::REMOVE_DATE_KEYS, 'request' );
		$id = Input::id( $id, 'overrideId' );
		Access::with_provisioning_lock(
			static function () use ( $wpdb, $id, $input ): void {
				Security::require_fresh_cap( self::CAPABILITY );
				Db::transaction(
					static function () use ( $wpdb, $id, $input ): void {
						$row = self::dated_row( $id, true );
						if ( null === $row ) {
							self::refuse_older_list( $input );
							throw new Domain_Error( 'That meeting date no longer exists.', 404, 'not_found' );
						}
						$group_id       = (int) $row['group_id'];
						$arrangement_id = self::nullable_text( $row['arrangement_id'] ?? null );
						$arrangement    = null === $arrangement_id ? null : self::with_rotation( self::arrangement_row( $arrangement_id, false ) );
						self::require_date( $group_id, $arrangement );
						self::assert_row_version( $row, $input );
						if ( null !== $arrangement ) {
							self::require_active_groups( array( (int) $arrangement['group_id'] ) );
							if ( self::groups_take_turns( $arrangement ) ) {
								$arrangement = self::rolled_forward( $arrangement );
								self::assert_turn_date( $input, $arrangement, (string) $row['occurrence_date'] );
							}
						}
						self::assert_turn_seen( $input, $arrangement, (string) $row['occurrence_date'] );
						Db::assert_write(
							$wpdb->delete( Tables::name( 'field_service_meeting_occurrences' ), array( 'id' => $id ), array( '%s' ) ),
							'The meeting date could not be removed.'
						);
						Security::require_audit(
							'field_service_meeting.date_remove',
							'field_service_meeting_date',
							$id,
							$group_id,
							'success',
							array( 'period' => (string) $row['occurrence_date'] )
						);
						$old_type      = self::type_of( $row );
						$old_status    = (string) ( $row['status'] ?? self::STATUS_SCHEDULED );
						$old_conductor = ( self::TYPE_CART === $old_type || self::STATUS_CANCELLED === $old_status )
							? null
							: self::nullable_text( $row['conductor_participant_id'] ?? null );
						$date          = (string) $row['occurrence_date'];
						$new_type      = null !== $arrangement ? self::type_of( $arrangement ) : $old_type;
						$new_conductor = ( null !== $arrangement && self::TYPE_CART !== $new_type )
							? self::conductor_on( $arrangement, $date )
							: null;
						self::queue_date_diff_notifications(
							$old_conductor,
							$date,
							$group_id,
							$old_type,
							$new_conductor,
							$date,
							null !== $arrangement ? (int) $arrangement['group_id'] : $group_id,
							$new_type
						);
					}
				);
			}
		);
	}

	/**
	 * One group's meetings for a publisher's Overview, with the whole
	 * congregation's: from the congregation's today for OVERVIEW_DAYS days,
	 * scheduled and cancelled, in date and time order, at most
	 * OVERVIEW_MAX_MEETINGS. A date whose conductor is away shows no
	 * conductor. Monthly meetings are listed like any other date, for every
	 * app version. youConduct is true when the brother conducting that date is
	 * the publisher himself, by a dated change too. The caller has authorized
	 * the publisher; every read here is bounded.
	 *
	 * Since plugin 0.1.312 the publisher also gets the meetings of other
	 * groups he conducts, unless he is away that day, and the ones he conducts
	 * are kept first when there are too many. Each of those that takes place
	 * and has not started yet carries noticeTarget: what "I can't make it"
	 * names (Assignment_Notices). It is null on every other meeting.
	 *
	 * Where groups take turns a date is shown only to the group that goes, a
	 * date cancelled by hand as cancelled to that same group, and one skipped
	 * by itself to nobody.
	 *
	 * @param int    $group_id       The publisher's group.
	 * @param string $today          The congregation's today (Y-m-d).
	 * @param string $participant_id The publisher the list is for.
	 * @return list<array<string,mixed>> Overview items in the contract shape.
	 */
	public static function overview_for_group( int $group_id, string $today, string $participant_id ): array {
		$today        = (string) Input::date( $today, 'today' );
		$to           = self::add_days( $today, self::OVERVIEW_DAYS - 1 );
		$group_ids    = $group_id > 0 ? array( $group_id, self::WHOLE_CONGREGATION ) : array( self::WHOLE_CONGREGATION );
		$read_ids     = self::every_group( $group_ids );
		$arrangements = self::with_counted_turns( self::with_rotations( self::arrangement_rows( $read_ids, self::MAX_ARRANGEMENTS ) ), $to );
		$dated        = self::dated_rows( $today, $to, $read_ids, self::row_ids( $arrangements ), self::OVERVIEW_ROWS );
		$visible      = array_fill_keys( $group_ids, true );
		$own          = array();
		$others       = array();
		$occurrences  = self::occurrences( $arrangements, $dated, $today, $to, $read_ids );
		$people       = self::conductor_people( $arrangements, $occurrences );
		foreach ( $occurrences as $index => $occurrence ) {
			if ( Group_Turns::SPECIAL_WEEK === ( $occurrence['groupTurn']['skipped'] ?? null ) ) {
				continue;
			}
			$conductor = self::conductor_of( $occurrence, $people );
			if ( $conductor['id'] === $participant_id && ! $conductor['away'] ) {
				$own[ $index ] = $occurrence;
			} elseif ( isset( $visible[ (int) $occurrence['source']['group_id'] ] ) ) {
				$others[ $index ] = $occurrence;
			}
		}
		// The brother's own meetings first, then back in date order.
		$kept = array_slice( $own + $others, 0, self::OVERVIEW_MAX_MEETINGS, true );
		ksort( $kept );
		if ( array() === $kept ) {
			return array();
		}
		$labels = array();
		foreach ( $kept as $occurrence ) {
			$meeting_group            = (int) $occurrence['source']['group_id'];
			$labels[ $meeting_group ] = $labels[ $meeting_group ] ?? self::group_label( $meeting_group );
		}
		$names = self::participant_names( array_merge( self::conductor_ids( array_column( $kept, 'source' ) ), self::rotation_ids( $arrangements ) ) );
		$out   = array();
		foreach ( $kept as $index => $occurrence ) {
			$meeting = self::shape_meeting( $occurrence, $labels, $names, $people );
			$away    = true === $meeting['conductorAway'];
			$out[]   = array(
				'key'           => $meeting['key'],
				'date'          => $meeting['date'],
				'status'        => $meeting['status'],
				'groupName'     => $meeting['groupName'],
				'startTime'     => $meeting['startTime'],
				'locationLabel' => $meeting['locationLabel'],
				'conductorName' => $away ? null : $meeting['conductorName'],
				// Since plugin 0.1.310; the conductor's id itself is never sent.
				'youConduct'    => ! $away && null !== $meeting['conductorParticipantId'] && $participant_id === $meeting['conductorParticipantId'],
				'zoomUrl'       => $meeting['zoomUrl'],
				'locationNotes' => $meeting['locationNotes'],
				'type'          => $meeting['type'],
				'noticeTarget'  => isset( $own[ $index ] ) && ! $meeting['started'] && self::STATUS_SCHEDULED === $meeting['status']
					? self::notice_target( $occurrence )
					: null,
			);
		}
		return $out;
	}

	/**
	 * Who conducts each meeting from $from to $to now, in every active group
	 * and the whole congregation, for the "I can't make it" notices
	 * (Assignment_Notices): keyed by what such a notice names. A meeting with
	 * no conductor has participantId ''. No name, place or Zoom link is read,
	 * and no permission is asked: the caller decides who may know.
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 * @return array<string,array{participantId:string,cancelled:bool,groupId:int,startTime:string}>
	 * @throws Domain_Error When the range is invalid.
	 */
	public static function conductors_between( string $from, string $to ): array {
		$from         = self::date( $from, 'from' );
		$to           = self::date( $to, 'to' );
		$group_ids    = self::every_group( array( self::WHOLE_CONGREGATION ) );
		$arrangements = self::with_counted_turns( self::with_rotations( self::arrangement_rows( $group_ids, self::MAX_ARRANGEMENTS ) ), $to );
		$dated        = self::dated_rows( $from, $to, $group_ids, self::row_ids( $arrangements ), self::MAX_MEETINGS );
		$out          = array();
		foreach ( self::occurrences( $arrangements, $dated, $from, $to, $group_ids ) as $occurrence ) {
			$out[ self::notice_target( $occurrence ) ] = array(
				'participantId' => (string) self::conductor_of( $occurrence, array() )['id'],
				'cancelled'     => self::is_cancelled( $occurrence ),
				'groupId'       => (int) $occurrence['source']['group_id'],
				'startTime'     => (string) $occurrence['source']['start_time'],
			);
		}
		return $out;
	}

	/**
	 * What a notice about a meeting calls it, for the people who answer it.
	 *
	 * @param int    $group_id   Meeting's group (0 is the whole congregation).
	 * @param string $start_time HH:MM start time.
	 */
	public static function notice_label( int $group_id, string $start_time ): string {
		$group = self::group_label( $group_id );
		return 'Field service meeting' . ( '' === $group ? '' : ' — ' . $group ) . ( '' === $start_time ? '' : ', ' . $start_time );
	}

	/**
	 * What an "I can't make it" notice calls one meeting: fsm:{id}:{date},
	 * with the repeating meeting's id, or a one-off's own. The date is always
	 * there, so a one-off moved to another day is another meeting to its
	 * conductor, and a notice about the old day no longer applies.
	 *
	 * @param array<string,mixed> $occurrence Meeting from occurrences().
	 */
	private static function notice_target( array $occurrence ): string {
		return 'fsm:' . (string) ( $occurrence['arrangementId'] ?? $occurrence['row']['id'] ?? '' ) . ':' . $occurrence['date'];
	}

	/**
	 * Some groups with every active group added.
	 *
	 * @param int[] $group_ids Groups to start with.
	 * @phpstan-param list<int> $group_ids
	 * @return list<int>
	 */
	private static function every_group( array $group_ids ): array {
		return array_values( array_unique( array_merge( $group_ids, array_map( 'intval', Access::verified_active_group_ids() ) ) ) );
	}

	/**
	 * When some groups have Cart Witnessing, cancelled dates left out, so a
	 * public witnessing shift for a group can say that it has one then. Where
	 * groups take turns a date is the group's that goes, and a skipped date is
	 * nobody's.
	 *
	 * @param int[]  $group_ids Groups to read.
	 * @param string $from      First date (Y-m-d).
	 * @param string $to        Last date (Y-m-d).
	 * @phpstan-param list<int> $group_ids
	 * @return list<array{groupId:int,date:string,startTime:string,locationLabel:string}> In date and time order.
	 */
	public static function cart_meetings_for_groups( array $group_ids, string $from, string $to ): array {
		$asked = array_fill_keys( $group_ids, true );
		if ( array() === $asked ) {
			return array();
		}
		// A meeting whose groups take turns is group 0, and only such a cart meeting is.
		$read_ids     = array_values( array_unique( array_merge( $group_ids, array( self::WHOLE_CONGREGATION ) ) ) );
		$arrangements = array_values(
			array_filter(
				self::arrangement_rows( $read_ids, self::MAX_ARRANGEMENTS ),
				static fn( array $row ): bool => isset( $asked[ (int) $row['group_id'] ] ) || self::groups_take_turns( $row )
			)
		);
		$arrangements = self::with_counted_turns( self::with_group_turns( $arrangements ), $to );
		$dated        = self::dated_rows( $from, $to, $group_ids, self::row_ids( $arrangements ), self::MAX_MEETINGS );
		$out          = array();
		foreach ( self::occurrences( $arrangements, $dated, $from, $to, $read_ids ) as $occurrence ) {
			if (
				self::TYPE_CART !== self::occurrence_type( $occurrence )
				|| self::is_cancelled( $occurrence )
				|| ! isset( $asked[ (int) $occurrence['source']['group_id'] ] )
			) {
				continue;
			}
			$out[] = array(
				'groupId'       => (int) $occurrence['source']['group_id'],
				'date'          => $occurrence['date'],
				'startTime'     => (string) $occurrence['source']['start_time'],
				'locationLabel' => (string) $occurrence['source']['location_label'],
			);
		}
		return $out;
	}

	/**
	 * Insert a new arrangement inside the caller's transaction.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return string The new arrangement id.
	 * @throws Domain_Error When a required value is missing or the limit is reached.
	 */
	private static function create_arrangement( array $input ): string {
		global $wpdb;
		if ( array_key_exists( 'rowVersion', $input ) && null !== $input['rowVersion'] ) {
			throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
		}
		$type     = array_key_exists( 'type', $input ) ? self::type( $input['type'] ) : self::TYPE_MIDWEEK;
		$list     = self::group_turns_input( $input, null );
		$turning  = self::turns_after_save( $list, $type, null );
		$group_id = self::group_after_save( $input, $list, $turning, $type, null );
		$pattern  = self::pattern_input( $input, null );
		$start    = self::start_time( $input['startTime'] ?? null );
		$location = self::location_label( $input['locationLabel'] ?? null );
		$plan     = self::conductor_plan( $input, null, $pattern, $type );
		$details  = array(
			'zoomUrl'       => self::zoom_url( $input['zoomUrl'] ?? null ),
			'locationNotes' => self::location_notes( $input['locationNotes'] ?? null ),
		);
		if ( null !== $plan['conductor'] ) {
			self::assert_conductor( $plan['conductor'], Pattern::next_on_or_after( $pattern, Input::today() ) );
		}
		self::assert_rotation( $plan, $pattern );
		if ( self::active_arrangement_count() >= self::MAX_ARRANGEMENTS ) {
			throw new Domain_Error( 'The congregation already has the most field service meetings this can keep. Retire one first.', 409, 'too_many_arrangements' );
		}
		$turns = $turning ? self::turns_to_store( $input, $list ?? array(), null, $pattern, $start ) : null;
		$id    = Input::uuid();
		$now   = Input::now();
		$user  = self::actor();
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'field_service_meeting_arrangements' ),
				array(
					'id'                       => $id,
					'group_id'                 => $group_id,
					'weekday'                  => $pattern['weekday'],
					'meeting_type'             => $type,
					'repeat_kind'              => $pattern['repeat'],
					'month_week'               => $pattern['monthWeek'],
					'start_time'               => $start,
					'location_label'           => $location,
					'details_encrypted'        => self::encrypt_details( $details, $id ),
					'conductor_participant_id' => $plan['conductor'],
					'rotation_start_date'      => $plan['start'],
					'row_version'              => 1,
					'created_by'               => $user,
					'updated_by'               => $user,
					'created_at'               => $now,
					'updated_at'               => $now,
				) + ( null === $turns ? array() : array( 'group_turns_start_date' => $turns['startDate'] ) )
			),
			'The field service meeting could not be saved.'
		);
		self::replace_rotation( $id, $plan['rotation'] );
		if ( null !== $turns ) {
			self::replace_group_turns( $id, $turns['groups'] );
		}
		Security::require_audit(
			'field_service_meeting.arrangement_create',
			'field_service_meeting_arrangement',
			$id,
			$group_id,
			'success',
			array(
				'rotationSize' => count( $plan['rotation'] ),
				'kind'         => $pattern['repeat'],
			) + ( null === $turns ? array() : array( 'group_count' => count( $turns['groups'] ) ) )
		);
		if ( self::TYPE_CART !== $type ) {
			$recipients = self::conductor_list( $plan['conductor'], $plan['rotation'] );
			$label      = self::meeting_notification_label( $group_id, $type );
			$context    = self::arrangement_context_text( $pattern, $start );
			$events     = array();
			foreach ( $recipients as $pid ) {
				$events[] = array(
					'recipientId'    => $pid,
					'kind'           => 'assignment_assigned',
					'category'       => 'field_service_meeting',
					'label'          => $label,
					'occurrenceDate' => null,
					'previousDate'   => null,
					'context'        => $context,
				);
			}
			self::queue_events( $events );
		}
		return $id;
	}

	/**
	 * Change a stored arrangement inside the caller's transaction.
	 *
	 * @param string              $id    Arrangement id.
	 * @param array<string,mixed> $input Request body.
	 * @return string The arrangement id.
	 * @throws Domain_Error When the arrangement is gone, stale, or a value is invalid.
	 */
	private static function update_arrangement( string $id, array $input ): string {
		global $wpdb;
		$row = self::with_rotation( self::arrangement_row( $id, true ) );
		if ( null === $row ) {
			throw new Domain_Error( 'That field service meeting no longer exists.', 404, 'not_found' );
		}
		$old_group = (int) $row['group_id'];
		self::require_arrangement( $row );
		self::assert_row_version( $row, $input );
		// The meeting's type after the save: the request's, else the stored
		// one, so a save with no type key is held to a cart meeting's rules.
		$old_type  = self::type_of( $row );
		$type      = array_key_exists( 'type', $input ) ? self::type( $input['type'] ) : $old_type;
		$had_turns = self::groups_take_turns( $row );
		$list      = self::group_turns_input( $input, $row );
		$turning   = self::turns_after_save( $list, $type, $row );
		$group_id  = self::group_after_save( $input, $list, $turning, $type, $row );

		$old_pattern = Pattern::of( $row );
		$pattern     = self::pattern_input( $input, $row );
		$data        = array( 'group_id' => $group_id );
		if ( array_key_exists( 'weekday', $input ) ) {
			$data['weekday'] = $pattern['weekday'];
		}
		if ( array_key_exists( 'repeat', $input ) || array_key_exists( 'monthWeek', $input ) ) {
			$data['repeat_kind'] = $pattern['repeat'];
			$data['month_week']  = $pattern['monthWeek'];
		}
		if ( array_key_exists( 'type', $input ) ) {
			$data['meeting_type'] = $type;
		}
		if ( array_key_exists( 'startTime', $input ) ) {
			$data['start_time'] = self::start_time( $input['startTime'] );
		}
		if ( array_key_exists( 'locationLabel', $input ) ) {
			$data['location_label'] = self::location_label( $input['locationLabel'] );
		}
		// The weekday itself decides which stored dates go; any change of the
		// pattern (weekday, repeat or week of the month) moves the next
		// meeting, so the conductor and the rotation are looked at again.
		$weekday_change = $pattern['weekday'] !== $old_pattern['weekday'];
		$pattern_change = ! Pattern::same( $old_pattern, $pattern );
		$plan           = self::conductor_plan( $input, $row, $pattern, $type );
		$old_time       = (string) $row['start_time'];
		if ( ! $plan['set'] && $pattern_change && array() !== $plan['rotation'] ) {
			// The list turns so the brother due next on the old pattern stays next.
			$plan = self::turned_rotation( $plan, self::rotation_of( $row ), $old_pattern, $old_time, $pattern, (string) ( $data['start_time'] ?? $old_time ) );
		} elseif ( $plan['set'] && array() !== $plan['rotation'] ) {
			$plan = self::continued_rotation( $plan, $row, $pattern, $pattern_change, (string) ( $data['start_time'] ?? $old_time ) );
		}
		$conductor        = $plan['conductor'];
		$stored_rotation  = self::rotation_of( $row );
		$rotation_changed = $stored_rotation !== $plan['rotation'] || self::nullable_text( $row['rotation_start_date'] ?? null ) !== $plan['start'];
		if ( $plan['set'] || $rotation_changed ) {
			$data['conductor_participant_id'] = $conductor;
			$data['rotation_start_date']      = $plan['start'];
		}
		if ( null !== $conductor && ( $pattern_change || self::nullable_text( $row['conductor_participant_id'] ?? null ) !== $conductor ) ) {
			self::assert_conductor( $conductor, Pattern::next_on_or_after( $pattern, Input::today() ) );
		}
		if ( $rotation_changed || $pattern_change ) {
			self::assert_rotation( $plan, $pattern );
		}
		$details = null;
		if ( array_key_exists( 'zoomUrl', $input ) || array_key_exists( 'locationNotes', $input ) ) {
			$changed                   = self::changed_details( $row, $input );
			$details                   = $changed['changed'] ? $changed['details'] : null;
			$data['details_encrypted'] = self::encrypt_details( $changed['details'], $id );
		}
		$turns = $turning ? self::turns_to_store( $input, $list ?? array(), $row, $pattern, (string) ( $data['start_time'] ?? $old_time ) ) : null;
		if ( $turning || $had_turns ) {
			$data['group_turns_start_date'] = $turns['startDate'] ?? null;
		}
		$data['row_version'] = self::next_row_version( $row );
		$data['updated_by']  = self::actor();
		$data['updated_at']  = Input::now();
		Db::assert_write(
			$wpdb->update( Tables::name( 'field_service_meeting_arrangements' ), $data, array( 'id' => $id ) ),
			'The field service meeting could not be saved.'
		);
		if ( $plan['rotation'] !== $stored_rotation ) {
			self::replace_rotation( $id, $plan['rotation'] );
		}
		if ( self::group_turns_of( $row ) !== ( $turns['groups'] ?? array() ) ) {
			self::replace_group_turns( $id, $turns['groups'] ?? array() );
		}

		// Changes stored for coming dates follow the meeting: they move with it
		// to its new group, take over what they did not change themselves, and
		// no longer fit a new weekday (another group's meeting among them needs
		// that group too). When the weekday
		// stays but the repeat or the week of the month changes, only the
		// stored dates that are no longer dates of the meeting go: a date the
		// manager cancelled or changed, and that still fits, stays so.
		$today          = Input::today();
		$after          = array_merge( $row, $data, array( '_rotation' => $plan['rotation'] ) );
		$old_recipients = self::TYPE_CART === $old_type
			? array()
			: self::conductor_list( self::nullable_text( $row['conductor_participant_id'] ?? null ), $stored_rotation );
		$old_dates      = self::conducted_dates( $id, $today );
		if ( $had_turns && ! $turning ) {
			self::end_turns_on_dates( $id, $group_id, (string) $data['updated_at'] );
		}
		if ( $weekday_change ) {
			self::require_dated_row_groups( $id, $today );
			Db::clear_error();
			$result = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE arrangement_id = %s AND occurrence_date >= %s',
					Tables::name( 'field_service_meeting_occurrences' ),
					$id,
					$today
				)
			);
			Db::assert_write( false === $result ? false : (int) $result, 'The changed dates could not be updated.' );
		} else {
			if ( $pattern_change ) {
				self::require_dated_row_groups( $id, $today );
				self::remove_dates_off_pattern( $id, $today, $pattern );
			}
			if ( $group_id !== $old_group && ! $had_turns ) {
				Db::clear_error();
				$result = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET group_id = %d, row_version = row_version + 1, updated_at = %s WHERE arrangement_id = %s AND group_id = %d AND occurrence_date >= %s',
						Tables::name( 'field_service_meeting_occurrences' ),
						$group_id,
						(string) $data['updated_at'],
						$id,
						$old_group,
						$today
					)
				);
				Db::assert_write( false === $result ? false : (int) $result, 'The changed dates could not be updated.' );
			}
			self::follow_repeating_meeting( $id, $today, $row, $after, $details, $rotation_changed );
		}
		if ( $turning && ! $had_turns ) {
			self::start_turns_on_dates( $id, $today );
		}
		if ( $type !== $old_type ) {
			self::retype_stored_dates( $id, $today, $type, (string) $data['updated_at'], $turning );
		}
		Security::require_audit(
			'field_service_meeting.arrangement_update',
			'field_service_meeting_arrangement',
			$id,
			$group_id,
			'success',
			array(
				'fromGroupId'  => $old_group,
				'rotationSize' => count( $plan['rotation'] ),
				'kind'         => $pattern['repeat'],
			) + ( null === $turns ? array() : array( 'group_count' => count( $turns['groups'] ) ) )
		);
		$new_time       = (string) ( $data['start_time'] ?? $old_time );
		$new_conductor  = ( $plan['set'] || $rotation_changed ) ? $conductor : self::nullable_text( $row['conductor_participant_id'] ?? null );
		$new_recipients = self::TYPE_CART === $type
			? array()
			: self::conductor_list( $new_conductor, $plan['rotation'] );
		$old_label      = self::meeting_notification_label( $old_group, $old_type );
		$new_label      = self::meeting_notification_label( $group_id, $type );
		$old_ctx        = self::arrangement_context_text( $old_pattern, $old_time );
		$new_ctx        = self::arrangement_context_text( $pattern, $new_time );
		$events         = array();
		foreach ( array_diff( $old_recipients, $new_recipients ) as $pid ) {
			$events[] = array(
				'recipientId'    => $pid,
				'kind'           => 'assignment_removed',
				'category'       => 'field_service_meeting',
				'label'          => $old_label,
				'occurrenceDate' => null,
				'previousDate'   => null,
				'context'        => $old_ctx,
			);
		}
		foreach ( array_diff( $new_recipients, $old_recipients ) as $pid ) {
			$events[] = array(
				'recipientId'    => $pid,
				'kind'           => 'assignment_assigned',
				'category'       => 'field_service_meeting',
				'label'          => $new_label,
				'occurrenceDate' => null,
				'previousDate'   => null,
				'context'        => $new_ctx,
			);
		}
		if ( $pattern_change || $new_time !== $old_time ) {
			foreach ( array_intersect( $old_recipients, $new_recipients ) as $pid ) {
				$events[] = array(
					'recipientId'    => $pid,
					'kind'           => 'assignment_moved',
					'category'       => 'field_service_meeting',
					'label'          => $new_label,
					'occurrenceDate' => null,
					'previousDate'   => null,
					'context'        => $new_ctx,
				);
			}
		}
		if ( array() !== $old_dates ) {
			// Whoever stays one of the meeting's brothers has just been told what changed.
			$told      = array_values( array_intersect( $old_recipients, $new_recipients ) );
			$left      = array_values( array_diff( $old_recipients, $new_recipients ) );
			$new_dates = self::conducted_dates( $id, $today );
			$events    = array_merge( $events, self::stand_in_events( self::stand_ins( $old_dates, $row, $told ) + self::kept_dates( $old_dates, $new_dates, $left ), $new_dates, $left ) );
		}
		self::queue_events( $events );
		return $id;
	}

	/**
	 * Store a new dated row: a change to one date of a repeating meeting
	 * (arrangementId and date) or a one-off meeting. A date of a repeating
	 * meeting takes its meeting's type; a one-off has its own (Midweek when
	 * the request names none).
	 *
	 * Where groups take turns, group 0 is whoever's turn it is and another one
	 * is chosen for this date only. A date cancelled there moves the turn on to
	 * the next date unless the request says its group misses it
	 * (turnMovesOn false). turnGroupId, the group whose turn the person was
	 * shown, refuses a save from a list that no longer holds.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return string The new dated row id.
	 * @throws Domain_Error When a value is missing or invalid, or a change is already stored.
	 */
	private static function create_date( array $input ): string {
		global $wpdb;
		$date           = self::date( $input['date'] ?? null );
		$arrangement_id = self::optional_id( $input, 'arrangementId' );
		if ( array_key_exists( 'rowVersion', $input ) && null !== $input['rowVersion'] ) {
			// The client edits a stored change that is no longer there.
			throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
		}
		$base        = array();
		$arrangement = null;
		$turning     = false;
		if ( null !== $arrangement_id ) {
			$arrangement = self::with_rotation( self::arrangement_row( $arrangement_id, true ) );
			if ( null === $arrangement ) {
				self::refuse_older_list( $input );
				throw new Domain_Error( 'That field service meeting no longer exists.', 404, 'not_found' );
			}
			self::require_arrangement( $arrangement );
			// The same answer for both repeats: a client whose list is from
			// before the meeting's pattern changed reloads on it.
			if ( ! Pattern::is_occurrence( Pattern::of( $arrangement ), $date ) ) {
				self::refuse_older_list( $input );
				throw new Domain_Error( 'That date is not a day this meeting is held. Add a one-off meeting instead.', 400, 'invalid_weekday' );
			}
			$turning = self::groups_take_turns( $arrangement );
			if ( $turning ) {
				$arrangement = self::rolled_forward( $arrangement );
				self::assert_turn_date( $input, $arrangement, $date );
			}
			if ( null !== self::stored_change_id( $arrangement_id, $date ) ) {
				throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
			}
			// A rotating meeting's date starts from that date's brother.
			$base = array(
				'group_id'                 => (int) $arrangement['group_id'],
				'start_time'               => (string) $arrangement['start_time'],
				'location_label'           => (string) $arrangement['location_label'],
				'conductor_participant_id' => self::conductor_on( $arrangement, $date ),
				// The repeating meeting's own envelope is not touched, so details
				// that cannot be read start empty for this date instead of
				// refusing a cancellation.
				'details'                  => self::decrypt_details( $arrangement ),
			);
		}
		self::assert_turn_seen( $input, $arrangement, $date );
		$type     = self::date_type( $input, $arrangement, null );
		$status   = array_key_exists( 'status', $input ) ? self::status( $input['status'] ) : self::STATUS_SCHEDULED;
		$moves_on = self::turn_moves_on_input( $input, $turning );
		$group_id = array_key_exists( 'groupId', $input ) || array() === $base ? self::group_id( $input['groupId'] ?? null ) : (int) $base['group_id'];
		if ( ! $turning ) {
			self::assert_cart_group( $type, $group_id );
		}
		self::lock_meeting_group_for_write( $group_id );
		$start     = array_key_exists( 'startTime', $input ) || array() === $base ? self::start_time( $input['startTime'] ?? null ) : (string) $base['start_time'];
		$location  = array_key_exists( 'locationLabel', $input ) || array() === $base ? self::location_label( $input['locationLabel'] ?? null ) : (string) $base['location_label'];
		$conductor = array_key_exists( 'conductorParticipantId', $input ) || array() === $base ? self::conductor_id( $input['conductorParticipantId'] ?? null ) : $base['conductor_participant_id'];
		if ( self::TYPE_CART === $type ) {
			self::refuse_cart_conductor( $input );
			$conductor = null;
		}
		$details = array() === $base
			? array(
				'zoomUrl'       => self::zoom_url( $input['zoomUrl'] ?? null ),
				'locationNotes' => self::location_notes( $input['locationNotes'] ?? null ),
			)
			: self::apply_details( $base['details'], $input );
		// A one-off is all its own; a repeating meeting's date has changed
		// details when it differs from its meeting in anything but the status.
		$details_changed = array() === $base
			|| $group_id !== $base['group_id']
			|| $start !== $base['start_time']
			|| $location !== $base['location_label']
			|| $conductor !== $base['conductor_participant_id']
			|| $details !== $base['details'];
		if ( self::STATUS_SCHEDULED === $status && null !== $conductor ) {
			// A date that changes nothing still follows the rotation, which
			// flags an away brother instead of refusing the date.
			self::assert_conductor( $conductor, $date, $details_changed || ! self::rotates( $arrangement ?? array() ) );
		}
		$moves_on = $turning && self::STATUS_CANCELLED === $status && ( $moves_on ?? true );
		$id       = Input::uuid();
		$now      = Input::now();
		$user     = self::actor();
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'field_service_meeting_occurrences' ),
				array(
					'id'                       => $id,
					'arrangement_id'           => $arrangement_id,
					'occurrence_date'          => $date,
					'status'                   => $status,
					'details_changed'          => $details_changed ? 1 : 0,
					'meeting_type'             => $type,
					'group_id'                 => $group_id,
					'start_time'               => $start,
					'location_label'           => $location,
					'details_encrypted'        => self::encrypt_details( $details, $id ),
					'conductor_participant_id' => $conductor,
					'row_version'              => 1,
					'created_by'               => $user,
					'updated_by'               => $user,
					'created_at'               => $now,
					'updated_at'               => $now,
				) + ( $turning ? array( 'turn_moves_on' => $moves_on ? 1 : 0 ) : array() )
			),
			'The meeting date could not be saved.'
		);
		Security::require_audit(
			'field_service_meeting.date_create',
			'field_service_meeting_date',
			$id,
			$group_id,
			'success',
			array(
				'period'         => $date,
				'status'         => $status,
				'kind'           => null === $arrangement ? 'one_off' : Pattern::of( $arrangement )['repeat'],
				'detailsChanged' => $details_changed,
			) + self::turn_audit( $turning, $status, $moves_on )
		);
		$old_type      = null !== $arrangement ? self::type_of( $arrangement ) : $type;
		$old_conductor = ( null !== $arrangement && self::TYPE_CART !== $old_type )
			? self::conductor_on( $arrangement, $date )
			: null;
		$new_conductor = ( self::TYPE_CART !== $type && self::STATUS_SCHEDULED === $status ) ? $conductor : null;
		self::queue_date_diff_notifications(
			$old_conductor,
			$date,
			null !== $arrangement ? (int) $arrangement['group_id'] : $group_id,
			$old_type,
			$new_conductor,
			$date,
			$group_id,
			$type
		);
		return $id;
	}

	/**
	 * Change a stored dated row inside the caller's transaction.
	 *
	 * Where groups take turns, details_changed is worked out afresh from the
	 * meeting on each save. A date given back to whoever's turn it is, with
	 * nothing else of its own, is no longer stored: only in a special week it
	 * stays, because there a stored date is what holds the meeting.
	 *
	 * @param string              $id    Dated row id (overrideId).
	 * @param array<string,mixed> $input Request body.
	 * @return string The dated row id.
	 * @throws Domain_Error When the row is gone, stale, or a value is invalid.
	 */
	private static function update_date( string $id, array $input ): string {
		global $wpdb;
		$row = self::dated_row( $id, true );
		if ( null === $row ) {
			self::refuse_older_list( $input );
			throw new Domain_Error( 'That meeting date no longer exists.', 404, 'not_found' );
		}
		$old_group          = (int) $row['group_id'];
		$stored_arrangement = self::nullable_text( $row['arrangement_id'] ?? null );
		$arrangement        = null === $stored_arrangement ? null : self::with_rotation( self::arrangement_row( $stored_arrangement, false ) );
		$turning            = null !== $arrangement && self::groups_take_turns( $arrangement );
		self::require_date( $old_group, $arrangement );
		self::assert_row_version( $row, $input );
		if ( array_key_exists( 'arrangementId', $input ) && self::optional_id( $input, 'arrangementId' ) !== $stored_arrangement ) {
			throw new Domain_Error( 'This change belongs to another meeting. Refresh and try again.', 400, 'invalid_request' );
		}
		$date = (string) $row['occurrence_date'];
		if ( array_key_exists( 'date', $input ) ) {
			$requested = self::date( $input['date'] );
			if ( $requested !== $date && null !== $stored_arrangement ) {
				throw new Domain_Error( 'A repeating meeting keeps its date. Cancel this date and add a one-off meeting instead.', 400, 'invalid_request' );
			}
			$date = $requested;
		}
		$group_id = array_key_exists( 'groupId', $input ) ? self::group_id( $input['groupId'] ) : $old_group;
		// A date of a repeating meeting keeps its meeting's type; a one-off
		// has its own, which may be changed. The cart rules follow the type
		// after the save, whether or not the request names one.
		$type = self::date_type( $input, $arrangement, $row );
		if ( null !== $arrangement && $turning ) {
			$arrangement = self::rolled_forward( $arrangement );
			self::assert_turn_date( $input, $arrangement, $date );
		}
		self::assert_turn_seen( $input, $arrangement, $date );
		$moves_on = self::turn_moves_on_input( $input, $turning );
		if ( $turning ) {
			if ( ! array_key_exists( 'groupId', $input ) && self::WHOLE_CONGREGATION !== $group_id && array() === Groups::active_labels( array( $group_id ) ) ) {
				// A group that was chosen and is no longer active reads as whoever's turn it is.
				$group_id = self::WHOLE_CONGREGATION;
			}
		} else {
			self::assert_cart_group( $type, $group_id );
		}
		self::lock_meeting_group_for_write( $group_id );

		$data = array(
			'occurrence_date' => $date,
			'group_id'        => $group_id,
			'meeting_type'    => $type,
		);
		if ( array_key_exists( 'status', $input ) ) {
			$data['status'] = self::status( $input['status'] );
		}
		if ( array_key_exists( 'startTime', $input ) ) {
			$data['start_time'] = self::start_time( $input['startTime'] );
		}
		if ( array_key_exists( 'locationLabel', $input ) ) {
			$data['location_label'] = self::location_label( $input['locationLabel'] );
		}
		if ( array_key_exists( 'conductorParticipantId', $input ) ) {
			$data['conductor_participant_id'] = self::conductor_id( $input['conductorParticipantId'] );
		}
		if ( self::TYPE_CART === $type ) {
			// A conductor stored on a one-off goes when it becomes Cart Witnessing.
			self::refuse_cart_conductor( $input );
			$data['conductor_participant_id'] = null;
		}
		$stored_status = (string) $row['status'];
		$status        = (string) ( $data['status'] ?? $stored_status );
		// A date that changes nothing but its status shows its rotating
		// meeting's brother for that date, so it is compared with him.
		$follows_rotation = null !== $arrangement && self::TYPE_CART !== $type && 0 === (int) ( $row['details_changed'] ?? 0 ) && self::rotates( $arrangement );
		$stored_conductor = $follows_rotation && null !== $arrangement ? self::conductor_on( $arrangement, $date ) : self::nullable_text( $row['conductor_participant_id'] ?? null );
		if ( $follows_rotation && ! array_key_exists( 'conductor_participant_id', $data ) ) {
			$data['conductor_participant_id'] = $stored_conductor;
		}
		$conductor = array_key_exists( 'conductor_participant_id', $data ) ? $data['conductor_participant_id'] : $stored_conductor;
		// Once a date changes anything but its status it keeps that change
		// (restoring it saves status "scheduled"); a one-off always has.
		$details_changed = null === $stored_arrangement
			|| 1 === (int) ( $row['details_changed'] ?? 0 )
			|| $group_id !== $old_group
			|| $conductor !== $stored_conductor
			|| ( array_key_exists( 'start_time', $data ) && $data['start_time'] !== (string) $row['start_time'] )
			|| ( array_key_exists( 'location_label', $data ) && $data['location_label'] !== (string) $row['location_label'] );
		if ( array_key_exists( 'zoomUrl', $input ) || array_key_exists( 'locationNotes', $input ) ) {
			$changed                   = self::changed_details( $row, $input );
			$data['details_encrypted'] = self::encrypt_details( $changed['details'], $id );
			$details_changed           = $details_changed || $changed['changed'];
		}
		if (
			self::STATUS_SCHEDULED === $status
			&& null !== $conductor
			&& ( $conductor !== $stored_conductor || $date !== (string) $row['occurrence_date'] || $status !== $stored_status )
		) {
			self::assert_conductor( $conductor, $date, $details_changed || ! $follows_rotation );
		}
		if ( null !== $arrangement && $turning ) {
			$details_changed       = self::differs_from_meeting( array_merge( $row, $data ), $arrangement );
			$was_moving_on         = self::STATUS_CANCELLED !== $stored_status || 1 === (int) ( $row['turn_moves_on'] ?? 0 );
			$moves_on              = self::STATUS_CANCELLED === $status && ( $moves_on ?? $was_moving_on );
			$data['turn_moves_on'] = $moves_on ? 1 : 0;
		}
		$data['details_changed'] = $details_changed ? 1 : 0;
		$data['row_version']     = self::next_row_version( $row );
		$data['updated_by']      = self::actor();
		$data['updated_at']      = Input::now();
		if (
			null !== $arrangement
			&& $turning
			&& ! $details_changed
			&& 1 === (int) ( $row['details_changed'] ?? 0 )
			&& self::STATUS_SCHEDULED === $status
			&& ! self::in_special_week( $arrangement, $date )
		) {
			// Nothing of the change is left. A stored date is always held, so
			// keeping it would hold the meeting in the week of an assembly
			// that is entered later, which nobody asked for.
			Db::assert_write(
				$wpdb->delete( Tables::name( 'field_service_meeting_occurrences' ), array( 'id' => $id ), array( '%s' ) ),
				'The meeting date could not be saved.'
			);
		} else {
			Db::assert_write(
				$wpdb->update( Tables::name( 'field_service_meeting_occurrences' ), $data, array( 'id' => $id ) ),
				'The meeting date could not be saved.'
			);
		}
		Security::require_audit(
			'field_service_meeting.date_update',
			'field_service_meeting_date',
			$id,
			$group_id,
			'success',
			array(
				'period'         => $date,
				'status'         => $status,
				'fromGroupId'    => $old_group,
				'detailsChanged' => $details_changed,
			) + self::turn_audit( $turning, $status, true === $moves_on )
		);
		$old_date      = (string) $row['occurrence_date'];
		$old_type      = self::type_of( $row );
		$old_conductor = ( self::TYPE_CART === $old_type || self::STATUS_CANCELLED === $stored_status )
			? null
			: ( $follows_rotation && null !== $arrangement
				? self::conductor_on( $arrangement, $old_date )
				: self::nullable_text( $row['conductor_participant_id'] ?? null ) );
		$new_conductor = ( self::TYPE_CART === $type || self::STATUS_CANCELLED === $status ) ? null : $conductor;
		self::queue_date_diff_notifications(
			$old_conductor,
			$old_date,
			$old_group,
			$old_type,
			$new_conductor,
			$date,
			$group_id,
			$type
		);
		return $id;
	}

	/**
	 * Meetings in a range, before they are shaped: every date of each
	 * arrangement's pattern (or the change stored for it), then the stored
	 * dated rows that replace no generated date (one-offs, changes to another
	 * group's meeting, and a past date left from an earlier pattern). Only
	 * meetings of the given groups are kept, in date, time and group order.
	 *
	 * Where groups take turns the dates are the counted ones (_turns, from
	 * with_counted_turns()), kept when group 0 is asked for, whoever goes. A
	 * stored date of such a meeting that is none of them, because it is before
	 * the first turn, is not listed.
	 *
	 * Each meeting says how it repeats: "once" for a one-off, else its
	 * arrangement's repeat, read from the listed arrangements and, for a
	 * stored date whose arrangement is not listed, from $foreign_repeats
	 * (weekly when neither knows it).
	 *
	 * @param list<array<string,mixed>> $arrangements    Arrangement rows.
	 * @param list<array<string,mixed>> $dated           Dated rows in the range.
	 * @param string                    $from            First date.
	 * @param string                    $to              Last date.
	 * @param int[]                     $group_ids       Groups whose meetings are kept.
	 * @param array<string,string>      $foreign_repeats Repeat by arrangement id, for arrangements not listed.
	 * @phpstan-param list<int> $group_ids
	 * @return list<array<string,mixed>>
	 * @phpstan-return list<Occurrence>
	 */
	private static function occurrences( array $arrangements, array $dated, string $from, string $to, array $group_ids, array $foreign_repeats = array() ): array {
		$stored   = array();
		$out      = array();
		$patterns = array();
		$repeats  = $foreign_repeats;
		$turning  = array();
		foreach ( $arrangements as $arrangement ) {
			$pattern                                 = Pattern::of( $arrangement );
			$patterns[ (string) $arrangement['id'] ] = $pattern;
			$repeats[ (string) $arrangement['id'] ]  = $pattern['repeat'];
			if ( self::groups_take_turns( $arrangement ) ) {
				$turning[ (string) $arrangement['id'] ] = true;
			}
		}
		foreach ( $dated as $row ) {
			$arrangement_id = self::nullable_text( $row['arrangement_id'] ?? null );
			if ( null === $arrangement_id ) {
				$out[] = array(
					'date'          => (string) $row['occurrence_date'],
					'arrangementId' => null,
					'row'           => $row,
					'source'        => $row,
					'arrangement'   => null,
					'repeat'        => self::REPEAT_ONCE,
					'groupTurn'     => null,
				);
				continue;
			}
			if ( ! isset( $turning[ $arrangement_id ] ) ) {
				$stored[ $arrangement_id . '|' . (string) $row['occurrence_date'] ] = $row;
			}
		}
		foreach ( $arrangements as $arrangement ) {
			$arrangement_id = (string) $arrangement['id'];
			if ( isset( $turning[ $arrangement_id ] ) ) {
				$out = array_merge( $out, self::turn_occurrences( $arrangement, $from, $to ) );
				continue;
			}
			foreach ( Pattern::between( $patterns[ $arrangement_id ], $from, $to ) as $date ) {
				$key   = $arrangement_id . '|' . $date;
				$row   = $stored[ $key ] ?? null;
				$out[] = array(
					'date'          => $date,
					'arrangementId' => $arrangement_id,
					'row'           => $row,
					'source'        => $row ?? $arrangement,
					'arrangement'   => $arrangement,
					'repeat'        => $repeats[ $arrangement_id ],
					'groupTurn'     => null,
				);
				unset( $stored[ $key ] );
			}
		}
		foreach ( $stored as $row ) {
			$out[] = array(
				'date'          => (string) $row['occurrence_date'],
				'arrangementId' => (string) $row['arrangement_id'],
				'row'           => $row,
				'source'        => $row,
				'arrangement'   => null,
				'repeat'        => $repeats[ (string) $row['arrangement_id'] ] ?? Pattern::WEEKLY,
				'groupTurn'     => null,
			);
		}
		$visible = array_fill_keys( $group_ids, true );
		$out     = array_values(
			array_filter(
				$out,
				static fn( array $occurrence ): bool => isset( $visible[ null === $occurrence['groupTurn'] ? (int) $occurrence['source']['group_id'] : self::WHOLE_CONGREGATION ] )
			)
		);
		usort(
			$out,
			static fn( array $left, array $right ): int => array( $left['date'], (string) $left['source']['start_time'], (int) $left['source']['group_id'], (string) ( $left['arrangementId'] ?? '' ), (string) ( $left['row']['id'] ?? '' ) )
				<=> array( $right['date'], (string) $right['source']['start_time'], (int) $right['source']['group_id'], (string) ( $right['arrangementId'] ?? '' ), (string) ( $right['row']['id'] ?? '' ) )
		);
		return $out;
	}

	/**
	 * One meeting in the contract shape. A repeating meeting's date with no
	 * change of its own, or one only cancelled, of a rotating meeting shows
	 * that date's brother (conductorFromRotation). conductorAway says whether
	 * the meeting's conductor, whoever he is, is away that day.
	 *
	 * Where groups take turns, groupId is who goes, or would have gone on a
	 * skipped date, and groupTurn says whose turn it is. A date skipped by
	 * itself reads as cancelled with nothing stored for it.
	 *
	 * @param array<string,mixed>               $occurrence Meeting before shaping.
	 * @param array<int,string>                 $labels     Group names by id.
	 * @param array<string,string>              $names      Conductor names by participant id.
	 * @param array<string,array<string,mixed>> $people     Conductors' rows by participant id.
	 * @phpstan-param Occurrence $occurrence
	 * @return array<string,mixed>
	 */
	private static function shape_meeting( array $occurrence, array $labels, array $names, array $people = array() ): array {
		$row           = $occurrence['row'];
		$source        = $occurrence['source'];
		$group_id      = (int) $source['group_id'];
		$chosen        = self::conductor_of( $occurrence, $people );
		$conductor     = $chosen['id'];
		$from_rotation = $chosen['fromRotation'];
		$away          = $chosen['away'];
		$details       = self::decrypt_details( $source );
		return array(
			'key'                    => null !== $occurrence['arrangementId'] ? $occurrence['arrangementId'] . '|' . $occurrence['date'] : (string) ( $row['id'] ?? '' ),
			'arrangementId'          => $occurrence['arrangementId'],
			'overrideId'             => null === $row ? null : (string) $row['id'],
			'rowVersion'             => null === $row ? null : (int) $row['row_version'],
			'date'                   => $occurrence['date'],
			'status'                 => self::is_cancelled( $occurrence ) ? self::STATUS_CANCELLED : (string) ( $row['status'] ?? self::STATUS_SCHEDULED ),
			'changed'                => null !== $row,
			'detailsChanged'         => null !== $row && ( null === $occurrence['arrangementId'] || 1 === (int) ( $row['details_changed'] ?? 0 ) ),
			'groupId'                => $group_id,
			'groupName'              => $labels[ $group_id ] ?? '',
			'startTime'              => (string) $source['start_time'],
			'locationLabel'          => (string) $source['location_label'],
			'conductorParticipantId' => $conductor,
			'conductorName'          => null === $conductor ? null : ( $names[ $conductor ] ?? null ),
			'conductorFromRotation'  => $from_rotation,
			'conductorAway'          => $away,
			'zoomUrl'                => $details['zoomUrl'],
			'locationNotes'          => $details['locationNotes'],
			'type'                   => self::occurrence_type( $occurrence ),
			'repeat'                 => $occurrence['repeat'],
			'started'                => self::has_started( $occurrence['date'], (string) $source['start_time'] ),
			'groupTurn'              => null === $occurrence['groupTurn'] ? null : array(
				'turnGroupId'   => $occurrence['groupTurn']['turnGroupId'],
				'turnGroupName' => $labels[ $occurrence['groupTurn']['turnGroupId'] ] ?? '',
				'chosen'        => $occurrence['groupTurn']['chosen'],
				'skipped'       => $occurrence['groupTurn']['skipped'],
				'movesOn'       => $occurrence['groupTurn']['movesOn'],
				'specialWeek'   => $occurrence['groupTurn']['specialWeek'],
				'events'        => $occurrence['groupTurn']['events'],
			),
		);
	}

	/**
	 * Whether a meeting is not held: cancelled by hand or, where groups take
	 * turns, also skipped by itself.
	 *
	 * @param array<string,mixed> $occurrence Meeting from occurrences().
	 * @phpstan-param Occurrence $occurrence
	 */
	private static function is_cancelled( array $occurrence ): bool {
		return null === $occurrence['groupTurn']
			? self::STATUS_CANCELLED === (string) ( $occurrence['row']['status'] ?? '' )
			: Group_Turns::NOT_SKIPPED !== $occurrence['groupTurn']['skipped'];
	}

	/**
	 * What the schedule PDF has for a date whose turn moved on, with the
	 * week's events when one of them cancels it, or null for any other date.
	 *
	 * @param array<string,mixed> $occurrence Meeting from occurrences().
	 * @phpstan-param Occurrence $occurrence
	 */
	private static function not_held( array $occurrence ): ?string {
		$turn = $occurrence['groupTurn'];
		if ( null === $turn || ! $turn['movesOn'] ) {
			return null;
		}
		return $turn['specialWeek'] ? sprintf( self::NOT_HELD_EVENT, implode( ', ', array_column( $turn['events'], 'label' ) ) ) : self::NOT_HELD;
	}

	/**
	 * When a repeating meeting starts on a date: at the time stored for that
	 * date, else at its own.
	 *
	 * @param array<string,mixed>      $arrangement Arrangement row.
	 * @param array<string,mixed>|null $date        The date's stored row, if it has one.
	 */
	private static function time_on( array $arrangement, ?array $date ): string {
		return (string) ( $date['start_time'] ?? $arrangement['start_time'] );
	}

	/**
	 * Whether a meeting has started, by the site's clock.
	 *
	 * @param string $date       Its date (Y-m-d).
	 * @param string $start_time Start time, H:i.
	 */
	private static function has_started( string $date, string $start_time ): bool {
		return current_datetime()->format( 'Y-m-d H:i' ) >= $date . ' ' . substr( $start_time, 0, 5 );
	}

	/**
	 * A meeting's type: its arrangement's when the arrangement is known, else
	 * the dated row's own (a one-off, or a stored date listed without its
	 * arrangement, which carries a copy of its meeting's type).
	 *
	 * @param array<string,mixed> $occurrence Meeting before shaping.
	 * @phpstan-param Occurrence $occurrence
	 */
	private static function occurrence_type( array $occurrence ): string {
		return self::type_of( $occurrence['arrangement'] ?? $occurrence['source'] );
	}

	/**
	 * Who conducts a meeting, by one rule for the bundle, the Overview and the
	 * schedule PDF, without reading the encrypted details. A repeating
	 * meeting's date with no change of its own, or one only cancelled, of a
	 * rotating meeting has the rotation's brother for that date
	 * (fromRotation); any other meeting has its stored conductor. Either way
	 * it says whether he is away that day (since plugin 0.1.312 also for a
	 * conductor who does not take turns). Cart Witnessing has none.
	 *
	 * @param array<string,mixed>               $occurrence Meeting before shaping.
	 * @param array<string,array<string,mixed>> $people     Conductors' rows by participant id.
	 * @phpstan-param Occurrence $occurrence
	 * @return array{id:?string,fromRotation:bool,away:bool}
	 */
	private static function conductor_of( array $occurrence, array $people ): array {
		$row         = $occurrence['row'];
		$arrangement = $occurrence['arrangement'];
		if ( self::TYPE_CART === self::occurrence_type( $occurrence ) ) {
			return array(
				'id'           => null,
				'fromRotation' => false,
				'away'         => false,
			);
		}
		$from_rotation = null !== $arrangement && self::rotates( $arrangement ) && ( null === $row || 0 === (int) ( $row['details_changed'] ?? 0 ) );
		$conductor     = $from_rotation && null !== $arrangement ? self::conductor_on( $arrangement, $occurrence['date'] ) : self::nullable_text( $occurrence['source']['conductor_participant_id'] ?? null );
		return array(
			'id'           => $conductor,
			'fromRotation' => $from_rotation,
			'away'         => null !== $conductor && self::away_on( $people[ $conductor ] ?? null, $occurrence['date'] ),
		);
	}

	/**
	 * One arrangement in the contract shape. One whose groups take turns has
	 * them in order with its next dates, whatever range was asked for.
	 *
	 * @param array<string,mixed>  $row    Arrangement row.
	 * @param array<int,string>    $labels Group names by id.
	 * @param array<string,string> $names  Conductor names by participant id.
	 * @return array<string,mixed>
	 */
	private static function shape_arrangement( array $row, array $labels, array $names ): array {
		$group_id  = (int) $row['group_id'];
		$type      = self::type_of( $row );
		$pattern   = Pattern::of( $row );
		$cart      = self::TYPE_CART === $type;
		$conductor = $cart ? null : self::nullable_text( $row['conductor_participant_id'] ?? null );
		$details   = self::decrypt_details( $row );
		$turning   = self::groups_take_turns( $row );
		return array(
			'id'                     => (string) $row['id'],
			'rowVersion'             => (int) $row['row_version'],
			'groupId'                => $group_id,
			'groupName'              => $turning ? self::GROUP_TURNS_NAME : ( $labels[ $group_id ] ?? '' ),
			'weekday'                => (int) $row['weekday'],
			'startTime'              => (string) $row['start_time'],
			'locationLabel'          => (string) $row['location_label'],
			'conductorParticipantId' => $conductor,
			'conductorName'          => null === $conductor ? null : ( $names[ $conductor ] ?? null ),
			'conductorRotation'      => array_map(
				static fn( string $participant_id ): array => array(
					'participantId' => $participant_id,
					'name'          => $names[ $participant_id ] ?? null,
				),
				$cart ? array() : self::rotation_of( $row )
			),
			'rotationStartDate'      => ! $cart && self::rotates( $row ) ? self::nullable_text( $row['rotation_start_date'] ?? null ) : null,
			'zoomUrl'                => $details['zoomUrl'],
			'locationNotes'          => $details['locationNotes'],
			'type'                   => $type,
			'repeat'                 => $pattern['repeat'],
			'monthWeek'              => Pattern::MONTHLY === $pattern['repeat'] ? $pattern['monthWeek'] : null,
			'groupTurns'             => $turning ? self::shape_group_turns( $row, $labels ) : null,
		);
	}

	/**
	 * The groups of a meeting that take turns, in the contract shape: the first
	 * turn, the active groups in order from the one due then, and the next
	 * dates from today, skipped ones too. Once today's meeting has begun, the
	 * first turn and the order are those of the date after it: a form opens
	 * with them, and a turn that is taken is not given out again.
	 *
	 * @param array<string,mixed> $row    Arrangement row from with_counted_turns().
	 * @param array<int,string>   $labels Every active group's name by id.
	 * @return array{startDate:string,groups:list<array{id:int,name:string}>,dates:list<array<string,mixed>>}
	 */
	private static function shape_group_turns( array $row, array $labels ): array {
		$turns = self::turns_of( $row );
		$next  = array_slice( array_keys( $turns['dates'] ), 0, self::GROUP_TURN_DATES[ Pattern::of( $row )['repeat'] ] );
		$start = $turns['startDate'];
		$order = $turns['groups'];
		if ( isset( $next[1] ) && $start === $next[0] && self::has_started( $start, self::time_on( $row, $turns['dates'][ $start ]['row'] ) ) ) {
			$start = $next[1];
			$order = Group_Turns::turned( $order, $turns['dates'][ $start ]['turnGroupId'] );
		}
		return array(
			'startDate' => $start,
			'groups'    => array_map(
				static fn( int $group_id ): array => array(
					'id'   => $group_id,
					'name' => $labels[ $group_id ] ?? '',
				),
				$order
			),
			'dates'     => array_map(
				static fn( array $occurrence ): array => self::shape_meeting( $occurrence, $labels, array() ),
				array() === $next ? array() : self::turn_occurrences( $row, $next[0], $next[ count( $next ) - 1 ] )
			),
		);
	}

	/**
	 * Brothers who may be picked to conduct: active elders and ministerial
	 * servants of any active group who have not left by today. Each candidate
	 * carries only the Y-m-d meeting dates in the current window on which he
	 * is away (never raw away ranges or notes). The exact date is checked
	 * again on save.
	 *
	 * @param string   $today         The congregation's today.
	 * @param int[]    $group_ids     The manager's groups, listed first.
	 * @param string[] $meeting_dates Unique meeting dates (Y-m-d) in the current window.
	 * @phpstan-param list<int>    $group_ids
	 * @phpstan-param list<string> $meeting_dates
	 * @return list<array{id:string,displayName:string,groupId:int,appointment:string,awayDates:list<string>}>
	 * @throws \RuntimeException When the list cannot be read safely.
	 * @throws Domain_Error When there are too many to list.
	 */
	private static function candidates( string $today, array $group_ids, array $meeting_dates = array() ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id, p.group_id, p.first_name, p.last_name, p.is_elder, p.away_periods, p.private_payload_encrypted
				 FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE p.active = 1 AND p.gender = 'M' AND (p.is_elder = 1 OR p.is_ministerial_servant = 1)
				   AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY p.last_name, p.first_name, p.id
				 LIMIT %d",
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$today,
				self::MAX_CANDIDATES + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The brothers who may conduct could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_CANDIDATES ) {
			throw new Domain_Error( 'There are too many brothers to list.', 413, 'too_many_candidates' );
		}
		$own   = array_fill_keys( $group_ids, true );
		$first = array();
		$rest  = array();
		foreach ( $rows as $row ) {
			$candidate = array(
				'id'          => (string) $row['id'],
				'displayName' => self::full_name( $row ),
				'groupId'     => (int) $row['group_id'],
				'appointment' => 1 === (int) $row['is_elder'] ? 'elder' : 'ministerial_servant',
				'awayDates'   => self::away_dates( $row, $meeting_dates ),
			);
			if ( isset( $own[ $candidate['groupId'] ] ) ) {
				$first[] = $candidate;
			} else {
				$rest[] = $candidate;
			}
		}
		return array_merge( $first, $rest );
	}

	/**
	 * Require a conductor who may conduct on a date: an active brother who is
	 * an elder or ministerial servant, a member on that date, and not away on
	 * it (the whole-week away reading the Service Schedule's weekday lead uses).
	 *
	 * A brother of a rotation is not checked for being away: the rotation
	 * flags that date instead.
	 *
	 * @param string $participant_id Conductor.
	 * @param string $date           Meeting date.
	 * @param bool   $check_away     Whether being away refuses him.
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 * @throws Domain_Error When he may not conduct on that date.
	 */
	private static function assert_conductor( string $participant_id, string $date, bool $check_away = true ): void {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, group_id, gender, active, is_elder, is_ministerial_servant, join_date, leave_date, away_periods, private_payload_encrypted FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
				Tables::name( 'participants' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The conductor could not be read safely.' );
		}
		if (
			! is_array( $row )
			|| 1 !== (int) $row['active']
			|| 'M' !== (string) $row['gender']
			|| (int) $row['group_id'] < 1
			|| ( 1 !== (int) $row['is_elder'] && 1 !== (int) $row['is_ministerial_servant'] )
			|| ! Service_Schedule::membership_covers_date( $row, $date )
		) {
			throw new Domain_Error( 'The conductor must be an active elder or ministerial servant in the congregation on that date.', 409, 'conductor_not_eligible' );
		}
		if ( $check_away && Service_Schedule::is_away_on_date( $row, $date ) ) {
			throw new Domain_Error( 'The conductor is away on that date. Choose another brother.', 409, 'conductor_away' );
		}
	}

	/**
	 * Arrangements of the given active groups (group 0 is the whole
	 * congregation), in group, weekday and time order.
	 *
	 * @param int[] $group_ids Groups to read.
	 * @param int   $limit     Most rows to read.
	 * @phpstan-param list<int> $group_ids
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the rows cannot be read safely.
	 */
	private static function arrangement_rows( array $group_ids, int $limit ): array {
		global $wpdb;
		if ( array() === $group_ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %d placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.* FROM %i a
				 LEFT JOIN %i g ON g.id = a.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE a.group_id IN ({$in}) AND (a.group_id = 0 OR g.id IS NOT NULL)
				 ORDER BY a.group_id, a.weekday, a.start_time, a.id
				 LIMIT %d",
				Tables::name( 'field_service_meeting_arrangements' ),
				Tables::name( 'groups' ),
				...array_merge( $group_ids, array( $limit ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Field service meetings could not be read safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Dated rows in a range that belong to the given active groups (group 0 is
	 * the whole congregation) or change a date of the given arrangements.
	 *
	 * @param string   $from            First date.
	 * @param string   $to              Last date.
	 * @param int[]    $group_ids       Groups to read.
	 * @param string[] $arrangement_ids Arrangements whose changes to read.
	 * @param int      $limit           Most rows to read.
	 * @phpstan-param list<int> $group_ids
	 * @phpstan-param list<string> $arrangement_ids
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the rows cannot be read safely.
	 */
	private static function dated_rows( string $from, string $to, array $group_ids, array $arrangement_ids, int $limit ): array {
		global $wpdb;
		if ( array() === $group_ids ) {
			return array();
		}
		$groups_in = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$clause    = "o.group_id IN ({$groups_in})";
		$args      = array_merge( array( Tables::name( 'field_service_meeting_occurrences' ), Tables::name( 'groups' ), $from, $to ), $group_ids );
		if ( array() !== $arrangement_ids ) {
			$clause .= ' OR o.arrangement_id IN (' . implode( ',', array_fill( 0, count( $arrangement_ids ), '%s' ) ) . ')';
			$args    = array_merge( $args, $arrangement_ids );
		}
		$args[] = $limit;
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $clause holds only %d and %s placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.* FROM %i o
				 LEFT JOIN %i g ON g.id = o.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE o.occurrence_date BETWEEN %s AND %s AND (o.group_id = 0 OR g.id IS NOT NULL) AND ({$clause})
				 ORDER BY o.occurrence_date, o.start_time, o.id
				 LIMIT %d",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Field service meeting dates could not be read safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Read one arrangement, locking it for a write.
	 *
	 * @param string $id   Arrangement id.
	 * @param bool   $lock Whether to lock the row (inside a transaction).
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	private static function arrangement_row( string $id, bool $lock ): ?array {
		return self::row_by_id( 'field_service_meeting_arrangements', $id, $lock );
	}

	/**
	 * Read one dated row, locking it for a write.
	 *
	 * @param string $id   Dated row id.
	 * @param bool   $lock Whether to lock the row (inside a transaction).
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	private static function dated_row( string $id, bool $lock ): ?array {
		return self::row_by_id( 'field_service_meeting_occurrences', $id, $lock );
	}

	/**
	 * Read one row of a meeting table by id.
	 *
	 * @param string $table Logical table name.
	 * @param string $id    Row id.
	 * @param bool   $lock  Whether to lock the row.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	private static function row_by_id( string $table, string $id, bool $lock ): ?array {
		global $wpdb;
		Db::clear_error();
		$query = $lock
			? $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1 FOR UPDATE', Tables::name( $table ), $id )
			: $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1', Tables::name( $table ), $id );
		$row   = $wpdb->get_row( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both branches are prepared above.
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'A field service meeting could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The id of the change stored for one date of an arrangement, if any.
	 *
	 * @param string $arrangement_id Arrangement id.
	 * @param string $date           Date.
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	private static function stored_change_id( string $arrangement_id, string $date ): ?string {
		global $wpdb;
		Db::clear_error();
		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE arrangement_id = %s AND occurrence_date = %s LIMIT 1 FOR UPDATE',
				Tables::name( 'field_service_meeting_occurrences' ),
				$arrangement_id,
				$date
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'A field service meeting date could not be read safely.' );
		}
		return null === $id || '' === (string) $id ? null : (string) $id;
	}

	/**
	 * How many arrangements the active groups and the whole congregation have.
	 *
	 * @throws \RuntimeException When the count cannot be read safely.
	 */
	private static function active_arrangement_count(): int {
		global $wpdb;
		Db::clear_error();
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i a
				 LEFT JOIN %i g ON g.id = a.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE a.group_id = 0 OR g.id IS NOT NULL',
				Tables::name( 'field_service_meeting_arrangements' ),
				Tables::name( 'groups' )
			)
		);
		if ( Db::has_error() || ! is_numeric( $count ) ) {
			throw new \RuntimeException( 'Field service meetings could not be counted safely.' );
		}
		return (int) $count;
	}

	/**
	 * Names of the given participants, keyed by id.
	 *
	 * @param string[] $ids Participant ids.
	 * @phpstan-param list<string> $ids
	 * @return array<string,string>
	 * @throws \RuntimeException When the names cannot be read safely.
	 */
	private static function participant_names( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( $ids ) );
		if ( array() === $ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %s placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, first_name, last_name FROM %i WHERE id IN ({$in})",
				Tables::name( 'participants' ),
				...$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Conductor names could not be read safely.' );
		}
		$names = array();
		foreach ( $rows as $row ) {
			$names[ (string) $row['id'] ] = self::full_name( $row );
		}
		return $names;
	}

	/**
	 * One active group's name ("Whole congregation" for group 0), or '' when
	 * it is not active.
	 *
	 * @param int $group_id Group id.
	 */
	private static function group_label( int $group_id ): string {
		if ( self::WHOLE_CONGREGATION === $group_id ) {
			return self::WHOLE_CONGREGATION_NAME;
		}
		foreach ( Groups::active_labels( array( $group_id ) ) as $group ) {
			return $group['label'];
		}
		return '';
	}

	/**
	 * The encrypted Zoom link and notes, bound to the row id with no group.
	 *
	 * @param array{zoomUrl:?string,locationNotes:?string} $details Plain values.
	 * @param string                                       $id      Row id.
	 */
	private static function encrypt_details( array $details, string $id ): ?string {
		if ( null === $details['zoomUrl'] && null === $details['locationNotes'] ) {
			return null;
		}
		return Security::encrypt_json( $details, self::DETAILS_PURPOSE, $id, null );
	}

	/**
	 * A row's Zoom link and notes for display. A value that cannot be read is
	 * shown as empty and reported, so one bad row never hides the others.
	 *
	 * @param array<string,mixed> $row Row with id and details_encrypted.
	 * @return array{zoomUrl:?string,locationNotes:?string}
	 */
	private static function decrypt_details( array $row ): array {
		try {
			return self::stored_details( $row );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'field_service_meetings', 'details_unreadable' );
			return array(
				'zoomUrl'       => null,
				'locationNotes' => null,
			);
		}
	}

	/**
	 * A row's stored Zoom link and notes.
	 *
	 * @param array<string,mixed> $row Row with id and details_encrypted.
	 * @return array{zoomUrl:?string,locationNotes:?string}
	 */
	private static function stored_details( array $row ): array {
		$envelope = $row['details_encrypted'] ?? null;
		if ( ! is_string( $envelope ) || '' === $envelope ) {
			return array(
				'zoomUrl'       => null,
				'locationNotes' => null,
			);
		}
		$details = Security::decrypt_json( $envelope, self::DETAILS_PURPOSE, (string) $row['id'], null );
		return array(
			'zoomUrl'       => is_string( $details['zoomUrl'] ?? null ) ? $details['zoomUrl'] : null,
			'locationNotes' => is_string( $details['locationNotes'] ?? null ) ? $details['locationNotes'] : null,
		);
	}

	/**
	 * Details with the request's zoomUrl and locationNotes applied: an absent
	 * key keeps the given value, null or '' clears it.
	 *
	 * @param array{zoomUrl:?string,locationNotes:?string} $details Details to start from.
	 * @param array<string,mixed>                          $input   Request body.
	 * @return array{zoomUrl:?string,locationNotes:?string}
	 */
	private static function apply_details( array $details, array $input ): array {
		if ( array_key_exists( 'zoomUrl', $input ) ) {
			$details['zoomUrl'] = self::zoom_url( $input['zoomUrl'] );
		}
		if ( array_key_exists( 'locationNotes', $input ) ) {
			$details['locationNotes'] = self::location_notes( $input['locationNotes'] );
		}
		return $details;
	}

	/**
	 * A stored row's details with the request's zoomUrl and locationNotes
	 * applied, and whether they differ from what was stored. When only one of
	 * the two is sent the other is kept, so stored details that cannot be
	 * read refuse the save (409 details_unreadable) instead of losing the
	 * other one; sending both replaces them.
	 *
	 * @param array<string,mixed> $row   Stored row.
	 * @param array<string,mixed> $input Request body with zoomUrl, locationNotes or both.
	 * @return array{details:array{zoomUrl:?string,locationNotes:?string},changed:bool}
	 * @throws Domain_Error When one value is kept and the stored details cannot be read.
	 */
	private static function changed_details( array $row, array $input ): array {
		$both = array_key_exists( 'zoomUrl', $input ) && array_key_exists( 'locationNotes', $input );
		try {
			$stored = self::stored_details( $row );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'field_service_meetings', 'details_unreadable' );
			if ( ! $both ) {
				throw new Domain_Error( 'The saved Zoom link and location notes could not be read. Enter both again.', 409, 'details_unreadable' );
			}
			$stored = null;
		}
		$details = self::apply_details(
			$stored ?? array(
				'zoomUrl'       => null,
				'locationNotes' => null,
			),
			$input
		);
		return array(
			'details' => $details,
			'changed' => $details !== $stored,
		);
	}

	/**
	 * Copy a repeating meeting's change into its coming stored dates. A date
	 * keeps only what is its own: each value that was the same as the
	 * meeting's follows it, so a date with only another conductor still moves
	 * to the meeting's new time and place. A date given to another group is
	 * that group's meeting and stays as it is, and so does a changed date
	 * whose meeting was already held earlier today. Where groups take turns, a
	 * group chosen for one date goes to the same meeting, so its date follows.
	 * Runs inside the caller's transaction, after the arrangement is saved.
	 *
	 * @param string                                            $id      Arrangement id.
	 * @param string                                            $today   The congregation's today.
	 * @param array<string,mixed>                               $before  The arrangement as it was, with its rotation.
	 * @param array<string,mixed>                               $after   The arrangement as it is now, with its rotation.
	 * @param array{zoomUrl:?string,locationNotes:?string}|null $details Changed details, or null when unchanged.
	 * @param bool                                              $rotation_changed Whether the conductor rotation changed (a rotating
	 *                                                                            meeting's dates show its brother, so the stored
	 *                                                                            conductor is set to match the meeting's).
	 * @throws \RuntimeException When the dates cannot be read or saved safely.
	 */
	private static function follow_repeating_meeting( string $id, string $today, array $before, array $after, ?array $details, bool $rotation_changed ): void {
		global $wpdb;
		$copy = array();
		foreach ( array( 'start_time', 'location_label', 'conductor_participant_id' ) as $column ) {
			$value = self::nullable_text( $after[ $column ] ?? null );
			if ( self::nullable_text( $before[ $column ] ?? null ) !== $value || ( $rotation_changed && 'conductor_participant_id' === $column ) ) {
				$copy[ $column ] = $value;
			}
		}
		$was = null;
		if ( null !== $details ) {
			try {
				$was = self::stored_details( $before );
			} catch ( \Throwable ) {
				// Nobody can tell which dates had the meeting's own: they keep theirs.
				do_action( 'clm_overseer_internal_error', 'field_service_meetings', 'details_unreadable' );
			}
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, occurrence_date, group_id, start_time, location_label, details_encrypted, conductor_participant_id, details_changed, row_version FROM %i WHERE arrangement_id = %s AND occurrence_date >= %s ORDER BY occurrence_date LIMIT %d FOR UPDATE',
				Tables::name( 'field_service_meeting_occurrences' ),
				$id,
				$today,
				self::MAX_MEETINGS
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The changed dates could not be read safely.' );
		}
		foreach ( $rows as $row ) {
			if ( 1 === (int) ( $row['details_changed'] ?? 0 ) ) {
				if ( self::has_started( (string) $row['occurrence_date'], (string) $row['start_time'] ) ) {
					continue;
				}
				$update = self::followed_values( $row, $before, $after, $was, $details );
			} else {
				$update = $copy;
				if ( null !== $details ) {
					$update['details_encrypted'] = self::encrypt_details( $details, (string) $row['id'] );
				}
			}
			if ( array() === $update ) {
				continue;
			}
			$update['row_version'] = self::next_row_version( $row );
			$update['updated_by']  = $after['updated_by'] ?? null;
			$update['updated_at']  = $after['updated_at'] ?? Input::now();
			Db::assert_write(
				$wpdb->update( Tables::name( 'field_service_meeting_occurrences' ), $update, array( 'id' => (string) $row['id'] ) ),
				'The changed dates could not be updated.'
			);
		}
	}

	/**
	 * What a date with changes of its own takes over from its meeting's
	 * change: each value in which it did not differ from the meeting. Its
	 * conductor is compared with the one the meeting had for that very date.
	 *
	 * @param array<string,mixed>                               $row     The stored date.
	 * @param array<string,mixed>                               $before  The arrangement as it was, with its rotation.
	 * @param array<string,mixed>                               $after   The arrangement as it is now, with its rotation.
	 * @param array{zoomUrl:?string,locationNotes:?string}|null $was     The meeting's earlier details, or null when unread.
	 * @param array{zoomUrl:?string,locationNotes:?string}|null $details The meeting's changed details, or null when unchanged.
	 * @return array<string,?string> Columns to save.
	 */
	private static function followed_values( array $row, array $before, array $after, ?array $was, ?array $details ): array {
		if ( (int) $row['group_id'] !== (int) $after['group_id'] && ! self::groups_take_turns( $after ) ) {
			return array();
		}
		$values = array();
		foreach ( array( 'start_time', 'location_label' ) as $column ) {
			$old = (string) $before[ $column ];
			$new = (string) $after[ $column ];
			if ( $old !== $new && (string) $row[ $column ] === $old ) {
				$values[ $column ] = $new;
			}
		}
		$date = (string) $row['occurrence_date'];
		$had  = self::conductor_on( $before, $date );
		$has  = self::conductor_on( $after, $date );
		// Turns that change after the meeting's own time today go on from its next
		// date. A date moved to later today then has nobody in them: he keeps it.
		$keeps = null === $has && self::rotates( $after ) && Input::today() === $date;
		if ( $had !== $has && ! $keeps && self::nullable_text( $row['conductor_participant_id'] ?? null ) === $had ) {
			$values['conductor_participant_id'] = $has;
		}
		if ( null === $was || null === $details ) {
			return $values;
		}
		try {
			$own = self::stored_details( $row );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'field_service_meetings', 'details_unreadable' );
			return $values;
		}
		$next = array(
			'zoomUrl'       => $own['zoomUrl'] === $was['zoomUrl'] ? $details['zoomUrl'] : $own['zoomUrl'],
			'locationNotes' => $own['locationNotes'] === $was['locationNotes'] ? $details['locationNotes'] : $own['locationNotes'],
		);
		if ( $next !== $own ) {
			$values['details_encrypted'] = self::encrypt_details( $next, (string) $row['id'] );
		}
		return $values;
	}

	/**
	 * The coming dates of a repeating meeting with changes of their own that
	 * somebody conducts, without the cancelled ones.
	 *
	 * @param string $id    Arrangement id.
	 * @param string $today The congregation's today.
	 * @return array<string,array{conductor:string,date:string,time:string,label:string}> By stored date id.
	 * @throws \RuntimeException When the dates cannot be read safely.
	 */
	private static function conducted_dates( string $id, string $today ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, occurrence_date, group_id, meeting_type, start_time, conductor_participant_id FROM %i WHERE arrangement_id = %s AND occurrence_date >= %s AND status = %s AND details_changed = 1 AND conductor_participant_id IS NOT NULL ORDER BY occurrence_date LIMIT %d',
				Tables::name( 'field_service_meeting_occurrences' ),
				$id,
				$today,
				self::STATUS_SCHEDULED,
				self::MAX_MEETINGS
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The changed dates could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$conductor = (string) $row['conductor_participant_id'];
			if ( '' === $conductor ) {
				continue;
			}
			$out[ (string) $row['id'] ] = array(
				'conductor' => $conductor,
				'date'      => (string) $row['occurrence_date'],
				'time'      => (string) $row['start_time'],
				'label'     => self::meeting_notification_label( (int) $row['group_id'], self::type_of( $row ) ),
			);
		}
		return $out;
	}

	/**
	 * Those of a meeting's changed dates that someone else conducts than the
	 * meeting has for that very date, and that were not already held today.
	 * The meeting's own notices say nothing about such a date, so its
	 * conductor is told by himself, unless he is told about the whole meeting
	 * anyway.
	 *
	 * @param array               $dates   conducted_dates().
	 * @param array<string,mixed> $meeting The arrangement, with its rotation.
	 * @param array               $told    Who is told about the whole meeting.
	 * @phpstan-param array<string,array{conductor:string,date:string,time:string,label:string}> $dates
	 * @phpstan-param list<string> $told
	 * @return array<string,array{conductor:string,date:string,time:string,label:string}> By stored date id.
	 */
	private static function stand_ins( array $dates, array $meeting, array $told ): array {
		return array_filter(
			$dates,
			static fn ( array $date ): bool => ! in_array( $date['conductor'], $told, true )
				&& self::conductor_on( $meeting, $date['date'] ) !== $date['conductor']
				&& ! self::has_started( $date['date'], $date['time'] )
		);
	}

	/**
	 * The dates that a brother who no longer conducts the meeting still has
	 * after its change, unless they were already held today. He has just been
	 * told that he is off the meeting, so he has to hear that these stay his.
	 *
	 * @param array $before conducted_dates() before the change.
	 * @param array $after  conducted_dates() after it.
	 * @param array $left   Who was taken off the meeting.
	 * @phpstan-param array<string,array{conductor:string,date:string,time:string,label:string}> $before
	 * @phpstan-param array<string,array{conductor:string,date:string,time:string,label:string}> $after
	 * @phpstan-param list<string> $left
	 * @return array<string,array{conductor:string,date:string,time:string,label:string}> By stored date id, as before the change.
	 */
	private static function kept_dates( array $before, array $after, array $left ): array {
		return array_filter(
			$before,
			static fn ( array $date, string $id ): bool => in_array( $date['conductor'], $left, true )
				&& ( $after[ $id ]['conductor'] ?? null ) === $date['conductor']
				&& ! self::has_started( $date['date'], $date['time'] ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * What to tell those who conduct one date of a meeting after the meeting
	 * changed: that their date no longer takes place, starts at another time,
	 * or is still theirs although they are off the meeting.
	 *
	 * @param array<string,array{conductor:string,date:string,time:string,label:string}> $before stand_ins() before the change.
	 * @param array<string,array{conductor:string,date:string,time:string,label:string}> $after  conducted_dates() after it.
	 * @param array                                                                      $left   Who was taken off the meeting.
	 * @phpstan-param list<string> $left
	 * @return list<array<string,mixed>> Notification descriptors.
	 */
	private static function stand_in_events( array $before, array $after, array $left = array() ): array {
		$events = array();
		foreach ( $before as $row_id => $was ) {
			$now  = $after[ $row_id ] ?? null;
			$same = null !== $now && $now['time'] === $was['time'];
			if ( $same && ! in_array( $was['conductor'], $left, true ) ) {
				continue;
			}
			if ( $same ) {
				$kind    = 'assignment_assigned';
				$context = 'still yours, at ' . $now['time'];
			} else {
				$kind    = null === $now ? 'assignment_removed' : 'assignment_moved';
				$context = null === $now ? '' : 'at ' . $now['time'];
			}
			$events[] = array(
				'recipientId'    => $was['conductor'],
				'kind'           => $kind,
				'category'       => 'field_service_meeting',
				'label'          => $now['label'] ?? $was['label'],
				'occurrenceDate' => $was['date'],
				'previousDate'   => null,
				'context'        => $context,
			);
		}
		return $events;
	}

	/**
	 * Remove an arrangement's stored dates from today on that are no longer
	 * dates of the meeting, after its repeat or week of the month changed on
	 * the same weekday. The dates that still fit stay as they are: a
	 * cancelled date stays cancelled and a changed place stays changed. Runs
	 * inside the caller's transaction.
	 *
	 * @param string                                         $id      Arrangement id.
	 * @param string                                         $today   The congregation's today.
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern The meeting's pattern after the save.
	 * @throws \RuntimeException When the dates cannot be read or removed safely.
	 */
	private static function remove_dates_off_pattern( string $id, string $today, array $pattern ): void {
		global $wpdb;
		$table = Tables::name( 'field_service_meeting_occurrences' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, occurrence_date FROM %i WHERE arrangement_id = %s AND occurrence_date >= %s ORDER BY occurrence_date LIMIT %d FOR UPDATE',
				$table,
				$id,
				$today,
				self::MAX_MEETINGS
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The changed dates could not be read safely.' );
		}
		foreach ( $rows as $row ) {
			if ( Pattern::is_occurrence( $pattern, (string) $row['occurrence_date'] ) ) {
				continue;
			}
			Db::clear_error();
			$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $table, (string) $row['id'] ) );
			Db::assert_write( false === $result ? false : (int) $result, 'The changed dates could not be updated.' );
		}
	}

	/**
	 * Give an arrangement's stored dates from today on its new type, so a
	 * coming stored date always has its meeting's type. A meeting may not
	 * become Cart Witnessing while one of its dates from today on is for the
	 * whole congregation (Cart Witnessing is for one group), and when it does
	 * become Cart Witnessing its coming stored dates lose their conductors.
	 * Past dates keep the type and the conductor they had, so only the groups
	 * of the coming dates are checked: a past date the manager can no longer
	 * see or change never blocks the change. Runs inside the caller's
	 * transaction, after any stored date that no longer fits is removed, so
	 * such a date does not stand in the way. Where groups take turns a date
	 * with group 0 is whoever's turn it is, so none stands in the way.
	 *
	 * @param string $id      Arrangement id.
	 * @param string $today   The congregation's today.
	 * @param string $type    The meeting's new type.
	 * @param string $now     The save's time (UTC).
	 * @param bool   $turning Whether groups take turns on the meeting after the save.
	 * @throws \RuntimeException When the dates cannot be read or saved safely.
	 * @throws Domain_Error When a coming date is for the whole congregation.
	 */
	private static function retype_stored_dates( string $id, string $today, string $type, string $now, bool $turning ): void {
		global $wpdb;
		$table = Tables::name( 'field_service_meeting_occurrences' );
		if ( self::TYPE_CART === $type && ! $turning ) {
			Db::clear_error();
			$whole = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE arrangement_id = %s AND occurrence_date >= %s AND group_id = 0 LIMIT 1',
					$table,
					$id,
					$today
				)
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The changed dates could not be read safely.' );
			}
			if ( null !== $whole && '' !== (string) $whole ) {
				throw new Domain_Error( 'A date of this meeting is for the whole congregation. Change that date first.', 403, 'group_forbidden' );
			}
		}
		self::require_dated_row_groups( $id, $today );
		Db::clear_error();
		$result = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET meeting_type = %s, row_version = row_version + 1, updated_at = %s WHERE arrangement_id = %s AND occurrence_date >= %s',
				$table,
				$type,
				$now,
				$id,
				$today
			)
		);
		Db::assert_write( false === $result ? false : (int) $result, 'The changed dates could not be updated.' );
		if ( self::TYPE_CART === $type ) {
			Db::clear_error();
			$result = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET conductor_participant_id = NULL WHERE arrangement_id = %s AND occurrence_date >= %s AND conductor_participant_id IS NOT NULL',
					$table,
					$id,
					$today
				)
			);
			Db::assert_write( false === $result ? false : (int) $result, 'The changed dates could not be updated.' );
		}
	}

	/**
	 * How each arrangement repeats, and whether its groups take turns, that a
	 * dated row names but the list does not hold (a date moved into the
	 * caller's group from another group's meeting), read in one bounded query.
	 *
	 * @param list<array<string,mixed>> $arrangements Listed arrangement rows.
	 * @param list<array<string,mixed>> $dated        Dated rows.
	 * @return array<string,array<string,mixed>> Rows by arrangement id, with the pattern, the group and the type only.
	 * @throws \RuntimeException When the arrangements cannot be read safely.
	 */
	private static function foreign_arrangements( array $arrangements, array $dated ): array {
		global $wpdb;
		$listed = array_fill_keys( self::row_ids( $arrangements ), true );
		$ids    = array();
		foreach ( $dated as $row ) {
			$arrangement_id = self::nullable_text( $row['arrangement_id'] ?? null );
			if ( null !== $arrangement_id && ! isset( $listed[ $arrangement_id ] ) ) {
				$ids[ $arrangement_id ] = $arrangement_id;
			}
		}
		if ( array() === $ids ) {
			return array();
		}
		$ids = array_values( $ids );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %s placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, group_id, meeting_type, repeat_kind, weekday, month_week FROM %i WHERE id IN ({$in})",
				Tables::name( 'field_service_meeting_arrangements' ),
				...$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Field service meetings could not be read safely.' );
		}
		$foreign = array();
		foreach ( $rows as $row ) {
			$foreign[ (string) $row['id'] ] = $row;
		}
		return $foreign;
	}

	/**
	 * The bundle of a client that did not ask for monthly meetings: without
	 * the monthly arrangements and without every stored date of a monthly
	 * arrangement, listed or not (so none shows as a date with no meeting).
	 *
	 * @param list<array<string,mixed>> $arrangements    Listed arrangement rows.
	 * @param list<array<string,mixed>> $dated           Dated rows.
	 * @param array<string,string>      $foreign_repeats Repeat by arrangement id, for arrangements not listed.
	 * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>}
	 */
	private static function without_monthly( array $arrangements, array $dated, array $foreign_repeats ): array {
		$monthly = array();
		foreach ( $foreign_repeats as $arrangement_id => $repeat ) {
			if ( Pattern::MONTHLY === $repeat ) {
				$monthly[ (string) $arrangement_id ] = true;
			}
		}
		$kept = array();
		foreach ( $arrangements as $arrangement ) {
			if ( Pattern::MONTHLY === Pattern::of( $arrangement )['repeat'] ) {
				$monthly[ (string) $arrangement['id'] ] = true;
				continue;
			}
			$kept[] = $arrangement;
		}
		return array(
			$kept,
			array_values(
				array_filter(
					$dated,
					static fn( array $row ): bool => ! isset( $monthly[ (string) ( $row['arrangement_id'] ?? '' ) ] )
				)
			),
		);
	}

	/**
	 * The dated rows without every one that belongs to a meeting whose groups
	 * take turns, listed or not: its dates come from its counted turns, and a
	 * date with a chosen group must not show as that group's own meeting. The
	 * meetings themselves stay only for a client that asked for them.
	 *
	 * @param list<array<string,mixed>>         $arrangements Listed arrangement rows.
	 * @param list<array<string,mixed>>         $dated        Dated rows.
	 * @param array<string,array<string,mixed>> $foreign      Rows from foreign_arrangements(), for arrangements not listed.
	 * @param bool                              $asked        Whether the client asked for them (groupTurns=1).
	 * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>}
	 */
	private static function without_group_turns( array $arrangements, array $dated, array $foreign, bool $asked ): array {
		$turning = array_fill_keys( self::row_ids( array_values( array_filter( array_merge( $arrangements, array_values( $foreign ) ), static fn( array $row ): bool => self::groups_take_turns( $row ) ) ) ), true );
		if ( array() === $turning ) {
			return array( $arrangements, $dated );
		}
		return array(
			$asked ? $arrangements : array_values( array_filter( $arrangements, static fn( array $row ): bool => ! isset( $turning[ (string) $row['id'] ] ) ) ),
			array_values( array_filter( $dated, static fn( array $row ): bool => ! isset( $turning[ (string) ( $row['arrangement_id'] ?? '' ) ] ) ) ),
		);
	}

	/**
	 * Require the manager's access to every active group holding a stored
	 * date of an arrangement (from a date on, or all of them), so retiring a
	 * repeating meeting or changing when it is held never removes another
	 * group's meeting unseen.
	 *
	 * @param string      $arrangement_id Arrangement id.
	 * @param string|null $from           First date, or null for every date.
	 * @throws \RuntimeException When the groups cannot be read safely.
	 */
	private static function require_dated_row_groups( string $arrangement_id, ?string $from ): void {
		global $wpdb;
		Db::clear_error();
		$ids = null === $from
			? $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT group_id FROM %i WHERE arrangement_id = %s',
					Tables::name( 'field_service_meeting_occurrences' ),
					$arrangement_id
				)
			)
			: $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT group_id FROM %i WHERE arrangement_id = %s AND occurrence_date >= %s',
					Tables::name( 'field_service_meeting_occurrences' ),
					$arrangement_id,
					$from
				)
			);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new \RuntimeException( 'The groups of the changed dates could not be read safely.' );
		}
		self::require_active_groups( array_values( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Require the manager's access to each of the given groups that is still
	 * active. A retired or merged group's meetings are never shown, and no
	 * one manages that group any more.
	 *
	 * @param int[] $group_ids Group ids.
	 * @phpstan-param list<int> $group_ids
	 * @throws Domain_Error When an active group is not the manager's.
	 */
	private static function require_active_groups( array $group_ids ): void {
		if ( in_array( self::WHOLE_CONGREGATION, $group_ids, true ) && ! Security::can_all_active_groups( self::CAPABILITY ) ) {
			throw new Domain_Error( 'This meeting has a date for the whole congregation. Ask someone who looks after every group.', 403, 'group_forbidden' );
		}
		$group_ids = array_values( array_diff( $group_ids, array( self::WHOLE_CONGREGATION ) ) );
		foreach ( Groups::active_labels( $group_ids ) as $group ) {
			if ( ! Security::can_group( $group['id'], self::CAPABILITY ) ) {
				throw new Domain_Error( 'This meeting has a date that belongs to a group you do not manage. Ask someone who manages that group.', 403, 'group_forbidden' );
			}
		}
	}

	/**
	 * Require the row version the client read, when the stored row is changed.
	 *
	 * @param array<string,mixed> $row   Stored row.
	 * @param array<string,mixed> $input Request body.
	 * @throws Domain_Error When rowVersion is missing or no longer current.
	 */
	private static function assert_row_version( array $row, array $input ): void {
		if ( ! array_key_exists( 'rowVersion', $input ) || null === $input['rowVersion'] ) {
			throw new Domain_Error( 'rowVersion is required to change a saved meeting.', 400, 'invalid_request' );
		}
		$version = Input::integer( $input['rowVersion'], 1, self::MAX_ROW_VERSION, 'rowVersion' );
		if ( $version !== (int) $row['row_version'] ) {
			throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
		}
	}

	/**
	 * The row version after one more write.
	 *
	 * @param array<string,mixed> $row Stored row.
	 * @throws \RuntimeException When the version cannot grow.
	 */
	private static function next_row_version( array $row ): int {
		$version = (int) $row['row_version'];
		if ( $version < 1 || $version >= self::MAX_ROW_VERSION ) {
			throw new \RuntimeException( 'A field service meeting can no longer be versioned safely.' );
		}
		return $version + 1;
	}

	/**
	 * The requested range, defaulting to today and six weeks on.
	 *
	 * @param mixed  $from_input Requested first date.
	 * @param mixed  $to_input   Requested last date.
	 * @param string $today      The congregation's today.
	 * @return array{0:string,1:string}
	 * @throws Domain_Error When the range is reversed or too long.
	 */
	private static function range( mixed $from_input, mixed $to_input, string $today ): array {
		$from = null === $from_input || '' === $from_input ? $today : self::date( $from_input, 'from' );
		$to   = null === $to_input || '' === $to_input ? self::add_days( $from, self::DEFAULT_RANGE_DAYS - 1 ) : self::date( $to_input, 'to' );
		if ( $to < $from ) {
			throw new Domain_Error( 'The last date must not be before the first.', 400, 'invalid_request' );
		}
		if ( $to > self::add_days( $from, self::MAX_RANGE_DAYS ) ) {
			throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
		}
		return array( $from, $to );
	}

	/**
	 * A validated Y-m-d date.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param string $field Field name.
	 */
	private static function date( mixed $value, string $field = 'date' ): string {
		return (string) Input::date( is_string( $value ) ? $value : '', $field );
	}

	/**
	 * A validated group id; 0 is the whole congregation.
	 *
	 * @param mixed $value Untrusted value.
	 */
	private static function group_id( mixed $value ): int {
		return Input::integer( $value, self::WHOLE_CONGREGATION, 65535, 'groupId' );
	}

	/**
	 * Whether a bundle request asks for something it must opt in to.
	 *
	 * @param mixed $value Query value (wholeCongregation, monthly, groupTurns).
	 */
	private static function flag( mixed $value ): bool {
		return true === $value || 1 === $value || '1' === $value || 'true' === $value;
	}

	/**
	 * The type stored on an arrangement or dated row. The stored value is
	 * never trusted: a missing or unknown one reads as Midweek.
	 *
	 * @param array<string,mixed> $row Arrangement or dated row.
	 */
	public static function type_of( array $row ): string {
		$type = (string) ( $row['meeting_type'] ?? '' );
		return in_array( $type, self::TYPES, true ) ? $type : self::TYPE_MIDWEEK;
	}

	/**
	 * A validated meeting type.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When it is not a known type.
	 */
	private static function type( mixed $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, self::TYPES, true ) ) {
			throw new Domain_Error( 'Choose Midweek, Cart Witnessing or Afternoon Witnessing.', 400, 'invalid_request' );
		}
		return $value;
	}

	/**
	 * A validated repeat.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When it is not weekly or monthly.
	 */
	private static function repeat( mixed $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, Pattern::REPEATS, true ) ) {
			throw new Domain_Error( 'Choose weekly or monthly.', 400, 'invalid_request' );
		}
		return $value;
	}

	/**
	 * A validated week of the month: 1 to 4, or 5 for the last.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When it is not 1 to 5.
	 */
	private static function month_week( mixed $value ): int {
		if ( ( is_int( $value ) && $value >= 1 && $value <= Pattern::LAST ) || ( is_string( $value ) && 1 === preg_match( '/^[1-5]$/D', $value ) ) ) {
			return (int) $value;
		}
		throw new Domain_Error( 'Choose the first, second, third, fourth or last week of the month.', 400, 'invalid_request' );
	}

	/**
	 * When the meeting is held after a save: each of repeat, weekday and
	 * monthWeek from the request when it has the key, else as stored, else
	 * (a new meeting) weekly. A weekly meeting has no week of the month; a
	 * monthly one needs it.
	 *
	 * @param array<string,mixed>      $input Request body.
	 * @param array<string,mixed>|null $row   Stored arrangement, or null for a new one.
	 * @return array{repeat:string,weekday:int,monthWeek:int}
	 * @throws Domain_Error When a value is invalid, or the week of the month does not fit the repeat.
	 */
	private static function pattern_input( array $input, ?array $row ): array {
		$stored  = null === $row ? null : Pattern::of( $row );
		$repeat  = array_key_exists( 'repeat', $input ) ? self::repeat( $input['repeat'] ) : ( $stored['repeat'] ?? Pattern::WEEKLY );
		$weekday = array_key_exists( 'weekday', $input ) || null === $stored ? self::weekday( $input['weekday'] ?? null ) : $stored['weekday'];
		$week    = $input['monthWeek'] ?? null;
		if ( Pattern::MONTHLY !== $repeat ) {
			if ( null !== $week && '' !== $week ) {
				throw new Domain_Error( 'Only a monthly meeting has a week of the month.', 400, 'invalid_request' );
			}
			return Pattern::make( Pattern::WEEKLY, $weekday, 0 );
		}
		if ( array_key_exists( 'monthWeek', $input ) || null === $stored || Pattern::MONTHLY !== $stored['repeat'] ) {
			return Pattern::make( Pattern::MONTHLY, $weekday, self::month_week( $week ) );
		}
		return Pattern::make( Pattern::MONTHLY, $weekday, $stored['monthWeek'] );
	}

	/**
	 * The type a dated row has after a save. A date of a repeating meeting
	 * takes its meeting's type and may not name another; a one-off has its
	 * own: the request's, else the stored one, else (a new one-off) Midweek.
	 *
	 * @param array<string,mixed>      $input       Request body.
	 * @param array<string,mixed>|null $arrangement The date's repeating meeting, or null for a one-off.
	 * @param array<string,mixed>|null $row         The stored dated row, or null for a new one.
	 * @throws Domain_Error When the type is invalid or differs from the meeting's.
	 */
	private static function date_type( array $input, ?array $arrangement, ?array $row ): string {
		$requested = array_key_exists( 'type', $input ) ? self::type( $input['type'] ) : null;
		if ( null !== $arrangement ) {
			$type = self::type_of( $arrangement );
			if ( null !== $requested && $requested !== $type ) {
				throw new Domain_Error( 'One date keeps its meeting’s type. Change the meeting itself.', 400, 'invalid_request' );
			}
			return $type;
		}
		return $requested ?? ( null === $row ? self::TYPE_MIDWEEK : self::type_of( $row ) );
	}

	/**
	 * Refuse a Cart Witnessing meeting for the whole congregation: it is for
	 * one real group. Checked on the type and group after the save, before
	 * the group is locked.
	 *
	 * @param string $type     The meeting's type after the save.
	 * @param int    $group_id The meeting's group after the save.
	 * @throws Domain_Error When a cart meeting would be for the whole congregation.
	 */
	private static function assert_cart_group( string $type, int $group_id ): void {
		if ( self::TYPE_CART === $type && self::WHOLE_CONGREGATION === $group_id ) {
			throw new Domain_Error( 'Cart Witnessing is for one group. Choose a group, not the whole congregation.', 403, 'group_forbidden' );
		}
	}

	/**
	 * Refuse a save that names a conductor, brothers who take turns or a
	 * first turn for a Cart Witnessing meeting, instead of dropping them
	 * unseen. Clearing them (null, '' or an empty list) is accepted.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @throws Domain_Error When the request names any of them.
	 */
	private static function refuse_cart_conductor( array $input ): void {
		foreach ( array( 'conductorParticipantId', 'conductorRotation', 'rotationStartDate' ) as $key ) {
			$value = $input[ $key ] ?? null;
			if ( null !== $value && '' !== $value && array() !== $value ) {
				throw new Domain_Error( 'Cart Witnessing has no conductor. Only the group is chosen.', 409, 'conductor_not_eligible' );
			}
		}
	}

	/**
	 * Require the manager's access to a meeting's group. A whole-congregation
	 * meeting needs every active group (Coordinator, Service Overseer,
	 * Secretary).
	 *
	 * @param int $group_id Group id, or 0 for the whole congregation.
	 * @throws Domain_Error When the manager may not plan it.
	 */
	private static function require_meeting_group( int $group_id ): void {
		if ( self::WHOLE_CONGREGATION !== $group_id ) {
			Security::require_group( $group_id, self::CAPABILITY );
			return;
		}
		if ( ! Security::can_all_active_groups( self::CAPABILITY ) ) {
			throw new Domain_Error( 'Only someone who looks after every group can plan meetings for the whole congregation.', 403, 'group_forbidden' );
		}
	}

	/**
	 * Require the manager's access to a repeating meeting: to its group, or
	 * to every group where groups take turns.
	 *
	 * @param array<string,mixed> $arrangement Arrangement row.
	 */
	private static function require_arrangement( array $arrangement ): void {
		if ( self::groups_take_turns( $arrangement ) ) {
			self::require_every_group_for_turns();
			return;
		}
		self::require_meeting_group( (int) $arrangement['group_id'] );
	}

	/**
	 * Require the manager's access to a stored date: to its group, or to every
	 * group where groups take turns, whatever group was chosen for the date,
	 * because skipping or holding one moves everyone's turn.
	 *
	 * @param int                      $group_id    The dated row's group.
	 * @param array<string,mixed>|null $arrangement The date's repeating meeting, or null for a one-off.
	 */
	private static function require_date( int $group_id, ?array $arrangement ): void {
		if ( null !== $arrangement && self::groups_take_turns( $arrangement ) ) {
			self::require_every_group_for_turns();
			return;
		}
		self::require_meeting_group( $group_id );
	}

	/**
	 * Refuse a write that decides on the groups' turns to an account that
	 * does not hold every active group.
	 *
	 * @throws Domain_Error When it does not.
	 */
	private static function require_every_group_for_turns(): void {
		if ( ! Security::can_all_active_groups( self::CAPABILITY ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed plain-text constant, sent as a JSON REST error message.
			throw new Domain_Error( self::GROUP_TURNS_READ_ONLY, 403, 'group_forbidden' );
		}
	}

	/**
	 * Lock and revalidate a meeting's target group before a write, inside the
	 * caller's transaction. The whole congregation has no group row to lock;
	 * it needs every active group.
	 *
	 * @param int $group_id Group id, or 0 for the whole congregation.
	 * @throws \LogicException When called outside a managed transaction.
	 */
	private static function lock_meeting_group_for_write( int $group_id ): void {
		if ( self::WHOLE_CONGREGATION !== $group_id ) {
			Security::lock_active_group_for_write( $group_id, self::CAPABILITY );
			return;
		}
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'A field service meeting write requires a managed transaction.' );
		}
		self::require_meeting_group( $group_id );
	}

	/**
	 * A validated ISO weekday.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When it is not 1 to 7.
	 */
	private static function weekday( mixed $value ): int {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && 1 === preg_match( '/^[1-7]$/', $value ) ) ) {
			throw new Domain_Error( 'Choose a weekday from Monday to Sunday.', 400, 'invalid_weekday' );
		}
		$weekday = (int) $value;
		if ( $weekday < 1 || $weekday > 7 ) {
			throw new Domain_Error( 'Choose a weekday from Monday to Sunday.', 400, 'invalid_weekday' );
		}
		return $weekday;
	}

	/**
	 * A validated site-local start time as HH:MM. One or two digits for the
	 * hour, two for the minutes, with ":", ".", "h" or nothing between them,
	 * so "8:30", "8.30", "8h30", "830" and "0830" are all 08:30: a phone's
	 * number pad may have no ":".
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When it is not a time of day.
	 */
	private static function start_time( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{1,2})\s*[:.hH]?\s*(\d{2})$/D', trim( $value ), $parts ) ) {
			throw new Domain_Error( 'Enter the start time, for example 08:30.', 400, 'invalid_time' );
		}
		$hour   = (int) $parts[1];
		$minute = (int) $parts[2];
		if ( $hour > 23 || $minute > 59 ) {
			throw new Domain_Error( 'Enter the start time, for example 08:30.', 400, 'invalid_time' );
		}
		return sprintf( '%02d:%02d', $hour, $minute );
	}

	/**
	 * A validated status.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When it is not a known status.
	 */
	private static function status( mixed $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, self::STATUSES, true ) ) {
			throw new Domain_Error( 'The meeting status must be scheduled or cancelled.', 400, 'invalid_request' );
		}
		return $value;
	}

	/**
	 * The required location label.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When it is missing or too long.
	 */
	private static function location_label( mixed $value ): string {
		$text = self::text_value( $value, self::LOCATION_LABEL_MAX, 'The location' );
		$text = null === $text ? '' : Input::text( $text, self::LOCATION_LABEL_MAX, 'locationLabel' );
		if ( '' === $text ) {
			throw new Domain_Error( 'Enter where the group meets.', 400, 'location_required' );
		}
		return $text;
	}

	/**
	 * The optional Zoom link or meeting details. Free text, kept as typed
	 * apart from invisible marks and line breaks: it is never shown as HTML.
	 *
	 * @param mixed $value Untrusted value.
	 */
	private static function zoom_url( mixed $value ): ?string {
		$text = self::text_value( $value, self::ZOOM_URL_MAX, 'The Zoom link' );
		if ( null === $text ) {
			return null;
		}
		$text = trim( (string) preg_replace( '/\s+/u', ' ', Input::without_invisible_marks( $text, false ) ) );
		return '' === $text ? null : $text;
	}

	/**
	 * The optional location notes.
	 *
	 * @param mixed $value Untrusted value.
	 */
	private static function location_notes( mixed $value ): ?string {
		$text = self::text_value( $value, self::LOCATION_NOTES_MAX, 'The location notes' );
		if ( null === $text ) {
			return null;
		}
		$text = Input::textarea( $text, self::LOCATION_NOTES_MAX, 'locationNotes' );
		return '' === $text ? null : $text;
	}

	/**
	 * Trimmed text within a character limit, or null when empty.
	 *
	 * @param mixed  $value Untrusted value.
	 * @param int    $max   Most characters.
	 * @param string $label Field name for the message.
	 * @throws Domain_Error When the value is not text, not UTF-8, or too long.
	 */
	private static function text_value( mixed $value, int $max, string $label ): ?string {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
			throw new Domain_Error( 'Meeting details must be text.', 400, 'invalid_request' );
		}
		$text = trim( $value );
		if ( '' === $text ) {
			return null;
		}
		if ( mb_strlen( $text, 'UTF-8' ) > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are serialized as JSON; the label is a fixed string.
			throw new Domain_Error( $label . ' must be at most ' . $max . ' characters.', 400, 'details_too_long' );
		}
		return $text;
	}

	/**
	 * An optional conductor id: null or '' means no conductor.
	 *
	 * @param mixed $value Untrusted value.
	 */
	private static function conductor_id( mixed $value ): ?string {
		return null === $value || '' === $value ? null : Input::id( $value, 'conductorParticipantId' );
	}

	/**
	 * An optional id from the request: absent, null or '' means none.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @param string              $key   Key.
	 */
	private static function optional_id( array $input, string $key ): ?string {
		$value = $input[ $key ] ?? null;
		return null === $value || '' === $value ? null : Input::id( $value, $key );
	}

	/**
	 * A date some days later, or earlier when $days is negative. The sign is
	 * written once: some PHP versions read "+-1 days" as a day later.
	 *
	 * @param string $date Y-m-d.
	 * @param int    $days Days to add.
	 */
	private static function add_days( string $date, int $days ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}

	/**
	 * Ids of the given rows.
	 *
	 * @param list<array<string,mixed>> $rows Rows.
	 * @return list<string>
	 */
	private static function row_ids( array $rows ): array {
		return array_map( static fn( array $row ): string => (string) $row['id'], $rows );
	}

	/**
	 * Conductor ids named by the given rows.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @return list<string>
	 */
	private static function conductor_ids( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			$id = self::nullable_text( $row['conductor_participant_id'] ?? null );
			if ( null !== $id ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * A stored text value, or null when empty.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function nullable_text( mixed $value ): ?string {
		return null === $value || '' === (string) $value ? null : (string) $value;
	}

	/**
	 * A participant's display name.
	 *
	 * @param array<string,mixed> $row Row with first_name and last_name.
	 */
	private static function full_name( array $row ): string {
		return trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
	}

	/**
	 * The conductor a save asks for: one brother, a rotation, or (neither key
	 * sent) what is stored. A non-empty conductorRotation sets the rotation
	 * and clears the one conductor; conductorParticipantId (a brother, or
	 * null) clears the rotation; an empty or null conductorRotation clears it.
	 * The first turn, when none is sent, is the meeting's next date on or
	 * after today; one that is sent must be a date the meeting is held.
	 *
	 * A Cart Witnessing meeting has no conductor and no rotation: a request
	 * that names one is refused, and whatever is stored is cleared.
	 *
	 * @param array<string,mixed>                            $input   Request body.
	 * @param array<string,mixed>|null                       $row     Stored arrangement with its rotation, or null for a new one.
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern When the meeting is held after the save.
	 * @param string                                         $type    The meeting's type after the save.
	 * @return array{set:bool,conductor:?string,rotation:list<string>,start:?string}
	 * @throws Domain_Error When the request is not a valid rotation (rotation_invalid), its first turn is not a date of the meeting, or a cart meeting is given a conductor.
	 */
	private static function conductor_plan( array $input, ?array $row, array $pattern, string $type ): array {
		if ( self::TYPE_CART === $type ) {
			self::refuse_cart_conductor( $input );
			return array(
				'set'       => true,
				'conductor' => null,
				'rotation'  => array(),
				'start'     => null,
			);
		}
		$has_rotation  = array_key_exists( 'conductorRotation', $input );
		$has_conductor = array_key_exists( 'conductorParticipantId', $input );
		$start_input   = $input['rotationStartDate'] ?? null;
		$has_start     = null !== $start_input && '' !== $start_input;
		$rotation      = $has_rotation ? self::rotation_input( $input['conductorRotation'] ) : array();
		$conductor     = $has_conductor ? self::conductor_id( $input['conductorParticipantId'] ) : null;
		if ( array() !== $rotation && null !== $conductor ) {
			throw new Domain_Error( 'Choose one conductor or brothers who take turns, not both.', 400, 'rotation_invalid' );
		}
		if ( $has_start && array() === $rotation ) {
			throw new Domain_Error( 'The first turn needs the brothers who take turns.', 400, 'rotation_invalid' );
		}
		if ( array() !== $rotation ) {
			$start = $has_start ? self::date( $start_input, 'rotationStartDate' ) : Pattern::next_on_or_after( $pattern, Input::today() );
			if ( ! Pattern::is_occurrence( $pattern, $start ) ) {
				throw new Domain_Error( 'The first turn must be on a day the meeting is held.', 400, 'invalid_weekday' );
			}
			return array(
				'set'       => true,
				'conductor' => null,
				'rotation'  => $rotation,
				'start'     => $start,
			);
		}
		if ( $has_rotation || $has_conductor ) {
			return array(
				'set'       => true,
				'conductor' => $has_conductor ? $conductor : ( null === $row ? null : self::nullable_text( $row['conductor_participant_id'] ?? null ) ),
				'rotation'  => array(),
				'start'     => null,
			);
		}
		if ( null === $row ) {
			return array(
				'set'       => false,
				'conductor' => null,
				'rotation'  => array(),
				'start'     => null,
			);
		}
		$stored = self::rotation_of( $row );
		return array(
			'set'       => false,
			'conductor' => array() === $stored ? self::nullable_text( $row['conductor_participant_id'] ?? null ) : null,
			'rotation'  => $stored,
			'start'     => array() === $stored ? null : self::nullable_text( $row['rotation_start_date'] ?? null ),
		);
	}

	/**
	 * A requested rotation: 2 to 12 different brothers' ids in order, or an
	 * empty list (none) for null or [].
	 *
	 * @param mixed $value Untrusted value.
	 * @return list<string>
	 * @throws Domain_Error When it is not such a list.
	 */
	private static function rotation_input( mixed $value ): array {
		if ( null === $value ) {
			return array();
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_ROTATION_CONDUCTORS ) {
			throw new Domain_Error( 'Choose 2 to 12 different brothers to take turns.', 400, 'rotation_invalid' );
		}
		$ids = array();
		foreach ( $value as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) || in_array( $id, $ids, true ) ) {
				throw new Domain_Error( 'Choose 2 to 12 different brothers to take turns.', 400, 'rotation_invalid' );
			}
			$ids[] = $id;
		}
		if ( array() !== $ids && count( $ids ) < self::MIN_ROTATION_CONDUCTORS ) {
			throw new Domain_Error( 'Choose 2 to 12 different brothers to take turns.', 400, 'rotation_invalid' );
		}
		return $ids;
	}

	/**
	 * A kept rotation after the meeting's pattern changes (another weekday,
	 * weekly to monthly or back, or another week of the month): the first
	 * turn is the new pattern's next meeting, and the list is turned so the
	 * brother who was due at the next meeting under the old pattern stays
	 * next. A meeting held earlier today counts as done.
	 *
	 * @param array{set:bool,conductor:?string,rotation:list<string>,start:?string} $plan        The rotation to keep.
	 * @param string[]                                                              $stored      The stored rotation.
	 * @param array{repeat:string,weekday:int,monthWeek:int}                        $old_pattern The pattern before the save.
	 * @param string                                                                $old_time    The start time before the save.
	 * @param array{repeat:string,weekday:int,monthWeek:int}                        $new_pattern The pattern after the save.
	 * @param string                                                                $new_time    The start time after the save.
	 * @phpstan-param list<string> $stored
	 * @return array{set:bool,conductor:?string,rotation:list<string>,start:?string}
	 */
	private static function turned_rotation( array $plan, array $stored, array $old_pattern, string $old_time, array $new_pattern, string $new_time ): array {
		$due              = self::due_brother( $stored, $old_pattern, $plan['start'], self::upcoming_date( $old_pattern, $old_time ) );
		$plan['rotation'] = self::rotation_from( $plan['rotation'], $stored, $due );
		$plan['start']    = self::upcoming_date( $new_pattern, $new_time );
		return $plan;
	}

	/**
	 * A changed list of brothers saved with the stored first turn, when that
	 * turn is already past: the brothers' turns would be counted afresh from
	 * that old date, so whoever is due next could jump. Instead the first
	 * turn moves to the next meeting and the list is turned so the brother
	 * who was due there stays next (or, if he was taken off, the next one
	 * after him who is still on it). A newly chosen first turn, an unchanged
	 * list, or a first turn still ahead is kept as sent.
	 *
	 * @param array{set:bool,conductor:?string,rotation:list<string>,start:?string} $plan           The requested rotation.
	 * @param array<string,mixed>                                                   $row            Stored arrangement with its rotation.
	 * @param array{repeat:string,weekday:int,monthWeek:int}                        $pattern        The pattern after the save.
	 * @param bool                                                                  $pattern_change Whether the weekday, the repeat or the week of the month changes.
	 * @param string                                                                $start_time     The start time after the save.
	 * @return array{set:bool,conductor:?string,rotation:list<string>,start:?string}
	 */
	private static function continued_rotation( array $plan, array $row, array $pattern, bool $pattern_change, string $start_time ): array {
		$stored       = self::rotation_of( $row );
		$stored_start = self::nullable_text( $row['rotation_start_date'] ?? null );
		if ( $pattern_change || ! self::rotates( $row ) || $stored === $plan['rotation'] || $stored_start !== $plan['start'] ) {
			return $plan;
		}
		$next = self::upcoming_date( $pattern, $start_time );
		if ( null === $stored_start || $stored_start >= $next ) {
			return $plan;
		}
		$plan['rotation'] = self::rotation_from( $plan['rotation'], $stored, self::due_brother( $stored, $pattern, $stored_start, $next ) );
		$plan['start']    = $next;
		return $plan;
	}

	/**
	 * The stored rotation's brother for a date, or null without one (or
	 * before its first turn).
	 *
	 * @param string[]                                       $stored  Stored rotation.
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern The pattern the turns are counted by.
	 * @param string|null                                    $start   Its first turn.
	 * @param string                                         $date    The date.
	 * @phpstan-param list<string> $stored
	 */
	private static function due_brother( array $stored, array $pattern, ?string $start, string $date ): ?string {
		if ( count( $stored ) < self::MIN_ROTATION_CONDUCTORS || null === $start || $date < $start ) {
			return null;
		}
		return $stored[ Pattern::turn( count( $stored ), $pattern, $start, $date ) ];
	}

	/**
	 * A list turned to start at the brother due next: $due when he is on
	 * it, else the first brother after $due in the stored order who is.
	 * Unchanged when there is no such brother.
	 *
	 * @param string[]    $rotation New list.
	 * @param string[]    $stored   Stored list.
	 * @param string|null $due      Brother due next under the stored list.
	 * @phpstan-param list<string> $rotation
	 * @phpstan-param list<string> $stored
	 * @return list<string>
	 */
	private static function rotation_from( array $rotation, array $stored, ?string $due ): array {
		if ( null === $due ) {
			return $rotation;
		}
		$from  = array_search( $due, $stored, true );
		$count = count( $stored );
		for ( $step = 0; false !== $from && $step < $count; $step++ ) {
			$at = array_search( $stored[ ( $from + $step ) % $count ], $rotation, true );
			if ( false !== $at ) {
				return array_merge( array_slice( $rotation, $at ), array_slice( $rotation, 0, $at ) );
			}
		}
		return $rotation;
	}

	/**
	 * The next meeting of a pattern: today when it has not started yet
	 * (site time), else the pattern's next date after today.
	 *
	 * @param array{repeat:string,weekday:int,monthWeek:int} $pattern    The pattern.
	 * @param string                                         $start_time Start time, H:i.
	 */
	private static function upcoming_date( array $pattern, string $start_time ): string {
		$today = Input::today();
		$date  = Pattern::next_on_or_after( $pattern, $today );
		if ( self::has_started( $date, $start_time ) ) {
			$date = Pattern::next_on_or_after( $pattern, self::add_days( $today, 1 ) );
		}
		return $date;
	}

	/**
	 * Require every brother of a rotation to be an active elder or
	 * ministerial servant who is a member on its first turn. Being away is
	 * not checked: the rotation flags that date instead.
	 *
	 * @param array{set:bool,conductor:?string,rotation:list<string>,start:?string} $plan    The conductor plan.
	 * @param array{repeat:string,weekday:int,monthWeek:int}                        $pattern When the meeting is held after the save.
	 */
	private static function assert_rotation( array $plan, array $pattern ): void {
		if ( array() === $plan['rotation'] || null === $plan['start'] ) {
			return;
		}
		// A first turn already past (a reordered older rotation) is checked
		// on the next meeting instead, so a brother who joined since is
		// not refused.
		$next  = Pattern::next_on_or_after( $pattern, Input::today() );
		$check = $plan['start'] > $next ? $plan['start'] : $next;
		foreach ( $plan['rotation'] as $participant_id ) {
			self::assert_conductor( $participant_id, $check, false );
		}
	}

	/**
	 * Store an arrangement's rotation in place of the one it had, inside the
	 * caller's transaction. An empty list removes it.
	 *
	 * @param string   $arrangement_id Arrangement id.
	 * @param string[] $rotation       Brothers in turn order.
	 * @phpstan-param list<string> $rotation
	 */
	private static function replace_rotation( string $arrangement_id, array $rotation ): void {
		global $wpdb;
		$table = Tables::name( 'field_service_meeting_rotations' );
		Db::clear_error();
		$removed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE arrangement_id = %s', $table, $arrangement_id ) );
		Db::assert_write( false === $removed ? false : (int) $removed, 'The conductor rotation could not be saved.' );
		foreach ( $rotation as $position => $participant_id ) {
			Db::assert_write(
				$wpdb->insert(
					$table,
					array(
						'arrangement_id' => $arrangement_id,
						'position'       => $position,
						'participant_id' => $participant_id,
					),
					array( '%s', '%d', '%s' )
				),
				'The conductor rotation could not be saved.'
			);
		}
	}

	/**
	 * Arrangement rows with their rotations (key _rotation), read in one
	 * bounded query, and with the groups that take turns (key _group_turns).
	 *
	 * @param list<array<string,mixed>> $rows Arrangement rows.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the rotations cannot be read safely.
	 */
	private static function with_rotations( array $rows ): array {
		global $wpdb;
		if ( array() === $rows ) {
			return $rows;
		}
		$ids = self::row_ids( $rows );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %s placeholders and every value is a prepare argument.
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT arrangement_id, position, participant_id FROM %i WHERE arrangement_id IN ({$in}) ORDER BY arrangement_id, position LIMIT %d",
				...array_merge( array( Tables::name( 'field_service_meeting_rotations' ) ), $ids, array( count( $ids ) * self::MAX_ROTATION_CONDUCTORS ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $found ) ) {
			throw new \RuntimeException( 'The conductor rotations could not be read safely.' );
		}
		$lists = array();
		foreach ( $found as $entry ) {
			$lists[ (string) $entry['arrangement_id'] ][] = (string) $entry['participant_id'];
		}
		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['_rotation'] = $lists[ (string) $row['id'] ] ?? array();
		}
		return self::with_group_turns( $rows );
	}

	/**
	 * One arrangement row with its rotation, or null.
	 *
	 * @param array<string,mixed>|null $row Arrangement row.
	 * @return array<string,mixed>|null
	 */
	private static function with_rotation( ?array $row ): ?array {
		return null === $row ? null : self::with_rotations( array( $row ) )[0];
	}

	/**
	 * The rotation read into an arrangement row.
	 *
	 * @param array<string,mixed> $row Arrangement row from with_rotations().
	 * @return list<string>
	 */
	private static function rotation_of( array $row ): array {
		$rotation = $row['_rotation'] ?? array();
		return is_array( $rotation ) ? array_values( array_filter( $rotation, 'is_string' ) ) : array();
	}

	/**
	 * Whether an arrangement row has a rotation it can follow.
	 *
	 * @param array<string,mixed> $row Arrangement row from with_rotations().
	 */
	private static function rotates( array $row ): bool {
		return count( self::rotation_of( $row ) ) >= self::MIN_ROTATION_CONDUCTORS
			&& null !== self::nullable_text( $row['rotation_start_date'] ?? null );
	}

	/**
	 * The conductor a repeating meeting has on a date: the rotation's brother
	 * for that date (none before its first turn), or its one conductor. The
	 * turn is counted by the meeting's pattern, one brother per meeting:
	 * week by week, or month by month. Cart Witnessing has none.
	 *
	 * @param array<string,mixed> $arrangement Arrangement row from with_rotations().
	 * @param string              $date        A date on which the meeting is held.
	 */
	private static function conductor_on( array $arrangement, string $date ): ?string {
		if ( self::TYPE_CART === self::type_of( $arrangement ) ) {
			return null;
		}
		if ( ! self::rotates( $arrangement ) ) {
			return self::nullable_text( $arrangement['conductor_participant_id'] ?? null );
		}
		$start = (string) $arrangement['rotation_start_date'];
		if ( $date < $start ) {
			// Dates before the first turn have no brother yet.
			return null;
		}
		$rotation = self::rotation_of( $arrangement );
		return $rotation[ Pattern::turn( count( $rotation ), Pattern::of( $arrangement ), $start, $date ) ];
	}

	/**
	 * Every brother named in the rotations of the given arrangements.
	 *
	 * @param array<int,array<string,mixed>> $rows Arrangement rows from with_rotations().
	 * @return list<string>
	 */
	private static function rotation_ids( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			foreach ( self::rotation_of( $row ) as $id ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The participant rows of everyone who conducts one of the meetings, or
	 * takes turns at one, keyed by id, read once in one bounded query, so
	 * whether each is away can be told per date.
	 *
	 * @param array<int,array<string,mixed>> $arrangements Arrangement rows from with_rotations().
	 * @param array<int,array<string,mixed>> $occurrences  Meetings from occurrences().
	 * @return array<string,array<string,mixed>>
	 * @throws \RuntimeException When the rows cannot be read safely.
	 */
	private static function conductor_people( array $arrangements, array $occurrences ): array {
		global $wpdb;
		$rotating = array_filter(
			$arrangements,
			static fn( array $row ): bool => self::rotates( $row )
		);
		$ids      = array_values( array_unique( array_merge( self::rotation_ids( $rotating ), self::conductor_ids( array_column( $occurrences, 'source' ) ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %s placeholders and every value is a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, group_id, first_name, last_name, gender, active, is_elder, is_ministerial_servant, join_date, leave_date, away_periods, private_payload_encrypted FROM %i WHERE id IN ({$in})",
				Tables::name( 'participants' ),
				...$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The brothers who conduct could not be read safely.' );
		}
		$people = array();
		foreach ( $rows as $row ) {
			$people[ (string) $row['id'] ] = $row;
		}
		return $people;
	}

	/**
	 * Whether a brother is away on a date by the Service Schedule's
	 * whole-week reading. Away dates that cannot be read count as not away
	 * and are reported, so one bad row never hides the meetings.
	 *
	 * @param array<string,mixed>|null $person Participant row, or null when gone.
	 * @param string                   $date   Date.
	 */
	private static function away_on( ?array $person, string $date ): bool {
		if ( null === $person ) {
			return false;
		}
		try {
			return Service_Schedule::is_away_on_date( $person, $date );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'field_service_meetings', 'away_unreadable' );
			return false;
		}
	}

	/**
	 * The dates of a list a brother is away on, by the same rule as away_on().
	 *
	 * @param array<string,mixed> $person Participant row.
	 * @param string[]            $dates  Dates.
	 * @return list<string>
	 */
	private static function away_dates( array $person, array $dates ): array {
		if ( array() === $dates ) {
			return array();
		}
		try {
			return Service_Schedule::away_dates_among( $person, $dates );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'field_service_meetings', 'away_unreadable' );
			return array();
		}
	}

	/**
	 * Whether groups take turns on a repeating meeting: Cart Witnessing with
	 * group 0. Every other cart meeting is for one real group.
	 *
	 * @param array<string,mixed> $row Arrangement row.
	 */
	private static function groups_take_turns( array $row ): bool {
		return self::TYPE_CART === self::type_of( $row ) && self::WHOLE_CONGREGATION === (int) ( $row['group_id'] ?? 0 );
	}

	/**
	 * Arrangement rows with the groups that take turns on them (key
	 * _group_turns), read in one bounded query. Nothing is read when no row
	 * has any.
	 *
	 * @param list<array<string,mixed>> $rows Arrangement rows.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the groups cannot be read safely.
	 */
	private static function with_group_turns( array $rows ): array {
		global $wpdb;
		$ids = self::row_ids( array_values( array_filter( $rows, static fn( array $row ): bool => self::groups_take_turns( $row ) ) ) );
		if ( array() === $ids ) {
			return $rows;
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %s placeholders and every value is a prepare argument.
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT arrangement_id, position, group_id FROM %i WHERE arrangement_id IN ({$in}) ORDER BY arrangement_id, position LIMIT %d",
				...array_merge( array( Tables::name( 'field_service_meeting_group_turns' ) ), $ids, array( count( $ids ) * self::MAX_GROUP_TURNS ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $found ) ) {
			throw new \RuntimeException( 'The groups that take turns could not be read safely.' );
		}
		$lists = array();
		foreach ( $found as $entry ) {
			$lists[ (string) $entry['arrangement_id'] ][] = (int) $entry['group_id'];
		}
		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['_group_turns'] = $lists[ (string) $row['id'] ] ?? array();
		}
		return $rows;
	}

	/**
	 * The stored groups that take turns, deactivated ones too, in order from
	 * the stored first turn.
	 *
	 * @param array<string,mixed> $row Arrangement row from with_group_turns().
	 * @return list<int>
	 */
	private static function group_turns_of( array $row ): array {
		$groups = $row['_group_turns'] ?? array();
		return is_array( $groups ) ? array_values( array_map( 'intval', $groups ) ) : array();
	}

	/**
	 * The stored first turn of a meeting whose groups take turns.
	 *
	 * @param array<string,mixed> $row Arrangement row.
	 */
	private static function first_turn( array $row ): string {
		return self::nullable_text( $row['group_turns_start_date'] ?? null ) ?? Pattern::next_on_or_after( Pattern::of( $row ), Input::today() );
	}

	/**
	 * Store the groups that take turns in place of those an arrangement had,
	 * inside the caller's transaction. An empty list removes them.
	 *
	 * @param string $arrangement_id Arrangement id.
	 * @param int[]  $groups         Groups in order from the first turn.
	 * @phpstan-param list<int> $groups
	 */
	private static function replace_group_turns( string $arrangement_id, array $groups ): void {
		global $wpdb;
		$table = Tables::name( 'field_service_meeting_group_turns' );
		Db::clear_error();
		$removed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE arrangement_id = %s', $table, $arrangement_id ) );
		Db::assert_write( false === $removed ? false : (int) $removed, 'The groups that take turns could not be saved.' );
		foreach ( $groups as $position => $group_id ) {
			Db::assert_write(
				$wpdb->insert(
					$table,
					array(
						'arrangement_id' => $arrangement_id,
						'position'       => $position,
						'group_id'       => $group_id,
					),
					array( '%s', '%d', '%d' )
				),
				'The groups that take turns could not be saved.'
			);
		}
	}

	/**
	 * Arrangement rows with the turns of their groups counted up to a date
	 * (key _turns), for those whose groups take turns.
	 *
	 * @param list<array<string,mixed>> $rows Arrangement rows from with_group_turns().
	 * @param string                    $to   Last date asked, Y-m-d.
	 * @param bool                      $next Whether each meeting's next dates are needed too, however short the range is.
	 * @return list<array<string,mixed>>
	 */
	private static function with_counted_turns( array $rows, string $to, bool $next = false ): array {
		$active = null;
		foreach ( $rows as $index => $row ) {
			if ( self::groups_take_turns( $row ) ) {
				$active                   = $active ?? self::every_group( array() );
				$rows[ $index ]['_turns'] = self::counted_turns( $row, $active, $to, $next );
			}
		}
		return $rows;
	}

	/**
	 * Every date of a meeting whose groups take turns, from its first turn to
	 * a date, with the group that goes. The count starts at the stored first
	 * turn, whatever range was asked for, and answers as if everything before
	 * today was already left behind (roll_group_turns() stores that).
	 *
	 * @param array<string,mixed> $row    Arrangement row from with_group_turns().
	 * @param int[]               $active Every active group.
	 * @param string              $to     Last date asked, Y-m-d.
	 * @param bool                $next   Whether the meeting's next dates are needed too.
	 * @phpstan-param list<int> $active
	 * @return array<string,mixed> The first turn, the active groups in order from it, and the dates by Y-m-d.
	 * @phpstan-return Counted_Turns
	 */
	private static function counted_turns( array $row, array $active, string $to, bool $next ): array {
		$pattern = Pattern::of( $row );
		$start   = self::first_turn( $row );
		$today   = Input::today();
		if ( $next ) {
			$last = Pattern::next_on_or_after( $pattern, max( $start, $today ) );
			for ( $more = self::GROUP_TURN_DATES[ $pattern['repeat'] ] - 1; $more > 0; $more-- ) {
				$last = Pattern::next_on_or_after( $pattern, self::add_days( $last, 1 ) );
			}
			$to = max( $to, $last );
		}
		$history = self::turn_history( (string) $row['id'], $pattern, $start, max( $to, $today ), $active );
		$groups  = array_values( array_intersect( self::group_turns_of( $row ), $active ) );
		$rolled  = Group_Turns::rolled( $pattern, $start, $groups, $history['stored'], $history['special'], $today );
		$dates   = array();
		foreach ( Group_Turns::dates( $pattern, $rolled['startDate'], $rolled['groups'], $history['stored'], $history['special'], $rolled['startDate'], $to ) as $turn ) {
			$date           = $turn['date'];
			$dates[ $date ] = $turn + array(
				'specialWeek' => in_array( $date, $history['special'], true ),
				'events'      => $history['events'][ $date ] ?? array(),
				'row'         => $history['rows'][ $date ] ?? null,
			);
		}
		return array(
			'startDate' => $rolled['startDate'],
			'groups'    => $rolled['groups'],
			'dates'     => $dates,
		);
	}

	/**
	 * The turns counted into an arrangement row.
	 *
	 * @param array<string,mixed> $row Arrangement row from with_counted_turns().
	 * @return array<string,mixed>
	 * @phpstan-return Counted_Turns
	 */
	private static function turns_of( array $row ): array {
		return $row['_turns'] ?? array(
			'startDate' => self::first_turn( $row ),
			'groups'    => array(),
			'dates'     => array(),
		);
	}

	/**
	 * All that decides on the turns from a meeting's first turn to a date: the
	 * dates stored for it, and the congregation's events week by week. A week
	 * is special when an event cancels its weekend meeting, for a meeting on a
	 * Saturday or Sunday, or else its midweek meeting.
	 *
	 * The stored dates are read by the meeting alone, also one with a chosen
	 * group that is no longer active: its status still counts.
	 *
	 * @param string $id      Arrangement id, or '' for a meeting not stored yet.
	 * @param array  $pattern When the meeting is held.
	 * @param string $start   The first turn, Y-m-d.
	 * @param string $to      Last date needed, Y-m-d.
	 * @param int[]  $active  Every active group.
	 * @phpstan-param Pattern_Shape $pattern
	 * @phpstan-param list<int> $active
	 * @return array{rows:array<string,array<string,mixed>>,stored:array<string,array{status:string,groupId:int,turnMovesOn:bool}>,special:list<string>,events:array<string,list<array{type:string,label:string}>>}
	 */
	private static function turn_history( string $id, array $pattern, string $start, string $to, array $active ): array {
		$rows    = '' === $id ? array() : self::stored_dates( $id, $start, $to );
		$public  = self::events_of_weeks( $start, $to );
		$cancels = $pattern['weekday'] >= 6 ? 'cancelsWeekend' : 'cancelsMidweek';
		$special = array();
		$events  = array();
		foreach ( Pattern::between( $pattern, $start, $to ) as $date ) {
			[ $monday, $sunday ] = self::week_of( $date );
			$week                = array_values( array_filter( $public, static fn( array $event ): bool => $event['startDate'] <= $sunday && $event['endDate'] >= $monday ) );
			$events[ $date ]     = array_map(
				static fn( array $event ): array => array(
					'type'  => $event['type'],
					'label' => $event['label'],
				),
				$week
			);
			if ( in_array( true, array_column( $week, $cancels ), true ) ) {
				$special[] = $date;
			}
		}
		return array(
			'rows'    => array_column( $rows, null, 'occurrence_date' ),
			'stored'  => Group_Turns::stored( $rows, $active ),
			'special' => $special,
			'events'  => $events,
		);
	}

	/**
	 * Every date stored for an arrangement in a range, whatever its group.
	 *
	 * @param string $id   Arrangement id.
	 * @param string $from First date, Y-m-d.
	 * @param string $to   Last date, Y-m-d.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the dates cannot be read safely.
	 * @throws Domain_Error When there are too many to count the turns from.
	 */
	private static function stored_dates( string $id, string $from, string $to ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE arrangement_id = %s AND occurrence_date BETWEEN %s AND %s ORDER BY occurrence_date LIMIT %d',
				Tables::name( 'field_service_meeting_occurrences' ),
				$id,
				$from,
				$to,
				self::MAX_MEETINGS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Field service meeting dates could not be read safely.' );
		}
		if ( count( $rows ) > self::MAX_MEETINGS ) {
			throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
		}
		return array_values( $rows );
	}

	/**
	 * The congregation's events in the weeks of a range, whole weeks at both
	 * ends: an assembly on Sunday is in the week of the Saturday before it.
	 *
	 * @param string $from First date, Y-m-d.
	 * @param string $to   Last date, Y-m-d.
	 * @return list<array{id:string,type:string,label:string,startDate:string,endDate:string,cancelsMidweek:bool,cancelsWeekend:bool}>
	 * @throws Domain_Error When there may be more than can be read at once: the turns are never counted from some of them.
	 */
	private static function events_of_weeks( string $from, string $to ): array {
		$events = Events::public_events_between( self::week_of( $from )[0], self::week_of( $to )[1], Events::MOBILE_MAX_EVENTS );
		if ( count( $events ) >= Events::MOBILE_MAX_EVENTS ) {
			throw new Domain_Error( 'Choose a shorter date range.', 400, 'range_too_long' );
		}
		return $events;
	}

	/**
	 * The Monday and the Sunday of a date's week.
	 *
	 * @param string $date Y-m-d.
	 * @return array{0:string,1:string}
	 */
	private static function week_of( string $date ): array {
		$monday = ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( 'monday this week' )->format( 'Y-m-d' );
		return array( $monday, self::add_days( $monday, 6 ) );
	}

	/**
	 * The dates in a range of a meeting whose groups take turns, in the shape
	 * of occurrences(). The source's group is who goes: the group chosen for
	 * the date, else the one whose turn it is.
	 *
	 * @param array<string,mixed> $arrangement Arrangement row from with_counted_turns().
	 * @param string              $from        First date, Y-m-d.
	 * @param string              $to          Last date, Y-m-d.
	 * @return list<array<string,mixed>>
	 * @phpstan-return list<Occurrence>
	 */
	private static function turn_occurrences( array $arrangement, string $from, string $to ): array {
		$repeat = Pattern::of( $arrangement )['repeat'];
		$out    = array();
		foreach ( self::turns_of( $arrangement )['dates'] as $date => $turn ) {
			if ( $date < $from || $date > $to ) {
				continue;
			}
			$out[] = array(
				'date'          => $date,
				'arrangementId' => (string) $arrangement['id'],
				'row'           => $turn['row'],
				'source'        => array( 'group_id' => $turn['groupId'] ) + ( $turn['row'] ?? $arrangement ),
				'arrangement'   => $arrangement,
				'repeat'        => $repeat,
				'groupTurn'     => $turn,
			);
		}
		return $out;
	}

	/**
	 * Every active group's name when groups take turns on one of the meetings:
	 * whoever sees such a meeting sees who goes on each of its dates.
	 *
	 * @param array<int,array<string,mixed>> $arrangements Arrangement rows.
	 * @return array<int,string> Names by group id.
	 */
	private static function turn_labels( array $arrangements ): array {
		if ( array() === array_filter( $arrangements, static fn( array $row ): bool => self::groups_take_turns( $row ) ) ) {
			return array();
		}
		return array_column( Groups::active_labels( self::every_group( array() ) ), 'label', 'id' );
	}

	/**
	 * A meeting's turns with everything before a day left behind: the first
	 * turn is its next date from then on, and the stored list is turned so the
	 * group due then comes first. Deactivated groups keep their places.
	 *
	 * @param string $id      Arrangement id, or '' for a meeting not stored yet.
	 * @param array  $pattern When the meeting is held.
	 * @param string $start   The first turn, Y-m-d.
	 * @param int[]  $groups  The groups in order, deactivated ones too.
	 * @param string $day     The day to start from, Y-m-d.
	 * @phpstan-param Pattern_Shape $pattern
	 * @phpstan-param list<int> $groups
	 * @return array{startDate:string,groups:list<int>}
	 */
	private static function rolled_turns( string $id, array $pattern, string $start, array $groups, string $day ): array {
		if ( $start < $day ) {
			$active  = self::every_group( array() );
			$history = self::turn_history( $id, $pattern, $start, $day, $active );
			$rolled  = Group_Turns::rolled( $pattern, $start, array_values( array_intersect( $groups, $active ) ), $history['stored'], $history['special'], $day );
			$start   = $rolled['startDate'];
			$groups  = array() === $rolled['groups'] ? $groups : Group_Turns::turned( $groups, $rolled['groups'][0] );
		}
		return array(
			'startDate' => $start,
			'groups'    => $groups,
		);
	}

	/**
	 * A meeting whose groups take turns with its first turn moved forward to
	 * today or later, and stored so. Nobody sees a difference: every read
	 * counts that way already. So the row version stays as it is. Runs inside
	 * the caller's transaction.
	 *
	 * @param array<string,mixed> $row Arrangement row from with_group_turns().
	 * @param string|null         $day A later day to start from, Y-m-d; today when null.
	 * @return array<string,mixed> The row as it is now.
	 */
	private static function rolled_forward( array $row, ?string $day = null ): array {
		global $wpdb;
		$list  = self::group_turns_of( $row );
		$start = self::first_turn( $row );
		$turns = self::rolled_turns( (string) $row['id'], Pattern::of( $row ), $start, $list, $day ?? Input::today() );
		if ( $turns['startDate'] === $start ) {
			return $row;
		}
		Db::assert_write(
			$wpdb->update( Tables::name( 'field_service_meeting_arrangements' ), array( 'group_turns_start_date' => $turns['startDate'] ), array( 'id' => (string) $row['id'] ) ),
			'The groups that take turns could not be saved.'
		);
		if ( $turns['groups'] !== $list ) {
			self::replace_group_turns( (string) $row['id'], $turns['groups'] );
		}
		$row['group_turns_start_date'] = $turns['startDate'];
		$row['_group_turns']           = $turns['groups'];
		return $row;
	}

	/**
	 * Move the first turn of every meeting whose groups take turns forward to
	 * today or later, so that what changes about a week that is over (an event
	 * removed, a group deactivated) never moves a turn to come. Run hourly
	 * under the provisioning lock, which every other write to these meetings
	 * takes; one transaction for each meeting. One that cannot be moved does
	 * not keep the others from it: its failure is thrown once they are done.
	 *
	 * Turns that belong to no meeting are removed first. A plugin from before
	 * 0.1.334 leaves them behind when it retires such a meeting or gives it to
	 * one group, and they would keep their groups from being deleted.
	 *
	 * @return int How many meetings were moved.
	 * @throws \RuntimeException When the meetings cannot be read safely.
	 */
	public static function roll_group_turns(): int {
		global $wpdb;
		$today = Input::today();
		Db::clear_error();
		$left = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE arrangement_id NOT IN ( SELECT id FROM %i WHERE meeting_type = %s AND group_id = %d )',
				Tables::name( 'field_service_meeting_group_turns' ),
				Tables::name( 'field_service_meeting_arrangements' ),
				self::TYPE_CART,
				self::WHOLE_CONGREGATION
			)
		);
		Db::assert_write( false === $left ? false : (int) $left, 'Turns that belong to no meeting could not be removed.' );
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE group_turns_start_date < %s ORDER BY id LIMIT %d',
				Tables::name( 'field_service_meeting_arrangements' ),
				$today,
				self::MAX_ARRANGEMENTS
			)
		);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new \RuntimeException( 'Field service meetings could not be read safely.' );
		}
		$moved   = 0;
		$failure = null;
		foreach ( $ids as $id ) {
			try {
				$moved += Db::transaction(
					static function () use ( $id, $today ): int {
						$row = self::arrangement_row( (string) $id, true );
						if ( null === $row || ! self::groups_take_turns( $row ) || self::first_turn( $row ) >= $today ) {
							return 0;
						}
						self::rolled_forward( self::with_group_turns( array( $row ) )[0] );
						return 1;
					}
				);
			} catch ( \Throwable $error ) {
				$failure = $failure ?? $error;
			}
		}
		if ( null !== $failure ) {
			throw $failure;
		}
		return $moved;
	}

	/**
	 * Give a group's turns to the group it is combined into, wherever groups
	 * take turns: it takes the old one's place, and when both had one the
	 * earlier place stays. A list with one group left stays a list. Runs in
	 * the transaction that combines the groups, while both are active and
	 * before the dates chosen for the old group move, so the turns are first
	 * moved forward as they were.
	 *
	 * @param int    $source_id The group that is no more.
	 * @param int    $target_id The group it is combined into.
	 * @param string $now       The transaction's time (UTC).
	 * @return int How many meetings changed.
	 * @throws \LogicException When called outside a managed transaction.
	 */
	public static function combine_group_turns( int $source_id, int $target_id, string $now ): int {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Combining the turns of two groups requires a managed transaction.' );
		}
		$changed = 0;
		foreach ( self::meetings_with_turns_of( $source_id ) as $id => $row ) {
			$row = self::rolled_forward( $row );
			self::replace_group_turns( (string) $id, Group_Turns::combined( self::group_turns_of( $row ), $source_id, $target_id ) );
			Db::assert_write(
				$wpdb->update(
					Tables::name( 'field_service_meeting_arrangements' ),
					array(
						'row_version' => self::next_row_version( $row ),
						'updated_at'  => $now,
					),
					array( 'id' => (string) $id )
				),
				'The groups that take turns could not be saved.'
			);
			++$changed;
		}
		return $changed;
	}

	/**
	 * Before a group becomes active or inactive, leave the turns that are over
	 * behind wherever it takes turns: the count is over the active groups, so
	 * the change would otherwise count the past anew and move the turns to
	 * come. A meeting that has begun today stays listed while the list begins
	 * with the group that went and that group stays active; otherwise its turn
	 * is left behind too. Runs in the transaction that changes the group,
	 * before it does. The row version goes up: who went before can no longer be
	 * read back from the list, so one from an older page has to be made anew.
	 *
	 * @param int $group_id The group that is about to change.
	 * @throws \LogicException When called outside a managed transaction.
	 */
	public static function leave_past_turns( int $group_id ): void {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Leaving past turns behind requires a managed transaction.' );
		}
		foreach ( self::meetings_with_turns_of( $group_id ) as $row ) {
			$row  = self::rolled_forward( $row );
			$went = self::turn_group_on( $row, Input::today() );
			if ( null === $went || $group_id === $went || self::group_turns_of( $row )[0] !== $went ) {
				self::rolled_forward( $row, self::first_open_day( $row, (string) $row['start_time'] ) );
			}
			Db::assert_write(
				$wpdb->update(
					Tables::name( 'field_service_meeting_arrangements' ),
					array(
						'row_version' => self::next_row_version( $row ),
						'updated_at'  => Input::now(),
					),
					array( 'id' => (string) $row['id'] )
				),
				'The groups that take turns could not be saved.'
			);
		}
	}

	/**
	 * The meetings on which a group takes turns, locked in the order of their
	 * ids. Turns a plugin from before 0.1.334 left behind without their
	 * meeting are removed (see roll_group_turns()).
	 *
	 * @param int $group_id The group.
	 * @return array<string,array<string,mixed>> Arrangement rows from with_group_turns() by id.
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function meetings_with_turns_of( int $group_id ): array {
		global $wpdb;
		Db::clear_error();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT arrangement_id FROM %i WHERE group_id = %d ORDER BY arrangement_id',
				Tables::name( 'field_service_meeting_group_turns' ),
				$group_id
			)
		);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new \RuntimeException( 'The groups that take turns could not be read safely.' );
		}
		$rows = array();
		foreach ( $ids as $id ) {
			$row = self::arrangement_row( (string) $id, true );
			if ( null === $row || ! self::groups_take_turns( $row ) ) {
				self::replace_group_turns( (string) $id, array() );
				continue;
			}
			$rows[ (string) $id ] = self::with_group_turns( array( $row ) )[0];
		}
		return $rows;
	}

	/**
	 * The groups a save asks to take turns: 2 to 12 different ones in order,
	 * an empty list to end the turns (null or []), or null when the request
	 * says nothing of them.
	 *
	 * @param array<string,mixed>      $input Request body.
	 * @param array<string,mixed>|null $row   Stored arrangement, or null for a new one.
	 * @return list<int>|null
	 * @throws Domain_Error When it is not such a list, or a first turn is missing or has no list.
	 */
	private static function group_turns_input( array $input, ?array $row ): ?array {
		$value  = $input['groupTurns'] ?? null;
		$start  = $input['groupTurnsStartDate'] ?? null;
		$groups = array();
		if ( null !== $value ) {
			if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed plain-text constant, sent as a JSON REST error message.
				throw new Domain_Error( self::GROUP_TURNS_PROBLEM, 400, 'invalid_request' );
			}
			$groups = array_map( static fn( mixed $id ): int => Input::integer( $id, 1, 65535, 'groupTurns' ), $value );
			$count  = count( $groups );
			if ( $count > 0 && ( $count < self::MIN_GROUP_TURNS || $count > self::MAX_GROUP_TURNS || count( array_unique( $groups ) ) !== $count ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed plain-text constant, sent as a JSON REST error message.
				throw new Domain_Error( self::GROUP_TURNS_PROBLEM, 400, 'invalid_request' );
			}
		}
		$has_start = null !== $start && '' !== $start;
		if ( $has_start && array() === $groups ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed plain-text constant, sent as a JSON REST error message.
			throw new Domain_Error( self::GROUP_TURNS_PROBLEM, 400, 'invalid_request' );
		}
		if ( ! $has_start && array() !== $groups && null !== $row && self::groups_take_turns( $row ) ) {
			throw new Domain_Error( 'groupTurnsStartDate is required to change the groups that take turns.', 400, 'invalid_request' );
		}
		return array_key_exists( 'groupTurns', $input ) ? $groups : null;
	}

	/**
	 * Whether groups take turns on a meeting after a save: a list starts the
	 * turns or changes them, an empty one or another type ends them.
	 *
	 * @param int[]|null               $groups The list from group_turns_input().
	 * @param string                   $type   The meeting's type after the save.
	 * @param array<string,mixed>|null $row    Stored arrangement, or null for a new one.
	 * @phpstan-param list<int>|null $groups
	 * @throws Domain_Error When the meeting would not be Cart Witnessing.
	 */
	private static function turns_after_save( ?array $groups, string $type, ?array $row ): bool {
		$cart = self::TYPE_CART === $type;
		if ( null === $groups ) {
			return $cart && null !== $row && self::groups_take_turns( $row );
		}
		if ( array() !== $groups && ! $cart ) {
			throw new Domain_Error( 'Groups take turns only on a repeating Cart Witnessing meeting.', 400, 'invalid_request' );
		}
		return array() !== $groups;
	}

	/**
	 * The group a repeating meeting has after a save, locked for the write: 0
	 * while groups take turns, and then the groups of a new list are locked in
	 * ascending order. When the turns end the request has to name the group,
	 * because the meeting had none of its own.
	 *
	 * @param array<string,mixed>      $input   Request body.
	 * @param int[]|null               $groups  The list from group_turns_input().
	 * @param bool                     $turning Whether groups take turns after the save.
	 * @param string                   $type    The meeting's type after the save.
	 * @param array<string,mixed>|null $row     Stored arrangement, or null for a new one.
	 * @phpstan-param list<int>|null $groups
	 * @throws Domain_Error When the group is missing, contradicts the turns, is not active or is not the manager's.
	 */
	private static function group_after_save( array $input, ?array $groups, bool $turning, string $type, ?array $row ): int {
		$sent = $input['groupId'] ?? null;
		if ( ! $turning ) {
			if ( null === $sent && null !== $row && self::groups_take_turns( $row ) ) {
				throw new Domain_Error( 'groupId is required when groups no longer take turns.', 400, 'invalid_request' );
			}
			$group_id = null === $row || array_key_exists( 'groupId', $input ) ? self::group_id( $sent ) : (int) $row['group_id'];
			self::assert_cart_group( $type, $group_id );
			self::lock_meeting_group_for_write( $group_id );
			return $group_id;
		}
		self::require_every_group_for_turns();
		if ( null !== $sent && self::WHOLE_CONGREGATION !== self::group_id( $sent ) ) {
			throw new Domain_Error( 'Choose one group or groups that take turns, not both.', 400, 'invalid_request' );
		}
		$listed = $groups ?? array();
		sort( $listed, SORT_NUMERIC );
		foreach ( $listed as $group_id ) {
			Security::lock_active_group_for_write( $group_id, self::CAPABILITY );
		}
		return self::WHOLE_CONGREGATION;
	}

	/**
	 * The first turn and the groups to store for a meeting whose groups take
	 * turns after a save, with everything before today left behind.
	 *
	 * A list that is sent counts from the first turn sent with it, or from the
	 * meeting's next date; one that is over by now goes on as
	 * continued_turns() says. Without a list the turns stay as they are, and on
	 * another day the group due next stays next: it goes on the first date of
	 * the new pattern. A first turn that is later than the meeting's next date
	 * was chosen to be so, and stays the earliest one.
	 *
	 * @param array<string,mixed>      $input      Request body.
	 * @param int[]                    $groups     The list that was sent, or an empty one.
	 * @param array<string,mixed>|null $row        Stored arrangement with its turns, or null for a new one.
	 * @param array                    $pattern    When the meeting is held after the save.
	 * @param string                   $start_time The start time after the save.
	 * @phpstan-param list<int> $groups
	 * @phpstan-param Pattern_Shape $pattern
	 * @return array{startDate:string,groups:list<int>}
	 * @throws Domain_Error When the first turn is not a date of the meeting.
	 */
	private static function turns_to_store( array $input, array $groups, ?array $row, array $pattern, string $start_time ): array {
		$id   = null === $row ? '' : (string) $row['id'];
		$open = self::first_open_day( $row, $start_time );
		if ( array() !== $groups || null === $row ) {
			$sent  = $input['groupTurnsStartDate'] ?? null;
			$start = null === $sent || '' === $sent ? Pattern::next_on_or_after( $pattern, $open ) : self::date( $sent, 'groupTurnsStartDate' );
			if ( ! Pattern::is_occurrence( $pattern, $start ) ) {
				throw new Domain_Error( 'The first turn must be on a day the meeting is held.', 400, 'invalid_weekday' );
			}
			if ( $start < $open && array() !== $groups ) {
				return self::continued_turns( $row, $pattern, $start, $groups, $open );
			}
			return self::rolled_turns( $id, $pattern, $start, $groups, Input::today() );
		}
		$stored      = self::group_turns_of( $row );
		$start       = self::first_turn( $row );
		$old_pattern = Pattern::of( $row );
		if ( Pattern::same( $old_pattern, $pattern ) ) {
			return self::rolled_turns( $id, $old_pattern, $start, $stored, Input::today() );
		}
		$next = Pattern::next_on_or_after( $old_pattern, $open );
		if ( $start > $next ) {
			return array(
				'startDate' => Pattern::next_on_or_after( $pattern, $start ),
				'groups'    => $stored,
			);
		}
		return array(
			'startDate' => Pattern::next_on_or_after( $pattern, $open ),
			'groups'    => self::rolled_turns( $id, $old_pattern, $start, $stored, $next )['groups'],
		);
	}

	/**
	 * Where a list counts from that was sent with a first turn that is over by
	 * now, because its form was opened before that meeting. It goes on after the
	 * groups that went last when it begins with them, so nobody goes twice, and
	 * else starts at the next date as it was sent. So does a new meeting, and
	 * one whose groups did not take turns before.
	 *
	 * @param array<string,mixed>|null $row     Stored arrangement with its turns, or null for a new one.
	 * @param array                    $pattern When the meeting is held after the save.
	 * @param string                   $start   The first turn that was sent, Y-m-d, before $open.
	 * @param int[]                    $groups  The list that was sent, all active.
	 * @param string                   $open    The first day on which nobody's turn is taken yet, Y-m-d.
	 * @phpstan-param Pattern_Shape $pattern
	 * @phpstan-param non-empty-list<int> $groups
	 * @return array{startDate:string,groups:list<int>}
	 */
	private static function continued_turns( ?array $row, array $pattern, string $start, array $groups, string $open ): array {
		$next = array(
			'startDate' => Pattern::next_on_or_after( $pattern, $open ),
			'groups'    => array_values( $groups ),
		);
		if ( null === $row || ! self::groups_take_turns( $row ) ) {
			return $next;
		}
		$held   = Pattern::of( $row );
		$first  = self::first_turn( $row );
		$active = self::every_group( array() );
		$stored = array_values( array_intersect( self::group_turns_of( $row ), $active ) );
		if ( array() === $stored || $first > Pattern::next_on_or_after( $held, $open ) ) {
			// Nobody goes while none of the groups is active, or their turns are still to begin.
			return $next;
		}
		$moved = ! Pattern::same( $held, $pattern );
		if ( $moved ) {
			// The first turn is on another day by now: a meeting held after the form was opened can be
			// before it, less than a week, or from month to month less than five weeks. The form shows
			// the meeting as it was saved last, so nothing before that save counts.
			$saved = ( new \DateTimeImmutable( (string) $row['updated_at'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
			$start = max( $saved, self::add_days( $start, 'monthly' === $held['repeat'] && 'monthly' === $pattern['repeat'] ? -34 : -6 ) );
		}
		$last    = self::add_days( $open, -1 );
		$history = self::turn_history( (string) $row['id'], $held, min( $start, $first ), $last, $active );
		$went    = Group_Turns::used( $held, $first, $stored, $history['stored'], $history['special'], $start, $last );
		$used    = Group_Turns::already_used( $groups, array_values( $went ) );
		if ( $moved ) {
			$next['groups'] = Group_Turns::turned( $next['groups'], $groups[ $used % count( $groups ) ] );
			return $next;
		}
		// Counted from the first of those turns, or from after the last one, so today's meeting stays listed.
		$dates = array_keys( $went );
		$from  = $used > 0 ? $dates[ count( $dates ) - $used ] : ( array() === $dates ? Input::today() : self::add_days( (string) end( $dates ), 1 ) );
		return self::rolled_turns( (string) $row['id'], $pattern, Pattern::next_on_or_after( $pattern, $from ), $next['groups'], Input::today() );
	}

	/**
	 * The first day on which nobody's turn is taken yet: today, or tomorrow
	 * once the meeting has begun today. A meeting that has a date today begins
	 * at the time of that date; one that does not, or is new, at the time it is
	 * given.
	 *
	 * @param array<string,mixed>|null $row        Stored arrangement with its turns, or null for a new one.
	 * @param string                   $start_time The start time it has after the save.
	 */
	private static function first_open_day( ?array $row, string $start_time ): string {
		$today = Input::today();
		if (
			null !== $row
			&& Pattern::is_occurrence( Pattern::of( $row ), $today )
			&& ( ! self::groups_take_turns( $row ) || self::first_turn( $row ) <= $today )
		) {
			$start_time = self::time_on( $row, self::stored_dates( (string) $row['id'], $today, $today )[0] ?? null );
		}
		return self::has_started( $today, $start_time ) ? self::add_days( $today, 1 ) : $today;
	}

	/**
	 * The group whose turn a date was by what is stored, or null when groups
	 * did not take turns on the meeting that day.
	 *
	 * @param array<string,mixed>|null $row  Stored arrangement with its turns, or null for a new one.
	 * @param string                   $date The date, Y-m-d.
	 */
	private static function turn_group_on( ?array $row, string $date ): ?int {
		if ( null === $row || ! self::groups_take_turns( $row ) ) {
			return null;
		}
		return self::turns_of( self::with_counted_turns( array( $row ), $date )[0] )['dates'][ $date ]['turnGroupId'] ?? null;
	}

	/**
	 * Whether an event cancels the week of a date for a meeting.
	 *
	 * @param array<string,mixed> $arrangement Arrangement row.
	 * @param string              $date        A date of the meeting, Y-m-d.
	 */
	private static function in_special_week( array $arrangement, string $date ): bool {
		return array() !== self::turn_history( '', Pattern::of( $arrangement ), $date, $date, array() )['special'];
	}

	/**
	 * When groups start to take turns, a coming date that was cancelled moves
	 * the turn on, as one cancelled from now on does. Runs inside the caller's
	 * transaction.
	 *
	 * @param string $id    Arrangement id.
	 * @param string $today The congregation's today.
	 */
	private static function start_turns_on_dates( string $id, string $today ): void {
		global $wpdb;
		Db::clear_error();
		$result = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET turn_moves_on = 1 WHERE arrangement_id = %s AND occurrence_date >= %s AND status = %s',
				Tables::name( 'field_service_meeting_occurrences' ),
				$id,
				$today,
				self::STATUS_CANCELLED
			)
		);
		Db::assert_write( false === $result ? false : (int) $result, 'The changed dates could not be updated.' );
	}

	/**
	 * When groups no longer take turns, every stored date that was whoever's
	 * turn it is belongs to the meeting's one group, past ones too: a past date
	 * left for group 0 would keep the group's own overseer from retiring his
	 * meeting. A coming date for which a group was chosen that is no longer
	 * active was whoever's turn too. Runs inside the caller's transaction.
	 *
	 * @param string $id       Arrangement id.
	 * @param int    $group_id The meeting's group from now on.
	 * @param string $now      The save's time (UTC).
	 */
	private static function end_turns_on_dates( string $id, int $group_id, string $now ): void {
		global $wpdb;
		$table = Tables::name( 'field_service_meeting_occurrences' );
		Db::clear_error();
		$result = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET group_id = %d, row_version = row_version + 1, updated_at = %s
				 WHERE arrangement_id = %s AND group_id <> %d AND ( group_id = 0 OR ( occurrence_date >= %s AND group_id NOT IN (
					SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ) ) )',
				$table,
				$group_id,
				$now,
				$id,
				$group_id,
				Input::today(),
				Tables::name( 'groups' )
			)
		);
		Db::assert_write( false === $result ? false : (int) $result, 'The changed dates could not be updated.' );
		Db::clear_error();
		$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET turn_moves_on = 0 WHERE arrangement_id = %s AND turn_moves_on = 1', $table, $id ) );
		Db::assert_write( false === $result ? false : (int) $result, 'The changed dates could not be updated.' );
	}

	/**
	 * What a save says about the turn of the date it cancels, or null when it
	 * says nothing: true moves the turn on, false makes the group miss it.
	 *
	 * @param array<string,mixed> $input   Request body.
	 * @param bool                $turning Whether groups take turns on the date's meeting.
	 * @throws Domain_Error When the save does not cancel a date of such a meeting.
	 */
	private static function turn_moves_on_input( array $input, bool $turning ): ?bool {
		if ( null === ( $input['turnMovesOn'] ?? null ) ) {
			return null;
		}
		$moves_on = Input::boolean( $input['turnMovesOn'], 'turnMovesOn' );
		if ( ! $turning || self::STATUS_CANCELLED !== ( $input['status'] ?? null ) ) {
			throw new Domain_Error( 'turnMovesOn is only for cancelling a date on which groups take turns.', 400, 'invalid_request' );
		}
		return $moves_on;
	}

	/**
	 * Refuse a change made from a list that no longer holds: turnGroupId is the
	 * group whose turn the date was when the person was asked. An earlier week
	 * that was skipped or held since, or an event, gives the date to another
	 * group without changing the date itself, so its row version cannot tell.
	 *
	 * @param array<string,mixed>      $input       Request body.
	 * @param array<string,mixed>|null $arrangement Arrangement row from rolled_forward(), or null for a one-off.
	 * @param string                   $date        The date, Y-m-d.
	 * @throws Domain_Error When it is another group's turn, or groups no longer take turns there.
	 */
	private static function assert_turn_seen( array $input, ?array $arrangement, string $date ): void {
		if ( null === ( $input['turnGroupId'] ?? null ) ) {
			return;
		}
		if ( Input::integer( $input['turnGroupId'], 1, 65535, 'turnGroupId' ) !== self::turn_group_on( $arrangement, $date ) ) {
			throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
		}
	}

	/**
	 * Refuse a skip, a hold or an undo of a date that the meeting no longer has:
	 * turnGroupId says that it was still in the person's list, so the screen
	 * loads that list again as it does for a changed turn. Any other change of
	 * such a date is refused by the caller, which says what is wrong with it.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @throws Domain_Error When the request has a turnGroupId.
	 */
	private static function refuse_older_list( array $input ): void {
		if ( null !== ( $input['turnGroupId'] ?? null ) ) {
			throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
		}
	}

	/**
	 * Refuse a change to a date that is over, or before the first turn, where
	 * groups take turns: it could no longer change whose turn it is.
	 *
	 * @param array<string,mixed> $input       Request body.
	 * @param array<string,mixed> $arrangement Arrangement row from rolled_forward(): its first turn is today or later.
	 * @param string              $date        The date, Y-m-d.
	 * @throws Domain_Error When it is.
	 */
	private static function assert_turn_date( array $input, array $arrangement, string $date ): void {
		if ( $date < self::first_turn( $arrangement ) ) {
			if ( $date >= Input::today() ) {
				self::refuse_older_list( $input );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed plain-text constant, sent as a JSON REST error message.
			throw new Domain_Error( $date < Input::today() ? self::GROUP_TURN_OVER : self::GROUP_TURN_NOT_YET, 400, 'invalid_weekday' );
		}
	}

	/**
	 * Whether a date of a meeting whose groups take turns differs from the
	 * meeting in more than its status: another time, place, link or notes, or
	 * a group chosen for it.
	 *
	 * @param array<string,mixed> $row         The dated row after the save.
	 * @param array<string,mixed> $arrangement Its arrangement row.
	 */
	private static function differs_from_meeting( array $row, array $arrangement ): bool {
		if (
			self::WHOLE_CONGREGATION !== (int) $row['group_id']
			|| (string) $row['start_time'] !== (string) $arrangement['start_time']
			|| (string) $row['location_label'] !== (string) $arrangement['location_label']
		) {
			return true;
		}
		try {
			return self::stored_details( $row ) !== self::stored_details( $arrangement );
		} catch ( \Throwable ) {
			// Nobody can tell: what was said of the date before stays.
			do_action( 'clm_overseer_internal_error', 'field_service_meetings', 'details_unreadable' );
			return 1 === (int) ( $row['details_changed'] ?? 0 );
		}
	}

	/**
	 * What the audit entry of a cancelled date says about its turn.
	 *
	 * @param bool   $turning  Whether groups take turns on the date's meeting.
	 * @param string $status   The date's status after the save.
	 * @param bool   $moves_on Whether the turn moves on to the next date.
	 * @return array{decision?:string}
	 */
	private static function turn_audit( bool $turning, string $status, bool $moves_on ): array {
		if ( ! $turning || self::STATUS_CANCELLED !== $status ) {
			return array();
		}
		return array( 'decision' => $moves_on ? 'turn_moves_on' : 'turn_missed' );
	}

	/** The WordPress account making the change, or null. */
	private static function actor(): ?int {
		$user_id = get_current_user_id();
		return $user_id > 0 ? $user_id : null;
	}

	/**
	 * Queue post-commit notifications when non-empty.
	 *
	 * @param list<array<string,mixed>> $events Notification descriptors.
	 */
	private static function queue_events( array $events ): void {
		if ( array() === $events ) {
			return;
		}
		Db::after_commit(
			static function () use ( $events ): void {
				Notifications::record_assignment_events( $events );
			}
		);
	}

	/**
	 * Queue notifications for a retired repeating arrangement.
	 *
	 * @param array<string,mixed> $row Arrangement row with rotation.
	 */
	private static function queue_arrangement_retire_notifications( array $row ): void {
		$type = self::type_of( $row );
		if ( self::TYPE_CART === $type ) {
			return;
		}
		$recipients = self::conductor_list(
			self::nullable_text( $row['conductor_participant_id'] ?? null ),
			self::rotation_of( $row )
		);
		if ( array() === $recipients ) {
			return;
		}
		$label   = self::meeting_notification_label( (int) $row['group_id'], $type );
		$context = self::arrangement_context_text( Pattern::of( $row ), (string) $row['start_time'] );
		$events  = array();
		foreach ( $recipients as $pid ) {
			$events[] = array(
				'recipientId'    => $pid,
				'kind'           => 'assignment_removed',
				'category'       => 'field_service_meeting',
				'label'          => $label,
				'occurrenceDate' => null,
				'previousDate'   => null,
				'context'        => $context,
			);
		}
		self::queue_events( $events );
	}

	/**
	 * Queue notifications for a single dated field service meeting change.
	 *
	 * @param string|null $old_conductor Previous conductor participant ID.
	 * @param string      $old_date      Previous meeting date (Y-m-d).
	 * @param int         $old_group     Previous group ID.
	 * @param string      $old_type      Previous meeting type.
	 * @param string|null $new_conductor New conductor participant ID.
	 * @param string      $new_date      New meeting date (Y-m-d).
	 * @param int         $new_group     New group ID.
	 * @param string      $new_type      New meeting type.
	 */
	private static function queue_date_diff_notifications(
		?string $old_conductor,
		string $old_date,
		int $old_group,
		string $old_type,
		?string $new_conductor,
		string $new_date,
		int $new_group,
		string $new_type
	): void {
		$events = array();
		if ( $old_conductor !== $new_conductor ) {
			if ( null !== $old_conductor && '' !== $old_conductor ) {
				$events[] = array(
					'recipientId'    => $old_conductor,
					'kind'           => 'assignment_removed',
					'category'       => 'field_service_meeting',
					'label'          => self::meeting_notification_label( $old_group, $old_type ),
					'occurrenceDate' => $old_date,
					'previousDate'   => null,
				);
			}
			if ( null !== $new_conductor && '' !== $new_conductor ) {
				$events[] = array(
					'recipientId'    => $new_conductor,
					'kind'           => 'assignment_assigned',
					'category'       => 'field_service_meeting',
					'label'          => self::meeting_notification_label( $new_group, $new_type ),
					'occurrenceDate' => $new_date,
					'previousDate'   => null,
				);
			}
		} elseif ( null !== $new_conductor && '' !== $new_conductor && $old_date !== $new_date ) {
			$events[] = array(
				'recipientId'    => $new_conductor,
				'kind'           => 'assignment_moved',
				'category'       => 'field_service_meeting',
				'label'          => self::meeting_notification_label( $new_group, $new_type ),
				'occurrenceDate' => $new_date,
				'previousDate'   => $old_date,
			);
		}
		self::queue_events( $events );
	}

	/**
	 * Unique non-empty conductor IDs across fixed conductor and rotation.
	 *
	 * @param string|null $conductor Fixed conductor ID.
	 * @param array       $rotation  Rotation participant IDs.
	 * @phpstan-param list<string> $rotation
	 * @return array
	 * @phpstan-return list<string>
	 */
	private static function conductor_list( ?string $conductor, array $rotation ): array {
		$all = array();
		if ( null !== $conductor && '' !== $conductor ) {
			$all[ $conductor ] = true;
		}
		foreach ( $rotation as $pid ) {
			if ( '' !== $pid ) {
				$all[ $pid ] = true;
			}
		}
		return array_map( 'strval', array_keys( $all ) );
	}

	/**
	 * Plain-language meeting label for inbox copy.
	 *
	 * @param int    $group_id Group ID or whole-congregation marker.
	 * @param string $type     Meeting type slug.
	 */
	private static function meeting_notification_label( int $group_id, string $type ): string {
		$type_label  = self::TYPE_LABELS[ $type ] ?? 'Field service';
		$group_label = self::WHOLE_CONGREGATION === $group_id ? self::WHOLE_CONGREGATION_NAME : self::group_label( $group_id );
		return $type_label . ' — ' . $group_label;
	}

	/**
	 * Plain-language repeating schedule context (weekday/monthly + time).
	 *
	 * @param array{weekday:int,repeat:string,monthWeek:int} $pattern Normalized pattern.
	 * @param string                                         $start   HH:MM start time.
	 */
	private static function arrangement_context_text( array $pattern, string $start ): string {
		$days = array(
			1 => 'Monday',
			2 => 'Tuesday',
			3 => 'Wednesday',
			4 => 'Thursday',
			5 => 'Friday',
			6 => 'Saturday',
			7 => 'Sunday',
		);
		$day  = $days[ (int) $pattern['weekday'] ] ?? 'Meeting day';
		if ( 'monthly' === $pattern['repeat'] ) {
			$ord = match ( (int) $pattern['monthWeek'] ) {
				1       => '1st',
				2       => '2nd',
				3       => '3rd',
				4       => '4th',
				5       => 'last',
				default => '',
			};
			return trim( sprintf( 'Monthly (%s %s) at %s', $ord, $day, $start ) );
		}
		return sprintf( '%ss at %s', $day, $start );
	}
}
