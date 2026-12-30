#!/usr/bin/env php
<?php
/**
 * Pair a phone as every kind of administrator against a real MySQL database.
 *
 * An administrator pairing code was once created with more scopes than the grant column held;
 * wpdb silently refused the insert and every Coordinator saw HTTP 500. Unit tests run on a fake
 * database, so only a real table proves each role's scope list fits the columns that store it:
 * the grant row, the device row and the refresh row must read back exactly as granted.
 *
 * @package CLM_Overseer_Suite
 */

// WP-CLI eval-file executes after bootstrap, so strict_types cannot be declared.
use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Participant_Web_App;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only diagnostic before WordPress is available.
	fwrite( STDERR, "Run this smoke test through WP-CLI.\n" );
	exit( 2 );
}

/** Fail the smoke test with a stable diagnostic. */
$fail = static function ( string $message ): never {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable internal CI diagnostic, never rendered in a web response.
	throw new RuntimeException( 'Mobile pairing matrix smoke test failed: ' . $message );
};

global $wpdb;
$prefix         = 'clm-pairing-matrix-';
$grants_table   = Installer::table( 'mobile_pairing_grants' );
$devices_table  = Installer::table( 'mobile_devices' );
$groups_table   = Installer::table( 'groups' );
$people_table   = Installer::table( 'participants' );
$links_table    = Installer::table( 'user_links' );
$scopes_table   = Installer::table( 'overseer_groups' );
$duties_table   = Installer::table( 'special_assignments' );
$user_ids       = array();
$scopes_by_user = array();
$grant_ids      = array();
$device_ids     = array();
$group_id       = 0;
$go_phones      = array();
$participant    = $prefix . 'participant';
$test_error     = null;
$cleanup        = array();
$original_user  = get_current_user_id();

$_SERVER['HTTPS']       = 'on';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

/** Make the next request look like a signed-in browser session of one user. */
$sign_in = static function ( int $user_id ) use ( $fail ): void {
	$user = get_user_by( 'id', $user_id );
	if ( ! $user instanceof WP_User ) {
		$fail( 'a fixture user could not be loaded.' );
	}
	$expiration = time() + HOUR_IN_SECONDS;
	$token      = WP_Session_Tokens::get_instance( $user_id )->create( $expiration );
	wp_set_current_user( $user_id );
	$_COOKIE[ (string) constant( 'LOGGED_IN_COOKIE' ) ] = wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token );
};

