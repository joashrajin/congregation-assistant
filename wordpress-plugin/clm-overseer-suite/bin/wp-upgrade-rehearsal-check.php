#!/usr/bin/env php
<?php
/**
 * Assert that an upgrade over a previously released schema completed.
 *
 * Runs after the candidate build has been unzipped over an installation created
 * by the base revision, so every table already exists in its older shape. Unlike
 * a fixture-driven migration test this makes no assumption about which table or
 * column changed, which is the point: a release that alters a column in a way
 * dbDelta cannot apply must fail here rather than on a live site.
 *
 * @package CLM_Overseer_Suite
 */

// WP-CLI eval-file executes after bootstrap, so strict_types cannot be declared.
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Installer;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only diagnostic before WordPress is available.
	fwrite( STDERR, "Run this rehearsal check through WP-CLI.\n" );
	exit( 2 );
}

/** Fail the rehearsal with a stable diagnostic. */
$fail = static function ( string $message ): never {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable internal CI diagnostic, never rendered in a web response.
	throw new RuntimeException( 'Schema upgrade rehearsal failed: ' . $message );
};

// Recorded by the workflow before the candidate build was unpacked, because
// Plugin::boot() has already run maybe_upgrade() by the time this file is
// evaluated and the option now reports the post-upgrade version.
$baseline = (string) getenv( 'CLM_REHEARSAL_BASE_SCHEMA' );
if ( '' === $baseline ) {
	$fail( 'CLM_REHEARSAL_BASE_SCHEMA was not set, so no base installation was rehearsed.' );
}

// Calling the upgrade again must be a no-op that still reports readiness.
if ( ! Installer::maybe_upgrade() ) {
	$fail( 'the upgrade was deferred rather than completed.' );
}

$installed = (string) get_option( Installer::DB_VERSION_OPTION, '' );
if ( Installer::SCHEMA_VERSION !== $installed ) {
	$fail(
		sprintf(
			'the schema version did not advance to %s; the database still reports %s.',
			Installer::SCHEMA_VERSION,
			'' === $installed ? '(none)' : $installed
		)
	);
}

$mismatches = Installer::schema_mismatches();
if ( array() !== $mismatches ) {
	$fail( 'the upgraded database still differs from the declaration: ' . implode( ' ', $mismatches ) );
}

// Schema 1.0.64 added clm_manage_shepherding, which every exact role profile
// check reads. The upgrade gives each managed account an explicit key, so the
// base installation's Coordinator must still match his exact profile (and
// keep connect links, messages and territory cards) and now hold it.
if ( version_compare( $baseline, '1.0.64', '<' ) ) {
	$coordinator = get_user_by( 'login', 'clm-admin' );
	if ( $coordinator instanceof WP_User ) {
		clean_user_cache( (int) $coordinator->ID );
		$coordinator = get_user_by( 'id', (int) $coordinator->ID );
	}
	if (
		! $coordinator instanceof WP_User
		|| Capabilities::ROLE_COORDINATOR !== Capabilities::exact_connect_link_role( $coordinator )
		|| Capabilities::ROLE_COORDINATOR !== Capabilities::exact_messaging_role( $coordinator )
		|| Capabilities::ROLE_COORDINATOR !== Capabilities::exact_mobile_territory_role( $coordinator )
		|| true !== ( $coordinator->caps[ Capabilities::MANAGE_SHEPHERDING ] ?? null )
		|| ! user_can( $coordinator, Capabilities::MANAGE_SHEPHERDING )
	) {
		$fail( 'the base installation\'s Coordinator no longer matches his exact role profile with the shepherding capability.' );
	}
}

