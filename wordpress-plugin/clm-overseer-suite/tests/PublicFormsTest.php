<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Emergency;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Abuse_Control_Store;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Public_Forms;
use CLM\OverseerSuite\Security_Hardening;
use PHPUnit\Framework\TestCase;

if ( ! class_exists( 'WP_REST_Response' ) ) {
	require_once __DIR__ . '/support/RestRouteHarness.php';
}

final class PublicFormsTest extends TestCase {
	private mixed $originalWpdb;
	/** @var array<string,mixed> */
	private array $originalServer;
	/** @var array<string,mixed> */
	private array $originalTransients;

	/** @var array<string,mixed> */
	private array $originalFilters = array();

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		// These tests cover the speaker-invitation workflow, which is off by default.
		$this->originalFilters = $GLOBALS['clm_test_filters'] ?? array();
		add_filter('clm_overseer_speaker_invites_enabled', static fn(): bool => true);
		$this->originalServer = $_SERVER;
		$this->originalTransients = $GLOBALS['clm_test_transients'];
		$GLOBALS['clm_test_transients'] = array();
		$GLOBALS['clm_test_timezone'] = 'Pacific/Auckland';
		$GLOBALS['clm_test_now'] = '2030-04-10 23:30:00';
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] = 731;
		$GLOBALS['clm_test_posts'][731] = new WP_Post(731);
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_filters'] = $this->originalFilters;
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$_SERVER = $this->originalServer;
		$GLOBALS['clm_test_transients'] = $this->originalTransients;
		$GLOBALS['clm_test_home_url'] = 'https://example.test';
		$GLOBALS['clm_test_privacy_policy_url'] = '';
		unset($GLOBALS['clm_test_options']['wp_page_for_privacy_policy']);
		$GLOBALS['clm_test_posts'] = array();
		$GLOBALS['clm_test_ssl'] = true;
	}

	/** Ask the way WordPress.com does: its own priority-10 callback decides again and ignores the value it gets. */
	private function comingSoonShownAt(string $request_uri, string $form = '', ?WP_Query $query = null, string $method = 'GET'): bool {
		$filters = $GLOBALS['clm_test_filters'] ?? array();
		$actions = $GLOBALS['clm_test_actions'] ?? array();
		$query_vars = $GLOBALS['clm_test_query_vars'] ?? array();
		$had_query = array_key_exists('wp_query', $GLOBALS);
		$wp_query = $GLOBALS['wp_query'] ?? null;
		try {
			add_filter('a8c_show_coming_soon_page', static fn (bool $show): bool => true, 10);
			Public_Forms::register(new Crypto());
			$_SERVER['REQUEST_METHOD'] = $method;
			$_SERVER['REQUEST_URI'] = $request_uri;
			$GLOBALS['clm_test_query_vars'] = '' === $form ? array() : array('clm_public_form' => $form);
			$GLOBALS['wp_query'] = $query ?? new WP_Query(array(), 0, false);
			return (bool) apply_filters('a8c_show_coming_soon_page', false);
		} finally {
			$GLOBALS['clm_test_filters'] = $filters;
			$GLOBALS['clm_test_actions'] = $actions;
			$GLOBALS['clm_test_query_vars'] = $query_vars;
			if ($had_query) {
				$GLOBALS['wp_query'] = $wp_query;
			} else {
				unset($GLOBALS['wp_query']);
			}
		}
	}

	public function test_coming_soon_mode_leaves_only_the_two_invitation_forms_open_at_their_own_addresses(): void {
		self::assertFalse($this->comingSoonShownAt('/clm/emergency/', 'emergency'));
		self::assertFalse($this->comingSoonShownAt('/clm/talk-confirmation/', 'talk'));
		self::assertFalse($this->comingSoonShownAt('/clm/emergency/?fbclid=abc', 'emergency'), 'A messaging app may add tracking parameters.');
		self::assertFalse($this->comingSoonShownAt('/clm/emergency/', 'emergency', null, 'HEAD'));
		// Permalinks without a trailing slash can redirect the form to this spelling.
		self::assertFalse($this->comingSoonShownAt('/clm/emergency', 'emergency'));
		self::assertFalse($this->comingSoonShownAt('/clm/talk-confirmation?fbclid=abc', 'talk'));

		self::assertTrue($this->comingSoonShownAt('/', 'emergency'), 'The query variable alone opens nothing.');
		self::assertTrue($this->comingSoonShownAt('/?clm_public_form=emergency', 'emergency'));
		self::assertTrue($this->comingSoonShownAt('/about/?clm_public_form=talk', 'talk'));
		self::assertTrue($this->comingSoonShownAt('/clm/emergency/?clm_public_form=talk', 'talk'), 'The address and the form must match.');
		self::assertTrue($this->comingSoonShownAt('/clm/emergency/', ''), 'An address without its form is an ordinary page.');
		self::assertTrue($this->comingSoonShownAt('/clm/emergency/more/', 'emergency'));
		self::assertTrue($this->comingSoonShownAt('/clm/emergency-more', 'emergency'));
		self::assertTrue($this->comingSoonShownAt('/clm/emergency//', 'emergency'));
		self::assertTrue($this->comingSoonShownAt('//clm/emergency/', 'emergency'));
		self::assertTrue($this->comingSoonShownAt('/clm/emergency/', 'other'));
		self::assertTrue($this->comingSoonShownAt('/clm/emergency/', 'emergency', null, 'POST'));

		$GLOBALS['clm_test_home_url'] = 'https://example.test/hall';
		self::assertFalse($this->comingSoonShownAt('/hall/clm/emergency/', 'emergency'));
		self::assertFalse($this->comingSoonShownAt('/hall/clm/emergency', 'emergency'));
		self::assertTrue($this->comingSoonShownAt('/clm/emergency/', 'emergency'));
	}

	public function test_coming_soon_mode_leaves_the_published_privacy_policy_open_and_no_other_page(): void {
		$policy = new WP_Post(731, 'publish', '', 'privacy-policy');
		$other = new WP_Post(1, 'publish', '', 'about');
		self::assertFalse($this->comingSoonShownAt('/privacy-policy/', '', new WP_Query(array($policy), 731, true, 'privacy-policy')));
		self::assertFalse($this->comingSoonShownAt('/?page_id=731', '', new WP_Query(array($policy), 731)));
		self::assertFalse($this->comingSoonShownAt('/privacy-policy/?fbclid=abc', '', new WP_Query(array($policy), 731)));

		self::assertTrue($this->comingSoonShownAt('/about/', '', new WP_Query(array($other), 1)));
		self::assertTrue(
			$this->comingSoonShownAt('/privacy-policy/?page_id=1', '', new WP_Query(array($other), 731)),
			'WordPress keeps the policy as the queried object but loads the other page.'
		);
		self::assertTrue(
			$this->comingSoonShownAt('/?page_id=731&pagename=x/about', '', new WP_Query(array($policy), 731, true, 'about')),
			"WordPress would show the policy inside the other page's own template."
		);
		self::assertTrue($this->comingSoonShownAt('/privacy-policy/', '', new WP_Query(array($policy), 1)));
		self::assertTrue($this->comingSoonShownAt('/privacy-policy/', '', new WP_Query(array($policy, $other), 731)));
		self::assertTrue($this->comingSoonShownAt('/privacy-policy/', '', new WP_Query(array(), 731)));
		self::assertTrue($this->comingSoonShownAt('/?p=731', '', new WP_Query(array($policy), 731, false)));
		self::assertTrue($this->comingSoonShownAt('/privacy-policy/', '', new WP_Query(array($policy), 731), 'POST'));
		self::assertTrue($this->comingSoonShownAt('/privacy-policy/', '', new WP_Query(array(new WP_Post(731, 'draft')), 731)));
		self::assertTrue($this->comingSoonShownAt('/privacy-policy/', '', new WP_Query(array(new WP_Post(731, 'publish', 'secret')), 731)));

		foreach (array(0, '', false) as $unset) {
			$GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] = $unset;
			self::assertTrue($this->comingSoonShownAt('/privacy-policy/', '', new WP_Query(array($policy), 731)));
			self::assertTrue($this->comingSoonShownAt('/', '', new WP_Query(array(new WP_Post(0)), 0)), 'No privacy page chosen opens nothing.');
		}
	}

	public function test_coming_soon_rule_never_hides_a_page_the_host_shows(): void {
		self::assertFalse(Public_Forms::filter_coming_soon_page(false));
	}

	public function test_public_privacy_policy_link_must_be_published_https_and_same_origin(): void {
		$GLOBALS['clm_test_home_url'] = 'https://congregation.example';
		$GLOBALS['clm_test_privacy_policy_url'] = '';
		self::assertSame('', Public_Forms::privacy_policy_url());

		$GLOBALS['clm_test_privacy_policy_url'] = 'https://congregation.example/privacy/?lang=en';
		self::assertSame(
			'https://congregation.example/privacy/?lang=en',
			Public_Forms::privacy_policy_url()
		);

		$GLOBALS['clm_test_privacy_policy_url'] = 'https://tracker.example/privacy/';
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('canonical-https-origin-required');
		Public_Forms::privacy_policy_url();
	}

	public function test_public_workflows_require_a_published_privacy_policy(): void {
		$GLOBALS['clm_test_home_url'] = 'https://congregation.example';
		$GLOBALS['clm_test_privacy_policy_url'] = '';

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('privacy-policy-required');
		Public_Forms::require_privacy_policy_url();
	}

	public function test_public_workflows_accept_a_canonical_published_privacy_policy(): void {
		$GLOBALS['clm_test_home_url'] = 'https://congregation.example';
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://congregation.example/privacy/';

		self::assertSame(
			'https://congregation.example/privacy/',
			Public_Forms::require_privacy_policy_url()
		);
	}

	public function test_public_workflows_reject_a_password_protected_privacy_policy(): void {
		$GLOBALS['clm_test_home_url'] = 'https://congregation.example';
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://congregation.example/privacy/';
		$GLOBALS['clm_test_posts'][731] = new WP_Post(731, 'publish', 'not-public');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('privacy-policy-required');
		Public_Forms::require_privacy_policy_url();
	}

	public function test_public_workflows_reject_an_unpublished_privacy_policy_page(): void {
		$GLOBALS['clm_test_home_url'] = 'https://congregation.example';
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://congregation.example/privacy/';
		$GLOBALS['clm_test_posts'][731] = new WP_Post(731, 'draft');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('privacy-policy-required');
		Public_Forms::require_privacy_policy_url();
	}

	public function test_invite_issuers_and_public_requests_fail_closed_without_the_policy(): void {
		foreach (array(Emergency::class, Public_Talks::class) as $domain) {
			$source = self::methodSource($domain, 'issue_invite');
			$policy = self::position($source, 'Public_Forms::require_privacy_policy_url()');
			$secret = self::position($source, 'Public_Forms::generate_invite_secret()');

			self::assertTrue($policy < $secret, $domain . ' must require the policy before creating a secret.');
			self::assertStringContainsString("'privacy_policy_required'", $source);
		}

		$preflight = self::methodSource(Public_Forms::class, 'public_preflight');
		self::assertStringContainsString('self::require_privacy_policy_url()', $preflight);
		self::assertStringContainsString("'clm_privacy_policy_required'", $preflight);
		self::assertStringContainsString("'status' => 503", $preflight);
	}

	public function test_public_talk_forms_require_current_or_future_invited_talk(): void {
		$available = new ReflectionMethod(Public_Forms::class, 'talk_is_publicly_available');

		self::assertTrue($available->invoke(null, array('date' => '2030-04-10', 'status' => 'invited')));
		self::assertTrue($available->invoke(null, array('date' => '2030-04-11', 'status' => 'confirmed')));
		self::assertFalse($available->invoke(null, array('date' => '2030-04-09', 'status' => 'invited')));
		self::assertFalse($available->invoke(null, array('date' => '2030-04-11', 'status' => 'planned')));
		self::assertFalse($available->invoke(null, array('date' => '2030-04-11', 'status' => 'cancelled')));
		self::assertFalse($available->invoke(null, array('date' => '2030-02-30', 'status' => 'invited')));
	}

	public function test_speaker_invitations_are_off_unless_switched_on(): void {
		$GLOBALS['clm_test_filters'] = $this->originalFilters;
		self::assertFalse(Public_Talks::speaker_invites_enabled());
		$available = new ReflectionMethod(Public_Forms::class, 'talk_is_publicly_available');
		// An invitation link sent earlier stops opening its form.
		self::assertFalse($available->invoke(null, array('date' => '2030-04-11', 'status' => 'invited')));

		$source = self::methodSource(Public_Talks::class, 'issue_invite');
		self::assertTrue(
			self::position($source, 'self::speaker_invites_enabled()') < self::position($source, 'Public_Forms::generate_invite_secret()'),
			'No invitation secret may be created while invitations are off.'
		);
		self::assertStringContainsString("'speaker_invites_off'", $source);
	}

	public function test_required_public_submission_audit_fails_closed(): void {
		$GLOBALS['wpdb'] = new PublicFormsAuditWpdb(false);
		$required = new ReflectionMethod(Public_Forms::class, 'require_submission_audit');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('required-audit-write-failed');
		$required->invoke(null, 'clm_public_talk_confirmation_saved', 'talk-1', null);
	}

	public function test_required_public_submission_audits_use_minimal_accountable_actions(): void {
		$wpdb = new PublicFormsAuditWpdb(true);
		$GLOBALS['wpdb'] = $wpdb;
		$required = new ReflectionMethod(Public_Forms::class, 'require_submission_audit');

		$required->invoke(null, 'clm_public_emergency_record_saved', 'family-1', 7);
		$required->invoke(null, 'clm_public_emergency_deletion_requested', 'family-1', 7);
		$required->invoke(null, 'clm_public_talk_confirmation_saved', 'talk-1', null);

		self::assertSame(
			array(
				'emergency.public_record_saved',
				'emergency.public_deletion_requested',
				'talk.public_confirmation_received',
			),
			array_column($wpdb->inserts, 'action_name')
		);
	}

	public function test_public_submission_cannot_replace_an_overseer_curated_record(): void {
		$method = new ReflectionMethod(Public_Forms::class, 'assert_public_record_replaceable');
		// What the family sent itself, and a row that waits for deletion, which is no record any more.
		$method->invoke(null, (object) array('id' => 'record-1', 'source' => 'public_form', 'deleted_at' => null));
		$method->invoke(null, (object) array('id' => 'record-2', 'source' => 'publisher_app', 'deleted_at' => null));
		$method->invoke(null, (object) array('id' => 'record-3', 'source' => 'overseer_entry', 'deleted_at' => '2026-01-02 08:00:00'));
		$this->addToAssertionCount(1);

		foreach (array('overseer_entry', 'legacy_local', 'legacy_cloud', '') as $source) {
			try {
				$method->invoke(null, (object) array('id' => 'record-4', 'source' => $source, 'deleted_at' => null));
				self::fail('A record from "' . $source . '" must stay with the overseer.');
			} catch (RuntimeException $error) {
				self::assertSame('record-managed-by-overseer', $error->getMessage());
			}
			self::assertFalse(Emergency::link_form_may_replace($source));
		}
	}

	public function test_public_workflows_lock_invite_and_target_before_session_rows(): void {
		$exchange = self::methodSource(Public_Forms::class, 'exchange_session');
		$exchangeInvite = self::position($exchange, '$this->lock_invite_by_hash(');
		$exchangeTarget = self::position($exchange, '$this->lock_active_emergency_target(');
		$exchangeSession = self::position($exchange, "'DELETE FROM %i WHERE invite_id");

		self::assertTrue(
			$exchangeInvite < $exchangeTarget && $exchangeTarget < $exchangeSession,
			'Invite exchange must lock invite -> target/group before accessing session rows.'
		);

		foreach (
			array(
				'extend_session'            => 'UPDATE %i SET expires_at = %s',
				'run_encrypted_transaction' => '$persist(',
			) as $method => $firstWrite
		) {
			$source = self::methodSource(Public_Forms::class, $method);
			$hint = self::position($source, '$this->read_public_session(');
			$invite = self::position($source, '$this->lock_invite_by_id(');
			$target = self::position($source, '$this->lock_active_emergency_target(');
			$session = self::position($source, '$this->lock_public_session(');
			$write = self::position($source, $firstWrite);

			self::assertTrue(
				$hint < $invite && $invite < $target && $target < $session && $session < $write,
				$method . ' must use its non-authorizing session hint, then lock invite -> target/group -> session before writing.'
			);

			self::assertStringContainsString(
				'session_matches_hint( $session, $session_hint )',
				substr($source, $session),
				$method . ' must revalidate the locked session against the authenticated hint.'
			);
		}

		foreach (
			array(
				'consume_submission' => '$persist(',
				'upload_talk_media'  => 'Private_Media::store_pending(',
			) as $method => $firstWrite
		) {
			$source = self::methodSource(Public_Forms::class, $method);
			$runner = self::position($source, '$this->run_encrypted_transaction(');
			$write = self::position($source, $firstWrite);

			self::assertLessThan(
				$write,
				$runner,
				$method . ' must delegate to run_encrypted_transaction before writing.'
			);
		}

		$comparison = self::methodSource(Public_Forms::class, 'session_matches_hint');
		foreach (array('id', 'purpose', 'invite_id', 'target_id', 'group_id') as $field) {
			self::assertStringContainsString('$session->' . $field, $comparison);
			self::assertStringContainsString('$hint->' . $field, $comparison);
		}
	}

	public function test_session_hint_is_explicitly_nonlocking_and_never_replaces_the_locked_read(): void {
		$hint = self::methodSource(Public_Forms::class, 'read_public_session');
		$lock = self::methodSource(Public_Forms::class, 'lock_public_session');

		self::assertStringContainsString('authenticated_public_session( $request, $purpose, false )', $hint);
		self::assertStringContainsString('authenticated_public_session( $request, $purpose, true )', $lock);
	}

	public function test_session_exchange_failure_budget_is_source_bound_and_releases_one_reservation(): void {
		$db = new PublicFormsRateLimitWpdb();
		$GLOBALS['wpdb'] = $db;
		$keyMethod = new ReflectionMethod(Public_Forms::class, 'source_failure_key');
		$reserve = new ReflectionMethod(Public_Forms::class, 'reserve_failure_budget');
		$release = new ReflectionMethod(Public_Forms::class, 'release_failure_reservation');

		$_SERVER['REMOTE_ADDR'] = '198.51.100.40';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77';
		$untrustedProxyKey = $keyMethod->invoke(null, 'session_exchange');
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.78';
		self::assertSame($untrustedProxyKey, $keyMethod->invoke(null, 'session_exchange'));

		$first = $reserve->invoke(null, $untrustedProxyKey, 2);
		$second = $reserve->invoke(null, $untrustedProxyKey, 2);
		self::assertIsString($first);
		self::assertIsString($second);
		self::assertFalse($reserve->invoke(null, $untrustedProxyKey, 2));

		$GLOBALS['clm_test_transients'][$untrustedProxyKey] = array(
			'value' => array('version' => 1, 'reservations' => array($first => time())),
			'expires_at' => time() + 900,
		);
		$release->invoke(null, $untrustedProxyKey, $first, 2);
		$afterRelease = $this->publicAbuseState($db, $untrustedProxyKey);
		self::assertIsArray($afterRelease);
		self::assertSame(array($second), array_keys($afterRelease['reservations']));
		self::assertIsString($reserve->invoke(null, $untrustedProxyKey, 2));
		$window = (new ReflectionClass(Public_Forms::class))->getConstant('ABUSE_CONTROL_WINDOW');
		self::assertIsInt($window);
		$state = $this->publicAbuseState($db, $untrustedProxyKey);
		self::assertIsArray($state);
		foreach (array_keys($state['reservations']) as $reservationId) {
			$state['reservations'][$reservationId] = time() - $window - 1;
		}
		$this->storePublicAbuseState($db, $untrustedProxyKey, $state['reservations']);
		self::assertIsString($reserve->invoke(null, $untrustedProxyKey, 2));

		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.80, 192.0.2.10';
		$firstForwardedKey = $keyMethod->invoke(null, 'session_exchange');
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.81, 192.0.2.10';
		self::assertNotSame($firstForwardedKey, $keyMethod->invoke(null, 'session_exchange'));
	}

	public function test_public_form_abuse_buckets_normalize_ipv6_prefixes_and_mapped_ipv4(): void {
		$keyMethod = new ReflectionMethod(Public_Forms::class, 'source_failure_key');
		unset($_SERVER['HTTP_X_FORWARDED_FOR']);

		$_SERVER['REMOTE_ADDR'] = '2001:db8:abcd:1234::1';
		$firstPrefix = $keyMethod->invoke(null, 'session_exchange');
		self::assertSame('2001:db8:abcd:1234::/64', Security_Hardening::abuse_control_source());
		$_SERVER['REMOTE_ADDR'] = '2001:0db8:abcd:1234:ffff:eeee:dddd:cccc';
		self::assertSame($firstPrefix, $keyMethod->invoke(null, 'session_exchange'));
		self::assertSame('2001:db8:abcd:1234:ffff:eeee:dddd:cccc', Security_Hardening::canonical_ip($_SERVER['REMOTE_ADDR']));

		$_SERVER['REMOTE_ADDR'] = '2001:db8:abcd:1235::1';
		self::assertNotSame($firstPrefix, $keyMethod->invoke(null, 'session_exchange'), 'Adjacent /64 networks must retain separate budgets.');

		$_SERVER['REMOTE_ADDR'] = '198.51.100.25';
		$nativeIpv4 = $keyMethod->invoke(null, 'session_exchange');
		$_SERVER['REMOTE_ADDR'] = '::ffff:198.51.100.25';
		self::assertSame('198.51.100.25', Security_Hardening::canonical_ip($_SERVER['REMOTE_ADDR']));
		self::assertSame('198.51.100.25', Security_Hardening::abuse_control_source());
		self::assertSame($nativeIpv4, $keyMethod->invoke(null, 'session_exchange'), 'Mapped and native forms of one IPv4 address must share the exact bucket.');

		$_SERVER['REMOTE_ADDR'] = '::ffff:192.0.2.10';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:db8:beef:7::1, ::ffff:192.0.2.10';
		$forwarded = $keyMethod->invoke(null, 'session_exchange');
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:db8:beef:7:ffff::2, 192.0.2.10';
		self::assertSame($forwarded, $keyMethod->invoke(null, 'session_exchange'), 'Full-address proxy trust must precede client /64 aggregation.');
	}

	public function test_valid_invite_cannot_bypass_unavailable_or_barriered_abuse_store(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$_SERVER['REMOTE_ADDR'] = '198.51.100.90';
		unset($_SERVER['HTTP_X_FORWARDED_FOR']);
		$token = rtrim(strtr(base64_encode(str_repeat("\x41", 32)), '+/', '-_'), '=');
		$request = new WP_REST_Request('POST', '/clm/v1/public/session');
		$request->set_header('content-type', 'application/json');
		$request->set_header('origin', 'https://example.test');
		$request->set_header('sec-fetch-site', 'same-origin');
		$request->set_body((string) json_encode(array('purpose' => 'talk', 'token' => $token)));
		$service = new Public_Forms(new CLM\OverseerSuite\Crypto());

		foreach (array('lock', 'barrier') as $failure) {
			$db = new PublicFormsRateLimitWpdb();
			$db->availableInvite = true;
			if ('lock' === $failure) {
				$db->denyAbuseLocks = true;
			} else {
				$db->abuseControlOptions['clm_overseer_uninstall_barrier'] = '1';
			}
			$GLOBALS['wpdb'] = $db;

			$result = $service->exchange_session($request);
			self::assertInstanceOf(WP_Error::class, $result);
			self::assertSame('clm_link_rate_limited', $result->get_error_code());
			self::assertSame(429, $result->get_error_data()['status']);
			self::assertSame(0, $db->availabilityChecks, $failure . ' failure must not probe invite availability.');
			self::assertNotContains('START TRANSACTION', $db->queries, $failure . ' failure must stop before plugin-table work.');
		}
	}

	public function test_saturated_session_exchange_budget_stops_guesses_before_transactions_but_allows_valid_precheck(): void {
		$db = new PublicFormsRateLimitWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$_SERVER['REMOTE_ADDR'] = '198.51.100.90';
		unset($_SERVER['HTTP_X_FORWARDED_FOR']);

		$keyMethod = new ReflectionMethod(Public_Forms::class, 'source_failure_key');
		$reserve = new ReflectionMethod(Public_Forms::class, 'reserve_failure_budget');
		$key = $keyMethod->invoke(null, 'session_exchange');
		$limit = (new ReflectionClass(Public_Forms::class))->getConstant('SESSION_EXCHANGE_FAILURE_LIMIT');
		self::assertIsInt($limit);
		for ($attempt = 0; $attempt < $limit; ++$attempt) {
			self::assertIsString($reserve->invoke(null, $key, $limit));
		}

		$token = rtrim(strtr(base64_encode(str_repeat("\x41", 32)), '+/', '-_'), '=');
		$request = new WP_REST_Request('POST', '/clm/v1/public/session');
		$request->set_header('content-type', 'application/json');
		$request->set_header('origin', 'https://example.test');
		$request->set_header('sec-fetch-site', 'same-origin');
		$request->set_body((string) json_encode(array('purpose' => 'talk', 'token' => $token)));
		$service = new Public_Forms(new CLM\OverseerSuite\Crypto());

		$rejected = $service->exchange_session($request);
		self::assertInstanceOf(WP_Error::class, $rejected);
		self::assertSame('clm_link_rate_limited', $rejected->get_error_code());
		self::assertSame(429, $rejected->get_error_data()['status']);
		self::assertSame(1, $db->availabilityChecks);
		self::assertNotContains('START TRANSACTION', $db->queries);

		$db->availableInvite = true;
		$db->activeSessionCount = null;
		$malformedCount = $service->exchange_session($request);
		self::assertInstanceOf(WP_Error::class, $malformedCount);
		self::assertSame('clm_link_rate_limited', $malformedCount->get_error_code());
		self::assertNotContains('START TRANSACTION', $db->queries);

		$db->activeSessionCount = '0';
		$retried = $service->exchange_session($request);
		self::assertInstanceOf(WP_Error::class, $retried);
		self::assertSame('clm_link_unavailable', $retried->get_error_code());
		self::assertContains('START TRANSACTION', $db->queries);
		self::assertContains('ROLLBACK', $db->queries);
	}

	public function test_rejection_audits_are_bounded_by_source_category_and_purpose(): void {
		$db = new PublicFormsAuditWpdb(true);
		$GLOBALS['wpdb'] = $db;
		$_SERVER['REMOTE_ADDR'] = '198.51.100.120';
		unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REQUEST_ID']);

		Public_Forms::audit_security_event('session_exchange_rejected', array('purpose' => 'talk'));
		$keyMethod = new ReflectionMethod(Public_Forms::class, 'source_failure_key');
		$auditKey = $keyMethod->invoke(null, 'audit:session_exchange_rejected:talk');
		self::assertIsString($auditKey);
		$GLOBALS['clm_test_transients'][$auditKey] = array('value' => false, 'expires_at' => time() + 900);
		Public_Forms::audit_security_event('session_exchange_rejected', array('purpose' => 'talk'));
		self::assertCount(1, $db->inserts);

		Public_Forms::audit_security_event('session_exchange_rejected', array('purpose' => 'emergency'));
		$_SERVER['REMOTE_ADDR'] = '198.51.100.121';
		Public_Forms::audit_security_event('session_exchange_rejected', array('purpose' => 'talk'));
		self::assertCount(3, $db->inserts);

		Public_Forms::audit_security_event('attacker-controlled-a', array('purpose' => 'attacker-a'));
		Public_Forms::audit_security_event('attacker-controlled-b', array('purpose' => 'attacker-b'));
		self::assertCount(4, $db->inserts);
		self::assertSame(
			array(
				'public_form.session_exchange_rejected',
				'public_form.session_exchange_rejected',
				'public_form.session_exchange_rejected',
				'public_form.unknown',
			),
			array_column($db->inserts, 'action_name')
		);
	}

	public function test_invite_consumption_records_the_terminal_event_for_retention(): void {
		$db              = new PublicFormsConsumeWpdb();
		$GLOBALS['wpdb'] = $db;
		$service         = ( new ReflectionClass( Public_Forms::class ) )->newInstanceWithoutConstructor();
		$consume         = new ReflectionMethod( Public_Forms::class, 'consume_invite_and_session' );

		$consume->invoke(
			$service,
			'emergency',
			(object) array( 'id' => 'invite-1' ),
			(object) array( 'id' => 'session-1' )
		);

		self::assertCount( 2, $db->prepared );
		self::assertStringContainsString(
			'SET use_count = use_count + 1, last_used_at = %s, updated_at = %s',
			$db->prepared[0]['query']
		);
		self::assertSame( 'wp_clm_emergency_invites', $db->prepared[0]['args'][0] );
		self::assertSame( $db->prepared[0]['args'][1], $db->prepared[0]['args'][2] );
		self::assertSame( $db->prepared[0]['args'][1], $db->prepared[0]['args'][4] );
		self::assertSame( 'invite-1', $db->prepared[0]['args'][3] );
		self::assertSame( 'session-1', $db->prepared[1]['args'][2] );
	}

	public function test_emergency_invite_issue_revalidates_the_active_group_after_insert_before_audit(): void {
		$source = self::methodSource(Emergency::class, 'issue_invite');
		$insert = self::position($source, '$wpdb->insert(');
		$audit = self::position($source, 'Security::require_audit(');
		$postInsert = substr($source, $insert, $audit - $insert);

		self::assertStringContainsString('active = 1 AND deleted_at IS NULL', $postInsert);
		self::assertStringContainsString('FOR UPDATE', $postInsert);
		self::assertStringContainsString('Db::clear_error()', $postInsert);
		self::assertStringContainsString('Db::has_error()', $postInsert);
	}

	public function test_emergency_invite_issue_uses_canonical_invite_then_family_lock_order(): void {
		$source = self::methodSource(Emergency::class, 'issue_invite');
		$inviteRange = self::position($source, 'self::lock_family_invitation_range( $family_id )');
		$familyLock = self::position($source, 'SELECT id, group_id FROM %i WHERE id = %s FOR UPDATE');
		$activeInvite = self::position($source, 'expires_at > UTC_TIMESTAMP() AND use_count < max_uses');
		$insert = self::position($source, '$wpdb->insert(');

		self::assertTrue(
			$inviteRange < $familyLock && $familyLock < $activeInvite && $activeInvite < $insert,
			'Invite issuance must lock the invitation range, then the family, and reject an active invite before inserting another credential.'
		);
		$activeCheck = substr($source, $activeInvite, $insert - $activeInvite);
		self::assertStringContainsString('ORDER BY created_at DESC LIMIT 1 FOR UPDATE', $activeCheck);
		self::assertStringContainsString("'active_invite_exists'", $source);
		self::assertStringContainsString('Revoke it before creating another.', $source);

		$rangeLock = self::methodSource(Emergency::class, 'lock_family_invitation_range');
		self::assertStringContainsString('WHERE family_id = %s ORDER BY BINARY id LIMIT %d FOR UPDATE', $rangeLock);
	}

	public function test_emergency_invite_issue_returns_conflict_when_an_active_invite_exists(): void {
		$db = new EmergencyActiveInviteWpdb();
		$GLOBALS['wpdb'] = $db;
		$userId = 9817;
		$previousUserId = $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['clm_test_users'][$userId] = new WP_User(
			$userId,
			array('administrator'),
			array('clm_manage_emergency' => true)
		);
		$GLOBALS['clm_test_current_user_id'] = $userId;
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';

		try {
			Emergency::issue_invite('family-1', array());
			self::fail('An existing active invitation must block a second credential.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('active_invite_exists', $error->error_code());
			self::assertSame('An active emergency invitation already exists. Revoke it before creating another.', $error->getMessage());
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $previousUserId;
			unset($GLOBALS['clm_test_users'][$userId]);
		}

		self::assertSame(0, $db->insertCalls);
		self::assertContains('ROLLBACK', $db->queries);
		self::assertTrue($db->activeInviteChecked);
	}

	public function test_emergency_family_updates_use_family_then_group_order_under_lifecycle_mutex(): void {
		$source = self::methodSource(Emergency::class, 'store_family_changes');
		$mutex = self::position($source, 'Access::with_provisioning_lock(');
		$family = self::position($source, 'SELECT * FROM %i WHERE id = %s FOR UPDATE');
		$group = self::position($source, 'Security::lock_active_group_for_write(');
		$write = self::position($source, '$wpdb->update(');

		self::assertTrue(
			$mutex < $family && $family < $group && $group < $write,
			'Family updates must serialize with lifecycle work and lock family -> group before writing.'
		);
	}

	public function test_public_forms_stylesheet_uses_accessible_focus_token_and_forced_colors(): void {
		$css = file_get_contents(dirname(__DIR__) . '/assets/public-forms.css');
		self::assertIsString($css);

		self::assertStringContainsString('--clm-public-focus: #d33f00;', $css);
		self::assertStringContainsString('outline: 3px solid var(--clm-public-focus);', $css);
		self::assertStringContainsString('outline-offset: 2px;', $css);
		self::assertStringContainsString('[tabindex]:focus-visible', $css);
		self::assertStringContainsString('@media (forced-colors: active)', $css);
		self::assertStringContainsString('outline-color: Highlight;', $css);
		self::assertStringNotContainsString('#f4b942', strtolower($css));
	}

	public function test_public_session_lifetime_stays_fifteen_minutes(): void {
		// The lifetime also bounds how long the per-invitation live-session cap
		// holds: an extended session counts toward it only in its first window.
		$ttl = (new ReflectionClass(Public_Forms::class))->getConstant('SESSION_TTL');
		self::assertSame(15 * MINUTE_IN_SECONDS, $ttl);
		self::assertStringContainsString("'expiresIn'     => self::SESSION_TTL", self::methodSource(Public_Forms::class, 'exchange_session'));
		self::assertStringContainsString('time() - self::SESSION_TTL', self::methodSource(Public_Forms::class, 'session_cap_cutoff'));
		foreach (array('exchange_session', 'invite_hash_is_available_for_exchange') as $method) {
			$source = self::methodSource(Public_Forms::class, $method);
			self::assertStringContainsString('consumed_at IS NULL AND expires_at > %s AND created_at > %s', $source, $method . ' must count only sessions in their first window.');
			self::assertStringContainsString('self::session_cap_cutoff()', $source);
		}
	}

	public function test_public_form_template_uses_plain_language_privacy_notices_and_streamlined_controls(): void {
		$template = file_get_contents(dirname(__DIR__) . '/templates/public-form.php');
		$script = file_get_contents(dirname(__DIR__) . '/assets/public-forms.js');
		self::assertIsString($template);
		self::assertIsString($script);

		foreach (
			array(
				'geocoder',
				'geocoding',
				'third-party challenge service',
				'application-layer encryption for selected high-risk fields',
				'technical service boundary',
			) as $jargon
		) {
			self::assertStringNotContainsString($jargon, strtolower($template));
		}

		self::assertStringContainsString('id="clm-session-warning"', $template);
		self::assertStringContainsString('id="clm-session-warning-text"', $template);
		self::assertStringContainsString('id="clm-extend-session"', $template);
		self::assertStringContainsString('data-session-extend-url=', $template);
		self::assertStringContainsString('name="sameAsCurrentAddress"', $template);
		self::assertStringContainsString('id="clm-emergency-address-fields"', $template);
		// Autofill must not put the visitor's own address or phone in the emergency block.
		self::assertDoesNotMatchRegularExpression('/name="emergency_(line|city|country|suburb|province|postalCode)[^>]*autocomplete=/', $template);
		self::assertDoesNotMatchRegularExpression('/name="emergencyContact(Name|Relationship|Email)"[^>]*autocomplete=/', $template);
		self::assertStringContainsString('<input id="clm-emergency-contact-phone" name="emergencyContactPhone" autocomplete="off" required maxlength="40" inputmode="tel" aria-describedby="clm-emergency-contact-phone-hint">', $template);
		self::assertStringContainsString('<input id="clm-consent-name" name="consentName" required maxlength="120" autocomplete="name">', $template);
		self::assertStringContainsString('<input id="clm-requester-name" name="requesterName" required maxlength="120" autocomplete="name">', $template);
		self::assertDoesNotMatchRegularExpression('/name="requesterContact"[^>]*autocomplete=/', $template);
		self::assertStringContainsString('name="emergency_country" required maxlength="80"', $template);
		self::assertStringContainsString('autocomplete="country-name"', $template);
		self::assertStringContainsString('id="clm-media-fields" class="clm-media-fields" hidden', $template);
		self::assertStringContainsString('addEventListener("pagehide"', $script);
	}

	public function test_all_public_forms_render_shared_required_field_legend_before_first_required_input(): void {
		$template = file_get_contents(dirname(__DIR__) . '/templates/public-form.php');
		self::assertIsString($template);

		self::assertStringContainsString(
			'<p class="clm-required-note">\' . esc_html__( \'Fields marked with an asterisk are required.\', \'clm-overseer-suite\' ) . \'</p>',
			$template
		);
		self::assertSame(1, substr_count($template, 'clm-required-note'), 'Required-field note markup should be defined once in the shared helper.');

		foreach (array('clm-emergency-form', 'clm-deletion-form', 'clm-talk-form') as $formId) {
			self::assertSame(
				1,
				preg_match('/<form id="' . preg_quote($formId, '/') . '"[^>]*>(.*?)<\/form>/s', $template, $match),
				'Expected form #' . $formId . ' in public-form.php.'
			);
			$formBody = $match[1];
			self::assertSame(
				1,
				substr_count($formBody, '$render_required_note();'),
				'Form #' . $formId . ' must render the required-field legend exactly once.'
			);
			$notePos = self::position($formBody, '$render_required_note();');
			$firstFieldsetPos = self::position($formBody, '<fieldset');
			$firstRequiredInputPos = self::position($formBody, ' required');
			self::assertLessThan(
				$firstFieldsetPos,
				$notePos,
				'Form #' . $formId . ' must render the required-field legend before its first fieldset.'
			);
			self::assertLessThan(
				$firstRequiredInputPos,
				$notePos,
				'Form #' . $formId . ' must render the required-field legend before its first required input.'
			);

			self::assertGreaterThan(
				0,
				preg_match_all('/<label\b[^>]*>.*?<\/label>/s', $formBody, $labelMatches),
				'Expected labels inside form #' . $formId . '.'
			);
			$labelsByFor = array();
			foreach ($labelMatches[0] as $labelMarkup) {
				if (1 === preg_match('/<label\b[^>]*\bfor="([^"]+)"/s', $labelMarkup, $forMatch)) {
					$labelsByFor[$forMatch[1]] = $labelMarkup;
				}
			}

			self::assertGreaterThan(
				0,
				preg_match_all('/<(?:input|textarea|select)\b[^>]*\brequired\b[^>]*>/s', $formBody, $requiredControls),
				'Expected at least one required control in form #' . $formId . '.'
			);
			$requiredControlCount = 0;
			foreach ($requiredControls[0] as $controlMarkup) {
				++$requiredControlCount;
				if (1 === preg_match('/\bid="([^"]+)"/', $controlMarkup, $idMatch)) {
					self::assertArrayHasKey(
						$idMatch[1],
						$labelsByFor,
						'Every required control with an id in form #' . $formId . ' must have an explicit <label for>: ' . $controlMarkup
					);
					$labelMarkup = $labelsByFor[$idMatch[1]];
				} else {
					$matchedLabel = null;
					foreach ($labelMatches[0] as $candidate) {
						if (str_contains($candidate, $controlMarkup)) {
							$matchedLabel = $candidate;
							break;
						}
					}
					self::assertIsString(
						$matchedLabel,
						'Every required control without an explicit id in form #' . $formId . ' must sit inside a wrapping <label>: ' . $controlMarkup
					);
					$labelMarkup = $matchedLabel;
				}
				self::assertStringContainsString(
					'<span aria-hidden="true"> *</span>',
					$labelMarkup,
					'Every required control label in form #' . $formId . ' must render the required asterisk cue: ' . $labelMarkup
				);
			}
			self::assertGreaterThan(
				0,
				$requiredControlCount,
				'Expected at least one required control label in form #' . $formId . '.'
			);
		}

		self::assertSame(
			1,
			preg_match(
				'/<label class="clm-checkbox"><input name="consentAccepted" type="checkbox" required disabled> <span>.*?<span aria-hidden="true"> \*<\/span><\/span><\/label>/s',
				$template
			),
			'Required consentAccepted checkbox must render the hidden asterisk span inside its label text span.'
		);
	}

	public function test_public_form_template_separates_labels_from_hints_and_non_checkbox_controls(): void {
		$template = file_get_contents(dirname(__DIR__) . '/templates/public-form.php');
		self::assertIsString($template);

		self::assertGreaterThan(
			0,
			preg_match_all('/<label\b[^>]*>.*?<\/label>/s', $template, $labelMatches),
			'Expected <label> elements in public-form.php.'
		);
		foreach ($labelMatches[0] as $labelMarkup) {
			self::assertStringNotContainsString('clm-field-hint', $labelMarkup, 'Field hints must not sit inside <label>: ' . $labelMarkup);
			self::assertStringNotContainsString('clm-same-address-hint', $labelMarkup, 'Address hint must not sit inside <label>: ' . $labelMarkup);
			if (1 === preg_match('/<(?:input|textarea|select)\b[^>]*>/s', $labelMarkup, $nestedControl)) {
				self::assertStringContainsString(
					'type="checkbox"',
					$nestedControl[0],
					'Only simple checkboxes may be wrapped inside <label>: ' . $labelMarkup
				);
			}
		}

		self::assertStringContainsString(
			'<div class="clm-checkbox-card">',
			$template
		);
		self::assertStringContainsString(
			'<input id="clm-same-as-current-address" name="sameAsCurrentAddress" type="checkbox" aria-describedby="clm-same-address-hint">',
			$template
		);
		self::assertStringContainsString(
			'<div id="clm-media-upload-row" class="clm-field" hidden>',
			$template
		);
	}

	public function test_public_rest_url_allowlists_session_extend_route(): void {
		$GLOBALS['clm_test_home_url'] = 'https://congregation.example';
		self::assertSame(
			'https://congregation.example/wp-json/clm/v1/public/session/extend',
			Public_Forms::public_rest_url('clm/v1/public/session/extend')
		);
	}

	public function test_extend_session_updates_expiry_reissues_cookie_and_preserves_attempts_and_transport_crypto(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);
			$db = $this->createExtendWpdb($crypto, 'emergency');
			$GLOBALS['wpdb'] = $db;
			$_COOKIE['clm_emergency_form_session'] = $db->sessionToken;

			$request = $this->makeExtendRequest('emergency', $db->csrfToken);
			$response = $service->extend_session($request);

			self::assertInstanceOf(WP_REST_Response::class, $response);
			self::assertSame(200, $response->get_status());
			$data = self::responseData($response);
			self::assertIsArray($data);
			self::assertTrue($data['ok']);
			self::assertSame(15 * MINUTE_IN_SECONDS, $data['expiresIn']);
			// The first of ten counted extensions is used.
			self::assertSame(9, $data['extensionsRemaining']);
			self::assertSame(str_replace(' ', 'T', $db->session->expires_at) . 'Z', $data['expiresAt']);
			self::assertSame(0, $db->session->attempts);
			self::assertSame(1, $db->extendUpdates);
			self::assertContains('COMMIT', $db->queries);

			$headers = self::responseHeaders($response);
			self::assertArrayHasKey('Set-Cookie', $headers);
			self::assertStringContainsString('clm_emergency_form_session=' . rawurlencode($db->sessionToken), $headers['Set-Cookie']);
			self::assertStringContainsString('HttpOnly', $headers['Set-Cookie']);
			self::assertStringContainsString('Secure', $headers['Set-Cookie']);
			self::assertStringContainsString('SameSite=Strict', $headers['Set-Cookie']);
			self::assertStringContainsString('Max-Age=' . (15 * MINUTE_IN_SECONDS), $headers['Set-Cookie']);

			// Subsequent encrypted submission still works with the original transport key and AAD.
			$aadMethod = new ReflectionMethod(Public_Forms::class, 'transport_aad');
			$aad = $aadMethod->invoke($service, 'emergency', (string) $db->session->id, (string) $db->session->target_id, 7);
			self::assertIsString($aad);
			$iv = str_repeat("\x11", 12);
			$tag = '';
			$ciphertext = openssl_encrypt(
				(string) json_encode(
					array(
						'requesterName'    => 'Jane Smith',
						'requesterContact' => '0412 555 019',
						'reason'           => 'Please remove old record.',
					),
					JSON_THROW_ON_ERROR
				),
				'aes-256-gcm',
				$db->transportKeyRaw,
				OPENSSL_RAW_DATA,
				$iv,
				$tag,
				$aad
			);
			self::assertIsString($ciphertext);
			$envelope = array(
				'v'          => 1,
				'alg'        => 'A256GCM-HKDF-SHA256',
				'iv'         => rtrim(strtr(base64_encode($iv), '+/', '-_'), '='),
				'ciphertext' => rtrim(strtr(base64_encode($ciphertext . $tag), '+/', '-_'), '='),
			);
			$submitRequest = new WP_REST_Request('POST', '/clm/v1/public/emergency/deletion-request');
			$submitRequest->set_header('content-type', 'application/json');
			$submitRequest->set_header('origin', 'https://example.test');
			$submitRequest->set_header('sec-fetch-site', 'same-origin');
			$submitRequest->set_header('x-clm-csrf', $db->csrfToken);
			$submitRequest->set_body((string) json_encode(array('envelope' => $envelope), JSON_THROW_ON_ERROR));

			$submitResponse = $service->submit_deletion_request($submitRequest);
			self::assertInstanceOf(WP_REST_Response::class, $submitResponse);
			self::assertSame(201, $submitResponse->get_status());
			self::assertSame(1, $db->session->attempts);
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	public function test_extend_session_rejects_csrf_cookie_and_raw_token_failures(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);
			$db = $this->createExtendWpdb($crypto, 'emergency');
			$GLOBALS['wpdb'] = $db;

			// Missing cookie fails closed.
			unset($_COOKIE['clm_emergency_form_session']);
			$missingCookie = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
			self::assertInstanceOf(WP_Error::class, $missingCookie);
			self::assertSame('clm_link_unavailable', $missingCookie->get_error_code());
			self::assertSame(403, $missingCookie->get_error_data()['status']);

			// Wrong CSRF fails closed.
			$_COOKIE['clm_emergency_form_session'] = $db->sessionToken;
			$wrongCsrf = $service->extend_session(
				$this->makeExtendRequest('emergency', rtrim(strtr(base64_encode(str_repeat("\x99", 32)), '+/', '-_'), '='))
			);
			self::assertInstanceOf(WP_Error::class, $wrongCsrf);
			self::assertSame('clm_link_unavailable', $wrongCsrf->get_error_code());
			self::assertSame(403, $wrongCsrf->get_error_data()['status']);

			// Raw invite token in body is rejected.
			$rawTokenRequest = new WP_REST_Request('POST', '/clm/v1/public/session/extend');
			$rawTokenRequest->set_header('content-type', 'application/json');
			$rawTokenRequest->set_header('origin', 'https://example.test');
			$rawTokenRequest->set_header('sec-fetch-site', 'same-origin');
			$rawTokenRequest->set_header('x-clm-csrf', $db->csrfToken);
			$rawTokenRequest->set_body(
				(string) json_encode(
					array(
						'purpose' => 'emergency',
						'token'   => rtrim(strtr(base64_encode(str_repeat("\x41", 32)), '+/', '-_'), '='),
					)
				)
			);
			$rawTokenResult = $service->extend_session($rawTokenRequest);
			self::assertInstanceOf(WP_Error::class, $rawTokenResult);
			self::assertSame('clm_invalid_request', $rawTokenResult->get_error_code());
			self::assertSame(400, $rawTokenResult->get_error_data()['status']);

			self::assertSame(0, $db->extendUpdates);
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	public function test_extend_session_rejects_expired_consumed_and_revoked_invites(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);

			// Expired session.
			$expiredDb = $this->createExtendWpdb($crypto, 'emergency');
			$expiredDb->session->expires_at = gmdate('Y-m-d H:i:s', time() - 10);
			$GLOBALS['wpdb'] = $expiredDb;
			$_COOKIE['clm_emergency_form_session'] = $expiredDb->sessionToken;
			$expired = $service->extend_session($this->makeExtendRequest('emergency', $expiredDb->csrfToken));
			self::assertInstanceOf(WP_Error::class, $expired);
			self::assertSame('clm_link_unavailable', $expired->get_error_code());
			self::assertSame(403, $expired->get_error_data()['status']);

			// Consumed session.
			$consumedDb = $this->createExtendWpdb($crypto, 'emergency');
			$consumedDb->session->consumed_at = gmdate('Y-m-d H:i:s', time() - 5);
			$GLOBALS['wpdb'] = $consumedDb;
			$_COOKIE['clm_emergency_form_session'] = $consumedDb->sessionToken;
			$consumed = $service->extend_session($this->makeExtendRequest('emergency', $consumedDb->csrfToken));
			self::assertInstanceOf(WP_Error::class, $consumed);
			self::assertSame('clm_link_unavailable', $consumed->get_error_code());

			// Revoked / disabled invite.
			$revokedDb = $this->createExtendWpdb($crypto, 'emergency');
			$revokedDb->invite->disabled = 1;
			$GLOBALS['wpdb'] = $revokedDb;
			$_COOKIE['clm_emergency_form_session'] = $revokedDb->sessionToken;
			$revoked = $service->extend_session($this->makeExtendRequest('emergency', $revokedDb->csrfToken));
			self::assertInstanceOf(WP_Error::class, $revoked);
			self::assertSame('clm_link_unavailable', $revoked->get_error_code());
			self::assertSame(0, $revokedDb->extendUpdates);
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	public function test_extend_session_enforces_ten_extension_cap_and_invite_expiry_ceiling(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);

			// Session created 150 minutes ago (10 * SESSION_TTL): one final extension reaches 165 minutes (cap), then 11th is rejected.
			$db = $this->createExtendWpdb($crypto, 'talk');
			$now = time();
			$db->session->created_at = gmdate('Y-m-d H:i:s', $now - 10 * 15 * MINUTE_IN_SECONDS);
			$db->session->expires_at = gmdate('Y-m-d H:i:s', $now + 3 * MINUTE_IN_SECONDS);
			$GLOBALS['wpdb'] = $db;
			$_COOKIE['clm_talk_form_session'] = $db->sessionToken;

			$tenth = $service->extend_session($this->makeExtendRequest('talk', $db->csrfToken));
			self::assertInstanceOf(WP_REST_Response::class, $tenth);
			self::assertSame(200, $tenth->get_status());
			$data = self::responseData($tenth);
			self::assertIsArray($data);
			self::assertSame(0, $data['extensionsRemaining']);
			self::assertSame(0, $db->session->attempts);
			self::assertSame(1, $db->extendUpdates);

			// Asking again straight away adds nothing, so it only reports the
			// final window.
			$repeat = $service->extend_session($this->makeExtendRequest('talk', $db->csrfToken));
			self::assertInstanceOf(WP_REST_Response::class, $repeat);
			$repeatData = self::responseData($repeat);
			self::assertIsArray($repeatData);
			self::assertSame(0, $repeatData['extensionsRemaining']);
			self::assertSame($data['expiresAt'], $repeatData['expiresAt']);
			self::assertSame(1, $db->extendUpdates);

			// Ten minutes later the session is in its last five minutes and at its
			// 165-minute ceiling, so an 11th extension is rejected.
			$db->session->created_at = gmdate('Y-m-d H:i:s', $now - 10 * 15 * MINUTE_IN_SECONDS - 10 * MINUTE_IN_SECONDS);
			$db->session->expires_at = gmdate('Y-m-d H:i:s', $now + 5 * MINUTE_IN_SECONDS);
			$eleventh = $service->extend_session($this->makeExtendRequest('talk', $db->csrfToken));
			self::assertInstanceOf(WP_Error::class, $eleventh);
			self::assertSame('clm_link_unavailable', $eleventh->get_error_code());
			self::assertSame(403, $eleventh->get_error_data()['status']);
			self::assertSame(1, $db->extendUpdates);

			// Extension never exceeds the invite's expires_at.
			$cappedDb = $this->createExtendWpdb($crypto, 'emergency');
			$inviteExpiryTs = $now + 7 * MINUTE_IN_SECONDS;
			$cappedDb->invite->expires_at = gmdate('Y-m-d H:i:s', $inviteExpiryTs);
			$cappedDb->session->expires_at = gmdate('Y-m-d H:i:s', $now + 2 * MINUTE_IN_SECONDS);
			$GLOBALS['wpdb'] = $cappedDb;
			$_COOKIE['clm_emergency_form_session'] = $cappedDb->sessionToken;

			$capped = $service->extend_session($this->makeExtendRequest('emergency', $cappedDb->csrfToken));
			self::assertInstanceOf(WP_REST_Response::class, $capped);
			self::assertSame(200, $capped->get_status());
			$cappedData = self::responseData($capped);
			self::assertIsArray($cappedData);
			self::assertSame(0, $cappedData['extensionsRemaining']);
			self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $inviteExpiryTs), $cappedData['expiresAt']);
			self::assertLessThanOrEqual(7 * MINUTE_IN_SECONDS, $cappedData['expiresIn']);
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	public function test_extend_session_counts_extensions_and_refuses_the_eleventh_before_a_transaction(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);
			$db = $this->createExtendWpdb($crypto, 'emergency');
			$GLOBALS['wpdb'] = $db;
			$_COOKIE['clm_emergency_form_session'] = $db->sessionToken;
			$limit = (new ReflectionClass(Public_Forms::class))->getConstant('MAX_EXTENSIONS_PER_SESSION');
			self::assertSame(10, $limit);

			for ($extension = 1; $extension <= $limit; ++$extension) {
				// Each extension is asked for in the session's last minutes.
				$db->session->expires_at = gmdate('Y-m-d H:i:s', time() + 3 * MINUTE_IN_SECONDS);
				$response = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
				self::assertInstanceOf(WP_REST_Response::class, $response, 'Extension ' . $extension . ' must be allowed.');
				$data = self::responseData($response);
				self::assertIsArray($data);
				self::assertSame($limit - $extension, $data['extensionsRemaining']);
			}
			self::assertSame($limit, $db->extendUpdates);
			self::assertSame($limit, $db->startTransactions());

			// Repeating a used-up session's valid cookie and CSRF pair is refused
			// before a transaction, so it locks no invite, household, group or
			// session row and writes nothing.
			$db->session->expires_at = gmdate('Y-m-d H:i:s', time() + 3 * MINUTE_IN_SECONDS);
			for ($repeat = 0; $repeat < 3; ++$repeat) {
				$refused = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
				self::assertInstanceOf(WP_Error::class, $refused);
				self::assertSame('clm_link_unavailable', $refused->get_error_code());
				self::assertSame(403, $refused->get_error_data()['status']);
			}
			self::assertSame($limit, $db->extendUpdates);
			self::assertSame($limit, $db->startTransactions());

			// Refusals use the failure budget, which stops them with 429.
			$failureLimit = (new ReflectionClass(Public_Forms::class))->getConstant('SESSION_EXTEND_FAILURE_LIMIT');
			self::assertIsInt($failureLimit);
			for ($repeat = 3; $repeat < $failureLimit; ++$repeat) {
				$service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
			}
			$throttled = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
			self::assertInstanceOf(WP_Error::class, $throttled);
			self::assertSame('clm_link_rate_limited', $throttled->get_error_code());
			self::assertSame(429, $throttled->get_error_data()['status']);
			self::assertSame($limit, $db->startTransactions());
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	public function test_extend_session_that_would_add_too_little_is_answered_without_counting(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);
			$db = $this->createExtendWpdb($crypto, 'emergency');
			$GLOBALS['wpdb'] = $db;
			$_COOKIE['clm_emergency_form_session'] = $db->sessionToken;
			$extensionsOption = $this->extendBudgetOptionName($db, 'session_extensions');
			$failuresOption = $this->extendBudgetOptionName($db, 'session_extend_failures');

			$first = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
			self::assertInstanceOf(WP_REST_Response::class, $first);
			$firstData = self::responseData($first);
			self::assertIsArray($firstData);
			self::assertSame(9, $firstData['extensionsRemaining']);
			$counted = $db->abuseControlOptions[$extensionsOption] ?? null;
			self::assertIsString($counted);

			// A second click straight after, or a retry whose first reply was
			// lost, would add seconds: it is answered with the current expiry and
			// uses no extension, no failure-budget slot and no transaction.
			for ($repeat = 0; $repeat < 12; ++$repeat) {
				$again = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
				self::assertInstanceOf(WP_REST_Response::class, $again);
				self::assertSame(200, $again->get_status());
				$data = self::responseData($again);
				self::assertIsArray($data);
				self::assertTrue($data['ok']);
				self::assertSame(9, $data['extensionsRemaining'], 'A call that adds nothing must not use an extension.');
				self::assertSame($firstData['expiresAt'], $data['expiresAt']);
				self::assertGreaterThan(10 * MINUTE_IN_SECONDS, $data['expiresIn']);
				// The cookie is renewed in case the first reply never arrived.
				$headers = self::responseHeaders($again);
				self::assertStringContainsString('Max-Age=' . $data['expiresIn'], $headers['Set-Cookie']);
			}
			self::assertSame(1, $db->extendUpdates);
			self::assertSame(1, $db->startTransactions());
			self::assertSame($counted, $db->abuseControlOptions[$extensionsOption] ?? null);
			self::assertArrayNotHasKey($failuresOption, $db->abuseControlOptions);
			self::assertGreaterThan(0, $db->unlockedInviteReads);

			// With ten minutes or less left an extension adds at least five
			// minutes, so it is counted.
			$db->session->expires_at = gmdate('Y-m-d H:i:s', time() + 9 * MINUTE_IN_SECONDS);
			$second = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
			self::assertInstanceOf(WP_REST_Response::class, $second);
			$secondData = self::responseData($second);
			self::assertIsArray($secondData);
			self::assertSame(8, $secondData['extensionsRemaining']);
			self::assertSame(2, $db->extendUpdates);
			self::assertSame(2, $db->startTransactions());

			// The read never vouches for an invitation that has become
			// unavailable: that call takes the counted path and is refused there.
			$db->invite->disabled = 1;
			$refused = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
			self::assertInstanceOf(WP_Error::class, $refused);
			self::assertSame('clm_link_unavailable', $refused->get_error_code());
			self::assertSame(3, $db->startTransactions());
			self::assertSame(2, $db->extendUpdates);
			self::assertArrayHasKey($failuresOption, $db->abuseControlOptions);
			$db->invite->disabled = 0;

			// When the count cannot be read, the call fails closed on the counted path.
			$db->abuseControlOptions[$extensionsOption] = '{';
			$unreadable = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
			self::assertInstanceOf(WP_Error::class, $unreadable);
			self::assertSame('clm_link_rate_limited', $unreadable->get_error_code());
			self::assertSame(3, $db->startTransactions());
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	public function test_extend_session_rejected_calls_share_a_failure_budget_and_give_their_extension_back(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);
			$db = $this->createExtendWpdb($crypto, 'emergency');
			$db->invite->disabled = 1;
			$GLOBALS['wpdb'] = $db;
			$_COOKIE['clm_emergency_form_session'] = $db->sessionToken;
			$failureLimit = (new ReflectionClass(Public_Forms::class))->getConstant('SESSION_EXTEND_FAILURE_LIMIT');
			self::assertIsInt($failureLimit);
			self::assertGreaterThan(0, $failureLimit);

			for ($attempt = 0; $attempt < $failureLimit; ++$attempt) {
				$rejected = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
				self::assertInstanceOf(WP_Error::class, $rejected);
				self::assertSame('clm_link_unavailable', $rejected->get_error_code());
			}
			self::assertSame($failureLimit, $db->startTransactions());
			self::assertSame(0, $db->extendUpdates);
			// A refused call extended nothing, so it holds no extension.
			self::assertArrayNotHasKey($this->extendBudgetOptionName($db, 'session_extensions'), $db->abuseControlOptions);
			self::assertArrayHasKey($this->extendBudgetOptionName($db, 'session_extend_failures'), $db->abuseControlOptions);

			$throttled = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
			self::assertInstanceOf(WP_Error::class, $throttled);
			self::assertSame('clm_link_rate_limited', $throttled->get_error_code());
			self::assertSame(429, $throttled->get_error_data()['status']);
			self::assertSame($failureLimit, $db->startTransactions(), 'A spent failure budget must stop before START TRANSACTION.');

			// A successful extension gives its failure-budget slot back.
			$freshDb = $this->createExtendWpdb($crypto, 'emergency');
			$GLOBALS['wpdb'] = $freshDb;
			for ($attempt = 0; $attempt < $failureLimit + 2; ++$attempt) {
				$freshDb->session->expires_at = gmdate('Y-m-d H:i:s', time() + 3 * MINUTE_IN_SECONDS);
				self::assertInstanceOf(
					WP_REST_Response::class,
					$service->extend_session($this->makeExtendRequest('emergency', $freshDb->csrfToken))
				);
			}
			self::assertSame($failureLimit + 2, $freshDb->extendUpdates);
			self::assertArrayNotHasKey($this->extendBudgetOptionName($freshDb, 'session_extend_failures'), $freshDb->abuseControlOptions);
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	public function test_extend_session_unauthenticated_or_unavailable_store_calls_never_open_a_transaction(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);
			$db = $this->createExtendWpdb($crypto, 'emergency');
			$GLOBALS['wpdb'] = $db;

			// A made-up but well-formed cookie, or the right cookie with a wrong
			// CSRF value, stops at the nonlocking check and creates no bucket.
			$_COOKIE['clm_emergency_form_session'] = rtrim(strtr(base64_encode(str_repeat("\x77", 32)), '+/', '-_'), '=');
			for ($attempt = 0; $attempt < 30; ++$attempt) {
				$guess = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
				self::assertInstanceOf(WP_Error::class, $guess);
				self::assertSame('clm_link_unavailable', $guess->get_error_code());
			}
			$_COOKIE['clm_emergency_form_session'] = $db->sessionToken;
			$wrongCsrf = $service->extend_session(
				$this->makeExtendRequest('emergency', rtrim(strtr(base64_encode(str_repeat("\x99", 32)), '+/', '-_'), '='))
			);
			self::assertInstanceOf(WP_Error::class, $wrongCsrf);
			self::assertSame('clm_link_unavailable', $wrongCsrf->get_error_code());
			self::assertSame(0, $db->startTransactions());
			self::assertArrayNotHasKey($this->extendBudgetOptionName($db, 'session_extend_failures'), $db->abuseControlOptions);
			self::assertArrayNotHasKey($this->extendBudgetOptionName($db, 'session_extensions'), $db->abuseControlOptions);

			// Extensions cannot be counted while the store is unavailable, so the
			// call fails closed before any transaction.
			$db->denyAbuseLocks = true;
			$unavailable = $service->extend_session($this->makeExtendRequest('emergency', $db->csrfToken));
			self::assertInstanceOf(WP_Error::class, $unavailable);
			self::assertSame('clm_link_rate_limited', $unavailable->get_error_code());
			self::assertSame(429, $unavailable->get_error_data()['status']);
			self::assertSame(0, $db->startTransactions());
			self::assertSame(0, $db->extendUpdates);
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	public function test_extended_sessions_hold_the_per_invitation_cap_only_for_their_first_fifteen_minutes(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$_SERVER['REMOTE_ADDR'] = '198.51.100.140';
		unset($_SERVER['HTTP_X_FORWARDED_FOR']);
		$service = new Public_Forms(new CLM\OverseerSuite\Crypto());
		$token = rtrim(strtr(base64_encode(str_repeat("\x41", 32)), '+/', '-_'), '=');
		$request = new WP_REST_Request('POST', '/clm/v1/public/session');
		$request->set_header('content-type', 'application/json');
		$request->set_header('origin', 'https://example.test');
		$request->set_header('sec-fetch-site', 'same-origin');
		$request->set_body((string) json_encode(array('purpose' => 'emergency', 'token' => $token)));
		$now = time();
		$session = static fn (int $createdAgo, int $expiresIn): array => array(
			'invite_id'   => 'invite-cap-1',
			'purpose'     => 'emergency',
			'created_at'  => gmdate('Y-m-d H:i:s', $now - $createdAgo),
			'expires_at'  => gmdate('Y-m-d H:i:s', $now + $expiresIn),
			'consumed_at' => null,
		);

		// Three sessions opened 20 minutes ago and extended are still usable,
		// but they no longer hold the invitation's three places.
		$db = new PublicFormsSessionCapWpdb(
			array(
				$session(20 * MINUTE_IN_SECONDS, 10 * MINUTE_IN_SECONDS),
				$session(40 * MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS),
				$session(16 * MINUTE_IN_SECONDS, 14 * MINUTE_IN_SECONDS),
			)
		);
		$GLOBALS['wpdb'] = $db;
		$opened = $service->exchange_session($request);
		self::assertInstanceOf(WP_REST_Response::class, $opened);
		self::assertSame(200, $opened->get_status());
		self::assertCount(4, $db->sessions, 'The cleanup must keep live extended sessions.');
		$available = new ReflectionMethod(Public_Forms::class, 'invite_hash_is_available_for_exchange');
		$hash = (new ReflectionMethod(Public_Forms::class, 'credential_hash'))->invoke(null, 'invite', $token);
		self::assertTrue($available->invoke($service, 'emergency', $hash), 'The saturated-source precheck must use the same cap.');

		// Three sessions opened in the last 15 minutes still fill the cap.
		$db = new PublicFormsSessionCapWpdb(
			array(
				$session(2 * MINUTE_IN_SECONDS, 13 * MINUTE_IN_SECONDS),
				$session(14 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS),
				$session(MINUTE_IN_SECONDS, 14 * MINUTE_IN_SECONDS),
				$session(30 * MINUTE_IN_SECONDS, 0 - MINUTE_IN_SECONDS),
			)
		);
		$GLOBALS['wpdb'] = $db;
		$full = $service->exchange_session($request);
		self::assertInstanceOf(WP_Error::class, $full);
		self::assertSame('clm_link_unavailable', $full->get_error_code());
		self::assertSame(403, $full->get_error_data()['status']);
		self::assertContains('ROLLBACK', $db->queries);
		self::assertFalse($available->invoke($service, 'emergency', $hash));

		// Two fresh sessions and an old extended one leave one place.
		$db = new PublicFormsSessionCapWpdb(
			array(
				$session(2 * MINUTE_IN_SECONDS, 13 * MINUTE_IN_SECONDS),
				$session(5 * MINUTE_IN_SECONDS, 10 * MINUTE_IN_SECONDS),
				$session(25 * MINUTE_IN_SECONDS, 12 * MINUTE_IN_SECONDS),
			)
		);
		$GLOBALS['wpdb'] = $db;
		self::assertInstanceOf(WP_REST_Response::class, $service->exchange_session($request));
		$again = $service->exchange_session($request);
		self::assertInstanceOf(WP_Error::class, $again);
		self::assertSame('clm_link_unavailable', $again->get_error_code());
		self::assertCount(4, $db->sessions);
	}

	public function test_post_decryption_validation_errors_return_structured_400_field_map(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);

			// Emergency form: invalid phone, half-filled coordinate pair, and whitespace-only required text.
			$db = $this->createExtendWpdb($crypto, 'emergency');
			$GLOBALS['wpdb'] = $db;
			$_COOKIE['clm_emergency_form_session'] = $db->sessionToken;

			$invalidAddress = array(
				'line1'      => '14 Oak Street',
				'line2'      => '',
				'unit'       => '',
				'suburb'     => '',
				'city'       => 'Springfield',
				'province'   => '',
				'postalCode' => '',
				'country'    => 'Australia',
				'latitude'   => 34.0522,
				'longitude'  => null,
			);
			$validAddress = array(
				'line1'      => '14 Oak Street',
				'line2'      => '',
				'unit'       => '',
				'suburb'     => '',
				'city'       => 'Springfield',
				'province'   => '',
				'postalCode' => '',
				'country'    => 'Australia',
				'latitude'   => null,
				'longitude'  => null,
			);
			$emergencyPayload = array(
				'contactName'                  => '   ',
				'contactPhone'                 => '555-0148 (cell)',
				'contactEmail'                 => '',
				'currentAddress'               => $invalidAddress,
				'emergencyContactName'         => 'David Chen',
				'emergencyContactRelationship' => '',
				'emergencyContactPhone'        => '0412 555 019',
				'emergencyContactEmail'        => '',
				'emergencyAddress'             => $validAddress,
				'additionalNotes'              => '',
				'consentName'                  => 'Elena Ramirez',
				'consentAccepted'              => true,
			);
			$emergencyRequest = $this->makeEncryptedSubmissionRequest(
				$service,
				$db,
				'emergency',
				'/clm/v1/public/emergency',
				$emergencyPayload
			);
			$emergencyResult = $service->submit_emergency($emergencyRequest);

			self::assertInstanceOf(WP_Error::class, $emergencyResult);
			self::assertSame('clm_validation_failed', $emergencyResult->get_error_code());
			$data = $emergencyResult->get_error_data();
			self::assertIsArray($data);
			self::assertSame(400, $data['status']);
			self::assertIsArray($data['fields']);
			self::assertArrayHasKey('contactName', $data['fields']);
			self::assertArrayHasKey('contactPhone', $data['fields']);
			self::assertArrayHasKey('currentAddress.longitude', $data['fields']);
			self::assertStringContainsString('5 to 40', $data['fields']['contactPhone']);
			self::assertStringContainsString('latitude and longitude', $data['fields']['currentAddress.longitude']);
			self::assertContains('ROLLBACK', $db->queries);
			self::assertSame(1, $db->session->attempts);

			// Deletion request: whitespace-only requesterName.
			$deletionRequest = $this->makeEncryptedSubmissionRequest(
				$service,
				$db,
				'emergency',
				'/clm/v1/public/emergency/deletion-request',
				array(
					'requesterName'    => " \t ",
					'requesterContact' => '0412 555 019',
					'reason'           => '',
				)
			);
			$deletionResult = $service->submit_deletion_request($deletionRequest);
			self::assertInstanceOf(WP_Error::class, $deletionResult);
			self::assertSame('clm_validation_failed', $deletionResult->get_error_code());
			$deletionData = $deletionResult->get_error_data();
			self::assertIsArray($deletionData);
			self::assertSame(400, $deletionData['status']);
			self::assertArrayHasKey('requesterName', $deletionData['fields']);

			// Talk confirmation: hasMedia checked with whitespace-only mediaNotes.
			$talkDb = $this->createExtendWpdb($crypto, 'talk');
			$GLOBALS['wpdb'] = $talkDb;
			$_COOKIE['clm_talk_form_session'] = $talkDb->sessionToken;
			$talkRequest = $this->makeEncryptedSubmissionRequest(
				$service,
				$talkDb,
				'talk',
				'/clm/v1/public/talk-confirmation',
				array(
					'talkNumber'  => 42,
					'title'       => 'Faith in Action',
					'songNumber'  => 15,
					'contact'     => '',
					'hasMedia'    => true,
					'mediaNotes'  => '   ',
					'hospitality' => false,
					'notes'       => '',
				)
			);
			$talkResult = $service->submit_talk_confirmation($talkRequest);
			self::assertInstanceOf(WP_Error::class, $talkResult);
			self::assertSame('clm_validation_failed', $talkResult->get_error_code());
			$talkData = $talkResult->get_error_data();
			self::assertIsArray($talkData);
			self::assertSame(400, $talkData['status']);
			self::assertArrayHasKey('mediaNotes', $talkData['fields']);
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	public function test_pre_decryption_expired_session_and_schema_key_failures_preserve_generic_errors(): void {
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$cookieBackup = $_COOKIE;
		try {
			$crypto = new CLM\OverseerSuite\Crypto();
			$service = new Public_Forms($crypto);
			$db = $this->createExtendWpdb($crypto, 'emergency');
			$GLOBALS['wpdb'] = $db;
			$_COOKIE['clm_emergency_form_session'] = $db->sessionToken;

			// 1. Tampered envelope returns generic 400 without fields map.
			$tamperedRequest = new WP_REST_Request('POST', '/clm/v1/public/emergency/deletion-request');
			$tamperedRequest->set_header('content-type', 'application/json');
			$tamperedRequest->set_header('origin', 'https://example.test');
			$tamperedRequest->set_header('sec-fetch-site', 'same-origin');
			$tamperedRequest->set_header('x-clm-csrf', $db->csrfToken);
			$tamperedRequest->set_body(
				(string) json_encode(
					array(
						'envelope' => array(
							'v'          => 1,
							'alg'        => 'A256GCM-HKDF-SHA256',
							'iv'         => rtrim(strtr(base64_encode(str_repeat("\x11", 12)), '+/', '-_'), '='),
							'ciphertext' => rtrim(strtr(base64_encode(str_repeat("\x22", 32)), '+/', '-_'), '='),
						),
					),
					JSON_THROW_ON_ERROR
				)
			);
			$tamperedResult = $service->submit_deletion_request($tamperedRequest);
			self::assertInstanceOf(WP_Error::class, $tamperedResult);
			self::assertSame('clm_invalid_request', $tamperedResult->get_error_code());
			self::assertSame(400, $tamperedResult->get_error_data()['status']);
			self::assertArrayNotHasKey('fields', $tamperedResult->get_error_data());

			// 2. Schema-key mismatch (unexpected key) returns generic 400 without fields map.
			$schemaRequest = $this->makeEncryptedSubmissionRequest(
				$service,
				$db,
				'emergency',
				'/clm/v1/public/emergency/deletion-request',
				array(
					'requesterName'    => 'Jane Smith',
					'requesterContact' => '0412 555 019',
					'reason'           => '',
					'unexpectedKey'    => 'smuggled',
				)
			);
			$schemaResult = $service->submit_deletion_request($schemaRequest);
			self::assertInstanceOf(WP_Error::class, $schemaResult);
			self::assertSame('clm_invalid_request', $schemaResult->get_error_code());
			self::assertSame(400, $schemaResult->get_error_data()['status']);
			self::assertArrayNotHasKey('fields', $schemaResult->get_error_data());

			// 3. Expired session returns generic 403 without fields map.
			$db->session->expires_at = gmdate('Y-m-d H:i:s', time() - 10);
			$expiredRequest = $this->makeEncryptedSubmissionRequest(
				$service,
				$db,
				'emergency',
				'/clm/v1/public/emergency/deletion-request',
				array(
					'requesterName'    => 'Jane Smith',
					'requesterContact' => '0412 555 019',
					'reason'           => '',
				)
			);
			$expiredResult = $service->submit_deletion_request($expiredRequest);
			self::assertInstanceOf(WP_Error::class, $expiredResult);
			self::assertSame('clm_link_unavailable', $expiredResult->get_error_code());
			self::assertSame(403, $expiredResult->get_error_data()['status']);
			self::assertArrayNotHasKey('fields', $expiredResult->get_error_data());
		} finally {
			$_COOKIE = $cookieBackup;
		}
	}

	/** @param array<string,mixed> $payload */
	private function makeEncryptedSubmissionRequest(
		Public_Forms $service,
		PublicFormsExtendWpdb $db,
		string $purpose,
		string $route,
		array $payload
	): WP_REST_Request {
		$aadMethod = new ReflectionMethod(Public_Forms::class, 'transport_aad');
		$groupId = 'emergency' === $purpose ? 7 : null;
		$aad = $aadMethod->invoke($service, $purpose, (string) $db->session->id, (string) $db->session->target_id, $groupId);
		self::assertIsString($aad);
		$iv = str_repeat("\x11", 12);
		$tag = '';
		$ciphertext = openssl_encrypt(
			(string) json_encode($payload, JSON_THROW_ON_ERROR),
			'aes-256-gcm',
			$db->transportKeyRaw,
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			$aad
		);
		self::assertIsString($ciphertext);
		$envelope = array(
			'v'          => 1,
			'alg'        => 'A256GCM-HKDF-SHA256',
			'iv'         => rtrim(strtr(base64_encode($iv), '+/', '-_'), '='),
			'ciphertext' => rtrim(strtr(base64_encode($ciphertext . $tag), '+/', '-_'), '='),
		);
		$request = new WP_REST_Request('POST', $route);
		$request->set_header('content-type', 'application/json');
		$request->set_header('origin', 'https://example.test');
		$request->set_header('sec-fetch-site', 'same-origin');
		$request->set_header('x-clm-csrf', $db->csrfToken);
		$request->set_body((string) json_encode(array('envelope' => $envelope), JSON_THROW_ON_ERROR));
		return $request;
	}

	private function extendBudgetOptionName(PublicFormsExtendWpdb $db, string $kind): string {
		$key = (new ReflectionMethod(Public_Forms::class, 'session_budget_key'))->invoke(null, $kind, (string) $db->session->session_hash);
		self::assertIsString($key);
		$digest = (new ReflectionMethod(Abuse_Control_Store::class, 'digest'))->invoke(null, 'public_forms', $key);
		self::assertIsString($digest);
		return 'clm_overseer_abuse_state_' . $digest;
	}

	private function makeExtendRequest(string $purpose, string $csrfToken): WP_REST_Request {
		$request = new WP_REST_Request('POST', '/clm/v1/public/session/extend');
		$request->set_header('content-type', 'application/json');
		$request->set_header('origin', 'https://example.test');
		$request->set_header('sec-fetch-site', 'same-origin');
		$request->set_header('x-clm-csrf', $csrfToken);
		$request->set_body((string) json_encode(array('purpose' => $purpose), JSON_THROW_ON_ERROR));
		return $request;
	}

	private function createExtendWpdb(CLM\OverseerSuite\Crypto $crypto, string $purpose): PublicFormsExtendWpdb {
		$sessionToken = rtrim(strtr(base64_encode(str_repeat("\x31", 32)), '+/', '-_'), '=');
		$csrfToken = rtrim(strtr(base64_encode(str_repeat("\x52", 32)), '+/', '-_'), '=');
		$transportKeyRaw = str_repeat("\x73", 32);
		$sessionId = 'session-extend-1';
		$groupId = 'emergency' === $purpose ? 7 : null;
		$hashMethod = new ReflectionMethod(Public_Forms::class, 'credential_hash');
		$sessionHash = $hashMethod->invoke(null, 'session', $sessionToken);
		$csrfHash = $hashMethod->invoke(null, 'csrf', $csrfToken);
		self::assertIsString($sessionHash);
		self::assertIsString($csrfHash);

		$wrappedTransportKey = $crypto->encrypt(
			rtrim(strtr(base64_encode($transportKeyRaw), '+/', '-_'), '='),
			'public_session_transport',
			$sessionId,
			$groupId
		);
		$now = time();
		$session = (object) array(
			'id'                      => $sessionId,
			'session_hash'            => $sessionHash,
			'csrf_hash'               => $csrfHash,
			'purpose'                 => $purpose,
			'invite_id'               => 'invite-extend-1',
			'target_id'               => 'emergency' === $purpose ? 'family-1' : 'talk-1',
			'group_id'                => $groupId,
			'transport_key_encrypted' => $wrappedTransportKey,
			'notice_version'          => 'emergency-consent-wp-v1',
			'notice_hash'             => str_repeat('a', 64),
			'created_at'              => gmdate('Y-m-d H:i:s', $now - 10 * MINUTE_IN_SECONDS),
			'expires_at'              => gmdate('Y-m-d H:i:s', $now + 5 * MINUTE_IN_SECONDS),
			'consumed_at'             => null,
			'attempts'                => 0,
		);
		$invite = (object) array(
			'id'         => 'invite-extend-1',
			'target_id'  => 'emergency' === $purpose ? 'family-1' : 'talk-1',
			'group_id'   => $groupId,
			'expires_at' => gmdate('Y-m-d H:i:s', $now + 7 * DAY_IN_SECONDS),
			'disabled'   => 0,
			'max_uses'   => 2,
			'use_count'  => 0,
		);

		return new PublicFormsExtendWpdb($sessionToken, $csrfToken, $transportKeyRaw, $session, $invite);
	}

	private static function responseData(WP_REST_Response $response): mixed {
		if (method_exists($response, 'get_data')) {
			return $response->get_data();
		}
		$property = new ReflectionProperty($response, 'data');
		return $property->getValue($response);
	}

	/** @return array<string,string> */
	private static function responseHeaders(WP_REST_Response $response): array {
		if (method_exists($response, 'get_headers')) {
			/** @var array<string,string> */
			return $response->get_headers();
		}
		$property = new ReflectionProperty($response, 'headers');
		/** @var array<string,string> */
		return $property->getValue($response);
	}

	private function publicAbuseState(PublicFormsRateLimitWpdb $db, string $key): array|false {
		$name = $this->publicAbuseOptionName($key, 'state');
		$raw = $db->abuseControlOptions[$name] ?? null;
		return is_string($raw) ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : false;
	}

	/** @param array<string,int> $reservations */
	private function storePublicAbuseState(PublicFormsRateLimitWpdb $db, string $key, array $reservations): void {
		$window = (new ReflectionClass(Public_Forms::class))->getConstant('ABUSE_CONTROL_WINDOW');
		self::assertIsInt($window);
		$expiresAt = max($reservations) + $window;
		$db->abuseControlOptions[$this->publicAbuseOptionName($key, 'state')] = (string) json_encode(
			array('version' => 1, 'expiresAt' => $expiresAt, 'reservations' => $reservations),
			JSON_THROW_ON_ERROR
		);
		$db->abuseControlOptions[$this->publicAbuseOptionName($key, 'timeout')] = (string) $expiresAt;
	}

	private function publicAbuseOptionName(string $key, string $kind): string {
		$digest = (new ReflectionMethod(Abuse_Control_Store::class, 'digest'))->invoke(null, 'public_forms', $key);
		self::assertIsString($digest);
		return 'clm_overseer_abuse_' . $kind . '_' . $digest;
	}

	private static function methodSource(string $class, string $method): string {
		$reflection = new ReflectionMethod($class, $method);
		$file = $reflection->getFileName();
		self::assertIsString($file);
		$lines = file($file);
		self::assertIsArray($lines);

		return implode(
			'',
			array_slice(
				$lines,
				$reflection->getStartLine() - 1,
				$reflection->getEndLine() - $reflection->getStartLine() + 1
			)
		);
	}

	private static function position(string $source, string $needle): int {
		$position = strpos($source, $needle);
		self::assertIsInt($position, 'Expected method source to contain: ' . $needle);

		return $position;
	}
}

