<?php
/**
 * Propose local public-talk speakers, then save that plan unchanged.
 *
 * Auto-fill uses approved local brothers and the outlines linked to them.
 * It skips manual and imported talks, and any auto-filled talk the overseer
 * has since edited. A preview writes nothing. Saving recomputes the plan and
 * refuses when it no longer matches the preview.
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

/** Preview and apply local public-talk auto-fill. */
final class Public_Talk_Autofill {
	public const DEFAULT_WEEKS        = 12;
	public const MAX_WEEKS            = 26;
	public const DEFAULT_REPEAT_WEEKS = 26;
	public const MIN_REPEAT_WEEKS     = 4;
	public const MAX_REPEAT_WEEKS     = 104;

	/** Beside a planned speaker who also conducts the Watchtower study that day. */
	public const CONDUCTS_NOTE = 'Also conducts the Watchtower study that day. You may want another conductor.';

	/**
	 * Weekend meeting dates from today, or from a later start, one per week.
	 *
	 * @return list<string>
	 */
	public static function weekend_dates( string $today, int $weeks, int $iso_weekday ): array {
		$cursor = \DateTimeImmutable::createFromFormat( '!Y-m-d', $today, new \DateTimeZone( 'UTC' ) );
		if ( false === $cursor || $cursor->format( 'Y-m-d' ) !== $today || $iso_weekday < 1 || $iso_weekday > 7 ) {
			return array();
		}
		$shift = ( $iso_weekday - (int) $cursor->format( 'N' ) + 7 ) % 7;
		if ( 0 !== $shift ) {
			$cursor = $cursor->modify( '+' . $shift . ' days' );
		}
		$dates = array();
		for ( $index = 0; $index < $weeks; $index++ ) {
			$dates[] = $cursor->format( 'Y-m-d' );
			$cursor  = $cursor->modify( '+7 days' );
		}
		return $dates;
	}

	/**
	 * @param array<string,mixed> $input from, weeks, repeatWeeks, replaceUnlocked.
	 * @return array<string,mixed>
	 */
	public static function preview( array $input ): array {
		Security::require_cap( 'clm_manage_public_talks' );
		return array( 'preview' => self::propose( self::context( self::options( $input ) ) ) );
	}

	/**
	 * Save the preview the overseer confirmed. A changed plan is not written.
	 *
	 * @param array<string,mixed> $input Preview options plus proposals.
	 * @return array<string,mixed>
	 */
	public static function apply( array $input ): array {
		Security::require_cap( 'clm_manage_public_talks' );
		$options   = self::options( $input );
		$confirmed = self::confirmed_lines( $input['proposals'] ?? null );
		$saved     = array();
		Support_Digest_Lock::with(
			static function () use ( $options, $confirmed, &$saved ): void {
				Db::transaction(
					static function () use ( $options, $confirmed, &$saved ): void {
						$preview = self::propose( self::context( $options ) );
						if ( self::lines( $preview['proposals'] ) !== $confirmed ) {
							throw new Domain_Error( 'The plan changed. Preview again before saving.', 409, 'plan_changed' );
						}
						foreach ( $preview['proposals'] as $proposal ) {
							$saved[] = self::write_proposal( $proposal );
						}
					}
				);
			}
		);
		return array(
			'saved'   => count( $saved ),
			'talks'   => $saved,
			'preview' => array(
				'proposals' => array(),
				'kept'      => array(),
				'unfilled'  => array(),
			) + $options,
		);
	}

