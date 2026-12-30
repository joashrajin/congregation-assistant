<?php
/**
 * Territory Assignment Record (S-13) PDF export.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Territory_Assignment_Record;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Redraw the S-13 layout: twenty rows per A4 page with four assignment slots
 * per row. Each territory takes one row, plus a continuation row for every
 * further four assignments it had during the year, so a page can hold fewer
 * than twenty territories.
 *
 * Exports::authorize_context() has verified congregation-wide territory
 * management, the browser session, and the nonce before build() runs. A
 * territory servant's phone (Mobile::territory_servant_record()) checks the
 * servant first and asks for a page limit.
 */
final class Territory_Record_Export {
	private const SLOTS           = 4;
	private const BLOCKS_PER_PAGE = 20;

	/**
	 * Most pages a phone may ask for. dompdf needs about 2 MB for each page,
	 * as Field_Service_Sheet_Export::MAX_PAGES explains, so a longer record is
	 * downloaded in WordPress instead.
	 */
	public const MAX_PHONE_PAGES = 60;

	/**
	 * Build the S-13 PDF for one service year.
	 *
	 * @param int      $service_year Service year.
	 * @param int|null $max_pages    Refuse a longer record before drawing it; no limit when null.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws Domain_Error When the record has more pages than $max_pages.
	 */
	public static function build( int $service_year, ?int $max_pages = null ): array {
		return self::render( self::record( $service_year, $max_pages ), $service_year );
	}

	/**
	 * Read one service year's S-13 and refuse it when it is longer than $max_pages.
	 *
	 * A phone reads and checks the record first, then spends its PDF
	 * allowance, then render()s it.
	 *
	 * @param int      $service_year Service year.
	 * @param int|null $max_pages    Refuse a longer record; no limit when null.
	 * @return array<string,mixed> S-13 record.
	 * @throws Domain_Error When the record has more pages than $max_pages.
	 */
	public static function record( int $service_year, ?int $max_pages = null ): array {
		$record = Territory_Assignment_Record::record( $service_year );
		if ( null !== $max_pages && self::estimated_pages( $record ) > $max_pages ) {
			throw new Domain_Error( 'This S-13 is too long for a phone. Download it in WordPress.', 413, 'record_too_large' );
		}
		return $record;
	}

	/**
	 * Draw an S-13 record read by record().
	 *
	 * @param array<string,mixed> $record       S-13 record.
	 * @param int                 $service_year Service year.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 */
	public static function render( array $record, int $service_year ): array {
		return array(
			'mime'     => 'application/pdf',
			'filename' => sprintf( 'clm-s13-service-year-%d.pdf', $service_year ),
			'bytes'    => Form_Pdf::render( self::html( $record ) ),
			'count'    => count( $record['territories'] ),
		);
	}

	/**
	 * Count the pages html() will draw for a record, before drawing it.
	 *
	 * Each territory takes one row for every four assignments (at least one),
	 * twenty rows to a page, and an empty record still prints one page.
	 *
	 * @param array<string,mixed> $record S-13 record.
	 */
	public static function estimated_pages( array $record ): int {
		$rows = 0;
		foreach ( $record['territories'] as $territory ) {
			$rows += max( 1, (int) ceil( count( $territory['assignments'] ) / self::SLOTS ) );
		}
		return max( 1, (int) ceil( $rows / self::BLOCKS_PER_PAGE ) );
	}

	/**
	 * Build the complete HTML document.
	 *
	 * @param array<string,mixed> $record S-13 record.
	 */
	public static function html( array $record ): string {
		$blocks = array();
		foreach ( $record['territories'] as $territory ) {
			$chunks = array_chunk( $territory['assignments'], self::SLOTS );
			if ( array() === $chunks ) {
				$chunks = array( array() );
			}
			foreach ( $chunks as $index => $chunk ) {
				$blocks[] = array(
					'number'       => (int) $territory['number'],
					'continuation' => $index > 0,
					'last'         => 0 === $index ? Form_Pdf::html( self::date( $territory['lastDateCompleted'] ) ) : '',
					'assignments'  => $chunk,
				);
			}
		}
		if ( array() === $blocks ) {
			$blocks[] = array(
				'number'       => null,
				'continuation' => false,
				'last'         => '',
				'assignments'  => array(),
			);
		}
		$pages = array();
		foreach ( array_chunk( $blocks, self::BLOCKS_PER_PAGE ) as $page_blocks ) {
			$pages[] = self::page( (int) $record['serviceYear'], $page_blocks );
		}
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:13mm 11mm 12mm}body{font-family:"DejaVu Sans",sans-serif;font-size:8pt;color:#000;margin:0}'
			. '.page{page-break-after:always}.page:last-child{page-break-after:auto}'
			. 'h1{font-size:12.5pt;font-weight:bold;text-align:center;margin:0 0 4mm}'
			. '.sy{font-size:10pt;font-weight:bold;margin:0 0 3mm}.sy span{display:inline-block;min-width:24mm;border-bottom:.8pt solid #000;font-weight:normal;text-align:center}'
			. 'table{width:100%;border-collapse:collapse;table-layout:fixed}th,td{border:.6pt solid #000;padding:.4mm .8mm;text-align:center;vertical-align:middle}'
			. 'th{font-weight:normal;font-size:7.5pt;background:#e6e6e6}td{height:4.3mm;font-size:7.5pt;overflow:hidden;white-space:nowrap}'
			. '.no{border-left:1.6pt solid #000}.slot{border-left:1.6pt solid #000}.end{border-right:1.6pt solid #000}'
			. 'tr.top td{border-top:1.6pt solid #000}thead tr.first th{border-top:1.6pt solid #000}tbody tr:last-child td{border-bottom:1.6pt solid #000}'
			. '.name{text-align:left}.note{font-size:7.5pt;margin-top:1.5mm}'
			. '.code{position:fixed;bottom:0;left:0;font-size:7pt}'
			. '</style></head><body><div class="code">S-13-E</div>' . implode( '', $pages ) . '</body></html>';
	}

