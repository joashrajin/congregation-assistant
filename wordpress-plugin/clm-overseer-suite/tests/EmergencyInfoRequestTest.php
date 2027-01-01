<?php

declare(strict_types=1);

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Emergency_Info_Request;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Public_Forms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/FamiliesSite.php';

/**
 * Asking every family to look at its emergency information: who is asked, who
 * has answered and how, and what is next for the others.
 *
 * What the apps read and send is contracts/fixtures/mobile-emergency-info-request-v1.json.
 */
final class EmergencyInfoRequestTest extends TestCase {
	use FamiliesSite;

	/** Long before and long after this test runs: the plugin stamps real time. */
	private const EARLIER = '2025-06-01 08:00:00';
	private const ASKED   = '2026-01-10 08:00:00';
	private const LATER   = '2026-01-12 08:00:00';
	/** The request for every family of the congregation needs every group. */
	private const EVERY_GROUP = array( 1, 2, 3 );

	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->openSite();
		$this->db->userGroups[ self::SECRETARY ] = self::EVERY_GROUP;
		$this->fixture                           = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-emergency-info-request-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
	}

	protected function assertPostConditions(): void {
		self::assertSame( array(), $this->logged );
	}

	protected function tearDown(): void {
		$this->closeSite();
	}

	/** Alex is the primary contact, Jordan is only a member, and both have the app. */
	private function exampleFamily( string $updated_at = self::EARLIER, string $source = 'publisher_app' ): void {
		$this->person( self::ALEX, 'Alex', 'Example', 1 );
		$this->person( self::JORDAN, 'Jordan', 'Example', 1 );
		$this->family( self::EXAMPLE, 'Example family', 1 );
		$this->member( self::EXAMPLE, self::ALEX, true );
		$this->member( self::EXAMPLE, self::JORDAN );
		$this->app( 'phone-alex', self::ALEX );
		$this->app( 'phone-jordan', self::JORDAN );
		if ( '' !== $updated_at ) {
			$this->record( self::EXAMPLE, 1, $source, $updated_at );
		}
	}

	/** The family of Sam, who may only send its reports and has the app. */
	private function sampleFamily(): void {
		$this->person( self::SAM, 'Sam', 'Sample', 2 );
		$this->family( self::SAMPLE, 'Sample family', 2 );
		$this->member( self::SAMPLE, self::SAM, false, true );
		$this->app( 'phone-sam', self::SAM );
	}

	/** @return array<string,mixed> */
	private function console( int $user_id = self::SECRETARY ): array {
		$answer = $this->browser( $user_id, 'GET', '/emergency/info-request' );
		self::assertSame( 200, $answer->status, $answer->errorMessage );
		return $answer->json;
	}

	/** Saves the request as the WordPress screen does, from what it was just shown. */
	private function save( array $change = array() ): RouteAnswer {
		$request = $this->console()['request'];
		return $this->browser( self::SECRETARY, 'PUT', '/emergency/info-request', $change + array( 'enabled' => $request['enabled'], 'message' => $request['message'], 'expectedVersion' => $request['version'] ) );
	}

	/** @return array<string,mixed>|null What the person's phone is asked. */
	private function asked( string $participant_id ): ?array {
		$me = $this->call( $this->phone( $participant_id ), 'GET', '/me' );
		self::assertSame( 200, $me->status, $me->errorMessage );
		self::assertTrue( ! array_key_exists( 'emergencyInfoRequest', $me->json ) || null !== $me->json['emergencyInfoRequest'], 'Left out, never null.' );
		return $me->json['emergencyInfoRequest'] ?? null;
	}

	/** @return array<string,mixed> The metadata of the last audit entry of one action. */
	private function audited( string $action ): array {
		return json_decode( (string) $this->sql->get_var( "SELECT metadata FROM wp_clm_audit_log WHERE action_name = '{$action}' ORDER BY id DESC LIMIT 1" ), true, 8, JSON_THROW_ON_ERROR );
	}

	private function recordUpdatedAt( string $family_id = self::EXAMPLE ): string {
		return (string) $this->sql->get_var( "SELECT updated_at FROM wp_clm_emergency_records WHERE family_id = '{$family_id}'" );
	}

	// ----- What a phone is asked. -----

	public function test_the_primary_contact_is_asked_as_the_contract_has_it(): void {
		$expected = $this->fixture['me']['emergencyInfoRequest'];
		$this->exampleFamily( $this->fixture['confirmRequest']['expectedUpdatedAt'] );
		$this->storeRequest( array( 'message' => $expected['message'], 'revision' => $expected['revision'], 'requestedAt' => $expected['requestedAt'] ) );
		self::assertSame( $expected, $this->asked( self::ALEX ) );
		self::assertNull( $this->asked( self::JORDAN ), 'A member who may not change the details is not asked.' );
	}

	public function test_a_phone_is_not_asked_once_it_is_answered_switched_off_or_without_a_family(): void {
		$this->exampleFamily( self::LATER );
		$this->sampleFamily();
		$this->person( 'casey', 'Casey', 'Sample', 2 );
		$this->storeRequest( array( 'requestedAt' => self::ASKED ) );
		self::assertNull( $this->asked( self::ALEX ), 'Saved after everyone was asked.' );
		self::assertNull( $this->asked( 'casey' ) );
		self::assertFalse( $this->asked( self::SAM )['hasRecord'], 'Who may send the family\'s reports may answer for it.' );

		$this->storeRequest( array( 'enabled' => false ) );
		self::assertNull( $this->asked( self::SAM ) );
	}

	public function test_an_administrators_own_phone_is_asked_for_their_family(): void {
		$this->exampleFamily();
		$this->storeRequest( array( 'requestedAt' => self::ASKED ) );
		$this->db->links[ self::SECRETARY ] = array( 'participant_id' => self::ALEX, 'group_id' => 1, 'first_name' => 'Alex', 'last_name' => 'Example' );
		$me                                 = $this->call( $this->phone( self::ALEX, self::SECRETARY ), 'GET', '/me' );
		self::assertSame( self::EXAMPLE, $me->json['emergencyInfoRequest']['familyId'] ?? null, $me->errorMessage );
	}

	public function test_someone_who_has_left_is_not_asked(): void {
		$this->exampleFamily();
		$this->storeRequest( array( 'requestedAt' => self::ASKED ) );
		self::assertNotNull( Emergency_Info_Request::pending_for_participant( self::ALEX ) );
		$this->sql->query( "UPDATE wp_clm_participants SET leave_date = '2026-01-31' WHERE id = '" . self::ALEX . "'" );
		self::assertNull( Emergency_Info_Request::pending_for_participant( self::ALEX ) );
		self::assertNull( Emergency_Info_Request::pending_for_participant( '' ) );
	}

	public function test_a_broken_request_never_stops_the_app_or_the_families(): void {
		$this->exampleFamily();
		$this->storeSetting( '{"enabled":"yes"' );
		self::assertNull( $this->asked( self::ALEX ) );
		self::assertSame( array( 'mobile_me emergency_info_request_unreadable' ), $this->logged );
		self::assertSame( array( 'Example family' ), array_column( $this->browser( self::SECRETARY, 'GET', '/families' )->json, 'name' ) );
		self::assertSame( array( 'Example family' ), array_column( $this->browser( self::SECRETARY, 'GET', '/emergency/families' )->json, 'name' ) );
		self::assertSame( 200, $this->call( $this->phone( self::ALEX ), 'GET', '/self-emergency-info' )->status );
		self::assertSame( 500, $this->browser( self::SECRETARY, 'GET', '/emergency/info-request' )->status, 'Only the request itself says that it cannot be read.' );
		$this->logged = array();
	}

	// ----- "Still up to date". -----

	public function test_confirming_answers_the_request_and_gives_the_version_for_the_next_save(): void {
		$this->exampleFamily();
		$this->storeRequest( array( 'requestedAt' => self::ASKED ) );
		$phone     = $this->phone( self::ALEX );
		$confirmed = $this->call( $phone, 'POST', '/self-emergency-info/confirm', array( 'expectedUpdatedAt' => self::EARLIER ) );
		self::assertSame( 200, $confirmed->status, $confirmed->errorMessage );
		self::assertSame( array( 'updatedAt' => $confirmed->json['updatedAt'] ) + $this->fixture['confirmResponse'], array( 'updatedAt' => $confirmed->json['updatedAt'] ) + $confirmed->json );
		self::assertSame( $this->recordUpdatedAt(), $confirmed->json['updatedAt'] );
		self::assertGreaterThan( self::ASKED, $confirmed->json['updatedAt'] );
		self::assertNull( $this->asked( self::ALEX ) );

		// The form that was open keeps working with the new version, and only with that one.
		$details = self::details();
		self::assertSame( array( 409, 'clm_stale_row' ), self::outcome( $this->call( $phone, 'PUT', '/self-emergency-info', $details + array( 'expectedUpdatedAt' => self::EARLIER ) ) ) );
		$saved = $this->call( $phone, 'PUT', '/self-emergency-info', array( 'additionalNotes' => 'A new note.' ) + $details + array( 'expectedUpdatedAt' => $confirmed->json['updatedAt'] ) );
		self::assertSame( array( 200, 'A new note.' ), array( $saved->status, $saved->json['payload']['additionalNotes'] ?? null ), $saved->errorMessage );
	}

	public function test_confirming_is_refused_without_a_family_a_record_the_right_or_the_right_version(): void {
		$this->exampleFamily();
		$this->sampleFamily();
		$this->person( 'casey', 'Casey', 'Sample', 2 );
		$confirm = fn ( string $person ): array => self::outcome( $this->call( $this->phone( $person ), 'POST', '/self-emergency-info/confirm', $this->fixture['confirmRequest'] ) );
		self::assertSame( array( 409, 'clm_stale_row' ), $confirm( self::ALEX ) );
		self::assertSame( array( 403, 'clm_emergency_not_primary' ), $confirm( self::JORDAN ) );
		self::assertSame( array( 409, 'clm_emergency_record_missing' ), $confirm( self::SAM ) );
		self::assertSame( array( 409, 'clm_emergency_no_family' ), $confirm( 'casey' ) );
		self::assertSame( self::EARLIER, $this->recordUpdatedAt() );
		self::assertSame( 400, $this->call( $this->phone( self::ALEX ), 'POST', '/self-emergency-info/confirm', new stdClass() )->status );
	}

	// ----- What is next for every family. -----

	public function test_every_family_has_one_next_step_and_the_counts_add_up(): void {
		$this->storeRequest( array( 'requestedAt' => self::ASKED ) );
		// Each family: its next step, who the app answer is expected from, and its record.
		$cases = array(
			'a-answered'        => array( 'done', null ),
			'b-primary-app'     => array( 'app', 'primary' ),
			'c-reporter-app'    => array( 'app', 'reporter' ),
			'd-overseer-typed'  => array( 'overseer', null ),
			'e-imported'        => array( 'overseer', null ),
			'f-own-form'        => array( 'link', null ),
			'g-own-app-before'  => array( 'link', null ),
			'h-deleted-record'  => array( 'link', null ),
			'i-nothing'         => array( 'link', null ),
			'j-primary-left'    => array( 'link', null ),
			'k-inactive'        => array( 'link', null ),
			'l-phone-gone'      => array( 'link', null ),
			'm-login-ran-out'   => array( 'link', null ),
			'n-no-members'      => array( 'link', null ),
			'o-member-with-app' => array( 'link', null ),
			'p-typed-with-app'  => array( 'app', 'primary' ),
		);
		$left  = array( 'j-primary-left' => array( 'leave_date' => '2026-01-31' ), 'k-inactive' => array( 'active' => 0 ) );
		$phone = array( 'l-phone-gone' => array( 'revoked_at' => '2026-01-01 00:00:00' ), 'm-login-ran-out' => array( 'refresh_expires_at' => '2026-01-01 00:00:00' ) );
		foreach ( array_keys( $cases ) as $id ) {
			$this->family( $id, $id, 1 );
			if ( 'n-no-members' === $id ) {
				continue;
			}
			$this->person( 'person-' . $id, 'Pat', $id, 1, $left[ $id ] ?? array() );
			$this->member( $id, 'person-' . $id, 'o-member-with-app' !== $id );
			if ( isset( $left[ $id ] ) || isset( $phone[ $id ] ) || in_array( $id, array( 'a-answered', 'b-primary-app', 'o-member-with-app', 'p-typed-with-app' ), true ) ) {
				$this->app( 'phone-' . $id, 'person-' . $id, $phone[ $id ] ?? array() );
			}
			if ( isset( $left[ $id ] ) ) {
				$this->person( 'stays-' . $id, 'Casey', $id, 1 );
				$this->member( $id, 'stays-' . $id );
			}
		}
		$this->person( 'reporter-c', 'Robin', 'Reporter', 1 );
		$this->member( 'c-reporter-app', 'reporter-c', false, true );
		$this->app( 'phone-old-reporter-c', 'reporter-c', array( 'last_seen_at' => '2026-01-01 00:00:00', 'platform' => 'android', 'app_version' => '0.80.0' ) );
		$this->app( 'phone-new-reporter-c', 'reporter-c', array( 'last_seen_at' => '2026-02-01 00:00:00', 'platform' => 'android', 'app_version' => '0.99.0' ) );
		$this->record( 'a-answered', 1, 'publisher_app', self::LATER );
		$this->record( 'd-overseer-typed', 1, 'overseer_entry', self::EARLIER );
		$this->record( 'e-imported', 1, 'legacy_cloud', self::EARLIER );
		$this->record( 'f-own-form', 1, 'public_form', self::EARLIER );
		$this->record( 'g-own-app-before', 1, 'publisher_app', self::EARLIER );
		$this->record( 'h-deleted-record', 1, 'overseer_entry', self::LATER, array( 'deleted_at' => self::LATER ) );
		$this->record( 'p-typed-with-app', 1, 'overseer_entry', self::EARLIER );

		$console  = $this->console();
		$families = array_column( $console['families'], null, 'familyId' );
		self::assertSame( $cases, array_map( static fn ( array $family ): array => array( $family['next'], $family['contact']['role'] ?? null ), $families ) );
		self::assertSame( array( 'total' => 16, 'completed' => 1, 'app' => 3, 'link' => 10, 'overseer' => 2 ), $console['counts'] );

		self::assertSame(
			array( 'familyId' => 'c-reporter-app', 'name' => 'c-reporter-app', 'groupId' => 1, 'groupLabel' => 'Group 1', 'hasRecord' => false, 'recordUpdatedAt' => null, 'completed' => false, 'next' => 'app', 'hasActiveInvite' => false, 'primaryContactName' => 'Pat c-reporter-app', 'contact' => array( 'participantId' => 'reporter-c', 'name' => 'Robin Reporter', 'role' => 'reporter', 'platform' => 'android', 'appVersionLabel' => $families['c-reporter-app']['contact']['appVersionLabel'] ) ),
			$families['c-reporter-app']
		);
		self::assertStringContainsString( '0.99.0', $families['c-reporter-app']['contact']['appVersionLabel'], 'Of two phones, the one seen last.' );
		self::assertSame( array( true, self::LATER ), array( $families['a-answered']['completed'], $families['a-answered']['recordUpdatedAt'] ) );
		self::assertSame( array( false, null ), array( $families['h-deleted-record']['hasRecord'], $families['h-deleted-record']['recordUpdatedAt'] ), 'A row that waits for deletion is no record.' );
		self::assertNull( $families['n-no-members']['primaryContactName'] );
		self::assertNull( $families['o-member-with-app']['primaryContactName'] );
		self::assertSame( array( null, null ), array( $families['j-primary-left']['primaryContactName'], $families['k-inactive']['primaryContactName'] ), 'Nobody is sent to a primary contact who is not in the congregation any more.' );
	}

	public function test_a_family_whose_members_have_all_left_is_not_counted_so_everyone_can_have_answered(): void {
		$this->storeRequest( array( 'requestedAt' => self::ASKED ) );
		$this->exampleFamily( self::LATER );
		$this->family( 'gone', 'Gone family', 1 );
		$this->person( 'gil', 'Gil', 'Gone', 1, array( 'leave_date' => '2026-01-31' ) );
		$this->person( 'ina', 'Ina', 'Gone', 1, array( 'active' => 0 ) );
		$this->member( 'gone', 'gil', true );
		$this->member( 'gone', 'ina' );
		self::assertSame( array( 'total' => 1, 'completed' => 1, 'app' => 0, 'link' => 0, 'overseer' => 0 ), $this->console()['counts'] );
		self::assertSame( array( 'Example family' ), array_column( $this->console()['families'], 'name' ) );
		self::assertSame( 0, $this->console()['unassignedCount'] );
		// It stays where it can be corrected or deleted.
		self::assertContains( 'Gone family', array_column( $this->browser( self::SECRETARY, 'GET', '/families' )->json, 'name' ) );

		// With a record of their own it is still nobody's answer.
		$this->record( 'gone', 1, 'publisher_app', self::LATER );
		self::assertSame( 1, $this->console()['counts']['completed'] );

		// Somebody's last day still counts, and so does a family that has nobody yet.
		$this->sql->query( "UPDATE wp_clm_participants SET leave_date = '" . Input::today() . "' WHERE id = 'gil'" );
		$this->family( 'new', 'New family', 1 );
		self::assertSame( array( 'Example family', 'Gone family', 'New family' ), array_column( $this->console()['families'], 'name' ) );
		self::assertSame( array( 3, 'Gil Gone' ), array( $this->console()['counts']['total'], array_column( $this->console()['families'], 'primaryContactName', 'name' )['Gone family'] ) );
	}

	public function test_before_anyone_is_asked_a_family_with_a_record_is_up_to_date(): void {
		$this->exampleFamily( self::EARLIER, 'overseer_entry' );
		$this->sampleFamily();
		$this->person( 'casey', 'Casey', 'Sample', 2 );
		$this->person( 'gone', 'Gil', 'Gone', 2, array( 'leave_date' => '2026-01-31' ) );
		$this->put( 'emergency_invites', array( 'id' => 'invite-1', 'family_id' => self::SAMPLE, 'group_id' => 2, 'token_hash' => str_repeat( 'a', 64 ), 'expires_at' => '2099-01-01 00:00:00' ) );
		$console = $this->console();
		self::assertSame( array( 'enabled' => false, 'message' => Emergency_Info_Request::DEFAULT_MESSAGE, 'revision' => 0, 'requestedAt' => '', 'version' => '0' ), $console['request'] );
		// The congregation put Group 2 before Group 1.
		self::assertSame( array( 'Sample family' => 'app', 'Example family' => 'done' ), array_column( $console['families'], 'next', 'name' ) );
		self::assertSame( array( true, false ), array_column( $console['families'], 'hasActiveInvite' ) );
		self::assertSame( 1, $console['unassignedCount'], 'Casey, and not Gil, who has left.' );
		self::assertSame( array( 'messageMaxLength' => Notifications::MAX_BODY_CHARS ), $console['limits'] );
	}

	// ----- Switching it on, changing it, asking again and switching it off. -----

	public function test_switching_it_on_tells_everyone_who_can_answer_in_the_app_once(): void {
		$this->exampleFamily();
		$this->app( 'tablet-alex', self::ALEX, array( 'platform' => 'web' ) );
		$this->sampleFamily();
		$this->family( 'no-app', 'No app family', 3 );
		$this->person( 'noa', 'Noa', 'Noapp', 3 );
		$this->member( 'no-app', 'noa', true );

		$answer = $this->save( array( 'enabled' => true, 'message' => $this->fixture['inboxItem']['body'] ) );
		self::assertSame( 200, $answer->status, $answer->errorMessage );
		self::assertSame( array( 2, true, 1, '1' ), array( $answer->json['notified'], $answer->json['request']['enabled'], $answer->json['request']['revision'], $answer->json['request']['version'] ) );
		self::assertSame( array( self::ALEX, self::SAM ), $this->unread(), 'One each, whatever the number of phones.' );
		self::assertSame( array( 'total' => 3, 'completed' => 0, 'app' => 2, 'link' => 1, 'overseer' => 0 ), $answer->json['counts'] );
		$item = Notifications::list_for_participant( self::ALEX )['items'][0];
		self::assertSame( $this->fixture['inboxItem'], array_intersect_key( $item, $this->fixture['inboxItem'] ) );
		self::assertSame( array( 'revision' => 1, 'status' => 'on', 'asked' => true ), $this->audited( 'emergency_info_request.update' ) );
		self::assertNotNull( $this->asked( self::ALEX ) );
	}

	/** @return array<string,array{0:string}> */
	public static function letters(): array {
		return array(
			'plain'          => array( 'a' ),
			'other alphabet' => array( 'ë' ),
			'emoji'          => array( '🙂' ),
		);
	}

	#[DataProvider( 'letters' )]
	public function test_the_longest_message_arrives_whole_in_the_notification( string $letter ): void {
		$this->exampleFamily();
		$end     = ' Before 1 May.';
		$message = str_repeat( $letter, $this->console()['limits']['messageMaxLength'] - strlen( $end ) ) . $end;
		$answer  = $this->save( array( 'enabled' => true, 'message' => $message ) );
		self::assertSame( 200, $answer->status, $answer->errorMessage );
		self::assertSame( $message, Notifications::list_for_participant( self::ALEX )['items'][0]['body'] );
		self::assertSame( $message, $this->asked( self::ALEX )['message'] );
	}

	public function test_every_save_needs_the_version_the_page_was_loaded_with(): void {
		$this->exampleFamily();
		$body   = array( 'enabled' => true, 'message' => 'Please look at it.', 'expectedVersion' => '0' );
		$put    = fn ( array $change = array() ): RouteAnswer => $this->browser( self::SECRETARY, 'PUT', '/emergency/info-request', $change + $body );
		$stale  = array( 409, 'clm_emergency_info_request_out_of_date' );
		$stored = fn (): array => array( $this->console()['request']['revision'], $this->console()['request']['version'] );
		self::assertSame( '1', $put()->json['request']['version'] );
		self::assertSame( $stale, self::outcome( $put() ), 'The same save sent twice asks nobody again.' );

		// Another page changes the text, and then switches it off: neither asks anybody, and both count as a change.
		$changed = $put( array( 'message' => 'Other words.', 'expectedVersion' => '1' ) );
		self::assertSame( array( 0, 1, '2' ), array( $changed->json['notified'], $changed->json['request']['revision'], $changed->json['request']['version'] ) );
		self::assertSame( array( 'revision' => 1, 'status' => 'on', 'asked' => false ), $this->audited( 'emergency_info_request.update' ) );
		self::assertSame( $stale, self::outcome( $put( array( 'expectedVersion' => '1', 'askAgain' => true ) ) ) );
		self::assertSame( '3', $put( array( 'enabled' => false, 'expectedVersion' => '2' ) )->json['request']['version'] );
		self::assertSame( $stale, self::outcome( $put( array( 'expectedVersion' => '2' ) ) ), 'A page from before it was switched off does not switch it on again.' );
		self::assertSame( array( 1, '3' ), $stored() );

		// Switching it on again asks again.
		self::assertSame( array( 1, 2 ), array( $put( array( 'expectedVersion' => '3' ) )->json['notified'], $stored()[0] ) );
	}

	/** @return array<string,array{0:array<string,mixed>}> */
	public static function invalidSaves(): array {
		$valid = array( 'enabled' => true, 'message' => 'Please look at it.', 'expectedVersion' => '0' );
		return array(
			'no version'         => array( array_diff_key( $valid, array( 'expectedVersion' => true ) ) ),
			'a number'           => array( array( 'expectedVersion' => 0 ) + $valid ),
			'an empty version'   => array( array( 'expectedVersion' => '' ) + $valid ),
			'the revision'       => array( $valid + array( 'expectedRevision' => 0 ) ),
			'no enabled'         => array( array_diff_key( $valid, array( 'enabled' => true ) ) ),
			'enabled as text'    => array( array( 'enabled' => 'yes' ) + $valid ),
			'a too long message' => array( array( 'message' => str_repeat( 'a', Notifications::MAX_BODY_CHARS + 1 ) ) + $valid ),
			'too long in other letters' => array( array( 'message' => str_repeat( 'ë', Notifications::MAX_BODY_CHARS + 1 ) ) + $valid ),
		);
	}

	/** @param array<string,mixed> $body */
	#[DataProvider( 'invalidSaves' )]
	public function test_an_invalid_save_is_refused( array $body ): void {
		self::assertSame( 400, $this->browser( self::SECRETARY, 'PUT', '/emergency/info-request', $body )->status );
		self::assertSame( '0', $this->sql->get_var( 'SELECT COUNT(*) FROM wp_clm_settings' ) );
	}

	public function test_asking_again_replaces_the_old_notification_and_a_form_that_was_open_still_counts(): void {
		$this->exampleFamily();
		$this->sampleFamily();
		$this->save( array( 'enabled' => true ) );
		$again = $this->save( array( 'askAgain' => true ) );
		self::assertSame( array( 200, 2, 2 ), array( $again->status, $again->json['notified'], $again->json['request']['revision'] ) );
		self::assertSame( array( self::ALEX, self::SAM ), $this->unread(), 'One unread notification each, the new one.' );
		self::assertSame( '4', $this->sql->get_var( "SELECT COUNT(*) FROM wp_clm_notifications WHERE kind = 'emergency_info_request'" ) );

		$saved = $this->call( $this->phone( self::ALEX ), 'PUT', '/self-emergency-info', self::details() + array( 'expectedUpdatedAt' => self::EARLIER ) );
		self::assertSame( 200, $saved->status, $saved->errorMessage );
		self::assertNull( $this->asked( self::ALEX ) );
	}

	public function test_switching_it_off_leaves_nobody_with_an_unread_notification(): void {
		$this->exampleFamily();
		$this->sampleFamily();
		$this->save( array( 'enabled' => true ) );
		$this->put( 'notifications', array( 'id' => 'other', 'recipient_participant_id' => self::ALEX, 'kind' => 'assignment_assigned', 'category' => 'midweek_part', 'payload_encrypted' => 'x' ), false );
		$off = $this->save( array( 'enabled' => false ) );
		self::assertSame( array( 200, 0 ), array( $off->status, $off->json['notified'] ) );
		self::assertSame( array(), $this->unread() );
		self::assertNull( $this->sql->get_var( "SELECT read_at FROM wp_clm_notifications WHERE id = 'other'" ), 'Other notifications stay unread.' );
		self::assertNull( $this->asked( self::ALEX ) );
	}

	public function test_notified_is_the_number_that_was_really_recorded(): void {
		$this->exampleFamily();
		$this->sql->failWritesTo = 'clm_notifications';
		$answer                  = $this->save( array( 'enabled' => true ) );
		self::assertSame( array( 200, 0, true ), array( $answer->status, $answer->json['notified'], $answer->json['request']['enabled'] ), 'The request is on all the same.' );
		self::assertSame( array( 'notifications_record emergency_info_request_failed' ), $this->logged );
		$this->logged = array();
	}

	public function test_who_may_see_it_and_who_may_save_it(): void {
		$this->exampleFamily();
		$body = array( 'enabled' => true, 'message' => 'Please look at it.', 'expectedVersion' => '0' );
		self::assertTrue( $this->console()['canSave'] );
		$viewed = $this->console( self::VIEWER );
		self::assertSame( array( false, array( 'Example family' ) ), array( $viewed['canSave'], array_column( $viewed['families'], 'name' ) ) );
		self::assertSame( 403, $this->browser( self::VIEWER, 'PUT', '/emergency/info-request', $body )->status );
		self::assertSame( 403, $this->browser( self::OVERSEER, 'GET', '/emergency/info-request' )->status );

		// It is for the whole congregation, so an account without every group may not save it.
		$this->db->userGroups[ self::SECRETARY ] = array( 1, 2 );
		self::assertFalse( $this->console()['canSave'] );
		self::assertSame( 403, $this->browser( self::SECRETARY, 'PUT', '/emergency/info-request', $body )->status );
		self::assertSame( '0', $this->sql->get_var( 'SELECT COUNT(*) FROM wp_clm_settings' ) );
	}

	// ----- After an answer. -----

	/** @return array<string,array{0:string}> */
	public static function answers(): array {
		return array(
			'saved in the app'         => array( 'save' ),
			'confirmed in the app'     => array( 'confirm' ),
			'entered by an overseer'   => array( 'overseer' ),
			'sent with the secure link' => array( 'link' ),
		);
	}

	private function answerAs( string $how ): RouteAnswer|WP_REST_Response|WP_Error {
		return match ( $how ) {
			'save'     => $this->call( $this->phone( self::ALEX ), 'PUT', '/self-emergency-info', self::details() + array( 'expectedUpdatedAt' => self::EARLIER ) ),
			'confirm'  => $this->call( $this->phone( self::ALEX ), 'POST', '/self-emergency-info/confirm', array( 'expectedUpdatedAt' => self::EARLIER ) ),
			'overseer' => $this->call( $this->admin(), 'PUT', '/emergency-families/' . self::EXAMPLE . '/record', array( 'payload' => self::details() ) ),
			default    => $this->sendSecureForm( self::EXAMPLE, 1 ),
		};
	}

	#[DataProvider( 'answers' )]
	public function test_an_answer_marks_the_familys_notification_read_and_nobody_elses( string $how ): void {
		$this->exampleFamily();
		$this->sampleFamily();
		$this->save( array( 'enabled' => true ) );
		self::assertSame( array( self::ALEX, self::SAM ), $this->unread() );
		$answer = $this->answerAs( $how );
		self::assertContains( $answer instanceof RouteAnswer ? $answer->status : ( $answer instanceof WP_REST_Response ? $answer->get_status() : 0 ), array( 200, 201 ) );
		self::assertSame( array( self::SAM ), $this->unread() );
		self::assertSame( array( 'Sample family' => 'app', 'Example family' => 'done' ), array_column( $this->console()['families'], 'next', 'name' ) );
	}

	public function test_an_overseers_save_never_replaces_what_the_family_saved_meanwhile(): void {
		$this->exampleFamily();
		$older  = array( 'payload' => array( 'contactPhone' => '+1 555 014 8299' ) + self::details() );
		$family = $this->call( $this->phone( self::ALEX ), 'PUT', '/self-emergency-info', array( 'contactPhone' => '+1 555 014 8288' ) + self::details() + array( 'expectedUpdatedAt' => self::EARLIER ) );
		self::assertSame( 200, $family->status, $family->errorMessage );
		$newer = $this->recordUpdatedAt();
		$phone = fn (): string => $this->call( $this->admin(), 'GET', '/emergency-records/record-' . self::EXAMPLE )->json['payload']['contactPhone'];

		// Both were opened before the family's save; one of them when there was no record at all.
		foreach ( array( self::EARLIER, null ) as $opened ) {
			$refused = $this->call( $this->admin(), 'PUT', '/emergency-families/' . self::EXAMPLE . '/record', $older + array( 'expectedUpdatedAt' => $opened ) );
			self::assertSame( array( 409, 'clm_stale_row' ), self::outcome( $refused ) );
			self::assertStringContainsString( 'nothing was saved', $refused->errorMessage );
			self::assertSame( array( 409, 'clm_stale_row' ), self::outcome( $this->browser( self::SECRETARY, 'PUT', '/emergency/families/' . self::EXAMPLE . '/record', $older + array( 'expectedUpdatedAt' => $opened ) ) ) );
		}
		self::assertSame( '+1 555 014 8288', $phone() );
		self::assertSame( $newer, $this->recordUpdatedAt() );

		// Opened again, it can be changed; the next version is always a new one.
		$saved = $this->call( $this->admin(), 'PUT', '/emergency-families/' . self::EXAMPLE . '/record', $older + array( 'expectedUpdatedAt' => $newer ) );
		self::assertSame( 200, $saved->status, $saved->errorMessage );
		self::assertSame( '+1 555 014 8299', $phone() );
		self::assertGreaterThan( $newer, $this->recordUpdatedAt() );
	}

	#[DataProvider( 'answers' )]
	public function test_an_answer_is_saved_even_when_the_notification_cannot_be_marked( string $how ): void {
		$this->exampleFamily();
		$this->save( array( 'enabled' => true ) );
		$this->sql->failWritesTo = 'clm_notifications';
		$answer                  = $this->answerAs( $how );
		self::assertContains( $answer instanceof RouteAnswer ? $answer->status : ( $answer instanceof WP_REST_Response ? $answer->get_status() : 0 ), array( 200, 201 ) );
		self::assertGreaterThan( self::ASKED, $this->recordUpdatedAt() );
		self::assertSame( array( 'notifications_retire emergency_info_request_failed' ), $this->logged );
		$this->logged = array();
	}

	/** @return array<string,array{0:string}> */
	public static function answersForAnotherFamily(): array {
		return array_intersect_key( self::answers(), array( 'entered by an overseer' => true, 'sent with the secure link' => true ) );
	}

	#[DataProvider( 'answersForAnotherFamily' )]
	public function test_an_answer_over_a_row_that_waits_for_deletion_is_not_lost( string $how ): void {
		$this->exampleFamily( '' );
		$this->record( self::EXAMPLE, 1, 'legacy_local', self::EARLIER, array( 'deleted_at' => self::EARLIER ) );
		$this->storeRequest( array( 'requestedAt' => self::ASKED ) );
		$answer = $this->answerAs( $how );
		self::assertContains( $answer instanceof RouteAnswer ? $answer->status : ( $answer instanceof WP_REST_Response ? $answer->get_status() : 0 ), array( 200, 201 ) );
		self::assertNull( $this->sql->get_var( 'SELECT deleted_at FROM wp_clm_emergency_records' ) );
		self::assertSame( array( 'done' ), array_column( $this->console()['families'], 'next' ) );
	}

	public function test_the_secure_link_refuses_exactly_where_the_overseer_is_told_to_ask(): void {
		$this->exampleFamily( self::EARLIER, 'overseer_entry' );
		$this->sql->query( 'DELETE FROM wp_clm_mobile_devices' );
		$this->storeRequest( array( 'requestedAt' => self::ASKED ) );
		self::assertSame( array( 'overseer' ), array_column( $this->console()['families'], 'next' ) );
		self::assertInstanceOf( WP_Error::class, $this->sendSecureForm( self::EXAMPLE, 1 ) );
		self::assertSame( self::EARLIER, $this->recordUpdatedAt() );
		$this->logged = array();
	}

	// ----- After somebody may no longer answer. -----

	/**
	 * A change to Alex's family, and who still has the notification unread. Sam
	 * is the reporter of another family.
	 *
	 * @return array<string,array{0:string,1:?array<string,mixed>,2:list<string>}>
	 */
	public static function familyChanges(): array {
		$member = static fn ( string $id, bool $primary, bool $reports = false ): array => array( 'participantId' => $id, 'relationship' => '', 'isPrimaryContact' => $primary, 'canReportForFamily' => $reports );
		return array(
			'the family is deleted'            => array( 'DELETE', null, array( self::SAM ) ),
			'another primary contact'          => array( 'PATCH', array( 'members' => array( $member( self::ALEX, false ), $member( self::JORDAN, true ) ) ), array( self::SAM ) ),
			'taken out of the family'          => array( 'PATCH', array( 'members' => array( $member( self::JORDAN, true ) ) ), array( self::SAM ) ),
			'still sends the familys reports'  => array( 'PATCH', array( 'members' => array( $member( self::ALEX, false, true ), $member( self::JORDAN, true ) ) ), array( self::ALEX, self::SAM ) ),
			'only another name for the family' => array( 'PATCH', array( 'name' => 'Renamed family' ), array( self::ALEX, self::SAM ) ),
		);
	}

	/**
	 * @param array<string,mixed>|null $body
	 * @param list<string>             $unread
	 */
	#[DataProvider( 'familyChanges' )]
	public function test_the_notification_does_not_stay_unread_for_someone_who_may_no_longer_answer( string $method, ?array $body, array $unread ): void {
		$this->exampleFamily();
		$this->sampleFamily();
		$this->save( array( 'enabled' => true ) );
		$this->put( 'notifications', array( 'id' => 'other', 'recipient_participant_id' => self::ALEX, 'kind' => 'assignment_assigned', 'category' => 'midweek_part', 'payload_encrypted' => 'x' ), false );
		self::assertSame( array( self::ALEX, self::SAM ), $this->unread() );
		$changed = $this->browser( self::SECRETARY, $method, '/emergency/families/' . self::EXAMPLE, $body );
		self::assertSame( 200, $changed->status, $changed->errorMessage );
		self::assertSame( $unread, $this->unread() );
		self::assertNull( $this->sql->get_var( "SELECT read_at FROM wp_clm_notifications WHERE id = 'other'" ), 'Other notifications stay unread.' );
	}

	public function test_a_family_is_changed_and_deleted_even_when_the_notification_cannot_be_marked(): void {
		$this->exampleFamily();
		$this->save( array( 'enabled' => true ) );
		$this->sql->failWritesTo = 'clm_notifications';
		self::assertSame( 200, $this->browser( self::SECRETARY, 'PATCH', '/emergency/families/' . self::EXAMPLE, array( 'members' => array() ) )->status );
		self::assertSame( 200, $this->browser( self::SECRETARY, 'DELETE', '/emergency/families/' . self::EXAMPLE )->status );
		self::assertSame( '0', $this->sql->get_var( 'SELECT COUNT(*) FROM wp_clm_emergency_families' ) );
		self::assertSame( array_fill( 0, 2, 'notifications_retire emergency_info_request_failed' ), $this->logged );
		$this->logged = array();
	}

	public function test_a_deleted_record_asks_the_family_again(): void {
		$this->exampleFamily( self::LATER );
		$this->storeRequest( array( 'requestedAt' => self::ASKED ) );
		self::assertNull( $this->asked( self::ALEX ) );
		self::assertSame( 200, $this->browser( self::SECRETARY, 'DELETE', '/emergency/records/record-' . self::EXAMPLE )->status );
		self::assertSame( array( false, self::EXAMPLE ), array( $this->asked( self::ALEX )['hasRecord'], $this->asked( self::ALEX )['familyId'] ) );
	}

	// ----- The secure link's form, as its page sends it. -----

	private function sendSecureForm( string $family_id, int $group_id ): WP_REST_Response|WP_Error {
		$GLOBALS['clm_test_privacy_policy_url']                    = 'https://example.test/privacy/';
		$GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] = 731;
		$GLOBALS['clm_test_posts'][731]                            = new WP_Post( 731 );
		// The form reads its rows as objects.
		$this->db->intercept = array(
			function ( string $method, string $query, array $args, array $call ): mixed {
				if ( 'get_row' !== $method || 'OBJECT' !== ( $call[0] ?? '' ) ) {
					return SignedDeviceWpdb::pass();
				}
				$row = $this->sql->get_row( $this->sql->prepare( $query, ...$args ) );
				return null === $row ? null : (object) $row;
			},
		);
		$secret              = Public_Forms::generate_invite_secret();
		$this->put( 'emergency_invites', array( 'id' => 'invite-' . $family_id, 'family_id' => $family_id, 'group_id' => $group_id, 'token_hash' => $secret['token_hash'], 'expires_at' => '2099-01-01 00:00:00' ) );
		$request = static function ( string $path, array $body, string $csrf = '' ): WP_REST_Request {
			$request = new WP_REST_Request( 'POST', '/clm/v1' . $path );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_header( 'origin', 'https://example.test' );
			$request->set_header( 'sec-fetch-site', 'same-origin' );
			$request->set_header( 'x-clm-csrf', $csrf );
			$request->set_body( (string) json_encode( $body, JSON_THROW_ON_ERROR ) );
			return $request;
		};
		$base64  = static fn ( string $bytes ): string => rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
		$forms   = new Public_Forms( new Crypto() );
		$opened  = $forms->exchange_session( $request( '/public/session', array( 'purpose' => 'emergency', 'token' => $secret['token'] ) ) );
		self::assertInstanceOf( WP_REST_Response::class, $opened );
		$session = ( new ReflectionProperty( WP_REST_Response::class, 'data' ) )->getValue( $opened );
		$cookie  = ( new ReflectionProperty( WP_REST_Response::class, 'headers' ) )->getValue( $opened )['Set-Cookie'];
		self::assertSame( 1, preg_match( '/^([^=]+)=([^;]+)/', $cookie, $pair ) );
		$key        = hash_hkdf( 'sha256', (string) base64_decode( strtr( $secret['token'], '-_', '+/' ) ), 32, 'clm-public-form-transport-v1', (string) base64_decode( strtr( $session['transportSalt'], '-_', '+/' ) ) );
		$iv         = str_repeat( "\x11", 12 );
		$ciphertext = openssl_encrypt( (string) json_encode( self::details() + array( 'consentName' => 'Alex Example', 'consentAccepted' => true ), JSON_THROW_ON_ERROR ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $session['aad'] );
		$cookies    = $_COOKIE;
		try {
			$_COOKIE[ $pair[1] ] = $pair[2];
			return $forms->submit_emergency( $request( '/public/emergency', array( 'envelope' => array( 'v' => 1, 'alg' => 'A256GCM-HKDF-SHA256', 'iv' => $base64( $iv ), 'ciphertext' => $base64( $ciphertext . $tag ) ) ), $session['csrf'] ) );
		} finally {
			$_COOKIE             = $cookies;
			$this->db->intercept = array();
		}
	}
}
