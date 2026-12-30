<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Domain\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsSupportContactsWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var list<array<string,mixed>> */
	public array $rows = array();
	/** @var list<int> */
	public array $scoped_groups = array( 1 );
	/** @var list<int> */
	public array $active_groups = array( 1 );
	public bool $fail_contact_read = false;
	public int $contact_reads      = 0;
	public string $contact_query   = '';
	/** @var list<mixed> */
	public array $contact_args = array();
	/** @var list<array<string,mixed>> */
	public array $audit_rows = array();

	public function prepare( string $query, mixed ...$args ): string {
		if ( str_contains( $query, 'SELECT setting_key,setting_value,is_encrypted' ) ) {
			$this->contact_query = $query;
			$this->contact_args  = $args;
		}
		return $query;
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		if ( str_contains( $query, 'FROM %i og' ) ) {
			return $this->scoped_groups;
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1' ) ) {
			return $this->active_groups;
		}
		return array();
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): ?array {
		unset( $output );
		if ( ! str_contains( $query, 'SELECT setting_key,setting_value,is_encrypted' ) ) {
			return array();
		}
		++$this->contact_reads;
		if ( $this->fail_contact_read ) {
			$this->last_error = 'forced support-contact read failure';
			return null;
		}
		return $this->rows;
	}

	/**
	 * @param array<string,mixed> $data Audit row.
	 * @param list<string>        $format Audit formats.
	 */
	public function insert( string $table, array $data, array $format = array() ): int|false {
		unset( $table, $format );
		$this->audit_rows[] = $data;
		$this->insert_id     = count( $this->audit_rows );
		return 1;
	}
}

final class SettingsSupportContactsTest extends TestCase {
	private const USER_ID = 7719;
	private SettingsSupportContactsWpdb $db;
	/** @var array<string,mixed> */
	private array $original_globals = array();
	/** @var array<int,list<int>> */
	private array $original_group_cache = array();

	protected function setUp(): void {
		foreach (
			array(
				'wpdb',
				'clm_test_current_user_id',
				'clm_test_users',
				'clm_test_ssl',
				'clm_test_session_token',
				'clm_test_auth_cookie_user_id',
				'clm_test_invalid_session_tokens',
				'clm_test_user_meta',
				'clm_test_options',
				'current_user',
			) as $key
		) {
			$this->original_globals[ $key ] = $GLOBALS[ $key ] ?? null;
		}

		$cache                       = new ReflectionProperty( Access::class, 'group_cache' );
		$this->original_group_cache = $cache->getValue();
		$cache->setValue( null, array() );

		$this->db                                   = new SettingsSupportContactsWpdb();
		$GLOBALS['wpdb']                            = $this->db;
		$GLOBALS['clm_test_current_user_id']        = self::USER_ID;
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User(
			self::USER_ID,
			array(),
			array(
				Capabilities::ACCESS_CONSOLE        => true,
				Capabilities::MANAGE_SUPPORT_ROSTER => true,
			)
		);
		$GLOBALS['current_user']                    = $GLOBALS['clm_test_users'][ self::USER_ID ];
		$GLOBALS['clm_test_ssl']                    = true;
		$GLOBALS['clm_test_session_token']          = 'support-contact-session';
		$GLOBALS['clm_test_auth_cookie_user_id']    = self::USER_ID;
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_user_meta']              = array();
		unset( $GLOBALS['clm_test_options'][ \CLM\OverseerSuite\Installer::BOOTSTRAP_ACCESS_OPTION ] );
	}

	protected function tearDown(): void {
		foreach ( $this->original_globals as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, $this->original_group_cache );
	}

	public function test_returns_only_valid_encrypted_contacts_without_security_settings_capability(): void {
		$this->db->rows = array(
			$this->encrypted_row( 'supportSecurityContact', 'Security Overseer' ),
			$this->encrypted_row( 'supportSecurityPhone', '+27 82 111 1111' ),
			$this->encrypted_row( 'supportSoundContact', 'Sound Overseer' ),
			$this->encrypted_row( 'supportSoundPhone', '+27 82 222 2222' ),
		);

		self::assertSame(
			array(
				'supportSecurityContact' => 'Security Overseer',
				'supportSecurityPhone'   => '+27 82 111 1111',
				'supportSoundContact'    => 'Sound Overseer',
				'supportSoundPhone'      => '+27 82 222 2222',
			),
			Settings::support_contacts_for_roster()
		);
		self::assertFalse( current_user_can( Capabilities::MANAGE_SECURITY ) );
		self::assertSame( 1, $this->db->contact_reads );
		self::assertSame(
			array(
				'wp_clm_settings',
				'supportSecurityContact',
				'supportSecurityPhone',
				'supportSoundContact',
				'supportSoundPhone',
			),
			$this->db->contact_args
		);
		self::assertSame( 4, substr_count( $this->db->contact_query, '%s' ) );
		self::assertStringContainsString( 'LIMIT 5', $this->db->contact_query );
	}

