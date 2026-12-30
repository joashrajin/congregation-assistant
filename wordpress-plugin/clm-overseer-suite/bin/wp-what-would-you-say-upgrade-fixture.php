#!/usr/bin/env php
<?php
/**
 * Seed pre-1.0.42 What Would You Say? migration fixtures.
 *
 * This runs while the base-revision plugin and schema are still installed.
 * Candidate bootstrap must selectively reclassify the exact legacy rows while
 * retaining near misses and their existing assignment identifiers unchanged.
 *
 * @package CLM_Overseer_Suite
 */

// WP-CLI eval-file executes after bootstrap, so strict_types cannot be declared.
use CLM\OverseerSuite\Installer;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only diagnostic before WordPress is available.
	fwrite( STDERR, "Run this upgrade fixture through WP-CLI.\n" );
	exit( 2 );
}

/** Fail fixture setup with a stable CI diagnostic. */
$fail = static function ( string $message ): never {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable internal CI diagnostic, never rendered in a web response.
	throw new RuntimeException( 'What Would You Say? upgrade fixture failed: ' . $message );
};

$baseline = (string) get_option( Installer::DB_VERSION_OPTION, '' );
if ( '' === $baseline ) {
	$fail( 'the base schema marker is unavailable.' );
}
if ( version_compare( $baseline, '1.0.41', '<' ) || version_compare( $baseline, '1.0.42', '>=' ) ) {
	WP_CLI::success( 'What Would You Say? fixture is unnecessary for this base schema.' );
	return;
}

global $wpdb;
$groups          = Installer::table( 'groups' );
$participants    = Installer::table( 'participants' );
$weeks           = Installer::table( 'meeting_weeks' );
$parts           = Installer::table( 'meeting_parts' );
$assignments     = Installer::table( 'assignments' );
$group_public_id = 'clm-wtys-upgrade-group';
$participant_id  = 'clm-wtys-upgrade-participant';
$week_id         = 'clm-wtys-upgrade-week';
$assignment_id   = 'clm-wtys-upgrade-assignment';
$now             = current_time( 'mysql', true );

$part_rows = array(
	array(
		'id'                 => 'clm-wtys-exact-question',
		'section'            => 'ministry',
		'title'              => 'What Would You Say?',
		'duration'           => 6,
		'part_type'          => 'talk',
		'requires_assistant' => 0,
		'min_rating'         => 4,
		'is_placeholder'     => 0,
	),
	array(
		'id'                 => 'clm-wtys-exact-no-question',
		'section'            => 'ministry',
		'title'              => 'What Would You Say',
		'duration'           => 6,
		'part_type'          => 'talk',
		'requires_assistant' => 0,
		'min_rating'         => 3,
		'is_placeholder'     => 0,
	),
	array(
		'id'                 => 'clm-wtys-near-title',
		'section'            => 'ministry',
		'title'              => 'What Would You Say About This?',
		'duration'           => 6,
		'part_type'          => 'talk',
		'requires_assistant' => 0,
		'min_rating'         => 4,
		'is_placeholder'     => 0,
	),
	array(
		'id'                 => 'clm-wtys-near-duration',
		'section'            => 'ministry',
		'title'              => 'What Would You Say?',
		'duration'           => 5,
		'part_type'          => 'talk',
		'requires_assistant' => 0,
		'min_rating'         => 4,
		'is_placeholder'     => 0,
	),
	array(
		'id'                 => 'clm-wtys-near-section',
		'section'            => 'living',
		'title'              => 'What Would You Say?',
		'duration'           => 6,
		'part_type'          => 'talk',
		'requires_assistant' => 0,
		'min_rating'         => 4,
		'is_placeholder'     => 0,
	),
	array(
		'id'                 => 'clm-wtys-near-assistant',
		'section'            => 'ministry',
		'title'              => 'What Would You Say?',
		'duration'           => 6,
		'part_type'          => 'talk',
		'requires_assistant' => 1,
		'min_rating'         => 4,
		'is_placeholder'     => 0,
	),
	array(
		'id'                 => 'clm-wtys-near-placeholder',
		'section'            => 'ministry',
		'title'              => 'What Would You Say?',
		'duration'           => 6,
		'part_type'          => 'talk',
		'requires_assistant' => 0,
		'min_rating'         => 4,
		'is_placeholder'     => 1,
	),
);

