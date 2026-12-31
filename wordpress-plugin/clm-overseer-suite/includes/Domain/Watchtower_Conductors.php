<?php
/**
 * Who conducts the Watchtower study.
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
 * One regular conductor, chosen in Settings, conducts every weekend by himself.
 * Another brother is chosen only for a week when somebody else conducts.
 *
 * The conductor is never also the chairman or the Watchtower reader that day.
 * Choosing one man for both is refused. Where it would come about by itself
 * (the regular conductor is already chairman, is away, leaves or is no longer
 * an elder), nothing else is stopped from being saved: that weekend has no
 * conductor and says "Conductor needed" to whoever manages the talks.
 *
 * Without a regular conductor there are no conductors anywhere. They are kept
 * apart from the public talks (table watchtower_conductors): a weekend has one
 * whether or not a talk is planned, and an app that does not know about him
 * cannot erase him when it saves a talk.
 *
 * The regular conductor is never a draft. A brother chosen for one week may wait
 * to be published (Schedule_Drafts): until then everyone but those who plan sees
 * the regular conductor, and that is what `$with_drafts = false` gives.
 *
 * @phpstan-import-type Pick from Schedule_Drafts
 */
final class Watchtower_Conductors {
	/** The role, as an Overview item and a publisher's notice name it. */
	public const ROLE = 'watchtower_conductor';

	/** The role in words, the same on every surface. */
	public const LABEL = 'Watchtower conductor';

	/** Capability to choose the regular conductor, as for the other settings. */
	private const SETTINGS_CAPABILITY = Capabilities::MANAGE_SECURITY;

	private const REGULAR = 'regular';
	private const WEEK    = 'week';

	/** How far ahead a new regular conductor is checked against the chairmen. */
	private const CHECK_DAYS = 730;

	/** Whether there is a regular conductor now, and so whether conductors show at all. */
	public static function enabled(): bool {
		return null !== self::regular_on( self::regular_rows(), Input::today() );
	}

	/**
	 * Who conducts on some weekend dates, whatever else is planned for them.
	 *
	 * Dates that are no weekend meeting date, weekends whose meeting an event
	 * cancels or that has a livestream from the branch office, and days before
	 * the congregation had a regular conductor are left out. So is a weekend that
	 * is over and had no conductor.
	 *
	 * @param string[] $dates       Dates (Y-m-d).
	 * @param bool     $with_talks  Whether being the chairman or the reader counts; false to ask who would conduct.
	 * @param bool     $with_drafts Whether names that wait to be published count: true for scheduling and whoever plans, false for what everyone sees.
	 * @param bool     $with_chosen Whether the brothers chosen for single weeks count; false to ask who would conduct without them.
	 * @return array<string,array{participantId:?string,name:?string,regular:bool,needed:bool,reason:?string,version:string,draft?:true}> By date; draft when the brother chosen for that week waits.
	 * @throws \RuntimeException When the conductors cannot be read safely.
	 */
	public static function for_dates( array $dates, bool $with_talks = true, bool $with_drafts = false, bool $with_chosen = true ): array {
		$dates = array_values( array_unique( $dates ) );
		if ( array() === $dates ) {
			return array();
		}
		$regular_rows = self::regular_rows();
		$regulars     = array();
		foreach ( $dates as $date ) {
			$regular = self::regular_on( $regular_rows, $date );
			if ( null !== $regular ) {
				$regulars[ $date ] = $regular;
			}
		}
		if ( array() === $regulars ) {
			return array();
		}
		$weekends = array();
		foreach ( Weekend_Meetings::states( array_map( 'strval', array_keys( $regulars ) ) ) as $date => $state ) {
			if ( true !== $state['weekendCancelled'] ) {
				$weekends[ (string) $date ] = (string) $state['start'];
			}
		}
		// A livestream from the branch office has no Watchtower study of our own.
		$weekends = array_diff_key( $weekends, Public_Talks::livestream_dates( array_map( 'strval', array_keys( $weekends ) ), $with_drafts ) );
		if ( array() === $weekends ) {
			return array();
		}
		$held   = array_map( 'strval', array_keys( $weekends ) );
		$chosen = $with_chosen ? self::week_rows( array_values( $weekends ) ) : array();
		if ( ! $with_drafts ) {
			$chosen = array_filter( $chosen, static fn( array $row ): bool => empty( $row['is_draft'] ) );
		}
		$ids = array();
		foreach ( $weekends as $date => $monday ) {
			$ids[] = (string) ( ( $chosen[ $monday ] ?? $regulars[ $date ] )['participant_id'] ?? '' );
		}
		$people = self::people( $ids );
		$away   = array();
		foreach ( array_chunk( $held, 100 ) as $chunk ) {
			$away += Public_Talk_Away::participant_ids_by_dates( $chunk );
		}
		$duties = $with_talks ? self::talk_duties( $held, null, $with_drafts ) : array();
		$today  = Input::today();
		$out    = array();
		foreach ( $weekends as $date => $monday ) {
			$date   = (string) $date;
			$row    = $chosen[ $monday ] ?? $regulars[ $date ];
			$id     = (string) ( $row['participant_id'] ?? '' );
			$person = $people[ $id ] ?? null;
			$reason = self::obstacle( $person, $date, $today, in_array( $id, $away[ $date ] ?? array(), true ), $duties[ $date ][ $id ] ?? null );
			if ( null !== $reason && $date < $today ) {
				continue;
			}
			$out[ $date ] = array(
				'participantId' => null === $reason ? $id : null,
				'name'          => null === $reason && null !== $person ? self::name( $person ) : null,
				'regular'       => ! isset( $chosen[ $monday ] ),
				'needed'        => null !== $reason,
				'reason'        => $reason,
				'version'       => self::version( $regulars[ $date ], $chosen[ $monday ] ?? null ),
			) + ( empty( $chosen[ $monday ]['is_draft'] ) ? array() : array( 'draft' => true ) );
		}
		return $out;
	}