	/**
	 * Choose one local speaker and outline per open weekend.
	 *
	 * The same brother is not used twice on one date. A brother scheduled away,
	 * or unavailable for the weekend, is skipped. An outline used within the
	 * repeat gap, locally or away, is skipped. The brother who has spoken least
	 * recently is preferred, then the outline that has waited longest.
	 *
	 * @param array<string,mixed> $context Loaded schedule context. Not written.
	 * @return array<string,mixed>
	 */
	public static function propose( array $context ): array {
		$today          = (string) $context['today'];
		$dates          = array_values( $context['dates'] );
		$repeat_days    = max( 1, (int) $context['repeatWeeks'] ) * 7;
		$replace        = true === $context['replaceUnlocked'];
		$talks          = array_values( $context['talks'] );
		$away           = array_values( $context['away'] );
		$speakers       = array_values( $context['speakers'] );
		$outlines       = $context['outlines'];
		$outline_uses   = array();
		$speaker_dates  = array();
		$speaker_recent = array();
		$recent_from    = self::shift_days( $today, -365 );
		$replaceable    = array();
		$closed         = $context['closedDates'] ?? array();
		foreach ( $talks as $talk ) {
			if ( self::will_replace( $talk, $replace ) ) {
				$replaceable[ (string) $talk['date'] ] = $talk;
			}
		}
		foreach ( $talks as $talk ) {
			if ( isset( $replaceable[ (string) $talk['date'] ] ) && (string) $replaceable[ (string) $talk['date'] ]['id'] === (string) $talk['id'] ) {
				continue;
			}
			self::remember_outline( $outline_uses, $talk['outlineNumber'] ?? null, (string) $talk['date'] );
			$speaker_id = (string) ( $talk['speakerParticipantId'] ?? '' );
			if ( '' === $speaker_id ) {
				continue;
			}
			$date                           = (string) $talk['date'];
			$speaker_dates[ $speaker_id ][] = $date;
			if ( null !== $recent_from && $date >= $recent_from && $date <= $today ) {
				$speaker_recent[ $speaker_id ] = ( $speaker_recent[ $speaker_id ] ?? 0 ) + 1;
			}
		}
		foreach ( $away as $talk ) {
			self::remember_outline( $outline_uses, $talk['outlineNumber'] ?? null, (string) $talk['date'] );
		}
		$away_on = array();
		foreach ( $away as $talk ) {
			$away_on[ (string) $talk['date'] ][ (string) $talk['participantId'] ] = true;
		}
		$talks_on = array();
		foreach ( $talks as $talk ) {
			$talks_on[ (string) $talk['date'] ][] = $talk;
		}
		$proposals = array();
		$kept      = array();
		$unfilled  = array();
		foreach ( $dates as $date ) {
			if ( isset( $closed[ $date ] ) ) {
				$kept[] = array(
					'date'   => $date,
					'reason' => (string) $closed[ $date ],
				);
				continue;
			}
			$existing  = $talks_on[ $date ] ?? array();
			$replacing = $replaceable[ $date ] ?? null;
			$open      = array() === $existing || ( null !== $replacing && 1 === count( $existing ) );
			if ( ! $open ) {
				$kept[] = array(
					'date'   => $date,
					'reason' => 'A talk is already on this date.',
				);
				continue;
			}
			if ( null === $replacing && array() !== $existing ) {
				$kept[] = array(
					'date'   => $date,
					'reason' => 'Kept. Auto-fill does not replace a manual, imported, or locked talk.',
				);
				continue;
			}
			$blocked = $away_on[ $date ] ?? array();
			if ( null !== $replacing ) {
				foreach ( array( 'chairmanParticipantId', 'watchtowerReaderParticipantId' ) as $column ) {
					$holder = (string) ( $replacing[ $column ] ?? '' );
					if ( '' !== $holder ) {
						$blocked[ $holder ] = true;
					}
				}
			}
			// Talks read past the window count only for the outline repeat gap:
			// "last spoke" is the latest talk on or before the date being filled.
			$choice = self::choose( $date, $speakers, $blocked, self::last_spoken( $speaker_dates, $date ), $speaker_recent, $outline_uses, $outlines, $repeat_days );
			if ( null === $choice ) {
				$unfilled[] = array(
					'date'   => $date,
					'reason' => 'No approved speaker has an outline free of clashes and the repeat gap.',
				);
				continue;
			}
			$proposal                                    = array(
				'date'            => $date,
				'participantId'   => $choice['participantId'],
				'participantName' => $choice['name'],
				'outlineId'       => $choice['outlineId'],
				'outlineNumber'   => $choice['outlineNumber'],
				'title'           => $choice['title'],
				'replacesTalkId'  => null === $replacing ? null : (string) $replacing['id'],
				'rowVersion'      => null === $replacing ? null : (int) $replacing['rowVersion'],
				// Allowed, and the order of the speakers does not change for it.
				'note'            => ( $context['conductors'][ $date ] ?? null ) === $choice['participantId'] ? self::CONDUCTS_NOTE : null,
			);
			$proposals[]                                 = $proposal;
			$speaker_dates[ $choice['participantId'] ][] = $date;
			if ( null !== $recent_from && $date >= $recent_from ) {
				$speaker_recent[ $choice['participantId'] ] = ( $speaker_recent[ $choice['participantId'] ] ?? 0 ) + 1;
			}
			$outline_uses[ $choice['outlineNumber'] ][] = $date;
		}
		return array(
			'today'           => $today,
			'weeks'           => count( $dates ),
			'repeatWeeks'     => (int) $context['repeatWeeks'],
			'replaceUnlocked' => $replace,
			'proposals'       => $proposals,
			'kept'            => $kept,
			'unfilled'        => $unfilled,
		);
	}

