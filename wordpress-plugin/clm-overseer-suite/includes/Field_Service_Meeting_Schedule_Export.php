<?php
/**
 * The meetings for field service of one to three months, as a printable PDF.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service_Meetings;
use CLM\OverseerSuite\Domain\Input;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Print the meetings for field service of one to three months, under
 * Midweek, Cart Witnessing and Afternoon Witnessing, for the notice board or
 * to send on.
 *
 * WordPress's Field Service Meetings page and the phone's share sheet both
 * build it here. The meetings come from Field_Service_Meetings::for_export(),
 * so the capability check and the groups are those of the caller's managing
 * screen: a Group Overseer's sheet holds his own group or groups and the
 * whole congregation's meetings.
 *
 * The sheet only looks forward. No date before the congregation's today is
 * printed and a period that is already past is refused: the plugin does not
 * record when a meeting began or who conducted, so earlier dates would be
 * made up from the meetings as they are now. Zoom links and location notes
 * are never read or printed.
 */
final class Field_Service_Meeting_Schedule_Export {
	/** Longest group, location or name printed in full, in characters. */
	private const MAX_TEXT_CHARS = 120;

	/**
	 * Build the PDF for the months starting at one month.
	 *
	 * @param int $month  First calendar month.
	 * @param int $year   Year of the first month.
	 * @param int $months How many months, 1 to 3.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws Domain_Error When the period is invalid or already past, or the caller may not manage field service meetings.
	 * @throws \RuntimeException When the meetings cannot be read or the PDF cannot be made.
	 */
	public static function build( int $month, int $year, int $months ): array {
		$period = self::period( $month, $year, $months );
		$data   = Field_Service_Meetings::for_export( $period['from'], $period['to'] );
		$rows   = self::rows( $data['rows'] );
		$first  = Public_Talk_Schedule_Export::range( $month, $year, $months )['from'];
		return array(
			'mime'     => 'application/pdf',
			'filename' => self::file_name( $month, $year, $months ),
			'bytes'    => Form_Pdf::render(
				self::html(
					Congregation_Profile::congregation_name(),
					Public_Talk_Schedule_Export::period_label( $month, $year, $months ),
					$data['from'] > $first ? self::from_line( $data['from'] ) : null,
					$rows,
					$months > 1
				),
				'portrait'
			),
			'count'    => count( $rows ),
		);
	}

	/**
	 * The first and last day the PDF covers: the calendar months chosen, from
	 * the congregation's today when the first month has already begun.
	 *
	 * @param int $month  First calendar month.
	 * @param int $year   Year of the first month.
	 * @param int $months How many months, 1 to 3.
	 * @return array{from:string,to:string}
	 * @throws Domain_Error When the period is invalid or ends before today.
	 */
	public static function period( int $month, int $year, int $months ): array {
		$range = Public_Talk_Schedule_Export::range( $month, $year, $months );
		$today = Input::today();
		if ( $range['to'] < $today ) {
			throw new Domain_Error( 'That period is already past. Choose this month or a later one.', 400, 'invalid_period' );
		}
		return array(
			'from' => $range['from'] < $today ? $today : $range['from'],
			'to'   => $range['to'],
		);
	}

	/**
	 * "clm-field-service-meetings-2027-01.pdf", or
	 * "clm-field-service-meetings-2027-01-to-2027-03.pdf": the months chosen,
	 * not the first printed day.
	 *
	 * @param int $month  First calendar month.
	 * @param int $year   Year of the first month.
	 * @param int $months How many months, 1 to 3.
	 * @throws Domain_Error When the period is invalid.
	 */
	public static function file_name( int $month, int $year, int $months ): string {
		$range = Public_Talk_Schedule_Export::range( $month, $year, $months );
		$name  = 'clm-field-service-meetings-' . substr( $range['from'], 0, 7 );
		return ( 1 === $months ? $name : $name . '-to-' . substr( $range['to'], 0, 7 ) ) . '.pdf';
	}

	/**
	 * "From 20 January 2027": the line under the title when the first month
	 * had already begun.
	 *
	 * @param string $from First day covered (Y-m-d).
	 */
	public static function from_line( string $from ): string {
		return 'From ' . ( new \DateTimeImmutable( $from, new \DateTimeZone( 'UTC' ) ) )->format( 'j F Y' );
	}

	/**
	 * The printed rows, in the order given: date, time, group, location and,
	 * except for Cart Witnessing, conductor. A cancelled date keeps its row
	 * and says "Cancelled" where the location would be, with no conductor.
	 * Where groups take turns, a date whose turn moved on is no group's: it
	 * says "Not held" where the group would be, with the event if one cancels
	 * it, and has no location.
	 *
	 * @param list<array{date:string,type:string,groupName:string,startTime:string,locationLabel:string,cancelled:bool,conductorName:?string,notHeld?:string}> $meetings Field_Service_Meetings::for_export() rows.
	 * @return list<array{date:string,month:string,type:string,cells:list<string>,cancelled:bool}>
	 */
	public static function rows( array $meetings ): array {
		$rows = array();
		foreach ( $meetings as $meeting ) {
			$day      = new \DateTimeImmutable( $meeting['date'], new \DateTimeZone( 'UTC' ) );
			$not_held = $meeting['notHeld'] ?? null;
			$place    = $meeting['cancelled'] ? 'Cancelled' : self::text( $meeting['locationLabel'] );
			$cells    = array(
				$day->format( 'D j M' ),
				self::text( $meeting['startTime'] ),
				self::text( $not_held ?? $meeting['groupName'] ),
				null === $not_held ? $place : '',
			);
			if ( Field_Service_Meetings::TYPE_CART !== $meeting['type'] ) {
				$cells[] = $meeting['cancelled'] ? '' : self::text( (string) ( $meeting['conductorName'] ?? '' ) );
			}
			$rows[] = array(
				'date'      => $meeting['date'],
				'month'     => $day->format( 'F Y' ),
				'type'      => $meeting['type'],
				'cells'     => $cells,
				'cancelled' => $meeting['cancelled'],
			);
		}
		return $rows;
	}

