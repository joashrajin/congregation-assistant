<?php
/**
 * A congregation with families, phones and emergency records on the plugin's
 * own tables and SQL (SqliteWpdb), reached through its real routes: signed by a
 * phone (SignedDeviceWpdb) or from a signed-in browser.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Emergency_Info_Request;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Web_Push;

require_once __DIR__ . '/SqliteWpdb.php';
require_once __DIR__ . '/RestRouteHarness.php';

/**
 * The families are those of contracts/fixtures/mobile-families-v1.json: "Sample
 * family" in Group 2, which the congregation put first, and "Example family" in
 * Group 1. Group 3 exists too, but the account of the tests does not have it.
 */
trait FamiliesSite {
	private const SECRETARY = 993401;
	/** An account that sees the emergency information and may not change it. */
	private const VIEWER = 993402;
	/** An account without any emergency permission. */
	private const OVERSEER = 993403;

	private const EXAMPLE = '6f1c2a6e-3b0d-4c55-9a51-0d2f6f7a1001';
	private const SAMPLE  = '6f1c2a6e-3b0d-4c55-9a51-0d2f6f7a1002';
	private const ALEX    = 'a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2001';
	private const JORDAN  = 'a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2002';
	private const SAM     = 'a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2003';

	private const FAMILIES_GLOBALS = array( 'wpdb', 'clm_test_now', 'clm_test_ssl', 'clm_test_current_user_id', 'clm_test_auth_cookie_user_id', 'clm_test_users', 'clm_test_user_meta', 'clm_test_uuid_counter', 'clm_test_actions', 'clm_test_scheduled', 'clm_test_single_events', 'clm_test_options', 'clm_test_transients', 'clm_test_registered_rest_routes', 'clm_test_session_token', 'clm_test_sessions', 'clm_test_privacy_policy_url', 'clm_test_posts', 'current_user' );

	/** What the plugin's SQL runs on. */
	private SqliteWpdb $sql;
	/** The same, behind the signed phones of the tests. */
	private SignedDeviceWpdb $db;
	/** @var array<string,SignedDevice> */
	private array $signed = array();
	/** @var array<string,mixed> */
	private array $before = array();
	/** @var list<string> Failures the plugin caught and only logged. */
	private array $logged = array();

	private function openSite(): void {
		foreach ( self::FAMILIES_GLOBALS as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->sql                        = new SqliteWpdb();
		$this->db                         = new SignedDeviceWpdb( $this->sql );
		$GLOBALS['wpdb']                  = $this->db;
		$GLOBALS['clm_test_ssl']          = true;
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$GLOBALS['clm_test_users']        = array();
		$GLOBALS['clm_test_user_meta']    = array();
		$this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults() );
		$this->account( self::VIEWER, Capabilities::ROLE_GROUP_OVERSEER, array( ...Capabilities::overseer_defaults(), Capabilities::VIEW_EMERGENCY ) );
		$this->account( self::OVERSEER, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults() );
		$this->forgetRequests();
		add_action(
			'clm_overseer_internal_error',
			function ( mixed ...$what ): void {
				$this->logged[] = implode( ' ', array_filter( $what, 'is_string' ) );
			},
			10,
			4
		);
		$this->put( 'groups', array( 'id' => 1, 'public_id' => 'g1', 'label' => 'Group 1', 'display_order' => 2 ) );
		$this->put( 'groups', array( 'id' => 2, 'public_id' => 'g2', 'label' => 'Group 2', 'display_order' => 1 ) );
		$this->put( 'groups', array( 'id' => 3, 'public_id' => 'g3', 'label' => 'Group 3', 'display_order' => 0 ) );
		$this->db->activeGroups = array( 1, 2, 3 );
		foreach ( array( self::SECRETARY, self::VIEWER, self::OVERSEER ) as $user_id ) {
			$this->db->userGroups[ $user_id ] = array( 1, 2 );
		}
		RestRouteHarness::register();
	}

