<?php
/**
 * Talks our brothers give away at other congregations.
 *
 * A row keeps that brother off the local public talk, its chairman's seat,
 * the Watchtower reading, and hosting the visiting speaker on the same date,
 * and out of that date's auto-fill.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Support_Digest_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable Generic.Commenting,Squiz.Commenting -- Signatures name the parameters; the class docblock describes the behaviour.

/** Away public-talk schedule. */
final class Public_Talk_Away {
	private const NOTES_PURPOSE  = 'talk.away_notes';
	private const SOURCES        = array( 'manual', 'auto_fill', 'import' );
	public const MAX_EXPORT_DAYS = 730;

	/**
	 * Brothers with an away talk on one date.
	 *
	 * @return list<string>
	 */
	public static function participant_ids_on( string $date ): array {
		global $wpdb;
		$date = Input::date( $date, 'date' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id FROM %i WHERE date = %s ORDER BY participant_id LIMIT 201',
				Tables::name( 'public_talk_away' ),
				$date
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 200 ) {
			throw new \RuntimeException( 'Away public talks could not be read safely.' );
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$id = (string) ( $row['participant_id'] ?? '' );
			if ( '' !== $id ) {
				$ids[ $id ] = true;
			}
		}
		return array_keys( $ids );
	}

	/**
	 * Brothers with an away talk grouped by date for a bounded batch of dates.
	 *
	 * @param string[] $dates      Weekend meeting dates (Y-m-d).
	 * @param bool     $for_update Whether to lock matching rows for an active transaction.
	 * @return array<string,list<string>>
	 */
	public static function participant_ids_by_dates( array $dates, bool $for_update = false ): array {
		global $wpdb;
		$dates = array_values( array_unique( array_map( static fn( mixed $date ): string => Input::date( $date, 'date' ), $dates ) ) );
		if ( array() === $dates ) {
			return array();
		}
		if ( count( $dates ) > 100 ) {
			throw new \RuntimeException( 'Away public talks could not be read safely.' );
		}
		sort( $dates, SORT_STRING );
		$in    = implode( ',', array_fill( 0, count( $dates ), '%s' ) );
		$args  = array_merge( array( Tables::name( 'public_talk_away' ) ), $dates );
		$query = $for_update
			? "SELECT date, participant_id FROM %i WHERE date IN ($in) ORDER BY date, participant_id, BINARY id LIMIT 2001 FOR UPDATE"
			: "SELECT date, participant_id FROM %i WHERE date IN ($in) ORDER BY date, participant_id, BINARY id LIMIT 2001";
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared -- Fixed query variants and a generated %s placeholder list retain prepared values.
		$rows = $wpdb->get_results( $wpdb->prepare( $query, ...$args ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'Away public talks could not be read safely.' );
		}
		$by_date = array();
		foreach ( $rows as $row ) {
			$date = (string) ( $row['date'] ?? '' );
			$id   = (string) ( $row['participant_id'] ?? '' );
			if ( '' !== $date && '' !== $id ) {
				$by_date[ $date ][ $id ] = true;
			}
		}
		$out = array();
		foreach ( $by_date as $date => $ids ) {
			$out[ $date ] = array_keys( $ids );
		}
		return $out;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public static function list(): array {
		Security::require_cap( 'clm_manage_public_talks' );
		return array_map( array( self::class, 'shape' ), self::rows_between( '0001-01-01', '9999-12-31' ) );
	}

	/**
	 * Away talks in a date window, soonest first, for auto-fill and clash checks.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function between( string $from, string $to ): array {
		return array_map( array( self::class, 'shape' ), self::rows_between( $from, $to ) );
	}

	/**
	 * Away talks in a date window for PDF export, soonest first.
	 *
	 * Requires clm_manage_public_talks and never reads or decrypts private notes.
	 *
	 * @param mixed $from First date (Y-m-d); site today when omitted.
	 * @param mixed $to   Last date (Y-m-d); 365 days after $from when omitted.
	 * @return array{from:string,to:string,talks:list<array{id:string,date:string,speakerName:string,talkNumber:int|null,title:string,destination:string}>}
	 * @throws Domain_Error When the caller lacks permission or the date range is invalid.
	 * @throws \RuntimeException When the away talks cannot be read safely.
	 */
	public static function for_export( mixed $from = null, mixed $to = null ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$today = Input::today();
		$start = null === $from || '' === $from ? $today : Input::date( $from, 'from' );
		$utc   = new \DateTimeZone( 'UTC' );
		$end   = null === $to || '' === $to
			? ( new \DateTimeImmutable( $start, $utc ) )->modify( '+365 days' )->format( 'Y-m-d' )
			: Input::date( $to, 'to' );
		if ( $end < $start ) {
			throw new Domain_Error( 'The end date must not be before the start date.', 400, 'invalid_date_range' );
		}
		$days = (int) ( new \DateTimeImmutable( $start, $utc ) )->diff( new \DateTimeImmutable( $end, $utc ) )->days;
		if ( $days > self::MAX_EXPORT_DAYS ) {
			throw new Domain_Error( 'Choose a date range of at most two years.', 400, 'invalid_date_range' );
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT away.id, away.date, away.talk_number, away.title, away.destination,
				        participant.first_name, participant.last_name
				 FROM %i away
				 INNER JOIN %i participant ON participant.id = away.participant_id
				 WHERE away.date >= %s AND away.date <= %s
				 ORDER BY away.date, participant.last_name, away.id
				 LIMIT 2001',
				Tables::name( 'public_talk_away' ),
				Tables::name( 'participants' ),
				$start,
				$end
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'Away public talks could not be read safely.' );
		}
		$talks = array_map(
			static fn( array $row ): array => array(
				'id'          => (string) $row['id'],
				'date'        => (string) $row['date'],
				'speakerName' => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
				'talkNumber'  => null === ( $row['talk_number'] ?? null ) || '' === (string) $row['talk_number'] ? null : (int) $row['talk_number'],
				'title'       => (string) ( $row['title'] ?? '' ),
				'destination' => (string) ( $row['destination'] ?? '' ),
			),
			$rows
		);
		return array(
			'from'  => $start,
			'to'    => $end,
			'talks' => $talks,
		);
	}

