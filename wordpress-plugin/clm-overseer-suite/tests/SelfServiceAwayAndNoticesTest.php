<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Away_Self_Service;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

/**
 * In-memory wpdb double for away dates a publisher adds from the app and the
 * notices they send. It answers the queries Away_Self_Service,
 * Assignment_Notices and Participants' self-service helpers make.
 */
final class SelfServiceWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,array<string,mixed>> Keyed by id: the week row. */
	public array $weeks = array();
	/** @var array<string,array<string,mixed>> Midweek assignments: id, participant_id, role, title, week_id. */
	public array $meetingParts = array();
	/** @var array<string,array<string,mixed>> Support duties: id, participant_id, role, week_id. */
	public array $support = array();
	/** @var array<string,array<string,mixed>> Service duties: id, participant_id, kind, assignment_date. */
	public array $service = array();
	/** @var array<string,array<string,mixed>> Public talks keyed by id. */
	public array $talks = array();
	/** @var array<string,string> Hospitality hosts, by talk id. */
	public array $hosts = array();
	/** @var array<string,array<string,mixed>> Notices keyed by id. */
	public array $notices = array();
	/** @var list<array<string,mixed>> Congregation events (circuit visits, assemblies). */
	public array $events = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var list<string> Locks taken and released, transactions and lists read, in order. */
	public array $steps = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'self_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return array{query:string,args:list<mixed>,table:string} */
	private function statement( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
		return $prepared + array( 'table' => (string) ( $prepared['args'][0] ?? '' ) );
	}

	public function get_var( string $token ): mixed {
		if ( 'SELECT DATABASE()' === $token ) {
			return 'clm_test';
		}
		$s = $this->statement( $token );
		if ( str_contains( $s['query'], 'GET_LOCK' ) || str_contains( $s['query'], 'RELEASE_LOCK' ) ) {
			$this->steps[] = ( str_contains( $s['query'], 'GET_LOCK' ) ? 'take ' : 'release ' ) . preg_replace( '/_[0-9a-f]+$/', '', (string) $s['args'][0] );
			return '1';
		}
		if ( str_ends_with( $s['table'], 'clm_assignment_notices' ) ) {
			[ , $participant, $kind, $assignment, $occurrence ] = $s['args'];
			// Either the open notice, or the latest withdrawn one nobody handled.
			$withdrawn = str_contains( $s['query'], 'withdrawn_at IS NOT NULL' );
			$found     = null;
			foreach ( $this->notices as $notice ) {
				if (
					$notice['participant_id'] === $participant && $notice['kind'] === $kind
					&& $notice['assignment_id'] === $assignment && $notice['occurrence'] === $occurrence
					&& null === $notice['handled_at'] && $withdrawn === ( null !== $notice['withdrawn_at'] )
					&& ( null === $found || $notice['withdrawn_at'] > $found['withdrawn_at'] )
				) {
					$found = $notice;
				}
			}
			return $found['id'] ?? null;
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$s  = $this->statement( $token );
		$id = (string) ( $s['args'][ count( $s['args'] ) - 1 ] ?? '' );
		if ( str_ends_with( $s['table'], 'clm_participants' ) ) {
			return $this->participants[ $id ] ?? null;
		}
		if ( str_ends_with( $s['table'], 'clm_mobile_devices' ) ) {
			return array( 'revoked_at' => null );
		}
		if ( str_ends_with( $s['table'], 'clm_assignment_notices' ) ) {
			return $this->notices[ $id ] ?? null;
		}
		if ( str_ends_with( $s['table'], 'clm_assignments' ) ) {
			$part = $this->meetingParts[ $id ] ?? null;
			return null === $part ? null : array( 'participant_id' => $part['participant_id'] ) + $this->week_columns( (string) $part['week_id'] );
		}
		if ( str_ends_with( $s['table'], 'clm_support_assignments' ) ) {
			$duty = $this->support[ $id ] ?? null;
			return null === $duty ? null : array(
				'participant_id' => $duty['participant_id'],
				'role'           => $duty['role'],
			) + $this->week_columns( (string) $duty['week_id'] );
		}
		if ( str_ends_with( $s['table'], 'clm_service_schedule_assignments' ) ) {
			return $this->service[ $id ] ?? null;
		}
		if ( str_ends_with( $s['table'], 'clm_public_talks' ) ) {
			return $this->talks[ $id ] ?? null;
		}
		return null;
	}

	/** @return array<string,mixed> */
	private function week_columns( string $week_id ): array {
		$week = $this->weeks[ $week_id ];
		return array(
			'week_id'   => $week_id,
			'week_date' => $week['week_date'],
			'month'     => $week['month'],
			'year'      => $week['year'],
		);
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$s     = $this->statement( $token );
		$query = $s['query'];
		$args  = $s['args'];
		if ( str_ends_with( $s['table'], 'clm_assignments' ) && str_contains( $query, 'a.participant_id = %s' ) ) {
			$rows = array();
			foreach ( $this->meetingParts as $part ) {
				if ( $part['participant_id'] === $args[3] ) {
					$rows[] = array(
						'id'        => $part['id'],
						'role'      => $part['role'],
						'title'     => $part['title'],
						'part_type' => $part['part_type'] ?? 'student',
						'delegated' => $part['delegated'] ?? 0,
					) + $this->week_columns( (string) $part['week_id'] );
				}
			}
			return $rows;
		}
		if ( str_ends_with( $s['table'], 'clm_support_assignments' ) && str_contains( $query, 'a.participant_id = %s' ) ) {
			$rows = array();
			foreach ( $this->support as $duty ) {
				if ( $duty['participant_id'] === $args[2] ) {
					$rows[] = array(
						'id'   => $duty['id'],
						'role' => $duty['role'],
					) + $this->week_columns( (string) $duty['week_id'] );
				}
			}
			return $rows;
		}
		if ( str_ends_with( $s['table'], 'clm_service_schedule_assignments' ) && str_contains( $query, 'assignment_date BETWEEN' ) ) {
			return array_values(
				array_filter(
					$this->service,
					static fn( array $row ): bool => $row['participant_id'] === $args[1] && $row['assignment_date'] >= $args[2] && $row['assignment_date'] <= $args[3]
				)
			);
		}
		if ( str_contains( $query, 'date BETWEEN' ) && str_ends_with( (string) $args[1], 'clm_public_talk_hosts' ) ) {
			$this->steps[] = (string) preg_replace( '/^.* FROM (.*?) WHERE .*$/', '$1', (string) preg_replace( '/\s+/', ' ', $query ) );
			[ , , $host, $start, $end ] = $args;
			$rows                       = array();
			foreach ( array_keys( $this->hosts, $host, true ) as $talk_id ) {
				$talk = $this->talks[ $talk_id ];
				if ( 0 === $talk['is_local'] && 'cancelled' !== $talk['status'] && $talk['date'] >= $start && $talk['date'] <= $end ) {
					$rows[] = array(
						'id'   => $talk['id'],
						'date' => $talk['date'],
					);
				}
			}
			return $rows;
		}
		if ( str_ends_with( $s['table'], 'clm_public_talks' ) && str_contains( $query, 'date BETWEEN' ) ) {
			return array_values(
				array_filter(
					$this->talks,
					static fn( array $talk ): bool => $talk['date'] >= $args[1] && $talk['date'] <= $args[2] && 'cancelled' !== $talk['status']
						&& in_array( $args[4], array( $talk['speaker_participant_id'], $talk['chairman_participant_id'], $talk['watchtower_reader_participant_id'] ), true )
				)
			);
		}
		if ( str_ends_with( $s['table'], 'clm_congregation_events' ) ) {
			return $this->events;
		}
		if ( str_ends_with( $s['table'], 'clm_assignment_notices' ) ) {
			if ( str_contains( $query, 'handled_at IS NOT NULL AND handled_at >= %s' ) ) {
				$kinds   = array_slice( $args, 2, -1 );
				$handled = array_values(
					array_filter(
						$this->notices,
						static fn( array $notice ): bool => null !== $notice['handled_at'] && $notice['handled_at'] >= $args[1] && in_array( $notice['kind'], $kinds, true )
					)
				);
				usort( $handled, static fn( array $a, array $b ): int => array( $b['handled_at'], $a['id'] ) <=> array( $a['handled_at'], $b['id'] ) );
				return array_slice( $handled, 0, (int) end( $args ) );
			}
			if ( str_contains( $query, 'participant_id = %s' ) ) {
				return array_values(
					array_filter(
						$this->notices,
						static fn( array $notice ): bool => $notice['participant_id'] === $args[1] && null === $notice['withdrawn_at'] && $notice['occurrence_date'] >= $args[2]
					)
				);
			}
			$kinds = array_slice( $args, 2, -1 );
			return array_values(
				array_filter(
					$this->notices,
					static fn( array $notice ): bool => null === $notice['withdrawn_at'] && null === $notice['handled_at']
						&& $notice['occurrence_date'] >= $args[1] && in_array( $notice['kind'], $kinds, true )
				)
			);
		}
		if ( str_contains( $query, 'WHERE a.id IN' ) ) {
			return array_values( array_intersect_key( $this->meetingParts, array_flip( array_slice( $args, 2 ) ) ) );
		}
		if ( str_contains( $query, 'WHERE id IN' ) ) {
			$ids = array_flip( array_slice( $args, 1 ) );
			return match ( true ) {
				str_ends_with( $s['table'], 'clm_assignments' ) => array_values( array_intersect_key( $this->meetingParts, $ids ) ),
				str_ends_with( $s['table'], 'clm_support_assignments' ) => array_values( array_intersect_key( $this->support, $ids ) ),
				str_ends_with( $s['table'], 'clm_service_schedule_assignments' ) => array_values( array_intersect_key( $this->service, $ids ) ),
				str_ends_with( $s['table'], 'clm_public_talks' ) => array_values( array_intersect_key( $this->talks, $ids ) ),
				str_ends_with( $s['table'], 'clm_participants' ) => array_values( array_intersect_key( $this->participants, $ids ) ),
				default => array(),
			};
		}
		return array();
	}

	public function query( string $query ): int {
		$this->steps[] = $query;
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'audit' ) ) {
			$this->auditRows[] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_assignment_notices' ) ) {
			$this->notices[ (string) $data['id'] ] = $data + array(
				'withdrawn_at' => null,
				'handled_at'   => null,
				'handled_by'   => null,
			);
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int {
		if ( str_ends_with( $table, 'clm_participants' ) ) {
			$id                        = (string) $where['id'];
			$this->participants[ $id ] = $data + $this->participants[ $id ];
			return 1;
		}
		$updated = 0;
		if ( str_ends_with( $table, 'clm_assignment_notices' ) ) {
			foreach ( $this->notices as $id => $notice ) {
				if ( array_intersect_key( $notice, $where ) == $where ) {
					// A row may get a new id: keep the list keyed by id.
					$row = $data + $notice;
					unset( $this->notices[ $id ] );
					$this->notices[ (string) $row['id'] ] = $row;
					++$updated;
				}
			}
		}
		return $updated;
	}

	/**
	 * @param array<string,mixed> $where
	 * @param list<string>|null   $format
	 */
	public function delete( string $table, array $where, ?array $format = null ): int {
		unset( $format );
		$before = count( $this->notices );
		if ( str_ends_with( $table, 'clm_assignment_notices' ) ) {
			$this->notices = array_filter( $this->notices, static fn( array $notice ): bool => $notice['participant_id'] !== $where['participant_id'] );
		}
		return $before - count( $this->notices );
	}
}

