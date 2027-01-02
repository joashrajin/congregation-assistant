<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Domain\Public_Talks;
use PHPUnit\Framework\TestCase;

/** wpdb double for the candidates the public-talk duty pickers offer. */
final class PublicTalkCandidatesLeaverWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<int> The caller's scope, which is also every active group. */
	public array $groups = array( 3 );
	/** @var list<array<string,mixed>> Active participants in scope, as the candidate query returns them. */
	public array $participants = array();
	/** @var array<string,string> Who gives a public talk elsewhere, by date. */
	public array $awaySpeakers = array();
	/** @var list<string> Tables read through get_results, in order. */
	public array $reads = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'candidates_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return list<int> The caller's group scope and the active groups alike. */
	public function get_col( string $token ): array {
		unset( $token );
		return $this->groups;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$table         = (string) ( $this->prepared[ $token ]['args'][0] ?? '' );
		$this->reads[] = $table;
		if ( str_ends_with( $table, 'clm_participants' ) ) {
			return $this->participants;
		}
		if ( str_ends_with( $table, 'clm_public_talk_away' ) ) {
			$speaker = $this->awaySpeakers[ (string) $this->prepared[ $token ]['args'][1] ] ?? null;
			return null === $speaker ? array() : array( array( 'participant_id' => $speaker ) );
		}
		// A dated call also reads that date's other talks, whose duty holders it
		// leaves out (clm_public_talks), and the meeting weeks, to find that
		// Sunday's support roster (clm_meeting_weeks). Neither has anything here.
		return array();
	}
}

final class PublicTalkCandidatesLeaverTest extends TestCase {
	private const USER_ID = 98731;

	private mixed $originalWpdb;
	private string $originalNow;
	private string $originalTimezone;
	private int $originalUserId;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private mixed $originalProfile;
	/** @var array<int,array<string,mixed>> */
	private array $originalUserMeta;
	/** @var list<mixed> */
	private array $originalUserMetaUpdates;
	/** @var array<int,list<int>> */
	private array $originalGroupCache;
	private PublicTalkCandidatesLeaverWpdb $db;

	protected function setUp(): void {
		$this->originalWpdb            = $GLOBALS['wpdb'];
		$this->originalNow             = (string) $GLOBALS['clm_test_now'];
		$this->originalTimezone        = (string) $GLOBALS['clm_test_timezone'];
		$this->originalUserId          = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalUsers           = (array) $GLOBALS['clm_test_users'];
		$this->originalProfile         = $GLOBALS['clm_test_congregation_profile'];
		$this->originalUserMeta        = (array) $GLOBALS['clm_test_user_meta'];
		$this->originalUserMetaUpdates = (array) $GLOBALS['clm_test_user_meta_updates'];
		$this->originalGroupCache      = ( new ReflectionProperty( Access::class, 'group_cache' ) )->getValue();

		// Monday 7 January 2030 in site time, so yesterday was a Sunday.
		$GLOBALS['clm_test_now']                  = '2030-01-07 09:00:00';
		$GLOBALS['clm_test_timezone']             = 'UTC';
		$GLOBALS['clm_test_congregation_profile'] = array( 'weekendMeetingDay' => 'sunday' );
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User( self::USER_ID, array(), array( 'clm_manage_public_talks' => true ) );
		$GLOBALS['clm_test_current_user_id']      = self::USER_ID;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );

