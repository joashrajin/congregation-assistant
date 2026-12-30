<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Form_Pdf;
use CLM\OverseerSuite\Public_Talk_Schedule_Export as TalkSchedule;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

/**
 * The public talk schedule PDF: one to three whole months from the month
 * chosen, one row per weekend meeting, and nothing but the schedule on the page.
 */
final class PublicTalkExportTest extends TestCase {
	public function test_the_export_is_a_pdf_for_whoever_manages_public_talks_from_a_chosen_month(): void {
		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertSame(
			array(
				'dataset'    => 'public-talks',
				'format'     => 'pdf',
				'capability' => 'clm_manage_public_talks',
				'period'     => true,
			),
			$types['public-talks-pdf']
		);
		self::assertSame( array( 1, 2, 3 ), TalkSchedule::MONTH_COUNTS );
	}

	public function test_the_schedule_covers_whole_months_from_the_one_chosen(): void {
		self::assertSame( array( 'from' => '2026-12-01', 'to' => '2026-12-31' ), TalkSchedule::range( 12, 2026, 1 ) );
		self::assertSame( array( 'from' => '2026-12-01', 'to' => '2027-02-28' ), TalkSchedule::range( 12, 2026, 3 ) );
		self::assertSame( array( 'from' => '2028-02-01', 'to' => '2028-02-29' ), TalkSchedule::range( 2, 2028, 1 ) );
		self::assertSame( 'December 2026', TalkSchedule::period_label( 12, 2026, 1 ) );
		self::assertSame( 'November 2026 – December 2026', TalkSchedule::period_label( 11, 2026, 2 ) );
		self::assertSame( 'December 2026 – February 2027', TalkSchedule::period_label( 12, 2026, 3 ) );
		self::assertSame( 'clm-public-talks-2026-12.pdf', TalkSchedule::file_name( 12, 2026, 1 ) );
		self::assertSame( 'clm-public-talks-2026-12-to-2027-02.pdf', TalkSchedule::file_name( 12, 2026, 3 ) );
		foreach ( array( array( 13, 2026, 1 ), array( 0, 2026, 1 ), array( 12, 1999, 1 ), array( 12, 2026, 0 ), array( 12, 2026, 4 ), array( 12, 2026, 6 ) ) as [$month, $year, $months] ) {
			try {
				TalkSchedule::range( $month, $year, $months );
				self::fail( "{$month}/{$year} for {$months} months was accepted." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'invalid_period', $error->error_code() );
			}
		}
	}

	public function test_every_weekend_meeting_has_a_row_and_one_without_a_talk_stays_blank(): void {
		$rows = TalkSchedule::rows(
			'2026-12-01',
			'2026-12-31',
			'sunday',
			array(
				$this->talk( '2026-12-13', array( 'talkNumber' => null, 'title' => '  Hope   for the Dead ', 'speakerName' => 'Sam Local', 'chairmanName' => 'Carl Chair' ) ),
				$this->talk( '2026-12-06', array( 'isLocal' => false, 'speakerName' => 'Vic Visitor', 'speakerCongregation' => 'Hollybank', 'songNumber' => 45, 'chairmanName' => 'Dan Smith', 'watchtowerReaderName' => 'Rob Reader' ) ),
				$this->talk( '2026-12-20', array( 'status' => 'cancelled', 'chairmanName' => 'Carl Chair' ) ),
				// Outside the months asked for: left out.
				$this->talk( '2027-01-03' ),
			)
		);
		self::assertSame( array( '2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27' ), array_column( $rows, 'date' ) );
		self::assertSame( array( 'Sun 6 Dec', 'No. 23 · Who Rules the World?', 'Vic Visitor (Hollybank)', '45', 'Dan Smith', 'Rob Reader' ), $rows[0]['cells'] );
		// An unknown number leaves just the title; an empty role stays blank.
		self::assertSame( array( 'Sun 13 Dec', 'Hope for the Dead', 'Sam Local', '', 'Carl Chair', '' ), $rows[1]['cells'] );
		// A cancelled week says so and nothing else.
		self::assertSame( array( 'Sun 20 Dec', 'Cancelled', '', '', '', '' ), $rows[2]['cells'] );
		self::assertTrue( $rows[2]['cancelled'] );
		// A meeting with no talk yet shows the gap.
		self::assertSame( array( 'Sun 27 Dec', '', '', '', '', '' ), $rows[3]['cells'] );
		self::assertFalse( $rows[3]['cancelled'] );
		self::assertSame( array( 'December 2026' ), array_values( array_unique( array_column( $rows, 'month' ) ) ) );
	}

