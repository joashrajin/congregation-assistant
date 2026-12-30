<?php
/**
 * Mobile support-roster candidate and swap-guard regression tests.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Support_Roster;
use PHPUnit\Framework\TestCase;

/** Query-matching database double for mobile support-roster flows. */
final class MobileSupportRosterWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var list<int> */
	public array $groupIds = array( 1 );
	/** @var array<string,mixed>|null */
	public ?array $weekRow = null;
	/** @var array<string,mixed>|null Preview row for the slot under test. */
	public ?array $existingPreview = null;
	/** @var array<string,array<string,mixed>> */
	public array $participantById = array();
	/** @var list<array<string,mixed>> */
	public array $participantRows = array();
	/** @var list<string> */
	public array $busyIds = array();
	/** @var list<array<string,mixed>> */
	public array $events = array();
	/** @var list<array<string,mixed>> Meeting-program rows for the week (participant_id, role, part_type). */
	public array $meetingAssignmentRows = array();
	/** @var list<array<string,mixed>> Public-talk rows for the weekend. */
	public array $publicTalkRows = array();
	/** @var list<array<string,mixed>> Away-talk rows for the weekend. */
	public array $awayTalkRows = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token = 'mobile_support_' . count( $this->prepared );
		$this->prepared[ $token ] = array( 'query' => $query, 'args' => $args );
		return $token;
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		$table    = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'support_assignments' ) ) {
			return $this->busyIds;
		}
		if ( str_contains( $prepared['query'], 'SELECT DATABASE()' ) ) {
			return array( 'mobile_support_roster_test' );
		}
		return $this->groupIds;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output ): ?array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		$table    = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'meeting_weeks' ) ) {
			return $this->weekRow;
		}
		if ( str_contains( $table, 'support_assignments' ) ) {
			return $this->existingPreview;
		}
		if ( str_contains( $table, 'participants' ) ) {
			$id = (string) ( $prepared['args'][1] ?? '' );
			return $this->participantById[ $id ] ?? null;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		$query    = $prepared['query'];
		$table    = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'congregation_events' ) ) {
			return $this->events;
		}
		if ( str_contains( $query, 'p.active = 1' ) ) {
			return $this->participantRows;
		}
		// The one-week helpers read through the batch queries, whose rows carry
		// the week or the date they belong to.
		if ( str_contains( $query, 'a.participant_id,a.role,mp.part_type' ) ) {
			$week_id = (string) ( $prepared['args'][2] ?? '' );
			return array_map( static fn( array $row ): array => $row + array( 'meeting_week_id' => $week_id ), $this->meetingAssignmentRows );
		}
		$date = (string) ( $prepared['args'][1] ?? '' );
		if ( str_contains( $table, 'public_talk_away' ) ) {
			return array_map( static fn( array $row ): array => $row + array( 'date' => $date ), $this->awayTalkRows );
		}
		if ( str_contains( $table, 'public_talks' ) ) {
			return array_map( static fn( array $row ): array => $row + array( 'date' => $date ), $this->publicTalkRows );
		}
		return array();
	}

	public function get_var( string $token ): mixed {
		if ( 'SELECT DATABASE()' === $token ) {
			return 'mobile_support_roster_test';
		}
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		if ( str_contains( $prepared['query'], 'GET_LOCK(' ) || str_contains( $prepared['query'], 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		return null;
	}

	public function query( string $query ): int {
		unset( $query );
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		$this->inserts[] = array( 'table' => $table, 'data' => $data );
		return 1;
	}
}

final class MobileSupportRosterTest extends TestCase {
	private mixed $original_wpdb;
	private array $original_users;
	private int $original_user_id;
	private array $original_options;

	protected function setUp(): void {
		$this->original_wpdb    = $GLOBALS['wpdb'];
		$this->original_users   = $GLOBALS['clm_test_users'];
		$this->original_user_id = (int) $GLOBALS['clm_test_current_user_id'];
		$this->original_options = $GLOBALS['clm_test_options'];
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                      = $this->original_wpdb;
		$GLOBALS['clm_test_users']            = $this->original_users;
		$GLOBALS['clm_test_current_user_id']  = $this->original_user_id;
		$GLOBALS['clm_test_options']          = $this->original_options;
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	public function test_mobile_candidates_filter_to_eligible_unassigned_publishers(): void {
		$db            = new MobileSupportRosterWpdb();
		$db->weekRow   = array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 );
		$db->busyIds   = array( 'participant-busy' );
		$db->participantRows = array(
			$this->participant( 'participant-1', 'Able', 'Brother', 'M', 1 ),
			$this->participant( 'participant-busy', 'Busy', 'Brother', 'M', 1 ),
			$this->participant( 'participant-female', 'Female', 'Sister', 'F', 1 ),
			$this->participant( 'participant-unapproved', 'New', 'Publisher', 'M', 0 ),
		);
		$user_id = 991101;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_support_roster' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['wpdb']                     = $db;
		Access::refresh_user_groups( $user_id );

		$candidates = Support_Roster::mobile_support_candidates( 'week-1', 'platform' );

		self::assertSame( array( 'participant-1' ), array_column( $candidates, 'id' ) );
		self::assertSame( 'Able Brother', $candidates[0]['displayName'] );
		self::assertSame( 1, $candidates[0]['groupId'] );
	}

	public function test_mobile_candidates_leave_out_the_conflicts_the_save_refuses(): void {
		$db            = new MobileSupportRosterWpdb();
		$db->weekRow   = array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 );
		$db->participantRows = array(
			$this->participant( 'participant-1', 'Able', 'Brother', 'M', 1 ),
			$this->participant( 'participant-chairman', 'Chair', 'Brother', 'M', 1 ),
			$this->participant( 'participant-opening', 'Opening', 'Prayer', 'M', 1 ),
			$this->participant( 'participant-reader', 'Reader', 'Brother', 'M', 1 ),
			$this->participant( 'participant-away', 'Away', 'Speaker', 'M', 1 ),
			$this->participant( 'participant-visitor', 'Visiting', 'Speaker', 'M', 1 ),
		);
		// set() refuses the week's chairman for a midweek role (meeting_assignment_conflict)
		// and a public-talk duty or away talk for a weekend role (public_talk_conflict).
		$db->meetingAssignmentRows = array(
			array( 'participant_id' => 'participant-chairman', 'role' => 'chairman', 'part_type' => 'chairman' ),
			// A prayer or a derived chairman row is not the chairman slot, so it is no hard conflict.
			array( 'participant_id' => 'participant-opening', 'role' => 'prayer', 'part_type' => 'opening_prayer' ),
		);
		$db->publicTalkRows = array(
			array(
				'speaker_participant_id'           => 'participant-visitor',
				'chairman_participant_id'          => null,
				'watchtower_reader_participant_id' => 'participant-reader',
				'is_local'                         => 0,
			),
		);
		$db->awayTalkRows = array( array( 'participant_id' => 'participant-away' ) );
		$user_id = 991103;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_support_roster' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['wpdb']                     = $db;
		Access::refresh_user_groups( $user_id );

		$candidates = Support_Roster::mobile_support_candidates( 'week-1', 'platform' );

		// A visiting speaker's linked row is not a local talk, so only he stays besides Able and the prayer.
		self::assertSame(
			array( 'participant-1', 'participant-opening', 'participant-visitor' ),
			array_column( $candidates, 'id' )
		);
	}

	public function test_a_one_meeting_role_leaves_out_only_that_meeting_s_conflict(): void {
		$role = static fn( string $label, string $scope ): array => array(
			'label'         => $label,
			'enabled'       => true,
			'approvalField' => 'is_approved_platform',
			'kind'          => 'platform',
			'section'       => 'sound',
			'genders'       => array( 'M' ),
			'meetingScope'  => $scope,
			'cooldownWeeks' => 0,
		);
		$GLOBALS['clm_test_congregation_profile'] = array(
			'supportRoles' => array(
				'midweekonly' => $role( 'Midweek only', 'midweek' ),
				'weekendonly' => $role( 'Weekend only', 'weekend' ),
			),
		);
		$db            = new MobileSupportRosterWpdb();
		$db->weekRow   = array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 );
		$db->participantRows = array(
			$this->participant( 'participant-1', 'Able', 'Brother', 'M', 1 ),
			$this->participant( 'participant-chairman', 'Chair', 'Brother', 'M', 1 ),
			$this->participant( 'participant-reader', 'Reader', 'Brother', 'M', 1 ),
		);
		$db->meetingAssignmentRows = array(
			array( 'participant_id' => 'participant-chairman', 'role' => 'chairman', 'part_type' => 'chairman' ),
		);
		$db->publicTalkRows = array(
			array(
				'speaker_participant_id'           => null,
				'chairman_participant_id'          => null,
				'watchtower_reader_participant_id' => 'participant-reader',
				'is_local'                         => 0,
			),
		);
		$user_id = 991104;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_support_roster' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['wpdb']                     = $db;
		Access::refresh_user_groups( $user_id );

		// The midweek chairman is refused a midweek role; the weekend reader is not.
		self::assertSame(
			array( 'participant-1', 'participant-reader' ),
			array_column( Support_Roster::mobile_support_candidates( 'week-1', 'midweekonly' ), 'id' )
		);
		// And the other way round for a weekend role.
		self::assertSame(
			array( 'participant-1', 'participant-chairman' ),
			array_column( Support_Roster::mobile_support_candidates( 'week-1', 'weekendonly' ), 'id' )
		);
	}

	public function test_mobile_candidates_reject_disabled_roles_and_unknown_weeks(): void {
		$db          = new MobileSupportRosterWpdb();
		$db->weekRow = null;
		$user_id     = 991102;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_support_roster' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['wpdb']                     = $db;
		Access::refresh_user_groups( $user_id );

		try {
			Support_Roster::mobile_support_candidates( 'week-missing', 'platform' );
			self::fail( 'Candidates were listed for a missing week.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'not_found', $error->error_code() );
		}
	}

	public function test_support_swap_rejects_a_changed_slot_holder(): void {
		$db                   = new MobileSupportRosterWpdb();
		$db->weekRow          = array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 );
		$db->existingPreview  = array(
			'id'             => 'support-1',
			'meeting_week_id' => 'week-1',
			'role'           => 'platform',
			'participant_id' => 'participant-2',
			'group_id'       => 1,
		);
		$db->participantById  = array(
			'participant-2' => $this->participant( 'participant-2', 'Current', 'Holder', 'M', 1 ),
		);
		$user_id = 991103;
		$GLOBALS['clm_test_users'][ $user_id ] = new WP_User(
			$user_id,
			array(),
			array( 'clm_manage_support_roster' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['wpdb']                     = $db;

		try {
			Support_Roster::set(
				array(
					'meetingWeekId'         => 'week-1',
					'role'                  => 'platform',
					'participantId'         => 'participant-1',
					'expectedParticipantId' => 'participant-1',
				)
			);
			self::fail( 'A changed support slot was overwritten.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'stale_assignment', $error->error_code() );
			self::assertSame( 409, $error->status() );
		}
		self::assertSame( array(), $db->inserts );
	}

	/** @return array<string,mixed> */
	private function participant( string $id, string $first, string $last, string $gender, int $approved ): array {
		return array(
			'id'                        => $id,
			'group_id'                  => 1,
			'active'                    => 1,
			'gender'                    => $gender,
			'first_name'                => $first,
			'last_name'                 => $last,
			'is_approved_platform'      => $approved,
			'join_date'                 => null,
			'leave_date'                => null,
			'away_periods'              => '[]',
			'private_payload_encrypted' => null,
		);
	}
}
