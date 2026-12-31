<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Audit;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Auxiliary_Pioneer;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Rest\Controller;
use PHPUnit\Framework\TestCase;

/**
 * In-memory wpdb double for auxiliary pioneer applications: the publishers,
 * their groups, the applications, the accounts' publisher links and the
 * inbox items the answers leave.
 */
final class AuxiliaryPioneerWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var array<string,array<string,mixed>> Publisher rows by id. */
	public array $participants = array();
	/** @var array<int,string> Group labels by id. */
	public array $groups = array();
	/** @var list<array<string,mixed>> Rows of auxiliary_pioneer_applications. */
	public array $applications = array();
	/** @var array<int,string> Publisher linked to each WordPress account. */
	public array $links = array();
	/** @var list<array<string,mixed>> Rows of notifications. */
	public array $notifications = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<string> Every statement, in order. */
	public array $queries = array();
	/** A statement whose text contains this fails, as a database error would. */
	public ?string $failQuery = null;
	/** Runs once just before the next application is moved out of open: someone else getting there first. */
	public ?Closure $beforeResolve = null;
	public bool $deviceRevoked     = false;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'auxiliary_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	public function esc_like( string $text ): string {
		return $text;
	}

	/** @return array{query:string,args:list<mixed>} */
	private function statement( string $token ): array {
		$statement       = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		$this->queries[] = $statement['query'];
		return $statement;
	}

	private function fails( string $query ): bool {
		$this->last_error = '';
		if ( null !== $this->failQuery && str_contains( $query, $this->failQuery ) ) {
			$this->last_error = 'forced failure';
			return true;
		}
		return false;
	}

	/** @return array<string,mixed>|null */
	private function person( string $id ): ?array {
		$row = $this->participants[ $id ] ?? null;
		return null === $row ? null : array( 'id' => $id ) + $row;
	}

	public function get_var( string $token ): mixed {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( 'SELECT DATABASE()' === $query ) {
			return 'clm_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( 'SHOW TABLES LIKE %s' === $query ) {
			return (string) $args[0];
		}
		if ( 'SELECT participant_id FROM %i WHERE id = %s' === $query ) {
			foreach ( $this->applications as $row ) {
				if ( $row['id'] === $args[1] ) {
					return $row['participant_id'];
				}
			}
			return null;
		}
		if ( "SELECT COUNT(*) FROM %i WHERE status = 'open' AND (year * 100 + month) >= %d" === $query ) {
			return (string) count( array_filter( $this->applications, static fn ( array $row ): bool => 'open' === $row['status'] && (int) $row['year'] * 100 + (int) $row['month'] >= (int) $args[1] ) );
		}
		if ( str_contains( $query, 'SELECT COUNT(*) FROM %i WHERE recipient_participant_id = %s AND read_at IS NULL' ) ) {
			return (string) count( array_filter( $this->notifications, static fn ( array $row ): bool => $row['recipient_participant_id'] === $args[1] && null === $row['read_at'] ) );
		}
		return null;
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return array();
		}
		if ( "SELECT participant_id FROM %i WHERE year = %d AND month = %d AND status = 'approved' LIMIT %d" === $query ) {
			$out = array();
			foreach ( $this->applications as $row ) {
				if ( 'approved' === $row['status'] && (int) $row['year'] === (int) $args[1] && (int) $row['month'] === (int) $args[2] ) {
					$out[] = $row['participant_id'];
				}
			}
			return $out;
		}
		if ( "SELECT id FROM %i WHERE status = 'open' AND (year * 100 + month) < %d ORDER BY created_at, id LIMIT %d" === $query ) {
			$rows = array_values( array_filter( $this->applications, static fn ( array $row ): bool => 'open' === $row['status'] && (int) $row['year'] * 100 + (int) $row['month'] < (int) $args[1] ) );
			usort( $rows, static fn ( array $a, array $b ): int => array( $a['created_at'], $a['id'] ) <=> array( $b['created_at'], $b['id'] ) );
			return array_column( array_slice( $rows, 0, (int) $args[2] ), 'id' );
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( str_contains( $query, 'SELECT revoked_at FROM %i WHERE id = %s' ) ) {
			return array( 'revoked_at' => $this->deviceRevoked ? '2026-12-13 09:00:00' : null );
		}
		if (
			in_array(
				$query,
				array(
					'SELECT id, first_name, last_name FROM %i WHERE id = %s',
					'SELECT first_name, last_name, gender FROM %i WHERE id = %s',
					'SELECT active, leave_date, pioneer_status FROM %i WHERE id = %s',
					'SELECT id, first_name, last_name, active, leave_date, is_baptized, pioneer_status, is_continuous_auxiliary FROM %i WHERE id = %s',
					'SELECT * FROM %i WHERE id = %s FOR UPDATE',
					'SELECT id, group_id, active, leave_date, is_baptized, pioneer_status, is_continuous_auxiliary FROM %i WHERE id = %s FOR UPDATE',
				),
				true
			)
		) {
			return $this->person( (string) $args[1] );
		}
		if ( "SELECT id, continuous, status FROM %i WHERE participant_id = %s AND year = %d AND month = %d AND status IN ('open','approved') ORDER BY created_at, id LIMIT 1 FOR UPDATE" === $query ) {
			foreach ( $this->applications as $row ) {
				if ( $row['participant_id'] === $args[1] && (int) $row['year'] === (int) $args[2] && (int) $row['month'] === (int) $args[3] && in_array( $row['status'], array( 'open', 'approved' ), true ) ) {
					return $row;
				}
			}
			return null;
		}
		if ( 'SELECT id, year, month, continuous, status, created_at, resolved_at FROM %i WHERE id = %s AND participant_id = %s' === $query ) {
			foreach ( $this->applications as $row ) {
				if ( $row['id'] === $args[1] && $row['participant_id'] === $args[2] ) {
					return $row;
				}
			}
			return null;
		}
		if ( 'SELECT id, participant_id, year, month, continuous, status, continuous_applied_at FROM %i WHERE id = %s FOR UPDATE' === $query ) {
			foreach ( $this->applications as $row ) {
				if ( $row['id'] === $args[1] ) {
					return $row + array( 'continuous_applied_at' => null );
				}
			}
			return null;
		}
		// User_Links::for_user(): the publisher linked to one WordPress account.
		if ( str_contains( $query, 'FROM %i l' ) && str_contains( $query, 'WHERE l.wp_user_id = %d AND l.participant_id IS NOT NULL' ) ) {
			$participant_id = $this->links[ (int) $args[3] ] ?? null;
			$person         = null === $participant_id ? null : ( $this->participants[ $participant_id ] ?? null );
			if ( null === $participant_id ) {
				return null;
			}
			return array(
				'id'                 => 'link-' . $args[3],
				'wp_user_id'         => (string) $args[3],
				'participant_id'     => $participant_id,
				'updated_at'         => '2026-01-01 00:00:00',
				'group_id'           => null === $person ? null : (string) $person['group_id'],
				'first_name'         => $person['first_name'] ?? null,
				'last_name'          => $person['last_name'] ?? null,
				'participant_active' => null === $person ? null : (string) $person['active'],
				'group_label'        => null === $person ? null : ( $this->groups[ (int) $person['group_id'] ] ?? null ),
				'group_active'       => null === $person ? null : '1',
				'group_deleted_at'   => null,
			);
		}
		return null;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( str_starts_with( $query, 'SELECT id, year, month, continuous, status, created_at, resolved_at FROM %i WHERE participant_id = %s AND (year * 100 + month) >= %d' ) ) {
			$rows = array_values(
				array_filter(
					$this->applications,
					static fn ( array $row ): bool => $row['participant_id'] === $args[1] && (int) $row['year'] * 100 + (int) $row['month'] >= (int) $args[2]
				)
			);
			usort(
				$rows,
				static fn ( array $a, array $b ): int => array( (int) $b['year'], (int) $b['month'], $b['created_at'], $b['id'] ) <=> array( (int) $a['year'], (int) $a['month'], $a['created_at'], $a['id'] )
			);
			return array_slice( $rows, 0, (int) $args[3] );
		}
		if ( str_starts_with( $query, "SELECT year, month, COUNT(*) AS total, SUM(CASE WHEN status IN ('open','approved') THEN 1 ELSE 0 END) AS covering FROM %i WHERE participant_id = %s AND (year * 100 + month) IN (" ) ) {
			$codes = array_map( 'intval', array_slice( $args, 2 ) );
			$out   = array();
			foreach ( $this->applications as $row ) {
				$code = (int) $row['year'] * 100 + (int) $row['month'];
				if ( $row['participant_id'] !== $args[1] || ! in_array( $code, $codes, true ) ) {
					continue;
				}
				$out[ $code ] ??= array(
					'year'     => (string) $row['year'],
					'month'    => (string) $row['month'],
					'total'    => 0,
					'covering' => 0,
				);
				++$out[ $code ]['total'];
				$out[ $code ]['covering'] += in_array( $row['status'], array( 'open', 'approved' ), true ) ? 1 : 0;
			}
			// As the database answers: numbers as text.
			return array_map( static fn ( array $row ): array => array_map( 'strval', $row ), array_values( $out ) );
		}
		if ( "SELECT id, participant_id FROM %i WHERE status = 'approved' AND continuous = 1 AND continuous_applied_at IS NULL AND (year * 100 + month) <= %d ORDER BY year, month, id LIMIT %d" === $query ) {
			$rows = array_values(
				array_filter(
					$this->applications,
					static fn ( array $row ): bool => 'approved' === $row['status'] && 1 === (int) $row['continuous'] && null === ( $row['continuous_applied_at'] ?? null ) && (int) $row['year'] * 100 + (int) $row['month'] <= (int) $args[1]
				)
			);
			usort( $rows, static fn ( array $a, array $b ): int => array( (int) $a['year'], (int) $a['month'], $a['id'] ) <=> array( (int) $b['year'], (int) $b['month'], $b['id'] ) );
			return array_map(
				static fn ( array $row ): array => array(
					'id'             => $row['id'],
					'participant_id' => $row['participant_id'],
				),
				array_slice( $rows, 0, (int) $args[2] )
			);
		}
		if ( str_contains( $query, 'FROM %i a LEFT JOIN %i p ON p.id = a.participant_id LEFT JOIN %i g ON g.id = p.group_id WHERE' ) ) {
			return $this->approver_rows( $query, array_slice( $args, 3 ) );
		}
		if ( str_starts_with( $query, "SELECT participant_id, year, month FROM %i WHERE status = 'approved' AND participant_id IN (" ) ) {
			$id_count = substr_count( explode( ') AND (', $query )[0], '%s' );
			$ids      = array_slice( $args, 1, $id_count );
			$codes    = array_map( 'intval', array_slice( $args, 1 + $id_count, -1 ) );
			$out      = array();
			foreach ( $this->applications as $row ) {
				if ( 'approved' === $row['status'] && in_array( $row['participant_id'], $ids, true ) && in_array( (int) $row['year'] * 100 + (int) $row['month'], $codes, true ) ) {
					$out[] = array(
						'participant_id' => $row['participant_id'],
						'year'           => (string) $row['year'],
						'month'          => (string) $row['month'],
					);
				}
			}
			return $out;
		}
		if ( str_starts_with( $query, 'SELECT id FROM %i WHERE active = 1 AND id IN (' ) ) {
			$out = array();
			foreach ( array_slice( $args, 1 ) as $id ) {
				if ( 1 === (int) ( $this->participants[ (string) $id ]['active'] ?? 0 ) ) {
					$out[] = array( 'id' => (string) $id );
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'FROM %i l' ) && str_contains( $query, 'l.wp_user_id IN (' ) ) {
			$out = array();
			foreach ( array_slice( $args, 3 ) as $user_id ) {
				$participant_id = $this->links[ (int) $user_id ] ?? null;
				$person         = null === $participant_id ? null : ( $this->participants[ $participant_id ] ?? null );
				if ( null === $participant_id ) {
					continue;
				}
				$out[] = array(
					'id'                 => 'link-' . $user_id,
					'wp_user_id'         => (string) $user_id,
					'participant_id'     => $participant_id,
					'updated_at'         => '2026-01-01 00:00:00',
					'group_id'           => null === $person ? null : (string) $person['group_id'],
					'first_name'         => $person['first_name'] ?? null,
					'last_name'          => $person['last_name'] ?? null,
					'participant_active' => null === $person ? null : (string) $person['active'],
					'group_label'        => null === $person ? null : ( $this->groups[ (int) $person['group_id'] ] ?? null ),
					'group_active'       => null === $person ? null : '1',
					'group_deleted_at'   => null,
				);
			}
			return $out;
		}
		if ( str_contains( $query, 'WHERE recipient_participant_id = %s' ) && str_contains( $query, 'payload_encrypted' ) ) {
			return array_values( array_filter( $this->notifications, static fn ( array $row ): bool => $row['recipient_participant_id'] === $args[1] ) );
		}
		return array();
	}

	/**
	 * The approvers' lists: one of the three fixed conditions of Auxiliary_Pioneer::approver_rows().
	 * Only the columns the real query selects are answered.
	 *
	 * @param list<mixed> $args The condition's values, then the limit.
	 * @return list<array<string,mixed>>
	 */
	private function approver_rows( string $query, array $args ): array {
		if ( str_contains( $query, "WHERE a.status = 'open' AND (a.year * 100 + a.month) >= %d ORDER BY a.created_at, a.id LIMIT %d" ) ) {
			$from = (int) $args[0];
			$rows = array_values( array_filter( $this->applications, static fn ( array $row ): bool => 'open' === $row['status'] && (int) $row['year'] * 100 + (int) $row['month'] >= $from ) );
			usort( $rows, static fn ( array $a, array $b ): int => array( $a['created_at'], $a['id'] ) <=> array( $b['created_at'], $b['id'] ) );
		} elseif ( str_contains( $query, "WHERE a.status IN ('approved','declined') AND a.resolved_at >= %s ORDER BY a.resolved_at DESC, a.id LIMIT %d" ) ) {
			$since = (string) $args[0];
			$rows  = array_values( array_filter( $this->applications, static fn ( array $row ): bool => in_array( $row['status'], array( 'approved', 'declined' ), true ) && (string) $row['resolved_at'] >= $since ) );
			usort( $rows, static fn ( array $a, array $b ): int => array( $b['resolved_at'], $a['id'] ) <=> array( $a['resolved_at'], $b['id'] ) );
		} elseif ( str_contains( $query, 'WHERE a.id = %s ORDER BY a.id LIMIT %d' ) ) {
			$rows = array_values( array_filter( $this->applications, static fn ( array $row ): bool => $row['id'] === $args[0] ) );
		} else {
			return array();
		}
		$limit = (int) $args[ count( $args ) - 1 ];
		return array_map(
			function ( array $row ): array {
				$person = $this->participants[ $row['participant_id'] ] ?? null;
				unset( $row['continuous_applied_at'] );
				return $row + array(
					'first_name'  => $person['first_name'] ?? null,
					'last_name'   => $person['last_name'] ?? null,
					'group_label' => null === $person ? null : ( $this->groups[ (int) $person['group_id'] ] ?? null ),
				);
			},
			array_slice( $rows, 0, $limit )
		);
	}

	public function query( string $token ): int|false {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return false;
		}
		if ( "DELETE FROM %i WHERE (resolved_at IS NOT NULL AND resolved_at < %s) OR (status = 'open' AND created_at < %s)" === $query ) {
			$before             = count( $this->applications );
			$this->applications = array_values(
				array_filter(
					$this->applications,
					static fn ( array $row ): bool => ! ( ( null !== $row['resolved_at'] && $row['resolved_at'] < $args[1] ) || ( 'open' === $row['status'] && $row['created_at'] < $args[2] ) )
				)
			);
			return $before - count( $this->applications );
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param list<string>|null   $format
	 */
	public function insert( string $table, array $data, ?array $format = null ): int|false {
		unset( $format );
		$this->last_error = '';
		if ( str_ends_with( $table, 'clm_audit_log' ) ) {
			if ( $this->fails( 'INSERT audit_log' ) ) {
				return false;
			}
			$this->audits[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_notifications' ) ) {
			$this->notifications[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_auxiliary_pioneer_applications' ) ) {
			$this->queries[] = 'INSERT auxiliary_pioneer_applications';
			if ( $this->fails( 'INSERT auxiliary_pioneer_applications' ) ) {
				return false;
			}
			$this->applications[] = $data + array(
				'resolved_at'           => null,
				'resolved_by'           => null,
				'continuous_applied_at' => null,
			);
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 * @param list<string>|null   $format
	 * @param list<string>|null   $where_format
	 */
	public function update( string $table, array $data, array $where, ?array $format = null, ?array $where_format = null ): int|false {
		unset( $format, $where_format );
		$this->last_error = '';
		if ( str_ends_with( $table, 'clm_participants' ) ) {
			$this->queries[] = 'UPDATE participants';
			if ( $this->fails( 'UPDATE participants' ) ) {
				return false;
			}
			$id = (string) $where['id'];
			if ( ! isset( $this->participants[ $id ] ) ) {
				return 0;
			}
			$this->participants[ $id ] = $data + $this->participants[ $id ];
			return 1;
		}
		if ( ! str_ends_with( $table, 'clm_auxiliary_pioneer_applications' ) ) {
			return 1;
		}
		$this->queries[] = 'UPDATE auxiliary_pioneer_applications';
		if ( $this->fails( 'UPDATE auxiliary_pioneer_applications' ) ) {
			return false;
		}
		if ( null !== $this->beforeResolve && isset( $data['status'] ) ) {
			$hook                = $this->beforeResolve;
			$this->beforeResolve = null;
			$hook( $this );
		}
		$changed = 0;
		foreach ( $this->applications as $index => $row ) {
			if ( $row['id'] === $where['id'] && $row['status'] === $where['status'] && ( ! isset( $where['continuous'] ) || (int) $row['continuous'] === (int) $where['continuous'] ) ) {
				$this->applications[ $index ] = $data + $row;
				++$changed;
			}
		}
		return $changed;
	}

	/**
	 * @param array<string,mixed> $where
	 * @param list<string>|null   $where_format
	 */
	public function delete( string $table, array $where, ?array $where_format = null ): int|false {
		unset( $where_format );
		$this->last_error = '';
		if ( ! str_ends_with( $table, 'clm_auxiliary_pioneer_applications' ) ) {
			return 0;
		}
		$this->queries[] = 'DELETE auxiliary_pioneer_applications';
		if ( $this->fails( 'DELETE auxiliary_pioneer_applications' ) ) {
			return false;
		}
		$before             = count( $this->applications );
		$this->applications = array_values( array_filter( $this->applications, static fn ( array $row ): bool => $row['participant_id'] !== $where['participant_id'] ) );
		return $before - count( $this->applications );
	}
}

final class AuxiliaryPioneerTest extends TestCase {
	public const COORDINATOR      = 991501;
	public const SECRETARY        = 991502;
	public const SERVICE_OVERSEER = 991503;
	public const GROUP_OVERSEER   = 991504;
	public const ADMINISTRATOR    = 991505;

	private AuxiliaryPioneerWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;
	/** @var array<string,mixed> */
	private array $originalGlobals = array();
	/** @var array<int,list<int>> */
	private array $originalAccessCache = array();
	private string $applicant;

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_ssl', 'clm_test_session_token', 'clm_test_auth_cookie_user_id', 'clm_test_invalid_session_tokens', 'clm_test_user_meta', 'clm_test_options', 'clm_test_now', 'clm_test_timezone', 'clm_test_actions', 'clm_test_uuid_counter', 'clm_test_scheduled', 'clm_test_single_events', 'clm_test_cron_spawns', 'clm_test_get_users_calls', 'clm_test_clean_user_cache_calls', 'current_user' ) as $key ) {
			$this->originalGlobals[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$cache                     = new ReflectionProperty( Access::class, 'group_cache' );
		$this->originalAccessCache = $cache->getValue();
		$cache->setValue( null, array() );
		$this->fixture   = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-auxiliary-pioneer-v1.json' ), true, 64, JSON_THROW_ON_ERROR );
		$this->applicant = (string) $this->fixture['applicant']['participantId'];
		$this->resetState();
	}

	/** The state the fixture's examples start from, on the applicant's own phone. */
	private function resetState(): void {
		$this->db = self::seeded_database( $this->fixture );
		self::seed_accounts();
		$GLOBALS['wpdb']                            = $this->db;
		$GLOBALS['clm_test_now']                    = $this->fixture['today'] . ' 08:30:00';
		$GLOBALS['clm_test_timezone']               = $this->fixture['timezone'];
		$GLOBALS['clm_test_ssl']                    = true;
		$GLOBALS['clm_test_session_token']          = 'auxiliary-pioneer-session';
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_user_meta']              = array();
		$GLOBALS['clm_test_uuid_counter']           = 1;
		$GLOBALS['clm_test_scheduled']              = array();
		unset( $GLOBALS['clm_test_options'][ Installer::BOOTSTRAP_ACCESS_OPTION ] );
		$this->usePublisherDevice();
	}

	protected function tearDown(): void {
		foreach ( $this->originalGlobals as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, $this->originalAccessCache );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		Special_Assignments::clear_cache();
	}

	/**
	 * The state the fixture's examples start from.
	 *
	 * @param array<string,mixed> $fixture The shared contract fixture.
	 */
	public static function seeded_database( array $fixture ): AuxiliaryPioneerWpdb {
		$db               = new AuxiliaryPioneerWpdb();
		$db->groups       = array(
			1 => 'Group 1',
			2 => 'Group 2',
		);
		$person           = static fn ( int $group, string $first, string $last, array $change = array() ): array => $change + array(
			'group_id'                => $group,
			'first_name'              => $first,
			'last_name'               => $last,
			'gender'                  => 'F',
			'active'                  => 1,
			'leave_date'              => null,
			'is_baptized'             => 1,
			'pioneer_status'          => 'none',
			'is_continuous_auxiliary' => 0,
			'updated_at'              => '2026-01-01 00:00:00',
		);
		$db->participants = array(
			(string) $fixture['applicant']['participantId'] => $person( 2, 'Anele', 'Dube' ),
			'p-ruth'                                        => $person( 1, 'Ruth', 'Moyo', array( 'pioneer_status' => 'regular' ) ),
			'p-thabo'                                       => $person( 1, 'Thabo', 'Nkosi', array( 'is_baptized' => 0 ) ),
			'p-naledi'                                      => $person( 2, 'Naledi', 'Khumalo', array( 'is_continuous_auxiliary' => 1 ) ),
			'p-ivan'                                        => $person( 1, 'Ivan', 'Quiet', array( 'active' => 0 ) ),
			'p-sipho'                                       => $person( 1, 'Sipho', 'Zulu' ),
			'p-coordinator'                                 => $person( 1, 'Philip', 'Palmer' ),
			'p-secretary'                                   => $person( 1, 'Sam', 'Mokoena' ),
			'p-group-overseer'                              => $person( 2, 'Gift', 'Ndlovu' ),
		);
		$db->links        = array(
			self::COORDINATOR    => 'p-coordinator',
			self::SECRETARY      => 'p-secretary',
			self::GROUP_OVERSEER => 'p-group-overseer',
		);
		foreach ( $fixture['storedApplications'] as $row ) {
			$db->applications[] = array(
				'id'             => $row['id'],
				'participant_id' => $row['participantId'],
				'year'           => $row['year'],
				'month'          => $row['month'],
				'continuous'     => $row['continuous'] ? 1 : 0,
				'status'         => $row['status'],
				'created_at'     => $row['createdAt'],
				'resolved_at'    => $row['resolvedAt'],
				'resolved_by'    => $row['resolvedBy'],
				'continuous_applied_at' => null,
			);
		}
		return $db;
	}

	/** The WordPress accounts of the examples. */
	public static function seed_accounts(): void {
		$account = static function ( int $id, array $roles, array $capabilities, string $name ): void {
			// The fixed profile names every plugin capability, held or not.
			$user                           = new WP_User( $id, $roles, array_fill_keys( $capabilities, true ) + array_fill_keys( Capabilities::all(), false ) );
			$user->display_name             = $name;
			$GLOBALS['clm_test_users'][ $id ] = $user;
		};
		$account( self::COORDINATOR, array( Capabilities::ROLE_COORDINATOR ), Capabilities::coordinator_defaults(), 'Philip Palmer' );
		$account( self::SECRETARY, array( Capabilities::ROLE_SECRETARY ), Capabilities::secretary_defaults(), 'Sam Mokoena' );
		$account( self::SERVICE_OVERSEER, array( Capabilities::ROLE_SERVICE_OVERSEER ), Capabilities::service_overseer_defaults(), 'Themba Service' );
		$account( self::GROUP_OVERSEER, array( Capabilities::ROLE_GROUP_OVERSEER ), Capabilities::overseer_defaults(), 'Gift Ndlovu' );
		$account( self::ADMINISTRATOR, array( 'administrator' ), array( 'manage_options' ), 'Site Owner' );
	}

	// ---- the contract ----------------------------------------------------------------

	public function test_the_fixture_states_the_limits_vocabulary_and_routes_the_server_uses(): void {
		self::assertSame( Auxiliary_Pioneer::CONTRACT_VERSION, $this->fixture['contractVersion'] );
		self::assertSame(
			array(
				'currentMonthLastDay' => Auxiliary_Pioneer::CURRENT_MONTH_LAST_DAY,
				'recentDays'          => Auxiliary_Pioneer::RECENT_DAYS,
				'maxPerMonth'         => Auxiliary_Pioneer::MAX_PER_MONTH,
			),
			$this->fixture['limits']
		);
		self::assertSame( 3, Auxiliary_Pioneer::MAX_PER_MONTH );
		self::assertSame( 7, Auxiliary_Pioneer::CURRENT_MONTH_LAST_DAY );
		self::assertSame( Auxiliary_Pioneer::STATUSES, $this->fixture['statuses'] );
		self::assertSame( array( 'open', 'approved', 'declined', 'withdrawn' ), Auxiliary_Pioneer::STATUSES );
		self::assertSame( Auxiliary_Pioneer::REASONS, $this->fixture['reasons'] );
		self::assertSame( Auxiliary_Pioneer::REASONS, array_keys( $this->fixture['formNotEligible'] ) );
		self::assertSame( Auxiliary_Pioneer::INPUT_KEYS, array_keys( $this->fixture['applyRequest'] ) );
		self::assertSame( Auxiliary_Pioneer::INPUT_KEYS, $this->fixture['routes']['apply']['bodyKeys'] );
		self::assertSame( array( 'publisher' => 'assignments:self', 'approver' => 'schedule:read' ), $this->fixture['scopes'] );

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		$mobile = array(
			'form'         => array( 'GET', '/auxiliary-pioneer', 'assignments:self' ),
			'apply'        => array( 'POST', '/auxiliary-pioneer', 'assignments:self' ),
			'withdraw'     => array( 'POST', '/auxiliary-pioneer/(?P<id>[A-Za-z0-9_-]{1,64})/withdraw', 'assignments:self' ),
			'applications' => array( 'GET', '/auxiliary-pioneer/applications', 'schedule:read' ),
			'approve'      => array( 'POST', '/auxiliary-pioneer/applications/(?P<id>[A-Za-z0-9_-]{1,64})/approve', 'schedule:read' ),
			'decline'      => array( 'POST', '/auxiliary-pioneer/applications/(?P<id>[A-Za-z0-9_-]{1,64})/decline', 'schedule:read' ),
		);
		foreach ( $mobile as $name => [ $method, $path, $scope ] ) {
			self::assertSame( $method, $this->fixture['routes'][ $name ]['method'], $name );
			self::assertSame( '/clm-mobile/v1' . str_replace( '(?P<id>[A-Za-z0-9_-]{1,64})', '{id}', $path ), $this->fixture['routes'][ $name ]['path'], $name );
			self::assertSame( 1, preg_match( '#self::mobile_route\(\s*' . preg_quote( "'" . $path . "'", '#' ) . ",\s*'" . $method . "',\s*'" . $scope . "',#", $routes ), $name );
		}
		self::assertStringContainsString( "Controller::body( \$request, array( 'year', 'month', 'continuous', 'declared' ), 1024 )", $routes );
		self::assertSame( array(), $this->fixture['routes']['withdraw']['bodyKeys'] );
		self::assertSame( array(), $this->fixture['routes']['approve']['bodyKeys'] );
		self::assertSame( array(), $this->fixture['routes']['decline']['bodyKeys'] );

		// The WordPress screen uses the same three answers under clm/v1.
		$console = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		foreach ( array( 'applications', 'approve', 'decline' ) as $name ) {
			$route = $this->fixture['wordpressRoutes'][ $name ];
			self::assertSame( $mobile[ $name ][0], $route['method'], $name );
			self::assertSame( '/clm/v1' . str_replace( '(?P<id>[A-Za-z0-9_-]{1,64})', '{id}', $mobile[ $name ][1] ), $route['path'], $name );
			self::assertSame( 1, preg_match( '#self::route\(\s*' . preg_quote( "'" . $mobile[ $name ][1] . "'", '#' ) . ",\s*'" . $route['method'] . "',\s*'clm_access_console',#", $console ), $name );
		}
		self::assertSame( 3, substr_count( $console, "Controller::permission_with( 'clm_access_console', \$auxiliary_pioneer_decider )" ) );
	}

	public function test_the_routes_reuse_existing_scopes_and_add_none(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		// A new scope would disconnect every app already installed.
		preg_match_all( "/'([a-z]+(?:-[a-z]+)*:[a-z:-]+)'/", $mobile . $routes, $scopes );
		self::assertContains( 'assignments:self', $scopes[1] );
		foreach ( array_unique( $scopes[1] ) as $scope ) {
			self::assertStringNotContainsString( 'auxiliary', $scope );
			self::assertStringNotContainsString( 'pioneer', $scope );
			self::assertStringNotContainsString( 'application', $scope );
		}
		self::assertSame( array( 'schedule:read', 'assignments:self' ), $this->fixture['applicant']['scopes'] );
	}

	// ---- the publisher's form --------------------------------------------------------

	public function test_the_form_is_exactly_the_fixture(): void {
		$form = Mobile::auxiliary_pioneer();
		self::assertSame( $this->fixture['form'], $form );
		self::assertSame( array( 'contractVersion', 'eligible', 'openMonths', 'applicantName', 'today', 'applications' ), array_keys( $form ) );
		self::assertTrue( $form['eligible'] );
		self::assertArrayNotHasKey( 'reason', $form, 'Left out when the publisher may apply.' );
		self::assertSame( $this->fixture['today'], $form['today'] );
		self::assertSame( $this->fixture['applicant']['displayName'], $form['applicantName'] );
		foreach ( $form['applications'] as $application ) {
			self::assertSame( array( 'id', 'year', 'month', 'continuous', 'status', 'createdAt', 'resolvedAt' ), array_keys( $application ) );
			self::assertContains( $application['status'], Auxiliary_Pioneer::STATUSES );
			self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $application['createdAt'] );
		}
	}

	public function test_next_month_is_always_offered_and_this_month_only_in_its_first_week(): void {
		self::assertSame( array( array( 'year' => 2027, 'month' => 1 ) ), Mobile::auxiliary_pioneer()['openMonths'], 'On the 13th.' );

		$GLOBALS['clm_test_now'] = $this->fixture['firstWeekToday'] . ' 08:30:00';
		self::assertSame( $this->fixture['formFirstWeek'], Mobile::auxiliary_pioneer() );
		self::assertSame(
			array(
				array(
					'year'  => 2026,
					'month' => 12,
				),
				array(
					'year'  => 2027,
					'month' => 1,
				),
			),
			$this->fixture['formFirstWeek']['openMonths']
		);

		foreach (
			array(
				'2026-12-01 00:00:00' => array( '2026-12', '2027-01' ),
				'2026-12-07 23:59:59' => array( '2026-12', '2027-01' ),
				'2026-12-08 00:00:00' => array( '2027-01' ),
				'2026-12-31 23:59:59' => array( '2027-01' ),
				'2027-01-01 00:00:00' => array( '2027-01', '2027-02' ),
				'2027-01-31 12:00:00' => array( '2027-02' ),
			) as $now => $expected
		) {
			$GLOBALS['clm_test_now'] = $now;
			$offered                 = array_map( static fn ( array $period ): string => sprintf( '%04d-%02d', $period['year'], $period['month'] ), Auxiliary_Pioneer::offered_months() );
			self::assertSame( $expected, $offered, $now );
		}
	}

	public function test_someone_who_cannot_apply_is_told_why_and_offered_no_month(): void {
		$people = array(
			'not_active'         => 'p-ivan',
			'not_baptized'       => 'p-thabo',
			'already_pioneer'    => 'p-ruth',
			'already_continuous' => 'p-naledi',
		);
		foreach ( $people as $reason => $participant_id ) {
			$this->usePublisherDevice( $participant_id );
			$form = Mobile::auxiliary_pioneer();
			self::assertSame( $this->fixture['formNotEligible'][ $reason ], $form, $reason );
			self::assertFalse( $form['eligible'] );
			self::assertSame( $reason, $form['reason'] );
			self::assertSame( array(), $form['openMonths'] );
			self::assertSame( array( 'contractVersion', 'eligible', 'reason', 'openMonths', 'applicantName', 'today', 'applications' ), array_keys( $form ) );
		}
		// Special pioneers and field missionaries are pioneers too; someone who has left is not current.
		foreach ( array( 'special', 'field_missionary' ) as $status ) {
			$this->db->participants['p-ruth']['pioneer_status'] = $status;
			$this->usePublisherDevice( 'p-ruth' );
			self::assertSame( 'already_pioneer', Mobile::auxiliary_pioneer()['reason'] );
		}
		$this->db->participants[ $this->applicant ]['leave_date'] = '2026-12-12';
		$this->usePublisherDevice();
		self::assertSame( 'not_active', Mobile::auxiliary_pioneer()['reason'] );
		$this->db->participants[ $this->applicant ]['leave_date'] = $this->fixture['today'];
		self::assertTrue( Mobile::auxiliary_pioneer()['eligible'], 'Leaving today is still a publisher today.' );
	}

	public function test_a_device_with_no_publisher_has_no_form(): void {
		$this->useAdminDevice( self::SECRETARY, null );
		$request = $this->fixture['applyRequest'];
		$this->assertRefusedLikeFixture( 'noPerson', static fn () => Mobile::auxiliary_pioneer() );
		$this->assertRefusedLikeFixture( 'noPerson', static fn () => Mobile::apply_auxiliary_pioneer( $request ) );
		$this->assertRefusedLikeFixture( 'noPerson', static fn () => Mobile::withdraw_auxiliary_pioneer( 'app-declined-nov' ) );

		// An administrator device linked to a publisher applies like any other.
		$this->useAdminDevice( self::GROUP_OVERSEER, $this->applicant );
		self::assertSame( $this->fixture['form'], Mobile::auxiliary_pioneer() );
	}

	// ---- applying --------------------------------------------------------------------

	public function test_applying_answers_the_fixture_and_stores_one_waiting_application(): void {
		$answer = $this->apply();
		self::assertSame( $this->fixture['applyResponse'], $this->pinned( $answer ) );
		self::assertSame( array( 'contractVersion', 'eligible', 'openMonths', 'applicantName', 'today', 'applications', 'application' ), array_keys( $answer ) );
		self::assertSame( $this->fixture['applyResponse']['application']['id'], $answer['application']['id'] );
		self::assertSame( 'open', $answer['application']['status'] );
		self::assertSame( array(), $answer['openMonths'], 'The month is no longer offered once it is applied for.' );
		self::assertSame( $answer['application'], $answer['applications'][0] );

		$stored = $this->stored( $answer['application']['id'] );
		self::assertSame( array( 'id', 'participant_id', 'year', 'month', 'continuous', 'status', 'created_at', 'resolved_at', 'resolved_by', 'continuous_applied_at' ), array_keys( $stored ), 'No free text is stored.' );
		self::assertNull( $stored['continuous_applied_at'] );
		self::assertSame( array( $this->applicant, 2027, 1, 1, 'open', null, null ), array( $stored['participant_id'], $stored['year'], $stored['month'], $stored['continuous'], $stored['status'], $stored['resolved_at'], $stored['resolved_by'] ) );
		self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $stored['created_at'], 'UTC, in database format.' );

		// The form then shows it waiting.
		$this->db->applications[ count( $this->db->applications ) - 1 ]['created_at'] = $this->databaseTime( $this->fixture['applyResponse']['application']['createdAt'] );
		self::assertSame( $this->fixture['formWaiting'], Mobile::auxiliary_pioneer() );

		$audits = $this->auditsNamed( 'auxiliary_pioneer.apply' );
		self::assertCount( 1, $audits );
		self::assertSame( 'auxiliary_pioneer_application', $audits[0]['object_type'] );
		self::assertSame( $answer['application']['id'], $audits[0]['object_id'] );
		self::assertSame(
			array(
				'month' => 1,
				'year'  => 2027,
			),
			json_decode( (string) $audits[0]['metadata'], true )
		);
	}

	public function test_the_same_application_sent_again_writes_nothing(): void {
		$first = $this->apply();
		$count = count( $this->db->applications );
		$told  = count( $this->db->notifications );

		// The answer never arrived, so the app sends it again.
		$again = Mobile::apply_auxiliary_pioneer( $this->fixture['applyRequest'] );
		self::assertSame( $first, $again );
		self::assertCount( $count, $this->db->applications );
		self::assertCount( 1, $this->auditsNamed( 'auxiliary_pioneer.apply' ) );
		self::assertCount( $told, $this->db->notifications, 'Nobody is told twice.' );

		// A different application for the same month is refused while one is waiting, and once one is approved.
		$other = array( 'continuous' => false ) + $this->fixture['applyRequest'];
		$this->assertRefusedLikeFixture( 'exists', static fn () => Mobile::apply_auxiliary_pioneer( $other ) );
		$this->db->applications[ $count - 1 ]['status'] = 'approved';
		foreach ( array( $other, $this->fixture['applyRequest'] ) as $request ) {
			$this->assertRefusedLikeFixture( 'exists', static fn () => Mobile::apply_auxiliary_pioneer( $request ) );
		}
		self::assertCount( $count, $this->db->applications );
	}

	public function test_a_declined_or_withdrawn_month_can_be_applied_for_again(): void {
		foreach ( array( 'declined', 'withdrawn' ) as $status ) {
			$this->db->applications[] = array(
				'id'             => 'earlier-' . $status,
				'participant_id' => $this->applicant,
				'year'           => 2027,
				'month'          => 1,
				'continuous'     => 0,
				'status'         => $status,
				'created_at'     => '2026-12-10 07:00:00',
				'resolved_at'    => '2026-12-11 07:00:00',
				'resolved_by'    => 'declined' === $status ? self::SECRETARY : null,
			);
		}
		self::assertSame( array( array( 'year' => 2027, 'month' => 1 ) ), Mobile::auxiliary_pioneer()['openMonths'] );
		$answer = $this->apply();
		self::assertSame( 'open', $answer['application']['status'] );
		self::assertSame( array( 'open', 'withdrawn', 'declined' ), array_slice( array_column( $answer['applications'], 'status' ), 0, 3 ), 'Latest month first, newest first within it.' );
	}

	public function test_the_same_month_can_be_applied_for_three_times_and_no_more(): void {
		self::assertSame( 3, $this->fixture['limits']['maxPerMonth'] );
		// Apply and withdraw, twice.
		foreach ( array( 1, 2 ) as $round ) {
			$GLOBALS['clm_test_uuid_counter'] = $round;
			$id                               = (string) Mobile::apply_auxiliary_pioneer( $this->fixture['applyRequest'] )['application']['id'];
			$form                             = Mobile::withdraw_auxiliary_pioneer( $id );
			self::assertSame( array( array( 'year' => 2027, 'month' => 1 ) ), $form['openMonths'], 'Round ' . $round . ': still offered.' );
		}
		// The third is the last one.
		$GLOBALS['clm_test_uuid_counter'] = 3;
		$third                            = Mobile::apply_auxiliary_pioneer( $this->fixture['applyRequest'] );
		$told                             = count( $this->db->notifications );
		self::assertSame( 'open', $third['application']['status'] );
		// The same waiting application sent again is still answered quietly.
		self::assertSame( $third, Mobile::apply_auxiliary_pioneer( $this->fixture['applyRequest'] ) );
		self::assertSame( array(), Mobile::withdraw_auxiliary_pioneer( $third['application']['id'] )['openMonths'], 'The month is no longer offered: the form and the server agree.' );

		$count = count( $this->db->applications );
		foreach ( array( $this->fixture['applyRequest'], array( 'continuous' => false ) + $this->fixture['applyRequest'] ) as $request ) {
			$this->assertRefusedLikeFixture( 'tooMany', static fn () => Mobile::apply_auxiliary_pioneer( $request ) );
		}
		self::assertCount( $count, $this->db->applications );
		self::assertCount( 3, $this->auditsNamed( 'auxiliary_pioneer.apply' ) );
		self::assertCount( $told, $this->db->notifications, 'The approvers are not told again.' );

		// Counted under the publisher's lock, after the row is locked.
		$lock  = array_search( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $this->db->queries, true );
		$tally = array_keys( array_filter( $this->db->queries, static fn ( string $query ): bool => str_starts_with( $query, 'SELECT year, month, COUNT(*) AS total' ) ) );
		self::assertIsInt( $lock );
		self::assertGreaterThan( $lock, end( $tally ) );

		// Declined ones count too, another month is its own count, and so is another person.
		$this->resetState();
		foreach ( array( 'declined', 'declined', 'withdrawn' ) as $index => $status ) {
			$this->db->applications[] = array(
				'id'             => 'earlier-' . $index,
				'participant_id' => $this->applicant,
				'year'           => 2027,
				'month'          => 1,
				'continuous'     => 0,
				'status'         => $status,
				'created_at'     => '2026-12-1' . $index . ' 07:00:00',
				'resolved_at'    => '2026-12-1' . $index . ' 09:00:00',
				'resolved_by'    => 'declined' === $status ? self::SECRETARY : null,
			);
		}
		self::assertSame( array(), Mobile::auxiliary_pioneer()['openMonths'] );
		$this->assertRefusedLikeFixture( 'tooMany', fn () => Mobile::apply_auxiliary_pioneer( $this->fixture['applyRequest'] ) );
		$GLOBALS['clm_test_now'] = $this->fixture['firstWeekToday'] . ' 08:30:00';
		self::assertSame( array( array( 'year' => 2026, 'month' => 12 ) ), Mobile::auxiliary_pioneer()['openMonths'] );
		$this->usePublisherDevice( 'p-coordinator' );
		self::assertSame( 'open', $this->apply()['application']['status'] );
	}

	public function test_the_offered_months_are_read_from_the_table_not_from_the_list_shown(): void {
		// 5 December: December is approved already (sent in November)...
		$GLOBALS['clm_test_now']  = $this->fixture['firstWeekToday'] . ' 08:30:00';
		$this->db->applications[] = array(
			'id'             => 'december-approved',
			'participant_id' => $this->applicant,
			'year'           => 2026,
			'month'          => 12,
			'continuous'     => 0,
			'status'         => 'approved',
			'created_at'     => '2026-11-20 07:00:00',
			'resolved_at'    => '2026-11-21 07:00:00',
			'resolved_by'    => self::SECRETARY,
		);
		// ...and the list shown holds 50 rows, all of them newer.
		for ( $index = 0; $index < 50; $index++ ) {
			$this->db->applications[] = array(
				'id'             => sprintf( 'january-%02d', $index ),
				'participant_id' => $this->applicant,
				'year'           => 2027,
				'month'          => 1,
				'continuous'     => 0,
				'status'         => 'withdrawn',
				'created_at'     => sprintf( '2026-12-01 07:%02d:00', $index ),
				'resolved_at'    => sprintf( '2026-12-01 08:%02d:00', $index ),
				'resolved_by'    => null,
			);
		}
		$form = Mobile::auxiliary_pioneer();
		self::assertCount( 50, $form['applications'] );
		self::assertNotContains( 'december-approved', array_column( $form['applications'], 'id' ), 'Cut off from the list shown.' );
		self::assertSame( array(), $form['openMonths'], 'December is covered and January was applied for too often.' );
		$december = array(
			'year'  => 2026,
			'month' => 12,
		) + $this->fixture['applyRequest'];
		$this->assertRefusedLikeFixture( 'exists', static fn () => Mobile::apply_auxiliary_pioneer( $december ) );
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Auxiliary_Pioneer.php' );
		self::assertStringNotContainsString( 'function is_covered(', $source );
	}

	public function test_only_an_offered_month_can_be_applied_for(): void {
		foreach ( array( array( 2026, 12 ), array( 2027, 2 ), array( 2026, 11 ), array( 2028, 1 ) ) as [ $year, $month ] ) {
			$request = array(
				'year'  => $year,
				'month' => $month,
			) + $this->fixture['applyRequest'];
			$this->assertRefusedLikeFixture( 'monthClosed', static fn () => Mobile::apply_auxiliary_pioneer( $request ) );
		}
		// In the first week this month is open too.
		$GLOBALS['clm_test_now'] = $this->fixture['firstWeekToday'] . ' 08:30:00';
		$december                = array(
			'year'  => 2026,
			'month' => 12,
		) + $this->fixture['applyRequest'];
		$answer                  = Mobile::apply_auxiliary_pioneer( $december );
		self::assertSame( array( 2026, 12 ), array( $answer['application']['year'], $answer['application']['month'] ) );
		self::assertSame( array( array( 'year' => 2027, 'month' => 1 ) ), $answer['openMonths'] );
	}

	public function test_someone_who_cannot_apply_is_refused_with_a_plain_sentence(): void {
		$request = $this->fixture['applyRequest'];
		foreach (
			array(
				'notEligibleNotBaptized'       => 'p-thabo',
				'notEligibleAlreadyPioneer'    => 'p-ruth',
				'notEligibleAlreadyContinuous' => 'p-naledi',
			) as $refusal => $participant_id
		) {
			$this->usePublisherDevice( $participant_id );
			$this->assertRefusedLikeFixture( $refusal, static fn () => Mobile::apply_auxiliary_pioneer( $request ) );
		}
		// A publisher who is no longer current is refused as on every self-service route.
		$this->usePublisherDevice( 'p-ivan' );
		$this->assertRefused( 403, 'participant_required', static fn () => Mobile::apply_auxiliary_pioneer( $request ) );
		self::assertCount( count( $this->fixture['storedApplications'] ), $this->db->applications );

		// The record is read again under the lock.
		$lock = array_search( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $this->db->queries, true );
		self::assertIsInt( $lock );
	}

	public function test_the_declaration_must_be_ticked_and_the_body_is_exact(): void {
		$request = $this->fixture['applyRequest'];
		foreach ( array( false, null, 'true', 1 ) as $declared ) {
			$body = array( 'declared' => $declared ) + $request;
			$this->assertRefusedLikeFixture( 'declarationRequired', static fn () => Mobile::apply_auxiliary_pioneer( $body ) );
		}
		foreach (
			array(
				'nothing'         => array(),
				'no declaration'  => array_diff_key( $request, array( 'declared' => true ) ),
				'no continuous'   => array_diff_key( $request, array( 'continuous' => true ) ),
				'extra key'       => $request + array( 'participantId' => 'p-sipho' ),
				'text year'       => array( 'year' => '2027' ) + $request,
				'fraction month'  => array( 'month' => 1.0 ) + $request,
				'month 13'        => array( 'month' => 13 ) + $request,
				'month 0'         => array( 'month' => 0 ) + $request,
				'continuous text' => array( 'continuous' => 'yes' ) + $request,
				'continuous 1'    => array( 'continuous' => 1 ) + $request,
			) as $name => $body
		) {
			$this->assertRefused( 400, 'invalid_request', static fn () => Mobile::apply_auxiliary_pioneer( $body ), $name );
		}
		self::assertCount( count( $this->fixture['storedApplications'] ), $this->db->applications );
		self::assertSame( array(), $this->auditsNamed( 'auxiliary_pioneer.apply' ) );
	}

	public function test_a_disconnected_device_and_a_failed_write_record_nothing(): void {
		$request                 = $this->fixture['applyRequest'];
		$this->db->deviceRevoked = true;
		$this->assertRefused( 401, 'mobile_auth_failed', static fn () => Mobile::apply_auxiliary_pioneer( $request ) );
		$this->assertRefused( 401, 'mobile_auth_failed', static fn () => Mobile::withdraw_auxiliary_pioneer( 'app-declined-nov' ) );
		$this->db->deviceRevoked = false;

		$this->db->failQuery = 'INSERT auxiliary_pioneer_applications';
		$this->assertRefused( 500, 'internal_error', static fn () => Mobile::apply_auxiliary_pioneer( $request ) );
		$this->db->failQuery = null;
		self::assertCount( count( $this->fixture['storedApplications'] ), $this->db->applications );
		self::assertSame( array(), $this->db->notifications );
	}

	// ---- withdrawing -----------------------------------------------------------------

	public function test_withdrawing_a_waiting_application_answers_the_fixture(): void {
		$id     = $this->apply()['application']['id'];
		$answer = Mobile::withdraw_auxiliary_pioneer( $id );
		self::assertSame( $this->fixture['withdrawResponse'], $this->pinned( $answer ) );
		self::assertSame( 'withdrawn', $answer['application']['status'] );
		self::assertNotNull( $answer['application']['resolvedAt'] );
		self::assertSame( array( array( 'year' => 2027, 'month' => 1 ) ), $answer['openMonths'], 'The month is offered again.' );
		self::assertNull( $this->stored( $id )['resolved_by'], 'Nobody answered it.' );
		self::assertCount( 1, $this->auditsNamed( 'auxiliary_pioneer.withdraw' ) );

		// Withdrawing again is quiet.
		self::assertSame( $answer, Mobile::withdraw_auxiliary_pioneer( $id ) );
		self::assertCount( 1, $this->auditsNamed( 'auxiliary_pioneer.withdraw' ) );
	}

	public function test_an_answered_application_or_someone_else_s_cannot_be_withdrawn(): void {
		$this->assertRefusedLikeFixture( 'withdrawAnswered', static fn () => Mobile::withdraw_auxiliary_pioneer( 'app-declined-nov' ) );
		$this->assertRefusedLikeFixture( 'notFound', static fn () => Mobile::withdraw_auxiliary_pioneer( 'app-sipho-jan' ) );
		$this->assertRefusedLikeFixture( 'notFound', static fn () => Mobile::withdraw_auxiliary_pioneer( 'no-such-application' ) );
		self::assertSame( 'open', $this->stored( 'app-sipho-jan' )['status'] );

		$id = $this->apply()['application']['id'];
		$this->db->applications[ count( $this->db->applications ) - 1 ]['status'] = 'approved';
		$this->assertRefusedLikeFixture( 'withdrawAnswered', static fn () => Mobile::withdraw_auxiliary_pioneer( $id ) );
	}

	// ---- the approvers' lists --------------------------------------------------------

	public function test_the_coordinator_secretary_and_service_overseer_read_the_lists_exactly_as_the_fixture(): void {
		$this->applyAndPin();
		foreach ( array( self::COORDINATOR, self::SECRETARY, self::SERVICE_OVERSEER ) as $account ) {
			$this->useAdminDevice( $account, null );
			$lists = Mobile::auxiliary_pioneer_applications();
			self::assertSame( $this->fixture['applications'], $lists, (string) $account );
			self::assertSame( array( 'contractVersion', 'recentDays', 'open', 'recent' ), array_keys( $lists ) );
			foreach ( $lists['open'] as $application ) {
				self::assertSame( array( 'id', 'participantId', 'displayName', 'groupName', 'year', 'month', 'continuous', 'createdAt' ), array_keys( $application ) );
			}
			foreach ( $lists['recent'] as $application ) {
				self::assertSame( array( 'id', 'participantId', 'displayName', 'groupName', 'year', 'month', 'continuous', 'createdAt', 'status', 'resolvedAt', 'resolvedByName' ), array_keys( $application ) );
				self::assertContains( $application['status'], array( 'approved', 'declined' ), 'A withdrawn application was never answered.' );
			}
		}
		self::assertSame( array( 'app-sipho-jan', $this->fixture['applyResponse']['application']['id'] ), array_column( $this->fixture['applications']['open'], 'id' ), 'Oldest first.' );

		// The WordPress screen gets the same answer.
		$this->signIn( self::SERVICE_OVERSEER );
		self::assertSame( $this->fixture['applications'], Auxiliary_Pioneer::applications() );
	}

	public function test_recent_answers_drop_off_after_sixty_days_and_withdrawn_ones_never_show(): void {
		$this->useAdminDevice( self::SECRETARY, null );
		// 61 days before the congregation's now (13 December 2026, 06:30 UTC).
		$old = '2026-10-13 06:00:00';
		self::assertSame( 60, Auxiliary_Pioneer::RECENT_DAYS );
		$this->db->applications[] = array(
			'id'             => 'long-ago',
			'participant_id' => 'p-sipho',
			'year'           => 2026,
			'month'          => 9,
			'continuous'     => 0,
			'status'         => 'approved',
			'created_at'     => $old,
			'resolved_at'    => $old,
			'resolved_by'    => self::SECRETARY,
		);
		$this->db->applications[] = array(
			'id'             => 'withdrawn-lately',
			'participant_id' => 'p-sipho',
			'year'           => 2026,
			'month'          => 12,
			'continuous'     => 0,
			'status'         => 'withdrawn',
			'created_at'     => '2026-12-12 06:00:00',
			'resolved_at'    => '2026-12-13 05:00:00',
			'resolved_by'    => null,
		);
		$lists = Mobile::auxiliary_pioneer_applications();
		self::assertSame( array( 'app-declined-nov' ), array_column( $lists['recent'], 'id' ), 'Answered 52 days ago: still listed.' );
		self::assertNotContains( 'long-ago', array_column( $lists['recent'], 'id' ) );
		self::assertNotContains( 'withdrawn-lately', array_column( $lists['recent'], 'id' ) );
		self::assertNotContains( 'withdrawn-lately', array_column( $lists['open'], 'id' ) );
	}

	public function test_nobody_else_reads_or_answers_applications(): void {
		$attempts = array(
			'read'    => static fn () => Mobile::auxiliary_pioneer_applications(),
			'approve' => static fn () => Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', true ),
			'decline' => static fn () => Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', false ),
		);
		// A publisher's phone, even one that holds schedule:read.
		$this->usePublisherDevice();
		foreach ( $attempts as $name => $attempt ) {
			$this->assertRefusedLikeFixture( 'forbidden', $attempt );
		}
		// A group overseer's and a plain WordPress administrator's phone.
		foreach ( array( self::GROUP_OVERSEER, self::ADMINISTRATOR ) as $account ) {
			$this->useAdminDevice( $account, null );
			foreach ( $attempts as $name => $attempt ) {
				$this->assertRefusedLikeFixture( 'forbidden', $attempt );
			}
		}
		// A Secretary whose account drifted from the fixed profile, or holds two roles.
		$drifted = $GLOBALS['clm_test_users'][ self::SECRETARY ];
		$drifted->caps[ Capabilities::MANAGE_TERRITORIES ]    = true;
		$drifted->allcaps[ Capabilities::MANAGE_TERRITORIES ] = true;
		$this->useAdminDevice( self::SECRETARY, null );
		$this->assertRefusedLikeFixture( 'forbidden', $attempts['read'] );
		self::seed_accounts();
		$GLOBALS['clm_test_users'][ self::SECRETARY ]->add_role( Capabilities::ROLE_GROUP_OVERSEER );
		$this->useAdminDevice( self::SECRETARY, null );
		$this->assertRefusedLikeFixture( 'forbidden', $attempts['approve'] );
		self::seed_accounts();
		// An administrator phone without schedule:read (territory-only).
		$this->useAdminDevice( self::SERVICE_OVERSEER, null, 'session:self territories:cards:read' );
		$this->assertRefusedLikeFixture( 'forbidden', $attempts['read'] );
		// In WordPress the same rule holds, and a publisher has no account at all.
		foreach ( array( self::GROUP_OVERSEER, self::ADMINISTRATOR, 0 ) as $account ) {
			$this->signIn( $account );
			self::assertFalse( Auxiliary_Pioneer::can_decide_current_user(), (string) $account );
			$permission = Auxiliary_Pioneer::browser_permission();
			self::assertInstanceOf( WP_Error::class, $permission );
			self::assertSame( $this->fixture['refusals']['forbidden']['body']['code'], $permission->get_error_code() );
			self::assertSame( $this->fixture['refusals']['forbidden']['body']['message'], $permission->get_error_message() );
			$this->assertRefusedLikeFixture( 'forbidden', static fn () => Auxiliary_Pioneer::applications() );
			$this->assertRefusedLikeFixture( 'forbidden', static fn () => Auxiliary_Pioneer::decide( 'app-sipho-jan', true ) );
		}
		foreach ( array( self::COORDINATOR, self::SECRETARY, self::SERVICE_OVERSEER ) as $account ) {
			$this->signIn( $account );
			self::assertTrue( Auxiliary_Pioneer::can_decide_current_user(), (string) $account );
			self::assertTrue( Auxiliary_Pioneer::browser_permission() );
		}
		self::assertSame( 'open', $this->stored( 'app-sipho-jan' )['status'] );
		self::assertSame( array(), $this->auditsNamed( 'auxiliary_pioneer.approve' ) );
	}

	public function test_the_account_is_read_again_for_every_answer(): void {
		$this->useAdminDevice( self::SECRETARY, null );
		$GLOBALS['clm_test_clean_user_cache_calls'] = array();
		Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', false );
		self::assertContains( self::SECRETARY, $GLOBALS['clm_test_clean_user_cache_calls'], 'A role taken away while the request waited must not answer.' );
		unset( $GLOBALS['clm_test_clean_user_cache_calls'] );

		// A phone disconnected while the request waited answers nothing.
		$id                      = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		$this->db->deviceRevoked = true;
		$this->assertRefused( 401, 'mobile_auth_failed', static fn () => Mobile::decide_auxiliary_pioneer( $id, true ) );
		self::assertSame( 'open', $this->stored( $id )['status'] );
	}

	// ---- flags -----------------------------------------------------------------------

	public function test_me_carries_the_flag_only_for_an_account_that_answers_applications(): void {
		foreach ( array( self::COORDINATOR, self::SECRETARY, self::SERVICE_OVERSEER ) as $account ) {
			$this->useAdminDevice( $account, null );
			self::assertTrue( Mobile::me()['canDecideAuxiliaryPioneer'], (string) $account );
		}
		$this->useAdminDevice( self::SECRETARY, null );
		$me = Mobile::me();
		foreach ( $this->fixture['meApprover'] as $key => $value ) {
			self::assertSame( $value, $me[ $key ], $key );
		}
		// The example carries the scopes a Secretary's phone really holds: none of them is new.
		$scopes = ( new ReflectionMethod( Mobile::class, 'admin_scopes_for_user' ) )->invoke( null, $GLOBALS['clm_test_users'][ self::SECRETARY ], false );
		self::assertSame( $scopes, $this->fixture['meApprover']['scopes'] );
		self::assertContains( 'schedule:read', $scopes );
		foreach ( array( self::GROUP_OVERSEER, self::ADMINISTRATOR ) as $account ) {
			$this->useAdminDevice( $account, null );
			self::assertArrayNotHasKey( 'canDecideAuxiliaryPioneer', Mobile::me(), 'Left out, never false.' );
		}
		$this->usePublisherDevice();
		self::assertArrayNotHasKey( 'canDecideAuxiliaryPioneer', Mobile::me() );
		$this->useAdminDevice( self::SECRETARY, null, 'session:self territories:cards:read' );
		self::assertArrayNotHasKey( 'canDecideAuxiliaryPioneer', Mobile::me(), 'The routes need schedule:read.' );
	}

	public function test_the_schedule_carries_the_flag_and_the_waiting_count_for_approvers_only(): void {
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		$start  = (int) strpos( $mobile, 'public static function schedule_response(' );
		$method = substr( $mobile, $start, (int) strpos( $mobile, 'private static function device_may_read_schedule(' ) - $start );
		self::assertStringContainsString( "if ( self::device_decides_auxiliary_pioneer_or_false( self::require_device() ) ) {\n\t\t\t\$schedule['canDecideAuxiliaryPioneer'] = true;", $method );
		self::assertStringContainsString( "\$schedule['auxiliaryPioneerOpenCount'] = Auxiliary_Pioneer::open_count();", $method );
		self::assertSame( array( 'canDecideAuxiliaryPioneer' => true, 'auxiliaryPioneerOpenCount' => 2 ), $this->fixture['scheduleApprover'] );

		$this->applyAndPin();
		self::assertSame( $this->fixture['scheduleApprover']['auxiliaryPioneerOpenCount'], Auxiliary_Pioneer::open_count() );
		self::assertCount( Auxiliary_Pioneer::open_count(), $this->fixture['applications']['open'] );

		$flag = new ReflectionMethod( Mobile::class, 'device_decides_auxiliary_pioneer_or_false' );
		$this->useAdminDevice( self::SERVICE_OVERSEER, null );
		self::assertTrue( $flag->invoke( null, ( new ReflectionProperty( Mobile::class, 'device' ) )->getValue() ) );
		$this->useAdminDevice( self::GROUP_OVERSEER, null );
		self::assertFalse( $flag->invoke( null, ( new ReflectionProperty( Mobile::class, 'device' ) )->getValue() ) );
		$this->usePublisherDevice();
		self::assertFalse( $flag->invoke( null, ( new ReflectionProperty( Mobile::class, 'device' ) )->getValue() ) );
	}

	public function test_the_wordpress_page_is_told_whether_to_show_the_panel(): void {
		$admin = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Admin.php' );
		self::assertStringContainsString( '$can_decide_auxiliary_pioneer = Domain\Auxiliary_Pioneer::can_decide_current_user();', $admin );
		self::assertStringContainsString( "'canDecideAuxiliaryPioneer'     => \$can_decide_auxiliary_pioneer,", $admin );
		self::assertSame( 'canDecideAuxiliaryPioneer', $this->fixture['wordpressPageFlag'] );
	}

	// ---- answering -------------------------------------------------------------------

	public function test_approving_a_month_still_to_come_answers_the_fixture_and_leaves_the_record_until_it_starts(): void {
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		self::assertSame( 0, $this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] );

		// 13 December: January has not started.
		$answer = Mobile::decide_auxiliary_pioneer( $id, true );
		self::assertSame( $this->fixture['approveResponse'], $this->pinned( $answer ) );
		self::assertSame( array( 'contractVersion', 'recentDays', 'open', 'recent', 'application', 'continuousPending' ), array_keys( $answer ) );
		self::assertTrue( $answer['continuousPending'] );
		self::assertArrayNotHasKey( 'continuousSet', $answer, 'Exactly one of the two keys.' );
		self::assertSame( 'approved', $answer['application']['status'] );
		self::assertSame( 'Sam Mokoena', $answer['application']['resolvedByName'] );
		self::assertNotContains( $id, array_column( $answer['open'], 'id' ) );
		self::assertSame( $id, $answer['recent'][0]['id'], 'Newest answer first.' );

		$stored = $this->stored( $id );
		self::assertSame( array( 'approved', self::SECRETARY ), array( $stored['status'], $stored['resolved_by'] ) );
		self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', (string) $stored['resolved_at'] );
		self::assertNull( $stored['continuous_applied_at'] );
		// The tick is per person, not per month: set now, it would tick December's and November's unsent reports.
		self::assertSame( 0, $this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] );
		self::assertSame( array(), $this->auditsNamed( 'participant.update' ) );
		self::assertNotContains( 'UPDATE participants', $this->db->queries );

		$audits = $this->auditsNamed( 'auxiliary_pioneer.approve' );
		self::assertCount( 1, $audits );
		self::assertSame( array( 'auxiliary_pioneer_application', $id ), array( $audits[0]['object_type'], $audits[0]['object_id'] ) );

		// The same approval sent again still says it is to come.
		self::assertSame( $answer, Mobile::decide_auxiliary_pioneer( $id, true ) );

		// The publisher then sees it approved; their record is as it was, so they are still a publisher who may apply.
		$this->usePublisherDevice();
		$this->pinStored( $id, 'approveResponse' );
		self::assertSame( $this->fixture['formApproved'], Mobile::auxiliary_pioneer() );
		self::assertTrue( $this->fixture['formApproved']['eligible'] );
		self::assertArrayNotHasKey( 'reason', $this->fixture['formApproved'] );
		self::assertSame( array(), $this->fixture['formApproved']['openMonths'], 'January is covered.' );

		// The sentence the three clients show, with the applicant's name and the month.
		self::assertSame( '“Continuous auxiliary pioneer” will be ticked on {name}’s record when {month} starts.', $this->fixture['wording']['continuousPending'] );
	}

	public function test_the_daily_job_ticks_continuous_on_the_first_day_of_the_approved_month(): void {
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		Mobile::decide_auxiliary_pioneer( $id, true );
		// A one-month application for the same month is never looked at.
		Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', true );
		$this->signIn( 0 );

		// Any day before January: nothing.
		foreach ( array( $this->fixture['today'] . ' 08:30:00', '2026-12-31 23:59:59' ) as $now ) {
			$GLOBALS['clm_test_now'] = $now;
			self::assertSame( 0, Auxiliary_Pioneer::apply_due_continuous(), $now );
			self::assertSame( 0, $this->db->participants[ $this->applicant ]['is_continuous_auxiliary'], $now );
		}

		// 1 January in the congregation's time, though UTC is still 31 December.
		$GLOBALS['clm_test_now'] = '2027-01-01 00:05:00';
		self::assertSame( 1, Auxiliary_Pioneer::apply_due_continuous() );
		self::assertSame( 1, $this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] );
		// The approved month is stored with the tick: Pioneer hours opens the months from it (since schema 1.0.73).
		self::assertSame( 202701, $this->db->participants[ $this->applicant ]['continuous_auxiliary_since'] );
		self::assertSame( 0, $this->db->participants['p-sipho']['is_continuous_auxiliary'] );
		self::assertArrayNotHasKey( 'continuous_auxiliary_since', $this->db->participants['p-sipho'] );
		self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', (string) $this->stored( $id )['continuous_applied_at'] );
		$record = $this->auditsNamed( 'participant.update' );
		self::assertCount( 1, $record, 'The change to the publisher record is in the audit trail.' );
		self::assertSame( array( 'participant', $this->applicant ), array( $record[0]['object_type'], $record[0]['object_id'] ) );
		self::assertSame(
			array(
				'updated_fields' => array( 'isContinuousAuxiliary' ),
				'source'         => 'auxiliary-pioneer-approval',
			),
			json_decode( (string) $record[0]['metadata'], true )
		);
		// The record is locked before the application, as everywhere else.
		$person_lock = array_search( 'SELECT id, group_id, active, leave_date, is_baptized, pioneer_status, is_continuous_auxiliary FROM %i WHERE id = %s FOR UPDATE', $this->db->queries, true );
		self::assertIsInt( $person_lock );

		// The next day's run finds nothing left, even after the tick was taken off in WordPress.
		$this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] = 0;
		$GLOBALS['clm_test_now'] = '2027-01-02 03:00:00';
		self::assertSame( 0, Auxiliary_Pioneer::apply_due_continuous() );
		self::assertSame( 0, $this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] );
		self::assertCount( 1, $this->auditsNamed( 'participant.update' ) );

		// From then on the publisher serves continuously and no longer applies.
		$this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] = 1;
		$this->usePublisherDevice();
		self::assertSame( 'already_continuous', Mobile::auxiliary_pioneer()['reason'] );
	}

	public function test_the_daily_job_applies_the_record_rules_when_the_month_starts(): void {
		foreach (
			array(
				'became a pioneer' => array( 'pioneer_status' => 'regular' ),
				'not baptized'     => array( 'is_baptized' => 0 ),
				'inactive'         => array( 'active' => 0 ),
				'left'             => array( 'leave_date' => '2026-12-20' ),
			) as $name => $change
		) {
			$this->resetState();
			$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
			Mobile::decide_auxiliary_pioneer( $id, true );
			$this->db->participants[ $this->applicant ] = $change + $this->db->participants[ $this->applicant ];
			$this->signIn( 0 );
			$GLOBALS['clm_test_now'] = '2027-01-01 06:00:00';
			self::assertSame( 0, Auxiliary_Pioneer::apply_due_continuous(), $name );
			self::assertSame( 0, $this->db->participants[ $this->applicant ]['is_continuous_auxiliary'], $name );
			self::assertSame( array(), $this->auditsNamed( 'participant.update' ), $name );
			self::assertNotNull( $this->stored( $id )['continuous_applied_at'], 'Handled once: it is left for WordPress. ' . $name );
		}

		// Ticked in WordPress meanwhile: nothing to write, and it is not counted as ticked by the job.
		$this->resetState();
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		Mobile::decide_auxiliary_pioneer( $id, true );
		$this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] = 1;
		$GLOBALS['clm_test_now'] = '2027-01-01 06:00:00';
		self::assertSame( 0, Auxiliary_Pioneer::apply_due_continuous() );
		self::assertSame( array(), $this->auditsNamed( 'participant.update' ) );
		self::assertNotNull( $this->stored( $id )['continuous_applied_at'] );

		// A failed read is reported, so the daily job records the failure and tries again tomorrow.
		$this->db->failQuery = 'continuous_applied_at IS NULL';
		try {
			Auxiliary_Pioneer::apply_due_continuous();
			self::fail( 'A failed read must be reported.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Approved continuous auxiliary pioneer applications could not be read safely.', $error->getMessage() );
		}
	}

	public function test_approving_for_the_current_month_ticks_continuous_now(): void {
		// Sent in the first week of December for December itself, answered on the 13th.
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		$this->moveStored( $id, 2026, 12 );

		$answer = Mobile::decide_auxiliary_pioneer( $id, true );
		self::assertSame( $this->fixture['approveResponseContinuousSet'], $this->pinned( $answer ) );
		self::assertSame( array( 'contractVersion', 'recentDays', 'open', 'recent', 'application', 'continuousSet' ), array_keys( $answer ) );
		self::assertTrue( $answer['continuousSet'] );
		self::assertArrayNotHasKey( 'continuousPending', $answer );
		self::assertSame( 1, $this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] );
		self::assertSame( 202612, $this->db->participants[ $this->applicant ]['continuous_auxiliary_since'], 'The month the continuous service begins.' );
		self::assertNotNull( $this->stored( $id )['continuous_applied_at'] );
		$record = $this->auditsNamed( 'participant.update' );
		self::assertCount( 1, $record );
		self::assertSame( array( 'participant', $this->applicant ), array( $record[0]['object_type'], $record[0]['object_id'] ) );

		// Nothing is left for the daily job.
		self::assertSame( 0, Auxiliary_Pioneer::apply_due_continuous() );
		self::assertCount( 1, $this->auditsNamed( 'participant.update' ) );

		// The same approval again says the same.
		self::assertSame( $answer, Mobile::decide_auxiliary_pioneer( $id, true ) );
		// Sent again after the record changed (now a regular pioneer, so the tick is gone): it says the tick is not there.
		$this->db->participants[ $this->applicant ] = array(
			'pioneer_status'          => 'regular',
			'is_continuous_auxiliary' => 0,
		) + $this->db->participants[ $this->applicant ];
		$again = Mobile::decide_auxiliary_pioneer( $id, true );
		self::assertSame( $this->fixture['approveResponseContinuousNotSet'], $this->pinned( $again ) );
		self::assertFalse( $again['continuousSet'] );
		self::assertCount( 1, $this->auditsNamed( 'auxiliary_pioneer.approve' ) );

		// The publisher then sees December approved, and may no longer apply: they serve continuously now.
		$this->resetState();
		$id = $this->applyAsPublisherThenReturnTo( self::COORDINATOR );
		$this->moveStored( $id, 2026, 12 );
		Mobile::decide_auxiliary_pioneer( $id, true );
		$this->usePublisherDevice();
		$form = Mobile::auxiliary_pioneer();
		self::assertSame( array( false, 'already_continuous', array() ), array( $form['eligible'], $form['reason'], $form['openMonths'] ) );
		self::assertSame( 'approved', $form['applications'][0]['status'] );
	}

	public function test_approving_again_is_quiet_and_a_different_answer_is_refused(): void {
		$id    = $this->applyAsPublisherThenReturnTo( self::COORDINATOR );
		$first = Mobile::decide_auxiliary_pioneer( $id, true );
		$told  = count( $this->db->notifications );

		$again = Mobile::decide_auxiliary_pioneer( $id, true );
		self::assertSame( $first, $again, 'A retry after a lost answer gets the same answer.' );
		self::assertCount( 1, $this->auditsNamed( 'auxiliary_pioneer.approve' ) );
		self::assertCount( $told, $this->db->notifications );

		$this->assertRefusedLikeFixture( 'notOpen', static fn () => Mobile::decide_auxiliary_pioneer( $id, false ) );
		self::assertSame( 'approved', $this->stored( $id )['status'] );

		// The same holds the other way round, and for one the publisher withdrew.
		Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', false );
		$declined = Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', false );
		self::assertSame( 'declined', $declined['application']['status'] );
		self::assertArrayNotHasKey( 'continuousSet', $declined );
		self::assertCount( 1, $this->auditsNamed( 'auxiliary_pioneer.decline' ) );
		$this->assertRefusedLikeFixture( 'notOpen', static fn () => Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', true ) );
		$this->db->applications[] = array(
			'id'             => 'withdrawn-one',
			'participant_id' => 'p-sipho',
			'year'           => 2027,
			'month'          => 1,
			'continuous'     => 0,
			'status'         => 'withdrawn',
			'created_at'     => '2026-12-10 07:00:00',
			'resolved_at'    => '2026-12-11 07:00:00',
			'resolved_by'    => null,
		);
		foreach ( array( true, false ) as $approve ) {
			$this->assertRefusedLikeFixture( 'notOpen', static fn () => Mobile::decide_auxiliary_pioneer( 'withdrawn-one', $approve ) );
		}
		$this->assertRefusedLikeFixture( 'notFound', static fn () => Mobile::decide_auxiliary_pioneer( 'no-such-application', true ) );
	}

	public function test_declining_answers_the_fixture_and_changes_no_record(): void {
		$id     = $this->applyAsPublisherThenReturnTo( self::SERVICE_OVERSEER );
		$answer = Mobile::decide_auxiliary_pioneer( $id, false );
		self::assertSame( $this->fixture['declineResponse'], $this->pinned( $answer ) );
		self::assertSame( 'declined', $answer['application']['status'] );
		self::assertSame( 'Themba Service', $answer['application']['resolvedByName'] );
		self::assertArrayNotHasKey( 'continuousSet', $answer );
		self::assertSame( 0, $this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] );
		self::assertSame( array(), $this->auditsNamed( 'participant.update' ) );

		$this->usePublisherDevice();
		$this->pinStored( $id, 'declineResponse' );
		$form = Mobile::auxiliary_pioneer();
		self::assertSame( $this->fixture['formDeclined'], $form );
		self::assertSame( array( array( 'year' => 2027, 'month' => 1 ) ), $form['openMonths'], 'A declined month can be applied for again.' );
	}

	public function test_a_month_without_continuous_service_leaves_the_record_alone(): void {
		$this->useAdminDevice( self::SECRETARY, null );
		$answer = Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', true );
		self::assertSame( $this->fixture['approveResponseOneMonth'], $this->pinned( $answer ) );
		self::assertArrayNotHasKey( 'continuousSet', $answer, 'Only an application that asked for it says whether it was set.' );
		self::assertSame( 0, $this->db->participants['p-sipho']['is_continuous_auxiliary'] );
		self::assertSame( array(), $this->auditsNamed( 'participant.update' ) );
	}

	public function test_an_applicant_who_may_no_longer_auxiliary_pioneer_cannot_be_approved(): void {
		foreach (
			array(
				'approveAlreadyPioneer' => array( 'pioneer_status' => 'regular' ),
				'approveNotBaptized'    => array( 'is_baptized' => 0 ),
				'approveNotActive'      => array( 'active' => 0 ),
				'left'                  => array( 'leave_date' => '2026-12-01' ),
			) as $name => $change
		) {
			$this->resetState();
			$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
			// The record was corrected after the application was sent.
			$this->db->participants[ $this->applicant ] = $change + $this->db->participants[ $this->applicant ];
			$this->db->notifications                  = array();
			$this->assertRefusedLikeFixture( 'left' === $name ? 'approveNotActive' : $name, static fn () => Mobile::decide_auxiliary_pioneer( $id, true ) );
			self::assertSame( 'open', $this->stored( $id )['status'], $name );
			self::assertSame( array(), $this->auditsNamed( 'auxiliary_pioneer.approve' ), $name );
			self::assertSame( array(), $this->db->notifications, 'Nobody is told it was approved. ' . $name );
			self::assertSame( array(), Auxiliary_Pioneer::approved_for_month( 1, 2027 ), $name );
			self::assertSame( 0, $this->db->participants[ $this->applicant ]['is_continuous_auxiliary'], $name );
			// The WordPress screen is refused the same way.
			$this->signIn( self::SECRETARY );
			$this->assertRefusedLikeFixture( 'left' === $name ? 'approveNotActive' : $name, static fn () => Auxiliary_Pioneer::decide( $id, true ) );
			// "Not approved" stays possible, so the application does not wait for ever.
			$declined = Auxiliary_Pioneer::decide( $id, false );
			self::assertSame( 'declined', $declined['application']['status'], $name );
		}
		foreach ( array( 'approveAlreadyPioneer', 'approveNotBaptized', 'approveNotActive' ) as $name ) {
			self::assertSame( 'clm_auxiliary_pioneer_not_eligible', $this->fixture['refusals'][ $name ]['body']['code'] );
			self::assertStringStartsWith( 'This application cannot be approved: ', $this->fixture['refusals'][ $name ]['body']['message'] );
		}
		// Special pioneers and field missionaries are pioneers too.
		foreach ( array( 'special', 'field_missionary' ) as $status ) {
			$this->resetState();
			$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
			$this->db->participants[ $this->applicant ]['pioneer_status'] = $status;
			$this->assertRefusedLikeFixture( 'approveAlreadyPioneer', static fn () => Mobile::decide_auxiliary_pioneer( $id, true ) );
		}
		// A person deleted from under the application cannot be approved either.
		$this->resetState();
		$this->db->applications[] = array(
			'id'             => 'orphan',
			'participant_id' => 'p-gone',
			'year'           => 2027,
			'month'          => 1,
			'continuous'     => 0,
			'status'         => 'open',
			'created_at'     => '2026-12-12 07:00:00',
			'resolved_at'    => null,
			'resolved_by'    => null,
		);
		$this->useAdminDevice( self::SECRETARY, null );
		$this->assertRefusedLikeFixture( 'approveNotActive', static fn () => Mobile::decide_auxiliary_pioneer( 'orphan', true ) );

		// Already ticked in WordPress meanwhile does not stop the month: nothing to write, and the answer says it is set.
		$this->resetState();
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		$this->db->participants[ $this->applicant ]['is_continuous_auxiliary'] = 1;
		$answer = Mobile::decide_auxiliary_pioneer( $id, true );
		self::assertSame( 'approved', $answer['application']['status'] );
		self::assertTrue( $answer['continuousSet'] );
		self::assertArrayNotHasKey( 'continuousPending', $answer );
		self::assertSame( array(), $this->auditsNamed( 'participant.update' ) );
		self::assertSame( 0, Auxiliary_Pioneer::apply_due_continuous() );
	}

	public function test_a_month_that_is_over_cannot_be_approved(): void {
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		// The last minute of January: still the month applied for, so it is approved and ticked now.
		$GLOBALS['clm_test_now'] = '2027-01-31 23:59:00';
		self::assertTrue( Mobile::decide_auxiliary_pioneer( $id, true )['continuousSet'] );

		// Nobody answered Sipho's by 1 February.
		$GLOBALS['clm_test_now'] = '2027-02-01 00:00:30';
		$this->db->notifications = array();
		$this->assertRefusedLikeFixture( 'monthPassed', static fn () => Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', true ) );
		self::assertSame( 'open', $this->stored( 'app-sipho-jan' )['status'] );
		self::assertSame( array(), $this->db->notifications );
		$this->signIn( self::COORDINATOR );
		$this->assertRefusedLikeFixture( 'monthPassed', static fn () => Auxiliary_Pioneer::decide( 'app-sipho-jan', true ) );
		// The month is checked before the record.
		$this->db->participants['p-sipho']['is_baptized'] = 0;
		$this->assertRefusedLikeFixture( 'monthPassed', static fn () => Auxiliary_Pioneer::decide( 'app-sipho-jan', true ) );
		// "Not approved" stays possible.
		self::assertSame( 'declined', Auxiliary_Pioneer::decide( 'app-sipho-jan', false )['application']['status'] );
	}

	public function test_an_unanswered_application_leaves_the_list_and_the_count_when_its_month_is_over(): void {
		$this->applyAndPin();
		$this->useAdminDevice( self::SECRETARY, null );
		// Sent on 3 November for November, with "continuously" ticked, and never answered.
		$this->db->applications[] = array(
			'id'             => 'lapsed-nov',
			'participant_id' => 'p-sipho',
			'year'           => 2026,
			'month'          => 11,
			'continuous'     => 1,
			'status'         => 'open',
			'created_at'     => '2026-11-03 07:00:00',
			'resolved_at'    => null,
			'resolved_by'    => null,
		);
		// Sent on 2 December for December: this month still counts.
		$this->db->applications[] = array(
			'id'             => 'this-month',
			'participant_id' => 'p-sipho',
			'year'           => 2026,
			'month'          => 12,
			'continuous'     => 0,
			'status'         => 'open',
			'created_at'     => '2026-12-02 07:00:00',
			'resolved_at'    => null,
			'resolved_by'    => null,
		);
		$lists = Mobile::auxiliary_pioneer_applications();
		self::assertSame( array( 'this-month', 'app-sipho-jan', $this->fixture['applyResponse']['application']['id'] ), array_column( $lists['open'], 'id' ) );
		self::assertSame( 3, Auxiliary_Pioneer::open_count(), 'The badge counts what the list shows.' );
		$this->assertRefusedLikeFixture( 'monthPassed', static fn () => Mobile::decide_auxiliary_pioneer( 'lapsed-nov', true ) );
		self::assertSame( 0, $this->db->participants['p-sipho']['is_continuous_auxiliary'] );

		// The daily job closes it as withdrawn: audited, and nobody is told.
		$this->signIn( 0 );
		$this->db->notifications = array();
		self::assertSame( 1, Auxiliary_Pioneer::close_lapsed() );
		$closed = $this->stored( 'lapsed-nov' );
		self::assertSame( array( 'withdrawn', null ), array( $closed['status'], $closed['resolved_by'] ) );
		self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', (string) $closed['resolved_at'] );
		self::assertSame( array(), $this->db->notifications );
		$audits = $this->auditsNamed( 'auxiliary_pioneer.lapse' );
		self::assertCount( 1, $audits );
		self::assertSame( array( 'auxiliary_pioneer_application', 'lapsed-nov' ), array( $audits[0]['object_type'], $audits[0]['object_id'] ) );
		self::assertSame(
			array(
				'month' => 11,
				'year'  => 2026,
			),
			json_decode( (string) $audits[0]['metadata'], true )
		);
		foreach ( array( 'this-month', 'app-sipho-jan' ) as $kept ) {
			self::assertSame( 'open', $this->stored( $kept )['status'], $kept );
		}
		self::assertSame( 'declined', $this->stored( 'app-declined-nov' )['status'], 'An answered application is never touched.' );
		// Again: nothing left.
		self::assertSame( 0, Auxiliary_Pioneer::close_lapsed() );
		self::assertCount( 1, $this->auditsNamed( 'auxiliary_pioneer.lapse' ) );
		// Being withdrawn, it never shows as answered.
		$this->useAdminDevice( self::SECRETARY, null );
		self::assertNotContains( 'lapsed-nov', array_column( Mobile::auxiliary_pioneer_applications()['recent'], 'id' ) );

		// On 1 January December's goes the same way; one answered between the read and the lock is left alone.
		$this->signIn( 0 );
		$GLOBALS['clm_test_now'] = '2027-01-01 00:10:00';
		self::assertSame( 1, Auxiliary_Pioneer::close_lapsed() );
		self::assertSame( 'withdrawn', $this->stored( 'this-month' )['status'] );
		self::assertSame( 'open', $this->stored( 'app-sipho-jan' )['status'] );

		// A failed read or a failed audit is reported and nothing is half done.
		$GLOBALS['clm_test_now'] = '2027-02-01 00:10:00';
		$this->db->failQuery     = 'INSERT audit_log';
		try {
			Auxiliary_Pioneer::close_lapsed();
			self::fail( 'A close that cannot be audited must be reported.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The security audit trail is unavailable.', $error->getMessage() );
		}
		$this->db->failQuery = "WHERE status = 'open' AND (year * 100 + month) < %d";
		try {
			Auxiliary_Pioneer::close_lapsed();
			self::fail( 'A failed read must be reported.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Lapsed auxiliary pioneer applications could not be read safely.', $error->getMessage() );
		}
	}

	public function test_an_approver_cannot_answer_their_own_application(): void {
		// The Secretary's account is linked to his own publisher record, and he applies from his phone.
		$this->usePublisherDevice( 'p-secretary' );
		$id = (string) $this->apply()['application']['id'];
		$this->pinStored( $id, 'applyResponse' );

		// On his administrator phone the item says it is his own.
		$this->useAdminDevice( self::SECRETARY, 'p-secretary' );
		$lists = Mobile::auxiliary_pioneer_applications();
		$mine  = array_values( array_filter( $lists['open'], static fn ( array $item ): bool => $item['id'] === $id ) );
		self::assertSame( array( $this->fixture['applicationsOwnItem'] ), $mine );
		self::assertSame( array( 'id', 'participantId', 'displayName', 'groupName', 'year', 'month', 'continuous', 'createdAt', 'own' ), array_keys( $mine[0] ) );
		foreach ( $lists['open'] as $item ) {
			if ( $item['id'] !== $id ) {
				self::assertArrayNotHasKey( 'own', $item, 'Left out, never false.' );
			}
		}
		self::assertSame( 2, Auxiliary_Pioneer::open_count(), 'It still counts as waiting.' );

		// Neither answer is his to give, on the phone or in WordPress.
		$this->db->notifications = array();
		foreach ( array( true, false ) as $approve ) {
			$this->assertRefusedLikeFixture( 'ownApplication', static fn () => Mobile::decide_auxiliary_pioneer( $id, $approve ) );
		}
		$this->signIn( self::SECRETARY );
		foreach ( array( true, false ) as $approve ) {
			$this->assertRefusedLikeFixture( 'ownApplication', static fn () => Auxiliary_Pioneer::decide( $id, $approve ) );
		}
		self::assertSame( $this->fixture['applicationsOwnItem'], array_values( array_filter( Auxiliary_Pioneer::applications()['open'], static fn ( array $item ): bool => $item['id'] === $id ) )[0] );
		self::assertSame( array( 'open', null ), array( $this->stored( $id )['status'], $this->stored( $id )['resolved_by'] ) );
		self::assertSame( 0, $this->db->participants['p-secretary']['is_continuous_auxiliary'] );
		self::assertSame( array(), $this->auditsNamed( 'auxiliary_pioneer.approve' ) );
		self::assertSame( array(), $this->auditsNamed( 'auxiliary_pioneer.decline' ) );
		self::assertSame( array(), $this->db->notifications );
		self::assertSame( $this->fixture['refusals']['ownApplication']['body']['message'], $this->fixture['wording']['ownApplication'], 'The clients show the same sentence in place of the buttons.' );

		// Another approver sees no mark and answers it; the Service Overseer's account has no publisher at all.
		foreach ( array( self::COORDINATOR, self::SERVICE_OVERSEER ) as $account ) {
			$this->useAdminDevice( $account, null );
			foreach ( Mobile::auxiliary_pioneer_applications()['open'] as $item ) {
				self::assertArrayNotHasKey( 'own', $item, (string) $account );
			}
		}
		$answer = Mobile::decide_auxiliary_pioneer( $id, true );
		self::assertSame( 'approved', $answer['application']['status'] );
		self::assertArrayNotHasKey( 'own', $answer['application'], 'Only a waiting item carries it.' );
		self::assertSame( self::SERVICE_OVERSEER, $this->stored( $id )['resolved_by'] );

		// Once answered it is still not his: sending "approve" himself is refused, not quietly accepted.
		$this->useAdminDevice( self::SECRETARY, 'p-secretary' );
		$this->assertRefusedLikeFixture( 'ownApplication', static fn () => Mobile::decide_auxiliary_pioneer( $id, true ) );
		foreach ( Mobile::auxiliary_pioneer_applications()['recent'] as $item ) {
			self::assertArrayNotHasKey( 'own', $item );
		}

		// He can still withdraw his own waiting application as a publisher.
		$this->resetState();
		$this->usePublisherDevice( 'p-secretary' );
		$id = (string) $this->apply()['application']['id'];
		self::assertSame( 'withdrawn', Mobile::withdraw_auxiliary_pioneer( $id )['application']['status'] );

		// A link that cannot be read answers nothing rather than letting it through.
		$this->resetState();
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		$this->db->failQuery = 'WHERE l.wp_user_id = %d AND l.participant_id IS NOT NULL';
		$this->assertRefused( 500, 'internal_error', static fn () => Mobile::decide_auxiliary_pioneer( $id, true ) );
		$this->db->failQuery = null;
		self::assertSame( 'open', $this->stored( $id )['status'] );
	}

	public function test_an_application_that_changed_meanwhile_answers_409_and_keeps_the_other_answer(): void {
		$id                      = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		$this->db->beforeResolve = static function ( AuxiliaryPioneerWpdb $db ) use ( $id ): void {
			foreach ( $db->applications as $index => $row ) {
				if ( $row['id'] === $id ) {
					$db->applications[ $index ]['status']      = 'withdrawn';
					$db->applications[ $index ]['resolved_at'] = '2026-12-13 06:29:59';
				}
			}
		};
		$this->assertRefusedLikeFixture( 'changed', static fn () => Mobile::decide_auxiliary_pioneer( $id, true ) );
		self::assertSame( 'withdrawn', $this->stored( $id )['status'] );
		self::assertSame( array(), $this->auditsNamed( 'auxiliary_pioneer.approve' ) );
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Auxiliary_Pioneer.php' );
		self::assertSame( 1, preg_match( "/array\\(\\s*'id'\\s*=> \\\$application_id,\\s*'status' => 'open',\\s*\\)/", $source ), 'Only an open row is ever changed.' );
	}

	public function test_an_answer_whose_audit_cannot_be_written_is_refused(): void {
		$id                      = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		$this->db->notifications = array();
		$this->db->failQuery     = 'INSERT audit_log';
		$this->assertRefused( 500, 'internal_error', static fn () => Mobile::decide_auxiliary_pioneer( $id, false ) );
		self::assertSame( array(), $this->db->notifications, 'Nobody is told about an answer that was rolled back.' );
	}

	public function test_the_wordpress_routes_answer_like_the_phones(): void {
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		$this->signIn( self::SECRETARY );
		$answer = Auxiliary_Pioneer::decide( $id, true );
		self::assertSame( $this->fixture['approveResponse'], $this->pinned( $answer ) );

		$console = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		$start   = (int) strpos( $console, '$auxiliary_pioneer_decider = ' );
		$block   = substr( $console, $start, (int) strpos( $console, "self::route( '/attendance/service-year'" ) - $start );
		self::assertSame( 3, substr_count( $block, 'Security::require_browser_session();' ), 'Each route needs the browser login.' );
		self::assertStringContainsString( 'return Auxiliary_Pioneer::applications();', $block );
		self::assertStringContainsString( "return Auxiliary_Pioneer::decide( (string) \$r['id'], true );", $block );
		self::assertStringContainsString( "return Auxiliary_Pioneer::decide( (string) \$r['id'], false );", $block );
	}

	// ---- what approval means for reports ---------------------------------------------

	public function test_an_approved_month_is_an_approved_auxiliary_month_and_no_report_is_written(): void {
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		self::assertSame( array(), Auxiliary_Pioneer::approved_for_month( 1, 2027 ) );
		Mobile::decide_auxiliary_pioneer( $id, true );

		self::assertSame( array( $this->applicant => true ), Auxiliary_Pioneer::approved_for_month( 1, 2027 ) );
		self::assertSame( array(), Auxiliary_Pioneer::approved_for_month( 2, 2027 ) );
		$periods = array(
			array(
				'month' => 12,
				'year'  => 2026,
			),
			array(
				'month' => 1,
				'year'  => 2027,
			),
		);
		self::assertSame( array( $this->applicant => array( '2027-01' => true ) ), Auxiliary_Pioneer::approved_periods( array( $this->applicant, 'p-sipho' ), $periods ) );
		self::assertSame( array(), Auxiliary_Pioneer::approved_periods( array(), $periods ) );
		self::assertSame( array(), Auxiliary_Pioneer::approved_periods( array( $this->applicant ), array() ) );
		// A waiting, declined or withdrawn application approves nothing.
		self::assertSame( array(), Auxiliary_Pioneer::approved_periods( array( 'p-sipho' ), $periods ) );

		foreach ( $this->db->queries as $query ) {
			self::assertStringNotContainsString( 'field_service_reports', $query, 'Approval never creates a report.' );
		}
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Auxiliary_Pioneer.php' );
		self::assertStringNotContainsString( 'field_service_reports', $source );
		self::assertStringNotContainsString( 'Field_Service::', $source );

		// GET /reports and the staff lists mark the month; the key is left out everywhere else.
		self::assertTrue( $this->fixture['reportsMonth']['auxiliaryApproved'] );
		self::assertNull( $this->fixture['reportsMonth']['report'] );
		self::assertSame( array( 'month', 'year', 'due', 'dueFrom', 'report', 'auxiliaryApproved' ), array_keys( $this->fixture['reportsMonth'] ) );
		self::assertTrue( $this->fixture['fieldServiceRow']['auxiliaryApproved'] );
		self::assertFalse( $this->fixture['fieldServiceRow']['pioneerAux'], 'The tick itself is only set when the report is saved.' );
		$reports = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Self_Reports.php' );
		self::assertStringContainsString( "\$month['auxiliaryApproved'] = true;", $reports );
		$staff = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Field_Service.php' );
		self::assertStringContainsString( "\$out[ \$index ]['auxiliaryApproved'] = true;", $staff );
	}

	// ---- inbox -----------------------------------------------------------------------

	public function test_approvers_linked_to_a_publisher_are_told_an_application_is_waiting(): void {
		$this->apply();
		$told = array_column( $this->db->notifications, 'recipient_participant_id' );
		sort( $told );
		// The Coordinator's and the Secretary's publishers; the Service Overseer's account is not linked, and a group overseer does not answer applications.
		self::assertSame( array( 'p-coordinator', 'p-secretary' ), $told );
		foreach ( $this->db->notifications as $row ) {
			self::assertSame( 'auxiliary_pioneer_application', $row['kind'] );
			self::assertSame( 'auxiliary_pioneer', $row['category'] );
			self::assertSame( $this->applicant, $row['subject_participant_id'] );
			self::assertStringNotContainsString( 'Anele', (string) $row['payload_encrypted'], 'The text is encrypted at rest.' );
		}
		$item = Notifications::list_for_participant( 'p-secretary' )['items'][0];
		$this->assertInboxItemLikeFixture( 'waiting', $item );
		// Their devices are woken like for every inbox item.
		self::assertArrayHasKey( 'clm_overseer_web_push_inbox', $GLOBALS['clm_test_scheduled'] );

		// An approver who applies is not told about their own application.
		$this->db->notifications = array();
		$this->usePublisherDevice( 'p-secretary' );
		$this->apply();
		self::assertSame( array( 'p-coordinator' ), array_column( $this->db->notifications, 'recipient_participant_id' ) );
	}

	public function test_the_applicant_is_told_the_answer(): void {
		$id                      = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		$this->db->notifications = array();
		Mobile::decide_auxiliary_pioneer( $id, true );
		self::assertSame( array( $this->applicant ), array_column( $this->db->notifications, 'recipient_participant_id' ) );
		$this->assertInboxItemLikeFixture( 'approved', Notifications::list_for_participant( $this->applicant )['items'][0] );

		$this->db->notifications = array();
		Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', false );
		self::assertSame( array( 'p-sipho' ), array_column( $this->db->notifications, 'recipient_participant_id' ) );
		$this->assertInboxItemLikeFixture( 'declined', Notifications::list_for_participant( 'p-sipho' )['items'][0] );

		// Withdrawing tells nobody.
		$this->db->notifications = array();
		$this->usePublisherDevice( 'p-thabo' );
		$this->db->participants['p-thabo']['is_baptized'] = 1;
		$GLOBALS['clm_test_uuid_counter']                 = 50;
		$mine                    = Mobile::apply_auxiliary_pioneer( $this->fixture['applyRequest'] )['application']['id'];
		$this->db->notifications = array();
		Mobile::withdraw_auxiliary_pioneer( $mine );
		self::assertSame( array(), $this->db->notifications );
	}

	public function test_the_inbox_vocabulary_names_the_new_kinds(): void {
		foreach ( $this->fixture['inbox'] as $name => $item ) {
			self::assertContains( $item['kind'], Notifications::KINDS, $name );
			self::assertContains( $item['category'], Notifications::CATEGORIES, $name );
			self::assertLessThanOrEqual( 32, strlen( $item['kind'] ), 'The kind column holds 32 characters.' );
			self::assertMatchesRegularExpression( '/\A[a-z_]{1,32}\z/', $item['kind'], 'Android accepts kinds of this shape and labels unknown ones generically.' );
			self::assertSame( 'field_service', $item['targetTab'], 'A tab every released app already knows.' );
		}
		self::assertSame( array( 'waiting', 'approved', 'declined' ), array_keys( $this->fixture['inbox'] ) );
	}

	// ---- audit, retention, deletion --------------------------------------------------

	public function test_every_change_is_audited_with_allowed_metadata_only(): void {
		$id = $this->applyAsPublisherThenReturnTo( self::SECRETARY );
		Mobile::decide_auxiliary_pioneer( $id, true );
		Mobile::decide_auxiliary_pioneer( 'app-sipho-jan', false );
		$this->usePublisherDevice( 'p-sipho' );
		$this->db->applications[] = array(
			'id'             => 'to-withdraw',
			'participant_id' => 'p-sipho',
			'year'           => 2027,
			'month'          => 1,
			'continuous'     => 0,
			'status'         => 'open',
			'created_at'     => '2026-12-12 07:00:00',
			'resolved_at'    => null,
			'resolved_by'    => null,
		);
		Mobile::withdraw_auxiliary_pioneer( 'to-withdraw' );
		$allowed = ( new ReflectionClassConstant( Audit::class, 'ALLOWED_METADATA' ) )->getValue();
		foreach ( array( 'auxiliary_pioneer.apply', 'auxiliary_pioneer.approve', 'auxiliary_pioneer.decline', 'auxiliary_pioneer.withdraw' ) as $action ) {
			$audits = $this->auditsNamed( $action );
			self::assertCount( 1, $audits, $action );
			$metadata = json_decode( (string) $audits[0]['metadata'], true );
			self::assertSame( array( 'month', 'year' ), array_keys( $metadata ), $action );
			self::assertSame( array(), array_diff( array_keys( $metadata ), $allowed ), $action );
			self::assertStringNotContainsString( 'Anele', (string) json_encode( $audits[0] ), 'No names in the audit trail.' );
		}
	}

	public function test_the_daily_job_deletes_applications_two_years_after_they_were_answered(): void {
		// Two years (730 days) before the congregation's now is 13 December 2024, 06:30 UTC.
		$long_ago = '2024-12-12 06:00:00';
		$lately   = '2024-12-14 06:00:00';
		$row      = static fn ( string $id, string $status, string $created, ?string $resolved ): array => array(
			'id'             => $id,
			'participant_id' => 'p-sipho',
			'year'           => 2024,
			'month'          => 11,
			'continuous'     => 0,
			'status'         => $status,
			'created_at'     => $created,
			'resolved_at'    => $resolved,
			'resolved_by'    => null,
		);
		$kept     = array_column( $this->db->applications, 'id' );
		$this->db->applications[] = $row( 'old-approved', 'approved', $long_ago, $long_ago );
		$this->db->applications[] = $row( 'old-declined', 'declined', $long_ago, $long_ago );
		$this->db->applications[] = $row( 'old-withdrawn', 'withdrawn', $long_ago, $long_ago );
		$this->db->applications[] = $row( 'old-never-answered', 'open', $long_ago, null );
		$this->db->applications[] = $row( 'answered-lately', 'approved', $long_ago, $lately );
		$this->db->applications[] = $row( 'waiting-lately', 'open', $lately, null );
		Auxiliary_Pioneer::purge_retention();
		self::assertSame( array_merge( $kept, array( 'answered-lately', 'waiting-lately' ) ), array_column( $this->db->applications, 'id' ) );

		$this->db->failQuery = 'DELETE FROM %i WHERE (resolved_at IS NOT NULL';
		try {
			Auxiliary_Pioneer::purge_retention();
			self::fail( 'A failed cleanup must be reported.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Old auxiliary pioneer applications could not be removed.', $error->getMessage() );
		}
		$jobs = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Jobs.php' );
		self::assertStringContainsString( "'auxiliary_cleanup'       => static function (): void {", $jobs );
		self::assertStringContainsString( 'Auxiliary_Pioneer::purge_retention();', $jobs );
		// The same daily job closes unanswered applications of past months and ticks continuous service that is due.
		self::assertSame( 1, preg_match( "/'auxiliary_lapsed'\\s+=> static function \\(\\): void \\{\\s+if \\( self::cleanup_table_exists\\( Installer::table\\( 'auxiliary_pioneer_applications' \\) \\) \\) \\{\\s+Auxiliary_Pioneer::close_lapsed\\(\\);/", $jobs ) );
		self::assertSame( 1, preg_match( "/'auxiliary_continuous'\\s+=> static function \\(\\): void \\{\\s+if \\( self::cleanup_table_exists\\( Installer::table\\( 'auxiliary_pioneer_applications' \\) \\) \\) \\{\\s+Auxiliary_Pioneer::apply_due_continuous\\(\\);/", $jobs ) );
		$daily = substr( $jobs, (int) strpos( $jobs, 'public static function run_daily(): void {' ), (int) strpos( $jobs, 'private static function run_maintenance_cycle(' ) - (int) strpos( $jobs, 'public static function run_daily(): void {' ) );
		self::assertStringContainsString( 'Auxiliary_Pioneer::close_lapsed();', $daily );
		self::assertStringContainsString( 'Auxiliary_Pioneer::apply_due_continuous();', $daily );
	}

	public function test_deleting_a_person_removes_their_applications_and_never_blocks(): void {
		$this->apply();
		Auxiliary_Pioneer::delete_for_participant( $this->applicant );
		self::assertSame( array( 'p-sipho' ), array_values( array_unique( array_column( $this->db->applications, 'participant_id' ) ) ) );

		$this->db->failQuery = 'DELETE auxiliary_pioneer_applications';
		try {
			Auxiliary_Pioneer::delete_for_participant( 'p-sipho' );
			self::fail( 'A failed removal must stop the deletion.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The auxiliary pioneer applications could not be removed.', $error->getMessage() );
		}

		$participants = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' );
		$delete       = substr( $participants, (int) strpos( $participants, 'private static function delete_row(' ), 6000 );
		$cleanup      = strpos( $delete, 'Auxiliary_Pioneer::delete_for_participant( $id );' );
		$removed      = strpos( $delete, '$wpdb->delete( $participant_table' );
		self::assertIsInt( $cleanup );
		self::assertIsInt( $removed );
		self::assertLessThan( $removed, $cleanup, 'Inside the deletion, before the person goes.' );
		self::assertStringNotContainsString( "array( 'auxiliary_pioneer_applications'", $delete, 'An application is not history that keeps a person.' );
	}

	public function test_the_table_is_part_of_the_schema_and_holds_no_free_text(): void {
		self::assertSame( 'wp_clm_auxiliary_pioneer_applications', Installer::table( 'auxiliary_pioneer_applications' ) );
		self::assertSame( '1.0.94', Installer::SCHEMA_VERSION );
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertSame( 1, preg_match( "/CREATE TABLE \\{\\\$tables\\['auxiliary_pioneer_applications'\\]\\} \\((.*?)\\) \\\$collate;/s", $installer, $table ) );
		$columns = array_values( array_filter( array_map( 'trim', explode( "\n", $table[1] ) ) ) );
		self::assertSame(
			array(
				'id varchar(64) NOT NULL,',
				'participant_id varchar(64) NOT NULL,',
				'year smallint(5) unsigned NOT NULL,',
				'month tinyint(3) unsigned NOT NULL,',
				'continuous tinyint(1) unsigned NOT NULL DEFAULT 0,',
				"status varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'open',",
				'created_at datetime NOT NULL,',
				'resolved_at datetime NULL,',
				'resolved_by bigint(20) unsigned NULL,',
				'continuous_applied_at datetime NULL,',
				'PRIMARY KEY  (id),',
				'KEY participant_period (participant_id,year,month),',
				'KEY status_created (status,created_at),',
				'KEY period_status (year,month,status)',
			),
			$columns
		);
		self::assertStringContainsString( "'auxiliary_pioneer_applications'        => array( 'id', 'participant_id' ),", $installer );
		self::assertNotContains( 'auxiliary_pioneer_applications', Installer::group_owned_tables() );
		self::assertArrayHasKey( 'auxiliary_pioneer_applications', Installer::tables() );
	}

	public function test_the_documents_name_every_route_flag_and_refusal(): void {
		$root = dirname( __DIR__ );
		$api  = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/docs/MOBILE-API.md' ) );
		self::assertStringContainsString( '### Auxiliary pioneer applications Since plugin 0.1.240 (schema 1.0.72, app 0.70.0). Shared fixture: `contracts/fixtures/mobile-auxiliary-pioneer-v1.json`. No device scope was added', $api );
		foreach (
			array(
				'| `GET /auxiliary-pioneer` | `assignments:self` |',
				'| `POST /auxiliary-pioneer` | `assignments:self` |',
				'| `POST /auxiliary-pioneer/{id}/withdraw` | `assignments:self` |',
				'| `GET /auxiliary-pioneer/applications` | `schedule:read` (administrator device) |',
				'| `POST /auxiliary-pioneer/applications/{id}/approve` | `schedule:read` (administrator device) |',
				'| `POST /auxiliary-pioneer/applications/{id}/decline` | `schedule:read` (administrator device) |',
				'`canDecideAuxiliaryPioneer: true`',
				'`auxiliaryPioneerOpenCount`',
				'`auxiliaryApproved: true`',
				'`continuousSet`',
				'`continuousPending: true`',
				'`own: true`',
				'`maxPerMonth`',
			) as $named
		) {
			self::assertStringContainsString( $named, $api );
		}
		foreach ( $this->fixture['refusals'] as $name => $refusal ) {
			self::assertStringContainsString( $refusal['status'] . ' `' . substr( $refusal['body']['code'], 4 ) . '`', $api, $name );
		}
		foreach ( Auxiliary_Pioneer::REASONS as $reason ) {
			self::assertStringContainsString( '`' . $reason . '`', $api );
		}
		foreach ( $this->fixture['inbox'] as $item ) {
			self::assertStringContainsString( '`' . $item['kind'] . '`', $api );
		}
		// The words of the form are the same in the documents and in the fixture both apps read.
		self::assertStringContainsString( $this->fixture['wording']['declaration'], $api );
		self::assertStringContainsString( $this->fixture['wording']['continuous'], $api );

		$security = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/docs/PRIVACY-SECURITY.md' ) );
		self::assertStringContainsString( '| Auxiliary pioneer applications (`wp_clm_auxiliary_pioneer_applications`, since plugin 0.1.240) | none; no free text is stored |', $security );
		self::assertStringContainsString( 'Auxiliary pioneer applications (since plugin 0.1.240) are deleted two years after they were answered or withdrawn', $security );
		self::assertStringContainsString( $this->fixture['wording']['declaration'], $security );
		// What a group overseer sees is said truthfully: the staff list marks an approved month for every caller.
		self::assertStringNotContainsString( 'Group overseers, publishers and plain WordPress administrators see none of it.', $security );
		self::assertStringContainsString( '**What others see of an approval.** One thing: the mark "approved auxiliary pioneer" on that month\'s field service row of that publisher.', $security );
		self::assertStringContainsString( '(a Group Overseer included), and the phone or web app of the overseer and assistant overseer named on the group', $security );
		self::assertStringContainsString( 'So a group overseer does learn that a month was approved; he does not learn when it was applied for, who approved it, or whether continuous service was asked for.', $security );
		$staff_list = (string) file_get_contents( $root . '/includes/Domain/Field_Service.php' );
		$marking    = substr( $staff_list, (int) strpos( $staff_list, 'Auxiliary_Pioneer::approved_for_month(' ) - 1200, 2400 );
		self::assertStringContainsString( "\$out[ \$index ]['auxiliaryApproved'] = true;", $marking );
		self::assertStringNotContainsString( 'exact_messaging_role', $marking, 'The mark is not limited to the three approver roles; the document must keep saying so.' );
		foreach ( array( '`auxiliary_pioneer_own_application`', '`auxiliary_pioneer_month_passed`', '`auxiliary_pioneer_too_many`', '`.lapse`' ) as $named ) {
			self::assertStringContainsString( $named, $security );
		}
		self::assertStringContainsString( 'is ticked on the publisher\'s record only once the approved month has begun', $security );
		$architecture = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__, 3 ) . '/docs/WORDPRESS-ARCHITECTURE.md' ) );
		self::assertStringContainsString( '`clm_auxiliary_pioneer_applications` (schema 1.0.72) holds applications for auxiliary pioneer service (S-205b)', $architecture );
		self::assertStringContainsString( '`Capabilities::exact_messaging_role()`', $architecture );

		$changelog = (string) file_get_contents( $root . '/changelog.txt' );
		self::assertStringContainsString( '**Apply to auxiliary pioneer in the apps (`app 0.70.0`):**', $changelog );
	}

	// ---- helpers ---------------------------------------------------------------------

	/** @return array<string,mixed> */
	private function apply(): array {
		$GLOBALS['clm_test_uuid_counter'] = 1;
		return Mobile::apply_auxiliary_pioneer( $this->fixture['applyRequest'] );
	}

	/** Apply as the fixture's applicant and give the stored row the fixture's time. */
	private function applyAndPin(): string {
		$this->usePublisherDevice();
		$id = (string) $this->apply()['application']['id'];
		$this->pinStored( $id, 'applyResponse' );
		return $id;
	}

	private function applyAsPublisherThenReturnTo( int $account ): string {
		$id = $this->applyAndPin();
		$this->useAdminDevice( $account, null );
		return $id;
	}

	/** Give a stored application the times of one of the fixture's answers. */
	private function pinStored( string $id, string $example ): void {
		$application = $this->fixture[ $example ]['application'];
		foreach ( $this->db->applications as $index => $row ) {
			if ( $row['id'] === $id ) {
				$this->db->applications[ $index ]['created_at'] = $this->databaseTime( $application['createdAt'] );
				if ( null !== $row['resolved_at'] && null !== $application['resolvedAt'] ) {
					$this->db->applications[ $index ]['resolved_at'] = $this->databaseTime( $application['resolvedAt'] );
				}
			}
		}
	}

	/** Make a stored application one for another month, as if it had been sent for it. */
	private function moveStored( string $id, int $year, int $month ): void {
		foreach ( $this->db->applications as $index => $row ) {
			if ( $row['id'] === $id ) {
				$this->db->applications[ $index ]['year']  = $year;
				$this->db->applications[ $index ]['month'] = $month;
			}
		}
	}

	private function databaseTime( string $iso ): string {
		return str_replace( array( 'T', 'Z' ), array( ' ', '' ), $iso );
	}

	/**
	 * The server stamps a change with the real clock. Replace the times it
	 * just wrote (within the last minute) with the fixture's, after checking
	 * their shape, so the rest of the answer is compared exactly.
	 *
	 * @param array<string,mixed> $answer
	 * @return array<string,mixed>
	 */
	private function pinned( array $answer ): array {
		$pinned = self::pinned_times( $answer, (string) $this->fixture['pinnedTimes']['createdAt'], (string) $this->fixture['pinnedTimes']['resolvedAt'] );
		self::assertNotSame( $answer, $pinned, 'The answer carries a time the server just wrote.' );
		return $pinned;
	}

	/**
	 * @param array<string,mixed> $value
	 * @return array<string,mixed>
	 */
	public static function pinned_times( array $value, string $created_at, string $resolved_at ): array {
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = self::pinned_times( $item, $created_at, $resolved_at );
			} elseif ( in_array( $key, array( 'createdAt', 'resolvedAt' ), true ) && is_string( $item ) ) {
				$time = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s\Z', $item, new DateTimeZone( 'UTC' ) );
				if ( false !== $time && abs( time() - $time->getTimestamp() ) < 60 ) {
					$value[ $key ] = 'createdAt' === $key ? $created_at : $resolved_at;
				}
			}
		}
		return $value;
	}

	/** @return array<string,mixed> */
	private function stored( string $id ): array {
		foreach ( $this->db->applications as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}
		self::fail( 'No application ' . $id . ' is stored.' );
	}

	private function signIn( int $user_id ): void {
		$GLOBALS['clm_test_current_user_id']     = $user_id;
		$GLOBALS['clm_test_auth_cookie_user_id'] = $user_id;
		$GLOBALS['clm_test_session_token']       = 'auxiliary-pioneer-session';
		$GLOBALS['current_user']                 = $GLOBALS['clm_test_users'][ $user_id ] ?? new WP_User();
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		Special_Assignments::clear_cache();
	}

	private function usePublisherDevice( ?string $participant_id = null ): void {
		$GLOBALS['clm_test_current_user_id'] = 0;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'                 => $this->fixture['applicant']['deviceId'],
				'mode'               => 'participant',
				'scopes'             => 'schedule:read assignments:self',
				'participant_id'     => $participant_id ?? $this->applicant,
				'wp_user_id'         => null,
				'platform'           => 'android',
				'access_expires_at'  => '2026-12-13 09:30:00',
				'refresh_expires_at' => '2099-01-01 00:00:00',
			)
		);
	}

	private function useAdminDevice( int $account, ?string $participant_id, ?string $scopes = null ): void {
		$scopes ??= implode( ' ', $this->fixture['meApprover']['scopes'] );
		$this->signIn( $account );
		$GLOBALS['clm_test_session_token'] = '';
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'                 => $this->fixture['meApprover']['deviceId'],
				'mode'               => 'admin',
				'scopes'             => $scopes . ( null === $participant_id ? '' : ' assignments:self' ),
				'participant_id'     => $participant_id,
				'wp_user_id'         => $account,
				'platform'           => 'android',
				'access_expires_at'  => '2026-12-13 09:30:00',
				'refresh_expires_at' => '2099-01-01 00:00:00',
			)
		);
	}

	/** @param array<string,mixed> $item */
	private function assertInboxItemLikeFixture( string $name, array $item ): void {
		$expected = $this->fixture['inbox'][ $name ];
		foreach ( array( 'kind', 'category', 'title', 'body', 'targetTab', 'occurrenceDate', 'previousDate', 'month', 'year', 'readAt' ) as $key ) {
			self::assertSame( $expected[ $key ], $item[ $key ], $name . ' ' . $key );
		}
		self::assertSame( array_keys( $expected ), array_keys( $item ), $name );
	}

	/** The route's real answer (Controller::run) equals the fixture's refusal. */
	private function assertRefusedLikeFixture( string $name, callable $call ): void {
		$expected = $this->fixture['refusals'][ $name ];
		$answer   = Controller::run( $call );
		self::assertInstanceOf( WP_Error::class, $answer, $name );
		self::assertSame( $expected['body']['code'], $answer->get_error_code(), $name );
		self::assertSame( $expected['body']['message'], $answer->get_error_message(), $name );
		self::assertSame( $expected['body']['data'], $answer->get_error_data(), $name );
		self::assertSame( $expected['status'], $answer->get_error_data()['status'], $name );
	}

	private function assertRefused( int $status, string $code, callable $call, string $message = '' ): void {
		$answer = Controller::run( $call );
		self::assertInstanceOf( WP_Error::class, $answer, $message );
		self::assertSame( 'clm_' . $code, $answer->get_error_code(), $message );
		self::assertSame( $status, $answer->get_error_data()['status'], $message );
	}

	/** @return list<array<string,mixed>> */
	private function auditsNamed( string $action ): array {
		return array_values( array_filter( $this->db->audits, static fn ( array $audit ): bool => $action === $audit['action_name'] ) );
	}
}