		// The leave date is the inclusive last day, and nothing clears the
		// Active tick once it has passed.
		$this->db               = new PublicTalkCandidatesLeaverWpdb();
		$this->db->participants = array(
			self::elder( 'elder-current', 'Adams', null ),
			self::elder( 'elder-left-yesterday', 'Baker', '2030-01-06' ),
			self::elder( 'elder-leaves-today', 'Clark', '2030-01-07' ),
		);
		$GLOBALS['wpdb']        = $this->db;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                          = $this->originalWpdb;
		$GLOBALS['clm_test_now']                  = $this->originalNow;
		$GLOBALS['clm_test_timezone']             = $this->originalTimezone;
		$GLOBALS['clm_test_current_user_id']      = $this->originalUserId;
		$GLOBALS['clm_test_users']                = $this->originalUsers;
		$GLOBALS['clm_test_congregation_profile'] = $this->originalProfile;
		$GLOBALS['clm_test_user_meta']            = $this->originalUserMeta;
		$GLOBALS['clm_test_user_meta_updates']    = $this->originalUserMetaUpdates;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, $this->originalGroupCache );
	}

	public function test_without_a_date_someone_past_the_last_day_is_not_offered(): void {
		$candidates = Public_Talks::assignment_candidates();

		// Someone leaving today is still offered; yesterday's leaver is not.
		$current = array( 'elder-current', 'elder-leaves-today' );
		self::assertSame( $current, array_column( $candidates['localSpeakers'], 'id' ) );
		self::assertSame( $current, array_column( $candidates['sundayChairmen'], 'id' ) );
		self::assertSame( $current, array_column( $candidates['watchtowerReaders'], 'id' ) );
		self::assertSame(
			array(
				'id'                     => 'elder-leaves-today',
				'name'                   => 'Brother Clark',
				'groupId'                => 3,
				'groupLabel'             => 'Group 3',
				'lastAssignedDate'       => null,
				'lastAssignedForRole'    => null,
				'recentCount'            => 0,
				'onSupportRoster'        => false,
				'alsoConductsWatchtower' => false,
			),
			$candidates['localSpeakers'][1]
		);
		// Without a date nothing date-related is read: no same-day talks, no support
		// roster. The groups are read for the hospitality group choices.
		self::assertContains( 'wp_clm_participants', $this->db->reads );
		self::assertSame( array(), array_values( array_diff( $this->db->reads, array( 'wp_clm_participants', 'wp_clm_groups' ) ) ) );
	}

	public function test_a_dated_call_still_offers_him_up_to_his_last_day(): void {
		// Yesterday, his last day, was a Sunday: a talk on that date may still use him.
		$on_last_day = Public_Talks::assignment_candidates( '2030-01-06' );

		$everyone = array( 'elder-current', 'elder-left-yesterday', 'elder-leaves-today' );
		self::assertSame( $everyone, array_column( $on_last_day['localSpeakers'], 'id' ) );
		self::assertSame( $everyone, array_column( $on_last_day['sundayChairmen'], 'id' ) );
		self::assertSame( $everyone, array_column( $on_last_day['watchtowerReaders'], 'id' ) );
		// The dated rules asked about that date's other talks and its support roster.
		self::assertContains( 'wp_clm_public_talks', $this->db->reads );
		self::assertContains( 'wp_clm_meeting_weeks', $this->db->reads );

		// The date's own rule, not today's, decides: a Sunday after both last days
		// offers neither leaver.
		$later = Public_Talks::assignment_candidates( '2030-01-13' );
		self::assertSame( array( 'elder-current' ), array_column( $later['localSpeakers'], 'id' ) );
		self::assertSame( array( 'elder-current' ), array_column( $later['sundayChairmen'], 'id' ) );
		self::assertSame( array( 'elder-current' ), array_column( $later['watchtowerReaders'], 'id' ) );
	}

	public function test_a_dated_call_offers_only_hosts_who_are_free_that_day_as_for_the_other_roles(): void {
		$away                   = static fn( string $days ): string => (string) wp_json_encode(
			array( array( 'start' => '2030-01-12', 'end' => '2030-01-14', 'days' => $days, 'note' => '' ) )
		);
		$this->db->participants = array(
			self::elder( 'elder-current', 'Adams', null ),
			self::elder( 'elder-leaves-first', 'Baker', '2030-01-12' ),
			array( 'join_date' => '2030-01-14' ) + self::elder( 'elder-joins-later', 'Clark', null ),
			array( 'away_periods' => $away( 'both' ) ) + self::elder( 'elder-away', 'Davis', null ),
			array( 'away_periods' => $away( 'midweek' ) ) + self::elder( 'elder-away-midweek', 'Evans', null ),
			self::elder( 'elder-speaks-elsewhere', 'Fisher', null ),
			array( 'is_elder' => '0', 'is_approved_sunday_chairman' => '0', 'is_approved_watchtower_reader' => '0' ) + self::elder( 'publisher', 'Grant', null ),
		);
		$this->db->awaySpeakers = array( '2030-01-13' => 'elder-speaks-elsewhere' );

		$sunday = Public_Talks::assignment_candidates( '2030-01-13' );
		self::assertSame( array( 'elder-current', 'elder-away-midweek' ), array_column( $sunday['watchtowerReaders'], 'id' ) );
		self::assertSame( array( 'elder-current', 'elder-away-midweek', 'publisher' ), array_column( $sunday['hospitalityHosts'], 'id' ) );

		// On a day without a weekend meeting only the join and leave dates count, as for a local speaker.
		$saturday   = Public_Talks::assignment_candidates( '2030-01-12' );
		$on_the_day = array( 'elder-current', 'elder-leaves-first', 'elder-away', 'elder-away-midweek', 'elder-speaks-elsewhere' );
		self::assertSame( $on_the_day, array_column( $saturday['localSpeakers'], 'id' ) );
		self::assertSame( array( ...$on_the_day, 'publisher' ), array_column( $saturday['hospitalityHosts'], 'id' ) );
	}

	/**
	 * An active elder approved as weekend chairman and Watchtower reader, so he
	 * qualifies for all three pickers, as the candidate query returns him.
	 *
	 * @return array<string,mixed>
	 */
	private static function elder( string $id, string $last_name, ?string $leave_date ): array {
		return array(
			'id'                            => $id,
			'group_id'                      => '3',
			'first_name'                    => 'Brother',
			'last_name'                     => $last_name,
			'gender'                        => 'M',
			'active'                        => '1',
			'is_approved_sunday_chairman'   => '1',
			'is_approved_watchtower_reader' => '1',
			'is_elder'                      => '1',
			'is_ministerial_servant'        => '0',
			'join_date'                     => null,
			'leave_date'                    => $leave_date,
			'away_periods'                  => null,
			'private_payload_encrypted'     => null,
			'group_label'                   => 'Group 3',
		);
	}
}
