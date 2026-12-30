<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Public_Talk_Hospitality;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\TestCase;

/**
 * In-memory wpdb stub for testing hospitality host assignment, clearing,
 * notifications, push reminders, and mobile overview integration.
 */
final class PublicTalkHospitalityRoleWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 0;

	/** @var array<string,array<string,mixed>> */
	public array $talks = array();
	/** @var array<string,array<string,mixed>> */
	public array $hosts = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<array<string,mixed>> */
	public array $notifications = array();
	/** @var array<string,string> Who gives a public talk elsewhere, by date. */
	public array $awaySpeakers = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array<string,mixed>> */
	public array $events = array();

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%[isd]/',
			static function ( array $match ) use ( &$index, $args ): string {
				$value = $args[ $index++ ] ?? '';
				return match ( $match[0] ) {
					'%i'    => (string) $value,
					'%d'    => (string) (int) $value,
					default => "'" . (string) $value . "'",
				};
			},
			$query
		);
	}

	public function query( string $query ): int {
		$this->queries[] = $query;
		return 1;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, string $output = 'ARRAY_A' ): ?array {
		unset( $output );
		$this->queries[] = $query;
		if ( str_contains( $query, 'wp_clm_public_talks' ) ) {
			if ( 1 === preg_match( "/WHERE (?:t\.)?id = '([^']+)'/", $query, $m ) ) {
				return $this->talks[ $m[1] ] ?? null;
			}
		}
		if ( str_contains( $query, 'wp_clm_participants' ) ) {
			if ( 1 === preg_match( "/WHERE id = '([^']+)'/", $query, $m ) ) {
				$row = $this->participants[ $m[1] ] ?? null;
				if ( ! is_array( $row ) ) {
					return null;
				}
				if ( str_contains( $query, 'active = 1' ) && 1 !== (int) ( $row['active'] ?? 0 ) ) {
					return null;
				}
				if ( 1 === preg_match( "/leave_date >= '([0-9]{4}-[0-9]{2}-[0-9]{2})'/", $query, $lm ) ) {
					$leave = $row['leave_date'] ?? null;
					if ( null !== $leave && (string) $leave < $lm[1] ) {
						return null;
					}
				}
				return $row;
			}
		}
		return null;
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( str_contains( $query, 'SELECT DATABASE()' ) ) {
			return 'clm_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'wp_clm_public_talk_hosts' ) ) {
			if ( 1 === preg_match( "/WHERE talk_id = '([^']+)'/", $query, $m ) ) {
				return $this->hosts[ $m[1] ]['participant_id'] ?? null;
			}
		}
		return null;
	}

	/** @return list<string> */
	public function get_col( string $query ): array {
		$this->queries[] = $query;
		if ( str_contains( $query, 'talk.id IS NULL' ) ) {
			return array_map( 'strval', array_keys( array_diff_key( $this->hosts, $this->talks ) ) );
		}
		if ( str_contains( $query, 'wp_clm_groups' ) ) {
			return array( '1' );
		}
		if ( str_contains( $query, 'wp_clm_public_talk_hosts' ) && 1 === preg_match( "/participant_id = '([^']+)'/", $query, $m ) ) {
			return array_map( 'strval', array_keys( array_filter( $this->hosts, static fn( array $host ): bool => $host['participant_id'] === $m[1] ) ) );
		}
		return array();
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $output = 'ARRAY_A' ): array {
		unset( $output );
		$this->queries[] = $query;
		if ( str_contains( $query, 'wp_clm_public_talk_hosts' ) && str_contains( $query, 'INNER JOIN wp_clm_public_talks' ) ) {
			preg_match_all( "/'([0-9]{4}-[0-9]{2}-[0-9]{2})'/", $query, $dates );
			$allowed_dates = $dates[1] ?? array();
			$rows          = array();
			foreach ( $this->hosts as $talk_id => $host ) {
				$talk = $this->talks[ $talk_id ] ?? null;
				if ( ! is_array( $talk ) ) {
					continue;
				}
				if (
					in_array( (string) $talk['date'], $allowed_dates, true )
					&& 'cancelled' !== (string) $talk['status']
					&& 0 === (int) $talk['is_local']
				) {
					$rows[] = array( 'participant_id' => (string) $host['participant_id'], 'id' => (string) $talk_id, 'date' => (string) $talk['date'] );
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'wp_clm_public_talk_hosts' ) && str_contains( $query, 'host.talk_id IN' ) ) {
			$rows = array();
			foreach ( $this->hosts as $talk_id => $host ) {
				if ( str_contains( $query, "'" . $talk_id . "'" ) ) {
					$rows[] = array(
						'talk_id'        => $talk_id,
						'participant_id' => $host['participant_id'],
						'first_name'     => $this->participants[ $host['participant_id'] ]['first_name'] ?? null,
						'last_name'      => $this->participants[ $host['participant_id'] ]['last_name'] ?? null,
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'wp_clm_public_talk_away' ) && 1 === preg_match( "/date = '([^']+)'/", $query, $m ) ) {
			return isset( $this->awaySpeakers[ $m[1] ] ) ? array( array( 'participant_id' => $this->awaySpeakers[ $m[1] ] ) ) : array();
		}
		if ( str_contains( $query, 'wp_clm_congregation_events' ) ) {
			return $this->events;
		}
		return array();
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'public_talk_hosts' ) ) {
			$this->hosts[ (string) $data['talk_id'] ] = $data;
			return 1;
		}
		if ( str_contains( $table, 'audit_log' ) ) {
			$this->insert_id++;
			$this->audits[] = $data;
			return 1;
		}
		if ( str_contains( $table, 'notifications' ) ) {
			$this->notifications[] = $data;
			return 1;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int {
		if ( str_contains( $table, 'public_talk_hosts' ) ) {
			$talk_id = (string) ( $where['talk_id'] ?? '' );
			if ( isset( $this->hosts[ $talk_id ] ) ) {
				$this->hosts[ $talk_id ] = array_merge( $this->hosts[ $talk_id ], $data );
				return 1;
			}
			return 0;
		}
		if ( str_ends_with( $table, 'clm_public_talks' ) && isset( $this->talks[ (string) ( $where['id'] ?? '' ) ] ) ) {
			$this->talks[ (string) $where['id'] ] = array_merge( $this->talks[ (string) $where['id'] ], $data );
		}
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where ): int {
		$this->queries[] = 'DELETE FROM ' . $table . " WHERE id = '" . (string) reset( $where ) . "'";
		if ( str_contains( $table, 'public_talk_hosts' ) ) {
			$before      = count( $this->hosts );
			$this->hosts = array_filter(
				$this->hosts,
				static fn( array $host ): bool => array() !== array_diff_assoc( $where, array_map( 'strval', $host ) )
			);
			return $before - count( $this->hosts );
		}
		return 0;
	}
}

final class PublicTalkHospitalityRoleTest extends TestCase {
	private mixed $originalWpdb;
	private string $originalNow;
	private mixed $originalUsers;
	private int $originalUserId;
	private mixed $originalOverrides;

	protected function setUp(): void {
		$this->originalWpdb      = $GLOBALS['wpdb'];
		$this->originalNow       = (string) $GLOBALS['clm_test_now'];
		$this->originalUsers     = $GLOBALS['clm_test_users'];
		$this->originalUserId    = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalOverrides = $GLOBALS['clm_test_user_can_overrides'];
		$GLOBALS['clm_test_now']                = '2030-04-10 09:00:00';
		$GLOBALS['clm_test_users'][777]         = new WP_User( 777, array( 'clm_coordinator' ), array( 'clm_manage_public_talks' => true ) );
		$GLOBALS['clm_test_users'][778]         = new WP_User( 778, array(), array() );
		$GLOBALS['clm_test_current_user_id']    = 777;
		$GLOBALS['clm_test_user_can_overrides'][777]['clm_manage_public_talks'] = true;
		$GLOBALS['clm_test_user_can_overrides'][778]['clm_manage_public_talks'] = false;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                        = $this->originalWpdb;
		$GLOBALS['clm_test_now']                = $this->originalNow;
		$GLOBALS['clm_test_users']              = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id']    = $this->originalUserId;
		$GLOBALS['clm_test_user_can_overrides'] = $this->originalOverrides;
	}

	public function test_assign_and_clear_enforce_capability_active_participant_talk_eligibility_and_audit(): void {
		$wpdb = new PublicTalkHospitalityRoleWpdb();
		$wpdb->talks = array(
			'talk-visiting'  => array(
				'id'          => 'talk-visiting',
				'date'        => '2030-04-14',
				'status'      => 'planned',
				'is_local'    => 0,
				'row_version' => 1,
			),
			'talk-local'     => array(
				'id'       => 'talk-local',
				'date'     => '2030-04-14',
				'status'   => 'planned',
				'is_local' => 1,
			),
			'talk-cancelled' => array(
				'id'       => 'talk-cancelled',
				'date'     => '2030-04-14',
				'status'   => 'cancelled',
				'is_local' => 0,
			),
			'talk-past'      => array(
				'id'       => 'talk-past',
				'date'     => '2030-04-07',
				'status'   => 'planned',
				'is_local' => 0,
			),
		);
		$wpdb->participants = array(
			'host-a'   => array(
				'id'         => 'host-a',
				'active'     => 1,
				'leave_date' => null,
			),
			'host-b'   => array(
				'id'         => 'host-b',
				'active'     => 1,
				'leave_date' => null,
			),
			'inactive' => array(
				'id'         => 'inactive',
				'active'     => 0,
				'leave_date' => null,
			),
			'left'     => array(
				'id'         => 'left',
				'active'     => 1,
				'leave_date' => '2030-04-01',
			),
		);
		$GLOBALS['wpdb'] = $wpdb;

		// Assign host-a to visiting talk.
		Public_Talk_Hospitality::assign( 'talk-visiting', 'host-a' );
		self::assertSame( 'host-a', $wpdb->hosts['talk-visiting']['participant_id'] );
		self::assertCount( 1, $wpdb->audits );
		self::assertSame( 'talk.hospitality.assign', $wpdb->audits[0]['action_name'] );

		// Replacing with host-b updates the row and audits.
		Public_Talk_Hospitality::assign( 'talk-visiting', 'host-b' );
		self::assertSame( 'host-b', $wpdb->hosts['talk-visiting']['participant_id'] );
		self::assertCount( 2, $wpdb->audits );

		// Assigning the same host is a no-op (no duplicate audit).
		Public_Talk_Hospitality::assign( 'talk-visiting', 'host-b' );
		self::assertCount( 2, $wpdb->audits );

		// Clearing removes the host and audits.
		Public_Talk_Hospitality::clear( 'talk-visiting' );
		self::assertArrayNotHasKey( 'talk-visiting', $wpdb->hosts );
		self::assertCount( 3, $wpdb->audits );
		self::assertSame( 'talk.hospitality.clear', $wpdb->audits[2]['action_name'] );

		// Rejects local, cancelled, and past talks.
		foreach ( array( 'talk-local', 'talk-cancelled', 'talk-past' ) as $ineligible ) {
			try {
				Public_Talk_Hospitality::assign( $ineligible, 'host-a' );
				self::fail( "Expected Domain_Error for $ineligible" );
			} catch ( Domain_Error $e ) {
				self::assertSame( 409, $e->status() );
				self::assertSame( 'hospitality_unavailable', $e->error_code() );
			}
		}

		// Rejects missing, inactive, and departed participants.
		foreach (
			array(
				'missing-host' => array( 400, 'invalid_hospitality_host' ),
				'inactive'     => array( 400, 'invalid_hospitality_host' ),
				'left'         => array( 409, 'talk_assignee_ineligible' ),
			) as $bad_host => $refusal
		) {
			try {
				Public_Talk_Hospitality::assign( 'talk-visiting', $bad_host );
				self::fail( "Expected Domain_Error for $bad_host" );
			} catch ( Domain_Error $e ) {
				self::assertSame( $refusal, array( $e->status(), $e->error_code() ), $bad_host );
			}
		}

		// Rejects callers without clm_manage_public_talks.
		$GLOBALS['clm_test_current_user_id'] = 778;
		try {
			Public_Talk_Hospitality::assign( 'talk-visiting', 'host-a' );
			self::fail( 'Expected capability error on assign' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 403, $e->status() );
		}
		try {
			Public_Talk_Hospitality::clear( 'talk-visiting' );
			self::fail( 'Expected capability error on clear' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 403, $e->status() );
		}
	}

	/**
	 * Two visiting talks, open to an edit screen, and publishers who differ only
	 * in when they can host: 2030-04-14 and 2030-04-21 are Sundays.
	 */
	private function talks_with_publishers(): PublicTalkHospitalityRoleWpdb {
		$wpdb = new PublicTalkHospitalityRoleWpdb();
		$talk = static fn( string $id, string $date, int $version ): array => array(
			'id'                               => $id,
			'date'                             => $date,
			'title'                            => 'Why Pray?',
			'talk_number'                      => null,
			'song_number'                      => null,
			'outline_id'                       => null,
			'custom_outline'                   => 0,
			'is_local'                         => 0,
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
			'status'                           => 'planned',
			'hospitality_group_ids'            => '',
			'row_version'                      => $version,
			'speaker_payload_encrypted'        => Security::encrypt_json(
				array(
					'speakerName'         => 'Vic Visitor',
					'speakerCongregation' => 'Hollybank',
					'speakerEmail'        => '',
					'mediaNotes'          => '',
					'notes'               => '',
				),
				'talk.speaker',
				$id,
				null
			),
			'has_media'                        => 0,
			'hospitality'                      => 1,
			'media_id'                         => null,
			'reminded7_at'                     => null,
			'reminded1_at'                     => null,
			'created_at'                       => '2030-03-01 08:00:00',
			'updated_at'                       => '2030-04-01 08:00:00',
		);
		$wpdb->talks['talk-14'] = $talk( 'talk-14', '2030-04-14', 3 );
		$wpdb->talks['talk-21'] = $talk( 'talk-21', '2030-04-21', 8 );
		$away                   = static fn( string $start, string $end, string $days ): string => (string) wp_json_encode(
			array( array( 'start' => $start, 'end' => $end, 'days' => $days, 'note' => '' ) )
		);
		foreach (
			array(
				'free'         => array(),
				'other'        => array(),
				// The leave date is the last day with the congregation.
				'leaves-14'    => array( 'leave_date' => '2030-04-14' ),
				'joins-21'     => array( 'join_date' => '2030-04-21' ),
				'away-21'      => array( 'away_periods' => $away( '2030-04-19', '2030-04-22', 'both' ) ),
				'midweek-away' => array( 'away_periods' => $away( '2030-04-08', '2030-04-28', 'midweek' ) ),
				'speaks-21'    => array(),
			) as $id => $change
		) {
			$wpdb->participants[ $id ] = $change + array(
				'id'                        => $id,
				'group_id'                  => 1,
				'active'                    => 1,
				'join_date'                 => null,
				'leave_date'                => null,
				'away_periods'              => null,
				'private_payload_encrypted' => null,
			);
		}
		$wpdb->awaySpeakers = array( '2030-04-21' => 'speaks-21' );
		$GLOBALS['wpdb']    = $wpdb;
		return $wpdb;
	}

	/** @param array{0:int,1:string} $expected Status and code. */
	private static function assert_refused( array $expected, callable $attempt, string $why ): Domain_Error {
		try {
			$attempt();
		} catch ( Domain_Error $error ) {
			self::assertSame( $expected, array( $error->status(), $error->error_code() ), $why );
			return $error;
		}
		self::fail( $why );
	}

	public function test_an_offer_or_withdrawal_moves_the_talks_version_so_an_older_copy_cannot_undo_it(): void {
		$wpdb     = $this->talks_with_publishers();
		$conflict = array( 409, 'version_conflict' );

		// The coordinator opened version 3 before the publisher offered.
		Public_Talk_Hospitality::offer( 'free', 'talk-14' );
		self::assertSame( 4, $wpdb->talks['talk-14']['row_version'] );
		self::assertNotSame( '2030-04-01 08:00:00', $wpdb->talks['talk-14']['updated_at'] );
		foreach ( array( null, 'other' ) as $older_choice ) {
			self::assert_refused(
				$conflict,
				static fn() => Public_Talks::update( 'talk-14', array( 'hospitalityHostId' => $older_choice, 'expectedVersion' => 3 ) ),
				'A save from before the offer must not remove or replace it.'
			);
		}
		self::assertSame( 'free', $wpdb->hosts['talk-14']['participant_id'] );

		// Nothing changes, so the version stays.
		Public_Talk_Hospitality::offer( 'free', 'talk-14' );
		Public_Talk_Hospitality::withdraw( 'other', 'talk-14' );
		self::assertSame( 4, $wpdb->talks['talk-14']['row_version'] );

		Public_Talk_Hospitality::withdraw( 'free', 'talk-14' );
		self::assertArrayNotHasKey( 'talk-14', $wpdb->hosts );
		self::assertSame( 5, $wpdb->talks['talk-14']['row_version'] );
		self::assert_refused(
			$conflict,
			static fn() => Public_Talks::update( 'talk-14', array( 'title' => 'New title', 'expectedVersion' => 4 ) ),
			'A save from before the withdrawal is refused too.'
		);

		// With the talk as it is now, the coordinator's choice is saved, one version on.
		Public_Talks::update( 'talk-14', array( 'hospitalityHostId' => 'other', 'expectedVersion' => 5 ) );
		self::assertSame( 'other', $wpdb->hosts['talk-14']['participant_id'] );
		self::assertSame( 6, $wpdb->talks['talk-14']['row_version'] );
	}

	public function test_an_offer_waits_for_a_departure_or_an_away_talk_being_saved(): void {
		$wpdb          = $this->talks_with_publishers();
		$wpdb->queries = array();
		Public_Talk_Hospitality::offer( 'free', 'talk-14' );

		// Both look for a host under this lock, so an offer must take it before its transaction.
		$steps = array_values(
			array_filter(
				array_map(
					static fn( string $query ): string => 1 === preg_match( '/GET_LOCK|START TRANSACTION|COMMIT|RELEASE_LOCK/', $query, $step ) ? $step[0] : '',
					$wpdb->queries
				)
			)
		);
		self::assertSame( array( 'GET_LOCK', 'START TRANSACTION', 'COMMIT', 'RELEASE_LOCK' ), $steps );
		self::assertStringContainsString( 'clm_support_digest_', implode( "\n", $wpdb->queries ) );
	}

	public function test_every_other_writer_of_a_host_moves_the_talks_version(): void {
		$wpdb = $this->talks_with_publishers();
		Public_Talk_Hospitality::assign( 'talk-14', 'free' );
		self::assertSame( 4, $wpdb->talks['talk-14']['row_version'] );
		Public_Talk_Hospitality::assign( 'talk-14', 'free' );
		self::assertSame( 4, $wpdb->talks['talk-14']['row_version'] );
		Public_Talk_Hospitality::clear( 'talk-14' );
		self::assertSame( 5, $wpdb->talks['talk-14']['row_version'] );
		Public_Talk_Hospitality::clear( 'talk-14' );
		self::assertSame( 5, $wpdb->talks['talk-14']['row_version'] );

		// Deleting a publisher drops their offers, also one whose talk is gone.
		$wpdb->hosts = array(
			'talk-14' => array( 'talk_id' => 'talk-14', 'participant_id' => 'free' ),
			'talk-21' => array( 'talk_id' => 'talk-21', 'participant_id' => 'free' ),
			'gone'    => array( 'talk_id' => 'gone', 'participant_id' => 'free' ),
		);
		Public_Talk_Hospitality::delete_for_participant( 'free' );
		self::assertSame( array(), $wpdb->hosts );
		self::assertSame( array( 6, 9 ), array_column( $wpdb->talks, 'row_version' ) );
		Public_Talk_Hospitality::delete_for_participant( 'free' );
		self::assertSame( array( 6, 9 ), array_column( $wpdb->talks, 'row_version' ) );
	}

	public function test_every_talk_is_locked_before_its_host_and_an_offer_locks_the_publisher_first(): void {
		$locks = function ( callable $change ): array {
			$wpdb          = $this->talks_with_publishers();
			$wpdb->hosts   = array(
				'talk-14' => array( 'talk_id' => 'talk-14', 'participant_id' => 'free' ),
				'talk-21' => array( 'talk_id' => 'talk-21', 'participant_id' => 'free' ),
			);
			$wpdb->queries = array();
			$change();
			$taken = array();
			foreach ( $wpdb->queries as $query ) {
				if ( 1 === preg_match( '/^DELETE|FOR UPDATE$/', $query ) && 1 === preg_match( "/wp_clm_(participants|public_talk_hosts|public_talks)`? .*= '([^']+)'/", $query, $found ) ) {
					$taken[ $found[1] . ' ' . $found[2] ] = true;
				}
			}
			return array_keys( $taken );
		};
		self::assertSame( array( 'public_talks talk-14', 'public_talk_hosts talk-14' ), $locks( static fn() => Public_Talk_Hospitality::withdraw( 'free', 'talk-14' ) ) );
		self::assertSame( array( 'public_talks talk-14', 'public_talks talk-21', 'public_talk_hosts free' ), $locks( static fn() => Public_Talk_Hospitality::delete_for_participant( 'free' ) ) );
		// Adding away dates and "Can't do this part" lock the publisher before the talk too.
		self::assertSame(
			array( 'participants other', 'public_talks talk-14', 'public_talk_hosts talk-14' ),
			array_slice( $locks( static fn() => self::assert_refused( array( 409, 'hospitality_arranged' ), static fn() => Public_Talk_Hospitality::offer( 'other', 'talk-14' ), 'Someone else hosts already.' ) ), 0, 3 )
		);
	}

	public function test_the_daily_cleanup_also_removes_an_offer_whose_talk_is_gone(): void {
		$wpdb        = $this->talks_with_publishers();
		$wpdb->hosts = array(
			'talk-14' => array( 'talk_id' => 'talk-14', 'participant_id' => 'free' ),
			'gone'    => array( 'talk_id' => 'gone', 'participant_id' => 'free' ),
		);
		Public_Talk_Hospitality::purge_retention();
		self::assertSame( array( 'talk-14' ), array_keys( $wpdb->hosts ) );
	}

	public function test_a_host_must_be_available_on_the_talks_date_however_they_are_chosen(): void {
		$messages = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-public-talk-hospitality-v1.json' ), true, 32, JSON_THROW_ON_ERROR )['errors']['notAvailable'];
		self::assertSame( array( 409, 'clm_talk_assignee_ineligible' ), array( $messages['status'], $messages['code'] ) );
		$free_on  = array(
			'talk-14' => array( 'free', 'leaves-14', 'away-21', 'midweek-away', 'speaks-21' ),
			'talk-21' => array( 'free', 'joins-21', 'midweek-away' ),
		);
		$ways     = array(
			'the console or a phone saves the talk' => static fn( string $talk, string $host ) => Public_Talks::update( $talk, array( 'hospitalityHostId' => $host ) ),
			'a coordinator assigns'                 => static fn( string $talk, string $host ) => Public_Talk_Hospitality::assign( $talk, $host ),
			'the publisher offers'                  => static fn( string $talk, string $host ) => Public_Talk_Hospitality::offer( $host, $talk ),
		);
		foreach ( $ways as $way => $attempt ) {
			foreach ( $free_on as $talk => $free ) {
				foreach ( array_keys( $this->talks_with_publishers()->participants ) as $host ) {
					$wpdb = $this->talks_with_publishers();
					if ( 'other' === $host ) {
						continue;
					}
					if ( in_array( $host, $free, true ) ) {
						$attempt( $talk, $host );
						self::assertSame( $host, $wpdb->hosts[ $talk ]['participant_id'], "$way: $host is free for $talk." );
						continue;
					}
					$refusal = self::assert_refused( array( 409, 'talk_assignee_ineligible' ), static fn() => $attempt( $talk, $host ), "$way: $host can't host $talk." );
					self::assertSame( $messages[ 'the publisher offers' === $way ? 'message' : 'hostMessage' ], $refusal->getMessage(), "$way: the apps show this message." );
					self::assertSame( array(), $wpdb->hosts, "$way: $host must not host $talk." );
				}
			}
		}
	}

	public function test_moving_a_talk_checks_the_host_it_keeps_on_the_new_date(): void {
		$keeps = function ( string $host, array $change ): PublicTalkHospitalityRoleWpdb {
			$wpdb                   = $this->talks_with_publishers();
			$wpdb->hosts['talk-14'] = array( 'talk_id' => 'talk-14', 'participant_id' => $host );
			Public_Talks::update( 'talk-14', $change );
			return $wpdb;
		};
		$move  = array( 'date' => '2030-04-21' );
		foreach ( array( 'leaves-14', 'away-21', 'speaks-21' ) as $host ) {
			// Kept without a word, or sent again unchanged, as the console does.
			foreach ( array( $move, $move + array( 'hospitalityHostId' => $host ) ) as $change ) {
				self::assert_refused( array( 409, 'talk_assignee_ineligible' ), static fn() => $keeps( $host, $change ), "$host can't host on the new date." );
			}
			// Another host, or none, can be chosen in the same save.
			self::assertSame( 'other', $keeps( $host, $move + array( 'hospitalityHostId' => 'other' ) )->hosts['talk-14']['participant_id'] );
			self::assertSame( array(), $keeps( $host, $move + array( 'hospitalityHostId' => null ) )->hosts );
			// A cancelled talk needs no host, whatever its date.
			self::assertSame( array(), $keeps( $host, $move + array( 'status' => 'cancelled' ) )->hosts );
		}
		self::assertSame( 'midweek-away', $keeps( 'midweek-away', $move )->hosts['talk-14']['participant_id'] );
		// On a day without a weekend meeting, away dates don't count, as for a local speaker.
		self::assertSame( 'away-21', $keeps( 'away-21', array( 'date' => '2030-04-20' ) )->hosts['talk-14']['participant_id'] );

		// A save that changes neither the date nor the host keeps a host who could no longer be chosen.
		foreach ( array( 'joins-21', 'gone' ) as $host ) {
			foreach ( array( array( 'title' => 'New title' ), array( 'title' => 'New title', 'date' => '2030-04-14', 'hospitalityHostId' => $host ) ) as $change ) {
				$wpdb = $keeps( $host, $change );
				self::assertSame( 'New title', $wpdb->talks['talk-14']['title'] );
				self::assertSame( $host, $wpdb->hosts['talk-14']['participant_id'] );
			}
		}
	}

	public function test_the_same_host_sent_with_a_new_speaker_hosts_that_speaker(): void {
		$wpdb                   = $this->talks_with_publishers();
		$wpdb->hosts['talk-14'] = array( 'talk_id' => 'talk-14', 'participant_id' => 'free' );
		$speaker                = array( 'speakerName' => 'Bob Visitor', 'speakerCongregation' => 'Riverside' );
		Public_Talks::update( 'talk-14', $speaker + array( 'hospitalityHostId' => 'free' ) );
		self::assertSame( 'free', $wpdb->hosts['talk-14']['participant_id'] );

		// Left out, the offer was for the previous speaker and goes.
		$wpdb                   = $this->talks_with_publishers();
		$wpdb->hosts['talk-14'] = array( 'talk_id' => 'talk-14', 'participant_id' => 'free' );
		Public_Talks::update( 'talk-14', $speaker );
		self::assertSame( array(), $wpdb->hosts );
	}

	/** On a cancelled weekend the offer goes with the speaker, and the host the form sends along never stops the save. */
	public function test_a_visiting_speaker_can_be_corrected_on_a_cancelled_weekend(): void {
		$weekend = '2030-04-14';
		$talks   = function () use ( $weekend ): PublicTalkHospitalityRoleWpdb {
			$wpdb                           = $this->talks_with_publishers();
			$wpdb->talks['talk-14']['date'] = $weekend;
			$wpdb->hosts['talk-14']         = array( 'talk_id' => 'talk-14', 'participant_id' => 'free' );
			$wpdb->events                   = array(
				array(
					'id'              => 'event-1',
					'type'            => 'other',
					'label'           => 'Hall floor repairs',
					'start_date'      => $weekend,
					'end_date'        => $weekend,
					'cancels_midweek' => '0',
					'cancels_weekend' => '1',
				),
			);
			Support_Digests::reset_operational_week_cache();
			return $wpdb;
		};
		$speaker = array( 'speakerName' => 'Bob Visitor', 'speakerCongregation' => 'Riverside' );
		try {
			$wpdb = $talks();
			Public_Talks::update( 'talk-14', $speaker + array( 'hospitalityHostId' => 'free' ) );
			self::assertSame( array(), $wpdb->hosts );

			// Any other change keeps the host.
			$wpdb = $talks();
			Public_Talks::update( 'talk-14', array( 'title' => 'New title', 'hospitalityHostId' => 'free' ) );
			self::assertSame( 'free', $wpdb->hosts['talk-14']['participant_id'] );

			foreach ( array( $speaker, array( 'title' => 'New title' ) ) as $change ) {
				$talks();
				try {
					Public_Talks::update( 'talk-14', $change + array( 'hospitalityHostId' => 'other' ) );
					self::fail( 'Nobody new hosts on a cancelled weekend.' );
				} catch ( Domain_Error $error ) {
					self::assertSame( 'hospitality_unavailable', $error->error_code() );
				}
			}
		} finally {
			Support_Digests::reset_operational_week_cache();
		}
	}

	/** Nobody gets the news of a part at a meeting that an event cancels; a part moved there is a part he no longer has. */
	public function test_no_news_of_a_part_on_a_cancelled_weekend(): void {
		$GLOBALS['wpdb']         = new PublicTalkHospitalityRoleWpdb();
		$GLOBALS['wpdb']->events = array(
			array(
				'id'              => 'event-1',
				'type'            => 'other',
				'label'           => 'Hall floor repairs',
				'start_date'      => '2030-04-14',
				'end_date'        => '2030-04-14',
				'cancels_midweek' => '0',
				'cancels_weekend' => '1',
			),
		);
		Support_Digests::reset_operational_week_cache();
		$event = static fn( string $kind, string $date, ?string $previous = null ): array => array(
			'recipientId'    => 'ada',
			'kind'           => 'assignment_' . $kind,
			'category'       => 'public_talk',
			'label'          => 'Weekend meeting chairman',
			'occurrenceDate' => $date,
			'previousDate'   => $previous,
			'context'        => '',
		);
		$held  = new ReflectionMethod( Public_Talks::class, 'events_for_held_talk' );
		self::assertSame(
			array(
				$event( 'removed', '2030-04-14' ),
				$event( 'assigned', '2030-04-21' ),
				$event( 'moved', '2030-04-21', '2030-04-14' ),
				$event( 'removed', '2030-04-21' ),
			),
			$held->invoke(
				null,
				'talk-14',
				array(
					$event( 'removed', '2030-04-14' ),
					$event( 'assigned', '2030-04-14' ),
					$event( 'assigned', '2030-04-21' ),
					$event( 'moved', '2030-04-21', '2030-04-14' ),
					$event( 'moved', '2030-04-14', '2030-04-21' ),
				)
			)
		);
		Support_Digests::reset_operational_week_cache();
	}

	public function test_talk_notification_events_emits_assigned_removed_replaced_and_moved_for_hospitality_host(): void {
		$method = new ReflectionMethod( Public_Talks::class, 'talk_notification_events' );

		$base = array(
			'date'                             => '2030-04-14',
			'status'                           => 'planned',
			'is_local'                         => 0,
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
			'hospitality_host_participant_id'  => null,
		);

		// 1. Assigned on create/update.
		$assigned = $method->invoke( null, null, array_merge( $base, array( 'hospitality_host_participant_id' => 'host-a' ) ) );
		self::assertSame(
			array(
				array(
					'recipientId'    => 'host-a',
					'kind'           => 'assignment_assigned',
					'category'       => 'public_talk',
					'label'          => 'Hospitality host',
					'occurrenceDate' => '2030-04-14',
					'previousDate'   => null,
					'context'        => '',
				),
			),
			$assigned
		);

		// 2. Replaced: notifies old host (removed) and new host (assigned).
		$replaced = $method->invoke(
			null,
			array_merge( $base, array( 'hospitality_host_participant_id' => 'host-a' ) ),
			array_merge( $base, array( 'hospitality_host_participant_id' => 'host-b' ) )
		);
		self::assertCount( 2, $replaced );
		self::assertSame( 'host-a', $replaced[0]['recipientId'] );
		self::assertSame( 'assignment_removed', $replaced[0]['kind'] );
		self::assertSame( 'host-b', $replaced[1]['recipientId'] );
		self::assertSame( 'assignment_assigned', $replaced[1]['kind'] );

		// 3. Date moved: notifies kept host with previousDate.
		$moved = $method->invoke(
			null,
			array_merge( $base, array( 'hospitality_host_participant_id' => 'host-a' ) ),
			array_merge( $base, array( 'date' => '2030-04-21', 'hospitality_host_participant_id' => 'host-a' ) )
		);
		self::assertSame(
			array(
				array(
					'recipientId'    => 'host-a',
					'kind'           => 'assignment_moved',
					'category'       => 'public_talk',
					'label'          => 'Hospitality host',
					'occurrenceDate' => '2030-04-21',
					'previousDate'   => '2030-04-14',
					'context'        => '',
				),
			),
			$moved
		);

		// 4. Cancelled or deleted: notifies released host.
		$cancelled = $method->invoke(
			null,
			array_merge( $base, array( 'hospitality_host_participant_id' => 'host-a' ) ),
			array_merge( $base, array( 'status' => 'cancelled', 'hospitality_host_participant_id' => null ) )
		);
		self::assertCount( 1, $cancelled );
		self::assertSame( 'host-a', $cancelled[0]['recipientId'] );
		self::assertSame( 'assignment_removed', $cancelled[0]['kind'] );

		$deleted = $method->invoke(
			null,
			array_merge( $base, array( 'hospitality_host_participant_id' => 'host-a' ) ),
			null
		);
		self::assertCount( 1, $deleted );
		self::assertSame( 'host-a', $deleted[0]['recipientId'] );
		self::assertSame( 'assignment_removed', $deleted[0]['kind'] );
	}

	public function test_web_push_upcoming_assigned_participants_includes_active_visiting_hospitality_hosts(): void {
		$wpdb = new PublicTalkHospitalityRoleWpdb();
		$wpdb->talks = array(
			'talk-today'     => array( 'id' => 'talk-today', 'date' => '2030-04-10', 'status' => 'planned', 'is_local' => 0 ),
			'talk-tomorrow'  => array( 'id' => 'talk-tomorrow', 'date' => '2030-04-11', 'status' => 'confirmed', 'is_local' => 0 ),
			'talk-cancelled' => array( 'id' => 'talk-cancelled', 'date' => '2030-04-10', 'status' => 'cancelled', 'is_local' => 0 ),
			'talk-local'     => array( 'id' => 'talk-local', 'date' => '2030-04-10', 'status' => 'planned', 'is_local' => 1 ),
			'talk-later'     => array( 'id' => 'talk-later', 'date' => '2030-04-14', 'status' => 'planned', 'is_local' => 0 ),
		);
		$wpdb->hosts = array(
			'talk-today'     => array( 'talk_id' => 'talk-today', 'participant_id' => 'host-today' ),
			'talk-tomorrow'  => array( 'talk_id' => 'talk-tomorrow', 'participant_id' => 'host-tomorrow' ),
			'talk-cancelled' => array( 'talk_id' => 'talk-cancelled', 'participant_id' => 'host-cancelled' ),
			'talk-local'     => array( 'talk_id' => 'talk-local', 'participant_id' => 'host-local' ),
			'talk-later'     => array( 'talk_id' => 'talk-later', 'participant_id' => 'host-later' ),
		);
		$GLOBALS['wpdb'] = $wpdb;

		$method = new ReflectionMethod( Web_Push::class, 'upcoming_assigned_participants' );
		/** @var array<string,bool> $result */
		$result = $method->invoke( null, '2030-04-10', '2030-04-11' );

		self::assertArrayHasKey( 'host-today', $result );
		self::assertArrayHasKey( 'host-tomorrow', $result );
		self::assertArrayNotHasKey( 'host-cancelled', $result );
		self::assertArrayNotHasKey( 'host-local', $result );
		self::assertArrayNotHasKey( 'host-later', $result );
	}

	public function test_mobile_role_label_and_overview_support_hospitality_host(): void {
		$label_method = new ReflectionMethod( Mobile::class, 'public_talk_role_label' );
		self::assertSame( 'Hospitality host', $label_method->invoke( null, 'hospitality_host' ) );

		$overview_method = new ReflectionMethod( Mobile::class, 'self_assignment_overview' );
		/** @var array<string,mixed> $overview */
		$overview = $overview_method->invoke(
			null,
			'2030-04-10',
			'2030-05-10',
			array(
				'midweekMeetingLabel' => 'Midweek meeting',
				'weekendMeetingLabel' => 'Weekend meeting',
				'publicTalkLabel'     => 'Public talk',
			),
			array(),
			array(),
			array(),
			array(
				array(
					'talkId'            => 'talk-visiting',
					'date'              => '2030-04-14',
					'role'              => 'hospitality_host',
					'roleLabel'         => 'Hospitality host',
					'title'             => 'Why Pray?',
					'talkNumber'        => 23,
					'speakerName'       => 'Vic Visitor',
					'status'            => 'planned',
					'rowVersion'        => 2,
					'hospitalityHostId' => 'host-a',
				),
			),
			array()
		);

		self::assertCount( 1, $overview['items'] );
		$item = $overview['items'][0];
		self::assertSame( 'talk:talk-visiting:hospitality_host', $item['id'] );
		self::assertSame( 'public_talk', $item['type'] );
		self::assertSame( 'hospitality_host', $item['role'] );
		self::assertSame( 'Hospitality host', $item['roleLabel'] );
		self::assertSame( '2030-04-14', $item['occurrenceDate'] );
		self::assertSame( 'active', $item['status'] );
	}
}
