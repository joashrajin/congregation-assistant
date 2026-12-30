#!/usr/bin/env php
<?php
/**
 * Exercise populated territory and congregation-boundary upgrades in disposable CI.
 *
 * @package CLM_Overseer_Suite
 */

// WP-CLI eval-file executes after bootstrap, so strict_types cannot be declared.
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Installer;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only diagnostic before WordPress is available.
	fwrite( STDERR, "Run this smoke test through WP-CLI.\n" );
	exit( 2 );
}

/** Fail the smoke test with a stable diagnostic. */
$fail = static function ( string $message ): never {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable internal CI diagnostic, never rendered in a web response.
	throw new RuntimeException( 'Territory schema upgrade smoke test failed: ' . $message );
};

global $wpdb;
$table           = Installer::table( 'congregation_boundaries' );
$geometry        = array(
	'coordinates' => array(
		array(
			'lat' => -29.86935002,
			'lng' => 10.82178999,
		),
		array(
			'lat' => -29.86917370,
			'lng' => 10.82668321,
		),
		array(
			'lat' => -29.87000000,
			'lng' => 10.82400000,
		),
	),
);
$boundary_id     = 'clm-boundary-upgrade-smoke';
$legacy_group    = 2;
$encoded         = wp_json_encode( $geometry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
$legacy_envelope = Crypto::encrypt( $encoded, 'territory.geometry', $boundary_id, $legacy_group );

$exec = static function ( string $query, string $failure ) use ( $wpdb, $fail ): void {
	$wpdb->last_error = '';
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller supplies a query prepared with the identifier placeholder.
	$result = $wpdb->query( $query );
	if ( false === $result || '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( $failure );
	}
};

/** Read the durable schema marker without relying on WordPress's option cache. */
$read_schema_version = static function () use ( $wpdb, $fail ): string {
	$wpdb->last_error = '';
	$value            = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
			$wpdb->options,
			Installer::DB_VERSION_OPTION
		)
	);
	if ( ! is_string( $value ) || '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( 'the durable schema version marker could not be read.' );
	}
	return $value;
};

/**
 * Normalize nullable information_schema defaults across MySQL and MariaDB.
 *
 * MariaDB reports an explicit SQL DEFAULT NULL as the string "NULL" and
 * wraps string literals in quotes, while MySQL returns null and unquoted
 * strings for the equivalent schema through wpdb.
 *
 * @param array<string,mixed> $column Column metadata from information_schema.
 */
$column_default = static function ( array $column ): ?string {
	$default = $column['COLUMN_DEFAULT'] ?? null;
	if ( null === $default || 'NULL' === strtoupper( trim( (string) $default ) ) ) {
		return null;
	}
	$default = (string) $default;
	if ( strlen( $default ) >= 2 && "'" === $default[0] && "'" === $default[ strlen( $default ) - 1 ] ) {
		return str_replace( "''", "'", substr( $default, 1, -1 ) );
	}
	return $default;
};

