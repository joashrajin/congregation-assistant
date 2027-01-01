<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Maintenance;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Maintenance_Card_Export;
use CLM\OverseerSuite\Private_Media;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';

/**
 * The Due list, requests for helpers, deletion of a publisher and importing a
 * PDF for maintenance task cards, on the plugin's own tables and SQL (SqliteWpdb).
 */
final class MaintenanceRequestsTest extends TestCase {
	private const COORDINATOR = 994001;

	private const GLOBALS_USED = array( 'wpdb', 'clm_test_now', 'clm_test_ssl', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_uuid_counter', 'clm_test_options', 'clm_test_transients', 'clm_test_actions', 'clm_test_congregation_profile' );

	private SqliteWpdb $db;
	/** @var array<string,mixed> */
	private array $before = array();
	private string $memory;

	protected function setUp(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->memory = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', '-1' );
		$this->db                            = new SqliteWpdb();
		$GLOBALS['wpdb']                     = $this->db;
		$GLOBALS['clm_test_now']             = '2030-01-10 12:00:00';
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_uuid_counter']    = 1;
		$GLOBALS['clm_test_current_user_id'] = self::COORDINATOR;
		$caps                                = array( Capabilities::ROLE_COORDINATOR => true ) + array_fill_keys( Capabilities::all(), false );
		foreach ( Capabilities::coordinator_defaults() as $capability ) {
			$caps[ $capability ] = true;
		}
		$GLOBALS['clm_test_users'] = array( self::COORDINATOR => new WP_User( self::COORDINATOR, array( Capabilities::ROLE_COORDINATOR ), $caps ) );
		$this->forget();

		$this->put( 'groups', array( 'id' => 1, 'public_id' => 'g1', 'label' => 'Group 1', 'display_order' => 1 ) );
		$this->put( 'overseer_groups', array( 'user_id' => self::COORDINATOR, 'group_id' => 1, 'assigned_at' => '2020-01-01 00:00:00' ) );
		foreach ( array( 'p-khc' => 'Kevin', 'p-main' => 'Mary', 'p-elder' => 'Eli', 'p-help' => 'Hana' ) as $id => $first ) {
			$this->put( 'participants', array( 'id' => $id, 'group_id' => 1, 'first_name' => $first, 'last_name' => 'Test', 'gender' => 'M', 'is_elder' => 'p-elder' === $id ? 1 : 0 ) );
		}
		Maintenance::save_contacts( array( 'khcId' => 'p-khc' ) );
	}

	protected function tearDown(): void {
		ini_set( 'memory_limit', $this->memory );
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$this->forget();
	}

	public function test_a_waiting_request_stays_in_the_inbox_until_somebody_answers_it(): void {
		$task    = $this->task( 'p-main' );
		$request = $this->ask( $task, 'p-main' );

		self::assertSame( array( 'maintenance_helper_request' ), $this->kinds( 'p-khc' ) );
		self::assertSame( 0, Notifications::retire_closed_requests(), 'The hourly job leaves it.' );
		self::assertSame( array( 'maintenance_helper_request' ), $this->kinds( 'p-khc' ) );

		Maintenance::handle_helper_request( $request, array( 'decision' => 'approve', 'addHelperIds' => array( 'p-help' ) ), $this->as( 'p-khc' ) );
		self::assertSame( array(), $this->kinds( 'p-khc' ), 'Answered, so nobody is asked any more.' );
		self::assertSame( array( 'maintenance_assigned' ), $this->kinds( 'p-help' ) );
	}

	public function test_who_asked_for_helpers_is_told_the_answer(): void {
		$task    = $this->task( 'p-main' );
		$approve = $this->ask( $task, 'p-main' );
		$decline = $this->ask( $task, 'p-main' );
		Maintenance::handle_helper_request( $approve, array( 'decision' => 'approve', 'addHelperIds' => array( 'p-help' ) ), $this->as( 'p-khc' ) );
		Maintenance::handle_helper_request( $decline, array( 'decision' => 'decline' ), $this->as( 'p-khc' ) );

		$told = array_column( $this->inbox( 'p-main' ), null, 'title' );
		self::assertSame( 'Your request for helpers with maintenance task card “Example gate check” was approved. The card shows who helps now.', $told['Helper request approved']['body'] );
		self::assertSame( 'Your request for helpers with maintenance task card “Example gate check” was not approved.', $told['Helper request not approved']['body'] );
		foreach ( $told as $item ) {
			self::assertSame( array( 'maintenance_assigned', $task ), array( $item['kind'], $item['assignmentId'] ) );
		}
		self::assertSame( array( 'Added to maintenance task' ), array_column( $this->inbox( 'p-help' ), 'title' ) );
		$alert = (string) json_encode( Notifications::alert_for_participant( 'p-main' ) );
		self::assertStringNotContainsString( 'gate', $alert, 'The push text names no card and no answer.' );

		$own = $this->task( 'p-khc' );
		Maintenance::handle_helper_request( $this->ask( $own, 'p-khc' ), array( 'decision' => 'decline' ), $this->as( 'p-khc' ) );
		self::assertNotContains( 'Helper request not approved', array_column( $this->inbox( 'p-khc' ), 'title' ), 'Nobody is told their own answer.' );
	}

	public function test_a_cancelled_task_tells_its_team(): void {
		$task  = $this->task( 'p-main', array( 'p-help', 'p-khc' ) );
		$other = $this->task( 'p-main' );
		Notifications::mark_all_read( 'p-help' );
		Maintenance::cancel_assignment( $task, $this->as( 'p-khc' ) );

		self::assertSame( array(), $this->inbox( 'p-khc' ), 'Who cancelled it needs no message, and the old one is gone.' );
		$told = $this->inbox( 'p-help' );
		self::assertSame( array( 'Maintenance task cancelled' ), array_column( $told, 'title' ), 'The one that was read is gone too.' );
		self::assertSame( 'Your assignment to maintenance task card “Example gate check” was cancelled. You don’t need to do anything more for it.', $told[0]['body'] );
		self::assertSame( 'maintenance_assigned', $told[0]['kind'] );
		self::assertArrayNotHasKey( 'assignmentId', $told[0], 'There is nothing to open.' );

		$main = array_column( $this->inbox( 'p-main' ), 'assignmentId', 'title' );
		self::assertSame( array( 'Maintenance task assigned' => $other ), $main );
		self::assertContains( 'Maintenance task cancelled', array_column( $this->inbox( 'p-main' ), 'title' ) );
	}

	public function test_who_is_taken_off_a_team_is_told(): void {
		$task   = $this->task( 'p-main', array( 'p-help', 'p-khc' ) );
		$titles = fn ( string $who ): array => array_column( $this->inbox( $who ), 'title' );
		$save   = fn ( string $main, array $helpers ): array => Maintenance::update_assignment( $task, array( 'mainAssigneeId' => $main, 'helperIds' => $helpers ), $this->as( 'p-khc' ) );
		Notifications::mark_all_read( 'p-help' );

		$save( 'p-main', array( 'p-help', 'p-khc' ) );
		self::assertSame( array( array( 'Maintenance task assigned' ), array( 'Added to maintenance task' ) ), array( $titles( 'p-main' ), $titles( 'p-help' ) ), 'Nothing changed, so nobody is told again.' );

		$save( 'p-main', array( 'p-elder' ) );
		$save( 'p-main', array( 'p-elder' ) );
		$told = $this->inbox( 'p-help' );
		self::assertSame( array( 'Maintenance task changed' ), array_column( $told, 'title' ), 'The old one is gone, read or not.' );
		self::assertSame( array( 'maintenance_assigned', 'You are no longer on this task: maintenance task card “Example gate check”.' ), array( $told[0]['kind'], $told[0]['body'] ) );
		self::assertArrayNotHasKey( 'assignmentId', $told[0] );
		self::assertStringNotContainsString( 'gate', (string) json_encode( Notifications::alert_for_participant( 'p-help' ) ) );
		self::assertSame( array(), $titles( 'p-khc' ), 'Who changed it needs no message.' );
		self::assertSame( array( 'Added to maintenance task' ), $titles( 'p-elder' ) );
		self::assertSame( array( 'Maintenance task assigned' ), $titles( 'p-main' ), 'Still on it.' );

		// Another main assignee; the one before stays as a helper, so is not told that they are off.
		$save( 'p-elder', array( 'p-main' ) );
		self::assertNotContains( 'Maintenance task changed', array_merge( $titles( 'p-main' ), $titles( 'p-elder' ) ) );

		// Somebody who left is taken off without a message.
		$this->db->query( "UPDATE wp_clm_participants SET leave_date = '2030-01-05' WHERE id = 'p-main'" );
		$save( 'p-elder', array() );
		self::assertSame( array(), $titles( 'p-main' ) );
	}

	public function test_a_new_role_takes_the_place_of_the_old_one_in_the_inbox(): void {
		$task   = $this->task( 'p-main', array( 'p-help' ) );
		$titles = fn ( string $who ): array => array_column( $this->inbox( $who ), 'title' );
		$save   = fn ( string $main, string $helper ): array => Maintenance::update_assignment( $task, array( 'mainAssigneeId' => $main, 'helperIds' => array( $helper ) ), $this->as( 'p-khc' ) );
		Notifications::mark_all_read( 'p-main' );

		foreach ( array( array( 'p-help', 'p-main' ), array( 'p-main', 'p-help' ) ) as list( $main, $helper ) ) {
			$save( $main, $helper );
			self::assertSame( array( 'Maintenance task assigned' ), $titles( $main ), 'From helper to main assignee.' );
			self::assertSame( array( 'Added to maintenance task' ), $titles( $helper ), 'From main assignee to helper, read or not.' );
			$before = array( $this->inbox( $main ), $this->inbox( $helper ) );
			$save( $main, $helper );
			self::assertSame( $before, array( $this->inbox( $main ), $this->inbox( $helper ) ), 'Nothing changed.' );
		}
	}

	public function test_a_team_that_gives_its_task_to_another_congregation_is_told(): void {
		$GLOBALS['clm_test_congregation_profile'] = array( 'hallCongregations' => array( array( 'id' => 1, 'name' => 'Example East' ) ) );
		Congregation_Profile::reset();
		$task = $this->task( 'p-main', array( 'p-help' ) );
		Maintenance::update_assignment( $task, array( 'congregationId' => 1 ), $this->as( 'p-khc' ) );
		foreach ( array( 'p-main', 'p-help' ) as $who ) {
			self::assertSame( array( 'Maintenance task changed' ), array_column( $this->inbox( $who ), 'title' ) );
		}
	}

	public function test_a_message_names_the_assignment_it_is_about(): void {
		$task = $this->task( 'p-main' );
		self::assertSame( $task, $this->inbox( 'p-main' )[0]['assignmentId'] );
		$this->ask( $task, 'p-main' );
		self::assertSame( array( 'maintenance_helper_request' => $task ), array_column( $this->inbox( 'p-khc' ), 'assignmentId', 'kind' ) );
		Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-09' ), $this->as( 'p-main' ) );
		self::assertSame( array( 'maintenance_completed' => $task ), array_column( $this->inbox( 'p-khc' ), 'assignmentId', 'kind' ) );
		$this->card( array( 1 ) );
		Maintenance::send_due_reminders();
		self::assertSame( array( 'maintenance_completed' => $task ), array_column( $this->inbox( 'p-khc' ), 'assignmentId', 'kind' ), 'The monthly reminder is about no single card.' );
	}

	public function test_a_task_that_is_done_or_cancelled_asks_for_nobody(): void {
		$done    = $this->task( 'p-main' );
		$request = $this->ask( $done, 'p-main' );
		Maintenance::submit_completion( $done, array( 'completedDate' => '2030-01-09' ), $this->as( 'p-main' ) );
		self::assertSame( array( 'maintenance_completed' ), $this->kinds( 'p-khc' ) );
		self::assertSame( 409, $this->refusal( fn () => Maintenance::handle_helper_request( $request, array( 'decision' => 'approve' ), $this->as( 'p-khc' ) ) )->status() );

		$cancelled = $this->task( 'p-main' );
		$this->ask( $cancelled, 'p-main' );
		Maintenance::cancel_assignment( $cancelled, $this->as( 'p-khc' ) );
		self::assertSame( array(), Maintenance::console()['openRequests'] );
	}

	public function test_one_task_cannot_fill_the_inbox_with_requests(): void {
		$task = $this->task( 'p-main' );
		for ( $sent = 0; $sent < Maintenance::MAX_OPEN_REQUESTS; $sent++ ) {
			$this->ask( $task, 'p-main' );
		}
		self::assertSame( 'too_many_requests_open', $this->refusal( fn () => $this->ask( $task, 'p-main' ) )->error_code() );
	}

	public function test_a_deleted_publisher_leaves_no_trace(): void {
		$task = $this->task( 'p-main', array( 'p-help' ) );
		Maintenance::update_checklist_item( $task, array( 'itemId' => 's1-i1', 'status' => 'done' ), $this->as( 'p-help' ) );
		$other = $this->task( 'p-elder' );
		Maintenance::create_helper_request( $other, array( 'requestedParticipantIds' => array( 'p-help' ) ), $this->as( 'p-elder' ) );
		$this->ask( $task, 'p-main' );

		Maintenance::delete_for_participant( 'p-help' );
		Maintenance::delete_for_participant( 'p-main' );
		$left = (string) json_encode( array( $this->db->get_results( 'SELECT * FROM wp_clm_maintenance_assignments' ), $this->db->get_results( 'SELECT * FROM wp_clm_maintenance_helper_requests' ) ) );
		self::assertStringNotContainsString( 'p-help', $left );
		self::assertStringNotContainsString( 'p-main', $left );
		self::assertStringContainsString( '\"status\":\"done\"', str_replace( '\\\\', '\\', $left ), 'The tick itself stays.' );
		self::assertCount( 1, $this->kinds( 'p-khc' ), 'Only the elder’s request still waits.' );
	}

	public function test_deleting_a_publisher_stops_when_a_trace_cannot_be_removed(): void {
		$this->task( 'p-main', array( 'p-help' ) );
		$this->db->failWritesTo = 'maintenance_assignments';
		$this->expectException( RuntimeException::class );
		Maintenance::delete_for_participant( 'p-help' );
	}

	public function test_finished_tasks_go_after_the_retention_time_recorded_or_not(): void {
		$old = $this->task( 'p-main' );
		Maintenance::submit_completion( $old, array( 'completedDate' => '2027-01-09' ), $this->as( 'p-main' ) );
		$open = $this->task( 'p-main' );
		$this->db->query( "UPDATE wp_clm_maintenance_assignments SET updated_at = '2020-01-09 00:00:00'" );
		self::assertSame( 1, Maintenance::purge_retention() );
		self::assertSame( array( $open ), $this->db->get_col( 'SELECT id FROM wp_clm_maintenance_assignments' ) );
	}

	/** Notice files moved to the database, so a host may have no private folder. */
	public function test_without_a_private_folder_a_card_is_imported_without_its_pdf(): void {
		self::assertFalse( defined( 'CLM_PRIVATE_MEDIA_PATH' ) );
		self::assertFalse( Private_Media::maintenance_configuration()['enabled'] );
		$result = Maintenance::import_cards_batch(
			array(
				'cards' => array(
					array(
						'title'           => 'Garden tap check',
						'checklist'       => array( array( 'heading' => 'EXAMPLE', 'items' => array( 'Turn the tap on and off.' ) ) ),
						'sourcePdfBase64' => base64_encode( "%PDF-1.7\n1 0 obj\n<< >>\nendobj\n%%EOF" ),
						'fileName'        => 'garden-tap.pdf',
					),
				),
			),
			Maintenance::wp_actor()
		);
		self::assertSame( array( 1, 0 ), array( $result['created'], $result['pdfsStored'] ) );
		self::assertNotNull( $result['pdfNotice'] );
	}

	public function test_a_card_changed_meanwhile_is_not_overwritten(): void {
		$card = Maintenance::save_card( array( 'title' => 'Garden tap check' ), null, Maintenance::wp_actor() );
		$from = count( $this->db->statements );
		Maintenance::save_card( array( 'title' => 'Garden taps and hoses', 'rowVersion' => $card['rowVersion'] ), $card['id'], Maintenance::wp_actor() );
		Maintenance::set_card_active( $card['id'], false, Maintenance::wp_actor() );
		$locks = array_filter( array_slice( $this->db->statements, $from ), static fn ( string $sql ): bool => str_contains( $sql, 'wp_clm_maintenance_cards' ) && str_contains( $sql, 'FOR UPDATE' ) );
		self::assertCount( 2, $locks, 'Both read the version under a lock.' );
		self::assertSame( 409, $this->refusal( static fn () => Maintenance::save_card( array( 'title' => 'Old', 'rowVersion' => $card['rowVersion'] ), $card['id'], Maintenance::wp_actor() ) )->status() );
	}

	public function test_a_planned_month_that_was_not_done_stays_due_until_the_card_is_done(): void {
		$card = $this->card( array( 2, 5, 8 ) );
		self::assertSame( array(), $this->due(), 'Planned for February, and it is January.' );

		$this->month( '2030-02' );
		self::assertSame( array( array( 'Garden tap check', '2030-02', false ) ), $this->due() );
		$this->month( '2030-04' );
		self::assertSame( array( array( 'Garden tap check', '2030-02', true ) ), $this->due() );
		$this->month( '2030-09' );
		self::assertSame( array( array( 'Garden tap check', '2030-02', true ) ), $this->due(), 'The oldest month, once for the card.' );

		$task = $this->give( $card, '2030-09' );
		self::assertSame( array( array( 'Garden tap check', '2030-02', true ) ), $this->due(), 'Somebody works on it, and it is still overdue.' );
		self::assertSame( $task, Maintenance::console()['dueCards'][0]['assignmentId'] );
		Maintenance::cancel_assignment( $task, $this->as( 'p-khc' ) );
		self::assertNull( Maintenance::console()['dueCards'][0]['assignmentId'], 'Cancelled, so nobody has it.' );
		$task = $this->give( $card, '2030-09' );
		Maintenance::submit_completion( $task, array( 'completedDate' => '2030-09-09' ), $this->as( 'p-main' ) );
		self::assertSame( array(), $this->due(), 'Done once, so the months before it are settled too.' );
		$this->month( '2031-02' );
		self::assertSame( array( array( 'Garden tap check', '2031-02', false ) ), $this->due() );
	}

	public function test_doing_the_card_for_an_older_month_leaves_the_later_ones(): void {
		$card = $this->card( range( 1, 12 ) );
		$this->month( '2030-03' );
		Maintenance::submit_completion( $this->give( $card, '2030-02' ), array( 'completedDate' => '2030-03-05' ), $this->as( 'p-main' ) );
		self::assertSame( array( array( 'Garden tap check', '2030-03', false ) ), $this->due() );
	}

	public function test_a_card_is_not_overdue_for_months_before_it_was_there(): void {
		$this->month( '2030-06' );
		$card = $this->card( array( 2, 5, 9 ) );
		self::assertSame( array(), $this->due(), 'February and May were before the card.' );

		// Months added to the plan later, and months while it was archived, do not count either.
		$this->save( $card, array( 1, 3, 9 ) );
		self::assertSame( array(), $this->due() );
		Maintenance::set_card_active( $card, false, Maintenance::wp_actor() );
		$this->month( '2030-11' );
		Maintenance::set_card_active( $card, true, Maintenance::wp_actor() );
		self::assertSame( array(), $this->due(), 'September passed while it was archived.' );
		$this->month( '2031-01' );
		self::assertSame( array( array( 'Garden tap check', '2031-01', false ) ), $this->due() );

		// What is overdue already stays so when the plan changes.
		$this->month( '2031-02' );
		$this->save( $card, array( 1, 8 ) );
		self::assertSame( array( array( 'Garden tap check', '2031-01', true ) ), $this->due() );
	}

	public function test_a_month_added_to_the_plan_of_a_waiting_card_is_not_overdue(): void {
		$card = $this->card( array() );
		$this->month( '2030-04' );
		self::assertSame( array( array( 'Garden tap check', '2030-01', true ) ), $this->due() );
		$this->save( $card, array( 3 ) );
		self::assertSame( array(), $this->due(), 'March was added in April.' );
		$this->month( '2031-03' );
		self::assertSame( array( array( 'Garden tap check', '2031-03', false ) ), $this->due() );

		// Taking the oldest waiting month out of the plan leaves the next one waiting.
		$other = $this->card( array( 3, 4 ), 12, 'Example gate check' );
		$this->skip( $card, '2031-03' );
		$this->month( '2031-05' );
		Maintenance::save_card( array( 'title' => 'Example gate check', 'scheduledMonths' => array( 1, 4 ) ), $other, Maintenance::wp_actor() );
		self::assertSame( array( array( 'Example gate check', '2031-04', true ) ), $this->due() );
	}

	public function test_a_card_given_out_for_a_past_month_and_not_done_is_overdue(): void {
		$card = $this->card( array( 1, 2, 3 ) );
		$task = $this->give( $card, '2030-01' );
		self::assertSame( array(), $this->due(), 'Somebody has it for this month.' );
		$this->month( '2030-03' );
		self::assertSame( array( array( 'Garden tap check', '2030-01', true ) ), $this->due() );
		$due = Maintenance::console()['dueCards'][0];
		self::assertSame( array( 'Mary Test', $task ), array( $due['assignedTo'], $due['assignmentId'] ) );
		self::assertSame( 1, Maintenance::send_due_reminders() );
		$this->skip( $card, '2030-01' );
		self::assertSame( array( array( 'Garden tap check', '2030-02', true ) ), $this->due() );
		Maintenance::submit_completion( $task, array( 'completedDate' => '2030-03-09' ), $this->as( 'p-main' ) );
		self::assertSame( array( array( 'Garden tap check', '2030-02', true ) ), $this->due() );
		self::assertNull( Maintenance::console()['dueCards'][0]['assignedTo'] );
	}

	public function test_a_card_nobody_has_any_more_is_due_again(): void {
		$card = $this->card( array( 1 ) );
		$task = $this->give( $card, '2030-01' );
		$this->ask( $task, 'p-main' );
		$this->db->query( "UPDATE wp_clm_participants SET leave_date = '2030-01-05' WHERE id = 'p-main'" );
		$due = Maintenance::console()['dueCards'];
		self::assertSame( array( $card, null, null ), array( $due[0]['cardId'], $due[0]['assignedTo'], $due[0]['assignmentId'] ) );

		// Giving it to somebody else takes the place of the old assignment.
		$next = Maintenance::create_assignment( array( 'cardId' => $card, 'mainAssigneeId' => 'p-elder', 'scheduledMonth' => '2030-01' ), Maintenance::wp_actor() )['id'];
		self::assertSame( array(), $this->due() );
		self::assertSame( 'cancelled', $this->task_status( $task ) );
		self::assertSame( array(), Maintenance::console()['openRequests'] );

		// A deleted publisher leaves the card free as well.
		Maintenance::delete_for_participant( 'p-elder' );
		self::assertSame( 'cancelled', $this->task_status( $next ) );
		self::assertSame( array( array( 'Garden tap check', '2030-01', false ) ), $this->due() );
	}

	public function test_a_card_is_given_out_once_a_month_and_never_from_the_archive(): void {
		$card = $this->card( array( 1, 2 ) );
		$from = count( $this->db->statements );
		$this->give( $card, '2030-01' );
		self::assertNotSame( array(), array_filter( array_slice( $this->db->statements, $from ), static fn ( string $sql ): bool => str_contains( $sql, 'wp_clm_maintenance_cards' ) && str_contains( $sql, 'FOR UPDATE' ) ) );
		$again = $this->refusal( fn () => Maintenance::create_assignment( array( 'cardId' => $card, 'mainAssigneeId' => 'p-elder', 'scheduledMonth' => '2030-01' ), Maintenance::wp_actor() ) );
		self::assertSame( array( 409, 'already_assigned' ), array( $again->status(), $again->error_code() ) );
		self::assertStringContainsString( 'Mary Test already has this task card for January 2030.', $again->getMessage() );
		self::assertCount( 1, Maintenance::console()['assignments'] );
		$this->give( $card, '2030-02' );
		Maintenance::set_card_active( $card, false, Maintenance::wp_actor() );
		self::assertSame( 'card_archived', $this->refusal( fn () => $this->give( $card, '2030-03' ) )->error_code() );
	}

	public function test_an_assignment_cannot_move_to_a_month_somebody_has(): void {
		$card = $this->card( array( 3, 9 ) );
		$this->give( $card, '2030-03' );
		$later = Maintenance::create_assignment( array( 'cardId' => $card, 'mainAssigneeId' => 'p-elder', 'scheduledMonth' => '2030-09' ), Maintenance::wp_actor() )['id'];
		$move  = static fn ( array $to ): array => Maintenance::update_assignment( $later, $to, Maintenance::wp_actor() );
		$from  = count( $this->db->statements );
		$taken = $this->refusal( static fn () => $move( array( 'scheduledMonth' => '2030-03' ) ) );
		self::assertSame( array( 409, 'already_assigned' ), array( $taken->status(), $taken->error_code() ) );
		self::assertStringContainsString( 'Mary Test already has this task card for March 2030.', $taken->getMessage() );
		self::assertNotSame( array(), array_filter( array_slice( $this->db->statements, $from ), static fn ( string $sql ): bool => str_contains( $sql, 'wp_clm_maintenance_cards' ) && str_contains( $sql, 'FOR UPDATE' ) ) );
		self::assertSame( 'already_assigned', $this->refusal( static fn () => $move( array( 'scheduledMonth' => null, 'dueDate' => '2030-03-20' ) ) )->error_code(), 'Without a planned month the due date says it.' );
		self::assertSame( '2030-09', $move( array( 'scheduledMonth' => '2030-09', 'helperIds' => array( 'p-help' ) ) )['scheduledMonth'], 'Its own month is free.' );
		self::assertSame( '2030-10', $move( array( 'scheduledMonth' => '2030-10' ) )['scheduledMonth'] );
	}

	public function test_a_team_changed_after_the_card_was_done_gets_no_message(): void {
		$task = $this->task( 'p-main', array( 'p-elder' ) );
		Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-10' ), $this->as( 'p-main' ) );
		$before = count( $this->inbox( 'p-help' ) ) + count( $this->inbox( 'p-elder' ) );
		$saved  = Maintenance::update_assignment( $task, array( 'helperIds' => array( 'p-help' ) ), Maintenance::wp_actor() );
		self::assertSame( array( 'p-help' ), array_column( $saved['helpers'], 'participantId' ) );
		self::assertSame( array(), $this->inbox( 'p-help' ) );
		self::assertNotContains( 'maintenance_removed', array_column( $this->inbox( 'p-elder' ), 'kind' ) );
		self::assertLessThanOrEqual( $before, count( $this->inbox( 'p-elder' ) ) );
	}

	public function test_an_open_card_stays_in_the_apps_however_many_came_after_it(): void {
		$old  = $this->task( 'p-khc' );
		$wait = $this->task( 'p-main' );
		$this->ask( $wait, 'p-main' );
		$done = $this->task( 'p-khc' );
		Maintenance::submit_completion( $done, array( 'completedDate' => '2030-01-10' ), $this->as( 'p-khc' ) );
		$this->db->query( "UPDATE wp_clm_maintenance_assignments SET created_at = '2029-01-01 00:00:00'" );
		$row = $this->db->get_results( "SELECT * FROM wp_clm_maintenance_assignments WHERE id = '{$wait}'" )[0];
		for ( $n = 0; $n < 201; $n++ ) {
			$this->db->insert( 'wp_clm_maintenance_assignments', array( 'id' => "filler-{$n}", 'status' => 'recorded', 'created_at' => '2029-06-01 00:00:00' ) + $row );
		}
		$see     = Maintenance::mobile_overview( array( 'mode' => 'participant', 'participant_id' => 'p-khc', 'wp_user_id' => 0 ) );
		$managed = array_column( $see['managedAssignments'], 'id' );
		self::assertContains( $old, $managed );
		self::assertContains( $wait, $managed );
		self::assertSame( $managed, array_values( array_unique( $managed ) ) );
		self::assertEqualsCanonicalizing( array( $old, $done ), array_column( $see['myAssignments'], 'id' ) );
		self::assertCount( 1, $see['openRequests'] );
	}

	public function test_an_archived_card_stays_archived_when_it_is_edited(): void {
		$card = $this->card( array( 1 ) );
		Maintenance::set_card_active( $card, false, Maintenance::wp_actor() );
		$this->save( $card, array( 1 ) );
		self::assertSame( array( false ), array_column( Maintenance::console()['cards'], 'active' ) );
		self::assertSame( array(), $this->due() );
	}

	public function test_an_import_keeps_what_changed_since_it_began(): void {
		$actor = Maintenance::wp_actor();
		$card  = $this->card( array( 1 ) );
		$other = $this->card( array( 1 ), 12, 'Example gate check' );
		// While the first card is written, somebody else skips a month of the second.
		$this->db->before_query = function ( string $sql ) use ( $other ): void {
			if ( str_contains( $sql, 'UPDATE' ) && str_contains( $sql, 'Garden taps' ) ) {
				$this->db->before_query = null;
				$this->db->query( "UPDATE wp_clm_maintenance_cards SET plan_settled_month = '2030-01', row_version = 7 WHERE id = '{$other}'" );
			}
		};
		Maintenance::import_cards_batch( array( 'cards' => array( array( 'title' => 'Garden taps', 'targetCardId' => $card ), array( 'title' => 'Example gate check', 'targetCardId' => $other ) ) ), $actor );
		$row = $this->db->get_results( "SELECT plan_settled_month, row_version FROM wp_clm_maintenance_cards WHERE id = '{$other}'" )[0];
		self::assertSame( array( '2030-01', 8 ), array( $row['plan_settled_month'], (int) $row['row_version'] ) );
	}

	public function test_a_card_cannot_be_done_in_the_future(): void {
		$task = $this->task( 'p-main' );
		self::assertSame( 'completed_in_future', $this->refusal( fn () => Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-11' ), $this->as( 'p-main' ) ) )->error_code() );
		self::assertSame( 'completed', Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-10' ), $this->as( 'p-main' ) )['status'] );
	}

	public function test_an_old_page_does_not_put_a_former_contact_back(): void {
		$old = Maintenance::contacts()['updatedAt'];
		$new = Maintenance::save_contacts( array( 'khcId' => 'p-elder', 'assistantId' => null, 'expectedUpdatedAt' => $old ) );
		self::assertNotSame( $old, $new['updatedAt'], 'Also within one second.' );
		self::assertSame( 'stale_version', $this->refusal( static fn () => Maintenance::save_contacts( array( 'khcId' => 'p-khc', 'assistantId' => 'p-help', 'expectedUpdatedAt' => $old ) ) )->error_code() );
		$added = Maintenance::save_contacts( array( 'assistantId' => 'p-help', 'expectedUpdatedAt' => $new['updatedAt'] ) );
		self::assertSame( array( 'p-elder', 'p-help' ), array( $added['khcId'], $added['assistantId'] ), 'Who is not sent stays.' );
		self::assertSame( 'contacts_must_differ', $this->refusal( static fn () => Maintenance::save_contacts( array( 'khcId' => 'p-help' ) ) )->error_code() );
	}

	public function test_an_imported_card_with_another_code_is_a_card_of_its_own(): void {
		$old = Maintenance::save_card( array( 'title' => 'Garden tap check', 'code' => 'EX-09' ), null, Maintenance::wp_actor() )['id'];
		Maintenance::set_card_active( $old, false, Maintenance::wp_actor() );
		$import = static fn ( string ...$codes ): array => Maintenance::import_cards_batch( array( 'cards' => array_map( static fn ( string $code ): array => array( 'title' => 'Garden tap check', 'code' => $code ), $codes ) ), Maintenance::wp_actor() );
		$first  = $import( 'EX-01', 'EX-02' );
		self::assertSame( array( 2, 0 ), array( $first['created'], $first['updated'] ) );
		$cards = array_column( Maintenance::console()['cards'], 'active', 'code' );
		ksort( $cards );
		self::assertSame( array( 'EX-01' => true, 'EX-02' => true, 'EX-09' => false ), $cards, 'The archived one is left alone.' );
		$second = $import( 'EX-02', '' );
		self::assertSame( array( 0, 2 ), array( $second['created'], $second['updated'] ) );
		self::assertSame( array_reverse( array_column( $first['results'], 'cardId' ) ), array_column( $second['results'], 'cardId' ), 'Without a code the title counts.' );
	}

	public function test_a_card_without_planned_months_comes_round_by_its_frequency(): void {
		$card = $this->card( array(), 6 );
		self::assertSame( array( array( 'Garden tap check', '2030-01', false ) ), $this->due() );
		Maintenance::submit_completion( $this->give( $card, '2030-01' ), array( 'completedDate' => '2030-01-09' ), $this->as( 'p-main' ) );
		self::assertSame( array(), $this->due() );
		$this->month( '2030-08' );
		self::assertSame( array( array( 'Garden tap check', '2030-07', true ) ), $this->due() );
		$this->skip( $card, '2030-07' );
		self::assertSame( array(), $this->due() );
		$this->month( '2031-01' );
		self::assertSame( array( array( 'Garden tap check', '2031-01', false ) ), $this->due() );
	}

	public function test_a_manager_skips_the_oldest_waiting_month(): void {
		$card = $this->card( array( 2, 3 ) );
		$this->month( '2030-03' );
		self::assertSame( 403, $this->refusal( fn () => Maintenance::skip_month( $card, array( 'month' => '2030-02' ), $this->as( 'p-main' ) ) )->status() );
		self::assertSame( 422, $this->refusal( fn () => Maintenance::skip_month( $card, array(), $this->as( 'p-khc' ) ) )->status() );
		self::assertSame( 422, $this->refusal( fn () => Maintenance::skip_month( $card, array( 'month' => '2030-13' ), $this->as( 'p-khc' ) ) )->status() );
		self::assertSame( 'month_not_due', $this->refusal( fn () => $this->skip( $card, '2030-03' ) )->error_code(), 'February comes first.' );
		self::assertSame( 'stale_version', $this->refusal( fn () => Maintenance::skip_month( $card, array( 'month' => '2030-02', 'rowVersion' => 9 ), $this->as( 'p-khc' ) ) )->error_code() );

		$saved = Maintenance::skip_month( $card, array( 'month' => '2030-02', 'rowVersion' => 1 ), $this->as( 'p-khc' ) );
		self::assertSame( 2, $saved['rowVersion'] );
		self::assertSame( array( array( 'Garden tap check', '2030-03', false ) ), $this->due() );
		$again = $this->refusal( fn () => Maintenance::skip_month( $card, array( 'month' => '2030-02', 'rowVersion' => 1 ), $this->as( 'p-khc' ) ) );
		self::assertSame( 'month_not_due', $again->error_code(), 'A second tap does not skip March.' );
		self::assertSame( 'This task card is not waiting for February 2030 any more. The newest version is shown now.', $again->getMessage() );
		$this->give( $card, '2030-03' );
		self::assertSame( 'month_not_due', $this->refusal( fn () => $this->skip( $card, '2030-03' ) )->error_code(), 'Somebody works on it.' );
	}

	public function test_the_yearly_plan_says_which_month_was_skipped(): void {
		$card = $this->card( array( 2, 3, 5 ) );
		$plan = static fn ( int $year ): array => Maintenance::yearly_schedule( $year, Maintenance::wp_actor() );
		$row  = static fn ( int $year ): array => array_merge( ...array_column( $plan( $year )['categories'], 'cards' ) )[0];
		self::assertSame( array(), $row( 2030 )['skippedMonths'] );
		$this->month( '2030-04' );
		$late = $this->give( $card, '2030-03' );
		$this->skip( $card, '2030-02' );
		$this->skip( $card, '2030-03' );
		Maintenance::submit_completion( $late, array( 'completedDate' => '2030-04-09' ), $this->as( 'p-main' ) );

		self::assertSame( array( array( 2, 3, 5 ), array( 2 ) ), array( $row( 2030 )['scheduledMonths'], $row( 2030 )['skippedMonths'] ), 'March was done after all.' );
		self::assertSame( array( 3 => 'completed' ), (array) $row( 2030 )['monthStates'] );
		self::assertSame( array(), $row( 2031 )['skippedMonths'] );
		$html = Maintenance_Card_Export::yearly_schedule_html( $plan( 2030 ) );
		self::assertStringContainsString( '&ndash; skipped', $html );
		self::assertStringContainsString( '<td class="month"></td><td class="month">&ndash;</td><td class="month">&#10003;</td><td class="month"></td><td class="month">&#9744;</td>', $html );
	}

	public function test_two_cards_cannot_have_one_code(): void {
		$actor = Maintenance::wp_actor();
		$first = Maintenance::save_card( array( 'title' => 'Garden tap check', 'code' => 'EX-01' ), null, $actor );
		$other = Maintenance::save_card( array( 'title' => 'Example gate check', 'code' => 'EX-02' ), null, $actor );
		Maintenance::set_card_active( $first['id'], false, $actor );
		$from = count( $this->db->statements );
		foreach ( array( null, $other['id'] ) as $card ) {
			$taken = $this->refusal( static fn () => Maintenance::save_card( array( 'title' => 'Example window check', 'code' => ' ex-01 ' ), $card, $actor ) );
			self::assertSame( array( 409, 'card_exists' ), array( $taken->status(), $taken->error_code() ) );
			self::assertSame( 'Another card already has this code. Change the code.', $taken->getMessage(), 'There is nothing to replace by hand.' );
		}
		$locks = array_filter( array_slice( $this->db->statements, $from ), static fn ( string $sql ): bool => str_contains( $sql, 'wp_clm_maintenance_cards' ) && ! str_contains( $sql, 'WHERE' ) && str_contains( $sql, 'FOR UPDATE' ) );
		self::assertCount( 2, $locks, 'All cards are locked while the code is checked.' );
		self::assertSame( 'Garden taps', Maintenance::save_card( array( 'title' => 'Garden taps', 'code' => 'ex-01' ), $first['id'], $actor )['title'], 'The card itself may keep it.' );
		Maintenance::save_card( array( 'title' => 'No code' ), null, $actor );
		Maintenance::save_card( array( 'title' => 'No code either' ), null, $actor );
		self::assertCount( 4, Maintenance::console()['cards'] );
	}

	public function test_the_monthly_reminder_counts_overdue_cards(): void {
		$this->card( array( 2 ) );
		$this->card( array( 4 ), 12, 'Example frame dusting' );
		$this->month( '2030-04' );
		self::assertSame( 2, Maintenance::send_due_reminders() );
		$items = Notifications::list_for_participant( 'p-khc' )['items'];
		self::assertSame( '2 maintenance task cards are due for April 2030, 1 of them overdue.', $items[0]['body'] );
		$this->month( '2030-05' );
		self::assertSame( 2, Maintenance::send_due_reminders(), 'Next month again, though nothing is planned for it.' );
	}

	public function test_a_card_done_long_ago_is_not_overdue_after_the_cleanup(): void {
		$card = $this->card( array(), 36 );
		Maintenance::submit_completion( $this->give( $card, '2030-01' ), array( 'completedDate' => '2030-01-09' ), $this->as( 'p-main' ) );
		$planned = $this->card( array( 1 ), 12, 'Example frame dusting' );
		Maintenance::submit_completion( $this->give( $planned, '2030-01' ), array( 'completedDate' => '2030-01-09' ), $this->as( 'p-main' ) );
		$this->db->query( "UPDATE wp_clm_maintenance_assignments SET updated_at = '2020-01-09 00:00:00'" );
		self::assertSame( 2, Maintenance::purge_retention() );
		$this->month( '2030-12' );
		self::assertSame( array(), $this->due() );
		$this->month( '2033-01' );
		self::assertSame( array( array( 'Example frame dusting', '2031-01', true ), array( 'Garden tap check', '2033-01', false ) ), $this->due() );
	}

	public function test_after_a_card_is_reported_done_only_a_manager_changes_its_ticks(): void {
		$task = $this->task( 'p-main', array( 'p-help' ) );
		Maintenance::update_checklist_item( $task, array( 'itemId' => 's1-i1', 'status' => 'done' ), $this->as( 'p-help' ) );
		$done = Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-09' ), $this->as( 'p-main' ) );
		self::assertFalse( $done['canTickChecklist'] );
		foreach ( array( 'p-main', 'p-help' ) as $who ) {
			self::assertSame( 'assignment_completed', $this->refusal( fn () => Maintenance::update_checklist_item( $task, array( 'itemId' => 's1-i1', 'status' => '' ), $this->as( $who ) ) )->error_code() );
		}
		$changed = Maintenance::update_checklist_item( $task, array( 'itemId' => 's1-i1', 'status' => 'na' ), $this->as( 'p-khc' ) );
		self::assertTrue( $changed['canTickChecklist'] );
		self::assertSame( array( 'completed', 'na' ), array( $changed['status'], ( (array) $changed['checklistState'] )['s1-i1']['status'] ) );
		Maintenance::mark_recorded( $task, $this->as( 'p-khc' ) );
		self::assertSame( 'assignment_locked', $this->refusal( fn () => Maintenance::update_checklist_item( $task, array( 'itemId' => 's1-i1', 'status' => '' ), $this->as( 'p-khc' ) ) )->error_code() );
	}

	public function test_names_somebody_asked_for_are_not_shown_to_the_helpers(): void {
		$task = $this->task( 'p-elder', array( 'p-help' ) );
		Maintenance::create_helper_request( $task, array( 'requestedParticipantIds' => array( 'p-main' ) ), $this->as( 'p-elder' ) );
		$see = static fn ( string $who ): array => Maintenance::mobile_overview( array( 'mode' => 'participant', 'participant_id' => $who, 'wp_user_id' => 0 ) );
		self::assertSame( array(), $see( 'p-help' )['myAssignments'][0]['helperRequests'] );
		self::assertCount( 1, $see( 'p-elder' )['myAssignments'][0]['helperRequests'] );
		self::assertCount( 1, $see( 'p-khc' )['managedAssignments'][0]['helperRequests'] );
		self::assertSame( 'Kevin Test', $see( 'p-help' )['contacts']['khcName'] );
		self::assertNull( $see( 'p-main' )['contacts']['khcName'], 'No task card, so nothing to see.' );
	}

	public function test_an_old_page_cannot_cancel_or_replace_what_was_reported_done(): void {
		$task = $this->task( 'p-main' );
		$old  = 1;
		$done = Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-09', 'repairNotes' => 'The valve leaks.', 'rowVersion' => $old ), $this->as( 'p-main' ) );
		$tell = fn ( callable $do ): string => $this->refusal( $do )->status() . ' ' . $this->refusal( $do )->error_code();

		self::assertSame( '409 assignment_completed', $tell( fn () => Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-10', 'rowVersion' => $old ), $this->as( 'p-khc' ) ) ) );
		self::assertSame( '409 stale_version', $tell( fn () => Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-10', 'rowVersion' => $old ), $this->as( 'p-main' ) ) ), 'It was nobody else.' );
		self::assertSame( '409 assignment_completed', $tell( fn () => Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-10' ), $this->as( 'p-khc' ) ) ) );
		self::assertSame( '409 assignment_completed', $tell( fn () => Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-10' ), Maintenance::wp_actor() ) ), 'An account without a publisher is somebody else too.' );
		self::assertSame( '409 assignment_completed', $tell( fn () => Maintenance::cancel_assignment( $task, $this->as( 'p-khc' ), array( 'rowVersion' => $old ) ) ) );
		self::assertSame( '409 assignment_completed', $tell( fn () => Maintenance::cancel_assignment( $task, $this->as( 'p-khc' ) ) ) );
		self::assertSame( 'The valve leaks.', Maintenance::console()['assignments'][0]['repairNotes'] );

		// The same publisher corrects it from an older app, and a page that shows it done may cancel it.
		$again = Maintenance::submit_completion( $task, array( 'completedDate' => '2030-01-08', 'repairNotes' => 'The valve leaks.' ), $this->as( 'p-main' ) );
		self::assertSame( $done['rowVersion'] + 1, $again['rowVersion'] );
		self::assertSame( 'cancelled', Maintenance::cancel_assignment( $task, $this->as( 'p-khc' ), array( 'rowVersion' => $again['rowVersion'] ) )['status'] );
	}

	public function test_a_refusal_says_what_became_of_the_card(): void {
		$khc       = $this->as( 'p-khc' );
		$done      = array( 'completedDate' => '2030-01-09', 'rowVersion' => 1 );
		$changed   = $this->task( 'p-main' );
		$cancelled = $this->task( 'p-main' );
		$recorded  = $this->task( 'p-main' );
		Maintenance::update_checklist_item( $changed, array( 'itemId' => 's1-i1', 'status' => 'done' ), $khc );
		Maintenance::cancel_assignment( $cancelled, $khc );
		Maintenance::submit_completion( $recorded, $done, $this->as( 'p-main' ) );
		Maintenance::mark_recorded( $recorded, $khc );

		foreach ( array( 'stale_version' => $changed, 'assignment_cancelled' => $cancelled, 'assignment_locked' => $recorded ) as $code => $task ) {
			foreach ( array( fn () => Maintenance::submit_completion( $task, $done, $this->as( 'p-main' ) ), fn () => Maintenance::cancel_assignment( $task, $khc, array( 'rowVersion' => 1 ) ) ) as $try ) {
				$refusal = $this->refusal( $try );
				self::assertSame( array( 409, $code ), array( $refusal->status(), $refusal->error_code() ) );
				self::assertStringEndsWith( 'The newest version is shown now.', $refusal->getMessage() );
			}
		}
		self::assertSame( 'assignment_cancelled', $this->refusal( fn () => Maintenance::cancel_assignment( $cancelled, $khc ) )->error_code(), 'Not cancelled twice.' );
	}

	public function test_a_cancelled_task_leaves_the_team(): void {
		$task = $this->task( 'p-main', array( 'p-help' ) );
		$card = Maintenance::console()['assignments'][0]['cardId'];
		$self = static fn ( string $who ): array => array( 'mode' => 'participant', 'participant_id' => $who, 'wp_user_id' => 0 );
		self::assertTrue( Maintenance::has_mobile_access( $self( 'p-help' ) ) );
		Maintenance::cancel_assignment( $task, $this->as( 'p-khc' ), array( 'rowVersion' => 1 ) );
		foreach ( array( 'p-main', 'p-help' ) as $who ) {
			self::assertFalse( Maintenance::has_mobile_access( $self( $who ) ) );
			self::assertSame( array(), Maintenance::mobile_overview( $self( $who ) )['myAssignments'] );
			self::assertSame( 403, $this->refusal( fn () => Maintenance::read_assignment_pdf( $task, $this->as( $who ) ) )->status() );
			self::assertSame( 403, $this->refusal( fn () => Maintenance::read_card_pdf( $card, $this->as( $who ) ) )->status() );
		}
		$mine = $this->task( 'p-khc' );
		Maintenance::cancel_assignment( $mine, $this->as( 'p-khc' ) );
		$see = Maintenance::mobile_overview( $self( 'p-khc' ) );
		self::assertSame( array( 0, 2 ), array( count( $see['myAssignments'] ), count( $see['managedAssignments'] ) ) );
	}

	public function test_a_later_turn_given_out_does_not_hide_the_overdue_one(): void {
		$card = $this->card( array( 1, 4, 7, 10 ) );
		$this->month( '2030-02' );
		$late = $this->give( $card, '2030-07' );
		self::assertSame( array( array( 'Garden tap check', '2030-01', true ) ), $this->due() );
		self::assertNull( Maintenance::console()['dueCards'][0]['assignedTo'], 'Nobody has January.' );
		self::assertSame( 1, Maintenance::send_due_reminders() );

		$this->give( $card, '2030-01' );
		$due = Maintenance::console()['dueCards'][0];
		self::assertSame( array( '2030-01', 'Mary Test' ), array( $due['dueMonth'], $due['assignedTo'] ) );
		self::assertNotSame( $late, $due['assignmentId'] );
		$this->skip( $card, '2030-01' );
		self::assertSame( array(), $this->due() );
		$this->month( '2030-04' );
		self::assertSame( array( array( 'Garden tap check', '2030-04', false ) ), $this->due() );
		self::assertNull( Maintenance::console()['dueCards'][0]['assignedTo'], 'January and July do not cover April.' );
	}

	public function test_a_planned_month_waits_for_a_frequency_above_a_year(): void {
		$card = $this->card( array( 10 ), 24 );
		$this->month( '2030-11' );
		self::assertSame( array( array( 'Garden tap check', '2030-10', true ) ), $this->due() );
		Maintenance::submit_completion( $this->give( $card, '2030-11' ), array( 'completedDate' => '2030-11-09' ), $this->as( 'p-main' ) );
		$this->month( '2032-09' );
		self::assertSame( array(), $this->due(), 'October 2031 is within the two years.' );
		$this->month( '2032-10' );
		self::assertSame( array( array( 'Garden tap check', '2032-10', false ) ), $this->due() );

		// The cleanup remembers it, and a skipped month waits as long.
		$this->db->query( "UPDATE wp_clm_maintenance_assignments SET updated_at = '2020-01-09 00:00:00'" );
		self::assertSame( 1, Maintenance::purge_retention() );
		self::assertSame( array( array( 'Garden tap check', '2032-10', false ) ), $this->due() );
		$this->skip( $card, '2032-10' );
		$this->month( '2033-10' );
		self::assertSame( array(), $this->due() );
		// Every year again from now on.
		Maintenance::save_card( array( 'title' => 'Garden tap check', 'scheduledMonths' => array( 10 ), 'frequencyMonths' => 12 ), $card, Maintenance::wp_actor() );
		$this->month( '2034-10' );
		self::assertSame( array( array( 'Garden tap check', '2034-10', false ) ), $this->due() );
	}

	public function test_an_import_overwrites_only_the_card_the_page_showed(): void {
		$actor  = Maintenance::wp_actor();
		$import = static fn ( array $card ): array => Maintenance::import_cards_batch( array( 'cards' => array( $card ) ), $actor )['results'][0];
		$first  = $import( array( 'title' => 'Scan', 'createNew' => true ) );
		$second = $import( array( 'title' => 'Scan', 'createNew' => true ) );
		self::assertSame( array( 'created', 'created' ), array( $first['action'], $second['action'] ) );
		$import( array( 'title' => 'Garden tap check', 'code' => 'EX-01', 'createNew' => true ) );
		$taken = $this->refusal( static fn () => $import( array( 'title' => 'Another card', 'code' => 'ex–01', 'createNew' => true ) ) );
		self::assertSame( array( 409, 'card_exists' ), array( $taken->status(), $taken->error_code() ) );
		self::assertStringContainsString( '“Garden tap check”', $taken->getMessage() );
		self::assertSame( $second['cardId'], $import( array( 'title' => 'Scan, page 2', 'targetCardId' => $second['cardId'] ) )['cardId'] );
		self::assertSame( array( 'Scan', 'Scan, page 2', 'Garden tap check' ), array_column( Maintenance::console()['cards'], 'title' ) );

		// Replacing a card does not give it the code of a third one.
		$before = $this->db->get_results( 'SELECT * FROM wp_clm_maintenance_cards' );
		$third  = $this->refusal( static fn () => $import( array( 'title' => 'Other text', 'code' => 'ex-01', 'targetCardId' => $second['cardId'] ) ) );
		self::assertSame( array( 409, 'card_exists' ), array( $third->status(), $third->error_code() ) );
		self::assertSame( 'There is already a task card with the code EX-01: “Garden tap check”. Choose to replace it, or change the code.', $third->getMessage() );
		self::assertSame( $before, $this->db->get_results( 'SELECT * FROM wp_clm_maintenance_cards' ) );
		$own = Maintenance::console()['cards'][2]['id'];
		self::assertSame( 'updated', $import( array( 'title' => 'Garden taps', 'code' => 'EX-01', 'targetCardId' => $own ) )['action'], 'Its own code is fine.' );
	}

	public function test_a_code_is_plain_letters_digits_and_signs(): void {
		$save = static fn ( string $code ): string => Maintenance::save_card( array( 'title' => 'Example gate check', 'code' => $code ), null, Maintenance::wp_actor() )['code'];
		self::assertSame( array( 'EX-01', 'EX-02', 'A/B_1.2' ), array( $save( 'ex–01' ), $save( "EX\u{00A0}−\u{00A0}02" ), $save( 'a/b_1.2' ) ) );
		foreach ( array( 'TÜR-1', 'EX#1', str_repeat( 'A', 33 ) ) as $code ) {
			self::assertSame( 'invalid_code', $this->refusal( static fn () => $save( $code ) )->error_code() );
		}
		self::assertSame( 'invalid_code', $this->refusal( static fn () => Maintenance::import_cards_batch( array( 'cards' => array( array( 'title' => 'Example', 'code' => 'TÜR-1' ) ) ), Maintenance::wp_actor() ) )->error_code() );
	}

	public function test_a_list_that_is_too_long_is_refused_and_not_cut(): void {
		$lines = static fn ( int $count ): array => array_map( static fn ( int $n ): string => 'Made-up line ' . $n, range( 1, $count ) );
		$save  = static fn ( array $fields ): array => Maintenance::save_card( array( 'title' => 'Example gate check' ) + $fields, null, Maintenance::wp_actor() );
		$full  = $save( array( 'reminders' => array_merge( $lines( 40 ), array( '' ) ), 'checklist' => array( array( 'heading' => 'EXAMPLE', 'items' => $lines( 60 ), 'notes' => $lines( 10 ) ) ) ) );
		self::assertSame( array( 40, 60, 10 ), array( count( $full['reminders'] ), count( $full['checklist'][0]['items'] ), count( $full['checklist'][0]['notes'] ) ) );
		foreach ( array(
			'this one has 41'                    => array( 'reminders' => $lines( 41 ) ),
			'“EXAMPLE” has 75 items'             => array( 'checklist' => array( array( 'heading' => 'EXAMPLE', 'items' => $lines( 75 ) ) ) ),
			'“EXAMPLE” has 11 notes'             => array( 'checklist' => array( array( 'heading' => 'EXAMPLE', 'items' => $lines( 1 ), 'notes' => $lines( 11 ) ) ) ),
			'up to 25 sections; this one has 26' => array( 'checklist' => array_fill( 0, 26, array( 'heading' => 'EXAMPLE', 'items' => $lines( 1 ) ) ) ),
		) as $words => $fields ) {
			$error = $this->refusal( static fn () => $save( $fields ) );
			self::assertSame( array( 422, 'list_too_long' ), array( $error->status(), $error->error_code() ) );
			self::assertStringContainsString( $words, $error->getMessage() );
		}
	}

	#[RunInSeparateProcess]
	public function test_a_pdf_that_cannot_be_kept_never_stops_its_card(): void {
		$base = (string) realpath( sys_get_temp_dir() ) . '/clm-maintenance-' . bin2hex( random_bytes( 6 ) );
		self::assertTrue( mkdir( $base, 0700 ) );
		define( 'CLM_PRIVATE_MEDIA_PATH', $base );
		$GLOBALS['clm_test_options'][ Installer::SITE_UUID_OPTION ] = '11111111-2222-4333-8444-555555555555';
		$root  = (string) ( new ReflectionMethod( Private_Media::class, 'storage_root' ) )->invoke( null, true );
		$files = static fn (): array => (array) glob( $root . '/*.clmenc' );
		$pdf   = "%PDF-1.7\n1 0 obj\n<< >>\nendobj\n%%EOF";
		$send  = static fn ( string $bytes, array $card = array() ): array => Maintenance::import_cards_batch( array( 'cards' => array( $card + array( 'title' => 'Garden tap check', 'fileName' => 'tap.pdf', 'sourcePdfBase64' => base64_encode( $bytes ) ) ) ), Maintenance::wp_actor() );
		try {
			$first = $send( $pdf );
			self::assertSame( array( 1, null ), array( $first['pdfsStored'], $first['pdfNotice'] ) );
			$card = $first['results'][0]['cardId'];
			$old  = $files();
			self::assertCount( 1, $old );

			// A new PDF takes the place of the old one at once, in the folder too.
			$send( $pdf . "\n" );
			self::assertCount( 1, $files() );
			self::assertNotSame( $old, $files() );
			self::assertSame( $pdf . "\n", Maintenance::read_card_pdf( $card, Maintenance::wp_actor() )['bytes'] );

			// The request is in memory by now, so less is free than the page asks for before it.
			( new ReflectionProperty( Private_Media::class, 'announcement_file_stored' ) )->setValue( null, false );
			ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 100 * 1024 * 1024 ) );
			self::assertFalse( Private_Media::maintenance_configuration()['enabled'] );
			self::assertSame( 1, $send( $pdf )['pdfsStored'] );
			ini_set( 'memory_limit', '-1' );
			$kept = $files();

			// Cut off, blank lines first, too large, no room, and another file being saved.
			$why = static function ( string $words, array $result ) use ( $files, $kept ): void {
				self::assertSame( array( 1, 0 ), array( $result['updated'], $result['pdfsStored'] ) );
				self::assertStringContainsString( $words, (string) $result['pdfNotice'] );
				self::assertStringEndsWith( 'The earlier PDF stays with the card.', (string) $result['pdfNotice'] );
				self::assertSame( $kept, $files() );
			};
			$why( 'damaged or is not a PDF', $send( '%PDF-1.7 cut off', array( 'reminders' => array( 'Made-up reminder.' ) ) ) );
			self::assertSame( array( 'Made-up reminder.' ), Maintenance::console()['cards'][0]['reminders'] );
			$why( 'damaged or is not a PDF', $send( "\n\n" . $pdf ) );
			$why( 'larger than 4 MB', $send( $pdf . str_repeat( ' ', Private_Media::MAINTENANCE_MAX_BYTES ) ) );
			$this->db->query( 'UPDATE wp_clm_private_media SET byte_size = ' . 200 * 1024 * 1024 . ', owner_id = \'another-card\'' );
			$why( 'is full', $send( $pdf ) );
			$this->db->query( "UPDATE wp_clm_private_media SET byte_size = 40, owner_id = '{$card}'" );

			// The card itself can't be written: no file is left behind.
			$this->db->failWritesTo = 'maintenance_cards';
			try {
				$send( $pdf );
				self::fail( 'The card was not saved.' );
			} catch ( RuntimeException ) {
				self::assertSame( $kept, $files() );
			}
		} finally {
			array_map( 'unlink', $files() );
			rmdir( $root );
			rmdir( $base );
		}
	}

	// ----- Help. -----

	/** @param list<int> $planned */
	private function card( array $planned, int $frequency = 12, string $title = 'Garden tap check' ): string {
		return Maintenance::save_card( array( 'title' => $title, 'scheduledMonths' => $planned, 'frequencyMonths' => $frequency ), null, Maintenance::wp_actor() )['id'];
	}

	/** @param list<int> $planned */
	private function save( string $card, array $planned ): void {
		Maintenance::save_card( array( 'title' => 'Garden tap check', 'scheduledMonths' => $planned ), $card, Maintenance::wp_actor() );
	}

	private function give( string $card, string $month ): string {
		return Maintenance::create_assignment( array( 'cardId' => $card, 'mainAssigneeId' => 'p-main', 'scheduledMonth' => $month ), Maintenance::wp_actor() )['id'];
	}

	private function task_status( string $task ): string {
		return (string) $this->db->get_var( "SELECT status FROM wp_clm_maintenance_assignments WHERE id = '{$task}'" );
	}

	private function skip( string $card, string $month ): void {
		Maintenance::skip_month( $card, array( 'month' => $month ), $this->as( 'p-khc' ) );
	}

	private function month( string $month ): void {
		$GLOBALS['clm_test_now'] = $month . '-10 12:00:00';
	}

	/** @return list<array{string,string,bool}> Title, month and overdue of every card on the Due list. */
	private function due(): array {
		return array_map( static fn ( array $card ): array => array( $card['title'], $card['dueMonth'], $card['overdue'] ), Maintenance::console()['dueCards'] );
	}

	/** @param list<string> $helpers */
	private function task( string $main, array $helpers = array() ): string {
		$card = Maintenance::save_card( array( 'title' => 'Example gate check', 'checklist' => array( array( 'heading' => 'EXAMPLE', 'items' => array( 'Open and close the gate.' ) ) ) ), null, Maintenance::wp_actor() );
		return Maintenance::create_assignment( array( 'cardId' => $card['id'], 'mainAssigneeId' => $main, 'helperIds' => $helpers ), Maintenance::wp_actor() )['id'];
	}

	private function ask( string $task, string $who ): string {
		$before = $this->db->get_col( 'SELECT id FROM wp_clm_maintenance_helper_requests' );
		Maintenance::create_helper_request( $task, array( 'note' => 'Somebody tall, please.' ), $this->as( $who ) );
		return (string) array_values( array_diff( $this->db->get_col( 'SELECT id FROM wp_clm_maintenance_helper_requests' ), $before ) )[0];
	}

	/** @return array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} */
	private function as( string $participant_id ): array {
		return Maintenance::mobile_actor( array( 'mode' => 'participant', 'participant_id' => $participant_id, 'wp_user_id' => 0 ) );
	}

	/** @return list<string> What waits unread in somebody's Inbox. */
	private function kinds( string $participant_id ): array {
		$unread = array_filter( Notifications::list_for_participant( $participant_id )['items'], static fn ( array $item ): bool => empty( $item['readAt'] ) );
		return array_values( array_column( $unread, 'kind' ) );
	}

	/** @return list<array<string,mixed>> Everything in somebody's Inbox. */
	private function inbox( string $participant_id ): array {
		return Notifications::list_for_participant( $participant_id )['items'];
	}

	private function refusal( callable $do ): Domain_Error {
		try {
			$do();
		} catch ( Domain_Error $error ) {
			return $error;
		}
		self::fail( 'It was not refused.' );
	}

	/** @param array<string,mixed> $row */
	private function put( string $table, array $row ): void {
		$row += array( 'created_at' => '2030-01-01 00:00:00' ) + ( 'overseer_groups' === $table ? array() : array( 'updated_at' => '2030-01-01 00:00:00' ) );
		self::assertNotFalse( $this->db->insert( 'wp_clm_' . $table, $row ), $this->db->last_error );
	}

	private function forget(): void {
		Notifications::reset_table_exists_cache();
		Congregation_Profile::reset();
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
		( new ReflectionProperty( Private_Media::class, 'announcement_file_stored' ) )->setValue( null, false );
	}
}
