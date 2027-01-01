<?php
/**
 * Every route the monthly report reminders (plugin 0.1.289) and the
 * publishers' own territory cards (plugin 0.1.290) added or changed, answered
 * the way WordPress answers a client.
 *
 * Each request is the exact text a client sends (the shared fixtures, and the
 * bodies MobileApiClient.kt, participant-web-core-v1.mjs, admin-web-app.mjs
 * and admin-app.js build), signed as the apps sign it, and goes through the
 * registered route: its pattern, its permission callback, its scopes,
 * Controller::body() and the handler that writes binary answers. Each route
 * is also asked by somebody who may not use it.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Domain\Territory_Map_Cards;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RestRouteHarness.php';
require_once __DIR__ . '/PublisherTerritoriesTest.php';
require_once __DIR__ . '/SelfReportsTest.php';
require_once __DIR__ . '/WebPushTest.php';

/** The settings table, for saving and reading the congregation's choices. */
final class RouteEndToEndSettingsWpdb {
	public string $prefix     = 'wp_';
	public string $users      = 'wp_users';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var array<string,array{setting_key:string,setting_value:string,is_encrypted:int}> */
	public array $rows = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'settings_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, mixed $output = null ): ?array {
		unset( $output );
		$statement = $this->prepared[ $token ] ?? null;
		if ( null === $statement || ! str_ends_with( (string) ( $statement['args'][0] ?? '' ), 'clm_settings' ) ) {
			return null;
		}
		return $this->rows[ (string) ( $statement['args'][1] ?? '' ) ] ?? null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, mixed $output = null ): array {
		unset( $output );
		$statement = $this->prepared[ $token ] ?? null;
		if ( null === $statement || ! str_contains( $statement['query'], 'SELECT setting_key, setting_value, is_encrypted FROM %i' ) ) {
			return array();
		}
		return array_values( array_intersect_key( $this->rows, array_flip( array_map( 'strval', array_slice( $statement['args'], 1 ) ) ) ) );
	}

	public function get_var( string $token ): mixed {
		unset( $token );
		return null;
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		unset( $token );
		return array();
	}

	public function query( string $token ): int|bool {
		$statement = $this->prepared[ $token ] ?? null;
		if ( null !== $statement && str_contains( $statement['query'], 'INSERT INTO %i (setting_key, setting_value, is_encrypted' ) ) {
			[ , $key, $value, $encrypted ] = $statement['args'];
			$this->rows[ (string) $key ]   = array(
				'setting_key'   => (string) $key,
				'setting_value' => (string) $value,
				'is_encrypted'  => (int) $encrypted,
			);
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int {
		unset( $format );
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			$this->audits[] = $data;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int {
		unset( $table, $data, $where, $format, $where_format );
		return 1;
	}
}

final class ReminderAndTerritoryRoutesEndToEndTest extends TestCase {
	private const MOBILE      = '/clm-mobile/v1';
	private const CONSOLE     = '/clm/v1';
	private const COORDINATOR = 975201;
	private const SECRETARY   = 975202;
	private const SERVICE     = 975203;

	/** @var array<string,mixed> */
	private array $globals = array();
	private mixed $previousWpdb;
	/** @var array<string,mixed> */
	private array $territoryFixture;
	/** @var array<string,mixed> */
	private array $servantFixture;

	protected function setUp(): void {
		parent::setUp();
		$this->previousWpdb = $GLOBALS['wpdb'] ?? null;
		foreach ( array( 'clm_test_current_user_id', 'clm_test_users', 'clm_test_ssl', 'clm_test_now', 'clm_test_timezone', 'clm_test_options', 'clm_test_session_token', 'clm_test_sessions', 'clm_test_user_can_overrides', 'clm_test_registered_rest_routes', 'clm_test_transients', 'clm_test_congregation_profile', 'clm_test_user_meta', 'clm_test_uuid_counter' ) as $name ) {
			$this->globals[ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_timezone']        = 'Africa/Johannesburg';
		$GLOBALS['clm_test_now']             = '2030-04-10 10:00:00';
		// Every new record gets its own id.
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$_SERVER['REMOTE_ADDR']           = '192.0.2.77';
		$fixtures                            = dirname( __DIR__, 3 ) . '/contracts/fixtures/';
		$this->territoryFixture              = json_decode( (string) file_get_contents( $fixtures . 'mobile-personal-territories-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
		$this->servantFixture                = json_decode( (string) file_get_contents( $fixtures . 'mobile-territory-servant-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
		foreach (
			array(
				self::COORDINATOR => Capabilities::ROLE_COORDINATOR,
				self::SECRETARY   => Capabilities::ROLE_SECRETARY,
				self::SERVICE     => Capabilities::ROLE_SERVICE_OVERSEER,
			) as $user_id => $role
		) {
			$caps = array( $role => true );
			foreach ( Capabilities::all() as $capability ) {
				$caps[ $capability ] = in_array( $capability, Capabilities::role_defaults( $role ), true );
			}
			$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array( $role ), $caps );
		}
		$this->forgetRequestState();
		RestRouteHarness::register();
	}

	protected function tearDown(): void {
		$this->forgetRequestState();
		$GLOBALS['wpdb'] = $this->previousWpdb;
		foreach ( $this->globals as $name => [ $had, $value ] ) {
			if ( $had ) {
				$GLOBALS[ $name ] = $value;
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tearDown();
	}

	/** Nothing a previous request left behind may answer the next one. */
	private function forgetRequestState(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		( new ReflectionProperty( Mobile::class, 'binary_response' ) )->setValue( null, null );
		( new ReflectionProperty( Mobile::class, 'binary_response_owner' ) )->setValue( null, null );
		( new ReflectionProperty( Territories::class, 'device_servant' ) )->setValue( null, null );
		Special_Assignments::clear_cache();
		Congregation_Profile::reset();
		$cache  = new ReflectionProperty( Access::class, 'group_cache' );
		$groups = (array) $cache->getValue();
		unset( $groups[ self::COORDINATOR ], $groups[ self::SECRETARY ], $groups[ self::SERVICE ] );
		$cache->setValue( null, $groups );
	}

	/* ------------------------------------------------------------------
	 * Publishers' own territory cards: /my-territories
	 * ---------------------------------------------------------------- */

	public function test_a_publisher_reads_the_list_the_card_and_the_map_picture_and_returns_the_card(): void {
		$db    = $this->territoryWorld();
		$phone = $this->publisherPhone( $db, 'p-pub1' );
		$this->giveCard( $db, 'terr-1', 'p-pub1', '2030-01-05' );
		$db->inner->requests['req-1'] = $this->openRequest( 'req-1', 'p-pub1', 'Near home' );

		$list = $this->get( $phone, '/my-territories' );
		self::assertSame( 200, $list->status, $list->errorMessage );
		$this->assertSameShape( $this->territoryFixture['list'], $list->json, 'list' );
		self::assertSame( 'terr-1', $list->json['cards'][0]['territoryId'] );
		self::assertSame( 95, $list->json['cards'][0]['daysOut'] );
		self::assertSame( 'private, no-store, max-age=0', $list->headers['Cache-Control'] );

		$card = $this->get( $phone, '/my-territories/terr-1' );
		self::assertSame( 200, $card->status, $card->errorMessage );
		$this->assertSameShape( $this->territoryFixture['card'], $card->json, 'card' );
		self::assertTrue( $card->json['hasPreview'] );
		self::assertSame( array( 'revision', 'byteSize', 'width', 'height', 'capturedAt' ), array_keys( $card->json['mapCard'] ) );

		// The picture is written as bytes by the handler WordPress runs before it serves JSON.
		$picture = $this->get( $phone, '/my-territories/terr-1/preview' );
		self::assertSame( 200, $picture->status, $picture->errorMessage );
		self::assertSame( hash( 'sha256', $this->jpeg() ), hash( 'sha256', $picture->bytes ), 'The saved picture is served byte for byte.' );
		self::assertNull( $picture->json );
		self::assertSame( 'image/jpeg', $picture->headers['Content-Type'] );
		self::assertSame( (string) strlen( $this->jpeg() ), $picture->headers['Content-Length'] );
		self::assertSame( $card->json['mapCard']['revision'], $picture->headers['X-CLM-Territory-Revision'] );
		self::assertSame( 'nosniff', $picture->headers['X-Content-Type-Options'] );
		self::assertStringContainsString( 'no-store', $picture->headers['Cache-Control'] );

		$returned = $this->post( $phone, '/my-territories/terr-1/return', $this->territoryFixture['returnRequestBody'] );
		self::assertSame( 200, $returned->status, $returned->errorMessage );
		$this->assertSameShape( $this->territoryFixture['returned'], $returned->json, 'returned' );
		self::assertSame( '2030-04-10', $returned->json['assignment']['dateCompleted'] );

		// Returned: the card is no longer the publisher's to read.
		self::assertSame( array(), $this->get( $phone, '/my-territories' )->json['cards'] );
		$this->assertRefused( 404, 'clm_not_found', $this->get( $phone, '/my-territories/terr-1' ) );
		$this->assertRefused( 404, 'clm_not_found', $this->get( $phone, '/my-territories/terr-1/preview' ) );
		$this->assertRefused( 404, 'clm_not_found', $this->post( $phone, '/my-territories/terr-1/return', $this->territoryFixture['returnRequestBody'] ) );
	}

	public function test_the_audit_log_does_not_keep_which_publisher_used_a_personal_territory(): void {
		$db    = $this->territoryWorld();
		$phone = $this->publisherPhone( $db, 'p-pub1' );
		$this->giveCard( $db, 'terr-1', 'p-pub1', '2030-01-05' );
		self::assertSame( 200, $this->get( $phone, '/my-territories' )->status );
		self::assertSame( 200, $this->get( $phone, '/my-territories/terr-1' )->status );
		self::assertSame( 200, $this->get( $phone, '/my-territories/terr-1/preview' )->status );
		self::assertSame( 200, $this->post( $phone, '/my-territories/terr-1/return', $this->territoryFixture['returnRequestBody'] )->status );
		self::assertSame( 201, $this->post( $phone, '/my-territories/requests', array() )->status );

		// These five pass participantId, which the audit allowlist drops: only the phone is kept.
		$kept = array();
		foreach ( $db->audits as $audit ) {
			if ( 1 === preg_match( '/publisher_territories|territory\.publisher/', $audit['action_name'] ) ) {
				$kept[ $audit['action_name'] ] = array_keys( json_decode( (string) $audit['metadata'], true ) );
			}
		}
		self::assertSame(
			array(
				'mobile.publisher_territories.list'    => array( 'deviceId', 'card_count' ),
				'mobile.publisher_territories.card'    => array( 'deviceId', 'available' ),
				'mobile.publisher_territories.preview' => array( 'deviceId', 'byte_size', 'revision' ),
				'territory.publisher.return'           => array( 'deviceId' ),
				'territory.publisher.request.create'   => array( 'deviceId' ),
			),
			$kept
		);
	}

	public function test_the_web_app_uses_the_same_routes_with_its_own_scope(): void {
		$db  = $this->territoryWorld();
		$web = $this->publisherPhone( $db, 'p-pub1', 'web' );
		$this->giveCard( $db, 'terr-1', 'p-pub1', '2030-01-05' );

		self::assertSame( 200, $this->get( $web, '/my-territories' )->status );
		self::assertSame( 200, $this->get( $web, '/my-territories/terr-1' )->status );
		self::assertSame( hash( 'sha256', $this->jpeg() ), hash( 'sha256', $this->get( $web, '/my-territories/terr-1/preview' )->bytes ) );
		// territoryReturnBody() and personalTerritoryRequestBody() in participant-web-core-v1.mjs.
		self::assertSame( 200, $this->post( $web, '/my-territories/terr-1/return', array( 'dateCompleted' => '2030-04-10' ) )->status );
		self::assertSame( 201, $this->post( $web, '/my-territories/requests', array() )->status );

		// A page that is not the web app's own origin is not the web app.
		$foreign = RestRouteHarness::signed( $web, 'GET', self::MOBILE . '/my-territories' );
		$foreign->set_header( 'sec-fetch-site', 'cross-site' );
		$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( $foreign ) );
	}

	public function test_a_request_without_a_note_is_the_empty_object_every_client_sends(): void {
		$db    = $this->territoryWorld();
		$phone = $this->publisherPhone( $db, 'p-pub1' );
		$this->giveCard( $db, 'terr-1', 'p-pub2', '2030-04-01' );

		// MobileApiClient.requestPersonalTerritory(null) and personalTerritoryRequestBody({}) both send {}.
		$request = RestRouteHarness::signed( $phone, 'POST', self::MOBILE . '/my-territories/requests', '{}' );
		$created = RestRouteHarness::dispatch( $request );
		self::assertSame( 201, $created->status, $created->errorMessage );
		$this->assertSameShape( $this->territoryFixture['requested'], array( 'request' => array( 'note' => 'x' ) + $created->json['request'] ), 'requested' );
		self::assertNull( $created->json['request']['note'] );
		self::assertSame( 'p-pub1', $created->json['request']['participantId'] );
		self::assertSame( 'open', $created->json['request']['status'] );

		// One open request each: the second is refused, with or without a note.
		$this->assertRefused( 409, 'clm_request_exists', $this->post( $phone, '/my-territories/requests', $this->territoryFixture['requestBody'] ) );

		// With a note, as the fixture has it.
		$other = $this->publisherPhone( $db, 'p-pub2' );
		$noted = $this->post( $other, '/my-territories/requests', $this->territoryFixture['requestBody'] );
		self::assertSame( 201, $noted->status, $noted->errorMessage );
		$this->assertSameShape( $this->territoryFixture['requested'], $noted->json, 'requested with a note' );
		self::assertSame( 'Near home', $noted->json['request']['note'] );

		// A return without a date means today, so its empty object is valid as well.
		self::assertSame( 200, RestRouteHarness::dispatch( RestRouteHarness::signed( $other, 'POST', self::MOBILE . '/my-territories/terr-1/return', '{}' ) )->status );
	}

	public function test_a_body_that_is_not_what_the_route_takes_is_refused_before_anything_is_saved(): void {
		$db    = $this->territoryWorld();
		$phone = $this->publisherPhone( $db, 'p-pub1' );
		$this->giveCard( $db, 'terr-1', 'p-pub1', '2030-01-05' );
		$path = self::MOBILE . '/my-territories/requests';

		foreach (
			array(
				'a list'           => array( '[]', 400, 'clm_invalid_request' ),
				'a list of things' => array( '["note"]', 400, 'clm_invalid_request' ),
				'a bare value'     => array( '"note"', 400, 'clm_invalid_request' ),
				'broken JSON'      => array( '{', 400, 'clm_invalid_request' ),
				'an unknown field' => array( '{"territoryId":"terr-1"}', 400, 'clm_invalid_request' ),
				'no body at all'   => array( '', 413, 'clm_too_large' ),
			) as $case => [ $body, $status, $code ]
		) {
			$request = RestRouteHarness::signed( $phone, 'POST', $path, $body );
			$request->set_header( 'content-type', 'application/json' );
			$this->assertRefused( $status, $code, RestRouteHarness::dispatch( $request ), $case );
		}
		$form = RestRouteHarness::signed( $phone, 'POST', $path, '{}' );
		$form->set_header( 'content-type', 'text/plain' );
		$this->assertRefused( 415, 'clm_unsupported_media_type', RestRouteHarness::dispatch( $form ) );
		self::assertSame( array(), $db->inner->requests );

		// Routes with a field they need still refuse the empty object.
		$servant = $this->publisherPhone( $db, 'p-servant' );
		$this->assertRefused( 400, 'clm_invalid_request', RestRouteHarness::dispatch( RestRouteHarness::signed( $servant, 'POST', self::MOBILE . '/territory-servant/cards/terr-1/return', '{}' ) ) );
		$this->assertRefused( 400, 'clm_invalid_request', RestRouteHarness::dispatch( RestRouteHarness::signed( $servant, 'POST', self::MOBILE . '/territory-servant/cards/terr-2/issue', '{}' ) ) );
		self::assertNull( $db->inner->assignments[ array_key_first( $db->inner->assignments ) ]['date_completed'] );
	}

	public function test_nobody_else_reads_or_returns_a_publishers_card(): void {
		$db     = $this->territoryWorld();
		$holder = $this->publisherPhone( $db, 'p-pub1' );
		$other  = $this->publisherPhone( $db, 'p-pub2' );
		$routes = array(
			array( 'GET', '/my-territories', null ),
			array( 'GET', '/my-territories/terr-1', null ),
			array( 'GET', '/my-territories/terr-1/preview', null ),
			array( 'POST', '/my-territories/terr-1/return', $this->territoryFixture['returnRequestBody'] ),
			array( 'POST', '/my-territories/requests', array() ),
		);

		// Until a card has been given to a publisher, the routes are off for everyone.
		foreach ( $routes as [ $method, $path, $body ] ) {
			$this->assertRefused( 403, 'clm_personal_territories_off', $this->send( $holder, $method, $path, $body ), "$method $path while off" );
		}
		$this->giveCard( $db, 'terr-1', 'p-pub1', '2030-01-05' );

		// Another publisher: an empty list, and no such card.
		$list = $this->get( $other, '/my-territories' );
		self::assertSame( 200, $list->status );
		self::assertSame( array(), $list->json['cards'] );
		$this->assertRefused( 404, 'clm_not_found', $this->get( $other, '/my-territories/terr-1' ) );
		$picture = $this->get( $other, '/my-territories/terr-1/preview' );
		$this->assertRefused( 404, 'clm_not_found', $picture );
		self::assertSame( '', $picture->bytes );
		$this->assertRefused( 404, 'clm_not_found', $this->post( $other, '/my-territories/terr-1/return', $this->territoryFixture['returnRequestBody'] ) );
		self::assertNull( $db->inner->assignments[ array_key_first( $db->inner->assignments ) ]['date_completed'] );

		// Nobody at all, a wrong signature, and a publisher who has left.
		foreach ( $routes as [ $method, $path, $body ] ) {
			$text     = null === $body ? null : $this->canonical( $body );
			$unsigned = RestRouteHarness::request( $method, self::MOBILE . $path, $text );
			$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( $unsigned ), "unsigned $method $path" );
			$forged = RestRouteHarness::signed( $holder, $method, self::MOBILE . $path, $text );
			$forged->set_header( 'x-clm-device-id', $other->id );
			$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( $forged ), "forged $method $path" );
		}
		$db->currentPublishers = array_values( array_diff( $db->currentPublishers, array( 'p-pub1' ) ) );
		foreach ( $routes as [ $method, $path, $body ] ) {
			$this->assertRefused( 401, 'clm_mobile_auth_failed', $this->send( $holder, $method, $path, $body ), "departed $method $path" );
		}
	}

	public function test_me_offers_personal_territories_once_a_card_has_been_given_to_a_publisher(): void {
		$db    = $this->territoryWorld();
		$phone = $this->publisherPhone( $db, 'p-pub1' );
		$me    = $this->get( $phone, '/me' );
		self::assertSame( 200, $me->status, $me->errorMessage );
		self::assertArrayNotHasKey( 'personalTerritories', $me->json );

		$this->giveCard( $db, 'terr-1', 'p-pub2', '2030-04-01' );
		$me = $this->get( $phone, '/me' );
		self::assertSame( 200, $me->status, $me->errorMessage );
		self::assertTrue( $me->json['personalTerritories'] );
		$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( RestRouteHarness::request( 'GET', self::MOBILE . '/me' ) ) );
	}

	/* ------------------------------------------------------------------
	 * The territory servant's tools, for a publisher's card
	 * ---------------------------------------------------------------- */

	public function test_a_servant_gives_a_card_to_a_publisher_answers_their_request_and_takes_a_card_back(): void {
		$db      = $this->territoryWorld();
		$servant = $this->publisherPhone( $db, 'p-servant' );
		$plain   = $this->publisherPhone( $db, 'p-pub2' );

		// territoryIssueBody() / giveOutTerritoryCard(): a publisher is named by participantId.
		$issue  = array(
			'assigneeType'  => 'publisher',
			'participantId' => 'p-pub1',
			'dateAssigned'  => '2030-04-10',
		);
		$issued = $this->post( $servant, '/territory-servant/cards/terr-1/issue', $issue );
		self::assertSame( 200, $issued->status, $issued->errorMessage );
		self::assertSame( array( 'assignment' ), array_keys( $issued->json ) );
		foreach ( array_keys( $this->servantFixture['issueResponse']['assignment'] ) as $key ) {
			self::assertArrayHasKey( $key, $issued->json['assignment'], $key );
		}
		self::assertSame( 'terr-1', $issued->json['assignment']['territoryId'] );
		self::assertSame( 'Sam Publisher', $issued->json['assignment']['overseerName'] );
		// Only an app that knows publishers' cards can send this, so it is answered as given.
		self::assertSame( 'publisher', $issued->json['assignment']['assigneeType'] );
		$this->assertRefused( 403, 'clm_territory_servant_required', $this->post( $plain, '/territory-servant/cards/terr-2/issue', array( 'participantId' => 'p-pub2' ) + $issue ) );
		$this->assertRefused( 409, 'clm_slot_conflict', $this->post( $servant, '/territory-servant/cards/terr-1/issue', $issue ) );

		// The tools list the publishers a card can go to.
		$state = $this->get( $servant, '/territory-servant' );
		self::assertSame( 200, $state->status, $state->errorMessage );
		self::assertTrue( $state->json['isTerritoryServant'] );
		foreach ( array_keys( $this->servantFixture['servant'] ) as $key ) {
			self::assertArrayHasKey( $key, $state->json, $key );
		}
		$this->assertSameShape( $this->territoryFixture['publishers'], $state->json['publishers'], 'publishers' );
		self::assertContains( 'p-pub1', array_column( $state->json['publishers'], 'id' ) );
		self::assertSame( 'overseer', $this->cardState( $state->json, 'terr-1' )['holder']['type'] );
		self::assertSame( 'Sam Publisher', $this->cardState( $state->json, 'terr-1' )['holder']['name'] );
		// Anyone else is told they are not a territory servant, and nobody is told nothing.
		$not = $this->get( $plain, '/territory-servant' );
		self::assertSame( $this->servantFixture['notServant'], $not->json );
		$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( RestRouteHarness::request( 'GET', self::MOBILE . '/territory-servant' ) ) );

		// The publisher asks for another card, without a note; the servant answers with a free one.
		$asked = RestRouteHarness::dispatch( RestRouteHarness::signed( $plain, 'POST', self::MOBILE . '/my-territories/requests', '{}' ) );
		self::assertSame( 201, $asked->status, $asked->errorMessage );
		$request_id = (string) $asked->json['request']['id'];
		$state      = $this->get( $servant, '/territory-servant' );
		$listed     = array_values( array_filter( $state->json['requests'], static fn ( array $row ): bool => $row['id'] === $request_id ) );
		self::assertCount( 1, $listed );
		self::assertSame( 'p-pub2', $listed[0]['participantId'] );
		self::assertSame( 'Other Publisher', $listed[0]['requesterName'] );

		// territoryApproveBody() / approveTerritoryRequestAsServant() for a request that names no card.
		$approve = array(
			'assigneeType'  => 'publisher',
			'participantId' => 'p-pub2',
			'dateAssigned'  => '2030-04-10',
			'territoryId'   => 'terr-2',
		);
		$this->assertRefused( 403, 'clm_territory_servant_required', $this->post( $plain, "/territory-servant/requests/$request_id/approve", $approve ) );
		$this->assertRefused( 422, 'clm_request_for_publisher', $this->post( $servant, "/territory-servant/requests/$request_id/approve", array( 'participantId' => 'p-pub1' ) + $approve ) );
		$approved = $this->post( $servant, "/territory-servant/requests/$request_id/approve", $approve );
		self::assertSame( 200, $approved->status, $approved->errorMessage );
		self::assertSame( 'terr-2', $approved->json['assignment']['territoryId'] );
		// Approving and taking back are also done by apps installed before this version,
		// which refuse a holder type they do not know: they are told a named overseer.
		self::assertSame( 'overseer', $approved->json['assignment']['assigneeType'] );
		self::assertSame( 'Other Publisher', $approved->json['assignment']['overseerName'] );
		self::assertSame( 'approved', $db->inner->requests[ $request_id ]['status'] );
		$this->assertRefused( 409, 'clm_request_not_open', $this->post( $servant, "/territory-servant/requests/$request_id/approve", $approve ) );
		self::assertSame( array( 'terr-2' ), array_column( $this->get( $plain, '/my-territories' )->json['cards'], 'territoryId' ) );

		// territoryReturnBody(): the servant takes the first card back.
		$this->assertRefused( 403, 'clm_territory_servant_required', $this->post( $plain, '/territory-servant/cards/terr-1/return', $this->servantFixture['returnRequest'] ) );
		$returned = $this->post( $servant, '/territory-servant/cards/terr-1/return', array( 'dateCompleted' => '2030-04-10' ) );
		self::assertSame( 200, $returned->status, $returned->errorMessage );
		self::assertSame( '2030-04-10', $returned->json['assignment']['dateCompleted'] );
		self::assertSame( 'overseer', $returned->json['assignment']['assigneeType'] );
		$this->assertRefused( 409, 'clm_territory_not_issued', $this->post( $servant, '/territory-servant/cards/terr-1/return', array( 'dateCompleted' => '2030-04-10' ) ) );
	}

	public function test_a_servant_declines_a_publishers_own_request_and_the_publisher_may_ask_again(): void {
		$db      = $this->territoryWorld();
		$servant = $this->publisherPhone( $db, 'p-servant' );
		$plain   = $this->publisherPhone( $db, 'p-pub2' );
		$this->giveCard( $db, 'terr-1', 'p-pub1', '2030-01-05' );

		$asked = RestRouteHarness::dispatch( RestRouteHarness::signed( $plain, 'POST', self::MOBILE . '/my-territories/requests', '{}' ) );
		self::assertSame( 201, $asked->status, $asked->errorMessage );
		$request_id = (string) $asked->json['request']['id'];
		$path       = "/territory-servant/requests/$request_id/decline";

		// declineTerritoryRequestAsServant() sends no body. Only a territory servant declines.
		$this->assertRefused( 403, 'clm_territory_servant_required', $this->send( $plain, 'POST', $path, null ) );
		$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( RestRouteHarness::request( 'POST', self::MOBILE . $path ) ) );
		self::assertSame( 'open', $db->inner->requests[ $request_id ]['status'] );

		// The servant's phone has no WordPress account; the decline and its audit are still saved.
		$declined = $this->send( $servant, 'POST', $path, null );
		self::assertSame( 200, $declined->status, $declined->errorMessage );
		self::assertSame( array( 'request' ), array_keys( $declined->json ) );
		foreach ( array_keys( $this->servantFixture['declineResponse']['request'] ) as $key ) {
			self::assertArrayHasKey( $key, $declined->json['request'], $key );
		}
		self::assertSame( $request_id, $declined->json['request']['id'] );
		self::assertSame( 'declined', $declined->json['request']['status'] );
		self::assertSame( 'p-pub2', $declined->json['request']['participantId'] );
		self::assertSame( 'Other Publisher', $declined->json['request']['requesterName'] );
		self::assertSame( 'declined', $db->inner->requests[ $request_id ]['status'] );
		self::assertSame( array(), array_filter( $db->inner->assignments, static fn ( array $row ): bool => 'p-pub2' === ( $row['participant_id'] ?? null ) ), 'A declined request gives no card.' );
		$this->assertRefused( 409, 'clm_request_not_open', $this->send( $servant, 'POST', $path, null ) );
		$this->assertRefused( 404, 'clm_not_found', $this->send( $servant, 'POST', '/territory-servant/requests/req-missing/decline', null ) );

		// The publisher sees the answer, and may ask again.
		$list = $this->get( $plain, '/my-territories' );
		self::assertSame( 200, $list->status, $list->errorMessage );
		self::assertSame( array(), array_values( array_filter( $list->json['requests'], static fn ( array $row ): bool => 'open' === $row['status'] ) ) );
		$again = RestRouteHarness::dispatch( RestRouteHarness::signed( $plain, 'POST', self::MOBILE . '/my-territories/requests', '{}' ) );
		self::assertSame( 201, $again->status, $again->errorMessage );
		self::assertNotSame( $request_id, $again->json['request']['id'] );
	}

	public function test_an_administrator_phone_declines_requests_and_asks_for_its_group_beside_a_publishers_own_request(): void {
		$db = $this->territoryWorld();
		$this->giveCard( $db, 'terr-1', 'p-pub1', '2030-01-05' );
		$admin = RestRouteHarness::connect(
			$db,
			'device-admin-decline',
			array(
				'mode'       => 'admin',
				'wp_user_id' => self::SERVICE,
				'scopes'     => 'schedule:read service-schedule:candidates service-schedule:swap field-service:read field-service:write territories:cards:read territories:request territories:complete territories:manage',
			)
		);
		$phone = $this->publisherPhone( $db, 'p-pub2' );

		// A publisher of Group 1 has an open request of their own.
		$asked = RestRouteHarness::dispatch( RestRouteHarness::signed( $phone, 'POST', self::MOBILE . '/my-territories/requests', '{}' ) );
		self::assertSame( 201, $asked->status, $asked->errorMessage );
		$personal = (string) $asked->json['request']['id'];

		// MobileApiClient.requestTerritory(): the group still asks for "any card" of its own.
		$ask     = array(
			'groupId' => 1,
			'note'    => 'For the Saturday group',
		);
		$created = $this->post( $admin, '/territory-requests', $ask );
		self::assertSame( 201, $created->status, $created->errorMessage );
		self::assertSame( array( 'request' ), array_keys( $created->json ) );
		$group_request = (string) $created->json['request']['id'];
		self::assertSame( 'open', $created->json['request']['status'] );
		self::assertSame( 1, $created->json['request']['groupId'] );
		self::assertArrayNotHasKey( 'participantId', $created->json['request'] );
		self::assertArrayNotHasKey( 'requesterName', $created->json['request'] );
		self::assertNull( $db->inner->requests[ $group_request ]['participant_id'] ?? null );
		// One open request for the group itself, as before.
		$this->assertRefused( 409, 'clm_duplicate_request', $this->post( $admin, '/territory-requests', $ask ) );
		// The group's list is the group's, and the publisher still has one open request.
		self::assertSame( array( $group_request ), array_column( $this->get( $admin, '/territory-requests' )->json['requests'], 'id' ) );
		$this->assertRefused( 409, 'clm_request_exists', $this->post( $phone, '/my-territories/requests', array() ) );
		$this->assertRefused( 403, 'clm_mobile_scope_forbidden', $this->post( $phone, '/territory-requests', $ask ) );

		// MobileApiClient.declineTerritoryRequest() sends no body: a publisher's request and a group's.
		foreach ( array( $personal, $group_request ) as $id ) {
			$this->assertRefused( 403, 'clm_mobile_scope_forbidden', $this->send( $phone, 'POST', "/territory-requests/$id/decline", null ), $id );
			$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( RestRouteHarness::request( 'POST', self::MOBILE . "/territory-requests/$id/decline" ) ), $id );
			self::assertSame( 'open', $db->inner->requests[ $id ]['status'] );
			$declined = $this->send( $admin, 'POST', "/territory-requests/$id/decline", null );
			self::assertSame( 200, $declined->status, $declined->errorMessage );
			self::assertSame( array( 'request' ), array_keys( $declined->json ) );
			self::assertSame( $id, $declined->json['request']['id'] );
			self::assertSame( 'declined', $declined->json['request']['status'] );
			self::assertSame( 'declined', $db->inner->requests[ $id ]['status'] );
			$this->assertRefused( 409, 'clm_request_not_open', $this->send( $admin, 'POST', "/territory-requests/$id/decline", null ), $id );
		}

		// Both may ask again.
		self::assertSame( 201, $this->post( $admin, '/territory-requests', $ask )->status );
		self::assertSame( 201, $this->post( $phone, '/my-territories/requests', array() )->status );
	}

	public function test_an_administrator_phone_sees_its_own_cards_and_answers_only_a_groups_requests(): void {
		$db = $this->territoryWorld();
		$this->giveCard( $db, 'terr-1', 'p-pub1', '2030-01-05' );
		// The Service Overseer's phone, linked to the publisher Sam Publisher.
		$db->links[ self::SERVICE ] = array(
			'participant_id' => 'p-pub1',
			'group_id'       => 1,
			'first_name'     => 'Sam',
			'last_name'      => 'Publisher',
		);
		$scopes                     = 'service-schedule:candidates service-schedule:swap field-service:read field-service:write territories:cards:read territories:request territories:complete territories:manage';
		$linked                     = RestRouteHarness::connect(
			$db,
			'device-admin-linked',
			array(
				'mode'           => 'admin',
				'wp_user_id'     => self::SERVICE,
				'participant_id' => 'p-pub1',
				'scopes'         => 'schedule:read assignments:self ' . $scopes,
			)
		);

		// The person's own cards, on the routes every connection uses.
		$list = $this->get( $linked, '/my-territories' );
		self::assertSame( 200, $list->status, $list->errorMessage );
		$this->assertSameShape( array( 'requests' => array() ) + $this->territoryFixture['list'], $list->json, 'list' );
		self::assertSame( array( 'terr-1' ), array_column( $list->json['cards'], 'territoryId' ) );
		self::assertSame( hash( 'sha256', $this->jpeg() ), hash( 'sha256', $this->get( $linked, '/my-territories/terr-1/preview' )->bytes ) );
		$asked = RestRouteHarness::dispatch( RestRouteHarness::signed( $linked, 'POST', self::MOBILE . '/my-territories/requests', '{}' ) );
		self::assertSame( 201, $asked->status, $asked->errorMessage );
		$personal = (string) $asked->json['request']['id'];

		// The group's own request for the free card, beside the publisher's.
		$db->inner->requests['req-group'] = array_merge(
			$this->openRequest( 'req-group', 'p-pub1', null ),
			array(
				'participant_id' => null,
				'territory_id'   => 'terr-2',
			)
		);
		$requests                         = $this->get( $linked, '/territory-requests' );
		self::assertSame( 200, $requests->status, $requests->errorMessage );
		self::assertSame( array( 'groups', 'requests', 'cards' ), array_keys( $requests->json ) );
		self::assertSame( array( 'req-group' ), array_column( $requests->json['requests'], 'id' ) );
		self::assertArrayNotHasKey( 'requesterName', $requests->json['requests'][0] );

		// MobileApiClient.approveTerritoryRequest(): a phone cannot choose a card, so a
		// publisher's own request, which names none, is answered by the servant tools or in WordPress.
		$approve = array(
			'assigneeType' => 'group',
			'dateAssigned' => '2030-04-10',
		);
		$this->assertRefused( 422, 'clm_territory_required', $this->post( $linked, "/territory-requests/$personal/approve", $approve ) );
		self::assertSame( 'open', $db->inner->requests[ $personal ]['status'] );
		// The web app names no circuit overseer at all when the card goes to the group: even an
		// empty one is read as a second holder.
		$this->assertRefused( 400, 'clm_assignee_fields_conflict', $this->post( $linked, '/territory-requests/req-group/approve', array( 'circuitOverseerName' => null ) + $approve ) );
		self::assertSame( 'open', $db->inner->requests['req-group']['status'] );
		// The group's request names its card, and is answered from the phone as before.
		$approved = $this->post( $linked, '/territory-requests/req-group/approve', array( 'assigneeType' => 'circuit_overseer', 'circuitOverseerName' => 'Brother Visiting' ) + $approve );
		self::assertSame( 200, $approved->status, $approved->errorMessage );
		self::assertSame( 'terr-2', $approved->json['assignment']['territoryId'] );
		self::assertSame( 'circuit_overseer', $approved->json['assignment']['assigneeType'] );
		self::assertSame( 'approved', $db->inner->requests['req-group']['status'] );

		// A phone whose account has no publisher linked has no cards of its own.
		unset( $db->links[ self::SERVICE ] );
		$unlinked = RestRouteHarness::connect(
			$db,
			'device-admin-unlinked',
			array(
				'mode'       => 'admin',
				'wp_user_id' => self::SERVICE,
				'scopes'     => 'schedule:read ' . $scopes,
			)
		);
		foreach (
			array(
				array( 'GET', '/my-territories', null ),
				array( 'GET', '/my-territories/terr-1', null ),
				array( 'GET', '/my-territories/terr-1/preview', null ),
				array( 'POST', '/my-territories/terr-1/return', $this->territoryFixture['returnRequestBody'] ),
				array( 'POST', '/my-territories/requests', array() ),
			) as [ $method, $path, $body ]
		) {
			$this->assertRefused( 403, 'clm_publisher_required', $this->send( $unlinked, $method, $path, $body ), "$method $path" );
		}
		// A publisher's phone does not answer requests or read a group's list.
		$phone = $this->publisherPhone( $db, 'p-pub2' );
		$this->assertRefused( 403, 'clm_mobile_scope_forbidden', $this->post( $phone, "/territory-requests/$personal/approve", $approve ) );
		$this->assertRefused( 403, 'clm_mobile_scope_forbidden', $this->get( $phone, '/territory-requests' ) );
		self::assertSame( 'open', $db->inner->requests[ $personal ]['status'] );
	}

	/* ------------------------------------------------------------------
	 * WordPress: Territories screen
	 * ---------------------------------------------------------------- */

	public function test_wordpress_gives_a_card_to_a_publisher_approves_their_request_and_changes_the_holder(): void {
		$db = $this->territoryWorld();
		$this->signIn( self::COORDINATOR );

		$publishers = $this->browser( 'GET', '/territory-publishers' );
		self::assertSame( 200, $publishers->status, $publishers->errorMessage );
		$this->assertSameShape( array( 'publishers' => $this->territoryFixture['publishers'] ), $publishers->json, 'publishers' );

		// The Issue territory dialog in admin-app.js.
		$issue  = array(
			'territoryId'   => 'terr-1',
			'assigneeType'  => 'publisher',
			'serviceYear'   => '2030',
			'dateAssigned'  => '2030-04-10',
			'participantId' => 'p-pub1',
		);
		$issued = $this->browser( 'POST', '/territory-assignments', $issue );
		self::assertSame( 201, $issued->status, $issued->errorMessage );
		self::assertSame( 'publisher', $issued->json['assigneeType'] );
		self::assertSame( 'p-pub1', $issued->json['participantId'] );
		self::assertSame( 'Sam Publisher', $issued->json['overseerName'] );
		$assignment_id = (string) $issued->json['id'];

		// The Approve card request dialog, for a publisher's own request.
		$phone = $this->publisherPhone( $db, 'p-pub2' );
		$asked = RestRouteHarness::dispatch( RestRouteHarness::signed( $phone, 'POST', self::MOBILE . '/my-territories/requests', '{}' ) );
		self::assertSame( 201, $asked->status, $asked->errorMessage );
		$this->signIn( self::COORDINATOR );
		$request_id = (string) $asked->json['request']['id'];
		$approve    = array(
			'assigneeType'  => 'publisher',
			'serviceYear'   => '2030',
			'dateAssigned'  => '2030-04-10',
			'participantId' => 'p-pub2',
			'territoryId'   => 'terr-2',
		);
		$approved   = $this->browser( 'POST', "/territory-requests/$request_id/approve", $approve );
		self::assertSame( 200, $approved->status, $approved->errorMessage );
		self::assertSame( 'publisher', $approved->json['assigneeType'] );
		self::assertSame( 'p-pub2', $approved->json['participantId'] );

		// Editing who has a card.
		$changed = $this->browser(
			'PATCH',
			"/territory-assignments/$assignment_id",
			array(
				'assigneeType'  => 'publisher',
				'participantId' => 'p-servant',
			)
		);
		self::assertSame( 200, $changed->status, $changed->errorMessage );
		self::assertSame( 'p-servant', $changed->json['participantId'] );
		self::assertSame( 'Tom Servant', $changed->json['overseerName'] );

		// The Secretary does not manage territories; a signed-out browser is nobody.
		$calls = array(
			array( 'GET', '/territory-publishers', null ),
			array( 'POST', '/territory-assignments', $issue ),
			array( 'POST', "/territory-requests/$request_id/approve", $approve ),
			array( 'PATCH', "/territory-assignments/$assignment_id", array( 'dateCompleted' => '2030-04-10' ) ),
		);
		$this->signIn( self::SECRETARY );
		foreach ( $calls as [ $method, $path, $body ] ) {
			$this->assertRefused( 403, 'clm_forbidden', $this->browser( $method, $path, $body ), "Secretary $method $path" );
		}
		$this->signIn( 0 );
		foreach ( $calls as [ $method, $path, $body ] ) {
			$this->assertRefused( 401, 'rest_not_logged_in', $this->browser( $method, $path, $body ), "signed out $method $path" );
		}
		self::assertNull( $db->inner->assignments[ $assignment_id ]['date_completed'] );
	}

	public function test_wordpress_lists_a_publishers_own_request_by_name_and_declines_it(): void {
		$db = $this->territoryWorld();
		$this->giveCard( $db, 'terr-1', 'p-pub1', '2030-01-05' );
		$phone = $this->publisherPhone( $db, 'p-pub2' );
		$asked = $this->post( $phone, '/my-territories/requests', $this->territoryFixture['requestBody'] );
		self::assertSame( 201, $asked->status, $asked->errorMessage );
		$personal                         = (string) $asked->json['request']['id'];
		$db->inner->requests['req-group'] = array_merge(
			$this->openRequest( 'req-group', 'p-pub1', null ),
			array(
				'participant_id' => null,
				'territory_id'   => 'terr-2',
			)
		);

		// The Card requests list in admin-app.js names who asked for a card of their own.
		$this->signIn( self::COORDINATOR );
		$list = $this->browser( 'GET', '/territory-requests' );
		self::assertSame( 200, $list->status, $list->errorMessage );
		self::assertTrue( array_is_list( $list->json ) );
		$by_id = array_column( $list->json, null, 'id' );
		self::assertEqualsCanonicalizing( array( $personal, 'req-group' ), array_keys( $by_id ) );
		self::assertSame( 'p-pub2', $by_id[ $personal ]['participantId'] );
		self::assertSame( 'Other Publisher', $by_id[ $personal ]['requesterName'] );
		self::assertSame( 'Near home', $by_id[ $personal ]['note'] );
		self::assertSame( 'open', $by_id[ $personal ]['status'] );
		self::assertArrayNotHasKey( 'participantId', $by_id['req-group'] );
		self::assertArrayNotHasKey( 'requesterName', $by_id['req-group'] );

		// Declining sends no body.
		$calls = array(
			array( 'GET', '/territory-requests' ),
			array( 'POST', "/territory-requests/$personal/decline" ),
			array( 'POST', '/territory-requests/req-group/decline' ),
		);
		$this->signIn( self::SECRETARY );
		foreach ( $calls as [ $method, $path ] ) {
			$this->assertRefused( 403, 'clm_forbidden', $this->browser( $method, $path ), "Secretary $method $path" );
		}
		$this->signIn( 0 );
		foreach ( $calls as [ $method, $path ] ) {
			$this->assertRefused( 401, 'rest_not_logged_in', $this->browser( $method, $path ), "signed out $method $path" );
		}
		self::assertSame( 'open', $db->inner->requests[ $personal ]['status'] );
		self::assertSame( 'open', $db->inner->requests['req-group']['status'] );

		$this->signIn( self::COORDINATOR );
		$declined = $this->browser( 'POST', "/territory-requests/$personal/decline" );
		self::assertSame( 200, $declined->status, $declined->errorMessage );
		self::assertSame( array( 'request' ), array_keys( $declined->json ) );
		self::assertSame( 'declined', $declined->json['request']['status'] );
		self::assertSame( 'p-pub2', $declined->json['request']['participantId'] );
		self::assertSame( 'Other Publisher', $declined->json['request']['requesterName'] );
		self::assertSame( 'declined', $db->inner->requests[ $personal ]['status'] );
		$this->assertRefused( 409, 'clm_request_not_open', $this->browser( 'POST', "/territory-requests/$personal/decline" ) );
		$group = $this->browser( 'POST', '/territory-requests/req-group/decline' );
		self::assertSame( 200, $group->status, $group->errorMessage );
		self::assertSame( 'declined', $group->json['request']['status'] );
		self::assertArrayNotHasKey( 'requesterName', $group->json['request'] );

		// The list keeps the answered requests, and can be read by status.
		$open = RestRouteHarness::dispatch( RestRouteHarness::request( 'GET', self::CONSOLE . '/territory-requests', null, array( 'status' => 'open' ) ) );
		self::assertSame( 200, $open->status, $open->errorMessage );
		self::assertSame( array(), $open->json );
		// The publisher may ask again.
		self::assertSame( 201, $this->post( $phone, '/my-territories/requests', array() )->status );
	}

	/* ------------------------------------------------------------------
	 * Monthly report reminders
	 * ---------------------------------------------------------------- */

	public function test_the_reports_answer_carries_the_reminder_settings_and_a_report_is_sent(): void {
		$fixture                      = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-self-reports-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
		$GLOBALS['clm_test_timezone'] = $fixture['timezone'];
		$GLOBALS['clm_test_now']      = $fixture['today'] . ' 09:00:00';
		$inner                        = new SelfReportsWpdb();
		foreach (
			array(
				'p-ruth'  => array( 'Ruth', 'Moyo', 'regular', null ),
				'p-sipho' => array( 'Sipho', 'Dlamini', 'none', null ),
				'p-anele' => array( 'Anele', 'Moyo', 'none', null ),
				'p-thabo' => array( 'Thabo', 'Nkosi', 'none', $fixture['joinDates']['p-thabo'] ),
			) as $id => [ $first, $last, $pioneer, $joined ]
		) {
			$inner->participants[ $id ] = array(
				'id'                      => $id,
				'group_id'                => 3,
				'first_name'              => $first,
				'last_name'               => $last,
				'active'                  => 1,
				'join_date'               => $joined,
				'leave_date'              => null,
				'pioneer_status'          => $pioneer,
				'is_continuous_auxiliary' => 0,
			);
			if ( 'p-ruth' !== $id ) {
				$inner->delegates[ "grant-$id" ] = array(
					'id'                      => "grant-$id",
					'delegate_participant_id' => 'p-ruth',
					'subject_participant_id'  => $id,
					'created_by'              => 1,
					'created_at'              => '2030-01-01 00:00:00',
					'revoked_at'              => null,
				);
			}
		}
		$report         = static fn ( string $id, string $person, string $remarks, ?string $sender, ?string $hours, int $studies ): array => array(
			'id'                          => $id,
			'participant_id'              => $person,
			'group_id'                    => 3,
			'month'                       => 10,
			'year'                        => 2026,
			'ministry'                    => 1,
			'bible_studies'               => $studies,
			'hours'                       => $hours,
			'pioneer_aux'                 => 0,
			'remarks'                     => null,
			'private_payload_encrypted'   => Security::encrypt_json( array( 'remarks' => $remarks ), 'field_service.private', $id, 3 ),
			'submitted_by_participant_id' => $sender,
			'created_at'                  => '2026-11-02 08:00:00',
			'updated_at'                  => '2026-11-02 08:00:00',
		);
		$inner->reports = array(
			'p-ruth|2026|10'  => array_replace( $report( 'r-ruth-oct', 'p-ruth', 'Pioneer school week', 'p-ruth', '50.5', 2 ), array( 'credit_hours' => '12.50' ) ),
			'p-sipho|2026|10' => $report( 'r-sipho-oct', 'p-sipho', 'Secretary note', null, null, 0 ),
		);
		$db                    = new SignedDeviceWpdb( $inner );
		$db->currentPublishers = array( 'p-ruth', 'p-sipho', 'p-anele', 'p-thabo' );
		$db->activeGroups      = array( 3 );
		$GLOBALS['wpdb']       = $db;
		$phone                 = $this->publisherPhone( $db, 'p-ruth' );

		$reports = $this->get( $phone, '/reports' );
		self::assertSame( 200, $reports->status, $reports->errorMessage );
		self::assertEquals( $fixture['overview'] + array( 'reminderSchedule' => $fixture['reminderSchedule'] ), $reports->json );
		self::assertSame( array( 'enabled', 'days', 'hour' ), array_keys( $reports->json['reminderSchedule'] ) );

		// The report form in participant-web-app.mjs and MobileApiClient.submitSelfReport().
		$body = array(
			'participantId'    => 'p-anele',
			'month'            => 10,
			'year'             => 2026,
			'sharedInMinistry' => true,
			'bibleStudies'     => 1,
			'auxiliaryPioneer' => false,
			'hours'            => null,
			'remarks'          => '',
		);
		$sent = $this->send( $phone, 'PUT', '/reports', $body );
		self::assertSame( 200, $sent->status, $sent->errorMessage );
		self::assertSame( array_keys( $reports->json ), array_keys( $sent->json ) );
		self::assertSame( $fixture['reminderSchedule'], $sent->json['reminderSchedule'] );
		self::assertArrayHasKey( 'p-anele|2026|10', $inner->reports );

		// A phone that belongs to no publisher (a group overseer's territory phone) has no reports.
		$overseer = RestRouteHarness::connect(
			$db,
			'device-overseer',
			array(
				'mode'       => 'admin',
				'wp_user_id' => self::SERVICE,
				'scopes'     => 'session:self territories:cards:read territories:request territories:complete field-service:read field-service:write',
			)
		);
		$writes   = count( $inner->writes );
		$this->assertRefused( 403, 'clm_mobile_scope_forbidden', $this->get( $overseer, '/reports' ) );
		$this->assertRefused( 403, 'clm_mobile_scope_forbidden', $this->send( $overseer, 'PUT', '/reports', $body ) );
		$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( RestRouteHarness::request( 'GET', self::MOBILE . '/reports' ) ) );
		$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( RestRouteHarness::request( 'PUT', self::MOBILE . '/reports', $this->canonical( $body ) ) ) );
		// Somebody Ruth does not report for.
		$inner->participants['p-else'] = array_replace( $inner->participants['p-anele'], array( 'id' => 'p-else' ) );
		$this->assertRefused( 403, 'clm_report_not_allowed', $this->send( $phone, 'PUT', '/reports', array( 'participantId' => 'p-else' ) + $body ) );
		self::assertSame( $writes, count( $inner->writes ) );
	}

	public function test_the_web_app_saves_and_reads_its_choice_for_report_reminders(): void {
		unset( $GLOBALS['clm_test_options'][ Web_Push::VAPID_OPTION ] );
		$inner                 = new WebPushFakeWpdb();
		$db                    = new SignedDeviceWpdb( $inner );
		$db->currentPublishers = array( 'p-1' );
		// A first subscription is a new row.
		$db->intercept[] = static function ( string $method, string $table, array $args ) use ( $inner ): mixed {
			if ( 'insert' !== $method || ! str_ends_with( $table, 'clm_web_push_subscriptions' ) ) {
				return SignedDeviceWpdb::pass();
			}
			$inner->subscriptions[ (string) $args[0]['device_id'] ] = $args[0] + array(
				'message_pending' => 0,
				'inbox_pending'   => 0,
				'failed_attempts' => 0,
			);
			return 1;
		};
		$GLOBALS['wpdb'] = $db;
		$web                   = $this->publisherPhone( $db, 'p-1', 'web' );
		$inner->devices[ $web->id ] = array(
			'participant_id'     => 'p-1',
			'revoked_at'         => null,
			'refresh_expires_at' => '2999-01-01 00:00:00',
		);
		$keys = array( 'vapidPublicKey', 'subscribed', 'notifyMessages', 'notifyAssignments', 'notifyInbox', 'notifyReports', 'reportRemindersAvailable' );

		$status = $this->get( $web, '/web-push/subscription' );
		self::assertSame( 200, $status->status, $status->errorMessage );
		self::assertSame( $keys, array_keys( $status->json ) );
		self::assertFalse( $status->json['subscribed'] );
		self::assertTrue( $status->json['notifyReports'] );
		// The congregation has not turned the reminders on, and the page is told so.
		self::assertFalse( $status->json['reportRemindersAvailable'] );
		self::assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{40,200}$/', $status->json['vapidPublicKey'] );

		// subscriptionPayload() in participant-web-app.mjs, with the report switch turned off.
		$subscriber = openssl_pkey_get_details( openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) ) );
		$body       = array(
			'endpoint'          => 'https://web.push.apple.com/route-end-to-end',
			'keys'              => array(
				'p256dh' => Web_Push::base64url_encode( "\x04" . str_pad( (string) $subscriber['ec']['x'], 32, "\x00", STR_PAD_LEFT ) . str_pad( (string) $subscriber['ec']['y'], 32, "\x00", STR_PAD_LEFT ) ),
				'auth'   => Web_Push::base64url_encode( str_repeat( "\x44", 16 ) ),
			),
			'notifyMessages'    => true,
			'notifyAssignments' => true,
			'notifyInbox'       => true,
			'notifyReports'     => false,
		);
		$saved      = $this->send( $web, 'PUT', '/web-push/subscription', $body );
		self::assertSame( 200, $saved->status, $saved->errorMessage );
		self::assertSame( $keys, array_keys( $saved->json ) );
		self::assertTrue( $saved->json['subscribed'] );
		self::assertFalse( $saved->json['notifyReports'] );
		self::assertSame( 0, (int) $inner->subscriptions[ $web->id ]['notify_reports'] );

		// Once the congregation turns them on, the same routes say so.
		$inner->settingsRows = array(
			array(
				'setting_key'   => 'reportRemindersEnabled',
				'setting_value' => 'true',
				'is_encrypted'  => 0,
			),
		);
		$status              = $this->get( $web, '/web-push/subscription' );
		self::assertTrue( $status->json['subscribed'] );
		self::assertFalse( $status->json['notifyReports'] );
		self::assertTrue( $status->json['reportRemindersAvailable'] );
		// A page cached from before report reminders sends no choice: the stored one is kept.
		$older = $body;
		unset( $older['notifyReports'] );
		self::assertFalse( $this->send( $web, 'PUT', '/web-push/subscription', $older )->json['notifyReports'] );
		self::assertTrue( $this->send( $web, 'PUT', '/web-push/subscription', array( 'notifyReports' => true ) + $body )->json['notifyReports'] );

		// Nobody, and a field the route does not take.
		$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( RestRouteHarness::request( 'GET', self::MOBILE . '/web-push/subscription' ) ) );
		$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( RestRouteHarness::request( 'PUT', self::MOBILE . '/web-push/subscription', $this->canonical( $body ) ) ) );
		$this->assertRefused( 400, 'clm_invalid_request', $this->send( $web, 'PUT', '/web-push/subscription', array( 'notifyTerritories' => true ) + $body ) );
		self::assertSame( 1, (int) $inner->subscriptions[ $web->id ]['notify_reports'] );
	}

	public function test_an_administrator_device_in_the_web_app_turns_notifications_on_and_off_as_a_publisher_device_does(): void {
		unset( $GLOBALS['clm_test_options'][ Web_Push::VAPID_OPTION ] );
		$inner                 = new WebPushFakeWpdb();
		$db                    = new SignedDeviceWpdb( $inner );
		$db->currentPublishers = array( 'p-1' );
		$db->userGroups        = array(
			self::COORDINATOR => array( 1 ),
			self::SERVICE     => array( 1 ),
		);
		$db->links[ self::SERVICE ] = array(
			'participant_id' => 'p-1',
			'group_id'       => 1,
			'first_name'     => 'Sam',
			'last_name'      => 'Publisher',
		);
		$db->intercept[] = static function ( string $method, string $table, array $args ) use ( $inner ): mixed {
			if ( 'insert' !== $method || ! str_ends_with( $table, 'clm_web_push_subscriptions' ) ) {
				return SignedDeviceWpdb::pass();
			}
			$inner->subscriptions[ (string) $args[0]['device_id'] ] = $args[0] + array(
				'message_pending' => 0,
				'inbox_pending'   => 0,
				'failed_attempts' => 0,
			);
			return 1;
		};
		$GLOBALS['wpdb'] = $db;
		$scopes          = 'service-schedule:candidates service-schedule:swap field-service:read field-service:write territories:cards:read territories:request territories:complete territories:manage';
		// The Service Overseer's iPhone, whose account is linked to a publisher, and a second
		// one of his as it is stored when the account has no linked publisher.
		$linked   = RestRouteHarness::connect(
			$db,
			'device-admin-web-linked',
			array(
				'mode'           => 'admin',
				'platform'       => 'web',
				'wp_user_id'     => self::SERVICE,
				'participant_id' => 'p-1',
				'scopes'         => 'schedule:read assignments:self ' . $scopes,
			)
		);
		$unlinked = RestRouteHarness::connect(
			$db,
			'device-admin-web-unlinked',
			array(
				'mode'       => 'admin',
				'platform'   => 'web',
				'wp_user_id' => self::COORDINATOR,
				'scopes'     => 'schedule:read',
			)
		);
		foreach ( array( $linked, $unlinked ) as $device ) {
			$inner->devices[ $device->id ] = array(
				'participant_id'     => $db->devices[ $device->id ]['participant_id'],
				'revoked_at'         => null,
				'refresh_expires_at' => '2999-01-01 00:00:00',
			);
		}
		$keys       = array( 'vapidPublicKey', 'subscribed', 'notifyMessages', 'notifyAssignments', 'notifyInbox', 'notifyReports', 'reportRemindersAvailable' );
		$subscriber = openssl_pkey_get_details( openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) ) );
		$body       = static fn ( string $id ): array => array(
			'endpoint'          => 'https://web.push.apple.com/' . $id,
			'keys'              => array(
				'p256dh' => Web_Push::base64url_encode( "\x04" . str_pad( (string) $subscriber['ec']['x'], 32, "\x00", STR_PAD_LEFT ) . str_pad( (string) $subscriber['ec']['y'], 32, "\x00", STR_PAD_LEFT ) ),
				'auth'   => Web_Push::base64url_encode( str_repeat( "\x44", 16 ) ),
			),
			'notifyMessages'    => true,
			'notifyAssignments' => true,
			'notifyInbox'       => true,
			'notifyReports'     => true,
		);

		foreach ( array( $linked, $unlinked ) as $device ) {
			// Off, with every kind ready to be on: the same answer a publisher device gets.
			$status = $this->get( $device, '/web-push/subscription' );
			self::assertSame( 200, $status->status, $device->id . ': ' . $status->errorMessage );
			self::assertSame( $keys, array_keys( $status->json ), $device->id );
			self::assertSame( array( false, true, true, true, true ), array_slice( array_values( $status->json ), 1, 5 ), $device->id );

			$saved = $this->send( $device, 'PUT', '/web-push/subscription', $body( $device->id ) );
			self::assertSame( 200, $saved->status, $device->id . ': ' . $saved->errorMessage );
			self::assertSame( $keys, array_keys( $saved->json ), $device->id );
			self::assertSame( array( true, true, true, true, true ), array_slice( array_values( $saved->json ), 1, 5 ), $device->id );
			// Only the device, its encrypted subscription and its choices are stored: nothing about the account.
			self::assertSame(
				array( 'device_id', 'endpoint_hash', 'subscription_ciphertext', 'notify_messages', 'notify_assignments', 'notify_inbox', 'notify_reports', 'last_assignment_reminder_date', 'last_report_reminder_key', 'created_at', 'updated_at', 'message_pending', 'inbox_pending', 'failed_attempts' ),
				array_keys( $inner->subscriptions[ $device->id ] ),
				$device->id
			);
			self::assertStringNotContainsString( 'web.push.apple.com', (string) $inner->subscriptions[ $device->id ]['subscription_ciphertext'] );
		}

		// A choice of its own, and a field the route does not take.
		$quieter = $this->send( $linked, 'PUT', '/web-push/subscription', array( 'notifyInbox' => false ) + $body( $linked->id ) );
		self::assertFalse( $quieter->json['notifyInbox'] );
		self::assertTrue( $this->get( $linked, '/web-push/subscription' )->json['notifyAssignments'] );
		$this->assertRefused( 400, 'clm_invalid_request', $this->send( $unlinked, 'PUT', '/web-push/subscription', array( 'mode' => 'admin' ) + $body( $unlinked->id ) ) );
		self::assertTrue( $this->send( $linked, 'PUT', '/web-push/subscription', $body( $linked->id ) )->json['notifyInbox'] );

		// A congregation message waits for both; a notice in the publisher's Inbox for the linked device only.
		Web_Push::queue_new_message();
		Web_Push::queue_inbox_updates( array( 'p-1' ) );
		self::assertSame( array( 1, 1 ), array( (int) $inner->subscriptions[ $linked->id ]['message_pending'], (int) $inner->subscriptions[ $unlinked->id ]['message_pending'] ) );
		self::assertSame( array( 1, 0 ), array( (int) $inner->subscriptions[ $linked->id ]['inbox_pending'], (int) $inner->subscriptions[ $unlinked->id ]['inbox_pending'] ) );

		// Turn off notifications removes the device's row, and only its own.
		$off = $this->send( $unlinked, 'DELETE', '/web-push/subscription', null );
		self::assertSame( 200, $off->status, $off->errorMessage );
		self::assertSame( array( 'deleted' => true ), $off->json );
		self::assertSame( array( $linked->id ), array_keys( $inner->subscriptions ) );
		self::assertFalse( $this->get( $unlinked, '/web-push/subscription' )->json['subscribed'] );
		$this->assertRefused( 401, 'clm_mobile_auth_failed', RestRouteHarness::dispatch( RestRouteHarness::request( 'DELETE', self::MOBILE . '/web-push/subscription' ) ) );

		// Revoked in WordPress: the routes refuse it from then on.
		$db->devices[ $linked->id ]['revoked_at'] = '2030-04-10 09:00:00';
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		self::assertSame( 401, $this->get( $linked, '/web-push/subscription' )->status );
	}

	public function test_wordpress_saves_the_reminder_settings_and_the_apps_are_told(): void {
		$inner            = new RouteEndToEndSettingsWpdb();
		$db               = new SignedDeviceWpdb( $inner );
		$db->userGroups   = array(
			self::COORDINATOR => array( 1 ),
			self::SERVICE     => array( 1 ),
		);
		$GLOBALS['wpdb']  = $db;
		// The settings form in admin-app.js sends these with the rest of the page.
		$body = array(
			'reportRemindersEnabled' => true,
			'reportReminderDays'     => array( 3, 10, 17 ),
			'reportReminderHour'     => 18,
		);

		$this->signIn( self::COORDINATOR );
		$saved = $this->browser( 'PUT', '/settings', $body );
		self::assertSame( 200, $saved->status, $saved->errorMessage );
		self::assertTrue( $saved->json['reportRemindersEnabled'] );
		self::assertSame( array( 3, 10, 17 ), $saved->json['reportReminderDays'] );
		self::assertSame( 18, $saved->json['reportReminderHour'] );
		$read = $this->browser( 'GET', '/settings' );
		self::assertSame( 200, $read->status, $read->errorMessage );
		self::assertSame( array( 3, 10, 17 ), $read->json['reportReminderDays'] );
		// What GET /reports and the web push answers are built from.
		self::assertSame(
			array(
				'enabled' => true,
				'days'    => array( 3, 10, 17 ),
				'hour'    => 18,
			),
			\CLM\OverseerSuite\Domain\Settings::report_reminder_config()
		);

		// Values the form cannot send are refused, and nothing changes.
		foreach (
			array(
				'a day after the 28th' => array( 'reportReminderDays' => array( 1, 31 ) ),
				'no days'              => array( 'reportReminderDays' => array() ),
				'an hour at night'     => array( 'reportReminderHour' => 22 ),
				'a switch as text'     => array( 'reportRemindersEnabled' => 'yes' ),
			) as $case => $change
		) {
			$refused = $this->browser( 'PUT', '/settings', $change + $body );
			self::assertSame( 400, $refused->status, $case . ' ' . $refused->errorMessage );
		}
		self::assertSame( '[3,10,17]', $inner->rows['reportReminderDays']['setting_value'] );

		// The Service Overseer does not change settings; nor does a signed-out browser.
		$this->signIn( self::SERVICE );
		$this->assertRefused( 403, 'clm_forbidden', $this->browser( 'PUT', '/settings', array( 'reportRemindersEnabled' => false ) ) );
		$this->assertRefused( 403, 'clm_forbidden', $this->browser( 'GET', '/settings' ) );
		$this->signIn( 0 );
		$this->assertRefused( 401, 'rest_not_logged_in', $this->browser( 'PUT', '/settings', array( 'reportRemindersEnabled' => false ) ) );
		self::assertSame( 'true', $inner->rows['reportRemindersEnabled']['setting_value'] );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ---------------------------------------------------------------- */

	/** Group 1, four publishers (one ticked Territory servant) and two free cards with a saved map picture. */
	private function territoryWorld(): SignedDeviceWpdb {
		$inner         = new PublisherTerritoriesWpdb();
		$inner->groups = array(
			1 => array(
				'id'         => 1,
				'label'      => 'Group 1',
				'active'     => 1,
				'deleted_at' => null,
			),
		);
		foreach (
			array(
				'p-pub1'    => array( 'Sam', 'Publisher', 0 ),
				'p-pub2'    => array( 'Other', 'Publisher', 0 ),
				'p-servant' => array( 'Tom', 'Servant', 1 ),
			) as $id => [ $first, $last, $servant ]
		) {
			$inner->participants[ $id ] = array(
				'id'                   => $id,
				'name'                 => "$first $last",
				'first_name'           => $first,
				'last_name'            => $last,
				'group_id'             => 1,
				'active'               => 1,
				'deleted_at'           => null,
				'leave_date'           => null,
				'is_territory_servant' => $servant,
			);
		}
		foreach (
			array(
				'terr-1' => array( 10, 'Oak Ridge' ),
				'terr-2' => array( 11, 'Pine Hill' ),
			) as $id => [ $number, $locality ]
		) {
			$inner->territories[ $id ] = array(
				'id'                  => $id,
				'number'              => $number,
				'name'                => $locality,
				'locality'            => $locality,
				'territory_type'      => 'house_to_house',
				'type'                => 'residential',
				'area'                => 'North',
				'group_id'            => 1,
				'allocation_group_id' => 1,
				'allocation_type'     => 'service_group',
				'allocation_purpose'  => 'field_service',
				'status'              => 'active',
				'is_exception'        => 0,
				'active'              => 1,
				'notes'               => 'PRIVATE OFFICE NOTE',
				'boundary_geojson'    => '{"type":"Polygon","coordinates":[[[0,0],[1,1]]]}',
				'created_at'          => '2029-01-01 00:00:00',
				'updated_at'          => '2029-01-01 00:00:00',
			);
		}
		$inner->map_cards['terr-1'] = array( 'territory_id' => 'terr-1' );

		$db                    = new SignedDeviceWpdb( $inner );
		$db->currentPublishers = array( 'p-pub1', 'p-pub2', 'p-servant' );
		$db->servants          = array( 'p-servant' );
		$db->userGroups        = array(
			self::COORDINATOR => array( 1 ),
			self::SECRETARY   => array( 1 ),
			self::SERVICE     => array( 1 ),
		);
		// The card rows Territory_Map_Cards reads, with terr-1's picture stored as WordPress stores it.
		$stored          = ( new ReflectionMethod( Territory_Map_Cards::class, 'storage_values' ) )->invoke( null, 'terr-1', 1, $this->jpeg(), $this->mapMetadata(), '2029-12-01 08:00:00', self::COORDINATOR );
		$db->intercept[] = static function ( string $method, string $query, array $args ) use ( $inner, $stored ): mixed {
			if ( 'get_results' !== $method || ! str_contains( $query, 'allocation_group.label allocation_group_label' ) ) {
				return SignedDeviceWpdb::pass();
			}
			$only = str_contains( $query, 't.id = %s' ) ? (string) end( $args ) : null;
			$rows = array();
			foreach ( $inner->territories as $territory ) {
				if ( null !== $only && $only !== $territory['id'] ) {
					continue;
				}
				$has_card = 'terr-1' === $territory['id'];
				$row      = array(
					'territory_id'                         => $territory['id'],
					'static_group_id'                      => 1,
					'number'                               => $territory['number'],
					'locality'                             => $territory['locality'],
					'allocation_type'                      => 'service_group',
					'allocation_group_id'                  => 1,
					'allocation_purpose'                   => 'field_service',
					'allocation_assigned_date'             => null,
					'allocation_estimated_completion_date' => null,
					'allocation_group_label'               => 'Group 1',
					'card_group_id'                        => $has_card ? 1 : null,
				);
				if ( str_contains( $query, 't.territory_type' ) ) {
					$row['territory_type'] = $territory['territory_type'];
				}
				if ( str_contains( $query, 'card_present' ) ) {
					$row['card_present'] = $has_card ? 1 : 0;
				} else {
					$row += array(
						'rendered_image_encrypted' => $has_card ? $stored['rendered_image_encrypted'] : null,
						'card_payload_encrypted'   => $has_card ? $stored['card_payload_encrypted'] : null,
						'byte_size'                => $has_card ? $stored['byte_size'] : null,
						'width'                    => $has_card ? $stored['width'] : null,
						'height'                   => $has_card ? $stored['height'] : null,
						'card_captured_at'         => $has_card ? '2029-12-01 08:00:00' : null,
					);
				}
				$rows[] = $row;
			}
			return $rows;
		};
		// One open request for each publisher.
		$db->intercept[] = static function ( string $method, string $query, array $args ) use ( $inner ): mixed {
			if ( 'get_var' !== $method || ! str_contains( $query, "WHERE participant_id = %s AND status = 'open'" ) ) {
				return SignedDeviceWpdb::pass();
			}
			foreach ( $inner->requests as $request ) {
				if ( 'open' === $request['status'] && ( $request['participant_id'] ?? null ) === $args[1] ) {
					return (string) $request['id'];
				}
			}
			return null;
		};
		// One open "any card" request for each group. The rows are matched as the statement
		// itself says, so a publisher's own request counts unless the statement leaves it out.
		$db->intercept[] = static function ( string $method, string $query, array $args ) use ( $inner ): mixed {
			if ( 'get_var' !== $method || ! str_contains( $query, 'WHERE territory_id IS NULL' ) || ! str_contains( $query, 'group_id = %d AND status = %s FOR UPDATE' ) ) {
				return SignedDeviceWpdb::pass();
			}
			$groups_only = str_contains( $query, 'participant_id IS NULL' );
			foreach ( $inner->requests as $request ) {
				if (
					null === ( $request['territory_id'] ?? null )
					&& (int) $request['group_id'] === (int) $args[1]
					&& $request['status'] === $args[2]
					&& ( ! $groups_only || null === ( $request['participant_id'] ?? null ) )
				) {
					return (string) $request['id'];
				}
			}
			return null;
		};
		// One request, read back with its card's number after it is filed or answered.
		$db->intercept[] = static function ( string $method, string $query, array $args ) use ( $inner ): mixed {
			if ( 'get_row' !== $method || ! str_contains( $query, 'FROM %i r LEFT JOIN %i t ON t.id = r.territory_id WHERE r.id = %s' ) ) {
				return SignedDeviceWpdb::pass();
			}
			$request = $inner->requests[ (string) $args[2] ] ?? null;
			if ( null === $request ) {
				return null;
			}
			$territory = $inner->territories[ (string) ( $request['territory_id'] ?? '' ) ] ?? null;
			return $request + array(
				'participant_id'     => null,
				'territory_number'   => $territory['number'] ?? null,
				'territory_locality' => $territory['locality'] ?? null,
				'territory_type'     => $territory['territory_type'] ?? null,
			);
		};
		// The lists of requests: WordPress reads all of them or those with one status, and an
		// administrator phone reads the ones its statement keeps (a group's, not a publisher's own).
		$db->intercept[] = static function ( string $method, string $query, array $args ) use ( $inner ): mixed {
			if ( 'get_results' !== $method || ! str_contains( $query, "ORDER BY CASE WHEN r.status = 'open' THEN 0 ELSE 1 END" ) ) {
				return SignedDeviceWpdb::pass();
			}
			$status      = str_contains( $query, 'AND r.status = %s' ) ? (string) end( $args ) : null;
			$groups_only = str_contains( $query, 'r.participant_id IS NULL' );
			$rows        = array();
			foreach ( $inner->requests as $request ) {
				if ( ( null !== $status && $status !== $request['status'] ) || ( $groups_only && null !== ( $request['participant_id'] ?? null ) ) ) {
					continue;
				}
				$territory = $inner->territories[ (string) ( $request['territory_id'] ?? '' ) ] ?? null;
				$rows[]    = $request + array(
					'participant_id'     => null,
					'territory_number'   => $territory['number'] ?? null,
					'territory_locality' => $territory['locality'] ?? null,
					'territory_type'     => $territory['territory_type'] ?? null,
				);
			}
			return $rows;
		};
		// Taking a card back locks its territory row.
		$db->intercept[] = static function ( string $method, string $query, array $args ) use ( $inner ): mixed {
			if ( 'get_var' !== $method || 'SELECT id FROM %i WHERE id = %s FOR UPDATE' !== $query || ! str_ends_with( (string) $args[0], 'clm_territories' ) ) {
				return SignedDeviceWpdb::pass();
			}
			return isset( $inner->territories[ (string) $args[1] ] ) ? (string) $args[1] : null;
		};
		// The servant's list reads waiting requests and answered ones separately.
		$db->intercept[] = static function ( string $method, string $query, array $args ) use ( $inner ): mixed {
			$open = str_contains( $query, "WHERE r.status = 'open'" );
			if ( 'get_results' !== $method || ( ! $open && ! str_contains( $query, "WHERE r.status <> 'open'" ) ) ) {
				return SignedDeviceWpdb::pass();
			}
			return array_values(
				array_filter(
					$inner->get_results( $inner->prepare( $query, ...$args ), ARRAY_A ),
					static fn ( array $row ): bool => $open === ( 'open' === $row['status'] )
				)
			);
		};
		$GLOBALS['wpdb'] = $db;
		return $db;
	}

	/** A real 1600 by 800 JPEG, the only picture the card store accepts. */
	private function jpeg(): string {
		static $bytes = null;
		if ( null === $bytes ) {
			if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagejpeg' ) ) {
				self::markTestSkipped( 'GD is required to build an in-memory JPEG fixture.' );
			}
			$image = imagecreatetruecolor( 1600, 800 );
			self::assertNotFalse( $image );
			imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 238, 238, 238 ) );
			ob_start();
			imagejpeg( $image, null, 10 );
			$bytes = (string) ob_get_clean();
		}
		return $bytes;
	}

	/**
	 * What the map editor saves beside the picture.
	 *
	 * @return array<string,mixed>
	 */
	private function mapMetadata(): array {
		return array(
			'version'          => 4,
			'view'             => array(
				'center'   => array(
					'lat' => -29.8492,
					'lng' => 10.8791,
				),
				'zoom'     => 14,
				'rotation' => 35,
			),
			'boundarySections' => array(
				array(
					array(
						'lat' => -29.85,
						'lng' => 10.87,
					),
					array(
						'lat' => -29.84,
						'lng' => 10.88,
					),
					array(
						'lat' => -29.86,
						'lng' => 10.89,
					),
				),
			),
			'highlights'       => array(
				array(
					'osmWayId' => null,
					'name'     => 'Oak Street',
					'points'   => array(
						array(
							'lat' => -29.85,
							'lng' => 10.87,
						),
						array(
							'lat' => -29.84,
							'lng' => 10.88,
						),
					),
				),
			),
			'roadStyle'        => array(
				'color'   => '#15803d',
				'opacity' => 0.35,
			),
			'attribution'      => '© OpenStreetMap contributors',
		);
	}

	/** @return array<string,mixed> */
	private function openRequest( string $id, string $participant_id, ?string $note ): array {
		return array(
			'id'               => $id,
			'territory_id'     => null,
			'group_id'         => 1,
			'participant_id'   => $participant_id,
			'requested_by'     => null,
			'resolved_by'      => null,
			'resolved_by_name' => null,
			'decision_note'    => null,
			'note'             => $note,
			'status'           => 'open',
			'created_at'       => '2030-04-09 08:00:00',
			'updated_at'       => '2030-04-09 08:00:00',
			'resolved_at'      => null,
		);
	}

	/** Give a card out as WordPress does, signed in as the Coordinator. */
	private function giveCard( SignedDeviceWpdb $db, string $territory_id, string $participant_id, string $date ): void {
		unset( $db );
		$this->signIn( self::COORDINATOR );
		Territories::create_assignment(
			array(
				'territoryId'   => $territory_id,
				'serviceYear'   => Territories::service_year_for_date( $date ),
				'assigneeType'  => 'publisher',
				'participantId' => $participant_id,
				'dateAssigned'  => $date,
			)
		);
		$this->signIn( 0 );
	}

	private function signIn( int $user_id ): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_session_token']   = $user_id > 0 ? 'route-end-to-end-session-' . $user_id : '';
		Special_Assignments::clear_cache();
	}

	private function publisherPhone( SignedDeviceWpdb $db, string $participant_id, string $platform = 'android' ): SignedDevice {
		return RestRouteHarness::connect(
			$db,
			"device-$platform-$participant_id",
			array(
				'mode'           => 'participant',
				'participant_id' => $participant_id,
				'platform'       => $platform,
				'scopes'         => 'web' === $platform ? 'session:self assignments:self' : 'schedule:read assignments:self',
			)
		);
	}

	/**
	 * A body as CanonicalJson.encode() and canonicalJson() write it: keys in order, nothing escaped that need not be.
	 *
	 * @param array<string,mixed> $body
	 */
	private function canonical( array $body ): string {
		$sort = static function ( mixed $value ) use ( &$sort ): mixed {
			if ( ! is_array( $value ) ) {
				return $value;
			}
			if ( array() !== $value && array_is_list( $value ) ) {
				return array_map( $sort, $value );
			}
			ksort( $value, SORT_STRING );
			return (object) array_map( $sort, $value );
		};
		return (string) json_encode( $sort( $body ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	}

	/** @param array<string,string> $query */
	private function get( SignedDevice $device, string $path, array $query = array() ): RouteAnswer {
		$this->signIn( 0 );
		return RestRouteHarness::dispatch( RestRouteHarness::signed( $device, 'GET', self::MOBILE . $path, null, $query ) );
	}

	/** @param array<string,mixed> $body */
	private function post( SignedDevice $device, string $path, array $body ): RouteAnswer {
		return $this->send( $device, 'POST', $path, $body );
	}

	/** @param array<string,mixed>|null $body */
	private function send( SignedDevice $device, string $method, string $path, ?array $body ): RouteAnswer {
		$this->signIn( 0 );
		return RestRouteHarness::dispatch( RestRouteHarness::signed( $device, $method, self::MOBILE . $path, null === $body ? null : $this->canonical( $body ) ) );
	}

	/**
	 * A request from the WordPress screens: JSON.stringify() of the form's values.
	 *
	 * @param array<string,mixed>|null $body
	 */
	private function browser( string $method, string $path, ?array $body = null ): RouteAnswer {
		return RestRouteHarness::dispatch( RestRouteHarness::request( $method, self::CONSOLE . $path, null === $body ? null : (string) json_encode( $body, JSON_THROW_ON_ERROR ) ) );
	}

	private function assertRefused( int $status, string $code, RouteAnswer $answer, string $case = '' ): void {
		self::assertSame( $code, $answer->errorCode, $case . ' ' . $answer->errorMessage );
		self::assertSame( $status, $answer->status, $case );
		self::assertNull( $answer->json, $case );
		self::assertSame( '', $answer->bytes, $case );
	}

	/**
	 * @param array<string,mixed> $state GET /territory-servant.
	 * @return array<string,mixed>
	 */
	private function cardState( array $state, string $territory_id ): array {
		foreach ( $state['cardStates'] as $card ) {
			if ( $card['territoryId'] === $territory_id ) {
				return $card;
			}
		}
		self::fail( "No card state for $territory_id." );
	}

	/** Same keys, in any order, and the same JSON type for every value; null stands for "nothing". */
	private function assertSameShape( mixed $expected, mixed $actual, string $path ): void {
		if ( is_array( $expected ) ) {
			self::assertIsArray( $actual, $path );
			if ( array_is_list( $expected ) ) {
				self::assertTrue( array_is_list( $actual ), $path );
				if ( array() !== $expected ) {
					self::assertNotSame( array(), $actual, "$path is empty" );
					foreach ( $actual as $index => $entry ) {
						$this->assertSameShape( $expected[0], $entry, "$path[$index]" );
					}
				}
				return;
			}
			self::assertEqualsCanonicalizing( array_keys( $expected ), array_keys( $actual ), $path );
			foreach ( $expected as $key => $value ) {
				$this->assertSameShape( $value, $actual[ $key ], "$path.$key" );
			}
			return;
		}
		if ( null === $expected || null === $actual ) {
			return;
		}
		self::assertSame( get_debug_type( $expected ), get_debug_type( $actual ), $path );
	}
}
