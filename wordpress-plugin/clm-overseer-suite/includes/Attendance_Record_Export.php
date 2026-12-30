<?php
/**
 * Congregation Meeting Attendance Record (S-88) PDF export.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Meeting_Attendance;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Redraw the S-88 layout: midweek and weekend tables, each showing the
 * previous and the selected service year side by side.
 *
 * Exports::authorize_context() has already verified congregation scope, the
 * browser session, and the request nonce before build() runs.
 */
final class Attendance_Record_Export {
	private const MONTH_NAMES = array(
		1  => 'January',
		2  => 'February',
		3  => 'March',
		4  => 'April',
		5  => 'May',
		6  => 'June',
		7  => 'July',
		8  => 'August',
		9  => 'September',
		10 => 'October',
		11 => 'November',
		12 => 'December',
	);

	/**
	 * Build the S-88 for a service year and the one before it.
	 *
	 * @param int $service_year Selected service year (right-hand columns).
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 */
	public static function build( int $service_year ): array {
		$previous = Meeting_Attendance::summary( $service_year - 1 );
		$current  = Meeting_Attendance::summary( $service_year );
		return array(
			'mime'     => 'application/pdf',
			'filename' => sprintf( 'clm-s88-service-year-%d.pdf', $service_year ),
			'bytes'    => Form_Pdf::render( self::html( $previous, $current ) ),
			'count'    => 2,
		);
	}

	/**
	 * Build the complete HTML document.
	 *
	 * @param array<string,mixed> $left  Earlier service-year summary.
	 * @param array<string,mixed> $right Later service-year summary.
	 */
	public static function html( array $left, array $right ): string {
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:14mm 12mm 12mm}body{font-family:"DejaVu Serif",serif;font-size:10pt;color:#000;margin:0}'
			. 'h1{font-size:14pt;font-weight:bold;text-align:center;margin:1mm 0 5mm;letter-spacing:.3pt}'
			. 'h2{font-size:12.5pt;font-weight:bold;margin:7mm 0 1.5mm}'
			. 'table{width:100%;border-collapse:collapse;table-layout:fixed}th,td{border:.8pt solid #000;padding:.5mm 1.4mm}'
			. 'th{font-family:"DejaVu Serif",serif;font-size:8pt;font-weight:bold;line-height:1.1;vertical-align:top;text-align:center}'
			. 'th.sy{text-align:left}th.sy span{font-weight:normal}td{height:4.6mm;vertical-align:middle}td.n{text-align:center}'
			. 'td.split{border-left:1.6pt solid #000}th.split{border-left:1.6pt solid #000}'
			. 'td.avg-label{text-align:center;font-weight:bold}'
			. '.code{position:fixed;bottom:0;left:0;font-family:"DejaVu Sans",sans-serif;font-size:7pt}'
			. '</style></head><body><div class="code">S-88-E</div>'
			. '<h1>CONGREGATION MEETING ATTENDANCE RECORD</h1>'
			. '<h2>Midweek Meeting</h2>' . self::section( 'midweek', $left, $right )
			. '<h2>Weekend Meeting</h2>' . self::section( 'weekend', $left, $right )
			. '</body></html>';
	}

	/**
	 * Render one meeting's side-by-side table.
	 *
	 * @param string              $kind  midweek or weekend.
	 * @param array<string,mixed> $left  Earlier service-year summary.
	 * @param array<string,mixed> $right Later service-year summary.
	 */
	private static function section( string $kind, array $left, array $right ): string {
		$head = '';
		foreach ( array( $left, $right ) as $index => $summary ) {
			$split = 1 === $index ? ' split' : '';
			$head .= '<th class="sy' . $split . '" style="width:15%">Service Year<br><span>' . (int) $summary['serviceYear'] . '</span></th>'
				. '<th style="width:11%">Number of Meetings</th><th style="width:11%">Total Attendance</th>'
				. '<th style="width:13%">Average Attendance Each Week</th>';
		}
		$rows = '';
		for ( $i = 0; $i < 12; $i++ ) {
			$rows .= '<tr>';
			foreach ( array( $left, $right ) as $index => $summary ) {
				$month  = $summary['months'][ $i ];
				$values = $month[ $kind ];
				$split  = 1 === $index ? ' split' : '';
				$held   = (int) $values['meetings'] > 0;
				$rows  .= '<td class="' . trim( $split ) . '">' . self::MONTH_NAMES[ (int) $month['month'] ] . '</td>'
					. '<td class="n">' . ( $held ? (string) (int) $values['meetings'] : '' ) . '</td>'
					. '<td class="n">' . ( $held ? (string) (int) $values['total'] : '' ) . '</td>'
					. '<td class="n">' . ( null === $values['average'] ? '' : (string) (int) $values['average'] ) . '</td>';
			}
			$rows .= '</tr>';
		}
		$footer = '<tr>';
		foreach ( array( $left, $right ) as $index => $summary ) {
			$average = $summary['averageAttendanceMonth'][ $kind ];
			$split   = 1 === $index ? ' split' : '';
			$footer .= '<td class="avg-label' . $split . '" colspan="3">Average Attendance Each Month</td>'
				. '<td class="n">' . ( null === $average ? '' : (string) (int) $average ) . '</td>';
		}
		$footer .= '</tr>';
		return '<table><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . $footer . '</tbody></table>';
	}
}
