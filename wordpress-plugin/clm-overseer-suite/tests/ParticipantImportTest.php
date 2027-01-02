<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Participant_Import;
use CLM\OverseerSuite\Domain\Security;
use PHPUnit\Framework\TestCase;

/** Transaction- and savepoint-aware wpdb double for participant CSV imports. */
final class ParticipantImportWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	public ?\mysqli $dbh = null;
	public ?string $refuseText = null;
	/** Runs once, when the next access lock is granted: what another request did while this one waited. */
	public ?\Closure $onAccessLock = null;

	/** @var array<int,array<string,mixed>> */
	public array $groups = array();
	/** @var array<int,list<int>> */
	public array $userScopes = array();
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var list<string> */
	public array $queries = array();

	private int $nextGroupId = 10;
	/** @var array<string,mixed>|null */
	private ?array $txSnapshot = null;
	/** @var array<string,array<string,mixed>> */
	private array $savepoints = array();

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function ( array $match ) use ( $args, &$index ): string {
				if ( '%%' === $match[0] ) {
					return '%';
				}
				$value = $args[ $index++ ] ?? '';
				return match ( $match[0] ) {
					'%i' => '`' . str_replace( '`', '``', (string) $value ) . '`',
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => "'" . str_replace( "'", "''", (string) $value ) . "'",
				};
			},
			$query
		);
	}

	public function query( string $query ): int|bool {
		$this->queries[] = $query;
		$trimmed         = trim( $query );
		if ( 'START TRANSACTION' === $trimmed ) {
			$this->txSnapshot = $this->snapshot();
			$this->savepoints = array();
			return true;
		}
		if ( 'COMMIT' === $trimmed ) {
			$this->txSnapshot = null;
			$this->savepoints = array();
			return true;
		}
		if ( 'ROLLBACK' === $trimmed ) {
			if ( is_array( $this->txSnapshot ) ) {
				$this->restore( $this->txSnapshot );
			}
			$this->txSnapshot = null;
			$this->savepoints = array();
			return true;
		}
		if ( 1 === preg_match( '/^SAVEPOINT\s+`?([A-Za-z0-9_]+)`?$/', $trimmed, $m ) ) {
			$this->savepoints[ $m[1] ] = $this->snapshot();
			return true;
		}
		if ( 1 === preg_match( '/^RELEASE SAVEPOINT\s+`?([A-Za-z0-9_]+)`?$/', $trimmed, $m ) ) {
			unset( $this->savepoints[ $m[1] ] );
			return true;
		}
		if ( 1 === preg_match( '/^ROLLBACK TO SAVEPOINT\s+`?([A-Za-z0-9_]+)`?$/', $trimmed, $m ) ) {
			if ( isset( $this->savepoints[ $m[1] ] ) ) {
				$this->restore( $this->savepoints[ $m[1] ] );
			}
			return true;
		}
		if ( str_contains( $trimmed, 'INSERT IGNORE INTO `wp_clm_overseer_groups`' ) || str_contains( $trimmed, 'INSERT INTO `wp_clm_overseer_groups`' ) ) {
			if ( 1 === preg_match_all( '/\((\d+),\s*(\d+),/', $trimmed, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $pair ) {
					$uid = (int) $pair[1];
					$gid = (int) $pair[2];
					if ( ! in_array( $gid, $this->userScopes[ $uid ] ?? array(), true ) ) {
						$this->userScopes[ $uid ][] = $gid;
					}
				}
			}
			return 1;
		}
		if ( str_starts_with( $trimmed, 'INSERT INTO `wp_clm_participants`' ) ) {
			// This table has ascii columns beside its text columns, so wpdb::query()
			// refuses any raw query on it with a non-ASCII character.
			if ( 1 === preg_match( '/[^\x00-\x7F]/', $trimmed ) ) {
				$this->dbh      ??= new \mysqli(); // A refused text keeps the connection.
				$this->last_error = 'WordPress database error: Could not perform query because it contains invalid data.';
				return false;
			}
			if ( null !== $this->refuseText && str_contains( $trimmed, $this->refuseText ) ) {
				$this->dbh      ??= new \mysqli(); // A refused text keeps the connection.
				$this->last_error = 'WordPress could not encode value for wp_clm_participants.';
				return false;
			}
			return $this->insertParticipantsFromSql( $trimmed );
		}
		return 1;
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( 'SELECT DATABASE()' === trim( $query ) ) {
			return 'clm_test_db';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			if ( null !== $this->onAccessLock && str_contains( $query, 'GET_LOCK(' ) && str_contains( $query, 'clm_access_' ) ) {
				$other_request      = $this->onAccessLock;
				$this->onAccessLock = null;
				$other_request();
			}
			return '1';
		}
		if ( str_contains( $query, 'SELECT display_order FROM `wp_clm_groups`' ) ) {
			$max = null;
			foreach ( $this->groups as $group ) {
				if ( null === $group['deleted_at'] && null === $group['merged_into_group_id'] ) {
					$order = (int) $group['display_order'];
					$max   = null === $max ? $order : max( $max, $order );
				}
			}
			return $max;
		}
		if ( str_contains( $query, 'SELECT id FROM `wp_clm_groups` WHERE id =' ) ) {
			if ( 1 === preg_match( '/WHERE id = (\d+)/', $query, $m ) ) {
				$gid = (int) $m[1];
				if ( isset( $this->groups[ $gid ] ) && 1 === (int) $this->groups[ $gid ]['active'] && null === $this->groups[ $gid ]['deleted_at'] ) {
					return (string) $gid;
				}
			}
			return null;
		}
		return null;
	}

	/** @return list<mixed> */
	public function get_col( string $query ): array {
		$this->queries[] = $query;
		if ( str_contains( $query, '`wp_clm_overseer_groups`' ) ) {
			if ( str_contains( $query, 'SELECT user_id FROM' ) ) {
				$required = array();
				if ( 1 === preg_match( '/group_id IN \(([\d,\s]+)\)/', $query, $m ) ) {
					$required = array_map( 'intval', explode( ',', $m[1] ) );
				}
				$matched = array();
				foreach ( $this->userScopes as $uid => $gids ) {
					if ( array() === array_diff( $required, $gids ) ) {
						$matched[] = (int) $uid;
					}
				}
				return $matched;
			}
			if ( 1 === preg_match( '/user_id\s*=\s*(\d+)/', $query, $m ) ) {
				$uid = (int) $m[1];
				return $this->userScopes[ $uid ] ?? array();
			}
			return array();
		}
		if ( str_contains( $query, 'SELECT id FROM `wp_clm_groups`' ) ) {
			$ids = array();
			foreach ( $this->groups as $group ) {
				if ( 1 === (int) $group['active'] && null === $group['deleted_at'] && null === $group['merged_into_group_id'] ) {
					$ids[] = (int) $group['id'];
				}
			}
			return $ids;
		}
		return array();
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		$this->queries[] = $query;
		if ( str_contains( $query, '`wp_clm_overseer_groups`' ) ) {
			$rows = array();
			foreach ( $this->userScopes as $uid => $gids ) {
				foreach ( $gids as $gid ) {
					$rows[] = array(
						'user_id'  => (int) $uid,
						'group_id' => (int) $gid,
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $query, '`wp_clm_groups`' ) ) {
			$rows = array();
			foreach ( $this->groups as $group ) {
				if ( null === $group['deleted_at'] && null === $group['merged_into_group_id'] ) {
					$rows[] = array(
						'id'     => (int) $group['id'],
						'label'  => (string) $group['label'],
						'active' => (int) $group['active'],
					);
				}
			}
			usort( $rows, static fn( array $a, array $b ): int => $b['active'] <=> $a['active'] );
			return $rows;
		}
		if ( str_contains( $query, '`wp_clm_participants`' ) ) {
			$allowed_groups = array();
			if ( 1 === preg_match( '/group_id IN \(([\d,\s]+)\)/', $query, $m ) ) {
				$allowed_groups = array_map( 'intval', explode( ',', $m[1] ) );
			}
			$rows = array();
			foreach ( $this->participants as $person ) {
				if ( 1 !== (int) ( $person['active'] ?? 1 ) ) {
					continue;
				}
				if ( array() !== $allowed_groups && ! in_array( (int) $person['group_id'], $allowed_groups, true ) ) {
					continue;
				}
				$rows[] = array(
					'first_name' => (string) $person['first_name'],
					'last_name'  => (string) $person['last_name'],
				);
			}
			return $rows;
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		if ( str_contains( $query, '`wp_clm_groups`' ) && 1 === preg_match( "/public_id = '([^']+)'/", $query, $m ) ) {
			foreach ( $this->groups as $group ) {
				if ( (string) $group['public_id'] === $m[1] ) {
					return $group;
				}
			}
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<int,string>|string|null $format
	 */
	public function insert( string $table, array $data, array|string|null $format = null ): int|false {
		unset( $format );
		if ( 'wp_clm_groups' === $table ) {
			$id                   = ++$this->nextGroupId;
			$this->insert_id      = $id;
			$this->groups[ $id ]  = array(
				'id'                       => $id,
				'public_id'                => (string) $data['public_id'],
				'label'                    => (string) $data['label'],
				'primary_participant_id'   => null,
				'assistant_participant_id' => null,
				'display_order'            => (int) $data['display_order'],
				'active'                   => (int) $data['active'],
				'created_at'               => (string) $data['created_at'],
				'updated_at'               => (string) $data['updated_at'],
				'deleted_at'               => null,
				'merged_into_group_id'     => null,
			);
			return 1;
		}
		if ( 'wp_clm_participants' === $table ) {
			if ( null !== $this->refuseText ) {
				foreach ( $data as $value ) {
					if ( is_string( $value ) && str_contains( $value, $this->refuseText ) ) {
						$this->dbh      ??= new \mysqli(); // A refused text keeps the connection.
						$this->last_error = 'WordPress could not encode value for wp_clm_participants.';
						return false;
					}
				}
			}
			$this->participants[] = $data;
			return 1;
		}
		if ( str_contains( $table, 'audit' ) ) {
			$this->auditRows[] = $data;
			return 1;
		}
		if ( 'wp_clm_overseer_groups' === $table ) {
			$uid = (int) $data['user_id'];
			$gid = (int) $data['group_id'];
			if ( ! in_array( $gid, $this->userScopes[ $uid ] ?? array(), true ) ) {
				$this->userScopes[ $uid ][] = $gid;
			}
			return 1;
		}
		return 1;
	}

	/** Parse a prepared multi-row INSERT INTO wp_clm_participants statement. */
	private function insertParticipantsFromSql( string $sql ): int {
		if ( 1 !== preg_match( '/^INSERT INTO `wp_clm_participants` \(([^)]+)\) VALUES\s+(.+)$/s', $sql, $match ) ) {
			return 0;
		}
		$columns   = array_map( static fn( string $col ): string => trim( $col, " \t\n\r`" ), explode( ',', $match[1] ) );
		$valuesSql = $match[2];
		$length    = strlen( $valuesSql );
		$pos       = 0;
		$inserted  = 0;
		$default   = new \stdClass();

		while ( $pos < $length ) {
			while ( $pos < $length && ( ' ' === $valuesSql[ $pos ] || ',' === $valuesSql[ $pos ] || "\n" === $valuesSql[ $pos ] || "\r" === $valuesSql[ $pos ] || "\t" === $valuesSql[ $pos ] ) ) {
				++$pos;
			}
			if ( $pos >= $length || '(' !== $valuesSql[ $pos ] ) {
				break;
			}
			++$pos;
			$values = array();
			while ( $pos < $length ) {
				while ( $pos < $length && ( ' ' === $valuesSql[ $pos ] || "\t" === $valuesSql[ $pos ] || "\n" === $valuesSql[ $pos ] || "\r" === $valuesSql[ $pos ] ) ) {
					++$pos;
				}
				if ( $pos < $length && ')' === $valuesSql[ $pos ] ) {
					++$pos;
					break;
				}
				if ( $pos < $length && "'" === $valuesSql[ $pos ] ) {
					++$pos;
					$buf = '';
					while ( $pos < $length ) {
						if ( "'" === $valuesSql[ $pos ] ) {
							if ( $pos + 1 < $length && "'" === $valuesSql[ $pos + 1 ] ) {
								$buf .= "'";
								$pos += 2;
								continue;
							}
							++$pos;
							break;
						}
						$buf .= $valuesSql[ $pos ];
						++$pos;
					}
					$values[] = $buf;
				} else {
					$start = $pos;
					while ( $pos < $length && ',' !== $valuesSql[ $pos ] && ')' !== $valuesSql[ $pos ] ) {
						++$pos;
					}
					$token = trim( substr( $valuesSql, $start, $pos - $start ) );
					if ( 'NULL' === strtoupper( $token ) ) {
						$values[] = null;
					} elseif ( 'DEFAULT' === strtoupper( $token ) ) {
						$values[] = $default;
					} elseif ( is_numeric( $token ) ) {
						$values[] = (int) $token;
					} else {
						$values[] = $token;
					}
				}
				while ( $pos < $length && ' ' === $valuesSql[ $pos ] ) {
					++$pos;
				}
				if ( $pos < $length && ',' === $valuesSql[ $pos ] ) {
					++$pos;
				}
			}
			if ( count( $values ) === count( $columns ) ) {
				// A column given as DEFAULT is as if it was left out of the row.
				$this->participants[] = array_filter( array_combine( $columns, $values ), static fn( mixed $value ): bool => $value !== $default );
				++$inserted;
			}
		}

		return $inserted;
	}

	/** @return array<string,mixed> */
	private function snapshot(): array {
		return array(
			'groups'       => $this->groups,
			'userScopes'   => $this->userScopes,
			'participants' => $this->participants,
			'auditRows'    => $this->auditRows,
			'nextGroupId'  => $this->nextGroupId,
			'insert_id'    => $this->insert_id,
		);
	}

	/** @param array<string,mixed> $snap */
	private function restore( array $snap ): void {
		$this->groups       = $snap['groups'];
		$this->userScopes   = $snap['userScopes'];
		$this->participants = $snap['participants'];
		$this->auditRows    = $snap['auditRows'];
		$this->nextGroupId  = (int) $snap['nextGroupId'];
		$this->insert_id    = (int) $snap['insert_id'];
	}
}

final class ParticipantImportTest extends TestCase {
	private static int $nextUserId = 7000;
	private mixed $originalWpdb;
	private ParticipantImportWpdb $db;
	private int $userId = 0;

	protected function setUp(): void {
		$this->originalWpdb                     = $GLOBALS['wpdb'];
		$this->db                               = new ParticipantImportWpdb();
		$GLOBALS['wpdb']                        = $this->db;
		$GLOBALS['clm_test_users']              = array();
		$GLOBALS['clm_test_filters']            = array();
		$GLOBALS['clm_test_user_meta']          = array();
		$GLOBALS['clm_test_user_meta_updates']  = array();
		$GLOBALS['clm_test_session_token']      = 'participant-import-session';
		$GLOBALS['clm_test_auth_cookie_user_id'] = null;
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_ssl']                = true;

		$this->db->groups[1] = array(
			'id'                       => 1,
			'public_id'                => 'grp-1',
			'label'                    => 'Group 1',
			'primary_participant_id'   => null,
			'assistant_participant_id' => null,
			'display_order'            => 1,
			'active'                   => 1,
			'created_at'               => '2026-01-01 00:00:00',
			'updated_at'               => '2026-01-01 00:00:00',
			'deleted_at'               => null,
			'merged_into_group_id'     => null,
		);
		$this->db->groups[2] = array(
			'id'                       => 2,
			'public_id'                => 'grp-2',
			'label'                    => 'Group 2',
			'primary_participant_id'   => null,
			'assistant_participant_id' => null,
			'display_order'            => 2,
			'active'                   => 1,
			'created_at'               => '2026-01-01 00:00:00',
			'updated_at'               => '2026-01-01 00:00:00',
			'deleted_at'               => null,
			'merged_into_group_id'     => null,
		);

		$this->actAsSecretary();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                            = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id']        = 0;
		$GLOBALS['clm_test_session_token']          = '';
		$GLOBALS['clm_test_auth_cookie_user_id']    = null;
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_filters']                = array();
		$GLOBALS['clm_test_clean_user_cache_hook']  = null;
	}

	private function actAsCoordinator(): void {
		$this->userId                               = ++self::$nextUserId;
		$GLOBALS['clm_test_current_user_id']        = $this->userId;
		$enabled                                    = array_fill_keys( Capabilities::coordinator_defaults(), true );
		$caps                                       = array();
		foreach ( Capabilities::all() as $cap ) {
			$caps[ $cap ] = isset( $enabled[ $cap ] );
		}
		$GLOBALS['clm_test_users'][ $this->userId ] = new WP_User(
			$this->userId,
			array( Capabilities::ROLE_COORDINATOR ),
			$caps
		);
		$this->db->userScopes[ $this->userId ]      = array( 1, 2 );
	}

	private function actAsSecretary(): void {
		$this->userId                               = ++self::$nextUserId;
		$GLOBALS['clm_test_current_user_id']        = $this->userId;
		$GLOBALS['clm_test_users'][ $this->userId ] = new WP_User(
			$this->userId,
			array( Capabilities::ROLE_SECRETARY ),
			array_fill_keys( Capabilities::secretary_defaults(), true )
		);
		$this->db->userScopes[ $this->userId ]      = array( 1, 2 );
	}

	private function actAsGroupOverseer( array $groupIds ): void {
		$this->userId                               = ++self::$nextUserId;
		$GLOBALS['clm_test_current_user_id']        = $this->userId;
		$caps                                       = array_fill_keys( Capabilities::overseer_defaults(), true );
		$caps[ Capabilities::MANAGE_GROUP_MEMBERS ] = true;
		$GLOBALS['clm_test_users'][ $this->userId ] = new WP_User(
			$this->userId,
			array( Capabilities::ROLE_OVERSEER ),
			$caps
		);
		$this->db->userScopes[ $this->userId ]      = $groupIds;
	}

	public function test_parse_strips_bom_handles_crlf_and_quoted_multiline_notes(): void {
		$csv  = "\xEF\xBB\xBFfirst_name,last_name,gender,group_label,notes\r\n"
			. "Ada,Lovelace,F,Group 1,\"Line one\r\nLine two\"\r\n";
		$rows = Participant_Import::parse( $csv );

		self::assertCount( 1, $rows );
		self::assertSame( 'ready', $rows[0]['status'] );
		self::assertSame( 2, $rows[0]['line'] );
		self::assertSame( 'Ada', $rows[0]['firstName'] );
		self::assertSame( "Line one\nLine two", $rows[0]['payload']['notes'] );
	}

	public function test_parse_rejects_invalid_utf8_and_enforces_size_and_row_limits(): void {
		try {
			Participant_Import::parse( "first_name,last_name,gender,group_label\n\xFF\xFE,Bad,M,Group 1" );
			self::fail( 'Invalid UTF-8 must be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
			self::assertSame( 'import_invalid_utf8', $error->error_code() );
		}

		try {
			Participant_Import::parse( str_repeat( 'a', 200001 ) );
			self::fail( 'Oversized CSV must be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
			self::assertSame( 'import_too_large', $error->error_code() );
		}

		$lines = array( 'first_name,last_name,gender,group_label' );
		for ( $i = 1; $i <= 501; $i++ ) {
			$lines[] = "Pub{$i},Test,M,Group 1";
		}
		try {
			Participant_Import::parse( implode( "\n", $lines ) );
			self::fail( 'CSV with more than 500 rows must be rejected.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
			self::assertSame( 'import_too_large', $error->error_code() );
		}
	}

	public function test_formula_injection_prefixes_are_flagged_in_preview_and_blocked(): void {
		$csv     = implode(
			"\n",
			array(
				'first_name,last_name,gender,group_label,notes',
				'=CMD,Smith,M,Group 1,Normal',
				'Bob,+Jones,M,Group 1,Normal',
				'Cara,Lee,F,Group 1,"  @SUM(A1:A2)"',
				'Dan,Brown,M,Group 1,-1+1',
			)
		);
		$preview = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => $csv,
			)
		);

		self::assertSame( 0, $preview['ready'] );
		self::assertSame( 4, $preview['blocked'] );
		foreach ( $preview['rows'] as $row ) {
			self::assertSame( 'error', $row['status'] );
			self::assertStringContainsString( 'spreadsheet formula character', implode( ' ', $row['errors'] ) );
		}
		self::assertSame( array(), $this->db->participants );
	}

	public function test_validation_parity_catches_gender_baptism_pioneer_date_and_privileged_flag_rules(): void {
		$csv = implode(
			"\n",
			array(
				'first_name,last_name,gender,group_label,is_baptized,is_elder,pioneer_status,is_continuous_auxiliary,is_approved_bible_reading,date_of_birth,baptism_date,is_cleaning_coordinator,is_territory_servant',
				'Sister,Reader,F,Group 1,yes,no,none,no,yes,1990-01-01,2010-01-01,no,no',
				'Unbaptized,Elder,M,Group 1,no,yes,none,no,no,1990-01-01,,no,no',
				'Conflict,Pioneer,F,Group 1,yes,no,regular,yes,no,1990-01-01,2010-01-01,no,no',
				'Future,Birth,M,Group 1,yes,no,none,no,no,2099-01-01,,no,no',
				'Bad,Cleaning,M,Group 1,yes,no,none,no,no,1990-01-01,2010-01-01,yes,no',
				'Bad,Territory,M,Group 1,yes,no,none,no,no,1990-01-01,2010-01-01,no,yes',
			)
		);

		$preview = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => $csv,
			)
		);

		self::assertSame( 0, $preview['ready'] );
		self::assertSame( 6, $preview['blocked'] );
		self::assertStringContainsString( 'male participants', implode( ' ', $preview['rows'][0]['errors'] ) );
		self::assertStringContainsString( 'baptized publisher', implode( ' ', $preview['rows'][1]['errors'] ) );
		self::assertStringContainsString( 'continuous auxiliary pioneer', implode( ' ', $preview['rows'][2]['errors'] ) );
		self::assertStringContainsString( 'cannot be in the future', implode( ' ', $preview['rows'][3]['errors'] ) );
		self::assertStringContainsString( 'cleaning coordinators', implode( ' ', $preview['rows'][4]['errors'] ) );
		self::assertStringContainsString( 'territory servants', implode( ' ', $preview['rows'][5]['errors'] ) );
	}

	public function test_an_appointed_only_approval_is_refused_under_its_own_name(): void {
		$preview = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => "first_name,last_name,gender,group_label,is_approved_counselor\nPlain,Brother,M,Group 1,1\n",
			)
		);
		self::assertSame( array( 'Auxiliary Classroom Counselor approval is available only to male elders and ministerial servants.' ), $preview['rows'][0]['errors'] );

		$preview = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => "first_name,last_name,gender,group_label,is_approved_what_would_you_say\nPlain,Brother,M,Group 1,1\n",
			)
		);
		self::assertSame( array( 'What Would You Say? approval is available only to male elders and ministerial servants.' ), $preview['rows'][0]['errors'] );
	}

	/** The header shown on the import page and in the sample file is the whole list the server accepts. */
	public function test_the_sample_file_has_every_column_the_import_accepts(): void {
		$script = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertSame( 1, preg_match( '/const PARTICIPANT_IMPORT_COLUMNS = \[(.*?)\];/s', $script, $list ) );
		preg_match_all( "/'([a-z_]+)'/", $list[1], $columns );
		self::assertSame( Participant_Import::COLUMNS, $columns[1] );
	}

	public function test_commit_requires_matching_sha256_from_preview(): void {
		$csv     = "first_name,last_name,gender,group_label\nAda,Lovelace,F,Group 1\n";
		$preview = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => $csv,
			)
		);
		self::assertSame( hash( 'sha256', $csv ), $preview['sha256'] );

		try {
			Participant_Import::handle(
				array(
					'mode' => 'commit',
					'csv'  => $csv,
				)
			);
			self::fail( 'Commit without expectedSha256 must fail with 400.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
			self::assertSame( 'preview_required', $error->error_code() );
		}

		try {
			Participant_Import::handle(
				array(
					'mode'           => 'commit',
					'csv'            => $csv . "Grace,Hopper,F,Group 1\n",
					'expectedSha256' => $preview['sha256'],
				)
			);
			self::fail( 'Commit with mismatched SHA-256 must fail with 409.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'file_changed', $error->error_code() );
		}
	}

	public function test_secretary_can_create_missing_groups_and_import_150_encrypted_publishers_with_audit(): void {
		$this->actAsCoordinator();
		$lines = array( 'first_name,last_name,gender,group_label,is_baptized,is_elder,date_of_birth,baptism_date,hope,notes' );
		for ( $i = 1; $i <= 150; $i++ ) {
			$group   = $i <= 75 ? 'Group 3' : 'Group 4';
			$lines[] = "Pub{$i},Roster,M,{$group},yes,no,1985-05-10,2005-06-15,other_sheep,Private note {$i}";
		}
		$csv = implode( "\n", $lines );

		$preview = Participant_Import::handle(
			array(
				'mode'                => 'preview',
				'csv'                 => $csv,
				'createMissingGroups' => true,
			)
		);
		self::assertSame( 150, $preview['ready'] );
		self::assertSame( 0, $preview['blocked'] );
		self::assertSame( array( 'Group 3', 'Group 4' ), $preview['missingGroups'] );
		self::assertSame( array(), $this->db->participants );

		$commit = Participant_Import::handle(
			array(
				'mode'                => 'commit',
				'csv'                 => $csv,
				'createMissingGroups' => true,
				'expectedSha256'      => $preview['sha256'],
			)
		);

		self::assertSame( 150, $commit['saved'] );
		self::assertSame( 2, $commit['createdGroups'] );
		self::assertSame( 0, $commit['skipped'] );
		self::assertCount( 150, $this->db->participants );

		$first = $this->db->participants[0];
		self::assertNull( $first['notes'] );
		self::assertIsString( $first['private_payload_encrypted'] );
		$decrypted = Security::decrypt_json(
			(string) $first['private_payload_encrypted'],
			'participant.private',
			(string) $first['id'],
			(int) $first['group_id']
		);
		self::assertSame( '1985-05-10', $decrypted['dateOfBirth'] );
		self::assertSame( '2005-06-15', $decrypted['baptismDate'] );
		self::assertSame( 'other_sheep', $decrypted['hope'] );
		self::assertSame( 'Private note 1', $decrypted['notes'] );

		$importAudits = array_values(
			array_filter(
				$this->db->auditRows,
				static fn( array $audit ): bool => 'participant.import' === ( $audit['action_name'] ?? '' )
			)
		);
		self::assertCount( 1, $importAudits );
		self::assertSame( $preview['sha256'], $importAudits[0]['object_id'] );
		$meta = json_decode( (string) $importAudits[0]['metadata'], true );
		self::assertSame( 150, $meta['saved'] );
		self::assertSame( 2, $meta['group_count'] );
		self::assertSame( 0, $meta['skipped'] );
	}

	public function test_group_overseer_can_import_into_own_group_and_is_blocked_from_other_or_missing_groups(): void {
		$this->actAsGroupOverseer( array( 1 ) );

		$csv     = implode(
			"\n",
			array(
				'first_name,last_name,gender,group_label',
				'Allowed,Member,M,Group 1',
				'Other,GroupMember,F,Group 2',
				'Missing,GroupMember,M,Group 99',
			)
		);
		$preview = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => $csv,
			)
		);

		self::assertSame( 1, $preview['ready'] );
		self::assertSame( 2, $preview['blocked'] );
		self::assertSame( 'ready', $preview['rows'][0]['status'] );
		self::assertSame( 'error', $preview['rows'][1]['status'] );
		self::assertStringContainsString( 'do not have permission', implode( ' ', $preview['rows'][1]['errors'] ) );
		self::assertSame( 'error', $preview['rows'][2]['status'] );
		self::assertStringContainsString( 'clm_manage_access', implode( ' ', $preview['rows'][2]['errors'] ) );

		try {
			Participant_Import::handle(
				array(
					'mode'                => 'preview',
					'csv'                 => $csv,
					'createMissingGroups' => true,
				)
			);
			self::fail( 'Group overseer without clm_manage_access must not be allowed to enable createMissingGroups.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
			self::assertSame( 'forbidden', $error->error_code() );
		}

		$commit = Participant_Import::handle(
			array(
				'mode'           => 'commit',
				'csv'            => $csv,
				'conflictPolicy' => 'skip',
				'expectedSha256' => $preview['sha256'],
			)
		);
		self::assertSame( 1, $commit['saved'] );
		self::assertSame( 2, $commit['skipped'] );
		self::assertCount( 1, $this->db->participants );
		self::assertSame( 'Allowed', $this->db->participants[0]['first_name'] );
	}

	public function test_duplicates_in_file_and_against_existing_active_publishers_are_marked_conflict(): void {
		$this->db->participants[] = array(
			'id'         => 'existing-1',
			'group_id'   => 1,
			'first_name' => 'Existing',
			'last_name'  => 'Publisher',
			'active'     => 1,
		);

		$csv     = implode(
			"\n",
			array(
				'first_name,last_name,gender,group_label',
				'Existing,Publisher,M,Group 1',
				'New,Person,F,Group 1',
				'new,person,F,Group 1',
			)
		);
		$preview = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => $csv,
			)
		);

		self::assertSame( 1, $preview['ready'] );
		self::assertSame( 2, $preview['blocked'] );
		self::assertSame( 'conflict', $preview['rows'][0]['status'] );
		self::assertSame( 'ready', $preview['rows'][1]['status'] );
		self::assertSame( 'conflict', $preview['rows'][2]['status'] );

		try {
			Participant_Import::handle(
				array(
					'mode'           => 'commit',
					'csv'            => $csv,
					'conflictPolicy' => 'reject',
					'expectedSha256' => $preview['sha256'],
				)
			);
			self::fail( 'Reject policy must block commit when conflicts exist.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'import_blocked', $error->error_code() );
		}

		$commit = Participant_Import::handle(
			array(
				'mode'           => 'commit',
				'csv'            => $csv,
				'conflictPolicy' => 'skip',
				'expectedSha256' => $preview['sha256'],
			)
		);
		self::assertSame( 1, $commit['saved'] );
		self::assertSame( 2, $commit['skipped'] );
	}

	public function test_non_utf8_file_decoded_by_the_browser_is_refused(): void {
		try {
			Participant_Import::parse( "first_name,last_name,gender,group_label\nRen\u{FFFD},Smith,M,Group 1\n" );
			self::fail( 'A replacement character must be refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'import_invalid_utf8', $error->error_code() );
		}
	}

	public function test_past_leave_date_needs_active_no_even_without_an_active_column(): void {
		$rows = Participant_Import::parse( "first_name,last_name,gender,group_label,leave_date\nGone,Away,M,Group 1,2020-01-01\n" );
		self::assertSame( 'error', $rows[0]['status'] );
		self::assertStringContainsString( 'departure date', implode( ' ', $rows[0]['errors'] ) );

		$rows = Participant_Import::parse( "first_name,last_name,gender,group_label,active,leave_date\nGone,Away,M,Group 1,no,2020-01-01\n" );
		self::assertSame( 'ready', $rows[0]['status'] );
	}

	public function test_inactive_and_same_named_groups_are_not_guessed_or_duplicated(): void {
		$this->actAsCoordinator();
		$this->db->groups[2]['active'] = 0;
		$this->db->groups[3]           = array_merge( $this->db->groups[1], array( 'id' => 3, 'public_id' => 'grp-3' ) );
		$preview                       = Participant_Import::handle(
			array(
				'mode'                => 'preview',
				'createMissingGroups' => true,
				'csv'                 => "first_name,last_name,gender,group_label\nA,One,M,Group 2\nB,Two,M,Group 1\n",
			)
		);
		self::assertSame( 0, $preview['ready'] );
		self::assertSame( array(), $preview['missingGroups'] );
		self::assertStringContainsString( 'is inactive', $preview['rows'][0]['errors'][0] );
		self::assertStringContainsString( 'More than one service group', $preview['rows'][1]['errors'][0] );
	}

	public function test_commit_audits_each_publisher_inside_the_transaction(): void {
		$csv     = "first_name,last_name,gender,group_label\nAda,Lovelace,F,Group 1\nGrace,Hopper,F,Group 1\n";
		$preview = Participant_Import::handle( array( 'mode' => 'preview', 'csv' => $csv ) );
		$this->db->queries = array();
		Participant_Import::handle( array( 'mode' => 'commit', 'csv' => $csv, 'expectedSha256' => $preview['sha256'] ) );

		$sql     = $this->db->queries;
		$commit  = array_search( 'COMMIT', $sql, true );
		$creates = array_filter( $sql, static fn( string $query ): bool => str_contains( $query, "'participant.create'" ) );
		self::assertNotEmpty( $creates, 'Each imported publisher has a participant.create audit row.' );
		self::assertLessThan( $commit, array_key_first( $creates ) );
	}

	public function test_rest_route_is_registered_with_browser_session_and_group_member_capability(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "'/participants/import'", $routes );
		self::assertStringContainsString( 'Participant_Import::handle(', $routes );
		self::assertStringContainsString( "'expectedSha256'", $routes );
		self::assertMatchesRegularExpression(
			"#'/participants/import'.*?array\(\),\s*false\s*\);#s",
			$routes,
			'POST /participants/import must pass $serialize = false so preview and pre-preparation run outside the provisioning lock.'
		);
	}

	public function test_commit_100_rows_into_two_groups_uses_single_lock_per_group_zero_savepoints_and_batched_inserts(): void {
		$lines = array( 'first_name,last_name,gender,group_label,notes' );
		for ( $i = 1; $i <= 100; $i++ ) {
			$group   = 0 === $i % 2 ? 'Group 1' : 'Group 2';
			$lines[] = "Batch{$i},Member,M,{$group},Note {$i}";
		}
		$csv = implode( "\n", $lines );

		$preview = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => $csv,
			)
		);
		self::assertSame( 100, $preview['ready'] );

		$this->db->queries = array();
		$commit            = Participant_Import::handle(
			array(
				'mode'           => 'commit',
				'csv'            => $csv,
				'conflictPolicy' => 'reject',
				'expectedSha256' => $preview['sha256'],
			)
		);

		self::assertSame( 100, $commit['saved'] );
		self::assertCount( 100, $this->db->participants );

		$for_update_locks = array_values(
			array_filter(
				$this->db->queries,
				static fn( string $q ): bool => str_contains( $q, 'FOR UPDATE' )
			)
		);
		self::assertLessThanOrEqual( 2, count( $for_update_locks ), 'Distinct target groups must be locked at most once each.' );
		self::assertCount( 2, $for_update_locks );
		self::assertStringContainsString( 'WHERE id = 1', $for_update_locks[0], 'Group locks must be acquired in ascending numeric order.' );
		self::assertStringContainsString( 'WHERE id = 2', $for_update_locks[1], 'Group locks must be acquired in ascending numeric order.' );

		$savepoints = array_filter(
			$this->db->queries,
			static fn( string $q ): bool => str_contains( $q, 'SAVEPOINT' )
		);
		self::assertCount( 0, $savepoints, 'reject mode must issue zero SAVEPOINT statements.' );

		$participant_inserts = array_filter(
			$this->db->queries,
			static fn( string $q ): bool => str_starts_with( trim( $q ), 'INSERT INTO `wp_clm_participants`' )
		);
		self::assertGreaterThanOrEqual( 1, count( $participant_inserts ) );
		self::assertLessThanOrEqual( 2, count( $participant_inserts ), '100 rows must be written via batched multi-row INSERTs.' );
	}

	public function test_profile_500_rows_preview_existing_groups_and_two_created_groups(): void {
		$this->actAsCoordinator();

		// 1. 500-row preview + commit into 2 existing groups.
		$existing_lines = array( 'first_name,last_name,gender,group_label,date_of_birth,notes' );
		for ( $i = 1; $i <= 500; $i++ ) {
			$group            = $i <= 250 ? 'Group 2' : 'Group 1';
			$existing_lines[] = "Existing{$i},Publisher,M,{$group},1990-01-01,Private {$i}";
		}
		$existing_csv = implode( "\n", $existing_lines );

		$this->db->queries = array();
		$preview           = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => $existing_csv,
			)
		);
		self::assertSame( 500, $preview['ready'] );
		self::assertCount(
			0,
			array_filter( $this->db->queries, static fn( string $q ): bool => str_contains( $q, 'GET_LOCK(' ) || str_contains( $q, 'FOR UPDATE' ) || str_contains( $q, 'SAVEPOINT' ) ),
			'Preview must acquire zero advisory locks and run zero FOR UPDATE or SAVEPOINT queries.'
		);

		$this->db->queries = array();
		$commit_existing   = Participant_Import::handle(
			array(
				'mode'           => 'commit',
				'csv'            => $existing_csv,
				'conflictPolicy' => 'reject',
				'expectedSha256' => $preview['sha256'],
			)
		);
		self::assertSame( 500, $commit_existing['saved'] );
		self::assertCount( 500, $this->db->participants );

		$digest_start = null;
		$digest_end   = null;
		foreach ( $this->db->queries as $idx => $q ) {
			if ( str_contains( $q, 'GET_LOCK(' ) && str_contains( $q, 'clm_support_digest_' ) ) {
				$digest_start = $idx;
			}
			if ( str_contains( $q, 'RELEASE_LOCK(' ) && str_contains( $q, 'clm_support_digest_' ) ) {
				$digest_end = $idx;
			}
		}
		self::assertNotNull( $digest_start, 'Commit must acquire Support_Digest_Lock.' );
		self::assertNotNull( $digest_end, 'Commit must release Support_Digest_Lock.' );
		$under_digest_lock = array_slice( $this->db->queries, $digest_start + 1, $digest_end - $digest_start - 1 );
		self::assertLessThan( 40, count( $under_digest_lock ), '500-row commit into existing groups must run fewer than 40 SQL statements under Support_Digest_Lock.' );
		self::assertCount( 0, array_filter( $under_digest_lock, static fn( string $q ): bool => str_contains( $q, 'SAVEPOINT' ) ) );
		self::assertCount( 2, array_filter( $under_digest_lock, static fn( string $q ): bool => str_contains( $q, 'FOR UPDATE' ) ) );
		$batched_inserts = array_filter( $under_digest_lock, static fn( string $q ): bool => str_starts_with( trim( $q ), 'INSERT INTO `wp_clm_participants`' ) );
		self::assertGreaterThanOrEqual( 1, count( $batched_inserts ) );
		self::assertLessThanOrEqual( 10, count( $batched_inserts ) );

		// 2. 500-row commit with 2 newly created groups.
		$this->db->participants = array();
		$created_lines          = array( 'first_name,last_name,gender,group_label,notes' );
		for ( $i = 1; $i <= 500; $i++ ) {
			$group           = $i <= 250 ? 'New Group A' : 'New Group B';
			$created_lines[] = "Created{$i},Publisher,F,{$group},Secret {$i}";
		}
		$created_csv     = implode( "\n", $created_lines );
		$created_preview = Participant_Import::handle(
			array(
				'mode'                => 'preview',
				'csv'                 => $created_csv,
				'createMissingGroups' => true,
			)
		);
		self::assertSame( 500, $created_preview['ready'] );

		$this->db->queries = array();
		$commit_created    = Participant_Import::handle(
			array(
				'mode'                => 'commit',
				'csv'                 => $created_csv,
				'conflictPolicy'      => 'reject',
				'createMissingGroups' => true,
				'expectedSha256'      => $created_preview['sha256'],
			)
		);
		self::assertSame( 500, $commit_created['saved'] );
		self::assertSame( 2, $commit_created['createdGroups'] );
		self::assertCount( 500, $this->db->participants );

		$access_start = null;
		$access_end   = null;
		foreach ( $this->db->queries as $idx => $q ) {
			if ( str_contains( $q, 'GET_LOCK(' ) && str_contains( $q, 'clm_access_' ) ) {
				$access_start = $idx;
			}
			if ( str_contains( $q, 'RELEASE_LOCK(' ) && str_contains( $q, 'clm_access_' ) ) {
				$access_end = $idx;
			}
		}
		self::assertNotNull( $access_start, 'Commit must acquire Access provisioning lock.' );
		self::assertNotNull( $access_end, 'Commit must release Access provisioning lock.' );
		$under_access_lock = array_slice( $this->db->queries, $access_start + 1, $access_end - $access_start - 1 );
		self::assertLessThan( 60, count( $under_access_lock ), '500-row commit with two created groups must run fewer than 60 SQL statements under Access::with_provisioning_lock().' );

		// Verify AAD binding on a newly created group participant.
		$sample    = $this->db->participants[0];
		$decrypted = Security::decrypt_json(
			(string) $sample['private_payload_encrypted'],
			'participant.private',
			(string) $sample['id'],
			(int) $sample['group_id']
		);
		self::assertSame( 'Secret 1', $decrypted['notes'] );
	}

	public function test_skip_mode_falls_back_on_wpdb_refused_and_commits_valid_rows(): void {
		$csv = implode(
			"\n",
			array(
				'first_name,last_name,gender,group_label',
				'Alice,Good,F,Group 1',
				'BadEmoji,RefusedName,M,Group 1',
				'Charlie,Valid,M,Group 2',
			)
		);

		$preview = Participant_Import::handle(
			array(
				'mode'           => 'preview',
				'csv'            => $csv,
				'conflictPolicy' => 'skip',
			)
		);
		self::assertSame( 3, $preview['ready'] );

		$this->db->refuseText = 'RefusedName';
		$this->db->queries    = array();
		$commit               = Participant_Import::handle(
			array(
				'mode'           => 'commit',
				'csv'            => $csv,
				'conflictPolicy' => 'skip',
				'expectedSha256' => $preview['sha256'],
			)
		);

		self::assertSame( 2, $commit['saved'] );
		self::assertSame( 1, $commit['skipped'] );
		self::assertCount( 2, $this->db->participants );
		self::assertSame( array( 'Alice', 'Charlie' ), array_column( $this->db->participants, 'first_name' ) );
		self::assertSame( 'ready', $commit['rows'][0]['status'] );
		self::assertSame( 'error', $commit['rows'][1]['status'] );
		self::assertStringContainsString( 'cannot store a character', implode( ' ', $commit['rows'][1]['errors'] ) );
		self::assertSame( 'ready', $commit['rows'][2]['status'] );
	}

	public function test_commit_rejects_with_403_when_capability_is_revoked_before_lock_acquisition(): void {
		$csv     = "first_name,last_name,gender,group_label\nAda,Lovelace,F,Group 1\n";
		$preview = Participant_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => $csv,
			)
		);

		$uid                                       = $this->userId;
		$GLOBALS['clm_test_clean_user_cache_hook'] = static function ( int $cleared_uid ) use ( $uid ): void {
			if ( $cleared_uid === $uid && isset( $GLOBALS['clm_test_users'][ $uid ] ) ) {
				$GLOBALS['clm_test_users'][ $uid ]->allcaps[ Capabilities::MANAGE_GROUP_MEMBERS ] = false;
				$GLOBALS['clm_test_users'][ $uid ]->caps[ Capabilities::MANAGE_GROUP_MEMBERS ]    = false;
			}
		};

		try {
			Participant_Import::handle(
				array(
					'mode'           => 'commit',
					'csv'            => $csv,
					'expectedSha256' => $preview['sha256'],
				)
			);
			self::fail( 'Commit must fail with 403 when clm_manage_group_members is revoked before lock acquisition.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
			self::assertSame( 'forbidden', $error->error_code() );
		}
		self::assertSame( array(), $this->db->participants );
	}

	/** @return array<string,mixed> */
	private function previewThenCommit( string $csv, string $policy = 'reject', bool $createMissingGroups = false ): array {
		$preview = Participant_Import::handle( array( 'mode' => 'preview', 'csv' => $csv, 'createMissingGroups' => $createMissingGroups ) );
		return $this->commitCsv( $csv, $preview['sha256'], $policy, $createMissingGroups );
	}

	/** @return array<string,mixed> */
	private function commitCsv( string $csv, string $sha256, string $policy = 'reject', bool $createMissingGroups = false ): array {
		return Participant_Import::handle(
			array(
				'mode'                => 'commit',
				'csv'                 => $csv,
				'conflictPolicy'      => $policy,
				'createMissingGroups' => $createMissingGroups,
				'expectedSha256'      => $sha256,
			)
		);
	}

	public function test_names_with_accents_are_imported_in_file_order_beside_batched_rows(): void {
		$csv = implode(
			"\n",
			array(
				'first_name,last_name,gender,group_label,notes',
				'Alice,First,F,Group 1,Plain',
				'Bob,Second,M,Group 2,Plain',
				'René,Müller,M,Group 1,Né à Genève',
				'Cara,Fourth,F,Group 1,Plain',
				'Dan,Fifth,M,Group 2,Naïve',
			)
		);

		$this->db->queries = array();
		$commit            = $this->previewThenCommit( $csv );

		self::assertSame( 5, $commit['saved'] );
		self::assertSame( 0, $commit['skipped'] );
		self::assertSame( array( 'Alice', 'Bob', 'René', 'Cara', 'Dan' ), array_column( $this->db->participants, 'first_name' ) );
		self::assertSame( 'Müller', $this->db->participants[2]['last_name'] );
		$rene    = $this->db->participants[2];
		$private = Security::decrypt_json( (string) $rene['private_payload_encrypted'], 'participant.private', (string) $rene['id'], 1 );
		self::assertSame( 'Né à Genève', $private['notes'] );
		$batches = array_filter( $this->db->queries, static fn( string $q ): bool => str_starts_with( $q, 'INSERT INTO `wp_clm_participants`' ) );
		self::assertCount( 2, $batches, 'The rows before and after the accented name still go in batches.' );
	}

	public function test_a_character_the_database_cannot_store_names_its_own_line(): void {
		$csv = implode(
			"\n",
			array(
				'first_name,last_name,gender,group_label',
				'Alice,Good,F,Group 1',
				'Zoë,Ncube,F,Group 1',
				'Smiley😀,Refused,M,Group 1',
				'Charlie,Valid,M,Group 2',
			)
		);
		$this->db->refuseText = '😀';

		try {
			$this->previewThenCommit( $csv );
			self::fail( 'Reject mode must refuse the whole file.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 400, $error->status() );
			self::assertSame( 'import_unsupported_text', $error->error_code() );
			self::assertStringStartsWith( 'Line 4: ', $error->getMessage() );
		}
		self::assertSame( array(), $this->db->participants );

		$commit = $this->previewThenCommit( $csv, 'skip' );
		self::assertSame( 3, $commit['saved'] );
		self::assertSame( array( 'Alice', 'Zoë', 'Charlie' ), array_column( $this->db->participants, 'first_name' ) );
		self::assertSame( array( 'ready', 'ready', 'error', 'ready' ), array_column( $commit['rows'], 'status' ) );
	}

	public function test_a_refused_batch_names_the_refused_line_in_reject_mode(): void {
		$csv                  = "first_name,last_name,gender,group_label\nAlice,Good,F,Group 1\nBob,RefusedName,M,Group 1\n";
		$this->db->refuseText = 'RefusedName';
		try {
			$this->previewThenCommit( $csv );
			self::fail( 'Reject mode must refuse the whole file.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'import_unsupported_text', $error->error_code() );
			self::assertStringStartsWith( 'Line 3: ', $error->getMessage() );
		}
		self::assertSame( array(), $this->db->participants );
	}

	public function test_the_same_file_committed_twice_at_once_is_saved_once(): void {
		$this->actAsCoordinator();
		$csv     = "first_name,last_name,gender,group_label\nAda,Lovelace,F,Group 1\nGrace,Hopper,F,Group 3\n";
		$preview = Participant_Import::handle( array( 'mode' => 'preview', 'csv' => $csv, 'createMissingGroups' => true ) );
		self::assertSame( 2, $preview['ready'] );

		// The second commit has read the names when the first one saves them.
		$first                  = null;
		$this->db->onAccessLock = function () use ( &$first, $csv, $preview ): void {
			$first = $this->commitCsv( $csv, $preview['sha256'], 'reject', true );
		};
		try {
			$this->commitCsv( $csv, $preview['sha256'], 'reject', true );
			self::fail( 'The second import must be blocked.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'import_blocked', $error->error_code() );
		}
		self::assertSame( 2, $first['saved'] );
		self::assertSame( array( 'Ada', 'Grace' ), array_column( $this->db->participants, 'first_name' ) );
		self::assertSame( array( 'Group 1', 'Group 2', 'Group 3' ), array_values( array_column( $this->db->groups, 'label' ) ) );

		// Skip mode has nothing left to save either.
		$this->db->participants = array();
		$this->db->onAccessLock = function () use ( $csv, $preview ): void {
			$this->commitCsv( $csv, $preview['sha256'], 'skip', true );
		};
		try {
			$this->commitCsv( $csv, $preview['sha256'], 'skip', true );
			self::fail( 'No row is left to import.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'import_empty', $error->error_code() );
		}
		self::assertCount( 2, $this->db->participants );
	}

	public function test_skip_mode_uses_a_group_and_skips_a_name_saved_while_it_waited(): void {
		$this->actAsCoordinator();
		$other   = "first_name,last_name,gender,group_label\nAda,Lovelace,F,Group 3\n";
		$csv     = "first_name,last_name,gender,group_label,notes\nAda,Lovelace,F,Group 3,One\nGrace,Hopper,F,Group 3,Two\nMary,Jackson,F,Group 1,Three\n";
		$preview = Participant_Import::handle( array( 'mode' => 'preview', 'csv' => $csv, 'createMissingGroups' => true ) );
		self::assertSame( 3, $preview['ready'] );

		$this->db->onAccessLock = function () use ( $other ): void {
			$this->previewThenCommit( $other, 'reject', true );
		};
		$commit = $this->commitCsv( $csv, $preview['sha256'], 'skip', true );

		self::assertSame( 2, $commit['saved'] );
		self::assertSame( 1, $commit['skipped'] );
		self::assertSame( 0, $commit['createdGroups'] );
		self::assertSame( array(), $commit['missingGroups'] );
		self::assertSame( array( 'conflict', 'ready', 'ready' ), array_column( $commit['rows'], 'status' ) );
		self::assertStringContainsString( 'already exists', $commit['rows'][0]['errors'][0] );
		self::assertSame( array( 'Ada', 'Grace', 'Mary' ), array_column( $this->db->participants, 'first_name' ) );
		self::assertSame( array( 'Group 1', 'Group 2', 'Group 3' ), array_values( array_column( $this->db->groups, 'label' ) ) );

		// The private details are bound to the group that exists by now.
		$grace = $this->db->participants[1];
		self::assertSame( $this->db->participants[0]['group_id'], $grace['group_id'] );
		$private = Security::decrypt_json( (string) $grace['private_payload_encrypted'], 'participant.private', (string) $grace['id'], (int) $grace['group_id'] );
		self::assertSame( 'Two', $private['notes'] );
	}

	public function test_a_group_replaced_while_the_import_waited_gets_the_publisher(): void {
		$csv     = "first_name,last_name,gender,group_label,notes\nAda,Lovelace,F,Group 2,Kept\n";
		$preview = Participant_Import::handle( array( 'mode' => 'preview', 'csv' => $csv ) );

		$this->db->onAccessLock = function (): void {
			$this->db->groups[5]                      = array_merge( $this->db->groups[2], array( 'id' => 5, 'public_id' => 'grp-5' ) );
			$this->db->groups[2]['label']             = 'Renamed';
			$this->db->userScopes[ $this->userId ][] = 5;
		};
		self::assertSame( 1, $this->commitCsv( $csv, $preview['sha256'] )['saved'] );

		$ada = $this->db->participants[0];
		self::assertSame( 5, (int) $ada['group_id'] );
		self::assertSame( 'Kept', Security::decrypt_json( (string) $ada['private_payload_encrypted'], 'participant.private', (string) $ada['id'], 5 )['notes'] );
	}

	public function test_every_column_of_a_validated_row_is_saved_by_a_batch(): void {
		$this->actAsCoordinator();
		$csv = implode(
			"\n",
			array(
				'first_name,last_name,gender,group_label,is_continuous_auxiliary,pioneer_status,join_date,leave_date,is_territory_servant,is_elder,is_approved_parking_attendant',
				'Steady,Auxiliary,M,Group 1,yes,none,2020-01-31,2099-12-31,yes,yes,yes',
				'Regular,Pioneer,M,Group 2,no,regular,,,no,no,no',
			)
		);
		self::assertSame( 2, $this->previewThenCommit( $csv )['saved'] );
		self::assertCount( 1, array_filter( $this->db->queries, static fn( string $q ): bool => str_starts_with( $q, 'INSERT INTO `wp_clm_participants`' ) ), 'Both rows go in one batch.' );

		foreach ( Participant_Import::parse( $csv ) as $index => $row ) {
			$saved = $this->db->participants[ $index ];
			foreach ( $row['prepared']['data'] as $column => $value ) {
				self::assertArrayHasKey( $column, $saved );
				self::assertSame( $value, $saved[ $column ], $column );
			}
		}
		// Only the first row sets this column; the other one keeps the database's default.
		self::assertGreaterThan( 202000, $this->db->participants[0]['continuous_auxiliary_since'] );
		self::assertArrayNotHasKey( 'continuous_auxiliary_since', $this->db->participants[1] );
	}

	public function test_a_column_added_to_publishers_later_is_not_dropped_by_a_batch(): void {
		$items = array();
		foreach ( array( 'a', 'b' ) as $id ) {
			$items[] = array(
				'rowIndex' => 0,
				'id'       => $id,
				'groupId'  => 1,
				'groupKey' => 'group 1',
				'data'     => array(
					'id'                => $id,
					'first_name'        => "O'Neil 100%",
					'is_added_tomorrow' => 1,
				),
				'private'  => array(),
			);
		}
		$insert = new \ReflectionMethod( Participant_Import::class, 'insert_chunk' );
		$insert->invoke( null, $items );
		self::assertSame( array_column( $items, 'data' ), $this->db->participants );
	}
}
