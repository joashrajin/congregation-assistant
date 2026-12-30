<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Audit;
use CLM\OverseerSuite\CLI;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Jobs;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Plugin;
use CLM\OverseerSuite\Sensitive_Access;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class InstallerBootstrapWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public int $insert_id = 1;
	public string $databaseName = 'clm_test';
	public bool $usePersistedSchemaVersion = false;
	public ?string $persistedSchemaVersion = null;
	public bool $usePersistedPurgeOption = false;
	public mixed $persistedPurgeOption = null;
	public bool $persistedOptionReadError = false;
	public ?string $preparedOptionName = null;
	/** @var list<mixed> */
	public array $countResults = array();
	public bool $deriveOpenAssignmentCount = false;
	public ?int $openAssignmentGroupId = null;
	public bool $openAssignmentGroupIsActive = true;
	/** @var list<int>|null setup_placeholder values for predicate-focused tests. */
	public ?array $groupPlaceholderFlags = null;
	public int $scopeHistoryCount = 0;
	public mixed $activationActor = null;
	public mixed $schemaLockResult = '1';
	public mixed $schemaReleaseResult = '1';
	public bool $failActivationAudit = false;
	public int $activationAuditAttempts = 0;
	public int $activationFailureAuditAttempts = 0;
	/** @var array<string,int> */
	public array $activationAuditSchedule = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $preparedCalls = array();
	/** @var list<string> */
	public array $lockNames = array();

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedCalls[] = array('query' => $query, 'args' => $args);
		if (str_contains($query, 'GET_LOCK(') && isset($args[0]) && is_string($args[0])) {
			$this->lockNames[] = $args[0];
		}
		if (str_contains($query, 'SELECT option_value FROM') && isset($args[1]) && is_string($args[1])) {
			$this->preparedOptionName = $args[1];
		}
		return $query;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if (str_contains($query, 'SELECT DATABASE()')) {
			return $this->databaseName;
		}
		if (str_contains($query, 'GET_LOCK(')) {
			return $this->schemaLockResult;
		}
		if (str_contains($query, 'RELEASE_LOCK(')) {
			return $this->schemaReleaseResult;
		}
		if (str_contains($query, 'SELECT option_value FROM') && str_contains($query, 'option_name =')) {
			if (Installer::PURGE_OPTION === $this->preparedOptionName) {
				if ($this->persistedOptionReadError) {
					$this->last_error = 'forced durable option read failure';
				}
				return $this->usePersistedPurgeOption
					? $this->persistedPurgeOption
					: ($GLOBALS['clm_test_options'][Installer::PURGE_OPTION] ?? null);
			}
			return $this->usePersistedSchemaVersion
				? $this->persistedSchemaVersion
				: ($GLOBALS['clm_test_options'][Installer::DB_VERSION_OPTION] ?? null);
		}
		if (str_contains($query, 'COUNT(*)')) {
			if (
				$this->deriveOpenAssignmentCount
				&& str_contains($query, 'a.date_completed IS NULL')
				&& str_contains($query, 'a.group_id IS NULL OR a.group_id < 1')
			) {
				if (null === $this->openAssignmentGroupId || $this->openAssignmentGroupId < 1) {
					return '1';
				}
				$checksEveryOpenGroup = str_contains($query, ' OR g.id IS NULL OR g.active <> 1')
					&& ! str_contains($query, 'a.assignee_type IN (%s,%s) AND (g.id');
				return ! $this->openAssignmentGroupIsActive && $checksEveryOpenGroup ? '1' : '0';
			}
			if (null !== $this->groupPlaceholderFlags) {
				if (str_contains($query, 'setup_placeholder = 0')) {
					return (string) count(array_filter(
						$this->groupPlaceholderFlags,
						static fn (int $flag): bool => 0 === $flag
					));
				}
				return (string) $this->scopeHistoryCount;
			}
			return array_shift($this->countResults);
		}
		if (str_contains($query, 'plugin.activated') || str_contains($query, 'action_name = %s')) {
			return $this->activationActor;
		}
		return null;
	}

	public function esc_like(string $value): string {
		return $value;
	}

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = ARRAY_A): array {
		unset($output);
		$this->queries[] = $query;
		return array();
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		return 0;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($table, $formats);
		if ('plugin.activated' === ($data['action_name'] ?? null)) {
			++$this->activationAuditAttempts;
			$this->activationAuditSchedule = $GLOBALS['clm_test_scheduled'];
			if ($this->failActivationAudit) {
				return false;
			}
		}
		if ('plugin.activation_failed' === ($data['action_name'] ?? null)) {
			++$this->activationFailureAuditAttempts;
		}
		return 1;
	}
}

/** Stateful database double for the schema-1.0.41 assignment-owner migration. */
final class AssignmentOwnershipMigrationWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var array<string,int> */
	public array $participants = array();
	/** @var list<int> */
	public array $groups = array();
	/** @var array<string,list<array{participant_id:string,group_id:?int}>> */
	public array $rows = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var array<int,array{query:string,args:list<mixed>}> */
	private array $prepared = array();
	/** @var array<string,list<array{participant_id:string,group_id:?int}>>|null */
	private ?array $transaction_snapshot = null;

	public function prepare( string $query, mixed ...$args ): string {
		$id                    = count( $this->prepared );
		$this->prepared[ $id ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $query . ' /*clm-assignment-owner-migration:' . $id . '*/';
	}

	public function query( string $query ): int|false {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( 'START TRANSACTION' === $sql ) {
			$this->transaction_snapshot = $this->rows;
			return 0;
		}
		if ( 'COMMIT' === $sql ) {
			$this->transaction_snapshot = null;
			return 0;
		}
		if ( 'ROLLBACK' === $sql ) {
			if ( null !== $this->transaction_snapshot ) {
				$this->rows = $this->transaction_snapshot;
			}
			$this->transaction_snapshot = null;
			return 0;
		}
		if ( ! str_starts_with( $sql, 'UPDATE %i owned INNER JOIN %i p' ) ) {
			return 0;
		}

		$table   = (string) ( $args[0] ?? '' );
		$updated = 0;
		foreach ( $this->rows[ $table ] ?? array() as $index => $row ) {
			$participant_id = $row['participant_id'];
			$group_id       = $this->participants[ $participant_id ] ?? null;
			if ( null === $row['group_id'] && is_int( $group_id ) && $group_id > 0 ) {
				$this->rows[ $table ][ $index ]['group_id'] = $group_id;
				++$updated;
			}
		}
		return $updated;
	}

	public function get_var( string $query ): string {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( ! str_starts_with( $sql, 'SELECT COUNT(*) FROM %i owned LEFT JOIN %i p' ) ) {
			return '0';
		}

		$table   = (string) ( $args[0] ?? '' );
		$invalid = 0;
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			$group_id         = $row['group_id'];
			$participant_group = $this->participants[ $row['participant_id'] ] ?? null;
			if (
				! is_int( $participant_group )
				|| $participant_group < 1
				|| ! is_int( $group_id )
				|| $group_id < 1
				|| ! in_array( $group_id, $this->groups, true )
				|| $group_id !== $participant_group
			) {
				++$invalid;
			}
		}
		return (string) $invalid;
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolved( string $query ): array {
		if ( 1 !== preg_match( '/ \/\*clm-assignment-owner-migration:(\d+)\*\/$/', $query, $matches ) ) {
			return array( $query, array() );
		}
		return array_values( $this->prepared[ (int) $matches[1] ] );
	}
}

/** Stateful database double for the schema-1.0.42 meeting-part migration. */
final class WhatWouldYouSayMigrationWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<array<string,mixed>> */
	public array $parts = array();
	/** @var list<array<string,mixed>> */
	public array $assignments = array();
	/** @var list<string> */
	public array $queries = array();
	public bool $failUpdate = false;
	public bool $forceVerificationFailure = false;
	/** @var array{parts:list<array<string,mixed>>,assignments:list<array<string,mixed>>}|null */
	private ?array $transactionSnapshot = null;
	/** @var array<int,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$id                    = count( $this->prepared );
		$this->prepared[ $id ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $query . ' /*clm-what-would-you-say-migration:' . $id . '*/';
	}

	public function query( string $query ): int|false {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( 'START TRANSACTION' === $sql ) {
			$this->transactionSnapshot = array(
				'parts'       => $this->parts,
				'assignments' => $this->assignments,
			);
			return 0;
		}
		if ( 'COMMIT' === $sql ) {
			$this->transactionSnapshot = null;
			return 0;
		}
		if ( 'ROLLBACK' === $sql ) {
			if ( null !== $this->transactionSnapshot ) {
				$this->parts       = $this->transactionSnapshot['parts'];
				$this->assignments = $this->transactionSnapshot['assignments'];
			}
			$this->transactionSnapshot = null;
			return 0;
		}
		if ( ! str_starts_with( $sql, 'UPDATE %i SET title = %s, part_type = %s' ) ) {
			return 0;
		}
		if ( $this->failUpdate ) {
			$this->last_error = 'forced meeting-part migration failure';
			return false;
		}

		$updated = 0;
		foreach ( $this->parts as $index => $part ) {
			if ( ! $this->isLegacyShape( $part ) ) {
				continue;
			}
			$this->parts[ $index ]['title']              = (string) ( $args[1] ?? '' );
			$this->parts[ $index ]['part_type']          = (string) ( $args[2] ?? '' );
			$this->parts[ $index ]['requires_assistant'] = 0;
			if ( 4 === (int) $part['min_rating'] ) {
				$this->parts[ $index ]['min_rating'] = 1;
			}
			$this->parts[ $index ]['row_version'] = (int) $part['row_version'] + 1;
			$this->parts[ $index ]['updated_at']  = (string) ( $args[3] ?? '' );
			++$updated;
		}
		return $updated;
	}

	public function get_var( string $query ): mixed {
		[$sql]          = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( 'SELECT DATABASE()' === $sql ) {
			return 'installer_what_would_you_say_test';
		}
		if ( str_contains( $sql, 'GET_LOCK(' ) || str_contains( $sql, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_starts_with( $sql, 'SELECT COUNT(*) FROM %i WHERE section = %s' ) ) {
			if ( $this->forceVerificationFailure ) {
				return '1';
			}
			return (string) count( array_filter( $this->parts, fn( array $part ): bool => $this->isLegacyShape( $part ) ) );
		}
		return null;
	}

	/** @param array<string,mixed> $part */
	private function isLegacyShape( array $part ): bool {
		$title = strtolower( trim( (string) ( $part['title'] ?? '' ) ) );
		return 'ministry' === ( $part['section'] ?? null )
			&& 'talk' === ( $part['part_type'] ?? null )
			&& 6 === ( $part['duration'] ?? null )
			&& 0 === ( $part['requires_assistant'] ?? null )
			&& 0 === ( $part['is_placeholder'] ?? null )
			&& in_array( $title, array( 'what would you say?', 'what would you say' ), true );
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolved( string $query ): array {
		if ( 1 !== preg_match( '/ \/\*clm-what-would-you-say-migration:(\d+)\*\/$/', $query, $matches ) ) {
			return array( $query, array() );
		}
		return array_values( $this->prepared[ (int) $matches[1] ] );
	}
}

final class TerritoryAllocationMigrationWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var list<array<string,mixed>> */
	public array $territoryRows = array();
	/** @var array<string,array<string,mixed>> */
	public array $currentCycles = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $preparedCalls = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedCalls[] = array('query' => $query, 'args' => $args);
		return $query;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = ARRAY_A): array {
		unset($output);
		$this->queries[] = $query;
		return $this->territoryRows;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output = ARRAY_A): ?array {
		unset($output);
		$this->queries[] = $query;
		$args = $this->preparedCalls[array_key_last($this->preparedCalls)]['args'] ?? array();
		$territoryId = (string) ($args[1] ?? '');
		return $this->currentCycles[$territoryId] ?? null;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		return 0;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		$this->inserts[] = array('table' => $table, 'data' => $data);
		++$this->insert_id;
		if (str_contains($table, 'territory_allocation_cycles')) {
			$this->currentCycles[(string) ($data['territory_id'] ?? '')] = $data;
		}
		return 1;
	}
}

final class LegacyUnlockCleanupWpdb {
	public string $prefix = 'wp_';
	public string $usermeta = 'wp_usermeta';
	public string $last_error = '';
	public bool $failDelete = false;
	public mixed $remaining = '0';
	/** @var list<string> */
	public array $queries = array();

	public function prepare(string $query, mixed ...$args): string {
		foreach ($args as $arg) {
			$query = (string) preg_replace('/%[is]/', (string) $arg, $query, 1);
		}
		return $query;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if ($this->failDelete) {
			$this->last_error = 'forced metadata delete failure';
			return false;
		}
		return 0;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		return $this->remaining;
	}
}

final class LegacyMobileCleanupWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public ?string $failTable = null;
	public mixed $remainingGrants = '0';
	public mixed $remainingDevices = '0';
	/** @var list<string> */
	public array $queries = array();

	public function prepare(string $query, mixed ...$args): string {
		foreach ($args as $arg) {
			$query = (string) preg_replace('/%[ids]/', (string) $arg, $query, 1);
		}
		return $query;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if (null !== $this->failTable && str_contains($query, $this->failTable)) {
			$this->last_error = 'forced mobile migration failure';
			return false;
		}
		$this->last_error = '';
		return 1;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if (str_contains($query, 'mobile_pairing_grants')) {
			return $this->remainingGrants;
		}
		return $this->remainingDevices;
	}
}

/** The names on the four schedules, and the months that were published, for the step to schema 1.0.89. */
final class SchedulePublicationUpgradeWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** What a read of the table with this name fails on, or what a write of a month fails on. */
	public ?string $failTable = null;
	/** @var array<string,list<array<string,string>>> Rows by the table that is read for them. */
	public array $rows = array();
	/** @var array<string,array{published_at:string,published_by:?string}> By kind and month. */
	public array $published = array();
	/** @var list<string> */
	public array $transaction = array();
	/** @var array<string,int> What was written of notices' pins, by notice. */
	public array $pins = array();

	/**
	 * @param array<string,int|string> $data
	 * @param array<string,string>     $where
	 */
	public function update(string $table, array $data, array $where): int {
		if ('wp_clm_announcements' !== $table) {
			throw new LogicException('Unexpected update of ' . $table);
		}
		$this->pins[$where['id']] = (int) $data['is_pinned'];
		return 1;
	}

	public function prepare(string $query, mixed ...$args): string {
		return (string) preg_replace_callback(
			'/%[isd]/',
			static function (array $match) use (&$args): string {
				$value = (string) array_shift($args);
				return '%i' === $match[0] ? $value : "'" . $value . "'";
			},
			$query
		);
	}

	/** @return list<array<string,string>>|null */
	public function get_results(string $query, string $output): ?array {
		unset($output);
		if (null !== $this->failTable && str_contains($query, $this->failTable)) {
			$this->last_error = 'forced read failure';
			return null;
		}
		foreach ($this->rows as $table => $rows) {
			if (1 === preg_match('/\bwp_clm_' . $table . '\b/', $query)) {
				return $rows;
			}
		}
		return array();
	}

	public function query(string $query): int|bool {
		if (1 === preg_match('/\A(START TRANSACTION|COMMIT|ROLLBACK)/', $query)) {
			$this->transaction[] = $query;
			return true;
		}
		if (1 !== preg_match("/\AINSERT INTO wp_clm_schedule_publications .*? VALUES \('([^']+)','([^']+)','([^']+)',NULL,NULL,NULL,/s", $query, $match)) {
			throw new LogicException('Unexpected query: ' . $query);
		}
		if ('schedule_publications' === $this->failTable) {
			$this->last_error = 'forced write failure';
			return false;
		}
		// ON DUPLICATE KEY UPDATE published_at=COALESCE(published_at,VALUES(published_at))
		$this->published[$match[1] . ':' . $match[2]] ??= array('published_at' => $match[3], 'published_by' => null);
		return 1;
	}
}

final class LegacyBootstrapScopeWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var list<int> */
	public array $placeholderIds = array();
	/** @var list<array<string,mixed>> */
	public array $scopeRows = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<string> */
	public array $events = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	public bool $failDelete = false;
	public bool $failAudit = false;
	public bool $failCommit = false;
	public mixed $remainingAfterDelete = '0';
	public mixed $activationActor = null;
	public bool $deleted = false;
	private bool $transactionOpen = false;

	public function prepare(string $query, mixed ...$args): string {
		foreach ($args as $arg) {
			$replacement = is_int($arg) ? (string) $arg : (string) $arg;
			$query = (string) preg_replace('/%[idsf]/', $replacement, $query, 1);
		}
		return $query;
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$this->record('read', $query);
		if (str_contains($query, 'wp_clm_groups')) {
			return $this->placeholderIds;
		}
		return array();
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = ARRAY_A): array {
		unset($output);
		$this->record('read', $query);
		if (str_contains($query, 'wp_clm_overseer_groups')) {
			return $this->deleted ? array() : $this->scopeRows;
		}
		if (str_contains($query, 'wp_clm_groups')) {
			return array_map(
				static fn (int $id): array => array('id' => $id, 'setup_placeholder' => 1),
				$this->placeholderIds
			);
		}
		return array();
	}

	public function get_var(string $query): mixed {
		$this->record('read', $query);
		if ('SELECT DATABASE()' === $query) {
			return 'installer_test';
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			return '1';
		}
		if (str_contains($query, '@@SESSION.in_transaction')) {
			return $this->transactionOpen ? '1' : '0';
		}
		if (str_contains($query, 'plugin.activated') || str_contains($query, 'action_name = success')) {
			return $this->activationActor;
		}
		if (str_contains($query, 'COUNT(*)') && str_contains($query, 'wp_clm_groups')) {
			return '0';
		}
		if (str_contains($query, 'COUNT(*)') && str_contains($query, 'wp_clm_overseer_groups')) {
			return $this->deleted ? $this->remainingAfterDelete : (string) count($this->scopeRows);
		}
		return null;
	}

	public function query(string $query): int|false {
		$this->record('query', $query);
		if ('START TRANSACTION' === $query) {
			$this->transactionOpen = true;
			return 0;
		}
		if (str_starts_with($query, 'DELETE FROM')) {
			if ($this->failDelete) {
				return false;
			}
			$this->deleted = true;
			return count($this->scopeRows);
		}
		if ('COMMIT' === $query) {
			if ($this->failCommit) {
				return false;
			}
			$this->transactionOpen = false;
			return 0;
		}
		if ('ROLLBACK' === $query) {
			$this->transactionOpen = false;
			$this->deleted = false;
			return 0;
		}
		return 0;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		$this->events[] = 'insert:' . $table;
		$this->inserts[] = array('table' => $table, 'data' => $data);
		return $this->failAudit && str_contains($table, 'clm_audit_log') ? false : 1;
	}

	/** @param array<string,mixed> $where */
	public function delete(string $table, array $where, array $whereFormats = array()): int|false {
		unset($where, $whereFormats);
		$this->record('delete', $table);
		if ($this->failDelete) {
			return false;
		}
		$this->deleted = true;
		return count($this->scopeRows);
	}

	private function record(string $operation, string $query): void {
		$this->queries[] = $query;
		$this->events[] = $operation . ':' . $query;
	}
}

final class GroupOrderMigrationWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<array<string,mixed>> */
	public array $groups = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array<string,mixed>>|null */
	private ?array $snapshot = null;

	public function prepare(string $query, mixed ...$args): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function (array $match) use ($args, &$index): string {
				if ('%%' === $match[0]) {
					return '%';
				}
				$value = $args[$index++] ?? '';
				return match ($match[0]) {
					'%i' => '`' . str_replace('`', '``', (string) $value) . '`',
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => "'" . addslashes((string) $value) . "'",
				};
			},
			$query
		);
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ('SELECT DATABASE()' === $query) {
			return 'installer_test';
		}
		return str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(') ? '1' : null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = ARRAY_A): array {
		unset($output);
		$this->queries[] = $query;
		$rows = array_values(array_filter($this->groups, static fn (array $row): bool => null === $row['deleted_at']));
		usort($rows, static fn (array $a, array $b): int => array($a['label'], $a['id']) <=> array($b['label'], $b['id']));
		return array_map(static fn (array $row): array => array('id' => $row['id'], 'display_order' => $row['display_order']), $rows);
	}

	/** @return list<string> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		$rows = array_values(array_filter($this->groups, static fn (array $row): bool => null === $row['deleted_at']));
		usort($rows, static fn (array $a, array $b): int => array($a['display_order'], $a['id']) <=> array($b['display_order'], $b['id']));
		return array_map(static fn (array $row): string => (string) $row['id'], $rows);
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int|false {
		unset($table, $formats, $whereFormats);
		foreach ($this->groups as $index => $row) {
			if ((int) $row['id'] === (int) ($where['id'] ?? 0)) {
				$this->groups[$index] = array_merge($row, $data);
				return 1;
			}
		}
		return 0;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if ('START TRANSACTION' === $query) {
			$this->snapshot = $this->groups;
			return 0;
		}
		if ('ROLLBACK' === $query) {
			if (is_array($this->snapshot)) {
				$this->groups = $this->snapshot;
			}
			$this->snapshot = null;
			return 0;
		}
		if ('COMMIT' === $query) {
			$this->snapshot = null;
			return 0;
		}
		return 0;
	}
}

/**
 * Model a live table whose metadata drifted from the reviewed declaration.
 *
 * Mirrors the shape of SCHEMA_REPAIR_STATEMENT: a fixed id column that always
 * matches, plus one configurable group_id column standing in for whichever
 * attribute dbDelta declined to apply.
 */
final class SchemaRepairWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public string $serverInfo = '8.0.42';
	public bool $tableExists = true;
	public ?string $tableEngine = 'InnoDB';
	public bool $failTableRead = false;
	public bool $malformedTableRead = false;
	public bool $failColumnRead = false;
	public bool $malformedColumnRead = false;
	public bool $failIndexRead = false;
	public bool $malformedIndexRead = false;
	public ?int $indexSubPart = null;
	public ?string $indexCollation = 'A';
	public string $indexType = 'BTREE';
	public string $dataType = 'smallint';
	public string $columnType = 'smallint(5) unsigned';
	public ?int $characterLength = null;
	public string $nullable = 'NO';
	public ?string $columnDefault = null;
	public ?string $characterSet = null;
	public ?string $collation = null;
	public string $extra = '';
	public bool $failAlter = false;
	public bool $ignoreAlter = false;
	/** @var list<string> */
	public array $alters = array();

	public function db_server_info(): string {
		return $this->serverInfo;
	}

	public function prepare(string $query, mixed ...$args): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|s)/',
			static function (array $match) use ($args, &$index): string {
				if ('%%' === $match[0]) {
					return '%';
				}
				$value = (string) ($args[$index++] ?? '');
				return '%i' === $match[0]
					? '`' . str_replace('`', '``', $value) . '`'
					: "'" . addslashes($value) . "'";
			},
			$query
		);
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output = ARRAY_A): ?array {
		unset($output);
		if (! str_contains($query, 'information_schema.TABLES')) {
			return null;
		}
		if ($this->failTableRead) {
			$this->last_error = 'forced table metadata read failure';
			return null;
		}
		if (! $this->tableExists) {
			return null;
		}
		if ($this->malformedTableRead) {
			return array('TABLE_NAME' => 'wp_clm_probe');
		}
		return array(
			'TABLE_NAME' => 'wp_clm_probe',
			'ENGINE' => $this->tableEngine,
		);
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = ARRAY_A): array {
		unset($output);
		if (str_contains($query, 'information_schema.STATISTICS')) {
			if ($this->failIndexRead) {
				$this->last_error = 'forced index metadata read failure';
				return array();
			}
			if ($this->malformedIndexRead) {
				return array(array('INDEX_NAME' => 'PRIMARY'));
			}
			return array(
				array(
					'INDEX_NAME' => 'PRIMARY',
					'NON_UNIQUE' => 0,
					'SEQ_IN_INDEX' => 1,
					'COLUMN_NAME' => 'id',
					'SUB_PART' => $this->indexSubPart,
					'COLLATION' => $this->indexCollation,
					'INDEX_TYPE' => $this->indexType,
				),
			);
		}
		if ($this->failColumnRead) {
			$this->last_error = 'forced column metadata read failure';
			return array();
		}
		if ($this->malformedColumnRead) {
			return array(array('COLUMN_NAME' => 'id'));
		}
		return array(
			array(
				'COLUMN_NAME' => 'id', 'DATA_TYPE' => 'varchar', 'COLUMN_TYPE' => 'varchar(64)',
				'CHARACTER_MAXIMUM_LENGTH' => 64, 'NUMERIC_PRECISION' => null, 'NUMERIC_SCALE' => null,
				'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null,
				'CHARACTER_SET_NAME' => 'utf8mb4', 'COLLATION_NAME' => 'utf8mb4_unicode_ci', 'EXTRA' => '',
			),
			array(
				'COLUMN_NAME' => 'group_id', 'DATA_TYPE' => $this->dataType, 'COLUMN_TYPE' => $this->columnType,
				'CHARACTER_MAXIMUM_LENGTH' => $this->characterLength,
				'NUMERIC_PRECISION' => null, 'NUMERIC_SCALE' => null,
				'IS_NULLABLE' => $this->nullable, 'COLUMN_DEFAULT' => $this->columnDefault,
				'CHARACTER_SET_NAME' => $this->characterSet, 'COLLATION_NAME' => $this->collation,
				'EXTRA' => $this->extra,
			),
		);
	}

	public function query(string $query): int|false {
		$this->alters[] = $query;
		if ($this->failAlter) {
			$this->last_error = 'forced schema repair failure';
			return false;
		}
		if ($this->ignoreAlter) {
			return 0;
		}
		$this->nullable = 1 === preg_match('/\bNOT\s+NULL\b/i', $query) ? 'NO' : 'YES';
		if (1 === preg_match('/\bCHARACTER SET ([a-z0-9_]+)/i', $query, $charset)) {
			$this->characterSet = $charset[1];
		}
		if (1 === preg_match('/\bCOLLATE ([a-z0-9_]+)/i', $query, $collation)) {
			$this->collation = $collation[1];
		}
		if (1 === preg_match('/\bDEFAULT \'((?:\'\'|[^\'])*)\'/', $query, $default)) {
			$this->columnDefault = $default[1];
		}
		return 0;
	}
}

