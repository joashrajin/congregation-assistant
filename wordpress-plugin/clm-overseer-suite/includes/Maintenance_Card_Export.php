<?php
/**
 * PDF of one maintenance task card, and of the yearly maintenance plan.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

defined( 'ABSPATH' ) || exit;

/**
 * A plain layout of the plugin's own, like its other lists. It does not copy any
 * official form or card; what is on a card comes from the congregation itself.
 */
final class Maintenance_Card_Export {
	/**
	 * Build the PDF of one task card as it was given out and filled in.
	 *
	 * @param array<string,mixed> $assignment Shaped assignment from Maintenance::shape_assignment().
	 * @return array{mime:string,filename:string,bytes:string}
	 */
	public static function build_assignment_pdf( array $assignment ): array {
		$code  = is_string( $assignment['cardCode'] ?? null ) ? $assignment['cardCode'] : '';
		$title = is_string( $assignment['cardTitle'] ?? null ) ? $assignment['cardTitle'] : 'Task card';
		$bytes = Form_Pdf::render( self::assignment_html( $assignment ), 'portrait' );
		return array(
			'mime'     => 'application/pdf',
			'filename' => self::assignment_file_name( $code, $title, (string) ( $assignment['id'] ?? 'card' ) ),
			'bytes'    => $bytes,
		);
	}

	/**
	 * Build the PDF of the yearly maintenance plan.
	 *
	 * @param array<string,mixed> $schedule Schedule array from Maintenance::yearly_schedule().
	 * @return array{mime:string,filename:string,bytes:string}
	 */
	public static function build_yearly_schedule_pdf( array $schedule ): array {
		$year  = (int) ( $schedule['year'] ?? gmdate( 'Y' ) );
		$bytes = Form_Pdf::render( self::yearly_schedule_html( $schedule ), 'landscape' );
		return array(
			'mime'     => 'application/pdf',
			'filename' => 'clm-maintenance-schedule-' . $year . '.pdf',
			'bytes'    => $bytes,
		);
	}

