<?php

declare(strict_types=1);

namespace {
	if ( ! function_exists( 'wp_enqueue_style' ) ) {
		function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string|bool|null $ver = false, string $media = 'all' ): void {
			$GLOBALS['clm_test_enqueued_styles'][] = compact( 'handle', 'src', 'deps', 'ver', 'media' );
		}
	}

	if ( ! function_exists( 'wp_enqueue_script' ) ) {
		function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string|bool|null $ver = false, array|bool $args = array() ): void {
			$GLOBALS['clm_test_enqueued_scripts'][] = compact( 'handle', 'src', 'deps', 'ver', 'args' );
		}
	}

	if ( ! function_exists( 'wp_add_inline_script' ) ) {
		function wp_add_inline_script( string $handle, string $data, string $position = 'after' ): bool {
			$GLOBALS['clm_test_inline_scripts'][] = compact( 'handle', 'data', 'position' );
			return true;
		}
	}

	if ( ! function_exists( 'determine_locale' ) ) {
		function determine_locale(): string {
			return 'en_US';
		}
	}

	if ( ! function_exists( 'esc_url_raw' ) ) {
		function esc_url_raw( string $url ): string {
			return $url;
		}
	}
}

namespace CLM\OverseerSuite\Tests {

	use CLM\OverseerSuite\Admin;
	use CLM\OverseerSuite\Capabilities;
	use CLM\OverseerSuite\Domain\Congregation_Profile;
	use PHPUnit\Framework\TestCase;

	final class AdminUiPreferencesBootstrapWpdb {
		public string $prefix     = 'wp_';
		public string $options    = 'wp_options';
		public string $last_error = '';

		/** @var list<array<string,mixed>> */
		public array $settings_rows = array();

		public bool $fail_settings_query = false;

		public function prepare( string $query, mixed ...$args ): string {
			unset( $args );
			return $query;
		}

		public function get_var( string $query ): mixed {
			if ( str_contains( $query, 'SELECT DATABASE()' ) ) {
				return 'clm_test';
			}
			return null;
		}

		/** @return list<array<string,mixed>>|null */
		public function get_results( string $query, mixed $output = null ): ?array {
			unset( $output );
			if ( str_contains( $query, 'setting_key, setting_value, is_encrypted' ) ) {
				if ( $this->fail_settings_query ) {
					$this->last_error = 'Simulated settings read failure.';
					return null;
				}
				return $this->settings_rows;
			}
			return array();
		}

		/** @return list<mixed> */
		public function get_col( string $query ): array {
			unset( $query );
			return array( 1 );
		}

		public function get_row( string $query, mixed $output = null ): mixed {
			unset( $query, $output );
			return null;
		}
	}

	final class AdminUiPreferencesBootstrapTest extends TestCase {
		private mixed $original_wpdb;
		private int $original_user_id;

		/** @var array<int,mixed> */
		private array $original_users;

		/** @var array<string,mixed> */
		private array $original_profile;

		protected function setUp(): void {
			parent::setUp();
			$this->original_wpdb    = $GLOBALS['wpdb'];
			$this->original_user_id = (int) ( $GLOBALS['clm_test_current_user_id'] ?? 0 );
			$this->original_users   = is_array( $GLOBALS['clm_test_users'] ?? null ) ? $GLOBALS['clm_test_users'] : array();
			$this->original_profile = is_array( $GLOBALS['clm_test_congregation_profile'] ?? null ) ? $GLOBALS['clm_test_congregation_profile'] : array();
			$GLOBALS['clm_test_inline_scripts']   = array();
			$GLOBALS['clm_test_enqueued_styles']  = array();
			$GLOBALS['clm_test_enqueued_scripts'] = array();
			$GLOBALS['clm_test_congregation_profile'] = array();
			Congregation_Profile::reset();
		}

		protected function tearDown(): void {
			$GLOBALS['wpdb']                          = $this->original_wpdb;
			$GLOBALS['clm_test_current_user_id']      = $this->original_user_id;
			$GLOBALS['clm_test_users']                = $this->original_users;
			$GLOBALS['clm_test_congregation_profile'] = $this->original_profile;
			$GLOBALS['clm_test_inline_scripts']       = array();
			Congregation_Profile::reset();
			parent::tearDown();
		}

