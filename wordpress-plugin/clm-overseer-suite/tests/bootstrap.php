<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/wordpress-stub/');
define('KB_IN_BYTES', 1024);
define('MB_IN_BYTES', 1024 * 1024);
define('GB_IN_BYTES', 1024 * 1024 * 1024);
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('ARRAY_A', 'ARRAY_A');
define('CLM_DATA_KEY', 'base64:' . base64_encode(str_repeat("\x11", 32)));
define('CLM_TOKEN_KEY', 'hex:' . bin2hex(str_repeat("\x22", 32)));
define('CLM_DATA_KEY_ID', 'unit-test-key');
define('CLM_TRUSTED_PROXY_IPS', array('192.0.2.10'));
define('CLM_OVERSEER_SUITE_TESTING', true);

$GLOBALS['wpdb'] = new class() {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
	}

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	public function esc_like(string $value): string {
		return $value;
	}

	public function get_var(string $query): mixed {
		if (str_contains($query, 'SELECT DATABASE()')) {
			return 'clm_test';
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			return '1';
		}
		if (str_contains($query, 'SELECT option_value FROM') && str_contains($query, 'option_name =')) {
			return $GLOBALS['clm_test_options']['clm_overseer_suite_db_version'] ?? null;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, mixed $output = null): array {
		unset($query, $output);
		return array();
	}

	public function query(string $query): int|false {
		unset($query);
		return 0;
	}
};

$GLOBALS['clm_test_users'] = array();
$GLOBALS['clm_test_clean_user_cache_calls'] = array();
$GLOBALS['clm_test_clean_user_cache_hook'] = null;
$GLOBALS['clm_test_site_memberships'] = array();
$GLOBALS['clm_test_get_users_calls'] = array();
$GLOBALS['clm_test_get_users_error'] = '';
$GLOBALS['clm_test_user_can_overrides'] = array();
$GLOBALS['clm_test_current_user_id'] = 0;
$GLOBALS['clm_test_user_meta'] = array();
$GLOBALS['clm_test_user_meta_updates'] = array();
$GLOBALS['clm_test_user_meta_deletes'] = array();
$GLOBALS['clm_test_user_meta_write_failure'] = false;
$GLOBALS['clm_test_actions'] = array();
$GLOBALS['clm_test_filters'] = array();
$GLOBALS['clm_test_ssl'] = true;
$GLOBALS['clm_test_session_token'] = '';
$GLOBALS['clm_test_auth_cookie_user_id'] = null;
$GLOBALS['clm_test_invalid_session_tokens'] = array();
$GLOBALS['clm_test_sessions'] = array();
$GLOBALS['clm_test_session_destructions'] = array();
$GLOBALS['clm_test_transients'] = array();
$GLOBALS['clm_test_options'] = array(
	'clm_overseer_suite_site_uuid' => '123e4567-e89b-42d3-a456-426614174000',
);
$GLOBALS['clm_test_query_vars'] = array();
$GLOBALS['clm_test_option_adds'] = array();
$GLOBALS['clm_test_option_updates'] = array();
$GLOBALS['clm_test_option_write_failure'] = false;
$GLOBALS['clm_test_scheduled'] = array();
$GLOBALS['clm_test_schedule_failures'] = array();
$GLOBALS['clm_test_cron_clear_calls'] = 0;
$GLOBALS['clm_test_cron_clear_throw_on_call'] = null;
$GLOBALS['clm_test_cron_clear_results'] = array();
$GLOBALS['clm_test_cron_clear_attempts'] = array();
$GLOBALS['clm_test_admin_menus'] = array();
$GLOBALS['clm_test_admin_submenus'] = array();
$GLOBALS['clm_test_removed_admin_submenus'] = array();
$GLOBALS['clm_test_users_pages'] = array();
$GLOBALS['clm_test_timezone'] = 'UTC';
$GLOBALS['clm_test_now'] = '2030-01-01 12:00:00';
$GLOBALS['clm_test_congregation_profile'] = array();
$GLOBALS['clm_test_wp_mail'] = array(
	'calls' => array(),
	'fire_failure' => false,
	'on_call' => null,
	'result' => true,
	'throw' => false,
);
$GLOBALS['clm_test_wp_mail_smtp'] = array(
	'api_throw' => false,
	'blocked' => false,
	'complete' => true,
	'mailer' => 'smtp',
);
$GLOBALS['clm_test_privacy_policy_content'] = array();
$GLOBALS['clm_test_home_url'] = 'https://example.test';
$GLOBALS['clm_test_site_url'] = 'https://example.test';
$GLOBALS['clm_test_environment_type'] = 'production';
$GLOBALS['clm_test_privacy_policy_url'] = '';
$GLOBALS['clm_test_posts'] = array();
$GLOBALS['clm_test_wp_die_calls'] = array();
$GLOBALS['clm_test_http'] = array(
	'calls' => array(),
	'response' => array(
		'response' => array('code' => 200),
		'headers' => array('content-type' => 'application/json'),
		'body' => '{"elements":[]}',
	),
);

if (! function_exists('wp_mail_smtp')) {
	/** Test marker matching the public bootstrap function provided by WP Mail SMTP. */
	function wp_mail_smtp(): object {
		static $instance;
		$instance ??= new class() {
			public function is_blocked(): bool {
				if (true === ($GLOBALS['clm_test_wp_mail_smtp']['api_throw'] ?? false)) {
					throw new \RuntimeException('Test WP Mail SMTP API failure.');
				}
				return true === ($GLOBALS['clm_test_wp_mail_smtp']['blocked'] ?? false);
			}

			public function get_connections_manager(): object {
				return new class() {
					public function get_primary_connection(): object {
						return new class() {
							public function get_mailer_slug(): string {
								return (string) ($GLOBALS['clm_test_wp_mail_smtp']['mailer'] ?? '');
							}

							public function get_mailer(): object {
								return new class() {
									public function is_mailer_complete(): bool {
										return true === ($GLOBALS['clm_test_wp_mail_smtp']['complete'] ?? false);
									}
								};
							}
						};
					}
				};
			}
		};
		return $instance;
	}
}

if (! function_exists('add_action')) {
	function add_action(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
		$GLOBALS['clm_test_actions'][$hook][$priority][] = array(
			'accepted_args' => $accepted_args,
			'callback' => $callback,
		);
		return true;
	}
}

if (! function_exists('wp_safe_redirect')) {
	function wp_safe_redirect(string $location, int $status = 302, string $x_redirect_by = 'WordPress'): bool {
		unset($x_redirect_by);
		$GLOBALS['clm_test_redirects'][] = compact('location', 'status');
		// The caller exits after a redirect; the tests stop it here instead.
		throw new RuntimeException('redirect: ' . $location);
	}
}