if ( version_compare( $baseline, '1.0.41', '<' ) ) {
	global $wpdb;
	$participant_id   = 'clm-owner-upgrade-participant';
	$wpdb->last_error = '';
	$expected_group   = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT group_id FROM %i WHERE id = %s',
			Installer::table( 'participants' ),
			$participant_id
		)
	);
	if ( ! is_numeric( $expected_group ) || (int) $expected_group < 1 || '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( 'the populated participant ownership fixture is missing after upgrade.' );
	}

	$fixtures = array(
		'assignments'                   => 'clm-owner-upgrade-assignment',
		'schedule_revision_assignments' => 'clm-owner-upgrade-schedule-detail',
		'support_assignments'           => 'clm-owner-upgrade-support-assignment',
		'support_revision_assignments'  => 'clm-owner-upgrade-support-detail',
	);
	foreach ( $fixtures as $logical_table => $fixture_id ) {
		$wpdb->last_error = '';
		$owner            = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT group_id FROM %i WHERE id = %s',
				Installer::table( $logical_table ),
				$fixture_id
			)
		);
		if ( ! is_numeric( $owner ) || (int) $owner !== (int) $expected_group || '' !== trim( (string) $wpdb->last_error ) ) {
			$fail( sprintf( 'the populated %s row was not backfilled to its participant owner.', $logical_table ) );
		}
	}
}

if ( version_compare( $baseline, '1.0.41', '>=' ) && version_compare( $baseline, '1.0.42', '<' ) ) {
	global $wpdb;
	$wpdb->last_error = '';
	$rows             = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT id,section,title,duration,part_type,requires_assistant,min_rating,is_placeholder,row_version'
			. ' FROM %i WHERE meeting_week_id = %s ORDER BY part_number',
			Installer::table( 'meeting_parts' ),
			'clm-wtys-upgrade-week'
		),
		ARRAY_A
	);
	if ( ! is_array( $rows ) || 7 !== count( $rows ) || '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( 'the populated What Would You Say? part fixtures are missing after upgrade.' );
	}
	$parts_by_id = array();
	foreach ( $rows as $row ) {
		$parts_by_id[ (string) ( $row['id'] ?? '' ) ] = $row;
	}
	$assert_part = static function ( string $id, array $expected ) use ( $parts_by_id, $fail ): void {
		$row = $parts_by_id[ $id ] ?? null;
		if ( ! is_array( $row ) ) {
			$fail( 'the populated part fixture ' . $id . ' is missing after upgrade.' );
		}
		foreach ( $expected as $column => $value ) {
			$actual = $row[ $column ] ?? null;
			if ( is_int( $value ) ) {
				$actual = is_numeric( $actual ) ? (int) $actual : $actual;
			}
			if ( $value !== $actual ) {
				$fail( sprintf( 'the %s fixture has unexpected %s after upgrade.', $id, $column ) );
			}
		}
	};
	$assert_part(
		'clm-wtys-exact-question',
		array(
			'title'       => 'What Would You Say?',
			'part_type'   => 'whatWouldYouSay',
			'min_rating'  => 1,
			'row_version' => 2,
		)
	);
	$assert_part(
		'clm-wtys-exact-no-question',
		array(
			'title'       => 'What Would You Say?',
			'part_type'   => 'whatWouldYouSay',
			'min_rating'  => 3,
			'row_version' => 2,
		)
	);
	$assert_part(
		'clm-wtys-near-title',
		array(
			'title'       => 'What Would You Say About This?',
			'part_type'   => 'talk',
			'min_rating'  => 4,
			'row_version' => 1,
		)
	);
	$assert_part(
		'clm-wtys-near-duration',
		array(
			'duration'    => 5,
			'part_type'   => 'talk',
			'min_rating'  => 4,
			'row_version' => 1,
		)
	);
	$assert_part(
		'clm-wtys-near-section',
		array(
			'section'     => 'living',
			'part_type'   => 'talk',
			'min_rating'  => 4,
			'row_version' => 1,
		)
	);
	$assert_part(
		'clm-wtys-near-assistant',
		array(
			'requires_assistant' => 1,
			'part_type'          => 'talk',
			'min_rating'         => 4,
			'row_version'        => 1,
		)
	);
	$assert_part(
		'clm-wtys-near-placeholder',
		array(
			'is_placeholder' => 1,
			'part_type'      => 'talk',
			'min_rating'     => 4,
			'row_version'    => 1,
		)
	);

	$wpdb->last_error = '';
	$assignment       = $wpdb->get_row(
		$wpdb->prepare(
			'SELECT id,meeting_part_id,participant_id,group_id,role FROM %i WHERE id = %s',
			Installer::table( 'assignments' ),
			'clm-wtys-upgrade-assignment'
		),
		ARRAY_A
	);
	if (
		! is_array( $assignment )
		|| 'clm-wtys-upgrade-assignment' !== (string) ( $assignment['id'] ?? '' )
		|| 'clm-wtys-exact-question' !== (string) ( $assignment['meeting_part_id'] ?? '' )
		|| 'clm-wtys-upgrade-participant' !== (string) ( $assignment['participant_id'] ?? '' )
		|| 'speaker' !== (string) ( $assignment['role'] ?? '' )
		|| (int) ( $assignment['group_id'] ?? 0 ) < 1
		|| '' !== trim( (string) $wpdb->last_error )
	) {
		$fail( 'the existing What Would You Say? assignment changed or disappeared during upgrade.' );
	}

	$wpdb->last_error = '';
	$approval         = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT is_approved_what_would_you_say FROM %i WHERE id = %s',
			Installer::table( 'participants' ),
			'clm-wtys-upgrade-participant'
		)
	);
	if ( 0 !== (int) $approval || '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( 'the new participant approval did not receive its safe false default.' );
	}
}