	public function test_missing_rows_are_returned_as_empty_optional_values(): void {
		$this->db->rows = array(
			$this->encrypted_row( 'supportSecurityContact', 'Security Overseer' ),
			$this->encrypted_row( 'supportSoundPhone', '+27 82 222 2222' ),
		);

		self::assertSame(
			array(
				'supportSecurityContact' => 'Security Overseer',
				'supportSecurityPhone'   => '',
				'supportSoundContact'    => '',
				'supportSoundPhone'      => '+27 82 222 2222',
			),
			Settings::support_contacts_for_roster()
		);
	}

	public function test_support_roster_capability_is_required_before_contact_storage_is_read(): void {
		unset( $GLOBALS['clm_test_users'][ self::USER_ID ]->caps[ Capabilities::MANAGE_SUPPORT_ROSTER ] );
		unset( $GLOBALS['clm_test_users'][ self::USER_ID ]->allcaps[ Capabilities::MANAGE_SUPPORT_ROSTER ] );

		try {
			Settings::support_contacts_for_roster();
			self::fail( 'Expected support-contact access without roster authority to fail.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'forbidden', $error->error_code() );
		}
		self::assertSame( 0, $this->db->contact_reads );
	}

	public function test_valid_browser_session_is_required_before_contact_storage_is_read(): void {
		$GLOBALS['clm_test_session_token'] = '';

		$this->expectException( Sensitive_Domain_Error::class );
		try {
			Settings::support_contacts_for_roster();
		} finally {
			self::assertSame( 0, $this->db->contact_reads );
		}
	}

	public function test_database_read_errors_fail_closed(): void {
		$this->db->fail_contact_read = true;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Support contacts could not be read safely.' );
		Settings::support_contacts_for_roster();
	}

	public function test_duplicate_unknown_and_over_limit_rows_fail_closed(): void {
		$valid = $this->encrypted_row( 'supportSecurityContact', 'Security Overseer' );
		$cases = array(
			'duplicate' => array( $valid, $valid ),
			'unknown'   => array( $this->encrypted_row( 'unexpectedContact', 'Unknown' ) ),
			'over-limit' => array(
				$valid,
				$this->encrypted_row( 'supportSecurityPhone', '1' ),
				$this->encrypted_row( 'supportSoundContact', 'Sound Overseer' ),
				$this->encrypted_row( 'supportSoundPhone', '2' ),
				$valid,
			),
		);

		foreach ( $cases as $label => $rows ) {
			$this->db->rows       = $rows;
			$this->db->last_error = '';
			try {
				Settings::support_contacts_for_roster();
				self::fail( 'Expected the ' . $label . ' support-contact rows to fail.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Support contacts could not be read safely.', $error->getMessage() );
			}
		}
	}

	public function test_plaintext_tampered_wrong_aad_non_string_and_oversized_values_fail_closed(): void {
		$plaintext = $this->encrypted_row( 'supportSecurityContact', 'Security Overseer' );
		$plaintext['is_encrypted']  = 0;
		$plaintext['setting_value'] = '"Security Overseer"';
		$cases = array(
			'plaintext'       => $plaintext,
			'tampered'        => array(
				'setting_key'   => 'supportSecurityContact',
				'setting_value' => '{not-an-envelope',
				'is_encrypted'  => 1,
			),
			'wrong-aad'       => array(
				'setting_key'   => 'supportSecurityContact',
				'setting_value' => Crypto::encrypt( '"Security Overseer"', 'setting.private', 'supportSoundContact', null ),
				'is_encrypted'  => 1,
			),
			'non-string-json' => $this->encrypted_row( 'supportSecurityContact', array( 'Security Overseer' ) ),
			'oversized'       => $this->encrypted_row( 'supportSecurityContact', str_repeat( 'x', 121 ) ),
			'non-string-row'  => array(
				'setting_key'   => 'supportSecurityContact',
				'setting_value' => 123,
				'is_encrypted'  => 1,
			),
		);

		foreach ( $cases as $label => $row ) {
			$this->db->rows       = array( $row );
			$this->db->last_error = '';
			try {
				Settings::support_contacts_for_roster();
				self::fail( 'Expected the ' . $label . ' support-contact value to fail.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Support contacts could not be read safely.', $error->getMessage() );
			}
		}
		self::assertGreaterThanOrEqual( count( $cases ), count( $this->db->audit_rows ) );
	}

	/** @return array{setting_key:string,setting_value:string,is_encrypted:int} */
	private function encrypted_row( string $key, mixed $value ): array {
		$encoded = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		return array(
			'setting_key'   => $key,
			'setting_value' => Crypto::encrypt( $encoded, 'setting.private', $key, null ),
			'is_encrypted'  => 1,
		);
	}
}