	/**
	 * One brother's away talks in a date window, soonest first, for his own
	 * Overview. Private overseer notes are never read or returned.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function for_participant_between( string $participant_id, string $from, string $to ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$from           = Input::date( $from, 'from' );
		$to             = Input::date( $to, 'to' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, date, talk_number, title, destination
				 FROM %i
				 WHERE participant_id = %s AND date >= %s AND date <= %s
				 ORDER BY date, id
				 LIMIT 201',
				Tables::name( 'public_talk_away' ),
				$participant_id,
				$from,
				$to
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 200 ) {
			throw new \RuntimeException( 'Away public talks could not be read safely.' );
		}
		return array_map(
			static fn( array $row ): array => array(
				'id'          => (string) $row['id'],
				'date'        => (string) $row['date'],
				'talkNumber'  => null === ( $row['talk_number'] ?? null ) || '' === (string) $row['talk_number'] ? null : (int) $row['talk_number'],
				'title'       => (string) ( $row['title'] ?? '' ),
				'destination' => (string) ( $row['destination'] ?? '' ),
			),
			$rows
		);
	}

	/**
	 * @param array<string,mixed> $input Date, brother, outline or custom title, destination, notes.
	 * @return array<string,mixed>
	 */
	public static function create( array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$id   = Input::uuid();
		$data = self::values( $input, true, null );
		$now  = Input::now();
		// Public_Talks writes hold this lock, so the clash check cannot race a local duty.
		Support_Digest_Lock::with(
			static fn() => Db::transaction(
				static function () use ( $wpdb, $id, $data, $input, $now ): void {
					self::assert_no_local_clash( (string) $data['date'], (string) $data['participant_id'] );
					$data['id']              = $id;
					$data['notes_encrypted'] = self::encrypt_notes( $id, (string) ( $data['notes_plain'] ?? '' ) );
					unset( $data['notes_plain'] );
					$data['assignment_source'] = self::source( $input, 'manual' );
					$data['assignment_locked'] = self::locked( $input, true );
					$data['row_version']       = 1;
					$data['created_at']        = $now;
					$data['updated_at']        = $now;
					Db::assert_write( $wpdb->insert( Tables::name( 'public_talk_away' ), $data ) );
					Security::require_audit( 'talk.away_create', 'public_talk_away', $id );
					Db::after_commit(
						static function () use ( $data ): void {
							Notifications::record_assignment_events( self::away_notification_events( null, $data ) );
						}
					);
				}
			)
		);
		return self::shape( self::row( $id ) );
	}

