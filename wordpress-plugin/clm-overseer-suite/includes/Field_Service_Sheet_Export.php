<?php
/**
 * Group field-service report sheets (one page per service group) as PDF.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Groups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Print a month of saved field-service reports the way a group overseer hands
 * them to the secretary: a bordered sheet per group, with a total and the
 * group's average number of Bible studies.
 *
 * The rows come from Field_Service::list(), so the capability, group scope,
 * browser-session (or signed-device) rule, decrypted remarks, and mandatory
 * audit event are exactly those of the Field service screen. This class adds
 * only the layout, the elder/ministerial-servant markers, and the group labels.
 * For a group overseer's publisher device (Field_Service::as_device_leader())
 * "every authorized group" is exactly the groups he leads.
 */
final class Field_Service_Sheet_Export {
	/**
	 * Publishers in one PDF. Refused before any report is decrypted or audited.
	 */
	public const MAX_ROWS = 1200;

	/** Groups in one PDF. Refused before any report is read. */
	public const MAX_SHEETS = 40;

	/**
	 * Printed pages in one PDF. dompdf needs about 2 MB for each page (measured for the
	 * S-21: 100 cards peak at roughly 230 MB), so a document much past this could
	 * exhaust a 256 MB PHP limit with an uncatchable fatal error. Rows and groups alone
	 * do not bound it (every group starts a new page), so the page count is estimated
	 * from the rows before anything is drawn, and a larger selection is refused with a
	 * request to choose one group.
	 */
	public const MAX_PAGES = 60;

	/** Rows that fit on one page with the totals, counted low so the page estimate errs high. */
	public const ROWS_PER_PAGE = 22;

	/** Longest rendered name or remark before it is shortened, in characters. */
	private const MAX_NAME_CHARS   = 80;
	private const MAX_REMARK_CHARS = 300;

	/** Longest group part of the file name, in characters. */
	private const MAX_SLUG_CHARS = 40;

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
	 * Build the PDF for one group, or for every group the caller may report on.
	 *
	 * @param int      $month    Calendar month.
	 * @param int      $year     Calendar year.
	 * @param int|null $group_id One group, or null for every authorized group.
	 * @param bool     $mobile   Whether the caller is a signed-device request.
	 * @return array{mime:string,filename:string,bytes:string,count:int}
	 * @throws Domain_Error When the caller may not read the group or there is nothing safe to print.
	 */
	public static function build( int $month, int $year, ?int $group_id = null, bool $mobile = false ): array {
		if ( $month < 1 || $month > 12 || $year < 2000 || $year > 2200 ) {
			throw new Domain_Error( 'Choose a valid month and year.', 400, 'invalid_period' );
		}
		if ( null === $group_id && count( Field_Service::scope_groups() ) > self::MAX_SHEETS ) {
			throw new Domain_Error( 'There are too many groups for one PDF. Choose a single group.', 413, 'too_many_groups' );
		}
		// Field_Service::list() is the authority: it requires the field-service
		// capability in every group it returns, rejects an unauthorized group, and
		// writes the audit event for this disclosure. It also refuses more than
		// MAX_ROWS rows before decrypting or auditing anything, and returns the
		// elder and ministerial-servant markers in the same query.
		try {
			$reports = Field_Service::list( $month, $year, $group_id, $mobile, self::MAX_ROWS, true, false );
		} catch ( Domain_Error $error ) {
			if ( 'too_many_field_service_rows' === $error->error_code() ) {
				throw new Domain_Error( 'There are too many publishers for one PDF. Choose a single group.', 413, 'too_many_field_service_rows' );
			}
			throw $error;
		}
		$group_ids       = array();
		$reported_groups = array();
		foreach ( $reports as $report ) {
			$group_ids[ (int) $report['groupId'] ]       = true;
			$reported_groups[ (int) $report['groupId'] ] = true;
		}
		if ( null !== $group_id ) {
			$group_ids[ $group_id ] = true;
		} else {
			// Every authorized group gets a page, including one with no publishers.
			foreach ( Field_Service::scope_groups() as $id ) {
				$group_ids[ $id ] = true;
			}
		}
		$labels = array();
		foreach ( Groups::active_labels( array_keys( $group_ids ), true ) as $group ) {
			$labels[ $group['id'] ] = $group['label'];
		}
		if ( null !== $group_id && ! isset( $labels[ $group_id ] ) ) {
			throw new Domain_Error( 'The selected group is not active.', 404, 'group_not_found' );
		}
		// A saved report in a group that has since been retired still prints, last.
		foreach ( array_keys( $group_ids ) as $id ) {
			if ( ! isset( $labels[ (int) $id ] ) && isset( $reported_groups[ (int) $id ] ) ) {
				$labels[ (int) $id ] = 'Group ' . (int) $id;
			}
		}
		if ( array() === $labels ) {
			throw new Domain_Error( 'There are no groups to export.', 404, 'no_groups' );
		}
		if ( count( $labels ) > self::MAX_SHEETS ) {
			throw new Domain_Error( 'There are too many groups for one PDF. Choose a single group.', 413, 'too_many_groups' );
		}
		$sheets = self::sheets( $reports, $labels, $month, $year );
		if ( self::estimated_pages( $sheets ) > self::MAX_PAGES ) {
			throw new Domain_Error( 'This report is too long for one PDF. Choose a single group.', 413, 'too_many_pages' );
		}

		$single = null !== $group_id;
		return array(
			'mime'     => 'application/pdf',
			'filename' => sprintf( 'clm-field-service-%04d-%02d-%s.pdf', $year, $month, $single ? self::file_slug( $labels[ $group_id ], $group_id ) : 'all-groups' ),
			'bytes'    => Form_Pdf::render( self::html( $sheets ) ),
			'count'    => count( $reports ),
		);
	}