// Schema 1.0.77 gave assignments a classroom and put it into two unique keys
// that kept their names. dbDelta cannot replace such a key, so the plugin does it
// first. The seeded assignments must be in the main hall afterwards, and an
// upgrade that stopped at any point before must be completed by the next start.
if ( version_compare( $baseline, '1.0.77', '<' ) ) {
	global $wpdb;
	$live_table  = Installer::table( 'assignments' );
	$saved_table = Installer::table( 'schedule_revision_assignments' );
	$live_key    = 'uniq_part_role (meeting_part_id,role)';
	$saved_key   = 'uniq_revision_slot (revision_id,meeting_part_id,role)';

	$assert_main_hall = static function ( string $state ) use ( $wpdb, $fail, $live_table, $saved_table ): void {
		foreach (
			array(
				$live_table  => 'clm-owner-upgrade-assignment',
				$saved_table => 'clm-owner-upgrade-schedule-detail',
			) as $table => $fixture_id
		) {
			$wpdb->last_error = '';
			$classroom        = $wpdb->get_var( $wpdb->prepare( 'SELECT classroom FROM %i WHERE id = %s', $table, $fixture_id ) );
			if ( 'main' !== $classroom || '' !== trim( (string) $wpdb->last_error ) ) {
				$fail( sprintf( 'the populated %s row is not in the main hall (%s).', $table, $state ) );
			}
		}
	};
	$assert_main_hall( 'after the upgrade' );

	$columns_only = array(
		array( $live_table, 'DROP INDEX uniq_part_role, ADD UNIQUE KEY ' . $live_key ),
		array( $saved_table, 'DROP INDEX uniq_revision_slot, ADD UNIQUE KEY ' . $saved_key ),
	);
	foreach (
		array(
			'both columns were added but no key was replaced' => $columns_only,
			'only the first table was finished'            => array(
				array( $saved_table, 'DROP INDEX uniq_revision_slot, DROP COLUMN classroom, ADD UNIQUE KEY ' . $saved_key ),
			),
			'the old keys were dropped and none was added' => array(
				array( $live_table, 'DROP INDEX uniq_part_role' ),
				array( $saved_table, 'DROP INDEX uniq_revision_slot, DROP COLUMN classroom' ),
			),
		) as $state => $changes
	) {
		foreach ( $changes as list( $table, $change ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed DDL from the list above, only on a disposable rehearsal database.
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ' . $change, $table ) ) ) {
				$fail( sprintf( 'the interrupted state could not be prepared: %s.', $state ) );
			}
		}
		update_option( Installer::DB_VERSION_OPTION, '1.0.76', false );
		if ( ! Installer::maybe_upgrade() || Installer::SCHEMA_VERSION !== (string) get_option( Installer::DB_VERSION_OPTION, '' ) ) {
			$fail( sprintf( 'an interrupted upgrade was not completed: %s.', $state ) );
		}
		$mismatches = Installer::schema_mismatches();
		if ( array() !== $mismatches ) {
			$fail( sprintf( 'an interrupted upgrade left schema drift (%s): %s', $state, implode( ' ', $mismatches ) ) );
		}
		$assert_main_hall( $state );
	}
}