	/**
	 * Safe download file name for one task card PDF.
	 *
	 * @param string $code  Task card code.
	 * @param string $title Task card title.
	 * @param string $id    Assignment ID.
	 */
	public static function assignment_file_name( string $code, string $title, string $id ): string {
		$raw   = '' !== trim( $code ) ? $code . '-' . $title : $title;
		$slug  = strtolower( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', $raw ) );
		$slug  = trim( substr( $slug, 0, 60 ), '-' );
		$short = strtolower( substr( (string) preg_replace( '/[^a-zA-Z0-9]/', '', $id ), 0, 8 ) );
		return 'clm-task-card-' . ( '' !== $slug ? $slug : 'card' ) . ( '' !== $short ? '-' . $short : '' ) . '.pdf';
	}

	/**
	 * Format duration in minutes into readable hours/minutes.
	 *
	 * @param int|null $minutes Duration in minutes.
	 */
	public static function format_duration( ?int $minutes ): string {
		if ( null === $minutes || $minutes <= 0 ) {
			return '';
		}
		$hours = intdiv( $minutes, 60 );
		$rem   = $minutes % 60;
		if ( $hours > 0 && $rem > 0 ) {
			return sprintf( '%dh %dm', $hours, $rem );
		}
		if ( $hours > 0 ) {
			return sprintf( '%d hr%s', $hours, 1 === $hours ? '' : 's' );
		}
		return sprintf( '%d min', $rem );
	}

	/**
	 * How often a card comes round, in words.
	 *
	 * @param int $months Frequency in months.
	 */
	public static function frequency_label( int $months ): string {
		return match ( $months ) {
			1       => 'Every month',
			12      => 'Every year',
			default => 'Every ' . $months . ' months',
		};
	}

	/**
	 * Render one task card as HTML.
	 *
	 * @param array<string,mixed> $assignment Shaped assignment record.
	 */
	public static function assignment_html( array $assignment ): string {
		$title     = (string) ( $assignment['cardTitle'] ?? 'Task card' );
		$code      = trim( (string) ( $assignment['cardCode'] ?? '' ) );
		$cong_id   = (int) ( $assignment['congregationId'] ?? 0 );
		$cong_name = trim( (string) ( $assignment['congregationName'] ?? '' ) );
		$helpers   = array();
		foreach ( $cong_id < 1 && is_array( $assignment['helpers'] ?? null ) ? $assignment['helpers'] : array() as $helper ) {
			$name = is_array( $helper ) ? trim( (string) ( $helper['displayName'] ?? '' ) ) : '';
			if ( '' !== $name ) {
				$helpers[] = $name;
			}
		}
		$status = match ( (string) ( $assignment['status'] ?? 'assigned' ) ) {
			'in_progress' => 'In progress',
			'completed'   => 'Done, not recorded in the portal yet',
			'recorded'    => 'Done and recorded in the portal',
			'cancelled'   => 'Cancelled',
			default       => 'Given out',
		};
		$people = (int) ( $assignment['volunteerCount'] ?? 0 );
		$facts  = array(
			'State'           => $status,
			'Responsible'     => $cong_id > 0
				? ( '' !== $cong_name ? $cong_name : 'Other congregation' ) . ' (other congregation)'
				: (string) ( $assignment['mainAssigneeName'] ?? '' ),
			'Helpers'         => implode( ', ', $helpers ),
			'How often'       => self::frequency_label( (int) ( $assignment['frequencyMonths'] ?? 12 ) ),
			'Given out on'    => self::date_words( (string) ( $assignment['createdAt'] ?? '' ) ),
			'Finish by'       => self::date_words( (string) ( $assignment['dueDate'] ?? '' ) ),
			'Done on'         => self::date_words( (string) ( $assignment['completedDate'] ?? '' ) ),
			'Time it took'    => self::format_duration( isset( $assignment['durationMinutes'] ) ? (int) $assignment['durationMinutes'] : null ),
			'People who came' => $people > 0 ? (string) $people : '',
		);
		$rows   = '';
		foreach ( $facts as $label => $value ) {
			if ( '' !== $value ) {
				$rows .= '<tr><th>' . Form_Pdf::html( $label ) . '</th><td>' . Form_Pdf::html( $value ) . '</td></tr>';
			}
		}

		$body = '<h1>' . Form_Pdf::html( $title ) . '</h1>'
			. '<p class="sub">Maintenance task card' . ( '' !== $code ? ' · ' . Form_Pdf::html( $code ) : '' ) . '</p>'
			. ( ! empty( $assignment['isHighRisk'] ) ? '<p class="risk">High risk: take extra care with this task.</p>' : '' )
			. '<table class="facts">' . $rows . '</table>';

		$note = trim( (string) ( $assignment['instructionsNote'] ?? '' ) );
		if ( '' !== $note ) {
			$body .= '<h2>Note for the team</h2><p>' . nl2br( Form_Pdf::html( $note ) ) . '</p>';
		}
		$reminders = self::text_list( $assignment['reminders'] ?? null );
		if ( array() !== $reminders ) {
			$body .= '<h2>Before you start</h2><ul><li>' . implode( '</li><li>', array_map( array( Form_Pdf::class, 'html' ), $reminders ) ) . '</li></ul>';
		}

		$raw_state = $assignment['checklistState'] ?? array();
		$state     = is_object( $raw_state ) ? get_object_vars( $raw_state ) : ( is_array( $raw_state ) ? $raw_state : array() );
		$checklist = '';
		foreach ( is_array( $assignment['checklist'] ?? null ) ? $assignment['checklist'] : array() as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			$checklist .= '<h3>' . Form_Pdf::html( trim( (string) ( $section['heading'] ?? '' ) ) ) . '</h3>';
			$items      = '';
			foreach ( is_array( $section['items'] ?? null ) ? $section['items'] : array() as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$entry = $state[ (string) ( $item['id'] ?? '' ) ] ?? null;
				$mark  = match ( is_array( $entry ) ? (string) ( $entry['status'] ?? '' ) : '' ) {
					'done'  => '&#10003; Done',
					'na'    => 'N/A',
					default => '&#9744;',
				};
				$items .= '<tr><td class="mark">' . $mark . '</td><td>' . Form_Pdf::html( (string) ( $item['text'] ?? '' ) ) . '</td></tr>';
			}
			if ( '' !== $items ) {
				$checklist .= '<table class="items">' . $items . '</table>';
			}
			foreach ( self::text_list( $section['notes'] ?? null ) as $line ) {
				$checklist .= '<p class="sub">' . Form_Pdf::html( $line ) . '</p>';
			}
		}
		if ( '' !== $checklist ) {
			$body .= '<h2>Checklist</h2>' . $checklist;
		}

		$repairs = trim( (string) ( $assignment['repairNotes'] ?? '' ) );
		if ( '' !== $repairs ) {
			$body .= '<h2>Still to repair, and other notes</h2><p>' . nl2br( Form_Pdf::html( $repairs ) ) . '</p>';
		}

		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:16mm}'
			. 'body{font-family:"DejaVu Sans",sans-serif;font-size:9.5pt;color:#111827;margin:0;line-height:1.4}'
			. 'h1{font-size:16pt;margin:0}'
			. 'h2{font-size:11pt;margin:6mm 0 1.5mm}'
			. 'h3{font-size:9.5pt;margin:3mm 0 1mm}'
			. 'p{margin:0}'
			. 'ul{margin:0;padding-left:5mm}'
			. '.sub{color:#4b5563;font-size:8.5pt;margin:1mm 0 0}'
			. '.risk{font-weight:bold;margin:2mm 0 0}'
			. 'table{width:100%;border-collapse:collapse}'
			. '.facts{margin-top:4mm}'
			. 'th,td{border-bottom:.5pt solid #d1d5db;padding:1.3mm 1mm;text-align:left;vertical-align:top}'
			. '.facts th{width:32mm;font-weight:normal;color:#4b5563}'
			. '.items tr{page-break-inside:avoid}'
			. '.mark{width:18mm}'
			. '</style></head><body>' . $body . '</body></html>';
	}