/** Model a read-only production manifest whose tables all fail the table contract. */
final class SchemaTableAuditWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
	}

	public function prepare(string $query, mixed ...$args): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|s)/',
			static function (array $match) use ($args, &$index): string {
				if ('%%' === $match[0]) {
					return '%';
				}
				$value = (string) ($args[$index++] ?? '');
				return '%i' === $match[0]
					? '`' . str_replace('`', '``', $value) . '`'
					: "'" . addslashes($value) . "'";
			},
			$query
		);
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output = ARRAY_A): ?array {
		unset($output);
		if (1 !== preg_match("/TABLE_NAME = '([^']+)'/", $query, $match)) {
			return array('malformed' => true);
		}
		$table = $match[1];
		if ('wp_clm_groups' === $table) {
			return array('TABLE_NAME' => $table, 'ENGINE' => 'MyISAM');
		}
		return null;
	}
}

/** Report a configurable number of legacy congregation boundaries. */
final class BoundaryUniquenessWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $count = 1;

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	public function esc_like(string $text): string {
		return $text;
	}

	public function get_var(string $query): string {
		return str_contains($query, 'SHOW TABLES')
			? 'wp_clm_congregation_boundaries'
			: (string) $this->count;
	}
}

/** Model the MariaDB metadata behavior for the global-boundary upgrade. */
class GlobalBoundaryScopeColumnWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public string $nullable = 'NO';
	public bool $failAlter = false;
	public bool $ignoreAlter = false;
	/** @var list<string> */
	public array $queries = array();

	public function prepare(string $query, mixed ...$args): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[s])/',
			static function (array $match) use ($args, &$index): string {
				if ('%%' === $match[0]) {
					return '%';
				}
				$value = (string) ($args[$index++] ?? '');
				return '%i' === $match[0]
					? '`' . str_replace('`', '``', $value) . '`'
					: "'" . addslashes($value) . "'";
			},
			$query
		);
	}

	/** @return array<string,string> */
	public function get_row(string $query, string $output = ARRAY_A): array {
		unset($output);
		$this->queries[] = $query;
		return array(
			'DATA_TYPE' => 'smallint',
			'COLUMN_TYPE' => 'smallint(5) unsigned',
			'IS_NULLABLE' => $this->nullable,
		);
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if ($this->failAlter) {
			$this->last_error = 'forced boundary scope alteration failure';
			return false;
		}
		if (! $this->ignoreAlter) {
			$this->nullable = 'YES';
		}
		return 0;
	}
}

/** Model the MariaDB metadata behavior for the nullable map-card owner upgrade. */
final class TerritoryMapCardScopeColumnWpdb extends GlobalBoundaryScopeColumnWpdb {}

/** Exercise the group-bound to congregation-wide boundary re-encryption. */
final class GlobalBoundaryMigrationWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<string,mixed> */
	public array $row;
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var array<string,mixed>|null */
	private ?array $snapshot = null;

	/** @param array<string,mixed> $row */
	public function __construct(array $row) {
		$this->row = $row;
	}

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = ARRAY_A): array {
		unset($query, $output);
		return array($this->row);
	}

	/** @return array<string,mixed> */
	public function get_row(string $query, string $output = ARRAY_A): array {
		unset($query, $output);
		return array(
			'group_id' => $this->row['group_id'],
			'scope_key' => $this->row['scope_key'],
			'geometry_encrypted' => $this->row['geometry_encrypted'],
			'coordinates' => $this->row['coordinates'],
		);
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int|false {
		unset($table, $where, $formats, $whereFormats);
		$this->row = array_merge($this->row, $data);
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		if (str_contains($table, 'audit_log')) {
			$this->auditRows[] = $data;
		}
		return 1;
	}

	public function query(string $query): int|false {
		if ('START TRANSACTION' === $query) {
			$this->snapshot = $this->row;
			return 0;
		}
		if ('ROLLBACK' === $query) {
			if (is_array($this->snapshot)) {
				$this->row = $this->snapshot;
			}
			$this->snapshot = null;
			return 0;
		}
		if ('COMMIT' === $query) {
			$this->snapshot = null;
			return 0;
		}
		return 0;
	}
}

final class InstallerTest extends TestCase {
	/** Declaration matching the table SchemaRepairWpdb reports on. */
	private const SCHEMA_REPAIR_STATEMENT = "CREATE TABLE wp_clm_probe (\n"
		. "\t\t\tid varchar(64) NOT NULL,\n"
		. "\t\t\tgroup_id smallint(5) unsigned NULL,\n"
		. "\t\t\tPRIMARY KEY  (id)\n"
		. "\t\t) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB;";

