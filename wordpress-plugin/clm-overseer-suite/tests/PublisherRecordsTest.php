<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Admin;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Form_Pdf;
use CLM\OverseerSuite\Publisher_Record_Export;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Publisher_Records;
use CLM\OverseerSuite\Domain\Security;
use PHPUnit\Framework\TestCase;

/** Minimal wpdb double for S-21 card reads. */
final class PublisherRecordsWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	/** @var list<int> */
	public array $scopes = array( 3 );
	/** @var list<int>|null Active groups; null mirrors the caller's scope. */
	public ?array $activeGroups = null;
	/** @var array<string,mixed>|null */
	public ?array $participant = null;
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $reports = array();
	/** @var list<array<string,mixed>> Rows the service-year publisher list reads. */
	public array $listRows = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'publisher_records_' . count( $this->prepared );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	public function resetPrepared(): void {
		$this->prepared = array();
	}

	/** @return list<string> Every query text prepared so far. */
	public function preparedQueries(): array {
		return array_map( static fn( array $prepared ): string => $prepared['query'], array_values( $this->prepared ) );
	}

	/** @return list<array{query:string,args:list<mixed>}> Every prepared query and its arguments. */
	public function preparedEntries(): array {
		return array_values( $this->prepared );
	}

	/** @return list<int> */
	public function get_col( string $token ): array {
		$query = (string) ( $this->prepared[ $token ]['query'] ?? '' );
		if ( null !== $this->activeGroups && str_starts_with( $query, 'SELECT id FROM %i WHERE active = 1' ) ) {
			return $this->activeGroups;
		}
		return $this->scopes;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null !== $prepared && str_contains( (string) ( $prepared['args'][0] ?? '' ), 'participants' ) ) {
			return $this->participant;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output = 'OBJECT' ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null === $prepared ) {
			return array();
		}
		if ( str_contains( $prepared['query'], 'reported_months' ) ) {
			return $this->listRows;
		}
		$table = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'participants' ) ) {
			$pool          = array() !== $this->participants
				? $this->participants
				: ( null !== $this->participant ? array( $this->participant ) : array() );
			$requested_ids = array_map( 'strval', array_slice( $prepared['args'], 1 ) );
			return array_values(
				array_filter(
					$pool,
					static fn( array $row ): bool => in_array( (string) ( $row['id'] ?? '' ), $requested_ids, true )
				)
			);
		}
		if ( str_contains( $table, 'field_service_reports' ) ) {
			$args = $prepared['args'];
			if ( str_contains( $prepared['query'], 'participant_id IN (' ) && count( $args ) >= 5 ) {
				$requested_ids = array_map( 'strval', array_slice( $args, 1, -3 ) );
				$limit         = (int) $args[ count( $args ) - 1 ];
				$matched       = array_values(
					array_filter(
						$this->reports,
						static fn( array $row ): bool => in_array( (string) ( $row['participant_id'] ?? '' ), $requested_ids, true )
					)
				);
				return array_slice( $matched, 0, $limit );
			}
			return $this->reports;
		}
		return array();
	}

	public function get_var( string $token ): mixed {
		$prepared = $this->prepared[ $token ] ?? null;
		if ( null !== $prepared && str_contains( (string) ( $prepared['args'][0] ?? '' ), 'participants' ) ) {
			return null === $this->participant ? null : (string) $this->participant['group_id'];
		}
		return null;
	}

	public function query( string $query ): int {
		unset( $query );
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		unset( $table, $data );
		return 1;
	}
}

final class PublisherRecordsTest extends TestCase {
	private mixed $originalWpdb;
	private mixed $originalSsl;
	private string $originalNow;
	private string $originalTimezone;
	private PublisherRecordsWpdb $db;
	private static int $nextUserId = 983400;

	protected function setUp(): void {
		$this->originalWpdb     = $GLOBALS['wpdb'];
		$this->originalSsl  = $GLOBALS['clm_test_ssl'] ?? null;
		$GLOBALS['clm_test_ssl'] = true;
		$this->originalNow      = (string) $GLOBALS['clm_test_now'];
		$this->originalTimezone = (string) $GLOBALS['clm_test_timezone'];
		$this->db               = new PublisherRecordsWpdb();
		$GLOBALS['wpdb']        = $this->db;
		$this->signIn(
			array(
				Capabilities::ACCESS_CONSOLE       => true,
				Capabilities::VIEW_GROUP_MEMBERS   => true,
				Capabilities::MANAGE_GROUP_MEMBERS => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
			)
		);
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_ssl'] = $this->originalSsl;
		$GLOBALS['wpdb']                     = $this->originalWpdb;
		$GLOBALS['clm_test_now']             = $this->originalNow;
		$GLOBALS['clm_test_timezone']        = $this->originalTimezone;
		$GLOBALS['clm_test_current_user_id'] = 0;
	}