	/**
	 * Who conducts on the weekends the congregation has planned: those with a
	 * meeting week, a public talk, a visit, or a brother chosen for them. A
	 * weekend far ahead with nothing on it yet does not show a conductor alone.
	 *
	 * @param string[] $dates       Weekend meeting dates (Y-m-d).
	 * @param string[] $expected    Dates known to be planned.
	 * @param bool     $with_drafts Whether names and talks that wait to be published count, as in for_dates().
	 * @return array<string,array{participantId:?string,name:?string,regular:bool,needed:bool,reason:?string,version:string,draft?:true}> By date.
	 * @throws \RuntimeException When the conductors cannot be read safely.
	 */
	public static function on_schedule( array $dates, array $expected = array(), bool $with_drafts = false ): array {
		$conductors = self::for_dates( $dates, true, $with_drafts );
		if ( array() === $conductors ) {
			return array();
		}
		$missing = array_diff( array_map( 'strval', array_keys( $conductors ) ), $expected );
		$planned = array_fill_keys( $expected, true );
		if ( array() !== $missing ) {
			$planned += self::planned_dates( min( $missing ), max( $missing ), $with_drafts );
		}
		return array_filter(
			$conductors,
			static fn( array $conductor, string $date ): bool => isset( $planned[ $date ] ) || ! $conductor['regular'],
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * The planned weekends in a range on which one brother conducts.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @param string $from           First date (Y-m-d), inclusive.
	 * @param string $to             Last date (Y-m-d), inclusive.
	 * @param bool   $with_drafts    Whether names and talks that wait to be published count, as in for_dates().
	 * @return list<string>
	 */
	public static function dates_for( string $participant_id, string $from, string $to, bool $with_drafts = false ): array {
		if ( $to < $from ) {
			return array();
		}
		$conductors = self::on_schedule( Weekend_Meetings::dates_between( $from, $to ), array(), $with_drafts );
		return array_map(
			'strval',
			array_keys( array_filter( $conductors, static fn( array $conductor ): bool => $participant_id === $conductor['participantId'] ) )
		);
	}

	/**
	 * Whether a brother is the regular conductor on or after a date, and the
	 * weeks from then on for which he alone was chosen.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @param string $from           First date (Y-m-d), inclusive.
	 * @return array{regular:bool,weeks:list<string>} Weeks by their Monday.
	 * @throws \RuntimeException When the conductors cannot be read safely.
	 */
	public static function duties_from( string $participant_id, string $from ): array {
		global $wpdb;
		$rows    = self::regular_rows();
		$now     = self::regular_on( $rows, $from );
		$regular = null !== $now && (string) $now['participant_id'] === $participant_id;
		foreach ( $rows as $row ) {
			$regular = $regular || ( (string) $row['starts_on'] > $from && 1 !== (int) $row['switched_off'] && (string) $row['participant_id'] === $participant_id );
		}
		Db::clear_error();
		$mondays = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT starts_on FROM %i WHERE kind = %s AND participant_id = %s AND starts_on > %s ORDER BY starts_on LIMIT 200',
				Tables::name( 'watchtower_conductors' ),
				self::WEEK,
				$participant_id,
				self::plus_days( $from, -7 )
			)
		);
		if ( Db::has_error() || ! is_array( $mondays ) ) {
			throw new \RuntimeException( 'The Watchtower conductors of single weeks could not be read safely.' );
		}
		return array(
			'regular' => $regular,
			'weeks'   => array_values(
				array_filter(
					array_map( 'strval', $mondays ),
					static fn( string $monday ): bool => null !== self::regular_on( $rows, self::plus_days( $monday, 6 ) )
				)
			),
		);
	}

	/**
	 * A date some days later or earlier.
	 *
	 * @param string $date Date (Y-m-d).
	 * @param int    $days Days to add.
	 */
	private static function plus_days( string $date, int $days ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}