if (! function_exists('add_menu_page')) {
	function add_menu_page(string $page_title, string $menu_title, string $capability, string $menu_slug, callable $callback, string $icon_url = '', int|float|null $position = null): string {
		$GLOBALS['clm_test_admin_menus'][] = compact('page_title', 'menu_title', 'capability', 'menu_slug', 'callback', 'icon_url', 'position');
		return 'toplevel_page_' . $menu_slug;
	}
}

if (! function_exists('add_submenu_page')) {
	function add_submenu_page(string $parent_slug, string $page_title, string $menu_title, string $capability, string $menu_slug, callable $callback, int|float|null $position = null): string {
		$GLOBALS['clm_test_admin_submenus'][] = compact('parent_slug', 'page_title', 'menu_title', 'capability', 'menu_slug', 'callback', 'position');
		return $parent_slug . '_page_' . $menu_slug;
	}
}

if (! function_exists('remove_submenu_page')) {
	function remove_submenu_page(string $menu_slug, string $submenu_slug): array|false {
		$GLOBALS['clm_test_removed_admin_submenus'][] = compact('menu_slug', 'submenu_slug');
		return array($submenu_slug);
	}
}

if (! function_exists('add_users_page')) {
	function add_users_page(string $page_title, string $menu_title, string $capability, string $menu_slug, callable $callback, int|float|null $position = null): string {
		$GLOBALS['clm_test_users_pages'][] = compact('page_title', 'menu_title', 'capability', 'menu_slug', 'callback', 'position');
		return 'users_page_' . $menu_slug;
	}
}

if (! function_exists('add_filter')) {
	function add_filter(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
		$GLOBALS['clm_test_filters'][$hook][$priority][] = array(
			'accepted_args' => $accepted_args,
			'callback' => $callback,
		);
		return true;
	}
}

if (! function_exists('remove_filter')) {
	function remove_filter(string $hook, callable $callback, int $priority = 10): bool {
		foreach ($GLOBALS['clm_test_filters'][$hook][$priority] ?? array() as $index => $registered) {
			if ($registered['callback'] === $callback) {
				unset($GLOBALS['clm_test_filters'][$hook][$priority][$index]);
				return true;
			}
		}
		return false;
	}
}

if (! function_exists('has_filter')) {
	function has_filter(string $hook): bool {
		foreach ($GLOBALS['clm_test_filters'][$hook] ?? array() as $callbacks) {
			if (array() !== $callbacks) {
				return true;
			}
		}
		return false;
	}
}

if (! function_exists('apply_filters')) {
	function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
		if ('clm_overseer_pre_congregation_profile_values' === $hook && array_key_exists('clm_test_congregation_profile', $GLOBALS)) {
			return $GLOBALS['clm_test_congregation_profile'];
		}
		$priorities = $GLOBALS['clm_test_filters'][$hook] ?? array();
		ksort($priorities, SORT_NUMERIC);
		foreach ($priorities as $callbacks) {
			foreach ($callbacks as $registered) {
				$accepted_args = max(1, (int) $registered['accepted_args']);
				$parameters = array_slice(array_merge(array($value), $args), 0, $accepted_args);
				$value = $registered['callback'](...$parameters);
			}
		}
		return $value;
	}
}

if (! function_exists('remove_action')) {
	function remove_action(string $hook, callable $callback, int $priority = 10): bool {
		$callbacks = $GLOBALS['clm_test_actions'][$hook][$priority] ?? array();
		$removed = false;
		foreach ($callbacks as $index => $registered) {
			if ($registered['callback'] === $callback) {
				unset($callbacks[$index]);
				$removed = true;
			}
		}
		if ($callbacks === array()) {
			unset($GLOBALS['clm_test_actions'][$hook][$priority]);
		} else {
			$GLOBALS['clm_test_actions'][$hook][$priority] = array_values($callbacks);
		}
		if (($GLOBALS['clm_test_actions'][$hook] ?? array()) === array()) {
			unset($GLOBALS['clm_test_actions'][$hook]);
		}
		return $removed;
	}
}

if (! function_exists('do_action')) {
	function do_action(string $hook, mixed ...$args): void {
		// Match WordPress core's backward-compatibility behavior: argument-less
		// actions receive one empty-string argument unless the callback explicitly
		// registered accepted_args=0.
		if (array() === $args) {
			$args[] = '';
		}
		$priorities = $GLOBALS['clm_test_actions'][$hook] ?? array();
		ksort($priorities, SORT_NUMERIC);
		foreach ($priorities as $callbacks) {
			foreach ($callbacks as $registered) {
				$accepted_args = max(0, (int) $registered['accepted_args']);
				$registered['callback'](...array_slice($args, 0, $accepted_args));
			}
		}
	}
}

if (! function_exists('wp_mail')) {
	/** @param string|list<string> $to @param string|list<string> $headers */
	function wp_mail(string|array $to, string $subject, string $message, string|array $headers = '', array $attachments = array()): bool {
		$GLOBALS['clm_test_wp_mail']['calls'][] = compact('to', 'subject', 'message', 'headers', 'attachments');
		if (isset($GLOBALS['clm_test_reminder_events']) && is_array($GLOBALS['clm_test_reminder_events'])) {
			$GLOBALS['clm_test_reminder_events'][] = 'wp_mail';
		}
		if (isset($GLOBALS['clm_test_wp_mail']['on_call']) && is_callable($GLOBALS['clm_test_wp_mail']['on_call'])) {
			($GLOBALS['clm_test_wp_mail']['on_call'])($to, $subject, $message, $headers, $attachments);
		}
		if (true === ($GLOBALS['clm_test_wp_mail']['throw'] ?? false)) {
			throw new \RuntimeException('Test mail transport failure.');
		}
		if (true === ($GLOBALS['clm_test_wp_mail']['fire_failure'] ?? false)) {
			do_action('wp_mail_failed', new \stdClass());
		}
		return true === ($GLOBALS['clm_test_wp_mail']['result'] ?? false);
	}
}

if (! function_exists('sanitize_email')) {
	function sanitize_email(mixed $email): string {
		return is_string($email) && false !== filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
	}
}

if (! function_exists('sanitize_key')) {
	function sanitize_key(string $key): string {
		return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
	}
}

if (! function_exists('sanitize_file_name')) {
	function sanitize_file_name( string $filename ): string {
		$clean = preg_replace( '/[^A-Za-z0-9._-]+/', '-', trim( $filename ) );
		return is_string( $clean ) && '' !== $clean ? $clean : 'file';
	}
}

