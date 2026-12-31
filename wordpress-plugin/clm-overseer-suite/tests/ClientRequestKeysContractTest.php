<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Mobile write routes accept only the keys they list and reject a body with any other key.
 * Android builds those bodies by hand, so a key it sends that the route does not list would
 * fail every save with HTTP 400. This checks the keys Android sends against each route's list.
 */
final class ClientRequestKeysContractTest extends TestCase {
	private string $routes;
	private string $kotlin;
	private string $field_service;
	private string $attendance;

	protected function setUp(): void {
		$plugin              = dirname( __DIR__ );
		$this->routes        = (string) file_get_contents( $plugin . '/includes/Rest/Mobile_Routes.php' );
		$this->field_service = (string) file_get_contents( $plugin . '/includes/Domain/Field_Service.php' );
		$this->attendance    = (string) file_get_contents( $plugin . '/includes/Domain/Meeting_Attendance.php' );
		$this->kotlin        = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/data/MobileApiClient.kt' );
	}

	public function test_every_key_android_sends_is_accepted_by_the_route(): void {
		$writes   = array(
			array( '/field-service', 'PUT' ),
			array( '/field-service/remind', 'POST' ),
			array( '/reports', 'PUT' ),
			array( '/territory-requests', 'POST' ),
			array( '/territory-cards/{}/complete', 'POST' ),
			array( '/participants', 'POST' ),
			array( '/participants/{}', 'PATCH' ),
			array( '/attendance', 'PUT' ),
			array( '/weeks/{}/revisions/{}/restore', 'POST' ),
			array( '/service-schedule/revisions/{}/restore', 'POST' ),
			array( '/support-roster/revisions/{}/restore', 'POST' ),
			// Notices are written straight to bytes, so NoticeBoardContractTest.kt compares them with
			// contracts/fixtures/mobile-notice-board-v1.json, whose keys AnnouncementsTest compares with the routes.
			// Those that wait for approval go the same way: NoticeProposalsContractTest.kt and NoticeProposalsTest
			// meet in mobile-notice-proposals-v1.json.
			array( '/public-talks/{}/hospitality', 'POST' ),
			array( '/public-talks/{}/details', 'PUT' ),
			array( '/public-talks/{}/delete', 'POST' ),
			array( '/public-talks', 'POST' ),
			array( '/hall-duties', 'PUT' ),
			array( '/hall-duties/fill', 'POST' ),
			array( '/connect-links', 'POST' ),
			array( '/away-dates', 'POST' ),
			array( '/away-dates/remove', 'POST' ),
			array( '/assignment-notices', 'POST' ),
			array( '/territory-servant/cards/{}/issue', 'POST' ),
			array( '/territory-servant/cards/{}/return', 'POST' ),
			array( '/territory-servant/requests/{}/approve', 'POST' ),
			array( '/my-territories/{}/return', 'POST' ),
			array( '/my-territories/requests', 'POST' ),
			array( '/pioneer-hours/{}', 'PUT' ),
			array( '/pioneer-hours/goal/{}', 'PUT' ),
			array( '/auxiliary-pioneer', 'POST' ),
		);
		$accepted = $this->accepted_keys_by_route();
		foreach ( $writes as [ $route, $verb ] ) {
			self::assertArrayHasKey( "$verb $route", $accepted, "The server route $verb $route moved; update this contract test." );
			$sent = $this->android_body_keys( $route, $verb );
			self::assertNotSame( array(), $sent, "No Android request body was found for $verb $route; update this contract test." );
			$allowed = $accepted[ "$verb $route" ];
			if ( '/attendance' === $route ) {
				// Each meeting in the list is checked against its own key list.
				self::assertSame( 1, preg_match( "/assert_exact_keys\\(\\s*\\\$item,\\s*array\\(([^)]*)\\),\\s*'attendance'/", $this->attendance, $meeting_keys ), 'The attendance meeting key list moved.' );
				preg_match_all( "/'(\\w+)'/", $meeting_keys[1], $per_meeting );
				$allowed = array_merge( $allowed, $per_meeting[1] );
			}
			if ( in_array( $route, array( '/public-talks/{}/details', '/public-talks' ), true ) ) {
				// The visiting speaker is an object with its own key list.
				$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
				self::assertSame( 1, preg_match( "/assert_all_keys\\(\\s*\\\$speaker,\\s*array\\(([^)]*)\\)/", $mobile, $speaker_keys ), 'The visiting speaker key list moved.' );
				preg_match_all( "/'(\\w+)'/", $speaker_keys[1], $per_speaker );
				$allowed = array_merge( $allowed, $per_speaker[1] );
			}
			if ( '/hall-duties' === $route ) {
				// Each week carries its Monday and one value per duty, where another
				// congregation's week is {"congregationId": n}.
				$allowed = array_merge( $allowed, array( 'weekStart', 'congregationId' ), \CLM\OverseerSuite\Domain\Hall_Duties::DUTIES );
			}
			if ( '/hall-duties/fill' === $route ) {
				// A pattern entry for another congregation is {"congregationId": n}.
				$allowed[] = 'congregationId';
			}
			if ( '/field-service' === $route ) {
				// Each report in the list is checked against its own key list.
				self::assertSame( 1, preg_match( "/assert_exact_keys\\(\\s*\\\$item,\\s*array\\(([^)]*)\\)/", $this->field_service, $report_keys ), 'The field-service report key list moved.' );
				preg_match_all( "/'(\\w+)'/", $report_keys[1], $per_report );
				$allowed = array_merge( $allowed, $per_report[1] );
			}
			self::assertSame( array(), array_values( array_diff( $sent, $allowed ) ), "Android sends keys that $verb $route does not accept." );
		}
	}

