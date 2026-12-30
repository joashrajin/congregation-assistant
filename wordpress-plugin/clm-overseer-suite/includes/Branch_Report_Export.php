<?php
/**
 * Branch report (S-1) PDF export.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Branch_Report;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Print the numbers of one month's S-1. It names nobody.
 *
 * Exports::authorize_context() has verified congregation scope, the browser
 * session, and the nonce before build() runs.
 */
final class Branch_Report_Export {
	/** Row labels in the order of the branch's form. */
	private const LABELS = array(
		'publishers'        => 'Publishers',
		'auxiliaryPioneers' => 'Auxiliary pioneers',
		'regularPioneers'   => 'Regular pioneers (and special pioneers)',
		'total'             => 'Total',
	);

	/**
	 * Build the S-1 PDF.
	 *
	 * @param int $month Calendar month.
	 * @param int $year  Calendar year.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 */
	public static function build( int $month, int $year ): array {
		$summary = Branch_Report::summary( $month, $year );
		return array(
			'mime'     => 'application/pdf',
			'filename' => sprintf( 'clm-s1-%04d-%02d.pdf', $year, $month ),
			'bytes'    => Form_Pdf::render( self::html( $summary ) ),
			'count'    => (int) $summary['numbers']['total']['reports'],
		);
	}

	/**
	 * Build the HTML document.
	 *
	 * @param array<string,mixed> $summary See Branch_Report::summary().
	 */
	public static function html( array $summary ): string {
		$numbers = $summary['numbers'];
		$month   = gmdate( 'F Y', gmmktime( 12, 0, 0, (int) $summary['month'], 1, (int) $summary['year'] ) );
		$rows    = '';
		foreach ( self::LABELS as $key => $label ) {
			$row   = $numbers[ $key ];
			$rows .= '<tr' . ( 'total' === $key ? ' class="total"' : '' ) . '><td>' . Form_Pdf::html( $label ) . '</td>'
				. '<td class="num">' . (int) $row['reports'] . '</td><td class="num">' . (int) $row['bibleStudies'] . '</td>'
				. '<td class="num">' . ( 'publishers' === $key && (float) $row['hours'] <= 0 ? '–' : Form_Pdf::number( (float) $row['hours'] ) ) . '</td></tr>';
		}
		$notes = array();
		$late  = (int) $numbers['lateReports'];
		if ( $late > 0 ) {
			$notes[] = 1 === $late ? '1 late report from an earlier month is counted in these numbers.' : sprintf( '%d late reports from earlier months are counted in these numbers.', $late );
		}
		$missionaries = (int) $numbers['fieldMissionaries'];
		if ( $missionaries > 0 ) {
			$notes[] = 1 === $missionaries ? '1 field missionary is counted with the publishers.' : sprintf( '%d field missionaries are counted with the publishers.', $missionaries );
		}
		if ( (int) $numbers['missing'] > 0 ) {
			$notes[] = 'Reports still missing for this month' . ( 'sent' === $summary['state'] ? ' when it was sent' : '' ) . ': ' . (int) $numbers['missing'] . '.';
		}
		if ( (int) $numbers['notShared'] > 0 ) {
			$notes[] = 'Reports without a share in the ministry, not counted: ' . (int) $numbers['notShared'] . '.';
		}
		if ( (float) $numbers['creditHours'] > 0 ) {
			$notes[] = 'Credit hours, not in the hours above: ' . Form_Pdf::number( (float) $numbers['creditHours'] ) . '.';
		}
		$notes[] = match ( $summary['state'] ) {
			'sent'   => 'Marked as sent on ' . wp_date( 'j F Y', (int) strtotime( (string) $summary['sentAt'] ) ) . '.',
			'before' => 'From before S-1 reports were marked as sent here: these are today’s numbers.',
			default  => 'Not marked as sent yet: these numbers can still change.',
		};
		$list = '';
		foreach ( $notes as $note ) {
			$list .= '<p>' . Form_Pdf::html( $note ) . '</p>';
		}
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:16mm 18mm 14mm}body{font-family:"DejaVu Serif",serif;font-size:10pt;color:#000;margin:0;line-height:1.35}'
			. 'h1{font-size:14pt;font-weight:bold;text-align:center;margin:0 0 7mm;letter-spacing:.3pt}'
			. '.ident{width:100%;border-collapse:collapse;margin-bottom:6mm}.ident td{vertical-align:bottom;padding:0 2mm}'
			. '.line{border-bottom:.6pt dotted #000;height:6mm;font-size:10.5pt}.caption{font-size:7.5pt;text-align:center;padding-top:.8mm}'
			. 'p{margin:0 0 2.5mm}.grid{width:100%;border-collapse:collapse;margin:0 0 6mm}'
			. '.grid th,.grid td{border:.8pt solid #000;padding:2.2mm 2.8mm;text-align:left}.grid th{font-size:9pt}'
			. '.grid .num{text-align:right}.total td{font-weight:bold}'
			. '.code{position:fixed;bottom:0;left:0;font-size:7.5pt}'
			. '</style></head><body><div class="code">S-1</div>'
			. '<h1>CONGREGATION’S BRANCH REPORT</h1>'
			. '<table class="ident"><tr>'
			. '<td><div class="line">' . Form_Pdf::html( (string) $summary['congregationName'] ) . '</div><div class="caption">(Congregation)</div></td>'
			. '<td style="width:36%"><div class="line">' . Form_Pdf::html( $month ) . '</div><div class="caption">(Month)</div></td>'
			. '</tr></table>'
			. '<table class="grid"><tr><th>Category</th><th class="num">Number of reports</th><th class="num">Bible studies</th><th class="num">Hours</th></tr>' . $rows . '</table>'
			. '<table class="grid"><tr><td>Active publishers (shared in at least one of the last six months)</td><td class="num">' . (int) $numbers['activePublishers'] . '</td></tr>'
			. '<tr><td>Average weekend meeting attendance</td><td class="num">' . ( null === $numbers['weekendAttendance'] ? '–' : (int) $numbers['weekendAttendance'] ) . '</td></tr></table>'
			. $list
			. '</body></html>';
	}
}