if (! function_exists('sanitize_text_field')) {
	function sanitize_text_field(mixed $value): string {
		if (! is_string($value)) {
			return '';
		}
		return trim((string) preg_replace('/[\r\n\t ]+/', ' ', strip_tags($value)));
	}
}

if (! function_exists('sanitize_textarea_field')) {
	function sanitize_textarea_field(mixed $value): string {
		if (! is_string($value)) {
			return '';
		}
		return trim((string) preg_replace('/\r\n?|\n/', "\n", strip_tags($value)));
	}
}

if (! function_exists('is_email')) {
	function is_email(mixed $email): string|false {
		return is_string($email) && false !== filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : false;
	}
}

if (! function_exists('get_bloginfo')) {
	function get_bloginfo(string $show = ''): string {
		unset($show);
		return 'Test Site';
	}
}

if (! function_exists('home_url')) {
	function home_url(string $path = ''): string {
		$base = rtrim((string) ($GLOBALS['clm_test_home_url'] ?? 'https://example.test'), '/');
		return '' === $path ? $base : $base . '/' . ltrim($path, '/');
	}
}

if (! function_exists('site_url')) {
	function site_url(string $path = ''): string {
		$base = rtrim((string) ($GLOBALS['clm_test_site_url'] ?? 'https://example.test'), '/');
		return '' === $path ? $base : $base . '/' . ltrim($path, '/');
	}
}

if (! function_exists('rest_url')) {
	function rest_url(string $path = ''): string {
		if (array_key_exists('clm_test_rest_url_exact', $GLOBALS)) {
			return (string) $GLOBALS['clm_test_rest_url_exact'];
		}
		$base = rtrim((string) ($GLOBALS['clm_test_rest_url'] ?? home_url('/wp-json')), '/');
		return '' === $path ? $base . '/' : $base . '/' . ltrim($path, '/');
	}
}

if (! function_exists('wp_get_environment_type')) {
	function wp_get_environment_type(): string {
		return (string) ($GLOBALS['clm_test_environment_type'] ?? 'production');
	}
}

if (! function_exists('wp_parse_url')) {
	function wp_parse_url(string $url, int $component = -1): array|string|int|false|null {
		return parse_url($url, $component);
	}
}

if (! function_exists('wp_http_validate_url')) {
	function wp_http_validate_url(string $url): string|false {
		if (isset($GLOBALS['clm_test_http_validate_url']) && is_callable($GLOBALS['clm_test_http_validate_url'])) {
			return $GLOBALS['clm_test_http_validate_url']($url);
		}
		$parts = parse_url($url);
		if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
			return false;
		}
		$scheme = strtolower((string) $parts['scheme']);
		if (! in_array($scheme, array('http', 'https'), true)) {
			return false;
		}
		$host = strtolower(trim((string) $parts['host'], '[]'));
		if ('' === $host || 'localhost' === $host) {
			return false;
		}
		if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
			if (false === filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
				return false;
			}
		}
		return $url;
	}
}

if (! function_exists('wp_safe_remote_post')) {
	/** @param array<string,mixed> $args */
	function wp_safe_remote_post(string $url, array $args = array()): array|WP_Error {
		$GLOBALS['clm_test_http']['calls'][] = array('url' => $url, 'args' => $args);
		$response = $GLOBALS['clm_test_http']['response'] ?? new WP_Error('http_request_failed', 'No test HTTP response.');
		return is_callable($response) ? $response($url, $args) : $response;
	}
}

if (! function_exists('wp_remote_retrieve_response_code')) {
	/** @param array<string,mixed>|WP_Error $response */
	function wp_remote_retrieve_response_code(array|WP_Error $response): int {
		return is_array($response) ? (int) ($response['response']['code'] ?? 0) : 0;
	}
}

if (! function_exists('wp_remote_retrieve_header')) {
	/** @param array<string,mixed>|WP_Error $response */
	function wp_remote_retrieve_header(array|WP_Error $response, string $header): string|array {
		if (! is_array($response) || ! is_array($response['headers'] ?? null)) {
			return '';
		}
		$wanted = strtolower($header);
		foreach ($response['headers'] as $name => $value) {
			if ($wanted === strtolower((string) $name)) {
				return is_array($value) ? $value : (string) $value;
			}
		}
		return '';
	}
}

if (! function_exists('wp_remote_retrieve_body')) {
	/** @param array<string,mixed>|WP_Error $response */
	function wp_remote_retrieve_body(array|WP_Error $response): string {
		return is_array($response) ? (string) ($response['body'] ?? '') : '';
	}
}

if (! function_exists('get_privacy_policy_url')) {
	function get_privacy_policy_url(): string {
		return (string) ($GLOBALS['clm_test_privacy_policy_url'] ?? '');
	}
}

if (! class_exists('WP_Post')) {
	class WP_Post {
		public int $ID;
		public string $post_status;
		public string $post_password;
		public string $post_name;

		public function __construct(int $id, string $status = 'publish', string $password = '', string $name = '') {
			$this->ID = $id;
			$this->post_name = $name;
			$this->post_status = $status;
			$this->post_password = $password;
		}
	}
}

if (! class_exists('WP_Query')) {
	/** The parts of the main query that the plugin reads. */
	class WP_Query {
		/** @param array<int,WP_Post> $posts */
		public function __construct(
			public array $posts = array(),
			private readonly int $queried_object_id = 0,
			private readonly bool $page = true,
			private readonly string $pagename = ''
		) {}

		public function get(string $query_var, mixed $default_value = ''): mixed {
			return 'pagename' === $query_var ? $this->pagename : $default_value;
		}

		public function is_page(): bool {
			return $this->page;
		}

		public function get_queried_object_id(): int {
			return $this->queried_object_id;
		}
	}
}

if (! function_exists('get_post')) {
	function get_post(mixed $post = null): ?WP_Post {
		$post_id = $post instanceof WP_Post ? $post->ID : (int) $post;
		$candidate = $GLOBALS['clm_test_posts'][$post_id] ?? null;
		return $candidate instanceof WP_Post ? $candidate : null;
	}
}

if (! function_exists('wp_specialchars_decode')) {
	function wp_specialchars_decode(string $text, int $quote_style = ENT_NOQUOTES): string {
		return htmlspecialchars_decode($text, $quote_style);
	}
}

if (! function_exists('wp_die')) {
	function wp_die(mixed $message = '', mixed $title = '', mixed $args = array()): never {
		$GLOBALS['clm_test_wp_die_calls'][] = array(
			'message' => $message,
			'title' => $title,
			'args' => $args,
		);
		throw new RuntimeException(strip_tags((string) $message));
	}
}

