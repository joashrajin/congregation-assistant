<?php
declare(strict_types=1);

use CLM\OverseerSuite\Domain\Csv_Import;
use CLM\OverseerSuite\Domain\Domain_Error;
use PHPUnit\Framework\TestCase;

final class CsvImportTest extends TestCase {
	public function test_read_table_strips_bom_normalizes_headers_and_handles_crlf_and_cr(): void {
		$csv   = "\xEF\xBB\xBF First_Name , LAST_NAME , Notes \r\n"
			. "Ada,Lovelace,\"Line one\r\nLine two\"\r"
			. "Grace,Hopper,Compiler\r\n";
		$table = Csv_Import::read_table( $csv, true );

		self::assertSame( array( 'first_name', 'last_name', 'notes' ), $table['header'] );
		self::assertCount( 2, $table['rows'] );
		self::assertSame( 2, $table['rows'][0]['line'] );
		self::assertSame( array( 'Ada', 'Lovelace', "Line one\nLine two" ), $table['rows'][0]['cells'] );
		self::assertSame( 4, $table['rows'][1]['line'] );
		self::assertSame( array( 'Grace', 'Hopper', 'Compiler' ), $table['rows'][1]['cells'] );
	}

	public function test_read_table_skips_blank_lines_and_preserves_one_based_line_numbers(): void {
		$csv   = "\n"
			. "col_a,col_b\n"
			. "\n"
			. "first,\"line 4\nline 5\"\n"
			. "   ,   \n"
			. "\n"
			. "second,value\n";
		$table = Csv_Import::read_table( $csv );

		self::assertSame( array( 'col_a', 'col_b' ), $table['header'] );
		self::assertCount( 2, $table['rows'] );
		self::assertSame( 4, $table['rows'][0]['line'] );
		self::assertSame( array( 'first', "line 4\nline 5" ), $table['rows'][0]['cells'] );
		self::assertSame( 8, $table['rows'][1]['line'] );
		self::assertSame( array( 'second', 'value' ), $table['rows'][1]['cells'] );
	}

	public function test_read_table_rejects_empty_or_whitespace_only_csv(): void {
		foreach ( array( '', "   \r\n\n  ", "\xEF\xBB\xBF\n" ) as $empty_csv ) {
			try {
				Csv_Import::read_table( $empty_csv );
				self::fail( 'Empty CSV must be rejected.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status() );
				self::assertSame( 'import_empty', $error->error_code() );
				self::assertSame( 'The CSV is empty.', $error->getMessage() );
			}
		}
	}

	public function test_read_table_enforces_optional_utf8_and_replacement_character_checks(): void {
		$invalid_bytes = "name,note\n\xFF\xFE,bad\n";
		$replacement   = "name,note\nRen\u{FFFD},bad\n";

		foreach ( array( $invalid_bytes, $replacement ) as $csv ) {
			try {
				Csv_Import::read_table( $csv, true );
				self::fail( 'Invalid UTF-8 or U+FFFD must be rejected when require_utf8 is true.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status() );
				self::assertSame( 'import_invalid_utf8', $error->error_code() );
				self::assertSame(
					'The CSV must be valid UTF-8. In a spreadsheet, save it as "CSV UTF-8" and try again.',
					$error->getMessage()
				);
			}

			$allowed = Csv_Import::read_table( $csv, false );
			self::assertSame( array( 'name', 'note' ), $allowed['header'] );
			self::assertCount( 1, $allowed['rows'] );
		}
	}

	public function test_read_table_enforces_byte_and_row_limits(): void {
		self::assertSame( 200000, Csv_Import::DEFAULT_MAX_BYTES );
		self::assertSame( 500, Csv_Import::DEFAULT_MAX_ROWS );

		$within_bytes = "a,b\n1,2";
		$parsed       = Csv_Import::read_table( $within_bytes, false, strlen( $within_bytes ), 1 );
		self::assertCount( 1, $parsed['rows'] );

		try {
			Csv_Import::read_table( $within_bytes, false, strlen( $within_bytes ) - 1, 1 );
			self::fail( 'CSV exceeding max_bytes must be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
			self::assertSame( 'import_too_large', $error->error_code() );
			self::assertSame( 'The CSV is too large.', $error->getMessage() );
		}

		$two_rows = "a,b\n1,2\n3,4\n";
		$ok       = Csv_Import::read_table( $two_rows, false, Csv_Import::DEFAULT_MAX_BYTES, 2 );
		self::assertCount( 2, $ok['rows'] );

		try {
			Csv_Import::read_table( $two_rows, false, Csv_Import::DEFAULT_MAX_BYTES, 1 );
			self::fail( 'CSV exceeding max_rows must be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
			self::assertSame( 'import_too_large', $error->error_code() );
			self::assertSame( 'The CSV has too many rows.', $error->getMessage() );
		}
	}

	public function test_name_key_supports_unicode_and_ascii_whitespace_modes(): void {
		self::assertSame( 'ada lovelace', Csv_Import::name_key( "  Ada \t  Lovelace \n " ) );
		self::assertSame( 'josé garcía', Csv_Import::name_key( "José\u{00A0}\u{00A0}García", true ) );
		self::assertSame( "josé\u{00A0}\u{00A0}garcía", Csv_Import::name_key( "José\u{00A0}\u{00A0}García", false ) );
		self::assertSame( 'john smith|riverton', Csv_Import::name_key( "  John   Smith|Riverton \t ", false ) );
	}
}