final class PublicFormsAuditWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var list<array<string,mixed>> */
	public array $inserts = array();
	/** @var array<string,string> */
	public array $abuseControlOptions = array();
	/** @var array<string,list<mixed>> */
	private array $prepared = array();
	private int $sequence = 0;

	public function __construct(private readonly bool $succeed) {}

	public function prepare(string $query, mixed ...$args): string {
		$key = $query . ' /*public-audit-' . ++$this->sequence . '*/';
		$this->prepared[$key] = $args;
		return $key;
	}

	public function get_var(string $query): mixed {
		if ('SELECT DATABASE()' === $query) {
			return 'clm_test';
		}
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'SELECT option_value FROM %i WHERE option_name = %s')) {
			return $this->abuseControlOptions[(string) ($args[1] ?? '')] ?? null;
		}
		return str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(') ? '1' : null;
	}

	/** @return list<array{option_name:string,option_value:string}> */
	public function get_results(string $query, mixed $output = null): array {
		unset($query, $output);
		return array();
	}

	public function query(string $query): int|false {
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'INSERT INTO %i (option_name, option_value, autoload)')) {
			$name = (string) ($args[1] ?? '');
			$value = (string) ($args[2] ?? '');
			$changed = ! isset($this->abuseControlOptions[$name]) || $this->abuseControlOptions[$name] !== $value;
			$this->abuseControlOptions[$name] = $value;
			return $changed ? 1 : 0;
		}
		if (str_contains($query, 'DELETE FROM %i WHERE option_name = %s')) {
			$name = (string) ($args[1] ?? '');
			$existed = isset($this->abuseControlOptions[$name]);
			unset($this->abuseControlOptions[$name]);
			return $existed ? 1 : 0;
		}
		return 0;
	}

	public function esc_like(string $value): string {
		return addcslashes($value, '_%\\');
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($table, $formats);
		$this->inserts[] = $data;
		if (! $this->succeed) {
			return false;
		}
		$this->insert_id = count($this->inserts);
		return 1;
	}
}

