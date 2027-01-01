#!/usr/bin/env php
<?php
/**
 * Inspect a production plugin ZIP without extracting it.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

/**
 * Fail archive inspection with a stable diagnostic.
 *
 * @param string $message Failure diagnostic message.
 * @return never
 */
function clm_archive_fail( string $message ): never {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only STDERR diagnostic outside WordPress.
	fwrite( STDERR, "Archive inspection failed: {$message}\n" );
	exit( 1 );
}

/**
 * Whether entry content contains a standard private-key serialization header.
 *
 * @param string $content Raw archive entry contents.
 * @return bool
 */
function clm_archive_contains_private_key( string $content ): bool {
	return 1 === preg_match(
		'/(?:-----BEGIN (?:[A-Z0-9][A-Z0-9 -]* )?PRIVATE KEY-----|-----BEGIN PGP PRIVATE KEY BLOCK-----|---- BEGIN SSH2 ENCRYPTED PRIVATE KEY ----|PuTTY-User-Key-File-[23]:)/',
		$content
	);
}

// Not $argv: PHPStan on GitHub calls it undefined with PHP 8.5.
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Command line arguments of a build script outside WordPress.
$clm_arguments = array_slice( (array) ( $_SERVER['argv'] ?? array() ), 1 );
$clm_wporg     = false;
if ( array( '--wporg' ) === array_slice( $clm_arguments, 0, 1 ) ) {
	$clm_wporg     = true;
	$clm_arguments = array_slice( $clm_arguments, 1 );
}
if ( 'cli' !== PHP_SAPI || 1 !== count( $clm_arguments ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only STDERR usage message outside WordPress.
	fwrite( STDERR, "Usage: inspect-zip.php [--wporg] <plugin.zip>\n" );
	exit( 2 );
}

$archive_path = $clm_arguments[0];
if ( is_link( $archive_path ) || ! is_file( $archive_path ) ) {
	clm_archive_fail( 'the archive path must be a regular file, not a symlink.' );
}
if ( ! class_exists( ZipArchive::class ) ) {
	clm_archive_fail( 'the PHP ZIP extension is required.' );
}

$archive = new ZipArchive();
$opened  = $archive->open( $archive_path, ZipArchive::CHECKCONS );
if ( true !== $opened ) {
	clm_archive_fail( 'ZIP consistency validation failed.' );
}

$prefix          = 'clm-overseer-suite/';
$required        = array(
	$prefix . 'changelog.txt',
	$prefix . 'clm-overseer-suite.php',
	$prefix . 'assets/participant-app-icon-180.png',
	$prefix . 'assets/participant-app-icon-192.png',
	$prefix . 'assets/participant-app-icon-512.png',
	$prefix . 'assets/participant-app-icon.svg',
	$prefix . 'assets/participant-service-worker.js',
	$prefix . 'assets/participant-web-app.css',
	$prefix . 'assets/participant-web-app.mjs',
	$prefix . 'assets/participant-web-core-v1.mjs',
	$prefix . 'includes/Participant_Web_App.php',
	$prefix . 'index.php',
	$prefix . 'readme.txt',
	$prefix . 'templates/participant-web-app.php',
	$prefix . 'templates/participant-web-manifest.php',
	$prefix . 'templates/participant-web-static-resource.php',
	$prefix . 'vendor/autoload.php',
	$prefix . 'vendor/endroid/qr-code/src/QrCode.php',
	$prefix . 'vendor/endroid/qr-code/src/Writer/SvgWriter.php',
	$prefix . 'vendor/bacon/bacon-qr-code/src/Encoder/Encoder.php',
	$prefix . 'vendor/dasprid/enum/src/AbstractEnum.php',
);
$forbidden_roots = array(
	'bin',
	'tests',
	'composer.json',
	'composer.lock',
	'phpcs.xml.dist',
	'phpstan-stubs',
	'phpstan.neon.dist',
	'phpunit.xml.dist',
);
$seen            = array();
$casefolded      = array();
$total_size      = 0;

$entry_count = $archive->count();
if ( $entry_count < 1 || $entry_count > 5000 ) {
	clm_archive_fail( 'the archive entry count is outside the approved range.' );
}

for ( $index = 0; $index < $entry_count; ++$index ) {
	$stat = $archive->statIndex( $index, ZipArchive::FL_UNCHANGED );
	if (
		false === $stat
		|| ! isset( $stat['name'], $stat['size'], $stat['crc'] )
		|| ! is_string( $stat['name'] )
		|| ! is_int( $stat['size'] )
		|| ! is_int( $stat['crc'] )
	) {
		clm_archive_fail( "entry {$index} has no reliable metadata." );
	}

	$name = $stat['name'];
	if (
		'' === $name
		|| strlen( $name ) > 512
		|| 1 !== preg_match( '//u', $name )
		|| 1 === preg_match( '/[\\x00-\\x1F\\x7F]/', $name )
		|| str_contains( $name, '\\' )
		|| str_contains( $name, '//' )
		|| ! str_starts_with( $name, $prefix )
	) {
		clm_archive_fail( "entry {$index} has an unsafe path." );
	}

	$trimmed  = rtrim( $name, '/' );
	$segments = explode( '/', $trimmed );
	if ( in_array( '.', $segments, true ) || in_array( '..', $segments, true ) || in_array( '', $segments, true ) ) {
		clm_archive_fail( "entry {$index} contains path traversal or an empty component." );
	}
	if ( isset( $seen[ $name ] ) ) {
		clm_archive_fail( "duplicate entry: {$name}" );
	}
	$folded = strtolower( $name );
	if ( isset( $casefolded[ $folded ] ) ) {
		clm_archive_fail( "case-colliding entry: {$name}" );
	}
	$seen[ $name ]         = true;
	$casefolded[ $folded ] = true;

	$opsys        = 0;
	$attributes   = 0;
	$entry_mode   = 0;
	$entry_type   = 0;
	$is_directory = str_ends_with( $name, '/' );
	if ( ! $archive->getExternalAttributesIndex( $index, $opsys, $attributes, ZipArchive::FL_UNCHANGED ) ) {
		clm_archive_fail( "entry {$index} has no reliable filesystem metadata." );
	}
	$entry_mode = ( $attributes >> 16 ) & 0xFFFF;
	$entry_type = $entry_mode & 0170000;
	if ( 0120000 === $entry_type ) {
		clm_archive_fail( "symlink entry: {$name}" );
	}
	if ( 0 !== $entry_type && 0100000 !== $entry_type && 0040000 !== $entry_type ) {
		clm_archive_fail( "special filesystem entry: {$name}" );
	}
	if (
		( $is_directory && 0100000 === $entry_type )
		|| ( ! $is_directory && 0040000 === $entry_type )
	) {
		clm_archive_fail( "entry path and filesystem type disagree: {$name}" );
	}

	$size = (int) $stat['size'];
	if ( $size < 0 || $size > 32 * 1024 * 1024 ) {
		clm_archive_fail( "entry exceeds the size limit: {$name}" );
	}
	$total_size += $size;
	if ( $total_size > 64 * 1024 * 1024 ) {
		clm_archive_fail( 'the uncompressed archive exceeds 64 MiB.' );
	}
	$entry_prefix = '';
	if ( $is_directory ) {
		if ( 0 !== $size || 0 !== $stat['crc'] ) {
			clm_archive_fail( "directory entry contains a payload: {$name}" );
		}
	} else {
		$entry_content = $archive->getFromIndex( $index, max( 1, $size ), ZipArchive::FL_UNCHANGED );
		if ( false === $entry_content || strlen( $entry_content ) !== $size ) {
			clm_archive_fail( "entry cannot be inspected: {$name}" );
		}
		$expected_crc = sprintf( '%u', (int) $stat['crc'] );
		$actual_crc   = sprintf( '%u', crc32( $entry_content ) );
		if ( $expected_crc !== $actual_crc ) {
			clm_archive_fail( "entry failed CRC validation: {$name}" );
		}
		$entry_prefix = substr( $entry_content, 0, 2 );
		if ( clm_archive_contains_private_key( $entry_content ) ) {
			clm_archive_fail( "forbidden release artifact present: {$name}" );
		}
		unset( $entry_content );
	}

	$relative = substr( $name, strlen( $prefix ) );
	$root     = explode( '/', rtrim( $relative, '/' ), 2 )[0] ?? '';
	if ( in_array( $root, $forbidden_roots, true ) ) {
		clm_archive_fail( "development-only path present: {$name}" );
	}
	$basename = basename( $relative );
	if (
		1 === preg_match( '#(^|/)(?:\\.git|\\.github|node_modules|vendor/bin)(?:/|$)#i', $relative )
		|| 1 === preg_match( '/^\\.env(?:\\.[^\\/]*)*$/i', $basename )
		|| 1 === preg_match( '/^(?:auth\\.json|credentials\\.json|secrets\\.json|service[-_]account\\.json|wp-config\\.php|\\.git-credentials|\\.npmrc|\\.netrc|\\.htpasswd|htpasswd|\\.pgpass|\\.my\\.cnf)(?:\\.[^\\/]*)*$/i', $basename )
		|| 1 === preg_match( '/^id_(?:rsa|dsa|ecdsa|ed25519)(?:[._-][^\\/]*)*$/i', $basename )
		|| 1 === preg_match( '/\\.(?:pem|key|p12|pfx|pkcs12|p8|pk8|jks|keystore|kdbx|ppk|db|sqlite|sqlite3)(?:-(?:wal|shm))?(?:\\.[^\\/]*)?$/i', $basename )
		|| 1 === preg_match( '#(?:^|/)(?:\\.aws/credentials|\\.docker/config\\.json)(?:\\.[^/]*)*$#i', $relative )
	) {
		clm_archive_fail( "forbidden release artifact present: {$name}" );
	}
	if (
		1 === preg_match( '#^vendor/(?:[^/]+/)*bin(?:/|$)#i', $relative )
		|| 1 === preg_match( '#^vendor/(?:[^/]+/)*(?:phpunit\\.xml(?:\\.dist)?)$#i', $relative )
		|| 1 === preg_match( '#^vendor/(?:[^/]+/)*rector-migrate\\.php$#i', $relative )
		|| 1 === preg_match( '#^vendor/.+\\.phar(?:\\.php)?$#i', $relative )
	) {
		clm_archive_fail( "dependency tooling or test configuration present: {$name}" );
	}
	if ( str_starts_with( strtolower( $relative ), 'vendor/' ) && ! $is_directory ) {
		if ( 0 !== ( $entry_mode & 0111 ) || str_starts_with( $entry_prefix, '#!' ) ) {
			clm_archive_fail( "dependency executable present: {$name}" );
		}
	}
}

foreach ( $required as $required_entry ) {
	if ( ! isset( $seen[ $required_entry ] ) ) {
		clm_archive_fail( "required entry is missing: {$required_entry}" );
	}
}

$plugin_header = $archive->getFromName( $prefix . 'clm-overseer-suite.php', 16384, ZipArchive::FL_UNCHANGED );
if (
	false === $plugin_header
	|| ! str_contains( $plugin_header, 'Plugin Name: Congregation Assistant' )
) {
	clm_archive_fail( 'the main plugin header is missing required identity metadata.' );
}
// The ZIP installed by hand keeps its Update URI, so WordPress never matches it
// to a WordPress.org plugin that happens to use the same folder name. The
// WordPress.org build must not have one: hosted plugins may not declare their
// own update source.
$clm_update_uri_lines = preg_match_all( '/^ \* Update URI:.*$/m', $plugin_header, $clm_update_uri_matches );
if ( $clm_wporg ) {
	if ( 1 === preg_match( '/Update URI/i', $plugin_header ) ) {
		clm_archive_fail( 'the main plugin header declares an Update URI, which WordPress.org does not allow.' );
	}
} elseif (
	1 !== $clm_update_uri_lines
	|| 1 !== preg_match_all( '/Update URI/i', $plugin_header )
	|| ' * Update URI: https://github.com/joashrajin/congregation-assistant/tree/main/wordpress-plugin/clm-overseer-suite' !== rtrim( $clm_update_uri_matches[0][0], "\r" )
) {
	clm_archive_fail( 'the main plugin header is missing its Update URI, which keeps WordPress.org from offering updates by folder name.' );
}

$archive->close();
printf( "Archive inspection passed: %d entries, %d uncompressed bytes.\n", count( $seen ), (int) $total_size );
