<?php
/**
 * What a weekend meeting has besides its public talk.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The weekend programme of a circuit overseer's visit, and who conducts the
 * Watchtower study.
 *
 * In a visit week the circuit overseer gives the public talk, the Watchtower
 * study takes 30 minutes, he gives a concluding talk, and a song closes the
 * meeting. A talk already planned for that weekend is kept, so that it can be
 * moved, but its speaker does not speak and nobody hosts him. The chairman, the
 * conductor and the reader keep their parts. An event that cancels the weekend
 * meeting comes before a visit in the same week: then nothing is held.
 *
 * A talk planned with the circuit overseer himself as the visiting speaker is
 * his talk, not one to move: it has the chairman and the reader. "Choose chairman
 * and reader" on the visit weekend opens the Add talk dialog filled in for it.
 */
final class Weekend_Meetings {
	/** Length of the Watchtower study in the week of a circuit overseer's visit. */
	public const VISIT_WATCHTOWER_MINUTES = 30;

	/** What every surface shows for a talk whose title is not known yet. */
	public const TITLE_TO_BE_ANNOUNCED = 'Title to be announced';

	/** Who speaks when nobody typed the circuit overseer's name; as a visiting speaker it always means him. */
	public const OVERSEER = 'Circuit overseer';

	/** For a talk typed by hand that names him in another way; every surface says it beside "move this talk". */
	public const OWN_TALK_HINT = 'If it is the circuit overseer’s own talk, change its speaker to “Circuit overseer” instead.';

	/** No part of a planned talk is held: an event cancels the weekend meeting. */
	public const WHOLE_MEETING = 'meeting';

	/** The planned speaker does not speak: the circuit overseer does. */
	public const SPEAKER_ONLY = 'speaker';

	/** Most weekends one list may hold. */
	private const MAX_WEEKENDS = 400;

	/**
	 * The circuit overseer's weekend programme by weekend meeting date.
	 *
	 * Only the weekend meeting's own date counts, as for a cancelled weekend.
	 *
	 * @param string[] $dates       Dates (Y-m-d); any that is no weekend meeting date is left out.
	 * @param bool     $with_drafts Whether his talk counts while it waits to be published: true for scheduling and whoever plans, false for what everyone sees.
	 * @return array<string,array{eventId:string,label:string,overseerName:?string,publicTalkTitle:?string,concludingTalkTitle:?string,closingSongNumber:?int,watchtowerMinutes:int,talkId:?string}> talkId is the planned talk with him as its speaker.
	 * @throws \RuntimeException When the calendar or the talks cannot be read safely.
	 */
	public static function visits( array $dates, bool $with_drafts = false ): array {
		$visits = self::visit_programmes( $dates );
		if ( array() !== $visits ) {
			// With a livestream from the branch office that weekend he gives no talk.
			$visits = array_diff_key( $visits, Public_Talks::livestream_dates( array_map( 'strval', array_keys( $visits ) ), $with_drafts ) );
		}
		foreach ( self::overseer_talks( $visits, $with_drafts ) as $date => $talk ) {
			$visits[ $date ]['talkId'] = $talk['id'];
			// His title may have been typed there and not in Special events.
			$visits[ $date ]['publicTalkTitle'] ??= '' === $talk['title'] ? null : $talk['title'];
		}
		return $visits;
	}

	/**
	 * The programmes as Special events has them.
	 *
	 * @param string[] $dates Dates (Y-m-d).
	 * @return array<string,array{eventId:string,label:string,overseerName:?string,publicTalkTitle:?string,concludingTalkTitle:?string,closingSongNumber:?int,watchtowerMinutes:int,talkId:?string}>
	 */
	private static function visit_programmes( array $dates ): array {
		$visits = array();
		foreach ( self::states( $dates ) as $date => $state ) {
			$program = $state['circuitVisitProgram'] ?? null;
			if ( true === $state['weekendCancelled'] || true !== $state['circuitVisit'] || ! is_array( $program ) ) {
				continue;
			}
			$text = static fn( string $key ): ?string => '' === trim( (string) ( $program[ $key ] ?? '' ) ) ? null : trim( (string) $program[ $key ] );

			$visits[ (string) $date ] = array(
				'eventId'             => (string) $program['id'],
				'label'               => (string) $program['label'],
				'overseerName'        => $text( 'circuitOverseerName' ),
				'publicTalkTitle'     => $text( 'publicTalkTitle' ),
				'concludingTalkTitle' => $text( 'concludingTalkTitle' ),
				'closingSongNumber'   => is_int( $program['weekendClosingSongNumber'] ?? null ) ? $program['weekendClosingSongNumber'] : null,
				'watchtowerMinutes'   => self::VISIT_WATCHTOWER_MINUTES,
				'talkId'              => null,
			);
		}
		return $visits;
	}

