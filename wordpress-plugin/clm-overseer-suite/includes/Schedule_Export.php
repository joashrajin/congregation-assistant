<?php
/**
 * S-140 meeting-schedule exports matching the local Congregation Assistant.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Schedule_Period;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Support_Digests;

defined( 'ABSPATH' ) || exit;

/** Build the printable HTML, PDF, and Word schedule from normalized meeting data. */
final class Schedule_Export {
	/** Exception code (409, written out where it is thrown) of a student slip that the schedule no longer has as it was asked for. */
	public const SLIP_CHANGED = 409;

	private const MAX_ROWS                 = 5000;
	private const MAX_EXPORT_BYTES         = 33554432;
	private const MAX_ARCHIVE_SOURCE_BYTES = 12582912;
	private const COLOR_TREASURES          = 'BE8900';
	private const COLOR_MINISTRY           = '575A5D';
	private const COLOR_LIVING             = '7E0024';
	private const COLOR_DRAFT              = '9B1C1C';
	private const TABLE_WIDTH              = 11088;
	private const COL_TIME                 = 700;
	private const COL_TITLE                = 3900;
	private const COL_NAME                 = 6488;
	private const MONTH_NAMES              = array(
		1  => 'January',
		2  => 'February',
		3  => 'March',
		4  => 'April',
		5  => 'May',
		6  => 'June',
		7  => 'July',
		8  => 'August',
		9  => 'September',
		10 => 'October',
		11 => 'November',
		12 => 'December',
	);

