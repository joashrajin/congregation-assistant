<?php
/**
 * Public-talk administration, invitations, and confirmation review.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Support_Digest_Lock;
use CLM\OverseerSuite\Talk_Reminder_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinate the private administrative lifecycle of public talks.
 *
 * One talk holds several names, and each may wait to be published by itself
 * (Schedule_Drafts). `draft_roles` names the ones that do. `speaker` stands for
 * the talk itself, so also for its number, title, outline and song, and is there
 * from the start in a month that is not published, with or without a speaker.
 *
 * @phpstan-import-type Pick from Schedule_Drafts
 */
final class Public_Talks {
	private const STATUSES                   = array( 'planned', 'invited', 'confirmed', 'cancelled' );
	private const MAX_INVITE_DAYS            = 30;
	private const PUBLIC_STATUSES            = array( 'invited', 'confirmed' );
	private const INTERNAL_ASSIGNMENT_FIELDS = array(
		'chairmanParticipantId'         => 'chairman_participant_id',
		'watchtowerReaderParticipantId' => 'watchtower_reader_participant_id',
	) + self::PRAYER_FIELDS;
	private const PRAYER_FIELDS              = array(
		'openingPrayerParticipantId' => 'opening_prayer_participant_id',
		'closingPrayerParticipantId' => 'closing_prayer_participant_id',
	);
	private const SPEAKER_LABEL              = 'Public talk speaker';
	private const HOST_LABEL                 = 'Hospitality host';
	/** A weekend with a public talk and the Watchtower study: what a row without a kind is. */
	public const TALK = 'talk';

	/**
	 * A weekend whose programme comes by livestream from the branch office
	 * (since plugin 0.1.337). It is a row of public talks, so that its date is
	 * taken, but nobody speaks, chairs, conducts or reads: two brothers pray.
	 */
	public const LIVESTREAM = 'livestream';

	/** What a livestream is called when it has no title and no special event names it. */
	public const LIVESTREAM_TITLE = 'Programme from the branch office';

	/** Why an app or page that shows a livestream as a talk cannot change it. */
	public const LIVESTREAM_HAS_PRAYERS_ONLY = 'That weekend has a branch programme, with only an opening and a closing prayer. Change it in WordPress or in the web app, or update this app.';

	/** The names of a talk that can wait to be published: as draft_roles keeps them, in its order, and as the consoles and apps call them. */
	private const DRAFT_ROLES = array(
		'speaker'           => 'speaker',
		'chairman'          => 'chairman',
		'watchtower_reader' => 'watchtowerReader',
		'hospitality_host'  => 'host',
		'opening_prayer'    => 'openingPrayer',
		'closing_prayer'    => 'closingPrayer',
	);
	/** Most talks that may wait to be published in the months asked for. */
	private const MAX_DRAFTS = 2000;
	/** At most this many groups may be named for one talk's hospitality (the column holds 255 characters). */
	public const MAX_HOSPITALITY_GROUPS = 40;

	/**
	 * Whether visiting speakers are sent invitation links to confirm their talk.
	 *
	 * Off: speakers are entered by hand in WordPress or on an administrator
	 * phone, and nothing is emailed to them. The invitation, confirmation and
	 * media workflow stays in place behind this switch.
	 */
	public static function speaker_invites_enabled(): bool {
		return true === apply_filters( 'clm_overseer_speaker_invites_enabled', false );
	}

	/**
	 * Whether a row is a livestream from the branch office and not a talk.
	 *
	 * @param array<string,mixed> $row Talk row, or the values of one.
	 */
	public static function is_livestream( array $row ): bool {
		return self::LIVESTREAM === ( $row['kind'] ?? self::TALK );
	}

	/**
	 * What a livestream is called.
	 *
	 * @param array<string,mixed> $row Talk row.
	 */
	private static function livestream_title( array $row ): string {
		$title = trim( (string) ( $row['title'] ?? '' ) );
		return '' === $title ? self::LIVESTREAM_TITLE : $title;
	}