if (! function_exists('is_ssl')) {
	function is_ssl(): bool {
		return true === ($GLOBALS['clm_test_ssl'] ?? false);
	}
}

if (! function_exists('is_multisite')) {
	function is_multisite(): bool {
		return false;
	}
}

if (! function_exists('wp_get_session_token')) {
	function wp_get_session_token(): string {
		return (string) ($GLOBALS['clm_test_session_token'] ?? '');
	}
}

if (! function_exists('wp_validate_auth_cookie')) {
	function wp_validate_auth_cookie(string $cookie = '', string $scheme = ''): int|false {
		unset($cookie, $scheme);
		$user_id = (int) ($GLOBALS['clm_test_current_user_id'] ?? 0);
		$token = (string) ($GLOBALS['clm_test_session_token'] ?? '');
		$cookie_user_id = array_key_exists('clm_test_auth_cookie_user_id', $GLOBALS)
			&& null !== $GLOBALS['clm_test_auth_cookie_user_id']
				? (int) $GLOBALS['clm_test_auth_cookie_user_id']
				: $user_id;
		if (
			$user_id <= 0
			|| $cookie_user_id <= 0
			|| '' === $token
			|| in_array($token, (array) ($GLOBALS['clm_test_invalid_session_tokens'] ?? array()), true)
			|| ! isset($GLOBALS['clm_test_users'][$cookie_user_id])
		) {
			return false;
		}
		return $cookie_user_id;
	}
}

if (! function_exists('set_transient')) {
	function set_transient(string $transient, mixed $value, int $expiration = 0): bool {
		$GLOBALS['clm_test_transients'][$transient] = array(
			'value' => $value,
			'expires_at' => $expiration > 0 ? time() + $expiration : 0,
		);
		return true;
	}
}

if (! function_exists('get_transient')) {
	function get_transient(string $transient): mixed {
		$stored = $GLOBALS['clm_test_transients'][$transient] ?? null;
		if (! is_array($stored) || ! array_key_exists('value', $stored)) {
			return false;
		}
		if (($stored['expires_at'] ?? 0) > 0 && (int) $stored['expires_at'] <= time()) {
			unset($GLOBALS['clm_test_transients'][$transient]);
			return false;
		}
		return $stored['value'];
	}
}

if (! function_exists('delete_transient')) {
	function delete_transient(string $transient): bool {
		$existed = array_key_exists($transient, $GLOBALS['clm_test_transients']);
		unset($GLOBALS['clm_test_transients'][$transient]);
		return $existed;
	}
}

if (! function_exists('wp_next_scheduled')) {
	function wp_next_scheduled(string $hook, array $args = array()): int|false {
		return $GLOBALS['clm_test_scheduled'][clm_test_event_key($hook, $args)] ?? false;
	}
}

// WordPress keeps the list of events in the autoloaded options. A request reads it once and writes it back whole.
// A test that sets clm_test_site_events (the list all requests share) can play the other requests too:
// clm_test_scheduled is then this request's copy of it.
if (! function_exists('clm_test_read_site_events')) {
	function clm_test_read_site_events(): void {
		if (isset($GLOBALS['clm_test_site_events'])) {
			$GLOBALS['clm_test_scheduled'] = $GLOBALS['clm_test_site_events'];
		}
	}
}

if (! function_exists('clm_test_write_site_events')) {
	function clm_test_write_site_events(): void {
		if (isset($GLOBALS['clm_test_site_events'])) {
			$GLOBALS['clm_test_site_events'] = $GLOBALS['clm_test_scheduled'];
		}
	}
}

if (! function_exists('wp_cache_delete')) {
	function wp_cache_delete(int|string $key, string $group = ''): bool {
		$GLOBALS['clm_test_cache_deletes'][] = $group . ':' . $key;
		if ('options:alloptions' === $group . ':' . $key) {
			clm_test_read_site_events();
		}
		return true;
	}
}

if (! function_exists('wp_load_alloptions')) {
	// Without an external object cache there is only the request's own copy, and WordPress ignores $force_cache.
	function wp_load_alloptions(bool $force_cache = false): array {
		$GLOBALS['clm_test_alloptions_loads'][] = $force_cache;
		if ($force_cache && wp_using_ext_object_cache()) {
			clm_test_read_site_events();
		}
		return $GLOBALS['clm_test_options'];
	}
}

if (! function_exists('wp_using_ext_object_cache')) {
	function wp_using_ext_object_cache(?bool $using = null): bool {
		if (null !== $using) {
			$GLOBALS['clm_test_ext_object_cache'] = $using;
		}
		return (bool) ($GLOBALS['clm_test_ext_object_cache'] ?? false);
	}
}

if (! function_exists('clm_test_event_key')) {
	// WordPress tells events of one hook apart by their arguments.
	function clm_test_event_key(string $hook, array $args = array()): string {
		return array() === $args ? $hook : $hook . ' ' . implode(' ', array_map('strval', $args));
	}
}

if (! function_exists('wp_schedule_event')) {
	function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = array(), bool $wp_error = false): bool {
		unset($recurrence, $args, $wp_error);
		if (true === ($GLOBALS['clm_test_schedule_failures'][$hook] ?? false)) {
			return false;
		}
		$GLOBALS['clm_test_scheduled'][$hook] = $timestamp;
		clm_test_write_site_events();
		return true;
	}
}

if (! function_exists('wp_schedule_single_event')) {
	function wp_schedule_single_event(int $timestamp, string $hook, array $args = array(), bool $wp_error = false): bool {
		unset($wp_error);
		$key = clm_test_event_key($hook, $args);
		// WordPress refuses the same single event within ten minutes of one already queued.
		if (isset($GLOBALS['clm_test_scheduled'][$key]) && abs($GLOBALS['clm_test_scheduled'][$key] - $timestamp) <= 600) {
			return false;
		}
		$GLOBALS['clm_test_single_events'][] = $key;
		$GLOBALS['clm_test_scheduled'][$key] = $timestamp;
		clm_test_write_site_events();
		return true;
	}
}

if (! function_exists('wp_unschedule_event')) {
	function wp_unschedule_event(int $timestamp, string $hook, array $args = array(), bool $wp_error = false): bool {
		unset($wp_error);
		$key = clm_test_event_key($hook, $args);
		if (($GLOBALS['clm_test_scheduled'][$key] ?? null) !== $timestamp) {
			return false;
		}
		unset($GLOBALS['clm_test_scheduled'][$key]);
		clm_test_write_site_events();
		return true;
	}
}