	/**
	 * @param array<string,mixed> $input Partial away-talk fields, plus expectedVersion when sent.
	 * @return array<string,mixed>
	 */
	public static function update( string $id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$id       = Input::id( $id, 'awayTalkId' );
		$expected = array_key_exists( 'expectedVersion', $input )
			? Input::integer( $input['expectedVersion'], 1, 4294967295, 'expectedVersion' )
			: null;
		unset( $input['expectedVersion'] );
		Support_Digest_Lock::with(
			static fn() => Db::transaction(
				static function () use ( $wpdb, $id, $input, $expected ): void {
					$current = self::lock_row( $id );
					if ( null !== $expected && $expected !== (int) $current['row_version'] ) {
						throw new Domain_Error( 'This away talk changed after you opened it. Refresh and try again.', 409, 'version_conflict' );
					}
					$data        = self::values( $input, false, $current );
					$date        = (string) ( $data['date'] ?? $current['date'] );
					$participant = (string) ( $data['participant_id'] ?? $current['participant_id'] );
					self::assert_no_local_clash( $date, $participant );
					if ( array_key_exists( 'notes_plain', $data ) ) {
						$data['notes_encrypted'] = self::encrypt_notes( $id, (string) $data['notes_plain'] );
						unset( $data['notes_plain'] );
					}
					if ( empty( $input['programmeWrite'] ) ) {
						$data['assignment_source'] = 'manual';
						$data['assignment_locked'] = 1;
					}
					$data['row_version'] = (int) $current['row_version'] + 1;
					$data['updated_at']  = Input::now();
					Db::assert_write(
						$wpdb->update( Tables::name( 'public_talk_away' ), $data, array( 'id' => $id ) ),
						'The away talk could not be updated.'
					);
					Security::require_audit( 'talk.away_update', 'public_talk_away', $id );
					$after_row = array_merge( $current, $data );
					Db::after_commit(
						static function () use ( $current, $after_row ): void {
							Notifications::record_assignment_events( self::away_notification_events( $current, $after_row ) );
						}
					);
				}
			)
		);
		return self::shape( self::row( $id ) );
	}

	public static function delete( string $id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_public_talks' );
		$id         = Input::id( $id, 'awayTalkId' );
		$before_row = null;
		Db::transaction(
			static function () use ( $wpdb, $id, &$before_row ): void {
				$before_row = self::lock_row( $id );
				Db::assert_write(
					$wpdb->delete( Tables::name( 'public_talk_away' ), array( 'id' => $id ) ),
					'The away talk could not be deleted.'
				);
				Security::require_audit( 'talk.away_delete', 'public_talk_away', $id );
			}
		);
		Notifications::queue_assignment_events( self::away_notification_events( $before_row, null ) );
	}

