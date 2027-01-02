<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ParticipantWebAppTest extends TestCase {
	private const APP_SERVICE = 'includes/Participant_Web_App.php';
	private const APP_TEMPLATE = 'templates/participant-web-app.php';
	private const MANIFEST_TEMPLATE = 'templates/participant-web-manifest.php';
	private const APP_SCRIPT = 'assets/participant-web-app.mjs';
	private const APP_CORE = 'assets/participant-web-core-v1.mjs';
	private const APP_STYLES = 'assets/participant-web-app.css';
	private const SERVICE_WORKER = 'assets/participant-service-worker.js';
	private const ADMIN_SCRIPT = 'assets/admin-web-app.mjs';
	private const ADMIN_OPS_SCRIPT = 'assets/admin-web-ops.mjs';
	private const STATIC_TEMPLATE = 'templates/participant-web-static-resource.php';
	private const APP_ICON = 'assets/participant-app-icon.svg';
	private const APP_ICON_180 = 'assets/participant-app-icon-180.png';
	private const APP_ICON_192 = 'assets/participant-app-icon-192.png';
	private const APP_ICON_512 = 'assets/participant-app-icon-512.png';
	/** @var array<string,list<string>> */
	private const RESOURCE_REQUEST_TARGETS = array(
		'app' => array('/clm/app/'),
		'manifest' => array('/clm/app/manifest', '/clm/app/manifest.webmanifest'),
		'service-worker' => array('/clm/app/service-worker', '/clm/app/service-worker.js'),
		'script' => array('/clm/app/app', '/clm/app/app.js', '/clm/app/app.js?ver=0.1.63'),
		'core' => array('/clm/app/core', '/clm/app/core-v1.js'),
		'admin' => array('/clm/app/admin', '/clm/app/admin.js'),
		'admin-ops' => array('/clm/app/admin-ops', '/clm/app/admin-ops.js'),
		// Messaging apps may add tracking parameters to a shared connect link.
		'connect' => array('/clm/connect/', '/clm/connect/?fbclid=abc123'),
	);
	/** @var array<string,string> */
	private const REWRITE_RULES = array(
		'^clm/app/?$' => 'index.php?clm_participant_web_app=app',
		'^clm/app/manifest$' => 'index.php?clm_participant_web_app=manifest',
		'^clm/app/service-worker$' => 'index.php?clm_participant_web_app=service-worker',
		'^clm/app/app$' => 'index.php?clm_participant_web_app=script',
		'^clm/app/core$' => 'index.php?clm_participant_web_app=core',
		'^clm/app/manifest\\.webmanifest$' => 'index.php?clm_participant_web_app=manifest',
		'^clm/app/service-worker\\.js$' => 'index.php?clm_participant_web_app=service-worker',
		'^clm/app/app\\.js$' => 'index.php?clm_participant_web_app=script',
		'^clm/app/core-v1\\.js$' => 'index.php?clm_participant_web_app=core',
		'^clm/app/admin$' => 'index.php?clm_participant_web_app=admin',
		'^clm/app/admin-ops$' => 'index.php?clm_participant_web_app=admin-ops',
		'^clm/app/admin\\.js$' => 'index.php?clm_participant_web_app=admin',
		'^clm/app/admin-ops\\.js$' => 'index.php?clm_participant_web_app=admin-ops',
		'^clm/connect/?$' => 'index.php?clm_participant_web_app=connect',
		'^clm/hall-rota/?$' => 'index.php?clm_participant_web_app=hall-rota',
	);

	/**
	 * Capture the headers one participant resource actually emits.
	 *
	 * @param string $resource Allowlisted resource name.
	 * @return list<string> Emitted header lines.
	 */
	private static function headers_for(string $resource): array {
		$send = new ReflectionMethod('CLM\OverseerSuite\Participant_Web_App', 'send_resource_headers');
		$GLOBALS['clm_test_sent_headers'] = array();
		$send->invoke(null, $resource);
		$headers = $GLOBALS['clm_test_sent_headers'];
		$GLOBALS['clm_test_sent_headers'] = array();
		return $headers;
	}

	/**
	 * Return the single Content-Security-Policy line from a captured response.
	 *
	 * @param list<string> $headers Emitted header lines.
	 */
	private static function csp_of(array $headers): string {
		$found = array_values(array_filter(
			$headers,
			static fn (string $header): bool => str_starts_with($header, 'Content-Security-Policy:')
		));
		self::assertCount(1, $found, 'Exactly one CSP header must be sent per response.');
		return $found[0];
	}

	/** Assert that the most recent wp_die() call requested an HTTP 503 response. */
	private static function assert_last_wp_die_was_503(): void {
		$calls = $GLOBALS['clm_test_wp_die_calls'] ?? array();
		self::assertNotEmpty($calls, 'The failure path must terminate through wp_die().');
		$call = $calls[array_key_last($calls)];
		self::assertIsArray($call);
		self::assertIsArray($call['args'] ?? null);
		self::assertSame(503, $call['args']['response'] ?? null);
	}

	public function test_prepare_page_emits_the_html_csp_with_its_generated_nonce(): void {
		$originalSsl = $GLOBALS['clm_test_ssl'];
		$originalPermalinks = $GLOBALS['clm_test_options']['permalink_structure'] ?? null;
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalQuery = $GLOBALS['wp_query'] ?? null;
		$originalHeaders = $GLOBALS['clm_test_sent_headers'];
		$originalServer = $_SERVER;
		$nonceProperty = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'csp_nonce');
		$preparedResponse = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_resource');
		$preparedResource = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_resource');
		$preparedBody = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_body');
		$originalNonce = $nonceProperty->getValue();
		$originalPreparedResponse = $preparedResponse->getValue();
		$originalPreparedResource = $preparedResource->getValue();
		$originalPreparedBody = $preparedBody->getValue();
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
		$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'app';
		$GLOBALS['clm_test_sent_headers'] = array();
		$GLOBALS['wp_query'] = (object) array('is_404' => true);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI'] = '/clm/app/';

		try {
			CLM\OverseerSuite\Participant_Web_App::prepare_page();
			$nonce = CLM\OverseerSuite\Participant_Web_App::csp_nonce();

			self::assertMatchesRegularExpression('/^[A-Za-z0-9+\/]{32}$/', $nonce);
			self::assertContains('HTTP-Status: 200', $GLOBALS['clm_test_sent_headers']);
			self::assertStringContainsString(
				"script-src 'nonce-{$nonce}' 'strict-dynamic'",
				self::csp_of($GLOBALS['clm_test_sent_headers'])
			);
			self::assertFalse($GLOBALS['wp_query']->is_404);
		} finally {
			$GLOBALS['clm_test_ssl'] = $originalSsl;
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$GLOBALS['wp_query'] = $originalQuery;
			$_SERVER = $originalServer;
			$nonceProperty->setValue(null, is_string($originalNonce) ? $originalNonce : '');
			$preparedResponse->setValue(null, is_string($originalPreparedResponse) ? $originalPreparedResponse : '');
			$preparedResource->setValue(null, is_string($originalPreparedResource) ? $originalPreparedResource : '');
			$preparedBody->setValue(null, is_string($originalPreparedBody) ? $originalPreparedBody : null);
			if (null === $originalPermalinks) {
				unset($GLOBALS['clm_test_options']['permalink_structure']);
			} else {
				$GLOBALS['clm_test_options']['permalink_structure'] = $originalPermalinks;
			}
			$GLOBALS['clm_test_sent_headers'] = $originalHeaders;
		}
	}

	public function test_prepare_page_dispatches_every_static_resource_with_security_headers(): void {
		$originalSsl = $GLOBALS['clm_test_ssl'];
		$originalPermalinks = $GLOBALS['clm_test_options']['permalink_structure'] ?? null;
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalQuery = $GLOBALS['wp_query'] ?? null;
		$originalHeaders = $GLOBALS['clm_test_sent_headers'];
		$originalServer = $_SERVER;
		$nonceProperty = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'csp_nonce');
		$preparedResponse = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_resource');
		$preparedResource = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_resource');
		$preparedBody = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_body');
		$originalNonce = $nonceProperty->getValue();
		$originalPreparedResponse = $preparedResponse->getValue();
		$originalPreparedResource = $preparedResource->getValue();
		$originalPreparedBody = $preparedBody->getValue();
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';

		try {
			foreach (
				array(
					'manifest' => 'Content-Type: application/manifest+json; charset=UTF-8',
					'script' => 'Content-Type: application/javascript; charset=UTF-8',
					'core' => 'Content-Type: application/javascript; charset=UTF-8',
					'service-worker' => 'Content-Type: application/javascript; charset=UTF-8',
					'admin' => 'Content-Type: application/javascript; charset=UTF-8',
					'admin-ops' => 'Content-Type: application/javascript; charset=UTF-8',
				) as $resource => $contentType
			) {
				$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = $resource;
				$GLOBALS['clm_test_sent_headers'] = array();
				$GLOBALS['wp_query'] = (object) array('is_404' => true);
				$_SERVER['REQUEST_METHOD'] = 'GET';
				$_SERVER['REQUEST_URI'] = self::RESOURCE_REQUEST_TARGETS[$resource][0];

				CLM\OverseerSuite\Participant_Web_App::prepare_page();
				$headers = $GLOBALS['clm_test_sent_headers'];

				self::assertContains('HTTP-Status: 200', $headers, $resource);
				self::assertContains($contentType, $headers, $resource);
				if ('service-worker' === $resource) {
					self::assertContains(
						'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0',
						$headers,
						$resource
					);
				} else {
					self::assertContains('Cache-Control: private, no-cache', $headers, $resource);
					self::assertContains('Vary: Accept-Encoding', $headers, $resource);
					$etags = array_values(array_filter(
						$headers,
						static fn (string $header): bool => str_starts_with($header, 'ETag:')
					));
					self::assertCount(1, $etags, $resource);
					self::assertMatchesRegularExpression('/^ETag: "[0-9a-f]{64}"$/', $etags[0], $resource);
				}
				self::assertStringContainsString(
					"default-src 'none'",
					self::csp_of($headers),
					$resource
				);
				self::assertFalse($GLOBALS['wp_query']->is_404, $resource);
				$scopeHeaders = array_values(array_filter(
					$headers,
					static fn (string $header): bool => str_starts_with($header, 'Service-Worker-Allowed:')
				));
				if ('service-worker' === $resource) {
					self::assertSame(array('Service-Worker-Allowed: /clm/app/'), $scopeHeaders);
				} else {
					self::assertSame(array(), $scopeHeaders, $resource);
				}
			}
		} finally {
			$GLOBALS['clm_test_ssl'] = $originalSsl;
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$GLOBALS['wp_query'] = $originalQuery;
			$_SERVER = $originalServer;
			$nonceProperty->setValue(null, is_string($originalNonce) ? $originalNonce : '');
			$preparedResponse->setValue(null, is_string($originalPreparedResponse) ? $originalPreparedResponse : '');
			$preparedResource->setValue(null, is_string($originalPreparedResource) ? $originalPreparedResource : '');
			$preparedBody->setValue(null, is_string($originalPreparedBody) ? $originalPreparedBody : null);
			if (null === $originalPermalinks) {
				unset($GLOBALS['clm_test_options']['permalink_structure']);
			} else {
				$GLOBALS['clm_test_options']['permalink_structure'] = $originalPermalinks;
			}
			$GLOBALS['clm_test_sent_headers'] = $originalHeaders;
		}
	}

	public function test_revalidatable_resources_return_304_on_matching_if_none_match_and_non_revalidatable_keep_no_store(): void {
		$originalSsl = $GLOBALS['clm_test_ssl'];
		$originalPermalinks = $GLOBALS['clm_test_options']['permalink_structure'] ?? null;
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalQuery = $GLOBALS['wp_query'] ?? null;
		$originalHeaders = $GLOBALS['clm_test_sent_headers'];
		$originalServer = $_SERVER;
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';

		try {
			foreach (array('script', 'core', 'admin', 'admin-ops', 'manifest') as $resource) {
				$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = $resource;
				$GLOBALS['clm_test_sent_headers'] = array();
				$GLOBALS['wp_query'] = (object) array('is_404' => true);
				$_SERVER['REQUEST_METHOD'] = 'GET';
				$_SERVER['REQUEST_URI'] = self::RESOURCE_REQUEST_TARGETS[$resource][0];
				unset($_SERVER['HTTP_IF_NONE_MATCH']);

				CLM\OverseerSuite\Participant_Web_App::prepare_page();
				$initialHeaders = $GLOBALS['clm_test_sent_headers'];
				self::assertContains('HTTP-Status: 200', $initialHeaders, $resource);
				$etags = array_values(array_filter(
					$initialHeaders,
					static fn (string $header): bool => str_starts_with($header, 'ETag: ')
				));
				self::assertCount(1, $etags, $resource);
				$etag = substr($etags[0], strlen('ETag: '));
				$selected = CLM\OverseerSuite\Participant_Web_App::select_template('/theme/index.php');
				ob_start();
				include $selected;
				$initialBody = ob_get_clean();
				self::assertIsString($initialBody);
				self::assertNotSame('', $initialBody, $resource);
				self::assertSame('"' . hash('sha256', $initialBody) . '"', $etag, $resource);

				// Repeat request with matching If-None-Match returns 304 and empty body.
				$GLOBALS['clm_test_sent_headers'] = array();
				$_SERVER['HTTP_IF_NONE_MATCH'] = $etag;
				CLM\OverseerSuite\Participant_Web_App::prepare_page();
				$revalidatedHeaders = $GLOBALS['clm_test_sent_headers'];
				self::assertContains('HTTP-Status: 304', $revalidatedHeaders, $resource);
				self::assertNotContains('HTTP-Status: 200', $revalidatedHeaders, $resource);
				self::assertContains('ETag: ' . $etag, $revalidatedHeaders, $resource);
				self::assertContains('Cache-Control: private, no-cache', $revalidatedHeaders, $resource);
				self::assertContains('Vary: Accept-Encoding', $revalidatedHeaders, $resource);
				$revalidatedTemplate = CLM\OverseerSuite\Participant_Web_App::select_template('/theme/index.php');
				ob_start();
				include $revalidatedTemplate;
				$revalidatedBody = ob_get_clean();
				self::assertSame('', $revalidatedBody, $resource);
			}

			// HTML shells and service worker must keep no-store and never return 304 even with If-None-Match: *.
			foreach (
				array(
					'app' => '/clm/app/',
					'connect' => '/clm/connect/',
					'hall-rota' => '/clm/hall-rota/',
					'service-worker' => '/clm/app/service-worker',
				) as $resource => $uri
			) {
				$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = $resource;
				$GLOBALS['clm_test_sent_headers'] = array();
				$GLOBALS['wp_query'] = (object) array('is_404' => true);
				$_SERVER['REQUEST_METHOD'] = 'GET';
				$_SERVER['REQUEST_URI'] = $uri;
				$_SERVER['HTTP_IF_NONE_MATCH'] = '*';

				CLM\OverseerSuite\Participant_Web_App::prepare_page();
				$headers = $GLOBALS['clm_test_sent_headers'];
				self::assertContains('HTTP-Status: 200', $headers, $resource);
				self::assertNotContains('HTTP-Status: 304', $headers, $resource);
				self::assertContains(
					'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0',
					$headers,
					$resource
				);
				$etags = array_values(array_filter(
					$headers,
					static fn (string $header): bool => str_starts_with($header, 'ETag:')
				));
				self::assertSame(array(), $etags, $resource);
			}
		} finally {
			$GLOBALS['clm_test_ssl'] = $originalSsl;
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$GLOBALS['wp_query'] = $originalQuery;
			$_SERVER = $originalServer;
			if (null === $originalPermalinks) {
				unset($GLOBALS['clm_test_options']['permalink_structure']);
			} else {
				$GLOBALS['clm_test_options']['permalink_structure'] = $originalPermalinks;
			}
			$GLOBALS['clm_test_sent_headers'] = $originalHeaders;
		}
	}

	public function test_html_response_csp_carries_every_script_isolation_directive(): void {
		// The grep-style assertions elsewhere cannot tell which of the five
		// responses a directive lands on, so deleting object-src/base-uri/
		// frame-ancestors from the HTML policy would keep them green while
		// removing the XSS and clickjacking mitigation from the one response
		// that executes script. Assert against the real emitted header instead.
		$nonce = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'csp_nonce');
		$original = $nonce->getValue();

		try {
			$nonce->setValue(null, 'test-nonce-value');
			$headers = self::headers_for('app');
			$csp = self::csp_of($headers);

			self::assertSame(
				"Content-Security-Policy: default-src 'none'; base-uri 'none'; connect-src 'self'; form-action 'none'; frame-ancestors 'none'; img-src 'self' blob:; manifest-src 'self'; object-src 'none'; script-src 'nonce-test-nonce-value' 'strict-dynamic'; style-src 'self'; worker-src 'self'",
				$csp
			);

			self::assertStringNotContainsString("'unsafe-inline'", $csp);
			self::assertStringNotContainsString("'unsafe-eval'", $csp);
			self::assertStringNotContainsString('*', $csp);
			self::assertContains('Content-Type: text/html; charset=UTF-8', $headers);
			self::assertContains('X-Frame-Options: DENY', $headers);
			self::assertContains('X-Content-Type-Options: nosniff', $headers);
			self::assertContains('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', $headers);
			self::assertContains('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', $headers);
			self::assertContains('Permissions-Policy: camera=(self), geolocation=(), microphone=(), payment=(), usb=()', $headers);

			// Non-app resources keep camera disabled.
			foreach (array('connect', 'manifest', 'script', 'core', 'admin', 'admin-ops') as $otherResource) {
				self::assertContains(
					'Permissions-Policy: camera=(), geolocation=(), microphone=(), payment=(), usb=()',
					self::headers_for($otherResource),
					$otherResource
				);
			}

			// The nonce must be the per-response value, not an unrelated literal.
			$nonce->setValue(null, 'second-nonce-value');
			self::assertSame(
				"Content-Security-Policy: default-src 'none'; base-uri 'none'; connect-src 'self'; form-action 'none'; frame-ancestors 'none'; img-src 'self' blob:; manifest-src 'self'; object-src 'none'; script-src 'nonce-second-nonce-value' 'strict-dynamic'; style-src 'self'; worker-src 'self'",
				self::csp_of(self::headers_for('app'))
			);
		} finally {
			$nonce->setValue(null, is_string($original) ? $original : '');
			$GLOBALS['clm_test_sent_headers'] = array();
		}
	}

	public function test_script_and_manifest_responses_never_permit_script_execution(): void {
		// The service-worker scope header resolves the canonical app URL, which
		// requires a pretty-permalink HTTPS origin.
		$originalSsl = $GLOBALS['clm_test_ssl'];
		$originalPermalinks = $GLOBALS['clm_test_options']['permalink_structure'] ?? null;
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';

		try {
			$this->assert_script_responses_are_inert();
		} finally {
			$GLOBALS['clm_test_ssl'] = $originalSsl;
			if (null === $originalPermalinks) {
				unset($GLOBALS['clm_test_options']['permalink_structure']);
			} else {
				$GLOBALS['clm_test_options']['permalink_structure'] = $originalPermalinks;
			}
			$GLOBALS['clm_test_sent_headers'] = array();
		}
	}

	private function assert_script_responses_are_inert(): void {
		foreach (array('script', 'core', 'service-worker') as $resource) {
			$headers = self::headers_for($resource);

			self::assertStringContainsString("script-src 'none'", self::csp_of($headers), $resource);
			self::assertContains('Content-Type: application/javascript; charset=UTF-8', $headers, $resource);
		}

		$manifest = self::headers_for('manifest');

		self::assertStringContainsString("default-src 'none'", self::csp_of($manifest));
		self::assertStringContainsString("frame-ancestors 'none'", self::csp_of($manifest));
		self::assertContains('Content-Type: application/manifest+json; charset=UTF-8', $manifest);

		// Only the service worker may widen its own scope.
		$worker = self::headers_for('service-worker');
		self::assertContains('Permissions-Policy: camera=(), geolocation=(), microphone=(), payment=(), usb=()', $worker);
		$scopes = array_values(array_filter(
			$worker,
			static fn (string $header): bool => str_starts_with($header, 'Service-Worker-Allowed:')
		));
		self::assertCount(1, $scopes);
		self::assertStringContainsString('/clm/app/', $scopes[0]);
		$nonce = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'csp_nonce');
		$original = $nonce->getValue();
		try {
			$nonce->setValue(null, 'scope-check-nonce');
			foreach (array('app', 'manifest', 'script', 'core') as $resource) {
				self::assertSame(
					array(),
					array_values(array_filter(
						self::headers_for($resource),
						static fn (string $header): bool => str_starts_with($header, 'Service-Worker-Allowed:')
					)),
					$resource
				);
			}
		} finally {
			$nonce->setValue(null, is_string($original) ? $original : '');
		}
	}

	public function test_static_resources_use_a_php_template_and_render_the_exact_allowlisted_bytes(): void {
		$originalSsl = $GLOBALS['clm_test_ssl'];
		$originalOptions = $GLOBALS['clm_test_options'];
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalQuery = $GLOBALS['wp_query'] ?? null;
		$originalHeaders = $GLOBALS['clm_test_sent_headers'];
		$originalServer = $_SERVER;
		$themeTemplate = '/theme/index.php';
		$preparedResponse = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_resource');
		$preparedResource = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_resource');
		$preparedBody = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_body');
		$originalPreparedResponse = $preparedResponse->getValue();
		$originalPreparedResource = $preparedResource->getValue();
		$originalPreparedBody = $preparedBody->getValue();
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
		$_SERVER['REQUEST_METHOD'] = 'GET';

		try {
			foreach (
				array(
					'service-worker' => self::SERVICE_WORKER,
					'script' => self::APP_SCRIPT,
					'core' => self::APP_CORE,
					'admin' => self::ADMIN_SCRIPT,
					'admin-ops' => self::ADMIN_OPS_SCRIPT,
				) as $resource => $sourcePath
			) {
				foreach (self::RESOURCE_REQUEST_TARGETS[$resource] as $requestTarget) {
					$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = $resource;
					$GLOBALS['clm_test_sent_headers'] = array();
					$GLOBALS['wp_query'] = (object) array('is_404' => true);
					$_SERVER['REQUEST_URI'] = $requestTarget;

					CLM\OverseerSuite\Participant_Web_App::prepare_page();
					self::assertContains('HTTP-Status: 200', $GLOBALS['clm_test_sent_headers'], $requestTarget);
					$selected = CLM\OverseerSuite\Participant_Web_App::select_template($themeTemplate);
					self::assertStringEndsWith('/' . self::STATIC_TEMPLATE, $selected, $requestTarget);
					self::assertStringEndsWith('.php', $selected, $requestTarget);

					ob_start();
					include $selected;
					$output = ob_get_clean();
					self::assertIsString($output);
					self::assertSame(self::source($sourcePath), $output, $requestTarget);
				}
			}

			foreach (array('app' => '/clm/app/', 'manifest' => '/clm/app/manifest') as $resource => $requestTarget) {
				$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = $resource;
				$_SERVER['REQUEST_URI'] = $requestTarget;
				ob_start();
				CLM\OverseerSuite\Participant_Web_App::render_static_resource();
				self::assertSame('', ob_get_clean(), $resource);
			}

			$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'script';
			$_SERVER['REQUEST_URI'] = '/unrelated';
			self::assertSame(
				$themeTemplate,
				CLM\OverseerSuite\Participant_Web_App::select_template($themeTemplate)
			);
			ob_start();
			CLM\OverseerSuite\Participant_Web_App::render_static_resource();
			self::assertSame('', ob_get_clean());

			$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'unknown';
			$_SERVER['REQUEST_URI'] = '/clm/app/app';
			ob_start();
			CLM\OverseerSuite\Participant_Web_App::render_static_resource();
			self::assertSame('', ob_get_clean());

			$wrapper = self::source(self::STATIC_TEMPLATE);
			self::assertStringStartsWith("<?php\n", $wrapper);
			self::assertStringNotContainsString('?>', $wrapper);
			self::assertStringContainsString('defined( \'ABSPATH\' ) || exit;', $wrapper);
			self::assertStringContainsString('Participant_Web_App::render_static_resource();', $wrapper);
		} finally {
			$GLOBALS['clm_test_ssl'] = $originalSsl;
			$GLOBALS['clm_test_options'] = $originalOptions;
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$GLOBALS['wp_query'] = $originalQuery;
			$GLOBALS['clm_test_sent_headers'] = $originalHeaders;
			$_SERVER = $originalServer;
			$preparedResponse->setValue(null, is_string($originalPreparedResponse) ? $originalPreparedResponse : '');
			$preparedResource->setValue(null, is_string($originalPreparedResource) ? $originalPreparedResource : '');
			$preparedBody->setValue(null, is_string($originalPreparedBody) ? $originalPreparedBody : null);
		}
	}

	public function test_every_static_resource_fits_the_size_limit_with_room_to_grow(): void {
		// A static file over the limit is answered 503. The service worker refreshes the whole shell
		// together, so one oversized module keeps every installed web app on its old copy.
		$limit = ( new ReflectionClassConstant('CLM\OverseerSuite\Participant_Web_App', 'MAX_STATIC_RESOURCE_BYTES') )->getValue();
		self::assertIsInt($limit);
		foreach (array(self::SERVICE_WORKER, self::APP_SCRIPT, self::APP_CORE, self::ADMIN_SCRIPT, self::ADMIN_OPS_SCRIPT) as $sourcePath) {
			$size = strlen(self::source($sourcePath));
			self::assertGreaterThan(0, $size, $sourcePath);
			self::assertLessThanOrEqual(
				intdiv($limit * 3, 4),
				$size,
				$sourcePath . ' is close to MAX_STATIC_RESOURCE_BYTES in Participant_Web_App.php: raise the limit (or split the module) before it is refused.'
			);
		}
	}

	public function test_static_resource_failures_stop_before_a_false_success_or_theme_fallback(): void {
		$originalSsl = $GLOBALS['clm_test_ssl'];
		$originalOptions = $GLOBALS['clm_test_options'];
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalQuery = $GLOBALS['wp_query'] ?? null;
		$originalHeaders = $GLOBALS['clm_test_sent_headers'];
		$originalServer = $_SERVER;
		$hadBlockedPaths = array_key_exists('clm_test_unreadable_paths', $GLOBALS);
		$originalBlockedPaths = $GLOBALS['clm_test_unreadable_paths'] ?? null;
		$hadWpDieCalls = array_key_exists('clm_test_wp_die_calls', $GLOBALS);
		$originalWpDieCalls = $GLOBALS['clm_test_wp_die_calls'] ?? null;
		$resourcePath = new ReflectionMethod('CLM\OverseerSuite\Participant_Web_App', 'resource_path');
		$templatePath = new ReflectionMethod('CLM\OverseerSuite\Participant_Web_App', 'template_path');
		$preparedResponse = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_resource');
		$preparedResource = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_resource');
		$preparedBody = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_body');
		$originalPreparedResponse = $preparedResponse->getValue();
		$originalPreparedResource = $preparedResource->getValue();
		$originalPreparedBody = $preparedBody->getValue();
		$scriptPath = $resourcePath->invoke(null, 'script');
		$wrapperPath = $templatePath->invoke(null, 'script');
		self::assertIsString($scriptPath);
		self::assertIsString($wrapperPath);

		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
		$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'script';
		$_SERVER['REQUEST_URI'] = '/clm/app/app';

		try {
			foreach (array('GET', 'HEAD') as $method) {
				$_SERVER['REQUEST_METHOD'] = $method;
				$GLOBALS['clm_test_unreadable_paths'] = array($scriptPath);
				$GLOBALS['clm_test_sent_headers'] = array();
				$GLOBALS['clm_test_wp_die_calls'] = array();
				$GLOBALS['wp_query'] = (object) array('is_404' => true);

				try {
					CLM\OverseerSuite\Participant_Web_App::prepare_page();
					self::fail('An unreadable static asset must stop before a 200 response.');
				} catch (RuntimeException $error) {
					self::assertStringContainsString('could not be loaded safely', $error->getMessage());
				}
				self::assert_last_wp_die_was_503();
				self::assertNotContains('HTTP-Status: 200', $GLOBALS['clm_test_sent_headers'], $method);
				self::assertStringContainsString(
					"default-src 'none'",
					self::csp_of($GLOBALS['clm_test_sent_headers']),
					$method
				);
			}

			$_SERVER['REQUEST_METHOD'] = 'GET';
			$GLOBALS['clm_test_wp_die_calls'] = array();
			ob_start();
			try {
				CLM\OverseerSuite\Participant_Web_App::render_static_resource();
				self::fail('An exact static request without a prepared body must fail closed.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('could not be loaded safely', $error->getMessage());
			} finally {
				$output = ob_get_clean();
			}
			self::assertSame('', $output);
			self::assert_last_wp_die_was_503();

			$GLOBALS['clm_test_unreadable_paths'] = array($wrapperPath);
			$GLOBALS['clm_test_wp_die_calls'] = array();
			try {
				CLM\OverseerSuite\Participant_Web_App::select_template('/theme/index.php');
				self::fail('A missing wrapper must never fall back to the active theme.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('could not be loaded safely', $error->getMessage());
			}
			self::assert_last_wp_die_was_503();
		} finally {
			$GLOBALS['clm_test_ssl'] = $originalSsl;
			$GLOBALS['clm_test_options'] = $originalOptions;
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$GLOBALS['wp_query'] = $originalQuery;
			$GLOBALS['clm_test_sent_headers'] = $originalHeaders;
			$_SERVER = $originalServer;
			$preparedResponse->setValue(null, is_string($originalPreparedResponse) ? $originalPreparedResponse : '');
			$preparedResource->setValue(null, is_string($originalPreparedResource) ? $originalPreparedResource : '');
			$preparedBody->setValue(null, is_string($originalPreparedBody) ? $originalPreparedBody : null);
			if ($hadBlockedPaths) {
				$GLOBALS['clm_test_unreadable_paths'] = $originalBlockedPaths;
			} else {
				unset($GLOBALS['clm_test_unreadable_paths']);
			}
			if ($hadWpDieCalls) {
				$GLOBALS['clm_test_wp_die_calls'] = $originalWpDieCalls;
			} else {
				unset($GLOBALS['clm_test_wp_die_calls']);
			}
		}
	}

	public function test_template_selection_rejects_a_route_change_after_response_preparation(): void {
		$originalSsl = $GLOBALS['clm_test_ssl'];
		$originalOptions = $GLOBALS['clm_test_options'];
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalQuery = $GLOBALS['wp_query'] ?? null;
		$originalHeaders = $GLOBALS['clm_test_sent_headers'];
		$originalServer = $_SERVER;
		$hadWpDieCalls = array_key_exists('clm_test_wp_die_calls', $GLOBALS);
		$originalWpDieCalls = $GLOBALS['clm_test_wp_die_calls'] ?? null;
		$preparedResponse = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_resource');
		$preparedResource = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_resource');
		$preparedBody = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_static_body');
		$originalPreparedResponse = $preparedResponse->getValue();
		$originalPreparedResource = $preparedResource->getValue();
		$originalPreparedBody = $preparedBody->getValue();

		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
		$_SERVER['REQUEST_METHOD'] = 'GET';

		try {
			foreach (
				array(
					'manifest' => array('manifest', '/clm/app/manifest'),
					'unrelated' => array('script', '/unrelated'),
				) as $case => [$nextResource, $nextTarget]
			) {
				$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'script';
				$GLOBALS['clm_test_sent_headers'] = array();
				$GLOBALS['clm_test_wp_die_calls'] = array();
				$GLOBALS['wp_query'] = (object) array('is_404' => true);
				$_SERVER['REQUEST_URI'] = '/clm/app/app';

				CLM\OverseerSuite\Participant_Web_App::prepare_page();
				self::assertSame('script', $preparedResponse->getValue(), $case);
				self::assertSame('script', $preparedResource->getValue(), $case);
				self::assertIsString($preparedBody->getValue(), $case);

				$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = $nextResource;
				$_SERVER['REQUEST_URI'] = $nextTarget;

				try {
					CLM\OverseerSuite\Participant_Web_App::select_template('/theme/index.php');
					self::fail('Changed routing must never select either the theme or another standalone template.');
				} catch (RuntimeException $error) {
					self::assertStringContainsString('could not be loaded safely', $error->getMessage(), $case);
				}

				self::assert_last_wp_die_was_503();
				self::assertSame('', $preparedResponse->getValue(), $case);
				self::assertSame('', $preparedResource->getValue(), $case);
				self::assertNull($preparedBody->getValue(), $case);
			}
		} finally {
			$GLOBALS['clm_test_ssl'] = $originalSsl;
			$GLOBALS['clm_test_options'] = $originalOptions;
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$GLOBALS['wp_query'] = $originalQuery;
			$GLOBALS['clm_test_sent_headers'] = $originalHeaders;
			$_SERVER = $originalServer;
			$preparedResponse->setValue(null, is_string($originalPreparedResponse) ? $originalPreparedResponse : '');
			$preparedResource->setValue(null, is_string($originalPreparedResource) ? $originalPreparedResource : '');
			$preparedBody->setValue(null, is_string($originalPreparedBody) ? $originalPreparedBody : null);
			if ($hadWpDieCalls) {
				$GLOBALS['clm_test_wp_die_calls'] = $originalWpDieCalls;
			} else {
				unset($GLOBALS['clm_test_wp_die_calls']);
			}
		}
	}

	public function test_current_resource_accepts_only_the_exact_canonical_and_legacy_request_matrix(): void {
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalServer = $_SERVER;
		$hadHomeUrl = array_key_exists('clm_test_home_url', $GLOBALS);
		$originalHomeUrl = $GLOBALS['clm_test_home_url'] ?? null;

		try {
			foreach (
				array(
					'https://example.test' => '',
					'https://example.test/congregation' => '/congregation',
				) as $homeUrl => $requestPrefix
			) {
				$GLOBALS['clm_test_home_url'] = $homeUrl;
				foreach (self::RESOURCE_REQUEST_TARGETS as $resource => $paths) {
					$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = $resource;
					foreach ($paths as $path) {
						foreach (array('GET', 'HEAD') as $method) {
							$_SERVER['REQUEST_METHOD'] = $method;
							$_SERVER['REQUEST_URI'] = $requestPrefix . $path;

							self::assertSame(
								$resource,
								CLM\OverseerSuite\Participant_Web_App::current_resource(),
								$method . ' ' . $requestPrefix . $path
							);
						}
					}
				}
			}
		} finally {
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$_SERVER = $originalServer;
			if ($hadHomeUrl) {
				$GLOBALS['clm_test_home_url'] = $originalHomeUrl;
			} else {
				unset($GLOBALS['clm_test_home_url']);
			}
		}
	}

	public function test_current_resource_rejects_spoofed_or_noncanonical_request_targets(): void {
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalServer = $_SERVER;
		$hadHomeUrl = array_key_exists('clm_test_home_url', $GLOBALS);
		$originalHomeUrl = $GLOBALS['clm_test_home_url'] ?? null;
		$GLOBALS['clm_test_home_url'] = 'https://example.test';

		$invalidRequests = array(
			array('app', 'GET', '/clm/app', 'missing app trailing slash'),
			array('manifest', 'GET', '/clm/app/manifest/', 'unexpected static trailing slash'),
			array('script', 'GET', '/clm/app//app', 'duplicate slash'),
			array('script', 'GET', '/clm/app/%61pp', 'encoded path segment'),
			array('script', 'GET', '/clm/app\\app', 'backslash path'),
			array('script', 'GET', '/prefix/clm/app/app', 'prefixed path'),
			array('script', 'GET', '/clm/app/app/suffix', 'suffixed path'),
			array('script', 'GET', '/clm/app/app#fragment', 'fragment-like request text'),
			array('script', 'GET', "/clm/app/app\r\nX-Test: injected", 'control characters'),
			array('script', 'GET', '/clm/app/app?', 'empty query'),
			array('script', 'GET', '/clm/app/app?ver=1', 'query string'),
			array('script', 'GET', '/clm/app/app?ver=0.1.63', 'query on canonical script path'),
			array('script', 'GET', '/clm/app/app.js?ver=0.1.630', 'near legacy version'),
			array('script', 'GET', '/clm/app/app.js?ver=0.1.63&extra=1', 'extra legacy parameter'),
			array('script', 'GET', '/clm/app/app.js?extra=1&ver=0.1.63', 'reordered legacy parameters'),
			array('script', 'GET', '/clm/app/app.js?ver=0.1.63&ver=0.1.63', 'duplicate legacy parameter'),
			array('script', 'GET', '/clm/app/app.js?VER=0.1.63', 'case-changed legacy parameter'),
			array('script', 'GET', '/clm/app/app.js?ver=0%2E1%2E63', 'encoded legacy version'),
			array('core', 'GET', '/clm/app/core-v1.js?ver=0.1.63', 'version query on wrong resource'),
			array('script', 'GET', 'https://example.test/clm/app/app', 'absolute request target'),
			array('script', 'GET', '//example.test/clm/app/app', 'network-path request target'),
			array('app', 'GET', '/?clm_participant_web_app=app', 'direct query-var injection'),
			array('manifest', 'GET', '/clm/app/app', 'resource and path mismatch'),
			array('unknown', 'GET', '/clm/app/app', 'unknown query resource'),
			array('', 'GET', '/clm/app/', 'empty query resource'),
			array('script', 'POST', '/clm/app/app', 'POST request'),
			array('connect', 'GET', '/clm/connect', 'missing connect trailing slash'),
			array('connect', 'GET', '/clm/connect/extra', 'suffixed connect path'),
			array('connect', 'GET', '/prefix/clm/connect/', 'prefixed connect path'),
			array('connect', 'POST', '/clm/connect/', 'POST to the connect page'),
			array('connect', 'GET', '/clm/app/', 'connect resource on the app path'),
			array('app', 'GET', '/clm/connect/', 'app resource on the connect path'),
			array('script', 'PUT', '/clm/app/app', 'PUT request'),
			array('script', 'OPTIONS', '/clm/app/app', 'OPTIONS request'),
		);

		try {
			foreach ($invalidRequests as [$resource, $method, $requestUri, $description]) {
				$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = $resource;
				$_SERVER['REQUEST_METHOD'] = $method;
				$_SERVER['REQUEST_URI'] = $requestUri;

				self::assertSame(
					'',
					CLM\OverseerSuite\Participant_Web_App::current_resource(),
					$description
				);
			}

			$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'script';
			unset($_SERVER['REQUEST_METHOD']);
			$_SERVER['REQUEST_URI'] = '/clm/app/app';
			self::assertSame('', CLM\OverseerSuite\Participant_Web_App::current_resource(), 'missing method');

			$_SERVER['REQUEST_METHOD'] = 'GET';
			unset($_SERVER['REQUEST_URI']);
			self::assertSame('', CLM\OverseerSuite\Participant_Web_App::current_resource(), 'missing URI');

			$_SERVER['REQUEST_URI'] = array('/clm/app/app');
			self::assertSame('', CLM\OverseerSuite\Participant_Web_App::current_resource(), 'non-string URI');

			$_SERVER['REQUEST_URI'] = '/clm/app/app';
			$_SERVER['REQUEST_METHOD'] = array('GET');
			self::assertSame('', CLM\OverseerSuite\Participant_Web_App::current_resource(), 'non-string method');

			$_SERVER['REQUEST_METHOD'] = 'GET';
			$GLOBALS['clm_test_home_url'] = 'https://example.test/congregation';
			$_SERVER['REQUEST_URI'] = '/clm/app/app';
			self::assertSame('', CLM\OverseerSuite\Participant_Web_App::current_resource(), 'missing site subdirectory');
		} finally {
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$_SERVER = $originalServer;
			if ($hadHomeUrl) {
				$GLOBALS['clm_test_home_url'] = $originalHomeUrl;
			} else {
				unset($GLOBALS['clm_test_home_url']);
			}
		}
	}

	public function test_url_helpers_emit_only_the_extensionless_canonical_resource_paths(): void {
		$originalSsl = $GLOBALS['clm_test_ssl'];
		$originalOptions = $GLOBALS['clm_test_options'];
		$hadHomeUrl = array_key_exists('clm_test_home_url', $GLOBALS);
		$originalHomeUrl = $GLOBALS['clm_test_home_url'] ?? null;
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
		$GLOBALS['clm_test_home_url'] = 'https://example.test/congregation';

		try {
			self::assertSame(
				'https://example.test/congregation/clm/app/',
				CLM\OverseerSuite\Participant_Web_App::app_url()
			);
			self::assertSame(
				'https://example.test/congregation/clm/app/manifest',
				CLM\OverseerSuite\Participant_Web_App::manifest_url()
			);
			self::assertSame(
				'https://example.test/congregation/clm/app/service-worker',
				CLM\OverseerSuite\Participant_Web_App::service_worker_url()
			);
			self::assertSame(
				'https://example.test/congregation/clm/app/app',
				CLM\OverseerSuite\Participant_Web_App::script_url()
			);
			self::assertSame(
				'https://example.test/congregation/clm/app/core',
				CLM\OverseerSuite\Participant_Web_App::core_url()
			);

			$scopeHeaders = array_values(array_filter(
				self::headers_for('service-worker'),
				static fn (string $header): bool => str_starts_with($header, 'Service-Worker-Allowed:')
			));
			self::assertSame(array('Service-Worker-Allowed: /congregation/clm/app/'), $scopeHeaders);
		} finally {
			$GLOBALS['clm_test_ssl'] = $originalSsl;
			$GLOBALS['clm_test_options'] = $originalOptions;
			if ($hadHomeUrl) {
				$GLOBALS['clm_test_home_url'] = $originalHomeUrl;
			} else {
				unset($GLOBALS['clm_test_home_url']);
			}
			$GLOBALS['clm_test_sent_headers'] = array();
		}
	}

	public function test_wordpress_com_and_canonical_bypasses_are_late_exact_and_fail_closed(): void {
		$originalFilters = $GLOBALS['clm_test_filters'];
		$originalActions = $GLOBALS['clm_test_actions'];
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalServer = $_SERVER;
		$hadHomeUrl = array_key_exists('clm_test_home_url', $GLOBALS);
		$originalHomeUrl = $GLOBALS['clm_test_home_url'] ?? null;
		$GLOBALS['clm_test_filters'] = array();
		$GLOBALS['clm_test_actions'] = array();
		$GLOBALS['clm_test_home_url'] = 'https://example.test';

		try {
			// WordPress.com installs this priority-10 callback and deliberately
			// ignores the incoming value, so the participant exception must run
			// later to be effective.
			add_filter(
				'a8c_show_coming_soon_page',
				static fn (bool $show): bool => true,
				10
			);
			CLM\OverseerSuite\Participant_Web_App::register();

			$comingSoonRegistrations = $GLOBALS['clm_test_filters']['a8c_show_coming_soon_page'] ?? array();
			$lateParticipantFilterFound = false;
			foreach ($comingSoonRegistrations as $priority => $registrations) {
				foreach ($registrations as $registration) {
					if (
						10 < (int) $priority
						&& is_array($registration['callback'])
						&& CLM\OverseerSuite\Participant_Web_App::class === $registration['callback'][0]
					) {
						$lateParticipantFilterFound = true;
						self::assertSame(1, $registration['accepted_args']);
					}
				}
			}
			self::assertTrue($lateParticipantFilterFound, 'The WordPress.com exception must run after priority 10.');

			$canonicalRegistrations = $GLOBALS['clm_test_filters']['redirect_canonical'] ?? array();
			$twoArgumentCanonicalFilterFound = false;
			foreach ($canonicalRegistrations as $registrations) {
				foreach ($registrations as $registration) {
					if (
						is_array($registration['callback'])
						&& CLM\OverseerSuite\Participant_Web_App::class === $registration['callback'][0]
					) {
						$twoArgumentCanonicalFilterFound = 2 === $registration['accepted_args'];
					}
				}
			}
			self::assertTrue($twoArgumentCanonicalFilterFound);

			$_SERVER['REQUEST_METHOD'] = 'GET';
			foreach (self::RESOURCE_REQUEST_TARGETS as $resource => $paths) {
				$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = $resource;
				foreach ($paths as $path) {
					$_SERVER['REQUEST_URI'] = $path;
					self::assertFalse(
						apply_filters('a8c_show_coming_soon_page', false),
						$path . ' must override WordPress.com Coming Soon.'
					);
					self::assertFalse(
						apply_filters(
							'redirect_canonical',
							'https://example.test' . $path . '/',
							'https://example.test' . $path
						),
						$path . ' must not be redirected away from its exact resource URL.'
					);
				}
			}

			$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'script';
			$_SERVER['REQUEST_URI'] = '/private-page';
			self::assertTrue(
				apply_filters('a8c_show_coming_soon_page', false),
				'The later filter must preserve WordPress.com Coming Soon off target.'
			);
			$redirect = 'https://example.test/private-page/';
			self::assertSame(
				$redirect,
				apply_filters('redirect_canonical', $redirect, 'https://example.test/private-page'),
				'Unrelated canonical redirects must be preserved byte-for-byte.'
			);
			self::assertFalse(
				apply_filters('redirect_canonical', false, 'https://example.test/private-page'),
				'An unrelated false canonical result must remain false.'
			);

			$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'app';
			$_SERVER['REQUEST_URI'] = '/clm/app';
			$appRedirect = 'https://example.test/clm/app/';
			self::assertTrue(apply_filters('a8c_show_coming_soon_page', false));
			self::assertSame(
				$appRedirect,
				apply_filters('redirect_canonical', $appRedirect, 'https://example.test/clm/app'),
				'The noncanonical app root must retain WordPress trailing-slash normalization.'
			);

			$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'script';
			$_SERVER['REQUEST_URI'] = '/clm/app/app?ver=1';
			self::assertTrue(apply_filters('a8c_show_coming_soon_page', false));
			self::assertSame(
				$redirect,
				apply_filters('redirect_canonical', $redirect, 'https://example.test/clm/app/app?ver=1')
			);
		} finally {
			$GLOBALS['clm_test_filters'] = $originalFilters;
			$GLOBALS['clm_test_actions'] = $originalActions;
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$_SERVER = $originalServer;
			if ($hadHomeUrl) {
				$GLOBALS['clm_test_home_url'] = $originalHomeUrl;
			} else {
				unset($GLOBALS['clm_test_home_url']);
			}
		}
	}

	/**
	 * The connect page holds no secret: its code arrives after "#", so the page
	 * sends nothing anywhere, runs only its nonce-bound inline script, and
	 * hands the code to the app through an intent link.
	 */
	public function test_connect_page_runs_only_its_inline_script_and_sends_nothing(): void {
		$originalSsl = $GLOBALS['clm_test_ssl'];
		$originalPermalinks = $GLOBALS['clm_test_options']['permalink_structure'] ?? null;
		$originalQueryVars = $GLOBALS['clm_test_query_vars'];
		$originalQuery = $GLOBALS['wp_query'] ?? null;
		$originalHeaders = $GLOBALS['clm_test_sent_headers'];
		$originalServer = $_SERVER;
		$nonceProperty = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'csp_nonce');
		$preparedResponse = new ReflectionProperty('CLM\OverseerSuite\Participant_Web_App', 'prepared_resource');
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
		$GLOBALS['clm_test_query_vars']['clm_participant_web_app'] = 'connect';
		$GLOBALS['clm_test_sent_headers'] = array();
		$GLOBALS['wp_query'] = (object) array('is_404' => true);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI'] = '/clm/connect/';

		try {
			CLM\OverseerSuite\Participant_Web_App::prepare_page();
			$nonce = CLM\OverseerSuite\Participant_Web_App::csp_nonce();
			$csp = self::csp_of($GLOBALS['clm_test_sent_headers']);

			self::assertContains('HTTP-Status: 200', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('Content-Type: text/html; charset=UTF-8', $GLOBALS['clm_test_sent_headers']);
			self::assertContains('Referrer-Policy: no-referrer', $GLOBALS['clm_test_sent_headers']);
			self::assertStringContainsString("script-src 'nonce-{$nonce}'", $csp);
			self::assertStringContainsString("style-src 'nonce-{$nonce}'", $csp);
			self::assertStringContainsString("connect-src 'none'", $csp);
			self::assertStringContainsString("form-action 'none'", $csp);
			self::assertStringNotContainsString('strict-dynamic', $csp);
			self::assertStringNotContainsString('unsafe', $csp);
			self::assertSame('https://example.test/clm/connect/', CLM\OverseerSuite\Participant_Web_App::connect_url());
			self::assertSame(
				file_get_contents(dirname(__DIR__) . '/assets/connect-link.js'),
				CLM\OverseerSuite\Participant_Web_App::connect_script()
			);
		} finally {
			$GLOBALS['clm_test_ssl'] = $originalSsl;
			$GLOBALS['clm_test_query_vars'] = $originalQueryVars;
			$GLOBALS['wp_query'] = $originalQuery;
			$_SERVER = $originalServer;
			$nonceProperty->setValue(null, '');
			$preparedResponse->setValue(null, '');
			if (null === $originalPermalinks) {
				unset($GLOBALS['clm_test_options']['permalink_structure']);
			} else {
				$GLOBALS['clm_test_options']['permalink_structure'] = $originalPermalinks;
			}
			$GLOBALS['clm_test_sent_headers'] = $originalHeaders;
		}

		$template = self::source('templates/connect-link.php');
		$script = self::source('assets/connect-link.js');
		self::assertStringContainsString('Participant_Web_App::csp_nonce()', $template);
		self::assertStringContainsString('Participant_Web_App::connect_script()', $template);
		self::assertStringContainsString('Mobile::connect_link_server_url()', $template);
		self::assertStringContainsString('Mobile::ANDROID_PACKAGE', $template);
		// An app before 0.64.0 reads only a publisher's link, so an
		// administrator's link asks for the latest app first.
		self::assertMatchesRegularExpression('/<p id="clm-connect-admin" hidden><\?php esc_html_e\( \'This link connects the app as an administrator\. Update Congregation Assistant to the latest version first: older versions cannot open this link\./', $template);
		self::assertMatchesRegularExpression('/<script nonce="<\?php echo esc_attr\( \$clm_connect_nonce \); \?>">/', $template);
		self::assertStringNotContainsString('wp_head();', $template);
		self::assertStringNotContainsString('wp_footer();', $template);
		self::assertStringNotContainsString('$_GET', $template);
		self::assertStringNotContainsString('$_SERVER', $template);
		foreach (array('fetch(', 'XMLHttpRequest', 'sendBeacon', 'WebSocket', 'localStorage', 'sessionStorage', 'document.cookie', 'innerHTML', 'eval(') as $forbidden) {
			self::assertStringNotContainsString($forbidden, $script, $forbidden);
		}
		self::assertStringContainsString('history.replaceState', $script);
		self::assertStringContainsString("';package=' + packageName", $script);
		self::assertStringNotContainsString('</script', $script);
	}

	public function test_participant_app_registers_nine_exact_routes_for_five_public_resources(): void {
		$plugin = self::source('src/Plugin.php');
		$originalRules = $GLOBALS['clm_test_rewrite_rules_added'];
		$GLOBALS['clm_test_rewrite_rules_added'] = array();

		try {
			CLM\OverseerSuite\Participant_Web_App::add_rewrite_rules();
			$actual = $GLOBALS['clm_test_rewrite_rules_added'];
			$expected = self::REWRITE_RULES;
			ksort($actual, SORT_STRING);
			ksort($expected, SORT_STRING);

			self::assertSame($expected, $actual);
			self::assertStringContainsString('Participant_Web_App::register()', $plugin);
		} finally {
			$GLOBALS['clm_test_rewrite_rules_added'] = $originalRules;
		}
	}

	public function test_app_resource_selector_is_an_exact_fail_closed_allowlist(): void {
		$service = self::source(self::APP_SERVICE);

		foreach (array("'app'", "'manifest'", "'service-worker'", "'script'", "'core'") as $resource) {
			self::assertStringContainsString($resource, $service);
		}
		self::assertStringContainsString('participant-web-app.php', $service);
		self::assertStringContainsString('participant-web-manifest.php', $service);
		self::assertStringContainsString('participant-web-static-resource.php', $service);
		self::assertStringContainsString('participant-service-worker.js', $service);
		self::assertStringContainsString('participant-web-app.mjs', $service);
		self::assertStringContainsString('participant-web-core-v1.mjs', $service);
		self::assertStringNotContainsString('include $', $service);
		self::assertStringNotContainsString('require $', $service);
		self::assertStringNotContainsString('file_get_contents( $_', $service);
	}

	public function test_every_app_resource_is_https_only_private_and_non_indexable(): void {
		$service = self::source(self::APP_SERVICE);

		self::assertStringContainsString('Security_Hardening::request_is_https()', $service);
		self::assertStringContainsString('Cache-Control', $service);
		self::assertStringContainsString('no-store', $service);
		self::assertStringContainsString('no-cache', $service);
		self::assertStringContainsString('must-revalidate', $service);
		self::assertStringContainsString('max-age=0', $service);
		self::assertStringContainsString('X-Robots-Tag', $service);
		self::assertStringContainsString('noindex', $service);
		self::assertStringContainsString('nofollow', $service);
		self::assertStringContainsString('noarchive', $service);
		self::assertStringContainsString('Referrer-Policy', $service);
		self::assertStringContainsString('no-referrer', $service);
		self::assertStringContainsString('X-Content-Type-Options', $service);
		self::assertStringContainsString('nosniff', $service);
		self::assertStringContainsString('X-Frame-Options', $service);
		self::assertStringContainsString('DENY', $service);
		self::assertStringContainsString('Cross-Origin-Opener-Policy', $service);
		self::assertStringContainsString('Cross-Origin-Resource-Policy', $service);
		self::assertStringContainsString('Permissions-Policy', $service);
		self::assertStringContainsString('geolocation=()', $service);
		self::assertStringContainsString('microphone=()', $service);
		self::assertStringContainsString('payment=()', $service);
		self::assertStringContainsString('usb=()', $service);
		self::assertStringContainsString('Strict-Transport-Security', $service);
	}

	public function test_html_csp_uses_a_per_response_nonce_without_unsafe_script_fallbacks(): void {
		$service = self::source(self::APP_SERVICE);
		$template = self::source(self::APP_TEMPLATE);

		foreach (
			array(
				"default-src 'none'",
				"base-uri 'none'",
				"connect-src 'self'",
				"frame-ancestors 'none'",
				"object-src 'none'",
				"'strict-dynamic'",
			) as $directive
		) {
			self::assertStringContainsString($directive, $service);
		}
		self::assertMatchesRegularExpression("/script-src[^;]*nonce-/", $service);
		self::assertStringNotContainsString("'unsafe-inline'", $service);
		self::assertStringNotContainsString("'unsafe-eval'", $service);

		self::assertStringContainsString('Participant_Web_App::csp_nonce()', $template);
		self::assertMatchesRegularExpression('/<script\\b[^>]*\\bnonce=/', $template);
		self::assertMatchesRegularExpression('/<script\\b[^>]*\\btype=["\']module["\']/', $template);
		self::assertMatchesRegularExpression('/<link\\b[^>]*\\brel=["\']modulepreload["\'][^>]*\\bnonce=/', $template);
	}

	public function test_app_shell_emits_nonced_modulepreload_links_for_app_and_core(): void {
		$template = self::source(self::APP_TEMPLATE);
		self::assertSame(1, preg_match('/<head>(.*?)<\/head>/s', $template, $head));
		self::assertStringContainsString('$core_url           = Participant_Web_App::core_url();', $template);
		self::assertStringContainsString(
			'<link rel="modulepreload" nonce="<?php echo esc_attr( $nonce ); ?>" href="<?php echo esc_url( $script_url ); ?>">',
			$head[1]
		);
		self::assertStringContainsString(
			'<link rel="modulepreload" nonce="<?php echo esc_attr( $nonce ); ?>" href="<?php echo esc_url( $core_url ); ?>">',
			$head[1]
		);
	}

	public function test_service_worker_has_the_exact_app_scope_and_a_restrictive_response_policy(): void {
		$service = self::source(self::APP_SERVICE);

		self::assertStringContainsString('Service-Worker-Allowed', $service);
		self::assertStringContainsString('/clm/app/', $service);
		self::assertStringContainsString('application/javascript', $service);
		self::assertStringContainsString('RESOURCE_SERVICE_WORKER === $resource_name', $service);
		self::assertStringContainsString("default-src 'none'", $service);
		self::assertStringContainsString("connect-src 'self'", $service);
	}

	public function test_rewrite_upgrade_waits_for_wordpress_and_verifies_persisted_rules(): void {
		$installer = self::source('src/Installer.php');

		self::assertStringContainsString("REWRITE_VERSION         = '5'", $installer);
		self::assertStringContainsString("get_option( 'permalink_structure'", $installer);
		self::assertStringContainsString("did_action( 'wp_loaded' )", $installer);
		self::assertStringContainsString("add_action( 'wp_loaded'", $installer);
		self::assertStringContainsString('participant_rewrite_rules_ready()', $installer);
		self::assertStringContainsString("'^clm/app/app$'", $installer);
		self::assertStringContainsString("'^clm/app/core$'", $installer);
		self::assertStringContainsString("'^clm/app/app\\\\.js$'", $installer);
		self::assertStringContainsString("'^clm/app/core-v1\\\\.js$'", $installer);
		self::assertStringContainsString("'^clm/app/admin$'", $installer);
		self::assertStringContainsString("'^clm/app/admin-ops$'", $installer);
		self::assertStringContainsString("'^clm/connect/?$'", $installer);
		self::assertStringContainsString("'^clm/hall-rota/?$'", $installer);
		self::assertStringContainsString("delete_option( self::REWRITE_VERSION_OPTION )", $installer);
	}

	public function test_shell_is_standalone_semantic_and_contains_no_theme_or_remote_assets(): void {
		$template = self::source(self::APP_TEMPLATE);
		$script = self::source(self::APP_SCRIPT);
		$core = self::source(self::APP_CORE);
		$styles = self::source(self::APP_STYLES);
		$interface = $template . "\n" . $script . "\n" . $core;

		self::assertStringContainsString('<meta name="viewport"', $template);
		self::assertStringContainsString('viewport-fit=cover', $template);
		self::assertStringNotContainsString('user-scalable=no', $template);
		self::assertStringNotContainsString('maximum-scale=', $template);
		self::assertStringContainsString('rel="manifest"', $template);
		self::assertStringContainsString('rel="apple-touch-icon"', $template);
		self::assertStringContainsString('Participant_Web_App::script_url()', $template);
		self::assertStringContainsString('from "./core"', $script);
		self::assertStringContainsString('<main', $template);
		self::assertStringContainsString('<h1', $template);
		self::assertStringContainsString('role="status"', $template);
		self::assertStringContainsString('aria-live="polite"', $template);
		self::assertMatchesRegularExpression('/id="clm-app-message"[^>]*aria-live="polite"/', $template);
		self::assertDoesNotMatchRegularExpression('/id="clm-overview-content"[^>]*aria-live=/', $template);
		self::assertStringContainsString('id="clm-connection-recovery"', $template);
		self::assertStringContainsString('id="clm-reset-unusable-connection"', $template);
		self::assertStringContainsString('If WordPress still lists this device under Mobile App, an administrator should disconnect it there', $template);
		self::assertStringContainsString('matchesConnectionRecoveryCandidate', $script);
		$templateWithoutComments = self::withoutPhpComments($template);
		self::assertStringNotContainsString('wp_head(', $templateWithoutComments);
		self::assertStringNotContainsString('wp_footer(', $templateWithoutComments);
		self::assertStringNotContainsString('<iframe', strtolower($template));

		self::assertDoesNotMatchRegularExpression('/<(?:script|link)\\b[^>]+(?:src|href)=["\'](?:https?:)?\\/\\//i', $template);
		self::assertDoesNotMatchRegularExpression('/@import\\b|url\\(\\s*["\']?https?:/i', $styles);
		self::assertDoesNotMatchRegularExpression('/\\b(?:fetch|import)\\s*\\(\\s*["\']https?:/i', $script);
		self::assertDoesNotMatchRegularExpression('/\\b(?:fetch|import)\\s*\\(\\s*["\']https?:/i', $core);

		self::assertMatchesRegularExpression('/\\b(?:My|Your) assignments\\b/i', $interface);
	}

	public function test_foundation_copy_and_client_remain_participant_only(): void {
		$interface = self::source(self::APP_TEMPLATE) . "\n" . self::source(self::APP_SCRIPT);

		foreach (
			array(
				'Administrator quick changes',
				'Pair an administrator',
				'Change assignment',
				'assignment-slots',
				'/candidates',
				'schedule:swap',
				'service-schedule:swap',
				'public-talks:swap',
			) as $admin_surface
		) {
			self::assertStringNotContainsString($admin_surface, $interface);
		}
	}

	public function test_mobile_namespace_strips_every_cors_opt_in_header_behaviorally(): void {
		$cors = array(
			'Access-Control-Allow-Origin: https://other.example',
			'Access-Control-Allow-Credentials: true',
			'Access-Control-Allow-Methods: GET, POST',
			'Access-Control-Allow-Headers: Authorization',
			'Access-Control-Expose-Headers: X-Example',
		);
		$unrelated = 'X-Unrelated-Security-Header: retained';
		$originalFilters = $GLOBALS['clm_test_filters'];
		$originalActions = $GLOBALS['clm_test_actions'];
		$originalHeaders = $GLOBALS['clm_test_sent_headers'];
		$GLOBALS['clm_test_filters'] = array();
		$GLOBALS['clm_test_actions'] = array();

		try {
			add_filter(
				'rest_pre_serve_request',
				static function (bool $served) use ($cors, $unrelated): bool {
					foreach (array_merge($cors, array($unrelated)) as $header) {
						CLM\OverseerSuite\header($header);
					}
					return $served;
				},
				10,
				4
			);
			CLM\OverseerSuite\Mobile::register();

			$registered = $GLOBALS['clm_test_filters']['rest_pre_serve_request'][99][0] ?? null;
			self::assertIsArray($registered);
			self::assertSame(4, $registered['accepted_args']);
			self::assertSame(
				array(CLM\OverseerSuite\Mobile::class, 'remove_mobile_cors_headers'),
				$registered['callback']
			);

			$GLOBALS['clm_test_sent_headers'] = array();
			$request = new WP_REST_Request('GET', '/clm-mobile/v1/me');
			self::assertTrue(
				apply_filters('rest_pre_serve_request', true, null, $request, null)
			);
			self::assertSame(array($unrelated), $GLOBALS['clm_test_sent_headers']);

			$GLOBALS['clm_test_sent_headers'] = array();
			$nonMobile = new WP_REST_Request('GET', '/wp/v2/posts');
			self::assertFalse(
				apply_filters('rest_pre_serve_request', false, null, $nonMobile, null)
			);
			self::assertSame(array_merge($cors, array($unrelated)), $GLOBALS['clm_test_sent_headers']);
		} finally {
			$GLOBALS['clm_test_filters'] = $originalFilters;
			$GLOBALS['clm_test_actions'] = $originalActions;
			$GLOBALS['clm_test_sent_headers'] = $originalHeaders;
		}
	}

	public function test_ios_install_guidance_is_explicit_and_home_screen_mode_aware(): void {
		$template = self::source(self::APP_TEMPLATE);
		$script = self::source(self::APP_SCRIPT);
		$interface = $template . "\n" . $script;

		self::assertStringContainsString('Share', $interface);
		self::assertStringContainsString('Add to Home Screen', $interface);
		self::assertStringContainsString('If Open as Web App is shown', $template);
		self::assertStringContainsString('iOS or iPadOS 16.4 or newer', $template);
		self::assertStringContainsString('Copy app address', $template);
		self::assertStringContainsString('data-android-store-url', $template);
		self::assertStringContainsString('Mobile::ANDROID_STORE_URL', $template);
		self::assertStringContainsString('display-mode: standalone', $script);
		self::assertStringContainsString('navigator.standalone', $script);
		self::assertStringContainsString('beforeinstallprompt', $script);
		self::assertStringContainsString('appinstalled', $script);
	}

	public function test_foundation_never_fakes_background_reminders_with_browser_timers(): void {
		$client = self::source(self::APP_SCRIPT);
		$worker = self::source(self::SERVICE_WORKER);
		$notificationSource = $client . "\n" . $worker;

		self::assertStringNotContainsString('periodicSync', $notificationSource);
		self::assertStringNotContainsString('setInterval(', $notificationSource);

		if (str_contains($notificationSource, 'addEventListener("push"') || str_contains($notificationSource, "addEventListener('push'")) {
			self::assertStringContainsString('showNotification(', $worker);
		}
	}

	public function test_refresh_rotation_is_bounded_and_committed_only_by_its_owner(): void {
		$client = self::source(self::APP_SCRIPT);

		self::assertStringContainsString('refreshRequestTimeoutMilliseconds', $client);
		self::assertStringContainsString('new AbortController()', $client);
		self::assertStringContainsString('controller.signal', $client);
		self::assertStringContainsString('settleRefreshClaim(', $client);
		self::assertStringContainsString('settleRefreshFailure({', $client);
		self::assertStringContainsString('ownsRefreshJournal(', $client);
		self::assertStringContainsString('validateSession(await responseJson(response, 200), session.deviceId)', $client);
		self::assertStringNotContainsString('await writeConnection(updated)', $client);
	}

	public function test_pairing_is_bounded_and_committed_only_by_its_enrollment_owner(): void {
		$client = self::source(self::APP_SCRIPT);

		self::assertStringContainsString('enrollmentRequestTimeoutMilliseconds', $client);
		self::assertStringContainsString('claimEnrollment(', $client);
		self::assertStringContainsString('settleEnrollmentClaim(', $client);
		self::assertStringContainsString('ownsEnrollmentJournal(', $client);
		self::assertStringContainsString('ownsConnectedRecord(', $client);
		self::assertStringContainsString('enrollmentOwner: owner', $client);
		self::assertStringContainsString('connectionOwner: owner', $client);
		self::assertStringContainsString('signal: controller.signal', $client);
		self::assertStringContainsString('validateSession(await responseJson(response, 201))', $client);
		self::assertStringContainsString('validateSession(await decryptSession(verified)', $client);
		self::assertStringContainsString('responseJson(cleanupResponse, 200)', $client);
		self::assertStringContainsString('isDefinitivePairingRejection(', $client);
		self::assertStringNotContainsString('await writeConnection(stored)', $client);
		self::assertStringNotContainsString('await deleteConnection().catch(() => {})', $client);
	}

	public function test_disconnect_journals_before_dispatch_and_clears_only_its_exact_recovery_barrier(): void {
		$client = self::source(self::APP_SCRIPT);

		self::assertStringContainsString('const recovery = recoveryRecord("disconnect")', $client);
		self::assertStringContainsString('replaceConnectedWithRecovery(original, recovery)', $client);
		self::assertStringContainsString('validateDisconnectConfirmation(await responseJson(response, 200))', $client);
		self::assertStringContainsString('deleteConnectionRecoveryCandidate(recovery)', $client);
		self::assertStringContainsString('matchesConnectionRecoveryCandidate(request.result, candidate)', $client);
		self::assertLessThan(
			strpos($client, 'const response = await signedFetch(', strpos($client, 'async function disconnect(')),
			strpos($client, 'replaceConnectedWithRecovery(original, recovery)', strpos($client, 'async function disconnect(')),
			'The durable disconnect recovery barrier must be committed before network dispatch.'
		);
		self::assertStringNotContainsString('participantDisconnectOutcome(', $client);
	}

	public function test_assignment_reads_are_bound_to_one_device_until_render(): void {
		$client = self::source(self::APP_SCRIPT);

		// Each read is bound to the device, and gives up on a silent network so the saved copy can show.
		self::assertStringContainsString('authenticatedJson("GET", "me", {}, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS)', $client);
		self::assertStringContainsString('authenticatedJson("GET", "assignments", query, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS)', $client);
		self::assertStringContainsString('const verifiedConnection = await usableConnection()', $client);
		self::assertStringContainsString('verifiedConnection.deviceId !== connection.deviceId', $client);
		self::assertStringContainsString('const verifiedProfile = validateProfile(profile, connection.deviceId)', $client);
		self::assertStringContainsString('const verifiedOverview = parseAssignmentOverview(response)', $client);
	}

	public function test_territory_tools_show_only_once_wordpress_confirms_a_territory_servant(): void {
		$template = self::source(self::APP_TEMPLATE);
		$client = self::source(self::APP_SCRIPT);

		// Hidden in the page itself, so nothing shows before the signed answer arrives.
		self::assertMatchesRegularExpression('/<button id="clm-territories-nav" type="button" data-clm-view="territories" aria-current="false" hidden>/', $template);
		self::assertStringContainsString('<div id="clm-territories-content" class="clm-territories" hidden></div>', $template);
		// Older plugins have no territory-servant route; the overview still loads.
		// Only that 404, a "not a servant" answer or a refused servant request
		// removes the tools; any other failure keeps the last list and says so.
		self::assertStringContainsString('authenticatedJson("GET", "territory-servant", {}, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS).then(', $client);
		self::assertStringContainsString('const routeMissing = error.status === 404;', $client);
		self::assertStringContainsString('The territory tools could not be refreshed, so they show the last list.', $client);
		// WordPress sends clm_territory_servant_required; the contract names it without the prefix.
		self::assertStringContainsString('serverErrorCode(error) === "territory_servant_required"', $client);
		self::assertStringContainsString('if (routeMissing || isNotTerritoryServant(error)) {', $client);
		self::assertStringContainsString('This device can no longer manage territories.', $client);
		self::assertStringNotContainsString('window.prompt', $client);
	}

	/** The read-only Schedule tab (since plugin 0.1.221) sits after Overview, with its own container. */
	public function test_schedule_tab_follows_overview_and_loads_on_its_own(): void {
		$template = self::source(self::APP_TEMPLATE);
		$client = self::source(self::APP_SCRIPT);
		$admin = self::source('assets/admin-web-app.mjs');

		self::assertSame(1, preg_match('/NAV_ICON_PATHS = \{.*?\n\t\};/s', $admin, $icons));
		self::assertSame(1, preg_match('/\tschedule: "([^"]+)",/', $icons[0], $schedule_icon));
		self::assertMatchesRegularExpression(
			'/<button type="button" data-clm-view="overview" aria-current="page">.*?<\/button>\s*<\?php \/\/ [^\n]*\?>\s*<button id="clm-schedule-nav" type="button" data-clm-view="schedule" aria-current="false">\s*<svg class="clm-bottom-nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="' . preg_quote($schedule_icon[1], '/') . '"\/><\/svg>\s*<span class="clm-bottom-nav-label"><\?php esc_html_e\( \'Schedule\', \'clm-overseer-suite\' \); \?><\/span>/s',
			$template
		);
		self::assertStringContainsString("<div id=\"clm-overview-content\"></div>\n\t\t\t<div id=\"clm-schedule-content\" hidden></div>", $template);
		// One signed read, when the tab opens; never among the Overview's reads.
		self::assertSame(1, substr_count($client, 'authenticatedJson("GET", "schedule", query, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS)'));
		// The Overview waits for four reads, sent together.
		self::assertSame(1, preg_match('/\tprofileRead = (authenticatedJson.*?const \[profile, answer, messages, hallDuties\] = await Promise\.all\(\[\n\t\t\t\tprofileRead,.*?)\n\t\t\t\]\);(.*)/s', $client, $overview_reads));
		self::assertSame(4, preg_match_all('/authenticatedJson\("GET", "[^"]+"|\bask\w+\(/', $overview_reads[1], $reads));
		self::assertSame(array('authenticatedJson("GET", "me"', 'authenticatedJson("GET", "assignments"', 'askMessages(', 'askHallDuties('), $reads[0]);
		// These two are asked for elsewhere too, so each has a function that counts its reads as they are sent.
		foreach (array('askMessages' => 'messages', 'askHallDuties' => 'hall-duties') as $ask => $route) {
			self::assertSame(1, preg_match('/function ' . $ask . '\(deviceId\) \{(.*?)\n\t\}/s', $client, $asked));
			self::assertSame(1, preg_match_all('/authenticatedJson\("GET", "([^"]+)"/', $asked[1], $routes));
			self::assertSame(array($route), $routes[1]);
		}
		// The inbox (finding 444-8) and the territories are read on their own once these have
		// answered and the Overview is drawn.
		$drawn = strpos($overview_reads[2], 'redrawOverviewKeepingFocus();');
		$territories = strpos($overview_reads[2], 'refreshTerritoriesInBackground(verifiedConnection, ');
		$inbox = strpos($overview_reads[2], 'loadInbox({ quiet: true, expectedDeviceId: connection.deviceId })');
		self::assertIsInt($drawn);
		self::assertIsInt($territories);
		self::assertIsInt($inbox);
		self::assertGreaterThan($drawn, $territories);
		self::assertGreaterThan($drawn, $inbox);
		// The two territory reads are sent together there: both before anything is waited for.
		self::assertSame(1, preg_match('/async function refreshTerritoriesInBackground\((.*?)\n\t}\n/s', $client, $territory_reads));
		$before_waiting = (string) strstr($territory_reads[1], 'await ', true);
		self::assertSame(2, preg_match_all('/authenticatedJson\("GET", "([^"]+)"/', $territory_reads[1]));
		self::assertSame(2, preg_match_all('/authenticatedJson\("GET", "([^"]+)"/', $before_waiting, $routes), 'Neither territory read waits for the other.');
		self::assertSame(array('territory-servant', 'my-territories'), $routes[1]);
		self::assertStringContainsString('if (activeView === "schedule") loadSchedule()', $client);
		self::assertStringContainsString('saveOfflineSnapshot(verifiedConnection, "schedule", offlineScheduleCopy(response))', $client);
	}

	/** The settings gear is one standard path, the same on the participant's and the administrator's More. */
	public function test_settings_gear_icon_is_the_standard_gear_in_both_apps(): void {
		$gear = 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z';
		$participant = self::source('assets/participant-web-app.mjs');
		$admin = self::source('assets/admin-web-app.mjs');

		self::assertSame(1, preg_match('/\n\t\tsettings: "([^"]+)",\n/', $participant, $participant_gear));
		self::assertSame(1, preg_match('/\n\t\tsettings: "([^"]+)",\n/', $admin, $admin_gear));
		self::assertSame($gear, $participant_gear[1]);
		self::assertSame($gear, $admin_gear[1]);
		self::assertSame($participant_gear[1], $admin_gear[1]);
	}

	public function test_manifest_is_a_stable_secret_free_standalone_app_contract(): void {
		$manifest = self::source(self::MANIFEST_TEMPLATE);

		self::assertStringContainsString("'id'", $manifest);
		self::assertStringContainsString("'start_url'", $manifest);
		self::assertStringContainsString("'scope'", $manifest);
		self::assertStringContainsString("'display'", $manifest);
		self::assertStringContainsString("'standalone'", $manifest);
		self::assertStringContainsString("'icons'", $manifest);
		self::assertStringContainsString("'sizes'", $manifest);
		self::assertStringContainsString("'type'", $manifest);
		self::assertStringContainsString('Participant_Web_App::app_url()', $manifest);
		self::assertStringContainsString('Participant_Web_App::asset_url(', $manifest);
		self::assertStringContainsString("'Congregation Assistant'", $manifest);
		self::assertStringContainsString("'Cong. Assistant'", $manifest);

		foreach (array('pairingCode', 'accessToken', 'refreshToken', '?token=', '?code=') as $secret) {
			self::assertStringNotContainsString($secret, $manifest);
		}
	}

	public function test_service_worker_caches_only_static_shell_and_never_api_data(): void {
		$worker = self::source(self::SERVICE_WORKER);

		self::assertStringContainsString('clm-app-shell-v1', $worker);
		self::assertMatchesRegularExpression('/addEventListener\\(\\s*["\']install["\']/', $worker);
		self::assertMatchesRegularExpression('/addEventListener\\(\\s*["\']activate["\']/', $worker);
		self::assertMatchesRegularExpression('/addEventListener\\(\\s*["\']fetch["\']/', $worker);
		self::assertMatchesRegularExpression('/addEventListener\\(\\s*["\']push["\']/', $worker);
		self::assertMatchesRegularExpression('/addEventListener\\(\\s*["\']notificationclick["\']/', $worker);
		self::assertStringContainsString('showNotification(', $worker);
		self::assertStringContainsString('"/clm-mobile/"', $worker);
		self::assertStringContainsString('"/wp-json/"', $worker);
		self::assertStringContainsString('"/wp-admin/"', $worker);
		self::assertStringContainsString('response.type === "basic"', $worker);
		self::assertStringNotContainsString('indexedDB', $worker);
		self::assertStringNotContainsString('localStorage', $worker);
		self::assertStringNotContainsString('sessionStorage', $worker);
		self::assertDoesNotMatchRegularExpression('/["\']https?:\\/\\//i', $worker);
	}

	public function test_accessibility_css_keeps_older_adult_sizing_and_system_appearance(): void {
		$styles = self::source(self::APP_STYLES);

		self::assertMatchesRegularExpression('/:root\\s*\\{[^}]*font-size:\\s*112\\.5%\\s*;/s', $styles);
		self::assertDoesNotMatchRegularExpression('/html\\s*\\{[^}]*min-width\\s*:/s', $styles);
		self::assertMatchesRegularExpression('/button[^\\{]*\\{[^}]*min-height:\\s*52px\\s*;/s', $styles);
		self::assertStringContainsString('font: inherit', $styles);
		self::assertStringContainsString(':focus-visible', $styles);
		self::assertStringContainsString('prefers-color-scheme: dark', $styles);
		self::assertStringContainsString('prefers-reduced-motion: reduce', $styles);
		self::assertStringContainsString('forced-colors: active', $styles);
		self::assertStringContainsString('.clm-bottom-nav', $styles);
		self::assertStringContainsString('.clm-ops-dialog-overlay', $styles);
		self::assertStringContainsString('.clm-admin-dialog', $styles);
		self::assertStringContainsString('env(safe-area-inset-bottom)', $styles);
		self::assertStringContainsString('data-text-scale="extra_large"', $styles);
		self::assertStringContainsString('.clm-offline-banner', $styles);
		self::assertMatchesRegularExpression('/\n\.clm-offline-banner--hero \{\s+width: fit-content;\s+margin: 0 auto /', $styles, 'one slim line, in the middle');
		self::assertStringContainsString('.clm-storage-toggle', $styles);
	}

	/** The code box suits a 12-character code typed on an iPhone, and pasting is left to the iPhone. */
	public function test_pairing_code_box_is_easy_to_type_on_an_iphone(): void {
		$template = self::source(self::APP_TEMPLATE);
		$styles   = self::source(self::APP_STYLES);
		$app      = self::source('assets/participant-web-app.mjs');

		self::assertSame(1, preg_match('/<input\s+id="clm-pairing-code"(.*?)>/s', $template, $input));
		foreach (array('autocapitalize="characters"', 'autocorrect="off"', 'spellcheck="false"', 'autocomplete="one-time-code"', 'maxlength="1000"', 'required') as $attribute) {
			self::assertStringContainsString($attribute, $input[1]);
		}
		// No Paste button: iOS answers one with a Paste button of its own. The help says how to paste.
		self::assertStringNotContainsString('clm-pairing-paste', $template);
		self::assertStringContainsString('To paste a copied code or link, press and hold in the box, then tap Paste.', $template);
		// Never under 16px, so iOS does not zoom into the box.
		self::assertStringContainsString("#clm-pairing-code {\n  font-family: ui-monospace", $styles);
		self::assertStringContainsString('font-size: max(20px, 1.25rem);', $styles);
		// The page never reads the clipboard itself, which is what makes iOS ask.
		self::assertStringNotContainsString('.readText(', $app);
	}

	/** The administrator's own week shows a few rows, with the publisher app's "See all" and its key. */
	public function test_see_all_of_the_own_week_is_remembered_in_the_administrator_shell(): void {
		$source = self::source('assets/admin-web-app.mjs');
		self::assertStringContainsString('const OVERVIEW_COMING_UP_OPEN_KEY = "clm-app-overview-later-open";', $source);
		self::assertStringContainsString('state.ownWeekOpen ? "Show less" : "See all"', $source);
		self::assertStringNotContainsString('clm-later-toggle', $source);
	}

	/** The service worker can give this stylesheet together with an older saved script: what only that one draws keeps its look. */
	public function test_the_stylesheet_keeps_what_an_older_saved_script_still_draws(): void {
		$styles = self::source(self::APP_STYLES);
		foreach (array(
			'clm-glance-next'     => '.clm-glance-next {',
			'clm-later-toggle'    => '.clm-section-title .clm-later-toggle {',
			'clm-assignment-show' => '.clm-assignment-show {',
			'clm-public-talk'     => '.clm-public-talk {',
			'clm-pairing-paste'   => ".clm-app-form .clm-pairing-paste {\n  display: none;",
			'clm-meeting-filled'  => '.clm-meeting-filled,',
			'clm-meeting-bar'     => '.clm-meeting-bar {',
		) as $class => $rule) {
			self::assertStringContainsString("\n" . $rule, $styles, $class);
			foreach (array('admin-web-app.mjs', 'admin-web-ops.mjs', 'participant-web-app.mjs', 'participant-web-core-v1.mjs') as $script) {
				self::assertDoesNotMatchRegularExpression('/["\'\s]' . $class . '["\'\s]/', self::source('assets/' . $script), $class);
			}
		}
		self::assertStringContainsString("\n.clm-later-toggle::after {", $styles);
		self::assertStringContainsString("\n.clm-later-toggle[aria-expanded=\"true\"]::after {", $styles);
	}

	/** "See all" of Coming up is kept under the key Later had, so the choice made there holds. */
	public function test_see_all_of_coming_up_is_remembered_as_later_was(): void {
		$source = self::source('assets/participant-web-app.mjs');
		self::assertStringContainsString('const OVERVIEW_COMING_UP_OPEN_KEY = "clm-app-overview-later-open";', $source);
		self::assertStringContainsString('comingUpOpen ? "Show less" : "See all"', $source);
		self::assertStringNotContainsString('clm-later-toggle', $source);
	}

	public function test_wordpress_pairing_steps_name_the_home_screen_icon_as_the_manifest_does(): void {
		$manifest = self::source(self::MANIFEST_TEMPLATE);
		$console  = self::source('assets/admin-app.js');

		self::assertMatchesRegularExpression("/'short_name'\\s*=>\\s*__\\(\\s*'Cong\\. Assistant'/", $manifest);
		self::assertStringContainsString('Open Cong. Assistant from the Home Screen and type the 12-character connection code (capitals and dashes don’t matter). Or copy it, press and hold in the code box and tap Paste.', $console);
		self::assertStringContainsString('Open Cong. Assistant from the Home Screen, then return here and create the code.', $console);
		// The icon's old name. "My Assignments" alone still names a linked administrator's Overview.
		self::assertStringNotContainsString('Open My Assignments', $console);
	}

	public function test_connected_shell_hides_the_pairing_card(): void {
		$styles = self::source(self::APP_STYLES);

		// An administrator connection leaves the card unhidden, so the connected shell hides it.
		self::assertMatchesRegularExpression(
			'/\\.clm-app-shell--connected #clm-pairing-panel\\s*\\{\\s*display:\\s*none;\\s*\\}/',
			$styles
		);
		self::assertStringContainsString('id="clm-pairing-panel"', self::source(self::APP_TEMPLATE));
	}

	public function test_standalone_display_mode_hides_the_install_card_before_scripts_run(): void {
		$styles = self::source(self::APP_STYLES);

		self::assertMatchesRegularExpression(
			'/@media\\s*\\(display-mode:\\s*standalone\\)\\s*\\{\\s*#clm-install-panel\\s*\\{\\s*display:\\s*none;\\s*\\}\\s*\\}/',
			$styles
		);
		self::assertStringContainsString('id="clm-install-panel"', self::source(self::APP_TEMPLATE));
	}

	public function test_fields_stay_at_16px_or_more_at_the_small_text_size(): void {
		$styles = self::source(self::APP_STYLES);

		// "Small" takes the page under 16px on a 16px default, where iOS Safari zooms in on a focused field.
		self::assertMatchesRegularExpression('/:root\\s*\\{[^}]*font-size:\\s*112\\.5%;/s', $styles);
		self::assertMatchesRegularExpression('/:root\\[data-text-scale="small"\\]\\s*\\{\\s*font-size:\\s*95\\.625%;/', $styles);
		self::assertMatchesRegularExpression('/:root\\[data-text-scale="default"\\]\\s*\\{\\s*font-size:\\s*112\\.5%;/', $styles);
		self::assertMatchesRegularExpression('/:root\\[data-text-scale="large"\\]\\s*\\{\\s*font-size:\\s*129\\.375%;/', $styles);
		self::assertMatchesRegularExpression('/:root\\[data-text-scale="extra_large"\\]\\s*\\{\\s*font-size:\\s*146\\.25%;/', $styles);
		self::assertDoesNotMatchRegularExpression('/:root(?:\\[data-text-scale="[^"]+"\\])?\\s*\\{[^}]*font-size:\\s*[0-9.]+px\\s*;/s', $styles);
		foreach (
			array(
				'.clm-app-form select',
				'.clm-report-form textarea',
				'.clm-hall-plan-choice select',
				'.clm-territories input',
				'.clm-ops-graph-toolbar select',
				'.clm-admin-dialog textarea',
			) as $selector
		) {
			self::assertMatchesRegularExpression(
				'/' . preg_quote($selector, '/') . '\\s*\\{[^}]*font-size:\\s*max\\(16px, 1rem\\);/',
				$styles,
				$selector
			);
		}
	}

	public function test_bottom_bar_labels_wrap_instead_of_being_cut_off(): void {
		$styles = self::source(self::APP_STYLES);

		self::assertSame(1, preg_match('/\\.clm-bottom-nav-label\\s*\\{([^}]*)\\}/', $styles, $label));
		self::assertStringContainsString('-webkit-line-clamp: 2;', $label[1]);
		self::assertStringContainsString('white-space: normal;', $label[1]);
		self::assertStringNotContainsString('nowrap', $label[1]);
		self::assertStringNotContainsString('ellipsis', $label[1]);
		// Five labels share a phone's width, so they grow no further than the Default size.
		self::assertMatchesRegularExpression(
			'/\\.clm-app-nav\\.clm-bottom-nav button\\s*\\{[^}]*font-size:\\s*min\\(0\\.72rem, 13px\\);/',
			$styles
		);
	}

	public function test_five_button_bars_pack_tighter_so_every_label_fits_on_one_line(): void {
		$styles = self::source(self::APP_STYLES);
		$five   = '.clm-app-nav.clm-bottom-nav:has(> button:not([hidden]) ~ button:not([hidden]) ~ button:not([hidden]) ~ button:not([hidden]) ~ button:not([hidden]))';

		// Whoever has territories sees all five: Overview, Schedule, Service, Maps and More. The
		// sizes are from when Maps was "Territories", which broke mid-word at 375pt without them
		// (measured in Chrome), and every label at 320pt.
		self::assertSame(1, preg_match('/' . preg_quote($five, '/') . '\\s*\\{([^}]*)\\}/', $styles, $bar));
		self::assertStringContainsString('gap: 0.1rem;', $bar[1]);
		self::assertStringContainsString('padding-inline: max(0.2rem, env(safe-area-inset-left)) max(0.2rem, env(safe-area-inset-right));', $bar[1]);
		self::assertSame(1, preg_match('/' . preg_quote($five . ' button', '/') . '\\s*\\{([^}]*)\\}/', $styles, $button));
		self::assertStringContainsString('font-size: clamp(10.5px, 0.62rem, 11px);', $button[1]);
		self::assertStringContainsString('padding-inline: 0.05rem;', $button[1]);
		self::assertStringContainsString('letter-spacing: -0.01em;', $button[1]);

		// Never six: everything else is in More, and the Inbox is the bell in the top bar.
		self::assertStringNotContainsString('font-size: 10px;', $styles);

		$template = self::source('templates/participant-web-app.php');
		self::assertSame(1, preg_match('/<nav class="clm-app-nav clm-bottom-nav"[^>]*>(.*?)<\/nav>/s', $template, $nav));
		self::assertSame(5, preg_match_all('/<button [^>]*data-clm-view="([^"]+)"/', $nav[1], $views));
		self::assertSame(array('overview', 'schedule', 'report', 'territories', 'more'), $views[1]);
		self::assertSame(1, preg_match('/<section id="clm-connected-panel".*?<header class="clm-topbar">(.*?)<\/header>/s', $template, $topbar));
		self::assertStringContainsString('data-clm-view="inbox"', $topbar[1]);
		// Public witnessing is only ever under More: a button of its own could make six.
		self::assertStringNotContainsString('data-clm-view="public-witnessing"', $template);
		self::assertStringContainsString('id="clm-public-witnessing-content"', $template);
	}

	public function test_dialogs_sit_in_a_backdrop_that_fills_the_screen(): void {
		$styles = self::source(self::APP_STYLES);

		self::assertSame(1, preg_match('/\\.clm-ops-dialog-overlay\\s*\\{([^}]*)\\}/', $styles, $overlay));
		self::assertStringContainsString('position: fixed;', $overlay[1]);
		self::assertStringContainsString('inset: 0;', $overlay[1]);
		// The backdrop does not scroll, so it cannot hold a scroll: the page is locked while a dialog is open.
		self::assertStringNotContainsString('overscroll-behavior', $overlay[1]);
		self::assertMatchesRegularExpression('/html\\.clm-dialog-open\\s*\\{\\s*overflow:\\s*hidden;\\s*\\}/', $styles);
		// The dialog is what scrolls, so it is what keeps a scroll from passing to the page.
		self::assertSame(1, preg_match('/\\.clm-ops-dialog,\\s*\\.clm-admin-dialog\\s*\\{([^}]*overflow-y: auto;[^}]*)\\}/', $styles, $dialog));
		self::assertStringContainsString('overscroll-behavior: contain;', $dialog[1]);
		foreach (array('assets/admin-web-app.mjs', 'assets/admin-web-ops.mjs') as $script) {
			self::assertMatchesRegularExpression(
				'/document\\.documentElement\\.classList\\.toggle\\(["\']clm-dialog-open["\']/',
				self::source($script)
			);
		}
		// A shadow drawn around the dialog dims the page but lets taps through to it.
		self::assertStringNotContainsString('100vmax', $styles);
		self::assertStringContainsString('element("div", "clm-ops-dialog-overlay")', self::source('assets/admin-web-app.mjs'));
	}

	public function test_connected_shells_apply_scroll_padding_and_scroll_margin_tokens_for_focus_visibility(): void {
		$styles = self::source(self::APP_STYLES);

		self::assertSame(1, preg_match('/:root\\s*\\{([^}]*)\\}/', $styles, $root));
		self::assertStringContainsString('--clm-topbar-offset:', $root[1]);
		self::assertStringContainsString('--clm-bottom-nav-offset:', $root[1]);
		self::assertMatchesRegularExpression('/--clm-topbar-offset:\\s*calc\\([^;]*52px[^;]*0\\.4rem[^;]*env\\(safe-area-inset-top\\)[^;]*\\);/', $root[1]);
		self::assertMatchesRegularExpression('/--clm-bottom-nav-offset:\\s*calc\\([^;]*52px[^;]*0\\.4rem[^;]*env\\(safe-area-inset-bottom\\)[^;]*\\);/', $root[1]);

		// Unconnected install and pairing views stay free of connected-bar scroll offsets.
		self::assertSame(1, preg_match('/^html\\s*\\{([^}]*)\\}/m', $styles, $baseHtml));
		self::assertStringNotContainsString('scroll-padding', $baseHtml[1]);

		self::assertSame(1, preg_match('/html:has\\(\\.clm-app-shell--connected\\)\\s*\\{([^}]*)\\}/', $styles, $connectedHtml));
		self::assertStringContainsString('scroll-padding-top: var(--clm-topbar-offset);', $connectedHtml[1]);
		self::assertStringContainsString('scroll-padding-bottom: var(--clm-bottom-nav-offset);', $connectedHtml[1]);

		// A toast shows for a few seconds: it must never change the page's length or its scroll padding.
		self::assertStringNotContainsString('--clm-toast-offset', $styles);
		self::assertDoesNotMatchRegularExpression('/:has\\([^{]*clm-admin-toast[^{]*\\{[^}]*(?:padding|margin)/', $styles);

		// Sticky save bar scroll padding applies only when visible, and stacks with a visible toast.
		self::assertDoesNotMatchRegularExpression('/html:has\\(\\.clm-ops-sticky-bar\\)\\s*\\{/', $styles);
		self::assertMatchesRegularExpression(
			'/html:has\\(\\.clm-ops-sticky-bar:not\\(\\[hidden\\]\\)\\)\\s*\\{\\s*scroll-padding-bottom:\\s*calc\\(var\\(--clm-bottom-nav-offset\\)\\s*\\+\\s*8rem\\);\\s*\\}/',
			$styles
		);
		self::assertSame(
			1,
			preg_match(
				'/html:has\\(\\.clm-app-shell--connected\\s*>\\s*\\.clm-app-toast:not\\(\\[hidden\\]\\)\\)\\s*\\{\\s*scroll-padding-bottom:\\s*calc\\(var\\(--clm-bottom-nav-offset\\)\\s*\\+\\s*6rem\\);\\s*\\}/',
				$styles,
				$toastOnlyScrollPadding,
				PREG_OFFSET_CAPTURE
			)
		);
		self::assertSame(
			1,
			preg_match(
				'/html:has\\(\\.clm-ops-sticky-bar:not\\(\\[hidden\\]\\)\\):has\\(\\.clm-app-shell--connected\\s*>\\s*\\.clm-app-toast:not\\(\\[hidden\\]\\)\\)\\s*\\{\\s*scroll-padding-bottom:\\s*calc\\(var\\(--clm-bottom-nav-offset\\)\\s*\\+\\s*([0-9]+(?:\\.[0-9]+)?)rem\\);\\s*\\}/',
				$styles,
				$combinedScrollPadding,
				PREG_OFFSET_CAPTURE
			)
		);
		self::assertGreaterThan($toastOnlyScrollPadding[0][1], $combinedScrollPadding[0][1]);
		self::assertGreaterThanOrEqual(14.0, (float) $combinedScrollPadding[1][0]);

		self::assertSame(1, preg_match('/\\.clm-app-shell--connected\\s*\\{([^}]*)\\}/', $styles, $connectedShell));
		self::assertStringContainsString('padding-bottom: var(--clm-bottom-nav-offset);', $connectedShell[1]);

		self::assertMatchesRegularExpression(
			'/#clm-connected-panel :is\\(a, button, input, select, textarea, summary, \\[tabindex\\]\\),\\s*#clm-admin-panel :is\\(a, button, input, select, textarea, summary, \\[tabindex\\]\\)\\s*\\{[^}]*scroll-margin-block:\\s*0\\.4rem;/',
			$styles
		);

		// The sticky top bar's own buttons sit inside the scroll padding: cancel it for them so that
		// moving to one with Tab does not scroll the page. The rule must come after the general one.
		$topbarRule = '#clm-connected-panel .clm-topbar :is(a, button, [tabindex]),' . "\n"
			. '#clm-admin-panel .clm-topbar :is(a, button, [tabindex]) {' . "\n"
			. '  scroll-margin-top: calc(-1 * var(--clm-topbar-offset));' . "\n"
			. '}';
		$topbarAt = strpos($styles, $topbarRule);
		self::assertIsInt($topbarAt);
		self::assertGreaterThan(strpos($styles, 'scroll-margin-block: 0.4rem;'), $topbarAt);
		self::assertMatchesRegularExpression('/^\\.clm-topbar\\s*\\{[^}]*position:\\s*sticky;/m', $styles);
	}

	public function test_all_declared_app_assets_exist_and_the_icon_is_inert_svg(): void {
		foreach (
			array(
				self::APP_SERVICE,
				self::APP_TEMPLATE,
				self::MANIFEST_TEMPLATE,
				self::APP_SCRIPT,
				self::APP_CORE,
				self::APP_STYLES,
				self::SERVICE_WORKER,
				self::APP_ICON,
				self::APP_ICON_180,
				self::APP_ICON_192,
				self::APP_ICON_512,
			) as $asset
		) {
			self::assertFileIsReadable(self::path($asset));
		}

		$icon = self::source(self::APP_ICON);
		self::assertStringContainsString('<svg', $icon);
		self::assertStringNotContainsString('<script', strtolower($icon));
		self::assertStringNotContainsString('<foreignobject', strtolower($icon));
		self::assertDoesNotMatchRegularExpression('/\\b(?:href|xlink:href|on[a-z]+)\\s*=/i', $icon);
	}

	public function test_connected_topbar_titles_use_h1_and_scope_hero_typography(): void {
		$template = self::source(self::APP_TEMPLATE);
		$styles   = self::source(self::APP_STYLES);

		self::assertMatchesRegularExpression('/<header class="clm-app-header">.*?<h1>.*?<\\/h1>.*?<\\/header>/s', $template);
		self::assertMatchesRegularExpression('/<section id="clm-connected-panel"[^\\n]*\\bhidden\\b[^\\n]*>/', $template);
		self::assertMatchesRegularExpression('/<section id="clm-admin-panel"[^\\n]*\\bhidden\\b[^\\n]*>/', $template);
		self::assertMatchesRegularExpression('/<h1 id="clm-participant-title" class="clm-topbar-title">/', $template);
		self::assertMatchesRegularExpression('/<h1 id="clm-admin-title" class="clm-topbar-title">/', $template);
		self::assertDoesNotMatchRegularExpression('/<h2[^>]*id="clm-(?:participant|admin)-title"/', $template);

		self::assertMatchesRegularExpression('/\\.clm-app-shell--connected \\.clm-app-header\\s*\\{\\s*display:\\s*none;\\s*\\}/', $styles);
		self::assertMatchesRegularExpression('/\\.clm-app-header h1\\s*\\{[^}]*letter-spacing:\\s*-0\\.025em;/s', $styles);
		self::assertDoesNotMatchRegularExpression('/^h1\\s*\\{/m', $styles);
		self::assertMatchesRegularExpression('/\\.clm-topbar-title\\s*\\{[^}]*font-size:\\s*1\\.2rem;[^}]*line-height:\\s*1\\.25;[^}]*letter-spacing:\\s*normal;/s', $styles);
	}

	public function test_skip_link_label_and_post_header_targets_bypass_topbars(): void {
		$template = self::source(self::APP_TEMPLATE);

		self::assertStringContainsString(
			'<a class="clm-app-skip-link" href="#clm-participant-content"><?php esc_html_e( \'Skip to main content\', \'clm-overseer-suite\' ); ?></a>',
			$template
		);
		self::assertStringNotContainsString('Skip to assignments', $template);
		self::assertDoesNotMatchRegularExpression('/<main\b[^>]*id="clm-participant-content"/', $template);

		$appHeaderEnd      = strpos($template, '</header>');
		$disconnectedMain  = strpos($template, '<div id="clm-participant-content">');
		$connectedPanelPos = strpos($template, '<section id="clm-connected-panel"');
		$adminPanelPos     = strpos($template, '<section id="clm-admin-panel"');
		$toastPos          = strpos($template, '<div id="clm-app-toast"');

		self::assertIsInt($appHeaderEnd);
		self::assertIsInt($disconnectedMain);
		self::assertIsInt($connectedPanelPos);
		self::assertIsInt($adminPanelPos);
		self::assertIsInt($toastPos);

		self::assertGreaterThan($appHeaderEnd, $disconnectedMain);
		self::assertLessThan($connectedPanelPos, $disconnectedMain);

		$connectedSection = substr($template, $connectedPanelPos, $adminPanelPos - $connectedPanelPos);
		$connectedTopbarEnd = strpos($connectedSection, '</header>');
		$participantMainPos = strpos($connectedSection, '<div id="clm-participant-main">');
		$participantNavPos  = strpos($connectedSection, '<nav class="clm-app-nav clm-bottom-nav"');
		self::assertIsInt($connectedTopbarEnd);
		self::assertIsInt($participantMainPos);
		self::assertIsInt($participantNavPos);
		self::assertGreaterThan($connectedTopbarEnd, $participantMainPos);
		self::assertLessThan($participantNavPos, $participantMainPos);

		$adminSection     = substr($template, $adminPanelPos, $toastPos - $adminPanelPos);
		$adminTopbarEnd   = strpos($adminSection, '</header>');
		$adminMainPos     = strpos($adminSection, '<div id="clm-admin-main">');
		$adminNavPos      = strpos($adminSection, '<nav id="clm-admin-nav"');
		self::assertIsInt($adminTopbarEnd);
		self::assertIsInt($adminMainPos);
		self::assertIsInt($adminNavPos);
		self::assertGreaterThan($adminTopbarEnd, $adminMainPos);
		self::assertLessThan($adminNavPos, $adminMainPos);
	}

	private static function source(string $relative): string {
		$path = self::path($relative);
		self::assertFileIsReadable($path);
		$source = file_get_contents($path);
		self::assertIsString($source);
		return $source;
	}

	private static function path(string $relative): string {
		return dirname(__DIR__) . '/' . $relative;
	}

	private static function withoutPhpComments(string $source): string {
		$output = '';
		foreach (token_get_all($source) as $token) {
			if (is_array($token)) {
				if (in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) {
					continue;
				}
				$output .= $token[1];
			} else {
				$output .= $token;
			}
		}
		return $output;
	}
}