	/**
	 * The whole document: the congregation, the months, and one table for
	 * each type that has a meeting, in the types' order. A sheet of several
	 * months starts each month with its name.
	 *
	 * @param string                                                                              $congregation Congregation name; left out when empty.
	 * @param string                                                                              $period       Months covered, e.g. "January 2027".
	 * @param string|null                                                                         $from_line    "From 20 January 2027" when the first month had begun, else null.
	 * @param list<array{date:string,month:string,type:string,cells:list<string>,cancelled:bool}> $rows         Printed rows from rows().
	 * @param bool                                                                                $month_rows   Whether each month starts with its name (several months).
	 */
	public static function html( string $congregation, string $period, ?string $from_line, array $rows, bool $month_rows ): string {
		$sections = '';
		foreach ( Field_Service_Meetings::TYPES as $type ) {
			$of_type = array_values( array_filter( $rows, static fn( array $row ): bool => $row['type'] === $type ) );
			if ( array() === $of_type ) {
				continue;
			}
			$cart   = Field_Service_Meetings::TYPE_CART === $type;
			$labels = $cart ? array( 'Date', 'Time', 'Group', 'Location' ) : array( 'Date', 'Time', 'Group', 'Location', 'Conductor' );
			$head   = '';
			foreach ( $labels as $index => $label ) {
				$head .= '<th class="c' . $index . '" scope="col">' . Form_Pdf::html( $label ) . '</th>';
			}
			$body    = '';
			$current = null;
			foreach ( $of_type as $row ) {
				if ( $month_rows && $row['month'] !== $current ) {
					$current = $row['month'];
					$body   .= '<tr class="month"><td colspan="' . count( $labels ) . '">' . Form_Pdf::html( $current ) . '</td></tr>';
				}
				$body .= '<tr' . ( $row['cancelled'] ? ' class="cancelled"' : '' ) . '>';
				foreach ( $row['cells'] as $index => $cell ) {
					$body .= '<td class="c' . $index . '">' . Form_Pdf::html( $cell ) . '</td>';
				}
				$body .= '</tr>';
			}
			$sections .= '<h2>' . Form_Pdf::html( Field_Service_Meetings::TYPE_LABELS[ $type ] ) . '</h2>'
				. '<table class="' . ( $cart ? 'cart' : 'led' ) . '"><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table>';
		}
		if ( '' === $sections ) {
			$sections = '<p class="empty">' . Form_Pdf::html( 'No field service meetings in this period.' ) . '</p>';
		}
		$name = trim( $congregation );
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:12mm}body{font-family:"DejaVu Sans",sans-serif;font-size:10pt;color:#1f2933;margin:0}'
			. '.congregation{font-size:10pt;color:#52606d;text-align:center;margin:0 0 1.5mm}'
			. 'h1{font-size:16pt;font-weight:bold;text-align:center;margin:0 0 2mm}'
			. '.from{font-size:9pt;color:#52606d;text-align:center;margin:0 0 2mm}'
			. 'h2{font-size:12pt;font-weight:bold;color:#334e68;margin:6mm 0 1.5mm;page-break-after:avoid}'
			. '.empty{text-align:center;color:#52606d;margin:10mm 0 0}'
			. 'table{width:100%;border-collapse:collapse;table-layout:fixed}thead{display:table-header-group}tr{page-break-inside:avoid}'
			. 'th,td{border-bottom:.6pt solid #9aa5b1;padding:2mm 2mm;text-align:left;vertical-align:top;overflow-wrap:break-word}'
			. 'th{font-size:9pt;font-weight:bold;color:#334e68;border-bottom:1.2pt solid #334e68}'
			. 'td{line-height:1.25}td.c0{font-weight:bold;white-space:nowrap}'
			. '.led .c0{width:20%}.led .c1{width:10%}.led .c2{width:22%}.led .c3{width:26%}.led .c4{width:22%}'
			. '.cart .c0{width:20%}.cart .c1{width:10%}.cart .c2{width:30%}.cart .c3{width:40%}'
			. 'tr.month td{font-weight:bold;font-size:10pt;color:#334e68;background:#eef1f4;padding:1.8mm 2mm}'
			. 'tr.cancelled td{color:#616e7c;font-style:italic}tr.cancelled td.c0{font-style:normal}'
			. '</style></head><body>'
			. ( '' === $name ? '' : '<p class="congregation">' . Form_Pdf::html( $name ) . '</p>' )
			. '<h1>' . Form_Pdf::html( 'Field service meetings · ' . $period ) . '</h1>'
			. ( null === $from_line ? '' : '<p class="from">' . Form_Pdf::html( $from_line ) . '</p>' )
			. $sections
			. '</body></html>';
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