	public function test_publisher_list_needs_a_secure_browser_session(): void {
		$GLOBALS['clm_test_session_token'] = 'publisher-records-session';
		$original_ssl                      = $GLOBALS['clm_test_ssl'] ?? null;
		try {
			$GLOBALS['clm_test_ssl'] = true;
			self::assertSame( array(), Publisher_Records::list( 2026 ) );
			$GLOBALS['clm_test_ssl'] = false;
			$this->expectExceptionMessageMatches( '/HTTPS/' );
			Publisher_Records::list( 2026 );
		} finally {
			$GLOBALS['clm_test_ssl'] = $original_ssl;
		}
	}

	public function test_list_counts_only_months_the_card_would_show(): void {
		$GLOBALS['clm_test_session_token'] = 'publisher-records-session';
		$original_ssl                      = $GLOBALS['clm_test_ssl'] ?? null;
		$GLOBALS['clm_test_ssl']           = true;
		$list_query                        = static function ( PublisherRecordsWpdb $db ): string {
			foreach ( array_reverse( $db->preparedQueries() ) as $query ) {
				if ( str_contains( $query, 'reported_months' ) ) {
					return $query;
				}
			}
			return '';
		};
		try {
			// Another active group exists that this account does not manage.
			$this->db->activeGroups = array( 3, 4 );
			Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
			Publisher_Records::list( 2026 );
			self::assertStringContainsString( 'AND r.group_id IN (', $list_query( $this->db ) );

			// A congregation-wide record keeper counts every month, including a closed group's.
			$this->db->activeGroups = array( 3 );
			Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
			Publisher_Records::list( 2026 );
			self::assertStringNotContainsString( 'AND r.group_id IN (', $list_query( $this->db ) );
		} finally {
			$GLOBALS['clm_test_ssl'] = $original_ssl;
		}
	}

	public function test_list_rows_carry_each_publishers_last_day(): void {
		$original_token                    = (string) $GLOBALS['clm_test_session_token'];
		$GLOBALS['clm_test_session_token'] = 'publisher-records-session';
		$GLOBALS['clm_test_now']           = '2030-01-01 12:00:00';
		// Today is 2030-01-01 in site time; the leave date is the inclusive last
		// day. The records list keeps everyone with a card this service year, and
		// the console leaves anyone past their last day out of its pickers.
		$this->db->listRows = array(
			self::listRow( 'person-current', 'Current', null ),
			self::listRow( 'person-leaving-today', 'Leaving', '2030-01-01' ),
			self::listRow( 'person-left', 'Left', '2029-12-31' ),
		);
		try {
			$rows = Publisher_Records::list( 2030 );
		} finally {
			$GLOBALS['clm_test_session_token'] = $original_token;
		}

		self::assertSame( array( 'person-current', 'person-leaving-today', 'person-left' ), array_column( $rows, 'id' ) );
		foreach ( $rows as $row ) {
			self::assertArrayHasKey( 'leaveDate', $row, $row['id'] );
		}
		self::assertNull( $rows[0]['leaveDate'] );
		self::assertSame( '2030-01-01', $rows[1]['leaveDate'] );
		self::assertSame( '2029-12-31', $rows[2]['leaveDate'] );
		self::assertTrue( $rows[2]['active'], 'The Active tick stays on after the last day.' );
	}

	public function test_service_year_runs_from_september_to_august(): void {
		$months = Publisher_Records::service_year_months( 2026 );
		self::assertCount( 12, $months );
		self::assertSame( array( 'month' => 9, 'year' => 2025 ), $months[0] );
		self::assertSame( array( 'month' => 12, 'year' => 2025 ), $months[3] );
		self::assertSame( array( 'month' => 1, 'year' => 2026 ), $months[4] );
		self::assertSame( array( 'month' => 8, 'year' => 2026 ), $months[11] );

		$GLOBALS['clm_test_now'] = '2030-08-31 23:00:00';
		self::assertSame( 2030, Publisher_Records::current_service_year() );
		$GLOBALS['clm_test_now'] = '2030-09-01 00:30:00';
		self::assertSame( 2031, Publisher_Records::current_service_year() );
	}

