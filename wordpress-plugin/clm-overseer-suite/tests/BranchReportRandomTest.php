<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Branch_Report;
use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * Random months of a congregation's reports, always the same ones, against a
 * small model of the rules of the S-1:
 *
 * - every shared report of a member is counted in exactly one sent S-1 or waits
 *   for the next one, unless it was held from before the first S-1;
 * - a report from before the months the first S-1 covers, or from before the
 *   publisher belonged here, is never counted;
 * - the numbers that were sent are the sum of the reports counted in them.
 *
 * A failure names its sequence and every step of it.
 */
final class BranchReportRandomTest extends TestCase {
	private const SECRETARY = 987111;
	private const SEQUENCES = 300;
	private const STEPS     = 22;

	private const GLOBALS_USED = array( 'wpdb', 'clm_test_now', 'clm_test_users', 'clm_test_current_user_id', 'clm_test_ssl', 'clm_test_session_token', 'clm_test_uuid_counter' );

	/** @var array<string,mixed> */
	private array $before = array();
	private SqliteWpdb $db;
	private Randomizer $random;

	/** The clock, in UTC. */
	private DateTimeImmutable $now;
	/** @var array<string,array{join:?int,added:DateTimeImmutable,status:string}> Publishers by id. */
	private array $people = array();
	/** @var array<string,array{person:string,month:int,shared:bool,aux:bool,studies:int,hours:?float}> Reports by "person/month". */
	private array $reports = array();
	/** @var array<int,array<string,array{string,int,float}>> What each sent S-1 counted: category, studies and hours by report. */
	private array $sent = array();
	/** @var array<string,true> Reports held from before a first S-1. */
	private array $held = array();
	/** @var array<int,true> Months whose reports a first S-1 has taken as sent. */
	private array $covered = array();
	private ?DateTimeImmutable $started = null;
	/** @var list<string> */
	private array $steps = array();
	/** @var array<string,int> What happens next, in per cent. */
	private array $odds = array();