	/**
	 * @param array<string,mixed> $input Request fields.
	 * @return array{from:string,weeks:int,repeatWeeks:int,replaceUnlocked:bool}
	 */
	private static function options( array $input ): array {
		$today = Input::today();
		$from  = array_key_exists( 'from', $input ) && null !== $input['from'] && '' !== $input['from']
			? (string) Input::date( $input['from'], 'from' )
			: $today;
		if ( $from < $today ) {
			throw new Domain_Error( 'Auto-fill starts today or later.', 400, 'autofill_past' );
		}
		return array(
			'from'            => $from,
			'weeks'           => Input::integer( $input['weeks'] ?? self::DEFAULT_WEEKS, 1, self::MAX_WEEKS, 'weeks' ),
			'repeatWeeks'     => Input::integer( $input['repeatWeeks'] ?? self::DEFAULT_REPEAT_WEEKS, self::MIN_REPEAT_WEEKS, self::MAX_REPEAT_WEEKS, 'repeatWeeks' ),
			'replaceUnlocked' => Input::boolean( $input['replaceUnlocked'] ?? false, 'replaceUnlocked' ),
		);
	}

	/**
	 * @param array{from:string,weeks:int,repeatWeeks:int,replaceUnlocked:bool} $options Normalized options.
	 * @return array<string,mixed>
	 */
	private static function context( array $options ): array {
		$today    = Input::today();
		$profile  = Congregation_Profile::values();
		$weekday  = (int) Congregation_Profile::weekday_iso( (string) $profile['weekendMeetingDay'] );
		$dates    = self::weekend_dates( $options['from'], $options['weeks'], $weekday );
		$lookback = self::shift_days( $today, -800 ) ?? $today;
		$end      = array() === $dates ? $options['from'] : $dates[ count( $dates ) - 1 ];
		// Later uses count against the repeat gap too, so read past the window.
		$horizon = self::shift_days( $end, $options['repeatWeeks'] * 7 ) ?? $end;
		$talks   = array();
		$rows    = self::local_talks( $lookback, $horizon );
		// As in Public_Talk_Outlines: a talk on a cancelled or circuit visit weekend was not given.
		$past     = array_filter( $rows, static fn( array $row ): bool => (string) $row['date'] <= $today );
		$not_held = Weekend_Meetings::talks_not_held( $past );
		foreach ( $rows as $row ) {
			if ( isset( $not_held[ (string) $row['id'] ] ) ) {
				continue;
			}
			$talks[] = array(
				'id'                            => (string) $row['id'],
				'date'                          => (string) $row['date'],
				'status'                        => (string) $row['status'],
				'outlineNumber'                 => null === $row['talk_number'] || '' === (string) $row['talk_number'] ? null : (int) $row['talk_number'],
				'speakerParticipantId'          => 1 === (int) $row['is_local'] && ! empty( $row['speaker_participant_id'] ) ? (string) $row['speaker_participant_id'] : '',
				'chairmanParticipantId'         => (string) ( $row['chairman_participant_id'] ?? '' ),
				'watchtowerReaderParticipantId' => (string) ( $row['watchtower_reader_participant_id'] ?? '' ),
				'source'                        => (string) ( $row['assignment_source'] ?? 'manual' ),
				'locked'                        => ! isset( $row['assignment_locked'] ) || 1 === (int) $row['assignment_locked'],
				'rowVersion'                    => max( 1, (int) ( $row['row_version'] ?? 1 ) ),
			);
		}
		$away = array();
		foreach ( Public_Talk_Away::between( $lookback, $horizon ) as $row ) {
			$away[] = array(
				'date'          => (string) $row['date'],
				'participantId' => (string) $row['participantId'],
				'outlineNumber' => $row['talkNumber'],
			);
		}
		$numbers  = Public_Talk_Outlines::outline_numbers_by_participant();
		$speakers = array();
		foreach ( self::approved_speakers() as $row ) {
			$id = (string) $row['id'];
			if ( empty( $numbers[ $id ] ) ) {
				continue;
			}
			$rules       = Participants::rules_row( $row );
			$unavailable = array();
			foreach ( $dates as $date ) {
				if ( ! Schedule::available_on_date_for_rules( $rules, $date, 'weekend' ) ) {
					$unavailable[] = $date;
				}
			}
			$speakers[] = array(
				'id'             => $id,
				'name'           => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
				'outlineNumbers' => $numbers[ $id ],
				'unavailable'    => $unavailable,
			);
		}
		return array(
			'today'           => $today,
			'dates'           => $dates,
			'closedDates'     => self::closed_dates( $dates ),
			'conductors'      => array_map( static fn( array $conductor ): ?string => $conductor['participantId'], Watchtower_Conductors::for_dates( $dates, true, true ) ),
			'repeatWeeks'     => $options['repeatWeeks'],
			'replaceUnlocked' => $options['replaceUnlocked'],
			'talks'           => $talks,
			'away'            => $away,
			'speakers'        => $speakers,
			'outlines'        => Public_Talk_Outlines::active_by_number(),
		);
	}

