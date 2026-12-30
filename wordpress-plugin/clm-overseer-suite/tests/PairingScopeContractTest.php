<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The administrator page compares the pairing response with its own copy of the
 * scope list, in order. When Mobile::admin_scopes() gained scopes and the page
 * did not, every Coordinator pairing was thrown away as "not a safe pairing code".
 */
final class PairingScopeContractTest extends TestCase {
	private string $php;
	private string $js;

	protected function setUp(): void {
		$this->php = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		$this->js  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
	}

	public function test_page_expects_the_same_administrator_scopes_in_the_same_order_as_the_server(): void {
		preg_match_all( "/private const ([A-Z_]+)\\s*=\\s*'([^']+)';/", $this->php, $constants );
		$values = array_combine( $constants[1], $constants[2] );

		self::assertSame( 1, preg_match( '/private static function admin_scopes\\(.*?\\n\\t\\}\\n/s', $this->php, $server ), 'admin_scopes() moved; update this contract test.' );
		$body = (string) preg_replace( '/return self::GROUP_OVERSEER_DEVICE_SCOPES;/', '', $server[0] );
		preg_match_all( "/'([a-z]+(?:-[a-z]+)*:[a-z:-]+)'|self::([A-Z_]+_SCOPE)\\b/", $body, $found, PREG_SET_ORDER );
		$server_scopes = array();
		foreach ( $found as $match ) {
			$scope = '' !== ( $match[1] ?? '' ) ? $match[1] : ( $values[ $match[2] ] ?? 'UNKNOWN:' . $match[2] );
			// The page adds the linked participant's own overview separately.
			if ( 'assignments:self' !== $scope ) {
				$server_scopes[] = $scope;
			}
		}

		self::assertSame( 1, preg_match( '/function expectedMobilePairingScopes\\(.*?\\n\\t\\}\\n/s', $this->js, $client ), 'expectedMobilePairingScopes() moved; update this contract test.' );
		$after_allocated = substr( $client[0], (int) strpos( $client[0], "const caps = config.caps || {};" ) );
		preg_match_all( "/'([a-z]+(?:-[a-z]+)*:[a-z:-]+)'/", $after_allocated, $page );

		self::assertGreaterThan( 15, count( $server_scopes ), 'The server scope scan stopped finding the list.' );
		self::assertSame( $server_scopes, $page[1], 'Mobile::admin_scopes() and the admin page must list the same scopes in the same order.' );
	}

	/**
	 * The Android app validates every pairing, refresh and profile answer. Its scope-count
	 * limit was 16 while the server granted a Coordinator 19, so each administrator pairing
	 * the server accepted was discarded on the phone.
	 */
	public function test_android_accepts_every_scope_the_server_can_grant(): void {
		$kotlin = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/data/JsonCodec.kt' );
		self::assertSame( 1, preg_match( '/MAX_MOBILE_SCOPES = (\d+)/', $kotlin, $limit ), 'The Android scope limit moved; update this contract test.' );
		self::assertSame( 1, preg_match( '/KNOWN_SERVER_SCOPES = setOf\((.*?)\)/s', $kotlin, $known_block ) );
		preg_match_all( '/"([^"]+)"/', $known_block[1], $known );

		preg_match_all( "/private const ([A-Z_]+)\\s*=\\s*'([^']+)';/", $this->php, $constants );
		$values = array_combine( $constants[1], $constants[2] );
		preg_match_all( "/'([a-z]+(?:-[a-z]+)*:[a-z]+(?:-[a-z]+)*(?::[a-z]+)?)'/", $this->php, $literals );
		$all_scopes = array_values( array_unique( array_merge( $literals[1], array_filter( $values, static fn( string $v ): bool => str_contains( $v, ':' ) ) ) ) );

		self::assertGreaterThan( 15, count( $all_scopes ), 'The server scope scan stopped finding the list.' );
		self::assertLessThanOrEqual( (int) $limit[1], count( $all_scopes ), 'Android refuses a pairing answer with more scopes than its limit.' );
		foreach ( array( 'territories:manage', 'participants:write', 'emergency:read', 'support-roster:swap', 'territories:cards:read' ) as $scope ) {
			self::assertContains( $scope, $all_scopes, "The server scan should see $scope." );
			self::assertContains( $scope, $known[1], "Android must know the scope $scope." );
		}
	}

