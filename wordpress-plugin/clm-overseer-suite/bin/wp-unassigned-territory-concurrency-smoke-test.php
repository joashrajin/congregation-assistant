#!/usr/bin/env php
<?php
/**
 * Prove the unassigned-territory number mutex under READ COMMITTED.
 *
 * @package CLM_Overseer_Suite
 */

// WP-CLI eval-file executes after bootstrap, so strict_types cannot be declared.
use CLM\OverseerSuite\Installer;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only diagnostic before WordPress is available.
	fwrite( STDERR, "Run this smoke test through WP-CLI.\n" );
	exit( 2 );
}

/** Fail the smoke test with a stable diagnostic. */
$fail = static function ( string $message ): never {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable internal CI diagnostic, never rendered in a web response.
	throw new RuntimeException( 'Unassigned territory concurrency smoke test failed: ' . $message );
};

if ( ! extension_loaded( 'mysqli' ) || ! defined( 'MYSQLI_ASYNC' ) ) {
	$fail( 'mysqli with asynchronous-query support is required.' );
}

global $wpdb;
$groups_table      = Installer::table( 'groups' );
$territories_table = Installer::table( 'territories' );
$group_fixture     = 'clm-unassigned-concurrency-anchor';
$territory_a       = 'clm-unassigned-concurrency-a';
$territory_b       = 'clm-unassigned-concurrency-b';
$territory_number  = 9876;
$created_group_id  = 0;
$connection_a      = null;
$connection_b      = null;
$async_pending     = false;
$test_error        = null;
$cleanup_errors    = array();

/** Read one required WordPress database constant with an explicit runtime type. */
$database_constant = static function ( string $name ) use ( $fail ): string {
	if ( ! defined( $name ) ) {
		$fail( 'the WordPress database configuration is incomplete.' );
	}
	$value = constant( $name );
	if ( ! is_string( $value ) ) {
		$fail( 'a WordPress database configuration value was not a string.' );
	}
	return $value;
};

$quote_identifier = static function ( string $identifier ) use ( $fail ): string {
	if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $identifier ) ) {
		$fail( 'a database table name was not a safe identifier.' );
	}
	return '`' . $identifier . '`';
};

$groups_sql      = $quote_identifier( $groups_table );
$territories_sql = $quote_identifier( $territories_table );
$anchor_sql      = "SELECT id FROM {$groups_sql} ORDER BY id LIMIT 1 FOR UPDATE";

/** Open an independent database session using the exact WordPress credentials. */
$connect = static function () use ( $fail, $database_constant ): mysqli {
	$db_host = $database_constant( 'DB_HOST' );
	$db_port = (int) ini_get( 'mysqli.default_port' );
	if ( $db_port <= 0 ) {
		$db_port = 3306;
	}
	if ( 1 === preg_match( '/^([^:]+):([0-9]+)$/', $db_host, $host_match ) ) {
		$db_host = (string) $host_match[1];
		$db_port = (int) $host_match[2];
	}
	if ( $db_port <= 0 || $db_port > 65535 ) {
		$fail( 'the WordPress database port is invalid.' );
	}
	// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- Two independent real database sessions are the subject of this CLI-only concurrency test.
	$connection = mysqli_init();
	if ( false === $connection ) {
		$fail( 'an independent mysqli session could not be initialized.' );
	}
	$connection->options( MYSQLI_OPT_CONNECT_TIMEOUT, 5 );
	// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_real_connect -- Two independent real database sessions are the subject of this CLI-only concurrency test.
	$connected = $connection->real_connect(
		$db_host,
		$database_constant( 'DB_USER' ),
		$database_constant( 'DB_PASSWORD' ),
		$database_constant( 'DB_NAME' ),
		$db_port
	);
	if ( ! $connected ) {
		$fail( 'an independent mysqli session could not connect to WordPress.' );
	}
	return $connection;
};

