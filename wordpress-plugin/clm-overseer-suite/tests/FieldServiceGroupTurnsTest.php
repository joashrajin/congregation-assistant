<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Field_Service_Group_Turns as Turns;
use CLM\OverseerSuite\Domain\Field_Service_Meeting_Pattern as Pattern;
use PHPUnit\Framework\TestCase;

/**
 * Whose turn it is when groups take turns on a Cart Witnessing meeting: every
 * vector of the contract, and the rules of the count over many made-up
 * meetings.
 */
final class FieldServiceGroupTurnsTest extends TestCase {
	/** @var array<string,mixed> */
	private array $contract;

	protected function setUp(): void {
		$fixture        = json_decode(
			(string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-field-service-meetings-v1.json' ),
			true,
			64,
			JSON_THROW_ON_ERROR
		);
		$this->contract = $fixture['groupTurns'];
	}

	public function test_every_vector_of_the_contract_gives_its_dates(): void {
		self::assertGreaterThanOrEqual( 12, count( $this->contract['vectors'] ) );
		foreach ( $this->contract['vectors'] as $case ) {
			self::assertSame(
				$case['dates'],
				Turns::dates( $this->pattern( $case ), $case['startDate'], $case['groups'], $case['stored'], $case['specialDates'], $case['from'], $case['to'] ),
				$case['name']
			);
		}
	}

	public function test_every_rolled_case_of_the_contract_gives_its_first_turn_and_order(): void {
		self::assertGreaterThanOrEqual( 6, count( $this->contract['rolled'] ) );
		foreach ( $this->contract['rolled'] as $case ) {
			self::assertSame(
				$case['rolled'],
				Turns::rolled( $this->pattern( $case ), $case['startDate'], $case['groups'], $case['stored'], $case['specialDates'], $case['today'] ),
				$case['name']
			);
		}
	}

	public function test_every_combine_case_of_the_contract_gives_its_list(): void {
		self::assertGreaterThanOrEqual( 4, count( $this->contract['combine'] ) );
		foreach ( $this->contract['combine'] as $case ) {
			self::assertSame( $case['result'], Turns::combined( $case['groups'], $case['source'], $case['target'] ), $case['name'] );
		}
		self::assertSame( array( 2, 3 ), Turns::combined( array( 2, 3 ), 4, 5 ), 'A group that takes no turns changes no list.' );
		self::assertSame( array( 2, 3 ), Turns::combined( array( 2, 3 ), 4, 2 ) );
		self::assertSame( array(), Turns::combined( array(), 4, 5 ) );
	}

	public function test_the_words_for_a_skipped_date_are_the_contracts(): void {
		$skipped = array();
		foreach ( $this->contract['vectors'] as $case ) {
			$skipped = array_merge( $skipped, array_column( $case['dates'], 'skipped' ) );
		}
		$skipped = array_values( array_unique( $skipped ) );
		sort( $skipped );
		self::assertSame( $skipped, array( Turns::CANCELLED, Turns::NOT_SKIPPED, Turns::SPECIAL_WEEK ) );
	}

	public function test_no_group_means_no_dates_and_rolling_an_empty_list_still_moves_the_first_turn(): void {
		$saturdays = Pattern::make( 'weekly', 6, 0 );
		self::assertSame( array(), Turns::dates( $saturdays, '2027-01-02', array(), array(), array(), '2027-01-02', '2027-03-06' ) );
		self::assertSame(
			array(
				'startDate' => '2027-01-23',
				'groups'    => array(),
			),
			Turns::rolled( $saturdays, '2027-01-02', array(), array(), array(), '2027-01-20' )
		);
	}

	public function test_a_range_before_the_first_turn_or_reversed_has_no_dates_and_one_across_it_starts_there(): void {
		$saturdays = Pattern::make( 'weekly', 6, 0 );
		$dates     = static fn( string $from, string $to, array $stored = array() ): array => array_column( Turns::dates( $saturdays, '2027-01-16', array( 2, 3 ), $stored, array(), $from, $to ), 'turnGroupId', 'date' );
		self::assertSame( array(), $dates( '2027-01-01', '2027-01-15' ) );
		self::assertSame( array(), $dates( '2027-02-20', '2027-01-30' ) );
		self::assertSame( array( '2027-01-16' => 2, '2027-01-23' => 3 ), $dates( '2026-12-01', '2027-01-29' ) );
		// A stored date before the first turn, or on another weekday, is not a date and is not counted.
		$stored = array(
			'2027-01-09' => array( 'status' => 'cancelled', 'turnMovesOn' => true ),
			'2027-01-20' => array( 'status' => 'cancelled', 'turnMovesOn' => true ),
		);
		self::assertSame( array( '2027-01-16' => 2, '2027-01-23' => 3 ), $dates( '2026-12-01', '2027-01-29', $stored ) );
	}

	public function test_the_group_whose_turn_it_is_may_be_chosen_on_purpose(): void {
		$dates = Turns::dates( Pattern::make( 'weekly', 6, 0 ), '2027-01-02', array( 2, 3 ), array( '2027-01-02' => array( 'status' => 'scheduled', 'groupId' => 2 ) ), array(), '2027-01-02', '2027-01-09' );
		self::assertSame( array( true, false ), array_column( $dates, 'chosen' ) );
		self::assertSame( array( 2, 3 ), array_column( $dates, 'groupId' ) );
	}

	public function test_a_monthly_meeting_on_the_last_or_a_fifth_saturday_counts_months(): void {
		// Of these last Saturdays 30 January, 29 May and 31 July are the fifth of their month, the others the fourth.
		$last = Pattern::make( 'monthly', 6, Pattern::LAST );
		self::assertSame(
			array(
				'2027-01-30' => 2,
				'2027-02-27' => 3,
				'2027-03-27' => 4,
				'2027-04-24' => 4,
				'2027-05-29' => 1,
				'2027-06-26' => 2,
				'2027-07-31' => 3,
			),
			array_column( Turns::dates( $last, '2027-01-30', array( 2, 3, 4, 1 ), array(), array( '2027-03-27' ), '2027-01-01', '2027-07-31' ), 'turnGroupId', 'date' )
		);
		self::assertSame(
			array(
				'startDate' => '2027-04-24',
				'groups'    => array( 4, 1, 2, 3 ),
			),
			Turns::rolled( $last, '2027-01-30', array( 2, 3, 4, 1 ), array(), array( '2027-03-27' ), '2027-03-28' )
		);
		// The day after the last Saturday of a month the next date is a month away, also across the year's end.
		self::assertSame(
			array(
				'startDate' => '2028-01-29',
				'groups'    => array( 3, 2 ),
			),
			Turns::rolled( $last, '2027-12-25', array( 2, 3 ), array(), array(), '2027-12-26' )
		);
		$fourth = Pattern::make( 'monthly', 6, 4 );
		self::assertSame(
			array(
				'2027-01-23' => 2,
				'2027-02-27' => 3,
				'2027-03-27' => 2,
			),
			array_column( Turns::dates( $fourth, '2027-01-23', array( 2, 3 ), array(), array(), '2027-01-23', '2027-03-31' ), 'groupId', 'date' )
		);
	}

	public function test_turning_a_list_keeps_deactivated_groups_in_their_places(): void {
		self::assertSame( array( 4, 1, 2, 3 ), Turns::turned( array( 2, 3, 4, 1 ), 4 ) );
		self::assertSame( array( 2, 3 ), Turns::turned( array( 2, 3 ), 2 ) );
		self::assertSame( array( 2, 3 ), Turns::turned( array( 2, 3 ), 9 ) );
		self::assertSame( array(), Turns::turned( array(), 9 ) );
	}

	public function test_the_groups_that_went_are_known_before_and_after_the_first_turn_was_moved_on(): void {
		$weekly = array( 'repeat' => 'weekly', 'weekday' => 6, 'monthWeek' => 0 );
		// The 2nd was skipped, the group of the 9th missed its turn, and the 23rd was a special week.
		$stored  = array(
			'2027-01-02' => array( 'status' => 'cancelled', 'groupId' => 0, 'turnMovesOn' => true ),
			'2027-01-09' => array( 'status' => 'cancelled', 'groupId' => 0, 'turnMovesOn' => false ),
			'2027-01-16' => array( 'status' => 'scheduled', 'groupId' => 1, 'turnMovesOn' => false ),
		);
		$special = array( '2027-01-23' );
		$groups  = array( 1, 2, 3 );
		foreach ( array( '2026-12-26', '2027-01-02', '2027-01-09', '2027-01-16', '2027-01-23', '2027-01-30' ) as $day ) {
			$rolled = Turns::rolled( $weekly, '2026-12-26', $groups, $stored, $special, $day );
			self::assertSame( array( '2026-12-26' => 1, '2027-01-09' => 2, '2027-01-16' => 3, '2027-01-30' => 1 ), Turns::used( $weekly, $rolled['startDate'], $rolled['groups'], $stored, $special, '2026-12-26', '2027-01-30' ), $day );
			self::assertSame( array( '2027-01-16' => 3 ), Turns::used( $weekly, $rolled['startDate'], $rolled['groups'], $stored, $special, '2027-01-16', '2027-01-29' ), $day );
			self::assertSame( array(), Turns::used( $weekly, $rolled['startDate'], $rolled['groups'], $stored, $special, '2027-01-23', '2027-01-29' ), $day );
		}
		self::assertSame( array(), Turns::used( $weekly, '2026-12-26', array(), $stored, $special, '2026-12-26', '2027-01-30' ) );

		self::assertSame( 0, Turns::already_used( array( 1, 2, 3 ), array() ) );
		self::assertSame( 2, Turns::already_used( array( 1, 2, 3 ), array( 1, 2 ) ) );
		self::assertSame( 1, Turns::already_used( array( 2, 3 ), array( 1, 2 ) ), 'Group 1 was taken off, Group 2 went last.' );
		self::assertSame( 0, Turns::already_used( array( 1, 3, 2 ), array( 1, 2 ) ) );
		self::assertSame( 3, Turns::already_used( array( 1, 2 ), array( 1, 2, 1 ) ), 'Round and round.' );
	}

	public function test_stored_rows_are_read_as_they_count(): void {
		$rows = array(
			array( 'occurrence_date' => '2027-01-09', 'status' => 'cancelled', 'group_id' => '0', 'turn_moves_on' => '1' ),
			array( 'occurrence_date' => '2027-01-16', 'status' => 'cancelled', 'group_id' => '3', 'turn_moves_on' => '0' ),
			array( 'occurrence_date' => '2027-01-23', 'status' => 'scheduled', 'group_id' => '3', 'turn_moves_on' => '0' ),
			// A flag left on a date that is held again says nothing, and a group that is no longer active was not chosen.
			array( 'occurrence_date' => '2027-01-30', 'status' => 'scheduled', 'group_id' => '7', 'turn_moves_on' => '1' ),
			array( 'occurrence_date' => '2027-02-06', 'status' => 'cancelled', 'group_id' => '7', 'turn_moves_on' => '1' ),
			// A row read without the column, as from before schema 1.0.93.
			array( 'occurrence_date' => '2027-02-13', 'status' => 'cancelled', 'group_id' => '0' ),
		);
		self::assertSame(
			array(
				'2027-01-09' => array( 'status' => 'cancelled', 'groupId' => 0, 'turnMovesOn' => true ),
				'2027-01-16' => array( 'status' => 'cancelled', 'groupId' => 3, 'turnMovesOn' => false ),
				'2027-01-23' => array( 'status' => 'scheduled', 'groupId' => 3, 'turnMovesOn' => false ),
				'2027-01-30' => array( 'status' => 'scheduled', 'groupId' => 0, 'turnMovesOn' => false ),
				'2027-02-06' => array( 'status' => 'cancelled', 'groupId' => 0, 'turnMovesOn' => true ),
				'2027-02-13' => array( 'status' => 'cancelled', 'groupId' => 0, 'turnMovesOn' => false ),
			),
			Turns::stored( $rows, array( 1, 2, 3 ) )
		);
		self::assertSame( array(), Turns::stored( array(), array( 1 ) ) );
	}

	/**
	 * Many made-up meetings: the count is the number of earlier dates that use
	 * a turn, whatever range is asked, and rolling forward never changes a
	 * date to come.
	 */
	public function test_the_count_and_the_roll_agree_over_many_made_up_meetings(): void {
		mt_srand( 20270102 );
		$moved = 0;
		for ( $case = 0; $case < 1500; $case++ ) {
			$made = $this->made_up_meeting();
			$all  = Turns::dates( $made['pattern'], $made['start'], $made['groups'], $made['stored'], $made['special'], $made['start'], $made['to'] );
			$name = "case {$case}: " . json_encode( $made, JSON_THROW_ON_ERROR );

			// The rule itself, date by date.
			self::assertSame( Pattern::between( $made['pattern'], $made['start'], $made['to'] ), array_column( $all, 'date' ), $name );
			foreach ( $all as $index => $date ) {
				$row     = $made['stored'][ $date['date'] ] ?? null;
				$special = in_array( $date['date'], $made['special'], true );
				$used    = count( array_filter( array_slice( $all, 0, $index ), static fn( array $earlier ): bool => ! $earlier['movesOn'] ) );
				self::assertSame( $made['groups'][ $used % count( $made['groups'] ) ], $date['turnGroupId'], $name . ' ' . $date['date'] );
				self::assertSame( null === $row ? $special : 'cancelled' === $row['status'], 'none' !== $date['skipped'], $name . ' ' . $date['date'] );
				self::assertSame( null === $row ? $special : ( $row['turnMovesOn'] ?? false ), $date['movesOn'], $name . ' ' . $date['date'] );
				self::assertSame( ( $row['groupId'] ?? 0 ) > 0 ? $row['groupId'] : $date['turnGroupId'], $date['groupId'], $name . ' ' . $date['date'] );
			}

			// A later range gives the same dates as the whole.
			$from = $this->add_days( $made['start'], mt_rand( -20, 200 ) );
			$late = array_values( array_filter( $all, static fn( array $date ): bool => $date['date'] >= $from ) );
			self::assertSame( $late, Turns::dates( $made['pattern'], $made['start'], $made['groups'], $made['stored'], $made['special'], $from, $made['to'] ), $name . ' from ' . $from );

			// Rolled to that day, every date from then on keeps its group, also when only what is stored since then is read.
			$rolled = Turns::rolled( $made['pattern'], $made['start'], $made['groups'], $made['stored'], $made['special'], $from );
			$stored = array_filter( $made['stored'], static fn( string $date ): bool => $date >= $rolled['startDate'], ARRAY_FILTER_USE_KEY );
			self::assertTrue( Pattern::is_occurrence( $made['pattern'], $rolled['startDate'] ), $name . ' to ' . $from );
			self::assertGreaterThanOrEqual( $made['start'], $rolled['startDate'] );
			self::assertSame( $late, Turns::dates( $made['pattern'], $rolled['startDate'], $rolled['groups'], $stored, $made['special'], $rolled['startDate'], $made['to'] ), $name . ' to ' . $from );
			$moved += $rolled['groups'] !== $made['groups'] ? 1 : 0;

			// Rolled once more on the same day nothing changes, and in two steps it is the same as in one.
			self::assertSame( $rolled, Turns::rolled( $made['pattern'], $rolled['startDate'], $rolled['groups'], $stored, $made['special'], $from ), $name . ' to ' . $from );
			$later = $this->add_days( $from, mt_rand( 0, 60 ) );
			self::assertSame(
				Turns::rolled( $made['pattern'], $made['start'], $made['groups'], $made['stored'], $made['special'], $later ),
				Turns::rolled( $made['pattern'], $rolled['startDate'], $rolled['groups'], $stored, $made['special'], $later ),
				$name . ' to ' . $from . ' and ' . $later
			);

			// The stored list may hold deactivated groups: turned to the group that is due, its active groups are the rolled ones.
			$listed = $made['groups'];
			array_splice( $listed, mt_rand( 0, count( $listed ) ), 0, array( 90 ) );
			array_splice( $listed, mt_rand( 0, count( $listed ) ), 0, array( 91 ) );
			$turned = Turns::turned( $listed, $rolled['groups'][0] );
			self::assertSame( $rolled['groups'], array_values( array_intersect( $turned, $made['groups'] ) ), $name . ' to ' . $from );
		}
		self::assertGreaterThan( 500, $moved, 'The made-up meetings must really move the first group.' );
	}

	/**
	 * A meeting with a random pattern, list, stored dates and special weeks.
	 *
	 * @return array{pattern:array{repeat:string,weekday:int,monthWeek:int},start:string,to:string,groups:list<int>,stored:array<string,array{status:string,groupId?:int,turnMovesOn?:bool}>,special:list<string>}
	 */
	private function made_up_meeting(): array {
		$monthly = 0 === mt_rand( 0, 2 );
		$pattern = Pattern::make( $monthly ? 'monthly' : 'weekly', mt_rand( 1, 7 ), $monthly ? mt_rand( 1, 5 ) : 0 );
		$start   = Pattern::next_on_or_after( $pattern, $this->add_days( '2026-11-01', mt_rand( 0, 400 ) ) );
		$to      = $this->add_days( $start, $monthly ? 500 : 280 );
		$groups  = range( 1, 12 );
		shuffle( $groups );
		$groups  = array_slice( $groups, 0, mt_rand( 1, 12 ) );
		$stored  = array();
		$special = array();
		foreach ( Pattern::between( $pattern, $start, $to ) as $date ) {
			if ( 0 === mt_rand( 0, 6 ) ) {
				$special[] = $date;
			}
			switch ( mt_rand( 0, 7 ) ) {
				case 0:
					$stored[ $date ] = array( 'status' => 'scheduled' );
					break;
				case 1:
					$stored[ $date ] = array( 'status' => 'scheduled', 'groupId' => mt_rand( 1, 14 ) );
					break;
				case 2:
					$stored[ $date ] = array( 'status' => 'cancelled', 'turnMovesOn' => 0 === mt_rand( 0, 1 ) );
					break;
				case 3:
					$stored[ $date ] = array( 'status' => 'cancelled', 'groupId' => mt_rand( 1, 14 ), 'turnMovesOn' => 0 === mt_rand( 0, 1 ) );
					break;
			}
		}
		return compact( 'pattern', 'start', 'to', 'groups', 'stored', 'special' );
	}

	/**
	 * @param array<string,mixed> $case A fixture case.
	 * @return array{repeat:string,weekday:int,monthWeek:int}
	 */
	private function pattern( array $case ): array {
		return Pattern::make( $case['repeat'], $case['weekday'], $case['monthWeek'] );
	}

	private function add_days( string $date, int $days ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $date . ' 00:00:00 UTC' ) + 86400 * $days );
	}
}