final class PublicFormsRateLimitWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public bool $availableInvite = false;
	public mixed $activeSessionCount = '0';
	public int $availabilityChecks = 0;
	public bool $denyAbuseLocks = false;
	/** @var list<string> */
	public array $queries = array();
	/** @var array<string,string> */
	public array $abuseControlOptions = array();
	/** @var array<string,list<mixed>> */
	private array $prepared = array();
	private int $sequence = 0;

	public function prepare(string $query, mixed ...$args): string {
		$key = $query . ' /*public-rate-' . ++$this->sequence . '*/';
		$this->prepared[$key] = $args;
		return $key;
	}

	public function get_var(string $query): mixed {
		if ('SELECT DATABASE()' === $query) {
			return 'clm_test';
		}
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'SELECT option_value FROM %i WHERE option_name = %s')) {
			return $this->abuseControlOptions[(string) ($args[1] ?? '')] ?? null;
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			return $this->denyAbuseLocks && str_contains($query, 'GET_LOCK(') ? '0' : '1';
		}
		if (str_contains($query, 'SELECT COUNT(*) FROM %i')) {
			return $this->activeSessionCount;
		}
		return null;
	}

	/** @return list<array{option_name:string,option_value:string}> */
	public function get_results(string $query, mixed $output = null): array {
		unset($query, $output);
		return array();
	}

	public function get_row(string $query, mixed $output = null): object|array|null {
		unset($output);
		if (str_contains($query, 'WHERE token_hash = %s')) {
			if (str_contains($query, 'FOR UPDATE')) {
				return null;
			}
			++$this->availabilityChecks;
			return $this->availableInvite
				? (object) array(
					'id' => 'invite-1',
					'target_id' => 'talk-1',
					'group_id' => null,
					'expires_at' => '2040-01-01 00:00:00',
					'disabled' => 0,
					'max_uses' => 1,
					'use_count' => 0,
				)
				: null;
		}
		if (str_contains($query, 'SELECT date, status FROM %i')) {
			return array(
				'date' => '2030-04-11',
				'status' => 'invited',
			);
		}
		return null;
	}

	public function query(string $query): int {
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'INSERT INTO %i (option_name, option_value, autoload)')) {
			$name = (string) ($args[1] ?? '');
			$value = (string) ($args[2] ?? '');
			$changed = ! isset($this->abuseControlOptions[$name]) || $this->abuseControlOptions[$name] !== $value;
			$this->abuseControlOptions[$name] = $value;
			return $changed ? 1 : 0;
		}
		if (str_contains($query, 'DELETE FROM %i WHERE option_name = %s')) {
			$name = (string) ($args[1] ?? '');
			$existed = isset($this->abuseControlOptions[$name]);
			unset($this->abuseControlOptions[$name]);
			return $existed ? 1 : 0;
		}
		$this->queries[] = $query;
		return 1;
	}

	public function esc_like(string $value): string {
		return addcslashes($value, '_%\\');
	}
}