	/**
	 * Render one page of territory blocks.
	 *
	 * @param int                       $service_year Service year.
	 * @param list<array<string,mixed>> $blocks       Territory blocks.
	 */
	private static function page( int $service_year, array $blocks ): string {
		$head = '<thead><tr class="first"><th class="no" rowspan="2" style="width:7%">Terr.<br>no.</th><th rowspan="2" style="width:11%">Last date<br>completed*</th>';
		for ( $i = 0; $i < self::SLOTS; $i++ ) {
			$head .= '<th class="slot' . ( self::SLOTS - 1 === $i ? ' end' : '' ) . '" colspan="2">Assigned to</th>';
		}
		$head .= '</tr><tr>';
		for ( $i = 0; $i < self::SLOTS; $i++ ) {
			$head .= '<th class="slot">Date<br>assigned</th><th' . ( self::SLOTS - 1 === $i ? ' class="end"' : '' ) . '>Date<br>completed</th>';
		}
		$head .= '</tr></thead>';
		$body  = '';
		foreach ( $blocks as $block ) {
			$number = null === $block['number'] ? '' : (string) $block['number'] . ( $block['continuation'] ? ' (cont.)' : '' );
			$top    = '<tr class="top"><td class="no" rowspan="2">' . Form_Pdf::html( $number ) . '</td><td rowspan="2">' . $block['last'] . '</td>';
			$bottom = '<tr>';
			for ( $i = 0; $i < self::SLOTS; $i++ ) {
				$assignment = $block['assignments'][ $i ] ?? null;
				$end        = self::SLOTS - 1 === $i ? ' end' : '';
				$top       .= '<td class="slot name' . $end . '" colspan="2">' . Form_Pdf::html( self::assignee( $assignment ) ) . '</td>';
				$bottom    .= '<td class="slot">' . Form_Pdf::html( null === $assignment ? '' : self::date( $assignment['dateAssigned'] ) ) . '</td>'
					. '<td class="' . trim( $end ) . '">' . Form_Pdf::html( null === $assignment ? '' : self::date( $assignment['dateCompleted'] ) ) . '</td>';
			}
			$body .= $top . '</tr>' . $bottom . '</tr>';
		}
		return '<div class="page"><h1>TERRITORY ASSIGNMENT RECORD</h1>'
			. '<p class="sy">Service Year: <span>' . $service_year . '</span></p>'
			. '<table>' . $head . '<tbody>' . $body . '</tbody></table>'
			. '<p class="note">*The date each territory was last completed before this service year began.</p></div>';
	}

	/**
	 * Label an assignee for a narrow S-13 cell.
	 *
	 * @param array<string,mixed>|null $assignment Assignment.
	 */
	private static function assignee( ?array $assignment ): string {
		if ( null === $assignment ) {
			return '';
		}
		$name = (string) ( $assignment['assignedTo'] ?? '' );
		if ( 'circuit_overseer' === $assignment['assigneeType'] ) {
			$name = '' === $name ? 'Circuit overseer' : $name . ' (CO)';
		}
		return ( true === $assignment['campaign'] ? '[Campaign] ' : '' ) . ( '' === $name ? 'Unnamed' : $name );
	}

	/**
	 * Format a stored date compactly for a narrow cell.
	 *
	 * @param mixed $value Stored YYYY-MM-DD date.
	 */
	private static function date( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d' ) === $value ? $date->format( 'j M y' ) : '';
	}
}
