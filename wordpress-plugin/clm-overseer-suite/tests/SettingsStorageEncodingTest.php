<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Settings;
use PHPUnit\Framework\TestCase;

/**
 * WordPress treats a table that mixes latin1 or utf8mb4 text columns with
 * ascii_bin key columns as ASCII, and refuses any whole query containing other
 * characters. The settings writer therefore stores pure-ASCII JSON.
 */
final class SettingsStorageEncodingTest extends TestCase {
	protected function setUp(): void {
		Congregation_Profile::reset();
	}

	public function test_stored_settings_json_is_pure_ascii_and_reads_back_unchanged(): void {
		$value = array(
			'label' => 'Roving microphone — left',
			'name'  => 'Congrégation Ñandú',
			'note'  => 'Kingdom Hall 🙏 “quotes”',
			'path'  => 'a/b',
		);

		$stored = $this->stored_json( $value );

		self::assertMatchesRegularExpression( '/\A[\x20-\x7E]*\z/', $stored );
		self::assertStringContainsString( '\u2014', $stored );
		self::assertStringContainsString( '"a/b"', $stored, 'Slashes stay unescaped.' );
		self::assertSame( $value, json_decode( $stored, true, 16, JSON_THROW_ON_ERROR ) );
	}

	public function test_the_default_support_roles_reach_storage_as_ascii(): void {
		// The shipped labels contain an em dash, so every full save of the
		// settings page carries non-ASCII text even when nobody typed any.
		$roles = Congregation_Profile::defaults()['supportRoles'];
		$raw   = json_encode( $roles, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		self::assertDoesNotMatchRegularExpression( '/\A[\x00-\x7F]*\z/', $raw );

		$stored = $this->stored_json( $roles );

		self::assertMatchesRegularExpression( '/\A[\x00-\x7F]*\z/', $stored );
		self::assertSame( $roles, json_decode( $stored, true, 64, JSON_THROW_ON_ERROR ) );
	}

	public function test_rows_saved_before_the_escaping_decode_to_the_same_value(): void {
		$value = array( 'label' => 'Roving microphone — right' );
		$old   = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );

		self::assertSame(
			json_decode( $old, true, 16, JSON_THROW_ON_ERROR ),
			json_decode( $this->stored_json( $value ), true, 16, JSON_THROW_ON_ERROR )
		);
	}

	public function test_every_raw_settings_write_stores_through_the_ascii_encoder(): void {
		// A raw INSERT bypasses wpdb's per-column check, so the whole query
		// must be ASCII. Each one must take its value from stored_json().
		$root  = dirname( __DIR__ );
		$files = array_merge( glob( $root . '/includes/*.php' ) ?: array(), glob( $root . '/includes/*/*.php' ) ?: array(), glob( $root . '/src/*.php' ) ?: array() );
		$found = array();
		foreach ( $files as $file ) {
			$lines = file( $file );
			self::assertIsArray( $lines );
			foreach ( $lines as $index => $line ) {
				// Any raw write shape: INSERT/REPLACE naming setting_key, or an
				// UPDATE that assigns setting_value from a placeholder.
				if ( 1 !== preg_match( '/(INSERT|REPLACE)\s+INTO\s+%i\s*\(\s*setting_key|SET\s+setting_value\s*=\s*%s/i', $line ) ) {
					continue;
				}
				$label   = basename( $file ) . ':' . ( $index + 1 );
				$found[] = $label;
				$before  = implode( '', array_slice( $lines, max( 0, $index - 12 ), 12 ) );
				self::assertMatchesRegularExpression( '/\$encoded\s*=\s*(self|Settings)::stored_json\(/', $before, $label . ' writes setting_value without stored_json().' );
				self::assertStringNotContainsString( 'JSON_UNESCAPED_UNICODE', $before, $label );
			}
		}
		// Settings: archived months, rotation orders, general put; Privacy: digest recipient clearing;
		// Installer: the hall congregations migration; Hall_Rota_Link: the view-only link's key;
		// Hall_Duties: the highest congregation ID given out; Privacy_Notice: the notice people read in the apps;
		// Emergency_Info_Request: the congregation-wide emergency contact review request;
		// Maintenance: the Kingdom Hall Contact and Assistant, and the month of the last reminder.
		self::assertCount( 11, $found, 'Raw settings writers: ' . implode( ', ', $found ) );
	}

	private function stored_json( mixed $value ): string {
		return Settings::stored_json( $value );
	}
}