$exec   = static function ( string $query, string $failure ) use ( $wpdb, $fail ): void {
	$wpdb->last_error = '';
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every caller supplies a query prepared with identifier placeholders.
	$result = $wpdb->query( $query );
	if ( false === $result || '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( $failure );
	}
};
$insert = static function ( string $table, array $row, string $failure ) use ( $wpdb, $fail ): void {
	$wpdb->last_error = '';
	if ( 1 !== $wpdb->insert( $table, $row ) || '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( $failure );
	}
};

$exec( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $assignments, $assignment_id ), 'an old assignment fixture could not be cleared.' );
foreach ( array_reverse( $part_rows ) as $part ) {
	$exec( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $parts, $part['id'] ), 'an old part fixture could not be cleared.' );
}
$exec( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $weeks, $week_id ), 'an old week fixture could not be cleared.' );
$exec( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $participants, $participant_id ), 'an old participant fixture could not be cleared.' );
$exec( $wpdb->prepare( 'DELETE FROM %i WHERE public_id = %s', $groups, $group_public_id ), 'an old group fixture could not be cleared.' );

$insert(
	$groups,
	array(
		'public_id'                => $group_public_id,
		'label'                    => 'What Would You Say? upgrade fixture',
		'primary_participant_id'   => null,
		'assistant_participant_id' => null,
		'setup_placeholder'        => 0,
		'display_order'            => 999998,
		'active'                   => 1,
		'created_at'               => $now,
		'updated_at'               => $now,
		'deleted_at'               => null,
	),
	'the isolated active group fixture could not be inserted.'
);
$group_id = (int) $wpdb->insert_id;
if ( $group_id < 1 ) {
	$fail( 'the isolated active group fixture has no durable identifier.' );
}

$insert(
	$participants,
	array(
		'id'         => $participant_id,
		'group_id'   => $group_id,
		'first_name' => 'Legacy',
		'last_name'  => 'Assignment Fixture',
		'gender'     => 'M',
		'created_at' => $now,
		'updated_at' => $now,
	),
	'the participant fixture could not be inserted.'
);
$insert(
	$weeks,
	array(
		'id'            => $week_id,
		'week_date'     => 'SEPTEMBER 24',
		'bible_reading' => 'Fixture 1-2',
		'month'         => 9,
		'year'          => 2198,
		'row_version'   => 1,
		'created_at'    => $now,
		'updated_at'    => $now,
	),
	'the meeting-week fixture could not be inserted.'
);
foreach ( $part_rows as $index => $part ) {
	$insert(
		$parts,
		array_merge(
			$part,
			array(
				'meeting_week_id'     => $week_id,
				'part_number'         => $index + 1,
				'song_number'         => null,
				'delegated'           => 0,
				'start_time_override' => null,
				'row_version'         => 1,
				'created_at'          => $now,
				'updated_at'          => $now,
			)
		),
		'the meeting-part fixture could not be inserted.'
	);
}
$insert(
	$assignments,
	array(
		'id'                          => $assignment_id,
		'meeting_part_id'             => 'clm-wtys-exact-question',
		'participant_id'              => $participant_id,
		'group_id'                    => $group_id,
		'role'                        => 'speaker',
		'same_week_conflict_override' => 0,
		'created_by'                  => get_current_user_id(),
		'created_at'                  => $now,
		'updated_at'                  => null,
	),
	'the existing assignment fixture could not be inserted.'
);

WP_CLI::success( 'Seeded exact and near-miss pre-1.0.42 What Would You Say? fixtures.' );
