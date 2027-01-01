<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Plugin;
use PHPUnit\Framework\TestCase;

final class PluginTest extends TestCase {
	public function test_release_version_is_consistent_across_runtime_and_distribution_metadata(): void {
		$root = dirname(__DIR__);
		$entrypoint = (string) file_get_contents($root . '/clm-overseer-suite.php');
		$readme = (string) file_get_contents($root . '/readme.txt');
		$admin = (string) file_get_contents($root . '/includes/Admin.php');
		$publicForm = (string) file_get_contents($root . '/templates/public-form.php');
		$participantWebApp = (string) file_get_contents($root . '/templates/participant-web-app.php');

		self::assertSame(1, preg_match('/^ \\* Version: ([0-9.]+)$/m', $entrypoint, $header));
		self::assertSame(1, preg_match("/CLM_OVERSEER_SUITE_VERSION', '([0-9.]+)'/", $entrypoint, $constant));
		self::assertSame(1, preg_match('/^Stable tag: ([0-9.]+)$/m', $readme, $stable));
		self::assertSame(1, preg_match('/^= ([0-9.]+) =$/m', $readme, $changelog));
		self::assertSame(1, preg_match("/CLM_OVERSEER_SUITE_VERSION : '([0-9.]+)'/", $admin, $adminFallback));
		self::assertSame(1, preg_match("/CLM_OVERSEER_SUITE_VERSION : '([0-9.]+)'/", $publicForm, $publicFallback));
		self::assertSame(1, preg_match("/CLM_OVERSEER_SUITE_VERSION : '([0-9.]+)'/", $participantWebApp, $participantWebAppFallback));
		self::assertSame(
			array_fill(0, 7, '0.1.349'),
			array($header[1], $constant[1], $stable[1], $changelog[1], $adminFallback[1], $publicFallback[1], $participantWebAppFallback[1])
		);
	}

	public function test_every_wordpress_runtime_smoke_script_is_statically_checked(): void {
		$root = dirname(__DIR__);
		$scripts = glob($root . '/bin/*.php');
		self::assertIsArray($scripts);
		self::assertNotEmpty($scripts);

		$phpcsSource = (string) file_get_contents($root . '/phpcs.xml.dist');
		$phpcsXml = simplexml_load_string($phpcsSource);
		self::assertInstanceOf(SimpleXMLElement::class, $phpcsXml);

		$phpcsFiles = array();
		foreach ($phpcsXml->file as $fileNode) {
			$phpcsFiles[] = trim((string) $fileNode);
		}
		$phpcsDirectoryIncluded = in_array('bin', $phpcsFiles, true);
		if ($phpcsDirectoryIncluded) {
			$phpExtensionsRestricted = false;
			foreach ($phpcsXml->arg as $argNode) {
				if ((string) $argNode['name'] === 'extensions' && (string) $argNode['value'] === 'php') {
					$phpExtensionsRestricted = true;
					break;
				}
			}
			self::assertTrue($phpExtensionsRestricted, 'phpcs.xml.dist must restrict extensions to php when scanning bin/.');
		}

		$phpcsExcludes = array();
		foreach ($phpcsXml->{'exclude-pattern'} as $excludeNode) {
			$phpcsExcludes[] = trim((string) $excludeNode);
		}

		$phpstanSource = (string) file_get_contents($root . '/phpstan.neon.dist');
		$phpstanPaths = array();
		$phpstanExcludes = array();
		$section = '';
		foreach (preg_split('/\R/', $phpstanSource) ?: array() as $line) {
			if (preg_match('/^  paths:\s*$/', $line) === 1) {
				$section = 'paths';
				continue;
			}
			if (preg_match('/^  excludePaths:\s*$/', $line) === 1) {
				$section = 'excludePaths';
				continue;
			}
			if (preg_match('/^  [A-Za-z0-9_]+:/', $line) === 1 || preg_match('/^[A-Za-z0-9_]+:/', $line) === 1) {
				$section = '';
				continue;
			}
			if ($section === 'paths' && preg_match('/^\s+-\s+(.+?)\s*$/', $line, $match) === 1) {
				$phpstanPaths[] = trim($match[1], " '\"");
			} elseif ($section === 'excludePaths' && preg_match('/^\s+-\s+(.+?)\s*$/', $line, $match) === 1) {
				$phpstanExcludes[] = trim($match[1], " '\"");
			}
		}
		$phpstanDirectoryIncluded = in_array('bin', $phpstanPaths, true);

		foreach ($scripts as $script) {
			$relative = 'bin/' . basename($script);
			self::assertTrue(
				$phpcsDirectoryIncluded || in_array($relative, $phpcsFiles, true),
				$relative . ' is missing from PHPCS.'
			);
			self::assertTrue(
				$phpstanDirectoryIncluded || in_array($relative, $phpstanPaths, true),
				$relative . ' is missing from PHPStan.'
			);

			foreach ($phpcsExcludes as $pattern) {
				$normalized = ltrim($pattern, './');
				$excluded = $normalized === 'bin'
					|| $normalized === $relative
					|| str_starts_with($normalized, 'bin/')
					|| fnmatch($normalized, $relative);
				self::assertFalse($excluded, $relative . ' must not be excluded from PHPCS (' . $pattern . ').');
			}

			foreach ($phpstanExcludes as $pattern) {
				$normalized = ltrim($pattern, './');
				$excluded = $normalized === 'bin'
					|| $normalized === $relative
					|| str_starts_with($normalized, 'bin/')
					|| fnmatch($normalized, $relative);
				self::assertFalse($excluded, $relative . ' must not be excluded from PHPStan (' . $pattern . ').');
			}
		}
	}