final class PublicFormsConsumeWpdb {
	public string $prefix = 'wp_';
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$this->prepared[] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $query;
	}

	public function query(string $query): int {
		unset($query);
		return 1;
	}
}

final class EmergencyActiveInviteWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insertCalls = 0;
	public bool $activeInviteChecked = false;
	/** @var list<string> */
	public array $queries = array();

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		return array(7);
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, mixed $output = null): ?array {
		unset($output);
		$this->queries[] = $query;
		if (
			str_contains($query, 'SELECT * FROM %i WHERE id = %s')
			|| str_contains($query, 'SELECT id, group_id FROM %i WHERE id = %s FOR UPDATE')
		) {
			return array(
				'id'       => 'family-1',
				'group_id' => 7,
			);
		}
		return null;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if (str_contains($query, 'expires_at > UTC_TIMESTAMP()')) {
			$this->activeInviteChecked = true;
			return 'invite-active';
		}
		return null;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data): int {
		unset($table, $data);
		++$this->insertCalls;
		return 1;
	}

	public function query(string $query): int {
		$this->queries[] = $query;
		return 1;
	}
}

final class PublicFormsExtendWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public int $insert_id = 0;
	public int $extendUpdates = 0;
	public int $unlockedInviteReads = 0;
	public bool $denyAbuseLocks = false;
	/** @var list<string> */
	public array $queries = array();
	/** @var array<string,string> */
	public array $abuseControlOptions = array();
	/** @var array<string,list<mixed>> */
	private array $prepared = array();
	private int $sequence = 0;

	public function __construct(
		public readonly string $sessionToken,
		public readonly string $csrfToken,
		public readonly string $transportKeyRaw,
		public object $session,
		public object $invite
	) {}

	public function prepare(string $query, mixed ...$args): string {
		$key = $query . ' /*public-extend-' . ++$this->sequence . '*/';
		$this->prepared[$key] = $args;
		return $key;
	}

	public function get_var(string $query): mixed {
		if ('SELECT DATABASE()' === $query) {
			return 'clm_test';
		}
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'SELECT option_value FROM %i WHERE option_name = %s')) {
			return $this->abuseControlOptions[(string) ($args[1] ?? '')] ?? null;
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			return $this->denyAbuseLocks && str_contains($query, 'GET_LOCK(') ? '0' : '1';
		}
		if (str_contains($query, 'FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL')) {
			return (string) ($this->invite->group_id ?? '');
		}
		return null;
	}

	public function startTransactions(): int {
		return count(array_keys($this->queries, 'START TRANSACTION', true));
	}

	/** @return list<array{option_name:string,option_value:string}> */
	public function get_results(string $query, mixed $output = null): array {
		unset($query, $output);
		return array();
	}

	public function get_row(string $query, mixed $output = null): ?object {
		unset($output);
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'WHERE session_hash = %s')) {
			return (string) ($args[1] ?? '') === (string) $this->session->session_hash ? clone $this->session : null;
		}
		if (str_contains($query, 'WHERE id = %s LIMIT 1') && str_contains($query, 'max_uses')) {
			if (! str_contains($query, 'FOR UPDATE')) {
				++$this->unlockedInviteReads;
			}
			return (string) ($args[1] ?? '') === (string) $this->invite->id ? clone $this->invite : null;
		}
		if (str_contains($query, 'SELECT id,group_id FROM %i WHERE id = %s LIMIT 1 FOR UPDATE')) {
			return (object) array(
				'id'       => (string) $this->invite->target_id,
				'group_id' => (int) $this->invite->group_id,
			);
		}
		return null;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int {
		unset($table, $data, $formats);
		++$this->insert_id;
		return 1;
	}

	public function query(string $query): int {
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'INSERT INTO %i (option_name, option_value, autoload)')) {
			$name = (string) ($args[1] ?? '');
			$value = (string) ($args[2] ?? '');
			$changed = ! isset($this->abuseControlOptions[$name]) || $this->abuseControlOptions[$name] !== $value;
			$this->abuseControlOptions[$name] = $value;
			return $changed ? 1 : 0;
		}
		if (str_contains($query, 'DELETE FROM %i WHERE option_name = %s')) {
			$name = (string) ($args[1] ?? '');
			$existed = isset($this->abuseControlOptions[$name]);
			unset($this->abuseControlOptions[$name]);
			return $existed ? 1 : 0;
		}
		$this->queries[] = $query;
		if (str_contains($query, 'UPDATE %i SET expires_at = %s, last_seen_at = %s')) {
			$this->session->expires_at = (string) ($args[1] ?? $this->session->expires_at);
			++$this->extendUpdates;
			return 1;
		}
		if (str_contains($query, 'UPDATE %i SET attempts = attempts + 1')) {
			$this->session->attempts = (int) $this->session->attempts + 1;
			return 1;
		}
		if (str_contains($query, 'UPDATE %i SET consumed_at = %s')) {
			$this->session->consumed_at = (string) ($args[1] ?? '');
			return 1;
		}
		if (str_contains($query, 'UPDATE %i SET use_count = use_count + 1')) {
			$this->invite->use_count = (int) $this->invite->use_count + 1;
			return 1;
		}
		return 1;
	}

	public function esc_like(string $value): string {
		return addcslashes($value, '_%\\');
	}
}