	/**
	 * @param array<string,mixed>      $input   API input.
	 * @param array<string,mixed>|null $current Current row on update.
	 * @return array<string,mixed>
	 */
	private static function values( array $input, bool $creating, ?array $current ): array {
		$data = array();
		if ( $creating || array_key_exists( 'date', $input ) ) {
			$data['date'] = Input::date( $input['date'] ?? '', 'date' );
		}
		if ( $creating || array_key_exists( 'participantId', $input ) ) {
			$data['participant_id'] = Input::id( $input['participantId'] ?? '', 'participantId' );
		}
		$participant_id = (string) ( $data['participant_id'] ?? $current['participant_id'] ?? '' );
		$date           = (string) ( $data['date'] ?? $current['date'] ?? '' );
		// The web app sends the brother and date on every save, so an edit that
		// keeps both is not re-checked: he may no longer be eligible, and the
		// form keeps him as the "(current)" choice.
		if ( $creating
			|| null === $current
			|| (string) $current['participant_id'] !== $participant_id
			|| (string) $current['date'] !== $date ) {
			self::assert_brother( $participant_id, $date );
		}
		if ( $creating || array_key_exists( 'destination', $input ) ) {
			$data['destination'] = Input::text( $input['destination'] ?? '', 120, 'destination', true );
		}
		if ( array_key_exists( 'notes', $input ) ) {
			$data['notes_plain'] = Input::textarea( $input['notes'], 500, 'notes' );
		} elseif ( $creating ) {
			$data['notes_plain'] = '';
		}
		$touches_outline = $creating || array_key_exists( 'outlineId', $input ) || array_key_exists( 'customOutline', $input );
		if ( $touches_outline ) {
			$custom = array_key_exists( 'customOutline', $input ) && Input::boolean( $input['customOutline'], 'customOutline' );
			if ( $custom ) {
				$title                  = Input::text( $input['customTitle'] ?? ( $input['title'] ?? '' ), 200, 'customTitle', true );
				$data['outline_id']     = null;
				$data['custom_outline'] = 1;
				$data['talk_number']    = null;
				$data['title']          = $title;
			} else {
				$raw = $input['outlineId'] ?? null;
				if ( null === $raw || '' === $raw ) {
					$data['outline_id']     = null;
					$data['custom_outline'] = 0;
					$data['talk_number']    = null;
					$data['title']          = Input::text( $input['title'] ?? '', 200, 'title' );
				} else {
					$current_outline        = null === $current ? null : ( empty( $current['outline_id'] ) ? null : (string) $current['outline_id'] );
					$outline                = Public_Talk_Outlines::require_for_assignment( (string) $raw, $current_outline );
					$data['outline_id']     = $outline['id'];
					$data['custom_outline'] = 0;
					$data['talk_number']    = $outline['number'];
					$data['title']          = $outline['title'];
				}
			}
		}
		return $data;
	}

	private static function assert_brother( string $participant_id, string $date ): void {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, group_id, gender, active, is_elder, is_ministerial_servant, join_date, leave_date FROM %i WHERE id = %s',
				Tables::name( 'participants' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The away speaker could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Choose a brother from this congregation.', 400, 'speaker_not_eligible' );
		}
		Security::require_group( (int) $row['group_id'], 'clm_manage_public_talks' );
		$appointed = 1 === (int) $row['is_elder'] || 1 === (int) $row['is_ministerial_servant'];
		if ( 'M' !== (string) $row['gender'] || 1 !== (int) $row['active'] || ! $appointed ) {
			throw new Domain_Error( 'An away talk is given by an active elder or ministerial servant.', 400, 'speaker_not_eligible' );
		}
		// The leave date is the last day he is with the congregation.
		if ( ( ! empty( $row['leave_date'] ) && $date > (string) $row['leave_date'] )
			|| ( ! empty( $row['join_date'] ) && $date < (string) $row['join_date'] ) ) {
			throw new Domain_Error( 'This brother is not with the congregation on that date.', 400, 'speaker_not_eligible' );
		}
	}