	public function test_page_expects_the_group_overseer_scopes_the_server_grants(): void {
		self::assertSame( 1, preg_match( '/GROUP_OVERSEER_DEVICE_SCOPES\\s*=\\s*array\\((.*?)\\);/s', $this->php, $server ) );
		preg_match_all( "/'([^']+)'/", $server[1], $server_scopes );

		self::assertSame( 1, preg_match( '/if \\(mobilePairingIsTerritoryOnly\\(\\)\\) \\{(.*?)\\n\\t\\t\\}/s', $this->js, $client ), 'The territory-only branch moved; update this contract test.' );
		preg_match_all( "/'([^']+)'/", $client[1], $page );

		self::assertSame( $server_scopes[1], $page[1], 'The territory-only Group Overseer scopes must match.' );
	}

	/**
	 * A Group Overseer who coordinates public talks gets a schedule-reading phone
	 * with his groups' cards but no territory management, on the server and in
	 * the page's copy alike; the page's territory-only test names the same duty.
	 */
	public function test_page_and_server_agree_which_group_overseer_phones_read_the_schedule(): void {
		self::assertSame( 1, preg_match( '/private static function group_overseer_phone_is_territory_only\\(.*?\\n\\t\\}\\n/s', $this->php, $server ), 'group_overseer_phone_is_territory_only() moved; update this contract test.' );
		self::assertStringContainsString( 'Special_Assignments::TERRITORY_SERVANT', $server[0] );
		self::assertStringContainsString( 'Special_Assignments::TALK_COORDINATOR', $server[0] );
		self::assertSame( 1, preg_match( '/function mobilePairingIsTerritoryOnly\\(\\) \\{(.*?)\\n\\t\\}/s', $this->js, $page ), 'mobilePairingIsTerritoryOnly() moved; update this contract test.' );
		self::assertStringContainsString( "mobileTerritoryPairingAccess() === 'allocated'", $page[1] );
		self::assertStringContainsString( "!mobileSpecialAssignments().includes('public_talk_coordinator')", $page[1] );

		// The server leaves territory management off a Group Overseer's schedule phone ...
		self::assertSame( 1, preg_match( '/private static function admin_scopes\\(.*?\\n\\t\\}\\n/s', $this->php, $scopes ) );
		self::assertStringContainsString( "if ( ! \$group_overseer ) {\n\t\t\t\t\$scopes[] = self::TERRITORY_MANAGE_SCOPE;", $scopes[0] );
		// ... and so does the page.
		self::assertStringContainsString( "if (territoryAccess === 'all' || territoryAccess === 'allocated') {", $this->js );
		self::assertStringContainsString( "if (territoryAccess === 'all') scopes.push('territories:manage');", $this->js );
	}

	/** Since 0.1.221 a participant web app reads the read-only schedule; the pairing notices must say so. */
	public function test_participant_web_pairing_notices_say_it_reads_the_schedule(): void {
		self::assertStringNotContainsString( 'It cannot read the congregation schedule', $this->js );
		self::assertStringNotContainsString( 'The participant web app shows only the linked participant’s assignment overview.', $this->js );
		self::assertStringNotContainsString( 'This participant-only web app can show the linked person’s assignment overview. It has', $this->js );
		self::assertStringContainsString( "'The participant web app can read the minimized congregation schedule (read-only) and only this participant’s own assignments. It cannot make changes.'", $this->js );
		self::assertStringContainsString( 'This participant-only web app can show the linked person’s assignment overview and the minimized congregation schedule (read-only).', $this->js );
		self::assertStringContainsString( 'Participant apps are read-only. They show the minimized congregation schedule and only the linked participant’s own assignments.', $this->js );
	}
}