/** Session-row double for the per-invitation live-session cap. */
final class PublicFormsSessionCapWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var list<string> */
	public array $queries = array();
	/** @var array<string,string> */
	public array $abuseControlOptions = array();
	/** @var array<string,list<mixed>> */
	private array $prepared = array();
	private int $sequence = 0;

	/** @param list<array<string,mixed>> $sessions */
	public function __construct(public array $sessions) {}

	public function prepare(string $query, mixed ...$args): string {
		$key = $query . ' /*public-cap-' . ++$this->sequence . '*/';
		$this->prepared[$key] = $args;
		return $key;
	}

	public function get_var(string $query): mixed {
		if ('SELECT DATABASE()' === $query) {
			return 'clm_test';
		}
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'SELECT option_value FROM %i WHERE option_name = %s')) {
			return $this->abuseControlOptions[(string) ($args[1] ?? '')] ?? null;
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			return '1';
		}
		if (str_contains($query, 'SELECT COUNT(*) FROM %i WHERE invite_id = %s AND purpose = %s AND consumed_at IS NULL AND expires_at > %s')) {
			// Apply exactly the conditions the query states.
			$countsCreatedAt = str_contains($query, 'AND created_at > %s');
			$count = 0;
			foreach ($this->sessions as $session) {
				if (
					(string) $session['invite_id'] === (string) $args[1]
					&& (string) $session['purpose'] === (string) $args[2]
					&& null === $session['consumed_at']
					&& (string) $session['expires_at'] > (string) $args[3]
					&& (! $countsCreatedAt || (string) $session['created_at'] > (string) $args[4])
				) {
					++$count;
				}
			}
			return (string) $count;
		}
		if (str_contains($query, 'INNER JOIN')) {
			return 'family-1';
		}
		if (str_contains($query, 'FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL')) {
			return '7';
		}
		return null;
	}

	/** @return list<array{option_name:string,option_value:string}> */
	public function get_results(string $query, mixed $output = null): array {
		unset($query, $output);
		return array();
	}

	public function get_row(string $query, mixed $output = null): ?object {
		unset($output);
		if (str_contains($query, 'WHERE token_hash = %s')) {
			return (object) array(
				'id'         => 'invite-cap-1',
				'target_id'  => 'family-1',
				'group_id'   => 7,
				'expires_at' => gmdate('Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS),
				'disabled'   => 0,
				'max_uses'   => 1,
				'use_count'  => 0,
			);
		}
		if (str_contains($query, 'SELECT id,group_id FROM %i WHERE id = %s LIMIT 1 FOR UPDATE')) {
			return (object) array(
				'id'       => 'family-1',
				'group_id' => 7,
			);
		}
		return null;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int {
		unset($table, $formats);
		$this->sessions[] = array(
			'invite_id'   => (string) $data['invite_id'],
			'purpose'     => (string) $data['purpose'],
			'created_at'  => (string) $data['created_at'],
			'expires_at'  => (string) $data['expires_at'],
			'consumed_at' => $data['consumed_at'],
		);
		++$this->insert_id;
		return 1;
	}

	public function query(string $query): int {
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'INSERT INTO %i (option_name, option_value, autoload)')) {
			$this->abuseControlOptions[(string) ($args[1] ?? '')] = (string) ($args[2] ?? '');
			return 1;
		}
		if (str_contains($query, 'DELETE FROM %i WHERE option_name = %s')) {
			unset($this->abuseControlOptions[(string) ($args[1] ?? '')]);
			return 1;
		}
		$this->queries[] = $query;
		if (str_contains($query, 'DELETE FROM %i WHERE invite_id = %s AND purpose = %s AND (expires_at <= %s OR consumed_at IS NOT NULL)')) {
			$before = count($this->sessions);
			$this->sessions = array_values(array_filter(
				$this->sessions,
				static fn (array $session): bool => ! (
					(string) $session['invite_id'] === (string) $args[1]
					&& (string) $session['purpose'] === (string) $args[2]
					&& ((string) $session['expires_at'] <= (string) $args[3] || null !== $session['consumed_at'])
				)
			));
			return $before - count($this->sessions);
		}
		if (str_contains($query, 'DELETE FROM %i WHERE expires_at < %s')) {
			$this->sessions = array_values(array_filter(
				$this->sessions,
				static fn (array $session): bool => (string) $session['expires_at'] >= (string) $args[1]
			));
		}
		return 1;
	}

	public function esc_like(string $value): string {
		return addcslashes($value, '_%\\');
	}
}