	/** @var array<string,string> */
	private const PARTICIPANT_REWRITE_RULES = array(
		'^clm/app/?$' => 'index.php?clm_participant_web_app=app',
		'^clm/app/manifest$' => 'index.php?clm_participant_web_app=manifest',
		'^clm/app/service-worker$' => 'index.php?clm_participant_web_app=service-worker',
		'^clm/app/app$' => 'index.php?clm_participant_web_app=script',
		'^clm/app/core$' => 'index.php?clm_participant_web_app=core',
		'^clm/app/admin$' => 'index.php?clm_participant_web_app=admin',
		'^clm/app/admin-ops$' => 'index.php?clm_participant_web_app=admin-ops',
		'^clm/app/manifest\\.webmanifest$' => 'index.php?clm_participant_web_app=manifest',
		'^clm/app/service-worker\\.js$' => 'index.php?clm_participant_web_app=service-worker',
		'^clm/app/app\\.js$' => 'index.php?clm_participant_web_app=script',
		'^clm/app/core-v1\\.js$' => 'index.php?clm_participant_web_app=core',
		'^clm/app/admin\\.js$' => 'index.php?clm_participant_web_app=admin',
		'^clm/app/admin-ops\\.js$' => 'index.php?clm_participant_web_app=admin-ops',
		'^clm/connect/?$' => 'index.php?clm_participant_web_app=connect',
		'^clm/hall-rota/?$' => 'index.php?clm_participant_web_app=hall-rota',
	);
	private mixed $originalWpdb;
	/** @var array<string,mixed> */
	private array $originalOptions;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private int $originalCurrentUserId;
	private string $originalSessionToken;
	/** @var list<string> */
	private array $originalInvalidSessionTokens;
	private bool $originalSsl;
	/** @var array<int,array<string,bool>> */
	private array $originalUserCanOverrides;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalOptions = $GLOBALS['clm_test_options'];
		$this->originalUsers = $GLOBALS['clm_test_users'];
		$this->originalCurrentUserId = (int) ($GLOBALS['clm_test_current_user_id'] ?? 0);
		$this->originalSessionToken = (string) ($GLOBALS['clm_test_session_token'] ?? '');
		$this->originalInvalidSessionTokens = (array) ($GLOBALS['clm_test_invalid_session_tokens'] ?? array());
		$this->originalSsl = (bool) ($GLOBALS['clm_test_ssl'] ?? true);
		$this->originalUserCanOverrides = (array) ($GLOBALS['clm_test_user_can_overrides'] ?? array());
		$GLOBALS['clm_test_options'] = array(
			Installer::SITE_UUID_OPTION => '123e4567-e89b-42d3-a456-426614174000',
		);
		$GLOBALS['clm_test_option_adds'] = array();
		$GLOBALS['clm_test_option_updates'] = array();
		$GLOBALS['clm_test_option_write_failure'] = false;
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_session_token'] = '';
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_user_can_overrides'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_options'] = $this->originalOptions;
		$GLOBALS['clm_test_users'] = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = $this->originalCurrentUserId;
		$GLOBALS['clm_test_session_token'] = $this->originalSessionToken;
		$GLOBALS['clm_test_invalid_session_tokens'] = $this->originalInvalidSessionTokens;
		$GLOBALS['clm_test_ssl'] = $this->originalSsl;
		$GLOBALS['clm_test_user_can_overrides'] = $this->originalUserCanOverrides;
		$GLOBALS['clm_test_option_adds'] = array();
		$GLOBALS['clm_test_option_updates'] = array();
		$GLOBALS['clm_test_option_write_failure'] = false;
		parent::tearDown();
	}

	public function test_first_run_bootstrap_schema_contract_is_versioned(): void {
		self::assertSame('1.0.93', Installer::SCHEMA_VERSION);
		self::assertSame('clm_overseer_suite_bootstrap_access', Installer::BOOTSTRAP_ACCESS_OPTION);
		self::assertSame('wp_clm_schedule_revisions', Installer::table('schedule_revisions'));
		self::assertSame('wp_clm_schedule_revision_assignments', Installer::table('schedule_revision_assignments'));
		self::assertSame('wp_clm_support_revisions', Installer::table('support_revisions'));
		self::assertSame('wp_clm_support_revision_assignments', Installer::table('support_revision_assignments'));
		self::assertSame('wp_clm_service_schedule_revisions', Installer::table('service_schedule_revisions'));
		self::assertSame('wp_clm_service_schedule_revision_assignments', Installer::table('service_schedule_revision_assignments'));
		self::assertSame('wp_clm_territory_map_cards', Installer::table('territory_map_cards'));
		self::assertSame('wp_clm_schedule_publications', Installer::table('schedule_publications'));
	}

	public function test_schema_1_0_42_reclassifies_only_exact_legacy_parts_and_preserves_assignments(): void {
		$migrate = new ReflectionMethod( Installer::class, 'migrate_what_would_you_say_parts' );
		$db      = new WhatWouldYouSayMigrationWpdb();
		$base    = array(
			'section'             => 'ministry',
			'duration'            => 6,
			'part_type'           => 'talk',
			'requires_assistant'  => 0,
			'min_rating'          => 4,
			'is_placeholder'      => 0,
			'row_version'         => 2,
			'updated_at'          => null,
		);
		$db->parts = array(
			array_merge( $base, array( 'id' => 'exact-question', 'title' => 'What Would You Say?' ) ),
			array_merge( $base, array( 'id' => 'exact-no-question', 'title' => 'What Would You Say', 'min_rating' => 3 ) ),
			array_merge( $base, array( 'id' => 'wrong-duration', 'title' => 'What Would You Say?', 'duration' => 5 ) ),
			array_merge( $base, array( 'id' => 'wrong-section', 'title' => 'What Would You Say?', 'section' => 'living' ) ),
			array_merge( $base, array( 'id' => 'placeholder', 'title' => 'What Would You Say?', 'is_placeholder' => 1 ) ),
			array_merge( $base, array( 'id' => 'different-title', 'title' => 'What Would You Say About This?' ) ),
			array_merge( $base, array( 'id' => 'already-current', 'title' => 'What Would You Say?', 'part_type' => 'whatWouldYouSay', 'min_rating' => 1 ) ),
		);
		$db->assignments = array(
			array( 'id' => 'assignment-1', 'meeting_part_id' => 'exact-question', 'participant_id' => 'participant-1', 'role' => 'speaker' ),
		);
		$assignments = $db->assignments;
		$near_misses = array_slice( $db->parts, 2 );
		$GLOBALS['wpdb'] = $db;

		self::assertTrue( $migrate->invoke( null, '1.0.41', false ) );
		self::assertSame( 'whatWouldYouSay', $db->parts[0]['part_type'] );
		self::assertSame( 'What Would You Say?', $db->parts[0]['title'] );
		self::assertSame( 1, $db->parts[0]['min_rating'] );
		self::assertSame( 3, $db->parts[0]['row_version'] );
		self::assertSame( 'whatWouldYouSay', $db->parts[1]['part_type'] );
		self::assertSame( 'What Would You Say?', $db->parts[1]['title'] );
		self::assertSame( 3, $db->parts[1]['min_rating'] );
		self::assertSame( $near_misses, array_slice( $db->parts, 2 ) );
		self::assertSame( $assignments, $db->assignments );
		self::assertSame( 'SELECT DATABASE()', $db->queries[0] );
		self::assertSame( 'SELECT GET_LOCK(%s, %d)', $db->queries[1] );
		self::assertSame( 'START TRANSACTION', $db->queries[2] );
		self::assertStringStartsWith( 'UPDATE %i SET title = %s, part_type = %s', $db->queries[3] );
		self::assertStringStartsWith( 'SELECT COUNT(*) FROM %i WHERE section = %s', $db->queries[4] );
		self::assertSame( 'COMMIT', $db->queries[5] );
		self::assertSame( 'SELECT RELEASE_LOCK(%s)', $db->queries[6] );

		$once = $db->parts;
		self::assertTrue( $migrate->invoke( null, '1.0.41', false ) );
		self::assertSame( $once, $db->parts, 'A retry must not increment already migrated row versions.' );
		$query_count = count( $db->queries );
		self::assertTrue( $migrate->invoke( null, '1.0.42', false ) );
		self::assertTrue( $migrate->invoke( null, '0', true ) );
		self::assertCount( $query_count, $db->queries, 'Current and fresh schemas must skip the migration entirely.' );
	}

	public function test_schema_1_0_42_rolls_back_when_reclassification_or_verification_fails(): void {
		$migrate = new ReflectionMethod( Installer::class, 'migrate_what_would_you_say_parts' );
		$part    = array(
			'id'                  => 'exact-question',
			'section'             => 'ministry',
			'title'               => 'What Would You Say?',
			'duration'            => 6,
			'part_type'           => 'talk',
			'requires_assistant'  => 0,
			'min_rating'          => 4,
			'is_placeholder'      => 0,
			'row_version'         => 1,
			'updated_at'          => null,
		);

		$db                           = new WhatWouldYouSayMigrationWpdb();
		$db->parts                    = array( $part );
		$db->forceVerificationFailure = true;
		$GLOBALS['wpdb']               = $db;
		self::assertFalse( $migrate->invoke( null, '1.0.41', false ) );
		self::assertSame( array( $part ), $db->parts );
		self::assertContains( 'ROLLBACK', $db->queries );
		self::assertSame( 'SELECT RELEASE_LOCK(%s)', $db->queries[array_key_last( $db->queries )] );

		$db             = new WhatWouldYouSayMigrationWpdb();
		$db->parts      = array( $part );
		$db->failUpdate = true;
		$GLOBALS['wpdb'] = $db;
		self::assertFalse( $migrate->invoke( null, '1.0.41', false ) );
		self::assertSame( array( $part ), $db->parts );
		self::assertContains( 'ROLLBACK', $db->queries );
		self::assertSame( 'SELECT RELEASE_LOCK(%s)', $db->queries[array_key_last( $db->queries )] );
	}

	public function test_schema_1_0_41_backfills_all_live_and_revision_assignment_owners(): void {
		$migrate = new ReflectionMethod( Installer::class, 'migrate_assignment_group_ownership' );
		$db      = new AssignmentOwnershipMigrationWpdb();
		$db->participants = array(
			'publisher-one' => 1,
			'publisher-two' => 2,
		);
		$db->groups = array( 1, 2 );
		foreach ( array( 'assignments', 'schedule_revision_assignments', 'support_assignments', 'support_revision_assignments' ) as $logical_table ) {
			$db->rows[ Installer::table( $logical_table ) ] = array(
				array(
					'participant_id' => 'publisher-one',
					'group_id'       => null,
				),
				array(
					'participant_id' => 'publisher-two',
					'group_id'       => 2,
				),
			);
		}

		$GLOBALS['wpdb'] = $db;
		self::assertTrue( $migrate->invoke( null, '1.0.40', false ) );
		foreach ( $db->rows as $rows ) {
			self::assertSame( array( 1, 2 ), array_column( $rows, 'group_id' ) );
		}
		self::assertContains( 'COMMIT', $db->queries );
		self::assertNotContains( 'ROLLBACK', $db->queries );
		self::assertCount(
			4,
			array_filter( $db->queries, static fn( string $query ): bool => str_starts_with( $query, 'UPDATE %i owned INNER JOIN %i p' ) )
		);
		self::assertCount(
			4,
			array_filter( $db->queries, static fn( string $query ): bool => str_starts_with( $query, 'SELECT COUNT(*) FROM %i owned LEFT JOIN %i p' ) )
		);
	}

	public function test_schema_1_0_41_rejects_an_orphan_without_advancing_the_marker_and_retries_cleanly(): void {
		$migrate = new ReflectionMethod( Installer::class, 'migrate_assignment_group_ownership' );
		$db      = new AssignmentOwnershipMigrationWpdb();
		$db->participants = array( 'publisher-one' => 1 );
		$db->groups       = array( 1, 2 );
		foreach ( array( 'assignments', 'schedule_revision_assignments', 'support_assignments' ) as $logical_table ) {
			$db->rows[ Installer::table( $logical_table ) ] = array(
				array(
					'participant_id' => 'publisher-one',
					'group_id'       => null,
				),
			);
		}
		$db->rows[ Installer::table( 'support_revision_assignments' ) ] = array(
			array(
				'participant_id' => 'orphaned-publisher',
				'group_id'       => 2,
			),
		);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_options'][ Installer::DB_VERSION_OPTION ] = '1.0.40';

		self::assertFalse( $migrate->invoke( null, '1.0.40', false ) );
		self::assertSame( '1.0.40', get_option( Installer::DB_VERSION_OPTION ) );
		self::assertContains( 'ROLLBACK', $db->queries );
		self::assertNull( $db->rows[ Installer::table( 'assignments' ) ][0]['group_id'], 'A failed migration must roll back earlier table backfills.' );
		self::assertSame( 2, $db->rows[ Installer::table( 'support_revision_assignments' ) ][0]['group_id'], 'A pre-populated owner must not hide an orphan.' );

		$db->participants['orphaned-publisher'] = 1;
		$db->queries                            = array();
		self::assertFalse( $migrate->invoke( null, '1.0.40', false ), 'A pre-populated owner cannot differ from the participant’s authoritative group.' );
		self::assertContains( 'ROLLBACK', $db->queries );
		self::assertSame( '1.0.40', get_option( Installer::DB_VERSION_OPTION ) );

		$db->participants['orphaned-publisher'] = 2;
		$db->queries                            = array();
		self::assertTrue( $migrate->invoke( null, '1.0.40', false ) );
		self::assertSame( '1.0.40', get_option( Installer::DB_VERSION_OPTION ), 'Only the verified outer upgrade may advance the marker.' );
		self::assertContains( 'COMMIT', $db->queries );
		self::assertNotContains( 'ROLLBACK', $db->queries );
		self::assertSame( 1, $db->rows[ Installer::table( 'assignments' ) ][0]['group_id'] );
		self::assertSame( 2, $db->rows[ Installer::table( 'support_revision_assignments' ) ][0]['group_id'] );
	}

	public function test_schema_1_0_41_assignment_owner_backfill_is_idempotent(): void {
		$migrate = new ReflectionMethod( Installer::class, 'migrate_assignment_group_ownership' );
		$db      = new AssignmentOwnershipMigrationWpdb();
		$db->participants = array( 'publisher-one' => 1 );
		$db->groups       = array( 1 );
		foreach ( array( 'assignments', 'schedule_revision_assignments', 'support_assignments', 'support_revision_assignments' ) as $logical_table ) {
			$db->rows[ Installer::table( $logical_table ) ] = array(
				array(
					'participant_id' => 'publisher-one',
					'group_id'       => null,
				),
			);
		}
		$GLOBALS['wpdb'] = $db;

		self::assertTrue( $migrate->invoke( null, '1.0.40', false ) );
		$once = $db->rows;
		self::assertTrue( $migrate->invoke( null, '1.0.40', false ) );
		self::assertSame( $once, $db->rows );
		self::assertSame( 2, count( array_filter( $db->queries, static fn( string $query ): bool => 'COMMIT' === $query ) ) );
		self::assertNotContains( 'ROLLBACK', $db->queries );
	}

	public function test_current_schema_fast_path_does_not_contend_for_the_upgrade_mutex(): void {
		$db = new InstallerBootstrapWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['wp_version'] = '6.9';
		$GLOBALS['clm_test_options'][Installer::DB_VERSION_OPTION] = Installer::SCHEMA_VERSION;
		$GLOBALS['clm_test_options'][Installer::REWRITE_VERSION_OPTION] = Installer::REWRITE_VERSION;

		self::assertTrue(Installer::maybe_upgrade());
		self::assertFalse((bool) array_filter(
			$db->queries,
			static fn (string $query): bool => str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')
		));
	}

	public function test_waiting_upgrade_rechecks_the_durable_schema_row_instead_of_its_stale_option_cache(): void {
		$db = new InstallerBootstrapWpdb();
		$db->usePersistedSchemaVersion = true;
		$db->persistedSchemaVersion = Installer::SCHEMA_VERSION;
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['wp_version'] = '6.9';
		$GLOBALS['clm_test_options'][Installer::DB_VERSION_OPTION] = '1.0.28';
		$GLOBALS['clm_test_options'][Installer::REWRITE_VERSION_OPTION] = Installer::REWRITE_VERSION;
		unset($GLOBALS['clm_test_dbdelta_queries']);

		self::assertTrue(Installer::maybe_upgrade());
		self::assertArrayNotHasKey('clm_test_dbdelta_queries', $GLOBALS);
		$lock = array_search('SELECT GET_LOCK(%s, %d)', $db->queries, true);
		$durableRead = array_search('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $db->queries, true);
		self::assertIsInt($lock);
		self::assertIsInt($durableRead);
		self::assertLessThan($durableRead, $lock);
	}

	public function test_schema_mutex_name_includes_the_selected_database_identity(): void {
		$db = new InstallerBootstrapWpdb();
		$GLOBALS['wpdb'] = $db;
		$lock = new ReflectionMethod(Installer::class, 'with_schema_lock');

		$first = $lock->invoke(null, static fn (): string => 'first');
		$db->databaseName = 'clm_test_parallel';
		$second = $lock->invoke(null, static fn (): string => 'second');

		self::assertSame(array('acquired' => true, 'result' => 'first'), $first);
		self::assertSame(array('acquired' => true, 'result' => 'second'), $second);
		self::assertCount(2, $db->lockNames);
		self::assertNotSame($db->lockNames[0], $db->lockNames[1]);
		self::assertStringNotContainsString('clm_test', $db->lockNames[0]);
	}

	public function test_newer_schema_marker_blocks_downgrade_without_ddl_lock_or_marker_write(): void {
		$db = new InstallerBootstrapWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['wp_version'] = '6.9';
		$GLOBALS['clm_test_options'][Installer::DB_VERSION_OPTION] = '99.0.0';
		unset($GLOBALS['clm_test_dbdelta_queries']);

		self::assertFalse(Installer::maybe_upgrade());
		self::assertSame('99.0.0', get_option(Installer::DB_VERSION_OPTION));
		self::assertArrayNotHasKey('clm_test_dbdelta_queries', $GLOBALS);
		self::assertFalse((bool) array_filter(
			$db->queries,
			static fn (string $query): bool => str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')
		));
	}

	public function test_activation_with_newer_schema_marker_stops_before_ddl_and_preserves_marker(): void {
		$db = new InstallerBootstrapWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['wp_version'] = '6.9';
		$GLOBALS['clm_test_options'][Installer::DB_VERSION_OPTION] = '99.0.0';
		$GLOBALS['clm_test_current_user_id'] = 77;
		$GLOBALS['clm_test_users'][77] = new WP_User(77, array('administrator'), array('administrator' => true));
		unset($GLOBALS['clm_test_dbdelta_queries']);

		try {
			Installer::activate();
			self::fail('Expected an older plugin package to reject activation against a newer schema.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('destructive downgrade', $error->getMessage());
		}

		self::assertSame('99.0.0', get_option(Installer::DB_VERSION_OPTION));
		self::assertArrayNotHasKey('clm_test_dbdelta_queries', $GLOBALS);
		self::assertTrue((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'RELEASE_LOCK(')));
	}

	public function test_failed_activation_releases_schema_lock_and_leaves_no_cron_hooks(): void {
		$db = new InstallerBootstrapWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['wp_version'] = '6.9';
		$originalScheduled = $GLOBALS['clm_test_scheduled'];
		$GLOBALS['clm_test_scheduled'] = array(
			Jobs::HOURLY_HOOK => 100,
			Jobs::DAILY_HOOK => 200,
		);

		try {
			try {
				Installer::activate();
				self::fail('Expected activation without an accountable operator to fail.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('initial accountable operator', $error->getMessage());
			}
			self::assertSame(array(), $GLOBALS['clm_test_scheduled']);
			self::assertSame(0, $db->activationAuditAttempts);
			self::assertSame(1, $db->activationFailureAuditAttempts);
			self::assertTrue((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'GET_LOCK(')));
			self::assertTrue((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'RELEASE_LOCK(')));
			$lockSource = self::method_source(Installer::class, 'with_schema_lock');
			self::assertStringContainsString('register_shutdown_function(', $lockSource);
			self::assertStringContainsString('self::release_schema_lock( $lock_name )', $lockSource);
		} finally {
			$GLOBALS['clm_test_scheduled'] = $originalScheduled;
		}
	}

	public function test_activation_audit_failure_runs_after_scheduling_and_clears_both_cron_hooks(): void {
		$db = new InstallerBootstrapWpdb();
		$db->failActivationAudit = true;
		$GLOBALS['wpdb'] = $db;
		$originalScheduled = $GLOBALS['clm_test_scheduled'];
		$GLOBALS['clm_test_scheduled'] = array();
		$phase = new ReflectionMethod(Installer::class, 'run_activation_phase');

		try {
			try {
				$phase->invoke(
					null,
					static function (): void {
						Jobs::activate();
						if ( false === Audit::log( 'plugin.activated', 'plugin', null, null, 'success', array( 'status' => 'installed' ), 77 ) ) {
							wp_die( esc_html__( 'Activation could not be recorded in the Congregation Assistant security audit trail.', 'clm-overseer-suite' ) );
						}
					},
					77
				);
				self::fail('Expected the required activation audit to fail.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('security audit trail', $error->getMessage());
			}

			self::assertSame(1, $db->activationAuditAttempts);
			self::assertSame(1, $db->activationFailureAuditAttempts);
			self::assertArrayHasKey(Jobs::HOURLY_HOOK, $db->activationAuditSchedule);
			self::assertArrayHasKey(Jobs::DAILY_HOOK, $db->activationAuditSchedule);
			self::assertSame(array(), $GLOBALS['clm_test_scheduled']);
		} finally {
			$GLOBALS['clm_test_scheduled'] = $originalScheduled;
		}
	}

	public function test_activation_phase_compensates_a_success_audit_when_final_barrier_work_fails(): void {
		$db = new InstallerBootstrapWpdb();
		$GLOBALS['wpdb'] = $db;
		$phase = new ReflectionMethod(Installer::class, 'run_activation_phase');

		try {
			$phase->invoke(
				null,
				static function (): void {
					self::assertNotFalse(Audit::log('plugin.activated', 'plugin', null, null, 'success', array('status' => 'installed'), 77));
					throw new RuntimeException('forced uninstall-barrier failure');
				},
				77
			);
			self::fail('Expected the final activation phase to fail.');
		} catch (RuntimeException $error) {
			self::assertSame('forced uninstall-barrier failure', $error->getMessage());
		}

		self::assertSame(1, $db->activationAuditAttempts);
		self::assertSame(1, $db->activationFailureAuditAttempts);
		self::assertSame(array(), $GLOBALS['clm_test_scheduled']);
	}

	#[RunInSeparateProcess]
	public function test_failed_activation_cleanup_and_listener_faults_cannot_mask_the_primary_error(): void {
		$db = new InstallerBootstrapWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['wp_version'] = '6.9';
		$GLOBALS['clm_test_scheduled'] = array(
			Jobs::HOURLY_HOOK => 100,
			Jobs::DAILY_HOOK => 200,
		);
		$GLOBALS['clm_test_cron_clear_throw_on_call'] = (int) $GLOBALS['clm_test_cron_clear_calls'] + 3;
		add_action(
			'clm_overseer_internal_error',
			static function (string $category): void {
				if ('activation_cleanup' === $category) {
					throw new RuntimeException('forced lifecycle observer failure');
				}
			},
			10,
			2
		);

		try {
			Installer::activate();
			self::fail('Expected activation without an accountable operator to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('initial accountable operator', $error->getMessage());
		} finally {
			$GLOBALS['clm_test_cron_clear_throw_on_call'] = null;
		}

		self::assertSame(array(), $GLOBALS['clm_test_scheduled']);
		self::assertTrue((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'RELEASE_LOCK(')));
	}

	#[RunInSeparateProcess]
	public function test_schema_lock_release_observer_cannot_mask_the_primary_callback_error(): void {
		$db = new InstallerBootstrapWpdb();
		$db->schemaReleaseResult = '0';
		$GLOBALS['wpdb'] = $db;
		add_action(
			'clm_overseer_internal_error',
			static function (string $category): void {
				if ('schema_lock_release' === $category) {
					throw new RuntimeException('forced lifecycle observer failure');
				}
			},
			10,
			2
		);
		$lock = new ReflectionMethod(Installer::class, 'with_schema_lock');

		try {
			$lock->invoke(
				null,
				static function (): never {
					throw new RuntimeException('primary activation failure');
				}
			);
			self::fail('Expected the schema callback to fail.');
		} catch (RuntimeException $error) {
			self::assertSame('primary activation failure', $error->getMessage());
		}

		self::assertTrue((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'RELEASE_LOCK(')));
		$reporter = self::method_source(Installer::class, 'report_internal_error');
		self::assertStringContainsString('catch ( \\Throwable )', $reporter);
	}

	public function test_failed_activation_lock_acquisition_does_not_clear_existing_cron_hooks(): void {
		$db = new InstallerBootstrapWpdb();
		$db->schemaLockResult = '0';
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['wp_version'] = '6.9';
		$originalScheduled = $GLOBALS['clm_test_scheduled'];
		$scheduled = array(
			Jobs::HOURLY_HOOK => 100,
			Jobs::DAILY_HOOK => 200,
		);
		$GLOBALS['clm_test_scheduled'] = $scheduled;

		try {
			try {
				Installer::activate();
				self::fail('Expected an unavailable schema lock to stop activation.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('schema-upgrade lock', $error->getMessage());
			}
			self::assertSame($scheduled, $GLOBALS['clm_test_scheduled']);
			self::assertFalse((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'RELEASE_LOCK(')));
		} finally {
			$GLOBALS['clm_test_scheduled'] = $originalScheduled;
		}
	}

	public function test_runtime_extension_contract_covers_dom_simplexml_and_declared_extensions(): void {
		self::assertTrue(Installer::runtime_extensions_available());
		$source = self::method_source(Installer::class, 'runtime_extensions_available');
		foreach (array('dom', 'fileinfo', 'iconv', 'json', 'openssl', 'simplexml', 'zip') as $extension) {
			self::assertStringContainsString("extension_loaded( '" . $extension . "' )", $source);
		}
		self::assertStringContainsString('\\DOMDocument::class', $source);
		self::assertStringContainsString('\\SimpleXMLElement::class', $source);
		self::assertStringContainsString("function_exists( 'iconv' )", $source);
		$activationRequirements = self::method_source(Installer::class, 'assert_requirements');
		self::assertStringContainsString("extension_loaded( 'iconv' )", $activationRequirements);
		self::assertStringContainsString("function_exists( 'iconv' )", $activationRequirements);
		self::assertStringContainsString('PHP Fileinfo, Iconv, and Zip extensions', $activationRequirements);

		$composer = json_decode(
			(string) file_get_contents(dirname(__DIR__) . '/composer.json'),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$lock = json_decode(
			(string) file_get_contents(dirname(__DIR__) . '/composer.lock'),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		self::assertSame('*', $composer['require']['ext-iconv'] ?? null);
		self::assertSame('*', $lock['platform']['ext-iconv'] ?? null);
	}

	#[RunInSeparateProcess]
	public function test_authorized_purge_fails_before_destructive_work_when_schema_mutex_is_unavailable(): void {
		define('CLM_ALLOW_DATA_PURGE', true);
		$db = new InstallerBootstrapWpdb();
		$db->schemaLockResult = '0';
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_options'][Installer::PURGE_OPTION] = '1';

		try {
			Installer::purge_site();
			self::fail('An authorized purge must not continue without the schema lifecycle mutex.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('schema lifecycle is busy', $error->getMessage());
		}

		self::assertTrue((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'GET_LOCK(')));
		self::assertFalse((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'DROP TABLE')));
		$purge = self::method_source(Installer::class, 'purge_site');
		$lockedPurge = self::method_source(Installer::class, 'purge_site_under_schema_lock');
		self::assertStringContainsString('self::with_schema_lock(', $purge);
		self::assertStringContainsString('Private_Media::with_site_storage_lock(', $lockedPurge);
		self::assertStringContainsString("'DROP TABLE IF EXISTS %i'", $lockedPurge);
	}

	#[RunInSeparateProcess]
	public function test_locked_purge_authorization_accepts_only_the_exact_durable_enabled_row(): void {
		define('CLM_ALLOW_DATA_PURGE', true);
		$db = new InstallerBootstrapWpdb();
		$db->usePersistedPurgeOption = true;
		$GLOBALS['wpdb'] = $db;
		$persistedCheck = new ReflectionMethod(Installer::class, 'persisted_purge_requested');

		foreach (array(null, '', '0', 'true', 'a:1:{i:0;b:1;}', 1, true) as $rejected) {
			$db->persistedPurgeOption = $rejected;
			self::assertFalse($persistedCheck->invoke(null));
		}

		$db->persistedPurgeOption = '1';
		self::assertTrue($persistedCheck->invoke(null));

		$db->persistedOptionReadError = true;
		self::assertFalse($persistedCheck->invoke(null));
	}

	#[RunInSeparateProcess]
	public function test_waiting_purge_does_not_delete_a_reinstall_selected_from_stale_option_cache(): void {
		define('CLM_ALLOW_DATA_PURGE', true);
		$db = new InstallerBootstrapWpdb();
		$db->usePersistedPurgeOption = true;
		// The first worker deleted the safeguard and a winning reinstall wrote
		// WordPress's serialized false value, while this waiting request retained 1.
		$db->persistedPurgeOption = '';
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_options'][Installer::PURGE_OPTION] = '1';
		$originalScheduled = $GLOBALS['clm_test_scheduled'];
		$reinstalledJobs = array(
			Jobs::HOURLY_HOOK => 100,
			Jobs::DAILY_HOOK => 200,
		);
		$GLOBALS['clm_test_scheduled'] = $reinstalledJobs;

		try {
			Installer::purge_site();

			self::assertSame($reinstalledJobs, $GLOBALS['clm_test_scheduled']);
			self::assertFalse((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'DROP TABLE')));
			$lock = array_search('SELECT GET_LOCK(%s, %d)', $db->queries, true);
			$durableRead = array_search('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $db->queries, true);
			$release = array_search('SELECT RELEASE_LOCK(%s)', $db->queries, true);
			self::assertIsInt($lock);
			self::assertIsInt($durableRead);
			self::assertIsInt($release);
			self::assertTrue($lock < $durableRead && $durableRead < $release);
			self::assertSame(Installer::PURGE_OPTION, $db->preparedOptionName);
		} finally {
			$GLOBALS['clm_test_scheduled'] = $originalScheduled;
		}
	}

	public function test_uninstall_clears_cron_before_optional_data_purge_check(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/uninstall.php');
		$clear = strpos($source, 'Jobs::deactivate()');
		$purgeCheck = strpos($source, 'Installer::purge_requested()');
		$purgeCall = strrpos($source, '$purge_current_site();');
		self::assertIsInt($clear);
		self::assertIsInt($purgeCheck);
		self::assertIsInt($purgeCall);
		self::assertLessThan($purgeCall, $clear);
	}

	public function test_schema_1_0_28_upgrade_runs_dbdelta_with_territory_map_cards(): void {
		$hadWpVersion = array_key_exists('wp_version', $GLOBALS);
		$wpVersion = $GLOBALS['wp_version'] ?? null;
		$hadDbDeltaQueries = array_key_exists('clm_test_dbdelta_queries', $GLOBALS);
		$dbDeltaQueries = $GLOBALS['clm_test_dbdelta_queries'] ?? null;

		try {
			$GLOBALS['wp_version'] = '6.9';
			$GLOBALS['clm_test_options'][Installer::DB_VERSION_OPTION] = '1.0.28';
			unset($GLOBALS['clm_test_dbdelta_queries']);

			try {
				Installer::maybe_upgrade();
				self::fail('The test dbDelta capture did not stop the 1.0.28 upgrade.');
			} catch (RuntimeException $exception) {
				self::assertSame('clm-test-dbdelta-captured', $exception->getMessage());
			}

			$statements = $GLOBALS['clm_test_dbdelta_queries'] ?? null;
			self::assertIsArray($statements);
			self::assertSame('1.0.93', Installer::SCHEMA_VERSION);
			self::assertSame('1.0.28', get_option(Installer::DB_VERSION_OPTION));

			$manifestMethod = new ReflectionMethod(Installer::class, 'schema_manifest_from_statements');
			$manifest = $manifestMethod->invoke(null, $statements);
			self::assertArrayHasKey('wp_clm_groups', $manifest);
			// Every character allowed fits, also where the tables are latin1 and a width counts bytes.
			foreach (array(
				array('announcements', 'title', \CLM\OverseerSuite\Domain\Announcements::MAX_TITLE_CHARS),
				array('announcement_proposals', 'title', \CLM\OverseerSuite\Domain\Announcements::MAX_TITLE_CHARS),
				array('announcement_proposals', 'decision_note', \CLM\OverseerSuite\Domain\Notice_Proposals::MAX_DECISION_NOTE_CHARS),
				array('public_witnessing_locations', 'name', \CLM\OverseerSuite\Domain\Public_Witnessing::NAME_MAX),
				array('public_witnessing_locations', 'address', \CLM\OverseerSuite\Domain\Public_Witnessing::ADDRESS_MAX),
			) as [$table, $column, $characters]) {
				self::assertSame(4 * $characters, $manifest['wp_clm_' . $table]['columnContracts'][$column]['characterLength'], $column);
			}
			// An approved notice keeps who wrote it, and a notice from before 0.1.322 has nobody there.
			$noticeAuthor = $manifest['wp_clm_announcements']['columnContracts']['author_participant_id'];
			self::assertTrue($noticeAuthor['nullable']);
			// Whatever may wait for approval fits on the board, so approving it cannot cut or refuse it.
			foreach (array('author_participant_id', 'author_name', 'title', 'body', 'category', 'audience_type') as $column) {
				self::assertSame(
					$manifest['wp_clm_announcements']['columnContracts'][$column]['characterLength'],
					$manifest['wp_clm_announcement_proposals']['columnContracts'][$column]['characterLength'],
					$column
				);
			}
			$groupContracts = $manifest['wp_clm_groups']['columnContracts'];
			self::assertSame('varchar', $groupContracts['assistant_participant_id']['dataType']);
			self::assertSame(64, $groupContracts['assistant_participant_id']['characterLength']);
			self::assertTrue($groupContracts['assistant_participant_id']['nullable']);
			self::assertSame('smallint', $groupContracts['merged_into_group_id']['dataType']);
			self::assertTrue($groupContracts['merged_into_group_id']['nullable']);
			self::assertTrue($groupContracts['merged_into_group_id']['unsigned']);
			self::assertSame('datetime', $groupContracts['merged_at']['dataType']);
			self::assertTrue($groupContracts['merged_at']['nullable']);
			self::assertSame('bigint', $groupContracts['merged_by']['dataType']);
			self::assertTrue($groupContracts['merged_by']['nullable']);
			self::assertTrue($groupContracts['merged_by']['unsigned']);
			self::assertSame(
				array('unique' => false, 'columns' => array('assistant_participant_id')),
				$manifest['wp_clm_groups']['indexes']['assistant_participant_id']
			);
			self::assertSame(
				array('unique' => false, 'columns' => array('merged_into_group_id')),
				$manifest['wp_clm_groups']['indexes']['merged_into_group_id']
			);
			self::assertArrayHasKey('wp_clm_participants', $manifest);
			$baptized = $manifest['wp_clm_participants']['columnContracts']['is_baptized'];
			self::assertSame('tinyint', $baptized['dataType']);
			self::assertFalse($baptized['nullable']);
			self::assertTrue($baptized['unsigned']);
			self::assertSame('1', $baptized['default']);
			self::assertArrayHasKey('wp_clm_territory_map_cards', $manifest);
			self::assertArrayHasKey('group_id', $manifest['wp_clm_territory_map_cards']['columnContracts']);
			$mapCardScope = $manifest['wp_clm_territory_map_cards']['columnContracts']['group_id'];
			self::assertSame('smallint', $mapCardScope['dataType']);
			self::assertTrue($mapCardScope['nullable']);
			self::assertTrue($mapCardScope['unsigned']);
			self::assertArrayHasKey('renderer_provenance', $manifest['wp_clm_territory_map_cards']['columnContracts']);
			$rendererProvenance = $manifest['wp_clm_territory_map_cards']['columnContracts']['renderer_provenance'];
			self::assertSame('varchar', $rendererProvenance['dataType']);
			self::assertSame(100, $rendererProvenance['characterLength']);
			self::assertTrue($rendererProvenance['nullable']);
			self::assertNull($rendererProvenance['default']);
			self::assertArrayHasKey('wp_clm_territories', $manifest);
			self::assertArrayHasKey('boundaries_drawn', $manifest['wp_clm_territories']['columnContracts']);
			$contract = $manifest['wp_clm_territories']['columnContracts']['boundaries_drawn'];
			self::assertSame('tinyint', $contract['dataType']);
			self::assertFalse($contract['nullable']);
			self::assertSame('0', $contract['default']);
			self::assertTrue($contract['unsigned']);
			$territoryType = $manifest['wp_clm_territories']['columnContracts']['territory_type'];
			self::assertSame('varchar', $territoryType['dataType']);
			self::assertSame(32, $territoryType['characterLength']);
			self::assertFalse($territoryType['nullable']);
			self::assertSame('house_to_house', $territoryType['default']);
			$allocation = $manifest['wp_clm_territories']['columnContracts']['allocation_type'];
			self::assertSame('varchar', $allocation['dataType']);
			self::assertSame(32, $allocation['characterLength']);
			self::assertFalse($allocation['nullable']);
			self::assertSame('unassigned', $allocation['default']);
			$allocationGroup = $manifest['wp_clm_territories']['columnContracts']['allocation_group_id'];
			self::assertSame('smallint', $allocationGroup['dataType']);
			self::assertTrue($allocationGroup['nullable']);
			self::assertTrue($allocationGroup['unsigned']);
			self::assertNull($allocationGroup['default']);
			$allocationPurpose = $manifest['wp_clm_territories']['columnContracts']['allocation_purpose'];
			self::assertSame('varchar', $allocationPurpose['dataType']);
			self::assertSame(32, $allocationPurpose['characterLength']);
			self::assertFalse($allocationPurpose['nullable']);
			self::assertSame('field_service', $allocationPurpose['default']);
			$allocationAssignedDate = $manifest['wp_clm_territories']['columnContracts']['allocation_assigned_date'];
			self::assertSame('date', $allocationAssignedDate['dataType']);
			self::assertTrue($allocationAssignedDate['nullable']);
			self::assertNull($allocationAssignedDate['default']);
			$allocationEstimatedCompletionDate = $manifest['wp_clm_territories']['columnContracts']['allocation_estimated_completion_date'];
			self::assertSame('date', $allocationEstimatedCompletionDate['dataType']);
			self::assertTrue($allocationEstimatedCompletionDate['nullable']);
			self::assertNull($allocationEstimatedCompletionDate['default']);
			self::assertArrayNotHasKey('purpose_regular_ministry', $manifest['wp_clm_territories']['columnContracts']);
			self::assertArrayNotHasKey('purpose_convention_invites', $manifest['wp_clm_territories']['columnContracts']);
			self::assertArrayNotHasKey('purpose_memorial_invites', $manifest['wp_clm_territories']['columnContracts']);
			self::assertSame(
				array('unique' => false, 'columns' => array('allocation_group_id')),
				$manifest['wp_clm_territories']['indexes']['allocation_group_id']
			);
			self::assertSame(
				array('unique' => false, 'columns' => array('allocation_type', 'allocation_group_id', 'status')),
				$manifest['wp_clm_territories']['indexes']['allocation_group_status']
			);
			self::assertSame(
				array('unique' => false, 'columns' => array('group_id')),
				$manifest['wp_clm_public_witnessing_shifts']['indexes']['group_id']
			);
		} finally {
			if ($hadWpVersion) {
				$GLOBALS['wp_version'] = $wpVersion;
			} else {
				unset($GLOBALS['wp_version']);
			}
			if ($hadDbDeltaQueries) {
				$GLOBALS['clm_test_dbdelta_queries'] = $dbDeltaQueries;
			} else {
				unset($GLOBALS['clm_test_dbdelta_queries']);
			}
		}
	}

	/** Schema 1.0.93: groups take turns. Rows from before it read as they did: no first turn, and a cancelled date that moves nothing. */
	public function test_schema_1_0_93_adds_the_groups_that_take_turns_and_two_columns_without_a_migration(): void {
		$statements = (new ReflectionMethod(Installer::class, 'schema_statements'))->invoke(null);
		$manifest = (new ReflectionMethod(Installer::class, 'schema_manifest_from_statements'))->invoke(null, $statements);

		$turns = $manifest['wp_clm_field_service_meeting_group_turns'];
		self::assertSame('wp_clm_field_service_meeting_group_turns', Installer::table('field_service_meeting_group_turns'));
		self::assertSame('InnoDB', $turns['engine']);
		self::assertSame(array('arrangement_id', 'position', 'group_id'), $turns['columns']);
		self::assertSame(
			array('unique' => true, 'columns' => array('arrangement_id', 'position')),
			$turns['indexes']['PRIMARY']
		);
		self::assertSame(array('unique' => false, 'columns' => array('group_id')), $turns['indexes']['group_id']);
		// The same types as the rows they point at, so the joins are exact.
		self::assertSame(
			$manifest['wp_clm_field_service_meeting_rotations']['columnContracts']['arrangement_id'],
			$turns['columnContracts']['arrangement_id']
		);
		self::assertSame(
			$manifest['wp_clm_field_service_meeting_arrangements']['columnContracts']['group_id'],
			$turns['columnContracts']['group_id']
		);
		self::assertContains('field_service_meeting_group_turns', Installer::group_owned_tables());

		$start = $manifest['wp_clm_field_service_meeting_arrangements']['columnContracts']['group_turns_start_date'];
		self::assertSame(array('date', true, null), array($start['dataType'], $start['nullable'], $start['default']));
		$movesOn = $manifest['wp_clm_field_service_meeting_occurrences']['columnContracts']['turn_moves_on'];
		self::assertSame(
			array('tinyint', true, false, '0'),
			array($movesOn['dataType'], $movesOn['unsigned'], $movesOn['nullable'], $movesOn['default'])
		);

		$installer = (string) file_get_contents(dirname(__DIR__) . '/src/Installer.php');
		self::assertStringContainsString("'field_service_meeting_group_turns'     => array( 'arrangement_id' ),", $installer);
	}

	public function test_territory_allocation_backfill_uses_only_explicit_open_assignments(): void {
		$original = $GLOBALS['wpdb'];
		$migrate = new ReflectionMethod(Installer::class, 'migrate_territory_allocations');
		try {
			$db = new InstallerBootstrapWpdb();
			$db->countResults = array('0', '0');
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($migrate->invoke(null, '1.0.33', false));
			$reset = array_values(array_filter(
				$db->preparedCalls,
				static fn (array $call): bool => str_starts_with($call['query'], 'UPDATE %i SET allocation_type')
			));
			self::assertCount(1, $reset);
			self::assertSame(
				array('wp_clm_territories', 'unassigned', 'field_service'),
				$reset[0]['args']
			);
			self::assertStringContainsString('allocation_group_id = NULL', $reset[0]['query']);
			self::assertStringNotContainsString('SET group_id', $reset[0]['query']);

			$service = array_values(array_filter(
				$db->preparedCalls,
				static fn (array $call): bool => in_array('service_group', $call['args'], true)
					&& str_starts_with($call['query'], 'UPDATE %i t INNER JOIN %i a')
			));
			self::assertCount(1, $service);
			self::assertSame(
				array('wp_clm_territories', 'wp_clm_territory_assignments', 'wp_clm_groups', 'service_group', 'group', 'overseer'),
				$service[0]['args']
			);
			self::assertStringContainsString('t.allocation_group_id = a.group_id', $service[0]['query']);
			self::assertStringContainsString('a.date_completed IS NULL', $service[0]['query']);
			self::assertStringContainsString('g.active = 1', $service[0]['query']);
			self::assertStringContainsString('g.deleted_at IS NULL', $service[0]['query']);
			self::assertStringContainsString('g.setup_placeholder = 0', $service[0]['query']);
			self::assertStringNotContainsString('t.group_id', $service[0]['query']);

			$circuit = array_values(array_filter(
				$db->preparedCalls,
				static fn (array $call): bool => str_starts_with($call['query'], 'UPDATE %i t INNER JOIN %i a')
					&& 2 === count(array_filter($call['args'], static fn (mixed $arg): bool => 'circuit_overseer' === $arg))
			));
			self::assertCount(1, $circuit);
			self::assertSame(
				array('wp_clm_territories', 'wp_clm_territory_assignments', 'circuit_overseer', 'circuit_overseer'),
				$circuit[0]['args']
			);
			self::assertStringContainsString('t.allocation_group_id = NULL', $circuit[0]['query']);
			self::assertStringContainsString('a.date_completed IS NULL', $circuit[0]['query']);
			self::assertStringNotContainsString('t.group_id', $circuit[0]['query']);

			$queries = implode("\n", $db->queries);
			self::assertStringContainsString('LEFT JOIN %i t ON t.id = a.territory_id', $queries);
			self::assertStringContainsString('t.id IS NULL', $queries);
			self::assertStringContainsString('OR g.id IS NULL OR g.active <> 1', $queries);
			self::assertStringNotContainsString('a.assignee_type IN (%s,%s) AND (g.id', $queries);
			self::assertStringContainsString('a.id IS NOT NULL AND (g.id IS NULL OR g.active <> 1', $queries);
			self::assertStringContainsString('g.deleted_at IS NOT NULL', $queries);
			self::assertStringContainsString('g.setup_placeholder <> 0', $queries);
			self::assertStringContainsString('peer.date_completed IS NULL', $queries);
			self::assertStringContainsString('allocation_type NOT IN (%s,%s,%s,%s)', $queries);
			self::assertStringContainsString('allocation_type = %s AND (t.allocation_group_id IS NULL OR t.allocation_group_id < 1', $queries);
			self::assertStringContainsString('allocation_type <> %s AND t.allocation_group_id IS NOT NULL', $queries);
			self::assertContains('START TRANSACTION', $db->queries);
			self::assertContains('COMMIT', $db->queries);
			self::assertNotContains('ROLLBACK', $db->queries);

			$db = new InstallerBootstrapWpdb();
			$db->countResults = array('1');
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($migrate->invoke(null, '1.0.33', false));
			self::assertContains('ROLLBACK', $db->queries);
			self::assertFalse((bool) array_filter(
				$db->preparedCalls,
				static fn (array $call): bool => str_starts_with($call['query'], 'UPDATE %i SET allocation_type')
			));

			$db = new InstallerBootstrapWpdb();
			$db->countResults = array('0', '1');
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($migrate->invoke(null, '1.0.33', false));
			self::assertContains('ROLLBACK', $db->queries);
			self::assertNotContains('COMMIT', $db->queries);

			$db = new InstallerBootstrapWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($migrate->invoke(null, '1.0.34', false));
			self::assertSame(array(), $db->queries);

			$db = new InstallerBootstrapWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($migrate->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_schema_1_0_38_backfills_only_current_trackable_allocations_and_is_idempotent(): void {
		$original = $GLOBALS['wpdb'];
		$migrate = new ReflectionMethod(Installer::class, 'migrate_territory_allocation_cycles');
		$rows = array(
			array(
				'id' => 'territory-service',
				'allocation_type' => 'service_group',
				'allocation_group_id' => '4',
				'allocation_purpose' => 'field_service',
				'allocation_assigned_date' => '2026-08-01',
				'allocation_estimated_completion_date' => '2026-08-21',
			),
			array(
				'id' => 'territory-midweek',
				'allocation_type' => 'midweek_group',
				'allocation_group_id' => null,
				'allocation_purpose' => 'convention_campaign',
				'allocation_assigned_date' => null,
				'allocation_estimated_completion_date' => null,
			),
			array(
				'id' => 'territory-circuit',
				'allocation_type' => 'circuit_overseer',
				'allocation_group_id' => null,
				'allocation_purpose' => 'memorial_campaign',
				'allocation_assigned_date' => '2026-03-01',
				'allocation_estimated_completion_date' => '2026-03-31',
			),
		);

		try {
			$db = new TerritoryAllocationMigrationWpdb();
			$db->territoryRows = $rows;
			$GLOBALS['wpdb'] = $db;

			self::assertTrue($migrate->invoke(null, '1.0.37', false));
			$selection = array_values(array_filter(
				$db->preparedCalls,
				static fn (array $call): bool => str_contains($call['query'], 'FROM %i WHERE allocation_type <> %s')
			));
			self::assertCount(1, $selection);
			self::assertSame(array('wp_clm_territories', 'unassigned', 'active'), $selection[0]['args']);
			self::assertStringContainsString('status = %s', $selection[0]['query']);
			self::assertStringContainsString('is_exception = 0', $selection[0]['query']);

			$cycles = array_values(array_filter(
				$db->inserts,
				static fn (array $insert): bool => 'wp_clm_territory_allocation_cycles' === $insert['table']
			));
			self::assertCount(3, $cycles);
			$byTerritory = array_column(array_column($cycles, 'data'), null, 'territory_id');
			self::assertSame(4, $byTerritory['territory-service']['group_id']);
			self::assertSame('field_service', $byTerritory['territory-service']['allocation_purpose']);
			self::assertSame('2026-08-01', $byTerritory['territory-service']['assigned_date']);
			self::assertSame('2026-08-21', $byTerritory['territory-service']['estimated_completion_date']);
			self::assertNull($byTerritory['territory-midweek']['group_id']);
			self::assertSame('midweek_group', $byTerritory['territory-midweek']['allocation_type']);
			self::assertNull($byTerritory['territory-midweek']['assigned_date']);
			self::assertNull($byTerritory['territory-circuit']['group_id']);
			self::assertSame('circuit_overseer', $byTerritory['territory-circuit']['allocation_type']);
			foreach ($byTerritory as $cycle) {
				self::assertSame('in_progress', $cycle['status']);
				self::assertSame(1, $cycle['current_slot']);
				self::assertSame(1, $cycle['row_version']);
				self::assertNull($cycle['source_revision']);
				self::assertNull($cycle['progress_payload_encrypted']);
			}
			self::assertContains('COMMIT', $db->queries);
			self::assertNotContains('ROLLBACK', $db->queries);

			$cycleInsertCount = count($cycles);
			$auditInsertCount = count(array_filter(
				$db->inserts,
				static fn (array $insert): bool => 'territory.allocation_cycle.migrate' === ($insert['data']['action_name'] ?? null)
			));
			self::assertSame(3, $auditInsertCount);
			self::assertTrue($migrate->invoke(null, '1.0.37', false));
			self::assertCount($cycleInsertCount, array_filter(
				$db->inserts,
				static fn (array $insert): bool => 'wp_clm_territory_allocation_cycles' === $insert['table']
			));
			self::assertCount($auditInsertCount, array_filter(
				$db->inserts,
				static fn (array $insert): bool => 'territory.allocation_cycle.migrate' === ($insert['data']['action_name'] ?? null)
			));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_schema_1_0_38_rejects_a_conflicting_current_allocation_cycle(): void {
		$original = $GLOBALS['wpdb'];
		$migrate = new ReflectionMethod(Installer::class, 'migrate_territory_allocation_cycles');
		$db = new TerritoryAllocationMigrationWpdb();
		$db->territoryRows = array(
			array(
				'id' => 'territory-conflict',
				'allocation_type' => 'service_group',
				'allocation_group_id' => 3,
				'allocation_purpose' => 'field_service',
				'allocation_assigned_date' => '2026-08-01',
				'allocation_estimated_completion_date' => null,
			),
		);
		$db->currentCycles['territory-conflict'] = array(
			'allocation_type' => 'service_group',
			'group_id' => 3,
			'allocation_purpose' => 'memorial_campaign',
			'assigned_date' => '2026-08-01',
			'estimated_completion_date' => null,
		);
		$GLOBALS['wpdb'] = $db;

		try {
			self::assertFalse($migrate->invoke(null, '1.0.37', false));
			self::assertContains('ROLLBACK', $db->queries);
			self::assertNotContains('COMMIT', $db->queries);
			self::assertFalse((bool) array_filter(
				$db->inserts,
				static fn (array $insert): bool => 'wp_clm_territory_allocation_cycles' === $insert['table']
			));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_territory_allocation_backfill_rejects_open_circuit_assignments_without_historical_group_scope(): void {
		$original = $GLOBALS['wpdb'];
		$migrate = new ReflectionMethod(Installer::class, 'migrate_territory_allocations');
		try {
			foreach (array(null, 0) as $invalidGroup) {
				$db = new InstallerBootstrapWpdb();
				$db->deriveOpenAssignmentCount = true;
				$db->openAssignmentGroupId = $invalidGroup;
				$GLOBALS['wpdb'] = $db;

				self::assertFalse($migrate->invoke(null, '1.0.33', false));
				$preflight = array_values(array_filter(
					$db->preparedCalls,
					static fn (array $call): bool => str_contains($call['query'], 'a.assignee_type NOT IN')
				));
				self::assertCount(1, $preflight);
				self::assertSame(
					array(
						'wp_clm_territory_assignments',
						'wp_clm_territories',
						'wp_clm_groups',
						'group',
						'overseer',
						'circuit_overseer',
						'wp_clm_territory_assignments',
					),
					$preflight[0]['args']
				);
				self::assertStringContainsString('OR a.group_id IS NULL OR a.group_id < 1', $preflight[0]['query']);
				self::assertContains('ROLLBACK', $db->queries);
				self::assertFalse((bool) array_filter(
					$db->preparedCalls,
					static fn (array $call): bool => str_starts_with($call['query'], 'UPDATE %i SET allocation_type')
				));
			}

			$db = new InstallerBootstrapWpdb();
			$db->deriveOpenAssignmentCount = true;
			$db->openAssignmentGroupId = 6;
			$db->openAssignmentGroupIsActive = false;
			$GLOBALS['wpdb'] = $db;

			self::assertFalse($migrate->invoke(null, '1.0.33', false));
			$preflight = array_values(array_filter(
				$db->preparedCalls,
				static fn (array $call): bool => str_contains($call['query'], 'a.assignee_type NOT IN')
			));
			self::assertCount(1, $preflight);
			self::assertStringContainsString(' OR g.id IS NULL OR g.active <> 1', $preflight[0]['query']);
			self::assertStringNotContainsString('a.assignee_type IN (%s,%s) AND (g.id', $preflight[0]['query']);
			self::assertContains('ROLLBACK', $db->queries);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_global_boundary_scope_upgrade_explicitly_relaxes_legacy_not_null(): void {
		$db = new GlobalBoundaryScopeColumnWpdb();
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_global_boundary_scope_column');
		$method->invoke(null);

		self::assertSame('YES', $db->nullable);
		self::assertCount(3, $db->queries);
		self::assertTrue((bool) array_filter(
			$db->queries,
			static fn (string $query): bool => str_contains(
				$query,
				'ALTER TABLE `wp_clm_congregation_boundaries` MODIFY COLUMN group_id smallint(5) unsigned NULL'
			)
		));
	}

	public function test_global_boundary_scope_upgrade_skips_an_already_nullable_column(): void {
		$db = new GlobalBoundaryScopeColumnWpdb();
		$db->nullable = 'YES';
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_global_boundary_scope_column');
		$method->invoke(null);

		self::assertCount(1, $db->queries);
		self::assertFalse((bool) array_filter(
			$db->queries,
			static fn (string $query): bool => str_starts_with($query, 'ALTER TABLE')
		));
	}

	public function test_global_boundary_scope_upgrade_fails_closed_when_alteration_fails(): void {
		$db = new GlobalBoundaryScopeColumnWpdb();
		$db->failAlter = true;
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_global_boundary_scope_column');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('scope column could not be migrated safely');
		$method->invoke(null);
	}

	public function test_map_card_scope_upgrade_explicitly_relaxes_legacy_not_null(): void {
		$db = new TerritoryMapCardScopeColumnWpdb();
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_territory_map_card_scope_column');
		$method->invoke(null);

		self::assertSame('YES', $db->nullable);
		self::assertCount(3, $db->queries);
		self::assertTrue((bool) array_filter(
			$db->queries,
			static fn (string $query): bool => str_contains(
				$query,
				'ALTER TABLE `wp_clm_territory_map_cards` MODIFY COLUMN group_id smallint(5) unsigned NULL'
			)
		));
	}

	public function test_map_card_scope_upgrade_skips_an_already_nullable_column(): void {
		$db = new TerritoryMapCardScopeColumnWpdb();
		$db->nullable = 'YES';
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_territory_map_card_scope_column');
		$method->invoke(null);

		self::assertCount(1, $db->queries);
		self::assertFalse((bool) array_filter(
			$db->queries,
			static fn (string $query): bool => str_starts_with($query, 'ALTER TABLE')
		));
	}

	public function test_map_card_scope_upgrade_fails_closed_when_alteration_fails(): void {
		$db = new TerritoryMapCardScopeColumnWpdb();
		$db->failAlter = true;
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_territory_map_card_scope_column');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('map-card scope column could not be migrated safely');
		$method->invoke(null);
	}

	public function test_map_card_scope_upgrade_fails_closed_when_alteration_is_not_applied(): void {
		$db = new TerritoryMapCardScopeColumnWpdb();
		$db->ignoreAlter = true;
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_territory_map_card_scope_column');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('map-card scope column migration could not be verified');
		$method->invoke(null);
	}

	public function test_global_boundary_migration_preserves_a_namespaced_legacy_shape(): void {
		$id = 'territory-boundary-1';
		$geometry = array(
			'coordinates' => array(
				array('lat' => -29.86935002, 'lng' => 10.82178999),
				array('lat' => -29.86917370, 'lng' => 10.82668321),
				array('lat' => -29.87000000, 'lng' => 10.82400000),
			),
		);
		$db = new GlobalBoundaryMigrationWpdb(
			array(
				'id' => $id,
				'group_id' => 7,
				'scope_key' => 'congregation',
				'geometry_encrypted' => Security::encrypt_json($geometry, 'territory.geometry', $id, 7),
				'coordinates' => null,
				'key_id' => 'unit-test-key',
			)
		);
		$GLOBALS['wpdb'] = $db;

		$migrate = new ReflectionMethod(Installer::class, 'migrate_global_congregation_boundary');
		$migrate->invoke(null, '1.0.29', false);

		self::assertNull($db->row['group_id']);
		self::assertSame('congregation', $db->row['scope_key']);
		self::assertNull($db->row['coordinates']);
		self::assertSame(
			$geometry,
			Security::decrypt_json((string) $db->row['geometry_encrypted'], 'territory.geometry', $id, null)
		);
		self::assertCount(1, $db->auditRows);
		self::assertSame('territory.boundary.global_scope_migrate', $db->auditRows[0]['action_name']);
		self::assertNull($db->auditRows[0]['actor_group_id']);
	}

	public function test_global_boundary_migration_accepts_list_cleartext_and_treats_blank_as_empty(): void {
		$migrate = new ReflectionMethod(Installer::class, 'migrate_global_congregation_boundary');
		$list = array(
			array('lat' => -29.86935002, 'lng' => 10.82178999),
			array('lat' => -29.86917370, 'lng' => 10.82668321),
			array('lat' => -29.87000000, 'lng' => 10.82400000),
		);
		$cases = array(
			array(null, array()),
			array('', array()),
			array(" \n\t ", array()),
			array(wp_json_encode($list), $list),
		);
		foreach ($cases as $index => [$coordinates, $expected]) {
			$id = 'legacy-cleartext-' . $index;
			$db = new GlobalBoundaryMigrationWpdb(
				array(
					'id' => $id,
					'group_id' => 7,
					'scope_key' => 'congregation',
					'geometry_encrypted' => '',
					'coordinates' => $coordinates,
					'key_id' => 'unit-test-key',
				)
			);
			$GLOBALS['wpdb'] = $db;

			$migrate->invoke(null, '1.0.29', false);

			self::assertNull($db->row['group_id']);
			self::assertNull($db->row['coordinates']);
			self::assertSame(
				array('coordinates' => $expected),
				Security::decrypt_json((string) $db->row['geometry_encrypted'], 'territory.geometry', $id, null)
			);
		}
	}

	public function test_global_boundary_migration_rejects_malformed_or_non_list_cleartext_without_discarding_it(): void {
		$migrate = new ReflectionMethod(Installer::class, 'migrate_global_congregation_boundary');
		foreach (array('{malformed', '{"lat":-29.8,"lng":10.8}', '{}') as $coordinates) {
			$original = array(
				'id' => 'legacy-invalid-' . substr(hash('sha256', $coordinates), 0, 16),
				'group_id' => 7,
				'scope_key' => 'congregation',
				'geometry_encrypted' => '',
				'coordinates' => $coordinates,
				'key_id' => 'unit-test-key',
			);
			$db = new GlobalBoundaryMigrationWpdb($original);
			$GLOBALS['wpdb'] = $db;

			// Reported rather than thrown: this runs on plugins_loaded, so the
			// caller defers the upgrade and leaves WordPress reachable.
			self::assertFalse($migrate->invoke(null, '1.0.29', false));

			self::assertSame($original, $db->row);
			self::assertSame(array(), $db->auditRows);
		}
	}

	public function test_support_role_collation_verification_covers_live_and_revision_rows(): void {
		$source = self::method_source(Installer::class, 'ensure_exact_support_role_column');

		self::assertStringContainsString(
			"array( 'support_assignments', 'support_revision_assignments' )",
			$source
		);
		self::assertSame(2, substr_count($source, 'CHARACTER_SET_NAME, COLLATION_NAME'));
		self::assertStringContainsString(
			'ALTER TABLE %i MODIFY COLUMN role varchar(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
			$source
		);
	}

	public function test_retired_sensitive_unlock_metadata_cleanup_is_verified_and_retryable(): void {
		$original = $GLOBALS['wpdb'];
		$cleanup = new ReflectionMethod(Installer::class, 'remove_legacy_sensitive_unlock_state');
		try {
			$db = new LegacyUnlockCleanupWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($cleanup->invoke(null, '1.0.16'));
			self::assertCount(2, $db->queries);
			self::assertStringContainsString('DELETE FROM wp_usermeta', $db->queries[0]);
			self::assertStringContainsString('clm_sensitive_failure_state', $db->queries[0]);
			self::assertStringContainsString('SELECT COUNT(*)', $db->queries[1]);

			$db->queries = array();
			self::assertTrue($cleanup->invoke(null, '1.0.18'));
			self::assertCount(2, $db->queries);

			$db->queries = array();
			self::assertTrue($cleanup->invoke(null, '1.0.19'));
			self::assertSame(array(), $db->queries);

			$db->queries = array();
			self::assertTrue($cleanup->invoke(null, '0'));
			self::assertCount(2, $db->queries, 'An unversioned existing schema must still remove retired metadata.');

			$db = new LegacyUnlockCleanupWpdb();
			$db->failDelete = true;
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($cleanup->invoke(null, '1.0.16'));

			$db = new LegacyUnlockCleanupWpdb();
			$db->remaining = '1';
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($cleanup->invoke(null, '1.0.16'));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_upgrade_revokes_legacy_admin_and_unbound_mobile_access_and_verifies_the_result(): void {
		$original = $GLOBALS['wpdb'];
		$cleanup = new ReflectionMethod(Installer::class, 'revoke_unbound_mobile_access');
		try {
			$db = new LegacyMobileCleanupWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($cleanup->invoke(null, '1.0.18', false));
			self::assertCount(4, $db->queries);
			self::assertStringContainsString('UPDATE wp_clm_mobile_pairing_grants', $db->queries[0]);
			self::assertStringContainsString('issuer_session_hash IS NULL', $db->queries[0]);
			self::assertStringContainsString('UPDATE wp_clm_mobile_devices', $db->queries[1]);
			self::assertStringContainsString('(mode = admin OR issuer_session_hash IS NULL)', $db->queries[1]);
			self::assertStringContainsString('issuer_session_hash IS NULL', $db->queries[1]);
			self::assertStringContainsString('SELECT COUNT(*) FROM wp_clm_mobile_pairing_grants', $db->queries[2]);
			self::assertStringContainsString('SELECT COUNT(*) FROM wp_clm_mobile_devices', $db->queries[3]);
			self::assertStringContainsString('(mode = admin OR issuer_session_hash IS NULL)', $db->queries[3]);

			$db->queries = array();
			self::assertTrue($cleanup->invoke(null, '1.0.24', false));
			self::assertCount(4, $db->queries, 'The participant binding migration must run for every pre-1.0.25 schema.');

			$db->queries = array();
			self::assertTrue($cleanup->invoke(null, '1.0.25', false));
			self::assertSame(array(), $db->queries);

			$db->queries = array();
			self::assertTrue($cleanup->invoke(null, '1.0.26', false));
			self::assertSame(array(), $db->queries);

			self::assertTrue($cleanup->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);

			$db = new LegacyMobileCleanupWpdb();
			$db->failTable = 'mobile_pairing_grants';
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($cleanup->invoke(null, '1.0.18', false));

			$db = new LegacyMobileCleanupWpdb();
			$db->remainingDevices = '1';
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($cleanup->invoke(null, '1.0.18', false));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_upgrade_widens_legacy_group_overseer_device_scopes_once(): void {
		$original = $GLOBALS['wpdb'];
		$migrate = new ReflectionMethod(Installer::class, 'migrate_group_overseer_device_scopes');
		$current = implode(' ', (new ReflectionClassConstant(Mobile::class, 'GROUP_OVERSEER_DEVICE_SCOPES'))->getValue());
		try {
			$db = new LegacyMobileCleanupWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($migrate->invoke(null, '1.0.45', false));
			self::assertCount(2, $db->queries);
			self::assertStringContainsString('UPDATE wp_clm_mobile_pairing_grants SET scopes = ' . $current, $db->queries[0]);
			self::assertStringContainsString('scopes = session:self territories:cards:read AND consumed_at IS NULL', $db->queries[0]);
			self::assertStringContainsString('UPDATE wp_clm_mobile_devices SET scopes = ' . $current, $db->queries[1]);
			self::assertStringContainsString('scopes = session:self territories:cards:read AND revoked_at IS NULL', $db->queries[1]);

			$db->queries = array();
			self::assertTrue($migrate->invoke(null, '1.0.46', false));
			self::assertTrue($migrate->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);

			$db = new LegacyMobileCleanupWpdb();
			$db->failTable = 'mobile_devices';
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($migrate->invoke(null, '1.0.45', false));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	/** Schema 1.0.60: logins that are still live stop expiring; disconnected and expired ones are left alone. */
	public function test_upgrade_makes_live_mobile_logins_last_until_they_are_disconnected_once(): void {
		$original = $GLOBALS['wpdb'];
		$migrate = new ReflectionMethod(Installer::class, 'extend_mobile_logins');
		try {
			$db = new LegacyMobileCleanupWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($migrate->invoke(null, '1.0.59', false));
			self::assertCount(2, $db->queries);
			self::assertStringStartsWith('UPDATE wp_clm_mobile_devices SET refresh_expires_at = 9999-12-31 23:59:59, updated_at = ', $db->queries[0]);
			self::assertStringContainsString(' WHERE revoked_at IS NULL AND refresh_expires_at >= ', $db->queries[0]);
			self::assertStringStartsWith('UPDATE wp_clm_mobile_devices SET refresh_recovery_until = 9999-12-31 23:59:59 WHERE revoked_at IS NULL AND refresh_recovery_until >= ', $db->queries[1]);

			$db->queries = array();
			self::assertTrue($migrate->invoke(null, '1.0.60', false));
			self::assertTrue($migrate->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);

			$db = new LegacyMobileCleanupWpdb();
			$db->failTable = 'mobile_devices';
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($migrate->invoke(null, '1.0.59', false));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
		foreach (array('maybe_upgrade', 'install_site') as $method) {
			$source = self::method_source(Installer::class, $method);
			$extend = strpos($source, 'if ( ! self::extend_mobile_logins( $installed, $fresh_install ) )');
			$persist = strpos($source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
			self::assertIsInt($extend, $method);
			self::assertIsInt($persist, $method);
			self::assertLessThan($persist, $extend, $method);
		}
	}

	/** Schema 1.0.69: existing push subscriptions take their inbox choice from their assignment choice, once. */
	public function test_upgrade_copies_the_assignment_push_choice_to_the_inbox_choice_once(): void {
		$original = $GLOBALS['wpdb'];
		$migrate = new ReflectionMethod(Installer::class, 'copy_inbox_push_choice');
		try {
			$db = new LegacyMobileCleanupWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($migrate->invoke(null, '1.0.68', false));
			self::assertSame(array('UPDATE wp_clm_web_push_subscriptions SET notify_inbox = notify_assignments'), $db->queries);

			$db->queries = array();
			self::assertTrue($migrate->invoke(null, '1.0.69', false));
			self::assertTrue($migrate->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);

			$db = new LegacyMobileCleanupWpdb();
			$db->failTable = 'web_push_subscriptions';
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($migrate->invoke(null, '1.0.68', false));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
		foreach (array('maybe_upgrade', 'install_site') as $method) {
			$source = self::method_source(Installer::class, $method);
			$schema = strpos($source, 'self::install_schema();');
			$copy = strpos($source, 'if ( ! self::copy_inbox_push_choice( $installed, $fresh_install ) )');
			$persist = strpos($source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
			self::assertIsInt($schema, $method);
			self::assertIsInt($copy, $method);
			self::assertIsInt($persist, $method);
			self::assertLessThan($copy, $schema, $method);
			self::assertLessThan($persist, $copy, $method);
		}
	}

	/** Schema 1.0.70: existing shepherding calls backfill into shepherding_call_households once. */
	public function test_upgrade_backfills_shepherding_call_households_once(): void {
		$original = $GLOBALS['wpdb'];
		$migrate = new ReflectionMethod(Installer::class, 'migrate_shepherding_call_households');
		try {
			$db = new LegacyMobileCleanupWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($migrate->invoke(null, '1.0.69', false));
			self::assertSame(
				array("INSERT IGNORE INTO wp_clm_shepherding_call_households (id, call_id, participant_id) SELECT UUID(), c.id, c.household_participant_id FROM wp_clm_shepherding_calls c LEFT JOIN wp_clm_shepherding_call_households h ON h.call_id = c.id WHERE h.id IS NULL AND c.household_participant_id <> ''"),
				$db->queries
			);

			$db->queries = array();
			self::assertTrue($migrate->invoke(null, '1.0.70', false));
			self::assertTrue($migrate->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);

			$db = new LegacyMobileCleanupWpdb();
			$db->failTable = 'shepherding_call_households';
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($migrate->invoke(null, '1.0.69', false));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
		foreach (array('maybe_upgrade', 'install_site') as $method) {
			$source = self::method_source(Installer::class, $method);
			$schema = strpos($source, 'self::install_schema();');
			$backfill = strpos($source, 'if ( ! self::migrate_shepherding_call_households( $installed, $fresh_install ) )');
			$persist = strpos($source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
			self::assertIsInt($schema, $method);
			self::assertIsInt($backfill, $method);
			self::assertIsInt($persist, $method);
			self::assertLessThan($backfill, $schema, $method);
			self::assertLessThan($persist, $backfill, $method);
		}
	}

	/**
	 * Schema 1.0.89: what people see now stays. Every month from this one on that has names
	 * counts as published; one without names, and every month of a new site, starts as a draft.
	 */
	public function test_upgrade_marks_the_months_that_have_names_as_published_once(): void {
		$now      = $GLOBALS['clm_test_now'] ?? null;
		$timezone = $GLOBALS['clm_test_timezone'] ?? null;
		$step     = new ReflectionMethod(Installer::class, 'publish_existing_schedule_months');
		// Wednesday 2 January 2030. Its week began on Monday 31 December, so December is the current month.
		$GLOBALS['clm_test_now']      = '2030-01-02 12:00:00';
		$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
		$rows = array(
			// A join on meeting_parts is the midweek read; the other read of a week is the support roster's.
			'meeting_parts'                => array(
				array('week_date' => 'DECEMBER 6', 'month' => '12', 'year' => '2029'),
				array('week_date' => 'JANUARY 10', 'month' => '1', 'year' => '2030'),
				array('week_date' => 'JANUARY 17', 'month' => '1', 'year' => '2030'),
				array('week_date' => 'NOVEMBER 15', 'month' => '11', 'year' => '2029'),
			),
			// This Thursday belongs to the month of its Monday.
			'support_assignments'          => array(array('week_date' => 'JANUARY 3', 'month' => '1', 'year' => '2030')),
			'service_schedule_assignments' => array(
				array('kind' => 'cart_group', 'assignment_date' => '2030-03-02'),
				array('kind' => 'first_week_afternoon_lead', 'assignment_date' => '2030-03-01'),
			),
			'public_talks'                 => array(array('date' => '2030-02-02'), array('date' => '2029-10-07')),
			'watchtower_conductors'        => array(array('starts_on' => '2030-05-27')),
		);
		$expected = array('midweek:2029-12', 'midweek:2030-01', 'publicTalks:2030-01', 'publicTalks:2030-05', 'service:2030-02', 'service:2030-03', 'support:2029-12');
		$months   = static function (SchedulePublicationUpgradeWpdb $db): array {
			$keys = array_keys($db->published);
			sort($keys);
			return $keys;
		};
		try {
			$db = new SchedulePublicationUpgradeWpdb();
			$db->rows = $rows;
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($step->invoke(null, '1.0.88', false));
			self::assertSame($expected, $months($db));
			self::assertSame(array('START TRANSACTION', 'COMMIT'), $db->transaction);

			// The same step again, as after an upgrade that stopped later on: a month keeps its first day.
			$first = $db->published;
			$GLOBALS['clm_test_now'] = '2030-01-03 12:00:00';
			self::assertTrue($step->invoke(null, '1.0.88', false));
			self::assertSame($first, $db->published);

			// Of several pinned notices the newest stays pinned, in the same transaction.
			$db = new SchedulePublicationUpgradeWpdb();
			$db->rows = array('announcements' => array(array('id' => 'n-new', 'is_pinned' => '1'), array('id' => 'n-plain', 'is_pinned' => '0'), array('id' => 'n-old', 'is_pinned' => '1')));
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($step->invoke(null, '1.0.88', false));
			self::assertSame(array('n-old' => 0), $db->pins);
			self::assertSame(array('START TRANSACTION', 'COMMIT'), $db->transaction);

			// Never again on a site that has it, and not on a new site: there every month starts as a draft.
			$db = new SchedulePublicationUpgradeWpdb();
			$db->rows = $rows;
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($step->invoke(null, '1.0.89', false));
			self::assertTrue($step->invoke(null, '0', true));
			self::assertSame(array(), $db->published);
			self::assertSame(array(), $db->transaction);

			// A table that cannot be read, or a month that cannot be saved, leaves the upgrade for the next try.
			foreach (array('wp_clm_assignments', 'wp_clm_support_assignments', 'wp_clm_service_schedule_assignments', 'wp_clm_public_talks', 'wp_clm_watchtower_conductors', 'schedule_publications', 'wp_clm_announcements') as $table) {
				$db = new SchedulePublicationUpgradeWpdb();
				$db->rows = $rows;
				$db->failTable = $table;
				$GLOBALS['wpdb'] = $db;
				self::assertFalse($step->invoke(null, '1.0.88', false), $table);
				// What was written before the notices could not be read goes with the transaction.
				self::assertSame('wp_clm_announcements' === $table ? $expected : array(), $months($db), $table);
				self::assertSame(array('START TRANSACTION', 'ROLLBACK'), $db->transaction, $table);
			}
		} finally {
			foreach (array('clm_test_now' => $now, 'clm_test_timezone' => $timezone) as $key => $value) {
				if (null === $value) {
					unset($GLOBALS[$key]);
				} else {
					$GLOBALS[$key] = $value;
				}
			}
		}
		foreach (array('maybe_upgrade', 'install_site') as $method) {
			$source = self::method_source(Installer::class, $method);
			$schema = strpos($source, 'self::install_schema();');
			$publish = strpos($source, 'if ( ! self::publish_existing_schedule_months( $installed, $fresh_install ) )');
			$persist = strpos($source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
			self::assertIsInt($schema, $method);
			self::assertIsInt($publish, $method);
			self::assertIsInt($persist, $method);
			self::assertLessThan($publish, $schema, $method);
			self::assertLessThan($persist, $publish, $method);
		}
	}

	/**
	 * Schema 1.0.74: each device's assignment choice becomes its report choice once. A site
	 * already on 1.0.73 (auxiliary pioneer hours) still has this step to run.
	 */
	public function test_report_push_choice_is_copied_from_a_site_on_the_step_before(): void {
		$original = $GLOBALS['wpdb'];
		$copy     = new ReflectionMethod(Installer::class, 'copy_reports_push_choice');
		try {
			$db = new LegacyMobileCleanupWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($copy->invoke(null, '1.0.73', false));
			self::assertSame(array('UPDATE wp_clm_web_push_subscriptions SET notify_reports = notify_assignments'), $db->queries);

			$db->queries = array();
			self::assertTrue($copy->invoke(null, '1.0.74', false));
			self::assertTrue($copy->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	/**
	 * Schema 1.0.73: a continuous auxiliary pioneer ticked through an approved application gets
	 * that application's month as the stored start (it must outlive the application, which is
	 * deleted after two years); one ticked by hand gets the month of the upgrade.
	 */
	public function test_upgrade_gives_hand_ticked_continuous_auxiliary_pioneers_the_upgrade_month_once(): void {
		$original = $GLOBALS['wpdb'];
		$now      = $GLOBALS['clm_test_now'] ?? null;
		$timezone = $GLOBALS['clm_test_timezone'] ?? null;
		$backfill = new ReflectionMethod(Installer::class, 'backfill_continuous_auxiliary_since');
		try {
			// 31 December, 23:30 in Johannesburg: December there, whatever UTC says.
			$GLOBALS['clm_test_now']      = '2026-12-31 23:30:00';
			$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
			$db = new LegacyMobileCleanupWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($backfill->invoke(null, '1.0.72', false));
			self::assertSame(
				array(
					"UPDATE wp_clm_participants AS p SET p.continuous_auxiliary_since = (SELECT LEAST(MAX(a.year * 100 + a.month), 202612) FROM wp_clm_auxiliary_pioneer_applications AS a WHERE a.participant_id = p.id AND a.status = 'approved' AND a.continuous = 1 AND a.continuous_applied_at IS NOT NULL) WHERE p.is_continuous_auxiliary = 1 AND p.continuous_auxiliary_since IS NULL AND EXISTS (SELECT 1 FROM wp_clm_auxiliary_pioneer_applications AS b WHERE b.participant_id = p.id AND b.status = 'approved' AND b.continuous = 1 AND b.continuous_applied_at IS NOT NULL)",
					'UPDATE wp_clm_participants SET continuous_auxiliary_since = 202612 WHERE is_continuous_auxiliary = 1 AND continuous_auxiliary_since IS NULL',
				),
				$db->queries
			);

			// Not again once the step is done, and never on a new installation.
			$db->queries = array();
			self::assertTrue($backfill->invoke(null, '1.0.73', false));
			self::assertTrue($backfill->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);

			$db = new LegacyMobileCleanupWpdb();
			$db->failTable = 'clm_participants';
			$GLOBALS['wpdb'] = $db;
			self::assertFalse($backfill->invoke(null, '1.0.72', false));
			self::assertCount(1, $db->queries, 'The upgrade month is not given out when the application months could not be stored.');
		} finally {
			$GLOBALS['wpdb'] = $original;
			foreach (array('clm_test_now' => $now, 'clm_test_timezone' => $timezone) as $key => $value) {
				if (null === $value) {
					unset($GLOBALS[$key]);
				} else {
					$GLOBALS[$key] = $value;
				}
			}
		}
		foreach (array('maybe_upgrade', 'install_site') as $method) {
			$source = self::method_source(Installer::class, $method);
			$schema = strpos($source, 'self::install_schema();');
			$step = strpos($source, 'if ( ! self::backfill_continuous_auxiliary_since( $installed, $fresh_install ) )');
			$persist = strpos($source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
			self::assertIsInt($schema, $method);
			self::assertIsInt($step, $method);
			self::assertIsInt($persist, $method);
			self::assertLessThan($step, $schema, $method);
			self::assertLessThan($persist, $step, $method);
		}
		$installer = (string) file_get_contents(dirname(__DIR__) . '/src/Installer.php');
		self::assertStringContainsString('continuous_auxiliary_since mediumint(8) unsigned NULL,', $installer);
	}

	/** Schema 1.0.91: whoever has “Do not use for meeting parts” already goes to 0% auto-fill, once. */
	public function test_upgrade_sets_the_frequency_of_excluded_publishers_to_zero_once(): void {
		$original = $GLOBALS['wpdb'];
		$step     = new ReflectionMethod(Installer::class, 'stop_auto_fill_for_excluded');
		try {
			$db = new LegacyMobileCleanupWpdb();
			$GLOBALS['wpdb'] = $db;
			self::assertTrue($step->invoke(null, '1.0.90', false));
			self::assertSame(
				array('UPDATE wp_clm_participants SET recommendation_percentage = 0 WHERE is_excluded_from_meeting_parts = 1 AND recommendation_percentage <> 0'),
				$db->queries
			);

			$db->queries = array();
			self::assertTrue($step->invoke(null, '1.0.91', false));
			self::assertTrue($step->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);

			$db->failTable = 'clm_participants';
			self::assertFalse($step->invoke(null, '1.0.90', false));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
		foreach (array('maybe_upgrade', 'install_site') as $method) {
			$source  = self::method_source(Installer::class, $method);
			$schema  = strpos($source, 'self::install_schema();');
			$set     = strpos($source, 'if ( ! self::stop_auto_fill_for_excluded( $installed, $fresh_install ) )');
			$persist = strpos($source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
			self::assertIsInt($schema, $method);
			self::assertIsInt($set, $method);
			self::assertIsInt($persist, $method);
			self::assertLessThan($set, $schema, $method);
			self::assertLessThan($persist, $set, $method);
		}
	}

	/**
	 * Schema 1.0.76: backfill opaque request_id on pre-existing unread request
	 * notifications idempotently, skipping unreadable rows and leaving read or
	 * already-populated rows untouched.
	 */
	public function test_upgrade_backfills_unread_notification_request_ids_idempotently(): void {
		$original = $GLOBALS['wpdb'];
		$backfill = new ReflectionMethod(Installer::class, 'backfill_notification_request_ids');
		try {
			$pub_envelope = \CLM\OverseerSuite\Domain\Security::encrypt_json(
				array('title' => 'Publisher request', 'body' => 'Cannot do part.', 'requestId' => 'req-pub-1'),
				\CLM\OverseerSuite\Domain\Notifications::AEAD_PURPOSE,
				'notif-pub-1',
				null
			);
			$terr_envelope = \CLM\OverseerSuite\Domain\Security::encrypt_json(
				array('title' => 'Territory request', 'body' => 'Needs territory.', 'requestId' => 'req-terr-1'),
				\CLM\OverseerSuite\Domain\Notifications::AEAD_PURPOSE,
				'notif-terr-1',
				null
			);
			$read_envelope = \CLM\OverseerSuite\Domain\Security::encrypt_json(
				array('title' => 'Already read', 'body' => 'Old notice.', 'requestId' => 'req-read-1'),
				\CLM\OverseerSuite\Domain\Notifications::AEAD_PURPOSE,
				'notif-read-1',
				null
			);

			$db = new class($pub_envelope, $terr_envelope, $read_envelope) {
				public string $prefix = 'wp_';
				public string $last_error = '';
				public bool $failSelect = false;
				/** @var list<string> */
				public array $queries = array();
				/** @var array<string,array<string,mixed>> */
				public array $rows = array();

				public function __construct(string $pub, string $terr, string $read) {
					$this->rows = array(
						'notif-bad-1'  => array(
							'id'                => 'notif-bad-1',
							'kind'              => \CLM\OverseerSuite\Domain\Notifications::PUBLISHER_REQUEST,
							'read_at'           => null,
							'request_id'        => null,
							'payload_encrypted' => 'not-valid-ciphertext',
						),
						'notif-done-1' => array(
							'id'                => 'notif-done-1',
							'kind'              => \CLM\OverseerSuite\Domain\Notifications::PUBLISHER_REQUEST,
							'read_at'           => null,
							'request_id'        => 'req-already-set',
							'payload_encrypted' => 'unused',
						),
						'notif-pub-1'  => array(
							'id'                => 'notif-pub-1',
							'kind'              => \CLM\OverseerSuite\Domain\Notifications::PUBLISHER_REQUEST,
							'read_at'           => null,
							'request_id'        => null,
							'payload_encrypted' => $pub,
						),
						'notif-read-1' => array(
							'id'                => 'notif-read-1',
							'kind'              => \CLM\OverseerSuite\Domain\Notifications::PUBLISHER_REQUEST,
							'read_at'           => '2026-12-01 00:00:00',
							'request_id'        => null,
							'payload_encrypted' => $read,
						),
						'notif-terr-1' => array(
							'id'                => 'notif-terr-1',
							'kind'              => \CLM\OverseerSuite\Domain\Notifications::TERRITORY_REQUEST,
							'read_at'           => null,
							'request_id'        => null,
							'payload_encrypted' => $terr,
						),
					);
				}

				public function prepare(string $query, mixed ...$args): string {
					$index = 0;
					return (string) preg_replace_callback(
						'/%[isd]/',
						static function (array $match) use (&$index, $args): string {
							$value = $args[$index++] ?? '';
							return match ($match[0]) {
								'%i'    => (string) $value,
								'%d'    => (string) (int) $value,
								default => "'" . (string) $value . "'",
							};
						},
						$query
					);
				}

				/** @return list<array<string,mixed>>|null */
				public function get_results(string $query, string $output = 'OBJECT'): ?array {
					unset($output);
					$this->queries[] = $query;
					if ($this->failSelect) {
						$this->last_error = 'select failed';
						return null;
					}
					$after = 1 === preg_match("/AND id > '([^']*)'/", $query, $m) ? $m[1] : '';
					$out   = array();
					foreach ($this->rows as $row) {
						if (
							null === $row['read_at']
							&& null === $row['request_id']
							&& in_array($row['kind'], array(\CLM\OverseerSuite\Domain\Notifications::PUBLISHER_REQUEST, \CLM\OverseerSuite\Domain\Notifications::TERRITORY_REQUEST), true)
							&& strcmp((string) $row['id'], $after) > 0
						) {
							$out[] = array(
								'id'                => $row['id'],
								'payload_encrypted' => $row['payload_encrypted'],
							);
						}
					}
					usort($out, static fn(array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));
					return array_slice($out, 0, 500);
				}

				public function query(string $query): int|false {
					$this->queries[] = $query;
					if (1 === preg_match("/SET request_id = '([^']+)' WHERE id = '([^']+)' AND request_id IS NULL/", $query, $m)) {
						$id = $m[2];
						if (isset($this->rows[$id]) && null === $this->rows[$id]['request_id']) {
							$this->rows[$id]['request_id'] = $m[1];
							return 1;
						}
						return 0;
					}
					return 0;
				}
			};

			$GLOBALS['wpdb'] = $db;
			self::assertTrue($backfill->invoke(null, '1.0.75', false));
			self::assertSame('req-pub-1', $db->rows['notif-pub-1']['request_id']);
			self::assertSame('req-terr-1', $db->rows['notif-terr-1']['request_id']);
			self::assertSame('req-already-set', $db->rows['notif-done-1']['request_id']);
			self::assertNull($db->rows['notif-bad-1']['request_id']);
			self::assertNull($db->rows['notif-read-1']['request_id']);

			// Idempotent rerun: only the unreadable row remains NULL, so 0 UPDATEs run.
			$db->queries = array();
			self::assertTrue($backfill->invoke(null, '1.0.75', false));
			$updates = array_filter($db->queries, static fn(string $q): bool => str_starts_with($q, 'UPDATE '));
			self::assertSame(array(), $updates);

			// Skipped when already at 1.0.76 or on a fresh install.
			$db->queries = array();
			self::assertTrue($backfill->invoke(null, '1.0.76', false));
			self::assertTrue($backfill->invoke(null, '0', true));
			self::assertSame(array(), $db->queries);

			// Fails closed when database read errors.
			$db->failSelect = true;
			self::assertFalse($backfill->invoke(null, '1.0.75', false));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}

		foreach (array('maybe_upgrade', 'install_site') as $method) {
			$source  = self::method_source(Installer::class, $method);
			$schema  = strpos($source, 'self::install_schema();');
			$step    = strpos($source, 'if ( ! self::backfill_notification_request_ids( $installed, $fresh_install ) )');
			$persist = strpos($source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
			self::assertIsInt($schema, $method);
			self::assertIsInt($step, $method);
			self::assertIsInt($persist, $method);
			self::assertLessThan($step, $schema, $method);
			self::assertLessThan($persist, $step, $method);
		}
		$installer = (string) file_get_contents(dirname(__DIR__) . '/src/Installer.php');
		self::assertStringContainsString('request_id varchar(64) NULL,', $installer);
		self::assertStringContainsString('KEY kind_request_unread (kind,request_id,read_at),', $installer);
	}

	public function test_upgrade_entry_points_verify_security_cleanup_before_persisting_the_version(): void {
		foreach (array('maybe_upgrade', 'install_site') as $method) {
			$source = self::method_source(Installer::class, $method);
			$mobileCleanup = strpos($source, 'if ( ! self::revoke_unbound_mobile_access( $installed, $fresh_install ) )');
			$mobileFailure = strpos($source, 'Legacy mobile access could not be revoked safely');
			$cleanup = strpos($source, 'if ( ! self::remove_legacy_sensitive_unlock_state( $installed ) )');
			$failure = strpos($source, 'Retired Congregation Assistant login-prompt metadata could not be removed');
			$persist = strpos($source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');

			self::assertIsInt($mobileCleanup, $method);
			self::assertIsInt($mobileFailure, $method);
			self::assertIsInt($cleanup, $method);
			self::assertIsInt($failure, $method);
			self::assertIsInt($persist, $method);
			self::assertLessThan($mobileFailure, $mobileCleanup, $method);
			self::assertLessThan($persist, $mobileFailure, $method);
			self::assertLessThan($failure, $cleanup, $method);
			self::assertLessThan($persist, $failure, $method);
		}
	}

	public function test_upgrade_entry_points_migrate_and_verify_roles_before_advancing_schema_version(): void {
		$upgrade = self::method_source(Installer::class, 'maybe_upgrade');
		$migrate = strpos($upgrade, 'Capabilities::install_and_migrate_role_policy( $installed, $fresh_install )');
		$defer = strpos($upgrade, "do_action( 'clm_overseer_internal_error', 'upgrade_deferred', 'role_policy' )");
		$deferReturn = strpos($upgrade, 'return false;', $defer);
		$persist = strpos($upgrade, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
		self::assertIsInt($migrate);
		self::assertIsInt($defer);
		self::assertIsInt($deferReturn);
		self::assertIsInt($persist);
		self::assertTrue($migrate < $defer && $defer < $deferReturn && $deferReturn < $persist);
		self::assertStringNotContainsString(
			'roles or existing access profiles could not be migrated and verified',
			$upgrade
		);

		$activation = self::method_source(Installer::class, 'install_site');
		$activationMigrate = strpos($activation, 'Capabilities::install_and_migrate_role_policy( $installed, $fresh_install )');
		$activationFailure = strpos($activation, 'roles or existing access profiles could not be migrated and verified; the schema version was not advanced');
		$activationPersist = strpos($activation, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
		self::assertIsInt($activationMigrate);
		self::assertIsInt($activationFailure);
		self::assertIsInt($activationPersist);
		self::assertTrue($activationMigrate < $activationFailure && $activationFailure < $activationPersist);

		$policy = self::method_source(Capabilities::class, 'install_and_migrate_role_policy');
		$lock = strpos($policy, 'Access::with_provisioning_lock');
		$prepare = strpos($policy, 'self::prepare_role_policy_migration_roles()');
		$plan = strpos($policy, 'self::role_policy_migration_plan');
		$prepareLegacy = strpos($policy, 'self::prepare_legacy_role_policy_roles()');
		$apply = strpos($policy, 'self::apply_role_policy_migration');
		$verify = strpos($policy, 'self::role_policy_users_are_reconciled()', $apply);
		$install = strpos($policy, 'self::install()', $verify);
		self::assertIsInt($lock);
		self::assertIsInt($plan);
		self::assertIsInt($prepare);
		self::assertIsInt($prepareLegacy);
		self::assertIsInt($install);
		self::assertIsInt($apply);
		self::assertIsInt($verify);
		self::assertTrue($lock < $prepare && $prepare < $plan && $plan < $prepareLegacy && $prepareLegacy < $apply && $apply < $verify && $verify < $install);
	}

	public function test_purge_retains_retry_options_until_role_and_capability_cleanup_succeeds(): void {
		$source = self::method_source(Installer::class, 'purge_site_under_schema_lock');
		$cleanup = strpos($source, 'Capabilities::uninstall();');
		$versionOption = strpos($source, 'delete_option( self::DB_VERSION_OPTION )');
		$purgeOption = strpos($source, 'delete_option( self::PURGE_OPTION )');

		self::assertIsInt($cleanup);
		self::assertIsInt($versionOption);
		self::assertIsInt($purgeOption);
		self::assertLessThan($versionOption, $cleanup);
		self::assertLessThan($purgeOption, $cleanup);
	}

	public function test_activation_and_purge_obey_the_lifecycle_then_abuse_store_lock_order(): void {
		$activate = self::method_source(Installer::class, 'activate');
		$shutdownGuard = strpos($activate, 'register_shutdown_function(');
		$lifecycleLock = strpos($activate, 'self::with_schema_lock(');
		$armed = strpos($activate, '$activation_phase->armed = true');
		$phase = strpos($activate, 'self::run_activation_phase(');
		$disarmed = strpos($activate, '$activation_phase->armed = false', $armed);
		$install = strpos($activate, 'self::install_site( $activating_user_id )');
		$schedule = strpos($activate, 'Jobs::activate()');
		$audit = strpos($activate, "Audit::log( 'plugin.activated'");
		$enableAbuseStore = strpos($activate, 'Abuse_Control_Store::activate();');
		self::assertIsInt($shutdownGuard);
		self::assertIsInt($lifecycleLock);
		self::assertIsInt($armed);
		self::assertIsInt($phase);
		self::assertIsInt($disarmed);
		self::assertIsInt($install);
		self::assertIsInt($schedule);
		self::assertIsInt($audit);
		self::assertIsInt($enableAbuseStore);
		self::assertTrue($shutdownGuard < $lifecycleLock && $lifecycleLock < $armed && $armed < $phase && $phase < $disarmed);
		self::assertTrue($lifecycleLock < $install && $install < $schedule && $schedule < $audit && $audit < $enableAbuseStore);
		$shutdownPath = substr($activate, $shutdownGuard, $lifecycleLock - $shutdownGuard);
		self::assertStringContainsString('self::compensate_failed_activation( $activating_user_id )', $shutdownPath);
		$auditFailurePath = substr($activate, $audit, $enableAbuseStore - $audit);
		self::assertStringContainsString('throw new \\RuntimeException(', $auditFailurePath);
		self::assertStringNotContainsString('wp_die(', $auditFailurePath);

		$installation = self::method_source(Installer::class, 'install_site');
		self::assertStringNotContainsString("Audit::log( 'plugin.activated'", $installation);
		self::assertStringNotContainsString('Abuse_Control_Store::activate();', $installation);
		$cleanup = self::method_source(Installer::class, 'compensate_failed_activation');
		self::assertStringContainsString("Audit::log( 'plugin.activation_failed'", $cleanup);
		self::assertStringContainsString('Jobs::deactivate()', $cleanup);

		$purge = self::method_source(Installer::class, 'purge_site');
		self::assertStringContainsString('self::with_schema_lock(', $purge);
		self::assertStringContainsString('self::persisted_purge_requested()', $purge);
		self::assertStringContainsString('self::purge_site_under_schema_lock();', $purge);
		$lockedPurge = self::method_source(Installer::class, 'purge_site_under_schema_lock');
		$jobs = strpos($lockedPurge, 'Jobs::deactivate()');
		$abuseStore = strpos($lockedPurge, 'Abuse_Control_Store::purge_all();');
		$privateMedia = strpos($lockedPurge, 'Private_Media::with_site_storage_lock(');
		self::assertIsInt($jobs);
		self::assertIsInt($abuseStore);
		self::assertIsInt($privateMedia);
		self::assertTrue($jobs < $abuseStore && $abuseStore < $privateMedia);
	}

	public function test_first_run_bootstrap_requires_both_access_tables_to_be_verifiably_empty(): void {
		foreach (
			array(
				array('counts' => array('0', '0'), 'expected' => true),
				array('counts' => array('1'), 'expected' => false),
				array('counts' => array('0', '1'), 'expected' => false),
				array('counts' => array(null), 'expected' => false),
				array('counts' => array('invalid'), 'expected' => false),
			) as $case
		) {
			$db = new InstallerBootstrapWpdb();
			$db->countResults = $case['counts'];
			$GLOBALS['wpdb'] = $db;
			self::assertSame($case['expected'], Installer::bootstrap_tables_are_empty());
		}
	}

	public function test_legacy_recovery_accepts_any_number_of_verified_placeholders(): void {
		foreach (array(0, 1, 3, 8, 21) as $placeholderCount) {
			$db = new InstallerBootstrapWpdb();
			$db->groupPlaceholderFlags = array_fill(0, $placeholderCount, 1);
			$GLOBALS['wpdb'] = $db;

			self::assertTrue(
				Installer::bootstrap_access_is_unconfigured(),
				'Only the setup_placeholder marker, not a fixed group count, may identify legacy placeholders.'
			);
			self::assertCount(2, $db->queries);
			self::assertStringContainsString('setup_placeholder = 0', $db->queries[0]);
		}
	}

	public function test_legacy_recovery_denies_any_real_group_scope_history_or_unverifiable_count(): void {
		$db = new InstallerBootstrapWpdb();
		$db->groupPlaceholderFlags = array(1, 0, 1);
		$GLOBALS['wpdb'] = $db;
		self::assertFalse(Installer::bootstrap_access_is_unconfigured());
		self::assertCount(1, $db->queries, 'A real group must fail closed before consulting scope history.');

		$db = new InstallerBootstrapWpdb();
		$db->groupPlaceholderFlags = array(1, 1, 1);
		$db->scopeHistoryCount = 1;
		$GLOBALS['wpdb'] = $db;
		self::assertFalse(Installer::bootstrap_access_is_unconfigured());

		foreach (array(array(null), array('invalid'), array('0', null), array('0', 'invalid')) as $counts) {
			$db = new InstallerBootstrapWpdb();
			$db->countResults = $counts;
			$GLOBALS['wpdb'] = $db;
			self::assertFalse(Installer::bootstrap_access_is_unconfigured());
		}
	}

	public function test_legacy_recovery_retires_verified_automatic_scopes_without_a_fixed_group_count(): void {
		$method = new ReflectionMethod(Installer::class, 'retire_verified_legacy_bootstrap_scopes');
		foreach (
			array(
				array(7),
				array(42, 2, 19),
				array(255, 2, 42, 7, 19, 101, 63, 4096),
			) as $placeholderIds
		) {
			$db = new LegacyBootstrapScopeWpdb();
			$db->placeholderIds = $placeholderIds;
			$db->scopeRows = array_reverse(
				self::automatic_legacy_scope_rows(
					$placeholderIds,
					92,
					'2026-07-10 09:00:00',
					'2026-07-12 11:00:00'
				)
			);
			$GLOBALS['wpdb'] = $db;

			self::assertTrue(
				$method->invoke(null, 92),
				'An exact automatic scope batch must be recoverable regardless of placeholder count or row order.'
			);
			self::assertTrue($db->deleted);
			self::assertCount(1, $db->inserts, 'Retirement must leave one durable audit event.');
			self::assertSame('wp_clm_audit_log', $db->inserts[0]['table']);
			self::assertSame(92, $db->inserts[0]['data']['actor_user_id']);
			self::assertSame('success', $db->inserts[0]['data']['outcome']);
			self::assertStringContainsString('bootstrap', $db->inserts[0]['data']['action_name']);

			$start = self::event_position($db->events, 'query:START TRANSACTION');
			$delete = self::event_position_matching(
				$db->events,
				static fn (string $event): bool => str_starts_with($event, 'query:DELETE FROM') || str_starts_with($event, 'delete:')
			);
			$audit = self::event_position($db->events, 'insert:wp_clm_audit_log');
			$commit = self::event_position($db->events, 'query:COMMIT');
			$lockedReads = array_values(array_filter(
				$db->events,
				static fn (string $event): bool => str_starts_with($event, 'read:') && str_contains($event, 'FOR UPDATE')
			));
			$verification = self::event_position_matching(
				$db->events,
				static fn (string $event): bool => str_starts_with($event, 'read:')
					&& str_contains($event, 'wp_clm_overseer_groups')
					&& ! str_contains($event, 'FOR UPDATE'),
				$delete + 1
			);

			self::assertNotEmpty($lockedReads);
			self::assertTrue((bool) array_filter($lockedReads, static fn (string $event): bool => str_contains($event, 'wp_clm_groups')));
			self::assertTrue((bool) array_filter($lockedReads, static fn (string $event): bool => str_contains($event, 'wp_clm_overseer_groups')));
			self::assertLessThan($delete, $start);
			self::assertLessThan($audit, $delete);
			self::assertLessThan($verification, $delete);
			self::assertLessThan($commit, $audit);
			self::assertLessThan($commit, $verification);
		}
	}

	public function test_legacy_recovery_accepts_zero_scope_rows_without_deleting_or_auditing(): void {
		$db = new LegacyBootstrapScopeWpdb();
		$db->placeholderIds = array(2, 7, 42);
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Installer::class, 'retire_verified_legacy_bootstrap_scopes');

		self::assertTrue($method->invoke(null, 92));
		self::assertFalse($db->deleted);
		self::assertSame(array(), $db->inserts);
		self::assertFalse((bool) array_filter(
			$db->events,
			static fn (string $event): bool => str_contains($event, 'DELETE FROM') || str_starts_with($event, 'delete:')
		));
	}

	public function test_legacy_upgrade_retires_exact_installer_scopes_before_creating_the_actor_marker(): void {
		$db = new LegacyBootstrapScopeWpdb();
		$db->activationActor = '92';
		$db->placeholderIds = array(2, 7, 42);
		$db->scopeRows = self::automatic_legacy_scope_rows(
			$db->placeholderIds,
			92,
			'2026-07-10 09:00:00',
			'2026-07-12 11:00:00'
		);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_users'][92] = new WP_User(
			92,
			array('administrator'),
			array(
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::MANAGE_SECURITY => true,
			)
		);
		$initialize = new ReflectionMethod(Installer::class, 'maybe_initialize_legacy_bootstrap_access');

		self::assertTrue($initialize->invoke(null, '1.0.7'));
		self::assertTrue($db->deleted);
		self::assertSame(
			array('user_id' => 92, 'status' => 'awaiting_actor'),
			$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]
		);
	}

	public function test_legacy_recovery_leaves_altered_mixed_and_real_scope_sets_untouched(): void {
		$placeholderIds = array(2, 7, 42);
		$automatic = self::automatic_legacy_scope_rows(
			$placeholderIds,
			92,
			'2026-07-10 09:00:00',
			'2026-07-12 11:00:00'
		);
		$wrongActor = $automatic;
		foreach ($wrongActor as &$row) {
			$row['user_id'] = '93';
			$row['assigned_by'] = '93';
		}
		unset($row);
		$mixedActor = $automatic;
		$mixedActor[1]['user_id'] = '93';
		$mixedAssigner = $automatic;
		$mixedAssigner[1]['assigned_by'] = '93';
		$revoked = $automatic;
		$revoked[1]['revoked_at'] = '2026-07-12 12:00:00';
		$mixedCreationBatch = $automatic;
		$mixedCreationBatch[1]['created_at'] = '2026-07-10 09:00:01';
		$mixedAssignmentBatch = $automatic;
		$mixedAssignmentBatch[1]['assigned_at'] = '2026-07-12 11:00:01';
		$timeTravel = $automatic;
		$timeTravel[1]['assigned_at'] = '2026-07-09 11:00:00';
		$missingPlaceholderScope = array_slice($automatic, 0, 2);
		$realGroupScope = array_merge(
			$automatic,
			self::automatic_legacy_scope_rows(array(99), 92, '2026-07-10 09:00:00', '2026-07-12 11:00:00')
		);
		$duplicateScope = array($automatic[0], $automatic[1], $automatic[1], $automatic[2]);
		$malformedTimestamp = $automatic;
		$malformedTimestamp[1]['created_at'] = '';

		$cases = array(
			'other activation actor' => $wrongActor,
			'mixed scope owners' => $mixedActor,
			'non-self assigner' => $mixedAssigner,
			'revoked history' => $revoked,
			'mixed creation batches' => $mixedCreationBatch,
			'mixed assignment batches' => $mixedAssignmentBatch,
			'assignment before creation' => $timeTravel,
			'missing placeholder scope' => $missingPlaceholderScope,
			'real non-placeholder group scope' => $realGroupScope,
			'duplicate group scope' => $duplicateScope,
			'malformed timestamp' => $malformedTimestamp,
		);
		$method = new ReflectionMethod(Installer::class, 'retire_verified_legacy_bootstrap_scopes');

		foreach ($cases as $label => $scopeRows) {
			$db = new LegacyBootstrapScopeWpdb();
			$db->placeholderIds = $placeholderIds;
			$db->scopeRows = $scopeRows;
			$GLOBALS['wpdb'] = $db;

			self::assertNull($method->invoke(null, 92), $label);
			self::assertFalse($db->deleted, $label);
			self::assertSame(array(), $db->inserts, $label);
			self::assertFalse(
				(bool) array_filter(
					$db->events,
					static fn (string $event): bool => str_contains($event, 'DELETE FROM') || str_starts_with($event, 'delete:')
				),
				$label
			);
		}
	}

	public function test_legacy_scope_retirement_rolls_back_delete_audit_verification_and_commit_failures(): void {
		$failureModes = array(
			'delete' => static function (LegacyBootstrapScopeWpdb $db): void {
				$db->failDelete = true;
			},
			'audit' => static function (LegacyBootstrapScopeWpdb $db): void {
				$db->failAudit = true;
			},
			'verification' => static function (LegacyBootstrapScopeWpdb $db): void {
				$db->remainingAfterDelete = '1';
			},
			'commit' => static function (LegacyBootstrapScopeWpdb $db): void {
				$db->failCommit = true;
			},
		);
		$method = new ReflectionMethod(Installer::class, 'retire_verified_legacy_bootstrap_scopes');

		foreach ($failureModes as $label => $configureFailure) {
			$db = new LegacyBootstrapScopeWpdb();
			$db->placeholderIds = array(2, 7, 42);
			$db->scopeRows = self::automatic_legacy_scope_rows(
				$db->placeholderIds,
				92,
				'2026-07-10 09:00:00',
				'2026-07-12 11:00:00'
			);
			$configureFailure($db);
			$GLOBALS['wpdb'] = $db;

			self::assertFalse($method->invoke(null, 92), $label);
			self::assertFalse($db->deleted, $label . ' must leave the scope batch intact after rollback.');
			self::assertContains('ROLLBACK', $db->queries, $label);
			if ('commit' === $label) {
				self::assertContains('COMMIT', $db->queries, $label);
			} else {
				self::assertNotContains('COMMIT', $db->queries, $label);
			}
		}
	}

	public function test_placeholder_recovery_predicate_is_limited_to_legacy_bootstrap_transitions(): void {
		$legacyInitialize = self::method_source(Installer::class, 'maybe_initialize_legacy_bootstrap_access');
		$legacyBind = self::method_source(Sensitive_Access::class, 'maybe_bind_legacy_bootstrap');
		$browserPolicy = self::method_source(Sensitive_Access::class, 'require_browser_session');
		$freshInitialize = self::method_source(Installer::class, 'initialize_bootstrap_access');

		self::assertStringContainsString('bootstrap_access_is_unconfigured()', $legacyInitialize);
		self::assertStringContainsString('bootstrap_access_is_unconfigured()', $legacyBind);
		self::assertStringNotContainsString('bootstrap_access_is_unconfigured()', $browserPolicy);
		self::assertStringContainsString('bootstrap_tables_are_empty()', $freshInitialize);
		self::assertStringNotContainsString('bootstrap_access_is_unconfigured()', $freshInitialize);
	}

	public function test_fresh_empty_install_stores_pending_access_for_the_activating_user_only(): void {
		$db = new InstallerBootstrapWpdb();
		$db->countResults = array('0', '0');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 91;
		$GLOBALS['clm_test_session_token'] = 'activation-session';
		$GLOBALS['clm_test_users'][91] = new WP_User(
			91,
			array('administrator'),
			array(Capabilities::MANAGE_ACCESS => true)
		);
		$initialize = new ReflectionMethod(Installer::class, 'initialize_bootstrap_access');
		$before = time();

		self::assertTrue($initialize->invoke(null, 91, false));
		$pending = $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION];
		self::assertSame(array('user_id', 'status', 'session', 'expires_at'), array_keys($pending));
		self::assertSame(91, $pending['user_id']);
		self::assertSame('pending', $pending['status']);
		self::assertSame(self::bootstrap_session_digest(91), $pending['session']);
		self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $pending['session']);
		self::assertNotSame($GLOBALS['clm_test_session_token'], $pending['session']);
		self::assertGreaterThanOrEqual($before + HOUR_IN_SECONDS, $pending['expires_at']);
		self::assertLessThanOrEqual(time() + HOUR_IN_SECONDS, $pending['expires_at']);
		self::assertSame(
			array(array(Installer::BOOTSTRAP_ACCESS_OPTION, $pending)),
			$GLOBALS['clm_test_option_adds']
		);
	}

	#[RunInSeparateProcess]
	public function test_fresh_wp_cli_install_stores_only_a_non_authorizing_operator_marker(): void {
		define('WP_CLI', true);
		$db = new InstallerBootstrapWpdb();
		$db->countResults = array('0', '0');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 91;
		$GLOBALS['clm_test_session_token'] = '';
		$GLOBALS['clm_test_users'][91] = new WP_User(
			91,
			array('administrator'),
			array(Capabilities::MANAGE_ACCESS => true)
		);
		$initialize = new ReflectionMethod(Installer::class, 'initialize_bootstrap_access');

		self::assertTrue($initialize->invoke(null, 91, false));
		self::assertSame(
			array('user_id' => 91, 'status' => 'awaiting_actor'),
			$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]
		);
		self::assertSame(
			array(
				array(
					Installer::BOOTSTRAP_ACCESS_OPTION,
					array('user_id' => 91, 'status' => 'awaiting_actor'),
				),
			),
			$GLOBALS['clm_test_option_adds']
		);
		self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(91));
	}

	public function test_browser_activation_error_explains_the_https_requirement(): void {
		$db = new InstallerBootstrapWpdb();
		$db->countResults = array('0', '0');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 99;
		$GLOBALS['clm_test_session_token'] = 'insecure-activation-session';
		$GLOBALS['clm_test_ssl'] = false;
		$GLOBALS['clm_test_users'][99] = new WP_User(
			99,
			array('administrator'),
			array(Capabilities::MANAGE_ACCESS => true)
		);
		$initialize = new ReflectionMethod(Installer::class, 'initialize_bootstrap_access');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('requires HTTPS');
		$initialize->invoke(null, 99, true);
	}

	public function test_fresh_bootstrap_marker_is_not_created_or_replaced_when_access_state_exists(): void {
		$initialize = new ReflectionMethod(Installer::class, 'initialize_bootstrap_access');
		$existing = array('user_id' => 90, 'status' => 'consumed');
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $existing;
		$GLOBALS['wpdb'] = new InstallerBootstrapWpdb();

		self::assertTrue($initialize->invoke(null, 91, false));
		self::assertSame($existing, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
		self::assertSame(array(), $GLOBALS['clm_test_option_adds']);
	}

	public function test_legacy_empty_install_stores_a_non_authorizing_marker_for_the_activation_audit_actor(): void {
		$db = new InstallerBootstrapWpdb();
		$db->countResults = array('0', '0');
		$db->activationActor = '92';
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_users'][92] = new WP_User(
			92,
			array('administrator'),
			array(
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::MANAGE_SECURITY => true,
			)
		);
		$initialize = new ReflectionMethod(Installer::class, 'maybe_initialize_legacy_bootstrap_access');

		self::assertTrue($initialize->invoke(null, '1.0.7'));
		self::assertSame(
			array('user_id' => 92, 'status' => 'awaiting_actor'),
			$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]
		);
	}

	public function test_legacy_recovery_requires_direct_access_and_security_caps(): void {
		$db = new InstallerBootstrapWpdb();
		$db->countResults = array('0', '0');
		$db->activationActor = '93';
		$GLOBALS['wpdb'] = $db;
		$user = new WP_User(93, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$user->allcaps[Capabilities::MANAGE_SECURITY] = true;
		$GLOBALS['clm_test_users'][93] = $user;
		$initialize = new ReflectionMethod(Installer::class, 'maybe_initialize_legacy_bootstrap_access');

		self::assertTrue($initialize->invoke(null, '1.0.7'));
		self::assertArrayNotHasKey(Installer::BOOTSTRAP_ACCESS_OPTION, $GLOBALS['clm_test_options']);
		self::assertSame(array(), $GLOBALS['clm_test_option_adds']);
	}

	public function test_legacy_recovery_retries_instead_of_advancing_after_an_audit_actor_read_failure(): void {
		$db = new InstallerBootstrapWpdb();
		$db->last_error = 'simulated audit read failure';
		$GLOBALS['wpdb'] = $db;
		$initialize = new ReflectionMethod(Installer::class, 'maybe_initialize_legacy_bootstrap_access');

		self::assertFalse($initialize->invoke(null, '1.0.7'));
		self::assertArrayNotHasKey(Installer::BOOTSTRAP_ACCESS_OPTION, $GLOBALS['clm_test_options']);
		self::assertSame(array(), $GLOBALS['clm_test_option_adds']);
	}

	public function test_legacy_marker_does_not_bind_for_a_different_current_user(): void {
		$db = new InstallerBootstrapWpdb();
		$GLOBALS['wpdb'] = $db;
		$awaiting = array('user_id' => 94, 'status' => 'awaiting_actor');
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $awaiting;
		$GLOBALS['clm_test_current_user_id'] = 95;
		$GLOBALS['clm_test_session_token'] = 'other-user-session';
		$GLOBALS['clm_test_users'][95] = new WP_User(
			95,
			array('administrator'),
			array(
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::MANAGE_SECURITY => true,
			)
		);

		Sensitive_Access::maybe_bind_legacy_bootstrap();
		self::assertSame($awaiting, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
	}

	public function test_legacy_marker_binds_to_the_exact_returning_actor_session(): void {
		$db = new InstallerBootstrapWpdb();
		$db->countResults = array('0', '0');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = array('user_id' => 96, 'status' => 'awaiting_actor');
		$GLOBALS['clm_test_current_user_id'] = 96;
		$GLOBALS['clm_test_session_token'] = 'legacy-recovery-session';
		$GLOBALS['clm_test_users'][96] = new WP_User(
			96,
			array('administrator'),
			array(
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::MANAGE_SECURITY => true,
			)
		);
		$before = time();

		Sensitive_Access::maybe_bind_legacy_bootstrap();
		$pending = $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION];
		self::assertSame(array('user_id', 'status', 'session', 'expires_at'), array_keys($pending));
		self::assertSame(96, $pending['user_id']);
		self::assertSame('pending', $pending['status']);
		self::assertSame(self::bootstrap_session_digest(96), $pending['session']);
		self::assertGreaterThanOrEqual($before + HOUR_IN_SECONDS, $pending['expires_at']);
		self::assertLessThanOrEqual(time() + HOUR_IN_SECONDS, $pending['expires_at']);
	}

	public function test_legacy_marker_remains_non_authorizing_without_a_cookie_session(): void {
		$db = new InstallerBootstrapWpdb();
		$db->countResults = array('0', '0');
		$GLOBALS['wpdb'] = $db;
		$awaiting = array('user_id' => 97, 'status' => 'awaiting_actor');
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $awaiting;
		$GLOBALS['clm_test_current_user_id'] = 97;
		$GLOBALS['clm_test_session_token'] = '';
		$GLOBALS['clm_test_users'][97] = new WP_User(
			97,
			array('administrator'),
			array(
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::MANAGE_SECURITY => true,
			)
		);

		Sensitive_Access::maybe_bind_legacy_bootstrap();
		self::assertSame($awaiting, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
	}

	public function test_legacy_marker_remains_non_authorizing_with_a_revoked_cookie_session(): void {
		$db = new InstallerBootstrapWpdb();
		$db->countResults = array('0', '0');
		$GLOBALS['wpdb'] = $db;
		$awaiting = array('user_id' => 98, 'status' => 'awaiting_actor');
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $awaiting;
		$GLOBALS['clm_test_current_user_id'] = 98;
		$GLOBALS['clm_test_session_token'] = 'revoked-legacy-session';
		$GLOBALS['clm_test_invalid_session_tokens'] = array('revoked-legacy-session');
		$GLOBALS['clm_test_users'][98] = new WP_User(
			98,
			array('administrator'),
			array(
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::MANAGE_SECURITY => true,
			)
		);

		Sensitive_Access::maybe_bind_legacy_bootstrap();

		self::assertSame($awaiting, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
		self::assertFalse((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'GET_LOCK(')));
	}

	public function test_complete_production_schema_builds_a_verifiable_manifest(): void {
		$install = new ReflectionMethod(Installer::class, 'install_schema');
		try {
			$install->invoke(null);
			self::fail('The test dbDelta capture did not stop schema installation.');
		} catch (ReflectionException $exception) {
			throw $exception;
		} catch (Throwable $exception) {
			self::assertSame('clm-test-dbdelta-captured', $exception->getMessage());
		}

		$statements = $GLOBALS['clm_test_dbdelta_queries'] ?? null;
		self::assertIsArray($statements);
		$method = new ReflectionMethod(Installer::class, 'schema_manifest_from_statements');
		$manifest = $method->invoke(null, $statements);

		self::assertCount(count($statements), $manifest);
		self::assertGreaterThanOrEqual(27, count($manifest));
		self::assertSame('1', $manifest['wp_clm_groups']['columnContracts']['active']['default']);
		self::assertFalse($manifest['wp_clm_groups']['columnContracts']['active']['nullable']);
		self::assertSame('0', $manifest['wp_clm_groups']['columnContracts']['setup_placeholder']['default']);
		self::assertFalse($manifest['wp_clm_groups']['columnContracts']['setup_placeholder']['nullable']);
		self::assertSame('0', $manifest['wp_clm_groups']['columnContracts']['display_order']['default']);
		self::assertTrue($manifest['wp_clm_groups']['columnContracts']['display_order']['unsigned']);
		self::assertFalse($manifest['wp_clm_groups']['columnContracts']['display_order']['nullable']);
		self::assertTrue($manifest['wp_clm_groups']['columnContracts']['deleted_at']['nullable']);
		self::assertNull($manifest['wp_clm_groups']['columnContracts']['deleted_at']['default']);
		self::assertSame(
			array('unique' => false, 'columns' => array('display_order', 'id')),
			$manifest['wp_clm_groups']['indexes']['display_order']
		);
		self::assertSame('ascii_bin', $manifest['wp_clm_participants']['columnContracts']['id']['collation']);
		self::assertSame(2, $manifest['wp_clm_field_service_reports']['columnContracts']['hours']['numericScale']);
		self::assertTrue($manifest['wp_clm_overseer_groups']['columnContracts']['id']['autoIncrement']);
		$rendererProvenance = $manifest['wp_clm_territory_map_cards']['columnContracts']['renderer_provenance'];
		self::assertSame('varchar', $rendererProvenance['dataType']);
		self::assertSame(100, $rendererProvenance['characterLength']);
		self::assertTrue($rendererProvenance['nullable']);
		self::assertNull($rendererProvenance['default']);
		self::assertSame(
			array(
				'id',
				'month',
				'year',
				'action',
				'format_version',
				'assignment_count',
				'structure_hash',
				'state_token',
				'restored_from_revision_id',
				'created_by',
				'created_at',
			),
			$manifest['wp_clm_service_schedule_revisions']['columns']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('year', 'month', 'created_at')),
			$manifest['wp_clm_service_schedule_revisions']['indexes']['period_created']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('year', 'month', 'state_token')),
			$manifest['wp_clm_service_schedule_revisions']['indexes']['period_state']
		);
		self::assertSame(
			array(
				'id',
				'revision_id',
				'assignment_id',
				'kind',
				'slot_key',
				'assignment_date',
				'group_id',
				'participant_id',
				'is_draft',
				'row_version',
				'assignment_created_by',
				'assignment_updated_by',
				'assignment_created_at',
				'assignment_updated_at',
			),
			$manifest['wp_clm_service_schedule_revision_assignments']['columns']
		);
		self::assertSame(
			array('unique' => true, 'columns' => array('revision_id', 'kind', 'slot_key')),
			$manifest['wp_clm_service_schedule_revision_assignments']['indexes']['uniq_revision_slot']
		);
		self::assertSame('1', $manifest['wp_clm_service_schedule_revisions']['columnContracts']['format_version']['default']);
		self::assertSame('1', $manifest['wp_clm_service_schedule_revision_assignments']['columnContracts']['row_version']['default']);
		self::assertSame(
			array(
				'id',
				'meeting_week_id',
				'month',
				'year',
				'action',
				'format_version',
				'assignment_count',
				'structure_hash',
				'state_token',
				'restored_from_revision_id',
				'created_by',
				'created_at',
			),
			$manifest['wp_clm_schedule_revisions']['columns']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('year', 'month', 'created_at')),
			$manifest['wp_clm_schedule_revisions']['indexes']['period_created']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('year', 'month', 'state_token')),
			$manifest['wp_clm_schedule_revisions']['indexes']['period_state']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('meeting_week_id', 'created_at', 'id')),
			$manifest['wp_clm_schedule_revisions']['indexes']['week_created']
		);
		self::assertSame(
			array(
				'id',
				'revision_id',
				'assignment_id',
				'meeting_part_id',
				'participant_id',
				'group_id',
				'classroom',
				'role',
				'same_week_conflict_override',
				'is_draft',
				'assignment_created_by',
				'assignment_created_at',
				'assignment_updated_at',
			),
			$manifest['wp_clm_schedule_revision_assignments']['columns']
		);
		self::assertSame(
			array('unique' => true, 'columns' => array('revision_id', 'meeting_part_id', 'classroom', 'role')),
			$manifest['wp_clm_schedule_revision_assignments']['indexes']['uniq_revision_slot']
		);
		self::assertSame('1', $manifest['wp_clm_schedule_revisions']['columnContracts']['format_version']['default']);
		self::assertSame('0', $manifest['wp_clm_assignments']['columnContracts']['same_week_conflict_override']['default']);
		self::assertSame('0', $manifest['wp_clm_schedule_revision_assignments']['columnContracts']['same_week_conflict_override']['default']);
		self::assertSame(
			array(
				'id',
				'month',
				'year',
				'action',
				'format_version',
				'assignment_count',
				'structure_hash',
				'state_token',
				'restored_from_revision_id',
				'created_by',
				'created_at',
			),
			$manifest['wp_clm_support_revisions']['columns']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('year', 'month', 'created_at')),
			$manifest['wp_clm_support_revisions']['indexes']['period_created']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('year', 'month', 'state_token')),
			$manifest['wp_clm_support_revisions']['indexes']['period_state']
		);
		self::assertSame(
			array(
				'id',
				'revision_id',
				'assignment_id',
				'meeting_week_id',
				'role',
				'participant_id',
				'group_id',
				'assignment_source',
				'is_draft',
				'assignment_created_by',
				'assignment_created_at',
				'assignment_updated_at',
			),
			$manifest['wp_clm_support_revision_assignments']['columns']
		);
		self::assertSame(
			array('unique' => true, 'columns' => array('revision_id', 'meeting_week_id', 'role')),
			$manifest['wp_clm_support_revision_assignments']['indexes']['uniq_revision_slot']
		);
		self::assertSame('1', $manifest['wp_clm_support_revisions']['columnContracts']['format_version']['default']);
		self::assertSame('manual', $manifest['wp_clm_support_assignments']['columnContracts']['assignment_source']['default']);
		self::assertSame('manual', $manifest['wp_clm_support_revision_assignments']['columnContracts']['assignment_source']['default']);
		// Drafts (schema 1.0.89): whatever was there before the update has no flag, so it stays visible.
		foreach (array('assignments', 'support_assignments', 'service_schedule_assignments', 'watchtower_conductors') as $table) {
			$waits = $manifest['wp_clm_' . $table]['columnContracts']['is_draft'];
			self::assertSame(array('tinyint', false, '0'), array($waits['dataType'], $waits['nullable'], $waits['default']), $table);
		}
		$draftRoles = $manifest['wp_clm_public_talks']['columnContracts']['draft_roles'];
		self::assertSame(array('varchar', false, '', 'ascii_bin'), array($draftRoles['dataType'], $draftRoles['nullable'], $draftRoles['default'], $draftRoles['collation']));
		self::assertGreaterThanOrEqual(strlen('speaker,chairman,watchtower_reader,hospitality_host'), $draftRoles['characterLength']);
		self::assertSame(
			array('kind', 'month', 'published_at', 'published_by', 'reminded_for', 'reminded_step', 'created_at', 'updated_at'),
			$manifest['wp_clm_schedule_publications']['columns']
		);
		self::assertSame(array('unique' => true, 'columns' => array('kind', 'month')), $manifest['wp_clm_schedule_publications']['indexes']['PRIMARY']);
		foreach (array('published_at', 'published_by', 'reminded_for', 'reminded_step') as $column) {
			self::assertTrue($manifest['wp_clm_schedule_publications']['columnContracts'][$column]['nullable'], $column);
		}
		foreach (array_keys(\CLM\OverseerSuite\Domain\Schedule_Drafts::CAPABILITIES) as $kind) {
			self::assertLessThanOrEqual($manifest['wp_clm_schedule_publications']['columnContracts']['kind']['characterLength'], strlen($kind));
		}
		// A saved version says what waited. One from before the update has no flag: nothing did.
		foreach (array('schedule_revision_assignments', 'support_revision_assignments', 'service_schedule_revision_assignments') as $table) {
			$waited = $manifest['wp_clm_' . $table]['columnContracts']['is_draft'];
			self::assertSame(array('0', false), array($waited['default'], $waited['nullable']), $table);
		}
		self::assertSame(
			array('unique' => false, 'columns' => array('year', 'month', 'week_date', 'id')),
			$manifest['wp_clm_meeting_weeks']['indexes']['newest_window']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('uploaded_at', 'id')),
			$manifest['wp_clm_uploaded_schedules']['indexes']['retention_time']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('type', 'end_date', 'start_date')),
			$manifest['wp_clm_congregation_events']['indexes']['cancellation_window']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('date', 'created_at', 'id')),
			$manifest['wp_clm_public_talks']['indexes']['newest_window']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('expires_at', 'id')),
			$manifest['wp_clm_public_sessions']['indexes']['expiry_cleanup']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('role', 'participant_id')),
			$manifest['wp_clm_support_assignments']['indexes']['rotation_counts']
		);
		self::assertSame(
			array('unique' => true, 'columns' => array('meeting_week_id', 'role')),
			$manifest['wp_clm_support_assignments']['indexes']['uniq_week_role']
		);
		self::assertSame(
			array(
				'dataType' => 'varchar',
				'characterLength' => 50,
				'numericPrecision' => null,
				'numericScale' => null,
				'nullable' => false,
				'default' => null,
				'defaultSql' => null,
				'unsigned' => false,
				'autoIncrement' => false,
				'characterSet' => 'ascii',
				'collation' => 'ascii_bin',
			),
			$manifest['wp_clm_support_assignments']['columnContracts']['role']
		);
		self::assertSame(
			$manifest['wp_clm_support_assignments']['columnContracts']['role'],
			$manifest['wp_clm_support_revision_assignments']['columnContracts']['role']
		);
		foreach ( array( 'wp_clm_emergency_invites', 'wp_clm_public_talk_invites' ) as $table ) {
			self::assertSame(
				array( 'unique' => false, 'columns' => array( 'expires_at' ) ),
				$manifest[ $table ]['indexes']['expires_at']
			);
			self::assertSame(
				array( 'unique' => false, 'columns' => array( 'updated_at', 'id' ) ),
				$manifest[ $table ]['indexes']['retention_time']
			);
			self::assertSame(
				array( 'unique' => false, 'columns' => array( 'last_used_at', 'id' ) ),
				$manifest[ $table ]['indexes']['consumed_retention']
			);
			self::assertArrayNotHasKey( 'disabled_retention', $manifest[ $table ]['indexes'] );
			self::assertArrayNotHasKey( 'expiry_retention', $manifest[ $table ]['indexes'] );
		}
		self::assertSame(
			array('unique' => false, 'columns' => array('territory_id', 'date_completed')),
			$manifest['wp_clm_territory_assignments']['indexes']['territory_open']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('group_id', 'date_completed')),
			$manifest['wp_clm_territory_assignments']['indexes']['group_open']
		);
		$assigneeType = $manifest['wp_clm_territory_assignments']['columnContracts']['assignee_type'];
		self::assertSame('varchar', $assigneeType['dataType']);
		self::assertSame(32, $assigneeType['characterLength']);
		self::assertFalse($assigneeType['nullable']);
		self::assertSame('overseer', $assigneeType['default']);
		$assignmentPurpose = $manifest['wp_clm_territory_assignments']['columnContracts']['allocation_purpose'];
		self::assertSame('varchar', $assignmentPurpose['dataType']);
		self::assertSame(32, $assignmentPurpose['characterLength']);
		self::assertFalse($assignmentPurpose['nullable']);
		self::assertSame('field_service', $assignmentPurpose['default']);
		$cycle = $manifest['wp_clm_territory_allocation_cycles'];
		self::assertSame(
			array('unique' => true, 'columns' => array('territory_id', 'current_slot')),
			$cycle['indexes']['uniq_territory_current']
		);
		self::assertTrue($cycle['columnContracts']['assigned_date']['nullable']);
		self::assertTrue($cycle['columnContracts']['estimated_completion_date']['nullable']);
		self::assertSame('in_progress', $cycle['columnContracts']['status']['default']);
		self::assertSame('1', $cycle['columnContracts']['current_slot']['default']);
		self::assertTrue($cycle['columnContracts']['current_slot']['nullable']);
		self::assertSame('ascii_bin', $cycle['columnContracts']['id']['collation']);
		self::assertSame('ascii_bin', $cycle['columnContracts']['territory_id']['collation']);
		self::assertSame('ascii_bin', $cycle['columnContracts']['source_revision']['collation']);
		self::assertSame('0', $cycle['columnContracts']['partial_road_count']['default']);
		self::assertFalse($cycle['columnContracts']['partial_road_count']['nullable']);
		self::assertSame(
			array('unique' => false, 'columns' => array('occurred_at', 'id')),
			$manifest['wp_clm_audit_log']['indexes']['retention_time']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('expires_at', 'id')),
			$manifest['wp_clm_mobile_pairing_grants']['indexes']['expiry_cleanup']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('created_by', 'revoked_at', 'consumed_at')),
			$manifest['wp_clm_mobile_pairing_grants']['indexes']['creator_status']
		);
		foreach (array('wp_clm_mobile_pairing_grants', 'wp_clm_mobile_devices') as $table) {
			self::assertSame('char', $manifest[$table]['columnContracts']['issuer_session_hash']['dataType']);
			self::assertSame(64, $manifest[$table]['columnContracts']['issuer_session_hash']['characterLength']);
			self::assertTrue($manifest[$table]['columnContracts']['issuer_session_hash']['nullable']);
		}
		self::assertSame(
			array('unique' => false, 'columns' => array('revoked_at', 'refresh_expires_at', 'updated_at', 'id')),
			$manifest['wp_clm_mobile_devices']['indexes']['refresh_cleanup']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('revoked_at', 'updated_at', 'id')),
			$manifest['wp_clm_mobile_devices']['indexes']['revoked_cleanup']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('status', 'created_at')),
			$manifest['wp_clm_private_media']['indexes']['status_created']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('updated_at', 'id')),
			$manifest['wp_clm_private_media']['indexes']['cleanup_retry']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('state', 'updated_at', 'id')),
			$manifest['wp_clm_message_log']['indexes']['state_updated']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('updated_at', 'id')),
			$manifest['wp_clm_message_log']['indexes']['retention_time']
		);
		self::assertSame(
			array('unique' => false, 'columns' => array('updated_at', 'id')),
			$manifest['wp_clm_notification_log']['indexes']['retention_time']
		);
		foreach (
			array(
				$manifest['wp_clm_schedule_revisions']['columnContracts']['id'],
				$manifest['wp_clm_schedule_revisions']['columnContracts']['restored_from_revision_id'],
				$manifest['wp_clm_schedule_revision_assignments']['columnContracts']['id'],
				$manifest['wp_clm_schedule_revision_assignments']['columnContracts']['revision_id'],
				$manifest['wp_clm_schedule_revision_assignments']['columnContracts']['assignment_id'],
				$manifest['wp_clm_schedule_revision_assignments']['columnContracts']['meeting_part_id'],
				$manifest['wp_clm_schedule_revision_assignments']['columnContracts']['participant_id'],
				$manifest['wp_clm_support_revisions']['columnContracts']['id'],
				$manifest['wp_clm_support_revisions']['columnContracts']['restored_from_revision_id'],
				$manifest['wp_clm_support_revision_assignments']['columnContracts']['id'],
				$manifest['wp_clm_support_revision_assignments']['columnContracts']['revision_id'],
				$manifest['wp_clm_support_revision_assignments']['columnContracts']['assignment_id'],
				$manifest['wp_clm_support_revision_assignments']['columnContracts']['meeting_week_id'],
				$manifest['wp_clm_support_revision_assignments']['columnContracts']['participant_id'],
				$manifest['wp_clm_service_schedule_revisions']['columnContracts']['id'],
				$manifest['wp_clm_service_schedule_revisions']['columnContracts']['restored_from_revision_id'],
				$manifest['wp_clm_service_schedule_revision_assignments']['columnContracts']['id'],
				$manifest['wp_clm_service_schedule_revision_assignments']['columnContracts']['revision_id'],
				$manifest['wp_clm_service_schedule_revision_assignments']['columnContracts']['assignment_id'],
				$manifest['wp_clm_service_schedule_revision_assignments']['columnContracts']['slot_key'],
				$manifest['wp_clm_service_schedule_revision_assignments']['columnContracts']['participant_id'],
			) as $identifier
		) {
			self::assertSame('ascii', $identifier['characterSet']);
			self::assertSame('ascii_bin', $identifier['collation']);
		}
		foreach ($manifest as $requirements) {
			self::assertSame('InnoDB', $requirements['engine']);
			self::assertNotEmpty($requirements['columns']);
			self::assertArrayHasKey('PRIMARY', $requirements['indexes']);
		}
	}

	public function test_schema_manifest_captures_all_columns_and_index_contracts(): void {
		$method = new ReflectionMethod(Installer::class, 'schema_manifest_from_statements');
		$manifest = $method->invoke(
			null,
			array(
				"CREATE TABLE wp_clm_example (\n"
				. " id varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,\n"
				. " group_id smallint(5) unsigned NOT NULL,\n"
				. " label varchar(190) NOT NULL,\n"
				. " PRIMARY KEY  (id),\n"
				. " UNIQUE KEY uniq_group_label (group_id,label),\n"
				. " KEY group_id (group_id)\n"
				. ") DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB;",
			)
		);

		self::assertSame(
			array(
				'wp_clm_example' => array(
					'engine' => 'InnoDB',
					'columns' => array('id', 'group_id', 'label'),
					'columnContracts' => array(
						'id' => array(
							'dataType' => 'varchar', 'characterLength' => 64,
							'numericPrecision' => null, 'numericScale' => null,
							'nullable' => false, 'default' => null, 'defaultSql' => null, 'unsigned' => false, 'autoIncrement' => false,
							'characterSet' => 'ascii', 'collation' => 'ascii_bin',
						),
						'group_id' => array(
							'dataType' => 'smallint', 'characterLength' => null,
							'numericPrecision' => null, 'numericScale' => null,
							'nullable' => false, 'default' => null, 'defaultSql' => null, 'unsigned' => true, 'autoIncrement' => false,
							'characterSet' => null, 'collation' => null,
						),
						'label' => array(
							'dataType' => 'varchar', 'characterLength' => 190,
							'numericPrecision' => null, 'numericScale' => null,
							'nullable' => false, 'default' => null, 'defaultSql' => null, 'unsigned' => false, 'autoIncrement' => false,
							'characterSet' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
						),
					),
					'indexes' => array(
						'PRIMARY' => array('unique' => true, 'columns' => array('id')),
						'uniq_group_label' => array('unique' => true, 'columns' => array('group_id', 'label')),
						'group_id' => array('unique' => false, 'columns' => array('group_id')),
					),
				),
			),
			$manifest
		);
	}

	public function test_schema_manifest_rejects_unparseable_declarations(): void {
		$method = new ReflectionMethod(Installer::class, 'schema_manifest_from_statements');

		self::assertSame(array(), $method->invoke(null, array('ALTER TABLE wp_clm_example ADD field int')));
		foreach (array('', ' ENGINE=MyISAM') as $tableOptions) {
			self::assertSame(
				array(),
				$method->invoke(
					null,
					array(
						"CREATE TABLE wp_clm_example (\n"
						. " id varchar(64) NOT NULL,\n"
						. " PRIMARY KEY  (id)\n"
						. ") DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci{$tableOptions};",
					)
				)
			);
		}
	}

	public function test_column_contract_rejects_partial_or_wrong_alterations(): void {
		$matches = new ReflectionMethod(Installer::class, 'column_contract_matches');
		$expected = array(
			'dataType' => 'varchar', 'characterLength' => 64,
			'numericPrecision' => null, 'numericScale' => null,
			'nullable' => false, 'default' => '', 'unsigned' => false, 'autoIncrement' => false,
			'characterSet' => 'ascii', 'collation' => 'ascii_bin',
		);
		$actual = array(
			'DATA_TYPE' => 'varchar', 'COLUMN_TYPE' => 'varchar(64)',
			'CHARACTER_MAXIMUM_LENGTH' => '64', 'NUMERIC_PRECISION' => null,
			'NUMERIC_SCALE' => null, 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => '',
			'CHARACTER_SET_NAME' => 'ascii', 'COLLATION_NAME' => 'ascii_bin', 'EXTRA' => '',
		);

		self::assertTrue($matches->invoke(null, $actual, $expected));
		foreach (
			array(
				array('DATA_TYPE', 'text'),
				array('CHARACTER_MAXIMUM_LENGTH', '65'),
				array('IS_NULLABLE', 'YES'),
				array('COLUMN_DEFAULT', 'unexpected'),
				array('COLLATION_NAME', 'ascii_general_ci'),
				array('EXTRA', 'auto_increment'),
				array('EXTRA', 'on update CURRENT_TIMESTAMP'),
			) as [$field, $invalid]
		) {
			$changed = $actual;
			$changed[$field] = $invalid;
			self::assertFalse($matches->invoke(null, $changed, $expected), $field);
		}
	}

	public function test_column_contract_distinguishes_a_literal_null_string_from_no_default(): void {
		$manifest = (new ReflectionMethod(Installer::class, 'schema_manifest_from_statements'))->invoke(
			null,
			array(
				"CREATE TABLE wp_clm_literal_default (\n"
				. " value varchar(16) NOT NULL DEFAULT 'NULL',\n"
				. " PRIMARY KEY (value)\n"
				. ') DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB;',
			)
		);
		$expected = $manifest['wp_clm_literal_default']['columnContracts']['value'];
		self::assertSame('NULL', $expected['default']);
		self::assertSame("'NULL'", $expected['defaultSql']);

		$actual = array(
			'DATA_TYPE' => 'varchar', 'COLUMN_TYPE' => 'varchar(16)',
			'CHARACTER_MAXIMUM_LENGTH' => '16', 'NUMERIC_PRECISION' => null,
			'NUMERIC_SCALE' => null, 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => 'NULL',
			'CHARACTER_SET_NAME' => 'utf8mb4', 'COLLATION_NAME' => 'utf8mb4_unicode_ci', 'EXTRA' => '',
		);
		$matches = new ReflectionMethod(Installer::class, 'column_contract_matches');
		self::assertTrue($matches->invoke(null, $actual, $expected));
		$actual['COLUMN_DEFAULT'] = "'NULL'";
		self::assertTrue($matches->invoke(null, $actual, $expected, true));
		$actual['COLUMN_DEFAULT'] = 'NULL';
		self::assertFalse($matches->invoke(null, $actual, $expected, true));
		$actual['COLUMN_DEFAULT'] = null;
		self::assertFalse($matches->invoke(null, $actual, $expected));
	}

	public function test_schema_comparison_normalizes_only_mariadb_bare_null_defaults(): void {
		global $wpdb;
		$wpdb = new SchemaRepairWpdb();
		$wpdb->nullable = 'YES';
		$wpdb->columnDefault = 'NULL';
		$manifest = self::repair_manifest();
		$compare = new ReflectionMethod(Installer::class, 'compare_schema_manifest');

		$mysqlReport = $compare->invoke(null, $manifest);
		self::assertSame(array('wp_clm_probe.group_id does not match its declared definition.'), $mysqlReport['columns']);
		self::assertCount(1, $mysqlReport['repairable']);

		$wpdb->serverInfo = '11.8.8-MariaDB-log';
		self::assertSame(
			array('tables' => array(), 'columns' => array(), 'indexes' => array(), 'repairable' => array()),
			$compare->invoke(null, $manifest)
		);
	}

	/**
	 * Build a one-table manifest matching SchemaRepairWpdb's fixture table.
	 *
	 * @param array<string,mixed> $overrides Column contract overrides.
	 * @return array<string,mixed>
	 */
	private static function repair_manifest(array $overrides = array()): array {
		$contract = array(
			'dataType' => 'smallint', 'characterLength' => null,
			'numericPrecision' => null, 'numericScale' => null,
			'nullable' => true, 'default' => null, 'defaultSql' => null,
			'unsigned' => true, 'autoIncrement' => false,
			'characterSet' => null, 'collation' => null,
		);
		return array(
			'wp_clm_probe' => array(
				'engine' => 'InnoDB',
				'columns' => array('group_id'),
				'columnContracts' => array('group_id' => array_replace($contract, $overrides)),
				'indexes' => array('PRIMARY' => array('unique' => true, 'columns' => array('id'))),
			),
		);
	}

	public function test_schema_verifier_reports_a_missing_table_without_fabricating_column_or_index_results(): void {
		$db = new SchemaRepairWpdb();
		$db->tableExists = false;
		$GLOBALS['wpdb'] = $db;

		$report = (new ReflectionMethod(Installer::class, 'compare_schema_manifest'))
			->invoke(null, self::repair_manifest());

		self::assertSame(array('wp_clm_probe is missing.'), $report['tables']);
		self::assertSame(array(), $report['columns']);
		self::assertSame(array(), $report['indexes']);
		self::assertSame(array(), $report['repairable']);
	}

	public function test_schema_verifier_reports_a_non_innodb_table_without_converting_it(): void {
		foreach (array('MyISAM', null) as $engine) {
			$db = new SchemaRepairWpdb();
			$db->tableEngine = $engine;
			$db->failColumnRead = true;
			$GLOBALS['wpdb'] = $db;

			$report = (new ReflectionMethod(Installer::class, 'compare_schema_manifest'))
				->invoke(null, self::repair_manifest());

			self::assertSame(
				array('wp_clm_probe is not using the required InnoDB storage engine.'),
				$report['tables']
			);
			self::assertSame(array(), $report['columns']);
			self::assertSame(array(), $report['indexes']);
			self::assertSame(array(), $db->alters);
		}
	}

	public function test_schema_verifier_fails_closed_on_failed_or_malformed_metadata_reads(): void {
		$failures = array(
			'failed table metadata' => 'failTableRead',
			'malformed table metadata' => 'malformedTableRead',
			'failed column metadata' => 'failColumnRead',
			'malformed column metadata' => 'malformedColumnRead',
			'failed index metadata' => 'failIndexRead',
			'malformed index metadata' => 'malformedIndexRead',
		);
		$compare = new ReflectionMethod(Installer::class, 'compare_schema_manifest');
		foreach ($failures as $label => $property) {
			$db = new SchemaRepairWpdb();
			$db->{$property} = true;
			$GLOBALS['wpdb'] = $db;

			self::assertNull($compare->invoke(null, self::repair_manifest()), $label);
			self::assertSame(array(), $db->alters, $label);
		}
	}

	public function test_schema_verifier_rejects_prefix_descending_or_non_btree_expected_indexes(): void {
		$cases = array(
			'prefix index' => array('indexSubPart', 10),
			'descending index' => array('indexCollation', 'D'),
			'non-BTREE index' => array('indexType', 'HASH'),
		);
		$compare = new ReflectionMethod(Installer::class, 'compare_schema_manifest');
		foreach ($cases as $label => [$property, $value]) {
			$db = new SchemaRepairWpdb();
			$db->nullable = 'YES';
			$db->{$property} = $value;
			$GLOBALS['wpdb'] = $db;

			$report = $compare->invoke(null, self::repair_manifest());

			self::assertSame(array('wp_clm_probe.PRIMARY is missing or has an invalid definition.'), $report['indexes'], $label);
			self::assertSame(array(), $report['columns'], $label);
		}
	}

	public function test_schema_activation_stops_on_missing_or_non_innodb_tables_without_engine_conversion(): void {
		$cases = array(
			'missing' => static function (SchemaRepairWpdb $db): void {
				$db->tableExists = false;
			},
			'wrong engine' => static function (SchemaRepairWpdb $db): void {
				$db->tableEngine = 'MyISAM';
				$db->failColumnRead = true;
			},
		);
		$ensure = new ReflectionMethod(Installer::class, 'ensure_schema_manifest');
		foreach ($cases as $label => $configure) {
			$db = new SchemaRepairWpdb();
			$configure($db);
			$GLOBALS['wpdb'] = $db;

			try {
				$ensure->invoke(null, array(self::SCHEMA_REPAIR_STATEMENT));
				self::fail('Expected activation to stop for the ' . $label . ' table.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('missing or is not using InnoDB', $error->getMessage(), $label);
			}
			self::assertSame(array(), $db->alters, $label);
		}
	}

	public function test_schema_activation_stops_when_metadata_cannot_be_verified(): void {
		$db = new SchemaRepairWpdb();
		$db->malformedTableRead = true;
		$GLOBALS['wpdb'] = $db;

		$ensure = new ReflectionMethod(Installer::class, 'ensure_schema_manifest');
		try {
			$ensure->invoke(null, array(self::SCHEMA_REPAIR_STATEMENT));
			self::fail('Expected activation to stop when table metadata is malformed.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('schema could not be verified', $error->getMessage());
		}
		self::assertSame(array(), $db->alters);
	}

	public function test_schema_mismatches_reports_each_missing_or_non_innodb_declared_table(): void {
		$db = new SchemaTableAuditWpdb();
		$GLOBALS['wpdb'] = $db;
		$statements = (new ReflectionMethod(Installer::class, 'schema_statements'))->invoke(null);

		$mismatches = Installer::schema_mismatches();

		self::assertCount(count($statements), $mismatches);
		self::assertContains('wp_clm_groups is not using the required InnoDB storage engine.', $mismatches);
		self::assertContains('wp_clm_participants is missing.', $mismatches);
	}

	public function test_schema_check_cli_emits_every_installer_mismatch(): void {
		$cli = self::method_source(CLI::class, 'schema_check_command');
		self::assertStringContainsString('Installer::schema_mismatches()', $cli);
		self::assertStringContainsString('foreach ( $mismatches as $mismatch )', $cli);
	}

	public function test_verifier_repairs_a_nullability_change_dbdelta_silently_skipped(): void {
		$db = new SchemaRepairWpdb();
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_schema_manifest');
		$method->invoke(null, array(self::SCHEMA_REPAIR_STATEMENT));

		self::assertSame('YES', $db->nullable);
		self::assertSame(
			array('ALTER TABLE `wp_clm_probe` MODIFY COLUMN `group_id` smallint(5) unsigned NULL'),
			$db->alters
		);
	}

	public function test_verifier_repairs_a_default_and_collation_drift_in_one_statement(): void {
		$db = new SchemaRepairWpdb();
		$db->dataType = 'varchar';
		$db->columnType = 'varchar(32)';
		$db->characterLength = 32;
		$db->characterSet = 'utf8mb4';
		$db->collation = 'utf8mb4_unicode_520_ci';
		$db->nullable = 'NO';
		$GLOBALS['wpdb'] = $db;

		$compare = new ReflectionMethod(Installer::class, 'compare_schema_manifest');
		$repair = new ReflectionMethod(Installer::class, 'repair_schema_columns');
		$manifest = self::repair_manifest(array(
			'dataType' => 'varchar', 'characterLength' => 32, 'unsigned' => false,
			'nullable' => false, 'default' => 'congregation', 'defaultSql' => "'congregation'",
			'characterSet' => 'ascii', 'collation' => 'ascii_bin',
		));

		$report = $compare->invoke(null, $manifest);
		self::assertCount(1, $report['repairable']);
		$repair->invoke(null, $report['repairable']);

		self::assertSame(
			array("ALTER TABLE `wp_clm_probe` MODIFY COLUMN `group_id` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'congregation'"),
			$db->alters
		);
	}

	public function test_verifier_refuses_to_rewrite_a_column_whose_stored_representation_differs(): void {
		$compare = new ReflectionMethod(Installer::class, 'compare_schema_manifest');
		$unsafe = array(
			'a different data type' => array('dataType' => 'bigint'),
			'a different length' => array('dataType' => 'varchar', 'characterLength' => 190),
			'a different sign' => array('unsigned' => false),
			'an auto-increment column' => array('autoIncrement' => true),
		);

		foreach ($unsafe as $label => $overrides) {
			$db = new SchemaRepairWpdb();
			$db->nullable = 'NO';
			$GLOBALS['wpdb'] = $db;

			$report = $compare->invoke(null, self::repair_manifest($overrides));

			self::assertCount(1, $report['columns'], $label);
			self::assertSame(array(), $report['repairable'], $label);
			self::assertSame(array(), $db->alters, $label);
		}
	}

	public function test_verifier_never_rewrites_a_generated_or_extra_qualified_column(): void {
		foreach (array('VIRTUAL GENERATED', 'on update CURRENT_TIMESTAMP') as $extra) {
			$db = new SchemaRepairWpdb();
			$db->nullable = 'NO';
			$db->extra = $extra;
			$GLOBALS['wpdb'] = $db;

			$report = (new ReflectionMethod(Installer::class, 'compare_schema_manifest'))
				->invoke(null, self::repair_manifest());

			self::assertSame(array('wp_clm_probe.group_id does not match its declared definition.'), $report['columns']);
			self::assertSame(array(), $report['repairable']);
			self::assertSame(array(), $db->alters);
		}
	}

	public function test_verifier_stops_when_an_unrepairable_column_survives(): void {
		$db = new SchemaRepairWpdb();
		$db->dataType = 'bigint';
		$db->columnType = 'bigint(20) unsigned';
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_schema_manifest');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('missing or has an invalid definition');
		$method->invoke(null, array(self::SCHEMA_REPAIR_STATEMENT));
	}

	public function test_verifier_stops_when_a_repair_does_not_take_effect(): void {
		$db = new SchemaRepairWpdb();
		$db->ignoreAlter = true;
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_schema_manifest');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('missing or has an invalid definition');
		$method->invoke(null, array(self::SCHEMA_REPAIR_STATEMENT));
	}

	public function test_verifier_stops_when_the_repair_statement_fails(): void {
		$db = new SchemaRepairWpdb();
		$db->failAlter = true;
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'ensure_schema_manifest');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('could not be migrated safely');
		$method->invoke(null, array(self::SCHEMA_REPAIR_STATEMENT));
	}

	public function test_install_schema_repairs_and_verifies_after_running_db_delta(): void {
		$source = self::method_source(Installer::class, 'install_schema');

		// The repair is worthless if a later refactor drops the call, and no
		// fresh-install test can notice that, so pin the wiring and its order.
		$db_delta = strpos($source, 'dbDelta( $sql )');
		$verify = strpos($source, 'self::ensure_schema_manifest( $sql );');
		self::assertIsInt($db_delta);
		self::assertIsInt($verify);
		self::assertGreaterThan($db_delta, $verify);
	}

	public function test_every_declared_column_and_index_reaches_the_verifier(): void {
		$statements = (new ReflectionMethod(Installer::class, 'schema_statements'))->invoke(null);
		$manifest = (new ReflectionMethod(Installer::class, 'schema_manifest_from_statements'))
			->invoke(null, $statements);

		self::assertSame(count($statements), count($manifest));

		$declared_columns = 0;
		$declared_indexes = 0;
		foreach ($statements as $statement) {
			$open = strpos($statement, '(');
			$close = strrpos($statement, ')');
			foreach (preg_split('/\R/', substr($statement, $open + 1, $close - $open - 1)) as $line) {
				$line = trim($line);
				if ('' === $line) {
					continue;
				}
				if (1 === preg_match('/^(?:PRIMARY\s+KEY|UNIQUE\s+KEY|KEY|CONSTRAINT|FULLTEXT|SPATIAL)\b/i', $line)) {
					++$declared_indexes;
					continue;
				}
				++$declared_columns;
			}
		}

		$contracted = array_sum(array_map(
			static fn (array $table): int => count($table['columnContracts']),
			$manifest
		));
		$captured = array_sum(array_map(
			static fn (array $table): int => count($table['indexes']),
			$manifest
		));

		self::assertSame($declared_columns, $contracted, 'every declared column must be verifiable');
		self::assertSame($declared_indexes, $captured, 'every declared index must be verifiable');
	}

	public function test_manifest_contracts_a_back_quoted_reserved_column_name(): void {
		$manifest = (new ReflectionMethod(Installer::class, 'schema_manifest_from_statements'))->invoke(
			null,
			array(
				"CREATE TABLE wp_clm_example (\n"
				. " id varchar(64) NOT NULL,\n"
				. " `order` smallint(5) unsigned NOT NULL DEFAULT 0,\n"
				. " PRIMARY KEY  (id)\n"
				. ") DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB;",
			)
		);

		self::assertSame(
			array('id', 'order'),
			array_keys($manifest['wp_clm_example']['columnContracts'])
		);
		self::assertSame('0', $manifest['wp_clm_example']['columnContracts']['order']['defaultSql']);
	}

	public function test_manifest_drops_a_table_whose_body_has_an_unrecognized_line(): void {
		$manifest = (new ReflectionMethod(Installer::class, 'schema_manifest_from_statements'))->invoke(
			null,
			array(
				"CREATE TABLE wp_clm_example (\n"
				. " id varchar(64) NOT NULL,\n"
				. " ?? not a column or an index ??\n"
				. " PRIMARY KEY  (id)\n"
				. ") DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB;",
			)
		);

		self::assertSame(array(), $manifest);
	}

	public function test_ambiguous_legacy_boundaries_are_reported_not_fatal(): void {
		$db = new BoundaryUniquenessWpdb();
		$db->count = 2;
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod(Installer::class, 'assert_global_boundary_uniqueness');

		// A 1.0.29 site could legitimately hold one boundary per service group.
		// Ending the request here would take down the very screens an operator
		// needs to reconcile them, so the caller defers the upgrade instead.
		self::assertFalse($method->invoke(null, '1.0.29', false));

		$db->count = 1;
		self::assertTrue($method->invoke(null, '1.0.29', false));

		$db->count = 0;
		self::assertTrue($method->invoke(null, '1.0.29', false));
	}

	public function test_boundary_preflight_failures_defer_rather_than_stop_the_request(): void {
		$source = self::method_source(Installer::class, 'maybe_upgrade');

		// Pin the whole guard, not just the do_action: an assertion that only
		// looks for the deferral string still passes if the branch is unreachable.
		$guards = array(
			'boundary_uniqueness' => 'assert_global_boundary_uniqueness',
			'boundary_migration' => 'migrate_global_congregation_boundary',
		);
		foreach ($guards as $reason => $call) {
			self::assertMatchesRegularExpression(
				'/if \( ! self::' . preg_quote($call, '/') . '\( \$installed, \$fresh_install \) \) \{\s*'
				. "do_action\\( 'clm_overseer_internal_error', 'upgrade_deferred', '" . $reason . "' \\);\\s*"
				. 'return false;\s*\}/',
				$source,
				$reason
			);
		}
		self::assertStringNotContainsString('wp_die', substr($source, 0, (int) strpos($source, 'revoke_unbound_mobile_access')));
	}

	public function test_boundary_migration_skips_a_row_that_is_already_congregation_wide(): void {
		$already_global = array(
			'id' => 'territory-boundary-1',
			'group_id' => null,
			'scope_key' => 'congregation',
			'geometry_encrypted' => 'already-global-envelope',
			'coordinates' => null,
			'key_id' => 'unit-test-key',
		);
		$db = new GlobalBoundaryMigrationWpdb($already_global);
		$GLOBALS['wpdb'] = $db;

		$migrate = new ReflectionMethod(Installer::class, 'migrate_global_congregation_boundary');

		// The schema version is written only after every later step succeeds, so a
		// deferred upgrade replays this migration on each request. The stored row
		// is the completion marker; without it the geometry would be re-encrypted
		// and re-audited every time.
		self::assertTrue($migrate->invoke(null, '1.0.29', false));
		self::assertSame($already_global, $db->row);
		self::assertSame(array(), $db->auditRows);
	}

	public function test_boundary_migration_audits_inside_the_transaction(): void {
		$source = self::method_source(Installer::class, 'migrate_global_congregation_boundary');
		$audit = strpos($source, "Audit::log( 'territory.boundary.global_scope_migrate'");
		$closure_end = strpos($source, '} catch ( \Throwable $error ) {');

		self::assertIsInt($audit);
		self::assertIsInt($closure_end);
		self::assertLessThan($closure_end, $audit, 'an audit failure must roll the re-encryption back');
	}

	public function test_group_ids_are_normalized_without_a_fixed_count_or_sequence(): void {
		$method = new ReflectionMethod(Installer::class, 'normalize_group_ids');

		self::assertSame(array(2, 7, 42), $method->invoke(null, array('7', 2, 7, 42, 0, 65536, 'invalid')));
	}

	public function test_only_the_exact_old_installer_shape_is_a_placeholder_candidate(): void {
		$method = new ReflectionMethod(Installer::class, 'is_pristine_legacy_group_placeholder');
		$row = array(
			'id' => 7,
			'public_id' => 'group-7',
			'label' => 'Group 7',
			'primary_participant_id' => null,
			'active' => 1,
			'created_at' => '2026-07-12 10:00:00',
			'updated_at' => '2026-07-12 10:00:00',
		);

		self::assertTrue($method->invoke(null, $row));
		$row['label'] = 'Configured group';
		self::assertFalse($method->invoke(null, $row));
	}

	public function test_activation_marks_legacy_placeholders_before_persisting_the_new_schema_version(): void {
		$method = new ReflectionMethod(Installer::class, 'install_site');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode(
			'',
			array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)
		);

		$readVersion = strpos($source, 'self::persisted_schema_version()');
		$migrateOrder = strpos($source, 'self::migrate_group_display_order( $installed )');
		$markPlaceholders = strpos($source, 'self::mark_legacy_group_placeholders( $installed )');
		$persistVersion = strpos($source, 'update_option( self::DB_VERSION_OPTION');
		self::assertIsInt($readVersion);
		self::assertIsInt($migrateOrder);
		self::assertIsInt($markPlaceholders);
		self::assertIsInt($persistVersion);
		self::assertLessThan($markPlaceholders, $readVersion);
		self::assertLessThan($migrateOrder, $readVersion);
		self::assertLessThan($markPlaceholders, $migrateOrder);
		self::assertLessThan($persistVersion, $markPlaceholders);
	}

	public function test_group_order_migration_is_dense_transactional_and_not_fixed_count(): void {
		$source = self::method_source(Installer::class, 'migrate_group_display_order');

		self::assertStringContainsString("version_compare( \$installed, '1.0.9', '>=' )", $source);
		self::assertStringContainsString('WHERE deleted_at IS NULL ORDER BY label,id FOR UPDATE', $source);
		self::assertStringContainsString('$position       = $index + 1', $source);
		self::assertStringContainsString("array( 'display_order' => \$position )", $source);
		self::assertStringContainsString('ORDER BY display_order,id FOR UPDATE', $source);
		self::assertStringContainsString('Db::clear_error();', $source);
		self::assertStringContainsString('Db::has_error()', $source);
		self::assertStringContainsString("\$wpdb->query( 'START TRANSACTION' )", $source);
		self::assertStringContainsString("\$wpdb->query( 'ROLLBACK' )", $source);
		self::assertStringContainsString("\$wpdb->query( 'COMMIT' )", $source);
		self::assertStringNotContainsString('array_fill( 0, 5', $source);
	}

	public function test_group_order_migration_backfills_nonsequential_live_groups_in_the_legacy_display_order(): void {
		$db = new GroupOrderMigrationWpdb();
		$db->groups = array(
			array('id' => 42, 'label' => 'Zebra', 'display_order' => 2, 'deleted_at' => null),
			array('id' => 19, 'label' => 'Alpha', 'display_order' => 0, 'deleted_at' => null),
			array('id' => 7, 'label' => 'Alpha', 'display_order' => 9, 'deleted_at' => null),
			array('id' => 3, 'label' => 'Archived', 'display_order' => 0, 'deleted_at' => '2030-01-01 00:00:00'),
		);
		$GLOBALS['wpdb'] = $db;

		$migrate = new ReflectionMethod(Installer::class, 'migrate_group_display_order');
		$migrate->invoke(null, '1.0.8');

		$orders = array_column($db->groups, 'display_order', 'id');
		self::assertSame(3, $orders[42]);
		self::assertSame(2, $orders[19]);
		self::assertSame(1, $orders[7]);
		self::assertSame(0, $orders[3]);
		self::assertContains('START TRANSACTION', $db->queries);
		self::assertContains('COMMIT', $db->queries);
		self::assertNotContains('ROLLBACK', $db->queries);
	}

	public function test_group_ownership_allowlist_covers_every_direct_domain_reference(): void {
		$install = new ReflectionMethod(Installer::class, 'install_schema');
		try {
			$install->invoke(null);
			self::fail('The test dbDelta capture did not stop schema installation.');
		} catch (ReflectionException $exception) {
			throw $exception;
		} catch (Throwable $exception) {
			self::assertSame('clm-test-dbdelta-captured', $exception->getMessage());
		}

		$statements = $GLOBALS['clm_test_dbdelta_queries'] ?? null;
		self::assertIsArray($statements);
		$manifestMethod = new ReflectionMethod(Installer::class, 'schema_manifest_from_statements');
		$manifest = $manifestMethod->invoke(null, $statements);
		$schemaOwnedTables = array();
		foreach ($manifest as $table => $requirements) {
			if (! in_array($table, array('wp_clm_overseer_groups', 'wp_clm_congregation_boundaries', 'wp_clm_territory_allocation_cycles'), true) && in_array('group_id', $requirements['columns'], true)) {
				$schemaOwnedTables[] = substr((string) $table, strlen('wp_clm_'));
			}
		}
		sort($schemaOwnedTables);
		$declaredOwnedTables = Installer::group_owned_tables();
		sort($declaredOwnedTables);

		self::assertSame($schemaOwnedTables, $declaredOwnedTables);
		self::assertContains('group_id', $manifest['wp_clm_overseer_groups']['columns']);
		self::assertContains('group_id', $manifest['wp_clm_congregation_boundaries']['columns']);
		self::assertContains('scope_key', $manifest['wp_clm_congregation_boundaries']['columns']);
		self::assertArrayHasKey('uniq_scope', $manifest['wp_clm_congregation_boundaries']['indexes']);
		self::assertNotContains('congregation_boundaries', Installer::group_owned_tables());
		self::assertNotContains('territory_allocation_cycles', Installer::group_owned_tables());
	}

	public function test_ordinary_reactivation_cannot_reenter_the_fresh_bootstrap_grant_block(): void {
		$source = self::method_source(Installer::class, 'install_site');
		self::assertStringContainsString("\$fresh_install = '0' === \$installed && ! self::existing_schema_detected()", $source);
		$grant = strpos($source, 'Capabilities::grant_bootstrap_user');
		$initialize = strpos($source, 'self::initialize_bootstrap_access');
		$groupGrant = strpos($source, 'self::grant_bootstrap_groups');
		$legacyRecovery = strpos($source, 'self::maybe_initialize_legacy_bootstrap_access( $installed )');
		self::assertIsInt($grant);
		self::assertIsInt($initialize);
		self::assertIsInt($groupGrant);
		self::assertIsInt($legacyRecovery);

		$guard = strrpos(substr($source, 0, $grant), 'if ( $fresh_install )');
		self::assertIsInt($guard);
		self::assertLessThan($grant, $guard);
		self::assertLessThan($initialize, $grant);
		self::assertLessThan($groupGrant, $initialize);
		self::assertLessThan($legacyRecovery, $groupGrant);
		self::assertStringContainsString('} elseif ( ! self::maybe_initialize_legacy_bootstrap_access( $installed ) ) {', $source);
		self::assertStringNotContainsString('Jobs::activate()', $source);
		self::assertStringNotContainsString("Audit::log( 'plugin.activated'", $source);

		$activation = self::method_source(Installer::class, 'activate');
		$lock = strpos($activation, 'self::with_schema_lock(');
		$clearJobs = strpos($activation, 'Jobs::deactivate()');
		$install = strpos($activation, 'self::install_site( $activating_user_id )');
		$scheduleJobs = strpos($activation, 'Jobs::activate()');
		$activationAudit = strpos($activation, "Audit::log( 'plugin.activated'");
		$lockOutcomeCheck = strpos($activation, "if ( ! \$outcome['acquired'] )");
		self::assertIsInt($lock);
		self::assertIsInt($clearJobs);
		self::assertIsInt($install);
		self::assertIsInt($scheduleJobs);
		self::assertIsInt($activationAudit);
		self::assertIsInt($lockOutcomeCheck);
		self::assertTrue($lock < $clearJobs && $clearJobs < $install && $install < $scheduleJobs && $scheduleJobs < $activationAudit);
		self::assertTrue($activationAudit < $lockOutcomeCheck);
		self::assertSame(1, substr_count($activation, 'Jobs::activate()'));
		self::assertSame(1, substr_count($activation, 'Jobs::deactivate()'));
		self::assertSame(1, substr_count($activation, "Audit::log( 'plugin.activated'"));
		$cleanup = self::method_source(Installer::class, 'compensate_failed_activation');
		self::assertSame(1, substr_count($cleanup, 'Jobs::deactivate()'));
	}

	public function test_destructive_purge_removes_nonautoloaded_job_health_options(): void {
		$source = self::method_source(Installer::class, 'purge_site_under_schema_lock');

		$deactivate = strpos($source, 'Jobs::deactivate()');
		$dropTables = strpos($source, '$drop_tables =');
		self::assertIsInt($deactivate);
		self::assertIsInt($dropTables);
		self::assertTrue($deactivate < $dropTables);
		self::assertStringContainsString('delete_option( Jobs::HOURLY_HEALTH_OPTION )', $source);
		self::assertStringContainsString('delete_option( Jobs::DAILY_HEALTH_OPTION )', $source);
		self::assertStringContainsString('delete_option( Jobs::MONITOR_START_OPTION )', $source);
	}

	public function test_disabled_1_0_7_activation_recovers_legacy_bootstrap_before_persisting_1_0_8(): void {
		$source = self::method_source(Installer::class, 'install_site');
		$readInstalled = strpos($source, '$installed');
		$freshCheck = strpos($source, "'0' === \$installed && ! self::existing_schema_detected()");
		$legacyRecovery = strpos($source, 'self::maybe_initialize_legacy_bootstrap_access( $installed )');
		$recoveryFailure = strpos($source, 'The recoverable first-run access marker could not be persisted during upgrade.');
		$persistVersion = strpos($source, 'update_option( self::DB_VERSION_OPTION, self::SCHEMA_VERSION');
		self::assertIsInt($readInstalled);
		self::assertIsInt($freshCheck);
		self::assertIsInt($legacyRecovery);
		self::assertIsInt($recoveryFailure);
		self::assertIsInt($persistVersion);
		self::assertLessThan($freshCheck, $readInstalled);
		self::assertLessThan($legacyRecovery, $freshCheck);
		self::assertLessThan($recoveryFailure, $legacyRecovery);
		self::assertLessThan($persistVersion, $recoveryFailure);
	}

	public function test_plugin_boot_binds_legacy_state_only_after_schema_upgrade(): void {
		$source = self::method_source(Plugin::class, 'boot');
		$upgrade = strpos($source, 'Installer::maybe_upgrade()');
		$deferred = strpos($source, 'Installer::register_upgrade_deferred_status()', $upgrade);
		$deferredReturn = strpos($source, 'return;', $deferred);
		$runtimeRoles = strpos($source, 'Capabilities::ensure_runtime_role_policy()', $deferredReturn);
		$bind = strpos($source, 'Sensitive_Access::maybe_bind_legacy_bootstrap()');
		self::assertIsInt($upgrade);
		self::assertIsInt($deferred);
		self::assertIsInt($deferredReturn);
		self::assertIsInt($runtimeRoles);
		self::assertIsInt($bind);
		self::assertTrue($upgrade < $deferred && $deferred < $deferredReturn && $deferredReturn < $runtimeRoles && $runtimeRoles < $bind);
	}

	/**
	 * Reproduce only the row invariants written by the pre-1.0.7 installer.
	 *
	 * @param list<int> $groupIds
	 * @return list<array<string,mixed>>
	 */
	private static function automatic_legacy_scope_rows(
		array $groupIds,
		int $actor,
		string $createdAt,
		string $assignedAt
	): array {
		$rows = array();
		foreach ($groupIds as $index => $groupId) {
			$rows[] = array(
				'id' => (string) ($index + 1),
				'user_id' => (string) $actor,
				'group_id' => (string) $groupId,
				'assigned_at' => $assignedAt,
				'revoked_at' => null,
				'assigned_by' => (string) $actor,
				'created_at' => $createdAt,
			);
		}
		return $rows;
	}

	/** @param list<string> $events */
	private static function event_position(array $events, string $expected): int {
		$position = array_search($expected, $events, true);
		self::assertIsInt($position, 'Expected event was not recorded: ' . $expected);
		return $position;
	}

	/**
	 * @param list<string> $events
	 * @param callable(string):bool $predicate
	 */
	private static function event_position_matching(array $events, callable $predicate, int $offset = 0): int {
		foreach ($events as $position => $event) {
			if ($position >= $offset && $predicate($event)) {
				return $position;
			}
		}
		self::fail('Expected matching event was not recorded.');
	}

	public function test_participant_rewrite_readiness_requires_every_exact_v2_route_and_target(): void {
		$ready = new ReflectionMethod(Installer::class, 'participant_rewrite_rules_ready');
		$originalOptions = $GLOBALS['clm_test_options'];

		try {
			self::assertSame('5', Installer::REWRITE_VERSION);
			$GLOBALS['clm_test_options']['rewrite_rules'] = self::PARTICIPANT_REWRITE_RULES + array(
				'^unrelated-route$' => 'index.php?unrelated=1',
			);
			self::assertTrue($ready->invoke(null));

			foreach (self::PARTICIPANT_REWRITE_RULES as $pattern => $target) {
				$missing = self::PARTICIPANT_REWRITE_RULES;
				unset($missing[$pattern]);
				$GLOBALS['clm_test_options']['rewrite_rules'] = $missing;
				self::assertFalse($ready->invoke(null), 'Missing rule must fail readiness: ' . $pattern);

				$mutated = self::PARTICIPANT_REWRITE_RULES;
				$mutated[$pattern] = $target . '-tampered';
				$GLOBALS['clm_test_options']['rewrite_rules'] = $mutated;
				self::assertFalse($ready->invoke(null), 'Wrong target must fail readiness: ' . $pattern);
			}

			$GLOBALS['clm_test_options']['rewrite_rules'] = 'not-an-array';
			self::assertFalse($ready->invoke(null));
		} finally {
			$GLOBALS['clm_test_options'] = $originalOptions;
		}
	}

	public function test_rewrite_refresh_defers_every_registration_until_wp_loaded(): void {
		// maybe_upgrade() runs from Plugin::boot() on plugins_loaded, and WordPress
		// creates $GLOBALS['wp_rewrite'] only after that action. Touching the
		// rewrite API before wp_loaded is therefore a fatal on every request.
		$refresh = new ReflectionMethod(Installer::class, 'refresh_rewrite_rules');
		$scheduled = new ReflectionProperty(Installer::class, 'rewrite_refresh_scheduled');
		$originalOptions = $GLOBALS['clm_test_options'];
		$originalActions = $GLOBALS['clm_test_actions'];
		$originalFiredActions = $GLOBALS['clm_test_fired_actions'];
		$originalRulesAdded = $GLOBALS['clm_test_rewrite_rules_added'];
		$originalFlushes = $GLOBALS['clm_test_rewrite_flushes'];

		try {
			$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
			$GLOBALS['clm_test_options'][Installer::REWRITE_VERSION_OPTION] = '1';
			$GLOBALS['clm_test_options']['rewrite_rules'] = array(
				'^clm/app/?$' => 'index.php?clm_participant_web_app=app',
				'^clm/app/manifest\\.webmanifest$' => 'index.php?clm_participant_web_app=manifest',
				'^clm/app/service-worker\\.js$' => 'index.php?clm_participant_web_app=service-worker',
				'^clm/app/app\\.js$' => 'index.php?clm_participant_web_app=script',
				'^clm/app/core-v1\\.js$' => 'index.php?clm_participant_web_app=core',
			);
			$GLOBALS['clm_test_rewrite_rules_added'] = array();
			$GLOBALS['clm_test_rewrite_flushes'] = 0;
			$GLOBALS['clm_test_fired_actions'] = array();
			$GLOBALS['clm_test_actions'] = array();
			$scheduled->setValue(null, false);

			$refresh->invoke(null);

			self::assertSame(array(), $GLOBALS['clm_test_rewrite_rules_added'], 'No rule may be registered before wp_loaded.');
			self::assertSame(0, $GLOBALS['clm_test_rewrite_flushes']);
			self::assertArrayHasKey('wp_loaded', $GLOBALS['clm_test_actions'], 'The refresh must be deferred to wp_loaded.');

			// Once wp_loaded has fired the same call must register and flush.
			$GLOBALS['clm_test_fired_actions']['wp_loaded'] = 1;
			$scheduled->setValue(null, false);

			$refresh->invoke(null);

			$participantRules = array_filter(
				$GLOBALS['clm_test_rewrite_rules_added'],
				static fn (string $pattern): bool => str_starts_with($pattern, '^clm/app') || str_starts_with($pattern, '^clm/connect') || str_starts_with($pattern, '^clm/hall-rota'),
				ARRAY_FILTER_USE_KEY
			);
			$expected = self::PARTICIPANT_REWRITE_RULES;
			ksort($participantRules, SORT_STRING);
			ksort($expected, SORT_STRING);
			self::assertSame($expected, $participantRules);
			self::assertSame(1, $GLOBALS['clm_test_rewrite_flushes']);
			self::assertSame('5', (string) get_option(Installer::REWRITE_VERSION_OPTION, ''));
		} finally {
			$scheduled->setValue(null, false);
			$GLOBALS['clm_test_options'] = $originalOptions;
			$GLOBALS['clm_test_actions'] = $originalActions;
			$GLOBALS['clm_test_fired_actions'] = $originalFiredActions;
			$GLOBALS['clm_test_rewrite_rules_added'] = $originalRulesAdded;
			$GLOBALS['clm_test_rewrite_flushes'] = $originalFlushes;
		}
	}

	public function test_current_v2_rewrite_contract_skips_flush_but_a_mutated_rule_forces_repair(): void {
		$refresh = new ReflectionMethod(Installer::class, 'refresh_rewrite_rules');
		$scheduled = new ReflectionProperty(Installer::class, 'rewrite_refresh_scheduled');
		$originalOptions = $GLOBALS['clm_test_options'];
		$originalActions = $GLOBALS['clm_test_actions'];
		$originalFiredActions = $GLOBALS['clm_test_fired_actions'];
		$originalRulesAdded = $GLOBALS['clm_test_rewrite_rules_added'];
		$originalFlushes = $GLOBALS['clm_test_rewrite_flushes'];

		try {
			$GLOBALS['clm_test_options']['permalink_structure'] = '/%postname%/';
			$GLOBALS['clm_test_options'][Installer::REWRITE_VERSION_OPTION] = '5';
			$GLOBALS['clm_test_options']['rewrite_rules'] = self::PARTICIPANT_REWRITE_RULES;
			$GLOBALS['clm_test_rewrite_rules_added'] = array();
			$GLOBALS['clm_test_rewrite_flushes'] = 0;
			$GLOBALS['clm_test_fired_actions'] = array();
			$GLOBALS['clm_test_actions'] = array();
			$scheduled->setValue(null, false);

			$refresh->invoke(null);

			self::assertSame(array(), $GLOBALS['clm_test_actions']);
			self::assertSame(0, $GLOBALS['clm_test_rewrite_flushes']);
			self::assertFalse($scheduled->getValue());

			$GLOBALS['clm_test_options']['rewrite_rules']['^clm/app/core$'] =
				'index.php?clm_participant_web_app=script';
			$refresh->invoke(null);

			self::assertArrayHasKey('wp_loaded', $GLOBALS['clm_test_actions']);
			self::assertSame(0, $GLOBALS['clm_test_rewrite_flushes']);

			$GLOBALS['clm_test_fired_actions']['wp_loaded'] = 1;
			$scheduled->setValue(null, false);
			$refresh->invoke(null);

			self::assertSame(1, $GLOBALS['clm_test_rewrite_flushes']);
			self::assertSame('5', (string) get_option(Installer::REWRITE_VERSION_OPTION, ''));
			foreach (self::PARTICIPANT_REWRITE_RULES as $pattern => $target) {
				self::assertSame(
					$target,
					$GLOBALS['clm_test_options']['rewrite_rules'][$pattern] ?? null,
					$pattern
				);
			}
		} finally {
			$scheduled->setValue(null, false);
			$GLOBALS['clm_test_options'] = $originalOptions;
			$GLOBALS['clm_test_actions'] = $originalActions;
			$GLOBALS['clm_test_fired_actions'] = $originalFiredActions;
			$GLOBALS['clm_test_rewrite_rules_added'] = $originalRulesAdded;
			$GLOBALS['clm_test_rewrite_flushes'] = $originalFlushes;
		}
	}

	private static function bootstrap_session_digest(int $userId): string {
		$digest = new ReflectionMethod(Sensitive_Access::class, 'session_digest');
		return $digest->invoke(null, $userId, 'bootstrap');
	}

	private static function method_source(string $className, string $methodName): string {
		$method = new ReflectionMethod($className, $methodName);
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		return implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
	}
}