$territories          = Installer::table( 'territories' );
$map_cards            = Installer::table( 'territory_map_cards' );
$assignments          = Installer::table( 'territory_assignments' );
$cycles               = Installer::table( 'territory_allocation_cycles' );
$groups               = Installer::table( 'groups' );
$territory_id         = 'clm-boundaries-drawn-upgrade-smoke';
$circuit_territory_id = 'clm-circuit-allocation-upgrade-smoke';
$partial_cycle_id     = 'clm-partial-road-count-upgrade-smoke';
$assignment_group     = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND setup_placeholder = 0 ORDER BY id LIMIT 1',
		$groups
	)
);
if ( $assignment_group < 1 ) {
	$group_time = current_time( 'mysql', true );
	if ( 1 !== $wpdb->insert(
		$groups,
		array(
			'public_id'              => 'clm-allocation-upgrade-smoke-group',
			'label'                  => 'Allocation upgrade smoke group',
			'primary_participant_id' => null,
			'setup_placeholder'      => 0,
			'display_order'          => 999999,
			'active'                 => 1,
			'created_at'             => $group_time,
			'updated_at'             => $group_time,
		)
	) ) {
		$fail( 'an active group for the allocation migration fixture could not be provisioned.' );
	}
	$assignment_group = (int) $wpdb->insert_id;
}
$exec(
	$wpdb->prepare( 'DELETE FROM %i WHERE territory_id IN (%s,%s)', $assignments, $territory_id, $circuit_territory_id ),
	'existing disposable territory-assignment fixtures could not be cleared.'
);
$exec(
	$wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $cycles, $partial_cycle_id ),
	'existing disposable territory-allocation-cycle fixture could not be cleared.'
);
$exec(
	$wpdb->prepare( 'DELETE FROM %i WHERE territory_id = %s', $map_cards, $territory_id ),
	'existing disposable territory-map-card fixture could not be cleared.'
);
$exec(
	$wpdb->prepare( 'DELETE FROM %i WHERE id IN (%s,%s)', $territories, $territory_id, $circuit_territory_id ),
	'existing disposable territory fixtures could not be cleared.'
);
$inserted_territory = $wpdb->insert(
	$territories,
	array(
		'id'               => $territory_id,
		'group_id'         => $legacy_group,
		'number'           => 9999,
		'locality'         => 'Boundaries drawn upgrade fixture',
		'status'           => 'active',
		'is_exception'     => 0,
		'boundaries_drawn' => 0,
		'created_at'       => current_time( 'mysql', true ),
		'updated_at'       => current_time( 'mysql', true ),
	)
);
if ( 1 !== $inserted_territory ) {
	$fail( 'the populated territory fixture could not be inserted.' );
}
$inserted_circuit_territory = $wpdb->insert(
	$territories,
	array(
		'id'               => $circuit_territory_id,
		'group_id'         => $legacy_group,
		'number'           => 9998,
		'locality'         => 'Circuit allocation upgrade fixture',
		'status'           => 'active',
		'is_exception'     => 0,
		'boundaries_drawn' => 0,
		'created_at'       => current_time( 'mysql', true ),
		'updated_at'       => current_time( 'mysql', true ),
	)
);
if ( 1 !== $inserted_circuit_territory ) {
	$fail( 'the circuit territory fixture could not be inserted.' );
}
$cycle_time     = current_time( 'mysql', true );
$inserted_cycle = $wpdb->insert(
	$cycles,
	array(
		'id'                         => $partial_cycle_id,
		'territory_id'               => 'clm-partial-road-count-orphan-fixture',
		'group_id'                   => null,
		'allocation_type'            => 'circuit_overseer',
		'allocation_purpose'         => 'field_service',
		'assigned_date'              => '2026-03-01',
		'estimated_completion_date'  => null,
		'status'                     => 'in_progress',
		'date_completed'             => null,
		'current_slot'               => 1,
		'source_revision'            => null,
		'progress_payload_encrypted' => null,
		'road_count'                 => 3,
		'worked_road_count'          => 1,
		'partial_road_count'         => 1,
		'row_version'                => 1,
		'key_id'                     => null,
		'created_by'                 => get_current_user_id(),
		'updated_by'                 => get_current_user_id(),
		'completed_by'               => null,
		'created_at'                 => $cycle_time,
		'updated_at'                 => $cycle_time,
	)
);
if ( 1 !== $inserted_cycle ) {
	$fail( 'the populated territory-allocation-cycle fixture could not be inserted.' );
}
$map_card_image_envelope   = Crypto::encrypt( 'renderer-provenance-image-fixture', 'territory.map_card.image', $territory_id, $legacy_group );
$map_card_payload_envelope = Crypto::encrypt( '{"version":4}', 'territory.map_card.payload', $territory_id, $legacy_group );
$map_card_time             = current_time( 'mysql', true );
$inserted_map_card         = $wpdb->insert(
	$map_cards,
	array(
		'territory_id'             => $territory_id,
		'group_id'                 => $legacy_group,
		'rendered_image_encrypted' => $map_card_image_envelope,
		'card_payload_encrypted'   => $map_card_payload_envelope,
		'renderer_provenance'      => 'pre-upgrade-fixture',
		'byte_size'                => 33,
		'width'                    => 1600,
		'height'                   => 800,
		'key_id'                   => Crypto::key_id(),
		'created_by'               => get_current_user_id(),
		'updated_by'               => get_current_user_id(),
		'created_at'               => $map_card_time,
		'updated_at'               => $map_card_time,
	)
);
if ( 1 !== $inserted_map_card ) {
	$fail( 'the populated territory-map-card fixture could not be inserted.' );
}
$assignment_time = current_time( 'mysql', true );
$assignment_rows = array(
	array(
		'id'             => 'clm-open-group-allocation-upgrade-smoke',
		'territory_id'   => $territory_id,
		'group_id'       => $assignment_group,
		'assignee_type'  => 'group',
		'overseer_name'  => 'Explicit current group',
		'service_year'   => '2026',
		'date_assigned'  => '2026-01-01',
		'date_completed' => null,
		'created_at'     => $assignment_time,
		'updated_at'     => $assignment_time,
	),
	array(
		'id'             => 'clm-completed-circuit-allocation-upgrade-smoke',
		'territory_id'   => $territory_id,
		'group_id'       => $assignment_group,
		'assignee_type'  => 'circuit_overseer',
		'overseer_name'  => 'Completed circuit overseer',
		'service_year'   => '2025',
		'date_assigned'  => '2025-01-01',
		'date_completed' => '2025-01-31',
		'created_at'     => $assignment_time,
		'updated_at'     => $assignment_time,
	),
	array(
		'id'             => 'clm-open-circuit-allocation-upgrade-smoke',
		'territory_id'   => $circuit_territory_id,
		'group_id'       => $assignment_group,
		'assignee_type'  => 'circuit_overseer',
		'overseer_name'  => 'Current circuit overseer',
		'service_year'   => '2026',
		'date_assigned'  => '2026-02-01',
		'date_completed' => null,
		'created_at'     => $assignment_time,
		'updated_at'     => $assignment_time,
	),
);
foreach ( $assignment_rows as $assignment_row ) {
	if ( 1 !== $wpdb->insert( $assignments, $assignment_row ) ) {
		$fail( 'a territory-assignment migration fixture could not be inserted.' );
	}
}
$exec(
	$wpdb->prepare( 'ALTER TABLE %i DROP COLUMN allocation_purpose', $assignments ),
	'the pre-1.0.35 territory-assignment purpose state could not be restored.'
);
$exec(
	$wpdb->prepare( 'ALTER TABLE %i DROP INDEX allocation_group_status', $territories ),
	'the pre-1.0.34 territory allocation index state could not be restored.'
);
foreach ( array( 'allocation_type', 'allocation_group_id', 'allocation_purpose' ) as $allocation_column ) {
	$exec(
		$wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $territories, $allocation_column ),
		'the pre-1.0.34 territory allocation column state could not be restored.'
	);
}
foreach ( array( 'allocation_assigned_date', 'allocation_estimated_completion_date' ) as $allocation_date_column ) {
	$exec(
		$wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $territories, $allocation_date_column ),
		'the legacy territory allocation-date state could not be restored.'
	);
}
$exec(
	$wpdb->prepare( 'ALTER TABLE %i DROP COLUMN renderer_provenance', $map_cards ),
	'the pre-1.0.37 territory-map-card provenance state could not be restored.'
);
$exec(
	$wpdb->prepare( 'ALTER TABLE %i DROP COLUMN boundaries_drawn', $territories ),
	'the schema 1.0.30 territory checklist state could not be restored.'
);
$exec(
	$wpdb->prepare( 'ALTER TABLE %i DROP COLUMN partial_road_count', $cycles ),
	'the pre-1.0.39 partial-road progress state could not be restored.'
);
update_option( Installer::DB_VERSION_OPTION, '1.0.30', false );
if ( ! Installer::maybe_upgrade() ) {
	$fail( sprintf( 'the %s upgrade was unexpectedly deferred.', Installer::SCHEMA_VERSION ) );
}
if ( Installer::SCHEMA_VERSION !== $read_schema_version() ) {
	$fail( 'the schema version did not advance after adding the territory checklist.' );
}
$partial_road_column = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT DATA_TYPE,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
		$cycles,
		'partial_road_count'
	),
	ARRAY_A
);
if (
	! is_array( $partial_road_column )
	|| 'smallint' !== strtolower( (string) ( $partial_road_column['DATA_TYPE'] ?? '' ) )
	|| 1 !== preg_match( '/\bunsigned\b/i', (string) ( $partial_road_column['COLUMN_TYPE'] ?? '' ) )
	|| 'NO' !== strtoupper( (string) ( $partial_road_column['IS_NULLABLE'] ?? '' ) )
	|| '0' !== (string) ( $partial_road_column['COLUMN_DEFAULT'] ?? '' )
) {
	$fail( 'the partial-road progress column does not match its required schema.' );
}
$upgraded_cycle = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT road_count,worked_road_count,partial_road_count FROM %i WHERE id = %s LIMIT 1',
		$cycles,
		$partial_cycle_id
	),
	ARRAY_A
);
if (
	! is_array( $upgraded_cycle )
	|| 3 !== (int) ( $upgraded_cycle['road_count'] ?? -1 )
	|| 1 !== (int) ( $upgraded_cycle['worked_road_count'] ?? -1 )
	|| 0 !== (int) ( $upgraded_cycle['partial_road_count'] ?? -1 )
) {
	$fail( 'the populated allocation cycle did not receive the partial-road default safely.' );
}
$checklist_column = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT DATA_TYPE,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
		$territories,
		'boundaries_drawn'
	),
	ARRAY_A
);
if (
	! is_array( $checklist_column )
	|| 'tinyint' !== strtolower( (string) ( $checklist_column['DATA_TYPE'] ?? '' ) )
	|| 1 !== preg_match( '/\bunsigned\b/i', (string) ( $checklist_column['COLUMN_TYPE'] ?? '' ) )
	|| 'NO' !== strtoupper( (string) ( $checklist_column['IS_NULLABLE'] ?? '' ) )
	|| '0' !== (string) ( $checklist_column['COLUMN_DEFAULT'] ?? '' )
) {
	$fail( 'the territory checklist column does not match its required schema.' );
}
$checklist_value = $wpdb->get_var(
	$wpdb->prepare( 'SELECT boundaries_drawn FROM %i WHERE id = %s LIMIT 1', $territories, $territory_id )
);
if ( '0' !== (string) $checklist_value ) {
	$fail( 'the existing territory did not receive the unchecked checklist default.' );
}