	/**
	 * The talks planned on the weekends of visits with the circuit overseer as
	 * their visiting speaker, as names_overseer() tells.
	 *
	 * @param array<string,array<string,mixed>> $visits      visit_programmes().
	 * @param bool                              $with_drafts Whether one that waits to be published counts.
	 * @return array<string,array{id:string,title:string}> By date.
	 * @throws \RuntimeException When the talks cannot be read safely.
	 */
	private static function overseer_talks( array $visits, bool $with_drafts ): array {
		global $wpdb;
		if ( array() === $visits ) {
			return array();
		}
		$dates = array_map( 'strval', array_keys( $visits ) );
		$args  = array_merge( array( Tables::name( 'public_talks' ) ), $dates );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,date,title,speaker_name,speaker_congregation,speaker_email,speaker_payload_encrypted,media_notes,notes,draft_roles FROM %i WHERE is_local = 0 AND status <> 'cancelled' AND date IN (" . implode( ',', array_fill( 0, count( $dates ), '%s' ) ) . ') ORDER BY date,created_at,id', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only placeholders are joined.
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The talks on the weekend of a circuit visit could not be read safely.' );
		}
		$talks = array();
		foreach ( $rows as $row ) {
			$date = (string) $row['date'];
			if ( ! $with_drafts && Public_Talks::role_waits( $row, 'speaker' ) ) {
				continue;
			}
			if ( ! isset( $talks[ $date ] ) && isset( $visits[ $date ] ) && self::names_overseer( $visits[ $date ], Public_Talks::stored_speaker_name( $row ) ) ) {
				$talks[ $date ] = array(
					'id'    => (string) $row['id'],
					'title' => trim( (string) $row['title'] ),
				);
			}
		}
		return $talks;
	}