	public function test_changelog_file_holds_every_release_and_the_readme_its_ten_newest(): void {
		$root = dirname(__DIR__);
		$readme = (string) file_get_contents($root . '/readme.txt');
		$changelog = (string) file_get_contents($root . '/changelog.txt');
		$marker = "\n== Changelog ==\n";

		self::assertSame(1, substr_count($readme, $marker));
		self::assertSame(1, substr_count($changelog, $marker));
		$readmeSection = substr($readme, (int) strpos($readme, $marker) + strlen($marker));
		$fullSection = substr($changelog, (int) strpos($changelog, $marker) + strlen($marker));
		self::assertStringNotContainsString("\n== ", $readmeSection, 'The changelog must stay the last readme section.');

		$note = "\nThe ten most recent releases are listed here. The full release history is in `changelog.txt`, included with the plugin.\n\n";
		self::assertStringStartsWith($note, $readmeSection);
		$readmeEntries = substr($readmeSection, strlen($note));

		self::assertSame(1, preg_match('/^Stable tag: ([0-9.]+)$/m', $readme, $stable));
		self::assertSame(10, preg_match_all('/^= ([0-9.]+) =$/m', $readmeEntries, $readmeVersions));
		self::assertGreaterThan(10, preg_match_all('/^= ([0-9.]+) =$/m', $fullSection, $fullVersions, PREG_OFFSET_CAPTURE));
		$versions = array_column($fullVersions[1], 0);
		self::assertSame($stable[1], $versions[0], 'changelog.txt needs an entry for this release.');
		self::assertSame($versions, array_values(array_unique($versions)), 'A release is listed twice in changelog.txt.');
		$sorted = $versions;
		usort($sorted, static fn (string $a, string $b): int => version_compare($b, $a));
		self::assertSame($sorted, $versions, 'changelog.txt must list releases newest first.');
		self::assertSame(array_slice($versions, 0, 10), $readmeVersions[1]);

		// The readme's ten entries are the first ten of changelog.txt, word for word.
		$eleventhStart = $fullVersions[0][10][1];
		self::assertSame(
			rtrim(ltrim(substr($fullSection, 0, $eleventhStart), "\n")),
			rtrim($readmeEntries),
			'Add each release to both readme.txt and changelog.txt, and drop the eleventh entry from readme.txt.'
		);
	}