// Schema 1.0.89 keeps names away from publishers until their month is published.
// Whatever a base installation already had stays seen: no row waits, and the
// months with names count as published. The base may have had none, so the step
// runs again over a talk and a cart duty that are certainly there.
if ( version_compare( $baseline, '1.0.89', '<' ) ) {
	global $wpdb;
	$rehearsal_tables = array(
		'assignments',
		'support_assignments',
		'service_schedule_assignments',
		'watchtower_conductors',
		'public_talks',
		// The saved versions of the first three.
		'schedule_revision_assignments',
		'support_revision_assignments',
		'service_schedule_revision_assignments',
	);
	foreach ( $rehearsal_tables as $logical_table ) {
		$wpdb->last_error = '';
		$waiting          = 'public_talks' === $logical_table
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE draft_roles <> ''", Installer::table( $logical_table ) ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_draft <> 0', Installer::table( $logical_table ) ) );
		if ( '0' !== (string) $waiting || '' !== trim( (string) $wpdb->last_error ) ) {
			$fail( sprintf( 'a row of %s that everybody saw waits to be published after the upgrade.', $logical_table ) );
		}
	}

	$rehearsal_now     = gmdate( 'Y-m-d H:i:s' );
	$rehearsal_monday  = current_datetime()->modify( 'monday next week' )->modify( '+4 weeks' );
	$rehearsal_month   = $rehearsal_monday->format( 'Y-m' );
	$rehearsal_talk    = 'clm-draft-upgrade-talk';
	$rehearsal_duty    = 'clm-draft-upgrade-duty';
	$rehearsal_months  = Installer::table( 'schedule_publications' );
	$rehearsal_created = (int) $wpdb->insert(
		Installer::table( 'public_talks' ),
		array(
			'id'                   => $rehearsal_talk,
			'date'                 => $rehearsal_monday->modify( '+6 days' )->format( 'Y-m-d' ),
			'title'                => 'Upgrade rehearsal talk',
			'speaker_name'         => 'Visiting Speaker',
			'speaker_congregation' => '',
			'speaker_email'        => '',
			'is_local'             => 0,
			'status'               => 'planned',
			'media_notes'          => '',
			'notes'                => '',
			'row_version'          => 1,
			'created_at'           => $rehearsal_now,
			'updated_at'           => $rehearsal_now,
		)
	) + (int) $wpdb->insert(
		Installer::table( 'service_schedule_assignments' ),
		array(
			'id'              => $rehearsal_duty,
			'kind'            => 'cart_group',
			'slot_key'        => $rehearsal_monday->format( 'o-\WW' ),
			'assignment_date' => $rehearsal_monday->modify( '+5 days' )->format( 'Y-m-d' ),
			'group_id'        => 1,
			'participant_id'  => null,
			'row_version'     => 1,
			'created_at'      => $rehearsal_now,
			'updated_at'      => $rehearsal_now,
		)
	);
	if ( 2 !== $rehearsal_created ) {
		$fail( 'the talk and the duty for the published months could not be stored: ' . (string) $wpdb->last_error );
	}
	foreach ( array( 'first', 'repeated' ) as $rehearsal_run ) {
		update_option( Installer::DB_VERSION_OPTION, '1.0.88', false );
		if ( ! Installer::maybe_upgrade() || Installer::SCHEMA_VERSION !== (string) get_option( Installer::DB_VERSION_OPTION, '' ) ) {
			$fail( sprintf( 'the %s run of the step to 1.0.89 was not completed.', $rehearsal_run ) );
		}
		$published = $wpdb->get_results( $wpdb->prepare( 'SELECT kind,published_at FROM %i WHERE month = %s AND kind IN (%s,%s) ORDER BY BINARY kind', $rehearsal_months, $rehearsal_month, 'publicTalks', 'service' ), ARRAY_A );
		if ( ! is_array( $published ) || array( 'publicTalks', 'service' ) !== array_column( $published, 'kind' ) || in_array( null, array_column( $published, 'published_at' ), true ) ) {
			$fail( sprintf( 'the months that had names do not count as published after the %s run.', $rehearsal_run ) );
		}
		if ( 'repeated' === $rehearsal_run && array( '2026-01-01 00:00:00' ) !== array_values( array_unique( array_column( $published, 'published_at' ) ) ) ) {
			$fail( 'a repeated upgrade published the months again.' );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET published_at = %s WHERE month = %s', $rehearsal_months, '2026-01-01 00:00:00', $rehearsal_month ) );
	}
	$wpdb->delete( Installer::table( 'public_talks' ), array( 'id' => $rehearsal_talk ) );
	$wpdb->delete( Installer::table( 'service_schedule_assignments' ), array( 'id' => $rehearsal_duty ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE month = %s', $rehearsal_months, $rehearsal_month ) );
}

// Schema 1.0.91 sets the auto-fill of everyone with "Do not use for meeting parts" to 0%.
if ( version_compare( $baseline, '1.0.91', '<' ) ) {
	global $wpdb;
	$rehearsal_people = Installer::table( 'participants' );
	if ( '0' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_excluded_from_meeting_parts = 1 AND recommendation_percentage <> 0', $rehearsal_people ) ) ) {
		$fail( 'a publisher who is not used for meeting parts kept an auto-fill frequency after the upgrade.' );
	}
	$rehearsal_now       = gmdate( 'Y-m-d H:i:s' );
	$rehearsal_frequency = array(
		'clm-frequency-excluded' => array( 1, 50 ),
		'clm-frequency-allowed'  => array( 0, 50 ),
	);
	foreach ( $rehearsal_frequency as $rehearsal_person => $rehearsal_values ) {
		$rehearsal_created = $wpdb->insert(
			$rehearsal_people,
			array(
				'id'                             => $rehearsal_person,
				'group_id'                       => 1,
				'first_name'                     => 'Upgrade',
				'last_name'                      => 'Rehearsal',
				'gender'                         => 'F',
				'is_excluded_from_meeting_parts' => $rehearsal_values[0],
				'recommendation_percentage'      => $rehearsal_values[1],
				'created_at'                     => $rehearsal_now,
				'updated_at'                     => $rehearsal_now,
			)
		);
		if ( 1 !== $rehearsal_created ) {
			$fail( 'the publishers for the auto-fill step could not be stored: ' . (string) $wpdb->last_error );
		}
	}
	update_option( Installer::DB_VERSION_OPTION, '1.0.90', false );
	if ( ! Installer::maybe_upgrade() || Installer::SCHEMA_VERSION !== (string) get_option( Installer::DB_VERSION_OPTION, '' ) ) {
		$fail( 'the step to 1.0.91 was not completed.' );
	}
	foreach ( array(
		'clm-frequency-excluded' => '0',
		'clm-frequency-allowed'  => '50',
	) as $rehearsal_person => $rehearsal_expected ) {
		if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT recommendation_percentage FROM %i WHERE id = %s', $rehearsal_people, $rehearsal_person ) ) !== $rehearsal_expected ) {
			$fail( sprintf( 'the step to 1.0.91 left the wrong auto-fill frequency for %s.', $rehearsal_person ) );
		}
		$wpdb->delete( $rehearsal_people, array( 'id' => $rehearsal_person ) );
	}
}

WP_CLI::success(
	sprintf(
		'Upgraded a populated schema %s installation to %s with no remaining schema drift.',
		$baseline,
		Installer::SCHEMA_VERSION
	)
);