	/**
	 * Render the yearly maintenance plan as HTML.
	 *
	 * @param array<string,mixed> $schedule Yearly plan payload.
	 */
	public static function yearly_schedule_html( array $schedule ): string {
		$year         = (int) ( $schedule['year'] ?? gmdate( 'Y' ) );
		$congregation = trim( (string) ( $schedule['congregation'] ?? '' ) );
		$head         = '';
		foreach ( array( 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ) as $month_label ) {
			$head .= '<th class="month">' . $month_label . '</th>';
		}

		$tables = '';
		foreach ( is_array( $schedule['categories'] ?? null ) ? $schedule['categories'] : array() as $group ) {
			$cards = is_array( $group ) && is_array( $group['cards'] ?? null ) ? $group['cards'] : array();
			$rows  = '';
			foreach ( $cards as $card ) {
				if ( is_array( $card ) ) {
					$rows .= self::plan_row( $card );
				}
			}
			if ( '' !== $rows ) {
				$tables .= '<h2>' . Form_Pdf::html( (string) ( $group['label'] ?? 'General' ) ) . '</h2>'
					. '<table><thead><tr><th class="card">Task card</th><th class="who">Who</th><th class="often">How often</th>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table>';
			}
		}
		if ( '' === $tables ) {
			$tables = '<p>There are no task cards in the plan yet.</p>';
		}

		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>'
			. '@page{margin:12mm}'
			. 'body{font-family:"DejaVu Sans",sans-serif;font-size:8pt;color:#111827;margin:0}'
			. 'h1{font-size:15pt;margin:0}'
			. 'h2{font-size:10pt;margin:4mm 0 1mm}'
			. '.sub{color:#4b5563;margin:1mm 0 0}'
			. 'table{width:100%;border-collapse:collapse;table-layout:fixed}'
			. 'th,td{border-bottom:.5pt solid #d1d5db;padding:1.2mm 1mm;text-align:left;vertical-align:top;overflow-wrap:break-word}'
			. 'th{color:#4b5563;font-weight:normal}'
			. 'tr{page-break-inside:avoid}'
			. '.who{width:17%}.often{width:12%}.month{width:3.6%;text-align:center}'
			. '</style></head><body>'
			. '<h1>Yearly maintenance plan ' . Form_Pdf::html( (string) $year ) . '</h1>'
			. ( '' !== $congregation ? '<p class="sub">' . Form_Pdf::html( $congregation ) . '</p>' : '' )
			. '<p class="sub">&#9744; planned &nbsp; &bull; given out &nbsp; &#10003; done &nbsp; &ndash; skipped</p>'
			. $tables
			. '</body></html>';
	}

	/**
	 * One task card in the yearly plan.
	 *
	 * @param array<string,mixed> $card Card of a yearly plan group.
	 */
	private static function plan_row( array $card ): string {
		$planned = is_array( $card['scheduledMonths'] ?? null ) ? array_map( 'intval', $card['scheduledMonths'] ) : array();
		$skipped = is_array( $card['skippedMonths'] ?? null ) ? array_map( 'intval', $card['skippedMonths'] ) : array();
		$raw     = $card['monthStates'] ?? array();
		$states  = is_object( $raw ) ? get_object_vars( $raw ) : ( is_array( $raw ) ? $raw : array() );
		$who     = trim( (string) ( $card['currentAssigneeName'] ?? '' ) );
		if ( '' !== $who && (int) ( $card['congregationId'] ?? 0 ) > 0 ) {
			$who .= ' (other congregation)';
		}
		$code = trim( (string) ( $card['code'] ?? '' ) );
		$row  = '<tr><td class="card">' . Form_Pdf::html( ( '' !== $code ? $code . ' ' : '' ) . (string) ( $card['title'] ?? '' ) . ( ! empty( $card['isHighRisk'] ) ? ' (high risk)' : '' ) ) . '</td>'
			. '<td>' . Form_Pdf::html( $who ) . '</td>'
			. '<td>' . Form_Pdf::html( self::frequency_label( (int) ( $card['frequencyMonths'] ?? 12 ) ) ) . '</td>';
		for ( $month = 1; $month <= 12; $month++ ) {
			$row .= '<td class="month">' . match ( (string) ( $states[ $month ] ?? '' ) ) {
				'completed', 'recorded'   => '&#10003;',
				'assigned', 'in_progress' => '&bull;',
				default                   => in_array( $month, $skipped, true ) ? '&ndash;' : ( in_array( $month, $planned, true ) ? '&#9744;' : '' ),
			} . '</td>';
		}
		return $row . '</tr>';
	}

	/**
	 * A stored date in words, such as "31 December 2026".
	 *
	 * @param string $date Y-m-d, or a date and time.
	 */
	private static function date_words( string $date ): string {
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $date, 0, 10 ) );
		return false === $day ? '' : $day->format( 'j F Y' );
	}

	/**
	 * The lines of a list that have text.
	 *
	 * @param mixed $raw List of strings.
	 * @return list<string>
	 */
	private static function text_list( mixed $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $line ) {
			$text = is_scalar( $line ) ? trim( (string) $line ) : '';
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}
		return $out;
	}
}
