<?php
/**
 * The public talk schedule for one to three months, as a clean printable PDF.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Weekend_Meetings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Print the public talks of one to three months, one row per weekend meeting,
 * for the notice board or to send on.
 *
 * WordPress's Public Talks export and the phone's share sheet both build it
 * here. The talks come from Public_Talks::between(), so the capability check
 * (the Coordinator, or a valid Public Talk Coordinator duty) and the decrypted
 * visiting speakers are exactly those of the Public Talks screen. A weekend
 * with no meeting (an assembly or convention the congregation's calendar says
 * cancels its meetings) shows that event's name. The weekend of a circuit
 * overseer's visit shows his programme; a talk that still has to be moved away
 * from it is left out, as the page may hang in the hall. A livestream from the
 * branch office shows its title and who says the two prayers. The Watchtower conductor has a column only in a
 * congregation that has a regular one. The page keeps to the schedule: the
 * congregation's name, the months, and the table. While something on it waits to
 * be published, every page says so at the top.
 */
final class Public_Talk_Schedule_Export {
	/** How many months one PDF may cover. */
	public const MONTH_COUNTS = array( 1, 2, 3 );

	/** Longest name or title printed in full, in characters. */
	private const MAX_TEXT_CHARS = 120;

	/** What Public_Talks::between() says waits (`draftRoles`) and this page prints; a host is not on it. */
	private const PRINTED_ROLES = array( 'speaker', 'chairman', 'watchtowerReader', 'openingPrayer', 'closingPrayer' );

	/**
	 * Build the PDF for the months starting at one month.
	 *
	 * @param int $month  First calendar month.
	 * @param int $year   Year of the first month.
	 * @param int $months How many months, 1 to 3.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws Domain_Error When the period is invalid or the caller may not manage public talks.
	 * @throws \RuntimeException When the talks cannot be read or the PDF cannot be made.
	 */
	public static function build( int $month, int $year, int $months ): array {
		$range       = self::range( $month, $year, $months );
		$talks       = Public_Talks::between( $range['from'], $range['to'] );
		$weekend_day = (string) Congregation_Profile::values()['weekendMeetingDay'];
		$no_meeting  = self::no_meeting_weekends( self::weekend_dates( $range['from'], $range['to'], $weekend_day ) );
		$weekends    = array_column( Weekend_Meetings::between( $range['from'], $range['to'], true, true ), null, 'date' );
		$rows        = self::rows( $range['from'], $range['to'], $weekend_day, $talks, $no_meeting, $weekends );
		return array(
			'mime'     => 'application/pdf',
			'filename' => self::file_name( $month, $year, $months ),
			'bytes'    => Form_Pdf::render( self::html( Congregation_Profile::congregation_name(), self::period_label( $month, $year, $months ), $rows ), 'landscape' ),
			'count'    => count( $talks ),
		);
	}