$renderer_provenance_column = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
		$map_cards,
		'renderer_provenance'
	),
	ARRAY_A
);
if (
	! is_array( $renderer_provenance_column )
	|| 'varchar' !== strtolower( (string) ( $renderer_provenance_column['DATA_TYPE'] ?? '' ) )
	|| 100 !== (int) ( $renderer_provenance_column['CHARACTER_MAXIMUM_LENGTH'] ?? 0 )
	|| 'YES' !== strtoupper( (string) ( $renderer_provenance_column['IS_NULLABLE'] ?? '' ) )
	|| null !== $column_default( $renderer_provenance_column )
) {
	$fail( 'the territory-map-card renderer provenance column does not match its required schema.' );
}
$upgraded_map_card = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT rendered_image_encrypted,card_payload_encrypted,renderer_provenance FROM %i WHERE territory_id = %s LIMIT 1',
		$map_cards,
		$territory_id
	),
	ARRAY_A
);
if (
	! is_array( $upgraded_map_card )
	|| (string) ( $upgraded_map_card['rendered_image_encrypted'] ?? '' ) !== $map_card_image_envelope
	|| (string) ( $upgraded_map_card['card_payload_encrypted'] ?? '' ) !== $map_card_payload_envelope
	|| null !== ( $upgraded_map_card['renderer_provenance'] ?? null )
) {
	$fail( 'the existing territory-map-card ciphertext was not preserved with unknown renderer provenance.' );
}

