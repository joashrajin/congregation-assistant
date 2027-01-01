<?php
/**
 * What else to see to when a publisher leaves the congregation.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern as Pattern;
use CLM\OverseerSuite\Internal_Error_Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The second half of the "Mark departed" checklist: reminders.
 *
 * Participants::departure_readiness() lists the dated duties that refuse a
 * departure. Everything here never refuses one. A repeating duty (the regular
 * Watchtower conductor, a turn at a field service meeting) shows by itself
 * that somebody is needed once he has left, and often only another overseer
 * may change it; and somebody who has already moved must always be recordable.
 *
 * A check that fails says so: it never reads as "nothing found".
 */
final class Move_Out {
	/** Something was found. */
	private const FOUND = 'found';

	/** The check ran and found nothing. */
	private const NONE = 'none';

	/** The check could not be made. */
	private const UNKNOWN = 'unknown';

	/** Most lines one reminder lists; the rest are counted. */
	private const MAX_LINES = 6;

	/** Most rows one check reads. */
	private const MAX_ROWS = 100;

	private const WEEKDAYS    = array(
		1 => 'Monday',
		'Tuesday',
		'Wednesday',
		'Thursday',
		'Friday',
		'Saturday',
		'Sunday',
	);
	private const MONTH_WEEKS = array(
		1 => 'First',
		'Second',
		'Third',
		'Fourth',
		'Last',
	);

	/**
	 * Everything besides the dated duties that somebody should see to.
	 *
	 * Checks whose subject the caller may not open are not made. They are named
	 * in `hidden`, so that a short list is not read as a complete one.
	 *
	 * @param array<string,mixed> $row      Participant row, already authorized.
	 * @param string              $last_day Last day in the congregation (Y-m-d), inclusive.
	 * @return array{items:list<array{key:string,title:string,state:string,lines:list<string>,note:string,routeKey:string,linkLabel:string}>,hidden:list<string>}
	 */
	public static function reminders( array $row, string $last_day ): array {
		$id     = (string) $row['id'];
		$from   = max( Input::today(), self::day_after( $last_day ) );
		$hidden = array();
		$items  = array(
			self::check( 'watchtower_conductor', 'Watchtower conductor', static fn(): array => self::watchtower_conductor( $id, $from ) ),
			self::check( 'talks_away', 'Talks at other congregations', static fn(): array => self::talks_away( $id, $from ) ),
			self::check( 'field_service_meetings', 'Field service meetings', static fn(): array => self::field_service_meetings( $id, $from ) ),
			self::check( 'responsibilities', 'Congregation responsibilities', static fn(): array => self::responsibilities( $row ) ),
			self::check( 'public_witnessing', 'Public witnessing bookings', static fn(): array => self::public_witnessing( $id, $from ) ),
			self::check( 'maintenance', 'Kingdom Hall maintenance', static fn(): array => self::maintenance( $id ) ),
		);

		if ( self::may( Capabilities::MANAGE_TERRITORIES ) ) {
			$items[] = self::check( 'territories', 'Territory cards', static fn(): array => self::territories( $id ) );
		} else {
			$hidden[] = 'territory cards';
		}
		if ( self::may( Capabilities::MANAGE_SHEPHERDING ) ) {
			$items[] = self::check(
				'shepherding',
				'Shepherding visits',
				static fn(): array => self::shepherding( $id, $from )
			);
		} else {
			$hidden[] = 'shepherding visits';
		}
		if ( self::may_read_every_record() ) {
			$items[] = self::check( 'report_permissions', 'Reporting for others', static fn(): array => self::report_permissions( $id ) );
		} else {
			$hidden[] = 'reporting for others';
		}
		if ( self::may( Capabilities::VIEW_EMERGENCY ) ) {
			$items[] = self::check( 'emergency', 'Emergency family record', static fn(): array => self::emergency( $id ) );
		} else {
			$hidden[] = 'emergency records';
		}
		if ( self::may( Capabilities::MANAGE_ACCESS ) ) {
			$items[] = self::check( 'login', 'WordPress login', static fn(): array => self::login( $id ) );
		} else {
			$hidden[] = 'WordPress logins';
		}
		$items[] = self::check( 'devices', 'Connected phones', static fn(): array => self::devices( $id ) );

		return array(
			'items'  => $items,
			'hidden' => $hidden,
		);
	}

