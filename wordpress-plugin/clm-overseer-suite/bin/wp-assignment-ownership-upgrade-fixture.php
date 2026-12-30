#!/usr/bin/env php
<?php
/**
 * Seed populated meeting/support assignments made before an upgrade.
 *
 * This runs while the base-revision plugin and schema are still installed. On a
 * base below 1.0.41 the four assignment tables do not yet have group_id, and the
 * candidate package must add and backfill it during its first bootstrap. On a
 * base below 1.0.77 the two meeting tables do not yet have a classroom, and the
 * candidate must put these rows in the main hall and replace both unique keys.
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
	throw new RuntimeException( 'Assignment ownership upgrade fixture failed: ' . $message );
};

$baseline = (string) get_option( Installer::DB_VERSION_OPTION, '' );
if ( '' === $baseline ) {
	$fail( 'the base schema marker is unavailable.' );
}
if ( version_compare( $baseline, '1.0.77', '>=' ) ) {
	WP_CLI::success( 'The assignment fixture is unnecessary for this base schema.' );
	return;
}
$has_owner_group = version_compare( $baseline, '1.0.41', '>=' );

global $wpdb;
$groups              = Installer::table( 'groups' );
$participants        = Installer::table( 'participants' );
$weeks               = Installer::table( 'meeting_weeks' );
$parts               = Installer::table( 'meeting_parts' );
$assignments         = Installer::table( 'assignments' );
$schedule_revisions  = Installer::table( 'schedule_revisions' );
$schedule_details    = Installer::table( 'schedule_revision_assignments' );
$support_assignments = Installer::table( 'support_assignments' );
$support_revisions   = Installer::table( 'support_revisions' );
$support_details     = Installer::table( 'support_revision_assignments' );

$participant_id        = 'clm-owner-upgrade-participant';
$week_id               = 'clm-owner-upgrade-week';
$part_id               = 'clm-owner-upgrade-part';
$assignment_id         = 'clm-owner-upgrade-assignment';
$schedule_revision_id  = 'clm-owner-upgrade-schedule-revision';
$schedule_detail_id    = 'clm-owner-upgrade-schedule-detail';
$support_assignment_id = 'clm-owner-upgrade-support-assignment';
$support_revision_id   = 'clm-owner-upgrade-support-revision';
$support_detail_id     = 'clm-owner-upgrade-support-detail';
$group_public_id       = 'clm-owner-upgrade-group';
$now                   = current_time( 'mysql', true );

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

// Stable IDs make a failed CI run safely repeatable on the same disposable site.
foreach (
	array(
		array( $support_details, 'id', $support_detail_id ),
		array( $support_revisions, 'id', $support_revision_id ),
		array( $support_assignments, 'id', $support_assignment_id ),
		array( $schedule_details, 'id', $schedule_detail_id ),
		array( $schedule_revisions, 'id', $schedule_revision_id ),
		array( $assignments, 'id', $assignment_id ),
		array( $parts, 'id', $part_id ),
		array( $weeks, 'id', $week_id ),
		array( $participants, 'id', $participant_id ),
	) as [$table, $column, $fixture_row_id]
) {
	$exec( $wpdb->prepare( 'DELETE FROM %i WHERE %i = %s', $table, $column, $fixture_row_id ), 'an old fixture row could not be cleared.' );
}
$exec(
	$wpdb->prepare( 'DELETE FROM %i WHERE public_id = %s', $groups, $group_public_id ),
	'an old fixture group could not be cleared after its dependent rows.'
);
$insert(
	$groups,
	array(
		'public_id'                => $group_public_id,
		'label'                    => 'Ownership upgrade fixture',
		'primary_participant_id'   => null,
		'assistant_participant_id' => null,
		'setup_placeholder'        => 0,
		'display_order'            => 999999,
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
$owner = $has_owner_group ? array( 'group_id' => $group_id ) : array();

$insert(
	$participants,
	array(
		'id'         => $participant_id,
		'group_id'   => $group_id,
		'first_name' => 'Ownership',
		'last_name'  => 'Upgrade Fixture',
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
		'week_date'     => 'Monday, January 6-12',
		'bible_reading' => 'Fixture 1-2',
		'month'         => 1,
		'year'          => 2199,
		'created_at'    => $now,
		'updated_at'    => $now,
	),
	'the meeting-week fixture could not be inserted.'
);
$insert(
	$parts,
	array(
		'id'              => $part_id,
		'meeting_week_id' => $week_id,
		'section'         => 'living',
		'part_number'     => 1,
		'title'           => 'Ownership migration fixture',
		'duration'        => 5,
		'part_type'       => 'talk',
		'created_at'      => $now,
		'updated_at'      => $now,
	),
	'the meeting-part fixture could not be inserted.'
);
$insert(
	$assignments,
	$owner + array(
		'id'              => $assignment_id,
		'meeting_part_id' => $part_id,
		'participant_id'  => $participant_id,
		'role'            => 'speaker',
		'created_at'      => $now,
		'updated_at'      => $now,
	),
	'the live meeting-assignment fixture could not be inserted.'
);
$insert(
	$schedule_revisions,
	array(
		'id'               => $schedule_revision_id,
		'meeting_week_id'  => $week_id,
		'month'            => 1,
		'year'             => 2199,
		'action'           => 'before_assign',
		'format_version'   => 2,
		'assignment_count' => 1,
		'structure_hash'   => str_repeat( 'a', 64 ),
		'state_token'      => str_repeat( 'b', 64 ),
		'created_at'       => $now,
	),
	'the meeting-revision fixture could not be inserted.'
);
$insert(
	$schedule_details,
	$owner + array(
		'id'                          => $schedule_detail_id,
		'revision_id'                 => $schedule_revision_id,
		'assignment_id'               => $assignment_id,
		'meeting_part_id'             => $part_id,
		'participant_id'              => $participant_id,
		'role'                        => 'speaker',
		'same_week_conflict_override' => 0,
		'assignment_created_at'       => $now,
		'assignment_updated_at'       => $now,
	),
	'the saved meeting-assignment fixture could not be inserted.'
);
$insert(
	$support_assignments,
	$owner + array(
		'id'                => $support_assignment_id,
		'meeting_week_id'   => $week_id,
		'role'              => 'hallAttendant',
		'participant_id'    => $participant_id,
		'assignment_source' => 'manual',
		'created_at'        => $now,
		'updated_at'        => $now,
	),
	'the live support-assignment fixture could not be inserted.'
);
$insert(
	$support_revisions,
	array(
		'id'               => $support_revision_id,
		'month'            => 1,
		'year'             => 2199,
		'action'           => 'before_assign',
		'format_version'   => 1,
		'assignment_count' => 1,
		'structure_hash'   => str_repeat( 'c', 64 ),
		'state_token'      => str_repeat( 'd', 64 ),
		'created_at'       => $now,
	),
	'the support-revision fixture could not be inserted.'
);
$insert(
	$support_details,
	$owner + array(
		'id'                    => $support_detail_id,
		'revision_id'           => $support_revision_id,
		'assignment_id'         => $support_assignment_id,
		'meeting_week_id'       => $week_id,
		'role'                  => 'hallAttendant',
		'participant_id'        => $participant_id,
		'assignment_source'     => 'manual',
		'assignment_created_at' => $now,
		'assignment_updated_at' => $now,
	),
	'the saved support-assignment fixture could not be inserted.'
);

WP_CLI::success( 'Seeded one row in all four assignment tables.' );