$allocation_columns = $wpdb->get_results(
	$wpdb->prepare(
		'SELECT COLUMN_NAME,DATA_TYPE,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME IN (%s,%s,%s,%s,%s)',
		$territories,
		'allocation_type',
		'allocation_group_id',
		'allocation_purpose',
		'allocation_assigned_date',
		'allocation_estimated_completion_date'
	),
	ARRAY_A
);
$columns_by_name    = array_column( (array) $allocation_columns, null, 'COLUMN_NAME' );
$expected_columns   = array(
	'allocation_type'                      => array(
		'data_type' => 'varchar',
		'nullable'  => 'NO',
		'default'   => 'unassigned',
		'unsigned'  => false,
	),
	'allocation_group_id'                  => array(
		'data_type' => 'smallint',
		'nullable'  => 'YES',
		'default'   => null,
		'unsigned'  => true,
	),
	'allocation_purpose'                   => array(
		'data_type' => 'varchar',
		'nullable'  => 'NO',
		'default'   => 'field_service',
		'unsigned'  => false,
	),
	'allocation_assigned_date'             => array(
		'data_type' => 'date',
		'nullable'  => 'YES',
		'default'   => null,
		'unsigned'  => false,
	),
	'allocation_estimated_completion_date' => array(
		'data_type' => 'date',
		'nullable'  => 'YES',
		'default'   => null,
		'unsigned'  => false,
	),
);
foreach ( $expected_columns as $column_name => $expected ) {
	$column = $columns_by_name[ $column_name ] ?? null;
	if (
		! is_array( $column )
		|| strtolower( (string) ( $column['DATA_TYPE'] ?? '' ) ) !== $expected['data_type']
		|| strtoupper( (string) ( $column['IS_NULLABLE'] ?? '' ) ) !== $expected['nullable']
		|| $column_default( $column ) !== $expected['default']
		|| ( 1 === preg_match( '/\bunsigned\b/i', (string) ( $column['COLUMN_TYPE'] ?? '' ) ) ) !== $expected['unsigned']
	) {
		$fail( 'a territory allocation column does not match its required schema.' );
	}
}
$allocation_values = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT group_id,allocation_type,allocation_group_id,allocation_purpose,allocation_assigned_date,allocation_estimated_completion_date FROM %i WHERE id = %s LIMIT 1',
		$territories,
		$territory_id
	),
	ARRAY_A
);
if (
	! is_array( $allocation_values )
	|| (int) ( $allocation_values['group_id'] ?? 0 ) !== $legacy_group
	|| 'service_group' !== (string) ( $allocation_values['allocation_type'] ?? '' )
	|| (int) ( $allocation_values['allocation_group_id'] ?? 0 ) !== $assignment_group
	|| 'field_service' !== (string) ( $allocation_values['allocation_purpose'] ?? '' )
	|| null !== ( $allocation_values['allocation_assigned_date'] ?? null )
	|| null !== ( $allocation_values['allocation_estimated_completion_date'] ?? null )
) {
	$fail( 'the open group assignment did not become the allocation with empty tracking dates while retaining the static territory owner.' );
}
$circuit_allocation = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT group_id,allocation_type,allocation_group_id,allocation_purpose,allocation_assigned_date,allocation_estimated_completion_date FROM %i WHERE id = %s LIMIT 1',
		$territories,
		$circuit_territory_id
	),
	ARRAY_A
);
if (
	! is_array( $circuit_allocation )
	|| (int) ( $circuit_allocation['group_id'] ?? 0 ) !== $legacy_group
	|| 'circuit_overseer' !== (string) ( $circuit_allocation['allocation_type'] ?? '' )
	|| null !== ( $circuit_allocation['allocation_group_id'] ?? null )
	|| 'field_service' !== (string) ( $circuit_allocation['allocation_purpose'] ?? '' )
	|| null !== ( $circuit_allocation['allocation_assigned_date'] ?? null )
	|| null !== ( $circuit_allocation['allocation_estimated_completion_date'] ?? null )
) {
	$fail( 'the open circuit-overseer assignment did not become the group-independent allocation with empty tracking dates.' );
}
$allocation_index = $wpdb->get_results(
	$wpdb->prepare(
		'SELECT SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s ORDER BY SEQ_IN_INDEX',
		$territories,
		'allocation_group_status'
	),
	ARRAY_A
);
if ( array( 'allocation_type', 'allocation_group_id', 'status' ) !== array_column( (array) $allocation_index, 'COLUMN_NAME' ) ) {
	$fail( 'the territory allocation index was not restored.' );
}
$assignment_purpose_column = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
		$assignments,
		'allocation_purpose'
	),
	ARRAY_A
);
if (
	! is_array( $assignment_purpose_column )
	|| 'varchar' !== strtolower( (string) ( $assignment_purpose_column['DATA_TYPE'] ?? '' ) )
	|| 32 !== (int) ( $assignment_purpose_column['CHARACTER_MAXIMUM_LENGTH'] ?? 0 )
	|| 'NO' !== strtoupper( (string) ( $assignment_purpose_column['IS_NULLABLE'] ?? '' ) )
	|| 'field_service' !== $column_default( $assignment_purpose_column )
) {
	$fail( 'the territory-assignment purpose snapshot column does not match its required schema.' );
}
$assignment_purposes = $wpdb->get_col(
	$wpdb->prepare(
		'SELECT allocation_purpose FROM %i WHERE territory_id IN (%s,%s) ORDER BY id',
		$assignments,
		$territory_id,
		$circuit_territory_id
	)
);
if ( 3 !== count( (array) $assignment_purposes ) || array( 'field_service' ) !== array_values( array_unique( (array) $assignment_purposes ) ) ) {
	$fail( 'legacy territory assignments did not receive the field-service purpose snapshot default.' );
}

