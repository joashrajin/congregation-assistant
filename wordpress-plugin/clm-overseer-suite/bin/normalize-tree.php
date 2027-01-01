#!/usr/bin/env php
<?php
/**
 * Normalize a staged release tree before reproducible ZIP creation.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

// Not $argv: PHPStan on GitHub calls it undefined with PHP 8.5.
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Command line arguments of a build script outside WordPress.
$arguments = array_values( (array) ( $_SERVER['argv'] ?? array() ) );
if ( 'cli' !== PHP_SAPI || 3 !== count( $arguments ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only STDERR usage message outside WordPress.
	fwrite( STDERR, "Usage: normalize-tree.php <directory> <unix-epoch>\n" );
	exit( 2 );
}

$root  = (string) $arguments[1];
$epoch = filter_var(
	$arguments[2],
	FILTER_VALIDATE_INT,
	array(
		'options' => array(
			'min_range' => 315532800,
			'max_range' => 4354819199,
		),
	)
);

if ( false === $epoch || is_link( $root ) || ! is_dir( $root ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only STDERR diagnostic outside WordPress.
	fwrite( STDERR, "The release tree or SOURCE_DATE_EPOCH is invalid.\n" );
	exit( 1 );
}

$real_root = realpath( $root );
if ( false === $real_root ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only STDERR diagnostic outside WordPress.
	fwrite( STDERR, "The release tree cannot be resolved.\n" );
	exit( 1 );
}

// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Standalone CLI release script outside WordPress.
date_default_timezone_set( 'UTC' );
$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $real_root, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::CHILD_FIRST
);

foreach ( $iterator as $item ) {
	$entry_path = $item->getPathname();
	$relative   = substr( $entry_path, strlen( $real_root ) + 1 );
	if (
		$item->isLink()
		|| preg_match( '/[\\x00-\\x1F\\x7F]/', $relative )
		|| str_contains( $relative, '\\' )
		|| in_array( '.', explode( '/', $relative ), true )
		|| in_array( '..', explode( '/', $relative ), true )
	) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only STDERR diagnostic outside WordPress.
		fwrite( STDERR, "Unsafe release-tree entry: {$relative}\n" );
		exit( 1 );
	}
	if ( ! $item->isFile() && ! $item->isDir() ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only STDERR diagnostic outside WordPress.
		fwrite( STDERR, "Non-regular release-tree entry: {$relative}\n" );
		exit( 1 );
	}
	$entry_mode = $item->isDir() ? 0755 : 0644;
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Standalone CLI release script normalizes staged filesystem modes and timestamps.
	if ( ! chmod( $entry_path, $entry_mode ) || ! touch( $entry_path, $epoch ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only STDERR diagnostic outside WordPress.
		fwrite( STDERR, "Unable to normalize release-tree entry: {$relative}\n" );
		exit( 1 );
	}
}

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Standalone CLI release script normalizes staged filesystem modes and timestamps.
if ( ! chmod( $real_root, 0755 ) || ! touch( $real_root, $epoch ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only STDERR diagnostic outside WordPress.
	fwrite( STDERR, "Unable to normalize the release-tree root.\n" );
	exit( 1 );
}
