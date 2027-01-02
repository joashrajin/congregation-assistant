<?php
/**
 * Mobile backend protocol and exposure regression tests.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Abuse_Control_Store;
use CLM\OverseerSuite\Schedule_Export;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Security_Hardening;
use CLM\OverseerSuite\Sensitive_Access;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Service_Schedule;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Tables;
use CLM\OverseerSuite\Rest\Controller;
use CLM\OverseerSuite\Rest\Mobile_Routes;
use PHPUnit\Framework\TestCase;

if (! function_exists('rest_url')) {
	/**
	 * Build a REST URL for the isolated unit-test environment.
	 *
	 * @param string $path REST path.
	 */
	function rest_url(string $path = ''): string {
		return rtrim(home_url('/wp-json/'), '/') . '/' . ltrim($path, '/');
	}
}

if (! function_exists('register_rest_route')) {
	/**
	 * Capture one REST route in the isolated unit-test environment.
	 *
	 * @param string              $namespace Route namespace.
	 * @param string              $route     Route path.
	 * @param array<string,mixed> $args      Route definition.
	 * @param bool                $override  Whether to replace an existing route.
	 */
	function register_rest_route(string $namespace, string $route, array $args = array(), bool $override = false): bool {
		unset($override);
		$GLOBALS['clm_test_registered_rest_routes'][] = array(
			'namespace' => $namespace,
			'route'     => $route,
			'args'      => $args,
		);
		return true;
	}
}

if (! class_exists('WP_REST_Response')) {
	/** Minimal REST response used by the binary handoff contract tests. */
	class WP_REST_Response {
		/** @var array<string,string> */
		private array $headers = array();

		public function __construct(private mixed $data = null, private int $status = 200) {}

		public function get_status(): int {
			return $this->status;
		}

		public function set_status(int $status): void {
			$this->status = $status;
		}

		public function header(string $name, string $value): void {
			$this->headers[$name] = $value;
		}
	}
}

/** Purpose-built wpdb double for signed mobile protocol behavior. */
final class MobileProtocolWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	// Issuing a connect link locks the issuer's account row (Mobile::issue_connect_link).
	public string $users = 'wp_users';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<string,mixed> */
	public array $device = array();
	/** @var array<string,array<string,mixed>> More stored devices, keyed by ID, that a phone revokes. */
	public array $otherDevices = array();
	/** @var array<string,mixed>|null */
	public ?array $grant = null;
	/** @var array<string,mixed>|null */
	public ?array $userLink = null;
	/**
	 * More account links, keyed by WordPress user ID (rows as activeUserLink() shapes them),
	 * for the people lists that decide each publisher's kind (since plugin 0.1.230).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $userLinks = array();
	/**
	 * More active publishers, keyed by ID ({id, group_id, first_name, last_name}),
	 * besides $pairingParticipant.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public array $participants = array();
	/** @var list<array<string,mixed>>|null The people directory rows, when a test lists more than one publisher. */
	public ?array $directoryRows = null;
	/**
	 * Stored supplementary duties (Roles & Access), keyed by WordPress user ID,
	 * as Special_Assignments::read_rows() reads them.
	 *
	 * @var array<int,list<array<string,mixed>>>
	 */
	public array $specialAssignmentRows = array();
	/** @var list<string> Publishers who are active elders (Special_Assignments::read_office()). */
	public array $elders = array();
	/**
	 * What publishers' own apps open beyond their own details, as
	 * Mobile::publisher_powers() reads it, keyed by publisher ID.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public array $publisherPowers = array();
	/** @var list<string> Publishers ticked as active territory servants (Territory_Servants). */
	public array $territoryServants = array();
	/** @var array<int,list<int>> Optional per-user group assignments overriding $groupIds. */
	public array $userGroupIds = array();
	/** @var list<string> Recorded SQL queries executed through this test double. */
	public array $queries = array();
	public int $grantReadCount = 0;
	public int $deviceInsertCount = 0;
	public ?string $failInsertTable = null;
	/** Which database call fails, counted from the next one on (1 is the next call). Null fails none. */
	public ?int $failCall = null;
	/** Whether every call from $failCall on fails, like a database that stays away. */
	public bool $failCallsAfter = false;
	/** @var (Closure(string):bool)|null Which calls fail, by their SQL with the values filled in, or "INSERT table" and "UPDATE table". */
	public ?Closure $failWhen = null;
	public int $callCount = 0;
	/** The open connection and whether wpdb still has one, as WordPress's own class keeps them. */
	public ?object $dbh = null;
	public string $usermeta = 'wp_usermeta';
	public bool $ready = true;
	/** How many coming one-time-code inserts fail as a duplicate token_hash. */
	public int $duplicateGrantInserts = 0;
	/** @var list<string> Every token_hash a one-time-code insert tried, in order. */
	public array $grantInsertHashes = array();
	public ?string $failUpdateTable = null;
	public bool $failCommit = false;
	public bool $failRollback = false;
	/** @var array<string,mixed>|null */
	public ?array $lastDeviceInsert = null;
	/** @var list<array<string,mixed>> */
	public array $deviceUpdates = array();
	/** @var array<string,string> */
	public array $retired = array();
	/** @var array<string,string> */
	public array $nonces = array();
	/** @var list<array<string,mixed>> */
	public array $auditInserts = array();
	/** @var list<array{operation:string,name:string}> */
	public array $abuseLockEvents = array();
	/** @var array<string,string> */
	public array $abuseControlOptions = array();
	public bool $denyAbuseLocks = false;
	public bool $participantActive = true;
	public bool $participantDeparted = false;
	/** Waiting one-time codes the maker already has (Mobile::create_pairing's cap count). */
	public int $waitingCodeCount = 0;
	/** Waiting connect links and phone-made iPhone codes the manager already has (their shared cap count). */
	public int $waitingLinkCount = 0;
	/** @var array{id:string,group_id:int} */
	public array $pairingParticipant = array(
		'id'       => 'participant-1',
		'group_id' => 1,
	);
	/** @var list<int> */
	public array $groupIds = array();
	/** @var list<int>|null */
	public ?array $activeGroupIds = null;
	/** @var array<string,array<int,mixed>> */
	private array $prepared = array();
	/** @var array<string,mixed>|null */
	private ?array $transactionSnapshot = null;
	private int $sequence = 0;

	public function prepare(string $query, mixed ...$args): string {
		$key = $query . ' /*mobile-test-' . ++$this->sequence . '*/';
		$this->prepared[$key] = $args;
		return $key;
	}

	/**
	 * Fail one call the way WordPress reports it: an error that the next call
	 * clears again, and one more entry in $EZSQL_ERROR.
	 */
	private function callFails(string $query): bool {
		$this->last_error = '';
		++$this->callCount;
		$described = $query . ' ' . implode(' ', array_map('strval', array_filter($this->prepared[$query] ?? array(), 'is_scalar')));
		$counted   = null !== $this->failCall && ($this->failCallsAfter ? $this->callCount >= $this->failCall : $this->callCount === $this->failCall);
		$fails     = $counted || (null !== $this->failWhen && ($this->failWhen)($described));
		if (! $this->ready) {
			// WordPress gave up on the database: false for every query, and no error.
			return true;
		}
		if (! $fails) {
			return false;
		}
		$this->last_error         = 'Lost connection to MySQL server during query';
		$GLOBALS['EZSQL_ERROR'][] = array('query' => $described, 'error_str' => $this->last_error);
		return true;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output = ARRAY_A): ?array {
		if ($this->callFails($query)) {
			return null;
		}
		$this->queries[] = $query;
		unset($output);
		$args = $this->prepared[$query] ?? array();
		if (
			str_ends_with((string) ($args[0] ?? ''), 'clm_user_links')
			&& str_ends_with((string) ($args[1] ?? ''), 'clm_participants')
			&& str_ends_with((string) ($args[2] ?? ''), 'clm_groups')
		) {
			if (isset($this->userLinks[(int) ($args[3] ?? 0)])) {
				return $this->userLinks[(int) $args[3]];
			}
			return is_array($this->userLink)
				&& (int) ($this->userLink['wp_user_id'] ?? 0) === (int) ($args[3] ?? 0)
					? $this->userLink
					: null;
		}
		if (
			str_ends_with((string) ($args[0] ?? ''), 'clm_participants')
			&& str_ends_with((string) ($args[1] ?? ''), 'clm_groups')
			&& isset($this->participants[(string) ($args[2] ?? '')])
		) {
			return $this->participantActive ? $this->participants[(string) $args[2]] : null;
		}
		if (
			str_ends_with((string) ($args[0] ?? ''), 'clm_participants')
			&& str_ends_with((string) ($args[1] ?? ''), 'clm_groups')
		) {
			return $this->participantActive
				&& ( ! $this->participantDeparted || ! str_contains( $query, 'p.leave_date IS NULL' ) )
				&& (string) ($args[2] ?? '') === $this->pairingParticipant['id']
					? $this->pairingParticipant
					: null;
		}
		if (
			str_ends_with((string) ($args[0] ?? ''), 'clm_mobile_pairing_grants')
			&& str_contains($query, 'WHERE g.id = %s')
		) {
			return is_array($this->grant) && (string) ($args[2] ?? '') === (string) ($this->grant['id'] ?? '')
				? $this->grant + array('group_id' => $this->participants[(string) ($this->grant['participant_id'] ?? '')]['group_id'] ?? $this->pairingParticipant['group_id'])
				: null;
		}
		if (str_ends_with((string) ($args[0] ?? ''), 'clm_mobile_pairing_grants')) {
			++$this->grantReadCount;
			$tokenHash = (string) ($args[1] ?? '');
			return is_array($this->grant) && hash_equals((string) ($this->grant['token_hash'] ?? ''), $tokenHash)
				? $this->grant
				: null;
		}
		if (str_ends_with((string) ($args[0] ?? ''), 'clm_participants')) {
			$participantId = (string) ($args[2] ?? '');
			return $this->participantActive && $participantId === (string) ($this->device['participant_id'] ?? '')
				? array(
					'id'       => $participantId,
					'group_id' => (int) ($this->groupIds[0] ?? 1),
				)
				: null;
		}
		if (str_contains($query, 'SELECT d.*, p.group_id FROM %i d LEFT JOIN %i p ON p.id = d.participant_id WHERE d.id = %s FOR UPDATE')) {
			$target = (string) ($args[2] ?? '');
			return $this->otherDevices[$target] ?? null;
		}
		if (str_contains($query, 'SELECT revoked_at FROM %i WHERE id = %s') && isset($this->otherDevices[(string) ($args[1] ?? '')])) {
			return array('revoked_at' => $this->otherDevices[(string) $args[1]]['revoked_at'] ?? null);
		}
		if (! str_ends_with((string) ($args[0] ?? ''), 'clm_mobile_devices')) {
			return null;
		}
		$id = (string) ($args[1] ?? '');
		if ($id !== (string) ($this->device['id'] ?? '')) {
			return null;
		}
		if (str_contains($query, 'access_token_hash')) {
			return hash_equals((string) $this->device['access_token_hash'], (string) ($args[2] ?? '')) ? $this->device : null;
		}
		return $this->device;
	}

	public function get_var(string $query): mixed {
		if ($this->callFails($query)) {
			return null;
		}
		$this->queries[] = $query;
		$args = $this->prepared[$query] ?? array();
		if ('SELECT DATABASE()' === $query) {
			return 'clm_test';
		}
		if (str_contains($query, 'SELECT p.is_territory_servant FROM %i p')) {
			$participantId = (string) ($args[2] ?? '');
			return in_array($participantId, $this->territoryServants, true) ? '1' : '0';
		}
		if (str_contains($query, 'SELECT option_value FROM %i WHERE option_name = %s')) {
			return $this->abuseControlOptions[(string) ($args[1] ?? '')] ?? null;
		}
		if (str_contains($query, 'GET_LOCK(')) {
			$this->abuseLockEvents[] = array(
				'operation' => 'acquire',
				'name' => (string) ($args[0] ?? ''),
			);
			return $this->denyAbuseLocks ? '0' : '1';
		}
		if (str_contains($query, 'RELEASE_LOCK(')) {
			$this->abuseLockEvents[] = array(
				'operation' => 'release',
				'name' => (string) ($args[0] ?? ''),
			);
			return '1';
		}
		// The account one publisher is linked to (Mobile::linked_account_id()).
		if (str_contains($query, 'SELECT wp_user_id FROM %i WHERE participant_id = %s LIMIT 1')) {
			$links = $this->userLinks;
			if (is_array($this->userLink)) {
				$links[(int) $this->userLink['wp_user_id']] ??= $this->userLink;
			}
			foreach ($links as $link) {
				if ((string) ($link['participant_id'] ?? '') === (string) ($args[1] ?? '')) {
					return (string) $link['wp_user_id'];
				}
			}
			return null;
		}
		if (str_contains($query, "source <> 'link' AND created_by = %d")) {
			return (string) $this->waitingCodeCount;
		}
		if (str_contains($query, "source = 'link' AND created_by = %d")) {
			return (string) $this->waitingLinkCount;
		}
		if (str_ends_with((string) ($args[0] ?? ''), 'clm_mobile_pairing_grants')) {
			$tokenHash = (string) ($args[1] ?? '');
			$now = (string) ($args[2] ?? '');
			return is_array($this->grant)
				&& hash_equals((string) ($this->grant['token_hash'] ?? ''), $tokenHash)
				&& empty($this->grant['consumed_at'])
				&& empty($this->grant['revoked_at'])
				&& (string) ($this->grant['expires_at'] ?? '') >= $now
					? (string) ($this->grant['id'] ?? '')
					: null;
		}
		if (str_ends_with((string) ($args[0] ?? ''), 'clm_mobile_refresh_tokens')) {
			$hash = (string) ($args[1] ?? '');
			$deviceId = (string) ($args[2] ?? '');
			return $deviceId === (string) ($this->device['id'] ?? '') ? ($this->retired[$hash] ?? null) : null;
		}
		if (str_ends_with((string) ($args[0] ?? ''), 'clm_participants')) {
			return $this->participantActive
				&& ( ! $this->participantDeparted || ! str_contains( $query, 'p.leave_date IS NULL' ) )
					? ( $this->device['participant_id'] ?? null )
					: null;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, mixed $output = null): array {
		if ($this->callFails($query)) {
			return array();
		}
		$this->queries[] = $query;
		unset($output);
		// Authoritative active groups for a batch of users (Access::verified_user_groups_for_users()).
		if (str_contains($query, 'SELECT og.user_id, og.group_id')) {
			$args = $this->prepared[$query] ?? array();
			$userIds = array_map('intval', array_slice($args, 2));
			$rows = array();
			foreach ($userIds as $uid) {
				$groups = array_key_exists($uid, $this->userGroupIds) ? $this->userGroupIds[$uid] : $this->groupIds;
				foreach ($groups as $gid) {
					$rows[] = array('user_id' => $uid, 'group_id' => $gid);
				}
			}
			return $rows;
		}
		// Stored links for a batch of users (User_Links::for_users()).
		if (str_contains($query, 'WHERE l.participant_id IS NOT NULL AND l.wp_user_id IN (')) {
			$args = $this->prepared[$query] ?? array();
			$wanted = array_fill_keys(array_map('intval', array_slice($args, 3)), true);
			$links = $this->userLinks;
			if (is_array($this->userLink)) {
				$links[(int) $this->userLink['wp_user_id']] ??= $this->userLink;
			}
			ksort($links, SORT_NUMERIC);
			$rows = array();
			foreach ($links as $uid => $link) {
				if (isset($wanted[(int) $uid])) {
					$rows[] = $link;
				}
			}
			return $rows;
		}
		// Stored supplementary duties for a batch of users (Special_Assignments::assignments_for_users()).
		if (str_contains($query, 'SELECT user_id, assignment FROM %i WHERE user_id IN (')) {
			$args = $this->prepared[$query] ?? array();
			$userIds = array_map('intval', array_slice($args, 1));
			$rows = array();
			foreach ($userIds as $uid) {
				foreach ($this->specialAssignmentRows[$uid] ?? array() as $row) {
					$rows[] = array(
						'user_id'    => $uid,
						'assignment' => (string) ($row['assignment'] ?? ''),
					);
				}
			}
			return $rows;
		}
		// Publisher offices for a batch of participants (Special_Assignments::valid_assignments_for_users()).
		if (str_contains($query, 'SELECT p.id, p.active, p.is_elder, p.is_ministerial_servant, g.active AS group_active')) {
			$args = $this->prepared[$query] ?? array();
			$participantIds = array_map('strval', array_slice($args, 2));
			$rows = array();
			foreach ($participantIds as $participantId) {
				if (in_array($participantId, $this->elders, true)) {
					$rows[] = array(
						'id'                     => $participantId,
						'active'                 => 1,
						'is_elder'               => 1,
						'is_ministerial_servant' => 0,
						'group_active'           => 1,
					);
				}
			}
			return $rows;
		}
		// A user's stored duties, and whether a linked publisher holds an office
		// (Special_Assignments::check_validity()).
		if (str_contains($query, 'SELECT user_id, assignment, assigned_by, created_at FROM %i WHERE user_id = %d')) {
			return $this->specialAssignmentRows[(int) (($this->prepared[$query] ?? array())[1] ?? 0)] ?? array();
		}
		if (str_contains($query, 'SELECT p.active, p.is_elder, p.is_ministerial_servant, g.active AS group_active')) {
			return in_array((string) (($this->prepared[$query] ?? array())[2] ?? ''), $this->elders, true)
				? array(array('active' => 1, 'is_elder' => 1, 'is_ministerial_servant' => 0, 'group_active' => 1))
				: array();
		}
		if ( str_contains( $query, 'SELECT p.id,p.first_name,p.last_name,g.label AS group_label' ) ) {
			if (! $this->participantActive || ( $this->participantDeparted && str_contains( $query, 'p.leave_date IS NULL' ) )) {
				return array();
			}
			return $this->directoryRows ?? array(
				array(
					'id'          => 'participant-1',
					'first_name'  => 'Example',
					'last_name'   => 'Participant',
					'group_label' => 'Group 1',
				),
			);
		}
		// Elders, group leaders and household contacts (Mobile::publisher_powers()).
		if (str_contains($query, 'AS led_group_id')) {
			$one = str_contains($query, 'AND p.id = %s') ? (string) (($this->prepared[$query] ?? array())[4] ?? '') : null;
			$rows = array();
			foreach ($this->publisherPowers as $id => $power) {
				if (null === $one || $one === (string) $id) {
					$rows[] = $power + array('id' => (string) $id, 'is_elder' => '0', 'led_group_id' => null, 'household_id' => null, 'household_group_id' => null);
				}
			}
			return $rows;
		}
		// Every account link, to decide each listed publisher's kind (Mobile::linked_account_ids()).
		if (str_contains($query, 'SELECT wp_user_id, participant_id FROM %i WHERE participant_id IS NOT NULL')) {
			$links = $this->userLinks;
			if (is_array($this->userLink)) {
				$links[(int) $this->userLink['wp_user_id']] ??= $this->userLink;
			}
			ksort($links);
			return array_values(array_map(
				static fn (array $link): array => array(
					'wp_user_id'     => (int) $link['wp_user_id'],
					'participant_id' => (string) $link['participant_id'],
				),
				$links
			));
		}
		// Waiting one-time codes: the SQL scope is approximated by returning the
		// stored waiting code; Mobile filters visibility again in PHP.
		if (str_contains($query, "WHERE g.source <> 'link' AND g.consumed_at IS NULL AND g.revoked_at IS NULL")) {
			$args = $this->prepared[$query] ?? array();
			return is_array($this->grant)
				&& 'link' !== ($this->grant['source'] ?? 'code')
				&& empty($this->grant['consumed_at'])
				&& empty($this->grant['revoked_at'])
				&& (string) $this->grant['expires_at'] >= (string) ($args[3] ?? '')
				? array(
					$this->grant + array(
						'first_name'  => empty($this->grant['participant_id']) ? null : 'Example',
						'last_name'   => empty($this->grant['participant_id']) ? null : 'Participant',
						'group_id'    => empty($this->grant['participant_id']) ? null : $this->pairingParticipant['group_id'],
						'group_label' => empty($this->grant['participant_id']) ? null : 'Group 1',
					),
				)
				: array();
		}
		if (str_contains($query, "WHERE g.source = 'link'")) {
			$person = $this->participants[(string) ($this->grant['participant_id'] ?? '')] ?? null;
			return is_array($this->grant) && 'link' === ($this->grant['source'] ?? null)
				? array(
					$this->grant + array(
						'first_name'  => $person['first_name'] ?? 'Example',
						'last_name'   => $person['last_name'] ?? 'Participant',
						'group_id'    => $person['group_id'] ?? $this->pairingParticipant['group_id'],
						'group_label' => 'Group ' . (string) ($person['group_id'] ?? 1),
						'revoked_by'  => null,
					),
				)
				: array();
		}
		if (! str_contains($query, 'SELECT option_name, option_value FROM %i')) {
			return array();
		}
		$args = $this->prepared[$query] ?? array();
		$now = (int) ($args[3] ?? time());
		$limit = (int) ($args[4] ?? 20);
		$rows = array();
		foreach ($this->abuseControlOptions as $name => $value) {
			if (str_starts_with($name, 'clm_overseer_abuse_timeout_') && ctype_digit($value) && (int) $value <= $now) {
				$rows[] = array('option_name' => $name, 'option_value' => $value);
			}
		}
		usort($rows, static fn(array $left, array $right): int => strcmp($left['option_name'], $right['option_name']));
		return array_slice($rows, 0, $limit);
	}

	/** @return list<int|string> */
	public function get_col(string $query): array {
		if ($this->callFails($query)) {
			return array();
		}
		$this->queries[] = $query;
		if (str_contains($query, 'SELECT id FROM %i WHERE active = 1')) {
			return $this->activeGroupIds ?? $this->groupIds;
		}
		// Linked territory servants for a batch of users (Territory_Servants::linked_servant_user_ids()).
		if (str_contains($query, 'SELECT l.wp_user_id FROM %i l') && str_contains($query, 'p.is_territory_servant = 1')) {
			$args = $this->prepared[$query] ?? array();
			$userIds = array_map('intval', array_slice($args, 3, -1));
			$links = $this->userLinks;
			if (is_array($this->userLink)) {
				$links[(int) $this->userLink['wp_user_id']] ??= $this->userLink;
			}
			$matched = array();
			foreach ($userIds as $uid) {
				$link = $links[$uid] ?? null;
				if (
					is_array($link)
					&& 1 === (int) ($link['participant_active'] ?? 0)
					&& 1 === (int) ($link['group_active'] ?? 0)
					&& empty($link['group_deleted_at'])
					&& in_array((string) ($link['participant_id'] ?? ''), $this->territoryServants, true)
				) {
					$matched[] = $uid;
				}
			}
			return $matched;
		}
		// Single-user authoritative groups (Access::verified_user_groups() / Access::user_groups()).
		if (str_contains($query, 'SELECT og.group_id')) {
			$uid = (int) (($this->prepared[$query] ?? array())[2] ?? 0);
			if (array_key_exists($uid, $this->userGroupIds)) {
				return $this->userGroupIds[$uid];
			}
			return $this->groupIds;
		}
		// A maker's connected administrator Android phones, to find the one that
		// made an administrator's link or code (Mobile::issuing_phone_is_connected()).
		if (str_contains($query, "SELECT id FROM %i WHERE wp_user_id = %d AND mode = 'admin' AND platform = 'android' AND revoked_at IS NULL")) {
			$args = $this->prepared[$query] ?? array();
			$ids = array();
			foreach (array_merge(array($this->device), array_values($this->otherDevices)) as $row) {
				if (
					isset($row['id'])
					&& (int) ($row['wp_user_id'] ?? 0) === (int) ($args[1] ?? -1)
					&& 'admin' === ($row['mode'] ?? null)
					&& 'android' === ($row['platform'] ?? null)
					&& empty($row['revoked_at'])
				) {
					$ids[] = (string) $row['id'];
				}
			}
			return $ids;
		}
		return $this->groupIds;
	}

	public function insert(string $table, array $data, array $format = array()): int|false {
		unset($format);
		if ($this->callFails('INSERT ' . $table)) {
			return false;
		}
		if (null !== $this->failInsertTable && str_ends_with($table, $this->failInsertTable)) {
			$this->last_error = 'forced insert failure';
			return false;
		}
		if (str_ends_with($table, 'clm_audit_log')) {
			$this->auditInserts[] = $data;
		}
		if (str_ends_with($table, 'clm_mobile_request_nonces')) {
			$hash = (string) $data['nonce_hash'];
			if (isset($this->nonces[$hash])) {
				$this->last_error = 'Duplicate entry';
				return false;
			}
			$this->nonces[$hash] = (string) $data['expires_at'];
		}
		if (str_ends_with($table, 'clm_mobile_refresh_tokens')) {
			$hash = (string) $data['token_hash'];
			if (isset($this->retired[$hash])) {
				$this->last_error = 'Duplicate entry';
				return false;
			}
			$this->retired[$hash] = (string) $data['expires_at'];
		}
		if (str_ends_with($table, 'clm_mobile_pairing_grants')) {
			$this->grantInsertHashes[] = (string) $data['token_hash'];
			if ($this->duplicateGrantInserts > 0) {
				--$this->duplicateGrantInserts;
				$this->last_error = "Duplicate entry '" . (string) $data['token_hash'] . "' for key 'uniq_pairing_token'";
				return false;
			}
			$this->grant = array_merge(
				array(
					'consumed_at'           => null,
					'consumed_by_device_id' => null,
					'revoked_at'            => null,
				),
				$data
			);
		}
		if (str_ends_with($table, 'clm_mobile_devices')) {
			++$this->deviceInsertCount;
			$this->lastDeviceInsert = $data;
		}
		++$this->insert_id;
		return 1;
	}

	public function update(string $table, array $data, array $where, array $format = array(), array $whereFormat = array()): int|false {
		unset($format, $whereFormat);
		if ($this->callFails('UPDATE ' . $table)) {
			return false;
		}
		if (null !== $this->failUpdateTable && str_ends_with($table, $this->failUpdateTable)) {
			$this->last_error = 'forced update failure';
			return false;
		}
		if (
			str_ends_with($table, 'clm_mobile_pairing_grants')
			&& is_array($this->grant)
			&& (string) ($where['id'] ?? '') === (string) ($this->grant['id'] ?? '')
		) {
			$this->grant = array_merge($this->grant, $data);
			return 1;
		}
		if (str_ends_with($table, 'clm_mobile_devices') && isset($this->otherDevices[(string) ($where['id'] ?? '')])) {
			$this->otherDevices[(string) $where['id']] = array_merge($this->otherDevices[(string) $where['id']], $data);
			return 1;
		}
		if (str_ends_with($table, 'clm_mobile_devices') && (string) ($where['id'] ?? '') === (string) ($this->device['id'] ?? '')) {
			if (isset($where['refresh_token_hash']) && (string) $where['refresh_token_hash'] !== (string) $this->device['refresh_token_hash']) {
				return 0;
			}
			$this->deviceUpdates[] = $data;
			$this->device          = array_merge($this->device, $data);
			return 1;
		}
		if (
			str_ends_with($table, 'clm_mobile_pairing_grants')
			&& is_array($this->grant)
			&& (string) ($where['id'] ?? '') === (string) ($this->grant['id'] ?? '')
		) {
			$this->grant = array_merge($this->grant, $data);
			return 1;
		}
		return 0;
	}

	public function query(string $query): int|false {
		if ($this->callFails($query)) {
			return false;
		}
		if ('START TRANSACTION' === $query) {
			$this->transactionSnapshot = array(
				'device'           => $this->device,
				'otherDevices'     => $this->otherDevices,
				'grant'            => $this->grant,
				'retired'          => $this->retired,
				'auditInserts'     => $this->auditInserts,
				'deviceInsertCount' => $this->deviceInsertCount,
				'lastDeviceInsert' => $this->lastDeviceInsert,
			);
			$this->last_error = '';
			return 0;
		}
		if ('COMMIT' === $query) {
			if ($this->failCommit) {
				// Model the conservative case where the server lost the COMMIT
				// acknowledgement after the database made changes durable.
				$this->transactionSnapshot = null;
				$this->last_error = 'forced ambiguous commit failure';
				return false;
			}
			$this->transactionSnapshot = null;
			$this->last_error = '';
			return 0;
		}
		if ('ROLLBACK' === $query) {
			if ($this->failRollback) {
				$this->last_error = 'forced rollback failure';
				return false;
			}
			if (is_array($this->transactionSnapshot)) {
				$this->device = $this->transactionSnapshot['device'];
				$this->otherDevices = $this->transactionSnapshot['otherDevices'];
				$this->grant = $this->transactionSnapshot['grant'];
				$this->retired = $this->transactionSnapshot['retired'];
				$this->auditInserts = $this->transactionSnapshot['auditInserts'];
				$this->deviceInsertCount = $this->transactionSnapshot['deviceInsertCount'];
				$this->lastDeviceInsert = $this->transactionSnapshot['lastDeviceInsert'];
			}
			$this->transactionSnapshot = null;
			$this->last_error = '';
			return 0;
		}
		$args = $this->prepared[$query] ?? array();
		if (str_contains($query, 'INSERT INTO %i (option_name, option_value, autoload)')) {
			$name = (string) ($args[1] ?? '');
			$value = (string) ($args[2] ?? '');
			$changed = ! array_key_exists($name, $this->abuseControlOptions) || $this->abuseControlOptions[$name] !== $value;
			$this->abuseControlOptions[$name] = $value;
			$this->last_error = '';
			return $changed ? 1 : 0;
		}
		if (str_contains($query, 'DELETE FROM %i WHERE option_name = %s')) {
			$name = (string) ($args[1] ?? '');
			$existed = array_key_exists($name, $this->abuseControlOptions);
			unset($this->abuseControlOptions[$name]);
			$this->last_error = '';
			return $existed ? 1 : 0;
		}
		if (str_contains($query, 'DELETE FROM %i WHERE option_name LIKE %s')) {
			$count = count($this->abuseControlOptions);
			$this->abuseControlOptions = array();
			$this->last_error = '';
			return $count;
		}
		if (
			is_array($this->grant)
			&& str_ends_with((string) ($args[0] ?? ''), 'clm_mobile_pairing_grants')
			&& (
				(int) ($this->grant['wp_user_id'] ?? 0) === (int) ($args[2] ?? 0)
				|| (int) ($this->grant['created_by'] ?? 0) === (int) ($args[3] ?? 0)
			)
			&& empty($this->grant['consumed_at'])
			&& empty($this->grant['revoked_at'])
			&& (
				! str_contains($query, '(scopes IS NULL OR scopes <> %s)')
				|| (string) ($this->grant['scopes'] ?? '') !== (string) ($args[3] ?? '')
			)
		) {
			$this->grant['revoked_at'] = (string) ($args[1] ?? '');
			return 1;
		}
		if (
			str_ends_with((string) ($args[0] ?? ''), 'clm_mobile_devices')
			&& (int) ($this->device['wp_user_id'] ?? 0) === (int) ($args[3] ?? 0)
			&& empty($this->device['revoked_at'])
			&& (
				! str_contains($query, '(scopes IS NULL OR scopes <> %s)')
				|| (string) ($this->device['scopes'] ?? '') !== (string) ($args[4] ?? '')
			)
		) {
			$this->device['revoked_at'] = (string) ($args[1] ?? '');
			$this->device['updated_at'] = (string) ($args[2] ?? '');
			return 1;
		}
		return 0;
	}

	public function esc_like(string $value): string {
		return addcslashes($value, '_%\\');
	}
}

/** Capture bounded mobile-retention statements without a database dependency. */
final class MobileCleanupWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<int> */
	public array $failingQueries = array();
	/** @var list<string> */
	public array $queries = array();

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		$index = count($this->queries) - 1;
		if (in_array($index, $this->failingQueries, true)) {
			$this->last_error = 'Simulated cleanup failure';
			return false;
		}
		$this->last_error = '';
		return 0;
	}
}

/** Inject wpdb failures into user-visible mobile reads. */
final class MobileReadSafetyWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public string $fail_read = '';
	/** @var list<string> */
	public array $reads = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array<string,mixed>>|null */
	public ?array $weekRows = null;
	/** @var list<array<string,mixed>> */
	public array $partRows = array();
	/** @var list<array<string,mixed>> */
	public array $assignmentRows = array();
	/** @var list<array<string,mixed>> */
	public array $supportRows = array();
	/** @var list<array<string,mixed>> */
	public array $serviceRows = array();
	/** @var list<array<string,mixed>> */
	public array $publicTalkRows = array();
	/** @var list<array<string,mixed>> */
	public array $eventRows = array();
	/** @var list<array<string,mixed>> Rows of the public special events read (since plugin 0.1.234). */
	public array $specialEventRows = array();
	/** @var list<array<string,mixed>> */
	public array $deviceRows = array();
	/** @var array<string,list<string>> Archived months by setting key, such as supportArchivedMonths. */
	public array $archivedMonths = array();
	/** @var array<string,list<string>> Published months by schedule, such as midweek; none is published until a test says so. */
	public array $publishedMonths = array();
	/** @var list<string> The setting keys read, in order. */
	public array $settingReads = array();
	/** @var array<string,mixed>|null */
	public ?array $userLink = null;
	public ?int $failScopeUserId = null;
	/** @var array<int,int> */
	public array $scopeReadsByUser = array();
	/** @var array<int,int> */
	public array $linkReadsByUser = array();
	public int $activeGroupReadCount = 0;
	/** What the current-elder check (Meeting_Attendance::participant_is_elder) reads, or null. */
	public ?string $elderFlag = null;
	/** The saved classroomCount setting, or null when it was never saved. */
	public ?int $classroomCount = null;
	/** @var array<string,array<int,mixed>> */
	private array $prepared = array();
	private int $sequence = 0;

	public function prepare( string $query, mixed ...$args ): string {
		$key = $query . ' /*mobile-read-test-' . ++$this->sequence . '*/';
		$this->prepared[ $key ] = $args;
		return $key;
	}

	/** @return array<int,mixed> */
	public function preparedArgsFor( string $query ): array {
		return $this->prepared[ $query ] ?? array();
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		$args = $this->prepared[ $query ] ?? array();
		if ( str_contains( $query, 'WHERE og.user_id = %d' ) ) {
			$user_id = (int) end( $args );
			$this->scopeReadsByUser[ $user_id ] = ( $this->scopeReadsByUser[ $user_id ] ?? 0 ) + 1;
			if ( $this->failScopeUserId === $user_id ) {
				$this->last_error = 'forced effective-status scope failure';
				return array();
			}
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1' ) ) {
			++$this->activeGroupReadCount;
		}
		$this->last_error = '';
		return array( 1 );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		$kind            = $this->result_kind( $query );
		$this->reads[]   = $kind;
		$this->queries[] = $query;
		if ( $kind === $this->fail_read ) {
			$this->last_error = 'forced mobile read failure';
			return array();
		}
		$this->last_error = '';
		$args             = $this->prepared[ $query ] ?? array();
		if ( str_contains( $query, 'SELECT kind,month,published_at,reminded_for,reminded_step' ) ) {
			$rows = array();
			foreach ( $this->publishedMonths as $schedule => $months ) {
				foreach ( $months as $month ) {
					if ( $month >= $args[1] && $month <= $args[2] ) {
						$rows[] = array(
							'kind'          => $schedule,
							'month'         => $month,
							'published_at'  => '2029-12-20 09:15:00',
							'reminded_for'  => null,
							'reminded_step' => null,
						);
					}
				}
			}
			return $rows;
		}
		if ( 'weeks' === $kind && null !== $this->weekRows ) {
			// As the SQL reads them: by stored year.
			return array_values(
				array_filter(
					$this->weekRows,
					static fn( array $week ): bool => (int) $week['year'] >= (int) ( $args[1] ?? 0 ) && (int) $week['year'] <= (int) ( $args[2] ?? 9999 )
				)
			);
		}
		if ( 'weeks' === $kind ) {
			return $this->weekRows ?? array(
				array(
					'id'            => 'week-1',
					'week_date'     => 'JANUARY 3',
					'month'         => 1,
					'year'          => 2030,
					'bible_reading' => 'Genesis 1-2',
					'updated_at'    => '2030-01-01 00:00:00',
				),
			);
		}
		if ( 'parts' === $kind ) {
			if ( str_contains( $query, 'WHERE meeting_week_id = %s' ) ) {
				$week_id = (string) ( $args[1] ?? '' );
				return array_values(
					array_filter(
						$this->partRows,
						static fn( array $part ): bool => (string) ( $part['meeting_week_id'] ?? '' ) === $week_id
					)
				);
			}
			return $this->partRows;
		}
		if ( 'self_assignments' === $kind ) {
			$participant_id = (string) ( $args[2] ?? '' );
			$week_ids       = array_map( 'strval', array_slice( $args, 3 ) );
			$parts_by_id    = array();
			foreach ( $this->partRows as $part ) {
				$parts_by_id[ (string) $part['id'] ] = $part;
			}
			$joined = array();
			foreach ( $this->assignmentRows as $row ) {
				if ( (string) ( $row['participant_id'] ?? '' ) !== $participant_id ) {
					continue;
				}
				$part = $parts_by_id[ (string) ( $row['meeting_part_id'] ?? '' ) ] ?? null;
				if ( ! is_array( $part ) || ! in_array( (string) ( $part['meeting_week_id'] ?? '' ), $week_ids, true ) ) {
					continue;
				}
				$joined[] = array(
					'id'              => (string) $row['id'],
					'meeting_part_id' => (string) $row['meeting_part_id'],
					'participant_id'  => (string) $row['participant_id'],
					'role'            => (string) $row['role'],
					'classroom'       => (string) ( $row['classroom'] ?? 'main' ),
					'meeting_week_id' => (string) $part['meeting_week_id'],
					'section'         => (string) $part['section'],
					'part_number'     => (int) $part['part_number'],
					'title'           => (string) $part['title'],
					'part_type'       => (string) $part['part_type'],
					// Only for a query that asks for it, as the database does.
					'study_point'     => str_contains( $query, 'mp.study_point' ) ? ( $part['study_point'] ?? null ) : null,
				);
			}
			return $joined;
		}
		if ( 'assignments' === $kind ) {
			return $this->assignmentRows;
		}
		if ( 'self_support' === $kind ) {
			$participant_id = (string) ( $args[1] ?? '' );
			$week_ids       = array_map( 'strval', array_slice( $args, 2 ) );
			return array_values(
				array_filter(
					$this->supportRows,
					static fn( array $row ): bool => (string) ( $row['participant_id'] ?? '' ) === $participant_id
						&& in_array( (string) ( $row['meeting_week_id'] ?? '' ), $week_ids, true )
				)
			);
		}
		if ( 'support' === $kind ) {
			return $this->supportRows;
		}
		if ( 'service' === $kind ) {
			// The same conditions as the SQL: the date range, then, for
			// GET /assignments, the publisher's own rows and his group's cart duties.
			$rows = self::rows_between( $this->serviceRows, 'assignment_date', (string) ( $args[3] ?? '' ), (string) ( $args[4] ?? '' ) );
			if ( str_contains( $query, 'AND (a.participant_id = %s OR (a.kind = %s AND a.group_id = %d))' ) ) {
				$participant_id = (string) ( $args[5] ?? '' );
				$cart_kind      = (string) ( $args[6] ?? '' );
				$group_id       = (int) ( $args[7] ?? 0 );
				$rows           = array_values(
					array_filter(
						$rows,
						static fn( array $row ): bool => (string) ( $row['participant_id'] ?? '' ) === $participant_id
							|| ( (string) ( $row['kind'] ?? '' ) === $cart_kind && (int) ( $row['group_id'] ?? 0 ) === $group_id )
					)
				);
			}
			return $rows;
		}
		if ( in_array( $kind, array( 'public_talks', 'self_public_talks', 'next_public_talk' ), true ) ) {
			// The table of talks and the five joins of a name come first.
			$rows = self::rows_between( $this->publicTalkRows, 'date', (string) ( $args[6] ?? '' ), (string) ( $args[7] ?? '' ) );
			if ( 'self_public_talks' === $kind ) {
				$participant_id = (string) ( $args[8] ?? '' );
				$rows           = array_values(
					array_filter(
						$rows,
						static fn( array $row ): bool => (string) ( $row['speaker_participant_id'] ?? '' ) === $participant_id
							|| (string) ( $row['chairman_participant_id'] ?? '' ) === $participant_id
							|| (string) ( $row['watchtower_reader_participant_id'] ?? '' ) === $participant_id
							|| (string) ( $row['opening_prayer_participant_id'] ?? '' ) === $participant_id
							|| (string) ( $row['closing_prayer_participant_id'] ?? '' ) === $participant_id
					)
				);
			}
			if ( 'next_public_talk' === $kind ) {
				$excluded = (string) ( $args[8] ?? '' );
				$rows     = array_slice(
					array_values( array_filter( $rows, static fn( array $row ): bool => (string) ( $row['status'] ?? 'planned' ) !== $excluded ) ),
					0,
					(int) end( $args )
				);
			}
			return $rows;
		}
		if ( 'visit_talks' === $kind ) {
			$dates = array_slice( $args, 1 );
			return array_values(
				array_filter(
					$this->publicTalkRows,
					static fn( array $row ): bool => 0 === (int) ( $row['is_local'] ?? 1 ) && 'cancelled' !== ( $row['status'] ?? 'planned' ) && in_array( $row['date'], $dates, true )
				)
			);
		}
		if ( 'events' === $kind ) {
			return $this->eventRows;
		}
		if ( 'special_events' === $kind ) {
			return $this->specialEventRows;
		}
		if ( 'devices' === $kind ) {
			return $this->deviceRows;
		}
		if ( 'settings' === $kind ) {
			$key                  = (string) end( $args );
			$this->settingReads[] = $key;
			return isset( $this->archivedMonths[ $key ] )
				? array(
					array(
						'setting_value' => wp_json_encode( $this->archivedMonths[ $key ] ),
						'is_encrypted'  => 0,
					),
				)
				: array();
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$args            = $this->prepared[ $query ] ?? array();
		$this->queries[] = $query;
		if ( str_contains( $query, 'WHERE l.wp_user_id = %d' ) ) {
			$user_id = (int) end( $args );
			$this->linkReadsByUser[ $user_id ] = ( $this->linkReadsByUser[ $user_id ] ?? 0 ) + 1;
			$this->last_error = '';
			return is_array( $this->userLink ) && $user_id === (int) ( $this->userLink['wp_user_id'] ?? 0 )
				? $this->userLink
				: null;
		}
		if ( null !== $this->classroomCount && 'classroomCount' === end( $args ) ) {
			$this->last_error = '';
			return array(
				'setting_value' => (string) $this->classroomCount,
				'is_encrypted'  => 0,
			);
		}
		$this->reads[] = 'participant';
		if ( 'participant' === $this->fail_read ) {
			$this->last_error = 'forced mobile participant read failure';
			return null;
		}
		$this->last_error = '';
		return array(
			'id'         => 'participant-1',
			'group_id'   => 1,
			'first_name' => 'Example',
			'last_name'  => 'Participant',
		);
	}

	public function get_var( string $query ): mixed {
		$this->last_error = '';
		return str_contains( $query, 'SELECT p.is_elder FROM %i p' ) ? $this->elderFlag : null;
	}

	/**
	 * Rows whose date column is inside a range, as `BETWEEN %s AND %s` reads them.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	private static function rows_between( array $rows, string $column, string $from, string $to ): array {
		return array_values(
			array_filter(
				$rows,
				static fn( array $row ): bool => (string) ( $row[ $column ] ?? '' ) >= $from && (string) ( $row[ $column ] ?? '' ) <= $to
			)
		);
	}

	private function result_kind( string $query ): string {
		return match ( true ) {
			str_contains( $query, 'SELECT d.id, d.participant_id' ) => 'devices',
			str_contains( $query, 'SELECT a.id,a.kind,a.slot_key' ) => 'service',
			str_contains( $query, 'AND (t.speaker_participant_id = %s OR' ) => 'self_public_talks',
			str_contains( $query, 'AND t.status <> %s' ) => 'next_public_talk',
			str_contains( $query, 'SELECT t.*,speaker.first_name' ) => 'public_talks',
			str_contains( $query, 'SELECT id,date,title,speaker_name' ) => 'visit_talks',
			str_contains( $query, 'SELECT id,type,label,start_date,end_date,circuit_overseer_name' ) => 'events',
			str_contains( $query, 'SELECT id, type, label, start_date, end_date, cancels_midweek' ) => 'special_events',
			str_contains( $query, 'WHERE year BETWEEN' ) => 'weeks',
			str_contains( $query, 'SELECT * FROM %i WHERE meeting_week_id IN' )
				|| str_contains( $query, 'FROM %i WHERE meeting_week_id = %s' ) => 'parts',
			str_contains( $query, 'WHERE a.participant_id = %s' ) => 'self_assignments',
			str_contains( $query, 'SELECT a.id, a.meeting_part_id' ) => 'assignments',
			str_contains( $query, 'WHERE sa.participant_id = %s' ) => 'self_support',
			str_contains( $query, 'SELECT sa.id,sa.meeting_week_id' ) => 'support',
			str_contains( $query, 'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s' ) => 'settings',
			default => 'other',
		};
	}
}

/** Protect the narrow mobile trust boundary from accidental expansion. */
final class MobileBackendTest extends TestCase {
	private mixed $originalWpdb;
	private int $originalUserId;
	private string $originalNow;
	private string $originalSessionToken;
	private bool $hadOriginalPermalinkStructure;
	private mixed $originalPermalinkStructure;
	/** @var array<int,array<string,array<string,mixed>>> */
	private array $originalSessions;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private MobileProtocolWpdb $protocolDb;
	private OpenSSLAsymmetricKey $privateKey;
	private string $accessToken;
	private string $refreshToken;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalNow = (string) $GLOBALS['clm_test_now'];
		$this->originalSessionToken = (string) $GLOBALS['clm_test_session_token'];
		$this->hadOriginalPermalinkStructure = array_key_exists('permalink_structure', $GLOBALS['clm_test_options']);
		$this->originalPermalinkStructure = $GLOBALS['clm_test_options']['permalink_structure'] ?? null;
		$this->originalSessions = $GLOBALS['clm_test_sessions'];
		$this->originalUsers = $GLOBALS['clm_test_users'];
		$GLOBALS['clm_test_current_user_id'] = 17;
		$GLOBALS['clm_test_users'][17] = new WP_User(17);
		$GLOBALS['clm_test_transients'] = array();
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_now'] = gmdate('Y-m-d H:i:s');
		$GLOBALS['clm_test_session_token'] = '';
		$GLOBALS['clm_test_sessions'] = array();
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
		$GLOBALS['clm_test_registered_rest_routes'] = array();
		$_SERVER['REMOTE_ADDR'] = '192.0.2.55';
		unset($_SERVER['HTTP_X_FORWARDED_FOR']);
		$key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
		self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
		$this->privateKey = $key;
		$details = openssl_pkey_get_details($key);
		self::assertIsArray($details);
		$publicDer = preg_replace('/-----[^-]+-----|\s+/', '', (string) $details['key']);
		self::assertIsString($publicDer);
		$this->accessToken = $this->token('access');
		$this->refreshToken = $this->token('refresh');
		$this->protocolDb = new MobileProtocolWpdb();
		$this->protocolDb->device = array(
			'id' => 'device-1',
			'participant_id' => 'participant-1',
			'wp_user_id' => null,
			'issuer_session_hash' => str_repeat('a', 64),
			'mode' => 'participant',
			'scopes' => 'schedule:read assignments:self',
			'platform' => 'android',
			'created_by' => 17,
			'public_key_der' => $publicDer,
			'access_token_hash' => Crypto::token_hash($this->accessToken, 'mobile.access'),
			'access_expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
			'refresh_token_hash' => Crypto::token_hash($this->refreshToken, 'mobile.refresh'),
			'refresh_expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
			'revoked_at' => null,
		);
		$GLOBALS['wpdb'] = $this->protocolDb;
	}

	protected function tearDown(): void {
		unset($GLOBALS['EZSQL_ERROR']);
		$cache = new ReflectionProperty(CLM\OverseerSuite\Access::class, 'group_cache');
		$groups = $cache->getValue();
		unset($groups[17], $groups[18], $groups[19], $groups[99]);
		$cache->setValue(null, $groups);
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = $this->originalUserId;
		$GLOBALS['clm_test_now'] = $this->originalNow;
		$GLOBALS['clm_test_session_token'] = $this->originalSessionToken;
		if ($this->hadOriginalPermalinkStructure) {
			$GLOBALS['clm_test_options']['permalink_structure'] = $this->originalPermalinkStructure;
		} else {
			unset($GLOBALS['clm_test_options']['permalink_structure']);
		}
		$GLOBALS['clm_test_sessions'] = $this->originalSessions;
		$GLOBALS['clm_test_users'] = $this->originalUsers;
		$GLOBALS['clm_test_transients'] = array();
		unset($GLOBALS['clm_test_registered_rest_routes']);
		unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
		parent::tearDown();
	}

	/** A valid signature authenticates, while replaying its nonce is rejected. */
	public function test_signed_request_is_accepted_once_and_replay_is_rejected(): void {
		$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_1234567890123456');
		$permission = Mobile::permission('schedule:read');
		$deviceFailureKey = new ReflectionMethod(Mobile::class, 'authenticated_device_failure_key');
		$deviceKey = $deviceFailureKey->invoke(null, 'device-1');
		$deviceRequestKey = new ReflectionMethod(Mobile::class, 'authenticated_device_request_key');
		$requestKey = $deviceRequestKey->invoke(null, 'device-1', 'read');
		$sourceKey = (new ReflectionMethod(Mobile::class, 'failure_key'))->invoke(null, 'auth');

		self::assertTrue($permission($request));
		self::assertFalse($this->mobileAbuseState($deviceKey), 'A successful request must release its exact device reservation.');
		$requestState = $this->mobileAbuseState($requestKey);
		self::assertIsArray($requestState);
		self::assertCount(1, $requestState['reservations'], 'A successful signed read must consume the device read allowance.');
		self::assertFalse($this->mobileAbuseState($sourceKey), 'A verified device must release its shared-source reservation.');
		// A replay is a second HTTP request carrying the same signed nonce.
		$replay = $permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_1234567890123456'));
		self::assertInstanceOf(WP_Error::class, $replay);
		self::assertSame('clm_mobile_auth_failed', $replay->get_error_code());
		self::assertFalse($this->mobileAbuseState($deviceKey), 'A nonce replay must not consume the authenticated-device budget.');
		$requestState = $this->mobileAbuseState($requestKey);
		self::assertIsArray($requestState);
		self::assertCount(2, $requestState['reservations'], 'A signed replay must still consume the device read allowance.');
		self::assertFalse($this->mobileAbuseState($sourceKey), 'A signed replay must not penalize unrelated devices sharing its NAT.');
	}

	/**
	 * WordPress asks every handler of the matched route again for the Allow
	 * header. Those calls reuse the request's verification: no second count
	 * against the device's limit, no nonce replay, and the same answer.
	 */
	public function test_the_allow_header_recheck_does_not_count_the_request_again(): void {
		$request    = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_allow_header_000001');
		$requestKey = (new ReflectionMethod(Mobile::class, 'authenticated_device_request_key'))->invoke(null, 'device-1', 'read');

		self::assertTrue((Mobile::permission('schedule:read'))($request));
		// The same route's other handlers, as rest_send_allow_header() calls them.
		self::assertTrue((Mobile::permission('schedule:read'))($request));
		self::assertTrue((Mobile::permission(array('schedule:read', 'session:self')))($request));
		$forbidden = (Mobile::permission('schedule:swap'))($request);
		self::assertInstanceOf(WP_Error::class, $forbidden);
		self::assertSame('clm_mobile_scope_forbidden', $forbidden->get_error_code());
		self::assertCount(1, $this->mobileAbuseState($requestKey)['reservations'], 'One request is counted once.');

		// A refused request keeps its refusal without being counted again.
		$unsigned = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_allow_header_000002', false);
		$first    = (Mobile::permission('schedule:read'))($unsigned);
		self::assertInstanceOf(WP_Error::class, $first);
		self::assertSame($first, (Mobile::permission('schedule:read'))($unsigned));
	}

	/** A bearer token alone must never install its administrator identity. */
	public function test_invalid_signature_cannot_change_the_current_wordpress_user(): void {
		$GLOBALS['clm_test_users'][99] = new WP_User(99, array(), array('clm_manage_meeting_program' => true));
		$this->protocolDb->device['mode'] = 'admin';
		$this->protocolDb->device['participant_id'] = null;
		$this->protocolDb->device['wp_user_id'] = 99;
		$this->protocolDb->device['created_by'] = 99;
		$this->protocolDb->device['scopes'] = 'schedule:read';
		$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_abcdefghijklmnop', false);

		$result = (Mobile::permission('schedule:read'))($request);

		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame(17, get_current_user_id());
	}

	/** Only a password change invalidates an administrator device; destroying the browser session does not. */
	public function test_administrator_device_is_bound_to_its_issuing_wordpress_session(): void {
		$user = new WP_User(
			99,
			array(Capabilities::ROLE_OVERSEER),
			array(Capabilities::MANAGE_MEETING_PROGRAM => true)
		);
		$GLOBALS['clm_test_users'][99] = $user;
		$sessionToken = 'issuing-wordpress-session';
		$session = array(
			'expiration' => time() + HOUR_IN_SECONDS,
			'ip' => '192.0.2.55',
			'ua' => 'Mobile backend test',
			'login' => time(),
			'clm_mobile_binding' => str_repeat('a', 64),
		);
		$GLOBALS['clm_test_sessions'][99][$sessionToken] = $session;
		$fingerprint = (new ReflectionMethod(Mobile::class, 'session_fingerprint'))->invoke(null, $session, $user);
		self::assertIsString($fingerprint);
		$this->protocolDb->groupIds = array(1);
		$this->protocolDb->device['mode'] = 'admin';
		$this->protocolDb->device['participant_id'] = null;
		$this->protocolDb->device['wp_user_id'] = 99;
		$this->protocolDb->device['created_by'] = 99;
		$this->protocolDb->device['scopes'] = 'schedule:read';
		$this->protocolDb->device['issuer_session_hash'] = $fingerprint;

		$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_admin_bound_00000001');
		self::assertTrue((Mobile::permission('schedule:read'))($request));

		wp_set_current_user(17);
		$originalPasswordHash = $user->user_pass;
		$user->user_pass = '$changed$password-hash';
		// Password changes revoke via the wp_set_password hook (not via the
		// browser session, which logout no longer disturbs).
		Mobile::revoke_after_password_change( 'never-log-this-value', 99 );
		$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_admin_bound_00000002');
		$result = (Mobile::permission('schedule:read'))($request);
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_mobile_auth_failed', $result->get_error_code());

		$user->user_pass = $originalPasswordHash;
		$this->protocolDb->device['revoked_at'] = null;
		wp_set_current_user(17);
		WP_Session_Tokens::get_instance(99)->destroy_all();
		$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_admin_bound_00000003');
		self::assertTrue((Mobile::permission('schedule:read'))($request));
		self::assertSame(99, get_current_user_id());
	}

	/** Pairing stores a one-way fingerprint of the exact cookie session. */
	public function test_pairing_session_fingerprint_matches_the_current_wordpress_session(): void {
		$previousToken = $GLOBALS['clm_test_session_token'];
		$token = 'pairing-issuer-session';
		$unbound = array('expiration' => time() + HOUR_IN_SECONDS, 'login' => time());
		$session = Mobile::attach_session_binding($unbound, 17);
		$GLOBALS['clm_test_session_token'] = $token;
		$GLOBALS['clm_test_sessions'][17][$token] = $session;
		try {
			$actual = (new ReflectionMethod(Mobile::class, 'current_session_hash'))->invoke(null, 17);
			$stored = $GLOBALS['clm_test_sessions'][17][$token];
			$expected = (new ReflectionMethod(Mobile::class, 'session_fingerprint'))->invoke(
				null,
				$stored,
				$GLOBALS['clm_test_users'][17]
			);
			self::assertSame($expected, $actual);
			self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $actual);
			self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored['clm_mobile_binding']);
			self::assertArrayNotHasKey('clm_mobile_binding', $unbound);
			self::assertSame($unbound['expiration'], $stored['expiration']);
			self::assertSame($unbound['login'], $stored['login']);

			$secondToken = 'second-pairing-issuer-session';
			$GLOBALS['clm_test_session_token'] = $secondToken;
			$GLOBALS['clm_test_sessions'][17][$secondToken] = Mobile::attach_session_binding($unbound, 17);
			$second = (new ReflectionMethod(Mobile::class, 'current_session_hash'))->invoke(null, 17);
			self::assertNotSame($actual, $second, 'Equivalent metadata in two WordPress sessions must not share a mobile binding.');
		} finally {
			$GLOBALS['clm_test_session_token'] = $previousToken;
		}
	}

	/** Pairing returns one exact, mode-bound version-2 payload for QR and manual setup. */
	public function test_create_pairing_returns_the_exact_versioned_payload_for_both_modes(): void {
		$previous_token = $GLOBALS['clm_test_session_token'];
		$token          = 'pairing-payload-contract-session';
		$session        = Mobile::attach_session_binding(
			array(
				'expiration' => time() + HOUR_IN_SECONDS,
				'login'      => time(),
			),
			17
		);
		$GLOBALS['clm_test_session_token']       = $token;
		$GLOBALS['clm_test_sessions'][17][$token] = $session;
		$GLOBALS['clm_test_users'][17]->add_cap( Capabilities::MANAGE_MEETING_PROGRAM );
		$GLOBALS['clm_test_users'][17]->add_cap( Capabilities::VIEW_GROUP_MEMBERS );
		$this->protocolDb->groupIds = array( 1 );

		try {
			foreach (
				array(
					array( 'admin', 'android', array( 'mode' => 'admin' ) ),
					array( 'admin', 'web', array( 'mode' => 'admin', 'clientType' => 'web' ) ),
					array(
						'participant',
						'android',
						array(
							'mode'          => 'participant',
							'participantId' => 'participant-1',
						),
					),
					array(
						'participant',
						'web',
						array(
							'mode'          => 'participant',
							'participantId' => 'participant-1',
							'clientType'    => 'web',
						),
					),
					) as $case
				) {
					list( $mode, $client_type, $input ) = $case;
					$grant    = Mobile::create_pairing( $input );
				$expected = array(
					'version'     => 2,
					'server'      => 'https://example.test/wp-json/clm-mobile/v1',
					'pairingCode' => $grant['pairingCode'],
					'mode'        => $mode,
					'clientType'  => $client_type,
				);

				self::assertSame( $mode, $grant['mode'] );
				self::assertSame( $client_type, $grant['clientType'] );
				self::assertSame(
					$expected,
					json_decode( $grant['pairingPayload'], true, 16, JSON_THROW_ON_ERROR )
				);
				self::assertSame(
					wp_json_encode(
						$expected,
						JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
					),
					$grant['pairingPayload']
				);
			}
		} finally {
			$GLOBALS['clm_test_session_token'] = $previous_token;
		}
	}

	/** An unusable query-style or insecure REST root is rejected before grant insertion. */
	public function test_pairing_configuration_is_preflighted_before_creating_a_grant(): void {
		$this->authorizePairingAdministrator();
		$had_rest_url      = array_key_exists( 'clm_test_rest_url', $GLOBALS );
		$previous_rest_url = $GLOBALS['clm_test_rest_url'] ?? null;
		try {
			foreach (
				array(
					'https://example.test/?rest_route=',
					'http://example.test/wp-json',
					'https://example.test/wp-json?unexpected=',
				) as $unsafe_rest_url
			) {
				$GLOBALS['clm_test_rest_url'] = $unsafe_rest_url;
				$this->protocolDb->grant      = null;
				try {
					Mobile::create_pairing(
						array(
							'mode'          => 'participant',
							'participantId' => 'participant-1',
							'clientType'    => 'android',
						)
					);
					self::fail( 'An unusable mobile REST root created a pairing grant.' );
				} catch ( Domain_Error $error ) {
					self::assertSame( 'mobile_connection_configuration_required', $error->error_code() );
					self::assertSame( 409, $error->status() );
					self::assertStringContainsString( 'non-plain WordPress permalink', $error->getMessage() );
				}
				self::assertNull( $this->protocolDb->grant );
			}
		} finally {
			if ( $had_rest_url ) {
				$GLOBALS['clm_test_rest_url'] = $previous_rest_url;
			} else {
				unset( $GLOBALS['clm_test_rest_url'] );
			}
		}
	}

	/** A web grant is rejected before persistence when REST and app origins differ. */
	public function test_web_pairing_requires_the_participant_app_same_origin_before_grant_insertion(): void {
		$this->authorizePairingAdministrator();
		$had_rest_url      = array_key_exists( 'clm_test_rest_url', $GLOBALS );
		$previous_rest_url = $GLOBALS['clm_test_rest_url'] ?? null;
		try {
			$GLOBALS['clm_test_rest_url'] = 'https://api.example.test/wp-json';
			$this->protocolDb->grant      = null;
			$this->protocolDb->auditInserts = array();

			try {
				Mobile::create_pairing(
					array(
						'mode'          => 'participant',
						'participantId' => 'participant-1',
						'clientType'    => 'web',
					)
				);
				self::fail( 'A split-origin participant web grant was created.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'participant_web_configuration_required', $error->error_code() );
				self::assertSame( 409, $error->status() );
				self::assertStringContainsString( 'one canonical HTTPS origin', $error->getMessage() );
				self::assertStringContainsString( 'non-plain permalink', $error->getMessage() );
			}

			self::assertNull( $this->protocolDb->grant );
			self::assertSame( array(), $this->protocolDb->auditInserts );

			$android = Mobile::create_pairing(
				array(
					'mode'          => 'participant',
					'participantId' => 'participant-1',
					'clientType'    => 'android',
				)
			);
			self::assertSame( 'android', $android['clientType'] );
			self::assertIsArray( $this->protocolDb->grant );
			self::assertSame( 'android', $this->protocolDb->grant['client_type'] );
			self::assertCount( 1, $this->protocolDb->auditInserts );
		} finally {
			if ( $had_rest_url ) {
				$GLOBALS['clm_test_rest_url'] = $previous_rest_url;
			} else {
				unset( $GLOBALS['clm_test_rest_url'] );
			}
		}
	}

	/** A web grant requires the exact query-free REST namespace used by its client. */
	public function test_web_pairing_rest_root_is_validated_before_grant_insertion(): void {
		$this->authorizePairingAdministrator();
		$had_exact_root      = array_key_exists( 'clm_test_rest_url_exact', $GLOBALS );
		$previous_exact_root = $GLOBALS['clm_test_rest_url_exact'] ?? null;
		try {
			foreach (
				array(
					'https://example.test/wp-json/clm-mobile/v1/?rest_route=wrong',
					'https://example.test/wp-json/clm-mobile/v2/',
					'https://example.test/wp-json/clm-mobile/v1',
					'https://example.test/wp-json//clm-mobile/v1/',
					'https://example.test/wp-json/%2e%2e/clm-mobile/v1/',
				) as $invalid_root
			) {
				$GLOBALS['clm_test_rest_url_exact'] = $invalid_root;
				$this->protocolDb->grant            = null;
				$this->protocolDb->auditInserts     = array();

				try {
					Mobile::create_pairing(
						array(
							'mode'          => 'participant',
							'participantId' => 'participant-1',
							'clientType'    => 'web',
						)
					);
					self::fail( 'An unusable participant web REST root created a pairing grant.' );
				} catch ( Domain_Error $error ) {
					self::assertSame( 'participant_web_configuration_required', $error->error_code() );
					self::assertSame( 409, $error->status() );
				}

				self::assertNull( $this->protocolDb->grant );
				self::assertSame( array(), $this->protocolDb->auditInserts );
			}

			foreach (
				array(
					'https://example.test/subdirectory/wp-json/clm-mobile/v1/',
					'https://example.test/subdirectory/index.php/wp-json/clm-mobile/v1/',
				) as $valid_root
			) {
				$GLOBALS['clm_test_rest_url_exact'] = $valid_root;
				$this->protocolDb->grant            = null;
				$this->protocolDb->auditInserts     = array();

				$pairing = Mobile::create_pairing(
					array(
						'mode'          => 'participant',
						'participantId' => 'participant-1',
						'clientType'    => 'web',
					)
				);
				$payload = json_decode(
					$pairing['pairingPayload'],
					true,
					16,
					JSON_THROW_ON_ERROR
				);

				self::assertSame( rtrim( $valid_root, '/' ), $payload['server'] );
				self::assertSame( 'web', $this->protocolDb->grant['client_type'] ?? null );
				self::assertCount( 1, $this->protocolDb->auditInserts );
			}
		} finally {
			if ( $had_exact_root ) {
				$GLOBALS['clm_test_rest_url_exact'] = $previous_exact_root;
			} else {
				unset( $GLOBALS['clm_test_rest_url_exact'] );
			}
		}
	}

	/** A session created before binding support is never mutated or resurrected. */
	public function test_pairing_rejects_an_unbound_existing_wordpress_session_without_updating_it(): void {
		$previousToken = $GLOBALS['clm_test_session_token'];
		$token = 'pre-binding-wordpress-session';
		$session = array('expiration' => time() + HOUR_IN_SECONDS, 'login' => time());
		$GLOBALS['clm_test_session_token'] = $token;
		$GLOBALS['clm_test_sessions'][17][$token] = $session;
		try {
			(new ReflectionMethod(Mobile::class, 'current_session_hash'))->invoke(null, 17);
			self::fail('A WordPress session created before binding support was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('cookie_session_required', $error->error_code());
			self::assertStringContainsString('Sign out', $error->getMessage());
		} finally {
			$GLOBALS['clm_test_session_token'] = $previousToken;
		}

		self::assertSame($session, $GLOBALS['clm_test_sessions'][17][$token]);
	}

	/** Expired or malformed session-manager records never preserve mobile access. */
	public function test_issuer_session_binding_requires_a_current_expiration(): void {
		$user = $GLOBALS['clm_test_users'][17];
		$binding = str_repeat('c', 64);
		$base = array('clm_mobile_binding' => $binding);
		$fingerprint = (new ReflectionMethod(Mobile::class, 'session_fingerprint'))->invoke(
			null,
			$base + array('expiration' => time() + HOUR_IN_SECONDS),
			$user
		);
		self::assertIsString($fingerprint);
		$isActive = new ReflectionMethod(Mobile::class, 'issuer_session_is_active');

		foreach (
			array(
				$base,
				$base + array('expiration' => 'invalid'),
				$base + array('expiration' => time() - 1),
			) as $session
		) {
			$GLOBALS['clm_test_sessions'][17] = array('candidate' => $session);
			self::assertFalse($isActive->invoke(null, 17, $fingerprint));
		}

		$GLOBALS['clm_test_sessions'][17] = array(
			'candidate' => $base + array('expiration' => (string) (time() + HOUR_IN_SECONDS)),
		);
		self::assertTrue($isActive->invoke(null, 17, $fingerprint));
	}

	/** Expired, revoked, and under-scoped devices fail closed. */
	public function test_expiry_revocation_and_scope_are_enforced_behaviorally(): void {
		$permission = Mobile::permission('schedule:read');
		$this->protocolDb->device['access_expires_at'] = gmdate('Y-m-d H:i:s', time() - 1);
		self::assertInstanceOf(WP_Error::class, $permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_expired_12345678')));

		$this->protocolDb->device['access_expires_at'] = gmdate('Y-m-d H:i:s', time() + 600);
		$this->protocolDb->device['revoked_at'] = gmdate('Y-m-d H:i:s');
		self::assertInstanceOf(WP_Error::class, $permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_revoked_12345678')));

		$this->protocolDb->device['revoked_at'] = null;
		$scopeError = ( Mobile::permission( 'schedule:swap' ) )(
			$this->signedRequest( 'PUT', '/clm-mobile/v1/assignment-slots', $this->accessToken, 'nonce_scope_1234567890' )
		);
		self::assertInstanceOf(WP_Error::class, $scopeError);
		self::assertSame('clm_mobile_scope_forbidden', $scopeError->get_error_code());
	}

	/** The overview accepts only a signed self-scoped active participant device. */
	public function test_self_assignment_scope_is_device_bound_and_requires_a_participant_binding(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$request = $this->signedRequest(
			'GET',
			'/clm-mobile/v1/assignments',
			$this->accessToken,
			'nonce_self_assignments_01'
		);
		self::assertTrue( ( Mobile::permission( 'assignments:self' ) )( $request ) );

		$authenticated = $device_property->getValue();
		self::assertIsArray( $authenticated );
		$authenticated['participant_id'] = null;
		$authenticated['mode']           = 'admin';
		$device_property->setValue( null, $authenticated );
		try {
			Mobile::self_assignments();
			self::fail( 'An unbound administrator device received a participant overview.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'participant_required', $error->error_code() );
			self::assertSame( 403, $error->status() );
		} finally {
			$device_property->setValue( null, $previous_device );
		}
	}

	/** Rotation records old refresh hashes and signed reuse revokes the device. */
	/** The answer to a renewal was lost: the phone renews again with the token it still holds. */
	public function test_a_lost_renewal_answer_can_be_recovered_while_the_new_login_is_unused(): void {
		$refresh = Mobile::permission('schedule:read', true);
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_12345678')));
		$lost = Mobile::refresh();
		$oldHash = Crypto::token_hash($this->refreshToken, 'mobile.refresh');
		self::assertArrayHasKey($oldHash, $this->protocolDb->retired);
		self::assertSame($oldHash, $this->protocolDb->device['previous_refresh_token_hash']);
		self::assertNotEmpty($this->protocolDb->device['refresh_recovery_until']);

		// The phone never received $lost, so it presents its previous token again.
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_recover_1')));
		$recovered = Mobile::refresh();

		self::assertEmpty($this->protocolDb->device['revoked_at']);
		self::assertNotSame($lost['refreshToken'], $recovered['refreshToken']);
		self::assertSame(Crypto::token_hash($recovered['refreshToken'], 'mobile.refresh'), $this->protocolDb->device['refresh_token_hash']);
		self::assertArrayHasKey(Crypto::token_hash($lost['refreshToken'], 'mobile.refresh'), $this->protocolDb->retired, 'The unused login is retired in its place.');
		self::assertSame($oldHash, $this->protocolDb->device['previous_refresh_token_hash'], 'The same token stays recoverable until the new login is used.');
		self::assertContains('mobile.refresh.recovered', array_column($this->protocolDb->auditInserts, 'action_name'));

		// The lost login can never be used now: it was retired, and presenting it is reuse.
		$lostReuse = $refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $lost['refreshToken'], 'nonce_refresh_lost_reuse1'));
		self::assertInstanceOf(WP_Error::class, $lostReuse);
		self::assertNotEmpty($this->protocolDb->device['revoked_at']);
	}

	/** Once the new login has been used, the previous token is theft and revokes the device. */
	public function test_refresh_rotation_detects_reuse_and_revokes_the_device(): void {
		$refresh = Mobile::permission('schedule:read', true);
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_12345678')));
		$rotated = Mobile::refresh();
		self::assertNotSame($this->refreshToken, $rotated['refreshToken']);

		// The phone uses its new login once.
		$access = Mobile::permission('schedule:read');
		self::assertTrue($access($this->signedRequest('GET', '/clm-mobile/v1/me', $rotated['accessToken'], 'nonce_access_after_rot1')));
		self::assertNull($this->protocolDb->device['previous_refresh_token_hash']);
		self::assertNull($this->protocolDb->device['refresh_recovery_until']);

		$reuse = $refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_reuse_12'));

		self::assertInstanceOf(WP_Error::class, $reuse);
		self::assertNotEmpty($this->protocolDb->device['revoked_at']);
	}

	/** Only the token the last renewal retired is recoverable, and only within its window. */
	public function test_older_tokens_and_closed_windows_still_revoke(): void {
		$refresh = Mobile::permission('schedule:read', true);
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_first_0001')));
		$second = Mobile::refresh();
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $second['refreshToken'], 'nonce_refresh_second_001')));
		Mobile::refresh();

		// Two renewals ago: retired, but no longer the recoverable one.
		$older = $refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_older_0001'));
		self::assertInstanceOf(WP_Error::class, $older);
		self::assertNotEmpty($this->protocolDb->device['revoked_at']);
	}

	public function test_the_recovery_window_closes(): void {
		$refresh = Mobile::permission('schedule:read', true);
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_window_001')));
		Mobile::refresh();
		$this->protocolDb->device['refresh_recovery_until'] = gmdate('Y-m-d H:i:s', time() - 60);

		$late = $refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_window_002'));

		self::assertInstanceOf(WP_Error::class, $late);
		self::assertNotEmpty($this->protocolDb->device['revoked_at']);
	}

	/** A new login lasts until it is disconnected; only its 15-minute access login is short. */
	public function test_pairing_issues_a_login_that_never_expires(): void {
		$this->authorizePairingAdministrator();
		$pairing = Mobile::create_pairing(
			array(
				'mode'          => 'participant',
				'participantId' => 'participant-1',
			)
		);

		$credentials = Mobile::pair($this->pairingInput((string) $pairing['pairingCode'], 'android'));

		self::assertSame('9999-12-31 23:59:59', Mobile::LOGIN_NEVER_EXPIRES);
		self::assertSame(Mobile::LOGIN_NEVER_EXPIRES, $credentials['refreshExpiresAt']);
		self::assertSame(Mobile::LOGIN_NEVER_EXPIRES, $this->protocolDb->lastDeviceInsert['refresh_expires_at']);
		self::assertLessThanOrEqual(time() + 15 * MINUTE_IN_SECONDS, strtotime($credentials['accessExpiresAt'] . ' UTC'));
	}

	/** A renewal keeps the login endless, keeps a lost answer recoverable, and remembers the retired token for 30 days. */
	public function test_renewals_keep_the_login_endless(): void {
		// A login from before schema 1.0.60 that the upgrade missed becomes endless at its next renewal too.
		self::assertNotSame(Mobile::LOGIN_NEVER_EXPIRES, $this->protocolDb->device['refresh_expires_at']);
		$refresh = Mobile::permission('schedule:read', true);
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_endless_001')));
		$before = time();
		$rotated = Mobile::refresh();

		self::assertSame(Mobile::LOGIN_NEVER_EXPIRES, $rotated['refreshExpiresAt']);
		self::assertSame(Mobile::LOGIN_NEVER_EXPIRES, $this->protocolDb->device['refresh_expires_at']);
		self::assertSame(Mobile::LOGIN_NEVER_EXPIRES, $this->protocolDb->device['refresh_recovery_until'], 'A lost answer stays recoverable until the new login is used.');
		self::assertLessThanOrEqual(time() + 15 * MINUTE_IN_SECONDS, strtotime($rotated['accessExpiresAt'] . ' UTC'));
		$kept = strtotime($this->protocolDb->retired[Crypto::token_hash($this->refreshToken, 'mobile.refresh')] . ' UTC');
		self::assertGreaterThanOrEqual($before + 30 * DAY_IN_SECONDS, $kept);
		self::assertLessThanOrEqual(time() + 30 * DAY_IN_SECONDS, $kept, 'Retired tokens are cleaned up 30 days after retirement, not kept forever.');

		// Using the new login closes the window, as before.
		$access = Mobile::permission('schedule:read');
		self::assertTrue($access($this->signedRequest('GET', '/clm-mobile/v1/me', $rotated['accessToken'], 'nonce_access_endless_0001')));
		self::assertNull($this->protocolDb->device['refresh_recovery_until']);
		self::assertSame(Mobile::LOGIN_NEVER_EXPIRES, $this->protocolDb->device['refresh_expires_at']);
	}

	/** Months after a lost answer, the phone still renews although its retired token's history row was cleaned up. */
	public function test_a_lost_answer_stays_recoverable_after_the_retired_history_is_cleaned_up(): void {
		$this->protocolDb->device['refresh_expires_at'] = Mobile::LOGIN_NEVER_EXPIRES;
		$refresh = Mobile::permission('schedule:read', true);
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_cleaned_001')));
		$lost = Mobile::refresh();
		unset($this->protocolDb->retired[Crypto::token_hash($this->refreshToken, 'mobile.refresh')]);

		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_cleaned_002')));
		$recovered = Mobile::refresh();

		self::assertEmpty($this->protocolDb->device['revoked_at']);
		self::assertNotSame($lost['refreshToken'], $recovered['refreshToken']);
		self::assertSame(Mobile::LOGIN_NEVER_EXPIRES, $recovered['refreshExpiresAt']);
		self::assertSame(Crypto::token_hash($recovered['refreshToken'], 'mobile.refresh'), $this->protocolDb->device['refresh_token_hash']);
		self::assertContains('mobile.refresh.recovered', array_column($this->protocolDb->auditInserts, 'action_name'));
	}

	/** A token retired longer ago than the 30-day memory is refused like an unknown one, without revoking. */
	public function test_a_token_retired_beyond_the_retention_is_refused_without_revoking(): void {
		$refresh = Mobile::permission('schedule:read', true);
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_retained_01')));
		$second = Mobile::refresh();
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $second['refreshToken'], 'nonce_refresh_retained_02')));
		Mobile::refresh();
		unset($this->protocolDb->retired[Crypto::token_hash($this->refreshToken, 'mobile.refresh')]);

		$stale = $refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_retained_03'));

		self::assertInstanceOf(WP_Error::class, $stale);
		self::assertSame('clm_mobile_auth_failed', $stale->get_error_code());
		self::assertEmpty($this->protocolDb->device['revoked_at']);
	}

	/** The WordPress device list gets no expiry for a login that never expires, and the date for an older one. */
	public function test_device_list_sends_no_expiry_for_a_login_that_never_expires(): void {
		$shape = new ReflectionMethod(Mobile::class, 'shape_device');
		$row = array(
			'id'                           => 'device-endless',
			'participant_id'               => 'participant-1',
			'wp_user_id'                   => null,
			'issuer_session_hash'          => str_repeat('a', 64),
			'mode'                         => 'participant',
			'scopes'                       => 'schedule:read assignments:self',
			'device_name'                  => 'Pat phone',
			'platform'                     => 'android',
			'app_version'                  => '0.31.1',
			'created_by'                   => 17,
			'created_at'                   => '2026-01-01 00:00:00',
			'last_seen_at'                 => '2026-01-02 00:00:00',
			'access_expires_at'            => '2026-01-02 00:15:00',
			'refresh_expires_at'           => Mobile::LOGIN_NEVER_EXPIRES,
			'revoked_at'                   => null,
			'first_name'                   => 'Pat',
			'last_name'                    => 'Example',
			'participant_active'           => 1,
			'participant_leave_date'       => null,
			'participant_group_active'     => 1,
			'participant_group_deleted_at' => null,
		);

		$context = array();
		$endless = $shape->invokeArgs(null, array($row, &$context));
		self::assertNull($endless['refreshExpiresAt']);
		self::assertSame('connected', $endless['connectionStatus']);

		$context = array();
		$older = $shape->invokeArgs(null, array(array_replace($row, array('refresh_expires_at' => '2026-02-01 00:00:00')), &$context));
		self::assertSame('2026-02-01 00:00:00', $older['refreshExpiresAt']);
		self::assertSame('expired', $older['connectionStatus']);

		self::assertTrue(Mobile::login_never_expires(Mobile::LOGIN_NEVER_EXPIRES));
		self::assertFalse(Mobile::login_never_expires('2026-02-01 00:00:00'));
		self::assertFalse(Mobile::login_never_expires(null));
	}

	/** Disconnecting a login that never expires stops the phone at its next request, renewals and recovery included. */
	public function test_disconnecting_a_login_that_never_expires_stops_it_at_the_next_request(): void {
		$previous = $this->token('previous-refresh');
		$this->protocolDb->device['refresh_expires_at'] = Mobile::LOGIN_NEVER_EXPIRES;
		$this->protocolDb->device['previous_refresh_token_hash'] = Crypto::token_hash($previous, 'mobile.refresh');
		$this->protocolDb->device['refresh_recovery_until'] = Mobile::LOGIN_NEVER_EXPIRES;
		$this->protocolDb->device['revoked_at'] = gmdate('Y-m-d H:i:s');

		$access = (Mobile::permission('schedule:read'))($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_revoked_endless_01'));
		$renewal = (Mobile::permission('schedule:read', true))($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_revoked_endless_02'));
		$recovery = (Mobile::permission('schedule:read', true))($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $previous, 'nonce_revoked_endless_03'));

		foreach (array($access, $renewal, $recovery) as $refused) {
			self::assertInstanceOf(WP_Error::class, $refused);
			self::assertSame('clm_mobile_auth_failed', $refused->get_error_code());
		}
	}

	/** Pairing and renewal answers match the login fixture the Android app and the web app are tested against. */
	public function test_login_responses_match_the_shared_contract_fixture(): void {
		$fixture = json_decode(
			(string) file_get_contents(dirname(__DIR__, 3) . '/contracts/fixtures/mobile-login-v1.json'), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			32,
			JSON_THROW_ON_ERROR
		);
		self::assertSame(Mobile::LOGIN_NEVER_EXPIRES, $fixture['neverExpires']);
		foreach (array('android', 'web', 'admin') as $kind) {
			self::assertSame(array_keys($fixture['android']), array_keys($fixture[$kind]), $kind);
			self::assertSame($fixture['neverExpires'], $fixture[$kind]['refreshExpiresAt'], $kind);
		}

		$this->authorizePairingAdministrator();
		$pairing = Mobile::create_pairing(
			array(
				'mode'          => 'participant',
				'participantId' => 'participant-1',
			)
		);
		$paired = Mobile::pair($this->pairingInput((string) $pairing['pairingCode'], 'android'));
		self::assertSame(array_keys($fixture['android']), array_keys($paired));
		self::assertSame($fixture['android']['mode'], $paired['mode']);
		self::assertSame($fixture['android']['scopes'], $paired['scopes']);
		self::assertSame($fixture['neverExpires'], $paired['refreshExpiresAt']);

		$refresh = Mobile::permission('schedule:read', true);
		self::assertTrue($refresh($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_refresh_fixture_001')));
		$renewed = Mobile::refresh();
		self::assertSame(array_keys($fixture['android']), array_keys($renewed));
		self::assertSame($fixture['neverExpires'], $renewed['refreshExpiresAt']);
	}

	/** Refresh widens stored admin scopes when current authority grants more, without a re-pair. */
	public function test_refresh_upgrades_admin_scopes_additively(): void {
		$GLOBALS['clm_test_users'][99] = new WP_User(
			99,
			array(),
			array( Capabilities::MANAGE_MEETING_PROGRAM => true )
		);
		$this->protocolDb->groupIds = array( 1 );
		$this->protocolDb->device['mode'] = 'admin';
		$this->protocolDb->device['participant_id'] = null;
		$this->protocolDb->device['wp_user_id'] = 99;
		$this->protocolDb->device['created_by'] = 99;
		$this->protocolDb->device['scopes'] = 'schedule:read';

		$permission = Mobile::permission( 'schedule:read', true );
		self::assertTrue(
			$permission(
				$this->signedRequest(
					'POST',
					'/clm-mobile/v1/token/refresh',
					$this->refreshToken,
					'nonce_refresh_scope_up_01'
				)
			)
		);
		$rotated = Mobile::refresh();

		self::assertSame(
			array( 'schedule:read', 'schedule:candidates', 'schedule:swap' ),
			$rotated['scopes']
		);
		self::assertSame(
			'schedule:read schedule:candidates schedule:swap',
			$this->protocolDb->device['scopes']
		);
		$actions = array_column( $this->protocolDb->auditInserts, 'action_name' );
		self::assertContains( 'mobile.device.scopes_upgraded', $actions );
	}

	/** Refresh adopts a newly added participant link without a re-pair ceremony. */
	public function test_refresh_adopts_new_participant_link_with_widened_scopes(): void {
		$GLOBALS['clm_test_users'][99] = new WP_User(
			99,
			array(),
			array( Capabilities::MANAGE_MEETING_PROGRAM => true )
		);
		$this->protocolDb->groupIds = array( 1 );
		$this->protocolDb->userLink = array(
			'id'                 => 'link-99',
			'wp_user_id'         => 99,
			'participant_id'     => 'participant-99',
			'updated_at'         => '2030-01-01 00:00:00',
			'group_id'           => 1,
			'first_name'         => 'Linked',
			'last_name'          => 'Administrator',
			'participant_active' => 1,
			'group_active'       => 1,
			'group_deleted_at'   => null,
		);
		$this->protocolDb->device['mode'] = 'admin';
		$this->protocolDb->device['participant_id'] = null;
		$this->protocolDb->device['wp_user_id'] = 99;
		$this->protocolDb->device['created_by'] = 99;
		$this->protocolDb->device['scopes'] = 'schedule:read';

		// The pre-link device keeps its non-self scopes so refresh can adopt.
		$permission = Mobile::permission( 'schedule:read', true );
		self::assertTrue(
			$permission(
				$this->signedRequest(
					'POST',
					'/clm-mobile/v1/token/refresh',
					$this->refreshToken,
					'nonce_refresh_link_up_01'
				)
			)
		);
		$rotated = Mobile::refresh();

		self::assertSame(
			array( 'schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap' ),
			$rotated['scopes']
		);
		self::assertSame( 'participant-99', $this->protocolDb->device['participant_id'] );

		// A changed link still fails closed instead of adopting.
		$this->protocolDb->userLink['participant_id'] = 'participant-relinked';
		$stale = ( Mobile::permission( 'schedule:read' ) )(
			$this->signedRequest( 'GET', '/clm-mobile/v1/schedule', $rotated['accessToken'], 'nonce_refresh_link_up_02' )
		);
		self::assertInstanceOf( WP_Error::class, $stale );
	}

	/** A rolled-back server failure is explicitly retryable without token loss. */
	public function test_refresh_failure_is_retryable_only_after_the_current_token_is_reverified(): void {
		$permission = Mobile::permission('schedule:read', true);
		self::assertTrue(
			$permission(
				$this->signedRequest(
					'POST',
					'/clm-mobile/v1/token/refresh',
					$this->refreshToken,
					'nonce_refresh_rollback_01'
				)
			)
		);
		$original = $this->protocolDb->device;
		$this->protocolDb->failInsertTable = 'clm_mobile_refresh_tokens';

		$result = Controller::run(static fn (): array => Mobile::refresh());

		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_mobile_refresh_not_rotated', $result->get_error_code());
		self::assertSame(503, $result->get_error_data()['status']);
		self::assertSame($original, $this->protocolDb->device);
		self::assertSame(array(), $this->protocolDb->retired);
	}

	/**
	 * A login check that the database did not answer is a 503, never the 401
	 * that makes the apps erase their login, and the login works again after it.
	 */
	public function test_login_check_without_a_database_answer_never_reads_as_an_ended_login(): void {
		$cases = array(
			'device row'         => static fn(string $sql): bool => str_contains($sql, 'SELECT * FROM %i WHERE id = %s'),
			'request number'     => static fn(string $sql): bool => 'INSERT ' . Tables::name('mobile_request_nonces') . ' ' === $sql,
			'publisher'          => static fn(string $sql): bool => str_contains($sql, 'SELECT p.id FROM %i p INNER JOIN %i g'),
			'last seen'          => static fn(string $sql): bool => 'UPDATE ' . Tables::name('mobile_devices') . ' ' === $sql,
		);
		$number = 0;
		foreach (array(false, true) as $refresh) {
			$permission = Mobile::permission('schedule:read', $refresh);
			$route      = $refresh ? '/clm-mobile/v1/token/refresh' : '/clm-mobile/v1/schedule';
			$send       = function () use ($permission, $route, $refresh, &$number): bool|WP_Error {
				++$number;
				return $permission(
					$this->signedRequest(
						$refresh ? 'POST' : 'GET',
						$route,
						$refresh ? $this->refreshToken : $this->accessToken,
						'nonce_db_trouble_' . str_pad((string) $number, 10, '0', STR_PAD_LEFT)
					)
				);
			};
			foreach ($cases as $label => $failWhen) {
				$label .= $refresh ? ' (renewal)' : '';
				$this->protocolDb->failWhen = $failWhen;
				$this->assertLoginCheckUnavailable($send(), $label);

				$this->protocolDb->failWhen = null;
				self::assertNull($this->protocolDb->device['revoked_at'], $label);
				self::assertTrue($send(), $label);
			}
		}
	}

	/** An unreadable history of old tokens neither ends a login nor takes back the phone. */
	public function test_unreadable_token_history_never_reads_as_an_ended_login(): void {
		$old                        = $this->token('an-older-refresh');
		$permission                 = Mobile::permission('schedule:read', true);
		$this->protocolDb->failWhen = static fn(string $sql): bool => str_contains($sql, 'SELECT expires_at FROM %i WHERE token_hash = %s');

		$this->assertLoginCheckUnavailable($permission($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $old, 'nonce_db_history_0000001')), 'token history');
		self::assertNull($this->protocolDb->device['revoked_at']);

		// Once it can be read, a token nobody knows is refused as before.
		$this->protocolDb->failWhen = null;
		$refused                    = $permission($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $old, 'nonce_db_history_0000002'));
		self::assertInstanceOf(WP_Error::class, $refused);
		self::assertSame('clm_mobile_auth_failed', $refused->get_error_code());
	}

	/**
	 * Whichever single database call of a request or a renewal fails, or from
	 * whichever one on the database stays away, a good login is not ended.
	 */
	public function test_no_single_failed_database_call_ends_a_good_login(): void {
		$GLOBALS['clm_test_users'][99] = new WP_User(99, array(), array(Capabilities::MANAGE_MEETING_PROGRAM => true));
		$participant                   = $this->protocolDb->device;
		$admin                         = array_merge(
			$participant,
			array('mode' => 'admin', 'participant_id' => 'participant-99', 'wp_user_id' => 99, 'created_by' => 99, 'scopes' => 'schedule:read assignments:self')
		);
		$unlinked                      = array_merge($admin, array('participant_id' => null, 'scopes' => 'schedule:read'));
		$number                        = 0;
		$outcomes                      = array();
		foreach (array('publisher' => $participant, 'administrator' => $admin, 'administrator without a link' => $unlinked) as $who => $device) {
			foreach (array(false, true) as $refresh) {
				foreach (array(false, true) as $staysAway) {
					$failCall = 0;
					do {
						++$failCall;
						$GLOBALS['clm_test_current_user_id'] = 0;
						Access::forget_cached_account(99);
						$this->protocolDb                 = new MobileProtocolWpdb();
						$this->protocolDb->device         = $device;
						$this->protocolDb->groupIds       = array(1);
						$this->protocolDb->userLink       = 'administrator' === $who ? $this->activeUserLink(99, 'participant-99', 1) : null;
						$this->protocolDb->failCall       = $failCall;
						$this->protocolDb->failCallsAfter = $staysAway;
						$GLOBALS['wpdb']                  = $this->protocolDb;
						$where                            = sprintf('%s, %s, call %d%s', $who, $refresh ? 'renewal' : 'request', $failCall, $staysAway ? ' and later' : '');

						$result = Mobile::permission('schedule:read', $refresh)(
							$this->signedRequest(
								$refresh ? 'POST' : 'GET',
								$refresh ? '/clm-mobile/v1/token/refresh' : '/clm-mobile/v1/schedule',
								$refresh ? $this->refreshToken : $this->accessToken,
								'nonce_db_sweep_' . str_pad((string) ++$number, 12, '0', STR_PAD_LEFT)
							)
						);
						if (true === $result && $refresh) {
							$result = Controller::run(static fn(): array => Mobile::refresh());
						}
						$code              = $result instanceof WP_Error ? $result->get_error_code() : 'ok';
						$outcomes[ $code ] = ($outcomes[ $code ] ?? 0) + 1;
						self::assertNotSame('clm_mobile_auth_failed', $code, $where);
						self::assertNotSame('clm_mobile_scope_forbidden', $code, $where);
						self::assertNull($this->protocolDb->device['revoked_at'], $where);
					} while ($this->protocolDb->callCount >= $failCall);
					self::assertSame('ok', $code, 'With no failed call left, the login works: ' . $where);
					self::assertGreaterThan(8, $failCall, $where);
				}
			}
		}
		self::assertGreaterThan(0, $outcomes['clm_mobile_auth_unavailable'] ?? 0);
		self::assertGreaterThan(0, $outcomes['clm_mobile_refresh_not_rotated'] ?? 0);
	}

	/** An administrator who lost the right is refused as before, and a leftover cached copy of the account is not believed. */
	public function test_administrator_refusal_is_confirmed_without_anything_remembered(): void {
		$right                         = array(Capabilities::MANAGE_MEETING_PROGRAM => true);
		$GLOBALS['clm_test_users'][99] = new WP_User(99, array(), array());
		$this->protocolDb->groupIds    = array(1);
		$this->protocolDb->device      = array_merge(
			$this->protocolDb->device,
			array('mode' => 'admin', 'participant_id' => null, 'wp_user_id' => 99, 'created_by' => 99, 'scopes' => 'schedule:read')
		);
		$permission                    = Mobile::permission('schedule:read');

		$refused = $permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_admin_confirm_0001'));
		self::assertInstanceOf(WP_Error::class, $refused);
		self::assertSame('clm_mobile_auth_failed', $refused->get_error_code());
		self::assertSame(401, $refused->get_error_data()['status']);

		// The cached account has no rights because a read failed earlier; the stored one has.
		$GLOBALS['clm_test_cache_deletes']         = array();
		$GLOBALS['clm_test_clean_user_cache_hook'] = static function (int $user_id) use ($right): void {
			$GLOBALS['clm_test_users'][ $user_id ] = new WP_User($user_id, array(), $right);
		};
		try {
			self::assertTrue($permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_admin_confirm_0002')));
			self::assertContains('user_meta:99', $GLOBALS['clm_test_cache_deletes']);
		} finally {
			unset($GLOBALS['clm_test_clean_user_cache_hook'], $GLOBALS['clm_test_cache_deletes']);
		}
	}

	/** A failed read of an account's groups gives no access, but is not remembered or copied to the account. */
	public function test_failed_group_read_is_not_remembered(): void {
		Access::forget_cached_account(99);
		$GLOBALS['clm_test_users'][99] = new WP_User(99);
		$this->protocolDb->groupIds    = array(1, 2);
		$this->protocolDb->failWhen    = static fn(string $sql): bool => str_contains($sql, 'SELECT og.group_id');
		self::assertSame(array(), Access::user_groups(99));

		$this->protocolDb->failWhen = null;
		self::assertSame(array(1, 2), Access::user_groups(99));
	}

	/**
	 * A phone that waited too long for its renewal sends it again while the
	 * first one is being stored. The login is not ended, and the next try works.
	 */
	public function test_two_renewals_at_once_keep_the_login(): void {
		$permission = Mobile::permission('schedule:read', true);
		$send       = fn(string $token, string $nonce): bool|WP_Error => $permission($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $token, $nonce));
		$renew      = static fn(): array|WP_Error|WP_REST_Response => Controller::run(static fn(): array => Mobile::refresh());
		$original   = $this->protocolDb->device;
		foreach (array('first renewal' => false, 'renewal after a lost answer' => true) as $label => $recovering) {
			$this->protocolDb         = new MobileProtocolWpdb();
			$this->protocolDb->device = $original;
			$GLOBALS['wpdb']          = $this->protocolDb;
			if ($recovering) {
				self::assertTrue($send($this->refreshToken, 'nonce_race_lost_answer_01'), $label);
				Mobile::refresh();
			}
			// The other renewal is stored between this one's first look at the login and its request number.
			$other                      = $this->storedByAnotherRenewal($this->refreshToken);
			$this->protocolDb->failWhen = function (string $sql) use (&$other): bool {
				if (is_callable($other) && str_starts_with($sql, 'INSERT ' . Tables::name('mobile_request_nonces'))) {
					$other();
					$other = null;
				}
				return false;
			};

			self::assertTrue($send($this->refreshToken, 'nonce_race_second_try_01'), $label);
			self::assertNotNull($this->protocolDb->device['refresh_recovery_until'], $label);
			$this->assertLoginCheckUnavailable($renew(), $label);
			self::assertNull($this->protocolDb->device['revoked_at'], $label);

			self::assertTrue($send($this->refreshToken, 'nonce_race_third_try_001'), $label);
			self::assertIsArray(Mobile::refresh(), $label);
			self::assertNull($this->protocolDb->device['revoked_at'], $label);
		}
	}

	/** A request that was under way during a renewal does not close the way back for a phone that loses the renewal's answer. */
	public function test_request_under_way_during_a_renewal_keeps_the_recovery_open(): void {
		$other                      = $this->storedByAnotherRenewal($this->refreshToken);
		$this->protocolDb->failWhen = function (string $sql) use (&$other): bool {
			if (is_callable($other) && str_starts_with($sql, 'INSERT ' . Tables::name('mobile_request_nonces'))) {
				$other();
				$other = null;
			}
			return false;
		};
		self::assertTrue(Mobile::permission('schedule:read')($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_under_way_read_001')));

		self::assertTrue(Mobile::permission('schedule:read', true)($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_under_way_renew_01')));
		self::assertArrayHasKey('accessToken', Mobile::refresh());
		self::assertNull($this->protocolDb->device['revoked_at']);
	}

	/** wpdb sends a query again on a new connection. Its own first try is no replay, and a COMMIT there stored nothing. */
	public function test_replaced_connection_is_neither_a_replay_nor_a_stored_renewal(): void {
		$permission            = Mobile::permission('schedule:read', true);
		$nonce                 = 'nonce_sent_twice_by_wpdb';
		$hash                  = Crypto::token_hash($this->protocolDb->device['id'] . "\0" . $nonce, 'mobile.nonce');
		$this->protocolDb->dbh = new stdClass();
		$replaced              = false;

		$this->protocolDb->failWhen = function (string $sql) use ($hash, &$replaced): bool {
			if (! $replaced && str_starts_with($sql, 'INSERT ' . Tables::name('mobile_request_nonces'))) {
				$replaced                          = true;
				$this->protocolDb->dbh             = new stdClass();
				$this->protocolDb->nonces[ $hash ] = gmdate('Y-m-d H:i:s', time() + 300);
			}
			return false;
		};
		$this->assertLoginCheckUnavailable($permission($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, $nonce)), 'request number');
		self::assertTrue($replaced);

		// The same request once more, on a healthy connection, is a replay as before.
		$replay = $permission($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, $nonce));
		self::assertInstanceOf(WP_Error::class, $replay);
		self::assertSame('clm_mobile_auth_failed', $replay->get_error_code());

		$this->protocolDb->failWhen = function (string $sql): bool {
			if ('COMMIT' === trim($sql)) {
				$this->protocolDb->dbh = new stdClass();
			}
			return false;
		};
		self::assertTrue($permission($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_commit_replaced_01')));
		$answer = Controller::run(static fn(): array => Mobile::refresh());
		self::assertInstanceOf(WP_Error::class, $answer);
		self::assertSame(500, $answer->get_error_data()['status']);
		self::assertNotSame('clm_mobile_refresh_not_rotated', $answer->get_error_code());
	}

	/** A renewal that a dropped connection cut in half, with only the old token's history stored, does not stop the next one. */
	public function test_renewal_cut_in_half_does_not_stop_later_ones(): void {
		$permission                 = Mobile::permission('schedule:read', true);
		$this->protocolDb->dbh      = new stdClass();
		$this->protocolDb->failWhen = function (string $sql): bool {
			if (str_starts_with($sql, 'INSERT ' . Tables::name('mobile_refresh_tokens'))) {
				$this->protocolDb->dbh = new stdClass();
			}
			return 'UPDATE ' . Tables::name('mobile_devices') . ' ' === $sql && array() !== $this->protocolDb->retired;
		};
		self::assertTrue($permission($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_cut_in_half_000001')));
		$answer = Controller::run(static fn(): array => Mobile::refresh());
		self::assertInstanceOf(WP_Error::class, $answer);
		self::assertSame(500, $answer->get_error_data()['status']);

		// The stand-in undoes everything at ROLLBACK; the server had stored this row outside the transaction.
		$this->protocolDb->failWhen = null;
		$this->protocolDb->retired[ (string) $this->protocolDb->device['refresh_token_hash'] ] = gmdate('Y-m-d H:i:s', time() + 86400);
		self::assertTrue($permission($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_cut_in_half_000002')));
		self::assertArrayHasKey('accessToken', Mobile::refresh());
		self::assertNull($this->protocolDb->device['revoked_at']);
	}

	/** Once WordPress gave up on the database, each query finds nothing and reports no error. */
	public function test_abandoned_database_never_reads_as_an_ended_login(): void {
		$this->protocolDb->failWhen = function (string $sql): bool {
			if (str_contains($sql, 'SELECT * FROM %i WHERE id = %s')) {
				$this->protocolDb->ready = false;
			}
			return false;
		};
		$this->assertLoginCheckUnavailable(
			Mobile::permission('schedule:read', true)($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_abandoned_db_00001')),
			'abandoned database'
		);
	}

	/** A request that cannot have been signed gets the same refusal for a known and an unknown token. */
	public function test_unreadable_query_is_refused_alike_for_every_token(): void {
		foreach (array(false, true) as $refresh) {
			$known = $refresh ? $this->refreshToken : $this->accessToken;
			foreach (array($known, $this->token('nobody-has-this')) as $index => $token) {
				$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $token, 'nonce_unreadable_' . (int) $refresh . '_' . $index . '_0001');
				$request->set_query_params(array('x' => "\xFF"));
				$result = Mobile::permission('schedule:read', $refresh)($request);
				self::assertInstanceOf(WP_Error::class, $result);
				self::assertSame('clm_mobile_auth_failed', $result->get_error_code());
				self::assertSame(401, $result->get_error_data()['status']);
			}
		}
	}

	/** Another plugin's failing query does not keep an account without rights from being refused; one of the account's own reads does. */
	public function test_only_errors_of_the_account_check_itself_hold_back_a_refusal(): void {
		$GLOBALS['clm_test_users'][99] = new WP_User(99, array(), array());
		$this->protocolDb->groupIds    = array(1);
		$this->protocolDb->device      = array_merge(
			$this->protocolDb->device,
			array('mode' => 'admin', 'participant_id' => null, 'wp_user_id' => 99, 'created_by' => 99, 'scopes' => 'schedule:read')
		);
		$permission                    = Mobile::permission('schedule:read');
		$queries                       = array(
			'INSERT INTO wp_another_plugin_log VALUES (1)' => 'clm_mobile_auth_failed',
			'SELECT meta_value FROM wp_usermeta WHERE user_id = 99' => 'clm_mobile_auth_unavailable',
			'' => 'clm_mobile_auth_unavailable',
		);
		$number                        = 0;
		try {
			foreach ($queries as $query => $expected) {
				$GLOBALS['clm_test_clean_user_cache_hook'] = static function () use ($query): void {
					$GLOBALS['EZSQL_ERROR'][] = array('query' => $query, 'error_str' => 'failed');
				};
				$result                                    = $permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_foreign_error_000' . ++$number));
				self::assertInstanceOf(WP_Error::class, $result, $query);
				self::assertSame($expected, $result->get_error_code(), $query);
			}
		} finally {
			$GLOBALS['clm_test_clean_user_cache_hook'] = null;
		}
	}

	/** Checks the database could not finish do not use up what the phone may do once it is well. */
	public function test_unfinished_checks_do_not_use_up_the_allowances_of_the_phone(): void {
		$permission = Mobile::permission('schedule:read', true);
		$number     = 0;
		$send       = function () use ($permission, &$number): bool|WP_Error {
			return $permission($this->signedRequest('POST', '/clm-mobile/v1/token/refresh', $this->refreshToken, 'nonce_allowance_' . str_pad((string) ++$number, 8, '0', STR_PAD_LEFT)));
		};
		$cases      = array(
			static fn(string $sql): bool => str_contains($sql, 'SELECT p.id FROM %i p INNER JOIN %i g'),
			static fn(string $sql): bool => str_starts_with($sql, 'INSERT ' . Tables::name('mobile_request_nonces')),
		);
		foreach ($cases as $case => $failWhen) {
			$this->protocolDb->failWhen = $failWhen;
			for ($try = 0; $try < 25; ++$try) {
				$this->assertLoginCheckUnavailable($send(), "case $case, try $try");
			}
			$this->protocolDb->failWhen = null;
			self::assertTrue($send(), "case $case");
		}
	}

	/** What a second renewal with the same token leaves in the database: a new login, and the way back open for that token. */
	private function storedByAnotherRenewal(string $presented): Closure {
		return function () use ($presented): void {
			$unused = (string) $this->protocolDb->device['refresh_token_hash'];
			$this->protocolDb->retired[ $unused ] = gmdate('Y-m-d H:i:s', time() + 86400);
			$this->protocolDb->device             = array_merge(
				$this->protocolDb->device,
				array(
					'access_token_hash'           => Crypto::token_hash($this->token('other-access'), 'mobile.access'),
					'refresh_token_hash'          => Crypto::token_hash($this->token('other-refresh'), 'mobile.refresh'),
					'previous_refresh_token_hash' => Crypto::token_hash($presented, 'mobile.refresh'),
					'refresh_recovery_until'      => '9999-12-31 23:59:59',
				)
			);
		};
	}

	private function assertLoginCheckUnavailable(mixed $result, string $label): void {
		self::assertInstanceOf(WP_Error::class, $result, $label);
		self::assertSame('clm_mobile_auth_unavailable', $result->get_error_code(), $label);
		self::assertSame(503, $result->get_error_data()['status'], $label);
	}

	/** Failed rollback or an ambiguous COMMIT can never receive the retry-safe code. */
	public function test_refresh_transaction_uncertainty_remains_a_generic_server_failure(): void {
		$baseDevice = $this->protocolDb->device;
		foreach (array('rollback', 'commit') as $failureKind) {
			$this->protocolDb = new MobileProtocolWpdb();
			$this->protocolDb->device = $baseDevice;
			$GLOBALS['wpdb'] = $this->protocolDb;
			$permission = Mobile::permission('schedule:read', true);
			self::assertTrue(
				$permission(
					$this->signedRequest(
						'POST',
						'/clm-mobile/v1/token/refresh',
						$this->refreshToken,
						'nonce_refresh_uncertain_' . $failureKind
					)
				)
			);
			if ('rollback' === $failureKind) {
				$this->protocolDb->failInsertTable = 'clm_mobile_refresh_tokens';
				$this->protocolDb->failRollback = true;
			} else {
				$this->protocolDb->failCommit = true;
			}

			$result = Controller::run(static fn (): array => Mobile::refresh());

			self::assertInstanceOf(WP_Error::class, $result);
			self::assertSame('clm_internal_error', $result->get_error_code(), $failureKind);
			self::assertSame(500, $result->get_error_data()['status'], $failureKind);
		}
	}

	/** A refresh authenticated before a competing rotation revokes the winning family. */
	public function test_concurrent_refresh_loser_revokes_the_rotated_device(): void {
		$permission = Mobile::permission('schedule:read', true);
		$request = $this->signedRequest(
			'POST',
			'/clm-mobile/v1/token/refresh',
			$this->refreshToken,
			'nonce_refresh_race_1234'
		);
		self::assertTrue($permission($request));

		$oldHash = Crypto::token_hash($this->refreshToken, 'mobile.refresh');
		$this->protocolDb->retired[$oldHash] = (string) $this->protocolDb->device['refresh_expires_at'];
		$this->protocolDb->device['refresh_token_hash'] = Crypto::token_hash(
			$this->token('competing-refresh-winner'),
			'mobile.refresh'
		);

		try {
			Mobile::refresh();
			self::fail('A refresh race loser was allowed to leave the winning token family active.');
		} catch (Domain_Error $error) {
			self::assertSame('mobile_auth_failed', $error->error_code());
		}

		self::assertNotEmpty($this->protocolDb->device['revoked_at']);
		self::assertSame(
			'mobile.refresh.reuse',
			$this->protocolDb->auditInserts[array_key_last($this->protocolDb->auditInserts)]['action_name']
		);
	}

	/** Future-dated signatures retain their nonce until their full validity window ends. */
	public function test_future_timestamp_nonce_cannot_expire_while_signature_is_valid(): void {
		$permission = Mobile::permission('schedule:read');
		$futureTimestamp = time() + 290;
		$request = $this->signedRequest(
			'GET',
			'/clm-mobile/v1/schedule',
			$this->accessToken,
			'nonce_future_window_1234',
			true,
			$futureTimestamp
		);

		self::assertTrue($permission($request));
		self::assertCount(1, $this->protocolDb->nonces);
		$expiresAt = strtotime((string) reset($this->protocolDb->nonces));
		self::assertIsInt($expiresAt);
		self::assertGreaterThanOrEqual($futureTimestamp + 300, $expiresAt);

		// Simulate the cleanup pass at the signed timestamp. The request is still
		// valid for another skew window, so its replay marker must remain.
		$cleanupCutoff = gmdate('Y-m-d H:i:s', $futureTimestamp);
		$this->protocolDb->nonces = array_filter(
			$this->protocolDb->nonces,
			static fn(string $expiry): bool => $expiry >= $cleanupCutoff
		);
		self::assertCount(1, $this->protocolDb->nonces);

		// A replay is a second HTTP request carrying the same signed nonce.
		$replay = $permission($this->signedRequest(
			'GET',
			'/clm-mobile/v1/schedule',
			$this->accessToken,
			'nonce_future_window_1234',
			true,
			$futureTimestamp
		));
		self::assertInstanceOf(WP_Error::class, $replay);
		self::assertSame('clm_mobile_auth_failed', $replay->get_error_code());
	}

	/** Participant devices are manageable only inside the caller's group scope. */
	public function test_participant_device_management_is_group_scoped(): void {
		$GLOBALS['clm_test_users'][17]->add_cap('clm_manage_meeting_program');
		$GLOBALS['clm_test_users'][17]->add_cap('clm_view_group_members');
		$this->protocolDb->groupIds = array(2);
		CLM\OverseerSuite\Access::refresh_user_groups(17);
		$mayManage = new ReflectionMethod(Mobile::class, 'may_manage_device_row');
		$groups = new ReflectionMethod(Mobile::class, 'participant_admin_groups');

		self::assertSame(array(2), $groups->invoke(null));
		self::assertTrue($mayManage->invoke(null, array('mode' => 'participant', 'group_id' => 2)));
		self::assertFalse($mayManage->invoke(null, array('mode' => 'participant', 'group_id' => 3)));
	}

	/** Device-list status uses server time and treats malformed or elapsed credentials as disconnected. */
	public function test_mobile_device_connection_status_is_server_authoritative(): void {
		$status          = new ReflectionMethod( Mobile::class, 'device_connection_status' );
		$now             = '2030-01-10 12:00:00';
		$participant_row = array(
			'participant_id'              => 'participant-1',
			'wp_user_id'                  => null,
			'issuer_session_hash'         => str_repeat( 'a', 64 ),
			'mode'                        => 'participant',
			'scopes'                      => 'schedule:read assignments:self',
			'platform'                    => 'android',
			'created_by'                  => 17,
			'participant_active'          => 1,
			'participant_group_active'    => 1,
			'participant_group_deleted_at' => null,
			'revoked_at'                  => null,
		);

		self::assertSame(
			'connected',
			$status->invoke( null, array_replace( $participant_row, array( 'refresh_expires_at' => '2030-01-10 12:00:01' ) ), $now )
		);
		self::assertSame(
			'connected',
			$status->invoke( null, array_replace( $participant_row, array( 'refresh_expires_at' => $now ) ), $now )
		);
		self::assertSame(
			'connected',
			$status->invoke( null, array_replace( $participant_row, array( 'refresh_expires_at' => Mobile::LOGIN_NEVER_EXPIRES ) ), $now )
		);
		self::assertSame(
			'expired',
			$status->invoke( null, array_replace( $participant_row, array( 'refresh_expires_at' => '2030-01-10 11:59:59' ) ), $now )
		);
		self::assertSame(
			'expired',
			$status->invoke( null, array_replace( $participant_row, array( 'refresh_expires_at' => 'not-a-time' ) ), $now )
		);
		self::assertSame(
			'revoked',
			$status->invoke(
				null,
				array_replace( $participant_row, array(
					'refresh_expires_at' => '2031-01-10 12:00:00',
					'revoked_at'         => '2030-01-01 00:00:00',
				) ),
				$now
			)
		);
	}

	/** Unexpired rows become inactive when their device contract or participant target is unusable. */
	public function test_mobile_device_connection_status_rechecks_the_participant_target_and_contract(): void {
		$status = new ReflectionMethod( Mobile::class, 'device_connection_status' );
		$row    = array(
			'participant_id'               => 'participant-1',
			'wp_user_id'                   => null,
			'issuer_session_hash'          => str_repeat( 'a', 64 ),
			'mode'                         => 'participant',
			'scopes'                       => 'schedule:read assignments:self',
			'platform'                     => 'android',
			'created_by'                   => 17,
			'participant_active'           => 1,
			'participant_leave_date'       => null,
			'participant_group_active'     => 1,
			'participant_group_deleted_at' => null,
			'refresh_expires_at'           => '2031-01-10 12:00:00',
			'revoked_at'                   => null,
		);

		self::assertSame( 'connected', $status->invoke( null, $row, '2030-01-10 12:00:00' ) );
		self::assertSame( 'inactive', $status->invoke( null, array_replace( $row, array( 'participant_active' => 0 ) ), '2030-01-10 12:00:00' ) );
		self::assertSame( 'inactive', $status->invoke( null, array_replace( $row, array( 'participant_leave_date' => '2030-01-01' ) ), '2030-01-10 12:00:00' ) );
		self::assertSame( 'connected', $status->invoke( null, array_replace( $row, array( 'participant_leave_date' => '2030-01-10' ) ), '2030-01-10 12:00:00' ), 'The inclusive last day stays connected.' );
		self::assertSame( 'connected', $status->invoke( null, array_replace( $row, array( 'participant_leave_date' => '2030-02-01' ) ), '2030-01-10 12:00:00' ), 'A future departure date stays connected until effective.' );
		self::assertSame( 'inactive', $status->invoke( null, array_replace( $row, array( 'participant_group_active' => 0 ) ), '2030-01-10 12:00:00' ) );
		self::assertSame( 'inactive', $status->invoke( null, array_replace( $row, array( 'participant_group_deleted_at' => '2030-01-01 00:00:00' ) ), '2030-01-10 12:00:00' ) );
		self::assertSame( 'inactive', $status->invoke( null, array_replace( $row, array( 'scopes' => 'schedule:read' ) ), '2030-01-10 12:00:00' ) );
	}

	/** A departure date is the congregation's inclusive last day, measured in site time. */
	public function test_mobile_device_departure_grace_ends_at_site_midnight(): void {
		$status            = new ReflectionMethod( Mobile::class, 'device_connection_status' );
		$previous_timezone = $GLOBALS['clm_test_timezone'];
		$row               = array(
			'participant_id'               => 'participant-1',
			'wp_user_id'                   => null,
			'issuer_session_hash'          => str_repeat( 'a', 64 ),
			'mode'                         => 'participant',
			'scopes'                       => 'schedule:read assignments:self',
			'platform'                     => 'android',
			'created_by'                   => 17,
			'participant_active'           => 1,
			'participant_leave_date'       => '2030-01-10',
			'participant_group_active'     => 1,
			'participant_group_deleted_at' => null,
			'refresh_expires_at'           => '2031-01-10 12:00:00',
			'revoked_at'                   => null,
		);
		try {
			$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
			// 21:30 UTC is 23:30 on the last day in Johannesburg.
			self::assertSame( 'connected', $status->invoke( null, $row, '2030-01-10 21:30:00' ) );
			// 22:30 UTC is already the next day in Johannesburg.
			self::assertSame( 'inactive', $status->invoke( null, $row, '2030-01-10 22:30:00' ) );
		} finally {
			$GLOBALS['clm_test_timezone'] = $previous_timezone;
		}
	}

	/** The live request and pairing gates bind the congregation's date, not the database clock. */
	public function test_mobile_participant_gates_measure_the_last_day_in_site_time(): void {
		$previous_timezone = $GLOBALS['clm_test_timezone'];
		$db                = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			/** @var array<int,mixed> */
			public array $lastArgs = array();
			/** @var list<string> */
			public array $boundDates = array();

			public function prepare( string $query, mixed ...$args ): string {
				$this->lastArgs = $args;
				return $query;
			}

			public function get_var( string $query ): ?string {
				if ( ! str_contains( $query, 'p.leave_date >= %s' ) ) {
					return null;
				}
				$today              = (string) $this->lastArgs[3];
				$this->boundDates[] = $today;
				return '2030-01-10' >= $today ? (string) $this->lastArgs[2] : null;
			}
		};
		$GLOBALS['wpdb']       = $db;
		$device_gate           = new ReflectionMethod( Mobile::class, 'assert_device_target_active' );
		$grant_gate            = new ReflectionMethod( Mobile::class, 'assert_grant_target_active' );
		$target                = array(
			'mode'           => 'participant',
			'participant_id' => 'participant-1',
			'wp_user_id'     => null,
			'scopes'         => 'schedule:read assignments:self',
		);
		try {
			$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
			$GLOBALS['clm_test_now']      = '2030-01-10 23:30:00';
			$device_gate->invoke( null, $target, 'schedule:read' );
			$grant_gate->invoke( null, $target );
			self::assertSame( array( '2030-01-10', '2030-01-10' ), $db->boundDates );

			// 00:30 in Johannesburg is still the previous day in UTC.
			$GLOBALS['clm_test_now'] = '2030-01-11 00:30:00';
			try {
				$device_gate->invoke( null, $target, 'schedule:read' );
				self::fail( 'A device must stop working once the last day has passed in site time.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'mobile_auth_failed', $error->error_code() );
			}
			try {
				$grant_gate->invoke( null, $target );
				self::fail( 'A pairing must be refused once the last day has passed in site time.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'pairing_target_inactive', $error->error_code() );
			}
			self::assertSame( array( '2030-01-10', '2030-01-10', '2030-01-11', '2030-01-11' ), $db->boundDates );
		} finally {
			$GLOBALS['clm_test_timezone'] = $previous_timezone;
		}
	}

	/**
	 * Every scope an administrator device can hold must fit the columns that store it.
	 *
	 * wpdb refuses an insert whose value is longer than its column without even
	 * running the query, so a scope list that outgrew varchar(255) made every
	 * Coordinator pairing fail with a 500 error.
	 */
	public function test_every_known_scope_fits_the_pairing_and_device_scope_columns(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		preg_match_all( "/'([a-z]+(?:-[a-z]+)*(?::[a-z]+(?:-[a-z]+)*){1,2})'/", $source, $found );
		$scopes = array_values( array_unique( $found[1] ) );
		self::assertContains( 'assignments:self', $scopes );
		self::assertContains( 'territories:cards:read', $scopes );
		self::assertContains( 'field-service:write', $scopes );
		self::assertGreaterThan( 15, count( $scopes ), 'The scope scan stopped finding the scope list.' );
		$longest = strlen( implode( ' ', $scopes ) );

		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		preg_match_all( '/\bscopes varchar\((\d+)\) NOT NULL/', $installer, $columns );
		self::assertCount( 2, $columns[1], 'Both mobile_pairing_grants and mobile_devices store scopes.' );
		foreach ( $columns[1] as $limit ) {
			self::assertLessThanOrEqual( (int) $limit, $longest, 'Every known scope together must fit the scopes column.' );
		}
	}

	/** Administrator status mirrors target authorization without replacing the current user. */
	public function test_mobile_device_connection_status_rechecks_admin_access_without_current_user_mutation(): void {
		$status = new ReflectionMethod( Mobile::class, 'device_connection_status' );
		$user   = new WP_User(
			99,
			array(),
			array(
				Capabilities::MANAGE_MEETING_PROGRAM => true,
				Capabilities::MANAGE_SUPPORT_ROSTER  => true,
			)
		);
		$GLOBALS['clm_test_users'][99] = $user;
		$session                     = array(
			'expiration'         => time() + HOUR_IN_SECONDS,
			'login'              => time(),
			'clm_mobile_binding' => str_repeat( 'b', 64 ),
		);
		$GLOBALS['clm_test_sessions'][99]['device-status-session'] = $session;
		$fingerprint = ( new ReflectionMethod( Mobile::class, 'session_fingerprint' ) )->invoke( null, $session, $user );
		self::assertIsString( $fingerprint );
		$this->protocolDb->groupIds = array( 1 );
		$row                        = array(
			'participant_id'      => null,
			'wp_user_id'          => 99,
			'issuer_session_hash' => $fingerprint,
			'mode'                => 'admin',
			'scopes'              => 'schedule:read schedule:candidates schedule:swap',
			'platform'            => 'android',
			'created_by'          => 99,
			'refresh_expires_at'  => '2031-01-10 12:00:00',
			'revoked_at'          => null,
		);
		$current_user_id            = get_current_user_id();
		$user_meta_updates          = $GLOBALS['clm_test_user_meta_updates'];

		self::assertSame( 'connected', $status->invoke( null, $row, '2030-01-10 12:00:00' ) );
		self::assertSame( $current_user_id, get_current_user_id() );
		self::assertSame( $user_meta_updates, $GLOBALS['clm_test_user_meta_updates'] );

		$this->protocolDb->activeGroupIds = array( 1, 2 );
		self::assertSame(
			'inactive',
			$status->invoke( null, $row, '2030-01-10 12:00:00' ),
			'Partial authoritative group scope must not preserve a congregation-wide administrator device.'
		);
		$this->protocolDb->activeGroupIds = null;

		$user->add_cap( Capabilities::MANAGE_MEETING_PROGRAM, false );
		self::assertSame(
			'inactive',
			$status->invoke( null, $row, '2030-01-10 12:00:00' ),
			'A device whose granted mutation scope was removed must need attention in the full-contract view.'
		);
		self::assertSame(
			'connected',
			$status->invoke( null, array_replace( $row, array( 'scopes' => 'schedule:read' ) ), '2030-01-10 12:00:00' ),
			'Another live schedule responsibility may retain a read-only administrator device.'
		);

		$GLOBALS['clm_test_sessions'][99] = array();
		self::assertSame( 'connected', $status->invoke( null, array_replace( $row, array( 'scopes' => 'schedule:read' ) ), '2030-01-10 12:00:00' ), 'Browser logout must not disconnect paired phones.' );

		$GLOBALS['clm_test_sessions'][99]['device-status-session'] = $session;
		$this->protocolDb->userLink = array(
			'id'                   => 'link-99',
			'wp_user_id'           => 99,
			'participant_id'       => 'participant-99',
			'updated_at'           => '2030-01-01 00:00:00',
			'group_id'             => 1,
			'first_name'           => 'Linked',
			'last_name'            => 'Administrator',
			'participant_active'   => 1,
			'group_active'         => 1,
			'group_deleted_at'     => null,
		);
		$linked_row = array_replace(
			$row,
			array(
				'participant_id' => 'participant-99',
				'scopes'         => 'schedule:read assignments:self',
			)
		);
		self::assertSame( 'connected', $status->invoke( null, $linked_row, '2030-01-10 12:00:00' ) );

		$this->protocolDb->userLink['participant_id'] = 'participant-relinked';
		self::assertSame( 'inactive', $status->invoke( null, $linked_row, '2030-01-10 12:00:00' ) );
		$this->protocolDb->userLink['participant_id'] = 'participant-99';
		$this->protocolDb->userLink['group_id']       = 2;
		self::assertSame( 'inactive', $status->invoke( null, $linked_row, '2030-01-10 12:00:00' ) );
		self::assertSame( $current_user_id, get_current_user_id() );
		self::assertSame( $user_meta_updates, $GLOBALS['clm_test_user_meta_updates'] );
	}

	/** Repeated failed signed-endpoint authentication is throttled per source. */
	public function test_mobile_authentication_failures_are_throttled(): void {
		$permission = Mobile::permission('schedule:read');
		for ($attempt = 0; $attempt < 60; ++$attempt) {
			$nonce = 'nonce_rate_' . str_pad((string) $attempt, 12, '0', STR_PAD_LEFT);
			self::assertInstanceOf(WP_Error::class, $permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, $nonce, false)));
		}

		$limited = $permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_rate_limit_12345', false));
		self::assertInstanceOf(WP_Error::class, $limited);
		self::assertSame('clm_rate_limited', $limited->get_error_code());
		self::assertSame(429, $limited->get_error_data()['status']);
	}

	/** A proved device bypasses a hostile shared-NAT failure bucket. */
	public function test_valid_signed_device_survives_exhausted_source_failure_bucket(): void {
		$permission = Mobile::permission('schedule:read');
		for ($attempt = 0; $attempt < 60; ++$attempt) {
			$nonce = 'nonce_nat_attack_' . str_pad((string) $attempt, 8, '0', STR_PAD_LEFT);
			self::assertInstanceOf(
				WP_Error::class,
				$permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, $nonce, false))
			);
		}

		$valid = $permission(
			$this->signedRequest(
				'GET',
				'/clm-mobile/v1/schedule',
				$this->accessToken,
				'nonce_nat_valid_device_1'
			)
		);

		self::assertTrue($valid);
		self::assertCount(1, $this->protocolDb->nonces);
	}

	/** Distinct signed devices do not exhaust the shared NAT failure budget. */
	public function test_signed_benign_auth_denials_release_their_failure_reservations(): void {
		$failureKey = new ReflectionMethod(Mobile::class, 'failure_key');
		$key = $failureKey->invoke(null, 'auth');
		$permission = Mobile::permission('schedule:read');
		$this->protocolDb->device['access_expires_at'] = gmdate('Y-m-d H:i:s', time() - 1);

		for ($attempt = 0; $attempt < 65; ++$attempt) {
			$this->protocolDb->device['id'] = 'expired-device-' . str_pad((string) $attempt, 3, '0', STR_PAD_LEFT);
			$request = $this->signedRequest(
				'GET',
				'/clm-mobile/v1/schedule',
				$this->accessToken,
				'nonce_expired_budget_' . str_pad((string) $attempt, 12, '0', STR_PAD_LEFT)
			);
			$result = $permission($request);
			self::assertInstanceOf(WP_Error::class, $result);
			self::assertSame('clm_mobile_auth_failed', $result->get_error_code());
			self::assertSame(401, $result->get_error_data()['status']);
		}
		self::assertFalse($this->mobileAbuseState($key));

		$this->protocolDb->device['id'] = 'under-scoped-device';
		$this->protocolDb->device['access_expires_at'] = gmdate('Y-m-d H:i:s', time() + 600);
		$scope = ( Mobile::permission( 'schedule:swap' ) )(
			$this->signedRequest(
				'PUT',
				'/clm-mobile/v1/assignment-slots',
				$this->accessToken,
				'nonce_scope_budget_00000001'
			)
		);
		self::assertInstanceOf(WP_Error::class, $scope);
		self::assertSame('clm_mobile_scope_forbidden', $scope->get_error_code());
		self::assertFalse($this->mobileAbuseState($key));

		$this->protocolDb->device['scopes'] = 'schedule:read assignments:self';
		$this->protocolDb->participantActive = false;
		for ($attempt = 0; $attempt < 65; ++$attempt) {
			$this->protocolDb->device['id'] = 'inactive-device-' . str_pad((string) $attempt, 3, '0', STR_PAD_LEFT);
			$request = $this->signedRequest(
				'GET',
				'/clm-mobile/v1/schedule',
				$this->accessToken,
				'nonce_inactive_budget_' . str_pad((string) $attempt, 12, '0', STR_PAD_LEFT)
			);
			$result = $permission($request);
			self::assertInstanceOf(WP_Error::class, $result);
			self::assertSame('clm_mobile_auth_failed', $result->get_error_code());
			self::assertSame(401, $result->get_error_data()['status']);
		}
		self::assertFalse($this->mobileAbuseState($key));

		$this->protocolDb->participantActive = true;
		$this->protocolDb->device['id'] = 'bad-signature-device';
		$this->protocolDb->device['access_expires_at'] = gmdate('Y-m-d H:i:s', time() - 1);
		$badSignature = $permission(
			$this->signedRequest(
				'GET',
				'/clm-mobile/v1/schedule',
				$this->accessToken,
				'nonce_expired_bad_sig_0001',
				false
			)
		);
		self::assertInstanceOf(WP_Error::class, $badSignature);
		self::assertSame('clm_mobile_auth_failed', $badSignature->get_error_code());
		self::assertSame(401, $badSignature->get_error_data()['status']);
		$state = $this->mobileAbuseState($key);
		self::assertIsArray($state);
		self::assertCount(1, $state['reservations']);
	}

	/** One signed expired device is capped before it can create unbounded nonces. */
	public function test_authenticated_device_failure_budget_bounds_fresh_nonce_rows(): void {
		$permission = Mobile::permission('schedule:read');
		$this->protocolDb->device['access_expires_at'] = gmdate('Y-m-d H:i:s', time() - 1);
		$deviceFailureKey = new ReflectionMethod(Mobile::class, 'authenticated_device_failure_key');
		$deviceKey = $deviceFailureKey->invoke(null, 'device-1');
		$deviceRequestKey = new ReflectionMethod(Mobile::class, 'authenticated_device_request_key');
		$requestKey = $deviceRequestKey->invoke(null, 'device-1', 'read');
		$writeKey = $deviceRequestKey->invoke(null, 'device-1', 'write');
		$sourceKey = (new ReflectionMethod(Mobile::class, 'failure_key'))->invoke(null, 'auth');

		for ($attempt = 0; $attempt < 65; ++$attempt) {
			$result = $permission(
				$this->signedRequest(
					'GET',
					'/clm-mobile/v1/schedule',
					$this->accessToken,
					'nonce_device_budget_' . str_pad((string) $attempt, 12, '0', STR_PAD_LEFT)
				)
			);
			self::assertInstanceOf(WP_Error::class, $result);
			self::assertSame($attempt < 60 ? 'clm_mobile_auth_failed' : 'clm_rate_limited', $result->get_error_code());
		}

		self::assertCount(60, $this->protocolDb->nonces);
		$deviceState = $this->mobileAbuseState($deviceKey);
		self::assertIsArray($deviceState);
		self::assertCount(60, $deviceState['reservations']);
		$requestState = $this->mobileAbuseState($requestKey);
		self::assertIsArray($requestState);
		self::assertCount(65, $requestState['reservations']);
		self::assertFalse($this->mobileAbuseState($writeKey), 'A failed read must not spend the write allowance.');
		self::assertFalse($this->mobileAbuseState($sourceKey));
		self::assertStringNotContainsString('device-1', $deviceKey);
		self::assertStringNotContainsString('device-1', $requestKey);
		self::assertStringNotContainsString('device-1', $writeKey);
		self::assertNotSame($deviceKey, $requestKey);
		self::assertNotSame($requestKey, $writeKey);
	}

	/** Reads and writes are capped separately, before a nonce row or endpoint work. */
	public function test_authenticated_device_read_and_write_budgets_are_separate_and_cap_before_nonce_insert(): void {
		$permission = Mobile::permission('schedule:read');
		$requestKey = new ReflectionMethod(Mobile::class, 'authenticated_device_request_key');
		$readLimit = (new ReflectionClass(Mobile::class))->getConstant('AUTHENTICATED_READ_LIMIT');
		$writeLimit = (new ReflectionClass(Mobile::class))->getConstant('AUTHENTICATED_WRITE_LIMIT');
		self::assertSame(480, $readLimit);
		self::assertSame(60, $writeLimit);
		$readKey = $requestKey->invoke(null, 'device-1', 'read');
		$writeKey = $requestKey->invoke(null, 'device-1', 'write');
		$sourceKey = (new ReflectionMethod(Mobile::class, 'failure_key'))->invoke(null, 'auth');

		self::assertTrue($permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_class_budget_read_00001')));
		self::assertTrue($permission($this->signedRequest('HEAD', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_class_budget_head_00001')));
		self::assertCount(2, $this->mobileAbuseState($readKey)['reservations']);
		self::assertFalse($this->mobileAbuseState($writeKey), 'A read must not spend the write allowance.');

		self::assertTrue($permission($this->signedRequest('PUT', '/clm-mobile/v1/assignment-slots', $this->accessToken, 'nonce_class_budget_write_0001')));
		self::assertCount(2, $this->mobileAbuseState($readKey)['reservations'], 'A write must not spend the read allowance.');
		self::assertCount(1, $this->mobileAbuseState($writeKey)['reservations']);
		self::assertCount(3, $this->protocolDb->nonces);
		self::assertFalse($this->mobileAbuseState($sourceKey));

		$this->storeMobileAbuseReservations($writeKey, $this->fullAbuseReservations($writeLimit));
		self::assertTrue(
			$permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_class_budget_read_00002')),
			'A full write allowance must not block a read.'
		);
		self::assertCount(3, $this->mobileAbuseState($readKey)['reservations']);
		$writeLimited = $permission($this->signedRequest('POST', '/clm-mobile/v1/messages', $this->accessToken, 'nonce_class_budget_write_limit'));
		self::assertInstanceOf(WP_Error::class, $writeLimited);
		self::assertSame('clm_rate_limited', $writeLimited->get_error_code());
		self::assertSame(429, $writeLimited->get_error_data()['status']);
		self::assertCount(4, $this->protocolDb->nonces, 'The rejected write must not insert a replay marker or reach endpoint work.');
		self::assertCount($writeLimit, $this->mobileAbuseState($writeKey)['reservations']);

		$this->storeMobileAbuseReservations($readKey, $this->fullAbuseReservations($readLimit));
		$readLimited = $permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_class_budget_read_limit1'));
		self::assertInstanceOf(WP_Error::class, $readLimited);
		self::assertSame('clm_rate_limited', $readLimited->get_error_code());
		self::assertSame(429, $readLimited->get_error_data()['status']);
		self::assertCount(4, $this->protocolDb->nonces, 'The rejected read must not insert a replay marker or reach endpoint work.');
		self::assertFalse($this->mobileAbuseState($sourceKey), 'A device-only throttle must not consume its shared NAT failure budget.');

		$this->protocolDb->device['id'] = 'device-2';
		$secondReadKey = $requestKey->invoke(null, 'device-2', 'read');
		self::assertNotSame($readKey, $secondReadKey);
		self::assertTrue(
			$permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_class_budget_device_two')),
			'A separate verified device behind the same NAT must retain its own allowance.'
		);
		self::assertCount(5, $this->protocolDb->nonces);
		self::assertCount(1, $this->mobileAbuseState($secondReadKey)['reservations']);
		self::assertCount($readLimit, $this->mobileAbuseState($readKey)['reservations']);
		self::assertFalse($this->mobileAbuseState($sourceKey));
	}

	/** Authenticated request allowance entries age independently after 15 minutes. */
	public function test_authenticated_device_total_request_budget_uses_a_rolling_window(): void {
		$permission = Mobile::permission('schedule:read');
		$requestKey = (new ReflectionMethod(Mobile::class, 'authenticated_device_request_key'))->invoke(null, 'device-1', 'read');

		self::assertTrue($permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_total_window_00000001')));
		$stored = $this->mobileAbuseState($requestKey);
		self::assertIsArray($stored);
		foreach ($stored['reservations'] as $id => $timestamp) {
			unset($timestamp);
			$stored['reservations'][$id] = time() - 901;
		}
		$this->storeMobileAbuseReservations($requestKey, $stored['reservations']);

		self::assertTrue($permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_total_window_00000002')));
		$state = $this->mobileAbuseState($requestKey);
		self::assertIsArray($state);
		self::assertCount(1, $state['reservations']);
		self::assertCount(2, $this->protocolDb->nonces);
	}

	/** Corrupt device limiter state fails closed before creating a nonce row. */
	public function test_authenticated_device_request_budgets_fail_closed(): void {
		$permission = Mobile::permission('schedule:read');
		$key = new ReflectionMethod(Mobile::class, 'authenticated_device_request_key');
		$readKey = $key->invoke(null, 'device-1', 'read');
		$writeKey = $key->invoke(null, 'device-1', 'write');
		$sourceKey = (new ReflectionMethod(Mobile::class, 'failure_key'))->invoke(null, 'auth');
		$corrupt = array(
			'version' => 2,
			'expiresAt' => time() + 900,
			'reservations' => array(),
		);
		$this->storeRawMobileAbuseState($readKey, $corrupt);

		$read = $permission($this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_total_fail_closed_001'));

		self::assertInstanceOf(WP_Error::class, $read);
		self::assertSame('clm_rate_limited', $read->get_error_code());
		self::assertSame(429, $read->get_error_data()['status']);
		self::assertCount(0, $this->protocolDb->nonces);
		self::assertFalse($this->mobileAbuseState($sourceKey));

		self::assertTrue(
			$permission($this->signedRequest('PUT', '/clm-mobile/v1/assignment-slots', $this->accessToken, 'nonce_write_while_read_corrupt')),
			'A corrupt read allowance must not block a write.'
		);
		self::assertCount(1, $this->protocolDb->nonces);

		$this->storeRawMobileAbuseState($writeKey, $corrupt);
		$write = $permission($this->signedRequest('POST', '/clm-mobile/v1/messages', $this->accessToken, 'nonce_write_fail_closed_0001'));
		self::assertInstanceOf(WP_Error::class, $write);
		self::assertSame('clm_rate_limited', $write->get_error_code());
		self::assertCount(1, $this->protocolDb->nonces, 'The rejected write must not insert a replay marker.');
		self::assertFalse($this->mobileAbuseState($sourceKey));
	}

	/** Signed retired-token reuse revokes once and remains inside the device refresh cap. */
	public function test_retired_refresh_reuse_is_capped_before_additional_nonce_inserts(): void {
		$permission = Mobile::permission('schedule:read', true);
		$key = new ReflectionMethod(Mobile::class, 'authenticated_device_request_key');
		$refreshKey = $key->invoke(null, 'device-1', 'refresh');
		$writeKey = $key->invoke(null, 'device-1', 'write');
		$readKey = $key->invoke(null, 'device-1', 'read');
		$sourceKey = (new ReflectionMethod(Mobile::class, 'failure_key'))->invoke(null, 'auth');
		$refreshLimit = (new ReflectionClass(Mobile::class))->getConstant('AUTHENTICATED_REFRESH_LIMIT');
		self::assertSame(20, $refreshLimit);
		// A full write allowance (a burst of saves) does not block a refresh.
		$this->storeMobileAbuseReservations($writeKey, $this->fullAbuseReservations(60));
		$this->storeMobileAbuseReservations($refreshKey, $this->fullAbuseReservations($refreshLimit - 1));
		$retiredHash = Crypto::token_hash($this->refreshToken, 'mobile.refresh');
		$this->protocolDb->retired[$retiredHash] = gmdate('Y-m-d H:i:s', time() + 3600);
		$this->protocolDb->device['refresh_token_hash'] = Crypto::token_hash($this->token('rotated-refresh'), 'mobile.refresh');

		$reuse = $permission(
			$this->signedRequest(
				'POST',
				'/clm-mobile/v1/token/refresh',
				$this->refreshToken,
				'nonce_retired_total_budget_0001'
			)
		);
		self::assertInstanceOf(WP_Error::class, $reuse);
		self::assertSame('clm_mobile_auth_failed', $reuse->get_error_code());
		self::assertNotEmpty($this->protocolDb->device['revoked_at'], 'The first proven reuse must still revoke the device.');
		self::assertCount(1, $this->protocolDb->nonces);
		self::assertFalse($this->mobileAbuseState($sourceKey));

		$limited = $permission(
			$this->signedRequest(
				'POST',
				'/clm-mobile/v1/token/refresh',
				$this->refreshToken,
				'nonce_retired_total_budget_0002'
			)
		);
		self::assertInstanceOf(WP_Error::class, $limited);
		self::assertSame('clm_rate_limited', $limited->get_error_code());
		self::assertSame(429, $limited->get_error_data()['status']);
		self::assertCount(1, $this->protocolDb->nonces);
		self::assertFalse($this->mobileAbuseState($sourceKey));
		$state = $this->mobileAbuseState($refreshKey);
		self::assertIsArray($state);
		self::assertCount($refreshLimit, $state['reservations']);
		self::assertCount(60, $this->mobileAbuseState($writeKey)['reservations'], 'Token refresh must not spend the write allowance.');
		self::assertFalse($this->mobileAbuseState($readKey), 'Token refresh must not spend the read allowance.');
	}

	/** Stale request-local caches cannot erase a concurrent failure or duplicate an audit. */
	public function test_concurrent_abuse_state_transitions_ignore_stale_transient_caches(): void {
		$failureKey = new ReflectionMethod(Mobile::class, 'failure_key');
		$reserve = new ReflectionMethod(Mobile::class, 'reserve_failure_budget');
		$release = new ReflectionMethod(Mobile::class, 'release_failure_reservation');
		$audit = new ReflectionMethod(Mobile::class, 'audit_failure');
		$key = $failureKey->invoke(null, 'auth');

		// Model two overlapping requests: both reserve before either completes.
		$first = $reserve->invoke(null, $key, 60);
		$second = $reserve->invoke(null, $key, 60);
		self::assertIsString($first);
		self::assertIsString($second);
		self::assertNotSame($first, $second);
		$state = $this->mobileAbuseState($key);
		self::assertIsArray($state);
		self::assertCount(2, $state['reservations']);

		// Model request A retaining its pre-B transient cache. The durable store
		// must ignore that stale copy when A releases its own reservation.
		$GLOBALS['clm_test_transients'][$key] = array(
			'value' => array('version' => 1, 'reservations' => array($first => time())),
			'expires_at' => time() + 900,
		);
		$release->invoke(null, $key, $first, 60);
		$state = $this->mobileAbuseState($key);
		self::assertIsArray($state);
		self::assertSame(array($second), array_keys($state['reservations']));

		// A stale cached miss from a second request cannot bypass the durable,
		// in-lock audit claim either.
		$audit->invoke(null, 'mobile.auth.failed', 'mobile_request', $key, 401, 'mobile_auth_failed');
		$auditKey = 'clm_mobile_audit_' . substr(hash('sha256', "mobile.auth.failed\0" . $key), 0, 40);
		$GLOBALS['clm_test_transients'][$auditKey] = array('value' => false, 'expires_at' => time() + 900);
		$audit->invoke(null, 'mobile.auth.failed', 'mobile_request', $key, 401, 'mobile_auth_failed');
		self::assertCount(1, $this->protocolDb->auditInserts);

		$operations = array_column($this->protocolDb->abuseLockEvents, 'operation');
		self::assertSame(
			array('acquire', 'release', 'acquire', 'release', 'acquire', 'release', 'acquire', 'release', 'acquire', 'release'),
			$operations
		);
		$names = array_column($this->protocolDb->abuseLockEvents, 'name');
		self::assertSame($names[0], $names[2]);
		self::assertSame($names[0], $names[4]);
		self::assertSame($names[0], $names[6], 'Every bounded transition shares the uninstall-safe site store mutex.');
		self::assertSame($names[6], $names[8]);
	}

	/** Forwarded client addresses are accepted only through exact trusted proxies. */
	public function test_mobile_abuse_buckets_use_the_trusted_proxy_client_chain(): void {
		$failureKey = new ReflectionMethod(Mobile::class, 'failure_key');

		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.25';
		$direct = $failureKey->invoke(null, 'auth');
		self::assertSame(
			'clm_mobile_auth_' . substr(
				Crypto::token_hash("auth\0" . (string) $_SERVER['REMOTE_ADDR'], 'mobile.source-failures'),
				0,
				40
			),
			$direct
		);
		self::assertNotSame(
			'clm_mobile_auth_' . substr(hash('sha256', "auth\0" . (string) $_SERVER['REMOTE_ADDR']), 0, 40),
			$direct,
			'An offline IPv4 dictionary must not reproduce a stored source bucket without the site token key.'
		);
		self::assertStringNotContainsString((string) $_SERVER['REMOTE_ADDR'], $direct);
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.44';
		self::assertSame($direct, $failureKey->invoke(null, 'auth'), 'An untrusted peer must not choose its source bucket via X-Forwarded-For.');

		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.25, 192.0.2.10';
		$firstClient = $failureKey->invoke(null, 'auth');
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.44, 192.0.2.10';
		$secondClient = $failureKey->invoke(null, 'auth');
		self::assertNotSame($firstClient, $secondClient);

		$_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-ip';
		$malformed = $failureKey->invoke(null, 'auth');
		unset($_SERVER['HTTP_X_FORWARDED_FOR']);
		self::assertSame($malformed, $failureKey->invoke(null, 'auth'), 'Malformed trusted-proxy input must fall back to the immediate peer.');

		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Mobile.php');
		self::assertStringContainsString("Crypto::token_hash( \$kind . \"\\0\" . \$source, 'mobile.source-failures' )", $source);
		self::assertStringNotContainsString("hash( 'sha256', \$kind . \"\\0\" . \$source )", $source);
	}

	/** Native IPv6 rotates within /64 while mapped IPv4 retains exact identity. */
	public function test_mobile_abuse_buckets_normalize_ipv6_prefixes_and_mapped_ipv4(): void {
		$failureKey = new ReflectionMethod(Mobile::class, 'failure_key');
		unset($_SERVER['HTTP_X_FORWARDED_FOR']);

		$_SERVER['REMOTE_ADDR'] = '2001:db8:abcd:1234::1';
		$firstPrefix = $failureKey->invoke(null, 'auth');
		self::assertSame('2001:db8:abcd:1234::/64', Security_Hardening::abuse_control_source());
		$_SERVER['REMOTE_ADDR'] = '2001:0db8:abcd:1234:ffff:eeee:dddd:cccc';
		self::assertSame($firstPrefix, $failureKey->invoke(null, 'auth'));
		self::assertSame('2001:db8:abcd:1234:ffff:eeee:dddd:cccc', Security_Hardening::canonical_ip($_SERVER['REMOTE_ADDR']));

		$_SERVER['REMOTE_ADDR'] = '2001:db8:abcd:1235::1';
		self::assertNotSame($firstPrefix, $failureKey->invoke(null, 'auth'), 'Adjacent /64 networks must retain separate budgets.');

		$_SERVER['REMOTE_ADDR'] = '198.51.100.25';
		$nativeIpv4 = $failureKey->invoke(null, 'auth');
		$_SERVER['REMOTE_ADDR'] = '::ffff:198.51.100.25';
		self::assertSame('198.51.100.25', Security_Hardening::canonical_ip($_SERVER['REMOTE_ADDR']));
		self::assertSame('198.51.100.25', Security_Hardening::abuse_control_source());
		self::assertSame($nativeIpv4, $failureKey->invoke(null, 'auth'), 'Mapped and native forms of one IPv4 address must share the exact bucket.');

		$_SERVER['REMOTE_ADDR'] = '::ffff:192.0.2.10';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:db8:beef:7::1, ::ffff:192.0.2.10';
		$forwarded = $failureKey->invoke(null, 'auth');
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:db8:beef:7:ffff::2, 192.0.2.10';
		self::assertSame($forwarded, $failureKey->invoke(null, 'auth'), 'Full-address proxy trust must precede client /64 aggregation.');
	}

	/** Every failed attempt ages out of the rolling source window independently. */
	public function test_mobile_abuse_reservations_decay_without_renewing_old_failures(): void {
		$failureKey = new ReflectionMethod(Mobile::class, 'failure_key');
		$reserve = new ReflectionMethod(Mobile::class, 'reserve_failure_budget');
		$key = $failureKey->invoke(null, 'auth');

		self::assertIsString($reserve->invoke(null, $key, 2));
		self::assertIsString($reserve->invoke(null, $key, 2));
		self::assertFalse($reserve->invoke(null, $key, 2));

		$stored = $this->mobileAbuseState($key);
		self::assertIsArray($stored);
		foreach ($stored['reservations'] as $id => $timestamp) {
			unset($timestamp);
			$stored['reservations'][$id] = time() - 901;
		}
		$this->storeMobileAbuseReservations($key, $stored['reservations']);

		self::assertIsString($reserve->invoke(null, $key, 2));
		$state = $this->mobileAbuseState($key);
		self::assertIsArray($state);
		self::assertCount(1, $state['reservations']);
	}

	/** An unavailable cross-request lock fails closed instead of bypassing the shared limit. */
	public function test_authentication_abuse_control_fails_closed_when_source_lock_is_unavailable(): void {
		$this->protocolDb->denyAbuseLocks = true;
		$permission = Mobile::permission('schedule:read');
		$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_lock_denied_00000001');

		$result = $permission($request);

		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_rate_limited', $result->get_error_code());
		self::assertSame(429, $result->get_error_data()['status']);
		self::assertSame(array(), $this->protocolDb->abuseControlOptions);
		self::assertSame(array(), $this->protocolDb->auditInserts);
		self::assertSame(
			array('acquire', 'acquire'),
			array_column($this->protocolDb->abuseLockEvents, 'operation')
		);
	}

	/** Rotating attacker-controlled device IDs share one source bucket and bounded audit gates. */
	public function test_rotating_device_ids_cannot_bypass_or_expand_authentication_abuse_state(): void {
		$permission = Mobile::permission('schedule:read');
		for ($attempt = 0; $attempt < 65; ++$attempt) {
			$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_rotate_' . str_pad((string) $attempt, 12, '0', STR_PAD_LEFT));
			$request->set_header('x-clm-device-id', 'unknown_device_' . $attempt);
			$result = $permission($request);

			self::assertInstanceOf(WP_Error::class, $result);
			self::assertSame($attempt < 60 ? 'clm_mobile_auth_failed' : 'clm_rate_limited', $result->get_error_code());
		}

		self::assertSame(3, $this->mobileAbuseBucketCount());
		self::assertCount(2, $this->protocolDb->auditInserts);
		self::assertSame(
			array('mobile.auth.failed', 'mobile.auth.throttled'),
			array_column($this->protocolDb->auditInserts, 'action_name')
		);
		self::assertCount(1, array_unique(array_column($this->protocolDb->auditInserts, 'object_id')));
	}

	/** A throttled source cannot consume another source's authentication budget. */
	public function test_authentication_abuse_buckets_remain_source_isolated(): void {
		$permission = Mobile::permission('schedule:read');
		for ($attempt = 0; $attempt <= 60; ++$attempt) {
			$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_source_a_' . str_pad((string) $attempt, 12, '0', STR_PAD_LEFT));
			$request->set_header('x-clm-device-id', 'unknown_source_a_' . $attempt);
			$result = $permission($request);
			self::assertInstanceOf(WP_Error::class, $result);
			self::assertSame($attempt < 60 ? 'clm_mobile_auth_failed' : 'clm_rate_limited', $result->get_error_code());
		}

		$_SERVER['REMOTE_ADDR'] = '198.51.100.77';
		$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_source_b_000000000001');
		$request->set_header('x-clm-device-id', 'unknown_source_b');
		$result = $permission($request);

		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_mobile_auth_failed', $result->get_error_code());
		self::assertSame(5, $this->mobileAbuseBucketCount());
		self::assertSame(
			array('mobile.auth.failed', 'mobile.auth.throttled', 'mobile.auth.failed'),
			array_column($this->protocolDb->auditInserts, 'action_name')
		);
		self::assertNotSame(
			$this->protocolDb->auditInserts[0]['object_id'],
			$this->protocolDb->auditInserts[2]['object_id']
		);
	}

	/** Web participant grants are client-bound and expose only self-service scopes. */
	public function test_web_participant_pairing_grant_is_bound_to_web_and_self_scopes(): void {
		$this->authorizePairingAdministrator();

		$pairing = Mobile::create_pairing(
			array(
				'mode'          => 'participant',
				'participantId' => 'participant-1',
				'clientType'    => 'web',
			)
		);

		self::assertSame('web', $pairing['clientType']);
		self::assertSame(array('session:self', 'assignments:self'), $pairing['scopes']);
		self::assertNull($pairing['pairingQrSvgDataUri']);
		self::assertIsArray($this->protocolDb->grant);
		self::assertSame('web', $this->protocolDb->grant['client_type']);
		self::assertSame('session:self assignments:self', $this->protocolDb->grant['scopes']);
		$payload = json_decode((string) $pairing['pairingPayload'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(2, $payload['version']);
		self::assertSame('participant', $payload['mode']);
		self::assertSame('web', $payload['clientType']);
	}

	/** Omitting clientType preserves the established Android participant contract. */
	public function test_participant_pairing_grant_defaults_to_android_schedule_scopes(): void {
		$this->authorizePairingAdministrator();

		$pairing = Mobile::create_pairing(
			array(
				'mode'          => 'participant',
				'participantId' => 'participant-1',
			)
		);

		self::assertSame('android', $pairing['clientType']);
		self::assertSame(array('schedule:read', 'assignments:self'), $pairing['scopes']);
		self::assertIsArray($this->protocolDb->grant);
		self::assertSame('android', $this->protocolDb->grant['client_type']);
		self::assertSame('schedule:read assignments:self', $this->protocolDb->grant['scopes']);
	}

	/** A recorded departure immediately closes every participant mobile enrollment and authentication path. */
	public function test_departed_participant_cannot_create_or_consume_a_pairing_or_authenticate(): void {
		$this->authorizePairingAdministrator();
		$this->protocolDb->participantDeparted = true;
		self::assertSame( array(), Mobile::pairing_participants() );

		try {
			Mobile::create_pairing(
				array(
					'mode'          => 'participant',
					'participantId' => 'participant-1',
				)
			);
			self::fail( 'A departed participant received a new pairing grant.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'not_found', $error->error_code() );
		}
		self::assertNull( $this->protocolDb->grant );

		$this->protocolDb->participantDeparted = false;
		$pairing                              = Mobile::create_pairing(
			array(
				'mode'          => 'participant',
				'participantId' => 'participant-1',
			)
		);
		$this->protocolDb->participantDeparted = true;
		try {
			Mobile::pair( $this->pairingInput( (string) $pairing['pairingCode'], 'android' ) );
			self::fail( 'A grant was consumed after the participant departure was recorded.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'pairing_target_inactive', $error->error_code() );
		}
		self::assertNull( $this->protocolDb->grant['consumed_at'] );
		self::assertSame( 0, $this->protocolDb->deviceInsertCount );

		$result = ( Mobile::permission( 'schedule:read' ) )(
			$this->signedRequest(
				'GET',
				'/clm-mobile/v1/schedule',
				$this->accessToken,
				'nonce_departed_participant_01'
			)
		);
		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'clm_mobile_auth_failed', $result->get_error_code() );
	}

	public function test_exact_group_overseer_pairing_is_territory_only_and_cannot_pair_a_participant(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_GROUP_OVERSEER, array(7), array(7, 8));
		$this->protocolDb->userLink = $this->activeUserLink(17, 'participant-1', 7);

		$pairing = Mobile::create_pairing(array('mode' => 'admin'));

		self::assertSame('allocated', Mobile::territory_pairing_access_mode());
		self::assertSame(array('session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write'), $pairing['scopes']);
		self::assertSame('session:self territories:cards:read territories:request territories:complete field-service:read field-service:write', $this->protocolDb->grant['scopes']);
		self::assertNotContains('schedule:read', $pairing['scopes']);
		self::assertNotContains('assignments:self', $pairing['scopes']);
		self::assertNotContains('territories:manage', $pairing['scopes']);
		self::assertNull($this->protocolDb->grant['participant_id']);

		try {
			Mobile::create_pairing(
				array(
					'mode' => 'participant',
					'participantId' => 'participant-1',
				)
			);
			self::fail('Territory-only Group Overseer authority created a participant grant.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
			self::assertSame('forbidden', $error->error_code());
		}
	}

	public function test_linked_group_overseer_can_consume_a_territory_only_pairing_without_inheriting_the_link(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_GROUP_OVERSEER, array(7), array(7, 8));
		$this->protocolDb->userLink = $this->activeUserLink(17, 'participant-1', 7);
		$pairing = Mobile::create_pairing(array('mode' => 'admin'));

		$credentials = Mobile::pair(
			$this->pairingInput((string) $pairing['pairingCode'], 'android', 'admin')
		);

		self::assertSame(array('session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write'), $credentials['scopes']);
		self::assertNull($this->protocolDb->lastDeviceInsert['participant_id']);
		self::assertSame(17, $this->protocolDb->lastDeviceInsert['wp_user_id']);
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);
	}

	public function test_territory_only_device_contract_requires_a_null_participant_identity(): void {
		$contract = new ReflectionMethod(Mobile::class, 'binding_contract_is_valid');
		$row = array(
			'participant_id' => null,
			'wp_user_id' => 17,
			'created_by' => 17,
			'issuer_session_hash' => str_repeat('a', 64),
		);
		$scopes = array('session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write');

		self::assertTrue($contract->invoke(null, $row, 'admin', 'android', $scopes));
		foreach (array('', 0, 'participant-1', 'invalid participant') as $participantId) {
			self::assertFalse(
				$contract->invoke(
					null,
					array_replace($row, array('participant_id' => $participantId)),
					'admin',
					'android',
					$scopes
				)
			);
		}
	}

	public function test_exact_group_overseer_can_manage_only_their_own_administrator_device(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_GROUP_OVERSEER, array(1), array(1));
		$GLOBALS['clm_test_users'][17]->roles[] = 'administrator';
		unset(
			$GLOBALS['clm_test_users'][17]->caps[Capabilities::MANAGE_ACCESS],
			$GLOBALS['clm_test_users'][17]->allcaps[Capabilities::MANAGE_ACCESS]
		);
		$GLOBALS['clm_test_users'][17]->allcaps[Capabilities::MANAGE_ACCESS] = true;
		$mayManage = new ReflectionMethod(Mobile::class, 'may_manage_device_row');
		$directoryPermission = Mobile::schedule_admin_permission();
		self::assertInstanceOf(WP_Error::class, $directoryPermission);
		self::assertSame('clm_forbidden', $directoryPermission->get_error_code());

		self::assertTrue(
			$mayManage->invoke(
				null,
				array('mode' => 'admin', 'wp_user_id' => 17, 'group_id' => null)
			)
		);
		self::assertFalse(
			$mayManage->invoke(
				null,
				array('mode' => 'admin', 'wp_user_id' => 18, 'group_id' => null)
			)
		);
		self::assertFalse(
			$mayManage->invoke(
				null,
				array('mode' => 'participant', 'wp_user_id' => null, 'group_id' => 1)
			)
		);

		$db = new MobileReadSafetyWpdb();
		$GLOBALS['wpdb'] = $db;
		$db->userLink = $this->activeUserLink(17, 'participant-1', 1);
		$fingerprint = $this->establishPairingIssuerSession();
		$ownDevice = array(
			'id' => 'territory-own-device',
			'participant_id' => null,
			'wp_user_id' => 17,
			'issuer_session_hash' => $fingerprint,
			'mode' => 'admin',
			'scopes' => 'session:self territories:cards:read territories:request territories:complete field-service:read field-service:write',
			'device_name' => 'Territory phone',
			'platform' => 'android',
			'app_version' => '0.4.0',
			'created_by' => 17,
			'created_at' => '2030-01-01 00:00:00',
			'last_seen_at' => null,
			'access_expires_at' => '2030-01-01 00:15:00',
			'refresh_expires_at' => '2031-01-01 00:00:00',
			'revoked_at' => null,
			'group_id' => null,
			'first_name' => null,
			'last_name' => null,
			'participant_active' => null,
			'participant_group_active' => null,
			'participant_group_deleted_at' => null,
		);
		$db->deviceRows = array(
			$ownDevice,
			array_replace($ownDevice, array('id' => 'other-admin-device', 'wp_user_id' => 18, 'created_by' => 18)),
			array_replace($ownDevice, array('id' => 'participant-device', 'mode' => 'participant', 'wp_user_id' => null, 'participant_id' => 'participant-1', 'group_id' => 1)),
		);

		$devices = Mobile::devices();
		self::assertCount(1, $devices);
		self::assertSame('territory-own-device', $devices[0]['id']);
		self::assertSame('connected', $devices[0]['connectionStatus']);
		// A territory-only phone is judged by the territory-only rule its
		// requests use, which never binds the account's publisher link.
		self::assertSame(0, $db->linkReadsByUser[17] ?? 0);
	}

	/**
	 * An administrator phone lists exactly the connections WordPress's Mobile
	 * App page lists for its account, marks itself, and sends less of each.
	 */
	public function test_an_admin_phone_lists_the_connections_wordpress_lists_for_its_account(): void {
		$fixture = json_decode(
			(string) file_get_contents(dirname(__DIR__, 3) . '/contracts/fixtures/mobile-app-connections-v1.json'),
			true,
			32,
			JSON_THROW_ON_ERROR
		);
		$db = new MobileReadSafetyWpdb();
		$GLOBALS['wpdb'] = $db;
		$device = new ReflectionProperty(Mobile::class, 'device');
		$row = array(
			'id' => 'own-phone',
			'participant_id' => null,
			'wp_user_id' => 17,
			'issuer_session_hash' => str_repeat('a', 64),
			'mode' => 'admin',
			'scopes' => 'schedule:read',
			'device_name' => 'Pixel 8',
			'platform' => 'android',
			'app_version' => '0.35.0',
			'created_by' => 17,
			'created_at' => '2030-01-01 00:00:00',
			'last_seen_at' => '2030-01-09 08:15:00',
			'access_expires_at' => '2030-01-09 08:30:00',
			'refresh_expires_at' => '2031-01-01 00:00:00',
			'revoked_at' => null,
			'group_id' => null,
			'first_name' => null,
			'last_name' => null,
			'participant_active' => null,
			'participant_group_active' => null,
			'participant_group_deleted_at' => null,
		);
		$db->deviceRows = array(
			$row,
			array_replace($row, array('id' => 'other-admin-phone', 'wp_user_id' => 18, 'created_by' => 18, 'platform' => 'web')),
			array_replace($row, array('id' => 'publisher-phone', 'mode' => 'participant', 'wp_user_id' => null, 'participant_id' => 'participant-1', 'group_id' => 1, 'first_name' => 'Jordan', 'last_name' => 'Ellis')),
		);
		foreach (
			array(
				'Coordinator' => array(Capabilities::ROLE_COORDINATOR, array('own-phone', 'other-admin-phone', 'publisher-phone')),
				'Secretary' => array(Capabilities::ROLE_SECRETARY, array('own-phone', 'publisher-phone')),
				'Service Overseer' => array(Capabilities::ROLE_SERVICE_OVERSEER, array('own-phone', 'publisher-phone')),
				'Group Overseer' => array(Capabilities::ROLE_GROUP_OVERSEER, array('own-phone')),
			) as $who => [$role, $expected]
		) {
			$this->authorizeExactTerritoryRole($role, array(1), array(1));
			$device->setValue(null, $row);
			try {
				$phone = Mobile::device_connections();
				$wordpress = Mobile::devices();
				// The account's administrator web app lists the same (since plugin 0.1.345).
				$device->setValue(null, array('platform' => 'web') + $row);
				self::assertSame($phone, Mobile::device_connections(), $who);
			} finally {
				$device->setValue(null, null);
			}
			self::assertSame(1, $phone['contractVersion'], $who);
			self::assertSame($expected, array_column($phone['devices'], 'id'), $who . ' sees what WordPress lists for the account.');
			self::assertSame(array_column($wordpress, 'id'), array_column($phone['devices'], 'id'), $who);
			self::assertSame(array_column($wordpress, 'connectionStatus'), array_column($phone['devices'], 'connectionStatus'), $who);
			self::assertSame(array(true), array_values(array_unique(array_column(array_slice($phone['devices'], 0, 1), 'thisDevice'))), $who);
			self::assertSame(array(false), array_values(array_unique(array_column(array_slice($phone['devices'], 1), 'thisDevice'))) ?: array(false), $who);
			foreach ($phone['devices'] as $listed) {
				self::assertSame(array_keys($fixture['connections']['devices'][0]), array_keys($listed), $who);
				self::assertContains($listed['connectionStatus'], $fixture['statuses'], $who);
			}
			$names = array_column($phone['devices'], 'participantName', 'id');
			if (array_key_exists('publisher-phone', $names)) {
				self::assertSame('Jordan Ellis', $names['publisher-phone'], $who);
			}
			$encoded = (string) wp_json_encode($phone);
			foreach (array('scopes', 'wpUserId', 'issuer', 'refreshExpiresAt', 'accessExpiresAt', 'appVersion') as $private) {
				self::assertStringNotContainsString($private, $encoded, $who . ' gets no ' . $private . '.');
			}
		}
		self::assertSame(array('contractVersion', 'devices'), array_keys($fixture['connections']));

		// A publisher's phone or web app is refused, whatever account is ambient.
		foreach (
			array(
				'a participant phone' => array('id' => 'device-p', 'mode' => 'participant', 'platform' => 'android', 'scopes' => 'schedule:read session:self'),
				'a participant web app' => array('id' => 'device-pw', 'mode' => 'participant', 'platform' => 'web', 'scopes' => 'schedule:read session:self'),
			) as $who => $refused
		) {
			$device->setValue(null, $refused);
			try {
				Mobile::device_connections();
				self::fail($who . ' listed app connections.');
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status(), $who);
			} finally {
				$device->setValue(null, null);
			}
		}
	}

	/**
	 * An administrator phone disconnects a connection exactly as WordPress's
	 * Disconnect does, under the access lock with a fresh check, and audited,
	 * but never the phone asking.
	 */
	public function test_an_admin_phone_revokes_a_connection_like_wordpress_but_never_itself(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1), array(1));
		$phone = array('id' => 'coordinator-phone', 'mode' => 'admin', 'platform' => 'android', 'wp_user_id' => 17, 'participant_id' => null, 'scopes' => 'schedule:read', 'revoked_at' => null, 'group_id' => null);
		$this->protocolDb->otherDevices = array(
			'coordinator-phone' => $phone,
			'secretary-ipad' => array('id' => 'secretary-ipad', 'mode' => 'admin', 'wp_user_id' => 18, 'participant_id' => null, 'revoked_at' => null, 'group_id' => null),
			'publisher-phone' => array('id' => 'publisher-phone', 'mode' => 'participant', 'wp_user_id' => null, 'participant_id' => 'participant-1', 'revoked_at' => null, 'group_id' => 1),
			'later-phone' => array('id' => 'later-phone', 'mode' => 'participant', 'wp_user_id' => null, 'participant_id' => 'participant-1', 'revoked_at' => null, 'group_id' => 1),
		);
		$device = new ReflectionProperty(Mobile::class, 'device');
		$device->setValue(null, $phone);
		try {
			try {
				Mobile::device_revoke_connection('coordinator-phone');
				self::fail('A phone revoked itself from its own list.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('current_device', $error->error_code());
				self::assertStringContainsString('Settings > Disconnect', $error->getMessage());
			}
			self::assertNull($this->protocolDb->otherDevices['coordinator-phone']['revoked_at']);
			self::assertSame(array(), $this->auditRows('mobile.device.revoke'));

			// The Coordinator manages every administrator's phone and his groups' publishers'.
			$after = Mobile::device_revoke_connection('secretary-ipad');
			self::assertIsArray($after);
			self::assertSame(array('contractVersion', 'devices'), array_keys($after));
			self::assertNotEmpty($this->protocolDb->otherDevices['secretary-ipad']['revoked_at']);
			self::assertSame(17, $this->protocolDb->otherDevices['secretary-ipad']['revoked_by']);
			Mobile::device_revoke_connection('publisher-phone');
			self::assertNotEmpty($this->protocolDb->otherDevices['publisher-phone']['revoked_at']);
			// Revoking one already disconnected changes nothing and records nothing more.
			$this->protocolDb->otherDevices['publisher-phone']['revoked_at'] = '2030-01-01 00:00:00';
			$this->protocolDb->otherDevices['publisher-phone']['revoked_by'] = 99;
			$this->protocolDb->otherDevices['publisher-phone']['updated_at'] = '2030-01-01 00:00:00';
			Mobile::device_revoke_connection('publisher-phone');
			self::assertSame('2030-01-01 00:00:00', $this->protocolDb->otherDevices['publisher-phone']['revoked_at']);
			self::assertSame(99, $this->protocolDb->otherDevices['publisher-phone']['revoked_by']);
			// The 30-day clean-up counts from updated_at, so it must not restart.
			self::assertSame('2030-01-01 00:00:00', $this->protocolDb->otherDevices['publisher-phone']['updated_at']);
			$audits = $this->auditRows('mobile.device.revoke');
			self::assertCount(2, $audits);
			foreach ($audits as $audit) {
				self::assertStringContainsString('"source":"app"', (string) $audit['metadata']);
				// Which phone did it is recorded too.
				self::assertStringContainsString('"deviceId":"coordinator-phone"', (string) $audit['metadata']);
			}

			try {
				Mobile::device_revoke_connection('unknown-phone');
				self::fail('An unknown device was revoked.');
			} catch (Domain_Error $error) {
				self::assertSame(404, $error->status());
			}

			// The phone itself was disconnected meanwhile: nothing more is revoked.
			$this->protocolDb->otherDevices['coordinator-phone']['revoked_at'] = '2030-01-01 00:00:00';
			try {
				Mobile::device_revoke_connection('later-phone');
				self::fail('A disconnected phone revoked another connection.');
			} catch (Domain_Error $error) {
				self::assertSame(401, $error->status());
			}
			self::assertNull($this->protocolDb->otherDevices['later-phone']['revoked_at']);
			$this->protocolDb->otherDevices['coordinator-phone']['revoked_at'] = null;

			// A Group Overseer manages only his own phones, as in WordPress.
			$this->authorizeExactTerritoryRole(Capabilities::ROLE_GROUP_OVERSEER, array(1), array(1));
			$this->protocolDb->otherDevices['secretary-ipad']['revoked_at'] = null;
			try {
				Mobile::device_revoke_connection('secretary-ipad');
				self::fail('A Group Overseer revoked another administrator’s phone.');
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status());
			}
			self::assertNull($this->protocolDb->otherDevices['secretary-ipad']['revoked_at']);
		} finally {
			$device->setValue(null, null);
		}

		// A publisher's phone or web app is refused before any device is read.
		foreach (
			array(
				'a publisher\'s phone' => array('id' => 'publisher-phone', 'mode' => 'participant', 'platform' => 'android', 'scopes' => 'schedule:read'),
				'a publisher\'s web app' => array('id' => 'publisher-web', 'mode' => 'participant', 'platform' => 'web', 'scopes' => 'schedule:read'),
			) as $who => $row
		) {
			$device->setValue(null, $row);
			try {
				Mobile::device_revoke_connection('later-phone');
				self::fail($who . ' revoked a connection.');
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status(), $who);
			} finally {
				$device->setValue(null, null);
			}
		}
		self::assertNull($this->protocolDb->otherDevices['later-phone']['revoked_at']);

		// WordPress's Disconnect takes the same path and says where it came from.
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1), array(1));
		Mobile::revoke_device('later-phone');
		self::assertNotEmpty($this->protocolDb->otherDevices['later-phone']['revoked_at']);
		self::assertStringContainsString('"source":"wp_admin"', (string) end($this->protocolDb->auditInserts)['metadata']);
		$revokedAt = $this->protocolDb->otherDevices['later-phone']['revoked_at'];
		$audited = count($this->auditRows('mobile.device.revoke'));
		Mobile::revoke_device('later-phone');
		self::assertSame($revokedAt, $this->protocolDb->otherDevices['later-phone']['revoked_at']);
		self::assertCount($audited, $this->auditRows('mobile.device.revoke'), 'A second Disconnect records nothing.');

		$mobile = (string) file_get_contents(dirname(__DIR__) . '/includes/Mobile.php');
		self::assertMatchesRegularExpression(
			'/return self::with_fresh_admin_access\(\s*static function \(\) use \( \$device, \$id \): array \{\s*self::require_device_still_connected\(\);\s*self::revoke_device_row\( \$id, \'app\', \(string\) \$device\[\'id\'\] \);/',
			$mobile
		);
		self::assertStringContainsString("self::require_mobile_admin();\n\t\tSecurity::require_browser_session();\n\t\tself::revoke_device_row( Input::id( \$id ), 'wp_admin' );", $mobile);
	}

	/**
	 * Which connections each role may disconnect by sending an ID, the same from
	 * an Android administrator phone and the administrator web app: his own other
	 * device, another administrator's, a publisher's in his groups and one
	 * outside them.
	 *
	 * @return array<string,array{string,bool,string,list<string>}>
	 */
	public static function connectionManagerProvider(): array {
		$cases = array();
		foreach (array('android', 'web') as $platform) {
			$cases += array(
				"Coordinator, $platform"                                => array(Capabilities::ROLE_COORDINATOR, false, $platform, array('own-other', 'other-admin', 'publisher')),
				"Secretary, $platform"                                  => array(Capabilities::ROLE_SECRETARY, false, $platform, array('own-other', 'publisher')),
				"Service Overseer, $platform"                           => array(Capabilities::ROLE_SERVICE_OVERSEER, false, $platform, array('own-other', 'publisher')),
				"Group Overseer, $platform"                             => array(Capabilities::ROLE_GROUP_OVERSEER, false, $platform, array('own-other')),
				"Group Overseer who coordinates public talks, $platform" => array(Capabilities::ROLE_GROUP_OVERSEER, true, $platform, array('own-other', 'publisher')),
			);
		}
		return $cases;
	}

	/**
	 * @param list<string> $allowed
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('connectionManagerProvider')]
	public function test_a_device_disconnects_only_what_its_account_may_manage(string $role, bool $plansTalks, string $platform, array $allowed): void {
		if ($plansTalks || Capabilities::ROLE_GROUP_OVERSEER !== $role) {
			$this->seedCodeMaker($role);
		} else {
			$this->authorizeExactTerritoryRole($role, array(1, 2), array(1, 2));
		}
		$targets = array(
			'own-other'         => array('mode' => 'admin', 'wp_user_id' => 17, 'group_id' => null),
			'other-admin'       => array('mode' => 'admin', 'wp_user_id' => 18, 'group_id' => null),
			'publisher'         => array('mode' => 'participant', 'wp_user_id' => null, 'group_id' => 1),
			'outside-publisher' => array('mode' => 'participant', 'wp_user_id' => null, 'group_id' => 3),
		);
		foreach ($targets as $id => $target) {
			$this->protocolDb->otherDevices[$id] = array('id' => $id, 'participant_id' => null, 'revoked_at' => null) + $target;
		}

		$disconnected = array();
		foreach (array_keys($targets) as $id) {
			try {
				self::assertIsArray($this->onAdminPhone(static fn (): array|WP_Error => Mobile::device_revoke_connection($id), $platform));
				$disconnected[] = $id;
				self::assertNotEmpty($this->protocolDb->otherDevices[$id]['revoked_at'], $id);
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status(), $id);
				self::assertNull($this->protocolDb->otherDevices[$id]['revoked_at'], $id);
			}
		}
		self::assertSame($allowed, $disconnected);

		$asking = 'android' === $platform ? 'device-admin' : 'device-admin-web';
		$audits = $this->auditRows('mobile.device.revoke');
		self::assertCount(count($allowed), $audits);
		foreach ($audits as $audit) {
			self::assertStringContainsString('"deviceId":"' . $asking . '"', (string) $audit['metadata']);
		}
		try {
			$this->onAdminPhone(static fn (): array|WP_Error => Mobile::device_revoke_connection($asking), $platform);
			self::fail('A device disconnected itself from the list.');
		} catch (Domain_Error $error) {
			self::assertSame('current_device', $error->error_code());
		}
		// The duty read for account 17 is kept for the request: not into the next test.
		Special_Assignments::clear_cache();
	}

	/** The phone's connection routes reuse existing scopes: none is added. */
	public function test_connection_routes_add_no_mobile_scope(): void {
		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Mobile_Routes.php');
		self::assertMatchesRegularExpression("#'/devices',\\s*'GET',\\s*array\\( 'schedule:read', 'session:self' \\),\\s*static fn\\( \\\\WP_REST_Request \\\$request \\) => Controller::run\\( static fn\\(\\): array => Mobile::device_connections\\(\\) \\)#", $routes);
		self::assertMatchesRegularExpression("#'/devices/\\(\\?P<id>\\[A-Za-z0-9_-\\]\\{1,64\\}\\)/revoke',\\s*'POST',\\s*array\\( 'schedule:read', 'session:self' \\),#", $routes);
		self::assertStringContainsString('Mobile::device_revoke_connection( (string) $request[\'id\'] )', $routes);
		// WordPress's own routes keep the browser-only checks.
		$mobile = (string) file_get_contents(dirname(__DIR__) . '/includes/Mobile.php');
		self::assertStringContainsString("public static function devices(): array {\n\t\tself::require_mobile_admin();\n\t\tSecurity::require_browser_session();\n\t\treturn self::manageable_devices();", $mobile);
	}

	public function test_exact_coordinator_can_manage_other_administrator_devices(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1, 2), array(1, 2));
		$mayManage = new ReflectionMethod(Mobile::class, 'may_manage_device_row');

		self::assertTrue(
			$mayManage->invoke(
				null,
				array('mode' => 'admin', 'wp_user_id' => 18, 'group_id' => null)
			)
		);
	}

	public function test_exact_coordinator_pairing_includes_territory_management_scopes(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(7, 8), array(7, 8));

		$pairing = Mobile::create_pairing(array('mode' => 'admin'));

		self::assertSame('all', Mobile::territory_pairing_access_mode());
		self::assertSame(
			array(
				'schedule:read',
				'schedule:candidates',
				'schedule:swap',
				'service-schedule:candidates',
				'service-schedule:swap',
				'public-talks:candidates',
				'public-talks:swap',
				'support-roster:candidates',
				'support-roster:swap',
				'field-service:read',
				'field-service:write',
				'attendance:read',
				'attendance:write',
				'territories:cards:read',
				'territories:request',
				'territories:complete',
				'territories:manage',
				'participants:read',
				'participants:write',
				'emergency:read',
			),
			$pairing['scopes']
		);
	}

	/** Recovery-only administrators manage access in the browser, never devices. */
	public function test_recovery_only_administrator_cannot_pair_devices(): void {
		// Real recovery administrators inherit MANAGE_ACCESS from the role.
		$GLOBALS['clm_test_users'][17] = new WP_User(
			17,
			array( 'administrator' ),
			array(
				'administrator'              => true,
				Capabilities::MANAGE_ACCESS => true,
			)
		);
		wp_set_current_user( 17 );
		self::assertTrue( user_can( 17, Capabilities::MANAGE_ACCESS ) );
		try {
			Mobile::create_pairing( array( 'mode' => 'admin' ) );
			self::fail( 'A recovery-only administrator created an admin pairing.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
			self::assertSame( 'forbidden', $error->error_code() );
		}
		try {
			Mobile::create_pairing(
				array(
					'mode'          => 'participant',
					'participantId' => 'participant-1',
				)
			);
			self::fail( 'A recovery-only administrator created a participant pairing.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
			self::assertSame( 'forbidden', $error->error_code() );
		}
	}

	public function test_exact_secretary_pairing_has_no_territory_or_public_talk_scopes(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(7, 8), array(7, 8));

		$pairing = Mobile::create_pairing(array('mode' => 'admin'));

		self::assertSame(
			array(
				'schedule:read',
				'schedule:candidates',
				'schedule:swap',
				'service-schedule:candidates',
				'service-schedule:swap',
				'field-service:read',
				'field-service:write',
				'attendance:read',
				'attendance:write',
				'participants:read',
				'participants:write',
				'emergency:read',
			),
			$pairing['scopes']
		);
		self::assertNotContains('territories:cards:read', $pairing['scopes']);
		self::assertNotContains('territories:manage', $pairing['scopes']);
		self::assertNotContains('public-talks:swap', $pairing['scopes']);
		self::assertNotContains('support-roster:swap', $pairing['scopes']);
	}

	/** A phone paired by a Coordinator for a Secretary carries the Secretary's scopes, not the Coordinator's. */
	public function test_coordinator_pairs_an_administrator_phone_for_another_account(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(7, 8), array(7, 8));
		$this->addAccount(18, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults());

		$pairing = Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => 18));

		self::assertSame(17, get_current_user_id(), 'The issuer is signed in again after the plan is computed.');
		self::assertNotContains('territories:manage', $pairing['scopes'], 'A Secretary has no territory authority, whatever the issuer holds.');
		self::assertSame('schedule:read', $pairing['scopes'][0]);
		self::assertSame(implode(' ', $pairing['scopes']), $this->protocolDb->grant['scopes']);
		self::assertSame(18, (int) $this->protocolDb->grant['wp_user_id']);
		self::assertSame(17, (int) $this->protocolDb->grant['created_by']);
		self::assertNull($this->protocolDb->grant['participant_id']);

		$credentials = Mobile::pair($this->pairingInput((string) $pairing['pairingCode'], 'android', 'admin'));

		self::assertSame($pairing['scopes'], $credentials['scopes']);
		self::assertSame(18, (int) $this->protocolDb->lastDeviceInsert['wp_user_id']);
		self::assertSame(17, (int) $this->protocolDb->lastDeviceInsert['created_by']);
	}

	public function test_only_a_coordinator_may_pair_a_phone_for_someone_else(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(7, 8), array(7, 8));
		$this->addAccount(18, Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults());

		try {
			Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => 18));
			self::fail('A Secretary created a phone for a Coordinator account.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertNull($this->protocolDb->grant, 'No grant exists after the refusal.');

		$own = Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => 17));
		self::assertSame(17, (int) $this->protocolDb->grant['wp_user_id'], 'Naming yourself is the ordinary self pairing.');
		self::assertSame('schedule:read', $own['scopes'][0]);

		try {
			Mobile::pairing_targets();
			self::fail('A Secretary listed the accounts a phone can be paired for.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
		}
	}

	public function test_a_phone_cannot_be_paired_for_an_account_without_a_congregation_responsibility(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(7, 8), array(7, 8));
		$GLOBALS['clm_test_users'][19] = new WP_User(19, array('subscriber'), $this->exactRoleCaps(array()));
		// WordPress Administrator recovery holds the capabilities but no congregation role.
		$GLOBALS['clm_test_users'][20] = new WP_User(20, array('administrator'), $this->exactRoleCaps(Capabilities::all()));

		foreach (array(19, 20, 404) as $target) {
			try {
				Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => $target));
				self::fail('A phone was paired for an account that cannot use the app.');
			} catch (Domain_Error $error) {
				self::assertContains($error->status(), array(404, 409));
			}
		}
		try {
			Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1', 'wpUserId' => 18));
			self::fail('A participant pairing accepted a WordPress account.');
		} catch (Domain_Error $error) {
			self::assertSame(400, $error->status());
		}
	}

	public function test_pairing_targets_lists_each_account_with_what_its_phone_would_receive(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(7, 8), array(7, 8));
		$this->addAccount(18, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults());
		$GLOBALS['clm_test_users'][18]->display_name = 'Sam Secretary';

		$targets = Mobile::pairing_targets();

		$ids = array_column($targets, 'userId');
		self::assertNotContains(17, $ids, 'The issuer is not listed as someone else.');
		self::assertContains(18, $ids);
		$sam = $targets[array_search(18, $ids, true)];
		self::assertSame('Sam Secretary', $sam['displayName']);
		self::assertSame('Secretary', $sam['roleLabel']);
		self::assertTrue($sam['available']);
		self::assertNull($sam['reason']);
		$pairing = Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => 18));
		self::assertSame($sam['scopes'], $pairing['scopes'], 'The list and the created grant come from one plan.');
	}

	public function test_an_administrator_phone_issued_for_another_account_satisfies_the_stored_contract(): void {
		$row      = array(
			'mode'                => 'admin',
			'participant_id'      => null,
			'wp_user_id'          => 18,
			'created_by'          => 17,
			'issuer_session_hash' => str_repeat('a', 64),
		);
		$contract = new ReflectionMethod(Mobile::class, 'binding_contract_is_valid');

		self::assertTrue($contract->invoke(null, $row, 'admin', 'android', array('schedule:read')));
		self::assertFalse($contract->invoke(null, array_merge($row, array('created_by' => 0)), 'admin', 'android', array('schedule:read')), 'Every grant still records who issued it.');
		self::assertFalse($contract->invoke(null, array_merge($row, array('wp_user_id' => 0)), 'admin', 'android', array('schedule:read')), 'Every admin phone still names the account it acts as.');
	}

	public function test_exact_service_overseer_pairing_adds_all_territory_cards_to_existing_schedule_scopes(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SERVICE_OVERSEER, array(7, 8), array(7, 8));

		$pairing = Mobile::create_pairing(array('mode' => 'admin'));

		self::assertSame('all', Mobile::territory_pairing_access_mode());
		self::assertSame(
			array(
				'schedule:read',
				'service-schedule:candidates',
				'service-schedule:swap',
				'field-service:read',
				'field-service:write',
				'territories:cards:read',
				'territories:request',
				'territories:complete',
				'territories:manage',
				'participants:read',
			),
			$pairing['scopes']
		);
		self::assertSame(implode(' ', $pairing['scopes']), $this->protocolDb->grant['scopes']);
	}

	public function test_territory_device_scope_contract_cannot_change_access_mode_after_a_role_change(): void {
		$access = new ReflectionMethod(Mobile::class, 'territory_device_access_for_user');
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SERVICE_OVERSEER, array(7, 8), array(7, 8));
		self::assertNull(
			$access->invoke(
				null,
				$GLOBALS['clm_test_users'][17],
				array('session:self', 'territories:cards:read')
			)
		);

		$this->authorizeExactTerritoryRole(Capabilities::ROLE_GROUP_OVERSEER, array(7), array(7, 8));
		self::assertNull(
			$access->invoke(
				null,
				$GLOBALS['clm_test_users'][17],
				array('schedule:read', 'service-schedule:candidates', 'service-schedule:swap', 'territories:cards:read')
			)
		);
	}

	/** A corrupted browser grant can never mint broader or malformed credentials. */
	public function test_web_pairing_rejects_every_tampered_contract_without_consuming_the_grant(): void {
		foreach (
			array(
				array( 'scopes' => 'session:self' ),
				array( 'scopes' => 'session:self assignments:self schedule:read' ),
				array( 'scopes' => 'session:self assignments:self assignments:self' ),
				array( 'scopes' => 'session:self assignments:self', 'mode' => 'admin' ),
				array( 'scopes' => 'session:self assignments:self', 'client_type' => 'android' ),
				array( 'scopes' => 'session:self assignments:self', 'client_type' => 'desktop' ),
				array( 'scopes' => 'session:self assignments:self', 'participant_id' => null ),
				array( 'scopes' => 'session:self assignments:self', 'wp_user_id' => 17 ),
				array( 'scopes' => 'session:self assignments:self', 'created_by' => 0 ),
				array( 'scopes' => 'session:self assignments:self', 'issuer_session_hash' => 'invalid' ),
			) as $index => $variant
		) {
			$pairingCode = $this->token('tampered-web-contract-' . $index);
			$this->seedPairingGrant($pairingCode, 'web', $variant['scopes']);
			foreach ( $variant as $key => $value ) {
				if ( 'scopes' !== $key ) {
					$this->protocolDb->grant[ $key ] = $value;
				}
			}

			try {
				Mobile::pair(
					$this->pairingInput($pairingCode, 'web'),
					$this->webPairRequest('https://example.test', 'same-origin')
				);
				self::fail('A web grant with a tampered contract was consumed.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_pairing', $error->error_code());
				self::assertSame(401, $error->status());
			}

			self::assertNull($this->protocolDb->grant['consumed_at']);
			self::assertSame(0, $this->protocolDb->deviceInsertCount);
		}
	}

	/** An administrator web grant carries Android-identical scopes and pairs over same-origin web. */
	public function test_web_administrator_pairing_grant_pairs_with_android_identical_scopes(): void {
		$this->authorizePairingAdministrator();

		$android = Mobile::create_pairing(
			array(
				'mode'       => 'admin',
				'clientType' => 'android',
			)
		);
		$web     = Mobile::create_pairing(
			array(
				'mode'       => 'admin',
				'clientType' => 'web',
			)
		);

		self::assertSame($android['scopes'], $web['scopes']);
		self::assertSame('web', $web['clientType']);
		self::assertContains('schedule:read', $web['scopes']);

		$credentials = Mobile::pair(
			$this->pairingInput((string) $web['pairingCode'], 'web', 'admin'),
			$this->webPairRequest('https://example.test', 'same-origin')
		);

		self::assertSame('admin', $credentials['mode']);
		self::assertSame($web['scopes'], $credentials['scopes']);
		self::assertSame('web', $this->protocolDb->grant['client_type']);
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);
		self::assertSame('web', $this->protocolDb->lastDeviceInsert['platform']);
		self::assertSame(17, $this->protocolDb->lastDeviceInsert['wp_user_id']);

		try {
			Mobile::pair(
				$this->pairingInput((string) $android['pairingCode'], 'web', 'admin'),
				$this->webPairRequest('https://example.test', 'same-origin')
			);
			self::fail('An Android administrator grant was accepted by the web client.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_pairing', $error->error_code());
		}
	}

	/** Web enrollment requires both exact Origin and browser same-origin metadata. */
	public function test_web_pairing_requires_exact_same_origin_browser_metadata(): void {
		$pairingCode = $this->token('web-origin-pairing');
		$this->seedPairingGrant($pairingCode, 'web', 'session:self assignments:self');
		$input = $this->pairingInput($pairingCode, 'web');
		$requests = array(
			$this->webPairRequest(null, 'same-origin'),
			$this->webPairRequest('https://other.example', 'same-origin'),
			$this->webPairRequest('https://example.test', 'same-site'),
			$this->webPairRequest('https://example.test', 'cross-site'),
			$this->webPairRequest('https://example.test', 'none'),
			$this->webPairRequest('https://example.test:444', 'same-origin'),
		);

		foreach ($requests as $request) {
			try {
				Mobile::pair($input, $request);
				self::fail('Web pairing accepted incomplete or cross-origin browser metadata.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_pairing', $error->error_code());
			}
		}

		self::assertNull($this->protocolDb->grant['consumed_at']);
		self::assertSame(0, $this->protocolDb->deviceInsertCount);
	}

	/**
	 * A browser too old to send Sec-Fetch-Site (Safari before iOS 16.4) is told
	 * to update instead of that its code is wrong, before the code is read, and
	 * the code still pairs once the browser sends the header.
	 */
	public function test_web_pairing_without_fetch_metadata_asks_for_a_newer_browser(): void {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-web-pairing-codes-v1.json' ),
			true,
			16,
			JSON_THROW_ON_ERROR
		);
		self::assertIsArray($fixture);
		$refusal = $fixture['oldBrowserRefusal'];
		self::assertSame(Mobile::WEB_BROWSER_TOO_OLD_MESSAGE, $refusal['message']);

		$pairingCode = $this->token('web-old-browser-pairing');
		$this->seedPairingGrant($pairingCode, 'web', 'session:self assignments:self');
		$requests = array(
			'same-origin Origin'  => $this->webPairRequest('https://example.test', null),
			'no Origin'           => $this->webPairRequest(null, null),
			'blank header'        => $this->webPairRequest('https://example.test', "  \t"),
		);
		foreach (array('participant', 'admin') as $mode) {
			foreach ($requests as $name => $request) {
				try {
					Mobile::pair($this->pairingInput($pairingCode, 'web', $mode), $request);
					self::fail('Web pairing without fetch metadata was accepted: ' . $name);
				} catch (Domain_Error $error) {
					self::assertSame($refusal['status'], $error->status(), $name);
					self::assertSame($refusal['code'], 'clm_' . $error->error_code(), $name);
					self::assertSame($refusal['message'], $error->getMessage(), $name);
				}
			}
		}
		// A wrong code gets the same answer: nothing about the code is told.
		try {
			Mobile::pair(
				$this->pairingInput($this->token('web-old-browser-unknown'), 'web'),
				$this->webPairRequest('https://example.test', null)
			);
			self::fail('Web pairing without fetch metadata was accepted for an unknown code.');
		} catch (Domain_Error $error) {
			self::assertSame($refusal['message'], $error->getMessage());
		}

		self::assertNull($this->protocolDb->grant['consumed_at']);
		self::assertSame(0, $this->protocolDb->deviceInsertCount);

		$credentials = Mobile::pair(
			$this->pairingInput($pairingCode, 'web'),
			$this->webPairRequest('https://example.test', 'same-origin')
		);
		self::assertSame(array('session:self', 'assignments:self'), $credentials['scopes']);
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);
	}

	/** A grant cannot change client class, and rejection leaves it usable by its intended client. */
	public function test_pairing_grant_platform_mismatch_does_not_consume_android_grant(): void {
		$pairingCode = $this->token('android-client-bound-pairing');
		$this->seedPairingGrant($pairingCode, 'android', 'schedule:read assignments:self');

		try {
			Mobile::pair(
				$this->pairingInput($pairingCode, 'web'),
				$this->webPairRequest('https://example.test', 'same-origin')
			);
			self::fail('An Android pairing grant was accepted by the web client.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_pairing', $error->error_code());
		}

		self::assertNull($this->protocolDb->grant['consumed_at']);
		self::assertSame(0, $this->protocolDb->deviceInsertCount);

		$credentials = Mobile::pair($this->pairingInput($pairingCode, 'android'));

		self::assertSame(array('schedule:read', 'assignments:self'), $credentials['scopes']);
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);
		self::assertSame('android', $this->protocolDb->lastDeviceInsert['platform']);
	}

	/** A valid browser exchange consumes its grant and persists an explicitly web-bound device. */
	public function test_valid_web_pairing_succeeds_and_stores_web_platform(): void {
		$pairingCode = $this->token('valid-web-pairing');
		$this->seedPairingGrant($pairingCode, 'web', 'session:self assignments:self');

		$credentials = Mobile::pair(
			$this->pairingInput($pairingCode, 'web'),
			$this->webPairRequest('https://example.test', 'same-origin')
		);

		self::assertSame('participant', $credentials['mode']);
		self::assertSame(array('session:self', 'assignments:self'), $credentials['scopes']);
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);
		self::assertSame($credentials['deviceId'], $this->protocolDb->grant['consumed_by_device_id']);
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
		self::assertSame('web', $this->protocolDb->lastDeviceInsert['platform']);
		self::assertSame('session:self assignments:self', $this->protocolDb->lastDeviceInsert['scopes']);
	}

	/** New iPhone/iPad web-app codes are 12 Crockford base32 characters; Android codes stay 43-character secrets. */
	public function test_web_codes_are_twelve_crockford_characters_and_android_codes_stay_long(): void {
		$this->authorizePairingAdministrator();
		$seen = array();
		foreach (
			array(
				array( 'mode' => 'participant', 'participantId' => 'participant-1', 'clientType' => 'web' ),
				array( 'mode' => 'admin', 'clientType' => 'web' ),
			) as $input
		) {
			for ( $i = 0; $i < 40; ++$i ) {
				$pairing = Mobile::create_pairing( $input );
				$code    = (string) $pairing['pairingCode'];
				self::assertMatchesRegularExpression( '/^[0-9A-HJKMNP-TV-Z]{12}$/', $code );
				self::assertSame( $code, json_decode( (string) $pairing['pairingPayload'], true, 16, JSON_THROW_ON_ERROR )['pairingCode'] );
				self::assertSame( Crypto::token_hash( $code, 'mobile.pairing' ), $this->protocolDb->grant['token_hash'] );
				self::assertNull( $pairing['pairingQrSvgDataUri'] );
				$seen[ $code ] = true;
			}
		}
		self::assertCount( 80, $seen, 'Each web code is drawn afresh.' );
		$letters = implode( '', array_keys( $seen ) );
		self::assertDoesNotMatchRegularExpression( '/[ILOU]/', $letters );

		$android = Mobile::create_pairing( array( 'mode' => 'participant', 'participantId' => 'participant-1' ) );
		self::assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', (string) $android['pairingCode'] );
		self::assertIsString( $android['pairingQrSvgDataUri'] );
		$androidAdmin = Mobile::create_pairing( array( 'mode' => 'admin', 'clientType' => 'android' ) );
		self::assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', (string) $androidAdmin['pairingCode'] );

		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( "WEB_CODE_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'", $source );
		self::assertStringContainsString( 'self::WEB_CODE_ALPHABET[ random_int( 0, 31 ) ]', $source );
	}

	/** The server reads a code exactly as the shared fixture says, the same way the web app does. */
	public function test_pairing_code_reading_matches_the_shared_web_code_fixture(): void {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-web-pairing-codes-v1.json' ),
			true,
			16,
			JSON_THROW_ON_ERROR
		);
		$read    = new ReflectionMethod( Mobile::class, 'pairing_code_or_null' );
		self::assertGreaterThan( 15, count( $fixture['cases'] ) );
		foreach ( $fixture['cases'] as $case ) {
			self::assertSame( $case['canonical'], $read->invoke( null, $case['input'] ), $case['name'] );
		}
		self::assertNull( $read->invoke( null, null ) );
		self::assertNull( $read->invoke( null, 123456789012 ) );
		self::assertNull( $read->invoke( null, str_repeat( ' ', 60 ) . 'H0K1M2P3Q4R5' ), 'Over 64 bytes is refused before it is read.' );
		self::assertNull( $read->invoke( null, "H0K1\xFFM2P3Q4R5" ), 'Text that is not UTF-8 is refused.' );
	}

	/** A short web code pairs however it is typed: any case, with spaces or dashes, and with O, I or L look-alikes. */
	public function test_short_web_code_pairs_however_it_is_typed(): void {
		foreach (
			array(
				'h0k1m2p3q4r5',
				'H0K1-M2P3-Q4R5',
				'H0K1 M2P3 Q4R5',
				' hok1-m2p3-q4r5 ',
				'H0KI-M2P3-Q4R5',
				'h0kl m2p3 q4r5',
				"H0K1\u{2011}M2P3\u{2011}Q4R5",
			) as $typed
		) {
			$this->seedPairingGrant( 'H0K1M2P3Q4R5', 'web', 'session:self assignments:self' );
			$before      = $this->protocolDb->deviceInsertCount;
			$credentials = Mobile::pair(
				$this->pairingInput( $typed, 'web' ),
				$this->webPairRequest( 'https://example.test', 'same-origin' )
			);
			self::assertSame( 'participant', $credentials['mode'], $typed );
			self::assertNotEmpty( $this->protocolDb->grant['consumed_at'], $typed );
			self::assertSame( $before + 1, $this->protocolDb->deviceInsertCount, $typed );
		}
	}

	/** A created web code pairs end to end when typed in lower case with dashes, as an administrator. */
	public function test_created_web_administrator_code_pairs_typed_in_lower_case_with_dashes(): void {
		$this->authorizePairingAdministrator();
		$web   = Mobile::create_pairing( array( 'mode' => 'admin', 'clientType' => 'web' ) );
		$code  = (string) $web['pairingCode'];
		$typed = strtolower( implode( '-', str_split( $code, 4 ) ) );

		$credentials = Mobile::pair(
			$this->pairingInput( $typed, 'web', 'admin' ),
			$this->webPairRequest( 'https://example.test', 'same-origin' )
		);

		self::assertSame( 'admin', $credentials['mode'] );
		self::assertSame( $web['scopes'], $credentials['scopes'] );
		self::assertNotEmpty( $this->protocolDb->grant['consumed_at'] );
	}

	/** Badly shaped and wrong short codes get the generic refusal, fill the one source allowance, and a real code still pairs. */
	public function test_wrong_short_codes_are_generic_refusals_that_count_against_the_failure_budget(): void {
		$this->seedPairingGrant( 'H0K1M2P3Q4R5', 'web', 'session:self assignments:self' );
		$guesses = array( 'H0K1M2P3Q4RU', 'H0K1M2P3Q4R', 'H0K1M2P3Q4R5S', 'H0K1_M2P3_Q4R5', '' );
		for ( $i = count( $guesses ); $i < 25; ++$i ) {
			$guesses[] = sprintf( 'ZZZZ-%04d-ZZZZ', $i );
		}
		foreach ( $guesses as $attempt => $guess ) {
			try {
				Mobile::pair(
					$this->pairingInput( $guess, 'web' ),
					$this->webPairRequest( 'https://example.test', 'same-origin' )
				);
				self::fail( 'A wrong short code was accepted.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( $attempt < 20 ? 'invalid_pairing' : 'rate_limited', $error->error_code(), (string) $attempt );
				self::assertSame( $attempt < 20 ? 401 : 429, $error->status() );
			}
		}
		self::assertNull( $this->protocolDb->grant['consumed_at'] );
		self::assertSame( 0, $this->protocolDb->deviceInsertCount );
		self::assertSame(
			array( 'mobile.pairing.failed', 'mobile.pairing.throttled' ),
			array_column( $this->protocolDb->auditInserts, 'action_name' )
		);

		// The allowance is full, yet the real code, typed loosely, still pairs (shared hall wifi).
		$credentials = Mobile::pair(
			$this->pairingInput( 'h0k1-m2p3-q4r5', 'web' ),
			$this->webPairRequest( 'https://example.test', 'same-origin' )
		);
		self::assertSame( 'participant', $credentials['mode'] );
		self::assertSame( 1, $this->protocolDb->deviceInsertCount );
	}

	/** Past the full allowance, a source gets only a bounded number of short-code checks, then even the real short code waits. */
	public function test_short_code_checks_past_the_full_allowance_have_their_own_ceiling(): void {
		$this->seedPairingGrant( 'H0K1M2P3Q4R5', 'web', 'session:self assignments:self' );
		for ( $attempt = 0; $attempt < 220; ++$attempt ) {
			try {
				Mobile::pair(
					$this->pairingInput( sprintf( 'ZZZZ-%04d-ZZZZ', $attempt ), 'web' ),
					$this->webPairRequest( 'https://example.test', 'same-origin' )
				);
				self::fail( 'A wrong short code was accepted.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( $attempt < 20 ? 'invalid_pairing' : 'rate_limited', $error->error_code(), (string) $attempt );
			}
		}
		self::assertSame( 2, count( $this->protocolDb->auditInserts ) );

		// 200 short-code checks past the allowance are used up, so the real
		// short code is refused like a guess and stays unused.
		try {
			Mobile::pair(
				$this->pairingInput( 'H0K1-M2P3-Q4R5', 'web' ),
				$this->webPairRequest( 'https://example.test', 'same-origin' )
			);
			self::fail( 'A short code was checked past both ceilings.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'rate_limited', $error->error_code() );
			self::assertSame( 429, $error->status() );
		}
		self::assertNull( $this->protocolDb->grant['consumed_at'] );
		self::assertSame( 0, $this->protocolDb->deviceInsertCount );
	}

	/** A short web code sent by an Android client is refused without using it up. */
	public function test_short_web_code_sent_as_android_is_refused_without_being_consumed(): void {
		$this->seedPairingGrant( 'H0K1M2P3Q4R5', 'web', 'session:self assignments:self' );
		try {
			Mobile::pair( $this->pairingInput( 'H0K1M2P3Q4R5', 'android' ) );
			self::fail( 'A web code was accepted by an Android client.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'invalid_pairing', $error->error_code() );
			self::assertSame( 401, $error->status() );
		}
		self::assertNull( $this->protocolDb->grant['consumed_at'] );
		self::assertSame( 0, $this->protocolDb->deviceInsertCount );

		Mobile::pair(
			$this->pairingInput( 'H0K1M2P3Q4R5', 'web' ),
			$this->webPairRequest( 'https://example.test', 'same-origin' )
		);
		self::assertNotEmpty( $this->protocolDb->grant['consumed_at'] );
	}

	/** A 43-character web code made before plugin 0.1.221 still pairs, exactly as it was shown. */
	public function test_long_web_codes_made_before_short_codes_still_pair(): void {
		$pairingCode = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789-_AbCdE';
		self::assertSame( 43, strlen( $pairingCode ) );
		$this->seedPairingGrant( $pairingCode, 'web', 'session:self assignments:self' );

		foreach ( array( strtolower( $pairingCode ), strtoupper( $pairingCode ), str_replace( '-', '', $pairingCode ) ) as $altered ) {
			try {
				Mobile::pair(
					$this->pairingInput( $altered, 'web' ),
					$this->webPairRequest( 'https://example.test', 'same-origin' )
				);
				self::fail( 'An older code was read loosely.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'invalid_pairing', $error->error_code() );
			}
		}
		self::assertNull( $this->protocolDb->grant['consumed_at'] );

		$credentials = Mobile::pair(
			$this->pairingInput( ' ' . implode( ' ', str_split( $pairingCode, 4 ) ) . ' ', 'web' ),
			$this->webPairRequest( 'https://example.test', 'same-origin' )
		);
		self::assertSame( 'participant', $credentials['mode'] );
		self::assertNotEmpty( $this->protocolDb->grant['consumed_at'] );
	}

	/** A fresh code whose hash is already stored is replaced, and only the stored code is returned. */
	public function test_a_web_code_that_clashes_on_insert_is_replaced_before_it_is_returned(): void {
		$this->authorizePairingAdministrator();
		$this->protocolDb->duplicateGrantInserts = 2;

		$pairing = Mobile::create_pairing( array( 'mode' => 'admin', 'clientType' => 'web' ) );
		$code    = (string) $pairing['pairingCode'];
		$stored  = Crypto::token_hash( $code, 'mobile.pairing' );

		self::assertCount( 3, $this->protocolDb->grantInsertHashes );
		self::assertCount( 3, array_unique( $this->protocolDb->grantInsertHashes ) );
		self::assertSame( $stored, $this->protocolDb->grantInsertHashes[2] );
		self::assertNotContains( $stored, array_slice( $this->protocolDb->grantInsertHashes, 0, 2 ) );
		self::assertSame( $stored, $this->protocolDb->grant['token_hash'] );
		self::assertSame( $code, json_decode( (string) $pairing['pairingPayload'], true, 16, JSON_THROW_ON_ERROR )['pairingCode'] );
		self::assertMatchesRegularExpression( '/^[0-9A-HJKMNP-TV-Z]{12}$/', $code );

		Mobile::pair(
			$this->pairingInput( $code, 'web', 'admin' ),
			$this->webPairRequest( 'https://example.test', 'same-origin' )
		);
		self::assertNotEmpty( $this->protocolDb->grant['consumed_at'] );
	}

	/** Clashes that keep happening stop after five tries with the existing conflict refusal. */
	public function test_repeated_code_clashes_stop_after_five_tries(): void {
		$this->authorizePairingAdministrator();
		$this->protocolDb->duplicateGrantInserts = 9;
		$this->protocolDb->grant                 = null;

		try {
			Mobile::create_pairing( array( 'mode' => 'participant', 'participantId' => 'participant-1', 'clientType' => 'web' ) );
			self::fail( 'A code was returned although it was never stored.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'slot_conflict', $error->error_code() );
			self::assertSame( 409, $error->status() );
		}
		self::assertCount( 5, $this->protocolDb->grantInsertHashes );
		self::assertNull( $this->protocolDb->grant );
	}

	/** Android grants are equally bound to their participant identity and exact scopes. */
	public function test_android_pairing_rejects_every_tampered_contract_without_consuming_the_grant(): void {
		foreach (
			array(
				array( 'scopes' => 'schedule:read' ),
				array( 'scopes' => 'schedule:read assignments:self assignments:self' ),
				array( 'scopes' => 'session:self assignments:self' ),
				array( 'scopes' => 'schedule:read assignments:self', 'mode' => 'unknown' ),
				array( 'scopes' => 'schedule:read assignments:self', 'client_type' => 'web' ),
				array( 'scopes' => 'schedule:read assignments:self', 'participant_id' => null ),
				array( 'scopes' => 'schedule:read assignments:self', 'wp_user_id' => 17 ),
				array( 'scopes' => 'schedule:read assignments:self', 'created_by' => 0 ),
				array( 'scopes' => 'schedule:read assignments:self', 'issuer_session_hash' => null ),
			) as $index => $variant
		) {
			$pairing_code = $this->token( 'tampered-android-contract-' . $index );
			$this->seedPairingGrant( $pairing_code, 'android', $variant['scopes'] );
			foreach ( $variant as $key => $value ) {
				if ( 'scopes' !== $key ) {
					$this->protocolDb->grant[ $key ] = $value;
				}
			}

			try {
				Mobile::pair( $this->pairingInput( $pairing_code, 'android' ) );
				self::fail( 'An Android grant with a tampered contract was consumed.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'invalid_pairing', $error->error_code() );
				self::assertSame( 401, $error->status() );
			}

			self::assertNull( $this->protocolDb->grant['consumed_at'] );
			self::assertSame( 0, $this->protocolDb->deviceInsertCount );
		}
	}

	/** The supported Android administrator combination survives the same strict contract. */
	public function test_valid_android_administrator_pairing_consumes_its_bound_grant(): void {
		$this->authorizePairingAdministrator();
		$pairing = Mobile::create_pairing(
			array(
				'mode'       => 'admin',
				'clientType' => 'android',
			)
		);

		$credentials = Mobile::pair(
			$this->pairingInput( (string) $pairing['pairingCode'], 'android', 'admin' )
		);

		self::assertSame( 'admin', $credentials['mode'] );
		self::assertSame( $pairing['scopes'], $credentials['scopes'] );
		self::assertSame( 'android', $this->protocolDb->grant['client_type'] );
		self::assertNotEmpty( $this->protocolDb->grant['consumed_at'] );
		self::assertSame( 17, $this->protocolDb->lastDeviceInsert['wp_user_id'] );
		self::assertNull( $this->protocolDb->lastDeviceInsert['participant_id'] );
		self::assertNotContains( 'assignments:self', $credentials['scopes'] );
	}

	/** A linked administrator pairing carries both identities and the self-assignment scope. */
	public function test_linked_android_administrator_pairing_carries_the_participant_identity(): void {
		$this->authorizePairingAdministrator();
		$this->protocolDb->userLink = $this->activeUserLink( 17, 'participant-1', 1 );

		$pairing = Mobile::create_pairing(
			array(
				'mode'       => 'admin',
				'clientType' => 'android',
			)
		);

		self::assertContains( 'assignments:self', $pairing['scopes'] );
		self::assertSame( 'participant-1', $this->protocolDb->grant['participant_id'] );
		self::assertSame( 17, $this->protocolDb->grant['wp_user_id'] );

		$credentials = Mobile::pair(
			$this->pairingInput( (string) $pairing['pairingCode'], 'android', 'admin' )
		);

		self::assertSame( 'admin', $credentials['mode'] );
		self::assertSame( 'participant-1', $this->protocolDb->lastDeviceInsert['participant_id'] );
		self::assertSame( 17, $this->protocolDb->lastDeviceInsert['wp_user_id'] );
		self::assertContains( 'assignments:self', $credentials['scopes'] );
	}

	/** Relinking fails closed for both unconsumed grants and already connected devices. */
	public function test_link_change_invalidates_linked_admin_grants_and_devices(): void {
		$this->authorizePairingAdministrator();
		$this->protocolDb->userLink = $this->activeUserLink( 17, 'participant-1', 1 );
		$pairing = Mobile::create_pairing(
			array(
				'mode'       => 'admin',
				'clientType' => 'android',
			)
		);

		$this->protocolDb->userLink = $this->activeUserLink( 17, 'participant-2', 1 );
		try {
			Mobile::pair(
				$this->pairingInput( (string) $pairing['pairingCode'], 'android', 'admin' )
			);
			self::fail( 'A grant issued for the previous participant link was consumed.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'pairing_target_inactive', $error->error_code() );
		}
		self::assertNull( $this->protocolDb->grant['consumed_at'] );
		self::assertSame( 0, $this->protocolDb->deviceInsertCount );

		$fingerprint = $this->establishPairingIssuerSession();
		$this->protocolDb->device['mode']                = 'admin';
		$this->protocolDb->device['participant_id']      = 'participant-1';
		$this->protocolDb->device['wp_user_id']          = 17;
		$this->protocolDb->device['created_by']          = 17;
		$this->protocolDb->device['scopes']              = 'schedule:read assignments:self schedule:candidates schedule:swap';
		$this->protocolDb->device['issuer_session_hash'] = $fingerprint;

		$result = ( Mobile::permission( 'schedule:read' ) )(
			$this->signedRequest(
				'GET',
				'/clm-mobile/v1/schedule',
				$this->accessToken,
				'nonce_admin_link_changed_01'
			)
		);
		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'clm_mobile_auth_failed', $result->get_error_code() );
	}

	/** Web credentials can use lifecycle routes but cannot inherit the full schedule projection. */
	public function test_web_session_scope_authorizes_lifecycle_and_read_only_schedule_routes(): void {
		$this->protocolDb->device['platform'] = 'web';
		$this->protocolDb->device['scopes'] = 'session:self assignments:self';

		Mobile_Routes::routes();
		$registered = array();
		foreach ($GLOBALS['clm_test_registered_rest_routes'] as $route) {
			if ('clm-mobile/v1' === $route['namespace']) {
				$registered[$route['route']] = $route['args'];
			}
		}
		self::assertArrayHasKey('/me', $registered);
		self::assertArrayHasKey('/schedule', $registered);

		$mePermission = $registered['/me']['permission_callback'];
		$schedulePermission = $registered['/schedule']['permission_callback'];
		self::assertIsCallable($mePermission);
		self::assertIsCallable($schedulePermission);
		self::assertTrue(
			$mePermission(
				$this->webSignedRequest(
					'GET',
					'/clm-mobile/v1/me',
					$this->accessToken,
					'nonce_web_session_000001'
				)
			)
		);

		// Since plugin 0.1.221 the participant web app reads the read-only
		// schedule under its session:self login; Mobile::schedule_response()
		// then allows only a participant web device with exactly that scope set.
		self::assertTrue(
			$schedulePermission(
				$this->webSignedRequest(
					'GET',
					'/clm-mobile/v1/schedule',
					$this->accessToken,
					'nonce_web_schedule_00001'
				)
			)
		);
	}

	/** GET /schedule lists schedule:read first, then session:self, with no new scope. */
	public function test_schedule_route_accepts_schedule_read_first_then_session_self(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertSame( 1, preg_match( "/self::mobile_route\\(\\s*'\\/schedule',\\s*'GET',\\s*(.+?),\\n/s", $routes, $match ) );
		self::assertSame( "array( 'schedule:read', 'session:self' )", $match[1] );
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertSame( 1, preg_match( '/public static function schedule_response\\(.*?\\n\\t}\\n/s', $mobile, $body ) );
		// The guard runs before any schedule query.
		self::assertLessThan(
			strpos( $body[0], 'self::schedule( $from_input, $to_input, $classrooms, $slips, $meetings, $drafts )' ),
			strpos( $body[0], 'self::device_may_read_schedule( self::require_device() )' )
		);
	}

	/**
	 * A participant web device gets exactly the Android participant answer;
	 * territory-only Group Overseer devices are refused before any read.
	 */
	public function test_schedule_response_gives_web_participants_the_android_participant_view_only(): void {
		$device_property  = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device  = $device_property->getValue();
		$previous_wpdb    = $GLOBALS['wpdb'];
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$GLOBALS['clm_test_congregation_profile'] = array( 'congregationName' => 'Riverside Congregation' );
		Congregation_Profile::reset();
		$answer = static function ( array $device ): array {
			$db                 = new MobileReadSafetyWpdb();
			$db->partRows       = array(
				array(
					'id'                  => 'part-1',
					'meeting_week_id'     => 'week-1',
					'section'             => 'treasures',
					'part_number'         => 3,
					'title'               => 'Bible Reading',
					'duration'            => 4,
					'part_type'           => 'bibleReading',
					'requires_assistant'  => 0,
					'delegated'           => 0,
					'song_number'         => null,
					'start_time_override' => null,
				),
			);
			$db->assignmentRows = array(
				array(
					'id'              => 'assignment-1',
					'meeting_part_id' => 'part-1',
					'participant_id'  => 'participant-1',
					'role'            => 'student',
					'created_at'      => '2030-01-01 00:00:00',
					'first_name'      => 'Example',
					'last_name'       => 'Participant',
				),
			);
			$GLOBALS['wpdb'] = $db;
			( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, $device );
			Support_Digests::reset_operational_week_cache();
			return Mobile::schedule_response( '2030-01-01', '2030-01-31' );
		};
		$participant = array(
			'id'             => 'device-participant',
			'mode'           => 'participant',
			'participant_id' => 'participant-1',
		);

		try {
			$android = $answer( $participant + array( 'platform' => 'android', 'scopes' => 'schedule:read assignments:self' ) );
			$web     = $answer( $participant + array( 'platform' => 'web', 'scopes' => 'session:self assignments:self' ) );
			self::assertSame( $android, $web );
			self::assertArrayNotHasKey( 'publisherNotices', $web );
			self::assertFalse( $web['canManagePublicTalks'] );
			self::assertCount( 1, $web['weeks'] );
			self::assertTrue( $web['weeks'][0]['readOnly'] );
			self::assertSame( 'device_read_only', $web['weeks'][0]['actionReasonCode'] );
			self::assertNull( $web['weeks'][0]['supportCopy'] ?? null );
			self::assertSame( 'participant-1', $web['weeks'][0]['parts'][0]['assignments'][0]['participantId'] );

			$territory_scopes = 'session:self territories:cards:read territories:request territories:complete field-service:read field-service:write';
			$refused          = array(
				'territory android'  => array( 'mode' => 'admin', 'platform' => 'android', 'scopes' => $territory_scopes ),
				'territory web'      => array( 'mode' => 'admin', 'platform' => 'web', 'scopes' => $territory_scopes ),
				'android session'    => array( 'mode' => 'participant', 'platform' => 'android', 'scopes' => 'session:self assignments:self' ),
				'web extra scope'    => array( 'mode' => 'participant', 'platform' => 'web', 'scopes' => 'session:self assignments:self territories:request' ),
				'web admin session'  => array( 'mode' => 'admin', 'platform' => 'web', 'scopes' => 'session:self assignments:self' ),
			);
			foreach ( $refused as $label => $device ) {
				$db              = new MobileReadSafetyWpdb();
				$GLOBALS['wpdb'] = $db;
				$device_property->setValue( null, array( 'id' => 'device-' . $label, 'participant_id' => null ) + $device );
				try {
					Mobile::schedule_response( '2030-01-01', '2030-01-31' );
					self::fail( "$label must not read the schedule." );
				} catch ( Domain_Error $error ) {
					self::assertSame( 403, $error->status(), $label );
					self::assertSame( 'mobile_scope_forbidden', $error->error_code(), $label );
				}
				self::assertSame( array(), $db->reads, "$label must not run a schedule query." );
			}
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
		}
	}

	/** An administrator phone keeps its notices and manager fields on GET /schedule. */
	public function test_schedule_response_keeps_administrator_notices_and_manager_fields(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$previous_wpdb   = $GLOBALS['wpdb'];
		$previous_user   = $GLOBALS['clm_test_users'][17];
		$group_cache     = new ReflectionProperty( Access::class, 'group_cache' );
		$previous_groups = $group_cache->getValue();
		$groups          = $previous_groups;
		$groups[17]      = array( 1 );

		$device_property->setValue(
			null,
			array(
				'id'       => 'device-admin-schedule',
				'mode'     => 'admin',
				'platform' => 'android',
				'scopes'   => 'schedule:read public-talks:candidates public-talks:swap',
			)
		);
		$group_cache->setValue( null, $groups );
		$GLOBALS['wpdb']               = new MobileReadSafetyWpdb();
		$GLOBALS['clm_test_users'][17] = new WP_User(
			17,
			array(),
			array( Capabilities::MANAGE_PUBLIC_TALKS => true )
		);

		try {
			$schedule = Mobile::schedule_response( '2030-01-01', '2030-01-31' );
			self::assertTrue( $schedule['canManagePublicTalks'] );
			self::assertArrayHasKey( 'publisherNotices', $schedule );
		} finally {
			$device_property->setValue( null, $previous_device );
			$group_cache->setValue( null, $previous_groups );
			$GLOBALS['clm_test_users'][17] = $previous_user;
			$GLOBALS['wpdb']               = $previous_wpdb;
		}
	}

	/**
	 * GET /schedule carries the public special events for every device, and
	 * canManageSpecialEvents only for a Coordinator's administrator phone
	 * (since plugin 0.1.234).
	 */
	public function test_schedule_response_carries_special_events_and_the_coordinator_flag_per_role(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$previous_wpdb   = $GLOBALS['wpdb'];
		$previous_user   = $GLOBALS['clm_test_users'][17];
		$group_cache     = new ReflectionProperty( Access::class, 'group_cache' );
		$previous_groups = $group_cache->getValue();
		$groups          = $previous_groups;
		$groups[17]      = array( 1 );
		$event           = array(
			'id'         => 'event-memorial',
			'type'       => 'memorial',
			'label'      => 'Memorial',
			'start_date' => '2030-01-15',
			'end_date'   => '2030-01-15',
			'notes'      => 'Private note',
		);
		$admin           = array(
			'id'       => 'device-admin-special-events',
			'mode'     => 'admin',
			'platform' => 'android',
			'scopes'   => 'schedule:read',
		);
		$participant     = array(
			'id'             => 'device-participant-special-events',
			'mode'           => 'participant',
			'platform'       => 'android',
			'participant_id' => 'participant-1',
			'scopes'         => 'schedule:read assignments:self',
		);
		$cases           = array(
			'coordinator'          => array( $admin, Capabilities::ROLE_COORDINATOR, true ),
			'secretary'            => array( $admin, Capabilities::ROLE_SECRETARY, false ),
			'service overseer'     => array( $admin, Capabilities::ROLE_SERVICE_OVERSEER, false ),
			'coordinator as publisher' => array( $participant, Capabilities::ROLE_COORDINATOR, false ),
		);
		$group_cache->setValue( null, $groups );

		try {
			foreach ( $cases as $label => [ $device, $role, $can_manage ] ) {
				$caps = array_fill_keys( Capabilities::all(), false );
				foreach ( Capabilities::role_defaults( $role ) as $capability ) {
					$caps[ $capability ] = true;
				}
				$GLOBALS['clm_test_users'][17] = new WP_User( 17, array( $role ), $caps );
				$db                            = new MobileReadSafetyWpdb();
				$db->specialEventRows          = array( $event );
				$GLOBALS['wpdb']               = $db;
				$device_property->setValue( null, $device );
				Support_Digests::reset_operational_week_cache();

				$schedule = Mobile::schedule_response( '2030-01-01', '2030-01-31' );

				self::assertSame( $can_manage, $schedule['canManageSpecialEvents'], $label );
				self::assertSame(
					array(
						array(
							'id'        => 'event-memorial',
							'type'      => 'memorial',
							'label'     => 'Memorial',
							'startDate' => '2030-01-15',
							'endDate'   => '2030-01-15',
							'cancelsMidweek' => false,
							'cancelsWeekend' => false,
						),
					),
					$schedule['specialEvents'],
					$label
				);
			}
		} finally {
			$device_property->setValue( null, $previous_device );
			$group_cache->setValue( null, $previous_groups );
			$GLOBALS['clm_test_users'][17] = $previous_user;
			$GLOBALS['wpdb']               = $previous_wpdb;
			Support_Digests::reset_operational_week_cache();
		}
	}

	/**
	 * GET /assignments carries the upcoming special events and reads them
	 * once: the schedule it is built from does not read them again.
	 */
	public function test_self_assignments_reads_special_events_once(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$previous_wpdb   = $GLOBALS['wpdb'];
		$db              = new MobileReadSafetyWpdb();
		$db->weekRows    = array();
		$db->specialEventRows = array(
			array(
				'id'         => 'event-branch',
				'type'       => 'branch-visit',
				'label'      => 'Special branch visit streaming',
				'start_date' => '2030-01-20',
				'end_date'   => '2030-01-20',
				'notes'      => 'Private note',
			),
		);
		$GLOBALS['wpdb'] = $db;
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-self-special-events',
				'participant_id' => 'participant-1',
				'mode'           => 'participant',
				'scopes'         => 'schedule:read assignments:self',
			)
		);

		try {
			$self = Mobile::self_assignments( '2030-01-01', '2030-01-31' );
			self::assertSame( array( 'event-branch' ), array_column( $self['specialEvents'], 'id' ) );
			self::assertArrayNotHasKey( 'notes', $self['specialEvents'][0] );
			self::assertArrayNotHasKey( 'canManageSpecialEvents', $self );
			self::assertSame( 1, count( array_keys( $db->reads, 'special_events', true ) ) );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb'] = $previous_wpdb;
		}
	}

	public function test_territory_only_group_overseer_device_supports_lifecycle_but_rechecks_exact_role_and_groups(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_GROUP_OVERSEER, array(7), array(7, 8));
		$this->protocolDb->userLink = $this->activeUserLink(17, 'participant-1', 7);
		$fingerprint = $this->establishPairingIssuerSession();
		$this->protocolDb->device['mode'] = 'admin';
		$this->protocolDb->device['participant_id'] = null;
		$this->protocolDb->device['wp_user_id'] = 17;
		$this->protocolDb->device['created_by'] = 17;
		$this->protocolDb->device['scopes'] = 'session:self territories:cards:read territories:request territories:complete field-service:read field-service:write';
		$this->protocolDb->device['issuer_session_hash'] = $fingerprint;

		self::assertTrue(
			(Mobile::permission('session:self'))(
				$this->signedRequest(
					'GET',
					'/clm-mobile/v1/me',
					$this->accessToken,
					'nonce_territory_me_00001'
				)
			)
		);
		wp_set_current_user(17);
		self::assertTrue(
			(Mobile::permission('territories:cards:read'))(
				$this->signedRequest(
					'GET',
					'/clm-mobile/v1/territory-cards',
					$this->accessToken,
					'nonce_territory_list_001'
				)
			)
		);
		wp_set_current_user(17);
		$deniedSchedule = (Mobile::permission('schedule:read'))(
			$this->signedRequest(
				'GET',
				'/clm-mobile/v1/schedule',
				$this->accessToken,
				'nonce_territory_sched_01'
			)
		);
		self::assertInstanceOf(WP_Error::class, $deniedSchedule);
		self::assertSame('clm_mobile_scope_forbidden', $deniedSchedule->get_error_code());
		// The route also accepts session:self (for the participant web app), so
		// the permission passes on that scope and the handler refuses instead.
		wp_set_current_user(17);
		self::assertTrue(
			(Mobile::permission(array('schedule:read', 'session:self')))(
				$this->signedRequest(
					'GET',
					'/clm-mobile/v1/schedule',
					$this->accessToken,
					'nonce_territory_sched_02'
				)
			)
		);
		try {
			Mobile::schedule_response('2030-01-01', '2030-01-31');
			self::fail('A territory-only device must not read the schedule.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
			self::assertSame('mobile_scope_forbidden', $error->error_code());
		}

		$GLOBALS['clm_test_users'][17] = new WP_User(
			17,
			array(Capabilities::ROLE_SECRETARY),
			$this->exactRoleCaps(Capabilities::secretary_defaults())
		);
		wp_set_current_user(17);
		$revoked = (Mobile::permission('territories:cards:read'))(
			$this->signedRequest(
				'GET',
				'/clm-mobile/v1/territory-cards',
				$this->accessToken,
				'nonce_territory_list_002'
			)
		);
		self::assertInstanceOf(WP_Error::class, $revoked);
		self::assertSame('clm_mobile_auth_failed', $revoked->get_error_code());
		self::assertContains(17, $GLOBALS['clm_test_clean_user_cache_calls']);
	}

	public function test_territory_card_routes_expose_reads_and_a_narrow_complete_action(): void {
		Mobile_Routes::routes();
		$territoryRoutes = array_values(
			array_filter(
				$GLOBALS['clm_test_registered_rest_routes'],
				static fn(array $route): bool => 'clm-mobile/v1' === $route['namespace']
					&& str_starts_with($route['route'], '/territory-cards')
			)
		);

		self::assertSame(
			array(
				'/territory-cards',
				'/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})',
				'/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})/preview',
				'/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})/complete',
			),
			array_column($territoryRoutes, 'route')
		);
		$methods = array_combine(
			array_column($territoryRoutes, 'route'),
			array_map(static fn(array $route): string => $route['args']['methods'], $territoryRoutes)
		);
		self::assertSame('GET', $methods['/territory-cards']);
		self::assertSame('GET', $methods['/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})']);
		self::assertSame('GET', $methods['/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})/preview']);
		self::assertSame('POST', $methods['/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})/complete']);
		foreach ($territoryRoutes as $route) {
			self::assertIsCallable($route['args']['permission_callback']);
			self::assertIsCallable($route['args']['callback']);
		}
	}

	public function test_attendance_graph_routes_are_signed_reads_under_the_existing_attendance_scope(): void {
		Mobile_Routes::routes();
		$attendanceRoutes = array_values(
			array_filter(
				$GLOBALS['clm_test_registered_rest_routes'],
				static fn(array $route): bool => 'clm-mobile/v1' === $route['namespace']
					&& str_starts_with($route['route'], '/attendance')
			)
		);

		self::assertSame(
			array('/attendance GET', '/attendance PUT', '/attendance/memorial GET', '/attendance/memorial PUT', '/attendance/service-year GET', '/attendance/recent GET'),
			array_map(static fn(array $route): string => $route['route'] . ' ' . $route['args']['methods'], $attendanceRoutes)
		);
		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Mobile_Routes.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		self::assertMatchesRegularExpression("#'/attendance/service-year',\\s*'GET',\\s*array\\(\\s*'schedule:read',\\s*'session:self'\\s*\\),#", $source);
		self::assertMatchesRegularExpression("#'/attendance/recent',\\s*'GET',\\s*array\\(\\s*'schedule:read',\\s*'session:self'\\s*\\),#", $source);
		self::assertSame(2, preg_match_all("#'/attendance/memorial',\\s*'(?:GET|PUT)',\\s*array\\(\\s*'schedule:read',\\s*'session:self'\\s*\\),#", $source));
		self::assertStringContainsString("Mobile::attendance_service_year( \$request->get_param( 'serviceYear' ) )", $source);
		self::assertStringContainsString('Controller::run( static fn(): array => Mobile::attendance_recent() )', $source);

		// Each answers only a signed phone: without one, the read never starts.
		foreach (array_slice($attendanceRoutes, 4) as $route) {
			self::assertIsCallable($route['args']['permission_callback']);
			$request = new WP_REST_Request('GET', '/clm-mobile/v1' . $route['route']);
			$request->set_query_params(array('serviceYear' => '2027'));
			$answer = $route['args']['callback']($request);
			self::assertInstanceOf(WP_Error::class, $answer, $route['route']);
			self::assertSame('clm_mobile_auth_failed', $answer->get_error_code(), $route['route']);
		}
	}

	public function test_territory_preview_bytes_are_served_once_only_on_the_exact_signed_route(): void {
		$binary = new ReflectionProperty(Mobile::class, 'binary_response');
		$owner = new ReflectionProperty(Mobile::class, 'binary_response_owner');
		$bytes = "\xFF\xD8territory-preview\xFF\xD9";
		$response = new WP_REST_Response(null, 200);
		$binary->setValue(null, $bytes);
		$owner->setValue(null, $response);
		$request = new WP_REST_Request('GET', '/clm-mobile/v1/territory-cards/territory-7/preview');

		ob_start();
		try {
			$served = Mobile::remove_mobile_cors_headers(false, $response, $request, null);
			$output = ob_get_clean();
		} catch (Throwable $error) {
			ob_end_clean();
			$binary->setValue(null, null);
			$owner->setValue(null, null);
			throw $error;
		}

		self::assertTrue($served);
		self::assertSame($bytes, $output);
		self::assertNull($binary->getValue());
		self::assertNull($owner->getValue());

		ob_start();
		self::assertFalse(Mobile::remove_mobile_cors_headers(false, null, $request, null));
		self::assertSame('', ob_get_clean());
	}

	public function test_territory_preview_bytes_are_discarded_when_a_later_filter_replaces_the_authorized_response(): void {
		$binary = new ReflectionProperty(Mobile::class, 'binary_response');
		$owner = new ReflectionProperty(Mobile::class, 'binary_response_owner');
		$bytes = "\xFF\xD8territory-preview\xFF\xD9";
		$authorized = new WP_REST_Response(null, 200);
		$denied = new WP_REST_Response(array('code' => 'forbidden'), 403);
		$binary->setValue(null, $bytes);
		$owner->setValue(null, $authorized);
		$request = new WP_REST_Request('GET', '/clm-mobile/v1/territory-cards/territory-7/preview');

		ob_start();
		self::assertFalse(Mobile::remove_mobile_cors_headers(false, $denied, $request, null));
		self::assertSame('', ob_get_clean());
		self::assertNull($binary->getValue());
		self::assertNull($owner->getValue());
	}

	public function test_territory_preview_head_request_never_echoes_the_pending_jpeg(): void {
		$binary = new ReflectionProperty(Mobile::class, 'binary_response');
		$owner = new ReflectionProperty(Mobile::class, 'binary_response_owner');
		$response = new WP_REST_Response(null, 200);
		$binary->setValue(null, "\xFF\xD8territory-preview\xFF\xD9");
		$owner->setValue(null, $response);
		$request = new WP_REST_Request('HEAD', '/clm-mobile/v1/territory-cards/territory-7/preview');

		ob_start();
		self::assertFalse(Mobile::remove_mobile_cors_headers(false, $response, $request, null));
		self::assertSame('', ob_get_clean());
		self::assertNull($binary->getValue());
		self::assertNull($owner->getValue());
	}

	/** Stored browser devices are revalidated before any scope or replay state is trusted. */
	public function test_authenticated_web_device_rejects_tampered_identity_and_scope_rows(): void {
		$variants = array(
			array('scopes' => 'session:self assignments:self schedule:read'),
			array('scopes' => 'session:self'),
			array('scopes' => 'session:self assignments:self assignments:self'),
			array('mode' => 'admin'),
			array('participant_id' => null),
			array('wp_user_id' => 17),
		);

		foreach ($variants as $index => $variant) {
			$this->protocolDb->device = array_merge(
				$this->protocolDb->device,
				array(
					'platform' => 'web',
					'mode' => 'participant',
					'participant_id' => 'participant-1',
					'wp_user_id' => null,
					'scopes' => 'session:self assignments:self',
				),
				$variant
			);
			$permission = Mobile::permission(
				str_contains((string) $this->protocolDb->device['scopes'], 'schedule:read')
					? 'schedule:read'
					: 'session:self'
			);
			$result = $permission(
				$this->webSignedRequest(
					'GET',
					'/clm-mobile/v1/me',
					$this->accessToken,
					'nonce_web_tamper_' . str_pad((string) $index, 8, '0', STR_PAD_LEFT)
				)
			);

			self::assertInstanceOf(WP_Error::class, $result);
			self::assertSame('clm_mobile_auth_failed', $result->get_error_code());
			self::assertCount(0, $this->protocolDb->nonces);
		}
	}

	/** Every stored client/mode/identity/scope mismatch fails before nonce insertion. */
	public function test_all_stored_device_contract_mutations_fail_before_replay_state_is_written(): void {
		$participant = $this->protocolDb->device;
		$admin       = array_merge(
			$participant,
			array(
				'platform'       => 'android',
				'mode'           => 'admin',
				'participant_id' => null,
				'wp_user_id'     => 17,
				'created_by'     => 17,
				'scopes'         => 'schedule:read',
			)
		);
		$variants    = array(
			array_merge( $participant, array( 'platform' => 'ios' ) ),
			array_merge( $participant, array( 'platform' => 'web' ) ),
			array_merge( $participant, array( 'mode' => 'unknown' ) ),
			array_merge( $participant, array( 'participant_id' => null ) ),
			array_merge( $participant, array( 'participant_id' => 'invalid participant' ) ),
			array_merge( $participant, array( 'wp_user_id' => 17 ) ),
			array_merge( $participant, array( 'created_by' => 0 ) ),
			array_merge( $participant, array( 'issuer_session_hash' => 'invalid' ) ),
			array_merge( $participant, array( 'scopes' => 'schedule:read' ) ),
			array_merge( $participant, array( 'scopes' => 'schedule:read assignments:self assignments:self' ) ),
			array_merge( $participant, array( 'scopes' => 'session:self assignments:self' ) ),
			array_merge( $admin, array( 'platform' => 'web', 'scopes' => 'schedule:read schedule:swap schedule:candidates' ) ),
			array_merge( $admin, array( 'participant_id' => 'participant-1' ) ),
			array_merge( $admin, array( 'wp_user_id' => null ) ),
			array_merge( $admin, array( 'created_by' => 0 ) ),
			array_merge( $admin, array( 'issuer_session_hash' => null ) ),
			array_merge( $admin, array( 'scopes' => 'assignments:self' ) ),
			array_merge( $admin, array( 'scopes' => 'schedule:read schedule:read' ) ),
			array_merge( $admin, array( 'scopes' => 'schedule:read schedule:candidates' ) ),
			array_merge( $admin, array( 'scopes' => 'schedule:read schedule:swap schedule:candidates' ) ),
		);

		foreach ( $variants as $index => $row ) {
			$this->protocolDb->device = $row;
			$request                  = $this->signedRequest(
				'GET',
				'/clm-mobile/v1/schedule',
				$this->accessToken,
				'nonce_device_contract_' . str_pad( (string) $index, 4, '0', STR_PAD_LEFT )
			);
			if ( 'web' === (string) $row['platform'] ) {
				$request->set_header( 'origin', 'https://example.test' );
				$request->set_header( 'sec-fetch-site', 'same-origin' );
			}

			$result = ( Mobile::permission( 'schedule:read' ) )( $request );

			self::assertInstanceOf( WP_Error::class, $result );
			self::assertSame( 'clm_mobile_auth_failed', $result->get_error_code() );
			self::assertCount( 0, $this->protocolDb->nonces );
		}
	}

	/** Browser-origin metadata is enforced again on every signed web request. */
	public function test_authenticated_web_requests_require_same_origin_fetch_metadata(): void {
		$this->protocolDb->device['platform'] = 'web';
		$this->protocolDb->device['scopes'] = 'session:self assignments:self';
		$permission = Mobile::permission('session:self');
		$invalid = array(
			array(null, null),
			array('https://example.test', 'same-site'),
			array('https://other.example', 'same-origin'),
			array('https://example.test:444', 'same-origin'),
			array('https://example.test/path', 'same-origin'),
		);

		foreach ($invalid as $index => [$origin, $fetchSite]) {
			$request = $this->signedRequest(
				'GET',
				'/clm-mobile/v1/me',
				$this->accessToken,
				'nonce_web_origin_' . str_pad((string) $index, 8, '0', STR_PAD_LEFT)
			);
			if (null !== $origin) {
				$request->set_header('origin', $origin);
			}
			if (null !== $fetchSite) {
				$request->set_header('sec-fetch-site', $fetchSite);
			}

			$result = $permission($request);

			self::assertInstanceOf(WP_Error::class, $result);
			self::assertSame('clm_mobile_auth_failed', $result->get_error_code());
		}
		self::assertCount(0, $this->protocolDb->nonces);

		$originOptional = $this->signedRequest(
			'GET',
			'/clm-mobile/v1/me',
			$this->accessToken,
			'nonce_web_origin_valid_0001'
		);
		$originOptional->set_header('sec-fetch-site', 'same-origin');
		self::assertTrue($permission($originOptional));
		self::assertTrue(
			$permission(
				$this->webSignedRequest(
					'GET',
					'/clm-mobile/v1/me',
					$this->accessToken,
					'nonce_web_origin_valid_0002'
				)
			)
		);

		$this->protocolDb->device['platform'] = 'android';
		$this->protocolDb->device['scopes'] = 'schedule:read assignments:self';
		self::assertTrue(
			(Mobile::permission('schedule:read'))(
				$this->signedRequest(
					'GET',
					'/clm-mobile/v1/schedule',
					$this->accessToken,
					'nonce_android_no_origin_001'
				)
			)
		);
		self::assertCount(3, $this->protocolDb->nonces);
	}

	/** Rotating pairing codes cannot create per-code counters or unbounded audit rows. */
	public function test_rotating_pairing_codes_share_one_source_bucket_and_bounded_audit_gates(): void {
		for ($attempt = 0; $attempt < 25; ++$attempt) {
			try {
				Mobile::pair(
					array(
						'pairingCode' => $this->token('invalid-pairing-' . $attempt),
						'pairingVersion' => 2,
						'mode' => 'participant',
						'publicKey'   => (string) $this->protocolDb->device['public_key_der'],
						'deviceName'  => 'Test device',
						'platform'    => 'android',
						'appVersion'  => '1.0',
					)
				);
				self::fail('An invalid rotating pairing code was accepted.');
			} catch (Domain_Error $error) {
				self::assertSame($attempt < 20 ? 'invalid_pairing' : 'rate_limited', $error->error_code());
			}
		}

		self::assertSame(3, $this->mobileAbuseBucketCount());
		self::assertCount(2, $this->protocolDb->auditInserts);
		self::assertSame(
			array('mobile.pairing.failed', 'mobile.pairing.throttled'),
			array_column($this->protocolDb->auditInserts, 'action_name')
		);
		self::assertCount(1, array_unique(array_column($this->protocolDb->auditInserts, 'object_id')));
	}

	/** A valid one-time grant survives invalid guesses from the same shared NAT. */
	public function test_valid_pairing_grant_survives_exhausted_source_failure_bucket(): void {
		for ($attempt = 0; $attempt < 20; ++$attempt) {
			try {
				Mobile::pair(
					array(
						'pairingCode' => $this->token('invalid-nat-pairing-' . $attempt),
						'pairingVersion' => 2,
						'mode' => 'participant',
						'publicKey' => (string) $this->protocolDb->device['public_key_der'],
						'deviceName' => 'Invalid NAT peer',
						'platform' => 'android',
						'appVersion' => '1.0',
					)
				);
				self::fail('An invalid pairing code was accepted.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_pairing', $error->error_code());
			}
		}

		$pairingCode = $this->token('valid-nat-pairing');
		$session = array(
			'expiration' => time() + HOUR_IN_SECONDS,
			'clm_mobile_binding' => str_repeat('c', 64),
		);
		$GLOBALS['clm_test_sessions'][17]['nat-pairing-session'] = $session;
		$fingerprint = (new ReflectionMethod(Mobile::class, 'session_fingerprint'))->invoke(
			null,
			$session,
			$GLOBALS['clm_test_users'][17]
		);
		$this->protocolDb->grant = array(
			'id' => 'grant-valid-behind-nat',
			'token_hash' => Crypto::token_hash($pairingCode, 'mobile.pairing'),
			'participant_id' => 'participant-1',
			'wp_user_id' => null,
			'issuer_session_hash' => $fingerprint,
			'mode' => 'participant',
			'client_type' => 'android',
			'scopes' => 'schedule:read assignments:self',
			'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
			'created_by' => 17,
			'consumed_at' => null,
			'revoked_at' => null,
		);

		$credentials = Mobile::pair(
			array(
				'pairingCode' => $pairingCode,
				'pairingVersion' => 2,
				'mode' => 'participant',
				'publicKey' => (string) $this->protocolDb->device['public_key_der'],
				'deviceName' => 'Valid device behind NAT',
				'platform' => 'android',
				'appVersion' => '1.0',
			)
		);

		self::assertSame('participant', $credentials['mode']);
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/** Version and mode are contract-bound before a one-time grant is consumed. */
	public function test_pairing_contract_rejects_legacy_and_mode_tampered_requests_without_consuming_grant(): void {
		$pairingCode = $this->token('mode-bound-pairing');
		$session = array(
			'expiration' => time() + HOUR_IN_SECONDS,
			'clm_mobile_binding' => str_repeat('e', 64),
		);
		$GLOBALS['clm_test_sessions'][17]['mode-bound-session'] = $session;
		$fingerprint = (new ReflectionMethod(Mobile::class, 'session_fingerprint'))->invoke(
			null,
			$session,
			$GLOBALS['clm_test_users'][17]
		);
		$this->protocolDb->grant = array(
			'id' => 'grant-mode-bound',
			'token_hash' => Crypto::token_hash($pairingCode, 'mobile.pairing'),
			'participant_id' => 'participant-1',
			'wp_user_id' => null,
			'issuer_session_hash' => $fingerprint,
			'mode' => 'participant',
			'client_type' => 'android',
			'scopes' => 'schedule:read assignments:self',
			'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
			'created_by' => 17,
			'consumed_at' => null,
			'revoked_at' => null,
		);
		$base = array(
			'pairingCode' => $pairingCode,
			'publicKey' => (string) $this->protocolDb->device['public_key_der'],
			'deviceName' => 'Mode-bound device',
			'platform' => 'android',
			'appVersion' => '1.0',
		);

		foreach (
			array(
				$base,
				array_merge( $base, array( 'mode' => 'participant' ) ),
				array_merge( $base, array( 'pairingVersion' => 2 ) ),
				array_merge( $base, array( 'pairingVersion' => '2', 'mode' => 'participant' ) ),
				array_merge( $base, array( 'pairingVersion' => 1, 'mode' => 'participant' ) ),
				array_merge( $base, array( 'pairingVersion' => 3, 'mode' => 'participant' ) ),
				array_merge( $base, array( 'pairingVersion' => 2.0, 'mode' => 'participant' ) ),
				array_merge( $base, array( 'pairingVersion' => true, 'mode' => 'participant' ) ),
				array_merge( $base, array( 'pairingVersion' => null, 'mode' => 'participant' ) ),
			) as $legacy
		) {
			try {
				Mobile::pair( $legacy );
				self::fail( 'A non-exact version-2 pairing request was accepted.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 'mobile_client_update_required', $error->error_code() );
				self::assertSame( 426, $error->status() );
			}
			self::assertNull( $this->protocolDb->grant['consumed_at'] );
			self::assertSame( 0, $this->protocolDb->deviceInsertCount );
		}
		self::assertSame( 0, $this->protocolDb->grantReadCount, 'Version rejection must precede the grant lookup.' );

		try {
			Mobile::pair(
				array_merge(
					$base,
					array(
						'pairingVersion' => 2,
						'mode'           => 'participant',
						'unexpected'     => true,
					)
				)
			);
			self::fail( 'A pairing request with an extra field was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertStringContainsString( 'unknown field', $error->getMessage() );
		}
		self::assertSame( 0, $this->protocolDb->grantReadCount, 'Body-shape rejection must precede the grant lookup.' );
		self::assertNull( $this->protocolDb->grant['consumed_at'] );
		self::assertSame( 0, $this->protocolDb->deviceInsertCount );

		try {
			Mobile::pair(array_merge($base, array('pairingVersion' => 2, 'mode' => 'admin')));
			self::fail('A mode-tampered pairing request was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_pairing', $error->error_code());
			self::assertSame(401, $error->status());
		}
		self::assertNull($this->protocolDb->grant['consumed_at']);
		self::assertSame(0, $this->protocolDb->deviceInsertCount);

		$credentials = Mobile::pair(
			array_merge($base, array('pairingVersion' => 2, 'mode' => 'participant'))
		);
		self::assertSame('participant', $credentials['mode']);
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/** Only password changes revoke pending grants and live admin devices; logout does not. */
	public function test_wordpress_identity_lifecycle_revokes_administrator_mobile_access(): void {
		$originalActions = $GLOBALS['clm_test_actions'];
		$originalFilters = $GLOBALS['clm_test_filters'];
		try {
			Mobile::register();
			self::assertArrayHasKey('attach_session_information', $GLOBALS['clm_test_filters']);
			self::assertSame(2, $GLOBALS['clm_test_filters']['attach_session_information'][10][0]['accepted_args']);
			self::assertArrayNotHasKey('wp_logout', $GLOBALS['clm_test_actions']);
			self::assertArrayHasKey('wp_set_password', $GLOBALS['clm_test_actions']);
			self::assertArrayNotHasKey('deleted_user_meta', $GLOBALS['clm_test_actions']);
			self::assertSame(2, $GLOBALS['clm_test_actions']['wp_set_password'][10][0]['accepted_args']);

			$this->protocolDb->grant = array(
				'wp_user_id' => null,
				'created_by' => 17,
				'consumed_at' => null,
				'revoked_at' => null,
			);
			$this->protocolDb->device['mode'] = 'admin';
			$this->protocolDb->device['wp_user_id'] = 17;
			$this->protocolDb->device['revoked_at'] = null;

			// Browser logout must not disconnect paired phones: devices carry
			// their own rotating credentials. Password changes still revoke.
			self::assertArrayNotHasKey('wp_logout', $GLOBALS['clm_test_actions']);

			$this->protocolDb->grant = array(
				'wp_user_id' => 18,
				'consumed_at' => null,
				'revoked_at' => null,
			);
			$this->protocolDb->device['wp_user_id'] = 18;
			$this->protocolDb->device['revoked_at'] = null;

			do_action('wp_set_password', 'never-log-this-value', 18, new WP_User(18));

			self::assertNotEmpty($this->protocolDb->grant['revoked_at']);
			self::assertNotEmpty($this->protocolDb->device['revoked_at']);
		} finally {
			$GLOBALS['clm_test_actions'] = $originalActions;
			$GLOBALS['clm_test_filters'] = $originalFilters;
		}
	}

	/** A logout-invalidated pending grant cannot mint a rolling credential. */
	public function test_revoked_administrator_pairing_grant_cannot_be_exchanged(): void {
		$pairingCode = $this->token('pending-admin-pairing');
		$this->protocolDb->grant = array(
			'id' => 'grant-1',
			'token_hash' => Crypto::token_hash($pairingCode, 'mobile.pairing'),
			'participant_id' => null,
			'wp_user_id' => 17,
			'issuer_session_hash' => str_repeat('f', 64),
			'mode' => 'admin',
			'client_type' => 'android',
			'scopes' => 'schedule:read',
			'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
			'created_by' => 17,
			'consumed_at' => null,
			'revoked_at' => null,
		);

		Mobile::revoke_user_devices(17);
		self::assertNotEmpty($this->protocolDb->grant['revoked_at']);

		try {
			Mobile::pair(
				array(
					'pairingCode' => $pairingCode,
					'pairingVersion' => 2,
					'mode' => 'admin',
					'publicKey' => (string) $this->protocolDb->device['public_key_der'],
					'deviceName' => 'Revoked grant test',
					'platform' => 'android',
					'appVersion' => '1.0',
				)
			);
			self::fail('A revoked pending administrator grant was exchanged.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_pairing', $error->error_code());
		}

		self::assertSame(0, $this->protocolDb->deviceInsertCount);
	}

	/** Participant-link changes must not disconnect the independent territory-only contract. */
	public function test_participant_link_change_preserves_only_exact_territory_only_admin_contracts(): void {
		$territoryOnly = 'session:self territories:cards:read territories:request territories:complete field-service:read field-service:write';
		$cases = array(
			'exact territory-only contract' => array($territoryOnly, false),
			'schedule administrator contract' => array('schedule:read', true),
			'linked schedule administrator contract' => array('schedule:read assignments:self', true),
			'reordered territory scopes' => array('territories:cards:read session:self territories:request territories:complete field-service:read field-service:write', true),
			'legacy two-scope territory contract' => array('session:self territories:cards:read', true),
			'expanded territory contract' => array($territoryOnly . ' assignments:self', true),
			'malformed empty contract' => array('', true),
		);

		foreach ($cases as $label => [$scopes, $shouldRevoke]) {
			$this->protocolDb->grant = array(
				'id' => 'pending-admin-grant',
				'mode' => 'admin',
				'wp_user_id' => 17,
				'created_by' => 17,
				'scopes' => $scopes,
				'consumed_at' => null,
				'revoked_at' => null,
			);
			$this->protocolDb->device = array_replace(
				$this->protocolDb->device,
				array(
					'id' => 'connected-admin-device',
					'mode' => 'admin',
					'participant_id' => null,
					'wp_user_id' => 17,
					'created_by' => 17,
					'scopes' => $scopes,
					'revoked_at' => null,
				)
			);

			Mobile::revoke_admin_user_devices(17);

			if ($shouldRevoke) {
				self::assertNotEmpty($this->protocolDb->grant['revoked_at'], $label . ' pending grant');
				self::assertNotEmpty($this->protocolDb->device['revoked_at'], $label . ' connected device');
			} else {
				self::assertNull($this->protocolDb->grant['revoked_at'], $label . ' pending grant');
				self::assertNull($this->protocolDb->device['revoked_at'], $label . ' connected device');
			}
		}
	}

	/** Destroying the issuer session invalidates every still-pending pairing mode. */
	public function test_pending_pairing_grant_requires_its_exact_issuing_session(): void {
		$pairingCode = $this->token('session-bound-pairing');
		$session = array(
			'expiration' => time() + HOUR_IN_SECONDS,
			'clm_mobile_binding' => str_repeat('b', 64),
		);
		$GLOBALS['clm_test_sessions'][17]['pairing-session'] = $session;
		$fingerprint = (new ReflectionMethod(Mobile::class, 'session_fingerprint'))->invoke(
			null,
			$session,
			$GLOBALS['clm_test_users'][17]
		);
		$this->protocolDb->grant = array(
			'id' => 'grant-session-bound',
			'token_hash' => Crypto::token_hash($pairingCode, 'mobile.pairing'),
			'participant_id' => 'participant-17',
			'wp_user_id' => null,
			'issuer_session_hash' => $fingerprint,
			'mode' => 'participant',
			'client_type' => 'android',
			'scopes' => 'schedule:read assignments:self',
			'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
			'created_by' => 17,
			'consumed_at' => null,
			'revoked_at' => null,
		);

		WP_Session_Tokens::get_instance(17)->destroy_all();

		try {
			Mobile::pair(
				array(
					'pairingCode' => $pairingCode,
					'pairingVersion' => 2,
					'mode' => 'participant',
					'publicKey' => (string) $this->protocolDb->device['public_key_der'],
					'deviceName' => 'Expired issuer session',
					'platform' => 'android',
					'appVersion' => '1.0',
				)
			);
			self::fail('A pending grant survived destruction of its exact issuing session.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_pairing', $error->error_code());
		}

		self::assertSame(0, $this->protocolDb->deviceInsertCount);
	}

	/** The schema lifecycle owns every mobile credential table. */
	public function test_mobile_tables_are_owned_by_the_versioned_installer(): void {
		$tables = Installer::tables();

		self::assertSame( 'wp_clm_mobile_pairing_grants', $tables['mobile_pairing_grants'] );
		self::assertSame( 'wp_clm_mobile_devices', $tables['mobile_devices'] );
		self::assertSame( 'wp_clm_mobile_refresh_tokens', $tables['mobile_refresh_tokens'] );
		self::assertSame( 'wp_clm_mobile_request_nonces', $tables['mobile_request_nonces'] );
	}

	/** Canonicalization is deterministic and binds all replay-sensitive input. */
	public function test_request_canonicalization_is_stable_and_binds_every_security_input(): void {
		$canonical = Mobile::canonical_request(
			'get',
			'/clm-mobile/v1/schedule',
			array(
				'z' => 'last',
				'a' => array(
					'y' => '2',
					'x' => '1',
				),
			),
			'{"example":true}',
			'1893456000',
			'example_nonce_1234567890',
			'example_access_token'
		);

		self::assertSame(
			implode(
				"\n",
				array(
					'CLM-MOBILE-V1',
					'GET',
					'/clm-mobile/v1/schedule',
					'{"a":{"x":"1","y":"2"},"z":"last"}',
					hash( 'sha256', '{"example":true}' ),
					'1893456000',
					'example_nonce_1234567890',
					hash( 'sha256', 'example_access_token' ),
				)
			),
			$canonical
		);
	}

	/** An empty query set serializes as {} so it matches a signed device request. */
	public function test_canonical_request_encodes_an_empty_query_as_an_object(): void {
		$canonical = Mobile::canonical_request(
			'PUT',
			'/clm-mobile/v1/assignment-slots',
			array(),
			'{"participantId":"participant-1"}',
			'1893456000',
			'example_nonce_1234567890',
			'example_access_token'
		);

		// Line index 3 is the canonical query. A device encodes an empty query as
		// {}, so the server must not emit [] or every no-query endpoint (me,
		// token/refresh, disconnect, and all swaps) fails signature verification.
		self::assertSame( '{}', explode( "\n", $canonical )[3] );
	}

	/** Enrollment accepts P-256 SPKI and rejects a different key type. */
	public function test_mobile_public_key_validation_is_p256_only(): void {
		$method = new ReflectionMethod( Mobile::class, 'public_key' );
		$p256   = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);
		self::assertNotFalse( $p256 );
		$details = openssl_pkey_get_details( $p256 );
		self::assertIsArray( $details );
		$p256_der = preg_replace( '/-----[^-]+-----|\s+/', '', (string) $details['key'] );
		self::assertIsString( $p256_der );
		self::assertSame( $p256_der, $method->invoke( null, $p256_der ) );

		$rsa = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		self::assertNotFalse( $rsa );
		$rsa_details = openssl_pkey_get_details( $rsa );
		self::assertIsArray( $rsa_details );
		$rsa_der = preg_replace( '/-----[^-]+-----|\s+/', '', (string) $rsa_details['key'] );
		self::assertIsString( $rsa_der );
		$this->expectException( Domain_Error::class );
		$method->invoke( null, $rsa_der );
	}

	/** OpenSSL-tolerated trailing SPKI bytes cannot create a second key fingerprint. */
	public function test_mobile_public_key_validation_rejects_noncanonical_spki(): void {
		$method = new ReflectionMethod( Mobile::class, 'public_key' );
		$canonical = (string) $this->protocolDb->device['public_key_der'];
		$der = base64_decode($canonical, true);
		self::assertIsString($der);

		foreach (array("\0", 'x') as $trailingByte) {
			try {
				$method->invoke(null, base64_encode($der . $trailingByte));
				self::fail('OpenSSL-tolerated trailing public-key bytes were accepted.');
			} catch (ReflectionException $error) {
				throw $error;
			} catch (Domain_Error $error) {
				self::assertStringContainsString('canonical', $error->getMessage());
			}
		}
	}

	/** The app routes remain narrowly scoped and require device signatures. */
	public function test_mobile_route_contract_is_narrow_and_device_bound(): void {
		$routes  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$mobile  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$headers = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Security_Hardening.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.

		self::assertStringContainsString( "private const MOBILE_NS = 'clm-mobile/v1'", $routes );
		self::assertStringContainsString( "'/mobile/participants'", $routes );
		self::assertStringContainsString(
			"array( 'pairingCode', 'pairingVersion', 'mode', 'publicKey', 'deviceName', 'platform', 'appVersion' )",
			$routes
		);
		self::assertStringContainsString( "'/assignments'", $routes );
		self::assertStringContainsString( "'assignments:self'", $routes );
		self::assertStringContainsString( "'/assignment-slots'", $routes );
		self::assertStringContainsString( "'schedule:swap'", $routes );
		self::assertStringContainsString( "'includeSameWeekConflicts'", $routes );
		self::assertStringContainsString( "'allowSameWeekConflict'", $routes );
		self::assertStringContainsString( "'sameWeekConflictToken'", $routes );
		self::assertStringContainsString( "'/service-schedule/assignment-slots'", $routes );
		self::assertStringContainsString( "'service-schedule:swap'", $routes );
		self::assertStringContainsString( "'expectedToken'", $routes );
		self::assertStringContainsString( "'/public-talks/(?P<id>[A-Za-z0-9_-]{1,64})/assignment-slot'", $routes );
		self::assertStringContainsString( "'public-talks:swap'", $routes );
		self::assertStringContainsString( "'/territory-cards'", $routes );
		self::assertStringContainsString( "'/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})'", $routes );
		self::assertStringContainsString( "'/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})/preview'", $routes );
		self::assertSame( 3, substr_count( $routes, "'territories:cards:read'" ) );
		self::assertStringContainsString( "'/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})/complete'", $routes );
		self::assertStringContainsString( "'territories:complete'", $routes );
		self::assertStringContainsString( "'/territory-requests'", $routes );
		self::assertStringContainsString( "'territories:request'", $routes );
		self::assertStringContainsString( "'territories:manage'", $routes );
		self::assertStringContainsString( "'/field-service'", $routes );
		self::assertStringContainsString( "'field-service:read'", $routes );
		self::assertStringContainsString( "'field-service:write'", $routes );
		self::assertStringContainsString( "'/attendance'", $routes );
		self::assertStringContainsString( "'/attendance/service-year'", $routes );
		self::assertStringContainsString( "'/attendance/recent'", $routes );
		self::assertStringContainsString( 'ATTENDANCE_READ_SCOPE', $mobile );
		self::assertStringContainsString( 'ATTENDANCE_WRITE_SCOPE', $mobile );
		self::assertStringContainsString( "'/participants'", $routes );
		self::assertStringContainsString( "'participants:read'", $routes );
		self::assertStringContainsString( "'/emergency-families'", $routes );
		self::assertStringContainsString( "'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})/contacts'", $routes );
		foreach ( array( "'/families'", "'/families/(?P<id>[A-Za-z0-9_-]{1,64})'", "'/families/(?P<id>[A-Za-z0-9_-]{1,64})/delete'" ) as $families_route ) {
			self::assertStringContainsString( $families_route, $routes );
		}
		self::assertSame( 20, substr_count( $routes, "'emergency:read'" ) );
		self::assertStringContainsString( "'/support-roster/candidates'", $routes );
		self::assertStringContainsString( "'support-roster:candidates'", $routes );
		self::assertStringContainsString( "'/support-roster/assignment-slots'", $routes );
		self::assertStringContainsString( "'support-roster:swap'", $routes );
		self::assertStringContainsString( "'/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions'", $routes );
		self::assertStringContainsString( "'/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore'", $routes );
		self::assertStringContainsString( "'/service-schedule/revisions'", $routes );
		self::assertStringContainsString( "'/service-schedule/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore'", $routes );
		self::assertStringContainsString( "'/support-roster/revisions'", $routes );
		self::assertStringContainsString( "'/support-roster/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore'", $routes );
		self::assertStringContainsString( "'undo'       => \$receipt", $routes );
		self::assertStringContainsString( "'/participants/(?P<id>[A-Za-z0-9_-]{1,64})'", $routes );
		self::assertStringContainsString( "'participants:write'", $routes );
		self::assertStringContainsString( "'/support-roster/candidates'", $routes );
		self::assertStringContainsString( "'support-roster:candidates'", $routes );
		self::assertStringContainsString( 'Capabilities::MANAGE_SUPPORT_ROSTER', $mobile );
		self::assertStringContainsString( "'/emergency-invites/(?P<id>[A-Za-z0-9_-]{1,64})/revoke'", $routes );
		self::assertStringContainsString( "'/emergency-records/(?P<id>[A-Za-z0-9_-]{1,64})'", $routes );
		self::assertStringContainsString( "'/emergency-deletion-requests'", $routes );
		self::assertStringContainsString( 'Capabilities::MANAGE_EMERGENCY', $mobile );
		self::assertStringContainsString( 'Capabilities::MANAGE_FIELD_SERVICE', $mobile );
		self::assertStringContainsString( 'Capabilities::VIEW_GROUP_MEMBERS', $mobile );
		self::assertStringContainsString( 'Capabilities::VIEW_EMERGENCY', $mobile );
		self::assertStringContainsString( "'x-clm-signature'", $mobile );
		self::assertStringContainsString( 'openssl_verify', $mobile );
		self::assertStringContainsString( 'mobile_request_nonces', $mobile );
		self::assertStringContainsString( 'Capabilities::MANAGE_MEETING_PROGRAM', $mobile );
		self::assertStringContainsString( 'Capabilities::MANAGE_SUPPORT_ROSTER', $mobile );
		self::assertStringContainsString( 'Capabilities::MANAGE_SERVICE_SCHEDULE', $mobile );
		self::assertStringContainsString( 'Capabilities::MANAGE_PUBLIC_TALKS', $mobile );
		self::assertStringContainsString( 'capability_for_scope', $mobile );
		self::assertStringContainsString( "'mobile.territory_card.preview'", $mobile );
		self::assertStringContainsString( "'Content-Type', 'image/jpeg'", $mobile );
		self::assertStringContainsString( "'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0'", $mobile );
		self::assertStringContainsString( "'X-CLM-Territory-Revision'", $mobile );
		self::assertStringContainsString( "'/clm-mobile/v1/'", $headers );
		self::assertStringContainsString( "'pairingPayload'", $mobile );
		$admin_app = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		self::assertStringContainsString( 'payload?.version !== 2', $admin_app );
		self::assertStringContainsString( 'payload?.mode !== grant.mode', $admin_app );
		self::assertStringContainsString( 'payload?.clientType !== grant.clientType', $admin_app );
		self::assertStringContainsString( "'pairingQrSvgDataUri'", $mobile );
		self::assertStringNotContainsString( 'clmassistant://', $mobile );
	}

	/** Pairing QR output is local, bounded, inert, exact-payload input, and fail-soft. */
	public function test_pairing_qr_svg_data_uri_is_bounded_and_has_a_manual_fallback(): void {
		$payload = wp_json_encode(
			array(
				'version'     => 2,
				'server'      => 'https://congregation.example/wp-json/clm-mobile/v1',
				'pairingCode' => '0123456789abcdefghijklmnopqrstuvwxyzABCDEFG',
				'mode'        => 'participant',
			),
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
		self::assertIsString( $payload );

		$method   = new ReflectionMethod( Mobile::class, 'pairing_qr_svg_data_uri' );
		$data_uri = $method->invoke( null, $payload );
		self::assertIsString( $data_uri );
		self::assertLessThanOrEqual( 131072, strlen( $data_uri ) );
		self::assertStringStartsWith( 'data:image/svg+xml;base64,', $data_uri );

		$encoded = substr( $data_uri, strlen( 'data:image/svg+xml;base64,' ) );
		self::assertSame( 1, preg_match( '/\A[A-Za-z0-9+\/]+={0,2}\z/', $encoded ) );
		$svg = base64_decode( $encoded, true );
		self::assertIsString( $svg );
		self::assertLessThanOrEqual( 98304, strlen( $svg ) );
		self::assertSame( $encoded, base64_encode( $svg ) );
		self::assertStringContainsString( 'width="320px" height="320px" viewBox="0 0 320 320"', $svg );
		self::assertStringContainsString( '<rect ', $svg );
		self::assertStringContainsString( '<path ', $svg );
		self::assertDoesNotMatchRegularExpression(
			'/(?:<!DOCTYPE|<!ENTITY|<\?xml-stylesheet|<(?:script|style|foreignObject|image|iframe|object|embed|a)\b|\s(?:href|xlink:href|on[a-z]+)\s*=|url\s*\()/i',
			$svg
		);
		self::assertStringNotContainsString( $payload, $svg );

		$diagnostic = array();
		$listener   = static function ( string $category, string $code ) use ( &$diagnostic ): void {
			$diagnostic = array( $category, $code );
			throw new RuntimeException( 'Test listener failure.' );
		};
		add_action( 'clm_overseer_internal_error', $listener, 10, 2 );
		try {
			self::assertNull( $method->invoke( null, str_repeat( 'x', 769 ) ) );
		} finally {
			remove_action( 'clm_overseer_internal_error', $listener, 10 );
		}
		self::assertSame( array( 'mobile_pairing_qr', 'payload_out_of_bounds' ), $diagnostic );

		$composer = json_decode(
			(string) file_get_contents( dirname( __DIR__ ) . '/composer.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$lock     = json_decode(
			(string) file_get_contents( dirname( __DIR__ ) . '/composer.lock' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		self::assertSame( '^6.0.9', $composer['require']['endroid/qr-code'] ?? null );
		self::assertSame( '*', $composer['require']['ext-simplexml'] ?? null );
		$packages = array_column( $lock['packages'] ?? array(), null, 'name' );
		self::assertSame( '6.0.9', $packages['endroid/qr-code']['version'] ?? null );
		self::assertSame( 'https://github.com/endroid/qr-code.git', $packages['endroid/qr-code']['source']['url'] ?? null );
		self::assertSame( '21e888e8597440b2205e2e5c484b6c8e556bcd1a', $packages['endroid/qr-code']['source']['reference'] ?? null );
	}

	/** Admin replacement context must not widen the minimized mobile projection. */
	public function test_mobile_candidate_projection_omits_admin_assignment_context(): void {
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$start  = (int) strpos( $mobile, 'public static function candidates(' );
		$end    = (int) strpos( $mobile, 'public static function swap(', $start );
		$method = substr( $mobile, $start, $end - $start );

		self::assertStringContainsString( "'id'", $method );
		self::assertStringContainsString( "'displayName'", $method );
		self::assertStringContainsString( "'workedPreviousWeek'", $method );
		self::assertStringContainsString( "'sameWeekConflict'", $method );
		self::assertStringContainsString( "'sameWeekConflictToken'", $method );
		self::assertStringContainsString( '$include_same_week_conflicts', $method );
		self::assertStringNotContainsString( 'assignmentContext', $method );
	}

	/** Public-talk candidate projection omits unrelated congregation/group data. */
	public function test_mobile_public_talk_candidate_projection_is_privacy_minimized(): void {
		$method = new ReflectionMethod( Mobile::class, 'public_talk_candidate_projection' );
		$result = $method->invoke(
			null,
			array(
				'id'           => 'participant-1',
				'name'         => 'Example Participant',
				'groupId'      => 9,
				'groupLabel'   => 'Private Group',
				'awayPeriods'  => array( array( 'start' => '2030-01-01', 'end' => '2030-01-02' ) ),
				'privateNotes' => 'Do not expose',
				// Only that he is on the support roster, never which role.
				'onSupportRoster' => true,
			)
		);

		self::assertSame(
			array(
				'id'                 => 'participant-1',
				'displayName'        => 'Example Participant',
				'workedPreviousWeek' => false,
				'onSupportRoster'    => true,
				'conductsWatchtower' => false,
				'alsoConductsWatchtower' => false,
			),
			$result
		);
		self::assertArrayNotHasKey( 'groupId', $result );
		self::assertArrayNotHasKey( 'groupLabel', $result );
	}

	/** Public-talk selectors omit people already holding another duty on that talk. */
	public function test_mobile_public_talk_candidates_exclude_other_current_role_holders(): void {
		$method = new ReflectionMethod( Mobile::class, 'filter_public_talk_candidates' );
		$talk   = array(
			'speakerParticipantId'          => 'speaker-current',
			'chairmanParticipantId'         => 'chairman-current',
			'watchtowerReaderParticipantId' => 'reader-current',
		);
		$candidates = array(
			array( 'id' => 'speaker-current', 'name' => 'Current speaker' ),
			array( 'id' => 'chairman-current', 'name' => 'Current chairman' ),
			array( 'id' => 'reader-current', 'name' => 'Current reader' ),
			array( 'id' => 'available', 'name' => 'Available participant' ),
		);

		$speakers = $method->invoke( null, $talk, 'speaker', $candidates );
		$chairmen = $method->invoke( null, $talk, 'chairman', $candidates );
		$readers  = $method->invoke( null, $talk, 'watchtower_reader', $candidates );

		self::assertSame( array( 'speaker-current', 'available' ), array_column( $speakers, 'id' ) );
		self::assertSame( array( 'chairman-current', 'available' ), array_column( $chairmen, 'id' ) );
		self::assertSame( array( 'reader-current', 'available' ), array_column( $readers, 'id' ) );
	}

	/** WordPress provides an accessible first-party QR/manual pairing and revocation tool. */
	public function test_wordpress_mobile_console_does_not_require_manual_rest_calls_or_third_party_qr(): void {
		$admin  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Admin.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$client = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$styles = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.

		self::assertMatchesRegularExpression( "/'mobile'\\s+=> array\\(/", $admin );
		self::assertStringContainsString( "'mobile' => __( 'Mobile App'", $admin );
		self::assertStringContainsString( 'mobile: renderMobile', $client );
		self::assertMatchesRegularExpression( "/mobilePairingRequest\\(\\s*'mobile\\/pairings'/", $client );
		// Since plugin 0.1.230 the page lists people, each with the kind WordPress decides.
		self::assertMatchesRegularExpression( "/mobilePairingRequest\\(\\s*'mobile\\/pairing-people'/", $client );
		self::assertStringContainsString( "{ mode: 'auto', clientType, participantId: person.participantId }", $client );
		self::assertStringContainsString( 'const controller = new AbortController();', $client );
		self::assertStringContainsString( 'controller.abort(), 30_000', $client );
		self::assertStringNotContainsString( 'withSensitiveUnlock', $client );
		self::assertStringNotContainsString( 'sensitive-unlock', $client );
		self::assertStringContainsString( 'Your current WordPress login and permissions authorize creation of the one-time code.', $client );
		self::assertStringContainsString( 'Scan pairing QR code', $client );
		self::assertStringContainsString( 'On the phone, tap Advanced, choose ${mobileAppConnectionType(payload.mode)} as the connection type', $client );
		self::assertStringContainsString( "return mode === 'admin' ? 'Administrator' : 'Participant';", $client );
		self::assertStringNotContainsString( 'Or enter the details shown in WordPress', $client );
		self::assertStringContainsString( 'Never upload this code or square to a website or an external QR service.', $client );
		self::assertStringContainsString( 'Send this code only to the person it is for, directly (for example by WhatsApp or SMS), and nowhere else. It works once and expires after 24 hours.', $client );
		self::assertStringContainsString( 'revoke it under Waiting one-time codes on this page.', $client );
		self::assertStringNotContainsString( '10 minutes', $client );
		self::assertStringNotContainsString( '10-minute', $client );
		self::assertStringContainsString( 'safePairingQrDataUri', $client );
		self::assertStringContainsString( "node('img', {", $client );
		self::assertStringContainsString( 'src: pairingQr', $client );
		self::assertStringContainsString( 'window.atob(encoded)', $client );
		self::assertStringContainsString( "let mobileDeviceView = 'connected';", $client );
		self::assertStringContainsString( 'function mobileDeviceListModel(', $client );
		self::assertStringContainsString( "'aria-label': 'Filter devices by connection status'", $client );
		self::assertStringContainsString( "control.setAttribute('aria-pressed', String(selected))", $client );
		self::assertStringContainsString( 'No connected devices. Use one of the options above to connect an app.', $client );
		self::assertStringContainsString( 'No disconnected devices.', $client );
		$pairing_start = (int) strpos( $client, 'function safePairingQrDataUri(' );
		$pairing_end   = (int) strpos( $client, 'function mobilePairingDialog(', $pairing_start );
		$pairing_ui    = substr( $client, $pairing_start, $pairing_end - $pairing_start );
		self::assertStringNotContainsString( 'innerHTML', $pairing_ui );
		self::assertStringNotContainsString( 'fetch(', $pairing_ui );
		self::assertStringNotContainsString( 'http://', $pairing_ui );
		self::assertStringNotContainsString( 'https://', $pairing_ui );
		self::assertStringContainsString( '.clm-mobile-pairing-code', $styles );
		self::assertStringContainsString( '.clm-mobile-pairing-qr-wrap', $styles );
		self::assertStringContainsString( '.clm-mobile-pairing-qr', $styles );
		self::assertStringContainsString( '.clm-mobile-device-tabs', $styles );
		self::assertMatchesRegularExpression( '/\.clm-mobile-device-tabs \.button\s*\{[^}]*min-height:\s*44px;/s', $styles );
		self::assertStringContainsString( "class: 'clm-actions clm-mobile-pairing-actions'", $client );
		self::assertMatchesRegularExpression( '/\.clm-actions\.clm-mobile-pairing-actions \.button,\s*\.clm-mobile-device-browser \.button\s*\{[^}]*min-height:\s*44px;/s', $styles );
		self::assertStringContainsString( 'width: min(320px, 100%)', $styles );
		self::assertStringContainsString( 'SELECT p.id,p.first_name,p.last_name,g.label AS group_label', $mobile );
		self::assertStringContainsString( 'p.leave_date AS participant_leave_date', $mobile );
		self::assertStringNotContainsString( 'speaker_email', (string) substr( $mobile, (int) strpos( $mobile, 'function pairing_participants' ), 2000 ) );
	}

	/** Mobile public-talk records must not leak visiting-speaker contact or internal fields. */
	public function test_public_talk_mobile_projection_contains_only_public_programme_data(): void {
		$row        = array(
				'id'                               => 'talk-1',
				'date'                             => '2030-01-06',
				'talk_number'                      => 12,
				'title'                            => 'A Public Talk',
				'is_local'                         => 0,
				'speaker_name'                     => 'Visiting Speaker',
				'speaker_congregation'             => 'Neighbouring Congregation',
				'speaker_email'                    => 'private@example.test',
				'media_notes'                      => 'Private media note',
				'notes'                            => 'Private coordinator note',
				'speaker_participant_id'           => null,
				'chairman_participant_id'          => 'participant-1',
				'chairman_first_name'              => 'Chair',
				'chairman_last_name'               => 'Person',
				'watchtower_reader_participant_id' => 'participant-2',
				'watchtower_reader_first_name'     => 'Reader',
				'watchtower_reader_last_name'      => 'Person',
				'linked_speaker_first_name'        => null,
				'linked_speaker_last_name'         => null,
				'song_number'                      => 45,
				'status'                           => 'planned',
				'row_version'                      => 7,
		);
		$projection = Public_Talks::mobile_projection( $row );

		self::assertSame(
			array(
				'id',
				'date',
				'talkNumber',
				'title',
				'speakerName',
				'isLocal',
				'speakerParticipantId',
				'chairmanParticipantId',
				'chairmanName',
				'watchtowerReaderParticipantId',
				'watchtowerReaderName',
				'songNumber',
				'status',
				'rowVersion',
			),
			array_keys( $projection )
		);
		self::assertSame( 'Visiting Speaker', $projection['speakerName'] );
		self::assertSame( 7, $projection['rowVersion'] );
		self::assertArrayNotHasKey( 'speakerEmail', $projection );
		self::assertArrayNotHasKey( 'speakerCongregation', $projection );
		self::assertArrayNotHasKey( 'notes', $projection );
		self::assertArrayNotHasKey( 'mediaNotes', $projection );
		self::assertSame( 'planned', $projection['status'] );

		foreach ( array( 'invited', 'confirmed' ) as $private_status ) {
			$row['status'] = $private_status;
			$private_projection = Public_Talks::mobile_projection( $row );
			self::assertSame( 'planned', $private_projection['status'] );
			self::assertStringNotContainsString( $private_status, wp_json_encode( $private_projection ) );
		}
		$row['status'] = 'cancelled';
		self::assertSame( 'cancelled', Public_Talks::mobile_projection( $row )['status'] );
	}

	public function test_public_talk_manager_projection_adds_only_what_the_edit_screen_needs(): void {
		$row = array(
			'id'                               => 'talk-1',
			'date'                             => '2030-01-06',
			'talk_number'                      => null,
			'title'                            => '',
			'is_local'                         => 0,
			'speaker_name'                     => 'Visiting Speaker',
			'speaker_congregation'             => 'Neighbouring Congregation',
			'speaker_email'                    => 'private@example.test',
			'media_notes'                      => 'Private media note',
			'notes'                            => 'Private coordinator note',
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
			'linked_speaker_first_name'        => null,
			'linked_speaker_last_name'         => null,
			'song_number'                      => null,
			'has_media'                        => 1,
			'hospitality'                      => 1,
			'status'                           => 'planned',
			'row_version'                      => 3,
		);

		$managed = Public_Talks::mobile_projection( $row, true );
		self::assertSame( 'Neighbouring Congregation', $managed['speakerCongregation'] );
		self::assertTrue( $managed['hasMedia'] );
		self::assertTrue( $managed['speakerStays'] );
		// Number, title and song may still be unknown.
		self::assertNull( $managed['talkNumber'] );
		self::assertSame( '', $managed['title'] );
		self::assertNull( $managed['songNumber'] );
		foreach ( array( 'speakerEmail', 'notes', 'mediaNotes' ) as $private ) {
			self::assertArrayNotHasKey( $private, $managed );
		}
		self::assertStringNotContainsString( 'private@example.test', wp_json_encode( $managed ) );

		// A phone that does not manage talks still gets only the public programme.
		$public = Public_Talks::mobile_projection( $row );
		foreach ( array( 'speakerCongregation', 'hasMedia', 'speakerStays' ) as $managerOnly ) {
			self::assertArrayNotHasKey( $managerOnly, $public );
		}

		// A local speaker has no congregation to show.
		$row['is_local'] = 1;
		self::assertNull( Public_Talks::mobile_projection( $row, true )['speakerCongregation'] );
	}

	public function test_public_talk_detail_change_maps_exactly_to_a_talk_update(): void {
		$translate = new ReflectionMethod( Mobile::class, 'public_talk_detail_update' );
		$planned   = array( 'status' => 'planned', 'isLocal' => true );
		$input     = array(
			'talkNumber'      => null,
			'title'           => 'Still to come',
			'songNumber'      => null,
			'speaker'         => null,
			'hasMedia'        => false,
			'speakerStays'    => true,
			'expectedVersion' => 4,
		);

		// Unknown number and song stay unknown; the speaker is left alone.
		self::assertSame(
			array(
				'talkNumber'      => null,
				'title'           => 'Still to come',
				'songNumber'      => null,
				'hasMedia'        => false,
				'hospitality'     => true,
				'expectedVersion' => 4,
			),
			$translate->invoke( null, $planned, $input )
		);

		// A visiting speaker is entered by hand and replaces a local one.
		$visiting = $translate->invoke(
			null,
			$planned,
			array_merge( $input, array( 'speaker' => array( 'name' => ' Vic Visitor ', 'congregation' => 'Hollybank' ) ) )
		);
		self::assertFalse( $visiting['isLocal'] );
		self::assertSame( 'Vic Visitor', $visiting['speakerName'] );
		self::assertSame( 'Hollybank', $visiting['speakerCongregation'] );
		self::assertArrayNotHasKey( 'speakerEmail', $visiting );

		foreach (
			array(
				'a blank speaker name'      => array( array_merge( $input, array( 'speaker' => array( 'name' => '  ', 'congregation' => '' ) ) ), 'speaker_name_required' ),
				'an extra speaker field'    => array( array_merge( $input, array( 'speaker' => array( 'name' => 'Vic', 'congregation' => '', 'email' => 'vic@example.test' ) ) ), null ),
				'a missing speaker field'   => array( array_merge( $input, array( 'speaker' => array( 'name' => 'Vic' ) ) ), null ),
				'a speaker list'            => array( array_merge( $input, array( 'speaker' => array( 'Vic' ) ) ), 'invalid_speaker' ),
				'a missing field'           => array( array_diff_key( $input, array( 'songNumber' => true ) ), null ),
				'an extra field'            => array( array_merge( $input, array( 'speakerEmail' => 'vic@example.test' ) ), null ),
			) as $case => [$bad, $code]
		) {
			try {
				$translate->invoke( null, $planned, $bad );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				if ( null !== $code ) {
					self::assertSame( $code, $error->error_code(), $case );
				}
			}
		}

		try {
			$translate->invoke( null, array( 'status' => 'cancelled' ), $input );
			self::fail( 'A cancelled talk must not be changed from a phone.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'talk_cancelled', $error->error_code() );
		}
	}

	public function test_a_phone_adds_a_talk_with_its_local_speaker_or_a_visiting_one(): void {
		$translate = new ReflectionMethod( Mobile::class, 'public_talk_create_input' );
		$input     = array(
			'date'                 => '2999-01-03',
			'talkNumber'           => null,
			'title'                => '',
			'songNumber'           => null,
			'speakerParticipantId' => 'p-elder',
			'speaker'              => null,
			'hasMedia'             => false,
			'speakerStays'         => false,
		);
		// A local talk names its speaker: the schedule never holds a local talk without one.
		self::assertSame(
			array(
				'date'                 => '2999-01-03',
				'talkNumber'           => null,
				'title'                => '',
				'songNumber'           => null,
				'hasMedia'             => false,
				'hospitality'          => false,
				'status'               => 'planned',
				'isLocal'              => true,
				'speakerParticipantId' => 'p-elder',
			),
			$translate->invoke( null, $input )
		);
		// Since app 0.19.0 the chairman and reader may be chosen too; app 0.18.2 sends neither.
		$with_roles = $translate->invoke( null, $input + array( 'chairmanParticipantId' => 'p-chair', 'watchtowerReaderParticipantId' => 'p-reader' ) );
		self::assertSame( 'p-chair', $with_roles['chairmanParticipantId'] );
		self::assertSame( 'p-reader', $with_roles['watchtowerReaderParticipantId'] );
		$unchosen = $translate->invoke( null, $input + array( 'chairmanParticipantId' => null, 'watchtowerReaderParticipantId' => '' ) );
		self::assertArrayNotHasKey( 'chairmanParticipantId', $unchosen );
		self::assertArrayNotHasKey( 'watchtowerReaderParticipantId', $unchosen );
		$visiting = $translate->invoke(
			null,
			array_merge( $input, array( 'talkNumber' => 23, 'speakerParticipantId' => null, 'speaker' => array( 'name' => ' Vic Visitor ', 'congregation' => 'Hollybank' ), 'speakerStays' => true ) )
		);
		self::assertFalse( $visiting['isLocal'] );
		self::assertSame( 'Vic Visitor', $visiting['speakerName'] );
		self::assertSame( 'Hollybank', $visiting['speakerCongregation'] );
		self::assertTrue( $visiting['hospitality'] );
		self::assertSame( 23, $visiting['talkNumber'] );

		foreach (
			array(
				'a past date'          => array( array_merge( $input, array( 'date' => '2000-01-02' ) ), 'talk_date_past' ),
				'a malformed date'     => array( array_merge( $input, array( 'date' => '3 Jan' ) ), null ),
				'a nameless visitor'   => array( array_merge( $input, array( 'speakerParticipantId' => null, 'speaker' => array( 'name' => ' ', 'congregation' => '' ) ) ), 'speaker_name_required' ),
				'no speaker at all'    => array( array_merge( $input, array( 'speakerParticipantId' => null ) ), 'local_speaker_required' ),
				'both speakers'        => array( array_merge( $input, array( 'speaker' => array( 'name' => 'Vic Visitor', 'congregation' => '' ) ) ), 'invalid_speaker' ),
				'a malformed speaker'  => array( array_merge( $input, array( 'speakerParticipantId' => 'not an id!' ) ), null ),
				'a malformed chairman' => array( $input + array( 'chairmanParticipantId' => 'not an id!' ), null ),
				'an extra field'       => array( array_merge( $input, array( 'status' => 'confirmed' ) ), null ),
				'a missing field'      => array( array_diff_key( $input, array( 'speaker' => true ) ), null ),
			) as $case => [ $bad, $code ]
		) {
			try {
				$translate->invoke( null, $bad );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status(), $case );
				if ( null !== $code ) {
					self::assertSame( $code, $error->error_code(), $case );
				}
			}
		}
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( "throw new Domain_Error( 'This date already has a public talk. Edit that talk instead.', 409, 'talk_date_taken' );", $source );
		self::assertStringContainsString( "Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );\n\t\t\t\t\$create = self::public_talk_create_input( \$input );", $source );
	}

	public function test_public_talk_detail_route_reuses_the_existing_scope(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertStringContainsString( "'/public-talks/(?P<id>[A-Za-z0-9_-]{1,64})/details'", $routes );
		// A livestream has keys of its own since 0.1.337; Mobile takes no mixture of the two (PublicTalkLivestreamTest).
		self::assertStringContainsString( 'Controller::body( $request, array( ...Mobile::PUBLIC_TALK_DETAIL_KEYS, ...Mobile::PUBLIC_TALK_LIVESTREAM_KEYS ), 4096 )', $routes );
		self::assertSame( array( 'kind', 'openingPrayerParticipantId', 'closingPrayerParticipantId' ), Mobile::PUBLIC_TALK_LIVESTREAM_KEYS );
		// The talk details, since app 0.18.0 adding a talk, since app 0.26.0 deleting
		// one, and since app 0.31.0 the schedule PDF.
		// The programme routes added in 0.1.201 reuse public-talks:swap as well,
		// and since 0.1.210 the away talks schedule PDF does too.
		// Since 0.1.325 choosing the Watchtower conductor of one weekend too, and
		// since 0.1.329 publishing the drafts of any of the four schedules.
		self::assertSame( 22, substr_count( $routes, "'public-talks:swap'" ) );
		// Since app 0.18.2 a new talk's local speaker is chosen from the brothers free that date.
		self::assertMatchesRegularExpression( "#'/public-talks/speakers',\\s*'GET',\\s*'public-talks:candidates',#", $routes );
		self::assertLessThan( strpos( $routes, "'/public-talks/(?P<id>" ), strpos( $routes, "'/public-talks/speakers'" ) );
		self::assertMatchesRegularExpression( "#'/public-talks',\\s*'POST',\\s*'public-talks:swap',#", $routes );
		self::assertStringContainsString( 'Mobile::create_public_talk( Controller::body( $request, array( ...Mobile::PUBLIC_TALK_CREATE_KEYS, ...Mobile::PUBLIC_TALK_LIVESTREAM_KEYS ), 4096 ) )', $routes );
		// hospitalityGroupIds since app 0.37.0; hospitalityHostId optional; older apps leave them out.
		self::assertSame(
			array( 'talkNumber', 'title', 'songNumber', 'speaker', 'hasMedia', 'speakerStays', 'hospitalityGroupIds', 'hospitalityHostId', 'expectedVersion' ),
			Mobile::PUBLIC_TALK_DETAIL_KEYS
		);
		// A local speaker may now step in for a visiting one from the phone:
		// the candidates list and the swap no longer refuse visiting talks.
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringNotContainsString( "'visiting_speaker'", $source );
		self::assertStringContainsString( "\$change['isLocal'] = true;", $source );
	}

	/**
	 * Since app 0.26.0 a phone that manages public talks deletes a talk the way
	 * WordPress's Delete does, through the same Public_Talks::delete(), under
	 * the existing public-talks:swap scope and only at the version it showed.
	 */
	public function test_a_phone_deletes_a_talk_through_the_wordpress_delete(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertMatchesRegularExpression( "#'/public-talks/\\(\\?P<id>\\[A-Za-z0-9_-\\]\\{1,64\\}\\)/delete',\\s*'POST',\\s*'public-talks:swap',#", $routes );
		self::assertStringContainsString( 'Controller::body( $request, Mobile::PUBLIC_TALK_DELETE_KEYS, 1024 )', $routes );
		self::assertSame( array( 'expectedVersion' ), Mobile::PUBLIC_TALK_DELETE_KEYS );

		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		// Under the lock: the phone is read again, then the duty, then the delete.
		self::assertStringContainsString(
			"return Access::with_provisioning_lock(\n\t\t\tstatic function () use ( \$talk_id, \$input ): array {\n\t\t\t\t// A delete can't be undone, so recheck the phone under the lock.\n\t\t\t\tself::require_device_still_connected();\n\t\t\t\tSecurity::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );\n\t\t\t\tPublic_Talks::delete( Input::id( \$talk_id, 'talkId' ), self::public_talk_delete_version( \$input ) );",
			$mobile
		);

		// WordPress's own Delete still needs the browser login, now asked by its route.
		$admin_routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "Security::require_browser_session();\n\t\t\t\tPublic_Talks::delete( (string) \$r['id'] );", $admin_routes );
		$talks = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talks.php' );
		self::assertStringContainsString( 'public static function delete( string $id, ?int $expected_version = null ): void {', $talks );

		$version = new ReflectionMethod( Mobile::class, 'public_talk_delete_version' );
		self::assertSame( 7, $version->invoke( null, array( 'expectedVersion' => 7 ) ) );
		foreach (
			array(
				'no version'      => array(),
				'an extra field'  => array(
					'expectedVersion' => 7,
					'talkId'          => 'talk-1',
				),
				'version zero'    => array( 'expectedVersion' => 0 ),
				'a word'          => array( 'expectedVersion' => 'seven' ),
				'a missing value' => array( 'expectedVersion' => null ),
			) as $case => $bad
		) {
			try {
				$version->invoke( null, $bad );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status(), $case );
			}
		}
	}

	/** Schedule and self-assignment projections both hide invitation workflow state. */
	public function test_mobile_public_talk_status_is_operational_in_schedule_and_self_assignments(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$previous_wpdb   = $GLOBALS['wpdb'];
		$db              = new MobileReadSafetyWpdb();
		$db->weekRows    = array();
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-public-talk-status',
				'participant_id' => 'participant-1',
				'mode'           => 'participant',
				'scopes'         => 'schedule:read assignments:self',
			)
		);
		$GLOBALS['wpdb'] = $db;

		try {
			foreach ( array( 'invited', 'confirmed' ) as $private_status ) {
				$db->publicTalkRows = array(
					array(
						'id'                               => 'talk-private-status',
						'date'                             => '2030-01-06',
						'talk_number'                      => 12,
						'title'                            => 'A Public Talk',
						'is_local'                         => 1,
						'speaker_participant_id'           => 'participant-1',
						'linked_speaker_first_name'        => 'Example',
						'linked_speaker_last_name'         => 'Participant',
						'chairman_participant_id'          => null,
						'chairman_first_name'              => null,
						'chairman_last_name'               => null,
						'watchtower_reader_participant_id' => null,
						'watchtower_reader_first_name'     => null,
						'watchtower_reader_last_name'      => null,
						'song_number'                      => 45,
						'status'                           => $private_status,
						'row_version'                      => 1,
					),
				);

				$schedule = Mobile::schedule( '2030-01-01', '2030-01-31' );
				self::assertSame( 'planned', $schedule['publicTalks'][0]['status'] );
				self::assertStringNotContainsString( $private_status, wp_json_encode( $schedule['publicTalks'] ) );

				$self = Mobile::self_assignments( '2030-01-01', '2030-01-31' );
				self::assertSame( 'planned', $self['publicTalkAssignments'][0]['status'] );
				self::assertStringNotContainsString( $private_status, wp_json_encode( $self['publicTalkAssignments'] ) );
			}
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb'] = $previous_wpdb;
		}
	}

	/** Persistent schema contains only keyed credential hashes. */
	public function test_mobile_schema_stores_hashes_not_raw_credentials(): void {
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.

		self::assertStringContainsString( 'access_token_hash char(64) NOT NULL', $installer );
		self::assertStringContainsString( 'refresh_token_hash char(64) NOT NULL', $installer );
		self::assertStringContainsString( 'token_hash char(64) NOT NULL', $installer );
		self::assertStringNotContainsString( 'access_token varchar', $installer );
		self::assertStringNotContainsString( 'refresh_token varchar', $installer );
		self::assertStringNotContainsString( 'pairing_code varchar', $installer );
	}

	/** A multi-week mobile projection resolves cancellation state in one batch. */
	public function test_mobile_schedule_batches_congregation_event_overlap_reads(): void {
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.

		self::assertStringContainsString( 'Support_Digests::operational_week_states( $nominal_dates )', $mobile );
		self::assertStringContainsString( "'meetingDate'        => (string) \$calendar['meeting']", $mobile );
		self::assertStringContainsString( "'rescheduled'        => true === \$calendar['rescheduled']", $mobile );
	}

	/** Private event notes must not be observable through a mobile schedule revision. */
	public function test_mobile_schedule_row_version_ignores_notes_but_tracks_operational_program_changes(): void {
		$method   = new ReflectionMethod( Mobile::class, 'schedule_row_version' );
		$week     = array( 'updated_at' => '2030-07-01 10:00:00' );
		$parts    = array(
			array(
				'id'                  => 'service-talk',
				'title'               => 'Remain Spiritually Awake',
				'partType'            => 'talk',
				'externalSpeakerName' => 'Visiting Overseer',
			),
		);
		$calendar = array(
			'start'                => '2030-07-01',
			'end'                  => '2030-07-07',
			'nominalMeeting'       => '2030-07-04',
			'meeting'              => '2030-07-02',
			'effectiveMeeting'     => '2030-07-02',
			'weekend'              => '2030-07-07',
			'sunday'               => '2030-07-07',
			'cancelled'            => false,
			'circuitVisit'         => true,
			'circuitVisitConflict' => false,
			'rescheduled'          => true,
			'circuitVisitProgram'  => array(
				'id'                  => 'visit-1',
				'type'                => 'circuit-visit',
				'label'               => 'Circuit visit',
				'startDate'           => '2030-07-01',
				'endDate'             => '2030-07-07',
				'weekStart'           => '2030-07-01',
				'weekEnd'             => '2030-07-07',
				'nominalMeetingDate'  => '2030-07-04',
				'meetingDate'         => '2030-07-02',
				'circuitOverseerName' => 'Visiting Overseer',
				'serviceTalkTitle'    => 'Remain Spiritually Awake',
				'closingSongNumber'   => null,
				'notes'               => str_repeat( '界', 2000 ),
			),
		);

		$initial                                  = $method->invoke( null, $week, $calendar, $parts );
		$calendar['circuitVisitProgram']['notes'] = 'Different private coordinator notes';
		$notes_changed                            = $method->invoke( null, $week, $calendar, $parts );
		self::assertSame( $initial, $notes_changed );
		self::assertSame( 64, strlen( $initial ) );

		$calendar['circuitVisitProgram']['serviceTalkTitle'] = 'Changed Service Talk';
		self::assertNotSame( $initial, $method->invoke( null, $week, $calendar, $parts ) );
	}

	/** Every mobile schedule query must surface wpdb errors instead of returning partial data. */
	public function test_mobile_schedule_fails_closed_for_the_week_and_each_detail_read(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$previous_wpdb   = $GLOBALS['wpdb'];
		$device_property->setValue(
			null,
			array(
				'id' => 'device-read-safety',
			)
		);

		try {
			foreach ( array( 'weeks', 'parts', 'assignments', 'support' ) as $failing_read ) {
				$db            = new MobileReadSafetyWpdb();
				$db->fail_read = $failing_read;
				$GLOBALS['wpdb'] = $db;
				try {
					Mobile::schedule( '2030-01-01', '2030-01-31' );
					self::fail( 'A failed ' . $failing_read . ' read returned a partial mobile schedule.' );
				} catch ( RuntimeException $error ) {
					self::assertStringContainsString( 'could not be read safely', $error->getMessage() );
				}
				self::assertSame( $failing_read, $db->reads[ count( $db->reads ) - 1 ] );
			}
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb'] = $previous_wpdb;
		}
	}

	/** The device directory must not convert a database failure into an empty list. */
	public function test_mobile_device_list_fails_closed_on_a_database_error(): void {
		$db            = new MobileReadSafetyWpdb();
		$db->fail_read = 'devices';
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_users'][17]->add_cap( Capabilities::MANAGE_MEETING_PROGRAM );
		Access::refresh_user_groups( 17 );
		$previous_session_token = $GLOBALS['clm_test_session_token'];
		$GLOBALS['clm_test_session_token'] = 'mobile-read-safety-session';

		try {
			Mobile::devices();
			self::fail( 'A device-directory database failure returned an empty list.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'mobile device list could not be read safely', $error->getMessage() );
		} finally {
			$GLOBALS['clm_test_session_token'] = $previous_session_token;
		}
	}

	/** The device directory projects effective admin status without changing the browsing administrator. */
	public function test_mobile_device_list_projects_effective_status_without_current_user_mutation(): void {
		// The duty checks are not what this test counts: start with the
		// viewer's (17) and the phone owner's (99) already made (neither has a
		// duty), as they were whenever earlier tests ran first, so the counts
		// below are the list's own in any order. The access lock clears them,
		// so a test that takes it no longer changes them here.
		$no_duty = array(
			CLM\OverseerSuite\Domain\Special_Assignments::TALK_COORDINATOR  => false,
			CLM\OverseerSuite\Domain\Special_Assignments::TERRITORY_SERVANT => false,
		);
		( new ReflectionProperty( CLM\OverseerSuite\Domain\Special_Assignments::class, 'validity_cache' ) )->setValue(
			null,
			array(
				17 => $no_duty,
				99 => $no_duty,
			)
		);
		$db = new MobileReadSafetyWpdb();
		$GLOBALS['wpdb'] = $db;
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1), array(1));
		$user = new WP_User(
			99,
			array(),
			array( Capabilities::MANAGE_SUPPORT_ROSTER => true )
		);
		$GLOBALS['clm_test_users'][99] = $user;
		$session                     = array(
			'expiration'         => time() + HOUR_IN_SECONDS,
			'login'              => time(),
			'clm_mobile_binding' => str_repeat( 'c', 64 ),
		);
		$GLOBALS['clm_test_sessions'][99]['listed-device-session'] = $session;
		$fingerprint = ( new ReflectionMethod( Mobile::class, 'session_fingerprint' ) )->invoke( null, $session, $user );
		self::assertIsString( $fingerprint );
		$db->userLink = array(
			'id'                 => 'link-99',
			'wp_user_id'         => 99,
			'participant_id'     => 'participant-99',
			'updated_at'         => '2030-01-01 00:00:00',
			'group_id'           => 1,
			'first_name'         => 'Linked',
			'last_name'          => 'Administrator',
			'participant_active' => 1,
			'group_active'       => 1,
			'group_deleted_at'   => null,
		);
		$base_row    = array(
			'id'                               => 'listed-admin-device',
			'participant_id'                   => 'participant-99',
			'wp_user_id'                       => 99,
			'issuer_session_hash'              => $fingerprint,
			'mode'                             => 'admin',
			'scopes'                           => 'schedule:read assignments:self',
			'device_name'                      => 'Admin phone',
			'platform'                         => 'android',
			'app_version'                      => '0.3.1',
			'created_by'                       => 99,
			'created_at'                       => '2030-01-01 00:00:00',
			'last_seen_at'                     => null,
			'access_expires_at'                => '2030-01-01 00:15:00',
			'refresh_expires_at'               => '2031-01-01 00:00:00',
			'revoked_at'                       => null,
			'group_id'                         => 1,
			'first_name'                       => 'Linked',
			'last_name'                        => 'Administrator',
			'participant_active'               => 1,
			'participant_group_active'         => 1,
			'participant_group_deleted_at'     => null,
		);
		$db->deviceRows = array(
			$base_row,
			array_replace( $base_row, array( 'id' => 'same-contract-device', 'device_name' => 'Second admin phone' ) ),
			array_replace( $base_row, array( 'id' => 'other-session-device', 'issuer_session_hash' => str_repeat( 'd', 64 ) ) ),
			array_replace( $base_row, array( 'id' => 'stale-link-device', 'participant_id' => 'participant-stale' ) ),
			array_replace(
				$base_row,
				array(
					'id'     => 'removed-scope-device',
					'scopes' => 'schedule:read assignments:self schedule:candidates schedule:swap',
				)
			),
			array_replace( $base_row, array( 'id' => 'invalid-contract-device', 'created_by' => 0 ) ),
		);
		$previous_session_token            = $GLOBALS['clm_test_session_token'];
		$GLOBALS['clm_test_session_token'] = 'mobile-effective-status-session';
		$current_user_id                   = get_current_user_id();
		$counter_names                     = array(
			'clm_test_session_get_all_calls',
			'clm_test_get_user_by_calls',
			'clm_test_user_can_calls',
		);
		$counter_snapshots                 = array();
		foreach ( $counter_names as $counter_name ) {
			$counter_snapshots[ $counter_name ] = array(
				'existed' => array_key_exists( $counter_name, $GLOBALS ),
				'value'   => $GLOBALS[ $counter_name ] ?? null,
			);
			$GLOBALS[ $counter_name ] = array();
		}

		try {
			$devices = Mobile::devices();
			self::assertCount( 6, $devices );
			self::assertSame(
				array( 'connected', 'connected', 'connected', 'inactive', 'inactive', 'inactive' ),
				array_column( $devices, 'connectionStatus' )
			);
			self::assertSame( $current_user_id, get_current_user_id() );
			self::assertArrayNotHasKey( 'issuer_session_hash', $devices[0] );
			self::assertSame( 1, $db->scopeReadsByUser[99] ?? 0 );
			self::assertSame( 1, $db->linkReadsByUser[99] ?? 0 );
			self::assertSame( 4, $db->activeGroupReadCount, 'Mobile authority, operational access management, independent participant-device authority, and shared target context each recheck active groups once.' );
			self::assertSame( array( 99 ), $GLOBALS['clm_test_session_get_all_calls'] );
			$get_user_calls = array_values(
				array_filter(
					$GLOBALS['clm_test_get_user_by_calls'],
					static fn ( array $call ): bool => 'id' === strtolower( (string) $call['field'] ) && 99 === (int) $call['value']
				)
			);
			self::assertCount( 1, $get_user_calls );
			$capability_calls = array_values(
				array_filter(
					$GLOBALS['clm_test_user_can_calls'],
					static fn ( array $call ): bool => 99 === (int) $call['user_id']
				)
			);
			self::assertCount( 12, $capability_calls, 'Every supported capability and alias is evaluated once for this admin user.' );

			$db->failScopeUserId = 99;
			try {
				Mobile::devices();
				self::fail( 'An administrator target-scope storage failure relabeled the device instead of failing the directory.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'Authoritative user scopes could not be read', $error->getMessage() );
			}
			self::assertSame( $current_user_id, get_current_user_id() );
		} finally {
			$GLOBALS['clm_test_session_token'] = $previous_session_token;
			foreach ( $counter_snapshots as $counter_name => $snapshot ) {
				if ( $snapshot['existed'] ) {
					$GLOBALS[ $counter_name ] = $snapshot['value'];
				} else {
					unset( $GLOBALS[ $counter_name ] );
				}
			}
		}
	}

	/** The current binding must not hide a linked-participant database failure. */
	public function test_mobile_me_fails_closed_on_a_linked_participant_database_error(): void {
		$db            = new MobileReadSafetyWpdb();
		$db->fail_read = 'participant';
		$GLOBALS['wpdb'] = $db;
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$device_property->setValue(
			null,
			array(
				'id'                 => 'device-read-safety',
				'participant_id'     => 'participant-1',
				'mode'               => 'participant',
				'scopes'             => 'schedule:read assignments:self',
				'access_expires_at'  => '2030-01-01 00:15:00',
				'refresh_expires_at' => '2030-02-01 00:00:00',
			)
		);

		try {
			Mobile::me();
			self::fail( 'A linked-participant database failure returned an anonymous mobile identity.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'linked mobile participant could not be read safely', $error->getMessage() );
		} finally {
			$device_property->setValue( null, $previous_device );
		}
	}

	/** Participant devices never expose ambient WordPress role metadata. */
	public function test_mobile_me_hides_role_fields_for_participant_devices(): void {
		$device_property  = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device  = $device_property->getValue();
		$previous_user_id = $GLOBALS['clm_test_current_user_id'];
		$previous_users   = $GLOBALS['clm_test_users'];
		$GLOBALS['clm_test_users'][77] = new WP_User( 77, array( 'administrator', Capabilities::ROLE_COORDINATOR ), array( 'administrator' => true ) );
		$GLOBALS['clm_test_current_user_id'] = 77;
		$device_property->setValue(
			null,
			array(
				'id'                 => 'device-participant-role',
				'participant_id'     => null,
				'mode'               => 'participant',
				'scopes'             => 'schedule:read assignments:self',
				'access_expires_at'  => '2030-01-01 00:15:00',
				'refresh_expires_at' => '2030-02-01 00:00:00',
			)
		);

		try {
			$me = Mobile::me();
			self::assertSame( 'participant', $me['mode'] );
			self::assertNull( $me['wpRole'] );
			self::assertNull( $me['wpRoleLabel'] );
			self::assertFalse( $me['isAdministrator'] );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['clm_test_current_user_id'] = $previous_user_id;
			$GLOBALS['clm_test_users']           = $previous_users;
		}
	}

	/** Administrator devices expose their plugin role without granting access. */
	public function test_mobile_me_exposes_role_fields_for_admin_devices(): void {
		$device_property  = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device  = $device_property->getValue();
		$previous_user_id = $GLOBALS['clm_test_current_user_id'];
		$previous_users   = $GLOBALS['clm_test_users'];
		$GLOBALS['clm_test_users'][78] = new WP_User( 78, array( Capabilities::ROLE_SECRETARY ), array( Capabilities::ROLE_SECRETARY => true ) );
		$GLOBALS['clm_test_users'][79] = new WP_User( 79, array( 'administrator', Capabilities::ROLE_COORDINATOR ), array( 'administrator' => true ) );
		$device_property->setValue(
			null,
			array(
				'id'                 => 'device-admin-role',
				'participant_id'     => null,
				'mode'               => 'admin',
				'scopes'             => 'schedule:read',
				'access_expires_at'  => '2030-01-01 00:15:00',
				'refresh_expires_at' => '2030-02-01 00:00:00',
			)
		);

		try {
			$GLOBALS['clm_test_current_user_id'] = 78;
			$secretary = Mobile::me();
			self::assertSame( 'admin', $secretary['mode'] );
			self::assertSame( Capabilities::ROLE_SECRETARY, $secretary['wpRole'] );
			self::assertSame( 'Secretary', $secretary['wpRoleLabel'] );
			self::assertFalse( $secretary['isAdministrator'] );

			$GLOBALS['clm_test_current_user_id'] = 79;
			$recovery = Mobile::me();
			self::assertSame( Capabilities::ROLE_COORDINATOR, $recovery['wpRole'] );
			self::assertTrue( $recovery['isAdministrator'] );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['clm_test_current_user_id'] = $previous_user_id;
			$GLOBALS['clm_test_users']           = $previous_users;
		}
	}

	/** Mobile retention uses deterministic batches and indexable device branches. */
	public function test_mobile_retention_splits_revoked_and_expired_device_cleanup(): void {
		$wpdb = new MobileCleanupWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		Mobile::purge_expired();

		self::assertCount( 5, $wpdb->queries );
		self::assertStringContainsString( 'ORDER BY expires_at,nonce_hash LIMIT 5000', $wpdb->queries[0] );
		self::assertStringContainsString( 'ORDER BY expires_at,token_hash LIMIT 5000', $wpdb->queries[1] );
		self::assertStringContainsString( 'ORDER BY expires_at,id LIMIT 1000', $wpdb->queries[2] );
		self::assertStringContainsString( 'revoked_at IS NOT NULL', $wpdb->queries[3] );
		self::assertStringContainsString( 'ORDER BY revoked_at,updated_at,id LIMIT 500', $wpdb->queries[3] );
		self::assertStringContainsString( 'revoked_at IS NULL', $wpdb->queries[4] );
		self::assertStringContainsString( 'ORDER BY refresh_expires_at,updated_at,id LIMIT 500', $wpdb->queries[4] );
		self::assertStringNotContainsString( ' OR ', $wpdb->queries[3] . $wpdb->queries[4] );
	}

	/** A failed mobile cleanup does not prevent independent later tables from being purged. */
	public function test_mobile_retention_attempts_every_cleanup_before_rethrowing_the_first_failure(): void {
		$wpdb = new MobileCleanupWpdb();
		$wpdb->failingQueries = array(1, 3);
		$GLOBALS['wpdb'] = $wpdb;

		try {
			Mobile::purge_expired();
			self::fail('A failed mobile cleanup cycle was accepted.');
		} catch (RuntimeException $error) {
			self::assertSame('Expired mobile refresh history could not be removed.', $error->getMessage());
		}

		self::assertCount(5, $wpdb->queries);
		self::assertStringContainsString('ORDER BY expires_at,nonce_hash', $wpdb->queries[0]);
		self::assertStringContainsString('ORDER BY expires_at,token_hash', $wpdb->queries[1]);
		self::assertStringContainsString('ORDER BY expires_at,id', $wpdb->queries[2]);
		self::assertStringContainsString('revoked_at IS NOT NULL', $wpdb->queries[3]);
		self::assertStringContainsString('revoked_at IS NULL', $wpdb->queries[4]);
	}

	/** A mobile write cannot overwrite a slot changed after it was displayed. */
	public function test_mobile_history_and_restore_require_an_administrator_device_and_skip_only_the_cookie(): void {
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$expected = array(
			'week_revisions'           => array( "'schedule:swap', Capabilities::MANAGE_MEETING_PROGRAM", 'Schedule::week_revisions(' ),
			'restore_week_revision'    => array( "'schedule:swap', Capabilities::MANAGE_MEETING_PROGRAM", 'Schedule::restore_mobile_week_revision(' ),
			'service_revisions'        => array( "'service-schedule:swap', Capabilities::MANAGE_SERVICE_SCHEDULE", 'Service_Schedule::month_revisions(' ),
			'restore_service_revision' => array( "'service-schedule:swap', Capabilities::MANAGE_SERVICE_SCHEDULE", 'Service_Schedule::restore_mobile_month_revision(' ),
			'support_revisions'        => array( 'self::SUPPORT_SWAP_SCOPE, Capabilities::MANAGE_SUPPORT_ROSTER', 'Support_Roster::month_revisions(' ),
			'restore_support_revision' => array( 'self::SUPPORT_SWAP_SCOPE, Capabilities::MANAGE_SUPPORT_ROSTER', 'Support_Roster::restore_mobile_month_revision(' ),
		);
		foreach ( $expected as $method => [ $gate, $call ] ) {
			self::assertSame( 1, preg_match( '/public static function ' . $method . '\\(.*?\\n\\t}\\n/s', $mobile, $body ), "Mobile::$method moved." );
			self::assertStringContainsString( 'self::require_device_management( ' . $gate . ' );', $body[0], "Mobile::$method must require an administrator device." );
			self::assertStringContainsString( $call, $body[0], "Mobile::$method must use the mobile entry point." );
			self::assertStringNotContainsString( '::restore_week_revision(', $body[0] );
			self::assertStringNotContainsString( '::restore_month_revision(', $body[0] );
		}
		self::assertStringContainsString( "return 'admin' === (string) ( \$device['mode'] ?? '' )", $mobile );
	}

	public function test_mobile_swap_requires_both_expected_slot_values(): void {
		$mobile   = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$schedule = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Schedule.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$talks    = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talks.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.

		self::assertStringContainsString( "array_key_exists( 'expectedAssignmentId', \$input )", $mobile );
		self::assertStringContainsString( "array_key_exists( 'expectedParticipantId', \$input )", $mobile );
		self::assertStringContainsString( 'Schedule::revisioned_clear_mobile_assignment_slot( $input, $receipt )', $mobile );
		self::assertStringContainsString( "'stale_assignment'", $schedule );
		self::assertStringContainsString( '$expected_assignment_id !== $current_assignment_id', $schedule );
		self::assertStringContainsString( '$expected_participant_id !== $current_participant_id', $schedule );
		self::assertStringContainsString( "array_key_exists( 'expectedVersion', \$input )", $talks );
		self::assertStringContainsString( "'version_conflict'", $talks );
		self::assertStringContainsString( "\$data['row_version'] = \$current_version + 1", $talks );
	}

	/** Contract v2 keeps configured terminology and server action policy additive. */
	public function test_mobile_schedule_v2_projects_public_metadata_and_view_only_policy(): void {
		$device_property  = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device  = $device_property->getValue();
		$previous_wpdb    = $GLOBALS['wpdb'];
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$device_property->setValue(
			null,
			array(
				'id'     => 'device-contract-v2',
				'mode'   => 'participant',
				'scopes' => 'schedule:read assignments:self',
			)
		);
		$GLOBALS['wpdb']                          = new MobileReadSafetyWpdb();
		$GLOBALS['clm_test_congregation_profile'] = array(
			'congregationName' => 'Riverside Congregation',
		);

		try {
			$schedule = Mobile::schedule( '2030-01-01', '2030-01-31' );

			self::assertSame( 2, $schedule['contractVersion'] );
			self::assertSame( 'Riverside Congregation', $schedule['congregationName'] );
			self::assertSame( current_datetime()->format( 'Y-m-d' ), $schedule['today'] );
			self::assertSame( wp_timezone()->getName(), $schedule['timezone'] );
			self::assertFalse( $schedule['canManagePublicTalks'] );
			self::assertFalse( $schedule['canExportPublicTalks'] );
			self::assertSame( 'Thursday meeting', $schedule['terminology']['midweekMeetingLabel'] );
			self::assertSame( 'Public talk', $schedule['terminology']['publicTalkLabel'] );
			self::assertArrayHasKey( 'hallAttendant', $schedule['supportRoles'] );
			self::assertArrayHasKey( Service_Schedule::CART_GROUP, $schedule['serviceKinds'] );
			self::assertCount( 1, $schedule['weeks'] );
			$week = $schedule['weeks'][0];
			self::assertSame( 'device_read_only', $week['actionReasonCode'] );
			self::assertTrue( $week['readOnly'] );
			self::assertFalse( $week['canEdit'] );
			self::assertFalse( $week['canClear'] );
			self::assertArrayHasKey( 'weekendDate', $week );
			self::assertArrayHasKey( 'nominalMeetingDate', $week );
			self::assertArrayHasKey( 'circuitVisit', $week );
			self::assertArrayHasKey( 'rescheduled', $week );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			Congregation_Profile::reset();
		}
	}

	/** A raw circuit week is projected into the exact special Tuesday programme for mobile clients. */
	public function test_mobile_schedule_projects_the_operational_circuit_visit_program_from_stored_rows(): void {
		$device_property  = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device  = $device_property->getValue();
		$previous_wpdb    = $GLOBALS['wpdb'];
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$part             = static fn( string $id, int $number, string $title, ?int $duration, string $type ): array => array(
			'id'                  => $id,
			'meeting_week_id'     => 'october-1',
			'section'             => 'living',
			'part_number'         => $number,
			'title'               => $title,
			'duration'            => $duration,
			'part_type'           => $type,
			'requires_assistant'  => 0,
			'delegated'           => 0,
			'song_number'         => null,
			'start_time_override' => null,
		);

		$db                 = new MobileReadSafetyWpdb();
		$db->weekRows       = array(
			array(
				'id'            => 'october-1',
				'week_date'     => 'OCTOBER 1',
				'month'         => 10,
				'year'          => 2026,
				'bible_reading' => 'PROVERBS 30',
				'updated_at'    => '2026-08-25 00:00:00',
			),
		);
		$db->partRows       = array(
			$part( 'living-discussion', 11, 'Local Needs', 15, 'discussion' ),
			$part( 'cbs', 12, 'Congregation Bible Study', 30, 'cbs' ),
			$part( 'middle-song', 13, 'Song 90', null, 'song' ),
			$part( 'concluding', 14, 'Concluding Comments', 3, 'concludingComments' ),
			$part( 'closing-song', 15, 'Song 56 and Prayer', null, 'song' ),
			$part( 'closing-prayer', 16, 'Closing Prayer', null, 'prayer' ),
		);
		$db->assignmentRows = array(
			array(
				'id'              => 'cbs-conductor',
				'meeting_part_id' => 'cbs',
				'participant_id'  => 'stored-conductor',
				'role'            => 'conductor',
				'created_at'      => '2026-08-25 00:00:00',
				'first_name'      => 'Stored',
				'last_name'       => 'Conductor',
			),
			array(
				'id'              => 'cbs-reader',
				'meeting_part_id' => 'cbs',
				'participant_id'  => 'stored-reader',
				'role'            => 'reader',
				'created_at'      => '2026-08-25 00:00:00',
				'first_name'      => 'Stored',
				'last_name'       => 'Reader',
			),
		);
		$db->eventRows      = array(
			array(
				'id'                    => 'visit-october-1',
				'type'                  => 'circuit-visit',
				'label'                 => 'Circuit overseer visit',
				'start_date'            => '2026-10-01',
				'end_date'              => '2026-10-01',
				'notes'                 => null,
				'circuit_overseer_name' => 'Morgan Example',
				'service_talk_title'    => 'Remain Spiritually Awake',
				'closing_song_number'   => null,
			),
		);
		$device_property->setValue(
			null,
			array(
				'id'     => 'device-circuit-program',
				'mode'   => 'participant',
				'scopes' => 'schedule:read assignments:self',
			)
		);
		$GLOBALS['wpdb']                          = $db;
		$GLOBALS['clm_test_congregation_profile'] = array(
			'congregationName'       => 'Riverside Congregation',
			'midweekMeetingDay'      => 'thursday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		try {
			$schedule = Mobile::schedule( '2026-09-28', '2026-10-04' );
			self::assertCount( 1, $schedule['weeks'] );
			$week = $schedule['weeks'][0];
			self::assertSame( '2026-10-01', $week['nominalMeetingDate'] );
			self::assertSame( '2026-09-29', $week['meetingDate'] );
			self::assertTrue( $week['circuitVisit'] );
			self::assertTrue( $week['rescheduled'] );

			$parts = $week['parts'];
			self::assertNotContains( 'cbs', array_column( $parts, 'partType' ) );
			$parts_by_role = array_column( $parts, null, 'circuitVisitRole' );
			self::assertSame( 12, $parts_by_role['concludingComments']['partNumber'] );
			self::assertSame( 'Remain Spiritually Awake', $parts_by_role['serviceTalk']['title'] );
			self::assertSame( 14, $parts_by_role['serviceTalk']['partNumber'] );
			self::assertSame( 30, $parts_by_role['serviceTalk']['duration'] );
			self::assertSame( 'Morgan Example', $parts_by_role['serviceTalk']['externalSpeakerName'] );
			self::assertSame( array(), $parts_by_role['serviceTalk']['assignments'] );
			self::assertSame( array(), $parts_by_role['serviceTalk']['assignmentSlots'] );
			self::assertSame( 'Song TBD and Prayer', $parts_by_role['closingSong']['title'] );
			self::assertNull( $parts_by_role['closingSong']['songNumber'] );
			self::assertSame(
				array( 'concludingComments', 'serviceTalk', 'closingSong', 'closingPrayer' ),
				array_values( array_filter( array_column( $parts, 'circuitVisitRole' ) ) )
			);
			$encoded_parts = wp_json_encode( $parts );
			self::assertIsString( $encoded_parts );
			self::assertStringNotContainsString( 'Congregation Bible Study', $encoded_parts );
			self::assertStringNotContainsString( 'Stored Conductor', $encoded_parts );
			self::assertStringNotContainsString( 'Stored Reader', $encoded_parts );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
		}
	}

	/** Legacy duplicate circuit programmes must never be synced as an arbitrary mobile schedule. */
	public function test_mobile_schedule_refuses_legacy_duplicate_circuit_visit_programs(): void {
		$device_property  = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device  = $device_property->getValue();
		$previous_wpdb    = $GLOBALS['wpdb'];
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$db               = new MobileReadSafetyWpdb();
		$db->weekRows     = array(
			array(
				'id'            => 'october-1',
				'week_date'     => 'OCTOBER 1',
				'month'         => 10,
				'year'          => 2026,
				'bible_reading' => 'PROVERBS 30',
				'updated_at'    => '2026-08-25 00:00:00',
			),
		);
		$db->eventRows    = array(
			array(
				'id'                    => 'visit-a',
				'type'                  => 'circuit-visit',
				'label'                 => 'First stored visit',
				'start_date'            => '2026-09-28',
				'end_date'              => '2026-10-04',
				'circuit_overseer_name' => 'First Overseer',
				'service_talk_title'    => 'First Service Talk',
				'closing_song_number'   => null,
			),
			array(
				'id'                    => 'visit-b',
				'type'                  => 'circuit-visit',
				'label'                 => 'Second stored visit',
				'start_date'            => '2026-09-28',
				'end_date'              => '2026-10-04',
				'circuit_overseer_name' => 'Second Overseer',
				'service_talk_title'    => 'Second Service Talk',
				'closing_song_number'   => null,
			),
		);
		$device_property->setValue(
			null,
			array(
				'id'     => 'device-duplicate-circuit-program',
				'mode'   => 'participant',
				'scopes' => 'schedule:read assignments:self',
			)
		);
		$GLOBALS['wpdb']                          = $db;
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay'      => 'thursday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		try {
			Mobile::schedule( '2026-09-28', '2026-10-04' );
			self::fail( 'A mobile schedule must not choose arbitrarily between duplicate circuit-visit programmes.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'Resolve the duplicate circuit-visit events', $error->getMessage() );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
		}
	}

	/** A weekend-bound range keeps its week while self assignments remain date-specific. */
	public function test_mobile_schedule_and_self_assignments_handle_midweek_weekend_range_boundary(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$previous_wpdb   = $GLOBALS['wpdb'];
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$support_roles    = Congregation_Profile::defaults()['supportRoles'];
		$support_roles['platform']['meetingScope']      = 'midweek';
		$support_roles['hallAttendant']['meetingScope'] = 'weekend';
		$GLOBALS['clm_test_congregation_profile']       = array(
			'midweekMeetingDay' => 'thursday',
			'weekendMeetingDay' => 'saturday',
			'supportRoles'      => $support_roles,
		);
		Congregation_Profile::reset();

		$db           = new MobileReadSafetyWpdb();
		$db->weekRows = array(
			array(
				'id'            => 'week-boundary',
				'week_date'     => 'JANUARY 7-13',
				'month'         => 1,
				'year'          => 2030,
				'bible_reading' => 'Genesis 3-4',
				'updated_at'    => '2030-01-07 00:00:00',
			),
		);
		$db->partRows = array(
			array(
				'id'                  => 'part-before-range',
				'meeting_week_id'     => 'week-boundary',
				'section'             => 'apply',
				'part_number'         => 5,
				'title'               => 'Midweek assignment',
				'duration'            => 4,
				'part_type'           => 'conversation',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
		);
		$db->assignmentRows = array(
			array(
				'id'              => 'assignment-before-range',
				'meeting_part_id' => 'part-before-range',
				'participant_id'  => 'participant-1',
				'role'            => 'student',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
		);
		$db->supportRows = array(
			array(
				'id'              => 'support-midweek-before-range',
				'meeting_week_id' => 'week-boundary',
				'role'            => 'platform',
				'participant_id'  => 'participant-1',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
			array(
				'id'              => 'support-weekend-in-range',
				'meeting_week_id' => 'week-boundary',
				'role'            => 'hallAttendant',
				'participant_id'  => 'participant-1',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
		);
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-range-boundary',
				'participant_id' => 'participant-1',
				'mode'           => 'participant',
				'scopes'         => 'schedule:read assignments:self',
			)
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$schedule = Mobile::schedule( '2030-01-11', '2030-01-12' );
			self::assertCount( 1, $schedule['weeks'] );
			self::assertSame( '2030-01-10', $schedule['weeks'][0]['meetingDate'] );
			self::assertSame( '2030-01-12', $schedule['weeks'][0]['weekendDate'] );

			$self = Mobile::self_assignments( '2030-01-11', '2030-01-12' );
			self::assertSame( array(), $self['assignments'] );
			self::assertSame( array( 'support-weekend-in-range' ), array_column( $self['supportAssignments'], 'assignmentId' ) );

			$outside = Mobile::schedule( '2030-01-13', '2030-01-14' );
			self::assertSame( array(), $outside['weeks'] );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                               = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile']     = $previous_profile;
			Congregation_Profile::reset();
		}
	}

	/** Own-assignment overview is privacy-minimized, occurrence-based, and revision-stable. */
	public function test_mobile_self_assignment_overview_covers_every_domain_without_other_people_or_duplicate_derived_duties(): void {
		$device_property   = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device   = $device_property->getValue();
		$previous_wpdb     = $GLOBALS['wpdb'];
		$previous_profile  = $GLOBALS['clm_test_congregation_profile'];
		$previous_timezone = $GLOBALS['clm_test_timezone'];
		$previous_now      = $GLOBALS['clm_test_now'];
		$support_roles     = Congregation_Profile::defaults()['supportRoles'];
		$support_roles['platform']['meetingScope'] = 'both';
		$GLOBALS['clm_test_congregation_profile']   = array(
			'midweekMeetingDay' => 'thursday',
			'weekendMeetingDay' => 'saturday',
			'supportRoles'      => $support_roles,
		);
		$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
		$GLOBALS['clm_test_now']      = '2030-01-10 00:30:00';
		Congregation_Profile::reset();

		$db           = new MobileReadSafetyWpdb();
		$db->weekRows = array(
			array(
				'id'            => 'week-overview',
				'week_date'     => 'JANUARY 7-13',
				'month'         => 1,
				'year'          => 2030,
				'bible_reading' => 'Genesis 3-4',
				'updated_at'    => '2030-01-09 17:00:00',
			),
		);
		$db->partRows = array(
			array(
				'id'                  => 'part-own',
				'meeting_week_id'     => 'week-overview',
				'section'             => 'treasures',
				'part_number'         => 1,
				'title'               => 'Own meeting assignment',
				'duration'            => 10,
				'part_type'           => 'talk',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
			array(
				'id'                  => 'part-other',
				'meeting_week_id'     => 'week-overview',
				'section'             => 'treasures',
				'part_number'         => 2,
				'title'               => 'Another person private assignment',
				'duration'            => 10,
				'part_type'           => 'talk',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
			array(
				'id'                  => 'part-derived-chairman',
				'meeting_week_id'     => 'week-overview',
				'section'             => 'treasures',
				'part_number'         => 3,
				'title'               => 'Opening comments',
				'duration'            => 1,
				'part_type'           => 'openingComments',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
		);
		$db->assignmentRows = array(
			array(
				'id'              => 'assignment-own',
				'meeting_part_id' => 'part-own',
				'participant_id'  => 'participant-1',
				'role'            => 'speaker',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
			array(
				'id'              => 'assignment-other',
				'meeting_part_id' => 'part-other',
				'participant_id'  => 'participant-2',
				'role'            => 'speaker',
				'first_name'      => 'Other',
				'last_name'       => 'Person',
			),
			array(
				'id'              => 'assignment-derived-chairman',
				'meeting_part_id' => 'part-derived-chairman',
				'participant_id'  => 'participant-1',
				'role'            => 'chairman',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
		);
		$db->supportRows = array(
			array(
				'id'              => 'support-own-both',
				'meeting_week_id' => 'week-overview',
				'role'            => 'platform',
				'participant_id'  => 'participant-1',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
			array(
				'id'              => 'support-other',
				'meeting_week_id' => 'week-overview',
				'role'            => 'hallAttendant',
				'participant_id'  => 'participant-2',
				'first_name'      => 'Other',
				'last_name'       => 'Person',
			),
		);
		$db->serviceRows = array(
			array(
				'id'                        => 'service-own',
				'kind'                      => Service_Schedule::WEEKDAY_GROUP_LEAD,
				'slot_key'                  => '2030-W02',
				'assignment_date'           => '2030-01-11',
				'group_id'                  => 1,
				'participant_id'            => 'participant-1',
				'row_version'               => 4,
				'group_label'               => 'Group One',
				'group_active'              => 1,
				'group_deleted_at'          => null,
				'first_name'                => 'Example',
				'last_name'                 => 'Participant',
				'participant_active'        => 1,
				'is_elder'                  => 1,
				'is_ministerial_servant'    => 0,
				'join_date'                 => null,
				'leave_date'                => null,
				'away_periods'              => '[{"start":"2030-01-11","end":"2030-01-11","days":"both","note":""}]',
				'private_payload_encrypted' => null,
			),
		);
		$db->publicTalkRows = array(
			array(
				'id'                               => 'talk-overview',
				'date'                             => '2030-01-12',
				'talk_number'                      => 12,
				'title'                            => 'A Public Talk',
				'speaker_name'                     => '',
				'speaker_congregation'             => '',
				'speaker_email'                    => '',
				'speaker_payload_encrypted'        => null,
				'media_notes'                      => '',
				'notes'                            => '',
				'is_local'                         => 1,
				'speaker_participant_id'           => 'participant-2',
				'linked_speaker_first_name'        => 'Other',
				'linked_speaker_last_name'         => 'Person',
				'chairman_participant_id'          => 'participant-1',
				'chairman_first_name'              => 'Example',
				'chairman_last_name'               => 'Participant',
				'watchtower_reader_participant_id' => 'participant-1',
				'watchtower_reader_first_name'     => 'Example',
				'watchtower_reader_last_name'      => 'Participant',
				'song_number'                      => 45,
				'status'                           => 'cancelled',
				'row_version'                      => 7,
			),
		);
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-overview',
				'participant_id' => 'participant-1',
				'mode'           => 'participant',
				'scopes'         => 'schedule:read assignments:self',
			)
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$first    = Mobile::self_assignments( '2030-01-10', '2030-01-13' );
			$overview = $first['overview'];
			self::assertSame( 1, $overview['contractVersion'] );
			self::assertSame( 'Africa/Johannesburg', $overview['timezone'] );
			self::assertSame( '2030-01-10', $overview['today'] );
			self::assertSame( '2030-01-07', $overview['weekStart'] );
			self::assertSame( '2030-01-13', $overview['weekEnd'] );
			self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $overview['revision'] );
			foreach ( $overview['items'] as $item ) {
				self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $item['revision'] );
			}
			self::assertSame(
				array(
					'meeting:assignment-own',
					'support:support-own-both:midweek',
					'service:service-own',
					'talk:talk-overview:chairman',
					'talk:talk-overview:watchtower_reader',
					'support:support-own-both:weekend',
				),
				array_column( $overview['items'], 'id' )
			);
			self::assertSame( 2, $overview['counts']['today'] );
			self::assertSame( 1, $overview['counts']['restOfWeek'] );
			self::assertSame( 3, $overview['counts']['thisWeek'] );
			self::assertSame( 2, $overview['counts']['cancelled'] );
			self::assertSame( 1, $overview['counts']['needsReview'] );
			self::assertSame( 6, $overview['counts']['total'] );
			self::assertSame( 'needs_review', $overview['items'][2]['status'] );
			self::assertSame( 'cancelled', $overview['items'][3]['status'] );
			self::assertSame( 'Group One', $overview['items'][2]['contextLabel'] );
			self::assertNotContains( 'meeting:assignment-derived-chairman', array_column( $overview['items'], 'id' ) );

			$encoded_overview = wp_json_encode( $overview );
			self::assertStringNotContainsString( 'participant-1', $encoded_overview );
			self::assertStringNotContainsString( 'participant-2', $encoded_overview );
			self::assertStringNotContainsString( 'Other Person', $encoded_overview );
			self::assertStringNotContainsString( 'Another person private assignment', $encoded_overview );
			self::assertStringNotContainsString( 'participantId', $encoded_overview );
			self::assertStringNotContainsString( 'deviceId', $encoded_overview );
			self::assertStringNotContainsString( 'displayName', $encoded_overview );
			self::assertStringNotContainsString( 'participantName', $encoded_overview );

			$second = Mobile::self_assignments( '2030-01-10', '2030-01-13' );
			self::assertSame( $overview['revision'], $second['overview']['revision'] );
			self::assertSame( array_column( $overview['items'], 'revision' ), array_column( $second['overview']['items'], 'revision' ) );

			$GLOBALS['clm_test_now'] = '2030-01-10 01:30:00';
			$later_snapshot          = Mobile::self_assignments( '2030-01-10', '2030-01-13' )['overview'];
			self::assertNotSame( $overview['generatedAt'], $later_snapshot['generatedAt'] );
			self::assertSame( $overview['revision'], $later_snapshot['revision'] );

			$db->weekRows[0]['updated_at']          = '2030-01-10 01:25:00';
			$db->publicTalkRows[0]['row_version']   = 8;
			$private_version_change                 = Mobile::self_assignments( '2030-01-10', '2030-01-13' )['overview'];
			self::assertSame( $overview['revision'], $private_version_change['revision'] );

			$db->partRows[0]['title'] = 'Updated own meeting assignment';
			$changed                  = Mobile::self_assignments( '2030-01-10', '2030-01-13' )['overview'];
			self::assertSame( 'meeting:assignment-own', $changed['items'][0]['id'] );
			self::assertNotSame( $overview['items'][0]['revision'], $changed['items'][0]['revision'] );
			self::assertNotSame( $overview['revision'], $changed['revision'] );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                             = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile']   = $previous_profile;
			$GLOBALS['clm_test_timezone']                = $previous_timezone;
			$GLOBALS['clm_test_now']                     = $previous_now;
			Congregation_Profile::reset();
		}
	}

	/** The site calendar, not the device or UTC calendar, owns overview buckets. */
	public function test_mobile_self_assignment_overview_uses_site_timezone_and_monday_week_boundary(): void {
		$previous_timezone = $GLOBALS['clm_test_timezone'];
		$previous_now      = $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_timezone'] = 'Pacific/Kiritimati';
		$GLOBALS['clm_test_now']      = '2030-01-13 23:45:00';
		$method = new ReflectionMethod( Mobile::class, 'self_assignment_overview' );

		try {
			$overview = $method->invoke(
				null,
				'2030-01-13',
				'2030-01-14',
				array(),
				array(
					array(
						'assignmentId'       => 'assignment-rescheduled',
						'meetingDate'        => '2030-01-13',
						'nominalMeetingDate' => '2030-01-12',
						'title'              => 'Rescheduled assignment',
						'role'               => 'speaker',
						'roleLabel'          => 'Speaker',
						'cancelled'          => false,
						'rescheduled'        => true,
						'circuitVisit'       => true,
					),
				),
				array(
					array(
						'assignmentId'       => 'support-rescheduled',
						'meetingDate'        => '2030-01-13',
						'weekendDate'        => '2030-01-14',
						'nominalMeetingDate' => '2030-01-12',
						'role'               => 'platform',
						'roleLabel'          => 'Platform',
						'meetingScope'       => 'both',
						'cancelled'          => false,
						'rescheduled'        => true,
						'circuitVisit'       => true,
					),
				),
				array(
					array(
						'id'          => 'service-sunday',
						'date'        => '2030-01-13',
						'kind'        => Service_Schedule::WEEKDAY_GROUP_LEAD,
						'kindLabel'   => 'Field service host',
						'needsReview' => false,
						'version'     => 1,
						'groupLabel'  => 'Group One',
					),
					array(
						'id'          => 'service-monday',
						'date'        => '2030-01-14',
						'kind'        => Service_Schedule::WEEKDAY_GROUP_LEAD,
						'kindLabel'   => 'Field service host',
						'needsReview' => false,
						'version'     => 1,
						'groupLabel'  => 'Group One',
					),
				),
				array()
			);

			self::assertSame( 'Pacific/Kiritimati', $overview['timezone'] );
			self::assertSame( '2030-01-07', $overview['weekStart'] );
			self::assertSame( '2030-01-13', $overview['weekEnd'] );
			self::assertStringEndsWith( '+14:00', $overview['generatedAt'] );
			self::assertSame( array( 'today', 'today', 'today', 'upcoming', 'upcoming' ), array_column( $overview['items'], 'bucket' ) );
			$items_by_id = array_column( $overview['items'], null, 'id' );
			self::assertTrue( $items_by_id['meeting:assignment-rescheduled']['rescheduled'] );
			self::assertTrue( $items_by_id['meeting:assignment-rescheduled']['circuitVisit'] );
			self::assertSame( '2030-01-12', $items_by_id['meeting:assignment-rescheduled']['previousDate'] );
			self::assertTrue( $items_by_id['support:support-rescheduled:midweek']['rescheduled'] );
			self::assertSame( '2030-01-12', $items_by_id['support:support-rescheduled:midweek']['previousDate'] );
			self::assertFalse( $items_by_id['support:support-rescheduled:weekend']['rescheduled'] );
			self::assertFalse( $items_by_id['support:support-rescheduled:weekend']['circuitVisit'] );
			self::assertNull( $items_by_id['support:support-rescheduled:weekend']['previousDate'] );
			self::assertSame( 3, $overview['counts']['today'] );
			self::assertSame( 3, $overview['counts']['thisWeek'] );
			self::assertSame( 2, $overview['counts']['upcoming'] );
		} finally {
			$GLOBALS['clm_test_timezone'] = $previous_timezone;
			$GLOBALS['clm_test_now']      = $previous_now;
		}
	}

	/** Corrupt or unexpectedly dense data must not produce an unbounded app payload. */
	public function test_mobile_self_assignment_overview_fails_closed_above_its_occurrence_limit(): void {
		$service = array();
		for ( $index = 0; $index <= 1000; ++$index ) {
			$service[] = array(
				'id'          => 'service-limit-' . $index,
				'date'        => '2030-01-10',
				'kind'        => Service_Schedule::WEEKDAY_GROUP_LEAD,
				'kindLabel'   => 'Field service host',
				'needsReview' => false,
				'version'     => 1,
				'groupLabel'  => 'Group One',
			);
		}

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'overview is too large' );
		( new ReflectionMethod( Mobile::class, 'self_assignment_overview' ) )->invoke(
			null,
			'2030-01-10',
			'2030-01-10',
			array(),
			array(),
			array(),
			$service,
			array()
		);
	}

	/** Public-talk controls reflect live WordPress authority, not only stored device scope. */
	/** Support-roster managers get the WordPress weekly message blocks; nobody else does. */
	public function test_mobile_schedule_attaches_wordpress_support_copy_blocks_only_for_roster_managers(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$previous_wpdb   = $GLOBALS['wpdb'];
		$previous_user   = $GLOBALS['clm_test_users'][17];
		$group_cache     = new ReflectionProperty( Access::class, 'group_cache' );
		$previous_groups = $group_cache->getValue();
		$groups          = $previous_groups;
		$groups[17]      = array( 1 );

		$db              = new MobileReadSafetyWpdb();
		$db->supportRows = array(
			array(
				'id'              => 'support-hall',
				'meeting_week_id' => 'week-1',
				'role'            => 'hallAttendant',
				'participant_id'  => 'participant-1',
				'first_name'      => 'Ann',
				'last_name'       => 'Smith',
			),
			array(
				'id'              => 'support-sound',
				'meeting_week_id' => 'week-1',
				'role'            => 'soundControl1',
				'participant_id'  => 'participant-2',
				'first_name'      => 'Bob',
				'last_name'       => 'Jones',
			),
		);
		$device_property->setValue(
			null,
			array(
				'id'     => 'device-support-copy',
				'mode'   => 'admin',
				'scopes' => 'schedule:read support-roster:candidates support-roster:swap',
			)
		);
		$group_cache->setValue( null, $groups );
		$GLOBALS['wpdb']               = $db;
		$GLOBALS['clm_test_users'][17] = new WP_User(
			17,
			array(),
			array(
				Capabilities::ACCESS_CONSOLE        => true,
				Capabilities::MANAGE_SUPPORT_ROSTER => true,
			)
		);

		try {
			$copy = Mobile::schedule( '2030-01-01', '2030-01-31' )['weeks'][0]['supportCopy'];
			self::assertIsArray( $copy );
			self::assertSame( array( 'security', 'sound' ), array_column( $copy['sections'], 'key' ) );
			$sections = array_column( $copy['sections'], null, 'key' );
			self::assertSame( 'Security', $sections['security']['label'] );
			self::assertSame( 1, $sections['security']['assigned'] );
			self::assertGreaterThan( 1, $sections['security']['total'] );
			self::assertStringContainsString( "*SECURITY*\n- Hall attendant: Ann Smith\n", $sections['security']['message'] );
			self::assertStringContainsString( ': UNASSIGNED', $sections['security']['message'] );
			self::assertStringNotContainsString( 'Bob Jones', $sections['security']['message'] );
			self::assertStringContainsString( '- Sound operator 1: Bob Jones', $sections['sound']['message'] );
			self::assertStringNotContainsString( 'Ann Smith', $sections['sound']['message'] );
			self::assertStringContainsString( '*Support assignments — week of JANUARY 3*', $copy['message'] );
			self::assertStringContainsString( 'Ann Smith', $copy['message'] );
			self::assertStringContainsString( 'Bob Jones', $copy['message'] );
			self::assertFalse( $copy['complete'] );

			// Without the roster capability the copy text is withheld.
			$GLOBALS['clm_test_users'][17] = new WP_User( 17, array(), array( Capabilities::ACCESS_CONSOLE => true ) );
			self::assertNull( Mobile::schedule( '2030-01-01', '2030-01-31' )['weeks'][0]['supportCopy'] );

			// A device without the support-roster swap scope never gets it either.
			$GLOBALS['clm_test_users'][17] = new WP_User(
				17,
				array(),
				array(
					Capabilities::ACCESS_CONSOLE        => true,
					Capabilities::MANAGE_SUPPORT_ROSTER => true,
				)
			);
			$device_property->setValue(
				null,
				array(
					'id'             => 'device-participant',
					'participant_id' => 'participant-1',
					'mode'           => 'participant',
					'scopes'         => 'schedule:read assignments:self',
				)
			);
			self::assertNull( Mobile::schedule( '2030-01-01', '2030-01-31' )['weeks'][0]['supportCopy'] );
		} finally {
			$device_property->setValue( null, $previous_device );
			$group_cache->setValue( null, $previous_groups );
			$GLOBALS['clm_test_users'][17] = $previous_user;
			$GLOBALS['wpdb']               = $previous_wpdb;
		}
	}

	/** A week with one cancelled meeting: new apps get a flag for each, older ones the held meeting and a line about the other. */
	public function test_mobile_schedule_tells_every_app_which_meeting_an_event_cancels(): void {
		$device_property  = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device  = $device_property->getValue();
		$previous_wpdb    = $GLOBALS['wpdb'];
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$fixture          = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-schedule-participant-v1.json' ), true, 64, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
		$db               = new MobileReadSafetyWpdb();
		$db->weekRows     = array(
			array(
				'id'            => 'week-1',
				'week_date'     => 'JANUARY 7-13',
				'month'         => 1,
				'year'          => 2030,
				'bible_reading' => 'Genesis 3-4',
				'updated_at'    => '2030-01-07 00:00:00',
			),
		);
		$db->partRows     = array(
			array(
				'id'                 => 'part-1',
				'meeting_week_id'    => 'week-1',
				'section'            => 'treasures',
				'part_number'        => 1,
				'title'              => 'Opening',
				'duration'           => null,
				'part_type'          => 'openingComments',
				'requires_assistant' => 0,
				'delegated'          => 0,
				'song_number'         => null,
				'start_time_override' => null,
				'sort_order'         => 1,
			),
		);
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-1',
				'mode'           => 'participant',
				'participant_id' => 'participant-1',
				'scopes'         => 'schedule:read',
			)
		);
		$GLOBALS['clm_test_congregation_profile'] = array();
		// What an older app is told of an unpublished month is in ScheduleDraftsMobileTest.
		$db->publishedMonths                      = array( 'midweek' => array( '2030-01' ) );
		$GLOBALS['wpdb']                          = $db;
		$week                                     = static function ( int $midweek, int $weekend, ?string $meetings ) use ( $db ): array {
			$db->eventRows = array(
				array(
					'id'                    => 'event-1',
					'type'                  => 'assembly',
					'label'                 => 'Circuit assembly',
					'start_date'            => '2030-01-12',
					'end_date'              => '2030-01-12',
					'circuit_overseer_name' => null,
					'service_talk_title'    => null,
					'closing_song_number'   => null,
					'cancels_midweek'       => $midweek,
					'cancels_weekend'       => $weekend,
				),
			);
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
			return Mobile::schedule( '2030-01-07', '2030-01-13', null, null, $meetings )['weeks'][0];
		};

		try {
			$held          = $week( 0, 0, '1' );
			$weekend_off   = $week( 0, 1, '1' );
			$midweek_off   = $week( 1, 0, '1' );
			$both_off      = $week( 1, 1, '1' );
			$flags         = static fn( array $item ): array => array( $item['cancelled'], $item['midweekCancelled'], $item['weekendCancelled'], $item['bibleReading'], count( $item['parts'] ) );
			self::assertSame( array( false, false, false, 'Genesis 3-4', 1 ), $flags( $held ) );
			self::assertSame( array( false, false, true, 'Genesis 3-4', 1 ), $flags( $weekend_off ) );
			self::assertSame( array( false, true, false, 'Genesis 3-4', 1 ), $flags( $midweek_off ) );
			self::assertSame( array( true, true, true, 'Genesis 3-4', 1 ), $flags( $both_off ) );

			// An older app never hears of a cancelled week while one meeting is held.
			self::assertSame( array( false, false, true, 'Genesis 3-4 (no weekend meeting this week: Circuit assembly)', 1 ), $flags( $week( 0, 1, null ) ) );
			self::assertSame( array( false, true, false, 'No midweek meeting this week: Circuit assembly', 0 ), $flags( $week( 1, 0, null ) ) );
			self::assertSame( $held, $week( 0, 0, null ) );
			self::assertSame( $both_off, $week( 1, 1, null ) );
			// It reads the same keys as before, plus the two flags.
			self::assertSame( array_keys( $fixture['weeks'][0] ), array_keys( $week( 1, 0, null ) ) );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
		}
	}

	/** Support changes follow the support roster's own archive and authority, as PUT /support-roster/assignment-slots does, not the meeting programme's. */
	public function test_mobile_schedule_projects_the_support_rosters_own_edit_policy(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$previous_wpdb   = $GLOBALS['wpdb'];
		$previous_user   = $GLOBALS['clm_test_users'][17];
		$group_cache     = new ReflectionProperty( Access::class, 'group_cache' );
		$previous_groups = $group_cache->getValue();
		$groups          = $previous_groups;
		$groups[17]      = array( 1 );

		$db           = new MobileReadSafetyWpdb();
		$db->weekRows = array(
			array(
				'id'            => 'week-support-policy',
				'week_date'     => 'JANUARY 7-13',
				'month'         => 1,
				'year'          => 2030,
				'bible_reading' => 'Genesis 3-4',
				'updated_at'    => '2030-01-07 00:00:00',
			),
		);
		// Held roles: one enabled, one disabled in settings, one removed from them.
		$db->supportRows = array(
			array(
				'id'              => 'support-hall',
				'meeting_week_id' => 'week-support-policy',
				'role'            => 'hallAttendant',
				'participant_id'  => 'participant-1',
				'first_name'      => 'Ann',
				'last_name'       => 'Smith',
			),
			array(
				'id'              => 'support-sound',
				'meeting_week_id' => 'week-support-policy',
				'role'            => 'soundControl1',
				'participant_id'  => 'participant-2',
				'first_name'      => 'Bob',
				'last_name'       => 'Jones',
			),
			array(
				'id'              => 'support-retired',
				'meeting_week_id' => 'week-support-policy',
				'role'            => 'retiredRole',
				'participant_id'  => 'participant-3',
				'first_name'      => 'Cy',
				'last_name'       => 'Old',
			),
		);
		$previous_profile                          = $GLOBALS['clm_test_congregation_profile'];
		$support_roles                             = Congregation_Profile::defaults()['supportRoles'];
		$support_roles['soundControl1']['enabled'] = false;
		$GLOBALS['clm_test_congregation_profile']  = array( 'supportRoles' => $support_roles );
		Congregation_Profile::reset();
		$support_manager = array(
			Capabilities::ACCESS_CONSOLE        => true,
			Capabilities::MANAGE_SUPPORT_ROSTER => true,
		);
		$both_managers   = $support_manager + array( Capabilities::MANAGE_MEETING_PROGRAM => true );
		$both_scopes     = 'schedule:read schedule:candidates schedule:swap support-roster:candidates support-roster:swap';
		$week            = static function ( string $mode, string $scopes, array $capabilities ) use ( $device_property ): array {
			$device_property->setValue(
				null,
				array(
					'id'             => 'device-support-policy',
					'participant_id' => 'participant-1',
					'mode'           => $mode,
					'scopes'         => $scopes,
				)
			);
			$GLOBALS['clm_test_users'][17] = new WP_User( 17, array(), $capabilities );
			Support_Digests::reset_operational_week_cache();
			return Mobile::schedule( '2030-01-07', '2030-01-13' )['weeks'][0];
		};
		$group_cache->setValue( null, $groups );
		$GLOBALS['wpdb'] = $db;

		try {
			// A support coordinator without the meeting programme: its meetings are view-only, its support is not.
			$support_only = $week( 'admin', 'schedule:read support-roster:candidates support-roster:swap', $support_manager );
			self::assertSame( '2030-01', $support_only['scheduleMonth'] );
			self::assertFalse( $support_only['canEdit'] );
			self::assertSame( 'device_read_only', $support_only['actionReasonCode'] );
			self::assertSame(
				array(
					'canEdit'          => true,
					'canClear'         => true,
					'actionReasonCode' => null,
					'actionReason'     => null,
				),
				$support_only['supportPolicy']
			);
			// Each held role says whether it can still take a new name: a disabled or removed one can only be cleared.
			self::assertSame(
				array(
					'hallAttendant' => true,
					'soundControl1' => false,
					'retiredRole'   => false,
				),
				array_column( $support_only['supportAssignments'], 'roleEnabled', 'role' )
			);

			// An archived schedule month leaves its support roster open.
			$db->archivedMonths = array( 'scheduleArchivedMonths' => array( '2030-01' ) );
			$schedule_archived  = $week( 'admin', $both_scopes, $both_managers );
			self::assertTrue( $schedule_archived['archived'] );
			self::assertFalse( $schedule_archived['canEdit'] );
			self::assertSame( 'schedule_month_archived', $schedule_archived['actionReasonCode'] );
			self::assertTrue( $schedule_archived['supportPolicy']['canEdit'] );
			self::assertTrue( $schedule_archived['supportPolicy']['canClear'] );
			self::assertNull( $schedule_archived['supportPolicy']['actionReasonCode'] );

			// An archived support month refuses support changes while its schedule stays open.
			$db->archivedMonths = array( 'supportArchivedMonths' => array( '2030-01' ) );
			$support_archived   = $week( 'admin', $both_scopes, $both_managers );
			self::assertFalse( $support_archived['archived'] );
			self::assertTrue( $support_archived['canEdit'] );
			self::assertSame(
				array(
					'canEdit'          => false,
					'canClear'         => false,
					'actionReasonCode' => 'support_month_archived',
					'actionReason'     => 'The support roster for this month is archived, so nobody can change it. To open it again, go to Support Roster in WordPress, choose View archived months, then Restore month.',
				),
				$support_archived['supportPolicy']
			);

			// A cancelled week takes nobody new, but a kept assignment can still be cleared, as in WordPress.
			$db->archivedMonths = array();
			$db->eventRows      = array(
				array(
					'id'                    => 'assembly-support-policy',
					'type'                  => 'assembly',
					'label'                 => 'Circuit assembly',
					'start_date'            => '2030-01-12',
					'end_date'              => '2030-01-13',
					'circuit_overseer_name' => null,
					'service_talk_title'    => null,
					'closing_song_number'   => null,
				),
			);
			$cancelled          = $week( 'admin', $both_scopes, $both_managers );
			self::assertTrue( $cancelled['cancelled'] );
			self::assertSame(
				array(
					'canEdit'          => false,
					'canClear'         => true,
					'actionReasonCode' => 'support_week_cancelled',
					'actionReason'     => 'This meeting week is cancelled. Existing support assignments can be cleared, but nobody new can be assigned.',
				),
				$cancelled['supportPolicy']
			);
			$db->eventRows = array();

			// Without the WordPress capability, the device's scope, or an admin connection, support is
			// view-only, and the support archive is never read: nobody else's schedule depends on it.
			$view_only            = array(
				'canEdit'          => false,
				'canClear'         => false,
				'actionReasonCode' => 'device_read_only',
				'actionReason'     => 'This connected device has view-only access to support assignments.',
			);
			$db->archivedMonths   = array( 'supportArchivedMonths' => array( '2030-01' ) );
			$db->settingReads     = array();
			$meeting_manager_only = array(
				Capabilities::ACCESS_CONSOLE         => true,
				Capabilities::MANAGE_MEETING_PROGRAM => true,
			);
			self::assertSame( $view_only, $week( 'admin', $both_scopes, $meeting_manager_only )['supportPolicy'] );
			self::assertSame( $view_only, $week( 'admin', 'schedule:read schedule:candidates schedule:swap', $both_managers )['supportPolicy'] );
			self::assertSame( $view_only, $week( 'participant', 'schedule:read assignments:self', $both_managers )['supportPolicy'] );
			self::assertContains( 'scheduleArchivedMonths', $db->settingReads );
			self::assertNotContains( 'supportArchivedMonths', $db->settingReads );

			// Nor does a support manager's range without weeks.
			$db->settingReads = array();
			$db->weekRows     = array();
			$device_property->setValue( null, array( 'id' => 'device-support-policy', 'mode' => 'admin', 'scopes' => $both_scopes ) );
			$GLOBALS['clm_test_users'][17] = new WP_User( 17, array(), $both_managers );
			self::assertSame( array(), Mobile::schedule( '2030-01-07', '2030-01-13' )['weeks'] );
			self::assertNotContains( 'supportArchivedMonths', $db->settingReads );
		} finally {
			$device_property->setValue( null, $previous_device );
			$group_cache->setValue( null, $previous_groups );
			$GLOBALS['clm_test_users'][17]            = $previous_user;
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
		}
	}

	public function test_mobile_schedule_projects_live_public_talk_mutation_authority(): void {
		$device_property = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device = $device_property->getValue();
		$previous_wpdb   = $GLOBALS['wpdb'];
		$previous_user   = $GLOBALS['clm_test_users'][17];
		$group_cache     = new ReflectionProperty( Access::class, 'group_cache' );
		$previous_groups = $group_cache->getValue();
		$groups          = $previous_groups;
		$groups[17]      = array( 1 );

		$device_property->setValue(
			null,
			array(
				'id'     => 'device-public-talk-policy',
				'mode'   => 'admin',
				'scopes' => 'schedule:read public-talks:candidates public-talks:swap',
			)
		);
		$group_cache->setValue( null, $groups );
		$GLOBALS['wpdb']               = new MobileReadSafetyWpdb();
		$GLOBALS['clm_test_users'][17] = new WP_User(
			17,
			array(),
			array( Capabilities::MANAGE_PUBLIC_TALKS => true )
		);

		try {
			$allowed = Mobile::schedule( '2030-01-01', '2030-01-31' );
			self::assertTrue( $allowed['canManagePublicTalks'] );
			// The phone offers the schedule PDF only to the same managers, and only with a plugin that has it.
			self::assertTrue( $allowed['canExportPublicTalks'] );
			// The programme screen is offered only by a plugin that has its route.
			self::assertTrue( $allowed['canManagePublicTalkProgramme'] );

			$GLOBALS['clm_test_users'][17] = new WP_User( 17 );
			$revoked                       = Mobile::schedule( '2030-01-01', '2030-01-31' );
			self::assertFalse( $revoked['canManagePublicTalks'] );
			self::assertFalse( $revoked['canExportPublicTalks'] );
			self::assertFalse( $revoked['canManagePublicTalkProgramme'] );
		} finally {
			$device_property->setValue( null, $previous_device );
			$group_cache->setValue( null, $previous_groups );
			$GLOBALS['clm_test_users'][17] = $previous_user;
			$GLOBALS['wpdb']               = $previous_wpdb;
		}
	}

	/**
	 * GET /schedule with classrooms=1 lists every classroom's slots, a ministry
	 * student talk's too. Without it an older app, which shows no room and saves
	 * into the main hall, gets no empty auxiliary slot, and a filled one
	 * read-only with the room beside the name.
	 */
	public function test_mobile_schedule_offers_auxiliary_slots_only_to_apps_that_know_classrooms(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-schedule-classrooms-v1.json' ), true, 64, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
		$answer  = $this->classroomScheduleAnswer( 'admin', '1' );

		self::assertSame(
			array(
				'key'   => 'classrooms',
				'value' => '1',
			),
			$fixture['routes']['schedule']['classroomsQuery']
		);
		self::assertSame(
			array(
				'key'   => 'slips',
				'value' => '1',
			),
			$fixture['routes']['schedule']['slipsQuery']
		);
		self::assertSame(
			array(
				'key'   => 'meetings',
				'value' => '1',
			),
			$fixture['routes']['schedule']['meetingsQuery']
		);
		self::assertSame(
			array(
				'key'   => 'drafts',
				'value' => '1',
			),
			$fixture['routes']['schedule']['draftsQuery']
		);
		self::assertStringContainsString(
			"Mobile::schedule_response( \$request->get_param( 'from' ), \$request->get_param( 'to' ), \$request->get_param( 'classrooms' ), \$request->get_param( 'slips' ), \$request->get_param( 'meetings' ), \$request->get_param( 'drafts' ) )",
			(string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Plugin source.
		);
		self::assertStringContainsString(
			"Controller::body( \$request, array( '" . implode( "', '", $fixture['routes']['swap']['bodyKeys'] ) . "' ), 4096 )",
			(string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Plugin source.
		);
		self::assertSame( array_keys( $answer ), array_keys( $fixture['schedule'] ) );
		self::assertSame( 2, $answer['classroomCount'] );
		self::assertSame( 2, $fixture['schedule']['classroomCount'] );
		self::assertSame( $answer['weeks'], $fixture['schedule']['weeks'] );
		self::assertSame( $answer['unpublishedMonths'], $fixture['schedule']['unpublishedMonths'] );
		self::assertSame( $answer['drafts'], $fixture['schedule']['drafts'] );
		$parts = array_column( $answer['weeks'][0]['parts'], null, 'id' );
		$slots = static fn( string $part ): array => array_map(
			static fn( array $slot ): array => array( $slot['classroom'], $slot['role'], $slot['assignment']['displayName'] ?? null, $slot['canChange'], $slot['canClear'] ),
			$parts[ $part ]['assignmentSlots']
		);
		self::assertSame(
			array(
				array( 'main', 'chairman', 'Alex Example', true, true ),
				array( 'aux_1', 'counselor', 'Jordan Example', true, true ),
			),
			$slots( 'part-chairman' )
		);
		self::assertSame(
			array(
				array( 'main', 'student', 'Thandi Test', true, true ),
				array( 'aux_1', 'student', null, true, false ),
			),
			$slots( 'part-bible-reading' )
		);
		// A ministry talk is a student part, so it runs in every classroom.
		self::assertSame(
			array(
				array( 'main', 'speaker', 'Casey Example', true, true ),
				array( 'aux_1', 'speaker', 'Riley Example', true, true ),
			),
			$slots( 'part-ministry-talk' )
		);
		// Someone in a classroom that is no longer used stays visible and can only be cleared.
		self::assertSame(
			array(
				array( 'main', 'student', null, true, false ),
				array( 'main', 'assistant', null, true, false ),
				array( 'aux_1', 'student', null, true, false ),
				array( 'aux_1', 'assistant', null, true, false ),
				array( 'aux_2', 'student', 'Morgan Example', false, true ),
			),
			$slots( 'part-demonstration' )
		);
		self::assertSame( array( array( 'main', 'speaker', null, true, false ) ), $slots( 'part-living' ) );

		foreach ( array( null, '', '0', 'true', '1.0', array( '1' ) ) as $value ) {
			$older = $this->classroomScheduleAnswer( 'admin', $value );
			self::assertSame( $fixture['olderAppParts'], $older['weeks'][0]['parts'] );
			// Only the slots and names differ: the week is the same week.
			self::assertSame( $answer['weeks'][0]['rowVersion'], $older['weeks'][0]['rowVersion'] );
			unset( $older['weeks'][0]['parts'] );
			$same = $answer;
			unset( $same['weeks'][0]['parts'] );
			self::assertSame( $same, $older );
		}
		foreach ( $fixture['olderAppParts'] as $part ) {
			$main = array_values( array_filter( $parts[ $part['id'] ]['assignmentSlots'], static fn( array $slot ): bool => 'main' === $slot['classroom'] ) );
			self::assertSame( $main, array_values( array_filter( $part['assignmentSlots'], static fn( array $slot ): bool => 'main' === $slot['classroom'] ) ) );
			foreach ( $part['assignmentSlots'] as $slot ) {
				if ( 'main' === $slot['classroom'] ) {
					continue;
				}
				self::assertNotNull( $slot['assignment'] );
				self::assertFalse( $slot['canChange'] );
				self::assertFalse( $slot['canClear'] );
				self::assertSame( 'assignment_read_only', $slot['actionReasonCode'] );
				self::assertStringEndsWith( 'aux_1' === $slot['classroom'] ? ' (Auxiliary classroom 1)' : ' (Auxiliary classroom 2)', $slot['assignment']['displayName'] );
				self::assertContains( $slot['assignment'], $part['assignments'] );
			}
		}
	}

	/** A Counselor part had a speaker in the main hall before auxiliary classrooms; every app can clear him. */
	public function test_a_phone_can_only_clear_the_speaker_of_an_old_counselor_part(): void {
		$slots  = new ReflectionMethod( Mobile::class, 'assignment_slots' );
		$part   = array(
			'partType'          => 'counselor',
			'section'           => 'treasures',
			'requiresAssistant' => false,
			'assignments'       => array(
				array(
					'id'          => 'assignment-old-counselor',
					'classroom'   => 'main',
					'role'        => 'speaker',
					'displayName' => 'Casey Example',
				),
			),
		);
		$policy = array(
			'canEdit'          => true,
			'canClear'         => true,
			'actionReasonCode' => null,
			'actionReason'     => null,
		);
		foreach ( array( true, false ) as $knows_classrooms ) {
			$left = $slots->invoke( null, $part, $policy, 1, true, $knows_classrooms );
			self::assertCount( 1, $left );
			self::assertFalse( $left[0]['canChange'] );
			self::assertTrue( $left[0]['canClear'] );
			self::assertSame( 'This is no longer part of the schedule. The name can only be cleared.', $left[0]['actionReason'] );
		}
		$read_only = $slots->invoke( null, $part, array( 'canEdit' => false, 'canClear' => false ) + $policy, 1, true, true );
		self::assertFalse( $read_only[0]['canClear'] );
		self::assertSame( 'This saved assignment cannot be changed from the app.', $read_only[0]['actionReason'] );
	}

	/** An app from before the slips keeps the whole answer on the phone, so it is sent none. */
	public function test_students_slips_go_only_to_an_app_that_asks_for_them(): void {
		self::assertNotEmpty( $this->classroomScheduleAnswer( 'admin', '1' )['weeks'][0]['studentSlips'] );
		foreach ( array( null, '', '0', 'true', 1 ) as $slips ) {
			self::assertArrayNotHasKey( 'studentSlips', $this->classroomScheduleAnswer( 'admin', '1', $slips )['weeks'][0] );
		}
		self::assertArrayNotHasKey( 'studentSlips', $this->classroomScheduleAnswer( 'participant', '1' )['weeks'][0] );
	}

	/** A phone that may not change the schedule is told that, not to update its app. */
	public function test_older_view_only_apps_see_who_is_in_which_classroom(): void {
		$older = array_column( $this->classroomScheduleAnswer( 'participant', null )['weeks'][0]['parts'], null, 'id' );
		self::assertSame(
			array( 'Casey Example', 'Riley Example (Auxiliary classroom 1)' ),
			array_map( static fn( array $slot ): string => $slot['assignment']['displayName'], $older['part-ministry-talk']['assignmentSlots'] )
		);
		self::assertSame( array( 'device_read_only', 'device_read_only' ), array_column( $older['part-ministry-talk']['assignmentSlots'], 'actionReasonCode' ) );
		self::assertCount( 1, $older['part-bible-reading']['assignmentSlots'] );
	}

	/** GET /assignments of the auxiliary classroom's counselor, as both apps read it. */
	public function test_a_counselors_own_assignments_equal_the_shared_fixture(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-schedule-classrooms-v1.json' ), true, 64, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
		$answer  = $this->classroomWeekAnswer( 'participant', 'participant-counselor', static fn(): array => Mobile::self_assignments( '2030-01-01', '2030-01-31' ) );
		self::assertSame( json_decode( (string) wp_json_encode( $answer ), true ), $fixture['counselorAssignments'] );
	}

	/** GET /assignments of the student in the auxiliary classroom: with the study point, which GET /schedule never has. */
	public function test_a_students_own_assignments_have_the_study_point_and_equal_the_shared_fixture(): void {
		$json    = (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-schedule-classrooms-v1.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
		$fixture = json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
		$answer  = $this->classroomWeekAnswer( 'participant', 'participant-riley', static fn(): array => Mobile::self_assignments( '2030-01-01', '2030-01-31' ) );
		$answer  = json_decode( (string) wp_json_encode( $answer ), true );
		self::assertSame( $answer, $fixture['studentAssignments'] );
		self::assertSame( 'th study 7', $answer['assignments'][0]['studyPoint'] );
		self::assertSame( 'th study 7', $answer['overview']['items'][0]['studyPoint'] );
		self::assertStringNotContainsString( 'studyPoint', (string) wp_json_encode( $this->classroomScheduleAnswer( 'participant', '1' ) ) );
		self::assertStringNotContainsString( 'studyPoint', (string) wp_json_encode( $this->classroomScheduleAnswer( 'admin', '1' ) ) );

		// The item's revision stands for the assignment itself, and stays what it was before there was a study point.
		$item = $answer['overview']['items'][0];
		$hash = $item['revision'];
		unset( $item['revision'], $item['studyPoint'] );
		self::assertSame( $hash, hash( 'sha256', (string) wp_json_encode( $item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
	}

	/** The student has the study point in an ordinary and in a circuit-visit week; the assistant never does. */
	public function test_the_study_point_is_the_students_and_not_the_assistants(): void {
		$row     = static fn( string $id, string $role, ?string $study_point ): array => array(
			'id'              => $id,
			'meeting_part_id' => 'part-demonstration',
			'participant_id'  => 'participant-self',
			'role'            => $role,
			'classroom'       => 'main',
			'meeting_week_id' => 'week-1',
			'section'         => 'ministry',
			'part_number'     => 5,
			'title'           => 'Starting a Conversation',
			'part_type'       => 'conversation',
			'study_point'     => $study_point,
		);
		$entries = new ReflectionMethod( Mobile::class, 'self_week_meeting_entries' );
		$own     = static fn( array $rows, ?array $program ): array => array_column( $entries->invoke( null, 'week-1', $rows, $program ), 'studyPoint', 'assignmentId' );
		self::assertSame(
			array(
				'student'   => 'lmd lesson 1 point 3',
				'assistant' => null,
				'none'      => null,
			),
			$own( array( $row( 'student', 'student', 'lmd lesson 1 point 3' ), $row( 'assistant', 'assistant', 'lmd lesson 1 point 3' ), $row( 'none', 'student', null ) ), null )
		);

		$previous        = $GLOBALS['wpdb'];
		$db              = new MobileReadSafetyWpdb();
		$part            = static fn( string $id, string $section, int $number, string $title, string $type, ?string $study_point = null ): array => array(
			'id'                  => $id,
			'meeting_week_id'     => 'week-1',
			'section'             => $section,
			'part_number'         => $number,
			'title'               => $title,
			'duration'            => null,
			'part_type'           => $type,
			'requires_assistant'  => (int) ( 'conversation' === $type ),
			'delegated'           => 0,
			'song_number'         => null,
			'start_time_override' => null,
			'study_point'         => $study_point,
		);
		$db->partRows    = array(
			$part( 'part-demonstration', 'ministry', 5, 'Starting a Conversation', 'conversation', 'lmd lesson 1 point 3' ),
			$part( 'part-cbs', 'living', 8, 'Congregation Bible Study', 'cbs' ),
			$part( 'part-concluding', 'living', 9, 'Concluding Comments', 'concludingComments' ),
			$part( 'part-song', 'living', 10, 'Song 5 and Prayer', 'song' ),
			$part( 'part-prayer', 'living', 11, 'Closing Prayer', 'prayer' ),
		);
		$GLOBALS['wpdb'] = $db;
		try {
			self::assertSame(
				array(
					'student'   => 'lmd lesson 1 point 3',
					'assistant' => null,
				),
				$own(
					array( $row( 'student', 'student', 'lmd lesson 1 point 3' ), $row( 'assistant', 'assistant', 'lmd lesson 1 point 3' ) ),
					array(
						'circuitOverseerName' => 'Alex Example',
						'serviceTalkTitle'    => 'A Talk',
						'closingSongNumber'   => 5,
					)
				)
			);
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}
	}

	/**
	 * GET /schedule of a two-classroom week for one kind of phone.
	 *
	 * @return array<string,mixed>
	 */
	private function classroomScheduleAnswer( string $mode, mixed $classrooms, mixed $slips = '1' ): array {
		return $this->classroomWeekAnswer( $mode, 'participant-self', static fn(): array => Mobile::schedule_response( '2030-01-01', '2030-01-31', $classrooms, $slips ) );
	}

	/**
	 * What [$read] answers for a two-classroom week, on one person's phone.
	 *
	 * @param callable():array<string,mixed> $read
	 * @return array<string,mixed>
	 */
	private function classroomWeekAnswer( string $mode, string $participant_id, callable $read ): array {
		$part       = static fn( string $id, string $section, int $number, string $title, ?int $duration, string $type, int $assistant = 0, ?string $study_point = null ): array => array(
			'id'                  => $id,
			'study_point'         => $study_point,
			'meeting_week_id'     => 'week-fixture-1',
			'section'             => $section,
			'part_number'         => $number,
			'title'               => $title,
			'duration'            => $duration,
			'part_type'           => $type,
			'requires_assistant'  => $assistant,
			'delegated'           => 0,
			'song_number'         => null,
			'start_time_override' => null,
		);
		$assignment = static fn( string $id, string $part_id, string $participant, string $role, string $classroom, string $first, string $last ): array => array(
			'id'              => $id,
			'meeting_part_id' => $part_id,
			'participant_id'  => $participant,
			'role'            => $role,
			'classroom'       => $classroom,
			'created_at'      => '2030-01-01 00:00:00',
			'first_name'      => $first,
			'last_name'       => $last,
		);
		$db                 = new MobileReadSafetyWpdb();
		$db->classroomCount = 2;
		$db->publishedMonths = array_fill_keys( array( 'midweek', 'support', 'service', 'publicTalks' ), array( '2030-01' ) );
		$db->weekRows       = array(
			array(
				'id'            => 'week-fixture-1',
				'week_date'     => 'JANUARY 10',
				'month'         => 1,
				'year'          => 2030,
				'bible_reading' => 'Genesis 1-2',
				'updated_at'    => '2030-01-01 00:00:00',
			),
		);
		$db->partRows       = array(
			$part( 'part-chairman', 'treasures', 0, 'Chairman', null, 'chairman' ),
			$part( 'part-bible-reading', 'treasures', 3, 'Bible Reading', 4, 'bibleReading', 0, 'th study 10' ),
			$part( 'part-ministry-talk', 'ministry', 4, 'Talk', 4, 'talk', 0, 'th study 7' ),
			$part( 'part-demonstration', 'ministry', 5, 'Starting a Conversation', 3, 'conversation', 1, 'lmd lesson 1 point 3' ),
			$part( 'part-living', 'living', 7, 'Local Needs', 15, 'discussion' ),
		);
		$db->assignmentRows = array(
			$assignment( 'assignment-counselor', 'part-chairman', 'participant-counselor', 'counselor', 'aux_1', 'Jordan', 'Example' ),
			$assignment( 'assignment-chairman', 'part-chairman', 'participant-chairman', 'chairman', 'main', 'Alex', 'Example' ),
			$assignment( 'assignment-reading', 'part-bible-reading', 'participant-self', 'student', 'main', 'Thandi', 'Test' ),
			$assignment( 'assignment-talk-aux-1', 'part-ministry-talk', 'participant-riley', 'speaker', 'aux_1', 'Riley', 'Example' ),
			$assignment( 'assignment-talk', 'part-ministry-talk', 'participant-student', 'speaker', 'main', 'Casey', 'Example' ),
			$assignment( 'assignment-demo-aux-2', 'part-demonstration', 'participant-morgan', 'student', 'aux_2', 'Morgan', 'Example' ),
		);
		$device_property    = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device    = $device_property->getValue();
		$previous_wpdb      = $GLOBALS['wpdb'];
		$previous_user      = $GLOBALS['clm_test_users'][17];
		$group_cache        = new ReflectionProperty( Access::class, 'group_cache' );
		$previous_groups    = $group_cache->getValue();
		$previous_profile   = $GLOBALS['clm_test_congregation_profile'];
		$previous_timezone  = $GLOBALS['clm_test_timezone'];
		$previous_now       = $GLOBALS['clm_test_now'];
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-classrooms',
				'mode'           => $mode,
				'participant_id' => $participant_id,
				'scopes'         => 'admin' === $mode ? 'schedule:read schedule:candidates schedule:swap' : 'schedule:read assignments:self',
			)
		);
		$group_cache->setValue( null, array( 17 => array( 1 ) ) + $previous_groups );
		$GLOBALS['clm_test_users'][17]            = new WP_User(
			17,
			array(),
			array(
				Capabilities::ACCESS_CONSOLE         => true,
				Capabilities::MANAGE_MEETING_PROGRAM => true,
			)
		);
		$GLOBALS['wpdb']                          = $db;
		$GLOBALS['clm_test_congregation_profile'] = array( 'congregationName' => 'Riverside Congregation' );
		$GLOBALS['clm_test_timezone']             = 'Africa/Johannesburg';
		$GLOBALS['clm_test_now']                  = '2030-01-09 08:30:00';
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
		try {
			return $read();
		} finally {
			$device_property->setValue( null, $previous_device );
			$group_cache->setValue( null, $previous_groups );
			$GLOBALS['clm_test_users'][17]            = $previous_user;
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			$GLOBALS['clm_test_timezone']             = $previous_timezone;
			$GLOBALS['clm_test_now']                  = $previous_now;
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
		}
	}

	/** Empty, filled, and derived slots use the same authoritative part-role projection. */
	public function test_mobile_assignment_slots_include_empty_required_and_read_only_derived_roles(): void {
		$method = new ReflectionMethod( Mobile::class, 'assignment_slots' );
		$policy = array(
			'canEdit'          => true,
			'canClear'         => true,
			'actionReasonCode' => null,
			'actionReason'     => null,
		);
		$slots  = $method->invoke(
			null,
			array(
				'partType'          => 'conversation',
				'requiresAssistant' => true,
				'delegated'         => false,
				'assignments'       => array(
					array(
						'id'            => 'assignment-student',
						'role'          => 'student',
						'participantId' => 'participant-1',
						'displayName'   => 'Example Student',
					),
				),
			),
			$policy
		);

		self::assertSame( array( 'student', 'assistant' ), array_column( $slots, 'role' ) );
		self::assertSame( 'assignment-student', $slots[0]['assignment']['id'] );
		self::assertTrue( $slots[0]['canChange'] );
		self::assertTrue( $slots[0]['canClear'] );
		self::assertNull( $slots[1]['assignment'] );
		self::assertTrue( $slots[1]['canChange'] );
		self::assertFalse( $slots[1]['canClear'] );

		$delegated = $method->invoke(
			null,
			array(
				'partType'          => 'conversation',
				'requiresAssistant' => true,
				'delegated'         => true,
				'assignments'       => array(
					array(
						'id'            => 'assignment-delegated-student',
						'role'          => 'student',
						'participantId' => 'participant-3',
						'displayName'   => 'Delegated Student',
					),
				),
			),
			$policy
		);
		self::assertFalse( $delegated[0]['canChange'] );
		self::assertTrue( $delegated[0]['canClear'] );
		self::assertFalse( $delegated[1]['canChange'] );
		self::assertFalse( $delegated[1]['canClear'] );
		self::assertSame( array( 'part_delegated', 'part_delegated' ), array_column( $delegated, 'actionReasonCode' ) );
		self::assertSame(
			'This part is delegated to another authorized overseer. Existing assignments can be cleared, but nobody new can be assigned.',
			$delegated[0]['actionReason']
		);

		$derived = $method->invoke(
			null,
			array(
				'partType'          => 'openingComments',
				'requiresAssistant' => false,
				'delegated'         => false,
				'assignments'       => array(
					array(
						'id'            => 'assignment-chairman-cascade',
						'role'          => 'chairman',
						'participantId' => 'participant-2',
						'displayName'   => 'Meeting Chairman',
					),
				),
			),
			$policy
		);
		self::assertCount( 1, $derived );
		self::assertSame( 'Meeting Chairman', $derived[0]['assignment']['displayName'] );
		self::assertFalse( $derived[0]['canChange'] );
		self::assertFalse( $derived[0]['canClear'] );
		self::assertSame( 'derived_assignment', $derived[0]['actionReasonCode'] );

		$song = $method->invoke(
			null,
			array(
				'partType'          => 'song',
				'requiresAssistant' => false,
				'delegated'         => false,
				'assignments'       => array(),
			),
			$policy
		);
		self::assertSame( array(), $song );
	}

	/** Cancelled weeks remain clearable while archive and device policy fail closed. */
	public function test_mobile_week_action_policy_matches_schedule_write_guards(): void {
		$method   = new ReflectionMethod( Mobile::class, 'meeting_week_action_policy' );
		$week     = array(
			'id'        => 'week-1',
			'week_date' => 'JANUARY 10',
			'month'     => 1,
			'year'      => 2030,
		);
		$calendar = array( 'cancelled' => false );

		$active = $method->invoke( null, $week, $calendar, true, array() );
		self::assertSame( '2030-01', $active['scheduleMonth'] );
		self::assertTrue( $active['canEdit'] );
		self::assertTrue( $active['canClear'] );

		$cancelled = $method->invoke(
			null,
			$week,
			array(
				'cancelled'        => true,
				'midweekCancelled' => true,
			),
			true,
			array()
		);
		self::assertFalse( $cancelled['readOnly'] );
		self::assertFalse( $cancelled['canEdit'] );
		self::assertTrue( $cancelled['canClear'] );
		self::assertSame( 'schedule_week_cancelled', $cancelled['actionReasonCode'] );

		// The programme is the midweek meeting's: only that one closes it.
		$midweek_only = $method->invoke( null, $week, array( 'cancelled' => false, 'midweekCancelled' => true ), true, array() );
		self::assertFalse( $midweek_only['canEdit'] );
		self::assertSame( 'schedule_week_cancelled', $midweek_only['actionReasonCode'] );
		self::assertStringStartsWith( 'The midweek meeting is cancelled this week.', $midweek_only['actionReason'] );
		self::assertTrue( $method->invoke( null, $week, array( 'cancelled' => false, 'midweekCancelled' => false, 'weekendCancelled' => true ), true, array() )['canEdit'] );

		$archived = $method->invoke( null, $week, $calendar, true, array( '2030-01' => true ) );
		self::assertTrue( $archived['readOnly'] );
		self::assertFalse( $archived['canEdit'] );
		self::assertFalse( $archived['canClear'] );
		self::assertSame( 'schedule_month_archived', $archived['actionReasonCode'] );
		self::assertSame(
			'The meeting schedule for this month is archived, so nobody can change it. To open it again, go to Meeting Schedule in WordPress, choose View archived months, then Restore month.',
			$archived['actionReason']
		);

		$view_only = $method->invoke( null, $week, $calendar, false, array() );
		self::assertTrue( $view_only['readOnly'] );
		self::assertSame( 'device_read_only', $view_only['actionReasonCode'] );
	}

	/** Mobile ordering uses the exact same middle-song helper as the print export. */
	public function test_mobile_part_order_places_the_transition_song_first_in_living(): void {
		$parts = array(
			array( 'id' => 'treasures', 'section' => 'treasures', 'partType' => 'talk', 'title' => 'Treasures' ),
			array( 'id' => 'living-1', 'section' => 'living', 'partType' => 'discussion', 'title' => 'First living item' ),
			array( 'id' => 'middle-song', 'section' => 'living', 'partType' => 'song', 'title' => 'Song 45' ),
			array( 'id' => 'living-2', 'section' => 'living', 'partType' => 'cbs', 'title' => 'Congregation Bible Study' ),
		);

		$ordered = Schedule_Export::canonical_part_order( $parts );

		self::assertSame( array( 'treasures', 'middle-song', 'living-1', 'living-2' ), array_column( $ordered, 'id' ) );
	}

	/** Service rows expose configured labels, archive policy, and one opaque state token. */
	public function test_mobile_service_projection_exposes_authoritative_action_policy(): void {
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$service_kinds    = Congregation_Profile::defaults()['serviceScheduleKinds'];
		$service_kinds[ Service_Schedule::WEEKDAY_GROUP_LEAD ] = array(
			'label'   => 'Field service host',
			'enabled' => false,
		);
		$GLOBALS['clm_test_congregation_profile'] = array( 'serviceScheduleKinds' => $service_kinds );
		Congregation_Profile::reset();
		$row   = array(
			'id'                      => 'service-1',
			'kind'                    => Service_Schedule::WEEKDAY_GROUP_LEAD,
			'slot_key'                => '2030-W02',
			'assignment_date'         => '2030-01-07',
			'group_id'                => 1,
			'participant_id'          => 'participant-1',
			'row_version'             => 4,
			'group_label'             => 'Group One',
			'group_active'            => 1,
			'group_deleted_at'        => null,
			'first_name'              => 'Example',
			'last_name'               => 'Participant',
			'participant_active'      => 1,
			'is_elder'                => 1,
			'is_ministerial_servant'  => 0,
			'join_date'               => null,
			'leave_date'              => null,
			'away_periods'             => null,
			'private_payload_encrypted' => Security::encrypt_json(
				array(
					'notes'       => 'Private mobile note',
					'awayPeriods' => array(
						array(
							'start' => '2030-01-07',
							'end'   => '2030-01-07',
							'days'  => 'both',
							'note'  => 'Private mobile absence',
						),
					),
				),
				'participant.private',
				'participant-1',
				1
			),
		);
		$token  = str_repeat( 'a', 64 );
		$method = new ReflectionMethod( Service_Schedule::class, 'mobile_projection' );
		self::assertTrue( $method->isPrivate(), 'Single-row mobile shaping must remain behind the batched projection boundary.' );

		try {
			$disabled = $method->invoke( null, $row, true, array(), $token );
			self::assertSame( 'Field service host', $disabled['kindLabel'] );
			self::assertFalse( $disabled['kindEnabled'] );
			self::assertFalse( $disabled['readOnly'] );
			self::assertFalse( $disabled['canEdit'] );
			self::assertTrue( $disabled['canClear'] );
			self::assertSame( 'kind_disabled', $disabled['actionReasonCode'] );
				self::assertSame( $token, $disabled['expectedToken'] );
				self::assertTrue( $disabled['needsReview'] );
				self::assertStringNotContainsString( 'Private mobile', wp_json_encode( $disabled ) );

				$inactive = $method->invoke(
					null,
					array_merge( $row, array( 'group_active' => 0 ) ),
					true,
					array(),
					$token
				);
				self::assertFalse( $inactive['canEdit'] );
				self::assertTrue( $inactive['canClear'] );
				self::assertSame( 'group_inactive', $inactive['actionReasonCode'] );
				self::assertStringContainsString( 'can only be cleared', $inactive['actionReason'] );

				$deleted = $method->invoke(
					null,
					array_merge( $row, array( 'group_deleted_at' => '2030-01-08 10:00:00' ) ),
					true,
					array(),
					$token
				);
				self::assertFalse( $deleted['canEdit'] );
				self::assertTrue( $deleted['canClear'] );
				self::assertSame( 'group_unavailable', $deleted['actionReasonCode'] );
				self::assertStringContainsString( 'can only be cleared', $deleted['actionReason'] );

				$view_only = $method->invoke( null, $row, false, array(), null );
				self::assertTrue( $view_only['readOnly'] );
			self::assertFalse( $view_only['canEdit'] );
			self::assertFalse( $view_only['canClear'] );
			self::assertSame( 'device_read_only', $view_only['actionReasonCode'] );
			self::assertNull( $view_only['expectedToken'] );

			$archived = $method->invoke( null, $row, true, array( '2030-01' ), $token );
			self::assertTrue( $archived['ownerArchived'] );
			self::assertTrue( $archived['readOnly'] );
			self::assertFalse( $archived['canEdit'] );
			self::assertFalse( $archived['canClear'] );
			self::assertSame( 'service_schedule_month_archived', $archived['actionReasonCode'] );
			self::assertSame(
				'The service schedule for this month is archived, so nobody can change it. To open it again, go to Service Schedule in WordPress, choose View archived months, then Restore month.',
				$archived['actionReason']
			);
		} finally {
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			Congregation_Profile::reset();
		}
	}

	/**
	 * The shared participant-view fixture is what a participant (Android or
	 * the web app since plugin 0.1.221) gets: the same keys and parts as
	 * Mobile::schedule_response() builds, every change policy off, and no
	 * manager-only field.
	 */
	public function test_shared_participant_schedule_fixture_matches_the_web_participant_answer(): void {
		$path    = dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-schedule-participant-v1.json';
		$raw     = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
		$fixture = json_decode( (string) $raw, true, 64, JSON_THROW_ON_ERROR );
		self::assertIsArray( $fixture );

		$part       = static fn( string $id, string $section, int $number, string $title, ?int $duration, string $type, int $assistant = 0, ?string $start = null ): array => array(
			'id'                  => $id,
			'meeting_week_id'     => 'week-fixture-1',
			'section'             => $section,
			'part_number'         => $number,
			'title'               => $title,
			'duration'            => $duration,
			'part_type'           => $type,
			'requires_assistant'  => $assistant,
			'delegated'           => 0,
			'song_number'         => null,
			'start_time_override' => $start,
		);
		$assignment = static fn( string $id, string $part_id, string $participant, string $role, string $first, string $last ): array => array(
			'id'              => $id,
			'meeting_part_id' => $part_id,
			'participant_id'  => $participant,
			'role'            => $role,
			'created_at'      => '2030-01-01 00:00:00',
			'first_name'      => $first,
			'last_name'       => $last,
		);
		$db                 = new MobileReadSafetyWpdb();
		$db->weekRows       = array(
			array(
				'id'            => 'week-fixture-1',
				'week_date'     => 'JANUARY 10',
				'month'         => 1,
				'year'          => 2030,
				'bible_reading' => 'Genesis 1-2',
				'updated_at'    => '2030-01-01 00:00:00',
			),
		);
		$db->partRows       = array(
			$part( 'part-chairman', 'treasures', 0, 'Chairman', null, 'chairman' ),
			$part( 'part-opening-comments', 'treasures', 1, 'Opening Comments', 1, 'openingComments' ),
			$part( 'part-bible-reading', 'treasures', 3, 'Bible Reading', 4, 'bibleReading' ),
			$part( 'part-demonstration', 'ministry', 4, 'Starting a Conversation', 3, 'conversation', 1 ),
			$part( 'part-living', 'living', 7, 'Local Needs', 15, 'discussion', 0, '20:05' ),
		);
		$db->assignmentRows = array(
			$assignment( 'assignment-chairman', 'part-chairman', 'participant-chairman', 'chairman', 'Alex', 'Example' ),
			$assignment( 'assignment-reading', 'part-bible-reading', 'participant-self', 'student', 'Thandi', 'Test' ),
			$assignment( 'assignment-demo', 'part-demonstration', 'participant-student', 'student', 'Casey', 'Example' ),
		);
		$db->supportRows    = array(
			array(
				'id'              => 'support-fixture-1',
				'meeting_week_id' => 'week-fixture-1',
				'role'            => 'hallAttendant',
				'participant_id'  => 'participant-support',
				'first_name'      => 'Jordan',
				'last_name'       => 'Example',
			),
		);
		$device_property  = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device  = $device_property->getValue();
		$previous_wpdb    = $GLOBALS['wpdb'];
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-web-fixture',
				'mode'           => 'participant',
				'platform'       => 'web',
				'participant_id' => 'participant-self',
				'scopes'         => 'session:self assignments:self',
			)
		);
		// The publisher is an elder: /schedule still says canManageShepherding
		// false, since older apps show Delete wherever it is true (GET /me
		// tells new apps that an elder may open Shepherding).
		$db->elderFlag                            = '1';
		$db->publishedMonths                      = array_fill_keys( array( 'midweek', 'support', 'service', 'publicTalks' ), array( '2029-12', '2030-01' ) );
		$GLOBALS['wpdb']                          = $db;
		$GLOBALS['clm_test_congregation_profile'] = array( 'congregationName' => 'Riverside Congregation' );
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
		try {
			$answer = Mobile::schedule_response( '2030-01-01', '2030-01-31', null, '1' );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
		}

		self::assertSame( array_keys( $answer ), array_keys( $fixture ) );
		self::assertSame( $answer['unpublishedMonths'], $fixture['unpublishedMonths'] );
		self::assertSame( array_keys( $answer['weeks'][0] ), array_keys( $fixture['weeks'][0] ) );
		self::assertSame( $answer['weeks'][0]['parts'], $fixture['weeks'][0]['parts'] );
		self::assertSame( $answer['weeks'][0]['supportPolicy'], $fixture['weeks'][0]['supportPolicy'] );
		self::assertSame( $answer['weeks'][0]['rowVersion'], $fixture['weeks'][0]['rowVersion'] );
		self::assertSame( $answer['weeks'][0]['supportAssignments'][0], $fixture['weeks'][0]['supportAssignments'][0] );
		foreach ( array( 'canManagePublicTalks', 'canExportPublicTalks', 'canManagePublicTalkProgramme', 'canManageFieldServiceMeetings', 'canManageShepherding', 'canManageGroupVisits', 'canManageSpecialEvents' ) as $flag ) {
			self::assertFalse( $fixture[ $flag ], $flag );
			self::assertFalse( $answer[ $flag ], $flag );
		}
		self::assertNull( $fixture['weeks'][0]['supportCopy'] );
		self::assertTrue( $fixture['weeks'][0]['readOnly'] );
		self::assertSame( 'device_read_only', $fixture['weeks'][0]['actionReasonCode'] );
		self::assertSame( array(), array_filter( array_merge( ...array_map( static fn( array $part ): array => array_column( $part['assignmentSlots'], 'canChange' ), $fixture['weeks'][0]['parts'] ) ) ) );

		// A participant's public talk has no manager field, and its hospitality is the person's own view.
		$talk_keys = array_keys( Public_Talks::mobile_projection( array( 'id' => 'talk', 'date' => '2030-01-13' ) ) );
		self::assertSame( array_merge( $talk_keys, array( 'hospitality' ) ), array_keys( $fixture['publicTalks'][0] ) );
		self::assertSame( array( 'canOffer', 'arranged', 'mine' ), array_keys( $fixture['publicTalks'][0]['hospitality'] ) );
		// A participant's service assignment has the v2 keys, view-only and with no state token.
		$v2 = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-schedule-v2.json' ), true, 64, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
		foreach ( $fixture['serviceAssignments'] as $service ) {
			self::assertSame( array_keys( $v2['serviceAssignments'][0] ), array_keys( $service ) );
			self::assertNull( $service['expectedToken'] );
			self::assertFalse( $service['canEdit'] );
			self::assertFalse( $service['canClear'] );
			self::assertSame( 'device_read_only', $service['actionReasonCode'] );
		}
		foreach ( array( 'publisherNotices', 'hospitalityGroupChoices', 'hostName', 'speakerCongregation', 'hospitalityGroupIds', 'outlineId' ) as $forbidden_key ) {
			self::assertStringNotContainsString( '"' . $forbidden_key . '"', (string) $raw );
		}
	}

	/** The shared v2 fixture remains parseable, privacy-minimized, and canonical. */
	public function test_shared_mobile_schedule_v2_fixture_matches_the_additive_contract(): void {
		$path = dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-schedule-v2.json';
		$raw  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
		self::assertIsString( $raw );
		$fixture = json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
		self::assertIsArray( $fixture );

		self::assertSame( 2, $fixture['contractVersion'] );
		self::assertSame( 'Riverside Congregation', $fixture['congregationName'] );
		self::assertSame( '2030-01-09', $fixture['today'] );
		self::assertSame( 'Africa/Johannesburg', $fixture['timezone'] );
		self::assertTrue( $fixture['canManagePublicTalks'] );
		self::assertTrue( $fixture['canExportPublicTalks'] );
		self::assertSame( 'Public talk', $fixture['terminology']['publicTalkLabel'] );
		self::assertSame(
			array(
				'part-chairman',
				'part-opening-comments',
				'part-what-would-you-say',
				'part-middle-song',
				'part-demonstration',
				'part-concluding-comments',
				'part-circuit-service-talk',
				'part-closing-song',
				'part-closing-prayer',
			),
			array_column( $fixture['weeks'][0]['parts'], 'id' )
		);
		self::assertSame( array_fill( 0, 9, false ), array_column( $fixture['weeks'][0]['parts'], 'delegated' ) );
		$parts = array_column( $fixture['weeks'][0]['parts'], null, 'id' );
		self::assertNotContains( 'cbs', array_column( $fixture['weeks'][0]['parts'], 'partType' ) );
		self::assertNull( $parts['part-demonstration']['assignmentSlots'][1]['assignment'] );
		self::assertSame( 'derived_assignment', $parts['part-opening-comments']['assignmentSlots'][0]['actionReasonCode'] );

		$what_would_you_say = $parts['part-what-would-you-say'];
		self::assertSame( 'ministry', $what_would_you_say['section'] );
		self::assertSame( 'whatWouldYouSay', $what_would_you_say['partType'] );
		self::assertSame( array( 'speaker' ), array_column( $what_would_you_say['assignmentSlots'], 'role' ) );
		self::assertSame( 'participant-chairman', $what_would_you_say['assignmentSlots'][0]['assignment']['participantId'] );
		self::assertSame( $what_would_you_say['assignments'][0], $what_would_you_say['assignmentSlots'][0]['assignment'] );
		self::assertTrue( $what_would_you_say['assignmentSlots'][0]['canChange'] );
		self::assertTrue( $what_would_you_say['assignmentSlots'][0]['canClear'] );
		self::assertNull( $what_would_you_say['assignmentSlots'][0]['actionReasonCode'] );
		self::assertNull( $what_would_you_say['assignmentSlots'][0]['actionReason'] );

		self::assertSame( '20:05', $parts['part-concluding-comments']['startTimeOverride'] );
		self::assertSame( 'Morgan Example', $parts['part-circuit-service-talk']['externalSpeakerName'] );
		self::assertSame( 'serviceTalk', $parts['part-circuit-service-talk']['circuitVisitRole'] );
		self::assertSame( array(), $parts['part-circuit-service-talk']['assignments'] );
		self::assertSame( array(), $parts['part-circuit-service-talk']['assignmentSlots'] );
		self::assertSame( 'closingSong', $parts['part-closing-song']['circuitVisitRole'] );
		self::assertNull( $parts['part-closing-song']['songNumber'] );
		self::assertSame( 'closingPrayer', $parts['part-closing-prayer']['circuitVisitRole'] );
		self::assertSame( array( 'prayer' ), array_column( $parts['part-closing-prayer']['assignmentSlots'], 'role' ) );
		self::assertSame( 'Samuel Example', $parts['part-closing-prayer']['assignmentSlots'][0]['assignment']['displayName'] );
		self::assertSame( $parts['part-closing-prayer']['assignments'][0], $parts['part-closing-prayer']['assignmentSlots'][0]['assignment'] );
		self::assertTrue( $parts['part-closing-prayer']['assignmentSlots'][0]['canChange'] );
		self::assertTrue( $parts['part-closing-prayer']['assignmentSlots'][0]['canClear'] );
		self::assertNull( $parts['part-closing-prayer']['assignmentSlots'][0]['actionReasonCode'] );
		self::assertNull( $parts['part-closing-prayer']['assignmentSlots'][0]['actionReason'] );
		self::assertSame(
			array( 'concludingComments', 'serviceTalk', 'closingSong', 'closingPrayer' ),
			array_values( array_filter( array_column( $fixture['weeks'][0]['parts'], 'circuitVisitRole' ) ) )
		);
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $fixture['serviceAssignments'][0]['expectedToken'] );
		$support_copy = $fixture['weeks'][0]['supportCopy'];
		self::assertSame( array( 'security', 'sound' ), array_column( $support_copy['sections'], 'key' ) );
		self::assertSame( array( 'key', 'label', 'message', 'assigned', 'total' ), array_keys( $support_copy['sections'][0] ) );
		self::assertSame( array( 'sections', 'message', 'assigned', 'total', 'complete' ), array_keys( $support_copy ) );
		self::assertStringContainsString( "*SECURITY*\n- Welcome attendant: Jordan Example", $support_copy['message'] );
		// The support roster's own edit policy, beside the meeting programme's.
		self::assertSame( array( 'canEdit', 'canClear', 'actionReasonCode', 'actionReason' ), array_keys( $fixture['weeks'][0]['supportPolicy'] ) );
		self::assertTrue( $fixture['weeks'][0]['supportPolicy']['canEdit'] );
		self::assertTrue( $fixture['weeks'][0]['supportAssignments'][0]['roleEnabled'] );

		foreach (
			array(
				'speakerEmail',
				'speakerCongregation',
				'notes',
				'mediaNotes',
				'phone',
				'email',
				'awayPeriods',
				'recommendationPercentage',
				'assignmentContext',
			) as $forbidden_key
		) {
			self::assertStringNotContainsString( '"' . $forbidden_key . '"', $raw );
		}
	}

	public function test_default_schedule_range_uses_the_wordpress_site_calendar(): void {
		$original_timezone = $GLOBALS['clm_test_timezone'];
		try {
			$GLOBALS['clm_test_timezone'] = 'Pacific/Kiritimati';
			$GLOBALS['clm_test_now'] = '2030-01-02 00:15:00';
			$method = new ReflectionMethod(Mobile::class, 'date_range');

			self::assertSame(array('2030-01-02', '2030-04-02'), $method->invoke(null, null, null));
		} finally {
			$GLOBALS['clm_test_timezone'] = $original_timezone;
		}
	}

	/** Give the current test user the minimum authority needed to issue participant grants. */
	/**
	 * A Secretary's connect link is a single-use, 24-hour participant grant that
	 * outlives the issuer's browser session and stores only the code's hash.
	 */
	public function test_secretary_connect_link_pairs_one_participant_phone_once(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));

		$link = Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'));

		// Since plugin 0.1.230 WordPress's answer says what it made, as a new app's does.
		self::assertSame(array('id', 'url', 'expiresAt', 'participantName', 'clientType', 'kind'), array_keys($link));
		self::assertSame('android', $link['clientType']);
		self::assertSame('publisher', $link['kind']);
		self::assertMatchesRegularExpression('~\Ahttps://example\.test/clm/connect/#c=[A-Za-z0-9_-]{43}&r=%2Fwp-json%2Fclm-mobile%2Fv1\z~', $link['url']);
		$code = $this->connectLinkCode($link['url']);
		$grant = $this->protocolDb->grant;
		self::assertIsArray($grant);
		self::assertSame('link', $grant['source']);
		self::assertSame('participant', $grant['mode']);
		self::assertSame('android', $grant['client_type']);
		self::assertSame('participant-1', $grant['participant_id']);
		self::assertNull($grant['wp_user_id']);
		self::assertSame('schedule:read assignments:self', $grant['scopes']);
		self::assertSame(Crypto::token_hash($code, 'mobile.pairing'), $grant['token_hash']);
		self::assertStringNotContainsString($code, (string) json_encode($grant));
		self::assertEqualsWithDelta(time() + DAY_IN_SECONDS, strtotime($link['expiresAt'] . ' UTC'), 5);
		$created = $this->auditRows('mobile.connect_link.create');
		self::assertCount(1, $created);
		self::assertStringContainsString('"source":"wp_admin"', (string) $created[0]['metadata']);
		self::assertStringNotContainsString($code, (string) json_encode($this->protocolDb->auditInserts));

		// Logging out of WordPress ends a one-time code, but not a connect link.
		WP_Session_Tokens::get_instance(17)->destroy_all();
		$credentials = Mobile::pair($this->pairingInput($code, 'android'));

		self::assertSame('participant', $credentials['mode']);
		self::assertSame(array('schedule:read', 'assignments:self'), $credentials['scopes']);
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);
		self::assertSame('participant-1', $this->protocolDb->lastDeviceInsert['participant_id']);
		self::assertSame('participant', $this->protocolDb->lastDeviceInsert['mode']);
		self::assertCount(1, $this->auditRows('mobile.connect_link.redeem'));
		self::assertCount(1, $this->auditRows('mobile.device.paired'));

		// The first phone wins; the link never connects a second one.
		try {
			Mobile::pair($this->pairingInput($code, 'android'));
			self::fail('A used connect link connected a second phone.');
		} catch (Domain_Error $error) {
			self::assertContains($error->error_code(), array('invalid_pairing', 'rate_limited'));
		}
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/** Only an exact Coordinator or Secretary may make, list or revoke links. */
	public function test_only_the_coordinator_or_secretary_manages_connect_links(): void {
		foreach (array(Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER) as $role) {
			$this->authorizeExactTerritoryRole($role, array(1), array(1));
			foreach (
				array(
					static fn () => Mobile::connect_links_overview(),
					static fn () => Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android')),
					static fn () => Mobile::revoke_connect_link('grant-1'),
				) as $call
			) {
				try {
					$call();
					self::fail($role . ' managed connect links.');
				} catch (Domain_Error $error) {
					self::assertSame(403, $error->status(), $role);
				}
			}
		}
		self::assertNull($this->protocolDb->grant);

		// A schedule manager without an exact role is refused too.
		$GLOBALS['clm_test_users'][17] = new WP_User(17);
		$this->authorizePairingAdministrator();
		try {
			Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'));
			self::fail('A schedule manager without the Coordinator or Secretary role made a connect link.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
		}

		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1), array(1));
		self::assertArrayHasKey('url', Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android')));

		// A participant phone never manages links, whatever account is ambient.
		( new ReflectionProperty(Mobile::class, 'device') )->setValue(null, array('id' => 'device-p', 'mode' => 'participant'));
		try {
			Mobile::device_connect_links();
			self::fail('A participant phone listed connect links.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
		} finally {
			( new ReflectionProperty(Mobile::class, 'device') )->setValue(null, null);
		}
	}

	/** The issuer's password change or lost role ends a waiting link, and exact keys are required. */
	public function test_connect_link_stops_working_when_its_issuer_changes(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));
		try {
			Mobile::create_connect_link(array('participantId' => 'participant-1', 'mode' => 'admin'));
			self::fail('A connect link accepted an unexpected key.');
		} catch (Domain_Error $error) {
			self::assertSame(400, $error->status());
		}
		$code = $this->connectLinkCode(Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'))['url']);
		$user = $GLOBALS['clm_test_users'][17];
		$password = $user->user_pass;

		$user->user_pass = '$changed$password-hash';
		$this->assertConnectLinkRefused($code);

		$user->user_pass = $password;
		$GLOBALS['clm_test_users'][17] = new WP_User(17, array(Capabilities::ROLE_SERVICE_OVERSEER), $this->exactRoleCaps(Capabilities::service_overseer_defaults()));
		$GLOBALS['clm_test_users'][17]->user_pass = $password;
		$this->assertConnectLinkRefused($code);

		self::assertNull($this->protocolDb->grant['consumed_at']);
		self::assertSame(0, $this->protocolDb->deviceInsertCount);
	}

	/** Revoking stops a waiting link at once; a used link points to disconnecting the phone instead. */
	public function test_revoked_connect_link_cannot_connect_and_a_used_link_cannot_be_revoked(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));
		$GLOBALS['clm_test_users'][17]->display_name = 'Sam Secretary';
		$link = Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'));
		$code = $this->connectLinkCode($link['url']);

		$overview = Mobile::connect_links_overview();
		self::assertSame(array('people', 'links', 'webCodes'), array_keys($overview));
		self::assertSame(array(array('id' => 'participant-1', 'displayName' => 'Example Participant', 'groupLabel' => 'Group 1', 'kind' => 'publisher', 'available' => true)), $overview['people']);
		self::assertCount(1, $overview['links']);
		self::assertSame(
			array('id', 'participantId', 'participantName', 'groupLabel', 'createdByName', 'createdAt', 'expiresAt', 'usedAt', 'revokedAt', 'revokedByName', 'status', 'clientType', 'kind'),
			array_keys($overview['links'][0])
		);
		self::assertSame('publisher', $overview['links'][0]['kind']);
		self::assertSame('waiting', $overview['links'][0]['status']);
		self::assertSame('android', $overview['links'][0]['clientType']);
		self::assertSame('Sam Secretary', $overview['links'][0]['createdByName']);
		self::assertSame($link['id'], $overview['links'][0]['id']);
		$encoded = (string) json_encode($overview);
		self::assertStringNotContainsString($code, $encoded);
		self::assertStringNotContainsString((string) $this->protocolDb->grant['token_hash'], $encoded);

		Mobile::revoke_connect_link($link['id']);
		self::assertNotEmpty($this->protocolDb->grant['revoked_at']);
		self::assertSame(17, $this->protocolDb->grant['revoked_by']);
		self::assertCount(1, $this->auditRows('mobile.connect_link.revoke'));
		self::assertSame('revoked', Mobile::connect_links_overview()['links'][0]['status']);
		$this->assertConnectLinkRefused($code);
		// Revoking again changes nothing and records nothing.
		Mobile::revoke_connect_link($link['id']);
		self::assertCount(1, $this->auditRows('mobile.connect_link.revoke'));

		$used = Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'));
		Mobile::pair($this->pairingInput($this->connectLinkCode($used['url']), 'android'));
		self::assertSame('used', Mobile::connect_links_overview()['links'][0]['status']);
		try {
			Mobile::revoke_connect_link($used['id']);
			self::fail('A used connect link was revoked.');
		} catch (Domain_Error $error) {
			self::assertSame('connect_link_used', $error->error_code());
			self::assertSame('This link was already used. To remove that phone, disconnect it under Connected devices.', $error->getMessage());
		}
		// The phone calls its own list App connections, so its refusal names both places.
		try {
			$this->onAdminPhone(static fn (): array => Mobile::device_revoke_connect_link($used['id']));
			self::fail('A used connect link was revoked from the phone.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('connect_link_used', $error->error_code());
			self::assertSame('This link was already used. To remove that phone, disconnect it under App connections on your phone, or under Connected devices in the web app or WordPress.', $error->getMessage());
		}
		self::assertNull($this->protocolDb->grant['revoked_at']);

		try {
			Mobile::revoke_connect_link('unknown-link');
			self::fail('An unknown connect link was revoked.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
		}
	}

	/** The Coordinator's or Secretary's phone makes and revokes links through the same server code. */
	public function test_connect_links_from_the_secretary_phone_mirror_wordpress(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));
		( new ReflectionProperty(Mobile::class, 'device') )->setValue(null, array('id' => 'device-admin', 'mode' => 'admin'));
		try {
			$overview = Mobile::device_connect_links();
			self::assertSame(array('people', 'links', 'webCodes'), array_keys($overview));
			$link = Mobile::device_create_connect_link(array('participantId' => 'participant-1'));
			self::assertSame(array('id', 'url', 'expiresAt', 'participantName'), array_keys($link));
			self::assertStringContainsString('"source":"app"', (string) $this->auditRows('mobile.connect_link.create')[0]['metadata']);
			self::assertStringContainsString('"kind":"participant:android:link"', (string) $this->auditRows('mobile.connect_link.create')[0]['metadata']);
			$after = Mobile::device_revoke_connect_link($link['id']);
			self::assertSame('revoked', $after['links'][0]['status']);
			self::assertStringContainsString('"source":"app"', (string) $this->auditRows('mobile.connect_link.revoke')[0]['metadata']);
			self::assertStringContainsString('"kind":"participant:android:link"', (string) $this->auditRows('mobile.connect_link.revoke')[0]['metadata']);
		} finally {
			( new ReflectionProperty(Mobile::class, 'device') )->setValue(null, null);
		}
	}

	/** Links need the site's canonical HTTPS address and pretty permalinks, and are capped per manager. */
	public function test_connect_links_need_a_canonical_site_and_are_capped(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1), array(1));
		$GLOBALS['clm_test_options']['permalink_structure'] = '';
		try {
			Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'));
			self::fail('A connect link was made without pretty permalinks.');
		} catch (Domain_Error $error) {
			self::assertSame('mobile_connection_configuration_required', $error->error_code());
		}
		self::assertNull($this->protocolDb->grant);
		$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';

		$GLOBALS['clm_test_rest_url'] = 'https://api.example.test/wp-json';
		try {
			Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'));
			self::fail('A connect link was made for a REST API on another host.');
		} catch (Domain_Error $error) {
			self::assertSame('mobile_connection_configuration_required', $error->error_code());
		} finally {
			unset($GLOBALS['clm_test_rest_url']);
		}

		$limit = (new ReflectionClass(Mobile::class))->getConstant('CONNECT_LINK_WAITING_LIMIT');
		self::assertSame(50, $limit);
		self::assertSame(86400, (new ReflectionClass(Mobile::class))->getConstant('CONNECT_LINK_TTL'));
		self::assertStringContainsString("source = 'link' AND created_by = %d AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at >= %s", (string) file_get_contents(__DIR__ . '/../includes/Mobile.php'));
	}

	/** Connect-link routes reuse schedule:read and the WordPress admin permission; no scope is added. */
	public function test_connect_link_routes_add_no_mobile_scope(): void {
		$routes = (string) file_get_contents(__DIR__ . '/../includes/Rest/Mobile_Routes.php');

		self::assertStringContainsString("self::mobile_route( '/connect-links', 'GET', 'schedule:read',", $routes);
		self::assertMatchesRegularExpression("#'/connect-links',\\s*'POST',\\s*'schedule:read',#", $routes);
		self::assertMatchesRegularExpression("#'/connect-links/\\(\\?P<id>\\[A-Za-z0-9_-\\]\\{1,64\\}\\)/revoke',\\s*'POST',\\s*'schedule:read',#", $routes);
		self::assertStringContainsString("'/mobile/connect-links'", $routes);
		// WordPress makes links only; the phone may also ask for an iPhone code (since plugin 0.1.230).
		self::assertStringContainsString("Mobile::create_connect_link( Controller::body( \$request, array( 'participantId', 'clientType' ), 1024 ) )", $routes);
		self::assertStringContainsString("Mobile::device_create_connect_link( Controller::body( \$request, array( 'participantId', 'clientType' ), 1024 ) )", $routes);
	}

	/** Server output matches the connect-link fixture the WordPress page and the Android app are tested against. */
	public function test_connect_link_responses_match_the_shared_contract_fixture(): void {
		$fixture = json_decode(
			(string) file_get_contents(dirname(__DIR__, 3) . '/contracts/fixtures/mobile-connect-links-v1.json'),
			true,
			32,
			JSON_THROW_ON_ERROR
		);
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));

		$link = Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'));
		$overview = Mobile::connect_links_overview();

		// WordPress answers as a new app's link request is answered (plugin 0.1.230).
		self::assertSame(array_keys($fixture['combined']['createdPublisherLink']), array_keys($link));
		self::assertSame(array_keys($fixture['created']), array_slice(array_keys($link), 0, count($fixture['created'])));
		self::assertSame($fixture['link'], str_replace($this->connectLinkCode($link['url']), $fixture['code'], $link['url']));
		self::assertSame($fixture['server'], Mobile::connect_link_server_url());
		// Since plugin 0.1.230 the list says what each row is for, whether iPhone codes can be made, and each person's kind.
		self::assertSame(array_keys($fixture['combined']['overviewAsSecretary']), array_keys($overview));
		self::assertSame(array_keys($fixture['combined']['overviewAsSecretary']['people'][0]), array_keys($overview['people'][0]));
		self::assertSame(array_keys($fixture['combined']['overviewAsSecretary']['links'][1]), array_keys($overview['links'][0]));
		self::assertTrue($overview['webCodes']);
		self::assertSame('android', $overview['links'][0]['clientType']);
		self::assertSame(
			array('android', 'web', 'android', 'android', 'android'),
			array_column($fixture['overviewSince0_1_230']['links'], 'clientType')
		);
		// Older apps read named keys only: every key they read is still sent, in the same place.
		foreach (array($fixture['overview'], $fixture['overviewSince0_1_230']) as $older) {
			self::assertSame(array_keys($older), array_slice(array_keys($overview), 0, count($older)));
			self::assertSame(array_keys($older['people'][0]), array_slice(array_keys($overview['people'][0]), 0, count($older['people'][0])));
			foreach ($older['links'] as $row) {
				self::assertSame(array_keys($row), array_slice(array_keys($overview['links'][0]), 0, count($row)));
			}
		}
		self::assertSame(
			array('waiting', 'used', 'revoked', 'expired'),
			array_column($fixture['overview']['links'], 'status')
		);
		self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $link['expiresAt']);
		self::assertSame('com.congregation_assistant', Mobile::ANDROID_PACKAGE);

		// The phone's request for an iPhone code, and its answer.
		self::assertSame(array('participantId', 'clientType'), array_keys($fixture['webRequest']));
		$web = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link($fixture['webRequest']));
		self::assertSame(array_keys($fixture['createdWeb']), array_keys($web));
		self::assertSame($fixture['createdWeb']['clientType'], $web['clientType']);
		self::assertSame('publisher', $fixture['createdWeb']['kind']);
		self::assertSame($fixture['createdWeb']['kind'], $web['kind']);
		self::assertSame($fixture['createdWeb']['appUrl'], $web['appUrl']);
		self::assertMatchesRegularExpression('/\A[0-9A-HJKMNP-TV-Z]{12}\z/', $web['code']);
		self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $web['expiresAt']);
		self::assertSame($fixture['webRequest']['participantId'], $this->protocolDb->grant['participant_id']);

		// The fixture's code is one the server makes, and the line the web app's
		// code box reads carries it as XXXX-XXXX-XXXX under the web app's address.
		$read = new ReflectionMethod(Mobile::class, 'pairing_code_or_null');
		$code = $fixture['createdWeb']['code'];
		self::assertMatchesRegularExpression('/\A[0-9A-HJKMNP-TV-Z]{12}\z/', $code);
		self::assertSame($code, $read->invoke(null, $code));
		$share = $fixture['iphoneShareText'];
		self::assertSame(1, preg_match_all('/(?:connection|one-time) code:/i', $share), 'Only one line may name the connection code.');
		self::assertSame(1, preg_match('/^Connection code: (.+)$/m', $share, $line));
		self::assertSame(implode('-', str_split($code, 4)), $line[1]);
		self::assertSame($code, $read->invoke(null, $line[1]));
		self::assertStringContainsString("\n\nWeb app address: " . $fixture['createdWeb']['appUrl'] . "\nConnection code: ", $share);
		// The message says the code lasts as long as it does (CONNECT_LINK_TTL).
		self::assertSame(86400, (new ReflectionClass(Mobile::class))->getConstant('CONNECT_LINK_TTL'));
		self::assertStringEndsWith("\n\nIt works once and expires in 24 hours.", $share);
	}

	/**
	 * Since plugin 0.1.230 the Secretary's phone makes a one-time code for the
	 * iPhone/iPad web app: a participant web grant, bound, counted and audited
	 * as a connect link is, that connects the web app once.
	 */
	public function test_secretary_phone_makes_an_iphone_code_that_connects_the_web_app_once(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));
		$this->protocolDb->pairingParticipant += array('first_name' => 'Jordan', 'last_name' => 'Ellis');

		$created = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));

		self::assertSame(array('id', 'clientType', 'kind', 'code', 'appUrl', 'expiresAt', 'participantName'), array_keys($created));
		self::assertSame('web', $created['clientType']);
		self::assertSame('publisher', $created['kind']);
		self::assertMatchesRegularExpression('/\A[0-9A-HJKMNP-TV-Z]{12}\z/', $created['code']);
		self::assertSame('https://example.test/clm/app/', $created['appUrl']);
		self::assertSame('Jordan Ellis', $created['participantName']);
		self::assertEqualsWithDelta(time() + DAY_IN_SECONDS, strtotime($created['expiresAt'] . ' UTC'), 5);
		$grant = $this->protocolDb->grant;
		self::assertIsArray($grant);
		self::assertSame($created['id'], $grant['id']);
		self::assertSame('link', $grant['source']);
		self::assertSame('participant', $grant['mode']);
		self::assertSame('web', $grant['client_type']);
		self::assertSame('participant-1', $grant['participant_id']);
		self::assertNull($grant['wp_user_id']);
		self::assertSame('session:self assignments:self', $grant['scopes']);
		self::assertSame(17, $grant['created_by']);
		self::assertSame(Crypto::token_hash($created['code'], 'mobile.pairing'), $grant['token_hash']);
		// Bound to the maker's account and password with the connect links' purpose.
		self::assertSame(
			(new ReflectionMethod(Mobile::class, 'issuer_account_hash'))->invoke(null, $GLOBALS['clm_test_users'][17], $created['id'], 'mobile.connect-link-issuer'),
			$grant['issuer_session_hash']
		);
		self::assertStringNotContainsString($created['code'], (string) json_encode($grant));
		$made = $this->auditRows('mobile.connect_link.create');
		self::assertCount(1, $made);
		self::assertStringContainsString('"kind":"participant:web:link"', (string) $made[0]['metadata']);
		self::assertStringContainsString('"source":"app"', (string) $made[0]['metadata']);
		self::assertStringNotContainsString($created['code'], (string) json_encode($this->protocolDb->auditInserts));
		self::assertSame(array(), $this->auditRows('mobile.pairing.create'), 'It is not a WordPress one-time code.');

		// Signing out of WordPress does not end it. Typed into the web app as
		// the person might, it connects the web app as the participant.
		WP_Session_Tokens::get_instance(17)->destroy_all();
		$typed = strtolower(implode('-', str_split($created['code'], 4)));
		$credentials = Mobile::pair($this->pairingInput($typed, 'web'), $this->webPairRequest('https://example.test', 'same-origin'));

		self::assertSame('participant', $credentials['mode']);
		self::assertSame(array('session:self', 'assignments:self'), $credentials['scopes']);
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);
		self::assertSame($credentials['deviceId'], $this->protocolDb->grant['consumed_by_device_id']);
		self::assertSame('web', $this->protocolDb->lastDeviceInsert['platform']);
		self::assertSame('participant', $this->protocolDb->lastDeviceInsert['mode']);
		self::assertSame('participant-1', $this->protocolDb->lastDeviceInsert['participant_id']);
		self::assertSame('session:self assignments:self', $this->protocolDb->lastDeviceInsert['scopes']);
		$redeemed = $this->auditRows('mobile.connect_link.redeem');
		self::assertCount(1, $redeemed);
		self::assertStringContainsString('"kind":"participant:web:link"', (string) $redeemed[0]['metadata']);
		self::assertSame($created['id'], (string) $redeemed[0]['object_id']);

		// The first device wins; the code never connects a second one.
		$this->assertCodeRefused($created['code'], 'web');
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/** An iPhone code connects only the web app, and a connect link only the Android app; a refusal uses neither up. */
	public function test_an_iphone_code_and_a_connect_link_each_connect_only_their_own_app(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1), array(1));
		$web = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));

		// The Android app cannot use an iPhone code.
		try {
			Mobile::pair($this->pairingInput($web['code'], 'android'));
			self::fail('The Android app connected with an iPhone code.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_pairing', $error->error_code());
			self::assertSame(401, $error->status());
		}
		// The web app keeps its browser rules: only from the site's own origin.
		foreach (
			array(
				$this->webPairRequest('https://other.example', 'same-origin'),
				$this->webPairRequest('https://example.test', 'cross-site'),
				$this->webPairRequest(null, 'same-origin'),
				null,
			) as $request
		) {
			try {
				Mobile::pair($this->pairingInput($web['code'], 'web'), $request);
				self::fail('An iPhone code connected without the web app\'s same-origin request.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_pairing', $error->error_code());
			}
		}
		self::assertNull($this->protocolDb->grant['consumed_at']);
		self::assertSame(0, $this->protocolDb->deviceInsertCount);
		Mobile::pair($this->pairingInput($web['code'], 'web'), $this->webPairRequest('https://example.test', 'same-origin'));
		self::assertSame('web', $this->protocolDb->lastDeviceInsert['platform']);

		// A connect link works on both Android and the iPhone/iPad web app,
		// enforcing web same-origin rules and web participant scopes when
		// redeemed by the web app.
		$link = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android')));
		self::assertSame(array('id', 'url', 'expiresAt', 'participantName', 'clientType', 'kind'), array_keys($link));
		self::assertSame('android', $this->protocolDb->grant['client_type']);
		$code = $this->connectLinkCode($link['url']);
		foreach (
			array(
				$this->webPairRequest('https://other.example', 'same-origin'),
				$this->webPairRequest('https://example.test', 'cross-site'),
				$this->webPairRequest(null, 'same-origin'),
				null,
			) as $request
		) {
			try {
				Mobile::pair($this->pairingInput($code, 'web'), $request);
				self::fail('A connect link paired the web app without a same-origin request.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_pairing', $error->error_code());
				self::assertSame(401, $error->status());
			}
		}
		self::assertNull($this->protocolDb->grant['consumed_at']);
		$webLinkCredentials = Mobile::pair($this->pairingInput($code, 'web'), $this->webPairRequest('https://example.test', 'same-origin'));
		self::assertSame('web', $this->protocolDb->lastDeviceInsert['platform']);
		self::assertSame(
			(new ReflectionClassConstant(Mobile::class, 'WEB_PARTICIPANT_SCOPE'))->getValue(),
			$webLinkCredentials['scopes']
		);
		self::assertSame(
			implode(' ', $webLinkCredentials['scopes']),
			$this->protocolDb->lastDeviceInsert['scopes']
		);
		// Consumed connect link cannot be reused by Android or web.
		try {
			Mobile::pair($this->pairingInput($code, 'android'));
			self::fail('A consumed connect link paired a second device.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_pairing', $error->error_code());
			self::assertSame(401, $error->status());
		}

		// A fresh connect link still pairs Android with Android participant scopes.
		$androidLink = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android')));
		$androidCode = $this->connectLinkCode($androidLink['url']);
		$androidCredentials = Mobile::pair($this->pairingInput($androidCode, 'android'));
		self::assertSame('android', $this->protocolDb->lastDeviceInsert['platform']);
		self::assertSame(
			(new ReflectionClassConstant(Mobile::class, 'ANDROID_PARTICIPANT_SCOPE'))->getValue(),
			$androidCredentials['scopes']
		);
		self::assertSame(3, $this->protocolDb->deviceInsertCount);
		$redeemed = $this->auditRows('mobile.connect_link.redeem');
		self::assertCount(3, $redeemed);
		self::assertStringContainsString('"kind":"participant:web:link"', (string) $redeemed[0]['metadata']);
		self::assertStringContainsString('"kind":"participant:web:link"', (string) $redeemed[1]['metadata']);
		self::assertStringContainsString('"kind":"participant:android:link"', (string) $redeemed[2]['metadata']);
	}

	/** The phone asks with exactly {participantId} or {participantId, clientType}; WordPress still makes links only. */
	public function test_the_phone_asks_for_a_link_or_an_iphone_code_with_an_exact_body(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));
		foreach (
			array(
				array('participantId' => 'participant-1', 'clientType' => 'ios'),
				array('participantId' => 'participant-1', 'clientType' => 'WEB'),
				array('participantId' => 'participant-1', 'clientType' => ''),
				array('participantId' => 'participant-1', 'clientType' => null),
				array('participantId' => 'participant-1', 'clientType' => array('web')),
				array('participantId' => 'participant-1', 'clientType' => 'web', 'mode' => 'admin'),
				array('clientType' => 'web'),
			) as $body
		) {
			try {
				$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link($body));
				self::fail('The phone made a link or a code from ' . json_encode($body));
			} catch (Domain_Error $error) {
				self::assertSame(400, $error->status(), (string) json_encode($body));
			}
		}
		self::assertNull($this->protocolDb->grant);
		self::assertSame(array(), $this->auditRows('mobile.connect_link.create'));

		// clientType android makes the same link as leaving it out, and the answer
		// says what it made (plugin 0.1.230); without clientType (an app before
		// 0.64.0) the answer keeps exactly the four keys that app checks.
		$link = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android')));
		self::assertSame(array('id', 'url', 'expiresAt', 'participantName', 'clientType', 'kind'), array_keys($link));
		self::assertSame(array('android', 'publisher'), array($link['clientType'], $link['kind']));
		self::assertMatchesRegularExpression('~\Ahttps://example\.test/clm/connect/#c=[A-Za-z0-9_-]{43}&r=%2Fwp-json%2Fclm-mobile%2Fv1\z~', $link['url']);
		self::assertSame('schedule:read assignments:self', $this->protocolDb->grant['scopes']);
		self::assertStringContainsString('"kind":"participant:android:link"', (string) $this->auditRows('mobile.connect_link.create')[0]['metadata']);
		$old = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1')));
		self::assertSame(array('id', 'url', 'expiresAt', 'participantName'), array_keys($old));
		self::assertMatchesRegularExpression('~\Ahttps://example\.test/clm/connect/#c=[A-Za-z0-9_-]{43}&r=%2Fwp-json%2Fclm-mobile%2Fv1\z~', $old['url']);
		self::assertSame('schedule:read assignments:self', $this->protocolDb->grant['scopes']);
		self::assertCount(2, $this->auditRows('mobile.connect_link.create'));

		// WordPress makes iPhone codes under Create one-time code, never as a connect link.
		try {
			Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web'));
			self::fail('WordPress made an iPhone code as a connect link.');
		} catch (Domain_Error $error) {
			self::assertSame(400, $error->status());
		}
		self::assertCount(2, $this->auditRows('mobile.connect_link.create'));

		// Only the Coordinator's or Secretary's administrator phone may ask.
		( new ReflectionProperty(Mobile::class, 'device') )->setValue(null, array('id' => 'device-p', 'mode' => 'participant'));
		try {
			Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web'));
			self::fail('A participant phone made an iPhone code.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
		} finally {
			( new ReflectionProperty(Mobile::class, 'device') )->setValue(null, null);
		}
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SERVICE_OVERSEER, array(1), array(1));
		try {
			$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));
			self::fail('A Service Overseer\'s phone made an iPhone code.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertCount(2, $this->auditRows('mobile.connect_link.create'));
	}

	/** An iPhone code needs a site that can serve the web app; webCodes says so without failing the list; codes count with links. */
	public function test_iphone_codes_need_the_web_app_site_and_count_with_links(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1), array(1));
		$webCode = static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web'));
		self::assertTrue($this->onAdminPhone(static fn (): bool => Mobile::device_connect_links()['webCodes']));
		foreach (
			array(
				'plain permalinks'         => static function (): void {
					$GLOBALS['clm_test_options']['permalink_structure'] = '';
				},
				'REST API on another host' => static function (): void {
					$GLOBALS['clm_test_rest_url'] = 'https://api.example.test/wp-json';
				},
				'a plain HTTP request'     => static function (): void {
					$GLOBALS['clm_test_ssl'] = false;
				},
				'a REST root with a query' => static function (): void {
					$GLOBALS['clm_test_rest_url_exact'] = 'https://example.test/wp-json/clm-mobile/v1/?rest_route=wrong';
				},
			) as $case => $breakSite
		) {
			$breakSite();
			try {
				$overview = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links());
				self::assertFalse($overview['webCodes'], $case);
				self::assertSame(array('people', 'links', 'webCodes'), array_keys($overview), $case);
				try {
					$this->onAdminPhone($webCode);
					self::fail('An iPhone code was made with ' . $case . '.');
				} catch (Domain_Error $error) {
					self::assertSame(409, $error->status(), $case);
					self::assertSame('participant_web_configuration_required', $error->error_code(), $case);
				}
			} finally {
				$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
				$GLOBALS['clm_test_ssl'] = true;
				unset($GLOBALS['clm_test_rest_url'], $GLOBALS['clm_test_rest_url_exact']);
			}
		}
		self::assertNull($this->protocolDb->grant, 'Nothing is stored for a site that cannot serve the web app.');
		self::assertSame(array(), $this->auditRows('mobile.connect_link.create'));

		// A manager's waiting links and iPhone codes count together, 50 at most.
		$this->protocolDb->waitingLinkCount = 50;
		foreach (array('web', 'android') as $clientType) {
			try {
				$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => $clientType)));
				self::fail('A 51st waiting link or code was made.');
			} catch (Domain_Error $error) {
				self::assertSame(429, $error->status(), $clientType);
				self::assertSame('rate_limited', $error->error_code(), $clientType);
				self::assertSame('You have 50 links and codes waiting to be used. Revoke some, or wait for them to expire.', $error->getMessage());
			}
		}
		self::assertNull($this->protocolDb->grant);
		// WordPress's own one-time codes keep their own allowance.
		self::assertSame('web', Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1', 'clientType' => 'web'))['clientType']);
		$this->protocolDb->waitingLinkCount = 49;
		self::assertSame('web', $this->onAdminPhone($webCode)['clientType']);
		self::assertCount(1, $this->auditRows('mobile.connect_link.create'));
	}

	/** An iPhone code is listed and revoked with the links, on the phone and in WordPress, and is never a WordPress one-time code. */
	public function test_an_iphone_code_is_listed_and_revoked_with_the_links(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));
		$GLOBALS['clm_test_users'][17]->display_name = 'Sam Secretary';
		$created = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));

		$overview = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links());
		self::assertSame(array('people', 'links', 'webCodes'), array_keys($overview));
		self::assertTrue($overview['webCodes']);
		self::assertCount(1, $overview['links']);
		self::assertSame($created['id'], $overview['links'][0]['id']);
		self::assertSame('web', $overview['links'][0]['clientType']);
		self::assertSame('waiting', $overview['links'][0]['status']);
		self::assertSame('Sam Secretary', $overview['links'][0]['createdByName']);
		self::assertSame($created['expiresAt'], $overview['links'][0]['expiresAt']);
		$encoded = (string) json_encode($overview);
		self::assertStringNotContainsString($created['code'], $encoded);
		self::assertStringNotContainsString((string) $this->protocolDb->grant['token_hash'], $encoded);
		self::assertStringNotContainsString((string) $this->protocolDb->grant['issuer_session_hash'], $encoded);
		// WordPress shows it beside the links, never under Waiting one-time codes.
		self::assertSame('web', Mobile::connect_links_overview()['links'][0]['clientType']);
		self::assertSame(array(), Mobile::waiting_pairing_codes()['codes']);
		try {
			Mobile::revoke_pairing_code($created['id']);
			self::fail('WordPress revoked a phone-made iPhone code as a one-time code.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
		}

		$after = $this->onAdminPhone(static fn (): array => Mobile::device_revoke_connect_link($created['id']));
		self::assertSame('revoked', $after['links'][0]['status']);
		self::assertSame('web', $after['links'][0]['clientType']);
		self::assertSame('Sam Secretary', $after['links'][0]['revokedByName']);
		self::assertSame(17, $this->protocolDb->grant['revoked_by']);
		$revoked = $this->auditRows('mobile.connect_link.revoke');
		self::assertCount(1, $revoked);
		self::assertStringContainsString('"kind":"participant:web:link"', (string) $revoked[0]['metadata']);
		self::assertStringContainsString('"source":"app"', (string) $revoked[0]['metadata']);
		self::assertStringNotContainsString($created['code'], (string) json_encode($this->protocolDb->auditInserts));
		$this->assertCodeRefused($created['code'], 'web');
		// Revoking again changes nothing and records nothing.
		$this->onAdminPhone(static fn (): array => Mobile::device_revoke_connect_link($created['id']));
		self::assertCount(1, $this->auditRows('mobile.connect_link.revoke'));

		// WordPress may revoke a waiting one too.
		$waiting = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));
		Mobile::revoke_connect_link($waiting['id']);
		self::assertNotEmpty($this->protocolDb->grant['revoked_at']);
		self::assertStringContainsString('"source":"wp_admin"', (string) $this->auditRows('mobile.connect_link.revoke')[1]['metadata']);
		self::assertStringContainsString('"kind":"participant:web:link"', (string) $this->auditRows('mobile.connect_link.revoke')[1]['metadata']);

		// A used code is not revoked: the device it connected is disconnected instead.
		$used = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));
		Mobile::pair($this->pairingInput($used['code'], 'web'), $this->webPairRequest('https://example.test', 'same-origin'));
		self::assertSame('used', $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['links'][0]['status']);
		try {
			$this->onAdminPhone(static fn (): array => Mobile::device_revoke_connect_link($used['id']));
			self::fail('A used iPhone code was revoked.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('connect_link_used', $error->error_code());
			self::assertSame('This code was already used. To remove that iPhone or iPad, disconnect it under App connections on your phone, or under Connected devices in the web app or WordPress.', $error->getMessage());
		}
		try {
			Mobile::revoke_connect_link($used['id']);
			self::fail('WordPress revoked a used iPhone code.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('connect_link_used', $error->error_code());
			self::assertSame('This code was already used. To remove that iPhone or iPad, disconnect it under Connected devices.', $error->getMessage());
		}
		self::assertNull($this->protocolDb->grant['revoked_at']);
	}

	/** Like a link, an iPhone code stops when its maker's password changes, the maker is no longer the Coordinator or Secretary, or no longer sees the group. */
	public function test_an_iphone_code_stops_when_its_maker_changes(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));
		$code = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')))['code'];
		$user = $GLOBALS['clm_test_users'][17];
		$password = $user->user_pass;

		$user->user_pass = '$changed$password-hash';
		$this->assertCodeRefused($code, 'web');

		$user->user_pass = $password;
		$GLOBALS['clm_test_users'][17] = new WP_User(17, array(Capabilities::ROLE_SERVICE_OVERSEER), $this->exactRoleCaps(Capabilities::service_overseer_defaults()));
		$GLOBALS['clm_test_users'][17]->user_pass = $password;
		$this->assertCodeRefused($code, 'web');

		$GLOBALS['clm_test_users'][17] = $user;
		$this->protocolDb->groupIds = array(2);
		Access::refresh_user_groups(17);
		$this->assertCodeRefused($code, 'web');

		self::assertNull($this->protocolDb->grant['consumed_at']);
		self::assertSame(0, $this->protocolDb->deviceInsertCount);

		// The unchanged Secretary's code still works.
		$this->protocolDb->groupIds = array(1);
		Access::refresh_user_groups(17);
		Mobile::pair($this->pairingInput($code, 'web'), $this->webPairRequest('https://example.test', 'same-origin'));
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/** A fresh iPhone code whose hash is already stored is replaced, and only the stored code is returned. */
	public function test_an_iphone_code_that_clashes_on_insert_is_replaced_before_it_is_returned(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1), array(1));
		$this->protocolDb->duplicateGrantInserts = 2;

		$created = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));
		$stored = Crypto::token_hash($created['code'], 'mobile.pairing');

		self::assertCount(3, $this->protocolDb->grantInsertHashes);
		self::assertCount(3, array_unique($this->protocolDb->grantInsertHashes));
		self::assertSame($stored, $this->protocolDb->grantInsertHashes[2]);
		self::assertSame($stored, $this->protocolDb->grant['token_hash']);
		self::assertCount(1, $this->auditRows('mobile.connect_link.create'));
		Mobile::pair($this->pairingInput($created['code'], 'web'), $this->webPairRequest('https://example.test', 'same-origin'));
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);

		// Clashes that keep happening stop after five tries, and nothing is returned.
		$this->protocolDb->grantInsertHashes = array();
		$this->protocolDb->duplicateGrantInserts = 9;
		$this->protocolDb->grant = null;
		try {
			$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));
			self::fail('A code was returned although it was never stored.');
		} catch (Domain_Error $error) {
			self::assertSame('slot_conflict', $error->error_code());
			self::assertSame(409, $error->status());
		}
		self::assertCount(5, $this->protocolDb->grantInsertHashes);
		self::assertNull($this->protocolDb->grant);
		self::assertCount(1, $this->auditRows('mobile.connect_link.create'));
	}

	/**
	 * Since plugin 0.1.230 WordPress decides each person's kind. The Secretary's
	 * phone sees exactly the fixture's people: two publishers, himself as an
	 * available administrator, and the Coordinator as an administrator he may
	 * not connect, with the reason. Older apps' keys come first.
	 */
	public function test_the_secretary_phone_lists_people_exactly_as_the_combined_fixture(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);

		$overview = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links());

		self::assertSame($fixture['combined']['overviewAsSecretary']['people'], $overview['people']);
		self::assertSame(array('people', 'links', 'webCodes'), array_keys($overview));
		self::assertSame("Only the Coordinator can connect another administrator's app.", $overview['people'][3]['reason']);
		// WordPress's own Connect links list is the same for the same account.
		self::assertSame($overview['people'], Mobile::connect_links_overview()['people']);
		// Deciding the kinds changes nobody's session: the phone's account is still signed in.
		self::assertSame(17, get_current_user_id());
	}

	/** The Coordinator may connect every administrator, so every person is available. */
	public function test_the_coordinator_may_connect_every_person(): void {
		$this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);

		$people = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people'];

		self::assertSame(array('publisher', 'publisher', 'administrator', 'administrator'), array_column($people, 'kind'));
		self::assertSame(array(true, true, true, true), array_column($people, 'available'));
		self::assertSame(array('Secretary', 'Coordinator'), array_column($people, 'roleLabel'));
		foreach ($people as $person) {
			self::assertArrayNotHasKey('reason', $person);
			self::assertArrayNotHasKey('scopes', $person, 'A phone gets no scopes.');
		}
	}

	/**
	 * The Secretary's phone makes an administrator link for his own account:
	 * an administrator grant with his own plan, stored and audited as a link,
	 * that the Android app redeems once in administrator mode only.
	 */
	public function test_an_administrator_link_from_the_phone_connects_that_administrator_once(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$plan = (new ReflectionMethod(Mobile::class, 'admin_pairing_plan'))->invoke(null, $GLOBALS['clm_test_users'][17]);

		$created = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link($fixture['combined']['adminLinkRequest']));

		self::assertSame(array_keys($fixture['combined']['createdAdminLink']), array_keys($created));
		self::assertSame(array('android', 'administrator', 'Secretary', 'Sam Secretary'), array($created['clientType'], $created['kind'], $created['roleLabel'], $created['participantName']));
		$code = $this->connectLinkCode($created['url']);
		self::assertSame($fixture['combined']['createdAdminLink']['url'], str_replace($code, $fixture['combined']['adminCode'], $created['url']));
		$grant = $this->protocolDb->grant;
		self::assertIsArray($grant);
		self::assertSame($created['id'], $grant['id']);
		self::assertSame('link', $grant['source']);
		self::assertSame('admin', $grant['mode']);
		self::assertSame('android', $grant['client_type']);
		self::assertSame(17, $grant['wp_user_id']);
		self::assertSame('participant-3', $grant['participant_id']);
		self::assertSame(17, $grant['created_by']);
		self::assertSame(implode(' ', $plan['scopes']), $grant['scopes'], 'The link carries exactly the account\'s administrator plan.');
		self::assertContains('assignments:self', $plan['scopes'], 'The publisher\'s own scope comes through the link.');
		self::assertSame(Crypto::token_hash($code, 'mobile.pairing'), $grant['token_hash']);
		// Bound to the maker's account and password and to the phone that made it.
		self::assertSame(
			(new ReflectionMethod(Mobile::class, 'issuer_device_hash'))->invoke(null, $GLOBALS['clm_test_users'][17], $created['id'], 'device-admin'),
			$grant['issuer_session_hash']
		);
		self::assertNotSame(
			(new ReflectionMethod(Mobile::class, 'issuer_account_hash'))->invoke(null, $GLOBALS['clm_test_users'][17], $created['id'], 'mobile.connect-link-issuer'),
			$grant['issuer_session_hash']
		);
		self::assertEqualsWithDelta(time() + DAY_IN_SECONDS, strtotime($created['expiresAt'] . ' UTC'), 5);
		$made = $this->auditRows('mobile.connect_link.create');
		self::assertCount(1, $made);
		$metadata = json_decode((string) $made[0]['metadata'], true);
		self::assertSame('admin:android', $metadata['kind']);
		self::assertSame('app', $metadata['source']);
		self::assertSame('device-admin', $metadata['deviceId'], 'The audit names the phone that made it.');
		self::assertSame(count($plan['scopes']), $metadata['count']);
		self::assertArrayNotHasKey('target_role', $metadata, 'His own link names no other person\'s role.');
		self::assertSame(array(), $this->auditRows('mobile.pairing.create'), 'It is not a WordPress one-time code.');
		self::assertStringNotContainsString($code, (string) json_encode($this->protocolDb->auditInserts));
		self::assertStringNotContainsString($code, (string) json_encode($grant));

		// Signing out of WordPress does not end it. The app must pair in
		// administrator mode: a publisher pairing is refused and uses nothing up.
		WP_Session_Tokens::get_instance(17)->destroy_all();
		$this->assertCodeRefused($code, 'android');
		self::assertNull($this->protocolDb->grant['consumed_at']);
		$this->assertCodeRefused($code, 'web', 'participant');
		self::assertNull($this->protocolDb->grant['consumed_at']);
		$credentials = Mobile::pair($this->pairingInput($code, 'android', 'admin'));

		self::assertSame('admin', $credentials['mode']);
		self::assertSame($plan['scopes'], $credentials['scopes']);
		self::assertSame(17, $this->protocolDb->lastDeviceInsert['wp_user_id']);
		self::assertSame('participant-3', $this->protocolDb->lastDeviceInsert['participant_id']);
		self::assertSame('admin', $this->protocolDb->lastDeviceInsert['mode']);
		self::assertSame('android', $this->protocolDb->lastDeviceInsert['platform']);
		$redeemed = $this->auditRows('mobile.connect_link.redeem');
		self::assertCount(1, $redeemed);
		self::assertStringContainsString('"kind":"admin:android"', (string) $redeemed[0]['metadata']);
		self::assertStringContainsString('"kind":"admin"', (string) $this->auditRows('mobile.device.paired')[0]['metadata']);
		$this->assertCodeRefused($code, 'android', 'admin');
		$this->assertCodeRefused($code, 'web', 'admin');
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/**
	 * An administrator connect link can also pair the iPhone/iPad web app in
	 * administrator mode when redeemed from a same-origin browser request.
	 */
	public function test_an_administrator_connect_link_pairs_the_web_app_as_that_administrator(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);

		$created = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link($fixture['combined']['adminLinkRequest']));
		$code    = $this->connectLinkCode($created['url']);
		$plan    = (new ReflectionMethod(Mobile::class, 'admin_pairing_plan'))->invoke(null, $GLOBALS['clm_test_users'][17]);

		// Publisher mode and non-same-origin web requests are refused without consuming the link.
		$this->assertCodeRefused($code, 'web', 'participant');
		try {
			Mobile::pair($this->pairingInput($code, 'web', 'admin'), $this->webPairRequest('https://other.example', 'same-origin'));
			self::fail('An administrator connect link paired a cross-origin web request.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_pairing', $error->error_code());
			self::assertSame(401, $error->status());
		}
		self::assertNull($this->protocolDb->grant['consumed_at']);

		$credentials = Mobile::pair($this->pairingInput($code, 'web', 'admin'), $this->webPairRequest('https://example.test', 'same-origin'));
		self::assertSame('admin', $credentials['mode']);
		self::assertSame($plan['scopes'], $credentials['scopes']);
		self::assertSame('web', $this->protocolDb->lastDeviceInsert['platform']);
		self::assertSame('admin', $this->protocolDb->lastDeviceInsert['mode']);
		self::assertSame(17, $this->protocolDb->lastDeviceInsert['wp_user_id']);
		$redeemed = $this->auditRows('mobile.connect_link.redeem');
		self::assertCount(1, $redeemed);
		self::assertStringContainsString('"kind":"admin:web"', (string) $redeemed[0]['metadata']);
		// Single-use: cannot be replayed on web or Android.
		$this->assertCodeRefused($code, 'web', 'admin');
		$this->assertCodeRefused($code, 'android', 'admin');
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/**
	 * An administrator's web code from the phone pairs the iPhone/iPad web app
	 * the way the web app tries every code: publisher first, refused without
	 * being used up, then administrator.
	 */
	public function test_an_administrator_web_code_from_the_phone_pairs_the_web_app_as_that_administrator(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);

		$created = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link($fixture['combined']['adminWebRequest']));

		self::assertSame(array_keys($fixture['combined']['createdAdminWeb']), array_keys($created));
		self::assertSame(array('web', 'administrator', 'Secretary'), array($created['clientType'], $created['kind'], $created['roleLabel']));
		self::assertMatchesRegularExpression('/\A[0-9A-HJKMNP-TV-Z]{12}\z/', $created['code']);
		self::assertSame($fixture['combined']['createdAdminWeb']['appUrl'], $created['appUrl']);
		self::assertSame(array('link', 'admin', 'web', 17, 'participant-3'), array($this->protocolDb->grant['source'], $this->protocolDb->grant['mode'], $this->protocolDb->grant['client_type'], $this->protocolDb->grant['wp_user_id'], $this->protocolDb->grant['participant_id']));
		self::assertStringContainsString('"kind":"admin:web"', (string) $this->auditRows('mobile.connect_link.create')[0]['metadata']);
		// The share text has the same shape for both kinds.
		$share = $fixture['combined']['adminShareText'];
		self::assertSame(1, preg_match('/^Connection code: (.+)$/m', $share, $line));
		self::assertSame(implode('-', str_split($fixture['combined']['createdAdminWeb']['code'], 4)), $line[1]);
		self::assertSame(
			str_replace(implode('-', str_split($fixture['createdWeb']['code'], 4)), $line[1], $fixture['iphoneShareText']),
			$share
		);

		$this->assertCodeRefused($created['code'], 'android', 'admin');
		$this->assertCodeRefused($created['code'], 'web');
		self::assertNull($this->protocolDb->grant['consumed_at']);
		$credentials = Mobile::pair($this->pairingInput($created['code'], 'web', 'admin'), $this->webPairRequest('https://example.test', 'same-origin'));

		self::assertSame('admin', $credentials['mode']);
		self::assertSame('web', $this->protocolDb->lastDeviceInsert['platform']);
		self::assertSame(17, $this->protocolDb->lastDeviceInsert['wp_user_id']);
		self::assertStringContainsString('"kind":"admin:web"', (string) $this->auditRows('mobile.connect_link.redeem')[0]['metadata']);
	}

	/**
	 * The Coordinator's phone connects another administrator: the grant acts as
	 * that account, with that account's plan, never the Coordinator's, and is
	 * audited as being for another person with that person's role.
	 */
	public function test_the_coordinators_phone_connects_another_administrator_with_that_persons_plan(): void {
		$ids = $this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$plan = (new ReflectionMethod(Mobile::class, 'admin_pairing_plan'))->invoke(null, $GLOBALS['clm_test_users'][$ids['secretary']]);
		$own = (new ReflectionMethod(Mobile::class, 'admin_pairing_plan'))->invoke(null, $GLOBALS['clm_test_users'][17]);
		self::assertNotSame($own['scopes'], $plan['scopes']);

		foreach (array('android', 'web') as $clientType) {
			$created = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => $clientType)));

			self::assertSame('administrator', $created['kind'], $clientType);
			self::assertSame('Secretary', $created['roleLabel'], $clientType);
			self::assertSame($ids['secretary'], $this->protocolDb->grant['wp_user_id'], $clientType);
			self::assertSame(17, $this->protocolDb->grant['created_by'], $clientType);
			self::assertSame(implode(' ', $plan['scopes']), $this->protocolDb->grant['scopes'], $clientType);
			self::assertNotContains('territories:manage', explode(' ', (string) $this->protocolDb->grant['scopes']), 'A Secretary has no territory authority, whatever the maker holds.');
			$metadata = json_decode((string) $this->auditRows('mobile.connect_link.create')[array_search($clientType, array('android', 'web'), true)]['metadata'], true);
			self::assertSame('admin:' . $clientType . ':for_other', $metadata['kind']);
			self::assertSame(Capabilities::ROLE_SECRETARY, $metadata['target_role']);
			self::assertSame(17, get_current_user_id(), 'The maker is signed in again after the plan is computed.');
		}

		$link = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android')));
		$credentials = Mobile::pair($this->pairingInput($this->connectLinkCode($link['url']), 'android', 'admin'));
		self::assertSame($plan['scopes'], $credentials['scopes']);
		self::assertSame($ids['secretary'], $this->protocolDb->lastDeviceInsert['wp_user_id']);
		self::assertSame(17, $this->protocolDb->lastDeviceInsert['created_by']);
		self::assertStringContainsString('"kind":"admin:android:for_other"', (string) $this->auditRows('mobile.connect_link.redeem')[0]['metadata']);

		// His own publisher is his own administrator link, with his own plan.
		wp_set_current_user(17);
		$mine = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-4', 'clientType' => 'android')));
		self::assertSame(array('administrator', 'Coordinator'), array($mine['kind'], $mine['roleLabel']));
		self::assertSame(array(17, 17, 'participant-4'), array($this->protocolDb->grant['wp_user_id'], $this->protocolDb->grant['created_by'], $this->protocolDb->grant['participant_id']));
		self::assertSame(implode(' ', $own['scopes']), $this->protocolDb->grant['scopes']);
		$metadata = json_decode((string) $this->auditRows('mobile.connect_link.create')[3]['metadata'], true);
		self::assertSame('admin:android', $metadata['kind']);
		self::assertArrayNotHasKey('target_role', $metadata);
	}

	/**
	 * A Secretary who names another administrator is refused, on the phone and
	 * in WordPress, for every device and app version, and nothing is made.
	 */
	public function test_a_secretary_cannot_connect_another_administrator_anywhere(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$refusal = $fixture['combined']['refusals']['anotherAdministrator'];

		foreach (
			array(
				'phone, Android link'   => fn (): array => $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-4', 'clientType' => 'android'))),
				'phone, iPhone code'    => fn (): array => $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-4', 'clientType' => 'web'))),
				'phone, an older app'   => fn (): array => $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-4'))),
				'WordPress link'        => static fn (): array => Mobile::create_connect_link(array('participantId' => 'participant-4', 'clientType' => 'android')),
				'WordPress, older page' => static fn (): array => Mobile::create_connect_link(array('participantId' => 'participant-4')),
				'WordPress code'        => static fn (): array => Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'participantId' => 'participant-4')),
				'WordPress iPhone code' => static fn (): array => Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'web', 'participantId' => 'participant-4')),
				'WordPress by account'  => static fn (): array => Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'wpUserId' => 18)),
			) as $case => $call
		) {
			try {
				$call();
				self::fail('A Secretary connected another administrator: ' . $case . '.');
			} catch (Domain_Error $error) {
				self::assertSame($refusal['status'], $error->status(), $case);
				self::assertSame($refusal['code'], $error->error_code(), $case);
				self::assertSame("Only the Coordinator can connect another administrator's app.", $error->getMessage(), $case);
			}
		}
		self::assertNull($this->protocolDb->grant, 'Nothing is stored for a refusal.');
		self::assertSame(array(), $this->auditRows('mobile.connect_link.create'));
		self::assertSame(array(), $this->auditRows('mobile.pairing.create'));
	}

	/**
	 * An app before 0.64.0 sends no clientType. It still gets a publisher's old
	 * link in exactly its four keys, but an administrator is refused with 426,
	 * before anything is made, since that app cannot pair from an
	 * administrator link.
	 */
	public function test_an_older_app_gets_the_old_link_for_a_publisher_and_426_for_an_administrator(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$refusal = $fixture['combined']['refusals']['olderAppForAdministrator'];

		try {
			$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3')));
			self::fail('An older app made an administrator link.');
		} catch (Domain_Error $error) {
			self::assertSame($refusal['status'], $error->status());
			self::assertSame($refusal['code'], $error->error_code());
			self::assertSame("Update the app, or make Sam Secretary's code on the Mobile App page in WordPress.", $error->getMessage());
		}
		self::assertNull($this->protocolDb->grant);
		self::assertSame(array(), $this->auditRows('mobile.connect_link.create'));

		$link = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1')));
		self::assertSame(array_keys($fixture['created']), array_keys($link));
		self::assertSame($fixture['link'], str_replace($this->connectLinkCode($link['url']), $fixture['code'], $link['url']));
		self::assertSame('participant', $this->protocolDb->grant['mode']);
		self::assertSame('Jordan Ellis', $link['participantName']);
	}

	/**
	 * A new app's publisher link carries the fixture's keys; only an
	 * administrator's link has m=a. Adding m=a to a publisher's link gains
	 * nothing: the administrator-mode pairing it asks for is refused, nothing
	 * is used up, and the link still connects the publisher.
	 */
	public function test_a_new_apps_publisher_link_and_code_say_they_are_a_publishers(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);

		$link = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link($fixture['combined']['publisherLinkRequest']));

		self::assertSame(array_keys($fixture['combined']['createdPublisherLink']), array_keys($link));
		self::assertSame(array('android', 'publisher'), array($link['clientType'], $link['kind']));
		self::assertSame($fixture['combined']['createdPublisherLink']['url'], str_replace($this->connectLinkCode($link['url']), $fixture['code'], $link['url']));
		self::assertStringNotContainsString('m=a', $link['url']);
		self::assertSame(array('participant', null), array($this->protocolDb->grant['mode'], $this->protocolDb->grant['wp_user_id']));
		$code = $this->connectLinkCode($link['url']);
		$this->assertCodeRefused($code, 'android', 'admin');
		self::assertNull($this->protocolDb->grant['consumed_at'], 'A refused administrator-mode pairing uses nothing up.');
		self::assertSame('participant', Mobile::pair($this->pairingInput($code, 'android'))['mode']);
		self::assertNull($this->protocolDb->lastDeviceInsert['wp_user_id']);
		self::assertSame('participant-1', $this->protocolDb->lastDeviceInsert['participant_id']);

		wp_set_current_user(17);
		$web = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-2', 'clientType' => 'web')));
		self::assertSame(array_keys($fixture['createdWeb']), array_keys($web));
		self::assertSame('publisher', $web['kind']);
	}

	/**
	 * Only an Android administrator phone makes an administrator's code or
	 * link: the iPhone/iPad administrator web app's key is not hardware-backed.
	 * It lists administrators as unavailable and still makes publishers' links.
	 */
	public function test_an_administrator_web_app_cannot_make_an_administrators_code(): void {
		$this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);

		$people = $this->onAdminWebApp(static fn (): array => Mobile::device_connect_links())['people'];
		self::assertSame(array(true, true, false, false), array_column($people, 'available'));
		self::assertSame(
			array("An administrator's code or link is made on an Android administrator phone or on the Mobile App page in WordPress."),
			array_values(array_unique(array_filter(array_column($people, 'reason'))))
		);
		// The web app itself sends no clientType: it gets the same 403, not the
		// 409 an older Android app gets for an administrator.
		foreach (array('android' => array('clientType' => 'android'), 'web' => array('clientType' => 'web'), 'no clientType' => array()) as $case => $body) {
			try {
				$this->onAdminWebApp(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3') + $body));
				self::fail('An administrator web app made an administrator\'s code or link: ' . $case . '.');
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status(), $case);
				self::assertSame('forbidden', $error->error_code(), $case);
				self::assertSame("An administrator's code or link is made on an Android administrator phone or on the Mobile App page in WordPress.", $error->getMessage(), $case);
			}
		}
		self::assertNull($this->protocolDb->grant);
		self::assertSame('publisher', $this->onAdminWebApp(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')))['kind']);
	}

	/**
	 * Only a Coordinator's, Secretary's or Service Overseer's linked publisher is
	 * an administrator, and only while WordPress accepts that account: a Group
	 * Overseer, an account without a congregation role (WordPress Administrator
	 * recovery included), and an account WordPress refuses are publishers.
	 */
	public function test_everyone_but_an_accepted_administrator_is_a_publisher(): void {
		$this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$this->addAccount(19, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults());
		$GLOBALS['clm_test_users'][20] = new WP_User(20, array('administrator'), $this->exactRoleCaps(Capabilities::all()));
		$this->protocolDb->userLinks[19] = $this->activeUserLink(19, 'participant-1', 1);
		$this->protocolDb->userLinks[20] = $this->activeUserLink(20, 'participant-2', 2);

		$people = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people'];
		self::assertSame(array('publisher', 'publisher', 'administrator', 'administrator'), array_column($people, 'kind'));
		$link = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android')));
		self::assertSame('publisher', $link['kind']);
		self::assertSame(array('participant', null), array($this->protocolDb->grant['mode'], $this->protocolDb->grant['wp_user_id']));

		// A Service Overseer is an administrator too.
		$GLOBALS['clm_test_users'][19] = new WP_User(19, array(Capabilities::ROLE_SERVICE_OVERSEER), $this->exactRoleCaps(Capabilities::service_overseer_defaults()));
		$GLOBALS['clm_test_users'][19]->display_name = 'Account 19';
		$people = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people'];
		self::assertSame('administrator', $people[0]['kind']);
		self::assertSame('Service Overseer', $people[0]['roleLabel']);

		// WordPress refuses the Secretary's plan (his account lost its schedule permissions): he is a publisher.
		$GLOBALS['clm_test_users'][18]->remove_cap(Capabilities::MANAGE_MEETING_PROGRAM);
		$GLOBALS['clm_test_users'][18]->remove_cap(Capabilities::MANAGE_SERVICE_SCHEDULE);
		$people = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people'];
		self::assertSame('publisher', $people[2]['kind']);
		self::assertArrayNotHasKey('roleLabel', $people[2]);
		$link = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android')));
		self::assertSame('publisher', $link['kind']);
		self::assertSame('participant', $this->protocolDb->grant['mode']);
	}

	/**
	 * A Group Overseer who coordinates public talks (a valid Public Talk
	 * Coordinator duty) is an administrator: his phone carries the public-talk
	 * scopes, which a publisher's connection cannot. As for any other
	 * administrator, only the Coordinator (or he himself) may connect him, his
	 * link carries exactly his own plan, and the row names his role. Without
	 * the duty he is a publisher, as every other Group Overseer is.
	 */
	public function test_a_group_overseer_who_coordinates_public_talks_is_an_administrator(): void {
		Special_Assignments::clear_cache();
		try {
			$this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
			$this->addAccount(19, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults());
			$GLOBALS['clm_test_users'][19]->display_name = 'Graham Elder';
			$this->protocolDb->userLinks[19] = $this->activeUserLink(19, 'participant-1', 1);
			$this->protocolDb->elders = array('participant-1');

			$people = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people'];
			self::assertSame(array('publisher', true), array($people[0]['kind'], $people[0]['available']), 'Without the duty he is a publisher.');

			$this->protocolDb->specialAssignmentRows[19] = array(
				array('user_id' => 19, 'assignment' => Special_Assignments::TALK_COORDINATOR, 'assigned_by' => 17, 'created_at' => '2030-01-01 00:00:00'),
			);
			Special_Assignments::clear_cache();
			$people = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people'];
			self::assertSame(
				array('id' => 'participant-1', 'displayName' => 'Jordan Ellis', 'groupLabel' => 'Group 1', 'kind' => 'administrator', 'roleLabel' => 'Group Overseer', 'available' => true),
				$people[0]
			);
			$plan = (new ReflectionMethod(Mobile::class, 'admin_pairing_plan'))->invoke(null, $GLOBALS['clm_test_users'][19]);
			self::assertSame(array('participant-1', 1), array($plan['participantId'], $plan['groupId']));
			self::assertContains('public-talks:candidates', $plan['scopes']);
			self::assertContains('assignments:self', $plan['scopes']);
			self::assertNotContains('territories:manage', $plan['scopes'], 'He coordinates talks, never territories.');

			// The Coordinator's phone connects him with his own plan.
			$link = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android')));
			self::assertSame(array('administrator', 'Group Overseer'), array($link['kind'], $link['roleLabel']));
			self::assertStringEndsWith('&m=a', $link['url']);
			self::assertSame(array('admin', 19, 17), array($this->protocolDb->grant['mode'], $this->protocolDb->grant['wp_user_id'], $this->protocolDb->grant['created_by']));
			self::assertSame(implode(' ', $plan['scopes']), $this->protocolDb->grant['scopes']);
			$metadata = json_decode((string) $this->auditRows('mobile.connect_link.create')[0]['metadata'], true);
			self::assertSame(array('admin:android:for_other', Capabilities::ROLE_GROUP_OVERSEER), array($metadata['kind'], $metadata['target_role']));
			$row = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['links'][0];
			self::assertSame(array('administrator', 'Group Overseer'), array($row['kind'], $row['roleLabel']));
			$credentials = Mobile::pair($this->pairingInput($this->connectLinkCode($link['url']), 'android', 'admin'));
			self::assertSame($plan['scopes'], $credentials['scopes']);
			self::assertSame(array(19, 'participant-1'), array($this->protocolDb->lastDeviceInsert['wp_user_id'], $this->protocolDb->lastDeviceInsert['participant_id']));

			// WordPress's list offers him as an administrator with that plan.
			wp_set_current_user(17);
			$listed = Mobile::pairing_people()['people'][0];
			self::assertSame(array('administrator', 'Group Overseer', true, $plan['scopes']), array($listed['kind'], $listed['roleLabel'], $listed['available'], $listed['scopes']));

			// The Secretary may not connect him, on the phone or in WordPress.
			$this->signInAs(18);
			foreach (
				array(
					'phone'     => fn (): array => $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web'))),
					'WordPress' => static fn (): array => Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'participantId' => 'participant-1')),
				) as $case => $call
			) {
				try {
					$call();
					self::fail('The Secretary connected a Group Overseer who coordinates talks: ' . $case . '.');
				} catch (Domain_Error $error) {
					self::assertSame(array(403, 'connect_administrator_forbidden'), array($error->status(), $error->error_code()), $case);
				}
			}
			self::assertSame("Only the Coordinator can connect another administrator's app.", $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people'][0]['reason']);

			// He may make his own code on the Mobile App page.
			$this->signInAs(19);
			$own = Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'wpUserId' => 19));
			self::assertSame(array('administrator', 'Group Overseer', $plan['scopes']), array($own['kind'], $own['roleLabel'], $own['scopes']));
			self::assertStringContainsString('"kind":"admin:android"', (string) $this->auditRows('mobile.pairing.create')[0]['metadata']);
			self::assertStringNotContainsString('for_other', (string) $this->auditRows('mobile.pairing.create')[0]['metadata']);
		} finally {
			Special_Assignments::clear_cache();
		}
	}

	/**
	 * An administrator's link stops when its maker's password changes, when
	 * the maker is no longer the Coordinator or Secretary, when a link for
	 * another person's maker is no longer the Coordinator, and when the
	 * person's account link changes; a refusal uses nothing up.
	 */
	public function test_an_administrator_link_stops_when_its_maker_or_its_person_changes(): void {
		$ids = $this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$coordinator = $GLOBALS['clm_test_users'][17];
		$password = $coordinator->user_pass;
		$code = $this->connectLinkCode($this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android')))['url']);

		$coordinator->user_pass = '$changed$password-hash';
		$this->assertCodeRefused($code, 'android', 'admin');
		$coordinator->user_pass = $password;

		// The maker is a Secretary now: still a link manager, but not the Coordinator another person's link needs.
		$GLOBALS['clm_test_users'][17] = new WP_User(17, array(Capabilities::ROLE_SECRETARY), $this->exactRoleCaps(Capabilities::secretary_defaults()));
		$GLOBALS['clm_test_users'][17]->user_pass = $password;
		$this->assertCodeRefused($code, 'android', 'admin');
		$GLOBALS['clm_test_users'][17] = $coordinator;

		// The person's account is linked to another publisher now.
		$this->protocolDb->userLinks[$ids['secretary']] = $this->activeUserLink($ids['secretary'], 'participant-1', 1);
		try {
			Mobile::pair($this->pairingInput($code, 'android', 'admin'));
			self::fail('An administrator link connected after its person\'s account link changed.');
		} catch (Domain_Error $error) {
			self::assertSame('pairing_target_inactive', $error->error_code());
		}
		$this->protocolDb->userLinks[$ids['secretary']] = $this->activeUserLink($ids['secretary'], 'participant-3', 1);

		self::assertNull($this->protocolDb->grant['consumed_at']);
		self::assertSame(0, $this->protocolDb->deviceInsertCount);
		Mobile::pair($this->pairingInput($code, 'android', 'admin'));
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/** An administrator's own link stops when the maker is no longer the Coordinator or Secretary. */
	public function test_an_administrators_own_link_stops_when_he_loses_the_role(): void {
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$secretary = $GLOBALS['clm_test_users'][17];
		$code = $this->connectLinkCode($this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android')))['url']);

		$GLOBALS['clm_test_users'][17] = new WP_User(17, array(Capabilities::ROLE_SERVICE_OVERSEER), $this->exactRoleCaps(Capabilities::service_overseer_defaults()));
		$GLOBALS['clm_test_users'][17]->user_pass = $secretary->user_pass;
		$this->assertCodeRefused($code, 'android', 'admin');
		$GLOBALS['clm_test_users'][17] = $secretary;
		Mobile::pair($this->pairingInput($code, 'android', 'admin'));
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/**
	 * An administrator's link is listed with its kind and the account's role,
	 * revoked like any link from the phone or WordPress, with its kind in the
	 * audit, and a revoked one never connects.
	 */
	public function test_an_administrator_link_is_listed_and_revoked_like_any_link(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$created = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android')));

		$row = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['links'][0];
		self::assertSame(array_keys($fixture['combined']['overviewAsSecretary']['links'][0]), array_keys($row));
		self::assertSame(array('administrator', 'Secretary', 'android', 'waiting', 'Sam Secretary'), array($row['kind'], $row['roleLabel'], $row['clientType'], $row['status'], $row['participantName']));
		self::assertSame($row, Mobile::connect_links_overview()['links'][0]);
		self::assertStringNotContainsString($this->connectLinkCode($created['url']), (string) json_encode($row));

		$after = $this->onAdminPhone(static fn (): array => Mobile::device_revoke_connect_link($created['id']));
		self::assertSame('revoked', $after['links'][0]['status']);
		self::assertSame('administrator', $after['links'][0]['kind']);
		$revoked = $this->auditRows('mobile.connect_link.revoke');
		self::assertCount(1, $revoked);
		self::assertStringContainsString('"kind":"admin:android"', (string) $revoked[0]['metadata']);
		self::assertStringContainsString('"source":"app"', (string) $revoked[0]['metadata']);
		$this->assertCodeRefused($this->connectLinkCode($created['url']), 'android', 'admin');

		$web = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'web')));
		Mobile::revoke_connect_link($web['id']);
		self::assertStringContainsString('"kind":"admin:web"', (string) $this->auditRows('mobile.connect_link.revoke')[1]['metadata']);
		self::assertStringContainsString('"source":"wp_admin"', (string) $this->auditRows('mobile.connect_link.revoke')[1]['metadata']);
		$this->assertCodeRefused($web['code'], 'web', 'admin');
		// Never a WordPress one-time code.
		self::assertSame(array(), Mobile::waiting_pairing_codes()['codes']);
	}

	/**
	 * A phone makes an administrator's code under the access lock, after
	 * reading itself again: a phone disconnected meanwhile makes nothing.
	 * Administrators' links count with the maker's other links (50 waiting).
	 */
	public function test_an_administrators_code_from_a_phone_is_made_under_the_access_lock(): void {
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$this->protocolDb->abuseLockEvents = array();
		$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android')));
		self::assertContains('acquire', array_column($this->protocolDb->abuseLockEvents, 'operation'), 'The access-provisioning lock was taken.');
		$this->protocolDb->grant = null;

		$this->protocolDb->otherDevices['device-admin']['revoked_at'] = gmdate('Y-m-d H:i:s');
		try {
			$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android')));
			self::fail('A disconnected phone made an administrator\'s link.');
		} catch (Domain_Error $error) {
			self::assertSame(401, $error->status());
		}
		self::assertNull($this->protocolDb->grant);

		// Connected again (a new phone), but 50 links and codes are waiting.
		unset($this->protocolDb->otherDevices['device-admin']);
		$this->protocolDb->waitingLinkCount = 50;
		try {
			$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'web')));
			self::fail('A 51st waiting link or code was made.');
		} catch (Domain_Error $error) {
			self::assertSame(429, $error->status());
			self::assertSame('rate_limited', $error->error_code());
		}
		self::assertNull($this->protocolDb->grant);
		self::assertCount(1, $this->auditRows('mobile.connect_link.create'));
	}

	/**
	 * A phone needs no WordPress sign-in to make an administrator's link or
	 * code, so what it made ends with it: once that phone is disconnected,
	 * the link and the code never connect, even while the maker's other phones
	 * stay connected, and nothing is used up. The audit names the phone.
	 * WordPress's own administrator links, and the publishers' links the phone
	 * made, keep their account binding.
	 */
	public function test_a_phones_administrator_links_and_codes_stop_when_that_phone_is_disconnected(): void {
		$ids = $this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$made = array();
		foreach (array('participant-3' => 'android', 'participant-1' => 'android') as $participantId => $clientType) {
			$created = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => $participantId, 'clientType' => $clientType)));
			$made[$participantId] = array($this->connectLinkCode($created['url']), $this->protocolDb->grant);
		}
		$web = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'web')));
		$made['web'] = array($web['code'], $this->protocolDb->grant);
		self::assertSame(array('admin', 'participant', 'admin'), array_column(array_column($made, 1), 'mode'));
		foreach ($this->auditRows('mobile.connect_link.create') as $row) {
			self::assertSame('device-admin', json_decode((string) $row['metadata'], true)['deviceId'], 'The audit names the phone that made it.');
		}
		// The publisher's link keeps the account binding links have always had.
		self::assertSame(
			(new ReflectionMethod(Mobile::class, 'issuer_account_hash'))->invoke(null, $GLOBALS['clm_test_users'][17], $made['participant-1'][1]['id'], 'mobile.connect-link-issuer'),
			$made['participant-1'][1]['issuer_session_hash']
		);

		// The phone is lost and disconnected; the Coordinator's other phone stays connected.
		$this->protocolDb->otherDevices['device-admin']['revoked_at'] = gmdate('Y-m-d H:i:s');
		$this->protocolDb->otherDevices['coordinator-tablet'] = array('id' => 'coordinator-tablet', 'wp_user_id' => 17, 'mode' => 'admin', 'platform' => 'android', 'revoked_at' => null);
		foreach (array('administrator link' => array($made['participant-3'], 'android'), 'administrator iPhone code' => array($made['web'], 'web')) as $case => [[$code, $grant], $platform]) {
			$this->protocolDb->grant = $grant;
			$this->assertCodeRefused($code, $platform, 'admin');
			self::assertNull($this->protocolDb->grant['consumed_at'], $case . ': nothing is used up.');
			self::assertNull($this->protocolDb->grant['revoked_at'], $case);
		}
		self::assertSame(0, $this->protocolDb->deviceInsertCount);

		// The publisher's link from the same phone still connects, as before.
		[$code, $grant] = $made['participant-1'];
		$this->protocolDb->grant = $grant;
		self::assertSame('participant', Mobile::pair($this->pairingInput($code, 'android'))['mode']);

		// An administrator link made in WordPress is bound to the account only.
		wp_set_current_user(17);
		$wordpress = Mobile::create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android'));
		self::assertStringEndsWith('&m=a', $wordpress['url']);
		self::assertArrayNotHasKey('deviceId', json_decode((string) $this->auditRows('mobile.connect_link.create')[3]['metadata'], true));
		Mobile::pair($this->pairingInput($this->connectLinkCode($wordpress['url']), 'android', 'admin'));
		self::assertSame($ids['secretary'], $this->protocolDb->lastDeviceInsert['wp_user_id']);
		self::assertSame(2, $this->protocolDb->deviceInsertCount);
	}

	/** An administrator's link or code needs the same site configuration as a publisher's. */
	public function test_an_administrators_link_and_code_need_the_site(): void {
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$GLOBALS['clm_test_rest_url'] = 'https://api.example.test/wp-json';
		try {
			foreach (array('android' => 'mobile_connection_configuration_required', 'web' => 'participant_web_configuration_required') as $clientType => $code) {
				try {
					$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => $clientType)));
					self::fail('An administrator\'s ' . $clientType . ' code was made for a REST API on another host.');
				} catch (Domain_Error $error) {
					self::assertSame(409, $error->status());
					self::assertSame($code, $error->error_code());
				}
			}
		} finally {
			unset($GLOBALS['clm_test_rest_url']);
		}
		self::assertNull($this->protocolDb->grant);
		self::assertSame(array(), $this->auditRows('mobile.connect_link.create'));
	}

	/**
	 * A Mobile App page left open across the update to 0.1.230 sends exactly
	 * {participantId} and accepts only a publisher's link. It still gets a
	 * publisher's link in the old four keys, but an administrator is refused
	 * with 426 before anything is made, so no administrator link is left
	 * waiting that the page could not show.
	 */
	public function test_an_older_mobile_app_page_gets_the_old_link_for_a_publisher_and_426_for_an_administrator(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$refusal = $fixture['combined']['refusals']['olderAppForAdministrator'];

		try {
			Mobile::create_connect_link(array('participantId' => 'participant-3'));
			self::fail('An older Mobile App page made an administrator link it cannot show.');
		} catch (Domain_Error $error) {
			self::assertSame($refusal['status'], $error->status());
			self::assertSame($refusal['code'], $error->error_code());
			self::assertSame("WordPress was updated since this page loaded. Reload the page, then create Sam Secretary's link again.", $error->getMessage());
		}
		self::assertNull($this->protocolDb->grant, 'Nothing is stored for a refusal.');
		self::assertSame(array(), $this->auditRows('mobile.connect_link.create'));

		$link = Mobile::create_connect_link(array('participantId' => 'participant-1'));
		self::assertSame(array_keys($fixture['created']), array_keys($link));
		self::assertStringNotContainsString('m=a', $link['url']);
		self::assertSame('participant', $this->protocolDb->grant['mode']);

		// The new page names the device, and only 'android' is a link.
		foreach (array('web', 'ios', '') as $clientType) {
			try {
				Mobile::create_connect_link(array('participantId' => 'participant-3', 'clientType' => $clientType));
				self::fail('WordPress made a connect link for clientType ' . $clientType . '.');
			} catch (Domain_Error $error) {
				self::assertSame(400, $error->status(), $clientType);
			}
		}
		self::assertCount(1, $this->auditRows('mobile.connect_link.create'));
	}

	/**
	 * A connect link can be an administrator grant, so, as for Create one-time
	 * code, WordPress makes one only from a live, bound browser session.
	 */
	public function test_wordpress_connect_links_need_a_bound_browser_session(): void {
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$previousToken = $GLOBALS['clm_test_session_token'];
		$token = 'pre-binding-wordpress-session';
		$GLOBALS['clm_test_session_token'] = $token;
		$GLOBALS['clm_test_sessions'][17][$token] = array('expiration' => time() + HOUR_IN_SECONDS, 'login' => time());
		try {
			foreach (array('participant-3' => 'an administrator', 'participant-1' => 'a publisher') as $participantId => $who) {
				try {
					Mobile::create_connect_link(array('participantId' => $participantId, 'clientType' => 'android'));
					self::fail('An unbound WordPress session made a connect link for ' . $who . '.');
				} catch (Domain_Error $error) {
					self::assertSame(403, $error->status(), $who);
					self::assertSame('cookie_session_required', $error->error_code(), $who);
				}
			}
		} finally {
			$GLOBALS['clm_test_session_token'] = $previousToken;
		}
		self::assertNull($this->protocolDb->grant, 'Nothing is stored for a refusal.');
		self::assertSame(array(), $this->auditRows('mobile.connect_link.create'));

		// The same person's bound session makes it.
		self::assertSame('administrator', Mobile::create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android'))['kind']);
	}

	/** WordPress's Connect links make an administrator's link for an administrator, as the phone does. */
	public function test_wordpress_connect_links_follow_the_person(): void {
		$fixture = $this->connectLinksFixture();
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);

		$admin = Mobile::create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android'));
		self::assertSame(array_keys($fixture['combined']['createdAdminLink']), array_keys($admin));
		self::assertStringEndsWith('&m=a', $admin['url']);
		self::assertSame(array('admin', 17), array($this->protocolDb->grant['mode'], $this->protocolDb->grant['wp_user_id']));
		$metadata = json_decode((string) $this->auditRows('mobile.connect_link.create')[0]['metadata'], true);
		self::assertSame(array('admin:android', 'wp_admin'), array($metadata['kind'], $metadata['source']));

		$publisher = Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'));
		self::assertSame(array_keys($fixture['combined']['createdPublisherLink']), array_keys($publisher));
		self::assertSame('participant', $this->protocolDb->grant['mode']);
	}

	/**
	 * Since plugin 0.1.230 the Mobile App page names only the person and the
	 * device ({mode: "auto"}); WordPress decides the kind, and the answer says
	 * it. Explicit bodies of older pages work as before, without a kind.
	 */
	public function test_a_wordpress_one_time_code_for_a_person_is_the_kind_wordpress_decides(): void {
		$ids = $this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$plan = (new ReflectionMethod(Mobile::class, 'admin_pairing_plan'))->invoke(null, $GLOBALS['clm_test_users'][$ids['secretary']]);

		$publisher = Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'participantId' => 'participant-1'));
		self::assertSame(array('participant', 'publisher'), array($publisher['mode'], $publisher['kind']));
		self::assertArrayNotHasKey('roleLabel', $publisher);
		self::assertSame(array('schedule:read', 'assignments:self'), $publisher['scopes']);
		self::assertSame(array('participant-1', null, 'account_code'), array($this->protocolDb->grant['participant_id'], $this->protocolDb->grant['wp_user_id'], $this->protocolDb->grant['source']));
		self::assertNotNull($publisher['pairingQrSvgDataUri'] ?? null, 'An Android code keeps its pairing QR.');

		$other = Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'web', 'participantId' => 'participant-3'));
		self::assertSame(array('admin', 'web', 'administrator', 'Secretary'), array($other['mode'], $other['clientType'], $other['kind'], $other['roleLabel']));
		self::assertSame($plan['scopes'], $other['scopes']);
		self::assertSame(array($ids['secretary'], 'participant-3', 17), array($this->protocolDb->grant['wp_user_id'], $this->protocolDb->grant['participant_id'], $this->protocolDb->grant['created_by']));
		self::assertSame('admin', json_decode((string) $other['pairingPayload'], true)['mode']);
		$metadata = json_decode((string) $this->auditRows('mobile.pairing.create')[1]['metadata'], true);
		self::assertSame(array('admin:web:for_other', Capabilities::ROLE_SECRETARY), array($metadata['kind'], $metadata['target_role']));
		// The administrator code pairs only in administrator mode, as that account.
		$this->assertCodeRefused((string) $other['pairingCode'], 'web');
		Mobile::pair($this->pairingInput((string) $other['pairingCode'], 'web', 'admin'), $this->webPairRequest('https://example.test', 'same-origin'));
		self::assertSame($ids['secretary'], $this->protocolDb->lastDeviceInsert['wp_user_id']);
		// Pairing is its own request; the Coordinator's page goes on.
		wp_set_current_user(17);

		$own = Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'participantId' => 'participant-4'));
		self::assertSame(array('admin', 'Coordinator'), array($own['mode'], $own['roleLabel']));
		self::assertStringContainsString('"kind":"admin:android"', (string) $this->auditRows('mobile.pairing.create')[2]['metadata']);
		self::assertStringNotContainsString('target_role', (string) $this->auditRows('mobile.pairing.create')[2]['metadata']);

		// Older pages' explicit bodies: unchanged answers, without a kind.
		$explicit = Mobile::create_pairing(array('mode' => 'participant', 'clientType' => 'android', 'participantId' => 'participant-3'));
		self::assertSame(array('id', 'mode', 'clientType', 'scopes', 'expiresAt', 'pairingCode', 'pairingPayload', 'pairingQrSvgDataUri'), array_keys($explicit));
		self::assertSame('participant', $explicit['mode']);
	}

	/** An administrator account linked to no listed publisher is named by its account ID. */
	public function test_a_wordpress_one_time_code_for_an_administrator_account(): void {
		$this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$this->addAccount(21, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults());
		$this->addAccount(22, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults());

		$code = Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'wpUserId' => 21));
		self::assertSame(array('admin', 'administrator', 'Service Overseer'), array($code['mode'], $code['kind'], $code['roleLabel']));
		self::assertSame(array(21, null), array($this->protocolDb->grant['wp_user_id'], $this->protocolDb->grant['participant_id']));
		self::assertNotContains('assignments:self', $code['scopes'], 'An unlinked account has no publisher of its own.');

		foreach (
			array(
				'a Group Overseer'   => array(array('wpUserId' => 22), 409, 'pairing_target_unavailable'),
				'an unknown account' => array(array('wpUserId' => 404), 404, 'not_found'),
				'nobody'             => array(array(), 400, 'validation_error'),
				'two people'         => array(array('wpUserId' => 21, 'participantId' => 'participant-1'), 400, 'validation_error'),
			) as $case => [$person, $status, $errorCode]
		) {
			try {
				Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android') + $person);
				self::fail('A code was made for ' . $case . '.');
			} catch (Domain_Error $error) {
				self::assertSame($status, $error->status(), $case);
				if ('validation_error' !== $errorCode) {
					self::assertSame($errorCode, $error->error_code(), $case);
				}
			}
		}
		self::assertCount(1, $this->auditRows('mobile.pairing.create'));
	}

	/**
	 * Only the exact Coordinator may name another account. Anyone else gets
	 * the same 403 before the account is read, whether it is missing, a Group
	 * Overseer, a broken or a healthy administrator, so the answer reveals
	 * nothing about it; his own account is still his to connect. The
	 * Coordinator is told what WordPress finds.
	 */
	public function test_only_the_coordinator_learns_anything_about_another_account(): void {
		$ids = $this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$this->addAccount(21, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults());
		$this->addAccount(22, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults());
		$this->addAccount(23, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults());
		// Account 22's publisher is no longer active, so WordPress refuses its plan.
		$this->protocolDb->userLinks[22] = array_merge($this->activeUserLink(22, 'participant-gone', 1), array('participant_active' => 0));
		$accounts = array(
			'a missing account'       => 404,
			'a Group Overseer'        => 23,
			'a broken administrator'  => 22,
			'a healthy administrator' => 21,
			'the Coordinator'         => $ids['coordinator'],
		);

		$refusals = array();
		foreach ($accounts as $case => $userId) {
			try {
				Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'wpUserId' => $userId));
				self::fail('The Secretary made a code for ' . $case . '.');
			} catch (Domain_Error $error) {
				$refusals[$case] = array($error->status(), $error->error_code(), $error->getMessage());
			}
		}
		self::assertSame(
			array_fill_keys(array_keys($accounts), array(403, 'connect_administrator_forbidden', "Only the Coordinator can connect another administrator's app.")),
			$refusals
		);
		self::assertNull($this->protocolDb->grant);
		self::assertSame(array(), $this->auditRows('mobile.pairing.create'));
		$own = Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'wpUserId' => $ids['secretary']));
		self::assertSame(array('administrator', 'Secretary'), array($own['kind'], $own['roleLabel']));

		$this->signInAs($ids['coordinator']);
		$found = array();
		foreach (array_slice($accounts, 0, 4, true) as $case => $userId) {
			try {
				$found[$case] = Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'wpUserId' => $userId))['kind'];
			} catch (Domain_Error $error) {
				$found[$case] = $error->error_code();
			}
		}
		self::assertSame(
			array(
				'a missing account'       => 'not_found',
				'a Group Overseer'        => 'pairing_target_unavailable',
				'a broken administrator'  => 'participant_link_inactive',
				'a healthy administrator' => 'administrator',
			),
			$found
		);
	}

	/**
	 * A row names its account's role only while that is still an
	 * administrator's role: once the account is, say, a Group Overseer, the
	 * row keeps its kind (the grant's) but names no role.
	 */
	public function test_an_administrator_row_names_no_role_once_its_account_is_no_longer_an_administrator(): void {
		$ids = $this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-3', 'clientType' => 'android')));
		$row = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['links'][0];
		self::assertSame(array('administrator', 'Secretary'), array($row['kind'], $row['roleLabel']));

		$this->addAccount($ids['secretary'], Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults());
		$row = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['links'][0];
		self::assertSame(array('administrator', 'waiting'), array($row['kind'], $row['status']));
		self::assertArrayNotHasKey('roleLabel', $row);
		self::assertSame($row, Mobile::connect_links_overview()['links'][0]);
	}

	/**
	 * "Create one-time code" lists the publishers with their kinds and, for an
	 * available administrator, the plan's scopes; and the administrator
	 * accounts linked to no listed publisher, every one for the Coordinator and
	 * only the maker's own for anyone else.
	 */
	public function test_wordpress_lists_the_people_and_accounts_a_code_can_be_made_for(): void {
		$fixture = $this->pairingCodesFixture()['createSince0_1_230'];
		$ids = $this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$this->addAccount(21, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults());
		$this->addAccount(22, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults());
		$this->addAccount(23, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults());
		$GLOBALS['clm_test_users'][21]->display_name = 'Kim Overseer';
		$GLOBALS['clm_test_users'][22]->display_name = 'Pat Former';
		// Account 22's publisher is no longer active, so it is not listed and WordPress refuses its plan.
		$this->protocolDb->userLinks[22] = array_merge($this->activeUserLink(22, 'participant-gone', 1), array('participant_active' => 0));

		$list = Mobile::pairing_people();

		self::assertSame(array('people', 'accounts'), array_keys($list));
		self::assertSame($fixture['people']['people'], $list['people'], 'The publishers, each with its kind and an administrator\'s plan.');
		// Accounts other tests left behind are not this congregation's.
		$accounts = array_values(array_filter($list['accounts'], static fn (array $account): bool => in_array($account['userId'], array(17, 18, 21, 22, 23), true)));
		// Linked accounts are offered as their publishers, and a Group Overseer is not an administrator.
		self::assertSame($fixture['people']['accounts'], $accounts);
		$planOf = static fn (int $userId): array => (new ReflectionMethod(Mobile::class, 'admin_pairing_plan'))->invoke(null, $GLOBALS['clm_test_users'][$userId]);
		self::assertSame($planOf($ids['secretary'])['scopes'], $list['people'][2]['scopes'], 'The list and the code come from one plan.');
		self::assertSame(21, $this->wordpressCodeFor(array('wpUserId' => 21))['wp_user_id'], 'A listed account can be connected.');

		// The Secretary sees himself and the publishers, the Coordinator as
		// unavailable, and no other account: his list never scans unlinked accounts.
		$this->signInAs($ids['secretary']);
		$GLOBALS['clm_test_get_users_calls'] = array();
		$list = Mobile::pairing_people();
		self::assertCount(1, $GLOBALS['clm_test_get_users_calls'], 'The Secretary only batch-loads linked publisher accounts.');
		self::assertArrayNotHasKey('role__in', $GLOBALS['clm_test_get_users_calls'][0], 'Only the Coordinator\'s list scans administrator roles.');
		self::assertSame(array($ids['coordinator']), $GLOBALS['clm_test_get_users_calls'][0]['include']);
		self::assertSame(get_current_blog_id(), $GLOBALS['clm_test_get_users_calls'][0]['blog_id']);
		self::assertSame(array(true, true, true, false), array_column($list['people'], 'available'));
		self::assertSame("Only the Coordinator can connect another administrator's app.", $list['people'][3]['reason']);
		self::assertArrayNotHasKey('scopes', $list['people'][3]);
		self::assertSame(array(), $list['accounts']);
		// Unlinked, he is offered as his own account.
		unset($this->protocolDb->userLinks[$ids['secretary']]);
		$list = Mobile::pairing_people();
		self::assertSame('publisher', $list['people'][2]['kind'], 'His old publisher is an ordinary publisher now.');
		self::assertSame(array($ids['secretary']), array_column($list['accounts'], 'userId'));
		self::assertTrue($list['accounts'][0]['available']);
	}

	/** The create requests and answers match the codes fixture, and its refusals are the server's. */
	public function test_wordpress_code_requests_and_answers_match_the_shared_fixture(): void {
		$fixture = $this->pairingCodesFixture()['createSince0_1_230'];
		$this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$this->addAccount(21, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults());

		$publisher = Mobile::create_pairing($fixture['publisherRequest']);
		self::assertSame(array_keys($fixture['createdPublisher']), array_keys($publisher));
		self::assertSame(array('participant', 'android', 'publisher'), array($publisher['mode'], $publisher['clientType'], $publisher['kind']));
		self::assertSame($fixture['createdPublisher']['scopes'], $publisher['scopes']);
		$administrator = Mobile::create_pairing($fixture['administratorRequest']);
		self::assertSame(array_keys($fixture['createdAdministrator']), array_keys($administrator));
		self::assertSame($fixture['createdAdministrator']['scopes'], $administrator['scopes']);
		self::assertSame(array('admin', 'web', 'administrator', 'Secretary'), array($administrator['mode'], $administrator['clientType'], $administrator['kind'], $administrator['roleLabel']));
		self::assertNull($administrator['pairingQrSvgDataUri']);
		foreach (array('createdPublisher' => $publisher, 'createdAdministrator' => $administrator) as $name => $answer) {
			$payload = json_decode((string) $answer['pairingPayload'], true);
			$expected = json_decode((string) $fixture[$name]['pairingPayload'], true);
			self::assertSame(array_keys($expected), array_keys($payload), $name);
			self::assertSame(array($expected['server'], $expected['mode'], $expected['clientType']), array($payload['server'], $payload['mode'], $payload['clientType']), $name);
		}
		self::assertSame('administrator', Mobile::create_pairing($fixture['accountRequest'])['kind']);

		$this->addAccount(23, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults());
		foreach (
			array(
				'notAnAdministrator' => array('mode' => 'auto', 'clientType' => 'android', 'wpUserId' => 23),
				'notOnePerson'       => array('mode' => 'auto', 'clientType' => 'android', 'wpUserId' => 21, 'participantId' => 'participant-1'),
			) as $name => $body
		) {
			try {
				Mobile::create_pairing($body);
				self::fail('WordPress made a code for ' . $name . '.');
			} catch (Domain_Error $error) {
				self::assertSame($fixture['refusals'][$name]['status'], $error->status(), $name);
				self::assertSame($fixture['refusals'][$name]['code'], $error->error_code(), $name);
			}
		}
		$this->signInAs(18);
		try {
			Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'participantId' => 'participant-4'));
			self::fail('The Secretary made the Coordinator\'s code.');
		} catch (Domain_Error $error) {
			self::assertSame($fixture['refusals']['anotherAdministrator']['status'], $error->status());
			self::assertSame($fixture['refusals']['anotherAdministrator']['code'], $error->error_code());
		}
	}

	/** @return array<string,mixed> */
	private function pairingCodesFixture(): array {
		return json_decode(
			(string) file_get_contents(dirname(__DIR__, 3) . '/contracts/fixtures/mobile-pairing-codes-v1.json'),
			true,
			32,
			JSON_THROW_ON_ERROR
		);
	}

	/**
	 * A Group Overseer is a publisher (since plugin 0.1.230), and one without
	 * schedule authority makes no publisher's codes, so "Create one-time code"
	 * offers him nobody; an older page's explicit body still makes his
	 * territory connection. An account that may not make codes gets no list.
	 */
	public function test_a_territory_only_group_overseer_is_offered_nobody(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_GROUP_OVERSEER, array(1), array(1, 2));
		$this->protocolDb->userLinks[17] = $this->activeUserLink(17, 'participant-1', 1);

		self::assertSame(array('people' => array(), 'accounts' => array()), Mobile::pairing_people());
		try {
			Mobile::create_pairing(array('mode' => 'auto', 'clientType' => 'android', 'participantId' => 'participant-1'));
			self::fail('A Group Overseer without schedule authority made a publisher\'s code.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
		}
		self::assertNull($this->protocolDb->grant);
		$explicit = Mobile::create_pairing(array('mode' => 'admin'));
		self::assertSame('admin', $explicit['mode']);
		self::assertArrayNotHasKey('kind', $explicit);

		$GLOBALS['clm_test_users'][17] = new WP_User(17);
		try {
			Mobile::pairing_people();
			self::fail('An account that may not make codes was given the list of people.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
		}
	}

	/**
	 * One account of every kind the lists decide, in groups 1 and 2 with the
	 * Coordinator (account 17) signed in: another Coordinator (101), a
	 * Secretary (102), a Service Overseer (103), a Group Overseer who
	 * coordinates public talks (104), one who is territory servant (105), a
	 * plain Group Overseer with group 1 only (106), a Secretary whose publisher
	 * left (107), one whose publisher is in a group he does not hold (108), and
	 * a Secretary with no capability or group (109).
	 *
	 * @return array<string,int> The linked account of each active publisher.
	 */
	private function seedEveryKindOfAccount(): array {
		// Accounts other tests left behind are not this congregation's.
		$GLOBALS['clm_test_users'] = array();
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1, 2), array(1, 2));
		$GLOBALS['clm_test_users'][17]->display_name = 'Maker Coordinator';
		$this->protocolDb->userGroupIds = array(17 => array(1, 2));
		$this->protocolDb->userLinks = array();
		$this->protocolDb->participants = array();

		$accounts = array(
			101 => array(Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults(), 'Another Coordinator', array(1, 2), 'p-coord', 1),
			102 => array(Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults(), 'Sam Secretary', array(1, 2), 'p-sec', 1),
			103 => array(Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults(), 'Syd Service', array(1, 2), 'p-svc', 2),
			104 => array(Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults(), 'Tom Talk', array(1, 2), 'p-talk', 1),
			105 => array(Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults(), 'Terry Territory', array(1, 2), 'p-terr', 2),
			106 => array(Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults(), 'Greg Group', array(1), 'p-grp', 1),
			107 => array(Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults(), 'Ina Inactive', array(1, 2), 'p-inactive', 1),
			108 => array(Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults(), 'Otis OutOfScope', array(1, 2), 'p-oos', 99),
		);
		$linked = array();
		foreach ($accounts as $userId => [$role, $defaults, $name, $groups, $participantId, $groupId]) {
			$this->addAccount($userId, $role, $defaults);
			$GLOBALS['clm_test_users'][$userId]->display_name = $name;
			$this->protocolDb->userGroupIds[$userId] = $groups;
			$this->protocolDb->userLinks[$userId] = $this->activeUserLink($userId, $participantId, $groupId);
			if (! in_array($userId, array(107, 108), true)) {
				$linked[$participantId] = $userId;
				[$first, $last] = explode(' ', $name);
				$this->protocolDb->participants[$participantId] = array('id' => $participantId, 'group_id' => $groupId, 'first_name' => $first, 'last_name' => $last);
			}
		}
		$this->protocolDb->userLinks[107]['participant_active'] = 0;
		$this->protocolDb->specialAssignmentRows[104] = array(array('user_id' => 104, 'assignment' => Special_Assignments::TALK_COORDINATOR));
		$this->protocolDb->elders[] = 'p-talk';
		$this->protocolDb->territoryServants[] = 'p-terr';
		$GLOBALS['clm_test_users'][109] = new WP_User(109, array(Capabilities::ROLE_SECRETARY), array());
		$GLOBALS['clm_test_users'][109]->display_name = 'Nora NoAccess';
		$this->protocolDb->userGroupIds[109] = array();
		$this->listPublishers(array_keys($linked));
		return $linked;
	}

	/**
	 * Show these seeded publishers, in this order, to whoever may see them.
	 *
	 * @param list<string> $participantIds
	 */
	private function listPublishers(array $participantIds): void {
		$this->protocolDb->directoryRows = array();
		foreach ($participantIds as $participantId) {
			$row = $this->protocolDb->participants[$participantId];
			$this->protocolDb->directoryRows[] = array(
				'id'          => $participantId,
				'first_name'  => $row['first_name'],
				'last_name'   => $row['last_name'],
				'group_label' => 'Group ' . $row['group_id'],
			);
		}
	}

	/**
	 * Read something as another account would when signed in itself, the way a
	 * code or link is checked when it is used, then sign the maker back in.
	 *
	 * @template T
	 * @param callable(): T $read
	 * @return T
	 */
	private function signedInAs(int $userId, callable $read): mixed {
		$maker = get_current_user_id();
		wp_set_current_user($userId);
		Special_Assignments::clear_cache();
		Access::refresh_user_groups($userId);
		try {
			return $read();
		} finally {
			wp_set_current_user($maker);
			Special_Assignments::clear_cache();
			Access::refresh_user_groups($maker);
		}
	}

	/**
	 * The Coordinator's list of accounts, the code WordPress then makes, and
	 * the check made as the account itself when the code is used must agree
	 * for every kind of account. A list and a code come from one evaluator;
	 * the check when a code is used (admin_permission() and admin_scopes()) is
	 * a second one, and it refuses a code that carries more than it allows.
	 */
	public function test_the_account_list_the_code_and_the_check_when_it_is_used_agree_for_every_kind_of_account(): void {
		$this->seedEveryKindOfAccount();
		$refused = array(
			107 => 'Unlink or repair the unavailable participant before pairing this administrator phone.',
			108 => 'The linked participant is outside this account’s authorized groups.',
			109 => 'This person has no responsibility that can use the administrator app.',
		);

		$targets = array_column(Mobile::pairing_targets(), null, 'userId');

		self::assertSame(array(101, 102, 103, 104, 105, 106, 107, 108, 109), array_keys($targets));
		$adminScopes = new ReflectionMethod(Mobile::class, 'admin_scopes');
		foreach ($targets as $userId => $entry) {
			$signedIn = $this->signedInAs(
				$userId,
				static fn (): array => array(
					'allowed' => true === Mobile::admin_permission(),
					'scopes'  => $adminScopes->invoke(null, $entry['linked']),
				)
			);
			if (isset($refused[$userId])) {
				self::assertFalse($entry['available'], 'Account ' . $userId . ' is refused.');
				self::assertSame($refused[$userId], $entry['reason']);
				self::assertSame(array(false, array()), array($entry['linked'], $entry['scopes']));
				try {
					Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => $userId));
					self::fail('A code was made for account ' . $userId . ' although the list refuses it.');
				} catch (Domain_Error $error) {
					self::assertSame($entry['reason'], $error->getMessage());
				}
				self::assertSame(109 !== $userId, $signedIn['allowed'], 'Only the account with no capability fails the signed-in check itself.');
				continue;
			}
			self::assertTrue($entry['available'], 'Account ' . $userId . ' is offered.');
			self::assertNull($entry['reason']);
			self::assertSame(106 !== $userId, $entry['linked'], 'Only the plain Group Overseer\'s phone carries no publisher.');
			self::assertTrue($signedIn['allowed'], 'Account ' . $userId . ' passes the check when its code is used.');
			self::assertSame($signedIn['scopes'], $entry['scopes'], 'The list shows what the check allows account ' . $userId . ', in the same order.');
			self::assertSame(
				$entry['scopes'],
				Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => $userId))['scopes'],
				'The code for account ' . $userId . ' carries what the list showed.'
			);
			self::assertSame($userId, $this->protocolDb->grant['wp_user_id']);
		}
		self::assertSame(17, get_current_user_id(), 'Listing and making codes changes nobody\'s session.');
	}

	/**
	 * The explicit-account capability rule the lists and codes use must give
	 * the same answer as Access::permission() gives the account when it is
	 * signed in, for every capability and every kind of account, both
	 * supplementary duties included.
	 */
	public function test_the_explicit_account_capability_rule_matches_access_permission_for_every_capability(): void {
		$this->seedEveryKindOfAccount();
		$userIds = array(17, 101, 102, 103, 104, 105, 106, 107, 108, 109);
		$batch = (new ReflectionMethod(Mobile::class, 'build_pairing_batch_context'))->invoke(null, $userIds, null);
		$rule = new ReflectionMethod(Mobile::class, 'user_has_permission_from_batch');

		$granted = 0;
		foreach ($userIds as $userId) {
			self::assertArrayHasKey($userId, $batch['users']);
			foreach (Capabilities::all() as $capability) {
				$expected = $this->signedInAs($userId, static fn (): bool => true === Access::permission($capability));
				self::assertSame(
					$expected,
					$rule->invoke(null, $batch['users'][$userId], $capability, $batch['user_groups'][$userId], $batch['active_groups'], $batch['valid_assignments'][$userId]),
					'Account ' . $userId . ', ' . $capability
				);
				$granted += $expected ? 1 : 0;
			}
		}
		self::assertGreaterThan(20, $granted, 'The comparison covered granted capabilities too.');
		// The two duties are granted by the rule, not by a stored capability.
		self::assertFalse(user_can($GLOBALS['clm_test_users'][104], Capabilities::MANAGE_PUBLIC_TALKS));
		self::assertTrue($rule->invoke(null, $batch['users'][104], Capabilities::MANAGE_PUBLIC_TALKS, $batch['user_groups'][104], $batch['active_groups'], $batch['valid_assignments'][104]));
		self::assertFalse(user_can($GLOBALS['clm_test_users'][105], Capabilities::MANAGE_TERRITORIES));
		self::assertTrue($rule->invoke(null, $batch['users'][105], Capabilities::MANAGE_TERRITORIES, $batch['user_groups'][105], $batch['active_groups'], $batch['valid_assignments'][105]));
	}

	/**
	 * "Create one-time code" and the connect links lists, in WordPress and on
	 * a phone, say for each person and account exactly what making the code or
	 * link then does: for the Coordinator, who may connect everyone, for the
	 * Secretary, who may connect only himself, and for the iPhone/iPad
	 * administrator web app, which may connect no administrator.
	 */
	public function test_every_people_list_says_what_creation_then_does_for_each_maker_and_device(): void {
		$linked = $this->seedEveryKindOfAccount();
		$another = (new ReflectionClassConstant(Mobile::class, 'ANOTHER_ADMINISTRATOR_REASON'))->getValue();
		$fromAndroid = (new ReflectionClassConstant(Mobile::class, 'ADMINISTRATOR_FROM_ANDROID_REASON'))->getValue();
		// The Secretary's publisher is not listed, so his account is offered as an account.
		$this->listPublishers(array('p-coord', 'p-svc', 'p-talk', 'p-terr', 'p-grp'));

		$list = Mobile::pairing_people();

		self::assertSame(
			array('p-coord' => 'administrator', 'p-svc' => 'administrator', 'p-talk' => 'administrator', 'p-terr' => 'publisher', 'p-grp' => 'publisher'),
			array_column($list['people'], 'kind', 'id'),
			'A Group Overseer is an administrator only when he coordinates public talks.'
		);
		foreach ($list['people'] as $person) {
			self::assertTrue($person['available'], $person['id']);
			$grant = $this->wordpressCodeFor(array('participantId' => $person['id']));
			if ('publisher' === $person['kind']) {
				self::assertArrayNotHasKey('scopes', $person);
				self::assertSame(array('participant', null), array($grant['mode'], $grant['wp_user_id']));
				continue;
			}
			self::assertSame(array('admin', $linked[$person['id']]), array($grant['mode'], $grant['wp_user_id']));
			self::assertSame(implode(' ', $person['scopes']), $grant['scopes'], 'The code for ' . $person['id'] . ' carries what the list showed.');
		}
		$accounts = array_column($list['accounts'], null, 'userId');
		ksort($accounts);
		self::assertSame(
			array(17 => true, 102 => true, 107 => false, 108 => false, 109 => false),
			array_column($accounts, 'available', 'userId'),
			'Accounts linked to a listed publisher (101, 103) are not offered twice, and a Group Overseer is no administrator account.'
		);
		foreach ($accounts as $userId => $account) {
			if ($account['available']) {
				self::assertSame(implode(' ', $account['scopes']), $this->wordpressCodeFor(array('wpUserId' => $userId))['scopes']);
				continue;
			}
			try {
				$this->wordpressCodeFor(array('wpUserId' => $userId));
				self::fail('A code was made for account ' . $userId . ' although the list refuses it.');
			} catch (Domain_Error $error) {
				self::assertSame($account['reason'], $error->getMessage());
			}
		}

		// The connect links lists decide the same kinds, without scopes, in WordPress and on the Coordinator's Android phone.
		$withoutScopes = array_map(
			static function (array $person): array {
				unset($person['scopes']);
				return $person;
			},
			$list['people']
		);
		self::assertSame($withoutScopes, Mobile::connect_links_overview()['people']);
		self::assertSame($withoutScopes, $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people']);
		$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'p-svc', 'clientType' => 'android')));
		self::assertSame(array('admin', 103, implode(' ', $list['people'][1]['scopes'])), array($this->protocolDb->grant['mode'], $this->protocolDb->grant['wp_user_id'], $this->protocolDb->grant['scopes']));

		// His iPhone/iPad administrator web app lists every administrator as unavailable, and makes none.
		$onWeb = $this->onAdminWebApp(static fn (): array => Mobile::device_connect_links())['people'];
		self::assertSame(array_column($withoutScopes, 'kind', 'id'), array_column($onWeb, 'kind', 'id'));
		foreach ($onWeb as $person) {
			self::assertSame('publisher' === $person['kind'], $person['available'], $person['id']);
			if ('administrator' === $person['kind']) {
				self::assertSame($fromAndroid, $person['reason']);
				try {
					$this->onAdminWebApp(static fn (): array => Mobile::device_create_connect_link(array('participantId' => $person['id'], 'clientType' => 'web')));
					self::fail('The web app made an administrator\'s code.');
				} catch (Domain_Error $error) {
					self::assertSame(array(403, 'forbidden', $fromAndroid), array($error->status(), $error->error_code(), $error->getMessage()));
				}
			}
		}

		// The Secretary may connect the publishers and himself; every other administrator is refused, with the reason.
		$this->listPublishers(array('p-coord', 'p-sec', 'p-svc', 'p-talk', 'p-terr', 'p-grp'));
		$this->signInAs(102);
		$list = Mobile::pairing_people();
		self::assertSame(array(), $list['accounts'], 'He is offered as his publisher, and no other account is shown to him.');
		self::assertSame(
			array('p-coord' => false, 'p-sec' => true, 'p-svc' => false, 'p-talk' => false, 'p-terr' => true, 'p-grp' => true),
			array_column($list['people'], 'available', 'id')
		);
		$withoutScopes = array();
		foreach ($list['people'] as $person) {
			if ($person['available']) {
				$grant = $this->wordpressCodeFor(array('participantId' => $person['id']));
				self::assertSame('administrator' === $person['kind'] ? implode(' ', $person['scopes']) : $grant['scopes'], $grant['scopes']);
				self::assertSame('administrator' === $person['kind'] ? 102 : null, $grant['wp_user_id']);
			} else {
				self::assertSame(array('administrator', $another), array($person['kind'], $person['reason']));
				self::assertArrayNotHasKey('scopes', $person);
				try {
					$this->wordpressCodeFor(array('participantId' => $person['id']));
					self::fail('The Secretary made another administrator\'s code.');
				} catch (Domain_Error $error) {
					self::assertSame(array(403, 'connect_administrator_forbidden', $another), array($error->status(), $error->error_code(), $error->getMessage()));
				}
			}
			unset($person['scopes']);
			$withoutScopes[] = $person;
		}
		self::assertSame($withoutScopes, Mobile::connect_links_overview()['people']);
		self::assertSame($withoutScopes, $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people']);
		try {
			$this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'p-coord', 'clientType' => 'android')));
			self::fail('The Secretary\'s phone made the Coordinator\'s link.');
		} catch (Domain_Error $error) {
			self::assertSame('connect_administrator_forbidden', $error->error_code());
		}
		self::assertSame(102, get_current_user_id());
	}

	/**
	 * A list reads each listed account again, as making a code does: a role
	 * that changed while WordPress's object cache still holds the old account
	 * is shown as it is now, and the code then made carries the same scopes.
	 */
	public function test_a_list_reads_each_listed_account_again_instead_of_trusting_the_object_cache(): void {
		$this->seedEveryKindOfAccount();
		$stale = $GLOBALS['clm_test_users'][103];
		$fresh = new WP_User(103, array(Capabilities::ROLE_SECRETARY), $this->exactRoleCaps(Capabilities::secretary_defaults()));
		$fresh->display_name = 'Syd Service';
		// Until the account's cache entry is dropped, WordPress hands out the old Service Overseer.
		$GLOBALS['clm_test_clean_user_cache_hook'] = static function (int $userId) use ($fresh): void {
			if (103 === $userId) {
				$GLOBALS['clm_test_users'][103] = $fresh;
			}
		};
		try {
			$GLOBALS['clm_test_clean_user_cache_calls'] = array();
			$target = array_column(Mobile::pairing_targets(), null, 'userId')[103];
			self::assertSame('Secretary', $target['roleLabel']);
			self::assertContains(103, $GLOBALS['clm_test_clean_user_cache_calls']);

			foreach (array('pairing_people', 'connect_links_overview') as $list) {
				$GLOBALS['clm_test_users'][103] = $stale;
				$person = array_column(Mobile::$list()['people'], null, 'id')['p-svc'];
				self::assertSame('Secretary', $person['roleLabel'], $list);
			}
			$GLOBALS['clm_test_users'][103] = $stale;
			$person = array_column($this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people'], null, 'id')['p-svc'];
			self::assertSame('Secretary', $person['roleLabel']);

			$GLOBALS['clm_test_users'][103] = $stale;
			self::assertSame($target['scopes'], Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => 103))['scopes']);
			self::assertNotContains('territories:manage', $target['scopes'], 'A Secretary manages no territories.');
		} finally {
			unset($GLOBALS['clm_test_clean_user_cache_hook']);
		}
	}

	/**
	 * Query-count regression test: pairing_targets(), connect_links_overview(),
	 * device_connect_links() and pairing_people() must run the same number of
	 * plugin SQL queries (at most 10) for 10, 50 and 150 accounts. Each listed
	 * account is dropped from WordPress's object cache once, so that it is read
	 * again, and never twice; nobody else's session is used.
	 */
	public function test_pairing_and_connect_list_endpoints_stay_within_a_constant_query_budget(): void {
		$countsByScale = array();
		foreach (array(10, 50, 150) as $accountCount) {
			$GLOBALS['clm_test_users'] = array();
			$this->protocolDb->userLinks = array();
			$this->protocolDb->directoryRows = array();
			$this->protocolDb->specialAssignmentRows = array();
			$this->protocolDb->elders = array();
			$this->protocolDb->territoryServants = array();
			$this->protocolDb->userGroupIds = array();
			$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(1, 2), array(1, 2));
			$GLOBALS['clm_test_users'][17]->display_name = 'Maker Coordinator';
			$this->protocolDb->userGroupIds[17] = array(1, 2);

			$roles = array(
				Capabilities::ROLE_SECRETARY,
				Capabilities::ROLE_SERVICE_OVERSEER,
				Capabilities::ROLE_GROUP_OVERSEER,
				Capabilities::ROLE_GROUP_OVERSEER,
				Capabilities::ROLE_GROUP_OVERSEER,
			);
			for ($i = 1; $i <= $accountCount; ++$i) {
				$uid = 1000 + $i;
				$role = $roles[$i % count($roles)];
				$defaults = match ($role) {
					Capabilities::ROLE_SECRETARY => Capabilities::secretary_defaults(),
					Capabilities::ROLE_SERVICE_OVERSEER => Capabilities::service_overseer_defaults(),
					default => Capabilities::overseer_defaults(),
				};
				$this->addAccount($uid, $role, $defaults);
				$GLOBALS['clm_test_users'][$uid]->display_name = 'Member ' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
				$pid = 'p-scale-' . $i;
				$this->protocolDb->directoryRows[] = array(
					'id'          => $pid,
					'first_name'  => 'Member',
					'last_name'   => (string) $i,
					'group_label' => 'Group 1',
				);
				$this->protocolDb->userLinks[$uid] = $this->activeUserLink($uid, $pid, 1);
				$this->protocolDb->userGroupIds[$uid] = array(1, 2);
				if (Capabilities::ROLE_GROUP_OVERSEER === $role && 2 === $i % 5) {
					$this->protocolDb->specialAssignmentRows[$uid] = array(
						array('user_id' => $uid, 'assignment' => Special_Assignments::TALK_COORDINATOR),
					);
					$this->protocolDb->elders[] = $pid;
				} elseif (Capabilities::ROLE_GROUP_OVERSEER === $role && 3 === $i % 5) {
					$this->protocolDb->territoryServants[] = $pid;
				}
			}

			$endpoints = array(
				'pairing_targets'        => static fn (): array => Mobile::pairing_targets(),
				'connect_links_overview' => static fn (): array => Mobile::connect_links_overview(),
				'device_connect_links'   => fn (): array => $this->onAdminPhone(static fn (): array => Mobile::device_connect_links()),
				'pairing_people'         => static fn (): array => Mobile::pairing_people(),
			);

			foreach ($endpoints as $name => $invoke) {
				Special_Assignments::clear_cache();
				$this->protocolDb->queries = array();
				$GLOBALS['clm_test_clean_user_cache_calls'] = array();
				$GLOBALS['clm_test_get_users_calls'] = array();
				$GLOBALS['clm_test_current_user_id'] = 17;

				$result = $invoke();
				self::assertNotEmpty($result, $name . ' returned empty at ' . $accountCount);

				$queryCount = count($this->protocolDb->queries);
				$countsByScale[$name][$accountCount] = $queryCount;

				self::assertLessThanOrEqual(
					10,
					$queryCount,
					sprintf('%s executed %d plugin SQL queries at %d accounts (budget <= 10).', $name, $queryCount, $accountCount)
				);
				$purged = $GLOBALS['clm_test_clean_user_cache_calls'];
				self::assertSame(array_values(array_unique($purged)), $purged, $name . ' dropped an account from the cache more than once.');
				self::assertLessThanOrEqual($accountCount + 1, count($purged), $name . ' dropped more accounts than it lists.');
				self::assertLessThanOrEqual(
					2,
					count($GLOBALS['clm_test_get_users_calls']),
					sprintf('%s read accounts %d times at %d accounts.', $name, count($GLOBALS['clm_test_get_users_calls']), $accountCount)
				);
				self::assertSame(17, get_current_user_id(), $name . ' must preserve current user ID.');
			}
		}

		// Confirm query counts stay constant from 10 -> 50 -> 150 accounts.
		foreach ($countsByScale as $name => $byScale) {
			self::assertSame($byScale[10], $byScale[50], $name . ' query count grew between 10 and 50 accounts.');
			self::assertSame($byScale[50], $byScale[150], $name . ' query count grew between 50 and 150 accounts.');
		}
	}

	/** Sign in account 17 with one role that makes codes, beside participant-1 and participant-2, who are linked to no account. */
	private function seedCodeMaker(string $role): void {
		if (in_array($role, array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY), true)) {
			$this->seedConnectPeople($role);
			return;
		}
		$this->seedConnectPeople(Capabilities::ROLE_COORDINATOR);
		$this->authorizeExactTerritoryRole($role, array(1, 2), array(1, 2));
		$this->protocolDb->userLinks[17] = $this->activeUserLink(17, 'participant-4', 2);
		if (Capabilities::ROLE_GROUP_OVERSEER === $role) {
			// He plans public talks (the duty needs his publisher to be an elder or ministerial servant).
			$this->protocolDb->elders = array('participant-4');
			$this->protocolDb->specialAssignmentRows[17] = array(
				array('user_id' => 17, 'assignment' => Special_Assignments::TALK_COORDINATOR, 'assigned_by' => 18, 'created_at' => '2030-01-01 00:00:00'),
			);
		}
		Special_Assignments::clear_cache();
	}

	/**
	 * Whom each role may make a publisher's code for (since plugin 0.1.333). A
	 * code can be used by its maker, and the app then opens what that publisher
	 * may see: nobody gets one that opens more than his own role does, but the
	 * Secretary connects elders too, as the congregation decided.
	 *
	 * @return array<string,array{string,array<string,mixed>,?string}>
	 */
	public static function publisherCodeProvider(): array {
		$ordinary  = array();
		$elder     = array('is_elder' => '1', 'led_group_id' => '1', 'household_id' => 'family-1', 'household_group_id' => '1');
		$household = array('household_id' => 'family-1', 'household_group_id' => '1');
		$leader       = array('led_group_id' => '1');
		$other_leader = array('led_group_id' => '3');
		$no_elder     = "Only the Coordinator or the Secretary can connect an elder's app, because it opens shepherding notes.";
		$no_family    = "Only the Coordinator or the Secretary can connect the app of a family's contact, because it opens the family's emergency details.";
		$no_leader    = "Only the Coordinator, the Secretary, the Service Overseer, or the group's overseer can connect this app, because it opens the group's field service reports.";
		return array(
			'Coordinator, ordinary publisher'               => array(Capabilities::ROLE_COORDINATOR, $ordinary, null),
			'Coordinator, elder'                            => array(Capabilities::ROLE_COORDINATOR, $elder, null),
			'Coordinator, household contact'                => array(Capabilities::ROLE_COORDINATOR, $household, null),
			'Secretary, ordinary publisher'                 => array(Capabilities::ROLE_SECRETARY, $ordinary, null),
			'Secretary, elder'                              => array(Capabilities::ROLE_SECRETARY, $elder, null),
			'Secretary, household contact'                  => array(Capabilities::ROLE_SECRETARY, $household, null),
			'Secretary, ministerial servant who assists'    => array(Capabilities::ROLE_SECRETARY, $leader, null),
			'Service Overseer, ordinary publisher'          => array(Capabilities::ROLE_SERVICE_OVERSEER, $ordinary, null),
			'Service Overseer, elder'                       => array(Capabilities::ROLE_SERVICE_OVERSEER, $elder, $no_elder),
			'Service Overseer, household contact'           => array(Capabilities::ROLE_SERVICE_OVERSEER, $household, $no_family),
			'Service Overseer, servant who assists'         => array(Capabilities::ROLE_SERVICE_OVERSEER, $leader, null),
			'Talk coordinator, ordinary publisher'          => array(Capabilities::ROLE_GROUP_OVERSEER, $ordinary, null),
			'Talk coordinator, elder'                       => array(Capabilities::ROLE_GROUP_OVERSEER, $elder, $no_elder),
			'Talk coordinator, household contact'           => array(Capabilities::ROLE_GROUP_OVERSEER, $household, $no_family),
			'Talk coordinator, servant who assists'         => array(Capabilities::ROLE_GROUP_OVERSEER, $leader, null),
			'Talk coordinator, leader of another group'     => array(Capabilities::ROLE_GROUP_OVERSEER, $other_leader, $no_leader),
		);
	}

	/** @param array<string,mixed> $power */
	#[\PHPUnit\Framework\Attributes\DataProvider('publisherCodeProvider')]
	public function test_nobody_makes_a_code_that_opens_more_than_his_own_role(string $role, array $power, ?string $refused): void {
		try {
			$this->seedCodeMaker($role);
			$this->protocolDb->publisherPowers = array() === $power ? array() : array('participant-1' => $power);
			$calls = array();
			foreach (array('auto', 'participant') as $mode) {
				foreach (array('android', 'web') as $client) {
					$calls["$mode, $client"] = static fn (): array => Mobile::create_pairing(array('mode' => $mode, 'participantId' => 'participant-1', 'clientType' => $client));
				}
			}
			if (in_array($role, array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY), true)) {
				// Only these two make connect links, in WordPress and on their devices.
				$calls['WordPress link']       = static fn (): array => Mobile::create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android'));
				$calls['WordPress, older page'] = static fn (): array => Mobile::create_connect_link(array('participantId' => 'participant-1'));
				$calls['phone, link']          = fn (): array => $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android')));
				$calls['phone, iPhone code']   = fn (): array => $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));
				$calls['phone, older app']     = fn (): array => $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1')));
				$calls['web app']              = fn (): array => $this->onAdminWebApp(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'web')));
			}
			foreach ($calls as $case => $call) {
				$this->protocolDb->grant = null;
				try {
					$call();
					self::assertNull($refused, $case . ': a code was made.');
					self::assertSame(array('participant', 'participant-1'), array($this->protocolDb->grant['mode'], $this->protocolDb->grant['participant_id']), $case);
				} catch (Domain_Error $error) {
					self::assertSame(array(403, 'forbidden', $refused), array($error->status(), $error->error_code(), $error->getMessage()), $case);
					self::assertNull($this->protocolDb->grant, $case . ': nothing is stored for a refusal.');
				}
			}
			// The list says the same, with the reason, before anyone tries.
			$listed = Mobile::pairing_people()['people'];
			self::assertSame(array('publisher', null === $refused, $refused), array($listed[0]['kind'], $listed[0]['available'], $listed[0]['reason'] ?? null));
			self::assertTrue($listed[1]['available'], 'Another publisher can still be connected.');
		} finally {
			Special_Assignments::clear_cache();
		}
	}

	/** The older {mode: "participant"} body follows the rules of "auto": it once made the Secretary a code for the Coordinator's publisher. */
	public function test_the_older_participant_request_cannot_name_another_administrator(): void {
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		try {
			Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-4', 'clientType' => 'web'));
			self::fail('The Secretary made a publisher code for the Coordinator.');
		} catch (Domain_Error $error) {
			self::assertSame(array(403, 'connect_administrator_forbidden'), array($error->status(), $error->error_code()));
		}
		self::assertNull($this->protocolDb->grant);
		// For himself it still makes the publisher code it names.
		self::assertSame('participant', Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-3', 'clientType' => 'web'))['mode']);
	}

	/** An elder who is the Service Overseer still connects his own devices, and no other elder's. */
	public function test_a_maker_who_is_an_elder_connects_himself_but_no_other_elder(): void {
		$this->seedCodeMaker(Capabilities::ROLE_SERVICE_OVERSEER);
		$this->protocolDb->publisherPowers = array(
			'participant-1' => array('is_elder' => '1'),
			'participant-4' => array('is_elder' => '1'),
		);

		$people = Mobile::pairing_people()['people'];

		self::assertSame(array(false, true, false, true), array_column($people, 'available'));
		self::assertSame('admin', Mobile::create_pairing(array('mode' => 'auto', 'participantId' => 'participant-4', 'clientType' => 'android'))['mode']);
		self::assertSame('participant', Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-4', 'clientType' => 'android'))['mode']);
	}

	/** The Secretary connects every elder but the Coordinator, whose app is an administrator's. */
	public function test_the_secretary_connects_elders_from_his_phone(): void {
		$this->seedConnectPeople(Capabilities::ROLE_SECRETARY);
		$this->protocolDb->publisherPowers = array(
			'participant-1' => array('is_elder' => '1', 'led_group_id' => '1', 'household_id' => 'family-1', 'household_group_id' => '1'),
			'participant-4' => array('is_elder' => '1'),
		);

		$people = $this->onAdminPhone(static fn (): array => Mobile::device_connect_links())['people'];

		self::assertSame(array(true, true, true, false), array_column($people, 'available'));
		$link = $this->onAdminPhone(static fn (): array => Mobile::device_create_connect_link(array('participantId' => 'participant-1', 'clientType' => 'android')));
		self::assertSame('publisher', $link['kind']);
		self::assertSame('participant', Mobile::pair($this->pairingInput($this->connectLinkCode($link['url']), 'android'))['mode']);
	}

	/**
	 * A code or link that already waits is checked again when it is used: one
	 * made before the update, or before the publisher became an elder,
	 * connects nobody, and it is not used up.
	 */
	public function test_a_waiting_code_stops_once_its_maker_may_no_longer_connect_that_publisher(): void {
		$this->seedCodeMaker(Capabilities::ROLE_SERVICE_OVERSEER);
		$code = (string) Mobile::create_pairing(array('mode' => 'auto', 'participantId' => 'participant-1', 'clientType' => 'web'))['pairingCode'];
		$this->protocolDb->publisherPowers = array('participant-1' => array('is_elder' => '1'));
		$this->assertCodeRefused($code, 'web');
		self::assertNull($this->protocolDb->grant['consumed_at']);
		$this->protocolDb->publisherPowers = array();
		self::assertSame('participant', Mobile::pair($this->pairingInput($code, 'web'), $this->webPairRequest('https://example.test', 'same-origin'))['mode']);

		// The Coordinator's and the Secretary's codes for an elder connect him.
		foreach (array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY) as $role) {
			$this->seedConnectPeople($role);
			$this->protocolDb->publisherPowers = array('participant-1' => array('is_elder' => '1'));
			$code = (string) Mobile::create_pairing(array('mode' => 'auto', 'participantId' => 'participant-1', 'clientType' => 'android'))['pairingCode'];
			self::assertSame('participant', Mobile::pair($this->pairingInput($code, 'android'))['mode'], $role);
		}
	}

	/** The reasons, the status and the code are the fixtures', which the apps and pages are tested with. */
	public function test_a_publisher_refusal_matches_the_shared_fixtures(): void {
		$fixture = $this->connectLinksFixture()['combined'];
		$this->seedCodeMaker(Capabilities::ROLE_SERVICE_OVERSEER);
		$this->protocolDb->publisherPowers = array('participant-1' => array('is_elder' => '1'));

		self::assertSame($fixture['elderAsServiceOverseer'], Mobile::pairing_people()['people'][0]);
		foreach (array($fixture['refusals']['publisherOpensMore'], $this->pairingCodesFixture()['createSince0_1_230']['refusals']['publisherOpensMore']) as $refusal) {
			try {
				Mobile::create_pairing(array('mode' => 'auto', 'participantId' => 'participant-1', 'clientType' => 'android'));
				self::fail('The Service Overseer connected an elder.');
			} catch (Domain_Error $error) {
				self::assertSame(array($refusal['status'], $refusal['code'], $refusal['reasons']['elder']), array($error->status(), $error->error_code(), $error->getMessage()));
			}
		}
	}

	/**
	 * Make a WordPress one-time code with {mode: "auto"} for one person and
	 * return the stored grant.
	 *
	 * @param array<string,mixed> $person participantId or wpUserId.
	 * @return array<string,mixed>
	 */
	private function wordpressCodeFor(array $person, string $clientType = 'android'): array {
		Mobile::create_pairing(array('mode' => 'auto', 'clientType' => $clientType) + $person);
		self::assertIsArray($this->protocolDb->grant);
		return $this->protocolDb->grant;
	}

	/** @return array<string,mixed> */
	private function connectLinksFixture(): array {
		return json_decode(
			(string) file_get_contents(dirname(__DIR__, 3) . '/contracts/fixtures/mobile-connect-links-v1.json'),
			true,
			32,
			JSON_THROW_ON_ERROR
		);
	}

	/**
	 * A one-time code made in WordPress works once for 24 hours, is bound to its
	 * maker's account rather than the browser session, and stores only its hash.
	 */
	public function test_one_time_code_lasts_24_hours_and_outlives_the_makers_browser_session(): void {
		$this->authorizePairingAdministrator();
		$sessionFingerprint = $this->establishPairingIssuerSession();

		$pairing = Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1'));

		$constants = (new ReflectionClass(Mobile::class))->getConstants();
		self::assertSame(86400, $constants['PAIRING_TTL']);
		self::assertSame(50, $constants['PAIRING_WAITING_LIMIT']);
		self::assertEqualsWithDelta(time() + DAY_IN_SECONDS, strtotime($pairing['expiresAt'] . ' UTC'), 5);
		$grant = $this->protocolDb->grant;
		self::assertIsArray($grant);
		self::assertSame('account_code', $grant['source']);
		self::assertNotSame('link', $grant['source'], 'A code is never a connect link, so a phone never lists it.');
		self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $grant['issuer_session_hash']);
		self::assertNotSame($sessionFingerprint, $grant['issuer_session_hash'], 'The code is not bound to the browser session.');
		self::assertSame(Crypto::token_hash((string) $pairing['pairingCode'], 'mobile.pairing'), $grant['token_hash']);
		self::assertStringNotContainsString((string) $pairing['pairingCode'], (string) json_encode($grant));
		self::assertStringNotContainsString((string) $pairing['pairingCode'], (string) json_encode($this->protocolDb->auditInserts));

		// Signing out of WordPress ends the session, but not the waiting code.
		WP_Session_Tokens::get_instance(17)->destroy_all();
		// Made 23 hours ago: a code made before plugin 0.1.220 would have expired
		// after ten minutes, but this one still has an hour left.
		$this->protocolDb->grant['created_at'] = gmdate('Y-m-d H:i:s', time() - 23 * HOUR_IN_SECONDS);
		$this->protocolDb->grant['expires_at'] = gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS);
		$credentials = Mobile::pair($this->pairingInput((string) $pairing['pairingCode'], 'android'));

		self::assertSame('participant', $credentials['mode']);
		self::assertSame($grant['issuer_session_hash'], $this->protocolDb->lastDeviceInsert['issuer_session_hash']);
		self::assertNotEmpty($this->protocolDb->grant['consumed_at']);

		// Used once, it never connects a second phone.
		try {
			Mobile::pair($this->pairingInput((string) $pairing['pairingCode'], 'android'));
			self::fail('A used one-time code connected a second phone.');
		} catch (Domain_Error $error) {
			self::assertContains($error->error_code(), array('invalid_pairing', 'rate_limited'));
		}
		self::assertSame(1, $this->protocolDb->deviceInsertCount);

		// Making a code still needs a live, bound browser session.
		try {
			Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1'));
			self::fail('A code was made without a live WordPress browser session.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
		}
	}

	/** A code expires 24 hours after it is made. */
	public function test_one_time_code_expires_after_24_hours(): void {
		$this->authorizePairingAdministrator();
		$pairing = Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1', 'clientType' => 'android'));
		// Made 24 hours and one second ago, so it expired a second ago.
		$this->protocolDb->grant['created_at'] = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS - 1);
		$this->protocolDb->grant['expires_at'] = gmdate('Y-m-d H:i:s', time() - 1);

		$this->assertCodeRefused((string) $pairing['pairingCode']);
	}

	/** Changing the maker's password, or deleting the maker, ends a waiting code. */
	public function test_one_time_code_stops_when_its_makers_password_changes_or_the_maker_is_deleted(): void {
		$this->authorizePairingAdministrator();
		$pairing = Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1'));
		$code = (string) $pairing['pairingCode'];
		$user = $GLOBALS['clm_test_users'][17];
		$password = $user->user_pass;

		$user->user_pass = '$changed$password-hash';
		$this->assertCodeRefused($code);

		$user->user_pass = $password;
		unset($GLOBALS['clm_test_users'][17]);
		$this->assertCodeRefused($code);

		$GLOBALS['clm_test_users'][17] = $user;
		self::assertSame('participant', Mobile::pair($this->pairingInput($code, 'android'))['mode'], 'The same code works while the maker is unchanged.');
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/** A participant code needs its maker to stay a schedule administrator who sees the participant's group. */
	public function test_participant_code_stops_when_its_maker_loses_the_authority_to_make_it(): void {
		$this->authorizePairingAdministrator();
		$code = (string) Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1', 'clientType' => 'web'))['pairingCode'];
		$user = $GLOBALS['clm_test_users'][17];

		// No schedule responsibility any more.
		$GLOBALS['clm_test_users'][17] = new WP_User(17);
		$GLOBALS['clm_test_users'][17]->user_pass = $user->user_pass;
		$this->assertCodeRefused($code, 'web');

		// Still a schedule manager, but no longer for the participant's group.
		$GLOBALS['clm_test_users'][17] = $user;
		$this->protocolDb->groupIds = array(2);
		$this->assertCodeRefused($code, 'web');

		self::assertNull($this->protocolDb->grant['consumed_at']);
		self::assertSame(0, $this->protocolDb->deviceInsertCount);
	}

	/** A Coordinator's code for another person needs the maker to stay the exact Coordinator. */
	public function test_administrator_code_for_another_person_stops_when_its_maker_is_no_longer_coordinator(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(7, 8), array(7, 8));
		$this->addAccount(18, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults());
		$code = (string) Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => 18))['pairingCode'];
		$password = $GLOBALS['clm_test_users'][17]->user_pass;

		$GLOBALS['clm_test_users'][17] = new WP_User(17, array(Capabilities::ROLE_SERVICE_OVERSEER), $this->exactRoleCaps(Capabilities::service_overseer_defaults()));
		$GLOBALS['clm_test_users'][17]->user_pass = $password;
		$this->assertCodeRefused($code, 'android', 'admin');
		self::assertSame(0, $this->protocolDb->deviceInsertCount);
		self::assertSame(17, get_current_user_id(), 'A refused issuer check leaves the request identity alone.');
	}

	/** An administrator's code for his own phone needs him to stay a mobile administrator. */
	public function test_own_administrator_code_stops_when_its_maker_loses_administrator_access(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(7, 8), array(7, 8));
		$code = (string) Mobile::create_pairing(array('mode' => 'admin'))['pairingCode'];
		$password = $GLOBALS['clm_test_users'][17]->user_pass;

		$GLOBALS['clm_test_users'][17] = new WP_User(17, array('subscriber'), $this->exactRoleCaps(array()));
		$GLOBALS['clm_test_users'][17]->user_pass = $password;
		$this->assertCodeRefused($code, 'android', 'admin');
		self::assertSame(0, $this->protocolDb->deviceInsertCount);
	}

	/** Codes made before plugin 0.1.220 keep their session binding until they expire. */
	public function test_code_made_before_the_update_still_needs_its_makers_session(): void {
		$this->authorizePairingAdministrator();
		$code = $this->token('legacy-session-code');
		$this->seedPairingGrant($code, 'android', 'schedule:read assignments:self');
		self::assertArrayNotHasKey('source', $this->protocolDb->grant);
		$this->protocolDb->grant['source'] = 'code';

		self::assertSame('participant', Mobile::pair($this->pairingInput($code, 'android'))['mode']);

		$second = $this->token('legacy-session-code-2');
		$this->seedPairingGrant($second, 'android', 'schedule:read assignments:self');
		$this->protocolDb->grant['source'] = 'code';
		WP_Session_Tokens::get_instance(17)->destroy_all();
		$this->assertCodeRefused($second);

		// An account hash in a legacy row is never accepted as a session.
		$third = $this->token('legacy-session-code-3');
		$this->seedPairingGrant($third, 'android', 'schedule:read assignments:self');
		$hash = (new ReflectionMethod(Mobile::class, 'issuer_account_hash'))->invoke(null, $GLOBALS['clm_test_users'][17], 'grant-android', 'mobile.code-issuer');
		$this->protocolDb->grant['issuer_session_hash'] = $hash;
		$this->protocolDb->grant['source'] = 'code';
		WP_Session_Tokens::get_instance(17)->destroy_all();
		$this->assertCodeRefused($third);
		self::assertSame(1, $this->protocolDb->deviceInsertCount);
	}

	/** Each maker may have at most 50 waiting codes, counted under a lock on the maker's account. */
	public function test_waiting_one_time_codes_are_capped_per_maker(): void {
		$this->authorizePairingAdministrator();
		$this->protocolDb->waitingCodeCount = 49;
		Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1'));
		self::assertIsArray($this->protocolDb->grant);

		$this->protocolDb->grant = null;
		$this->protocolDb->waitingCodeCount = 50;
		try {
			Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1'));
			self::fail('A 51st waiting code was made.');
		} catch (Domain_Error $error) {
			self::assertSame(429, $error->status());
			self::assertSame('rate_limited', $error->error_code());
			self::assertStringContainsString('You have 50 one-time codes waiting to be used.', $error->getMessage());
		}
		self::assertNull($this->protocolDb->grant);
		self::assertCount(1, $this->auditRows('mobile.pairing.create'));
		$mobile = (string) file_get_contents(__DIR__ . '/../includes/Mobile.php');
		self::assertStringContainsString("source <> 'link' AND created_by = %d AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at >= %s", $mobile);
	}

	/** The maker and other schedule managers of the group see and revoke a waiting participant code; the revoke is audited. */
	public function test_waiting_participant_codes_are_listed_and_revoked_by_who_could_make_them(): void {
		$this->authorizePairingAdministrator();
		$GLOBALS['clm_test_users'][17]->display_name = 'Sam Scheduler';
		$pairing = Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1', 'clientType' => 'web'));
		$code = (string) $pairing['pairingCode'];

		$list = Mobile::waiting_pairing_codes();
		self::assertSame(array('codes'), array_keys($list));
		self::assertCount(1, $list['codes']);
		$fixture = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/contracts/fixtures/mobile-pairing-codes-v1.json'), true, 32, JSON_THROW_ON_ERROR);
		self::assertSame(array_keys($fixture['list']['codes'][0]), array_keys($list['codes'][0]));
		self::assertSame(array_keys($fixture['list']), array_keys($list));
		self::assertSame($pairing['id'], $list['codes'][0]['id']);
		self::assertSame('participant', $list['codes'][0]['mode']);
		self::assertSame('web', $list['codes'][0]['clientType']);
		self::assertSame('Example Participant', $list['codes'][0]['participantName']);
		self::assertSame('Group 1', $list['codes'][0]['groupLabel']);
		self::assertSame('Sam Scheduler', $list['codes'][0]['createdByName']);
		self::assertSame($pairing['expiresAt'], $list['codes'][0]['expiresAt']);
		$encoded = (string) json_encode($list);
		self::assertStringNotContainsString($code, $encoded);
		self::assertStringNotContainsString((string) $this->protocolDb->grant['token_hash'], $encoded);
		self::assertStringNotContainsString((string) $this->protocolDb->grant['issuer_session_hash'], $encoded);

		// The maker who no longer sees the participant's group still sees and may
		// revoke his own code, but not the participant's (live) group.
		$this->protocolDb->groupIds = array(2);
		Access::refresh_user_groups(17);
		$hidden = Mobile::waiting_pairing_codes()['codes'];
		self::assertCount(1, $hidden);
		self::assertSame('Example Participant', $hidden[0]['participantName']);
		self::assertSame('', $hidden[0]['groupLabel'], 'A group the maker cannot see is never shown.');
		$this->protocolDb->groupIds = array(1);
		Access::refresh_user_groups(17);

		// Another schedule manager who does not see the participant's group neither sees nor revokes it.
		$this->signInAs(18, array(Capabilities::MANAGE_MEETING_PROGRAM, Capabilities::VIEW_GROUP_MEMBERS), array(2));
		self::assertSame(array(), Mobile::waiting_pairing_codes()['codes']);
		try {
			Mobile::revoke_pairing_code((string) $pairing['id']);
			self::fail('A manager of another group revoked the code.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
		}
		self::assertNull($this->protocolDb->grant['revoked_at']);

		// One who sees the group could make the same code, so may revoke it.
		$this->signInAs(18, array(Capabilities::MANAGE_MEETING_PROGRAM, Capabilities::VIEW_GROUP_MEMBERS), array(1));
		self::assertCount(1, Mobile::waiting_pairing_codes()['codes']);
		Mobile::revoke_pairing_code((string) $pairing['id']);
		self::assertNotEmpty($this->protocolDb->grant['revoked_at']);
		self::assertSame(18, $this->protocolDb->grant['revoked_by']);
		$revoked = $this->auditRows('mobile.pairing.revoke');
		self::assertCount(1, $revoked);
		self::assertSame((string) $pairing['id'], (string) $revoked[0]['object_id']);
		self::assertStringContainsString('"kind":"participant:web"', (string) $revoked[0]['metadata']);
		self::assertStringContainsString('"source":"wp_admin"', (string) $revoked[0]['metadata']);
		self::assertStringNotContainsString($code, (string) json_encode($this->protocolDb->auditInserts));
		self::assertSame(array(), Mobile::waiting_pairing_codes()['codes'], 'A revoked code leaves the list.');

		// Revoking again changes nothing and records nothing; the code no longer connects.
		Mobile::revoke_pairing_code((string) $pairing['id']);
		self::assertCount(1, $this->auditRows('mobile.pairing.revoke'));
		wp_set_current_user(17);
		$this->assertCodeRefused($code, 'web');
	}

	/** A used code cannot be revoked (disconnect the phone instead), and an unknown one is not found. */
	public function test_a_used_one_time_code_cannot_be_revoked(): void {
		$this->authorizePairingAdministrator();
		$pairing = Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1'));
		Mobile::pair($this->pairingInput((string) $pairing['pairingCode'], 'android'));
		self::assertSame(array(), Mobile::waiting_pairing_codes()['codes'], 'A used code leaves the list.');

		try {
			Mobile::revoke_pairing_code((string) $pairing['id']);
			self::fail('A used code was revoked.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('pairing_used', $error->error_code());
		}
		try {
			Mobile::revoke_pairing_code('unknown-code');
			self::fail('An unknown code was revoked.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
		}
		self::assertCount(0, $this->auditRows('mobile.pairing.revoke'));
	}

	/** The person an administrator code is for, and the Coordinator, may revoke it; nobody else sees it. */
	public function test_waiting_administrator_codes_follow_the_device_rules(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_COORDINATOR, array(7, 8), array(7, 8));
		$GLOBALS['clm_test_users'][17]->display_name = 'Chris Coordinator';
		$this->addAccount(18, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults());
		$GLOBALS['clm_test_users'][18]->display_name = 'Sam Secretary';
		$pairing = Mobile::create_pairing(array('mode' => 'admin', 'wpUserId' => 18));

		$listed = Mobile::waiting_pairing_codes()['codes'];
		self::assertCount(1, $listed);
		self::assertSame('admin', $listed[0]['mode']);
		self::assertSame('Sam Secretary', $listed[0]['personName']);
		self::assertNull($listed[0]['participantName']);
		self::assertTrue($listed[0]['forOther']);
		self::assertSame('Chris Coordinator', $listed[0]['createdByName']);

		// A Service Overseer could not make it, so does not see it.
		$this->addAccount(19, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults());
		$this->signInAs(19);
		self::assertSame(array(), Mobile::waiting_pairing_codes()['codes']);
		try {
			Mobile::revoke_pairing_code((string) $pairing['id']);
			self::fail('A Service Overseer revoked the Coordinator\'s code for someone else.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
		}

		// The Secretary the phone is for may revoke it.
		$this->signInAs(18);
		self::assertCount(1, Mobile::waiting_pairing_codes()['codes']);
		Mobile::revoke_pairing_code((string) $pairing['id']);
		self::assertSame(18, $this->protocolDb->grant['revoked_by']);
		self::assertStringContainsString('"kind":"admin:android:for_other"', (string) $this->auditRows('mobile.pairing.revoke')[0]['metadata']);
	}

	/**
	 * Codes made in WordPress never reach a phone's More > Connect, an iPhone
	 * code included: the phone lists only what was made as a link there or on a
	 * phone (source 'link'), and such a code is not a revocable link.
	 */
	public function test_one_time_codes_never_reach_the_phones_connect_screen(): void {
		$this->authorizeExactTerritoryRole(Capabilities::ROLE_SECRETARY, array(1), array(1));
		foreach (array('android', 'web') as $clientType) {
			$pairing = Mobile::create_pairing(array('mode' => 'participant', 'participantId' => 'participant-1', 'clientType' => $clientType));
			( new ReflectionProperty(Mobile::class, 'device') )->setValue(null, array('id' => 'device-admin', 'mode' => 'admin'));
			try {
				$overview = Mobile::device_connect_links();
				self::assertSame(array('people', 'links', 'webCodes'), array_keys($overview));
				self::assertSame(array(), $overview['links'], $clientType);
				try {
					Mobile::device_revoke_connect_link((string) $pairing['id']);
					self::fail('A phone revoked a one-time code as a connect link.');
				} catch (Domain_Error $error) {
					self::assertSame(404, $error->status());
				}
			} finally {
				( new ReflectionProperty(Mobile::class, 'device') )->setValue(null, null);
			}
			try {
				Mobile::revoke_connect_link((string) $pairing['id']);
				self::fail('WordPress revoked a one-time code as a connect link.');
			} catch (Domain_Error $error) {
				self::assertSame(404, $error->status());
			}
			self::assertNull($this->protocolDb->grant['revoked_at']);
		}
		$mobile = (string) file_get_contents(__DIR__ . '/../includes/Mobile.php');
		self::assertStringContainsString("WHERE g.source = 'link' AND p.group_id IN", $mobile);
		self::assertStringContainsString("'link' !== (string) ( \$row['source'] ?? '' )", $mobile);
		self::assertStringContainsString("const CONNECT_LINK_ISSUER_PURPOSE = 'mobile.connect-link-issuer';", $mobile);
	}

	/** The list and revoke routes sit beside code creation in WordPress's namespace, with no mobile scope. */
	public function test_waiting_code_routes_are_wordpress_only(): void {
		Mobile_Routes::routes();
		$routes = array();
		foreach ($GLOBALS['clm_test_registered_rest_routes'] as $route) {
			$routes[$route['namespace'] . $route['route']] = $route['args'];
		}
		$pairings = $routes['clm/v1/mobile/pairings'] ?? null;
		self::assertIsArray($pairings);
		self::assertSame(array('GET', 'POST'), array_column($pairings, 'methods'));
		foreach ($pairings as $handler) {
			self::assertSame(array(Mobile::class, 'admin_permission'), $handler['permission_callback']);
		}
		$revoke = $routes['clm/v1/mobile/pairings/(?P<id>[A-Za-z0-9_-]{1,64})'] ?? null;
		self::assertIsArray($revoke);
		self::assertSame('DELETE', $revoke['methods']);
		self::assertSame(array(Mobile::class, 'admin_permission'), $revoke['permission_callback']);
		foreach (array_keys($routes) as $path) {
			if (str_starts_with($path, 'clm-mobile/v1')) {
				self::assertStringNotContainsString('pairings', $path);
			}
		}
		$source = (string) file_get_contents(__DIR__ . '/../includes/Rest/Mobile_Routes.php');
		self::assertStringContainsString('Mobile::with_fresh_admin_access(
						static function () use ( $request ): array {
							Mobile::revoke_pairing_code(', $source);
		// The people "Create one-time code" offers (plugin 0.1.230) sit beside them, for WordPress only.
		$people = $routes['clm/v1/mobile/pairing-people'] ?? null;
		self::assertIsArray($people);
		self::assertSame('GET', $people['methods']);
		self::assertSame(array(Mobile::class, 'admin_permission'), $people['permission_callback']);
		self::assertArrayNotHasKey('clm-mobile/v1/pairing-people', $routes);
		self::assertStringContainsString('Controller::run( static fn(): array => Mobile::pairing_people() )', $source);
	}

	private function assertCodeRefused(string $code, string $platform = 'android', string $mode = 'participant'): void {
		$before = $this->protocolDb->deviceInsertCount;
		try {
			Mobile::pair($this->pairingInput($code, $platform, $mode), 'web' === $platform ? $this->webPairRequest('https://example.test', 'same-origin') : null);
			self::fail('A one-time code connected a device after it should have stopped working.');
		} catch (Domain_Error $error) {
			self::assertContains($error->error_code(), array('invalid_pairing', 'rate_limited'));
		}
		self::assertSame($before, $this->protocolDb->deviceInsertCount);
	}

	/**
	 * Sign in as another WordPress account with a live, bound browser session.
	 *
	 * @param list<string> $caps   Extra capabilities, for an account made here.
	 * @param list<int>    $groups Groups every account reads from the double.
	 */
	private function signInAs(int $userId, array $caps = array(), ?array $groups = null): void {
		if (! isset($GLOBALS['clm_test_users'][$userId])) {
			$GLOBALS['clm_test_users'][$userId] = new WP_User($userId);
		}
		foreach ($caps as $capability) {
			$GLOBALS['clm_test_users'][$userId]->add_cap($capability);
		}
		if (null !== $groups) {
			$this->protocolDb->groupIds = $groups;
		}
		wp_set_current_user($userId);
		Access::refresh_user_groups($userId);
		$GLOBALS['clm_test_sessions'][$userId]['mobile-pairing-test-session'] = array(
			'expiration'         => time() + HOUR_IN_SECONDS,
			'clm_mobile_binding' => str_repeat('d', 64),
		);
	}

	/**
	 * Run one call as the Coordinator's or Secretary's administrator phone.
	 *
	 * @template T
	 * @param callable(): T $call
	 * @return T
	 */
	private function onAdminPhone(callable $call, string $platform = 'android'): mixed {
		$device = new ReflectionProperty(Mobile::class, 'device');
		$id     = 'android' === $platform ? 'device-admin' : 'device-admin-' . $platform;
		$row    = array('id' => $id, 'wp_user_id' => get_current_user_id(), 'mode' => 'admin', 'platform' => $platform, 'revoked_at' => null);
		$device->setValue(null, $row);
		// The phone stays stored, as on a site: it is read again under the access
		// lock before an administrator's code or link is made
		// (Mobile::require_device_still_connected()), and such a code or link
		// connects only while the phone that made it is still connected
		// (Mobile::issuing_phone_is_connected()). A test disconnects it by
		// setting its revoked_at.
		$this->protocolDb->otherDevices[$id] ??= $row;
		try {
			return $call();
		} finally {
			$device->setValue(null, null);
		}
	}

	/** Run one call as the Coordinator's or Secretary's iPhone/iPad administrator web app. */
	private function onAdminWebApp(callable $call): mixed {
		return $this->onAdminPhone($call, 'web');
	}

	private function assertConnectLinkRefused(string $code): void {
		try {
			Mobile::pair($this->pairingInput($code, 'android'));
			self::fail('A connect link connected a phone after its issuer changed or it was revoked.');
		} catch (Domain_Error $error) {
			self::assertContains($error->error_code(), array('invalid_pairing', 'rate_limited'));
		}
	}

	private function connectLinkCode(string $url): string {
		self::assertSame(1, preg_match('~#c=([A-Za-z0-9_-]{43})&r=~', $url, $match));
		return $match[1];
	}

	/** @return list<array<string,mixed>> */
	private function auditRows(string $action): array {
		return array_values(array_filter(
			$this->protocolDb->auditInserts,
			static fn (array $row): bool => $action === ($row['action_name'] ?? null)
		));
	}

	private function authorizePairingAdministrator(): void {
		$GLOBALS['clm_test_users'][17]->add_cap(Capabilities::MANAGE_MEETING_PROGRAM);
		$GLOBALS['clm_test_users'][17]->add_cap(Capabilities::VIEW_GROUP_MEMBERS);
		$this->protocolDb->groupIds = array(1);
		Access::refresh_user_groups(17);
		$this->establishPairingIssuerSession();
	}

	/** @param list<int> $groups @param list<int> $activeGroups */
	private function authorizeExactTerritoryRole(string $role, array $groups, array $activeGroups): void {
		$defaults = match ($role) {
			Capabilities::ROLE_COORDINATOR => Capabilities::coordinator_defaults(),
			Capabilities::ROLE_SERVICE_OVERSEER => Capabilities::service_overseer_defaults(),
			Capabilities::ROLE_SECRETARY => Capabilities::secretary_defaults(),
			Capabilities::ROLE_GROUP_OVERSEER => Capabilities::overseer_defaults(),
			default => throw new LogicException('Unsupported territory role fixture.'),
		};
		$GLOBALS['clm_test_users'][17] = new WP_User(17, array($role), $this->exactRoleCaps($defaults));
		wp_set_current_user(17);
		$this->protocolDb->groupIds = $groups;
		$this->protocolDb->activeGroupIds = $activeGroups;
		Access::refresh_user_groups(17);
		$this->establishPairingIssuerSession();
	}

	/**
	 * The four publishers of the connect links fixture's combined overview, in
	 * groups 1 and 2: Jordan Ellis and Alex Mokoena are publishers; Sam
	 * Secretary (participant-3) is linked to the Secretary's account and Chris
	 * Coordinator (participant-4) to the Coordinator's. The signed-in account
	 * 17 holds $signedInRole; account 18 holds the other of the two roles.
	 *
	 * @return array{secretary:int,coordinator:int}
	 */
	private function seedConnectPeople(string $signedInRole = Capabilities::ROLE_SECRETARY): array {
		$this->authorizeExactTerritoryRole($signedInRole, array(1, 2), array(1, 2));
		$secretary   = Capabilities::ROLE_SECRETARY === $signedInRole ? 17 : 18;
		$coordinator = 17 === $secretary ? 18 : 17;
		if (18 === $secretary) {
			$this->addAccount(18, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults());
		} else {
			$this->addAccount(18, Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults());
		}
		$GLOBALS['clm_test_users'][$secretary]->display_name   = 'Sam Secretary';
		$GLOBALS['clm_test_users'][$coordinator]->display_name = 'Chris Coordinator';
		$people = array(
			array('participant-1', 1, 'Jordan', 'Ellis'),
			array('participant-2', 2, 'Alex', 'Mokoena'),
			array('participant-3', 1, 'Sam', 'Secretary'),
			array('participant-4', 2, 'Chris', 'Coordinator'),
		);
		$this->protocolDb->participants  = array();
		$this->protocolDb->directoryRows = array();
		foreach ($people as [$id, $group, $first, $last]) {
			$this->protocolDb->participants[$id] = array('id' => $id, 'group_id' => $group, 'first_name' => $first, 'last_name' => $last);
			$this->protocolDb->directoryRows[]   = array('id' => $id, 'first_name' => $first, 'last_name' => $last, 'group_label' => 'Group ' . $group);
		}
		$this->protocolDb->userLinks = array(
			$secretary   => $this->activeUserLink($secretary, 'participant-3', 1),
			$coordinator => $this->activeUserLink($coordinator, 'participant-4', 2),
		);
		return array('secretary' => $secretary, 'coordinator' => $coordinator);
	}

	/** Add a second WordPress account holding one Congregation Assistant role. */
	private function addAccount(int $userId, string $role, array $defaults): void {
		$GLOBALS['clm_test_users'][$userId] = new WP_User($userId, array($role), $this->exactRoleCaps($defaults));
		$GLOBALS['clm_test_users'][$userId]->display_name = 'Account ' . $userId;
	}

	/** @param list<string> $enabled @return array<string,bool> */
	private function exactRoleCaps(array $enabled): array {
		$caps = array_fill_keys(Capabilities::all(), false);
		foreach ($enabled as $capability) {
			$caps[$capability] = true;
		}
		return $caps;
	}

	/** Create one active, browser-bound WordPress session and return its fingerprint. */
	private function establishPairingIssuerSession(): string {
		$token = 'mobile-pairing-test-session';
		$session = array(
			'expiration'         => time() + HOUR_IN_SECONDS,
			'clm_mobile_binding' => str_repeat('d', 64),
		);
		$GLOBALS['clm_test_session_token'] = $token;
		$GLOBALS['clm_test_sessions'][17][$token] = $session;
		$fingerprint = (new ReflectionMethod(Mobile::class, 'session_fingerprint'))->invoke(
			null,
			$session,
			$GLOBALS['clm_test_users'][17]
		);
		self::assertIsString($fingerprint);
		return $fingerprint;
	}

	/**
	 * Shape one active account-link row returned by the protocol wpdb double.
	 *
	 * @return array<string,mixed>
	 */
	private function activeUserLink( int $userId, string $participantId, int $groupId ): array {
		return array(
			'id'                 => 'link-' . $userId,
			'wp_user_id'         => $userId,
			'participant_id'     => $participantId,
			'updated_at'         => '2030-01-01 12:00:00',
			'group_id'           => $groupId,
			'first_name'         => 'Linked',
			'last_name'          => 'Administrator',
			'participant_active' => 1,
			'group_label'        => 'Group ' . $groupId,
			'group_active'       => 1,
			'group_deleted_at'   => null,
		);
	}

	/** Seed a live participant grant for one protocol-level exchange test. */
	private function seedPairingGrant(string $pairingCode, string $clientType, string $scopes): void {
		$this->protocolDb->grant = array(
			'id'                     => 'grant-' . $clientType,
			'token_hash'             => Crypto::token_hash($pairingCode, 'mobile.pairing'),
			'participant_id'         => 'participant-1',
			'wp_user_id'             => null,
			'issuer_session_hash'    => $this->establishPairingIssuerSession(),
			'mode'                   => 'participant',
			'client_type'            => $clientType,
			'scopes'                 => $scopes,
			'expires_at'             => gmdate('Y-m-d H:i:s', time() + 600),
			'created_by'             => 17,
			'consumed_at'            => null,
			'consumed_by_device_id'  => null,
			'revoked_at'             => null,
		);
	}

	/**
	 * Build one complete native or browser pairing request body.
	 *
	 * @return array<string,mixed>
	 */
	private function pairingInput(string $pairingCode, string $platform, string $mode = 'participant'): array {
		return array(
			'pairingCode'    => $pairingCode,
			'pairingVersion' => 2,
			'mode'           => $mode,
			'publicKey'      => (string) $this->protocolDb->device['public_key_der'],
			'deviceName'     => 'Protocol regression device',
			'platform'       => $platform,
			'appVersion'     => '1.0-test',
		);
	}

	/** Build browser enrollment metadata without hiding absent-header cases. */
	private function webPairRequest(?string $origin, ?string $fetchSite): WP_REST_Request {
		$request = new WP_REST_Request('POST', '/clm-mobile/v1/pair');
		if (null !== $origin) {
			$request->set_header('origin', $origin);
		}
		if (null !== $fetchSite) {
			$request->set_header('sec-fetch-site', $fetchSite);
		}
		return $request;
	}

	/** Build a signed request carrying the browser-origin metadata required by a web device. */
	private function webSignedRequest(string $method, string $route, string $token, string $nonce): WP_REST_Request {
		$request = $this->signedRequest($method, $route, $token, $nonce);
		$request->set_header('origin', 'https://example.test');
		$request->set_header('sec-fetch-site', 'same-origin');
		return $request;
	}

	/** Build a fixed-length protocol credential for tests. */
	private function mobileAbuseState(string $key): array|false {
		$name = $this->mobileAbuseOptionName($key, 'state');
		$raw = $this->protocolDb->abuseControlOptions[$name] ?? null;
		if (! is_string($raw)) {
			return false;
		}
		$state = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
		self::assertIsArray($state);
		return $state;
	}

	/**
	 * @return array<string,int> One fresh reservation per slot, up to the caller's limit.
	 */
	private function fullAbuseReservations(int $count): array {
		$reservations = array();
		for ($attempt = 0; $attempt < $count; ++$attempt) {
			$reservations[str_pad(dechex($attempt + 1), 32, '0', STR_PAD_LEFT)] = time();
		}
		return $reservations;
	}

	/** @param array<string,int> $reservations */
	private function storeMobileAbuseReservations(string $key, array $reservations): void {
		$window = (new ReflectionClass(Mobile::class))->getConstant('FAILURE_WINDOW');
		self::assertIsInt($window);
		$this->storeRawMobileAbuseState(
			$key,
			array(
				'version' => 1,
				'expiresAt' => max($reservations) + $window,
				'reservations' => $reservations,
			)
		);
	}

	/** @param array<string,mixed> $state */
	private function storeRawMobileAbuseState(string $key, array $state): void {
		$stateName = $this->mobileAbuseOptionName($key, 'state');
		$timeoutName = $this->mobileAbuseOptionName($key, 'timeout');
		$this->protocolDb->abuseControlOptions[$stateName] = (string) json_encode($state, JSON_THROW_ON_ERROR);
		$this->protocolDb->abuseControlOptions[$timeoutName] = (string) ($state['expiresAt'] ?? time() + 900);
	}

	private function mobileAbuseOptionName(string $key, string $kind): string {
		$digest = (new ReflectionMethod(Abuse_Control_Store::class, 'digest'))->invoke(null, 'mobile', $key);
		self::assertIsString($digest);
		return 'clm_overseer_abuse_' . $kind . '_' . $digest;
	}

	private function mobileAbuseBucketCount(): int {
		return count(array_filter(
			array_keys($this->protocolDb->abuseControlOptions),
			static fn(string $name): bool => str_starts_with($name, 'clm_overseer_abuse_state_')
		));
	}

	/** Build a fixed-length protocol credential for tests. */
	private function token(string $label): string {
		return rtrim(strtr(base64_encode(hash('sha256', $label, true)), '+/', '-_'), '=');
	}

	/**
	 * Regression guard: Mobile::self_assignments() must use participant-scoped
	 * queries and never delegate to Mobile::schedule() or load other
	 * participants' rows.
	 */
	public function test_self_assignments_uses_participant_scoped_queries_and_never_calls_schedule(): void {
		$mobile_source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source regression check.
		$start         = strpos( $mobile_source, 'public static function self_assignments(' );
		self::assertIsInt( $start );
		$end  = strpos( $mobile_source, 'private static function self_meeting_assignment_rows(', $start );
		self::assertIsInt( $end );
		$body = substr( $mobile_source, $start, $end - $start );
		self::assertStringNotContainsString( 'self::schedule(', $body, 'self_assignments() must not call self::schedule().' );

		$device_property   = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device   = $device_property->getValue();
		$previous_wpdb     = $GLOBALS['wpdb'];
		$previous_profile  = $GLOBALS['clm_test_congregation_profile'];
		$previous_timezone = $GLOBALS['clm_test_timezone'];
		$previous_now      = $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now']      = '2030-01-10 08:00:00';
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay' => 'thursday',
			'weekendMeetingDay' => 'sunday',
			'supportRoles'      => Congregation_Profile::defaults()['supportRoles'],
		);
		Congregation_Profile::reset();

		$db                 = new MobileReadSafetyWpdb();
		$db->weekRows       = array(
			array(
				'id'            => 'week-scoped',
				'week_date'     => 'JANUARY 7-13',
				'month'         => 1,
				'year'          => 2030,
				'bible_reading' => 'Genesis 1-2',
				'updated_at'    => '2030-01-01 00:00:00',
			),
		);
		$db->partRows       = array(
			array(
				'id'                  => 'part-self',
				'meeting_week_id'     => 'week-scoped',
				'section'             => 'treasures',
				'part_number'         => 1,
				'title'               => 'Own talk',
				'duration'            => 10,
				'part_type'           => 'talk',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
			array(
				'id'                  => 'part-other',
				'meeting_week_id'     => 'week-scoped',
				'section'             => 'treasures',
				'part_number'         => 2,
				'title'               => 'Other publisher talk',
				'duration'            => 10,
				'part_type'           => 'talk',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
		);
		$db->assignmentRows = array(
			array(
				'id'              => 'asgn-self',
				'meeting_part_id' => 'part-self',
				'participant_id'  => 'participant-1',
				'role'            => 'speaker',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
			array(
				'id'              => 'asgn-other',
				'meeting_part_id' => 'part-other',
				'participant_id'  => 'participant-2',
				'role'            => 'speaker',
				'first_name'      => 'Other',
				'last_name'       => 'Person',
			),
		);
		$db->supportRows    = array(
			array(
				'id'              => 'supp-self',
				'meeting_week_id' => 'week-scoped',
				'role'            => 'platform',
				'participant_id'  => 'participant-1',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
			array(
				'id'              => 'supp-other',
				'meeting_week_id' => 'week-scoped',
				'role'            => 'hallAttendant',
				'participant_id'  => 'participant-2',
				'first_name'      => 'Other',
				'last_name'       => 'Person',
			),
		);
		$db->publicTalkRows = array(
			array(
				'id'                               => 'talk-other',
				'date'                             => '2030-01-13',
				'talk_number'                      => 10,
				'title'                            => 'Next congregation talk',
				'speaker_name'                     => 'Visiting Brother',
				'is_local'                         => 0,
				'speaker_participant_id'           => null,
				'chairman_participant_id'          => 'participant-2',
				'watchtower_reader_participant_id' => 'participant-3',
				'status'                           => 'planned',
				'row_version'                      => 1,
			),
		);
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-scoped',
				'participant_id' => 'participant-1',
				'mode'           => 'participant',
				'scopes'         => 'assignments:self session:self',
			)
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$result = Mobile::self_assignments( '2030-01-08', '2030-01-20' );
			self::assertSame( array( 'asgn-self' ), array_column( $result['assignments'], 'assignmentId' ) );
			self::assertSame( array( 'supp-self' ), array_column( $result['supportAssignments'], 'assignmentId' ) );
			self::assertSame( array(), $result['publicTalkAssignments'] );
			self::assertSame( 'talk-other', $result['nextPublicTalk']['id'] ?? null );

			// Never runs unscoped full-schedule queries or schedule-only archive reads.
			self::assertNotContains( 'assignments', $db->reads );
			self::assertNotContains( 'support', $db->reads );
			self::assertNotContains( 'public_talks', $db->reads );
			self::assertNotContains( 'parts', $db->reads );
			self::assertContains( 'self_assignments', $db->reads );
			self::assertContains( 'self_support', $db->reads );
			self::assertContains( 'self_public_talks', $db->reads );
			self::assertContains( 'next_public_talk', $db->reads );
			self::assertNotContains( 'scheduleArchivedMonths', $db->settingReads );
			self::assertNotContains( 'supportArchivedMonths', $db->settingReads );
			// The weeks are read with only the columns their dates need, and by
			// stored year like every other reader: the stored month is not
			// authoritative, so a month window could miss a week.
			$week_queries = array_values( array_filter( $db->queries, static fn( string $sql ): bool => str_contains( $sql, 'WHERE year BETWEEN' ) ) );
			self::assertCount( 1, $week_queries );
			self::assertStringContainsString( 'SELECT id, week_date, month, year FROM %i WHERE year BETWEEN %d AND %d', $week_queries[0] );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                           = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			$GLOBALS['clm_test_timezone']              = $previous_timezone;
			$GLOBALS['clm_test_now']                   = $previous_now;
			Congregation_Profile::reset();
		}
	}

	/**
	 * schedule_weeks_in_range() reads the stored years either side of the range and
	 * only the events of the weeks that overlap it, and keeps Dec-Jan weeks and
	 * circuit-visit rescheduling.
	 */
	public function test_schedule_weeks_in_range_bounds_event_queries_across_midyear_crossyear_and_circuit_visit(): void {
		$device_property  = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device  = $device_property->getValue();
		$previous_wpdb    = $GLOBALS['wpdb'];
		$previous_profile = $GLOBALS['clm_test_congregation_profile'];
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay'      => 'thursday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
			'supportRoles'           => Congregation_Profile::defaults()['supportRoles'],
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();

		$device_property->setValue(
			null,
			array(
				'id'             => 'device-bounded-range',
				'participant_id' => 'participant-1',
				'mode'           => 'participant',
				'scopes'         => 'schedule:read',
			)
		);

		try {
			// 1. Mid-year request reads the years around it and bounds congregation_events to the weeks in range.
			$db = new MobileReadSafetyWpdb();
			$db->weekRows = array(
				array(
					'id'            => 'week-2029-dec',
					'week_date'     => 'DECEMBER 30-JANUARY 5',
					'month'         => 12,
					'year'          => 2029,
					'bible_reading' => 'Genesis 1-2',
					'updated_at'    => '2029-12-30 00:00:00',
				),
				array(
					'id'            => 'week-2030-jan',
					'week_date'     => 'JANUARY 6-12',
					'month'         => 1,
					'year'          => 2030,
					'bible_reading' => 'Genesis 3-4',
					'updated_at'    => '2030-01-06 00:00:00',
				),
				array(
					'id'            => 'week-2030-jun',
					'week_date'     => 'JUNE 3-9',
					'month'         => 6,
					'year'          => 2030,
					'bible_reading' => 'Exodus 1-2',
					'updated_at'    => '2030-06-03 00:00:00',
				),
				array(
					'id'            => 'week-2030-dec',
					'week_date'     => 'DECEMBER 9-15',
					'month'         => 12,
					'year'          => 2030,
					'bible_reading' => 'Leviticus 1-2',
					'updated_at'    => '2030-12-09 00:00:00',
				),
				array(
					'id'            => 'week-2031-jan',
					'week_date'     => 'JANUARY 6-12',
					'month'         => 1,
					'year'          => 2031,
					'bible_reading' => 'Numbers 1-2',
					'updated_at'    => '2031-01-06 00:00:00',
				),
			);
			$GLOBALS['wpdb'] = $db;
			Support_Digests::reset_operational_week_cache();

			$midyear = Mobile::schedule( '2030-06-01', '2030-06-30' );
			self::assertSame( array( 'week-2030-jun' ), array_column( $midyear['weeks'], 'id' ) );

			$week_queries = array_values( array_filter( $db->queries, static fn( string $sql ): bool => str_contains( $sql, 'WHERE year BETWEEN' ) ) );
			self::assertCount( 1, $week_queries );
			$week_args = $db->preparedArgsFor( $week_queries[0] );
			self::assertSame( 2029, $week_args[1] );
			self::assertSame( 2031, $week_args[2] );

			$event_queries = array_values( array_filter( $db->queries, static fn( string $sql ): bool => str_contains( $sql, 'cancels_midweek = 1' ) && str_contains( $sql, 'end_date >= %s' ) && str_contains( $sql, 'start_date <= %s' ) ) );
			self::assertNotEmpty( $event_queries );
			$event_ranges = array();
			foreach ( $event_queries as $event_query ) {
				$event_args  = $db->preparedArgsFor( $event_query );
				$arg_count   = count( $event_args );
				$event_start = (string) $event_args[ $arg_count - 2 ];
				$event_end   = (string) $event_args[ $arg_count - 1 ];
				self::assertGreaterThanOrEqual( '2030-05-18', $event_start );
				self::assertLessThanOrEqual( '2030-07-14', $event_end );
				$event_ranges[] = array( $event_start, $event_end );
			}
			self::assertContains( array( '2030-06-03', '2030-06-09' ), $event_ranges );

			// 2. Dec-Jan cross-year boundary request keeps DECEMBER 30-JANUARY 5.
			$db->queries = array();
			Support_Digests::reset_operational_week_cache();
			$cross_year = Mobile::schedule( '2030-01-02', '2030-01-10' );
			self::assertSame( array( 'week-2029-dec', 'week-2030-jan' ), array_column( $cross_year['weeks'], 'id' ) );

			// 3. Circuit-visit rescheduling moves Thursday 2030-06-06 to Tuesday 2030-06-04 inside a narrow range.
			$db->queries  = array();
			$db->partRows = array(
				array(
					'id'                  => 'part-jun-cbs',
					'meeting_week_id'     => 'week-2030-jun',
					'section'             => 'living',
					'part_number'         => 8,
					'title'               => 'Congregation Bible Study',
					'duration'            => 30,
					'part_type'           => 'cbs',
					'requires_assistant'  => 0,
					'delegated'           => 0,
					'song_number'         => null,
					'start_time_override' => null,
				),
				array(
					'id'                  => 'part-jun-concl',
					'meeting_week_id'     => 'week-2030-jun',
					'section'             => 'living',
					'part_number'         => 9,
					'title'               => 'Concluding Comments',
					'duration'            => 3,
					'part_type'           => 'concludingComments',
					'requires_assistant'  => 0,
					'delegated'           => 0,
					'song_number'         => null,
					'start_time_override' => null,
				),
				array(
					'id'                  => 'part-jun-song',
					'meeting_week_id'     => 'week-2030-jun',
					'section'             => 'closing',
					'part_number'         => 10,
					'title'               => 'Song and Prayer',
					'duration'            => 5,
					'part_type'           => 'song',
					'requires_assistant'  => 0,
					'delegated'           => 0,
					'song_number'         => 12,
					'start_time_override' => null,
				),
				array(
					'id'                  => 'part-jun-prayer',
					'meeting_week_id'     => 'week-2030-jun',
					'section'             => 'closing',
					'part_number'         => 11,
					'title'               => 'Closing Prayer',
					'duration'            => 2,
					'part_type'           => 'prayer',
					'requires_assistant'  => 0,
					'delegated'           => 0,
					'song_number'         => null,
					'start_time_override' => null,
				),
			);
			$db->eventRows = array(
				array(
					'id'                          => 'evt-co-visit',
					'type'                        => 'circuit-visit',
					'label'                       => 'Circuit Overseer Visit',
					'start_date'                  => '2030-06-04',
					'end_date'                    => '2030-06-09',
					'circuit_overseer_name'       => 'Alex Mercer',
					'service_talk_title'          => 'Keep Serving Together',
					'closing_song_number'         => 88,
					'public_talk_title'           => null,
					'concluding_talk_title'       => null,
					'weekend_closing_song_number' => null,
					'cancels_midweek'             => 0,
					'cancels_weekend'             => 0,
				),
			);
			Support_Digests::reset_operational_week_cache();

			$circuit = Mobile::schedule( '2030-06-01', '2030-06-04' );
			self::assertCount( 1, $circuit['weeks'] );
			self::assertSame( 'week-2030-jun', $circuit['weeks'][0]['id'] );
			self::assertSame( '2030-06-04', $circuit['weeks'][0]['meetingDate'] );
			self::assertTrue( $circuit['weeks'][0]['circuitVisit'] );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
		}
	}

	/**
	 * Opt-in compact=1 omits the 5 legacy raw arrays while preserving identical
	 * overview, overview.revision, metadata, and supplemental fields; default
	 * responses keep all 5 legacy arrays for backward compatibility.
	 */
	public function test_self_assignments_compact_mode_omits_legacy_arrays_and_preserves_overview_and_supplements(): void {
		$device_property   = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device   = $device_property->getValue();
		$previous_wpdb     = $GLOBALS['wpdb'];
		$previous_profile  = $GLOBALS['clm_test_congregation_profile'];
		$previous_timezone = $GLOBALS['clm_test_timezone'];
		$previous_now      = $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now']      = '2030-01-10 08:00:00';
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay' => 'thursday',
			'weekendMeetingDay' => 'sunday',
			'supportRoles'      => Congregation_Profile::defaults()['supportRoles'],
		);
		Congregation_Profile::reset();

		$db                 = new MobileReadSafetyWpdb();
		$db->weekRows       = array(
			array(
				'id'            => 'week-compact',
				'week_date'     => 'JANUARY 7-13',
				'month'         => 1,
				'year'          => 2030,
				'bible_reading' => 'Genesis 1-2',
				'updated_at'    => '2030-01-01 00:00:00',
			),
		);
		$db->partRows       = array(
			array(
				'id'                  => 'part-compact',
				'meeting_week_id'     => 'week-compact',
				'section'             => 'treasures',
				'part_number'         => 1,
				'title'               => 'Compact test talk',
				'duration'            => 10,
				'part_type'           => 'talk',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
		);
		$db->assignmentRows = array(
			array(
				'id'              => 'asgn-compact',
				'meeting_part_id' => 'part-compact',
				'participant_id'  => 'participant-1',
				'role'            => 'speaker',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
		);
		$db->publicTalkRows = array(
			array(
				'id'                               => 'talk-compact',
				'date'                             => '2030-01-13',
				'talk_number'                      => 15,
				'title'                            => 'Compact Next Talk',
				'speaker_name'                     => 'Speaker Name',
				'is_local'                         => 1,
				'speaker_participant_id'           => 'participant-1',
				'linked_speaker_first_name'        => 'Example',
				'linked_speaker_last_name'         => 'Participant',
				'chairman_participant_id'          => null,
				'watchtower_reader_participant_id' => null,
				'status'                           => 'planned',
				'row_version'                      => 1,
			),
		);
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-compact',
				'participant_id' => 'participant-1',
				'mode'           => 'participant',
				'scopes'         => 'assignments:self session:self',
			)
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$full    = Mobile::self_assignments( '2030-01-08', '2030-01-20', '1' );
			$nonOne  = Mobile::self_assignments( '2030-01-08', '2030-01-20', '1', '0' );
			$compact = Mobile::self_assignments( '2030-01-08', '2030-01-20', '1', '1' );

			$legacy_keys = array(
				'assignments',
				'supportAssignments',
				'serviceAssignments',
				'publicTalkAssignments',
				'awayTalkAssignments',
			);
			foreach ( $legacy_keys as $key ) {
				self::assertArrayHasKey( $key, $full );
				self::assertArrayHasKey( $key, $nonOne );
				self::assertArrayNotHasKey( $key, $compact );
			}
			self::assertSame( wp_json_encode( $full ), wp_json_encode( $nonOne ) );

			$kept_keys = array(
				'contractVersion',
				'from',
				'to',
				'terminology',
				'supportRoles',
				'serviceKinds',
				'overview',
				'nextPublicTalk',
				'fieldServiceMeetings',
				'shepherdingVisits',
				'groupVisits',
				'specialEvents',
				'selfService',
			);
			foreach ( $kept_keys as $key ) {
				self::assertSame(
					wp_json_encode( $full[ $key ] ),
					wp_json_encode( $compact[ $key ] ),
					"compact=1 must preserve {$key} identically."
				);
			}
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                           = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			$GLOBALS['clm_test_timezone']              = $previous_timezone;
			$GLOBALS['clm_test_now']                   = $previous_now;
			Congregation_Profile::reset();
		}
	}

	/**
	 * Circuit-visit weeks exclude replaced CBS assignments and preserve
	 * concludingComments/closingPrayer projection identically to Mobile::schedule().
	 */
	public function test_self_assignments_circuit_visit_excludes_cbs_and_matches_schedule_projection(): void {
		$device_property   = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device   = $device_property->getValue();
		$previous_wpdb     = $GLOBALS['wpdb'];
		$previous_profile  = $GLOBALS['clm_test_congregation_profile'];
		$previous_timezone = $GLOBALS['clm_test_timezone'];
		$previous_now      = $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now']      = '2030-01-10 08:00:00';
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay' => 'thursday',
			'weekendMeetingDay' => 'sunday',
			'supportRoles'      => Congregation_Profile::defaults()['supportRoles'],
		);
		Congregation_Profile::reset();

		$db                 = new MobileReadSafetyWpdb();
		$db->weekRows       = array(
			array(
				'id'            => 'week-cv',
				'week_date'     => 'JANUARY 21-27',
				'month'         => 1,
				'year'          => 2030,
				'bible_reading' => 'Genesis 5-6',
				'updated_at'    => '2030-01-01 00:00:00',
			),
		);
		$db->eventRows      = array(
			array(
				'id'                    => 'event-cv-1',
				'type'                  => 'circuit-visit',
				'label'                 => 'Circuit Overseer Visit',
				'start_date'            => '2030-01-21',
				'end_date'              => '2030-01-27',
				'circuit_overseer_name' => 'Bro. Overseer',
				'service_talk_title'    => 'Keep Walking in Truth',
				'closing_song_number'   => 120,
			),
		);
		$db->partRows       = array(
			array(
				'id'                  => 'cv-chairman',
				'meeting_week_id'     => 'week-cv',
				'section'             => 'treasures',
				'part_number'         => 1,
				'title'               => 'Chairman',
				'duration'            => 0,
				'part_type'           => 'chairman',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
			array(
				'id'                  => 'cv-cbs',
				'meeting_week_id'     => 'week-cv',
				'section'             => 'living',
				'part_number'         => 10,
				'title'               => 'Congregation Bible Study',
				'duration'            => 30,
				'part_type'           => 'cbs',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
			array(
				'id'                  => 'cv-concluding',
				'meeting_week_id'     => 'week-cv',
				'section'             => 'living',
				'part_number'         => 11,
				'title'               => 'Original Concluding',
				'duration'            => 3,
				'part_type'           => 'concludingComments',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
			array(
				'id'                  => 'cv-song',
				'meeting_week_id'     => 'week-cv',
				'section'             => 'living',
				'part_number'         => 12,
				'title'               => 'Song 55 and Prayer',
				'duration'            => 5,
				'part_type'           => 'song',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => 55,
				'start_time_override' => null,
			),
			array(
				'id'                  => 'cv-prayer',
				'meeting_week_id'     => 'week-cv',
				'section'             => 'treasures',
				'part_number'         => 13,
				'title'               => 'Closing Prayer',
				'duration'            => 1,
				'part_type'           => 'prayer',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
		);
		$db->assignmentRows = array(
			array(
				'id'              => 'asgn-cv-chairman',
				'meeting_part_id' => 'cv-chairman',
				'participant_id'  => 'participant-1',
				'role'            => 'chairman',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
			array(
				'id'              => 'asgn-cv-cbs',
				'meeting_part_id' => 'cv-cbs',
				'participant_id'  => 'participant-1',
				'role'            => 'conductor',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
			array(
				'id'              => 'asgn-cv-concluding',
				'meeting_part_id' => 'cv-concluding',
				'participant_id'  => 'participant-1',
				'role'            => 'chairman',
				'first_name'      => 'Example',
				'last_name'       => 'Participant',
			),
		);
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-cv',
				'participant_id' => 'participant-1',
				'mode'           => 'participant',
				'scopes'         => 'assignments:self session:self',
			)
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$result = Mobile::self_assignments( '2030-01-15', '2030-01-31' );
			self::assertSame(
				array( 'asgn-cv-chairman', 'asgn-cv-concluding' ),
				array_column( $result['assignments'], 'assignmentId' )
			);
			// Concluding Comments swapped partNumber with CBS (10) and normalized title.
			self::assertSame( 10, $result['assignments'][1]['partNumber'] );
			self::assertSame( 'Concluding Comments', $result['assignments'][1]['title'] );
			self::assertTrue( $result['assignments'][0]['circuitVisit'] );
			// Overview keeps chairman, omits derived concludingComments and replaced CBS.
			self::assertSame(
				array( 'meeting:asgn-cv-chairman' ),
				array_column( $result['overview']['items'], 'id' )
			);
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                           = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			$GLOBALS['clm_test_timezone']              = $previous_timezone;
			$GLOBALS['clm_test_now']                   = $previous_now;
			Congregation_Profile::reset();
		}
	}

	/**
	 * A congregation with several publishers for the GET /assignments parity
	 * tests: a week in range for its weekend only, a cancelled week, a
	 * rescheduled circuit-visit week, an ordinary week, service duties of two
	 * groups, and public talks of several brothers, some outside the range.
	 */
	private function selfAssignmentsParityDb(): MobileReadSafetyWpdb {
		$part = static fn( string $week, string $id, int $number, string $title, string $type, string $section = 'living' ): array => array(
			'id'                  => $id,
			'meeting_week_id'     => $week,
			'section'             => $section,
			'part_number'         => $number,
			'title'               => $title,
			'duration'            => 5,
			'part_type'           => $type,
			'requires_assistant'  => 0,
			'delegated'           => 0,
			'song_number'         => null,
			'start_time_override' => null,
		);
		$week = static fn( string $id, string $label, int $month ): array => array(
			'id'            => $id,
			'week_date'     => $label,
			'month'         => $month,
			'year'          => 2030,
			'bible_reading' => 'Genesis 1-2',
			'updated_at'    => '2030-01-01 00:00:00',
		);
		$own  = static fn( string $id, string $part_id, string $participant, string $role ): array => array(
			'id'              => $id,
			'meeting_part_id' => $part_id,
			'participant_id'  => $participant,
			'role'            => $role,
			'created_at'      => '2030-01-01 00:00:00',
			'first_name'      => 'Name',
			'last_name'       => $participant,
		);
		$duty = static fn( string $id, string $week_id, string $role, string $participant ): array => array(
			'id'              => $id,
			'meeting_week_id' => $week_id,
			'role'            => $role,
			'participant_id'  => $participant,
			'first_name'      => 'Name',
			'last_name'       => $participant,
		);
		$service = static fn( string $id, string $kind, string $date, int $group, ?string $participant ): array => array(
			'id'                        => $id,
			'kind'                      => $kind,
			'slot_key'                  => gmdate( Service_Schedule::FIRST_WEEK_AFTERNOON_LEAD === $kind ? 'Y-m' : 'o-\\WW', (int) strtotime( $date . ' 00:00:00 UTC' ) ),
			'assignment_date'           => $date,
			'group_id'                  => $group,
			'participant_id'            => $participant,
			'row_version'               => 2,
			'group_label'               => 'Group ' . $group,
			'group_active'              => 1,
			'group_deleted_at'          => null,
			'participant_group_id'      => null === $participant ? null : $group,
			'first_name'                => null === $participant ? null : 'Name',
			'last_name'                 => $participant,
			'participant_active'        => null === $participant ? null : 1,
			'is_elder'                  => 0,
			'is_ministerial_servant'    => 0,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => null,
			'private_payload_encrypted' => null,
		);
		$talk = static fn( string $id, string $date, string $status, ?string $speaker, ?string $chairman, ?string $reader ): array => array(
			'id'                               => $id,
			'date'                             => $date,
			'talk_number'                      => 12,
			'title'                            => 'Talk ' . $id,
			'speaker_name'                     => '',
			'speaker_payload_encrypted'        => null,
			'is_local'                         => null === $speaker ? 0 : 1,
			'speaker_participant_id'           => $speaker,
			'linked_speaker_first_name'        => null === $speaker ? null : 'Name',
			'linked_speaker_last_name'         => $speaker,
			'chairman_participant_id'          => $chairman,
			'chairman_first_name'              => null === $chairman ? null : 'Name',
			'chairman_last_name'               => $chairman,
			'watchtower_reader_participant_id' => $reader,
			'watchtower_reader_first_name'     => null === $reader ? null : 'Name',
			'watchtower_reader_last_name'      => $reader,
			'song_number'                      => 45,
			'status'                           => $status,
			'row_version'                      => 3,
		);

		$db           = new MobileReadSafetyWpdb();
		$db->weekRows = array(
			$week( 'week-weekend-only', 'JANUARY 7-13', 1 ),
			$week( 'week-cancelled', 'JANUARY 14-20', 1 ),
			$week( 'week-circuit', 'JANUARY 21-27', 1 ),
			$week( 'week-normal', 'FEBRUARY 4-10', 2 ),
			// Outside the range.
			$week( 'week-later', 'MARCH 4-10', 3 ),
		);
		$db->eventRows = array(
			array(
				'id'                    => 'event-assembly',
				'type'                  => 'assembly',
				'label'                 => 'Circuit assembly',
				'start_date'            => '2030-01-19',
				'end_date'              => '2030-01-19',
				'circuit_overseer_name' => null,
				'service_talk_title'    => null,
				'closing_song_number'   => null,
			),
			array(
				'id'                    => 'event-visit',
				'type'                  => 'circuit-visit',
				'label'                 => 'Circuit overseer visit',
				'start_date'            => '2030-01-22',
				'end_date'              => '2030-01-27',
				'circuit_overseer_name' => 'Morgan Example',
				'service_talk_title'    => 'Remain Awake',
				'closing_song_number'   => 120,
			),
		);
		$db->partRows  = array(
			$part( 'week-weekend-only', 'w1-talk', 1, 'Out-of-range midweek talk', 'talk', 'treasures' ),
			$part( 'week-cancelled', 'w2-talk', 1, 'Talk in a cancelled week', 'talk', 'treasures' ),
			$part( 'week-cancelled', 'w2-reading', 3, 'Bible Reading', 'bibleReading', 'treasures' ),
			$part( 'week-circuit', 'cv-chairman', 1, 'Chairman', 'chairman', 'treasures' ),
			$part( 'week-circuit', 'cv-opening', 2, 'Opening Comments', 'openingComments', 'treasures' ),
			$part( 'week-circuit', 'cv-student', 5, 'Starting a Conversation', 'conversation', 'ministry' ),
			$part( 'week-circuit', 'cv-needs', 11, 'Local Needs', 'localNeeds' ),
			$part( 'week-circuit', 'cv-cbs', 12, 'Congregation Bible Study', 'cbs' ),
			$part( 'week-circuit', 'cv-middle-song', 13, 'Song 90', 'song' ),
			$part( 'week-circuit', 'cv-concluding', 14, 'Stored Concluding Comments', 'concludingComments' ),
			$part( 'week-circuit', 'cv-closing-song', 15, 'Song 56 and Prayer', 'song' ),
			$part( 'week-circuit', 'cv-prayer', 16, 'Closing Prayer', 'prayer' ),
			$part( 'week-normal', 'w4-chairman', 1, 'Chairman', 'chairman', 'treasures' ),
			$part( 'week-normal', 'w4-opening', 2, 'Opening Comments', 'openingComments', 'treasures' ),
			$part( 'week-normal', 'w4-student', 5, 'Starting a Conversation', 'conversation', 'ministry' ),
			$part( 'week-normal', 'w4-needs', 9, 'Local Needs', 'localNeeds' ),
			$part( 'week-normal', 'w4-middle-song', 10, 'Song 90', 'song' ),
			$part( 'week-normal', 'w4-cbs', 12, 'Congregation Bible Study', 'cbs' ),
			$part( 'week-later', 'w5-talk', 1, 'Talk after the range', 'talk', 'treasures' ),
		);
		$db->assignmentRows = array(
			$own( 'w1-a1', 'w1-talk', 'participant-1', 'speaker' ),
			$own( 'w2-a1', 'w2-talk', 'participant-1', 'speaker' ),
			$own( 'w2-a2', 'w2-reading', 'participant-2', 'student' ),
			$own( 'cv-a1', 'cv-chairman', 'participant-1', 'chairman' ),
			$own( 'cv-a2', 'cv-opening', 'participant-1', 'chairman' ),
			$own( 'cv-a3', 'cv-student', 'participant-2', 'student' ),
			$own( 'cv-a4', 'cv-student', 'participant-3', 'assistant' ),
			$own( 'cv-a5', 'cv-needs', 'participant-2', 'speaker' ),
			$own( 'cv-a6', 'cv-cbs', 'participant-1', 'conductor' ),
			$own( 'cv-a7', 'cv-cbs', 'participant-2', 'reader' ),
			$own( 'cv-a8', 'cv-concluding', 'participant-1', 'chairman' ),
			$own( 'cv-a9', 'cv-prayer', 'participant-1', 'prayer' ),
			$own( 'w4-a1', 'w4-chairman', 'participant-2', 'chairman' ),
			$own( 'w4-a2', 'w4-opening', 'participant-2', 'chairman' ),
			$own( 'w4-a3', 'w4-student', 'participant-1', 'assistant' ),
			$own( 'w4-a4', 'w4-student', 'participant-3', 'student' ),
			$own( 'w4-a5', 'w4-needs', 'participant-1', 'speaker' ),
			$own( 'w4-a6', 'w4-cbs', 'participant-1', 'reader' ),
			$own( 'w4-a7', 'w4-cbs', 'participant-2', 'conductor' ),
			$own( 'w5-a1', 'w5-talk', 'participant-1', 'speaker' ),
		);
		$db->supportRows    = array(
			$duty( 's1', 'week-weekend-only', 'platform', 'participant-1' ),
			$duty( 's2', 'week-weekend-only', 'hallAttendant', 'participant-2' ),
			$duty( 's3', 'week-cancelled', 'platform', 'participant-2' ),
			$duty( 's4', 'week-cancelled', 'hallAttendant', 'participant-1' ),
			$duty( 's5', 'week-circuit', 'platform', 'participant-1' ),
			$duty( 's6', 'week-circuit', 'a-role-since-removed', 'participant-1' ),
			$duty( 's7', 'week-normal', 'platform', 'participant-3' ),
			$duty( 's8', 'week-normal', 'hallAttendant', 'participant-2' ),
			$duty( 's9', 'week-later', 'platform', 'participant-1' ),
		);
		$db->serviceRows    = array(
			$service( 'sv-before', Service_Schedule::WEEKDAY_GROUP_LEAD, '2030-01-09', 1, 'participant-1' ),
			$service( 'sv-own', Service_Schedule::WEEKDAY_GROUP_LEAD, '2030-01-16', 1, 'participant-1' ),
			$service( 'sv-other', Service_Schedule::WEEKDAY_GROUP_LEAD, '2030-01-17', 1, 'participant-2' ),
			$service( 'sv-cart-own-group', Service_Schedule::CART_GROUP, '2030-01-19', 1, null ),
			$service( 'sv-cart-other-group', Service_Schedule::CART_GROUP, '2030-01-26', 2, null ),
			$service( 'sv-other-group-own', Service_Schedule::FIRST_WEEK_AFTERNOON_LEAD, '2030-02-02', 2, 'participant-1' ),
			$service( 'sv-after', Service_Schedule::CART_GROUP, '2030-03-02', 1, null ),
		);
		$db->publicTalkRows = array(
			$talk( 'talk-before', '2030-01-06', 'planned', 'participant-1', 'participant-1', 'participant-1' ),
			$talk( 'talk-cancelled', '2030-01-13', 'cancelled', null, 'participant-1', 'participant-2' ),
			$talk( 'talk-next', '2030-01-20', 'planned', 'participant-2', 'participant-3', 'participant-1' ),
			$talk( 'talk-own-twice', '2030-01-27', 'planned', 'participant-1', 'participant-2', 'participant-1' ),
			$talk( 'talk-others', '2030-02-03', 'planned', null, 'participant-3', 'participant-2' ),
			$talk( 'talk-after', '2030-03-03', 'planned', 'participant-1', null, null ),
		);
		return $db;
	}

	/**
	 * What GET /assignments returned before plugin 0.1.260: the whole
	 * congregation's GET /schedule, with other publishers' rows dropped in PHP.
	 * Kept here, word for word, as the reference the scoped reads must equal.
	 *
	 * @return array<string,mixed>
	 */
	private function selfAssignmentsFromSchedule( string $participant_id, int $group_id, string $from, string $to ): array {
		$call = static function ( string $method, mixed ...$args ): mixed {
			return ( new ReflectionMethod( Mobile::class, $method ) )->invoke( null, ...$args );
		};
		$schedule         = Mobile::schedule( $from, $to );
		$range_from       = (string) $schedule['from'];
		$range_to         = (string) $schedule['to'];
		$out              = array();
		$overview_meeting = array();
		$support          = array();
		foreach ( $schedule['weeks'] as $week ) {
			if ( $call( 'date_in_range', (string) $week['meetingDate'], $range_from, $range_to ) ) {
				foreach ( $week['parts'] as $part ) {
					foreach ( $part['assignments'] as $assignment ) {
						if ( $participant_id === $assignment['participantId'] ) {
							$self_assignment = array(
								'weekId'             => $week['id'],
								'weekDate'           => $week['weekDate'],
								'nominalMeetingDate' => $week['nominalMeetingDate'],
								'meetingDate'        => $week['meetingDate'],
								'cancelled'          => $week['cancelled'],
								'circuitVisit'       => $week['circuitVisit'],
								'rescheduled'        => $week['rescheduled'],
								'partId'             => $part['id'],
								'section'            => $part['section'],
								'partNumber'         => $part['partNumber'],
								'title'              => $part['title'],
								'role'               => $assignment['role'],
								'roleLabel'          => $call( 'assignment_role_label', (string) $assignment['role'] ),
								'classroom'          => $assignment['classroom'],
								'classroomLabel'     => \CLM\OverseerSuite\Domain\Schedule::classroom_label( (string) $assignment['classroom'] ),
								'assignmentId'       => $assignment['id'],
							);
							$out[]           = $self_assignment;
							$is_derived_role = 'chairman' === (string) $assignment['role']
								&& in_array( (string) $part['partType'], array( 'openingComments', 'concludingComments' ), true );
							if ( ! $is_derived_role ) {
								$overview_meeting[] = $self_assignment;
							}
						}
					}
				}
			}
			foreach ( $week['supportAssignments'] as $assignment ) {
				if (
					$participant_id !== $assignment['participantId']
					|| ! $call( 'support_assignment_in_range', $week, $assignment, $range_from, $range_to )
				) {
					continue;
				}
				$support[] = array(
					'assignmentId'       => $assignment['id'],
					'weekId'             => $week['id'],
					'weekDate'           => $week['weekDate'],
					'nominalMeetingDate' => $week['nominalMeetingDate'],
					'meetingDate'        => $week['meetingDate'],
					'weekendDate'        => $week['weekendDate'],
					'sundayDate'         => $week['sundayDate'],
					'cancelled'          => $week['cancelled'],
					'midweekCancelled'   => $week['midweekCancelled'],
					'weekendCancelled'   => $week['weekendCancelled'],
					'circuitVisit'       => $week['circuitVisit'],
					'rescheduled'        => $week['rescheduled'],
					'role'               => $assignment['role'],
					'roleLabel'          => $assignment['roleLabel'],
					'meetingScope'       => $assignment['meetingScope'],
				);
			}
		}
		$service        = array_values(
			array_filter(
				$schedule['serviceAssignments'],
				static fn( array $assignment ): bool => ( $assignment['participantId'] ?? null ) === $participant_id
					|| ( Service_Schedule::CART_GROUP === ( $assignment['kind'] ?? '' ) && (int) ( $assignment['groupId'] ?? 0 ) === $group_id )
			)
		);
		$talks          = array();
		$overview_talks = array();
		// The circuit overseer speaks on the weekend of his visit, so the speaker's part is cancelled.
		$visits = \CLM\OverseerSuite\Domain\Weekend_Meetings::visits( \CLM\OverseerSuite\Domain\Weekend_Meetings::dates_between( $range_from, $range_to ) );
		// Since a cancelled weekend's talk is left out of the publishers' schedule, his own come from the same reader.
		foreach ( $call( 'public_talk_schedule', $range_from, $range_to, false, $participant_id ) as $talk ) {
			$role = match ( $participant_id ) {
				(string) ( $talk['speakerParticipantId'] ?? '' ) => 'speaker',
				(string) ( $talk['chairmanParticipantId'] ?? '' ) => 'chairman',
				(string) ( $talk['watchtowerReaderParticipantId'] ?? '' ) => 'watchtower_reader',
				default => null,
			};
			if ( null !== $role ) {
				$talks[] = array(
					'talkId'     => $talk['id'],
					'date'       => $talk['date'],
					'talkNumber' => 'speaker' !== $role && isset( $visits[ $talk['date'] ] ) ? null : $talk['talkNumber'],
					'title'      => 'speaker' !== $role && isset( $visits[ $talk['date'] ] ) ? (string) $visits[ $talk['date'] ]['publicTalkTitle'] : $talk['title'],
					'status'     => 'speaker' === $role && isset( $visits[ $talk['date'] ] ) ? 'cancelled' : $talk['status'],
					'role'       => $role,
					'roleLabel'  => $call( 'public_talk_role_label', $role ),
				);
			}
			foreach (
				array(
					'speaker'           => 'speakerParticipantId',
					'chairman'          => 'chairmanParticipantId',
					'watchtower_reader' => 'watchtowerReaderParticipantId',
				) as $talk_role => $participant_field
			) {
				if ( (string) ( $talk[ $participant_field ] ?? '' ) !== $participant_id ) {
					continue;
				}
				$overview_talks[] = array(
					'talkId'     => $talk['id'],
					'date'       => $talk['date'],
					'talkNumber' => 'speaker' !== $talk_role && isset( $visits[ $talk['date'] ] ) ? null : $talk['talkNumber'],
					'title'      => 'speaker' !== $talk_role && isset( $visits[ $talk['date'] ] ) ? (string) $visits[ $talk['date'] ]['publicTalkTitle'] : $talk['title'],
					'status'     => 'speaker' === $talk_role && isset( $visits[ $talk['date'] ] ) ? 'cancelled' : $talk['status'],
					'role'       => $talk_role,
					'roleLabel'  => $call( 'public_talk_role_label', $talk_role ),
				);
			}
		}
		$away_talks = $call( 'own_away_public_talks', $participant_id, $range_from, $range_to );
		$overview   = $call( 'self_assignment_overview', $range_from, $range_to, $schedule['terminology'], $overview_meeting, $support, $service, $overview_talks, $away_talks );
		return array(
			'contractVersion'       => $schedule['contractVersion'],
			'from'                  => $schedule['from'],
			'to'                    => $schedule['to'],
			'terminology'           => $schedule['terminology'],
			'supportRoles'          => $schedule['supportRoles'],
			'serviceKinds'          => $schedule['serviceKinds'],
			'assignments'           => $out,
			'supportAssignments'    => $support,
			'serviceAssignments'    => $service,
			'publicTalkAssignments' => $talks,
			'awayTalkAssignments'   => $away_talks,
			'overview'              => $overview,
			'nextPublicTalk'        => $call( 'next_public_talk', $schedule['publicTalks'], (string) $schedule['today'] ),
		);
	}

	/**
	 * Run one GET /assignments test as a publisher's phone on the parity
	 * congregation, on a fixed day, and put everything back afterwards.
	 *
	 * @param callable(MobileReadSafetyWpdb):void $test
	 */
	private function withSelfAssignmentsParityDb( string $participant_id, callable $test ): void {
		$device_property   = new ReflectionProperty( Mobile::class, 'device' );
		$previous_device   = $device_property->getValue();
		$previous_wpdb     = $GLOBALS['wpdb'];
		$previous_profile  = $GLOBALS['clm_test_congregation_profile'];
		$previous_timezone = $GLOBALS['clm_test_timezone'];
		$previous_now      = $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_timezone']             = 'UTC';
		$GLOBALS['clm_test_now']                  = '2030-01-12 08:00:00';
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay'      => 'thursday',
			'weekendMeetingDay'      => 'sunday',
			'circuitVisitMeetingDay' => 'tuesday',
			'supportRoles'           => Congregation_Profile::defaults()['supportRoles'],
		);
		Congregation_Profile::reset();
		Support_Digests::reset_operational_week_cache();
		$db = $this->selfAssignmentsParityDb();
		$device_property->setValue(
			null,
			array(
				'id'             => 'device-parity',
				'participant_id' => $participant_id,
				'mode'           => 'participant',
				'scopes'         => 'schedule:read assignments:self session:self',
			)
		);
		$GLOBALS['wpdb'] = $db;
		try {
			$test( $db );
		} finally {
			$device_property->setValue( null, $previous_device );
			$GLOBALS['wpdb']                          = $previous_wpdb;
			$GLOBALS['clm_test_congregation_profile'] = $previous_profile;
			$GLOBALS['clm_test_timezone']             = $previous_timezone;
			$GLOBALS['clm_test_now']                  = $previous_now;
			Congregation_Profile::reset();
			Support_Digests::reset_operational_week_cache();
		}
	}

	/**
	 * The answer older Android apps read (no compact=1) must stay exactly what
	 * it was when it was cut out of the whole congregation's schedule: same
	 * rows, same order, same value types, same Overview revision.
	 */
	public function test_self_assignments_default_payload_equals_the_one_cut_from_the_whole_schedule(): void {
		$json = static fn( mixed $value ): string => (string) wp_json_encode( $value, JSON_THROW_ON_ERROR );
		foreach ( array( 'participant-1', 'participant-2', 'participant-3', 'participant-without-anything' ) as $participant_id ) {
			foreach ( array( array( '2030-01-11', '2030-02-10' ), array( '2030-01-08', '2030-01-22' ), array( '2030-01-23', '2030-01-27' ), array( '2029-12-01', '2029-12-31' ) ) as [$from, $to] ) {
				$this->withSelfAssignmentsParityDb(
					$participant_id,
					function () use ( $participant_id, $from, $to, $json ): void {
						$expected = $this->selfAssignmentsFromSchedule( $participant_id, 1, $from, $to );
						$actual   = Mobile::self_assignments( $from, $to );
						$label    = "$participant_id, $from to $to";
						self::assertSame( array_keys( $expected ), array_slice( array_keys( $actual ), 0, count( $expected ) ), $label );
						foreach ( $expected as $key => $value ) {
							self::assertSame( $json( $value ), $json( $actual[ $key ] ), "$key for $label" );
						}
					}
				);
			}
		}

		// The fixture really exercises each case, so the comparison is not of two empty lists.
		$this->withSelfAssignmentsParityDb(
			'participant-1',
			function (): void {
				$result = Mobile::self_assignments( '2030-01-11', '2030-02-10' );
				self::assertSame(
					// Not the weekend-only week's talk; the cancelled week's; the circuit week without
					// its Bible study, Concluding Comments moved to the study's number; the ordinary week.
					array( 'w2-a1', 'cv-a1', 'cv-a2', 'cv-a8', 'cv-a9', 'w4-a3', 'w4-a5', 'w4-a6' ),
					array_column( $result['assignments'], 'assignmentId' )
				);
				$concluding = $result['assignments'][3];
				self::assertSame( array( 12, 'Concluding Comments', 'living', true, true ), array( $concluding['partNumber'], $concluding['title'], $concluding['section'], $concluding['circuitVisit'], $concluding['rescheduled'] ) );
				self::assertSame( '2030-01-22', $concluding['meetingDate'] );
				self::assertSame( 'living', $result['assignments'][4]['section'] );
				self::assertTrue( $result['assignments'][0]['cancelled'] );
				self::assertSame( array( 's1', 's4', 's5', 's6' ), array_column( $result['supportAssignments'], 'assignmentId' ) );
				self::assertSame( array( 'sv-own', 'sv-cart-own-group', 'sv-other-group-own' ), array_column( $result['serviceAssignments'], 'id' ) );
				self::assertSame( array( 'talk-cancelled', 'talk-next', 'talk-own-twice' ), array_column( $result['publicTalkAssignments'], 'talkId' ) );
				// The talk of 20 January falls away with that week's assembly.
				self::assertSame( 'talk-own-twice', $result['nextPublicTalk']['id'] );
				// Everyone sees the congregation's next talk and its speaker's name.
				$encoded = (string) wp_json_encode( array_diff_key( $result, array( 'nextPublicTalk' => true ) ) );
				foreach ( array( 'participant-2', 'participant-3', 'w2-a2', 'cv-a3', 'cv-a7', 'w4-a1', 's2', 's3', 's8', 'sv-other"', 'sv-cart-other-group', 'talk-others' ) as $not_his ) {
					self::assertStringNotContainsString( $not_his, $encoded, "$not_his belongs to another publisher or group." );
				}
			}
		);
	}

	/**
	 * A talk whose weekend meeting an event cancels: older apps too stop
	 * showing it as going ahead, and whoever manages the talks still finds it.
	 */
	public function test_a_talk_on_a_cancelled_weekend_does_not_take_place(): void {
		$event = array(
			'id'                    => 'event-repairs',
			'type'                  => 'other',
			'label'                 => 'Hall floor repairs',
			'start_date'            => '2030-02-05',
			'end_date'              => '2030-02-05',
			'circuit_overseer_name' => null,
			'service_talk_title'    => null,
			'closing_song_number'   => null,
			'cancels_midweek'       => '0',
			'cancels_weekend'       => '1',
		);
		$this->withSelfAssignmentsParityDb(
			'participant-1',
			function ( MobileReadSafetyWpdb $db ) use ( $event ): void {
				$db->publicTalkRows[] = array( 'id' => 'talk-repairs', 'date' => '2030-02-10' ) + $db->publicTalkRows[3];
				$db->publicTalkRows[] = array( 'id' => 'talk-weekday', 'date' => '2030-02-08' ) + $db->publicTalkRows[3];
				$status               = static function () use ( $db ): array {
					Support_Digests::reset_operational_week_cache();
					$items = Mobile::self_assignments( '2030-02-01', '2030-02-28' )['overview']['items'];
					$items = array_column( array_filter( $items, static fn( array $item ): bool => 'public_talk' === $item['type'] ), 'status', 'id' );
					ksort( $items );
					return array( $items, array_column( Mobile::schedule( '2030-02-01', '2030-02-28' )['publicTalks'], 'id' ) );
				};
				$held                 = array(
					array(
						'talk:talk-repairs:speaker'           => 'active',
						'talk:talk-repairs:watchtower_reader' => 'active',
						'talk:talk-weekday:speaker'           => 'active',
						'talk:talk-weekday:watchtower_reader' => 'active',
					),
					array( 'talk-others', 'talk-weekday', 'talk-repairs' ),
				);
				$cancelled            = array(
					array(
						'talk:talk-repairs:speaker'           => 'cancelled',
						'talk:talk-repairs:watchtower_reader' => 'cancelled',
					) + $held[0],
					array( 'talk-others', 'talk-weekday' ),
				);
				$sorted               = static fn( array $answer ): array => array( $answer[0], ( static function ( array $ids ): array {
					sort( $ids );
					return $ids;
				} )( $answer[1] ) );
				self::assertSame( $sorted( $held ), $sorted( $status() ) );
				$visits        = $db->eventRows;
				$db->eventRows = array( $event );
				self::assertSame( $sorted( $cancelled ), $sorted( $status() ) );
				// An assembly saved before events could choose cancels the whole week.
				$db->eventRows = array( array( 'type' => 'assembly', 'cancels_midweek' => null, 'cancels_weekend' => null ) + $event );
				self::assertSame( $sorted( $cancelled ), $sorted( $status() ) );
				$db->eventRows = array( array( 'cancels_midweek' => '1', 'cancels_weekend' => '0' ) + $event );
				self::assertSame( $sorted( $held ), $sorted( $status() ) );

				// The assembly of 19 January cancels the next talk, so the one after it is next.
				$db->eventRows = $visits;
				Support_Digests::reset_operational_week_cache();
				self::assertSame( 'talk-own-twice', Mobile::self_assignments( '2030-01-12', '2030-02-10' )['nextPublicTalk']['id'] );

				// Whoever manages the talks still gets it, as planned and marked.
				$talks = new ReflectionMethod( Mobile::class, 'public_talk_schedule' );
				$found = array_column( $talks->invoke( null, '2030-01-20', '2030-01-27', true ), null, 'id' );
				self::assertSame( array( 'planned', true ), array( $found['talk-next']['status'], $found['talk-next']['weekendCancelled'] ) );
				self::assertSame( array( 'planned', false ), array( $found['talk-own-twice']['status'], $found['talk-own-twice']['weekendCancelled'] ) );
			}
		);
	}

	/** With one meeting cancelled, a duty of both meetings is listed at the held one only; with both cancelled, both lines say so. */
	public function test_the_overview_lists_a_duty_only_at_the_held_meeting(): void {
		$this->withSelfAssignmentsParityDb(
			'participant-1',
			function ( MobileReadSafetyWpdb $db ): void {
				$lines = static function ( ?string $midweek, ?string $weekend ) use ( $db ): array {
					$db->eventRows = array( array( 'cancels_midweek' => $midweek, 'cancels_weekend' => $weekend ) + $db->eventRows[0] );
					Support_Digests::reset_operational_week_cache();
					$items = Mobile::self_assignments( '2030-01-14', '2030-01-20' )['overview']['items'];
					return array_column( array_filter( $items, static fn( array $item ): bool => 'support' === $item['type'] ), 'status', 'id' );
				};
				self::assertSame( array( 'support:s4:weekend' => 'active' ), $lines( '1', '0' ) );
				self::assertSame( array( 'support:s4:midweek' => 'active' ), $lines( '0', '1' ) );
				self::assertSame( array( 'support:s4:midweek' => 'cancelled', 'support:s4:weekend' => 'cancelled' ), $lines( null, null ) );
				self::assertSame( array( 'support:s4:midweek' => 'active', 'support:s4:weekend' => 'active' ), $lines( '0', '0' ) );
			}
		);
	}

	/** The counselor is stored on the chairman part, but is not the chairman. */
	public function test_a_counselors_own_assignment_is_named_after_the_role(): void {
		$this->withSelfAssignmentsParityDb(
			'participant-3',
			function ( MobileReadSafetyWpdb $db ): void {
				$db->classroomCount   = 2;
				$db->assignmentRows[] = array(
					'id'              => 'w4-counselor',
					'meeting_part_id' => 'w4-chairman',
					'participant_id'  => 'participant-3',
					'role'            => 'counselor',
					'classroom'       => 'aux_1',
					'created_at'      => '2030-01-01 00:00:00',
					'first_name'      => 'Name',
					'last_name'       => 'participant-3',
				);
				$answer = Mobile::self_assignments( '2030-01-11', '2030-02-10' );
				$own    = array_column( $answer['assignments'], null, 'assignmentId' )['w4-counselor'];
				$card   = array_column( $answer['overview']['items'], null, 'id' )['meeting:w4-counselor'];
				foreach ( array( $own, $card ) as $item ) {
					self::assertSame(
						array( 'Auxiliary Classroom Counselor', 'counselor', 'Auxiliary Classroom Counselor' ),
						array( $item['title'], $item['role'], $item['roleLabel'] )
					);
				}
				self::assertStringEndsWith( ' · Auxiliary classroom 1', $card['contextLabel'] );
			}
		);
		$this->withSelfAssignmentsParityDb(
			'participant-2',
			function (): void {
				$answer = Mobile::self_assignments( '2030-01-11', '2030-02-10' );
				self::assertSame( 'Chairman', array_column( $answer['assignments'], 'title', 'assignmentId' )['w4-a1'] );
			}
		);
	}

	/**
	 * A circuit-visit week whose stored parts the projection cannot use stops
	 * GET /assignments for every phone, as it stops GET /schedule: also for a
	 * publisher with no part that week, and when only the weekend is in range.
	 */
	public function test_self_assignments_fails_for_everyone_on_an_unusable_circuit_visit_week(): void {
		foreach ( array( 'participant-1', 'participant-3', 'participant-without-anything' ) as $participant_id ) {
			foreach ( array( array( '2030-01-11', '2030-02-10' ), array( '2030-01-24', '2030-01-27' ) ) as [$from, $to] ) {
				$this->withSelfAssignmentsParityDb(
					$participant_id,
					static function ( MobileReadSafetyWpdb $db ) use ( $from, $to ): void {
						// An old template with no song-and-prayer row after Concluding Comments.
						$db->partRows = array_values( array_filter( $db->partRows, static fn( array $part ): bool => 'cv-closing-song' !== $part['id'] ) );
						foreach ( array( 'schedule', 'self_assignments' ) as $read ) {
							try {
								Mobile::$read( $from, $to );
								self::fail( "$read answered for a circuit-visit week it cannot project." );
							} catch ( RuntimeException $error ) {
								self::assertSame( 'The circuit-visit program requires exactly one song-and-prayer row after Concluding Comments.', $error->getMessage() );
							}
						}
						// A range without that week is not affected.
						self::assertSame( '2030-02-10', Mobile::self_assignments( '2030-02-01', '2030-02-10' )['to'] );
					}
				);
			}
		}
	}

	/**
	 * Weeks are read by stored year, as GET /schedule reads them: a week's
	 * stored month can be far from the dates on its label (rows carried over
	 * from the old database), and such a week must not drop out of the Overview.
	 */
	public function test_self_assignments_finds_a_week_stored_under_another_month(): void {
		$this->withSelfAssignmentsParityDb(
			'participant-1',
			function ( MobileReadSafetyWpdb $db ): void {
				// "MARCH 4-10" filed under January; and the same label a year on, which the read leaves out.
				$db->weekRows[4]['month'] = 1;
				$db->weekRows[]           = array(
					'id'        => 'week-far-year',
					'week_date' => 'MARCH 4-10',
					'month'     => 3,
					'year'      => 2032,
				);
				$result = Mobile::self_assignments( '2030-03-01', '2030-03-31' );
				self::assertSame( array( 'w5-a1' ), array_column( $result['assignments'], 'assignmentId' ) );
				self::assertSame( '2030-03-07', $result['assignments'][0]['meetingDate'] );
				self::assertSame( array( 's9' ), array_column( $result['supportAssignments'], 'assignmentId' ) );
				self::assertSame(
					wp_json_encode( $this->selfAssignmentsFromSchedule( 'participant-1', 1, '2030-03-01', '2030-03-31' )['overview'] ),
					wp_json_encode( $result['overview'] )
				);
			}
		);
	}

	public function test_app_version_header_updates_in_single_activity_write_and_ignores_invalid_values(): void {
		$permission = Mobile::permission('schedule:read');
		$this->protocolDb->device['app_version'] = '0.87.2';
		$this->protocolDb->deviceUpdates         = array();

		// Valid new version updates app_version inside the same last_seen_at write.
		$withNew = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_appver_0000000001');
		$withNew->set_header('x-clm-app-version', '0.88.0');
		self::assertTrue($permission($withNew));
		self::assertCount(1, $this->protocolDb->deviceUpdates);
		self::assertSame('0.88.0', $this->protocolDb->deviceUpdates[0]['app_version']);
		self::assertArrayHasKey('last_seen_at', $this->protocolDb->deviceUpdates[0]);
		self::assertSame('0.88.0', $this->protocolDb->device['app_version']);
		$authenticatedDevice = (new ReflectionProperty(Mobile::class, 'device'))->getValue();
		self::assertIsArray($authenticatedDevice);
		self::assertSame('0.88.0', $authenticatedDevice['app_version']);

		// Same version adds no app_version key to the write.
		$withSame = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_appver_0000000002');
		$withSame->set_header('x-clm-app-version', '0.88.0');
		self::assertTrue($permission($withSame));
		self::assertCount(2, $this->protocolDb->deviceUpdates);
		self::assertArrayNotHasKey('app_version', $this->protocolDb->deviceUpdates[1]);

		// Missing header still passes signature check and leaves app_version untouched.
		$withoutHeader = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, 'nonce_appver_0000000003');
		self::assertTrue($permission($withoutHeader));
		self::assertCount(3, $this->protocolDb->deviceUpdates);
		self::assertArrayNotHasKey('app_version', $this->protocolDb->deviceUpdates[2]);
		self::assertSame('0.88.0', $this->protocolDb->device['app_version']);

		// Too-long and malformed headers are ignored without refusing the request.
		$invalidValues = array(
			'12345.0.0',
			str_repeat('1', 41),
			'<b>',
			'1',
			'1.2.3.4.5',
			"0.89.0\n",
			'0.89.0 ',
		);
		foreach ($invalidValues as $index => $badValue) {
			$request = $this->signedRequest('GET', '/clm-mobile/v1/schedule', $this->accessToken, sprintf('nonce_appver_bad_%06d', $index));
			$request->set_header('x-clm-app-version', $badValue);
			self::assertTrue($permission($request), 'Invalid X-CLM-App-Version must not fail authentication: ' . json_encode($badValue));
			$lastUpdate = $this->protocolDb->deviceUpdates[ array_key_last($this->protocolDb->deviceUpdates) ];
			self::assertArrayNotHasKey('app_version', $lastUpdate, 'Invalid X-CLM-App-Version must not be written: ' . json_encode($badValue));
			self::assertSame('0.88.0', $this->protocolDb->device['app_version']);
		}
	}

	public function test_app_version_label_covers_all_states_for_both_platforms(): void {
		self::assertSame('0.88.0', Mobile::app_version_label('android', '0.88.0'));
		self::assertSame('0.89.1', Mobile::app_version_label('android', '0.89.1'));
		self::assertSame('Older than 0.88.0', Mobile::app_version_label('android', '0.87.2'));
		self::assertSame('Unknown', Mobile::app_version_label('android', ''));
		self::assertSame('Unknown', Mobile::app_version_label('android', 'unknown'));
		self::assertSame('Unknown', Mobile::app_version_label('android', "0.88.0\n"));

		self::assertSame('0.1.319', Mobile::app_version_label('web', '0.1.319'));
		self::assertSame('0.1.320', Mobile::app_version_label('web', '0.1.320'));
		self::assertSame('Not opened since the last update', Mobile::app_version_label('web', '0.1.318'));
		self::assertSame('Unknown', Mobile::app_version_label('web', ''));
		self::assertSame('Unknown', Mobile::app_version_label('web', '1'));
		self::assertSame('Unknown', Mobile::app_version_label('web', '<b>'));

		self::assertSame('Unknown', Mobile::app_version_label('ios', '1.0.0'));
	}

	/** Build and optionally sign one complete mobile request. */
	private function signedRequest(
		string $method,
		string $route,
		string $token,
		string $nonce,
		bool $validSignature = true,
		?int $requestTimestamp = null
	): WP_REST_Request {
		$timestamp = (string) ($requestTimestamp ?? time());
		$canonical = Mobile::canonical_request($method, $route, array(), '', $timestamp, $nonce, $token);
		$signature = '';
		if ($validSignature) {
			self::assertTrue(openssl_sign($canonical, $signature, $this->privateKey, OPENSSL_ALGO_SHA256));
		} else {
			$signature = str_repeat("\x00", 64);
		}
		$request = new WP_REST_Request($method, $route);
		$request->set_header('authorization', 'Bearer ' . $token);
		$request->set_header('x-clm-device-id', (string) $this->protocolDb->device['id']);
		$request->set_header('x-clm-timestamp', $timestamp);
		$request->set_header('x-clm-nonce', $nonce);
		$request->set_header('x-clm-signature', rtrim(strtr(base64_encode($signature), '+/', '-_'), '='));
		return $request;
	}
}