	/** @return array<string,array<int,string>> "VERB /normalised/path" => keys its body may carry. */
	private function accepted_keys_by_route(): array {
		$accepted = array();
		foreach ( explode( 'self::mobile_route(', $this->routes ) as $chunk ) {
			if ( 1 !== preg_match( "/^\\s*'(\\/[^']*)',\\s*'([A-Z]+)'/", $chunk, $route ) ) {
				continue;
			}
			if ( 1 === preg_match( "/Controller::body\\(\\s*\\\$request,\\s*Mobile::([A-Z_]+),/", $chunk, $constant ) ) {
				// A key list kept as a Mobile constant, shared with its own exact-key check.
				$names = array( 1 => constant( \CLM\OverseerSuite\Mobile::class . '::' . $constant[1] ) );
			} elseif ( 1 === preg_match( "/Controller::body\\(\\s*\\\$request,\\s*array\\(([^)]*)\\)/", $chunk, $keys ) ) {
				preg_match_all( "/'(\\w+)'/", $keys[1], $names );
				// Key lists kept as Mobile constants and joined, as for a talk or a livestream.
				preg_match_all( '/\.\.\.Mobile::([A-Z_]+)/', $keys[1], $joined );
				$names[1] = array_merge( $names[1], ...array_map( static fn( string $name ): array => constant( \CLM\OverseerSuite\Mobile::class . '::' . $name ), $joined[1] ) );
			} else {
				continue;
			}
			$path              = (string) preg_replace( '#/\\(\\?P<[^>]+>[^)]*\\)#', '/{}', $route[1] );
			$accepted[ $route[2] . ' ' . $path ] = $names[1];
		}
		return $accepted;
	}

	public function test_the_app_chooses_brother_or_sister_only_when_adding_a_publisher(): void {
		// An edit never sends gender: brother or sister is changed only in WordPress, and the
		// server refuses a change from a phone (403 gender_wordpress_only).
		self::assertSame( array( 'firstName', 'lastName', 'groupId', 'gender' ), $this->android_body_keys( '/participants', 'POST' ) );
		self::assertSame( array( 'firstName', 'lastName', 'groupId' ), $this->android_body_keys( '/participants/{}', 'PATCH' ) );
	}

	/**
	 * Plugins before 0.1.230 refuse any key but participantId (400 "Unknown field:
	 * clientType"), so the app sends a site whose list has no webCodes key exactly
	 * {participantId}, and a link keeps working there. Since 0.1.230 (the list carries
	 * webCodes) it sends {participantId, clientType} on every create, so WordPress
	 * knows it reads the kind it decides: without clientType an administrator is
	 * refused (426 administrator_needs_new_app). Both bodies must exist, and no other.
	 */
	public function test_a_connect_link_request_is_the_old_body_or_carries_client_type(): void {
		$bodies = $this->android_bodies( '/connect-links', 'POST' );
		self::assertContains( array( 'participantId' ), $bodies, 'Android sends no connect-link request that is exactly {participantId}.' );
		$with_client_type = 0;
		foreach ( $bodies as $keys ) {
			if ( array( 'participantId' ) !== $keys ) {
				self::assertEqualsCanonicalizing( array( 'participantId', 'clientType' ), $keys, 'Android sends a connect-links request that is neither the old body nor {participantId, clientType}.' );
				++$with_client_type;
			}
		}
		self::assertGreaterThan( 0, $with_client_type, 'Android sends no connect-links request with clientType.' );
	}

	/** @return array<int,string> Every key Android sends to the route, over all its request bodies. */
	private function android_body_keys( string $route, string $verb ): array {
		return array_values( array_unique( array_merge( array(), ...$this->android_bodies( $route, $verb ) ) ) );
	}

	/**
	 * The keys of each request body Android sends to the route, in the order the app names them.
	 *
	 * @return list<list<string>>
	 */
	private function android_bodies( string $route, string $verb ): array {
		$path    = implode( '\\$\\w+', array_map( static fn( string $part ): string => preg_quote( $part, '#' ), explode( '{}', $route ) ) );
		$pattern = '#method = "' . $verb . '",\\s*route = "/clm-mobile/v1' . $path . '",\\s*body = (.*?)\\.toByteArray#s';
		preg_match_all( $pattern, $this->kotlin, $matches );
		return array_map(
			static function ( string $body ): array {
				preg_match_all( '/"(\\w+)"\\s+to\\s/', $body, $keys );
				return array_values( array_unique( $keys[1] ) );
			},
			$matches[1]
		);
	}
}