	private static function assert_no_local_clash( string $date, string $participant_id ): void {
		global $wpdb;
		Db::clear_error();
		$duty = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT talk.is_local, talk.speaker_participant_id, talk.chairman_participant_id,
				        talk.opening_prayer_participant_id, talk.closing_prayer_participant_id,
				        host.participant_id AS host_participant_id
				 FROM %i talk
				 LEFT JOIN %i host ON host.talk_id = talk.id AND talk.is_local = 0
				 WHERE talk.date = %s AND talk.status <> 'cancelled'
				   AND (
				     (talk.is_local = 1 AND talk.speaker_participant_id = %s)
				     OR talk.chairman_participant_id = %s
				     OR talk.watchtower_reader_participant_id = %s
				     OR talk.opening_prayer_participant_id = %s
				     OR talk.closing_prayer_participant_id = %s
				     OR host.participant_id = %s
				   )
				 LIMIT 1",
				Tables::name( 'public_talks' ),
				Tables::name( 'public_talk_hosts' ),
				$date,
				$participant_id,
				$participant_id,
				$participant_id,
				$participant_id,
				$participant_id,
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Local public-talk duties could not be checked.' );
		}
		if ( ! is_array( $duty ) ) {
			return;
		}
		// Say which duty is in the way, so the person knows what to change. The code is the
		// one the Android app has shown word for word since 0.18.2; it showed its generic
		// "The schedule changed" text for the old away_talk_conflict code.
		$message = self::local_duty_message( $duty, $participant_id );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal messages become JSON errors; no HTML is emitted here.
		throw new Domain_Error( $message, 409, 'talk_assignment_conflict' );
	}

	/**
	 * @param array<string,mixed> $duty The local public-talk row that names the brother, with its host.
	 */
	private static function local_duty_message( array $duty, string $participant_id ): string {
		if ( 1 === (int) $duty['is_local'] && $participant_id === (string) $duty['speaker_participant_id'] ) {
			return 'This brother is giving the local public talk on that date. Choose another speaker first, then save the away talk.';
		}
		if ( $participant_id === (string) $duty['chairman_participant_id'] ) {
			return 'This brother is the weekend chairman on that date. Choose another chairman first, then save the away talk.';
		}
		if ( $participant_id === (string) $duty['host_participant_id'] ) {
			return 'This brother is hosting the visiting speaker on that date. Choose another host first, then save the away talk.';
		}
		if ( in_array( $participant_id, array( (string) ( $duty['opening_prayer_participant_id'] ?? '' ), (string) ( $duty['closing_prayer_participant_id'] ?? '' ) ), true ) ) {
			return 'This brother has a prayer at the branch programme on that date. Choose another brother for the prayer first, then save the away talk.';
		}
		return 'This brother is the Watchtower reader on that date. Choose another reader first, then save the away talk.';
	}

	/**
	 * @param array<string,mixed> $input API input.
	 */
	private static function source( array $input, string $fallback ): string {
		if ( empty( $input['programmeWrite'] ) ) {
			return $fallback;
		}
		return Input::enum( $input['assignmentSource'] ?? $fallback, self::SOURCES, 'assignmentSource' );
	}

	/**
	 * @param array<string,mixed> $input API input.
	 */
	private static function locked( array $input, bool $fallback ): int {
		if ( empty( $input['programmeWrite'] ) ) {
			return (int) $fallback;
		}
		return (int) Input::boolean( $input['assignmentLocked'] ?? $fallback, 'assignmentLocked' );
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private static function rows_between( string $from, string $to ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT away.*, participant.first_name, participant.last_name
				 FROM %i away
				 INNER JOIN %i participant ON participant.id = away.participant_id
				 WHERE away.date >= %s AND away.date <= %s
				 ORDER BY away.date, participant.last_name, away.id
				 LIMIT 2001',
				Tables::name( 'public_talk_away' ),
				Tables::name( 'participants' ),
				$from,
				$to
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'Away public talks could not be read safely.' );
		}
		return $rows;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function row( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT away.*, participant.first_name, participant.last_name
				 FROM %i away
				 INNER JOIN %i participant ON participant.id = away.participant_id
				 WHERE away.id = %s',
				Tables::name( 'public_talk_away' ),
				Tables::name( 'participants' ),
				$id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The away talk could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Away talk not found.', 404, 'away_talk_not_found' );
		}
		return $row;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function lock_row( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'public_talk_away' ), $id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The away talk could not be locked.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Away talk not found.', 404, 'away_talk_not_found' );
		}
		return $row;
	}

	private static function encrypt_notes( string $id, string $notes ): ?string {
		if ( '' === $notes ) {
			return null;
		}
		return Security::encrypt_json( array( 'notes' => $notes ), self::NOTES_PURPOSE, $id, null );
	}

	/**
	 * @param array<string,mixed> $row Joined away-talk row.
	 */
	private static function notes_from( array $row ): string {
		if ( empty( $row['notes_encrypted'] ) ) {
			return '';
		}
		try {
			$payload = Security::decrypt_json( (string) $row['notes_encrypted'], self::NOTES_PURPOSE, (string) $row['id'], null );
		} catch ( \Throwable ) {
			Security::audit( 'talk.away_notes_unreadable', 'public_talk_away', (string) $row['id'], null, 'failure' );
			return '';
		}
		return (string) ( $payload['notes'] ?? '' );
	}

	/**
	 * @param array<string,mixed> $row Joined away-talk row.
	 * @return array<string,mixed>
	 */
	private static function shape( array $row ): array {
		$name = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
		return array(
			'id'               => (string) $row['id'],
			'date'             => (string) $row['date'],
			'participantId'    => (string) $row['participant_id'],
			'speakerName'      => $name,
			'outlineId'        => empty( $row['outline_id'] ) ? null : (string) $row['outline_id'],
			'talkNumber'       => null === ( $row['talk_number'] ?? null ) || '' === (string) $row['talk_number'] ? null : (int) $row['talk_number'],
			'title'            => (string) ( $row['title'] ?? '' ),
			'customOutline'    => 1 === (int) ( $row['custom_outline'] ?? 0 ),
			'destination'      => (string) $row['destination'],
			'notes'            => self::notes_from( $row ),
			'assignmentSource' => (string) ( $row['assignment_source'] ?? 'manual' ),
			'assignmentLocked' => 1 === (int) ( $row['assignment_locked'] ?? 1 ),
			'rowVersion'       => max( 1, (int) ( $row['row_version'] ?? 1 ) ),
		);
	}

	/**
	 * Build inbox notification descriptors for an away-talk change.
	 *
	 * @param array<string,mixed>|null $before Row before write.
	 * @param array<string,mixed>|null $after  Row after write.
	 * @return list<array{recipientId:string,kind:string,category:string,label:string,occurrenceDate:?string,previousDate:?string,context?:string}>
	 */
	private static function away_notification_events( ?array $before, ?array $after ): array {
		$describe = static function ( array $row ): array {
			$dest  = trim( (string) ( $row['destination'] ?? '' ) );
			$label = '' !== $dest ? 'Away talk at ' . $dest : 'Away talk';
			$title = trim( (string) ( $row['title'] ?? '' ) );
			$num   = $row['talk_number'] ?? null;
			$ctx   = '';
			if ( null !== $num && '' !== (string) $num && '' !== $title ) {
				$ctx = 'No. ' . (int) $num . ' — ' . $title;
			} elseif ( '' !== $title ) {
				$ctx = $title;
			} elseif ( null !== $num && '' !== (string) $num ) {
				$ctx = 'No. ' . (int) $num;
			}
			return array( $label, $ctx );
		};

		if ( null === $before && is_array( $after ) ) {
			[ $label, $ctx ] = $describe( $after );
			return array(
				array(
					'recipientId'    => (string) ( $after['participant_id'] ?? '' ),
					'kind'           => 'assignment_assigned',
					'category'       => 'away_talk',
					'label'          => $label,
					'occurrenceDate' => (string) ( $after['date'] ?? '' ),
					'previousDate'   => null,
					'context'        => $ctx,
				),
			);
		}
		if ( is_array( $before ) && null === $after ) {
			[ $label, $ctx ] = $describe( $before );
			return array(
				array(
					'recipientId'    => (string) ( $before['participant_id'] ?? '' ),
					'kind'           => 'assignment_removed',
					'category'       => 'away_talk',
					'label'          => $label,
					'occurrenceDate' => (string) ( $before['date'] ?? '' ),
					'previousDate'   => null,
					'context'        => $ctx,
				),
			);
		}
		if ( ! is_array( $before ) || ! is_array( $after ) ) {
			return array();
		}

		$old_pid  = (string) ( $before['participant_id'] ?? '' );
		$new_pid  = (string) ( $after['participant_id'] ?? '' );
		$old_date = (string) ( $before['date'] ?? '' );
		$new_date = (string) ( $after['date'] ?? '' );

		if ( $old_pid !== $new_pid ) {
			$events = array();
			if ( '' !== $old_pid ) {
				[ $label, $ctx ] = $describe( $before );
				$events[]        = array(
					'recipientId'    => $old_pid,
					'kind'           => 'assignment_removed',
					'category'       => 'away_talk',
					'label'          => $label,
					'occurrenceDate' => $old_date,
					'previousDate'   => null,
					'context'        => $ctx,
				);
			}
			if ( '' !== $new_pid ) {
				[ $label, $ctx ] = $describe( $after );
				$events[]        = array(
					'recipientId'    => $new_pid,
					'kind'           => 'assignment_assigned',
					'category'       => 'away_talk',
					'label'          => $label,
					'occurrenceDate' => $new_date,
					'previousDate'   => null,
					'context'        => $ctx,
				);
			}
			return $events;
		}

		if ( '' !== $new_pid && $old_date !== $new_date ) {
			[ $label, $ctx ] = $describe( $after );
			return array(
				array(
					'recipientId'    => $new_pid,
					'kind'           => 'assignment_moved',
					'category'       => 'away_talk',
					'label'          => $label,
					'occurrenceDate' => $new_date,
					'previousDate'   => $old_date,
					'context'        => $ctx,
				),
			);
		}

		return array();
	}
}
