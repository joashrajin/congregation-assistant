<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service_Meetings;
use CLM\OverseerSuite\Field_Service_Meeting_Schedule_Export as MeetingSchedule;
use CLM\OverseerSuite\Form_Pdf;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

require_once __DIR__ . '/support/MeetingsWpdb.php';

/**
 * The field service meetings PDF: one to three months from the month chosen,
 * never a date before today, one table for each type that has a meeting, and
 * only what the caller's own managing screen lists.
 */
final class FieldServiceMeetingScheduleExportTest extends TestCase {
	private const SECRETARY      = 711;
	private const GROUP_OVERSEER = 712;
	private const NO_GROUP       = 713;

	private mixed $originalWpdb;
	private string $originalNow;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private MeetingsWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->originalWpdb  = $GLOBALS['wpdb'];
		$this->originalNow   = (string) $GLOBALS['clm_test_now'];
		$this->originalUsers = $GLOBALS['clm_test_users'];
		$this->fixture       = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-field-service-meetings-v1.json' ),
			true,
			64,
			JSON_THROW_ON_ERROR
		)['schedulePdf'];
		// Wednesday 20 January 2027, the fixture's today for the PDF.
		$GLOBALS['clm_test_now']          = $this->fixture['fromLine']['today'] . ' 09:00:00';
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$GLOBALS['clm_test_congregation_profile'] = array( 'congregationName' => 'Riverside & Hill' );
		$this->db                         = new MeetingsWpdb();
		$this->db->groups                 = array(
			1 => MeetingsWpdb::group( 1, 'Group 1' ),
			2 => MeetingsWpdb::group( 2, 'Group 2' ),
		);
		$this->db->participants           = array(
			'participant-elder-1'   => MeetingsWpdb::person( 'participant-elder-1', 'Alan', 'Elder', 1, array( 'is_elder' => 1 ) ),
			'participant-servant-2' => MeetingsWpdb::person( 'participant-servant-2', 'Ben', 'Servant', 1, array( 'is_ministerial_servant' => 1 ) ),
			'participant-elder-3'   => MeetingsWpdb::person( 'participant-elder-3', 'Carl', 'Elder', 2, array( 'is_elder' => 1 ) ),
		);
		$this->db->userGroups             = array(
			self::SECRETARY      => array( 1, 2 ),
			self::GROUP_OVERSEER => array( 1 ),
			self::NO_GROUP       => array(),
		);
		$GLOBALS['wpdb']                  = $this->db;
		$GLOBALS['clm_test_users'][ self::SECRETARY ]      = $this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY );
		$GLOBALS['clm_test_users'][ self::GROUP_OVERSEER ] = $this->account( self::GROUP_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER );
		$GLOBALS['clm_test_users'][ self::NO_GROUP ]       = $this->account( self::NO_GROUP, Capabilities::ROLE_GROUP_OVERSEER );
		$this->signIn( self::SECRETARY );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset( $GLOBALS['clm_test_uuid_counter'], $GLOBALS['clm_test_congregation_profile'] );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	public function test_the_period_is_the_months_chosen_from_today_on_and_a_past_period_is_refused(): void {
		$query = $this->fixture['query'];
		self::assertSame( array( 'from' => '2027-01-20', 'to' => '2027-03-31' ), MeetingSchedule::period( (int) $query['month'], (int) $query['year'], (int) $query['months'] ), 'The first month has begun: from today.' );
		self::assertSame( array( 'from' => '2027-02-01', 'to' => '2027-02-28' ), MeetingSchedule::period( 2, 2027, 1 ) );
		self::assertSame( array( 'from' => '2027-01-20', 'to' => '2027-01-31' ), MeetingSchedule::period( 1, 2027, 1 ) );
		self::assertSame( array( 'from' => '2027-01-20', 'to' => '2027-02-28' ), MeetingSchedule::period( 12, 2026, 3 ), 'A period that began last month still has days to come.' );
		self::assertSame( $this->fixture['fromLine']['text'], MeetingSchedule::from_line( '2027-01-20' ) );
		self::assertSame( 'From 1 February 2027', MeetingSchedule::from_line( '2027-02-01' ) );

		$past = $this->fixture['pastPeriod'];
		self::assertSame( $this->fixture['fromLine']['today'], $past['today'] );
		$this->assertRefused( $past['code'], 'That period is already past. Choose this month or a later one.', static fn() => MeetingSchedule::period( (int) $past['query']['month'], (int) $past['query']['year'], (int) $past['query']['months'] ) );
		self::assertSame( array( 400, 400 ), array( $past['status'], $this->fixture['errors']['invalid_period'] ) );
		$this->assertRefused( 'invalid_period', 'That period is already past. Choose this month or a later one.', static fn() => MeetingSchedule::build( 10, 2026, 3 ) );
		// The last day of a month is still that month; the next day it is past.
		$GLOBALS['clm_test_now'] = '2027-01-31 23:30:00';
		self::assertSame( array( 'from' => '2027-01-31', 'to' => '2027-01-31' ), MeetingSchedule::period( 1, 2027, 1 ) );
		$GLOBALS['clm_test_now'] = '2027-02-01 00:10:00';
		$this->assertRefused( 'invalid_period', 'That period is already past. Choose this month or a later one.', static fn() => MeetingSchedule::period( 1, 2027, 1 ) );
		// The months themselves are checked as for the public talks PDF.
		$this->assertRefused( 'invalid_period', 'Choose a valid month and year.', static fn() => MeetingSchedule::period( 13, 2027, 1 ) );
		$this->assertRefused( 'invalid_period', 'Choose 1, 2 or 3 months.', static fn() => MeetingSchedule::period( 3, 2027, 4 ) );
		self::assertSame( $this->fixture['monthCounts'], \CLM\OverseerSuite\Public_Talk_Schedule_Export::MONTH_COUNTS );
	}

	public function test_the_file_is_named_for_the_months_chosen_not_the_first_printed_day(): void {
		$query = $this->fixture['query'];
		self::assertSame( $this->fixture['fileName'], MeetingSchedule::file_name( (int) $query['month'], (int) $query['year'], (int) $query['months'] ) );
		self::assertSame( $this->fixture['fileNameOneMonth'], MeetingSchedule::file_name( 1, 2027, 1 ) );
		self::assertSame( 'clm-field-service-meetings-2026-12-to-2027-01.pdf', MeetingSchedule::file_name( 12, 2026, 2 ) );
		$pattern = '/' . $this->fixture['fileNamePattern'] . '/';
		foreach ( array( $this->fixture['fileName'], $this->fixture['fileNameOneMonth'], MeetingSchedule::file_name( 12, 2026, 2 ) ) as $name ) {
			self::assertMatchesRegularExpression( $pattern, $name );
		}
		// The report PDF of the same family does not pass for this one, nor this one for it.
		self::assertDoesNotMatchRegularExpression( $pattern, 'clm-field-service-2027-01-group-1.pdf' );
		self::assertDoesNotMatchRegularExpression( '/^clm-field-service-\d{4}-/', $this->fixture['fileName'] );
	}

	public function test_a_row_prints_date_time_group_and_place_and_a_conductor_except_for_cart_witnessing(): void {
		$rows = MeetingSchedule::rows(
			array(
				$this->meeting( '2027-02-06', array( 'conductorName' => 'Alan Elder' ) ),
				$this->meeting( '2027-02-12', array( 'type' => 'cart_witnessing', 'groupName' => 'Group 2', 'startTime' => '09:00', 'locationLabel' => "Main  Road\n shops", 'conductorName' => 'Never Printed' ) ),
				$this->meeting( '2027-02-13', array( 'cancelled' => true, 'conductorName' => 'Alan Elder' ) ),
				$this->meeting( '2027-02-20', array( 'conductorName' => null ) ),
				$this->meeting( '2027-03-06', array( 'type' => 'afternoon_witnessing', 'groupName' => 'Whole congregation', 'locationLabel' => str_repeat( 'é', 130 ) ) ),
				$this->meeting( '2027-02-19', array( 'type' => 'cart_witnessing', 'cancelled' => true ) ),
			)
		);
		self::assertSame( array( 'Sat 6 Feb', '08:30', 'Group 1', 'Kingdom Hall', 'Alan Elder' ), $rows[0]['cells'] );
		self::assertSame( array( 'Fri 12 Feb', '09:00', 'Group 2', 'Main Road shops' ), $rows[1]['cells'], 'Cart Witnessing has no conductor cell; the place is one line.' );
		self::assertSame( array( 'Sat 13 Feb', '08:30', 'Group 1', 'Cancelled', '' ), $rows[2]['cells'], 'A cancelled date says so and names no one.' );
		self::assertTrue( $rows[2]['cancelled'] );
		self::assertSame( '', $rows[3]['cells'][4], 'No conductor chosen, or the brother whose turn it is is away: the cell is empty.' );
		self::assertSame( 120, mb_strlen( $rows[4]['cells'][3] ) );
		self::assertStringEndsWith( '…', $rows[4]['cells'][3] );
		self::assertSame( array( 'Fri 19 Feb', '08:30', 'Group 1', 'Cancelled' ), $rows[5]['cells'] );
		self::assertSame( array( 'February 2027', 'February 2027', 'February 2027', 'February 2027', 'March 2027', 'February 2027' ), array_column( $rows, 'month' ) );
		self::assertSame( array( 'midweek', 'cart_witnessing', 'midweek', 'midweek', 'afternoon_witnessing', 'cart_witnessing' ), array_column( $rows, 'type' ) );
	}

	public function test_the_page_has_one_table_for_each_type_that_has_a_meeting_in_the_types_order(): void {
		$rows = MeetingSchedule::rows(
			array(
				$this->meeting( '2027-02-05', array( 'type' => 'afternoon_witnessing', 'groupName' => 'Whole congregation', 'conductorName' => 'Carl <b>Elder</b>' ) ),
				$this->meeting( '2027-02-06', array( 'conductorName' => 'Alan Elder' ) ),
				$this->meeting( '2027-02-12', array( 'type' => 'cart_witnessing', 'locationLabel' => 'Main Road shops' ) ),
				$this->meeting( '2027-03-06', array( 'cancelled' => true ) ),
			)
		);
		$html = MeetingSchedule::html( 'Riverside & Hill', 'February 2027 – March 2027', 'From 20 January 2027', $rows, true );
		self::assertStringContainsString( '<p class="congregation">Riverside &amp; Hill</p>', $html );
		self::assertStringContainsString( '<h1>Field service meetings · February 2027 – March 2027</h1>', $html );
		self::assertStringContainsString( '<p class="from">From 20 January 2027</p>', $html );
		self::assertSame( $this->fixture['sections'], array_values( Field_Service_Meetings::TYPE_LABELS ) );
		$at = array_map( static fn( string $label ): int|false => strpos( $html, '<h2>' . $label . '</h2>' ), $this->fixture['sections'] );
		self::assertNotContains( false, $at );
		self::assertSame( $at, array_values( array_filter( $at, static fn( $value ): bool => true ) ) );
		self::assertTrue( $at[0] < $at[1] && $at[1] < $at[2], 'Midweek, Cart Witnessing, Afternoon Witnessing.' );
		// The cart table has four columns and no Conductor heading; the others have five.
		$cart = substr( $html, (int) $at[1], (int) $at[2] - (int) $at[1] );
		self::assertStringContainsString( '<table class="cart">', $cart );
		self::assertStringNotContainsString( 'Conductor', $cart );
		self::assertSame( 4, substr_count( $cart, '<th ' ) );
		self::assertStringContainsString( '<tr class="month"><td colspan="4">February 2027</td></tr>', $cart );
		$midweek = substr( $html, (int) $at[0], (int) $at[1] - (int) $at[0] );
		foreach ( array( 'Date', 'Time', 'Group', 'Location', 'Conductor' ) as $label ) {
			self::assertStringContainsString( '>' . $label . '</th>', $midweek );
		}
		self::assertStringContainsString( '<tr class="month"><td colspan="5">February 2027</td></tr>', $midweek );
		self::assertStringContainsString( '<tr class="month"><td colspan="5">March 2027</td></tr>', $midweek );
		self::assertStringContainsString( '<tr class="cancelled"><td class="c0">Sat 6 Mar</td>', $midweek );
		self::assertStringContainsString( 'Carl &lt;b&gt;Elder&lt;/b&gt;', $html, 'Every value is escaped.' );
		self::assertStringContainsString( '@page{margin:12mm}', $html );
		self::assertStringContainsString( 'h2{font-size:12pt;font-weight:bold;color:#334e68;margin:6mm 0 1.5mm;page-break-after:avoid}', $html );
		foreach ( array( '.led .c0{width:20%}.led .c1{width:10%}.led .c2{width:22%}.led .c3{width:26%}.led .c4{width:22%}', '.cart .c0{width:20%}.cart .c1{width:10%}.cart .c2{width:30%}.cart .c3{width:40%}' ) as $widths ) {
			self::assertStringContainsString( $widths, $html );
		}

		// One month: no month rows. A type with no meeting has no heading. No name, no line for it.
		$one = MeetingSchedule::html( ' ', 'February 2027', null, array_slice( $rows, 1, 1 ), false );
		self::assertStringNotContainsString( 'class="month"', $one );
		self::assertStringNotContainsString( 'class="congregation"', $one );
		self::assertStringNotContainsString( 'class="from"', $one );
		self::assertStringContainsString( '<h2>Midweek</h2>', $one );
		self::assertStringNotContainsString( '<h2>Cart Witnessing</h2>', $one );
		self::assertStringNotContainsString( '<h2>Afternoon Witnessing</h2>', $one );
		self::assertStringNotContainsString( $this->fixture['emptyText'], $one );
		// Nothing in the period: the title, the from line and one sentence; never an error.
		$empty = MeetingSchedule::html( 'Riverside', 'February 2027', 'From 20 January 2027', array(), false );
		self::assertStringContainsString( '<p class="empty">' . $this->fixture['emptyText'] . '</p>', $empty );
		self::assertStringContainsString( '<h1>Field service meetings · February 2027</h1>', $empty );
		self::assertStringContainsString( 'From 20 January 2027', $empty );
		self::assertStringNotContainsString( '<h2>', $empty );
		self::assertStringNotContainsString( '<table', $empty );
	}

	public function test_the_rows_are_what_the_callers_screen_lists_from_today_on_without_zoom_or_notes(): void {
		$this->storeMeetings();
		// Asked from the first of the month, it starts today: nothing earlier is made up.
		$data = Field_Service_Meetings::for_export( '2027-01-01', '2027-03-31' );
		self::assertSame( array( '2027-01-20', '2027-03-31' ), array( $data['from'], $data['to'] ) );
		self::assertSame( array( 'date', 'type', 'groupName', 'startTime', 'locationLabel', 'cancelled', 'conductorName' ), array_keys( $data['rows'][0] ) );
		self::assertGreaterThanOrEqual( '2027-01-20', min( array_column( $data['rows'], 'date' ) ) );
		self::assertSame( '2027-01-22', $data['rows'][0]['date'], 'The first Friday from today; the Saturday of 16 January is past.' );
		$dates = array_column( $data['rows'], 'date' );
		$sorted = $dates;
		sort( $sorted );
		self::assertSame( $sorted, $dates, 'In date order.' );
		self::assertStringNotContainsString( 'zoom.example', (string) wp_json_encode( $data ) );
		self::assertStringNotContainsString( 'gate code', (string) wp_json_encode( $data ) );
		self::assertStringNotContainsString( 'participant-', (string) wp_json_encode( $data ) );

		$by = array();
		foreach ( $data['rows'] as $row ) {
			$by[ $row['type'] ][ $row['date'] ] = $row;
		}
		// Midweek, Group 1, Saturdays: one conductor; 30 January cancelled; the one-off on its own day.
		self::assertSame( array( '2027-01-23', '2027-01-27', '2027-01-30', '2027-02-06' ), array_slice( array_keys( $by['midweek'] ), 0, 4 ) );
		self::assertSame( array( 'Group 1', '08:30', 'Kingdom Hall', false, 'Alan Elder' ), array_values( array_slice( $by['midweek']['2027-01-23'], 2 ) ) );
		self::assertSame( array( true, 'Alan Elder' ), array( $by['midweek']['2027-01-30']['cancelled'], $by['midweek']['2027-01-30']['conductorName'] ), 'The printed row leaves a cancelled date\'s conductor out.' );
		self::assertSame( array( 'Group 2', '18:00', 'Brother Servant’s home', 'Carl Elder' ), array( $by['midweek']['2027-01-27']['groupName'], $by['midweek']['2027-01-27']['startTime'], $by['midweek']['2027-01-27']['locationLabel'], $by['midweek']['2027-01-27']['conductorName'] ) );
		// Cart Witnessing, Group 2, Fridays: never a conductor.
		self::assertSame( '2027-01-22', array_key_first( $by['cart_witnessing'] ) );
		self::assertSame( array( null ), array_values( array_unique( array_column( $by['cart_witnessing'], 'conductorName' ) ) ) );
		self::assertSame( array( 'Group 2' ), array_values( array_unique( array_column( $by['cart_witnessing'], 'groupName' ) ) ) );
		// Afternoon Witnessing, whole congregation, first Saturday of the month, taking turns; Ben is away in March.
		self::assertSame( array( '2027-02-06', '2027-03-06' ), array_keys( $by['afternoon_witnessing'] ) );
		self::assertSame( array( 'Whole congregation', 'Alan Elder' ), array( $by['afternoon_witnessing']['2027-02-06']['groupName'], $by['afternoon_witnessing']['2027-02-06']['conductorName'] ) );
		self::assertNull( $by['afternoon_witnessing']['2027-03-06']['conductorName'], 'The away brother is not named, and no one else is.' );

		// A Group Overseer's sheet: his group and the whole congregation, no other group.
		$this->signIn( self::GROUP_OVERSEER );
		$own = Field_Service_Meetings::for_export( '2027-01-20', '2027-03-31' );
		self::assertSame( array( 'Group 1', 'Whole congregation' ), array_values( array_unique( array_column( $own['rows'], 'groupName' ) ) ) );
		self::assertNotContains( 'cart_witnessing', array_column( $own['rows'], 'type' ) );
		self::assertNotContains( '2027-01-27', array_column( $own['rows'], 'date' ), 'Group 2\'s one-off is not his.' );
		// When one of his groups is retired he keeps the other and the whole congregation's meetings.
		$this->db->userGroups[ self::GROUP_OVERSEER ] = array( 1, 2 );
		$this->db->groups[1]['active']                = 0;
		$this->signIn( self::GROUP_OVERSEER );
		$left = Field_Service_Meetings::for_export( '2027-01-20', '2027-03-31' );
		self::assertSame( array( 'Group 2', 'Whole congregation' ), array_values( array_unique( array_column( $left['rows'], 'groupName' ) ) ) );
		$this->db->groups[1]['active'] = 1;
		// An account with no active group at all gets no sheet, not even the whole
		// congregation's meetings: it is refused, exactly as its managing screen is.
		$this->signIn( self::NO_GROUP );
		foreach ( array( static fn() => Field_Service_Meetings::for_export( '2027-01-20', '2027-03-31' ), static fn() => Field_Service_Meetings::bundle( '2027-01-20', '2027-03-31', '1', '1' ) ) as $read ) {
			try {
				$read();
				self::fail( 'An account with no active group read the meetings.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( array( 403, 'group_scope_required' ), array( $error->status(), $error->error_code() ) );
			}
		}
		// Without the capability, nothing.
		$GLOBALS['clm_test_users'][ self::GROUP_OVERSEER ]->caps[ Capabilities::MANAGE_FIELD_SERVICE ] = false;
		$this->signIn( self::GROUP_OVERSEER );
		try {
			Field_Service_Meetings::for_export( '2027-01-20', '2027-03-31' );
			self::fail( 'An account that may not manage field service meetings exported them.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
		// The limits of the managing screen hold here too.
		$this->signIn( self::SECRETARY );
		$this->assertRefused( 'range_too_long', 'Choose a shorter date range.', static fn() => Field_Service_Meetings::for_export( '2027-01-20', '2027-06-30' ) );
		$this->assertRefused( 'invalid_request', 'The last date must not be before the first.', static fn() => Field_Service_Meetings::for_export( '2026-12-01', '2026-12-31' ) );
	}

	public function test_the_pdf_is_a_portrait_sheet_from_today_with_the_three_sections_and_no_zoom_or_notes(): void {
		$this->storeMeetings();
		$query  = $this->fixture['query'];
		$export = MeetingSchedule::build( (int) $query['month'], (int) $query['year'], (int) $query['months'] );
		self::assertSame( array( 'mime', 'filename', 'bytes', 'count' ), array_keys( $export ) );
		self::assertSame( array( 'application/pdf', $this->fixture['fileName'] ), array( $export['mime'], $export['filename'] ) );
		self::assertSame( count( Field_Service_Meetings::for_export( '2027-01-20', '2027-03-31' )['rows'] ), $export['count'] );
		self::assertGreaterThan( 20, $export['count'] );
		self::assertStringStartsWith( '%PDF-', $export['bytes'] );
		$pdf  = ( new Parser() )->parseContent( $export['bytes'] );
		$text = (string) preg_replace( '/\s+/u', ' ', $pdf->getText() );
		self::assertStringContainsString( 'Riverside & Hill', $text );
		self::assertStringContainsString( $this->fixture['title'], $text );
		self::assertStringContainsString( $this->fixture['fromLine']['text'], $text );
		$at = array_map( static fn( string $label ): int|false => strpos( $text, $label . ' Date Time Group Location' ), $this->fixture['sections'] );
		self::assertNotContains( false, $at, 'Each type has its heading above its table.' );
		self::assertTrue( $at[0] < $at[1] && $at[1] < $at[2] );
		foreach ( array( 'Fri 22 Jan', 'Sat 23 Jan', 'Cancelled', 'Alan Elder', 'Carl Elder', 'Main Road shops', 'Whole congregation', 'February 2027', 'March 2027' ) as $printed ) {
			self::assertStringContainsString( $printed, $text );
		}
		// Nothing before today, and nothing private.
		foreach ( array( 'Sat 16 Jan', 'Fri 15 Jan', 'Sat 2 Jan', 'zoom.example', 'gate code', 'Ben Servant', 'participant-', 'First Saturday', 'Weekly', 'Monthly' ) as $absent ) {
			self::assertStringNotContainsString( $absent, $text );
		}
		$box = $pdf->getPages()[0]->getDetails()['MediaBox'] ?? array();
		self::assertGreaterThan( (float) ( $box[2] ?? 0 ), (float) ( $box[3] ?? 0 ), 'Portrait: taller than wide.' );

		// A whole month still ahead has no "From" line.
		$february = ( new Parser() )->parseContent( MeetingSchedule::build( 2, 2027, 1 )['bytes'] )->getText();
		self::assertStringContainsString( 'Field service meetings · February 2027', $february );
		self::assertStringNotContainsString( 'From ', $february );
		self::assertStringNotContainsString( 'Jan', $february );

		// An account with nothing to list gets a sheet that says so, never an error.
		$this->db->tables['field_service_meeting_arrangements'] = array();
		$this->db->tables['field_service_meeting_occurrences']  = array();
		$empty = MeetingSchedule::build( 1, 2027, 1 );
		self::assertSame( 0, $empty['count'] );
		self::assertSame( $this->fixture['fileNameOneMonth'], $empty['filename'] );
		$text = (string) preg_replace( '/\s+/u', ' ', ( new Parser() )->parseContent( $empty['bytes'] )->getText() );
		self::assertStringContainsString( $this->fixture['emptyText'], $text );
		self::assertStringContainsString( 'Field service meetings · January 2027', $text );
		self::assertStringContainsString( 'From 20 January 2027', $text );
	}

	public function test_the_phone_route_uses_the_existing_scope_checks_the_period_before_the_allowance_and_serves_the_pdf_once(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertSame( 1, preg_match( "/'\\/field-service-meetings\\/schedule-pdf',\\s*'GET',\\s*'field-service:read',/", $routes ), 'No new device scope: older apps reject unknown scopes on refresh.' );
		self::assertStringContainsString( "Mobile::field_service_meeting_schedule_pdf( \$request->get_param( 'month' ), \$request->get_param( 'year' ), \$request->get_param( 'months' ) )", $routes );
		self::assertGreaterThan( strpos( $routes, "'/field-service-meetings/dates/(?P<id>" ), strpos( $routes, "'/field-service-meetings/schedule-pdf'" ), 'Registered after the dates routes.' );

		$mobile  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		$start   = (int) strpos( $mobile, 'public static function field_service_meeting_schedule_pdf(' );
		$handler = substr( $mobile, $start, (int) strpos( $mobile, 'public static function save_field_service_meeting_arrangement(', $start ) - $start );
		$order   = array(
			'self::$binary_response       = null;',
			'self::require_device();',
			'self::device_can_manage( $device, self::FIELD_SERVICE_READ_SCOPE, Capabilities::MANAGE_FIELD_SERVICE )',
			"Input::integer( \$month_input, 1, 12, 'month' )",
			'Field_Service_Meeting_Schedule_Export::period( $month, $year, $months );',
			'self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device[\'id\'] ), self::REPORT_PDF_LIMIT )',
			'Field_Service_Meeting_Schedule_Export::build( $month, $year, $months );',
			"'mobile.field_service_meetings.schedule_pdf'",
			'self::pdf_attachment( $export );',
		);
		$last = -1;
		foreach ( $order as $step ) {
			$at = strpos( $handler, $step );
			self::assertNotFalse( $at, $step );
			self::assertGreaterThan( $last, $at, $step . ' comes in this order.' );
			$last = (int) $at;
		}
		self::assertStringContainsString( "'field_service_meeting_schedule',", $handler );
		self::assertStringContainsString( "'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited'", $handler );
		self::assertStringContainsString( "'You are not allowed to perform this action.', 403, 'forbidden'", $handler );
		self::assertSame( array( 429, 403 ), array( $this->fixture['errors']['rate_limited'], $this->fixture['errors']['forbidden'] ) );
		foreach ( array( "'period'       => sprintf( '%04d-%02d', \$year, \$month ),", "'record_count' => \$export['count'],", "'byte_size'    => strlen( \$export['bytes'] )," ) as $metadata ) {
			self::assertStringContainsString( $metadata, $handler );
		}
		self::assertStringNotContainsString( 'field-service-meetings:', $mobile );

		// The WordPress console gets the same sheet as JSON, from a browser session.
		$console = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		$start   = (int) strpos( $console, "'/field-service-meetings/schedule-pdf'," );
		$route   = substr( $console, $start, (int) strpos( $console, "'/shepherding-calls'", $start ) - $start );
		self::assertStringStartsWith( "'/field-service-meetings/schedule-pdf',\n\t\t\t'GET',\n\t\t\tCapabilities::MANAGE_FIELD_SERVICE,", $route );
		self::assertGreaterThan( strpos( $console, "'/field-service-meetings/dates/(?P<id>" ), $start );
		foreach ( array( 'Security::require_browser_session();', 'Field_Service_Meeting_Schedule_Export::build( $month, $year, $months );', "'field_service_meetings.schedule_pdf',", "'field_service_meeting_schedule',", "'fileName' => \$export['filename'],", "'mimeType' => \$export['mime'],", "'pdf'      => base64_encode( \$export['bytes'] )," ) as $part ) {
			self::assertStringContainsString( $part, $route );
		}
		self::assertSame( array( 'fileName', 'mimeType', 'pdf' ), $this->fixture['browserResponseKeys'] );
		self::assertStringNotContainsString( 'reserve_rolling_budget', $route, 'The console PDFs have no per-phone allowance.' );

		$binary   = new ReflectionProperty( Mobile::class, 'binary_response' );
		$owner    = new ReflectionProperty( Mobile::class, 'binary_response_owner' );
		$bytes    = "%PDF-1.7\nmeetings\n%%EOF";
		$response = new WP_REST_Response( null, 200 );
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		try {
			$served = Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', '/clm-mobile/v1/field-service-meetings/schedule-pdf' ), null );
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
		// Pending bytes are never echoed for the meetings' other routes.
		foreach ( array( '/clm-mobile/v1/field-service-meetings', '/clm-mobile/v1/field-service-meetings/schedule-pdf/extra', '/clm-mobile/v1/field-service-meetings/dates' ) as $other ) {
			$binary->setValue( null, $bytes );
			$owner->setValue( null, $response );
			ob_start();
			self::assertFalse( Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', $other ), null ), $other );
			self::assertSame( '', ob_get_clean() );
			self::assertNull( $binary->getValue() );
		}
	}

	public function test_a_phone_that_may_not_manage_or_asks_for_a_past_month_is_refused_before_anything_is_spent(): void {
		$this->storeMeetings();
		$property = new ReflectionProperty( Mobile::class, 'device' );
		$admin    = array(
			'id'     => 'device-1',
			'mode'   => 'admin',
			'scopes' => 'schedule:read field-service:read field-service:write',
		);
		$past     = $this->fixture['pastPeriod']['query'];
		try {
			$property->setValue( null, null );
			$this->assertRefused( 'mobile_auth_failed', 'Mobile authentication failed.', static fn() => Mobile::field_service_meeting_schedule_pdf( '1', '2027', '1' ) );
			// A publisher's phone, an administrator phone without the scope, and one whose account lost the capability.
			foreach ( array( array( 'mode' => 'participant' ) + $admin, array( 'scopes' => 'schedule:read' ) + $admin ) as $device ) {
				$property->setValue( null, $device );
				$this->assertRefused( 'forbidden', 'You are not allowed to perform this action.', static fn() => Mobile::field_service_meeting_schedule_pdf( '1', '2027', '1' ) );
			}
			$property->setValue( null, $admin );
			$GLOBALS['clm_test_users'][ self::SECRETARY ]->caps[ Capabilities::MANAGE_FIELD_SERVICE ] = false;
			$this->assertRefused( 'forbidden', 'You are not allowed to perform this action.', static fn() => Mobile::field_service_meeting_schedule_pdf( '1', '2027', '1' ) );
			$GLOBALS['clm_test_users'][ self::SECRETARY ]->caps[ Capabilities::MANAGE_FIELD_SERVICE ] = true;
			// An account that holds the capability but no active group, as on its managing screen.
			$this->signIn( self::NO_GROUP );
			$this->assertRefused( 'forbidden', 'You are not allowed to perform this action.', static fn() => Mobile::field_service_meeting_schedule_pdf( '1', '2027', '1' ) );
			$this->signIn( self::SECRETARY );

			// The period is refused before the allowance is looked at: the answer is the period's, not 429.
			$before = count( $this->db->queries );
			$this->assertRefused( 'invalid_period', 'That period is already past. Choose this month or a later one.', static fn() => Mobile::field_service_meeting_schedule_pdf( $past['month'], $past['year'], $past['months'] ) );
			foreach ( array_slice( $this->db->queries, $before ) as $query ) {
				self::assertStringNotContainsString( 'GET_LOCK', $query, 'A past month takes no lock: nothing is reserved and nothing is read.' );
				self::assertStringNotContainsString( 'field_service_meeting', $query );
			}
			foreach ( array( array( '13', '2027', '1' ), array( '1', '1999', '1' ), array( 'January', '2027', '1' ), array( null, '2027', '1' ), array( '1', '2027', '0' ), array( '1', '2027', '4' ) ) as [ $month, $year, $months ] ) {
				try {
					Mobile::field_service_meeting_schedule_pdf( $month, $year, $months );
					self::fail( 'An invalid month or year was accepted.' );
				} catch ( Domain_Error $error ) {
					self::assertSame( 400, $error->status() );
				}
			}
			// A month to come gets as far as the phone's PDF allowance, which this
			// test database cannot keep: so the allowance comes after the period
			// and before the sheet is made.
			$this->assertRefused( 'rate_limited', 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', static fn() => Mobile::field_service_meeting_schedule_pdf( '1', '2027', '3' ) );
			self::assertSame( array(), array_filter( $this->db->audit, static fn( array $row ): bool => str_contains( (string) ( $row['action_name'] ?? '' ), 'schedule_pdf' ) ), 'Nothing refused is audited as an export.' );
		} finally {
			$property->setValue( null, null );
			$GLOBALS['clm_test_users'][ self::SECRETARY ]->caps[ Capabilities::MANAGE_FIELD_SERVICE ] = true;
		}
	}

	/**
	 * A Midweek weekly meeting (Group 1, Saturdays, Alan, with a Zoom link and
	 * notes) with 30 January cancelled, a Midweek one-off for Group 2, a
	 * Cart Witnessing weekly meeting (Group 2, Fridays) and an Afternoon
	 * Witnessing monthly meeting for the whole congregation whose brothers
	 * take turns, the second of them away on his date.
	 */
	private function storeMeetings(): void {
		$weekly = Field_Service_Meetings::save_arrangement( array( 'groupId' => 1, 'weekday' => 6, 'startTime' => '08:30', 'locationLabel' => 'Kingdom Hall', 'conductorParticipantId' => 'participant-elder-1', 'zoomUrl' => 'https://zoom.example/j/123', 'locationNotes' => 'The gate code is 1234' ) );
		Field_Service_Meetings::save_date( array( 'arrangementId' => $weekly['id'], 'date' => '2027-01-30', 'status' => 'cancelled' ) );
		Field_Service_Meetings::save_date( array( 'date' => '2027-01-27', 'groupId' => 2, 'startTime' => '18:00', 'locationLabel' => 'Brother Servant’s home', 'conductorParticipantId' => 'participant-elder-3', 'zoomUrl' => 'https://zoom.example/j/456' ) );
		Field_Service_Meetings::save_arrangement( array( 'groupId' => 2, 'weekday' => 5, 'startTime' => '09:00', 'locationLabel' => 'Main Road shops', 'type' => 'cart_witnessing' ) );
		Field_Service_Meetings::save_arrangement( array( 'groupId' => 0, 'weekday' => 6, 'startTime' => '14:00', 'locationLabel' => 'Kingdom Hall', 'type' => 'afternoon_witnessing', 'repeat' => 'monthly', 'monthWeek' => 1, 'conductorRotation' => array( 'participant-elder-1', 'participant-servant-2' ) ) );
		$this->db->participants['participant-servant-2']['away_periods'] = (string) wp_json_encode( array( array( 'start' => '2027-03-05', 'end' => '2027-03-07', 'days' => 'both', 'note' => '' ) ) );
	}

	/**
	 * One Field_Service_Meetings::for_export() row.
	 *
	 * @param array<string,mixed> $values Fields to change.
	 * @return array{date:string,type:string,groupName:string,startTime:string,locationLabel:string,cancelled:bool,conductorName:?string}
	 */
	private function meeting( string $date, array $values = array() ): array {
		return $values + array(
			'date'          => $date,
			'type'          => 'midweek',
			'groupName'     => 'Group 1',
			'startTime'     => '08:30',
			'locationLabel' => 'Kingdom Hall',
			'cancelled'     => false,
			'conductorName' => null,
		);
	}

	private function account( int $id, string $role ): WP_User {
		$caps = array_fill_keys( Capabilities::all(), false );
		foreach ( Capabilities::role_defaults( $role ) as $capability ) {
			$caps[ $capability ] = true;
		}
		return new WP_User( $id, array( $role ), $caps + array( $role => true ) );
	}

	private function signIn( int $user_id ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	private function assertRefused( string $code, string $message, callable $callback ): void {
		try {
			$callback();
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code(), $error->getMessage() );
			self::assertSame( $message, $error->getMessage() );
			return;
		}
		self::fail( 'Expected ' . $code . ': ' . $message );
	}
}