	protected function setUp(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->db                            = new SqliteWpdb();
		$GLOBALS['wpdb']                     = $this->db;
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_uuid_counter']    = 1;
		$GLOBALS['clm_test_session_token']   = 'branch-report-random';
		$GLOBALS['clm_test_current_user_id'] = self::SECRETARY;
		$GLOBALS['clm_test_users']           = array(
			self::SECRETARY => new WP_User( self::SECRETARY, array( Capabilities::ROLE_SECRETARY ), array_replace( array_fill_keys( Capabilities::all(), false ), array_fill_keys( Capabilities::secretary_defaults(), true ) ) ),
		);
		$this->put( 'groups', array( 'id' => 3, 'public_id' => 'g3', 'label' => 'Group 3', 'active' => 1, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00' ) );
		$this->put( 'overseer_groups', array( 'user_id' => self::SECRETARY, 'group_id' => 3, 'assigned_at' => '2020-01-01 00:00:00', 'created_at' => '2020-01-01 00:00:00' ) );
		Access::refresh_user_groups( self::SECRETARY );
	}

	protected function tearDown(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array_diff_key( (array) $cache->getValue(), array( self::SECRETARY => true ) ) );
	}

	public function test_no_report_is_lost_or_counted_twice(): void {
		$done = array_fill_keys( array( 'sent', 'reopened', 'restarted', 'late', 'left out' ), 0 );
		for ( $sequence = 1; $sequence <= self::SEQUENCES; ++$sequence ) {
			$this->begin( $sequence );
			for ( $step = 0; $step < self::STEPS; ++$step ) {
				try {
					$this->step( $done );
				} catch ( RuntimeException | InvalidArgumentException $error ) {
					self::fail( $error->getMessage() . "\n" . implode( "\n", $this->steps ) );
				}
				$this->check( $done );
			}
		}
		foreach ( $done as $what => $times ) {
			self::assertGreaterThan( 100, $times, 'The sequences must reach this often: ' . $what );
		}
	}

	private function begin( int $sequence ): void {
		foreach ( array( 'participants', 'field_service_reports', 'branch_reports', 'branch_report_entries', 'audit_log' ) as $table ) {
			$this->db->query( 'DELETE FROM ' . Installer::table( $table ) );
		}
		$this->random  = new Randomizer( new Mt19937( $sequence ) );
		$this->people  = array();
		$this->reports = array();
		$this->sent    = array();
		$this->held    = array();
		$this->covered = array();
		$this->started = null;
		$this->steps   = array( 'sequence ' . $sequence );
		// Every second congregation takes long to settle on its first S-1.
		$this->odds = 0 === $sequence % 2
			? array( 'type' => 34, 'change' => 10, 'delete' => 6, 'add' => 6, 'join' => 4, 'month' => 12, 'pause' => 2, 'send' => 16, 'reopen' => 10 )
			: array( 'type' => 26, 'change' => 2, 'delete' => 4, 'add' => 6, 'join' => 2, 'month' => 4, 'pause' => 8, 'send' => 24, 'reopen' => 24 );
		$this->db->statements = array();
		$this->pass( new DateTimeImmutable( '2030-04-05 10:00:00', new DateTimeZone( 'UTC' ) ) );
		foreach ( array( 'none', 'none', 'regular' ) as $status ) {
			$this->add_person( null, $status, $this->now->modify( '-3 years' ) );
		}
		for ( $i = 0; $i < 6; ++$i ) {
			$this->type_report();
		}
	}

	/** @param array<string,int> $done */
	private function step( array &$done ): void {
		$this->pass( $this->now->modify( '+' . $this->random->getInt( 1, 3 ) . ' hours' ) );
		$what = '';
		$dice = $this->random->getInt( 1, 100 );
		foreach ( $this->odds as $what => $chance ) {
			$dice -= $chance;
			if ( $dice <= 0 ) {
				break;
			}
		}
		switch ( $what ) {
			case 'type':
				$this->type_report();
				break;
			case 'change':
				$this->change_report();
				break;
			case 'delete':
				$this->delete_report();
				break;
			case 'add':
				$this->add_person( $this->random->getInt( 0, 1 ) ? $this->month() - $this->random->getInt( 0, 4 ) : null, 'none', $this->now );
				$this->type_report( array_key_last( $this->people ) );
				$this->type_report( array_key_last( $this->people ) );
				break;
			case 'join':
				$this->set_join_date();
				break;
			case 'month':
				$this->pass( $this->now->modify( 'first day of next month' ) );
				$this->steps[] = 'a new month: ' . $this->now->format( 'Y-m' );
				break;
			case 'pause':
				$this->pass( $this->now->modify( 'first day of +' . $this->random->getInt( 2, 10 ) . ' months' ) );
				$this->steps[] = 'a long pause: ' . $this->now->format( 'Y-m' );
				break;
			case 'send':
				$this->send( $done );
				break;
			default:
				$this->reopen( $done );
		}
	}

	private function pass( DateTimeImmutable $now ): void {
		$this->now               = $now;
		$GLOBALS['clm_test_now'] = $now->format( 'Y-m-d H:i:s' );
	}

	/** The running month as an index, year * 12 + month - 1. */
	private function month(): int {
		return self::index_of( $this->now );
	}

	private static function index_of( DateTimeImmutable $time ): int {
		return (int) $time->format( 'Y' ) * 12 + (int) $time->format( 'n' ) - 1;
	}

	/** @return array{month:int,year:int} */
	private static function period( int $index ): array {
		return array( 'month' => $index % 12 + 1, 'year' => intdiv( $index, 12 ) );
	}

	private static function month_name( int $index ): string {
		return sprintf( '%04d-%02d', intdiv( $index, 12 ), $index % 12 + 1 );
	}

	private function add_person( ?int $join, string $status, DateTimeImmutable $added ): void {
		$id = 'p' . ( count( $this->people ) + 1 );
		$this->people[ $id ] = array( 'join' => $join, 'added' => $added, 'status' => $status );
		$this->put(
			'participants',
			array(
				'id'             => $id,
				'group_id'       => 3,
				'first_name'     => 'Test',
				'last_name'      => $id,
				'gender'         => 'M',
				'active'         => 1,
				'pioneer_status' => $status,
				'join_date'      => null === $join ? null : self::month_name( $join ) . '-15',
				'created_at'     => $added->format( 'Y-m-d H:i:s' ),
				'updated_at'     => $added->format( 'Y-m-d H:i:s' ),
			)
		);
		$this->steps[] = "add $id, joined " . ( null === $join ? '(empty)' : self::month_name( $join ) );
	}

	private function set_join_date(): void {
		$id                          = $this->random->pickArrayKeys( $this->people, 1 )[0];
		$join                        = $this->random->getInt( 0, 3 ) ? $this->month() - $this->random->getInt( 0, 8 ) : null;
		$this->people[ $id ]['join'] = $join;
		$this->db->update( Installer::table( 'participants' ), array( 'join_date' => null === $join ? null : self::month_name( $join ) . '-01' ), array( 'id' => $id ) );
		$this->steps[] = "join date of $id: " . ( null === $join ? '(empty)' : self::month_name( $join ) );
	}

	/** @return array{shared:bool,aux:bool,studies:int,hours:?float} */
	private function figures(): array {
		return array(
			'shared'  => $this->random->getInt( 1, 10 ) > 2,
			'aux'     => 1 === $this->random->getInt( 1, 4 ),
			'studies' => $this->random->getInt( 0, 3 ),
			'hours'   => $this->random->getInt( 0, 1 ) ? $this->random->getInt( 1, 240 ) / 4 : null,
		);
	}

	private function type_report( ?string $person = null ): void {
		$person ??= $this->random->pickArrayKeys( $this->people, 1 )[0];
		$month    = $this->month() - min( $this->random->getInt( 0, 10 ), $this->random->getInt( 0, 10 ) );
		$key      = $person . '/' . $month;
		if ( isset( $this->reports[ $key ] ) ) {
			return;
		}
		$this->reports[ $key ] = array( 'person' => $person, 'month' => $month ) + $this->figures();
		$time                  = $this->now->format( 'Y-m-d H:i:s' );
		$this->put( 'field_service_reports', $this->row( $key ) + self::period( $month ) + array( 'id' => 'r-' . $key . '-' . count( $this->steps ), 'participant_id' => $person, 'group_id' => 3, 'created_at' => $time, 'updated_at' => $time ) );
		$this->steps[] = "type $person " . self::month_name( $month ) . ( $this->reports[ $key ]['shared'] ? '' : ' (did not share)' );
	}

	/** @return array<string,mixed> */
	private function row( string $key ): array {
		$report = $this->reports[ $key ];
		return array( 'ministry' => (int) $report['shared'], 'pioneer_aux' => (int) $report['aux'], 'bible_studies' => $report['studies'], 'hours' => $report['hours'] );
	}

	private function change_report(): void {
		if ( array() === $this->reports ) {
			return;
		}
		$key                   = $this->random->pickArrayKeys( $this->reports, 1 )[0];
		$this->reports[ $key ] = $this->figures() + $this->reports[ $key ];
		$this->db->update( Installer::table( 'field_service_reports' ), $this->row( $key ), $this->where( $key ) );
		$this->steps[] = 'change ' . $this->label( $key ) . ( $this->reports[ $key ]['shared'] ? '' : ' (did not share)' );
	}

	private function delete_report(): void {
		if ( array() === $this->reports ) {
			return;
		}
		$key = $this->random->pickArrayKeys( $this->reports, 1 )[0];
		$this->db->delete( Installer::table( 'field_service_reports' ), $this->where( $key ) );
		unset( $this->reports[ $key ] );
		$this->steps[] = 'delete ' . $this->label( $key );
	}

	/** @return array<string,mixed> */
	private function where( string $key ): array {
		return array( 'participant_id' => $this->reports[ $key ]['person'] ) + self::period( $this->reports[ $key ]['month'] );
	}

	private function label( string $key ): string {
		[ $person, $month ] = explode( '/', $key );
		return $person . ' ' . self::month_name( (int) $month );
	}

	/** @param array<string,int> $done */
	private function send( array &$done ): void {
		$ended = $this->month() - 1;
		$last  = array_key_last( $this->sent );
		$index = null === $last ? $ended - $this->random->getInt( 0, 1 ) : $last + 1;
		if ( $index > $ended ) {
			return;
		}
		$counted = $this->expected( $index );
		$shown   = array_column( self::call( 'collect', $index, self::call( 'sent_months' ) )['counted'], 'ref' );
		if ( 1 === $this->random->getInt( 1, 5 ) ) {
			// Somebody's report comes in while the page is open: it is not in this S-1.
			$this->type_report();
		}
		if ( null === $last ) {
			$this->start( $index, $done );
		}
		$this->sent[ $index ] = array();
		foreach ( $counted as $key ) {
			$report                       = $this->reports[ $key ];
			$category                     = 'regular' === $this->people[ $report['person'] ]['status'] ? 'regularPioneers' : ( $report['aux'] ? 'auxiliaryPioneers' : 'publishers' );
			$this->sent[ $index ][ $key ] = array( $category, $report['studies'], (float) $report['hours'] );
		}
		$this->steps[] = 'S-1 sent: ' . self::month_name( $index );
		Branch_Report::send( self::period( $index ) + array( 'reports' => $shown ) );
		// The plugin takes the computer's clock; the story has its own.
		$period = self::period( $index );
		$this->db->update( Installer::table( 'branch_reports' ), array( 'sent_at' => $this->now->format( 'Y-m-d H:i:s' ) ), array( 'report_year' => $period['year'], 'report_month' => $period['month'] ) );
		++$done['sent'];
	}

	/**
	 * A first S-1 takes the reports that are there for earlier months as sent,
	 * in every month that no first S-1 before it has covered.
	 *
	 * @param array<string,int> $done
	 */
	private function start( int $first, array &$done ): void {
		if ( null !== $this->started ) {
			++$done['restarted'];
		}
		$this->started ??= $this->now;
		$this->held      = array_filter( $this->held, static fn ( string $key ): bool => (int) explode( '/', $key )[1] < $first, ARRAY_FILTER_USE_KEY );
		$this->covered   = array_filter( $this->covered, static fn ( int $month ): bool => $month < $first, ARRAY_FILTER_USE_KEY );
		foreach ( $this->reports as $key => $report ) {
			if ( $report['shared'] && $report['month'] < $first && $report['month'] >= $this->window( $first ) && ! isset( $this->covered[ $report['month'] ] ) ) {
				$this->held[ $key ] = true;
			}
		}
		$this->covered += array_fill_keys( range( $this->window( $first ), $first - 1 ), true );
	}

	/** The oldest month whose reports can come in late. */
	private function window( int $first ): int {
		return min( array( $first - 6, ...array_keys( $this->covered ) ) );
	}

	/** @param array<string,int> $done */
	private function reopen( array &$done ): void {
		$last = array_key_last( $this->sent );
		if ( null === $last || ! self::call( 'may_reopen', $last, self::call( 'sent_months' ) ) ) {
			return;
		}
		if ( 1 === count( $this->sent ) ) {
			$this->held          += array_fill_keys( array_keys( $this->sent[ $last ] ), true );
			$this->covered[ $last ] = true;
		}
		unset( $this->sent[ $last ] );
		$this->steps[] = 'open again: ' . self::month_name( $last );
		Branch_Report::reopen( self::period( $last ) );
		++$done['reopened'];
	}

	/** Whether a report is one of this congregation's: the Join date says it, or when somebody was added. */
	private function belongs( string $key, bool $late ): bool {
		$report = $this->reports[ $key ];
		$person = $this->people[ $report['person'] ];
		if ( null !== $person['join'] ) {
			return $report['month'] >= $person['join'];
		}
		return ! $late || $person['added'] <= $this->started || $report['month'] >= self::index_of( $person['added'] ) - 1;
	}

	/** Reports the S-1 of an open or running month counts. @return list<string> */
	private function expected( int $index ): array {
		$last   = array_key_last( $this->sent );
		$gone   = array() === $this->sent ? array() : array_replace( ...array_values( $this->sent ) );
		$counts = array();
		foreach ( $this->reports as $key => $report ) {
			$own  = $report['month'] === $index;
			$late = ! $own && null !== $last && $last + 1 === $index && $report['month'] < $index
				&& $report['month'] >= $this->window( array_key_first( $this->sent ) ) && ! isset( $gone[ $key ] ) && ! isset( $this->held[ $key ] );
			if ( $report['shared'] && ( $own || $late ) && $this->belongs( $key, $late ) ) {
				$counts[] = $key;
			}
		}
		sort( $counts );
		return $counts;
	}

	/** @param array<string,int> $done */
	private function check( array &$done ): void {
		$story = implode( "\n", $this->steps );
		// What each S-1 counted, and what was held: one entry each, and none for anything else.
		$counted = array_fill_keys( array_keys( $this->sent ), array() );
		$held    = array();
		foreach ( $this->rows( 'branch_report_entries' ) as $row ) {
			$key = $row['participant_id'] . '/' . ( (int) $row['report_year'] * 12 + (int) $row['report_month'] - 1 );
			if ( (int) $row['sent_year'] > 0 ) {
				$counted[ (int) $row['sent_year'] * 12 + (int) $row['sent_month'] - 1 ][ $key ] = array( (string) $row['category'], (int) $row['bible_studies'], (float) $row['hours'] );
			} elseif ( '' !== $row['participant_id'] ) {
				$held[ $key ] = true;
			}
		}
		foreach ( $this->sent as $index => $reports ) {
			ksort( $reports );
			ksort( $counted[ $index ] );
			self::assertSame( $reports, $counted[ $index ], 'Counted in ' . self::month_name( $index ) . "\n" . $story );
		}
		self::assertSame( array_keys( $this->sent ), array_keys( $counted ), $story );
		$expected_held = $this->held;
		ksort( $expected_held );
		ksort( $held );
		self::assertSame( array_keys( $expected_held ), array_keys( $held ), "Held from before the first S-1\n" . $story );

		// The numbers that were sent are the sum of what was counted.
		$months = $this->rows( 'branch_reports' );
		self::assertCount( count( $this->sent ), $months, $story );
		foreach ( $months as $row ) {
			$index   = (int) $row['report_year'] * 12 + (int) $row['report_month'] - 1;
			$numbers = json_decode( (string) $row['numbers'], true );
			self::assertEquals( self::sum( $counted[ $index ] ), array_intersect_key( $numbers, array_flip( array( 'publishers', 'auxiliaryPioneers', 'regularPioneers', 'total' ) ) ), 'Numbers of ' . self::month_name( $index ) . "\n" . $story );
			self::assertSame( count( array_filter( array_keys( $counted[ $index ] ), static fn ( string $key ): bool => (int) explode( '/', $key )[1] < $index ) ), $numbers['lateReports'], $story );
		}

		// What is not sent waits for the next S-1, by name, or for its own.
		$next = array() === $this->sent ? $this->month() - 1 : array_key_last( $this->sent ) + 1;
		foreach ( array( $next, $next + 1 ) as $index ) {
			$expected = $this->expected( $index );
			$found    = self::call( 'collect', $index, self::call( 'sent_months' ) );
			$would    = array_map( static fn ( array $row ): string => $row['participantId'] . '/' . $row['index'], $found['counted'] );
			sort( $would );
			self::assertSame( $expected, $would, 'The S-1 of ' . self::month_name( $index ) . " would count\n" . $story );
			$late              = count( array_filter( $found['counted'], static fn ( array $row ): bool => $row['index'] < $index ) );
			$done['late']     += $late;
			$done['left out'] += count( $found['leftOut'] );
			if ( 0 === count( $this->steps ) % 8 ) {
				// The page itself is slower to build.
				$page = self::call( 'answer', $index );
				self::assertSame( array( count( $expected ), $late, $late ), array( $page['numbers']['total']['reports'], $page['numbers']['lateReports'], count( $page['late'] ) ), $story );
			}
		}

		// The rules themselves, without the model's idea of what is late.
		if ( array() !== $this->sent ) {
			$waiting = array_flip( $this->expected( $next ) );
			$all     = array_merge( ...array_map( 'array_keys', array_values( $counted ) ) );
			self::assertSame( count( $all ), count( array_unique( $all ) ), "Counted twice\n" . $story );
			foreach ( $this->reports as $key => $report ) {
				if ( $report['month'] > $next || ! $report['shared'] ) {
					continue;
				}
				$places = (int) in_array( $key, $all, true ) + (int) isset( $held[ $key ] ) + (int) isset( $waiting[ $key ] );
				$member = $this->belongs( $key, $report['month'] < $next ) && $report['month'] >= $this->window( array_key_first( $this->sent ) );
				self::assertTrue( $member ? 1 === $places : $places <= 1, $this->label( $key ) . " is in $places places\n" . $story );
			}
		}
	}

	/** @param array<string,array{string,int,float}> $reports @return array<string,array<string,int|float>> */
	private static function sum( array $reports ): array {
		$sum = array_fill_keys( array( 'publishers', 'auxiliaryPioneers', 'regularPioneers', 'total' ), array( 'reports' => 0, 'bibleStudies' => 0, 'hours' => 0.0 ) );
		foreach ( $reports as [ $category, $studies, $hours ] ) {
			foreach ( array( $category, 'total' ) as $key ) {
				++$sum[ $key ]['reports'];
				$sum[ $key ]['bibleStudies'] += $studies;
				$sum[ $key ]['hours']        += $hours;
			}
		}
		return $sum;
	}

	/** Ask Branch_Report without an audit event. */
	private static function call( string $method, mixed ...$args ): mixed {
		return ( new ReflectionMethod( Branch_Report::class, $method ) )->invoke( null, ...$args );
	}

	/** @param array<string,mixed> $values */
	private function put( string $table, array $values ): void {
		self::assertSame( 1, $this->db->insert( Installer::table( $table ), $values ), $this->db->last_error );
	}

	/** @return list<array<string,string|null>> */
	private function rows( string $table ): array {
		return $this->db->get_results( 'SELECT * FROM ' . Installer::table( $table ) );
	}
}
