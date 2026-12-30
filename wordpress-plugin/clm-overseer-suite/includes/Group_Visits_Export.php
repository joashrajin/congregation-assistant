<?php
/**
 * Service Overseer group visits schedule as a clean printable notice-board PDF.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Group_Visits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Print the planned and postponed Service Overseer group visits in a date range
 * as a notice-board sheet matching the congregation's Group Visits notice.
 *
 * WordPress's Shepherding > Group visits export and the phone's share sheet
 * both build it here. Visits come from Group_Visits::for_export(), so the
 * Coordinator/Service Overseer permission check applies to every export and
 * encrypted private notes are never read or printed.
 */
final class Group_Visits_Export {
	/** Longest group label printed in full, in characters. */
	private const MAX_TEXT_CHARS = 120;

	/**
	 * Build the notice-board PDF for planned and postponed visits between $from and $to.
	 *
	 * @param mixed $from First date (Y-m-d), today when absent.
	 * @param mixed $to   Last date (Y-m-d), 550 days ahead when absent.
	 * @return array{mime:string,filename:string,bytes:string,count:int,from:string,to:string}
	 */
	public static function build( mixed $from = null, mixed $to = null ): array {
		$data = Group_Visits::for_export( $from, $to );
		return array(
			'mime'     => 'application/pdf',
			'filename' => self::file_name( $data['from'], $data['to'] ),
			'bytes'    => Form_Pdf::render(
				self::html( Congregation_Profile::congregation_name(), $data['visits'] ),
				'portrait'
			),
			'count'    => count( $data['visits'] ),
			'from'     => $data['from'],
			'to'       => $data['to'],
		);
	}

	/**
	 * "clm-group-visits-2026-12.pdf", or "clm-group-visits-2026-12-to-2027-03.pdf".
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 */
	public static function file_name( string $from, string $to ): string {
		$first = substr( $from, 0, 7 );
		$last  = substr( $to, 0, 7 );
		$name  = 'clm-group-visits-' . $first;
		return ( $first === $last ? $name : $name . '-to-' . $last ) . '.pdf';
	}

	/**
	 * Format a visit date range as on the notice board:
	 * - Same day: "05 December 2026"
	 * - Same month: "05 – 06 December 2026"
	 * - Same year, different months: "30 November – 01 December 2026"
	 * - Different years: "31 December 2026 – 01 January 2027"
	 *
	 * @param string $start_date Start date (Y-m-d).
	 * @param string $end_date   End date (Y-m-d).
	 */
	public static function date_range_label( string $start_date, string $end_date ): string {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = new \DateTimeImmutable( $start_date, $utc );
		$end   = new \DateTimeImmutable( $end_date, $utc );
		if ( $start_date === $end_date ) {
			return $start->format( 'd F Y' );
		}
		if ( $start->format( 'Y-m' ) === $end->format( 'Y-m' ) ) {
			return $start->format( 'd' ) . ' – ' . $end->format( 'd F Y' );
		}
		if ( $start->format( 'Y' ) === $end->format( 'Y' ) ) {
			return $start->format( 'd F' ) . ' – ' . $end->format( 'd F Y' );
		}
		return $start->format( 'd F Y' ) . ' – ' . $end->format( 'd F Y' );
	}

	/**
	 * Render the notice-board HTML document for Dompdf.
	 *
	 * @param string                                                                                            $congregation Congregation name; omitted when empty.
	 * @param list<array{id:string,groupId:int,groupName:string,startDate:string,endDate:string,status:string}> $visits       Planned/postponed visits in date order.
	 */
	public static function html( string $congregation, array $visits ): string {
		$name  = self::text( $congregation );
		$title = '' === $name
			? '<span class="u">Group Visits</span>'
			: '<span class="u">' . Form_Pdf::html( $name ) . '</span><br><span class="u">Group Visits</span>';

		$rows = '';
		if ( array() === $visits ) {
			$rows .= '<tr class="spacer"><td>&nbsp;</td></tr>'
				. '<tr class="empty"><td>No group visits are scheduled in this period.</td></tr>'
				. '<tr class="spacer"><td>&nbsp;</td></tr>';
		} else {
			foreach ( $visits as $visit ) {
				$group_name = self::text( (string) $visit['groupName'] );
				$dates      = self::date_range_label( (string) $visit['startDate'], (string) $visit['endDate'] );
				if ( Group_Visits::STATUS_POSTPONED === (string) $visit['status'] ) {
					$dates .= ' (Postponed)';
				}
				$rows .= '<tr class="spacer"><td>&nbsp;</td></tr>'
					. '<tr class="group-row"><td><span class="u">' . Form_Pdf::html( $group_name ) . '</span></td></tr>'
					. '<tr class="date-row"><td>' . Form_Pdf::html( $dates ) . '</td></tr>';
			}
			$rows .= '<tr class="spacer"><td>&nbsp;</td></tr>';
		}

		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:16mm 18mm}'
			. 'body{font-family:"DejaVu Sans",sans-serif;font-size:12pt;color:#111827;margin:0}'
			. 'table.sheet{width:100%;border-collapse:collapse;border:1pt solid #374151}'
			. 'table.sheet td{border:0.6pt solid #4b5563;text-align:center;vertical-align:middle;padding:2.5mm 6mm;line-height:1.35}'
			. 'tr.title-row td{font-size:14pt;font-weight:bold;padding:3.5mm 6mm;line-height:1.45}'
			. 'tr.spacer td{height:5.5mm;padding:0;font-size:6pt}'
			. 'tr.group-row td{font-size:12.5pt;font-weight:bold;padding:2.2mm 6mm}'
			. 'tr.date-row td{font-size:12pt;padding:2.2mm 6mm}'
			. 'tr.empty td{font-size:11.5pt;color:#4b5563;padding:6mm}'
			. 'tr.note-head td{font-size:12pt;font-weight:bold;padding:2.5mm 6mm}'
			. 'tr.note-body td{font-size:11.5pt;padding:3.5mm 8mm;line-height:1.5}'
			. '.u{text-decoration:underline}'
			. '.secretary{margin-top:4mm}'
			. '</style></head><body>'
			. '<table class="sheet"><tbody>'
			. '<tr class="title-row"><td>' . $title . '</td></tr>'
			. $rows
			. '<tr class="note-head"><td><span class="u">NOTE TO GROUP OVERSEERS</span></td></tr>'
			. '<tr class="note-body"><td>'
			. '<div>The week before the visit, please meet with the Service Overseer to discuss the publishers that need help in the ministry. Review service records.</div>'
			. '<div class="secretary"><strong><span class="u">Secretary</span>:</strong> Please be sure to make the records available for each visit</div>'
			. '</td></tr>'
			. '</tbody></table>'
			. '</body></html>';
	}

	/**
	 * Single-line trimmed text, bounded to MAX_TEXT_CHARS.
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
