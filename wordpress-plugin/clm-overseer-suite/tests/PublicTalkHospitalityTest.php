<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Public_Talk_Hospitality;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

/** Answers the hospitality queries (hosts, the groups talks name, groups, a publisher's group) with fixed rows. */
final class PublicTalkHospitalityWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<string> */
	public array $queries = array();

	/**
	 * @param list<array<string,mixed>> $hosts        public_talk_hosts joined with the host's name.
	 * @param list<array<string,mixed>> $talks        public_talks rows with id and hospitality_group_ids.
	 * @param list<array<string,mixed>> $groups       groups rows in display order.
	 * @param list<array<string,mixed>> $participants participants rows with id and group_id.
	 */
	/** @var list<array<string,mixed>> */
	public array $events = array();

	public function __construct(
		private array $hosts = array(),
		private array $talks = array(),
		private array $groups = array(),
		private array $participants = array()
	) {}

	public function prepare( string $query, mixed ...$args ): string {
		return vsprintf( str_replace( array( '%i', '%s', '%d' ), array( '%s', "'%s'", '%d' ), $query ), $args );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $output ): array {
		$this->queries[] = $query;
		if ( str_contains( $query, 'wp_clm_public_talk_hosts' ) ) {
			return self::named( $this->hosts, 'talk_id', $query );
		}
		if ( str_contains( $query, 'wp_clm_public_talks' ) ) {
			return array_values(
				array_filter(
					self::named( $this->talks, 'id', $query ),
					static fn( array $row ): bool => '' !== (string) ( $row['hospitality_group_ids'] ?? '' )
				)
			);
		}
		if ( str_contains( $query, 'wp_clm_groups' ) ) {
			return $this->groups;
		}
		if ( str_contains( $query, 'wp_clm_congregation_events' ) ) {
			return $this->events;
		}
		throw new LogicException( 'Unexpected query: ' . $query );
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( ! str_contains( $query, 'wp_clm_participants' ) ) {
			throw new LogicException( 'Unexpected query: ' . $query );
		}
		foreach ( $this->participants as $participant ) {
			if ( str_contains( $query, "'" . $participant['id'] . "'" ) ) {
				return null === $participant['group_id'] ? null : (string) $participant['group_id'];
			}
		}
		return null;
	}

	/**
	 * The rows whose key the query names.
	 *
	 * @param list<array<string,mixed>> $rows Rows.
	 * @return list<array<string,mixed>>
	 */
	private static function named( array $rows, string $key, string $query ): array {
		return array_values( array_filter( $rows, static fn( array $row ): bool => str_contains( $query, "'" . $row[ $key ] . "'" ) ) );
	}
}

