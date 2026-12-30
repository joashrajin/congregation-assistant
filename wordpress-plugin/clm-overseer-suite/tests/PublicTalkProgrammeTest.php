<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Public_Talk_Autofill;
use CLM\OverseerSuite\Domain\Public_Talk_Away;
use CLM\OverseerSuite\Domain\Public_Talk_Import;
use CLM\OverseerSuite\Domain\Public_Talk_Outline_Seed;
use CLM\OverseerSuite\Domain\Public_Talk_Outlines;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Mobile;
use PHPUnit\Framework\TestCase;

/** In-memory tables for the away-talk and import write paths. */
final class PublicTalkProgrammeWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<string,array<string,array<string,mixed>>> Table to rows by id. */
	public array $tables = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<mixed> */
	private array $lastArgs = array();

	/** @param list<array<string,mixed>> $participants */
	public function __construct( array $participants ) {
		foreach ( $participants as $participant ) {
			$this->tables['wp_clm_participants'][ (string) $participant['id'] ] = $participant;
		}
	}

	public function prepare( string $query, mixed ...$args ): string {
		while ( str_contains( $query, '%i' ) && array() !== $args ) {
			$query = preg_replace( '/%i/', (string) array_shift( $args ), $query, 1 ) ?? $query;
		}
		$this->lastArgs = $args;
		return $query;
	}

	public function query( string $query ): int|false {
		$this->queries[] = $query;
		return 1;
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( str_contains( $query, 'SELECT DATABASE()' ) ) {
			return 'clm_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		return null;
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		$this->queries[] = $query;
		return str_contains( $query, 'wp_clm_groups' ) || str_contains( $query, 'wp_clm_overseer_groups' ) ? array( 1 ) : array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->queries[] = $query;
		$rows            = $this->tables[ $this->table( $query ) ] ?? array();
		if ( 'wp_clm_public_talks' === $this->table( $query ) && str_contains( $query, "status <> 'cancelled'" ) ) {
			// The away-talk clash check: a local duty for the brother on that date.
			$date        = (string) ( $this->lastArgs[0] ?? '' );
			$participant = (string) ( $this->lastArgs[1] ?? '' );
			foreach ( $rows as $row ) {
				// Read only when the query joins the hosts of visiting talks.
				$host = str_contains( $query, 'wp_clm_public_talk_hosts host ON host.talk_id = talk.id AND talk.is_local = 0' ) && 0 === (int) $row['is_local']
					? ( $this->tables['wp_clm_public_talk_hosts'][ (string) $row['id'] ]['participant_id'] ?? null )
					: null;
				if ( $date === $row['date'] && 'cancelled' !== $row['status']
					&& ( ( 1 === (int) $row['is_local'] && $participant === $row['speaker_participant_id'] )
						|| $participant === $row['chairman_participant_id']
						|| $participant === $row['watchtower_reader_participant_id']
						|| $participant === $host ) ) {
					return $row + array( 'host_participant_id' => $host );
				}
			}
			return null;
		}
		foreach ( $this->lastArgs as $arg ) {
			if ( is_string( $arg ) && isset( $rows[ $arg ] ) ) {
				$row         = $rows[ $arg ];
				$participant = $this->tables['wp_clm_participants'][ (string) ( $row['participant_id'] ?? '' ) ] ?? array();
				return $row + array(
					'first_name' => $participant['first_name'] ?? '',
					'last_name'  => $participant['last_name'] ?? '',
				);
			}
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		$this->queries[] = $query;
		$table           = $this->table( $query );
		if ( 'wp_clm_public_talks' === $table && str_contains( $query, 'wp_clm_public_talk_hosts' ) ) {
			// The import's look at the talks already saved, each with its host.
			return array_map(
				fn( array $row ): array => $row + array( 'host_participant_id' => $this->tables['wp_clm_public_talk_hosts'][ (string) $row['id'] ]['participant_id'] ?? null ),
				array_values( $this->tables[ $table ] ?? array() )
			);
		}
		if ( 'wp_clm_public_talks' === $table && str_contains( $query, 'linked_speaker_first_name' ) ) {
			$rows = array();
			foreach ( $this->tables['wp_clm_public_talks'] ?? array() as $row ) {
				// As the database: a cancelled talk is left out only when the query says so.
				if ( str_contains( $query, "t.status <> 'cancelled'" ) && 'cancelled' === $row['status'] ) {
					continue;
				}
				$speaker = $this->tables['wp_clm_participants'][ (string) ( $row['speaker_participant_id'] ?? '' ) ] ?? array();
				$rows[]  = $row + array(
					'linked_speaker_first_name' => $speaker['first_name'] ?? null,
					'linked_speaker_last_name'  => $speaker['last_name'] ?? null,
				);
			}
			usort(
				$rows,
				static fn( array $left, array $right ): int => array( (string) ( $right['date'] ?? '' ), (string) ( $right['id'] ?? '' ) ) <=> array( (string) ( $left['date'] ?? '' ), (string) ( $left['id'] ?? '' ) )
			);
			return $rows;
		}
		if ( 'wp_clm_public_talks' === $table && str_contains( $query, 'assignment_source, assignment_locked' ) ) {
			// Auto-fill's look at the talks.
			return array_map( static fn( array $row ): array => $row + array( 'chairman_participant_id' => null, 'watchtower_reader_participant_id' => null ), array_values( $this->tables[ $table ] ?? array() ) );
		}
		if ( 'wp_clm_congregation_events' === $table ) {
			return array_values( $this->tables[ $table ] ?? array() );
		}
		if ( 'wp_clm_public_talk_outlines' === $table ) {
			$rows = array_values( $this->tables['wp_clm_public_talk_outlines'] ?? array() );
			usort(
				$rows,
				static fn( array $left, array $right ): int => array( (int) ( $left['outline_number'] ?? 0 ), (string) ( $left['id'] ?? '' ) ) <=> array( (int) ( $right['outline_number'] ?? 0 ), (string) ( $right['id'] ?? '' ) )
			);
			return $rows;
		}
		if ( 'wp_clm_public_talk_speaker_outlines' === $table ) {
			$rows = array();
			foreach ( $this->tables['wp_clm_public_talk_speaker_outlines'] ?? array() as $row ) {
				if ( array() === $this->lastArgs || in_array( (string) ( $row['participant_id'] ?? '' ), $this->lastArgs, true ) ) {
					$rows[] = array(
						'owner_id'   => (string) ( $row['participant_id'] ?? '' ),
						'outline_id' => (string) ( $row['outline_id'] ?? '' ),
					);
				}
			}
			return $rows;
		}
		if ( 'wp_clm_participants' === $table ) {
			return array_values( $this->tables['wp_clm_participants'] );
		}
		if ( 'wp_clm_public_talk_away' === $table && str_contains( $query, 'participant_id = ' ) ) {
			$participant = (string) ( $this->lastArgs[0] ?? '' );
			$from        = (string) ( $this->lastArgs[1] ?? '' );
			$to          = (string) ( $this->lastArgs[2] ?? '' );
			$rows        = array_values(
				array_filter(
					$this->tables['wp_clm_public_talk_away'] ?? array(),
					static fn( array $row ): bool => (string) ( $row['participant_id'] ?? '' ) === $participant
						&& (string) ( $row['date'] ?? '' ) >= $from
						&& (string) ( $row['date'] ?? '' ) <= $to
				)
			);
			usort(
				$rows,
				static fn( array $left, array $right ): int => array( $left['date'], $left['id'] ) <=> array( $right['date'], $right['id'] )
			);
			return $rows;
		}
		if ( 'wp_clm_public_talk_away' === $table && str_contains( $query, 'away.date >= ' ) ) {
			$from = (string) ( $this->lastArgs[0] ?? '' );
			$to   = (string) ( $this->lastArgs[1] ?? '' );
			$rows = array();
			foreach ( $this->tables['wp_clm_public_talk_away'] ?? array() as $row ) {
				if ( (string) ( $row['date'] ?? '' ) < $from || (string) ( $row['date'] ?? '' ) > $to ) {
					continue;
				}
				$p      = $this->tables['wp_clm_participants'][ (string) ( $row['participant_id'] ?? '' ) ] ?? array();
				$rows[] = $row + array(
					'first_name' => $p['first_name'] ?? '',
					'last_name'  => $p['last_name'] ?? '',
				);
			}
			usort(
				$rows,
				static fn( array $left, array $right ): int => array( $left['date'], $left['last_name'], $left['id'] ) <=> array( $right['date'], $right['last_name'], $right['id'] )
			);
			return $rows;
		}
		return array();
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, array $format = array() ): int|false {
		unset( $format );
		$this->inserts[] = compact( 'table', 'data' );
		if ( 'wp_clm_public_talks' === $table ) {
			// Column defaults the schema fills in.
			$data += array(
				'song_number'  => null,
				'has_media'    => 0,
				'hospitality'  => 0,
				'reminded7_at' => null,
				'reminded1_at' => null,
				'row_version'  => 1,
			);
		}
		if ( isset( $data['id'] ) ) {
			$this->tables[ $table ][ (string) $data['id'] ] = $data;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ): int|false {
		unset( $format, $where_format );
		$id = (string) ( $where['id'] ?? '' );
		if ( isset( $this->tables[ $table ][ $id ] ) ) {
			$this->tables[ $table ][ $id ] = array_merge( $this->tables[ $table ][ $id ], $data );
		}
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete( string $table, array $where, array $where_format = array() ): int|false {
		unset( $where_format );
		unset( $this->tables[ $table ][ (string) ( $where['id'] ?? '' ) ] );
		return 1;
	}

	/** @return list<array<string,mixed>> */
	public function inserted( string $table ): array {
		return array_values(
			array_map(
				static fn( array $insert ): array => $insert['data'],
				array_filter( $this->inserts, static fn( array $insert ): bool => $table === $insert['table'] )
			)
		);
	}

	private function table( string $query ): string {
		return 1 === preg_match( '/FROM\s+(wp_clm_[a-z_]+)/', $query, $match ) ? $match[1] : '';
	}
}

final class PublicTalkProgrammeTest extends TestCase {
	private mixed $originalWpdb;
	private int $originalCurrentUserId;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private string $originalNow;

	protected function setUp(): void {
		$this->originalWpdb          = $GLOBALS['wpdb'];
		$this->originalCurrentUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalUsers         = (array) $GLOBALS['clm_test_users'];
		$this->originalNow           = (string) $GLOBALS['clm_test_now'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = $this->originalCurrentUserId;
		$GLOBALS['clm_test_users']           = $this->originalUsers;
		$GLOBALS['clm_test_now']             = $this->originalNow;
	}

	public function test_an_away_edit_that_keeps_the_brother_and_date_is_not_rechecked(): void {
		// Ada stopped serving as an elder after the away talk was planned.
		$wpdb = $this->programmeDatabase( array( $this->brother( 'ada', 'Ada', 'Elder', array( 'is_elder' => 0 ) ) ) );
		$wpdb->tables['wp_clm_public_talk_away']['away-1'] = $this->awayRow( 'away-1', 'ada', '2030-01-20' );

		$saved = Public_Talk_Away::update(
			'away-1',
			array(
				'date'            => '2030-01-20',
				'participantId'   => 'ada',
				'destination'     => 'Riverside',
				'expectedVersion' => 1,
			)
		);
		self::assertSame( 'Riverside', $saved['destination'] );
		self::assertSame( 2, $saved['rowVersion'] );

		try {
			Public_Talk_Away::update(
				'away-1',
				array(
					'date'          => '2030-01-27',
					'participantId' => 'ada',
				)
			);
			self::fail( 'A new date must check that the brother may still give the talk.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'speaker_not_eligible', $error->error_code() );
		}
		self::assertSame( '2030-01-20', $wpdb->tables['wp_clm_public_talk_away']['away-1']['date'] );
	}

	public function test_an_away_talk_names_the_local_duty_it_clashes_with(): void {
		$wpdb  = $this->programmeDatabase( array( $this->brother( 'ada', 'Ada', 'Elder' ) ) );
		$away  = array(
			'date'          => '2030-01-20',
			'participantId' => 'ada',
			'destination'   => 'Riverside',
		);
		$duties = array(
			'This brother is the Watchtower reader on that date. Choose another reader first' => array(
				'speaker_participant_id'           => 'sam',
				'watchtower_reader_participant_id' => 'ada',
			),
			'This brother is the weekend chairman on that date. Choose another chairman first' => array(
				'chairman_participant_id' => 'ada',
			),
			'This brother is giving the local public talk on that date. Choose another speaker first' => array(
				'speaker_participant_id' => 'ada',
			),
		);
		foreach ( $duties as $expected => $duty ) {
			$wpdb->tables['wp_clm_public_talks'] = array( 'talk-1' => $this->localTalk( $duty ) );
			try {
				Public_Talk_Away::create( $away );
				self::fail( 'An away talk must not clash with a local duty that day.' );
			} catch ( Domain_Error $error ) {
				// The code the Android app shows in WordPress's words; it showed
				// "The schedule changed" for the old away_talk_conflict code.
				self::assertSame( 'talk_assignment_conflict', $error->error_code() );
				self::assertSame( 409, $error->status() );
				self::assertStringStartsWith( $expected, $error->getMessage() );
			}
		}
		self::assertSame( array(), $wpdb->inserted( 'wp_clm_public_talk_away' ) );

		// A cancelled local talk, or a visiting speaker's talk, holds no duty for him.
		$wpdb->tables['wp_clm_public_talks'] = array(
			'talk-1' => $this->localTalk(
				array(
					'status'                           => 'cancelled',
					'watchtower_reader_participant_id' => 'ada',
				)
			),
		);
		self::assertSame( 'Riverside', Public_Talk_Away::create( $away )['destination'] );
		$wpdb->tables['wp_clm_public_talks'] = array(
			'talk-1' => $this->localTalk(
				array(
					'is_local'               => 0,
					'speaker_participant_id' => 'ada',
				)
			),
		);
		self::assertSame( 'Riverside', Public_Talk_Away::create( $away )['destination'] );
		self::assertCount( 2, $wpdb->inserted( 'wp_clm_public_talk_away' ) );
	}

	public function test_an_away_talk_is_refused_while_the_brother_hosts_the_visiting_speaker_that_day(): void {
		$wpdb                                     = $this->programmeDatabase( array( $this->brother( 'ada', 'Ada', 'Elder' ) ) );
		$visiting                                 = $this->localTalk( array( 'is_local' => 0 ) );
		$wpdb->tables['wp_clm_public_talks']      = array( 'talk-1' => $visiting );
		$wpdb->tables['wp_clm_public_talk_hosts'] = array( 'talk-1' => array( 'talk_id' => 'talk-1', 'participant_id' => 'ada' ) );
		$wpdb->tables['wp_clm_public_talk_away']  = array( 'away-1' => $this->awayRow( 'away-1', 'ada', '2030-01-27' ) );
		$away                                     = array(
			'date'          => '2030-01-20',
			'participantId' => 'ada',
			'destination'   => 'Riverside',
		);
		// A new away talk, and one moved to that day.
		foreach ( array(
			static fn() => Public_Talk_Away::create( $away ),
			static fn() => Public_Talk_Away::update( 'away-1', $away ),
		) as $save ) {
			try {
				$save();
				self::fail( 'An away talk must not clash with hosting a visiting speaker that day.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( array( 409, 'talk_assignment_conflict' ), array( $error->status(), $error->error_code() ) );
				self::assertSame( 'This brother is hosting the visiting speaker on that date. Choose another host first, then save the away talk.', $error->getMessage() );
			}
		}
		self::assertSame( array(), $wpdb->inserted( 'wp_clm_public_talk_away' ) );
		self::assertSame( '2030-01-27', $wpdb->tables['wp_clm_public_talk_away']['away-1']['date'] );

		// Another host, another day or a cancelled talk is no clash.
		$wpdb->tables['wp_clm_public_talk_hosts']['talk-1']['participant_id'] = 'ben';
		self::assertSame( 'Riverside', Public_Talk_Away::create( $away )['destination'] );
		$wpdb->tables['wp_clm_public_talk_hosts']['talk-1']['participant_id'] = 'ada';
		self::assertSame( 'Riverside', Public_Talk_Away::create( array( 'date' => '2030-02-03' ) + $away )['destination'] );
		$wpdb->tables['wp_clm_public_talks']['talk-1'] = array( 'status' => 'cancelled' ) + $visiting;
		self::assertSame( 'Riverside', Public_Talk_Away::create( $away )['destination'] );
	}

	public function test_import_preview_shows_an_away_talk_for_a_brother_who_hosts_that_day(): void {
		$wpdb                                     = $this->programmeDatabase( array( $this->brother( 'ada', 'Ada', 'Elder' ) ) );
		$wpdb->tables['wp_clm_public_talks']      = array( 'talk-1' => $this->localTalk( array( 'is_local' => 0 ) ) );
		$wpdb->tables['wp_clm_public_talk_hosts'] = array( 'talk-1' => array( 'talk_id' => 'talk-1', 'participant_id' => 'ada' ) );

		$result = Public_Talk_Import::handle(
			array(
				'mode' => 'preview',
				'csv'  => "type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader\n"
					. "away,2030-01-20,Ada Elder,,,Away talk,Riverside,,,\n"
					. 'away,2030-01-27,Ada Elder,,,Away talk,Riverside,,,',
			)
		);

		self::assertSame( array( 'conflict', 'ready' ), array_column( $result['rows'], 'status' ) );
		self::assertSame( array( 'This brother already has a local public-talk duty on that date.' ), $result['rows'][0]['errors'] );
	}

	public function test_import_creates_a_new_visiting_speaker_once_and_skips_a_row_the_write_path_refuses(): void {
		$wpdb = $this->importDatabase();

		$result = Public_Talk_Import::handle(
			array(
				'mode'           => 'commit',
				'conflictPolicy' => 'skip',
				'csv'            => $this->importCsv(),
			)
		);

		self::assertSame( 2, $result['saved'] );
		self::assertSame( 1, $result['blocked'] );
		self::assertSame( 'ready', $result['rows'][0]['status'] );
		self::assertSame( 'ready', $result['rows'][1]['status'] );
		self::assertSame( 'error', $result['rows'][2]['status'] );
		self::assertStringContainsString( 'not with the congregation on that date', implode( ' ', $result['rows'][2]['errors'] ) );
		$speakers = $wpdb->inserted( 'wp_clm_public_talk_visiting_speakers' );
		self::assertCount( 1, $speakers );
		$talks = $wpdb->inserted( 'wp_clm_public_talks' );
		self::assertCount( 2, $talks );
		self::assertSame( array( (string) $speakers[0]['id'], (string) $speakers[0]['id'] ), array_map( static fn( array $talk ): string => (string) $talk['visiting_speaker_id'], $talks ) );
		self::assertSame( array(), $wpdb->inserted( 'wp_clm_public_talk_away' ) );
	}

	public function test_import_under_reject_refuses_the_file_with_the_line_the_write_path_refused(): void {
		$this->importDatabase();

		try {
			Public_Talk_Import::handle(
				array(
					'mode'           => 'commit',
					'conflictPolicy' => 'reject',
					'csv'            => $this->importCsv(),
				)
			);
			self::fail( 'A refused row must refuse the whole import under reject.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'speaker_not_eligible', $error->error_code() );
			self::assertStringStartsWith( 'Line 4: ', $error->getMessage() );
		}
	}

	public function test_csv_import_preview_flags_a_visiting_talk_chairman_who_is_away(): void {
		$csv  = implode(
			"\n",
			array(
				'type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader',
				'away,2030-02-02,Ada Elder,,,Away talk,Hillside,,,',
				'visiting,2030-02-02,Sam Visitor,Hillside,,Visiting talk,,,Ada Elder,',
				'visiting,2030-02-09,Sam Visitor,Hillside,,Visiting talk,,,,Bea Servant',
			)
		);
		$rows = Public_Talk_Import::annotate(
			Public_Talk_Import::parse( $csv ),
			array(
				'participants' => array(
					'ada elder'   => 'ada',
					'bea servant' => 'bea',
				),
				'roles'        => array(
					'ada' => array( 'speaker', 'chairman' ),
					'bea' => array( 'speaker', 'reader' ),
				),
				'outlines'     => array(),
				'visiting'     => array(),
				'takenDates'   => array(),
				'localDuties'  => array(),
				'awayDuties'   => array( '2030-02-09|bea' => true ),
			)
		);

		self::assertSame( 'ready', $rows[0]['status'] );
		self::assertSame( 'conflict', $rows[1]['status'] );
		self::assertStringContainsString( 'away talk in this file', implode( ' ', $rows[1]['errors'] ) );
		self::assertSame( 'conflict', $rows[2]['status'] );
		self::assertStringContainsString( 'already has an away talk on that date', implode( ' ', $rows[2]['errors'] ) );
	}

	public function test_auto_fill_last_spoke_ignores_talks_after_the_date_being_filled(): void {
		$preview = Public_Talk_Autofill::propose(
			array(
				'today'           => '2030-01-06',
				'dates'           => array( '2030-01-06' ),
				'repeatWeeks'     => 4,
				'replaceUnlocked' => false,
				'talks'           => array(
					// Ada spoke last year; Bea last spoke earlier but is booked far ahead.
					$this->talk( 'ada-past', '2029-12-01', 'ada', 'manual', true ),
					$this->talk( 'bea-past', '2029-11-01', 'bea', 'manual', true ),
					$this->talk( 'bea-future', '2030-03-01', 'bea', 'manual', true ),
				),
				'away'            => array(),
				'speakers'        => array(
					array(
						'id'             => 'ada',
						'name'           => 'Ada Elder',
						'outlineNumbers' => array( 7 ),
						'unavailable'    => array(),
					),
					array(
						'id'             => 'bea',
						'name'           => 'Bea Servant',
						'outlineNumbers' => array( 9 ),
						'unavailable'    => array(),
					),
				),
				'outlines'        => array(
					7 => array(
						'id'    => 'outline-7',
						'title' => 'Outline seven',
					),
					9 => array(
						'id'    => 'outline-9',
						'title' => 'Outline nine',
					),
				),
			)
		);

		self::assertSame( 'bea', $preview['proposals'][0]['participantId'] );
	}

	public function test_official_catalogue_keeps_the_intentional_gaps(): void {
		$official = Public_Talk_Outline_Seed::official();
		$numbers  = array_map( static fn( array $row ): int => $row[0], $official );

		self::assertCount( 190, $official );
		self::assertSame( array( 59, 82, 122, 123 ), array_values( array_diff( range( 1, 194 ), $numbers ) ) );
		self::assertSame( 'How Well Do You Know God?', $official[0][1] );
		self::assertSame( 194, $official[ array_key_last( $official ) ][0] );
	}

	public function test_seed_plan_inserts_once_and_does_not_rewrite_edits(): void {
		$first = Public_Talk_Outline_Seed::plan( array() );
		self::assertCount( 190, $first );
		self::assertNotContains( 59, array_column( $first, 'number' ) );

		$existing = array(
			array(
				'outline_number' => 3,
				'seed_number'    => 3,
				'title'          => 'A title the overseer changed',
			),
			array(
				'outline_number' => 59,
				'seed_number'    => null,
			),
		);
		$second   = Public_Talk_Outline_Seed::plan( $existing );
		self::assertCount( 189, $second );
		self::assertNotContains( 3, array_column( $second, 'number' ) );
		self::assertNotContains( 59, array_column( $second, 'number' ) );

		$seeded = array();
		foreach ( $first as $outline ) {
			$seeded[] = array(
				'outline_number' => $outline['number'],
				'seed_number'    => $outline['number'],
			);
		}
		self::assertSame( array(), Public_Talk_Outline_Seed::plan( $seeded ) );
	}

	public function test_auto_fill_skips_locked_talks_away_brothers_and_recent_outlines(): void {
		$dates = Public_Talk_Autofill::weekend_dates( '2030-01-06', 3, 7 );
		self::assertSame( array( '2030-01-06', '2030-01-13', '2030-01-20' ), $dates );

		$preview = Public_Talk_Autofill::propose(
			array(
				'today'           => '2030-01-06',
				'dates'           => $dates,
				'repeatWeeks'     => 4,
				'replaceUnlocked' => false,
				'talks'           => array(
					array(
						'id'                            => 'kept',
						'date'                          => '2030-01-06',
						'outlineNumber'                 => 1,
						'speakerParticipantId'          => 'ada',
						'chairmanParticipantId'         => '',
						'watchtowerReaderParticipantId' => '',
						'source'                        => 'manual',
						'locked'                        => true,
						'rowVersion'                    => 2,
					),
					array(
						'id'                            => 'old',
						'date'                          => '2030-01-01',
						'outlineNumber'                 => 4,
						'speakerParticipantId'          => 'ada',
						'chairmanParticipantId'         => '',
						'watchtowerReaderParticipantId' => '',
						'source'                        => 'manual',
						'locked'                        => true,
						'rowVersion'                    => 1,
					),
				),
				'away'            => array(
					array(
						'date'          => '2030-01-13',
						'participantId' => 'bea',
						'outlineNumber' => null,
					),
				),
				'speakers'        => array(
					array(
						'id'             => 'ada',
						'name'           => 'Ada Elder',
						'outlineNumbers' => array( 4, 8 ),
						'unavailable'    => array(),
					),
					array(
						'id'             => 'bea',
						'name'           => 'Bea Servant',
						'outlineNumbers' => array( 8 ),
						'unavailable'    => array(),
					),
					array(
						'id'             => 'cio',
						'name'           => 'Cio Brother',
						'outlineNumbers' => array( 8 ),
						'unavailable'    => array( '2030-01-20' ),
					),
				),
				'outlines'        => array(
					4 => array(
						'id'    => 'outline-4',
						'title' => 'Outline four',
					),
					8 => array(
						'id'    => 'outline-8',
						'title' => 'Outline eight',
					),
				),
			)
		);

		self::assertSame( '2030-01-06', $preview['kept'][0]['date'] );
		self::assertSame(
			array(
				array(
					'date'            => '2030-01-13',
					'participantId'   => 'cio',
					'participantName' => 'Cio Brother',
					'outlineId'       => 'outline-8',
					'outlineNumber'   => 8,
					'title'           => 'Outline eight',
					'replacesTalkId'  => null,
					'rowVersion'      => null,
					'note'            => null,
				),
			),
			array_values(
				array_filter(
					$preview['proposals'],
					static fn( array $row ): bool => '2030-01-13' === $row['date']
				)
			)
		);
		self::assertNotContains( 'bea', array_column( $preview['proposals'], 'participantId' ) );
		$january_20 = array_values(
			array_filter( $preview['proposals'], static fn( array $row ): bool => '2030-01-20' === $row['date'] )
		);
		self::assertSame( array(), $january_20 );
		self::assertContains( '2030-01-20', array_column( $preview['unfilled'], 'date' ) );
	}

	public function test_auto_fill_can_replace_an_unlocked_proposal_and_keeps_a_manual_one(): void {
		$base     = array(
			'today'           => '2030-01-06',
			'dates'           => array( '2030-01-06' ),
			'repeatWeeks'     => 4,
			'replaceUnlocked' => true,
			'away'            => array(),
			'speakers'        => array(
				array(
					'id'             => 'ada',
					'name'           => 'Ada Elder',
					'outlineNumbers' => array( 2 ),
					'unavailable'    => array(),
				),
			),
			'outlines'        => array(
				2 => array(
					'id'    => 'outline-2',
					'title' => 'Outline two',
				),
			),
		);
		$replaced = Public_Talk_Autofill::propose(
			$base + array(
				'talks' => array(
					$this->talk( 'auto', '2030-01-06', 'bea', 'auto_fill', false ),
				),
			)
		);
		self::assertSame( 'ada', $replaced['proposals'][0]['participantId'] );
		self::assertSame( 'auto', $replaced['proposals'][0]['replacesTalkId'] );

		$kept = Public_Talk_Autofill::propose(
			$base + array(
				'replaceUnlocked' => true,
				'talks'           => array(
					$this->talk( 'manual', '2030-01-06', 'bea', 'import', true ),
				),
			)
		);
		self::assertSame( array(), $kept['proposals'] );
		self::assertSame( '2030-01-06', $kept['kept'][0]['date'] );
	}

	public function test_csv_import_reports_unknown_outlines_and_duplicate_dates(): void {
		$csv  = implode(
			"\n",
			array(
				'type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader',
				'local,2030-01-05,Ada Elder,,8,,,"",,',
				'local,2030-01-05,Bea Servant,,4,,,"",,',
				'visiting,2030-01-12,Daniel Okafor,Hillside Demo Congregation,59,,,,,',
				'away,2030-01-19,Ada Elder,,,Special assembly,Hillside Demo Congregation,Circuit visit,,',
				'local,2030-01-26,Nobody Known,,8,,,"",,',
			)
		);
		$rows = Public_Talk_Import::annotate(
			Public_Talk_Import::parse( $csv ),
			array(
				'participants' => array(
					'ada elder'   => 'ada',
					'bea servant' => 'bea',
				),
				'roles'        => array(
					'ada' => array( 'speaker' ),
					'bea' => array( 'speaker' ),
				),
				'outlines'     => array(
					8 => array(
						'id'    => 'outline-8',
						'title' => 'Outline eight',
					),
					4 => array(
						'id'    => 'outline-4',
						'title' => 'Outline four',
					),
				),
				'visiting'     => array(),
				'takenDates'   => array( '2030-01-26' ),
				'localDuties'  => array(),
			)
		);

		self::assertSame( 'ready', $rows[0]['status'] );
		self::assertSame( 'outline-8', $rows[0]['outlineId'] );
		self::assertSame( 'conflict', $rows[1]['status'] );
		self::assertSame( 'error', $rows[2]['status'] );
		self::assertStringContainsString( 'not in the catalogue', implode( ' ', $rows[2]['errors'] ) );
		self::assertSame( 'ready', $rows[3]['status'] );
		self::assertTrue( $rows[3]['customOutline'] ?? ( '' === (string) ( $rows[3]['outline_number'] ?? '' ) ) );
		self::assertSame( 'ada', $rows[3]['participantId'] );
		self::assertSame( 'error', $rows[4]['status'] );
	}

	public function test_csv_import_reads_a_line_break_inside_a_quoted_cell(): void {
		$csv  = "type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader\n"
			. "local,2030-01-05,Ada Elder,,8,,,\"Bring projector\nArrives 9:30\",,\n"
			. "\n"
			. "local,2030-01-12,Bea Servant,,4,,,,,\n";
		$rows = Public_Talk_Import::parse( $csv );

		self::assertCount( 2, $rows );
		self::assertSame( 'ready', $rows[0]['status'] );
		self::assertSame( "Bring projector\nArrives 9:30", $rows[0]['notes'] );
		self::assertSame( 2, $rows[0]['line'] );
		self::assertSame( 5, $rows[1]['line'] );
		self::assertSame( 'ready', $rows[1]['status'] );
	}

	public function test_csv_import_preview_flags_rows_the_write_path_would_refuse(): void {
		$csv  = implode(
			"\n",
			array(
				'type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader',
				'local,2030-01-05,Ada Elder,,35,,,,,',
				'local,2030-01-12,Cy Sister,,8,,,,,',
				'local,2030-01-19,Ada Elder,,8,,,,Bea Servant,',
				'local,2030-01-26,Bea Servant,,8,,,,,',
				'away,2030-02-02,Ada Elder,,,Away talk,Hillside,,,',
				'local,2030-02-02,Bea Servant,,8,,,,Ada Elder,',
				'visiting,2030-02-09,Old Speaker,Hillside,8,,,,,',
			)
		);
		$rows = Public_Talk_Import::annotate(
			Public_Talk_Import::parse( $csv ),
			array(
				'participants'     => array(
					'ada elder'   => 'ada',
					'bea servant' => 'bea',
					'cy sister'   => 'cy',
				),
				'roles'            => array(
					'ada' => array( 'speaker', 'chairman' ),
					'bea' => array( 'speaker' ),
					'cy'  => array( 'reader' ),
				),
				'outlines'         => array(
					8  => array(
						'id'     => 'outline-8',
						'title'  => 'Outline eight',
						'active' => true,
					),
					35 => array(
						'id'     => 'outline-35',
						'title'  => 'Retired',
						'active' => false,
					),
				),
				'visiting'         => array(),
				'inactiveVisiting' => array( 'old speaker|hillside' => true ),
				'takenDates'       => array(),
				'localDuties'      => array(),
				'awayDuties'       => array( '2030-01-26|bea' => true ),
			)
		);

		self::assertSame( 'error', $rows[0]['status'] );
		self::assertStringContainsString( 'retired', implode( ' ', $rows[0]['errors'] ) );
		self::assertSame( 'error', $rows[1]['status'] );
		self::assertStringContainsString( 'not an active elder', implode( ' ', $rows[1]['errors'] ) );
		self::assertSame( 'error', $rows[2]['status'] );
		self::assertStringContainsString( 'not approved as chairman', implode( ' ', $rows[2]['errors'] ) );
		self::assertSame( 'conflict', $rows[3]['status'] );
		self::assertStringContainsString( 'away talk on that date', implode( ' ', $rows[3]['errors'] ) );
		self::assertSame( 'ready', $rows[4]['status'] );
		self::assertSame( 'conflict', $rows[5]['status'] );
		self::assertStringContainsString( 'in this file', implode( ' ', $rows[5]['errors'] ) );
		self::assertSame( 'error', $rows[6]['status'] );
		self::assertStringContainsString( 'turned off', implode( ' ', $rows[6]['errors'] ) );
	}

	public function test_auto_fill_keeps_closed_weeks_and_invited_auto_filled_talks(): void {
		$invited           = $this->talk( 'invited', '2030-01-13', 'ada', 'auto_fill', false );
		$invited['status'] = 'invited';
		$preview           = Public_Talk_Autofill::propose(
			array(
				'today'           => '2030-01-06',
				'dates'           => array( '2030-01-06', '2030-01-13' ),
				'closedDates'     => array( '2030-01-06' => 'Kept. A congregation event cancels the meeting that week.' ),
				'repeatWeeks'     => 4,
				'replaceUnlocked' => true,
				'talks'           => array( $invited ),
				'away'            => array(),
				'speakers'        => array(
					array(
						'id'             => 'bea',
						'name'           => 'Bea Servant',
						'outlineNumbers' => array( 5 ),
						'unavailable'    => array(),
					),
				),
				'outlines'        => array(
					5 => array(
						'id'    => 'outline-5',
						'title' => 'Outline five',
					),
				),
			)
		);

		self::assertSame( array(), $preview['proposals'] );
		self::assertSame( array( '2030-01-06', '2030-01-13' ), array_column( $preview['kept'], 'date' ) );
		self::assertStringContainsString( 'congregation event', $preview['kept'][0]['reason'] );
	}

	public function test_auto_fill_reads_later_uses_for_the_repeat_gap(): void {
		$source = $this->source( 'includes/Domain/Public_Talk_Autofill.php' );

		self::assertStringContainsString( "self::shift_days( \$end, \$options['repeatWeeks'] * 7 )", $source );
		self::assertStringContainsString( 'self::local_talks( $lookback, $horizon )', $source );
		self::assertStringContainsString( 'Public_Talk_Away::between( $lookback, $horizon )', $source );
		self::assertStringContainsString( 'Weekend_Meetings::parts_not_held( $dates )', $source );
	}

	public function test_seeded_titles_close_their_quotes(): void {
		foreach ( Public_Talk_Outline_Seed::official() as [$number, $title] ) {
			self::assertSame( substr_count( $title, '“' ), substr_count( $title, '”' ), 'Outline ' . $number );
		}
		self::assertSame( 'Have You Found a “Pearl of High Value”?', Public_Talk_Outline_Seed::official()[23][1] );
	}

	public function test_a_participant_phone_can_send_its_own_outline_suggestion(): void {
		$source = $this->source( 'includes/Domain/Public_Talk_Outlines.php' );
		$start  = strpos( $source, 'public static function submit_own(' );
		$end    = strpos( $source, 'public static function review_suggestion(' );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$body = substr( $source, $start, $end - $start );

		// A participant device has no WordPress user, so no group capability check may run here.
		self::assertStringNotContainsString( 'self::lock_participant(', $body );
		self::assertStringContainsString( 'self::lock_participant_row( $participant_id )', $body );
		self::assertStringNotContainsString( 'require_group', $body );
	}

	public function test_deleting_a_publisher_handles_the_programme_tables(): void {
		$source = $this->source( 'includes/Domain/Participants.php' );
		$start  = strpos( $source, 'private static function delete_row(' );
		self::assertNotFalse( $start );
		$body = substr( $source, $start, 6000 );

		self::assertStringContainsString( "array( 'public_talk_away', 'participant_id' )", $body );
		self::assertStringContainsString( 'Public_Talk_Outlines::delete_for_participant( $id );', $body );
	}

	public function test_programme_writes_take_the_digest_lock_before_their_transaction(): void {
		$away = $this->source( 'includes/Domain/Public_Talk_Away.php' );
		self::assertSame( 2, substr_count( $away, "Support_Digest_Lock::with(\n\t\t\tstatic fn() => Db::transaction(" ) );
		self::assertStringContainsString( "'SELECT id, group_id, gender, active, is_elder, is_ministerial_servant, join_date, leave_date FROM %i WHERE id = %s'", $away );

		$import = $this->source( 'includes/Domain/Public_Talk_Import.php' );
		self::assertStringContainsString( "Support_Digest_Lock::with(\n\t\t\tstatic function () use ( &\$rows, \$policy, &\$saved ): void {\n\t\t\t\tDb::transaction(", $import );
		self::assertStringContainsString( 'static fn(): array => self::write_row( $row, $created_visiting )', $import );
		self::assertStringContainsString( 'WHERE active = 1 AND (leave_date IS NULL OR leave_date >= %s)', $import );

		$installer = $this->source( 'src/Installer.php' );
		self::assertStringContainsString( "'upgrade_deferred', 'public_talk_outline_seed'", $installer );
	}

	public function test_a_phone_edit_drops_an_outline_or_visiting_link_it_made_untrue(): void {
		$method  = new ReflectionMethod( Public_Talks::class, 'drop_stale_programme_links' );
		$current = array(
			'id'                  => 'talk',
			'outline_id'          => 'outline-12',
			'talk_number'         => '12',
			'title'               => 'Outline twelve',
			'is_local'            => '0',
			'visiting_speaker_id' => 'visitor',
			'speaker_name'        => 'John Smith',
			'speaker_congregation' => 'Riverton',
		);

		$same = array(
			'talk_number' => 12,
			'title'       => 'Outline twelve',
		);
		$args = array(
			array(
				'speakerName'         => 'John Smith',
				'speakerCongregation' => 'Riverton',
			),
			&$same,
			$current,
		);
		$method->invokeArgs( null, $args );
		self::assertArrayNotHasKey( 'outline_id', $same );
		self::assertArrayNotHasKey( 'visiting_speaker_id', $same );

		$changed = array(
			'talk_number' => 15,
			'title'       => 'Outline twelve',
		);
		$args    = array(
			array(
				'speakerName'         => 'Peter Jones',
				'speakerCongregation' => 'Riverton',
			),
			&$changed,
			$current,
		);
		$method->invokeArgs( null, $args );
		self::assertNull( $changed['outline_id'] );
		self::assertNull( $changed['visiting_speaker_id'] );

		$chosen = array( 'talk_number' => 15 );
		$args   = array(
			array(
				'outlineId'         => 'outline-15',
				'visitingSpeakerId' => 'visitor',
			),
			&$chosen,
			$current,
		);
		$method->invokeArgs( null, $args );
		self::assertArrayNotHasKey( 'outline_id', $chosen );
		self::assertArrayNotHasKey( 'visiting_speaker_id', $chosen );
	}

	/**
	 * @param list<array<string,mixed>> $participants
	 */
	private function programmeDatabase( array $participants ): PublicTalkProgrammeWpdb {
		$wpdb                                = new PublicTalkProgrammeWpdb( $participants );
		$GLOBALS['wpdb']                     = $wpdb;
		$GLOBALS['clm_test_current_user_id'] = 39501;
		$GLOBALS['clm_test_users'][39501]    = new WP_User( 39501, array(), array( 'clm_manage_public_talks' => true ) );
		return $wpdb;
	}

	private function importDatabase(): PublicTalkProgrammeWpdb {
		// The directory lists Ada as current, but he leaves before his away date.
		return $this->programmeDatabase( array( $this->brother( 'ada', 'Ada', 'Elder', array( 'leave_date' => '2030-01-15' ) ) ) );
	}

	private function importCsv(): string {
		return implode(
			"\n",
			array(
				'type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader',
				'visiting,2030-01-06,Sam Visitor,Hillside,,First talk,,,,',
				'visiting,2030-01-13,Sam Visitor,Hillside,,Second talk,,,,',
				'away,2030-01-20,Ada Elder,,,Away talk,Riverside,,,',
			)
		);
	}

	/**
	 * @param array<string,mixed> $overrides
	 * @return array<string,mixed>
	 */
	private function brother( string $id, string $first, string $last, array $overrides = array() ): array {
		return $overrides + array(
			'id'                            => $id,
			'group_id'                      => 1,
			'first_name'                    => $first,
			'last_name'                     => $last,
			'gender'                        => 'M',
			'active'                        => 1,
			'is_elder'                      => 1,
			'is_ministerial_servant'        => 0,
			'is_approved_sunday_chairman'   => 0,
			'is_approved_watchtower_reader' => 0,
			'is_approved_public_speaker'    => 0,
			'join_date'                     => null,
			'leave_date'                    => null,
		);
	}

	public function test_away_talks_for_participant_overview_returns_own_talks_without_private_notes(): void {
		$wpdb = $this->programmeDatabase(
			array(
				$this->brother( 'ada', 'Ada', 'Elder' ),
				$this->brother( 'ben', 'Ben', 'Servant', array( 'is_elder' => 0, 'is_ministerial_servant' => 1 ) ),
			)
		);
		$wpdb->tables['wp_clm_public_talk_away'] = array(
			'away-1' => $this->awayRow( 'away-1', 'ada', '2030-01-27' ) + array(
				'talk_number'     => 42,
				'title'           => 'How Love Conquers Hatred',
				'destination'     => 'Hollybank',
				'notes_encrypted' => 'ciphertext-secret',
			),
			'away-2' => $this->awayRow( 'away-2', 'ada', '2030-01-13' ) + array(
				'destination' => 'Westside',
			),
			'away-other' => $this->awayRow( 'away-other', 'ben', '2030-01-20' ),
			'away-late'  => $this->awayRow( 'away-late', 'ada', '2030-06-01' ),
		);
		$wpdb->tables['wp_clm_public_talk_away']['away-1']['talk_number']     = 42;
		$wpdb->tables['wp_clm_public_talk_away']['away-1']['title']           = 'How Love Conquers Hatred';
		$wpdb->tables['wp_clm_public_talk_away']['away-1']['destination']     = 'Hollybank';
		$wpdb->tables['wp_clm_public_talk_away']['away-1']['notes_encrypted'] = 'ciphertext-secret';
		$wpdb->tables['wp_clm_public_talk_away']['away-2']['destination']     = 'Westside';

		$own = Public_Talk_Away::for_participant_between( 'ada', '2030-01-01', '2030-03-31' );
		self::assertSame( array( 'away-2', 'away-1' ), array_column( $own, 'id' ) );
		self::assertSame( 42, $own[1]['talkNumber'] );
		self::assertSame( 'How Love Conquers Hatred', $own[1]['title'] );
		self::assertSame( 'Hollybank', $own[1]['destination'] );
		self::assertArrayNotHasKey( 'notes', $own[1] );
		self::assertArrayNotHasKey( 'notes_encrypted', $own[1] );
	}

	public function test_mobile_overview_includes_away_talk_items_with_destination_and_number(): void {
		$method = new \ReflectionMethod( \CLM\OverseerSuite\Mobile::class, 'self_assignment_overview' );
		$today  = current_datetime()->format( 'Y-m-d' );
		$to     = current_datetime()->modify( '+90 days' )->format( 'Y-m-d' );
		$target = current_datetime()->modify( '+14 days' )->format( 'Y-m-d' );

		$overview = $method->invoke(
			null,
			$today,
			$to,
			array(
				'midweekMeetingLabel' => 'Thursday meeting',
				'weekendMeetingLabel' => 'Sunday meeting',
				'publicTalkLabel'     => 'Public talk',
			),
			array(),
			array(),
			array(),
			array(),
			array(
				array(
					'id'          => 'away-42',
					'date'        => $target,
					'talkNumber'  => 42,
					'title'       => 'How Love Conquers Hatred',
					'destination' => 'Hollybank',
				),
			)
		);

		self::assertIsArray( $overview );
		self::assertSame( 1, $overview['counts']['total'] );
		self::assertSame( 1, $overview['counts']['upcoming'] );
		self::assertCount( 1, $overview['items'] );
		$item = $overview['items'][0];
		self::assertSame( 'away-talk:away-42', $item['id'] );
		self::assertSame( 'public_talk', $item['type'] );
		self::assertSame( 'away_speaker', $item['role'] );
		self::assertSame( 'No. 42 · How Love Conquers Hatred', $item['title'] );
		self::assertSame( 'Away speaker · Hollybank', $item['roleLabel'] );
		self::assertSame( 'active', $item['status'] );
		self::assertNull( $item['contextLabel'] );
	}

	public function test_away_talk_pdf_export_formats_schedule_without_notes_and_streams_on_mobile_route(): void {
		$wpdb = $this->programmeDatabase(
			array(
				$this->brother( 'ada', 'Ada', 'Elder' ),
				$this->brother( 'ben', 'Ben', 'Servant', array( 'is_elder' => 0, 'is_ministerial_servant' => 1 ) ),
			)
		);
		$wpdb->tables['wp_clm_public_talk_away'] = array(
			'away-1' => array(
				'talk_number'     => 42,
				'title'           => 'How Love Conquers Hatred',
				'destination'     => 'Hollybank',
				'notes_encrypted' => 'ciphertext-secret-note',
			) + $this->awayRow( 'away-1', 'ada', '2030-01-27' ),
			'away-2' => array(
				'talk_number' => null,
				'title'       => 'Special Theme',
				'destination' => 'Westside',
			) + $this->awayRow( 'away-2', 'ben', '2030-02-10' ),
			'away-out' => $this->awayRow( 'away-out', 'ada', '2030-06-01' ),
		);

		$exported = Public_Talk_Away::for_export( '2030-01-01', '2030-03-31' );
		self::assertSame( '2030-01-01', $exported['from'] );
		self::assertSame( '2030-03-31', $exported['to'] );
		self::assertSame( array( 'away-1', 'away-2' ), array_column( $exported['talks'], 'id' ) );
		self::assertSame( 'Ada Elder', $exported['talks'][0]['speakerName'] );
		self::assertArrayNotHasKey( 'notes', $exported['talks'][0] );
		self::assertArrayNotHasKey( 'notes_encrypted', $exported['talks'][0] );

		self::assertSame( 'clm-away-talks-2030-01.pdf', \CLM\OverseerSuite\Public_Talk_Away_Export::file_name( '2030-01-01', '2030-01-31' ) );
		self::assertSame( 'clm-away-talks-2030-01-to-2030-03.pdf', \CLM\OverseerSuite\Public_Talk_Away_Export::file_name( '2030-01-01', '2030-03-31' ) );
		self::assertSame( 'January – March 2030', \CLM\OverseerSuite\Public_Talk_Away_Export::period_label( '2030-01-01', '2030-03-31' ) );

		$html = \CLM\OverseerSuite\Public_Talk_Away_Export::html(
			'Northbridge Congregation',
			'January – March 2030',
			$exported['talks']
		);
		self::assertStringContainsString( 'Northbridge Congregation', $html );
		self::assertStringContainsString( 'Away public talks', $html );
		self::assertStringContainsString( 'Ada Elder', $html );
		self::assertStringContainsString( 'No. 42 · How Love Conquers Hatred', $html );
		self::assertStringContainsString( 'Hollybank', $html );
		self::assertStringContainsString( 'February 2030', $html );
		self::assertStringNotContainsString( 'ciphertext-secret-note', $html );

		// Route registration, ordering before /{id}, rate-limit before build, and binary stream allowlist.
		$mobile_routes = $this->source( 'includes/Rest/Mobile_Routes.php' );
		self::assertSame( 1, preg_match( "/'\\/public-talk-away\\/schedule-pdf',\\s*'GET',\\s*'public-talks:swap',/", $mobile_routes ) );
		self::assertLessThan( strpos( $mobile_routes, "'/public-talk-away/(?P<id>" ), strpos( $mobile_routes, "'/public-talk-away/schedule-pdf'" ) );

		$mobile  = $this->source( 'includes/Mobile.php' );
		$handler = substr( $mobile, (int) strpos( $mobile, 'public static function away_talk_schedule_pdf(' ) );
		self::assertStringContainsString( "'mobile.public_talks.away_schedule_pdf'", $handler );
		self::assertLessThan(
			strpos( $handler, 'Public_Talk_Away_Export::build(' ),
			strpos( $handler, 'self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device[\'id\'] ), self::REPORT_PDF_LIMIT )' )
		);

		$binary   = new ReflectionProperty( \CLM\OverseerSuite\Mobile::class, 'binary_response' );
		$owner    = new ReflectionProperty( \CLM\OverseerSuite\Mobile::class, 'binary_response_owner' );
		$bytes    = "%PDF-1.7\naway-talks\n%%EOF";
		$response = new WP_REST_Response( null, 200 );
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		try {
			$served = \CLM\OverseerSuite\Mobile::remove_mobile_cors_headers(
				false,
				$response,
				new WP_REST_Request( 'GET', '/clm-mobile/v1/public-talk-away/schedule-pdf' ),
				null
			);
			$output = ob_get_clean();
		} catch ( Throwable $error ) {
			ob_end_clean();
			$binary->setValue( null, null );
			$owner->setValue( null, null );
			throw $error;
		}
		self::assertTrue( $served );
		self::assertSame( $bytes, $output );
		self::assertNull( $binary->getValue() );

		// Never echoes pending bytes on other away-talk routes.
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		self::assertFalse(
			\CLM\OverseerSuite\Mobile::remove_mobile_cors_headers(
				false,
				$response,
				new WP_REST_Request( 'GET', '/clm-mobile/v1/public-talk-away' ),
				null
			)
		);
		self::assertSame( '', ob_get_clean() );
		self::assertNull( $binary->getValue() );
	}

	public function test_auto_fill_limits_match_the_shared_fixture(): void {
		$limits = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-public-talk-autofill-limits-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Shared contract fixture.
			true
		);
		self::assertSame( $limits['maxWeeks'], Public_Talk_Autofill::MAX_WEEKS );
		self::assertSame( $limits['minRepeatWeeks'], Public_Talk_Autofill::MIN_REPEAT_WEEKS );
		self::assertSame( $limits['maxRepeatWeeks'], Public_Talk_Autofill::MAX_REPEAT_WEEKS );
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talk_Autofill.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the class's own source.
		self::assertStringContainsString( "'" . $limits['errors']['autofill_past']['message'] . "', 400, 'autofill_past'", $source );
	}

	public function test_away_talks_in_get_assignments_match_the_shared_fixture(): void {
		$fixture  = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-away-talk-assignments-v1.json' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Shared contract fixture.
			true,
			64,
			JSON_THROW_ON_ERROR
		);
		$response = $fixture['response'];
		$limits   = $fixture['limits'];
		$source   = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talk_Away.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source contract.
		self::assertStringContainsString( 'LIMIT ' . ( $limits['maxAwayTalks'] + 1 ), $source );
		self::assertStringContainsString( 'count( $rows ) > ' . $limits['maxAwayTalks'], $source );

		// The brother's rows, with a private note and someone else's talk that must stay out.
		$wpdb = $this->programmeDatabase(
			array(
				$this->brother( 'ada', 'Ada', 'Elder' ),
				$this->brother( 'ben', 'Ben', 'Servant', array( 'is_elder' => 0, 'is_ministerial_servant' => 1 ) ),
			)
		);
		$rows = array( 'away-other' => $this->awayRow( 'away-other', 'ben', '2030-01-20' ) );
		foreach ( $response['awayTalkAssignments'] as $away ) {
			$rows[ $away['id'] ] = array(
				'talk_number'     => $away['talkNumber'],
				'title'           => $away['title'],
				'destination'     => $away['destination'],
				'notes_encrypted' => 'ciphertext-private-note',
			) + $this->awayRow( $away['id'], 'ada', $away['date'] );
		}
		$wpdb->tables['wp_clm_public_talk_away'] = $rows;
		$own                                     = Public_Talk_Away::for_participant_between( 'ada', $response['from'], $response['to'] );
		self::assertSame( $response['awayTalkAssignments'], $own );

		$previous_now      = $GLOBALS['clm_test_now'] ?? null;
		$previous_timezone = $GLOBALS['clm_test_timezone'] ?? null;
		try {
			$GLOBALS['clm_test_now']      = $fixture['now'];
			$GLOBALS['clm_test_timezone'] = $response['overview']['timezone'];
			$overview                     = ( new \ReflectionMethod( \CLM\OverseerSuite\Mobile::class, 'self_assignment_overview' ) )->invoke(
				null,
				$response['from'],
				$response['to'],
				array(
					'midweekMeetingLabel' => 'Midweek meeting',
					'weekendMeetingLabel' => 'Weekend meeting',
					'publicTalkLabel'     => 'Public talk',
				),
				array(),
				array(),
				array(),
				array(),
				$own
			);
		} finally {
			$GLOBALS['clm_test_now']      = $previous_now;
			$GLOBALS['clm_test_timezone'] = $previous_timezone;
		}
		self::assertSame( $response['overview'], $overview );
		foreach ( $overview['items'] as $item ) {
			self::assertStringStartsWith( $limits['itemIdPrefix'], $item['id'] );
			self::assertSame( $limits['itemType'], $item['type'] );
			self::assertSame( $limits['itemRole'], $item['role'] );
		}
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source contract.
		self::assertStringContainsString( "'awayTalkAssignments'   => \$away_talks,", $mobile );
	}

	public function test_the_talk_dialog_gets_every_talk_here_that_used_an_outline(): void {
		$GLOBALS['clm_test_now'] = '2030-01-01 12:00:00';
		$wpdb    = $this->programmeDatabase( array( $this->brother( 'ada', 'Ada', 'Elder', array( 'is_approved_public_speaker' => 1 ) ) ) );
		$outline = static fn( string $id, int $number, string $title ): array => array(
			'id'             => $id,
			'outline_number' => $number,
			'title'          => $title,
			'active'         => 1,
			'origin'         => 'seed',
			'seed_number'    => $number,
			'title_edited'   => 0,
			'number_edited'  => 0,
		);
		$talk    = static fn( string $id, string $date, array $values = array() ): array => $values + array(
			'id'                        => $id,
			'date'                      => $date,
			'status'                    => 'confirmed',
			'outline_id'                => 'out-1',
			'talk_number'               => 12,
			'is_local'                  => 1,
			'speaker_participant_id'    => 'ada',
			'speaker_name'              => '',
			'speaker_payload_encrypted' => null,
		);
		$visitor = array(
			'is_local'                  => 0,
			'speaker_participant_id'    => null,
			'speaker_payload_encrypted' => Security::encrypt_json( array( 'speakerName' => 'Carlos Visitor' ), 'talk.speaker', 'visitor', null ),
		);

		$wpdb->tables['wp_clm_public_talk_outlines'] = array(
			'out-1' => $outline( 'out-1', 12, 'God Respects Authority' ),
			'out-2' => $outline( 'out-2', 18, 'Make Jehovah Your Stronghold' ),
		);
		$wpdb->tables['wp_clm_public_talks']         = array(
			'old'       => $talk( 'old', '2029-06-10', array( 'outline_id' => null ) ),
			'visitor'   => $talk( 'visitor', '2029-11-03', $visitor ),
			'cancelled' => $talk( 'cancelled', '2029-12-15', array( 'status' => 'cancelled' ) ),
			'planned'   => $talk( 'planned', '2030-03-10', array( 'status' => 'planned' ) ),
			'no-number' => $talk( 'no-number', '2029-10-01', array( 'outline_id' => null, 'talk_number' => 99 ) ),
		);

		$listed = Public_Talk_Outlines::list_outlines_with_uses();
		self::assertSame(
			array(
				array( 'talkId' => 'planned', 'date' => '2030-03-10', 'given' => false, 'speakerName' => null ),
				array( 'talkId' => 'visitor', 'date' => '2029-11-03', 'given' => true, 'speakerName' => 'Carlos Visitor' ),
				array( 'talkId' => 'old', 'date' => '2029-06-10', 'given' => true, 'speakerName' => null ),
			),
			$listed[0]['uses']
		);
		self::assertSame( array(), $listed[1]['uses'] );

		// A talk counts as given from its own day.
		$wpdb->tables['wp_clm_public_talks']['planned']['date'] = '2030-01-01';
		self::assertSame( array( true, 'Ada Elder' ), array_slice( array_values( Public_Talk_Outlines::list_outlines_with_uses()[0]['uses'][0] ), 2 ) );

		// The apps' talk dialogs get them with the repeat gap, in the shape both apps test against.
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-outline-and-part-history-v1.json' ), true, 512, JSON_THROW_ON_ERROR )['programme']; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local contract fixture.
		$phone   = Mobile::public_talk_programme();
		self::assertSame( Public_Talk_Outlines::list_outlines_with_uses(), $phone['outlines'] );
		self::assertSame( Public_Talk_Autofill::DEFAULT_REPEAT_WEEKS, $phone['repeatWeeks'] );
		self::assertSame( $fixture['repeatWeeks'], $phone['repeatWeeks'] );
		self::assertSame( array_keys( $fixture['outlines'][0]['uses'][0] ), array_keys( $phone['outlines'][0]['uses'][0] ) );
		self::assertSame( array(), array_diff( array_keys( $fixture['outlines'][0] ), array_keys( $phone['outlines'][0] ) ) );
		self::assertArrayNotHasKey( 'repeatWeeks', Public_Talk_Outlines::bundle() );

		// Not the outlines page in WordPress, the import or a speaker.
		$plain = array_map( static fn( array $row ): array => array_diff_key( $row, array( 'uses' => 1 ) ), $listed );
		self::assertSame( $plain, Public_Talk_Outlines::list_outlines() );
		self::assertSame( $plain, Public_Talk_Outlines::bundle()['outlines'] );
		$GLOBALS['clm_test_options'][ Public_Talk_Outlines::SUGGESTIONS_OPTION ] = '1';
		try {
			self::assertSame( $plain, Public_Talk_Outlines::own( 'ada' )['outlines'] );
		} finally {
			unset( $GLOBALS['clm_test_options'][ Public_Talk_Outlines::SUGGESTIONS_OPTION ] );
		}
	}

	/** A past talk on a weekend whose meeting was cancelled was not given: not to the talk dialog, and not to auto-fill. */
	public function test_auto_fill_does_not_count_a_past_talk_on_a_cancelled_weekend(): void {
		$GLOBALS['clm_test_now'] = '2030-01-01 12:00:00';
		$wpdb = $this->programmeDatabase( array( $this->brother( 'ada', 'Ada', 'Elder', array( 'is_approved_public_speaker' => 1 ) ) ) );
		$talk = static fn( string $id, string $date ): array => array(
			'id'                     => $id,
			'date'                   => $date,
			'status'                 => 'planned',
			'talk_number'            => 12,
			'is_local'               => 1,
			'speaker_participant_id' => 'ada',
		);
		$wpdb->tables['wp_clm_public_talks']        = array(
			'given'     => $talk( 'given', '2029-12-09' ),
			'not-given' => $talk( 'not-given', '2029-12-16' ),
			// Still to come: it is planned, as in the talk dialog.
			'to-come'   => $talk( 'to-come', '2030-03-10' ),
		);
		$event = static fn( string $id, string $date ): array => array(
			'id'              => $id,
			'type'            => 'other',
			'label'           => 'Hall floor repairs',
			'start_date'      => $date,
			'end_date'        => $date,
			'cancels_midweek' => '0',
			'cancels_weekend' => '1',
		);
		$wpdb->tables['wp_clm_congregation_events'] = array(
			'event-1' => $event( 'event-1', '2029-12-16' ),
			'event-2' => $event( 'event-2', '2030-03-10' ),
		);
		Support_Digests::reset_operational_week_cache();
		try {
			$context = ( new ReflectionMethod( Public_Talk_Autofill::class, 'context' ) )->invoke(
				null,
				array( 'from' => '2030-01-01', 'weeks' => 4, 'repeatWeeks' => 26, 'replaceUnlocked' => false )
			);
			self::assertSame( array( 'given', 'to-come' ), array_column( $context['talks'], 'id' ) );
		} finally {
			Support_Digests::reset_operational_week_cache();
		}
	}

	public function test_the_repeat_window_stays_within_the_auto_fill_limits(): void {
		$previous = $GLOBALS['clm_test_filters'];
		$weeks    = 0;
		$expected = array(
			16  => 16,
			1   => Public_Talk_Autofill::MIN_REPEAT_WEEKS,
			500 => Public_Talk_Autofill::MAX_REPEAT_WEEKS,
		);
		try {
			self::assertSame( Public_Talk_Autofill::DEFAULT_REPEAT_WEEKS, Public_Talk_Outlines::repeat_weeks() );
			$GLOBALS['clm_test_filters']['clm_overseer_public_talk_repeat_weeks'][10][] = array(
				'accepted_args' => 1,
				'callback'      => static function () use ( &$weeks ): int {
					return $weeks;
				},
			);
			foreach ( $expected as $weeks => $allowed ) {
				self::assertSame( $allowed, Public_Talk_Outlines::repeat_weeks() );
			}
		} finally {
			$GLOBALS['clm_test_filters'] = $previous;
		}
	}


	/**
	 * @return array<string,mixed>
	 */
	private function awayRow( string $id, string $participant_id, string $date ): array {
		return array(
			'id'                => $id,
			'date'              => $date,
			'participant_id'    => $participant_id,
			'outline_id'        => null,
			'custom_outline'    => 1,
			'talk_number'       => null,
			'title'             => 'Away talk',
			'destination'       => 'Hillside',
			'notes_encrypted'   => null,
			'assignment_source' => 'manual',
			'assignment_locked' => 1,
			'row_version'       => 1,
		);
	}

	/**
	 * @param array<string,mixed> $overrides Duty and status fields.
	 * @return array<string,mixed>
	 */
	private function localTalk( array $overrides ): array {
		return $overrides + array(
			'id'                               => 'talk-1',
			'date'                             => '2030-01-20',
			'status'                           => 'planned',
			'is_local'                         => 1,
			'speaker_participant_id'           => null,
			'chairman_participant_id'          => null,
			'watchtower_reader_participant_id' => null,
		);
	}

	private function source( string $path ): string {
		$source = file_get_contents( dirname( __DIR__ ) . '/' . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads plugin source in a test.
		self::assertIsString( $source );
		return $source;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function talk( string $id, string $date, string $speaker, string $source, bool $locked ): array {
		return array(
			'id'                            => $id,
			'date'                          => $date,
			'status'                        => 'planned',
			'outlineNumber'                 => 2,
			'speakerParticipantId'          => $speaker,
			'chairmanParticipantId'         => '',
			'watchtowerReaderParticipantId' => '',
			'source'                        => $source,
			'locked'                        => $locked,
			'rowVersion'                    => 3,
		);
	}
}