	public function test_card_lists_twelve_months_with_totals_and_decrypted_remarks(): void {
		$this->db->participant = self::participant();
		$this->db->reports     = array(
			self::report( 'report-sep', 9, 2025, 1, 0, '50.5', 0, 'Pioneer school' ),
			self::report( 'report-jan', 1, 2026, 1, 2, '48', 1, '' ),
		);

		$card = Publisher_Records::load_card( 'person-1', 2026 );

		self::assertSame( 2026, $card['serviceYear'] );
		self::assertSame( 'Rivera', $card['participant']['lastName'] );
		self::assertSame( 'regular', $card['participant']['pioneerStatus'] );
		self::assertSame( '1988-03-02', $card['participant']['dateOfBirth'] );
		self::assertCount( 12, $card['months'] );
		self::assertSame( 9, $card['months'][0]['month'] );
		self::assertTrue( $card['months'][0]['reported'] );
		self::assertSame( 50.5, $card['months'][0]['hours'] );
		self::assertSame( 'Pioneer school', $card['months'][0]['remarks'] );
		self::assertFalse( $card['months'][1]['reported'] );
		self::assertNull( $card['months'][1]['hours'] );
		self::assertTrue( $card['months'][4]['auxiliaryPioneer'] );
		self::assertSame( 2, $card['months'][4]['bibleStudies'] );
		self::assertNull( $card['months'][4]['remarks'] );
		self::assertSame( 98.5, $card['totalHours'] );
		self::assertSame( array( null, 0.0 ), array( $card['months'][0]['creditHours'], $card['totalCreditHours'] ) );

		$this->db->reports[0]['credit_hours'] = '12.50';
		$this->db->reports[1]['credit_hours'] = '3.00';
		$card                                 = Publisher_Records::load_card( 'person-1', 2026 );
		self::assertSame( array( 12.5, 3.0, null ), array( $card['months'][0]['creditHours'], $card['months'][4]['creditHours'], $card['months'][1]['creditHours'] ) );
		self::assertSame( array( 98.5, 15.5 ), array( $card['totalHours'], $card['totalCreditHours'] ), 'Credit hours are never part of the total of the hours.' );
	}

	public function test_card_requires_roster_and_field_service_management(): void {
		$this->db->participant = self::participant();
		$this->signIn(
			array(
				Capabilities::ACCESS_CONSOLE       => true,
				Capabilities::VIEW_GROUP_MEMBERS   => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
			)
		);

		$this->expectException( Domain_Error::class );
		Publisher_Records::load_card( 'person-1', 2026 );
	}

	public function test_card_hides_a_report_from_another_active_group(): void {
		$this->db->participant  = self::participant();
		$this->db->activeGroups = array( 3, 9 );
		$this->db->scopes       = array( 3 );
		Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
		$this->db->reports = array(
			self::report( 'report-sep', 9, 2025, 1, 0, '10', 0, '' ),
			self::report( 'report-other', 10, 2025, 1, 4, '30', 0, 'Private to group 9', 9 ),
		);

		$card = Publisher_Records::load_card( 'person-1', 2026 );

		$october = $card['months'][1];
		self::assertTrue( $october['reported'] );
		self::assertTrue( $october['restricted'] );
		self::assertFalse( $october['editable'] );
		self::assertNull( $october['groupId'] );
		self::assertNull( $october['hours'] );
		self::assertNull( $october['bibleStudies'] );
		self::assertNull( $october['remarks'] );
		self::assertSame( 1, $card['restrictedCount'] );
		self::assertSame( 10.0, $card['totalHours'], 'Hidden months do not leak into the total.' );
		self::assertTrue( $card['months'][0]['editable'] );

		$html = Publisher_Record_Export::html( array( $card ) );
		self::assertStringContainsString( 'Recorded under another group', $html );
		self::assertStringNotContainsString( 'Private to group 9', $html );
	}

	public function test_congregation_record_keepers_read_months_from_a_closed_group(): void {
		$this->db->participant = self::participant();
		$this->db->reports     = array( self::report( 'report-closed', 10, 2025, 1, 2, '12', 0, 'Before the merge', 9 ) );

		$card = Publisher_Records::load_card( 'person-1', 2026 );

		$october = $card['months'][1];
		self::assertFalse( $october['restricted'] );
		self::assertFalse( $october['editable'], 'Field service keeps a closed group’s report unchangeable.' );
		self::assertSame( 9, $october['groupId'] );
		self::assertSame( 12.0, $october['hours'] );
		self::assertSame( 'Before the merge', $october['remarks'] );
		self::assertSame( 0, $card['restrictedCount'] );
	}

	public function test_group_scoped_overseers_do_not_read_a_closed_group_month(): void {
		$this->db->participant  = self::participant();
		$this->db->activeGroups = array( 3, 4 );
		$this->db->scopes       = array( 3 );
		Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
		$this->db->reports = array( self::report( 'report-closed', 10, 2025, 1, 2, '12', 0, 'Before the merge', 9 ) );

		$card = Publisher_Records::load_card( 'person-1', 2026 );

		self::assertTrue( $card['months'][1]['restricted'] );
		self::assertNull( $card['months'][1]['remarks'] );
	}

