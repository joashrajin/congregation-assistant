<?php
/**
 * Congregation's Publisher Record (S-21) PDF export.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Publisher_Records;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Redraw the S-21 layout, one A4 page per publisher.
 *
 * Exports::authorize_context() has already verified congregation scope, the
 * browser session, and the request nonce before build() runs.
 */
final class Publisher_Record_Export {
	/**
	 * Cards per PDF. dompdf needs about 2 MB for each page (measured: 100 cards
	 * peak at roughly 230 MB), so more than this can exhaust a 256 MB PHP limit
	 * with an uncatchable fatal error. Larger congregations export one group at a
	 * time, which Exports allows for the S-21.
	 */
	public const MAX_CARDS = 60;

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
	 * Build one PDF with a page per publisher.
	 *
	 * @param array<int,string> $participant_ids Publishers to include, in page order.
	 * @param int               $service_year    Service year.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When there is nothing to export or too much.
	 */
	public static function build( array $participant_ids, int $service_year ): array {
		if ( array() === $participant_ids ) {
			throw new \RuntimeException( 'There are no publisher records for this service year.' );
		}
		if ( count( $participant_ids ) > self::MAX_CARDS ) {
			throw new \RuntimeException( 'Too many publisher records for one PDF; export one group at a time.' );
		}
		$cards  = Publisher_Records::load_cards( $participant_ids, $service_year );
		$single = 1 === count( $cards );
		return array(
			'mime'     => 'application/pdf',
			'filename' => sprintf( 'clm-s21-service-year-%d%s.pdf', $service_year, $single ? '' : '-all' ),
			'bytes'    => Form_Pdf::render( self::html( $cards ) ),
			'count'    => count( $cards ),
		);
	}

	/**
	 * Build the PDF sent along when a publisher moves: this service year and the
	 * one before it, a page each. A year before they joined is left out.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @param int    $service_year   The later service year.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws \RuntimeException When the records cannot be read safely.
	 */
	public static function build_two_year( string $participant_id, int $service_year ): array {
		$years = Publisher_Records::transfer_years( $participant_id, $service_year );
		$cards = array();
		foreach ( $years as $year ) {
			$cards = array_merge( $cards, Publisher_Records::load_cards( array( $participant_id ), $year ) );
		}
		return array(
			'mime'     => 'application/pdf',
			'filename' => sprintf( 'clm-s21-service-year-%s.pdf', implode( '-', $years ) ),
			'bytes'    => Form_Pdf::render( self::html( $cards ) ),
			'count'    => count( $cards ),
		);
	}

	/**
	 * Build the complete multi-page HTML document.
	 *
	 * @param list<array<string,mixed>> $cards Loaded cards.
	 */
	public static function html( array $cards ): string {
		$pages = array();
		foreach ( $cards as $card ) {
			$pages[] = self::page( $card );
		}
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:14mm 12mm 12mm}body{font-family:"DejaVu Sans",sans-serif;font-size:9.5pt;color:#000;margin:0}'
			. '.page{page-break-after:always}.page:last-child{page-break-after:auto}'
			. 'h1{font-size:13pt;font-weight:bold;text-align:center;margin:4mm 0 6mm;letter-spacing:.3pt}'
			. '.head{width:100%;border-collapse:collapse;margin-bottom:5mm}.head td{padding:1.2mm 0;font-weight:bold;vertical-align:top}'
			. '.head .value{font-weight:normal}.box{font-family:"DejaVu Sans",sans-serif;font-weight:normal;font-size:10.5pt}'
			. '.roles td{padding-top:1.2mm;font-weight:bold}'
			. '.grid{width:100%;border-collapse:collapse;table-layout:fixed}.grid th,.grid td{border:.8pt solid #000;padding:1.6mm 1.4mm}'
			. '.grid th{font-weight:bold;text-align:center;vertical-align:middle;font-size:9pt;line-height:1.15}'
			. '.grid th.sy{text-align:left}.grid th small{font-weight:normal;font-size:8.5pt}'
			. '.grid td{height:6.6mm;vertical-align:middle}.grid td.c{text-align:center}.grid td.r{text-align:right}'
			. '.grid td.remarks{font-size:8.5pt;overflow-wrap:break-word}'
			. '.grid tr.total td.blank{border:none}.grid tr.total td.label{border:none;text-align:right;font-weight:bold}'
			. '.code{position:fixed;bottom:0;left:0;font-size:7.5pt}'
			. '</style></head><body><div class="code">S-21-E</div>' . implode( '', $pages ) . '</body></html>';
	}

