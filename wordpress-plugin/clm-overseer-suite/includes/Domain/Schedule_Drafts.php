<?php
/**
 * Schedules that stay a draft until they are published.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Support_Digest_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps names away from publishers until whoever plans a schedule publishes it.
 *
 * Four schedules have drafts of their own: the midweek meeting, the support
 * roster, the field service schedule and the public talks. Each is published
 * one month at a time. A week belongs to the month of its Monday; only the
 * first-week afternoon lead of the field service schedule belongs to the month
 * of its own date (Service_Schedule::owner_month()).
 *
 * The rules, decided on 27 December 2026:
 *
 * - In a month that is not published yet every name waits, whether it was
 *   chosen by hand or by auto-fill. Publishers see "Not published yet", nobody
 *   is told and nobody is reminded. Whoever plans a schedule sees the names,
 *   marked as a draft.
 * - Once a month is published, a name chosen by hand is seen at once and the
 *   person is told, as before. What auto-fill chooses still waits for Publish.
 * - A name that was published is never hidden again. There is no way back from
 *   published to draft, and nothing is published by itself.
 * - Whoever plans a schedule that still waits is reminded 14, 7, 3 and 1 days
 *   before its first date.
 *
 * Whether a name waits is kept with the name itself, not worked out from the
 * month: `is_draft` on `assignments`, `support_assignments`,
 * `service_schedule_assignments` and the 'week' rows of
 * `watchtower_conductors`, and `draft_roles` on `public_talks`, where one row
 * holds several names. 0 and '' mean seen by everyone, so what was there before
 * schema 1.0.89 stays seen. `schedule_publications` only says which months were
 * published, for deciding whether the next name chosen by hand waits.
 *
 * Scheduling itself (auto-fill, fairness, clashes, revisions, deleting or moving
 * a publisher) must count names that wait as it counts the others. Everything a
 * publisher sees, gets or is asked about must leave them out.
 *
 * @phpstan-type Pick array{key:string,month:string,date:string,held:bool,meeting:string,participantId:string,name:string,label:string,context:string,changedAt:string,tells?:list<string>,replaces?:string,replacesName?:string,replacesLabel?:string}
 * @phpstan-type Publication array{publishedAt:?string,remindedFor:?string,remindedStep:?int}
 * @phpstan-type Summary array{kind:string,month:string,published:bool,publishedAt:?string,waiting:int,people:int,firstDate:?string,daysLeft:?int,urgent:bool}
 */
final class Schedule_Drafts {
	public const MIDWEEK      = 'midweek';
	public const SUPPORT      = 'support';
	public const SERVICE      = 'service';
	public const PUBLIC_TALKS = 'publicTalks';

	/** The four schedules, and what an account needs to plan and publish each. */
	public const CAPABILITIES = array(
		self::MIDWEEK      => Capabilities::MANAGE_MEETING_PROGRAM,
		self::SUPPORT      => Capabilities::MANAGE_SUPPORT_ROSTER,
		self::SERVICE      => Capabilities::MANAGE_SERVICE_SCHEDULE,
		self::PUBLIC_TALKS => Capabilities::MANAGE_PUBLIC_TALKS,
	);

	/** Where the archived months of each schedule are kept; public talks have none. */
	private const ARCHIVE_SETTINGS = array(
		self::MIDWEEK => 'scheduleArchivedMonths',
		self::SUPPORT => 'supportArchivedMonths',
		self::SERVICE => 'serviceScheduleArchivedMonths',
	);

	/** Days before the first waiting date on which whoever plans it is reminded, the last one first. */
	private const REMINDER_STEPS = array( 1, 3, 7, 14 );

	/** From this many days before its first date a draft is shown as urgent, unless its month is archived. */
	private const URGENT_DAYS = 14;

	/** Reminders go out between these hours of the site's day; the first counts, the last does not. */
	private const REMINDER_HOURS = array( 8, 20 );

	/** Somebody still working on a draft is not reminded of it, unless its first date is tomorrow or today. */
	private const QUIET_AFTER_CHANGE = 20 * HOUR_IN_SECONDS;

	/** How far ahead drafts are looked for. */
	private const MONTHS_AHEAD = 24;