	public function test_a_talk_added_after_a_cancelled_one_replaces_it_and_a_talk_on_another_day_is_kept(): void {
		$rows = TalkSchedule::rows(
			'2026-12-01',
			'2026-12-31',
			'sunday',
			array(
				$this->talk( '2026-12-06', array( 'status' => 'cancelled', 'title' => 'Old talk' ) ),
				$this->talk( '2026-12-06', array( 'title' => 'New talk', 'talkNumber' => 5 ) ),
				$this->talk( '2026-12-09', array( 'title' => 'Special talk', 'talkNumber' => null, 'isLocal' => false, 'speakerName' => 'Guest', 'speakerCongregation' => '' ) ),
			)
		);
		self::assertSame( array( '2026-12-06', '2026-12-09', '2026-12-13', '2026-12-20', '2026-12-27' ), array_column( $rows, 'date' ) );
		self::assertSame( 'No. 5 · New talk', $rows[0]['cells'][1] );
		self::assertFalse( $rows[0]['cancelled'] );
		self::assertSame( array( 'Wed 9 Dec', 'Special talk', 'Guest (visiting)', '', '', '' ), $rows[1]['cells'] );
	}

	public function test_a_weekend_with_no_meeting_names_the_event_instead_of_a_blank_row(): void {
		$rows = TalkSchedule::rows(
			'2026-12-01',
			'2026-12-31',
			'sunday',
			array(
				$this->talk( '2026-12-13', array( 'status' => 'cancelled' ) ),
				// A talk still planned for a weekend the calendar cancels does not take place.
				$this->talk( '2026-12-20', array( 'title' => 'Kept talk', 'talkNumber' => 7 ) ),
			),
			array(
				'2026-12-06' => 'Circuit assembly',
				'2026-12-13' => 'Regional convention',
				'2026-12-20' => 'Circuit assembly',
			)
		);
		self::assertSame( array( '2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27' ), array_column( $rows, 'date' ) );
		self::assertSame( array( 'Sun 6 Dec', 'Circuit assembly', '', '', '', '' ), $rows[0]['cells'] );
		self::assertTrue( $rows[0]['cancelled'] );
		// The event says more than "Cancelled" for a talk cancelled because of it.
		self::assertSame( 'Regional convention', $rows[1]['cells'][1] );
		self::assertSame( array( 'Sun 20 Dec', 'Cancelled · Circuit assembly', '', '', '', '' ), $rows[2]['cells'] );
		self::assertTrue( $rows[2]['cancelled'] );
		self::assertSame( array( 'Sun 27 Dec', '', '', '', '', '' ), $rows[3]['cells'] );
		self::assertSame( array( '2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27' ), TalkSchedule::weekend_dates( '2026-12-01', '2026-12-31', 'Sunday' ) );
	}

	public function test_the_months_and_file_name_follow_the_validated_range(): void {
		self::assertSame( 'November 2026 – January 2027', TalkSchedule::period_label( 11, 2026, 3 ) );
		self::assertSame( 'clm-public-talks-2026-11-to-2027-01.pdf', TalkSchedule::file_name( 11, 2026, 3 ) );
		self::assertSame( 'clm-public-talks-2027-01.pdf', TalkSchedule::file_name( 1, 2027, 1 ) );
		foreach ( array( 'period_label', 'file_name' ) as $method ) {
			try {
				TalkSchedule::$method( 12, 2026, 4 );
				self::fail( "{$method} accepted four months." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'invalid_period', $error->error_code() );
			}
		}
	}

