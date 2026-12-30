<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Events;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

final class SpecialEventsMobileWpdb {
	public string $prefix     = 'wp_';
	public string $options    = 'wp_options';
	public string $last_error = '';
	public int $insert_id     = 1;

	/** @var array<string,array<string,mixed>> */
	public array $events = array();

	/** @var array<string,array<string,mixed>> */
	public array $devices = array();

	/** @var list<array<string,mixed>> */
	public array $audit = array();

	/** @var array<string,mixed> */
	public array $profile_settings = array();

	/** @var array<int,list<int>> */
	public array $user_groups = array();

	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'se_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => array_values( $args ),
		);
		return $token;
	}

	public function query( string $query ): int {
		unset( $query );
		return 1;
	}

	public function get_var( string $token ): mixed {
		if ( 'SELECT DATABASE()' === $token ) {
			return 'clm_special_events_test';
		}
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		$table = (string) ( $args[0] ?? '' );
		if ( str_ends_with( $table, 'congregation_events' ) && str_contains( $query, 'SELECT COUNT(*)' ) ) {
			return (string) count( $this->events );
		}
		return null;
	}

	/** @return list<int> */
	public function get_col( string $token ): array {
		[ $query, $args ] = $this->resolve( $token );
		if ( str_contains( $query, 'SELECT og.group_id' ) ) {
			$uid = (int) end( $args );
			return $this->user_groups[ $uid ] ?? array();
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1' ) ) {
			return array( 1, 2 );
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, mixed $output = null ): ?array {
		unset( $output );
		[ $query, $args ] = $this->resolve( $token );
		$table            = (string) ( $args[0] ?? '' );
		if ( str_ends_with( $table, 'mobile_devices' ) ) {
			$id = (string) ( $args[1] ?? '' );
			return $this->devices[ $id ] ?? null;
		}
		if ( str_ends_with( $table, 'congregation_events' ) ) {
			$id = (string) ( $args[1] ?? '' );
			return $this->events[ $id ] ?? null;
		}
		unset( $query );
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, mixed $output = null ): array {
		unset( $output );
		[ $query, $args ] = $this->resolve( $token );
		$table            = (string) ( $args[0] ?? '' );
		if ( str_contains( $query, 'setting_key,setting_value,is_encrypted' ) ) {
			$rows = array();
			foreach ( array_slice( $args, 1 ) as $key ) {
				if ( is_string( $key ) && array_key_exists( $key, $this->profile_settings ) ) {
					$rows[] = array(
						'setting_key'   => $key,
						'setting_value' => wp_json_encode( $this->profile_settings[ $key ], JSON_THROW_ON_ERROR ),
						'is_encrypted'  => 0,
					);
				}
			}
			return $rows;
		}
		if ( str_ends_with( $table, 'congregation_events' ) ) {
			$rows = array_values( $this->events );
			usort(
				$rows,
				static fn( array $a, array $b ): int => array( $a['start_date'], $a['end_date'], $a['id'] )
					<=> array( $b['start_date'], $b['end_date'], $b['id'] )
			);
			if ( str_contains( $query, 'WHERE type = %s AND end_date >= %s AND start_date <= %s' ) ) {
				$type = (string) ( $args[1] ?? '' );
				$from = (string) ( $args[2] ?? '' );
				$to   = (string) ( $args[3] ?? '' );
				return array_values(
					array_filter(
						$rows,
						static fn( array $row ): bool => $type === (string) $row['type']
							&& (string) $row['end_date'] >= $from
							&& (string) $row['start_date'] <= $to
					)
				);
			}
			if ( str_contains( $query, 'end_date >= %s AND start_date <= %s' ) ) {
				$from  = (string) ( $args[1] ?? '' );
				$to    = (string) ( $args[2] ?? '' );
				$limit = (int) ( $args[3] ?? 60 );
				$rows  = array_values(
					array_filter(
						$rows,
						static fn( array $row ): bool => (string) $row['end_date'] >= $from
							&& (string) $row['start_date'] <= $to
					)
				);
				return array_slice( $rows, 0, $limit );
			}
			if ( str_contains( $query, 'WHERE end_date >= %s AND end_date < %s ORDER BY start_date DESC' ) ) {
				$since = (string) ( $args[1] ?? '' );
				$today = (string) ( $args[2] ?? '' );
				$limit = (int) ( $args[3] ?? 200 );
				$rows  = array_reverse(
					array_values(
						array_filter(
							$rows,
							static fn( array $row ): bool => (string) $row['end_date'] >= $since
								&& (string) $row['end_date'] < $today
						)
					)
				);
				return array_slice( $rows, 0, $limit );
			}
			if ( str_contains( $query, 'WHERE end_date >= %s' ) ) {
				$since = (string) ( $args[1] ?? '' );
				$limit = (int) ( $args[2] ?? 200 );
				$rows  = array_values(
					array_filter(
						$rows,
						static fn( array $row ): bool => (string) $row['end_date'] >= $since
					)
				);
				return array_slice( $rows, 0, $limit );
			}
			$limit = (int) end( $args );
			return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
		}
		return array();
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		if ( str_ends_with( $table, 'congregation_events' ) ) {
			$this->events[ (string) $data['id'] ] = $data;
		} elseif ( str_ends_with( $table, 'audit_log' ) ) {
			$this->audit[] = $data;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int|false {
		if ( str_ends_with( $table, 'congregation_events' ) ) {
			$id = (string) ( $where['id'] ?? '' );
			if ( ! isset( $this->events[ $id ] ) ) {
				return false;
			}
			$this->events[ $id ] = array_replace( $this->events[ $id ], $data );
		}
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, array $formats = array() ): int|false {
		unset( $formats );
		if ( str_ends_with( $table, 'congregation_events' ) ) {
			$id = (string) ( $where['id'] ?? '' );
			if ( ! isset( $this->events[ $id ] ) ) {
				return 0;
			}
			unset( $this->events[ $id ] );
		}
		return 1;
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolve( string $token ): array {
		if ( isset( $this->prepared[ $token ] ) ) {
			$entry = $this->prepared[ $token ];
			return array( $entry['query'], $entry['args'] );
		}
		return array( $token, array() );
	}
}

/**
 * Special events & weeks contract, Coordinator gate, public projections, and mobile CRUD.
 */
final class SpecialEventsMobileTest extends TestCase {
	private const COORDINATOR      = 901;
	private const SECRETARY        = 902;
	private const SERVICE_OVERSEER = 903;
	private const GROUP_OVERSEER   = 904;

	private mixed $originalWpdb;
	private string $originalNow;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private mixed $originalDevice;
	private SpecialEventsMobileWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->originalWpdb   = $GLOBALS['wpdb'];
		$this->originalNow    = (string) $GLOBALS['clm_test_now'];
		$this->originalUsers  = $GLOBALS['clm_test_users'];
		$device_prop          = new ReflectionProperty( Mobile::class, 'device' );
		$this->originalDevice = $device_prop->getValue();

		$GLOBALS['clm_test_now']          = '2027-01-11 09:00:00';
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$this->db                         = new SpecialEventsMobileWpdb();
		$this->db->user_groups            = array(
			self::COORDINATOR      => array( 1, 2 ),
			self::SECRETARY        => array( 1, 2 ),
			self::SERVICE_OVERSEER => array( 1, 2 ),
			self::GROUP_OVERSEER   => array( 1 ),
		);
		$GLOBALS['wpdb'] = $this->db;

		$GLOBALS['clm_test_users'][ self::COORDINATOR ]      = $this->account( self::COORDINATOR, Capabilities::ROLE_COORDINATOR );
		$GLOBALS['clm_test_users'][ self::SECRETARY ]        = $this->account( self::SECRETARY, Capabilities::ROLE_SECRETARY );
		$GLOBALS['clm_test_users'][ self::SERVICE_OVERSEER ] = $this->account( self::SERVICE_OVERSEER, Capabilities::ROLE_SERVICE_OVERSEER );
		$GLOBALS['clm_test_users'][ self::GROUP_OVERSEER ]   = $this->account( self::GROUP_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER );

		$this->fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-special-events-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked-in cross-client contract fixture.
			true,
			64,
			JSON_THROW_ON_ERROR
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset( $GLOBALS['clm_test_uuid_counter'] );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, $this->originalDevice );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	public function test_routes_types_and_limits_match_the_contract_fixture(): void {
		self::assertSame( $this->fixture['types']['order'], Events::TYPES );

		$mobile_routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		foreach ( $this->fixture['routes'] as $name => $route ) {
			$path  = str_replace( '{id}', '(?P<id>[A-Za-z0-9_-]{1,64})', (string) $route['path'] );
			$local = substr( $path, strlen( '/clm-mobile/v1' ) );
			$head  = "'" . $local . "',\n\t\t\t'" . $route['method'] . "',\n\t\t\t'" . $route['scope'] . "'";
			self::assertStringContainsString( $head, $mobile_routes, $name );
		}
		self::assertSame(
			Events::MOBILE_MAX_EVENTS,
			$this->fixture['limits']['maxEvents']
		);
		self::assertSame(
			Events::MOBILE_PAST_DAYS,
			$this->fixture['limits']['pastDays']
		);
		$mobile_source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertStringContainsString( '+180 days', $mobile_source );
		self::assertStringContainsString( "modify( '+180 days' )->format( 'Y-m-d' ), 24", $mobile_source );
		self::assertStringContainsString( 'public_events_between( $from, $to, 60 )', $mobile_source );
		self::assertSame( 180, $this->fixture['limits']['overviewDays'] );
		self::assertSame( 24, $this->fixture['limits']['overviewMaxEvents'] );
		self::assertSame( 60, $this->fixture['limits']['scheduleMaxEvents'] );
	}

	public function test_only_coordinator_admin_device_can_manage_special_events(): void {
		$can_manage                     = new ReflectionMethod( Mobile::class, 'device_can_manage_special_events' );
		$this->db->events['event-kept'] = $this->eventRow( 'event-kept', 'other', 'Kept title', '2027-02-01', '2027-02-01' );

		$this->setMobileDevice( 'dev-coord', self::COORDINATOR, 'admin', 'assignments:self schedule:read' );
		self::assertTrue( $can_manage->invoke( null, ( new ReflectionProperty( Mobile::class, 'device' ) )->getValue() ) );

		$participant_only = array(
			'id'             => 'dev-part',
			'wp_user_id'     => self::COORDINATOR,
			'participant_id' => 'p-1',
			'mode'           => 'participant',
			'scopes'         => 'assignments:self schedule:read',
			'revoked_at'     => null,
		);
		self::assertFalse( $can_manage->invoke( null, $participant_only ) );

		foreach ( array(
			'secretary'        => self::SECRETARY,
			'service_overseer' => self::SERVICE_OVERSEER,
			'group_overseer'   => self::GROUP_OVERSEER,
		) as $label => $user_id ) {
			$this->setMobileDevice( 'dev-' . $label, $user_id, 'admin', 'assignments:self schedule:read' );
			self::assertFalse(
				$can_manage->invoke( null, ( new ReflectionProperty( Mobile::class, 'device' ) )->getValue() ),
				$label . ' must not manage special events'
			);
			$this->assertDomainError(
				'special_events_forbidden',
				static fn(): array => Mobile::special_events()
			);
			$this->assertDomainError(
				'special_events_forbidden',
				fn(): array => Mobile::create_special_event( $this->fixture['create']['request'] )
			);
			$this->assertDomainError(
				'special_events_forbidden',
				fn(): array => Mobile::update_special_event( 'event-kept', $this->fixture['update']['request'] )
			);
			$this->assertDomainError(
				'special_events_forbidden',
				static fn(): array => Mobile::delete_special_event( 'event-kept' )
			);
			self::assertSame( 'Kept title', $this->db->events['event-kept']['label'], $label . ' must not change an event' );
		}
		self::assertSame( array(), $this->db->audit );
	}

	public function test_public_projections_omit_private_notes_and_sort_chronologically(): void {
		$this->setMobileDevice( 'dev-coord', self::COORDINATOR, 'admin', 'assignments:self schedule:read' );

		$memorial = Mobile::create_special_event(
			array(
				'type'      => 'memorial',
				'label'     => 'Memorial — 2027',
				'startDate' => '2027-03-22',
				'endDate'   => '2027-03-22',
				'notes'     => 'Private coordinator rehearsal note',
			)
		);
		$branch   = Mobile::create_special_event(
			array(
				'type'      => 'branch-visit',
				'label'     => 'Special branch visit streaming — Zone talk',
				'startDate' => '2027-02-07',
				'endDate'   => '2027-02-07',
				'notes'     => 'Stream test note',
			)
		);
		self::assertSame( 'memorial', $memorial['type'] );
		self::assertSame( 'branch-visit', $branch['type'] );
		self::assertSame( 'Private coordinator rehearsal note', $memorial['notes'] );

		$bundle = Mobile::special_events();
		self::assertSame( '2027-01-11', $bundle['today'] );
		self::assertSame( array( $branch['id'], $memorial['id'] ), array_column( $bundle['events'], 'id' ) );

		$overview = ( new ReflectionMethod( Mobile::class, 'own_special_events' ) )->invoke( null, '2027-01-11' );
		self::assertCount( 2, $overview );
		self::assertSame( array( $branch['id'], $memorial['id'] ), array_column( $overview, 'id' ) );
		foreach ( $overview as $item ) {
			self::assertArrayNotHasKey( 'notes', $item );
			self::assertArrayNotHasKey( 'circuitOverseerName', $item );
		}

		$sched_events = ( new ReflectionMethod( Mobile::class, 'schedule_special_events' ) )->invoke( null, '2027-02-01', '2027-02-28' );
		self::assertSame( array( $branch['id'] ), array_column( $sched_events, 'id' ) );
		self::assertArrayNotHasKey( 'notes', $sched_events[0] );

		$updated = Mobile::update_special_event(
			(string) $memorial['id'],
			array( 'label' => 'Updated Memorial Title' )
		);
		self::assertSame( 'Updated Memorial Title', $updated['label'] );

		self::assertSame( array( 'success' => true ), Mobile::delete_special_event( (string) $branch['id'] ) );
		self::assertArrayNotHasKey( (string) $branch['id'], $this->db->events );

		// Revoked Coordinator device fails even under the provisioning lock.
		$this->db->devices['dev-coord']['revoked_at'] = '2027-01-11 08:59:00';
		$this->assertDomainError(
			'mobile_auth_failed',
			static fn(): array => Mobile::delete_special_event( (string) $memorial['id'] )
		);
	}

	/**
	 * Every connected publisher receives the public projection, so it must
	 * carry only id, type, label, dates and which meetings it cancels: never notes or the circuit-visit
	 * programme, whatever the event type.
	 */
	public function test_public_projection_carries_only_id_type_label_and_dates(): void {
		$this->db->events = array(
			'event-co'    => $this->eventRow( 'event-co', 'circuit-visit', 'CO visit', '2027-02-02', '2027-02-07' ) + array(
				'notes'                 => 'Private CO hospitality note',
				'circuit_overseer_name' => 'Private Overseer Name',
				'service_talk_title'    => 'Private Talk Title',
				'closing_song_number'   => 77,
			),
			'event-other' => $this->eventRow( 'event-other', 'other', 'Hall closed', '2027-02-10', '2027-02-10' ) + array(
				'notes' => 'Private other note',
			),
		);
		$expected = array(
			array(
				'id'        => 'event-co',
				'type'      => 'circuit-visit',
				'label'     => 'CO visit',
				'startDate' => '2027-02-02',
				'endDate'   => '2027-02-07',
				'cancelsMidweek' => false,
				'cancelsWeekend' => false,
			),
			array(
				'id'        => 'event-other',
				'type'      => 'other',
				'label'     => 'Hall closed',
				'startDate' => '2027-02-10',
				'endDate'   => '2027-02-10',
				'cancelsMidweek' => false,
				'cancelsWeekend' => false,
			),
		);

		self::assertSame( $expected, Events::public_events_between( '2027-02-01', '2027-02-28' ) );
		self::assertSame( $expected, ( new ReflectionMethod( Mobile::class, 'own_special_events' ) )->invoke( null, '2027-01-11' ) );
		self::assertSame( $expected, ( new ReflectionMethod( Mobile::class, 'schedule_special_events' ) )->invoke( null, '2027-02-01', '2027-02-28' ) );
		foreach ( array( 'assignments', 'schedule' ) as $answer ) {
			foreach ( $this->fixture[ $answer ]['specialEvents'] as $item ) {
				self::assertSame( array( 'id', 'type', 'label', 'startDate', 'endDate', 'cancelsMidweek', 'cancelsWeekend' ), array_keys( $item ), $answer );
			}
		}
		$events = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Events.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertStringContainsString( "'SELECT id, type, label, start_date, end_date, cancels_midweek, cancels_weekend FROM %i WHERE end_date >= %s AND start_date <= %s", $events );
	}

	/** Which meetings an event cancels is its own choice; an older app's event follows the setting for its type. */
	public function test_an_event_stores_which_meetings_it_cancels(): void {
		$this->setMobileDevice( 'dev-coord', self::COORDINATOR, 'admin', 'assignments:self schedule:read' );
		self::assertSame( array( 'assembly', 'convention' ), Mobile::special_events()['cancellingTypes'] );
		$cancels  = static fn( array $event ): array => array( $event['cancelsMidweek'], $event['cancelsWeekend'] );
		$stored   = fn( array $event ): array => array( $this->db->events[ $event['id'] ]['cancels_midweek'] ?? null, $this->db->events[ $event['id'] ]['cancels_weekend'] ?? null );
		$assembly = array(
			'type'      => 'assembly',
			'label'     => 'Circuit assembly',
			'startDate' => '2027-02-13',
			'endDate'   => '2027-02-13',
		);

		$older = Mobile::create_special_event( $assembly );
		self::assertSame( array( null, null ), $stored( $older ) );
		self::assertSame( array( true, true ), $cancels( $older ) );

		$chosen = Mobile::update_special_event( (string) $older['id'], array( 'cancelsMidweek' => false, 'cancelsWeekend' => true ) );
		self::assertSame( array( 0, 1 ), $stored( $chosen ) );
		self::assertSame( array( false, true ), $cancels( $chosen ) );

		// An older app that saves the whole form keeps the choice while the type stays.
		$renamed = Mobile::update_special_event( (string) $older['id'], array( 'label' => 'Assembly with a visiting speaker' ) + $assembly );
		self::assertSame( array( false, true ), $cancels( $renamed ) );
		// And it does not carry an assembly's choice over to a Memorial, which cancels nothing here.
		$memorial = Mobile::update_special_event( (string) $older['id'], array( 'type' => 'memorial' ) + $assembly );
		self::assertSame( array( null, null ), $stored( $memorial ) );
		self::assertSame( array( false, false ), $cancels( $memorial ) );

		$branch = Mobile::create_special_event( $this->fixture['create']['request'] );
		self::assertSame( array( false, true ), $cancels( $branch ) );

		// A circuit visit moves the midweek meeting and never cancels one.
		$visit = array(
			'type'                => 'circuit-visit',
			'label'               => 'CO visit',
			'startDate'           => '2027-03-02',
			'endDate'             => '2027-03-07',
			'circuitOverseerName' => 'Samuel Ndlovu',
		);
		$this->assertDomainError( 'invalid_request', static fn(): array => Mobile::create_special_event( $visit + array( 'cancelsMidweek' => true ) ) );
		$this->assertDomainError( 'invalid_request', static fn(): array => Mobile::create_special_event( $assembly + array( 'cancelsMidweek' => 'sometimes' ) ) );
		$moved = Mobile::update_special_event( (string) $branch['id'], $visit );
		self::assertSame( array( null, null ), $stored( $moved ) );
		self::assertSame( array( false, false ), $cancels( $moved ) );
	}

	/**
	 * With more events in the window than one bundle holds, upcoming events
	 * stay and the oldest past ones are left out.
	 */
	public function test_mobile_bundle_keeps_upcoming_events_when_over_the_limit(): void {
		$this->setMobileDevice( 'dev-coord', self::COORDINATOR, 'admin', 'assignments:self schedule:read' );
		$day = new DateTimeImmutable( '2026-02-01' );
		for ( $i = 0; $i < Events::MOBILE_MAX_EVENTS; $i++ ) {
			$date                       = $day->modify( '+' . $i . ' days' )->format( 'Y-m-d' );
			$id                         = sprintf( 'past-%03d', $i );
			$this->db->events[ $id ] = $this->eventRow( $id, 'other', 'Past ' . $i, $date, $date );
		}
		foreach ( array( '2027-01-11', '2027-03-01', '2027-06-30' ) as $i => $date ) {
			$id                      = 'upcoming-' . $i;
			$this->db->events[ $id ] = $this->eventRow( $id, 'other', 'Upcoming ' . $i, $date, $date );
		}
		// Older than the 365-day window: never listed.
		$this->db->events['too-old'] = $this->eventRow( 'too-old', 'other', 'Too old', '2025-12-01', '2025-12-01' );

		$events = Mobile::special_events()['events'];
		$ids    = array_column( $events, 'id' );

		self::assertCount( Events::MOBILE_MAX_EVENTS, $events );
		self::assertSame( array( 'upcoming-0', 'upcoming-1', 'upcoming-2' ), array_slice( $ids, -3 ) );
		self::assertNotContains( 'too-old', $ids );
		self::assertNotContains( 'past-000', $ids );
		self::assertNotContains( 'past-002', $ids );
		self::assertSame( 'past-003', $ids[0] );
		$sorted = $events;
		usort( $sorted, static fn( array $a, array $b ): int => array( $a['startDate'], $a['endDate'], $a['id'] ) <=> array( $b['startDate'], $b['endDate'], $b['id'] ) );
		self::assertSame( $sorted, $events );
	}

	/**
	 * Clients map the fixture's error codes to messages, so each must be a code
	 * the server sends, with the same status.
	 */
	public function test_fixture_error_codes_are_the_codes_the_server_sends(): void {
		$sources = '';
		foreach ( array( 'includes/Domain/Events.php', 'includes/Mobile.php', 'includes/Domain/Domain_Error.php' ) as $file ) {
			$sources .= (string) file_get_contents( dirname( __DIR__ ) . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		}
		foreach ( $this->fixture['errors'] as $code => $status ) {
			self::assertMatchesRegularExpression(
				'/' . preg_quote( (string) $status, '/' ) . ',\s*(private readonly string \$error_code = )?\'' . preg_quote( (string) $code, '/' ) . '\'/',
				$sources,
				"The fixture error $code ($status) is not sent by the server."
			);
		}

		$this->setMobileDevice( 'dev-coord', self::COORDINATOR, 'admin', 'assignments:self schedule:read' );
		$this->assertDomainError( 'not_found', static fn(): array => Mobile::update_special_event( 'event-missing', array( 'label' => 'Missing' ) ) );
		$this->assertDomainError( 'not_found', static fn(): array => Mobile::delete_special_event( 'event-missing' ) );
		$this->assertDomainError(
			'invalid_request',
			static fn(): array => Mobile::create_special_event(
				array(
					'type'      => 'pioneer-school',
					'label'     => 'Unknown type',
					'startDate' => '2027-02-01',
					'endDate'   => '2027-02-01',
				)
			)
		);
		$co_visit = array(
			'type'                => 'circuit-visit',
			'label'               => 'CO visit',
			'startDate'           => '2027-02-02',
			'endDate'             => '2027-02-07',
			'circuitOverseerName' => 'Samuel Ndlovu',
		);
		$this->assertDomainError(
			'circuit_visit_week_span',
			static fn(): array => Mobile::create_special_event( array( 'endDate' => '2027-02-08' ) + $co_visit )
		);
		Mobile::create_special_event( $co_visit );
		$this->assertDomainError(
			'circuit_visit_week_conflict',
			static fn(): array => Mobile::create_special_event( array( 'startDate' => '2027-02-04' ) + $co_visit )
		);
	}

	/**
	 * Notes up to the stored maximum (what the Pi migration imports) can be
	 * saved, and the fixture tells the clients the same maximum.
	 */
	public function test_notes_limit_is_one_maximum_for_writes_imports_and_clients(): void {
		self::assertSame( Events::NOTES_MAX, $this->fixture['limits']['notesMaxChars'] );
		$import = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Import_Export.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		self::assertStringContainsString( "self::text( \$row['notes'] ?? '', Events::NOTES_MAX, false, 'event notes' )", $import );

		$this->setMobileDevice( 'dev-coord', self::COORDINATOR, 'admin', 'assignments:self schedule:read' );
		$event = array(
			'type'      => 'other',
			'label'     => 'Long notes',
			'startDate' => '2027-02-01',
			'endDate'   => '2027-02-01',
		);
		$saved = Mobile::create_special_event( array( 'notes' => str_repeat( 'é', Events::NOTES_MAX ) ) + $event );
		self::assertSame( Events::NOTES_MAX, mb_strlen( (string) $saved['notes'] ) );
		$this->assertDomainError(
			'invalid_request',
			static fn(): array => Mobile::create_special_event( array( 'notes' => str_repeat( 'a', Events::NOTES_MAX + 1 ) ) + $event )
		);
	}

	/**
	 * A save with every text field at its maximum in four-byte characters
	 * (what browsers and Android send unescaped) fits the JSON body limit of
	 * both the console and the mobile special-event routes.
	 */
	public function test_full_length_multibyte_event_fits_every_write_route_body_limit(): void {
		$console = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$mobile  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$limits  = array();
		foreach ( array( "self::route( '/events', 'POST'", "self::route( '/events/(?P<id>[A-Za-z0-9_-]{1,64})', 'PATCH'" ) as $head ) {
			$start = strpos( $console, $head );
			self::assertNotFalse( $start, $head );
			$line = substr( $console, $start, (int) strpos( $console, "\n", $start ) - $start );
			self::assertSame( 1, preg_match( "/'cancelsWeekend' \\), (\\d+) \\)/", $line, $match ), $head );
			$limits[ $head ] = (int) $match[1];
		}
		foreach ( array( "'/special-events',\n\t\t\t'POST'", "'/special-events/(?P<id>[A-Za-z0-9_-]{1,64})',\n\t\t\t'PUT'" ) as $head ) {
			$start = strpos( $mobile, $head );
			self::assertNotFalse( $start, $head );
			self::assertSame( 1, preg_match( '/\$special_event_keys, (\d+) \)/', substr( $mobile, $start, 600 ), $match ), $head );
			$limits[ $head ] = (int) $match[1];
		}

		$emoji = "\u{1F600}";
		$body  = (string) json_encode(
			array(
				'type'                => 'circuit-visit',
				'label'               => str_repeat( $emoji, 190 ),
				'startDate'           => '2027-02-02',
				'endDate'             => '2027-02-07',
				'notes'               => str_repeat( $emoji, Events::NOTES_MAX ),
				'circuitOverseerName' => str_repeat( $emoji, 190 ),
				'serviceTalkTitle'    => str_repeat( $emoji, 500 ),
				'closingSongNumber'   => 151,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		self::assertGreaterThan( 8192, strlen( $body ) );
		foreach ( $limits as $head => $limit ) {
			$request = new WP_REST_Request( 'POST', '/clm/v1/events' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( $body );
			$parsed = \CLM\OverseerSuite\Rest\Controller::body(
				$request,
				array( 'type', 'label', 'startDate', 'endDate', 'notes', 'circuitOverseerName', 'serviceTalkTitle', 'closingSongNumber' ),
				$limit
			);
			self::assertSame( Events::NOTES_MAX, mb_strlen( (string) $parsed['notes'] ), $head );
		}
	}

	/** @return array<string,mixed> */
	private function eventRow( string $id, string $type, string $label, string $start, string $end ): array {
		return array(
			'id'                    => $id,
			'type'                  => $type,
			'label'                 => $label,
			'start_date'            => $start,
			'end_date'              => $end,
			'notes'                 => null,
			'circuit_overseer_name' => null,
			'service_talk_title'    => null,
			'closing_song_number'   => null,
			'created_at'            => '2026-12-01 09:00:00',
			'updated_at'            => null,
		);
	}

	private function setMobileDevice( string $id, int $user_id, string $mode, string $scopes ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		$row                     = array(
			'id'             => $id,
			'wp_user_id'     => $user_id,
			'participant_id' => 'participant-1',
			'mode'           => $mode,
			'scopes'         => $scopes,
			'revoked_at'     => null,
		);
		$this->db->devices[ $id ] = $row;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, $row );
	}

	private function account( int $id, string $role ): WP_User {
		$caps = array_fill_keys( Capabilities::all(), false );
		foreach ( Capabilities::role_defaults( $role ) as $capability ) {
			$caps[ $capability ] = true;
		}
		return new WP_User( $id, array( $role ), $caps + array( $role => true ) );
	}

	private function assertDomainError( string $code, callable $callback ): void {
		try {
			$callback();
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code(), $error->getMessage() );
			self::assertSame( $this->fixture['errors'][ $code ] ?? $error->status(), $error->status(), $code );
			return;
		}
		self::fail( 'Expected ' . $code );
	}
}