/** Execute a fixed statement and fail with the supplied diagnostic. */
$execute = static function ( mysqli $connection, string $sql, string $failure ) use ( $fail ): mysqli_result|bool {
	// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- Independent sessions are required to exercise a real row-lock race.
	$result = $connection->query( $sql );
	if ( false === $result ) {
		$fail( $failure . ' Database said: ' . $connection->error );
	}
	return $result;
};

/** Read the competing unassigned row while the caller owns the namespace lock. */
$find_duplicate = static function ( mysqli $connection, string $excluded_id ) use ( $territories_sql, $territory_number, $fail ): ?string {
	$sql = "SELECT id FROM {$territories_sql} WHERE group_id IS NULL AND number = ? AND id <> ? LIMIT 1 FOR UPDATE";
	// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_prepare -- Independent prepared statements are required for the real concurrency test.
	$statement = $connection->prepare( $sql );
	if ( false === $statement ) {
		$fail( 'the duplicate-number locking read could not be prepared.' );
	}
	try {
		$statement->bind_param( 'is', $territory_number, $excluded_id );
		if ( ! $statement->execute() ) {
			$fail( 'the duplicate-number locking read could not execute.' );
		}
		$result = $statement->get_result();
		if ( false === $result ) {
			$fail( 'the duplicate-number locking result could not be read.' );
		}
		$row = $result->fetch_assoc();
		return is_array( $row ) ? (string) ( $row['id'] ?? '' ) : null;
	} finally {
		$statement->close();
	}
};

/** Fail when mysqli_poll reports a connection in an error or reject set. */
$assert_poll_clean = static function ( array $poll_errors, array $reject ) use ( $fail ): void {
	if ( array() !== $poll_errors || array() !== $reject ) {
		$fail( 'the asynchronous lock wait entered an error state.' );
	}
};

/** Wait a bounded interval for one asynchronous query to become readable. */
$poll = static function ( mysqli $connection, int $seconds, int $microseconds ) use ( $fail, $assert_poll_clean ): int {
	$read        = array( $connection );
	$poll_errors = array( $connection );
	$reject      = array( $connection );
	// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_poll -- Polling proves that the second real session waits for the row mutex.
	$ready = mysqli_poll( $read, $poll_errors, $reject, $seconds, $microseconds );
	if ( false === $ready ) {
		$fail( 'the asynchronous lock wait could not be polled.' );
	}
	$assert_poll_clean( $poll_errors, $reject );
	return $ready;
};

// PHP 8 enables mysqli exceptions by default. This diagnostic reports every
// failure through its stable fail/cleanup path instead.
// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_report -- Stable exception-free cleanup is required for this CLI-only concurrency test.
mysqli_report( MYSQLI_REPORT_OFF );