	public function test_source_keeps_its_update_uri_and_only_the_wordpress_org_build_drops_it(): void {
		$root = dirname(__DIR__);
		$line = ' * Update URI: https://github.com/joashrajin/congregation-assistant/tree/main/wordpress-plugin/clm-overseer-suite';
		$entrypoint = (string) file_get_contents($root . '/clm-overseer-suite.php');
		$build = (string) file_get_contents($root . '/bin/build-zip.sh');
		$inspect = (string) file_get_contents($root . '/bin/inspect-zip.php');

		self::assertSame(1, substr_count($entrypoint, 'Update URI'));
		self::assertStringContainsString($line . "\n", $entrypoint);
		self::assertStringContainsString("update_uri_line='" . $line . "'", $build);
		self::assertStringContainsString("'" . $line . "' !== ", $inspect);
		self::assertStringContainsString('zip_path="$dist_dir/clm-overseer-suite-wporg.zip"', $build);
		self::assertStringContainsString("fail 'the archive inspector accepted this build as the other build target.'", $build);
		self::assertStringContainsString("fail 'the archive inspector accepted a changed Update URI header.'", $build);
		self::assertStringContainsString("fail 'the archive inspector accepted an archive without changelog.txt.'", $build);
	}

	public function test_build_zip_runs_release_gate_by_default_and_supports_skip_release_gate_flag(): void {
		$root = dirname(__DIR__);
		$buildPath = $root . '/bin/build-zip.sh';
		$build = (string) file_get_contents($buildPath);

		self::assertStringContainsString('skip_release_gate=0', $build);
		self::assertStringContainsString('--skip-release-gate)', $build);
		self::assertStringContainsString('Usage: build-zip.sh [--wporg] [--skip-release-gate]', $build);
		self::assertStringContainsString("if [[ \"\$skip_release_gate\" -eq 0 ]]; then\n  bash \"\$plugin_dir/bin/release-gate.sh\"\nfi", $build);

		$invalidArgSets = array(
			array('--unknown'),
			array('--wporg', '--wporg'),
			array('--skip-release-gate', '--skip-release-gate'),
			array('--wporg', '--skip-release-gate', '--extra'),
		);

		foreach ($invalidArgSets as $args) {
			$descriptors = array(
				1 => array('pipe', 'w'),
				2 => array('pipe', 'w'),
			);
			$process = proc_open(array_merge(array('bash', $buildPath), $args), $descriptors, $pipes);
			self::assertIsResource($process);
			$stdout = stream_get_contents($pipes[1]);
			$stderr = stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);
			$exitCode = proc_close($process);

			self::assertSame(2, $exitCode, 'Expected exit code 2 for args: ' . implode(' ', $args));
			self::assertSame('', $stdout, 'Expected empty stdout for args: ' . implode(' ', $args));
			self::assertSame(
				"Usage: build-zip.sh [--wporg] [--skip-release-gate]\n",
				$stderr,
				'Expected usage message on stderr for args: ' . implode(' ', $args)
			);
		}
	}

	public function test_entrypoint_exposes_current_brand_and_preserves_compatibility_version_constant(): void {
		$entrypoint = dirname(__DIR__) . '/clm-overseer-suite.php';
		$source = file_get_contents($entrypoint);
		self::assertIsString($source);

		self::assertStringContainsString('Plugin Name: Congregation Assistant', $source);
		self::assertStringNotContainsString('Plugin Name: CLM Overseer Suite', $source);
		self::assertStringContainsString('Author: Joash Rajin', $source);
		self::assertStringNotContainsString('Author: Congregation Assistant contributors', $source);
		$readme = file_get_contents(dirname(__DIR__) . '/readme.txt');
		self::assertIsString($readme);
		self::assertStringContainsString('Tested up to: 7.0', $readme);
		self::assertStringNotContainsString('Tested up to: 7.0.1', $readme);
		self::assertStringContainsString('Version: 0.1.349', $source);
		self::assertStringContainsString("define( 'CLM_OVERSEER_SUITE_VERSION', '0.1.349' );", $source);

		$boot = new ReflectionMethod(Plugin::class, 'boot');
		$bootSource = file_get_contents($boot->getFileName());
		self::assertIsString($bootSource);
		self::assertStringContainsString("add_action( 'init', array( Capabilities::class, 'migrate_legacy_role_display_name' ) );", $bootSource);
		self::assertStringContainsString("add_filter( 'editable_roles', array( Capabilities::class, 'filter_editable_roles' ) );", $bootSource);
		self::assertStringContainsString("add_filter( 'map_meta_cap', array( Capabilities::class, 'protect_managed_user_role_changes' ), 10, 4 );", $bootSource);

		$editableRoles = Capabilities::filter_editable_roles(
			array(
				'administrator' => array('name' => 'Administrator'),
				Capabilities::ROLE_COORDINATOR => array('name' => 'Coordinator'),
				Capabilities::ROLE_SERVICE_OVERSEER => array('name' => 'Service Overseer'),
				Capabilities::ROLE_SECRETARY => array('name' => 'Secretary'),
				Capabilities::ROLE_GROUP_OVERSEER => array('name' => 'Group Overseer'),
			)
		);
		self::assertSame(array('administrator'), array_keys($editableRoles));

		$GLOBALS['clm_test_users'][9901] = new WP_User(
			9901,
			array('subscriber', Capabilities::ROLE_GROUP_OVERSEER),
			array('subscriber' => true, Capabilities::ROLE_GROUP_OVERSEER => true)
		);
		$GLOBALS['clm_test_users'][9902] = new WP_User(9902, array('subscriber'), array('subscriber' => true));
		self::assertSame(
			array('do_not_allow'),
			Capabilities::protect_managed_user_role_changes(array('promote_users'), 'promote_user', 1, array(9901))
		);
		self::assertSame(
			array('promote_users'),
			Capabilities::protect_managed_user_role_changes(array('promote_users'), 'promote_user', 1, array(9902))
		);
		self::assertSame(
			array('edit_users'),
			Capabilities::protect_managed_user_role_changes(array('edit_users'), 'edit_user', 1, array(9901))
		);
		unset($GLOBALS['clm_test_users'][9901], $GLOBALS['clm_test_users'][9902]);

		$legacyRoleName = new ReflectionMethod(Capabilities::class, 'is_legacy_role_display_name');
		self::assertTrue($legacyRoleName->invoke(null, 'CLM Group Overseer'));
		self::assertFalse($legacyRoleName->invoke(null, 'Congregation Assistant Group Overseer'));
		self::assertFalse($legacyRoleName->invoke(null, 'Custom congregation role'));
	}

	public function test_admin_assets_use_an_authenticated_exact_allowlist_gateway(): void {
		$admin = (string) file_get_contents(dirname(__DIR__) . '/includes/Admin.php');

		self::assertStringContainsString("private const ASSET_ACTION = 'clm_overseer_admin_asset'", $admin);
		self::assertStringContainsString("add_action( 'wp_ajax_' . self::ASSET_ACTION", $admin);
		self::assertStringContainsString("admin_url( 'admin-ajax.php' )", $admin);
		self::assertStringNotContainsString("'_ajax_nonce' => wp_create_nonce( self::ASSET_ACTION )", $admin);
		self::assertStringNotContainsString('check_ajax_referer( self::ASSET_ACTION )', $admin);
		self::assertStringContainsString("'admin-app.js' => array(", $admin);
		self::assertStringContainsString("'admin.css'    => array(", $admin);
		self::assertStringContainsString('isset( $assets[ $asset ] )', $admin);
		self::assertStringContainsString('current_user_can( Capabilities::MANAGE_ACCESS )', $admin);
		self::assertStringContainsString('current_user_can( Capabilities::ACCESS_CONSOLE )', $admin);
		self::assertStringContainsString("header( 'Cross-Origin-Resource-Policy: same-origin', true );", $admin);
		self::assertStringContainsString('get_transient( $cache_key )', $admin);
		self::assertStringContainsString('set_transient( $cache_key, $hash, DAY_IN_SECONDS )', $admin);
		self::assertStringNotContainsString("header( 'Content-Length:", $admin);
		self::assertStringContainsString("'mobileTerritoryAccess'         => \$mobile_territory_access", $admin);
		self::assertStringContainsString("'siteDate'                      => current_datetime()->format( 'Y-m-d' )", $admin);
		self::assertStringContainsString('Mobile::territory_pairing_access_mode()', $admin);
		self::assertStringNotContainsString("\$url . 'assets/admin-app.js'", $admin);
	}

	public function test_admin_asset_gateway_enforces_capabilities_and_supports_strong_etag_304(): void {
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalHeaders = $GLOBALS['clm_test_sent_headers'];
		$originalTransients = $GLOBALS['clm_test_transients'];
		$originalGet = $_GET;
		$originalServer = $_SERVER;
		$hadRefererChecks = array_key_exists('clm_test_ajax_referer_checks', $GLOBALS);
		$originalRefererChecks = $GLOBALS['clm_test_ajax_referer_checks'] ?? null;
		$hadRefererValid = array_key_exists('clm_test_ajax_referer_valid', $GLOBALS);
		$originalRefererValid = $GLOBALS['clm_test_ajax_referer_valid'] ?? null;

		$dispatch = new ReflectionMethod(CLM\OverseerSuite\Admin::class, 'dispatch_asset');
		$assetPath = dirname(__DIR__) . '/assets/admin.css';
		$expectedBody = (string) file_get_contents($assetPath);
		$expectedHash = hash('sha256', $expectedBody);
		$expectedEtag = '"' . $expectedHash . '"';
		$expectedSize = filesize($assetPath);
		$expectedMtime = filemtime($assetPath);
		self::assertIsInt($expectedSize);
		self::assertIsInt($expectedMtime);
		$expectedCacheKey = 'clm_asset_etag_' . substr(hash('sha256', 'admin.css|' . (string) $expectedSize . '|' . (string) $expectedMtime), 0, 32);

		$assertNoContentLength = static function (array $headers, string $context = ''): void {
			foreach ($headers as $headerLine) {
				self::assertStringStartsNotWith('Content-Length:', $headerLine, $context);
			}
		};

		try {
			// Unauthorized caller receives 403 and empty body.
			$GLOBALS['clm_test_current_user_id'] = 7701;
			$GLOBALS['clm_test_users'][7701] = new WP_User(7701, array('subscriber'), array('subscriber' => true));
			$GLOBALS['clm_test_sent_headers'] = array();
			$GLOBALS['clm_test_transients'] = array();
			$GLOBALS['clm_test_ajax_referer_checks'] = array();
			$GLOBALS['clm_test_ajax_referer_valid'] = true;
			$_GET = array('asset' => 'admin.css');
			unset($_SERVER['HTTP_IF_NONE_MATCH']);

			ob_start();
			$dispatch->invoke(null);
			$unauthorizedBody = ob_get_clean();
			self::assertSame('', $unauthorizedBody);
			self::assertContains('HTTP-Status: 403', $GLOBALS['clm_test_sent_headers']);
			self::assertSame(array(), $GLOBALS['clm_test_ajax_referer_checks']);

			// Authorized caller receives 200, strong ETag, private cache headers, CORP, no Content-Length, and full body.
			$GLOBALS['clm_test_current_user_id'] = 7702;
			$GLOBALS['clm_test_users'][7702] = new WP_User(
				7702,
				array(Capabilities::ROLE_COORDINATOR),
				array(Capabilities::ACCESS_CONSOLE => true)
			);
			$GLOBALS['clm_test_sent_headers'] = array();
			$GLOBALS['clm_test_ajax_referer_checks'] = array();

			ob_start();
			$dispatch->invoke(null);
			$fullBody = ob_get_clean();
			self::assertSame($expectedBody, $fullBody);
			self::assertSame(array(), $GLOBALS['clm_test_ajax_referer_checks']);
			self::assertContains('HTTP-Status: 200', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('ETag: ' . $expectedEtag, $GLOBALS['clm_test_sent_headers']);
			self::assertContains('Cache-Control: private, max-age=3600, must-revalidate', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('Vary: Accept-Encoding', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('Cross-Origin-Resource-Policy: same-origin', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('Content-Type: text/css; charset=UTF-8', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('X-Content-Type-Options: nosniff', $GLOBALS['clm_test_sent_headers']);
			$assertNoContentLength($GLOBALS['clm_test_sent_headers'], '200 response must omit raw Content-Length');
			self::assertSame($expectedHash, get_transient($expectedCacheKey));

			// Repeat request reuses the transient-cached SHA-256 ETag instead of re-hashing the file.
			$cachedSentinelHash = str_repeat('a', 64);
			set_transient($expectedCacheKey, $cachedSentinelHash, DAY_IN_SECONDS);
			$GLOBALS['clm_test_sent_headers'] = array();
			$_SERVER['HTTP_IF_NONE_MATCH'] = '"' . $cachedSentinelHash . '"';
			ob_start();
			$dispatch->invoke(null);
			$cachedNotModifiedBody = ob_get_clean();
			self::assertSame('', $cachedNotModifiedBody);
			self::assertContains('HTTP-Status: 304', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('ETag: "' . $cachedSentinelHash . '"', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('Cross-Origin-Resource-Policy: same-origin', $GLOBALS['clm_test_sent_headers']);
			$assertNoContentLength($GLOBALS['clm_test_sent_headers'], 'Cached 304 response must omit raw Content-Length');
			set_transient($expectedCacheKey, $expectedHash, DAY_IN_SECONDS);

			// Matching If-None-Match (exact, weak W/ proxy form, and comma-separated list) returns 304 and empty body.
			foreach (
				array(
					$expectedEtag,
					'W/' . $expectedEtag,
					'"0000", ' . $expectedEtag,
					addslashes($expectedEtag),
				) as $ifNoneMatch
			) {
				$GLOBALS['clm_test_sent_headers'] = array();
				$_SERVER['HTTP_IF_NONE_MATCH'] = $ifNoneMatch;
				ob_start();
				$dispatch->invoke(null);
				$notModifiedBody = ob_get_clean();
				self::assertSame('', $notModifiedBody, $ifNoneMatch);
				self::assertContains('HTTP-Status: 304', $GLOBALS['clm_test_sent_headers'], $ifNoneMatch);
				self::assertContains('ETag: ' . $expectedEtag, $GLOBALS['clm_test_sent_headers'], $ifNoneMatch);
				self::assertContains('Cache-Control: private, max-age=3600, must-revalidate', $GLOBALS['clm_test_sent_headers'], $ifNoneMatch);
				self::assertContains('Vary: Accept-Encoding', $GLOBALS['clm_test_sent_headers'], $ifNoneMatch);
				self::assertContains('Cross-Origin-Resource-Policy: same-origin', $GLOBALS['clm_test_sent_headers'], $ifNoneMatch);
				self::assertNotContains('HTTP-Status: 200', $GLOBALS['clm_test_sent_headers'], $ifNoneMatch);
				$assertNoContentLength($GLOBALS['clm_test_sent_headers'], $ifNoneMatch);
			}

			// Non-matching If-None-Match returns 200 and full body without raw Content-Length.
			$GLOBALS['clm_test_sent_headers'] = array();
			$_SERVER['HTTP_IF_NONE_MATCH'] = '"stale-etag"';
			ob_start();
			$dispatch->invoke(null);
			$refreshedBody = ob_get_clean();
			self::assertSame($expectedBody, $refreshedBody);
			self::assertContains('HTTP-Status: 200', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('Cross-Origin-Resource-Policy: same-origin', $GLOBALS['clm_test_sent_headers']);
			$assertNoContentLength($GLOBALS['clm_test_sent_headers'], 'Refreshed 200 response must omit raw Content-Length');
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_sent_headers'] = $originalHeaders;
			$GLOBALS['clm_test_transients'] = $originalTransients;
			$_GET = $originalGet;
			$_SERVER = $originalServer;
			if ($hadRefererChecks) {
				$GLOBALS['clm_test_ajax_referer_checks'] = $originalRefererChecks;
			} else {
				unset($GLOBALS['clm_test_ajax_referer_checks']);
			}
			if ($hadRefererValid) {
				$GLOBALS['clm_test_ajax_referer_valid'] = $originalRefererValid;
			} else {
				unset($GLOBALS['clm_test_ajax_referer_valid']);
			}
		}
	}

	public function test_local_http_console_opt_in_stays_environment_and_loopback_scoped(): void {
		$admin = (string) file_get_contents(dirname(__DIR__) . '/includes/Admin.php');
		$client = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');

		self::assertStringContainsString('Security_Hardening::insecure_local_development_allowed()', $admin);
		self::assertStringContainsString("'allowInsecureLocalDevelopment' => \$allow_insecure_local_development", $admin);
		self::assertStringContainsString("new Set(['localhost', '127.0.0.1', '[::1]'])", $client);
		self::assertStringContainsString('config.allowInsecureLocalDevelopment === true', $client);
		self::assertStringContainsString('(!secureOrigin && !optedInLocalOrigin)', $client);
		self::assertStringContainsString('endpoint.protocol !== restRoot.protocol', $client);
		self::assertStringNotContainsString("endpoint.protocol !== 'https:'", $client);
	}

	public function test_runtime_guard_rejects_missing_or_unsupported_wordpress(): void {
		$method = new ReflectionMethod(Plugin::class, 'runtime_supported');
		$hadOriginal = array_key_exists('wp_version', $GLOBALS);
		$original = $GLOBALS['wp_version'] ?? null;

		try {
			unset($GLOBALS['wp_version']);
			self::assertFalse($method->invoke(null));

			$GLOBALS['wp_version'] = '6.8.9';
			self::assertFalse($method->invoke(null));

			$GLOBALS['wp_version'] = '6.9';
			self::assertSame(version_compare(PHP_VERSION, '8.2.0', '>='), $method->invoke(null));
		} finally {
			if (! $hadOriginal) {
				unset($GLOBALS['wp_version']);
			} else {
				$GLOBALS['wp_version'] = $original;
			}
		}
	}

	public function test_boot_checks_runtime_before_marking_itself_booted(): void {
		$method = new ReflectionMethod(Plugin::class, 'boot');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode(
			'',
			array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)
		);

		$guard = strpos($source, '! self::runtime_supported()');
		$booted = strpos($source, 'self::$booted = true');
		self::assertIsInt($guard);
		self::assertIsInt($booted);
		self::assertLessThan($booted, $guard);
	}

	public function test_entrypoint_checks_runtime_before_loading_or_registering_hooks(): void {
		$entrypoint = dirname(__DIR__) . '/clm-overseer-suite.php';
		$source = file_get_contents($entrypoint);
		self::assertIsString($source);

		$phpGuard = strpos($source, "version_compare( PHP_VERSION, '8.2.0', '<' )");
		$wpGuard = strpos($source, "version_compare( (string) \$GLOBALS['wp_version'], '6.9', '<' )");
		$vendorAutoload = strpos($source, "require_once \$vendor_autoload");
		$autoload = strpos($source, 'spl_autoload_register(');
		$activationHook = strpos($source, 'register_activation_hook(');
		$bootHook = strpos($source, "add_action( 'plugins_loaded'");

		self::assertIsInt($phpGuard);
		self::assertIsInt($wpGuard);
		self::assertIsInt($vendorAutoload);
		self::assertIsInt($autoload);
		self::assertIsInt($activationHook);
		self::assertIsInt($bootHook);
		self::assertLessThan($vendorAutoload, $phpGuard);
		self::assertLessThan($autoload, $wpGuard);
		self::assertLessThan($activationHook, $autoload);
		self::assertLessThan($bootHook, $activationHook);
	}

	public function test_admin_console_never_uses_native_confirm_or_prompt_popups(): void {
		$adminApp = dirname(__DIR__) . '/assets/admin-app.js';
		$source = file_get_contents($adminApp);
		self::assertIsString($source);
		self::assertStringNotContainsString('window.confirm', $source);
		self::assertStringNotContainsString('window.prompt', $source);
		self::assertStringContainsString('function openConfirmDialog(', $source);
	}
}