	public function test_a_congregation_meeting_on_saturday_lists_its_saturdays_across_months(): void {
		$rows = TalkSchedule::rows( '2026-12-01', '2027-01-31', 'saturday', array() );
		self::assertSame( 9, count( $rows ) );
		self::assertSame( 'Sat 5 Dec', $rows[0]['cells'][0] );
		self::assertSame( 'Sat 30 Jan', $rows[8]['cells'][0] );
		self::assertSame( array( 'December 2026', 'January 2027' ), array_values( array_unique( array_column( $rows, 'month' ) ) ) );
		// An unexpected stored day falls back to Sunday rather than failing.
		self::assertSame( 'Sun 6 Dec', TalkSchedule::rows( '2026-12-01', '2026-12-31', 'someday', array() )[0]['cells'][0] );
	}

	public function test_the_page_has_only_the_congregation_the_months_and_the_table(): void {
		$rows = TalkSchedule::rows(
			'2026-12-01',
			'2027-01-31',
			'sunday',
			array( $this->talk( '2026-12-06', array( 'title' => 'Who <b>Rules</b>?', 'chairmanName' => null ) ) )
		);
		$html = TalkSchedule::html( 'Riverside & Hill', 'December 2026 – January 2027', $rows );
		self::assertStringContainsString( '<p class="congregation">Riverside &amp; Hill</p>', $html );
		self::assertStringContainsString( '<h1>Public talks · December 2026 – January 2027</h1>', $html );
		self::assertStringContainsString( '<tr class="month"><td colspan="6">December 2026</td></tr>', $html );
		self::assertStringContainsString( '<tr class="month"><td colspan="6">January 2027</td></tr>', $html );
		self::assertStringContainsString( 'No. 23 · Who &lt;b&gt;Rules&lt;/b&gt;?', $html );
		foreach ( array( 'Date', 'Talk', 'Speaker', 'Song', 'Chairman', 'Watchtower reader' ) as $label ) {
			self::assertStringContainsString( '>' . $label . '</th>', $html );
		}
		// None of the old export's extra text.
		foreach ( array( 'UNASSIGNED', 'Generated', 'Private', 'To be announced', 'UTC' ) as $noise ) {
			self::assertStringNotContainsString( $noise, $html );
		}

		// One month needs no month rows, and no congregation name means no line for it.
		$one = TalkSchedule::html( ' ', 'December 2026', TalkSchedule::rows( '2026-12-01', '2026-12-31', 'sunday', array() ) );
		self::assertStringNotContainsString( 'class="month"', $one );
		self::assertStringNotContainsString( 'class="congregation"', $one );
	}

	public function test_the_schedule_renders_as_a_landscape_pdf_with_its_rows(): void {
		$rows  = TalkSchedule::rows(
			'2026-12-01',
			'2026-12-31',
			'sunday',
			array( $this->talk( '2026-12-06', array( 'isLocal' => false, 'speakerName' => 'Vic Visitor', 'speakerCongregation' => 'Hollybank', 'songNumber' => 45 ) ) )
		);
		$bytes = Form_Pdf::render( TalkSchedule::html( 'Riverside Congregation', 'December 2026', $rows ), 'landscape' );
		self::assertStringStartsWith( '%PDF-', $bytes );
		$pdf  = ( new Parser() )->parseContent( $bytes );
		$text = $pdf->getText();
		self::assertCount( 1, $pdf->getPages() );
		self::assertStringContainsString( 'Riverside Congregation', $text );
		self::assertStringContainsString( 'PUBLIC TALKS · DECEMBER 2026', $text );
		self::assertStringContainsString( 'Vic Visitor (Hollybank)', $text );
		self::assertStringContainsString( 'Sun 27 Dec', $text );
		$details = $pdf->getPages()[0]->getDetails();
		$box     = $details['MediaBox'] ?? array();
		self::assertGreaterThan( (float) ( $box[3] ?? 0 ), (float) ( $box[2] ?? 0 ), 'Landscape: wider than tall.' );
	}

