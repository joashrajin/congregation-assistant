<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Events;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Domain\Territories;
use PHPUnit\Framework\TestCase;

final class ListReadSafetyWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $result_calls = 0;
	public int $fail_on_result_call = 1;
	/** @var list<list<array<string,mixed>>> */
	public array $result_sets = array();

	public function prepare( string $query, mixed ...$args ): string {
		unset( $args );
		return $query;
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		unset( $query );
		return array( 1 );
	}

	/** @return list<array<string,mixed>>|null */
	public function get_results( string $query, mixed $output = null ): mixed {
		unset( $query, $output );
		++$this->result_calls;
		if ( $this->fail_on_result_call === $this->result_calls ) {
			$this->last_error = 'forced list read failure';
			return null;
		}
		return array_shift( $this->result_sets ) ?? array();
	}
}

final class ListReadSafetyTest extends TestCase {
	private mixed $original_wpdb;
	private int $original_user_id;
	private const USER_ID = 9971;

	protected function setUp(): void {
		$this->original_wpdb    = $GLOBALS['wpdb'];
		$this->original_user_id = (int) ( $GLOBALS['clm_test_current_user_id'] ?? 0 );
		$GLOBALS['wpdb']        = new ListReadSafetyWpdb();
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User(
			self::USER_ID,
			array(),
			array(
				'clm_access_console'         => true,
				'clm_manage_access'          => true,
				'clm_manage_territories'     => true,
				'clm_manage_meeting_program' => true,
				'clm_manage_public_talks'    => true,
				'clm_manage_support_roster' => true,
				'clm_view_group_members'     => true,
			)
		);
		$GLOBALS['clm_test_current_user_id'] = self::USER_ID;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->original_wpdb;
		$GLOBALS['clm_test_current_user_id'] = $this->original_user_id;
		unset( $GLOBALS['clm_test_users'][ self::USER_ID ] );
	}

	public function test_event_list_does_not_report_an_empty_calendar_after_a_database_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Congregation events could not be read safely.' );
		Events::list();
	}

	public function test_group_list_does_not_report_no_authorized_groups_after_a_database_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The authorized group list could not be read safely.' );
		Groups::all();
	}

	public function test_participant_list_does_not_report_no_authorized_people_after_a_database_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The authorized participant list could not be read safely.' );
		Participants::list( array() );
	}

	public function test_participant_directory_does_not_report_no_current_people_after_a_database_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The authorized participant list could not be read safely.' );
		Participants::list( array( 'directory' => true ) );
	}

	public function test_territory_list_does_not_report_no_authorized_territories_after_a_database_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The authorized territory list could not be read safely.' );
		Territories::list();
	}

	public function test_public_talk_list_does_not_report_an_empty_schedule_after_a_database_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Public talks could not be read safely.' );
		Public_Talks::list();
	}

	public function test_unfiltered_week_list_does_not_report_an_empty_schedule_after_a_database_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Meeting weeks could not be read safely.' );
		Schedule::weeks();
	}

	public function test_comparison_month_list_does_not_hide_a_database_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Schedule months could not be read safely.' );
		Schedule::comparison_months();
	}

	public function test_support_roster_does_not_report_no_weeks_after_a_database_error(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Support roster weeks could not be read safely.' );
		Support_Roster::list();
	}

	public function test_support_roster_does_not_report_empty_assignments_after_a_database_error(): void {
		$db                      = $GLOBALS['wpdb'];
		self::assertInstanceOf( ListReadSafetyWpdb::class, $db );
		$db->fail_on_result_call = 2;
		$db->result_sets[]       = array(
			array(
				'id'        => 'week-1',
				'week_date' => 'AUGUST 6',
				'month'     => 8,
				'year'      => 2030,
			),
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Support roster assignments could not be read safely.' );
		Support_Roster::list();
	}
}