	/**
	 * Which of these dates have a livestream instead of a talk and the
	 * Watchtower study.
	 *
	 * @param string[] $dates       Dates (Y-m-d).
	 * @param bool     $with_drafts Whether one that waits to be published counts.
	 * @return array<string,true>
	 * @throws \RuntimeException When the talks cannot be read safely.
	 */
	public static function livestream_dates( array $dates, bool $with_drafts = false ): array {
		global $wpdb;
		$dates = array_values( array_unique( array_map( 'strval', $dates ) ) );
		$out   = array();
		foreach ( array_chunk( $dates, 500 ) as $chunk ) {
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT date,kind,draft_roles FROM %i WHERE kind = %s AND status <> 'cancelled' AND date IN (" . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only placeholders are joined.
					...array( Tables::name( 'public_talks' ), self::LIVESTREAM, ...$chunk )
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'The branch programmes could not be read safely.' );
			}
			foreach ( $rows as $row ) {
				if ( self::is_livestream( $row ) && ( $with_drafts || ! self::role_waits( $row, 'speaker' ) ) ) {
					$out[ (string) $row['date'] ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * The name of somebody joined to a talk row, or null for nobody.
	 *
	 * @param array<string,mixed> $row  Talk row with the joined names.
	 * @param string              $role chairman, watchtower_reader, opening_prayer or closing_prayer.
	 */
	private static function joined_name( array $row, string $role ): ?string {
		$name = trim( (string) ( $row[ $role . '_first_name' ] ?? '' ) . ' ' . (string) ( $row[ $role . '_last_name' ] ?? '' ) );
		return '' === $name ? null : $name;
	}

	/**
	 * Whether one name of a talk waits to be published. An empty place does not,
	 * except the speaker's, which stands for the talk itself.
	 *
	 * @param array<string,mixed> $row  Talk row with draft_roles, and with the names if they are at hand.
	 * @param string              $role speaker, chairman, watchtower_reader, hospitality_host, opening_prayer or closing_prayer.
	 */
	public static function role_waits( array $row, string $role ): bool {
		return in_array( $role, explode( ',', (string) ( $row['draft_roles'] ?? '' ) ), true )
			&& ( 'speaker' === $role || ! array_key_exists( $role . '_participant_id', $row ) || '' !== (string) $row[ $role . '_participant_id' ] );
	}

	/**
	 * Which names of a talk wait to be published, as the consoles and apps call them.
	 *
	 * @param array<string,mixed> $row Talk row with draft_roles.
	 * @return list<string> Of speaker, chairman, watchtowerReader, host, openingPrayer and closingPrayer.
	 */
	private static function draft_role_names( array $row ): array {
		return array_values( array_filter( self::DRAFT_ROLES, static fn( string $role ): bool => self::role_waits( $row, $role ), ARRAY_FILTER_USE_KEY ) );
	}

	/**
	 * Whether nothing of a talk is published, so that for publishers it does not
	 * exist: the talk itself waits, and so does everyone chosen for it.
	 *
	 * @param array<string,mixed> $row Talk row with draft_roles, the ids of its chairman, its reader and the brothers who pray, and its host as hospitality_host_participant_id.
	 */
	public static function is_hidden_from_publishers( array $row ): bool {
		if ( ! self::role_waits( $row, 'speaker' ) ) {
			return false;
		}
		if ( self::is_livestream( $row ) ) {
			// Its prayers alone would say that there is no talk that day.
			return true;
		}
		foreach ( array_diff( array_keys( self::DRAFT_ROLES ), array( 'speaker' ) ) as $role ) {
			if ( '' !== (string) ( $row[ $role . '_participant_id' ] ?? '' ) && ! self::role_waits( $row, $role ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A talk as publishers see it: without what waits to be published.
	 *
	 * @param array<string,mixed> $row Talk row with the joined names.
	 * @return array<string,mixed>
	 */
	private static function without_drafts( array $row ): array {
		if ( self::role_waits( $row, 'speaker' ) ) {
			$row = array_merge(
				$row,
				array(
					'talk_number'               => null,
					'title'                     => '',
					'song_number'               => null,
					'outline_id'                => null,
					'custom_outline'            => 0,
					'has_media'                 => 0,
					'hospitality'               => 0,
					'speaker_participant_id'    => null,
					'linked_speaker_first_name' => '',
					'linked_speaker_last_name'  => '',
					'speaker_payload_encrypted' => null,
					'speaker_name'              => '',
					'speaker_congregation'      => '',
				)
			);
		}
		foreach ( array( 'chairman', 'watchtower_reader', 'opening_prayer', 'closing_prayer' ) as $role ) {
			if ( self::role_waits( $row, $role ) ) {
				$row = array_merge( $row, array_fill_keys( array( $role . '_participant_id', $role . '_first_name', $role . '_last_name' ), null ) );
			}
		}
		return $row;
	}

	/**
	 * Which names of a talk wait after a save.
	 *
	 * Somebody new waits when the talk's month is not published, when he comes in
	 * place of a name that waits, or when auto-fill chose him as the speaker.
	 * Whoever stays, stays as he was, also on another date, and so does a talk
	 * that only loses its speaker.
	 *
	 * @param array<string,mixed>|null $before    The talk before, with its host as hospitality_host_participant_id; null for a new one.
	 * @param array<string,mixed>      $after     The talk as it is saved now, with its host.
	 * @param bool                     $auto_fill Whether auto-fill saves it.
	 * @return string For draft_roles.
	 */
	private static function next_draft_roles( ?array $before, array $after, bool $auto_fill ): string {
		$month = Schedule_Drafts::month_of( (string) $after['date'] );
		$roles = array();
		foreach ( array_keys( self::DRAFT_ROLES ) as $role ) {
			$now    = (string) ( $after[ $role . '_participant_id' ] ?? '' );
			$waited = null !== $before && self::role_waits( $before, $role )
				// A livestream does not wait because auto-fill had chosen a speaker there, nor the other way round.
				&& ( 'speaker' !== $role || self::is_livestream( $before ) === self::is_livestream( $after ) || Schedule_Drafts::waits( Schedule_Drafts::PUBLIC_TALKS, $month, false ) );
			// Nobody sees a livestream that waits, so nobody is told of its prayers either.
			$waited  = $waited || ( 'speaker' !== $role && self::is_livestream( $after ) && in_array( 'speaker', $roles, true ) );
			$changed = null === $before || ( 'speaker' === $role ? ! in_array( self::speaker_key( $after ), array( '', self::speaker_key( $before ) ), true ) : (string) ( $before[ $role . '_participant_id' ] ?? '' ) !== $now );
			if ( 'speaker' !== $role && '' === $now ) {
				continue;
			}
			if ( $waited || ( $changed && Schedule_Drafts::waits( Schedule_Drafts::PUBLIC_TALKS, $month, $auto_fill && 'speaker' === $role ) ) ) {
				$roles[] = $role;
			}
		}
		return implode( ',', $roles );
	}

	/**
	 * Who speaks: a visitor by his name, so that another e-mail address or
	 * congregation does not make him somebody else.
	 *
	 * @param array<string,mixed> $row Talk row.
	 * @return string Empty when nobody is chosen.
	 */
	private static function speaker_key( array $row ): string {
		$id = 1 === (int) ( $row['is_local'] ?? 0 ) ? (string) ( $row['speaker_participant_id'] ?? '' ) : '';
		return '' === $id ? trim( self::stored_speaker_name( $row ) ) : 'participant:' . $id;
	}

	/**
	 * Which names of a talk wait when the migration import writes it: as if they
	 * were chosen by hand.
	 *
	 * @param array<string,mixed>      $after  The talk as it is imported, with its id.
	 * @param array<string,mixed>|null $before The talk it replaces, or null.
	 * @return string For draft_roles.
	 */
	public static function imported_draft_roles( array $after, ?array $before ): string {
		if ( null === $before ) {
			return self::next_draft_roles( null, $after, false );
		}
		$host = array( 'hospitality_host_participant_id' => Public_Talk_Hospitality::host_participant_id( (string) $after['id'] ) );
		return self::next_draft_roles( $host + $before, $host + $after + $before, false );
	}

	/**
	 * The names of the weekend meetings that wait to be published, with the
	 * brothers chosen to conduct for one week. For Schedule_Drafts, which checks
	 * who asks.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @return array<int,array<string,mixed>>
	 * @phpstan-return list<Pick>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	public static function draft_picks( string $from_month, string $to_month ): array {
		$talks    = self::waiting_talks( $from_month, $to_month );
		$not_held = Weekend_Meetings::talks_not_held( $talks );
		$picks    = array();
		$losing   = Watchtower_Conductors::replaced_on( array_column( array_filter( $talks, array( self::class, 'is_livestream' ) ), 'date' ) );
		foreach ( $talks as $row ) {
			$id   = (string) $row['id'];
			$date = (string) $row['date'];
			foreach ( array_keys( self::DRAFT_ROLES ) as $role ) {
				if ( ! self::role_waits( $row, $role ) ) {
					continue;
				}
				$info    = self::role_info( $role, $row );
				$visitor = 'speaker' === $role && 1 !== (int) $row['is_local'];
				$stream  = 'speaker' === $role && self::is_livestream( $row );
				$name    = match ( $role ) {
					'speaker'          => $stream ? self::livestream_title( $row ) : (string) self::speaker_name_from_row( $row ),
					'hospitality_host' => trim( (string) $row['host_first_name'] . ' ' . (string) $row['host_last_name'] ),
					default            => trim( (string) $row[ $role . '_first_name' ] . ' ' . (string) $row[ $role . '_last_name' ] ),
				};
				$picks[] = array(
					'key'           => $id . ':' . $role,
					'month'         => Schedule_Drafts::month_of( $date ),
					'date'          => $date,
					'held'          => ! self::part_not_held( $info[0], $not_held[ $id ] ?? null ),
					// Away dates count on the weekend meeting's own day only, as in available_for_talk().
					'meeting'       => self::is_weekend_date( $date ) ? 'weekend' : '',
					'participantId' => $visitor ? '' : (string) ( $row[ $role . '_participant_id' ] ?? '' ),
					// The talk waits, also before somebody is chosen to give it.
					'name'          => '' === $name && 'speaker' === $role ? 'No speaker yet' : $name,
					'label'         => $stream ? 'Branch programme' : ( $visitor ? 'Public talk' : $info[0] ),
					'context'       => $stream ? (string) ( $losing[ $date ]['context'] ?? '' ) : $info[1],
					'changedAt'     => (string) ( empty( $row['updated_at'] ) ? $row['created_at'] : $row['updated_at'] ),
				) + ( $stream ? $losing[ $date ] ?? array() : array() );
			}
		}
		return array_merge( $picks, Watchtower_Conductors::draft_picks( $from_month, $to_month ) );
	}

	/**
	 * Let everyone see the names of a month's weekend meetings that wait.
	 * Schedule_Drafts::publish() calls it under its locks and sends the notices
	 * it returns.
	 *
	 * The version of a talk stays: an edit screen that is open may still be saved.
	 *
	 * @param string $month Month (YYYY-MM).
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string,context?:string}>
	 * @throws \RuntimeException When the names cannot be read or saved safely.
	 */
	public static function publish_drafts( string $month ): array {
		global $wpdb;
		$rows       = self::waiting_talks( $month, $month, true );
		$conductors = Watchtower_Conductors::ids_on( array_column( array_filter( $rows, array( self::class, 'is_livestream' ) ), 'date' ) );
		$events     = Watchtower_Conductors::publish_drafts( $month );
		$told       = array_column( $events, 'occurrenceDate' );
		foreach ( $rows as $row ) {
			$id = (string) $row['id'];
			Db::assert_write( $wpdb->update( Tables::name( 'public_talks' ), array( 'draft_roles' => '' ), array( 'id' => $id ), array( '%s' ), array( '%s' ) ), 'The public talks could not be published.' );
			array_push( $events, ...self::events_for_held_talk( $id, self::talk_notification_events( $row, array_merge( $row, array( 'draft_roles' => '' ) ) ) ) );
		}
		array_push( $events, ...Watchtower_Conductors::events_since( array_diff_key( $conductors, array_flip( $told ) ) ) );
		return $events;
	}

	/**
	 * Who conducts now on the dates of a livestream that is saved, changed or
	 * deleted: with it nobody does, and without it somebody does again.
	 *
	 * @param array<string,mixed>|null $before Row as it is now, or null.
	 * @param array<string,mixed>|null $after  Row as it will be, or null.
	 * @return array<string,string> For tell_conductors(), after the write.
	 */
	private static function conductors_beside_livestream( ?array $before, ?array $after ): array {
		$dates = array();
		foreach ( array_filter( array( $before, $after ) ) as $row ) {
			if ( self::is_livestream( $row ) ) {
				$dates[] = (string) $row['date'];
			}
		}
		return Watchtower_Conductors::ids_on( $dates );
	}

	/**
	 * Tell the Watchtower conductor that he has no part that day, or that he
	 * has one again.
	 *
	 * @param array<string,string> $conductors conductors_beside_livestream().
	 */
	private static function tell_conductors( array $conductors ): void {
		Notifications::queue_assignment_events( Watchtower_Conductors::events_since( $conductors ) );
	}

	/**
	 * The talks of some months with a name that waits to be published. Not the
	 * cancelled ones: Publish does not list them, so nobody sees them after it,
	 * and they wait again when they are planned again. A talk belongs to the
	 * month of its week's Monday.
	 *
	 * @param string $from_month First month (YYYY-MM).
	 * @param string $to_month   Last month (YYYY-MM).
	 * @param bool   $for_update Whether to lock them, inside a transaction. Then only the ids of the people come along.
	 * @return list<array<string,mixed>> With the host as hospitality_host_participant_id.
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function waiting_talks( string $from_month, string $to_month, bool $for_update = false ): array {
		global $wpdb;
		$tables = array( Tables::name( 'public_talks' ), Tables::name( 'public_talk_hosts' ) );
		$select = 'SELECT t.*, h.participant_id AS hospitality_host_participant_id';
		$from   = ' FROM %i t LEFT JOIN %i h ON h.talk_id = t.id';
		if ( ! $for_update ) {
			$tables  = array( ...$tables, ...array_fill( 0, 6, Tables::name( 'participants' ) ) );
			$select .= ', speaker.first_name AS linked_speaker_first_name, speaker.last_name AS linked_speaker_last_name,
				chairman.first_name AS chairman_first_name, chairman.last_name AS chairman_last_name,
				reader.first_name AS watchtower_reader_first_name, reader.last_name AS watchtower_reader_last_name,
				opening.first_name AS opening_prayer_first_name, opening.last_name AS opening_prayer_last_name,
				closing.first_name AS closing_prayer_first_name, closing.last_name AS closing_prayer_last_name,
				host.first_name AS host_first_name, host.last_name AS host_last_name';
			$from   .= ' LEFT JOIN %i speaker ON speaker.id = t.speaker_participant_id
				LEFT JOIN %i chairman ON chairman.id = t.chairman_participant_id
				LEFT JOIN %i reader ON reader.id = t.watchtower_reader_participant_id
				LEFT JOIN %i opening ON opening.id = t.opening_prayer_participant_id
				LEFT JOIN %i closing ON closing.id = t.closing_prayer_participant_id
				LEFT JOIN %i host ON host.id = h.participant_id';
		}
		$last = ( new \DateTimeImmutable( $to_month . '-01', new \DateTimeZone( 'UTC' ) ) )->modify( 'last day of this month' )->modify( '+6 days' )->format( 'Y-m-d' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One table for each %i of the chosen clauses.
			$wpdb->prepare(
				$select . $from . " WHERE t.draft_roles <> '' AND t.status <> 'cancelled' AND t.date BETWEEN %s AND %s ORDER BY t.date, t.created_at, t.id LIMIT %d" . ( $for_update ? ' FOR UPDATE' : '' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed clauses chosen above.
				...array( ...$tables, $from_month . '-01', $last, self::MAX_DRAFTS + 1 )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_DRAFTS ) {
			throw new \RuntimeException( 'The public talks that wait to be published could not be read safely.' );
		}
		return array_values(
			array_filter(
				$rows,
				static function ( array $row ) use ( $from_month, $to_month ): bool {
					$month = Schedule_Drafts::month_of( (string) $row['date'] );
					return $month >= $from_month && $month <= $to_month;
				}
			)
		);
	}

	/**
	 * Which of these talk dates have no weekend meeting, because an event cancels it.
	 *
	 * A talk on such a date is kept, so that it can be moved, but it does not
	 * take place: nobody is reminded of it and nobody can offer hospitality for
	 * it. Only the weekend meeting's own date counts, so a talk put on another
	 * day of that week still goes ahead.
	 *
	 * @param string[] $dates Talk dates (Y-m-d).
	 * @return array<string,true> The dates without a weekend meeting.
	 * @throws \RuntimeException When the calendar cannot be read safely.
	 */
	public static function dates_without_meeting( array $dates ): array {
		$cancelled = array_filter( Weekend_Meetings::states( $dates ), static fn( array $state ): bool => true === $state['weekendCancelled'] );
		return array_fill_keys( array_map( 'strval', array_keys( $cancelled ) ), true );
	}

	/**
	 * The planned talks after today, in a range, whose weekend meeting an event
	 * cancels, or for which the circuit overseer speaks: for Events, before it
	 * changes or deletes an event.
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 * @return array<string,string> Weekend_Meetings::talks_not_held() of the talks; none when they cannot be read, as the event is saved all the same.
	 */
	public static function coming_talks_not_held( string $from, string $to ): array {
		global $wpdb;
		try {
			Db::clear_error();
			$talks = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,date FROM %i WHERE status <> 'cancelled' AND date > %s AND date BETWEEN %s AND %s ORDER BY date,id LIMIT 1000",
					Tables::name( 'public_talks' ),
					Input::today(),
					$from,
					$to
				),
				ARRAY_A
			);
			return Db::has_error() || ! is_array( $talks ) ? array() : Weekend_Meetings::talks_not_held( $talks );
		} catch ( \Throwable ) {
			return array();
		}
	}

	/**
	 * Tell the people of the talks that are held again that they have their part:
	 * events_for_held_talk() kept it from them.
	 *
	 * @param array<string,string> $before coming_talks_not_held() before the event changed.
	 */
	public static function announce_held_again( array $before ): void {
		global $wpdb;
		if ( array() === $before ) {
			return;
		}
		try {
			$args = array_merge( array( Tables::name( 'public_talks' ), Tables::name( 'public_talk_hosts' ) ), array_map( 'strval', array_keys( $before ) ) );
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.*, h.participant_id AS hospitality_host_participant_id FROM %i t LEFT JOIN %i h ON h.talk_id = t.id
					 WHERE t.status <> 'cancelled' AND t.id IN (" . implode( ',', array_fill( 0, count( $before ), '%s' ) ) . ') ORDER BY t.date, t.id', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only placeholders are joined.
					...$args
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				do_action( 'clm_overseer_internal_error', 'notifications_record', 'held_again_failed' );
				return;
			}
			$after  = Weekend_Meetings::talks_not_held( $rows );
			$events = array();
			foreach ( $rows as $row ) {
				$talk_id = (string) $row['id'];
				// Cancelled before and a visit now: the chairman and the reader have
				// their parts again, the speaker and the host do not.
				foreach ( self::talk_notification_events( null, $row ) as $event ) {
					if ( self::part_not_held( $event['label'], $before[ $talk_id ] ?? null ) && ! self::part_not_held( $event['label'], $after[ $talk_id ] ?? null ) ) {
						$events[] = $event;
					}
				}
			}
			Notifications::queue_assignment_events( $events );
		} catch ( \Throwable ) {
			// The event is saved, and each part is in the schedule again.
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'held_again_failed' );
		}
	}

	/**
	 * The speaker's name as a talk row has it, for a visiting speaker.
	 *
	 * @param array<string,mixed> $row Talk row with its private columns.
	 * @return string The name, or '' when it cannot be read.
	 */
	public static function stored_speaker_name( array $row ): string {
		try {
			return (string) ( self::private_from_row( $row )['speakerName'] ?? '' );
		} catch ( \Throwable ) {
			return '';
		}
	}

	/**
	 * Mark each talk whose weekend meeting an event cancels, or on which the
	 * circuit overseer speaks, for whoever manages the talks: it has to be moved.
	 * The talk itself keeps its status.
	 *
	 * @param list<array<string,mixed>> $talks Talks with a date.
	 * @return list<array<string,mixed>> The same talks with `weekendCancelled` and `displacedByVisit`.
	 * @throws \RuntimeException When the calendar cannot be read safely.
	 */
	public static function with_weekend_state( array $talks ): array {
		$dates   = array_map( static fn( array $talk ): string => (string) $talk['date'], $talks );
		$without = self::dates_without_meeting( $dates );
		$visits  = Weekend_Meetings::visits( $dates, true );
		return array_map(
			static fn( array $talk ): array => $talk + array(
				'weekendCancelled' => isset( $without[ (string) $talk['date'] ] ),
				'displacedByVisit' => Weekend_Meetings::displaces( $visits[ (string) $talk['date'] ] ?? null, $talk ),
			),
			$talks
		);
	}

	/**
	 * Whether the person of one part has nothing to do, as Weekend_Meetings says
	 * for the talk.
	 *
	 * @param string      $label Part label of talk_notification_events().
	 * @param string|null $parts One Weekend_Meetings::talks_not_held() entry.
	 */
	private static function part_not_held( string $label, ?string $parts ): bool {
		return Weekend_Meetings::WHOLE_MEETING === $parts
			|| ( Weekend_Meetings::SPEAKER_ONLY === $parts && in_array( $label, array( self::SPEAKER_LABEL, self::HOST_LABEL ), true ) );
	}

	/**
	 * List public talks visible to an authorized overseer.
	 *
	 * @return array<int,array<string,mixed>> Shaped public-talk records.
	 * @throws \RuntimeException When public-talk storage cannot be read safely.
	 */
	public static function list(): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$table        = Tables::name( 'public_talks' );
		$participants = Tables::name( 'participants' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.*, speaker.first_name AS linked_speaker_first_name, speaker.last_name AS linked_speaker_last_name,
					chairman.first_name AS chairman_first_name, chairman.last_name AS chairman_last_name,
					reader.first_name AS watchtower_reader_first_name, reader.last_name AS watchtower_reader_last_name,
					opening.first_name AS opening_prayer_first_name, opening.last_name AS opening_prayer_last_name,
					closing.first_name AS closing_prayer_first_name, closing.last_name AS closing_prayer_last_name
				 FROM %i t
				 LEFT JOIN %i speaker ON speaker.id = t.speaker_participant_id
				 LEFT JOIN %i chairman ON chairman.id = t.chairman_participant_id
				 LEFT JOIN %i reader ON reader.id = t.watchtower_reader_participant_id
				 LEFT JOIN %i opening ON opening.id = t.opening_prayer_participant_id
				 LEFT JOIN %i closing ON closing.id = t.closing_prayer_participant_id
				 ORDER BY t.date DESC, t.created_at DESC, t.id DESC LIMIT 2000',
				$table,
				$participants,
				$participants,
				$participants,
				$participants,
				$participants
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Public talks could not be read safely.' );
		}
		$rows  = array_reverse( $rows );
		$talks = self::with_weekend_state( array_map( array( self::class, 'shape' ), $rows ) );
		// Who hosts each visiting speaker, and which groups may offer, for the administrators' list.
		$hosts   = Public_Talk_Hospitality::hosts_by_talk( array_map( static fn( array $talk ): string => (string) $talk['id'], $talks ), true );
		$choices = array_filter( $talks, static fn( array $talk ): bool => array() !== $talk['hospitalityGroupIds'] )
			? Groups::labels_and_choices()['choices']
			: array();
		return array_map(
			static fn( array $talk ): array => $talk + array(
				'hospitalityHost'   => isset( $hosts[ (string) $talk['id'] ] ) ? $hosts[ (string) $talk['id'] ]['name'] : null,
				'hospitalityHostId' => isset( $hosts[ (string) $talk['id'] ] ) ? $hosts[ (string) $talk['id'] ]['participantId'] : null,
				'hospitalityGroups' => array_column(
					Public_Talk_Hospitality::active_groups( implode( ',', $talk['hospitalityGroupIds'] ), $choices ),
					'label'
				),
			),
			$talks
		);
	}

	/**
	 * Public talks from one date to another, both included, soonest first.
	 *
	 * The printed schedule reads these, with the same capability and the same
	 * shape as list(), but only the dates it prints.
	 *
	 * @param string $from First date (Y-m-d), inclusive.
	 * @param string $to   Last date (Y-m-d), inclusive.
	 * @return list<array<string,mixed>> Shaped public-talk records.
	 * @throws Domain_Error When the dates are invalid or access is denied.
	 * @throws \RuntimeException When the talks cannot be read safely.
	 */
	public static function between( string $from, string $to ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$from = (string) Input::date( $from, 'from' );
		$to   = (string) Input::date( $to, 'to' );
		if ( $to < $from ) {
			throw new Domain_Error( 'The last date must not be before the first.', 400, 'invalid_period' );
		}
		$participants = Tables::name( 'participants' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.*, speaker.first_name AS linked_speaker_first_name, speaker.last_name AS linked_speaker_last_name,
					chairman.first_name AS chairman_first_name, chairman.last_name AS chairman_last_name,
					reader.first_name AS watchtower_reader_first_name, reader.last_name AS watchtower_reader_last_name,
					opening.first_name AS opening_prayer_first_name, opening.last_name AS opening_prayer_last_name,
					closing.first_name AS closing_prayer_first_name, closing.last_name AS closing_prayer_last_name
				 FROM %i t
				 LEFT JOIN %i speaker ON speaker.id = t.speaker_participant_id
				 LEFT JOIN %i chairman ON chairman.id = t.chairman_participant_id
				 LEFT JOIN %i reader ON reader.id = t.watchtower_reader_participant_id
				 LEFT JOIN %i opening ON opening.id = t.opening_prayer_participant_id
				 LEFT JOIN %i closing ON closing.id = t.closing_prayer_participant_id
				 WHERE t.date BETWEEN %s AND %s
				 ORDER BY t.date ASC, t.created_at ASC, t.id ASC LIMIT 401',
				Tables::name( 'public_talks' ),
				$participants,
				$participants,
				$participants,
				$participants,
				$participants,
				$from,
				$to
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Public talks could not be read safely.' );
		}
		if ( count( $rows ) > 400 ) {
			throw new Domain_Error( 'There are too many public talks in these months for one schedule.', 413, 'too_many_talks' );
		}
		return array_values( array_map( array( self::class, 'shape' ), $rows ) );
	}

	/**
	 * Get one public talk.
	 *
	 * @param string $id Public-talk identifier.
	 * @return array<string,mixed> Shaped public-talk record.
	 */
	public static function get( string $id ): array {
		Security::require_cap( 'clm_manage_public_talks' );
		$talk  = self::with_weekend_state( array( self::shape( self::row( $id ) ) ) )[0];
		$hosts = Public_Talk_Hospitality::hosts_by_talk( array( (string) $talk['id'] ), true );
		$host  = $hosts[ (string) $talk['id'] ] ?? null;
		return $talk + array(
			'hospitalityHost'   => null === $host ? null : $host['name'],
			'hospitalityHostId' => null === $host ? null : $host['participantId'],
		);
	}

	/**
	 * Return privacy-minimized candidates for the two internal weekend duties.
	 *
	 * Candidate output is only a convenience for the authenticated selector. The
	 * same rules are rechecked from locked participant rows when the talk is saved.
	 *
	 * @param string|null $date    Optional weekend date used to apply membership and away-period rules.
	 * @param string|null $talk_id Current talk to exclude while editing.
	 * The active groups a visiting talk's hospitality can be limited to come
	 * with them (hospitalityGroups), as they don't depend on the date.
	 *
	 * @return array{localSpeakers:list<array<string,mixed>>,sundayChairmen:list<array<string,mixed>>,watchtowerReaders:list<array<string,mixed>>,weekendPrayers:list<array<string,mixed>>,hospitalityHosts:list<array<string,mixed>>,hospitalityGroups:list<array{id:int,label:string}>} Candidate projections.
	 * @throws \RuntimeException When the bounded candidate set cannot be read or decrypted safely.
	 */
	public static function assignment_candidates( ?string $date = null, ?string $talk_id = null ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$date       = null === $date || '' === trim( $date ) ? null : Input::date( $date, 'date' );
		$talk_id    = null === $talk_id || '' === trim( $talk_id ) ? null : Input::id( $talk_id, 'talkId' );
		$empty      = array(
			'localSpeakers'     => array(),
			'sundayChairmen'    => array(),
			'watchtowerReaders' => array(),
			'weekendPrayers'    => array(),
			'hospitalityHosts'  => array(),
			'hospitalityGroups' => array(),
		);
		$is_weekend = null === $date || self::is_weekend_date( $date );
		$groups     = Security::current_user_groups();
		if ( array() === $groups ) {
			return $empty;
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, 'clm_manage_public_talks' );
		}

		$in   = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args = array_merge( array( Tables::name( 'participants' ), Tables::name( 'groups' ) ), $groups );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN list contains generated %d placeholders and values remain prepare arguments.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id,p.group_id,p.first_name,p.last_name,p.gender,p.active,
					p.is_approved_sunday_chairman,p.is_approved_watchtower_reader,
					p.is_approved_prayer,p.is_excluded_from_meeting_parts,
					p.is_elder,p.is_ministerial_servant,p.join_date,p.leave_date,
					p.away_periods,p.private_payload_encrypted,g.label AS group_label FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id
				 WHERE p.active = 1 AND p.group_id IN ($in)
				 ORDER BY p.last_name, p.first_name, p.id LIMIT 2001",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Public-talk assignment candidates could not be loaded safely.' );
		}
		if ( count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'The public-talk assignment candidate set is too large.' );
		}

		$out                      = $empty;
		$out['hospitalityGroups'] = Groups::labels_and_choices()['choices'];
		if ( null !== $talk_id ) {
			self::talk_assignment_context( $talk_id );
		}
		// He is listed with a note, so that nobody wonders where he is.
		$conductor     = null !== $date && $is_weekend ? ( Watchtower_Conductors::for_dates( array( $date ), false, true )[ $date ]['participantId'] ?? null ) : null;
		$speaking_away = null === $date ? array() : array_fill_keys( Public_Talk_Away::participant_ids_on( $date ), true );
		$reserved      = null === $date
			? array()
			: array_fill_keys( self::same_date_duty_participant_ids( $date, $talk_id, false ), true ) + $speaking_away;
		// A brother on that Sunday's support roster may still take a talk duty;
		// he is listed with a note so the support roster can be changed.
		$on_support = null !== $date && $is_weekend
			? array_fill_keys( Support_Roster::participant_ids_for_sunday_date( $date ), true )
			: array();
		$history    = null !== $date ? self::weekend_recency_history( $date, $talk_id ) : array(
			'lastAssigned'     => array(),
			'roleLastAssigned' => array(),
			'recentCount'      => array(),
		);
		$sort_names = array();
		$today      = Input::today();
		foreach ( $rows as $row ) {
			// Without a date (the console's Add talk dialog before one is chosen),
			// offer only current publishers: someone past their last day (inclusive,
			// site time) takes no new duty. A dated call applies the date's own rule.
			if ( null === $date && ! empty( $row['leave_date'] ) && (string) $row['leave_date'] < $today ) {
				continue;
			}
			$participant_id                = (string) $row['id'];
			$sort_names[ $participant_id ] = array(
				'last'  => (string) ( $row['last_name'] ?? '' ),
				'first' => (string) ( $row['first_name'] ?? '' ),
			);
			$rules                         = null !== $date && $is_weekend ? Participants::rules_row( $row ) : $row;
			$projection                    = self::candidate_projection( $row ) + array( 'onSupportRoster' => isset( $on_support[ (string) $row['id'] ] ) );
			$last_assigned                 = $history['lastAssigned'][ $participant_id ] ?? null;
			$recent_count                  = (int) ( $history['recentCount'][ $participant_id ] ?? 0 );
			if ( ! isset( $reserved[ $participant_id ] ) && self::eligible_local_speaker( $rules, $date, $is_weekend ) ) {
				// He may do both; the choosers only say so. A key of its own, as
				// published apps take conductsWatchtower for "cannot be chosen".
				$out['localSpeakers'][] = array_merge(
					$projection,
					array(
						'lastAssignedDate'       => $last_assigned,
						'lastAssignedForRole'    => $history['roleLastAssigned'][ $participant_id . '|speaker' ] ?? null,
						'recentCount'            => $recent_count,
						'alsoConductsWatchtower' => $participant_id === $conductor,
					)
				);
			}
			if ( $is_weekend && ! isset( $reserved[ $participant_id ] ) && self::eligible_internal_assignment( $rules, 'chairman', $date ) ) {
				$out['sundayChairmen'][] = array_merge(
					$projection,
					array(
						'lastAssignedDate'    => $last_assigned,
						'lastAssignedForRole' => $history['roleLastAssigned'][ $participant_id . '|chairman' ] ?? null,
						'recentCount'         => $recent_count,
						'conductsWatchtower'  => $participant_id === $conductor,
					)
				);
			}
			if ( $is_weekend && ! isset( $reserved[ $participant_id ] ) && self::eligible_internal_assignment( $rules, 'watchtower_reader', $date ) ) {
				$out['watchtowerReaders'][] = array_merge(
					$projection,
					array(
						'lastAssignedDate'    => $last_assigned,
						'lastAssignedForRole' => $history['roleLastAssigned'][ $participant_id . '|watchtower_reader' ] ?? null,
						'recentCount'         => $recent_count,
						'conductsWatchtower'  => $participant_id === $conductor,
					)
				);
			}
			if ( $is_weekend && ! isset( $reserved[ $participant_id ] ) && self::eligible_internal_assignment( $rules, 'opening_prayer', $date ) ) {
				$out['weekendPrayers'][] = array_merge(
					$projection,
					array(
						'lastAssignedDate'    => $last_assigned,
						'lastAssignedForRole' => $history['roleLastAssigned'][ $participant_id . '|prayer' ] ?? null,
						'recentCount'         => $recent_count,
					)
				);
			}
			// A brother with another duty that day may still host; one speaking elsewhere may not.
			if ( ! isset( $speaking_away[ $participant_id ] ) && self::available_for_talk( $rules, $date, $is_weekend ) ) {
				$out['hospitalityHosts'][] = self::candidate_projection(
					$row,
					$last_assigned,
					$history['roleLastAssigned'][ $participant_id . '|hospitality' ] ?? null,
					$recent_count
				);
			}
		}
		foreach ( array( 'localSpeakers', 'sundayChairmen', 'watchtowerReaders', 'weekendPrayers', 'hospitalityHosts' ) as $pool_key ) {
			usort(
				$out[ $pool_key ],
				static fn( array $left, array $right ): int => self::compare_weekend_candidates( $left, $right, $sort_names )
			);
		}
		return $out;
	}

	/**
	 * Read the non-private assignment context for an edited talk.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @return array<string,mixed> Assignment context.
	 * @throws Domain_Error When the talk does not exist.
	 * @throws \RuntimeException When the authoritative read fails.
	 */
	private static function talk_assignment_context( string $talk_id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %s',
				Tables::name( 'public_talks' ),
				$talk_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The public-talk assignment context could not be loaded safely.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Public talk not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Keep to what a row of its kind has. A livestream has a title, notes and
	 * the two prayers, and everything of a talk falls away; a talk has no prayers.
	 *
	 * @param array<string,mixed>      $input   API input.
	 * @param array<string,mixed>      $data    Column values for the write.
	 * @param array<string,mixed>|null $current Locked current row, or null for a new one.
	 * @throws Domain_Error When a page or app that does not know of the livestream gives it a speaker, chairman or reader.
	 */
	private static function settle_kind( array &$input, array &$data, ?array $current ): void {
		$was = null !== $current && self::is_livestream( $current );
		if ( $was && ! array_key_exists( 'kind', $data ) && '' !== implode( '', array_map( 'strval', array_intersect_key( $data, array_flip( array( 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id' ) ) ) ) ) . trim( (string) ( $input['speakerName'] ?? '' ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plugin-owned text; the exception is serialized as JSON.
			throw new Domain_Error( self::LIVESTREAM_HAS_PRAYERS_ONLY, 409, 'talk_assignment_conflict' );
		}
		if ( ! ( array_key_exists( 'kind', $data ) ? self::is_livestream( $data ) : $was ) ) {
			foreach ( self::PRAYER_FIELDS as $column ) {
				if ( $was || array_key_exists( $column, $data ) ) {
					$data[ $column ] = null;
				}
			}
			if ( $was ) {
				// The livestream's title is not the talk's.
				$data += array( 'title' => '' );
			}
			return;
		}
		$input = array(
			'speakerName'         => '',
			'speakerCongregation' => '',
			'speakerEmail'        => '',
			'hospitalityHostId'   => null,
		) + array_diff_key( $input, array_flip( array( 'speakerParticipantId', 'visitingSpeakerId', 'outlineId', 'customOutline', 'conductorParticipantId' ) ) );
		$data  = array_merge(
			$data,
			array(
				'kind'                             => self::LIVESTREAM,
				'talk_number'                      => null,
				'song_number'                      => null,
				'is_local'                         => 0,
				'speaker_participant_id'           => null,
				'chairman_participant_id'          => null,
				'watchtower_reader_participant_id' => null,
				'has_media'                        => 0,
				'hospitality'                      => 0,
				'hospitality_group_ids'            => '',
				'outline_id'                       => null,
				'custom_outline'                   => 0,
				'visiting_speaker_id'              => null,
			)
		);
		// Nobody is invited to it, and nobody confirms it.
		if ( in_array( (string) ( $data['status'] ?? $current['status'] ?? '' ), self::PUBLIC_STATUSES, true ) ) {
			$data['status'] = 'planned';
		}
		// The title of the talk that was there is not the livestream's. Nor is the name it got from the special event
		// of the date it had: a form sends that name along when only the date changes.
		$old_title = $was ? trim( (string) $current['title'] ) : '';
		$old_date  = $was ? (string) $current['date'] : '';
		$title     = trim( (string) ( $data['title'] ?? $old_title ) );
		$date      = (string) ( $data['date'] ?? $current['date'] ?? '' );
		if ( $was && $date !== $old_date && $title === $old_title && self::livestream_title_for( $old_date ) === $title ) {
			$title = '';
		}
		if ( '' === $title ) {
			$data['title'] = self::livestream_title_for( $date );
		}
	}

	/**
	 * What the special event of a date calls its livestream. Of several it is the shortest:
	 * the programme of that weekend, and not a campaign that goes on for weeks around it.
	 *
	 * @param string $date Date (Y-m-d).
	 */
	private static function livestream_title_for( string $date ): string {
		$title    = self::LIVESTREAM_TITLE;
		$shortest = PHP_INT_MAX;
		foreach ( Events::public_events_between( $date, $date ) as $event ) {
			$days = (int) round( ( strtotime( $event['endDate'] . ' UTC' ) - strtotime( $event['startDate'] . ' UTC' ) ) / DAY_IN_SECONDS );
			if ( $days < $shortest && ! in_array( $event['type'], array( 'circuit-visit', 'memorial' ), true ) && '' !== trim( $event['label'] ) ) {
				$title    = mb_substr( trim( $event['label'] ), 0, 200 );
				$shortest = $days;
			}
		}
		return $title;
	}

	/**
	 * Require the weekend meeting day, and two brothers for the two prayers.
	 *
	 * @param array<string,mixed> $state Complete database-style talk state.
	 * @param string              $date  Its date (Y-m-d).
	 * @throws Domain_Error When it is on another day, or one brother has both prayers.
	 */
	private static function assert_livestream_structure( array $state, string $date ): void {
		if ( ! self::is_weekend_date( $date ) ) {
			$weekend_day = Congregation_Profile::weekday_label( (string) Congregation_Profile::values()['weekendMeetingDay'] );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Profile weekday labels are allowlisted and the exception is serialized as JSON.
			throw new Domain_Error( sprintf( 'A branch programme can only be planned on the weekend meeting day, %s.', $weekend_day ), 409, 'talk_assignment_not_sunday' );
		}
		$opening = (string) ( $state['opening_prayer_participant_id'] ?? '' );
		if ( '' !== $opening && (string) ( $state['closing_prayer_participant_id'] ?? '' ) === $opening ) {
			throw new Domain_Error( 'Choose two different brothers for the opening and the closing prayer.', 409, 'talk_assignment_conflict' );
		}
	}

	/**
	 * Refuse a livestream on a date with a talk, and a talk on a date with a
	 * livestream: the congregation has one weekend programme that day.
	 *
	 * @param array<string,mixed>      $state   Complete database-style talk state as it will be.
	 * @param array<string,mixed>|null $current Stored talk, or null for a new one.
	 * @throws Domain_Error When the date is taken.
	 * @throws \RuntimeException When the talks cannot be read safely.
	 */
	private static function assert_one_programme( array $state, ?array $current ): void {
		global $wpdb;
		$livestream = self::is_livestream( $state );
		if ( 'cancelled' === (string) ( $state['status'] ?? '' ) ) {
			return;
		}
		if ( null !== $current && 'cancelled' !== (string) $current['status'] && (string) $current['date'] === (string) $state['date'] && self::is_livestream( $current ) === $livestream ) {
			return;
		}
		Db::clear_error();
		$others = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,kind FROM %i WHERE date = %s AND status <> 'cancelled' AND id <> %s ORDER BY id LIMIT 100 FOR UPDATE",
				Tables::name( 'public_talks' ),
				(string) $state['date'],
				(string) ( $current['id'] ?? '' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $others ) ) {
			throw new \RuntimeException( 'The other talks of that date could not be read safely.' );
		}
		if ( $livestream && array() !== $others ) {
			throw new Domain_Error( 'This date already has a public talk or a branch programme. Edit that one instead.', 409, 'talk_date_taken' );
		}
		if ( ! $livestream && array() !== array_filter( $others, array( self::class, 'is_livestream' ) ) ) {
			throw new Domain_Error( 'This date has a branch programme. Edit that one instead.', 409, 'talk_date_taken' );
		}
	}

	/**
	 * Refuse a second talk of the circuit overseer on the weekend of his visit.
	 * "Choose chairman and reader" may be pressed on two pages at once.
	 *
	 * @param array<string,mixed> $data    Row about to be written.
	 * @param string              $speaker Its speaker's name.
	 * @throws Domain_Error When his talk is already there.
	 */
	private static function assert_no_second_overseer_talk( array $data, string $speaker ): void {
		if ( 1 === (int) $data['is_local'] || 'cancelled' === (string) ( $data['status'] ?? '' ) ) {
			return;
		}
		$visit = Weekend_Meetings::visits( array( (string) $data['date'] ), true )[ (string) $data['date'] ] ?? null;
		if ( null !== $visit && null !== $visit['talkId'] && Weekend_Meetings::names_overseer( $visit, $speaker ) ) {
			throw new Domain_Error( 'The circuit overseer’s talk is already planned for this weekend. Edit that talk instead.', 409, 'talk_date_taken' );
		}
	}

	/**
	 * Create a public talk.
	 *
	 * @param array<string,mixed> $input Validated API input.
	 * @return array<string,mixed> Created public-talk record.
	 */
	public static function create( array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$id          = Input::uuid();
		$created_row = null;
		Support_Digest_Lock::with(
			static function () use ( $wpdb, $input, $id, &$created_row ): void {
				Db::transaction(
					static function () use ( $wpdb, $input, $id, &$created_row ): void {
						$data = self::values( $input, true );
						self::settle_kind( $input, $data, null );
						self::apply_programme_fields( $input, $data, null, false );
						$data += array(
							'speaker_name'          => '',
							'speaker_congregation'  => '',
							'speaker_email'         => '',
							'media_notes'           => '',
							'notes'                 => '',
							'hospitality_group_ids' => '',
						);
						// Hospitality groups are for a visiting speaker only.
						if ( 1 === (int) $data['is_local'] ) {
							$data['hospitality_group_ids'] = '';
						}
						$data += array(
							'id'         => $id,
							'created_at' => Input::now(),
							'updated_at' => Input::now(),
						);
						self::assert_one_programme( $data, null );
						$conductors = self::conductors_beside_livestream( null, $data );
						self::settle_conductor( $input, null, $data );
						$linked_speaker                    = self::assert_internal_assignments_valid( $data, true );
						$private                           = self::private_values( $input, array() );
						$private                           = null === $linked_speaker ? $private : self::linked_speaker_private_values( $private, $linked_speaker );
						$data['speaker_payload_encrypted'] = Security::encrypt_json( $private, 'talk.speaker', $id, null );
						self::assert_no_second_overseer_talk( $data, (string) ( $private['speakerName'] ?? '' ) );
						$host_id = null;
						if ( array_key_exists( 'hospitalityHostId', $input ) && null !== $input['hospitalityHostId'] && '' !== trim( (string) $input['hospitalityHostId'] ) ) {
							$host_id = Input::id( $input['hospitalityHostId'], 'hospitalityHostId' );
						}
						$auto_fill           = 'auto_fill' === ( $data['assignment_source'] ?? '' );
						$data['draft_roles'] = self::next_draft_roles( null, array( 'hospitality_host_participant_id' => $host_id ) + $data, $auto_fill );
						Db::assert_write( $wpdb->insert( Tables::name( 'public_talks' ), $data ) );
						if ( null !== $host_id ) {
							Public_Talk_Hospitality::assign_in_transaction(
								$id,
								$host_id,
								array(
									'date'    => (string) $data['date'],
									'status'  => (string) $data['status'],
									'isLocal' => 1 === (int) $data['is_local'],
								)
							);
						}
						$created_row                                    = $data;
						$created_row['hospitality_host_participant_id'] = $host_id;
						self::tell_conductors( $conductors );
						Security::require_audit( 'talk.create', 'public_talk', $id );
					}
				);
			}
		);
		Notifications::queue_assignment_events( self::events_for_held_talk( $id, self::talk_notification_events( null, $created_row ) ) );
		return self::get( $id );
	}

	/**
	 * Update a public talk and invalidate stale public credentials atomically.
	 *
	 * @param string              $id    Public-talk identifier.
	 * @param array<string,mixed> $input Validated API input.
	 * @return array<string,mixed> Updated public-talk record.
	 * @throws \Throwable When database or filesystem work cannot be completed.
	 */
	public static function update( string $id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$id                   = Input::id( $id );
		$has_expected_version = array_key_exists( 'expectedVersion', $input );
		$expected_version     = $has_expected_version
			? Input::integer( $input['expectedVersion'], 1, 4294967295, 'expectedVersion' )
			: null;
		unset( $input['expectedVersion'] );
		$before_row = null;
		$after_row  = null;
		Support_Digest_Lock::with(
			static function () use ( $wpdb, $input, $id, $has_expected_version, $expected_version, &$before_row, &$after_row ): void {
				Talk_Reminder_Lock::with(
					$id,
					static function () use ( $wpdb, $input, $id, $has_expected_version, $expected_version, &$before_row, &$after_row ): void {
						self::row( $id );
						try {
							Db::transaction(
								static function () use ( $wpdb, $input, $id, $has_expected_version, $expected_version, &$before_row, &$after_row ): void {
									$data = self::values( $input, false );
									self::lock_public_dependencies( $id );
									$table   = Tables::name( 'public_talks' );
									$current = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
									if ( ! $current ) {
										throw new Domain_Error( 'Public talk not found.', 404, 'not_found' );
									}
									$current_version = self::current_row_version( $current );
									if ( $has_expected_version && $expected_version !== $current_version ) {
										throw new Domain_Error( 'This public talk changed after you opened it. Refresh and try again.', 409, 'version_conflict' );
									}
									self::settle_kind( $input, $data, $current );
									self::apply_programme_fields(
										$input,
										$data,
										empty( $current['outline_id'] ) ? null : (string) $current['outline_id'],
										true
									);
									self::drop_stale_programme_links( $input, $data, $current );
									$prospective = array_merge( $current, $data );
									// A visiting talk never keeps a local-participant link. Drop a
									// stale link that a legacy row (or an is_local flip) may leave
									// behind, both for the structural check below and on write, so a
									// partial update — even a plain cancellation — is not blocked by
									// the visiting_speaker_link guard. The visiting speaker identity
									// lives in the encrypted payload and is unaffected.
									if ( 1 !== (int) ( $prospective['is_local'] ?? 0 )
										&& '' !== (string) ( $prospective['speaker_participant_id'] ?? '' ) ) {
										$prospective['speaker_participant_id'] = null;
										$data['speaker_participant_id']        = null;
									}
									// Hospitality groups are for a visiting speaker only.
									if ( 1 === (int) ( $prospective['is_local'] ?? 0 )
										&& '' !== (string) ( $prospective['hospitality_group_ids'] ?? '' ) ) {
										$prospective['hospitality_group_ids'] = '';
										$data['hospitality_group_ids']        = '';
									}
									$revalidate                 = self::internal_assignments_require_revalidation( $current, $data );
									$allow_unlinked             = 1 === (int) ( $current['is_local'] ?? 0 )
										&& '' === (string) ( $current['speaker_participant_id'] ?? '' )
										&& 1 === (int) ( $prospective['is_local'] ?? 0 )
										&& '' === (string) ( $prospective['speaker_participant_id'] ?? '' );
									$speaker_assignment_changed = self::local_speaker_assignment_changed( $current, $prospective );
									$linked_speaker             = null;
									self::assert_internal_assignment_structure( $prospective, $allow_unlinked );
									self::assert_one_programme( $prospective, $current );
									$kind_changed = self::is_livestream( $current ) !== self::is_livestream( $prospective );
									$conductors   = self::conductors_beside_livestream( $current, $prospective );
									if ( self::is_livestream( $current ) && ! self::is_livestream( $prospective ) ) {
										// From here on the day has a Watchtower study again, and a conductor.
										Db::assert_write( $wpdb->update( $table, array( 'kind' => self::TALK ), array( 'id' => $id ) ) );
									}
									self::settle_conductor( $input, $current, $prospective );
									if ( $revalidate ) {
										$linked_speaker = self::assert_internal_assignments_valid(
											$prospective,
											'cancelled' !== (string) $prospective['status'],
											$allow_unlinked,
											$speaker_assignment_changed
										);
									}
									if ( null === $linked_speaker && 1 === (int) ( $prospective['is_local'] ?? 0 ) && '' !== (string) ( $prospective['speaker_participant_id'] ?? '' ) ) {
										$linked_speaker = self::locked_linked_speaker_identity( (string) $prospective['speaker_participant_id'] );
									}
									$private_keys               = array( 'speakerName', 'speakerCongregation', 'speakerEmail', 'mediaNotes', 'notes' );
									$current_private            = null;
									$prospective_private        = null;
									$identity_structure_touched = array_key_exists( 'is_local', $data ) || array_key_exists( 'speaker_participant_id', $data );
									if ( array_intersect( $private_keys, array_keys( $input ) ) || null !== $linked_speaker || $identity_structure_touched ) {
										$current_private = self::private_from_row( $current );
										$private_input   = $input;
										if ( 1 === (int) ( $prospective['is_local'] ?? 0 ) ) {
											unset( $private_input['speakerName'], $private_input['speakerCongregation'] );
										}
										$prospective_private = self::private_values( $private_input, $current_private );
										$prospective_private = null === $linked_speaker ? $prospective_private : self::linked_speaker_private_values( $prospective_private, $linked_speaker );
									}
									$transition = self::schedule_transition( $current, $data, $input, $current_private, $prospective_private );
									$now        = Input::now();
									if ( $transition['date_changed'] || $transition['speaker_identity_changed'] ) {
										$data = array_merge( $data, self::confirmation_reset_values( $transition['next_status'] ) );
									}
									if ( $transition['speaker_identity_changed'] ) {
										if ( null === $current_private || null === $prospective_private ) {
											throw new \LogicException( 'Speaker replacement requires normalized private payloads.' );
										}
										$notes               = (string) ( $prospective_private['notes'] ?? '' );
										$prospective_private = self::speaker_replacement_private_values( $current_private, $prospective_private );
										if ( $kind_changed || self::notes_outlive_speaker_change( $current, $prospective, $input ) ) {
											$prospective_private['notes'] = $notes;
										}
										// Media and hospitality entered in this same save describe the new speaker.
										$entered = array_intersect_key( $data, array_flip( array( 'has_media', 'hospitality' ) ) );
										$data    = array_merge( $data, self::speaker_replacement_reset_values( $transition['next_status'] ), $entered );
									}
									if ( $transition['invalidate_public_access'] ) {
										self::revoke_stale_public_access( $id, $now );
									}
									if ( $transition['date_changed'] || $transition['speaker_identity_changed'] ) {
										self::reset_reminder_identity( $id );
										$data['reminded7_at'] = null;
										$data['reminded1_at'] = null;
									}
									if ( null !== $prospective_private ) {
										$data['speaker_payload_encrypted'] = Security::encrypt_json( $prospective_private, 'talk.speaker', $id, null );
									}
									$data               += array(
										'speaker_name'  => '',
										'speaker_congregation' => '',
										'speaker_email' => '',
										'media_notes'   => '',
										'notes'         => '',
									);
									$data['updated_at']  = $now;
									$data['row_version'] = $current_version + 1;

									$cancelled_now                                 = 'cancelled' === $transition['next_status'] && 'cancelled' !== $current['status'];
									$before_host_id                                = Public_Talk_Hospitality::host_participant_id( $id, true );
									$after_host_id                                 = $before_host_id;
									$before_row                                    = $current;
									$before_row['hospitality_host_participant_id'] = $before_host_id;
									$after_row                                     = array_merge( $current, $data );
									Db::assert_write( $wpdb->update( $table, $data, array( 'id' => $id ) ) );
									// Publishers' notices about this talk stay with it on its new date.
									if ( $transition['date_changed'] ) {
										Assignment_Notices::move_with_talk( $id, (string) $current['date'], (string) $data['date'] );
									}
									if ( $cancelled_now ) {
										\CLM\OverseerSuite\Private_Media::tombstone_owner_in_transaction( $id, 'cancelled' );
									} elseif ( $transition['speaker_identity_changed'] ) {
										\CLM\OverseerSuite\Private_Media::tombstone_owner_in_transaction( $id, 'orphaned' );
									}
									// A hospitality offer was for the speaker who was coming.
									if ( $cancelled_now || $transition['speaker_identity_changed'] ) {
										Public_Talk_Hospitality::release_for_talk( $id );
										$after_host_id = null;
									}
									if ( array_key_exists( 'hospitalityHostId', $input ) ) {
										$requested_host_id = null === $input['hospitalityHostId'] || '' === trim( (string) $input['hospitalityHostId'] )
											? null
											: Input::id( $input['hospitalityHostId'], 'hospitalityHostId' );
										if (
											null !== $requested_host_id
											&& $requested_host_id === $before_host_id
											&& $transition['speaker_identity_changed']
											&& array() !== Weekend_Meetings::talks_not_held( array( array( 'id' => $id ) + $after_row ) )
										) {
											// The forms send the host along. His offer went with the speaker, and nobody hosts on a cancelled weekend or in a visit week.
											$requested_host_id = null;
										}
										if ( null !== $requested_host_id ) {
											if ( $requested_host_id !== $after_host_id ) {
												Public_Talk_Hospitality::assign_in_transaction(
													$id,
													$requested_host_id,
													array(
														'date'    => (string) $after_row['date'],
														'status'  => (string) $after_row['status'],
														'isLocal' => 1 === (int) ( $after_row['is_local'] ?? 0 ),
													)
												);
											}
											$after_host_id = $requested_host_id;
										} elseif ( null !== $after_host_id ) {
											Public_Talk_Hospitality::clear_in_transaction( $id );
											$after_host_id = null;
										}
									}
									// A host kept on a new date is checked for that date, as the other roles are.
									if ( $transition['date_changed'] && null !== $after_host_id && $after_host_id === $before_host_id ) {
										Public_Talk_Hospitality::assert_host_available( $after_host_id, (string) $after_row['date'] );
									}
									$after_row['hospitality_host_participant_id'] = $after_host_id;
									$auto_fill                                    = 'auto_fill' === ( $data['assignment_source'] ?? '' );
									$after_row['draft_roles']                     = self::next_draft_roles( $before_row, $after_row, $auto_fill );
									if ( (string) ( $current['draft_roles'] ?? '' ) !== $after_row['draft_roles'] ) {
										Db::assert_write( $wpdb->update( $table, array( 'draft_roles' => $after_row['draft_roles'] ), array( 'id' => $id ) ) );
									}
									self::tell_conductors( $conductors );
									Security::require_audit( 'talk.update', 'public_talk', $id );
								}
							);
							\CLM\OverseerSuite\Private_Media::commit_filesystem_changes();
						} catch ( \Throwable $error ) {
							\CLM\OverseerSuite\Private_Media::rollback_filesystem_changes();
							throw $error;
						}
					}
				);
			}
		);
		Notifications::queue_assignment_events( self::events_for_held_talk( $id, self::talk_notification_events( $before_row, $after_row ) ) );
		return self::get( $id );
	}

	/**
	 * Shape a public talk for the signed mobile schedule without contact details,
	 * notes, invitation state, media metadata, or speaker confirmation material.
	 *
	 * A phone that manages public talks also gets what its edit screen needs:
	 * a visiting speaker's congregation, whether the speaker brings media or
	 * stays for hospitality, and the groups named for hospitality (as stored:
	 * the editor offers only the active ones).
	 *
	 * `draftRoles` says which names wait to be published, and is left out when
	 * none does. Without $with_drafts those names are empty; whoever plans a
	 * schedule gets them. Leave out a talk that is_hidden_from_publishers() for
	 * everybody else.
	 *
	 * @param array<string,mixed> $row         Joined public-talk and participant row.
	 * @param bool                $manager     Whether the phone manages public talks.
	 * @param bool                $with_drafts Whether to give the names that wait to be published.
	 * @return array<string,mixed> Privacy-minimized public programme record.
	 * @throws \RuntimeException When stored public-talk state is invalid.
	 */
	public static function mobile_projection( array $row, bool $manager = false, bool $with_drafts = false ): array {
		// Whoever plans is not told that names of a cancelled talk wait: there is nothing to publish.
		$draft_roles = $with_drafts && 'cancelled' === (string) ( $row['status'] ?? '' ) ? array() : self::draft_role_names( $row );
		if ( ! $with_drafts ) {
			$row = self::without_drafts( $row );
		}
		$private             = self::private_from_row( $row );
		$linked_speaker_name = trim( (string) ( $row['linked_speaker_first_name'] ?? '' ) . ' ' . (string) ( $row['linked_speaker_last_name'] ?? '' ) );
		$chairman_name       = trim( (string) ( $row['chairman_first_name'] ?? '' ) . ' ' . (string) ( $row['chairman_last_name'] ?? '' ) );
		$reader_name         = trim( (string) ( $row['watchtower_reader_first_name'] ?? '' ) . ' ' . (string) ( $row['watchtower_reader_last_name'] ?? '' ) );
		$internal_status     = (string) ( $row['status'] ?? 'planned' );
		if ( ! in_array( $internal_status, self::STATUSES, true ) ) {
			throw new \RuntimeException( 'A public-talk status is invalid.' );
		}
		$projection = array(
			'id'                            => (string) $row['id'],
			'date'                          => (string) $row['date'],
			'talkNumber'                    => null === ( $row['talk_number'] ?? null ) ? null : (int) $row['talk_number'],
			'title'                         => (string) ( $row['title'] ?? '' ),
			'speakerName'                   => 1 === (int) ( $row['is_local'] ?? 0 ) && '' !== $linked_speaker_name ? $linked_speaker_name : (string) ( $private['speakerName'] ?? '' ),
			'isLocal'                       => 1 === (int) ( $row['is_local'] ?? 0 ),
			'speakerParticipantId'          => empty( $row['speaker_participant_id'] ) ? null : (string) $row['speaker_participant_id'],
			'chairmanParticipantId'         => empty( $row['chairman_participant_id'] ) ? null : (string) $row['chairman_participant_id'],
			'chairmanName'                  => '' === $chairman_name ? null : $chairman_name,
			'watchtowerReaderParticipantId' => empty( $row['watchtower_reader_participant_id'] ) ? null : (string) $row['watchtower_reader_participant_id'],
			'watchtowerReaderName'          => '' === $reader_name ? null : $reader_name,
			'songNumber'                    => null === ( $row['song_number'] ?? null ) ? null : (int) $row['song_number'],
			'status'                        => 'cancelled' === $internal_status ? 'cancelled' : 'planned',
			'rowVersion'                    => max( 1, (int) ( $row['row_version'] ?? 1 ) ),
		);
		if ( self::is_livestream( $row ) ) {
			$projection = self::livestream_projection( $row, $projection, $draft_roles, $with_drafts );
		}
		if ( $manager ) {
			$projection['speakerCongregation'] = 1 === (int) ( $row['is_local'] ?? 0 ) || self::is_livestream( $row ) ? null : (string) ( $private['speakerCongregation'] ?? '' );
			$projection['hasMedia']            = 1 === (int) ( $row['has_media'] ?? 0 );
			$projection['speakerStays']        = 1 === (int) ( $row['hospitality'] ?? 0 );
			// Since plugin 0.1.192; an empty list lets anyone offer.
			$projection['hospitalityGroupIds'] = self::stored_hospitality_group_ids( (string) ( $row['hospitality_group_ids'] ?? '' ) );
			$projection['outlineId']           = empty( $row['outline_id'] ) ? null : (string) $row['outline_id'];
			$projection['customOutline']       = 1 === (int) ( $row['custom_outline'] ?? 0 );
			$projection['assignmentLocked']    = ! array_key_exists( 'assignment_locked', $row ) || 1 === (int) $row['assignment_locked'];
			$projection['assignmentSource']    = (string) ( $row['assignment_source'] ?? 'manual' );
		}
		if ( array() !== $draft_roles ) {
			$projection['draftRoles'] = $draft_roles;
		}
		return $projection;
	}

	/**
	 * A livestream for the apps. Since plugin 0.1.337 `livestream` has all of
	 * it. An app that does not know it shows a talk, so the fields of a talk say
	 * it too: who prays stands after the title, and nobody is missing.
	 *
	 * @param array<string,mixed> $row         Joined public-talk and participant row, without what the phone may not see.
	 * @param array<string,mixed> $projection  The row as a talk.
	 * @param string[]            $draft_roles Which names wait to be published.
	 * @param bool                $with_drafts Whether the phone gets the names that wait.
	 * @return array<string,mixed>
	 */
	private static function livestream_projection( array $row, array $projection, array $draft_roles, bool $with_drafts ): array {
		$title   = self::livestream_title( $row );
		$prayers = array();
		$words   = '';
		foreach ( array(
			'opening_prayer' => 'openingPrayer',
			'closing_prayer' => 'closingPrayer',
		) as $role => $key ) {
			$name  = self::joined_name( $row, $role );
			$waits = in_array( $key, $draft_roles, true );

			$prayers[ $key . 'ParticipantId' ] = empty( $row[ $role . '_participant_id' ] ) ? null : (string) $row[ $role . '_participant_id' ];
			$prayers[ $key . 'Name' ]          = $name;

			if ( null === $name ) {
				$name = $waits && ! $with_drafts ? 'not published yet' : 'not assigned';
			} elseif ( $waits ) {
				$name .= ' (draft)';
			}
			$words .= ' · ' . self::role_info( $role, $row )[0] . ': ' . $name;
		}
		return array_merge(
			$projection,
			array(
				// The web app takes 200 characters, and the names matter most.
				'title'                => mb_substr( mb_substr( $title, 0, max( 10, 200 - mb_strlen( $words ) ) ) . $words, 0, 200 ),
				'speakerName'          => 'Branch programme',
				// A visitor would be "Livestream (visiting)".
				'isLocal'              => true,
				'chairmanName'         => 'Not needed',
				'watchtowerReaderName' => 'Not needed',
				'livestream'           => array( 'title' => $title ) + $prayers,
			)
		);
	}

	/**
	 * Delete one public talk and tombstone its private media.
	 *
	 * WordPress's Delete requires the browser login in its route; a phone that
	 * manages public talks deletes through Mobile::delete_public_talk() and
	 * sends the version it showed, so a talk changed since then is kept.
	 *
	 * @param string   $id               Public-talk identifier.
	 * @param int|null $expected_version Version the caller last saw, or null for any.
	 * @throws Domain_Error When the talk is missing or changed since the caller saw it.
	 * @throws \Throwable When database or filesystem work cannot be completed.
	 */
	public static function delete( string $id, ?int $expected_version = null ): void {
		Security::require_cap( 'clm_manage_public_talks' );
		$id         = Input::id( $id );
		$before_row = null;
		Talk_Reminder_Lock::with(
			$id,
			static function () use ( $id, $expected_version, &$before_row ): void {
				$before_row = self::row( $id );
				try {
					Db::transaction(
						static function () use ( $id, $expected_version, &$before_row ): void {
							self::lock_delete_dependencies( $id );
							if ( null !== $expected_version ) {
								self::assert_locked_version( $id, $expected_version );
							}
							// Read again under its lock: it may have been published since.
							$before_row                                    = self::row( $id );
							$before_row['hospitality_host_participant_id'] = Public_Talk_Hospitality::host_participant_id( $id, true );

							$conductors = self::conductors_beside_livestream( $before_row, null );
							\CLM\OverseerSuite\Private_Media::tombstone_owner_in_transaction( $id, 'deleted' );
							self::delete_locked_talk_records( $id );
							self::tell_conductors( $conductors );
						}
					);
					\CLM\OverseerSuite\Private_Media::commit_filesystem_changes();
				} catch ( \Throwable $error ) {
					\CLM\OverseerSuite\Private_Media::rollback_filesystem_changes();
					throw $error;
				}
			}
		);
		Security::audit( 'talk.delete', 'public_talk', $id );
		Notifications::queue_assignment_events( self::talk_notification_events( $before_row, null ) );
	}

	/**
	 * Issue a one-time public confirmation invitation.
	 *
	 * @param string              $talk_id Public-talk identifier.
	 * @param array<string,mixed> $input   Invitation options.
	 * @return array<string,mixed> One-time invitation details.
	 * @throws Domain_Error When the expiry or talk state is invalid.
	 */
	public static function issue_invite( string $talk_id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		if ( ! self::speaker_invites_enabled() ) {
			throw new Domain_Error( 'Speaker invitations are switched off. Enter the talk details yourself.', 409, 'speaker_invites_off' );
		}
		try {
			\CLM\OverseerSuite\Public_Forms::require_privacy_policy_url();
		} catch ( \Throwable ) {
			throw new Domain_Error( 'Publish a same-origin HTTPS Privacy Policy before issuing invitations.', 409, 'privacy_policy_required' );
		}
		// Keep the ordinary scoped existence check before generating a credential,
		// but derive all date-bound values again from the row locked below. A
		// reschedule may commit between this read and the invite transaction.
		self::row( $talk_id );
		$requested_expires = isset( $input['expiresAt'] ) ? Input::date( $input['expiresAt'], 'expiresAt' ) : null;
		$secret            = \CLM\OverseerSuite\Public_Forms::generate_invite_secret();
		$token             = $secret['token'];
		$url               = \CLM\OverseerSuite\Public_Forms::talk_invite_url( $token );
		$id                = Input::uuid();
		$expires           = '';
		Db::transaction(
			static function () use ( $wpdb, $talk_id, $requested_expires, $secret, $id, &$expires ): void {
				$table = Tables::name( 'public_talk_invites' );
				// Match the public upload lock order (invite before talk) so issuing a
				// replacement invite cannot deadlock an in-flight encrypted upload.
				$wpdb->get_col(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE talk_id = %s AND disabled = 0 FOR UPDATE',
						$table,
						$talk_id
					)
				);
				$locked = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT date,kind,status,row_version FROM %i WHERE id = %s FOR UPDATE',
						Tables::name( 'public_talks' ),
						$talk_id
					),
					ARRAY_A
				);
				if ( ! $locked || 'cancelled' === $locked['status'] ) {
					throw new Domain_Error( 'Invitations cannot be issued for a cancelled talk.', 409, 'talk_cancelled' );
				}
				if ( self::is_livestream( $locked ) ) {
					throw new Domain_Error( 'A branch programme has no speaker to invite.', 409, 'talk_livestream' );
				}
				$next_version = self::current_row_version( $locked ) + 1;
				$now          = current_datetime();
				$today        = $now->format( 'Y-m-d' );
				$latest       = min( (string) $locked['date'], $now->modify( '+' . self::MAX_INVITE_DAYS . ' days' )->format( 'Y-m-d' ) );
				$expires      = null === $requested_expires ? (string) $locked['date'] : $requested_expires;
				if ( $expires < $today || $expires > $latest ) {
					throw new Domain_Error( 'Talk invitations must expire no later than the talk date and within 30 days.', 400, 'invalid_expiry' );
				}
				$expires_at_utc = self::invite_expiry_utc( $expires );
				$now            = Input::now();
				$result         = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET disabled = 1, revoked_at = %s, updated_at = %s WHERE talk_id = %s AND disabled = 0',
						$table,
						$now,
						$now,
						$talk_id
					)
				);
				Db::assert_write( $result, 'Previous talk invitations could not be revoked.' );
				Db::assert_write(
					$wpdb->insert(
						$table,
						array(
							'id'           => $id,
							'talk_id'      => $talk_id,
							'token_hash'   => $secret['token_hash'],
							'expires_at'   => $expires_at_utc,
							'disabled'     => 0,
							'max_uses'     => 1,
							'use_count'    => 0,
							'last_used_at' => null,
							'created_at'   => Input::now(),
							'updated_at'   => Input::now(),
						)
					)
				);
				$talk_values = array(
					'row_version' => $next_version,
					'updated_at'  => Input::now(),
				);
				if ( 'planned' === $locked['status'] ) {
					$talk_values['status'] = 'invited';
				}
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'public_talks' ),
						$talk_values,
						array( 'id' => $talk_id )
					)
				);
				Security::require_audit(
					'talk.invite.issue',
					'public_talk_invite',
					$id,
					null,
					'success',
					array(
						'talkId'    => $talk_id,
						'expiresAt' => $expires,
					)
				);
			}
		);
		return array(
			'id'        => $id,
			'token'     => $token,
			'link'      => $url,
			'expiresAt' => $expires,
		);
	}

	/**
	 * Revoke one public-talk invitation.
	 *
	 * @param string $invite_id Invitation identifier.
	 * @throws Domain_Error When the invitation does not exist.
	 */
	public static function revoke_invite( string $invite_id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$invite_id = Input::id( $invite_id );
		$table     = Tables::name( 'public_talk_invites' );
		$row       = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %s', $table, $invite_id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Invite not found.', 404, 'not_found' );
		}
		Db::assert_write(
			$wpdb->update(
				$table,
				array(
					'disabled'   => 1,
					'revoked_at' => Input::now(),
					'updated_at' => Input::now(),
				),
				array( 'id' => $invite_id )
			)
		);
		Security::audit( 'talk.invite.revoke', 'public_talk_invite', $invite_id );
	}

	/**
	 * List submitted talk confirmations.
	 *
	 * @param string|null $talk_id Optional public-talk identifier.
	 * @return array<int,array<string,mixed>> Shaped confirmation records.
	 */
	public static function confirmations( ?string $talk_id = null ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$table = Tables::name( 'public_talks' );
		if ( null !== $talk_id ) {
			$talk_id = Input::id( $talk_id, 'talkId' );
			self::row( $talk_id );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, confirmation_review_status, confirmation_received_at, confirmed_at, confirmation_reviewed_at, confirmation_reviewed_by FROM %i WHERE id = %s AND confirmation_encrypted IS NOT NULL', $table, $talk_id ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, confirmation_review_status, confirmation_received_at, confirmed_at, confirmation_reviewed_at, confirmation_reviewed_by FROM %i WHERE confirmation_encrypted IS NOT NULL ORDER BY confirmation_received_at DESC LIMIT 500', $table ), ARRAY_A );
		}
		return array_map(
			static fn( array $row ): array => array(
				'id'          => $row['id'],
				'talkId'      => $row['id'],
				'status'      => $row['confirmation_review_status'] ? $row['confirmation_review_status'] : 'pending',
				'submittedAt' => $row['confirmation_received_at'],
				'confirmedAt' => $row['confirmed_at'],
				'reviewedAt'  => $row['confirmation_reviewed_at'],
				'reviewedBy'  => null === $row['confirmation_reviewed_by'] ? null : (int) $row['confirmation_reviewed_by'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Get one submitted talk confirmation.
	 *
	 * @param string $id Public-talk identifier.
	 * @return array<string,mixed> Shaped confirmation record.
	 * @throws Domain_Error When the confirmation does not exist.
	 * @throws \RuntimeException When encrypted confirmation data cannot be opened.
	 */
	public static function confirmation( string $id ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$id    = Input::id( $id );
		$table = Tables::name( 'public_talks' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row || empty( $row['confirmation_encrypted'] ) ) {
			throw new Domain_Error( 'Confirmation not found.', 404, 'not_found' );
		}
		Security::require_browser_session();
		try {
			$payload = Security::decrypt_json( (string) $row['confirmation_encrypted'], 'talk_confirmation', $id, null );
		} catch ( \Throwable $error ) {
			Security::audit( 'talk.confirmation.reveal', 'public_talk_confirmation', $id, null, 'failure' );
			throw new \RuntimeException( 'Confirmation could not be opened.' );
		}
		Security::require_audit( 'talk.confirmation.reveal', 'public_talk_confirmation', $id );
		return array(
			'id'            => $id,
			'talkId'        => $id,
			'status'        => $row['confirmation_review_status'] ? $row['confirmation_review_status'] : 'pending',
			'payload'       => $payload,
			'submittedAt'   => $row['confirmation_received_at'],
			'confirmedAt'   => $row['confirmed_at'],
			'reviewedAt'    => $row['confirmation_reviewed_at'],
			'reviewedBy'    => null === $row['confirmation_reviewed_by'] ? null : (int) $row['confirmation_reviewed_by'],
			'mediaDownload' => \CLM\OverseerSuite\Private_Media::download_contract_for_talk( $id ),
		);
	}

	/**
	 * Accept or reject a submitted talk confirmation.
	 *
	 * @param string $id       Public-talk identifier.
	 * @param string $decision Review decision.
	 * @return array<string,mixed> Updated confirmation record.
	 * @throws \Throwable When database or filesystem work cannot be completed.
	 */
	public static function review_confirmation( string $id, string $decision ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		Security::require_browser_session();
		$decision = Input::enum( $decision, array( 'accepted', 'rejected' ), 'decision' );
		$table    = Tables::name( 'public_talks' );
		try {
			Db::transaction(
				static function () use ( $wpdb, $id, $decision, $table ): void {
					$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, Input::id( $id ) ), ARRAY_A );
					if ( ! $row || empty( $row['confirmation_encrypted'] ) ) {
						throw new Domain_Error( 'Confirmation not found.', 404, 'not_found' );
					}
					if ( 'cancelled' === $row['status'] ) {
						throw new Domain_Error( 'A cancelled talk confirmation cannot be reviewed.', 409, 'talk_cancelled' );
					}
					if ( ! empty( $row['confirmation_review_status'] ) && 'pending' !== $row['confirmation_review_status'] ) {
						throw new Domain_Error( 'Confirmation has already been reviewed.', 409, 'already_reviewed' );
					}
					$current_version = self::current_row_version( $row );
					$now             = Input::now();
					$values          = array(
						'confirmation_review_status' => $decision,
						'confirmation_reviewed_at'   => $now,
						'confirmation_reviewed_by'   => get_current_user_id(),
						'updated_at'                 => $now,
						'row_version'                => $current_version + 1,
					);
					if ( 'accepted' === $decision ) {
						$payload = Security::decrypt_json( (string) $row['confirmation_encrypted'], 'talk_confirmation', $id, null );

						$values['status']       = 'confirmed';
						$values['confirmed_at'] = $now;
						if ( array_key_exists( 'talkNumber', $payload ) ) {
							$values['talk_number'] = null === $payload['talkNumber'] ? null : Input::integer( $payload['talkNumber'], 1, 999, 'talkNumber' );
						}
						if ( array_key_exists( 'title', $payload ) ) {
							$values['title'] = Input::text( $payload['title'], 200, 'title' );
						}
						if ( array_key_exists( 'songNumber', $payload ) ) {
							$values['song_number'] = null === $payload['songNumber'] ? null : Input::integer( $payload['songNumber'], 1, 999, 'songNumber' );
						}
						if ( array_key_exists( 'hasMedia', $payload ) ) {
							$values['has_media'] = (int) Input::boolean( $payload['hasMedia'], 'hasMedia' );
						}
						if ( array_key_exists( 'hospitality', $payload ) ) {
							$values['hospitality'] = (int) Input::boolean( $payload['hospitality'], 'hospitality' );
						}
						$private_input = array();
						if ( array_key_exists( 'mediaNotes', $payload ) ) {
							$private_input['mediaNotes'] = $payload['mediaNotes'];
						}
						if ( array_key_exists( 'notes', $payload ) ) {
							$private_input['notes'] = $payload['notes'];
						}
						if ( $private_input ) {
							$values['speaker_payload_encrypted'] = Security::encrypt_json( self::private_values( $private_input, self::private_from_row( $row ) ), 'talk.speaker', $id, null );
						}
						$values += array(
							'speaker_name'         => '',
							'speaker_congregation' => '',
							'speaker_email'        => '',
							'media_notes'          => '',
							'notes'                => '',
						);
					} else {
						\CLM\OverseerSuite\Private_Media::tombstone_owner_in_transaction( $id, 'rejected' );
					}
					Db::assert_write( $wpdb->update( $table, $values, array( 'id' => $id ) ) );
				}
			);
			\CLM\OverseerSuite\Private_Media::commit_filesystem_changes();
		} catch ( \Throwable $error ) {
			\CLM\OverseerSuite\Private_Media::rollback_filesystem_changes();
			throw $error;
		}
		Security::audit( 'talk.confirmation.review', 'public_talk_confirmation', $id, null, 'success', array( 'decision' => $decision ) );
		return self::confirmation( $id );
	}

	/**
	 * Return the valid optimistic version held by one locked public-talk row.
	 *
	 * @param array<string,mixed> $row Locked public-talk row.
	 * @return int Current aggregate version.
	 * @throws Domain_Error When the stored version is absent, malformed, or exhausted.
	 */
	private static function current_row_version( array $row ): int {
		$raw = $row['row_version'] ?? null;
		if ( ( ! is_int( $raw ) && ! is_string( $raw ) ) || 1 !== preg_match( '/\A[0-9]{1,10}\z/', (string) $raw ) ) {
			throw new Domain_Error( 'This public talk can no longer be versioned safely.', 409, 'version_exhausted' );
		}
		$version = (int) $raw;
		if ( $version < 1 || $version >= 4294967295 ) {
			throw new Domain_Error( 'This public talk can no longer be versioned safely.', 409, 'version_exhausted' );
		}
		return $version;
	}

	/**
	 * Move a talk's version on after its hospitality host changed outside
	 * update(), so an edit screen opened before shows a conflict instead of
	 * saving the old host back. Runs inside the caller's transaction.
	 *
	 * @param string $talk_id    Public-talk identifier.
	 * @param bool   $host_waits Whether the host it has now waits to be published.
	 * @throws \RuntimeException When the talk cannot be locked or changed.
	 */
	public static function advance_version( string $talk_id, bool $host_waits = false ): void {
		global $wpdb;
		$table = Tables::name( 'public_talks' );
		Db::clear_error();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, row_version, draft_roles FROM %i WHERE id = %s FOR UPDATE', $table, $talk_id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The public talk could not be read safely.' );
		}
		// A host left behind by a deleted talk has no version to move.
		if ( ! is_array( $row ) ) {
			return;
		}
		$roles = array_intersect( array_diff( array_keys( self::DRAFT_ROLES ), array( 'hospitality_host' ) ), explode( ',', (string) ( $row['draft_roles'] ?? '' ) ) );
		if ( $host_waits ) {
			$roles[] = 'hospitality_host';
		}
		Db::assert_write(
			$wpdb->update(
				$table,
				array(
					'draft_roles' => implode( ',', $roles ),
					'row_version' => self::current_row_version( $row ) + 1,
					'updated_at'  => Input::now(),
				),
				array( 'id' => $talk_id )
			),
			'The public talk could not be changed.'
		);
	}

	/**
	 * Determine whether an update invalidates date- or speaker-bound public credentials.
	 *
	 * @param array<string,mixed>      $current             Locked persisted talk.
	 * @param array<string,mixed>      $data                Validated update values.
	 * @param array<string,mixed>      $input               Validated API input before private-field mapping.
	 * @param array<string,mixed>|null $current_private     Current decrypted private payload when required.
	 * @param array<string,mixed>|null $prospective_private Prospective normalized private payload when required.
	 * @return array{date_changed:bool,speaker_identity_changed:bool,next_status:string,invalidate_public_access:bool}
	 */
	private static function schedule_transition(
		array $current,
		array $data,
		array $input = array(),
		?array $current_private = null,
		?array $prospective_private = null
	): array {
		$current_date             = (string) ( $current['date'] ?? '' );
		$next_date                = (string) ( $data['date'] ?? $current_date );
		$requested_status         = (string) ( $data['status'] ?? ( $current['status'] ?? '' ) );
		$date_changed             = $next_date !== $current_date;
		$prospective              = array_merge( $current, $data );
		$speaker_identity_changed = self::speaker_identity_changed( $current, $prospective, $input, $current_private, $prospective_private );
		$next_status              = ( $date_changed || $speaker_identity_changed ) && 'cancelled' !== $requested_status ? 'planned' : $requested_status;

		return array(
			'date_changed'             => $date_changed,
			'speaker_identity_changed' => $speaker_identity_changed,
			'next_status'              => $next_status,
			'invalidate_public_access' => $date_changed || $speaker_identity_changed || ! in_array( $next_status, self::PUBLIC_STATUSES, true ),
		);
	}

	/**
	 * Detect whether an update replaces the speaker bound to public credentials.
	 *
	 * Linked local speakers are identified by participant ID. Visiting speakers
	 * have no stable internal ID, so their normalized name, congregation, and
	 * contact email form the credential-bound identity.
	 *
	 * @param array<string,mixed>      $current             Current locked talk state.
	 * @param array<string,mixed>      $prospective         Complete prospective talk state.
	 * @param array<string,mixed>      $input               Validated API input before private-field mapping.
	 * @param array<string,mixed>|null $current_private     Current decrypted private payload when required.
	 * @param array<string,mixed>|null $prospective_private Prospective normalized private payload when required.
	 * @throws \LogicException When visiting identity fields are compared without normalized private payloads.
	 */
	private static function speaker_identity_changed(
		array $current,
		array $prospective,
		array $input,
		?array $current_private,
		?array $prospective_private
	): bool {
		$current_local     = 1 === (int) ( $current['is_local'] ?? 0 );
		$prospective_local = 1 === (int) ( $prospective['is_local'] ?? 0 );
		if ( $current_local !== $prospective_local ) {
			return true;
		}
		if ( $prospective_local ) {
			return (string) ( $current['speaker_participant_id'] ?? '' ) !== (string) ( $prospective['speaker_participant_id'] ?? '' );
		}

		foreach ( array( 'speakerName', 'speakerCongregation', 'speakerEmail' ) as $field ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			if ( null === $current_private || null === $prospective_private ) {
				throw new \LogicException( 'Visiting-speaker identity comparison requires normalized private payloads.' );
			}
			if ( (string) ( $current_private[ $field ] ?? '' ) !== (string) ( $prospective_private[ $field ] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Prevent a replacement speaker from inheriting private speaker responses.
	 *
	 * Distinct values supplied in the same update are retained. Omitted or
	 * unchanged identity-bound values are treated as stale and must be re-entered.
	 *
	 * @param array<string,mixed> $current     Current private payload.
	 * @param array<string,mixed> $prospective Prospective private payload.
	 * @return array<string,mixed> Prospective payload without stale speaker-private values.
	 */
	private static function speaker_replacement_private_values( array $current, array $prospective ): array {
		foreach ( array( 'speakerEmail', 'mediaNotes', 'notes' ) as $field ) {
			if ( (string) ( $current[ $field ] ?? '' ) === (string) ( $prospective[ $field ] ?? '' ) ) {
				$prospective[ $field ] = '';
			}
		}
		return $prospective;
	}

	/**
	 * Whether the overseer's own notes stay when the speaker's identity changes.
	 * Notes that were sent are what the form showed. Without them, a visiting
	 * speaker's typed name, congregation or email can be a correction, which
	 * must not erase notes the sender could not see. Another brother of this
	 * congregation, or a change between local and visiting, is a new speaker.
	 *
	 * @param array<string,mixed> $current     Current locked talk state.
	 * @param array<string,mixed> $prospective Complete prospective talk state.
	 * @param array<string,mixed> $input       Validated API input.
	 */
	private static function notes_outlive_speaker_change( array $current, array $prospective, array $input ): bool {
		return array_key_exists( 'notes', $input )
			|| ( 1 !== (int) ( $current['is_local'] ?? 0 ) && 1 !== (int) ( $prospective['is_local'] ?? 0 ) );
	}

	/**
	 * Clear state that was produced for the previous speaker identity. Media
	 * and hospitality entered in the same save are kept (see update()).
	 *
	 * @param string $next_status Transition status, already reset to planned unless cancelled.
	 * @return array<string,mixed> Database values for the replacement speaker.
	 */
	private static function speaker_replacement_reset_values( string $next_status ): array {
		return array_merge(
			self::confirmation_reset_values( $next_status ),
			array(
				'has_media'               => 0,
				'hospitality'             => 0,
				'speaker_email_encrypted' => null,
				'reminded7_at'            => null,
				'reminded1_at'            => null,
			)
		);
	}

	/**
	 * Clear confirmation state bound to the previous schedule identity.
	 *
	 * A speaker response is valid only for the exact talk date and speaker.
	 * Date-only moves retain speaker details and media while requiring a fresh
	 * invitation and confirmation.
	 *
	 * @param string $next_status Transition status, already reset to planned unless cancelled.
	 * @return array<string,mixed> Database values for a changed date or speaker.
	 */
	private static function confirmation_reset_values( string $next_status ): array {
		return array(
			'status'                     => $next_status,
			'confirmation_encrypted'     => null,
			'confirmation_key_id'        => null,
			'confirmation_received_at'   => null,
			'confirmed_at'               => null,
			'confirmation_review_status' => null,
			'confirmation_reviewed_at'   => null,
			'confirmation_reviewed_by'   => null,
		);
	}

	/**
	 * Convert a site-local invitation calendar date to its UTC database expiry.
	 *
	 * @param string $date Validated site-local calendar date.
	 * @return string UTC MySQL timestamp at the end of that local day.
	 * @throws Domain_Error When the calendar date is invalid.
	 */
	private static function invite_expiry_utc( string $date ): string {
		$expiry = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		if ( false === $expiry || $expiry->format( 'Y-m-d' ) !== $date ) {
			throw new Domain_Error( 'Talk invitation expiry is invalid.', 400, 'invalid_expiry' );
		}

		return $expiry
			->setTime( 23, 59, 59 )
			->setTimezone( new \DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Lock public invites and sessions in the same order as form submissions.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @throws \RuntimeException When a dependency cannot be locked.
	 */
	private static function lock_public_dependencies( string $talk_id ): void {
		global $wpdb;
		$sessions = Tables::name( 'public_sessions' );
		$invites  = Tables::name( 'public_talk_invites' );
		Db::clear_error();
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE talk_id = %s ORDER BY id FOR UPDATE',
					$invites,
					$talk_id
				)
			),
			'Talk invitations could not be locked.'
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Talk invitations could not be locked.' );
		}
		Db::clear_error();
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE purpose = 'talk' AND target_id = %s ORDER BY id FOR UPDATE",
					$sessions,
					$talk_id
				)
			),
			'Talk form sessions could not be locked.'
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Talk form sessions could not be locked.' );
		}
	}

	/**
	 * Lock every database row deleted with a public talk.
	 *
	 * Public invitations are locked before sessions to match confirmation-form
	 * transactions. Reminder state and the parent talk follow in child-to-parent
	 * order so concurrent reminder workers cannot leave orphan rows.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @throws Domain_Error When the public talk no longer exists.
	 * @throws \RuntimeException When a dependency cannot be locked.
	 */
	private static function lock_delete_dependencies( string $talk_id ): void {
		global $wpdb;
		self::lock_public_dependencies( $talk_id );
		Db::clear_error();
		$result = $wpdb->query(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE talk_id = %s ORDER BY id FOR UPDATE',
				Tables::name( 'message_log' ),
				$talk_id
			)
		);
		if ( false === $result || Db::has_error() ) {
			throw new \RuntimeException( 'Talk reminder history could not be locked for deletion.' );
		}
		Db::clear_error();
		$locked = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %s FOR UPDATE',
				Tables::name( 'public_talks' ),
				$talk_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The public talk could not be locked for deletion.' );
		}
		if ( ! is_string( $locked ) ) {
			throw new Domain_Error( 'Public talk not found.', 404, 'not_found' );
		}
	}

	/**
	 * Refuse to go on when a locked talk is no longer the version the caller saw.
	 *
	 * @param string $talk_id          Public-talk identifier, locked by this transaction.
	 * @param int    $expected_version Version the caller last saw.
	 * @throws Domain_Error When the talk changed since then.
	 * @throws \RuntimeException When the talk cannot be read safely.
	 */
	private static function assert_locked_version( string $talk_id, int $expected_version ): void {
		global $wpdb;
		Db::clear_error();
		$locked = $wpdb->get_row(
			$wpdb->prepare( 'SELECT row_version FROM %i WHERE id = %s', Tables::name( 'public_talks' ), $talk_id ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $locked ) ) {
			throw new \RuntimeException( 'The public talk version could not be read safely.' );
		}
		if ( self::current_row_version( $locked ) !== $expected_version ) {
			throw new Domain_Error( 'This public talk changed after you opened it. Refresh and try again.', 409, 'version_conflict' );
		}
	}

	/**
	 * Delete rows that were locked by lock_delete_dependencies().
	 *
	 * @param string $talk_id Public-talk identifier.
	 */
	private static function delete_locked_talk_records( string $talk_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->delete(
				Tables::name( 'public_sessions' ),
				array(
					'purpose'   => 'talk',
					'target_id' => $talk_id,
				),
				array( '%s', '%s' )
			),
			'Talk form sessions could not be removed.'
		);
		Db::assert_write(
			$wpdb->delete( Tables::name( 'public_talk_invites' ), array( 'talk_id' => $talk_id ), array( '%s' ) ),
			'Talk invitations could not be removed.'
		);
		self::delete_reminder_state( $talk_id, 'Talk reminder history could not be removed.' );
		Public_Talk_Hospitality::release_for_talk( $talk_id );
		Db::assert_write( $wpdb->delete( Tables::name( 'public_talks' ), array( 'id' => $talk_id ), array( '%s' ) ) );
	}

	/**
	 * Revoke links and sessions whose status/date binding is no longer valid.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @param string $now     Current UTC MySQL timestamp.
	 */
	private static function revoke_stale_public_access( string $talk_id, string $now ): void {
		global $wpdb;
		$invites = Tables::name( 'public_talk_invites' );
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET disabled = 1, revoked_at = %s, updated_at = %s WHERE talk_id = %s AND revoked_at IS NULL',
					$invites,
					$now,
					$now,
					$talk_id
				)
			),
			'Talk invitations could not be revoked.'
		);
		$sessions = Tables::name( 'public_sessions' );
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM %i WHERE purpose = 'talk' AND target_id = %s",
					$sessions,
					$talk_id
				)
			),
			'Talk form sessions could not be revoked.'
		);
	}

	/**
	 * Remove date-bound reminder claims before a rescheduled talk is committed.
	 *
	 * @param string $talk_id Public-talk identifier.
	 */
	private static function reset_reminder_identity( string $talk_id ): void {
		self::delete_reminder_state( $talk_id, 'Talk reminder state could not be reset.' );
	}

	/**
	 * Remove reminder-delivery state associated with one public talk.
	 *
	 * @param string $talk_id Public-talk identifier.
	 * @param string $message Internal write-failure message.
	 */
	private static function delete_reminder_state( string $talk_id, string $message ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->delete( Tables::name( 'message_log' ), array( 'talk_id' => $talk_id ), array( '%s' ) ),
			$message
		);
	}

	/**
	 * Delete a bounded batch of old reminder-delivery metadata.
	 *
	 * Active or ambiguous `sending` rows are deliberately retained. Old
	 * `pending` rows are legacy/incomplete claims and have no active transition
	 * in the current workflow, so they follow the same approved retention window
	 * as terminal rows. Public-talk
	 * reminder timestamps remain authoritative after terminal delivery metadata
	 * expires, and a later reschedule resets those timestamps under the talk lock.
	 *
	 * @param int $retention_days Approved retention period in days.
	 * @param int $limit          Maximum rows removed in one run.
	 * @return int Number of rows removed.
	 * @throws \RuntimeException When the cleanup write fails.
	 */
	public static function purge_message_log_retention( int $retention_days = 90, int $limit = 5000 ): int {
		global $wpdb;
		$retention_days = max( 90, min( 3650, $retention_days ) );
		$limit          = max( 1, min( 5000, $limit ) );
		$cutoff         = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * $retention_days );
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i
				 WHERE state IN ('pending','sent','failed','manual_review')
				   AND updated_at < %s
				 ORDER BY updated_at,id
				 LIMIT %d",
				Tables::name( 'message_log' ),
				$cutoff,
				$limit
			)
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Talk reminder history retention could not be completed.' );
		}
		return $deleted;
	}

	/**
	 * Apply an outline, a visiting-speaker link, and whether auto-fill may replace the talk.
	 *
	 * Programme writes come from auto-fill and import. A normal edit becomes
	 * a locked manual entry.
	 *
	 * @throws Domain_Error When the outline or visiting speaker cannot be used.
	 *
	 * @param array<string,mixed> $input               API input. Speaker identity may be filled in.
	 * @param array<string,mixed> $data                Column values for the write.
	 * @param string|null         $current_outline_id  Outline already stored on an update.
	 * @param bool                $updating            Whether this is an update.
	 */
	private static function apply_programme_fields( array &$input, array &$data, ?string $current_outline_id, bool $updating ): void {
		if ( array_key_exists( 'visitingSpeakerId', $input ) && null !== $input['visitingSpeakerId'] && '' !== $input['visitingSpeakerId'] ) {
			if ( ! empty( $input['speakerParticipantId'] ) ) {
				throw new Domain_Error( 'Choose a local speaker or a visiting speaker, not both.', 400, 'invalid_speaker' );
			}
			$speaker                        = Public_Talk_Outlines::require_active_visiting( (string) $input['visitingSpeakerId'] );
			$data['visiting_speaker_id']    = $speaker['id'];
			$data['is_local']               = 0;
			$data['speaker_participant_id'] = null;
			$input['isLocal']               = false;
			$input['speakerName']           = $speaker['name'];
			$input['speakerCongregation']   = $speaker['congregation'];
		} elseif ( array_key_exists( 'visitingSpeakerId', $input ) ) {
			$data['visiting_speaker_id'] = null;
		}
		if ( array_key_exists( 'outlineId', $input ) || array_key_exists( 'customOutline', $input ) ) {
			$custom = array_key_exists( 'customOutline', $input ) && Input::boolean( $input['customOutline'], 'customOutline' );
			if ( $custom ) {
				$title = array_key_exists( 'title', $data ) ? (string) $data['title'] : Input::text( $input['title'] ?? '', 200, 'title', true );
				if ( '' === trim( $title ) ) {
					throw new Domain_Error( 'Enter a title for the custom outline.', 400, 'custom_title_required' );
				}
				$data['title']          = $title;
				$data['outline_id']     = null;
				$data['custom_outline'] = 1;
				$data['talk_number']    = null;
			} else {
				$raw = $input['outlineId'] ?? null;
				if ( null === $raw || '' === $raw ) {
					$data['outline_id']     = null;
					$data['custom_outline'] = 0;
				} else {
					$outline                = Public_Talk_Outlines::require_for_assignment( (string) $raw, $current_outline_id );
					$data['outline_id']     = $outline['id'];
					$data['custom_outline'] = 0;
					$data['talk_number']    = $outline['number'];
					$data['title']          = $outline['title'];
				}
			}
		}
		if ( ! empty( $input['programmeWrite'] ) ) {
			$data['assignment_source'] = Input::enum( $input['assignmentSource'] ?? 'manual', array( 'manual', 'auto_fill', 'import' ), 'assignmentSource' );
			$data['assignment_locked'] = (int) Input::boolean( $input['assignmentLocked'] ?? true, 'assignmentLocked' );
		} elseif ( $updating ) {
			$data['assignment_source'] = 'manual';
			$data['assignment_locked'] = 1;
		}
	}

	/**
	 * Drop an outline or visiting-speaker link that an edit has made untrue.
	 *
	 * The phone's detail edit and older apps change the number, title or a
	 * visiting speaker's name without sending outlineId or visitingSpeakerId.
	 * A kept link would later write the old outline back over the edit.
	 *
	 * @param array<string,mixed> $input   API input after programme fields.
	 * @param array<string,mixed> $data    Column values for the write.
	 * @param array<string,mixed> $current Locked current row.
	 */
	private static function drop_stale_programme_links( array $input, array &$data, array $current ): void {
		$outline_sent = array_key_exists( 'outlineId', $input ) || array_key_exists( 'customOutline', $input );
		if ( ! $outline_sent && ! empty( $current['outline_id'] ) ) {
			$stored_number  = '' === (string) ( $current['talk_number'] ?? '' ) ? null : (int) $current['talk_number'];
			$new_number     = null === ( $data['talk_number'] ?? null ) ? null : (int) $data['talk_number'];
			$number_changed = array_key_exists( 'talk_number', $data ) && $stored_number !== $new_number;
			$stored_title   = (string) ( $current['title'] ?? '' );
			$title_changed  = array_key_exists( 'title', $data ) && $stored_title !== (string) $data['title'];
			if ( $number_changed || $title_changed ) {
				$data['outline_id']     = null;
				$data['custom_outline'] = 0;
			}
		}
		if ( array_key_exists( 'visitingSpeakerId', $input ) || empty( $current['visiting_speaker_id'] ) ) {
			return;
		}
		if ( 1 === (int) ( $data['is_local'] ?? $current['is_local'] ?? 0 ) ) {
			$data['visiting_speaker_id'] = null;
			return;
		}
		if ( ! array_key_exists( 'speakerName', $input ) && ! array_key_exists( 'speakerCongregation', $input ) ) {
			return;
		}
		$stored = self::private_from_row( $current );
		foreach ( array( 'speakerName', 'speakerCongregation' ) as $key ) {
			if ( array_key_exists( $key, $input )
				&& mb_strtolower( trim( (string) $input[ $key ] ) ) !== mb_strtolower( trim( (string) ( $stored[ $key ] ?? '' ) ) ) ) {
				$data['visiting_speaker_id'] = null;
				return;
			}
		}
	}

	/**
	 * Validate and map public talk API fields to database columns.
	 *
	 * @param array<string,mixed> $input    API input.
	 * @param bool                $creating Whether a new talk is being created.
	 * @return array<string,mixed> Validated database values.
	 * @throws Domain_Error When a referenced local speaker is unavailable.
	 */
	private static function values( array $input, bool $creating ): array {
		$data = array();
		if ( $creating || array_key_exists( 'date', $input ) ) {
			$data['date'] = Input::date( $input['date'] ?? '', 'date' );
		}
		if ( array_key_exists( 'kind', $input ) ) {
			$data['kind'] = Input::enum( $input['kind'], array( self::TALK, self::LIVESTREAM ), 'kind' );
		}
		if ( $creating || array_key_exists( 'title', $input ) ) {
			$data['title'] = Input::text( $input['title'] ?? '', 200, 'title' );
		}
		foreach ( array(
			'talkNumber' => array( 'talk_number', 1, 999 ),
			'songNumber' => array( 'song_number', 1, 999 ),
		) as $api => [$column, $min, $max] ) {
			if ( array_key_exists( $api, $input ) ) {
				$data[ $column ] = null === $input[ $api ] || '' === $input[ $api ] ? null : Input::integer( $input[ $api ], $min, $max, $api );
			}
		}
		foreach ( array(
			'isLocal'     => 'is_local',
			'hasMedia'    => 'has_media',
			'hospitality' => 'hospitality',
		) as $api => $column ) {
			if ( $creating || array_key_exists( $api, $input ) ) {
				$data[ $column ] = (int) Input::boolean( $input[ $api ] ?? ( 'isLocal' === $api ), $api );
			}
		}
		if ( $creating || array_key_exists( 'status', $input ) ) {
			$data['status'] = Input::enum( $input['status'] ?? 'planned', self::STATUSES, 'status' );
		}
		if ( array_key_exists( 'speakerParticipantId', $input ) ) {
			$id                             = null === $input['speakerParticipantId'] || '' === $input['speakerParticipantId'] ? null : Input::id( $input['speakerParticipantId'], 'speakerParticipantId' );
			$data['speaker_participant_id'] = $id;
		}
		foreach ( self::INTERNAL_ASSIGNMENT_FIELDS as $api => $column ) {
			if ( array_key_exists( $api, $input ) ) {
				$data[ $column ] = null === $input[ $api ] || '' === $input[ $api ]
					? null
					: Input::id( $input[ $api ], $api );
			}
		}
		if ( array_key_exists( 'hospitalityGroupIds', $input ) ) {
			$data['hospitality_group_ids'] = self::hospitality_groups_value( $input['hospitalityGroupIds'] );
		}
		return $data;
	}

	/**
	 * The groups whose publishers may offer hospitality, as stored: active
	 * groups only, each once, at most MAX_HOSPITALITY_GROUPS, as ascending ids
	 * joined by commas. Null or an empty list names none (anyone may offer).
	 *
	 * @param mixed $value A list of group ids, or null.
	 * @throws Domain_Error When the value is not a list of active groups.
	 */
	private static function hospitality_groups_value( mixed $value ): string {
		if ( null === $value || array() === $value ) {
			return '';
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new Domain_Error( 'hospitalityGroupIds is invalid.', 400, 'invalid_hospitality_groups' );
		}
		$ids = array();
		foreach ( $value as $id ) {
			if ( ! is_int( $id ) || $id < 1 || $id > 65535 ) {
				throw new Domain_Error( 'hospitalityGroupIds is invalid.', 400, 'invalid_hospitality_groups' );
			}
			$ids[ $id ] = true;
		}
		if ( count( $ids ) > self::MAX_HOSPITALITY_GROUPS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( 'Choose at most ' . self::MAX_HOSPITALITY_GROUPS . ' groups for hospitality.', 400, 'invalid_hospitality_groups' );
		}
		$active = array_fill_keys( array_column( Groups::labels_and_choices()['choices'], 'id' ), true );
		foreach ( array_keys( $ids ) as $id ) {
			if ( ! isset( $active[ $id ] ) ) {
				throw new Domain_Error( 'A group chosen for hospitality is no longer active. Refresh and choose again.', 400, 'invalid_hospitality_groups' );
			}
		}
		$ids = array_keys( $ids );
		sort( $ids, SORT_NUMERIC );
		return implode( ',', $ids );
	}

	/**
	 * The group ids a talk's hospitality_group_ids names, ascending; anything
	 * that isn't a group id is skipped.
	 *
	 * @param string $stored Ids joined by commas, or empty.
	 * @return list<int>
	 */
	public static function stored_hospitality_group_ids( string $stored ): array {
		if ( '' === $stored ) {
			return array();
		}
		$ids = array();
		foreach ( explode( ',', $stored ) as $part ) {
			if ( 1 === preg_match( '/^[1-9][0-9]{0,4}$/', $part ) && (int) $part <= 65535 ) {
				$ids[ (int) $part ] = true;
			}
		}
		$ids = array_keys( $ids );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * After a group combination, talks that named the old group name the
	 * group it joined, so its publishers may still offer. Each such talk's
	 * version moves on, so an edit screen opened before shows a conflict
	 * instead of saving the old group back. Runs inside the combination's
	 * transaction.
	 *
	 * @param int $source_id The group that was combined into another.
	 * @param int $target_id The group it joined.
	 * @return int How many talks were changed.
	 * @throws \RuntimeException When the talks cannot be locked or changed.
	 */
	public static function reassign_hospitality_groups_for_combine( int $source_id, int $target_id ): int {
		global $wpdb;
		$table = Tables::name( 'public_talks' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, hospitality_group_ids, row_version FROM %i WHERE hospitality_group_ids <> '' AND FIND_IN_SET(%s, hospitality_group_ids) > 0 ORDER BY BINARY id LIMIT 2001 FOR UPDATE",
				$table,
				(string) $source_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'Public talks could not be locked for the group combination.' );
		}
		$now = Input::now();
		foreach ( $rows as $row ) {
			$ids = self::stored_hospitality_group_ids( (string) $row['hospitality_group_ids'] );
			$ids = array_values( array_unique( array_map( static fn( int $id ): int => $id === $source_id ? $target_id : $id, $ids ) ) );
			sort( $ids, SORT_NUMERIC );
			Db::assert_write(
				$wpdb->update(
					$table,
					array(
						'hospitality_group_ids' => implode( ',', $ids ),
						'row_version'           => self::current_row_version( $row ) + 1,
						'updated_at'            => $now,
					),
					array( 'id' => (string) $row['id'] )
				),
				'A public talk could not be moved to the combined group.'
			);
		}
		return count( $rows );
	}

	/**
	 * Decide whether a partial talk update must revalidate internal assignees.
	 *
	 * An unrelated text edit preserves an historical assignee who later became
	 * inactive or lost approval. Changing the date, locality, speaker, either
	 * internal role, or restoring a cancelled talk rechecks the complete state.
	 *
	 * @param array<string,mixed> $current Current database row.
	 * @param array<string,mixed> $data    Validated partial update.
	 */
	private static function internal_assignments_require_revalidation( array $current, array $data ): bool {
		foreach ( array( 'date', 'kind', 'is_local', 'speaker_participant_id', 'chairman_participant_id', 'watchtower_reader_participant_id', 'opening_prayer_participant_id', 'closing_prayer_participant_id' ) as $field ) {
			if ( ! array_key_exists( $field, $data ) ) {
				continue;
			}
			if ( 'is_local' === $field ) {
				$changed = (int) ( $current[ $field ] ?? 0 ) !== (int) $data[ $field ];
			} elseif ( 'kind' === $field ) {
				$changed = self::is_livestream( $current ) !== self::is_livestream( $data );
			} else {
				$changed = (string) ( $current[ $field ] ?? '' ) !== (string) ( $data[ $field ] ?? '' );
			}
			if ( $changed ) {
				return true;
			}
		}
		return 'cancelled' === (string) ( $current['status'] ?? '' )
			&& array_key_exists( 'status', $data )
			&& 'cancelled' !== (string) $data['status'];
	}

	/**
	 * Save the conductor of the talk's weekend when he is sent along, and refuse
	 * a chairman or reader who conducts that day.
	 *
	 * Only what this save changes is checked: a weekend that already had one man
	 * for both shows "Conductor needed", and does not stop another change. A
	 * weekend that is over is history, and a cancelled talk has no parts.
	 *
	 * @param array<string,mixed>      $input   API input; `conductorParticipantId` is the brother, or null for the regular conductor.
	 * @param array<string,mixed>|null $current Stored talk, or null for a new one.
	 * @param array<string,mixed>      $state   Complete database-style talk state as it will be.
	 * @throws Domain_Error When one man would conduct and have another part that day.
	 */
	private static function settle_conductor( array $input, ?array $current, array $state ): void {
		if ( self::is_livestream( $state ) ) {
			// Nobody conducts then. A brother chosen for that week stays chosen, should the talk come back.
			return;
		}
		$date   = (string) Input::date( $state['date'] ?? '', 'date' );
		$active = 'cancelled' !== (string) ( $state['status'] ?? '' );
		$roles  = array(
			'chairman'          => $active ? (string) ( $state['chairman_participant_id'] ?? '' ) : '',
			'watchtower_reader' => $active ? (string) ( $state['watchtower_reader_participant_id'] ?? '' ) : '',
		);
		if ( array_key_exists( 'conductorParticipantId', $input ) ) {
			$chosen = $input['conductorParticipantId'];
			Watchtower_Conductors::choose_in_transaction(
				$date,
				null === $chosen || '' === $chosen ? null : Input::id( $chosen, 'conductorParticipantId' ),
				array(
					'id'     => null === $current ? null : (string) $current['id'],
					'duties' => array_flip( array_filter( $roles ) ),
				)
			);
		}
		if ( $date < Input::today() ) {
			return;
		}
		$moved = null === $current || $date !== (string) $current['date'] || 'cancelled' === (string) $current['status'] || self::is_livestream( $current );
		foreach ( $roles as $role => $participant_id ) {
			if ( $moved || (string) ( $current[ $role . '_participant_id' ] ?? '' ) !== $participant_id ) {
				Watchtower_Conductors::assert_may_take( $date, $participant_id, $role );
			}
		}
	}

	/**
	 * Determine whether an update replaces or newly links the local speaker.
	 *
	 * @param array<string,mixed> $current     Current database row.
	 * @param array<string,mixed> $prospective Complete prospective database row.
	 */
	private static function local_speaker_assignment_changed( array $current, array $prospective ): bool {
		return (int) ( $current['is_local'] ?? 0 ) !== (int) ( $prospective['is_local'] ?? 0 )
			|| (string) ( $current['speaker_participant_id'] ?? '' ) !== (string) ( $prospective['speaker_participant_id'] ?? '' );
	}

	/**
	 * Validate the complete prospective weekend internal-assignment state.
	 *
	 * @param array<string,mixed> $state                       Complete database-style talk state.
	 * @param bool                $enforce_eligibility         Whether all active appointment and availability rules apply.
	 * @param bool                $allow_unlinked_local        Whether one unchanged legacy local speaker may remain unlinked.
	 * @param bool                $enforce_speaker_eligibility Whether a replacement local speaker must meet current rules.
	 * @return array<string,mixed>|null Locked linked local-speaker row, when present.
	 * @throws Domain_Error When an assignee is missing, unauthorized, duplicated, or ineligible.
	 * @throws \RuntimeException When an assignee cannot be locked or decrypted safely.
	 */
	private static function assert_internal_assignments_valid(
		array $state,
		bool $enforce_eligibility,
		bool $allow_unlinked_local = false,
		bool $enforce_speaker_eligibility = false
	): ?array {
		global $wpdb;
		self::assert_internal_assignment_structure( $state, $allow_unlinked_local );
		$assignments     = array(
			'chairman'          => (string) ( $state['chairman_participant_id'] ?? '' ),
			'watchtower_reader' => (string) ( $state['watchtower_reader_participant_id'] ?? '' ),
			'opening_prayer'    => (string) ( $state['opening_prayer_participant_id'] ?? '' ),
			'closing_prayer'    => (string) ( $state['closing_prayer_participant_id'] ?? '' ),
		);
		$participant_ids = array_values( array_filter( $assignments, static fn( string $value ): bool => '' !== $value ) );
		$date            = Input::date( $state['date'] ?? '', 'date' );
		$speaker_id      = 1 === (int) ( $state['is_local'] ?? 0 ) ? (string) ( $state['speaker_participant_id'] ?? '' ) : '';
		$all_ids         = '' === $speaker_id ? $participant_ids : array_merge( array( $speaker_id ), $participant_ids );
		if ( 'cancelled' !== (string) ( $state['status'] ?? '' ) && array() !== $all_ids ) {
			$reserved = self::same_date_duty_participant_ids(
				$date,
				isset( $state['id'] ) ? Input::id( $state['id'], 'id' ) : null,
				true
			);
			if ( array_intersect( $all_ids, $reserved ) ) {
				throw new Domain_Error( 'A selected participant already has a public-talk duty on this date.', 409, 'talk_assignment_conflict' );
			}
			if ( array_intersect( $all_ids, Public_Talk_Away::participant_ids_on( $date ) ) ) {
				// Same code as above: the Android app shows its message word for word.
				throw new Domain_Error( 'A selected participant is giving a public talk away on this date.', 409, 'talk_assignment_conflict' );
			}
		}
		if ( array() === $all_ids ) {
			return null;
		}

		$rows = array();
		$ids  = array_values( array_unique( $all_ids ) );
		sort( $ids, SORT_STRING );
		foreach ( $ids as $participant_id ) {
			Db::clear_error();
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'participants' ), $participant_id ),
				ARRAY_A
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'A public-talk assignee could not be locked safely.' );
			}
			if ( ! is_array( $row ) ) {
				throw new Domain_Error( 'A selected public-talk assignee no longer exists.', 409, 'talk_assignee_missing' );
			}
			Security::require_group( (int) $row['group_id'], 'clm_manage_public_talks' );
			$rows[ $participant_id ] = Participants::rules_row( $row );
		}

		if (
			'' !== $speaker_id
			&& ( $enforce_eligibility || $enforce_speaker_eligibility )
			&& ! self::eligible_local_speaker( $rows[ $speaker_id ], $date, self::is_weekend_date( $date ) )
		) {
			throw new Domain_Error( 'Local speaker must be an active, available elder or ministerial servant in an authorized group.', 409, 'talk_speaker_ineligible' );
		}
		if ( ! $enforce_eligibility ) {
			return '' === $speaker_id ? null : $rows[ $speaker_id ];
		}
		foreach ( $assignments as $role => $participant_id ) {
			if ( '' === $participant_id ) {
				continue;
			}
			if ( ! self::eligible_internal_assignment( $rows[ $participant_id ], $role, $date ) ) {
				$message = match ( $role ) {
					'chairman'          => 'Weekend meeting chairman must be an active, available approved elder or ministerial servant.',
					'watchtower_reader' => 'Watchtower reader must be active, available, and approved for that assignment.',
					default             => 'A prayer is given by an active, available brother who is approved for prayer.',
				};
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal messages become JSON errors; no HTML is emitted here.
				throw new Domain_Error( $message, 409, 'talk_assignee_ineligible' );
			}
		}
		return '' === $speaker_id ? null : $rows[ $speaker_id ];
	}

	/**
	 * Enforce date, locality, and within-record separation without rechecking eligibility.
	 *
	 * This always runs on update so historical inactive assignees can be retained,
	 * while malformed weekday or duplicate-role states cannot be resaved.
	 *
	 * @param array<string,mixed> $state                Complete database-style talk state.
	 * @param bool                $allow_unlinked_local Whether an unchanged legacy local speaker may remain unlinked.
	 * @throws Domain_Error When locality, weekday, or within-record separation is invalid.
	 */
	private static function assert_internal_assignment_structure( array $state, bool $allow_unlinked_local ): void {
		$date        = Input::date( $state['date'] ?? '', 'date' );
		$is_local    = 1 === (int) ( $state['is_local'] ?? 0 );
		$speaker_id  = (string) ( $state['speaker_participant_id'] ?? '' );
		$chairman_id = (string) ( $state['chairman_participant_id'] ?? '' );
		$reader_id   = (string) ( $state['watchtower_reader_participant_id'] ?? '' );
		if ( self::is_livestream( $state ) ) {
			self::assert_livestream_structure( $state, (string) $date );
			return;
		}
		if ( $is_local && '' === $speaker_id && ! $allow_unlinked_local ) {
			throw new Domain_Error( 'Choose the linked local speaker participant.', 409, 'local_speaker_required' );
		}
		if ( ! $is_local && '' !== $speaker_id ) {
			throw new Domain_Error( 'A visiting speaker cannot be linked to a local participant.', 409, 'visiting_speaker_link' );
		}
		if ( ( '' !== $chairman_id || '' !== $reader_id ) && ! self::is_weekend_date( $date ) ) {
			$weekend_day = Congregation_Profile::weekday_label( (string) Congregation_Profile::values()['weekendMeetingDay'] );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Profile weekday labels are allowlisted and the exception is serialized as JSON.
			throw new Domain_Error( sprintf( 'Weekend chairman and Watchtower reader assignments can only be saved on the configured %s meeting day.', $weekend_day ), 409, 'talk_assignment_not_sunday' );
		}
		$all_ids = array_values( array_filter( array( $is_local ? $speaker_id : '', $chairman_id, $reader_id ) ) );
		if ( count( $all_ids ) !== count( array_unique( $all_ids ) ) ) {
			throw new Domain_Error( 'The speaker, weekend chairman, and Watchtower reader must be different people.', 409, 'talk_assignment_conflict' );
		}
	}

	/**
	 * Return internal duty holders on other non-cancelled talks for one date.
	 *
	 * Runtime writes lock the matching rows so two concurrent saves cannot assign
	 * the same participant to different public-talk records on the same weekend date.
	 * The selector uses the read-only form to avoid offering already-reserved people.
	 *
	 * @param string      $date       Public-talk date.
	 * @param string|null $exclude_id Current talk identifier during an update.
	 * @param bool        $for_update Whether matching rows must be locked.
	 * @return list<string> Unique participant identifiers.
	 * @throws \RuntimeException When the bounded authoritative read fails.
	 */
	private static function same_date_duty_participant_ids( string $date, ?string $exclude_id, bool $for_update ): array {
		global $wpdb;
		$sql  = 'SELECT id,is_local,speaker_participant_id,chairman_participant_id,watchtower_reader_participant_id,
			opening_prayer_participant_id,closing_prayer_participant_id
			FROM %i WHERE date = %s AND status <> %s';
		$args = array( Tables::name( 'public_talks' ), $date, 'cancelled' );
		if ( null !== $exclude_id ) {
			$sql   .= ' AND id <> %s';
			$args[] = $exclude_id;
		}
		$sql .= ' ORDER BY id LIMIT 2001';
		if ( $for_update ) {
			$sql .= ' FOR UPDATE';
		}
		Db::clear_error();
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL with an optional fixed predicate is prepared immediately.
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Existing public-talk duties could not be checked safely.' );
		}
		if ( count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'The same-date public-talk duty set is too large.' );
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$values = array(
				1 === (int) ( $row['is_local'] ?? 0 ) ? $row['speaker_participant_id'] ?? null : null,
				$row['chairman_participant_id'] ?? null,
				$row['watchtower_reader_participant_id'] ?? null,
				$row['opening_prayer_participant_id'] ?? null,
				$row['closing_prayer_participant_id'] ?? null,
			);
			foreach ( $values as $value ) {
				$id = trim( (string) $value );
				if ( '' !== $id ) {
					$ids[ $id ] = true;
				}
			}
		}
		return array_keys( $ids );
	}

	/**
	 * Apply the linked local-speaker availability rules.
	 *
	 * Non-weekend legacy public-talk dates still enforce active membership dates,
	 * while configured weekend dates also honor weekend away periods.
	 *
	 * @param array<string,mixed> $participant Participant rules row.
	 * @param string|null         $date        Optional talk date.
	 * @param bool                $is_weekend  Whether the supplied date is the configured weekend day.
	 */
	private static function eligible_local_speaker( array $participant, ?string $date, bool $is_weekend ): bool {
		if (
			empty( $participant['active'] )
			|| ( empty( $participant['is_elder'] ) && empty( $participant['is_ministerial_servant'] ) )
		) {
			return false;
		}
		return self::available_for_talk( $participant, $date, $is_weekend );
	}

	/**
	 * Whether a publisher is with the congregation, and not away, on a talk's date.
	 *
	 * Away dates count on the configured weekend day only. This is the rule for
	 * a local speaker and for the hospitality host.
	 *
	 * @param array<string,mixed> $participant Participant rules row.
	 * @param string|null         $date        Optional talk date.
	 * @param bool                $is_weekend  Whether the supplied date is the configured weekend day.
	 */
	public static function available_for_talk( array $participant, ?string $date, bool $is_weekend ): bool {
		if ( null === $date ) {
			return true;
		}
		if ( ! empty( $participant['join_date'] ) && $date < (string) $participant['join_date'] ) {
			return false;
		}
		if ( ! empty( $participant['leave_date'] ) && $date > (string) $participant['leave_date'] ) {
			return false;
		}
		return ! $is_weekend || Schedule::available_on_date_for_rules( $participant, $date, 'weekend' );
	}

	/**
	 * Apply the authoritative rules for one internal weekend duty.
	 *
	 * @param array<string,mixed> $participant Decrypted participant rules row.
	 * @param string              $role        Internal role key.
	 * @param string|null         $date        Weekend date, or null for an unfiltered selector.
	 * @throws \LogicException When an internal caller supplies an unknown role.
	 */
	private static function eligible_internal_assignment( array $participant, string $role, ?string $date ): bool {
		if ( empty( $participant['active'] ) ) {
			return false;
		}
		if ( 'chairman' === $role ) {
			if (
				'M' !== (string) ( $participant['gender'] ?? '' )
				|| empty( $participant['is_approved_sunday_chairman'] )
				|| ( empty( $participant['is_elder'] ) && empty( $participant['is_ministerial_servant'] ) )
			) {
				return false;
			}
		} elseif ( 'watchtower_reader' === $role ) {
			if ( empty( $participant['is_approved_watchtower_reader'] ) ) {
				return false;
			}
		} elseif ( in_array( $role, array( 'opening_prayer', 'closing_prayer' ), true ) ) {
			// As for the prayers of the midweek meeting.
			if (
				'M' !== (string) ( $participant['gender'] ?? '' )
				|| empty( $participant['is_approved_prayer'] )
				|| ! empty( $participant['is_excluded_from_meeting_parts'] )
			) {
				return false;
			}
		} else {
			throw new \LogicException( 'Unknown internal public-talk assignment role.' );
		}
		return null === $date || Schedule::available_on_date_for_rules( $participant, $date, 'weekend' );
	}

	/**
	 * Determine whether an ISO date uses the configured weekend meeting weekday.
	 *
	 * @param string $date Validated ISO calendar date.
	 */
	public static function is_weekend_date( string $date ): bool {
		$calendar = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
		if ( false === $calendar || $calendar->format( 'Y-m-d' ) !== $date ) {
			return false;
		}
		$profile = Congregation_Profile::values();
		return (string) Congregation_Profile::weekday_iso( (string) $profile['weekendMeetingDay'] ) === $calendar->format( 'N' );
	}

	/**
	 * Shape a minimal participant selector option.
	 *
	 * @param array<string,mixed> $row                    Participant database row with group label.
	 * @param string|null         $last_assigned_date     Most recent weekend duty date in the lookback window.
	 * @param string|null         $last_assigned_for_role Most recent date in this specific weekend role.
	 * @param int                 $recent_count           Count of weekend duties in the lookback window.
	 * @return array{id:string,name:string,groupId:int,groupLabel:string,lastAssignedDate:?string,lastAssignedForRole:?string,recentCount:int}
	 */
	private static function candidate_projection(
		array $row,
		?string $last_assigned_date = null,
		?string $last_assigned_for_role = null,
		int $recent_count = 0
	): array {
		return array(
			'id'                  => (string) $row['id'],
			'name'                => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
			'groupId'             => (int) $row['group_id'],
			'groupLabel'          => (string) ( $row['group_label'] ?? '' ),
			'lastAssignedDate'    => $last_assigned_date,
			'lastAssignedForRole' => $last_assigned_for_role,
			'recentCount'         => max( 0, $recent_count ),
		);
	}

	/**
	 * Compute recent weekend duty history in the six months before a target date.
	 *
	 * @param string      $date            Target ISO date.
	 * @param string|null $exclude_talk_id Optional talk ID being edited.
	 * @return array{lastAssigned:array<string,string>,roleLastAssigned:array<string,string>,recentCount:array<string,int>}
	 * @throws \RuntimeException When weekend history cannot be read safely.
	 */
	private static function weekend_recency_history( string $date, ?string $exclude_talk_id = null ): array {
		global $wpdb;
		$target = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
		if ( false === $target || $target->format( 'Y-m-d' ) !== $date ) {
			return array(
				'lastAssigned'     => array(),
				'roleLastAssigned' => array(),
				'recentCount'      => array(),
			);
		}
		$window_start = $target->modify( '-6 months' )->format( 'Y-m-d' );
		$talks_table  = Tables::name( 'public_talks' );
		$hosts_table  = Tables::name( 'public_talk_hosts' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, t.date, t.is_local, t.speaker_participant_id, t.chairman_participant_id,
					t.watchtower_reader_participant_id, t.opening_prayer_participant_id,
					t.closing_prayer_participant_id, h.participant_id AS host_participant_id
				 FROM %i t
				 LEFT JOIN %i h ON h.talk_id = t.id
				 WHERE t.status <> 'cancelled' AND t.date >= %s AND t.date < %s
				 ORDER BY t.date DESC, t.id DESC
				 LIMIT 2001",
				$talks_table,
				$hosts_table,
				$window_start,
				$date
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Public-talk assignment history could not be loaded safely.' );
		}
		$last_assigned      = array();
		$role_last_assigned = array();
		$recent_count       = array();
		$record             = static function ( string $participant_id, string $role_key, string $talk_date ) use ( &$last_assigned, &$role_last_assigned, &$recent_count ): void {
			if ( '' === $participant_id || '' === $talk_date ) {
				return;
			}
			if ( ! isset( $last_assigned[ $participant_id ] ) || $talk_date > $last_assigned[ $participant_id ] ) {
				$last_assigned[ $participant_id ] = $talk_date;
			}
			$compound = $participant_id . '|' . $role_key;
			if ( ! isset( $role_last_assigned[ $compound ] ) || $talk_date > $role_last_assigned[ $compound ] ) {
				$role_last_assigned[ $compound ] = $talk_date;
			}
			$recent_count[ $participant_id ] = ( $recent_count[ $participant_id ] ?? 0 ) + 1;
		};
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$row_id = (string) ( $row['id'] ?? '' );
			if ( null !== $exclude_talk_id && '' !== $row_id && $row_id === $exclude_talk_id ) {
				continue;
			}
			$talk_date = (string) ( $row['date'] ?? '' );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $talk_date ) ) {
				continue;
			}
			if ( ! empty( $row['is_local'] ) && ! empty( $row['speaker_participant_id'] ) ) {
				$record( (string) $row['speaker_participant_id'], 'speaker', $talk_date );
			}
			if ( ! empty( $row['chairman_participant_id'] ) ) {
				$record( (string) $row['chairman_participant_id'], 'chairman', $talk_date );
			}
			if ( ! empty( $row['watchtower_reader_participant_id'] ) ) {
				$record( (string) $row['watchtower_reader_participant_id'], 'watchtower_reader', $talk_date );
			}
			if ( ! empty( $row['opening_prayer_participant_id'] ) ) {
				$record( (string) $row['opening_prayer_participant_id'], 'prayer', $talk_date );
			}
			if ( ! empty( $row['closing_prayer_participant_id'] ) ) {
				$record( (string) $row['closing_prayer_participant_id'], 'prayer', $talk_date );
			}
			if ( ! empty( $row['host_participant_id'] ) ) {
				$record( (string) $row['host_participant_id'], 'hospitality', $talk_date );
			}
		}
		return array(
			'lastAssigned'     => $last_assigned,
			'roleLastAssigned' => $role_last_assigned,
			'recentCount'      => $recent_count,
		);
	}

	/**
	 * Order weekend candidates: conflict-free first, never-assigned / least-recently assigned next,
	 * then lowest recent count, and finally last name, first name, and ID.
	 *
	 * @param array<string,mixed>                           $left       First candidate.
	 * @param array<string,mixed>                           $right      Second candidate.
	 * @param array<string,array{last:string,first:string}> $sort_names Name lookup by participant ID.
	 */
	private static function compare_weekend_candidates( array $left, array $right, array $sort_names ): int {
		$rank     = static function ( array $candidate ): int {
			if ( ! empty( $candidate['conductsWatchtower'] ) ) {
				return 2;
			}
			if ( ! empty( $candidate['onSupportRoster'] ) || ! empty( $candidate['alsoConductsWatchtower'] ) ) {
				return 1;
			}
			return 0;
		};
		$conflict = $rank( $left ) <=> $rank( $right );
		if ( 0 !== $conflict ) {
			return $conflict;
		}

		$left_last  = (string) ( $left['lastAssignedDate'] ?? '' );
		$right_last = (string) ( $right['lastAssignedDate'] ?? '' );
		if ( '' === $left_last || '' === $right_last ) {
			if ( $left_last !== $right_last ) {
				return '' === $left_last ? -1 : 1;
			}
		} else {
			$recency = strcmp( $left_last, $right_last );
			if ( 0 !== $recency ) {
				return $recency;
			}
		}

		$count = (int) ( $left['recentCount'] ?? 0 ) <=> (int) ( $right['recentCount'] ?? 0 );
		if ( 0 !== $count ) {
			return $count;
		}

		$left_id    = (string) ( $left['id'] ?? '' );
		$right_id   = (string) ( $right['id'] ?? '' );
		$left_name  = $sort_names[ $left_id ] ?? array(
			'last'  => (string) ( $left['name'] ?? '' ),
			'first' => '',
		);
		$right_name = $sort_names[ $right_id ] ?? array(
			'last'  => (string) ( $right['name'] ?? '' ),
			'first' => '',
		);
		return strcasecmp(
			$left_name['last'] . "\0" . $left_name['first'] . "\0" . $left_id,
			$right_name['last'] . "\0" . $right_name['first'] . "\0" . $right_id
		);
	}

	/**
	 * Replace local-speaker identity fields with the authoritative participant row.
	 *
	 * @param array<string,string> $payload Private talk payload.
	 * @param array<string,mixed>  $speaker Locked linked participant row.
	 * @return array<string,string> Private payload with authoritative local identity.
	 */
	private static function linked_speaker_private_values( array $payload, array $speaker ): array {
		$payload['speakerName']         = Input::text(
			trim( (string) ( $speaker['first_name'] ?? '' ) . ' ' . (string) ( $speaker['last_name'] ?? '' ) ),
			120,
			'speakerName',
			true
		);
		$congregation                   = Congregation_Profile::congregation_name();
		$payload['speakerCongregation'] = Input::text( mb_substr( $congregation, 0, 120 ), 120, 'speakerCongregation' );
		return $payload;
	}

	/**
	 * Lock and authorize a linked speaker for identity refresh without rechecking eligibility.
	 *
	 * This lets an unrelated edit retain an inactive historical assignment while
	 * still preventing client-supplied name drift from the linked participant.
	 *
	 * @param string $participant_id Linked participant identifier.
	 * @return array<string,mixed> Locked participant identity row.
	 * @throws Domain_Error When the linked participant no longer exists.
	 * @throws \RuntimeException When the identity row cannot be read safely.
	 */
	private static function locked_linked_speaker_identity( string $participant_id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,group_id,first_name,last_name FROM %i WHERE id = %s FOR UPDATE',
				Tables::name( 'participants' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The linked local-speaker identity could not be locked safely.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'The linked local speaker no longer exists.', 409, 'talk_speaker_missing' );
		}
		Security::require_group( (int) $row['group_id'], 'clm_manage_public_talks' );
		return $row;
	}

	/**
	 * Merge private speaker fields with the current encrypted values.
	 *
	 * @param array<string,mixed> $input   API input.
	 * @param array<string,mixed> $current Current private values.
	 * @return array<string,mixed> Validated private speaker values.
	 * @throws Domain_Error When the speaker email is invalid.
	 */
	private static function private_values( array $input, array $current ): array {
		$out = array(
			'speakerName'         => (string) ( $current['speakerName'] ?? '' ),
			'speakerCongregation' => (string) ( $current['speakerCongregation'] ?? '' ),
			'speakerEmail'        => (string) ( $current['speakerEmail'] ?? '' ),
			'mediaNotes'          => (string) ( $current['mediaNotes'] ?? '' ),
			'notes'               => (string) ( $current['notes'] ?? '' ),
		);
		foreach ( array(
			'speakerName'         => 120,
			'speakerCongregation' => 120,
			'speakerEmail'        => 254,
		) as $key => $max ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = Input::text( $input[ $key ], $max, $key );
			}
		}
		foreach ( array(
			'mediaNotes' => 1000,
			'notes'      => 2000,
		) as $key => $max ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = Input::textarea( $input[ $key ], $max, $key );
			}
		}
		if ( '' !== $out['speakerEmail'] && ! is_email( $out['speakerEmail'] ) ) {
			throw new Domain_Error( 'speakerEmail is invalid.' );
		}
		$out['speakerEmail'] = strtolower( $out['speakerEmail'] );
		return $out;
	}

	/**
	 * Resolve the display name of a talk's speaker from a raw public_talks row.
	 *
	 * Uses the joined participant name for linked local talks and falls back to
	 * decrypting the private speaker payload for visiting or unlinked talks.
	 *
	 * @param array<string,mixed> $row Raw public-talk row with optional linked_speaker_first_name/last_name.
	 * @return string|null Speaker display name, or null when empty or unreadable.
	 */
	public static function speaker_name_from_row( array $row ): ?string {
		$linked_speaker_name = trim( (string) ( $row['linked_speaker_first_name'] ?? '' ) . ' ' . (string) ( $row['linked_speaker_last_name'] ?? '' ) );
		if ( ! empty( $row['is_local'] ) && '' !== $linked_speaker_name ) {
			return $linked_speaker_name;
		}
		try {
			$private = self::private_from_row( $row );
			$name    = trim( (string) ( $private['speakerName'] ?? '' ) );
		} catch ( \Throwable ) {
			$name = trim( (string) ( $row['speaker_name'] ?? '' ) );
		}
		return '' === $name ? null : $name;
	}

	/**
	 * Decrypt private speaker values from a public-talk row.
	 *
	 * @param array<string,mixed> $row Public-talk database row.
	 * @return array<string,mixed> Decrypted private values.
	 */
	private static function private_from_row( array $row ): array {
		if ( ! empty( $row['speaker_payload_encrypted'] ) ) {
			return Security::decrypt_json( (string) $row['speaker_payload_encrypted'], 'talk.speaker', (string) $row['id'], null );
		}
		return array(
			'speakerName'         => (string) ( $row['speaker_name'] ?? '' ),
			'speakerCongregation' => (string) ( $row['speaker_congregation'] ?? '' ),
			'speakerEmail'        => (string) ( $row['speaker_email'] ?? '' ),
			'mediaNotes'          => (string) ( $row['media_notes'] ?? '' ),
			'notes'               => (string) ( $row['notes'] ?? '' ),
		);
	}

	/**
	 * Load one raw public-talk row.
	 *
	 * @param string $id Public-talk identifier.
	 * @return array<string,mixed> Raw public-talk row.
	 * @throws Domain_Error When the public talk does not exist.
	 */
	private static function row( string $id ): array {
		global $wpdb;
		$id           = Input::id( $id );
		$table        = Tables::name( 'public_talks' );
		$participants = Tables::name( 'participants' );
		$row          = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT t.*, speaker.first_name AS linked_speaker_first_name, speaker.last_name AS linked_speaker_last_name,
					chairman.first_name AS chairman_first_name, chairman.last_name AS chairman_last_name,
					reader.first_name AS watchtower_reader_first_name, reader.last_name AS watchtower_reader_last_name,
					opening.first_name AS opening_prayer_first_name, opening.last_name AS opening_prayer_last_name,
					closing.first_name AS closing_prayer_first_name, closing.last_name AS closing_prayer_last_name
				 FROM %i t
				 LEFT JOIN %i speaker ON speaker.id = t.speaker_participant_id
				 LEFT JOIN %i chairman ON chairman.id = t.chairman_participant_id
				 LEFT JOIN %i reader ON reader.id = t.watchtower_reader_participant_id
				 LEFT JOIN %i opening ON opening.id = t.opening_prayer_participant_id
				 LEFT JOIN %i closing ON closing.id = t.closing_prayer_participant_id
				 WHERE t.id = %s',
				$table,
				$participants,
				$participants,
				$participants,
				$participants,
				$participants,
				$id
			),
			ARRAY_A
		);
		if ( ! $row ) {
			throw new Domain_Error( 'Public talk not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Shape a raw public-talk row for the authenticated API.
	 *
	 * @param array<string,mixed> $r Raw public-talk row.
	 * @return array<string,mixed> API-safe public-talk record.
	 */
	private static function shape( array $r ): array {
		$private             = self::private_from_row( $r );
		$linked_speaker_name = trim( (string) ( $r['linked_speaker_first_name'] ?? '' ) . ' ' . (string) ( $r['linked_speaker_last_name'] ?? '' ) );
		$chairman_name       = trim( (string) ( $r['chairman_first_name'] ?? '' ) . ' ' . (string) ( $r['chairman_last_name'] ?? '' ) );
		$reader_name         = trim( (string) ( $r['watchtower_reader_first_name'] ?? '' ) . ' ' . (string) ( $r['watchtower_reader_last_name'] ?? '' ) );
		$draft_roles         = 'cancelled' === (string) $r['status'] ? array() : self::draft_role_names( $r );
		return array(
			'id'                            => $r['id'],
			'date'                          => $r['date'],
			'talkNumber'                    => null === $r['talk_number'] ? null : (int) $r['talk_number'],
			'title'                         => $r['title'],
			'speakerName'                   => (bool) $r['is_local'] && '' !== $linked_speaker_name ? $linked_speaker_name : $private['speakerName'],
			'speakerCongregation'           => $private['speakerCongregation'],
			'isLocal'                       => (bool) $r['is_local'],
			'speakerParticipantId'          => $r['speaker_participant_id'],
			'chairmanParticipantId'         => $r['chairman_participant_id'] ?? null,
			'chairmanName'                  => '' === $chairman_name ? null : $chairman_name,
			'watchtowerReaderParticipantId' => $r['watchtower_reader_participant_id'] ?? null,
			'watchtowerReaderName'          => '' === $reader_name ? null : $reader_name,
			'kind'                          => self::is_livestream( $r ) ? self::LIVESTREAM : self::TALK,
			'openingPrayerParticipantId'    => $r['opening_prayer_participant_id'] ?? null,
			'openingPrayerName'             => self::joined_name( $r, 'opening_prayer' ),
			'closingPrayerParticipantId'    => $r['closing_prayer_participant_id'] ?? null,
			'closingPrayerName'             => self::joined_name( $r, 'closing_prayer' ),
			'songNumber'                    => null === $r['song_number'] ? null : (int) $r['song_number'],
			'hasMedia'                      => (bool) $r['has_media'],
			'mediaNotes'                    => $private['mediaNotes'],
			'hospitality'                   => (bool) $r['hospitality'],
			'hospitalityGroupIds'           => self::stored_hospitality_group_ids( (string) ( $r['hospitality_group_ids'] ?? '' ) ),
			'outlineId'                     => empty( $r['outline_id'] ) ? null : (string) $r['outline_id'],
			'customOutline'                 => 1 === (int) ( $r['custom_outline'] ?? 0 ),
			'assignmentSource'              => (string) ( $r['assignment_source'] ?? 'manual' ),
			'assignmentLocked'              => ! array_key_exists( 'assignment_locked', $r ) || 1 === (int) $r['assignment_locked'],
			'visitingSpeakerId'             => empty( $r['visiting_speaker_id'] ) ? null : (string) $r['visiting_speaker_id'],
			'status'                        => $r['status'],
			'notes'                         => $private['notes'],
			'speakerEmail'                  => $private['speakerEmail'],
			'reminded7At'                   => $r['reminded7_at'],
			'reminded1At'                   => $r['reminded1_at'],
			'createdAt'                     => $r['created_at'],
			'updatedAt'                     => $r['updated_at'],
			'rowVersion'                    => max( 1, (int) ( $r['row_version'] ?? 1 ) ),
		) + ( array() === $draft_roles ? array() : array( 'draftRoles' => $draft_roles ) );
	}

	/**
	 * Leave out the news of a part at a weekend meeting that an event cancels,
	 * and of the speaker's and the host's part when the circuit overseer speaks.
	 *
	 * Someone whose part is moved to such a date is told that he no longer has
	 * it on the old one.
	 *
	 * @param string                                                                                                                               $talk_id The talk, as it is saved now.
	 * @param list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string,context?:string}> $events  Its inbox events.
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string,context?:string}>
	 */
	private static function events_for_held_talk( string $talk_id, array $events ): array {
		$parts = array();
		try {
			foreach ( array_unique( array_filter( array_merge( array_column( $events, 'occurrenceDate' ), array_column( $events, 'previousDate' ) ) ) ) as $date ) {
				$parts[ $date ] = Weekend_Meetings::talks_not_held(
					array(
						array(
							'id'   => $talk_id,
							'date' => $date,
						),
					)
				)[ $talk_id ] ?? null;
			}
		} catch ( \Throwable ) {
			// The talk is saved: news too much is better than none.
			return $events;
		}
		$out = array();
		foreach ( $events as $event ) {
			if ( self::part_not_held( $event['label'], $parts[ (string) $event['occurrenceDate'] ] ?? null ) && 'assignment_removed' !== $event['kind'] ) {
				if ( 'assignment_moved' !== $event['kind'] || self::part_not_held( $event['label'], $parts[ (string) $event['previousDate'] ] ?? null ) ) {
					continue;
				}
				$event['kind']           = 'assignment_removed';
				$event['occurrenceDate'] = $event['previousDate'];
				$event['previousDate']   = null;
			}
			$out[] = $event;
		}
		return $out;
	}

	/**
	 * What a notice calls one part of a talk, and what it says with it: for the
	 * speaker, the number and title of his talk.
	 *
	 * @param string              $role speaker, chairman, watchtower_reader, hospitality_host, opening_prayer or closing_prayer.
	 * @param array<string,mixed> $row  Talk row.
	 * @return array{0:string,1:string} Label and context.
	 */
	private static function role_info( string $role, array $row ): array {
		$label = match ( $role ) {
			'speaker'           => self::SPEAKER_LABEL,
			'chairman'          => 'Weekend meeting chairman',
			'watchtower_reader' => 'Watchtower reader',
			'hospitality_host'  => self::HOST_LABEL,
			'opening_prayer'    => 'Opening prayer',
			'closing_prayer'    => 'Closing prayer',
			default             => 'Public talk',
		};
		$ctx = in_array( $role, array( 'opening_prayer', 'closing_prayer' ), true ) ? self::livestream_title( $row ) : '';
		if ( 'speaker' === $role ) {
			$title = trim( (string) ( $row['title'] ?? '' ) );
			$num   = $row['talk_number'] ?? null;
			if ( null !== $num && '' !== (string) $num && '' !== $title ) {
				$ctx = 'No. ' . (int) $num . ' — ' . $title;
			} elseif ( '' !== $title ) {
				$ctx = $title;
			} elseif ( null !== $num && '' !== (string) $num ) {
				$ctx = 'No. ' . (int) $num;
			}
		}
		return array( $label, $ctx );
	}

	/**
	 * Build inbox notification descriptors for a public talk create, update, or delete.
	 *
	 * A name that waits to be published is no name, before and after: nobody
	 * else knows of it.
	 *
	 * @param array<string,mixed>|null $before Row before write.
	 * @param array<string,mixed>|null $after  Row after write.
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string,context?:string}>
	 */
	private static function talk_notification_events( ?array $before, ?array $after ): array {
		$extract = static function ( ?array $row ): array {
			if ( ! is_array( $row ) || 'cancelled' === (string) ( $row['status'] ?? '' ) ) {
				return array_fill_keys( array_keys( self::DRAFT_ROLES ), '' );
			}
			$people = array(
				'speaker'           => 1 === (int) ( $row['is_local'] ?? 0 ) ? (string) ( $row['speaker_participant_id'] ?? '' ) : '',
				'chairman'          => (string) ( $row['chairman_participant_id'] ?? '' ),
				'watchtower_reader' => (string) ( $row['watchtower_reader_participant_id'] ?? '' ),
				'hospitality_host'  => 1 !== (int) ( $row['is_local'] ?? 0 ) ? (string) ( $row['hospitality_host_participant_id'] ?? '' ) : '',
				'opening_prayer'    => (string) ( $row['opening_prayer_participant_id'] ?? '' ),
				'closing_prayer'    => (string) ( $row['closing_prayer_participant_id'] ?? '' ),
			);
			foreach ( $people as $role => $id ) {
				$people[ $role ] = self::role_waits( $row, $role ) ? '' : $id;
			}
			return $people;
		};

		$old_roles = $extract( $before );
		$new_roles = $extract( $after );
		$old_date  = is_array( $before ) ? (string) ( $before['date'] ?? '' ) : '';
		$new_date  = is_array( $after ) ? (string) ( $after['date'] ?? '' ) : '';
		$events    = array();

		foreach ( array_keys( self::DRAFT_ROLES ) as $role ) {
			$old_pid = $old_roles[ $role ];
			$new_pid = $new_roles[ $role ];
			if ( $old_pid !== $new_pid ) {
				if ( '' !== $old_pid && is_array( $before ) ) {
					[ $label, $ctx ] = self::role_info( $role, $before );
					$events[]        = array(
						'recipientId'    => $old_pid,
						'kind'           => 'assignment_removed',
						'category'       => 'public_talk',
						'label'          => $label,
						'occurrenceDate' => $old_date,
						'previousDate'   => null,
						'context'        => $ctx,
					);
				}
				if ( '' !== $new_pid && is_array( $after ) ) {
					[ $label, $ctx ] = self::role_info( $role, $after );
					$events[]        = array(
						'recipientId'    => $new_pid,
						'kind'           => 'assignment_assigned',
						'category'       => 'public_talk',
						'label'          => $label,
						'occurrenceDate' => $new_date,
						'previousDate'   => null,
						'context'        => $ctx,
					);
				}
			} elseif ( '' !== $new_pid && '' !== $old_date && '' !== $new_date && $old_date !== $new_date && is_array( $after ) ) {
				[ $label, $ctx ] = self::role_info( $role, $after );
				$events[]        = array(
					'recipientId'    => $new_pid,
					'kind'           => 'assignment_moved',
					'category'       => 'public_talk',
					'label'          => $label,
					'occurrenceDate' => $new_date,
					'previousDate'   => $old_date,
					'context'        => $ctx,
				);
			}
		}

		return $events;
	}
}
