#!/usr/bin/env php
<?php
/**
 * Normalize a staged release tree before reproducible ZIP creation.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || 3 !== $argc ) {
	fwrite( STDERR, "Usage: normalize-tree.php <directory> <unix-epoch>\n" );
	exit( 2 );
}

$root  = $argv[1];
$epoch = filter_var(
	$argv[2],
	FILTER_VALIDATE_INT,
	array(
		'options' => array(
			'min_range' => 315532800,
			'max_range' => 4354819199,
		),
	)
);

if ( false === $epoch || is_link( $root ) || ! is_dir( $root ) ) {
	fwrite( STDERR, "The release tree or SOURCE_DATE_EPOCH is invalid.\n" );
	exit( 1 );
}

$real_root = realpath( $root );
if ( false === $real_root ) {
	fwrite( STDERR, "The release tree cannot be resolved.\n" );
	exit( 1 );
}

date_default_timezone_set( 'UTC' );
$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $real_root, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::CHILD_FIRST
);

foreach ( $iterator as $item ) {
	$path     = $item->getPathname();
	$relative = substr( $path, strlen( $real_root ) + 1 );
	if (
		$item->isLink()
		|| preg_match( '/[\\x00-\\x1F\\x7F]/', $relative )
		|| str_contains( $relative, '\\' )
		|| in_array( '.', explode( '/', $relative ), true )
		|| in_array( '..', explode( '/', $relative ), true )
	) {
		fwrite( STDERR, "Unsafe release-tree entry: {$relative}\n" );
		exit( 1 );
	}
	if ( ! $item->isFile() && ! $item->isDir() ) {
		fwrite( STDERR, "Non-regular release-tree entry: {$relative}\n" );
		exit( 1 );
	}
	$mode = $item->isDir() ? 0755 : 0644;
	if ( ! chmod( $path, $mode ) || ! touch( $path, $epoch ) ) {
		fwrite( STDERR, "Unable to normalize release-tree entry: {$relative}\n" );
		exit( 1 );
	}
}

if ( ! chmod( $real_root, 0755 ) || ! touch( $real_root, $epoch ) ) {
	fwrite( STDERR, "Unable to normalize the release-tree root.\n" );
	exit( 1 );
}