final class PublicTalkHospitalityTest extends TestCase {
	private mixed $originalWpdb;
	private string $originalNow;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalNow  = (string) $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_now'] = '2030-04-10 09:00:00';
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']         = $this->originalWpdb;
		$GLOBALS['clm_test_now'] = $this->originalNow;
	}

	/** @return array<string,mixed> */
	private static function talk( string $id, string $date, bool $local = false, string $status = 'planned' ): array {
		return array(
			'id'      => $id,
			'date'    => $date,
			'isLocal' => $local,
			'status'  => $status,
		);
	}

	public function test_only_upcoming_visiting_talks_can_take_an_offer_and_only_from_a_publisher(): void {
		$GLOBALS['wpdb'] = new PublicTalkHospitalityWpdb();
		$states          = Public_Talk_Hospitality::states(
			array(
				self::talk( 'visiting', '2030-04-14' ),
				self::talk( 'today', '2030-04-10' ),
				self::talk( 'local', '2030-04-14', true ),
				self::talk( 'cancelled', '2030-04-14', false, 'cancelled' ),
				self::talk( 'past', '2030-04-07' ),
			),
			'participant-a',
			false
		);

		self::assertTrue( $states['visiting']['canOffer'] );
		self::assertTrue( $states['today']['canOffer'] );
		self::assertFalse( $states['local']['canOffer'] );
		self::assertFalse( $states['cancelled']['canOffer'] );
		self::assertFalse( $states['past']['canOffer'] );
		foreach ( $states as $state ) {
			self::assertFalse( $state['arranged'] );
			self::assertFalse( $state['mine'] );
			self::assertArrayNotHasKey( 'hostName', $state );
		}

		// An administrator phone without a linked publisher cannot offer.
		$unlinked = Public_Talk_Hospitality::states( array( self::talk( 'visiting', '2030-04-14' ) ), null, true );
		self::assertFalse( $unlinked['visiting']['canOffer'] );
	}

	/** An event that cancels a weekend meeting, or the whole week as events did before they could choose, leaves nothing to host; nor does a circuit visit, when the circuit overseer speaks. */
	public function test_nobody_can_offer_for_a_weekend_meeting_that_an_event_cancels(): void {
		$event   = array(
			'id'         => 'event-1',
			'type'       => 'other',
			'label'      => 'Hall floor repairs',
			'start_date' => '2030-04-12',
			'end_date'   => '2030-04-13',
		);
		$offered = static function ( array $event ): array {
			\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
			$GLOBALS['wpdb']         = new PublicTalkHospitalityWpdb();
			$GLOBALS['wpdb']->events = array( $event );
			$states                  = Public_Talk_Hospitality::states(
				array( self::talk( 'weekend', '2030-04-14' ), self::talk( 'another-day', '2030-04-13' ), self::talk( 'week-after', '2030-04-21' ) ),
				'participant-a',
				false
			);
			return array_map( static fn( array $state ): bool => $state['canOffer'], $states );
		};
		$cancelled = array( 'weekend' => false, 'another-day' => true, 'week-after' => true );
		$all       = array( 'weekend' => true ) + $cancelled;
		self::assertSame( $cancelled, $offered( $event + array( 'cancels_midweek' => '0', 'cancels_weekend' => '1' ) ) );
		self::assertSame( $cancelled, $offered( array( 'type' => 'assembly' ) + $event ) );
		self::assertSame( $all, $offered( $event + array( 'cancels_midweek' => '1', 'cancels_weekend' => '0' ) ) );
		self::assertSame( $cancelled, $offered( array( 'type' => 'circuit-visit' ) + $event ) );
		\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();

		// An offer and a coordinator's choice both ask before they save a host.
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talk_Hospitality.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads this plugin's own file.
		self::assertStringContainsString( "self::assert_talk_held( \$talk_id, \$projection['date'] );", $source );
		self::assertStringContainsString( "self::assert_talk_held( \$talk_id, (string) \$talk['date'] );", $source );
	}

	public function test_the_first_offer_shows_as_arranged_and_only_managers_see_who(): void {
		$GLOBALS['wpdb'] = new PublicTalkHospitalityWpdb(
			array(
				array(
					'talk_id'        => 'visiting',
					'participant_id' => 'participant-a',
					'first_name'     => 'Ada',
					'last_name'      => 'Host',
				),
			)
		);
		$talks = array( self::talk( 'visiting', '2030-04-14' ), self::talk( 'other', '2030-04-21' ) );

		$host = Public_Talk_Hospitality::states( $talks, 'participant-a', false );
		self::assertSame( array( 'canOffer' => true, 'arranged' => true, 'mine' => true ), $host['visiting'] );

		$someone_else = Public_Talk_Hospitality::states( $talks, 'participant-b', false );
		self::assertSame( array( 'canOffer' => true, 'arranged' => true, 'mine' => false ), $someone_else['visiting'] );
		self::assertSame( array( 'canOffer' => true, 'arranged' => false, 'mine' => false ), $someone_else['other'] );
		self::assertStringNotContainsString( 'Ada', wp_json_encode( $someone_else ) );

		$manager = Public_Talk_Hospitality::states( $talks, null, true );
		self::assertSame( 'Ada Host', $manager['visiting']['hostName'] );
		self::assertNull( $manager['other']['hostName'] );

		self::assertSame(
			array(
				'visiting' => array(
					'participantId' => 'participant-a',
					'name'          => 'Ada Host',
				),
			),
			Public_Talk_Hospitality::hosts_by_talk( array( 'visiting', 'other' ) )
		);
	}

	/**
	 * Each device's view of the same talks matches the fixture the Android
	 * app and the web app are tested with: only a manager gets hostName,
	 * null until someone offers.
	 */
	public function test_every_view_of_hospitality_matches_the_shared_contract_fixture(): void {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-public-talk-hospitality-v1.json' ),
			true,
			32,
			JSON_THROW_ON_ERROR
		);
		self::assertSame( substr( (string) $GLOBALS['clm_test_now'], 0, 10 ), $fixture['today'] );
		$GLOBALS['wpdb'] = new PublicTalkHospitalityWpdb( $fixture['hosts'] );
		foreach ( $fixture['views'] as $view => $expected ) {
			self::assertSame(
				$expected['states'],
				Public_Talk_Hospitality::states( $fixture['talks'], $expected['participantId'], $expected['manager'] ),
				$view
			);
			foreach ( $expected['states'] as $state ) {
				self::assertSame( $expected['manager'], array_key_exists( 'hostName', $state ), $view . ': only managers see who hosts.' );
			}
		}
	}

	/**
	 * A talk that names groups lets only their publishers offer; inactive
	 * groups don't count, and an offer made before stays. Every device's view
	 * matches the fixture the Android app and the web apps are tested with.
	 */
	public function test_every_view_of_hospitality_groups_matches_the_shared_contract_fixture(): void {
		$fixture = self::groups_fixture();
		self::assertSame( substr( (string) $GLOBALS['clm_test_now'], 0, 10 ), $fixture['today'] );
		$GLOBALS['wpdb'] = new PublicTalkHospitalityWpdb( $fixture['hosts'], $fixture['talks'], $fixture['groups'], $fixture['participants'] );
		foreach ( $fixture['views'] as $view => $expected ) {
			self::assertSame(
				$expected['states'],
				Public_Talk_Hospitality::states( $fixture['talks'], $expected['participantId'], $expected['manager'] ),
				$view
			);
		}
	}

	public function test_a_local_talk_names_no_groups_and_a_talk_without_groups_reads_no_publisher(): void {
		$fixture = self::groups_fixture();
		$talks   = array(
			self::talk( 'local-with-groups', '2030-04-14', true ) + array( 'hospitality_group_ids' => '2' ),
			self::talk( 'visiting', '2030-04-21' ) + array( 'hospitality_group_ids' => '' ),
		);
		$wpdb            = new PublicTalkHospitalityWpdb( array(), $talks, $fixture['groups'], $fixture['participants'] );
		$GLOBALS['wpdb'] = $wpdb;
		$states          = Public_Talk_Hospitality::states( $talks, 'participant-ben', true );
		self::assertSame( array( 'canOffer' => false, 'arranged' => false, 'mine' => false, 'hostName' => null ), $states['local-with-groups'] );
		self::assertSame( array( 'canOffer' => true, 'arranged' => false, 'mine' => false, 'hostName' => null ), $states['visiting'] );

		// Where no talk names a group, the viewer's group isn't read at all.
		$wpdb            = new PublicTalkHospitalityWpdb( array(), array( $talks[1] ), $fixture['groups'], $fixture['participants'] );
		$GLOBALS['wpdb'] = $wpdb;
		Public_Talk_Hospitality::states( array( $talks[1] ), 'participant-ben', false );
		foreach ( $wpdb->queries as $query ) {
			self::assertStringNotContainsString( 'SELECT group_id FROM', $query );
			self::assertStringNotContainsString( 'wp_clm_groups', $query );
		}
	}

	public function test_a_publisher_of_another_group_is_told_which_groups_may_offer(): void {
		$messages = self::groups_fixture()['errors']['notInTheGroups'];
		$message  = new ReflectionMethod( Public_Talk_Hospitality::class, 'groups_only_message' );
		$group    = static fn( int $id, string $label ): array => array( 'id' => $id, 'label' => $label );
		self::assertSame( $messages['message'], $message->invoke( null, array( $group( 2, 'Group 2' ) ) ) );
		self::assertSame( $messages['twoGroupsMessage'], $message->invoke( null, array( $group( 1, 'Group 1' ), $group( 2, 'Group 2' ) ) ) );
		self::assertSame(
			$messages['threeGroupsMessage'],
			$message->invoke( null, array( $group( 1, 'Group 1' ), $group( 2, 'Group 2' ), $group( 4, 'Group 4' ) ) )
		);
		// offer() refuses with that message under the talk's row lock (against
		// the real database in bin/wp-smoke-test.php).
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talk_Hospitality.php' );
		self::assertStringContainsString( "'SELECT id, date, kind, status, is_local, hospitality_group_ids, draft_roles FROM %i WHERE id = %s FOR UPDATE'", $source );
		// The REST layer sends the code with the clm_ prefix.
		self::assertSame( 'clm_hospitality_group_only', $messages['code'] );
		self::assertStringContainsString( "throw new Domain_Error( self::groups_only_message( \$chosen ), 403, 'hospitality_group_only' );", $source );
	}

	/** @return array<string,mixed> */
	private static function groups_fixture(): array {
		return json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json' ),
			true,
			32,
			JSON_THROW_ON_ERROR
		);
	}

	public function test_no_talks_need_no_query(): void {
		$wpdb            = new PublicTalkHospitalityWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		self::assertSame( array(), Public_Talk_Hospitality::states( array(), 'participant-a', true ) );
		self::assertSame( array(), $wpdb->queries );
	}

	public function test_everyone_sees_the_next_talk_that_is_still_to_come(): void {
		$next  = new ReflectionMethod( Mobile::class, 'next_public_talk' );
		$state = array( 'canOffer' => true, 'arranged' => false, 'mine' => false );
		$talk  = static fn( string $id, string $date, string $status = 'planned' ): array => array(
			'id'                    => $id,
			'date'                  => $date,
			'talkNumber'            => null,
			'title'                 => '',
			'speakerName'           => 'Vic Visitor',
			'isLocal'               => false,
			'speakerParticipantId'  => null,
			'chairmanName'          => 'Private Chairman',
			'status'                => $status,
			'rowVersion'            => 1,
			'hospitality'           => $state,
		);

		$picked = $next->invoke(
			null,
			array( $talk( 'past', '2030-04-07' ), $talk( 'cancelled', '2030-04-14', 'cancelled' ), $talk( 'next', '2030-04-21' ), $talk( 'later', '2030-04-28' ) ),
			'2030-04-10'
		);
		self::assertSame(
			array(
				'id'          => 'next',
				'date'        => '2030-04-21',
				'talkNumber'  => null,
				'title'       => '',
				'speakerName' => 'Vic Visitor',
				'isLocal'     => false,
				'hospitality' => $state,
			),
			$picked
		);
		self::assertSame( 'today', $next->invoke( null, array( $talk( 'today', '2030-04-10' ) ), '2030-04-10' )['id'] );
		self::assertNull( $next->invoke( null, array( $talk( 'past', '2030-04-07' ) ), '2030-04-10' ) );
	}

	public function test_an_offer_change_is_exactly_one_boolean(): void {
		foreach (
			array(
				'no field'      => array(),
				'extra field'   => array( 'offer' => true, 'note' => 'coffee' ),
				'not a boolean' => array( 'offer' => 'yes' ),
				'a number'      => array( 'offer' => 1 ),
			) as $case => $input
		) {
			try {
				Mobile::public_talk_hospitality( 'talk-1', $input );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status(), $case );
			}
		}
	}

	public function test_the_hospitality_route_reuses_the_assignments_scope(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		self::assertMatchesRegularExpression(
			"#'/public-talks/\\(\\?P<id>\\[A-Za-z0-9_-\\]\\{1,64\\}\\)/hospitality',\\s*'POST',\\s*'assignments:self',#",
			$routes
		);
		self::assertStringContainsString( "Controller::body( \$request, array( 'offer' ), 1024 )", $routes );
	}

	public function test_offers_are_released_with_their_talk_speaker_and_publisher(): void {
		$talks = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talks.php' );
		self::assertStringContainsString( "if ( \$cancelled_now || \$transition['speaker_identity_changed'] ) {\n\t\t\t\t\t\t\t\t\t\tPublic_Talk_Hospitality::release_for_talk( \$id );", $talks );
		self::assertStringContainsString( "Public_Talk_Hospitality::release_for_talk( \$talk_id );\n\t\tDb::assert_write( \$wpdb->delete( Tables::name( 'public_talks' )", $talks );
		$participants = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Participants.php' );
		self::assertStringContainsString( 'Public_Talk_Hospitality::delete_for_participant( $id );', $participants );
	}
}