	/**
	 * Whether the caller may download the S-21, and which service years the
	 * PDF for the new congregation will hold.
	 *
	 * @param string $id       Participant identifier.
	 * @param string $last_day Last day in the congregation (Y-m-d).
	 * @return array{canExport:bool,serviceYears:list<int>}
	 */
	public static function s21( string $id, string $last_day ): array {
		if ( ! self::may_read_every_record() ) {
			return array(
				'canExport'    => false,
				'serviceYears' => array(),
			);
		}
		$year = (int) substr( $last_day, 0, 4 ) + ( (int) substr( $last_day, 5, 2 ) >= 9 ? 1 : 0 );
		try {
			$years = Publisher_Records::transfer_years( $id, $year );
		} catch ( \Throwable $error ) {
			// Only the words on the button: the download reads them again itself.
			self::report( $error );
			$years = array( $year - 1, $year );
		}
		return array(
			'canExport'    => true,
			'serviceYears' => $years,
		);
	}

	/**
	 * Run one check. What cannot be read is reported as not checked.
	 *
	 * @param string   $key   Stable key.
	 * @param string   $title What was checked, in words.
	 * @param callable $read  Returns the lines, a note and where to change it; no lines means nothing found.
	 * @phpstan-param callable(): array{lines:list<string>,note:string,routeKey?:string,linkLabel?:string} $read
	 * @return array{key:string,title:string,state:string,lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function check( string $key, string $title, callable $read ): array {
		$out = array(
			'key'       => $key,
			'title'     => $title,
			'state'     => self::UNKNOWN,
			'lines'     => array(),
			'note'      => 'This could not be checked.',
			'routeKey'  => '',
			'linkLabel' => '',
		);
		try {
			$found = $read();
		} catch ( \Throwable $error ) {
			self::report( $error );
			return $out;
		}
		if ( array() === $found['lines'] ) {
			$out['state'] = self::NONE;
			$out['note']  = '';
			return $out;
		}
		$more         = count( $found['lines'] ) - self::MAX_LINES;
		$out['state'] = self::FOUND;
		$out['lines'] = array_slice( $found['lines'], 0, self::MAX_LINES );
		if ( $more > 0 ) {
			$out['lines'][] = sprintf( 'and %d more', $more );
		}
		$out['note']      = $found['note'];
		$out['routeKey']  = $found['routeKey'] ?? '';
		$out['linkLabel'] = $found['linkLabel'] ?? '';
		return $out;
	}

	/**
	 * The regular Watchtower conductor, or a brother chosen for one week.
	 *
	 * @param string $id   Participant identifier.
	 * @param string $from First day without him (Y-m-d).
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function watchtower_conductor( string $id, string $from ): array {
		$duties = Watchtower_Conductors::duties_from( $id, $from );
		$lines  = $duties['regular'] ? array( 'Regular conductor' ) : array();
		foreach ( $duties['weeks'] as $monday ) {
			$lines[] = sprintf( 'Chosen for the week of %s', Support_Digests::format_date( $monday ) );
		}
		return array(
			'lines'     => $lines,
			'note'      => 'Choose another conductor. Until then those weekends say “Conductor needed”.',
			'routeKey'  => $duties['regular'] ? 'settings' : 'talks',
			'linkLabel' => $duties['regular'] ? 'Open Settings' : 'Open public talks',
		);
	}

	/**
	 * Being the Kingdom Hall Contact or Assistant, and maintenance task cards not finished yet.
	 *
	 * @param string $id Participant identifier.
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function maintenance( string $id ): array {
		return array(
			'lines'     => Maintenance::open_duties( $id ),
			'note'      => 'Give these to somebody else in Maintenance.',
			'routeKey'  => Maintenance::current_user_can_manage_wp() ? 'maintenance' : '',
			'linkLabel' => 'Open Maintenance',
		);
	}

	/**
	 * Talks he is to give at other congregations.
	 *
	 * @param string $id   Participant identifier.
	 * @param string $from First day without him (Y-m-d).
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function talks_away( string $id, string $from ): array {
		global $wpdb;
		$lines = array();
		foreach ( self::rows(
			$wpdb->prepare(
				'SELECT date,destination FROM %i WHERE participant_id = %s AND date >= %s ORDER BY date,id LIMIT %d',
				Tables::name( 'public_talk_away' ),
				$id,
				$from,
				self::MAX_ROWS
			)
		) as $row ) {
			$place   = trim( (string) $row['destination'] );
			$lines[] = Support_Digests::format_date( (string) $row['date'] ) . ( '' === $place ? '' : ': ' . $place );
		}
		return array(
			'lines'     => $lines,
			'note'      => 'Tell that congregation, or send another speaker.',
			'routeKey'  => 'talks',
			'linkLabel' => 'Open public talks',
		);
	}

	/**
	 * Repeating meetings he conducts or takes turns at, and dates of his own.
	 *
	 * @param string $id   Participant identifier.
	 * @param string $from First day without him (Y-m-d).
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function field_service_meetings( string $id, string $from ): array {
		global $wpdb;
		$lines        = array();
		$arrangements = array();
		foreach ( self::rows(
			$wpdb->prepare(
				'SELECT a.id,a.group_id,a.weekday,a.repeat_kind,a.month_week,a.start_time,g.label AS group_label,NULL AS takes_turns
				 FROM %i a
				 LEFT JOIN %i g ON g.id = a.group_id
				 WHERE a.conductor_participant_id = %s AND a.meeting_type <> %s
				 ORDER BY a.group_id,a.weekday,a.start_time,a.id LIMIT %d',
				Tables::name( 'field_service_meeting_arrangements' ),
				Tables::name( 'groups' ),
				$id,
				Field_Service_Meetings::TYPE_CART,
				self::MAX_ROWS
			)
		) as $row ) {
			$arrangements[ (string) $row['id'] ] = $row;
		}
		foreach ( self::rows(
			$wpdb->prepare(
				'SELECT a.id,a.group_id,a.weekday,a.repeat_kind,a.month_week,a.start_time,g.label AS group_label,r.participant_id AS takes_turns
				 FROM %i r
				 INNER JOIN %i a ON a.id = r.arrangement_id
				 LEFT JOIN %i g ON g.id = a.group_id
				 WHERE r.participant_id = %s AND a.meeting_type <> %s
				 ORDER BY a.group_id,a.weekday,a.start_time,a.id LIMIT %d',
				Tables::name( 'field_service_meeting_rotations' ),
				Tables::name( 'field_service_meeting_arrangements' ),
				Tables::name( 'groups' ),
				$id,
				Field_Service_Meetings::TYPE_CART,
				self::MAX_ROWS
			)
		) as $row ) {
			$arrangements[ (string) $row['id'] ] = $row;
		}
		$ordered = array_values( $arrangements );
		usort(
			$ordered,
			static function ( array $a, array $b ): int {
				$group = (int) $a['group_id'] <=> (int) $b['group_id'];
				if ( 0 !== $group ) {
					return $group;
				}
				$weekday = (int) $a['weekday'] <=> (int) $b['weekday'];
				if ( 0 !== $weekday ) {
					return $weekday;
				}
				$time = strcmp( (string) $a['start_time'], (string) $b['start_time'] );
				if ( 0 !== $time ) {
					return $time;
				}
				return strcmp( (string) $a['id'], (string) $b['id'] );
			}
		);
		foreach ( array_slice( $ordered, 0, self::MAX_ROWS ) as $row ) {
			$weekday = self::WEEKDAYS[ (int) $row['weekday'] ] ?? 'Day unknown';
			$pattern = Pattern::of( $row );
			$when    = Pattern::MONTHLY === $pattern['repeat']
				? sprintf( '%s %s of the month', self::MONTH_WEEKS[ $pattern['monthWeek'] ] ?? 'One', $weekday )
				: sprintf( 'Every %s', $weekday );
			$lines[] = sprintf(
				'%s, %s (%s): %s',
				$when,
				(string) $row['start_time'],
				self::group_name( $row ),
				null === $row['takes_turns'] ? 'conductor' : 'takes turns to conduct'
			);
		}
		foreach ( self::rows(
			$wpdb->prepare(
				"SELECT o.occurrence_date,o.start_time,o.group_id,g.label AS group_label
				 FROM %i o
				 LEFT JOIN %i g ON g.id = o.group_id
				 WHERE o.conductor_participant_id = %s AND o.occurrence_date >= %s AND o.status = 'scheduled' AND o.meeting_type <> %s
				 ORDER BY o.occurrence_date,o.start_time,o.id LIMIT %d",
				Tables::name( 'field_service_meeting_occurrences' ),
				Tables::name( 'groups' ),
				$id,
				$from,
				Field_Service_Meetings::TYPE_CART,
				self::MAX_ROWS
			)
		) as $row ) {
			$lines[] = sprintf(
				'%s, %s (%s): conductor',
				Support_Digests::format_date( (string) $row['occurrence_date'] ),
				(string) $row['start_time'],
				self::group_name( $row )
			);
		}
		return array(
			'lines'     => $lines,
			'note'      => 'Choose another conductor for these meetings.',
			'routeKey'  => 'field-service-meetings',
			'linkLabel' => 'Open field service meetings',
		);
	}

	/**
	 * Responsibilities ticked on the publisher record itself.
	 *
	 * @param array<string,mixed> $row Participant row.
	 * @return array{lines:list<string>,note:string}
	 */
	private static function responsibilities( array $row ): array {
		$lines = array();
		if ( 1 === (int) ( $row['is_cleaning_coordinator'] ?? 0 ) ) {
			$lines[] = 'Cleaning coordinator';
		}
		if ( 1 === (int) ( $row['is_territory_servant'] ?? 0 ) ) {
			$lines[] = 'Territory servant';
		}
		return array(
			'lines' => $lines,
			'note'  => 'Tick this on the publisher record of whoever takes over.',
		);
	}