	/**
	 * Refuse a chairman or reader who conducts the Watchtower study that day.
	 *
	 * @param string $date Talk date (Y-m-d).
	 * @param string $id   Chosen brother.
	 * @param string $role chairman or watchtower_reader.
	 * @throws Domain_Error When he conducts that day.
	 */
	public static function assert_may_take( string $date, string $id, string $role ): void {
		$conductor = '' === $id ? null : ( self::for_dates( array( $date ), false, true )[ $date ] ?? null );
		if ( null === $conductor || $id !== $conductor['participantId'] ) {
			return;
		}
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
		throw new Domain_Error(
			sprintf(
				'%1$s conducts the Watchtower study on %2$s, so he cannot also be the %3$s. Choose another %4$s, or first choose another conductor for that weekend.',
				$conductor['name'],
				self::spoken_date( $date ),
				'chairman' === $role ? 'weekend chairman' : 'Watchtower reader',
				'chairman' === $role ? 'chairman' : 'reader'
			),
			409,
			// The apps have always shown this code's message word for word.
			'talk_assignment_conflict'
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Who may conduct on one weekend, and who does now.
	 *
	 * Brothers who are the chairman or the reader that day are listed and marked,
	 * so that nobody wonders where they are. The day's local speaker may conduct,
	 * and is only marked.
	 *
	 * @param string $date Weekend meeting date (Y-m-d).
	 * @return array{date:string,conductor:array<string,mixed>,regularName:?string,candidates:list<array{id:string,name:string,regular:bool,duty:?string,givesPublicTalk:bool,onSupportRoster:bool}>}
	 * @throws Domain_Error When there are no conductors, or no meeting on that date.
	 */
	public static function candidates( string $date ): array {
		Security::require_cap( Capabilities::MANAGE_PUBLIC_TALKS );
		$date       = (string) Input::date( $date, 'date' );
		$current    = self::required( $date );
		$regular    = self::regular_on( self::regular_rows(), $date );
		$regular_id = (string) ( $regular['participant_id'] ?? '' );
		$away       = array_fill_keys( Public_Talk_Away::participant_ids_on( $date ), true );
		$duties     = self::talk_duties( array( $date ) )[ $date ] ?? array();
		$speakers   = self::local_speakers( array( $date ) )[ $date ] ?? array();
		$support    = array_fill_keys( Support_Roster::participant_ids_for_sunday_date( $date ), true );
		$out        = array();
		foreach ( self::elders( Security::current_user_groups() ) as $row ) {
			$id = (string) $row['id'];
			if ( isset( $away[ $id ] ) || ! Schedule::available_on_date_for_rules( Participants::rules_row( $row ), $date, 'weekend' ) ) {
				continue;
			}
			$out[] = array(
				'id'              => $id,
				'name'            => self::name( $row ),
				'regular'         => $id === $regular_id,
				'duty'            => $duties[ $id ] ?? null,
				'givesPublicTalk' => isset( $speakers[ $id ] ),
				'onSupportRoster' => isset( $support[ $id ] ),
			);
		}
		$regular_person = self::people( array( $regular_id ) )[ $regular_id ] ?? null;
		return array(
			'date'        => $date,
			'conductor'   => $current,
			'regularName' => null === $regular_person ? null : self::name( $regular_person ),
			'candidates'  => $out,
		);
	}

	/**
	 * Choose who conducts on one weekend.
	 *
	 * @param string      $date           Weekend meeting date (Y-m-d).
	 * @param string|null $participant_id The brother, or null for the regular conductor.
	 * @param string|null $version        The version the caller saw, or null to save over any.
	 * @return array<string,mixed> The weekend's conductor now.
	 * @throws Domain_Error When he may not conduct that day, or somebody else changed it meanwhile.
	 */
	public static function choose( string $date, ?string $participant_id, ?string $version ): array {
		Security::require_cap( Capabilities::MANAGE_PUBLIC_TALKS );
		$date = (string) Input::date( $date, 'date' );
		Support_Digest_Lock::with(
			static function () use ( $date, $participant_id, $version ): void {
				Support_Digests::reset_operational_week_cache();
				Db::transaction(
					static function () use ( $date, $participant_id, $version ): void {
						if ( null !== $version && self::required( $date )['version'] !== $version ) {
							throw new Domain_Error( 'Somebody else changed the conductor of this weekend meanwhile. Refresh and try again.', 409, 'version_conflict' );
						}
						self::choose_in_transaction( $date, $participant_id, null );
					}
				);
			}
		);
		return self::required( $date );
	}

	/**
	 * Choose who conducts on one weekend, from the WordPress console.
	 *
	 * @param array<string,mixed> $input date, participantId (null for the regular conductor) and expectedVersion.
	 * @return array<string,mixed> The weekend's conductor now.
	 */
	public static function choose_for_console( array $input ): array {
		$chosen = $input['participantId'] ?? null;
		return self::choose(
			(string) Input::date( $input['date'] ?? '', 'date' ),
			null === $chosen || '' === $chosen ? null : Input::id( $chosen, 'participantId' ),
			Input::text( $input['expectedVersion'] ?? '', 64, 'expectedVersion', true )
		);
	}

	/**
	 * Choose who conducts on one weekend, inside a caller's lock and transaction.
	 *
	 * @param string                                             $date           Weekend meeting date (Y-m-d).
	 * @param string|null                                        $participant_id The brother, or null for the regular conductor.
	 * @param array{id:?string,duties:array<string,string>}|null $talk   The talk being saved with him: its id, and its chairman and reader as they will be.
	 * @throws Domain_Error When he may not conduct that day.
	 */
	public static function choose_in_transaction( string $date, ?string $participant_id, ?array $talk ): void {
		global $wpdb;
		self::required( $date );
		// Told by what everyone could see: a choice that waits is no choice yet.
		$before  = (string) ( self::for_dates( array( $date ) )[ $date ]['participantId'] ?? '' );
		$monday  = Congregation_Profile::week_dates( $date )['start'];
		$regular = self::regular_on( self::regular_rows(), $date );
		$id      = null === $participant_id || '' === $participant_id ? '' : Input::id( $participant_id, 'participantId' );
		if ( (string) ( $regular['participant_id'] ?? '' ) === $id ) {
			$id = '';
		}
		$chosen = '' === $id ? (string) ( $regular['participant_id'] ?? '' ) : $id;
		$person = '' === $chosen ? null : ( self::people( array( $chosen ), true )[ $chosen ] ?? null );
		if ( '' !== $id ) {
			if ( null === $person ) {
				throw new Domain_Error( 'The chosen conductor no longer exists.', 409, 'talk_assignee_missing' );
			}
			Security::require_group( (int) $person['group_id'], Capabilities::MANAGE_PUBLIC_TALKS );
			$obstacle = self::obstacle( $person, $date, min( $date, Input::today() ), in_array( $id, Public_Talk_Away::participant_ids_on( $date ), true ), null );
			if ( null !== $obstacle ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( $obstacle . ' Choose another elder to conduct the Watchtower study.', 409, 'talk_assignee_ineligible' );
			}
		}
		$duties = self::talk_duties( array( $date ), $talk['id'] ?? null )[ $date ] ?? array();
		$duty   = $talk['duties'][ $chosen ] ?? $duties[ $chosen ] ?? null;
		if ( null !== $person && null !== $duty ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error(
				sprintf(
					'%1$s is the %2$s on %3$s, so he cannot also conduct the Watchtower study. Choose another conductor, or first choose another %4$s.',
					self::name( $person ),
					'chairman' === $duty ? 'weekend chairman' : 'Watchtower reader',
					self::spoken_date( $date ),
					'chairman' === $duty ? 'chairman' : 'reader'
				),
				409,
				'talk_assignment_conflict'
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		$table = Tables::name( 'watchtower_conductors' );
		$row   = self::week_rows( array( $monday ) )[ $monday ] ?? null;
		// In place of a brother who waits the next one waits too, also in a published month.
		$waited = ! empty( $row['is_draft'] );
		$waits  = '' !== $id && ( $waited || Schedule_Drafts::waits( Schedule_Drafts::PUBLIC_TALKS, Schedule_Drafts::month_of( $monday ) ) );
		if ( '' === $id ) {
			if ( null === $row ) {
				return;
			}
			Db::assert_write( $wpdb->delete( $table, array( 'id' => (string) $row['id'] ), array( '%s' ) ) );
		} elseif ( null === $row ) {
			Db::assert_write( $wpdb->insert( $table, self::new_row( self::WEEK, $monday, $id, false, $waits ) ) );
		} elseif ( (string) ( $row['participant_id'] ?? '' ) === $id ) {
			return;
		} else {
			Db::assert_write(
				$wpdb->update(
					$table,
					array(
						'participant_id' => $id,
						'is_draft'       => $waits ? 1 : 0,
						'updated_at'     => Input::now(),
					),
					array( 'id' => (string) $row['id'] )
				)
			);
		}
		Security::require_audit( 'watchtower_conductor.choose', 'weekend_meeting', $date, null, 'success', array( 'regular' => '' === $id ) );
		if ( $waits ) {
			// Only a brother who was published before knew of the part.
			$gone = null === $row || $waited ? '' : $before;
			Notifications::queue_assignment_events( self::change_events( $gone, '', $date ) );
			return;
		}
		// Told by who conducts, not by which row says so: a brother who was
		// chosen but away since then had no part to lose.
		$after = '' !== $id || null === self::obstacle( $person, $date, Input::today(), in_array( $chosen, Public_Talk_Away::participant_ids_on( $date ), true ), null ) ? $chosen : '';
		Notifications::queue_assignment_events( self::change_events( $before, $after, $date ) );
	}

	/**
	 * The brothers chosen for single weeks who wait to be published, for Public_Talks.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return array<int,array<string,mixed>>
	 * @phpstan-return list<Pick>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	public static function draft_picks( string $from_month, string $to_month ): array {
		$rows  = self::waiting_rows( $from_month, $to_month );
		$held  = self::for_dates( array_keys( $rows ), true, true );
		$now   = self::for_dates( array_keys( $rows ) );
		$names = self::people( array_map( static fn( array $row ): string => (string) ( $row['participant_id'] ?? '' ), array_values( $rows ) ) );
		$picks = array();
		foreach ( $rows as $date => $row ) {
			$id = (string) ( $row['participant_id'] ?? '' );
			// Who hears of it is what publish_drafts() answers: also the brother who conducts so far, and not one who no longer can.
			$tells    = array_column( self::change_events( (string) ( $now[ $date ]['participantId'] ?? '' ), (string) ( $held[ $date ]['participantId'] ?? '' ), (string) $date ), 'recipientId', 'kind' );
			$replaces = $tells['assignment_removed'] ?? '';
			$picks[]  = array(
				'key'           => (string) $row['id'],
				'month'         => Schedule_Drafts::month_of( (string) $row['starts_on'] ),
				'date'          => (string) $date,
				// No weekend meeting, or no conductors any more.
				'held'          => isset( $held[ $date ] ),
				'meeting'       => 'weekend',
				'participantId' => $id,
				'name'          => isset( $names[ $id ] ) ? self::name( $names[ $id ] ) : '',
				'label'         => self::LABEL,
				'context'       => '' === $replaces ? '' : 'In place of ' . (string) ( $now[ $date ]['name'] ?? '' ),
				'changedAt'     => (string) $row['updated_at'],
				'tells'         => array_values( $tells ),
				'replaces'      => $replaces,
				'replacesName'  => '' === $replaces ? '' : (string) ( $now[ $date ]['name'] ?? '' ),
			);
		}
		return $picks;
	}

	/**
	 * Let everyone see the brothers chosen for the weeks of a month. For
	 * Public_Talks::publish_drafts(), before it publishes the talks: being the
	 * chairman of a talk that waits does not count yet for who conducted so far.
	 *
	 * @param string $month Month (YYYY-MM).
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string,context:string}>
	 * @throws \RuntimeException When they cannot be read or saved safely.
	 */
	public static function publish_drafts( string $month ): array {
		global $wpdb;
		$rows   = self::waiting_rows( $month, $month, true );
		$dates  = array_keys( $rows );
		$before = self::for_dates( $dates );
		foreach ( $rows as $row ) {
			Db::assert_write( $wpdb->update( Tables::name( 'watchtower_conductors' ), array( 'is_draft' => 0 ), array( 'id' => (string) $row['id'] ), array( '%d' ), array( '%s' ) ) );
		}
		$after  = self::for_dates( $dates, true, true );
		$events = array();
		foreach ( $dates as $date ) {
			array_push( $events, ...self::change_events( (string) ( $before[ $date ]['participantId'] ?? '' ), (string) ( $after[ $date ]['participantId'] ?? '' ), $date ) );
		}
		return $events;
	}

	/**
	 * The weekends after today, in a range, that have no meeting while a brother
	 * is chosen for them whom everyone sees: for Events, before it changes or
	 * deletes an event. He was not told when the month was published.
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 * @return list<string> Weekend meeting dates; none when they cannot be read, as the event is saved all the same.
	 */
	public static function chosen_not_held( string $from, string $to ): array {
		global $wpdb;
		try {
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT starts_on FROM %i WHERE kind = %s AND is_draft = 0 AND participant_id IS NOT NULL AND starts_on BETWEEN %s AND %s ORDER BY starts_on LIMIT 1000',
					Tables::name( 'watchtower_conductors' ),
					self::WEEK,
					$from,
					$to
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				return array();
			}
			$dates = array_map( static fn( array $row ): string => Congregation_Profile::week_dates( (string) $row['starts_on'] )['weekend'], $rows );
			$dates = array_values( array_filter( $dates, static fn( string $date ): bool => $date > Input::today() ) );
			return array_values( array_diff( $dates, array_map( 'strval', array_keys( self::for_dates( $dates ) ) ) ) );
		} catch ( \Throwable ) {
			return array();
		}
	}

	/**
	 * Tell the brothers chosen for weekends that are held again, as
	 * Public_Talks::announce_held_again() does for the people of the talks, and
	 * the regular conductor that he does not conduct there.
	 *
	 * @param string[] $dates chosen_not_held() before the event changed.
	 */
	public static function announce_held_again( array $dates ): void {
		if ( array() === $dates ) {
			return;
		}
		try {
			$events  = array();
			$regular = self::for_dates( $dates, true, false, false );
			foreach ( self::for_dates( $dates ) as $date => $conductor ) {
				if ( ! $conductor['regular'] ) {
					array_push( $events, ...self::change_events( (string) ( $regular[ $date ]['participantId'] ?? '' ), (string) $conductor['participantId'], (string) $date ) );
				}
			}
			Notifications::queue_assignment_events( $events );
		} catch ( \Throwable ) {
			// The event is saved, and he is in the schedule again.
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'held_again_failed' );
		}
	}

	/**
	 * The week rows of some months that wait to be published. A week belongs to
	 * the month of its Monday, the day it is kept by.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @param bool   $lock       Whether to lock them in the caller's transaction.
	 * @return array<string,array<string,mixed>> By weekend meeting date.
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function waiting_rows( string $from_month, string $to_month, bool $lock = false ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,starts_on,participant_id,updated_at FROM %i WHERE kind = %s AND is_draft = 1 AND starts_on BETWEEN %s AND %s ORDER BY starts_on LIMIT 1001' . ( $lock ? ' FOR UPDATE' : '' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed ending.
				Tables::name( 'watchtower_conductors' ),
				self::WEEK,
				$from_month . '-01',
				// The real last day: MySQL finds nothing at all up to 31 February.
				( new \DateTimeImmutable( $to_month . '-01', new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-t' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 1000 ) {
			throw new \RuntimeException( 'The Watchtower conductors who wait to be published could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ Congregation_Profile::week_dates( (string) $row['starts_on'] )['weekend'] ] = $row;
		}
		return $out;
	}

	/**
	 * Take a deleted publisher out, inside the caller's transaction. The coming
	 * weekends he had then need a conductor. Where he only waited to be
	 * published, nobody saw him, and the regular conductor stays.
	 *
	 * @param string $participant_id Publisher identifier.
	 */
	public static function release( string $participant_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->delete(
				Tables::name( 'watchtower_conductors' ),
				array(
					'participant_id' => $participant_id,
					'is_draft'       => 1,
				),
				array( '%s', '%d' )
			)
		);
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'watchtower_conductors' ),
				array( 'participant_id' => null ),
				array( 'participant_id' => $participant_id ),
				array( '%s' ),
				array( '%s' )
			)
		);
	}

	/**
	 * What the Settings page shows: the regular conductor and who may be one.
	 *
	 * @return array{participantId:?string,name:?string,note:?string,candidates:list<array{id:string,name:string}>}
	 * @throws Domain_Error When the caller may not change settings.
	 */
	public static function settings(): array {
		Security::require_cap( self::SETTINGS_CAPABILITY );
		$today   = Input::today();
		$regular = self::regular_on( self::regular_rows(), $today );
		$id      = (string) ( $regular['participant_id'] ?? '' );
		$person  = '' === $id ? null : ( self::people( array( $id ) )[ $id ] ?? null );
		$note    = null;
		if ( null !== $regular ) {
			$note = null === $person || empty( $person['active'] ) || empty( $person['is_elder'] )
				|| ( ! empty( $person['leave_date'] ) && $today > (string) $person['leave_date'] )
				? self::obstacle( $person, $today, $today, false, null )
				: null;
		}
		return array(
			'participantId' => '' === $id ? null : $id,
			'name'          => null === $person ? null : self::name( $person ),
			'enabled'       => null !== $regular,
			'note'          => $note,
			'candidates'    => array_map(
				static fn( array $row ): array => array(
					'id'   => (string) $row['id'],
					'name' => self::name( $row ),
				),
				array_values(
					array_filter(
						self::elders( Security::current_user_groups() ),
						static fn( array $row ): bool => empty( $row['leave_date'] ) || (string) $row['leave_date'] >= $today
					)
				)
			),
		);
	}

	/**
	 * Choose the regular conductor, or nobody to have no conductors at all.
	 *
	 * He conducts from today on. Weekends on which he is already the chairman or
	 * the reader are named and nothing is saved, unless the caller says that
	 * those weekends may stay without a conductor. He is never both.
	 *
	 * @param array<string,mixed> $input participantId, expectedParticipantId and allowNeeded.
	 * @return array<string,mixed> settings() after the change, with `supportNote` when he has support duties on weekends he conducts now.
	 * @throws Domain_Error When he may not be the regular conductor.
	 */
	public static function save_regular( array $input ): array {
		Input::assert_exact_keys( $input, array( 'participantId', 'expectedParticipantId', 'allowNeeded' ), 'Watchtower conductor' );
		$value = $input['participantId'] ?? null;
		$id    = null === $value || '' === $value ? '' : Input::id( $value, 'participantId' );
		$allow = Input::boolean( $input['allowNeeded'] ?? false, 'allowNeeded' );
		Access::with_provisioning_lock(
			static function () use ( $input, $id, $allow ): void {
				Security::require_fresh_cap( self::SETTINGS_CAPABILITY );
				Security::require_browser_session();
				Support_Digest_Lock::with(
					static function () use ( $input, $id, $allow ): void {
						Support_Digests::reset_operational_week_cache();
						Db::transaction(
							static function () use ( $input, $id, $allow ): void {
								self::save_regular_locked( $input, $id, $allow );
							}
						);
					}
				);
			}
		);
		$note = '' === $id ? null : self::support_note( $id );
		return self::settings() + ( null === $note ? array() : array( 'supportNote' => $note ) );
	}

	/**
	 * What to tell whoever saved a regular conductor who already has support
	 * duties on weekends he conducts now. The roster does not give him any, and
	 * the choice is not refused for them.
	 *
	 * @param string $id The regular conductor.
	 */
	private static function support_note( string $id ): ?string {
		try {
			$today  = Input::today();
			$last   = ( new \DateTimeImmutable( $today, new \DateTimeZone( 'UTC' ) ) )->modify( '+' . self::CHECK_DAYS . ' days' )->format( 'Y-m-d' );
			$busy   = array_values( array_intersect( Support_Roster::weekend_duty_dates( $id, $today, $last ), self::dates_for( $id, $today, $last, true ) ) );
			$person = self::people( array( $id ) )[ $id ] ?? null;
		} catch ( \Throwable ) {
			// He is saved, and the support roster shows his duties too.
			return null;
		}
		if ( array() === $busy || null === $person ) {
			return null;
		}
		return sprintf(
			'%1$s is also on the support roster on %2$s. Change the support roster if he should not do both.',
			self::name( $person ),
			self::named_dates( $busy )
		);
	}

	/**
	 * At most four dates as a sentence says them, and how many more there are.
	 *
	 * @param array $dates ISO dates.
	 * @phpstan-param list<string> $dates
	 */
	private static function named_dates( array $dates ): string {
		$more = count( $dates ) - 4;
		return implode( ', ', array_map( array( self::class, 'spoken_date' ), array_slice( $dates, 0, 4 ) ) ) . ( $more > 0 ? sprintf( ' and %d more', $more ) : '' );
	}

	/**
	 * Save the regular conductor under the settings and schedule locks.
	 *
	 * @param array<string,mixed> $input Request fields.
	 * @param string              $id    The brother, or '' for nobody.
	 * @param bool                $allow Whether weekends may stay without a conductor.
	 * @throws Domain_Error When the choice is out of date or he may not be the regular conductor.
	 */
	private static function save_regular_locked( array $input, string $id, bool $allow ): void {
		global $wpdb;
		$today      = Input::today();
		$rows       = self::regular_rows();
		$current    = self::regular_on( $rows, $today );
		$current_id = (string) ( $current['participant_id'] ?? '' );
		if ( array_key_exists( 'expectedParticipantId', $input ) && (string) ( $input['expectedParticipantId'] ?? '' ) !== $current_id ) {
			throw new Domain_Error( 'Somebody else changed the regular Watchtower conductor meanwhile. Refresh and try again.', 409, 'version_conflict' );
		}
		if ( $id === $current_id && ( '' !== $id || null === $current ) ) {
			return;
		}
		if ( '' !== $id ) {
			$person = self::people( array( $id ), true )[ $id ] ?? null;
			if ( null === $person || 'M' !== (string) $person['gender'] || empty( $person['active'] ) || empty( $person['is_elder'] )
				|| ( ! empty( $person['leave_date'] ) && $today > (string) $person['leave_date'] ) ) {
				throw new Domain_Error( 'The regular Watchtower conductor must be an active elder.', 409, 'conductor_ineligible' );
			}
			Security::require_group( (int) $person['group_id'], self::SETTINGS_CAPABILITY );
			$busy = self::duty_dates_without_choice( $id, $today );
			if ( array() !== $busy && ! $allow ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error(
					sprintf(
						'%1$s is already the weekend chairman or the Watchtower reader on %2$s. He cannot also conduct the Watchtower study that day. Change those weekends first, or save him anyway: they will show “Conductor needed” until you choose another brother for them.',
						self::name( $person ),
						self::named_dates( $busy )
					),
					409,
					'conductor_is_chairman'
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
		$table = Tables::name( 'watchtower_conductors' );
		$same  = null !== $current && $today === (string) $current['starts_on'] ? $current : null;
		foreach ( $rows as $row ) {
			if ( $today === (string) $row['starts_on'] ) {
				$same = $row;
			}
		}
		if ( null === $same ) {
			Db::assert_write( $wpdb->insert( $table, self::new_row( self::REGULAR, $today, '' === $id ? null : $id, '' === $id ) ) );
		} else {
			Db::assert_write(
				$wpdb->update(
					$table,
					array(
						'participant_id' => '' === $id ? null : $id,
						'switched_off'   => '' === $id ? 1 : 0,
						'updated_at'     => Input::now(),
					),
					array( 'id' => (string) $same['id'] )
				)
			);
		}
		Security::require_audit( 'watchtower_conductor.regular', 'settings', 'watchtower_conductor', null, 'success', array( 'chosen' => '' !== $id ) );
		$events = array();
		foreach ( array(
			'assignment_removed'  => $current_id,
			'assignment_assigned' => $id,
		) as $kind => $recipient ) {
			if ( '' !== $recipient ) {
				$events[] = array(
					'recipientId'    => $recipient,
					'kind'           => $kind,
					'category'       => 'public_talk',
					'label'          => 'Regular Watchtower conductor',
					'occurrenceDate' => null,
					'previousDate'   => null,
					'context'        => '',
				);
			}
		}
		Notifications::queue_assignment_events( $events );
	}

	/**
	 * The coming weekends on which a brother is the chairman or the reader and
	 * nobody else is chosen to conduct.
	 *
	 * @param string $id    Publisher identifier.
	 * @param string $today Site date.
	 * @return list<string>
	 * @throws \RuntimeException When the talks cannot be read safely.
	 */
	private static function duty_dates_without_choice( string $id, string $today ): array {
		global $wpdb;
		$last = ( new \DateTimeImmutable( $today, new \DateTimeZone( 'UTC' ) ) )->modify( '+' . self::CHECK_DAYS . ' days' )->format( 'Y-m-d' );
		Db::clear_error();
		$dates = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT date FROM %i WHERE date BETWEEN %s AND %s AND status <> 'cancelled'
				 AND (chairman_participant_id = %s OR watchtower_reader_participant_id = %s) ORDER BY date LIMIT 500",
				Tables::name( 'public_talks' ),
				$today,
				$last,
				$id,
				$id
			)
		);
		if ( Db::has_error() || ! is_array( $dates ) ) {
			throw new \RuntimeException( 'The weekend chairmen could not be checked safely.' );
		}
		$mondays = array();
		foreach ( Weekend_Meetings::states( array_map( 'strval', $dates ) ) as $date => $state ) {
			if ( true !== $state['weekendCancelled'] ) {
				$mondays[ (string) $date ] = (string) $state['start'];
			}
		}
		$chosen = self::week_rows( array_values( $mondays ) );
		$busy   = array_filter( $mondays, static fn( string $monday ): bool => ! isset( $chosen[ $monday ] ) );
		return array_map( 'strval', array_keys( $busy ) );
	}

	/**
	 * Who conducts on some dates to come, as everyone sees it.
	 *
	 * @param string[] $dates Dates (Y-m-d).
	 * @return array<string,string> Participant id by date, '' for nobody.
	 */
	public static function ids_on( array $dates ): array {
		$today = Input::today();
		$dates = array_values( array_unique( array_filter( array_map( 'strval', $dates ), static fn( string $date ): bool => $date >= $today ) ) );
		$now   = array() === $dates ? array() : self::for_dates( $dates );
		$ids   = array();
		foreach ( $dates as $date ) {
			$ids[ $date ] = (string) ( $now[ $date ]['participantId'] ?? '' );
		}
		return $ids;
	}

	/**
	 * Who loses the Watchtower study to a livestream that waits, for its line in
	 * the draft: Publish tells him, and whoever has no app is told by hand.
	 *
	 * @param string[] $dates Dates (Y-m-d) of livestreams that wait.
	 * @return array<string,array{context:string,tells:list<string>,replaces:string,replacesName:string,replacesLabel:string}> By date; none where nobody conducts now.
	 */
	public static function replaced_on( array $dates ): array {
		$out = array();
		foreach ( array() === $dates ? array() : self::for_dates( array_map( 'strval', $dates ) ) as $date => $conductor ) {
			$id = (string) $conductor['participantId'];
			if ( '' !== $id ) {
				$out[ (string) $date ] = array(
					'context'       => $conductor['name'] . ' does not conduct that day',
					'tells'         => array( $id ),
					'replaces'      => $id,
					'replacesName'  => (string) $conductor['name'],
					'replacesLabel' => self::LABEL,
				);
			}
		}
		return $out;
	}

	/**
	 * The notices for whoever conducts now and did not, and the other way round.
	 *
	 * @param array<string,string> $before ids_on() before the change.
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string,context:string}>
	 */
	public static function events_since( array $before ): array {
		$events = array();
		foreach ( self::ids_on( array_map( 'strval', array_keys( $before ) ) ) as $date => $id ) {
			array_push( $events, ...self::change_events( $before[ $date ], $id, (string) $date ) );
		}
		return $events;
	}

	/**
	 * The notices for the brother who conducts now, and the one who no longer does.
	 *
	 * @param string $before Who conducted, or ''.
	 * @param string $after  Who conducts now, or ''.
	 * @param string $date   Weekend meeting date.
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string,context:string}>
	 */
	private static function change_events( string $before, string $after, string $date ): array {
		if ( $before === $after ) {
			return array();
		}
		$events = array();
		foreach ( array(
			'assignment_removed'  => $before,
			'assignment_assigned' => $after,
		) as $kind => $recipient ) {
			if ( '' !== $recipient ) {
				$events[] = array(
					'recipientId'    => $recipient,
					'kind'           => $kind,
					'category'       => 'public_talk',
					'label'          => self::LABEL,
					'occurrenceDate' => $date,
					'previousDate'   => null,
					'context'        => '',
				);
			}
		}
		return $events;
	}

	/**
	 * The conductor of one weekend, for a change to it.
	 *
	 * @param string $date Weekend meeting date (Y-m-d).
	 * @return array{participantId:?string,name:?string,regular:bool,needed:bool,reason:?string,version:string,draft?:true}
	 * @throws Domain_Error When there are no conductors, or no meeting on that date.
	 */
	private static function required( string $date ): array {
		if ( null === self::regular_on( self::regular_rows(), max( $date, Input::today() ) ) ) {
			throw new Domain_Error( 'Choose the regular Watchtower conductor in Settings first.', 409, 'conductor_not_set' );
		}
		if ( $date < Input::today() ) {
			throw new Domain_Error( 'That weekend is over. Choose today or a later date.', 400, 'conductor_date_past' );
		}
		$conductor = self::for_dates( array( $date ), true, true )[ $date ] ?? null;
		if ( null === $conductor ) {
			throw new Domain_Error( 'There is no Watchtower study in our own hall on that date, so nobody conducts it.', 409, 'conductor_no_meeting' );
		}
		return $conductor;
	}

	/**
	 * Why a brother does not conduct on one date, or null when he does.
	 *
	 * Once the weekend is over only what was true that day counts: whether he was
	 * in the congregation and at home, not whether he is still an elder now.
	 *
	 * @param array<string,mixed>|null $person Participant row, or null when nobody is chosen or he is gone.
	 * @param string                   $date   Weekend meeting date.
	 * @param string                   $today  Site date.
	 * @param bool                     $away   Whether he gives a talk away that day.
	 * @param string|null              $duty   chairman or watchtower_reader, when he is one that day.
	 */
	private static function obstacle( ?array $person, string $date, string $today, bool $away, ?string $duty ): ?string {
		if ( null === $person ) {
			return 'Nobody is chosen.';
		}
		$name = self::name( $person );
		if ( ( ! empty( $person['leave_date'] ) && $date > (string) $person['leave_date'] )
			|| ( ! empty( $person['join_date'] ) && $date < (string) $person['join_date'] ) ) {
			return $name . ' is not with the congregation on that date.';
		}
		if ( $date >= $today ) {
			if ( empty( $person['active'] ) ) {
				return $name . ' is no longer active.';
			}
			if ( empty( $person['is_elder'] ) || 'M' !== (string) ( $person['gender'] ?? '' ) ) {
				return $name . ' is not an elder.';
			}
		}
		if ( ! Schedule::available_on_date_for_rules( Participants::rules_row( $person ), $date, 'weekend' ) ) {
			return $name . ' is away on that date.';
		}
		if ( $away ) {
			return $name . ' is giving a public talk away on that date.';
		}
		return match ( $duty ) {
			null       => null,
			'chairman' => $name . ' is the weekend chairman on that date.',
			default    => $name . ' is the Watchtower reader on that date.',
		};
	}

	/**
	 * Every choice of a regular conductor, soonest first.
	 *
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function regular_rows(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,starts_on,participant_id,switched_off,updated_at FROM %i WHERE kind = %s ORDER BY starts_on LIMIT 2001',
				Tables::name( 'watchtower_conductors' ),
				self::REGULAR
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'The regular Watchtower conductor could not be read safely.' );
		}
		return $rows;
	}

	/**
	 * The regular conductor's row on one date, or null when there are no conductors then.
	 *
	 * @param list<array<string,mixed>> $rows regular_rows().
	 * @param string                    $date Date (Y-m-d).
	 * @return array<string,mixed>|null
	 */
	private static function regular_on( array $rows, string $date ): ?array {
		$found = null;
		foreach ( $rows as $row ) {
			if ( (string) $row['starts_on'] <= $date ) {
				$found = $row;
			}
		}
		return null === $found || 1 === (int) $found['switched_off'] ? null : $found;
	}

	/**
	 * The brothers chosen for single weeks.
	 *
	 * @param string[] $mondays First days of the weeks.
	 * @return array<string,array<string,mixed>> By first day.
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function week_rows( array $mondays ): array {
		$out = array();
		foreach ( self::rows_in(
			'SELECT id,starts_on,participant_id,is_draft,updated_at FROM %i WHERE kind = %s AND starts_on IN',
			array( Tables::name( 'watchtower_conductors' ), self::WEEK ),
			$mondays
		) as $row ) {
			$out[ (string) $row['starts_on'] ] = $row;
		}
		return $out;
	}

	/**
	 * Participant rows by id.
	 *
	 * @param string[] $ids  Publisher identifiers.
	 * @param bool     $lock Whether to lock them in the caller's transaction.
	 * @return array<string,array<string,mixed>>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function people( array $ids, bool $lock = false ): array {
		$out = array();
		foreach ( self::rows_in(
			'SELECT id,group_id,first_name,last_name,gender,active,is_elder,join_date,leave_date,away_periods,private_payload_encrypted FROM %i WHERE id IN',
			array( Tables::name( 'participants' ) ),
			array_filter( $ids, static fn( string $id ): bool => '' !== $id ),
			$lock ? ' FOR UPDATE' : ''
		) as $row ) {
			$out[ (string) $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * The chairman and the Watchtower reader of each date's talks.
	 *
	 * @param string[]    $dates       Dates (Y-m-d).
	 * @param string|null $exclude_id  A talk to leave out.
	 * @param bool        $with_drafts Whether names that wait to be published count.
	 * @return array<string,array<string,string>> chairman or watchtower_reader, by date and publisher.
	 * @throws \RuntimeException When the talks cannot be read safely.
	 */
	private static function talk_duties( array $dates, ?string $exclude_id = null, bool $with_drafts = true ): array {
		$out = array();
		foreach ( self::rows_in(
			"SELECT id,date,draft_roles,chairman_participant_id,watchtower_reader_participant_id FROM %i WHERE status <> 'cancelled' AND date IN",
			array( Tables::name( 'public_talks' ) ),
			$dates
		) as $row ) {
			if ( null !== $exclude_id && $exclude_id === (string) $row['id'] ) {
				continue;
			}
			foreach ( array(
				'watchtower_reader' => 'watchtower_reader_participant_id',
				'chairman'          => 'chairman_participant_id',
			) as $role => $column ) {
				if ( ! empty( $row[ $column ] ) && ( $with_drafts || ! Public_Talks::role_waits( $row, $role ) ) ) {
					$out[ (string) $row['date'] ][ (string) $row[ $column ] ] = $role;
				}
			}
		}
		return $out;
	}

	/**
	 * This congregation's brothers who give the public talk on some dates. Not
	 * one whose talk has to be moved because the circuit overseer speaks.
	 *
	 * @param string[] $dates Dates (Y-m-d).
	 * @return array<string,array<string,true>> By date and publisher.
	 * @throws \RuntimeException When the talks cannot be read safely.
	 */
	private static function local_speakers( array $dates ): array {
		$out  = array();
		$rows = self::rows_in(
			"SELECT date,speaker_participant_id FROM %i WHERE status <> 'cancelled' AND is_local = 1 AND speaker_participant_id IS NOT NULL AND date IN",
			array( Tables::name( 'public_talks' ) ),
			$dates
		);
		if ( array() === $rows ) {
			return array();
		}
		$visits = Weekend_Meetings::visits( array_map( 'strval', array_column( $rows, 'date' ) ), true );
		foreach ( $rows as $row ) {
			if ( ! isset( $visits[ (string) $row['date'] ] ) ) {
				$out[ (string) $row['date'] ][ (string) $row['speaker_participant_id'] ] = true;
			}
		}
		return $out;
	}

	/**
	 * Run one read with a list of values at its end.
	 *
	 * @param string   $select Fixed query up to its IN.
	 * @param array    $args   Values before the list.
	 * @param string[] $values The list; nothing is read when it is empty.
	 * @param string   $suffix Fixed query end.
	 * @phpstan-param list<string> $args
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the read fails.
	 */
	private static function rows_in( string $select, array $args, array $values, string $suffix = '' ): array {
		global $wpdb;
		$values = array_values( array_unique( $values ) );
		if ( array() === $values ) {
			return array();
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Fixed queries of this class with one %s per value.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $select . ' (' . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ')' . $suffix, ...array_merge( $args, $values ) ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The Watchtower conductors could not be read safely.' );
		}
		return $rows;
	}

	/**
	 * The elders of some groups who are active now, by last name.
	 *
	 * @param int[] $groups Group identifiers.
	 * @return list<array<string,mixed>>
	 */
	private static function elders( array $groups ): array {
		$rows = self::rows_in(
			"SELECT id,group_id,first_name,last_name,gender,active,is_elder,join_date,leave_date,away_periods,private_payload_encrypted FROM %i WHERE active = 1 AND is_elder = 1 AND gender = 'M' AND group_id IN",
			array( Tables::name( 'participants' ) ),
			array_map( 'strval', $groups ),
			' ORDER BY last_name,first_name,id LIMIT 1000'
		);
		return $rows;
	}

	/**
	 * The weekend meeting dates in a range that have a meeting week or a talk.
	 *
	 * @param string $from        First date (Y-m-d), inclusive.
	 * @param string $to          Last date (Y-m-d), inclusive.
	 * @param bool   $with_drafts Whether a talk of which nothing is published counts.
	 * @return array<string,true>
	 * @throws \RuntimeException When the schedule cannot be read safely.
	 */
	private static function planned_dates( string $from, string $to, bool $with_drafts ): array {
		global $wpdb;
		Db::clear_error();
		$talks = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.date,t.draft_roles,t.chairman_participant_id,t.watchtower_reader_participant_id,h.participant_id AS hospitality_host_participant_id
				 FROM %i t LEFT JOIN %i h ON h.talk_id = t.id
				 WHERE t.status <> 'cancelled' AND t.date BETWEEN %s AND %s LIMIT 2000",
				Tables::name( 'public_talks' ),
				Tables::name( 'public_talk_hosts' ),
				$from,
				$to
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $talks ) ) {
			throw new \RuntimeException( 'The planned weekends could not be read safely.' );
		}
		$weeks = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,week_date,month,year FROM %i WHERE year BETWEEN %d AND %d LIMIT 1001',
				Tables::name( 'meeting_weeks' ),
				(int) substr( $from, 0, 4 ) - 1,
				(int) substr( $to, 0, 4 ) + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $weeks ) || count( $weeks ) > 1000 ) {
			throw new \RuntimeException( 'The planned weekends could not be read safely.' );
		}
		$planned = array();
		foreach ( $talks as $talk ) {
			if ( $with_drafts || ! Public_Talks::is_hidden_from_publishers( $talk ) ) {
				$planned[ (string) $talk['date'] ] = true;
			}
		}
		foreach ( $weeks as $week ) {
			$dates = Support_Digests::resolved_dates( $week );
			if ( null !== $dates ) {
				$planned[ $dates['weekend'] ] = true;
			}
		}
		return $planned;
	}

	/**
	 * One new row. Its id is made from what it is about, so that two saves of
	 * the same week or day meet in one row.
	 *
	 * @param string      $kind      regular or week.
	 * @param string      $starts_on First day (Y-m-d).
	 * @param string|null $id        Publisher identifier.
	 * @param bool        $off       Whether it ends the conductors.
	 * @param bool        $waits     Whether he waits to be published.
	 * @return array<string,mixed>
	 */
	private static function new_row( string $kind, string $starts_on, ?string $id, bool $off, bool $waits = false ): array {
		return array(
			'id'             => $kind . '-' . $starts_on,
			'kind'           => $kind,
			'starts_on'      => $starts_on,
			'participant_id' => $id,
			'switched_off'   => $off ? 1 : 0,
			'is_draft'       => $waits ? 1 : 0,
			'created_at'     => Input::now(),
			'updated_at'     => Input::now(),
		);
	}

	/**
	 * A value that changes when the choice for a weekend does.
	 *
	 * @param array<string,mixed>      $regular The regular conductor's row.
	 * @param array<string,mixed>|null $chosen  The week's own row.
	 */
	private static function version( array $regular, ?array $chosen ): string {
		return substr(
			hash( 'sha256', implode( '|', array( (string) ( $regular['participant_id'] ?? '' ), (string) ( $chosen['participant_id'] ?? '' ), (string) ( $chosen['updated_at'] ?? '' ) ) ) ),
			0,
			32
		);
	}

	/**
	 * A brother's name.
	 *
	 * @param array<string,mixed> $person Participant row.
	 */
	private static function name( array $person ): string {
		$name = trim( (string) $person['first_name'] . ' ' . (string) $person['last_name'] );
		return '' === $name ? 'Unnamed publisher' : $name;
	}

	/**
	 * A date as a sentence says it, such as "Sunday 27 December 2026".
	 *
	 * @param string $date ISO date.
	 */
	private static function spoken_date( string $date ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->format( 'l j F Y' );
	}
}
