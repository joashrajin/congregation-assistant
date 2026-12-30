<?php
/**
 * Away public talks schedule as a clean printable PDF.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Public_Talk_Away;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Print scheduled away public talks in a date range as a clean schedule PDF
 * for public talk overseers and notice boards.
 *
 * WordPress's Public Talks > Away talks export and the phone's share sheet both
 * build it here. Talks come from Public_Talk_Away::for_export(), so the
 * clm_manage_public_talks capability check applies to every export and private
 * overseer notes are never read or printed.
 */
final class Public_Talk_Away_Export {
	/** Longest text field printed in full, in characters. */
	private const MAX_TEXT_CHARS = 120;

	/**
	 * Build the PDF for away public talks between $from and $to.
	 *
	 * @param mixed $from First date (Y-m-d); site today when omitted.
	 * @param mixed $to   Last date (Y-m-d); 365 days after $from when omitted.
	 * @return array{mime:string,filename:string,bytes:string,count:int,from:string,to:string}
	 */
	public static function build( mixed $from = null, mixed $to = null ): array {
		$data   = Public_Talk_Away::for_export( $from, $to );
		$period = self::period_label( $data['from'], $data['to'] );
		return array(
			'mime'     => 'application/pdf',
			'filename' => self::file_name( $data['from'], $data['to'] ),
			'bytes'    => Form_Pdf::render(
				self::html( Congregation_Profile::congregation_name(), $period, $data['talks'] ),
				'portrait'
			),
			'count'    => count( $data['talks'] ),
			'from'     => $data['from'],
			'to'       => $data['to'],
		);
	}

	/**
	 * "clm-away-talks-2026-12.pdf", or "clm-away-talks-2026-12-to-2027-03.pdf".
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 */
	public static function file_name( string $from, string $to ): string {
		$first = substr( $from, 0, 7 );
		$last  = substr( $to, 0, 7 );
		$name  = 'clm-away-talks-' . $first;
		return ( $first === $last ? $name : $name . '-to-' . $last ) . '.pdf';
	}

	/**
	 * Readable period heading for the date range.
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 */
	public static function period_label( string $from, string $to ): string {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = new \DateTimeImmutable( $from, $utc );
		$end   = new \DateTimeImmutable( $to, $utc );
		if ( $from === $to ) {
			return $start->format( 'j F Y' );
		}
		if ( $start->format( 'Y-m' ) === $end->format( 'Y-m' ) ) {
			return $start->format( 'F Y' );
		}
		if ( $start->format( 'Y' ) === $end->format( 'Y' ) ) {
			return $start->format( 'F' ) . ' – ' . $end->format( 'F Y' );
		}
		return $start->format( 'F Y' ) . ' – ' . $end->format( 'F Y' );
	}

	/**
	 * Render the printable HTML table for Dompdf.
	 *
	 * @param string                    $congregation Congregation name; omitted when empty.
	 * @param string                    $period       Readable date range label.
	 * @param list<array<string,mixed>> $talks        Away talks in date order.
	 */
	public static function html( string $congregation, string $period, array $talks ): string {
		$utc    = new \DateTimeZone( 'UTC' );
		$months = array();
		$rows   = array();
		foreach ( $talks as $talk ) {
			$day              = new \DateTimeImmutable( (string) $talk['date'], $utc );
			$month            = $day->format( 'F Y' );
			$months[ $month ] = true;
			$title            = self::text( (string) ( $talk['title'] ?? '' ) );
			$number           = $talk['talkNumber'] ?? null;
			$subject          = is_int( $number )
				? trim( 'No. ' . $number . ( '' === $title ? '' : ' · ' . $title ) )
				: ( '' === $title ? 'To be announced' : $title );
			$rows[]           = array(
				'month' => $month,
				'cells' => array(
					$day->format( 'D j M Y' ),
					self::text( (string) ( $talk['speakerName'] ?? '' ) ),
					$subject,
					self::text( (string) ( $talk['destination'] ?? '' ) ),
				),
			);
		}

		$head = '';
		foreach ( array( 'Date', 'Speaker', 'Talk', 'Destination congregation' ) as $index => $label ) {
			$head .= '<th class="c' . $index . '" scope="col">' . Form_Pdf::html( $label ) . '</th>';
		}

		$body = '';
		if ( array() === $rows ) {
			$body = '<tr class="empty"><td colspan="4">No away public talks are scheduled in this period.</td></tr>';
		} else {
			$multi_month = count( $months ) > 1;
			$current     = null;
			foreach ( $rows as $row ) {
				if ( $multi_month && $row['month'] !== $current ) {
					$current = $row['month'];
					$body   .= '<tr class="month"><td colspan="4">' . Form_Pdf::html( $current ) . '</td></tr>';
				}
				$body .= '<tr>';
				foreach ( $row['cells'] as $index => $cell ) {
					$body .= '<td class="c' . $index . '">' . Form_Pdf::html( $cell ) . '</td>';
				}
				$body .= '</tr>';
			}
		}

		$name = self::text( $congregation );
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:14mm}body{font-family:"DejaVu Sans",sans-serif;font-size:10.5pt;color:#1f2933;margin:0}'
			. '.congregation{font-size:10pt;color:#52606d;text-align:center;margin:0 0 1.5mm}'
			. 'h1{font-size:16pt;font-weight:bold;text-align:center;text-transform:uppercase;letter-spacing:.5pt;margin:0 0 6mm}'
			. 'table{width:100%;border-collapse:collapse;table-layout:fixed}thead{display:table-header-group}tr{page-break-inside:avoid}'
			. 'th,td{border-bottom:.6pt solid #9aa5b1;padding:2.6mm 2mm;text-align:left;vertical-align:top;overflow-wrap:break-word}'
			. 'th{font-size:9pt;font-weight:bold;color:#334e68;border-bottom:1.2pt solid #334e68}'
			. 'td{height:8.5mm;line-height:1.3}td.c0{font-weight:bold;white-space:nowrap}'
			. '.c0{width:18%}.c1{width:24%}.c2{width:34%}.c3{width:24%}'
			. 'tr.month td{font-weight:bold;font-size:10pt;color:#334e68;background:#eef1f4;height:auto;padding:1.8mm 2mm}'
			. 'tr.empty td{color:#52606d;font-style:italic;text-align:center;padding:8mm 4mm}'
			. '</style></head><body>'
			. ( '' === $name ? '' : '<p class="congregation">' . Form_Pdf::html( $name ) . '</p>' )
			. '<h1>' . Form_Pdf::html( 'Away public talks · ' . $period ) . '</h1>'
			. '<table><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table>'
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