	public function test_a_schedule_with_something_that_waits_to_be_published_says_draft_on_every_page(): void {
		$rows  = static fn( array $talks, array $weekends = array(), array $no_meeting = array() ): array => TalkSchedule::rows( '2026-12-01', '2027-02-28', 'sunday', $talks, $no_meeting, $weekends );
		$draft = static fn( array $rows ): bool => str_contains( TalkSchedule::html( 'Riverside', 'December 2026 – February 2027', $rows ), 'Draft, not published yet' );
		self::assertFalse( $draft( $rows( array( $this->talk( '2026-12-06', array( 'chairmanName' => 'Dan Smith' ) ) ) ) ) );
		foreach ( array( 'speaker', 'chairman', 'watchtowerReader' ) as $role ) {
			self::assertTrue( $draft( $rows( array( $this->talk( '2026-12-06', array( 'draftRoles' => array( $role ) ) ) ) ) ), $role );
		}
		// The host is not on the page, and neither is a talk that is cancelled or falls on a weekend without a meeting.
		self::assertFalse( $draft( $rows( array( $this->talk( '2026-12-06', array( 'draftRoles' => array( 'host' ) ) ) ) ) ) );
		self::assertFalse( $draft( $rows( array( $this->talk( '2026-12-06', array( 'status' => 'cancelled', 'draftRoles' => array( 'speaker' ) ) ) ) ) ) );
		self::assertFalse( $draft( $rows( array( $this->talk( '2026-12-06', array( 'draftRoles' => array( 'speaker' ) ) ) ), array(), array( '2026-12-06' => 'Circuit assembly' ) ) ) );

		$conductor = static fn( array $extra ): array => array( '2026-12-13' => array( 'date' => '2026-12-13', 'circuitVisit' => null, 'conductor' => array( 'participantId' => 'p-1', 'name' => 'Will Watch', 'needed' => false ) + $extra ) );
		self::assertFalse( $draft( $rows( array(), $conductor( array() ) ) ) );
		self::assertTrue( $draft( $rows( array(), $conductor( array( 'draft' => true ) ) ) ) );
		// Without the last argument the regular conductor would be printed in place of the one who waits.
		self::assertStringContainsString( "Weekend_Meetings::between( \$range['from'], \$range['to'], true, true )", (string) file_get_contents( dirname( __DIR__ ) . '/includes/Public_Talk_Schedule_Export.php' ) );

		$talks = array_map( fn( string $date ): array => $this->talk( $date, array( 'draftRoles' => array( 'speaker' ) ) ), TalkSchedule::weekend_dates( '2026-12-01', '2027-02-28', 'sunday' ) );
		$pages = ( new Parser() )->parseContent( Form_Pdf::render( TalkSchedule::html( 'Riverside', 'December 2026 – February 2027', $rows( $talks ) ), 'landscape' ) )->getPages();
		self::assertGreaterThan( 1, count( $pages ) );
		foreach ( $pages as $page ) {
			self::assertStringContainsString( 'Draft, not published yet', $page->getText() );
		}
	}

	public function test_the_month_count_is_accepted_only_for_this_export_and_bound_to_its_nonce(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Exports.php' );
		self::assertStringContainsString( '! is_int( $months ) || ! in_array( $months, Public_Talk_Schedule_Export::MONTH_COUNTS, true )', $source );
		self::assertStringContainsString( "'Choose 1, 2 or 3 months.'", $source );
		self::assertStringContainsString( "'A number of months is accepted only for a public-talk export.'", $source );
		self::assertStringContainsString( "\$parts[] = 'months-' . (string) ( \$context['months'] ?? 0 );", $source );
		self::assertStringContainsString( "return Public_Talk_Schedule_Export::build( (int) \$context['month'], (int) \$context['year'], (int) \$context['months'] );", $source );
		self::assertStringNotContainsString( 'PUBLIC_TALK_MONTHS', $source );

		$nonce = new ReflectionMethod( Exports::class, 'nonce_action' );
		$base  = array(
			'type'       => 'public-talks-pdf',
			'definition' => array( 'dataset' => 'public-talks' ),
			'group_id'   => 3,
			'month'      => 12,
			'year'       => 2026,
			'months'     => 1,
		);
		self::assertNotSame( $nonce->invoke( null, $base ), $nonce->invoke( null, array( 'months' => 2 ) + $base ) );
		self::assertNotSame( $nonce->invoke( null, $base ), $nonce->invoke( null, array( 'month' => 11 ) + $base ) );

		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( "field('Months', select('months', [[1, '1 month'], [2, '2 months'], [3, '3 months']], 1, { required: true }))", $admin );
		self::assertStringContainsString( "type: 'public-talks-pdf',", $admin );
		self::assertStringNotContainsString( 'monthsAhead', $admin );
	}