if (! function_exists('wp_doing_cron')) {
	function wp_doing_cron(): bool {
		$doing_cron = (bool) ($GLOBALS['clm_test_doing_cron'] ?? false) || (defined('DOING_CRON') && DOING_CRON);
		return (bool) apply_filters('wp_doing_cron', $doing_cron);
	}
}

if (! function_exists('spawn_cron')) {
	function spawn_cron(int $gmt_time = 0): bool {
		unset($gmt_time);
		$GLOBALS['clm_test_cron_spawns'] = (int) ($GLOBALS['clm_test_cron_spawns'] ?? 0) + 1;
		return true;
	}
}

if (! function_exists('maybe_unserialize')) {
	function maybe_unserialize(mixed $data): mixed {
		if (! is_string($data)) {
			return $data;
		}
		$value = @unserialize(trim($data), array('allowed_classes' => false));
		return false === $value && 'b:0;' !== trim($data) ? $data : $value;
	}
}

if (! function_exists('wp_clear_scheduled_hook')) {
	function wp_clear_scheduled_hook(string $hook, array $args = array(), bool $wp_error = false): int|false|WP_Error {
		++$GLOBALS['clm_test_cron_clear_calls'];
		$GLOBALS['clm_test_cron_clear_attempts'][] = array(
			'hook' => $hook,
			'args' => $args,
			'wp_error' => $wp_error,
		);
		if ($GLOBALS['clm_test_cron_clear_calls'] === ($GLOBALS['clm_test_cron_clear_throw_on_call'] ?? null)) {
			throw new RuntimeException('forced cron-clear listener failure');
		}
		if (array_key_exists($hook, $GLOBALS['clm_test_cron_clear_results'])) {
			return $GLOBALS['clm_test_cron_clear_results'][$hook];
		}
		$existed = array_key_exists($hook, $GLOBALS['clm_test_scheduled']);
		unset($GLOBALS['clm_test_scheduled'][$hook]);
		return $existed ? 1 : 0;
	}
}

if (! function_exists('remove_accents')) {
	// As WordPress, for the letters the tests use.
	function remove_accents(string $text): string {
		return strtr($text, array('é' => 'e', 'É' => 'E', 'ë' => 'e', 'Ë' => 'E', 'ö' => 'o', 'Ö' => 'O'));
	}
}

if (! function_exists('wp_timezone_string')) {
	// As WordPress: the zone name, or a "+02:00" style offset for a site set to a UTC offset.
	function wp_timezone_string(): string {
		return (string) ($GLOBALS['clm_test_timezone'] ?? 'UTC');
	}
}

if (! function_exists('wp_timezone')) {
	function wp_timezone(): DateTimeZone {
		return new DateTimeZone(wp_timezone_string());
	}
}

if (! function_exists('current_datetime')) {
	function current_datetime(): DateTimeImmutable {
		return new DateTimeImmutable((string) ($GLOBALS['clm_test_now'] ?? 'now'), wp_timezone());
	}
}

if (! function_exists('current_time')) {
	function current_time(string $type, bool $gmt = false): string|int {
		unset($gmt);
		$date = current_datetime();
		return 'timestamp' === $type ? $date->getTimestamp() : $date->format('Y-m-d H:i:s');
	}
}

if (! function_exists('get_user_meta')) {
	function get_user_meta(int $user_id, string $key = '', bool $single = false): mixed {
		$value = $GLOBALS['clm_test_user_meta'][$user_id][$key] ?? null;
		if ($single) {
			return null === $value ? '' : $value;
		}
		return null === $value ? array() : array($value);
	}
}

if (! function_exists('update_user_meta')) {
	function update_user_meta(int $user_id, string $key, mixed $value, mixed $previous_value = ''): int|bool {
		unset($previous_value);
		$GLOBALS['clm_test_user_meta_updates'][] = array($user_id, $key, $value);
		if (true === ($GLOBALS['clm_test_user_meta_write_failure'] ?? false)) {
			return false;
		}
		$exists = array_key_exists($key, $GLOBALS['clm_test_user_meta'][$user_id] ?? array());
		if ($exists && $GLOBALS['clm_test_user_meta'][$user_id][$key] === $value) {
			return false;
		}
		$GLOBALS['clm_test_user_meta'][$user_id][$key] = $value;
		return $exists ? true : 1;
	}
}

if (! function_exists('delete_user_meta')) {
	function delete_user_meta(int $user_id, string $key, mixed $value = ''): bool {
		unset($value);
		$GLOBALS['clm_test_user_meta_deletes'][] = array($user_id, $key);
		if (true === ($GLOBALS['clm_test_user_meta_write_failure'] ?? false) || ! array_key_exists($key, $GLOBALS['clm_test_user_meta'][$user_id] ?? array())) {
			return false;
		}
		unset($GLOBALS['clm_test_user_meta'][$user_id][$key]);
		return true;
	}
}

if (! function_exists('metadata_exists')) {
	function metadata_exists(string $meta_type, int $object_id, string $meta_key): bool {
		return 'user' === $meta_type
			&& array_key_exists($meta_key, $GLOBALS['clm_test_user_meta'][$object_id] ?? array());
	}
}

if (! function_exists('get_current_user_id')) {
	function get_current_user_id(): int {
		return (int) ($GLOBALS['clm_test_current_user_id'] ?? 0);
	}
}

if (! function_exists('wp_set_current_user')) {
	function wp_set_current_user(int $user_id, string $user_login = ''): WP_User {
		unset($user_login);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$user = get_user_by('id', $user_id);
		return $user instanceof WP_User ? $user : new WP_User();
	}
}

if (! function_exists('wp_get_current_user')) {
	function wp_get_current_user(): WP_User {
		$user = get_user_by('id', get_current_user_id());
		return $user instanceof WP_User ? $user : new WP_User();
	}
}

if (! function_exists('is_user_logged_in')) {
	function is_user_logged_in(): bool {
		return get_current_user_id() > 0;
	}
}

if (! function_exists('wp_generate_uuid4')) {
	function wp_generate_uuid4(): string {
		$base = '123e4567-e89b-42d3-a456-426614174000';
		if (! array_key_exists('clm_test_uuid_counter', $GLOBALS)) {
			return $base;
		}
		$counter = max(0, (int) $GLOBALS['clm_test_uuid_counter']);
		$GLOBALS['clm_test_uuid_counter'] = $counter + 1;
		if (0 === $counter) {
			return $base;
		}
		return substr($base, 0, -4) . str_pad(dechex(0x4000 + $counter), 4, '0', STR_PAD_LEFT);
	}
}

if (! function_exists('wp_date')) {
	function wp_date(string $format, ?int $timestamp = null, ?DateTimeZone $timezone = null): string {
		$date = new DateTimeImmutable('@' . (string) ($timestamp ?? time()));
		return $date->setTimezone($timezone ?? wp_timezone())->format($format);
	}
}