	private function closeSite(): void {
		foreach ( self::FAMILIES_GLOBALS as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$this->forgetRequests();
	}

	private function forgetRequests(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		Notifications::reset_table_exists_cache();
		Web_Push::reset_runtime_caches_for_tests();
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array_diff_key( (array) $cache->getValue(), array_flip( array( self::SECRETARY, self::VIEWER, self::OVERSEER ) ) ) );
	}

	/** @param list<string> $capabilities */
	private function account( int $user_id, string $role, array $capabilities ): void {
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User( $user_id, array( $role ), array_fill_keys( $capabilities, true ) + array_fill_keys( Capabilities::all(), false ) );
	}

	/** @param array<string,mixed> $row */
	private function put( string $table, array $row, bool $updated = true ): void {
		$row += array( 'created_at' => '2025-01-01 00:00:00' ) + ( $updated ? array( 'updated_at' => '2025-01-01 00:00:00' ) : array() );
		self::assertNotFalse( $this->sql->insert( 'wp_clm_' . $table, $row ), $this->sql->last_error );
	}

	/** @param array<string,mixed> $columns */
	private function person( string $id, string $first, string $last, int $group_id, array $columns = array() ): void {
		$this->put( 'participants', $columns + array( 'id' => $id, 'group_id' => $group_id, 'first_name' => $first, 'last_name' => $last, 'gender' => 'M' ) );
		if ( 1 === (int) ( $columns['active'] ?? 1 ) && null === ( $columns['leave_date'] ?? null ) ) {
			$this->db->currentPublishers[] = $id;
		}
	}

	private function family( string $id, string $name, int $group_id, string $notes = '' ): void {
		$this->put( 'emergency_families', array( 'id' => $id, 'group_id' => $group_id, 'name' => $name, 'private_payload_encrypted' => Security::encrypt_json( array( 'notes' => $notes ), 'emergency.family', $id, $group_id ) ) );
	}

	private function member( string $family_id, string $participant_id, bool $primary = false, bool $reports = false, ?string $relationship = null, ?string $id = null ): void {
		$this->put( 'emergency_family_members', array( 'id' => $id ?? 'member-' . $participant_id, 'family_id' => $family_id, 'participant_id' => $participant_id, 'relationship' => $relationship, 'is_primary_contact' => (int) $primary, 'can_report_for_family' => (int) $reports ), false );
	}

	/** @param array<string,mixed> $columns */
	private function record( string $family_id, int $group_id, string $source, string $updated_at, array $columns = array() ): void {
		$id = 'record-' . $family_id;
		$this->put( 'emergency_records', $columns + array( 'id' => $id, 'family_id' => $family_id, 'group_id' => $group_id, 'encrypted_payload' => Security::encrypt_json( self::details(), 'emergency_record', $id, $group_id ), 'source' => $source, 'updated_at' => $updated_at ) );
	}

	/** Connects a phone to a publisher: it is this row that makes them someone with the app. */
	private function app( string $id, string $participant_id, array $columns = array() ): void {
		$this->put(
			'mobile_devices',
			$columns + array(
				'id'                     => $id,
				'mode'                   => 'participant',
				'participant_id'         => $participant_id,
				'scopes'                 => 'schedule:read assignments:self',
				'public_key_der'         => 'key',
				'public_key_fingerprint' => 'fingerprint-' . $id,
				'access_token_hash'      => 'access-' . $id,
				'access_expires_at'      => '2099-01-01 00:00:00',
				'refresh_token_hash'     => 'refresh-' . $id,
				'refresh_expires_at'     => '2099-01-01 00:00:00',
				'device_name'            => 'Phone',
				'platform'               => 'android',
				'app_version'            => '0.99.0',
				'created_by'             => 1,
			)
		);
	}