	/**
	 * The month that owns a week, by any date in it.
	 *
	 * @param string $date Date (Y-m-d).
	 * @return string YYYY-MM.
	 */
	public static function month_of( string $date ): string {
		$day = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );
		return $day->modify( sprintf( '-%d days', (int) $day->format( 'N' ) - 1 ) )->format( 'Y-m' );
	}

	/** The month of this week. The ones before it are over: nothing new waits in them. */
	public static function current_month(): string {
		return self::month_of( Input::today() );
	}

	/**
	 * Whether a name chosen now waits for Publish.
	 *
	 * Call it inside the lock of the write, which Publish takes too. For a name
	 * that replaces one that waits, keep the old one's mark instead: it goes on
	 * waiting, also in a published month.
	 *
	 * @param string $kind      One of the four schedules.
	 * @param string $month     Month that owns the date (YYYY-MM).
	 * @param bool   $auto_fill Whether auto-fill chooses it: that always waits.
	 * @throws \RuntimeException When the published months cannot be read safely.
	 */
	public static function waits( string $kind, string $month, bool $auto_fill = false ): bool {
		return $auto_fill || ! self::is_published( $kind, $month );
	}

	/**
	 * Whether a month of a schedule was published. A month that is over counts as published.
	 *
	 * @param string $kind  One of the four schedules.
	 * @param string $month Month (YYYY-MM).
	 * @throws \RuntimeException When the published months cannot be read safely.
	 */
	public static function is_published( string $kind, string $month ): bool {
		return $month < self::current_month() || null !== ( self::publications( $month, $month )[ self::kind( $kind ) ][ $month ]['publishedAt'] ?? null );
	}

	/**
	 * The months of each schedule in a range that are not published yet, so an
	 * empty place there can say "Not published yet" instead of "Not assigned".
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 * @return array<string,list<string>> By schedule: midweek, support, service and publicTalks.
	 * @throws \RuntimeException When the published months cannot be read safely.
	 */
	public static function unpublished_months( string $from, string $to ): array {
		$first     = max( self::current_month(), self::month_of( $from ) );
		$last      = substr( $to, 0, 7 );
		$published = self::publications( $first, $last );
		$out       = array();
		foreach ( array_keys( self::CAPABILITIES ) as $kind ) {
			$out[ $kind ] = array_values(
				array_filter(
					self::months_between( $first, $last ),
					static fn ( string $month ): bool => null === ( $published[ $kind ][ $month ]['publishedAt'] ?? null )
				)
			);
		}
		return $out;
	}

	/**
	 * The schedules the signed-in account plans, in the order they are shown.
	 *
	 * @return list<string>
	 */
	public static function manageable_kinds(): array {
		return array_values(
			array_filter(
				array_keys( self::CAPABILITIES ),
				static fn ( string $kind ): bool => true === Access::permission( self::CAPABILITIES[ $kind ] )
			)
		);
	}

	/**
	 * The months of some schedules in which names wait, soonest first.
	 *
	 * @param string[]    $kinds      Schedules to look at.
	 * @param string|null $from_month First month (YYYY-MM); this week's when left out.
	 * @param string|null $to_month   Last month (YYYY-MM); two years on when left out.
	 * @param bool        $all        Whether to give every month of the range, also one where nothing waits.
	 * @return list<Summary>
	 * @throws \RuntimeException When the drafts cannot be read safely.
	 */
	public static function overview( array $kinds, ?string $from_month = null, ?string $to_month = null, bool $all = false ): array {
		$from_month ??= self::current_month();
		$to_month   ??= self::shift_month( $from_month, self::MONTHS_AHEAD );
		if ( $to_month < $from_month || array() === $kinds ) {
			return array();
		}
		$publications = self::publications( $from_month, $to_month );
		$out          = array();
		foreach ( $kinds as $kind ) {
			$kind   = self::kind( $kind );
			$months = $all ? array_fill_keys( self::months_between( $from_month, $to_month ), array() ) : array();
			foreach ( self::picks( $kind, $from_month, $to_month ) as $pick ) {
				$months[ $pick['month'] ][] = $pick;
			}
			foreach ( $months as $month => $picks ) {
				$out[] = self::summary( $kind, (string) $month, $picks, $publications[ $kind ][ $month ] ?? null );
			}
		}
		usort( $out, static fn ( array $a, array $b ): int => array( $a['month'], array_search( $a['kind'], $kinds, true ) ) <=> array( $b['month'], array_search( $b['kind'], $kinds, true ) ) );
		return $out;
	}

	/**
	 * One month of one schedule, with every name that waits, for whoever is
	 * about to publish it.
	 *
	 * @param mixed $kind  One of the four schedules.
	 * @param mixed $month Month (YYYY-MM).
	 * @return array<string,mixed> A summary with `archived`, `stateToken`, `withoutApp`, `offlineFollowUp` and `picks`.
	 * @throws Domain_Error When the caller does not plan this schedule.
	 */
	public static function detail( mixed $kind, mixed $month ): array {
		$kind  = self::kind( $kind );
		$month = self::month( $month );
		Security::require_all_active_groups( self::CAPABILITIES[ $kind ] );
		$picks    = self::picks( $kind, $month, $month );
		$problems = self::problems( $picks );
		$told     = self::people( $picks );
		$no_app   = array_diff_key( $told, self::with_app( array_map( 'strval', array_keys( $told ) ) ) );
		return self::summary( $kind, $month, $picks, self::publications( $month, $month )[ $kind ][ $month ] ?? null ) + array(
			'archived'        => self::is_archived( $kind, $month ),
			'stateToken'      => self::state_token( $kind, $month, $picks ),
			'withoutApp'      => count( $no_app ),
			'offlineFollowUp' => self::offline_follow_up( $picks, $no_app ),
			'picks'           => array_map(
				static fn ( array $pick ): array => array(
					'date'          => $pick['date'],
					'held'          => $pick['held'],
					'participantId' => '' === $pick['participantId'] ? null : $pick['participantId'],
					'name'          => $pick['name'],
					'label'         => $pick['label'],
					// Whoever is replaced has no line of their own to mark.
					'context'       => $pick['context'] . ( isset( $pick['replaces'], $no_app[ $pick['replaces'] ] ) ? ' (no app)' : '' ),
					'problem'       => $problems[ $pick['key'] ] ?? null,
					'noApp'         => in_array( $pick['participantId'], self::told_of( $pick ), true ) && isset( $no_app[ $pick['participantId'] ] ),
				),
				$picks
			),
		);
	}

	/**
	 * Publish one month of one schedule: everyone sees its names from now on,
	 * and each person is told of each coming part, as when it is chosen by hand.
	 *
	 * Under the locks every write of the four schedules takes, so what goes out
	 * is what the caller was shown. Otherwise nothing is published.
	 *
	 * @param array<string,mixed> $input kind, month and expectedToken (detail()'s stateToken).
	 * @return array<string,mixed> detail() afterwards, with `told`, how many people get a notice, and `withoutApp` and `offlineFollowUp` as they were before.
	 * @throws Domain_Error When the caller does not plan this schedule, the draft changed or nothing waits.
	 */
	public static function publish( array $input ): array {
		Input::assert_exact_keys( $input, array( 'kind', 'month', 'expectedToken' ), 'Publish' );
		$kind       = self::kind( $input['kind'] ?? null );
		$month      = self::month( $input['month'] ?? null );
		$expected   = Input::text( $input['expectedToken'] ?? '', 64, 'expectedToken', true );
		$capability = self::CAPABILITIES[ $kind ];
		Security::require_all_active_groups( $capability );
		$published = Access::with_provisioning_lock(
			static function () use ( $kind, $month, $expected, $capability ): array {
				Security::require_fresh_cap( $capability );
				Security::require_all_active_groups( $capability );
				return Support_Digest_Lock::with(
					static function () use ( $kind, $month, $expected ): array {
						Support_Digests::reset_operational_week_cache();
						return Db::transaction( static fn (): array => self::publish_in_transaction( $kind, $month, $expected ) );
					}
				);
			}
		);
		return array_merge(
			self::detail( $kind, $month ),
			array(
				'withoutApp'      => $published['withoutApp'],
				'told'            => $published['told'],
				'offlineFollowUp' => $published['offlineFollowUp'],
			)
		);
	}

	/**
	 * Publish under the locks of publish().
	 *
	 * @param string $kind     One of the four schedules.
	 * @param string $month    Month (YYYY-MM).
	 * @param string $expected State token of the draft the caller was shown.
	 * @return array{told:int,withoutApp:int,offlineFollowUp:list<array{date:string,participantId:string,name:string,label:string,context:string}>}
	 * @throws Domain_Error When the draft changed, nothing waits or the month is archived.
	 */
	private static function publish_in_transaction( string $kind, string $month, string $expected ): array {
		global $wpdb;
		if ( self::is_archived( $kind, $month ) ) {
			throw new Domain_Error( 'This month is archived. Restore it before publishing.', 409, 'month_archived' );
		}
		$picks = self::picks( $kind, $month, $month );
		if ( array() === $picks ) {
			throw new Domain_Error( 'No names are waiting in this month. Somebody may have published it already.', 409, 'nothing_to_publish' );
		}
		if ( ! hash_equals( self::state_token( $kind, $month, $picks ), $expected ) ) {
			throw new Domain_Error( 'The draft changed after you opened it. Look at it again before you publish.', 409, 'draft_changed' );
		}
		$people            = self::people( $picks );
		$no_app            = array_diff_key( $people, self::with_app( array_map( 'strval', array_keys( $people ) ) ) );
		$offline_follow_up = self::offline_follow_up( $picks, $no_app );
		$events            = match ( $kind ) {
			self::MIDWEEK => Schedule::publish_drafts( $month ),
			self::SUPPORT => Support_Roster::publish_drafts( $month ),
			self::SERVICE => Service_Schedule::publish_drafts( $month ),
			default       => Public_Talks::publish_drafts( $month ),
		};
		// The first publication keeps its day; a later one only sends what waited since.
		$now = Input::now();
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (kind,month,published_at,published_by,reminded_for,reminded_step,created_at,updated_at) VALUES (%s,%s,%s,%d,NULL,NULL,%s,%s)
					 ON DUPLICATE KEY UPDATE published_at=COALESCE(published_at,VALUES(published_at)),published_by=COALESCE(published_by,VALUES(published_by)),reminded_for=NULL,reminded_step=NULL,updated_at=VALUES(updated_at)',
					Tables::name( 'schedule_publications' ),
					$kind,
					$month,
					$now,
					get_current_user_id(),
					$now,
					$now
				)
			)
		);
		Security::require_audit( 'schedule_draft.publish', 'schedule_draft', $kind . ':' . $month, null, 'success', array( 'count' => count( $picks ) ) );
		// First the reminders that it is not published go, then everyone is told.
		Db::after_commit( static fn() => Notifications::retire_schedule_draft( $kind, $month ) );
		Notifications::queue_assignment_events( $events );
		$today = Input::today();
		$told  = array();
		foreach ( $events as $event ) {
			if ( null === ( $event['occurrenceDate'] ?? null ) || $event['occurrenceDate'] >= $today ) {
				$told[ (string) $event['recipientId'] ] = true;
			}
		}
		return array(
			'told'            => count( self::with_app( array_keys( $told ) ) ),
			'withoutApp'      => count( $no_app ),
			'offlineFollowUp' => $offline_follow_up,
		);
	}

	/**
	 * What to tell those who get no notice because they have no phone or web app
	 * connected: for each name that waits, whoever Publish would tell of it. A
	 * conductor who is replaced has a line of his own, which says so.
	 *
	 * @param array              $picks  The names that wait.
	 * @param array<string,true> $no_app Publishers without a connected app.
	 * @phpstan-param list<Pick> $picks
	 * @return list<array{date:string,participantId:string,name:string,label:string,context:string}>
	 */
	private static function offline_follow_up( array $picks, array $no_app ): array {
		$out = array();
		foreach ( $picks as $pick ) {
			foreach ( self::told_of( $pick ) as $id ) {
				if ( ! isset( $no_app[ $id ] ) ) {
					continue;
				}
				$replaced = ( $pick['replaces'] ?? '' ) === $id;
				$out[]    = array(
					'date'          => $pick['date'],
					'participantId' => $id,
					'name'          => $replaced ? ( $pick['replacesName'] ?? '' ) : $pick['name'],
					'label'         => $replaced ? ( $pick['replacesLabel'] ?? $pick['label'] ) : $pick['label'],
					'context'       => $replaced ? 'no longer assigned' : $pick['context'],
				);
			}
		}
		return $out;
	}

	/**
	 * Whom Publish tells of this name: nobody for a meeting that is not held or a
	 * date that is over, nor of a visiting speaker or a cart group. `tells` says
	 * it for a name that takes the place of one everybody sees.
	 *
	 * @param array $pick A name that waits.
	 * @phpstan-param Pick $pick
	 * @return list<string> Publisher identifiers.
	 */
	private static function told_of( array $pick ): array {
		if ( ! $pick['held'] || $pick['date'] < Input::today() ) {
			return array();
		}
		return $pick['tells'] ?? ( '' === $pick['participantId'] ? array() : array( $pick['participantId'] ) );
	}

	/**
	 * Everybody Publish tells of these names, each once.
	 *
	 * @param array $picks The names that wait.
	 * @phpstan-param list<Pick> $picks
	 * @return array<string,true> By publisher identifier.
	 */
	private static function people( array $picks ): array {
		return array_fill_keys( array_merge( array(), ...array_map( array( self::class, 'told_of' ), $picks ) ), true );
	}

	/**
	 * Which of some publishers have a connected phone or web app. The others get
	 * no notice, so whoever publishes has to tell them.
	 *
	 * @param array $participant_ids Publishers.
	 * @phpstan-param array<array-key,string> $participant_ids
	 * @return array<string,true>
	 * @throws \RuntimeException When it cannot be read safely.
	 */
	private static function with_app( array $participant_ids ): array {
		$connected = array();
		foreach ( array_chunk( array_values( $participant_ids ), 500 ) as $chunk ) {
			Db::clear_error();
			$connected += Schedule::connected_participant_map( array_map( static fn ( string $id ): array => array( 'participant_id' => $id ), $chunk ) );
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The connected phones could not be read.' );
			}
		}
		return $connected;
	}

	/**
	 * Remind whoever plans a schedule that names still wait in it: once 14, 7, 3
	 * and 1 days before the first coming date that has one. Not of an archived
	 * month, which nobody can publish. Runs every hour and publishes nothing.
	 *
	 * @throws \Throwable When one of the schedules could not be read or marked; the others were reminded of.
	 */
	public static function send_due_reminders(): void {
		$now  = current_datetime();
		$hour = (int) $now->format( 'G' );
		if ( $hour < self::REMINDER_HOURS[0] || $hour >= self::REMINDER_HOURS[1] ) {
			return;
		}
		$from  = self::current_month();
		$last  = ( new \DateTimeImmutable( Input::today(), new \DateTimeZone( 'UTC' ) ) )->modify( '+' . self::URGENT_DAYS . ' days' )->format( 'Y-m-d' );
		$to    = substr( $last, 0, 7 );
		$error = null;
		foreach ( self::CAPABILITIES as $kind => $capability ) {
			try {
				$stored = self::publications( $from, $to )[ $kind ];
				$months = array();
				foreach ( self::picks( $kind, $from, $to ) as $pick ) {
					$months[ $pick['month'] ][] = $pick;
				}
				foreach ( $months as $month => $picks ) {
					self::remind( $kind, $capability, (string) $month, $picks, $stored[ $month ] ?? null );
				}
			} catch ( \Throwable $failed ) {
				// One schedule that cannot be read keeps no other from being reminded of.
				$error = $failed;
			}
		}
		if ( null !== $error ) {
			throw $error;
		}
	}

	/**
	 * Remind the people who plan one month, when it is time and they were not yet.
	 *
	 * @param string           $kind       One of the four schedules.
	 * @param string           $capability What planning it takes.
	 * @param string           $month      Month (YYYY-MM).
	 * @param array            $picks      The names that wait in it.
	 * @param Publication|null $stored     What is known of the month.
	 * @phpstan-param list<Pick> $picks
	 */
	private static function remind( string $kind, string $capability, string $month, array $picks, ?array $stored ): void {
		global $wpdb;
		$summary = self::summary( $kind, $month, $picks, $stored );
		$date    = $summary['firstDate'];
		$days    = $summary['daysLeft'];
		if ( null === $date || null === $days || self::is_archived( $kind, $month ) ) {
			return;
		}
		$due = array_values( array_filter( self::REMINDER_STEPS, static fn ( int $step ): bool => $days <= $step ) );
		if ( array() === $due ) {
			return;
		}
		$step = $due[0];
		if ( null !== $stored && $date === $stored['remindedFor'] && null !== $stored['remindedStep'] && $stored['remindedStep'] <= $step ) {
			return;
		}
		$changed = (string) max( array_column( $picks, 'changedAt' ) );
		$changed = '' === $changed ? false : strtotime( $changed . ' UTC' );
		if ( $days > 1 && false !== $changed && current_datetime()->getTimestamp() - $changed < self::QUIET_AFTER_CHANGE ) {
			return;
		}
		$recipients = Request_Notices::who_can( $capability );
		if ( array() === $recipients ) {
			return;
		}
		// Marked before it is sent: a reminder too few is better than one every hour.
		$now = Input::now();
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (kind,month,published_at,published_by,reminded_for,reminded_step,created_at,updated_at) VALUES (%s,%s,NULL,NULL,%s,%d,%s,%s)
					 ON DUPLICATE KEY UPDATE reminded_for=VALUES(reminded_for),reminded_step=VALUES(reminded_step),updated_at=VALUES(updated_at)',
					Tables::name( 'schedule_publications' ),
					$kind,
					$month,
					$date,
					$step,
					$now,
					$now
				)
			)
		);
		Db::after_commit(
			static function () use ( $kind, $month, $summary, $date, $recipients ): void {
				Notifications::record_schedule_draft_reminder( $kind, $month, $summary['waiting'], $date, $recipients );
			}
		);
	}

	/**
	 * Schema 1.0.89: every month from this one on that already has names counts
	 * as published, so nothing that people see now disappears. For the upgrade.
	 *
	 * On the first upgrade no name waits. After a return to an older version the
	 * same step runs again: a month in which a name waits then stays as it is,
	 * because only a person publishes.
	 *
	 * @throws \RuntimeException When the schedules cannot be read or the months not saved.
	 */
	public static function publish_existing_months(): void {
		global $wpdb;
		$current = self::current_month();
		$read    = static function ( string $sql, string ...$tables ) use ( $wpdb ): array {
			Db::clear_error();
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed statements below; only table names are values.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$tables ), ARRAY_A );
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'The months that already have names could not be read safely.' );
			}
			return $rows;
		};
		$months  = array(
			self::MIDWEEK      => array(),
			self::SUPPORT      => array(),
			self::SERVICE      => array(),
			self::PUBLIC_TALKS => array(),
		);
		$weeks   = array(
			self::MIDWEEK => $read(
				'SELECT DISTINCT w.week_date,w.month,w.year,a.is_draft AS waits FROM %i w INNER JOIN %i p ON p.meeting_week_id = w.id INNER JOIN %i a ON a.meeting_part_id = p.id',
				Tables::name( 'meeting_weeks' ),
				Tables::name( 'meeting_parts' ),
				Tables::name( 'assignments' )
			),
			self::SUPPORT => $read(
				'SELECT DISTINCT w.week_date,w.month,w.year,a.is_draft AS waits FROM %i w INNER JOIN %i a ON a.meeting_week_id = w.id',
				Tables::name( 'meeting_weeks' ),
				Tables::name( 'support_assignments' )
			),
		);
		// Whether a name waits in each month: one is enough.
		$found = static function ( string $kind, string $month, array $row ) use ( &$months ): void {
			$months[ $kind ][ $month ] = ! empty( $row['waits'] ) || ( $months[ $kind ][ $month ] ?? false );
		};
		foreach ( $weeks as $kind => $rows ) {
			foreach ( $rows as $row ) {
				$period = Schedule_Period::for_week( $row );
				if ( null !== $period ) {
					$found( $kind, $period['key'], $row );
				}
			}
		}
		foreach ( $read( 'SELECT DISTINCT kind,assignment_date,is_draft AS waits FROM %i', Tables::name( 'service_schedule_assignments' ) ) as $row ) {
			$found( self::SERVICE, Service_Schedule::owner_month( (string) $row['kind'], (string) $row['assignment_date'] ), $row );
		}
		foreach ( $read( "SELECT DISTINCT date,draft_roles <> '' AS waits FROM %i", Tables::name( 'public_talks' ) ) as $row ) {
			$found( self::PUBLIC_TALKS, self::month_of( (string) $row['date'] ), $row );
		}
		foreach ( $read( "SELECT DISTINCT starts_on,is_draft AS waits FROM %i WHERE kind = 'week'", Tables::name( 'watchtower_conductors' ) ) as $row ) {
			$found( self::PUBLIC_TALKS, self::month_of( (string) $row['starts_on'] ), $row );
		}
		$now = Input::now();
		foreach ( $months as $kind => $with_names ) {
			foreach ( $with_names as $month => $waits ) {
				if ( $waits || (string) $month < $current ) {
					continue;
				}
				Db::assert_write(
					$wpdb->query(
						$wpdb->prepare(
							'INSERT INTO %i (kind,month,published_at,published_by,reminded_for,reminded_step,created_at,updated_at) VALUES (%s,%s,%s,NULL,NULL,NULL,%s,%s)
							 ON DUPLICATE KEY UPDATE published_at=COALESCE(published_at,VALUES(published_at)),updated_at=VALUES(updated_at)',
							Tables::name( 'schedule_publications' ),
							$kind,
							(string) $month,
							$now,
							$now,
							$now
						)
					)
				);
			}
		}
	}

	/**
	 * The names of one schedule that wait, soonest first. Each schedule reads its own.
	 *
	 * @param string $kind       One of the four schedules.
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return list<Pick>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function picks( string $kind, string $from_month, string $to_month ): array {
		$picks = match ( $kind ) {
			self::MIDWEEK      => Schedule::draft_picks( $from_month, $to_month ),
			self::SUPPORT      => Support_Roster::draft_picks( $from_month, $to_month ),
			self::SERVICE      => Service_Schedule::draft_picks( $from_month, $to_month ),
			self::PUBLIC_TALKS => Public_Talks::draft_picks( $from_month, $to_month ),
			default            => array(),
		};
		usort( $picks, static fn ( array $a, array $b ): int => array( $a['date'], $a['key'] ) <=> array( $b['date'], $b['key'] ) );
		return $picks;
	}

	/**
	 * What the screens say about one month.
	 *
	 * `people` is whom Publish tells, as told_of() says: each publisher once.
	 * Those without the app, detail()'s `withoutApp`, get no notice.
	 *
	 * @param string           $kind   One of the four schedules.
	 * @param string           $month  Month (YYYY-MM).
	 * @param array            $picks  The names that wait in it.
	 * @param Publication|null $stored What is known of the month.
	 * @phpstan-param list<Pick> $picks
	 * @return Summary
	 */
	private static function summary( string $kind, string $month, array $picks, ?array $stored ): array {
		$today = Input::today();
		$dates = array();
		foreach ( $picks as $pick ) {
			if ( $pick['held'] && $pick['date'] >= $today ) {
				$dates[] = $pick['date'];
			}
		}
		$first = array() === $dates ? null : min( $dates );
		$days  = null === $first ? null : (int) ( new \DateTimeImmutable( $today, new \DateTimeZone( 'UTC' ) ) )->diff( new \DateTimeImmutable( $first, new \DateTimeZone( 'UTC' ) ) )->days;
		return array(
			'kind'        => $kind,
			'month'       => $month,
			'published'   => $month < self::current_month() || null !== ( $stored['publishedAt'] ?? null ),
			'publishedAt' => $stored['publishedAt'] ?? null,
			'waiting'     => count( $picks ),
			'people'      => count( self::people( $picks ) ),
			'firstDate'   => $first,
			'daysLeft'    => $days,
			'urgent'      => null !== $days && $days <= self::URGENT_DAYS && ! self::is_archived( $kind, $month ),
		);
	}

	/**
	 * Names that would go out to somebody who can no longer do the part: `left`
	 * the congregation or `away` that day. They can be published all the same.
	 *
	 * @param array $picks The names that wait.
	 * @phpstan-param list<Pick> $picks
	 * @return array<string,string> `left` or `away` by a pick's key.
	 * @throws \RuntimeException When the publishers cannot be read safely.
	 */
	private static function problems( array $picks ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_column( $picks, 'participantId' ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$people = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
				$wpdb->prepare(
					'SELECT id,group_id,active,join_date,leave_date,away_periods,private_payload_encrypted FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only placeholders are joined.
					Tables::name( 'participants' ),
					...$chunk
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'The people in the draft could not be read safely.' );
			}
			foreach ( $rows as $row ) {
				$people[ (string) $row['id'] ] = Participants::rules_row( $row );
			}
		}
		$out = array();
		foreach ( $picks as $pick ) {
			if ( '' === $pick['participantId'] ) {
				continue;
			}
			$person = $people[ $pick['participantId'] ] ?? null;
			if ( null === $person || empty( $person['active'] ) || ( ! empty( $person['leave_date'] ) && $pick['date'] > (string) $person['leave_date'] ) ) {
				$out[ $pick['key'] ] = 'left';
			} elseif ( '' === $pick['meeting'] ? Service_Schedule::is_away_on_date( $person, $pick['date'] ) : ! Schedule::available_on_date_for_rules( $person, $pick['date'], $pick['meeting'] ) ) {
				$out[ $pick['key'] ] = 'away';
			}
		}
		return $out;
	}

	/**
	 * A value that changes whenever Publish would send something else.
	 *
	 * @param string $kind  One of the four schedules.
	 * @param string $month Month (YYYY-MM).
	 * @param array  $picks The names that wait in it.
	 * @phpstan-param list<Pick> $picks
	 */
	private static function state_token( string $kind, string $month, array $picks ): string {
		$lines = array_map( static fn ( array $pick ): array => array( $pick['key'], $pick['date'], $pick['held'], $pick['participantId'], $pick['name'], $pick['label'], $pick['context'] ), $picks );
		return hash( 'sha256', (string) wp_json_encode( array( $kind, $month, $lines ), JSON_THROW_ON_ERROR ) );
	}

	/**
	 * What is known of the months in a range: when each was published and which reminder went out last.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return array<string,array<string,Publication>> By schedule and month; one that was never published or reminded of is left out.
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function publications( string $from_month, string $to_month ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT kind,month,published_at,reminded_for,reminded_step FROM %i WHERE month BETWEEN %s AND %s',
				Tables::name( 'schedule_publications' ),
				$from_month,
				$to_month
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The published schedule months could not be read safely.' );
		}
		$out = array_fill_keys( array_keys( self::CAPABILITIES ), array() );
		foreach ( $rows as $row ) {
			$out[ (string) ( $row['kind'] ?? '' ) ][ (string) ( $row['month'] ?? '' ) ] = array(
				'publishedAt'  => empty( $row['published_at'] ) ? null : (string) $row['published_at'],
				'remindedFor'  => empty( $row['reminded_for'] ) ? null : (string) $row['reminded_for'],
				'remindedStep' => isset( $row['reminded_step'] ) ? (int) $row['reminded_step'] : null,
			);
		}
		return $out;
	}

	/**
	 * Whether a month was put in the archive, where nothing is changed.
	 *
	 * @param string $kind  One of the four schedules.
	 * @param string $month Month (YYYY-MM).
	 */
	private static function is_archived( string $kind, string $month ): bool {
		$setting = self::ARCHIVE_SETTINGS[ $kind ] ?? null;
		return null !== $setting && in_array( $month, Settings::archived_months( $setting ), true );
	}

	/**
	 * Every month of a range.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return list<string> None when the range is empty; at most 60.
	 */
	private static function months_between( string $from_month, string $to_month ): array {
		$out   = array();
		$month = $from_month;
		for ( $left = 60; $left > 0 && $month <= $to_month; --$left ) {
			$out[] = $month;
			$month = self::shift_month( $month, 1 );
		}
		return $out;
	}

	/**
	 * A month some months on.
	 *
	 * @param string $month  Month (YYYY-MM).
	 * @param int    $months How many months on.
	 */
	private static function shift_month( string $month, int $months ): string {
		return ( new \DateTimeImmutable( $month . '-01', new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d months', $months ) )->format( 'Y-m' );
	}

	/**
	 * Check a schedule's name.
	 *
	 * @param mixed $value Candidate.
	 * @throws Domain_Error When it is none of the four.
	 */
	private static function kind( mixed $value ): string {
		return Input::enum( $value, array_keys( self::CAPABILITIES ), 'kind' );
	}

	/**
	 * Check a month.
	 *
	 * @param mixed $value Candidate (YYYY-MM).
	 * @throws Domain_Error When it is no month.
	 */
	private static function month( mixed $value ): string {
		return substr( (string) Input::date( is_string( $value ) ? $value . '-01' : '', 'month' ), 0, 7 );
	}
}