		/** @return array<string,mixed> */
		private function decode_bootstrap_config(): array {
			$scripts = $GLOBALS['clm_test_inline_scripts'] ?? array();
			self::assertNotEmpty( $scripts, 'Expected Admin::enqueue_assets() to register an inline bootstrap script.' );
			$last = $scripts[ count( $scripts ) - 1 ];
			self::assertSame( 'clm-overseer-admin', $last['handle'] );
			self::assertStringStartsWith( 'window.CLM_OVERSEER = ', $last['data'] );
			$json = substr( $last['data'], strlen( 'window.CLM_OVERSEER = ' ) );
			$json = rtrim( $json, ';' );
			$decoded = json_decode( $json, true, 32, JSON_THROW_ON_ERROR );
			self::assertIsArray( $decoded );
			return $decoded;
		}

		public function test_enqueue_assets_embeds_validated_ui_preferences_for_console_users(): void {
			$user_id                               = 9941;
			$GLOBALS['clm_test_users'][ $user_id ] = new \WP_User( $user_id, array(), array( Capabilities::ACCESS_CONSOLE => true ) );
			$GLOBALS['clm_test_current_user_id']   = $user_id;
			$db                                    = new AdminUiPreferencesBootstrapWpdb();
			$db->settings_rows                     = array(
				array(
					'setting_key'   => 'classroomCount',
					'setting_value' => '2',
					'is_encrypted'  => 0,
				),
				array(
					'setting_key'   => 'supportDefaultMonth',
					'setting_value' => '"next"',
					'is_encrypted'  => 0,
				),
				array(
					'setting_key'   => 'showPreviousMonthInline',
					'setting_value' => 'false',
					'is_encrypted'  => 0,
				),
				array(
					'setting_key'   => 'scheduleArchivedMonths',
					'setting_value' => '["2026-06"]',
					'is_encrypted'  => 0,
				),
			);
			$GLOBALS['wpdb']                       = $db;

			Admin::enqueue_assets( 'toplevel_page_clm-overseer' );

			$config = $this->decode_bootstrap_config();
			self::assertArrayHasKey( 'uiPreferences', $config );
			self::assertIsArray( $config['uiPreferences'] );
			self::assertSame( 2, $config['uiPreferences']['classroomCount'] );
			self::assertSame( 'next', $config['uiPreferences']['supportDefaultMonth'] );
			self::assertFalse( $config['uiPreferences']['showPreviousMonthInline'] );
			self::assertSame( array( '2026-06' ), $config['uiPreferences']['scheduleArchivedMonths'] );
			self::assertSame( $config['siteDate'], $config['uiPreferences']['siteDate'] );
			self::assertMatchesRegularExpression( '/^\d{4}-\d{2}$/', (string) $config['uiPreferences']['latestDueReportMonth'] );
		}

		public function test_enqueue_assets_omits_ui_preferences_without_console_capability(): void {
			$user_id                               = 9942;
			$GLOBALS['clm_test_users'][ $user_id ] = new \WP_User( $user_id, array(), array() );
			$GLOBALS['clm_test_current_user_id']   = $user_id;
			$GLOBALS['wpdb']                       = new AdminUiPreferencesBootstrapWpdb();

			Admin::enqueue_assets( 'toplevel_page_clm-overseer' );

			$config = $this->decode_bootstrap_config();
			self::assertArrayNotHasKey( 'uiPreferences', $config );
		}

		public function test_enqueue_assets_omits_ui_preferences_when_archive_settings_are_corrupted(): void {
			$user_id                               = 9943;
			$GLOBALS['clm_test_users'][ $user_id ] = new \WP_User( $user_id, array(), array( Capabilities::ACCESS_CONSOLE => true ) );
			$GLOBALS['clm_test_current_user_id']   = $user_id;
			$db                                    = new AdminUiPreferencesBootstrapWpdb();
			$db->settings_rows                     = array(
				array(
					'setting_key'   => 'scheduleArchivedMonths',
					'setting_value' => '{corrupt-json',
					'is_encrypted'  => 0,
				),
			);
			$GLOBALS['wpdb']                       = $db;

			Admin::enqueue_assets( 'toplevel_page_clm-overseer' );

			$config = $this->decode_bootstrap_config();
			self::assertArrayNotHasKey( 'uiPreferences', $config );
		}

		public function test_enqueue_assets_omits_ui_preferences_when_settings_database_read_fails(): void {
			$user_id                               = 9944;
			$GLOBALS['clm_test_users'][ $user_id ] = new \WP_User( $user_id, array(), array( Capabilities::ACCESS_CONSOLE => true ) );
			$GLOBALS['clm_test_current_user_id']   = $user_id;
			$db                                    = new AdminUiPreferencesBootstrapWpdb();
			$db->fail_settings_query               = true;
			$GLOBALS['wpdb']                       = $db;

			Admin::enqueue_assets( 'toplevel_page_clm-overseer' );

			$config = $this->decode_bootstrap_config();
			self::assertArrayNotHasKey( 'uiPreferences', $config );
		}
	}
}