	/**
	 * Public witnessing shifts booked after the last day.
	 *
	 * @param string $id   Participant identifier.
	 * @param string $from First day without them (Y-m-d).
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function public_witnessing( string $id, string $from ): array {
		global $wpdb;
		$count = self::count(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE participant_id = %s AND shift_date >= %s',
				Tables::name( 'public_witnessing_reservations' ),
				$id,
				$from
			)
		);
		return array(
			'lines'     => $count > 0 ? array( 1 === $count ? '1 shift booked' : sprintf( '%d shifts booked', $count ) ) : array(),
			'note'      => 'Removed automatically when the departure is recorded.',
			'routeKey'  => 'public-witnessing',
			'linkLabel' => 'Open public witnessing',
		);
	}

	/**
	 * Territory cards the publisher still holds, also those given to his
	 * WordPress login as an overseer: nobody is told about these by itself.
	 *
	 * @param string $id Participant identifier.
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function territories( string $id ): array {
		global $wpdb;
		$lines    = array();
		$overseer = false;
		$cards    = array();
		foreach ( self::rows(
			$wpdb->prepare(
				"SELECT a.id,a.date_assigned,a.assignee_type,t.number AS territory_number,t.locality AS territory_locality
				 FROM %i a
				 INNER JOIN %i t ON t.id = a.territory_id
				 WHERE a.participant_id = %s AND a.assignee_type = 'publisher' AND a.date_completed IS NULL
				 ORDER BY a.date_assigned,a.id LIMIT %d",
				Tables::name( 'territory_assignments' ),
				Tables::name( 'territories' ),
				$id,
				self::MAX_ROWS
			)
		) as $row ) {
			$cards[ (string) $row['id'] ] = $row;
		}
		foreach ( self::rows(
			$wpdb->prepare(
				"SELECT a.id,a.date_assigned,a.assignee_type,t.number AS territory_number,t.locality AS territory_locality
				 FROM %i l
				 INNER JOIN %i a ON a.overseer_user_id = l.wp_user_id
				 INNER JOIN %i t ON t.id = a.territory_id
				 WHERE l.participant_id = %s AND a.assignee_type = 'overseer' AND a.date_completed IS NULL
				 ORDER BY a.date_assigned,a.id LIMIT %d",
				Tables::name( 'user_links' ),
				Tables::name( 'territory_assignments' ),
				Tables::name( 'territories' ),
				$id,
				self::MAX_ROWS
			)
		) as $row ) {
			$cards[ (string) $row['id'] ] = $row;
		}
		$ordered = array_values( $cards );
		usort(
			$ordered,
			static function ( array $a, array $b ): int {
				$date = strcmp( (string) $a['date_assigned'], (string) $b['date_assigned'] );
				if ( 0 !== $date ) {
					return $date;
				}
				return strcmp( (string) $a['id'], (string) $b['id'] );
			}
		);
		foreach ( array_slice( $ordered, 0, self::MAX_ROWS ) as $row ) {
			$overseer = $overseer || 'overseer' === $row['assignee_type'];
			$locality = trim( (string) ( $row['territory_locality'] ?? '' ) );
			$lines[]  = sprintf(
				'Territory %d%s, since %s',
				(int) $row['territory_number'],
				'' === $locality ? '' : ' (' . $locality . ')',
				Support_Digests::format_date( (string) $row['date_assigned'] )
			);
		}
		return array(
			'lines'     => $lines,
			'note'      => $overseer
				? 'Mark these as returned, or give them to somebody else.'
				: 'The territory servant is told automatically.',
			'routeKey'  => 'territories',
			'linkLabel' => 'Open Territories',
		);
	}

	/**
	 * Open shepherding visits, planned or postponed: as one of the visiting
	 * brothers, or to this publisher. Only for who may open them in WordPress,
	 * where each of these visits is listed.
	 *
	 * @param string $id   Participant identifier.
	 * @param string $from First day without them (Y-m-d).
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function shepherding( string $id, string $from ): array {
		global $wpdb;
		$visiting = 0;
		$visited  = 0;
		$calls    = array();
		foreach ( self::rows(
			$wpdb->prepare(
				"SELECT c.id
				 FROM %i v
				 INNER JOIN %i c ON c.id = v.call_id
				 WHERE v.participant_id = %s AND c.status IN ('planned','postponed') AND (c.visit_date IS NULL OR c.visit_date >= %s)
				 ORDER BY c.id LIMIT %d",
				Tables::name( 'shepherding_call_visitors' ),
				Tables::name( 'shepherding_calls' ),
				$id,
				$from,
				self::MAX_ROWS
			)
		) as $row ) {
			$calls[ (string) $row['id'] ] = true;
		}
		foreach ( self::rows(
			$wpdb->prepare(
				"SELECT c.id
				 FROM %i h
				 INNER JOIN %i c ON c.id = h.call_id
				 WHERE h.participant_id = %s AND c.status IN ('planned','postponed') AND (c.visit_date IS NULL OR c.visit_date >= %s)
				 ORDER BY c.id LIMIT %d",
				Tables::name( 'shepherding_call_households' ),
				Tables::name( 'shepherding_calls' ),
				$id,
				$from,
				self::MAX_ROWS
			)
		) as $row ) {
			$call_id = (string) $row['id'];
			if ( ! isset( $calls[ $call_id ] ) ) {
				$calls[ $call_id ] = false;
			}
		}
		foreach ( self::rows(
			$wpdb->prepare(
				"SELECT c.id
				 FROM %i c
				 WHERE c.household_participant_id = %s AND c.status IN ('planned','postponed') AND (c.visit_date IS NULL OR c.visit_date >= %s)
				 ORDER BY c.id LIMIT %d",
				Tables::name( 'shepherding_calls' ),
				$id,
				$from,
				self::MAX_ROWS
			)
		) as $row ) {
			$call_id = (string) $row['id'];
			if ( ! isset( $calls[ $call_id ] ) ) {
				$calls[ $call_id ] = false;
			}
		}
		uksort(
			$calls,
			static fn ( int|string $a, int|string $b ): int => strcmp( (string) $a, (string) $b )
		);
		foreach ( array_slice( $calls, 0, self::MAX_ROWS ) as $is_visitor ) {
			if ( $is_visitor ) {
				++$visiting;
			} else {
				++$visited;
			}
		}
		$lines = array();
		if ( $visiting > 0 ) {
			$lines[] = 1 === $visiting ? 'Visiting brother on 1 open visit' : sprintf( 'Visiting brother on %d open visits', $visiting );
		}
		if ( $visited > 0 ) {
			$lines[] = 1 === $visited ? '1 open visit to this publisher' : sprintf( '%d open visits to this publisher', $visited );
		}
		return array(
			'lines'     => $lines,
			'note'      => 'Choose another brother, or remove the visit.',
			'routeKey'  => 'shepherding',
			'linkLabel' => 'Open shepherding',
		);
	}

	/**
	 * Current publishers whose report this publisher may send, one by one or as a family.
	 *
	 * @param string $id Participant identifier.
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function report_permissions( string $id ): array {
		$count = count( Report_Delegates::subjects_for( $id ) );
		return array(
			'lines'     => $count > 0 ? array( 1 === $count ? 'May send the report of 1 other publisher' : sprintf( 'May send the reports of %d other publishers', $count ) ) : array(),
			'note'      => 'Choose who reports for those who stay.',
			'routeKey'  => 'records',
			'linkLabel' => 'Open congregation records',
		);
	}

	/**
	 * The emergency family record the publisher is in.
	 *
	 * @param string $id Participant identifier.
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function emergency( string $id ): array {
		global $wpdb;
		$lines = array();
		foreach ( self::rows(
			$wpdb->prepare(
				'SELECT f.name,m.is_primary_contact FROM %i m INNER JOIN %i f ON f.id = m.family_id WHERE m.participant_id = %s LIMIT 1',
				Tables::name( 'emergency_family_members' ),
				Tables::name( 'emergency_families' ),
				$id
			)
		) as $row ) {
			$name    = trim( (string) $row['name'] );
			$lines[] = ( '' === $name ? 'In a family record' : $name ) . ( 1 === (int) $row['is_primary_contact'] ? ' (main contact)' : '' );
		}
		return array(
			'lines'     => $lines,
			'note'      => 'Change the record if the rest of the family stays.',
			'routeKey'  => 'emergency',
			'linkLabel' => 'Open emergency records',
		);
	}

	/**
	 * A WordPress account linked to the publisher. A departure does not end it.
	 *
	 * @param string $id Participant identifier.
	 * @return array{lines:list<string>,note:string,routeKey:string,linkLabel:string}
	 */
	private static function login( string $id ): array {
		global $wpdb;
		$lines = array();
		foreach ( self::rows(
			$wpdb->prepare(
				'SELECT l.wp_user_id,s.assignment FROM %i l LEFT JOIN %i s ON s.user_id = l.wp_user_id AND s.assignment = %s WHERE l.participant_id = %s LIMIT 1',
				Tables::name( 'user_links' ),
				Tables::name( 'special_assignments' ),
				Special_Assignments::TALK_COORDINATOR,
				$id
			)
		) as $row ) {
			if ( ! get_user_by( 'id', (int) $row['wp_user_id'] ) instanceof \WP_User ) {
				continue;
			}
			$lines[] = 'Has a WordPress login';
			if ( null !== $row['assignment'] ) {
				$lines[] = 'Coordinates public talks';
			}
		}
		return array(
			'lines'     => $lines,
			'note'      => 'The login keeps working. Remove its access if it is no longer needed.',
			'routeKey'  => 'access',
			'linkLabel' => 'Open Roles & Access',
		);
	}