$exec( $wpdb->prepare( 'DELETE FROM %i', $table ), 'existing disposable boundary fixtures could not be cleared.' );
$exec( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX uniq_scope', $table ), 'the global scope index could not be removed.' );
$exec( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN scope_key', $table ), 'the global scope column could not be removed.' );
$exec(
	$wpdb->prepare( 'ALTER TABLE %i MODIFY COLUMN group_id smallint(5) unsigned NOT NULL', $table ),
	'the legacy NOT NULL boundary owner could not be restored.'
);
$legacy_group_index = $wpdb->get_results(
	$wpdb->prepare(
		'SELECT SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s ORDER BY SEQ_IN_INDEX',
		$table,
		'group_id'
	),
	ARRAY_A
);
if ( ! is_array( $legacy_group_index ) || '' !== trim( (string) $wpdb->last_error ) ) {
	$fail( 'the legacy boundary-owner index could not be inspected.' );
}
if ( array() === $legacy_group_index ) {
	$exec( $wpdb->prepare( 'ALTER TABLE %i ADD KEY group_id (group_id)', $table ), 'the legacy boundary-owner index could not be restored.' );
} elseif ( array( 'group_id' ) !== array_column( $legacy_group_index, 'COLUMN_NAME' ) ) {
	$fail( 'the existing legacy boundary-owner index is malformed.' );
}

$inserted = $wpdb->insert(
	$table,
	array(
		'id'                 => $boundary_id,
		'group_id'           => $legacy_group,
		'name'               => 'Legacy congregation boundary',
		'geometry_encrypted' => $legacy_envelope,
		'coordinates'        => null,
		'key_id'             => Crypto::key_id(),
		'created_by'         => get_current_user_id(),
		'created_at'         => current_time( 'mysql', true ),
		'updated_at'         => current_time( 'mysql', true ),
	)
);
if ( 1 !== $inserted ) {
	$fail( 'the legacy encrypted boundary fixture could not be inserted.' );
}
update_option( Installer::DB_VERSION_OPTION, '1.0.29', false );
if ( '1.0.29' !== $read_schema_version() ) {
	$fail( 'the disposable schema version could not be set to 1.0.29.' );
}

if ( ! Installer::maybe_upgrade() ) {
	$fail( 'the populated boundary upgrade was unexpectedly deferred.' );
}
if ( Installer::SCHEMA_VERSION !== $read_schema_version() ) {
	$fail( 'the schema version did not advance after the verified upgrade.' );
}

$column = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT DATA_TYPE,COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
		$table,
		'group_id'
	),
	ARRAY_A
);
if (
	! is_array( $column )
	|| 'smallint' !== strtolower( (string) ( $column['DATA_TYPE'] ?? '' ) )
	|| 1 !== preg_match( '/\bunsigned\b/i', (string) ( $column['COLUMN_TYPE'] ?? '' ) )
	|| 'YES' !== strtoupper( (string) ( $column['IS_NULLABLE'] ?? '' ) )
) {
	$fail( 'the legacy boundary owner did not become nullable.' );
}