	/**
	 * @param array<string,mixed> $talk Talk context row.
	 */
	private static function will_replace( array $talk, bool $replace ): bool {
		// An invited or confirmed talk is kept: replacing it would revoke the
		// invitation and drop the speaker's confirmation and media.
		return $replace
			&& 'auto_fill' === (string) ( $talk['source'] ?? '' )
			&& empty( $talk['locked'] )
			&& 'planned' === (string) ( $talk['status'] ?? '' );
	}

	/**
	 * Window dates auto-fill must leave alone, with the reason.
	 *
	 * A congregation event cancels the weekend meeting that week, or the circuit
	 * overseer gives the talk. A talk the overseer cancelled is not refilled.
	 *
	 * @param list<string> $dates Window dates.
	 * @return array<string,string>
	 */
	private static function closed_dates( array $dates ): array {
		global $wpdb;
		if ( array() === $dates ) {
			return array();
		}
		$closed = array();
		foreach ( Weekend_Meetings::parts_not_held( $dates ) as $date => $parts ) {
			$closed[ (string) $date ] = Weekend_Meetings::SPEAKER_ONLY === $parts
				? 'Kept. The circuit overseer gives the talk that weekend.'
				: 'Kept. A congregation event cancels the meeting that week.';
		}
		Db::clear_error();
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT date FROM %i WHERE status = 'cancelled' AND date >= %s AND date <= %s LIMIT 201",
				Tables::name( 'public_talks' ),
				$dates[0],
				$dates[ count( $dates ) - 1 ]
			)
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 200 ) {
			throw new \RuntimeException( 'Cancelled public talks could not be read for auto-fill.' );
		}
		foreach ( $rows as $date ) {
			$closed[ (string) $date ] ??= 'Kept. The talk on this date was cancelled.';
		}
		return $closed;
	}

	/**
	 * @param array<string,list<string>> $speaker_dates Speaker id to talk dates.
	 * @return array<string,string> Speaker id to the latest talk date on or before $date.
	 */
	private static function last_spoken( array $speaker_dates, string $date ): array {
		$last = array();
		foreach ( $speaker_dates as $speaker_id => $talk_dates ) {
			foreach ( $talk_dates as $talk_date ) {
				if ( $talk_date <= $date && ( ! isset( $last[ $speaker_id ] ) || $talk_date > $last[ $speaker_id ] ) ) {
					$last[ $speaker_id ] = $talk_date;
				}
			}
		}
		return $last;
	}

	/**
	 * @param array<int,list<string>> $uses Outline number to dates.
	 */
	private static function remember_outline( array &$uses, mixed $number, string $date ): void {
		if ( null === $number || '' === (string) $number ) {
			return;
		}
		$uses[ (int) $number ][] = $date;
	}

	/**
	 * @param list<array<string,mixed>>                $speakers
	 * @param array<string,true>                       $blocked
	 * @param array<string,string>                     $last
	 * @param array<string,int>                        $recent
	 * @param array<int,list<string>>                  $outline_uses
	 * @param array<int,array{id:string,title:string}> $outlines
	 * @return array{participantId:string,name:string,outlineId:string,outlineNumber:int,title:string}|null
	 */
	private static function choose(
		string $date,
		array $speakers,
		array $blocked,
		array $last,
		array $recent,
		array $outline_uses,
		array $outlines,
		int $repeat_days
	): ?array {
		$eligible = array();
		foreach ( $speakers as $speaker ) {
			$id = (string) $speaker['id'];
			if ( isset( $blocked[ $id ] ) || in_array( $date, $speaker['unavailable'], true ) ) {
				continue;
			}
			$outline = self::choose_outline( $speaker['outlineNumbers'], $date, $outline_uses, $outlines, $repeat_days );
			if ( null === $outline ) {
				continue;
			}
			$eligible[] = array(
				'participantId' => $id,
				'name'          => (string) $speaker['name'],
				'last'          => $last[ $id ] ?? null,
				'recent'        => $recent[ $id ] ?? 0,
			) + $outline;
		}
		if ( array() === $eligible ) {
			return null;
		}
		usort(
			$eligible,
			static function ( array $left, array $right ): int {
				if ( null === $left['last'] xor null === $right['last'] ) {
					return null === $left['last'] ? -1 : 1;
				}
				if ( $left['last'] !== $right['last'] ) {
					return (string) $left['last'] <=> (string) $right['last'];
				}
				if ( $left['recent'] !== $right['recent'] ) {
					return $left['recent'] <=> $right['recent'];
				}
				return $left['participantId'] <=> $right['participantId'];
			}
		);
		$best = $eligible[0];
		unset( $best['last'], $best['recent'] );
		return $best;
	}

	/**
	 * @param list<int>                                $numbers
	 * @param array<int,list<string>>                  $uses
	 * @param array<int,array{id:string,title:string}> $outlines
	 * @return array{outlineId:string,outlineNumber:int,title:string}|null
	 */
	private static function choose_outline( array $numbers, string $date, array $uses, array $outlines, int $repeat_days ): ?array {
		$choices = array();
		foreach ( $numbers as $number ) {
			$number = (int) $number;
			if ( ! isset( $outlines[ $number ] ) || self::outline_too_soon( $uses[ $number ] ?? array(), $date, $repeat_days ) ) {
				continue;
			}
			$latest = null;
			foreach ( $uses[ $number ] ?? array() as $used ) {
				if ( null === $latest || $used > $latest ) {
					$latest = $used;
				}
			}
			$choices[] = array(
				'outlineId'     => $outlines[ $number ]['id'],
				'outlineNumber' => $number,
				'title'         => $outlines[ $number ]['title'],
				'latest'        => $latest,
			);
		}
		if ( array() === $choices ) {
			return null;
		}
		usort(
			$choices,
			static function ( array $left, array $right ): int {
				if ( null === $left['latest'] xor null === $right['latest'] ) {
					return null === $left['latest'] ? -1 : 1;
				}
				if ( $left['latest'] !== $right['latest'] ) {
					return (string) $left['latest'] <=> (string) $right['latest'];
				}
				return $left['outlineNumber'] <=> $right['outlineNumber'];
			}
		);
		unset( $choices[0]['latest'] );
		return $choices[0];
	}

	/**
	 * @param list<string> $used Dates this outline number was used.
	 */
	private static function outline_too_soon( array $used, string $date, int $repeat_days ): bool {
		foreach ( $used as $previous ) {
			$days = self::days_between( $previous, $date );
			if ( null !== $days && $days < $repeat_days ) {
				return true;
			}
		}
		return false;
	}

	private static function days_between( string $left, string $right ): ?int {
		$a = \DateTimeImmutable::createFromFormat( '!Y-m-d', $left, new \DateTimeZone( 'UTC' ) );
		$b = \DateTimeImmutable::createFromFormat( '!Y-m-d', $right, new \DateTimeZone( 'UTC' ) );
		if ( false === $a || false === $b ) {
			return null;
		}
		return (int) $a->diff( $b )->days;
	}

	private static function shift_days( string $date, int $days ): ?string {
		$cursor = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
		if ( false === $cursor ) {
			return null;
		}
		$sign = $days < 0 ? '' : '+';
		return $cursor->modify( $sign . $days . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private static function local_talks( string $from, string $to ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, date, talk_number, is_local, speaker_participant_id, chairman_participant_id,
					watchtower_reader_participant_id, status, assignment_source, assignment_locked, row_version
				 FROM %i
				 WHERE status <> 'cancelled' AND date >= %s AND date <= %s
				 ORDER BY date, id
				 LIMIT 2001",
				Tables::name( 'public_talks' ),
				$from,
				$to
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'Public talks could not be read for auto-fill.' );
		}
		return $rows;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private static function approved_speakers(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE active = 1 AND (leave_date IS NULL OR leave_date >= %s)
				   AND gender = 'M' AND is_approved_public_speaker = 1
				   AND (is_elder = 1 OR is_ministerial_servant = 1)
				 ORDER BY id
				 LIMIT 2001",
				Tables::name( 'participants' ),
				Input::today()
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'Approved public speakers could not be read.' );
		}
		return $rows;
	}

	/**
	 * @param list<array<string,mixed>> $proposals
	 * @return list<string>
	 */
	private static function lines( array $proposals ): array {
		$lines = array();
		foreach ( $proposals as $proposal ) {
			$lines[] = implode(
				'|',
				array(
					(string) $proposal['date'],
					(string) $proposal['participantId'],
					(string) $proposal['outlineId'],
					(string) ( $proposal['replacesTalkId'] ?? '' ),
					(string) ( $proposal['rowVersion'] ?? '' ),
				)
			);
		}
		sort( $lines, SORT_STRING );
		return $lines;
	}

	/**
	 * @return list<string>
	 */
	private static function confirmed_lines( mixed $proposals ): array {
		if ( ! is_array( $proposals ) || ! array_is_list( $proposals ) ) {
			throw new Domain_Error( 'proposals must be the preview list.', 400, 'invalid_proposals' );
		}
		$lines = array();
		foreach ( $proposals as $proposal ) {
			if ( ! is_array( $proposal ) ) {
				throw new Domain_Error( 'proposals must be the preview list.', 400, 'invalid_proposals' );
			}
			$lines[] = implode(
				'|',
				array(
					(string) Input::date( $proposal['date'] ?? '', 'date' ),
					Input::id( $proposal['participantId'] ?? '', 'participantId' ),
					Input::id( $proposal['outlineId'] ?? '', 'outlineId' ),
					isset( $proposal['replacesTalkId'] ) && '' !== $proposal['replacesTalkId']
						? Input::id( $proposal['replacesTalkId'], 'replacesTalkId' )
						: '',
					isset( $proposal['rowVersion'] ) && '' !== $proposal['rowVersion']
						? (string) Input::integer( $proposal['rowVersion'], 1, 4294967295, 'rowVersion' )
						: '',
				)
			);
		}
		sort( $lines, SORT_STRING );
		return $lines;
	}

	/**
	 * @param array<string,mixed> $proposal One preview row.
	 * @return array<string,mixed>
	 */
	private static function write_proposal( array $proposal ): array {
		$fields = array(
			'date'                 => $proposal['date'],
			'isLocal'              => true,
			'speakerParticipantId' => $proposal['participantId'],
			'outlineId'            => $proposal['outlineId'],
			'customOutline'        => false,
			'status'               => 'planned',
			'programmeWrite'       => true,
			'assignmentSource'     => 'auto_fill',
			'assignmentLocked'     => false,
		);
		if ( null !== ( $proposal['replacesTalkId'] ?? null ) ) {
			$fields['expectedVersion'] = $proposal['rowVersion'];
			return Public_Talks::update( (string) $proposal['replacesTalkId'], $fields );
		}
		return Public_Talks::create( $fields );
	}
}
