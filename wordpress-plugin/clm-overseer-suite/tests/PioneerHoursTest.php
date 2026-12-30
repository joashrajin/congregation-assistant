<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Audit;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Pioneer_Hours;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Rest\Controller;
use PHPUnit\Framework\TestCase;

/**
 * In-memory wpdb double for a regular pioneer's own hours: the publisher
 * rows, the pioneer_hours table and the few reads GET /me makes around them.
 */
final class PioneerHoursWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var array<string,array<string,mixed>> Publisher rows by id. */
	public array $participants = array();
	/** @var list<array<string,mixed>> Rows of pioneer_hours. */
	public array $hours = array();
	/** @var list<array<string,mixed>> Rows of pioneer_hours_goals. */
	public array $goals = array();
	/** @var list<array<string,mixed>> Rows of auxiliary_pioneer_applications. */
	public array $applications = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<string> Every statement, in order. */
	public array $queries = array();
	/** A statement whose text contains this fails, as a database error would. */
	public ?string $failQuery  = null;
	public bool $deviceRevoked = false;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'hours_' . count( $this->prepared );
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
		if ( 'SELECT COALESCE(SUM(credit_minutes), 0) FROM %i WHERE participant_id = %s AND service_date >= %s AND service_date <= %s AND service_date <> %s' === $query ) {
			$sum = 0;
			foreach ( $this->hours as $row ) {
				if ( $row['participant_id'] === $args[1] && $row['service_date'] >= $args[2] && $row['service_date'] <= $args[3] && $row['service_date'] !== $args[4] ) {
					$sum += (int) $row['credit_minutes'];
				}
			}
			// MySQL hands numbers back as strings.
			return (string) $sum;
		}
		return null;
	}

	/** @return list<mixed>|null */
	public function get_col( string $token ): ?array {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( 'SELECT service_date FROM %i WHERE participant_id = %s AND minutes > 0 AND service_date >= %s AND service_date <= %s ORDER BY service_date LIMIT %d' === $query ) {
			$dates = array();
			foreach ( $this->hours as $row ) {
				if ( $row['participant_id'] === $args[1] && (int) $row['minutes'] > 0 && $row['service_date'] >= $args[2] && $row['service_date'] <= $args[3] ) {
					$dates[] = (string) $row['service_date'];
				}
			}
			sort( $dates );
			return array_slice( $dates, 0, (int) $args[4] );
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
			'SELECT id, first_name, last_name FROM %i WHERE id = %s' === $query
			|| 'SELECT active, leave_date, pioneer_status, is_continuous_auxiliary, continuous_auxiliary_since FROM %i WHERE id = %s' === $query
			|| 'SELECT * FROM %i WHERE id = %s FOR UPDATE' === $query
		) {
			$row = $this->participants[ (string) $args[1] ] ?? null;
			return null === $row ? null : array( 'id' => (string) $args[1] ) + $row;
		}
		if ( 'SELECT id, minutes, credit_minutes, credit_kind, note_encrypted FROM %i WHERE participant_id = %s AND service_date = %s FOR UPDATE' === $query ) {
			foreach ( $this->hours as $row ) {
				if ( $row['participant_id'] === $args[1] && $row['service_date'] === $args[2] ) {
					return $row;
				}
			}
		}
		if ( 'SELECT id, goal_hours FROM %i WHERE participant_id = %s AND year = %d AND month = %d FOR UPDATE' === $query ) {
			foreach ( $this->goals as $row ) {
				if ( $row['participant_id'] === $args[1] && (int) $row['year'] === (int) $args[2] && (int) $row['month'] === (int) $args[3] ) {
					return $row;
				}
			}
		}
		return null;
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( 'SELECT id, service_date, minutes, credit_minutes, note_encrypted FROM %i WHERE participant_id = %s AND service_date >= %s AND service_date <= %s ORDER BY service_date FOR UPDATE' === $query ) {
			$rows = array_values(
				array_filter(
					$this->hours,
					static fn( array $row ): bool => $row['participant_id'] === $args[1] && $row['service_date'] >= $args[2] && $row['service_date'] <= $args[3]
				)
			);
			usort( $rows, static fn( array $a, array $b ): int => strcmp( $a['service_date'], $b['service_date'] ) );
			return $rows;
		}
		if ( $this->fails( $query ) ) {
			return null;
		}
		if ( str_starts_with( $query, "SELECT participant_id, year, month FROM %i WHERE status = 'approved' AND participant_id IN (" ) ) {
			$id_count = substr_count( explode( 'AND (year', $query )[0], '%s' );
			$ids      = array_map( 'strval', array_slice( $args, 1, $id_count ) );
			$period_part = explode( 'LIMIT', explode( 'IN (', $query )[2] )[0];
			$period_count = substr_count( $period_part, '%d' );
			$codes    = array_map( 'intval', array_slice( $args, 1 + $id_count, $period_count ) );
			$rows     = array();
			foreach ( $this->applications as $app ) {
				$code = (int) $app['year'] * 100 + (int) $app['month'];
				if ( 'approved' === ( $app['status'] ?? '' ) && in_array( (string) $app['participant_id'], $ids, true ) && in_array( $code, $codes, true ) ) {
					$rows[] = array(
						'participant_id' => (string) $app['participant_id'],
						'year'           => (string) $app['year'],
						'month'          => (string) $app['month'],
					);
				}
			}
			return $rows;
		}
		if ( str_starts_with( $query, "SELECT participant_id, MAX(year * 100 + month) AS period FROM %i WHERE status = 'approved' AND continuous = 1 AND continuous_applied_at IS NOT NULL" ) ) {
			$ids    = array_map( 'strval', array_slice( $args, 1 ) );
			$latest = array();
			foreach ( $this->applications as $app ) {
				if (
					'approved' === ( $app['status'] ?? '' )
					&& 1 === (int) ( $app['continuous'] ?? 0 )
					&& null !== ( $app['continuous_applied_at'] ?? null )
					&& in_array( (string) $app['participant_id'], $ids, true )
				) {
					$pid  = (string) $app['participant_id'];
					$code = (int) $app['year'] * 100 + (int) $app['month'];
					if ( ! isset( $latest[ $pid ] ) || $code > $latest[ $pid ] ) {
						$latest[ $pid ] = $code;
					}
				}
			}
			$rows = array();
			foreach ( $latest as $pid => $code ) {
				$rows[] = array(
					'participant_id' => $pid,
					'period'         => (string) $code,
				);
			}
			return $rows;
		}
		if ( str_starts_with( $query, 'SELECT year, month, goal_hours FROM %i WHERE participant_id = %s AND (year * 100 + month) IN (' ) ) {
			$pid   = (string) $args[1];
			$codes = array_map( 'intval', array_slice( $args, 2 ) );
			$rows  = array();
			foreach ( $this->goals as $row ) {
				$code = (int) $row['year'] * 100 + (int) $row['month'];
				if ( $row['participant_id'] === $pid && in_array( $code, $codes, true ) ) {
					$rows[] = array(
						'year'       => (string) $row['year'],
						'month'      => (string) $row['month'],
						'goal_hours' => (string) $row['goal_hours'],
					);
				}
			}
			return $rows;
		}
		if ( 'SELECT id, service_date, minutes, credit_minutes, credit_kind, note_encrypted FROM %i WHERE participant_id = %s AND service_date >= %s AND service_date <= %s ORDER BY service_date LIMIT %d' !== $query ) {
			return array();
		}
		$rows = array_values(
			array_filter(
				$this->hours,
				static fn ( array $row ): bool => $row['participant_id'] === $args[1] && $row['service_date'] >= $args[2] && $row['service_date'] <= $args[3]
			)
		);
		usort( $rows, static fn ( array $a, array $b ): int => $a['service_date'] <=> $b['service_date'] );
		// MySQL hands numbers back as strings.
		return array_map(
			static fn ( array $row ): array => array(
				'minutes'        => (string) $row['minutes'],
				'credit_minutes' => (string) $row['credit_minutes'],
			) + $row,
			array_slice( $rows, 0, (int) $args[4] )
		);
	}

	public function query( string $token ): int|false {
		[ 'query' => $query, 'args' => $args ] = $this->statement( $token );
		if ( $this->fails( $query ) ) {
			return false;
		}
		if ( 'DELETE FROM %i WHERE service_date < %s' === $query ) {
			$before      = count( $this->hours );
			$this->hours = array_values( array_filter( $this->hours, static fn ( array $row ): bool => $row['service_date'] >= $args[1] ) );
			return $before - count( $this->hours );
		}
		if ( 'DELETE FROM %i WHERE (year * 100 + month) < %d' === $query ) {
			$before      = count( $this->goals );
			$cutoff      = (int) $args[1];
			$this->goals = array_values(
				array_filter(
					$this->goals,
					static fn ( array $row ): bool => ( (int) $row['year'] * 100 + (int) $row['month'] ) >= $cutoff
				)
			);
			return $before - count( $this->goals );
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
			$this->audits[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_pioneer_hours' ) ) {
			$this->queries[] = 'INSERT pioneer_hours';
			if ( $this->fails( 'INSERT pioneer_hours' ) ) {
				return false;
			}
			foreach ( $this->hours as $row ) {
				if ( $row['participant_id'] === $data['participant_id'] && $row['service_date'] === $data['service_date'] ) {
					$this->last_error = "Duplicate entry for key 'uniq_participant_day'";
					return false;
				}
			}
			$this->hours[] = $data;
		}
		if ( str_ends_with( $table, 'clm_pioneer_hours_goals' ) ) {
			$this->queries[] = 'INSERT pioneer_hours_goals';
			if ( $this->fails( 'INSERT pioneer_hours_goals' ) ) {
				return false;
			}
			foreach ( $this->goals as $row ) {
				if ( $row['participant_id'] === $data['participant_id'] && (int) $row['year'] === (int) $data['year'] && (int) $row['month'] === (int) $data['month'] ) {
					$this->last_error = "Duplicate entry for key 'uniq_participant_period'";
					return false;
				}
			}
			$this->goals[] = $data;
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
		$this->queries[]  = 'UPDATE ' . $table;
		if ( str_ends_with( $table, 'clm_pioneer_hours_goals' ) ) {
			if ( $this->fails( 'UPDATE pioneer_hours_goals' ) ) {
				return false;
			}
			$changed = 0;
			foreach ( $this->goals as $index => $row ) {
				if ( $row['id'] === $where['id'] ) {
					$this->goals[ $index ] = $data + $row;
					++$changed;
				}
			}
			return $changed;
		}
		if ( ! str_ends_with( $table, 'clm_pioneer_hours' ) || $this->fails( 'UPDATE pioneer_hours' ) ) {
			return str_ends_with( $table, 'clm_pioneer_hours' ) ? false : 1;
		}
		$changed = 0;
		foreach ( $this->hours as $index => $row ) {
			if ( $row['id'] === $where['id'] ) {
				$this->hours[ $index ] = $data + $row;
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
		$this->queries[]  = 'DELETE ' . $table;
		if ( str_ends_with( $table, 'clm_pioneer_hours_goals' ) ) {
			if ( $this->fails( 'DELETE pioneer_hours_goals' ) ) {
				return false;
			}
			$before      = count( $this->goals );
			$this->goals = array_values(
				array_filter(
					$this->goals,
					static function ( array $row ) use ( $where ): bool {
						foreach ( $where as $column => $value ) {
							if ( $row[ $column ] !== $value ) {
								return true;
							}
						}
						return false;
					}
				)
			);
			return $before - count( $this->goals );
		}
		if ( ! str_ends_with( $table, 'clm_pioneer_hours' ) ) {
			return 0;
		}
		if ( $this->fails( 'DELETE pioneer_hours' ) ) {
			return false;
		}
		$before      = count( $this->hours );
		$this->hours = array_values(
			array_filter(
				$this->hours,
				static function ( array $row ) use ( $where ): bool {
					foreach ( $where as $column => $value ) {
						if ( $row[ $column ] !== $value ) {
							return true;
						}
					}
					return false;
				}
			)
		);
		return $before - count( $this->hours );
	}
}

final class PioneerHoursTest extends TestCase {
	private const SECRETARY = 991401;

	private PioneerHoursWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;
	/** @var array<string,mixed> */
	private array $originalGlobals = array();
	/** @var array<int,list<int>> */
	private array $originalAccessCache = array();
	private string $pioneer;

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_ssl', 'clm_test_session_token', 'clm_test_auth_cookie_user_id', 'clm_test_user_meta', 'clm_test_options', 'clm_test_now', 'clm_test_timezone', 'clm_test_actions', 'clm_test_uuid_counter', 'current_user' ) as $key ) {
			$this->originalGlobals[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$cache                     = new ReflectionProperty( Access::class, 'group_cache' );
		$this->originalAccessCache = $cache->getValue();
		$cache->setValue( null, array() );
		$this->fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-pioneer-hours-v1.json' ), true, 64, JSON_THROW_ON_ERROR );
		$this->pioneer = (string) $this->fixture['meEligible']['participant']['participantId'];

		$this->db               = new PioneerHoursWpdb();
		$this->db->participants = array(
			$this->pioneer => $this->participant( 'Ruth', 'Moyo', 'regular' ),
			'p-special'    => $this->participant( 'Sipho', 'Zulu', 'special' ),
			'p-missionary' => $this->participant( 'Thabo', 'Nkosi', 'field_missionary' ),
			'p-publisher'  => $this->participant( 'Anele', 'Dube', 'none' ),
			'p-inactive'   => $this->participant( 'Ivan', 'Quiet', 'regular', 0 ),
			'p-left'       => $this->participant( 'Lena', 'Past', 'regular', 1, '2026-12-12' ),
			'p-leaving'    => $this->participant( 'Lebo', 'Soon', 'regular', 1, '2026-12-13' ),
		);
		$GLOBALS['wpdb']                  = $this->db;
		$GLOBALS['clm_test_now']          = $this->fixture['today'] . ' 08:30:00';
		$GLOBALS['clm_test_timezone']     = $this->fixture['timezone'];
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$GLOBALS['clm_test_user_meta']    = array();
		unset( $GLOBALS['clm_test_options'][ Installer::BOOTSTRAP_ACCESS_OPTION ] );
		$GLOBALS['clm_test_users'][ self::SECRETARY ] = new WP_User( self::SECRETARY, array( Capabilities::ROLE_SECRETARY ), array( Capabilities::ROLE_SECRETARY => true ) + array_fill_keys( Capabilities::secretary_defaults(), true ) );
		foreach ( $this->fixture['storedEntries'] as $index => $entry ) {
			$this->store( $this->pioneer, $entry, 'fixture-' . $index );
		}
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

	// ---- the contract ----------------------------------------------------------------

	public function test_the_fixture_states_the_limits_and_routes_the_server_uses(): void {
		self::assertSame( Pioneer_Hours::CONTRACT_VERSION, $this->fixture['contractVersion'] );
		self::assertSame(
			array(
				'maxMinutes'                => Pioneer_Hours::MAX_MINUTES,
				'noteMaxLength'             => Pioneer_Hours::NOTE_MAX_LENGTH,
				'yearGoalHours'             => Pioneer_Hours::YEAR_GOAL_HOURS,
				'monthGoalHours'            => Pioneer_Hours::MONTH_GOAL_HOURS,
				'monthCreditLimitHours'     => Pioneer_Hours::MONTH_CREDIT_LIMIT_HOURS,
				'auxiliaryMonthGoalHours'   => Pioneer_Hours::AUXILIARY_MONTH_GOAL_HOURS,
				'auxiliaryMonthGoalOptions' => Pioneer_Hours::AUXILIARY_MONTH_GOAL_OPTIONS,
			),
			$this->fixture['limits']
		);
		self::assertSame( 1440, Pioneer_Hours::MAX_MINUTES );
		self::assertSame( 190, Pioneer_Hours::NOTE_MAX_LENGTH );
		self::assertSame( 600, Pioneer_Hours::YEAR_GOAL_HOURS );
		self::assertSame( 50, Pioneer_Hours::MONTH_GOAL_HOURS );
		self::assertSame( 55, Pioneer_Hours::MONTH_CREDIT_LIMIT_HOURS );
		self::assertSame( Pioneer_Hours::INPUT_KEYS, array_keys( $this->fixture['saveRequest']['body'] ) );
		self::assertSame( Pioneer_Hours::INPUT_KEYS, array_keys( $this->fixture['saveCreditRequest']['body'] ) );
		self::assertSame( array( 'minutes', 'creditMinutes', 'creditKind', 'note' ), Pioneer_Hours::INPUT_KEYS );
		self::assertSame(
			array(
				'me'     => array(
					'method' => 'GET',
					'path'   => '/clm-mobile/v1/me',
				),
				'read'   => array(
					'method' => 'GET',
					'path'   => '/clm-mobile/v1/pioneer-hours',
					'query'  => array( 'serviceYear', 'auxiliary', 'totals' ),
				),
				'save'   => array(
					'method'   => 'PUT',
					'path'     => '/clm-mobile/v1/pioneer-hours/{date}',
					'bodyKeys' => Pioneer_Hours::INPUT_KEYS,
				),
				'delete'   => array(
					'method'   => 'DELETE',
					'path'     => '/clm-mobile/v1/pioneer-hours/{date}',
					'bodyKeys' => array(),
				),
				'carryForward' => array(
					'method'   => 'POST',
					'path'     => '/clm-mobile/v1/pioneer-hours/carry-forward',
					'bodyKeys' => Pioneer_Hours::CARRY_FORWARD_INPUT_KEYS,
				),
				'saveGoal' => array(
					'method'   => 'PUT',
					'path'     => '/clm-mobile/v1/pioneer-hours/goal/{period}',
					'bodyKeys' => Pioneer_Hours::GOAL_INPUT_KEYS,
				),
			),
			$this->fixture['routes']
		);
		self::assertSame( 'assignments:self', $this->fixture['scope'] );
	}

	public function test_the_routes_reuse_assignments_self_and_add_no_scope(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertSame( 1, preg_match( "#self::mobile_route\\(\\s*'/pioneer-hours',\\s*'GET',\\s*'assignments:self',#", $routes ) );
		self::assertSame( 1, preg_match( "#self::mobile_route\\(\\s*'/pioneer-hours/\\(\\?P<date>\\\\d\\{4\\}-\\\\d\\{2\\}-\\\\d\\{2\\}\\)',\\s*'PUT',\\s*'assignments:self',#", $routes ) );
		self::assertSame( 1, preg_match( "#self::mobile_route\\(\\s*'/pioneer-hours/\\(\\?P<date>\\\\d\\{4\\}-\\\\d\\{2\\}-\\\\d\\{2\\}\\)',\\s*'DELETE',\\s*'assignments:self',#", $routes ) );
		self::assertSame( 1, preg_match( "#self::mobile_route\\(\\s*'/pioneer-hours/carry-forward',\\s*'POST',\\s*'assignments:self',#", $routes ) );
		self::assertStringContainsString( "Controller::body( \$request, array( 'minutes', 'creditMinutes', 'creditKind', 'note' ), 2048 )", $routes );
		self::assertStringContainsString( "Mobile::pioneer_hours( \$request->get_param( 'serviceYear' ), \$request->get_param( 'auxiliary' ), \$request->get_param( 'totals' ) )", (string) preg_replace( '/\s+/', ' ', $routes ) );
		self::assertSame( 1, preg_match( "#self::mobile_route\\(\\s*'/pioneer-hours/goal/\\(\\?P<period>\\\\d\\{4\\}-\\\\d\\{2\\}\\)',\\s*'PUT',\\s*'assignments:self',#", $routes ) );
		self::assertStringContainsString( "Controller::body( \$request, array( 'goalHours' ), 512 )", $routes );

		// A new scope would disconnect every app already installed.
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		preg_match_all( "/'([a-z]+(?:-[a-z]+)*:[a-z:-]+)'/", $mobile . $routes, $scopes );
		self::assertContains( 'assignments:self', $scopes[1] );
		foreach ( array_unique( $scopes[1] ) as $scope ) {
			self::assertStringNotContainsString( 'pioneer', $scope );
			self::assertStringNotContainsString( 'hours', $scope );
		}
		foreach ( array( $this->fixture['meEligible']['scopes'], $this->fixture['meNotEligible']['scopes'], $this->fixture['meAuxiliary']['scopes'], $this->fixture['meAuxiliaryReadOnly']['scopes'] ) as $scopes_sent ) {
			self::assertSame( array( 'schedule:read', 'assignments:self' ), $scopes_sent );
		}
	}

	// ---- GET /me ---------------------------------------------------------------------

	public function test_me_says_pioneer_hours_only_for_a_current_regular_pioneer(): void {
		$me = Mobile::me();
		foreach ( $this->fixture['meEligible'] as $key => $value ) {
			self::assertSame( $value, $me[ $key ], $key );
		}
		self::assertTrue( $me['pioneerHours'] );

		self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', $me, 'A regular pioneer never gets the auxiliary key.' );
		foreach ( array( 'p-special', 'p-missionary', 'p-publisher', 'p-inactive', 'p-left' ) as $other ) {
			$this->usePublisherDevice( $other );
			self::assertArrayNotHasKey( 'pioneerHours', Mobile::me(), $other . ': left out, never false.' );
			self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', Mobile::me(), $other . ': left out, never false.' );
		}
		self::assertArrayNotHasKey( 'pioneerHours', $this->fixture['meNotEligible'] );
		$this->usePublisherDevice( 'p-publisher' );
		$me = Mobile::me();
		foreach ( $this->fixture['meNotEligible'] as $key => $value ) {
			self::assertSame( $value, $me[ $key ], $key );
		}

		// Someone leaving today is still a publisher today.
		$this->usePublisherDevice( 'p-leaving' );
		self::assertTrue( Mobile::me()['pioneerHours'] );
	}

	public function test_an_administrator_device_linked_to_a_regular_pioneer_gets_it_too(): void {
		$this->useAdminDevice( $this->pioneer );
		self::assertTrue( Mobile::me()['pioneerHours'] );
		self::assertSame( $this->fixture['overview'], Mobile::pioneer_hours() );

		$this->useAdminDevice( null );
		self::assertArrayNotHasKey( 'pioneerHours', Mobile::me() );
		$this->assertRefusedLikeFixture( 'noPerson', static fn () => Mobile::pioneer_hours() );
		$body = $this->fixture['saveRequest']['body'];
		$date = $this->fixture['saveRequest']['date'];
		$this->assertRefusedLikeFixture( 'noPerson', static fn () => Mobile::save_pioneer_hours( $date, $body ) );
		$this->assertRefusedLikeFixture( 'noPerson', static fn () => Mobile::delete_pioneer_hours( $date ) );
	}

	public function test_me_still_answers_when_the_pioneer_cannot_be_read(): void {
		$logged = array();
		add_action(
			'clm_overseer_internal_error',
			static function ( string $area, string $detail ) use ( &$logged ): void {
				$logged[] = array( $area, $detail );
			},
			10,
			2
		);
		$this->db->failQuery = 'SELECT active, leave_date, pioneer_status';
		$me                  = Mobile::me();
		self::assertArrayNotHasKey( 'pioneerHours', $me );
		self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', $me );
		self::assertSame( $this->fixture['meEligible']['deviceId'], $me['deviceId'] );
		self::assertContains( array( 'mobile_me', 'pioneer_hours_unreadable' ), $logged );
	}

	// ---- GET /pioneer-hours ----------------------------------------------------------

	public function test_the_service_year_is_exactly_the_fixture(): void {
		$overview = Mobile::pioneer_hours();
		self::assertSame( $this->fixture['overview'], $overview );
		self::assertSame( $overview, Mobile::pioneer_hours( '2027' ), 'The query string names the year as text.' );
		self::assertSame( $overview, Mobile::pioneer_hours( '' ) );

		self::assertSame( array( 'contractVersion', 'eligible', 'serviceYear', 'serviceYears', 'yearGoalHours', 'monthGoalHours', 'monthCreditLimitHours', 'creditKinds', 'today', 'months', 'totalMinutes', 'totalCreditMinutes' ), array_keys( $overview ) );
		self::assertSame( 55, $overview['monthCreditLimitHours'] );
		self::assertSame( 2027, $overview['serviceYear'] );
		self::assertSame( array( 2027, 2026 ), $overview['serviceYears'] );
		self::assertSame( $this->fixture['today'], $overview['today'] );
		self::assertCount( 12, $overview['months'] );
		self::assertSame( array( 9, 10, 11, 12, 1, 2, 3, 4, 5, 6, 7, 8 ), array_column( $overview['months'], 'month' ) );
		self::assertSame( array( 2026, 2026, 2026, 2026, 2027, 2027, 2027, 2027, 2027, 2027, 2027, 2027 ), array_column( $overview['months'], 'year' ) );
		$minutes = 0;
		$credit  = 0;
		foreach ( $overview['months'] as $month ) {
			self::assertSame( array( 'year', 'month', 'minutes', 'creditMinutes', 'entries' ), array_keys( $month ) );
			self::assertSame( $month['minutes'], array_sum( array_column( $month['entries'], 'minutes' ) ) );
			self::assertSame( $month['creditMinutes'], array_sum( array_column( $month['entries'], 'creditMinutes' ) ) );
			$dates  = array_column( $month['entries'], 'date' );
			$sorted = $dates;
			sort( $sorted );
			self::assertSame( $sorted, $dates, 'Days in order.' );
			foreach ( $month['entries'] as $entry ) {
				self::assertSame( array( 'date', 'minutes', 'creditMinutes', 'creditKind', 'note' ), array_keys( $entry ) );
				self::assertIsInt( $entry['minutes'] );
				self::assertIsInt( $entry['creditMinutes'] );
				if ( 0 === $entry['creditMinutes'] ) {
					self::assertNull( $entry['creditKind'], 'No credit time, no assignment.' );
				} else {
					self::assertArrayHasKey( $entry['creditKind'], Pioneer_Hours::CREDIT_KINDS, 'Credit time always says what it was for.' );
				}
				self::assertIsString( $entry['note'], 'An empty note is "", never null.' );
				self::assertSame( sprintf( '%04d-%02d', $month['year'], $month['month'] ), substr( $entry['date'], 0, 7 ) );
			}
			$minutes += $month['minutes'];
			$credit  += $month['creditMinutes'];
		}
		self::assertSame( $minutes, $overview['totalMinutes'] );
		self::assertSame( $credit, $overview['totalCreditMinutes'] );
	}

	public function test_last_service_year_can_be_read_and_no_other(): void {
		$previous = Mobile::pioneer_hours( 2026 );
		self::assertSame( $this->fixture['overviewPreviousYear'], $previous );
		self::assertSame( 2026, $previous['serviceYear'] );
		self::assertSame( array( 2027, 2026 ), $previous['serviceYears'] );
		self::assertSame( array( 2025, 9 ), array( $previous['months'][0]['year'], $previous['months'][0]['month'] ) );
		self::assertSame( array( 2026, 8 ), array( $previous['months'][11]['year'], $previous['months'][11]['month'] ) );

		foreach ( array( 2025, 2028, '2025' ) as $closed ) {
			$this->assertRefusedLikeFixture( 'yearOutOfRange', static fn () => Mobile::pioneer_hours( $closed ) );
		}
		$this->assertRefused( 400, 'invalid_request', static fn () => Mobile::pioneer_hours( 'this year' ) );

		// On 1 September the year that was current becomes last year.
		$GLOBALS['clm_test_now'] = '2027-09-01 00:10:00';
		self::assertSame( array( 2028, 2027 ), Mobile::pioneer_hours()['serviceYears'] );
		self::assertSame( 2028, Mobile::pioneer_hours()['serviceYear'] );
		$this->assertRefusedLikeFixture( 'yearOutOfRange', static fn () => Mobile::pioneer_hours( 2026 ) );
	}

	public function test_the_congregation_s_date_decides_today_and_the_service_year(): void {
		// 31 August, 23:30 in Johannesburg is still 31 August there, while UTC is 21:30.
		$GLOBALS['clm_test_now'] = '2027-08-31 23:30:00';
		$overview                = Mobile::pioneer_hours();
		self::assertSame( '2027-08-31', $overview['today'] );
		self::assertSame( 2027, $overview['serviceYear'] );
	}

	public function test_anyone_but_a_current_regular_pioneer_is_told_only_that(): void {
		foreach ( array( 'p-special', 'p-missionary', 'p-publisher', 'p-inactive', 'p-left' ) as $other ) {
			$this->usePublisherDevice( $other );
			self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours(), $other );
			self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( 2026 ), $other );
			// Not even a refused year says more.
			self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( 1999 ), $other );
		}
		self::assertSame(
			array(
				'contractVersion' => 1,
				'eligible'        => false,
			),
			$this->fixture['notEligible']
		);

		// Entries kept from when they were a regular pioneer are not shown either
		// to a client that does not ask for the auxiliary answer.
		$this->db->participants[ $this->pioneer ]['pioneer_status'] = 'none';
		$this->usePublisherDevice();
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours() );
		self::assertArrayNotHasKey( 'pioneerHours', Mobile::me() );

		// A client that asks sees the kept time in the ministry as read-only
		// months: never the credit time, and no month can be written.
		self::assertTrue( Mobile::me()['pioneerHoursAuxiliary'] );
		$kept = Mobile::pioneer_hours( null, '1' );
		self::assertSame( 'auxiliary', $kept['mode'] );
		self::assertSame( array( 2027, 2026 ), $kept['serviceYears'] );
		foreach ( $kept['months'] as $month ) {
			self::assertFalse( $month['approved'] );
			self::assertSame( array() !== $month['entries'], $month['readOnly'] ?? false );
			self::assertSame( 0, $month['creditMinutes'] );
			foreach ( $month['entries'] as $entry ) {
				self::assertGreaterThan( 0, $entry['minutes'] );
				self::assertSame( 0, $entry['creditMinutes'] );
				self::assertNull( $entry['creditKind'] );
			}
		}
		// December 2026 of storedEntries: the 2nd has time, the 5th has credit only and is not sent.
		self::assertSame( array( '2026-12-02' ), array_column( $kept['months'][3]['entries'], 'date' ) );
		self::assertSame( 240 + 180 + 300 + 210 + 120, $kept['totalMinutes'] );
		self::assertSame( 0, $kept['totalCreditMinutes'] );
	}

	public function test_a_pioneer_reads_only_their_own_log(): void {
		$this->db->participants['p-other'] = $this->participant( 'Naledi', 'Khumalo', 'regular' );
		$this->store(
			'p-other',
			array(
				'date'          => '2026-12-01',
				'minutes'       => 999,
				'creditMinutes' => 0,
				'note'          => 'Someone else',
			),
			'other-1'
		);
		self::assertSame( $this->fixture['overview'], Mobile::pioneer_hours() );
		$this->usePublisherDevice( 'p-other' );
		$other = Mobile::pioneer_hours();
		self::assertSame( 999, $other['totalMinutes'] );
		self::assertStringNotContainsString( 'Cart', (string) json_encode( $other ) );
	}

	// ---- PUT /pioneer-hours/{date} ---------------------------------------------------

	public function test_saving_a_day_answers_its_month_and_the_year_exactly_as_the_fixture(): void {
		$request = $this->fixture['saveRequest'];
		$answer  = Mobile::save_pioneer_hours( $request['date'], $request['body'] );
		self::assertSame( $this->fixture['saveResponse'], $answer );
		self::assertSame( array( 'contractVersion', 'serviceYear', 'today', 'month', 'totalMinutes', 'totalCreditMinutes' ), array_keys( $answer ) );
		self::assertSame( $this->fixture['today'], $answer['today'] );
		self::assertSame( $this->fixture['overview']['totalMinutes'] + $request['body']['minutes'], $answer['totalMinutes'] );

		$stored = $this->storedFor( $this->pioneer, $request['date'] );
		self::assertSame( array( 'id', 'participant_id', 'service_date', 'minutes', 'credit_minutes', 'credit_kind', 'note_encrypted', 'created_at', 'updated_at' ), array_keys( $stored ) );
		self::assertSame( $request['body']['minutes'], $stored['minutes'] );
		self::assertSame( $request['body']['creditMinutes'], $stored['credit_minutes'] );
		self::assertNull( $stored['credit_kind'], 'A day with no credit time stores no assignment.' );
		self::assertStringNotContainsString( $request['body']['note'], (string) $stored['note_encrypted'], 'The note is encrypted at rest.' );
		self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $stored['created_at'] );

		// The whole year then shows it.
		$overview = Mobile::pioneer_hours();
		self::assertSame( $answer['month'], $overview['months'][3] );
		self::assertSame( $answer['totalMinutes'], $overview['totalMinutes'] );
		self::assertSame( $answer['totalCreditMinutes'], $overview['totalCreditMinutes'] );
	}

	public function test_saving_a_day_again_replaces_it_and_the_same_values_write_nothing(): void {
		$request = $this->fixture['saveRequest'];
		Mobile::save_pioneer_hours( $request['date'], $request['body'] );
		$first = $this->storedFor( $this->pioneer, $request['date'] );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.save' ) );

		// The same day with the same values, for example after a lost answer.
		self::assertSame( $this->fixture['saveResponse'], Mobile::save_pioneer_hours( $request['date'], $request['body'] ) );
		self::assertSame( $first, $this->storedFor( $this->pioneer, $request['date'] ), 'Nothing was written.' );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.save' ) );

		// Other values replace the day: one entry per day.
		$changed = Mobile::save_pioneer_hours(
			$request['date'],
			array(
				'minutes'       => 45,
				'creditMinutes' => 30,
				'creditKind'    => 'school',
				'note'          => '',
			)
		);
		$entries = array_values( array_filter( $changed['month']['entries'], static fn ( array $entry ): bool => $entry['date'] === $request['date'] ) );
		self::assertSame(
			array(
				array(
					'date'          => $request['date'],
					'minutes'       => 45,
					'creditMinutes' => 30,
					'creditKind'    => 'school',
					'note'          => '',
				),
			),
			$entries
		);
		$second = $this->storedFor( $this->pioneer, $request['date'] );
		self::assertSame( $first['id'], $second['id'] );
		self::assertNull( $second['note_encrypted'], 'An empty note stores nothing.' );
		self::assertCount( 2, $this->auditsNamed( 'pioneer_hours.save' ) );
		self::assertCount( count( $this->fixture['storedEntries'] ) + 1, $this->db->hours );
		self::assertStringContainsString( 'UNIQUE KEY uniq_participant_day (participant_id,service_date)', (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' ) );
	}

	public function test_time_alone_credit_alone_and_a_note_in_any_script_are_saved(): void {
		$only_credit = Mobile::save_pioneer_hours(
			'2026-12-12',
			array(
				'minutes'       => 0,
				'creditMinutes' => 1440,
				'creditKind'    => 'bethel',
				'note'          => null,
			)
		);
		self::assertSame( '', $this->entry( $only_credit, '2026-12-12' )['note'] );
		self::assertSame( 1440, $this->entry( $only_credit, '2026-12-12' )['creditMinutes'] );
		self::assertSame( 'bethel', $this->entry( $only_credit, '2026-12-12' )['creditKind'] );

		$note  = "  Zoë’s group\t— 街頭 🙂\u{200B}\r\n second line ";
		$saved = Mobile::save_pioneer_hours(
			'2026-12-11',
			array(
				'minutes'       => 1440,
				'creditMinutes' => 0,
				'note'          => $note,
			)
		);
		self::assertSame( 'Zoë’s group — 街頭 🙂  second line', $this->entry( $saved, '2026-12-11' )['note'], 'One line of plain text, as the apps show it.' );

		$longest = str_repeat( 'é', Pioneer_Hours::NOTE_MAX_LENGTH );
		$saved   = Mobile::save_pioneer_hours(
			'2026-12-10',
			array(
				'minutes'       => 1,
				'creditMinutes' => 0,
				'note'          => $longest,
			)
		);
		self::assertSame( $longest, $this->entry( $saved, '2026-12-10' )['note'] );
	}

	public function test_the_credit_kinds_are_the_fixture_s_in_display_order(): void {
		self::assertSame(
			array(
				'ldc'      => 'LDC (construction or maintenance)',
				'bethel'   => 'Bethel service',
				'assembly' => 'Assembly or convention work',
				'school'   => 'Theocratic school',
				'hlc'      => 'Hospital Liaison Committee',
				'other'    => 'Other approved assignment',
			),
			Pioneer_Hours::CREDIT_KINDS
		);
		$sent = Mobile::pioneer_hours()['creditKinds'];
		self::assertSame( $this->fixture['creditKinds'], $sent );
		self::assertSame( array_keys( Pioneer_Hours::CREDIT_KINDS ), array_column( $sent, 'kind' ), 'The order is the order the apps show.' );
		self::assertSame( array_values( Pioneer_Hours::CREDIT_KINDS ), array_column( $sent, 'label' ) );
		self::assertSame( $sent, Mobile::pioneer_hours( 2026 )['creditKinds'] );
		foreach ( array_keys( Pioneer_Hours::CREDIT_KINDS ) as $kind ) {
			self::assertMatchesRegularExpression( '/\A[a-z_]{1,16}\z/', $kind, 'A kind fits its ascii column.' );
		}
		// The apps' own copy of the labels, and what they show for a kind from a newer plugin.
		self::assertSame( Pioneer_Hours::CREDIT_KINDS, $this->fixture['wording']['creditKinds'] );
		self::assertSame( Pioneer_Hours::CREDIT_KINDS['other'], $this->fixture['wording']['unknownCreditKind'] );
		self::assertSame( $this->fixture['refusals']['creditKindRequired']['body']['message'], $this->fixture['wording']['chooseAssignment'], 'The hint and the refusal say the same thing.' );
		// Someone who is not a regular pioneer is not sent the list either.
		self::assertArrayNotHasKey( 'creditKinds', $this->fixture['notEligible'] );
		// The answers to a save and a delete carry the day's kind, not the list.
		self::assertArrayNotHasKey( 'creditKinds', $this->fixture['saveResponse'] );
		self::assertArrayNotHasKey( 'creditKinds', $this->fixture['deleteResponse'] );
	}

	public function test_credit_hours_need_one_of_the_known_assignments(): void {
		$request = $this->fixture['saveCreditRequest'];
		$date    = (string) $request['date'];
		$answer  = Mobile::save_pioneer_hours( $date, $request['body'] );
		self::assertSame( $this->fixture['saveCreditResponse'], $answer );
		self::assertSame( 'ldc', $this->storedFor( $this->pioneer, $date )['credit_kind'] );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.save' ) );

		// The same day and the same assignment again writes nothing; another assignment is a change.
		self::assertSame( $this->fixture['saveCreditResponse'], Mobile::save_pioneer_hours( $date, $request['body'] ) );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.save' ) );
		$other = Mobile::save_pioneer_hours( $date, array( 'creditKind' => 'hlc' ) + $request['body'] );
		self::assertSame( 'hlc', $this->entry( $other, $date )['creditKind'] );
		self::assertSame( 'hlc', $this->storedFor( $this->pioneer, $date )['credit_kind'] );
		self::assertSame( $this->fixture['saveCreditResponse']['totalCreditMinutes'], $other['totalCreditMinutes'] );
		self::assertCount( 2, $this->auditsNamed( 'pioneer_hours.save' ) );

		// Every kind in the list is accepted, on the days before.
		foreach ( array_keys( Pioneer_Hours::CREDIT_KINDS ) as $index => $kind ) {
			$day   = sprintf( '2026-11-%02d', 10 + $index );
			$saved = Mobile::save_pioneer_hours(
				$day,
				array(
					'minutes'       => 0,
					'creditMinutes' => 30,
					'creditKind'    => $kind,
					'note'          => '',
				)
			);
			self::assertSame( $kind, $this->entry( $saved, $day )['creditKind'] );
		}

		// Taking the credit time away takes the assignment away: null and a missing key both store NULL.
		foreach ( array( 'null' => array( 'creditKind' => null ), 'left out' => array() ) as $name => $kind ) {
			Mobile::save_pioneer_hours( $date, $request['body'] );
			$cleared = Mobile::save_pioneer_hours(
				$date,
				$kind + array(
					'minutes'       => 60,
					'creditMinutes' => 0,
					'note'          => '',
				)
			);
			self::assertNull( $this->entry( $cleared, $date )['creditKind'], $name );
			self::assertNull( $this->storedFor( $this->pioneer, $date )['credit_kind'], $name );
			self::assertSame( 0, $this->storedFor( $this->pioneer, $date )['credit_minutes'], $name );
		}

		$before = $this->db->hours;
		$audits = count( $this->auditsNamed( 'pioneer_hours.save' ) );
		$credit = array(
			'minutes'       => 0,
			'creditMinutes' => 60,
			'note'          => '',
		);
		// Credit time with no assignment: a missing key and null are the same refusal.
		$this->assertRefusedLikeFixture( 'creditKindRequired', static fn () => Mobile::save_pioneer_hours( $date, $credit ) );
		$this->assertRefusedLikeFixture( 'creditKindRequired', static fn () => Mobile::save_pioneer_hours( $date, array( 'creditKind' => null ) + $credit ) );
		foreach ( array( 'LDC', 'ldc ', '', 'construction', 'Other approved assignment', 0, 1, true, array( 'ldc' ) ) as $unknown ) {
			$this->assertRefusedLikeFixture( 'invalidCreditKind', static fn () => Mobile::save_pioneer_hours( $date, array( 'creditKind' => $unknown ) + $credit ) );
		}
		// An assignment with no credit time is refused, not dropped without a word.
		foreach ( array( 'ldc', '', 'unknown', false ) as $kind ) {
			$this->assertRefusedLikeFixture(
				'creditKindWithoutCredit',
				static fn () => Mobile::save_pioneer_hours(
					$date,
					array(
						'minutes'       => 60,
						'creditMinutes' => 0,
						'creditKind'    => $kind,
						'note'          => '',
					)
				)
			);
		}
		// Nothing to count is said first: a day of zeros is not asked for an assignment.
		$this->assertRefusedLikeFixture(
			'empty',
			static fn () => Mobile::save_pioneer_hours(
				$date,
				array(
					'minutes'       => 0,
					'creditMinutes' => 0,
					'creditKind'    => 'ldc',
					'note'          => '',
				)
			)
		);
		self::assertSame( $before, $this->db->hours );
		self::assertCount( $audits, $this->auditsNamed( 'pioneer_hours.save' ) );
	}

	public function test_a_stored_day_with_credit_and_no_known_assignment_is_shown_as_other_and_can_be_corrected(): void {
		self::assertSame( 'other', Pioneer_Hours::UNKNOWN_CREDIT_KIND );
		self::assertArrayHasKey( Pioneer_Hours::UNKNOWN_CREDIT_KIND, Pioneer_Hours::CREDIT_KINDS );
		// Null: no kind was stored. '' and 'holiday': not a kind this version knows.
		foreach ( array( null, '', 'holiday', 'LDC', 7 ) as $kind ) {
			$this->db->hours = array();
			$this->store(
				$this->pioneer,
				array(
					'date'          => '2026-12-01',
					'minutes'       => 0,
					'creditMinutes' => 60,
					'creditKind'    => $kind,
					'note'          => 'Kept',
				),
				'broken'
			);
			$this->store(
				$this->pioneer,
				array(
					'date'          => '2026-12-02',
					'minutes'       => 120,
					'creditMinutes' => 0,
					'creditKind'    => null,
					'note'          => '',
				),
				'sound'
			);
			// The year is answered, with the day in it and its credit time counted.
			$read = Mobile::pioneer_hours();
			self::assertSame(
				array(
					'date'          => '2026-12-01',
					'minutes'       => 0,
					'creditMinutes' => 60,
					'creditKind'    => 'other',
					'note'          => 'Kept',
				),
				$read['months'][3]['entries'][0]
			);
			self::assertSame( 60, $read['months'][3]['creditMinutes'] );
			self::assertSame( 60, $read['totalCreditMinutes'] );
			self::assertSame( 120, $read['totalMinutes'] );
			// Reading does not rewrite the row.
			self::assertSame( $kind, $this->storedFor( $this->pioneer, '2026-12-01' )['credit_kind'] );
			// Another day of the same year can still be saved and removed.
			$saved = Mobile::save_pioneer_hours(
				'2026-12-03',
				array(
					'minutes'       => 30,
					'creditMinutes' => 0,
					'creditKind'    => null,
					'note'          => '',
				)
			);
			self::assertSame( 'other', $this->entry( $saved, '2026-12-01' )['creditKind'] );
			$removed = Mobile::delete_pioneer_hours( '2026-12-03' );
			self::assertSame( 'other', $this->entry( $removed, '2026-12-01' )['creditKind'] );
			// Saving the day as the app shows it stores the kind: it is a change, not a retry.
			$corrected = Mobile::save_pioneer_hours(
				'2026-12-01',
				array(
					'minutes'       => 0,
					'creditMinutes' => 60,
					'creditKind'    => 'other',
					'note'          => 'Kept',
				)
			);
			self::assertSame( 'other', $this->entry( $corrected, '2026-12-01' )['creditKind'] );
			self::assertSame( 'other', $this->storedFor( $this->pioneer, '2026-12-01' )['credit_kind'] );
			// And the pioneer can choose the real assignment.
			Mobile::save_pioneer_hours(
				'2026-12-01',
				array(
					'minutes'       => 0,
					'creditMinutes' => 60,
					'creditKind'    => 'ldc',
					'note'          => 'Kept',
				)
			);
			self::assertSame( 'ldc', $this->storedFor( $this->pioneer, '2026-12-01' )['credit_kind'] );
			self::assertSame( 'ldc', Mobile::pioneer_hours()['months'][3]['entries'][0]['creditKind'] );
		}
		// A kind left on a row with no credit time is never sent.
		$this->db->hours = array();
		$this->store(
			$this->pioneer,
			array(
				'date'          => '2026-12-01',
				'minutes'       => 60,
				'creditMinutes' => 0,
				'creditKind'    => 'ldc',
				'note'          => '',
			),
			'leftover'
		);
		self::assertNull( Mobile::pioneer_hours()['months'][3]['entries'][0]['creditKind'] );
	}

	// ---- at most 55 hours of credit in a calendar month -------------------------------

	public function test_a_month_s_credit_hours_stop_at_55_and_one_minute_more_is_refused(): void {
		// December 2026 holds 180 minutes of credit (the 5th). Two full days bring it to 3060.
		$this->saveCredit( '2026-12-01', 1440 );
		$this->saveCredit( '2026-12-03', 1440 );
		$writes = count( $this->auditsNamed( 'pioneer_hours.save' ) );
		$before = $this->db->hours;

		// One minute over, on a new day: refused in the fixture's words, nothing written.
		$this->assertRefusedLikeFixture( 'creditLimit', fn (): array => $this->saveCredit( '2026-12-04', 241 ) );
		self::assertSame( 'clm_pioneer_hours_credit_limit', $this->fixture['refusals']['creditLimit']['body']['code'] );
		self::assertSame( 409, $this->fixture['refusals']['creditLimit']['status'] );
		self::assertSame( 'Credit hours cannot be more than 55 hours in a month.', $this->fixture['refusals']['creditLimit']['body']['message'] );
		self::assertSame( $before, $this->db->hours );
		self::assertCount( $writes, $this->auditsNamed( 'pioneer_hours.save' ) );

		// Exactly 55 hours is allowed.
		$answer = $this->saveCredit( '2026-12-04', 240 );
		self::assertSame( Pioneer_Hours::MONTH_CREDIT_LIMIT_HOURS * 60, $answer['month']['creditMinutes'] );
		self::assertSame( 3300, $answer['month']['creditMinutes'] );

		// The month is full: any credit on another day is refused, time in the ministry is not.
		$this->assertRefusedLikeFixture( 'creditLimit', fn (): array => $this->saveCredit( '2026-12-06', 1 ) );
		$ministry = Mobile::save_pioneer_hours(
			'2026-12-06',
			array(
				'minutes'       => 1440,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => '',
			)
		);
		self::assertSame( 3300, $ministry['month']['creditMinutes'] );
		self::assertSame( 120 + 1440, $ministry['month']['minutes'], 'Field service hours have no limit.' );
		// The assignment does not matter: the limit is for the month, not per kind.
		$this->assertRefusedLikeFixture( 'creditLimit', fn (): array => $this->saveCredit( '2026-12-07', 1, 'hlc' ) );
	}

	public function test_editing_a_day_counts_only_the_other_days_of_the_month(): void {
		$this->saveCredit( '2026-12-01', 1440 );
		$this->saveCredit( '2026-12-03', 1440 );
		$this->saveCredit( '2026-12-04', 200 );
		// 180 + 1440 + 1440 + 200 = 3260. The 4th can grow to 240: its own 200 is replaced, not added.
		$answer = $this->saveCredit( '2026-12-04', 240, 'bethel' );
		self::assertSame( 3300, $answer['month']['creditMinutes'] );
		self::assertSame( 'bethel', $this->entry( $answer, '2026-12-04' )['creditKind'] );
		$this->assertRefusedLikeFixture( 'creditLimit', fn (): array => $this->saveCredit( '2026-12-04', 241, 'bethel' ) );
		self::assertSame( 240, $this->storedFor( $this->pioneer, '2026-12-04' )['credit_minutes'] );

		// At the limit the same day can still be sent again, change its hours, its assignment and its note.
		$audits = count( $this->auditsNamed( 'pioneer_hours.save' ) );
		self::assertSame( $answer, $this->saveCredit( '2026-12-04', 240, 'bethel' ) );
		self::assertCount( $audits, $this->auditsNamed( 'pioneer_hours.save' ), 'The same values write nothing.' );
		$changed = Mobile::save_pioneer_hours(
			'2026-12-04',
			array(
				'minutes'       => 90,
				'creditMinutes' => 240,
				'creditKind'    => 'school',
				'note'          => 'Pioneer school',
			)
		);
		self::assertSame( 3300, $changed['month']['creditMinutes'] );
		self::assertSame( 'school', $this->entry( $changed, '2026-12-04' )['creditKind'] );

		// Moving credit from one day to another: lower the one first, then the other fits.
		$this->saveCredit( '2026-12-01', 1400 );
		self::assertSame( 3300, $this->saveCredit( '2026-12-08', 40 )['month']['creditMinutes'] );
		// Deleting a day frees its credit.
		Mobile::delete_pioneer_hours( '2026-12-08' );
		self::assertSame( 3300, $this->saveCredit( '2026-12-09', 40 )['month']['creditMinutes'] );
	}

	public function test_less_credit_is_always_accepted_when_the_stored_month_is_already_over(): void {
		// Rows from before the rule, or written past it: 4 x 1000 = 4000 minutes in November 2026.
		foreach ( array( '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05' ) as $index => $date ) {
			$this->store(
				$this->pioneer,
				array(
					'date'          => $date,
					'minutes'       => 0,
					'creditMinutes' => 1000,
					'creditKind'    => 'ldc',
					'note'          => '',
				),
				'over-' . $index
			);
		}
		// Reading still answers what is stored.
		self::assertSame( 4000, Mobile::pioneer_hours()['months'][2]['creditMinutes'] );

		// Lowering a day is allowed although the month stays over the limit.
		self::assertSame( 3999, $this->saveCredit( '2026-11-02', 999 )['month']['creditMinutes'] );
		// The same credit with other hours or another note is allowed too.
		$same = Mobile::save_pioneer_hours(
			'2026-11-03',
			array(
				'minutes'       => 60,
				'creditMinutes' => 1000,
				'creditKind'    => 'ldc',
				'note'          => 'Roof',
			)
		);
		self::assertSame( 3999, $same['month']['creditMinutes'] );
		// Removing the credit of a day, and deleting a day, are allowed.
		$none = Mobile::save_pioneer_hours(
			'2026-11-04',
			array(
				'minutes'       => 30,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => '',
			)
		);
		self::assertSame( 2999, $none['month']['creditMinutes'] );
		self::assertNull( $this->storedFor( $this->pioneer, '2026-11-04' )['credit_kind'] );

		// More credit is refused, on a stored day and on a new one, while the month is over.
		$this->store(
			$this->pioneer,
			array(
				'date'          => '2026-11-10',
				'minutes'       => 0,
				'creditMinutes' => 400,
				'creditKind'    => 'ldc',
				'note'          => '',
			),
			'over-more'
		);
		$this->assertRefusedLikeFixture( 'creditLimit', fn (): array => $this->saveCredit( '2026-11-02', 1000 ) );
		$this->assertRefusedLikeFixture( 'creditLimit', fn (): array => $this->saveCredit( '2026-11-06', 1 ) );
		self::assertSame( 999, $this->storedFor( $this->pioneer, '2026-11-02' )['credit_minutes'] );

		self::assertSame( 2399, Mobile::delete_pioneer_hours( '2026-11-05' )['month']['creditMinutes'] );
		self::assertSame( 3300, $this->saveCredit( '2026-11-06', 901 )['month']['creditMinutes'], 'Under the limit again, the month fills up to it.' );
	}

	public function test_the_limit_is_for_each_calendar_month_and_each_pioneer_alone(): void {
		// October 2026 is full: 1 October and 31 October are both October.
		$this->saveCredit( '2026-10-01', 1440 );
		$this->saveCredit( '2026-10-15', 420 );
		self::assertSame( 3300, $this->saveCredit( '2026-10-31', 1440 )['month']['creditMinutes'] );
		$this->assertRefusedLikeFixture( 'creditLimit', fn (): array => $this->saveCredit( '2026-10-30', 1 ) );

		// The days next to the month's ends belong to other months and are not counted.
		self::assertSame( 60 + 1440, $this->saveCredit( '2026-09-30', 1440 )['month']['creditMinutes'] );
		self::assertSame( 1440, $this->saveCredit( '2026-11-01', 1440 )['month']['creditMinutes'] );
		$this->assertRefusedLikeFixture( 'creditLimit', fn (): array => $this->saveCredit( '2026-10-02', 1 ) );

		// A short month ends on its own last day: 28 February 2026 is February, 1 March is not.
		$this->saveCredit( '2026-02-01', 1440 );
		$this->saveCredit( '2026-02-27', 1440 );
		self::assertSame( 3300, $this->saveCredit( '2026-02-28', 420 )['month']['creditMinutes'] );
		self::assertSame( 1440, $this->saveCredit( '2026-03-01', 1440 )['month']['creditMinutes'] );
		$this->assertRefusedLikeFixture( 'creditLimit', fn (): array => $this->saveCredit( '2026-02-02', 1 ) );

		// The same month of another year is another month.
		self::assertSame( 1440, $this->saveCredit( '2025-10-31', 1440 )['month']['creditMinutes'] );

		// Another pioneer's month is their own.
		$this->db->participants['p-other'] = $this->participant( 'Naledi', 'Khumalo', 'regular' );
		$this->usePublisherDevice( 'p-other' );
		self::assertSame( 1440, $this->saveCredit( '2026-10-30', 1440 )['month']['creditMinutes'] );
	}

	public function test_a_month_whose_credit_cannot_be_read_is_not_written(): void {
		$this->db->failQuery = 'SUM(credit_minutes)';
		$before              = $this->db->hours;
		$answer              = Controller::run( fn (): array => $this->saveCredit( '2026-12-04', 60 ) );
		self::assertInstanceOf( WP_Error::class, $answer );
		self::assertSame( 500, $answer->get_error_data()['status'] );
		self::assertSame( $before, $this->db->hours );
		self::assertCount( 0, $this->auditsNamed( 'pioneer_hours.save' ) );

		// Less credit, or none, needs no sum and is still saved.
		$lower = $this->saveCredit( '2026-12-05', 60 );
		self::assertSame( 60, $lower['month']['creditMinutes'] );
	}

	public function test_the_fixture_words_the_limit_as_the_server_does(): void {
		$wording = $this->fixture['wording'];
		$limit   = Pioneer_Hours::MONTH_CREDIT_LIMIT_HOURS;
		self::assertSame( $this->fixture['refusals']['creditLimit']['body']['message'], $wording['creditLimit'], 'The apps show the server sentence before anything is sent.' );
		self::assertSame( 'Credit hours cannot be more than ' . $limit . ' hours in a month.', $wording['creditLimit'] );
		self::assertSame( 'Credit this month: {used} of ' . $limit . ' hours.', $wording['creditThisMonth'] );
		self::assertSame( $limit, $this->fixture['overview']['monthCreditLimitHours'] );
		self::assertSame( $limit, $this->fixture['overviewPreviousYear']['monthCreditLimitHours'] );
		self::assertArrayNotHasKey( 'monthCreditLimitHours', $this->fixture['notEligible'] );
		self::assertStringContainsString( "throw new Domain_Error( '" . $wording['creditLimit'] . "', 409, 'pioneer_hours_credit_limit' );", (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Pioneer_Hours.php' ) );

		// The worked examples are what the server does with the same numbers.
		self::assertGreaterThanOrEqual( 8, count( $this->fixture['creditLimitExamples'] ) );
		$seen = array();
		foreach ( $this->fixture['creditLimitExamples'] as $example ) {
			$this->db->hours = array();
			$case            = (string) $example['case'];
			self::assertSame( array( 'case', 'otherDaysCreditMinutes', 'storedCreditMinutes', 'creditMinutes', 'monthCreditMinutesAfter', 'allowed', 'hint' ), array_keys( $example ), $case );
			self::assertSame( $example['otherDaysCreditMinutes'] + $example['creditMinutes'], $example['monthCreditMinutesAfter'], $case );
			self::assertSame(
				$example['monthCreditMinutesAfter'] <= $limit * 60 || $example['creditMinutes'] <= $example['storedCreditMinutes'],
				$example['allowed'],
				$case
			);
			// The other days of June 2026, at most a day's worth each.
			$left = $example['otherDaysCreditMinutes'];
			for ( $day = 1; $left > 0; $day++ ) {
				$part = min( Pioneer_Hours::MAX_MINUTES, $left );
				$this->store(
					$this->pioneer,
					array(
						'date'          => sprintf( '2026-06-%02d', $day ),
						'minutes'       => 0,
						'creditMinutes' => $part,
						'creditKind'    => 'ldc',
						'note'          => '',
					),
					'example-' . $day
				);
				$left -= $part;
			}
			if ( $example['storedCreditMinutes'] > 0 ) {
				$this->store(
					$this->pioneer,
					array(
						'date'          => '2026-06-20',
						'minutes'       => 0,
						'creditMinutes' => $example['storedCreditMinutes'],
						'creditKind'    => 'ldc',
						'note'          => '',
					),
					'example-day'
				);
			}
			$body   = array(
				'minutes'       => 60,
				'creditMinutes' => $example['creditMinutes'],
				'creditKind'    => 0 === $example['creditMinutes'] ? null : 'ldc',
				'note'          => '',
			);
			if ( $example['allowed'] ) {
				$answer = Mobile::save_pioneer_hours( '2026-06-20', $body );
				self::assertSame( $example['monthCreditMinutesAfter'], $answer['month']['creditMinutes'], $case );
				self::assertStringStartsWith( 'Credit this month: ', $example['hint'], $case );
				self::assertStringEndsWith( ' of ' . $limit . ' hours.', $example['hint'], $case );
			} else {
				$this->assertRefused( 409, 'pioneer_hours_credit_limit', static fn (): array => Mobile::save_pioneer_hours( '2026-06-20', $body ), $case );
				self::assertSame( $wording['creditLimit'], $example['hint'], $case );
			}
			$seen[ $example['allowed'] ? 'allowed' : 'refused' ] = true;
		}
		self::assertCount( 2, $seen );
	}

	public function test_today_and_both_service_years_are_open_and_tomorrow_is_not(): void {
		$body = array(
			'minutes'       => 60,
			'creditMinutes' => 0,
			'note'          => '',
		);
		foreach ( array( '2026-12-13', '2026-09-01', '2026-08-31', '2025-09-01' ) as $open ) {
			$answer = Mobile::save_pioneer_hours( $open, $body );
			self::assertSame( $open >= '2026-09-01' ? 2027 : 2026, $answer['serviceYear'], $open );
			self::assertSame( 60, $this->entry( $answer, $open )['minutes'] );
		}
		foreach ( array( '2026-12-14', '2027-01-01', '2027-08-31', '2027-09-01', '2030-01-01' ) as $future ) {
			$this->assertRefusedLikeFixture( 'futureDate', static fn () => Mobile::save_pioneer_hours( $future, $body ) );
		}
		foreach ( array( '2025-08-31', '2020-01-01' ) as $old ) {
			$this->assertRefusedLikeFixture( 'dateOutOfRange', static fn () => Mobile::save_pioneer_hours( $old, $body ) );
		}
		foreach ( array( '2026-02-30', '2026-13-01', '2026-1-01x', 'yesterday' ) as $not_a_day ) {
			$this->assertRefused( 400, 'invalid_request', static fn () => Mobile::save_pioneer_hours( $not_a_day, $body ) );
		}
	}

	public function test_bad_values_answer_400_and_write_nothing(): void {
		$date   = $this->fixture['saveRequest']['date'];
		$before = $this->db->hours;
		$this->assertRefusedLikeFixture(
			'empty',
			static fn () => Mobile::save_pioneer_hours(
				$date,
				array(
					'minutes'       => 0,
					'creditMinutes' => 0,
					'note'          => 'Nothing to count',
				)
			)
		);
		$this->assertRefusedLikeFixture(
			'noteTooLong',
			static fn () => Mobile::save_pioneer_hours(
				$date,
				array(
					'minutes'       => 60,
					'creditMinutes' => 0,
					'note'          => str_repeat( 'n', Pioneer_Hours::NOTE_MAX_LENGTH + 1 ),
				)
			)
		);
		$this->assertRefusedLikeFixture(
			'invalidMinutes',
			static fn () => Mobile::save_pioneer_hours(
				$date,
				array(
					'minutes'       => 1441,
					'creditMinutes' => 0,
					'note'          => '',
				)
			)
		);
		foreach (
			array(
				'missing key'     => array(
					'minutes'       => 60,
					'creditMinutes' => 0,
				),
				'nothing'         => array(),
				'extra key'       => array(
					'minutes'       => 60,
					'creditMinutes' => 0,
					'note'          => '',
					'hours'         => 1,
				),
				'text minutes'    => array(
					'minutes'       => '60',
					'creditMinutes' => 0,
					'note'          => '',
				),
				'fraction'        => array(
					'minutes'       => 60.5,
					'creditMinutes' => 0,
					'note'          => '',
				),
				'negative'        => array(
					'minutes'       => -1,
					'creditMinutes' => 0,
					'note'          => '',
				),
				'credit too much' => array(
					'minutes'       => 0,
					'creditMinutes' => 1441,
					'note'          => '',
				),
				'null minutes'    => array(
					'minutes'       => null,
					'creditMinutes' => 0,
					'note'          => '',
				),
				'note not text'   => array(
					'minutes'       => 60,
					'creditMinutes' => 0,
					'note'          => array( 'x' ),
				),
				'note not utf-8'  => array(
					'minutes'       => 60,
					'creditMinutes' => 0,
					'note'          => "\xC3\x28",
				),
			) as $name => $body
		) {
			$this->assertRefused( 400, 'invalid_request', static fn () => Mobile::save_pioneer_hours( $date, $body ), $name );
		}
		self::assertSame( $before, $this->db->hours );
		self::assertSame( array(), $this->auditsNamed( 'pioneer_hours.save' ) );
	}

	public function test_someone_who_is_no_pioneer_or_not_current_may_not_write(): void {
		$request = $this->fixture['saveRequest'];
		$this->usePublisherDevice( 'p-publisher' );
		$this->assertRefusedLikeFixture( 'notEligible', static fn () => Mobile::save_pioneer_hours( $request['date'], $request['body'] ) );
		$this->assertRefusedLikeFixture( 'notEligible', static fn () => Mobile::delete_pioneer_hours( $request['date'] ) );
		// A publisher who is no longer current is refused as on every self-service route.
		foreach ( array( 'p-inactive', 'p-left' ) as $gone ) {
			$this->usePublisherDevice( $gone );
			$this->assertRefused( 403, 'participant_required', static fn () => Mobile::save_pioneer_hours( $request['date'], $request['body'] ) );
			$this->assertRefused( 403, 'participant_required', static fn () => Mobile::delete_pioneer_hours( $request['date'] ) );
		}
		// The status is read again under the lock: a pioneer whose record changed meanwhile is refused.
		// The time they keep stays readable, so the refusal is the one for a month that is not approved.
		$this->usePublisherDevice();
		$this->db->participants[ $this->pioneer ]['pioneer_status'] = 'none';
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::save_pioneer_hours( $request['date'], $request['body'] ) );
		self::assertCount( count( $this->fixture['storedEntries'] ), $this->db->hours );

		$lock = array_search( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $this->db->queries, true );
		self::assertIsInt( $lock, 'The pioneer\'s row is locked before anything is written.' );
	}

	public function test_a_disconnected_device_and_a_failed_write_record_nothing(): void {
		$request = $this->fixture['saveRequest'];
		$before  = $this->db->hours;

		$this->db->deviceRevoked = true;
		$this->assertRefused( 401, 'mobile_auth_failed', static fn () => Mobile::save_pioneer_hours( $request['date'], $request['body'] ) );
		$this->assertRefused( 401, 'mobile_auth_failed', static fn () => Mobile::delete_pioneer_hours( '2026-12-02' ) );
		$this->db->deviceRevoked = false;

		foreach ( array( 'INSERT pioneer_hours', 'WHERE participant_id = %s AND service_date = %s FOR UPDATE' ) as $failure ) {
			$this->db->failQuery = $failure;
			$this->assertRefused( 500, 'internal_error', static fn () => Mobile::save_pioneer_hours( $request['date'], $request['body'] ), $failure );
		}
		$this->db->failQuery = 'DELETE pioneer_hours';
		$this->assertRefused( 500, 'internal_error', static fn () => Mobile::delete_pioneer_hours( '2026-12-02' ) );
		$this->db->failQuery = null;

		self::assertSame( $before, $this->db->hours );
		self::assertSame( array(), $this->auditsNamed( 'pioneer_hours.save' ) );
		self::assertSame( array(), $this->auditsNamed( 'pioneer_hours.delete' ) );
	}

	// ---- DELETE /pioneer-hours/{date} ------------------------------------------------

	public function test_deleting_a_day_answers_the_fixture_and_again_changes_nothing(): void {
		$date   = (string) $this->fixture['deleteRequest']['date'];
		$answer = Mobile::delete_pioneer_hours( $date );
		self::assertSame( $this->fixture['deleteResponse'], $answer );
		self::assertSame( array( 'contractVersion', 'serviceYear', 'today', 'month', 'totalMinutes', 'totalCreditMinutes' ), array_keys( $answer ) );
		self::assertNotContains( $date, array_column( $answer['month']['entries'], 'date' ) );
		self::assertCount( count( $this->fixture['storedEntries'] ) - 1, $this->db->hours );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.delete' ) );

		// Deleting it again, or a day that never had an entry, answers the same way.
		self::assertSame( $this->fixture['deleteResponse'], Mobile::delete_pioneer_hours( $date ) );
		self::assertSame( $this->fixture['deleteResponse'], Mobile::delete_pioneer_hours( '2026-12-25' ), 'A day still to come in this service year has nothing to delete.' );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.delete' ) );

		$this->assertRefusedLikeFixture( 'dateOutOfRange', static fn () => Mobile::delete_pioneer_hours( '2025-08-31' ) );
		$this->assertRefusedLikeFixture( 'dateOutOfRange', static fn () => Mobile::delete_pioneer_hours( '2027-09-01' ) );
		$this->assertRefused( 400, 'invalid_request', static fn () => Mobile::delete_pioneer_hours( '2026-02-30' ) );
	}

	// ---- audit, retention, deletion --------------------------------------------------

	public function test_changes_are_audited_without_the_day_the_hours_or_the_note(): void {
		$request = $this->fixture['saveRequest'];
		Mobile::save_pioneer_hours( $request['date'], $request['body'] );
		Mobile::delete_pioneer_hours( $request['date'] );
		$allowed = ( new ReflectionClassConstant( Audit::class, 'ALLOWED_METADATA' ) )->getValue();
		foreach ( array( 'pioneer_hours.save', 'pioneer_hours.delete' ) as $action ) {
			$audits = $this->auditsNamed( $action );
			self::assertCount( 1, $audits, $action );
			self::assertSame( 'pioneer_hours', $audits[0]['object_type'] );
			self::assertSame( $this->pioneer, $audits[0]['object_id'] );
			$metadata = json_decode( (string) $audits[0]['metadata'], true );
			self::assertSame( array( 'source' => 'participant-app' ), $metadata );
			self::assertSame( array(), array_diff( array_keys( $metadata ), $allowed ) );
			// The stored time is the real clock's, so only what the change itself wrote is searched.
			$row = (string) json_encode( array( $audits[0]['action_name'], $audits[0]['object_type'], $audits[0]['object_id'], $audits[0]['metadata'] ) );
			self::assertStringNotContainsString( $request['date'], $row );
			self::assertStringNotContainsString( $request['body']['note'], $row );
			self::assertStringNotContainsString( '"minutes"', $row );
		}
		foreach ( array( 'hours', 'minutes', 'creditMinutes', 'creditKind', 'date', 'note' ) as $never ) {
			self::assertNotContains( $never, $allowed, 'The audit trail never carries a pioneer\'s hours.' );
		}
	}

	public function test_the_daily_job_deletes_entries_from_before_the_previous_service_year(): void {
		self::assertSame( '2025-09-01', Pioneer_Hours::retention_cutoff() );
		$this->store(
			$this->pioneer,
			array(
				'date'          => '2025-08-31',
				'minutes'       => 60,
				'creditMinutes' => 0,
				'note'          => '',
			),
			'too-old'
		);
		Pioneer_Hours::purge_retention();
		self::assertNotContains( '2025-08-31', array_column( $this->db->hours, 'service_date' ) );
		self::assertContains( '2025-09-06', array_column( $this->db->hours, 'service_date' ), 'The previous service year is kept from its first day.' );
		self::assertCount( count( $this->fixture['storedEntries'] ), $this->db->hours );

		// A year later, what is now the year before last goes.
		$GLOBALS['clm_test_now'] = '2027-09-01 00:10:00';
		self::assertSame( '2026-09-01', Pioneer_Hours::retention_cutoff() );
		Pioneer_Hours::purge_retention();
		self::assertSame( array(), array_filter( array_column( $this->db->hours, 'service_date' ), static fn ( string $date ): bool => $date < '2026-09-01' ) );

		$this->db->failQuery = 'DELETE FROM %i WHERE service_date < %s';
		try {
			Pioneer_Hours::purge_retention();
			self::fail( 'A failed cleanup must be reported.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Old pioneer hours could not be removed.', $error->getMessage() );
		}

		$jobs = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Jobs.php' );
		self::assertStringContainsString( "'pioneer_hours_cleanup'   => static function (): void {", $jobs );
		self::assertStringContainsString( 'Pioneer_Hours::purge_retention();', $jobs );
	}

	public function test_deleting_a_person_removes_their_log_and_never_blocks(): void {
		$this->db->participants['p-other'] = $this->participant( 'Naledi', 'Khumalo', 'regular' );
		$this->store(
			'p-other',
			array(
				'date'          => '2026-12-01',
				'minutes'       => 60,
				'creditMinutes' => 0,
				'note'          => '',
			),
			'other-1'
		);
		Pioneer_Hours::delete_for_participant( $this->pioneer );
		self::assertSame( array( 'p-other' ), array_column( $this->db->hours, 'participant_id' ) );

		$this->db->failQuery = 'DELETE pioneer_hours';
		try {
			Pioneer_Hours::delete_for_participant( 'p-other' );
			self::fail( 'A failed removal must stop the deletion.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The pioneer hours could not be removed.', $error->getMessage() );
		}

		$participants = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' );
		$delete       = substr( $participants, (int) strpos( $participants, 'private static function delete_row(' ), 6000 );
		$cleanup      = strpos( $delete, 'Pioneer_Hours::delete_for_participant( $id );' );
		$removed      = strpos( $delete, '$wpdb->delete( $participant_table' );
		self::assertIsInt( $cleanup );
		self::assertIsInt( $removed );
		self::assertLessThan( $removed, $cleanup, 'Inside the deletion, before the person goes.' );
		self::assertStringNotContainsString( "array( 'pioneer_hours'", $delete, 'A pioneer\'s own log is not history that keeps a person.' );
	}

	// ---- storage and privacy ---------------------------------------------------------

	public function test_the_table_is_part_of_the_schema(): void {
		self::assertSame( 'wp_clm_pioneer_hours', Installer::table( 'pioneer_hours' ) );
		self::assertSame( '1.0.93', Installer::SCHEMA_VERSION );
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertSame( 1, preg_match( "/CREATE TABLE \\{\\\$tables\\['pioneer_hours'\\]\\} \\((.*?)\\) \\\$collate;/s", $installer, $table ) );
		$columns = array_values( array_filter( array_map( 'trim', explode( "\n", $table[1] ) ) ) );
		self::assertSame(
			array(
				'id varchar(64) NOT NULL,',
				'participant_id varchar(64) NOT NULL,',
				'service_date date NOT NULL,',
				'minutes smallint(5) unsigned NOT NULL DEFAULT 0,',
				'credit_minutes smallint(5) unsigned NOT NULL DEFAULT 0,',
				'credit_kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NULL,',
				'note_encrypted text NULL,',
				'created_at datetime NOT NULL,',
				'updated_at datetime NOT NULL,',
				'PRIMARY KEY  (id),',
				'UNIQUE KEY uniq_participant_day (participant_id,service_date),',
				'KEY service_date (service_date)',
			),
			$columns
		);
		self::assertStringContainsString( "'pioneer_hours'                         => array( 'id', 'participant_id' ),", $installer );
		// The table has no group column, so it is not one a group move rewrites.
		self::assertNotContains( 'pioneer_hours', Installer::group_owned_tables() );
		// Uninstalling drops every table the registry names.
		self::assertArrayHasKey( 'pioneer_hours', Installer::tables() );
	}

	public function test_no_wordpress_screen_route_or_export_reads_the_log(): void {
		$plugin = dirname( __DIR__ );
		$found  = array();
		$files  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin . '/includes', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() && str_contains( (string) file_get_contents( $file->getPathname() ), 'Pioneer_Hours::' ) ) {
				$found[] = str_replace( $plugin . '/', '', $file->getPathname() );
			}
		}
		sort( $found );
		// The device routes, the delete cascade and the daily cleanup: nothing else.
		self::assertSame( array( 'includes/Domain/Participants.php', 'includes/Jobs.php', 'includes/Mobile.php' ), $found );
		self::assertStringNotContainsString( 'pioneer-hours', (string) file_get_contents( $plugin . '/includes/Rest/Routes.php' ), 'WordPress has no route for the log.' );
		foreach ( array( '/includes/Domain/Participants.php', '/includes/Jobs.php' ) as $file ) {
			preg_match_all( '/Pioneer_Hours::([a-z_]+)/', (string) file_get_contents( $plugin . $file ), $calls );
			self::assertSame( array(), array_diff( $calls[1], array( 'delete_for_participant', 'purge_retention', 'purge_goal_retention' ) ), $file . ' only deletes.' );
		}
		// Only the device's own publisher is ever passed in.
		$mobile = (string) file_get_contents( $plugin . '/includes/Mobile.php' );
		self::assertSame( 3, preg_match_all( '/Pioneer_Hours::(?:overview|save|delete)\(/', $mobile ) );
		self::assertSame( 3, preg_match_all( '/Pioneer_Hours::(?:overview|save|delete)\( self::device_participant_id\(\)[,) ]/', $mobile ) );
	}

	// ---- carry left-over minutes forward ----------------------------------------------

	private function carry( int $year, int $month ): array {
		return Mobile::carry_forward_pioneer_hours(
			array(
				'year'  => $year,
				'month' => $month,
			)
		);
	}

	/** The service year's time in the ministry and credit time, in minutes, as stored. */
	private function storedTotal( string $participant_id ): int {
		$total = 0;
		foreach ( $this->db->hours as $row ) {
			if ( $row['participant_id'] === $participant_id ) {
				$total += (int) $row['minutes'] + (int) $row['credit_minutes'];
			}
		}
		return $total;
	}

	public function test_carry_forward_moves_the_minutes_and_matches_the_fixture(): void {
		$before = $this->storedTotal( $this->pioneer );
		$answer = Mobile::carry_forward_pioneer_hours( $this->fixture['carryForwardRequest']['body'] );
		self::assertSame( $this->fixture['carryForwardResponse'], $answer );
		// Moved, not copied: the total is the same and the source month is whole hours.
		self::assertSame( $before, $this->storedTotal( $this->pioneer ) );
		self::assertSame( 30, (int) $this->storedFor( $this->pioneer, '2026-12-01' )['minutes'] );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.carry_forward' ) );

		// A repeated request, as after an answer that never arrived, finds nothing left.
		$stored = $this->db->hours;
		$this->assertRefusedLikeFixture( 'noLeftover', fn (): array => $this->carry( 2026, 11 ) );
		self::assertSame( $stored, $this->db->hours );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.carry_forward' ) );
	}

	public function test_carry_forward_keeps_the_first_days_credit_and_note_and_never_converts_credit(): void {
		$this->store(
			$this->pioneer,
			array(
				'date'          => '2026-12-01',
				'minutes'       => 60,
				'creditMinutes' => 120,
				'creditKind'    => 'ldc',
				'note'          => 'Morning cart',
			),
			'dec-first'
		);
		$first = $this->entry( $this->carry( 2026, 11 ), '2026-12-01' );
		self::assertSame( 90, $first['minutes'] );
		self::assertSame( 120, $first['creditMinutes'] );
		self::assertSame( 'ldc', $first['creditKind'] );
		self::assertSame( 'Morning cart', $first['note'] );

		// A month whose only minutes are credit time has nothing to move.
		$this->db->hours = array();
		$this->store(
			$this->pioneer,
			array(
				'date'          => '2026-11-10',
				'minutes'       => 0,
				'creditMinutes' => 90,
				'creditKind'    => 'ldc',
				'note'          => '',
			),
			'nov-credit'
		);
		$this->assertRefusedLikeFixture( 'noLeftover', fn (): array => $this->carry( 2026, 11 ) );
	}

	public function test_carry_forward_for_an_app_with_a_credit_box_counts_the_ministry_time_alone(): void {
		$this->db->hours = array();
		$this->store( $this->pioneer, array( 'date' => '2026-11-10', 'minutes' => 80, 'creditMinutes' => 45, 'creditKind' => 'ldc', 'note' => '' ), 'nov-mixed' );
		$request = array( 'year' => 2026, 'month' => 11 );
		$this->assertRefused( 400, 'invalid_request', static fn (): array => Mobile::carry_forward_pioneer_hours( $request + array( 'separateCredit' => 'maybe' ) ) );

		// 80 minutes in the ministry: 20 are left over, whatever the credit time. An older app moves 5 (80 + 45 = 125).
		$answer = Mobile::carry_forward_pioneer_hours( $request + array( 'separateCredit' => true ) );
		self::assertSame( 20, $answer['carriedMinutes'] );
		self::assertSame( array( 60, 45 ), array( (int) $this->storedFor( $this->pioneer, '2026-11-10' )['minutes'], (int) $this->storedFor( $this->pioneer, '2026-11-10' )['credit_minutes'] ) );

		$this->db->hours = array();
		$this->store( $this->pioneer, array( 'date' => '2026-11-10', 'minutes' => 80, 'creditMinutes' => 45, 'creditKind' => 'ldc', 'note' => '' ), 'nov-again' );
		self::assertSame( 5, $this->carry( 2026, 11 )['carriedMinutes'] );
	}

	// ---- special pioneers and field missionaries: totals, no goal ----------------------

	public function test_a_special_pioneer_and_a_field_missionary_get_totals_without_a_goal(): void {
		$state = $this->fixture['totalsState'];
		self::assertSame( array( 'query' => array( 'totals' => '1' ) ), $this->fixture['totalsReadRequest'] );
		foreach ( array( 'p-special', 'p-missionary' ) as $person ) {
			foreach ( $state['storedEntries'] as $index => $entry ) {
				$this->store( $person, $entry, $person . '-' . $index );
			}
			$this->usePublisherDevice( $person );
			$me = Mobile::me();
			self::assertTrue( $me['pioneerHoursTotals'], $person );
			self::assertArrayNotHasKey( 'pioneerHours', $me, 'An older app would show a goal.' );
			self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', $me );

			// An older app never asks for the answer it cannot read.
			foreach ( array( null, '', '0', 'true', 1, true ) as $not_asked ) {
				self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( null, '1', $not_asked ) );
			}
			$overview = Mobile::pioneer_hours( null, null, '1' );
			self::assertSame( $this->fixture['totalsOverview'], $overview );
			self::assertArrayNotHasKey( 'monthCreditLimitHours', $overview );
			self::assertSame( 2026, Mobile::pioneer_hours( 2026, null, '1' )['serviceYear'] );
			$this->assertRefusedLikeFixture( 'yearOutOfRange', static fn () => Mobile::pioneer_hours( 2025, null, '1' ) );
		}

		// Asking for it gives nobody else more than before.
		$this->usePublisherDevice( 'p-publisher' );
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( null, null, '1' ) );
		$this->usePublisherDevice( $this->pioneer );
		self::assertSame( $this->fixture['overview'], Mobile::pioneer_hours( null, null, '1' ), 'A regular pioneer keeps the goal.' );
		self::assertArrayNotHasKey( 'pioneerHoursTotals', Mobile::me() );
	}

	public function test_a_special_pioneer_saves_deletes_and_carries_but_has_no_goal_and_no_credit_limit(): void {
		$this->usePublisherDevice( 'p-special' );
		$body = static fn ( int $minutes, int $credit ): array => array(
			'minutes'       => $minutes,
			'creditMinutes' => $credit,
			'creditKind'    => $credit > 0 ? 'bethel' : null,
			'note'          => '',
		);
		// Sixty hours of credit in a month: the 55-hour limit goes with a regular pioneer's goal.
		foreach ( array( '2026-11-02', '2026-11-03', '2026-11-04' ) as $date ) {
			$answer = Mobile::save_pioneer_hours( $date, $body( 70, 1200 ) );
		}
		self::assertSame( array( 210, 3600 ), array( $answer['month']['minutes'], $answer['month']['creditMinutes'] ) );
		self::assertSame( array( 210, 3600 ), array( $answer['totalMinutes'], $answer['totalCreditMinutes'] ) );

		// Only the time in the ministry leaves odd minutes, since this mode never fills credit into the hours.
		self::assertSame( 30, $this->carry( 2026, 11 )['carriedMinutes'] );
		self::assertSame( 0, Mobile::delete_pioneer_hours( '2026-12-01' )['month']['minutes'] );
		$this->assertRefused( 400, 'pioneer_hours_goal_not_changeable', static fn () => Mobile::save_pioneer_hours_goal( '2026-11', array( 'goalHours' => 15 ) ) );

		// A regular pioneer who becomes a special pioneer keeps every day, with its credit time, and loses the goal.
		$this->db->participants[ $this->pioneer ]['pioneer_status'] = 'special';
		$this->usePublisherDevice();
		$overview = Mobile::pioneer_hours( null, null, '1' );
		self::assertSame( $this->fixture['overview']['months'], $overview['months'] );
		self::assertNull( $overview['yearGoalHours'] );
	}

	public function test_carry_forward_keeps_a_notes_day_and_removes_an_emptied_one(): void {
		$this->db->hours = array();
		foreach ( array(
			array( '2026-11-03', 60, 'Cart', 'noted' ),
			array( '2026-11-04', 20, '', 'plain' ),
			array( '2026-11-05', 10, 'Visit', 'last' ),
		) as [ $date, $minutes, $note, $id ] ) {
			$this->store(
				$this->pioneer,
				array(
					'date'          => $date,
					'minutes'       => $minutes,
					'creditMinutes' => 0,
					'creditKind'    => null,
					'note'          => $note,
				),
				$id
			);
		}
		// 90 minutes: 30 left over, taken from the latest days first.
		self::assertSame( 30, $this->carry( 2026, 11 )['carriedMinutes'] );
		self::assertSame( 1, (int) $this->storedFor( $this->pioneer, '2026-11-05' )['minutes'] );
		self::assertNotContains( '2026-11-04', array_column( $this->db->hours, 'service_date' ) );
		self::assertSame( 59, (int) $this->storedFor( $this->pioneer, '2026-11-03' )['minutes'] );
	}

	public function test_carry_forward_refuses_a_future_day_a_full_day_and_other_people(): void {
		$this->store(
			$this->pioneer,
			array(
				'date'          => '2026-12-10',
				'minutes'       => 45,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => '',
			),
			'dec-partial'
		);
		$this->assertRefusedLikeFixture( 'futureDate', fn (): array => $this->carry( 2026, 12 ) );

		$this->store(
			$this->pioneer,
			array(
				'date'          => '2026-12-01',
				'minutes'       => 1420,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => '',
			),
			'dec-full'
		);
		$before = $this->db->hours;
		$this->assertRefusedLikeFixture( 'dayLimit', fn (): array => $this->carry( 2026, 11 ) );
		self::assertSame( $before, $this->db->hours );
		self::assertCount( 0, $this->auditsNamed( 'pioneer_hours.carry_forward' ) );

		$this->usePublisherDevice( 'p-publisher' );
		$this->assertRefusedLikeFixture( 'notEligible', fn (): array => $this->carry( 2026, 11 ) );

		$this->usePublisherDevice( $this->pioneer );
		$this->assertRefused( 400, 'invalid_request', static fn (): array => Mobile::carry_forward_pioneer_hours( array( 'year' => '2026', 'month' => 11 ) ) );
		$this->assertRefused(
			400,
			'invalid_request',
			static fn (): array => Mobile::carry_forward_pioneer_hours(
				array(
					'year'  => 2026,
					'month' => 11,
					'extra' => 1,
				)
			)
		);
	}

	public function test_an_auxiliary_pioneer_carries_only_between_approved_months(): void {
		$aux_id = $this->useAuxiliaryState( 'auxiliaryState' );
		$this->store(
			$aux_id,
			array(
				'date'          => '2026-11-20',
				'minutes'       => 30,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => '',
			),
			'aux-nov'
		);
		// November is not an approved month.
		$this->assertRefusedLikeFixture( 'monthNotApproved', fn (): array => $this->carry( 2026, 11 ) );
		self::assertSame( 30, (int) $this->storedFor( $aux_id, '2026-11-20' )['minutes'] );

		$this->approve( $aux_id, '2026-11' );
		$answer = $this->carry( 2026, 11 );
		self::assertSame( '2026-12-01', $answer['targetDate'] );
		self::assertTrue( $answer['month']['approved'] );
		self::assertSame( 0, $answer['totalCreditMinutes'] );
	}

	public function test_carry_forward_crosses_the_service_year_and_leaves_older_months(): void {
		$this->store(
			$this->pioneer,
			array(
				'date'          => '2026-08-30',
				'minutes'       => 40,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => '',
			),
			'aug-partial'
		);
		$answer = $this->carry( 2026, 8 );
		self::assertSame( 2027, $answer['serviceYear'] );
		self::assertSame( '2026-09-01', $answer['targetDate'] );
		self::assertSame( 40, $this->entry( $answer, '2026-09-01' )['minutes'] );
		$this->assertRefusedLikeFixture( 'dateOutOfRange', fn (): array => $this->carry( 2025, 8 ) );
	}

	public function test_the_documents_say_the_log_is_private_and_name_every_route_and_refusal(): void {
		$root     = dirname( __DIR__ );
		$security = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/docs/PRIVACY-SECURITY.md' ) );
		self::assertStringContainsString( '**The log is private to the pioneer.** No administrator, group overseer or WordPress screen reads it, and no export, statistic or report includes it.', $security );
		self::assertStringContainsString( 'also a special pioneer and a field missionary, with the same log but no goal. Nobody else', $security );
		self::assertStringContainsString( '| Pioneer hours (`wp_clm_pioneer_hours`, since plugin 0.1.240) | the optional note of each day |', $security );
		self::assertStringContainsString( "A regular pioneer's own hours (since plugin 0.1.240) are deleted once their day is before the previous service year, and with the publisher's record.", $security );

		$api = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/docs/MOBILE-API.md' ) );
		self::assertStringContainsString( '### Pioneer hours Since plugin 0.1.240 (schema 1.0.72, app 0.70.0). Shared fixture: `contracts/fixtures/mobile-pioneer-hours-v1.json`. No device scope was added', $api );
		foreach ( array( '| `GET /pioneer-hours[?serviceYear=YYYY]` | `assignments:self` |', '| `PUT /pioneer-hours/{date}` | `assignments:self` |', '| `DELETE /pioneer-hours/{date}` | `assignments:self` |', '`pioneerHours: true`' ) as $named ) {
			self::assertStringContainsString( $named, $api );
		}
		foreach ( $this->fixture['refusals'] as $name => $refusal ) {
			self::assertStringContainsString( $refusal['status'] . ' `' . substr( $refusal['body']['code'], 4 ) . '`', $api, $name );
		}
		// Credit hours say which approved assignment they were for: the list, its labels and what is stored.
		self::assertStringContainsString( '`creditKinds`: the six kinds above as `[{kind, label}]`, in display order', $api );
		self::assertStringContainsString( '`{date, minutes, creditMinutes, creditKind, note}`', $api );
		// At most 55 hours of credit in a calendar month.
		self::assertStringContainsString( '`monthCreditLimitHours`: 55', $api );
		self::assertStringContainsString( '409 `pioneer_hours_credit_limit` ("' . $this->fixture['wording']['creditLimit'] . '")', $api );
		self::assertStringContainsString( 'at most 55 hours of credit time in one calendar month', $security );
		foreach ( Pioneer_Hours::CREDIT_KINDS as $kind => $label ) {
			self::assertStringContainsString( '| `' . $kind . '` | ' . $label . ' |', $api, $kind );
		}
		self::assertStringContainsString( 'the kind of approved assignment the credit time was for (one of six fixed choices, such as LDC or Bethel service)', $security );
		self::assertStringContainsString( 'never free text', $security );
		// Auxiliary pioneers (since plugin 0.1.269): the own /me key, the opt-in, the read-only month, the goal route.
		self::assertStringContainsString( '| `PUT /pioneer-hours/goal/{period}` | `assignments:self` |', $api );
		foreach (
			array(
				'`pioneerHoursAuxiliary: true`',
				'only when the request carries the query parameter `auxiliary=1`',
				'byte for byte the same with or without the parameter',
				'approved: false, readOnly: true, goalHours}',
				'`readOnly` is only ever true and is left out of every other month',
				'treats Pioneer hours as not available and shows no error',
				'A save writes only the time in the ministry and the note and leaves stored credit time and its assignment as they are.',
				'`continuous_auxiliary_since`',
				'Months before the first known start are never approved.',
				'("' . $this->fixture['refusals']['emptyAuxiliary']['body']['message'] . '")',
				'403 `pioneer_hours_month_not_approved` ("' . $this->fixture['refusals']['monthNotApproved']['body']['message'] . '")',
				'audited as `pioneer_hours.goal` with no month and no value',
			) as $named
		) {
			self::assertStringContainsString( $named, $api );
		}
		self::assertStringNotContainsString( 'adds `pioneerHours: true` for an auxiliary', $api );
		foreach (
			array(
				'Since plugin 0.1.269 also a current publisher who is not a pioneer, for the months they are approved to auxiliary pioneer',
				'They can still read that month in their own app and delete its days; they cannot add or change days there or change its goal.',
				'`wp_clm_pioneer_hours_goals`: the publisher\'s ID, the year, the month, the goal (15 or 30) and when it was set',
				'(`continuous_auxiliary_since`), set when the tick is set and cleared when it is removed',
				'A goal change is audited as `pioneer_hours.goal` with the publisher\'s ID only: no month and no goal.',
				'An auxiliary pioneer\'s own hours (since plugin 0.1.269) go by the same rule, and the goal they chose for a month is deleted once that month is before the previous service year, and with the publisher\'s record.',
			) as $named
		) {
			self::assertStringContainsString( $named, $security );
		}
		self::assertStringNotContainsString( 'can no longer see or change their entries', $security );
		$web = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( $root . '/docs/PARTICIPANT-WEB-APP.md' ) );
		foreach ( array( '`pioneerHoursAuxiliary: true` instead (never both)', '`GET /pioneer-hours?auxiliary=1`', 'A month marked `readOnly: true` is one that is no longer approved but still holds the person\'s own hours' ) as $named ) {
			self::assertStringContainsString( $named, $web );
		}
		$architecture = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__, 3 ) . '/docs/WORDPRESS-ARCHITECTURE.md' ) );
		self::assertStringContainsString( "`clm_pioneer_hours` (schema 1.0.72) holds a regular pioneer's own day-by-day hours", $architecture );

		$changelog = (string) file_get_contents( $root . '/changelog.txt' );
		self::assertStringContainsString( '**Pioneer hours for regular pioneers (`app 0.70.0`):**', $changelog );
		self::assertStringContainsString( 'New `pioneer_hours` and `auxiliary_pioneer_applications` tables with schema `1.0.72`.', $changelog );
		// 0.1.269. The readme lists only the ten newest releases, so this entry is now in the
		// full history alone (PluginTest compares the entries the two files share).
		$entry = '* **Auxiliary pioneers can use Pioneer hours (`app 0.71.0`):**';
		self::assertSame( 1, preg_match( '/^' . preg_quote( $entry, '/' ) . '.*$/m', $changelog, $line ) );
		foreach ( array( '`pioneerHoursAuxiliary: true`', '`auxiliary=1`', '`PUT /clm-mobile/v1/pioneer-hours/goal/{YYYY-MM}`', '`continuous_auxiliary_since`', 'schema `1.0.73`', 'can still be read and deleted, but not changed', 'from the month the tick was set' ) as $named ) {
			self::assertStringContainsString( $named, $line[0] );
		}
		foreach ( array( '**Calendar**', '**Table**', '**Credit**', 'LDC (construction or maintenance)', '`{minutes, creditMinutes, creditKind, note}`', 'at most 55 hours in a calendar month', '409 `pioneer_hours_credit_limit`' ) as $named ) {
			self::assertStringContainsString( $named, $changelog );
		}
	}

	// ---- auxiliary pioneers (since plugin 0.1.269) ------------------------------------

	public function test_me_names_an_auxiliary_pioneer_under_its_own_key_and_never_as_pioneer_hours(): void {
		$this->useAuxiliaryState( 'auxiliaryState' );
		$me = Mobile::me();
		foreach ( $this->fixture['meAuxiliary'] as $key => $value ) {
			self::assertSame( $value, $me[ $key ], $key );
		}
		self::assertTrue( $me['pioneerHoursAuxiliary'] );
		// Apps from before 0.1.269 show the regular log whenever they see this key.
		self::assertArrayNotHasKey( 'pioneerHours', $me );
		self::assertArrayNotHasKey( 'pioneerHours', $this->fixture['meAuxiliary'] );
		self::assertArrayNotHasKey( 'pioneerHours', $this->fixture['meAuxiliaryReadOnly'] );
		self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', $this->fixture['meEligible'] );
		self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', $this->fixture['meNotEligible'] );

		// An administrator device linked to that publisher gets it too.
		$this->useAdminDevice( 'p-auxiliary' );
		self::assertTrue( Mobile::me()['pioneerHoursAuxiliary'] );
		self::assertArrayNotHasKey( 'pioneerHours', Mobile::me() );
		self::assertSame( $this->fixture['auxiliaryOverview'], Mobile::pioneer_hours( null, '1' ) );

		// A publisher who is no longer current has neither.
		$this->db->participants['p-auxiliary']['active'] = 0;
		$this->usePublisherDevice( 'p-auxiliary' );
		self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', Mobile::me() );
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( null, '1' ) );
	}

	public function test_a_client_that_does_not_ask_for_the_auxiliary_answer_gets_the_answer_from_before(): void {
		$this->useAuxiliaryState( 'auxiliaryState' );
		self::assertSame( array( 'query' => array( 'auxiliary' => '1' ) ), $this->fixture['auxiliaryReadRequest'] );
		self::assertSame( $this->fixture['notEligible'], $this->fixture['olderClients']['readWithoutAuxiliary'] );

		// What every app from before 0.1.269 sends: no parameter.
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours() );
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( 2027 ) );
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( 1999 ), 'Not even a refused year says more.' );
		// Only exactly "1" asks for it.
		foreach ( array( '', '0', 'true', 'yes', '01', 1, true ) as $not_asked ) {
			self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( null, $not_asked ), var_export( $not_asked, true ) );
		}
		self::assertSame( '{"contractVersion":1,"eligible":false}', json_encode( Mobile::pioneer_hours() ) );

		$overview = Mobile::pioneer_hours( null, '1' );
		self::assertSame( $this->fixture['auxiliaryOverview'], $overview );
		self::assertSame( $overview, Mobile::pioneer_hours( '2027', '1' ) );
		self::assertNull( $overview['yearGoalHours'], 'The value an older app cannot read.' );
		// Only the year with an approved month is open.
		$this->assertRefusedLikeFixture( 'yearOutOfRange', static fn () => Mobile::pioneer_hours( 2026, '1' ) );

		$routes = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ) );
		self::assertStringContainsString( "Mobile::pioneer_hours( \$request->get_param( 'serviceYear' ), \$request->get_param( 'auxiliary' ), \$request->get_param( 'totals' ) )", $routes );
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( "Pioneer_Hours::overview( self::device_participant_id(), \$service_year_input, '1' === \$auxiliary, '1' === \$totals )", $mobile );
	}

	public function test_a_regular_pioneer_gets_the_same_bytes_with_and_without_the_parameter(): void {
		$expected = json_encode( $this->fixture['overview'] );
		self::assertSame( $expected, json_encode( Mobile::pioneer_hours() ) );
		self::assertSame( $expected, json_encode( Mobile::pioneer_hours( null, '1' ) ) );
		self::assertSame( $expected, json_encode( Mobile::pioneer_hours( '2027', '1' ) ) );
		$previous = json_encode( $this->fixture['overviewPreviousYear'] );
		self::assertSame( $previous, json_encode( Mobile::pioneer_hours( 2026 ) ) );
		self::assertSame( $previous, json_encode( Mobile::pioneer_hours( 2026, '1' ) ) );
		foreach ( array( 'mode', 'monthGoalOptions', 'allowCredit' ) as $auxiliary_only ) {
			self::assertArrayNotHasKey( $auxiliary_only, Mobile::pioneer_hours( null, '1' ) );
		}
		foreach ( Mobile::pioneer_hours( null, '1' )['months'] as $month ) {
			self::assertSame( array( 'year', 'month', 'minutes', 'creditMinutes', 'entries' ), array_keys( $month ) );
		}
		// The answers to a save and a delete carry no auxiliary field either.
		$request = $this->fixture['saveRequest'];
		self::assertSame( json_encode( $this->fixture['saveResponse'] ), json_encode( Mobile::save_pioneer_hours( $request['date'], $request['body'] ) ) );
		// A regular pioneer who is also ticked as continuous auxiliary by mistake stays regular.
		$this->db->participants[ $this->pioneer ]['is_continuous_auxiliary']    = 1;
		$this->db->participants[ $this->pioneer ]['continuous_auxiliary_since'] = 202609;
		self::assertTrue( Mobile::me()['pioneerHours'] );
		self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', Mobile::me() );
		self::assertArrayNotHasKey( 'mode', Mobile::pioneer_hours( null, '1' ) );
	}

	public function test_an_auxiliary_pioneer_saves_and_deletes_days_in_approved_months_only(): void {
		$aux_id = $this->useAuxiliaryState( 'auxiliaryState' );

		$request = $this->fixture['auxiliarySaveRequest'];
		self::assertSame( Pioneer_Hours::INPUT_KEYS, array_keys( $request['body'] ) );
		self::assertSame( $this->fixture['auxiliarySaveResponse'], Mobile::save_pioneer_hours( $request['date'], $request['body'] ) );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.save' ) );
		// The same day again writes nothing.
		$before = $this->writes();
		self::assertSame( $this->fixture['auxiliarySaveResponse'], Mobile::save_pioneer_hours( $request['date'], $request['body'] ) );
		self::assertSame( $before, $this->writes() );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.save' ) );
		// creditKind may be left out, as for a regular pioneer's day without credit.
		$without_kind = $request['body'];
		unset( $without_kind['creditKind'] );
		self::assertSame( $this->fixture['auxiliarySaveResponse'], Mobile::save_pioneer_hours( $request['date'], $without_kind ) );

		// A month that is not approved is refused, for a save and for a delete.
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::save_pioneer_hours( '2026-11-05', $request['body'] ) );
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::delete_pioneer_hours( '2026-11-05' ) );
		self::assertCount( 0, $this->auditsNamed( 'pioneer_hours.delete' ) );

		// Credit hours are refused.
		$this->assertRefusedLikeFixture(
			'creditNotAllowed',
			static fn () => Mobile::save_pioneer_hours(
				'2026-12-06',
				array(
					'minutes'       => 60,
					'creditMinutes' => 60,
					'creditKind'    => 'ldc',
					'note'          => '',
				)
			)
		);

		// An empty day is refused without a word about credit hours; a regular pioneer keeps the old sentence.
		$empty = array(
			'minutes'       => 0,
			'creditMinutes' => 0,
			'creditKind'    => null,
			'note'          => '',
		);
		$this->assertRefusedLikeFixture( 'emptyAuxiliary', static fn () => Mobile::save_pioneer_hours( '2026-12-06', $empty ) );
		self::assertStringNotContainsStringIgnoringCase( 'credit', $this->fixture['refusals']['emptyAuxiliary']['body']['message'] );
		self::assertSame( $this->fixture['auxiliaryWording']['emptyDay'], $this->fixture['refusals']['emptyAuxiliary']['body']['message'] );
		self::assertSame( $this->fixture['refusals']['empty']['body']['code'], $this->fixture['refusals']['emptyAuxiliary']['body']['code'] );
		$this->usePublisherDevice();
		$this->assertRefusedLikeFixture( 'empty', static fn () => Mobile::save_pioneer_hours( '2026-12-06', $empty ) );

		// A delete in an approved month answers the fixture; a day with no entry there answers the unchanged month.
		$this->db->hours = array_values( array_filter( $this->db->hours, static fn ( array $row ): bool => 'p-auxiliary' !== $row['participant_id'] || '2026-12-12' !== $row['service_date'] ) );
		$this->usePublisherDevice( $aux_id );
		$delete = $this->fixture['auxiliaryDeleteRequest'];
		self::assertSame( $this->fixture['auxiliaryDeleteResponse'], Mobile::delete_pioneer_hours( $delete['date'] ) );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.delete' ) );
		self::assertSame( $this->fixture['auxiliaryDeleteResponse'], Mobile::delete_pioneer_hours( $delete['date'] ) );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.delete' ), 'Nothing was there the second time.' );
	}

	public function test_an_auxiliary_pioneer_chooses_the_goal_of_an_approved_month(): void {
		$aux_id  = $this->useAuxiliaryState( 'auxiliaryState' );
		$request = $this->fixture['auxiliarySaveGoalRequest'];
		self::assertSame( Pioneer_Hours::GOAL_INPUT_KEYS, array_keys( $request['body'] ) );
		self::assertSame( 15, $this->db->goals[0]['goal_hours'], 'The fixture\'s state holds 15 hours for December.' );

		self::assertSame( $this->fixture['auxiliarySaveGoalResponse'], Mobile::save_pioneer_hours_goal( $request['period'], $request['body'] ) );
		self::assertCount( 1, $this->db->goals, 'The month\'s one row is changed, not added to.' );
		self::assertSame( 30, $this->db->goals[0]['goal_hours'] );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.goal' ) );

		// The same goal again, for example after an answer that never arrived: nothing is written or audited.
		$before = $this->writes();
		self::assertSame( $this->fixture['auxiliarySaveGoalResponse'], Mobile::save_pioneer_hours_goal( $request['period'], $request['body'] ) );
		self::assertSame( $before, $this->writes() );
		self::assertCount( 1, $this->db->goals );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.goal' ) );

		// A month with no stored goal gets its row once; the repeat writes nothing.
		$april = Mobile::save_pioneer_hours_goal( '2027-04', array( 'goalHours' => 15 ) );
		self::assertSame( 15, $april['month']['goalHours'] );
		self::assertTrue( $april['month']['approved'] );
		self::assertCount( 2, $this->db->goals );
		self::assertCount( 2, $this->auditsNamed( 'pioneer_hours.goal' ) );
		$before = $this->writes();
		self::assertSame( $april, Mobile::save_pioneer_hours_goal( '2027-04', array( 'goalHours' => 15 ) ) );
		self::assertSame( $before, $this->writes() );
		self::assertCount( 2, $this->db->goals );
		self::assertCount( 2, $this->auditsNamed( 'pioneer_hours.goal' ) );

		// The audit trail says only that the person changed their own log: no month, no goal.
		$allowed = ( new ReflectionClassConstant( Audit::class, 'ALLOWED_METADATA' ) )->getValue();
		foreach ( $this->auditsNamed( 'pioneer_hours.goal' ) as $audit ) {
			self::assertSame( 'pioneer_hours', $audit['object_type'] );
			self::assertSame( $aux_id, $audit['object_id'] );
			self::assertSame( array( 'source' => 'participant-app' ), json_decode( (string) $audit['metadata'], true ) );
			$row = (string) json_encode( array( $audit['action_name'], $audit['object_type'], $audit['object_id'], $audit['metadata'] ) );
			foreach ( array( '2026-12', '2027-04', '202612', '202704', 'goal_hours', 'goalHours', 'period', '"15"', '"30"', ':15', ':30' ) as $never ) {
				self::assertStringNotContainsString( $never, $row );
			}
		}
		foreach ( array( 'goalHours', 'goal', 'goal_hours' ) as $never ) {
			self::assertNotContains( $never, $allowed );
		}

		// Refusals: another number, a month that is not approved, a month outside the two years, a regular pioneer.
		$this->assertRefusedLikeFixture( 'invalidGoal', static fn () => Mobile::save_pioneer_hours_goal( '2026-12', array( 'goalHours' => 20 ) ) );
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::save_pioneer_hours_goal( '2026-11', array( 'goalHours' => 15 ) ) );
		$this->assertRefusedLikeFixture( 'dateOutOfRange', static fn () => Mobile::save_pioneer_hours_goal( '2025-08', array( 'goalHours' => 15 ) ) );
		$this->assertRefused( 400, 'invalid_request', static fn () => Mobile::save_pioneer_hours_goal( '2026-12', array( 'goalHours' => '15' ) ) );
		$this->assertRefused( 400, 'invalid_request', static fn () => Mobile::save_pioneer_hours_goal( '2026-13', array( 'goalHours' => 15 ) ) );
		$this->usePublisherDevice( $this->pioneer );
		$this->assertRefusedLikeFixture( 'goalNotChangeable', static fn () => Mobile::save_pioneer_hours_goal( '2026-12', array( 'goalHours' => 15 ) ) );
		$this->usePublisherDevice( 'p-publisher' );
		$this->assertRefusedLikeFixture( 'notEligible', static fn () => Mobile::save_pioneer_hours_goal( '2026-12', array( 'goalHours' => 15 ) ) );
		self::assertCount( 2, $this->db->goals );
	}

	public function test_a_month_that_is_no_longer_approved_stays_readable_and_deletable_and_nothing_else(): void {
		$stopped = $this->useAuxiliaryState( 'auxiliaryReadOnlyState' );
		$me      = Mobile::me();
		foreach ( $this->fixture['meAuxiliaryReadOnly'] as $key => $value ) {
			self::assertSame( $value, $me[ $key ], $key );
		}
		self::assertArrayNotHasKey( 'pioneerHours', $me );
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours(), 'An older app is told what it was told before.' );

		$overview = Mobile::pioneer_hours( null, '1' );
		self::assertSame( $this->fixture['auxiliaryReadOnlyOverview'], $overview );
		$december = $overview['months'][3];
		self::assertSame( array( 'year', 'month', 'minutes', 'creditMinutes', 'entries', 'approved', 'readOnly', 'goalHours' ), array_keys( $december ) );
		self::assertFalse( $december['approved'] );
		self::assertTrue( $december['readOnly'] );
		self::assertSame( 240, $december['minutes'] );
		self::assertSame( 15, $december['goalHours'], 'The goal chosen while the month was approved is still shown.' );
		foreach ( $overview['months'] as $index => $month ) {
			if ( 3 !== $index ) {
				self::assertArrayNotHasKey( 'readOnly', $month, 'Only ever true, left out otherwise.' );
			}
			if ( ! $month['approved'] && 3 !== $index ) {
				self::assertSame( array( 'year', 'month', 'minutes', 'creditMinutes', 'entries', 'approved' ), array_keys( $month ) );
			}
		}
		self::assertSame( 360, $overview['totalMinutes'], 'The read-only month counts in the total.' );

		// Nothing in the read-only month can be added or changed, and its goal stays.
		$writes = $this->writes();
		foreach ( $this->fixture['auxiliaryReadOnlyRefused'] as $refused ) {
			$this->assertRefusedLikeFixture(
				$refused['refusal'],
				static fn () => match ( $refused['route'] ) {
					'save'     => Mobile::save_pioneer_hours( $refused['date'], $refused['body'] ),
					'saveGoal' => Mobile::save_pioneer_hours_goal( $refused['period'], $refused['body'] ),
					'delete'   => Mobile::delete_pioneer_hours( $refused['date'] ),
				}
			);
			self::assertSame( 403, $this->fixture['refusals'][ $refused['refusal'] ]['status'] );
		}
		self::assertSame( $writes, $this->writes() );
		self::assertSame( array(), $this->db->audits );
		self::assertSame( 240, $this->storedFor( $stopped, '2026-12-05' )['minutes'] );
		self::assertSame( 15, $this->db->goals[0]['goal_hours'] );

		// The approved month next to it works as always.
		$november = Mobile::save_pioneer_hours(
			'2026-11-14',
			array(
				'minutes'       => 60,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => '',
			)
		);
		self::assertTrue( $november['month']['approved'] );
		self::assertSame( 180, $november['month']['minutes'] );
		self::assertSame( 420, $november['totalMinutes'] );
		Mobile::delete_pioneer_hours( '2026-11-14' );

		// The day the read-only month holds can be deleted: the month is then an ordinary month that is not approved.
		$delete = $this->fixture['auxiliaryReadOnlyDeleteRequest'];
		self::assertSame( $this->fixture['auxiliaryReadOnlyDeleteResponse'], Mobile::delete_pioneer_hours( $delete['date'] ) );
		self::assertSame( array( 'year', 'month', 'minutes', 'creditMinutes', 'entries', 'approved' ), array_keys( $this->fixture['auxiliaryReadOnlyDeleteResponse']['month'] ) );
		self::assertCount( 2, $this->auditsNamed( 'pioneer_hours.delete' ) );
		self::assertSame( array( '2026-11-07' ), array_column( array_filter( $this->db->hours, static fn ( array $row ): bool => $row['participant_id'] === $stopped ), 'service_date' ) );
		// Nothing is left there, so the same delete again is refused like any other day of that month.
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::delete_pioneer_hours( $delete['date'] ) );
		self::assertTrue( Mobile::me()['pioneerHoursAuxiliary'], 'November is still approved.' );
	}

	public function test_someone_with_no_approved_month_left_stays_eligible_while_their_time_is_kept(): void {
		// Ticked by hand in WordPress in October, hours logged, then the tick was removed: no application, no start month.
		$former                            = 'p-former';
		$this->db->participants[ $former ] = $this->participant( 'Zanele', 'Mabaso', 'none' );
		$this->store(
			$former,
			array(
				'date'          => '2026-10-17',
				'minutes'       => 150,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => 'Harbour witnessing',
			),
			'former-1'
		);
		$this->store(
			$former,
			array(
				'date'          => '2026-04-11',
				'minutes'       => 90,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => '',
			),
			'former-2'
		);
		$this->usePublisherDevice( $former );

		self::assertTrue( Mobile::me()['pioneerHoursAuxiliary'] );
		self::assertArrayNotHasKey( 'pioneerHours', Mobile::me() );
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours() );
		$overview = Mobile::pioneer_hours( null, '1' );
		self::assertTrue( $overview['eligible'] );
		self::assertSame( array( 2027, 2026 ), $overview['serviceYears'], 'Both years hold a read-only month.' );
		self::assertSame( array(), $this->approvedMonths( $overview ) );
		self::assertSame( array( false, true ), array( $overview['months'][1]['approved'], $overview['months'][1]['readOnly'] ) );
		self::assertSame( 'Harbour witnessing', $overview['months'][1]['entries'][0]['note'] );
		self::assertSame( 30, $overview['months'][1]['goalHours'] );
		self::assertSame( 150, $overview['totalMinutes'] );
		$previous = Mobile::pioneer_hours( 2026, '1' );
		self::assertTrue( $previous['months'][7]['readOnly'] );
		self::assertSame( 90, $previous['totalMinutes'] );

		$day = array(
			'minutes'       => 60,
			'creditMinutes' => 0,
			'creditKind'    => null,
			'note'          => '',
		);
		// Not writable anywhere: not the read-only month, not this month.
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::save_pioneer_hours( '2026-10-17', $day ) );
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::save_pioneer_hours( '2026-12-13', $day ) );
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::save_pioneer_hours_goal( '2026-10', array( 'goalHours' => 15 ) ) );
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::delete_pioneer_hours( '2026-10-18' ) );
		self::assertSame( array(), $this->db->goals );

		// Deletable, day by day. Once the last day is gone nothing keeps the person eligible.
		$gone = Mobile::delete_pioneer_hours( '2026-10-17' );
		self::assertSame( array( 0, array(), false ), array( $gone['month']['minutes'], $gone['month']['entries'], $gone['month']['approved'] ) );
		self::assertArrayNotHasKey( 'readOnly', $gone['month'] );
		self::assertTrue( Mobile::me()['pioneerHoursAuxiliary'], 'April of last service year is still kept.' );
		self::assertSame( array( 2026 ), Mobile::pioneer_hours( null, '1' )['serviceYears'] );
		Mobile::delete_pioneer_hours( '2026-04-11' );
		self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', Mobile::me() );
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( null, '1' ) );
		$this->assertRefusedLikeFixture( 'notEligible', static fn () => Mobile::delete_pioneer_hours( '2026-04-11' ) );
		$this->assertRefusedLikeFixture( 'notEligible', static fn () => Mobile::save_pioneer_hours( '2026-12-13', $day ) );
		self::assertCount( 2, $this->auditsNamed( 'pioneer_hours.delete' ) );
	}

	public function test_continuous_service_opens_the_months_from_its_start_and_never_earlier_ones(): void {
		// Ticked through an approved application before the start month was stored: the application gives it.
		$applied                            = 'p-aux-applied';
		$this->db->participants[ $applied ] = array( 'is_continuous_auxiliary' => 1 ) + $this->participant( 'Tami', 'Ndlovu', 'none' );
		$this->approve( $applied, '2026-11', true );
		$this->usePublisherDevice( $applied );
		$overview = Mobile::pioneer_hours( null, '1' );
		self::assertSame( array( '2026-11', '2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08' ), $this->approvedMonths( $overview ) );
		self::assertSame( array( 2027 ), $overview['serviceYears'] );

		// Ticked by hand in WordPress: approved only from the month the tick was set.
		$by_hand                            = 'p-aux-by-hand';
		$this->db->participants[ $by_hand ] = array(
			'is_continuous_auxiliary'    => 1,
			'continuous_auxiliary_since' => '202612',
		) + $this->participant( 'Sipho', 'Mokoena', 'none' );
		$this->usePublisherDevice( $by_hand );
		self::assertTrue( Mobile::me()['pioneerHoursAuxiliary'] );
		$overview = Mobile::pioneer_hours( null, '1' );
		self::assertSame( array( '2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08' ), $this->approvedMonths( $overview ) );
		self::assertSame( array( 2027 ), $overview['serviceYears'], 'No month of last service year is open.' );
		$day = array(
			'minutes'       => 60,
			'creditMinutes' => 0,
			'creditKind'    => null,
			'note'          => '',
		);
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::save_pioneer_hours( '2026-11-28', $day ) );
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::save_pioneer_hours_goal( '2026-11', array( 'goalHours' => 15 ) ) );
		$this->assertRefusedLikeFixture( 'monthNotApproved', static fn () => Mobile::save_pioneer_hours_goal( '2025-09', array( 'goalHours' => 15 ) ) );
		self::assertTrue( Mobile::save_pioneer_hours( '2026-12-01', $day )['month']['approved'] );

		// An earlier time of continuous service, a gap, and a new tick by hand: the gap is not opened.
		$again                            = 'p-aux-again';
		$this->db->participants[ $again ] = array(
			'is_continuous_auxiliary'    => 1,
			'continuous_auxiliary_since' => 202612,
		) + $this->participant( 'Nomsa', 'Zungu', 'none' );
		$this->approve( $again, '2025-10', true );
		$this->usePublisherDevice( $again );
		self::assertSame( array( '2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08' ), $this->approvedMonths( Mobile::pioneer_hours( 2027, '1' ) ) );
		self::assertSame( array( '2025-10' ), $this->approvedMonths( Mobile::pioneer_hours( 2026, '1' ) ), 'Only the month of the old approved application itself.' );

		// The upgrade stored the application's month as the start; the application was deleted two years later.
		$kept                            = 'p-aux-kept';
		$this->db->participants[ $kept ] = array(
			'is_continuous_auxiliary'    => 1,
			'continuous_auxiliary_since' => 202411,
		) + $this->participant( 'Lindiwe', 'Khumalo', 'none' );
		$this->usePublisherDevice( $kept );
		self::assertSame( array(), array_filter( $this->db->applications, static fn ( array $row ): bool => $kept === $row['participant_id'] ) );
		self::assertTrue( Mobile::me()['pioneerHoursAuxiliary'] );
		self::assertCount( 12, $this->approvedMonths( Mobile::pioneer_hours( 2027, '1' ) ) );
		self::assertCount( 12, $this->approvedMonths( Mobile::pioneer_hours( 2026, '1' ) ) );
		self::assertTrue( Mobile::save_pioneer_hours( '2026-12-02', $day )['month']['approved'] );

		// A tick with no known start opens nothing.
		$unknown                            = 'p-aux-unknown';
		$this->db->participants[ $unknown ] = array( 'is_continuous_auxiliary' => 1 ) + $this->participant( 'Vusi', 'Cele', 'none' );
		$this->usePublisherDevice( $unknown );
		self::assertArrayNotHasKey( 'pioneerHoursAuxiliary', Mobile::me() );
		self::assertSame( $this->fixture['notEligible'], Mobile::pioneer_hours( null, '1' ) );
		$this->assertRefusedLikeFixture( 'notEligible', static fn () => Mobile::save_pioneer_hours( '2026-12-01', $day ) );
	}

	public function test_the_start_month_is_stored_when_the_tick_is_set_and_cleared_when_it_is_removed(): void {
		$validated = new ReflectionMethod( Participants::class, 'validated' );
		$current   = array( 'gender' => 'F' ) + $this->participant( 'Sipho', 'Mokoena', 'none' );

		// The tick goes on: this month, in the congregation's time.
		$on = $validated->invoke( null, array( 'isContinuousAuxiliary' => true ), false, $current );
		self::assertSame( 1, $on['is_continuous_auxiliary'] );
		self::assertSame( 202612, $on['continuous_auxiliary_since'] );
		$GLOBALS['clm_test_now'] = '2026-12-31 23:30:00';
		self::assertSame( 202612, $validated->invoke( null, array( 'isContinuousAuxiliary' => true ), false, $current )['continuous_auxiliary_since'], '21:30 UTC is still December in Johannesburg.' );
		$GLOBALS['clm_test_now'] = $this->fixture['today'] . ' 08:30:00';

		// Saved again while ticked, or a change of something else: the stored start is kept.
		$ticked = array(
			'is_continuous_auxiliary'    => 1,
			'continuous_auxiliary_since' => 202610,
		) + $current;
		self::assertArrayNotHasKey( 'continuous_auxiliary_since', $validated->invoke( null, array( 'isContinuousAuxiliary' => true ), false, $ticked ) );
		self::assertArrayNotHasKey( 'continuous_auxiliary_since', $validated->invoke( null, array( 'firstName' => 'Sipho' ), false, $ticked ) );

		// The tick goes off: the start is cleared.
		$off = $validated->invoke( null, array( 'isContinuousAuxiliary' => false ), false, $ticked );
		self::assertSame( 0, $off['is_continuous_auxiliary'] );
		self::assertArrayHasKey( 'continuous_auxiliary_since', $off );
		self::assertNull( $off['continuous_auxiliary_since'] );
		// Off and staying off writes no start.
		self::assertArrayNotHasKey( 'continuous_auxiliary_since', $validated->invoke( null, array( 'isContinuousAuxiliary' => false ), false, $current ) );

		// The column is part of the same schema step, next to the tick.
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertStringContainsString( "is_continuous_auxiliary tinyint(1) unsigned NOT NULL DEFAULT 0,\n\t\t\tcontinuous_auxiliary_since mediumint(8) unsigned NULL,\n", $installer );
		// An approved application stores its own month with the tick.
		$auxiliary = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Auxiliary_Pioneer.php' ) );
		self::assertStringContainsString( "'is_continuous_auxiliary' => 1, 'continuous_auxiliary_since' => min( \$since, self::current_period_code() ),", $auxiliary );
		self::assertSame( 2, substr_count( $auxiliary, 'self::set_continuous( $person, ' ) );
	}

	public function test_credit_time_kept_from_regular_pioneering_survives_auxiliary_saves_and_deletes(): void {
		// Ruth stopped as a regular pioneer and December is approved as an auxiliary pioneer month.
		$this->db->participants[ $this->pioneer ]['pioneer_status'] = 'none';
		$this->approve( $this->pioneer, '2026-12' );
		$this->store(
			$this->pioneer,
			array(
				'date'          => '2026-12-10',
				'minutes'       => 120,
				'creditMinutes' => 180,
				'creditKind'    => 'bethel',
				'note'          => 'Morning',
			),
			'mixed-day'
		);
		$this->usePublisherDevice();

		// The 5th holds credit only (storedEntries) and is not sent; the 10th shows its time without the credit.
		$december = Mobile::pioneer_hours( null, '1' )['months'][3];
		self::assertSame( array( '2026-12-02', '2026-12-10' ), array_column( $december['entries'], 'date' ) );
		self::assertSame( array( 0, 0 ), array_column( $december['entries'], 'creditMinutes' ) );
		self::assertSame( 240, $december['minutes'] );
		self::assertSame( 0, $december['creditMinutes'] );

		// A save changes the time and the note only.
		$body  = array(
			'minutes'       => 150,
			'creditMinutes' => 0,
			'creditKind'    => null,
			'note'          => 'Morning and afternoon',
		);
		$saved = Mobile::save_pioneer_hours( '2026-12-10', $body );
		self::assertSame( 150, $this->entry( $saved, '2026-12-10' )['minutes'] );
		self::assertSame( 0, $this->entry( $saved, '2026-12-10' )['creditMinutes'] );
		$stored = $this->storedFor( $this->pioneer, '2026-12-10' );
		self::assertSame( array( 150, 180, 'bethel' ), array( $stored['minutes'], $stored['credit_minutes'], $stored['credit_kind'] ) );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.save' ) );
		// The same values again write nothing, although the stored credit differs from the 0 that was sent.
		$before = $this->writes();
		Mobile::save_pioneer_hours( '2026-12-10', $body );
		self::assertSame( $before, $this->writes() );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.save' ) );

		// A save on the day that seemed empty keeps its credit too.
		Mobile::save_pioneer_hours(
			'2026-12-05',
			array(
				'minutes'       => 60,
				'creditMinutes' => 0,
				'creditKind'    => null,
				'note'          => '',
			)
		);
		$stored = $this->storedFor( $this->pioneer, '2026-12-05' );
		self::assertSame( array( 60, 180, 'ldc' ), array( $stored['minutes'], $stored['credit_minutes'], $stored['credit_kind'] ) );
		self::assertNull( $stored['note_encrypted'], 'The note is what the person sent.' );

		// A delete of a day with credit clears the time and the note and keeps the row.
		$count   = count( $this->db->hours );
		$deleted = Mobile::delete_pioneer_hours( '2026-12-10' );
		self::assertNotContains( '2026-12-10', array_column( $deleted['month']['entries'], 'date' ) );
		self::assertCount( $count, $this->db->hours );
		$stored = $this->storedFor( $this->pioneer, '2026-12-10' );
		self::assertSame( array( 0, 180, 'bethel', null ), array( $stored['minutes'], $stored['credit_minutes'], $stored['credit_kind'], $stored['note_encrypted'] ) );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.delete' ) );
		// Again: nothing is shown there any more, so nothing is written or audited.
		$before = $this->writes();
		Mobile::delete_pioneer_hours( '2026-12-10' );
		self::assertSame( $before, $this->writes() );
		self::assertCount( 1, $this->auditsNamed( 'pioneer_hours.delete' ) );

		// A day without credit is deleted as before.
		Mobile::delete_pioneer_hours( '2026-12-02' );
		self::assertCount( $count - 1, $this->db->hours );
		self::assertCount( 2, $this->auditsNamed( 'pioneer_hours.delete' ) );

		// Back as a regular pioneer, the credit is all there.
		$this->db->participants[ $this->pioneer ]['pioneer_status'] = 'regular';
		$regular = Mobile::pioneer_hours()['months'][3];
		self::assertSame( 360, $regular['creditMinutes'] );
		self::assertSame( array( 'ldc', 'bethel' ), array_column( $regular['entries'], 'creditKind' ) );
	}

	public function test_goals_go_with_the_person_and_once_older_than_the_previous_service_year(): void {
		$goal            = static fn ( string $id, string $participant_id, int $year, int $month ): array => array(
			'id'             => $id,
			'participant_id' => $participant_id,
			'year'           => $year,
			'month'          => $month,
			'goal_hours'     => 15,
		);
		$this->db->goals = array(
			$goal( 'g-long-ago', 'p-1', 2024, 8 ),
			// Service year 2027 is current: the previous one began on 1 September 2025.
			$goal( 'g-last-month-out', 'p-1', 2025, 8 ),
			$goal( 'g-first-month-kept', 'p-1', 2025, 9 ),
			$goal( 'g-december-before', 'p-1', 2025, 12 ),
			$goal( 'g-now', 'p-1', 2026, 12 ),
			$goal( 'g-other', 'p-2', 2026, 12 ),
		);

		Pioneer_Hours::purge_goal_retention();
		self::assertSame( array( 'g-first-month-kept', 'g-december-before', 'g-now', 'g-other' ), array_column( $this->db->goals, 'id' ) );
		// The same months the daily job keeps of the days themselves.
		self::assertSame( '2025-09-01', Pioneer_Hours::retention_cutoff() );

		// On 1 September 2027 the kept window moves one year.
		$GLOBALS['clm_test_now'] = '2027-09-01 00:10:00';
		Pioneer_Hours::purge_goal_retention();
		self::assertSame( array( 'g-now', 'g-other' ), array_column( $this->db->goals, 'id' ) );
		$this->db->goals[] = $goal( 'g-aug-2026', 'p-2', 2026, 8 );
		$this->db->goals[] = $goal( 'g-sep-2026', 'p-2', 2026, 9 );
		Pioneer_Hours::purge_goal_retention();
		self::assertSame( array( 'g-now', 'g-other', 'g-sep-2026' ), array_column( $this->db->goals, 'id' ) );

		Pioneer_Hours::delete_for_participant( 'p-1' );
		self::assertSame( array( 'g-other', 'g-sep-2026' ), array_column( $this->db->goals, 'id' ) );
	}

	// ---- helpers ---------------------------------------------------------------------

	/** @return array<string,mixed> */
	private function participant( string $first, string $last, string $pioneer_status, int $active = 1, ?string $leave = null ): array {
		return array(
			'group_id'                => 1,
			'first_name'              => $first,
			'last_name'               => $last,
			'active'                  => $active,
			'leave_date'              => $leave,
			'pioneer_status'          => $pioneer_status,
			'is_baptized'             => 1,
			'is_continuous_auxiliary' => 0,
			'continuous_auxiliary_since' => null,
		);
	}

	/**
	 * Put one of the fixture's auxiliary states in the database and use that publisher's device.
	 *
	 * @param 'auxiliaryState'|'auxiliaryReadOnlyState' $name Fixture key.
	 */
	private function useAuxiliaryState( string $name ): string {
		$state = $this->fixture[ $name ];
		$me    = 'auxiliaryState' === $name ? $this->fixture['meAuxiliary'] : $this->fixture['meAuxiliaryReadOnly'];
		$id    = (string) $state['participantId'];
		self::assertSame( $id, $me['participant']['participantId'] );
		[ $first, $last ]              = explode( ' ', (string) $me['participant']['displayName'] );
		$this->db->participants[ $id ] = array( 'is_continuous_auxiliary' => $state['isContinuousAuxiliary'] ? 1 : 0 ) + $this->participant( $first, $last, (string) $state['pioneerStatus'] );
		foreach ( $state['approvedMonths'] as $period ) {
			$this->approve( $id, $period );
		}
		foreach ( $state['goals'] as $index => $goal ) {
			$this->db->goals[] = array(
				'id'             => $name . '-goal-' . $index,
				'participant_id' => $id,
				'year'           => (int) substr( $goal['period'], 0, 4 ),
				'month'          => (int) substr( $goal['period'], 5, 2 ),
				'goal_hours'     => $goal['goalHours'],
			);
		}
		foreach ( $state['storedEntries'] as $index => $entry ) {
			$this->store( $id, $entry, $name . '-entry-' . $index );
		}
		$this->usePublisherDevice( $id );
		return $id;
	}

	/** An approved application for one month ('YYYY-MM'). */
	private function approve( string $participant_id, string $period, bool $continuous = false ): void {
		$this->db->applications[] = array(
			'participant_id'        => $participant_id,
			'year'                  => (int) substr( $period, 0, 4 ),
			'month'                 => (int) substr( $period, 5, 2 ),
			'status'                => 'approved',
			'continuous'            => $continuous ? 1 : 0,
			'continuous_applied_at' => $continuous ? $period . '-01 00:00:00' : null,
		);
	}

	/**
	 * @param array<string,mixed> $overview
	 * @return list<string> The approved months of an auxiliary answer, as 'YYYY-MM'.
	 */
	private function approvedMonths( array $overview ): array {
		$approved = array();
		foreach ( $overview['months'] as $month ) {
			if ( $month['approved'] ) {
				$approved[] = sprintf( '%04d-%02d', $month['year'], $month['month'] );
			}
		}
		return $approved;
	}

	/** @return list<string> The statements that write, in order. */
	private function writes(): array {
		return array_values( array_filter( $this->db->queries, static fn ( string $query ): bool => 1 === preg_match( '/\A(?:INSERT|UPDATE|DELETE) /', $query ) ) );
	}

	/** @param array{date:string,minutes:int,creditMinutes:int,creditKind?:string|null,note:string} $entry */
	private function store( string $participant_id, array $entry, string $id ): void {
		$this->db->hours[] = array(
			'id'             => $id,
			'participant_id' => $participant_id,
			'service_date'   => $entry['date'],
			'minutes'        => $entry['minutes'],
			'credit_minutes' => $entry['creditMinutes'],
			'credit_kind'    => $entry['creditKind'] ?? null,
			'note_encrypted' => '' === $entry['note'] ? null : \CLM\OverseerSuite\Domain\Security::encrypt_json( array( 'note' => $entry['note'] ), 'pioneer_hours.note', $id, null ),
			'created_at'     => '2026-12-01 10:00:00',
			'updated_at'     => '2026-12-01 10:00:00',
		);
	}

	/** @return array<string,mixed> */
	private function storedFor( string $participant_id, string $date ): array {
		foreach ( $this->db->hours as $row ) {
			if ( $row['participant_id'] === $participant_id && $row['service_date'] === $date ) {
				return $row;
			}
		}
		self::fail( 'No entry is stored for ' . $date . '.' );
	}

	/**
	 * @param array<string,mixed> $answer
	 * @return array{date:string,minutes:int,creditMinutes:int,creditKind:string|null,note:string}
	 */
	private function entry( array $answer, string $date ): array {
		foreach ( $answer['month']['entries'] as $entry ) {
			if ( $entry['date'] === $date ) {
				return $entry;
			}
		}
		self::fail( 'The answer has no entry for ' . $date . '.' );
	}

	/**
	 * Save a day that has credit time only.
	 *
	 * @return array<string,mixed>
	 */
	private function saveCredit( string $date, int $credit_minutes, string $kind = 'ldc' ): array {
		return Mobile::save_pioneer_hours(
			$date,
			array(
				'minutes'       => 0,
				'creditMinutes' => $credit_minutes,
				'creditKind'    => $kind,
				'note'          => '',
			)
		);
	}

	private function usePublisherDevice( ?string $participant_id = null ): void {
		$GLOBALS['clm_test_current_user_id'] = 0;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'                 => $this->fixture['meEligible']['deviceId'],
				'mode'               => 'participant',
				'scopes'             => 'schedule:read assignments:self',
				'participant_id'     => $participant_id ?? $this->pioneer,
				'wp_user_id'         => null,
				'platform'           => 'android',
				'access_expires_at'  => '2026-12-13 09:30:00',
				'refresh_expires_at' => '2099-01-01 00:00:00',
			)
		);
	}

	private function useAdminDevice( ?string $participant_id ): void {
		$GLOBALS['clm_test_current_user_id']     = self::SECRETARY;
		$GLOBALS['clm_test_auth_cookie_user_id'] = self::SECRETARY;
		$GLOBALS['clm_test_session_token']       = '';
		$GLOBALS['current_user']                 = $GLOBALS['clm_test_users'][ self::SECRETARY ];
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		Special_Assignments::clear_cache();
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array(
				'id'                 => 'device-admin',
				'mode'               => 'admin',
				'scopes'             => 'schedule:read' . ( null === $participant_id ? '' : ' assignments:self' ),
				'participant_id'     => $participant_id,
				'wp_user_id'         => self::SECRETARY,
				'platform'           => 'android',
				'access_expires_at'  => '2026-12-13 09:30:00',
				'refresh_expires_at' => '2099-01-01 00:00:00',
			)
		);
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