	/**
	 * Render one publisher's page.
	 *
	 * @param array<string,mixed> $card Loaded card.
	 */
	private static function page( array $card ): string {
		$p       = $card['participant'];
		$name    = trim( (string) $p['firstName'] . ' ' . (string) $p['lastName'] );
		$pioneer = (string) ( $p['pioneerStatus'] ?? 'none' );
		$hope    = $p['hope'] ?? null;
		$head    = '<table class="head">'
			. '<tr><td style="width:62%">Name: <span class="value">' . Form_Pdf::html( $name ) . '</span></td><td></td><td></td></tr>'
			. '<tr><td>Date of birth: <span class="value">' . Form_Pdf::html( Form_Pdf::date( $p['dateOfBirth'] ?? null ) ) . '</span></td>'
			. '<td>' . Form_Pdf::box( 'M' === $p['gender'], 'Male' ) . '</td><td>' . Form_Pdf::box( 'F' === $p['gender'], 'Female' ) . '</td></tr>'
			. '<tr><td>Date of baptism: <span class="value">' . Form_Pdf::html( Form_Pdf::date( $p['baptismDate'] ?? null ) ) . '</span></td>'
			. '<td>' . Form_Pdf::box( 'other_sheep' === $hope, 'Other sheep' ) . '</td><td>' . Form_Pdf::box( 'anointed' === $hope, 'Anointed' ) . '</td></tr>'
			. '</table>'
			. '<table class="head roles"><tr>'
			. '<td>' . Form_Pdf::box( (bool) $p['isElder'], 'Elder' ) . '</td>'
			. '<td>' . Form_Pdf::box( (bool) $p['isMinisterialServant'], 'Ministerial servant' ) . '</td>'
			. '<td>' . Form_Pdf::box( 'regular' === $pioneer, 'Regular pioneer' ) . '</td>'
			. '<td>' . Form_Pdf::box( 'special' === $pioneer, 'Special pioneer' ) . '</td>'
			. '<td>' . Form_Pdf::box( 'field_missionary' === $pioneer, 'Field missionary' ) . '</td>'
			. '</tr></table>';

		$rows = '';
		foreach ( $card['months'] as $month ) {
			$reported = (bool) $month['reported'];
			$rows    .= '<tr><td>' . self::MONTH_NAMES[ (int) $month['month'] ] . '</td>'
				. '<td class="c">' . Form_Pdf::box( $reported && (bool) $month['sharedInMinistry'] ) . '</td>'
				. '<td class="c">' . ( $reported && null !== $month['bibleStudies'] && (int) $month['bibleStudies'] > 0 ? (string) (int) $month['bibleStudies'] : '' ) . '</td>'
				. '<td class="c">' . Form_Pdf::box( $reported && (bool) $month['auxiliaryPioneer'] ) . '</td>'
				. '<td class="r">' . Form_Pdf::html( Form_Pdf::number( $reported ? $month['hours'] : null ) ) . '</td>'
				. '<td class="remarks">' . Form_Pdf::html( ! empty( $month['restricted'] ) ? 'Recorded under another group' : Form_Pdf::remarks_with_credit( $month['creditHours'] ?? null, (string) ( $month['remarks'] ?? '' ) ) ) . '</td></tr>';
		}
		$total = (float) $card['totalHours'] > 0 ? Form_Pdf::number( (float) $card['totalHours'] ) : '';
		// The S-21 has no column for credit hours: they go under Remarks, and the Total of the hours leaves them out.
		$credit = Form_Pdf::remarks_with_credit( (float) ( $card['totalCreditHours'] ?? 0 ), '' );
		$grid   = '<table class="grid">'
			. '<thead><tr><th class="sy" style="width:14%">Service Year<br><span style="font-weight:normal">' . (int) $card['serviceYear'] . '</span></th>'
			. '<th style="width:12%">Shared in Ministry</th><th style="width:12%">Bible Studies</th><th style="width:12%">Auxiliary Pioneer</th>'
			. '<th style="width:12%">Hours<br><small>(If pioneer or field missionary)</small></th><th style="width:38%">Remarks</th></tr></thead>'
			. '<tbody>' . $rows
			. '<tr class="total"><td class="blank"></td><td class="blank"></td><td class="blank"></td><td class="label">Total</td>'
			. '<td class="r">' . Form_Pdf::html( $total ) . '</td><td' . ( '' === $credit ? '>' : ' class="remarks">' . Form_Pdf::html( $credit ) ) . '</td></tr>'
			. '</tbody></table>';

		return '<div class="page"><h1>CONGREGATION’S PUBLISHER RECORD</h1>' . $head . $grid . '</div>';
	}
}