$scope_index = $wpdb->get_results(
	$wpdb->prepare(
		'SELECT NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s ORDER BY SEQ_IN_INDEX',
		$table,
		'uniq_scope'
	),
	ARRAY_A
);
if (
	1 !== count( (array) $scope_index )
	|| 0 !== (int) ( $scope_index[0]['NON_UNIQUE'] ?? 1 )
	|| 'scope_key' !== (string) ( $scope_index[0]['COLUMN_NAME'] ?? '' )
) {
	$fail( 'the unique congregation scope index was not restored.' );
}

$row = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT id,group_id,scope_key,geometry_encrypted,coordinates FROM %i WHERE id = %s LIMIT 1',
		$table,
		$boundary_id
	),
	ARRAY_A
);
if (
	! is_array( $row )
	|| null !== $row['group_id']
	|| 'congregation' !== (string) ( $row['scope_key'] ?? '' )
	|| null !== $row['coordinates']
) {
	$fail( 'the boundary row did not migrate to congregation-wide scope.' );
}
$verified = json_decode(
	Crypto::decrypt( (string) $row['geometry_encrypted'], 'territory.geometry', $boundary_id, null ),
	true,
	64,
	JSON_THROW_ON_ERROR
);
if ( $geometry !== $verified ) {
	$fail( 'the encrypted boundary geometry changed during migration.' );
}

WP_CLI::success(
	sprintf(
		'Populated territory schema and congregation boundary fixtures upgraded safely to %s.',
		Installer::SCHEMA_VERSION
	)
);
