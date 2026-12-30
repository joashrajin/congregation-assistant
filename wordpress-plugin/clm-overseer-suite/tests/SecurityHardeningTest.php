<?php

declare(strict_types=1);

use CLM\OverseerSuite\Jobs;
use CLM\OverseerSuite\Security_Hardening;
use PHPUnit\Framework\TestCase;

final class SecurityHardeningTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['clm_test_filters'] = array();
		$GLOBALS['clm_test_scheduled'] = array();
		$GLOBALS['clm_test_schedule_failures'] = array();
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_home_url'] = 'https://example.test';
		$GLOBALS['clm_test_site_url'] = 'https://example.test';
		$GLOBALS['clm_test_environment_type'] = 'production';
		$GLOBALS['clm_test_now'] = '2030-01-01 12:00:00';
		unset(
			$GLOBALS['clm_test_options'][Jobs::HOURLY_HEALTH_OPTION],
			$GLOBALS['clm_test_options'][Jobs::DAILY_HEALTH_OPTION],
			$GLOBALS['clm_test_options'][Jobs::MONITOR_START_OPTION]
		);
		$GLOBALS['clm_test_option_write_failure'] = false;
		unset($_GET['for']);
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_home_url'] = 'https://example.test';
		$GLOBALS['clm_test_site_url'] = 'https://example.test';
		$GLOBALS['clm_test_environment_type'] = 'production';
		unset($_GET['for']);
	}

	public function test_insecure_local_development_requires_explicit_opt_in_and_matching_loopback_hosts(): void {
		$GLOBALS['clm_test_environment_type'] = 'local';
		$GLOBALS['clm_test_home_url'] = 'http://localhost';
		$GLOBALS['clm_test_site_url'] = 'http://localhost/wp';
		self::assertFalse(Security_Hardening::insecure_local_development_allowed());

		add_filter('clm_overseer_allow_insecure_local_development', static fn (): bool => true);
		self::assertTrue(Security_Hardening::insecure_local_development_allowed());

		$GLOBALS['clm_test_environment_type'] = 'production';
		self::assertFalse(Security_Hardening::insecure_local_development_allowed());

		$GLOBALS['clm_test_environment_type'] = 'local';
		$GLOBALS['clm_test_home_url'] = 'http://localhost.attacker.example';
		self::assertFalse(Security_Hardening::insecure_local_development_allowed());

		$GLOBALS['clm_test_home_url'] = 'http://localhost';
		$GLOBALS['clm_test_site_url'] = 'http://127.0.0.1';
		self::assertFalse(Security_Hardening::insecure_local_development_allowed());

		$GLOBALS['clm_test_home_url'] = 'http://127.0.0.1:8080';
		$GLOBALS['clm_test_site_url'] = 'http://127.0.0.1/wp';
		self::assertTrue(Security_Hardening::insecure_local_development_allowed());

		$GLOBALS['clm_test_home_url'] = 'http://[::1]:8080';
		$GLOBALS['clm_test_site_url'] = 'http://[::1]/wp';
		self::assertTrue(Security_Hardening::insecure_local_development_allowed());

		$GLOBALS['clm_test_site_url'] = 'http://127.0.0.2';
		self::assertFalse(Security_Hardening::insecure_local_development_allowed());
	}

	public function test_every_insecure_transport_exception_uses_the_shared_predicate(): void {
		$includes = dirname(__DIR__) . '/includes/';
		foreach (array('Admin.php', 'Rest/Controller.php', 'Exports.php', 'Sensitive_Access.php') as $relative) {
			$source = file_get_contents($includes . $relative);
			self::assertIsString($source);
			self::assertStringContainsString('Security_Hardening::insecure_local_development_allowed()', $source);
			self::assertStringNotContainsString("apply_filters( 'clm_overseer_allow_insecure_local_development'", $source);
		}
	}

	public function test_wordpress_com_hosting_disclosure_uses_only_known_provider_hosts(): void {
		$GLOBALS['clm_test_home_url'] = 'https://congregation.wordpress.com';
		self::assertTrue(Security_Hardening::wordpress_com_hosted());

		$GLOBALS['clm_test_home_url'] = 'https://congregation.wpcomstaging.com';
		self::assertTrue(Security_Hardening::wordpress_com_hosted());

		$GLOBALS['clm_test_home_url'] = 'https://wordpress.com.attacker.example';
		self::assertFalse(Security_Hardening::wordpress_com_hosted());

		$GLOBALS['clm_test_home_url'] = 'https://studio.example.test';
		self::assertFalse(Security_Hardening::wordpress_com_hosted());
	}

	public function test_xmlrpc_methods_pingbacks_and_header_are_disabled_by_default(): void {
		self::assertFalse(Security_Hardening::xmlrpc_enabled(true));
		self::assertSame(array(), Security_Hardening::xmlrpc_methods(array('pingback.ping' => 'callback')));
		self::assertFalse(Security_Hardening::pings_open(true));
		self::assertSame(
			array('Content-Type' => 'text/html'),
			Security_Hardening::wp_headers(
				array(
					'Content-Type' => 'text/html',
					'X-Pingback' => 'https://example.test/xmlrpc.php',
				)
			)
		);
	}

	public function test_explicit_xmlrpc_opt_in_preserves_the_existing_surface(): void {
		add_filter('clm_overseer_allow_xmlrpc', static fn (): bool => true);
		$methods = array('demo.method' => 'callback');
		$headers = array('X-Pingback' => 'https://example.test/xmlrpc.php');

		self::assertTrue(Security_Hardening::xmlrpc_enabled(true));
		self::assertSame($methods, Security_Hardening::xmlrpc_methods($methods));
		self::assertTrue(Security_Hardening::pings_open(true));
		self::assertSame($headers, Security_Hardening::wp_headers($headers));
	}

	public function test_jetpack_transport_route_keeps_only_jetpack_methods(): void {
		$_GET['for'] = 'jetpack';
		$methods = array(
			'jetpack.jsonAPI' => 'jetpack-json-api-callback',
			'jetpack.testConnection' => 'jetpack-test-callback',
			'wp.getUsersBlogs' => 'core-callback',
			'pingback.ping' => 'pingback-callback',
		);

		self::assertTrue(Security_Hardening::xmlrpc_enabled(true));
		self::assertFalse(Security_Hardening::xmlrpc_enabled(false));
		self::assertSame(
			array(
				'jetpack.jsonAPI' => 'jetpack-json-api-callback',
				'jetpack.testConnection' => 'jetpack-test-callback',
			),
			Security_Hardening::xmlrpc_methods($methods)
		);
		self::assertFalse(Security_Hardening::pings_open(true));
		self::assertSame(array(), Security_Hardening::xmlrpc_methods(array('wp.getUsersBlogs' => 'core-callback')));
	}

	public function test_xmlrpc_allowlist_runs_after_late_method_registration(): void {
		Security_Hardening::register();
		add_filter(
			'xmlrpc_methods',
			static fn (array $methods): array => array_merge(
				$methods,
				array(
					'jetpack.jsonAPI' => 'jetpack-json-api-callback',
					'wp.getUsersBlogs' => 'late-core-callback',
					'pingback.ping' => 'late-pingback-callback',
				)
			),
			20
		);

		self::assertSame(array(), apply_filters('xmlrpc_methods', array()));

		$_GET['for'] = 'jetpack';
		self::assertSame(
			array('jetpack.jsonAPI' => 'jetpack-json-api-callback'),
			apply_filters('xmlrpc_methods', array())
		);
	}

	public function test_site_health_exposes_missing_and_restored_cron_events(): void {
		self::assertSame('critical', Security_Hardening::test_cron()['status']);
		self::assertTrue(Jobs::ensure_scheduled());
		self::assertSame('good', Security_Hardening::test_cron()['status']);
	}

	public function test_site_health_detects_failed_and_stale_job_execution(): void {
		self::assertTrue(Jobs::ensure_scheduled());
		$now = current_datetime()->getTimestamp();
		$GLOBALS['clm_test_options'][Jobs::HOURLY_HEALTH_OPTION] = array(
			'last_attempt_at' => $now,
			'last_success_at' => 0,
			'last_failure_at' => $now,
			'last_failure_code' => 'hourly_mobile_cleanup_failed',
			'last_outcome' => 'failure',
		);

		$failed = Security_Hardening::test_cron();
		self::assertSame('critical', $failed['status']);
		self::assertStringContainsString('failed', strtolower($failed['label']));

		$GLOBALS['clm_test_options'][Jobs::HOURLY_HEALTH_OPTION] = array(
			'last_attempt_at' => $now - Jobs::HOURLY_STALE_AFTER - 1,
			'last_success_at' => $now - Jobs::HOURLY_STALE_AFTER - 1,
			'last_failure_at' => 0,
			'last_failure_code' => '',
			'last_outcome' => 'success',
		);
		$stale = Security_Hardening::test_cron();
		self::assertSame('critical', $stale['status']);
		self::assertStringContainsString('stale', strtolower($stale['label']));
	}

	public function test_database_encoding_health_requires_utf8mb4_connection_and_tables(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$wpdb = new SecurityEncodingWpdb('utf8mb4', 'utf8mb4_unicode_ci', 0);
			$wpdb->last_error = 'stale error from an unrelated query';
			$GLOBALS['wpdb'] = $wpdb;
			self::assertSame('good', Security_Hardening::test_database_encoding()['status']);
			self::assertSame('', $wpdb->last_error);

			$GLOBALS['wpdb'] = new SecurityEncodingWpdb('latin1', 'latin1_swedish_ci', 15);
			$unsafe = Security_Hardening::test_database_encoding();
			self::assertSame('critical', $unsafe['status']);
			self::assertStringContainsString('do not run a blind', strtolower($unsafe['description']));

			$GLOBALS['wpdb'] = new SecurityEncodingWpdb('utf8mb4', 'utf8mb4_unicode_ci', 2);
			self::assertSame('critical', Security_Hardening::test_database_encoding()['status']);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_database_encoding_health_reports_unavailable_metadata_without_conversion(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$GLOBALS['wpdb'] = new SecurityEncodingWpdb('', '', null);
			$result = Security_Hardening::test_database_encoding();
			self::assertSame('recommended', $result['status']);
			self::assertStringNotContainsString('ALTER TABLE', $result['description']);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_disabled_optional_reminders_do_not_interrupt_core_admin_pages(): void {
		$GLOBALS['clm_test_current_user_id'] = 71;
		$GLOBALS['clm_test_users'][71] = new WP_User(
			71,
			array('administrator'),
			array('clm_manage_access' => true)
		);
		self::assertTrue(Jobs::ensure_scheduled());

		ob_start();
		try {
			Security_Hardening::admin_notices();
			$output = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		self::assertStringNotContainsString('public-talk reminders', $output);
	}
}

final class SecurityEncodingWpdb {
	public string $prefix = 'wp_';
	public string $base_prefix = 'wp_';
	public string $last_error = '';

	public function __construct(
		private readonly string $charset,
		private readonly string $collation,
		private readonly int|null $nonUtf8Tables
	) {}

	public function get_var(string $query): mixed {
		if (str_contains($query, '@@character_set_connection')) {
			return $this->charset;
		}
		if (str_contains($query, '@@collation_connection')) {
			return $this->collation;
		}
		if (str_contains($query, 'information_schema.TABLES')) {
			return $this->nonUtf8Tables;
		}
		return null;
	}

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	public function esc_like(string $value): string {
		return $value;
	}
}
