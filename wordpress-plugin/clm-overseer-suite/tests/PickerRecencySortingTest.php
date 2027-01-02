<?php
/**
 * Recency sorting and conflict-cue tests for weekend and support pickers.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Support_Digests;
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
	/** @var list<array<string,mixed>> */
	public array $events = array();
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
			return array_column( $this->rowsOf( $this->supportAssignments, 'meeting_week_id', array_slice( $prepared['args'], 1 ) ), 'participant_id' );
		}
		return $this->groups;
	}

	/**
	 * @param list<array<string,mixed>> $rows   Stored rows.
	 * @param list<mixed>               $values Values the query asks for.
	 * @return list<array<string,mixed>>
	 */
	private function rowsOf( array $rows, string $column, array $values ): array {
		return array_values( array_filter( $rows, static fn( array $row ): bool => in_array( $row[ $column ], $values, true ) ) );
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
			return $this->rowsOf( $this->meetingWeeks, 'id', array_slice( $prepared['args'], 1 ) )[0] ?? null;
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
			if ( str_contains( $query, 't.date >= %s AND t.date <= %s' ) ) {
				list( , , $from, $to ) = $prepared['args'];
				return array_values( array_filter( $this->publicTalkHistory, static fn( array $row ): bool => $row['date'] >= $from && $row['date'] <= $to ) );
			}
			return str_contains( $query, 'is_local = 0' ) ? array() : $this->sameDateTalks;
		}
		if ( str_contains( $table, 'meeting_weeks' ) ) {
			return $this->meetingWeeks;
		}
		if ( str_contains( $table, 'support_assignments' ) ) {
			return $this->rowsOf( $this->supportAssignments, 'meeting_week_id', array_slice( $prepared['args'], 1 ) );
		}
		if ( str_contains( $table, 'congregation_events' ) ) {
			return $this->events;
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
	 * A brother approved for everything.
	 *
	 * @param list<array{start:string,end:string,days:string,note:string}> $away_periods Away periods.
	 * @param array<string,mixed>                                         $changes      Other columns.
	 * @return array<string,mixed>
	 */
	private static function brother( string $id, string $first, string $last, array $away_periods = array(), array $changes = array() ): array {
		return $changes + array(
			'id'                             => $id,
			'group_id'                       => 1,
			'group_label'                    => 'Group 1',
			'first_name'                     => $first,
			'last_name'                      => $last,
			'gender'                         => 'M',
			'active'                         => 1,
			'is_approved_sunday_chairman'    => 1,
			'is_approved_watchtower_reader'  => 1,
			'is_approved_prayer'             => 1,
			'is_approved_platform'           => 1,
			'is_excluded_from_meeting_parts' => 0,
			'is_elder'                       => 1,
			'is_ministerial_servant'         => 0,
			'join_date'                      => null,
			'leave_date'                     => null,
			'away_periods'                   => wp_json_encode( $away_periods ),
			'private_payload_encrypted'      => '',
		);
	}

	/**
	 * One stored talk as the history reads it.
	 *
	 * @param array<string,string> $people Column without "_participant_id" => participant.
	 * @return array<string,mixed>
	 */
	private static function talk( string $date, array $people, string $id = '' ): array {
		$row = array(
			'id'       => '' === $id ? 't-' . $date : $id,
			'date'     => $date,
			'is_local' => 1,
		);
		foreach ( array( 'speaker', 'chairman', 'watchtower_reader', 'opening_prayer', 'closing_prayer', 'host' ) as $role ) {
			$row[ $role . '_participant_id' ] = $people[ $role ] ?? null;
		}
		return $row;
	}

	/** @return array<string,mixed> */
	private static function week( string $id, string $label, int $month, int $year ): array {
		return array(
			'id'        => $id,
			'week_date' => $label,
			'month'     => $month,
			'year'      => $year,
		);
	}

	/** @return array<string,string> */
	private static function duty( string $week_id, string $role, string $participant_id ): array {
		return array(
			'participant_id'  => $participant_id,
			'role'            => $role,
			'meeting_week_id' => $week_id,
		);
	}

	/** @return array<string,mixed> */
	private static function event( string $type, string $start, string $end, ?int $cancels_midweek = null, ?int $cancels_weekend = null ): array {
		return array(
			'id'              => 'e-' . $start,
			'type'            => $type,
			'label'           => 'An event',
			'start_date'      => $start,
			'end_date'        => $end,
			'cancels_midweek' => $cancels_midweek,
			'cancels_weekend' => $cancels_weekend,
		);
	}

	/** @return array<string,mixed> */
	private static function fixture(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-recent-duties-v1.json' ), true, 512, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local contract fixture.
	}

	public function test_weekend_candidates_match_the_contract(): void {
		$fixture           = self::fixture()['weekend'];
		$db                = new PickerRecencyWpdb();
		$db->participants  = array(
			self::brother( 'p-adam', 'Adam', 'Alpha' ),
			self::brother( 'p-ben', 'Ben', 'Beta' ),
			self::brother( 'p-dan', 'Dan', 'Delta' ),
			self::brother( 'p-eli', 'Eli', 'Echo' ),
			self::brother( 'p-fred', 'Fred', 'Foxtrot' ),
		);
		$db->meetingWeeks       = array( self::week( 'wk-target', 'FEBRUARY 2-8', 2, 2026 ) );
		$db->supportAssignments = array( self::duty( 'wk-target', 'platform', 'p-eli' ) );
		$db->publicTalkHistory  = array(
			// Three weeks after is not the next weekend, and seven months before is too long ago.
			self::talk( '2026-03-01', array( 'chairman' => 'p-dan' ) ),
			self::talk( '2026-02-15', array( 'watchtower_reader' => 'p-adam', 'host' => 'p-eli' ) ),
			// The talk somebody is chosen for never counts.
			self::talk( '2026-02-08', array( 'chairman' => 'p-fred' ), 't-target' ),
			self::talk( '2026-02-01', array( 'chairman' => 'p-eli' ) ),
			self::talk( '2026-01-11', array( 'speaker' => 'p-ben' ) ),
			self::talk( '2025-11-02', array( 'chairman' => 'p-ben' ) ),
			self::talk( '2025-10-05', array( 'chairman' => 'p-fred' ) ),
			self::talk( '2025-07-06', array( 'chairman' => 'p-dan' ) ),
		);
		$GLOBALS['wpdb'] = $db;

		$project = new ReflectionMethod( Mobile::class, 'public_talk_candidate_projection' );
		self::assertSame(
			$fixture['answer']['candidates'],
			array_map( static fn( array $candidate ): array => $project->invoke( null, $candidate ), Public_Talks::assignment_candidates( $fixture['date'] )['sundayChairmen'] )
		);
	}

	public function test_support_candidates_match_the_contract(): void {
		$fixture                = self::fixture()['support'];
		$db                     = new PickerRecencyWpdb();
		$db->participants       = array(
			self::brother( 'p-adam', 'Adam', 'Alpha' ),
			self::brother( 'p-ben', 'Ben', 'Beta' ),
			self::brother( 'p-dan', 'Dan', 'Delta' ),
			self::brother( 'p-eli', 'Eli', 'Echo' ),
		);
		$db->meetingWeeks       = array(
			self::week( 'wk-old', 'JULY 28-AUGUST 3', 7, 2025 ),
			self::week( 'wk-november', 'NOVEMBER 3-9', 11, 2025 ),
			self::week( 'wk-january', 'JANUARY 12-18', 1, 2026 ),
			self::week( 'wk-target', 'FEBRUARY 2-8', 2, 2026 ),
			self::week( 'wk-next', 'FEBRUARY 9-15', 2, 2026 ),
			self::week( 'wk-later', 'FEBRUARY 16-22', 2, 2026 ),
		);
		$db->supportAssignments = array(
			self::duty( 'wk-old', 'platform', 'p-dan' ),
			self::duty( 'wk-november', 'platform', 'p-ben' ),
			self::duty( 'wk-november', 'soundControl1', 'p-adam' ),
			self::duty( 'wk-january', 'soundControl1', 'p-ben' ),
			self::duty( 'wk-target', 'platform', 'p-eli' ),
			self::duty( 'wk-next', 'soundControl1', 'p-adam' ),
			self::duty( 'wk-later', 'platform', 'p-dan' ),
		);
		$GLOBALS['wpdb'] = $db;

		self::assertSame( $fixture['answer']['candidates'], Support_Roster::mobile_support_candidates( $fixture['weekId'], $fixture['role'] ) );
	}

	public function test_fewer_duties_and_then_the_name_decide_between_brothers_with_the_same_last_date(): void {
		$db                    = new PickerRecencyWpdb();
		$db->participants      = array( self::brother( 'p-busy', 'Ben', 'Beta' ), self::brother( 'p-carl', 'Carl', 'Charlie' ), self::brother( 'p-dan', 'Dan', 'Delta' ) );
		$db->publicTalkHistory = array(
			self::talk( '2030-05-05', array( 'speaker' => 'p-busy', 'chairman' => 'p-carl', 'watchtower_reader' => 'p-dan' ) ),
			self::talk( '2030-04-07', array( 'chairman' => 'p-busy' ) ),
		);
		$GLOBALS['wpdb']       = $db;

		self::assertSame( array( 'p-carl', 'p-dan', 'p-busy' ), array_column( Public_Talks::assignment_candidates( '2030-07-07' )['sundayChairmen'], 'id' ) );
	}

	public function test_a_weekend_duty_that_does_not_take_place_does_not_count(): void {
		$db                    = new PickerRecencyWpdb();
		$db->participants      = array(
			self::brother( 'p-assembly', 'Adam', 'Alpha' ),
			self::brother( 'p-chair', 'Ben', 'Beta' ),
			self::brother( 'p-host', 'Carl', 'Charlie' ),
			self::brother( 'p-speaker', 'Dan', 'Delta' ),
		);
		$db->publicTalkHistory = array(
			self::talk( '2030-07-14', array( 'chairman' => 'p-assembly' ) ),
			self::talk( '2030-06-23', array( 'chairman' => 'p-assembly' ) ),
			self::talk( '2030-06-09', array( 'speaker' => 'p-speaker', 'chairman' => 'p-chair', 'host' => 'p-host' ) ),
		);
		$db->events            = array(
			self::event( 'circuit-visit', '2030-06-04', '2030-06-09' ),
			self::event( 'other', '2030-06-22', '2030-06-23', 0, 1 ),
			self::event( 'other', '2030-07-13', '2030-07-14', 0, 1 ),
		);
		$GLOBALS['wpdb']       = $db;
		Support_Digests::reset_operational_week_cache();

		$candidates = Public_Talks::assignment_candidates( '2030-07-07' )['sundayChairmen'];
		self::assertSame(
			array( 'p-assembly' => null, 'p-host' => null, 'p-speaker' => null, 'p-chair' => '2030-06-09' ),
			array_column( $candidates, 'lastAssignedDate', 'id' )
		);
		self::assertSame( array( false ), array_values( array_unique( array_column( $candidates, 'weekendDutyNextWeek' ) ) ) );
	}

	public function test_without_a_date_nothing_is_said_about_earlier_duties_and_the_names_stay_in_order(): void {
		$db                    = new PickerRecencyWpdb();
		$db->participants      = array( self::brother( 'p-adam', 'Adam', 'Alpha' ), self::brother( 'p-ben', 'Ben', 'Beta' ) );
		$db->publicTalkHistory = array( self::talk( '2030-06-23', array( 'chairman' => 'p-adam' ) ) );
		$GLOBALS['wpdb']       = $db;

		$pools = Public_Talks::assignment_candidates();
		foreach ( array( 'localSpeakers', 'sundayChairmen', 'watchtowerReaders', 'weekendPrayers', 'hospitalityHosts' ) as $pool ) {
			self::assertSame( array( 'p-adam', 'p-ben' ), array_column( $pools[ $pool ], 'id' ), $pool );
			foreach ( array( 'lastAssignedDate', 'lastAssignedForRole', 'recentCount', 'weekendDutyNextWeek' ) as $key ) {
				self::assertArrayNotHasKey( $key, $pools[ $pool ][0], $pool );
			}
		}
	}

	public function test_a_support_duty_has_the_date_of_the_meeting_that_was_held(): void {
		$role                                     = static fn( string $scope ): array => array(
			'label'         => ucfirst( $scope ) . ' only',
			'enabled'       => true,
			'approvalField' => 'is_approved_platform',
			'kind'          => 'platform',
			'section'       => 'sound',
			'genders'       => array( 'M' ),
			'meetingScope'  => $scope,
			'cooldownWeeks' => 0,
		);
		$GLOBALS['clm_test_congregation_profile'] = array(
			'midweekMeetingDay' => 'thursday',
			'weekendMeetingDay' => 'sunday',
			'supportRoles'      => array(
				'midweekonly' => $role( 'midweek' ),
				'weekendonly' => $role( 'weekend' ),
				'everymeeting' => $role( 'both' ),
			),
		);
		$db                     = new PickerRecencyWpdb();
		$db->participants       = array( self::brother( 'p-both', 'Adam', 'Alpha' ), self::brother( 'p-midweek', 'Ben', 'Beta' ), self::brother( 'p-weekend', 'Carl', 'Charlie' ) );
		$db->meetingWeeks       = array( self::week( 'wk-june', 'JUNE 17-23', 6, 2030 ), self::week( 'wk-may', 'MAY 6-12', 5, 2030 ), self::week( 'wk-july', 'JULY 1-7', 7, 2030 ) );
		$db->supportAssignments = array(
			self::duty( 'wk-may', 'weekendonly', 'p-weekend' ),
			self::duty( 'wk-june', 'midweekonly', 'p-midweek' ),
			self::duty( 'wk-june', 'weekendonly', 'p-weekend' ),
			self::duty( 'wk-june', 'everymeeting', 'p-both' ),
		);
		// Only the midweek meeting of that June week is cancelled.
		$db->events      = array( self::event( 'other', '2030-06-20', '2030-06-20', 1, 0 ) );
		$GLOBALS['wpdb'] = $db;
		Support_Digests::reset_operational_week_cache();

		self::assertSame(
			array( 'p-midweek' => null, 'p-both' => '2030-06-23', 'p-weekend' => '2030-06-23' ),
			array_column( Support_Roster::mobile_support_candidates( 'wk-july', 'everymeeting' ), 'lastAssignedDate', 'id' )
		);
	}

	public function test_the_console_roster_offers_the_approved_brothers_and_says_who_is_away_or_busy(): void {
		$away                   = static fn( string $start, string $end ): array => array( array( 'start' => $start, 'end' => $end, 'days' => 'both', 'note' => '' ) );
		$not_approved           = array( 'is_approved_platform' => 0 );
		$db                     = new PickerRecencyWpdb();
		$db->meetingWeeks       = array( self::week( 'wk-july', 'JULY 1-7', 7, 2030 ), self::week( 'wk-next', 'JULY 8-14', 7, 2030 ) );
		$db->participants       = array(
			self::brother( 'p-away', 'Adam', 'Alpha', $away( '2030-07-01', '2030-07-07' ) ),
			self::brother( 'p-chair', 'Ben', 'Beta' ),
			self::brother( 'p-free', 'Carl', 'Charlie' ),
			self::brother( 'p-holder', 'Dan', 'Delta', array(), $not_approved ),
			self::brother( 'p-later', 'Eli', 'Echo', $away( '2030-07-22', '2030-07-28' ) ),
			self::brother( 'p-next', 'Fred', 'Foxtrot' ),
			self::brother( 'p-never', 'Gus', 'Golf', array(), $not_approved ),
			self::brother( 'p-reader', 'Hal', 'Hotel' ),
		);
		$db->supportAssignments = array( self::duty( 'wk-july', 'platform', 'p-holder' ), self::duty( 'wk-july', 'soundControl1', 'p-free' ), self::duty( 'wk-next', 'soundControl1', 'p-next' ) );
		$db->meetingAssignments = array(
			array(
				'meeting_week_id' => 'wk-july',
				'participant_id'  => 'p-chair',
				'role'            => 'chairman',
				'part_type'       => 'chairman',
			),
		);
		$db->sameDateTalks      = array( self::talk( '2030-07-07', array( 'watchtower_reader' => 'p-reader' ) ) );
		$GLOBALS['wpdb']        = $db;

		$weeks    = Support_Roster::admin_month_candidates( 7, 2030 )['weeks'];
		$platform = $weeks['wk-july']['platform'];
		// Not p-never, who is not approved; p-holder is not either, but has the duty now.
		self::assertSame( array( 'p-holder', 'p-later', 'p-next', 'p-away', 'p-chair', 'p-free', 'p-reader' ), array_column( $platform, 'id' ) );
		self::assertSame( array( 'p-away' ), array_column( array_filter( $platform, static fn( array $candidate ): bool => $candidate['away'] ), 'id' ) );
		self::assertSame(
			array( 'p-chair' => 'Midweek chairman this week', 'p-free' => 'Has another support duty this week', 'p-reader' => 'Has a weekend meeting part or an away talk this weekend' ),
			array_filter( array_column( $platform, 'conflictReason', 'id' ) )
		);
		// Nothing speaks against a brother in the role he has, nor against one with another role in another week.
		self::assertSame( array( 'p-chair', 'p-free', 'p-reader' ), array_column( array_filter( $platform, static fn( array $candidate ): bool => $candidate['sameWeekConflict'] ), 'id' ) );
		self::assertNull( array_column( $weeks['wk-july']['soundControl1'], 'conflictReason', 'id' )['p-free'] );
		self::assertNull( array_column( $weeks['wk-next']['platform'], 'conflictReason', 'id' )['p-free'] );
		self::assertSame( array( 'p-next' ), array_column( array_filter( $platform, static fn( array $candidate ): bool => $candidate['supportDutyNextWeek'] ), 'id' ) );
		// He holds it in the first week only.
		self::assertNotContains( 'p-holder', array_column( $weeks['wk-next']['platform'], 'id' ) );
		self::assertSame( '2030-07-04', array_column( $weeks['wk-next']['platform'], 'lastAssignedDate', 'id' )['p-free'] );
	}
}