if (! function_exists('esc_html')) {
	function esc_html(string $text): string {
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}

if (! function_exists('esc_html__')) {
	function esc_html__(string $text, string $domain = 'default'): string {
		return esc_html(__($text, $domain));
	}
}

if (! function_exists('esc_attr')) {
	function esc_attr(string $text): string {
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}

if (! function_exists('esc_html_e')) {
	function esc_html_e(string $text, string $domain = 'default'): void {
		echo esc_html__($text, $domain);
	}
}

if (! function_exists('wp_kses_post')) {
	function wp_kses_post(string $data): string {
		return $data;
	}
}

if (! function_exists('wp_add_privacy_policy_content')) {
	function wp_add_privacy_policy_content(string $plugin_name, string $policy_text): void {
		$GLOBALS['clm_test_privacy_policy_content'][] = array(
			'plugin_name' => $plugin_name,
			'policy_text' => $policy_text,
		);
	}
}

if (! class_exists('WP_User')) {
	class WP_User {
		public int $ID;
		/** @var list<string> */
		public array $roles;
		/** @var array<string,bool> */
		public array $caps;
		/** @var array<string,bool> */
		public array $allcaps;
		public string $user_email = '';
		public string $display_name = '';
		public string $user_login = '';
		public string $user_pass = '$test$password-hash';

		/** @param list<string> $roles @param array<string,bool> $caps */
		public function __construct(int $id = 0, array $roles = array(), array $caps = array()) {
			$this->ID = $id;
			$this->roles = array_values($roles);
			$this->caps = $caps;
			$this->allcaps = $caps;
		}

		public function exists(): bool {
			return $this->ID > 0;
		}

		public function add_role(string $role): void {
			if (! in_array($role, $this->roles, true)) {
				$this->roles[] = $role;
			}
			$this->caps[$role] = true;
		}

		public function remove_role(string $role): void {
			$this->roles = array_values(array_filter($this->roles, static fn (string $candidate): bool => $candidate !== $role));
			unset($this->caps[$role]);
		}

		public function add_cap(string $capability, bool $grant = true): void {
			$this->caps[$capability] = $grant;
			$this->allcaps[$capability] = $grant;
		}

		public function remove_cap(string $capability): void {
			unset($this->caps[$capability], $this->allcaps[$capability]);
		}
	}
}

// Minimal WordPress role store, so the role-policy install and migration can
// run end to end in a test. Roles live in $GLOBALS['clm_test_wp_roles'] as
// WordPress keeps them with WP_Roles::$use_db false (no option write).
if (! class_exists('WP_Roles')) {
	class WP_Roles {
		public bool $use_db = false;
		public string $role_key = 'wp_user_roles';
		/** @var array<string,array{name:string,capabilities:array<string,bool>}> */
		public array $roles = array();
	}
}

if (! class_exists('WP_Role')) {
	class WP_Role {
		/** @param array<string,bool> $capabilities */
		public function __construct(public string $name, public array $capabilities) {}

		public function add_cap(string $capability, bool $grant = true): void {
			$this->capabilities[$capability] = $grant;
			wp_roles()->roles[$this->name]['capabilities'] = $this->capabilities;
		}

		public function remove_cap(string $capability): void {
			unset($this->capabilities[$capability]);
			wp_roles()->roles[$this->name]['capabilities'] = $this->capabilities;
		}

		public function has_cap(string $capability): bool {
			return ! empty($this->capabilities[$capability]);
		}
	}
}

if (! function_exists('wp_roles')) {
	function wp_roles(): WP_Roles {
		if (! (($GLOBALS['clm_test_wp_roles'] ?? null) instanceof WP_Roles)) {
			$GLOBALS['clm_test_wp_roles'] = new WP_Roles();
		}
		return $GLOBALS['clm_test_wp_roles'];
	}
}

if (! function_exists('add_role')) {
	/** @param array<string,bool> $capabilities */
	function add_role(string $role, string $display_name, array $capabilities = array()): ?WP_Role {
		$roles = wp_roles();
		if (isset($roles->roles[$role])) {
			return null;
		}
		$roles->roles[$role] = array('name' => $display_name, 'capabilities' => $capabilities);
		return new WP_Role($role, $capabilities);
	}
}

if (! function_exists('get_role')) {
	function get_role(string $role): ?WP_Role {
		$roles = wp_roles();
		return isset($roles->roles[$role]) ? new WP_Role($role, $roles->roles[$role]['capabilities']) : null;
	}
}

if (! class_exists('WP_Session_Tokens')) {
	class WP_Session_Tokens {
		private function __construct(private readonly int $userId) {}

		public static function get_instance(int $userId): self {
			return new self($userId);
		}

		/** @return array<string,mixed>|null */
		public function get(string $token): ?array {
			$session = $GLOBALS['clm_test_sessions'][$this->userId][$token] ?? null;
			return is_array($session) ? $session : null;
		}

		/** @return list<array<string,mixed>> */
		public function get_all(): array {
			if ( isset($GLOBALS['clm_test_session_get_all_calls']) && is_array($GLOBALS['clm_test_session_get_all_calls']) ) {
				$GLOBALS['clm_test_session_get_all_calls'][] = $this->userId;
			}
			return array_values(
				array_filter(
					(array) ($GLOBALS['clm_test_sessions'][$this->userId] ?? array()),
					'is_array'
				)
			);
		}

		public function destroy_all(): void {
			$GLOBALS['clm_test_session_destructions'][] = array(
				'user_id' => $this->userId,
				'method' => 'destroy_all',
			);
			$GLOBALS['clm_test_sessions'][$this->userId] = array();
		}

		public function destroy_others(string $token): void {
			$GLOBALS['clm_test_session_destructions'][] = array(
				'user_id' => $this->userId,
				'method' => 'destroy_others',
				'token' => $token,
			);
			$session = $GLOBALS['clm_test_sessions'][$this->userId][$token] ?? null;
			$GLOBALS['clm_test_sessions'][$this->userId] = is_array($session) ? array($token => $session) : array();
		}
	}
}

if (! class_exists('WP_Error')) {
	class WP_Error {
		public function __construct(
			private readonly string $code = '',
			private readonly string $message = '',
			private readonly mixed $data = null
		) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if (! class_exists('WP_REST_Request')) {
	class WP_REST_Request implements ArrayAccess {
		/** @var array<string,string> */
		private array $headers = array();
		/** @var array<string,mixed> */
		private array $query = array();
		/** @var array<string,mixed> */
		private array $attributes = array();
		private string $body = '';

		public function __construct(private string $method = 'GET', private string $route = '/') {}

		public function set_header(string $key, string $value): void {
			$this->headers[strtolower($key)] = $value;
		}

		public function get_header(string $key): string {
			return $this->headers[strtolower($key)] ?? '';
		}

		public function set_body(string $body): void {
			$this->body = $body;
		}

		public function get_body(): string {
			return $this->body;
		}

		/** @param array<string,mixed> $query */
		public function set_query_params(array $query): void {
			$this->query = $query;
		}

		/** @return array<string,mixed> */
		public function get_query_params(): array {
			return $this->query;
		}

		public function get_param(string $key): mixed {
			return $this->query[$key] ?? $this->attributes[$key] ?? null;
		}

		public function get_method(): string {
			return $this->method;
		}

		public function get_route(): string {
			return $this->route;
		}

		public function offsetExists(mixed $offset): bool {
			return is_string($offset) && array_key_exists($offset, $this->attributes);
		}

		public function offsetGet(mixed $offset): mixed {
			return is_string($offset) ? ($this->attributes[$offset] ?? null) : null;
		}

		public function offsetSet(mixed $offset, mixed $value): void {
			if (is_string($offset)) {
				$this->attributes[$offset] = $value;
			}
		}

		public function offsetUnset(mixed $offset): void {
			if (is_string($offset)) {
				unset($this->attributes[$offset]);
			}
		}
	}
}

if (! function_exists('is_wp_error')) {
	function is_wp_error(mixed $value): bool {
		return $value instanceof WP_Error;
	}
}

if (! function_exists('get_current_blog_id')) {
	function get_current_blog_id(): int {
		return 1;
	}
}

if (! function_exists('absint')) {
	function absint(mixed $value): int {
		return abs((int) $value);
	}
}

if (! function_exists('get_users')) {
	/** @return array<int,int|WP_User> */
	function get_users(array $args = array()): array {
		$GLOBALS['clm_test_get_users_calls'][] = $args;
		$error = (string) ($GLOBALS['clm_test_get_users_error'] ?? '');
		if ('' !== $error) {
			$GLOBALS['wpdb']->last_error = $error;
			return array();
		}
		$users = $GLOBALS['clm_test_users'];
		ksort($users, SORT_NUMERIC);
		if (isset($args['include']) && is_array($args['include'])) {
			$included = array_fill_keys(array_map('intval', $args['include']), true);
			$users = array_filter(
				$users,
				static fn (WP_User $user): bool => isset($included[$user->ID])
			);
		}
		if (isset($args['exclude']) && is_array($args['exclude'])) {
			$excluded = array_fill_keys(array_map('intval', $args['exclude']), true);
			$users = array_filter(
				$users,
				static fn (WP_User $user): bool => ! isset($excluded[$user->ID])
			);
		}
		if (isset($args['role__in']) && is_array($args['role__in'])) {
			$roles = array_fill_keys(array_map('strval', $args['role__in']), true);
			$users = array_filter(
				$users,
				static fn (WP_User $user): bool => (bool) array_intersect_key(array_fill_keys($user->roles, true), $roles)
			);
		}
		$number = (int) ($args['number'] ?? (count($users) ?: 1));
		$page = max(1, (int) ($args['paged'] ?? 1));
		if ($number >= 0) {
			$users = array_slice($users, ($page - 1) * max(1, $number), $number, true);
		}
		if (in_array($args['fields'] ?? '', array('ids', 'ID'), true)) {
			return array_map('intval', array_keys($users));
		}
		return array_values($users);
	}
}

if (! function_exists('get_user_by')) {
	function get_user_by(string $field, mixed $value): WP_User|false {
		if ( isset($GLOBALS['clm_test_get_user_by_calls']) && is_array($GLOBALS['clm_test_get_user_by_calls']) ) {
			$GLOBALS['clm_test_get_user_by_calls'][] = array('field' => $field, 'value' => $value);
		}
		if ('id' === strtolower($field)) {
			$user = $GLOBALS['clm_test_users'][(int) $value] ?? null;
			return $user instanceof WP_User ? $user : false;
		}
		if ('email' === strtolower($field)) {
			foreach ($GLOBALS['clm_test_users'] as $user) {
				if ($user instanceof WP_User && $user->user_email === (string) $value) {
					return $user;
				}
			}
		}
		return false;
	}
}

if (! function_exists('is_user_member_of_blog')) {
	function is_user_member_of_blog(int $user_id = 0, int $blog_id = 0): bool {
		unset($blog_id);
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		if (array_key_exists($user_id, $GLOBALS['clm_test_site_memberships'] ?? array())) {
			return true === $GLOBALS['clm_test_site_memberships'][$user_id];
		}
		return get_user_by('id', $user_id) instanceof WP_User;
	}
}

if (! function_exists('user_can')) {
	function user_can(WP_User|int $user, string $capability): bool {
		if (is_int($user)) {
			$user = get_user_by('id', $user);
		}
		if (! $user instanceof WP_User) {
			return false;
		}
		if ( isset($GLOBALS['clm_test_user_can_calls']) && is_array($GLOBALS['clm_test_user_can_calls']) ) {
			$GLOBALS['clm_test_user_can_calls'][] = array('user_id' => $user->ID, 'capability' => $capability);
		}
		$override = $GLOBALS['clm_test_user_can_overrides'][$user->ID][$capability] ?? null;
		if (is_bool($override)) {
			return $override;
		}
		if (array_key_exists($capability, $user->caps)) {
			return true === $user->caps[$capability];
		}
		return true === ($user->allcaps[$capability] ?? false);
	}
}

if (! function_exists('current_user_can')) {
	function current_user_can(string $capability, mixed ...$args): bool {
		unset($args);
		return user_can(get_current_user_id(), $capability);
	}
}

if (! function_exists('clean_user_cache')) {
	function clean_user_cache(int $user_id): void {
		$GLOBALS['clm_test_clean_user_cache_calls'][] = $user_id;
		$hook = $GLOBALS['clm_test_clean_user_cache_hook'] ?? null;
		if (is_callable($hook)) {
			$hook($user_id);
		}
	}
}

if (! function_exists('get_option')) {
	function get_option(string $name, mixed $default = false): mixed {
		return array_key_exists($name, $GLOBALS['clm_test_options'] ?? array())
			? $GLOBALS['clm_test_options'][$name]
			: $default;
	}
}

if (! function_exists('get_query_var')) {
	function get_query_var(string $name, mixed $default = ''): mixed {
		return array_key_exists($name, $GLOBALS['clm_test_query_vars'] ?? array())
			? $GLOBALS['clm_test_query_vars'][$name]
			: $default;
	}
}

if (! function_exists('add_option')) {
	function add_option(string $name, mixed $value = '', string $deprecated = '', bool|string|null $autoload = null): bool {
		unset($deprecated, $autoload);
		$GLOBALS['clm_test_option_adds'][] = array($name, $value);
		if (true === ($GLOBALS['clm_test_option_write_failure'] ?? false) || array_key_exists($name, $GLOBALS['clm_test_options'] ?? array())) {
			return false;
		}
		$GLOBALS['clm_test_options'][$name] = $value;
		return true;
	}
}

if (! function_exists('update_option')) {
	function update_option(string $name, mixed $value, bool|string|null $autoload = null): bool {
		$GLOBALS['clm_test_option_updates'][] = array($name, $value, $autoload);
		if (true === ($GLOBALS['clm_test_option_write_failure'] ?? false)) {
			return false;
		}
		$changed = ! array_key_exists($name, $GLOBALS['clm_test_options'] ?? array()) || $GLOBALS['clm_test_options'][$name] !== $value;
		$GLOBALS['clm_test_options'][$name] = $value;
		return $changed;
	}
}

if (! function_exists('wp_is_uuid')) {
	function wp_is_uuid(mixed $value): bool {
		return is_string($value) && 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value);
	}
}

if (! function_exists('wp_json_encode')) {
	function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false {
		return json_encode($value, $flags, $depth);
	}
}

$GLOBALS['clm_test_fired_actions'] = array();
$GLOBALS['clm_test_rewrite_rules_added'] = array();
$GLOBALS['clm_test_rewrite_flushes'] = 0;
$GLOBALS['clm_test_sent_headers'] = array();

// Namespaced header() capture so response-header assertions are behavioural.
require_once __DIR__ . '/namespaced-stubs.php';

if (! function_exists('status_header')) {
	function status_header(int $code, string $description = ''): void {
		unset($description);
		$GLOBALS['clm_test_sent_headers'][] = 'HTTP-Status: ' . $code;
	}
}

if (! function_exists('send_nosniff_header')) {
	function send_nosniff_header(): void {
		$GLOBALS['clm_test_sent_headers'][] = 'X-Content-Type-Options: nosniff';
	}
}

if (! function_exists('plugins_url')) {
	function plugins_url(string $path = '', string $plugin = ''): string {
		unset($plugin);
		$base = rtrim((string) ($GLOBALS['clm_test_home_url'] ?? 'https://example.test'), '/');
		return $base . '/wp-content/plugins/clm-overseer-suite/' . ltrim($path, '/');
	}
}

if (! function_exists('wp_unslash')) {
	function wp_unslash(mixed $value): mixed {
		return is_string($value) ? stripslashes($value) : $value;
	}
}

if (! function_exists('check_ajax_referer')) {
	function check_ajax_referer(int|string $action = -1, string|false $query_arg = false, bool $stop = true): int|false {
		unset($query_arg);
		$GLOBALS['clm_test_ajax_referer_checks'][] = (string) $action;
		if (false === ($GLOBALS['clm_test_ajax_referer_valid'] ?? true)) {
			if ($stop) {
				wp_die('-1', 'Forbidden', array('response' => 403));
			}
			return false;
		}
		return 1;
	}
}

if (! function_exists('did_action')) {
	function did_action(string $hook): int {
		return (int) ($GLOBALS['clm_test_fired_actions'][$hook] ?? 0);
	}
}

if (! function_exists('add_rewrite_rule')) {
	/** Records registration attempts so a test can prove none happen too early. */
	function add_rewrite_rule(string $regex, string $query, string $after = 'bottom'): void {
		unset($after);
		$GLOBALS['clm_test_rewrite_rules_added'][$regex] = $query;
	}
}

if (! function_exists('flush_rewrite_rules')) {
	function flush_rewrite_rules(bool $hard = true): void {
		unset($hard);
		++$GLOBALS['clm_test_rewrite_flushes'];
		$GLOBALS['clm_test_options']['rewrite_rules'] = $GLOBALS['clm_test_rewrite_rules_added'];
	}
}

if (! function_exists('delete_option')) {
	function delete_option(string $name): bool {
		$existed = array_key_exists($name, $GLOBALS['clm_test_options'] ?? array());
		unset($GLOBALS['clm_test_options'][$name]);
		return $existed;
	}
}

if (! function_exists('__')) {
	function __(string $text, string $domain = 'default'): string {
		unset($domain);
		return $text;
	}
}

if (! function_exists('admin_url')) {
	function admin_url(string $path = '', string $scheme = 'admin'): string {
		unset($scheme);
		return rtrim((string) ($GLOBALS['clm_test_site_url'] ?? 'https://example.test'), '/') . '/wp-admin/' . ltrim($path, '/');
	}
}

if (! function_exists('add_query_arg')) {
	/**
	 * @param string|array<string,string|int|float|bool|null> $key
	 */
	function add_query_arg(string|array $key, mixed $value = '', ?string $url = null): string {
		if (is_array($key)) {
			$args = $key;
			$target = is_string($value) ? $value : '';
		} else {
			$args = array($key => $value);
			$target = $url ?? '';
		}
		$parts = parse_url($target);
		$query = array();
		if (is_array($parts) && isset($parts['query'])) {
			parse_str($parts['query'], $query);
		}
		foreach ($args as $argKey => $argValue) {
			if (null === $argValue) {
				unset($query[$argKey]);
			} else {
				$query[$argKey] = (string) $argValue;
			}
		}
		$base = str_contains($target, '?') ? substr($target, 0, (int) strpos($target, '?')) : $target;
		$qs = http_build_query($query);
		return '' === $qs ? $base : $base . '?' . $qs;
	}
}

spl_autoload_register(
	static function (string $class): void {
		$prefix = 'CLM\\OverseerSuite\\';
		if (! str_starts_with($class, $prefix)) {
			return;
		}
		$relative = substr($class, strlen($prefix));
		$root = dirname(__DIR__);
		$file = $root . '/src/' . str_replace('\\', '/', $relative) . '.php';
		if (is_file($file)) {
			require_once $file;
			return;
		}
		$file = $root . '/includes/' . str_replace('\\', '/', $relative) . '.php';
		if (is_file($file)) {
			require_once $file;
		}
	}
);

// A nonce is valid only for the exact action it was created for.
function wp_create_nonce(string|int $action = -1): string {
	return substr(hash('sha256', 'clm-test-nonce|' . $action), 0, 10);
}

function wp_verify_nonce(mixed $nonce, string|int $action = -1): int|false {
	return wp_create_nonce($action) === $nonce ? 1 : false;
}