	/**
	 * Group rows into one sheet per group, in the configured group order.
	 *
	 * @param list<array<string,mixed>> $reports Field_Service::list() projections.
	 * @param array<int,string>         $labels  Group label by ID, in display order.
	 * @param int                       $month   Calendar month.
	 * @param int                       $year    Calendar year.
	 * @return list<array<string,mixed>> Sheet models for html().
	 */
	public static function sheets( array $reports, array $labels, int $month, int $year ): array {
		$by_group = array();
		foreach ( $reports as $report ) {
			$by_group[ (int) $report['groupId'] ][] = $report;
		}
		$sheets = array();
		foreach ( $labels as $id => $label ) {
			$rows = array();
			foreach ( $by_group[ $id ] ?? array() as $report ) {
				$rows[] = self::row( $report );
			}
			$sheets[] = self::sheet( $label, $month, $year, $rows );
		}
		return $sheets;
	}

	/**
	 * Shape one publisher's printed row.
	 *
	 * @param array<string,mixed> $report Field_Service::list() projection, read with appointments.
	 * @return array<string,mixed>
	 */
	public static function row( array $report ): array {
		$participant = is_array( $report['participant'] ?? null ) ? $report['participant'] : array();
		$name        = self::name( (string) ( $participant['lastName'] ?? '' ), (string) ( $participant['firstName'] ?? '' ), true === ( $report['isElder'] ?? false ), true === ( $report['isMinisterialServant'] ?? false ) );
		$status      = $report['pioneerStatus'] ?? null;
		// The same rule as the Field service forms: Hours belong to pioneers and to
		// a publisher auxiliary pioneering that month, and a report that already
		// holds hours keeps showing them.
		$pioneer = ( is_string( $status ) && 'none' !== $status ) || true === ( $report['pioneerAux'] ?? false );
		$hours   = null === ( $report['hours'] ?? null ) ? null : (float) $report['hours'];
		$remarks = is_string( $report['remarks'] ?? null ) ? trim( (string) $report['remarks'] ) : '';
		return array(
			'name'     => $name,
			'reported' => ! empty( $report['id'] ),
			'ministry' => true === ( $report['ministry'] ?? false ),
			'studies'  => max( 0, (int) ( $report['bibleStudies'] ?? 0 ) ),
			'pioneer'  => $pioneer,
			'hours'    => $pioneer || ( null !== $hours && $hours > 0 ) ? $hours : null,
			// Never part of the hours; printed before the remarks, which alone are shortened.
			'credit'   => (float) ( $report['creditHours'] ?? 0 ),
			'remarks'  => self::shorten( $remarks, self::MAX_REMARK_CHARS ),
		);
	}

	/**
	 * Build one group's sheet model and its totals from printed rows.
	 *
	 * @param string                    $label Group label.
	 * @param int                       $month Calendar month.
	 * @param int                       $year  Calendar year.
	 * @param list<array<string,mixed>> $rows  Rows from row(), in print order.
	 * @return array<string,mixed>
	 */
	public static function sheet( string $label, int $month, int $year, array $rows ): array {
		$ministry = 0;
		$studies  = 0;
		$hours    = 0.0;
		$credit   = 0.0;
		$pioneers = 0;
		$missing  = 0;
		foreach ( $rows as $row ) {
			$ministry += $row['ministry'] ? 1 : 0;
			$studies  += (int) $row['studies'];
			$hours    += null === $row['hours'] ? 0.0 : (float) $row['hours'];
			$credit   += (float) ( $row['credit'] ?? 0 );
			$pioneers += $row['pioneer'] ? 1 : 0;
			$missing  += $row['reported'] ? 0 : 1;
		}
		return array(
			'title'    => mb_strtoupper( trim( $label ), 'UTF-8' ),
			'period'   => self::MONTH_NAMES[ $month ] . ' ' . $year,
			'rows'     => array_values( $rows ),
			'missing'  => $missing,
			'ministry' => $ministry,
			'studies'  => $studies,
			'hours'    => $hours,
			'credit'   => $credit,
			'pioneers' => $pioneers,
			// Bible studies per publisher on the sheet, one decimal; 0.0 when empty.
			'average'  => array() === $rows ? '0.0' : number_format( $studies / count( $rows ), 1, '.', '' ),
		);
	}