	/**
	 * The first and last day the PDF covers: whole calendar months.
	 *
	 * @param int $month  First calendar month.
	 * @param int $year   Year of the first month.
	 * @param int $months How many months, 1 to 3.
	 * @return array{from:string,to:string}
	 * @throws Domain_Error When the period is invalid.
	 */
	public static function range( int $month, int $year, int $months ): array {
		if ( $month < 1 || $month > 12 || $year < 2000 || $year > 2200 ) {
			throw new Domain_Error( 'Choose a valid month and year.', 400, 'invalid_period' );
		}
		if ( ! in_array( $months, self::MONTH_COUNTS, true ) ) {
			throw new Domain_Error( 'Choose 1, 2 or 3 months.', 400, 'invalid_period' );
		}
		$first = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new \DateTimeZone( 'UTC' ) );
		return array(
			'from' => $first->format( 'Y-m-d' ),
			'to'   => $first->modify( '+' . $months . ' months' )->modify( '-1 day' )->format( 'Y-m-d' ),
		);
	}

	/**
	 * "December 2026", or "December 2026 – February 2027" for several months.
	 *
	 * @param int $month  First calendar month.
	 * @param int $year   Year of the first month.
	 * @param int $months How many months, 1 to 3.
	 * @throws Domain_Error When the period is invalid.
	 */
	public static function period_label( int $month, int $year, int $months ): string {
		$range = self::range( $month, $year, $months );
		$first = self::month_name( $range['from'] );
		return 1 === $months ? $first : $first . ' – ' . self::month_name( $range['to'] );
	}

	/**
	 * "clm-public-talks-2026-12.pdf", or "clm-public-talks-2026-12-to-2027-02.pdf".
	 *
	 * @param int $month  First calendar month.
	 * @param int $year   Year of the first month.
	 * @param int $months How many months, 1 to 3.
	 * @throws Domain_Error When the period is invalid.
	 */
	public static function file_name( int $month, int $year, int $months ): string {
		$range = self::range( $month, $year, $months );
		$name  = 'clm-public-talks-' . substr( $range['from'], 0, 7 );
		return ( 1 === $months ? $name : $name . '-to-' . substr( $range['to'], 0, 7 ) ) . '.pdf';
	}

	/**
	 * Every weekend meeting day in the range, soonest first.
	 *
	 * @param string $from        First date (Y-m-d), inclusive.
	 * @param string $to          Last date (Y-m-d), inclusive.
	 * @param string $weekend_day Configured weekend meeting day, e.g. "sunday"; anything else is read as Sunday.
	 * @return list<string>
	 */
	public static function weekend_dates( string $from, string $to, string $weekend_day ): array {
		$utc         = new \DateTimeZone( 'UTC' );
		$weekend_day = strtolower( $weekend_day );
		if ( ! in_array( $weekend_day, array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ), true ) ) {
			$weekend_day = 'sunday';
		}
		$dates = array();
		$day   = ( new \DateTimeImmutable( $from, $utc ) )->modify( '-1 day' )->modify( 'next ' . $weekend_day );
		for ( $last = new \DateTimeImmutable( $to, $utc ); $day <= $last; $day = $day->modify( '+7 days' ) ) {
			$dates[] = $day->format( 'Y-m-d' );
		}
		return $dates;
	}

	/**
	 * The weekends with no meeting: those an event cancels (an assembly or
	 * convention, unless the event or the settings say otherwise), each with the
	 * event's name, the same weekends the support roster leaves out.
	 *
	 * @param string[] $weekends Weekend meeting dates (Y-m-d).
	 * @return array<string,string> Event name(s) by weekend date.
	 * @throws \RuntimeException When the calendar cannot be read safely.
	 */
	public static function no_meeting_weekends( array $weekends ): array {
		$weeks = array();
		foreach ( $weekends as $date ) {
			$weeks[ $date ] = Congregation_Profile::week_dates( $date );
		}
		$no_meeting = array();
		foreach ( Support_Digests::operational_week_states( $weeks ) as $date => $week ) {
			if ( true === $week['weekendCancelled'] ) {
				$names                        = implode( ' · ', array_map( array( self::class, 'text' ), $week['weekendCancellingLabels'] ) );
				$no_meeting[ (string) $date ] = '' === $names ? 'No meeting' : $names;
			}
		}
		return $no_meeting;
	}

	/**
	 * One row per weekend meeting in the range, with its talk if there is one,
	 * plus a talk that was put on another day. A meeting with no talk yet stays
	 * blank, so the gaps show; a weekend with no meeting names the event instead,
	 * and says that a talk still planned for it is cancelled.
	 *
	 * @param string                            $from        First date (Y-m-d), inclusive.
	 * @param string                            $to          Last date (Y-m-d), inclusive.
	 * @param string                            $weekend_day Configured weekend meeting day, e.g. "sunday".
	 * @param list<array<string,mixed>>         $talks       Public_Talks::between() records.
	 * @param array<string,string>              $no_meeting  Event name by weekend date, for weekends with no meeting.
	 * @param array<string,array<string,mixed>> $weekends    Weekend_Meetings::between() entries by date.
	 * @return list<array{date:string,month:string,cells:list<string>,cancelled:bool,draft?:true,conductor?:string}>
	 */
	public static function rows( string $from, string $to, string $weekend_day, array $talks, array $no_meeting = array(), array $weekends = array() ): array {
		$by_date = array();
		foreach ( $talks as $talk ) {
			$date = (string) ( $talk['date'] ?? '' );
			if ( $date >= $from && $date <= $to ) {
				$by_date[ $date ][] = $talk;
			}
		}
		foreach ( self::weekend_dates( $from, $to, $weekend_day ) as $weekend ) {
			$by_date[ $weekend ] ??= array();
		}
		ksort( $by_date, SORT_STRING );
		$rows = array();
		foreach ( $by_date as $date => $on_date ) {
			$date = (string) $date;
			// A talk added after one was cancelled replaces it on the schedule.
			$held = array_values( array_filter( $on_date, static fn( array $talk ): bool => 'cancelled' !== ( $talk['status'] ?? '' ) ) );
			if ( isset( $no_meeting[ $date ] ) ) {
				$rows[] = self::row( $date, null, true, array() === $held ? $no_meeting[ $date ] : 'Cancelled · ' . $no_meeting[ $date ] );
				continue;
			}
			$visit = $weekends[ $date ]['circuitVisit'] ?? null;
			if ( is_array( $visit ) ) {
				$rows[] = self::visit_row( $date, $visit, $held );
				continue;
			}
			if ( array() === $held && array() !== $on_date ) {
				$rows[] = self::row( $date, null, true );
				continue;
			}
			if ( array() === $held ) {
				$rows[] = self::row( $date, null, false );
				continue;
			}
			foreach ( $held as $talk ) {
				$rows[] = self::row( $date, $talk, false );
			}
		}
		if ( array() === array_filter( $weekends, static fn( array $weekend ): bool => null !== $weekend['conductor'] ) ) {
			return $rows;
		}
		// A weekend that still needs a conductor stays blank, as one without a chairman does.
		return array_map(
			static function ( array $row ) use ( $weekends ): array {
				$conductor        = $row['cancelled'] ? null : ( $weekends[ $row['date'] ]['conductor'] ?? null );
				$row['conductor'] = self::text( (string) ( $conductor['name'] ?? '' ) );
				if ( ! empty( $conductor['draft'] ) ) {
					$row['draft'] = true;
				}
				return $row;
			},
			$rows
		);
	}

	/**
	 * The row of a circuit overseer's visit: his two talks, the short Watchtower
	 * study and the closing song, with the chairman and the reader of the talk
	 * planned for that day. The planned talk itself does not take place.
	 *
	 * @param string                    $date  Weekend meeting date (Y-m-d).
	 * @param array<string,mixed>       $visit One Weekend_Meetings::visits() entry.
	 * @param list<array<string,mixed>> $held  Talks still planned for that date.
	 * @return array{date:string,month:string,cells:list<string>,cancelled:bool,draft?:true}
	 */
	private static function visit_row( string $date, array $visit, array $held ): array {
		$title = static fn( string $key ): string => self::text( (string) ( $visit[ $key ] ?? Weekend_Meetings::TITLE_TO_BE_ANNOUNCED ) );
		$lines = array(
			'Public talk: ' . $title( 'publicTalkTitle' ),
			sprintf( 'Watchtower study: %d minutes', $visit['watchtowerMinutes'] ),
			'Concluding talk: ' . $title( 'concludingTalkTitle' ),
		);
		if ( is_int( $visit['closingSongNumber'] ?? null ) ) {
			$lines[] = 'Closing song: ' . $visit['closingSongNumber'];
		}
		$row      = self::row( $date, null, false );
		$chairman = '';
		$reader   = '';
		// His own talk first: a talk that has to be moved only fills what his leaves empty.
		usort( $held, static fn( array $a, array $b ): int => Weekend_Meetings::displaces( $visit, $a ) <=> Weekend_Meetings::displaces( $visit, $b ) );
		foreach ( $held as $talk ) {
			$planned = self::row( $date, $talk, false )['cells'];
			$printed = array();
			if ( '' === $chairman && '' !== $planned[4] ) {
				$chairman  = $planned[4];
				$printed[] = 'chairman';
			}
			if ( '' === $reader && '' !== $planned[5] ) {
				$reader    = $planned[5];
				$printed[] = 'watchtowerReader';
			}
			if ( ! Weekend_Meetings::displaces( $visit, $talk ) ) {
				$row['cells'][3] = $planned[3];
				$printed[]       = 'speaker';
			}
			if ( self::waits( $talk, $printed ) ) {
				$row['draft'] = true;
			}
		}
		$row['cells'][1] = implode( "\n", $lines );
		$row['cells'][2] = self::text( (string) ( $visit['overseerName'] ?? '' ) );
		$row['cells'][2] = '' === $row['cells'][2] ? 'Circuit overseer' : $row['cells'][2] . ' (circuit overseer)';
		$row['cells'][4] = $chairman;
		$row['cells'][5] = $reader;
		return $row;
	}

	/**
	 * One printed row: date, talk, speaker, song, chairman, reader.
	 *
	 * @param string                   $date      Meeting date (Y-m-d).
	 * @param array<string,mixed>|null $talk      Public_Talks shape, or null for no talk.
	 * @param bool                     $cancelled Whether the week's talk was cancelled, or the week has no meeting.
	 * @param string                   $reason    What to print for it instead of "Cancelled", such as the assembly's name.
	 * @return array{date:string,month:string,cells:list<string>,cancelled:bool,draft?:true} `draft` when something in it waits to be published.
	 */
	public static function row( string $date, ?array $talk, bool $cancelled, string $reason = '' ): array {
		$day   = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );
		$cells = array( $day->format( 'D j M' ), '', '', '', '', '' );
		if ( $cancelled ) {
			$cells[1] = '' === $reason ? 'Cancelled' : $reason;
		} elseif ( null !== $talk && Public_Talks::is_livestream( $talk ) ) {
			$title    = self::text( (string) ( $talk['title'] ?? '' ) );
			$cells[1] = implode(
				"\n",
				array(
					'' === $title ? Public_Talks::LIVESTREAM_TITLE : $title,
					rtrim( 'Opening prayer: ' . self::text( (string) ( $talk['openingPrayerName'] ?? '' ) ) ),
					rtrim( 'Closing prayer: ' . self::text( (string) ( $talk['closingPrayerName'] ?? '' ) ) ),
				)
			);
			$cells[2] = 'Branch programme';
		} elseif ( null !== $talk ) {
			$title    = self::text( (string) ( $talk['title'] ?? '' ) );
			$number   = $talk['talkNumber'] ?? null;
			$cells[1] = is_int( $number ) ? trim( 'No. ' . $number . ( '' === $title ? '' : ' · ' . $title ) ) : $title;
			$speaker  = self::text( (string) ( $talk['speakerName'] ?? '' ) );
			if ( '' !== $speaker && false === ( $talk['isLocal'] ?? true ) ) {
				$from_congregation = self::text( (string) ( $talk['speakerCongregation'] ?? '' ) );
				$speaker          .= '' === $from_congregation ? ' (visiting)' : ' (' . $from_congregation . ')';
			}
			$cells[2] = $speaker;
			$cells[3] = is_int( $talk['songNumber'] ?? null ) ? (string) $talk['songNumber'] : '';
			$cells[4] = self::text( (string) ( $talk['chairmanName'] ?? '' ) );
			$cells[5] = self::text( (string) ( $talk['watchtowerReaderName'] ?? '' ) );
		}
		$row = array(
			'date'      => $date,
			'month'     => $day->format( 'F Y' ),
			'cells'     => $cells,
			'cancelled' => $cancelled,
		);
		if ( ! $cancelled && null !== $talk && self::waits( $talk, self::PRINTED_ROLES ) ) {
			$row['draft'] = true;
		}
		return $row;
	}

	/**
	 * Whether one of some parts of a talk waits to be published.
	 *
	 * @param array<string,mixed> $talk  Public_Talks shape.
	 * @param string[]            $roles Which parts: speaker (the talk itself), chairman, watchtowerReader, openingPrayer, closingPrayer.
	 */
	private static function waits( array $talk, array $roles ): bool {
		return array() !== array_intersect( $roles, (array) ( $talk['draftRoles'] ?? array() ) );
	}

	/**
	 * The whole document: the congregation, the months, and the table. A
	 * schedule of several months starts each month with its name.
	 *
	 * @param string                                                                                                $congregation Congregation name; left out when empty.
	 * @param string                                                                                                $period       Months covered, e.g. "December 2026".
	 * @param list<array{date:string,month:string,cells:list<string>,cancelled:bool,draft?:true,conductor?:string}> $rows   Printed rows from rows().
	 */
	public static function html( string $congregation, string $period, array $rows ): string {
		$months     = array_values( array_unique( array_map( static fn( array $row ): string => $row['month'], $rows ) ) );
		$conductors = array() !== array_filter( $rows, static fn( array $row ): bool => isset( $row['conductor'] ) );
		$labels     = $conductors
			? array( 'Date', 'Talk', 'Speaker', 'Song', 'Chairman', 'Watchtower conductor', 'Watchtower reader' )
			: array( 'Date', 'Talk', 'Speaker', 'Song', 'Chairman', 'Watchtower reader' );
		$widths     = $conductors
			? '.c0{width:11%}.c1{width:28%}.c2{width:18%}.c3{width:6%}.c4{width:12%}.c5{width:13%}.c6{width:12%}'
			: '.c0{width:11%}.c1{width:31%}.c2{width:22%}.c3{width:6%}.c4{width:15%}.c5{width:15%}';
		$head       = '';
		foreach ( $labels as $index => $label ) {
			$head .= '<th class="c' . $index . '" scope="col">' . Form_Pdf::html( $label ) . '</th>';
		}
		$body    = '';
		$current = null;
		foreach ( $rows as $row ) {
			if ( count( $months ) > 1 && $row['month'] !== $current ) {
				$current = $row['month'];
				$body   .= '<tr class="month"><td colspan="' . count( $labels ) . '">' . Form_Pdf::html( $current ) . '</td></tr>';
			}
			$body .= '<tr' . ( $row['cancelled'] ? ' class="cancelled"' : '' ) . '>';
			$cells = $row['cells'];
			if ( $conductors ) {
				array_splice( $cells, 5, 0, array( $row['conductor'] ?? '' ) );
			}
			foreach ( $cells as $index => $cell ) {
				$body .= '<td class="c' . $index . '">' . str_replace( "\n", '<br>', Form_Pdf::html( $cell ) ) . '</td>';
			}
			$body .= '</tr>';
		}
		$name  = trim( $congregation );
		$draft = array() !== array_filter( $rows, static fn( array $row ): bool => ! empty( $row['draft'] ) );
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:12mm}body{font-family:"DejaVu Sans",sans-serif;font-size:10.5pt;color:#1f2933;margin:0}'
			. '.congregation{font-size:10pt;color:#52606d;text-align:center;margin:0 0 1.5mm}'
			. 'h1{font-size:17pt;font-weight:bold;text-align:center;text-transform:uppercase;letter-spacing:.5pt;margin:0 0 6mm}'
			. 'table{width:100%;border-collapse:collapse;table-layout:fixed}thead{display:table-header-group}tr{page-break-inside:avoid}'
			. 'th,td{border-bottom:.6pt solid #9aa5b1;padding:2.6mm 2mm;text-align:left;vertical-align:top;overflow-wrap:break-word}'
			. 'th{font-size:9pt;font-weight:bold;color:#334e68;border-bottom:1.2pt solid #334e68}'
			. 'td{height:9mm;line-height:1.25}td.c0{font-weight:bold;white-space:nowrap}td.c3,th.c3{text-align:center}'
			. $widths
			. 'tr.month td{font-weight:bold;font-size:10pt;color:#334e68;background:#eef1f4;height:auto;padding:1.8mm 2mm}'
			. 'tr.cancelled td{color:#616e7c;font-style:italic}tr.cancelled td.c0{font-style:normal}'
			// A fixed line stands in the margin above the title, and again on every further page.
			. ( $draft ? '.draft{position:fixed;top:-7mm;left:0;right:0;text-align:center;color:#9b1c1c;font-size:10pt;font-weight:bold;line-height:1}' : '' )
			. '</style></head><body>'
			. ( $draft ? '<div class="draft">' . Form_Pdf::html( Exports::DRAFT_LINE ) . '</div>' : '' )
			. ( '' === $name ? '' : '<p class="congregation">' . Form_Pdf::html( $name ) . '</p>' )
			. '<h1>' . Form_Pdf::html( 'Public talks · ' . $period ) . '</h1>'
			. '<table><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table>'
			. '</body></html>';
	}

	/**
	 * "December 2026" for a date in December 2026.
	 *
	 * @param string $date Any date (Y-m-d).
	 */
	private static function month_name( string $date ): string {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->format( 'F Y' );
	}

	/**
	 * Text as printed: one line, and long text shortened.
	 *
	 * @param string $value Stored text.
	 */
	private static function text( string $value ): string {
		$value = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		if ( mb_strlen( $value, 'UTF-8' ) <= self::MAX_TEXT_CHARS ) {
			return $value;
		}
		return rtrim( mb_substr( $value, 0, self::MAX_TEXT_CHARS - 1, 'UTF-8' ) ) . '…';
	}
}