	/** The emergency details a family sends: every field, and nothing real. */
	private static function details(): array {
		$address = array( 'line1' => '1 Example Street', 'line2' => '', 'unit' => '', 'suburb' => '', 'city' => 'Exampleville', 'province' => '', 'postalCode' => '', 'country' => 'Exampleland', 'latitude' => null, 'longitude' => null );
		return array(
			'contactName'                  => 'Alex Example',
			'contactPhone'                 => '+1 555 014 8200',
			'contactEmail'                 => '',
			'currentAddress'               => $address,
			'emergencyContactName'         => 'Pat Sample',
			'emergencyContactRelationship' => '',
			'emergencyContactPhone'        => '+1 555 014 8201',
			'emergencyContactEmail'        => '',
			'emergencyAddress'             => $address,
			'additionalNotes'              => '',
		);
	}

	/** @param array<string,mixed> $request */
	private function storeRequest( array $request ): void {
		$this->storeSetting( (string) json_encode( $request + array( 'enabled' => true, 'message' => 'Please look at it.', 'revision' => 1, 'requestedAt' => '2026-01-10 08:00:00', 'version' => 1 ), JSON_THROW_ON_ERROR ) );
	}

	private function storeSetting( string $value ): void {
		$this->sql->query( "DELETE FROM wp_clm_settings WHERE setting_key = '" . Emergency_Info_Request::SETTING_KEY . "'" );
		self::assertNotFalse( $this->sql->insert( 'wp_clm_settings', array( 'setting_key' => Emergency_Info_Request::SETTING_KEY, 'setting_value' => $value, 'is_encrypted' => 0, 'updated_at' => '2025-01-01 00:00:00' ) ), $this->sql->last_error );
	}

	/** The person's phone, and the account it belongs to when it is an administrator's. */
	private function phone( ?string $participant_id, ?int $user_id = null, string $scopes = 'schedule:read assignments:self' ): SignedDevice {
		$id = 'signed-' . md5( $participant_id . '|' . $user_id . '|' . $scopes );
		return $this->signed[ $id ] ??= RestRouteHarness::connect( $this->db, $id, array( 'mode' => null === $user_id ? 'participant' : 'admin', 'participant_id' => $participant_id, 'wp_user_id' => $user_id, 'scopes' => $scopes ) );
	}

	private function admin( int $user_id = self::SECRETARY ): SignedDevice {
		return $this->phone( null, $user_id, 'schedule:read emergency:read' );
	}

	/** One signed call to the mobile API. */
	private function call( SignedDevice $phone, string $method, string $path, array|stdClass|null $body = null ): RouteAnswer {
		return RestRouteHarness::dispatch( RestRouteHarness::signed( $phone, $method, '/clm-mobile/v1' . $path, null === $body ? null : (string) json_encode( $body, JSON_THROW_ON_ERROR ) ) );
	}

	/** One call from the WordPress screen of an account. */
	private function browser( int $user_id, string $method, string $path, ?array $body = null, array $query = array() ): RouteAnswer {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		$GLOBALS['clm_test_current_user_id']     = $user_id;
		$GLOBALS['clm_test_auth_cookie_user_id'] = $user_id;
		$GLOBALS['current_user']                 = $GLOBALS['clm_test_users'][ $user_id ];
		$GLOBALS['clm_test_session_token']       = 'families-session';
		$GLOBALS['clm_test_sessions']            = array( $user_id => array( 'families-session' => array( 'login' => time(), 'expiration' => time() + HOUR_IN_SECONDS ) ) );
		Access::refresh_user_group_cache( $user_id );
		return RestRouteHarness::dispatch( RestRouteHarness::request( $method, '/clm/v1' . $path, null === $body ? null : (string) json_encode( $body, JSON_THROW_ON_ERROR ), $query ) );
	}

	/** @return array{0:int,1:string} */
	private static function outcome( RouteAnswer $answer ): array {
		return array( $answer->status, $answer->errorCode );
	}

	/** @return list<string> Who has the request's notification unread. */
	private function unread(): array {
		return $this->sql->get_col( "SELECT recipient_participant_id FROM wp_clm_notifications WHERE kind = 'emergency_info_request' AND read_at IS NULL ORDER BY recipient_participant_id" );
	}
}
