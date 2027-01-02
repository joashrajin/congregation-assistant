<?php
/**
 * Recency sorting and conflict-cue tests for weekend and support pickers.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

/** Query-matching wpdb double for weekend and support recency tests. */
final class PickerRecencyWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 0;
	/** @var list<int> */
	public array $groups = array( 1 );
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $publicTalkHistory = array();
	/** @var list<array<string,mixed>> */
	public array $sameDateTalks = array();
	/** @var list<array<string,mixed>> */
	public array $meetingWeeks = array();
	/** @var list<array<string,mixed>> */
	public array $supportAssignments = array();
	/** @var list<array<string,mixed>> */
	public array $meetingAssignments = array();
	/** @var list<array<string,mixed>> */
	public array $watchtowerConductors = array();
	/** @var array<string,mixed>|null */
	public ?array $singleWeekRow = null;
	/** @var list<string> */
	public array $busySupportIds = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'picker_recency_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return int|false */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		unset( $table, $data, $format );
		return 1;
	}

	/** @return list<mixed> */
	public function get_col( string $token ): array {
		$prepared = $this->prepared[ $token ] ?? array(
			'query' => '',
			'args'  => array(),
		);
		$table    = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'support_assignments' ) ) {
			return $this->busySupportIds;
		}
		return $this->groups;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? array(
			'query' => '',
			'args'  => array(),
		);
		$table    = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'meeting_weeks' ) ) {
			return $this->singleWeekRow;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? array(
			'query' => '',
			'args'  => array(),
		);
		$query    = $prepared['query'];
		$table    = (string) ( $prepared['args'][0] ?? '' );

		if ( str_contains( $table, 'participants' ) ) {
			return $this->participants;
		}
		if ( str_contains( $table, 'clm_groups' ) ) {
			return array(
				array(
					'id'         => 1,
					'label'      => 'Group 1',
					'active'     => 1,
					'deleted_at' => null,
				),
			);
		}
		if ( str_contains( $table, 'watchtower_conductors' ) ) {
			return $this->watchtowerConductors;
		}
		if ( str_contains( $table, 'public_talks' ) ) {
			if ( str_contains( $query, 't.date >= %s AND t.date < %s' ) ) {
				return $this->publicTalkHistory;
			}
			return $this->sameDateTalks;
		}
		if ( str_contains( $table, 'meeting_weeks' ) ) {
			return $this->meetingWeeks;
		}
		if ( str_contains( $table, 'support_assignments' ) ) {
			return $this->supportAssignments;
		}
		if ( str_contains( $query, 'a.participant_id,a.role,mp.part_type' ) ) {
			return $this->meetingAssignments;
		}
		return array();
	}
}

final class PickerRecencySortingTest extends TestCase {
	private const USER_ID = 987654;

	private mixed $originalWpdb;
	private string $originalNow;
	private string $originalTimezone;
	private int $originalUserId;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private mixed $originalProfile;
	/** @var array<int,list<int>> */
	private array $originalGroupCache;

