<?php
/**
 * The hall cleaning and gardening rota as a printable PDF.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Hall_Duties;

defined( 'ABSPATH' ) || exit;

/**
 * Print the hall rota for the notice board, or to send to the other
 * congregations at the hall: one row per week (Monday to Sunday) with the
 * congregation that cleans and the one that does the gardening. Like the
 * view-only link it names congregations only, never our groups, so it can be
 * handed to anyone at the hall. Hall editors make it: WordPress's Hall
 * Cleaning screen and the apps of the Coordinator and cleaning coordinators.
 */
final class Hall_Rota_Export {
	/** Longest name printed in full, in characters. */
	private const MAX_TEXT_CHARS = 120;

	/**
	 * Build the PDF for a run of weeks.
	 *
	 * @param mixed $from  Any date in the first week; this week when empty.
	 * @param mixed $weeks Number of weeks, 1 to 60; 26 when empty.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \CLM\OverseerSuite\Domain\Domain_Error When the dates are invalid.
	 * @throws \RuntimeException When the rota cannot be read or the PDF cannot be made.
	 */
	public static function build( mixed $from = null, mixed $weeks = null ): array {
		$rota = Hall_Duties::rota( $from, $weeks );
		return array(
			'mime'     => 'application/pdf',
			'filename' => self::file_name( $rota['from'], count( $rota['weeks'] ) ),
			'bytes'    => Form_Pdf::render( self::html( $rota ), 'portrait' ),
			'count'    => count( $rota['weeks'] ),
		);
	}

	/**
	 * "clm-hall-rota-2026-11-16-26-weeks.pdf".
	 *
	 * @param string $from  First Monday.
	 * @param int    $weeks Number of weeks.
	 */
	public static function file_name( string $from, int $weeks ): string {
		return 'clm-hall-rota-' . $from . '-' . $weeks . ( 1 === $weeks ? '-week' : '-weeks' ) . '.pdf';
	}

	/**
	 * The whole document: who uses the hall, then one row per week.
	 *
	 * @param array{congregation:string,congregations:list<string>,from:string,thisWeek:string,weeks:list<array{weekStart:string,cleaning:string|null,gardening:string|null}>} $rota Hall_Duties::rota().
	 */
	public static function html( array $rota ): string {
		$body    = '';
		$current = null;
		foreach ( $rota['weeks'] as $week ) {
			$monday = new \DateTimeImmutable( $week['weekStart'], new \DateTimeZone( 'UTC' ) );
			$month  = $monday->format( 'F Y' );
			if ( $month !== $current ) {
				$current = $month;
				$body   .= '<tr class="month"><td colspan="3">' . Form_Pdf::html( $month ) . '</td></tr>';
			}
			$body .= '<tr><td class="c0">' . Form_Pdf::html( self::week_label( $monday ) ) . '</td>'
				. '<td class="c1">' . Form_Pdf::html( self::text( $week['cleaning'] ) ) . '</td>'
				. '<td class="c2">' . Form_Pdf::html( self::text( $week['gardening'] ) ) . '</td></tr>';
		}
		$names = implode( ' · ', array_map( array( self::class, 'text' ), $rota['congregations'] ) );
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:14mm}body{font-family:"DejaVu Sans",sans-serif;font-size:10.5pt;color:#1f2933;margin:0}'
			. '.congregations{font-size:10pt;color:#52606d;text-align:center;margin:0 0 1.5mm}'
			. 'h1{font-size:17pt;font-weight:bold;text-align:center;margin:0 0 6mm}'
			. 'table{width:100%;border-collapse:collapse;table-layout:fixed}thead{display:table-header-group}tr{page-break-inside:avoid}'
			. 'th,td{border-bottom:.6pt solid #9aa5b1;padding:2.4mm 2mm;text-align:left;vertical-align:top;overflow-wrap:break-word}'
			. 'th{font-size:9pt;font-weight:bold;color:#334e68;border-bottom:1.2pt solid #334e68}'
			. 'td.c0{font-weight:bold;white-space:nowrap}.c0{width:34%}.c1{width:33%}.c2{width:33%}'
			. 'tr.month td{font-weight:bold;font-size:10pt;color:#334e68;background:#eef1f4;padding:1.6mm 2mm}'
			. '.note{font-size:8.5pt;color:#52606d;margin-top:4mm}'
			. '</style></head><body>'
			. ( '' === $names ? '' : '<p class="congregations">' . Form_Pdf::html( $names ) . '</p>' )
			. '<h1>' . Form_Pdf::html( 'Kingdom Hall cleaning and gardening' ) . '</h1>'
			. '<table><thead><tr><th class="c0" scope="col">Week (Monday to Sunday)</th><th class="c1" scope="col">Hall cleaning</th><th class="c2" scope="col">Gardening</th></tr></thead>'
			. '<tbody>' . $body . '</tbody></table>'
			. '<p class="note">' . Form_Pdf::html( 'A blank duty is not planned yet.' ) . '</p>'
			. '</body></html>';
	}

	/**
	 * "Mon 16 Nov – Sun 22 Nov 2026".
	 *
	 * @param \DateTimeImmutable $monday The week's Monday.
	 */
	private static function week_label( \DateTimeImmutable $monday ): string {
		return $monday->format( 'D j M' ) . ' – ' . $monday->modify( '+6 days' )->format( 'D j M Y' );
	}

	/**
	 * A name as printed: one line, long names shortened, nothing for not planned.
	 *
	 * @param string|null $value Name, or null.
	 */
	private static function text( ?string $value ): string {
		$value = trim( (string) preg_replace( '/\s+/u', ' ', (string) $value ) );
		if ( mb_strlen( $value, 'UTF-8' ) <= self::MAX_TEXT_CHARS ) {
			return $value;
		}
		return rtrim( mb_substr( $value, 0, self::MAX_TEXT_CHARS - 1, 'UTF-8' ) ) . '…';
	}
}
