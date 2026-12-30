<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

/** Answers the groups query, and records the talk updates a group combination makes. */
final class PublicTalkHospitalityGroupsWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();

	/**
	 * @param list<array<string,mixed>> $groups groups rows in display order.
	 * @param list<array<string,mixed>> $talks  public_talks rows a combination finds.
	 */
	public function __construct( private array $groups = array(), private array $talks = array() ) {}

	public function prepare( string $query, mixed ...$args ): string {
		return vsprintf( str_replace( array( '%i', '%s', '%d' ), array( '%s', "'%s'", '%d' ), $query ), $args );
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $output ): array {
		$this->queries[] = $query;
		if ( str_contains( $query, 'wp_clm_groups' ) ) {
			return $this->groups;
		}
		if ( str_contains( $query, 'wp_clm_public_talks' ) && str_contains( $query, 'FIND_IN_SET' ) ) {
			return $this->talks;
		}
		throw new LogicException( 'Unexpected query: ' . $query );
	}

	/**
	 * @param array<string,mixed> $data  Values.
	 * @param array<string,mixed> $where Row.
	 */
	public function update( string $table, array $data, array $where ): int {
		$this->updates[] = array(
			'data'  => $data,
			'where' => $where,
		);
		return 1;
	}
}

/**
 * Hospitality limited to groups (since plugin 0.1.192), on the server: what a
 * talk stores, what editors are sent and may send, and what a group
 * combination does. Who may offer is in PublicTalkHospitalityTest.
 */
