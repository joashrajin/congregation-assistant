<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The phone's Field service page opens on its own group: server and app agree on how. */
final class FieldServiceOwnGroupContractTest extends TestCase {
	public function test_the_month_names_the_phones_publisher_group_and_group_labels(): void {
		$mobile = (string) file_get_contents( __DIR__ . '/../includes/Mobile.php' );
		$start  = strpos( $mobile, 'public static function field_service(' );
		$end    = strpos( $mobile, 'public static function save_field_service(', (int) $start );
		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$handler = substr( $mobile, $start, $end - $start );

		self::assertStringContainsString( "'groups'           => self::mobile_group_labels( Security::current_user_groups() ),", $handler, 'Labels cover the same groups Field_Service::list() reads.' );
		self::assertStringContainsString( "'ownParticipantId' => \$own_id,", $handler );
		self::assertStringContainsString( "'ownGroupId'       => null === \$own || '' === \$own ? null : (int) \$own,", $handler );
	}

	/**
	 * Asked for no month, the server names the latest month whose reports are due, and
	 * the phones and the iPhone/iPad web app open on the month its answer names.
	 */
	public function test_the_staff_screens_open_on_the_month_the_server_names(): void {
		$mobile  = (string) file_get_contents( __DIR__ . '/../includes/Mobile.php' );
		$start   = (int) strpos( $mobile, 'public static function field_service(' );
		$handler = substr( $mobile, $start, (int) strpos( $mobile, 'public static function save_field_service(', $start ) - $start );
		self::assertStringContainsString( "if ( ( null === \$month_input || '' === \$month_input ) && ( null === \$year_input || '' === \$year_input ) ) {", $handler );
		self::assertStringContainsString( '$latest_due = Self_Reports::latest_due_period();', $handler );
		self::assertStringContainsString( "'month'            => \$month,", $handler );
		self::assertStringContainsString( "'year'             => \$year,", $handler );

		$client = (string) file_get_contents( __DIR__ . '/../../../android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt' );
		$start  = strpos( $client, 'suspend fun latestDueFieldService(): FieldServiceMonth {' );
		self::assertIsInt( $start, 'The Android request for the opening month moved; update this contract test.' );
		$request = substr( $client, $start, 900 );
		// The app decodes the answer off the main thread (authenticatedJson); the request itself is unchanged.
		self::assertSame(
			1,
			preg_match( '/authenticatedJson\(\s*method = "GET",\s*route = "\/clm-mobile\/v1\/field-service",\s*query = FIELD_SERVICE_INCLUDE_INACTIVE,\s*decode = JsonCodec::fieldServiceMonth,\s*\)/', $request ),
			'No month: the server chooses.'
		);
		// Plugins before this one need a month and refuse with 400 clm_invalid_request (Input::integer()).
		self::assertStringContainsString( 'if (error.status != 400 || error.code != "clm_invalid_request") throw error', $request );

		$ops = (string) file_get_contents( __DIR__ . '/../assets/admin-web-ops.mjs' );
		self::assertStringContainsString( "data = await ctx.request('GET', '/field-service', fieldServiceQuery(state));", $ops );
		self::assertStringContainsString( 'const answered = answeredPeriod(data);', $ops );
		// The web app falls back on the same refusal (a page left open across a plugin rollback).
		self::assertStringContainsString( "return !!err && err.status === 400 && err.code === 'clm_invalid_request';", $ops );
	}

	/**
	 * Unreported inactive publishers are sent only to clients that label them: the server
	 * reads includeInactive, and the Android app and the iPhone/iPad web app send it.
	 */
	public function test_the_clients_that_label_inactive_publishers_ask_for_them(): void {
		$mobile  = (string) file_get_contents( __DIR__ . '/../includes/Mobile.php' );
		$start   = (int) strpos( $mobile, 'public static function field_service(' );
		$handler = substr( $mobile, $start, (int) strpos( $mobile, 'public static function save_field_service(', $start ) - $start );
		self::assertStringContainsString( 'Field_Service::list( $month, $year, $group_id, true, null, false, $inactive );', $handler );

		$client = (string) file_get_contents( __DIR__ . '/../../../android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt' );
		self::assertStringContainsString( 'private val FIELD_SERVICE_INCLUDE_INACTIVE = mapOf("includeInactive" to "1")', $client );
		self::assertStringContainsString( 'query = mapOf("month" to month.toString(), "year" to year.toString()) + FIELD_SERVICE_INCLUDE_INACTIVE,', $client );

		$ops = (string) file_get_contents( __DIR__ . '/../assets/admin-web-ops.mjs' );
		self::assertStringContainsString( "return { query: { month: String(state.month), year: String(state.year), includeInactive: '1' } };", $ops );
	}

	public function test_the_app_reads_the_same_fields(): void {
		$codec = (string) file_get_contents( __DIR__ . '/../../../android-app/app/src/main/java/za/org/congregationassistant/data/JsonCodec.kt' );
		$start = strpos( $codec, 'fun fieldServiceMonth(raw: String): FieldServiceMonth {' );
		$end   = strpos( $codec, 'fun attendanceMonth(raw: String)', (int) $start );
		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$parser = substr( $codec, $start, $end - $start );

		self::assertStringContainsString( 'json.nonBlankString("ownParticipantId")', $parser );
		self::assertStringContainsString( 'json.strictInt("ownGroupId")', $parser );
		self::assertStringContainsString( 'groups = directoryGroups(json),', $parser );
	}
}