	/**
	 * Whether a visiting speaker's name is the circuit overseer's: his name in the
	 * event, or the one in Settings when the event has none, or the words "Circuit
	 * overseer", which stay right when the event names somebody else later. A name
	 * that is only alike does not count, as it could be another visiting speaker's.
	 *
	 * @param array<string,mixed> $visit One visits() entry.
	 * @param string              $name  Speaker name of a talk.
	 */
	public static function names_overseer( array $visit, string $name ): bool {
		$key     = static fn( string $text ): string => mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ), 'UTF-8' );
		$speaker = $key( $name );
		return '' !== $speaker && in_array(
			$speaker,
			array(
				$key( self::OVERSEER ),
				'the ' . $key( self::OVERSEER ),
				$key( (string) ( $visit['overseerName'] ?? Congregation_Profile::values()['circuitOverseerName'] ?? '' ) ),
			),
			true
		);
	}

	/**
	 * Whether a planned talk has to be moved, because the circuit overseer gives
	 * the talk that weekend and this one is not his.
	 *
	 * @param array<string,mixed>|null $visit One visits() entry, or null without a visit.
	 * @param array<string,mixed>      $talk  Talk with its id and status.
	 */
	public static function displaces( ?array $visit, array $talk ): bool {
		return null !== $visit && 'cancelled' !== (string) $talk['status'] && $visit['talkId'] !== (string) $talk['id'];
	}

	/**
	 * Which of these talks do not take place as planned, one by one: for whoever
	 * is reminded, told or asked because of one talk. Beside the circuit
	 * overseer's own talk another may still be planned for the same day, and only
	 * that one's speaker and host have nothing to do.
	 *
	 * @param array<array<string,mixed>> $talks Stored talks or talk rows that are not cancelled, each with its id and date.
	 * @return array<string,string> WHOLE_MEETING or SPEAKER_ONLY by talk id; a talk that is held is left out.
	 * @throws \RuntimeException When the calendar or the talks cannot be read safely.
	 */
	public static function talks_not_held( array $talks ): array {
		$dates  = array_map( 'strval', array_values( array_column( $talks, 'date' ) ) );
		$states = self::states( $dates );
		$visits = in_array( true, array_column( $states, 'circuitVisit' ), true ) ? self::visits( $dates, true ) : array();
		$out    = array();
		foreach ( $talks as $talk ) {
			$date = (string) $talk['date'];
			if ( true === ( $states[ $date ]['weekendCancelled'] ?? false ) ) {
				$out[ (string) $talk['id'] ] = self::WHOLE_MEETING;
			} elseif ( self::displaces( $visits[ $date ] ?? null, array( 'status' => 'planned' ) + $talk ) ) {
				$out[ (string) $talk['id'] ] = self::SPEAKER_ONLY;
			}
		}
		return $out;
	}

	/**
	 * Which parts of a planned talk do not take place on some dates. Where a talk
	 * is known, ask talks_not_held() instead.
	 *
	 * WHOLE_MEETING: an event cancels the weekend meeting. SPEAKER_ONLY: the
	 * circuit overseer gives the talk, so its speaker and his host have nothing
	 * to do. Dates on which everything is held are left out, and so is a visit
	 * whose planned talk is the circuit overseer's own.
	 *
	 * @param string[] $dates Talk dates (Y-m-d).
	 * @return array<string,string>
	 * @throws \RuntimeException When the calendar cannot be read safely.
	 */
	public static function parts_not_held( array $dates ): array {
		$out    = array();
		$states = self::states( $dates );
		foreach ( $states as $date => $state ) {
			if ( true === $state['weekendCancelled'] ) {
				$out[ (string) $date ] = self::WHOLE_MEETING;
			}
		}
		if ( in_array( true, array_column( $states, 'circuitVisit' ), true ) ) {
			foreach ( self::visits( $dates, true ) as $date => $visit ) {
				if ( null === $visit['talkId'] ) {
					$out[ (string) $date ] = self::SPEAKER_ONLY;
				}
			}
		}
		return $out;
	}

	/**
	 * Calendar states of the weekend meeting dates among some dates.
	 *
	 * @param string[] $dates Dates (Y-m-d).
	 * @return array<string,array<string,mixed>> Support_Digests::operational_week_states() entries by weekend date.
	 * @throws \RuntimeException When the calendar cannot be read safely.
	 */
	public static function states( array $dates ): array {
		$weeks = array();
		foreach ( array_unique( $dates ) as $date ) {
			$week = Congregation_Profile::week_dates( $date );
			if ( $date === $week['weekend'] ) {
				$weeks[ $date ] = $week;
			}
		}
		$states = array();
		foreach ( array_chunk( $weeks, 1000, true ) as $chunk ) {
			$states += Support_Digests::operational_week_states( $chunk );
		}
		return $states;
	}

	/**
	 * Every weekend meeting date in a range, soonest first.
	 *
	 * @param string $from First date (Y-m-d), inclusive.
	 * @param string $to   Last date (Y-m-d), inclusive.
	 * @return list<string>
	 */
	public static function dates_between( string $from, string $to ): array {
		$dates = array();
		$day   = new \DateTimeImmutable( Congregation_Profile::week_dates( $from )['weekend'], new \DateTimeZone( 'UTC' ) );
		$date  = $day->format( 'Y-m-d' );
		while ( $date <= $to ) {
			if ( $date >= $from ) {
				$dates[] = $date;
			}
			$day  = $day->modify( '+7 days' );
			$date = $day->format( 'Y-m-d' );
		}
		return array_slice( $dates, 0, self::MAX_WEEKENDS );
	}

	/**
	 * The weekends for the WordPress console's Public Talks page.
	 *
	 * @param mixed $from First date (Y-m-d); the start of this week when left out.
	 * @param mixed $to   Last date (Y-m-d); a year on when left out.
	 * @return array{conductorsEnabled:bool,weekends:list<array<string,mixed>>}
	 * @throws Domain_Error When the dates are invalid or more than two years apart.
	 */
	public static function console( mixed $from, mixed $to ): array {
		Security::require_cap( 'clm_manage_public_talks' );
		$from = null === $from || '' === $from ? Congregation_Profile::week_dates( Input::today() )['start'] : (string) Input::date( $from, 'from' );
		$last = ( new \DateTimeImmutable( $from, new \DateTimeZone( 'UTC' ) ) );
		$to   = null === $to || '' === $to ? $last->modify( '+1 year' )->format( 'Y-m-d' ) : (string) Input::date( $to, 'to' );
		if ( $to < $from || $to > $last->modify( '+2 years' )->format( 'Y-m-d' ) ) {
			throw new Domain_Error( 'Choose dates at most two years apart, the first one first.', 400, 'invalid_period' );
		}
		return array(
			'conductorsEnabled' => Watchtower_Conductors::enabled(),
			'weekends'          => self::between( $from, $to, true, true ),
		);
	}

	/**
	 * What the weekends in a range have besides their talk: the circuit
	 * overseer's programme, the conductor, or both. A weekend with neither is
	 * left out.
	 *
	 * Everyone sees the programme and the conductor's name. Only whoever manages
	 * the talks is told that a conductor is still needed, and why. A brother who
	 * waits to be published is marked with `draft`.
	 *
	 * @param string $from        First date (Y-m-d), inclusive.
	 * @param string $to          Last date (Y-m-d), inclusive.
	 * @param bool   $manager     Whether the viewer manages public talks.
	 * @param bool   $with_drafts Whether to show what waits to be published; only to whoever plans a schedule.
	 * @return list<array{date:string,circuitVisit:?array<string,mixed>,conductor:?array<string,mixed>}>
	 * @throws \RuntimeException When the weekends cannot be read safely.
	 */
	public static function between( string $from, string $to, bool $manager, bool $with_drafts = false ): array {
		$dates      = self::dates_between( $from, $to );
		$visits     = self::visits( $dates, $with_drafts );
		$conductors = Watchtower_Conductors::on_schedule( $dates, array_keys( $visits ), $with_drafts );
		$out        = array();
		foreach ( $dates as $date ) {
			$conductor = $conductors[ $date ] ?? null;
			if ( null !== $conductor && ! $manager ) {
				$conductor = $conductor['needed'] ? null : array_intersect_key(
					$conductor,
					array(
						'participantId' => true,
						'name'          => true,
						'draft'         => true,
					)
				);
			}
			if ( null === $conductor && ! isset( $visits[ $date ] ) ) {
				continue;
			}
			$out[] = array(
				'date'         => $date,
				'circuitVisit' => $visits[ $date ] ?? null,
				'conductor'    => $conductor,
			);
		}
		return $out;
	}
}