	public function test_the_phone_route_uses_the_existing_scope_and_serves_the_pdf_once_on_its_exact_route(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertSame( 1, preg_match( "/'\\/public-talks\\/schedule-pdf',\\s*'GET',\\s*'public-talks:swap',/", $routes ), 'No new device scope: older apps reject unknown scopes on refresh.' );
		self::assertStringContainsString( "Mobile::public_talk_schedule_pdf( \$request->get_param( 'month' ), \$request->get_param( 'year' ), \$request->get_param( 'months' ) )", $routes );
		self::assertLessThan( strpos( $routes, "'/public-talks/(?P<id>" ), strpos( $routes, "'/public-talks/schedule-pdf'" ) );

		$mobile  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		$handler = substr( $mobile, (int) strpos( $mobile, 'public static function public_talk_schedule_pdf(' ) );
		self::assertStringContainsString( 'Public_Talk_Schedule_Export::build( $month, $year, $months );', $handler );
		self::assertStringContainsString( "'mobile.public_talks.schedule_pdf'", $handler );
		self::assertLessThan(
			strpos( $handler, 'Public_Talk_Schedule_Export::build(' ),
			strpos( $handler, 'self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device[\'id\'] ), self::REPORT_PDF_LIMIT )' ),
			'The allowance is spent before the render starts.'
		);
		self::assertStringContainsString( "'canExportPublicTalks' => \$can_manage_public_talks,", $mobile );

		$binary   = new ReflectionProperty( \CLM\OverseerSuite\Mobile::class, 'binary_response' );
		$owner    = new ReflectionProperty( \CLM\OverseerSuite\Mobile::class, 'binary_response_owner' );
		$bytes    = "%PDF-1.7\ntalks\n%%EOF";
		$response = new WP_REST_Response( null, 200 );
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		try {
			$served = \CLM\OverseerSuite\Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', '/clm-mobile/v1/public-talks/schedule-pdf' ), null );
			$output = ob_get_clean();
		} catch ( Throwable $error ) {
			ob_end_clean();
			$binary->setValue( null, null );
			$owner->setValue( null, null );
			throw $error;
		}
		self::assertTrue( $served );
		self::assertSame( $bytes, $output );
		self::assertNull( $binary->getValue() );

		// Pending bytes are never echoed for a talk's other routes.
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		self::assertFalse( \CLM\OverseerSuite\Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', '/clm-mobile/v1/public-talks/speakers' ), null ) );
		self::assertSame( '', ob_get_clean() );
		self::assertNull( $binary->getValue() );
	}

	/**
	 * A talk as Public_Talks::between() shapes it.
	 *
	 * @param array<string,mixed> $values Fields to change.
	 * @return array<string,mixed>
	 */
	private function talk( string $date, array $values = array() ): array {
		return $values + array(
			'id'                   => 'talk-' . $date,
			'date'                 => $date,
			'talkNumber'           => 23,
			'title'                => 'Who Rules the World?',
			'speakerName'          => 'Sam Elder',
			'speakerCongregation'  => null,
			'isLocal'              => true,
			'songNumber'           => null,
			'chairmanName'         => null,
			'watchtowerReaderName' => null,
			'status'               => 'planned',
		);
	}
}
