<?php
/**
 * Tests for mobile single-slip S-89 PDF endpoint and studentSlips gating on GET /schedule.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

require_once __DIR__ . '/support/RestRouteHarness.php';

final class MobileSingleSlipTest extends TestCase {
	public function test_schedule_slip_pdf_route_uses_schedule_swap_scope_and_serves_binary_only_on_exact_route(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertSame(
			1,
			preg_match( "/'\\/schedule\\/slip-pdf',\\s*'GET',\\s*'schedule:swap',/", $routes ),
			'GET /schedule/slip-pdf must reuse schedule:swap without introducing a new device scope.'
		);
		self::assertStringContainsString( 'Mobile::schedule_slip_pdf(', $routes );

		$binary   = new ReflectionProperty( Mobile::class, 'binary_response' );
		$owner    = new ReflectionProperty( Mobile::class, 'binary_response_owner' );
		$bytes    = "%PDF-1.7\nsingle-slip\n%%EOF";
		$response = new WP_REST_Response( null, 200 );
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		try {
			$served = Mobile::remove_mobile_cors_headers(
				false,
				$response,
				new WP_REST_Request( 'GET', '/clm-mobile/v1/schedule/slip-pdf' ),
				null
			);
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
		self::assertNull( $owner->getValue() );

		// Pending bytes are never echoed on another route.
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		self::assertFalse(
			Mobile::remove_mobile_cors_headers(
				false,
				$response,
				new WP_REST_Request( 'GET', '/clm-mobile/v1/schedule' ),
				null
			)
		);
		self::assertSame( '', ob_get_clean() );
		self::assertNull( $binary->getValue() );
	}

	public function test_schedule_slip_pdf_denies_participant_and_single_group_overseer_and_streams_for_whole_congregation_admin(): void {
		$original_wpdb      = $GLOBALS['wpdb'];
		$original_user_id   = (int) ( $GLOBALS['clm_test_current_user_id'] ?? 0 );
		$original_users     = $GLOBALS['clm_test_users'] ?? array();
		$original_user_meta = $GLOBALS['clm_test_user_meta'] ?? array();
		$device_prop        = new ReflectionProperty( Mobile::class, 'device' );
		$original_device    = $device_prop->getValue();
		$binary_prop        = new ReflectionProperty( Mobile::class, 'binary_response' );
		$owner_prop         = new ReflectionProperty( Mobile::class, 'binary_response_owner' );
		$group_cache        = new ReflectionProperty( \CLM\OverseerSuite\Access::class, 'group_cache' );
		try {
			$db = new class() {
				public string $prefix     = 'wp_';
				public string $last_error = '';
				public int $insert_id     = 1;
				/** @var list<int> */
				public array $user_groups = array( 1, 2 );
				/** @var list<array<int,array<string,mixed>>> */
				public array $result_sets = array();
				/** @var list<string> */
				public array $queries = array();
				/** @var list<array{table:string,data:array<string,mixed>}> */
				public array $inserts = array();

				public function prepare( string $query, mixed ...$args ): string {
					unset( $args );
					return $query;
				}

				/** @return array<int,array<string,mixed>> */
				public function get_results( string $query, mixed $output = null ): array {
					unset( $output );
					$this->queries[] = $query;
					return array_shift( $this->result_sets ) ?? array();
				}

				public function get_var( string $query ): ?string {
					if ( str_contains( $query, 'DATABASE()' ) ) {
						return 'clm_test';
					}
					if ( str_contains( $query, 'GET_LOCK' ) || str_contains( $query, 'RELEASE_LOCK' ) ) {
						return '1';
					}
					if ( str_contains( $query, 'COUNT(' ) ) {
						return '0';
					}
					return null;
				}

				public function query( string $query ): int {
					unset( $query );
					return 1;
				}

				/** @return list<int> */
				public function get_col( string $query ): array {
					if ( str_contains( $query, 'og.user_id' ) ) {
						return $this->user_groups;
					}
					return array( 1, 2 );
				}

				/** @param array<string,mixed> $data */
				public function insert( string $table, array $data ): int {
					$this->inserts[] = array( 'table' => $table, 'data' => $data );
					return 1;
				}
			};
			$GLOBALS['wpdb'] = $db;

			// 1. Participant device is denied with 403.
			$GLOBALS['clm_test_current_user_id'] = 0;
			$device_prop->setValue(
				null,
				array(
					'id'         => 'dev-participant-slip',
					'mode'       => 'participant',
					'wp_user_id' => 0,
					'group_ids'  => array( 1, 2 ),
					'scopes'     => 'assignments:self',
				)
			);
			try {
				Mobile::schedule_slip_pdf( '7', '2030', 'week-1', 'conv', 'main' );
				self::fail( 'Expected participant device to be denied with 403.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status() );
			}

			// 2. Single-group overseer device is denied with 403 even with clm_manage_meeting_program.
			$db->user_groups                     = array( 1 );
			$group_cache->setValue( null, array() );
			$GLOBALS['clm_test_current_user_id'] = 9801;
			$GLOBALS['clm_test_users'][9801]     = new WP_User(
				9801,
				array(),
				array(
					Capabilities::ACCESS_CONSOLE         => true,
					Capabilities::MANAGE_MEETING_PROGRAM => true,
				)
			);
			$GLOBALS['clm_test_user_meta'][9801] = array( 'clm_overseer_groups' => array( 1 ) );
			$device_prop->setValue(
				null,
				array(
					'id'         => 'dev-single-group-slip',
					'mode'       => 'admin',
					'wp_user_id' => 9801,
					'group_ids'  => array( 1 ),
					'scopes'     => 'schedule:read schedule:swap',
				)
			);
			try {
				Mobile::schedule_slip_pdf( '7', '2030', 'week-1', 'conv', 'main' );
				self::fail( 'Expected single-group overseer to be denied with 403.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status() );
			}

			// 3. Whole-congregation midweek admin receives 1-page PDF with Cache-Control: no-store and privacy-safe audit.
			$db->user_groups                     = array( 1, 2 );
			$group_cache->setValue( null, array() );
			$GLOBALS['clm_test_current_user_id'] = 9802;
			$GLOBALS['clm_test_users'][9802]     = new WP_User(
				9802,
				array(),
				array(
					Capabilities::ACCESS_CONSOLE         => true,
					Capabilities::MANAGE_MEETING_PROGRAM => true,
				)
			);
			$GLOBALS['clm_test_user_meta'][9802] = array( 'clm_overseer_groups' => array( 1, 2 ) );
			$device_prop->setValue(
				null,
				array(
					'id'         => 'dev-whole-cong-slip',
					'mode'       => 'admin',
					'wp_user_id' => 9802,
					'group_ids'  => array( 1, 2 ),
					'scopes'     => 'schedule:read schedule:swap',
				)
			);
			$db->result_sets = array(
				array(
					array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'bible_reading' => 'PSALMS 1-3', 'month' => 7, 'year' => 2030 ),
				),
				array(
					array( 'id' => 'conv', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'part_type' => 'conversation', 'requires_assistant' => 1, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				),
				array(
					array( 'meeting_part_id' => 'conv', 'role' => 'student', 'classroom' => 'main', 'first_name' => 'Amy', 'last_name' => 'Student', 'gender' => 'F' ),
					array( 'meeting_part_id' => 'conv', 'role' => 'assistant', 'classroom' => 'main', 'first_name' => 'Beth', 'last_name' => 'Helper', 'gender' => 'F' ),
				),
				array(),
			);

			$response = Mobile::schedule_slip_pdf( '7', '2030', 'week-1', 'conv', 'main' );
			self::assertInstanceOf( WP_REST_Response::class, $response );
			self::assertSame( 200, $response->get_status() );
			$headers = method_exists( $response, 'get_headers' )
				? $response->get_headers()
				: ( new ReflectionProperty( $response, 'headers' ) )->getValue( $response );
			self::assertSame( 'application/pdf', $headers['Content-Type'] ?? null );
			self::assertStringContainsString( 'no-store', (string) ( $headers['Cache-Control'] ?? '' ) );
			self::assertStringContainsString( 'S-89_2030_07_04_part_4.pdf', (string) ( $headers['Content-Disposition'] ?? '' ) );

			$bytes = $binary_prop->getValue();
			self::assertIsString( $bytes );
			self::assertStringStartsWith( '%PDF-', $bytes );
			$pdf = ( new Parser() )->parseContent( $bytes );
			self::assertCount( 1, $pdf->getPages() );
			self::assertStringContainsString( 'Sis Amy Student', $pdf->getText() );

			// Privacy-safe audit records event without student names or slip text.
			self::assertCount( 1, $db->inserts );
			$audit_json = (string) wp_json_encode( $db->inserts[0]['data'] );
			self::assertStringContainsString( 'mobile.schedule.slip_pdf', $audit_json );
			foreach ( array( 'Amy', 'Student', 'Beth', 'Helper', 'Starting a Conversation' ) as $sensitive ) {
				self::assertStringNotContainsString( $sensitive, $audit_json );
			}

			// 4. The slip the phone shows is the one it gets: its fingerprint is what the schedule sent.
			$week_rows = array( array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'bible_reading' => 'PSALMS 1-3', 'month' => 7, 'year' => 2030 ) );
			$part_rows = array( array( 'id' => 'conv', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'part_type' => 'conversation', 'requires_assistant' => 1, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ) );
			$holders   = array(
				array( 'meeting_part_id' => 'conv', 'role' => 'student', 'classroom' => 'main', 'first_name' => 'Amy', 'last_name' => 'Student', 'gender' => 'F' ),
				array( 'meeting_part_id' => 'conv', 'role' => 'assistant', 'classroom' => 'main', 'first_name' => 'Beth', 'last_name' => 'Helper', 'gender' => 'F' ),
			);
			$listed    = CLM\OverseerSuite\Schedule_Export::student_slips_for_week(
				'week-1',
				array( array( 'id' => 'conv', 'section' => 'ministry', 'partNumber' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'partType' => 'conversation', 'requiresAssistant' => true, 'delegated' => false ) ),
				array( 'conv' => array( 'main' => array( 'student' => array( 'firstName' => 'Amy', 'lastName' => 'Student', 'gender' => 'F' ), 'assistant' => array( 'firstName' => 'Beth', 'lastName' => 'Helper', 'gender' => 'F' ) ) ) ),
				'2030-07-04',
				'Central',
				1,
				7,
				2030
			);
			$fingerprint = $listed[0]['fingerprint'];
			self::assertMatchesRegularExpression( '/\A[0-9a-f]{32}\z/', $fingerprint );
			$ask = static function ( array $weeks, array $assigned, mixed $shown, string $classroom = 'main' ) use ( $db, $part_rows ): string {
				$db->result_sets = array( $weeks, $part_rows, $assigned, array() );
				try {
					return (string) Mobile::schedule_slip_pdf( '7', '2030', 'week-1', 'conv', $classroom, $shown )->get_status();
				} catch ( Domain_Error $error ) {
					return $error->status() . ' ' . $error->error_code() . ' ' . $error->getMessage();
				}
			};
			$changed = '409 slip_changed This part has changed. Refresh the schedule and try again.';
			$db->queries = array();
			self::assertSame( '200', $ask( $week_rows, $holders, $fingerprint ) );
			$read = array_values( array_filter( $db->queries, static fn( string $query ): bool => str_contains( $query, 'a.meeting_part_id' ) ) );
			self::assertCount( 1, $read );
			self::assertStringNotContainsString( 'group_id', $read[0], 'An assignment keeps the number of a group retired since, and the schedule lists it.' );
			$other                  = $holders;
			$other[0]['first_name'] = 'Cara';
			self::assertSame( $changed, $ask( $week_rows, $other, $fingerprint ), 'Another student has the part now.' );
			self::assertSame( '200', $ask( $week_rows, $other, null ), 'A phone that sends no fingerprint gets the slip as it is now.' );
			self::assertSame( $changed, $ask( $week_rows, array(), null ), 'Nobody has the part now.' );
			self::assertSame( $changed, $ask( array(), $holders, null ), 'The week is gone.' );
			self::assertSame( $changed, $ask( $week_rows, $holders, null, 'aux_2' ), 'The classroom is no longer used.' );
		} finally {
			$binary_prop->setValue( null, null );
			$owner_prop->setValue( null, null );
			$device_prop->setValue( null, $original_device );
			$group_cache->setValue( null, array() );
			$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			$GLOBALS['wpdb']                     = $original_wpdb;
			$GLOBALS['clm_test_users']           = $original_users;
			$GLOBALS['clm_test_user_meta']       = $original_user_meta;
		}
	}
}