final class SelfServiceAwayAndNoticesTest extends TestCase {
	private mixed $originalWpdb;
	private string $originalNow;
	private SelfServiceWpdb $db;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalNow  = (string) $GLOBALS['clm_test_now'];
		// Monday 7 January 2030. Thursday 10 January and Sunday 13 January are meeting days.
		$GLOBALS['clm_test_now'] = '2030-01-07 09:00:00';
		$this->db                = new SelfServiceWpdb();
		$GLOBALS['wpdb']         = $this->db;
		// Each notice needs its own id.
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$this->db->weeks         = array(
			'week-1' => array(
				'week_date' => 'JANUARY 7-13',
				'month'     => 1,
				'year'      => 2030,
			),
			'week-2' => array(
				'week_date' => 'JANUARY 14-20',
				'month'     => 1,
				'year'      => 2030,
			),
		);
		$this->publisher( 'ada', array() );
		$this->publisher( 'ben', array() );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                          = $this->originalWpdb;
		$GLOBALS['clm_test_now']                  = $this->originalNow;
		$GLOBALS['clm_test_congregation_profile'] = array();
		unset( $GLOBALS['clm_test_uuid_counter'] );
		// A test that changes the site's time zone fails before it can reset it.
		$GLOBALS['clm_test_timezone'] = 'UTC';
		\CLM\OverseerSuite\Domain\Congregation_Profile::reset();
	}

	/**
	 * @param list<array<string,string>> $periods
	 * @param list<string>               $app_added
	 */
	private function publisher( string $id, array $periods, array $app_added = array(), string $note = 'Private note' ): void {
		$private = array(
			'notes'       => $note,
			'awayPeriods' => $periods,
		);
		if ( array() !== $app_added ) {
			$private[ Participants::APP_ADDED_AWAY_FIELD ] = $app_added;
		}
		$this->db->participants[ $id ] = array(
			'id'                        => $id,
			'group_id'                  => 1,
			'first_name'                => ucfirst( $id ),
			'last_name'                 => 'Example',
			'active'                    => 1,
			'leave_date'                => null,
			'notes'                     => null,
			'away_periods'              => null,
			'private_payload_encrypted' => Security::encrypt_json( $private, 'participant.private', $id, 1 ),
		);
	}

	/** @return array<string,mixed> */
	private function stored_private( string $id ): array {
		return Security::decrypt_json( (string) $this->db->participants[ $id ]['private_payload_encrypted'], 'participant.private', $id, 1 );
	}

	private function refused( callable $attempt, string $code ): Domain_Error {
		try {
			$attempt();
		} catch ( Domain_Error $error ) {
			self::assertSame( $code, $error->error_code(), $error->getMessage() );
			return $error;
		}
		self::fail( "Expected the request to be refused with $code." );
	}

	/** The mark of one period the publisher added in the app. */
	private static function key( string $start, string $end, string $days = 'both', string $note = '' ): string {
		return Participants::away_period_key( self::period( $start, $end, $days, $note ) );
	}

	/** @return array<string,string> */
	private static function period( string $start, string $end, string $days = 'both', string $note = '' ): array {
		return array(
			'start' => $start,
			'end'   => $end,
			'days'  => $days,
			'note'  => $note,
		);
	}

	public function test_the_notices_table_is_part_of_the_schema(): void {
		self::assertSame( 'wp_clm_assignment_notices', Installer::table( 'assignment_notices' ) );
		$installer = (string) file_get_contents( __DIR__ . '/../src/Installer.php' );
		self::assertStringContainsString( "CREATE TABLE {\$tables['assignment_notices']} (", $installer );
		self::assertStringContainsString( 'reason_encrypted text NULL,', $installer );
		self::assertStringContainsString( "'assignment_notices'                    => array( 'id', 'participant_id', 'assignment_id' ),", $installer );
	}

	public function test_a_notice_names_one_occurrence_of_a_personal_part(): void {
		self::assertSame( array( 'kind' => 'midweek', 'assignmentId' => 'a-1', 'occurrence' => '' ), Assignment_Notices::parse_target( 'meeting:a-1' ) );
		self::assertSame( array( 'kind' => 'support', 'assignmentId' => 's_1', 'occurrence' => 'weekend' ), Assignment_Notices::parse_target( 'support:s_1:weekend' ) );
		self::assertSame( array( 'kind' => 'service', 'assignmentId' => 'v1', 'occurrence' => '' ), Assignment_Notices::parse_target( 'service:v1' ) );
		self::assertSame( array( 'kind' => 'public_talk', 'assignmentId' => 't1', 'occurrence' => 'watchtower_reader' ), Assignment_Notices::parse_target( 'talk:t1:watchtower_reader' ) );
		foreach ( array( 'meeting:a-1:midweek', 'support:s1', 'support:s1:speaker', 'talk:t1', 'talk:t1:host', 'hall:1', 'meeting:', 'meeting:a b', 'meeting:a-1 ', 7, null ) as $invalid ) {
			self::assertNull( Assignment_Notices::parse_target( $invalid ), var_export( $invalid, true ) );
		}
	}

	public function test_a_notice_needs_more_than_two_days_notice_in_site_time(): void {
		// A Thursday part can be flagged until Monday, a Sunday part until Thursday.
		self::assertSame( '2030-01-07', Assignment_Notices::last_notice_date( '2030-01-10' ) );
		self::assertSame( '2030-01-10', Assignment_Notices::last_notice_date( '2030-01-13' ) );
		self::assertSame( '2029-12-29', Assignment_Notices::last_notice_date( '2030-01-01' ) );
		self::assertNull( Assignment_Notices::last_notice_date( '2030-02-30' ) );
	}

	public function test_the_overview_offers_notices_for_active_personal_parts_from_today(): void {
		$item    = static fn( string $id, string $type, string $date, string $status = 'active', string $role = 'student' ): array => array(
			'id'             => $id,
			'type'           => $type,
			'occurrenceDate' => $date,
			'status'         => $status,
			'role'           => $role,
		);
		$targets = Assignment_Notices::overview_targets(
			array(
				$item( 'meeting:a1', 'meeting_part', '2030-01-10' ),
				$item( 'meeting:a2', 'meeting_part', '2030-01-09' ),
				$item( 'support:s1:weekend', 'support', '2030-01-13', 'active', 'hallAttendant' ),
				$item( 'talk:t1:chairman', 'public_talk', '2030-01-13', 'active', 'chairman' ),
				$item( 'service:v1', 'service', '2030-01-12', 'active', 'weekday_group_lead' ),
				// A group's cart duty, a cancelled meeting, one needing review and a past part take none.
				$item( 'service:v2', 'service', '2030-01-12', 'active', 'cart_group' ),
				$item( 'meeting:a3', 'meeting_part', '2030-01-10', 'cancelled' ),
				$item( 'service:v3', 'service', '2030-01-12', 'needs_review', 'weekday_group_lead' ),
				$item( 'meeting:a4', 'meeting_part', '2030-01-06' ),
			),
			'2030-01-07'
		);
		self::assertSame(
			array(
				'meeting:a1'         => array( 'until' => '2030-01-07' ),
				// Two days away: listed, but its last day has passed, so the phone says to call.
				'meeting:a2'         => array( 'until' => '2030-01-06' ),
				'support:s1:weekend' => array( 'until' => '2030-01-10' ),
				'talk:t1:chairman'   => array( 'until' => '2030-01-10' ),
				'service:v1'         => array( 'until' => '2030-01-09' ),
			),
			$targets
		);
	}

	public function test_away_dates_are_checked_like_wordpress_before_anything_is_saved(): void {
		$add = fn( array $period ) => fn() => Away_Self_Service::add( 'ada', $period );
		$this->refused( $add( self::period( '2030-01-06', '2030-01-08' ) ), 'away_start_past' );
		$this->refused( $add( self::period( '2030-01-09', '2030-01-08' ) ), 'away_end_before_start' );
		// 367 days.
		$this->refused( $add( self::period( '2030-02-01', '2031-02-02' ) ), 'away_period_too_long' );
		$this->refused( $add( self::period( '2032-01-08', '2032-01-09' ) ), 'away_start_too_far' );
		$this->refused( $add( self::period( '2030-01-08', '2030-01-09', 'thursday' ) ), 'invalid_request' );
		$this->refused( $add( self::period( '2030-01-08', '2030-01-09', 'both', str_repeat( 'x', 201 ) ) ), 'invalid_request' );
		$this->refused( $add( self::period( '2030-02-30', '2030-03-01' ) ), 'invalid_request' );
		$this->refused( $add( array( 'start' => '2030-01-08', 'end' => '2030-01-09', 'days' => 'both' ) ), 'invalid_request' );
		$this->refused( $add( self::period( '2030-01-08', '2030-01-09' ) + array( 'mine' => true ) ), 'invalid_request' );
		// A whole year (366 days) is the longest; today is the earliest start.
		Away_Self_Service::add( 'ada', self::period( '2030-01-07', '2031-01-07' ) );
		self::assertCount( 1, $this->stored_private( 'ada' )['awayPeriods'] );
	}

	public function test_an_absence_covering_a_part_i_hold_saves_immediately_and_returns_clashes(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-1',
		);
		$saved = Away_Self_Service::add( 'ada', self::period( '2030-01-08', '2030-01-12' ) );
		self::assertSame(
			array(
				array(
					'date'              => '2030-01-10',
					'label'             => 'Starting a conversation',
					'noticeTarget'      => 'meeting:a-1',
					'canNotify'         => true,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
			),
			$saved['clashes']
		);
		// The away period is persisted immediately and the existing published part is untouched.
		self::assertCount( 1, $this->stored_private( 'ada' )['awayPeriods'] );
		self::assertSame( 'ada', $this->db->meetingParts['a-1']['participant_id'] );

		// A midweek-only absence on the same day also saves and reports the clash.
		$midweek_saved = Away_Self_Service::add( 'ada', self::period( '2030-01-10', '2030-01-10', 'midweek' ) );
		self::assertCount( 1, $midweek_saved['clashes'] );
		self::assertSame( 'meeting:a-1', $midweek_saved['clashes'][0]['noticeTarget'] );

		// Clean up so the remaining assertions verify non-clashing saves cleanly.
		$this->publisher( 'ada', array() );

		// A weekend-only absence doesn't rule out a midweek part; nor does one after it.
		$weekend_saved = Away_Self_Service::add( 'ada', self::period( '2030-01-08', '2030-01-13', 'weekend', 'Wedding' ) );
		self::assertSame( array(), $weekend_saved['clashes'] );
		$overview = Away_Self_Service::add( 'ada', self::period( '2030-01-11', '2030-01-20' ) );
		self::assertSame( array(), $overview['clashes'] );
		$keys = array( self::key( '2030-01-08', '2030-01-13', 'weekend', 'Wedding' ), self::key( '2030-01-11', '2030-01-20' ) );
		self::assertSame( $keys, array_column( $overview['periods'], 'key' ) );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $keys[0] );
		self::assertTrue( $overview['periods'][0]['addedInApp'] );
		self::assertSame( 'Wedding', $overview['periods'][0]['note'] );
		$private = $this->stored_private( 'ada' );
		self::assertSame( $keys, $private[ Participants::APP_ADDED_AWAY_FIELD ] );
		// Every other private field is kept as it was.
		self::assertSame( 'Private note', $private['notes'] );
		// The same dates again with another note are refused.
		$this->refused( fn() => Away_Self_Service::add( 'ada', self::period( '2030-01-11', '2030-01-20', 'both', 'Other' ) ), 'away_period_exists' );
		// The audit names only the publisher, never the dates.
		$audit = array_values( array_filter( $this->db->auditRows, static fn( array $row ): bool => 'participant.away_self_add' === ( $row['action_name'] ?? '' ) ) );
		self::assertSame( array( '{"count":1}', '{"count":2}', '{"count":1}', '{"count":2}' ), array_column( $audit, 'metadata' ) );
	}

	/** The answer to a save was lost: the app asks again, and must still hear which parts the dates cover. */
	public function test_saving_the_same_dates_again_answers_the_same_and_writes_nothing(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-1',
		);
		$period = self::period( '2030-01-08', '2030-01-12', 'both', 'Trip' );
		$first  = Away_Self_Service::add( 'ada', $period );
		$stored = $this->db->participants['ada']['private_payload_encrypted'];
		$audits = count( $this->db->auditRows );
		self::assertCount( 1, $first['clashes'] );

		self::assertSame( $first, Away_Self_Service::add( 'ada', $period ) );
		self::assertSame( $stored, $this->db->participants['ada']['private_payload_encrypted'] );
		self::assertCount( $audits, $this->db->auditRows );

		// Another note, or an app that can't show the parts, hears that the dates are there already.
		$this->refused( fn() => Away_Self_Service::add( 'ada', array( 'note' => 'Other' ) + $period ), 'away_period_exists' );
		$this->refused( fn() => Away_Self_Service::add( 'ada', $period, false ), 'away_period_exists' );
		// So does somebody whose secretary entered the same days.
		$this->publisher( 'ada', array( $period ) );
		$this->refused( fn() => Away_Self_Service::add( 'ada', $period ), 'away_period_exists' );
	}

	/** An app that only says "saved" must not save over a part: the person would think there is none. */
	public function test_an_app_that_cannot_show_the_parts_is_refused_and_told_which_they_are(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-1',
		);
		$error = $this->refused( fn() => Away_Self_Service::add( 'ada', self::period( '2030-01-08', '2030-01-12' ), false ), 'away_period_clashes' );
		self::assertSame( 409, $error->status() );
		self::assertSame(
			'You already have parts on these dates: Thu 10 Jan (Starting a conversation). Choose other dates. If you can’t do one of those parts, tap “Can’t do this part?” on it in the Overview; once they’ve given it to someone else, you can add those days.',
			$error->getMessage()
		);
		self::assertSame( array(), $this->stored_private( 'ada' )['awayPeriods'] );
		// Dates without a part are saved as before.
		self::assertSame( array(), Away_Self_Service::add( 'ada', self::period( '2030-01-11', '2030-01-12' ), false )['clashes'] );

		// A host withdraws on the talk itself.
		$this->db->talks['t-1'] = array(
			'id'                               => 't-1',
			'date'                             => '2030-01-20',
			'title'                            => 'Keep on the watch',
			'talk_number'                      => 12,
			'status'                           => 'planned',
			'is_local'                         => 0,
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
		);
		$this->db->hosts = array( 't-1' => 'ada' );
		$hosting         = $this->refused( fn() => Away_Self_Service::add( 'ada', self::period( '2030-01-20', '2030-01-20' ), false ), 'away_period_clashes' );
		self::assertSame(
			'You already have parts on these dates: Sun 20 Jan (Hospitality host). Choose other dates. If you can’t host the visiting speaker, withdraw your hospitality on that talk first.',
			$hosting->getMessage()
		);
	}

	/**
	 * @return array<string,array{string,string,bool}>
	 */
	public static function connected_apps(): array {
		return array(
			'the Android app before the warning'   => array( 'android', '0.102.0', false ),
			'the first Android app with it'        => array( 'android', Mobile::MIN_AWAY_CLASH_ANDROID_APP_VERSION, true ),
			'a test build of it'                   => array( 'android', Mobile::MIN_AWAY_CLASH_ANDROID_APP_VERSION . '-local-debug', true ),
			'a later Android app'                  => array( 'android', '1.0', true ),
			'a web page opened before the update'  => array( 'web', '0.1.353', false ),
			'the first web app with it'            => array( 'web', Mobile::MIN_AWAY_CLASH_WEB_APP_VERSION, true ),
			'a phone that never said its version'  => array( 'android', '', false ),
			'a version that cannot be read'        => array( 'web', 'newest', false ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'connected_apps' )]
	public function test_dates_over_a_part_are_saved_only_from_an_app_that_shows_the_part( string $platform, string $version, bool $saved ): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-1',
		);
		$device = new ReflectionProperty( Mobile::class, 'device' );
		$device->setValue(
			null,
			array(
				'id'             => 'device-1',
				'participant_id' => 'ada',
				'mode'           => 'participant',
				'scopes'         => 'assignments:self',
				'platform'       => $platform,
				'app_version'    => $version,
			)
		);
		try {
			$add = static fn(): array => Mobile::add_away_date( self::period( '2030-01-08', '2030-01-12' ) );
			if ( $saved ) {
				self::assertSame( array( 'Starting a conversation' ), array_column( $add()['clashes'], 'label' ) );
			} else {
				$this->refused( $add, 'away_period_clashes' );
			}
			self::assertCount( $saved ? 1 : 0, $this->stored_private( 'ada' )['awayPeriods'] );
		} finally {
			$device->setValue( null, null );
		}
	}

	/** The versions above must be ones that exist: a higher one would refuse every app. */
	public function test_this_release_is_one_that_shows_the_parts(): void {
		$gradle = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/build.gradle.kts' );
		self::assertSame( 1, preg_match( '/versionName = "([0-9.]+)"/', $gradle, $android ) );
		self::assertTrue( version_compare( $android[1], Mobile::MIN_AWAY_CLASH_ANDROID_APP_VERSION, '>=' ) );
		$plugin = (string) file_get_contents( dirname( __DIR__ ) . '/clm-overseer-suite.php' );
		self::assertSame( 1, preg_match( '/^ \* Version:\s*([0-9.]+)/m', $plugin, $web ) );
		self::assertTrue( version_compare( $web[1], Mobile::MIN_AWAY_CLASH_WEB_APP_VERSION, '>=' ) );
	}

	public function test_service_leads_clash_only_with_an_absence_from_both_meetings(): void {
		$this->db->service['v-1'] = array(
			'id'              => 'v-1',
			'participant_id'  => 'ada',
			'kind'            => 'weekday_group_lead',
			'assignment_date' => '2030-01-15',
		);
		$midweek = Away_Self_Service::add( 'ada', self::period( '2030-01-14', '2030-01-16', 'midweek' ) );
		self::assertSame( array(), $midweek['clashes'] );
		$both = Away_Self_Service::add( 'ada', self::period( '2030-01-15', '2030-01-15' ) );
		self::assertSame(
			array(
				array(
					'date'              => '2030-01-15',
					'label'             => 'Weekday group lead',
					'noticeTarget'      => 'service:v-1',
					'canNotify'         => true,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
			),
			$both['clashes']
		);
		self::assertSame( 'ada', $this->db->service['v-1']['participant_id'] );
	}

	public function test_support_duties_clash_on_the_meetings_their_role_covers(): void {
		$this->db->support['s-1'] = array(
			'id'             => 's-1',
			'participant_id' => 'ada',
			'role'           => 'hallAttendant',
			'week_id'        => 'week-1',
		);
		// Hall attendant covers both meetings: Thursday 10 and Sunday 13 January.
		$weekend = Away_Self_Service::add( 'ada', self::period( '2030-01-13', '2030-01-13', 'weekend' ) );
		self::assertSame(
			array(
				array(
					'date'              => '2030-01-13',
					'label'             => 'Hall attendant',
					'noticeTarget'      => 'support:s-1:weekend',
					'canNotify'         => true,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
			),
			$weekend['clashes']
		);
		$midweek = Away_Self_Service::add( 'ada', self::period( '2030-01-10', '2030-01-10', 'midweek' ) );
		self::assertSame(
			array(
				array(
					'date'              => '2030-01-10',
					'label'             => 'Hall attendant',
					'noticeTarget'      => 'support:s-1:midweek',
					'canNotify'         => true,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
			),
			$midweek['clashes']
		);
		// Away only on a day without a meeting: fine.
		$other = Away_Self_Service::add( 'ada', self::period( '2030-01-11', '2030-01-12' ) );
		self::assertSame( array(), $other['clashes'] );
		self::assertSame( 'ada', $this->db->support['s-1']['participant_id'] );
	}

	public function test_public_talk_roles_clash_on_the_weekend_meeting_day(): void {
		$this->db->talks['t-1'] = array(
			'id'                               => 't-1',
			'date'                             => '2030-01-13',
			'title'                            => 'Keep on the watch',
			'talk_number'                      => 12,
			'status'                           => 'planned',
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => 'ada',
			'watchtower_reader_participant_id' => null,
		);
		$midweek = Away_Self_Service::add( 'ada', self::period( '2030-01-13', '2030-01-13', 'midweek' ) );
		self::assertSame( array(), $midweek['clashes'] );
		$weekend = Away_Self_Service::add( 'ada', self::period( '2030-01-12', '2030-01-14', 'weekend' ) );
		self::assertSame(
			array(
				array(
					'date'              => '2030-01-13',
					'label'             => 'Chairman',
					'noticeTarget'      => 'talk:t-1:chairman',
					'canNotify'         => true,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
			),
			$weekend['clashes']
		);
		self::assertSame( 'ada', $this->db->talks['t-1']['chairman_participant_id'] );
		// A cancelled talk is no clash.
		$this->db->talks['t-1']['status'] = 'cancelled';
		self::assertSame( array(), Away_Self_Service::clashes( 'ada', '2030-01-12', '2030-01-14', 'weekend' ) );
	}

	/** An event cancels the weekend meeting: the talk is kept, but nobody has to be there, or can say that they can't. */
	public function test_a_talk_on_a_cancelled_weekend_is_no_clash_and_takes_no_notice(): void {
		$this->db->talks['t-1'] = array(
			'id'                               => 't-1',
			'date'                             => '2030-01-13',
			'title'                            => 'Keep on the watch',
			'talk_number'                      => 12,
			'status'                           => 'planned',
			'is_local'                         => 0,
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => 'ada',
			'watchtower_reader_participant_id' => null,
		);
		$this->db->hosts = array( 't-1' => 'ada' );
		self::assertCount( 2, Away_Self_Service::clashes( 'ada', '2030-01-12', '2030-01-14', 'weekend' ) );

		$this->db->events = array(
			array(
				'id'              => 'event-1',
				'type'            => 'other',
				'label'           => 'Hall floor repairs',
				'start_date'      => '2030-01-09',
				'end_date'        => '2030-01-09',
				'cancels_midweek' => '0',
				'cancels_weekend' => '1',
			),
		);
		Support_Digests::reset_operational_week_cache();
		$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'talk:t-1:chairman', 'reason' => '' ) ), 'notice_part_cancelled' );
		$saved = Away_Self_Service::add( 'ada', self::period( '2030-01-12', '2030-01-14', 'weekend' ) );
		self::assertSame( array(), $saved['clashes'] );
	}

	public function test_hosting_a_visiting_speaker_clashes_on_the_weekend_meeting_day_and_flags_hospitality_host(): void {
		$talk = array(
			'title'                            => 'Keep on the watch',
			'talk_number'                      => 12,
			'status'                           => 'planned',
			'is_local'                         => 0,
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
		);
		$this->db->talks['t-1'] = $talk + array( 'id' => 't-1', 'date' => '2030-01-13' );
		$this->db->hosts        = array( 't-1' => 'ada' );
		// Away for the midweek meeting only, or before that Sunday: fine.
		self::assertSame( array(), Away_Self_Service::add( 'ada', self::period( '2030-01-13', '2030-01-13', 'midweek' ) )['clashes'] );
		self::assertSame( array(), Away_Self_Service::add( 'ada', self::period( '2030-01-11', '2030-01-12' ) )['clashes'] );
		$sunday = self::period( '2030-01-12', '2030-01-14', 'weekend' );
		$saved  = Away_Self_Service::add( 'ada', $sunday );
		self::assertSame(
			array(
				array(
					'date'              => '2030-01-13',
					'label'             => 'Hospitality host',
					'noticeTarget'      => null,
					'canNotify'         => false,
					'alreadyNotified'   => false,
					'isHospitalityHost' => true,
				),
			),
			$saved['clashes']
		);
		// Hospitality host is never automatically removed.
		self::assertSame( 'ada', $this->db->hosts['t-1'] );

		// With another part that day, both clashes are returned with accurate flags.
		$this->db->talks['t-1']['chairman_participant_id'] = 'ada';
		$both_clashes                                      = Away_Self_Service::clashes( 'ada', '2030-01-12', '2030-01-14', 'weekend' );
		self::assertSame(
			array(
				array(
					'date'              => '2030-01-13',
					'label'             => 'Chairman',
					'noticeTarget'      => 'talk:t-1:chairman',
					'canNotify'         => true,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
				array(
					'date'              => '2030-01-13',
					'label'             => 'Hospitality host',
					'noticeTarget'      => null,
					'canNotify'         => false,
					'alreadyNotified'   => false,
					'isHospitalityHost' => true,
				),
			),
			$both_clashes
		);
		$this->db->talks['t-1']['chairman_participant_id'] = null;

		// Someone else hosting, a cancelled talk or a local speaker is no clash.
		$this->db->hosts = array( 't-1' => 'ben' );
		self::assertSame( array(), Away_Self_Service::clashes( 'ada', '2030-01-12', '2030-01-14', 'weekend' ) );
		$this->db->hosts = array( 't-1' => 'ada' );
		foreach ( array( array( 'status' => 'cancelled' ), array( 'is_local' => 1 ) ) as $change ) {
			$this->db->talks['t-1'] = $change + $talk + array( 'id' => 't-1', 'date' => '2030-01-13' );
			self::assertSame( array(), Away_Self_Service::clashes( 'ada', '2030-01-12', '2030-01-14', 'weekend' ) );
		}
	}

	public function test_adding_away_dates_locks_a_talk_before_its_host(): void {
		Away_Self_Service::add( 'ada', self::period( '2030-01-12', '2030-02-28' ) );
		self::assertSame(
			array(
				'take clm_access',
				'START TRANSACTION',
				// Without STRAIGHT_JOIN the database may lock the host first, unlike a withdrawal.
				'%i talk STRAIGHT_JOIN %i host ON host.talk_id = talk.id',
				'COMMIT',
				'release clm_access',
			),
			$this->db->steps
		);
	}

	public function test_the_publisher_removes_only_dates_they_added_and_sees_the_secretarys_without_notes(): void {
		$mine = self::key( '2030-03-01', '2030-03-02', 'midweek', 'Mine' );
		$this->publisher(
			'ada',
			array(
				self::period( '2029-12-01', '2029-12-05', 'both', 'Past' ),
				self::period( '2030-02-01', '2030-02-03', 'sunday', 'Secretary note about surgery' ),
				self::period( '2030-03-01', '2030-03-02', 'midweek', 'Mine' ),
			),
			// The second mark matches no saved period.
			array( $mine, self::key( '2030-04-01', '2030-04-02' ) )
		);
		$overview = Away_Self_Service::overview( 'ada' );
		self::assertSame( '2030-01-07', $overview['today'] );
		self::assertTrue( $overview['canAdd'] );
		self::assertSame( 366, $overview['maxLengthDays'] );
		self::assertSame( '2032-01-07', $overview['latestStart'] );
		// Past periods are left out; the secretary's keep their dates but not their notes.
		self::assertSame(
			array(
				array(
					'key'        => null,
					'start'      => '2030-02-01',
					'end'        => '2030-02-03',
					'days'       => 'weekend',
					'note'       => '',
					'addedInApp' => false,
				),
				array(
					'key'        => $mine,
					'start'      => '2030-03-01',
					'end'        => '2030-03-02',
					'days'       => 'midweek',
					'note'       => 'Mine',
					'addedInApp' => true,
				),
			),
			$overview['periods']
		);

		$this->refused( fn() => Away_Self_Service::remove( 'ada', array( 'key' => self::key( '2030-02-01', '2030-02-03', 'sunday', 'Secretary note about surgery' ) ) ), 'away_period_not_yours' );
		$this->refused( fn() => Away_Self_Service::remove( 'ada', array( 'key' => self::key( '2030-04-01', '2030-04-02' ) ) ), 'away_period_not_yours' );
		$this->refused( fn() => Away_Self_Service::remove( 'ada', array( 'key' => '2030-03-01|2030-03-02|midweek' ) ), 'invalid_request' );
		$after = Away_Self_Service::remove( 'ada', array( 'key' => $mine ) );
		self::assertSame( array( '2030-02-01' ), array_column( $after['periods'], 'start' ) );
		$private = $this->stored_private( 'ada' );
		self::assertCount( 2, $private['awayPeriods'] );
		self::assertSame( 'Secretary note about surgery', $private['awayPeriods'][1]['note'] );
		self::assertSame( array(), $private[ Participants::APP_ADDED_AWAY_FIELD ] );
	}

	public function test_unreadable_away_dates_are_never_shown_as_none(): void {
		$this->db->participants['ada']['private_payload_encrypted'] = Security::encrypt_json(
			array( 'awayPeriods' => array( array( 'start' => '2030-01-01' ) ) ),
			'participant.private',
			'ada',
			1
		);
		$this->refused( fn() => Away_Self_Service::overview( 'ada' ), 'away_dates_unreadable' );
		$this->refused( fn() => Away_Self_Service::add( 'ada', self::period( '2030-02-01', '2030-02-02' ) ), 'away_dates_unreadable' );
	}

	public function test_a_notice_is_refused_within_two_days_and_for_someone_elses_part(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-1',
		);
		$this->refused( fn() => Assignment_Notices::send( 'ben', array( 'target' => 'meeting:a-1', 'reason' => '' ) ), 'notice_part_not_found' );
		$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-9', 'reason' => '' ) ), 'notice_part_not_found' );
		$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1' ) ), 'invalid_request' );
		$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'hall:1', 'reason' => '' ) ), 'invalid_request' );
		$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => str_repeat( 'x', 201 ) ) ), 'notice_reason_too_long' );
		$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => array( 'x' ) ) ), 'invalid_request' );
		// Tuesday for a Thursday part: two days, too late.
		$GLOBALS['clm_test_now'] = '2030-01-08 00:01:00';
		$late                    = $this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => '' ) ), 'notice_too_late' );
		// The text is worded from the minimum: at least 3 days ahead is more than 2 days' notice.
		self::assertSame( 3, Assignment_Notices::MIN_DAYS_NOTICE );
		self::assertStringContainsString( 'more than 2 days’ notice', $late->getMessage() );
		self::assertSame( array(), $this->db->notices );
		// Monday, the last minute of the last day: allowed.
		$GLOBALS['clm_test_now'] = '2030-01-07 23:59:00';
		$own = Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => 'Night shift' ) );
		self::assertCount( 1, $own['notices'] );
		self::assertSame( 'meeting:a-1', $own['notices'][0]['target'] );
		self::assertSame( '2030-01-10', $own['notices'][0]['date'] );
		self::assertSame( 'sent', $own['notices'][0]['status'] );
		self::assertArrayNotHasKey( 'reason', $own['notices'][0] );
		$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => '' ) ), 'notice_exists' );
		// The reason is encrypted at rest and never audited.
		$stored = array_values( $this->db->notices )[0];
		self::assertStringNotContainsString( 'Night shift', (string) $stored['reason_encrypted'] );
		self::assertStringNotContainsString( 'Night shift', (string) wp_json_encode( $this->db->auditRows ) );
	}

	public function test_schedulers_see_open_notices_for_their_parts_until_someone_else_has_the_part(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-2',
		);
		$this->db->talks['t-1'] = array(
			'id'                               => 't-1',
			'date'                             => '2030-01-20',
			'title'                            => 'Keep on the watch',
			'talk_number'                      => 12,
			'status'                           => 'planned',
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => 'ada',
		);
		Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => 'Night shift' ) );
		Assignment_Notices::send( 'ada', array( 'target' => 'talk:t-1:watchtower_reader', 'reason' => '' ) );

		$midweek_only = Assignment_Notices::open_for( static fn( string $kind ): bool => 'midweek' === $kind );
		self::assertCount( 1, $midweek_only );
		self::assertSame(
			array(
				'kind'            => 'midweek',
				'target'          => 'meeting:a-1',
				'date'            => '2030-01-17',
				'participantId'   => 'ada',
				'participantName' => 'Ada Example',
				'part'            => 'Starting a conversation',
				'role'            => 'Student',
				'reason'          => 'Night shift',
			),
			array_diff_key( $midweek_only[0], array_flip( array( 'id', 'sentAt' ) ) )
		);
		$talks = Assignment_Notices::open_for( static fn( string $kind ): bool => 'public_talk' === $kind );
		self::assertSame( 'No. 12 Keep on the watch', $talks[0]['part'] );
		self::assertSame( 'Watchtower reader', $talks[0]['role'] );
		self::assertSame( array(), Assignment_Notices::open_for( static fn( string $kind ): bool => false ) );

		// Someone else has the part now: the notice is hidden while that lasts...
		$this->db->meetingParts['a-1']['participant_id'] = 'ben';
		self::assertSame( array(), Assignment_Notices::open_for( static fn( string $kind ): bool => 'midweek' === $kind ) );
		// ...and shows again, still open, once the part goes back to the publisher.
		$this->db->meetingParts['a-1']['participant_id'] = 'ada';
		self::assertSame( array( 'meeting:a-1' ), array_column( Assignment_Notices::open_for( static fn( string $kind ): bool => 'midweek' === $kind ), 'target' ) );
	}

	/** The counselor is stored on the chairman part, but is not the chairman. */
	public function test_a_counselors_part_is_named_after_the_role(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'counselor',
			'title'          => 'Chairman',
			'week_id'        => 'week-2',
		);
		$saved = Away_Self_Service::add( 'ada', self::period( '2030-01-15', '2030-01-19' ) );
		self::assertSame( 'Auxiliary Classroom Counselor', $saved['clashes'][0]['label'] );
		self::assertSame( 'meeting:a-1', $saved['clashes'][0]['noticeTarget'] );

		Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => '' ) );
		$open = Assignment_Notices::open_for( static fn( string $kind ): bool => 'midweek' === $kind );
		// The role is not said twice.
		self::assertSame( array( 'Auxiliary Classroom Counselor', '' ), array( $open[0]['part'], $open[0]['role'] ) );

		$this->db->meetingParts['a-1']['role'] = 'chairman';
		$open                                  = Assignment_Notices::open_for( static fn( string $kind ): bool => 'midweek' === $kind );
		self::assertSame( array( 'Chairman', 'Chairman' ), array( $open[0]['part'], $open[0]['role'] ) );
	}

	public function test_withdrawing_and_marking_handled(): void {
		$this->db->service['v-1'] = array(
			'id'              => 'v-1',
			'participant_id'  => 'ada',
			'kind'            => 'weekday_group_lead',
			'assignment_date' => '2030-01-15',
		);
		$own = Assignment_Notices::send( 'ada', array( 'target' => 'service:v-1', 'reason' => '' ) );
		$id  = $own['notices'][0]['id'];
		$this->refused( fn() => Assignment_Notices::withdraw( 'ben', $id ), 'not_found' );
		$this->refused( fn() => Assignment_Notices::mark_handled( $id, static fn( string $kind ): bool => 'midweek' === $kind ), 'forbidden' );

		Assignment_Notices::mark_handled( $id, static fn( string $kind ): bool => 'service' === $kind );
		self::assertSame( 'seen', Assignment_Notices::own( 'ada' )['notices'][0]['status'] );
		self::assertSame( array(), Assignment_Notices::open_for( static fn( string $kind ): bool => true ) );
		$this->refused( fn() => Assignment_Notices::withdraw( 'ada', $id ), 'notice_handled' );

		// Once handled, the publisher may send a new one.
		$again = Assignment_Notices::send( 'ada', array( 'target' => 'service:v-1', 'reason' => 'Still can’t' ) );
		$new   = array_values( array_filter( $again['notices'], static fn( array $notice ): bool => 'sent' === $notice['status'] ) )[0]['id'];
		$after = Assignment_Notices::withdraw( 'ada', $new );
		self::assertSame( array( 'seen' ), array_column( $after['notices'], 'status' ) );
		$this->refused( fn() => Assignment_Notices::mark_handled( $new, static fn( string $kind ): bool => true ), 'notice_withdrawn' );

		$actions = array_column( $this->db->auditRows, 'action_name' );
		self::assertContains( 'assignment_notice.send', $actions );
		self::assertContains( 'assignment_notice.handled', $actions );
		self::assertContains( 'assignment_notice.withdraw', $actions );
	}

	/**
	 * The Requests screen lists what was handled in the last two weeks: whoever
	 * holds the part now, without the reason, newest first, and only the kinds
	 * of part the viewer schedules.
	 */
	public function test_schedulers_see_notices_handled_in_the_last_two_weeks_without_their_reason(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-2',
		);
		$this->db->talks['t-1']        = array(
			'id'                               => 't-1',
			'date'                             => '2030-01-20',
			'title'                            => 'Keep on the watch',
			'talk_number'                      => 12,
			'status'                           => 'planned',
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => 'ada',
		);
		$GLOBALS['clm_test_users'][9100] = new \WP_User( 9100 );
		$GLOBALS['clm_test_users'][9100]->display_name = 'Chris Coordinator';
		$previous_user                    = $GLOBALS['clm_test_current_user_id'] ?? 0;
		$GLOBALS['clm_test_current_user_id'] = 9100;
		try {
			$midweek = Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => 'Night shift' ) )['notices'][0]['id'];
			Assignment_Notices::send( 'ada', array( 'target' => 'talk:t-1:watchtower_reader', 'reason' => 'Away' ) );
			self::assertSame( array(), Assignment_Notices::recently_handled_for( static fn( string $kind ): bool => true ) );

			Assignment_Notices::mark_handled( $midweek, static fn( string $kind ): bool => 'midweek' === $kind );
			// The part went to someone else, as it usually does once handled: still listed.
			$this->db->meetingParts['a-1']['participant_id'] = 'ben';
			$handled = Assignment_Notices::recently_handled_for( static fn( string $kind ): bool => 'midweek' === $kind );
			self::assertCount( 1, $handled );
			self::assertSame(
				array(
					'id'              => $midweek,
					'kind'            => 'midweek',
					'target'          => 'meeting:a-1',
					'date'            => '2030-01-17',
					'participantId'   => 'ada',
					'participantName' => 'Ada Example',
					'part'            => 'Starting a conversation',
					'role'            => 'Student',
					'handledByName'   => 'Chris Coordinator',
				),
				array_diff_key( $handled[0], array_flip( array( 'sentAt', 'handledAt' ) ) )
			);
			self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $handled[0]['handledAt'] );
			self::assertArrayNotHasKey( 'reason', $handled[0] );
			self::assertStringNotContainsString( 'Night shift', (string) wp_json_encode( $handled ) );
			// Only the kinds the viewer schedules; the open talk notice is not handled.
			self::assertSame( array(), Assignment_Notices::recently_handled_for( static fn( string $kind ): bool => 'public_talk' === $kind ) );
			self::assertSame( array( 'talk:t-1:watchtower_reader' ), array_column( Assignment_Notices::open_for( static fn( string $kind ): bool => true ), 'target' ) );

			// Handled more than two weeks ago: gone from the list.
			$this->db->notices[ $midweek ]['handled_at'] = gmdate( 'Y-m-d H:i:s', time() - ( Assignment_Notices::HANDLED_HISTORY_DAYS * DAY_IN_SECONDS + 60 ) );
			self::assertSame( array(), Assignment_Notices::recently_handled_for( static fn( string $kind ): bool => true ) );

			// A part removed since keeps no title: the app names its kind instead.
			$this->db->notices[ $midweek ]['handled_at'] = gmdate( 'Y-m-d H:i:s' );
			unset( $this->db->meetingParts['a-1'] );
			$removed = Assignment_Notices::recently_handled_for( static fn( string $kind ): bool => true )[0];
			self::assertSame( array( '', '' ), array( $removed['part'], $removed['role'] ) );
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $previous_user;
			unset( $GLOBALS['clm_test_users'][9100] );
		}
	}

	/** The Requests screen is gated exactly like marking a notice handled, and adds no scope. */
	public function test_the_requests_screen_is_gated_like_marking_a_notice_handled(): void {
		$requests = self::method_source( \CLM\OverseerSuite\Mobile::class, 'publisher_requests' );
		self::assertMatchesRegularExpression(
			'/self::device_has_notice_kind_scope\( \$device, \$kind \).*throw new Domain_Error\( \'You are not allowed to perform this action.\', 403, \'forbidden\' \);.*Assignment_Notices::managed_kinds\( static fn\( string \$kind \): bool => self::device_manages_notice_kind\( \$device, \$kind \) \);/s',
			$requests
		);
		self::assertStringContainsString( "'publisherNotices' => Assignment_Notices::open_for( \$manages ),", $requests );
		self::assertStringContainsString( "'handledNotices'   => Assignment_Notices::recently_handled_for( \$manages ),", $requests );
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertMatchesRegularExpression( "#'/assignment-notices',\\s*'GET',\\s*'schedule:read',\\s*static fn\\( \\\\WP_REST_Request \\\$request \\) => Controller::run\\( static fn\\(\\): array => Mobile::publisher_requests\\(\\) \\)#", $routes );

		$device = new ReflectionProperty( \CLM\OverseerSuite\Mobile::class, 'device' );
		try {
			foreach (
				array(
					'a publisher’s phone'       => array( 'id' => 'device-p', 'mode' => 'participant', 'scopes' => 'schedule:read assignments:self schedule:swap' ),
					'a phone that changes no part' => array( 'id' => 'device-a', 'mode' => 'admin', 'scopes' => 'schedule:read field-service:read' ),
				) as $who => $row
			) {
				$device->setValue( null, $row );
				$this->refused( static fn() => \CLM\OverseerSuite\Mobile::publisher_requests(), 'forbidden' );
				unset( $who );
			}
		} finally {
			$device->setValue( null, null );
		}
	}

	/** The server's answer has exactly the keys the shared fixture, and so the app, expect. */
	public function test_the_requests_answer_matches_the_shared_contract_fixture(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-publisher-requests-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-2',
		);
		$this->db->service['v-1']      = array(
			'id'              => 'v-1',
			'participant_id'  => 'ben',
			'kind'            => 'weekday_group_lead',
			'assignment_date' => '2030-01-15',
		);
		$open    = Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => 'Night shift' ) )['notices'][0]['id'];
		$handled = Assignment_Notices::send( 'ben', array( 'target' => 'service:v-1', 'reason' => '' ) )['notices'][0]['id'];
		Assignment_Notices::mark_handled( $handled, static fn( string $kind ): bool => true );
		unset( $open );

		$open_rows    = Assignment_Notices::open_for( static fn( string $kind ): bool => true );
		$handled_rows = Assignment_Notices::recently_handled_for( static fn( string $kind ): bool => true );
		self::assertSame( array_keys( $fixture['requests']['publisherNotices'][0] ), array_keys( $open_rows[0] ) );
		self::assertSame( array_keys( $fixture['requests']['handledNotices'][0] ), array_keys( $handled_rows[0] ) );
		foreach ( $fixture['requests']['handledNotices'] as $row ) {
			self::assertArrayNotHasKey( 'reason', $row );
		}
		self::assertSame(
			array( 'contractVersion', 'kinds', 'handledDays', 'publisherNotices', 'handledNotices' ),
			array_keys( $fixture['requests'] )
		);
		self::assertStringContainsString(
			"return array(\n\t\t\t'contractVersion'  => self::REQUESTS_CONTRACT_VERSION,\n\t\t\t'kinds'            => \$kinds,\n\t\t\t'handledDays'      => Assignment_Notices::HANDLED_HISTORY_DAYS,\n\t\t\t'publisherNotices' => Assignment_Notices::open_for( \$manages ),\n\t\t\t'handledNotices'   => Assignment_Notices::recently_handled_for( \$manages ),",
			self::method_source( \CLM\OverseerSuite\Mobile::class, 'publisher_requests' )
		);
		self::assertSame( Assignment_Notices::HANDLED_HISTORY_DAYS, $fixture['requests']['handledDays'] );
		self::assertSame( Assignment_Notices::HANDLED_HISTORY_DAYS, $fixture['limits']['handledDays'] );
		self::assertSame( 50, ( new ReflectionClassConstant( Assignment_Notices::class, 'HANDLED_LIST_LIMIT' ) )->getValue() );
		self::assertSame( $fixture['limits']['handledNotices'], ( new ReflectionClassConstant( Assignment_Notices::class, 'HANDLED_LIST_LIMIT' ) )->getValue() );
		self::assertSame( $fixture['limits']['publisherNotices'], ( new ReflectionClassConstant( Assignment_Notices::class, 'LIST_LIMIT' ) )->getValue() );
		self::assertSame( array_keys( Assignment_Notices::KIND_CAPABILITIES ), array( 'midweek', 'support', 'service', 'public_talk', 'field_service' ) );
		foreach ( $fixture['requests']['kinds'] as $kind ) {
			self::assertArrayHasKey( $kind, Assignment_Notices::KIND_CAPABILITIES );
		}
	}

	public function test_a_group_cart_duty_and_a_cancelled_talk_take_no_notice(): void {
		$this->db->service['v-2'] = array(
			'id'              => 'v-2',
			'participant_id'  => null,
			'kind'            => 'cart_group',
			'assignment_date' => '2030-01-19',
		);
		$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'service:v-2', 'reason' => '' ) ), 'notice_part_not_found' );
		$this->db->talks['t-1'] = array(
			'id'                               => 't-1',
			'date'                             => '2030-01-20',
			'title'                            => '',
			'talk_number'                      => null,
			'status'                           => 'cancelled',
			'speaker_participant_id'           => 'ada',
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
		);
		$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'talk:t-1:speaker', 'reason' => '' ) ), 'notice_part_cancelled' );
	}

	public function test_a_wordpress_edit_keeps_app_marks_only_for_periods_it_kept(): void {
		$private_values = new ReflectionMethod( Participants::class, 'private_values' );
		$current        = array(
			'notes'                            => 'Kept',
			'awayPeriods'                      => array( self::period( '2030-03-01', '2030-03-02' ), self::period( '2030-04-01', '2030-04-02' ) ),
			Participants::APP_ADDED_AWAY_FIELD => array( self::key( '2030-03-01', '2030-03-02' ), self::key( '2030-04-01', '2030-04-02' ) ),
			'futureAvailabilityField'          => array( 'kept' => true ),
		);
		// The secretary moved the April period: it is theirs now.
		$edited = $private_values->invoke(
			null,
			array( 'awayPeriods' => array( self::period( '2030-03-01', '2030-03-02' ), self::period( '2030-04-08', '2030-04-09' ) ) ),
			$current
		);
		self::assertSame( array( self::key( '2030-03-01', '2030-03-02' ) ), $edited[ Participants::APP_ADDED_AWAY_FIELD ] );
		self::assertSame( array( 'kept' => true ), $edited['futureAvailabilityField'] );
		// An edit that leaves away dates alone leaves the marks alone.
		$notes_only = $private_values->invoke( null, array( 'notes' => 'Changed' ), $current );
		self::assertSame( $current[ Participants::APP_ADDED_AWAY_FIELD ], $notes_only[ Participants::APP_ADDED_AWAY_FIELD ] );
		// WordPress shows which periods were added in the app.
		$this->publisher( 'ada', $current['awayPeriods'], $current[ Participants::APP_ADDED_AWAY_FIELD ] );
		$state = Participants::self_away_state( $this->db->participants['ada'] );
		self::assertSame( array( true, true ), $state['addedInApp'] );
	}

	public function test_a_copy_the_secretary_entered_is_never_the_publishers(): void {
		// The publisher added 1-14 March; the secretary entered the same days with a note,
		// and a second identical copy without one.
		$this->publisher(
			'ada',
			array(
				self::period( '2030-03-01', '2030-03-14', 'both', 'Surgery' ),
				self::period( '2030-03-01', '2030-03-14' ),
				self::period( '2030-03-01', '2030-03-14' ),
			),
			array( self::key( '2030-03-01', '2030-03-14' ) )
		);
		$overview = Away_Self_Service::overview( 'ada' );
		// One of the identical copies is the publisher's; the secretary's note never reaches the phone.
		self::assertSame( array( false, true, false ), array_column( $overview['periods'], 'addedInApp' ) );
		self::assertSame( array( '', '', '' ), array_column( $overview['periods'], 'note' ) );
		self::assertSame( array( null, self::key( '2030-03-01', '2030-03-14' ), null ), array_column( $overview['periods'], 'key' ) );
		self::assertStringNotContainsString( 'Surgery', (string) wp_json_encode( $overview ) );

		// Removing takes away the publisher's copy only.
		$after = Away_Self_Service::remove( 'ada', array( 'key' => self::key( '2030-03-01', '2030-03-14' ) ) );
		self::assertSame( array( false, false ), array_column( $after['periods'], 'addedInApp' ) );
		$private = $this->stored_private( 'ada' );
		self::assertSame( array( self::period( '2030-03-01', '2030-03-14', 'both', 'Surgery' ), self::period( '2030-03-01', '2030-03-14' ) ), $private['awayPeriods'] );
		self::assertSame( array(), $private[ Participants::APP_ADDED_AWAY_FIELD ] );
		$this->refused( fn() => Away_Self_Service::remove( 'ada', array( 'key' => self::key( '2030-03-01', '2030-03-14' ) ) ), 'away_period_not_yours' );
	}

	public function test_the_phone_gets_self_service_in_the_shape_it_parses(): void {
		$summary = new ReflectionMethod( \CLM\OverseerSuite\Mobile::class, 'self_service_summary' );
		$empty   = $summary->invoke( null, 'ada', array( 'items' => array() ) );
		self::assertSame(
			'{"selfService":{"today":"2030-01-07","awayDates":true,"noticeMinDays":3,"reasonMaxLength":200,"noticeTargets":{},"notices":[],"publicTalkOutlines":{"enabled":false,"approved":false}}}',
			wp_json_encode( $empty )
		);
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-2',
		);
		Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => '' ) );
		$filled = $summary->invoke(
			null,
			'ada',
			array(
				'items' => array(
					array(
						'id'             => 'meeting:a-1',
						'type'           => 'meeting_part',
						'occurrenceDate' => '2030-01-17',
						'status'         => 'active',
						'role'           => 'student',
					),
				),
			)
		);
		$json = json_decode( (string) wp_json_encode( $filled ), true );
		self::assertSame( array( 'meeting:a-1' => array( 'until' => '2030-01-14' ) ), $json['selfService']['noticeTargets'] );
		self::assertSame( array( 'id', 'target', 'date', 'status', 'sentAt', 'withdrawUntil' ), array_keys( $json['selfService']['notices'][0] ) );
		self::assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $json['selfService']['notices'][0]['sentAt'] );
		// A Thursday 17 January part can be taken back until Thursday 10 January.
		self::assertSame( '2030-01-10', $json['selfService']['notices'][0]['withdrawUntil'] );
	}

	public function test_a_reason_reaches_the_scheduler_as_typed_and_is_counted_as_typed(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-2',
		);
		// Apostrophes and "<" stay as typed; invisible marks and a pasted BOM go.
		$typed = "Can't come <- it's my daughter's wedding\u{200E}\r\nBack Monday\u{FEFF}";
		Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => $typed ) );
		$seen = Assignment_Notices::open_for( static fn( string $kind ): bool => 'midweek' === $kind );
		self::assertSame( "Can't come <- it's my daughter's wedding\nBack Monday", $seen[0]['reason'] );

		// 200 apostrophes fit: the length is counted on the text, not on HTML entities.
		Assignment_Notices::withdraw( 'ada', $seen[0]['id'] );
		Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => str_repeat( "'", 200 ) ) );
		self::assertSame( str_repeat( "'", 200 ), Assignment_Notices::open_for( static fn( string $kind ): bool => true )[0]['reason'] );
		$error = $this->refused( fn() => Assignment_Notices::send( 'ben', array( 'target' => 'meeting:a-1', 'reason' => str_repeat( 'é', 201 ) ) ), 'notice_reason_too_long' );
		self::assertSame( 400, $error->status() );
		self::assertSame( 'The reason can be at most 200 characters.', $error->getMessage() );
	}

	public function test_sending_again_after_withdrawing_reuses_the_row_under_a_new_id(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-2',
		);
		$GLOBALS['clm_test_uuid_counter'] = 0;
		$current                          = Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => 'First' ) )['notices'][0]['id'];
		$seen                             = array( $current );
		for ( $round = 0; $round < 5; ++$round ) {
			Assignment_Notices::withdraw( 'ada', $current );
			$GLOBALS['clm_test_now'] = sprintf( '2030-01-07 10:0%d:00', $round );
			$again                   = Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => 'Round ' . $round ) )['notices'];
			self::assertCount( 1, $again );
			self::assertNotContains( $again[0]['id'], $seen, 'A notice sent again must get a new id.' );
			$previous = $current;
			$current  = $again[0]['id'];
			$seen[]   = $current;
			// A scheduler's list from before the withdrawal can't mark the new notice handled unseen.
			$this->refused( fn() => Assignment_Notices::mark_handled( $previous, static fn( string $kind ): bool => true ), 'not_found' );
		}
		// One row, open again, with the newest reason, readable under its new id; every send and
		// withdrawal is audited.
		self::assertCount( 1, $this->db->notices );
		self::assertNull( $this->db->notices[ $current ]['withdrawn_at'] );
		self::assertSame( 'Round 4', Assignment_Notices::open_for( static fn( string $kind ): bool => true )[0]['reason'] );
		$actions = array_count_values( array_column( $this->db->auditRows, 'action_name' ) );
		self::assertSame( 6, $actions['assignment_notice.send'] );
		self::assertSame( 5, $actions['assignment_notice.withdraw'] );

		// A handled notice is never reopened: a later send is a new notice.
		Assignment_Notices::mark_handled( $current, static fn( string $kind ): bool => true );
		$after = Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => '' ) )['notices'];
		self::assertCount( 2, $this->db->notices );
		self::assertSame( array( 'seen', 'sent' ), array_column( $after, 'status' ) );
	}

	public function test_the_cutoff_is_counted_in_the_congregations_time_zone(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-1',
		);
		foreach ( array( 'Pacific/Auckland', 'America/Los_Angeles' ) as $zone ) {
			$GLOBALS['clm_test_timezone'] = $zone;
			// Tuesday just after midnight there, for a Thursday part: too late.
			$GLOBALS['clm_test_now'] = '2030-01-08 00:01:00';
			$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => '' ) ), 'notice_too_late' );
			// Monday just before midnight there: allowed, and dated by the meeting day.
			$GLOBALS['clm_test_now'] = '2030-01-07 23:59:00';
			$sent                    = Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => '' ) )['notices'];
			self::assertSame( array( '2030-01-10' ), array_column( $sent, 'date' ), $zone );
			// Three days before the part it can no longer be taken back in the app.
			$this->refused( fn() => Assignment_Notices::withdraw( 'ada', $sent[0]['id'] ), 'notice_too_late' );
			$this->db->notices = array();
		}
		$GLOBALS['clm_test_timezone'] = 'UTC';
	}

	public function test_a_notice_can_be_withdrawn_until_a_week_before_the_part_in_site_time(): void {
		// A Thursday part can be taken back until the Thursday before, a Sunday part until the Sunday before.
		self::assertSame( 7, Assignment_Notices::MIN_DAYS_WITHDRAW );
		self::assertSame( '2030-01-10', Assignment_Notices::last_withdraw_date( '2030-01-17' ) );
		self::assertSame( '2030-01-13', Assignment_Notices::last_withdraw_date( '2030-01-20' ) );
		self::assertSame( '2029-12-28', Assignment_Notices::last_withdraw_date( '2030-01-04' ) );
		self::assertSame( '2028-02-29', Assignment_Notices::last_withdraw_date( '2028-03-07' ) );
		self::assertNull( Assignment_Notices::last_withdraw_date( '2030-02-30' ) );
		self::assertNull( Assignment_Notices::last_withdraw_date( '17 January 2030' ) );

		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-2',
		);
		foreach ( array( 'Pacific/Auckland', 'America/Los_Angeles' ) as $zone ) {
			$GLOBALS['clm_test_timezone'] = $zone;
			$GLOBALS['clm_test_now']      = '2030-01-07 09:00:00';
			$sent                         = Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => '' ) )['notices'][0];
			self::assertSame( '2030-01-17', $sent['date'], $zone );
			self::assertSame( '2030-01-10', $sent['withdrawUntil'], $zone );
			$withdrawals = count( array_keys( array_column( $this->db->auditRows, 'action_name' ), 'assignment_notice.withdraw', true ) );

			// Friday just after midnight there, six days before the Thursday part: refused, in words
			// that name no button, and the notice stays open.
			$GLOBALS['clm_test_now'] = '2030-01-11 00:01:00';
			$late                    = $this->refused( fn() => Assignment_Notices::withdraw( 'ada', $sent['id'] ), 'notice_too_late' );
			self::assertSame( 409, $late->status() );
			self::assertSame( 'This part is less than 7 days away, so your notice can’t be taken back in the app. If you can do it after all, please tell whoever schedules it directly.', $late->getMessage() );
			self::assertNull( $this->db->notices[ $sent['id'] ]['withdrawn_at'], $zone );
			self::assertSame( array( 'sent' ), array_column( Assignment_Notices::own( 'ada' )['notices'], 'status' ), $zone );
			self::assertSame( $withdrawals, count( array_keys( array_column( $this->db->auditRows, 'action_name' ), 'assignment_notice.withdraw', true ) ), $zone );

			// Thursday just before midnight there, exactly seven days before: allowed.
			$GLOBALS['clm_test_now'] = '2030-01-10 23:59:00';
			self::assertSame( array(), Assignment_Notices::withdraw( 'ada', $sent['id'] )['notices'], $zone );
			self::assertNotNull( $this->db->notices[ $sent['id'] ]['withdrawn_at'], $zone );
			self::assertSame( $withdrawals + 1, count( array_keys( array_column( $this->db->auditRows, 'action_name' ), 'assignment_notice.withdraw', true ) ), $zone );

			// A retry whose first answer was lost stays quiet even once it is too late.
			$GLOBALS['clm_test_now'] = '2030-01-15 08:00:00';
			self::assertSame( array(), Assignment_Notices::withdraw( 'ada', $sent['id'] )['notices'], $zone );
			self::assertSame( $withdrawals + 1, count( array_keys( array_column( $this->db->auditRows, 'action_name' ), 'assignment_notice.withdraw', true ) ), $zone );
		}
		$GLOBALS['clm_test_timezone'] = 'UTC';
	}

	public function test_a_notice_less_than_a_week_away_or_already_seen_says_so(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-1',
		);
		$this->db->service['v-1']      = array(
			'id'              => 'v-1',
			'participant_id'  => 'ada',
			'kind'            => 'weekday_group_lead',
			'assignment_date' => '2030-01-15',
		);
		// Sent three days before the part: the last day to take it back has already passed.
		$soon = Assignment_Notices::send( 'ada', array( 'target' => 'meeting:a-1', 'reason' => '' ) )['notices'][0];
		self::assertSame( '2030-01-03', $soon['withdrawUntil'] );
		$this->refused( fn() => Assignment_Notices::withdraw( 'ada', $soon['id'] ), 'notice_too_late' );

		// Once a scheduler has seen it there is nothing to take back, and a late attempt still
		// says they have seen it.
		$later = Assignment_Notices::send( 'ada', array( 'target' => 'service:v-1', 'reason' => '' ) )['notices'];
		$later = array_values( array_filter( $later, static fn( array $notice ): bool => 'service:v-1' === $notice['target'] ) )[0];
		self::assertSame( '2030-01-08', $later['withdrawUntil'] );
		Assignment_Notices::mark_handled( $later['id'], static fn( string $kind ): bool => 'service' === $kind );
		$own = array_column( Assignment_Notices::own( 'ada' )['notices'], null, 'target' );
		self::assertSame( 'seen', $own['service:v-1']['status'] );
		self::assertNull( $own['service:v-1']['withdrawUntil'] );
		self::assertSame( '2030-01-03', $own['meeting:a-1']['withdrawUntil'] );
		$GLOBALS['clm_test_now'] = '2030-01-12 09:00:00';
		$this->refused( fn() => Assignment_Notices::withdraw( 'ada', $later['id'] ), 'notice_handled' );
	}

	public function test_a_talks_notices_move_with_the_talk(): void {
		$this->db->notices['n-1'] = array(
			'id'              => 'n-1',
			'participant_id'  => 'ada',
			'kind'            => 'public_talk',
			'assignment_id'   => 't-1',
			'occurrence'      => 'chairman',
			'occurrence_date' => '2030-01-13',
			'withdrawn_at'    => null,
			'handled_at'      => null,
		);
		$this->db->notices['n-2'] = array( 'id' => 'n-2', 'kind' => 'midweek', 'assignment_id' => 't-1', 'occurrence_date' => '2030-01-10' ) + $this->db->notices['n-1'];
		Assignment_Notices::move_with_talk( 't-1', '2030-01-13', '2030-01-27' );
		self::assertSame( '2030-01-27', $this->db->notices['n-1']['occurrence_date'] );
		// Only that talk's notices move.
		self::assertSame( '2030-01-10', $this->db->notices['n-2']['occurrence_date'] );

		// Public_Talks::update() moves them, from the date it locked, in the transaction that changes it.
		$update = self::method_source( \CLM\OverseerSuite\Domain\Public_Talks::class, 'update' );
		self::assertMatchesRegularExpression(
			'/Db::assert_write\( \$wpdb->update\( \$table, \$data, array\( \'id\' => \$id \) \) \);\s*\/\/[^\n]*\n\s*if \( \$transition\[\'date_changed\'\] \) \{\s*Assignment_Notices::move_with_talk\( \$id, \(string\) \$current\[\'date\'\], \(string\) \$data\[\'date\'\] \);/',
			$update
		);
	}

	public function test_parts_the_publisher_cannot_see_are_no_clash(): void {
		// A circuit visit in the week of 7 January moves the meeting to Tuesday 8 January.
		$this->db->events = array(
			array(
				'id'                    => 'event-1',
				'type'                  => 'circuit-visit',
				'label'                 => 'Circuit overseer’s visit',
				'start_date'            => '2030-01-08',
				'end_date'              => '2030-01-13',
				'circuit_overseer_name' => 'Brother Visitor',
				'service_talk_title'    => 'Keep on',
				'closing_song_number'   => 1,
			),
		);
		// The Bible Study assignment kept aside during the visit, and opening
		// comments that only follow from being chairman.
		$this->db->meetingParts['cbs-1']     = array(
			'id'             => 'cbs-1',
			'participant_id' => 'ada',
			'role'           => 'conductor',
			'title'          => 'Congregation Bible Study',
			'part_type'      => 'cbs',
			'week_id'        => 'week-1',
		);
		$this->db->meetingParts['opening-2'] = array(
			'id'             => 'opening-2',
			'participant_id' => 'ada',
			'role'           => 'chairman',
			'title'          => 'Opening Comments',
			'part_type'      => 'openingComments',
			'week_id'        => 'week-2',
		);
		self::assertSame( array(), Away_Self_Service::clashes( 'ada', '2030-01-08', '2030-01-17', 'both' ) );
		Away_Self_Service::add( 'ada', self::period( '2030-01-08', '2030-01-17' ) );

		// The same Bible Study in an ordinary week, or opening comments given on
		// their own (delegated), are parts the publisher holds.
		$this->db->meetingParts['cbs-2']               = array( 'id' => 'cbs-2', 'week_id' => 'week-2' ) + $this->db->meetingParts['cbs-1'];
		$this->db->meetingParts['opening-2']['delegated'] = 1;
		self::assertSame(
			array(
				array(
					'date'              => '2030-01-17',
					'label'             => 'Congregation Bible Study',
					'noticeTarget'      => 'meeting:cbs-2',
					'canNotify'         => true,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
				array(
					'date'              => '2030-01-17',
					'label'             => 'Opening Comments',
					'noticeTarget'      => 'meeting:opening-2',
					'canNotify'         => true,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
			),
			Away_Self_Service::clashes( 'ada', '2030-01-14', '2030-01-20', 'midweek' )
		);
	}

	public function test_clash_metadata_tracks_already_notified_and_three_day_notice_window(): void {
		$this->db->meetingParts['a-1'] = array(
			'id'             => 'a-1',
			'participant_id' => 'ada',
			'role'           => 'student',
			'title'          => 'Starting a conversation',
			'week_id'        => 'week-1',
		);
		$this->db->service['v-soon']   = array(
			'id'              => 'v-soon',
			'participant_id'  => 'ada',
			'kind'            => 'weekday_group_lead',
			'assignment_date' => '2030-01-09',
		);
		// Today is 2030-01-07: 2030-01-09 is only 2 days away (cannot notify), 2030-01-10 is 3 days away (can notify).
		$saved = Away_Self_Service::add( 'ada', self::period( '2030-01-08', '2030-01-12' ) );
		self::assertSame(
			array(
				array(
					'date'              => '2030-01-09',
					'label'             => 'Weekday group lead',
					'noticeTarget'      => 'service:v-soon',
					'canNotify'         => false,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
				array(
					'date'              => '2030-01-10',
					'label'             => 'Starting a conversation',
					'noticeTarget'      => 'meeting:a-1',
					'canNotify'         => true,
					'alreadyNotified'   => false,
					'isHospitalityHost' => false,
				),
			),
			$saved['clashes']
		);

		// Sending a notice using the returned noticeTarget succeeds without unassigning the part.
		Assignment_Notices::send( 'ada', array( 'target' => $saved['clashes'][1]['noticeTarget'], 'reason' => 'Away on trip' ) );
		self::assertSame( 'ada', $this->db->meetingParts['a-1']['participant_id'] );

		// Subsequent clash checks report alreadyNotified=true and canNotify=false for that part.
		$after = Away_Self_Service::clashes( 'ada', '2030-01-08', '2030-01-12', 'both' );
		self::assertFalse( $after[1]['canNotify'] );
		self::assertTrue( $after[1]['alreadyNotified'] );
	}

	public function test_an_inactive_or_departed_publisher_changes_nothing(): void {
		$this->db->service['v-1'] = array(
			'id'              => 'v-1',
			'participant_id'  => 'ada',
			'kind'            => 'weekday_group_lead',
			'assignment_date' => '2030-01-15',
		);
		$sent = Assignment_Notices::send( 'ada', array( 'target' => 'service:v-1', 'reason' => '' ) )['notices'][0]['id'];
		foreach ( array( array( 'active' => 0 ), array( 'leave_date' => '2030-01-06' ) ) as $change ) {
			$this->publisher( 'ada', array() );
			$this->db->participants['ada'] = $change + $this->db->participants['ada'];
			$this->refused( fn() => Away_Self_Service::add( 'ada', self::period( '2030-02-01', '2030-02-02' ) ), 'participant_required' );
			$this->refused( fn() => Away_Self_Service::remove( 'ada', array( 'key' => self::key( '2030-02-01', '2030-02-02' ) ) ), 'participant_required' );
			$this->refused( fn() => Assignment_Notices::send( 'ada', array( 'target' => 'service:v-1', 'reason' => '' ) ), 'participant_required' );
			$this->refused( fn() => Assignment_Notices::withdraw( 'ada', $sent ), 'participant_required' );
		}
		// Leaving today still counts as here today, as for the phone's sign-in.
		$this->publisher( 'ada', array() );
		$this->db->participants['ada']['leave_date'] = '2030-01-07';
		Assignment_Notices::withdraw( 'ada', $sent );
		self::assertNotNull( $this->db->notices[ $sent ]['withdrawn_at'] );
	}

	public function test_phone_writes_check_the_phone_again_under_the_access_lock(): void {
		foreach ( array( 'add_away_date', 'remove_away_date', 'send_assignment_notice', 'withdraw_assignment_notice' ) as $method ) {
			self::assertStringContainsString( 'return self::as_connected_device( static fn(): array => ', self::method_source( \CLM\OverseerSuite\Mobile::class, $method ), $method );
		}
		self::assertMatchesRegularExpression(
			'/return Access::with_provisioning_lock\(\s*static function \(\) use \( \$write \): mixed \{\s*self::require_device_still_connected\(\);\s*return \$write\(\);/',
			self::method_source( \CLM\OverseerSuite\Mobile::class, 'as_connected_device' )
		);
		// Withdrawing takes the same locks as sending: the access lock, then the publisher.
		$withdraw = self::method_source( Assignment_Notices::class, 'withdraw' );
		self::assertMatchesRegularExpression( '/Access::with_provisioning_lock\(.*Db::transaction\(.*Participants::lock_for_self_service\( \$participant_id \);\s*\$row = self::locked_row\( \$notice_id \);/s', $withdraw );

		// Mark handled: refused before any notice is read unless the phone may change a kind of part;
		// then the phone and the permission are read again under the lock.
		$handled = self::method_source( \CLM\OverseerSuite\Mobile::class, 'handle_assignment_notice' );
		self::assertMatchesRegularExpression(
			'/throw new Domain_Error\( \'You are not allowed to perform this action.\', 403, \'forbidden\' \);.*return Access::with_provisioning_lock\(.*self::require_device_still_connected\(\);.*Access::refresh_current_user_permission\( Assignment_Notices::KIND_CAPABILITIES\[ \$kind \] \).*Assignment_Notices::mark_handled\( \$notice_id, \$fresh \);/s',
			$handled
		);
	}

	public function test_a_phone_handles_notices_with_the_scope_that_changes_that_kind_of_part(): void {
		$scopes = ( new ReflectionClassConstant( \CLM\OverseerSuite\Mobile::class, 'NOTICE_KIND_SCOPES' ) )->getValue();
		self::assertSame( array_keys( Assignment_Notices::KIND_CAPABILITIES ), array_keys( $scopes ) );
		$has_scope = new ReflectionMethod( \CLM\OverseerSuite\Mobile::class, 'device_has_notice_kind_scope' );
		$admin     = array(
			'mode'   => 'admin',
			'scopes' => 'schedule:read service-schedule:swap',
		);
		self::assertTrue( $has_scope->invoke( null, $admin, 'service' ) );
		self::assertFalse( $has_scope->invoke( null, $admin, 'midweek' ) );
		self::assertFalse( $has_scope->invoke( null, $admin, 'hall' ) );
		// A publisher's phone never handles notices, whatever its scopes say.
		self::assertFalse( $has_scope->invoke( null, array( 'mode' => 'participant' ) + $admin, 'service' ) );
	}

	private static function method_source( string $class_name, string $method_name ): string {
		$method = new ReflectionMethod( $class_name, $method_name );
		$lines  = file( (string) $method->getFileName() );
		self::assertIsArray( $lines );
		return implode( '', array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) );
	}

	public function test_a_deleted_publisher_leaves_no_notices(): void {
		$this->db->notices['n-1'] = array(
			'id'              => 'n-1',
			'participant_id'  => 'ada',
			'occurrence_date' => '2030-01-10',
		);
		Assignment_Notices::delete_for_participant( 'ada' );
		self::assertSame( array(), $this->db->notices );
	}
}