	public function test_load_cards_batches_queries_preserves_order_and_handles_duplicates_and_empty_reports(): void {
		$this->db->resetPrepared();
		self::assertSame( array(), Publisher_Records::load_cards( array(), 2026 ) );
		self::assertSame( array(), $this->db->preparedEntries(), 'Empty participant list should not query the database.' );

		$this->db->participants = array(
			self::participant( 'person-1', 3, 'Ana', 'Rivera' ),
			self::participant( 'person-2', 3, 'Ben', 'Stone' ),
			self::participant( 'person-3', 3, 'Cara', 'Vega' ),
		);
		$this->db->reports      = array(
			self::report( 'report-p1-sep', 9, 2025, 1, 1, '15', 0, 'Ana sep', 3, 'person-1' ),
			self::report( 'report-p2-oct', 10, 2025, 1, 2, '20.5', 1, 'Ben oct', 3, 'person-2' ),
		);

		$this->db->resetPrepared();
		$cards = Publisher_Records::load_cards( array( 'person-2', 'person-1', 'person-3', 'person-2' ), 2026 );

		self::assertCount( 4, $cards );
		self::assertSame( array( 'person-2', 'person-1', 'person-3', 'person-2' ), array_map( static fn( array $c ): string => (string) $c['participant']['id'], $cards ) );
		self::assertSame( 20.5, $cards[0]['totalHours'] );
		self::assertSame( 15.0, $cards[1]['totalHours'] );
		self::assertSame( 0.0, $cards[2]['totalHours'] );
		self::assertSame( array_fill( 0, 12, false ), array_column( $cards[2]['months'], 'reported' ) );
		self::assertSame( $cards[0], $cards[3] );

		$entries             = $this->db->preparedEntries();
		$participant_queries = array_values( array_filter( $entries, static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'participants' ) ) );
		$report_queries      = array_values( array_filter( $entries, static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'field_service_reports' ) ) );
		self::assertCount( 1, $participant_queries );
		self::assertSame( array( 'person-2', 'person-1', 'person-3' ), array_slice( $participant_queries[0]['args'], 1 ), 'Duplicate IDs should be deduplicated for SQL.' );
		self::assertCount( 1, $report_queries );
		self::assertSame( 37, $report_queries[0]['args'][ count( $report_queries[0]['args'] ) - 1 ], 'LIMIT should be (unique_count * 12) + 1.' );
	}

	public function test_load_cards_checks_missing_and_group_scope_in_input_order_before_reading_reports(): void {
		$this->db->activeGroups = array( 3, 4 );
		$this->db->scopes       = array( 3 );
		Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
		$this->db->participants = array(
			self::participant( 'person-1', 3, 'Ana', 'Rivera' ),
			self::participant( 'person-other', 4, 'Other', 'Group' ),
		);

		$this->db->resetPrepared();
		try {
			Publisher_Records::load_cards( array( 'person-1', 'person-missing', 'person-other' ), 2026 );
			self::fail( 'Expected 404 for missing participant.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 404, $error->status() );
			self::assertSame( 'not_found', $error->error_code() );
		}
		self::assertCount(
			0,
			array_filter( $this->db->preparedEntries(), static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'field_service_reports' ) ),
			'Reports must not be queried when a participant is missing.'
		);

		$this->db->resetPrepared();
		try {
			Publisher_Records::load_cards( array( 'person-1', 'person-other', 'person-missing' ), 2026 );
			self::fail( 'Expected 403 for out-of-scope participant.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
			self::assertSame( 'group_forbidden', $error->error_code() );
		}
		self::assertCount(
			0,
			array_filter( $this->db->preparedEntries(), static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'field_service_reports' ) ),
			'Reports must not be queried when a participant is outside group scope.'
		);
	}

	public function test_load_cards_rejects_more_than_twelve_reports_for_one_publisher(): void {
		$this->db->participants = array(
			self::participant( 'person-1', 3, 'Ana', 'Rivera' ),
			self::participant( 'person-2', 3, 'Ben', 'Stone' ),
		);
		$reports = array();
		foreach ( Publisher_Records::service_year_months( 2026 ) as $i => $period ) {
			$reports[] = self::report( 'report-' . $i, $period['month'], $period['year'], 1, 0, '10', 0, '', 3, 'person-1' );
		}
		$reports[]         = self::report( 'report-extra', 8, 2026, 1, 0, '5', 0, 'Duplicate month', 3, 'person-1' );
		$this->db->reports = $reports;

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Publisher reports could not be read safely.' );
		Publisher_Records::load_cards( array( 'person-1', 'person-2' ), 2026 );
	}

	public function test_export_build_batches_queries_and_memoizes_closed_group_scope_checks(): void {
		$this->db->participants = array(
			self::participant( 'person-1', 3, 'Ana', 'Rivera' ),
			self::participant( 'person-2', 3, 'Ben', 'Stone' ),
			self::participant( 'person-3', 3, 'Cara', 'Vega' ),
		);
		$this->db->reports      = array(
			self::report( 'r-1-sep', 9, 2025, 1, 1, '10', 0, 'Closed 1a', 9, 'person-1' ),
			self::report( 'r-1-oct', 10, 2025, 1, 1, '11', 0, 'Closed 1b', 9, 'person-1' ),
			self::report( 'r-2-sep', 9, 2025, 1, 2, '12', 0, 'Closed 2a', 10, 'person-2' ),
			self::report( 'r-2-oct', 10, 2025, 1, 2, '13', 0, 'Closed 2b', 10, 'person-2' ),
			self::report( 'r-3-sep', 9, 2025, 1, 3, '14', 0, 'Closed 3a', 11, 'person-3' ),
			self::report( 'r-3-oct', 10, 2025, 1, 3, '15', 0, 'Closed 3b', 11, 'person-3' ),
		);

		$this->db->resetPrepared();
		$export = Publisher_Record_Export::build( array( 'person-2', 'person-1', 'person-3' ), 2026 );

		self::assertSame( 'application/pdf', $export['mime'] );
		self::assertSame( 'clm-s21-service-year-2026-all.pdf', $export['filename'] );
		self::assertSame( 3, $export['count'] );
		self::assertStringStartsWith( '%PDF-', $export['bytes'] );

		$entries = $this->db->preparedEntries();
		self::assertCount( 1, array_filter( $entries, static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'participants' ) ) );
		self::assertCount( 1, array_filter( $entries, static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'field_service_reports' ) ) );
		self::assertCount( 3, array_filter( $entries, static fn( array $e ): bool => str_starts_with( $e['query'], 'SELECT id FROM %i WHERE active = 1' ) ), 'Active groups should be queried once for the list plus once per cap in reads_every_group().' );
		self::assertCount( 2, array_filter( $entries, static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'overseer_groups' ) ), 'User group scopes should be queried once per cap in reads_every_group(), not per closed-group row.' );

		// Group-scoped overseers mask all closed-group months with bounded scope queries.
		$this->db->activeGroups = array( 3, 4 );
		$this->db->scopes       = array( 3 );
		Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
		$this->db->resetPrepared();
		$cards = Publisher_Records::load_cards( array( 'person-1', 'person-2', 'person-3' ), 2026 );

		foreach ( $cards as $card ) {
			self::assertSame( 2, $card['restrictedCount'] );
			self::assertTrue( $card['months'][0]['restricted'] );
			self::assertNull( $card['months'][0]['remarks'] );
			self::assertTrue( $card['months'][1]['restricted'] );
			self::assertNull( $card['months'][1]['remarks'] );
		}
		$scoped_entries = $this->db->preparedEntries();
		self::assertCount( 1, array_filter( $scoped_entries, static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'participants' ) ) );
		self::assertCount( 1, array_filter( $scoped_entries, static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'field_service_reports' ) ) );
		self::assertCount( 2, array_filter( $scoped_entries, static fn( array $e ): bool => str_starts_with( $e['query'], 'SELECT id FROM %i WHERE active = 1' ) ) );
		self::assertCount( 1, array_filter( $scoped_entries, static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'overseer_groups' ) ) );
	}

	public function test_active_group_report_short_circuits_before_reads_every_group(): void {
		$this->db->activeGroups = array( 3, 9 );
		$this->db->scopes       = array( 3 );
		Access::refresh_user_groups( (int) $GLOBALS['clm_test_current_user_id'] );
		$this->db->participants = array(
			self::participant( 'person-1', 3, 'Ana', 'Rivera' ),
			self::participant( 'person-2', 3, 'Ben', 'Stone' ),
		);
		$this->db->reports      = array(
			self::report( 'r-1-oct', 10, 2025, 1, 2, '10', 0, 'Group 9 private', 9, 'person-1' ),
			self::report( 'r-2-nov', 11, 2025, 1, 3, '12', 0, 'Group 9 private', 9, 'person-2' ),
		);

		$this->db->resetPrepared();
		$cards = Publisher_Records::load_cards( array( 'person-1', 'person-2' ), 2026 );

		self::assertTrue( $cards[0]['months'][1]['restricted'] );
		self::assertNull( $cards[0]['months'][1]['remarks'] );
		self::assertTrue( $cards[1]['months'][2]['restricted'] );
		self::assertNull( $cards[1]['months'][2]['remarks'] );

		$entries = $this->db->preparedEntries();
		self::assertCount( 1, array_filter( $entries, static fn( array $e ): bool => str_starts_with( $e['query'], 'SELECT id FROM %i WHERE active = 1' ) ) );
		self::assertCount( 0, array_filter( $entries, static fn( array $e ): bool => str_contains( (string) ( $e['args'][0] ?? '' ), 'overseer_groups' ) ), 'Another active group must short-circuit before calling reads_every_group().' );
	}

	public function test_save_rejects_months_outside_the_year_and_repeated_months(): void {
		$GLOBALS['clm_test_session_token'] = 'publisher-records-session';
		$this->db->participant             = self::participant();
		$month                             = array(
			'month'            => 9,
			'year'             => 2024,
			'sharedInMinistry' => true,
			'bibleStudies'     => 0,
			'auxiliaryPioneer' => false,
			'hours'            => null,
			'remarks'          => '',
			'clear'            => false,
		);
		foreach (
			array(
				'month_outside_service_year' => array( $month ),
				'duplicate_month'            => array( array_merge( $month, array( 'year' => 2025 ) ), array_merge( $month, array( 'year' => 2025 ) ) ),
			) as $code => $months
		) {
			try {
				self::callSave( $months );
				self::fail( "Accepted {$code}." );
			} catch ( Domain_Error $error ) {
				self::assertSame( $code, $error->error_code() );
			}
		}
		try {
			self::callSave( array( array_merge( $month, array( 'year' => 2025, 'extra' => 1 ) ) ) );
			self::fail( 'Accepted an unknown month field.' );
		} catch ( Domain_Error $error ) {
			self::assertStringContainsString( 'publisher record month', $error->getMessage() );
		}
	}

	public function test_a_record_page_that_does_not_know_credit_hours_keeps_them(): void {
		$GLOBALS['clm_test_session_token']  = 'publisher-records-session';
		$this->db->participant              = self::participant();
		$stored                             = self::report( 'report-sep', 9, 2025, 1, 0, '50.5', 0, '' );
		$this->db->reports                  = array( array_replace( $stored, array( 'credit_hours' => '12.50', 'submitted_by_participant_id' => null, 'created_at' => '2025-10-01 08:00:00' ) ) );
		$month                              = array(
			'month'            => 9,
			'year'             => 2025,
			'sharedInMinistry' => true,
			'bibleStudies'     => 0,
			'auxiliaryPioneer' => false,
			'hours'            => 40,
			'remarks'          => '',
			'clear'            => false,
		);
		$written                            = function ( array $item ): array {
			$this->db->resetPrepared();
			self::callSave( array( $item ) );
			foreach ( $this->db->preparedEntries() as $entry ) {
				if ( str_starts_with( trim( $entry['query'] ), 'INSERT INTO %i (id, participant_id' ) ) {
					// id, participant, group, month, year, ministry, studies, hours, then credit hours when there are any.
					return array( $entry['args'][8], 1 === preg_match( '/%d, %s, NULL, %d/', $entry['query'] ) ? null : $entry['args'][9] );
				}
			}
			self::fail( 'No report was written.' );
		};

		self::assertSame( array( '40.00', '12.50' ), $written( $month ) );
		self::assertSame( array( '40.00', '3.00' ), $written( $month + array( 'creditHours' => 3 ) ) );
		self::assertSame( array( '40.00', null ), $written( $month + array( 'creditHours' => null ) ) );
	}

	public function test_pdf_redraws_the_s21_layout(): void {
		$card = array(
			'serviceYear' => 2026,
			'participant' => array(
				'firstName'            => 'Ana',
				'lastName'             => 'Rivera <script>',
				'gender'               => 'F',
				'dateOfBirth'          => '1988-03-02',
				'baptismDate'          => '2004-07-10',
				'hope'                 => 'other_sheep',
				'isElder'              => false,
				'isMinisterialServant' => false,
				'pioneerStatus'        => 'regular',
			),
			'months'      => array_map(
				static fn( array $period ): array => array(
					'month'            => $period['month'],
					'year'             => $period['year'],
					'reported'         => 9 === $period['month'],
					'sharedInMinistry' => 9 === $period['month'],
					'bibleStudies'     => 9 === $period['month'] ? 3 : null,
					'auxiliaryPioneer' => false,
					'hours'            => 9 === $period['month'] ? 50.5 : null,
					'remarks'          => 9 === $period['month'] ? 'School' : null,
				),
				Publisher_Records::service_year_months( 2026 )
			),
			'totalHours'  => 50.5,
		);

		$html = Publisher_Record_Export::html( array( $card, $card ) );

		self::assertStringContainsString( 'CONGREGATION’S PUBLISHER RECORD', $html );
		self::assertStringContainsString( 'Rivera &lt;script&gt;', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringContainsString( '2 March 1988', $html );
		self::assertStringContainsString( '10 July 2004', $html );
		self::assertStringContainsString( Form_Pdf::BOX_CHECKED . '</span> Female', $html );
		self::assertStringContainsString( Form_Pdf::BOX_UNCHECKED . '</span> Male', $html );
		self::assertStringContainsString( Form_Pdf::BOX_CHECKED . '</span> Other sheep', $html );
		self::assertStringContainsString( Form_Pdf::BOX_CHECKED . '</span> Regular pioneer', $html );
		foreach ( array( 'Shared in Ministry', 'Bible Studies', 'Auxiliary Pioneer', '(If pioneer or field missionary)', 'Remarks', 'September', 'August', 'Total', 'S-21-E' ) as $label ) {
			self::assertStringContainsString( $label, $html );
		}
		self::assertSame( 2, substr_count( $html, 'class="page"' ) );
		self::assertSame( 1, preg_match( '/September<\/td>.*?>50\.5</s', $html ) );

		$bytes = Form_Pdf::render( $html );
		self::assertStringStartsWith( '%PDF-', $bytes );
		self::assertStringNotContainsString( 'Credit', $html );

		// Credit hours go under Remarks, before the person's own words, and the total of the hours leaves them out.
		$card['months'][0]['creditHours'] = 12.5;
		$card['months'][1]                = array_replace( $card['months'][1], array( 'reported' => true, 'creditHours' => 4.0 ) );
		$card['totalCreditHours']         = 16.5;
		$html                             = Publisher_Record_Export::html( array( $card ) );
		self::assertStringContainsString( '<td class="remarks">Credit: 12.5 h; School</td>', $html );
		self::assertStringContainsString( '<td class="remarks">Credit: 4 h</td>', $html );
		self::assertStringContainsString( '<td class="r">50.5</td><td class="remarks">Credit: 16.5 h</td></tr></tbody>', $html );
	}

	public function test_export_contract_binds_service_year_and_publisher(): void {
		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertSame(
			array(
				'dataset'    => 'publisher-record',
				'format'     => 'pdf',
				'capability' => 'clm_manage_group_members',
				'period'     => false,
			),
			$types['publisher-record-pdf']
		);

		$nonce = new ReflectionMethod( Exports::class, 'nonce_action' );
		$base  = array(
			'type'           => 'publisher-record-pdf',
			'definition'     => array( 'dataset' => 'publisher-record' ),
			'group_id'       => null,
			'month'          => null,
			'year'           => null,
			'effective_date' => null,
			'service_year'   => 2026,
			'participant_id' => null,
		);
		self::assertNotSame( $nonce->invoke( null, $base ), $nonce->invoke( null, array_merge( $base, array( 'service_year' => 2025 ) ) ) );
		self::assertNotSame( $nonce->invoke( null, $base ), $nonce->invoke( null, array_merge( $base, array( 'participant_id' => 'person-1' ) ) ) );
		self::assertNotSame( $nonce->invoke( null, $base ), $nonce->invoke( null, array_merge( $base, array( 'group_id' => 3 ) ) ), 'A group export needs its own nonce.' );

		$GLOBALS['clm_test_ssl'] = true;
		$context                 = new ReflectionMethod( Exports::class, 'authorize_context' );
		// A group is now accepted for the S-21, but it must be an active group.
		$error = $context->invoke( null, array( 'type' => 'publisher-record-pdf', 'serviceYear' => 2026, 'groupId' => 3 ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_group_forbidden', $error->get_error_code() );
		foreach ( array( 'abc', 0, 70000 ) as $bad_group ) {
			$error = $context->invoke( null, array( 'type' => 'publisher-record-pdf', 'serviceYear' => 2026, 'groupId' => $bad_group ) );
			self::assertInstanceOf( WP_Error::class, $error );
			self::assertSame( 'clm_invalid_export', $error->get_error_code(), (string) $bad_group );
		}
		$error = $context->invoke( null, array( 'type' => 'publisher-record-pdf', 'serviceYear' => 2026, 'groupId' => 3, 'participantId' => 'person-1' ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_invalid_export', $error->get_error_code(), 'One publisher or one group, not both.' );
		$error = $context->invoke( null, array( 'type' => 'attendance-record-pdf', 'serviceYear' => 2026, 'groupId' => 3 ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_invalid_export', $error->get_error_code(), 'Only the S-21 can be limited to a group.' );
		$error = $context->invoke( null, array( 'type' => 'field-service-xlsx', 'serviceYear' => 2026, 'groupId' => 3, 'month' => 1, 'year' => 2026 ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_invalid_export', $error->get_error_code() );
		$error = $context->invoke( null, array( 'type' => 'publisher-record-pdf', 'serviceYear' => 1999 ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_invalid_export_period', $error->get_error_code() );
		$error = $context->invoke( null, array( 'type' => 'publisher-record-pdf', 'serviceYear' => 2026, 'participantId' => '../x' ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_invalid_export', $error->get_error_code() );
	}

	public function test_records_screen_route_and_client_contract(): void {
		$modules = ( new ReflectionClass( Admin::class ) )->getConstant( 'MODULES' );
		self::assertSame( 'Congregation Records', $modules['records']['title'] );
		self::assertSame( Capabilities::MANAGE_GROUP_MEMBERS, $modules['records']['capability'] );
		self::assertSame( array( Publisher_Records::class, 'records_permission' ), $modules['records']['permission'] );

		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );
		self::assertStringContainsString( "self::route( '/publisher-records', 'GET', 'clm_manage_group_members'", $routes );
		self::assertStringContainsString( "'PUT', 'clm_manage_group_members', static fn( \\WP_REST_Request \$r ) => Controller::run( static fn(): array => Publisher_Records::save(", $routes );

		$source = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		self::assertStringContainsString( 'records: renderRecords', $source );
		self::assertStringContainsString( "type: 'publisher-record-pdf'", $source );
		self::assertStringContainsString( "'congregation_batch', 'service_year', 'participant_id',", $source );
		self::assertStringContainsString( "'Download all S-21 cards (PDF)'", $source );
		self::assertStringContainsString( "'Download this group’s S-21 cards (PDF)'", $source );
		self::assertStringContainsString( 'if (tooManyForOnePdf) exportAllCards.disabled = true;', $source );
		self::assertStringContainsString( 'if (!hasData && !month.reported) return [];', $source );
		self::assertStringContainsString( 'const publisherRecordPdfLimit = 60;', $source );
		self::assertStringContainsString( 'else if (groupId != null) body.groupId = groupId;', $source );
		self::assertSame( 60, Publisher_Record_Export::MAX_CARDS, 'The screen and the builder share one card limit.' );
		self::assertStringContainsString( "node('p', {}, ['Total hours: ', totalCell])", $source, 'p() takes text only; mixed content needs node().' );
		self::assertStringContainsString( 'if (!editable(month)) return [];', $source );
	}

	/**
	 * @param array<string,bool> $caps
	 */
	private function signIn( array $caps ): void {
		$userId                              = ++self::$nextUserId;
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User( $userId, array( Capabilities::ROLE_SECRETARY ), $caps );
		$GLOBALS['clm_test_current_user_id'] = $userId;
		Access::refresh_user_groups( $userId );
	}

	/**
	 * @param list<array<string,mixed>> $months
	 */
	private static function callSave( array $months ): void {
		Publisher_Records::save(
			'person-1',
			array(
				'serviceYear' => 2026,
				'months'      => $months,
			)
		);
	}

	/** @return array<string,mixed> */
	private static function participant( string $id = 'person-1', int $group = 3, string $first_name = 'Ana', string $last_name = 'Rivera' ): array {
		return array(
			'id'                        => $id,
			'group_id'                  => $group,
			'first_name'                => $first_name,
			'last_name'                 => $last_name,
			'gender'                    => 'F',
			'rating'                    => 1,
			'active'                    => 1,
			'is_baptized'               => 1,
			'is_elder'                  => 0,
			'is_ministerial_servant'    => 0,
			'pioneer_status'            => 'regular',
			'is_continuous_auxiliary'   => 0,
			'notes'                     => null,
			'away_periods'              => null,
			'private_payload_encrypted' => Security::encrypt_json(
				array(
					'notes'       => '',
					'awayPeriods' => array(),
					'dateOfBirth' => '1988-03-02',
					'baptismDate' => '2004-07-10',
					'hope'        => 'other_sheep',
				),
				'participant.private',
				$id,
				$group
			),
		);
	}

	/** @return array<string,mixed> One row of the service-year publisher list query. */
	private static function listRow( string $id, string $first_name, ?string $leave_date ): array {
		return array(
			'id'                      => $id,
			'group_id'                => '3',
			'first_name'              => $first_name,
			'last_name'               => 'Publisher',
			'active'                  => '1',
			'is_elder'                => '0',
			'is_ministerial_servant'  => '0',
			'is_baptized'             => '1',
			'pioneer_status'          => 'none',
			'is_continuous_auxiliary' => '0',
			'join_date'               => null,
			'leave_date'              => $leave_date,
			'reported_months'         => '0',
			'shared_months'           => '0',
			'total_hours'             => null,
		);
	}

	/** @return array<string,mixed> */
	private static function report( string $id, int $month, int $year, int $ministry, int $studies, ?string $hours, int $aux, string $remarks, int $group = 3, string $participant_id = 'person-1' ): array {
		return array(
			'id'                        => $id,
			'participant_id'            => $participant_id,
			'group_id'                  => $group,
			'month'                     => $month,
			'year'                      => $year,
			'ministry'                  => $ministry,
			'bible_studies'             => $studies,
			'hours'                     => $hours,
			'pioneer_aux'               => $aux,
			'remarks'                   => null,
			'private_payload_encrypted' => Security::encrypt_json( array( 'remarks' => $remarks ), 'field_service.private', $id, $group ),
		);
	}
}