try {
	foreach ( array( $territory_a, $territory_b ) as $territory_id ) {
		$wpdb->last_error = '';
		$removed          = $wpdb->delete( $territories_table, array( 'id' => $territory_id ), array( '%s' ) );
		if ( false === $removed || '' !== trim( (string) $wpdb->last_error ) ) {
			$fail( 'a stale territory fixture could not be cleared.' );
		}
	}

	$wpdb->last_error       = '';
	$existing_fixture_group = $wpdb->get_var(
		$wpdb->prepare( 'SELECT id FROM %i WHERE public_id = %s LIMIT 1', $groups_table, $group_fixture )
	);
	if ( '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( 'the stale group-anchor fixture could not be inspected.' );
	}
	if ( null !== $existing_fixture_group ) {
		if ( ! is_numeric( $existing_fixture_group ) || (int) $existing_fixture_group <= 0 ) {
			$fail( 'the stale group-anchor fixture had an invalid identifier.' );
		}
		$wpdb->last_error = '';
		$removed          = $wpdb->delete( $groups_table, array( 'id' => (int) $existing_fixture_group ), array( '%d' ) );
		if ( false === $removed || '' !== trim( (string) $wpdb->last_error ) ) {
			$fail( 'a stale group-anchor fixture could not be cleared.' );
		}
	}

	$wpdb->last_error = '';
	$anchor           = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id LIMIT 1', $groups_table ) );
	if ( '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( 'the existing group-anchor namespace could not be inspected.' );
	}
	if ( null === $anchor ) {
		$now              = current_time( 'mysql', true );
		$inserted         = $wpdb->insert(
			$groups_table,
			array(
				'public_id'         => $group_fixture,
				'label'             => 'Unassigned concurrency anchor',
				'setup_placeholder' => 0,
				'display_order'     => 0,
				'active'            => 1,
				'created_at'        => $now,
				'updated_at'        => $now,
			)
		);
		$created_group_id = (int) $wpdb->insert_id;
		if ( 1 !== $inserted || $created_group_id <= 0 ) {
			$fail( 'the guaranteed group-anchor fixture could not be created.' );
		}
	} elseif ( ! is_numeric( $anchor ) || (int) $anchor <= 0 ) {
		$fail( 'the existing group-anchor namespace had an invalid identifier.' );
	}

	$wpdb->last_error = '';
	$existing_number  = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT id FROM %i WHERE group_id IS NULL AND number = %d LIMIT 1',
			$territories_table,
			$territory_number
		)
	);
	if ( '' !== trim( (string) $wpdb->last_error ) ) {
		$fail( 'the disposable unassigned territory number could not be inspected.' );
	}
	if ( null !== $existing_number ) {
		$fail( 'the disposable unassigned territory number was already in use.' );
	}

	$connection_a = $connect();
	$connection_b = $connect();
	foreach ( array( $connection_a, $connection_b ) as $connection ) {
		$execute( $connection, 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED', 'READ COMMITTED could not be selected.' );
		$execute( $connection, 'SET SESSION innodb_lock_wait_timeout = 5', 'the bounded InnoDB lock timeout could not be selected.' );
		$execute( $connection, 'START TRANSACTION', 'the concurrency transaction could not start.' );
	}

	// Transaction A owns the exact permanent anchor used by the domain writer.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifier is Installer-owned and allowlisted before interpolation.
	$anchor_result_a = $execute( $connection_a, $anchor_sql, 'transaction A could not lock the namespace anchor.' );
	if ( ! $anchor_result_a instanceof mysqli_result ) {
		$fail( 'transaction A returned no namespace-anchor result.' );
	}
	$anchor_row_a = $anchor_result_a->fetch_assoc();
	if ( ! is_array( $anchor_row_a ) || (int) ( $anchor_row_a['id'] ?? 0 ) <= 0 ) {
		$fail( 'transaction A did not lock a guaranteed group row.' );
	}
	if ( null !== $find_duplicate( $connection_a, $territory_a ) ) {
		$fail( 'transaction A found an unexpected duplicate fixture.' );
	}

	// The asynchronous query must remain pending while A owns the anchor. A
	// missing-row range lock alone would not provide this guarantee at this
	// isolation level.
	// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- This independent asynchronous locking read is the behavior under test; identifier is allowlisted above.
	$started = $connection_b->query( $anchor_sql, MYSQLI_ASYNC );
	if ( true !== $started ) {
		$fail( 'transaction B could not start its asynchronous namespace lock.' );
	}
	$async_pending = true;
	if ( 0 !== $poll( $connection_b, 0, 250000 ) ) {
		$fail( 'transaction B did not wait for transaction A to release the namespace anchor.' );
	}

	$insert_sql = "INSERT INTO {$territories_sql} (id,group_id,number,locality,status,is_exception,boundaries_drawn,created_at,updated_at) VALUES (?,NULL,?,'Concurrency smoke fixture','active',0,0,UTC_TIMESTAMP(),UTC_TIMESTAMP())";
	// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_prepare -- Independent prepared statement participates in the real lock race.
	$insert = $connection_a->prepare( $insert_sql );
	if ( false === $insert ) {
		$fail( 'transaction A could not prepare its unassigned territory insert.' );
	}
	try {
		$insert->bind_param( 'si', $territory_a, $territory_number );
		if ( ! $insert->execute() || 1 !== $insert->affected_rows ) {
			$fail( 'transaction A could not insert its unassigned territory.' );
		}
	} finally {
		$insert->close();
	}
	$execute( $connection_a, 'COMMIT', 'transaction A could not commit its unassigned territory.' );

	if ( 1 !== $poll( $connection_b, 5, 0 ) ) {
		$fail( 'transaction B did not acquire the namespace anchor after transaction A committed.' );
	}
	// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_reap_async_query -- Reaping the independent lock query completes the concurrency assertion.
	$anchor_result_b = $connection_b->reap_async_query();
	$async_pending   = false;
	if ( ! $anchor_result_b instanceof mysqli_result ) {
		$fail( 'transaction B returned no namespace-anchor result.' );
	}
	$anchor_row_b = $anchor_result_b->fetch_assoc();
	if ( (string) ( $anchor_row_a['id'] ?? '' ) !== (string) ( $anchor_row_b['id'] ?? '' ) ) {
		$fail( 'the two transactions did not serialize on the same permanent group row.' );
	}
	if ( $territory_a !== $find_duplicate( $connection_b, $territory_b ) ) {
		$fail( 'transaction B did not observe transaction A after waiting on the namespace anchor.' );
	}
	$execute( $connection_b, 'ROLLBACK', 'transaction B could not roll back after detecting the duplicate.' );
} catch ( Throwable $error ) {
	$test_error = $error;
} finally {
	// Releasing A first also releases the anchor if a failure occurred while B's
	// asynchronous query was waiting. B can then be reaped and rolled back rather
	// than leaving a server thread behind.
	if ( $connection_a instanceof mysqli ) {
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- Best-effort transaction cleanup for an independent test connection.
		$connection_a->query( 'ROLLBACK' );
	}
	if ( $connection_b instanceof mysqli && $async_pending ) {
		$read                = array( $connection_b );
		$cleanup_poll_errors = array( $connection_b );
		$reject              = array( $connection_b );
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_poll -- Best-effort cleanup of a potentially pending test query.
		$pending_ready = mysqli_poll( $read, $cleanup_poll_errors, $reject, 5, 0 );
		if ( is_int( $pending_ready ) && $pending_ready > 0 ) {
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_reap_async_query -- Best-effort cleanup of a potentially pending test query.
			$connection_b->reap_async_query();
			$async_pending = false;
		} else {
			$cleanup_errors[] = 'the pending namespace-lock query could not be reaped';
		}
	}
	if ( $connection_b instanceof mysqli && ! $async_pending ) {
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- Best-effort transaction cleanup for an independent test connection.
		$connection_b->query( 'ROLLBACK' );
	}
	if ( $connection_a instanceof mysqli ) {
		$connection_a->close();
	}
	if ( $connection_b instanceof mysqli ) {
		$connection_b->close();
	}

	foreach ( array( $territory_a, $territory_b ) as $territory_id ) {
		$wpdb->last_error = '';
		$removed          = $wpdb->delete( $territories_table, array( 'id' => $territory_id ), array( '%s' ) );
		if ( false === $removed || '' !== trim( (string) $wpdb->last_error ) ) {
			$cleanup_errors[] = 'a territory fixture could not be removed';
		}
	}
	if ( $created_group_id > 0 ) {
		$wpdb->last_error = '';
		$removed          = $wpdb->delete( $groups_table, array( 'id' => $created_group_id ), array( '%d' ) );
		if ( false === $removed || '' !== trim( (string) $wpdb->last_error ) ) {
			$cleanup_errors[] = 'the group-anchor fixture could not be removed';
		}
	}
}

if ( array() !== $cleanup_errors ) {
	$message = 'teardown failed: ' . implode( '; ', $cleanup_errors ) . '.';
	if ( $test_error instanceof Throwable ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WP-CLI-only diagnostic; no HTML response is rendered.
		throw new RuntimeException( $message, 0, $test_error );
	}
	$fail( $message );
}
if ( $test_error instanceof Throwable ) {
	throw $test_error;
}

WP_CLI::success( 'Serialized competing unassigned territory numbers on a permanent InnoDB row at READ COMMITTED.' );
