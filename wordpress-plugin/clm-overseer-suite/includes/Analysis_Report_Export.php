<?php
/**
 * Congregation Analysis Report (S-10) PDF export.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Analysis_Report;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Redraw the S-10 layout with the effective figures for one service year.
 *
 * The official instructions are not reproduced; each figure carries a short
 * description of how Congregation Assistant calculated it. Exports::
 * authorize_context() has verified congregation scope, the browser session,
 * and the nonce before build() runs.
 */
final class Analysis_Report_Export {
	/** Figure label and description, in form order after the attendance table. */
	private const ROWS = array(
		'activePublishers'       => array( 'Active publishers', 'Publishers, including pioneers, baptized and unbaptized, who reported in at least one month from March through August.' ),
		'inactivePublishers'     => array( 'Inactive publishers', 'Publishers who reached six months in a row without a report during this service year.' ),
		'reactivatedPublishers'  => array( 'Reactivated publishers', 'Publishers who reported again during this service year after six or more months without a report.' ),
		'deafPublishers'         => array( 'Deaf publishers', 'Deaf publishers who depend on sign language.' ),
		'blindPublishers'        => array( 'Blind publishers', 'Blind publishers in the congregation.' ),
		'incarceratedPublishers' => array( 'Incarcerated publishers', 'Publishers who are incarcerated or confined to a facility.' ),
	);

	/**
	 * Build the S-10 PDF.
	 *
	 * @param int $service_year Service year.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 */
	public static function build( int $service_year ): array {
		return array(
			'mime'     => 'application/pdf',
			'filename' => sprintf( 'clm-s10-service-year-%d.pdf', $service_year ),
			'bytes'    => Form_Pdf::render( self::html( Analysis_Report::report( $service_year ) ) ),
			'count'    => 1,
		);
	}

	/**
	 * Build the HTML document.
	 *
	 * @param array<string,mixed> $report Effective report.
	 */
	public static function html( array $report ): string {
		$values = $report['values'];
		$value  = static fn( string $key ): string => null === ( $values[ $key ] ?? null ) ? '' : (string) (int) $values[ $key ];
		$rows   = '';
		foreach ( self::ROWS as $key => [ $label, $description ] ) {
			$rows .= self::figure( $label, $description, $value( $key ) );
		}
		$assistance = (string) ( $report['acceptAssistance'] ?? '' );
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:16mm 18mm 14mm}body{font-family:"DejaVu Serif",serif;font-size:10pt;color:#000;margin:0;line-height:1.3}'
			. 'h1{font-size:14pt;font-weight:bold;text-align:center;margin:0 0 7mm;letter-spacing:.3pt}'
			. '.ident{width:100%;border-collapse:collapse;margin-bottom:5mm}.ident td{vertical-align:bottom;padding:0 2mm}'
			. '.line{border-bottom:.6pt dotted #000;height:6mm;font-size:10.5pt}.caption{font-size:7.5pt;text-align:center;padding-top:.8mm}'
			. 'p{margin:0 0 3mm}.att{width:66%;margin:2mm auto 6mm;border-collapse:collapse}.att th,.att td{border:.8pt solid #000;text-align:center}'
			. '.att th{font-weight:normal;font-size:8.5pt;padding:1.5mm}.att td{height:9mm;font-size:12pt}'
			. '.fig{width:100%;border-collapse:collapse;margin-bottom:3.2mm}.fig td{vertical-align:middle}'
			. '.fig .text{padding-right:6mm}.fig .value{width:30mm;border:.8pt solid #000;height:9mm;text-align:center;font-size:12pt}'
			. '.indent{padding-left:6mm}.box-mark{font-family:"DejaVu Sans",sans-serif}'
			. '.sign{width:100%;border-collapse:collapse;margin-top:14mm}.sign td{width:50%;padding:0 4mm}'
			. '.code{position:fixed;bottom:0;left:0;font-size:7.5pt}'
			. '</style></head><body><div class="code">S-10-E</div>'
			. '<h1>CONGREGATION ANALYSIS REPORT</h1>'
			. '<table class="ident"><tr>'
			. '<td style="width:24%"><div class="line">' . Form_Pdf::html( (string) ( $report['congregationNumber'] ?? '' ) ) . '</div><div class="caption">(Congregation number)</div></td>'
			. '<td><div class="line">' . Form_Pdf::html( (string) ( $report['congregationName'] ?? '' ) ) . '</div><div class="caption">(Congregation name, city, and province or state)</div></td>'
			. '</tr></table>'
			. '<p>Service year ' . (int) $report['serviceYear'] . ' (September ' . ( (int) $report['serviceYear'] - 1 ) . ' to August ' . (int) $report['serviceYear'] . '), compiled from the congregation’s meeting attendance record (S-88) and publisher records (S-21).</p>'
			. '<p><strong>Average meeting attendance:</strong> the average of the monthly “Average Attendance Each Week” figures on the S-88, rounded to a whole number.</p>'
			. '<table class="att"><tr><th>Weekend Meeting</th><th>Midweek Meeting</th></tr>'
			. '<tr><td>' . $value( 'averageWeekendAttendance' ) . '</td><td>' . $value( 'averageMidweekAttendance' ) . '</td></tr></table>'
			. $rows
			. self::figure( 'Total number of territories:', '', $value( 'totalTerritories' ) )
			. self::figure( '', 'Territories not worked during the service year (territory covered in a special campaign counts as worked).', $value( 'unworkedTerritories' ), true )
			. '<table class="fig"><tr><td class="text indent">Would the congregation accept help from the branch office to cover unworked territory?</td>'
			. '<td style="width:44mm;text-align:right" class="box-mark">'
			. Form_Pdf::box( 'na' === $assistance, 'NA' ) . '&nbsp;&nbsp;' . Form_Pdf::box( 'yes' === $assistance, 'Yes' ) . '&nbsp;&nbsp;' . Form_Pdf::box( 'no' === $assistance, 'No' )
			. '</td></tr></table>'
			. '<table class="sign"><tr>'
			. '<td><div class="line">' . Form_Pdf::html( (string) ( $report['secretaryName'] ?? '' ) ) . '</div><div class="caption">(Secretary)</div></td>'
			. '<td><div class="line">' . Form_Pdf::html( Form_Pdf::date( $report['dateSubmitted'] ?? null ) ) . '</div><div class="caption">(Date submitted)</div></td>'
			. '</tr></table>'
			. '</body></html>';
	}

	/**
	 * Render one labelled figure with its value box.
	 *
	 * @param string $label       Bold label.
	 * @param string $description Short description.
	 * @param string $value       Printed value.
	 * @param bool   $indent      Whether the row is a sub-item.
	 */
	private static function figure( string $label, string $description, string $value, bool $indent = false ): string {
		$text = ( '' === $label ? '' : '<strong>' . Form_Pdf::html( rtrim( $label, ':' ) ) . ':</strong> ' ) . Form_Pdf::html( $description );
		return '<table class="fig"><tr><td class="text' . ( $indent ? ' indent' : '' ) . '">' . $text . '</td>'
			. '<td class="value">' . Form_Pdf::html( $value ) . '</td></tr></table>';
	}
}