	/**
	 * Estimate how many pages the sheets print: one page per group, and another for each
	 * further ROWS_PER_PAGE rows, so a group that fills its page runs onto the next.
	 *
	 * @param list<array<string,mixed>> $sheets Sheet models from sheet().
	 */
	public static function estimated_pages( array $sheets ): int {
		$pages = 0;
		foreach ( $sheets as $sheet ) {
			$pages += max( 1, (int) ceil( count( $sheet['rows'] ) / self::ROWS_PER_PAGE ) );
		}
		return $pages;
	}

	/**
	 * The file-name part for one group: its label, so "Group 3" is sent as group-3 whatever its id is.
	 *
	 * Only lowercase letters, digits and single hyphens survive, so the name is safe in a
	 * Content-Disposition header and on any phone. A label with nothing usable (for example one
	 * written entirely in another script) falls back to the group id.
	 *
	 * @param string $label    The group label printed above the sheet.
	 * @param int    $group_id The group id, used only when the label gives nothing usable.
	 */
	public static function file_slug( string $label, int $group_id ): string {
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $label ) ), '-' );
		if ( strlen( $slug ) > self::MAX_SLUG_CHARS ) {
			$slug = rtrim( substr( $slug, 0, self::MAX_SLUG_CHARS ), '-' );
		}
		return '' === $slug ? 'group-' . $group_id : $slug;
	}

	/**
	 * Print a publisher as SURNAME FIRSTNAME, with (E) for an elder and (MS) for a ministerial servant.
	 *
	 * @param string $last  Surname.
	 * @param string $first First name.
	 * @param bool   $elder Whether the publisher is an elder.
	 * @param bool   $ms    Whether the publisher is a ministerial servant.
	 */
	public static function name( string $last, string $first, bool $elder, bool $ms ): string {
		$name = mb_strtoupper( trim( preg_replace( '/\s+/u', ' ', trim( $last . ' ' . $first ) ) ?? '' ), 'UTF-8' );
		if ( '' === $name ) {
			$name = 'UNNAMED PUBLISHER';
		}
		$name = self::shorten( $name, self::MAX_NAME_CHARS );
		if ( $elder ) {
			return $name . ' (E)';
		}
		return $ms ? $name . ' (MS)' : $name;
	}

	/**
	 * Build the complete multi-page HTML document: one page (or more, for a long group) per sheet.
	 *
	 * @param list<array<string,mixed>> $sheets Sheet models from sheet().
	 */
	public static function html( array $sheets ): string {
		$pages = array();
		foreach ( $sheets as $sheet ) {
			$pages[] = self::page( $sheet );
		}
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:12mm 12mm 12mm}body{font-family:"DejaVu Sans",sans-serif;font-size:10pt;color:#000;margin:0}'
			. '.page{page-break-after:always}.page:last-child{page-break-after:auto}'
			. 'h1{font-size:15pt;font-weight:bold;text-align:center;margin:0;padding:0}'
			. 'h1.long{font-size:11pt}h2{font-size:12pt;font-weight:bold;text-align:center;margin:1mm 0 3mm;padding:0}'
			. '.grid{width:100%;border-collapse:collapse;table-layout:fixed;border:1.6pt solid #000}'
			. '.grid th,.grid td{border:.8pt solid #000;padding:1.4mm 1.5mm;vertical-align:middle}'
			. '.grid th{font-weight:bold;text-align:center;font-size:9pt;line-height:1.2;padding:2mm 1mm}'
			. '.grid thead tr{page-break-inside:avoid}.grid tr{page-break-inside:avoid}'
			. '.grid td{height:6.4mm;font-size:9.5pt}.grid td.n{text-align:right}.grid td.c{text-align:center}'
			. '.grid td.name{font-size:9.5pt;overflow-wrap:break-word}.grid td.name.long{font-size:8pt}'
			. '.grid td.remarks{font-size:8.5pt;overflow-wrap:break-word}'
			. '.grid tr.total td{font-weight:bold;border-top:1.6pt solid #000}.grid tr.total td.label,.grid tr.avg td.label{font-weight:bold;text-decoration:underline}'
			. '.grid tr.avg td{font-weight:bold}.grid tr.total td.blank,.grid tr.avg td.blank{border-left:none;border-bottom:none}'
			. '.grid tr.spacer td{height:6.4mm}.grid td.empty{text-align:center;font-style:italic}'
			. '.legend{margin:5mm 0 0 0;font-size:10pt;line-height:1.55}.note{margin:3mm 0 0 0;font-size:8.5pt}'
			. '</style></head><body>' . implode( '', $pages ) . '</body></html>';
	}

	/**
	 * Render one group's page.
	 *
	 * @param array<string,mixed> $sheet Sheet model.
	 */
	private static function page( array $sheet ): string {
		$title = (string) $sheet['title'];
		$rows  = '';
		$n     = 0;
		foreach ( $sheet['rows'] as $row ) {
			++$n;
			$rows .= '<tr><td class="n">' . $n . '</td>'
				. '<td class="name' . ( mb_strlen( (string) $row['name'], 'UTF-8' ) > 34 ? ' long' : '' ) . '">' . Form_Pdf::html( (string) $row['name'] ) . '</td>'
				. '<td class="c">' . ( $row['ministry'] ? '1' : '0' ) . '</td>'
				. '<td class="c">' . (int) $row['studies'] . '</td>'
				. '<td class="c">' . Form_Pdf::html( Form_Pdf::number( $row['hours'] ) ) . '</td>'
				. '<td class="c">' . ( $row['pioneer'] ? '1' : '' ) . '</td>'
				. '<td class="remarks">' . Form_Pdf::html( Form_Pdf::remarks_with_credit( (float) ( $row['credit'] ?? 0 ), (string) $row['remarks'] ) ) . '</td></tr>';
		}
		if ( '' === $rows ) {
			$rows = '<tr><td class="n"></td><td class="empty" colspan="6">No publishers in this group</td></tr>';
		}
		$credit  = Form_Pdf::remarks_with_credit( (float) ( $sheet['credit'] ?? 0 ), '' );
		$printed = count( $sheet['rows'] );
		$missing = (int) $sheet['missing'];
		$note    = '';
		if ( $printed > 0 && $missing === $printed ) {
			$note = '<p class="note">No reports have been saved for this month yet; every publisher is counted as 0.</p>';
		} elseif ( $missing > 0 ) {
			$note = '<p class="note">' . $missing . ( 1 === $missing ? ' publisher has' : ' publishers have' ) . ' no saved report for this month and ' . ( 1 === $missing ? 'is' : 'are' ) . ' counted as 0.</p>';
		}
		return '<div class="page">'
			. '<h1' . ( mb_strlen( $title, 'UTF-8' ) > 40 ? ' class="long"' : '' ) . '>' . Form_Pdf::html( $title ) . '</h1>'
			. '<h2>' . Form_Pdf::html( (string) $sheet['period'] ) . '</h2>'
			. '<table class="grid"><thead><tr>'
			. '<th style="width:6%">No.</th><th style="width:31%">NAMES OF PUBLISHER</th>'
			. '<th style="width:13%">MINISTRY<br>Yes=1/No=0</th><th style="width:10%">NUMBER<br>BS</th>'
			. '<th style="width:10%">HOURS<br>P &amp; AP</th><th style="width:12%">P /AP<br>Yes=1/No=0</th>'
			. '<th style="width:18%">REMARKS</th></tr></thead><tbody>' . $rows
			. '<tr class="total"><td class="blank"></td><td class="label">GROUP TOTAL:</td>'
			. '<td class="c">' . (int) $sheet['ministry'] . '</td><td class="c">' . (int) $sheet['studies'] . '</td>'
			. '<td class="c">' . Form_Pdf::html( Form_Pdf::number( (float) $sheet['hours'] ) ) . '</td><td class="c">' . (int) $sheet['pioneers'] . '</td><td' . ( '' === $credit ? '>' : ' class="remarks">' . Form_Pdf::html( $credit ) ) . '</td></tr>'
			. '<tr class="avg"><td class="blank"></td><td class="label">GROUP AVERAGE:</td>'
			. '<td></td><td class="c">' . Form_Pdf::html( (string) $sheet['average'] ) . '</td><td></td><td></td><td></td></tr>'
			. '</tbody></table>'
			. '<div class="legend">BS: Bible Studies<br>AP: Auxiliary Pioneers<br>P: Pioneer</div>'
			. $note
			. '</div>';
	}

	/**
	 * Shorten text to a character limit with an ellipsis, so one very long value cannot break the grid.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Longest allowed length in characters.
	 */
	private static function shorten( string $text, int $limit ): string {
		return mb_strlen( $text, 'UTF-8' ) > $limit ? rtrim( mb_substr( $text, 0, $limit - 1, 'UTF-8' ) ) . '…' : $text;
	}
}
