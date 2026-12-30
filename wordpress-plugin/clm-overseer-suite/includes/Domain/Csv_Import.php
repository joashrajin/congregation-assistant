<?php
/**
 * Shared in-memory CSV preprocessing, streaming, and name-key normalization.
 *
 * Parses uploaded CSV text strictly in memory via php://temp, enforces byte and
 * row limits, strips UTF-8 BOMs, normalizes line endings, skips blank rows, and
 * tracks 1-based source line numbers across quoted multiline cells.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable Generic.Commenting,Squiz.Commenting -- Signatures name the parameters; the class docblock describes the behaviour.

/** Shared CSV parsing and key-normalization helper for domain importers. */
final class Csv_Import {
	public const DEFAULT_MAX_BYTES = 200000;
	public const DEFAULT_MAX_ROWS  = 500;

	/**
	 * Validate, normalize, and parse a CSV string into header cells and data rows.
	 *
	 * @return array{header:list<string>,rows:list<array{line:int,cells:list<string|null>}>}
	 */
	public static function read_table(
		string $csv,
		bool $require_utf8 = false,
		int $max_bytes = self::DEFAULT_MAX_BYTES,
		int $max_rows = self::DEFAULT_MAX_ROWS
	): array {
		if ( strlen( $csv ) > $max_bytes ) {
			throw new Domain_Error( 'The CSV is too large.', 400, 'import_too_large' );
		}
		if ( $require_utf8 ) {
			// A browser reading a non-UTF-8 file replaces each bad byte with U+FFFD,
			// so the replacement character is refused too instead of being saved in names.
			if ( 1 !== preg_match( '//u', $csv ) || str_contains( $csv, "\u{FFFD}" ) ) {
				throw new Domain_Error( 'The CSV must be valid UTF-8. In a spreadsheet, save it as "CSV UTF-8" and try again.', 400, 'import_invalid_utf8' );
			}
		}
		$without_bom = preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
		$csv         = is_string( $without_bom ) ? $without_bom : $csv;
		$csv         = str_replace( array( "\r\n", "\r" ), "\n", $csv );
		$records     = self::records( $csv, $max_rows );
		if ( array() === $records ) {
			throw new Domain_Error( 'The CSV is empty.', 400, 'import_empty' );
		}
		if ( count( $records ) - 1 > $max_rows ) {
			throw new Domain_Error( 'The CSV has too many rows.', 400, 'import_too_large' );
		}

		$header = array_map(
			static fn( mixed $cell ): string => strtolower( trim( (string) $cell ) ),
			$records[0]['cells']
		);

		return array(
			'header' => $header,
			'rows'   => array_slice( $records, 1 ),
		);
	}

	/**
	 * Collapse whitespace and lowercase a name for case-insensitive matching.
	 */
	public static function name_key( string $name, bool $unicode_whitespace = true ): string {
		$pattern = $unicode_whitespace ? '/\s+/u' : '/\s+/';
		return mb_strtolower( trim( preg_replace( $pattern, ' ', $name ) ?? $name ) );
	}

	/**
	 * Read CSV records in memory so quoted cells may contain line breaks. Blank lines are skipped.
	 *
	 * @return list<array{line:int,cells:list<string|null>}>
	 */
	private static function records( string $csv, int $max_rows ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream lets fgetcsv parse quoted line breaks safely.
		$handle = fopen( 'php://temp', 'r+b' );
		if ( false === $handle ) {
			throw new \RuntimeException( 'The CSV could not be read.' );
		}
		$records = array();
		try {
			fwrite( $handle, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory stream.
			rewind( $handle );
			$line = 1;
			while ( true ) {
				$start = ftell( $handle );
				$cells = fgetcsv( $handle, null, ',', '"', '' );
				if ( false === $cells ) {
					break;
				}
				$end = ftell( $handle );
				if ( array( null ) !== $cells && '' !== trim( implode( '', array_map( 'strval', $cells ) ) ) ) {
					$records[] = array(
						'line'  => $line,
						'cells' => $cells,
					);
				}
				if ( is_int( $start ) && is_int( $end ) && $end > $start ) {
					$line += substr_count( $csv, "\n", $start, $end - $start );
				}
				if ( count( $records ) > $max_rows + 1 ) {
					break;
				}
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
		}
		return $records;
	}
}