	/**
	 * Phones connected as this publisher.
	 *
	 * @param string $id Participant identifier.
	 * @return array{lines:list<string>,note:string}
	 */
	private static function devices( string $id ): array {
		global $wpdb;
		$count = self::count(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE participant_id = %s AND revoked_at IS NULL',
				Tables::name( 'mobile_devices' ),
				$id
			)
		);
		return array(
			'lines' => $count > 0 ? array( 1 === $count ? '1 connected' : sprintf( '%d connected', $count ) ) : array(),
			'note'  => 'Disconnected automatically when the departure is recorded.',
		);
	}

	/**
	 * Run one prepared query.
	 *
	 * @param string $query Prepared query.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When it cannot be read.
	 */
	private static function rows( string $query ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller prepares the query it passes.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'A move-out reminder could not be read.' );
		}
		return array_values( $rows );
	}

	/**
	 * Run one prepared COUNT query.
	 *
	 * @param string $query Prepared query.
	 * @throws \RuntimeException When it cannot be read.
	 */
	private static function count( string $query ): int {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller prepares the query it passes.
		$count = $wpdb->get_var( $query );
		if ( Db::has_error() || ! is_numeric( $count ) ) {
			throw new \RuntimeException( 'A move-out reminder could not be counted.' );
		}
		return (int) $count;
	}

	/**
	 * The group a field service meeting is for.
	 *
	 * @param array<string,mixed> $row Row with group_id and group_label.
	 */
	private static function group_name( array $row ): string {
		$label = trim( (string) ( $row['group_label'] ?? '' ) );
		if ( 0 === (int) $row['group_id'] ) {
			return 'whole congregation';
		}
		return '' === $label ? 'group unknown' : $label;
	}

	/**
	 * Whether the signed-in person may open what a check reads.
	 *
	 * @param string $capability Canonical capability.
	 */
	private static function may( string $capability ): bool {
		return true === Access::permission( $capability );
	}

	/** The same rule as for the S-21 and for report permissions: both rights in every active group. */
	private static function may_read_every_record(): bool {
		return true === Publisher_Records::records_permission()
			&& Security::can_all_active_groups( Capabilities::MANAGE_GROUP_MEMBERS )
			&& Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE );
	}

	/**
	 * Record why a check failed, without any personal data.
	 *
	 * @param \Throwable $error What went wrong.
	 */
	private static function report( \Throwable $error ): void {
		do_action( 'clm_overseer_internal_error', 'move_out_checklist', Internal_Error_Log::source( $error ) );
	}

	/**
	 * The day after a date.
	 *
	 * @param string $date Date (Y-m-d).
	 */
	private static function day_after( string $date ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' );
	}
}