	/**
	 * Build one bounded S-140 export.
	 *
	 * @param int[]  $group_ids Authorized group IDs for assignment ownership.
	 * @param int    $month     Schedule month.
	 * @param int    $year      Schedule year.
	 * @param string $format    html, pdf, or docx.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When scoped data or bounded output cannot be built.
	 */
	public static function build( array $group_ids, int $month, int $year, string $format ): array {
		if ( array() === $group_ids ) {
			throw new \RuntimeException( 'No active group scope is available for the meeting schedule export.' );
		}
		if ( ! in_array( $format, array( 'html', 'pdf', 'docx' ), true ) ) {
			throw new \RuntimeException( 'Unsupported meeting schedule export format.' );
		}

		$document = self::document( $group_ids, $month, $year );
		$base     = sprintf( 'S-140_%04d_%02d', $year, $month );
		$bytes    = match ( $format ) {
			'html' => self::html( $document ),
			'pdf' => self::pdf( $document ),
			'docx' => self::docx( $document ),
		};
		if ( strlen( $bytes ) > self::MAX_EXPORT_BYTES ) {
			throw new \RuntimeException( 'Meeting schedule export is too large.' );
		}

		return array(
			'mime'     => match ( $format ) {
				'html' => 'text/html; charset=UTF-8',
				'pdf' => 'application/pdf',
				'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			},
			'filename' => $base . '.' . $format,
			'bytes'    => $bytes,
			'count'    => count( $document['weeks'] ),
		);
	}

	/**
	 * Build one bounded 4-up S-89 student assignment slip PDF export.
	 *
	 * @param int[] $group_ids Authorized group IDs for assignment ownership.
	 * @param int   $month     Schedule month.
	 * @param int   $year      Schedule year.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When scoped data or bounded output cannot be built.
	 */
	public static function build_slips( array $group_ids, int $month, int $year ): array {
		if ( array() === $group_ids ) {
			throw new \RuntimeException( 'No active group scope is available for the student assignment slip export.' );
		}

		$document = self::document( $group_ids, $month, $year );
		$slips    = self::student_slips( $document );
		if ( array() === $slips ) {
			throw new \RuntimeException( 'No eligible student assignments are available for this export period.' );
		}

		$bytes = self::slips_pdf( $slips );
		if ( strlen( $bytes ) > self::MAX_EXPORT_BYTES ) {
			throw new \RuntimeException( 'Student assignment slip export is too large.' );
		}

		return array(
			'mime'     => 'application/pdf',
			'filename' => sprintf( 'S-89_%04d_%02d.pdf', $year, $month ),
			'bytes'    => $bytes,
			'count'    => count( $slips ),
		);
	}

	/**
	 * Build one standalone single-page S-89 student assignment slip PDF export
	 * without 2x2 cut guides.
	 *
	 * @param int[]  $group_ids Authorized group IDs for assignment ownership.
	 * @param int    $month     Schedule month.
	 * @param int    $year      Schedule year.
	 * @param string $week_id   Meeting week identifier.
	 * @param string $part_id   Meeting part identifier.
	 * @param string $classroom Classroom key (`main`, `aux1`, `aux2`).
	 * @param bool   $as_listed Whether to refuse a slip that is not on the list the phones get now:
	 *                          nobody has the part, or [$fingerprint] is another student's. The
	 *                          WordPress page also makes slips with an empty name to fill in by hand.
	 * @param string $fingerprint The `fingerprint` of the slip the phone shows; empty from one without it.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When scoped data, target slip, or bounded output cannot be built. The code is
	 *                           SLIP_CHANGED when the schedule no longer has this slip.
	 */
	public static function build_single_slip( array $group_ids, int $month, int $year, string $week_id, string $part_id, string $classroom, bool $as_listed = false, string $fingerprint = '' ): array {
		if ( array() === $group_ids ) {
			throw new \RuntimeException( 'No active group scope is available for the student assignment slip export.' );
		}
		if ( ! in_array( $classroom, Schedule::CLASSROOMS, true ) ) {
			throw new \RuntimeException( 'The requested classroom is invalid.' );
		}

		$document        = self::document( $group_ids, $month, $year, $as_listed );
		$classroom_count = self::document_classroom_count( $document );
		$active_rooms    = Schedule::active_classrooms( $classroom_count );
		if ( ! in_array( $classroom, $active_rooms, true ) ) {
			throw new \RuntimeException( 'The requested classroom is not active for this schedule.', 409 );
		}

		$target_slip = null;
		$day         = '';
		foreach ( $document['weeks'] as $week ) {
			if ( (string) ( $week['id'] ?? '' ) !== $week_id ) {
				continue;
			}
			if ( null !== ( $week['noMeetingLabel'] ?? null ) ) {
				throw new \RuntimeException( 'Student assignment slips are unavailable for a cancelled meeting week.', 409 );
			}
			$meeting_date = self::display_week_date( $week );
			$parts        = is_array( $week['parts'] ?? null ) ? $week['parts'] : array();
			foreach ( $parts as $part ) {
				if ( ! is_array( $part ) || (string) ( $part['id'] ?? '' ) !== $part_id ) {
					continue;
				}
				if ( ! self::is_student_slip_part( $part ) ) {
					throw new \RuntimeException( 'The requested meeting part does not produce an S-89 student assignment slip.', 409 );
				}
				$part_type          = (string) ( $part['partType'] ?? '' );
				$student_role       = 'talk' === $part_type ? 'speaker' : 'student';
				$requires_assistant = true === (bool) ( $part['requiresAssistant'] ?? false )
					&& in_array( $part_type, array( 'conversation', 'followUp', 'makingDisciples', 'explainingBeliefs' ), true );
				$target_slip        = array(
					'congregation'   => $document['congregation'],
					'date'           => $meeting_date,
					'student'        => self::assignment_name( $part, $student_role, true, $classroom ),
					'assistant'      => $requires_assistant ? self::assignment_name( $part, 'assistant', true, $classroom ) : null,
					'title'          => (string) ( $part['title'] ?? '' ),
					'duration'       => isset( $part['duration'] ) && is_int( $part['duration'] ) ? $part['duration'] : null,
					'partNumber'     => (int) ( $part['partNumber'] ?? 0 ),
					'classroom'      => $classroom,
					'classroomCount' => $classroom_count,
				);
				$assigned           = '' !== self::assignment_name( $part, $student_role, false, $classroom );
				$present            = self::slip_fingerprint( $week_id, $part_id, $classroom, $target_slip['title'], $target_slip['student'], $target_slip['assistant'] );
				if ( $as_listed && ( ! $assigned || ( '' !== $fingerprint && ! hash_equals( $present, $fingerprint ) ) ) ) {
					throw new \RuntimeException( 'The student assignment slip has changed.', 409 );
				}
				// Parts have the same number every week, so the name says which day it is for.
				$day = 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', (string) ( $week['meetingDate'] ?? '' ) )
					? str_replace( '-', '_', (string) $week['meetingDate'] )
					: sprintf( '%04d_%02d', $year, $month );
				break 2;
			}
		}

		if ( null === $target_slip ) {
			throw new \RuntimeException( 'The requested student assignment slip was not found in this schedule period.', 409 );
		}

		$bytes = self::single_slip_pdf( $target_slip );
		if ( strlen( $bytes ) > self::MAX_EXPORT_BYTES ) {
			throw new \RuntimeException( 'Student assignment slip export is too large.' );
		}

		$part_number = (int) $target_slip['partNumber'];
		$part_slug   = $part_number > 0 ? 'part_' . $part_number : 'part';
		$room_suffix = 'main' === $classroom ? '' : '_' . $classroom;

		return array(
			'mime'     => 'application/pdf',
			'filename' => sprintf( 'S-89_%s_%s%s.pdf', $day, $part_slug, $room_suffix ),
			'bytes'    => $bytes,
			'count'    => 1,
		);
	}

	/**
	 * What tells one slip from the next one for the same part: another student, assistant or title.
	 *
	 * Keyed, because a phone sends it back in an address.
	 *
	 * @param string      $week_id   Meeting week ID.
	 * @param string      $part_id   Meeting part ID.
	 * @param string      $classroom Classroom key.
	 * @param string      $title     Part title.
	 * @param string      $student   Student's name as printed.
	 * @param string|null $assistant Assistant's name as printed, or null for a part without one.
	 */
	private static function slip_fingerprint( string $week_id, string $part_id, string $classroom, string $title, string $student, ?string $assistant ): string {
		return substr( Crypto::token_hash( implode( "\n", array( $week_id, $part_id, $classroom, $title, $student, (string) $assistant ) ), 'schedule.slip-fingerprint' ), 0, 32 );
	}

	/**
	 * Build server-formatted S-89 student assignment slip copy blocks for one
	 * non-cancelled meeting week. Mirrors Support_Digests::copy_blocks() so
	 * mobile administrator apps share one server-formatted slip text. A slip
	 * with a name that waits to be published says so, in the text and behind
	 * the name, for every app; its fingerprint stays that of the slip itself.
	 *
	 * @param string                            $week_id           Meeting week ID.
	 * @param list<array<string,mixed>>         $parts             Canonical projected week parts.
	 * @param array<string,array<string,mixed>> $names_by_part_room Map of partId => classroom => role => person array, with 'draft' true for a name that waits.
	 * @param string                            $meeting_date      Effective meeting date (YYYY-MM-DD) or fallback label.
	 * @param string                            $congregation_name Congregation display name.
	 * @param int                               $classroom_count   Configured classroom count (1..3).
	 * @param int                               $schedule_month    Schedule month (1..12).
	 * @param int                               $schedule_year     Schedule year (2000..2200).
	 * @return list<array{weekId:string,partId:string,partNumber:int,title:string,classroom:string,classroomLabel:string,studentName:string,assistantName:?string,month:int,year:int,message:string,fingerprint:string}>
	 */
	public static function student_slips_for_week(
		string $week_id,
		array $parts,
		array $names_by_part_room,
		string $meeting_date,
		string $congregation_name,
		int $classroom_count,
		int $schedule_month,
		int $schedule_year
	): array {
		$classroom_count = max( 1, min( 3, $classroom_count ) );
		$classrooms      = Schedule::active_classrooms( $classroom_count );
		// The whole date, as the WordPress page copies it: the message is read away from the schedule.
		$date       = \DateTimeImmutable::createFromFormat( '!Y-m-d', $meeting_date, new \DateTimeZone( 'UTC' ) );
		$date_label = false !== $date && $date->format( 'Y-m-d' ) === $meeting_date ? $date->format( 'l, j M Y' ) : $meeting_date;
		$slips      = array();
		foreach ( $parts as $part ) {
			if ( ! is_array( $part ) || ! self::is_student_slip_part( $part ) ) {
				continue;
			}
			$part_id                                   = (string) ( $part['id'] ?? '' );
			$part_type                                 = (string) ( $part['partType'] ?? '' );
			$student_role                              = 'talk' === $part_type ? 'speaker' : 'student';
			$requires_assistant                        = true === (bool) ( $part['requiresAssistant'] ?? false )
				&& in_array( $part_type, array( 'conversation', 'followUp', 'makingDisciples', 'explainingBeliefs' ), true );
			$part_with_names                           = $part;
			$part_with_names['assignmentsByClassroom'] = $names_by_part_room[ $part_id ] ?? array();
			$part_with_names['assignments']            = $names_by_part_room[ $part_id ]['main'] ?? array();
			foreach ( $classrooms as $classroom ) {
				// A part nobody has yet has no slip to send.
				if ( '' === self::assignment_name( $part_with_names, $student_role, false, $classroom ) ) {
					continue;
				}
				$student_name   = self::assignment_name( $part_with_names, $student_role, true, $classroom );
				$assistant_name = $requires_assistant
					? self::assignment_name( $part_with_names, 'assistant', true, $classroom )
					: null;
				$slip_data      = array(
					'congregation'   => $congregation_name,
					'date'           => $date_label,
					'student'        => $student_name,
					'assistant'      => $assistant_name,
					'title'          => (string) ( $part['title'] ?? '' ),
					'duration'       => isset( $part['duration'] ) && is_int( $part['duration'] ) ? $part['duration'] : null,
					'partNumber'     => (int) ( $part['partNumber'] ?? 0 ),
					'classroom'      => $classroom,
					'classroomCount' => $classroom_count,
				);
				$waits          = static fn( string $role ): bool => ! empty( $names_by_part_room[ $part_id ][ $classroom ][ $role ]['draft'] );
				$draft_line     = $waits( $student_role ) || ( null !== $assistant_name && $waits( 'assistant' ) ) ? Exports::DRAFT_LINE . "\n\n" : '';
				$slips[]        = array(
					'weekId'         => $week_id,
					'partId'         => $part_id,
					'partNumber'     => (int) ( $part['partNumber'] ?? 0 ),
					'title'          => (string) ( $part['title'] ?? '' ),
					'classroom'      => $classroom,
					'classroomLabel' => Schedule::classroom_label( $classroom ),
					'studentName'    => $student_name . ( $waits( $student_role ) ? ' (draft)' : '' ),
					'assistantName'  => null !== $assistant_name && $waits( 'assistant' ) ? $assistant_name . ' (draft)' : $assistant_name,
					'month'          => $schedule_month,
					'year'           => $schedule_year,
					'message'        => $draft_line . self::format_student_slip_text( $slip_data ),
					'fingerprint'    => self::slip_fingerprint( $week_id, $part_id, $classroom, $slip_data['title'], $student_name, $assistant_name ),
				);
			}
		}
		return $slips;
	}

	/**
	 * Format one S-89 student assignment slip as plain text matching the
	 * WordPress console summary card.
	 *
	 * @param array<string,mixed> $slip Student slip fields.
	 * @return string Plain-text S-89 slip summary.
	 */
	public static function format_student_slip_text( array $slip ): string {
		$part_number = (int) ( $slip['partNumber'] ?? 0 );
		$title       = (string) ( $slip['title'] ?? '' );
		$duration    = isset( $slip['duration'] ) && is_int( $slip['duration'] )
			? ' (' . $slip['duration'] . ' min.)'
			: '';
		$part_label  = ( $part_number > 0 ? 'Part ' . $part_number . ': ' : '' ) . $title . $duration;
		$lines       = array( 'OUR CHRISTIAN LIFE AND MINISTRY MEETING ASSIGNMENT (S-89)' );
		$cong        = trim( (string) ( $slip['congregation'] ?? '' ) );
		if ( '' !== $cong ) {
			$lines[] = 'Congregation: ' . $cong;
		}
		$lines[] = 'Name: ' . (string) ( $slip['student'] ?? '________' );
		if ( is_string( $slip['assistant'] ?? null ) ) {
			$lines[] = 'Assistant: ' . $slip['assistant'];
		}
		$lines[] = 'Date: ' . (string) ( $slip['date'] ?? '' );
		$lines[] = 'Assignment: ' . $part_label;
		if ( (int) ( $slip['classroomCount'] ?? 1 ) > 1 ) {
			$lines[] = 'To be given in: ' . Schedule::classroom_label( (string) ( $slip['classroom'] ?? 'main' ) );
		}
		$lines[] = 'Note: Please refer to your Life and Ministry Meeting Workbook for the material relevant to your assignment.';
		return implode( "\n", $lines );
	}

	/**
	 * Load the normalized schedule without exposing participants outside scope.
	 *
	 * @param int[] $group_ids Authorized group IDs.
	 * @param int   $month     Schedule month.
	 * @param int   $year      Schedule year.
	 * @param bool  $every_group Whether to read everyone's assignments, for a caller that has checked access to
	 *                           every active group: a retired group's number stays on its publishers' assignments.
	 * @return array{congregation:string,month:int,year:int,classroomCount:int,weeks:list<array<string,mixed>>}
	 * @throws \RuntimeException When a bounded schedule read is unavailable.
	 */
	private static function document( array $group_ids, int $month, int $year, bool $every_group = false ): array {
		global $wpdb;
		$weeks        = Installer::table( 'meeting_weeks' );
		$parts        = Installer::table( 'meeting_parts' );
		$assignments  = Installer::table( 'assignments' );
		$participants = Installer::table( 'participants' );
		$window       = Schedule_Period::storage_year_window( $year );

		$week_rows = self::db_rows(
			$wpdb->prepare(
				'SELECT id,week_date,bible_reading,month,year FROM %i
				 WHERE year BETWEEN %d AND %d
				 LIMIT 1001',
				$weeks,
				$window['min'],
				$window['max']
			),
			1000
		);
		foreach ( $week_rows as $week ) {
			if ( null === Schedule_Period::for_week( $week ) ) {
				throw new \RuntimeException( 'A meeting week could not be assigned to an export period safely.' );
			}
		}
		$week_rows = array_values( array_filter( $week_rows, static fn( array $week ): bool => Schedule_Period::contains( $week, $month, $year ) ) );
		if ( array() === $week_rows ) {
			throw new \RuntimeException( 'No meeting weeks are available for this export period.', 409 );
		}
		usort( $week_rows, static fn( array $a, array $b ): int => self::week_sort_key( $a ) <=> self::week_sort_key( $b ) );

		$week_ids  = array_map( static fn( array $week ): string => (string) $week['id'], $week_rows );
		$week_in   = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		$part_args = array_merge( array( $parts ), $week_ids );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $group_where and $week_in are generated placeholder lists whose values remain prepare arguments.
		$part_rows = self::db_rows(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Arguments include the generated week IDs.
			$wpdb->prepare(
				'SELECT mp.id,mp.meeting_week_id,mp.section,mp.part_number,mp.title,mp.duration,mp.part_type,mp.requires_assistant,mp.song_number,mp.delegated,mp.start_time_override,mp.is_placeholder
				 FROM %i mp WHERE mp.meeting_week_id IN (' . $week_in . ') LIMIT 5001',
				...$part_args
			),
			self::MAX_ROWS
		);

		$group_where     = $every_group ? '' : 'a.group_id IN (' . implode( ',', array_fill( 0, count( $group_ids ), '%d' ) ) . ') AND';
		$assignment_args = array_merge( array( $assignments, $participants, $parts ), $every_group ? array() : $group_ids, $week_ids );
		$assignment_rows = self::db_rows(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Arguments include the generated group scope and week IDs.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Generated placeholders only.
				'SELECT a.meeting_part_id,a.classroom,a.role,a.is_draft,p.first_name,p.last_name,p.gender
				 FROM %i a
				 INNER JOIN %i p ON p.id = a.participant_id
				 INNER JOIN %i mp ON mp.id = a.meeting_part_id
				 WHERE ' . $group_where . ' mp.meeting_week_id IN (' . $week_in . ') LIMIT 5001',
				...$assignment_args
			),
			self::MAX_ROWS
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		$by_part_classroom = array();
		foreach ( $assignment_rows as $assignment ) {
			$classroom = (string) ( $assignment['classroom'] ?? 'main' );
			if ( ! in_array( $classroom, Schedule::CLASSROOMS, true ) ) {
				$classroom = 'main';
			}
			$by_part_classroom[ (string) $assignment['meeting_part_id'] ][ $classroom ][ (string) $assignment['role'] ] = array(
				'firstName' => (string) $assignment['first_name'],
				'lastName'  => (string) $assignment['last_name'],
				'gender'    => (string) $assignment['gender'],
				'draft'     => ! empty( $assignment['is_draft'] ),
			);
		}

		$parts_by_week = array();
		foreach ( $part_rows as $part ) {
			$part_id                        = (string) $part['id'];
			$part['partNumber']             = (int) $part['part_number'];
			$part['partType']               = (string) $part['part_type'];
			$part['requiresAssistant']      = 1 === (int) $part['requires_assistant'];
			$part['songNumber']             = null === $part['song_number'] ? null : (int) $part['song_number'];
			$part['startTimeOverride']      = null === $part['start_time_override'] ? null : (string) $part['start_time_override'];
			$part['isPlaceholder']          = 1 === (int) $part['is_placeholder'];
			$part['delegated']              = 1 === (int) $part['delegated'];
			$part['duration']               = null === $part['duration'] ? null : (int) $part['duration'];
			$part['assignmentsByClassroom'] = $by_part_classroom[ $part_id ] ?? array();
			$part['assignments']            = $by_part_classroom[ $part_id ]['main'] ?? array();
			$parts_by_week[ (string) $part['meeting_week_id'] ][] = $part;
		}

		$nominal_dates = array();
		foreach ( $week_rows as $week ) {
			$dates = Support_Digests::resolved_dates( $week );
			if ( null === $dates ) {
				throw new \RuntimeException( 'A meeting week could not be resolved for export safely.' );
			}
			$nominal_dates[ (string) $week['id'] ] = $dates;
		}
		$calendar_states  = Support_Digests::operational_week_states( $nominal_dates );
		$normalized_weeks = array();
		foreach ( $week_rows as $week ) {
			$calendar = $calendar_states[ (string) $week['id'] ];
			if ( true === ( $calendar['circuitVisitConflict'] ?? false ) ) {
				throw new \RuntimeException( 'Resolve the duplicate circuit-visit events for this meeting week before exporting its schedule.' );
			}
			$week['weekDate']           = (string) $week['week_date'];
			$week['bibleReading']       = (string) $week['bible_reading'];
			$week['month']              = (int) $week['month'];
			$week['year']               = (int) $week['year'];
			$week['scheduleMonth']      = $month;
			$week['scheduleYear']       = $year;
			$week['parts']              = Schedule::project_circuit_visit_parts(
				self::sort_parts( $parts_by_week[ (string) $week['id'] ] ?? array() ),
				is_array( $calendar['circuitVisitProgram'] ?? null ) ? $calendar['circuitVisitProgram'] : null
			);
			$week['nominalMeetingDate'] = $calendar['nominalMeeting'];
			$week['meetingDate']        = $calendar['effectiveMeeting'];
			$week['circuitVisit']       = $calendar['circuitVisit'];
			$week['rescheduled']        = $calendar['rescheduled'];
			$week['noMeetingLabel']     = $calendar['midweekCancelled']
				? ( $calendar['midweekCancellingLabels'][0] ?? 'Congregation event' )
				: null;
			$normalized_weeks[]         = $week;
		}
		$classroom_count = Settings::classroom_count();
		if ( self::prints_a_waiting_name( $normalized_weeks, $classroom_count ) ) {
			$normalized_weeks = array_map( static fn( array $week ): array => array( 'draft' => true ) + $week, $normalized_weeks );
		}

		return array(
			'congregation'   => self::congregation_name(),
			'month'          => $month,
			'year'           => $year,
			'classroomCount' => $classroom_count,
			'weeks'          => $normalized_weeks,
		);
	}

	/**
	 * Whether the schedule prints a name that waits to be published. Then every
	 * page says that it is a draft, as each one may be hung up by itself.
	 *
	 * @param list<array<string,mixed>> $weeks           Normalized export weeks.
	 * @param int                       $classroom_count Active classroom count.
	 */
	private static function prints_a_waiting_name( array $weeks, int $classroom_count ): bool {
		$classrooms = Schedule::active_classrooms( $classroom_count );
		foreach ( $weeks as $week ) {
			if ( null !== $week['noMeetingLabel'] ) {
				continue;
			}
			foreach ( $week['parts'] as $part ) {
				if ( $part['delegated'] ) {
					continue;
				}
				foreach ( $classrooms as $classroom ) {
					if ( in_array( true, array_column( $part['assignmentsByClassroom'][ $classroom ] ?? array(), 'draft' ), true ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Run one already-prepared bounded export query.
	 *
	 * @param string $query Prepared SQL query.
	 * @param int    $limit Maximum accepted rows.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the read fails or exceeds its bound.
	 */
	private static function db_rows( string $query, int $limit ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller supplies a query returned by $wpdb->prepare().
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > $limit ) {
			throw new \RuntimeException( 'Meeting schedule export data is unavailable.' );
		}
		return $rows;
	}

	/** Return the configured public congregation name. */
	private static function congregation_name(): string {
		return Congregation_Profile::congregation_name();
	}

	/**
	 * Return the requested schedule period label for every boundary-week page.
	 *
	 * @param array<string,mixed> $week Normalized export week.
	 */
	private static function schedule_month_label( array $week ): string {
		$month = (int) ( $week['scheduleMonth'] ?? $week['month'] ?? 0 );
		$year  = (int) ( $week['scheduleYear'] ?? $week['year'] ?? 0 );
		return strtoupper( ( self::MONTH_NAMES[ $month ] ?? '' ) . ' ' . $year );
	}

	/**
	 * Convert a workbook date label to a sortable numeric key.
	 *
	 * @param array<string,mixed> $week Week row.
	 * @return int Sortable date key.
	 */
	private static function week_sort_key( array $week ): int {
		$period = Schedule_Period::for_week( $week );
		if ( null !== $period ) {
			return (int) str_replace( '-', '', $period['start'] );
		}
		return (int) ( $week['year'] ?? 0 ) * 10000 + (int) ( $week['month'] ?? 0 ) * 100;
	}

	/**
	 * Sort parts into the local tool's canonical section order.
	 *
	 * @param list<array<string,mixed>> $parts Parts.
	 * @return list<array<string,mixed>>
	 */
	private static function sort_parts( array $parts ): array {
		$order = array(
			'treasures' => 0,
			'ministry'  => 1,
			'living'    => 2,
		);
		usort(
			$parts,
			static function ( array $a, array $b ) use ( $order ): int {
				$section = ( $order[ (string) $a['section'] ] ?? 9 ) <=> ( $order[ (string) $b['section'] ] ?? 9 );
				return 0 !== $section ? $section : (int) $a['partNumber'] <=> (int) $b['partNumber'];
			}
		);
		return $parts;
	}

	/**
	 * Return the actual meeting-date label used in printable output.
	 *
	 * Imported workbook labels remain editable source metadata. Circuit-visit
	 * weeks instead display their projected operational weekday.
	 *
	 * @param array<string,mixed> $week Normalized export week.
	 */
	private static function display_week_date( array $week ): string {
		$value = (string) ( $week['meetingDate'] ?? '' );
		$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( false !== $date && $date->format( 'Y-m-d' ) === $value ) {
			return strtoupper( $date->format( 'F j' ) );
		}
		return (string) ( $week['weekDate'] ?? '' );
	}

	/**
	 * Render the local tool's printable S-140 HTML.
	 *
	 * @param array{congregation:string,month:int,year:int,classroomCount?:int,weeks:list<array<string,mixed>>} $document Schedule.
	 */
	private static function html( array $document ): string {
		$congregation       = self::html_escape( $document['congregation'] );
		$congregation_upper = self::html_escape( strtoupper( $document['congregation'] ) );
		$classroom_count    = self::document_classroom_count( $document );
		$classrooms         = Schedule::active_classrooms( $classroom_count );
		$style              = self::html_style( $classroom_count );
		$body               = '';
		foreach ( $document['weeks'] as $week ) {
			$month_label = self::schedule_month_label( $week );
			$header      = '<div class="week-header"><div class="cong">' . $congregation_upper . '</div><div class="schedule">Midweek Meeting Schedule: ' . self::html_escape( $month_label ) . '</div>' . self::html_draft_line( $week );
			if ( null !== $week['noMeetingLabel'] ) {
				$body .= '<div class="week">' . $header . '<div class="date">Date: ' . self::html_escape( self::display_week_date( $week ) ) . '</div></div>'
					. '<div class="no-meeting"><div class="no-meeting-title">No meeting</div><div class="no-meeting-label">' . self::html_escape( (string) $week['noMeetingLabel'] ) . '</div></div></div>';
				continue;
			}

			$chairman       = self::chairman_name( $week, true );
			$counselor_line = self::html_counselor_line( $week, $classroom_count );
			$body          .= '<div class="week">' . $header
				. '<div class="meeting-type">Life and Ministry Meeting</div><div class="date">Date: ' . self::html_escape( self::display_week_date( $week ) ) . '</div>'
				. '<div class="chairman">CHAIRMAN: ' . self::html_escape( $chairman ) . '</div>'
				. $counselor_line
				. '</div>'
				. '<div class="bible-reading">' . self::html_escape( (string) $week['bibleReading'] ) . '</div>';

			$groups      = self::part_groups( $week['parts'] );
			$start_times = self::start_times( $week['parts'] );
			foreach ( $groups['intro'] as $part ) {
				$body .= self::html_part( $part, $chairman, $start_times[ (string) $part['id'] ] ?? '', $classrooms );
			}
			$sections = array(
				'treasures' => array( "Treasures From God's Word", 'banner-treasures' ),
				'ministry'  => array( 'Apply Yourself to the Field Ministry', 'banner-ministry' ),
				'living'    => array( 'Living as Christians', 'banner-living' ),
			);
			foreach ( $sections as $key => $definition ) {
				if ( array() === $groups[ $key ] ) {
					continue;
				}
				$body        .= '<div class="section-banner ' . $definition[1] . '">' . self::html_escape( $definition[0] ) . '</div>';
				$by_classroom = false;
				foreach ( $groups[ $key ] as $part ) {
					if ( ! $by_classroom && self::starts_classroom_rows( $part, $classroom_count ) ) {
						$by_classroom = true;
						$body        .= self::html_classroom_header_row( $classrooms );
					}
					$body .= self::html_part( $part, $chairman, $start_times[ (string) $part['id'] ] ?? '', $classrooms, $by_classroom );
				}
			}
			$body .= '<div class="workbook-note">Please refer to your Life and Ministry Meeting Workbook for the material relevant to your assignment</div></div>';
		}

		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<meta http-equiv="Content-Security-Policy" content="default-src &apos;none&apos;; style-src &apos;unsafe-inline&apos;; img-src &apos;none&apos;; object-src &apos;none&apos;; base-uri &apos;none&apos;; form-action &apos;none&apos;">'
			. '<title>CLM Schedule - ' . $congregation . '</title><style>' . $style . '</style></head><body>' . $body . '</body></html>';
	}

	/**
	 * The line under the title of a schedule with names that wait, set as the
	 * date is; nothing on another one. For the printable page and for the PDF.
	 *
	 * @param array<string,mixed> $week Normalized export week.
	 */
	private static function html_draft_line( array $week ): string {
		return empty( $week['draft'] )
			? ''
			: '<div class="date draft" style="color:#' . self::COLOR_DRAFT . '">' . self::html_escape( Exports::DRAFT_LINE ) . '</div>';
	}

	/**
	 * Return the local S-140 printable stylesheet.
	 *
	 * @param int $classroom_count Active classroom count (1..3).
	 */
	private static function html_style( int $classroom_count = 1 ): string {
		$base = '@page{size:A4;margin:8mm}html,body{margin:0;padding:0;color:#111}body{font-family:Arial,sans-serif;font-size:12pt}.week{page-break-after:always;break-after:page;max-width:1040px;margin:0 auto;padding:14px;min-height:calc(100vh - 40px);display:flex;flex-direction:column}.week:last-child{page-break-after:auto;break-after:auto}.week-header{border:1.5pt solid #000;text-align:center;padding:10px 14px;margin-bottom:4px}.week-header .cong{font-weight:bold;font-size:13pt;text-transform:uppercase}.week-header .schedule{font-weight:bold;font-size:12pt;text-transform:uppercase;margin-top:5px}.week-header .meeting-type{color:#' . self::COLOR_LIVING . ';font-weight:bold;font-style:italic;font-size:14pt;margin-top:6px}.week-header .date{font-weight:bold;font-size:11pt;margin-top:6px}.week-header .chairman{font-weight:bold;font-size:11pt;margin-top:4px}.bible-reading{text-align:center;font-weight:bold;font-size:11pt;margin:10px 0 2px}.section-banner{font-weight:bold;font-size:14pt;text-transform:uppercase;letter-spacing:1px;margin:14px 0 4px;padding:0}.banner-treasures{color:#' . self::COLOR_TREASURES . '}.banner-ministry{color:#' . self::COLOR_MINISTRY . '}.banner-living{color:#' . self::COLOR_LIVING . '}.part{display:flex;align-items:baseline;padding:6px;font-size:11pt;gap:12px}.part-time{width:56px;flex-shrink:0;color:#555;font-size:10pt;font-variant-numeric:tabular-nums}.part-title{flex:1;min-width:0}.part-duration{color:#666;font-size:10pt;white-space:nowrap}.part-name{text-align:right;min-width:240px;flex-shrink:0}.name-label{font-style:italic;font-size:10pt;color:#333}.name-bold{font-weight:bold}.pending{color:#B8860B;font-style:italic;font-size:10pt}.song{font-style:italic}.workbook-note{margin-top:auto;text-align:center;font-size:9pt;font-style:italic;color:#555;padding-top:18px;border-top:1px solid #ddd}.no-meeting{margin:auto 0;text-align:center;border:1.5pt solid #' . self::COLOR_LIVING . ';color:#' . self::COLOR_LIVING . ';padding:36px 20px}.no-meeting-title{font-weight:bold;font-size:18pt;text-transform:uppercase;letter-spacing:2px}.no-meeting-label{font-weight:bold;font-size:13pt;margin-top:10px;color:#111}@media print{body{font-size:11pt}.week{box-sizing:border-box;min-height:100vh;display:flex;flex-direction:column;page-break-after:always;padding:10px 10px 14px;max-width:none}.week:last-child{page-break-after:auto;break-after:auto}.part{page-break-inside:avoid;break-inside:avoid;padding:7px 8px}.section-banner{page-break-after:avoid;break-after:avoid;margin-top:16px;margin-bottom:6px}.bible-reading{margin:14px 0 4px}.workbook-note{margin-top:auto;padding-top:14px;page-break-inside:avoid;break-inside:avoid}}';
		if ( $classroom_count <= 1 ) {
			return $base;
		}
		$grid_width = $classroom_count >= 3 ? '58%' : '52%';
		$cell_font  = $classroom_count >= 3 ? '9.5pt' : '10pt';
		return $base
			. '.week-header .counselors{font-weight:bold;font-size:10pt;margin-top:3px;color:#222}'
			. '.classroom-header{display:flex;align-items:baseline;gap:12px;padding:2px 6px 4px;border-bottom:1px solid #ccc;font-size:9pt;font-weight:bold;color:#444;text-transform:uppercase;letter-spacing:.3px}'
			. '.classroom-header .part-title{visibility:hidden}'
			. '.part-classrooms{display:grid;grid-template-columns:repeat(' . $classroom_count . ',minmax(0,1fr));gap:10px;flex:0 0 ' . $grid_width . ';text-align:right;font-size:' . $cell_font . '}'
			. '.classroom-cell{min-width:0;overflow-wrap:break-word}';
	}

	/**
	 * Render the auxiliary classroom counselor header line for HTML output.
	 *
	 * @param array<string,mixed> $week            Meeting week.
	 * @param int                 $classroom_count Active classroom count.
	 */
	private static function html_counselor_line( array $week, int $classroom_count ): string {
		if ( $classroom_count <= 1 ) {
			return '';
		}
		$segments = self::counselor_header_segments( $week, $classroom_count, true );
		return '<div class="counselors">' . self::html_escape( implode( ' · ', $segments ) ) . '</div>';
	}

	/**
	 * Render the classroom column header row for HTML sections containing student parts.
	 *
	 * @param string[] $classrooms Active classrooms.
	 */
	private static function html_classroom_header_row( array $classrooms ): string {
		$cells = '';
		foreach ( $classrooms as $classroom ) {
			$cells .= '<span class="classroom-cell">' . self::html_escape( self::short_classroom_label( $classroom ) ) . '</span>';
		}
		return '<div class="classroom-header"><span class="part-time"></span><span class="part-title">&nbsp;</span><span class="part-classrooms">' . $cells . '</span></div>';
	}

	/**
	 * Render one printable HTML meeting row.
	 *
	 * @param array<string,mixed> $part         Meeting part.
	 * @param string              $chairman     Chairman display name.
	 * @param string              $start_time   Row start time.
	 * @param string[]            $classrooms   Active classrooms.
	 * @param bool                $by_classroom Whether the names stand in columns under the classroom headings.
	 * @return string Escaped HTML.
	 */
	private static function html_part( array $part, string $chairman, string $start_time, array $classrooms = array( 'main' ), bool $by_classroom = false ): string {
		$duration = null !== $part['duration'] ? ' <span class="part-duration">(' . (int) $part['duration'] . ' min.)</span>' : '';
		$time     = 'prayer' === $part['partType'] ? 'Prayer' : $start_time;
		$class    = 'song' === $part['partType'] ? 'part song' : 'part';
		if ( $by_classroom ) {
			$is_student = Schedule::is_student_classroom_part( $part );
			$cells      = '';
			foreach ( $classrooms as $classroom ) {
				// A later part that is for everyone is given in the main hall.
				$cells .= '<span class="classroom-cell">' . ( $is_student || 'main' === $classroom ? self::html_name_cell( $part, $chairman, $classroom, ! $is_student ) : '' ) . '</span>';
			}
			return '<div class="' . $class . '"><span class="part-time">' . self::html_escape( $time ) . '</span><span class="part-title">'
				. self::html_escape( (string) $part['title'] ) . $duration . '</span><span class="part-classrooms">' . $cells . '</span></div>';
		}
		return '<div class="' . $class . '"><span class="part-time">' . self::html_escape( $time ) . '</span><span class="part-title">'
			. self::html_escape( (string) $part['title'] ) . $duration . '</span><span class="part-name">' . self::html_name_cell( $part, $chairman ) . '</span></div>';
	}

	/**
	 * Render the assignment column for one HTML row.
	 *
	 * @param array<string,mixed> $part          Meeting part.
	 * @param string              $chairman      Chairman display name.
	 * @param string              $classroom     Classroom identifier.
	 * @param bool                $include_label Whether to prefix student rows with a role label.
	 * @return string Escaped HTML fragments.
	 */
	private static function html_name_cell( array $part, string $chairman, string $classroom = 'main', bool $include_label = true ): string {
		$resolved = self::resolve_part_assignee( $part, $chairman, $classroom, true );
		if ( 'empty' === $resolved['kind'] ) {
			return '';
		}
		if ( 'pending' === $resolved['kind'] ) {
			return '<span class="pending">— Pending</span>';
		}
		$prefix = null !== $resolved['label'] && $include_label
			? '<span class="name-label">' . self::html_escape( $resolved['label'] ) . ': </span>'
			: '';
		$suffix = null !== $resolved['suffix']
			? ' <span class="name-label">' . self::html_escape( $resolved['suffix'] ) . '</span>'
			: '';
		return $prefix . '<span class="name-bold">' . self::html_escape( $resolved['name'] ) . '</span>' . $suffix;
	}

	/**
	 * Render a downloadable PDF whose table geometry follows the local print export.
	 *
	 * The regular printable HTML deliberately uses flexbox for browsers. Dompdf
	 * does not support flexbox, so the PDF uses a fixed three-column table and
	 * keeps one meeting week on each page.
	 *
	 * @param array{congregation:string,month:int,year:int,weeks:list<array<string,mixed>>} $document Schedule.
	 * @return string PDF bytes.
	 */
	private static function pdf( array $document ): string {
		return Form_Pdf::render(
			self::pdf_html( $document ),
			'portrait',
			'Helvetica',
			'Meeting schedule PDF generation failed.'
		);
	}

	/**
	 * Render a 4-up A4 portrait PDF of S-89 student assignment slips.
	 *
	 * @param array<int,array<string,mixed>> $slips Extracted student assignment slips.
	 * @return string PDF bytes.
	 */
	private static function slips_pdf( array $slips ): string {
		return Form_Pdf::render(
			self::slips_pdf_html( $slips ),
			'portrait',
			'Helvetica',
			'Student assignment slip PDF generation failed.'
		);
	}

	/**
	 * Render a standalone single-page portrait PDF for one S-89 student assignment slip.
	 *
	 * @param array<string,mixed> $slip Extracted student assignment slip.
	 * @return string PDF bytes.
	 */
	private static function single_slip_pdf( array $slip ): string {
		return Form_Pdf::render(
			self::single_slip_pdf_html( $slip ),
			'portrait',
			'Helvetica',
			'Student assignment slip PDF generation failed.'
		);
	}

	/**
	 * Extract eligible student assignment slips from a normalized monthly schedule.
	 *
	 * @param array{congregation:string,month:int,year:int,classroomCount?:int,weeks:list<array<string,mixed>>} $document Schedule.
	 * @return list<array{congregation:string,date:string,student:string,assistant:?string,title:string,duration:?int,partNumber:int,classroom:string,classroomCount:int}>
	 */
	private static function student_slips( array $document ): array {
		$classroom_count = self::document_classroom_count( $document );
		$classrooms      = Schedule::active_classrooms( $classroom_count );
		$slips           = array();
		foreach ( $document['weeks'] as $week ) {
			if ( null !== ( $week['noMeetingLabel'] ?? null ) ) {
				continue;
			}
			$meeting_date = self::display_week_date( $week );
			$parts        = is_array( $week['parts'] ?? null ) ? $week['parts'] : array();
			foreach ( $parts as $part ) {
				if ( ! is_array( $part ) || ! self::is_student_slip_part( $part ) ) {
					continue;
				}
				$part_type          = (string) ( $part['partType'] ?? '' );
				$student_role       = 'talk' === $part_type ? 'speaker' : 'student';
				$requires_assistant = true === (bool) ( $part['requiresAssistant'] ?? false )
					&& in_array( $part_type, array( 'conversation', 'followUp', 'makingDisciples', 'explainingBeliefs' ), true );
				foreach ( $classrooms as $classroom ) {
					$slips[] = array(
						'congregation'   => $document['congregation'],
						'date'           => $meeting_date,
						'student'        => self::assignment_name( $part, $student_role, true, $classroom ),
						'assistant'      => $requires_assistant ? self::assignment_name( $part, 'assistant', true, $classroom ) : null,
						'title'          => (string) ( $part['title'] ?? '' ),
						'duration'       => isset( $part['duration'] ) && is_int( $part['duration'] ) ? $part['duration'] : null,
						'partNumber'     => (int) ( $part['partNumber'] ?? 0 ),
						'classroom'      => $classroom,
						'classroomCount' => $classroom_count,
					);
				}
			}
		}
		return $slips;
	}

	/**
	 * Return whether a meeting part produces an S-89 student assignment slip.
	 *
	 * @param array<string,mixed> $part Meeting part.
	 */
	private static function is_student_slip_part( array $part ): bool {
		if ( true === (bool) ( $part['delegated'] ?? false ) ) {
			return false;
		}
		$part_type = (string) ( $part['partType'] ?? '' );
		if ( in_array( $part_type, array( 'bibleReading', 'conversation', 'followUp', 'makingDisciples', 'explainingBeliefs' ), true ) ) {
			return true;
		}
		return 'talk' === $part_type && 'ministry' === (string) ( $part['section'] ?? '' );
	}

	/**
	 * Build self-contained, 4-up table-based S-89 PDF source markup.
	 *
	 * @param array<int,array<string,mixed>> $slips Student assignment slips.
	 * @return string Escaped HTML.
	 */
	private static function slips_pdf_html( array $slips ): string {
		$pages = array_chunk( $slips, 4 );
		$body  = '';
		foreach ( $pages as $page_index => $page_slips ) {
			if ( 0 < $page_index ) {
				$body .= '<div class="page-break"></div>';
			}
			$page_slips = array_pad( $page_slips, 4, null );
			$body      .= '<div class="slip-page"><table class="slip-grid"><colgroup><col style="width:50%"><col style="width:50%"></colgroup>';
			for ( $row = 0; $row < 2; ++$row ) {
				$body .= '<tr>';
				for ( $col = 0; $col < 2; ++$col ) {
					$slip  = $page_slips[ ( $row * 2 ) + $col ];
					$body .= self::slip_pdf_cell( $slip );
				}
				$body .= '</tr>';
			}
			$body .= '</table></div>';
		}

		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>' . self::slips_pdf_style() . '</style></head><body>' . $body . '</body></html>';
	}

	/**
	 * Build self-contained single-slip S-89 PDF source markup without 2x2 cut guides.
	 *
	 * @param array<string,mixed> $slip Student assignment slip.
	 * @return string Escaped HTML.
	 */
	private static function single_slip_pdf_html( array $slip ): string {
		$body = '<div class="slip-single-page">' . self::slip_card_html( $slip ) . '</div>';
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>' . self::single_slip_pdf_style() . '</style></head><body>' . $body . '</body></html>';
	}

	/**
	 * Render one cell in the 2x2 S-89 slip grid.
	 *
	 * @param array<string,mixed>|null $slip Student assignment slip or null for an empty pad cell.
	 * @return string Escaped table cell.
	 */
	private static function slip_pdf_cell( ?array $slip ): string {
		if ( null === $slip ) {
			return '<td class="slip-cell slip-empty">&nbsp;</td>';
		}
		return '<td class="slip-cell">' . self::slip_card_html( $slip ) . '</td>';
	}

	/**
	 * Render the inner S-89 card markup shared by 4-up and single-slip PDFs.
	 *
	 * @param array<string,mixed> $slip Student assignment slip.
	 * @return string Escaped card markup.
	 */
	private static function slip_card_html( array $slip ): string {
		$congregation = self::html_escape( strtoupper( self::slip_text( (string) ( $slip['congregation'] ?? '' ), 60 ) ) );
		$date         = self::html_escape( (string) ( $slip['date'] ?? '' ) );
		// Keep text bounded so both 4-up and single-slip cards remain on one page.
		$student     = self::html_escape( self::slip_text( (string) ( $slip['student'] ?? '________' ), 60 ) );
		$assistant   = is_string( $slip['assistant'] ?? null ) ? self::html_escape( self::slip_text( $slip['assistant'], 60 ) ) : null;
		$title       = self::html_escape( self::slip_text( (string) ( $slip['title'] ?? '' ), 90 ) );
		$part_number = (int) ( $slip['partNumber'] ?? 0 );
		$duration    = isset( $slip['duration'] ) && is_int( $slip['duration'] )
			? ' (' . $slip['duration'] . '&nbsp;min.)'
			: '';
		$part_label  = ( $part_number > 0 ? 'Part ' . $part_number . ': ' : '' ) . $title . $duration;

		$assistant_row   = null !== $assistant
			? '<div class="slip-field"><span class="slip-label">Assistant:</span> <span class="slip-value">' . $assistant . '</span></div>'
			: '';
		$classroom_count = max( 1, min( 3, (int) ( $slip['classroomCount'] ?? 1 ) ) );
		$classroom_row   = '';
		if ( $classroom_count > 1 ) {
			$active_classroom = (string) ( $slip['classroom'] ?? 'main' );
			$options          = array();
			foreach ( Schedule::active_classrooms( $classroom_count ) as $room ) {
				$checked   = $room === $active_classroom ? '&#9745;' : '&#9744;';
				$options[] = '<span class="slip-room-opt' . ( $room === $active_classroom ? ' slip-room-active' : '' ) . '">' . $checked . ' ' . self::html_escape( Schedule::classroom_label( $room ) ) . '</span>';
			}
			$classroom_row = '<div class="slip-location"><div class="slip-label">To be given in:</div><div class="slip-rooms">' . implode( ' ', $options ) . '</div></div>';
		}

		return '<div class="slip-card">'
			. '<div class="slip-header">'
			. '<div class="slip-form-title">OUR CHRISTIAN LIFE AND MINISTRY MEETING ASSIGNMENT</div>'
			. '<div class="slip-cong">' . $congregation . '</div>'
			. '</div>'
			. '<div class="slip-body">'
			. '<div class="slip-field"><span class="slip-label">Name:</span> <span class="slip-value">' . $student . '</span></div>'
			. $assistant_row
			. '<div class="slip-field"><span class="slip-label">Date:</span> <span class="slip-value">' . $date . '</span></div>'
			. '<div class="slip-assignment"><div class="slip-label">Assignment:</div><div class="slip-part">' . $part_label . '</div></div>'
			. $classroom_row
			. '</div>'
			. '<div class="slip-footer">'
			. '<div class="slip-note">Note to student: Please refer to your Life and Ministry Meeting Workbook for the material relevant to your assignment.</div>'
			. '<div class="slip-code">S-89</div>'
			. '</div>'
			. '</div>';
	}

	/**
	 * Shorten one slip value to a number of characters, marking the cut with an ellipsis.
	 *
	 * @param string $value Unescaped text.
	 * @param int    $max   Maximum characters, including the ellipsis.
	 */
	private static function slip_text( string $value, int $max ): string {
		return mb_strlen( $value, 'UTF-8' ) > $max ? rtrim( mb_substr( $value, 0, $max - 1, 'UTF-8' ) ) . "\u{2026}" : $value;
	}

	/** Return the 4-up A4 portrait S-89 PDF stylesheet with cut guides. */
	private static function slips_pdf_style(): string {
		return '@page{size:A4;margin:8mm}html,body{margin:0;padding:0;color:#111;font-family:Helvetica,Arial,"DejaVu Sans",sans-serif;font-size:10pt}'
			. '.page-break{height:0;page-break-before:always}'
			. '.slip-page{width:100%;height:278mm;page-break-inside:avoid}'
			. '.slip-grid{width:100%;height:278mm;border-collapse:collapse;table-layout:fixed}'
			. '.slip-cell{width:50%;height:138mm;vertical-align:top;padding:5mm;border:0.75pt dashed #888;box-sizing:border-box}'
			. '.slip-empty{background:#fff}'
			. '.slip-card{position:relative;height:126mm;border:1pt solid #222;padding:5mm;box-sizing:border-box}'
			. '.slip-header{text-align:center;border-bottom:1pt solid #222;padding-bottom:4mm;margin-bottom:5mm}'
			. '.slip-form-title{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:9.5pt;line-height:1.25;letter-spacing:.2pt}'
			. '.slip-cong{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:8.5pt;color:#444;margin-top:2mm}'
			. '.slip-body{font-size:10pt;line-height:1.45}'
			. '.slip-field{margin-bottom:3.5mm;border-bottom:0.5pt solid #ccc;padding-bottom:1.5mm}'
			. '.slip-label{font-weight:bold;color:#333}'
			. '.slip-value{font-family:"DejaVu Sans",sans-serif;font-weight:bold;color:#111}'
			. '.slip-assignment{margin-top:4mm}'
			. '.slip-part{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:10.5pt;margin-top:1.5mm;line-height:1.3}'
			. '.slip-location{margin-top:3.5mm;font-size:8.5pt;line-height:1.35}'
			. '.slip-rooms{margin-top:1mm}'
			. '.slip-room-opt{font-family:"DejaVu Sans",sans-serif;display:inline-block;margin-right:3mm;color:#444}'
			. '.slip-room-active{font-weight:bold;color:#111}'
			. '.slip-footer{position:absolute;left:5mm;right:5mm;bottom:4mm;border-top:0.5pt solid #bbb;padding-top:2.5mm}'
			. '.slip-note{font-size:8pt;font-style:italic;color:#444;line-height:1.3}'
			. '.slip-code{font-size:7.5pt;font-weight:bold;color:#666;text-align:right;margin-top:1.5mm}';
	}

	/** Return the standalone single-slip S-89 PDF stylesheet without cut guides. */
	private static function single_slip_pdf_style(): string {
		return '@page{size:A5 portrait;margin:10mm}html,body{margin:0;padding:0;color:#111;font-family:Helvetica,Arial,"DejaVu Sans",sans-serif;font-size:11pt}'
			. '.slip-single-page{width:100%;page-break-inside:avoid}'
			. '.slip-card{position:relative;height:186mm;border:1.25pt solid #222;padding:8mm;box-sizing:border-box}'
			. '.slip-header{text-align:center;border-bottom:1.25pt solid #222;padding-bottom:5mm;margin-bottom:7mm}'
			. '.slip-form-title{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:12pt;line-height:1.3;letter-spacing:.25pt}'
			. '.slip-cong{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:10pt;color:#444;margin-top:2.5mm}'
			. '.slip-body{font-size:11.5pt;line-height:1.55}'
			. '.slip-field{margin-bottom:5mm;border-bottom:0.5pt solid #ccc;padding-bottom:2mm}'
			. '.slip-label{font-weight:bold;color:#333}'
			. '.slip-value{font-family:"DejaVu Sans",sans-serif;font-weight:bold;color:#111}'
			. '.slip-assignment{margin-top:6mm}'
			. '.slip-part{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:12pt;margin-top:2mm;line-height:1.35}'
			. '.slip-location{margin-top:5mm;font-size:10pt;line-height:1.4}'
			. '.slip-rooms{margin-top:1.5mm}'
			. '.slip-room-opt{font-family:"DejaVu Sans",sans-serif;display:inline-block;margin-right:4mm;color:#444}'
			. '.slip-room-active{font-weight:bold;color:#111}'
			. '.slip-footer{position:absolute;left:8mm;right:8mm;bottom:6mm;border-top:0.5pt solid #bbb;padding-top:3.5mm}'
			. '.slip-note{font-size:9pt;font-style:italic;color:#444;line-height:1.35}'
			. '.slip-code{font-size:8.5pt;font-weight:bold;color:#666;text-align:right;margin-top:2mm}';
	}

	/**
	 * Build self-contained, table-based PDF source markup.
	 *
	 * @param array{congregation:string,month:int,year:int,classroomCount?:int,weeks:list<array<string,mixed>>} $document Schedule.
	 * @return string Escaped HTML.
	 */
	private static function pdf_html( array $document ): string {
		$classroom_count = self::document_classroom_count( $document );
		$classrooms      = Schedule::active_classrooms( $classroom_count );
		$total_cols      = 2 + $classroom_count;
		$col_widths      = self::pdf_column_widths( $classroom_count );
		$body            = '';
		foreach ( $document['weeks'] as $index => $week ) {
			if ( 0 < $index ) {
				$body .= '<div class="page-break"></div>';
			}
			// Dompdf fixes column widths from the first row. The visible header
			// spans all columns, so a zero-height guide must precede it.
			$colgroup = '<col class="time-col" style="width:' . $col_widths['time'] . '"><col class="title-col" style="width:' . $col_widths['title'] . '">';
			$guide    = '<td width="' . $col_widths['time'] . '"></td><td width="' . $col_widths['title'] . '"></td>';
			foreach ( $classrooms as $classroom ) {
				$colgroup .= '<col class="name-col" style="width:' . $col_widths['room'] . '">';
				$guide    .= '<td width="' . $col_widths['room'] . '"></td>';
			}
			$body .= '<div class="week"><table class="schedule"><colgroup>' . $colgroup . '</colgroup>'
				. '<tr class="column-guide">' . $guide . '</tr>';
			$body .= self::pdf_header_row( $week, $document['congregation'], $classroom_count );
			if ( null !== $week['noMeetingLabel'] ) {
				$body .= '<tr class="spacer"><td colspan="' . $total_cols . '">&nbsp;</td></tr><tr class="no-meeting"><td colspan="' . $total_cols . '"><div class="no-meeting-title">NO MEETING</div><div class="no-meeting-label">'
					. self::html_escape( (string) $week['noMeetingLabel'] ) . '</div></td></tr></table></div>';
				continue;
			}

			$chairman    = self::chairman_name( $week, false );
			$groups      = self::part_groups( $week['parts'] );
			$start_times = self::start_times( $week['parts'] );
			$body       .= '<tr class="bible-reading"><td colspan="' . $total_cols . '">' . self::html_escape( (string) $week['bibleReading'] ) . '</td></tr>';
			foreach ( $groups['intro'] as $part ) {
				$body .= self::pdf_part_row( $part, $chairman, $start_times[ (string) $part['id'] ] ?? '', $classrooms, $col_widths );
			}
			$sections = array(
				'treasures' => array( "TREASURES FROM GOD'S WORD", self::COLOR_TREASURES ),
				'ministry'  => array( 'APPLY YOURSELF TO THE FIELD MINISTRY', self::COLOR_MINISTRY ),
				'living'    => array( 'LIVING AS CHRISTIANS', self::COLOR_LIVING ),
			);
			foreach ( $sections as $key => $definition ) {
				if ( array() === $groups[ $key ] ) {
					continue;
				}
				$body        .= '<tr class="section"><td colspan="' . $total_cols . '" style="color:#' . $definition[1] . '">' . self::html_escape( $definition[0] ) . '</td></tr>';
				$by_classroom = false;
				foreach ( $groups[ $key ] as $part ) {
					if ( ! $by_classroom && self::starts_classroom_rows( $part, $classroom_count ) ) {
						$by_classroom = true;
						$body        .= self::pdf_classroom_subheader_row( $classrooms, $col_widths );
					}
					$body .= self::pdf_part_row( $part, $chairman, $start_times[ (string) $part['id'] ] ?? '', $classrooms, $col_widths, $by_classroom );
				}
			}
			$body .= '</table><div class="workbook-note">Please refer to your Life and Ministry Meeting Workbook for the material relevant to your assignment</div></div>';
		}

		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>' . self::pdf_style( $classroom_count ) . '</style></head><body>' . $body . '</body></html>';
	}

	/**
	 * Return column width percentages for the fixed-layout PDF table.
	 *
	 * @param int $classroom_count Active classroom count (1..3).
	 * @return array{time:string,title:string,room:string,span:string}
	 */
	private static function pdf_column_widths( int $classroom_count ): array {
		if ( 2 === $classroom_count ) {
			return array(
				'time'  => '8%',
				'title' => '34%',
				'room'  => '29%',
				'span'  => '58%',
			);
		}
		if ( 3 === $classroom_count ) {
			return array(
				'time'  => '7.5%',
				'title' => '29.5%',
				'room'  => '21%',
				'span'  => '63%',
			);
		}
		return array(
			'time'  => '9.5%',
			'title' => '40.5%',
			'room'  => '50%',
			'span'  => '50%',
		);
	}

	/**
	 * Return the fixed-layout PDF stylesheet.
	 *
	 * @param int $classroom_count Active classroom count (1..3).
	 */
	private static function pdf_style( int $classroom_count = 1 ): string {
		$base = '@page{size:A4;margin:8mm}html{padding:0;color:#111}body{margin:0;padding:0;color:#111;font-family:Helvetica,Arial,"DejaVu Sans",sans-serif;font-size:10pt}.page-break{height:0;page-break-before:always}.week{position:relative;box-sizing:border-box;height:280mm;page-break-inside:avoid}.schedule{width:100%;border-collapse:collapse;table-layout:fixed}.time-col{width:9.5%}.title-col{width:40.5%}.name-col{width:50%}.column-guide td{height:0;padding:0;border:0;font-size:0;line-height:0}td{vertical-align:top}.header{page-break-inside:avoid}.header td{border:1pt solid #000;text-align:center;padding:6.5pt 8pt}.header div{line-height:1.2}.header .cong{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:11pt;text-transform:uppercase}.header .schedule-title{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:11pt;text-transform:uppercase;margin-top:2pt}.header .meeting-type{color:#' . self::COLOR_LIVING . ';font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-style:italic;font-size:12pt;margin-top:2pt}.header .date,.header .chairman{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:10pt;margin-top:2pt}.bible-reading td{text-align:center;font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:10pt;padding:8.5pt 3pt 4.5pt}.section{page-break-after:avoid}.section td{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:14pt;letter-spacing:.2pt;padding:11pt 0 3pt}.part{page-break-inside:avoid}.part td{padding:4.5pt 2pt;line-height:1.14}.part .time{width:9.5%;color:#555;font-size:9pt;white-space:nowrap}.part .title{width:40.5%;font-size:10pt}.part .name{width:50%;text-align:right;font-size:10pt}.part .paired-details{padding:4.5pt 2pt}.paired-layout{width:100%;border-collapse:collapse;table-layout:auto}.part .paired-layout td{padding:0;line-height:1.14}.part .paired-layout .title{width:auto;padding-right:2pt}.part .paired-layout .name{width:auto;font-size:9.5pt}.part .paired-layout .name-label{font-size:8.5pt}.part-duration{color:#666;font-size:9pt;white-space:nowrap}.name-label{font-style:italic;font-size:9pt;color:#333}.name-bold{font-family:"DejaVu Sans",sans-serif;font-weight:bold}.pending{color:#B8860B;font-style:italic;font-size:9pt}.song .title{font-style:italic}.workbook-note{position:absolute;right:0;bottom:0;left:0;text-align:center;font-size:8pt;font-style:italic;color:#555;border-top:.5pt solid #ddd;padding-top:10pt}.spacer td{height:36pt}.no-meeting td{text-align:center;border:1pt solid #' . self::COLOR_LIVING . ';padding:36pt 12pt}.no-meeting-title{color:#' . self::COLOR_LIVING . ';font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:18pt;letter-spacing:1pt}.no-meeting-label{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:13pt;margin-top:8pt}';
		if ( $classroom_count <= 1 ) {
			return $base;
		}
		$room_font = $classroom_count >= 3 ? '7.8pt' : '8.5pt';
		return $base
			. '.header .counselors{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:9pt;margin-top:2pt;color:#222}'
			. '.classroom-subheader td{font-family:"DejaVu Sans",sans-serif;font-weight:bold;font-size:7.8pt;color:#444;text-transform:uppercase;text-align:right;padding:1.5pt 3pt 3pt;border-bottom:.5pt solid #ccc}'
			. '.part .room-name{text-align:right;font-size:' . $room_font . ';padding:4.5pt 3pt;word-wrap:break-word;overflow-wrap:break-word}'
			. '.part .title{font-size:' . ( $classroom_count >= 3 ? '9pt' : '9.5pt' ) . '}';
	}

	/**
	 * Render the bordered week header shared by normal and no-meeting pages.
	 *
	 * @param array<string,mixed> $week            Meeting week.
	 * @param string              $congregation    Congregation name.
	 * @param int                 $classroom_count Active classroom count.
	 * @return string Escaped table row.
	 */
	private static function pdf_header_row( array $week, string $congregation, int $classroom_count = 1 ): string {
		$total_cols  = 2 + max( 1, $classroom_count );
		$month_label = self::schedule_month_label( $week );
		$out         = '<tr class="header"><td colspan="' . $total_cols . '"><div class="cong">' . self::html_escape( strtoupper( $congregation ) ) . '</div><div class="schedule-title">MIDWEEK MEETING SCHEDULE: '
			. self::html_escape( $month_label ) . '</div>' . self::html_draft_line( $week );
		if ( null === $week['noMeetingLabel'] ) {
			$out .= '<div class="meeting-type">Life and Ministry Meeting</div>';
		}
		$out .= '<div class="date">Date: ' . self::html_escape( self::display_week_date( $week ) ) . '</div>';
		if ( null === $week['noMeetingLabel'] ) {
			$chairman = self::chairman_name( $week, false );
			$out     .= '<div class="chairman">CHAIRMAN: ' . self::html_escape( '' !== $chairman ? $chairman : '________' ) . '</div>';
			if ( $classroom_count > 1 ) {
				$segments = self::counselor_header_segments( $week, $classroom_count, true );
				$out     .= '<div class="counselors">' . self::html_escape( implode( ' · ', $segments ) ) . '</div>';
			}
		}
		return $out . '</td></tr>';
	}

	/**
	 * Render the classroom column labels row for multi-classroom PDF sections.
	 *
	 * @param string[]                                                $classrooms Active classrooms.
	 * @param array{time:string,title:string,room:string,span:string} $col_widths Column widths.
	 */
	private static function pdf_classroom_subheader_row( array $classrooms, array $col_widths ): string {
		$cells = '<td width="' . $col_widths['time'] . '"></td><td width="' . $col_widths['title'] . '"></td>';
		foreach ( $classrooms as $classroom ) {
			$cells .= '<td width="' . $col_widths['room'] . '">' . self::html_escape( self::short_classroom_label( $classroom ) ) . '</td>';
		}
		return '<tr class="classroom-subheader">' . $cells . '</tr>';
	}

	/**
	 * Render one fixed-width PDF meeting row.
	 *
	 * @param array<string,mixed>                                          $part         Meeting part.
	 * @param string                                                       $chairman     Chairman display name.
	 * @param string                                                       $start_time   Row start time.
	 * @param string[]                                                     $classrooms   Active classrooms.
	 * @param array{time:string,title:string,room:string,span:string}|null $col_widths   Column widths.
	 * @param bool                                                         $by_classroom Whether the names stand in columns under the classroom headings.
	 * @return string Escaped table row.
	 */
	private static function pdf_part_row( array $part, string $chairman, string $start_time, array $classrooms = array( 'main' ), ?array $col_widths = null, bool $by_classroom = false ): string {
		$classroom_count = count( $classrooms );
		$col_widths    ??= self::pdf_column_widths( $classroom_count );
		$time            = 'prayer' === $part['partType'] ? 'Prayer' : $start_time;
		$title           = self::html_escape( (string) $part['title'] );
		$duration        = 'prayer' !== $part['partType'] && null !== $part['duration']
			? ' <span class="part-duration">(' . (int) $part['duration'] . '&nbsp;min.)</span>'
			: '';
		$class           = 'song' === $part['partType'] ? 'part song' : 'part';
		if ( $by_classroom ) {
			$is_student = Schedule::is_student_classroom_part( $part );
			$cells      = '';
			foreach ( $classrooms as $classroom ) {
				// A later part that is for everyone is given in the main hall.
				$cells .= '<td class="room-name" width="' . $col_widths['room'] . '">' . ( $is_student || 'main' === $classroom ? self::pdf_name_cell( $part, $chairman, $classroom, ! $is_student ) : '' ) . '</td>';
			}
			return '<tr class="' . $class . '"><td class="time" width="' . $col_widths['time'] . '">' . self::html_escape( $time )
				. '</td><td class="title" width="' . $col_widths['title'] . '">' . $title . $duration . '</td>' . $cells . '</tr>';
		}
		$name = self::pdf_name_cell( $part, $chairman );
		if ( 1 === $classroom_count && self::uses_paired_name_layout( $part ) ) {
			return '<tr class="' . $class . '"><td class="time" width="9.5%">' . self::html_escape( $time )
				. '</td><td class="paired-details" colspan="2" width="90.5%"><table class="paired-layout"><tr><td class="title">'
				. $title . $duration . '</td><td class="name">' . $name . '</td></tr></table></td></tr>';
		}
		$colspan = $classroom_count > 1 ? ' colspan="' . $classroom_count . '"' : '';
		return '<tr class="' . $class . '"><td class="time" width="' . $col_widths['time'] . '">' . self::html_escape( $time )
			. '</td><td class="title" width="' . $col_widths['title'] . '">' . $title . $duration
			. '</td><td class="name"' . $colspan . ' width="' . $col_widths['span'] . '">' . $name . '</td></tr>';
	}

	/**
	 * Render the PDF assignment cell using the Word export's blank-slot rules.
	 *
	 * @param array<string,mixed> $part          Meeting part.
	 * @param string              $chairman      Chairman display name.
	 * @param string              $classroom     Classroom identifier.
	 * @param bool                $include_label Whether to prefix student rows with a role label.
	 * @return string Escaped HTML fragments.
	 */
	private static function pdf_name_cell( array $part, string $chairman, string $classroom = 'main', bool $include_label = true ): string {
		$resolved = self::resolve_part_assignee( $part, $chairman, $classroom, false );
		if ( 'empty' === $resolved['kind'] ) {
			return '';
		}
		if ( 'pending' === $resolved['kind'] ) {
			return '<span class="pending">&mdash; Pending</span>';
		}
		$prefix = null !== $resolved['label'] && $include_label
			? '<span class="name-label">' . self::html_escape( $resolved['label'] ) . ': </span>'
			: '';
		$suffix = null !== $resolved['suffix']
			? ' <span class="name-label">' . self::html_escape( $resolved['suffix'] ) . '</span>'
			: '';
		return $prefix . '<span class="name-bold">' . self::html_escape( $resolved['name'] ) . '</span>' . $suffix;
	}

	/**
	 * Render a WordprocessingML S-140 document.
	 *
	 * @param array{congregation:string,month:int,year:int,classroomCount?:int,weeks:list<array<string,mixed>>} $document Schedule.
	 */
	private static function docx( array $document ): string {
		$classroom_count = self::document_classroom_count( $document );
		$body            = '';
		foreach ( $document['weeks'] as $index => $week ) {
			$body .= null !== $week['noMeetingLabel']
				? self::docx_no_meeting_table( $week, $document['congregation'], $classroom_count )
				: self::docx_week_table( $week, $document['congregation'], $classroom_count );
			if ( $index < count( $document['weeks'] ) - 1 ) {
				$body .= '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
			}
		}
		$body        .= '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="720" w:right="576" w:bottom="720" w:left="576" w:header="0" w:footer="0" w:gutter="0"/></w:sectPr>';
		$document_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '</w:body></w:document>';
		$styles       = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial"/><w:sz w:val="20"/><w:szCs w:val="20"/></w:rPr></w:rPrDefault><w:pPrDefault/></w:docDefaults><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style></w:styles>';

		return self::zip(
			array(
				'[Content_Types].xml'          => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>',
				'_rels/.rels'                  => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
				'word/document.xml'            => $document_xml,
				'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
				'word/styles.xml'              => $styles,
			)
		);
	}

	/**
	 * Return fixed DXA column widths for the Word schedule table.
	 *
	 * @param int $classroom_count Active classroom count (1..3).
	 * @return array{time:int,title:int,room:int,span:int,cols:list<int>}
	 */
	private static function docx_column_widths( int $classroom_count ): array {
		if ( 2 === $classroom_count ) {
			return array(
				'time'  => 650,
				'title' => 3438,
				'room'  => 3500,
				'span'  => 7000,
				'cols'  => array( 650, 3438, 3500, 3500 ),
			);
		}
		if ( 3 === $classroom_count ) {
			return array(
				'time'  => 600,
				'title' => 3000,
				'room'  => 2496,
				'span'  => 7488,
				'cols'  => array( 600, 3000, 2496, 2496, 2496 ),
			);
		}
		return array(
			'time'  => self::COL_TIME,
			'title' => self::COL_TITLE,
			'room'  => self::COL_NAME,
			'span'  => self::COL_NAME,
			'cols'  => array( self::COL_TIME, self::COL_TITLE, self::COL_NAME ),
		);
	}

	/**
	 * Render one normal week as a Word table.
	 *
	 * @param array<string,mixed> $week            Meeting week.
	 * @param string              $congregation    Congregation name.
	 * @param int                 $classroom_count Active classroom count.
	 * @return string WordprocessingML table.
	 */
	private static function docx_week_table( array $week, string $congregation, int $classroom_count = 1 ): string {
		$classrooms  = Schedule::active_classrooms( $classroom_count );
		$total_cols  = 2 + $classroom_count;
		$widths      = self::docx_column_widths( $classroom_count );
		$chairman    = self::chairman_name( $week, false );
		$rows        = self::docx_header_rows( $week, $congregation, $chairman, $classroom_count );
		$rows       .= self::docx_row( self::docx_cell( self::docx_paragraph( self::docx_run( (string) $week['bibleReading'], true ), 'center' ), self::TABLE_WIDTH, $total_cols, false, array( 160, 120, 80, 80 ) ) );
		$groups      = self::part_groups( $week['parts'] );
		$start_times = self::start_times( $week['parts'] );
		foreach ( $groups['intro'] as $part ) {
			$rows .= self::docx_part_row( $part, $chairman, $start_times[ (string) $part['id'] ] ?? '', $classrooms, $widths );
		}
		$sections = array(
			'treasures' => array( "TREASURES FROM GOD'S WORD", self::COLOR_TREASURES ),
			'ministry'  => array( 'APPLY YOURSELF TO THE FIELD MINISTRY', self::COLOR_MINISTRY ),
			'living'    => array( 'LIVING AS CHRISTIANS', self::COLOR_LIVING ),
		);
		foreach ( $sections as $key => $definition ) {
			if ( array() === $groups[ $key ] ) {
				continue;
			}
			$rows        .= self::docx_row( self::docx_cell( self::docx_paragraph( self::docx_run( $definition[0], true, false, 28, $definition[1] ) ), self::TABLE_WIDTH, $total_cols, false, array( 320, 160, 0, 0 ) ) );
			$by_classroom = false;
			foreach ( $groups[ $key ] as $part ) {
				if ( ! $by_classroom && self::starts_classroom_rows( $part, $classroom_count ) ) {
					$by_classroom = true;
					$rows        .= self::docx_classroom_header_row( $classrooms, $widths );
				}
				$rows .= self::docx_part_row( $part, $chairman, $start_times[ (string) $part['id'] ] ?? '', $classrooms, $widths, $by_classroom );
			}
		}
		$note  = self::docx_run( 'Please refer to your Life and Ministry Meeting Workbook for the material relevant to your assignment', false, true, 16, '666666' );
		$rows .= self::docx_row( self::docx_cell( self::docx_paragraph( $note, 'center' ), self::TABLE_WIDTH, $total_cols, false, array( 320, 80, 0, 0 ) ) );
		return self::docx_table( $rows, $widths['cols'] );
	}

	/**
	 * Render the classroom column labels row for multi-classroom Word sections.
	 *
	 * @param string[]                                                   $classrooms Active classrooms.
	 * @param array{time:int,title:int,room:int,span:int,cols:list<int>} $widths     DXA column widths.
	 * @return string WordprocessingML row.
	 */
	private static function docx_classroom_header_row( array $classrooms, array $widths ): string {
		$cells = self::docx_cell( self::docx_paragraph( '' ), $widths['time'], 1, false, array( 40, 60, 40, 20 ) )
			. self::docx_cell( self::docx_paragraph( '' ), $widths['title'], 1, false, array( 40, 60, 40, 80 ) );
		foreach ( $classrooms as $classroom ) {
			$cells .= self::docx_cell(
				self::docx_paragraph( self::docx_run( strtoupper( self::short_classroom_label( $classroom ) ), true, false, 16, '555555' ), 'right' ),
				$widths['room'],
				1,
				false,
				array( 40, 60, 40, 60 )
			);
		}
		return self::docx_row( $cells );
	}

	/**
	 * Render one no-meeting week as a Word table.
	 *
	 * @param array<string,mixed> $week            Meeting week.
	 * @param string              $congregation    Congregation name.
	 * @param int                 $classroom_count Active classroom count.
	 * @return string WordprocessingML table.
	 */
	private static function docx_no_meeting_table( array $week, string $congregation, int $classroom_count = 1 ): string {
		$total_cols = 2 + max( 1, $classroom_count );
		$widths     = self::docx_column_widths( $classroom_count );
		$rows       = self::docx_header_rows( $week, $congregation, null, $classroom_count );
		$rows      .= self::docx_row( self::docx_cell( self::docx_paragraph( '' ), self::TABLE_WIDTH, $total_cols, false, array( 240, 240, 0, 0 ) ) );
		$notice     = self::docx_paragraph( self::docx_run( 'NO MEETING', true, false, 36, self::COLOR_LIVING ), 'center', 0, 120 )
			. self::docx_paragraph( self::docx_run( (string) $week['noMeetingLabel'], true, false, 26 ), 'center' );
		$rows      .= self::docx_row( self::docx_cell( $notice, self::TABLE_WIDTH, $total_cols, true, array( 480, 480, 120, 120 ) ) );
		return self::docx_table( $rows, $widths['cols'] );
	}

	/**
	 * Render the bordered S-140 week header.
	 *
	 * @param array<string,mixed> $week            Meeting week.
	 * @param string              $congregation    Congregation name.
	 * @param string|null         $chairman        Chairman name, or null for no meeting.
	 * @param int                 $classroom_count Active classroom count.
	 * @return string WordprocessingML row.
	 */
	private static function docx_header_rows( array $week, string $congregation, ?string $chairman, int $classroom_count = 1 ): string {
		$total_cols  = 2 + max( 1, $classroom_count );
		$month_label = self::schedule_month_label( $week );
		$paragraphs  = self::docx_paragraph( self::docx_run( strtoupper( $congregation ), true, false, 22 ), 'center', 20, 20 )
			. self::docx_paragraph( self::docx_run( 'MIDWEEK MEETING SCHEDULE: ' . $month_label, true, false, 22 ), 'center', 0, 20 );
		if ( ! empty( $week['draft'] ) ) {
			$paragraphs .= self::docx_paragraph( self::docx_run( Exports::DRAFT_LINE, true, false, 20, self::COLOR_DRAFT ), 'center', 0, 20 );
		}
		if ( null !== $chairman ) {
			$paragraphs .= self::docx_paragraph( self::docx_run( 'Life and Ministry Meeting', true, true, 24, self::COLOR_LIVING ), 'center', 0, 20 );
		}
		$paragraphs .= self::docx_paragraph( self::docx_run( 'Date: ' . self::display_week_date( $week ), true ), 'center', 0, 20 );
		if ( null !== $chairman ) {
			$paragraphs .= self::docx_paragraph( self::docx_run( 'CHAIRMAN: ', true ) . self::docx_run( '' !== $chairman ? $chairman : '________', true ), 'center', 0, 20 );
			if ( $classroom_count > 1 ) {
				$segments    = self::counselor_header_segments( $week, $classroom_count, true );
				$paragraphs .= self::docx_paragraph( self::docx_run( implode( ' · ', $segments ), true, false, 18 ), 'center', 0, 20 );
			}
		}
		return self::docx_row( self::docx_cell( $paragraphs, self::TABLE_WIDTH, $total_cols, true, array( 120, 120, 120, 120 ) ) );
	}

	/**
	 * Render one Word schedule part row.
	 *
	 * @param array<string,mixed>                                             $part         Meeting part.
	 * @param string                                                          $chairman     Chairman display name.
	 * @param string                                                          $start_time   Row start time.
	 * @param string[]                                                        $classrooms   Active classrooms.
	 * @param array{time:int,title:int,room:int,span:int,cols:list<int>}|null $widths       DXA column widths.
	 * @param bool                                                            $by_classroom Whether the names stand in columns under the classroom headings.
	 * @return string WordprocessingML row.
	 */
	private static function docx_part_row( array $part, string $chairman, string $start_time, array $classrooms = array( 'main' ), ?array $widths = null, bool $by_classroom = false ): string {
		$classroom_count = count( $classrooms );
		$widths        ??= self::docx_column_widths( $classroom_count );
		$time            = 'prayer' === $part['partType'] ? 'Prayer' : $start_time;
		$title_size      = $classroom_count >= 3 ? 18 : 20;
		$title_runs      = 'prayer' === $part['partType'] ? '' : self::docx_run( (string) $part['title'], false, false, $title_size );
		if ( 'prayer' !== $part['partType'] && null !== $part['duration'] ) {
			$title_runs .= self::docx_run( ' (' . (int) $part['duration'] . "\u{00A0}min.)", false, false, $classroom_count >= 3 ? 16 : 18, '666666' );
		}
		$cells = self::docx_cell( self::docx_paragraph( self::docx_run( $time, false, false, 18 ) ), $widths['time'], 1, false, array( 100, 100, 40, 20 ) )
			. self::docx_cell( self::docx_paragraph( $title_runs ), $widths['title'], 1, false, array( 100, 100, 40, 80 ) );
		if ( $by_classroom ) {
			$is_student = Schedule::is_student_classroom_part( $part );
			foreach ( $classrooms as $classroom ) {
				// A later part that is for everyone is given in the main hall.
				$cells .= self::docx_cell(
					self::docx_paragraph( $is_student || 'main' === $classroom ? self::docx_name_runs( $part, $chairman, true, $classroom, ! $is_student, $classroom_count >= 3 ? 16 : 17 ) : '', 'right' ),
					$widths['room'],
					1,
					false,
					array( 100, 100, 40, 60 )
				);
			}
			return self::docx_row( $cells );
		}
		$cells .= self::docx_cell(
			self::docx_paragraph( self::docx_name_runs( $part, $chairman, self::uses_paired_name_layout( $part ) ), 'right' ),
			$widths['span'],
			$classroom_count,
			false,
			array( 100, 100, 40, 80 )
		);
		return self::docx_row( $cells );
	}

	/**
	 * Render formatted Word runs for a part's assignment column.
	 *
	 * @param array<string,mixed> $part          Meeting part.
	 * @param string              $chairman      Chairman display name.
	 * @param bool                $compact       Whether paired names use compact typography.
	 * @param string              $classroom     Classroom identifier.
	 * @param bool                $include_label Whether to prefix student rows with a role label.
	 * @param int|null            $override_size Optional explicit name font size in half-points.
	 * @return string WordprocessingML runs.
	 */
	private static function docx_name_runs( array $part, string $chairman, bool $compact = false, string $classroom = 'main', bool $include_label = true, ?int $override_size = null ): string {
		$resolved = self::resolve_part_assignee( $part, $chairman, $classroom, false );
		if ( 'empty' === $resolved['kind'] ) {
			return '';
		}
		if ( 'pending' === $resolved['kind'] ) {
			return self::docx_run( '— Pending', false, true, 18, 'B8860B' );
		}
		$name_size  = $override_size ?? ( $compact ? 19 : 20 );
		$label_size = null !== $override_size ? max( 14, $override_size - 2 ) : ( $compact ? 17 : 18 );
		$prefix     = null !== $resolved['label'] && $include_label
			? self::docx_run( $resolved['label'] . ': ', false, true, $label_size )
			: '';
		$suffix     = null !== $resolved['suffix']
			? self::docx_run( ' ' . $resolved['suffix'], false, true, $label_size )
			: '';
		return $prefix . self::docx_run( $resolved['name'], true, false, $name_size ) . $suffix;
	}

	/**
	 * Whether a row contains two names that should share unused title space.
	 *
	 * @param array<string,mixed> $part Meeting part.
	 */
	private static function uses_paired_name_layout( array $part ): bool {
		return true === (bool) ( $part['requiresAssistant'] ?? false )
			|| 'cbs' === (string) ( $part['partType'] ?? '' );
	}

	/**
	 * Split canonical parts into printable S-140 sections.
	 *
	 * @param list<array<string,mixed>> $parts Meeting parts.
	 * @return array<string,list<array<string,mixed>>> Section map.
	 */
	private static function part_groups( array $parts ): array {
		$groups = array(
			'intro'     => array(),
			'treasures' => array(),
			'ministry'  => array(),
			'living'    => array(),
		);
		foreach ( self::canonical_part_order( $parts ) as $part ) {
			if ( in_array( $part['partType'], array( 'chairman', 'counselor' ), true ) ) {
				continue;
			}
			if ( 'treasures' === $part['section'] && in_array( $part['partType'], array( 'song', 'prayer', 'openingComments' ), true ) ) {
				$groups['intro'][] = $part;
			} elseif ( isset( $groups[ $part['section'] ] ) ) {
				$groups[ $part['section'] ][] = $part;
			}
		}
		return $groups;
	}

	/**
	 * Apply the canonical display order shared by exports and mobile clients.
	 *
	 * Imported part numbers can place the transition song after numbered Living
	 * items. It is always the first Living row while every other relative order
	 * remains unchanged.
	 *
	 * @param array<int,array<string,mixed>> $parts Meeting parts.
	 * @return list<array<string,mixed>> Canonically ordered parts.
	 */
	public static function canonical_part_order( array $parts ): array {
		$middle_song_index = null;
		$first_living      = null;
		foreach ( $parts as $index => $part ) {
			if ( null === $first_living && 'living' === (string) ( $part['section'] ?? '' ) ) {
				$first_living = $index;
			}
			if ( null === $middle_song_index && self::is_middle_song_candidate( $part ) ) {
				$middle_song_index = $index;
			}
		}
		if ( null === $middle_song_index || null === $first_living || $middle_song_index === $first_living ) {
			return array_values( $parts );
		}
		$middle_song = $parts[ $middle_song_index ];
		array_splice( $parts, $middle_song_index, 1 );
		array_splice( $parts, $first_living, 0, array( $middle_song ) );
		return array_values( $parts );
	}

	/**
	 * Whether a part can be the opening song in Living as Christians.
	 *
	 * @param array<string,mixed> $part Meeting part.
	 */
	private static function is_middle_song_candidate( array $part ): bool {
		return 'living' === (string) ( $part['section'] ?? '' )
			&& 'song' === (string) ( $part['partType'] ?? '' )
			&& false === stripos( (string) ( $part['title'] ?? '' ), 'prayer' );
	}

	/**
	 * Return the assigned chairman display name.
	 *
	 * @param array<string,mixed> $week  Meeting week.
	 * @param bool                $blank Whether an empty slot shows underscores.
	 * @return string Display name.
	 */
	private static function chairman_name( array $week, bool $blank ): string {
		foreach ( $week['parts'] as $part ) {
			if ( 'chairman' === $part['partType'] ) {
				return self::assignment_name( $part, 'chairman', $blank );
			}
		}
		return $blank ? '________' : '';
	}

	/**
	 * Return the assigned Auxiliary Classroom Counselor display name for one room.
	 *
	 * @param array<string,mixed> $week      Meeting week.
	 * @param string              $classroom Classroom identifier (aux_1 or aux_2).
	 * @param bool                $blank     Whether an empty slot shows underscores.
	 */
	private static function counselor_name( array $week, string $classroom, bool $blank ): string {
		foreach ( $week['parts'] as $part ) {
			if ( in_array( $part['partType'], array( 'counselor', 'chairman' ), true ) ) {
				$name = self::assignment_name( $part, 'counselor', false, $classroom );
				if ( '' !== $name ) {
					return $name;
				}
			}
		}
		return $blank ? '________' : '';
	}

	/**
	 * Build uppercase counselor header segments for multi-classroom S-140 headers.
	 *
	 * @param array<string,mixed> $week            Meeting week.
	 * @param int                 $classroom_count Active classroom count.
	 * @param bool                $blank           Whether an empty slot shows underscores.
	 * @return list<string>
	 */
	private static function counselor_header_segments( array $week, int $classroom_count, bool $blank ): array {
		if ( 2 === $classroom_count ) {
			return array( 'AUXILIARY CLASSROOM COUNSELOR: ' . self::counselor_name( $week, 'aux_1', $blank ) );
		}
		if ( $classroom_count >= 3 ) {
			return array(
				'AUX. CLASSROOM 1 COUNSELOR: ' . self::counselor_name( $week, 'aux_1', $blank ),
				'AUX. CLASSROOM 2 COUNSELOR: ' . self::counselor_name( $week, 'aux_2', $blank ),
			);
		}
		return array();
	}

	/**
	 * Return a concise column header label for a classroom.
	 *
	 * @param string $classroom Classroom identifier.
	 */
	private static function short_classroom_label( string $classroom ): string {
		return match ( $classroom ) {
			'aux_1' => 'Aux. Class 1',
			'aux_2' => 'Aux. Class 2',
			default => 'Main Hall',
		};
	}

	/**
	 * Return the active classroom count stored on a normalized schedule document.
	 *
	 * @param array<string,mixed> $document Schedule document.
	 */
	private static function document_classroom_count( array $document ): int {
		return max( 1, min( 3, (int) ( $document['classroomCount'] ?? 1 ) ) );
	}

	/**
	 * Whether the classroom headings go above this part.
	 *
	 * They stand above the first student part of a section, not at its start: the
	 * parts before it are for everyone, and their names must not stand under the
	 * heading of an auxiliary classroom.
	 *
	 * @param array<string,mixed> $part            Meeting part.
	 * @param int                 $classroom_count Active classroom count.
	 */
	private static function starts_classroom_rows( array $part, int $classroom_count ): bool {
		return $classroom_count > 1 && Schedule::is_student_classroom_part( $part );
	}

	/**
	 * Resolve a meeting part's assignment display metadata for HTML, PDF, and DOCX rows.
	 *
	 * @param array<string,mixed> $part        Meeting part.
	 * @param string              $chairman    Chairman display name.
	 * @param string              $classroom   Classroom identifier.
	 * @param bool                $show_blanks Whether unassigned single-role, chairman, and empty CBS slots show placeholders.
	 * @return array{kind:'empty'|'pending'|'assignee',label:?string,name:string,suffix:?string} Resolved assignee metadata.
	 */
	private static function resolve_part_assignee( array $part, string $chairman, string $classroom, bool $show_blanks ): array {
		$empty = array(
			'kind'   => 'empty',
			'label'  => null,
			'name'   => '',
			'suffix' => null,
		);
		if ( $part['delegated'] ) {
			return array(
				'kind'   => 'pending',
				'label'  => null,
				'name'   => '',
				'suffix' => null,
			);
		}
		if ( 'serviceTalk' === ( $part['circuitVisitRole'] ?? null ) ) {
			$external = trim( (string) ( $part['externalSpeakerName'] ?? '' ) );
			return array(
				'kind'   => 'assignee',
				'label'  => 'Circuit overseer',
				'name'   => '' !== $external ? $external : 'NAME TBD',
				'suffix' => null,
			);
		}
		$single = static function ( ?string $label, string $name ) use ( $empty ): array {
			if ( '' === $name ) {
				return $empty;
			}
			return array(
				'kind'   => 'assignee',
				'label'  => $label,
				'name'   => $name,
				'suffix' => null,
			);
		};
		switch ( $part['partType'] ) {
			case 'prayer':
				return $single( null, self::assignment_name( $part, 'prayer', $show_blanks, $classroom ) );
			case 'song':
				return $empty;
			case 'livingVideo':
				// Whoever introduces the video; the chairman unless someone is assigned.
				$presenter = self::assignment_name( $part, 'speaker', false );
				return $single( null, '' !== $presenter ? $presenter : $chairman );
			case 'openingComments':
			case 'concludingComments':
			case 'chairmanTalk':
				$assigned_chairman = self::assignment_name( $part, 'chairman', false, $classroom );
				$resolved_chairman = '' !== $assigned_chairman ? $assigned_chairman : $chairman;
				if ( '' === $resolved_chairman && ! $show_blanks ) {
					return $empty;
				}
				return array(
					'kind'   => 'assignee',
					'label'  => null,
					'name'   => $resolved_chairman,
					'suffix' => null,
				);
			case 'bibleReading':
				return $single( 'Student', self::assignment_name( $part, 'student', $show_blanks, $classroom ) );
			case 'conversation':
			case 'followUp':
			case 'makingDisciples':
			case 'explainingBeliefs':
				if ( $part['requiresAssistant'] ) {
					return array(
						'kind'   => 'assignee',
						'label'  => 'Student & Assistant',
						'name'   => self::assignment_name( $part, 'student', true, $classroom ) . ' / ' . self::assignment_name( $part, 'assistant', true, $classroom ),
						'suffix' => null,
					);
				}
				return $single( 'Student', self::assignment_name( $part, 'student', $show_blanks, $classroom ) );
			case 'cbs':
				$conductor = self::assignment_name( $part, 'conductor', false, $classroom );
				$reader    = self::assignment_name( $part, 'reader', false, $classroom );
				if ( '' === $conductor && '' === $reader && ! $show_blanks ) {
					return $empty;
				}
				return array(
					'kind'   => 'assignee',
					'label'  => null,
					'name'   => ( '' !== $conductor ? $conductor : '________' ) . ' / ' . ( '' !== $reader ? $reader : '________' ),
					'suffix' => '' !== $reader ? '(Reader)' : null,
				);
			case 'talk':
				return $single( 'ministry' === $part['section'] ? 'Student' : null, self::assignment_name( $part, 'speaker', $show_blanks, $classroom ) );
			default:
				return $single( null, self::assignment_name( $part, 'speaker', $show_blanks, $classroom ) );
		}
	}

	/**
	 * Return one role's prefixed participant name.
	 *
	 * @param array<string,mixed> $part      Meeting part.
	 * @param string              $role      Assignment role.
	 * @param bool                $blank     Whether an empty slot shows underscores.
	 * @param string              $classroom Classroom identifier.
	 * @return string Display name.
	 */
	private static function assignment_name( array $part, string $role, bool $blank, string $classroom = 'main' ): string {
		$person = $part['assignmentsByClassroom'][ $classroom ][ $role ] ?? null;
		if ( ! is_array( $person ) && 'main' === $classroom ) {
			$person = $part['assignments'][ $role ] ?? null;
		}
		if ( ! is_array( $person ) ) {
			return $blank ? '________' : '';
		}
		$prefix = 'M' === strtoupper( (string) $person['gender'] ) ? 'Br. ' : 'Sis ';
		$name   = trim( (string) $person['firstName'] . ' ' . (string) $person['lastName'] );
		return '' !== $name ? $prefix . $name : ( $blank ? '________' : '' );
	}

	/**
	 * Compute local-style running start times in the same order as the export.
	 *
	 * @param list<array<string,mixed>> $parts Meeting parts.
	 * @return array<string,string> Part ID to H:MM map.
	 * @throws \RuntimeException When the configured start time is invalid.
	 */
	private static function start_times( array $parts ): array {
		$profile    = Congregation_Profile::values();
		$start_time = (string) $profile['midweekStartTime'];
		if ( 1 !== preg_match( '/\A([01]\d|2[0-3]):([0-5]\d)\z/', $start_time, $matches ) ) {
			throw new \RuntimeException( 'The configured midweek meeting start time is invalid.' );
		}
		$clock         = (int) $matches[1] * 60 + (int) $matches[2];
		$out           = array();
		$groups        = self::part_groups( $parts );
		$ordered_parts = array_merge( $groups['intro'], $groups['treasures'], $groups['ministry'], $groups['living'] );
		foreach ( $ordered_parts as $part ) {
			if ( is_string( $part['startTimeOverride'] ) && preg_match( '/\A([01]?\d|2[0-3]):([0-5]\d)\z/', $part['startTimeOverride'], $matches ) ) {
				$clock = (int) $matches[1] * 60 + (int) $matches[2];
			}
			$out[ (string) $part['id'] ] = sprintf( '%d:%02d', intdiv( $clock, 60 ) % 24, $clock % 60 );
			$clock                      += self::clock_advance( $part );
		}
		return $out;
	}

	/**
	 * Return the running-clock advance for one part.
	 *
	 * @param array<string,mixed> $part Meeting part.
	 * @return int Minutes to advance.
	 */
	private static function clock_advance( array $part ): int {
		if ( null !== $part['duration'] ) {
			$extra = 'bibleReading' === $part['partType']
				|| ( 'ministry' === $part['section'] && in_array( $part['partType'], array( 'conversation', 'followUp', 'makingDisciples', 'explainingBeliefs', 'talk' ), true ) ) ? 1 : 0;
			return (int) $part['duration'] + $extra;
		}
		if ( 'song' === $part['partType'] ) {
			return false !== stripos( (string) $part['title'], 'prayer' ) ? 5 : 4;
		}
		return 0;
	}

	/**
	 * Wrap Word rows in the fixed-width S-140 table.
	 *
	 * @param string $rows WordprocessingML rows.
	 * @param int[]  $cols Column widths in DXA.
	 * @return string WordprocessingML table.
	 */
	private static function docx_table( string $rows, array $cols = array( self::COL_TIME, self::COL_TITLE, self::COL_NAME ) ): string {
		$grid = '';
		foreach ( $cols as $width ) {
			$grid .= '<w:gridCol w:w="' . $width . '"/>';
		}
		return '<w:tbl><w:tblPr><w:tblW w:w="' . self::TABLE_WIDTH . '" w:type="dxa"/><w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid>' . $grid . '</w:tblGrid>' . $rows . '</w:tbl>';
	}

	/**
	 * Wrap Word cells in a row.
	 *
	 * @param string $cells WordprocessingML cells.
	 * @return string WordprocessingML row.
	 */
	private static function docx_row( string $cells ): string {
		return '<w:tr>' . $cells . '</w:tr>';
	}

	/**
	 * Build one fixed-width Word table cell.
	 *
	 * @param string                         $paragraphs WordprocessingML paragraphs.
	 * @param int                            $width      Width in DXA.
	 * @param int                            $span       Grid column span.
	 * @param bool                           $border     Whether to draw the outer border.
	 * @param array{0:int,1:int,2:int,3:int} $margin   Top, bottom, left, and right margins.
	 * @return string WordprocessingML cell.
	 */
	private static function docx_cell( string $paragraphs, int $width, int $span, bool $border, array $margin ): string {
		$borders   = $border
			? '<w:tcBorders><w:top w:val="single" w:sz="8" w:color="000000"/><w:left w:val="single" w:sz="8" w:color="000000"/><w:bottom w:val="single" w:sz="8" w:color="000000"/><w:right w:val="single" w:sz="8" w:color="000000"/></w:tcBorders>'
			: '<w:tcBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:bottom w:val="nil"/><w:right w:val="nil"/></w:tcBorders>';
		$grid_span = $span > 1 ? '<w:gridSpan w:val="' . $span . '"/>' : '';
		return '<w:tc><w:tcPr><w:tcW w:w="' . $width . '" w:type="dxa"/>' . $grid_span . $borders
			. '<w:tcMar><w:top w:w="' . $margin[0] . '" w:type="dxa"/><w:bottom w:w="' . $margin[1] . '" w:type="dxa"/><w:left w:w="' . $margin[2] . '" w:type="dxa"/><w:right w:w="' . $margin[3] . '" w:type="dxa"/></w:tcMar></w:tcPr>' . $paragraphs . '</w:tc>';
	}

	/**
	 * Build a formatted Word paragraph.
	 *
	 * @param string $runs      WordprocessingML runs.
	 * @param string $alignment Paragraph alignment.
	 * @param int    $before    Spacing before in DXA.
	 * @param int    $after     Spacing after in DXA.
	 * @return string WordprocessingML paragraph.
	 */
	private static function docx_paragraph( string $runs, string $alignment = 'left', int $before = 0, int $after = 0 ): string {
		$align = 'left' === $alignment ? '' : '<w:jc w:val="' . $alignment . '"/>';
		return '<w:p><w:pPr>' . $align . '<w:spacing w:before="' . $before . '" w:after="' . $after . '"/></w:pPr>' . $runs . '</w:p>';
	}

	/**
	 * Build one escaped Arial Word run.
	 *
	 * @param string $text   Run text.
	 * @param bool   $bold   Bold formatting.
	 * @param bool   $italic Italic formatting.
	 * @param int    $size   Font size in half-points.
	 * @param string $color  Six-digit RGB colour.
	 * @return string WordprocessingML run.
	 */
	private static function docx_run( string $text, bool $bold = false, bool $italic = false, int $size = 20, string $color = '000000' ): string {
		$format = '<w:rFonts w:ascii="Arial" w:hAnsi="Arial"/>' . ( $bold ? '<w:b/>' : '' ) . ( $italic ? '<w:i/>' : '' )
			. '<w:color w:val="' . $color . '"/><w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/>';
		return '<w:r><w:rPr>' . $format . '</w:rPr><w:t xml:space="preserve">' . self::xml_escape( $text ) . '</w:t></w:r>';
	}

	/**
	 * Build the bounded DOCX ZIP archive in memory.
	 *
	 * @param array<string,string> $files Archive entries.
	 * @return string ZIP bytes.
	 * @throws \RuntimeException When source bounds or compression fail.
	 */
	private static function zip( array $files ): string {
		if ( array_sum( array_map( 'strlen', $files ) ) > self::MAX_ARCHIVE_SOURCE_BYTES ) {
			throw new \RuntimeException( 'Meeting schedule archive source is too large.' );
		}
		$local    = '';
		$central  = '';
		$offset   = 0;
		$now      = getdate();
		$dos_time = ( ( $now['hours'] & 0x1f ) << 11 ) | ( ( $now['minutes'] & 0x3f ) << 5 ) | ( (int) ( $now['seconds'] / 2 ) & 0x1f );
		$dos_date = ( ( ( max( 1980, $now['year'] ) - 1980 ) & 0x7f ) << 9 ) | ( ( $now['mon'] & 0x0f ) << 5 ) | ( $now['mday'] & 0x1f );
		foreach ( $files as $name => $data ) {
			$compressed = gzdeflate( $data, 6 );
			if ( ! is_string( $compressed ) ) {
				throw new \RuntimeException( 'Meeting schedule archive compression failed.' );
			}
			$crc          = crc32( $data );
			$local_header = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 8, $dos_time, $dos_date, $crc, strlen( $compressed ), strlen( $data ), strlen( $name ), 0 );
			$local       .= $local_header . $name . $compressed;
			$central     .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, $dos_time, $dos_date, $crc, strlen( $compressed ), strlen( $data ), strlen( $name ), 0, 0, 0, 0, 0, $offset ) . $name;
			$offset      += strlen( $local_header ) + strlen( $name ) + strlen( $compressed );
		}
		return $local . $central . pack( 'VvvvvVVv', 0x06054b50, 0, 0, count( $files ), count( $files ), strlen( $central ), strlen( $local ), 0 );
	}

	/**
	 * Escape XML-compatible text for HTML.
	 *
	 * @param string $value Source text.
	 * @return string Escaped text.
	 */
	private static function html_escape( string $value ): string {
		return htmlspecialchars( self::xml_text( $value ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Escape XML-compatible text for WordprocessingML.
	 *
	 * @param string $value Source text.
	 * @return string Escaped text.
	 */
	private static function xml_escape( string $value ): string {
		return htmlspecialchars( self::xml_text( $value ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Remove code points forbidden by XML 1.0.
	 *
	 * @param string $value Source text.
	 * @return string XML-compatible text.
	 */
	private static function xml_text( string $value ): string {
		$clean = preg_replace( '/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value );
		return is_string( $clean ) ? $clean : '';
	}
}