	protected function setUp(): void {
		$this->originalWpdb       = $GLOBALS['wpdb'];
		$this->originalNow        = (string) $GLOBALS['clm_test_now'];
		$this->originalTimezone   = (string) $GLOBALS['clm_test_timezone'];
		$this->originalUserId     = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalUsers      = (array) $GLOBALS['clm_test_users'];
		$this->originalProfile    = $GLOBALS['clm_test_congregation_profile'];
		$this->originalGroupCache = ( new ReflectionProperty( Access::class, 'group_cache' ) )->getValue();

		$GLOBALS['clm_test_now']                  = '2030-07-01 09:00:00';
		$GLOBALS['clm_test_timezone']             = 'UTC';
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay' => 'thursday',
			'weekendMeetingDay' => 'sunday',
		);
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User(
			self::USER_ID,
			array(),
			array(
				'clm_manage_public_talks'   => true,
				'clm_manage_support_roster' => true,
			)
		);
		$GLOBALS['clm_test_current_user_id']      = self::USER_ID;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                          = $this->originalWpdb;
		$GLOBALS['clm_test_now']                  = $this->originalNow;
		$GLOBALS['clm_test_timezone']             = $this->originalTimezone;
		$GLOBALS['clm_test_current_user_id']      = $this->originalUserId;
		$GLOBALS['clm_test_users']                = $this->originalUsers;
		$GLOBALS['clm_test_congregation_profile'] = $this->originalProfile;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, $this->originalGroupCache );
	}

	/**
	 * @param array<int,array<string,string>> $away_periods Away period ranges.
	 * @return array<string,mixed>
	 */
	private static function brother( string $id, string $first, string $last, array $away_periods = array() ): array {
		return array(
			'id'                              => $id,
			'group_id'                        => 1,
			'group_label'                     => 'Group 1',
			'first_name'                      => $first,
			'last_name'                       => $last,
			'gender'                          => 'M',
			'active'                          => 1,
			'is_approved_sunday_chairman'     => 1,
			'is_approved_watchtower_reader'   => 1,
			'is_approved_prayer'              => 1,
			'is_approved_platform'            => 1,
			'is_approved_sound'               => 1,
			'is_approved_attendant'           => 1,
			'is_approved_microphones'         => 1,
			'is_approved_zoom'                => 1,
			'is_excluded_from_meeting_parts'  => 0,
			'is_elder'                        => 1,
			'is_ministerial_servant'          => 0,
			'join_date'                       => null,
			'leave_date'                      => null,
			'away_periods'                    => wp_json_encode( $away_periods ),
			'private_payload_encrypted'       => '',
		);
	}

	public function test_weekend_candidates_sort_by_conflict_recency_count_and_name(): void {
		$db               = new PickerRecencyWpdb();
		$db->participants = array(
			self::brother( 'p-recent', 'Adam', 'Alpha' ),
			self::brother( 'p-older-busy', 'Ben', 'Beta' ),
			self::brother( 'p-older-light', 'Carl', 'Charlie' ),
			self::brother( 'p-never', 'Dan', 'Delta' ),
			self::brother( 'p-support', 'Eli', 'Echo' ),
		);
		$db->meetingWeeks = array(
			array(
				'id'        => 'wk-target',
				'week_date' => 'JULY 1-7',
				'month'     => 7,
				'year'      => 2030,
			),
		);
		// Eli is on Sunday support roster for 2030-07-07, so he gets soft-conflict rank 1.
		$db->supportAssignments = array(
			array(
				'participant_id'  => 'p-support',
				'role'            => 'platform',
				'meeting_week_id' => 'wk-target',
			),
		);
		// Weekend history prior to 2030-07-07:
		// - p-never: 0 duties
		// - p-older-light: last 2030-05-05, count 1 (chairman)
		// - p-older-busy: last 2030-05-05, count 2 (chairman + prayer on 2030-04-07)
		// - p-recent: last 2030-06-23, count 1 (watchtower_reader)
		$db->publicTalkHistory = array(
			array(
				'id'                               => 't-3',
				'date'                             => '2030-06-23',
				'is_local'                         => 0,
				'speaker_participant_id'           => null,
				'chairman_participant_id'          => null,
				'watchtower_reader_participant_id' => 'p-recent',
				'opening_prayer_participant_id'    => null,
				'closing_prayer_participant_id'    => null,
				'host_participant_id'              => null,
			),
			array(
				'id'                               => 't-2',
				'date'                             => '2030-05-05',
				'is_local'                         => 1,
				'speaker_participant_id'           => 'p-older-busy',
				'chairman_participant_id'          => 'p-older-light',
				'watchtower_reader_participant_id' => null,
				'opening_prayer_participant_id'    => null,
				'closing_prayer_participant_id'    => null,
				'host_participant_id'              => null,
			),
			array(
				'id'                               => 't-1',
				'date'                             => '2030-04-07',
				'is_local'                         => 0,
				'speaker_participant_id'           => null,
				'chairman_participant_id'          => 'p-older-busy',
				'watchtower_reader_participant_id' => null,
				'opening_prayer_participant_id'    => null,
				'closing_prayer_participant_id'    => null,
				'host_participant_id'              => null,
			),
		);
		$GLOBALS['wpdb']       = $db;

		$pools    = Public_Talks::assignment_candidates( '2030-07-07' );
		$chairmen = $pools['sundayChairmen'];

		self::assertSame(
			array( 'p-never', 'p-older-light', 'p-older-busy', 'p-recent', 'p-support' ),
			array_column( $chairmen, 'id' )
		);

		$by_id = array_column( $chairmen, null, 'id' );
		self::assertNull( $by_id['p-never']['lastAssignedDate'] );
		self::assertSame( 0, $by_id['p-never']['recentCount'] );
		self::assertSame( '2030-05-05', $by_id['p-older-light']['lastAssignedDate'] );
		self::assertSame( '2030-05-05', $by_id['p-older-light']['lastAssignedForRole'] );
		self::assertSame( 1, $by_id['p-older-light']['recentCount'] );
		self::assertSame( '2030-05-05', $by_id['p-older-busy']['lastAssignedDate'] );
		self::assertSame( '2030-04-07', $by_id['p-older-busy']['lastAssignedForRole'] );
		self::assertSame( 2, $by_id['p-older-busy']['recentCount'] );
		self::assertSame( '2030-06-23', $by_id['p-recent']['lastAssignedDate'] );
		self::assertNull( $by_id['p-recent']['lastAssignedForRole'] );
		self::assertTrue( $by_id['p-support']['onSupportRoster'] );
	}

	public function test_mobile_public_talk_projection_forwards_additive_recency_without_breaking_existing_keys(): void {
		$method    = new ReflectionMethod( Mobile::class, 'public_talk_candidate_projection' );
		$projected = $method->invoke(
			null,
			array(
				'id'                     => 'p-1',
				'name'                   => 'Sam Sample',
				'onSupportRoster'        => true,
				'conductsWatchtower'     => false,
				'alsoConductsWatchtower' => true,
				'lastAssignedDate'       => '2030-05-19',
				'lastAssignedForRole'    => '2030-04-14',
				'recentCount'            => 3,
			)
		);

		self::assertSame(
			array(
				'id'                     => 'p-1',
				'displayName'            => 'Sam Sample',
				'workedPreviousWeek'     => false,
				'onSupportRoster'        => true,
				'conductsWatchtower'     => false,
				'alsoConductsWatchtower' => true,
				'lastAssignedDate'       => '2030-05-19',
				'lastAssignedForRole'    => '2030-04-14',
				'recentCount'            => 3,
			),
			$projected
		);
	}

	public function test_mobile_support_candidates_sort_by_recency_and_count(): void {
		$db                = new PickerRecencyWpdb();
		$db->singleWeekRow = array(
			'id'        => 'wk-july',
			'week_date' => 'JULY 1-7',
			'month'     => 7,
			'year'      => 2030,
		);
		$db->meetingWeeks  = array(
			array(
				'id'        => 'wk-may',
				'week_date' => 'MAY 6-12',
				'month'     => 5,
				'year'      => 2030,
			),
			array(
				'id'        => 'wk-jun',
				'week_date' => 'JUNE 17-23',
				'month'     => 6,
				'year'      => 2030,
			),
			$db->singleWeekRow,
		);
		$db->participants  = array(
			self::brother( 'p-recent', 'Adam', 'Alpha' ),
			self::brother( 'p-older', 'Ben', 'Beta' ),
			self::brother( 'p-never', 'Carl', 'Charlie' ),
		);
		$db->supportAssignments = array(
			array(
				'participant_id'  => 'p-recent',
				'role'            => 'platform',
				'meeting_week_id' => 'wk-jun',
			),
			array(
				'participant_id'  => 'p-older',
				'role'            => 'sound',
				'meeting_week_id' => 'wk-may',
			),
		);
		$GLOBALS['wpdb']   = $db;

		$candidates = Support_Roster::mobile_support_candidates( 'wk-july', 'platform' );

		self::assertSame( array( 'p-never', 'p-older', 'p-recent' ), array_column( $candidates, 'id' ) );
		self::assertNull( $candidates[0]['lastAssignedDate'] );
		self::assertSame( 0, $candidates[0]['recentCount'] );
		self::assertSame( '2030-05-06', $candidates[1]['lastAssignedDate'] );
		self::assertNull( $candidates[1]['lastAssignedForRole'] );
		self::assertSame( 1, $candidates[1]['recentCount'] );
		self::assertSame( '2030-06-17', $candidates[2]['lastAssignedDate'] );
		self::assertSame( '2030-06-17', $candidates[2]['lastAssignedForRole'] );
		self::assertSame( 1, $candidates[2]['recentCount'] );
	}

	public function test_admin_month_candidates_surface_away_and_same_week_conflicts(): void {
		$db               = new PickerRecencyWpdb();
		$db->meetingWeeks = array(
			array(
				'id'        => 'wk-july',
				'week_date' => 'JULY 1-7',
				'month'     => 7,
				'year'      => 2030,
			),
		);
		$db->participants = array(
			self::brother( 'p-away', 'Adam', 'Alpha', array( array( 'startDate' => '2030-07-01', 'endDate' => '2030-07-07' ) ) ),
			self::brother( 'p-chair', 'Ben', 'Beta' ),
			self::brother( 'p-free', 'Carl', 'Charlie' ),
		);
		$db->meetingAssignments = array(
			array(
				'meeting_week_id' => 'wk-july',
				'participant_id'  => 'p-chair',
				'role'            => 'chairman',
				'part_type'       => 'chairman',
			),
		);
		$GLOBALS['wpdb'] = $db;

		$result   = Support_Roster::admin_month_candidates( 7, 2030 );
		$platform = $result['weeks']['wk-july']['platform'] ?? array();

		// Free brother sorts ahead of away and conflicting brothers.
		self::assertSame( 'p-free', $platform[0]['id'] );
		$by_id = array_column( $platform, null, 'id' );
		self::assertFalse( $by_id['p-free']['away'] );
		self::assertFalse( $by_id['p-free']['sameWeekConflict'] );
		self::assertTrue( $by_id['p-away']['away'] );
		self::assertTrue( $by_id['p-chair']['sameWeekConflict'] );
		self::assertSame( 'Midweek chairman this week', $by_id['p-chair']['conflictReason'] );
	}
}
