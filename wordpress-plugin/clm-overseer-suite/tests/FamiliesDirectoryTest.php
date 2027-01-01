<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Input;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/FamiliesSite.php';

/**
 * The Families tab, in the apps and in WordPress: who is in which family, and
 * nothing from an emergency record or an invitation.
 *
 * What the apps read and send is contracts/fixtures/mobile-families-v1.json.
 */
final class FamiliesDirectoryTest extends TestCase {
	use FamiliesSite;

	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->openSite();
		$this->fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-families-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
		$this->person( self::ALEX, 'Alex', 'Example', 1 );
		$this->person( self::JORDAN, 'Jordan', 'Example', 1 );
		$this->person( self::SAM, 'Sam', 'Sample', 2, array( 'leave_date' => '2026-01-31' ) );
		foreach ( $this->fixture['families']['families'] as $family ) {
			$this->family( $family['id'], $family['name'], $family['groupId'], self::EXAMPLE === $family['id'] ? $this->fixture['familyDetail']['notes'] : '' );
			$this->sql->query( "UPDATE wp_clm_emergency_families SET created_at = '{$family['createdAt']}', updated_at = '{$family['updatedAt']}' WHERE id = '{$family['id']}'" );
			foreach ( $family['members'] as $member ) {
				$this->member( $family['id'], $member['participantId'], $member['isPrimaryContact'], $member['canReportForFamily'], $member['relationship'], $member['id'] );
			}
		}
		$this->record( self::EXAMPLE, 1, 'overseer_entry', '2026-01-02 08:00:00' );
		$this->put( 'emergency_invites', array( 'id' => 'invite-1', 'family_id' => self::EXAMPLE, 'group_id' => 1, 'token_hash' => str_repeat( 'a', 64 ), 'expires_at' => '2099-01-01 00:00:00' ) );
		$this->family( 'family-3', 'Elsewhere family', 3 );
		$this->sql->statements = array();
	}

	protected function assertPostConditions(): void {
		self::assertSame( array(), $this->logged );
	}

	protected function tearDown(): void {
		$this->closeSite();
	}

	/** @return list<string> The statements that touch one table. */
	private function touching( string $table ): array {
		return array_values( array_filter( $this->sql->statements, static fn ( string $sql ): bool => str_contains( $sql, 'wp_clm_' . $table ) ) );
	}

	public function test_the_apps_list_and_detail_are_the_shared_fixture_and_read_no_emergency_details(): void {
		$list = $this->call( $this->admin(), 'GET', '/families' );
		self::assertSame( 200, $list->status, $list->errorMessage );
		self::assertSame( $this->fixture['families'], $list->json );

		$detail = $this->call( $this->admin(), 'GET', '/families/' . self::EXAMPLE );
		self::assertSame( 200, $detail->status, $detail->errorMessage );
		self::assertEqualsCanonicalizing( array_keys( $this->fixture['familyDetail'] ), array_keys( $detail->json ) );
		self::assertEquals( $this->fixture['familyDetail'], $detail->json );

		foreach ( array( 'emergency_records', 'emergency_invites', 'emergency_deletion_requests' ) as $table ) {
			self::assertSame( array(), $this->touching( $table ), $table );
		}
		// The list reads no notes; opening one family's notes is in the audit log.
		self::assertStringNotContainsString( 'private_payload', implode( ' ', array_filter( $this->touching( 'emergency_families' ), static fn ( string $sql ): bool => str_contains( $sql, 'ORDER BY' ) ) ) );
		self::assertSame( array( 'emergency.family.reveal', 'mobile.families.list' ), $this->sql->get_col( "SELECT DISTINCT action_name FROM wp_clm_audit_log WHERE action_name LIKE '%famil%' ORDER BY action_name" ) );
	}

	public function test_a_family_without_notes_has_null(): void {
		$detail = $this->call( $this->admin(), 'GET', '/families/' . self::SAMPLE );
		self::assertSame( array( 200, null ), array( $detail->status, $detail->json['notes'] ) );
	}

	public function test_a_family_is_added_changed_and_deleted_without_reading_emergency_details(): void {
		$this->person( 'casey', 'Casey', 'Sample', 2 );
		$new     = array( 'groupId' => 2, 'name' => 'New family', 'notes' => 'Two dogs.', 'members' => array( array( 'participantId' => 'casey', 'relationship' => '', 'isPrimaryContact' => true, 'canReportForFamily' => true ) ) );
		$created = $this->call( $this->admin(), 'POST', '/families', $new );
		self::assertSame( 201, $created->status, $created->errorMessage );
		self::assertEqualsCanonicalizing( array_keys( $this->fixture['familyDetail'] ), array_keys( $created->json ) );
		self::assertSame( array( 'Group 2', 'New family', 'Two dogs.', 1, 'casey', true, true ), array( $created->json['groupLabel'], $created->json['name'], $created->json['notes'], $created->json['memberCount'], $created->json['members'][0]['participantId'], $created->json['members'][0]['isPrimaryContact'], $created->json['members'][0]['canReportForFamily'] ) );

		// What the app did not load, it leaves out: the notes stay.
		$changed = $this->call( $this->admin(), 'PATCH', '/families/' . self::EXAMPLE, array_diff_key( array( 'name' => 'Renamed family' ) + $this->fixture['familyWriteRequest'], array( 'notes' => true ) ) );
		self::assertSame( 200, $changed->status, $changed->errorMessage );
		self::assertSame( array( 'Renamed family', $this->fixture['familyDetail']['notes'] ), array( $changed->json['name'], $changed->json['notes'] ) );
		self::assertSame( array_column( $this->fixture['familyWriteRequest']['members'], 'participantId' ), array_column( $changed->json['members'], 'participantId' ) );
		self::assertSame( array(), $this->touching( 'emergency_records' ) );
		self::assertSame( array(), $this->touching( 'emergency_invites' ) );

		$deleted = $this->call( $this->admin(), 'POST', '/families/' . self::EXAMPLE . '/delete', new stdClass() );
		self::assertSame( array( 200, $this->fixture['familyDelete'] ), array( $deleted->status, $deleted->json ) );
		self::assertSame( array( 0, 0, 0 ), array_map( fn ( string $table ): int => (int) $this->sql->get_var( "SELECT COUNT(*) FROM wp_clm_{$table} WHERE family_id = '" . self::EXAMPLE . "'" ), array( 'emergency_family_members', 'emergency_records', 'emergency_invites' ) ) );
		self::assertSame( array( 404, 'clm_not_found' ), self::outcome( $this->call( $this->admin(), 'GET', '/families/' . self::EXAMPLE ) ) );
	}

	public function test_a_family_somebody_changed_since_it_was_opened_is_left_as_it_is(): void {
		$opened = $this->call( $this->admin(), 'GET', '/families/' . self::EXAMPLE )->json;
		self::assertTrue( $opened['checksVersion'] );
		$change = array( 'name' => 'Newer family' ) + $this->fixture['familyWriteRequest'];
		$first  = $this->call( $this->admin(), 'PATCH', '/families/' . self::EXAMPLE, $change + array( 'expectedUpdatedAt' => $opened['updatedAt'] ) );
		self::assertSame( 200, $first->status, $first->errorMessage );

		$late = array( 'name' => 'Older family' ) + $this->fixture['familyWriteRequest'] + array( 'expectedUpdatedAt' => $opened['updatedAt'] );
		self::assertSame( array( 409, 'clm_stale_row' ), self::outcome( $this->call( $this->admin(), 'PATCH', '/families/' . self::EXAMPLE, $late ) ) );
		self::assertSame( array( 409, 'clm_stale_row' ), self::outcome( $this->call( $this->admin(), 'PATCH', '/emergency-families/' . self::EXAMPLE, $late ) ) );
		self::assertSame( array( 409, 'clm_stale_row' ), self::outcome( $this->browser( self::SECRETARY, 'PATCH', '/emergency/families/' . self::EXAMPLE, $late ) ) );
		self::assertSame( array( 400, 'clm_invalid_request' ), self::outcome( $this->call( $this->admin(), 'PATCH', '/families/' . self::EXAMPLE, array( 'expectedUpdatedAt' => 'yesterday' ) + $late ) ) );
		self::assertSame( 'Newer family', $this->call( $this->admin(), 'GET', '/families/' . self::EXAMPLE )->json['name'] );

		// Two saves in one second still have two versions, and an app that sends none saves as before.
		$second = $this->call( $this->admin(), 'PATCH', '/families/' . self::EXAMPLE, array( 'expectedUpdatedAt' => $first->json['updatedAt'] ) + $late );
		self::assertSame( 200, $second->status, $second->errorMessage );
		self::assertGreaterThan( $first->json['updatedAt'], $second->json['updatedAt'] );
		self::assertSame( 200, $this->call( $this->admin(), 'PATCH', '/families/' . self::EXAMPLE, $change )->status );
	}

	public function test_a_member_who_is_inactive_or_has_left_is_not_current(): void {
		$this->person( 'casey', 'Casey', 'Sample', 2, array( 'active' => 0 ) );
		$this->person( 'robin', 'Robin', 'Sample', 2, array( 'leave_date' => Input::today() ) );
		$this->member( self::SAMPLE, 'casey' );
		$this->member( self::SAMPLE, 'robin' );
		$members = array_column( $this->call( $this->admin(), 'GET', '/families' )->json['families'][0]['members'], 'current', 'firstName' );
		self::assertSame( array( 'Casey' => false, 'Robin' => true, 'Sam' => false ), $members, 'The last day still counts.' );
	}

	/** @return array<string,array{0:string,1:string,2:array<string,mixed>|null}> */
	public static function routes(): array {
		$family = '/families/' . self::EXAMPLE;
		return array(
			'list'   => array( 'GET', '/families', null ),
			'detail' => array( 'GET', $family, null ),
			'create' => array( 'POST', '/families', array( 'groupId' => 1, 'name' => 'New family', 'members' => array() ) ),
			'update' => array( 'PATCH', $family, array( 'name' => 'Other family' ) ),
			'delete' => array( 'POST', $family . '/delete', array() ),
		);
	}

	/** @param array<string,mixed>|null $body */
	#[DataProvider( 'routes' )]
	public function test_someone_who_may_only_view_is_refused( string $method, string $path, ?array $body ): void {
		$body = null === $body ? null : (object) $body;
		self::assertSame( array( 403, 'clm_forbidden' ), self::outcome( $this->call( $this->admin( self::VIEWER ), $method, $path, $body ) ) );
		// Without any emergency right the login itself is refused, as on every emergency:read route.
		self::assertSame( array( 401, 'clm_mobile_auth_failed' ), self::outcome( $this->call( $this->admin( self::OVERSEER ), $method, $path, $body ) ) );
		// A publisher's own phone, and an administrator's without the scope.
		foreach ( array( $this->phone( self::ALEX ), $this->phone( null, self::SECRETARY, 'schedule:read' ) ) as $phone ) {
			self::assertSame( array( 403, 'clm_mobile_scope_forbidden' ), self::outcome( $this->call( $phone, $method, $path, $body ) ) );
		}
		self::assertSame( 3, (int) $this->sql->get_var( 'SELECT COUNT(*) FROM wp_clm_emergency_families' ) );
		self::assertSame( 'Example family', $this->sql->get_var( "SELECT name FROM wp_clm_emergency_families WHERE id = '" . self::EXAMPLE . "'" ) );
	}

	public function test_only_the_accounts_own_groups_are_listed_and_opened(): void {
		self::assertSame( array( 403, 'clm_group_forbidden' ), self::outcome( $this->call( $this->admin(), 'GET', '/families/family-3' ) ) );
		self::assertSame( array( 403, 'clm_group_forbidden' ), self::outcome( $this->browser( self::SECRETARY, 'GET', '/families', null, array( 'groupId' => '3' ) ) ) );

		// Fewer groups than before, on the same phone.
		$this->db->userGroups[ self::SECRETARY ] = array( 2 );
		$fewer                                   = $this->call( $this->admin(), 'GET', '/families' );
		self::assertSame( array( array( array( 'id' => 2, 'label' => 'Group 2' ) ), array( self::SAMPLE ) ), array( $fewer->json['groups'], array_column( $fewer->json['families'], 'id' ) ) );
		self::assertSame( array( 403, 'clm_group_forbidden' ), self::outcome( $this->call( $this->admin(), 'GET', '/families/' . self::EXAMPLE ) ) );
	}

	public function test_wordpress_shows_the_same_families_and_the_notes_only_in_the_detail(): void {
		$list = $this->browser( self::SECRETARY, 'GET', '/families' );
		self::assertSame( 200, $list->status, $list->errorMessage );
		self::assertSame( $this->fixture['families']['families'], $list->json );
		self::assertSame( array( self::SAMPLE ), array_column( $this->browser( self::SECRETARY, 'GET', '/families', null, array( 'groupId' => '2' ) )->json, 'id' ) );

		$detail = $this->browser( self::SECRETARY, 'GET', '/families/' . self::EXAMPLE );
		self::assertEquals( $this->fixture['familyDetail'], $detail->json );
		self::assertSame( array(), $this->touching( 'emergency_records' ) );
		self::assertSame( array(), $this->touching( 'emergency_invites' ) );

		foreach ( array( '/families', '/families/' . self::EXAMPLE ) as $path ) {
			self::assertSame( 403, $this->browser( self::VIEWER, 'GET', $path )->status, $path );
		}
	}

	public function test_the_notes_are_only_given_when_opening_them_can_be_audited(): void {
		$this->sql->failWritesTo = 'clm_audit_log';
		$detail                  = $this->browser( self::SECRETARY, 'GET', '/families/' . self::EXAMPLE );
		self::assertSame( array( 500, null ), array( $detail->status, $detail->json ) );
		$this->logged = array();
	}

	public function test_letting_a_member_send_reports_still_needs_the_field_service_right(): void {
		$this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY, array_diff( Capabilities::secretary_defaults(), array( Capabilities::MANAGE_FIELD_SERVICE ) ) );
		$change                                    = $this->fixture['familyWriteRequest'];
		$change['members'][1]['canReportForFamily'] = true;
		self::assertSame( array( 403, 'clm_group_forbidden' ), self::outcome( $this->call( $this->admin(), 'PATCH', '/families/' . self::EXAMPLE, $change ) ) );
	}

	public function test_a_family_with_members_or_a_record_is_sent_to_the_group_builder_to_change_its_group(): void {
		$this->person( 'casey', 'Casey', 'Sample', 2 );
		$this->family( 'record-only', 'Record only family', 1 );
		$this->record( 'record-only', 1, 'overseer_entry', '2026-01-02 08:00:00' );
		foreach ( array( self::EXAMPLE, 'record-only' ) as $family_id ) {
			$moved = $this->browser( self::SECRETARY, 'PATCH', '/emergency/families/' . $family_id, array( 'groupId' => 2, 'members' => array() ) );
			self::assertSame( array( 409, 'clm_rekey_required' ), self::outcome( $moved ) );
			self::assertSame( 'A family with members or emergency information cannot change its group here. To move the whole family, go to Groups in WordPress, choose Group builder and move all its members together.', $moved->errorMessage );
			self::assertSame( '1', $this->sql->get_var( "SELECT group_id FROM wp_clm_emergency_families WHERE id = '{$family_id}'" ) );
		}
		self::assertSame( '2', $this->sql->get_var( "SELECT COUNT(*) FROM wp_clm_emergency_family_members WHERE family_id = '" . self::EXAMPLE . "'" ) );
		// The button is called that on the Groups screen.
		self::assertStringContainsString( "button('Group builder', () => renderGroupBuilder()", (string) file_get_contents( __DIR__ . '/../assets/admin-app.js' ) );
	}

	public function test_the_fixture_names_every_route_with_its_body(): void {
		$source = (string) file_get_contents( __DIR__ . '/../includes/Rest/Mobile_Routes.php' );
		foreach ( $this->fixture['routes'] as $name => $route ) {
			$path = str_replace( array( '/clm-mobile/v1', '{familyId}' ), array( '', '(?P<id>[A-Za-z0-9_-]{1,64})' ), $route['path'] );
			self::assertMatchesRegularExpression( '#' . preg_quote( "'{$path}',", '#' ) . "\\s*'{$route['method']}',\\s*'emergency:read',#", $source, $name );
			if ( array() !== ( $route['bodyKeys'] ?? array() ) ) {
				self::assertStringContainsString( "array( '" . implode( "', '", $route['bodyKeys'] ) . "' ), 65536", $source, $name );
			}
		}
	}

	public function test_every_text_says_family_and_never_household(): void {
		$found = array();
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/includes', FilesystemIterator::SKIP_DOTS ) );
		foreach ( array( ...array_map( 'strval', iterator_to_array( $files, false ) ), ...(array) glob( dirname( __DIR__ ) . '/templates/*.php' ) ) as $file ) {
			if ( 'Shepherding_Calls.php' === basename( $file ) ) {
				continue; // The household an elder visits is a list of publishers there, not a family.
			}
			// A text has another word next to it; a key, a table or a column has not.
			foreach ( token_get_all( (string) file_get_contents( $file ) ) as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML ), true ) && 1 === preg_match( '/\w+ households?\b|\bhouseholds? \w+/i', $token[1], $text ) ) {
					$found[] = basename( $file ) . ': ' . $text[0];
				}
			}
		}
		self::assertSame( array( 'Public_Forms.php: my household' ), $found, 'Only the consent sentence, whose hash is stored with every consent, keeps the word.' );
	}

	public function test_two_groups_with_the_same_name_stay_apart_and_families_are_by_name(): void {
		$this->sql->query( "UPDATE wp_clm_groups SET label = 'North', display_order = 1 WHERE id IN (1, 2)" );
		$this->family( 'family-a', 'A family', 2 );
		$this->family( 'family-b', 'Another family', 1 );
		$families = $this->call( $this->admin(), 'GET', '/families' )->json['families'];
		self::assertSame( array( 'Another family', 'Example family', 'A family', 'Sample family' ), array_column( $families, 'name' ) );
		self::assertSame( array( 1, 1, 2, 2 ), array_column( $families, 'groupId' ) );
	}
}
