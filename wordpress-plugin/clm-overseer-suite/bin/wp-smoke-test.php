#!/usr/bin/env php
<?php
/**
 * Runtime smoke assertions for a disposable WordPress/MySQL installation.
 *
 * This file is run by WP-CLI after activating the production ZIP.
 *
 * @package CLM_Overseer_Suite
 */

// WP-CLI eval-file executes after bootstrap, so strict_types cannot be declared.
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Jobs;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Participant_Web_App;
use CLM\OverseerSuite\Sensitive_Access;
use CLM\OverseerSuite\Web_Push;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only diagnostic before WordPress is available.
	fwrite( STDERR, "Run this smoke test through WP-CLI.\n" );
	exit( 2 );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

/**
 * Query a capability after deliberate runtime role mutations.
 *
 * @param WP_User $user       WordPress user whose effective grants are queried.
 * @param string  $capability Capability to query.
 * @return bool Whether the current runtime policy grants the capability.
 * @phpstan-impure Role and user caches are deliberately mutated between calls.
 */
function clm_overseer_smoke_user_can( WP_User $user, string $capability ): bool {
	return user_can( $user, $capability );
}

/**
 * Read the mutable database error after a query.
 *
 * @param wpdb $database Active WordPress database connection.
 * @return string Current database error, or an empty string on success.
 * @phpstan-impure Query methods mutate this value between calls.
 */
function clm_overseer_smoke_db_error( wpdb $database ): string {
	$properties = get_object_vars( $database );
	return is_string( $properties['last_error'] ?? null ) ? $properties['last_error'] : '';
}

/**
 * Count the notices one account has posted, whether they still show or not.
 *
 * @param wpdb $database Active WordPress database connection.
 * @param int  $user_id  Posting account.
 * @return int Number of stored notices.
 * @phpstan-impure Posting and cleaning up notices changes it between calls.
 */
function clm_overseer_smoke_notice_count( wpdb $database, int $user_id ): int {
	return (int) $database->get_var( $database->prepare( 'SELECT COUNT(*) FROM %i WHERE author_user_id = %d', Installer::table( 'announcements' ), $user_id ) );
}

/**
 * List what the items in a publisher's Inbox are about.
 *
 * @param string $participant_id Publisher.
 * @return list<string> The kind of every item, in alphabetical order.
 * @phpstan-impure Sending and answering a notice changes it between calls.
 */
function clm_overseer_smoke_inbox_kinds( string $participant_id ): array {
	$kinds = array_map( 'strval', array_column( \CLM\OverseerSuite\Domain\Notifications::list_for_participant( $participant_id )['items'], 'kind' ) );
	sort( $kinds );
	return $kinds;
}

/**
 * Count the notice files whose encrypted content is in the database.
 *
 * @param wpdb $database WordPress database object.
 * @return int Number of files, however many pieces each has.
 * @phpstan-impure Storing and removing files changes it between calls.
 */
function clm_overseer_smoke_stored_files( wpdb $database ): int {
	return (int) $database->get_var( $database->prepare( 'SELECT COUNT(DISTINCT media_id) FROM %i', Installer::table( 'private_media_parts' ) ) );
}

/**
 * List the files of a notice that was sent for approval.
 *
 * @param string $id What was sent for approval.
 * @return array<string,string> Identifiers by file name.
 * @phpstan-impure Sending, approving and cleaning up changes it between calls.
 */
function clm_overseer_smoke_waiting_files( string $id ): array {
	$files = \CLM\OverseerSuite\Private_Media::list_announcement_attachments( array( $id ), \CLM\OverseerSuite\Private_Media::OWNER_TYPE_NOTICE_PROPOSAL )[ $id ] ?? array();
	return array_column( $files, 'id', 'fileName' );
}

/**
 * List the encrypted files in a private folder.
 *
 * @param string $base Private folder.
 * @return list<string> Paths of the stored files.
 * @phpstan-impure Storing and removing files changes it between calls.
 */
function clm_overseer_smoke_private_files( string $base ): array {
	$files = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) ) as $entry ) {
		if ( $entry instanceof SplFileInfo && $entry->isFile() && str_ends_with( $entry->getFilename(), '.clmenc' ) ) {
			$files[] = $entry->getPathname();
		}
	}
	return $files;
}

/**
 * Remove a private folder this run created, with everything in it.
 *
 * @param string $base Private folder.
 */
function clm_overseer_smoke_remove_folder( string $base ): void {
	if ( ! is_dir( $base ) || is_link( $base ) ) {
		return;
	}
	$entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $entries as $entry ) {
		if ( ! $entry instanceof SplFileInfo ) {
			continue;
		}
		if ( $entry->isDir() && ! $entry->isLink() ) {
			rmdir( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable private folder of this run.
		} else {
			wp_delete_file( $entry->getPathname() );
		}
	}
	rmdir( $base ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable private folder of this run.
}

/**
 * Read one publisher's stored field-service report for a month, fresh from the database.
 *
 * @param wpdb   $database       Database connection.
 * @param string $table          Field-service reports table.
 * @param string $participant_id Publisher id.
 * @param int    $month          Calendar month.
 * @param int    $year           Calendar year.
 * @return array<string,mixed>|null The stored row, or null when there is none.
 *
 * @phpstan-impure
 */
function clm_overseer_smoke_field_service_report( wpdb $database, string $table, string $participant_id, int $month, int $year ): ?array {
	$row = $database->get_row(
		$database->prepare( 'SELECT * FROM %i WHERE participant_id = %s AND month = %d AND year = %d', $table, $participant_id, $month, $year ),
		ARRAY_A
	);
	return is_array( $row ) ? $row : null;
}

/**
 * The waiting marks of the push test's devices, in the order of their ids.
 *
 * Impure: the deliveries between two reads change them.
 *
 * @phpstan-impure
 * @param wpdb   $database Database.
 * @param string $table    Subscription table.
 * @param string $column   Pending column.
 * @return list<int>
 */
function clm_overseer_smoke_push_pending( wpdb $database, string $table, string $column ): array {
	return array_map( 'intval', $database->get_col( $database->prepare( 'SELECT %i FROM %i WHERE device_id LIKE %s ORDER BY device_id', $column, $table, 'clm-smoke-push-%' ) ) );
}

/**
 * When WP-Cron tries one kind of push again; 0 when it does not.
 *
 * Impure: the deliveries between two reads change it.
 *
 * @phpstan-impure
 * @param string $kind    `message` or `inbox`.
 * @param int    $attempt Number of the try.
 */
function clm_overseer_smoke_push_event( string $kind, int $attempt ): int {
	return (int) wp_next_scheduled( Web_Push::RETRY_HOOK, array( $kind, $attempt ) );
}

/**
 * Read the schema marker after an intentional migration or rollback fixture.
 *
 * @return string Current plugin schema marker.
 * @phpstan-impure Migration fixtures update this option between calls.
 */
function clm_overseer_smoke_schema_version(): string {
	return (string) get_option( Installer::DB_VERSION_OPTION, '' );
}

/** Fail the smoke test with a stable diagnostic. */
$fail = static function ( string $message ): never {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable internal CI diagnostic, never rendered in a web response.
	throw new RuntimeException( 'Congregation Assistant WordPress smoke test failed: ' . $message );
};

if ( ! is_plugin_active( 'clm-overseer-suite/clm-overseer-suite.php' ) ) {
	$fail( 'the production plugin is not active.' );
}
if ( Installer::SCHEMA_VERSION !== clm_overseer_smoke_schema_version() ) {
	$fail( 'the schema version option is not ready.' );
}

if ( ! Installer::maybe_upgrade() ) {
	$fail( 'the verified schema upgrade was unexpectedly deferred.' );
}

global $wpdb;
$role_profiles = array(
	Capabilities::ROLE_COORDINATOR      => Capabilities::coordinator_defaults(),
	Capabilities::ROLE_SERVICE_OVERSEER => Capabilities::service_overseer_defaults(),
	Capabilities::ROLE_SECRETARY        => Capabilities::secretary_defaults(),
	Capabilities::ROLE_GROUP_OVERSEER   => Capabilities::overseer_defaults(),
);
foreach ( $role_profiles as $role_slug => $profile_capabilities ) {
	$plugin_role = get_role( $role_slug );
	if ( ! $plugin_role instanceof WP_Role ) {
		$fail( sprintf( 'required WordPress role %s is missing.', $role_slug ) );
	}
	$actual_role_capabilities   = array_keys(
		array_filter(
			$plugin_role->capabilities,
			static fn ( mixed $granted ): bool => true === $granted
		)
	);
	$expected_role_capabilities = array_merge( array( 'read' ), $profile_capabilities );
	sort( $actual_role_capabilities, SORT_STRING );
	sort( $expected_role_capabilities, SORT_STRING );
	if ( $expected_role_capabilities !== $actual_role_capabilities ) {
		$fail( sprintf( 'WordPress role %s does not match its exact capability profile.', $role_slug ) );
	}
}

// WordPress can source roles from the global $wp_user_roles configuration
// instead of wp_options. Recreate that runtime twice from an intentionally
// stale profile to prove each fresh request is reconciled before services use
// it, rather than trusting the preceding request's in-memory mutation.
global $wp_roles, $wp_user_roles;
$original_wp_roles       = $wp_roles;
$original_current_user   = get_current_user_id();
$had_external_roles      = array_key_exists( 'wp_user_roles', $GLOBALS );
$original_external_roles = $GLOBALS['wp_user_roles'] ?? null;

// WP_Role mutators can update memory even when the underlying option write is
// blocked. Persist one forbidden false-valued key and suppress its removal to
// prove the raw-option verifier does not mistake that key for absence.
$role_option_name  = (string) $original_wp_roles->role_key;
$saved_role_option = get_option( $role_option_name, null );
if ( ! is_array( $saved_role_option ) || ! isset( $saved_role_option['subscriber']['capabilities'] ) ) {
	$fail( 'the persisted WordPress role policy could not be prepared for verification.' );
}
$blocked_role_option = $saved_role_option;
$blocked_role_option['subscriber']['capabilities'][ Capabilities::MANAGE_ACCESS ] = false;
update_option( $role_option_name, $blocked_role_option, false );
$wp_roles                = new WP_Roles();
$block_role_option_write = static fn( mixed $value, mixed $old_value ): mixed => $old_value;
add_filter( 'pre_update_option_' . $role_option_name, $block_role_option_write, 10, 2 );
if ( Capabilities::install() ) {
	$fail( 'a failed false-valued role-capability removal passed raw persistence verification.' );
}
remove_filter( 'pre_update_option_' . $role_option_name, $block_role_option_write, 10 );
update_option( $role_option_name, $saved_role_option, false );
$wp_roles = new WP_Roles();
if ( ! Capabilities::install() ) {
	$fail( 'the exact persisted WordPress role policy could not be restored after verification.' );
}

$runtime_probe_id = wp_insert_user(
	array(
		'user_login'   => 'clm-runtime-role-probe',
		'user_pass'    => wp_generate_password( 32, true, true ),
		'user_email'   => 'clm-runtime-role-probe@example.invalid',
		'display_name' => 'CLM runtime role probe',
		'role'         => Capabilities::ROLE_GROUP_OVERSEER,
	)
);
if ( is_wp_error( $runtime_probe_id ) || (int) $runtime_probe_id <= 0 ) {
	$fail( 'the external-role cache probe user could not be created.' );
}
$runtime_probe_id = (int) $runtime_probe_id;
$external_roles   = $original_wp_roles->roles;
$external_roles[ Capabilities::ROLE_GROUP_OVERSEER ]['capabilities'][ Capabilities::MANAGE_SUPPORT_ROSTER ] = true;
$wp_user_roles = $external_roles;
for ( $runtime_pass = 1; $runtime_pass <= 2; ++$runtime_pass ) {
	$wp_roles = new WP_Roles();
	wp_set_current_user( 0 );
	$preloaded_user = wp_set_current_user( $runtime_probe_id );
	if ( ! clm_overseer_smoke_user_can( $preloaded_user, Capabilities::MANAGE_SUPPORT_ROSTER ) ) {
		$fail( sprintf( 'external role cache probe was not stale on runtime pass %d.', $runtime_pass ) );
	}
	if (
		$wp_roles->use_db
		|| ! Capabilities::ensure_runtime_role_policy()
		|| clm_overseer_smoke_user_can( wp_get_current_user(), Capabilities::MANAGE_SUPPORT_ROSTER )
	) {
		$fail( sprintf( 'external role configuration was not reconciled on runtime pass %d.', $runtime_pass ) );
	}
	$group_role = get_role( Capabilities::ROLE_GROUP_OVERSEER );
	$actual     = $group_role instanceof WP_Role
		? array_keys( array_filter( $group_role->capabilities, static fn ( mixed $granted ): bool => true === $granted ) )
		: array();
	$expected   = array_merge( array( 'read' ), Capabilities::overseer_defaults() );
	sort( $actual, SORT_STRING );
	sort( $expected, SORT_STRING );
	if ( $expected !== $actual ) {
		$fail( sprintf( 'external role configuration remained stale on runtime pass %d.', $runtime_pass ) );
	}
}
wp_set_current_user( 0 );
wp_set_current_user( $original_current_user );
$wp_roles = $original_wp_roles;
if ( $had_external_roles ) {
	$wp_user_roles = $original_external_roles;
} else {
	unset( $wp_user_roles );
}
if ( ! wp_delete_user( $runtime_probe_id ) ) {
	$fail( 'the external-role cache probe user could not be removed.' );
}

// An external Administrator role may omit the independent CLM recovery
// capability. Exercise a real Administrator + Group Overseer migration to
// prove recovery is prepared before the source snapshot and exact user write.
$operator = get_user_by( 'id', $original_current_user );
if (
	! $operator instanceof WP_User
	|| ! Access::persist_exact_user_access_state(
		(int) $operator->ID,
		array( 'administrator' ),
		array( Capabilities::ROLE_GROUP_OVERSEER ),
		Capabilities::overseer_defaults()
	)
) {
	$fail( 'the external-role migration probe profile could not be prepared.' );
}
$operator = get_user_by( 'id', (int) $operator->ID );
if ( ! $operator instanceof WP_User ) {
	$fail( 'the external-role migration probe profile could not be reloaded.' );
}
$operator->remove_cap( Capabilities::MANAGE_SUPPORT_ROSTER );
if ( array_key_exists( Capabilities::MANAGE_SUPPORT_ROSTER, $operator->caps ) ) {
	$fail( 'the external-role migration probe could not create a repairable direct-capability gap.' );
}
delete_user_meta( (int) $operator->ID, 'clm_role_policy_version' );
delete_user_meta( (int) $operator->ID, 'clm_role_policy_pending' );
$saved_schema_version = clm_overseer_smoke_schema_version();
update_option( Installer::DB_VERSION_OPTION, '1.0.19', false );
$migration_roles = $original_wp_roles->roles;
unset(
	$migration_roles['administrator']['capabilities'][ Capabilities::MANAGE_ACCESS ],
	$migration_roles[ Capabilities::ROLE_GROUP_OVERSEER ],
	$migration_roles[ Capabilities::ROLE_SERVICE_OVERSEER ]
);
$wp_user_roles = $migration_roles;
$wp_roles      = new WP_Roles();
wp_set_current_user( 0 );
wp_set_current_user( (int) $operator->ID );
if (
	$wp_roles->use_db
	|| clm_overseer_smoke_user_can( wp_get_current_user(), Capabilities::MANAGE_ACCESS )
	|| ! Capabilities::install_and_migrate_role_policy( '1.0.19', false )
	|| ! Capabilities::ensure_runtime_role_policy()
	|| ! clm_overseer_smoke_user_can( wp_get_current_user(), Capabilities::MANAGE_ACCESS )
) {
	$fail( 'external Administrator recovery was not prepared before role-profile migration.' );
}
$wp_roles = $original_wp_roles;
if ( $had_external_roles ) {
	$wp_user_roles = $original_external_roles;
} else {
	// Null reads as "not set" to WP_Roles, which tests it with isset().
	$GLOBALS['wp_user_roles'] = null;
}
update_option( Installer::DB_VERSION_OPTION, $saved_schema_version, false );
wp_set_current_user( 0 );
wp_set_current_user( (int) $operator->ID );
// The forced 1.0.17 upgrade below must preserve this exact, marked
// empty-site Coordinator; the final access assertion verifies that transition.
if ( ! Capabilities::grant_bootstrap_user( (int) $operator->ID ) ) {
	$fail( 'the activating operator could not be restored after the external-role migration probe.' );
}

$tables = array_unique( Installer::tables() );
foreach ( $tables as $logical_name => $table_name ) {
	$exists = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
			$table_name
		)
	);
	if ( '1' !== (string) $exists ) {
		$fail( sprintf( 'required table %s (%s) is missing.', (string) $logical_name, $table_name ) );
	}
}
if ( '' !== clm_overseer_smoke_db_error( $wpdb ) ) {
	$fail( 'WordPress reported a database error after schema verification.' );
}

$mobile_devices               = Installer::table( 'mobile_devices' );
$mobile_pairing_grants        = Installer::table( 'mobile_pairing_grants' );
$mobile_groups                = Installer::table( 'groups' );
$mobile_overseer_groups       = Installer::table( 'overseer_groups' );
$mobile_fixture_prefix        = 'clm-smoke-migration-';
$mobile_fixture_pattern       = $wpdb->esc_like( $mobile_fixture_prefix ) . '%';
$mobile_v125_device_id        = 'clm-smoke-v125-bound-admin';
$mobile_v125_pairing_grant_id = 'clm-smoke-v125-bound-admin-grant';
$mobile_fixture_user_id       = 0;
$mobile_scope_group_id        = 0;
$mobile_session_manager       = null;
$mobile_v125_session_token    = null;
$mobile_test_error            = null;
$mobile_cleanup_errors        = array();

try {
	$removed_mobile_rows = $wpdb->query(
		$wpdb->prepare(
			'DELETE FROM %i WHERE id LIKE %s',
			$mobile_devices,
			$mobile_fixture_pattern
		)
	);
	if ( false === $removed_mobile_rows || '' !== clm_overseer_smoke_db_error( $wpdb ) ) {
		$fail( 'stale mobile migration fixtures could not be removed.' );
	}
	$removed_mobile_grant = $wpdb->delete(
		$mobile_pairing_grants,
		array( 'id' => $mobile_v125_pairing_grant_id ),
		array( '%s' )
	);
	if ( false === $removed_mobile_grant || '' !== clm_overseer_smoke_db_error( $wpdb ) ) {
		$fail( 'the stale version 1.0.25 mobile pairing fixture could not be removed.' );
	}
	$removed_mobile_device = $wpdb->delete(
		$mobile_devices,
		array( 'id' => $mobile_v125_device_id ),
		array( '%s' )
	);
	if ( false === $removed_mobile_device || '' !== clm_overseer_smoke_db_error( $wpdb ) ) {
		$fail( 'the stale version 1.0.25 mobile device fixture could not be removed.' );
	}
	$mobile_fixture_now    = current_time( 'mysql', true );
	$mobile_fixture_expiry = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );
	$mobile_fixtures       = array(
		'bound-participant'   => array(
			'participant_id'      => 'clm-smoke-participant-bound',
			'wp_user_id'          => null,
			'issuer_session_hash' => hash( 'sha256', 'clm-smoke-bound-participant-session' ),
			'mode'                => 'participant',
			'scopes'              => 'schedule:read assignments:self',
			'should_revoke'       => false,
		),
		'unbound-participant' => array(
			'participant_id'      => 'clm-smoke-participant-unbound',
			'wp_user_id'          => null,
			'issuer_session_hash' => null,
			'mode'                => 'participant',
			'scopes'              => 'schedule:read assignments:self',
			'should_revoke'       => true,
		),
		'bound-admin'         => array(
			'participant_id'      => null,
			'wp_user_id'          => $original_current_user,
			'issuer_session_hash' => hash( 'sha256', 'clm-smoke-bound-admin-session' ),
			'mode'                => 'admin',
			'scopes'              => 'schedule:read',
			'should_revoke'       => true,
		),
		'unbound-admin'       => array(
			'participant_id'      => null,
			'wp_user_id'          => $original_current_user,
			'issuer_session_hash' => null,
			'mode'                => 'admin',
			'scopes'              => 'schedule:read',
			'should_revoke'       => true,
		),
	);
	foreach ( $mobile_fixtures as $fixture_suffix => $fixture ) {
		$fixture_id = $mobile_fixture_prefix . $fixture_suffix;
		$inserted   = $wpdb->insert(
			$mobile_devices,
			array(
				'id'                     => $fixture_id,
				'participant_id'         => $fixture['participant_id'],
				'wp_user_id'             => $fixture['wp_user_id'],
				'issuer_session_hash'    => $fixture['issuer_session_hash'],
				'mode'                   => $fixture['mode'],
				'scopes'                 => $fixture['scopes'],
				'public_key_der'         => 'smoke-public-key-' . $fixture_suffix,
				'public_key_fingerprint' => hash( 'sha256', 'smoke-public-key-' . $fixture_suffix ),
				'access_token_hash'      => hash( 'sha256', 'smoke-access-token-' . $fixture_suffix ),
				'access_expires_at'      => $mobile_fixture_expiry,
				'refresh_token_hash'     => hash( 'sha256', 'smoke-refresh-token-' . $fixture_suffix ),
				'refresh_expires_at'     => $mobile_fixture_expiry,
				'device_name'            => 'CLM migration smoke fixture',
				'platform'               => 'android',
				'app_version'            => '0.3.0-smoke',
				'created_by'             => $original_current_user,
				'created_at'             => $mobile_fixture_now,
				'updated_at'             => $mobile_fixture_now,
			)
		);
		if ( 1 !== $inserted ) {
			$fail( sprintf( 'mobile migration fixture %s could not be stored.', $fixture_suffix ) );
		}
	}

	update_option( Installer::DB_VERSION_OPTION, '1.0.24', false );
	if ( ! Installer::maybe_upgrade() ) {
		$fail( 'the mobile credential-policy migration was unexpectedly deferred.' );
	}
	if ( Installer::SCHEMA_VERSION !== clm_overseer_smoke_schema_version() ) {
		$fail( 'the mobile credential-policy migration did not advance the schema version.' );
	}
	$migrated_mobile_rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT id, revoked_at FROM %i WHERE id LIKE %s',
			$mobile_devices,
			$mobile_fixture_pattern
		),
		ARRAY_A
	);
	if ( 4 !== count( $migrated_mobile_rows ) || '' !== clm_overseer_smoke_db_error( $wpdb ) ) {
		$fail( 'the mobile credential-binding migration fixtures could not be verified.' );
	}
	$migrated_mobile_by_id = array_column( $migrated_mobile_rows, null, 'id' );
	foreach ( $mobile_fixtures as $fixture_suffix => $fixture ) {
		$fixture_id = $mobile_fixture_prefix . $fixture_suffix;
		if ( ! isset( $migrated_mobile_by_id[ $fixture_id ] ) ) {
			$fail( sprintf( 'mobile migration fixture %s disappeared during upgrade.', $fixture_suffix ) );
		}
		$was_revoked = null !== $migrated_mobile_by_id[ $fixture_id ]['revoked_at'];
		if ( (bool) $fixture['should_revoke'] !== $was_revoked ) {
			$fail( sprintf( 'mobile migration fixture %s has the wrong revocation state.', $fixture_suffix ) );
		}
	}
	$removed_mobile_rows = $wpdb->query(
		$wpdb->prepare(
			'DELETE FROM %i WHERE id LIKE %s',
			$mobile_devices,
			$mobile_fixture_pattern
		)
	);
	if ( 4 !== $removed_mobile_rows || '' !== clm_overseer_smoke_db_error( $wpdb ) ) {
		$fail( 'the mobile migration fixtures could not be removed after verification.' );
	}

	// A schedule administrator must hold every active group scope. Use a
	// dedicated disposable account so this live contract check never changes
	// the operator's access profile, even when an assertion throws.
	$mobile_fixture_suffix  = substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
	$mobile_fixture_user_id = wp_insert_user(
		array(
			'user_login'   => 'clm-mobile-smoke-' . $mobile_fixture_suffix,
			'user_pass'    => wp_generate_password( 32, true, true ),
			'user_email'   => 'clm-mobile-smoke-' . $mobile_fixture_suffix . '@example.invalid',
			'display_name' => 'CLM mobile smoke administrator',
			'role'         => 'subscriber',
		)
	);
	if ( is_wp_error( $mobile_fixture_user_id ) || (int) $mobile_fixture_user_id <= 0 ) {
		$fail( 'the disposable mobile administrator could not be created.' );
	}
	$mobile_fixture_user_id = (int) $mobile_fixture_user_id;
	if ( ! Capabilities::grant_bootstrap_user( $mobile_fixture_user_id ) ) {
		$fail( 'the disposable mobile administrator could not receive the Coordinator profile.' );
	}

	$mobile_active_groups = Access::verified_active_group_ids();
	if ( array() === $mobile_active_groups ) {
		$inserted_mobile_group = $wpdb->insert(
			$mobile_groups,
			array(
				'public_id'              => 'clm-mobile-smoke-' . $mobile_fixture_suffix,
				'label'                  => 'CLM mobile smoke group',
				'primary_participant_id' => null,
				'setup_placeholder'      => 0,
				'display_order'          => 0,
				'active'                 => 1,
				'created_at'             => $mobile_fixture_now,
				'updated_at'             => $mobile_fixture_now,
			)
		);
		$mobile_scope_group_id = (int) $wpdb->insert_id;
		if ( 1 !== $inserted_mobile_group || $mobile_scope_group_id <= 0 ) {
			$fail( 'the disposable mobile administrator group could not be created.' );
		}
		$mobile_active_groups = array( $mobile_scope_group_id );
	}
	foreach ( $mobile_active_groups as $mobile_group_id ) {
		$inserted_mobile_scope = $wpdb->insert(
			$mobile_overseer_groups,
			array(
				'user_id'     => $mobile_fixture_user_id,
				'group_id'    => $mobile_group_id,
				'assigned_at' => $mobile_fixture_now,
				'revoked_at'  => null,
				'assigned_by' => $original_current_user,
				'created_at'  => $mobile_fixture_now,
			)
		);
		if ( 1 !== $inserted_mobile_scope ) {
			$fail( 'the disposable mobile administrator could not receive every active group scope.' );
		}
	}
	if ( Access::refresh_user_groups( $mobile_fixture_user_id ) !== $mobile_active_groups ) {
		$fail( 'the disposable mobile administrator group scopes could not be verified.' );
	}

	wp_set_current_user( $mobile_fixture_user_id );
	$mobile_fixture_user = get_user_by( 'id', $mobile_fixture_user_id );
	if ( ! $mobile_fixture_user instanceof WP_User || true !== Mobile::admin_permission() ) {
		$fail( 'the disposable mobile administrator is not an active schedule administrator.' );
	}
	$mobile_admin_scopes = array( 'schedule:read' );
	if ( true === Access::permission( Capabilities::MANAGE_MEETING_PROGRAM ) ) {
		$mobile_admin_scopes[] = 'schedule:candidates';
		$mobile_admin_scopes[] = 'schedule:swap';
	}
	if ( true === Access::permission( Capabilities::MANAGE_SERVICE_SCHEDULE ) ) {
		$mobile_admin_scopes[] = 'service-schedule:candidates';
		$mobile_admin_scopes[] = 'service-schedule:swap';
	}
	if ( true === Access::permission( Capabilities::MANAGE_PUBLIC_TALKS ) ) {
		$mobile_admin_scopes[] = 'public-talks:candidates';
		$mobile_admin_scopes[] = 'public-talks:swap';
	}
	$mobile_admin_scope_string  = implode( ' ', $mobile_admin_scopes );
	$mobile_session_manager     = WP_Session_Tokens::get_instance( $mobile_fixture_user_id );
	$mobile_v125_session_token  = $mobile_session_manager->create( time() + WEEK_IN_SECONDS );
	$mobile_v125_session        = is_string( $mobile_v125_session_token )
		? $mobile_session_manager->get( $mobile_v125_session_token )
		: null;
	$mobile_session_fingerprint = new ReflectionMethod( Mobile::class, 'session_fingerprint' );
	$mobile_v125_session_hash   = is_array( $mobile_v125_session )
		? $mobile_session_fingerprint->invoke( null, $mobile_v125_session, $mobile_fixture_user )
		: null;
	if (
		! is_string( $mobile_v125_session_hash )
		|| 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $mobile_v125_session_hash )
	) {
		$fail( 'a live issuer session could not be prepared for the version 1.0.25 mobile fixtures.' );
	}
	$mobile_v125_pairing_code  = str_repeat( 'A', 43 );
	$mobile_v125_access_token  = str_repeat( 'B', 43 );
	$mobile_v125_refresh_token = str_repeat( 'C', 43 );

	$inserted_mobile_device = $wpdb->insert(
		$mobile_devices,
		array(
			'id'                     => $mobile_v125_device_id,
			'participant_id'         => null,
			'wp_user_id'             => $mobile_fixture_user_id,
			'issuer_session_hash'    => $mobile_v125_session_hash,
			'mode'                   => 'admin',
			'scopes'                 => $mobile_admin_scope_string,
			'public_key_der'         => 'smoke-v125-public-key',
			'public_key_fingerprint' => hash( 'sha256', 'smoke-v125-public-key' ),
			'access_token_hash'      => Crypto::token_hash( $mobile_v125_access_token, 'mobile.access' ),
			'access_expires_at'      => $mobile_fixture_expiry,
			'refresh_token_hash'     => Crypto::token_hash( $mobile_v125_refresh_token, 'mobile.refresh' ),
			'refresh_expires_at'     => $mobile_fixture_expiry,
			'device_name'            => 'CLM version 1.0.25 admin fixture',
			'platform'               => 'android',
			'app_version'            => '0.3.0-smoke',
			'created_by'             => $mobile_fixture_user_id,
			'created_at'             => $mobile_fixture_now,
			'updated_at'             => $mobile_fixture_now,
		)
	);
	if ( 1 !== $inserted_mobile_device ) {
		$fail( 'the version 1.0.25 admin device fixture could not be stored.' );
	}
	$inserted_mobile_grant = $wpdb->insert(
		$mobile_pairing_grants,
		array(
			'id'                  => $mobile_v125_pairing_grant_id,
			'token_hash'          => Crypto::token_hash( $mobile_v125_pairing_code, 'mobile.pairing' ),
			'participant_id'      => null,
			'wp_user_id'          => $mobile_fixture_user_id,
			'issuer_session_hash' => $mobile_v125_session_hash,
			'mode'                => 'admin',
			'scopes'              => $mobile_admin_scope_string,
			'expires_at'          => $mobile_fixture_expiry,
			'created_by'          => $mobile_fixture_user_id,
			'created_at'          => $mobile_fixture_now,
		)
	);
	if ( 1 !== $inserted_mobile_grant ) {
		$fail( 'the version 1.0.25 admin pairing fixture could not be stored.' );
	}

	update_option( Installer::DB_VERSION_OPTION, '1.0.25', false );
	if ( ! Installer::maybe_upgrade() ) {
		$fail( 'the version 1.0.25 mobile preservation upgrade was unexpectedly deferred.' );
	}
	$preserved_mobile_device = $wpdb->get_row(
		$wpdb->prepare(
			'SELECT participant_id, wp_user_id, issuer_session_hash, mode, scopes, access_expires_at, refresh_expires_at, platform, created_by, revoked_at FROM %i WHERE id = %s',
			$mobile_devices,
			$mobile_v125_device_id
		),
		ARRAY_A
	);
	$preserved_mobile_grant  = $wpdb->get_row(
		$wpdb->prepare(
			'SELECT participant_id, wp_user_id, issuer_session_hash, mode, client_type, scopes, expires_at, consumed_at, consumed_by_device_id, created_by, revoked_at FROM %i WHERE id = %s',
			$mobile_pairing_grants,
			$mobile_v125_pairing_grant_id
		),
		ARRAY_A
	);
	if (
		! is_array( $preserved_mobile_device )
		|| null !== $preserved_mobile_device['participant_id']
		|| (int) $preserved_mobile_device['wp_user_id'] !== $mobile_fixture_user_id
		|| $mobile_v125_session_hash !== $preserved_mobile_device['issuer_session_hash']
		|| 'admin' !== $preserved_mobile_device['mode']
		|| $mobile_admin_scope_string !== $preserved_mobile_device['scopes']
		|| strtotime( $preserved_mobile_device['access_expires_at'] . ' UTC' ) <= time()
		|| strtotime( $preserved_mobile_device['refresh_expires_at'] . ' UTC' ) <= time()
		|| 'android' !== $preserved_mobile_device['platform']
		|| (int) $preserved_mobile_device['created_by'] !== $mobile_fixture_user_id
		|| null !== $preserved_mobile_device['revoked_at']
	) {
		$fail( 'the version 1.0.25 admin device was not preserved exactly.' );
	}
	// Schema 1.0.60: a login still live at the upgrade lasts until it is disconnected.
	if ( Mobile::LOGIN_NEVER_EXPIRES !== $preserved_mobile_device['refresh_expires_at'] ) {
		$fail( 'the connected version 1.0.25 admin device did not get a login that lasts until it is disconnected.' );
	}
	if (
		! is_array( $preserved_mobile_grant )
		|| null !== $preserved_mobile_grant['participant_id']
		|| (int) $preserved_mobile_grant['wp_user_id'] !== $mobile_fixture_user_id
		|| $mobile_v125_session_hash !== $preserved_mobile_grant['issuer_session_hash']
		|| 'admin' !== $preserved_mobile_grant['mode']
		|| 'android' !== $preserved_mobile_grant['client_type']
		|| $mobile_admin_scope_string !== $preserved_mobile_grant['scopes']
		|| strtotime( $preserved_mobile_grant['expires_at'] . ' UTC' ) <= time()
		|| null !== $preserved_mobile_grant['consumed_at']
		|| null !== $preserved_mobile_grant['consumed_by_device_id']
		|| (int) $preserved_mobile_grant['created_by'] !== $mobile_fixture_user_id
		|| null !== $preserved_mobile_grant['revoked_at']
	) {
		$fail( 'the version 1.0.25 admin pairing grant was not preserved as usable Android access.' );
	}
	$pairing_grant_available = new ReflectionMethod( Mobile::class, 'pairing_grant_is_available' );
	$pairing_grant_contract  = new ReflectionMethod( Mobile::class, 'assert_pairing_grant_contract' );
	$issuer_session_active   = new ReflectionMethod( Mobile::class, 'issuer_session_is_active' );
	$grant_target_active     = new ReflectionMethod( Mobile::class, 'assert_grant_target_active' );
	$stored_device_contract  = new ReflectionMethod( Mobile::class, 'assert_stored_device_contract' );
	if (
		true !== $pairing_grant_available->invoke( null, $mobile_v125_pairing_code )
		|| true !== $issuer_session_active->invoke( null, $mobile_fixture_user_id, $mobile_v125_session_hash )
	) {
		$fail( 'the preserved version 1.0.25 admin pairing grant is not exchangeable.' );
	}
	$pairing_grant_contract->invoke( null, $preserved_mobile_grant, 'admin', 'android' );
	$grant_target_active->invoke( null, $preserved_mobile_grant );
	$stored_device_contract->invoke( null, $preserved_mobile_device );
	if ( '1' === getenv( 'CLM_SMOKE_FORCE_MOBILE_FAILURE' ) ) {
		$fail( 'the forced mobile teardown probe reached its assertion point.' );
	}
} catch ( Throwable $error ) {
	$mobile_test_error = $error;
} finally {
	wp_set_current_user( $original_current_user );
	if ( $mobile_session_manager instanceof WP_Session_Tokens && is_string( $mobile_v125_session_token ) ) {
		$mobile_session_manager->destroy( $mobile_v125_session_token );
		if ( is_array( $mobile_session_manager->get( $mobile_v125_session_token ) ) ) {
			$mobile_cleanup_errors[] = 'the mobile issuer session remains after teardown';
		}
	}

	$wpdb->last_error = '';
	if (
		false === $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE id LIKE %s OR id = %s',
				$mobile_devices,
				$mobile_fixture_pattern,
				$mobile_v125_device_id
			)
		)
		|| '' !== clm_overseer_smoke_db_error( $wpdb )
	) {
		$mobile_cleanup_errors[] = 'mobile device fixtures could not be removed';
	}
	$wpdb->last_error = '';
	if (
		false === $wpdb->delete(
			$mobile_pairing_grants,
			array( 'id' => $mobile_v125_pairing_grant_id ),
			array( '%s' )
		)
		|| '' !== clm_overseer_smoke_db_error( $wpdb )
	) {
		$mobile_cleanup_errors[] = 'mobile pairing fixtures could not be removed';
	}

	if ( $mobile_fixture_user_id > 0 ) {
		$wpdb->last_error = '';
		if (
			false === $wpdb->delete(
				$mobile_overseer_groups,
				array( 'user_id' => $mobile_fixture_user_id ),
				array( '%d' )
			)
			|| '' !== clm_overseer_smoke_db_error( $wpdb )
		) {
			$mobile_cleanup_errors[] = 'mobile administrator scopes could not be removed';
		}
		if ( array() !== Access::refresh_user_groups( $mobile_fixture_user_id ) ) {
			$mobile_cleanup_errors[] = 'mobile administrator scope cache could not be cleared';
		}
		if ( ! wp_delete_user( $mobile_fixture_user_id ) ) {
			$mobile_cleanup_errors[] = 'mobile administrator account could not be removed';
		}
	}
	if ( $mobile_scope_group_id > 0 ) {
		$wpdb->last_error = '';
		if (
			false === $wpdb->delete(
				$mobile_groups,
				array( 'id' => $mobile_scope_group_id ),
				array( '%d' )
			)
			|| '' !== clm_overseer_smoke_db_error( $wpdb )
		) {
			$mobile_cleanup_errors[] = 'mobile administrator group could not be removed';
		}
	}

	update_option( Installer::DB_VERSION_OPTION, Installer::SCHEMA_VERSION, false );
	if ( Installer::SCHEMA_VERSION !== clm_overseer_smoke_schema_version() ) {
		$mobile_cleanup_errors[] = 'the schema version option could not be restored';
	}
	if (
		'0' !== (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE id LIKE %s OR id = %s',
				$mobile_devices,
				$mobile_fixture_pattern,
				$mobile_v125_device_id
			)
		)
		|| '0' !== (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE id = %s',
				$mobile_pairing_grants,
				$mobile_v125_pairing_grant_id
			)
		)
	) {
		$mobile_cleanup_errors[] = 'mobile fixture rows remain after teardown';
	}
	if ( $mobile_fixture_user_id > 0 && get_user_by( 'id', $mobile_fixture_user_id ) ) {
		$mobile_cleanup_errors[] = 'the mobile administrator account remains after teardown';
	}
	if (
		$mobile_scope_group_id > 0
		&& null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d',
				$mobile_groups,
				$mobile_scope_group_id
			)
		)
	) {
		$mobile_cleanup_errors[] = 'the mobile administrator group remains after teardown';
	}
}

if ( array() !== $mobile_cleanup_errors ) {
	$cleanup_message = 'mobile smoke teardown failed: ' . implode( '; ', $mobile_cleanup_errors ) . '.';
	if ( $mobile_test_error instanceof Throwable ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WP-CLI-only diagnostic; no HTML response is rendered.
		throw new RuntimeException( $cleanup_message, 0, $mobile_test_error );
	}
	$fail( $cleanup_message );
}
if ( $mobile_test_error instanceof Throwable ) {
	throw $mobile_test_error;
}

$support_table = Installer::table( 'support_assignments' );
$invite_tables = array(
	Installer::table( 'emergency_invites' ),
	Installer::table( 'public_talk_invites' ),
);
$smoke_week_id = 'clm-smoke-case-sensitive-role';
$now           = current_time( 'mysql', true );
// Forcing the schema back to 1.0.17 also replays the 1.0.41 assignment
// ownership migration, which fails closed unless every support row belongs to
// an existing participant in an existing group. Give the fixture real owners.
// The group is a setup placeholder so the site stays unconfigured and the
// replayed role-policy migration still preserves the bootstrap Coordinator.
$role_group_table          = Installer::table( 'groups' );
$role_participant_table    = Installer::table( 'participants' );
$role_group_public_id      = 'clm-smoke-case-sensitive-role-group';
$role_fixture_participants = array( 'clm-smoke-participant-upper', 'clm-smoke-participant-lower' );
$stored_role_group         = $wpdb->insert(
	$role_group_table,
	array(
		'public_id'         => $role_group_public_id,
		'label'             => 'Support-role migration fixture',
		'setup_placeholder' => 1,
		'display_order'     => 999998,
		'active'            => 1,
		'created_at'        => $now,
		'updated_at'        => $now,
	),
	array( '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
);
$role_group_id             = (int) $wpdb->insert_id;
if ( 1 !== $stored_role_group || $role_group_id < 1 ) {
	$fail( 'the support-role migration group fixture could not be stored.' );
}
foreach ( $role_fixture_participants as $role_participant_id ) {
	$stored_role_participant = $wpdb->insert(
		$role_participant_table,
		array(
			'id'         => $role_participant_id,
			'group_id'   => $role_group_id,
			'first_name' => 'Support',
			'last_name'  => 'Role Fixture',
			'gender'     => 'M',
			'created_at' => $now,
			'updated_at' => $now,
		),
		array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
	);
	if ( 1 !== $stored_role_participant ) {
		$fail( 'the support-role migration participant fixture could not be stored.' );
	}
}
$first_role = $wpdb->insert(
	$support_table,
	array(
		'id'              => 'clm-smoke-role-upper',
		'meeting_week_id' => $smoke_week_id,
		'role'            => 'WelcomeHost',
		'participant_id'  => 'clm-smoke-participant-upper',
		'group_id'        => $role_group_id,
		'created_at'      => $now,
		'updated_at'      => $now,
	),
	array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
);
if ( 1 !== $first_role ) {
	$fail( 'the pre-migration support-role fixture could not be stored.' );
}

// Exercise the real upgrade path from the previous case-insensitive contract.
$legacy_collation = $wpdb->query(
	$wpdb->prepare(
		'ALTER TABLE %i MODIFY COLUMN role varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL',
		$support_table
	)
);
if ( false === $legacy_collation || '' !== clm_overseer_smoke_db_error( $wpdb ) ) {
	$fail( 'the support-role migration fixture could not be prepared.' );
}
foreach ( $invite_tables as $invite_table ) {
	$wpdb->last_error = '';
	$dropped          = $wpdb->query(
		$wpdb->prepare(
			'ALTER TABLE %i DROP INDEX consumed_retention',
			$invite_table
		)
	);
	if ( false === $dropped || '' !== clm_overseer_smoke_db_error( $wpdb ) ) {
		$fail( 'the invite-index migration fixture could not be prepared.' );
	}
}
update_option( Installer::DB_VERSION_OPTION, '1.0.17', false );
if ( ! Installer::maybe_upgrade() ) {
	$fail( 'the support-role collation migration was unexpectedly deferred.' );
}
if ( Installer::SCHEMA_VERSION !== clm_overseer_smoke_schema_version() ) {
	$fail( 'the support-role collation migration did not advance the schema version.' );
}

$role_contract = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
		$support_table,
		'role'
	),
	ARRAY_A
);
if (
	! is_array( $role_contract )
	|| 'varchar' !== strtolower( (string) ( $role_contract['DATA_TYPE'] ?? '' ) )
	|| 50 !== (int) ( $role_contract['CHARACTER_MAXIMUM_LENGTH'] ?? 0 )
	|| 'NO' !== strtoupper( (string) ( $role_contract['IS_NULLABLE'] ?? '' ) )
	|| 'ascii' !== strtolower( (string) ( $role_contract['CHARACTER_SET_NAME'] ?? '' ) )
	|| 'ascii_bin' !== strtolower( (string) ( $role_contract['COLLATION_NAME'] ?? '' ) )
) {
	$fail( 'the support-role column is not byte-exact after upgrade.' );
}

$expected_invite_indexes = array(
	'expires_at'         => array( 'expires_at' ),
	'retention_time'     => array( 'updated_at', 'id' ),
	'consumed_retention' => array( 'last_used_at', 'id' ),
);
foreach ( $invite_tables as $invite_table ) {
	foreach ( $expected_invite_indexes as $index_name => $expected_columns ) {
		$columns = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s ORDER BY SEQ_IN_INDEX',
				$invite_table,
				$index_name
			)
		);
		if ( $expected_columns !== $columns ) {
			$fail( sprintf( 'invite index %s was not preserved or backfilled correctly.', $index_name ) );
		}
	}
	$redundant_indexes = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME IN (%s,%s) ORDER BY INDEX_NAME',
			$invite_table,
			'disabled_retention',
			'expiry_retention'
		)
	);
	if ( array() !== $redundant_indexes ) {
		$fail( 'the invite-index upgrade accumulated redundant renamed indexes.' );
	}
}

$second_role  = $wpdb->insert(
	$support_table,
	array(
		'id'              => 'clm-smoke-role-lower',
		'meeting_week_id' => $smoke_week_id,
		'role'            => 'welcomehost',
		'participant_id'  => 'clm-smoke-participant-lower',
		'group_id'        => $role_group_id,
		'created_at'      => $now,
		'updated_at'      => $now,
	),
	array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
);
$stored_roles = $wpdb->get_col(
	$wpdb->prepare(
		'SELECT role FROM %i WHERE meeting_week_id = %s ORDER BY BINARY role',
		$support_table,
		$smoke_week_id
	)
);
if ( 1 !== $second_role || array( 'WelcomeHost', 'welcomehost' ) !== $stored_roles ) {
	$fail( 'case-distinct support-role IDs do not coexist at the database uniqueness boundary.' );
}
if ( 2 !== $wpdb->delete( $support_table, array( 'meeting_week_id' => $smoke_week_id ), array( '%s' ) ) ) {
	$fail( 'the support-role migration fixtures could not be removed.' );
}
foreach ( $role_fixture_participants as $role_participant_id ) {
	if ( 1 !== $wpdb->delete( $role_participant_table, array( 'id' => $role_participant_id ), array( '%s' ) ) ) {
		$fail( 'the support-role migration participant fixtures could not be removed.' );
	}
}
if ( 1 !== $wpdb->delete( $role_group_table, array( 'id' => $role_group_id ), array( '%d' ) ) ) {
	$fail( 'the support-role migration group fixture could not be removed.' );
}

$routes          = rest_get_server()->get_routes();
$required_routes = array(
	'/clm/v1/me',
	'/clm/v1/groups',
	'/clm/v1/groups/(?P<id>[A-Za-z0-9_-]{1,64})/combine',
	'/clm/v1/exports/authorize',
	'/clm/v1/branch-report',
	'/clm/v1/branch-report/sent',
	'/clm/v1/branch-report/reopen',
	'/clm/v1/public/session',
	'/clm/v1/public/session/extend',
	'/clm/v1/public/emergency',
	'/clm/v1/public/talk-confirmation',
	'/clm/v1/territories',
	'/clm/v1/territories/overview',
	'/clm/v1/territory-assignments',
	'/clm/v1/territory-boundaries',
	'/clm/v1/mobile/pairings',
	'/clm/v1/mobile/pairings/(?P<id>[A-Za-z0-9_-]{1,64})',
	'/clm/v1/mobile/pairing-targets',
	'/clm-mobile/v1/pair',
	'/clm-mobile/v1/me',
	'/clm-mobile/v1/privacy-notice/acknowledgement',
	'/clm/v1/privacy-notice',
	'/clm/v1/families',
	'/clm/v1/families/(?P<id>[A-Za-z0-9_-]{1,64})',
	'/clm/v1/emergency/info-request',
	'/clm-mobile/v1/families',
	'/clm-mobile/v1/families/(?P<id>[A-Za-z0-9_-]{1,64})',
	'/clm-mobile/v1/families/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
	'/clm-mobile/v1/self-emergency-info/confirm',
	'/clm-mobile/v1/messages',
	'/clm-mobile/v1/messages/version',
	'/clm-mobile/v1/messages/(?P<id>[A-Za-z0-9_-]{1,64})/turn-off',
	'/clm-mobile/v1/messages/proposals',
	'/clm-mobile/v1/messages/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/attachments/(?P<mediaId>[A-Za-z0-9_-]{1,64})',
	'/clm-mobile/v1/messages/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/withdraw',
	'/clm-mobile/v1/messages/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/approve',
	'/clm-mobile/v1/messages/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/decline',
	'/clm/v1/announcements/proposals',
	'/clm/v1/announcements/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/withdraw',
	'/clm/v1/announcements/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/approve',
	'/clm/v1/announcements/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/decline',
	'/clm-mobile/v1/inbox',
	'/clm-mobile/v1/inbox/(?P<id>[A-Za-z0-9_-]{1,64})/read',
	'/clm-mobile/v1/inbox/read-all',
	'/clm-mobile/v1/inbox/version',
	'/clm-mobile/v1/public-talks/(?P<id>[A-Za-z0-9_-]{1,64})/details',
	'/clm-mobile/v1/public-talks/(?P<id>[A-Za-z0-9_-]{1,64})/hospitality',
	'/clm-mobile/v1/public-talk-away/schedule-pdf',
	'/clm/v1/public-talk-away/schedule-pdf',
	'/clm-mobile/v1/assignments',
	'/clm-mobile/v1/away-dates',
	'/clm-mobile/v1/away-dates/remove',
	'/clm-mobile/v1/assignment-notices',
	'/clm-mobile/v1/assignment-notices/(?P<id>[A-Za-z0-9_-]{1,64})/withdraw',
	'/clm-mobile/v1/assignment-notices/(?P<id>[A-Za-z0-9_-]{1,64})/handled',
	'/clm/v1/assignment-notices',
	'/clm/v1/assignment-notices/(?P<id>[A-Za-z0-9_-]{1,64})/handled',
	'/clm-mobile/v1/hall-duties',
	'/clm-mobile/v1/hall-duties/fill',
	'/clm-mobile/v1/hall-duties/rota-pdf',
	'/clm-mobile/v1/hall-rota',
	'/clm/v1/hall-duties',
	'/clm/v1/hall-duties/fill',
	'/clm/v1/hall-duties/rota-pdf',
	'/clm/v1/hall-duties/view-link',
	'/clm-mobile/v1/field-service-meetings',
	'/clm-mobile/v1/field-service-meetings/arrangements',
	'/clm-mobile/v1/field-service-meetings/arrangements/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
	'/clm-mobile/v1/field-service-meetings/dates',
	'/clm-mobile/v1/field-service-meetings/dates/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
	'/clm-mobile/v1/field-service-meetings/schedule-pdf',
	'/clm-mobile/v1/shepherding-calls',
	'/clm-mobile/v1/shepherding-calls/overview',
	'/clm-mobile/v1/shepherding-calls/skips/(?P<id>[A-Za-z0-9_-]{1,64})',
	'/clm-mobile/v1/shepherding-calls/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
	'/clm-mobile/v1/group-visits',
	'/clm-mobile/v1/group-visits/generate',
	'/clm-mobile/v1/group-visits/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
	'/clm-mobile/v1/group-visits/schedule-pdf',
	'/clm/v1/group-visits',
	'/clm/v1/group-visits/generate',
	'/clm/v1/group-visits/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
	'/clm/v1/group-visits/schedule-pdf',
	'/clm/v1/field-service-meetings',
	'/clm/v1/field-service-meetings/arrangements',
	'/clm/v1/field-service-meetings/arrangements/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
	'/clm/v1/field-service-meetings/dates',
	'/clm/v1/field-service-meetings/dates/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
	'/clm/v1/field-service-meetings/schedule-pdf',
	'/clm/v1/shepherding-calls',
	'/clm/v1/shepherding-calls/overview',
	'/clm/v1/shepherding-calls/skips/(?P<id>[A-Za-z0-9_-]{1,64})',
	'/clm/v1/shepherding-calls/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
	'/clm-mobile/v1/attendance',
	'/clm-mobile/v1/attendance/service-year',
	'/clm-mobile/v1/attendance/recent',
	'/clm-mobile/v1/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions',
	'/clm-mobile/v1/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore',
	'/clm-mobile/v1/service-schedule/revisions',
	'/clm-mobile/v1/service-schedule/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore',
	'/clm-mobile/v1/support-roster/revisions',
	'/clm-mobile/v1/support-roster/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore',
	'/clm-mobile/v1/schedule-drafts',
	'/clm-mobile/v1/schedule-drafts/publish',
	'/clm/v1/schedule-drafts',
	'/clm/v1/schedule-drafts/publish',
);
foreach ( $required_routes as $route ) {
	if ( ! isset( $routes[ $route ] ) ) {
		$fail( 'REST route registration is missing for ' . $route . '.' );
	}
}
if ( isset( $routes['/clm/v1/sensitive-unlock'] ) ) {
	$fail( 'the retired local-password unlock route is still registered.' );
}

$participant_app_files = array(
	'assets/participant-app-icon-180.png',
	'assets/participant-app-icon-192.png',
	'assets/participant-app-icon-512.png',
	'assets/participant-app-icon.svg',
	'assets/participant-service-worker.js',
	'assets/participant-web-app.css',
	'assets/participant-web-app.mjs',
	'assets/participant-web-core-v1.mjs',
	'includes/Participant_Web_App.php',
	'templates/participant-web-app.php',
	'templates/participant-web-manifest.php',
	'templates/participant-web-static-resource.php',
);
$plugin_directory      = defined( 'CLM_OVERSEER_SUITE_DIR' ) ? constant( 'CLM_OVERSEER_SUITE_DIR' ) : null;
if ( ! is_string( $plugin_directory ) || '' === $plugin_directory ) {
	$fail( 'the production plugin directory is unavailable.' );
}
foreach ( $participant_app_files as $participant_app_file ) {
	if ( ! is_readable( $plugin_directory . $participant_app_file ) ) {
		$fail( 'the participant web app is missing ' . $participant_app_file . '.' );
	}
}
if ( ! class_exists( Participant_Web_App::class ) ) {
	$fail( 'the participant web-app service is unavailable.' );
}
if ( Installer::REWRITE_VERSION !== (string) get_option( Installer::REWRITE_VERSION_OPTION, '' ) ) {
	$fail( 'the participant web-app rewrite version is not ready.' );
}
$rewrite_rules         = get_option( 'rewrite_rules', array() );
$participant_app_rules = array(
	'^clm/app/?$'                      => 'index.php?clm_participant_web_app=app',
	'^clm/app/manifest$'               => 'index.php?clm_participant_web_app=manifest',
	'^clm/app/service-worker$'         => 'index.php?clm_participant_web_app=service-worker',
	'^clm/app/app$'                    => 'index.php?clm_participant_web_app=script',
	'^clm/app/core$'                   => 'index.php?clm_participant_web_app=core',
	'^clm/app/admin$'                  => 'index.php?clm_participant_web_app=admin',
	'^clm/app/admin-ops$'              => 'index.php?clm_participant_web_app=admin-ops',
	'^clm/app/manifest\\.webmanifest$' => 'index.php?clm_participant_web_app=manifest',
	'^clm/app/service-worker\\.js$'    => 'index.php?clm_participant_web_app=service-worker',
	'^clm/app/app\\.js$'               => 'index.php?clm_participant_web_app=script',
	'^clm/app/core-v1\\.js$'           => 'index.php?clm_participant_web_app=core',
	'^clm/app/admin\\.js$'             => 'index.php?clm_participant_web_app=admin',
	'^clm/app/admin-ops\\.js$'         => 'index.php?clm_participant_web_app=admin-ops',
);
foreach (
	$participant_app_rules as $participant_app_rule => $participant_app_target
) {
	if (
		! is_array( $rewrite_rules )
		|| ! isset( $rewrite_rules[ $participant_app_rule ] )
		|| $participant_app_target !== $rewrite_rules[ $participant_app_rule ]
	) {
		$fail( 'the participant web-app rewrite rule is missing or incorrect for ' . $participant_app_rule . '.' );
	}
}

if (
	false === has_action( Jobs::HOURLY_HOOK, array( Jobs::class, 'run_hourly' ) )
	|| false === has_action( Jobs::DAILY_HOOK, array( Jobs::class, 'run_daily' ) )
	|| ! Jobs::cron_ready()
) {
	$fail( 'cron callbacks or recurring events are not registered.' );
}

$admin = get_user_by( 'login', 'clm-admin' );
if ( ! $admin instanceof WP_User || ! clm_overseer_smoke_user_can( $admin, Capabilities::MANAGE_ACCESS ) ) {
	$fail( 'the accountable activating operator did not retain bootstrap recovery access.' );
}
if ( ! in_array( Capabilities::ROLE_COORDINATOR, $admin->roles, true ) ) {
	$fail( 'the empty-site bootstrap Coordinator was not preserved across role-policy migration.' );
}
$expected_bootstrap = array(
	'user_id' => (int) $admin->ID,
	'status'  => 'awaiting_actor',
);
if ( get_option( Installer::BOOTSTRAP_ACCESS_OPTION, null ) !== $expected_bootstrap ) {
	$fail( 'WP-CLI activation did not retain the exact non-authorizing operator marker.' );
}
if ( Sensitive_Access::is_first_run_bootstrap_session( (int) $admin->ID ) ) {
	$fail( 'WP-CLI activation unexpectedly authorized a first-run browser session.' );
}

// Family reporting reads a UNION of one-to-one permissions and families; run
// it against the real database, not just the in-memory test double.
$family_table        = Installer::table( 'emergency_families' );
$family_member_table = Installer::table( 'emergency_family_members' );
$family_fixture_id   = 'clm-smoke-reporting-family';
$family_fixture_rows = array(
	'clm-smoke-family-parent' => 1,
	'clm-smoke-family-child'  => 0,
);
$stored_family       = $wpdb->insert(
	$family_table,
	array(
		'id'         => $family_fixture_id,
		'group_id'   => $role_group_id,
		'name'       => 'Family reporting fixture',
		'created_at' => $now,
		'updated_at' => $now,
	),
	array( '%s', '%d', '%s', '%s', '%s' )
);
if ( 1 !== $stored_family ) {
	$fail( 'the family-reporting fixture family could not be stored.' );
}
foreach ( $family_fixture_rows as $family_participant_id => $family_can_report ) {
	$stored_family_participant = $wpdb->insert(
		$role_participant_table,
		array(
			'id'         => $family_participant_id,
			'group_id'   => $role_group_id,
			'first_name' => 'Family',
			'last_name'  => 'Fixture ' . $family_participant_id,
			'gender'     => 'F',
			'created_at' => $now,
			'updated_at' => $now,
		),
		array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
	);
	$stored_family_member      = $wpdb->insert(
		$family_member_table,
		array(
			'id'                    => $family_participant_id . '-member',
			'family_id'             => $family_fixture_id,
			'participant_id'        => $family_participant_id,
			'relationship'          => null,
			'is_primary_contact'    => 0,
			'can_report_for_family' => $family_can_report,
			'created_at'            => $now,
		),
		array( '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
	);
	if ( 1 !== $stored_family_participant || 1 !== $stored_family_member ) {
		$fail( 'the family-reporting fixture members could not be stored.' );
	}
}
try {
	$parent_subjects = \CLM\OverseerSuite\Domain\Report_Delegates::subjects_for( 'clm-smoke-family-parent' );
	$child_subjects  = \CLM\OverseerSuite\Domain\Report_Delegates::subjects_for( 'clm-smoke-family-child' );
} catch ( \Throwable $family_error ) {
	$fail( 'family report permissions could not be read: ' . $family_error->getMessage() );
}
if ( array( 'clm-smoke-family-child' ) !== $parent_subjects || array() !== $child_subjects ) {
	$fail( 'family report permissions did not follow the "Can send reports" choice.' );
}
$wpdb->delete( $family_member_table, array( 'family_id' => $family_fixture_id ), array( '%s' ) );
$wpdb->delete( $family_table, array( 'id' => $family_fixture_id ), array( '%s' ) );
foreach ( array_keys( $family_fixture_rows ) as $family_participant_id ) {
	$wpdb->delete( $role_participant_table, array( 'id' => $family_participant_id ), array( '%s' ) );
}

// Congregation messages: run every query (the locked count, ordering, the
// cleanup DELETE ... ORDER BY ... LIMIT) against the real database, not just
// the in-memory test double, and prove text round-trips unchanged.
$announcement_table = Installer::table( 'announcements' );
$messenger_id       = wp_insert_user(
	array(
		'user_login'   => 'clm-smoke-messenger',
		'user_pass'    => wp_generate_password( 32, true, true ),
		'user_email'   => 'clm-smoke-messenger@example.invalid',
		'display_name' => 'Smoke Messenger',
		'role'         => Capabilities::ROLE_COORDINATOR,
	)
);
if ( is_wp_error( $messenger_id ) || (int) $messenger_id <= 0 ) {
	$fail( 'the messages fixture user could not be created.' );
}
$messenger_id = (int) $messenger_id;
if ( ! Access::persist_exact_user_access_state( $messenger_id, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
	$fail( 'the messages fixture Coordinator could not be prepared.' );
}
clean_user_cache( $messenger_id );
$messenger = get_user_by( 'id', $messenger_id );
if ( ! $messenger instanceof WP_User || Capabilities::ROLE_COORDINATOR !== Capabilities::exact_notice_board_role( $messenger ) ) {
	$fail( 'an exact Coordinator was not allowed to send congregation messages.' );
}
if ( ! \CLM\OverseerSuite\Domain\Memorial_Attendance::may_write_partakers( $messenger ) ) {
	$fail( 'an exact Coordinator was not allowed to enter the number of partakers.' );
}
$previous_user = get_current_user_id();
wp_set_current_user( $messenger_id );
try {
	$message_body  = "Kingdom Hall 🙏 “quotes” — Ngiyabonga\nArrive < 7pm & bring <family>";
	$empty_version = \CLM\OverseerSuite\Domain\Announcements::version();
	$first_id      = \CLM\OverseerSuite\Domain\Announcements::send( $messenger, "\u{200E}" . $message_body . "\x0C" );
	$second_id     = \CLM\OverseerSuite\Domain\Announcements::send( $messenger, 'Second message' );
	$showing       = \CLM\OverseerSuite\Domain\Announcements::active();
	$ids           = array_column( $showing, 'id' );
	if ( 2 !== count( $showing ) || ! in_array( $first_id, $ids, true ) || ! in_array( $second_id, $ids, true ) ) {
		$fail( 'sent congregation messages were not listed as showing.' );
	}
	$first = $showing[ array_search( $first_id, $ids, true ) ];
	if ( $message_body !== $first['body'] || 'Smoke Messenger' !== $first['authorName'] ) {
		$fail( 'a congregation message did not round-trip as plain text through the database.' );
	}
	$two_version = \CLM\OverseerSuite\Domain\Announcements::version();
	if ( $two_version === $empty_version || 1 !== preg_match( '/^[0-9a-f]{32}$/', $two_version ) ) {
		$fail( 'the messages version did not change when messages were sent.' );
	}
	$pinned_ids = static fn (): array => array_column( array_filter( \CLM\OverseerSuite\Domain\Announcements::active(), static fn ( array $notice ): bool => $notice['isPinned'] ), 'id' );
	\CLM\OverseerSuite\Domain\Announcements::set_pinned( $messenger, $first_id, true );
	\CLM\OverseerSuite\Domain\Announcements::set_pinned( $messenger, $second_id, true );
	if ( array( $second_id ) !== $pinned_ids() ) {
		$fail( 'pinning a notice did not take the pin off the other one.' );
	}
	// Two pinned ones, as a site from before 1.0.89 can have: the newest stays pinned.
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_pinned = 1, created_at = DATE_SUB(created_at, INTERVAL 1 HOUR) WHERE id = %s', $announcement_table, $first_id ) );
	\CLM\OverseerSuite\Domain\Announcements::keep_newest_pin();
	if ( array( $second_id ) !== $pinned_ids() ) {
		$fail( 'the upgrade did not leave the newest pinned notice pinned.' );
	}
	\CLM\OverseerSuite\Domain\Announcements::set_pinned( $messenger, $second_id, false );
	\CLM\OverseerSuite\Domain\Announcements::turn_off( $messenger, $first_id );
	if ( array( $second_id ) !== array_column( \CLM\OverseerSuite\Domain\Announcements::active(), 'id' ) ) {
		$fail( 'a turned-off congregation message kept showing.' );
	}
	if ( \CLM\OverseerSuite\Domain\Announcements::version() === $two_version ) {
		$fail( 'the messages version did not change when a message was turned off.' );
	}
	for ( $message_number = 2; $message_number <= \CLM\OverseerSuite\Domain\Announcements::MAX_ACTIVE; ++$message_number ) {
		\CLM\OverseerSuite\Domain\Announcements::send( $messenger, 'Filler ' . $message_number );
	}
	try {
		\CLM\OverseerSuite\Domain\Announcements::send( $messenger, 'One too many' );
		$fail( 'more than the maximum number of congregation messages could show at once.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $cap_error ) {
		if ( 409 !== $cap_error->status() ) {
			$fail( 'the message cap answered with the wrong error.' );
		}
	}
	// A message that stopped showing more than 30 days ago is deleted; a current one stays.
	$stale_id = 'clm-smoke-stale-message';
	$wpdb->insert(
		$announcement_table,
		array(
			'id'             => $stale_id,
			'body'           => 'Stale',
			'author_user_id' => $messenger_id,
			'author_name'    => 'Smoke Messenger',
			'created_at'     => gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ),
			'expires_at'     => gmdate( 'Y-m-d H:i:s', time() - 53 * DAY_IN_SECONDS ),
		)
	);
	\CLM\OverseerSuite\Domain\Announcements::purge_retention();
	if (
		null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %s', $announcement_table, $stale_id ) )
		|| $second_id !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %s', $announcement_table, $second_id ) )
	) {
		$fail( 'the congregation message cleanup deleted the wrong messages.' );
	}
} catch ( \Throwable $message_error ) {
	$fail( 'congregation messages failed against the real database: ' . $message_error->getMessage() );
} finally {
	wp_set_current_user( $previous_user );
}

// A notice an elder sends waits in a table of its own until the Coordinator or Secretary approves it
// (plugin 0.1.322). Against the real database: neither the board nor its version shows it before that,
// the approver's Inbox has it while it waits, a full board keeps it waiting, an approved one is up under
// the elder's name, and a declined change leaves the notice as it was.
$wait_table      = Installer::table( 'announcement_proposals' );
$wait_groups     = Installer::table( 'groups' );
$wait_people     = Installer::table( 'participants' );
$wait_devices    = Installer::table( 'mobile_devices' );
$wait_links      = Installer::table( 'user_links' );
$wait_inbox      = Installer::table( 'notifications' );
$wait_now        = gmdate( 'Y-m-d H:i:s' );
$wait_elder      = 'clm-smoke-wait-elder';
$wait_approver   = 'clm-smoke-wait-approver';
$wait_phone      = 'clm-smoke-wait-phone';
$wait_new        = 'clm-smoke-wait-new-notice';
$wait_change     = 'clm-smoke-wait-change';
$wait_title      = str_repeat( '’', \CLM\OverseerSuite\Domain\Announcements::MAX_TITLE_CHARS );
$wait_body       = "Hall cleaning 🙏 “Saturday”\nBring < 2 cloths & <gloves>";
$wait_group      = 0;
$wait_posted     = '';
$wait_errors     = array();
$wait_listener   = static function ( mixed $where = '', mixed $what = '' ) use ( &$wait_errors ): void {
	$wait_errors[] = ( is_string( $where ) ? $where : '' ) . ' ' . ( is_string( $what ) ? $what : '' );
};
$wait_device     = new ReflectionProperty( Mobile::class, 'device' );
$wait_device_was = $wait_device->getValue();
add_action( 'clm_overseer_internal_error', $wait_listener, 10, 2 );
try {
	$wpdb->insert(
		$wait_groups,
		array(
			'public_id'     => 'clm-smoke-wait-group',
			'label'         => 'Smoke waiting group',
			'display_order' => 997,
			'active'        => 1,
			'created_at'    => $wait_now,
			'updated_at'    => $wait_now,
		)
	);
	$wait_group    = (int) $wpdb->insert_id;
	$wait_inserted = 0;
	foreach ( array(
		$wait_elder    => array( 'Zoë', 'Elder' ),
		$wait_approver => array( 'Cora', 'Coordinator' ),
	) as $wait_person => $wait_name ) {
		$wait_inserted += (int) $wpdb->insert(
			$wait_people,
			array(
				'id'         => $wait_person,
				'group_id'   => $wait_group,
				'first_name' => $wait_name[0],
				'last_name'  => $wait_name[1],
				'gender'     => 'M',
				'is_elder'   => 1,
				'created_at' => $wait_now,
				'updated_at' => $wait_now,
			)
		);
	}
	$wait_inserted += (int) $wpdb->insert(
		$wait_links,
		array(
			'id'             => 'clm-smoke-wait-link',
			'wp_user_id'     => $messenger_id,
			'participant_id' => $wait_approver,
			'created_at'     => $wait_now,
			'updated_at'     => $wait_now,
		)
	);
	$wait_inserted += (int) $wpdb->insert(
		$wait_devices,
		array(
			'id'                     => $wait_phone,
			'participant_id'         => $wait_elder,
			'mode'                   => 'participant',
			'scopes'                 => 'schedule:read assignments:self',
			'public_key_der'         => 'smoke',
			'public_key_fingerprint' => hash( 'sha256', $wait_phone . 'key' ),
			'access_token_hash'      => hash( 'sha256', $wait_phone . 'access' ),
			'access_expires_at'      => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			'refresh_token_hash'     => hash( 'sha256', $wait_phone . 'refresh' ),
			'refresh_expires_at'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			'device_name'            => 'Smoke elder phone',
			'platform'               => 'android',
			'app_version'            => '0.90.0',
			'created_by'             => $messenger_id,
			'created_at'             => $wait_now,
			'updated_at'             => $wait_now,
		)
	);
	if ( $wait_group <= 0 || 4 !== $wait_inserted ) {
		$fail( 'the fixtures for a notice that waits for approval could not be created.' );
	}

	// The elder's own phone: a new notice for their group, and a change to one that is up.
	wp_set_current_user( 0 );
	$wait_device->setValue(
		null,
		array(
			'id'             => $wait_phone,
			'mode'           => 'participant',
			'participant_id' => $wait_elder,
		)
	);
	$wait_board     = \CLM\OverseerSuite\Domain\Announcements::active();
	$wait_version   = Mobile::messages_version();
	$wait_revisions = array_column( Mobile::notice_proposals()['notices'], 'revision', 'id' );
	Mobile::propose_notice(
		array(
			'id'              => $wait_new,
			'title'           => $wait_title,
			'body'            => $wait_body,
			'category'        => 'schedules',
			'audienceType'    => 'group',
			'audienceGroupId' => $wait_group,
			'isStanding'      => false,
			'expiryDays'      => 14,
		)
	);
	$wait_list  = Mobile::propose_notice(
		array(
			'id'           => $wait_change,
			'noticeId'     => $second_id,
			'revision'     => $wait_revisions[ $second_id ] ?? '',
			'title'        => 'Changed by an elder',
			'body'         => 'Changed by an elder',
			'category'     => 'general',
			'audienceType' => 'all',
			'isStanding'   => false,
			'expiryDays'   => null,
		)
	);
	$wait_first = $wait_list['waiting'][ (int) array_search( $wait_new, array_column( $wait_list['waiting'], 'id' ), true ) ];
	if (
		2 !== count( $wait_list['waiting'] )
		|| $wait_title !== $wait_first['title']
		|| $wait_body !== $wait_first['body']
		|| 'Zoë Elder' !== $wait_first['authorName']
		|| 'Smoke waiting group' !== $wait_first['audienceLabel']
		|| array( false, false ) !== array_column( $wait_list['waiting'], 'outdated' )
	) {
		$fail( 'an elder did not read back what they sent for approval.' );
	}
	if ( \CLM\OverseerSuite\Domain\Announcements::active() !== $wait_board || Mobile::messages_version() !== $wait_version || \CLM\OverseerSuite\Domain\Notice_Proposals::waiting_count() < 2 ) {
		$fail( 'a notice that waits for approval showed on the board.' );
	}
	if ( array( 'notice_proposal', 'notice_proposal' ) !== clm_overseer_smoke_inbox_kinds( $wait_approver ) ) {
		$fail( 'the Coordinator was not told of the notices that wait for approval.' );
	}

	// The Coordinator in WordPress. The board is full, so the first try leaves the notice waiting.
	$wait_device->setValue( null, $wait_device_was );
	wp_set_current_user( $messenger_id );
	try {
		\CLM\OverseerSuite\Domain\Announcements::admin_decide( $messenger, $wait_new, true );
		$fail( 'a notice was approved on a full board.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $wait_refusal ) {
		if ( 'too_many_messages' !== $wait_refusal->error_code() || 'open' !== $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %s', $wait_table, $wait_new ) ) ) {
			$fail( 'a full board refused a notice with the wrong answer, or it no longer waits.' );
		}
	}
	\CLM\OverseerSuite\Domain\Announcements::admin_decide( $messenger, $wait_change, false );
	$wait_kept = array_column( \CLM\OverseerSuite\Domain\Announcements::active(), 'body', 'id' );
	if ( 'Second message' !== ( $wait_kept[ $second_id ] ?? null ) ) {
		$fail( 'a declined change was put on the notice.' );
	}
	$wait_filler = array_values( array_diff( array_column( $wait_board, 'id' ), array( $second_id ) ) )[0] ?? '';
	\CLM\OverseerSuite\Domain\Announcements::turn_off( $messenger, $wait_filler );
	\CLM\OverseerSuite\Domain\Announcements::admin_decide( $messenger, $wait_new, true );
	$wait_posted = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT announcement_id FROM %i WHERE id = %s', $wait_table, $wait_new ) );
	$wait_shown  = array_column( \CLM\OverseerSuite\Domain\Announcements::active(), null, 'id' )[ $wait_posted ] ?? null;
	if (
		! is_array( $wait_shown )
		|| $wait_title !== $wait_shown['title']
		|| $wait_body !== $wait_shown['body']
		|| 'Zoë Elder' !== $wait_shown['authorName']
		|| $wait_group !== $wait_shown['audienceGroupId']
		|| Mobile::messages_version() === $wait_version
	) {
		$fail( 'an approved notice was not on the board as its author wrote it.' );
	}
	if ( array() !== clm_overseer_smoke_inbox_kinds( $wait_approver ) ) {
		$fail( 'an answered notice stayed in the Coordinator\'s Inbox.' );
	}
	if ( array( 'notice_approved', 'notice_declined' ) !== clm_overseer_smoke_inbox_kinds( $wait_elder ) ) {
		$fail( 'the elder was not told both answers.' );
	}

	// On the elder's phone it is theirs, and somebody who is no longer an elder sends nothing more.
	wp_set_current_user( 0 );
	$wait_device->setValue(
		null,
		array(
			'id'             => $wait_phone,
			'mode'           => 'participant',
			'participant_id' => $wait_elder,
		)
	);
	$wait_mine = array_column( Mobile::messages( '1' )['messages'], 'mine', 'id' );
	if ( true !== ( $wait_mine[ $wait_posted ] ?? null ) || array( false ) !== array_values( array_unique( array_diff_key( $wait_mine, array( $wait_posted => true ) ) ) ) ) {
		$fail( 'the elder\'s phone did not know which notice is theirs.' );
	}
	$wait_statuses = array_column( Mobile::notice_proposals()['answered'], 'status', 'id' );
	if ( 'approved' !== ( $wait_statuses[ $wait_new ] ?? null ) || 'declined' !== ( $wait_statuses[ $wait_change ] ?? null ) ) {
		$fail( 'the elder did not read the answers.' );
	}
	$wpdb->update( $wait_people, array( 'is_elder' => 0 ), array( 'id' => $wait_elder ) );
	try {
		Mobile::notice_proposals();
		$fail( 'a publisher read the list of notices that wait for approval.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $wait_refusal ) {
		if ( 403 !== $wait_refusal->status() ) {
			$fail( 'a publisher was refused the waiting notices with the wrong answer.' );
		}
	}

	// The same statements as when the elder's record is deleted.
	\CLM\OverseerSuite\Domain\Notice_Proposals::delete_for_participant( $wait_elder );
	\CLM\OverseerSuite\Domain\Announcements::release_author( $wait_elder );
	\CLM\OverseerSuite\Domain\Notice_Proposals::purge_retention();
	$wait_released = $wpdb->get_row( $wpdb->prepare( 'SELECT author_participant_id, author_name, disabled_at FROM %i WHERE id = %s', $announcement_table, $wait_posted ), ARRAY_A );
	if (
		0 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE author_participant_id = %s', $wait_table, $wait_elder ) )
		|| array(
			'author_participant_id' => null,
			'author_name'           => 'Zoë Elder',
			'disabled_at'           => null,
		) !== $wait_released
	) {
		$fail( 'a deleted elder\'s notices were not cleaned up as they should be.' );
	}
	if ( array() !== $wait_errors ) {
		$fail( 'a push or an Inbox item for a notice failed: ' . implode( '; ', $wait_errors ) );
	}
} catch ( \Throwable $wait_error ) {
	$fail( 'notices that wait for approval failed against the real database: ' . $wait_error->getMessage() );
} finally {
	remove_action( 'clm_overseer_internal_error', $wait_listener, 10 );
	$wait_device->setValue( null, $wait_device_was );
	wp_set_current_user( $previous_user );
	$wpdb->delete( $wait_table, array( 'author_participant_id' => $wait_elder ), array( '%s' ) );
	$wpdb->delete( $announcement_table, array( 'id' => $wait_posted ), array( '%s' ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE recipient_participant_id IN (%s, %s)', $wait_inbox, $wait_elder, $wait_approver ) );
	$wpdb->delete( $wait_links, array( 'id' => 'clm-smoke-wait-link' ), array( '%s' ) );
	$wpdb->delete( $wait_devices, array( 'id' => $wait_phone ), array( '%s' ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (%s, %s)', $wait_people, $wait_elder, $wait_approver ) );
	$wpdb->delete( $wait_groups, array( 'id' => $wait_group ), array( '%d' ) );
}

// Public-talk hospitality against the real database: the first offer wins,
// withdrawing reopens it, and a speaker change or retention releases it.
$hosts_table = Installer::table( 'public_talk_hosts' );
$talks_table = Installer::table( 'public_talks' );
$smoke_talk  = 'clm-smoke-visiting-talk';
$smoke_local = 'clm-smoke-local-talk';
$talk_now    = gmdate( 'Y-m-d H:i:s' );
$smoke_hosts = array( 'smoke-host-a', 'smoke-host-b' );
foreach ( $smoke_hosts as $smoke_host_id ) {
	if ( 1 !== $wpdb->insert(
		$role_participant_table,
		array(
			'id'         => $smoke_host_id,
			'group_id'   => $role_group_id,
			'first_name' => 'Hal',
			'last_name'  => 'Host',
			'gender'     => 'M',
			'created_at' => $talk_now,
			'updated_at' => $talk_now,
		)
	) ) {
		$fail( 'the hospitality host fixture could not be created.' );
	}
}
foreach ( array(
	$smoke_talk  => 0,
	$smoke_local => 1,
) as $smoke_talk_id => $smoke_is_local ) {
	if ( 1 !== $wpdb->insert(
		$talks_table,
		array(
			'id'                   => $smoke_talk_id,
			'date'                 => current_datetime()->modify( '+7 days' )->format( 'Y-m-d' ),
			'title'                => 'Smoke public talk',
			'speaker_name'         => 0 === $smoke_is_local ? 'Vic Visitor' : '',
			'speaker_congregation' => 0 === $smoke_is_local ? 'Hollybank' : '',
			'speaker_email'        => '',
			'is_local'             => $smoke_is_local,
			'status'               => 'planned',
			'media_notes'          => '',
			'notes'                => '',
			'row_version'          => 1,
			'created_at'           => $talk_now,
			'updated_at'           => $talk_now,
		)
	) ) {
		$fail( 'the hospitality talk fixture could not be created.' );
	}
}
$host_is       = static function ( ?string $expected, string $why ) use ( $wpdb, $hosts_table, $smoke_talk, $fail ): void {
	if ( $expected !== $wpdb->get_var( $wpdb->prepare( 'SELECT participant_id FROM %i WHERE talk_id = %s', $hosts_table, $smoke_talk ) ) ) {
		$fail( $why );
	}
};
$version_is    = static function ( int $expected, string $why ) use ( $wpdb, $talks_table, $smoke_talk, $fail ): void {
	if ( $expected !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT row_version FROM %i WHERE id = %s', $talks_table, $smoke_talk ) ) ) {
		$fail( $why );
	}
};
$refused       = static function ( callable $attempt, string $code ) use ( $fail ): void {
	try {
		$attempt();
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $refusal ) {
		if ( $code !== $refusal->error_code() ) {
			$fail( 'hospitality answered ' . $refusal->error_code() . ' instead of ' . $code . '.' );
		}
		return;
	}
	$fail( 'hospitality allowed what it must refuse (' . $code . ').' );
};
$previous_user = get_current_user_id();
wp_set_current_user( $messenger_id );
try {
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'smoke-host-a', $smoke_talk );
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'smoke-host-a', $smoke_talk );
	$refused( static fn() => \CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'smoke-host-b', $smoke_talk ), 'hospitality_arranged' );
	$refused( static fn() => \CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'smoke-host-a', $smoke_local ), 'hospitality_unavailable' );
	$host_is( 'smoke-host-a', 'the first hospitality offer did not win.' );
	$version_is( 2, "one offer did not move the talk's version on exactly once." );
	// Adding away dates finds the talk the publisher hosts, on the weekend meeting day.
	$smoke_date = current_datetime()->modify( '+7 days' )->format( 'Y-m-d' );
	$smoke_part = array(
		'date'              => $smoke_date,
		'label'             => 'Hospitality host',
		'noticeTarget'      => null,
		'canNotify'         => false,
		'alreadyNotified'   => false,
		'isHospitalityHost' => true,
	);
	if ( ( \CLM\OverseerSuite\Domain\Public_Talks::is_weekend_date( $smoke_date ) ? array( $smoke_part ) : array() )
		!== \CLM\OverseerSuite\Domain\Away_Self_Service::clashes( 'smoke-host-a', $smoke_date, $smoke_date, 'both' ) ) {
		$fail( 'away dates over a talk the publisher hosts were not checked.' );
	}
	$seen = \CLM\OverseerSuite\Domain\Public_Talk_Hospitality::state_for_talk( $smoke_talk, 'smoke-host-b', false );
	if ( array(
		'canOffer' => true,
		'arranged' => true,
		'mine'     => false,
	) !== $seen ) {
		$fail( 'another publisher did not see the hospitality as arranged.' );
	}
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::withdraw( 'smoke-host-b', $smoke_talk );
	$host_is( 'smoke-host-a', "someone else could withdraw the host's offer." );
	$version_is( 2, "refused and repeated offers moved the talk's version on." );
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::withdraw( 'smoke-host-a', $smoke_talk );
	$version_is( 3, "withdrawing did not move the talk's version on." );
	// Someone who leaves before the talk can't host; on the last day itself they can.
	$wpdb->update( $role_participant_table, array( 'leave_date' => current_datetime()->modify( '+6 days' )->format( 'Y-m-d' ) ), array( 'id' => 'smoke-host-b' ) );
	$refused( static fn() => \CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'smoke-host-b', $smoke_talk ), 'talk_assignee_ineligible' );
	$wpdb->update( $role_participant_table, array( 'leave_date' => $smoke_date ), array( 'id' => 'smoke-host-b' ) );
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'smoke-host-b', $smoke_talk );
	$host_is( 'smoke-host-b', 'withdrawing did not reopen hospitality.' );
	// A host's last day can't be before the talk they host, and they can't be given an away talk on its date.
	$smoke_departure = new ReflectionMethod( \CLM\OverseerSuite\Domain\Participants::class, 'assert_departure_assignments_reassigned' );
	$smoke_away      = new ReflectionMethod( \CLM\OverseerSuite\Domain\Public_Talk_Away::class, 'assert_no_local_clash' );
	$smoke_eve       = current_datetime()->modify( '+6 days' )->format( 'Y-m-d' );
	$refused( static fn() => $smoke_departure->invoke( null, 'smoke-host-b', $smoke_eve ), 'participant_has_future_assignments' );
	$refused( static fn() => $smoke_away->invoke( null, $smoke_date, 'smoke-host-b' ), 'talk_assignment_conflict' );
	$smoke_departure->invoke( null, 'smoke-host-b', $smoke_date );
	$smoke_departure->invoke( null, 'smoke-host-a', $smoke_eve );
	$smoke_away->invoke( null, $smoke_eve, 'smoke-host-b' );
	$smoke_away->invoke( null, $smoke_date, 'smoke-host-a' );
	// Deleting a publisher drops their offers and moves those talks' versions on.
	\CLM\OverseerSuite\Domain\Db::transaction(
		static function (): void {
			\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::delete_for_participant( 'smoke-host-b' );
		}
	);
	$host_is( null, "a deleted publisher's offer was not removed." );
	$version_is( 5, "removing a deleted publisher's offer did not move the talk's version on." );
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'smoke-host-b', $smoke_talk );
	// A cancelled talk, a new speaker or a deleted talk releases the offer
	// (Public_Talks calls this; see PublicTalksLifecycleTest). Updating a talk
	// needs a browser session, so the release itself runs here.
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::release_for_talk( $smoke_talk );
	$host_is( null, 'releasing the talk did not remove its hospitality offer.' );
	// Offers go 30 days after the talk.
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'smoke-host-a', $smoke_talk );
	$wpdb->update( $talks_table, array( 'date' => current_datetime()->modify( '-40 days' )->format( 'Y-m-d' ) ), array( 'id' => $smoke_talk ) );
	// A talk already over doesn't hold back a departure recorded late.
	$smoke_departure->invoke( null, 'smoke-host-a', current_datetime()->modify( '-50 days' )->format( 'Y-m-d' ) );
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::purge_retention();
	$host_is( null, 'an old hospitality offer was not removed.' );
	// So does an offer whose talk is gone.
	$wpdb->insert(
		$hosts_table,
		array(
			'talk_id'        => $smoke_talk,
			'participant_id' => 'smoke-host-a',
			'created_at'     => gmdate( 'Y-m-d H:i:s' ),
		)
	);
	$wpdb->delete( $talks_table, array( 'id' => $smoke_talk ) );
	\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::purge_retention();
	$host_is( null, 'a hospitality offer without its talk was not removed.' );
} catch ( \Throwable $hospitality_error ) {
	$fail( 'public-talk hospitality failed against the real database: ' . $hospitality_error->getMessage() );
} finally {
	wp_set_current_user( $previous_user );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE talk_id IN (%s, %s)', $hosts_table, $smoke_talk, $smoke_local ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (%s, %s)', $talks_table, $smoke_talk, $smoke_local ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (%s, %s)', $role_participant_table, $smoke_hosts[0], $smoke_hosts[1] ) );
}
// Hospitality limited to groups (schema 1.0.62) against the real database: a
// talk that names a group lets only its publishers offer, checked under the
// talk's row lock; a group no longer active doesn't count; and combining the
// group into another moves the talk to that one.
$hosp_groups_table = Installer::table( 'groups' );
$hosp_people_table = Installer::table( 'participants' );
$hosp_talk         = 'clm-smoke-hospitality-groups-talk';
$hosp_now          = gmdate( 'Y-m-d H:i:s' );
$hosp_group_ids    = array();
$hosp_people       = array();
try {
	foreach ( array(
		'clm-smoke-hospitality-one' => 'Smoke hospitality one',
		'clm-smoke-hospitality-two' => 'Smoke hospitality two',
	) as $hosp_public_id => $hosp_label ) {
		if ( 1 !== $wpdb->insert(
			$hosp_groups_table,
			array(
				'public_id'     => $hosp_public_id,
				'label'         => $hosp_label,
				'display_order' => 998,
				'active'        => 1,
				'created_at'    => $hosp_now,
				'updated_at'    => $hosp_now,
			)
		) ) {
			$fail( 'the hospitality group fixture could not be created.' );
		}
		$hosp_group_ids[] = (int) $wpdb->insert_id;
	}
	[ $hosp_one, $hosp_two ] = $hosp_group_ids;
	foreach ( array(
		'clm-smoke-hospitality-in'  => $hosp_two,
		'clm-smoke-hospitality-out' => $hosp_one,
	) as $hosp_person => $hosp_group ) {
		if ( 1 !== $wpdb->insert(
			$hosp_people_table,
			array(
				'id'         => $hosp_person,
				'group_id'   => $hosp_group,
				'first_name' => 'Hal',
				'last_name'  => 'Host',
				'gender'     => 'M',
				'created_at' => $hosp_now,
				'updated_at' => $hosp_now,
			)
		) ) {
			$fail( 'the hospitality publisher fixture could not be created.' );
		}
		$hosp_people[] = $hosp_person;
	}
	if ( 1 !== $wpdb->insert(
		$talks_table,
		array(
			'id'                    => $hosp_talk,
			'date'                  => current_datetime()->modify( '+7 days' )->format( 'Y-m-d' ),
			'title'                 => 'Smoke public talk',
			'speaker_name'          => 'Vic Visitor',
			'speaker_congregation'  => 'Hollybank',
			'speaker_email'         => '',
			'is_local'              => 0,
			'status'                => 'planned',
			'media_notes'           => '',
			'notes'                 => '',
			'hospitality_group_ids' => (string) $hosp_two,
			'row_version'           => 1,
			'created_at'            => $hosp_now,
			'updated_at'            => $hosp_now,
		)
	) ) {
		$fail( 'the hospitality groups talk fixture could not be created.' );
	}
	$hosp_host_is  = static function ( ?string $expected, string $why ) use ( $wpdb, $hosts_table, $hosp_talk, $fail ): void {
		if ( $expected !== $wpdb->get_var( $wpdb->prepare( 'SELECT participant_id FROM %i WHERE talk_id = %s', $hosts_table, $hosp_talk ) ) ) {
			$fail( $why );
		}
	};
	$previous_user = get_current_user_id();
	wp_set_current_user( $messenger_id );
	try {
		$hosp_seen = \CLM\OverseerSuite\Domain\Public_Talk_Hospitality::state_for_talk( $hosp_talk, 'clm-smoke-hospitality-out', false );
		if ( false !== $hosp_seen['canOffer'] || array(
			array(
				'id'    => $hosp_two,
				'label' => 'Smoke hospitality two',
			),
		) !== ( $hosp_seen['groups'] ?? null ) ) {
			$fail( 'a publisher of another group was not told that only the named group may offer.' );
		}
		$refused( static fn() => \CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'clm-smoke-hospitality-out', $hosp_talk ), 'hospitality_group_only' );
		$hosp_host_is( null, 'a publisher of another group could offer hospitality.' );
		\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'clm-smoke-hospitality-in', $hosp_talk );
		$hosp_host_is( 'clm-smoke-hospitality-in', "the named group's publisher could not offer hospitality." );
		\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::withdraw( 'clm-smoke-hospitality-in', $hosp_talk );
		// A group no longer active doesn't count: anyone may offer.
		$wpdb->update( $hosp_groups_table, array( 'active' => 0 ), array( 'id' => $hosp_two ) );
		\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::offer( 'clm-smoke-hospitality-out', $hosp_talk );
		$hosp_host_is( 'clm-smoke-hospitality-out', 'a talk naming only an inactive group did not let anyone offer.' );
		\CLM\OverseerSuite\Domain\Public_Talk_Hospitality::withdraw( 'clm-smoke-hospitality-out', $hosp_talk );
		$wpdb->update( $hosp_groups_table, array( 'active' => 1 ), array( 'id' => $hosp_two ) );
		// Combining group two into group one names group one on the talk, and moves its version on.
		$hosp_version = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT row_version FROM %i WHERE id = %s', $talks_table, $hosp_talk ) );
		\CLM\OverseerSuite\Domain\Db::transaction(
			static function () use ( $hosp_one, $hosp_two ): void {
				\CLM\OverseerSuite\Domain\Public_Talks::reassign_hospitality_groups_for_combine( $hosp_two, $hosp_one );
			}
		);
		$hosp_row = $wpdb->get_row( $wpdb->prepare( 'SELECT hospitality_group_ids, row_version FROM %i WHERE id = %s', $talks_table, $hosp_talk ), ARRAY_A );
		if ( ! is_array( $hosp_row ) || (string) $hosp_one !== (string) $hosp_row['hospitality_group_ids'] || $hosp_version + 1 !== (int) $hosp_row['row_version'] ) {
			$fail( 'combining groups did not move the talk to the group it joined.' );
		}
	} finally {
		wp_set_current_user( $previous_user );
	}
} catch ( \Throwable $hosp_error ) {
	$fail( 'hospitality groups failed against the real database: ' . $hosp_error->getMessage() );
} finally {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE talk_id = %s', $hosts_table, $hosp_talk ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $talks_table, $hosp_talk ) );
	foreach ( $hosp_people as $hosp_person ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $hosp_people_table, $hosp_person ) );
	}
	foreach ( $hosp_group_ids as $hosp_group_id ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $hosp_groups_table, $hosp_group_id ) );
	}
}
// Hall cleaning against the real database (schema 1.0.63): a week's two
// duties held by a group and by another congregation at the hall, an older
// app's "shared" choice, the rotation helper, the names-only rota and its
// PDF, removing a congregation that still has weeks, clearing a duty, and
// the cleaning-coordinator flag.
$hall_table       = Installer::table( 'hall_duties' );
$hall_groups      = Installer::table( 'groups' );
$hall_people      = Installer::table( 'participants' );
$hall_settings    = Installer::table( 'settings' );
$hall_now         = gmdate( 'Y-m-d H:i:s' );
$hall_monday_date = \CLM\OverseerSuite\Domain\Hall_Duties::week_start( \CLM\OverseerSuite\Domain\Hall_Duties::today() )->modify( '+10 weeks' );
$hall_monday      = $hall_monday_date->format( 'Y-m-d' );
$hall_last        = $hall_monday_date->modify( '+3 weeks' )->format( 'Y-m-d' );
$hall_participant = 'clm-smoke-cleaning-coordinator';
$hall_group       = 0;
$hall_saved_list  = $wpdb->get_var( $wpdb->prepare( 'SELECT setting_value FROM %i WHERE setting_key = %s', $hall_settings, 'hallCongregations' ) );
if ( 1 !== $wpdb->insert(
	$hall_groups,
	array(
		'public_id'     => 'clm-smoke-hall-group',
		'label'         => 'Smoke hall group',
		'display_order' => 999,
		'active'        => 1,
		'created_at'    => $hall_now,
		'updated_at'    => $hall_now,
	)
) ) {
	$fail( 'the hall cleaning group fixture could not be created.' );
}
$hall_group    = (int) $wpdb->insert_id;
$previous_user = get_current_user_id();
wp_set_current_user( $messenger_id );
try {
	$wpdb->replace(
		$hall_settings,
		array(
			'setting_key'   => 'hallCongregations',
			'setting_value' => \CLM\OverseerSuite\Domain\Settings::stored_json(
				array(
					array(
						'id'   => 201,
						'name' => 'Smoke Lakeside',
					),
					array(
						'id'   => 202,
						'name' => 'Smoke Hillview',
					),
				)
			),
			'is_encrypted'  => 0,
			'updated_at'    => $hall_now,
		)
	);
	\CLM\OverseerSuite\Domain\Congregation_Profile::reset();
	\CLM\OverseerSuite\Domain\Hall_Duties::save(
		array(
			'weeks' => array(
				array(
					'weekStart' => $hall_monday,
					'cleaning'  => $hall_group,
					'gardening' => array( 'congregationId' => 201 ),
				),
			),
		)
	);
	$hall_week = \CLM\OverseerSuite\Domain\Hall_Duties::plan( $hall_monday, 1 )['weeks'][0];
	if (
		$hall_group !== $hall_week['cleaning']['groupId'] || 'Smoke hall group' !== $hall_week['cleaning']['label']
		|| true !== $hall_week['gardening']['shared'] || null !== $hall_week['gardening']['groupId']
		|| 201 !== $hall_week['gardening']['congregationId'] || 'Smoke Lakeside' !== $hall_week['gardening']['label']
	) {
		$fail( 'the saved hall cleaning week did not read back.' );
	}
	$hall_own = \CLM\OverseerSuite\Domain\Hall_Duties::for_group( $hall_group, $hall_monday, $hall_monday );
	if ( array(
		array(
			'weekStart' => $hall_monday,
			'duty'      => 'cleaning',
		),
	) !== $hall_own ) {
		$fail( "a group's hall duties did not read back." );
	}
	// An older app sends "shared": it keeps the congregation's week as it is,
	// but with two congregations listed it cannot give our week away.
	\CLM\OverseerSuite\Domain\Hall_Duties::save(
		array(
			'weeks' => array(
				array(
					'weekStart' => $hall_monday,
					'cleaning'  => $hall_group,
					'gardening' => 'shared',
				),
			),
		)
	);
	try {
		\CLM\OverseerSuite\Domain\Hall_Duties::save(
			array(
				'weeks' => array(
					array(
						'weekStart' => $hall_monday,
						'cleaning'  => 'shared',
						'gardening' => 'shared',
					),
				),
			)
		);
		$fail( "an older app's unclear shared choice was accepted." );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $hall_refused ) {
		if ( 'app_update_required' !== $hall_refused->error_code() ) {
			throw $hall_refused;
		}
	}
	// The rotation helper fills only what nobody planned: 3 weeks after this one.
	$hall_filled = \CLM\OverseerSuite\Domain\Hall_Duties::fill(
		array(
			'from'    => $hall_monday,
			'weeks'   => 4,
			'duties'  => array( 'cleaning', 'gardening' ),
			'pattern' => array( $hall_group, array( 'congregationId' => 202 ) ),
		)
	);
	$hall_again  = \CLM\OverseerSuite\Domain\Hall_Duties::fill(
		array(
			'from'    => $hall_monday,
			'weeks'   => 4,
			'duties'  => array( 'cleaning', 'gardening' ),
			'pattern' => array( array( 'congregationId' => 201 ) ),
		)
	);
	$hall_rows   = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE week_start BETWEEN %s AND %s AND congregation_id = %d', $hall_table, $hall_monday, $hall_last, 202 ) );
	if ( 6 !== $hall_filled || 0 !== $hall_again || '4' !== $hall_rows ) {
		$fail( 'the rotation helper did not fill exactly the unplanned weeks.' );
	}
	$hall_rota = \CLM\OverseerSuite\Domain\Hall_Duties::rota( $hall_monday, 2 );
	if (
		\CLM\OverseerSuite\Domain\Congregation_Profile::congregation_name() !== $hall_rota['weeks'][0]['cleaning']
		|| 'Smoke Lakeside' !== $hall_rota['weeks'][0]['gardening']
		|| 'Smoke Hillview' !== $hall_rota['weeks'][1]['cleaning']
		|| str_contains( (string) wp_json_encode( $hall_rota ), 'Smoke hall group' )
	) {
		$fail( 'the names-only hall rota showed the wrong names.' );
	}
	$hall_pdf = \CLM\OverseerSuite\Hall_Rota_Export::build( $hall_monday, 4 );
	if ( ! str_starts_with( $hall_pdf['bytes'], '%PDF-' ) || 4 !== $hall_pdf['count'] ) {
		$fail( 'the hall rota PDF was not built.' );
	}
	try {
		\CLM\OverseerSuite\Domain\Hall_Duties::settle_congregations(
			array(
				array(
					'id'   => 201,
					'name' => 'Smoke Lakeside',
				),
			)
		);
		$fail( 'a congregation that still has weeks ahead was removed.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $hall_kept ) {
		if ( 'hall_congregation_has_weeks' !== $hall_kept->error_code() ) {
			throw $hall_kept;
		}
	}
	\CLM\OverseerSuite\Domain\Hall_Duties::save(
		array(
			'weeks' => array(
				array(
					'weekStart' => $hall_monday,
					'cleaning'  => null,
					'gardening' => array( 'congregationId' => 201 ),
				),
			),
		)
	);
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE week_start = %s', $hall_table, $hall_monday ) ) ) {
		$fail( 'clearing a hall duty did not remove only that duty.' );
	}
	if ( 1 !== $wpdb->insert(
		$hall_people,
		array(
			'id'                      => $hall_participant,
			'group_id'                => $hall_group,
			'first_name'              => 'Cleo',
			'last_name'               => 'Coordinator',
			'gender'                  => 'F',
			'is_cleaning_coordinator' => 1,
			'created_at'              => $hall_now,
			'updated_at'              => $hall_now,
		)
	) ) {
		$fail( 'the cleaning coordinator fixture could not be created.' );
	}
	$coordinator_is = static function ( bool $expected, string $why ) use ( $hall_participant, $fail ): void {
		if ( \CLM\OverseerSuite\Domain\Hall_Duties::participant_is_coordinator( $hall_participant ) !== $expected ) {
			$fail( $why );
		}
	};
	$coordinator_is( true, 'a ticked cleaning coordinator was not recognised.' );
	$wpdb->update( $hall_people, array( 'leave_date' => current_datetime()->modify( '-1 day' )->format( 'Y-m-d' ) ), array( 'id' => $hall_participant ) );
	$coordinator_is( false, 'a departed cleaning coordinator could still plan hall cleaning.' );
} catch ( \Throwable $hall_error ) {
	$fail( 'hall cleaning failed against the real database: ' . $hall_error->getMessage() );
} finally {
	wp_set_current_user( $previous_user );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE week_start BETWEEN %s AND %s', $hall_table, $hall_monday, $hall_last ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $hall_people, $hall_participant ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $hall_groups, $hall_group ) );
	if ( is_string( $hall_saved_list ) ) {
		$wpdb->update( $hall_settings, array( 'setting_value' => $hall_saved_list ), array( 'setting_key' => 'hallCongregations' ) );
	} else {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE setting_key = %s', $hall_settings, 'hallCongregations' ) );
	}
	\CLM\OverseerSuite\Domain\Congregation_Profile::reset();
}

// The territory servant tick against the real database (schema 1.0.61): a
// ticked, current publisher in an active group is a servant; unticked,
// departed, inactive or in a closed group, they are not.
$servant_groups      = Installer::table( 'groups' );
$servant_people      = Installer::table( 'participants' );
$servant_now         = gmdate( 'Y-m-d H:i:s' );
$servant_participant = 'clm-smoke-territory-servant';
$servant_group       = 0;
if ( 1 !== $wpdb->insert(
	$servant_groups,
	array(
		'public_id'     => 'clm-smoke-servant-group',
		'label'         => 'Smoke servant group',
		'display_order' => 998,
		'active'        => 1,
		'created_at'    => $servant_now,
		'updated_at'    => $servant_now,
	)
) ) {
	$fail( 'the territory servant group fixture could not be created.' );
}
$servant_group = (int) $wpdb->insert_id;
try {
	if ( 1 !== $wpdb->insert(
		$servant_people,
		array(
			'id'                   => $servant_participant,
			'group_id'             => $servant_group,
			'first_name'           => 'Tess',
			'last_name'            => 'Servant',
			'gender'               => 'F',
			'is_territory_servant' => 0,
			'created_at'           => $servant_now,
			'updated_at'           => $servant_now,
		)
	) ) {
		$fail( 'the territory servant fixture could not be created.' );
	}
	$servant_is = static function ( bool $expected, string $why ) use ( $servant_participant, $fail ): void {
		if ( \CLM\OverseerSuite\Domain\Territory_Servants::participant_is_servant( $servant_participant ) !== $expected ) {
			$fail( $why );
		}
	};
	$servant_is( false, 'an unticked publisher was taken for a territory servant.' );
	$wpdb->update( $servant_people, array( 'is_territory_servant' => 1 ), array( 'id' => $servant_participant ) );
	$servant_is( true, 'a ticked territory servant was not recognised.' );
	$wpdb->update( $servant_groups, array( 'active' => 0 ), array( 'id' => $servant_group ) );
	$servant_is( false, 'a territory servant in a closed group kept the territory tools.' );
	$wpdb->update( $servant_groups, array( 'active' => 1 ), array( 'id' => $servant_group ) );
	$wpdb->update( $servant_people, array( 'active' => 0 ), array( 'id' => $servant_participant ) );
	$servant_is( false, 'an inactive territory servant kept the territory tools.' );
	$wpdb->update( $servant_people, array( 'active' => 1 ), array( 'id' => $servant_participant ) );
	$servant_is( true, 'a reactivated territory servant was not recognised.' );
	$wpdb->update( $servant_people, array( 'leave_date' => current_datetime()->modify( '-1 day' )->format( 'Y-m-d' ) ), array( 'id' => $servant_participant ) );
	$servant_is( false, 'a departed territory servant kept the territory tools.' );
} catch ( \Throwable $servant_error ) {
	$fail( 'the territory servant tick failed against the real database: ' . $servant_error->getMessage() );
} finally {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $servant_people, $servant_participant ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $servant_groups, $servant_group ) );
}

// Group leadership against the real database (plugin 0.1.226): Groups::led_groups()
// is the only authority for a group overseer's and assistant's reports on their
// publisher connection. The named overseer and assistant lead while they are
// current, in the group, and an elder or ministerial servant, and the group is
// active, not deleted and not merged; any one of those failing ends it.
$leader_groups    = Installer::table( 'groups' );
$leader_people    = Installer::table( 'participants' );
$leader_now       = gmdate( 'Y-m-d H:i:s' );
$leader_overseer  = 'clm-smoke-group-overseer';
$leader_assistant = 'clm-smoke-group-assistant';
$leader_member    = 'clm-smoke-group-member';
$leader_group     = 0;
$leader_other     = 0;
try {
	// Created inside the try, so the finally block removes whatever was made.
	foreach ( array(
		'clm-smoke-leader-group' => 'Smoke leader group',
		'clm-smoke-leader-other' => 'Smoke other group',
	) as $leader_public_id => $leader_label ) {
		if ( 1 !== $wpdb->insert(
			$leader_groups,
			array(
				'public_id'     => $leader_public_id,
				'label'         => $leader_label,
				'display_order' => 997,
				'active'        => 1,
				'created_at'    => $leader_now,
				'updated_at'    => $leader_now,
			)
		) ) {
			$fail( 'the group leadership group fixtures could not be created.' );
		}
		if ( 0 === $leader_group ) {
			$leader_group = (int) $wpdb->insert_id;
		} else {
			$leader_other = (int) $wpdb->insert_id;
		}
	}
	foreach (
		array(
			$leader_overseer  => array( 'Olu', 'Overseer', 1, 0 ),
			$leader_assistant => array( 'Abe', 'Assistant', 0, 1 ),
			$leader_member    => array( 'Eli', 'Elder', 1, 0 ),
		) as $leader_id => [ $leader_first, $leader_last, $leader_elder, $leader_ms ]
	) {
		if ( 1 !== $wpdb->insert(
			$leader_people,
			array(
				'id'                     => $leader_id,
				'group_id'               => $leader_group,
				'first_name'             => $leader_first,
				'last_name'              => $leader_last,
				'gender'                 => 'M',
				'is_elder'               => $leader_elder,
				'is_ministerial_servant' => $leader_ms,
				'created_at'             => $leader_now,
				'updated_at'             => $leader_now,
			)
		) ) {
			$fail( 'the group leadership publisher fixtures could not be created.' );
		}
	}
	if ( 1 !== $wpdb->update(
		$leader_groups,
		array(
			'primary_participant_id'   => $leader_overseer,
			'assistant_participant_id' => $leader_assistant,
		),
		array( 'id' => $leader_group )
	) ) {
		$fail( 'the group leadership fixture could not name its overseer and assistant.' );
	}
	$leads            = static function ( string $participant_id, ?string $role, string $why ) use ( $leader_group, $fail ): void {
		$expected = null === $role ? array() : array(
			array(
				'id'    => $leader_group,
				'label' => 'Smoke leader group',
				'role'  => $role,
			),
		);
		if ( \CLM\OverseerSuite\Domain\Groups::led_groups( $participant_id ) !== $expected ) {
			$fail( $why );
		}
	};
	$leader_today     = current_datetime()->format( 'Y-m-d' );
	$leader_yesterday = current_datetime()->modify( '-1 day' )->format( 'Y-m-d' );
	$leads( $leader_overseer, 'overseer', 'a named group overseer (an elder) was not found leading his group.' );
	$leads( $leader_assistant, 'assistant', 'a named assistant overseer (a ministerial servant) was not found leading his group.' );
	$leads( $leader_member, null, 'an elder who is not named overseer or assistant was taken for a group leader.' );
	$leads( 'clm-smoke-nobody', null, 'an unknown publisher was taken for a group leader.' );

	$wpdb->update( $leader_people, array( 'leave_date' => $leader_today ), array( 'id' => $leader_overseer ) );
	$leads( $leader_overseer, 'overseer', 'a group overseer stopped leading on his last day.' );
	$wpdb->update( $leader_people, array( 'leave_date' => $leader_yesterday ), array( 'id' => $leader_overseer ) );
	$leads( $leader_overseer, null, 'a departed group overseer kept his group\'s reports.' );
	$leads( $leader_assistant, 'assistant', 'the assistant stopped leading when the overseer departed.' );
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET leave_date = NULL WHERE id = %s', $leader_people, $leader_overseer ) );
	$leads( $leader_overseer, 'overseer', 'a group overseer whose leave date was cleared was not found leading again.' );

	$wpdb->update( $leader_people, array( 'active' => 0 ), array( 'id' => $leader_overseer ) );
	$leads( $leader_overseer, null, 'an inactive group overseer kept his group\'s reports.' );
	$wpdb->update( $leader_people, array( 'active' => 1 ), array( 'id' => $leader_overseer ) );

	$wpdb->update( $leader_people, array( 'group_id' => $leader_other ), array( 'id' => $leader_overseer ) );
	$leads( $leader_overseer, null, 'a group overseer moved to another group kept his old group\'s reports.' );
	$wpdb->update( $leader_people, array( 'group_id' => $leader_group ), array( 'id' => $leader_overseer ) );

	$wpdb->update( $leader_people, array( 'is_elder' => 0 ), array( 'id' => $leader_overseer ) );
	$leads( $leader_overseer, null, 'a group overseer who is no longer an elder or ministerial servant kept his group\'s reports.' );
	$wpdb->update( $leader_people, array( 'is_ministerial_servant' => 0 ), array( 'id' => $leader_assistant ) );
	$leads( $leader_assistant, null, 'an assistant who is no longer an elder or ministerial servant kept his group\'s reports.' );
	$wpdb->update( $leader_people, array( 'is_elder' => 1 ), array( 'id' => $leader_overseer ) );
	$wpdb->update( $leader_people, array( 'is_ministerial_servant' => 1 ), array( 'id' => $leader_assistant ) );
	$leads( $leader_overseer, 'overseer', 'a restored group overseer was not found leading again.' );

	$wpdb->update( $leader_groups, array( 'active' => 0 ), array( 'id' => $leader_group ) );
	$leads( $leader_overseer, null, 'the overseer of an inactive group kept its reports.' );
	$leads( $leader_assistant, null, 'the assistant of an inactive group kept its reports.' );
	$wpdb->update( $leader_groups, array( 'active' => 1 ), array( 'id' => $leader_group ) );

	$wpdb->update( $leader_groups, array( 'merged_into_group_id' => $leader_other ), array( 'id' => $leader_group ) );
	$leads( $leader_overseer, null, 'the overseer of a merged group kept its reports.' );
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET merged_into_group_id = NULL WHERE id = %d', $leader_groups, $leader_group ) );

	$wpdb->update( $leader_groups, array( 'deleted_at' => $leader_now ), array( 'id' => $leader_group ) );
	$leads( $leader_overseer, null, 'the overseer of a deleted group kept its reports.' );
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET deleted_at = NULL WHERE id = %d', $leader_groups, $leader_group ) );

	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET primary_participant_id = NULL WHERE id = %d', $leader_groups, $leader_group ) );
	$leads( $leader_overseer, null, 'a group overseer who is no longer named kept his group\'s reports.' );
	$leads( $leader_assistant, 'assistant', 'the assistant stopped leading when the overseer was cleared.' );
} catch ( \Throwable $leader_error ) {
	$fail( 'group leadership failed against the real database: ' . $leader_error->getMessage() );
} finally {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (%s, %s, %s)', $leader_people, $leader_overseer, $leader_assistant, $leader_member ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (%d, %d)', $leader_groups, $leader_group, $leader_other ) );
}

// The directories of current publishers against the real database. A leave
// date is the inclusive last day in site time and nothing clears the Active
// tick when it passes, so the publisher directory compares the leave date with
// today in SQL: no leave date or leaving today is listed, a last day yesterday
// is not. The support roster's directory returns each leave date instead.
$departed_groups_table = Installer::table( 'groups' );
$departed_people_table = Installer::table( 'participants' );
$departed_scope_table  = Installer::table( 'overseer_groups' );
$departed_now          = gmdate( 'Y-m-d H:i:s' );
$departed_staying      = 'clm-smoke-departed-staying';
$departed_last_day     = 'clm-smoke-departed-last-day';
$departed_gone         = 'clm-smoke-departed-gone';
$departed_people       = array( $departed_staying, $departed_last_day, $departed_gone );
$departed_group        = 0;
$departed_user         = 0;
$previous_user         = get_current_user_id();
try {
	if ( 1 !== $wpdb->insert(
		$departed_groups_table,
		array(
			'public_id'     => 'clm-smoke-departed-group',
			'label'         => 'Smoke departed group',
			'display_order' => 995,
			'active'        => 1,
			'created_at'    => $departed_now,
			'updated_at'    => $departed_now,
		)
	) ) {
		$fail( 'the departed-publisher group fixture could not be created.' );
	}
	$departed_group = (int) $wpdb->insert_id;
	$departed_new   = wp_insert_user(
		array(
			'user_login' => 'clm-smoke-departed-coordinator',
			'user_pass'  => wp_generate_password( 32, true, true ),
			'user_email' => 'clm-smoke-departed-coordinator@example.invalid',
			'role'       => Capabilities::ROLE_COORDINATOR,
		)
	);
	$departed_user  = is_int( $departed_new ) ? $departed_new : 0;
	if ( $departed_group <= 0 || $departed_user <= 0 ) {
		$fail( 'the departed-publisher fixtures could not be created.' );
	}
	if ( ! Access::persist_exact_user_access_state( $departed_user, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
		$fail( 'the departed-publisher Coordinator could not be prepared.' );
	}
	// Every active group: the assignment capabilities are congregation-wide.
	$departed_active_groups = Access::verified_active_group_ids();
	foreach ( $departed_active_groups as $departed_scope_group ) {
		if ( 1 !== $wpdb->insert(
			$departed_scope_table,
			array(
				'user_id'     => $departed_user,
				'group_id'    => $departed_scope_group,
				'assigned_at' => $departed_now,
				'created_at'  => $departed_now,
			)
		) ) {
			$fail( 'the departed-publisher Coordinator could not receive every active group scope.' );
		}
	}
	if ( ! in_array( $departed_group, $departed_active_groups, true ) || Access::refresh_user_groups( $departed_user ) !== $departed_active_groups ) {
		$fail( 'the departed-publisher Coordinator group scopes could not be verified.' );
	}
	// All three keep the Active tick on; only the leave date tells them apart.
	$departed_today     = current_datetime()->format( 'Y-m-d' );
	$departed_yesterday = current_datetime()->modify( '-1 day' )->format( 'Y-m-d' );
	foreach (
		array(
			$departed_staying  => array( 'Sam', 'Staying', null ),
			$departed_last_day => array( 'Lou', 'Leaving', $departed_today ),
			$departed_gone     => array( 'Gus', 'Gone', $departed_yesterday ),
		) as $departed_person => [ $departed_first, $departed_last, $departed_leave ]
	) {
		if ( 1 !== $wpdb->insert(
			$departed_people_table,
			array(
				'id'         => $departed_person,
				'group_id'   => $departed_group,
				'first_name' => $departed_first,
				'last_name'  => $departed_last,
				'gender'     => 'M',
				'active'     => 1,
				// Elders, so the public talk programme lists them as local speakers.
				'is_elder'   => 1,
				'leave_date' => $departed_leave,
				'created_at' => $departed_now,
				'updated_at' => $departed_now,
			)
		) ) {
			$fail( 'a departed-publisher fixture could not be created.' );
		}
	}
	$departed_lists_current = static function ( string $directory, array $rows ) use ( $departed_people, $departed_staying, $departed_last_day, $departed_gone, $fail ): void {
		$listed = array_values( array_intersect( $departed_people, array_column( $rows, 'id' ) ) );
		if ( in_array( $departed_gone, $listed, true ) ) {
			$fail( sprintf( 'the %s listed a publisher whose last day was yesterday.', $directory ) );
		}
		if ( array( $departed_staying, $departed_last_day ) !== $listed ) {
			$fail( sprintf( 'the %s left out a publisher with no leave date or leaving today.', $directory ) );
		}
	};
	clean_user_cache( $departed_user );
	wp_set_current_user( $departed_user );
	// GET /participants?directory, which the phone and iPad Directory read.
	$departed_lists_current( 'publisher directory', \CLM\OverseerSuite\Domain\Participants::list( array( 'directory' => true ) ) );
	// GET /participants/directory, the support roster's picker in WordPress, lists
	// every active publisher with their leave date; each week then offers only
	// those still in the congregation on its meeting dates. A Coordinator with
	// every active group holds the support-roster right.
	if ( true !== Access::permission( Capabilities::MANAGE_SUPPORT_ROSTER ) ) {
		$fail( 'the departed-publisher Coordinator could not use the assignment directory.' );
	}
	$departed_leave_dates = array_column( \CLM\OverseerSuite\Rest\Oversight::participant_directory(), 'leaveDate', 'id' );
	$departed_listed      = array_values( array_intersect( $departed_people, array_keys( $departed_leave_dates ) ) );
	if (
		$departed_listed !== $departed_people
		|| null !== $departed_leave_dates[ $departed_staying ]
		|| $departed_today !== $departed_leave_dates[ $departed_last_day ]
		|| $departed_yesterday !== $departed_leave_dates[ $departed_gone ]
	) {
		$fail( 'the assignment directory did not list every active publisher with their leave date.' );
	}
	// GET /public-talk-programme, the programme's local speakers in WordPress and
	// on administrator phones.
	if ( true !== Access::permission( Capabilities::MANAGE_PUBLIC_TALKS ) ) {
		$fail( 'the departed-publisher Coordinator could not open the public talk programme.' );
	}
	$departed_lists_current( 'public talk programme', \CLM\OverseerSuite\Domain\Public_Talk_Outlines::bundle()['speakers'] );
} catch ( \Throwable $departed_error ) {
	$fail( 'the directories of current publishers failed against the real database: ' . $departed_error->getMessage() );
} finally {
	wp_set_current_user( $previous_user );
	foreach ( $departed_people as $departed_person ) {
		$wpdb->delete( $departed_people_table, array( 'id' => $departed_person ) );
	}
	if ( $departed_user > 0 ) {
		$wpdb->delete( $departed_scope_table, array( 'user_id' => $departed_user ), array( '%d' ) );
		Access::refresh_user_groups( $departed_user );
		wp_delete_user( $departed_user );
	}
	if ( $departed_group > 0 ) {
		$wpdb->delete( $departed_groups_table, array( 'id' => $departed_group ), array( '%d' ) );
	}
}

// The territory servant tools against the real database: a ticked publisher's
// phone (no WordPress account) reads the tools, gives a card out, marks one
// returned, approves a request for any card with a chosen card, and declines a
// request, through the same Mobile calls the routes make. This runs the new
// card-state, request and return queries on MySQL/MariaDB.
$tools_groups      = Installer::table( 'groups' );
$tools_people      = Installer::table( 'participants' );
$tools_territories = Installer::table( 'territories' );
$tools_assignments = Installer::table( 'territory_assignments' );
$tools_requests    = Installer::table( 'territory_requests' );
$tools_devices     = Installer::table( 'mobile_devices' );
$tools_audit       = Installer::table( 'audit_log' );
$tools_now         = gmdate( 'Y-m-d H:i:s' );
$tools_today       = current_datetime()->format( 'Y-m-d' );
$tools_servant     = 'clm-smoke-tools-servant';
$tools_device_id   = 'clm-smoke-tools-device';
$tools_free        = 'clm-smoke-tools-card-free';
$tools_out         = 'clm-smoke-tools-card-out';
$tools_chosen      = 'clm-smoke-tools-card-chosen';
$tools_card_ids    = array( $tools_free, $tools_out, $tools_chosen );
$tools_any         = 'clm-smoke-tools-request-any';
$tools_named       = 'clm-smoke-tools-request-named';
$tools_answered    = 'clm-smoke-tools-request-answered';
$tools_request_ids = array( $tools_any, $tools_named, $tools_answered );
$tools_note        = "Need a card for Saturday\nNorth side please";
$tools_group       = 0;
$tools_device      = new ReflectionProperty( Mobile::class, 'device' );
$tools_user        = get_current_user_id();
if ( 1 !== $wpdb->insert(
	$tools_groups,
	array(
		'public_id'     => 'clm-smoke-tools-group',
		'label'         => 'Smoke tools group',
		'display_order' => 997,
		'active'        => 1,
		'created_at'    => $tools_now,
		'updated_at'    => $tools_now,
	)
) ) {
	$fail( 'the territory servant tools group fixture could not be created.' );
}
$tools_group = (int) $wpdb->insert_id;
try {
	$tools_inserted = (int) $wpdb->insert(
		$tools_people,
		array(
			'id'                   => $tools_servant,
			'group_id'             => $tools_group,
			'first_name'           => 'Tom',
			'last_name'            => 'Servant',
			'gender'               => 'M',
			'is_territory_servant' => 1,
			'created_at'           => $tools_now,
			'updated_at'           => $tools_now,
		)
	);
	// Territory numbers run from 1 to 9999 (Territories::create()).
	$tools_number = 9701;
	foreach ( $tools_card_ids as $tools_card ) {
		$tools_inserted += (int) $wpdb->insert(
			$tools_territories,
			array(
				'id'                       => $tools_card,
				'group_id'                 => null,
				'allocation_type'          => 'service_group',
				'allocation_group_id'      => $tools_group,
				'allocation_purpose'       => 'field_service',
				'allocation_assigned_date' => $tools_today,
				'number'                   => $tools_number++,
				'locality'                 => 'Smoke ' . $tools_card,
				'territory_type'           => $tools_out === $tools_card ? 'business' : 'house_to_house',
				'status'                   => 'active',
				'created_at'               => $tools_now,
				'updated_at'               => $tools_now,
			)
		);
	}
	$tools_inserted += (int) $wpdb->insert(
		$tools_assignments,
		array(
			'id'                 => 'clm-smoke-tools-assignment-out',
			'territory_id'       => $tools_out,
			'group_id'           => $tools_group,
			'assignee_type'      => 'group',
			'allocation_purpose' => 'field_service',
			'overseer_name'      => 'Smoke tools group',
			'service_year'       => \CLM\OverseerSuite\Domain\Territories::service_year_for_date( $tools_today ),
			'date_assigned'      => $tools_today,
			'created_at'         => $tools_now,
			'updated_at'         => $tools_now,
		)
	);
	foreach (
		array(
			$tools_any      => array( null, 'open', $tools_note, null ),
			$tools_named    => array( $tools_free, 'open', null, null ),
			$tools_answered => array( $tools_out, 'declined', null, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ),
		) as $tools_request => [ $tools_card, $tools_status, $tools_request_note, $tools_resolved ]
	) {
		$tools_inserted += (int) $wpdb->insert(
			$tools_requests,
			array(
				'id'           => $tools_request,
				'territory_id' => $tools_card,
				'group_id'     => $tools_group,
				'note'         => $tools_request_note,
				'status'       => $tools_status,
				'created_at'   => $tools_now,
				'updated_at'   => $tools_now,
				'resolved_at'  => $tools_resolved,
			)
		);
	}
	$tools_inserted += (int) $wpdb->insert(
		$tools_devices,
		array(
			'id'                     => $tools_device_id,
			'participant_id'         => $tools_servant,
			'wp_user_id'             => null,
			'issuer_session_hash'    => hash( 'sha256', 'clm-smoke-tools-session' ),
			'mode'                   => 'participant',
			'scopes'                 => 'schedule:read assignments:self',
			'public_key_der'         => 'smoke-public-key-tools',
			'public_key_fingerprint' => hash( 'sha256', 'smoke-public-key-tools' ),
			'access_token_hash'      => hash( 'sha256', 'smoke-access-token-tools' ),
			'access_expires_at'      => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			'refresh_token_hash'     => hash( 'sha256', 'smoke-refresh-token-tools' ),
			'refresh_expires_at'     => Mobile::LOGIN_NEVER_EXPIRES,
			'device_name'            => 'CLM territory servant smoke fixture',
			'platform'               => 'android',
			'app_version'            => '0.32.0-smoke',
			'created_by'             => max( 1, (int) $original_current_user ),
			'created_at'             => $tools_now,
			'updated_at'             => $tools_now,
		)
	);
	if ( 9 !== $tools_inserted ) {
		$fail( 'the territory servant tools fixtures could not be created.' );
	}
	// The phone has no WordPress account.
	wp_set_current_user( 0 );
	$tools_device->setValue(
		null,
		array(
			'id'             => $tools_device_id,
			'mode'           => 'participant',
			'scopes'         => 'schedule:read assignments:self',
			'participant_id' => $tools_servant,
			'wp_user_id'     => null,
		)
	);
	$tools_state_of = static function () use ( $tools_card_ids, $tools_request_ids, $fail ): array {
		$state = Mobile::territory_servant_state();
		if ( true !== $state['isTerritoryServant'] || ! isset( $state['portfolio'], $state['cardStates'], $state['requests'] ) ) {
			$fail( 'a ticked publisher\'s phone did not get the territory servant tools.' );
		}
		if ( array_column( $state['portfolio']['cards'], 'territoryId' ) !== array_column( $state['cardStates'], 'territoryId' ) ) {
			$fail( 'the territory servant card states are not in the portfolio\'s order.' );
		}
		if ( ! is_string( $state['timeZone'] ) || wp_timezone_string() !== $state['timeZone'] || '' === $state['timeZone'] ) {
			$fail( 'the territory servant tools did not give the site\'s time zone.' );
		}
		if ( count( $state['requests'] ) > 500 ) {
			$fail( 'the territory servant tools sent more than 500 requests.' );
		}
		$cards    = array_intersect_key( array_column( $state['cardStates'], null, 'territoryId' ), array_flip( $tools_card_ids ) );
		$requests = array_intersect_key( array_column( $state['requests'], null, 'id' ), array_flip( $tools_request_ids ) );
		if ( count( $tools_card_ids ) !== count( $cards ) || count( $tools_request_ids ) !== count( $requests ) ) {
			$fail( 'the territory servant tools did not list every smoke card and request.' );
		}
		return array(
			'cards'    => $cards,
			'requests' => $requests,
		);
	};
	$tools_state    = $tools_state_of();
	if (
		true !== $tools_state['cards'][ $tools_free ]['issuable']
		|| $tools_state['cards'][ $tools_free ]['groupId'] !== $tools_group
		|| null !== $tools_state['cards'][ $tools_free ]['holder']
		|| 'group' !== ( $tools_state['cards'][ $tools_out ]['holder']['type'] ?? null )
		|| ( $tools_state['cards'][ $tools_out ]['holder']['since'] ?? null ) !== $tools_today
		|| false !== $tools_state['cards'][ $tools_out ]['issuable']
	) {
		$fail( 'the territory servant card states did not match the cards.' );
	}
	$tools_types = array_column( Mobile::territory_servant_state()['portfolio']['cards'], 'territoryType', 'territoryId' );
	if ( 'business' !== ( $tools_types[ $tools_out ] ?? null ) || 'house_to_house' !== ( $tools_types[ $tools_free ] ?? null ) ) {
		$fail( 'the territory servant cards did not say their type.' );
	}
	if (
		$tools_state['requests'][ $tools_any ]['note'] !== $tools_note
		|| 'open' !== $tools_state['requests'][ $tools_named ]['status']
		|| 'declined' !== $tools_state['requests'][ $tools_answered ]['status']
	) {
		$fail( 'the territory servant requests did not read back, multi-line note included.' );
	}

	$tools_issued = Mobile::territory_servant_issue( $tools_free, array( 'assigneeType' => 'group' ) )['assignment'];
	if ( $tools_free !== $tools_issued['territoryId'] || $tools_group !== $tools_issued['groupId'] || $tools_today !== $tools_issued['dateAssigned'] || null !== $tools_issued['dateCompleted'] ) {
		$fail( 'a territory servant could not give a card out.' );
	}
	$tools_returned = Mobile::territory_servant_return( $tools_out, array( 'dateCompleted' => null ) )['assignment'];
	if ( 'clm-smoke-tools-assignment-out' !== $tools_returned['id'] || $tools_today !== $tools_returned['dateCompleted'] ) {
		$fail( 'a territory servant could not mark a card returned.' );
	}
	$tools_approved = Mobile::territory_servant_approve(
		$tools_any,
		array(
			'assigneeType' => 'group',
			'territoryId'  => $tools_chosen,
		)
	)['assignment'];
	if ( $tools_chosen !== $tools_approved['territoryId'] || $tools_group !== $tools_approved['groupId'] ) {
		$fail( 'a territory servant could not approve a request for any card with a chosen card.' );
	}
	$tools_declined = Mobile::territory_servant_decline( $tools_named )['request'];
	if ( 'declined' !== $tools_declined['status'] ) {
		$fail( 'a territory servant could not decline a request.' );
	}
	$tools_resolved_by = $wpdb->get_col( $wpdb->prepare( 'SELECT resolved_by FROM %i WHERE id IN (%s, %s) AND resolved_by IS NULL', $tools_requests, $tools_any, $tools_named ) );
	if ( 2 !== count( $tools_resolved_by ) ) {
		$fail( 'a request answered from a publisher\'s phone recorded a WordPress account.' );
	}

	$tools_state = $tools_state_of();
	if (
		'group' !== ( $tools_state['cards'][ $tools_free ]['holder']['type'] ?? null )
		|| 'group' !== ( $tools_state['cards'][ $tools_chosen ]['holder']['type'] ?? null )
		|| null !== $tools_state['cards'][ $tools_out ]['holder']
		|| true !== $tools_state['cards'][ $tools_out ]['issuable']
		|| 'approved' !== $tools_state['requests'][ $tools_any ]['status']
		|| 'declined' !== $tools_state['requests'][ $tools_named ]['status']
	) {
		$fail( 'the territory servant tools did not show the changes.' );
	}
	// Each change is audited with the phone, and has no WordPress actor.
	$tools_audited = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT action_name FROM %i WHERE actor_user_id IS NULL AND metadata LIKE %s ORDER BY id',
			$tools_audit,
			'%' . $wpdb->esc_like( '"deviceId":"' . $tools_device_id . '"' ) . '%'
		)
	);
	foreach ( array( 'mobile.territory_servant.state', 'territory.assignment.create', 'territory.assignment.return', 'territory.request.approve', 'territory.request.decline' ) as $tools_action ) {
		if ( ! in_array( $tools_action, $tools_audited, true ) ) {
			$fail( sprintf( 'the territory servant action %s was not audited with the phone.', $tools_action ) );
		}
	}

	// Unticked, the same phone is refused at once and changes nothing.
	$wpdb->update( $tools_people, array( 'is_territory_servant' => 0 ), array( 'id' => $tools_servant ) );
	if ( false !== Mobile::territory_servant_state()['isTerritoryServant'] ) {
		$fail( 'an unticked publisher\'s phone kept the territory servant tools.' );
	}
	try {
		Mobile::territory_servant_return( $tools_free, array( 'dateCompleted' => null ) );
		$fail( 'an unticked publisher\'s phone marked a card returned.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $tools_refused ) {
		if ( 'territory_servant_required' !== $tools_refused->error_code() ) {
			$fail( 'an unticked publisher\'s phone was refused for the wrong reason.' );
		}
	}
} catch ( \Throwable $tools_error ) {
	$fail( 'the territory servant tools failed against the real database: ' . $tools_error->getMessage() );
} finally {
	$tools_device->setValue( null, null );
	wp_set_current_user( $tools_user );
	$tools_card_list    = implode( ',', array_fill( 0, count( $tools_card_ids ), '%s' ) );
	$tools_request_list = implode( ',', array_fill( 0, count( $tools_request_ids ), '%s' ) );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Counted placeholder lists for the fixed smoke IDs.
	$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE territory_id IN ($tools_card_list)", $tools_assignments, ...$tools_card_ids ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($tools_request_list)", $tools_requests, ...$tools_request_ids ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($tools_card_list)", $tools_territories, ...$tools_card_ids ) );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $tools_devices, $tools_device_id ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $tools_people, $tools_servant ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $tools_groups, $tools_group ) );
}

// Publishers' own territory cards against the real database and the real REST
// server: every request below is signed as the apps sign it, carries the exact
// body the apps send, and is dispatched by WordPress, so the route patterns,
// the device check, the body parsing and the handler that writes the picture
// all run. A territory servant gives a card to a publisher; the publisher
// reads the list, the card and its map picture, asks for another card without
// a note (the empty object every app sends), is given one allocated to
// another group, and returns the first. Asked once more, the servant finds the
// request in the inbox, and declining it takes the unread notice away.
$own_cards_map     = Installer::table( 'territory_map_cards' );
$own_cards_nonces  = Installer::table( 'mobile_request_nonces' );
$own_cards_now     = gmdate( 'Y-m-d H:i:s' );
$own_cards_today   = current_datetime()->format( 'Y-m-d' );
$own_cards_holder  = 'clm-smoke-own-publisher';
$own_cards_servant = 'clm-smoke-own-servant';
$own_cards_first   = 'clm-smoke-own-card-first';
$own_cards_second  = 'clm-smoke-own-card-second';
$own_cards_people  = array( $own_cards_holder, $own_cards_servant );
$own_cards_ids     = array( $own_cards_first, $own_cards_second );
$own_cards_phones  = array();
$own_cards_groups  = array();
$own_cards_user    = get_current_user_id();
$own_cards_https   = $_SERVER['HTTPS'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
$own_cards_remote  = $_SERVER['REMOTE_ADDR'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
$own_cards_picture = null;
/** Connect a publisher's phone: a stored device with a real key, and the secrets only the phone holds. */
$own_cards_connect = static function ( string $device_id, string $participant_id ) use ( $wpdb, $tools_devices, $own_cards_now, $original_current_user, $fail ): array {
	$key     = openssl_pkey_new(
		array(
			'curve_name'       => 'prime256v1',
			'private_key_type' => OPENSSL_KEYTYPE_EC,
		)
	);
	$details = false === $key ? false : openssl_pkey_get_details( $key );
	$public  = is_array( $details ) ? (string) preg_replace( '/-----[^-]+-----|\s+/', '', (string) ( $details['key'] ?? '' ) ) : '';
	if ( false === $key || '' === $public ) {
		$fail( 'a publisher phone key could not be generated.' );
	}
	$token = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The apps' token encoding.
	if ( 1 !== $wpdb->insert(
		$tools_devices,
		array(
			'id'                     => $device_id,
			'participant_id'         => $participant_id,
			'wp_user_id'             => null,
			'issuer_session_hash'    => hash( 'sha256', 'clm-smoke-own-cards-session' ),
			'mode'                   => 'participant',
			'scopes'                 => 'schedule:read assignments:self',
			'public_key_der'         => $public,
			'public_key_fingerprint' => hash( 'sha256', $public ),
			'access_token_hash'      => Crypto::token_hash( $token, 'mobile.access' ),
			'access_expires_at'      => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			'refresh_token_hash'     => Crypto::token_hash( $token . '-refresh', 'mobile.refresh' ),
			'refresh_expires_at'     => Mobile::LOGIN_NEVER_EXPIRES,
			'device_name'            => 'CLM own territory cards smoke fixture',
			'platform'               => 'android',
			'app_version'            => '0.75.0-smoke',
			'created_by'             => max( 1, (int) $original_current_user ),
			'created_at'             => $own_cards_now,
			'updated_at'             => $own_cards_now,
		)
	) ) {
		$fail( 'a publisher phone fixture could not be created.' );
	}
	return array(
		'id'    => $device_id,
		'token' => $token,
		'key'   => $key,
	);
};
/**
 * Send one request through WordPress's REST server and the handlers that serve its answer.
 *
 * `$phone` null sends it unsigned. Returns the status, the decoded answer (or the error code) and any bytes written.
 */
$own_cards_send = static function ( ?array $phone, string $method, string $path, ?string $body = null ): array {
	static $sequence = 0;
	$route           = '/clm-mobile/v1' . $path;
	$request         = new WP_REST_Request( $method, $route );
	if ( null !== $body ) {
		$request->set_header( 'content-type', 'application/json' );
	}
	// WordPress gives every request it serves the bytes it received, the empty
	// string for a GET (WP_REST_Server::serve_request()). A request built by
	// hand has a null body until one is set, which no phone can send.
	$request->set_body( (string) $body );
	if ( null !== $phone ) {
		$timestamp = (string) time();
		$nonce     = 'clmsmokeowncards' . str_pad( (string) ++$sequence, 10, '0', STR_PAD_LEFT );
		$signature = '';
		openssl_sign( Mobile::canonical_request( $method, $route, array(), (string) $body, $timestamp, $nonce, $phone['token'] ), $signature, $phone['key'], OPENSSL_ALGO_SHA256 );
		$request->set_header( 'authorization', 'Bearer ' . $phone['token'] );
		$request->set_header( 'x-clm-device-id', $phone['id'] );
		$request->set_header( 'x-clm-timestamp', $timestamp );
		$request->set_header( 'x-clm-nonce', $nonce );
		$request->set_header( 'x-clm-signature', rtrim( strtr( base64_encode( $signature ), '+/', '-_' ), '=' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The apps' signature encoding.
	}
	// A phone's request carries no WordPress sign-in.
	wp_set_current_user( 0 );
	$server   = rest_get_server();
	$response = rest_ensure_response( $server->dispatch( $request ) );
	ob_start();
	try {
		$served = (bool) apply_filters( 'rest_pre_serve_request', false, $response, $request, $server );
	} finally {
		$bytes = (string) ob_get_clean();
	}
	$data = $response->get_data();
	return array(
		'status' => $response->get_status(),
		'data'   => is_array( $data ) ? $data : array(),
		'code'   => is_array( $data ) && $response->get_status() >= 400 ? (string) ( $data['code'] ?? '' ) : '',
		'served' => $served,
		'bytes'  => $bytes,
	);
};
try {
	$_SERVER['HTTPS']       = 'on';
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	if ( false === has_filter( 'rest_pre_serve_request', array( Mobile::class, 'remove_mobile_cors_headers' ) ) ) {
		$fail( 'the handler that writes map pictures and PDFs is not registered.' );
	}
	foreach ( array( 'first', 'second' ) as $own_cards_label ) {
		if ( 1 !== $wpdb->insert(
			$tools_groups,
			array(
				'public_id'     => 'clm-smoke-own-cards-group-' . $own_cards_label,
				'label'         => 'Smoke own cards group ' . $own_cards_label,
				'display_order' => 'first' === $own_cards_label ? 995 : 996,
				'active'        => 1,
				'created_at'    => $own_cards_now,
				'updated_at'    => $own_cards_now,
			)
		) ) {
			$fail( 'the own territory cards group fixtures could not be created.' );
		}
		$own_cards_groups[] = (int) $wpdb->insert_id;
	}
	$own_cards_inserted = 0;
	foreach ( $own_cards_people as $own_cards_person ) {
		$own_cards_inserted += (int) $wpdb->insert(
			$tools_people,
			array(
				'id'                   => $own_cards_person,
				'group_id'             => $own_cards_groups[0],
				'first_name'           => $own_cards_servant === $own_cards_person ? 'Tom' : 'Sam',
				'last_name'            => $own_cards_servant === $own_cards_person ? 'Servant' : 'Publisher',
				'gender'               => 'M',
				'is_territory_servant' => $own_cards_servant === $own_cards_person ? 1 : 0,
				'created_at'           => $own_cards_now,
				'updated_at'           => $own_cards_now,
			)
		);
	}
	// The first card belongs to the publisher's group, the second to the other group.
	foreach ( $own_cards_ids as $own_cards_index => $own_cards_card ) {
		$own_cards_inserted += (int) $wpdb->insert(
			$tools_territories,
			array(
				'id'                       => $own_cards_card,
				'group_id'                 => null,
				'allocation_type'          => 'service_group',
				'allocation_group_id'      => $own_cards_groups[ $own_cards_index ],
				'allocation_purpose'       => 'field_service',
				'allocation_assigned_date' => $own_cards_today,
				'number'                   => 9711 + $own_cards_index,
				'locality'                 => 'Smoke ' . $own_cards_card,
				'status'                   => 'active',
				'created_at'               => $own_cards_now,
				'updated_at'               => $own_cards_now,
			)
		);
	}
	if ( 4 !== $own_cards_inserted ) {
		$fail( 'the own territory cards fixtures could not be created.' );
	}
	// The first card's saved S-12 picture, stored as the map editor stores it. It
	// needs GD to draw; without GD the card has no picture and its route must say so.
	if ( function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagejpeg' ) ) {
		$own_cards_canvas = imagecreatetruecolor( 1600, 800 );
		if ( false === $own_cards_canvas ) {
			$fail( 'the own territory cards picture could not be drawn.' );
		}
		imagefill( $own_cards_canvas, 0, 0, (int) imagecolorallocate( $own_cards_canvas, 238, 238, 238 ) );
		ob_start();
		imagejpeg( $own_cards_canvas, null, 10 );
		$own_cards_picture  = (string) ob_get_clean();
		$own_cards_point    = static fn ( float $lat, float $lng ): array => array(
			'lat' => $lat,
			'lng' => $lng,
		);
		$own_cards_metadata = array(
			'version'          => 4,
			'view'             => array(
				'center'   => $own_cards_point( -29.8492, 10.8791 ),
				'zoom'     => 14,
				'rotation' => 35,
			),
			'boundarySections' => array( array( $own_cards_point( -29.85, 10.87 ), $own_cards_point( -29.84, 10.88 ), $own_cards_point( -29.86, 10.89 ) ) ),
			'highlights'       => array(
				array(
					'osmWayId' => null,
					'name'     => 'Smoke Street',
					'points'   => array( $own_cards_point( -29.85, 10.87 ), $own_cards_point( -29.84, 10.88 ) ),
				),
			),
			'roadStyle'        => array(
				'color'   => '#15803d',
				'opacity' => 0.35,
			),
			'attribution'      => '© OpenStreetMap contributors',
		);
		$own_cards_stored   = ( new ReflectionMethod( \CLM\OverseerSuite\Domain\Territory_Map_Cards::class, 'storage_values' ) )->invoke( null, $own_cards_first, null, $own_cards_picture, $own_cards_metadata, $own_cards_now, max( 1, (int) $original_current_user ) );
		if ( 1 !== $wpdb->insert(
			$own_cards_map,
			$own_cards_stored + array(
				'territory_id' => $own_cards_first,
				'created_by'   => max( 1, (int) $original_current_user ),
				'created_at'   => $own_cards_now,
			)
		) ) {
			$fail( 'the own territory cards picture could not be stored.' );
		}
	}
	$own_cards_phones['holder']  = $own_cards_connect( 'clm-smoke-own-phone', $own_cards_holder );
	$own_cards_phones['servant'] = $own_cards_connect( 'clm-smoke-own-servant-phone', $own_cards_servant );
	$own_cards_holder_phone      = $own_cards_phones['holder'];
	$own_cards_servant_phone     = $own_cards_phones['servant'];
	$own_cards_json              = static fn ( array $body ): string => (string) wp_json_encode( (object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

	// Give the first card to the publisher from the servant's phone (keys in the apps' order).
	$own_cards_given = $own_cards_send(
		$own_cards_servant_phone,
		'POST',
		'/territory-servant/cards/' . $own_cards_first . '/issue',
		$own_cards_json(
			array(
				'assigneeType'  => 'publisher',
				'dateAssigned'  => $own_cards_today,
				'participantId' => $own_cards_holder,
			)
		)
	);
	if ( 200 !== $own_cards_given['status'] || ( $own_cards_given['data']['assignment']['territoryId'] ?? null ) !== $own_cards_first || 'Sam Publisher' !== ( $own_cards_given['data']['assignment']['overseerName'] ?? null ) ) {
		$fail( 'a territory servant could not give a card to a publisher through the route: ' . $own_cards_given['status'] . ' ' . $own_cards_given['code'] );
	}
	// The publisher is not a territory servant, and nobody is nobody.
	$own_cards_refused = $own_cards_send( $own_cards_holder_phone, 'POST', '/territory-servant/cards/' . $own_cards_second . '/issue', $own_cards_json( array( 'assigneeType' => 'group' ) ) );
	if ( 403 !== $own_cards_refused['status'] || 'clm_territory_servant_required' !== $own_cards_refused['code'] ) {
		$fail( 'a publisher who is not a territory servant was not refused the servant tools.' );
	}
	$own_cards_unsigned = $own_cards_send( null, 'GET', '/my-territories' );
	if ( 401 !== $own_cards_unsigned['status'] ) {
		$fail( 'an unsigned request read a publisher\'s territory cards.' );
	}

	// The publisher's list, the card and its picture.
	$own_cards_list = $own_cards_send( $own_cards_holder_phone, 'GET', '/my-territories' );
	if (
		200 !== $own_cards_list['status']
		|| array_column( (array) ( $own_cards_list['data']['cards'] ?? array() ), 'territoryId' ) !== array( $own_cards_first )
		|| array() !== ( $own_cards_list['data']['requests'] ?? null )
		|| ( $own_cards_list['data']['cards'][0]['dateAssigned'] ?? null ) !== $own_cards_today
		|| ( null !== $own_cards_picture ) !== ( $own_cards_list['data']['cards'][0]['hasPreview'] ?? null )
	) {
		$fail( 'a publisher could not read their own territory cards through the route: ' . $own_cards_list['status'] . ' ' . $own_cards_list['code'] );
	}
	$own_cards_card = $own_cards_send( $own_cards_holder_phone, 'GET', '/my-territories/' . $own_cards_first );
	if ( 200 !== $own_cards_card['status'] || ( $own_cards_card['data']['territoryId'] ?? null ) !== $own_cards_first || ! array_key_exists( 'mapCard', $own_cards_card['data'] ) ) {
		$fail( 'a publisher could not open their own territory card through the route: ' . $own_cards_card['status'] . ' ' . $own_cards_card['code'] );
	}
	$own_cards_preview = $own_cards_send( $own_cards_holder_phone, 'GET', '/my-territories/' . $own_cards_first . '/preview' );
	if ( null !== $own_cards_picture ) {
		if (
			200 !== $own_cards_preview['status']
			|| true !== $own_cards_preview['served']
			|| ! hash_equals( hash( 'sha256', $own_cards_picture ), hash( 'sha256', $own_cards_preview['bytes'] ) )
			|| hash( 'sha256', $own_cards_picture ) !== ( $own_cards_card['data']['mapCard']['revision'] ?? null )
		) {
			$fail( 'a publisher\'s map picture was not served byte for byte through the route: ' . $own_cards_preview['status'] . ' ' . $own_cards_preview['code'] );
		}
	} elseif ( 404 !== $own_cards_preview['status'] || '' !== $own_cards_preview['bytes'] || null !== $own_cards_card['data']['mapCard'] ) {
		$fail( 'a card without a saved picture did not answer 404 on the picture route.' );
	}
	// The servant has no card of their own, so cannot read this one.
	$own_cards_other = $own_cards_send( $own_cards_servant_phone, 'GET', '/my-territories/' . $own_cards_first . '/preview' );
	if ( 404 !== $own_cards_other['status'] || '' !== $own_cards_other['bytes'] ) {
		$fail( 'somebody else read a publisher\'s map picture.' );
	}

	// Ask for another card without a note: the body is the empty object.
	$own_cards_asked = $own_cards_send( $own_cards_holder_phone, 'POST', '/my-territories/requests', '{}' );
	if ( 201 !== $own_cards_asked['status'] || 'open' !== ( $own_cards_asked['data']['request']['status'] ?? null ) || isset( $own_cards_asked['data']['request']['note'] ) || ( $own_cards_asked['data']['request']['participantId'] ?? null ) !== $own_cards_holder ) {
		$fail( 'a territory request without a note was refused: ' . $own_cards_asked['status'] . ' ' . $own_cards_asked['code'] );
	}
	$own_cards_request = (string) $own_cards_asked['data']['request']['id'];
	$own_cards_again   = $own_cards_send( $own_cards_holder_phone, 'POST', '/my-territories/requests', '{}' );
	if ( 409 !== $own_cards_again['status'] || 'clm_request_exists' !== $own_cards_again['code'] ) {
		$fail( 'a publisher could make a second open territory request.' );
	}

	// The servant approves it with the free card, which another group is responsible for.
	$own_cards_approved = $own_cards_send(
		$own_cards_servant_phone,
		'POST',
		'/territory-servant/requests/' . $own_cards_request . '/approve',
		$own_cards_json(
			array(
				'assigneeType'  => 'publisher',
				'dateAssigned'  => $own_cards_today,
				'participantId' => $own_cards_holder,
				'territoryId'   => $own_cards_second,
			)
		)
	);
	if ( 200 !== $own_cards_approved['status'] || ( $own_cards_approved['data']['assignment']['territoryId'] ?? null ) !== $own_cards_second || ( $own_cards_approved['data']['assignment']['groupId'] ?? null ) !== $own_cards_groups[1] ) {
		$fail( 'a publisher\'s own request could not be approved with a free card of another group: ' . $own_cards_approved['status'] . ' ' . $own_cards_approved['code'] );
	}
	if ( 'approved' !== $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %s', $tools_requests, $own_cards_request ) ) ) {
		$fail( 'an approved territory request was not stored as approved.' );
	}

	// Return the first card; the second stays.
	$own_cards_returned = $own_cards_send( $own_cards_holder_phone, 'POST', '/my-territories/' . $own_cards_first . '/return', $own_cards_json( array( 'dateCompleted' => $own_cards_today ) ) );
	if ( 200 !== $own_cards_returned['status'] || ( $own_cards_returned['data']['assignment']['dateCompleted'] ?? null ) !== $own_cards_today ) {
		$fail( 'a publisher could not return their own territory card through the route: ' . $own_cards_returned['status'] . ' ' . $own_cards_returned['code'] );
	}
	$own_cards_list = $own_cards_send( $own_cards_holder_phone, 'GET', '/my-territories' );
	if ( 200 !== $own_cards_list['status'] || array( $own_cards_second ) !== array_column( (array) ( $own_cards_list['data']['cards'] ?? array() ), 'territoryId' ) ) {
		$fail( 'a returned territory card was still listed, or the approved one was not.' );
	}
	$own_cards_gone = $own_cards_send( $own_cards_holder_phone, 'GET', '/my-territories/' . $own_cards_first . '/preview' );
	if ( 404 !== $own_cards_gone['status'] || '' !== $own_cards_gone['bytes'] ) {
		$fail( 'a returned territory card\'s picture could still be read.' );
	}

	// Who answers requests is told (plugin 0.1.297): the publisher asks again, the servant's
	// Inbox holds the notice, and it is gone, unread, once the request is declined.
	$own_cards_asked = $own_cards_send( $own_cards_holder_phone, 'POST', '/my-territories/requests', '{"note":"Smoke note"}' );
	if ( 201 !== $own_cards_asked['status'] ) {
		$fail( 'a publisher could not ask for another territory card: ' . $own_cards_asked['status'] . ' ' . $own_cards_asked['code'] );
	}
	$own_cards_inbox  = $own_cards_send( $own_cards_servant_phone, 'GET', '/inbox' );
	$own_cards_notice = array_values( array_filter( (array) ( $own_cards_inbox['data']['items'] ?? array() ), static fn ( array $item ): bool => 'territory_request' === $item['kind'] ) );
	if (
		200 !== $own_cards_inbox['status']
		|| 1 !== count( $own_cards_notice )
		|| 'Sam Publisher asked for a territory card.' !== $own_cards_notice[0]['body']
		|| null !== $own_cards_notice[0]['readAt']
		|| str_contains( (string) wp_json_encode( $own_cards_inbox['data'] ), 'Smoke note' )
	) {
		$fail( 'a territory servant was not told about a territory request in the inbox: ' . $own_cards_inbox['status'] . ' ' . $own_cards_inbox['code'] . ' ' . count( $own_cards_notice ) . ' ' . (string) $wpdb->last_error );
	}
	$own_cards_mine = $own_cards_send( $own_cards_holder_phone, 'GET', '/inbox' );
	if ( 200 !== $own_cards_mine['status'] || in_array( 'territory_request', array_column( (array) $own_cards_mine['data']['items'], 'kind' ), true ) ) {
		$fail( 'the publisher who asked for a territory card was told about their own request.' );
	}
	$own_cards_declined = $own_cards_send( $own_cards_servant_phone, 'POST', '/territory-servant/requests/' . (string) $own_cards_asked['data']['request']['id'] . '/decline', '' );
	if ( 200 !== $own_cards_declined['status'] || 'declined' !== ( $own_cards_declined['data']['request']['status'] ?? null ) ) {
		$fail( 'a territory servant could not decline a publisher\'s request: ' . $own_cards_declined['status'] . ' ' . $own_cards_declined['code'] );
	}
	$own_cards_inbox = $own_cards_send( $own_cards_servant_phone, 'GET', '/inbox' );
	if ( 200 !== $own_cards_inbox['status'] || in_array( 'territory_request', array_column( (array) $own_cards_inbox['data']['items'], 'kind' ), true ) ) {
		$fail( 'an unread notice stayed in the inbox after its territory request was declined.' );
	}
	if ( 0 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE subject_participant_id = %s AND kind = %s', Installer::table( 'notifications' ), $own_cards_holder, 'territory_request' ) ) ) {
		$fail( 'an unread notice about a declined territory request was left in the database.' );
	}
} catch ( \Throwable $own_cards_error ) {
	$fail( 'publishers\' own territory cards failed through the REST routes on the real database: ' . $own_cards_error->getMessage() );
} finally {
	wp_set_current_user( $own_cards_user );
	if ( null === $own_cards_https ) {
		unset( $_SERVER['HTTPS'] );
	} else {
		$_SERVER['HTTPS'] = $own_cards_https;
	}
	if ( null === $own_cards_remote ) {
		unset( $_SERVER['REMOTE_ADDR'] );
	} else {
		$_SERVER['REMOTE_ADDR'] = $own_cards_remote;
	}
	foreach ( $own_cards_ids as $own_cards_card ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE territory_id = %s', $tools_assignments, $own_cards_card ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE territory_id = %s', $own_cards_map, $own_cards_card ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $tools_territories, $own_cards_card ) );
	}
	foreach ( array( 'clm-smoke-own-phone', 'clm-smoke-own-servant-phone' ) as $own_cards_device ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE device_id = %s', $own_cards_nonces, $own_cards_device ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $tools_devices, $own_cards_device ) );
	}
	foreach ( $own_cards_people as $own_cards_person ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE participant_id = %s', $tools_requests, $own_cards_person ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE recipient_participant_id = %s OR subject_participant_id = %s', Installer::table( 'notifications' ), $own_cards_person, $own_cards_person ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $tools_people, $own_cards_person ) );
	}
	foreach ( $own_cards_groups as $own_cards_group ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $tools_groups, $own_cards_group ) );
	}
}

// A phone keeps its login when the database has trouble while WordPress checks
// it. One query after the other fails in a request and in a renewal, for a
// publisher's phone and a Coordinator's, first that query alone and then
// everything from it on, as when the database goes away. No answer may be the
// 401 that makes the apps erase their login, and the next request must work,
// also with what the failed one left in WordPress's cache of the account.
$trouble_phones  = array( 'clm-smoke-trouble-phone', 'clm-smoke-trouble-admin-phone' );
$trouble_person  = 'clm-smoke-trouble-publisher';
$trouble_scopes  = Installer::table( 'overseer_groups' );
$trouble_now     = gmdate( 'Y-m-d H:i:s' );
$trouble_before  = get_current_user_id();
$trouble_https   = $_SERVER['HTTPS'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
$trouble_remote  = $_SERVER['REMOTE_ADDR'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
$trouble_group   = 0;
$trouble_user_id = 0;
/** Which query of the running request fails: a counter and its target, 0 for none. */
$trouble_state  = new ArrayObject(
	array(
		'query'   => 0,
		'fail_at' => 0,
		'stays'   => false,
	)
);
$trouble_filter = static function ( $query ) use ( $trouble_state ) {
	if ( 0 === $trouble_state['fail_at'] ) {
		return $query;
	}
	++$trouble_state['query'];
	return $trouble_state['query'] === $trouble_state['fail_at'] || ( $trouble_state['stays'] && $trouble_state['query'] > $trouble_state['fail_at'] )
		? 'This query fails on purpose: ' . $query
		: $query;
};
$trouble_quiet  = $wpdb->suppress_errors( true );
add_filter( 'query', $trouble_filter );
try {
	$_SERVER['HTTPS']       = 'on';
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	$wpdb->insert(
		$tools_groups,
		array(
			'public_id'     => 'clm-smoke-trouble-group',
			'label'         => 'Smoke trouble group',
			'display_order' => 998,
			'active'        => 1,
			'created_at'    => $trouble_now,
			'updated_at'    => $trouble_now,
		)
	);
	$trouble_group = (int) $wpdb->insert_id;
	$wpdb->insert(
		$tools_people,
		array(
			'id'         => $trouble_person,
			'group_id'   => $trouble_group,
			'first_name' => 'Sam',
			'last_name'  => 'Publisher',
			'gender'     => 'M',
			'created_at' => $trouble_now,
			'updated_at' => $trouble_now,
		)
	);
	$trouble_new     = wp_insert_user(
		array(
			'user_login' => 'clm-smoke-trouble-coordinator',
			'user_pass'  => wp_generate_password( 32, true, true ),
			'user_email' => 'clm-smoke-trouble-coordinator@example.invalid',
			'role'       => Capabilities::ROLE_COORDINATOR,
		)
	);
	$trouble_user_id = is_int( $trouble_new ) ? $trouble_new : 0;
	if ( $trouble_group <= 0 || $trouble_user_id <= 0 || ! Access::persist_exact_user_access_state( $trouble_user_id, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
		$fail( 'the Coordinator of the login check could not be prepared.' );
	}
	$wpdb->query(
		$wpdb->prepare(
			'INSERT INTO %i (user_id, group_id, assigned_at, created_at) SELECT %d, id, %s, %s FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL',
			$trouble_scopes,
			$trouble_user_id,
			$trouble_now,
			$trouble_now,
			$tools_groups
		)
	);

	$trouble_answers = array();
	foreach ( $trouble_phones as $trouble_index => $trouble_device ) {
		$trouble_phone = $own_cards_connect( $trouble_device, $trouble_person );
		if ( 1 === $trouble_index ) {
			$wpdb->update(
				$tools_devices,
				array(
					'mode'           => 'admin',
					'participant_id' => null,
					'wp_user_id'     => $trouble_user_id,
					'scopes'         => 'schedule:read',
				),
				array( 'id' => $trouble_device )
			);
		}
		$trouble_refresh = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The apps' token encoding.
		foreach ( array( false, true ) as $trouble_renews ) {
			$trouble_sender = array_merge( $trouble_phone, $trouble_renews ? array( 'token' => $trouble_refresh ) : array() );
			foreach ( array( false, true ) as $trouble_stays ) {
				for ( $trouble_step = 1; $trouble_step <= 400; ++$trouble_step ) {
					// A fresh start: the login as it was, no used-up limits, nothing remembered.
					$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'clm_overseer_abuse_' ) . '%' ) );
					$wpdb->delete( Installer::table( 'mobile_refresh_tokens' ), array( 'device_id' => $trouble_device ) );
					$wpdb->update(
						$tools_devices,
						array(
							'access_token_hash'           => Crypto::token_hash( $trouble_phone['token'], 'mobile.access' ),
							'access_expires_at'           => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
							'refresh_token_hash'          => Crypto::token_hash( $trouble_refresh, 'mobile.refresh' ),
							'previous_refresh_token_hash' => null,
							'refresh_recovery_until'      => null,
							'revoked_at'                  => null,
						),
						array( 'id' => $trouble_device )
					);
					wp_set_current_user( 0 );
					Access::forget_cached_account( $trouble_user_id );

					$trouble_where = sprintf( '%s, %s, query %d%s', $trouble_device, $trouble_renews ? 'renewal' : 'request', $trouble_step, $trouble_stays ? ' and later' : '' );
					$trouble_state->exchangeArray(
						array(
							'query'   => 0,
							'fail_at' => $trouble_step,
							'stays'   => $trouble_stays,
						)
					);
					$trouble_answer = $own_cards_send( $trouble_sender, $trouble_renews ? 'POST' : 'GET', $trouble_renews ? '/token/refresh' : '/me' );

					$trouble_state['fail_at'] = 0;

					$trouble_count = (int) $trouble_state['query'];
					if ( $trouble_stays ) {
						// A lost connection takes its open transaction with it; this one is still there.
						$wpdb->query( 'ROLLBACK' );
					}
					$trouble_stored = $wpdb->get_row( $wpdb->prepare( 'SELECT revoked_at FROM %i WHERE id = %s', $tools_devices, $trouble_device ), ARRAY_A );
					if ( 401 === $trouble_answer['status'] || 403 === $trouble_answer['status'] || ! is_array( $trouble_stored ) || null !== $trouble_stored['revoked_at'] ) {
						$fail( 'database trouble ended a good login: ' . $trouble_where . ': ' . $trouble_answer['status'] . ' ' . $trouble_answer['code'] );
					}
					$trouble_key                     = $trouble_answer['status'] . ' ' . $trouble_answer['code'];
					$trouble_answers[ $trouble_key ] = ( $trouble_answers[ $trouble_key ] ?? 0 ) + 1;
					if ( $trouble_count < $trouble_step ) {
						break;
					}
					// The next request, by a phone whose login did not change, without forgetting anything.
					if ( ! $trouble_renews || 200 !== $trouble_answer['status'] ) {
						$trouble_next = $own_cards_send( $trouble_sender, $trouble_renews ? 'POST' : 'GET', $trouble_renews ? '/token/refresh' : '/me' );
						if ( 200 !== $trouble_next['status'] ) {
							$fail( 'a login did not work again after database trouble: ' . $trouble_where . ': ' . $trouble_next['status'] . ' ' . $trouble_next['code'] );
						}
					}
				}
				if ( $trouble_step < 8 || $trouble_step > 400 || 200 !== $trouble_answer['status'] ) {
					$fail( 'the check of a login during database trouble did not go through its queries: ' . $trouble_where . ': ' . $trouble_answer['status'] . ' ' . $trouble_answer['code'] );
				}
			}
		}
	}
	if ( ! isset( $trouble_answers['503 clm_mobile_auth_unavailable'], $trouble_answers['503 clm_mobile_refresh_not_rotated'] ) ) {
		$fail( 'database trouble during a login check was not answered as such: ' . implode( ', ', array_keys( $trouble_answers ) ) );
	}

	// With the database well, an account that lost its role is still refused,
	// by a login that works until then. The last renewal replaced its token.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'clm_overseer_abuse_' ) . '%' ) );
	$wpdb->update(
		$tools_devices,
		array(
			'access_token_hash' => Crypto::token_hash( $trouble_phone['token'], 'mobile.access' ),
			'access_expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
		),
		array( 'id' => $trouble_device )
	);
	$trouble_allowed = $own_cards_send( $trouble_phone, 'GET', '/me' );
	if ( 200 !== $trouble_allowed['status'] ) {
		$fail( 'the phone of an account with its role was refused: ' . $trouble_allowed['status'] . ' ' . $trouble_allowed['code'] );
	}
	$trouble_user = get_user_by( 'id', $trouble_user_id );
	if ( ! $trouble_user instanceof WP_User ) {
		$fail( 'the Coordinator of the login check could not be read.' );
	}
	$trouble_user->set_role( '' );
	$trouble_user->remove_all_caps();
	$trouble_refused = $own_cards_send( $trouble_phone, 'GET', '/me' );
	if ( 401 !== $trouble_refused['status'] || 'clm_mobile_auth_failed' !== $trouble_refused['code'] ) {
		$fail( 'the phone of an account without a role was not refused: ' . $trouble_refused['status'] . ' ' . $trouble_refused['code'] );
	}
} catch ( \Throwable $trouble_error ) {
	$trouble_state['fail_at'] = 0;
	$fail( 'the check of a login during database trouble failed: ' . $trouble_error->getMessage() );
} finally {
	$trouble_state['fail_at'] = 0;
	remove_filter( 'query', $trouble_filter );
	$wpdb->suppress_errors( $trouble_quiet );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'clm_overseer_abuse_' ) . '%' ) );
	wp_set_current_user( $trouble_before );
	if ( null === $trouble_https ) {
		unset( $_SERVER['HTTPS'] );
	} else {
		$_SERVER['HTTPS'] = $trouble_https;
	}
	if ( null === $trouble_remote ) {
		unset( $_SERVER['REMOTE_ADDR'] );
	} else {
		$_SERVER['REMOTE_ADDR'] = $trouble_remote;
	}
	foreach ( $trouble_phones as $trouble_device ) {
		$wpdb->delete( Installer::table( 'mobile_request_nonces' ), array( 'device_id' => $trouble_device ) );
		$wpdb->delete( Installer::table( 'mobile_refresh_tokens' ), array( 'device_id' => $trouble_device ) );
		$wpdb->delete( $tools_devices, array( 'id' => $trouble_device ) );
	}
	$wpdb->delete( $trouble_scopes, array( 'user_id' => $trouble_user_id ), array( '%d' ) );
	$wpdb->delete( $tools_people, array( 'id' => $trouble_person ) );
	$wpdb->delete( $tools_groups, array( 'id' => $trouble_group ), array( '%d' ) );
	if ( $trouble_user_id > 0 ) {
		wp_delete_user( $trouble_user_id );
	}
}

// Adding a public talk from a phone against the real database: a local
// speaker chosen from the eligible brothers, a visiting one entered by hand,
// and the refusals. Public_Talks::create() requires a local talk's speaker.
// The speaker is on that Sunday's support roster: he is offered, marked, and
// may still be chosen. The chairman and reader are chosen at the same time.
$add_talk_groups_table  = Installer::table( 'groups' );
$add_talk_people_table  = Installer::table( 'participants' );
$add_talk_scope_table   = Installer::table( 'overseer_groups' );
$add_talk_table         = Installer::table( 'public_talks' );
$add_talk_now           = gmdate( 'Y-m-d H:i:s' );
$add_talk_elder         = 'clm-smoke-talk-elder';
$add_talk_chair         = 'clm-smoke-talk-chair';
$add_talk_reader        = 'clm-smoke-talk-reader';
$add_talk_week          = 'clm-smoke-talk-week';
$add_talk_weeks_table   = Installer::table( 'meeting_weeks' );
$add_talk_support_table = Installer::table( 'support_assignments' );
$add_talk_group         = 0;
$add_talk_user          = 0;
$add_talk_ids           = array();
$add_talk_events_table  = Installer::table( 'congregation_events' );
$add_talk_event         = 'clm-smoke-talk-assembly';
$add_talk_visit         = 'clm-smoke-talk-visit';
$add_talk_conductors    = Installer::table( 'watchtower_conductors' );
$wpdb->insert(
	$add_talk_groups_table,
	array(
		'public_id'     => 'clm-smoke-talk-group',
		'label'         => 'Smoke talk group',
		'display_order' => 998,
		'active'        => 1,
		'created_at'    => $add_talk_now,
		'updated_at'    => $add_talk_now,
	)
);
$add_talk_group = (int) $wpdb->insert_id;
$add_talk_user  = wp_insert_user(
	array(
		'user_login' => 'clm-smoke-talk-coordinator',
		'user_pass'  => wp_generate_password( 32, true, true ),
		'user_email' => 'clm-smoke-talk-coordinator@example.invalid',
		'role'       => Capabilities::ROLE_COORDINATOR,
	)
);
if ( $add_talk_group <= 0 || ! is_int( $add_talk_user ) ) {
	$fail( 'the public-talk fixtures could not be created.' );
}
$previous_user = get_current_user_id();
try {
	if ( ! Access::persist_exact_user_access_state( $add_talk_user, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
		$fail( 'the public-talk Coordinator could not be prepared.' );
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $add_talk_groups_table ) ) as $scope_group ) {
		$wpdb->insert(
			$add_talk_scope_table,
			array(
				'user_id'     => $add_talk_user,
				'group_id'    => (int) $scope_group,
				'assigned_at' => $add_talk_now,
				'created_at'  => $add_talk_now,
			)
		);
	}
	foreach (
		array(
			$add_talk_elder  => array( 'Ezra', 'Elder', array( 'is_elder' => 1 ) ),
			$add_talk_chair  => array(
				'Carl',
				'Chair',
				array(
					'is_elder'                    => 1,
					'is_approved_sunday_chairman' => 1,
				),
			),
			$add_talk_reader => array( 'Rob', 'Reader', array( 'is_approved_watchtower_reader' => 1 ) ),
		) as $add_talk_person => [ $add_talk_first, $add_talk_last, $add_talk_flags ]
	) {
		$wpdb->insert(
			$add_talk_people_table,
			array(
				'id'         => $add_talk_person,
				'group_id'   => $add_talk_group,
				'first_name' => $add_talk_first,
				'last_name'  => $add_talk_last,
				'gender'     => 'M',
				'active'     => 1,
				'created_at' => $add_talk_now,
				'updated_at' => $add_talk_now,
			) + $add_talk_flags
		);
	}
	clean_user_cache( $add_talk_user );
	wp_set_current_user( $add_talk_user );
	$weekend_day      = (string) \CLM\OverseerSuite\Domain\Congregation_Profile::values()['weekendMeetingDay'];
	$add_talk_sunday  = current_datetime()->modify( 'next ' . $weekend_day )->modify( '+4 weeks' )->format( 'Y-m-d' );
	$add_talk_sunday2 = current_datetime()->modify( 'next ' . $weekend_day )->modify( '+5 weeks' )->format( 'Y-m-d' );
	// The speaker runs sound that Sunday: a meeting week labelled "OCTOBER 26-NOVEMBER 1" style.
	$add_talk_monday = new DateTimeImmutable( $add_talk_sunday . ' monday this week' );
	$add_talk_end    = $add_talk_monday->modify( '+6 days' );
	$add_talk_label  = strtoupper( $add_talk_monday->format( 'F j' ) ) . '-'
		. ( $add_talk_monday->format( 'n' ) === $add_talk_end->format( 'n' ) ? $add_talk_end->format( 'j' ) : strtoupper( $add_talk_end->format( 'F j' ) ) );
	if ( 1 !== $wpdb->insert(
		$add_talk_weeks_table,
		array(
			'id'            => $add_talk_week,
			'week_date'     => $add_talk_label,
			'bible_reading' => '',
			'month'         => (int) $add_talk_monday->format( 'n' ),
			'year'          => (int) $add_talk_monday->format( 'Y' ),
			'created_at'    => $add_talk_now,
			'updated_at'    => $add_talk_now,
		)
	) || 1 !== $wpdb->insert(
		$add_talk_support_table,
		array(
			'id'              => 'clm-smoke-talk-sound',
			'meeting_week_id' => $add_talk_week,
			'role'            => 'clmSmokeSound',
			'participant_id'  => $add_talk_elder,
			'group_id'        => $add_talk_group,
			'created_at'      => $add_talk_now,
			'updated_at'      => $add_talk_now,
		)
	) ) {
		$fail( 'the public-talk support-roster fixture could not be created.' );
	}
	$add_talk_people = Mobile::public_talk_people_for_date( $add_talk_sunday );
	$add_talk_offer  = array_column( $add_talk_people['candidates'], 'onSupportRoster', 'id' );
	if ( true !== ( $add_talk_offer[ $add_talk_elder ] ?? null ) ) {
		$fail( 'an elder on the support roster was not offered, marked, as a local speaker for a new talk.' );
	}
	if ( ! in_array( $add_talk_chair, array_column( $add_talk_people['chairmen'], 'id' ), true )
		|| ! in_array( $add_talk_reader, array_column( $add_talk_people['readers'], 'id' ), true ) ) {
		$fail( 'the approved chairman and reader were not offered for a new talk.' );
	}
	$add_talk_input = array(
		'date'                 => $add_talk_sunday,
		'talkNumber'           => null,
		'title'                => '',
		'songNumber'           => null,
		'speakerParticipantId' => $add_talk_elder,
		'speaker'              => null,
		'hasMedia'             => false,
		'speakerStays'         => false,
	);
	$local_talk     = Mobile::create_public_talk(
		$add_talk_input + array(
			'chairmanParticipantId'         => $add_talk_chair,
			'watchtowerReaderParticipantId' => $add_talk_reader,
		)
	);
	$add_talk_ids[] = (string) $local_talk['id'];
	if ( true !== $local_talk['isLocal'] || $add_talk_elder !== $local_talk['speakerParticipantId'] || $add_talk_sunday !== $local_talk['date'] ) {
		$fail( 'a local talk added from a phone did not keep its date and speaker.' );
	}
	if ( $add_talk_chair !== $local_talk['chairmanParticipantId'] || $add_talk_reader !== $local_talk['watchtowerReaderParticipantId'] ) {
		$fail( 'a talk added from a phone did not keep its chairman and reader.' );
	}
	$visiting_talk  = Mobile::create_public_talk(
		array_merge(
			$add_talk_input,
			array(
				'date'                 => $add_talk_sunday2,
				'talkNumber'           => 23,
				'speakerParticipantId' => null,
				'speaker'              => array(
					'name'         => 'Vic Visitor',
					'congregation' => 'Hollybank',
				),
			)
		)
	);
	$add_talk_ids[] = (string) $visiting_talk['id'];
	if ( false !== $visiting_talk['isLocal'] || 'Vic Visitor' !== $visiting_talk['speakerName'] || 23 !== $visiting_talk['talkNumber'] ) {
		$fail( 'a visiting talk added from a phone did not keep its speaker and number.' );
	}
	foreach (
		array(
			'talk_date_taken'        => $add_talk_input,
			'local_speaker_required' => array_merge(
				$add_talk_input,
				array(
					'date'                 => current_datetime()->modify( 'next ' . $weekend_day )->modify( '+6 weeks' )->format( 'Y-m-d' ),
					'speakerParticipantId' => null,
				)
			),
		) as $add_talk_code => $add_talk_bad
	) {
		try {
			Mobile::create_public_talk( $add_talk_bad );
			$fail( 'adding a public talk allowed what it must refuse (' . $add_talk_code . ').' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $add_talk_refusal ) {
			if ( $add_talk_code !== $add_talk_refusal->error_code() ) {
				$fail( 'adding a public talk answered ' . $add_talk_refusal->error_code() . ' instead of ' . $add_talk_code . '.' );
			}
		}
	}
	// The talk schedule PDF reads both talks back from the real tables, the
	// visiting speaker decrypted, with a row for every weekend meeting.
	$add_talk_first  = new \DateTimeImmutable( $add_talk_sunday, new \DateTimeZone( 'UTC' ) );
	$add_talk_range  = \CLM\OverseerSuite\Public_Talk_Schedule_Export::range( (int) $add_talk_first->format( 'n' ), (int) $add_talk_first->format( 'Y' ), 2 );
	$add_talk_listed = \CLM\OverseerSuite\Domain\Public_Talks::between( $add_talk_range['from'], $add_talk_range['to'] );
	$add_talk_found  = array_column( $add_talk_listed, null, 'id' );
	if ( ! isset( $add_talk_found[ (string) $local_talk['id'] ], $add_talk_found[ (string) $visiting_talk['id'] ] ) ) {
		$fail( 'the talk schedule did not read back the talks in its months.' );
	}
	if ( 'Hollybank' !== ( $add_talk_found[ (string) $visiting_talk['id'] ]['speakerCongregation'] ?? null ) ) {
		$fail( 'the talk schedule did not decrypt the visiting speaker\'s congregation.' );
	}
	$add_talk_rows = \CLM\OverseerSuite\Public_Talk_Schedule_Export::rows( $add_talk_range['from'], $add_talk_range['to'], $weekend_day, $add_talk_listed );
	if ( ! in_array( 'Vic Visitor (Hollybank)', array_merge( ...array_column( $add_talk_rows, 'cells' ) ), true ) || count( $add_talk_rows ) < 8 ) {
		$fail( 'the talk schedule did not list every weekend meeting with the visiting speaker.' );
	}
	// A weekend the calendar cancels (an assembly) names the event instead of a blank row.
	$add_talk_assembly = $add_talk_first->modify( '+2 weeks' )->format( 'Y-m-d' );
	$wpdb->insert(
		$add_talk_events_table,
		array(
			'id'         => $add_talk_event,
			'type'       => 'assembly',
			'label'      => 'Smoke circuit assembly',
			'start_date' => $add_talk_assembly,
			'end_date'   => $add_talk_assembly,
			'created_at' => $add_talk_now,
			'updated_at' => $add_talk_now,
		)
	);
	\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
	$add_talk_no_meeting = \CLM\OverseerSuite\Public_Talk_Schedule_Export::no_meeting_weekends(
		\CLM\OverseerSuite\Public_Talk_Schedule_Export::weekend_dates( $add_talk_range['from'], $add_talk_range['to'], $weekend_day )
	);
	if ( array( $add_talk_assembly => 'Smoke circuit assembly' ) !== $add_talk_no_meeting ) {
		$fail( 'the talk schedule did not read the assembly weekend from the calendar.' );
	}
	$add_talk_rows = array_column( \CLM\OverseerSuite\Public_Talk_Schedule_Export::rows( $add_talk_range['from'], $add_talk_range['to'], $weekend_day, $add_talk_listed, $add_talk_no_meeting ), null, 'date' );
	if ( 'Smoke circuit assembly' !== ( $add_talk_rows[ $add_talk_assembly ]['cells'][1] ?? null ) ) {
		$fail( 'the talk schedule did not name the assembly on its weekend.' );
	}
	$add_talk_pdf = \CLM\OverseerSuite\Public_Talk_Schedule_Export::build( (int) $add_talk_first->format( 'n' ), (int) $add_talk_first->format( 'Y' ), 2 );
	if ( 'application/pdf' !== $add_talk_pdf['mime'] || ! str_starts_with( $add_talk_pdf['bytes'], '%PDF-' ) || $add_talk_pdf['count'] < 2
		|| 1 !== preg_match( '/^clm-public-talks-\d{4}-\d{2}-to-\d{4}-\d{2}\.pdf$/', $add_talk_pdf['filename'] ) ) {
		$fail( 'the talk schedule PDF was not built from the real talks.' );
	}

	// The Watchtower conductor and the weekend of a circuit overseer's visit, on the real
	// tables. Without a regular conductor there is none anywhere.
	$conducts = static function ( string $date, bool $with_drafts = true ): array {
		$found = \CLM\OverseerSuite\Domain\Watchtower_Conductors::for_dates( array( $date ), true, $with_drafts )[ $date ] ?? array();
		return array( $found['participantId'] ?? null, $found['regular'] ?? null, $found['needed'] ?? null, $found['version'] ?? null );
	};
	if ( \CLM\OverseerSuite\Domain\Watchtower_Conductors::enabled() || array( null, null, null, null ) !== $conducts( $add_talk_sunday2 ) ) {
		$fail( 'a congregation without a regular Watchtower conductor had one.' );
	}
	$wpdb->insert(
		$add_talk_conductors,
		array(
			'id'             => 'clm-smoke-regular',
			'kind'           => 'regular',
			'starts_on'      => current_datetime()->format( 'Y-m-d' ),
			'participant_id' => $add_talk_elder,
			'switched_off'   => 0,
			'created_at'     => $add_talk_now,
			'updated_at'     => $add_talk_now,
		)
	);
	if ( array( $add_talk_elder, true, false ) !== array_slice( $conducts( $add_talk_sunday2 ), 0, 3 ) ) {
		$fail( 'the regular Watchtower conductor did not stand on a coming weekend.' );
	}
	// Never the chairman too, from either side.
	foreach (
		array(
			static fn() => \CLM\OverseerSuite\Domain\Watchtower_Conductors::choose( $add_talk_sunday, $add_talk_chair, null ),
			static fn() => \CLM\OverseerSuite\Domain\Public_Talks::update(
				(string) $local_talk['id'],
				array(
					'chairmanParticipantId' => $add_talk_elder,
					'isLocal'               => false,
					'speakerName'           => 'Vic Visitor',
				)
			),
		) as $conductor_try
	) {
		try {
			$conductor_try();
			$fail( 'one brother became the weekend chairman and the Watchtower conductor of one day.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $conductor_refusal ) {
			if ( 'talk_assignment_conflict' !== $conductor_refusal->error_code() ) {
				$fail( 'the chairman who also conducts was refused with ' . $conductor_refusal->error_code() . '.' );
			}
		}
	}
	$conductor_choice = \CLM\OverseerSuite\Domain\Watchtower_Conductors::choose( $add_talk_sunday2, $add_talk_chair, $conducts( $add_talk_sunday2 )[3] );
	if ( $add_talk_chair !== $conductor_choice['participantId'] || false !== $conductor_choice['regular'] || $conducts( $add_talk_sunday )[0] !== $add_talk_elder ) {
		$fail( 'another conductor for one weekend was not kept to that weekend.' );
	}
	// Its month is not published, so nobody else hears of him yet.
	if ( true !== ( $conductor_choice['draft'] ?? null ) || $conducts( $add_talk_sunday2, false )[0] !== $add_talk_elder ) {
		$fail( 'another conductor for one weekend did not wait to be published.' );
	}
	// An older app that saves the talk knows nothing of him and leaves him.
	\CLM\OverseerSuite\Domain\Public_Talks::update( (string) $visiting_talk['id'], array( 'title' => 'Smoke title' ) );
	$conductor_kept = \CLM\OverseerSuite\Domain\Watchtower_Conductors::candidates( $add_talk_sunday2 )['conductor'];
	if ( $conductor_kept['participantId'] !== $add_talk_chair ) {
		$fail( 'saving a talk without a conductor changed the conductor.' );
	}
	$wpdb->insert(
		$add_talk_events_table,
		array(
			'id'                          => $add_talk_visit,
			'type'                        => 'circuit-visit',
			'label'                       => 'Smoke visit',
			'start_date'                  => ( new DateTimeImmutable( $add_talk_sunday2 . ' tuesday this week' ) )->format( 'Y-m-d' ),
			'end_date'                    => $add_talk_sunday2,
			'circuit_overseer_name'       => 'Cole Overseer',
			'public_talk_title'           => 'Smoke public talk',
			'weekend_closing_song_number' => 54,
			'created_at'                  => $add_talk_now,
			'updated_at'                  => $add_talk_now,
		)
	);
	\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
	$visit_weekend = array_column( \CLM\OverseerSuite\Domain\Weekend_Meetings::between( $add_talk_sunday, $add_talk_sunday2, true, true ), null, 'date' )[ $add_talk_sunday2 ] ?? array();
	if ( 'Smoke public talk' !== ( $visit_weekend['circuitVisit']['publicTalkTitle'] ?? null ) || null !== $visit_weekend['circuitVisit']['concludingTalkTitle']
		|| 54 !== $visit_weekend['circuitVisit']['closingSongNumber'] || ( $visit_weekend['conductor']['participantId'] ?? null ) !== $add_talk_chair ) {
		$fail( 'the weekend of a circuit visit did not show its programme and the conductor.' );
	}
	$visit_talk = array_column( \CLM\OverseerSuite\Domain\Public_Talks::list(), null, 'id' )[ (string) $visiting_talk['id'] ] ?? array();
	if ( true !== ( $visit_talk['displacedByVisit'] ?? null ) || 'cancelled' === $visit_talk['status'] ) {
		$fail( 'a talk on the weekend of a circuit visit was not kept with its warning.' );
	}
	// A choice that waits goes with him; one that is published leaves the weekend without a conductor.
	$wpdb->update( $add_talk_conductors, array( 'is_draft' => 0 ), array( 'kind' => 'week' ) );
	\CLM\OverseerSuite\Domain\Watchtower_Conductors::release( $add_talk_chair );
	if ( true !== \CLM\OverseerSuite\Domain\Watchtower_Conductors::candidates( $add_talk_sunday2 )['conductor']['needed'] ) {
		$fail( 'a weekend whose conductor was deleted did not say that it needs one.' );
	}

	// A livestream from the branch office instead of the visiting speaker's talk: a phone makes one of
	// that talk, only the two prayers are left, and it is a talk again with nothing of the livestream.
	$wpdb->delete( $add_talk_events_table, array( 'id' => $add_talk_visit ) );
	$wpdb->delete( $add_talk_conductors, array( 'kind' => 'week' ) );
	$wpdb->update( $add_talk_people_table, array( 'is_approved_prayer' => 1 ), array( 'id' => $add_talk_chair ) );
	$wpdb->update( $add_talk_people_table, array( 'is_approved_prayer' => 1 ), array( 'id' => $add_talk_elder ) );
	\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
	$stream_talks  = static fn(): array => array_column( \CLM\OverseerSuite\Domain\Public_Talks::list(), null, 'id' )[ (string) $visiting_talk['id'] ] ?? array();
	$stream_people = array_column( Mobile::public_talk_people_for_date( $add_talk_sunday2 )['prayers'], 'id' );
	if ( ! in_array( $add_talk_chair, $stream_people, true ) || in_array( $add_talk_reader, $stream_people, true ) ) {
		$fail( 'the brothers approved for prayer were not the ones offered for a livestream.' );
	}
	$stream_input = array(
		'kind'                       => 'livestream',
		'title'                      => '',
		'openingPrayerParticipantId' => $add_talk_chair,
		'closingPrayerParticipantId' => null,
		'expectedVersion'            => (int) $stream_talks()['rowVersion'],
	);
	$stream       = Mobile::update_public_talk_details( (string) $visiting_talk['id'], $stream_input );
	if ( 'Programme from the branch office' !== ( $stream['livestream']['title'] ?? null ) || $add_talk_chair !== $stream['livestream']['openingPrayerParticipantId']
		|| null !== $stream['livestream']['closingPrayerParticipantId'] || null !== $stream['talkNumber'] ) {
		$fail( 'a talk did not become a livestream with its opening prayer.' );
	}
	if ( array( null, null, null, null ) !== $conducts( (string) $stream['date'] ) || $add_talk_elder !== $conducts( (string) $local_talk['date'] )[0] ) {
		$fail( 'only the weekend with a livestream was to be without a Watchtower conductor.' );
	}
	foreach (
		array(
			'talk_assignment_conflict' => static fn() => \CLM\OverseerSuite\Domain\Public_Talks::update( (string) $visiting_talk['id'], array( 'closingPrayerParticipantId' => $add_talk_chair ) ),
			'talk_date_taken'          => static fn() => \CLM\OverseerSuite\Domain\Public_Talks::create(
				array(
					'date'        => $add_talk_sunday2,
					'isLocal'     => false,
					'speakerName' => 'Vic Visitor',
				)
			),
		) as $stream_code => $stream_try
	) {
		try {
			$stream_try();
			$fail( 'a livestream allowed what it must refuse (' . $stream_code . ').' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $stream_refusal ) {
			if ( $stream_code !== $stream_refusal->error_code() ) {
				$fail( 'a livestream answered ' . $stream_refusal->error_code() . ' instead of ' . $stream_code . '.' );
			}
		}
	}
	\CLM\OverseerSuite\Domain\Public_Talks::update( (string) $visiting_talk['id'], array( 'closingPrayerParticipantId' => $add_talk_elder ) );
	$stream_rows  = array_column(
		\CLM\OverseerSuite\Public_Talk_Schedule_Export::rows(
			$add_talk_range['from'],
			$add_talk_range['to'],
			$weekend_day,
			\CLM\OverseerSuite\Domain\Public_Talks::between( $add_talk_range['from'], $add_talk_range['to'] )
		),
		null,
		'date'
	);
	$stream_cells = implode( "\n", $stream_rows[ $add_talk_sunday2 ]['cells'] ?? array() );
	if ( ! str_contains( $stream_cells, 'Carl Chair' ) || ! str_contains( $stream_cells, 'Ezra Elder' ) || str_contains( $stream_cells, 'Vic Visitor' ) ) {
		$fail( 'the talk schedule did not name the two prayers of a livestream, and only those.' );
	}
	\CLM\OverseerSuite\Domain\Public_Talks::update(
		(string) $visiting_talk['id'],
		array(
			'kind'        => 'talk',
			'isLocal'     => false,
			'speakerName' => 'Vic Visitor',
		)
	);
	$stream_talk = $stream_talks();
	if ( 'talk' !== $stream_talk['kind'] || '' !== $stream_talk['title'] || 'Vic Visitor' !== $stream_talk['speakerName'] || null !== $stream_talk['openingPrayerParticipantId']
		|| null !== $stream_talk['closingPrayerParticipantId'] || $add_talk_elder !== $conducts( (string) $stream_talk['date'] )[0] ) {
		$fail( 'a livestream did not become a public talk again.' );
	}
} finally {
	$wpdb->delete( $add_talk_events_table, array( 'id' => $add_talk_visit ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $add_talk_conductors ) );
	wp_set_current_user( $previous_user );
	foreach ( $add_talk_ids as $add_talk_id ) {
		$wpdb->delete( $add_talk_table, array( 'id' => $add_talk_id ) );
	}
	$wpdb->delete( $add_talk_events_table, array( 'id' => $add_talk_event ) );
	\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
	$wpdb->delete( $add_talk_support_table, array( 'meeting_week_id' => $add_talk_week ) );
	$wpdb->delete( $add_talk_weeks_table, array( 'id' => $add_talk_week ) );
	foreach ( array( $add_talk_elder, $add_talk_chair, $add_talk_reader ) as $add_talk_person ) {
		$wpdb->delete( $add_talk_people_table, array( 'id' => $add_talk_person ) );
	}
	$wpdb->delete( $add_talk_scope_table, array( 'user_id' => $add_talk_user ), array( '%d' ) );
	$wpdb->delete( $add_talk_groups_table, array( 'id' => $add_talk_group ), array( '%d' ) );
	if ( $add_talk_user > 0 ) {
		wp_delete_user( $add_talk_user );
	}
}

// Filling the support roster automatically, against the real database: the
// brothers and their other duties are read once for all the selected weeks
// (generated IN lists, a join, ORDER BY ... LIMIT), the selected weeks and
// their support rows are locked, and each chosen brother's row is locked
// before his duty is written. The week's midweek chairman, the local public
// speaker and a brother with an away talk must not be given a duty at the
// meeting they already serve at, nobody gets two duties in one week, and a
// second run finds nothing left to fill.
$fill_groups_table  = Installer::table( 'groups' );
$fill_people_table  = Installer::table( 'participants' );
$fill_scope_table   = Installer::table( 'overseer_groups' );
$fill_weeks_table   = Installer::table( 'meeting_weeks' );
$fill_parts_table   = Installer::table( 'meeting_parts' );
$fill_assign_table  = Installer::table( 'assignments' );
$fill_talks_table   = Installer::table( 'public_talks' );
$fill_away_table    = Installer::table( 'public_talk_away' );
$fill_support_table = Installer::table( 'support_assignments' );
$fill_now           = gmdate( 'Y-m-d H:i:s' );
$fill_chairman      = 'clm-smoke-fill-chairman';
$fill_speaker       = 'clm-smoke-fill-speaker';
$fill_away          = 'clm-smoke-fill-away';
$fill_free          = 'clm-smoke-fill-free';
$fill_people        = array(
	$fill_chairman => array( 'Carl', 'Chairman' ),
	$fill_speaker  => array( 'Saul', 'Speaker' ),
	$fill_away     => array( 'Abel', 'Away' ),
	$fill_free     => array( 'Fred', 'Free' ),
);
$fill_week_ids      = array( 'clm-smoke-fill-week-1', 'clm-smoke-fill-week-2' );
$fill_part          = 'clm-smoke-fill-part';
$fill_assignment    = 'clm-smoke-fill-assignment';
$fill_talk          = 'clm-smoke-fill-talk';
$fill_away_talk     = 'clm-smoke-fill-away-talk';
$fill_group         = 0;
$fill_user          = 0;
$wpdb->insert(
	$fill_groups_table,
	array(
		'public_id'     => 'clm-smoke-fill-group',
		'label'         => 'Smoke support auto-fill group',
		'display_order' => 996,
		'active'        => 1,
		'created_at'    => $fill_now,
		'updated_at'    => $fill_now,
	)
);
$fill_group = (int) $wpdb->insert_id;
$fill_user  = wp_insert_user(
	array(
		'user_login' => 'clm-smoke-fill-coordinator',
		'user_pass'  => wp_generate_password( 32, true, true ),
		'user_email' => 'clm-smoke-fill-coordinator@example.invalid',
		'role'       => Capabilities::ROLE_COORDINATOR,
	)
);
if ( $fill_group <= 0 || ! is_int( $fill_user ) ) {
	$fail( 'the support auto-fill fixtures could not be created.' );
}
$previous_user = get_current_user_id();
try {
	if ( ! Access::persist_exact_user_access_state( $fill_user, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
		$fail( 'the support auto-fill Coordinator could not be prepared.' );
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $fill_groups_table ) ) as $scope_group ) {
		$wpdb->insert(
			$fill_scope_table,
			array(
				'user_id'     => $fill_user,
				'group_id'    => (int) $scope_group,
				'assigned_at' => $fill_now,
				'created_at'  => $fill_now,
			)
		);
	}
	clean_user_cache( $fill_user );
	wp_set_current_user( $fill_user );
	$fill_roles = \CLM\OverseerSuite\Domain\Support_Roles::enabled();
	if ( array() === $fill_roles ) {
		$fail( 'no support role is enabled, so support auto-fill cannot be exercised.' );
	}
	// Each brother is approved for every enabled role, so only his other duty can keep him out.
	$fill_approvals = array_fill_keys( array_values( array_unique( array_map( 'strval', array_column( $fill_roles, 'approvalField' ) ) ) ), 1 );
	foreach ( $fill_people as $fill_person => [ $fill_first, $fill_last ] ) {
		if ( 1 !== $wpdb->insert(
			$fill_people_table,
			array(
				'id'         => $fill_person,
				'group_id'   => $fill_group,
				'first_name' => $fill_first,
				'last_name'  => $fill_last,
				'gender'     => 'M',
				'active'     => 1,
				'created_at' => $fill_now,
				'updated_at' => $fill_now,
			) + $fill_approvals
		) ) {
			$fail( 'a support auto-fill brother could not be created: ' . clm_overseer_smoke_db_error( $wpdb ) );
		}
	}
	// Two weeks, nine and ten weeks ahead. In the first, Carl is the midweek
	// chairman, Saul gives the local public talk and Abel has an away talk.
	$fill_weekend_day = (string) \CLM\OverseerSuite\Domain\Congregation_Profile::values()['weekendMeetingDay'];
	$fill_sundays     = array();
	foreach ( $fill_week_ids as $fill_index => $fill_week_id ) {
		$fill_sunday    = current_datetime()->modify( 'next ' . $fill_weekend_day )->modify( '+' . ( 9 + $fill_index ) . ' weeks' )->format( 'Y-m-d' );
		$fill_monday    = new DateTimeImmutable( $fill_sunday . ' monday this week' );
		$fill_end       = $fill_monday->modify( '+6 days' );
		$fill_label     = strtoupper( $fill_monday->format( 'F j' ) ) . '-'
			. ( $fill_monday->format( 'n' ) === $fill_end->format( 'n' ) ? $fill_end->format( 'j' ) : strtoupper( $fill_end->format( 'F j' ) ) );
		$fill_sundays[] = $fill_sunday;
		if ( 1 !== $wpdb->insert(
			$fill_weeks_table,
			array(
				'id'            => $fill_week_id,
				'week_date'     => $fill_label,
				'bible_reading' => '',
				'month'         => (int) $fill_monday->format( 'n' ),
				'year'          => (int) $fill_monday->format( 'Y' ),
				'created_at'    => $fill_now,
				'updated_at'    => $fill_now,
			)
		) ) {
			$fail( 'a support auto-fill week could not be created: ' . clm_overseer_smoke_db_error( $wpdb ) );
		}
	}
	if (
		1 !== $wpdb->insert(
			$fill_parts_table,
			array(
				'id'              => $fill_part,
				'meeting_week_id' => $fill_week_ids[0],
				'section'         => 'opening',
				'part_number'     => 0,
				'title'           => 'Chairman',
				'part_type'       => 'chairman',
				'created_at'      => $fill_now,
				'updated_at'      => $fill_now,
			)
		)
		|| 1 !== $wpdb->insert(
			$fill_assign_table,
			array(
				'id'              => $fill_assignment,
				'meeting_part_id' => $fill_part,
				'participant_id'  => $fill_chairman,
				'group_id'        => $fill_group,
				'role'            => 'chairman',
				'created_at'      => $fill_now,
			)
		)
		|| 1 !== $wpdb->insert(
			$fill_talks_table,
			array(
				'id'                     => $fill_talk,
				'date'                   => $fill_sundays[0],
				'title'                  => 'Smoke local public talk',
				'speaker_name'           => 'Saul Speaker',
				'speaker_congregation'   => '',
				'speaker_email'          => '',
				'is_local'               => 1,
				'speaker_participant_id' => $fill_speaker,
				'status'                 => 'planned',
				'media_notes'            => '',
				'notes'                  => '',
				'row_version'            => 1,
				'created_at'             => $fill_now,
				'updated_at'             => $fill_now,
			)
		)
		|| 1 !== $wpdb->insert(
			$fill_away_table,
			array(
				'id'             => $fill_away_talk,
				'date'           => $fill_sundays[0],
				'participant_id' => $fill_away,
				'title'          => 'Smoke away talk',
				'destination'    => 'Hollybank',
				'created_at'     => $fill_now,
				'updated_at'     => $fill_now,
			)
		)
	) {
		$fail( 'the support auto-fill duty fixtures could not be created: ' . clm_overseer_smoke_db_error( $wpdb ) );
	}
	\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();

	$fill_rows  = static function () use ( $wpdb, $fill_support_table, $fill_week_ids ): array {
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT meeting_week_id, role, participant_id FROM %i WHERE meeting_week_id IN (%s,%s) ORDER BY meeting_week_id, role',
				$fill_support_table,
				$fill_week_ids[0],
				$fill_week_ids[1]
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	};
	$fill_first = \CLM\OverseerSuite\Domain\Support_Roster::auto_assign( $fill_week_ids );
	$fill_saved = $fill_rows();
	if ( (int) $fill_first['assigned'] < 1 || count( $fill_saved ) !== (int) $fill_first['assigned'] ) {
		$fail( 'support auto-fill reported ' . (int) $fill_first['assigned'] . ' duties but saved ' . count( $fill_saved ) . '.' );
	}
	$fill_seen = array();
	foreach ( $fill_saved as $fill_row ) {
		$fill_who  = (string) $fill_row['participant_id'];
		$fill_role = (string) $fill_row['role'];
		$fill_key  = (string) $fill_row['meeting_week_id'] . '|' . $fill_who;
		if ( isset( $fill_seen[ $fill_key ] ) ) {
			$fail( 'support auto-fill gave one brother two duties in the same week.' );
		}
		$fill_seen[ $fill_key ] = true;
		if ( $fill_week_ids[0] !== (string) $fill_row['meeting_week_id'] ) {
			continue;
		}
		if ( $fill_chairman === $fill_who && \CLM\OverseerSuite\Domain\Support_Roles::applies_to( $fill_role, 'midweek' ) ) {
			$fail( 'support auto-fill gave the midweek chairman a midweek support duty (' . $fill_role . ').' );
		}
		if ( in_array( $fill_who, array( $fill_speaker, $fill_away ), true ) && \CLM\OverseerSuite\Domain\Support_Roles::applies_to( $fill_role, 'weekend' ) ) {
			$fail( 'support auto-fill gave a brother with a public-talk duty or an away talk a weekend support duty (' . $fill_role . ').' );
		}
	}
	// Fred has no other duty in the first week, so that week cannot stay empty.
	if ( ! in_array( $fill_week_ids[0], array_column( $fill_saved, 'meeting_week_id' ), true ) ) {
		$fail( 'support auto-fill left the first week empty although a brother with no other duty was available.' );
	}
	$fill_second = \CLM\OverseerSuite\Domain\Support_Roster::auto_assign( $fill_week_ids );
	if ( 0 !== (int) $fill_second['assigned'] || $fill_rows() !== $fill_saved ) {
		$fail( 'a second support auto-fill run changed the roster it had just filled.' );
	}
} finally {
	wp_set_current_user( $previous_user );
	foreach ( $fill_week_ids as $fill_week_id ) {
		$wpdb->delete( $fill_support_table, array( 'meeting_week_id' => $fill_week_id ) );
	}
	$wpdb->delete( $fill_away_table, array( 'id' => $fill_away_talk ) );
	$wpdb->delete( $fill_talks_table, array( 'id' => $fill_talk ) );
	$wpdb->delete( $fill_assign_table, array( 'id' => $fill_assignment ) );
	$wpdb->delete( $fill_parts_table, array( 'id' => $fill_part ) );
	foreach ( $fill_week_ids as $fill_week_id ) {
		$wpdb->delete( $fill_weeks_table, array( 'id' => $fill_week_id ) );
	}
	foreach ( array_keys( $fill_people ) as $fill_person ) {
		$wpdb->delete( Installer::table( 'notifications' ), array( 'recipient_participant_id' => $fill_person ), array( '%s' ) );
		$wpdb->delete( $fill_people_table, array( 'id' => $fill_person ) );
	}
	$wpdb->delete( $fill_scope_table, array( 'user_id' => $fill_user ), array( '%d' ) );
	$wpdb->delete( $fill_groups_table, array( 'id' => $fill_group ), array( '%d' ) );
	\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
	if ( $fill_user > 0 ) {
		wp_delete_user( $fill_user );
	}
}

// Away dates from the publisher's phone and "can't do this part" notices
// against the real database: the clash queries (joins and row locks), the
// encrypted payload, the notices table, hiding while someone else has the
// part, sending again after withdrawing, restored ids, and retention.
$self_groups_table  = Installer::table( 'groups' );
$self_people_table  = Installer::table( 'participants' );
$self_scope_table   = Installer::table( 'overseer_groups' );
$self_weeks_table   = Installer::table( 'meeting_weeks' );
$self_parts_table   = Installer::table( 'meeting_parts' );
$self_assign_table  = Installer::table( 'assignments' );
$self_talks_table   = Installer::table( 'public_talks' );
$self_notices_table = Installer::table( 'assignment_notices' );
$self_now           = gmdate( 'Y-m-d H:i:s' );
$self_ada           = 'clm-smoke-self-ada';
$self_ben           = 'clm-smoke-self-ben';
$self_week          = 'clm-smoke-self-week';
$self_part          = 'clm-smoke-self-part';
$self_assignment    = 'clm-smoke-self-assignment';
$self_talk          = 'clm-smoke-self-talk';
$self_group         = 0;
$self_user          = 0;
$wpdb->insert(
	$self_groups_table,
	array(
		'public_id'     => 'clm-smoke-self-group',
		'label'         => 'Smoke self-service group',
		'display_order' => 997,
		'active'        => 1,
		'created_at'    => $self_now,
		'updated_at'    => $self_now,
	)
);
$self_group = (int) $wpdb->insert_id;
$self_user  = wp_insert_user(
	array(
		'user_login' => 'clm-smoke-self-coordinator',
		'user_pass'  => wp_generate_password( 32, true, true ),
		'user_email' => 'clm-smoke-self-coordinator@example.invalid',
		'role'       => Capabilities::ROLE_COORDINATOR,
	)
);
if ( $self_group <= 0 || ! is_int( $self_user ) ) {
	$fail( 'the away-date fixtures could not be created.' );
}
$self_refused  = static function ( callable $attempt, string $code ) use ( $fail ): string {
	try {
		$attempt();
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $refusal ) {
		if ( $code !== $refusal->error_code() ) {
			$fail( 'self-service answered ' . $refusal->error_code() . ' instead of ' . $code . '.' );
		}
		return $refusal->getMessage();
	}
	$fail( 'self-service allowed what it must refuse (' . $code . ').' );
};
$previous_user = get_current_user_id();
try {
	if ( ! Access::persist_exact_user_access_state( $self_user, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
		$fail( 'the self-service Coordinator could not be prepared.' );
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $self_groups_table ) ) as $scope_group ) {
		$wpdb->insert(
			$self_scope_table,
			array(
				'user_id'     => $self_user,
				'group_id'    => (int) $scope_group,
				'assigned_at' => $self_now,
				'created_at'  => $self_now,
			)
		);
	}
	foreach ( array(
		$self_ada => array( 'Ada', 'Away' ),
		$self_ben => array( 'Ben', 'Backup' ),
	) as $self_person => [ $self_first, $self_last ] ) {
		$wpdb->insert(
			$self_people_table,
			array(
				'id'         => $self_person,
				'group_id'   => $self_group,
				'first_name' => $self_first,
				'last_name'  => $self_last,
				'gender'     => 'M',
				'active'     => 1,
				'created_at' => $self_now,
				'updated_at' => $self_now,
			)
		);
	}
	// A week five weeks ahead: Ada has a midweek part and chairs Sunday's talk.
	$self_profile = \CLM\OverseerSuite\Domain\Congregation_Profile::values();
	$self_sunday  = current_datetime()->modify( 'next ' . (string) $self_profile['weekendMeetingDay'] )->modify( '+5 weeks' )->format( 'Y-m-d' );
	$self_monday  = new DateTimeImmutable( $self_sunday . ' monday this week' );
	$self_end     = $self_monday->modify( '+6 days' );
	$self_label   = strtoupper( $self_monday->format( 'F j' ) ) . '-'
		. ( $self_monday->format( 'n' ) === $self_end->format( 'n' ) ? $self_end->format( 'j' ) : strtoupper( $self_end->format( 'F j' ) ) );
	if (
		1 !== $wpdb->insert(
			$self_weeks_table,
			array(
				'id'            => $self_week,
				'week_date'     => $self_label,
				'bible_reading' => '',
				'month'         => (int) $self_monday->format( 'n' ),
				'year'          => (int) $self_monday->format( 'Y' ),
				'created_at'    => $self_now,
				'updated_at'    => $self_now,
			)
		)
		|| 1 !== $wpdb->insert(
			$self_parts_table,
			array(
				'id'              => $self_part,
				'meeting_week_id' => $self_week,
				'section'         => 'apply_yourself',
				'part_number'     => 4,
				'title'           => 'Starting a conversation',
				'part_type'       => 'student',
				'created_at'      => $self_now,
				'updated_at'      => $self_now,
			)
		)
		|| 1 !== $wpdb->insert(
			$self_assign_table,
			array(
				'id'              => $self_assignment,
				'meeting_part_id' => $self_part,
				'participant_id'  => $self_ada,
				'group_id'        => $self_group,
				'role'            => 'student',
				'created_at'      => $self_now,
			)
		)
		|| 1 !== $wpdb->insert(
			$self_talks_table,
			array(
				'id'                      => $self_talk,
				'date'                    => $self_sunday,
				'title'                   => 'Smoke public talk',
				'speaker_name'            => 'Vic Visitor',
				'speaker_congregation'    => 'Hollybank',
				'speaker_email'           => '',
				'is_local'                => 0,
				'chairman_participant_id' => $self_ada,
				'status'                  => 'planned',
				'media_notes'             => '',
				'notes'                   => '',
				'row_version'             => 1,
				'created_at'              => $self_now,
				'updated_at'              => $self_now,
			)
		)
	) {
		$fail( 'the away-date schedule fixtures could not be created.' );
	}
	$self_midweek = \CLM\OverseerSuite\Domain\Support_Digests::operational_week_states(
		array(
			'week' => \CLM\OverseerSuite\Domain\Support_Digests::resolved_dates(
				array(
					'week_date' => $self_label,
					'month'     => (int) $self_monday->format( 'n' ),
					'year'      => (int) $self_monday->format( 'Y' ),
				)
			),
		)
	)['week']['effectiveMeeting'];
	// GET /assignments reads only the phone's own publisher's rows from the
	// database (since plugin 0.1.260). Against real SQL: Ada's and Ben's phones
	// each get exactly their own parts, duties and talks and their own group's
	// cart duty, never the other's or another group's; the answer is what
	// cutting GET /schedule down to the publisher gives; and compact=1 only
	// leaves out the five older lists.
	$own_device      = new ReflectionProperty( Mobile::class, 'device' );
	$own_device_was  = $own_device->getValue();
	$own_support     = Installer::table( 'support_assignments' );
	$own_service     = Installer::table( 'service_schedule_assignments' );
	$own_next_sunday = ( new DateTimeImmutable( $self_sunday ) )->modify( '+7 days' )->format( 'Y-m-d' );
	$own_saturday    = $self_monday->modify( '+5 days' );
	$own_other_group = 0;
	$own_logged_in   = (string) constant( 'LOGGED_IN_COOKIE' );
	$own_https_was   = $_SERVER['HTTPS'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
	$own_cookie_was  = $_COOKIE[ $own_logged_in ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
	try {
		$wpdb->insert(
			$self_groups_table,
			array(
				'public_id'     => 'clm-smoke-self-group-other',
				'label'         => 'Smoke self-service other group',
				'display_order' => 998,
				'active'        => 1,
				'created_at'    => $self_now,
				'updated_at'    => $self_now,
			)
		);
		$own_other_group = (int) $wpdb->insert_id;
		$own_inserted    = (int) $wpdb->insert(
			$self_parts_table,
			array(
				'id'              => 'clm-smoke-self-part-ben',
				'meeting_week_id' => $self_week,
				'section'         => 'apply_yourself',
				'part_number'     => 5,
				'title'           => 'Following up',
				'part_type'       => 'student',
				'created_at'      => $self_now,
				'updated_at'      => $self_now,
			)
		);
		$own_inserted   += (int) $wpdb->insert(
			$self_assign_table,
			array(
				'id'              => 'clm-smoke-self-assignment-ben',
				'meeting_part_id' => 'clm-smoke-self-part-ben',
				'participant_id'  => $self_ben,
				'group_id'        => $self_group,
				'role'            => 'student',
				'created_at'      => $self_now,
			)
		);
		foreach ( array(
			'clm-smoke-self-support-ada' => array( 'clmSmokeSound', $self_ada ),
			'clm-smoke-self-support-ben' => array( 'clmSmokeStage', $self_ben ),
		) as $own_support_id => [ $own_role, $own_person ] ) {
			$own_inserted += (int) $wpdb->insert(
				$own_support,
				array(
					'id'              => $own_support_id,
					'meeting_week_id' => $self_week,
					'role'            => $own_role,
					'participant_id'  => $own_person,
					'group_id'        => $self_group,
					'created_at'      => $self_now,
					'updated_at'      => $self_now,
				)
			);
		}
		foreach ( array(
			'clm-smoke-self-lead-ben'   => array( \CLM\OverseerSuite\Domain\Service_Schedule::WEEKDAY_GROUP_LEAD, $self_monday, $self_group, $self_ben ),
			'clm-smoke-self-cart-own'   => array( \CLM\OverseerSuite\Domain\Service_Schedule::CART_GROUP, $own_saturday, $self_group, null ),
			'clm-smoke-self-cart-other' => array( \CLM\OverseerSuite\Domain\Service_Schedule::CART_GROUP, $own_saturday->modify( '+7 days' ), $own_other_group, null ),
		) as $own_service_id => [ $own_kind, $own_date, $own_group, $own_person ] ) {
			$own_inserted += (int) $wpdb->insert(
				$own_service,
				array(
					'id'              => $own_service_id,
					'kind'            => $own_kind,
					'slot_key'        => $own_date->format( 'o-\WW' ),
					'assignment_date' => $own_date->format( 'Y-m-d' ),
					'group_id'        => $own_group,
					'participant_id'  => $own_person,
					'row_version'     => 1,
					'created_at'      => $self_now,
					'updated_at'      => $self_now,
				)
			);
		}
		$own_inserted += (int) $wpdb->insert(
			$self_talks_table,
			array(
				'id'                               => 'clm-smoke-self-talk-ben',
				'date'                             => $own_next_sunday,
				'title'                            => 'Smoke public talk for Ben',
				'speaker_name'                     => 'Vic Visitor',
				'speaker_congregation'             => 'Hollybank',
				'speaker_email'                    => '',
				'is_local'                         => 0,
				'chairman_participant_id'          => $self_ben,
				'watchtower_reader_participant_id' => $self_ben,
				'status'                           => 'planned',
				'media_notes'                      => '',
				'notes'                            => '',
				'row_version'                      => 1,
				'created_at'                       => $self_now,
				'updated_at'                       => $self_now,
			)
		);
		if ( $own_other_group <= 0 || 8 !== $own_inserted ) {
			$fail( 'the own-assignments fixtures could not be created: ' . $wpdb->last_error );
		}
		$own_from = $self_monday->format( 'Y-m-d' );
		$own_ids  = static fn( array $answer ): array => array(
			'assignments'           => array_column( $answer['assignments'], 'assignmentId' ),
			'supportAssignments'    => array_column( $answer['supportAssignments'], 'assignmentId' ),
			'serviceAssignments'    => array_column( $answer['serviceAssignments'], 'id' ),
			'publicTalkAssignments' => array_map( static fn( array $talk ): string => $talk['talkId'] . ':' . $talk['role'], $answer['publicTalkAssignments'] ),
		);
		foreach ( array(
			$self_ada => array(
				'assignments'           => array( $self_assignment ),
				'supportAssignments'    => array( 'clm-smoke-self-support-ada' ),
				'serviceAssignments'    => array( 'clm-smoke-self-cart-own' ),
				'publicTalkAssignments' => array( $self_talk . ':chairman' ),
			),
			$self_ben => array(
				'assignments'           => array( 'clm-smoke-self-assignment-ben' ),
				'supportAssignments'    => array( 'clm-smoke-self-support-ben' ),
				'serviceAssignments'    => array( 'clm-smoke-self-lead-ben', 'clm-smoke-self-cart-own' ),
				'publicTalkAssignments' => array( 'clm-smoke-self-talk-ben:chairman' ),
			),
		) as $own_person => $own_expected ) {
			$own_device->setValue(
				null,
				array(
					'id'             => 'clm-smoke-self-device',
					'mode'           => 'participant',
					'scopes'         => 'schedule:read assignments:self',
					'participant_id' => $own_person,
					'wp_user_id'     => null,
				)
			);
			$own_answer = Mobile::self_assignments( $own_from, $own_next_sunday );
			if ( $own_expected !== $own_ids( $own_answer ) ) {
				$fail( 'GET /assignments did not return exactly the publisher\'s own rows: ' . wp_json_encode( $own_ids( $own_answer ) ) );
			}
			// The same rows, in the same order, as the whole schedule cut down to this publisher.
			$own_schedule = Mobile::schedule( $own_from, $own_next_sunday );
			$own_cut      = array(
				'assignments'        => array(),
				'supportAssignments' => array(),
				'serviceAssignments' => array(),
			);
			foreach ( $own_schedule['weeks'] as $own_week ) {
				foreach ( $own_week['parts'] as $own_part ) {
					foreach ( $own_part['assignments'] as $own_row ) {
						if ( $own_person === $own_row['participantId'] && $own_week['meetingDate'] >= $own_from && $own_week['meetingDate'] <= $own_next_sunday ) {
							$own_cut['assignments'][] = $own_row['id'];
						}
					}
				}
				foreach ( $own_week['supportAssignments'] as $own_row ) {
					if ( $own_person === $own_row['participantId'] ) {
						$own_cut['supportAssignments'][] = $own_row['id'];
					}
				}
			}
			foreach ( $own_schedule['serviceAssignments'] as $own_row ) {
				if ( $own_person === $own_row['participantId'] || ( \CLM\OverseerSuite\Domain\Service_Schedule::CART_GROUP === $own_row['kind'] && $self_group === (int) $own_row['groupId'] ) ) {
					$own_cut['serviceAssignments'][] = $own_row['id'];
				}
			}
			$own_next = null;
			foreach ( $own_schedule['publicTalks'] as $own_row ) {
				if ( 'cancelled' !== $own_row['status'] && $own_row['date'] >= $own_schedule['today'] ) {
					$own_next = $own_row['id'];
					break;
				}
			}
			if ( array_slice( $own_ids( $own_answer ), 0, 3 ) !== $own_cut || ( $own_answer['nextPublicTalk']['id'] ?? null ) !== $own_next ) {
				$fail( 'GET /assignments no longer matches GET /schedule cut down to the publisher.' );
			}
			// Everyone sees the congregation's next talk, so it is left out of this check.
			$own_lists   = array( 'assignments', 'supportAssignments', 'serviceAssignments', 'publicTalkAssignments', 'awayTalkAssignments' );
			$own_encoded = (string) wp_json_encode( array_intersect_key( $own_answer, array_flip( array_merge( $own_lists, array( 'overview' ) ) ) ) );
			$own_not_his = $self_ada === $own_person
				? array( $self_ben, 'clm-smoke-self-assignment-ben', 'clm-smoke-self-support-ben', 'clm-smoke-self-lead-ben', 'clm-smoke-self-talk-ben' )
				: array( $self_ada, $self_assignment . '"', 'clm-smoke-self-support-ada', $self_talk . '"', $self_talk . ':' );
			foreach ( array_merge( $own_not_his, array( 'clm-smoke-self-cart-other' ) ) as $own_foreign ) {
				if ( str_contains( $own_encoded, $own_foreign ) ) {
					$fail( 'GET /assignments gave one publisher another publisher\'s or group\'s row: ' . $own_foreign );
				}
			}
			$own_compact = Mobile::self_assignments( $own_from, $own_next_sunday, null, '1' );
			if (
				array_values( array_diff( array_keys( $own_answer ), $own_lists ) ) !== array_keys( $own_compact )
				|| count( $own_answer ) - 5 !== count( $own_compact )
				|| $own_answer['overview']['revision'] !== $own_compact['overview']['revision']
				|| array_keys( $own_answer ) !== array_keys( Mobile::self_assignments( $own_from, $own_next_sunday, null, 'true' ) )
			) {
				$fail( 'compact=1 did more than leave out the five older lists, or another value left them out.' );
			}
		}

		// The study point of a student part (schema 1.0.87): typed in the schedule editor, shown
		// to the student (Ben, whose phone this still is), kept by a change that does not name it,
		// and gone with the part's being a student's.
		// The Coordinator has every active group again, the other one of this fixture too.
		foreach ( array_diff( Access::verified_active_group_ids(), Access::verified_user_groups( $self_user ) ) as $own_missing ) {
			$wpdb->insert(
				$self_scope_table,
				array(
					'user_id'     => $self_user,
					'group_id'    => $own_missing,
					'assigned_at' => $self_now,
					'created_at'  => $self_now,
				)
			);
		}
		clean_user_cache( $self_user );
		wp_set_current_user( $self_user );
		$own_expiry                = time() + HOUR_IN_SECONDS;
		$_SERVER['HTTPS']          = 'on';
		$_COOKIE[ $own_logged_in ] = wp_generate_auth_cookie( $self_user, $own_expiry, 'logged_in', WP_Session_Tokens::get_instance( $self_user )->create( $own_expiry ) );
		$own_point                 = \CLM\OverseerSuite\Domain\Schedule::create_part(
			array(
				'meetingWeekId' => $self_week,
				'section'       => 'ministry',
				'partNumber'    => 6,
				'title'         => 'Talk',
				'partType'      => 'talk',
				'studyPoint'    => ' th study 10 ',
			)
		);
		$own_items                 = static fn(): array => array_column( Mobile::self_assignments( $own_from, $own_next_sunday )['overview']['items'], null, 'id' );
		$wpdb->insert(
			$self_assign_table,
			array(
				'id'              => 'clm-smoke-self-assignment-point',
				'meeting_part_id' => $own_point['id'],
				'participant_id'  => $self_ben,
				'group_id'        => $self_group,
				'role'            => 'speaker',
				'created_at'      => $self_now,
			)
		);
		$own_with                  = $own_items();
		if (
			'th study 10' !== $own_point['studyPoint']
			|| 'th study 10' !== ( $own_with['meeting:clm-smoke-self-assignment-point']['studyPoint'] ?? null )
			|| array_key_exists( 'studyPoint', $own_with['meeting:clm-smoke-self-assignment-ben'] )
		) {
			$fail( 'the student was not shown the study point of the part.' );
		}
		if ( 'th study 10' !== \CLM\OverseerSuite\Domain\Schedule::update_part( $own_point['id'], array( 'title' => 'Another talk' ) )['studyPoint'] ) {
			$fail( 'a change of the title lost the study point.' );
		}
		$wpdb->delete( $self_assign_table, array( 'id' => 'clm-smoke-self-assignment-point' ) );
		if ( null !== \CLM\OverseerSuite\Domain\Schedule::update_part( $own_point['id'], array( 'section' => 'living' ) )['studyPoint'] ) {
			$fail( 'a part that is no longer a student\'s kept its study point.' );
		}
		\CLM\OverseerSuite\Domain\Schedule::delete_part( $own_point['id'] );
	} finally {
		wp_set_current_user( $previous_user );
		$wpdb->delete( $self_assign_table, array( 'id' => 'clm-smoke-self-assignment-point' ) );
		$own_device->setValue( null, $own_device_was );
		if ( null === $own_https_was ) {
			unset( $_SERVER['HTTPS'] );
		} else {
			$_SERVER['HTTPS'] = $own_https_was;
		}
		if ( null === $own_cookie_was ) {
			unset( $_COOKIE[ $own_logged_in ] );
		} else {
			$_COOKIE[ $own_logged_in ] = $own_cookie_was;
		}
		$wpdb->delete( $self_talks_table, array( 'id' => 'clm-smoke-self-talk-ben' ) );
		foreach ( array( 'clm-smoke-self-lead-ben', 'clm-smoke-self-cart-own', 'clm-smoke-self-cart-other' ) as $own_service_id ) {
			$wpdb->delete( $own_service, array( 'id' => $own_service_id ) );
		}
		$wpdb->delete( $own_support, array( 'meeting_week_id' => $self_week ) );
		$wpdb->delete( $self_assign_table, array( 'id' => 'clm-smoke-self-assignment-ben' ) );
		$wpdb->delete( $self_parts_table, array( 'id' => 'clm-smoke-self-part-ben' ) );
		if ( $own_other_group > 0 ) {
			$wpdb->delete( $self_groups_table, array( 'id' => $own_other_group ), array( '%d' ) );
		}
	}

	$self_period = static fn( string $start, string $end, string $days, string $note = '' ): array => array(
		'start' => $start,
		'end'   => $end,
		'days'  => $days,
		'note'  => $note,
	);

	// An app that can't show the parts is refused, with both named, and nothing is saved.
	$self_message = $self_refused(
		static fn() => \CLM\OverseerSuite\Domain\Away_Self_Service::add( $self_ada, $self_period( $self_monday->format( 'Y-m-d' ), $self_sunday, 'both' ), false ),
		'away_period_clashes'
	);
	if ( ! str_contains( $self_message, 'Starting a conversation' ) || ! str_contains( $self_message, 'Chairman' ) ) {
		$fail( 'the away-date refusal did not name both clashing parts: ' . $self_message );
	}
	// The whole week, both meetings: saved immediately with both clashing parts returned.
	$self_overlap = \CLM\OverseerSuite\Domain\Away_Self_Service::add( $self_ada, $self_period( $self_monday->format( 'Y-m-d' ), $self_sunday, 'both' ) );
	$self_labels  = array_column( $self_overlap['clashes'] ?? array(), 'label' );
	if ( ! in_array( 'Starting a conversation', $self_labels, true ) || ! in_array( 'Chairman', $self_labels, true ) ) {
		$fail( 'the away-date save did not return both clashing parts: ' . wp_json_encode( $self_overlap['clashes'] ?? array() ) );
	}
	$self_overlap_key = \CLM\OverseerSuite\Domain\Participants::away_period_key( $self_period( $self_monday->format( 'Y-m-d' ), $self_sunday, 'both' ) );
	if ( ! in_array( $self_overlap_key, array_column( $self_overlap['periods'], 'key' ), true ) ) {
		$fail( 'the overlapping away period was not saved immediately.' );
	}
	// The same dates again, after a lost answer, give the same answer.
	if ( \CLM\OverseerSuite\Domain\Away_Self_Service::add( $self_ada, $self_period( $self_monday->format( 'Y-m-d' ), $self_sunday, 'both' ) ) !== $self_overlap ) {
		$fail( 'saving the same away dates again did not answer the same.' );
	}
	// Remove the overlapping smoke period before the remaining checks.
	\CLM\OverseerSuite\Domain\Away_Self_Service::remove( $self_ada, array( 'key' => $self_overlap_key ) );
	// A cancelled talk is no clash.
	$wpdb->update( $self_talks_table, array( 'status' => 'cancelled' ), array( 'id' => $self_talk ) );
	$self_cancelled_clashes = \CLM\OverseerSuite\Domain\Away_Self_Service::clashes( $self_ada, $self_sunday, $self_sunday, 'weekend' );
	$wpdb->update( $self_talks_table, array( 'status' => 'planned' ), array( 'id' => $self_talk ) );
	if ( array() !== $self_cancelled_clashes ) {
		$fail( 'a cancelled talk was counted as a clash.' );
	}
	// A publisher who is no longer active changes nothing from the phone.
	$wpdb->update( $self_people_table, array( 'active' => 0 ), array( 'id' => $self_ada ) );
	try {
		$self_refused(
			static fn() => \CLM\OverseerSuite\Domain\Away_Self_Service::add( $self_ada, $self_period( $self_sunday, $self_sunday, 'midweek' ) ),
			'participant_required'
		);
	} finally {
		$wpdb->update( $self_people_table, array( 'active' => 1 ), array( 'id' => $self_ada ) );
	}
	// Only the Sunday, midweek meetings only: no clash, saved encrypted.
	$self_saved = \CLM\OverseerSuite\Domain\Away_Self_Service::add( $self_ada, $self_period( $self_sunday, $self_sunday, 'midweek', 'Smoke wedding' ) );
	$self_key   = \CLM\OverseerSuite\Domain\Participants::away_period_key( $self_period( $self_sunday, $self_sunday, 'midweek', 'Smoke wedding' ) );
	if ( array( $self_key ) !== array_column( $self_saved['periods'], 'key' ) || true !== $self_saved['periods'][0]['addedInApp'] ) {
		$fail( 'an away period added from the phone was not saved as the publisher\'s own.' );
	}
	$self_row = $wpdb->get_row( $wpdb->prepare( 'SELECT private_payload_encrypted, away_periods FROM %i WHERE id = %s', $self_people_table, $self_ada ), ARRAY_A );
	if ( ! is_array( $self_row ) || null !== $self_row['away_periods'] || str_contains( (string) $self_row['private_payload_encrypted'], 'Smoke wedding' ) || str_contains( (string) $self_row['private_payload_encrypted'], $self_sunday ) ) {
		$fail( 'away dates from the phone were not stored only in the encrypted payload.' );
	}
	if ( null === $self_midweek || array() !== \CLM\OverseerSuite\Domain\Away_Self_Service::clashes( $self_ada, $self_sunday, $self_sunday, 'midweek' ) ) {
		$fail( 'a midweek-only absence on Sunday was reported as a clash.' );
	}
	$self_removed = \CLM\OverseerSuite\Domain\Away_Self_Service::remove( $self_ada, array( 'key' => $self_key ) );
	if ( array() !== $self_removed['periods'] ) {
		$fail( 'removing an away period added from the phone left it saved.' );
	}

	// A notice for the midweek part, five weeks away, with an encrypted reason
	// that keeps an apostrophe and "<" as typed.
	$self_reason = 'Smoke night shift <- can\'t swap';
	$self_sent   = \CLM\OverseerSuite\Domain\Assignment_Notices::send(
		$self_ada,
		array(
			'target' => 'meeting:' . $self_assignment,
			'reason' => $self_reason,
		)
	);
	$self_notice = (string) ( $self_sent['notices'][0]['id'] ?? '' );
	if ( '' === $self_notice || ( $self_sent['notices'][0]['date'] ?? null ) !== $self_midweek ) {
		$fail( 'a notice for a part five weeks away was not saved with the meeting date.' );
	}
	if ( str_contains( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT reason_encrypted FROM %i WHERE id = %s', $self_notices_table, $self_notice ) ), 'Smoke night shift' ) ) {
		$fail( 'a notice reason was stored in plain text.' );
	}
	$self_refused(
		static fn() => \CLM\OverseerSuite\Domain\Assignment_Notices::send(
			$self_ada,
			array(
				'target' => 'meeting:' . $self_assignment,
				'reason' => '',
			)
		),
		'notice_exists'
	);
	$self_refused(
		static fn() => \CLM\OverseerSuite\Domain\Assignment_Notices::send(
			$self_ben,
			array(
				'target' => 'talk:' . $self_talk . ':chairman',
				'reason' => '',
			)
		),
		'notice_part_not_found'
	);
	clean_user_cache( $self_user );
	wp_set_current_user( $self_user );
	$self_open = \CLM\OverseerSuite\Domain\Assignment_Notices::open_for( array( \CLM\OverseerSuite\Domain\Assignment_Notices::class, 'current_user_manages' ) );
	$self_mine = array_values( array_filter( $self_open, static fn( array $notice ): bool => $self_notice === $notice['id'] ) );
	if ( 1 !== count( $self_mine ) || $self_reason !== $self_mine[0]['reason'] || 'Ada Away' !== $self_mine[0]['participantName'] ) {
		$fail( 'the Coordinator did not see the open notice with its reason as typed.' );
	}
	$self_listed = static fn(): array => array_column( \CLM\OverseerSuite\Domain\Assignment_Notices::open_for( array( \CLM\OverseerSuite\Domain\Assignment_Notices::class, 'current_user_manages' ) ), 'id' );
	// Someone else has the part now: the notice is hidden while that lasts...
	$wpdb->update( $self_assign_table, array( 'participant_id' => $self_ben ), array( 'id' => $self_assignment ) );
	if ( in_array( $self_notice, $self_listed(), true ) ) {
		$fail( 'a notice stayed listed after someone else was given the part.' );
	}
	// ...and shows again once the part goes back to the publisher.
	$wpdb->update( $self_assign_table, array( 'participant_id' => $self_ada ), array( 'id' => $self_assignment ) );
	if ( ! in_array( $self_notice, $self_listed(), true ) ) {
		$fail( 'a notice did not show again when the part went back to the publisher.' );
	}
	// Withdrawing and sending again reuses the notice's row instead of adding rows, under a
	// new id, so a scheduler's list from before can't mark it handled unseen.
	\CLM\OverseerSuite\Domain\Assignment_Notices::withdraw( $self_ada, $self_notice );
	$self_again    = \CLM\OverseerSuite\Domain\Assignment_Notices::send(
		$self_ada,
		array(
			'target' => 'meeting:' . $self_assignment,
			'reason' => '',
		)
	);
	$self_again_id = (string) ( $self_again['notices'][0]['id'] ?? '' );
	if (
		1 !== count( $self_again['notices'] )
		|| '' === $self_again_id
		|| $self_notice === $self_again_id
		|| '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $self_notices_table, $self_ada ) )
		|| null !== $wpdb->get_var( $wpdb->prepare( 'SELECT reason_encrypted FROM %i WHERE id = %s', $self_notices_table, $self_again_id ) )
		|| ! in_array( $self_again_id, $self_listed(), true )
	) {
		$fail( 'sending again after withdrawing did not reopen the notice\'s row under a new id with the new reason.' );
	}
	try {
		\CLM\OverseerSuite\Domain\Assignment_Notices::mark_handled( $self_notice, array( \CLM\OverseerSuite\Domain\Assignment_Notices::class, 'current_user_manages' ) );
		$fail( 'a scheduler\'s stale list marked a notice sent again handled.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $self_error ) {
		if ( 404 !== $self_error->status() ) {
			$fail( 'a stale Mark handled was refused with ' . $self_error->status() . ' instead of 404.' );
		}
	}
	$self_notice = $self_again_id;
	// A restore inserts rows again with their saved ids, unless another row still uses one.
	$self_restored = \CLM\OverseerSuite\Domain\Db::restored_ids( $self_assign_table, array( $self_assignment, 'clm-smoke-self-free-id' ) );
	if ( 'clm-smoke-self-free-id' !== $self_restored[1] || $self_assignment === $self_restored[0] || 1 !== preg_match( '/^[0-9a-f-]{36}$/', $self_restored[0] ) ) {
		$fail( 'restored rows did not get their saved ids back safely.' );
	}
	\CLM\OverseerSuite\Domain\Assignment_Notices::mark_handled( $self_notice, array( \CLM\OverseerSuite\Domain\Assignment_Notices::class, 'current_user_manages' ) );
	if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT handled_at FROM %i WHERE id = %s', $self_notices_table, $self_notice ) ) ) {
		$fail( 'marking a notice handled did not record it.' );
	}
	if ( in_array( $self_notice, $self_listed(), true ) ) {
		$fail( 'a handled notice was still listed for the schedulers.' );
	}
	// A notice for the talk follows the talk to its new date.
	$self_talk_sent   = \CLM\OverseerSuite\Domain\Assignment_Notices::send(
		$self_ada,
		array(
			'target' => 'talk:' . $self_talk . ':chairman',
			'reason' => '',
		)
	);
	$self_talk_notice = '';
	foreach ( $self_talk_sent['notices'] as $self_own_notice ) {
		if ( 'talk:' . $self_talk . ':chairman' === $self_own_notice['target'] ) {
			$self_talk_notice = (string) $self_own_notice['id'];
		}
	}
	// Moved the way WordPress and the phones move a talk, three weeks on, clear of the other
	// sections' talks. A new date rechecks the chairman: Ada must be an approved elder.
	$wpdb->update(
		$self_people_table,
		array(
			'is_elder'                    => 1,
			'is_approved_sunday_chairman' => 1,
		),
		array( 'id' => $self_ada )
	);
	$self_later_sunday = ( new DateTimeImmutable( $self_sunday ) )->modify( '+21 days' )->format( 'Y-m-d' );
	\CLM\OverseerSuite\Domain\Public_Talks::update( $self_talk, array( 'date' => $self_later_sunday ) );
	if (
		'' === $self_talk_notice
		|| $self_later_sunday !== $wpdb->get_var( $wpdb->prepare( 'SELECT date FROM %i WHERE id = %s', $self_talks_table, $self_talk ) )
		|| $self_later_sunday !== $wpdb->get_var( $wpdb->prepare( 'SELECT occurrence_date FROM %i WHERE id = %s', $self_notices_table, $self_talk_notice ) )
	) {
		$fail( 'a talk notice did not move to the talk\'s new date.' );
	}
	// Notices go 30 days after the part: one 29 days after its part stays, and so does the upcoming talk notice.
	$self_notice_ids = static fn(): array => array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE participant_id = %s', $self_notices_table, $self_ada ) ) );
	$wpdb->update( $self_notices_table, array( 'occurrence_date' => current_datetime()->modify( '-29 days' )->format( 'Y-m-d' ) ), array( 'id' => $self_notice ) );
	\CLM\OverseerSuite\Domain\Assignment_Notices::purge_retention();
	$self_kept = $self_notice_ids();
	if ( ! in_array( $self_notice, $self_kept, true ) || ! in_array( $self_talk_notice, $self_kept, true ) ) {
		$fail( 'a notice was removed before 30 days after its part.' );
	}
	$wpdb->update( $self_notices_table, array( 'occurrence_date' => current_datetime()->modify( '-31 days' )->format( 'Y-m-d' ) ), array( 'id' => $self_notice ) );
	\CLM\OverseerSuite\Domain\Assignment_Notices::purge_retention();
	$self_kept = $self_notice_ids();
	if ( in_array( $self_notice, $self_kept, true ) ) {
		$fail( 'an old notice was not removed with its reason.' );
	}
	if ( ! in_array( $self_talk_notice, $self_kept, true ) ) {
		$fail( 'the retention cleanup removed an upcoming notice.' );
	}
} catch ( \Throwable $self_error ) {
	$fail( 'away dates and notices failed against the real database: ' . $self_error->getMessage() );
} finally {
	wp_set_current_user( $previous_user );
	$wpdb->delete( $self_notices_table, array( 'participant_id' => $self_ada ) );
	$wpdb->delete( $self_notices_table, array( 'participant_id' => $self_ben ) );
	$wpdb->delete( $self_talks_table, array( 'id' => $self_talk ) );
	$wpdb->delete( $self_assign_table, array( 'id' => $self_assignment ) );
	$wpdb->delete( $self_parts_table, array( 'id' => $self_part ) );
	$wpdb->delete( $self_weeks_table, array( 'id' => $self_week ) );
	foreach ( array( $self_ada, $self_ben ) as $self_person ) {
		$wpdb->delete( $self_people_table, array( 'id' => $self_person ) );
	}
	$wpdb->delete( $self_scope_table, array( 'user_id' => $self_user ), array( '%d' ) );
	$wpdb->delete( $self_groups_table, array( 'id' => $self_group ), array( '%d' ) );
	if ( $self_user > 0 ) {
		wp_delete_user( $self_user );
	}
}

// Schedules that stay a draft until they are published (schema 1.0.89), against the real
// database: a new site has no published month, a name chosen by hand in all four schedules
// waits (its row says so, nobody is told, a publisher's phone does not get it), Publish refuses
// a draft that changed since it was opened, and otherwise shows the names, marks the month and
// tells each person once. After that a change by hand goes out at once. The upgrade counts the
// months that already have names as published, and leaves them alone the next time.
$draft_groups_table  = Installer::table( 'groups' );
$draft_people_table  = Installer::table( 'participants' );
$draft_scope_table   = Installer::table( 'overseer_groups' );
$draft_weeks_table   = Installer::table( 'meeting_weeks' );
$draft_parts_table   = Installer::table( 'meeting_parts' );
$draft_assign_table  = Installer::table( 'assignments' );
$draft_support_table = Installer::table( 'support_assignments' );
$draft_service_table = Installer::table( 'service_schedule_assignments' );
$draft_talks_table   = Installer::table( 'public_talks' );
$draft_months_table  = Installer::table( 'schedule_publications' );
$draft_now           = gmdate( 'Y-m-d H:i:s' );
$draft_reader        = 'clm-smoke-draft-reader';
$draft_other         = 'clm-smoke-draft-other';
$draft_sound         = 'clm-smoke-draft-sound';
$draft_chair         = 'clm-smoke-draft-chair';
$draft_people        = array(
	$draft_reader => array( 'Drew', 'Draftreader' ),
	$draft_other  => array( 'Odd', 'Draftother' ),
	$draft_sound  => array( 'Sol', 'Draftsound' ),
	$draft_chair  => array( 'Cal', 'Draftchair' ),
);
$draft_week          = 'clm-smoke-draft-week';
$draft_part          = 'clm-smoke-draft-part';
$draft_kinds         = array( 'midweek', 'publicTalks', 'service', 'support' );
$draft_month         = '';
$draft_talk          = '';
$draft_group         = 0;
$draft_user          = 0;
$wpdb->insert(
	$draft_groups_table,
	array(
		'public_id'     => 'clm-smoke-draft-group',
		'label'         => 'Smoke draft group',
		'display_order' => 994,
		'active'        => 1,
		'created_at'    => $draft_now,
		'updated_at'    => $draft_now,
	)
);
$draft_group = (int) $wpdb->insert_id;
$draft_user  = wp_insert_user(
	array(
		'user_login' => 'clm-smoke-draft-coordinator',
		'user_pass'  => wp_generate_password( 32, true, true ),
		'user_email' => 'clm-smoke-draft-coordinator@example.invalid',
		'role'       => Capabilities::ROLE_COORDINATOR,
	)
);
if ( $draft_group <= 0 || ! is_int( $draft_user ) ) {
	$fail( 'the schedule draft fixtures could not be created.' );
}
$previous_user    = get_current_user_id();
$draft_device     = new ReflectionProperty( Mobile::class, 'device' );
$draft_device_was = $draft_device->getValue();
try {
	if ( '0' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $draft_months_table ) ) ) {
		$fail( 'a schedule month of a new site counted as published before anybody published it.' );
	}
	if ( ! Access::persist_exact_user_access_state( $draft_user, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
		$fail( 'the schedule draft Coordinator could not be prepared.' );
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $draft_groups_table ) ) as $scope_group ) {
		$wpdb->insert(
			$draft_scope_table,
			array(
				'user_id'     => $draft_user,
				'group_id'    => (int) $scope_group,
				'assigned_at' => $draft_now,
				'created_at'  => $draft_now,
			)
		);
	}
	clean_user_cache( $draft_user );
	wp_set_current_user( $draft_user );
	$draft_role = (string) array_key_first( \CLM\OverseerSuite\Domain\Support_Roles::enabled() );
	if ( '' === $draft_role ) {
		$fail( 'no support role is enabled, so a support draft cannot be exercised.' );
	}
	$draft_approvals = array(
		'is_elder'                    => 1,
		'is_approved_bible_reading'   => 1,
		'is_approved_sunday_chairman' => 1,
		(string) ( \CLM\OverseerSuite\Domain\Support_Roles::definition( $draft_role )['approvalField'] ?? '' ) => 1,
	);
	foreach ( $draft_people as $draft_person => [ $draft_first, $draft_last ] ) {
		if ( 1 !== $wpdb->insert(
			$draft_people_table,
			array(
				'id'         => $draft_person,
				'group_id'   => $draft_group,
				'first_name' => $draft_first,
				'last_name'  => $draft_last,
				'gender'     => 'M',
				'active'     => 1,
				'created_at' => $draft_now,
				'updated_at' => $draft_now,
			) + $draft_approvals
		) ) {
			$fail( 'a brother for the schedule drafts could not be created: ' . clm_overseer_smoke_db_error( $wpdb ) );
		}
	}
	// A week seven weeks ahead, with a Bible reading.
	$draft_sunday = current_datetime()->modify( 'next ' . (string) \CLM\OverseerSuite\Domain\Congregation_Profile::values()['weekendMeetingDay'] )->modify( '+7 weeks' )->format( 'Y-m-d' );
	$draft_monday = new DateTimeImmutable( $draft_sunday . ' monday this week' );
	$draft_end    = $draft_monday->modify( '+6 days' );
	$draft_month  = \CLM\OverseerSuite\Domain\Schedule_Drafts::month_of( $draft_sunday );
	if (
		1 !== $wpdb->insert(
			$draft_weeks_table,
			array(
				'id'            => $draft_week,
				'week_date'     => strtoupper( $draft_monday->format( 'F j' ) ) . '-'
					. ( $draft_monday->format( 'n' ) === $draft_end->format( 'n' ) ? $draft_end->format( 'j' ) : strtoupper( $draft_end->format( 'F j' ) ) ),
				'bible_reading' => '',
				'month'         => (int) $draft_monday->format( 'n' ),
				'year'          => (int) $draft_monday->format( 'Y' ),
				'created_at'    => $draft_now,
				'updated_at'    => $draft_now,
			)
		)
		|| 1 !== $wpdb->insert(
			$draft_parts_table,
			array(
				'id'              => $draft_part,
				'meeting_week_id' => $draft_week,
				'section'         => 'treasures',
				'part_number'     => 3,
				'title'           => 'Bible Reading',
				'part_type'       => 'bibleReading',
				'created_at'      => $draft_now,
				'updated_at'      => $draft_now,
			)
		)
	) {
		$fail( 'the schedule draft week could not be created: ' . clm_overseer_smoke_db_error( $wpdb ) );
	}
	\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();

	$draft_give = static fn( string $participant_id ): ?array => \CLM\OverseerSuite\Domain\Schedule::set_assignment_slot(
		array(
			'meetingPartId' => $draft_part,
			'role'          => 'student',
			'participantId' => $participant_id,
		)
	);
	// The marks on the rows: one name in each of the first three, and the talk's roles.
	$draft_marks_are = static function ( string $midweek, string $support, string $service, string $talk, string $why ) use ( $wpdb, $draft_assign_table, $draft_support_table, $draft_service_table, $draft_talks_table, $draft_part, $draft_week, $draft_reader, $draft_sunday, $fail ): void {
		// get_col() answers null for an empty value.
		$marks = array_map(
			'strval',
			array_merge(
				$wpdb->get_col( $wpdb->prepare( 'SELECT is_draft FROM %i WHERE meeting_part_id = %s', $draft_assign_table, $draft_part ) ),
				$wpdb->get_col( $wpdb->prepare( 'SELECT is_draft FROM %i WHERE meeting_week_id = %s', $draft_support_table, $draft_week ) ),
				$wpdb->get_col( $wpdb->prepare( 'SELECT is_draft FROM %i WHERE participant_id = %s', $draft_service_table, $draft_reader ) ),
				$wpdb->get_col( $wpdb->prepare( 'SELECT draft_roles FROM %i WHERE date = %s', $draft_talks_table, $draft_sunday ) )
			)
		);
		if ( array( $midweek, $support, $service, $talk ) !== $marks ) {
			$fail( $why . ': ' . wp_json_encode( $marks ) );
		}
	};
	// What the reader, the other reader, the brother at the sound and the chairman were told, in this order.
	$draft_inboxes_are = static function ( array $expected, string $why ) use ( $draft_people, $fail ): void {
		$inboxes = array_map( 'clm_overseer_smoke_inbox_kinds', array_keys( $draft_people ) );
		if ( $inboxes !== $expected ) {
			$fail( $why . ': ' . wp_json_encode( $inboxes ) );
		}
	};
	$draft_refused     = static function ( string $kind, string $token, string $code ) use ( $draft_month, $fail ): void {
		try {
			\CLM\OverseerSuite\Domain\Schedule_Drafts::publish(
				array(
					'kind'          => $kind,
					'month'         => $draft_month,
					'expectedToken' => $token,
				)
			);
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $refusal ) {
			if ( $code !== $refusal->error_code() ) {
				$fail( 'publishing answered ' . $refusal->error_code() . ' instead of ' . $code . '.' );
			}
			return;
		}
		$fail( 'publishing allowed what it must refuse (' . $code . ').' );
	};
	// Which of these names a publisher's phone gets, on the schedule and in its own list, and for which schedules it hears that the month is not published.
	$draft_seen = static function () use ( $draft_device, $draft_people, $draft_reader, $draft_monday, $draft_end, $draft_month ): array {
		$draft_device->setValue(
			null,
			array(
				'id'             => 'clm-smoke-draft-device',
				'mode'           => 'participant',
				'scopes'         => 'schedule:read assignments:self',
				'participant_id' => $draft_reader,
				'wp_user_id'     => null,
			)
		);
		$from     = $draft_monday->format( 'Y-m-d' );
		$to       = $draft_end->format( 'Y-m-d' );
		$schedule = Mobile::schedule( $from, $to, null, null, null, '1' );
		$text     = (string) wp_json_encode( array( $schedule, Mobile::self_assignments( $from, $to ) ) );
		$names    = array( 'Vic Draftvisitor' => 'Draftvisitor' ) + array_map( static fn( array $name ): string => $name[1], $draft_people );
		return array(
			'names'       => array_values( array_filter( $names, static fn( string $name ): bool => str_contains( $text, $name ) ) ),
			'unpublished' => array_keys( array_filter( $schedule['unpublishedMonths'], static fn( array $months ): bool => in_array( $draft_month, $months, true ) ) ),
		);
	};

	if ( null === $draft_give( $draft_reader ) ) {
		$fail( 'the Bible reading of the draft week could not be given.' );
	}
	\CLM\OverseerSuite\Domain\Support_Roster::set(
		array(
			'meetingWeekId' => $draft_week,
			'role'          => $draft_role,
			'participantId' => $draft_sound,
		)
	);
	\CLM\OverseerSuite\Domain\Service_Schedule::put(
		array(
			'kind'            => \CLM\OverseerSuite\Domain\Service_Schedule::WEEKDAY_GROUP_LEAD,
			'date'            => $draft_monday->format( 'Y-m-d' ),
			'groupId'         => $draft_group,
			'participantId'   => $draft_reader,
			'expectedVersion' => 0,
		)
	);
	$draft_talk = (string) \CLM\OverseerSuite\Domain\Public_Talks::create(
		array(
			'date'                  => $draft_sunday,
			'title'                 => 'Smoke draft talk',
			'isLocal'               => false,
			'speakerName'           => 'Vic Draftvisitor',
			'speakerCongregation'   => 'Hollybank',
			'chairmanParticipantId' => $draft_chair,
		)
	)['id'];
	$draft_marks_are( '1', '1', '1', 'speaker,chairman', 'a name chosen by hand in a month that is not published does not wait' );
	$draft_inboxes_are( array( array(), array(), array(), array() ), 'somebody was told of a part that is not published yet' );
	$draft_hidden = $draft_seen();
	if ( array() !== $draft_hidden['names'] || array() !== array_diff( $draft_kinds, $draft_hidden['unpublished'] ) ) {
		$fail( 'a publisher\'s phone got names that wait, or did not hear that the month is not published: ' . wp_json_encode( $draft_hidden ) );
	}
	if ( true !== ( \CLM\OverseerSuite\Domain\Schedule::week( $draft_week )['parts'][0]['assignments'][0]['draft'] ?? null ) ) {
		$fail( 'the console did not mark the name that waits.' );
	}

	// Somebody else gets the reading after the draft was opened: he waits too, and what was opened is not published.
	$draft_opened = (string) \CLM\OverseerSuite\Domain\Schedule_Drafts::detail( 'midweek', $draft_month )['stateToken'];
	$draft_give( $draft_other );
	$draft_refused( 'midweek', $draft_opened, 'draft_changed' );
	$draft_marks_are( '1', '1', '1', 'speaker,chairman', 'a changed draft or a refused Publish showed a name' );
	$draft_inboxes_are( array( array(), array(), array(), array() ), 'a changed draft or a refused Publish told somebody' );

	// Nobody has a phone here, so everyone who is told finds it in the inbox alone.
	foreach ( array(
		'midweek'     => array( 1, 1 ),
		'support'     => array( 1, 1 ),
		'service'     => array( 1, 1 ),
		'publicTalks' => array( 2, 1 ), // Nobody can tell the visiting speaker.
	) as $draft_kind => [ $draft_count, $draft_heads ] ) {
		$draft_before = \CLM\OverseerSuite\Domain\Schedule_Drafts::detail( $draft_kind, $draft_month );
		$draft_after  = \CLM\OverseerSuite\Domain\Schedule_Drafts::publish(
			array(
				'kind'          => $draft_kind,
				'month'         => $draft_month,
				'expectedToken' => $draft_before['stateToken'],
			)
		);
		if (
			array( $draft_count, false, $draft_heads, $draft_heads ) !== array( $draft_before['waiting'], $draft_before['published'], $draft_before['people'], $draft_before['withoutApp'] )
			|| array( 0, true, 0 ) !== array( $draft_after['waiting'], $draft_after['published'], $draft_after['told'] )
		) {
			$fail( sprintf( 'the draft of the %s schedule was not published as it was shown.', $draft_kind ) );
		}
		$draft_refused( $draft_kind, (string) $draft_after['stateToken'], 'nothing_to_publish' );
	}
	$draft_told_of = array( 'assignment_assigned' );
	$draft_marks_are( '0', '0', '0', '', 'Publish left a name waiting' );
	$draft_inboxes_are( array( $draft_told_of, $draft_told_of, $draft_told_of, $draft_told_of ), 'Publish did not tell each person once' );
	$draft_visible = $draft_seen();
	if ( 5 !== count( $draft_visible['names'] ) || array() !== array_intersect( $draft_kinds, $draft_visible['unpublished'] ) ) {
		$fail( 'a publisher\'s phone did not get the published names: ' . wp_json_encode( $draft_visible ) );
	}
	$draft_months = static fn(): array => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT kind,published_at,published_by FROM %i WHERE month = %s AND published_at IS NOT NULL ORDER BY BINARY kind', $draft_months_table, $draft_month ), ARRAY_A );
	$draft_marked = $draft_months();
	if ( array_column( $draft_marked, 'kind' ) !== $draft_kinds || array_values( array_unique( array_column( $draft_marked, 'published_by' ) ) ) !== array( (string) $draft_user ) ) {
		$fail( 'Publish did not mark the month in each schedule: ' . wp_json_encode( $draft_marked ) );
	}
	// In a published month a change by hand goes out at once.
	$draft_give( $draft_reader );
	$draft_marks_are( '0', '0', '0', '', 'a change by hand in a published month waited' );
	$draft_inboxes_are( array( array( 'assignment_assigned', 'assignment_assigned' ), array( 'assignment_assigned', 'assignment_removed' ), $draft_told_of, $draft_told_of ), 'a change by hand in a published month did not tell both brothers' );

	// The upgrade of a site from before the drafts, twice.
	wp_set_current_user( $previous_user );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $draft_months_table ) );
	foreach ( array( 'first', 'second' ) as $draft_run ) {
		update_option( Installer::DB_VERSION_OPTION, '1.0.88', false );
		if ( ! Installer::maybe_upgrade() || Installer::SCHEMA_VERSION !== clm_overseer_smoke_schema_version() ) {
			$fail( 'the upgrade that publishes the months with names was deferred (' . $draft_run . ' run).' );
		}
		$draft_kept = $draft_months();
		if ( array_column( $draft_kept, 'kind' ) !== $draft_kinds || array( null ) !== array_values( array_unique( array_column( $draft_kept, 'published_by' ), SORT_REGULAR ) ) ) {
			$fail( 'the upgrade did not count the months with names as published (' . $draft_run . ' run): ' . wp_json_encode( $draft_kept ) );
		}
		if ( 'second' === $draft_run && array( '2026-01-01 00:00:00' ) !== array_values( array_unique( array_column( $draft_kept, 'published_at' ) ) ) ) {
			$fail( 'a repeated upgrade published the months again.' );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET published_at = %s', $draft_months_table, '2026-01-01 00:00:00' ) );
	}
	$draft_marks_are( '0', '0', '0', '', 'the upgrade hid names that everybody saw' );

	// "Talk by chairman" in the ministry: the name follows the chairman of the week.
	wp_set_current_user( $draft_user );
	foreach ( array(
		$draft_part . '-chair' => array( 'treasures', 1, 'Chairman', 'chairman' ),
		$draft_part . '-talk'  => array( 'ministry', 8, 'Making Disciples', 'makingDisciples' ),
	) as $chair_part => [ $chair_section, $chair_number, $chair_title, $chair_type ] ) {
		$wpdb->insert(
			$draft_parts_table,
			array(
				'id'                 => $chair_part,
				'meeting_week_id'    => $draft_week,
				'section'            => $chair_section,
				'part_number'        => $chair_number,
				'title'              => $chair_title,
				'part_type'          => $chair_type,
				'requires_assistant' => (int) ( 'makingDisciples' === $chair_type ),
				'created_at'         => $draft_now,
				'updated_at'         => $draft_now,
			)
		);
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_approved_chairman = 1, rating = 5 WHERE group_id = %d', $draft_people_table, $draft_group ) );
	$chair_talk_is = static function ( array $expected, string $why ) use ( $wpdb, $draft_assign_table, $draft_parts_table, $draft_part, $fail ): void {
		$found = $wpdb->get_row( $wpdb->prepare( 'SELECT p.part_type, a.role, a.participant_id FROM %i p LEFT JOIN %i a ON a.meeting_part_id = p.id WHERE p.id = %s', $draft_parts_table, $draft_assign_table, $draft_part . '-talk' ), ARRAY_N );
		if ( $expected !== $found ) {
			$fail( $why . ': ' . wp_json_encode( $found ) );
		}
	};
	$chair_give    = static fn( string $participant_id ): ?array => \CLM\OverseerSuite\Domain\Schedule::set_assignment_slot(
		array(
			'meetingPartId' => $draft_part . '-chair',
			'role'          => 'chairman',
			'participantId' => $participant_id,
		)
	);
	$chair_give( $draft_chair );
	$chair_talk_is( array( 'makingDisciples', null, null ), 'a student part followed the chairman' );
	\CLM\OverseerSuite\Domain\Schedule::update_part(
		$draft_part . '-talk',
		array(
			'partType'          => 'chairmanTalk',
			'requiresAssistant' => false,
		)
	);
	$chair_talk_is( array( 'chairmanTalk', 'chairman', $draft_chair ), 'a talk by the chairman did not get his name' );
	$chair_give( $draft_other );
	$chair_talk_is( array( 'chairmanTalk', 'chairman', $draft_other ), 'the talk by the chairman did not follow another chairman' );
} catch ( \Throwable $draft_error ) {
	$fail( 'schedule drafts failed against the real database: ' . $draft_error->getMessage() );
} finally {
	$draft_device->setValue( null, $draft_device_was );
	update_option( Installer::DB_VERSION_OPTION, Installer::SCHEMA_VERSION, false );
	wp_set_current_user( $previous_user );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $draft_months_table ) );
	if ( '' !== $draft_talk ) {
		$wpdb->delete( $draft_talks_table, array( 'id' => $draft_talk ) );
	}
	$wpdb->delete( $draft_service_table, array( 'participant_id' => $draft_reader ) );
	$wpdb->delete( $draft_support_table, array( 'meeting_week_id' => $draft_week ) );
	foreach ( array( '', '-chair', '-talk' ) as $draft_suffix ) {
		$wpdb->delete( $draft_assign_table, array( 'meeting_part_id' => $draft_part . $draft_suffix ) );
		$wpdb->delete( $draft_parts_table, array( 'id' => $draft_part . $draft_suffix ) );
	}
	$wpdb->delete( $draft_weeks_table, array( 'id' => $draft_week ) );
	// The first name of a month saves an empty version of it.
	foreach ( array( 'support_revisions', 'service_schedule_revisions' ) as $draft_revisions ) {
		$wpdb->delete( Installer::table( $draft_revisions ), array( 'created_by' => $draft_user ), array( '%d' ) );
	}
	foreach ( array_keys( $draft_people ) as $draft_person ) {
		$wpdb->delete( Installer::table( 'notifications' ), array( 'recipient_participant_id' => $draft_person ), array( '%s' ) );
		$wpdb->delete( $draft_people_table, array( 'id' => $draft_person ) );
	}
	$wpdb->delete( $draft_scope_table, array( 'user_id' => $draft_user ), array( '%d' ) );
	$wpdb->delete( $draft_groups_table, array( 'id' => $draft_group ), array( '%d' ) );
	\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
	if ( $draft_user > 0 ) {
		wp_delete_user( $draft_user );
	}
}

// The secretary's field-service report sheets against the real database: the
// group-label and appointment-marker queries, and the Field service read that
// feeds the PDF, for one group and for every group the account may report on.
$sheet_groups_table  = Installer::table( 'groups' );
$sheet_people_table  = Installer::table( 'participants' );
$sheet_scope_table   = Installer::table( 'overseer_groups' );
$sheet_reports_table = Installer::table( 'field_service_reports' );
$sheet_now           = gmdate( 'Y-m-d H:i:s' );
$sheet_people        = array( 'clm-smoke-sheet-elder', 'clm-smoke-sheet-ms', 'clm-smoke-sheet-pioneer' );
$sheet_group         = 0;
$sheet_user          = 0;
$wpdb->insert(
	$sheet_groups_table,
	array(
		'public_id'     => 'clm-smoke-sheet-group',
		'label'         => 'Smoke sheet group',
		'display_order' => 997,
		'active'        => 1,
		'created_at'    => $sheet_now,
		'updated_at'    => $sheet_now,
	)
);
$sheet_group = (int) $wpdb->insert_id;
$sheet_user  = wp_insert_user(
	array(
		'user_login' => 'clm-smoke-sheet-coordinator',
		'user_pass'  => wp_generate_password( 32, true, true ),
		'user_email' => 'clm-smoke-sheet-coordinator@example.invalid',
		'role'       => Capabilities::ROLE_COORDINATOR,
	)
);
if ( $sheet_group <= 0 || ! is_int( $sheet_user ) ) {
	$fail( 'the report-sheet fixtures could not be created.' );
}
$previous_user = get_current_user_id();
try {
	if ( ! Access::persist_exact_user_access_state( $sheet_user, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
		$fail( 'the report-sheet Coordinator could not be prepared.' );
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $sheet_groups_table ) ) as $sheet_scope_group ) {
		$wpdb->insert(
			$sheet_scope_table,
			array(
				'user_id'     => $sheet_user,
				'group_id'    => (int) $sheet_scope_group,
				'assigned_at' => $sheet_now,
				'created_at'  => $sheet_now,
			)
		);
	}
	foreach (
		array(
			$sheet_people[0] => array( 'Ezra', 'Elder', array( 'is_elder' => 1 ) ),
			$sheet_people[1] => array( 'Mo', 'Servant', array( 'is_ministerial_servant' => 1 ) ),
			$sheet_people[2] => array( 'Pia', 'Pioneer', array( 'pioneer_status' => 'regular' ) ),
		) as $sheet_person => [ $sheet_first, $sheet_last, $sheet_flags ]
	) {
		$wpdb->insert(
			$sheet_people_table,
			array(
				'id'         => $sheet_person,
				'group_id'   => $sheet_group,
				'first_name' => $sheet_first,
				'last_name'  => $sheet_last,
				'gender'     => 'M',
				'active'     => 1,
				'created_at' => $sheet_now,
				'updated_at' => $sheet_now,
			) + $sheet_flags
		);
	}
	clean_user_cache( $sheet_user );
	wp_set_current_user( $sheet_user );
	$sheet_month = (int) current_datetime()->format( 'n' );
	$sheet_year  = (int) current_datetime()->format( 'Y' );
	// Two saved reports (one with a private remark); the Servant has none yet.
	\CLM\OverseerSuite\Domain\Field_Service::put(
		$sheet_month,
		$sheet_year,
		array(
			array(
				'participantId' => $sheet_people[0],
				'groupId'       => $sheet_group,
				'ministry'      => true,
				'bibleStudies'  => 2,
				'hours'         => null,
				'pioneerAux'    => false,
				'remarks'       => '11hrs LDC',
				'clear'         => false,
			),
			array(
				'participantId' => $sheet_people[2],
				'groupId'       => $sheet_group,
				'ministry'      => true,
				'bibleStudies'  => 0,
				'hours'         => 30.5,
				'pioneerAux'    => false,
				'remarks'       => '',
				'clear'         => false,
			),
		),
		true
	);
	$sheet_one = \CLM\OverseerSuite\Field_Service_Sheet_Export::build( $sheet_month, $sheet_year, $sheet_group, true );
	if ( ! str_starts_with( $sheet_one['bytes'], '%PDF-' ) || strlen( $sheet_one['bytes'] ) < 2000 || 3 !== $sheet_one['count'] ) {
		$fail( 'the one-group report PDF was not produced from the real database.' );
	}
	if ( sprintf( 'clm-field-service-%04d-%02d-smoke-sheet-group.pdf', $sheet_year, $sheet_month ) !== $sheet_one['filename'] ) {
		$fail( 'the one-group report PDF has an unexpected file name.' );
	}
	$sheet_all = \CLM\OverseerSuite\Field_Service_Sheet_Export::build( $sheet_month, $sheet_year, null, true );
	if ( ! str_starts_with( $sheet_all['bytes'], '%PDF-' ) || $sheet_all['count'] < 3 || sprintf( 'clm-field-service-%04d-%02d-all-groups.pdf', $sheet_year, $sheet_month ) !== $sheet_all['filename'] ) {
		$fail( 'the all-groups report PDF was not produced from the real database.' );
	}
	if ( strlen( $sheet_all['bytes'] ) < strlen( $sheet_one['bytes'] ) ) {
		$fail( 'the all-groups report PDF is smaller than one group, so groups were left out.' );
	}
	// Batched saves against the real database: put() reads, changes, inserts,
	// deletes and audits each batch with one statement of each kind, and the
	// unit tests only imitate those statements. Here a stored report is changed
	// in place, an unchanged one is left alone, one is cleared and added again
	// in the same save, and every audit row is read back.
	$sheet_audit_table = Installer::table( 'audit_log' );
	$sheet_row         = static fn( string $sheet_person ): ?array => clm_overseer_smoke_field_service_report( $wpdb, $sheet_reports_table, $sheet_person, $sheet_month, $sheet_year );
	$sheet_remark      = static function ( array $sheet_stored ): string {
		$sheet_private = \CLM\OverseerSuite\Domain\Security::decrypt_json( (string) $sheet_stored['private_payload_encrypted'], 'field_service.private', (string) $sheet_stored['id'], (int) $sheet_stored['group_id'] );
		return (string) ( $sheet_private['remarks'] ?? '' );
	};
	$sheet_audit_mark  = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', $sheet_audit_table ) );
	// The field-service audit rows written since a mark, oldest first, as "action object_id".
	$sheet_audits         = static function ( int $sheet_after ) use ( $wpdb, $sheet_audit_table ): array {
		$sheet_found = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id > %d AND action_name IN (%s,%s,%s) ORDER BY id ASC', $sheet_audit_table, $sheet_after, 'field_service.write', 'field_service.delete', 'field_service.batch_write' ),
			ARRAY_A
		);
		return is_array( $sheet_found ) ? $sheet_found : array();
	};
	$sheet_check_audit    = static function ( array $sheet_found, array $sheet_expected, int $sheet_saved, int $sheet_cleared, string $sheet_step ) use ( $fail, $sheet_group, $sheet_user, $sheet_month, $sheet_year ): void {
		$sheet_period = sprintf( '%04d-%02d', $sheet_year, $sheet_month );
		$sheet_listed = array();
		foreach ( $sheet_found as $sheet_event ) {
			$sheet_listed[] = $sheet_event['action_name'] . ' ' . $sheet_event['object_id'];
		}
		$sheet_expected[] = 'field_service.batch_write ' . hash( 'sha256', $sheet_period . '|' . $sheet_group );
		if ( $sheet_expected !== $sheet_listed ) {
			$fail( 'the audit rows of ' . $sheet_step . ' were ' . wp_json_encode( $sheet_listed ) . ' instead of ' . wp_json_encode( $sheet_expected ) . '.' );
		}
		if ( 1 !== count( array_unique( array_column( $sheet_found, 'request_id' ) ) ) || count( $sheet_found ) !== count( array_unique( array_column( $sheet_found, 'event_uuid' ) ) ) ) {
			$fail( 'the audit rows of ' . $sheet_step . ' do not share one request id or do not each have their own event id.' );
		}
		foreach ( $sheet_found as $sheet_event ) {
			$sheet_meta  = null === $sheet_event['metadata'] ? null : json_decode( (string) $sheet_event['metadata'], true );
			$sheet_batch = 'field_service.batch_write' === $sheet_event['action_name'];
			if ( (int) $sheet_event['actor_user_id'] !== $sheet_user || 'success' !== $sheet_event['outcome'] || ( $sheet_batch ? 'field_service_collection' : 'field_service_report' ) !== $sheet_event['object_type'] ) {
				$fail( 'an audit row of ' . $sheet_step . ' has the wrong actor, outcome or object type.' );
			}
			if ( $sheet_batch ) {
				$sheet_counts = array(
					'groups'  => array( $sheet_group ),
					'saved'   => $sheet_saved,
					'cleared' => $sheet_cleared,
				);
				if ( null !== $sheet_event['actor_group_id'] || $sheet_counts !== $sheet_meta ) {
					$fail( 'the batch audit row of ' . $sheet_step . ' does not record its group and counts.' );
				}
				continue;
			}
			if ( (int) $sheet_event['actor_group_id'] !== $sheet_group ) {
				$fail( 'a report audit row of ' . $sheet_step . ' does not carry the report group.' );
			}
			if ( 'field_service.write' === $sheet_event['action_name'] ? array( 'period' => $sheet_period ) !== $sheet_meta : null !== $sheet_meta ) {
				$fail( 'a report audit row of ' . $sheet_step . ' has unexpected details.' );
			}
		}
	};
	$sheet_elder_before   = $sheet_row( $sheet_people[0] );
	$sheet_pioneer_before = $sheet_row( $sheet_people[2] );
	if ( null === $sheet_elder_before || null === $sheet_pioneer_before || null !== $sheet_row( $sheet_people[1] ) ) {
		$fail( 'the first field-service save did not store exactly the two reports sent.' );
	}
	if ( null !== $sheet_elder_before['hours'] || '30.50' !== (string) $sheet_pioneer_before['hours'] || null !== $sheet_elder_before['remarks'] || '11hrs LDC' !== $sheet_remark( $sheet_elder_before ) || '' !== $sheet_remark( $sheet_pioneer_before ) ) {
		$fail( 'the first field-service save stored unexpected hours or remarks.' );
	}

	// Save 1: change a stored report (hours empty to a value, new remark), send
	// an unchanged one again, and add then clear a third in the same save.
	$sheet_mark   = $sheet_audit_mark();
	$sheet_result = \CLM\OverseerSuite\Domain\Field_Service::put(
		$sheet_month,
		$sheet_year,
		array(
			array(
				'participantId' => $sheet_people[0],
				'groupId'       => $sheet_group,
				'ministry'      => true,
				'bibleStudies'  => 3,
				'hours'         => 12.25,
				'pioneerAux'    => false,
				'remarks'       => 'Changed remark',
				'clear'         => false,
			),
			array(
				'participantId' => $sheet_people[2],
				'groupId'       => $sheet_group,
				'ministry'      => true,
				'bibleStudies'  => 0,
				'hours'         => 30.5,
				'pioneerAux'    => false,
				'remarks'       => '',
				'clear'         => false,
			),
			array(
				'participantId' => $sheet_people[1],
				'groupId'       => $sheet_group,
				'ministry'      => true,
				'bibleStudies'  => 1,
				'hours'         => null,
				'pioneerAux'    => false,
				'remarks'       => 'Never stored',
				'clear'         => false,
			),
			array(
				'participantId' => $sheet_people[1],
				'clear'         => true,
			),
		),
		true
	);
	if ( array(
		'saved'   => 2,
		'cleared' => 1,
	) !== $sheet_result ) {
		$fail( 'a mixed field-service save answered ' . wp_json_encode( $sheet_result ) . '.' );
	}
	$sheet_elder_changed = $sheet_row( $sheet_people[0] );
	if (
		null === $sheet_elder_changed
		|| $sheet_elder_changed['id'] !== $sheet_elder_before['id']
		|| $sheet_elder_changed['created_at'] !== $sheet_elder_before['created_at']
		|| (int) $sheet_elder_changed['group_id'] !== $sheet_group
		|| '12.25' !== (string) $sheet_elder_changed['hours']
		|| 3 !== (int) $sheet_elder_changed['bible_studies']
		|| 1 !== (int) $sheet_elder_changed['ministry']
		|| 0 !== (int) $sheet_elder_changed['pioneer_aux']
		|| null !== $sheet_elder_changed['remarks']
		|| null !== $sheet_elder_changed['submitted_by_participant_id']
		|| 'Changed remark' !== $sheet_remark( $sheet_elder_changed )
	) {
		$fail( 'a changed field-service report was not updated in place with its new values.' );
	}
	if ( $sheet_row( $sheet_people[2] ) !== $sheet_pioneer_before ) {
		$fail( 'an unchanged field-service report was rewritten.' );
	}
	if ( null !== $sheet_row( $sheet_people[1] ) ) {
		$fail( 'a report added and cleared in the same save was stored.' );
	}
	$sheet_found = $sheet_audits( $sheet_mark );
	if ( 4 !== count( $sheet_found ) || $sheet_found[1]['object_id'] !== $sheet_found[2]['object_id'] || 36 !== strlen( (string) $sheet_found[1]['object_id'] ) ) {
		$fail( 'a mixed field-service save did not write one audit row per change and one for the batch.' );
	}
	$sheet_check_audit(
		$sheet_found,
		array(
			'field_service.write ' . $sheet_elder_before['id'],
			'field_service.write ' . $sheet_found[1]['object_id'],
			'field_service.delete ' . $sheet_found[1]['object_id'],
		),
		2,
		1,
		'a mixed save'
	);

	// Save 2: hours back to empty on one stored report while another row of the
	// same statement has hours, and a stored report cleared and added again.
	$sheet_mark   = $sheet_audit_mark();
	$sheet_result = \CLM\OverseerSuite\Domain\Field_Service::put(
		$sheet_month,
		$sheet_year,
		array(
			array(
				'participantId' => $sheet_people[0],
				'groupId'       => $sheet_group,
				'ministry'      => true,
				'bibleStudies'  => 3,
				'hours'         => null,
				'pioneerAux'    => false,
				'remarks'       => '',
				'clear'         => false,
			),
			array(
				'participantId' => $sheet_people[2],
				'clear'         => true,
			),
			array(
				'participantId' => $sheet_people[2],
				'groupId'       => $sheet_group,
				'ministry'      => true,
				'bibleStudies'  => 4,
				'hours'         => 5.75,
				'pioneerAux'    => false,
				'remarks'       => 'Back again',
				'clear'         => false,
			),
			array(
				'participantId' => $sheet_people[1],
				'groupId'       => $sheet_group,
				'ministry'      => false,
				'bibleStudies'  => 0,
				'hours'         => null,
				'pioneerAux'    => false,
				'remarks'       => '',
				'clear'         => false,
			),
		),
		true
	);
	if ( array(
		'saved'   => 3,
		'cleared' => 1,
	) !== $sheet_result ) {
		$fail( 'a clear-and-add-again field-service save answered ' . wp_json_encode( $sheet_result ) . '.' );
	}
	$sheet_elder_emptied = $sheet_row( $sheet_people[0] );
	$sheet_pioneer_again = $sheet_row( $sheet_people[2] );
	$sheet_servant_new   = $sheet_row( $sheet_people[1] );
	if ( null === $sheet_elder_emptied || $sheet_elder_emptied['id'] !== $sheet_elder_before['id'] || $sheet_elder_emptied['created_at'] !== $sheet_elder_before['created_at'] || null !== $sheet_elder_emptied['hours'] || 3 !== (int) $sheet_elder_emptied['bible_studies'] || '' !== $sheet_remark( $sheet_elder_emptied ) ) {
		$fail( 'a stored report\'s hours and remark were not emptied in place.' );
	}
	if (
		null === $sheet_pioneer_again
		|| $sheet_pioneer_again['id'] === $sheet_pioneer_before['id']
		|| '5.75' !== (string) $sheet_pioneer_again['hours']
		|| 4 !== (int) $sheet_pioneer_again['bible_studies']
		|| 'Back again' !== $sheet_remark( $sheet_pioneer_again )
		|| 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $sheet_reports_table, $sheet_people[2] ) )
	) {
		$fail( 'a report cleared and added again in one save was not stored once under a new id.' );
	}
	if ( null === $sheet_servant_new || 0 !== (int) $sheet_servant_new['ministry'] || null !== $sheet_servant_new['hours'] || (int) $sheet_servant_new['group_id'] !== $sheet_group || $sheet_servant_new['created_at'] !== $sheet_servant_new['updated_at'] ) {
		$fail( 'a new report saved beside changed ones was not stored as sent.' );
	}
	$sheet_check_audit(
		$sheet_audits( $sheet_mark ),
		array(
			'field_service.write ' . $sheet_elder_before['id'],
			'field_service.delete ' . $sheet_pioneer_before['id'],
			'field_service.write ' . $sheet_pioneer_again['id'],
			'field_service.write ' . $sheet_servant_new['id'],
		),
		3,
		1,
		'a clear-and-add-again save'
	);

	// Save 3: a refused item rolls the whole save back, audit rows included.
	$sheet_mark = $sheet_audit_mark();
	try {
		\CLM\OverseerSuite\Domain\Field_Service::put(
			$sheet_month,
			$sheet_year,
			array(
				array(
					'participantId' => $sheet_people[0],
					'clear'         => true,
				),
				array(
					'participantId' => $sheet_people[2],
					'groupId'       => $sheet_group,
					'ministry'      => true,
					'bibleStudies'  => 9,
					'hours'         => 1,
					'pioneerAux'    => false,
					'remarks'       => '',
					'clear'         => false,
				),
				array(
					'participantId' => 'clm-smoke-sheet-nobody',
					'clear'         => true,
				),
			),
			true
		);
		$fail( 'a field-service save naming an unknown publisher was accepted.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $sheet_refusal ) {
		if ( 'participant_not_found' !== $sheet_refusal->error_code() ) {
			$fail( 'a field-service save naming an unknown publisher answered ' . $sheet_refusal->error_code() . '.' );
		}
	}
	if ( $sheet_row( $sheet_people[0] ) !== $sheet_elder_emptied || $sheet_row( $sheet_people[2] ) !== $sheet_pioneer_again || array() !== $sheet_audits( $sheet_mark ) ) {
		$fail( 'a refused field-service save left a change or an audit row behind.' );
	}

	// Save 4: two stored reports cleared with one statement; a publisher with no
	// report is cleared too, which changes nothing and is not audited.
	$sheet_mark   = $sheet_audit_mark();
	$sheet_result = \CLM\OverseerSuite\Domain\Field_Service::put(
		$sheet_month,
		$sheet_year,
		array(
			array(
				'participantId' => $sheet_people[0],
				'clear'         => true,
			),
			array(
				'participantId' => $sheet_people[1],
				'clear'         => true,
			),
			array(
				'participantId' => $sheet_people[1],
				'clear'         => true,
			),
		),
		true
	);
	if ( array(
		'saved'   => 0,
		'cleared' => 2,
	) !== $sheet_result || null !== $sheet_row( $sheet_people[0] ) || null !== $sheet_row( $sheet_people[1] ) || $sheet_row( $sheet_people[2] ) !== $sheet_pioneer_again ) {
		$fail( 'clearing two field-service reports in one save did not remove exactly those two.' );
	}
	$sheet_check_audit(
		$sheet_audits( $sheet_mark ),
		array(
			'field_service.delete ' . $sheet_elder_before['id'],
			'field_service.delete ' . $sheet_servant_new['id'],
		),
		0,
		2,
		'a save that only clears'
	);

	try {
		\CLM\OverseerSuite\Field_Service_Sheet_Export::build( 13, $sheet_year, null, true );
		$fail( 'a report PDF was built for an invalid month.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $sheet_refusal ) {
		if ( 'invalid_period' !== $sheet_refusal->error_code() ) {
			$fail( 'an invalid report month answered ' . $sheet_refusal->error_code() . ' instead of invalid_period.' );
		}
	}
} catch ( \Throwable $sheet_error ) {
	$fail( 'the field-service report PDF failed against the real database: ' . $sheet_error->getMessage() );
} finally {
	wp_set_current_user( $previous_user );
	foreach ( $sheet_people as $sheet_person ) {
		$wpdb->delete( $sheet_reports_table, array( 'participant_id' => $sheet_person ) );
		$wpdb->delete( $sheet_people_table, array( 'id' => $sheet_person ) );
	}
	$wpdb->delete( $sheet_scope_table, array( 'user_id' => $sheet_user ), array( '%d' ) );
	$wpdb->delete( $sheet_groups_table, array( 'id' => $sheet_group ), array( '%d' ) );
	if ( $sheet_user > 0 ) {
		wp_delete_user( $sheet_user );
	}
}

// A full settings-page save against the real database. The page sends every
// field, including the default support roles, whose labels contain an em dash.
// The settings table has an ascii_bin key_id column beside its text columns,
// so wpdb treats the whole table as ASCII and refuses a raw query containing
// any other character. Every save of the page failed until settings were
// stored as ASCII-escaped JSON.
$settings_table      = Installer::table( 'settings' );
$settings_groups     = Installer::table( 'groups' );
$settings_scopes     = Installer::table( 'overseer_groups' );
$settings_keys       = array( 'supportRoles', 'territoryMapDefaultView', 'congregationName' );
$settings_now        = gmdate( 'Y-m-d H:i:s' );
$settings_before     = $wpdb->get_results(
	$wpdb->prepare( 'SELECT * FROM %i WHERE setting_key IN (%s,%s,%s)', $settings_table, $settings_keys[0], $settings_keys[1], $settings_keys[2] ),
	ARRAY_A
);
$settings_https      = $_SERVER['HTTPS'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
$settings_cookie     = (string) constant( 'LOGGED_IN_COOKIE' );
$settings_had_cookie = array_key_exists( $settings_cookie, $_COOKIE );
$settings_old_cookie = $settings_had_cookie ? $_COOKIE[ $settings_cookie ] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
$settings_group      = 0;
$settings_user       = 0;
$previous_user       = get_current_user_id();
// The publisher who reads the privacy notice below, and the notice the
// database already held, which the fixture overwrites and must put back.
$settings_notice_person = 'clm-smoke-notice-person';
$settings_notice_before = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE setting_key = %s', $settings_table, \CLM\OverseerSuite\Domain\Privacy_Notice::SETTING_KEY ),
	ARRAY_A
);

// Checked before the try block, so cleanup never deletes rows it cannot restore.
// get_results() returns an empty array on a database error, so check the error.
if ( ! is_array( $settings_before ) || '' !== clm_overseer_smoke_db_error( $wpdb ) ) {
	$fail( 'the settings rows could not be read before the save fixture.' );
}
try {
	$wpdb->insert(
		$settings_groups,
		array(
			'public_id'     => 'clm-smoke-settings-group',
			'label'         => 'Smoke settings group',
			'display_order' => 996,
			'active'        => 1,
			'created_at'    => $settings_now,
			'updated_at'    => $settings_now,
		)
	);
	$settings_group = (int) $wpdb->insert_id;
	$settings_new   = wp_insert_user(
		array(
			'user_login' => 'clm-smoke-settings-coordinator',
			'user_pass'  => wp_generate_password( 32, true, true ),
			'user_email' => 'clm-smoke-settings-coordinator@example.invalid',
			'role'       => Capabilities::ROLE_COORDINATOR,
		)
	);
	$settings_user  = is_int( $settings_new ) ? $settings_new : 0;
	if ( $settings_group <= 0 || $settings_user <= 0 ) {
		$fail( 'the settings-save fixtures could not be created.' );
	}
	if ( ! Access::persist_exact_user_access_state( $settings_user, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
		$fail( 'the settings-save Coordinator could not be prepared.' );
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $settings_groups ) ) as $settings_scope_group ) {
		$wpdb->insert(
			$settings_scopes,
			array(
				'user_id'     => $settings_user,
				'group_id'    => (int) $settings_scope_group,
				'assigned_at' => $settings_now,
				'created_at'  => $settings_now,
			)
		);
	}
	clean_user_cache( $settings_user );
	$_SERVER['HTTPS']            = 'on';
	$settings_expiry             = time() + HOUR_IN_SECONDS;
	$settings_token              = WP_Session_Tokens::get_instance( $settings_user )->create( $settings_expiry );
	$_COOKIE[ $settings_cookie ] = wp_generate_auth_cookie( $settings_user, $settings_expiry, 'logged_in', $settings_token );
	wp_set_current_user( $settings_user );
	\CLM\OverseerSuite\Domain\Congregation_Profile::reset();

	$settings_roles      = \CLM\OverseerSuite\Domain\Settings::get()['supportRoles'] ?? null;
	$settings_roles_json = wp_json_encode( $settings_roles, JSON_UNESCAPED_UNICODE );
	if ( ! is_array( $settings_roles ) || ! is_string( $settings_roles_json ) || 1 === preg_match( '/\A[\x00-\x7F]*\z/', $settings_roles_json ) ) {
		$fail( 'the default support roles no longer carry non-ASCII text, so the settings-save check would prove nothing.' );
	}
	$settings_input       = array(
		'supportRoles'            => $settings_roles,
		'territoryMapDefaultView' => array(
			'lat'  => -29.8255,
			'lng'  => 10.846,
			'zoom' => 13,
		),
		'congregationName'        => 'Smoke — Congrégation',
	);
	$settings_saved       = \CLM\OverseerSuite\Domain\Settings::put( $settings_input );
	$settings_saved_roles = $settings_saved['supportRoles'] ?? null;
	$settings_saved_view  = $settings_saved['territoryMapDefaultView'] ?? null;
	if ( $settings_roles !== $settings_saved_roles ) {
		$fail( 'the support roles read back changed after a settings save.' );
	}
	if ( 'Smoke — Congrégation' !== ( $settings_saved['congregationName'] ?? null ) ) {
		$fail( 'non-ASCII settings text did not read back unchanged after a save.' );
	}
	if ( $settings_input['territoryMapDefaultView'] !== $settings_saved_view ) {
		$fail( 'the territory map starting view did not read back after a settings save.' );
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT setting_value FROM %i WHERE setting_key IN (%s,%s,%s)', $settings_table, $settings_keys[0], $settings_keys[1], $settings_keys[2] ) ) as $settings_stored ) {
		if ( 1 !== preg_match( '/\A[\x00-\x7F]*\z/', (string) $settings_stored ) ) {
			$fail( 'a saved setting was stored with non-ASCII bytes.' );
		}
	}

	// A CSV publisher import with an accented name between plain ones. The
	// participants table mixes character sets too, so the name cannot go in the
	// raw query that inserts several rows at once. Only some rows set a month
	// that continuous auxiliary service begins.
	$import_input    = array(
		'csv'            => "first_name,last_name,gender,group_label,is_continuous_auxiliary,is_excluded_from_meeting_parts\n"
			. "Smoke1,O'Import,F,Smoke settings group,yes,no\n"
			. "Smoke2,Import,M,Smoke settings group,no,no\n"
			. "Zoë,Müller-Impört,F,Smoke settings group,yes,no\n"
			. "Smoke4,Import,M,Smoke settings group,no,yes\n",
		'conflictPolicy' => 'reject',
	);
	$import_preview  = \CLM\OverseerSuite\Domain\Participant_Import::handle( $import_input + array( 'mode' => 'preview' ) );
	$import_commit   = \CLM\OverseerSuite\Domain\Participant_Import::handle(
		$import_input + array(
			'mode'           => 'commit',
			'expectedSha256' => $import_preview['sha256'],
		)
	);
	$import_saved    = $wpdb->get_results(
		$wpdb->prepare( 'SELECT CONCAT(first_name, %s, last_name) AS name, continuous_auxiliary_since FROM %i WHERE group_id = %d ORDER BY first_name', ' ', Installer::table( 'participants' ), $settings_group ),
		ARRAY_A
	);
	$import_expected = array(
		"Smoke1 O'Import"   => true,
		'Smoke2 Import'     => false,
		'Smoke4 Import'     => false,
		'Zoë Müller-Impört' => true,
	);
	if ( 4 !== $import_commit['saved'] || array_map( static fn( ?string $since ): bool => null !== $since, array_column( is_array( $import_saved ) ? $import_saved : array(), 'continuous_auxiliary_since', 'name' ) ) !== $import_expected ) {
		$fail( 'a CSV publisher import with an accented name did not save every row.' );
	}
	// "Do not use for meeting parts" keeps auto-fill at 0%.
	$import_frequency = $wpdb->get_col( $wpdb->prepare( 'SELECT CONCAT(first_name, %s, recommendation_percentage) FROM %i WHERE group_id = %d AND last_name = %s ORDER BY first_name', ' ', Installer::table( 'participants' ), $settings_group, 'Import' ) );
	if ( array( 'Smoke2 100', 'Smoke4 0' ) !== $import_frequency ) {
		$fail( 'an imported publisher who is not used for meeting parts is not at 0% auto-fill.' );
	}

	// The privacy notice (schema 1.0.71): saved with non-ASCII text through
	// the same kind of raw settings write, then confirmed twice by one person,
	// which must leave one row.
	$notice_reads = Installer::table( 'privacy_notice_reads' );
	$wpdb->insert(
		Installer::table( 'participants' ),
		array(
			'id'         => $settings_notice_person,
			'group_id'   => $settings_group,
			'first_name' => 'Nia',
			'last_name'  => 'Notice',
			'gender'     => 'F',
			'created_at' => $settings_now,
			'updated_at' => $settings_now,
		)
	);
	// Plain text is kept as typed: nothing that looks like markup is removed.
	$notice_text   = "Smoke — how we use your information\nWrite to <secretary@example.org>, under-16s & 100%20";
	$notice_screen = \CLM\OverseerSuite\Domain\Privacy_Notice::save(
		array(
			'enabled'     => true,
			'text'        => $notice_text,
			'buttonLabel' => '',
			'askAgain'    => false,
		)
	);
	$notice_now    = $notice_screen['notice'] ?? null;
	if ( ! is_array( $notice_now ) || ( $notice_now['text'] ?? null ) !== $notice_text || true !== ( $notice_now['enabled'] ?? null ) || (int) ( $notice_now['revision'] ?? 0 ) < 1 ) {
		$fail( 'the privacy notice did not read back after a save with non-ASCII text.' );
	}
	$notice_revision = (int) $notice_now['revision'];
	$notice_pending  = \CLM\OverseerSuite\Domain\Privacy_Notice::pending_for_participant( $settings_notice_person );
	if ( ! is_array( $notice_pending ) || $notice_pending['revision'] !== $notice_revision || $notice_pending['text'] !== $notice_text ) {
		$fail( 'a person who has not read the privacy notice was not shown it.' );
	}
	$notice_device = array(
		'id'             => 'clm-smoke-notice-device',
		'participant_id' => $settings_notice_person,
		'platform'       => 'android',
	);
	foreach ( array( 'first', 'second' ) as $notice_attempt ) {
		$notice_answer = \CLM\OverseerSuite\Domain\Privacy_Notice::acknowledge( $notice_device, array( 'revision' => $notice_revision ) );
		if ( true !== $notice_answer['acknowledged'] || $notice_revision !== $notice_answer['revision'] ) {
			$fail( 'the ' . $notice_attempt . ' privacy notice confirmation was not accepted.' );
		}
	}
	$notice_rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $notice_reads, $settings_notice_person ) );
	if ( 1 !== $notice_rows ) {
		$fail( 'confirming the privacy notice twice did not leave exactly one record.' );
	}
	if ( null !== \CLM\OverseerSuite\Domain\Privacy_Notice::pending_for_participant( $settings_notice_person ) ) {
		$fail( 'a person who has read the privacy notice was shown it again.' );
	}
	$notice_listed = array_values(
		array_filter(
			\CLM\OverseerSuite\Domain\Privacy_Notice::console()['publishers'],
			static fn ( array $row ): bool => $settings_notice_person === $row['participantId']
		)
	);
	if ( 1 !== count( $notice_listed ) || null === $notice_listed[0]['readAt'] || 'android' !== $notice_listed[0]['platform'] ) {
		$fail( 'the WordPress list did not show who has read the privacy notice.' );
	}
	try {
		\CLM\OverseerSuite\Domain\Privacy_Notice::acknowledge( $notice_device, array( 'revision' => $notice_revision + 1 ) );
		$fail( 'a privacy notice confirmation for another revision was accepted.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $notice_refusal ) {
		if ( 409 !== $notice_refusal->status() || 'privacy_notice_changed' !== $notice_refusal->error_code() ) {
			$fail( 'a privacy notice confirmation for another revision was refused with the wrong answer.' );
		}
	}
	\CLM\OverseerSuite\Domain\Privacy_Notice::delete_for_participant( $settings_notice_person );
	if ( 0 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $notice_reads, $settings_notice_person ) ) ) {
		$fail( 'the privacy notice records of a deleted person were left behind.' );
	}

	// Pioneer hours (schema 1.0.72): one regular pioneer's day saved twice
	// leaves one row and reads back with its non-ASCII note and the assignment
	// its credit time is for; credit time with no assignment is refused; the
	// cleanup keeps it; deleting it empties the month; a month takes credit
	// time up to 55 hours and not a minute more; anyone else is told only
	// "not eligible".
	$pioneer_table = Installer::table( 'pioneer_hours' );
	$wpdb->update( Installer::table( 'participants' ), array( 'pioneer_status' => 'regular' ), array( 'id' => $settings_notice_person ) );
	$pioneer_day  = current_datetime()->format( 'Y-m-d' );
	$pioneer_body = array(
		'minutes'       => 90,
		'creditMinutes' => 30,
		'creditKind'    => 'ldc',
		'note'          => 'Smoke — café ☕ 街頭',
	);
	foreach ( array( 'first', 'second' ) as $pioneer_attempt ) {
		$pioneer_answer  = \CLM\OverseerSuite\Domain\Pioneer_Hours::save( $settings_notice_person, $pioneer_day, $pioneer_body );
		$pioneer_entries = array_values(
			array_filter(
				$pioneer_answer['month']['entries'] ?? array(),
				static fn ( array $entry ): bool => $pioneer_day === $entry['date']
			)
		);
		if ( 1 !== count( $pioneer_entries ) || 90 !== $pioneer_entries[0]['minutes'] || 30 !== $pioneer_entries[0]['creditMinutes'] || 'ldc' !== ( $pioneer_entries[0]['creditKind'] ?? null ) || $pioneer_body['note'] !== $pioneer_entries[0]['note'] ) {
			$fail( 'the ' . $pioneer_attempt . ' save of a pioneer hours day did not read back.' );
		}
	}
	$pioneer_saved = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $pioneer_table, $settings_notice_person ) );
	if ( 1 !== $pioneer_saved ) {
		$fail( 'saving a pioneer hours day twice did not leave exactly one row.' );
	}
	if ( false !== strpos( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT note_encrypted FROM %i WHERE participant_id = %s', $pioneer_table, $settings_notice_person ) ), 'Smoke' ) ) {
		$fail( 'a pioneer hours note was stored unencrypted.' );
	}
	if ( 'ldc' !== $wpdb->get_var( $wpdb->prepare( 'SELECT credit_kind FROM %i WHERE participant_id = %s', $pioneer_table, $settings_notice_person ) ) ) {
		$fail( 'the assignment of a pioneer hours day with credit time was not stored.' );
	}
	$pioneer_no_kind = null;
	try {
		\CLM\OverseerSuite\Domain\Pioneer_Hours::save( $settings_notice_person, $pioneer_day, array_diff_key( $pioneer_body, array( 'creditKind' => true ) ) );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $pioneer_error ) {
		$pioneer_no_kind = $pioneer_error;
	}
	if ( null === $pioneer_no_kind || 400 !== $pioneer_no_kind->status() || 'pioneer_hours_credit_kind_required' !== $pioneer_no_kind->error_code() ) {
		$fail( 'credit hours with no assignment were not refused.' );
	}
	$pioneer_year = \CLM\OverseerSuite\Domain\Pioneer_Hours::overview( $settings_notice_person );
	if ( true !== ( $pioneer_year['eligible'] ?? null ) || 12 !== count( $pioneer_year['months'] ?? array() ) || 90 !== $pioneer_year['totalMinutes'] || 30 !== $pioneer_year['totalCreditMinutes'] ) {
		$fail( 'the pioneer hours service year did not add up.' );
	}
	if ( array_keys( \CLM\OverseerSuite\Domain\Pioneer_Hours::CREDIT_KINDS ) !== array_column( $pioneer_year['creditKinds'] ?? array(), 'kind' ) ) {
		$fail( 'the pioneer hours service year did not list the credit assignments.' );
	}
	// Changing the day to no credit time clears its assignment in the database.
	$pioneer_cleared    = \CLM\OverseerSuite\Domain\Pioneer_Hours::save(
		$settings_notice_person,
		$pioneer_day,
		array(
			'minutes'       => 90,
			'creditMinutes' => 0,
			'creditKind'    => null,
			'note'          => $pioneer_body['note'],
		)
	);
	$pioneer_kinds_left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s AND credit_kind IS NOT NULL', $pioneer_table, $settings_notice_person ) );
	if ( 0 !== $pioneer_cleared['totalCreditMinutes'] || 0 !== $pioneer_kinds_left ) {
		$fail( 'a pioneer hours day changed to no credit time kept its assignment.' );
	}
	\CLM\OverseerSuite\Domain\Pioneer_Hours::purge_retention();
	$pioneer_kept = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $pioneer_table, $settings_notice_person ) );
	if ( 1 !== $pioneer_kept ) {
		$fail( 'the pioneer hours cleanup removed an entry of the current service year.' );
	}
	$pioneer_deleted = \CLM\OverseerSuite\Domain\Pioneer_Hours::delete( $settings_notice_person, $pioneer_day );
	$pioneer_left    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $pioneer_table, $settings_notice_person ) );
	if ( 0 !== $pioneer_left || 0 !== $pioneer_deleted['totalMinutes'] || array() !== $pioneer_deleted['month']['entries'] ) {
		$fail( 'deleting a pioneer hours day left it behind.' );
	}
	// Two other days of this month hold 48 hours of credit: today takes 7 more hours and not 7 hours 1 minute.
	$pioneer_month  = substr( $pioneer_day, 0, 8 );
	$pioneer_others = array_slice( array_values( array_diff( array( $pioneer_month . '10', $pioneer_month . '11', $pioneer_month . '12' ), array( $pioneer_day ) ) ), 0, 2 );
	foreach ( $pioneer_others as $pioneer_other_day ) {
		$wpdb->insert(
			$pioneer_table,
			array(
				'id'             => wp_generate_uuid4(),
				'participant_id' => $settings_notice_person,
				'service_date'   => $pioneer_other_day,
				'minutes'        => 0,
				'credit_minutes' => 1440,
				'credit_kind'    => 'ldc',
				'created_at'     => current_time( 'mysql', true ),
				'updated_at'     => current_time( 'mysql', true ),
			)
		);
	}
	$pioneer_credit_body = array(
		'minutes'       => 0,
		'creditMinutes' => 421,
		'creditKind'    => 'bethel',
		'note'          => '',
	);
	$pioneer_over        = null;
	try {
		\CLM\OverseerSuite\Domain\Pioneer_Hours::save( $settings_notice_person, $pioneer_day, $pioneer_credit_body );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $pioneer_error ) {
		$pioneer_over = $pioneer_error;
	}
	if ( null === $pioneer_over || 409 !== $pioneer_over->status() || 'pioneer_hours_credit_limit' !== $pioneer_over->error_code() ) {
		$fail( 'credit hours over 55 hours in a month were not refused.' );
	}
	$pioneer_full = \CLM\OverseerSuite\Domain\Pioneer_Hours::save( $settings_notice_person, $pioneer_day, array_merge( $pioneer_credit_body, array( 'creditMinutes' => 420 ) ) );
	if ( 55 * 60 !== $pioneer_full['month']['creditMinutes'] || 55 !== ( \CLM\OverseerSuite\Domain\Pioneer_Hours::overview( $settings_notice_person )['monthCreditLimitHours'] ?? null ) ) {
		$fail( 'a month did not take exactly 55 hours of credit.' );
	}
	$wpdb->delete( $pioneer_table, array( 'participant_id' => $settings_notice_person ) );
	$wpdb->update( Installer::table( 'participants' ), array( 'pioneer_status' => 'none' ), array( 'id' => $settings_notice_person ) );
	$pioneer_refused = \CLM\OverseerSuite\Domain\Pioneer_Hours::overview( $settings_notice_person );
	if ( array( 'contractVersion', 'eligible' ) !== array_keys( $pioneer_refused ) || false !== $pioneer_refused['eligible'] ) {
		$fail( 'a publisher who is not a regular pioneer was told more than "not eligible".' );
	}

	// Auxiliary pioneer applications (schema 1.0.72): sent twice leaves one
	// waiting row; an approver linked to the applicant cannot answer it; the
	// Coordinator approves it once; the month is then an approved month,
	// "Continuous auxiliary pioneer" is ticked only once that month has
	// begun (now, or by the daily job), a different answer is refused, an
	// unanswered application of a past month is closed by the daily job, and
	// a month can be applied for three times at most.
	$auxiliary_table = Installer::table( 'auxiliary_pioneer_applications' );
	$auxiliary_now   = current_datetime();
	$auxiliary_code  = (int) $auxiliary_now->format( 'Y' ) * 100 + (int) $auxiliary_now->format( 'n' );
	$auxiliary_form  = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::overview( $settings_notice_person );
	if ( true !== ( $auxiliary_form['eligible'] ?? null ) || ! is_array( $auxiliary_form['openMonths'][0] ?? null ) ) {
		$fail( 'a baptized publisher was not offered a month to auxiliary pioneer.' );
	}
	// The last month offered is always next month, which has not begun.
	$auxiliary_month   = $auxiliary_form['openMonths'][ count( $auxiliary_form['openMonths'] ) - 1 ];
	$auxiliary_request = array(
		'year'       => $auxiliary_month['year'],
		'month'      => $auxiliary_month['month'],
		'continuous' => true,
		'declared'   => true,
	);
	$auxiliary_first   = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::apply( $settings_notice_person, $auxiliary_request );
	$auxiliary_second  = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::apply( $settings_notice_person, $auxiliary_request );
	$auxiliary_id      = (string) ( $auxiliary_first['application']['id'] ?? '' );
	$auxiliary_sent    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $auxiliary_table, $settings_notice_person ) );
	if ( '' === $auxiliary_id || ( $auxiliary_second['application']['id'] ?? null ) !== $auxiliary_id || 'open' !== $auxiliary_second['application']['status'] || 1 !== $auxiliary_sent ) {
		$fail( 'sending an auxiliary pioneer application twice did not leave exactly one waiting row.' );
	}
	if ( in_array( $auxiliary_month, $auxiliary_second['openMonths'], true ) ) {
		$fail( 'a month with a waiting auxiliary pioneer application was offered again.' );
	}
	$auxiliary_open = array_values(
		array_filter(
			\CLM\OverseerSuite\Domain\Auxiliary_Pioneer::applications()['open'],
			static fn ( array $item ): bool => $auxiliary_id === $item['id']
		)
	);
	if ( 1 !== count( $auxiliary_open ) || isset( $auxiliary_open[0]['own'] ) || \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::open_count() < 1 ) {
		$fail( 'the Coordinator was not shown a waiting auxiliary pioneer application.' );
	}

	// An unanswered application whose month is over is not waiting any more,
	// cannot be approved, and the daily job closes it as withdrawn.
	$auxiliary_past  = $auxiliary_now->modify( 'first day of last month' );
	$auxiliary_stale = 'clm-smoke-auxiliary-stale';
	$wpdb->insert(
		$auxiliary_table,
		array(
			'id'             => $auxiliary_stale,
			'participant_id' => $settings_notice_person,
			'year'           => (int) $auxiliary_past->format( 'Y' ),
			'month'          => (int) $auxiliary_past->format( 'n' ),
			'continuous'     => 1,
			'status'         => 'open',
			'created_at'     => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ),
		)
	);
	$auxiliary_waiting = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::open_count();
	if ( in_array( $auxiliary_stale, array_column( \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::applications()['open'], 'id' ), true ) ) {
		$fail( 'an auxiliary pioneer application for a month that is over was still listed as waiting.' );
	}
	try {
		\CLM\OverseerSuite\Domain\Auxiliary_Pioneer::decide( $auxiliary_stale, true );
		$fail( 'an auxiliary pioneer application for a month that is over was approved.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $auxiliary_refusal ) {
		if ( 409 !== $auxiliary_refusal->status() || 'auxiliary_pioneer_month_passed' !== $auxiliary_refusal->error_code() ) {
			$fail( 'approving an auxiliary pioneer application for a past month was refused with the wrong answer.' );
		}
	}
	$auxiliary_closed    = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::close_lapsed();
	$auxiliary_stale_row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, resolved_at, resolved_by FROM %i WHERE id = %s', $auxiliary_table, $auxiliary_stale ), ARRAY_A );
	if (
		$auxiliary_closed < 1
		|| 'withdrawn' !== ( $auxiliary_stale_row['status'] ?? null )
		|| empty( $auxiliary_stale_row['resolved_at'] )
		|| null !== $auxiliary_stale_row['resolved_by']
		|| \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::open_count() !== $auxiliary_waiting
		|| 'open' !== $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %s', $auxiliary_table, $auxiliary_id ) )
	) {
		$fail( 'the daily job did not close exactly the unanswered auxiliary pioneer application of a past month.' );
	}
	$wpdb->delete( $auxiliary_table, array( 'id' => $auxiliary_stale ), array( '%s' ) );

	// Nobody answers their own application: with the Coordinator's account
	// linked to the applicant, the item is marked and both answers are refused.
	$auxiliary_link = 'clm-smoke-auxiliary-link';
	$wpdb->insert(
		Installer::table( 'user_links' ),
		array(
			'id'             => $auxiliary_link,
			'wp_user_id'     => $settings_user,
			'participant_id' => $settings_notice_person,
			'created_at'     => gmdate( 'Y-m-d H:i:s' ),
			'updated_at'     => gmdate( 'Y-m-d H:i:s' ),
		)
	);
	$auxiliary_own = array_values(
		array_filter(
			\CLM\OverseerSuite\Domain\Auxiliary_Pioneer::applications()['open'],
			static fn ( array $item ): bool => $auxiliary_id === $item['id']
		)
	);
	if ( true !== ( $auxiliary_own[0]['own'] ?? null ) ) {
		$fail( 'an approver\'s own auxiliary pioneer application was not marked as their own.' );
	}
	foreach ( array( true, false ) as $auxiliary_approve ) {
		try {
			\CLM\OverseerSuite\Domain\Auxiliary_Pioneer::decide( $auxiliary_id, $auxiliary_approve );
			$fail( 'an approver answered their own auxiliary pioneer application.' );
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $auxiliary_refusal ) {
			if ( 403 !== $auxiliary_refusal->status() || 'auxiliary_pioneer_own_application' !== $auxiliary_refusal->error_code() ) {
				$fail( 'answering one\'s own auxiliary pioneer application was refused with the wrong answer.' );
			}
		}
	}
	$wpdb->delete( Installer::table( 'user_links' ), array( 'id' => $auxiliary_link ), array( '%s' ) );

	// Approved for a month that has not begun: the record is left alone.
	$auxiliary_answer = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::decide( $auxiliary_id, true );
	if (
		'approved' !== ( $auxiliary_answer['application']['status'] ?? null )
		|| true !== ( $auxiliary_answer['continuousPending'] ?? null )
		|| array_key_exists( 'continuousSet', $auxiliary_answer )
		|| ( $auxiliary_answer['recent'][0]['id'] ?? null ) !== $auxiliary_id
	) {
		$fail( 'approving an auxiliary pioneer application for next month did not answer as approved with the tick still to come.' );
	}
	$auxiliary_periods = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::approved_periods(
		array( $settings_notice_person ),
		array(
			array(
				'month' => $auxiliary_month['month'],
				'year'  => $auxiliary_month['year'],
			),
		)
	);
	if (
		! isset( \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::approved_for_month( $auxiliary_month['month'], $auxiliary_month['year'] )[ $settings_notice_person ] )
		|| ! isset( $auxiliary_periods[ $settings_notice_person ][ sprintf( '%04d-%02d', $auxiliary_month['year'], $auxiliary_month['month'] ) ] )
	) {
		$fail( 'an approved auxiliary pioneer month was not marked as approved.' );
	}
	$auxiliary_early  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT is_continuous_auxiliary FROM %i WHERE id = %s', Installer::table( 'participants' ), $settings_notice_person ) );
	$auxiliary_ticked = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::apply_due_continuous();
	$auxiliary_still  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %s AND is_continuous_auxiliary = 1', Installer::table( 'participants' ), $settings_notice_person ) );
	if ( 0 !== $auxiliary_early || 0 !== $auxiliary_ticked || 0 !== $auxiliary_still ) {
		$fail( '"Continuous auxiliary pioneer" was ticked before the approved month began.' );
	}
	try {
		\CLM\OverseerSuite\Domain\Auxiliary_Pioneer::decide( $auxiliary_id, false );
		$fail( 'an approved auxiliary pioneer application was then declined.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $auxiliary_refusal ) {
		if ( 409 !== $auxiliary_refusal->status() || 'auxiliary_pioneer_not_open' !== $auxiliary_refusal->error_code() ) {
			$fail( 'declining an approved auxiliary pioneer application was refused with the wrong answer.' );
		}
	}
	$auxiliary_after = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::overview( $settings_notice_person );
	if ( true !== $auxiliary_after['eligible'] || in_array( $auxiliary_month, $auxiliary_after['openMonths'], true ) || 'approved' !== ( $auxiliary_after['applications'][0]['status'] ?? null ) ) {
		$fail( 'the applicant was not shown the approved auxiliary pioneer application.' );
	}

	// The approved month begins (the row is moved to this month, as the
	// calendar would): the daily job ticks the record, once.
	$wpdb->update(
		$auxiliary_table,
		array(
			'year'  => (int) $auxiliary_now->format( 'Y' ),
			'month' => (int) $auxiliary_now->format( 'n' ),
		),
		array( 'id' => $auxiliary_id )
	);
	$auxiliary_ticked  = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::apply_due_continuous();
	$auxiliary_applied = $wpdb->get_var( $wpdb->prepare( 'SELECT continuous_applied_at FROM %i WHERE id = %s', $auxiliary_table, $auxiliary_id ) );
	$auxiliary_again   = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::apply_due_continuous();
	$auxiliary_record  = $wpdb->get_row( $wpdb->prepare( 'SELECT is_continuous_auxiliary, updated_at FROM %i WHERE id = %s', Installer::table( 'participants' ), $settings_notice_person ), ARRAY_A );
	if ( 1 !== $auxiliary_ticked || 1 !== (int) ( $auxiliary_record['is_continuous_auxiliary'] ?? 0 ) || empty( $auxiliary_applied ) || 0 !== $auxiliary_again ) {
		$fail( 'the daily job did not tick "Continuous auxiliary pioneer" once when the approved month began.' );
	}
	$auxiliary_after = \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::overview( $settings_notice_person );
	if ( false !== $auxiliary_after['eligible'] || 'already_continuous' !== ( $auxiliary_after['reason'] ?? null ) ) {
		$fail( 'a continuous auxiliary pioneer was still offered the application form.' );
	}

	// A month can be applied for three times at most, counted in the table.
	$wpdb->update( Installer::table( 'participants' ), array( 'is_continuous_auxiliary' => 0 ), array( 'id' => $settings_notice_person ) );
	foreach ( array( 1, 2, 3 ) as $auxiliary_round ) {
		$wpdb->insert(
			$auxiliary_table,
			array(
				'id'             => 'clm-smoke-auxiliary-round-' . $auxiliary_round,
				'participant_id' => $settings_notice_person,
				'year'           => $auxiliary_month['year'],
				'month'          => $auxiliary_month['month'],
				'continuous'     => 0,
				'status'         => 'withdrawn',
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
				'resolved_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}
	if ( in_array( $auxiliary_month, \CLM\OverseerSuite\Domain\Auxiliary_Pioneer::overview( $settings_notice_person )['openMonths'], true ) ) {
		$fail( 'a month already applied for three times was offered again.' );
	}
	try {
		\CLM\OverseerSuite\Domain\Auxiliary_Pioneer::apply( $settings_notice_person, $auxiliary_request );
		$fail( 'a fourth auxiliary pioneer application for the same month was accepted.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $auxiliary_refusal ) {
		if ( 409 !== $auxiliary_refusal->status() || 'auxiliary_pioneer_too_many' !== $auxiliary_refusal->error_code() ) {
			$fail( 'a fourth auxiliary pioneer application was refused with the wrong answer.' );
		}
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id LIKE %s', $auxiliary_table, 'clm-smoke-auxiliary-round-%' ) );
	\CLM\OverseerSuite\Domain\Auxiliary_Pioneer::purge_retention();
	$auxiliary_kept = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $auxiliary_table, $settings_notice_person ) );
	if ( 1 !== $auxiliary_kept ) {
		$fail( 'the auxiliary pioneer cleanup removed an application answered today.' );
	}
	\CLM\OverseerSuite\Domain\Auxiliary_Pioneer::delete_for_participant( $settings_notice_person );
	$auxiliary_left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s', $auxiliary_table, $settings_notice_person ) );
	if ( 0 !== $auxiliary_left ) {
		$fail( 'the auxiliary pioneer applications of a deleted person were left behind.' );
	}
} catch ( \Throwable $settings_error ) {
	$fail( 'a settings save with non-ASCII text failed against the real database: ' . get_class( $settings_error ) . ': ' . $settings_error->getMessage() . ' (' . $wpdb->last_error . ')' );
} finally {
	wp_set_current_user( $previous_user );
	if ( null === $settings_https ) {
		unset( $_SERVER['HTTPS'] );
	} else {
		$_SERVER['HTTPS'] = $settings_https;
	}
	if ( $settings_had_cookie ) {
		$_COOKIE[ $settings_cookie ] = $settings_old_cookie;
	} else {
		unset( $_COOKIE[ $settings_cookie ] );
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE setting_key IN (%s,%s,%s)', $settings_table, $settings_keys[0], $settings_keys[1], $settings_keys[2] ) );
	foreach ( $settings_before as $settings_row ) {
		$wpdb->insert( $settings_table, $settings_row );
	}
	$wpdb->delete( $settings_table, array( 'setting_key' => \CLM\OverseerSuite\Domain\Privacy_Notice::SETTING_KEY ), array( '%s' ) );
	if ( is_array( $settings_notice_before ) ) {
		$wpdb->insert( $settings_table, $settings_notice_before );
	}
	$wpdb->delete( Installer::table( 'privacy_notice_reads' ), array( 'participant_id' => $settings_notice_person ), array( '%s' ) );
	$wpdb->delete( Installer::table( 'pioneer_hours' ), array( 'participant_id' => $settings_notice_person ), array( '%s' ) );
	$wpdb->delete( Installer::table( 'auxiliary_pioneer_applications' ), array( 'participant_id' => $settings_notice_person ), array( '%s' ) );
	$wpdb->delete( Installer::table( 'user_links' ), array( 'id' => 'clm-smoke-auxiliary-link' ), array( '%s' ) );
	$wpdb->delete( Installer::table( 'notifications' ), array( 'subject_participant_id' => $settings_notice_person ), array( '%s' ) );
	$wpdb->delete( Installer::table( 'participants' ), array( 'id' => $settings_notice_person ), array( '%s' ) );
	\CLM\OverseerSuite\Domain\Congregation_Profile::reset();
	if ( $settings_user > 0 ) {
		$wpdb->delete( $settings_scopes, array( 'user_id' => $settings_user ), array( '%d' ) );
		wp_delete_user( $settings_user );
	}
	if ( $settings_group > 0 ) {
		$wpdb->delete( Installer::table( 'participants' ), array( 'group_id' => $settings_group ), array( '%d' ) );
		$wpdb->delete( $settings_groups, array( 'id' => $settings_group ), array( '%d' ) );
	}
}

$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE author_user_id = %d', $announcement_table, $messenger_id ) );
if ( ! wp_delete_user( $messenger_id ) ) {
	$fail( 'the messages fixture user could not be removed.' );
}

// Pasted invisible characters through the real WordPress sanitizers. The web
// apps refuse a name or title carrying a direction mark, which made a whole
// overview or Schedule tab fail, so Input removes them before text is stored.
$invisible_samples = array(
	"Mokoena\u{200E}"                         => 'Mokoena',
	"Roving microphone \u{2014} left\u{200F}" => "Roving microphone \u{2014} left",
	"First\u{2028}Second"                     => 'First Second',
	"Trusted\u{202E}fdp \u{2066}text\u{2069}" => 'Trustedfdp text',
	"Frère \u{200C}André"                     => "Frère \u{200C}André",
);
foreach ( $invisible_samples as $invisible_raw => $invisible_expected ) {
	if ( \CLM\OverseerSuite\Domain\Input::text( $invisible_raw, 200, 'Smoke text' ) !== $invisible_expected ) {
		$fail( 'Input::text did not remove pasted invisible characters under the real WordPress sanitizer.' );
	}
}
if ( "First\nSecond" !== \CLM\OverseerSuite\Domain\Input::textarea( "First\u{2028}Second\u{200E}", 200, 'Smoke text' ) ) {
	$fail( 'Input::textarea did not turn a line separator into a line break under the real WordPress sanitizer.' );
}

// Internal error records against the real database and PHP log. Each failure
// must carry a cause category captured before any rollback clears wpdb's
// error, and the listener must leave one log line and one audit row.
$diag_table    = Installer::table( 'settings' );
$diag_audit    = Installer::table( 'audit_log' );
$diag_log_file = (string) tempnam( sys_get_temp_dir(), 'clm-smoke-internal-error-' );
$diag_old_log  = (string) ini_get( 'error_log' );
$diag_errors   = $wpdb->suppress_errors( true );
try {
	// WordPress refuses a raw query with non-ASCII text on these tables.
	$diag_refused = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET setting_value = %s WHERE setting_key = %s', $diag_table, "\u{2014}", 'clm-smoke-no-such-setting' ) );
	try {
		\CLM\OverseerSuite\Domain\Db::assert_write( $diag_refused );
		$fail( 'WordPress no longer refuses a raw query with non-ASCII text on the plugin tables, so this check proves nothing.' );
	} catch ( \CLM\OverseerSuite\Domain\Database_Write_Failed $diag_failure ) {
		if ( 'wpdb_refused' !== $diag_failure->category() ) {
			$fail( 'a query WordPress refused was categorized as ' . $diag_failure->category() . ' instead of wpdb_refused.' );
		}
	}
	// MySQL itself rejects an unknown column with error 1054.
	$diag_mysql = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET clm_no_such_column = 1 WHERE setting_key = %s', $diag_table, 'clm-smoke-no-such-setting' ) );
	try {
		\CLM\OverseerSuite\Domain\Db::assert_write( $diag_mysql );
		$fail( 'an update of an unknown column succeeded.' );
	} catch ( \CLM\OverseerSuite\Domain\Database_Write_Failed $diag_failure ) {
		if ( 'mysql_1054' !== $diag_failure->category() ) {
			$fail( 'a MySQL error was categorized as ' . $diag_failure->category() . ' instead of mysql_1054.' );
		}
	}

	// phpcs:ignore WordPress.PHP.IniSet.Risky -- CLI smoke test: capture the plugin's log line in a temporary file, restored below.
	ini_set( 'error_log', $diag_log_file );
	\CLM\OverseerSuite\Internal_Error_Log::reset();
	delete_transient( 'clm_internal_error_' . md5( 'smoke_stage|Database_Write_Failed:mysql_1054' ) );
	do_action( 'clm_overseer_internal_error', 'smoke_stage', 'Database_Write_Failed:mysql_1054' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temporary file written by PHP's error_log.
	$diag_log = (string) file_get_contents( $diag_log_file );
	if ( ! str_contains( $diag_log, 'Congregation Assistant internal error: stage=smoke_stage source=Database_Write_Failed:mysql_1054' ) ) {
		$fail( 'an internal error left no line in the PHP error log.' );
	}
	$diag_rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE action_name = %s AND metadata = %s', $diag_audit, 'system.internal_error', '{"stage":"smoke_stage","source":"Database_Write_Failed:mysql_1054"}' ) );
	if ( 1 !== $diag_rows ) {
		$fail( 'an internal error left ' . $diag_rows . ' audit rows instead of one.' );
	}
} finally {
	// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the error log setting changed above.
	ini_set( 'error_log', $diag_old_log );
	wp_delete_file( $diag_log_file );
	$wpdb->suppress_errors( $diag_errors );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE action_name = %s AND metadata LIKE %s', $diag_audit, 'system.internal_error', '%smoke_stage%' ) );
	delete_transient( 'clm_internal_error_' . md5( 'smoke_stage|Database_Write_Failed:mysql_1054' ) );
	\CLM\OverseerSuite\Internal_Error_Log::reset();
}

// Meetings for field service and shepherding calls against the real
// database (schema 1.0.64): non-ASCII text round-trips through the encrypted
// details and notes, a cancelled date is listed and restored (removed when it
// was only cancelled, saved as scheduled when it has its own changes), stale
// row versions are refused, a referenced publisher cannot be deleted, a
// visiting brother sees his visit without the notes, the household is never a
// visitor, and a visit date stays in the listed window. Since schema 1.0.68:
// a monthly meeting whose brothers take turns and a Cart Witnessing meeting
// are stored and read back, monthly meetings are listed only when asked for,
// a stored date that still fits survives a change of the week of the month,
// a change of type reaches the stored dates, and the schedule PDF is built.
// Since schema 1.0.93 two groups take turns on a Cart Witnessing meeting: a
// special week is skipped by itself, a date can be held or skipped by hand,
// older apps are not told, and what is over is left behind without a change.
$fsm_groups_table = Installer::table( 'groups' );
$fsm_people_table = Installer::table( 'participants' );
$fsm_scope_table  = Installer::table( 'overseer_groups' );
$fsm_now          = gmdate( 'Y-m-d H:i:s' );
$fsm_elder        = 'clm-smoke-fsm-elder';
$fsm_servant      = 'clm-smoke-fsm-servant';
$fsm_household    = 'clm-smoke-fsm-household';
$fsm_text         = "Zoë — back door\nRing twice";
$fsm_group        = 0;
$fsm_user         = 0;
$fsm_arrangement  = '';
$fsm_whole        = '';
$fsm_monthly      = '';
$fsm_cart         = '';
$fsm_turns        = '';
$fsm_other_group  = 0;
$fsm_call         = '';
$pw_location      = '';
$fsm_expect_error = static function ( callable $callback, string $code, string $message ) use ( $fail ): void {
	try {
		$callback();
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $error ) {
		if ( $code !== $error->error_code() ) {
			$fail( $message . ' (got ' . $error->error_code() . ')' );
		}
		return;
	}
	$fail( $message );
};
$wpdb->insert(
	$fsm_groups_table,
	array(
		'public_id'     => 'clm-smoke-fsm-group',
		'label'         => 'Smoke meetings group',
		'display_order' => 996,
		'active'        => 1,
		'created_at'    => $fsm_now,
		'updated_at'    => $fsm_now,
	)
);
$fsm_group = (int) $wpdb->insert_id;
$fsm_user  = wp_insert_user(
	array(
		'user_login' => 'clm-smoke-fsm-coordinator',
		'user_pass'  => wp_generate_password( 32, true, true ),
		'user_email' => 'clm-smoke-fsm-coordinator@example.invalid',
		'role'       => Capabilities::ROLE_COORDINATOR,
	)
);
if ( $fsm_group <= 0 || ! is_int( $fsm_user ) ) {
	$fail( 'the field service meeting fixtures could not be created.' );
}
$previous_user = get_current_user_id();
try {
	if ( ! Access::persist_exact_user_access_state( $fsm_user, array(), array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults() ) ) {
		$fail( 'the field service meeting Coordinator could not be prepared.' );
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $fsm_groups_table ) ) as $fsm_scope_group ) {
		$wpdb->insert(
			$fsm_scope_table,
			array(
				'user_id'     => $fsm_user,
				'group_id'    => (int) $fsm_scope_group,
				'assigned_at' => $fsm_now,
				'created_at'  => $fsm_now,
			)
		);
	}
	$fsm_rows = array(
		$fsm_elder     => array( 'Zoë', 'Elder', 'M', array( 'is_elder' => 1 ) ),
		$fsm_servant   => array( 'Sipho', 'Servant', 'M', array( 'is_ministerial_servant' => 1 ) ),
		$fsm_household => array( 'Hlengiwe', 'Dlamini', 'F', array() ),
	);
	foreach ( $fsm_rows as $fsm_person => $fsm_row ) {
		$wpdb->insert(
			$fsm_people_table,
			array(
				'id'         => $fsm_person,
				'group_id'   => $fsm_group,
				'first_name' => $fsm_row[0],
				'last_name'  => $fsm_row[1],
				'gender'     => $fsm_row[2],
				'active'     => 1,
				'created_at' => $fsm_now,
				'updated_at' => $fsm_now,
			) + $fsm_row[3]
		);
	}
	clean_user_cache( $fsm_user );
	wp_set_current_user( $fsm_user );
	$fsm_today       = \CLM\OverseerSuite\Domain\Input::today();
	$fsm_weekday     = (int) current_datetime()->format( 'N' );
	$fsm_next        = current_datetime()->modify( '+7 days' )->format( 'Y-m-d' );
	$fsm_saved       = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
		array(
			'groupId'                => $fsm_group,
			'weekday'                => $fsm_weekday,
			'startTime'              => '08:30',
			'locationLabel'          => 'Zoë’s home — back door',
			'conductorParticipantId' => $fsm_elder,
			'zoomUrl'                => 'https://zoom.example/j/1?pwd=a%20b',
			'locationNotes'          => $fsm_text,
		)
	);
	$fsm_arrangement = (string) $fsm_saved['id'];
	if (
		'Zoë’s home — back door' !== $fsm_saved['locationLabel'] || $fsm_text !== $fsm_saved['locationNotes']
		|| 'https://zoom.example/j/1?pwd=a%20b' !== $fsm_saved['zoomUrl'] || 'Zoë Elder' !== $fsm_saved['conductorName'] || 1 !== $fsm_saved['rowVersion']
	) {
		$fail( 'a field service meeting did not round-trip through the database.' );
	}
	$fsm_cipher = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT details_encrypted FROM %i WHERE id = %s', Installer::table( 'field_service_meeting_arrangements' ), $fsm_arrangement ) );
	if ( '' === $fsm_cipher || str_contains( $fsm_cipher, 'back door' ) || str_contains( $fsm_cipher, 'zoom.example' ) ) {
		$fail( 'the Zoom link and location notes were not stored encrypted.' );
	}
	$fsm_meetings = static function () use ( $fsm_today, $fsm_arrangement ): array {
		return array_values(
			array_filter(
				\CLM\OverseerSuite\Domain\Field_Service_Meetings::bundle( $fsm_today, null )['meetings'],
				static fn( array $meeting ): bool => $fsm_arrangement === $meeting['arrangementId']
			)
		);
	};
	$fsm_listed   = $fsm_meetings();
	if ( array( $fsm_today, $fsm_next ) !== array_slice( array_column( $fsm_listed, 'date' ), 0, 2 ) || $fsm_text !== $fsm_listed[0]['locationNotes'] ) {
		$fail( 'the weekly field service meeting was not listed on its weekday.' );
	}
	$fsm_cancel = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_date(
		array(
			'arrangementId' => $fsm_arrangement,
			'date'          => $fsm_today,
			'status'        => 'cancelled',
		)
	);
	$fsm_listed = $fsm_meetings();
	if ( 'cancelled' !== $fsm_cancel['status'] || 'cancelled' !== $fsm_listed[0]['status'] || true !== $fsm_listed[0]['changed'] || false !== $fsm_listed[0]['detailsChanged'] || $fsm_text !== $fsm_listed[0]['locationNotes'] ) {
		$fail( 'a cancelled field service meeting was not listed as cancelled.' );
	}
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_date(
			array(
				'arrangementId' => $fsm_arrangement,
				'date'          => $fsm_today,
				'startTime'     => '09:00',
			)
		),
		'stale_row',
		'a second change to an already changed date was accepted.'
	);
	$fsm_overview = \CLM\OverseerSuite\Domain\Field_Service_Meetings::overview_for_group( $fsm_group, $fsm_today, $fsm_household );
	if ( 'cancelled' !== ( $fsm_overview[0]['status'] ?? null ) || 'Smoke meetings group' !== $fsm_overview[0]['groupName'] || $fsm_text !== $fsm_overview[0]['locationNotes'] ) {
		$fail( "a publisher's Overview did not list his group's field service meetings." );
	}
	\CLM\OverseerSuite\Domain\Field_Service_Meetings::remove_date( (string) $fsm_cancel['overrideId'], array( 'rowVersion' => 1 ) );
	if ( 'scheduled' !== $fsm_meetings()[0]['status'] ) {
		$fail( 'removing a cancellation did not bring the weekly meeting back.' );
	}
	// A date with its own change, cancelled and then restored, keeps the change.
	$fsm_moved = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_date(
		array(
			'arrangementId' => $fsm_arrangement,
			'date'          => $fsm_next,
			'startTime'     => '09:15',
		)
	);
	\CLM\OverseerSuite\Domain\Field_Service_Meetings::save_date(
		array(
			'overrideId' => (string) $fsm_moved['overrideId'],
			'rowVersion' => 1,
			'status'     => 'cancelled',
		)
	);
	$fsm_moved_back = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_date(
		array(
			'overrideId' => (string) $fsm_moved['overrideId'],
			'rowVersion' => 2,
			'status'     => 'scheduled',
		)
	);
	$fsm_flag       = $wpdb->get_var( $wpdb->prepare( 'SELECT details_changed FROM %i WHERE id = %s', Installer::table( 'field_service_meeting_occurrences' ), (string) $fsm_moved['overrideId'] ) );
	if (
		true !== $fsm_moved['detailsChanged'] || 'scheduled' !== $fsm_moved_back['status'] || '09:15' !== $fsm_moved_back['startTime']
		|| true !== $fsm_moved_back['detailsChanged'] || 3 !== $fsm_moved_back['rowVersion'] || '1' !== (string) $fsm_flag || $fsm_text !== $fsm_moved_back['locationNotes']
	) {
		$fail( 'a changed date restored as scheduled did not keep its change.' );
	}
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
			array(
				'id'         => $fsm_arrangement,
				'rowVersion' => 9,
				'startTime'  => '09:00',
			)
		),
		'stale_row',
		'a field service meeting saved over a newer version.'
	);
	// The meeting moves to another place: the date that has its own time keeps the time and follows to the place.
	$fsm_there = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
		array(
			'id'            => $fsm_arrangement,
			'rowVersion'    => 1,
			'startTime'     => '08:45',
			'locationLabel' => 'Zoë’s new home',
		)
	);
	$fsm_dates = array_column( $fsm_meetings(), null, 'date' );
	if ( 2 !== $fsm_there['rowVersion'] || '09:15' !== $fsm_dates[ $fsm_next ]['startTime'] || 'Zoë’s new home' !== $fsm_dates[ $fsm_next ]['locationLabel'] ) {
		$fail( 'a date with its own time did not follow its field service meeting to a new place.' );
	}

	// A whole-congregation meeting (group 0) whose conductors take turns.
	$fsm_whole_saved = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
		array(
			'groupId'           => 0,
			'weekday'           => $fsm_weekday,
			'startTime'         => '07:30',
			'locationLabel'     => 'Kingdom Hall',
			'conductorRotation' => array( $fsm_elder, $fsm_servant ),
		)
	);
	$fsm_whole       = (string) $fsm_whole_saved['id'];
	if (
		0 !== $fsm_whole_saved['groupId'] || 'Whole congregation' !== $fsm_whole_saved['groupName'] || $fsm_today !== $fsm_whole_saved['rotationStartDate']
		|| array( 'Zoë Elder', 'Sipho Servant' ) !== array_column( $fsm_whole_saved['conductorRotation'], 'name' ) || null !== $fsm_whole_saved['conductorParticipantId']
	) {
		$fail( 'a whole-congregation meeting with a conductor rotation did not round-trip through the database.' );
	}
	$fsm_whole_listed   = static function ( mixed $whole ) use ( $fsm_today, $fsm_whole ): array {
		return array_values(
			array_filter(
				\CLM\OverseerSuite\Domain\Field_Service_Meetings::bundle( $fsm_today, null, $whole )['meetings'],
				static fn( array $meeting ): bool => $fsm_whole === $meeting['arrangementId']
			)
		);
	};
	$fsm_whole_meetings = $fsm_whole_listed( '1' );
	if (
		array() !== $fsm_whole_listed( null ) || array( $fsm_today, $fsm_next ) !== array_slice( array_column( $fsm_whole_meetings, 'date' ), 0, 2 )
		|| array( $fsm_elder, $fsm_servant ) !== array_slice( array_column( $fsm_whole_meetings, 'conductorParticipantId' ), 0, 2 )
		|| 0 !== $fsm_whole_meetings[0]['groupId'] || true !== $fsm_whole_meetings[0]['conductorFromRotation'] || false !== $fsm_whole_meetings[0]['conductorAway']
	) {
		$fail( 'the bundle did not list the whole-congregation meeting only when asked, or its rotation was wrong.' );
	}
	$fsm_whole_cancel = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_date(
		array(
			'arrangementId' => $fsm_whole,
			'date'          => $fsm_next,
			'status'        => 'cancelled',
		)
	);
	$fsm_whole_items  = array_column( \CLM\OverseerSuite\Domain\Field_Service_Meetings::overview_for_group( $fsm_group, $fsm_today, $fsm_elder ), null, 'key' );
	if (
		$fsm_servant !== $fsm_whole_cancel['conductorParticipantId'] || true !== $fsm_whole_cancel['conductorFromRotation']
		|| 'Whole congregation' !== ( $fsm_whole_items[ $fsm_whole . '|' . $fsm_today ]['groupName'] ?? null )
		|| 'cancelled' !== ( $fsm_whole_items[ $fsm_whole . '|' . $fsm_next ]['status'] ?? null )
		|| true !== ( $fsm_whole_items[ $fsm_whole . '|' . $fsm_today ]['youConduct'] ?? null )
		|| false !== ( $fsm_whole_items[ $fsm_whole . '|' . $fsm_next ]['youConduct'] ?? null )
	) {
		$fail( 'a publisher’s Overview did not list the whole congregation’s meetings.' );
	}

	// Meeting types and monthly meetings (schema 1.0.68): an Afternoon
	// Witnessing meeting on the fourth such weekday of the month whose
	// brothers take turns, and a weekly Cart Witnessing meeting.
	$fsm_fourth        = \CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern::make( 'monthly', $fsm_weekday, 4 );
	$fsm_last          = \CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern::make( 'monthly', $fsm_weekday, 5 );
	$fsm_monthly_first = \CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern::next_on_or_after( $fsm_fourth, $fsm_today );
	$fsm_monthly_saved = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
		array(
			'groupId'           => $fsm_group,
			'weekday'           => $fsm_weekday,
			'startTime'         => '14.00',
			'locationLabel'     => 'Kingdom Hall',
			'type'              => 'afternoon_witnessing',
			'repeat'            => 'monthly',
			'monthWeek'         => 4,
			'conductorRotation' => array( $fsm_elder, $fsm_servant ),
		)
	);
	$fsm_monthly       = (string) $fsm_monthly_saved['id'];
	if (
		'afternoon_witnessing' !== $fsm_monthly_saved['type'] || 'monthly' !== $fsm_monthly_saved['repeat'] || 4 !== $fsm_monthly_saved['monthWeek']
		|| '14:00' !== $fsm_monthly_saved['startTime'] || $fsm_monthly_first !== $fsm_monthly_saved['rotationStartDate']
		|| array( 'Zoë Elder', 'Sipho Servant' ) !== array_column( $fsm_monthly_saved['conductorRotation'], 'name' )
	) {
		$fail( 'a monthly meeting whose brothers take turns did not round-trip through the database.' );
	}
	$fsm_cart_saved = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
		array(
			'groupId'       => $fsm_group,
			'weekday'       => $fsm_weekday,
			'startTime'     => '09:00',
			'locationLabel' => 'Main Road shops',
			'type'          => 'cart_witnessing',
		)
	);
	$fsm_cart       = (string) $fsm_cart_saved['id'];
	if (
		'cart_witnessing' !== $fsm_cart_saved['type'] || 'weekly' !== $fsm_cart_saved['repeat'] || null !== $fsm_cart_saved['monthWeek']
		|| null !== $fsm_cart_saved['conductorParticipantId'] || array() !== $fsm_cart_saved['conductorRotation']
	) {
		$fail( 'a Cart Witnessing meeting did not round-trip through the database.' );
	}
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
			array(
				'id'                     => $fsm_cart,
				'rowVersion'             => 1,
				'conductorParticipantId' => $fsm_elder,
			)
		),
		'conductor_not_eligible',
		'a Cart Witnessing meeting was given a conductor.'
	);
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
			array(
				'id'         => $fsm_cart,
				'rowVersion' => 1,
				'groupId'    => 0,
			)
		),
		'group_forbidden',
		'a Cart Witnessing meeting was given to the whole congregation.'
	);

	// A client that does not ask for monthly meetings (an app before 0.59.0)
	// gets the weekly cart meeting with its type, and nothing of the monthly one.
	$fsm_typed         = static function ( mixed $monthly ) use ( $fsm_today ): array {
		$fsm_bundle = \CLM\OverseerSuite\Domain\Field_Service_Meetings::bundle( $fsm_today, null, '1', $monthly );
		return array(
			'types'    => array_column( $fsm_bundle['arrangements'], 'type', 'id' ),
			'repeats'  => array_column( $fsm_bundle['arrangements'], 'repeat', 'id' ),
			'meetings' => $fsm_bundle['meetings'],
		);
	};
	$fsm_dates         = static fn( array $meetings, string $id ): array => array_values(
		array_column(
			array_filter( $meetings, static fn( array $meeting ): bool => $id === $meeting['arrangementId'] ),
			'date'
		)
	);
	$fsm_older         = $fsm_typed( null );
	$fsm_newer         = $fsm_typed( '1' );
	$fsm_six           = current_datetime()->modify( '+41 days' )->format( 'Y-m-d' );
	$fsm_monthly_dates = \CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern::between( $fsm_fourth, $fsm_today, $fsm_six );
	if (
		isset( $fsm_older['types'][ $fsm_monthly ] ) || array() !== $fsm_dates( $fsm_older['meetings'], $fsm_monthly )
		|| 'cart_witnessing' !== ( $fsm_older['types'][ $fsm_cart ] ?? null ) || 'weekly' !== ( $fsm_older['repeats'][ $fsm_cart ] ?? null )
		|| array() === $fsm_dates( $fsm_older['meetings'], $fsm_cart )
	) {
		$fail( 'a bundle that did not ask for monthly meetings listed one, or left out the weekly Cart Witnessing meeting.' );
	}
	if (
		'afternoon_witnessing' !== ( $fsm_newer['types'][ $fsm_monthly ] ?? null ) || 'monthly' !== ( $fsm_newer['repeats'][ $fsm_monthly ] ?? null )
		|| array() === $fsm_monthly_dates || $fsm_monthly_dates !== $fsm_dates( $fsm_newer['meetings'], $fsm_monthly )
		|| $fsm_dates( $fsm_older['meetings'], $fsm_cart ) !== $fsm_dates( $fsm_newer['meetings'], $fsm_cart )
	) {
		$fail( 'a bundle that asked for monthly meetings did not list the monthly meeting on its dates.' );
	}
	foreach ( $fsm_newer['meetings'] as $fsm_meeting ) {
		if ( $fsm_monthly === $fsm_meeting['arrangementId'] && ( 'monthly' !== $fsm_meeting['repeat'] || 'afternoon_witnessing' !== $fsm_meeting['type'] || $fsm_elder !== $fsm_meeting['conductorParticipantId'] ) && $fsm_monthly_first === $fsm_meeting['date'] ) {
			$fail( 'the first monthly meeting did not carry its type, its repeat and its first brother.' );
		}
		if ( $fsm_cart === $fsm_meeting['arrangementId'] && ( 'weekly' !== $fsm_meeting['repeat'] || 'cart_witnessing' !== $fsm_meeting['type'] || null !== $fsm_meeting['conductorParticipantId'] ) ) {
			$fail( 'a Cart Witnessing date did not carry its type, or had a conductor.' );
		}
	}

	// A cancelled date that is the fourth and also the last such weekday of
	// its month is still a date of the meeting when it moves from the fourth
	// to the last: it stays cancelled. Moved to the first, it no longer fits.
	$fsm_fitting = '';
	foreach ( \CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern::between( $fsm_fourth, $fsm_today, current_datetime()->modify( '+115 days' )->format( 'Y-m-d' ) ) as $fsm_candidate ) {
		if ( \CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern::is_occurrence( $fsm_last, $fsm_candidate ) ) {
			$fsm_fitting = $fsm_candidate;
			break;
		}
	}
	if ( '' === $fsm_fitting ) {
		$fail( 'no coming month has exactly four of today’s weekday.' );
	}
	$fsm_monthly_cancel = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_date(
		array(
			'arrangementId' => $fsm_monthly,
			'date'          => $fsm_fitting,
			'status'        => 'cancelled',
		)
	);
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_date(
			array(
				'arrangementId' => $fsm_monthly,
				'date'          => current_datetime()->modify( '+1 day' )->format( 'Y-m-d' ),
				'status'        => 'cancelled',
			)
		),
		'invalid_weekday',
		'a date that is not a date of the monthly meeting was cancelled.'
	);
	$fsm_monthly_last = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
		array(
			'id'         => $fsm_monthly,
			'rowVersion' => 1,
			'monthWeek'  => 5,
		)
	);
	$fsm_stored_date  = static fn(): ?array => $wpdb->get_row(
		$wpdb->prepare( 'SELECT status, meeting_type, conductor_participant_id FROM %i WHERE id = %s', Installer::table( 'field_service_meeting_occurrences' ), (string) $fsm_monthly_cancel['overrideId'] ),
		ARRAY_A
	);
	$fsm_kept         = $fsm_stored_date();
	if (
		5 !== $fsm_monthly_last['monthWeek'] || 2 !== $fsm_monthly_last['rowVersion'] || 2 !== count( $fsm_monthly_last['conductorRotation'] )
		|| ! is_array( $fsm_kept ) || 'cancelled' !== $fsm_kept['status'] || 'afternoon_witnessing' !== $fsm_kept['meeting_type']
	) {
		$fail( 'a cancelled date that still fits did not survive a change of the week of the month.' );
	}
	// Changing the meeting to Cart Witnessing clears its brothers and gives
	// its stored date the type.
	$fsm_monthly_cart  = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
		array(
			'id'         => $fsm_monthly,
			'rowVersion' => 2,
			'type'       => 'cart_witnessing',
		)
	);
	$fsm_retyped       = $fsm_stored_date();
	$fsm_rotation_left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE arrangement_id = %s', Installer::table( 'field_service_meeting_rotations' ), $fsm_monthly ) );
	if (
		'cart_witnessing' !== $fsm_monthly_cart['type'] || 'monthly' !== $fsm_monthly_cart['repeat'] || array() !== $fsm_monthly_cart['conductorRotation'] || null !== $fsm_monthly_cart['rotationStartDate']
		|| 0 !== $fsm_rotation_left || ! is_array( $fsm_retyped ) || 'cart_witnessing' !== $fsm_retyped['meeting_type'] || null !== $fsm_retyped['conductor_participant_id'] || 'cancelled' !== $fsm_retyped['status']
	) {
		$fail( 'changing a meeting to Cart Witnessing did not clear its brothers or retype its stored date.' );
	}
	$fsm_monthly_first_week = \CLM\OverseerSuite\Domain\Field_Service_Meetings::save_arrangement(
		array(
			'id'         => $fsm_monthly,
			'rowVersion' => 3,
			'monthWeek'  => 1,
		)
	);
	if ( 1 !== $fsm_monthly_first_week['monthWeek'] || 4 !== $fsm_monthly_first_week['rowVersion'] || null !== $fsm_stored_date() ) {
		$fail( 'a stored date that no longer fits the monthly meeting was not removed.' );
	}

	// The schedule PDF of this month and the next, from today on.
	$fsm_pdf = \CLM\OverseerSuite\Field_Service_Meeting_Schedule_Export::build( (int) current_datetime()->format( 'n' ), (int) current_datetime()->format( 'Y' ), 2 );
	if (
		'application/pdf' !== $fsm_pdf['mime'] || ! str_starts_with( $fsm_pdf['bytes'], '%PDF-' ) || $fsm_pdf['count'] < 2
		|| 1 !== preg_match( '/^clm-field-service-meetings-\d{4}-\d{2}-to-\d{4}-\d{2}\.pdf$/', $fsm_pdf['filename'] )
	) {
		$fail( 'the field service meetings PDF was not built from the real meetings.' );
	}
	$fsm_export = \CLM\OverseerSuite\Domain\Field_Service_Meetings::for_export( current_datetime()->modify( '-20 days' )->format( 'Y-m-d' ), $fsm_six );
	if ( $fsm_today !== $fsm_export['from'] || array() === $fsm_export['rows'] || min( array_column( $fsm_export['rows'], 'date' ) ) < $fsm_today ) {
		$fail( 'the field service meetings export listed a date before today.' );
	}
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Field_Service_Meeting_Schedule_Export::build( (int) current_datetime()->modify( 'first day of -2 months' )->format( 'n' ), (int) current_datetime()->modify( 'first day of -2 months' )->format( 'Y' ), 1 ),
		'invalid_period',
		'a field service meetings PDF was built for a month that is past.'
	);
	\CLM\OverseerSuite\Domain\Field_Service_Meetings::retire_arrangement( $fsm_monthly, array( 'rowVersion' => 4 ) );
	$fsm_monthly = '';
	\CLM\OverseerSuite\Domain\Field_Service_Meetings::retire_arrangement( $fsm_cart, array( 'rowVersion' => 1 ) );
	$fsm_cart = '';

	// Two groups take turns at Cart Witnessing, from today.
	$fsm_turns_api = \CLM\OverseerSuite\Domain\Field_Service_Meetings::class;
	$wpdb->insert(
		$fsm_groups_table,
		array(
			'public_id'     => 'clm-smoke-fsm-group-2',
			'label'         => 'Smoke turns group',
			'display_order' => 997,
			'active'        => 1,
			'created_at'    => $fsm_now,
			'updated_at'    => $fsm_now,
		)
	);
	$fsm_other_group = (int) $wpdb->insert_id;
	$wpdb->insert(
		$fsm_scope_table,
		array(
			'user_id'     => $fsm_user,
			'group_id'    => $fsm_other_group,
			'assigned_at' => $fsm_now,
			'created_at'  => $fsm_now,
		)
	);
	Access::refresh_user_group_cache( $fsm_user );
	$fsm_week        = static fn( int $weeks ): string => current_datetime()->modify( ( $weeks < 0 ? '' : '+' ) . ( 7 * $weeks ) . ' days' )->format( 'Y-m-d' );
	$fsm_turns_saved = $fsm_turns_api::save_arrangement(
		array(
			'type'                => 'cart_witnessing',
			'weekday'             => $fsm_weekday,
			'startTime'           => '23:58',
			'locationLabel'       => 'Zoë’s corner — shops',
			'groupTurns'          => array( $fsm_group, $fsm_other_group ),
			'groupTurnsStartDate' => $fsm_today,
		)
	);
	$fsm_turns       = (string) $fsm_turns_saved['id'];
	$fsm_turns_list  = static function ( mixed $asked = '1' ) use ( $fsm_turns_api, $fsm_today, $fsm_turns ): ?array {
		return array_column( $fsm_turns_api::bundle( $fsm_today, $fsm_today, '1', '1', $asked )['arrangements'], null, 'id' )[ $fsm_turns ] ?? null;
	};
	// Who goes on the first dates: 1 the first group, 2 the other, and - for a date that is not held.
	$fsm_turns_goes = static function ( int $count ) use ( $fsm_turns_list, $fsm_group ): string {
		$goes = '';
		foreach ( array_slice( $fsm_turns_list()['groupTurns']['dates'], 0, $count ) as $date ) {
			$goes .= 'none' !== $date['groupTurn']['skipped'] ? '-' : ( $fsm_group === $date['groupId'] ? '1' : '2' );
		}
		return $goes;
	};
	if (
		0 !== $fsm_turns_saved['groupId'] || 'Groups take turns' !== $fsm_turns_saved['groupName'] || $fsm_today !== $fsm_turns_saved['groupTurns']['startDate']
		|| array( 'Smoke meetings group', 'Smoke turns group' ) !== array_column( $fsm_turns_saved['groupTurns']['groups'], 'name' )
		|| 13 !== count( $fsm_turns_saved['groupTurns']['dates'] ) || $fsm_turns_list() !== $fsm_turns_saved
	) {
		$fail( 'a meeting whose groups take turns did not round-trip through the database.' );
	}
	$fsm_turns_older = $fsm_turns_list( null );
	if ( null !== $fsm_turns_older ) {
		$fail( 'an app that does not know turns was sent a meeting whose groups take turns.' );
	}
	// An assembly next week: that date is skipped by itself, then held anyway.
	$wpdb->insert(
		Installer::table( 'congregation_events' ),
		array(
			'id'              => 'clm-smoke-fsm-event',
			'type'            => 'assembly',
			'label'           => 'Zoë’s assembly — smoke',
			'start_date'      => $fsm_next,
			'end_date'        => $fsm_next,
			'cancels_midweek' => 1,
			'cancels_weekend' => 1,
			'created_at'      => $fsm_now,
			'updated_at'      => $fsm_now,
		)
	);
	$fsm_turns_order = $fsm_turns_goes( 5 );
	$fsm_turns_skip  = $fsm_turns_list()['groupTurns']['dates'][1];
	if (
		'special_week' !== $fsm_turns_skip['groupTurn']['skipped'] || true !== $fsm_turns_skip['groupTurn']['movesOn'] || null !== $fsm_turns_skip['overrideId'] || 'cancelled' !== $fsm_turns_skip['status']
		|| ! in_array( 'Zoë’s assembly — smoke', array_column( $fsm_turns_skip['groupTurn']['events'], 'label' ), true ) || '1-212' !== $fsm_turns_order
	) {
		$fail( 'a week with an assembly was not skipped by itself, or the turns did not move on.' );
	}
	$fsm_turns_held  = $fsm_turns_api::save_date(
		array(
			'arrangementId' => $fsm_turns,
			'date'          => $fsm_next,
			'status'        => 'scheduled',
		)
	);
	$fsm_turns_order = $fsm_turns_goes( 5 );
	if ( $fsm_other_group !== $fsm_turns_held['groupId'] || true !== $fsm_turns_held['groupTurn']['specialWeek'] || false !== $fsm_turns_held['detailsChanged'] || '12121' !== $fsm_turns_order ) {
		$fail( 'a meeting held in a special week did not use a turn.' );
	}
	// The third date is skipped by hand: first it moves the turns on, then its group misses its turn.
	$fsm_turns_cancel = $fsm_turns_api::save_date(
		array(
			'arrangementId' => $fsm_turns,
			'date'          => $fsm_week( 2 ),
			'status'        => 'cancelled',
		)
	);
	$fsm_turns_order  = $fsm_turns_goes( 5 );
	if ( true !== $fsm_turns_cancel['groupTurn']['movesOn'] || '12-12' !== $fsm_turns_order ) {
		$fail( 'a date skipped by hand did not move the turns on.' );
	}
	$fsm_turns_cancel = $fsm_turns_api::save_date(
		array(
			'overrideId'  => $fsm_turns_cancel['overrideId'],
			'rowVersion'  => 1,
			'status'      => 'cancelled',
			'turnMovesOn' => false,
		)
	);
	$fsm_turns_order  = $fsm_turns_goes( 5 );
	if ( false !== $fsm_turns_cancel['groupTurn']['movesOn'] || '12-21' !== $fsm_turns_order ) {
		$fail( 'a group that misses its turn moved the later turns.' );
	}
	// The fourth date is given to the group whose turn it is not.
	$fsm_turns_chosen = $fsm_turns_api::save_date(
		array(
			'arrangementId' => $fsm_turns,
			'date'          => $fsm_week( 3 ),
			'groupId'       => $fsm_group,
		)
	);
	$fsm_turns_order  = $fsm_turns_goes( 5 );
	if ( true !== $fsm_turns_chosen['groupTurn']['chosen'] || $fsm_other_group !== $fsm_turns_chosen['groupTurn']['turnGroupId'] || '12-11' !== $fsm_turns_order || null !== $fsm_turns_list( '0' ) ) {
		$fail( 'a group chosen for one date moved the turns, or an older app was told of it.' );
	}
	// A list that shows another group's turn on that date is refused, and a date given back is stored no more.
	$fsm_expect_error(
		static fn() => $fsm_turns_api::save_date(
			array(
				'overrideId'  => $fsm_turns_chosen['overrideId'],
				'rowVersion'  => 1,
				'status'      => 'cancelled',
				'turnGroupId' => $fsm_group,
			)
		),
		'stale_row',
		'a date was skipped from a list that showed another group.'
	);
	$fsm_turns_back  = $fsm_turns_api::save_date(
		array(
			'overrideId' => $fsm_turns_chosen['overrideId'],
			'rowVersion' => 1,
			'groupId'    => 0,
		)
	);
	$fsm_turns_order = $fsm_turns_goes( 5 );
	if ( null !== $fsm_turns_back['overrideId'] || false !== $fsm_turns_back['changed'] || $fsm_other_group !== $fsm_turns_back['groupId'] || '12-21' !== $fsm_turns_order ) {
		$fail( 'a date given back to the group whose turn it is was still a changed date.' );
	}
	$fsm_turns_api::save_date(
		array(
			'arrangementId' => $fsm_turns,
			'date'          => $fsm_week( 3 ),
			'groupId'       => $fsm_group,
		)
	);
	$fsm_turns_overview = static fn( int $group ): array => array_column(
		array_filter( $fsm_turns_api::overview_for_group( $group, $fsm_today, $fsm_elder ), static fn( array $item ): bool => str_starts_with( $item['key'], $fsm_turns . '|' ) ),
		'date'
	);
	$fsm_turns_cart     = array_filter( $fsm_turns_api::cart_meetings_for_groups( array( $fsm_group ), $fsm_today, $fsm_week( 4 ) ), static fn( array $item ): bool => '23:58' === $item['startTime'] );
	if (
		array( $fsm_today ) !== $fsm_turns_overview( $fsm_group ) || array( $fsm_next ) !== $fsm_turns_overview( $fsm_other_group )
		|| array( $fsm_today, $fsm_week( 3 ), $fsm_week( 4 ) ) !== array_column( $fsm_turns_cart, 'date' )
	) {
		$fail( 'a publisher was not shown exactly the dates his group goes.' );
	}
	// Stored since last week: read and moved on, the answer is the same.
	$wpdb->update( Installer::table( 'field_service_meeting_arrangements' ), array( 'group_turns_start_date' => $fsm_week( -1 ) ), array( 'id' => $fsm_turns ) );
	// Turns without a meeting, as an older plugin leaves them behind, are cleared away then.
	$wpdb->insert(
		Installer::table( 'field_service_meeting_group_turns' ),
		array(
			'arrangement_id' => 'clm-smoke-fsm-gone',
			'position'       => 0,
			'group_id'       => $fsm_group,
		)
	);
	$fsm_turns_before = $fsm_turns_list();
	$fsm_turns_moved  = Access::with_provisioning_lock( static fn(): int => $fsm_turns_api::roll_group_turns() );
	if ( 0 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE arrangement_id = %s', Installer::table( 'field_service_meeting_group_turns' ), 'clm-smoke-fsm-gone' ) ) ) {
		$fail( 'turns that belong to no meeting were kept.' );
	}
	if (
		$fsm_today !== $fsm_turns_before['groupTurns']['startDate'] || array( $fsm_other_group, $fsm_group ) !== array_column( $fsm_turns_before['groupTurns']['groups'], 'id' )
		|| $fsm_turns_moved < 1 || $fsm_turns_list() !== $fsm_turns_before || 1 !== $fsm_turns_before['rowVersion']
		|| $fsm_today !== $wpdb->get_var( $wpdb->prepare( 'SELECT group_turns_start_date FROM %i WHERE id = %s', Installer::table( 'field_service_meeting_arrangements' ), $fsm_turns ) )
		|| $fsm_other_group !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE arrangement_id = %s AND position = 0', Installer::table( 'field_service_meeting_group_turns' ), $fsm_turns ) )
	) {
		$fail( 'moving the first turn on changed what is shown, or was not stored.' );
	}
	// So does a change to one of the groups, before it is made. It raises the row version: a list from an older page is refused.
	$wpdb->update( Installer::table( 'field_service_meeting_arrangements' ), array( 'group_turns_start_date' => $fsm_week( -2 ) ), array( 'id' => $fsm_turns ) );
	$fsm_turns_before = $fsm_turns_list();
	\CLM\OverseerSuite\Domain\Db::transaction( static fn() => $fsm_turns_api::leave_past_turns( $fsm_group ) );
	if (
		array( 'rowVersion' => 2 ) + $fsm_turns_list() !== array( 'rowVersion' => 2 ) + $fsm_turns_before || 2 !== $fsm_turns_list()['rowVersion']
		|| $fsm_today !== $wpdb->get_var( $wpdb->prepare( 'SELECT group_turns_start_date FROM %i WHERE id = %s', Installer::table( 'field_service_meeting_arrangements' ), $fsm_turns ) )
	) {
		$fail( 'leaving the turns that are over behind changed what is shown, or was not stored.' );
	}
	// Another weekday keeps the group that is next, and one group for good takes the stored dates.
	$fsm_turns_day = $fsm_turns_api::save_arrangement(
		array(
			'id'         => $fsm_turns,
			'rowVersion' => 2,
			'weekday'    => 7 === $fsm_weekday ? 1 : $fsm_weekday + 1,
		)
	);
	if ( current_datetime()->modify( '+1 day' )->format( 'Y-m-d' ) !== $fsm_turns_day['groupTurns']['startDate'] || $fsm_other_group !== $fsm_turns_day['groupTurns']['groups'][0]['id'] ) {
		$fail( 'another weekday did not keep the group that goes next.' );
	}
	$fsm_turns_stored = $fsm_turns_api::save_date(
		array(
			'arrangementId' => $fsm_turns,
			'date'          => $fsm_turns_day['groupTurns']['startDate'],
			'status'        => 'cancelled',
		)
	);
	$fsm_turns_joined = \CLM\OverseerSuite\Domain\Db::transaction( static fn(): int => $fsm_turns_api::combine_group_turns( $fsm_other_group, $fsm_group, gmdate( 'Y-m-d H:i:s' ) ) );
	$fsm_turns_one    = $fsm_turns_list();
	if ( 1 !== $fsm_turns_joined || 4 !== $fsm_turns_one['rowVersion'] || array( $fsm_group ) !== array_column( $fsm_turns_one['groupTurns']['groups'], 'id' ) ) {
		$fail( 'combining two groups did not give one group the turns of both.' );
	}
	$fsm_expect_error(
		static fn() => $fsm_turns_api::save_arrangement(
			array(
				'id'         => $fsm_turns,
				'rowVersion' => 4,
				'groupTurns' => array(),
			)
		),
		'invalid_request',
		'the turns ended without a group for the meeting.'
	);
	$fsm_turns_off   = $fsm_turns_api::save_arrangement(
		array(
			'id'         => $fsm_turns,
			'rowVersion' => 4,
			'groupTurns' => array(),
			'groupId'    => $fsm_group,
		)
	);
	$fsm_turns_row   = $wpdb->get_row( $wpdb->prepare( 'SELECT group_id, turn_moves_on, status FROM %i WHERE id = %s', Installer::table( 'field_service_meeting_occurrences' ), (string) $fsm_turns_stored['overrideId'] ), ARRAY_A );
	$fsm_turns_older = $fsm_turns_list( null );
	if (
		null !== $fsm_turns_off['groupTurns'] || $fsm_group !== $fsm_turns_off['groupId'] || null === $fsm_turns_older
		|| ! is_array( $fsm_turns_row ) || $fsm_group !== (int) $fsm_turns_row['group_id'] || 0 !== (int) $fsm_turns_row['turn_moves_on'] || 'cancelled' !== $fsm_turns_row['status']
		|| 0 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE arrangement_id = %s', Installer::table( 'field_service_meeting_group_turns' ), $fsm_turns ) )
	) {
		$fail( 'a meeting whose groups no longer take turns was not one group’s with all its dates.' );
	}
	$fsm_turns_api::retire_arrangement( $fsm_turns, array( 'rowVersion' => 5 ) );
	$fsm_turns = '';
	$wpdb->delete( Installer::table( 'congregation_events' ), array( 'id' => 'clm-smoke-fsm-event' ) );
	$wpdb->delete(
		$fsm_scope_table,
		array(
			'user_id'  => $fsm_user,
			'group_id' => $fsm_other_group,
		)
	);
	$wpdb->delete( $fsm_groups_table, array( 'id' => $fsm_other_group ) );
	$fsm_other_group = 0;
	Access::refresh_user_group_cache( $fsm_user );

	// Shepherding: an elder and a ministerial servant visit; the servant sees it.
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Shepherding_Calls::save(
			array(
				'visitDate'              => $fsm_next,
				'householdParticipantId' => $fsm_household,
				'visitorParticipantIds'  => array( $fsm_servant ),
			)
		),
		'visitors_required',
		'a shepherding call with one visitor was accepted.'
	);
	$fsm_saved_call = \CLM\OverseerSuite\Domain\Shepherding_Calls::save(
		array(
			'visitDate'              => $fsm_next,
			'householdParticipantId' => $fsm_household,
			'status'                 => 'planned',
			'visitorParticipantIds'  => array( $fsm_elder, $fsm_servant ),
			'notes'                  => $fsm_text,
		)
	);
	$fsm_call       = (string) $fsm_saved_call['id'];
	if ( $fsm_text !== $fsm_saved_call['notes'] || 'Hlengiwe Dlamini' !== $fsm_saved_call['householdName'] || 2 !== count( $fsm_saved_call['visitors'] ) ) {
		$fail( 'a shepherding call did not round-trip through the database.' );
	}
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Shepherding_Calls::save(
			array(
				'id'                     => $fsm_call,
				'rowVersion'             => 1,
				'householdParticipantId' => $fsm_servant,
			)
		),
		'visitor_not_eligible',
		'a visiting brother was saved as the household visited.'
	);
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Shepherding_Calls::save(
			array(
				'visitDate'               => current_datetime()->modify( '+181 days' )->format( 'Y-m-d' ),
				'householdParticipantIds' => array( $fsm_household ),
				'visitorParticipantIds'   => array( $fsm_elder, $fsm_servant ),
			)
		),
		'date_out_of_range',
		'a shepherding call was saved outside the window the screens list.'
	);
	$fsm_tbd = \CLM\OverseerSuite\Domain\Shepherding_Calls::save(
		array(
			'visitDate'               => null,
			'householdParticipantIds' => array( $fsm_household ),
			'visitorParticipantIds'   => array( $fsm_elder, $fsm_servant ),
		)
	);
	if ( null !== $fsm_tbd['visitDate'] || array( $fsm_household ) !== array_column( $fsm_tbd['households'], 'participantId' ) ) {
		$fail( 'a Date TBD shepherding call did not round-trip through the database.' );
	}
	// Older clients never ask for undated calls and cannot read them.
	if (
		in_array( (string) $fsm_tbd['id'], array_column( \CLM\OverseerSuite\Domain\Shepherding_Calls::bundle()['calls'], 'id' ), true )
		|| ! in_array( (string) $fsm_tbd['id'], array_column( \CLM\OverseerSuite\Domain\Shepherding_Calls::bundle( null, null, '1' )['calls'], 'id' ), true )
	) {
		$fail( 'a Date TBD shepherding call was listed without undated=1, or not listed with it.' );
	}
	// The same on the visiting brother's Overview (GET /assignments): dated visits only without
	// undated=1; with it the Date TBD visit comes first.
	$fsm_overview_to = current_datetime()->modify( '+30 days' )->format( 'Y-m-d' );
	if (
		array( $fsm_call ) !== array_column( \CLM\OverseerSuite\Domain\Shepherding_Calls::visits_for_visitor( $fsm_servant, $fsm_today, $fsm_overview_to ), 'id' )
		|| array( (string) $fsm_tbd['id'], $fsm_call ) !== array_column( \CLM\OverseerSuite\Domain\Shepherding_Calls::visits_for_visitor( $fsm_servant, $fsm_today, $fsm_overview_to, true ), 'id' )
	) {
		$fail( 'a Date TBD shepherding visit reached an Overview without undated=1, or was not first with it.' );
	}
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Shepherding_Calls::save(
			array(
				'id'         => (string) $fsm_tbd['id'],
				'rowVersion' => 1,
				'status'     => 'completed',
			)
		),
		'date_required',
		'a shepherding call with no date was marked done.'
	);
	\CLM\OverseerSuite\Domain\Shepherding_Calls::delete( (string) $fsm_tbd['id'], array( 'rowVersion' => 1 ) );
	$fsm_cipher = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT notes_encrypted FROM %i WHERE id = %s', Installer::table( 'shepherding_calls' ), $fsm_call ) );
	if ( '' === $fsm_cipher || str_contains( $fsm_cipher, 'back door' ) ) {
		$fail( 'shepherding notes were not stored encrypted.' );
	}
	$fsm_bundle_calls = array_column( \CLM\OverseerSuite\Domain\Shepherding_Calls::bundle()['calls'], null, 'id' );
	$fsm_bundle_notes = $fsm_bundle_calls[ $fsm_call ]['notes'] ?? null;
	if ( $fsm_text !== $fsm_bundle_notes ) {
		$fail( 'the shepherding bundle did not return the call with its notes.' );
	}
	$fsm_visits = \CLM\OverseerSuite\Domain\Shepherding_Calls::visits_for_visitor( $fsm_servant, $fsm_today, current_datetime()->modify( '+30 days' )->format( 'Y-m-d' ) );
	if (
		array( $fsm_call ) !== array_column( $fsm_visits, 'id' ) || array( 'Zoë Elder' ) !== $fsm_visits[0]['otherVisitors']
		|| str_contains( (string) wp_json_encode( $fsm_visits ), 'back door' )
		|| array() !== \CLM\OverseerSuite\Domain\Shepherding_Calls::visits_for_visitor( $fsm_household, $fsm_today, $fsm_next )
	) {
		$fail( 'a visiting brother did not see exactly his own visit without the notes.' );
	}
	// An elder's own phone gets no call that visits his Emergency family, nor may it save one (plugin 0.1.333).
	$fsm_as_elder = static fn( callable $callback ): array => \CLM\OverseerSuite\Domain\Shepherding_Calls::as_mobile_device( 'clm-smoke-fsm-phone', $fsm_elder, $callback );
	$fsm_seen     = static fn(): array => array_column( $fsm_as_elder( static fn(): array => \CLM\OverseerSuite\Domain\Shepherding_Calls::bundle() )['calls'], 'id' );
	$fsm_listed   = static fn(): array => array_column( $fsm_as_elder( static fn(): array => \CLM\OverseerSuite\Domain\Shepherding_Calls::overview() )['publishers'], 'id' );
	if ( ! in_array( $fsm_call, $fsm_seen(), true ) || ! in_array( $fsm_household, $fsm_listed(), true ) ) {
		$fail( 'an elder did not see a call that visits somebody outside his family.' );
	}
	$fsm_family = array( 'family_id' => 'clm-smoke-fsm-family' );
	$wpdb->insert(
		Installer::table( 'emergency_families' ),
		array(
			'id'         => $fsm_family['family_id'],
			'group_id'   => $fsm_group,
			'name'       => 'Smoke family',
			'created_at' => $fsm_now,
			'updated_at' => $fsm_now,
		)
	);
	foreach ( array( $fsm_elder, $fsm_household ) as $fsm_person ) {
		$wpdb->insert(
			Installer::table( 'emergency_family_members' ),
			array(
				'id'             => $fsm_person . '-member',
				'participant_id' => $fsm_person,
				'created_at'     => $fsm_now,
			) + $fsm_family
		);
	}
	if ( in_array( $fsm_call, $fsm_seen(), true ) || in_array( $fsm_household, $fsm_listed(), true ) ) {
		$fail( 'an elder saw a shepherding call that visits his family.' );
	}
	$fsm_expect_error(
		static fn() => $fsm_as_elder(
			static fn(): array => \CLM\OverseerSuite\Domain\Shepherding_Calls::save(
				array(
					'id'         => $fsm_call,
					'rowVersion' => 1,
					'notes'      => 'Changed',
				)
			)
		),
		'shepherding_own_call',
		'an elder changed a shepherding call that visits his family.'
	);
	$wpdb->delete( Installer::table( 'emergency_family_members' ), $fsm_family );
	$wpdb->delete( Installer::table( 'emergency_families' ), array( 'id' => $fsm_family['family_id'] ) );
	// A publisher named on a meeting or a call cannot be deleted.
	$fsm_delete_row = new ReflectionMethod( \CLM\OverseerSuite\Domain\Participants::class, 'delete_row' );
	$fsm_leaders    = new ReflectionMethod( \CLM\OverseerSuite\Domain\Participants::class, 'lock_live_group_leadership_collection' );
	foreach ( array( $fsm_household, $fsm_elder ) as $fsm_person ) {
		$fsm_person_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $fsm_people_table, $fsm_person ), ARRAY_A );
		$fsm_expect_error(
			static fn() => \CLM\OverseerSuite\Domain\Db::transaction(
				static fn() => $fsm_delete_row->invoke( null, $fsm_person, $fsm_person_row, $fsm_leaders->invoke( null ) )
			),
			'participant_has_history',
			'a publisher named on a meeting or a shepherding call was deleted.'
		);
	}
	$fsm_done = \CLM\OverseerSuite\Domain\Shepherding_Calls::save(
		array(
			'id'         => $fsm_call,
			'rowVersion' => 1,
			'status'     => 'completed',
		)
	);
	if ( 2 !== $fsm_done['rowVersion'] || $fsm_text !== $fsm_done['notes'] ) {
		$fail( 'marking a shepherding call done changed more than its status.' );
	}
	\CLM\OverseerSuite\Domain\Shepherding_Calls::delete( $fsm_call, array( 'rowVersion' => 2 ) );
	$fsm_call = '';
	// Last visits: a publisher who is due is skipped for 12 months, once for everybody, and the skip is undone.
	$skip_of     = static fn( array $overview ): array => array_column( $overview['publishers'], null, 'id' )[ $fsm_household ] ?? array();
	$skip_before = \CLM\OverseerSuite\Domain\Shepherding_Calls::overview();
	$skip_until  = $skip_before['skipUntil'];
	if ( true !== ( $skip_of( $skip_before )['due'] ?? null ) || null !== $skip_of( $skip_before )['skippedUntil'] ) {
		$fail( 'a publisher with no visit recorded was not due.' );
	}
	// The same request again (a second person, or an answer that was lost) changes nothing.
	foreach ( array( 1, 2 ) as $skip_time ) {
		$skip_after = $skip_of(
			\CLM\OverseerSuite\Domain\Shepherding_Calls::set_skip(
				$fsm_household,
				array(
					'skip'         => true,
					'skippedUntil' => $skip_until,
				)
			)
		);
		$skip_rows  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE participant_id = %s AND skipped_until = %s', Installer::table( 'shepherding_visit_skips' ), $fsm_household, $skip_until ) );
		if ( false !== $skip_after['due'] || $skip_until !== $skip_after['skippedUntil'] || null !== $skip_after['lastVisitDate'] || 1 !== $skip_rows ) {
			$fail( 'a skipped publisher is not shown as skipped, once (' . $skip_time . ').' );
		}
	}
	\CLM\OverseerSuite\Domain\Shepherding_Calls::purge_skips();
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Shepherding_Calls::set_skip(
			$fsm_household,
			array(
				'skip'         => false,
				'skippedUntil' => $fsm_today,
			)
		),
		'stale_row',
		'a skip until another day than the one shown was undone.'
	);
	$skip_after = $skip_of(
		\CLM\OverseerSuite\Domain\Shepherding_Calls::set_skip(
			$fsm_household,
			array(
				'skip'         => false,
				'skippedUntil' => $skip_until,
			)
		)
	);
	if ( true !== $skip_after['due'] || null !== $skip_after['skippedUntil'] ) {
		$fail( 'undoing a skip did not make the publisher due again.' );
	}
	\CLM\OverseerSuite\Domain\Field_Service_Meetings::retire_arrangement( $fsm_arrangement, array( 'rowVersion' => 2 ) );
	$fsm_arrangement = '';
	\CLM\OverseerSuite\Domain\Field_Service_Meetings::retire_arrangement( $fsm_whole, array( 'rowVersion' => 1 ) );
	$fsm_rotation_left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE arrangement_id = %s', Installer::table( 'field_service_meeting_rotations' ), $fsm_whole ) );
	$fsm_whole         = '';
	if ( 0 !== $fsm_rotation_left ) {
		$fail( 'retiring a rotating meeting left its rotation behind.' );
	}

	// Public witnessing (schema 1.0.82) with the same people: the notes are encrypted, the last
	// place goes to one person, a shift another request holds is waited for and not booked past,
	// only people on a shift see its names, a cancelled date and a lost approval end bookings, and
	// bookings go 12 months after the shift.
	$fsm_witnessing = \CLM\OverseerSuite\Domain\Public_Witnessing::class;
	$pw_bookings    = Installer::table( 'public_witnessing_reservations' );
	$pw_shifts      = Installer::table( 'public_witnessing_shifts' );
	foreach ( array( $fsm_elder, $fsm_servant ) as $fsm_person ) {
		$fsm_witnessing::set_approval( $fsm_person, array( 'approved' => true ) );
	}
	// As long as the form allows, in letters of three bytes each (schema 1.0.83).
	$pw_long = str_repeat( '’', 120 );
	$pw_wide = (string) $fsm_witnessing::create_location(
		array(
			'name'    => $pw_long,
			'address' => str_repeat( '’', 200 ),
		)
	)['id'];
	if ( $pw_long !== $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %s', Installer::table( 'public_witnessing_locations' ), $pw_wide ) ) ) {
		$fail( 'a public witnessing location with the longest name did not round-trip through the database.' );
	}
	$wpdb->delete( Installer::table( 'public_witnessing_locations' ), array( 'id' => $pw_wide ), array( '%s' ) );
	$pw_location = (string) $fsm_witnessing::create_location(
		array(
			'name'    => 'Zoë’s corner',
			'address' => '1 Rail Road',
			'notes'   => $fsm_text,
		)
	)['id'];
	$pw_cipher   = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT notes_encrypted FROM %i WHERE id = %s', Installer::table( 'public_witnessing_locations' ), $pw_location ) );
	if ( '' === $pw_cipher || str_contains( $pw_cipher, 'back door' ) ) {
		$fail( 'the notes of a public witnessing location were not encrypted.' );
	}
	$pw_shift = (string) $fsm_witnessing::create_shift(
		array(
			'locationId' => $pw_location,
			'recurrence' => 'weekly',
			'weekday'    => $fsm_weekday,
			'startTime'  => '09:30',
			'endTime'    => '11:00',
			'capacity'   => 1,
		)
	)['id'];
	$pw_count = static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE shift_id = %s', $pw_bookings, $pw_shift ) );
	$pw_date  = array( 'date' => $fsm_next );

	// Another request holds the shift: this one waits, gives up and books nothing.
	$pw_other = new wpdb( ...array_map( static fn ( string $name ): string => (string) constant( $name ), array( 'DB_USER', 'DB_PASSWORD', 'DB_NAME', 'DB_HOST' ) ) );
	$pw_other->query( 'START TRANSACTION' );
	$pw_held       = $pw_other->get_var( $pw_other->prepare( 'SELECT id FROM %i WHERE id = %s FOR UPDATE', $pw_shifts, $pw_shift ) );
	$pw_suppressed = $wpdb->suppress_errors( true );
	$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
	$pw_waited = null;
	try {
		$fsm_witnessing::book( $fsm_elder, $pw_shift, $pw_date );
	} catch ( \Throwable $pw_error ) {
		$pw_waited = $pw_error;
	}
	$pw_other->query( 'ROLLBACK' );
	$pw_other->close();
	$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = DEFAULT' );
	$wpdb->suppress_errors( $pw_suppressed );
	$pw_booked_count = $pw_count();
	if ( $pw_shift !== $pw_held || null === $pw_waited || $pw_waited instanceof \CLM\OverseerSuite\Domain\Domain_Error || 0 !== $pw_booked_count ) {
		$fail( 'a public witnessing shift was booked while another request held it.' );
	}

	$pw_booked = $fsm_witnessing::book( $fsm_elder, $pw_shift, $pw_date )['shift'];
	if ( ! is_array( $pw_booked ) || true !== $pw_booked['booked'] || array() !== $pw_booked['names'] || $fsm_text !== $pw_booked['locationNotes'] || 'Zoë’s corner' !== $pw_booked['locationName'] ) {
		$fail( 'a public witnessing booking did not round-trip through the database.' );
	}
	$fsm_witnessing::book( $fsm_elder, $pw_shift, $pw_date );
	$fsm_expect_error( static fn() => $fsm_witnessing::book( $fsm_servant, $pw_shift, $pw_date ), 'public_witnessing_full', 'a full public witnessing shift was booked.' );
	$fsm_expect_error( static fn() => $fsm_witnessing::publisher_bundle( $fsm_household ), 'public_witnessing_not_approved', 'a publisher without the approval saw the public witnessing shifts.' );
	$pw_seen         = static function ( string $person ) use ( $fsm_witnessing, $pw_shift, $fsm_next ): array {
		foreach ( $fsm_witnessing::publisher_bundle( $person )['shifts'] as $shift ) {
			if ( $pw_shift === $shift['shiftId'] && $fsm_next === $shift['date'] ) {
				return $shift;
			}
		}
		return array();
	};
	$pw_booked_count = $pw_count();
	if ( 1 !== $pw_booked_count || 0 !== ( $pw_seen( $fsm_servant )['freePlaces'] ?? null ) || array( 'Zoë Elder' ) !== $pw_seen( $fsm_servant )['names'] ) {
		$fail( 'a public witnessing shift was booked twice, or did not show an approved publisher who is on it.' );
	}
	$fsm_witnessing::update_shift(
		$pw_shift,
		array(
			'rowVersion' => 1,
			'capacity'   => 2,
		)
	);
	$fsm_witnessing::assign( $pw_shift, $pw_date + array( 'participantId' => $fsm_servant ) );
	if ( array( 'Sipho Servant' ) !== $pw_seen( $fsm_elder )['names'] || array( $pw_shift ) !== array_column( $fsm_witnessing::own_shifts( $fsm_servant, $fsm_today ), 'shiftId' ) ) {
		$fail( 'two people on a public witnessing shift did not see each other, or their own Overview.' );
	}

	// Cancelling the date asks first; the answer ends both bookings.
	$pw_cancel       = $pw_date + array(
		'cancelled'  => true,
		'rowVersion' => 2,
	);
	$pw_question     = $fsm_witnessing::set_date_cancelled( $pw_shift, $pw_cancel );
	$pw_booked_count = $pw_count();
	if ( false !== $pw_question['saved'] || 2 !== $pw_booked_count ) {
		$fail( 'cancelling a public witnessing date with people on it did not ask first.' );
	}
	$pw_cancelled    = $fsm_witnessing::set_date_cancelled( $pw_shift, $pw_cancel + array( 'questionToken' => $pw_question['question']['token'] ) );
	$pw_booked_count = $pw_count();
	if ( true !== $pw_cancelled['saved'] || 0 !== $pw_booked_count || array() !== $pw_seen( $fsm_elder ) ) {
		$fail( 'a cancelled public witnessing date kept its bookings or stayed on the list.' );
	}

	// Two weeks on: losing the approval frees the place; an old booking goes, a newer one stays.
	$pw_later = array( 'date' => current_datetime()->modify( '+14 days' )->format( 'Y-m-d' ) );
	$fsm_witnessing::book( $fsm_elder, $pw_shift, $pw_later );
	$fsm_witnessing::book( $fsm_servant, $pw_shift, $pw_later );
	$wpdb->update( $fsm_people_table, array( 'is_approved_public_witnessing' => 0 ), array( 'id' => $fsm_servant ) );
	$pw_ended        = $fsm_witnessing::end_unentitled();
	$pw_booked_count = $pw_count();
	if ( 1 > $pw_ended || 1 !== $pw_booked_count ) {
		$fail( 'a publisher who lost the public witnessing approval kept a coming booking.' );
	}
	foreach ( array( '-13 months', '-11 months' ) as $pw_index => $pw_age ) {
		$wpdb->insert(
			$pw_bookings,
			array(
				'id'             => 'clm-smoke-pw-' . $pw_index,
				'shift_id'       => $pw_shift,
				'shift_date'     => current_datetime()->modify( $pw_age )->format( 'Y-m-d' ),
				'start_time'     => '09:30',
				'end_time'       => '11:00',
				'participant_id' => $fsm_elder,
				'created_at'     => $fsm_now,
			)
		);
	}
	$fsm_witnessing::purge_retention();
	$pw_left         = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE shift_id = %s AND shift_date < %s', $pw_bookings, $pw_shift, $fsm_today ) );
	$pw_booked_count = $pw_count();
	if ( array( 'clm-smoke-pw-1' ) !== $pw_left || 2 !== $pw_booked_count ) {
		$fail( 'the public witnessing clean-up did not delete exactly the bookings of more than 12 months ago.' );
	}

	// Taking the approval back on the page asks first, and then ends the coming booking only.
	$pw_unapprove    = array( 'approved' => false );
	$pw_question     = $fsm_witnessing::set_approval( $fsm_elder, $pw_unapprove );
	$pw_booked_count = $pw_count();
	if ( false !== $pw_question['saved'] || 2 !== $pw_booked_count ) {
		$fail( 'taking back a public witnessing approval with a coming booking did not ask first.' );
	}
	$pw_unapproved   = $fsm_witnessing::set_approval( $fsm_elder, $pw_unapprove + array( 'questionToken' => $pw_question['question']['token'] ) );
	$pw_booked_count = $pw_count();
	if ( true !== $pw_unapproved['saved'] || 1 !== $pw_booked_count || $fsm_witnessing::is_participant_approved( $fsm_elder ) ) {
		$fail( 'taking back a public witnessing approval did not end the coming booking.' );
	}
} catch ( \Throwable $fsm_error ) {
	$fail( 'meetings for field service or shepherding calls failed against the real database: ' . $fsm_error->getMessage() );
} finally {
	wp_set_current_user( $previous_user );
	if ( '' !== $fsm_call ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE call_id = %s', Installer::table( 'shepherding_call_households' ), $fsm_call ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE call_id = %s', Installer::table( 'shepherding_call_visitors' ), $fsm_call ) );
		$wpdb->delete( Installer::table( 'emergency_family_members' ), array( 'family_id' => 'clm-smoke-fsm-family' ) );
		$wpdb->delete( Installer::table( 'emergency_families' ), array( 'id' => 'clm-smoke-fsm-family' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', Installer::table( 'shepherding_calls' ), $fsm_call ) );
	}
	foreach ( array( $fsm_arrangement, $fsm_whole, $fsm_monthly, $fsm_cart, $fsm_turns ) as $fsm_leftover ) {
		if ( '' !== $fsm_leftover ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE arrangement_id = %s', Installer::table( 'field_service_meeting_occurrences' ), $fsm_leftover ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE arrangement_id = %s', Installer::table( 'field_service_meeting_rotations' ), $fsm_leftover ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE arrangement_id = %s', Installer::table( 'field_service_meeting_group_turns' ), $fsm_leftover ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', Installer::table( 'field_service_meeting_arrangements' ), $fsm_leftover ) );
		}
	}
	foreach ( array( $fsm_elder, $fsm_servant, $fsm_household ) as $fsm_person ) {
		$wpdb->delete( Installer::table( 'public_witnessing_reservations' ), array( 'participant_id' => $fsm_person ), array( '%s' ) );
		$wpdb->delete( Installer::table( 'shepherding_visit_skips' ), array( 'participant_id' => $fsm_person ), array( '%s' ) );
		$wpdb->delete( $fsm_people_table, array( 'id' => $fsm_person ), array( '%s' ) );
	}
	if ( '' !== $pw_location ) {
		$wpdb->delete( Installer::table( 'public_witnessing_shifts' ), array( 'location_id' => $pw_location ), array( '%s' ) );
		$wpdb->delete( Installer::table( 'public_witnessing_locations' ), array( 'id' => $pw_location ), array( '%s' ) );
	}
	$wpdb->delete( $fsm_scope_table, array( 'user_id' => $fsm_user ), array( '%d' ) );
	wp_delete_user( $fsm_user );
	$wpdb->delete( Installer::table( 'congregation_events' ), array( 'id' => 'clm-smoke-fsm-event' ), array( '%s' ) );
	$wpdb->delete( $fsm_groups_table, array( 'id' => $fsm_group ), array( '%d' ) );
	if ( 0 !== $fsm_other_group ) {
		$wpdb->delete( $fsm_groups_table, array( 'id' => $fsm_other_group ), array( '%d' ) );
	}
}

// Meeting attendance in person and online against the real database (schema
// 1.0.81): an attendant fills an empty count and cannot change someone else's,
// a save over a change nobody saw is refused, a count of zero is not "not
// entered", a skip reason keeps its letters, and the counts stay when the
// publisher who entered them is forgotten.
$att_table  = Installer::table( 'meeting_attendance' );
$att_people = array( 'clm-smoke-att-one', 'clm-smoke-att-two' );
$att_week   = \CLM\OverseerSuite\Domain\Meeting_Attendance::entry_window()['from'];
$att_read   = static function () use ( $wpdb, $att_table, $att_week ): array {
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE week_start = %s AND meeting_kind = 'midweek'", $att_table, $att_week ), ARRAY_A );
	return array_merge( array_fill_keys( array( 'attendance', 'in_person_attendance', 'online_attendance', 'in_person_participant_id', 'online_participant_id', 'skip_reason' ), null ), is_array( $row ) ? $row : array() );
};
$att_save   = static function ( ?string $attendant, string $date, array $counts, array $seen, bool $skipped = false, ?string $reason = null ) use ( $att_week ): array {
	return \CLM\OverseerSuite\Domain\Meeting_Attendance::as_mobile_device(
		'clm-smoke-att-device',
		static fn(): array => \CLM\OverseerSuite\Domain\Meeting_Attendance::save(
			array(
				'month'    => (int) substr( $date, 5, 2 ),
				'year'     => (int) substr( $date, 0, 4 ),
				'meetings' => array(
					array(
						'kind'               => 'midweek',
						'weekStart'          => $att_week,
						'attendance'         => null,
						'inPersonAttendance' => $counts[0],
						'onlineAttendance'   => $counts[1],
						'skipped'            => $skipped,
						'skipReason'         => $reason,
						'expected'           => array(
							'attendance'         => null === $seen[0] && null === $seen[1] ? null : (int) $seen[0] + (int) $seen[1],
							'inPersonAttendance' => $seen[0],
							'onlineAttendance'   => $seen[1],
							'skipped'            => false,
							'skipReason'         => null,
						),
					),
				),
			),
			true
		),
		$attendant,
		null !== $attendant
	);
};
if ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE week_start = %s AND meeting_kind = 'midweek'", $att_table, $att_week ) ) ) {
	$fail( 'the attendance fixture week already has a count.' );
}
try {
	$att_date = '';
	foreach ( array( $att_week, gmdate( 'Y-m-d', (int) strtotime( $att_week . ' +6 days UTC' ) ) ) as $att_day ) {
		foreach ( \CLM\OverseerSuite\Domain\Meeting_Attendance::as_mobile_device( 'clm-smoke-att-device', static fn(): array => \CLM\OverseerSuite\Domain\Meeting_Attendance::month( (int) substr( $att_day, 5, 2 ), (int) substr( $att_day, 0, 4 ) ) )['meetings'] as $att_meeting ) {
			if ( 'midweek' === $att_meeting['kind'] && $att_week === $att_meeting['weekStart'] ) {
				$att_date = (string) $att_meeting['date'];
			}
		}
	}
	if ( '' === $att_date ) {
		$fail( 'last week has no midweek meeting to enter attendance for.' );
	}
	$att_save( $att_people[0], $att_date, array( 71, null ), array( null, null ) );
	$att_save( $att_people[1], $att_date, array( 71, 0 ), array( 71, null ) );
	$att_row = $att_read();
	if (
		array( 71, 71, 0 ) !== array( (int) $att_row['attendance'], (int) $att_row['in_person_attendance'], null === $att_row['online_attendance'] ? null : (int) $att_row['online_attendance'] )
		|| array( $att_people[0], $att_people[1] ) !== array( $att_row['in_person_participant_id'], $att_row['online_participant_id'] )
	) {
		$fail( 'the counts of two attendants were not stored side by side.' );
	}
	foreach (
		array(
			'attendance_locked'  => static fn() => $att_save( $att_people[1], $att_date, array( 72, 0 ), array( 71, 0 ) ),
			'attendance_changed' => static fn() => $att_save( null, $att_date, array( 60, null ), array( 59, null ) ),
		) as $att_code => $att_call
	) {
		$att_got = 'no refusal';
		try {
			$att_call();
		} catch ( \CLM\OverseerSuite\Domain\Domain_Error $att_refusal ) {
			$att_got = $att_refusal->error_code();
		}
		if ( $att_code !== $att_got || $att_read() !== $att_row ) {
			$fail( sprintf( 'an attendance save that needs %s answered %s or changed the row.', $att_code, $att_got ) );
		}
	}
	if (
		array(
			'count' => 1,
			'first' => $att_date,
			'last'  => $att_date,
		) !== \CLM\OverseerSuite\Domain\Meeting_Attendance::counts_entered_by( $att_people[1] )
	) {
		$fail( 'the counts a publisher entered were not found for the personal data export.' );
	}
	foreach ( $att_people as $att_person ) {
		\CLM\OverseerSuite\Domain\Meeting_Attendance::release_counts( $att_person );
	}
	$att_after = $att_read();
	if ( null !== $att_after['in_person_participant_id'] || null !== $att_after['online_participant_id'] || 71 !== (int) $att_after['in_person_attendance'] ) {
		$fail( 'forgetting who entered a count did not keep the count.' );
	}
	$att_save( null, $att_date, array( null, null ), array( 71, 0 ), true, 'Geen vergadering — reën' );
	$att_after = $att_read();
	if ( 'Geen vergadering — reën' !== $att_after['skip_reason'] || null !== $att_after['attendance'] || null !== $att_after['in_person_attendance'] || null !== $att_after['online_attendance'] ) {
		$fail( 'a meeting that was not held did not lose its counts or keep its reason.' );
	}
} catch ( \Throwable $att_error ) {
	$fail( 'meeting attendance failed against the real database: ' . $att_error->getMessage() );
} finally {
	$wpdb->delete(
		$att_table,
		array(
			'week_start'   => $att_week,
			'meeting_kind' => 'midweek',
		)
	);
}

// The Memorial's attendance and partakers against the real database (schema
// 1.0.85): saved apart from the meetings, never more partakers than people, and
// gone again when every count is emptied.
$mem_table = Installer::table( 'memorial_attendance' );
$mem_year  = 2001;
$mem_save  = static fn( array $counts, array $seen, bool $may_write_partakers = true ): array => \CLM\OverseerSuite\Domain\Meeting_Attendance::as_mobile_device(
	'clm-smoke-mem-device',
	static fn(): array => \CLM\OverseerSuite\Domain\Memorial_Attendance::save(
		array_combine( array( 'date', 'inPersonAttendance', 'onlineAttendance', 'partakers' ), $counts ) + array(
			'year'     => $mem_year,
			'expected' => array_combine( array( 'date', 'inPersonAttendance', 'onlineAttendance', 'partakers' ), $seen ),
		),
		$may_write_partakers,
		true
	),
	'clm-smoke-mem-person'
);
if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE memorial_year = %d', $mem_table, $mem_year ) ) ) {
	$fail( 'the Memorial attendance fixture year is already in use.' );
}
try {
	$mem_saved = $mem_save( array( '2001-04-08', 120, 0, 2 ), array( null, null, null, null ) );
	if ( array( '2001-04-08', 120, 0, 120, 2 ) !== array( $mem_saved['date'], $mem_saved['inPersonAttendance'], $mem_saved['onlineAttendance'], $mem_saved['attendance'], $mem_saved['partakers'] ) ) {
		$fail( 'the Memorial attendance was not stored as entered.' );
	}
	$mem_got = 'no refusal';
	try {
		$mem_save( array( '2001-04-08', 120, 0, 121 ), array( '2001-04-08', 120, 0, 2 ) );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $mem_refusal ) {
		$mem_got = $mem_refusal->error_code();
	}
	if ( 'memorial_partakers_too_many' !== $mem_got ) {
		$fail( sprintf( 'more partakers than people at the Memorial answered %s.', $mem_got ) );
	}
	$mem_got = 'no refusal';
	try {
		$mem_save( array( '2001-04-08', 119, 0, 3 ), array( '2001-04-08', 120, 0, 2 ), false );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $mem_refusal ) {
		$mem_got = $mem_refusal->error_code();
	}
	if ( 'memorial_partakers_forbidden' !== $mem_got ) {
		$fail( sprintf( 'partakers from someone who does not enter them answered %s.', $mem_got ) );
	}
	if ( 120 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT in_person_attendance FROM %i WHERE memorial_year = %d', $mem_table, $mem_year ) ) ) {
		$fail( 'a refused number of partakers still changed the Memorial attendance.' );
	}
	$mem_saved = $mem_save( array( '2001-04-08', 121, 0, 2 ), array( '2001-04-08', 120, 0, 2 ), false );
	if ( array( 121, 2, false ) !== array( $mem_saved['inPersonAttendance'], $mem_saved['partakers'], $mem_saved['canWritePartakers'] ) ) {
		$fail( 'the Memorial attendance was not saved beside an unchanged number of partakers.' );
	}
	if ( 3 !== \CLM\OverseerSuite\Domain\Meeting_Attendance::counts_entered_by( 'clm-smoke-mem-person' )['count'] ) {
		$fail( 'the Memorial counts a publisher entered were not found for the personal data export.' );
	}
	$mem_save( array( '2001-04-08', null, null, null ), array( '2001-04-08', 121, 0, 2 ) );
	if ( 0 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE memorial_year = %d', $mem_table, $mem_year ) ) ) {
		$fail( 'an emptied Memorial year was not removed.' );
	}
} finally {
	$wpdb->delete( $mem_table, array( 'memorial_year' => $mem_year ), array( '%d' ) );
}

// The branch report (S-1) against the real database (schema 1.0.87): a report
// that comes in after its month was sent is counted once, in the next S-1; the
// months before the first one count as sent; the last one can be opened again.
$s1_groups  = Installer::table( 'groups' );
$s1_scopes  = Installer::table( 'overseer_groups' );
$s1_people  = Installer::table( 'participants' );
$s1_reports = Installer::table( 'field_service_reports' );
$s1_sent    = Installer::table( 'branch_reports' );
$s1_entries = Installer::table( 'branch_report_entries' );
$s1_cookie  = (string) constant( 'LOGGED_IN_COOKIE' );
$s1_before  = array( get_current_user_id(), $_SERVER['HTTPS'] ?? null, $_COOKIE[ $s1_cookie ] ?? null ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
$s1_now     = gmdate( 'Y-m-d H:i:s' );
$s1_first   = current_datetime()->modify( 'first day of last month' );
$s1_period  = static fn( int $offset ): array => array(
	'month' => (int) $s1_first->modify( sprintf( '%+d months', $offset ) )->format( 'n' ),
	'year'  => (int) $s1_first->modify( sprintf( '%+d months', $offset ) )->format( 'Y' ),
);
$s1_report  = static function ( string $person, int $offset, array $values = array() ) use ( $wpdb, $s1_reports, $s1_period, $s1_now, &$s1_group ): void {
	$wpdb->insert(
		$s1_reports,
		$values + $s1_period( $offset ) + array(
			'id'             => $person . '-' . wp_generate_password( 8, false ),
			'participant_id' => $person,
			'group_id'       => $s1_group,
			'ministry'       => 1,
			'created_at'     => $s1_now,
			'updated_at'     => $s1_now,
		)
	);
};
$s1_get     = static fn( int $offset ): array => \CLM\OverseerSuite\Domain\Branch_Report::get( $s1_period( $offset )['month'], $s1_period( $offset )['year'] );
$s1_group   = 0;
$s1_user    = 0;
if ( '0' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $s1_sent ) ) ) {
	$fail( 'the branch report fixture needs a site without a sent branch report.' );
}
try {
	$wpdb->insert(
		$s1_groups,
		array(
			'public_id'     => 'clm-smoke-s1-group',
			'label'         => 'Smoke S-1 group',
			'display_order' => 996,
			'active'        => 1,
			'created_at'    => $s1_now,
			'updated_at'    => $s1_now,
		)
	);
	$s1_group = (int) $wpdb->insert_id;
	$s1_new   = wp_insert_user(
		array(
			'user_login' => 'clm-smoke-s1-secretary',
			'user_pass'  => wp_generate_password( 32, true, true ),
			'user_email' => 'clm-smoke-s1-secretary@example.invalid',
			'role'       => Capabilities::ROLE_SECRETARY,
		)
	);
	$s1_user  = is_int( $s1_new ) ? $s1_new : 0;
	if ( $s1_group <= 0 || $s1_user <= 0 || ! Access::persist_exact_user_access_state( $s1_user, array(), array( Capabilities::ROLE_SECRETARY ), Capabilities::secretary_defaults() ) ) {
		$fail( 'the branch report Secretary could not be prepared.' );
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL', $s1_groups ) ) as $s1_scope_group ) {
		$wpdb->insert(
			$s1_scopes,
			array(
				'user_id'     => $s1_user,
				'group_id'    => (int) $s1_scope_group,
				'assigned_at' => $s1_now,
				'created_at'  => $s1_now,
			)
		);
	}
	$s1_statuses = array(
		'clm-smoke-s1-pioneer' => 'regular',
		'clm-smoke-s1-aux'     => 'none',
		'clm-smoke-s1-late'    => 'none',
	);
	foreach ( $s1_statuses as $s1_person => $s1_status ) {
		$wpdb->insert(
			$s1_people,
			array(
				'id'             => $s1_person,
				'group_id'       => $s1_group,
				'first_name'     => 'Smoke',
				'last_name'      => $s1_person,
				'pioneer_status' => $s1_status,
				'active'         => 1,
				'created_at'     => $s1_now,
				'updated_at'     => $s1_now,
			)
		);
	}
	( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	clean_user_cache( $s1_user );
	wp_set_current_user( $s1_user );
	$_SERVER['HTTPS']      = 'on';
	$s1_expiry             = time() + HOUR_IN_SECONDS;
	$_COOKIE[ $s1_cookie ] = wp_generate_auth_cookie( $s1_user, $s1_expiry, 'logged_in', WP_Session_Tokens::get_instance( $s1_user )->create( $s1_expiry ) );

	$s1_report( 'clm-smoke-s1-pioneer', -1 );
	$s1_report(
		'clm-smoke-s1-pioneer',
		0,
		array(
			'hours'         => 50.5,
			'credit_hours'  => 10,
			'bible_studies' => 2,
		)
	);
	$s1_report(
		'clm-smoke-s1-aux',
		0,
		array(
			'hours'       => 30,
			'pioneer_aux' => 1,
		)
	);
	$s1_page = $s1_get( 0 );
	if ( 'open' !== $s1_page['state'] || array( 1, 2, 50.5 ) !== array_values( $s1_page['numbers']['regularPioneers'] ) || ! in_array( 'clm-smoke-s1-late', array_column( $s1_page['missing'], 'lastName' ), true ) ) {
		$fail( 'the branch report did not show the month as it was entered.' );
	}
	$s1_page = \CLM\OverseerSuite\Domain\Branch_Report::send( $s1_period( 0 ) + array( 'reports' => $s1_page['countedReports'] ) );
	if ( 'sent' !== $s1_page['state'] || ! $s1_page['canReopen'] || '2' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE sent_year > 0', $s1_entries ) ) || 50.5 !== (float) $s1_page['numbers']['regularPioneers']['hours'] ) {
		$fail( 'the branch report was not marked as sent.' );
	}

	// For the sent month, for a month before the start, and one that was held when it started.
	$s1_report( 'clm-smoke-s1-late', 0, array( 'bible_studies' => 1 ) );
	$s1_report( 'clm-smoke-s1-late', -1 );
	$s1_next = $s1_get( 1 );
	if ( array( 'clm-smoke-s1-late', 'clm-smoke-s1-late' ) !== array_column( $s1_next['late'], 'lastName' ) || 'running' !== $s1_next['state'] ) {
		$fail( 'late reports were not added to the next branch report.' );
	}
	$wpdb->update( $s1_reports, array( 'hours' => 60 ), array( 'participant_id' => 'clm-smoke-s1-pioneer' ) + $s1_period( 0 ) );
	$s1_page = $s1_get( 0 );
	if (
		array( 50.5, 60.0 ) !== array( $s1_page['changed'][0]['sent']['hours'] ?? null, $s1_page['changed'][0]['now']['hours'] ?? null )
		|| 50.5 !== (float) $s1_page['numbers']['regularPioneers']['hours']
		|| array( 'clm-smoke-s1-late' ) !== array_column( $s1_page['cameLater'], 'lastName' )
	) {
		$fail( 'a report changed after sending did not leave the sent branch report as it was.' );
	}
	$s1_pdf = \CLM\OverseerSuite\Branch_Report_Export::build( $s1_period( 0 )['month'], $s1_period( 0 )['year'] );
	if ( ! str_starts_with( $s1_pdf['bytes'], '%PDF-' ) ) {
		$fail( 'the branch report PDF was not made.' );
	}
	$s1_time = $s1_page['sentAt'];
	$s1_page = \CLM\OverseerSuite\Domain\Branch_Report::reopen( $s1_period( 0 ) );
	if ( 'open' !== $s1_page['state'] || null !== $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE sent_year > 0', $s1_entries ), ARRAY_A ) ) {
		$fail( 'the branch report was not opened again.' );
	}
	if ( null === $s1_time || $s1_time !== $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(category) FROM %i WHERE participant_id = %s', $s1_entries, '' ) ) ) {
		$fail( 'the time the first branch report was marked was not kept.' );
	}

	// The first one is marked anew: the report for the month before, which came in between, is still late.
	$s1_page = \CLM\OverseerSuite\Domain\Branch_Report::send( $s1_period( 0 ) + array( 'reports' => $s1_page['countedReports'] ) );
	$s1_next = $s1_get( 1 );
	if ( 'sent' !== $s1_page['state'] || array( array( 'clm-smoke-s1-late', $s1_period( -1 )['month'] ) ) !== array_map( static fn( array $late ): array => array( $late['lastName'], $late['month'] ), $s1_next['late'] ) ) {
		$fail( 'a late report was lost when the first branch report was marked anew.' );
	}

	// The statistics: the Service Overseer opens them through the real REST
	// route, and not the branch report or the records; a group overseer with
	// the same groups opens none of the three.
	$s1_open = static function ( string $path, array $query = array() ): int {
		$request = new WP_REST_Request( 'GET', '/clm/v1/' . $path );
		$request->set_query_params( $query );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		return rest_do_request( $request )->get_status();
	};
	foreach (
		array(
			Capabilities::ROLE_SERVICE_OVERSEER => array( 200, 403, 403 ),
			Capabilities::ROLE_GROUP_OVERSEER   => array( 403, 403, 403 ),
			Capabilities::ROLE_SECRETARY        => array( 200, 200, 200 ),
		) as $s1_role => $s1_expected
	) {
		$s1_account = new WP_User( $s1_user );
		$s1_account->set_role( $s1_role );
		$s1_enabled = array(
			Capabilities::ROLE_SERVICE_OVERSEER => Capabilities::service_overseer_defaults(),
			Capabilities::ROLE_GROUP_OVERSEER   => Capabilities::overseer_defaults(),
			Capabilities::ROLE_SECRETARY        => Capabilities::secretary_defaults(),
		)[ $s1_role ];
		foreach ( Capabilities::all() as $s1_capability ) {
			$s1_account->add_cap( $s1_capability, in_array( $s1_capability, $s1_enabled, true ) );
		}
		clean_user_cache( $s1_user );
		wp_set_current_user( 0 );
		wp_set_current_user( $s1_user );
		$s1_answers = array( $s1_open( 'statistics' ), $s1_open( 'branch-report', $s1_period( 0 ) ), $s1_open( 'publisher-records' ) );
		if ( $s1_expected !== $s1_answers ) {
			$fail( sprintf( 'statistics, branch report and publisher records answered %s to %s.', implode( ', ', $s1_answers ), $s1_role ) );
		}
	}
} finally {
	wp_set_current_user( $s1_before[0] );
	if ( null === $s1_before[1] ) {
		unset( $_SERVER['HTTPS'] );
	} else {
		$_SERVER['HTTPS'] = $s1_before[1];
	}
	if ( null === $s1_before[2] ) {
		unset( $_COOKIE[ $s1_cookie ] );
	} else {
		$_COOKIE[ $s1_cookie ] = $s1_before[2];
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $s1_entries ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $s1_sent ) );
	$wpdb->delete( $s1_reports, array( 'group_id' => $s1_group ), array( '%d' ) );
	$wpdb->delete( $s1_people, array( 'group_id' => $s1_group ), array( '%d' ) );
	$wpdb->delete( $s1_scopes, array( 'user_id' => $s1_user ), array( '%d' ) );
	$wpdb->delete( $s1_groups, array( 'id' => $s1_group ), array( '%d' ) );
	if ( $s1_user > 0 ) {
		wp_delete_user( $s1_user );
	}
	( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
}

// Push alerts against the real database and WP-Cron's real list: a try the push
// service did not take waits for its own event and no other pass takes it, the
// sender's own devices are left out of a message, an inbox read meanwhile alerts
// nobody, and every alert has the same size. No push service is contacted.
$push_subscriptions = Installer::table( 'web_push_subscriptions' );
$push_devices_table = Installer::table( 'mobile_devices' );
$push_inbox_table   = Installer::table( 'notifications' );
$push_now           = gmdate( 'Y-m-d H:i:s' );
$push_devices       = array(
	'clm-smoke-push-a' => 'clm-smoke-push-person-a',
	'clm-smoke-push-b' => 'clm-smoke-push-person-b',
);
$push_answer        = 503;
$push_sent          = array();
$push_transport     = static function ( mixed $preempt, array $request, string $url ) use ( &$push_answer, &$push_sent ): mixed {
	if ( ! str_starts_with( $url, 'https://fcm.googleapis.com/fcm/send/' ) ) {
		return $preempt;
	}
	$push_sent[] = array( substr( $url, -1 ), strlen( (string) $request['body'] ) );
	return array(
		'headers'  => array(),
		'body'     => '',
		'response' => array(
			'code'    => $push_answer,
			'message' => '',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
// The address is then this site's own, so checking it needs no name server.
$push_home = static fn(): string => 'https://fcm.googleapis.com';
try {
	foreach ( $push_devices as $push_device => $push_person ) {
		$push_key   = openssl_pkey_get_details(
			openssl_pkey_new(
				array(
					'curve_name'       => 'prime256v1',
					'private_key_type' => OPENSSL_KEYTYPE_EC,
				)
			)
		);
		$push_point = "\x04" . str_pad( $push_key['ec']['x'], 32, "\x00", STR_PAD_LEFT ) . str_pad( $push_key['ec']['y'], 32, "\x00", STR_PAD_LEFT );
		$push_made  = $wpdb->insert(
			$push_devices_table,
			array(
				'id'                     => $push_device,
				'participant_id'         => $push_person,
				'mode'                   => 'participant',
				'scopes'                 => 'schedule:read assignments:self',
				'public_key_der'         => 'smoke',
				'public_key_fingerprint' => hash( 'sha256', $push_device . 'key' ),
				'access_token_hash'      => hash( 'sha256', $push_device . 'access' ),
				'access_expires_at'      => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
				'refresh_token_hash'     => hash( 'sha256', $push_device . 'refresh' ),
				'refresh_expires_at'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'device_name'            => 'Smoke push device',
				'platform'               => 'android',
				'app_version'            => '0.77.0',
				'created_by'             => get_current_user_id(),
				'created_at'             => $push_now,
				'updated_at'             => $push_now,
			)
		);
		if ( 1 !== $push_made ) {
			$fail( 'a push device fixture could not be created.' );
		}
		Web_Push::save_subscription(
			$push_device,
			array(
				'endpoint' => 'https://fcm.googleapis.com/fcm/send/' . $push_device,
				'keys'     => array(
					'p256dh' => Web_Push::base64url_encode( $push_point ),
					'auth'   => Web_Push::base64url_encode( random_bytes( 16 ) ),
				),
			)
		);
		$push_made = $wpdb->insert(
			$push_inbox_table,
			array(
				'id'                       => $push_person . '-item',
				'recipient_participant_id' => $push_person,
				'kind'                     => 'assignment_assigned',
				'category'                 => 'midweek_part',
				'payload_encrypted'        => 'smoke',
				'created_at'               => $push_now,
				'read_at'                  => null,
			)
		);
		if ( 1 !== $push_made ) {
			$fail( 'a push inbox fixture could not be created.' );
		}
	}
	add_filter( 'pre_http_request', $push_transport, 10, 3 );
	add_filter( 'pre_option_home', $push_home );

	$wpdb->update(
		$push_devices_table,
		array(
			'mode'       => 'admin',
			'wp_user_id' => 900001,
		),
		array( 'id' => 'clm-smoke-push-a' )
	);
	Web_Push::queue_new_message( 900001 );
	if ( array( 0, 1 ) !== clm_overseer_smoke_push_pending( $wpdb, $push_subscriptions, 'message_pending' ) ) {
		$fail( 'a message did not mark every device except the sender\'s own.' );
	}
	$push_before = time();
	Web_Push::deliver_pending_messages();
	Web_Push::run_message_delivery();
	Web_Push::run_retry_delivery( 'message', 3 );
	if ( array( 0, 2 ) !== clm_overseer_smoke_push_pending( $wpdb, $push_subscriptions, 'message_pending' ) || 1 !== count( $push_sent ) ) {
		$fail( 'a push the service did not take was not left to its own second try.' );
	}
	if ( clm_overseer_smoke_push_event( 'message', 2 ) < $push_before + 60 || 0 !== clm_overseer_smoke_push_event( 'message', 3 ) ) {
		$fail( 'the second try of a push was not queued a minute later.' );
	}
	wp_clear_scheduled_hook( Web_Push::RETRY_HOOK, array( 'message', 2 ) );
	Web_Push::run_retry_delivery( 'message', 2 );
	if ( array( 0, 3 ) !== clm_overseer_smoke_push_pending( $wpdb, $push_subscriptions, 'message_pending' ) || clm_overseer_smoke_push_event( 'message', 3 ) < $push_before + 300 ) {
		$fail( 'the third try of a push did not get its own five minutes.' );
	}
	$push_answer = 201;
	Web_Push::run_retry_delivery( 'message', 3 );
	if ( array( 0, 3 ) !== clm_overseer_smoke_push_pending( $wpdb, $push_subscriptions, 'message_pending' ) ) {
		$fail( 'a try that was not due yet ran all the same.' );
	}
	wp_clear_scheduled_hook( Web_Push::RETRY_HOOK, array( 'message', 3 ) );
	Web_Push::run_retry_delivery( 'message', 3 );
	if ( array( 0, 0 ) !== clm_overseer_smoke_push_pending( $wpdb, $push_subscriptions, 'message_pending' ) ) {
		$fail( 'an accepted push stayed on the waiting list.' );
	}

	$push_answer = 503;
	Web_Push::queue_inbox_updates( array_values( $push_devices ) );
	Web_Push::run_inbox_delivery();
	if ( array( 2, 2 ) !== clm_overseer_smoke_push_pending( $wpdb, $push_subscriptions, 'inbox_pending' ) ) {
		$fail( 'inbox pushes that were not taken did not wait for their second try.' );
	}
	$wpdb->update( $push_inbox_table, array( 'read_at' => $push_now ), array( 'id' => 'clm-smoke-push-person-a-item' ) );
	$push_answer = 201;
	$push_before = count( $push_sent );
	wp_clear_scheduled_hook( Web_Push::RETRY_HOOK, array( 'inbox', 2 ) );
	Web_Push::run_retry_delivery( 'inbox', 2 );
	if ( array( 0, 0 ) !== clm_overseer_smoke_push_pending( $wpdb, $push_subscriptions, 'inbox_pending' ) || array( 'b' ) !== array_column( array_slice( $push_sent, $push_before ), 0 ) ) {
		$fail( 'the second try of an inbox push did not leave out the person who had read everything.' );
	}
	if ( 1 !== count( array_unique( array_column( $push_sent, 1 ) ) ) ) {
		$fail( 'message and inbox pushes differ in size.' );
	}
} catch ( \Throwable $push_error ) {
	$fail( 'push alerts failed against the real database: ' . $push_error->getMessage() );
} finally {
	remove_filter( 'pre_http_request', $push_transport, 10 );
	remove_filter( 'pre_option_home', $push_home );
	foreach ( array( Web_Push::MESSAGE_HOOK, Web_Push::INBOX_HOOK ) as $push_hook ) {
		wp_clear_scheduled_hook( $push_hook );
	}
	foreach ( array( 'message', 'inbox' ) as $push_kind ) {
		wp_clear_scheduled_hook( Web_Push::RETRY_HOOK, array( $push_kind, 2 ) );
		wp_clear_scheduled_hook( Web_Push::RETRY_HOOK, array( $push_kind, 3 ) );
	}
	delete_option( Web_Push::STATS_OPTION );
	foreach ( $push_devices as $push_device => $push_person ) {
		$wpdb->delete( $push_subscriptions, array( 'device_id' => $push_device ) );
		$wpdb->delete( $push_devices_table, array( 'id' => $push_device ) );
		$wpdb->delete( $push_inbox_table, array( 'id' => $push_person . '-item' ) );
	}
}

// The notice board's files, against a real database and without a private folder: what is stored
// is encrypted, reads back unchanged, and is deleted with the notice. The folder is only for a
// file from before schema 1.0.90 at the end.
$board_table   = Installer::table( 'announcements' );
$board_media   = Installer::table( 'private_media' );
$board_parts   = Installer::table( 'private_media_parts' );
$board_audit   = Installer::table( 'audit_log' );
$board_scopes  = Installer::table( 'overseer_groups' );
$board_groups  = Installer::table( 'groups' );
$board_https   = $_SERVER['HTTPS'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim after the fixture.
$board_memory  = (string) ini_get( 'memory_limit' );
$board_before  = get_current_user_id();
$board_base    = sys_get_temp_dir() . '/clm-smoke-private-' . wp_generate_password( 12, false );
$board_group   = 0;
$board_user_id = 0;
try {
	if ( defined( 'CLM_PRIVATE_MEDIA_PATH' ) || 0 !== clm_overseer_smoke_stored_files( $wpdb ) ) {
		$fail( 'the check of notice files needs a site without a private folder and without files.' );
	}
	$_SERVER['HTTPS'] = 'on';
	ini_set( 'memory_limit', '512M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The rule under test depends on it.
	$board_now = gmdate( 'Y-m-d H:i:s' );
	$wpdb->insert(
		$board_groups,
		array(
			'public_id'     => 'clm-smoke-board-group',
			'label'         => 'Smoke board group',
			'display_order' => 997,
			'active'        => 1,
			'created_at'    => $board_now,
			'updated_at'    => $board_now,
		)
	);
	$board_group   = (int) $wpdb->insert_id;
	$board_new     = wp_insert_user(
		array(
			'user_login' => 'clm-smoke-board-secretary',
			'user_pass'  => wp_generate_password( 32, true, true ),
			'user_email' => 'clm-smoke-board-secretary@example.invalid',
			'role'       => Capabilities::ROLE_SECRETARY,
		)
	);
	$board_user_id = is_int( $board_new ) ? $board_new : 0;
	if ( $board_group <= 0 || $board_user_id <= 0 || ! Access::persist_exact_user_access_state( $board_user_id, array(), array( Capabilities::ROLE_SECRETARY ), Capabilities::secretary_defaults() ) ) {
		$fail( 'the notice board Secretary could not be prepared.' );
	}
	clean_user_cache( $board_user_id );
	$board_user = get_user_by( 'id', $board_user_id );
	if ( ! $board_user instanceof WP_User ) {
		$fail( 'the notice board Secretary could not be read.' );
	}
	wp_set_current_user( $board_user_id );
	$board_refused = \CLM\OverseerSuite\Domain\Announcements::screen_permission();
	if ( ! is_wp_error( $board_refused ) || 'clm_group_scope_required' !== $board_refused->get_error_code() ) {
		$fail( 'an account without an active group could open the notice board in WordPress.' );
	}

	$board_pdf  = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog /Smoke (Ngiyabonga) >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
	$board_file = array(
		'fileName'      => 'Letter März.pdf',
		'mimeType'      => 'application/pdf',
		'contentBase64' => base64_encode( $board_pdf ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The file encoding the console and the apps send.
	);
	$board_id   = \CLM\OverseerSuite\Domain\Announcements::send(
		$board_user,
		'Please read',
		array(
			// As long as the form allows, in letters of three bytes each (schema 1.0.83).
			'title'       => str_repeat( '’', \CLM\OverseerSuite\Domain\Announcements::MAX_TITLE_CHARS ),
			'attachments' => array( $board_file ),
		)
	);
	$board_ids  = \CLM\OverseerSuite\Private_Media::announcement_attachment_ids( array( $board_id ) );
	if ( 1 !== count( $board_ids ) ) {
		$fail( 'a notice was posted without its file.' );
	}
	$board_read = \CLM\OverseerSuite\Private_Media::read_announcement_attachment( $board_id, $board_ids[0] );
	if ( $board_pdf !== $board_read['bytes'] || 'Letter März.pdf' !== $board_read['fileName'] || 'application/pdf' !== $board_read['mimeType'] ) {
		$fail( 'a notice file did not read back unchanged.' );
	}
	\CLM\OverseerSuite\Private_Media::read_announcement_attachment( $board_id, $board_ids[0] );
	$board_reads = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT actor_user_id FROM %i WHERE action_name = %s AND object_id = %s', $board_audit, 'private_media.announcement_download', $board_ids[0] ) ) );
	if ( array( $board_user_id ) !== $board_reads ) {
		$fail( 'reading a notice file twice in a day was not logged once.' );
	}
	$board_others = array(
		\CLM\OverseerSuite\Private_Media::announcement_attachment_ids_by_others( $board_id, $board_user_id ),
		\CLM\OverseerSuite\Private_Media::announcement_attachment_ids_by_others( $board_id, $board_user_id + 1 ),
	);
	if ( array( array(), $board_ids ) !== $board_others ) {
		$fail( 'a notice does not know who added its file.' );
	}
	$board_stored = implode( '', $wpdb->get_col( $wpdb->prepare( 'SELECT content FROM %i WHERE media_id = %s ORDER BY part', $board_parts, $board_ids[0] ) ) );
	if ( 1 !== clm_overseer_smoke_stored_files( $wpdb ) || '' === $board_stored || str_contains( $board_stored, 'Ngiyabonga' ) || str_contains( $board_stored, base64_encode( 'Ngiyabonga' ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Looks for what must not be there.
		$fail( 'a notice file was not stored once, encrypted.' );
	}

	// With too little memory left a file is refused by name of the problem, and nothing is posted.
	ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 48 * MB_IN_BYTES ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The rule under test depends on it.
	try {
		\CLM\OverseerSuite\Domain\Announcements::send(
			$board_user,
			'Please read',
			array(
				'title'       => 'Second letter',
				'attachments' => array( $board_file ),
			)
		);
		$fail( 'a file was stored with too little memory to encrypt a large one.' );
	} catch ( \CLM\OverseerSuite\Domain\Domain_Error $board_error ) {
		if ( 400 !== $board_error->status() || 'attachment_too_large' !== $board_error->error_code() ) {
			$fail( 'too little memory answered with the wrong error: ' . $board_error->error_code() );
		}
	}
	// Room for the file, though not for a whole request more. The answer still offers files.
	$board_room   = new ReflectionMethod( \CLM\OverseerSuite\Private_Media::class, 'has_memory_for_announcement_files' );
	$board_proven = new ReflectionProperty( \CLM\OverseerSuite\Private_Media::class, 'announcement_file_stored' );
	$board_proven->setValue( null, false );
	ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 128 * MB_IN_BYTES ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The rule under test depends on it.
	$board_room_before = $board_room->invoke( null );
	$board_revision    = static fn (): string => (string) array_column( \CLM\OverseerSuite\Domain\Announcements::active(), 'revision', 'id' )[ $board_id ];
	$board_old         = $board_revision();
	\CLM\OverseerSuite\Domain\Announcements::add_attachment( $board_user, $board_id, $board_file + array( 'revision' => $board_old ) );
	if ( false !== $board_room_before || true !== $board_room->invoke( null ) ) {
		$fail( 'the answer to a stored notice file would say that files cannot be added.' );
	}
	ini_set( 'memory_limit', '512M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The rule under test depends on it.
	if ( 1 !== clm_overseer_smoke_notice_count( $wpdb, $board_user_id ) || 2 !== clm_overseer_smoke_stored_files( $wpdb ) ) {
		$fail( 'the notices and files stored do not match what was accepted.' );
	}

	// Limited to the elders meanwhile: a page that was opened before that can no longer save over it.
	\CLM\OverseerSuite\Domain\Announcements::update(
		$board_user,
		$board_id,
		array(
			'audienceType' => 'elders',
			'revision'     => $board_old,
		)
	);
	$fsm_expect_error(
		static fn() => \CLM\OverseerSuite\Domain\Announcements::update(
			$board_user,
			$board_id,
			array(
				'body'         => 'Please read this',
				'audienceType' => 'all',
				'revision'     => $board_old,
			)
		),
		'stale_row',
		'a notice was saved from a page that was opened before someone else changed it.'
	);
	if ( $board_old === $board_revision() || 'elders' !== $wpdb->get_var( $wpdb->prepare( 'SELECT audience_type FROM %i WHERE id = %s', $board_table, $board_id ) ) ) {
		$fail( 'a notice for the elders did not stay for the elders.' );
	}

	\CLM\OverseerSuite\Domain\Announcements::remove_attachment( $board_user, $board_id, $board_ids[0] );
	if ( 1 !== clm_overseer_smoke_stored_files( $wpdb ) || 1 !== count( \CLM\OverseerSuite\Private_Media::announcement_attachment_ids( array( $board_id ) ) ) ) {
		$fail( 'removing a notice file left its content in the database.' );
	}

	// Only a title and a document, as large as a file may be: it is stored in pieces, and the notice keeps it.
	$board_large    = str_pad( "%PDF-1.7\n" . str_repeat( random_bytes( 1024 ), 8 * 1024 - 1 ), \CLM\OverseerSuite\Private_Media::MAX_BYTES - 6, "\n" ) . "\n%%EOF";
	$board_document = \CLM\OverseerSuite\Domain\Announcements::send(
		$board_user,
		'',
		array(
			'title'       => 'Only a document',
			'attachments' => array( array_replace( $board_file, array( 'contentBase64' => base64_encode( $board_large ) ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The file encoding the console and the apps send.
		)
	);
	$board_large_id = \CLM\OverseerSuite\Private_Media::announcement_attachment_ids( array( $board_document ) )[0];
	$board_read     = \CLM\OverseerSuite\Private_Media::read_announcement_attachment( $board_document, $board_large_id );
	$board_pieces   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE media_id = %s', $board_parts, $board_large_id ) );
	if ( $board_pieces < 10 || $board_large !== $board_read['bytes'] ) {
		$fail( 'a large notice file did not come back from its pieces unchanged.' );
	}
	$fsm_expect_error( static fn() => \CLM\OverseerSuite\Domain\Announcements::remove_attachment( $board_user, $board_document, $board_large_id ), 'file_required', 'a notice without a text lost its only file.' );
	$fsm_expect_error( static fn() => \CLM\OverseerSuite\Domain\Announcements::send( $board_user, '', array( 'title' => 'Nothing' ) ), 'message_required', 'a notice was posted with neither a text nor a file.' );

	// Sent for approval, a document waits apart from the board. It is sent again without an upload after
	// it was taken back, is approved only by whoever was shown it, and is then the notice's.
	$board_author   = array(
		'participantId' => null,
		'userId'        => $board_user_id,
		'name'          => 'Smoke elder',
	);
	$board_propose  = static function ( string $id, array $files ) use ( $board_author ): void {
		\CLM\OverseerSuite\Domain\Notice_Proposals::create(
			$board_author,
			array( 'canManage' => true ),
			array(
				'id'           => $id,
				'title'        => 'A document for approval',
				'body'         => '',
				'category'     => 'letters',
				'audienceType' => 'all',
				'isStanding'   => false,
				'expiryDays'   => 14,
				'attachments'  => $files,
			)
		);
	};
	$board_first    = 'clm-smoke-board-proposal-1';
	$board_second   = 'clm-smoke-board-proposal-2';
	$board_other    = array_replace( $board_file, array( 'fileName' => 'Zweite Datei.pdf' ) );
	$board_on_board = \CLM\OverseerSuite\Domain\Announcements::active();
	$board_propose( $board_first, array( $board_file, $board_other ) );
	$board_sent = clm_overseer_smoke_waiting_files( $board_first );
	if ( 2 !== count( $board_sent ) || 4 !== clm_overseer_smoke_stored_files( $wpdb ) || \CLM\OverseerSuite\Domain\Announcements::active() !== $board_on_board ) {
		$fail( 'the files of a notice that waits for approval were not stored apart from the board.' );
	}
	\CLM\OverseerSuite\Domain\Notice_Proposals::withdraw( $board_author, $board_first );
	$board_again = array( array( 'id' => $board_sent['Letter März.pdf'] ) );
	$board_propose( $board_second, $board_again );
	$board_propose( $board_second, $board_again );
	if ( array( 'Zweite Datei.pdf' ) !== array_keys( clm_overseer_smoke_waiting_files( $board_first ) ) || array( 'Letter März.pdf' => $board_sent['Letter März.pdf'] ) !== clm_overseer_smoke_waiting_files( $board_second ) ) {
		$fail( 'a file was not taken along when its notice was sent for approval again.' );
	}
	$board_read = \CLM\OverseerSuite\Domain\Announcements::admin_proposed_file( $board_user, $board_second, $board_sent['Letter März.pdf'] );
	if ( $board_pdf !== $board_read['bytes'] ) {
		$fail( 'a file that waits for approval did not read back unchanged.' );
	}
	$fsm_expect_error( static fn() => \CLM\OverseerSuite\Domain\Announcements::admin_decide( $board_user, $board_second, true ), 'attachments_not_shown', 'a file was approved by somebody who was not shown it.' );
	\CLM\OverseerSuite\Domain\Announcements::admin_decide( $board_user, $board_second, true, null, array( $board_sent['Letter März.pdf'] ) );
	$board_approved = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT announcement_id FROM %i WHERE id = %s', Installer::table( 'announcement_proposals' ), $board_second ) );
	$board_read     = \CLM\OverseerSuite\Private_Media::read_announcement_attachment( $board_approved, $board_sent['Letter März.pdf'] );
	if ( $board_pdf !== $board_read['bytes'] || array() !== clm_overseer_smoke_waiting_files( $board_second ) ) {
		$fail( 'an approved notice did not get its file.' );
	}
	// The files of one that was taken back go after a day, and its text later. So does a file without its notice.
	$wpdb->update( Installer::table( 'announcement_proposals' ), array( 'resolved_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'id' => $board_first ) );
	$board_propose( 'clm-smoke-board-proposal-3', array( $board_other ) );
	$wpdb->delete( Installer::table( 'announcement_proposals' ), array( 'id' => 'clm-smoke-board-proposal-3' ) );
	\CLM\OverseerSuite\Domain\Notice_Proposals::purge_retention();
	if ( 3 !== clm_overseer_smoke_stored_files( $wpdb ) || 'withdrawn' !== $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %s', Installer::table( 'announcement_proposals' ), $board_first ) ) ) {
		$fail( 'the clean-up of notices for approval left a file, or deleted too much.' );
	}

	// A file from before schema 1.0.90 is in the private folder, and is read and deleted there.
	if ( ! mkdir( $board_base, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable private folder for this run.
		$fail( 'the private folder for an older notice file could not be prepared.' );
	}
	define( 'CLM_PRIVATE_MEDIA_PATH', $board_base );
	$board_folder_id = \CLM\OverseerSuite\Private_Media::announcement_attachment_ids( array( $board_id ) )[0];
	$board_ref       = bin2hex( random_bytes( 24 ) ) . '.clmenc';
	$board_root      = ( new ReflectionMethod( \CLM\OverseerSuite\Private_Media::class, 'storage_root' ) )->invoke( null, true );
	file_put_contents( $board_root . '/' . $board_ref, implode( '', $wpdb->get_col( $wpdb->prepare( 'SELECT content FROM %i WHERE media_id = %s ORDER BY part', $board_parts, $board_folder_id ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- An older file in this run's private folder.
	$wpdb->delete( $board_parts, array( 'media_id' => $board_folder_id ) );
	$wpdb->update( $board_media, array( 'storage_ref_encrypted' => \CLM\OverseerSuite\Crypto::encrypt( $board_ref, 'announcement_media.storage_ref', $board_folder_id, null ) ), array( 'id' => $board_folder_id ) );
	$board_read = \CLM\OverseerSuite\Private_Media::read_announcement_attachment( $board_id, $board_folder_id );
	if ( $board_pdf !== $board_read['bytes'] ) {
		$fail( 'a notice file from before is not read from the private folder.' );
	}
	$wpdb->update( $board_table, array( 'disabled_at' => gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ) ), array( 'author_user_id' => $board_user_id ) );
	\CLM\OverseerSuite\Domain\Announcements::purge_retention();
	if ( 0 !== clm_overseer_smoke_notice_count( $wpdb, $board_user_id ) || 0 !== clm_overseer_smoke_stored_files( $wpdb ) || array() !== clm_overseer_smoke_private_files( $board_base ) ) {
		$fail( 'the cleanup of old notices left a file.' );
	}

	// Pieces of a file nobody knows, as after an older backup was put back, go with the daily clean-up.
	$wpdb->insert(
		$board_parts,
		array(
			'media_id' => wp_generate_uuid4(),
			'part'     => 0,
			'content'  => 'unknown',
		)
	);
	\CLM\OverseerSuite\Private_Media::cleanup_orphans();
	if ( '0' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $board_parts ) ) ) {
		$fail( 'the daily clean-up left pieces of a file that is not known.' );
	}

	$wpdb->insert(
		$board_scopes,
		array(
			'user_id'     => $board_user_id,
			'group_id'    => $board_group,
			'assigned_at' => $board_now,
			'created_at'  => $board_now,
		)
	);
	( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	if ( true !== \CLM\OverseerSuite\Domain\Announcements::screen_permission() ) {
		$fail( 'a Secretary with an active group could not open the notice board in WordPress.' );
	}
} catch ( \Throwable $board_error ) {
	$fail( 'notice files failed against the real database: ' . $board_error->getMessage() );
} finally {
	ini_set( 'memory_limit', $board_memory ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restored after the fixture.
	wp_set_current_user( $board_before );
	if ( null === $board_https ) {
		unset( $_SERVER['HTTPS'] );
	} else {
		$_SERVER['HTTPS'] = $board_https;
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE media_id IN (SELECT id FROM %i WHERE owner_type IN (%s,%s) AND created_by = %d)', $board_parts, $board_media, 'announcement', 'announcement_proposal', $board_user_id ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE owner_type IN (%s,%s) AND created_by = %d', $board_media, 'announcement', 'announcement_proposal', $board_user_id ) );
	$wpdb->delete( Installer::table( 'announcement_proposals' ), array( 'author_user_id' => $board_user_id ), array( '%d' ) );
	$wpdb->delete( $board_table, array( 'author_user_id' => $board_user_id ), array( '%d' ) );
	$wpdb->delete( $board_scopes, array( 'user_id' => $board_user_id ), array( '%d' ) );
	$wpdb->delete( $board_groups, array( 'id' => $board_group ), array( '%d' ) );
	if ( $board_user_id > 0 ) {
		wp_delete_user( $board_user_id );
	}
	clm_overseer_smoke_remove_folder( $board_base );
}

WP_CLI::success(
	sprintf(
		'Activated Congregation Assistant schema %s with %d tables, %d required REST routes, and both cron schedules.',
		Installer::SCHEMA_VERSION,
		count( $tables ),
		count( $required_routes )
	)
);