/** Fresh P-256 public key in the base64 DER form the pairing exchange expects. */
$device_key = static function () use ( $fail ): string {
	$key     = openssl_pkey_new(
		array(
			'curve_name'       => 'prime256v1',
			'private_key_type' => OPENSSL_KEYTYPE_EC,
		)
	);
	$details = false === $key ? false : openssl_pkey_get_details( $key );
	$pem     = is_array( $details ) ? (string) ( $details['key'] ?? '' ) : '';
	$body    = (string) preg_replace( '/-----[^-]+-----|\s+/', '', $pem );
	$der     = base64_decode( $body, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding an OpenSSL public key into DER for the pairing protocol.
	if ( ! is_string( $der ) ) {
		$fail( 'a device key could not be generated.' );
	}
	return base64_encode( $der ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical DER transport encoding.
};

/**
 * Create a pairing code as one signed-in user, exchange it, and compare every stored copy of the scopes.
 *
 * For an administrator phone it also checks who the phone acts as and who issued it, and that the
 * device list reports it as connected, which fails when the scopes granted at pairing are not the
 * scopes the live permission check accepts later.
 *
 * @return list<string> The scopes that were granted.
 */
$pair_and_compare = static function ( string $label, int $user_id, array $input, string $platform = 'android' ) use ( $fail, $sign_in, $device_key, $wpdb, $grants_table, $devices_table, &$grant_ids, &$device_ids ): array {
	$sign_in( $user_id );
	// The installed web app exchanges its code from the site's own origin.
	$exchange = null;
	if ( 'web' === $platform ) {
		$home     = wp_parse_url( home_url( '/' ) );
		$exchange = new WP_REST_Request( 'POST', '/clm-mobile/v1/pair' );
		$exchange->set_header( 'sec-fetch-site', 'same-origin' );
		$exchange->set_header( 'origin', $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) );
	}
	$pairing = Mobile::create_pairing( $input );
	if ( ! is_string( $pairing['id'] ?? null ) || ! is_array( $pairing['scopes'] ?? null ) || array() === $pairing['scopes'] ) {
		$fail( "$label: the pairing answer carried no scopes." );
	}
	$grant_ids[] = $pairing['id'];
	$granted     = implode( ' ', $pairing['scopes'] );

	$stored_grant = $wpdb->get_var( $wpdb->prepare( 'SELECT scopes FROM %i WHERE id = %s', $grants_table, $pairing['id'] ) );
	if ( $granted !== $stored_grant ) {
		$fail( "$label: the grant row stored a different scope list than was granted." );
	}

	$device = Mobile::pair(
		array(
			'pairingCode'    => $pairing['pairingCode'],
			'pairingVersion' => 2,
			'mode'           => $pairing['mode'],
			'publicKey'      => $device_key(),
			'deviceName'     => 'Pairing matrix smoke test',
			'platform'       => $platform,
			'appVersion'     => '0.0.0-smoke',
		),
		$exchange
	);
	if ( ! is_string( $device['deviceId'] ?? null ) ) {
		$fail( "$label: the pairing exchange returned no device." );
	}
	$device_ids[] = $device['deviceId'];
	if ( ( $device['scopes'] ?? null ) !== $pairing['scopes'] ) {
		$fail( "$label: the exchange granted different scopes than the pairing code offered." );
	}
	$stored_device = $wpdb->get_row( $wpdb->prepare( 'SELECT scopes, wp_user_id, created_by, refresh_expires_at FROM %i WHERE id = %s', $devices_table, $device['deviceId'] ), ARRAY_A );
	if ( ! is_array( $stored_device ) || $granted !== $stored_device['scopes'] ) {
		$fail( "$label: the device row stored a different scope list than was granted." );
	}
	if (
		Mobile::LOGIN_NEVER_EXPIRES !== ( $device['refreshExpiresAt'] ?? null )
		|| Mobile::LOGIN_NEVER_EXPIRES !== $stored_device['refresh_expires_at']
	) {
		$fail( "$label: the new login does not last until it is disconnected." );
	}
	if ( 'admin' === $pairing['mode'] ) {
		$owner_id = (int) ( $input['wpUserId'] ?? $user_id );
		if ( $owner_id !== (int) $stored_device['wp_user_id'] || $user_id !== (int) $stored_device['created_by'] ) {
			$fail( "$label: the device does not record the account it acts as and the account that issued it." );
		}
		$sign_in( $user_id );
		$listed = array_values( array_filter( Mobile::devices(), static fn( array $row ): bool => ( $row['id'] ?? null ) === $device['deviceId'] ) );
		if ( 1 !== count( $listed ) || 'connected' !== ( $listed[0]['connectionStatus'] ?? null ) ) {
			$fail( "$label: the new device is not reported as connected." );
		}
		if ( null !== $listed[0]['refreshExpiresAt'] ) {
			$fail( "$label: the device list shows an expiry for a login that never expires." );
		}
	}
	return $pairing['scopes'];
};

try {
	$stale = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE user_login LIKE %s', $wpdb->users, $wpdb->esc_like( $prefix ) . '%' ) );
	if ( is_array( $stale ) && array() !== $stale ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $stale as $stale_id ) {
			wp_delete_user( (int) $stale_id );
		}
	}

	$inserted = $wpdb->insert(
		$groups_table,
		array(
			'public_id'     => $prefix . 'group',
			'label'         => 'Pairing matrix group',
			'display_order' => 4000,
			'active'        => 1,
			'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
		)
	);
	$group_id = (int) $wpdb->insert_id;
	if ( 1 !== $inserted || $group_id <= 0 ) {
		$fail( 'the group fixture could not be created.' );
	}
	$inserted = $wpdb->insert(
		$people_table,
		array(
			'id'         => $participant,
			'group_id'   => $group_id,
			'first_name' => 'Matrix',
			'last_name'  => 'Tester',
			'gender'     => 'M',
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'updated_at' => gmdate( 'Y-m-d H:i:s' ),
		)
	);
	if ( 1 !== $inserted ) {
		$fail( 'the participant fixture could not be created.' );
	}

	$active_group_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $groups_table ) );

	// Role, its fixed capability profile, whether its phone may read territory cards, and whether it may record attendance.
	$roles = array(
		'Coordinator'      => array( Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults(), true, true ),
		'Service Overseer' => array( Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults(), true, false ),
		'Secretary'        => array( Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults(), false, true ),
	);
	$count = 0;
	foreach ( $roles as $label => [ $wp_role, $role_defaults, $reads_territories, $records_attendance ] ) {
		foreach ( array( 'unlinked', 'linked' ) as $link_state ) {
			++$count;
			$login   = $prefix . $count;
			$user_id = wp_insert_user(
				array(
					'user_login' => $login,
					'user_pass'  => wp_generate_password( 32 ),
					'user_email' => $login . '@example.test',
					'role'       => $wp_role,
				)
			);
			if ( ! is_int( $user_id ) ) {
				$fail( "$label: the fixture user could not be created." );
			}
			$user_ids[] = $user_id;
			// The fixed profile the Roles & Access screen writes; without it the account is not an operational role.
			if ( ! Access::persist_exact_user_access_state( $user_id, array(), array( $wp_role ), $role_defaults ) ) {
				$fail( "$label: the role profile could not be stored exactly." );
			}
			// Congregation-wide responsibilities require an assignment to every active group.
			foreach ( $active_group_ids as $assigned_group_id ) {
				$scope_inserted = $wpdb->insert(
					$scopes_table,
					array(
						'user_id'     => $user_id,
						'group_id'    => (int) $assigned_group_id,
						'assigned_at' => gmdate( 'Y-m-d H:i:s' ),
						'created_at'  => gmdate( 'Y-m-d H:i:s' ),
					)
				);
				if ( 1 !== $scope_inserted ) {
					$fail( "$label: the group assignment could not be created." );
				}
			}
			if ( 'linked' === $link_state ) {
				$link_inserted = $wpdb->insert(
					$links_table,
					array(
						'id'             => $prefix . 'link-' . $count,
						'wp_user_id'     => $user_id,
						'participant_id' => $participant . '-' . $count,
						'created_at'     => gmdate( 'Y-m-d H:i:s' ),
						'updated_at'     => gmdate( 'Y-m-d H:i:s' ),
					)
				);
				if ( 1 !== $link_inserted ) {
					$fail( "$label: the participant link could not be created." );
				}
				// One participant per linked account: user links are unique per participant.
				$wpdb->insert(
					$people_table,
					array(
						'id'         => $participant . '-' . $count,
						'group_id'   => $group_id,
						'first_name' => 'Matrix',
						'last_name'  => 'Tester ' . $count,
						'gender'     => 'M',
						'created_at' => gmdate( 'Y-m-d H:i:s' ),
						'updated_at' => gmdate( 'Y-m-d H:i:s' ),
					)
				);
			}
			$granted = $pair_and_compare( "$label ($link_state)", $user_id, array( 'mode' => 'admin' ) );
			if ( count( $granted ) < 5 ) {
				$fail( "$label ($link_state): only " . count( $granted ) . ' scopes were granted.' );
			}
			if ( in_array( 'territories:cards:read', $granted, true ) !== $reads_territories ) {
				$fail( "$label ($link_state): the territory scopes do not match the role." );
			}
			if ( in_array( 'attendance:write', $granted, true ) !== $records_attendance ) {
				$fail( "$label ($link_state): the attendance scopes do not match the role." );
			}
			$scopes_by_user[ $user_id ] = $granted;
		}
	}

	// Group Overseers: a plain one gets the territory-only phone; a servant duty
	// graduates it to a schedule-reading phone with the participant link, which
	// the device list must report as connected (a territory servant's used to
	// read as inactive). A talk coordinator keeps his groups' cards but never
	// manages territories.
	$group_overseer_cases = array(
		'Group Overseer'                       => null,
		'Group Overseer and talk coordinator'  => Special_Assignments::TALK_COORDINATOR,
		'Group Overseer and territory servant' => Special_Assignments::TERRITORY_SERVANT,
	);
	foreach ( $group_overseer_cases as $label => $duty ) {
		++$count;
		$login   = $prefix . $count;
		$user_id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 32 ),
				'user_email' => $login . '@example.test',
				'role'       => Capabilities::ROLE_GROUP_OVERSEER,
			)
		);
		if ( ! is_int( $user_id ) ) {
			$fail( "$label: the fixture user could not be created." );
		}
		$user_ids[] = $user_id;
		if ( ! Access::persist_exact_user_access_state( $user_id, array(), array( Capabilities::ROLE_GROUP_OVERSEER ), Capabilities::overseer_defaults() ) ) {
			$fail( "$label: the role profile could not be stored exactly." );
		}
		// Servant duties need every active group; give each case the same scope.
		foreach ( $active_group_ids as $assigned_group_id ) {
			if ( 1 !== $wpdb->insert(
				$scopes_table,
				array(
					'user_id'     => $user_id,
					'group_id'    => (int) $assigned_group_id,
					'assigned_at' => gmdate( 'Y-m-d H:i:s' ),
					'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				)
			) ) {
				$fail( "$label: the group assignment could not be created." );
			}
		}
		// Each is linked to an elder: a talk coordinator must be one.
		$elder = $participant . '-' . $count;
		if ( 1 !== $wpdb->insert(
			$people_table,
			array(
				'id'         => $elder,
				'group_id'   => $group_id,
				'first_name' => 'Matrix',
				'last_name'  => 'Elder ' . $count,
				'gender'     => 'M',
				'is_elder'   => 1,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		) || 1 !== $wpdb->insert(
			$links_table,
			array(
				'id'             => $prefix . 'link-' . $count,
				'wp_user_id'     => $user_id,
				'participant_id' => $elder,
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'     => gmdate( 'Y-m-d H:i:s' ),
			)
		) ) {
			$fail( "$label: the linked elder could not be created." );
		}
		if ( Special_Assignments::TERRITORY_SERVANT === $duty ) {
			// Territory servant is a tick on the linked publisher (since schema
			// 1.0.61), set by the Coordinator or Service Overseer on the
			// publisher record, not a Roles & Access duty.
			if ( 1 !== $wpdb->update( $people_table, array( 'is_territory_servant' => 1 ), array( 'id' => $elder ) ) ) {
				$fail( "$label: the linked publisher could not be ticked as a territory servant." );
			}
			Special_Assignments::clear_cache();
		} elseif ( null !== $duty ) {
			// The Coordinator grants the duty, as Roles & Access does.
			$sign_in( $user_ids[0] );
			Special_Assignments::assign( $user_id, $duty );
			Special_Assignments::clear_cache();
		}
		$granted = $pair_and_compare( $label, $user_id, array( 'mode' => 'admin' ) );
		$expect  = match ( $duty ) {
			null => array( 'session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write' ),
			Special_Assignments::TALK_COORDINATOR => array( 'schedule:read', 'assignments:self', 'public-talks:candidates', 'public-talks:swap', 'field-service:read', 'field-service:write', 'territories:cards:read', 'territories:request', 'territories:complete', 'participants:read' ),
			default => array( 'schedule:read', 'assignments:self', 'field-service:read', 'field-service:write', 'territories:cards:read', 'territories:request', 'territories:complete', 'territories:manage', 'participants:read' ),
		};
		if ( $expect !== $granted ) {
			$fail( "$label: the phone was granted " . implode( ' ', $granted ) . '.' );
		}
		$go_phones[ $label ] = array(
			'user'   => $user_id,
			'device' => (string) end( $device_ids ),
		);
	}

	/** Whether the per-request check accepts one scope from a stored phone, as a signed request would. */
	$request_ok = static function ( string $device_id, string $scope ) use ( $wpdb, $devices_table, $fail ): bool {
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $devices_table, $device_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			$fail( 'a fixture phone could not be read back.' );
		}
		Special_Assignments::clear_cache();
		try {
			( new ReflectionMethod( Mobile::class, 'assert_device_target_active' ) )->invoke( null, $row, $scope );
			return true;
		} catch ( Domain_Error $refusal ) {
			if ( 401 !== $refusal->status() ) {
				throw $refusal;
			}
			return false;
		}
	};
	/** The state WordPress's device list shows a Group Overseer for his own phone. */
	$listed_status = static function ( int $owner_id, string $device_id ) use ( $sign_in ): ?string {
		$sign_in( $owner_id );
		Special_Assignments::clear_cache();
		foreach ( Mobile::devices() as $listed ) {
			if ( ( $listed['id'] ?? null ) === $device_id ) {
				return (string) $listed['connectionStatus'];
			}
		}
		return null;
	};

	// A territory-only phone can outlive its Group Overseer gaining the talk
	// duty (granted here with no disconnect, as when his link is added back).
	// Its requests still pass on the territory-only rule, so it is listed connected.
	$plain = $go_phones['Group Overseer'];
	$sign_in( $user_ids[0] );
	Special_Assignments::assign( $plain['user'], Special_Assignments::TALK_COORDINATOR );
	if ( ! $request_ok( $plain['device'], 'session:self' ) || ! $request_ok( $plain['device'], 'territories:cards:read' ) ) {
		$fail( 'a territory-only phone stopped working when its Group Overseer gained the talk duty.' );
	}
	if ( 'connected' !== $listed_status( $plain['user'], $plain['device'] ) ) {
		$fail( 'a working territory-only phone was not listed as connected after its Group Overseer gained the talk duty.' );
	}

	// A Coordinator pairs a phone for a Secretary: it carries the Secretary's scopes, not the Coordinator's.
	$coordinator_id = $user_ids[0];
	$secretary_id   = $user_ids[4];
	$delegated      = $pair_and_compare(
		'Coordinator for a Secretary',
		$coordinator_id,
		array(
			'mode'     => 'admin',
			'wpUserId' => $secretary_id,
		)
	);
	if ( $delegated !== $scopes_by_user[ $secretary_id ] || $delegated === $scopes_by_user[ $coordinator_id ] ) {
		$fail( 'a phone paired for a Secretary did not carry exactly the Secretary\'s scopes.' );
	}
	$sign_in( $user_ids[4] );
	try {
		Mobile::create_pairing(
			array(
				'mode'     => 'admin',
				'wpUserId' => $coordinator_id,
			)
		);
		$fail( 'a Secretary was able to pair a phone for a Coordinator.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}

	// The administrator web app (iPhone/iPad) receives exactly the scopes an
	// Android phone paired the same moment would, and is listed as connected.
	$android_now = $pair_and_compare( 'Coordinator Android phone', $coordinator_id, array( 'mode' => 'admin' ) );
	$web_now     = $pair_and_compare(
		'Coordinator administrator web app',
		$coordinator_id,
		array(
			'mode'       => 'admin',
			'clientType' => 'web',
		),
		'web'
	);
	if ( $web_now !== $android_now ) {
		$fail( 'the administrator web app was granted different scopes than an Android phone.' );
	}

	// A Coordinator issues participant codes; the first fixture user is one.
	$pair_and_compare(
		'Participant phone',
		$user_ids[0],
		array(
			'mode'          => 'participant',
			'participantId' => $participant,
		)
	);

	// The participant web app (iPhone/iPad) reads the read-only schedule under
	// its session:self login (plugin 0.1.221); a territory-only Group Overseer
	// phone, which also holds session:self, is refused by the handler.
	$web_participant = $pair_and_compare(
		'Participant web app',
		$user_ids[0],
		array(
			'mode'          => 'participant',
			'participantId' => $participant,
			'clientType'    => 'web',
		),
		'web'
	);
	if ( array( 'session:self', 'assignments:self' ) !== $web_participant ) {
		$fail( 'the participant web app was granted ' . implode( ' ', $web_participant ) . '.' );
	}
	$read_schedule_as = static function ( string $device_id ) use ( $wpdb, $devices_table, $fail ): array {
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $devices_table, $device_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			$fail( 'a fixture device could not be read back.' );
		}
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$device->setValue( null, $row );
		try {
			return Mobile::schedule_response( gmdate( 'Y-m-d' ), gmdate( 'Y-m-d', time() + 14 * DAY_IN_SECONDS ) );
		} finally {
			$device->setValue( null, null );
		}
	};

	$web_schedule = $read_schedule_as( (string) end( $device_ids ) );
	if ( ! isset( $web_schedule['contractVersion'], $web_schedule['weeks'] ) || array_key_exists( 'publisherNotices', $web_schedule ) ) {
		$fail( 'a participant web app did not read the participant schedule.' );
	}
	try {
		$read_schedule_as( $go_phones['Group Overseer']['device'] );
		$fail( 'a territory-only Group Overseer phone read the schedule.' );
	} catch ( Domain_Error $refusal ) {
		if ( 403 !== $refusal->status() || 'mobile_scope_forbidden' !== $refusal->error_code() ) {
			throw $refusal;
		}
	}

	// Connect links on real MySQL: a Secretary makes one for the participant,
	// it outlives the Secretary's browser session, only the first phone
	// connects, a revoked link never does, and the new grant columns read back.
	$link_maker = $user_ids[4];
	$link_pair  = static function ( string $code ) use ( $device_key ): array {
		return Mobile::pair(
			array(
				'pairingCode'    => $code,
				'pairingVersion' => 2,
				'mode'           => 'participant',
				'publicKey'      => $device_key(),
				'deviceName'     => 'Pairing matrix connect link',
				'platform'       => 'android',
				'appVersion'     => '0.0.0-smoke',
			)
		);
	};
	$link_code  = static function ( array $link ) use ( $fail ): string {
		if ( 1 !== preg_match( '~/clm/connect/#c=([A-Za-z0-9_-]{43})&r=~', (string) ( $link['url'] ?? '' ), $match ) ) {
			$fail( 'a connect link did not have the expected form.' );
		}
		return $match[1];
	};
	$sign_in( $link_maker );
	$used_link   = Mobile::create_connect_link( array( 'participantId' => $participant ) );
	$grant_ids[] = $used_link['id'];
	$used_code   = $link_code( $used_link );
	$stored_link = $wpdb->get_row( $wpdb->prepare( 'SELECT source, mode, client_type, scopes, participant_id, wp_user_id, created_by, expires_at, created_at, token_hash, issuer_session_hash FROM %i WHERE id = %s', $grants_table, $used_link['id'] ), ARRAY_A );
	if (
		! is_array( $stored_link )
		|| 'link' !== $stored_link['source']
		|| 'participant' !== $stored_link['mode']
		|| 'android' !== $stored_link['client_type']
		|| 'schedule:read assignments:self' !== $stored_link['scopes']
		|| $participant !== $stored_link['participant_id']
		|| null !== $stored_link['wp_user_id']
		|| $link_maker !== (int) $stored_link['created_by']
		|| 1 !== preg_match( '/\A[0-9a-f]{64}\z/', (string) $stored_link['issuer_session_hash'] )
	) {
		$fail( 'the connect link grant did not read back as a participant link.' );
	}
	$lifetime = strtotime( $stored_link['expires_at'] . ' UTC' ) - strtotime( $stored_link['created_at'] . ' UTC' );
	if ( $lifetime < DAY_IN_SECONDS - 5 || $lifetime > DAY_IN_SECONDS + 5 ) {
		$fail( 'a connect link did not last 24 hours.' );
	}
	if ( str_contains( (string) wp_json_encode( $stored_link ), $used_code ) ) {
		$fail( 'the connect link code was stored in clear.' );
	}
	WP_Session_Tokens::get_instance( $link_maker )->destroy_all();
	wp_set_current_user( 0 );
	$link_device  = $link_pair( $used_code );
	$device_ids[] = $link_device['deviceId'];
	if ( array( 'schedule:read', 'assignments:self' ) !== ( $link_device['scopes'] ?? null ) || 'participant' !== ( $link_device['mode'] ?? null ) ) {
		$fail( 'a connect link did not connect a participant phone.' );
	}
	try {
		$second       = $link_pair( $used_code );
		$device_ids[] = $second['deviceId'];
		$fail( 'a used connect link connected a second phone.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}

	$sign_in( $link_maker );
	$revoked_link = Mobile::create_connect_link( array( 'participantId' => $participant ) );
	$grant_ids[]  = $revoked_link['id'];
	Mobile::revoke_connect_link( $revoked_link['id'] );
	$revoked_by = $wpdb->get_var( $wpdb->prepare( 'SELECT revoked_by FROM %i WHERE id = %s AND revoked_at IS NOT NULL', $grants_table, $revoked_link['id'] ) );
	if ( $link_maker !== (int) $revoked_by ) {
		$fail( 'a revoked connect link did not record who revoked it.' );
	}
	try {
		$revoked_device = $link_pair( $link_code( $revoked_link ) );
		$device_ids[]   = $revoked_device['deviceId'];
		$fail( 'a revoked connect link connected a phone.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}
	$statuses = array();
	foreach ( Mobile::connect_links_overview()['links'] as $listed_link ) {
		$statuses[ $listed_link['id'] ] = $listed_link['status'];
	}
	if ( 'used' !== ( $statuses[ $used_link['id'] ] ?? null ) || 'revoked' !== ( $statuses[ $revoked_link['id'] ] ?? null ) ) {
		$fail( 'the Mobile App page would not list the used and revoked connect links.' );
	}
	// A Service Overseer manages devices but not connect links.
	$sign_in( $user_ids[2] );
	try {
		$refused_link = Mobile::create_connect_link( array( 'participantId' => $participant ) );
		$grant_ids[]  = $refused_link['id'];
		$fail( 'a Service Overseer made a connect link.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}

	// iPhone/iPad codes from a phone on real MySQL (plugin 0.1.230): the
	// Secretary's administrator phone makes a participant code for the web
	// app. It is stored as a connect link for the web app, connects the
	// installed web app once and never the Android app, and is listed and
	// revoked with the links, never under Waiting one-time codes.
	$pair_and_compare( 'Secretary phone that makes iPhone/iPad codes', $link_maker, array( 'mode' => 'admin' ) );
	$code_phone = (string) end( $device_ids );

	/** Run one call as the Secretary's signed administrator phone, as its request would. */
	$on_code_phone = static function ( callable $call ) use ( $wpdb, $devices_table, $code_phone, $link_maker, $fail ): array {
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $devices_table, $code_phone ), ARRAY_A );
		if ( ! is_array( $row ) || 'admin' !== $row['mode'] ) {
			$fail( 'the Secretary\'s administrator phone could not be read back.' );
		}
		wp_set_current_user( $link_maker );
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$device->setValue( null, $row );
		try {
			return $call();
		} finally {
			$device->setValue( null, null );
		}
	};

	/** Exchange a code from the installed web app: anonymous, from the site's own origin. */
	$web_pair = static function ( string $code ) use ( $device_key ): array {
		wp_set_current_user( 0 );
		$home     = wp_parse_url( home_url( '/' ) );
		$exchange = new WP_REST_Request( 'POST', '/clm-mobile/v1/pair' );
		$exchange->set_header( 'sec-fetch-site', 'same-origin' );
		$exchange->set_header( 'origin', $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) );
		return Mobile::pair(
			array(
				'pairingCode'    => $code,
				'pairingVersion' => 2,
				'mode'           => 'participant',
				'publicKey'      => $device_key(),
				'deviceName'     => 'Pairing matrix iPhone/iPad code',
				'platform'       => 'web',
				'appVersion'     => '0.0.0-smoke',
			),
			$exchange
		);
	};

	$web_request = array(
		'participantId' => $participant,
		'clientType'    => 'web',
	);
	$used_web    = $on_code_phone( static fn(): array => Mobile::device_create_connect_link( $web_request ) );
	$grant_ids[] = $used_web['id'];
	if (
		array( 'id', 'clientType', 'kind', 'code', 'appUrl', 'expiresAt', 'participantName' ) !== array_keys( $used_web )
		|| 'web' !== $used_web['clientType']
		|| 'publisher' !== $used_web['kind']
		|| 1 !== preg_match( '/\A[0-9A-HJKMNP-TV-Z]{12}\z/', (string) $used_web['code'] )
		|| Participant_Web_App::app_url() !== $used_web['appUrl']
		|| 'Matrix Tester' !== $used_web['participantName']
	) {
		$fail( 'the phone\'s iPhone/iPad code did not have the shared contract\'s answer.' );
	}
	$web_code   = (string) $used_web['code'];
	$stored_web = $wpdb->get_row( $wpdb->prepare( 'SELECT source, mode, client_type, scopes, participant_id, wp_user_id, created_by, expires_at, created_at, consumed_at, token_hash, issuer_session_hash FROM %i WHERE id = %s', $grants_table, $used_web['id'] ), ARRAY_A );
	if (
		! is_array( $stored_web )
		|| 'link' !== $stored_web['source']
		|| 'participant' !== $stored_web['mode']
		|| 'web' !== $stored_web['client_type']
		|| 'session:self assignments:self' !== $stored_web['scopes']
		|| $participant !== $stored_web['participant_id']
		|| null !== $stored_web['wp_user_id']
		|| $link_maker !== (int) $stored_web['created_by']
		|| null !== $stored_web['consumed_at']
		|| 1 !== preg_match( '/\A[0-9a-f]{64}\z/', (string) $stored_web['issuer_session_hash'] )
	) {
		$fail( 'the phone\'s iPhone/iPad code did not read back as a participant web grant made like a connect link.' );
	}
	$web_lifetime = strtotime( $stored_web['expires_at'] . ' UTC' ) - strtotime( $stored_web['created_at'] . ' UTC' );
	if ( $web_lifetime < DAY_IN_SECONDS - 5 || $web_lifetime > DAY_IN_SECONDS + 5 ) {
		$fail( 'an iPhone/iPad code from a phone did not last 24 hours.' );
	}
	if ( str_contains( (string) wp_json_encode( $stored_web ), $web_code ) ) {
		$fail( 'an iPhone/iPad code from a phone was stored in clear.' );
	}
	$sign_in( $link_maker );
	if ( in_array( $used_web['id'], array_column( Mobile::waiting_pairing_codes()['codes'], 'id' ), true ) ) {
		$fail( 'an iPhone/iPad code from a phone was listed under Waiting one-time codes.' );
	}
	$phone_list = $on_code_phone( static fn(): array => Mobile::device_connect_links() );
	$listed_web = array_values( array_filter( $phone_list['links'], static fn( array $row ): bool => ( $row['id'] ?? null ) === $used_web['id'] ) );
	if ( true !== $phone_list['webCodes'] || 1 !== count( $listed_web ) || 'waiting' !== $listed_web[0]['status'] || 'web' !== $listed_web[0]['clientType'] ) {
		$fail( 'the phone would not list a waiting iPhone/iPad code as one.' );
	}

	// The Android app cannot use it, and trying does not use it up; the web
	// app then connects with it after the Secretary signed out of WordPress.
	WP_Session_Tokens::get_instance( $link_maker )->destroy_all();
	wp_set_current_user( 0 );
	try {
		$android_device = $link_pair( $web_code );
		$device_ids[]   = $android_device['deviceId'];
		$fail( 'the Android app connected with an iPhone/iPad code.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %s AND consumed_at IS NULL AND revoked_at IS NULL', $grants_table, $used_web['id'] ) ) ) {
		$fail( 'an Android attempt used up an iPhone/iPad code.' );
	}
	$web_device   = $web_pair( $web_code );
	$device_ids[] = $web_device['deviceId'];
	if ( array( 'session:self', 'assignments:self' ) !== ( $web_device['scopes'] ?? null ) || 'participant' !== ( $web_device['mode'] ?? null ) ) {
		$fail( 'an iPhone/iPad code from a phone did not connect a participant web app.' );
	}
	$web_device_row = $wpdb->get_row( $wpdb->prepare( 'SELECT platform, mode, participant_id, scopes FROM %i WHERE id = %s', $devices_table, $web_device['deviceId'] ), ARRAY_A );
	if ( ! is_array( $web_device_row ) || 'web' !== $web_device_row['platform'] || $participant !== $web_device_row['participant_id'] || 'session:self assignments:self' !== $web_device_row['scopes'] ) {
		$fail( 'the web app an iPhone/iPad code connected was not stored as the participant\'s web app.' );
	}
	try {
		$second_web   = $web_pair( $web_code );
		$device_ids[] = $second_web['deviceId'];
		$fail( 'a used iPhone/iPad code connected a second web app.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}
	try {
		$on_code_phone( static fn(): array => Mobile::device_revoke_connect_link( (string) $used_web['id'] ) );
		$fail( 'a used iPhone/iPad code was revoked.' );
	} catch ( Domain_Error $refusal ) {
		if ( 409 !== $refusal->status() || 'connect_link_used' !== $refusal->error_code() ) {
			throw $refusal;
		}
	}

	// A code revoked on the phone never connects.
	$revoked_web = $on_code_phone( static fn(): array => Mobile::device_create_connect_link( $web_request ) );
	$grant_ids[] = $revoked_web['id'];
	$on_code_phone( static fn(): array => Mobile::device_revoke_connect_link( (string) $revoked_web['id'] ) );
	$web_revoked_by = $wpdb->get_var( $wpdb->prepare( 'SELECT revoked_by FROM %i WHERE id = %s AND revoked_at IS NOT NULL', $grants_table, $revoked_web['id'] ) );
	if ( $link_maker !== (int) $web_revoked_by ) {
		$fail( 'a revoked iPhone/iPad code did not record who revoked it.' );
	}
	try {
		$revoked_web_device = $web_pair( (string) $revoked_web['code'] );
		$device_ids[]       = $revoked_web_device['deviceId'];
		$fail( 'a revoked iPhone/iPad code connected a web app.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}

	// The phone and WordPress list both codes as codes beside the links, and
	// neither is a WordPress one-time code.
	$kinds = array();
	foreach ( $on_code_phone( static fn(): array => Mobile::device_connect_links() )['links'] as $listed_code ) {
		$kinds[ $listed_code['id'] ] = $listed_code['status'] . ' ' . $listed_code['clientType'];
	}
	if ( 'used web' !== ( $kinds[ $used_web['id'] ] ?? null ) || 'revoked web' !== ( $kinds[ $revoked_web['id'] ] ?? null ) || 'used android' !== ( $kinds[ $used_link['id'] ] ?? null ) ) {
		$fail( 'the phone would not list the used and revoked iPhone/iPad codes as codes beside the links.' );
	}
	$sign_in( $link_maker );
	$wordpress_list = Mobile::connect_links_overview();
	$wordpress_kind = array();
	foreach ( $wordpress_list['links'] as $listed_code ) {
		$wordpress_kind[ $listed_code['id'] ] = $listed_code['status'] . ' ' . $listed_code['clientType'];
	}
	if ( true !== $wordpress_list['webCodes'] || 'used web' !== ( $wordpress_kind[ $used_web['id'] ] ?? null ) || 'revoked web' !== ( $wordpress_kind[ $revoked_web['id'] ] ?? null ) ) {
		$fail( 'the Mobile App page would not list the used and revoked iPhone/iPad codes as codes.' );
	}
	if ( array() !== array_intersect( array( $used_web['id'], $revoked_web['id'] ), array_column( Mobile::waiting_pairing_codes()['codes'], 'id' ) ) ) {
		$fail( 'an iPhone/iPad code from a phone was listed under Waiting one-time codes.' );
	}

	// Administrators' links on real MySQL (plugin 0.1.230): WordPress decides
	// the kind from the person. The unlinked Coordinator's phone makes an
	// administrator link for the linked Secretary's publisher, which pairs
	// only in administrator mode, as that account, with the plan a WordPress
	// administrator code for him carries; the Secretary's phone may not make
	// one for the Coordinator, and an older app gets none.
	$link_coordinator   = $user_ids[0];
	$linked_secretary   = $user_ids[5];
	$secretary_person   = $participant . '-6';
	$coordinator_person = $participant . '-2';
	$sign_in( $link_coordinator );
	$secretary_code = Mobile::create_pairing(
		array(
			'mode'     => 'admin',
			'wpUserId' => $linked_secretary,
		)
	);
	$grant_ids[]    = $secretary_code['id'];
	$pair_and_compare( 'Coordinator phone that makes administrator links', $link_coordinator, array( 'mode' => 'admin' ) );
	$coordinator_phone = (string) end( $device_ids );
	/** Run one call as the unlinked Coordinator's signed administrator phone. */
	$on_coordinator_phone = static function ( callable $call ) use ( $wpdb, $devices_table, $coordinator_phone, $link_coordinator, $fail ): array {
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $devices_table, $coordinator_phone ), ARRAY_A );
		if ( ! is_array( $row ) || 'admin' !== $row['mode'] || 'android' !== $row['platform'] ) {
			$fail( 'the Coordinator\'s administrator phone could not be read back.' );
		}
		wp_set_current_user( $link_coordinator );
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$device->setValue( null, $row );
		try {
			return $call();
		} finally {
			$device->setValue( null, null );
		}
	};
	$admin_link           = $on_coordinator_phone(
		static fn(): array => Mobile::device_create_connect_link(
			array(
				'participantId' => $secretary_person,
				'clientType'    => 'android',
			)
		)
	);
	$grant_ids[]          = $admin_link['id'];
	if (
		array( 'id', 'url', 'expiresAt', 'participantName', 'clientType', 'kind', 'roleLabel' ) !== array_keys( $admin_link )
		|| 'administrator' !== $admin_link['kind']
		|| 'Secretary' !== $admin_link['roleLabel']
		|| 1 !== preg_match( '~/clm/connect/#c=([A-Za-z0-9_-]{43})&r=[^&]+&m=a\z~', (string) $admin_link['url'], $admin_match )
	) {
		$fail( 'the Coordinator\'s phone did not make an administrator link for the linked Secretary.' );
	}
	$stored_admin = $wpdb->get_row( $wpdb->prepare( 'SELECT source, mode, client_type, scopes, participant_id, wp_user_id, created_by, consumed_at FROM %i WHERE id = %s', $grants_table, $admin_link['id'] ), ARRAY_A );
	if (
		! is_array( $stored_admin )
		|| 'link' !== $stored_admin['source']
		|| 'admin' !== $stored_admin['mode']
		|| 'android' !== $stored_admin['client_type']
		|| implode( ' ', $secretary_code['scopes'] ) !== $stored_admin['scopes']
		|| $secretary_person !== $stored_admin['participant_id']
		|| $linked_secretary !== (int) $stored_admin['wp_user_id']
		|| $link_coordinator !== (int) $stored_admin['created_by']
	) {
		$fail( 'an administrator link did not read back as an administrator grant with that account\'s plan.' );
	}
	$admin_listed = array_values( array_filter( $on_coordinator_phone( static fn(): array => Mobile::device_connect_links() )['links'], static fn( array $row ): bool => ( $row['id'] ?? null ) === $admin_link['id'] ) );
	if ( 1 !== count( $admin_listed ) || 'administrator' !== ( $admin_listed[0]['kind'] ?? null ) || 'Secretary' !== ( $admin_listed[0]['roleLabel'] ?? null ) ) {
		$fail( 'the phone would not list an administrator link as one.' );
	}
	$admin_pair = static function ( string $code, string $mode ) use ( $device_key ): array {
		wp_set_current_user( 0 );
		return Mobile::pair(
			array(
				'pairingCode'    => $code,
				'pairingVersion' => 2,
				'mode'           => $mode,
				'publicKey'      => $device_key(),
				'deviceName'     => 'Pairing matrix administrator link',
				'platform'       => 'android',
				'appVersion'     => '0.0.0-smoke',
			)
		);
	};
	try {
		$publisher_mode = $admin_pair( $admin_match[1], 'participant' );
		$device_ids[]   = $publisher_mode['deviceId'];
		$fail( 'an administrator link paired as a publisher.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}
	$admin_device = $admin_pair( $admin_match[1], 'admin' );
	$device_ids[] = $admin_device['deviceId'];
	$admin_row    = $wpdb->get_row( $wpdb->prepare( 'SELECT mode, wp_user_id, participant_id, created_by, scopes FROM %i WHERE id = %s', $devices_table, $admin_device['deviceId'] ), ARRAY_A );
	$admin_scopes = $admin_device['scopes'] ?? null;
	if (
		'admin' !== ( $admin_device['mode'] ?? null )
		|| $admin_scopes !== $secretary_code['scopes']
		|| ! is_array( $admin_row )
		|| $linked_secretary !== (int) $admin_row['wp_user_id']
		|| $secretary_person !== $admin_row['participant_id']
		|| $link_coordinator !== (int) $admin_row['created_by']
	) {
		$fail( 'an administrator link did not connect an administrator phone acting as the linked Secretary.' );
	}

	// The Secretary's phone may not connect the Coordinator, and an older app
	// (no clientType) gets no administrator link; neither makes anything.
	$refusals     = array(
		'connect_administrator_forbidden' => static fn(): array => $on_code_phone(
			static fn(): array => Mobile::device_create_connect_link(
				array(
					'participantId' => $coordinator_person,
					'clientType'    => 'android',
				)
			)
		),
		'administrator_needs_new_app'     => static fn(): array => $on_coordinator_phone( static fn(): array => Mobile::device_create_connect_link( array( 'participantId' => $secretary_person ) ) ),
	);
	$links_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE source = 'link' AND participant_id IN (%s, %s)", $grants_table, $secretary_person, $coordinator_person ) );
	foreach ( $refusals as $refusal_code => $refused_call ) {
		try {
			$refused     = $refused_call();
			$grant_ids[] = (string) ( $refused['id'] ?? '' );
			$fail( 'an administrator link was made that should have been refused with ' . $refusal_code . '.' );
		} catch ( Domain_Error $refusal ) {
			if ( $refusal_code !== $refusal->error_code() ) {
				throw $refusal;
			}
		}
	}
	if ( $links_before !== (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE source = 'link' AND participant_id IN (%s, %s)", $grants_table, $secretary_person, $coordinator_person ) ) ) {
		$fail( 'a refused administrator link was stored.' );
	}

	// A phone's administrator link ends with that phone: once the
	// Coordinator's phone is disconnected, a link it made never connects, and
	// nothing is used up. The phone is not used again below.
	$orphan_link = $on_coordinator_phone(
		static fn(): array => Mobile::device_create_connect_link(
			array(
				'participantId' => $secretary_person,
				'clientType'    => 'android',
			)
		)
	);
	$grant_ids[] = (string) ( $orphan_link['id'] ?? '' );
	if ( 1 !== preg_match( '~/clm/connect/#c=([A-Za-z0-9_-]{43})&r=[^&]+&m=a\z~', (string) ( $orphan_link['url'] ?? '' ), $orphan_match ) ) {
		$fail( 'the Coordinator\'s phone did not make a second administrator link.' );
	}
	if ( 1 !== $wpdb->update( $devices_table, array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $coordinator_phone ) ) ) {
		$fail( 'the Coordinator\'s phone could not be disconnected.' );
	}
	try {
		$orphan_device = $admin_pair( $orphan_match[1], 'admin' );
		$device_ids[]  = (string) ( $orphan_device['deviceId'] ?? '' );
		$fail( 'an administrator link connected after the phone that made it was disconnected.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}
	if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT consumed_at FROM %i WHERE id = %s', $grants_table, (string) $orphan_link['id'] ) ) ) {
		$fail( 'a refused administrator link was used up.' );
	}

	// Who makes a code or link for whom (plugin 0.1.333), read from the real
	// tables: an elder's is for the Coordinator and the Secretary to make, a
	// household contact's needs the emergency permissions, and a waiting code
	// is checked again when it is used.
	$plain_person = $participant . '-plain';
	$contact      = $participant . '-contact';
	$elder_person = $participant . '-elder';
	foreach ( array( $plain_person, $contact, $elder_person ) as $person_id ) {
		if ( 1 !== $wpdb->insert(
			$people_table,
			array(
				'id'         => $person_id,
				'group_id'   => $group_id,
				'first_name' => 'Matrix',
				'last_name'  => $person_id,
				'gender'     => 'M',
				'is_elder'   => $elder_person === $person_id ? 1 : 0,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		) ) {
			$fail( 'a publisher for the maker rules could not be created.' );
		}
	}
	if ( 1 !== $wpdb->insert(
		Installer::table( 'emergency_families' ),
		array(
			'id'         => $prefix . 'family',
			'group_id'   => $group_id,
			'name'       => 'Pairing matrix family',
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'updated_at' => gmdate( 'Y-m-d H:i:s' ),
		)
	) || 1 !== $wpdb->insert(
		Installer::table( 'emergency_family_members' ),
		array(
			'id'                 => $prefix . 'member',
			'family_id'          => $prefix . 'family',
			'participant_id'     => $contact,
			'is_primary_contact' => 1,
			'created_at'         => gmdate( 'Y-m-d H:i:s' ),
		)
	) ) {
		$fail( 'the household for the maker rules could not be created.' );
	}
	// Maker => whom he may connect: an ordinary publisher, the contact, the elder.
	$maker_rules = array(
		'Coordinator'      => array( $user_ids[0], true, true, true ),
		'Service Overseer' => array( $user_ids[2], true, false, false ),
		'Secretary'        => array( $user_ids[4], true, true, true ),
		'Talk coordinator' => array( $go_phones['Group Overseer and talk coordinator']['user'], true, false, false ),
	);
	foreach ( $maker_rules as $label => [ $maker_id, $may_plain, $may_contact, $may_elder ] ) {
		$sign_in( $maker_id );
		Special_Assignments::clear_cache();
		$listed = array_column( Mobile::pairing_people()['people'], 'available', 'id' );
		$rules  = array(
			$plain_person => $may_plain,
			$contact      => $may_contact,
			$elder_person => $may_elder,
		);
		foreach ( $rules as $person_id => $may ) {
			if ( ( $listed[ $person_id ] ?? null ) !== $may ) {
				$fail( "$label: the list does not say whom he may connect ($person_id)." );
			}
			foreach ( array( 'auto', 'participant' ) as $rule_mode ) {
				try {
					$made        = Mobile::create_pairing(
						array(
							'mode'          => $rule_mode,
							'participantId' => $person_id,
						)
					);
					$grant_ids[] = $made['id'];
					if ( ! $may ) {
						$fail( "$label: a code was made that opens more than his role ($person_id, $rule_mode)." );
					}
				} catch ( Domain_Error $refusal ) {
					if ( $may || 403 !== $refusal->status() ) {
						throw $refusal;
					}
				}
			}
		}
	}
	$sign_in( $user_ids[2] );
	Special_Assignments::clear_cache();
	$early       = Mobile::create_pairing(
		array(
			'mode'          => 'auto',
			'participantId' => $plain_person,
		)
	);
	$grant_ids[] = $early['id'];
	$wpdb->update( $people_table, array( 'is_elder' => 1 ), array( 'id' => $plain_person ) );
	try {
		$early_device = $link_pair( (string) $early['pairingCode'] );
		$device_ids[] = $early_device['deviceId'];
		$fail( 'the Service Overseer\'s waiting code connected a publisher who has since become an elder.' );
	} catch ( Domain_Error $refusal ) {
		if ( 'invalid_pairing' !== $refusal->error_code() ) {
			throw $refusal;
		}
	}
	$wpdb->update( $people_table, array( 'is_elder' => 0 ), array( 'id' => $plain_person ) );
	$early_device = $link_pair( (string) $early['pairingCode'] );
	$device_ids[] = $early_device['deviceId'];

	// One-time codes on real MySQL (plugin 0.1.220): a code lasts 24 hours,
	// is bound to its maker's account rather than the browser session, is
	// listed while waiting, never as a connect link, and a revoked code never
	// connects.
	$code_maker = $user_ids[0];
	$sign_in( $code_maker );
	$code        = Mobile::create_pairing(
		array(
			'mode'          => 'participant',
			'participantId' => $participant,
		)
	);
	$grant_ids[] = $code['id'];
	$stored_code = $wpdb->get_row( $wpdb->prepare( 'SELECT source, expires_at, created_at, issuer_session_hash FROM %i WHERE id = %s', $grants_table, $code['id'] ), ARRAY_A );
	if ( ! is_array( $stored_code ) || 'account_code' !== $stored_code['source'] || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', (string) $stored_code['issuer_session_hash'] ) ) {
		$fail( 'a one-time code did not read back as an account-bound code.' );
	}
	$code_lifetime = strtotime( $stored_code['expires_at'] . ' UTC' ) - strtotime( $stored_code['created_at'] . ' UTC' );
	if ( $code_lifetime < DAY_IN_SECONDS - 5 || $code_lifetime > DAY_IN_SECONDS + 5 ) {
		$fail( 'a one-time code did not last 24 hours.' );
	}
	$waiting_ids = array_column( Mobile::waiting_pairing_codes()['codes'], 'id' );
	if ( ! in_array( $code['id'], $waiting_ids, true ) ) {
		$fail( 'the Mobile App page would not list a waiting one-time code.' );
	}
	if ( in_array( $code['id'], array_column( Mobile::connect_links_overview()['links'], 'id' ), true ) ) {
		$fail( 'a one-time code was listed as a connect link.' );
	}
	WP_Session_Tokens::get_instance( $code_maker )->destroy_all();
	wp_set_current_user( 0 );
	$code_device  = $link_pair( (string) $code['pairingCode'] );
	$device_ids[] = $code_device['deviceId'];
	if ( 'participant' !== ( $code_device['mode'] ?? null ) ) {
		$fail( 'a one-time code did not connect after its maker signed out.' );
	}

	$sign_in( $code_maker );
	$revoked_code = Mobile::create_pairing(
		array(
			'mode'          => 'participant',
			'participantId' => $participant,
		)
	);
	$grant_ids[]  = $revoked_code['id'];
	Mobile::revoke_pairing_code( $revoked_code['id'] );
	$code_revoked_by = $wpdb->get_var( $wpdb->prepare( 'SELECT revoked_by FROM %i WHERE id = %s AND revoked_at IS NOT NULL', $grants_table, $revoked_code['id'] ) );
	if ( $code_maker !== (int) $code_revoked_by ) {
		$fail( 'a revoked one-time code did not record who revoked it.' );
	}
	if ( in_array( $revoked_code['id'], array_column( Mobile::waiting_pairing_codes()['codes'], 'id' ), true ) ) {
		$fail( 'a revoked one-time code stayed in the waiting list.' );
	}
	try {
		$revoked_code_device = $link_pair( (string) $revoked_code['pairingCode'] );
		$device_ids[]        = $revoked_code_device['deviceId'];
		$fail( 'a revoked one-time code connected a phone.' );
	} catch ( Domain_Error $refusal ) {
		unset( $refusal );
	}
} catch ( Throwable $error ) {
	$test_error = $error;
} finally {
	wp_set_current_user( $original_user );
	foreach ( $device_ids as $device_id ) {
		if ( false === $wpdb->delete( $devices_table, array( 'id' => $device_id ) ) ) {
			$cleanup[] = 'a fixture device could not be removed';
		}
	}
	foreach ( $grant_ids as $grant_id ) {
		if ( false === $wpdb->delete( $grants_table, array( 'id' => $grant_id ) ) ) {
			$cleanup[] = 'a fixture pairing grant could not be removed';
		}
	}
	foreach ( $user_ids as $scoped_user_id ) {
		if ( false === $wpdb->delete( $scopes_table, array( 'user_id' => $scoped_user_id ), array( '%d' ) ) ) {
			$cleanup[] = 'the fixture group assignments could not be removed';
		}
		if ( false === $wpdb->delete( $duties_table, array( 'user_id' => $scoped_user_id ), array( '%d' ) ) ) {
			$cleanup[] = 'the fixture servant duties could not be removed';
		}
	}
	if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id LIKE %s', $links_table, $wpdb->esc_like( $prefix ) . '%' ) ) ) {
		$cleanup[] = 'the fixture participant links could not be removed';
	}
	foreach ( array( 'emergency_family_members', 'emergency_families' ) as $household_table ) {
		if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id LIKE %s', Installer::table( $household_table ), $wpdb->esc_like( $prefix ) . '%' ) ) ) {
			$cleanup[] = 'the fixture household could not be removed';
		}
	}
	if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id LIKE %s', $people_table, $wpdb->esc_like( $prefix ) . '%' ) ) ) {
		$cleanup[] = 'the fixture participants could not be removed';
	}
	if ( $group_id > 0 && false === $wpdb->delete( $groups_table, array( 'id' => $group_id ), array( '%d' ) ) ) {
		$cleanup[] = 'the fixture group could not be removed';
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $user_ids as $user_id ) {
		wp_delete_user( $user_id );
	}
}

if ( array() !== $cleanup ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WP-CLI-only diagnostic; no HTML response is rendered.
	throw new RuntimeException( 'Mobile pairing matrix smoke test teardown failed: ' . implode( '; ', $cleanup ) . '.' . ( $test_error instanceof Throwable ? ' Original failure: ' . $test_error->getMessage() : '' ) );
}
if ( $test_error instanceof Throwable ) {
	throw $test_error;
}

WP_CLI::success( 'Every administrator role paired and read back its full scope list, on Android and the web app, Group Overseers with and without a servant duty paired and were listed as connected, a territory-only phone stayed connected when its Group Overseer gained the talk duty, a participant web app read the schedule that a territory-only phone may not, a Secretary\'s connect link paired one participant phone once, an iPhone/iPad code from a Secretary\'s phone connected one web app once, never the Android app, and was listed and revoked with the links, a Coordinator\'s phone made an administrator link for the linked Secretary that paired only in administrator mode with his own plan, and one that stopped working once that phone was disconnected, while the Secretary\'s phone and an older app were refused, only the Coordinator and the Secretary made codes for an elder and a household contact, and a 24-hour one-time code paired after its maker signed out, was listed while waiting and stopped once revoked.' );