final class PublicTalkHospitalityGroupsTest extends TestCase {
	private mixed $originalWpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
	}

	/** @return array<string,mixed> */
	private static function fixture(): array {
		return json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json' ),
			true,
			32,
			JSON_THROW_ON_ERROR
		);
	}

	public function test_a_talk_stores_ascending_group_ids_and_skips_anything_else(): void {
		self::assertSame( array(), Public_Talks::stored_hospitality_group_ids( '' ) );
		self::assertSame( array( 3, 7, 12 ), Public_Talks::stored_hospitality_group_ids( '7,3,3,x,0,070,70000,,12' ) );
		foreach ( self::fixture()['talks'] as $talk ) {
			self::assertSame(
				self::fixture()['editor']['talks'][ $talk['id'] ]['hospitalityGroupIds'],
				Public_Talks::stored_hospitality_group_ids( $talk['hospitality_group_ids'] ),
				$talk['id']
			);
		}
	}

	public function test_a_talk_names_active_groups_only_each_once_and_at_most_forty(): void {
		$fixture         = self::fixture();
		$GLOBALS['wpdb'] = new PublicTalkHospitalityGroupsWpdb( $fixture['groups'] );
		$value           = new ReflectionMethod( Public_Talks::class, 'hospitality_groups_value' );

		self::assertSame( '', $value->invoke( null, null ) );
		self::assertSame( '', $value->invoke( null, array() ) );
		self::assertSame( '1,2', $value->invoke( null, array( 2, 1, 2 ) ) );

		foreach (
			array(
				'an inactive group' => array( 3 ),
				'a missing group'   => array( 9 ),
				'a string'          => array( '2' ),
				'zero'              => array( 0 ),
				'too large'         => array( 70000 ),
				'not a list'        => array( 'first' => 2 ),
				'a number'          => 2,
				'forty-one groups'  => range( 1, 41 ),
			) as $case => $input
		) {
			try {
				$value->invoke( null, $input );
				self::fail( "$case must be refused." );
			} catch ( Domain_Error $error ) {
				self::assertSame( $fixture['errors']['inactiveGroup']['status'], $error->status(), $case );
				// The REST layer sends Domain_Error codes with the clm_ prefix.
				self::assertSame( $fixture['errors']['inactiveGroup']['code'], 'clm_' . $error->error_code(), $case );
			}
		}
		self::assertSame( 40, Public_Talks::MAX_HOSPITALITY_GROUPS );
		// Forty five-digit ids and their commas fit the column.
		self::assertLessThanOrEqual( 255, strlen( implode( ',', array_fill( 0, Public_Talks::MAX_HOSPITALITY_GROUPS, '65535' ) ) ) );
		$installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		self::assertStringContainsString( "hospitality_group_ids varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',", $installer );
	}

	public function test_only_an_editor_gets_the_stored_groups_with_each_talk(): void {
		$row = array(
			'id'                               => 'talk-two-groups',
			'date'                             => '2030-05-05',
			'talk_number'                      => 12,
			'title'                            => 'A talk',
			'is_local'                         => 0,
			'speaker_name'                     => 'Vic Visitor',
			'speaker_congregation'             => 'Hollybank',
			'speaker_email'                    => '',
			'media_notes'                      => '',
			'notes'                            => '',
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
			'song_number'                      => null,
			'has_media'                        => 0,
			'hospitality'                      => 0,
			'hospitality_group_ids'            => '1,2,3',
			'status'                           => 'planned',
			'row_version'                      => 2,
		);
		self::assertSame(
			self::fixture()['editor']['talks']['talk-two-groups']['hospitalityGroupIds'],
			Public_Talks::mobile_projection( $row, true )['hospitalityGroupIds']
		);
		self::assertArrayNotHasKey( 'hospitalityGroupIds', Public_Talks::mobile_projection( $row ) );
		unset( $row['hospitality_group_ids'] );
		self::assertSame( array(), Public_Talks::mobile_projection( $row, true )['hospitalityGroupIds'] );
	}

	public function test_a_phone_edit_sets_the_groups_only_when_it_sends_them(): void {
		$translate = new ReflectionMethod( Mobile::class, 'public_talk_detail_update' );
		$planned   = array( 'status' => 'planned' );
		$input     = array(
			'talkNumber'      => null,
			'title'           => 'A talk',
			'songNumber'      => null,
			'speaker'         => null,
			'hasMedia'        => false,
			'speakerStays'    => false,
			'expectedVersion' => 2,
		);
		// An app older than 0.37.0 doesn't send them: they stay as they are.
		self::assertArrayNotHasKey( 'hospitalityGroupIds', $translate->invoke( null, $planned, $input ) );
		self::assertArrayNotHasKey( 'hospitalityGroupIds', $translate->invoke( null, $planned, $input + array( 'hospitalityGroupIds' => null ) ) );
		self::assertSame( array( 2 ), $translate->invoke( null, $planned, $input + array( 'hospitalityGroupIds' => array( 2 ) ) )['hospitalityGroupIds'] );
		// An empty list lets anyone offer again.
		self::assertSame( array(), $translate->invoke( null, $planned, $input + array( 'hospitalityGroupIds' => array() ) )['hospitalityGroupIds'] );
	}

	public function test_a_new_visiting_talk_from_a_phone_may_name_groups_and_a_local_one_names_none(): void {
		$translate = new ReflectionMethod( Mobile::class, 'public_talk_create_input' );
		$local     = array(
			'date'                 => '2999-01-03',
			'talkNumber'           => null,
			'title'                => '',
			'songNumber'           => null,
			'speakerParticipantId' => 'p-elder',
			'speaker'              => null,
			'hasMedia'             => false,
			'speakerStays'         => false,
		);
		$visiting  = array_merge(
			$local,
			array(
				'speakerParticipantId' => null,
				'speaker'              => array(
					'name'         => 'Vic Visitor',
					'congregation' => 'Hollybank',
				),
			)
		);
		self::assertSame( array( 1, 2 ), $translate->invoke( null, $visiting + array( 'hospitalityGroupIds' => array( 1, 2 ) ) )['hospitalityGroupIds'] );
		self::assertArrayNotHasKey( 'hospitalityGroupIds', $translate->invoke( null, $visiting ) );
		self::assertArrayNotHasKey( 'hospitalityGroupIds', $translate->invoke( null, $local + array( 'hospitalityGroupIds' => array( 1 ) ) ) );
		self::assertContains( 'hospitalityGroupIds', Mobile::PUBLIC_TALK_CREATE_KEYS );
	}

	public function test_combining_groups_moves_the_talks_that_named_the_old_one(): void {
		$wpdb            = new PublicTalkHospitalityGroupsWpdb(
			array(),
			array(
				array( 'id' => 'talk-both', 'hospitality_group_ids' => '2,5', 'row_version' => '3' ),
				array( 'id' => 'talk-old-and-another', 'hospitality_group_ids' => '5,9', 'row_version' => '1' ),
			)
		);
		$GLOBALS['wpdb'] = $wpdb;

		self::assertSame( 2, Public_Talks::reassign_hospitality_groups_for_combine( 5, 2 ) );
		self::assertSame( array( 'id' => 'talk-both' ), $wpdb->updates[0]['where'] );
		self::assertSame( '2', $wpdb->updates[0]['data']['hospitality_group_ids'] );
		self::assertSame( 4, $wpdb->updates[0]['data']['row_version'] );
		self::assertSame( '2,9', $wpdb->updates[1]['data']['hospitality_group_ids'] );
		self::assertSame( 2, $wpdb->updates[1]['data']['row_version'] );
		self::assertStringContainsString( "FIND_IN_SET('5', hospitality_group_ids) > 0", $wpdb->queries[0] );
		self::assertStringContainsString( 'FOR UPDATE', $wpdb->queries[0] );

		$groups = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Groups.php' );
		self::assertStringContainsString( "\$summary['publicTalkHospitality'] = Public_Talks::reassign_hospitality_groups_for_combine( \$source_id, \$target_id );", $groups );
	}

	public function test_editors_get_the_choices_and_a_local_talk_keeps_no_groups(): void {
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( "if ( \$can_manage_public_talks ) {\n\t\t\t\$schedule['hospitalityGroupChoices'] = Groups::labels_and_choices()['choices'];", $mobile );
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "'hospitality', 'hospitalityGroupIds', 'status'", $routes );
		$talks = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talks.php' );
		// WordPress's talk dialog gets the same choices with its candidates.
		self::assertStringContainsString( "\$out['hospitalityGroups'] = Groups::labels_and_choices()['choices'];", $talks );
		// A talk that is or becomes local names none.
		self::assertStringContainsString( "if ( 1 === (int) \$data['is_local'] ) {\n\t\t\t\t\t\t\t\$data['hospitality_group_ids'] = '';", $talks );
		self::assertStringContainsString( "\$prospective['hospitality_group_ids'] = '';\n\t\t\t\t\t\t\t\t\t\t\$data['hospitality_group_ids']        = '';", $talks );
	}
}
