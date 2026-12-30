<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Field_Service_Sheet_Export as Sheet;
use CLM\OverseerSuite\Form_Pdf;
use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

if ( ! function_exists( 'wp_unslash' ) ) {
	/** Minimal WordPress behaviour for reading the export form post in these tests. */
	function wp_unslash( mixed $value ): mixed {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

/** Database double for the group report sheets: the report list, group labels, and appointment markers. */
final class FieldServiceSheetWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 500;
	/** @var list<int> */
	public array $scopes = array();
	/** @var array<int,array{label:string,order:int,active:int}> */
	public array $groups = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,array<string,mixed>> */
	public array $reports = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var array<int,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$id                    = count( $this->prepared );
		$this->prepared[ $id ] = array( 'query' => $query, 'args' => $args );
		return $query . ' /*clm-sheet-test:' . $id . '*/';
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		[$sql]           = $this->resolved( $query );
		$this->queries[] = $sql;
		return $this->scopes;
	}

	public function get_var( string $query ): mixed {
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( str_contains( $sql, 'SELECT label FROM %i WHERE id = %d' ) ) {
			$group = $this->groups[ (int) ( $args[1] ?? 0 ) ] ?? null;
			return null !== $group && 1 === $group['active'] ? $group['label'] : null;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $format = ARRAY_A ): array {
		unset( $format );
		[$sql, $args]    = $this->resolved( $query );
		$this->queries[] = $sql;
		if ( str_contains( $sql, 'SELECT id, label FROM %i WHERE id IN' ) ) {
			$ids  = array_map( 'intval', array_slice( $args, 1 ) );
			$rows = array();
			$display = str_contains( $sql, 'ORDER BY display_order, label, id' );
			foreach ( $this->groups as $id => $group ) {
				if ( 1 === $group['active'] && in_array( $id, $ids, true ) ) {
					$rows[] = array( 'id' => $id, 'label' => $group['label'], 'order' => $group['order'] );
				}
			}
			usort(
				$rows,
				static fn( array $a, array $b ): int => $display
					? array( $a['order'], $a['label'], $a['id'] ) <=> array( $b['order'], $b['label'], $b['id'] )
					: array( $a['label'], $a['id'] ) <=> array( $b['label'], $b['id'] )
			);
			return array_map( static fn( array $row ): array => array( 'id' => $row['id'], 'label' => $row['label'] ), $rows );
		}
		if ( ! str_contains( $sql, 'LEFT JOIN %i r ON r.participant_id = p.id' ) ) {
			return array();
		}
		$month         = (int) ( $args[2] ?? 0 );
		$year          = (int) ( $args[3] ?? 0 );
		$scope_args    = array_slice( $args, 4, -3 );
		$scope_count   = intdiv( count( $scope_args ), 2 );
		$report_scope  = array_map( 'intval', array_slice( $scope_args, 0, $scope_count ) );
		$current_scope = array_map( 'intval', array_slice( $scope_args, $scope_count ) );
		$rows          = array();
		foreach ( $this->participants as $participant_id => $participant ) {
			$report = $this->reports[ $participant_id ] ?? null;
			if ( is_array( $report ) && ( (int) $report['month'] !== $month || (int) $report['year'] !== $year ) ) {
				$report = null;
			}
			if ( is_array( $report ) ) {
				if ( ! in_array( (int) $report['group_id'], $report_scope, true ) ) {
					continue;
				}
				$row = $report;
			} else {
				if ( 1 !== (int) $participant['active'] || ! in_array( (int) $participant['group_id'], $current_scope, true ) ) {
					continue;
				}
				$row = array(
					'id'                        => null,
					'group_id'                  => (int) $participant['group_id'],
					'month'                     => null,
					'year'                      => null,
					'ministry'                  => null,
					'bible_studies'             => null,
					'hours'                     => null,
					'pioneer_aux'               => null,
					'remarks'                   => null,
					'private_payload_encrypted' => null,
					'created_at'                => null,
					'updated_at'                => null,
				);
			}
			$rows[] = $row + array(
				'participant_id'         => $participant_id,
				'first_name'             => $participant['first_name'],
				'last_name'              => $participant['last_name'],
				'pioneer_status'         => $participant['pioneer_status'] ?? 'none',
				'participant_active'     => (int) ( $participant['active'] ?? 1 ),
				'is_elder'               => $participant['is_elder'] ?? 0,
				'is_ministerial_servant' => $participant['is_ministerial_servant'] ?? 0,
			);
		}
		// The query's ORDER BY: inactive publishers last only when it says p.active DESC.
		$inactive_last = str_contains( $sql, 'ORDER BY p.active DESC' );
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( $inactive_last ? -(int) $a['participant_active'] : 0, $a['last_name'], $a['first_name'] )
				<=> array( $inactive_last ? -(int) $b['participant_active'] : 0, $b['last_name'], $b['first_name'] )
		);
		return $rows;
	}

	public function query( string $query ): int|false {
		[$sql]           = $this->resolved( $query );
		$this->queries[] = $sql;
		return 1;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert( string $table, array $data, array $formats = array() ): int|false {
		unset( $formats );
		if ( str_ends_with( $table, 'audit_log' ) ) {
			$this->audits[] = $data;
			return ++$this->insert_id;
		}
		return false;
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolved( string $query ): array {
		if ( 1 !== preg_match( '/\/\*clm-sheet-test:(\d+)\*\/$/', $query, $matches ) ) {
			return array( $query, array() );
		}
		$prepared = $this->prepared[ (int) $matches[1] ];
		return array( $prepared['query'], $prepared['args'] );
	}
}

final class FieldServiceSheetExportTest extends TestCase {
	private mixed $original_wpdb;
	/** @var array<int,WP_User> */
	private array $original_users;
	private int $original_user_id;
	private string $original_session;
	private mixed $original_ssl;
	/** @var array<string,mixed> */
	private array $original_options;
	/** @var array<int,list<int>> */
	private array $original_access_cache;
	private FieldServiceSheetWpdb $wpdb;
	private int $user_id = 99611;

	protected function setUp(): void {
		$this->original_wpdb         = $GLOBALS['wpdb'];
		$this->original_users        = $GLOBALS['clm_test_users'];
		$this->original_user_id      = (int) $GLOBALS['clm_test_current_user_id'];
		$this->original_session      = (string) $GLOBALS['clm_test_session_token'];
		$this->original_ssl          = $GLOBALS['clm_test_ssl'] ?? null;
		$this->original_options      = $GLOBALS['clm_test_options'];
		$cache                       = new ReflectionProperty( Access::class, 'group_cache' );
		$this->original_access_cache = $cache->getValue();
		$cache->setValue( null, array() );

		$this->wpdb                          = new FieldServiceSheetWpdb();
		$GLOBALS['wpdb']                     = $this->wpdb;
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_current_user_id'] = $this->user_id;
		$GLOBALS['clm_test_session_token']   = 'field-service-sheet-session';
		$this->signIn( array( Capabilities::ACCESS_CONSOLE => true, Capabilities::MANAGE_FIELD_SERVICE => true ) );
		unset( $GLOBALS['clm_test_options'][ Installer::BOOTSTRAP_ACCESS_OPTION ] );
		$this->wpdb->scopes = array( 3, 4 );
		$this->wpdb->groups = array(
			3 => array( 'label' => 'Group 3', 'order' => 3, 'active' => 1 ),
			4 => array( 'label' => 'Group 4', 'order' => 1, 'active' => 1 ),
			5 => array( 'label' => 'Group 5', 'order' => 2, 'active' => 1 ),
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->original_wpdb;
		$GLOBALS['clm_test_users']           = $this->original_users;
		$GLOBALS['clm_test_current_user_id'] = $this->original_user_id;
		$GLOBALS['clm_test_session_token']   = $this->original_session;
		$GLOBALS['clm_test_ssl']             = $this->original_ssl;
		$GLOBALS['clm_test_options']         = $this->original_options;
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, $this->original_access_cache );
	}

	// ---- layout and totals -------------------------------------------------

	public function test_names_print_surname_first_in_capitals_with_appointment_markers(): void {
		self::assertSame( 'VERNON NATHANIEL', Sheet::name( 'Vernon', 'Nathaniel', false, false ) );
		self::assertSame( 'ROWAN JONAH (E)', Sheet::name( 'Rowan', 'Jonah', true, false ) );
		self::assertSame( 'PORTER DESMOND (MS)', Sheet::name( 'Porter', 'Desmond', false, true ) );
		self::assertSame( 'KELLER GRAHAM (E)', Sheet::name( 'Keller', 'Graham', true, true ), 'An elder is never printed twice.' );
		self::assertSame( 'ÖSTBERG ÉMILE', Sheet::name( 'Östberg', 'Émile', false, false ), 'Accented names are upper-cased by character, not by byte.' );
		self::assertSame( 'VAN DER MERWE JAN', Sheet::name( '  Van   der Merwe ', "Jan\n", false, false ) );
		self::assertSame( 'UNNAMED PUBLISHER', Sheet::name( '', ' ', false, false ) );
		$long = Sheet::name( str_repeat( 'Longname', 20 ), 'First', true, false );
		self::assertSame( 80 + 4, mb_strlen( $long, 'UTF-8' ), 'A very long name is shortened, keeping its marker.' );
		self::assertStringEndsWith( '… (E)', $long );
	}

	public function test_totals_are_sums_and_the_average_is_bible_studies_per_publisher(): void {
		$rows = array(
			$this->row( 'a', 'Zelda', 'Vernon', true, 2, 15.0, 'regular', false ),
			$this->row( 'b', 'Dean', 'Porter', true, 1, 15.0, 'none', true ),
			$this->row( 'c', 'Owen', 'Ford', false, 0, null, 'none', false ),
			$this->row( 'd', 'Jonah', 'Rowan', true, 4, null, 'none', false, '11hrs LDC' ),
		);
		$sheet = Sheet::sheet( 'Group 3', 9, 2026, $rows );

		self::assertSame( 'GROUP 3', $sheet['title'] );
		self::assertSame( 'September 2026', $sheet['period'] );
		self::assertSame( 3, $sheet['ministry'] );
		self::assertSame( 7, $sheet['studies'] );
		self::assertEqualsWithDelta( 30.0, $sheet['hours'], 0.0001 );
		self::assertSame( 2, $sheet['pioneers'], 'Pioneers and auxiliary pioneers are counted once each.' );
		self::assertSame( '1.8', $sheet['average'], '7 studies over 4 publishers, one decimal.' );
		self::assertSame( 0, $sheet['missing'] );
	}

	public function test_hours_and_the_pioneer_column_follow_the_form_rule(): void {
		$regular = $this->row( 'a', 'A', 'A', true, 0, 40.0, 'regular', false );
		$aux     = $this->row( 'b', 'B', 'B', true, 0, 30.0, 'none', true );
		$plain   = $this->row( 'c', 'C', 'C', true, 0, null, 'none', false );
		$legacy  = $this->row( 'd', 'D', 'D', true, 0, 11.5, 'none', false );
		$unknown = Sheet::row(
			array( 'id' => 'e', 'participantId' => 'e', 'groupId' => 3, 'participant' => array( 'firstName' => 'E', 'lastName' => 'E' ), 'pioneerStatus' => null, 'ministry' => true, 'bibleStudies' => 0, 'hours' => null, 'pioneerAux' => false, 'remarks' => null )
		);

		self::assertTrue( $regular['pioneer'] );
		self::assertSame( 40.0, $regular['hours'] );
		self::assertTrue( $aux['pioneer'], 'An auxiliary pioneer that month is a P/AP.' );
		self::assertSame( 30.0, $aux['hours'] );
		self::assertFalse( $plain['pioneer'] );
		self::assertNull( $plain['hours'] );
		self::assertFalse( $legacy['pioneer'] );
		self::assertSame( 11.5, $legacy['hours'], 'Hours already stored on a publisher report still show, as on the Field service form.' );
		self::assertFalse( $unknown['pioneer'] );
	}

	public function test_credit_hours_print_under_remarks_and_never_in_the_hours(): void {
		$credited = Sheet::row(
			array( 'id' => 'a', 'participantId' => 'a', 'groupId' => 3, 'participant' => array( 'firstName' => 'A', 'lastName' => 'A' ), 'pioneerStatus' => 'regular', 'ministry' => true, 'bibleStudies' => 0, 'hours' => 40.0, 'creditHours' => 12.5, 'pioneerAux' => false, 'remarks' => str_repeat( 'x', 2000 ) )
		);
		$alone    = array_replace( $credited, array( 'credit' => 3.0, 'remarks' => '' ) );
		$sheet    = Sheet::sheet( 'Group 3', 9, 2026, array( $credited, $alone, $this->row( 'b', 'B', 'B', true, 0, null, 'none', false, 'Moved' ) ) );
		self::assertEqualsWithDelta( 80.0, $sheet['hours'], 0.0001 );
		self::assertEqualsWithDelta( 15.5, $sheet['credit'], 0.0001 );
		$html = Sheet::html( array( $sheet ) );
		self::assertStringContainsString( '<td class="remarks">Credit: 12.5 h; xxx', $html, 'Shortening long remarks never cuts the credit hours.' );
		self::assertStringContainsString( '<td class="remarks">Credit: 3 h</td>', $html );
		self::assertStringContainsString( '<td class="remarks">Moved</td>', $html );
		self::assertStringContainsString( '<td class="remarks">Credit: 15.5 h</td></tr><tr class="avg">', $html );
	}

	public function test_a_group_without_publishers_prints_zero_totals(): void {
		$sheet = Sheet::sheet( 'Group 5', 2, 2027, array() );
		self::assertSame( '0.0', $sheet['average'] );
		self::assertSame( 0, $sheet['ministry'] );
		$html = Sheet::html( array( $sheet ) );
		self::assertStringContainsString( 'No publishers in this group', $html );
		self::assertStringContainsString( '<h1>GROUP 5</h1>', $html );
		self::assertStringContainsString( '<h2>February 2027</h2>', $html );
		self::assertStringNotContainsString( 'class="note"', $html, 'There is nobody to count as missing.' );
	}

	public function test_html_matches_the_secretary_sheet_layout(): void {
		$rows = array(
			$this->row( 'a', 'Zelda', 'Vernon', true, 0, 15.0, 'regular', true ),
			$this->row( 'b', 'Nadine', 'Ford', false, 0, null, 'none', false ),
		);
		$html = Sheet::html( array( Sheet::sheet( 'Group 3', 9, 2026, $rows ) ) );

		foreach ( array( 'No.', 'NAMES OF PUBLISHER', 'MINISTRY<br>Yes=1/No=0', 'NUMBER<br>BS', 'HOURS<br>P &amp; AP', 'P /AP<br>Yes=1/No=0', 'REMARKS', 'GROUP TOTAL:', 'GROUP AVERAGE:' ) as $label ) {
			self::assertStringContainsString( $label, $html );
		}
		self::assertStringContainsString( 'BS: Bible Studies<br>AP: Auxiliary Pioneers<br>P: Pioneer', $html );
		self::assertSame( 1, preg_match( '/<td class="n">1<\/td><td class="name">VERNON ZELDA<\/td><td class="c">1<\/td><td class="c">0<\/td><td class="c">15<\/td><td class="c">1<\/td>/', $html ) );
		self::assertSame( 1, preg_match( '/<td class="n">2<\/td><td class="name">FORD NADINE<\/td><td class="c">0<\/td><td class="c">0<\/td><td class="c"><\/td><td class="c"><\/td>/', $html ), 'Non-pioneers leave Hours and P/AP blank.' );
		self::assertStringContainsString( '<td class="c">1</td><td class="c">0</td><td class="c">15</td><td class="c">1</td><td></td></tr><tr class="avg">', $html );
		self::assertSame( 1, preg_match( '/GROUP AVERAGE:<\/td><td><\/td><td class="c">0\.0<\/td>/', $html ), 'The average sits under the BS column.' );
		self::assertSame( 1, substr_count( $html, 'class="page"' ) );
	}

	public function test_unreported_publishers_are_counted_as_zero_and_said_so(): void {
		$saved   = $this->row( 'a', 'A', 'A', true, 1, null, 'none', false );
		$missing = $this->row( 'b', 'B', 'B', false, 0, null, 'none', false, '', false );
		$sheet   = Sheet::sheet( 'Group 3', 9, 2026, array( $saved, $missing ) );

		self::assertSame( 1, $sheet['missing'] );
		self::assertStringContainsString( '1 publisher has no saved report for this month and is counted as 0.', Sheet::html( array( $sheet ) ) );
	}

	public function test_a_month_with_no_saved_reports_says_so(): void {
		$rows = array(
			$this->row( 'a', 'A', 'A', false, 0, null, 'none', false, '', false ),
			$this->row( 'b', 'B', 'B', false, 0, null, 'none', false, '', false ),
		);
		$html = Sheet::html( array( Sheet::sheet( 'Group 3', 9, 2026, $rows ) ) );

		self::assertStringContainsString( 'No reports have been saved for this month yet; every publisher is counted as 0.', $html );
	}

	public function test_names_remarks_and_titles_are_escaped_and_bounded(): void {
		$rows = array(
			$this->row( 'a', '<b>Bold</b>', 'O\'Neil & "Sons"', true, 0, null, 'none', false, '<script>alert(1)</script> ' . str_repeat( 'x', 400 ) ),
		);
		$html = Sheet::html( array( Sheet::sheet( 'Group <3> & more', 9, 2026, $rows ) ) );

		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<b>Bold', $html );
		self::assertStringContainsString( '&lt;B&gt;BOLD&lt;/B&gt;', $html );
		self::assertStringContainsString( 'GROUP &lt;3&gt; &amp; MORE', $html );
		self::assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		self::assertStringContainsString( '…', $html, 'A remark of 400 characters is shortened.' );
		self::assertLessThan( 1500, strlen( $html ) - strlen( Sheet::html( array() ) ) );
	}

	public function test_pdf_has_one_page_per_group_with_the_figures_on_it(): void {
		$sheets = array(
			Sheet::sheet( 'Group 3', 9, 2026, array( $this->row( 'a', 'Zelda', 'Vernon', true, 3, 15.0, 'regular', true ), $this->row( 'b', 'Jonah', 'Rowan', true, 0, null, 'none', false, '11hrs LDC', true, true ) ) ),
			Sheet::sheet( 'Group 4', 9, 2026, array( $this->row( 'c', 'Amy', 'Van der Westhuizen-Oosthuizen Maria-Magdalena', true, 1, null, 'none', false ) ) ),
			Sheet::sheet( 'Group 5', 9, 2026, array() ),
		);
		$bytes = Form_Pdf::render( Sheet::html( $sheets ) );

		self::assertStringStartsWith( '%PDF-', $bytes );
		$pdf   = ( new Parser() )->parseContent( $bytes );
		$pages = $pdf->getPages();
		self::assertCount( 3, $pages, 'One page per group.' );
		$first = $pages[0]->getText();
		self::assertStringContainsString( 'GROUP 3', $first );
		self::assertStringContainsString( 'September 2026', $first );
		self::assertStringContainsString( 'VERNON ZELDA', $first );
		self::assertStringContainsString( 'ROWAN JONAH (E)', $first );
		self::assertStringContainsString( '11hrs LDC', $first );
		self::assertStringContainsString( 'GROUP TOTAL', $first );
		self::assertStringContainsString( 'GROUP AVERAGE', $first );
		self::assertStringContainsString( 'BS: Bible Studies', $first );
		self::assertStringContainsString( 'GROUP 4', $pages[1]->getText() );
		self::assertStringContainsString( 'No publishers in this group', $pages[2]->getText() );
	}

	public function test_a_long_group_continues_on_a_second_page_with_the_header_repeated(): void {
		$rows = array();
		for ( $i = 1; $i <= 60; $i++ ) {
			$rows[] = $this->row( 'p' . $i, 'Person' . $i, 'Surname', true, 1, null, 'none', false );
		}
		$pdf   = ( new Parser() )->parseContent( Form_Pdf::render( Sheet::html( array( Sheet::sheet( 'Group 9', 9, 2026, $rows ) ) ) ) );
		$pages = $pdf->getPages();

		self::assertGreaterThanOrEqual( 2, count( $pages ) );
		self::assertStringContainsString( 'NAMES OF PUBLISHER', $pages[1]->getText(), 'The column headings repeat on the continuation page.' );
		self::assertStringContainsString( 'GROUP TOTAL', $pages[ count( $pages ) - 1 ]->getText() );
	}

	// ---- reading through the Field service rules ------------------------------

	public function test_all_groups_build_one_page_each_in_display_order_with_markers_and_an_audit_event(): void {
		$this->addPublisher( 'p1', 3, 'Zelda', 'Vernon', 'regular', true, 2, '15.00', false, 'Sent in', 1, 0 );
		$this->addPublisher( 'p2', 3, 'Jonah', 'Rowan', 'none', true, 1, null, false, '11hrs LDC', 1, 0 );
		$this->addPublisher( 'p3', 4, 'Desmond', 'Porter', 'none', false, 0, null, false, '', 0, 1 );
		$this->wpdb->participants['p4'] = array( 'group_id' => 3, 'active' => 1, 'first_name' => 'Nadine', 'last_name' => 'Ford' );

		$export = Sheet::build( 9, 2026, null, true );

		self::assertSame( 'application/pdf', $export['mime'] );
		self::assertSame( 'clm-field-service-2026-09-all-groups.pdf', $export['filename'] );
		self::assertSame( 4, $export['count'] );
		$pages = ( new Parser() )->parseContent( $export['bytes'] )->getPages();
		self::assertCount( 2, $pages, 'Group 5 is outside the caller\'s scope, so it gets no page.' );
		self::assertStringContainsString( 'GROUP 4', $pages[0]->getText(), 'Groups follow their configured display order.' );
		self::assertStringContainsString( 'PORTER DESMOND (MS)', $pages[0]->getText() );
		$second = $pages[1]->getText();
		self::assertStringContainsString( 'GROUP 3', $second );
		self::assertStringContainsString( 'ROWAN JONAH (E)', $second );
		self::assertStringContainsString( '11hrs LDC', $second );
		self::assertStringContainsString( 'FORD NADINE', $second, 'A publisher with no saved report is still listed.' );
		self::assertStringContainsString( '1 publisher has no saved report', $second );

		$actions = array_column( $this->wpdb->audits, 'action_name' );
		self::assertContains( 'field_service.list_sensitive', $actions, 'Reading the rows is audited by the Field service rules.' );
	}

	public function test_the_file_is_named_after_the_group_label_not_its_id(): void {
		// Group id 7 is labelled "Group 3": the secretary sees GROUP 3 on the page, so the name must say group-3.
		$this->wpdb->scopes[]  = 7;
		$this->wpdb->groups[7] = array( 'label' => 'Group 3', 'order' => 7, 'active' => 1 );
		$this->addPublisher( 'p7', 7, 'Zelda', 'Vernon', 'regular', true, 2, '15.00', false, '', 0, 0 );

		$export = Sheet::build( 9, 2026, 7, true );

		self::assertSame( 'clm-field-service-2026-09-group-3.pdf', $export['filename'] );
		$pages = ( new Parser() )->parseContent( $export['bytes'] )->getPages();
		self::assertStringContainsString( 'GROUP 3', $pages[0]->getText() );
	}

	public function test_the_file_slug_keeps_only_safe_characters(): void {
		self::assertSame( 'group-3', Sheet::file_slug( 'Group 3', 9 ) );
		self::assertSame( 'north-group-2', Sheet::file_slug( "  North \"Group\" #2 \r\n", 9 ) );
		self::assertSame( 'a-b', Sheet::file_slug( 'a---b', 9 ), 'Runs of other characters collapse to one hyphen.' );
		self::assertSame( 'group-12', Sheet::file_slug( '', 12 ), 'An empty label falls back to the id.' );
		self::assertSame( 'group-12', Sheet::file_slug( '北区', 12 ), 'A label with no ASCII letters falls back to the id.' );
		$long = Sheet::file_slug( str_repeat( 'abcd ', 30 ), 1 );
		self::assertLessThanOrEqual( 40, strlen( $long ) );
		self::assertMatchesRegularExpression( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $long, 'Cutting the label never leaves a trailing hyphen.' );
	}

	public function test_a_single_group_names_the_file_and_leaves_other_groups_out(): void {
		$this->addPublisher( 'p1', 3, 'Zelda', 'Vernon', 'regular', true, 2, '15.00', false, '', 0, 0 );
		$this->addPublisher( 'p3', 4, 'Desmond', 'Porter', 'none', true, 1, null, false, '', 0, 0 );

		$export = Sheet::build( 9, 2026, 3, true );

		self::assertSame( 'clm-field-service-2026-09-group-3.pdf', $export['filename'] );
		$pages = ( new Parser() )->parseContent( $export['bytes'] )->getPages();
		self::assertCount( 1, $pages );
		self::assertStringContainsString( 'VERNON ZELDA', $pages[0]->getText() );
		self::assertStringNotContainsString( 'PORTER', $pages[0]->getText() );
	}

	public function test_an_empty_month_still_produces_a_sheet_for_each_group(): void {
		$export = Sheet::build( 1, 2030, null, true );

		$pages = ( new Parser() )->parseContent( $export['bytes'] )->getPages();
		self::assertCount( 2, $pages );
		self::assertStringContainsString( 'No publishers in this group', $pages[0]->getText() );
		self::assertStringContainsString( 'January 2030', $pages[0]->getText() );
		self::assertSame( 0, $export['count'] );
	}

	public function test_a_group_outside_the_callers_scope_is_refused_without_reading_or_printing_anything(): void {
		$this->addPublisher( 'p5', 5, 'Hidden', 'Publisher', 'none', true, 1, null, false, '', 0, 0 );

		try {
			Sheet::build( 9, 2026, 5, true );
			self::fail( 'A group outside the caller\'s scope must be refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 403, $error->status() );
		}
		self::assertSame( array(), $this->wpdb->audits, 'Nothing was disclosed, so nothing is audited as a read.' );
	}

	public function test_the_field_service_capability_is_required_in_every_group(): void {
		$this->signIn( array( Capabilities::ACCESS_CONSOLE => true, Capabilities::MANAGE_FIELD_SERVICE => false ) );
		$this->addPublisher( 'p1', 3, 'Zelda', 'Vernon', 'regular', true, 2, '15.00', false, 'Private note', 0, 0 );

		foreach ( array( null, 3 ) as $group ) {
			try {
				Sheet::build( 9, 2026, $group, true );
				self::fail( 'An account without the field-service capability must not receive the PDF.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 403, $error->status() );
			}
		}
	}

	public function test_an_invalid_period_and_an_unknown_group_are_rejected(): void {
		foreach ( array( array( 0, 2026 ), array( 13, 2026 ), array( 9, 1999 ), array( 9, 2201 ) ) as [ $month, $year ] ) {
			try {
				Sheet::build( $month, $year, null, true );
				self::fail( 'Invalid period accepted.' );
			} catch ( Domain_Error $error ) {
				self::assertSame( 400, $error->status() );
			}
		}
		$this->wpdb->scopes = array( 3, 4, 9 );
		try {
			Sheet::build( 9, 2026, 9, true );
			self::fail( 'A group with no active row must not be printed.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 404, $error->status() );
		}
	}

	public function test_more_groups_than_one_pdf_holds_is_refused_before_any_report_is_read(): void {
		$this->wpdb->scopes = array();
		for ( $i = 1; $i <= Sheet::MAX_SHEETS + 1; $i++ ) {
			$this->wpdb->scopes[]     = $i;
			$this->wpdb->groups[ $i ] = array( 'label' => 'Group ' . $i, 'order' => $i, 'active' => 1 );
		}
		try {
			Sheet::build( 9, 2026, null, true );
			self::fail( 'More groups than one PDF can hold must be refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 413, $error->status() );
			self::assertSame( 'too_many_groups', $error->error_code() );
		}
		self::assertSame( array(), $this->wpdb->audits, 'Nothing was read, so nothing is audited as read.' );
		self::assertSame( array(), array_filter( $this->wpdb->queries, static fn( string $sql ): bool => str_contains( $sql, 'LEFT JOIN %i r ON' ) ), 'No report row was read.' );
	}

	public function test_more_rows_than_one_pdf_holds_is_refused_before_anything_is_decrypted_or_audited(): void {
		for ( $i = 0; $i <= Sheet::MAX_ROWS; $i++ ) {
			$this->wpdb->participants[ 'bulk-' . $i ] = array( 'group_id' => 3, 'active' => 1, 'first_name' => 'P' . $i, 'last_name' => 'Bulk' );
		}
		try {
			Sheet::build( 9, 2026, 3, true );
			self::fail( 'More publishers than one PDF can hold must be refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 413, $error->status() );
			self::assertSame( 'too_many_field_service_rows', $error->error_code() );
			self::assertStringContainsString( 'Choose a single group', $error->getMessage() );
		}
		self::assertSame( array(), $this->wpdb->audits, 'The read was refused before it was audited.' );
	}

	public function test_a_report_that_would_print_too_many_pages_is_refused_before_it_is_drawn(): void {
		$this->wpdb->scopes = array();
		// 40 groups of 23 publishers is 920 rows and 40 groups (both within their limits)
		// but 80 pages, because each group runs onto a second page.
		for ( $g = 1; $g <= Sheet::MAX_SHEETS; $g++ ) {
			$this->wpdb->scopes[]     = $g;
			$this->wpdb->groups[ $g ] = array( 'label' => 'Group ' . $g, 'order' => $g, 'active' => 1 );
			for ( $i = 1; $i <= Sheet::ROWS_PER_PAGE + 1; $i++ ) {
				$this->wpdb->participants[ "p{$g}-{$i}" ] = array( 'group_id' => $g, 'active' => 1, 'first_name' => 'P' . $i, 'last_name' => 'G' . $g );
			}
		}
		try {
			Sheet::build( 9, 2026, null, true );
			self::fail( 'A report over the page limit must be refused.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 413, $error->status() );
			self::assertSame( 'too_many_pages', $error->error_code() );
		}
	}

	public function test_pages_are_estimated_from_rows_with_one_page_minimum_per_group(): void {
		$sheet = static fn( int $rows ): array => Sheet::sheet( 'G', 9, 2026, array_fill( 0, $rows, array( 'ministry' => false, 'studies' => 0, 'hours' => null, 'pioneer' => false, 'reported' => true, 'name' => 'X', 'remarks' => '' ) ) );
		self::assertSame( 1, Sheet::estimated_pages( array( $sheet( 0 ) ) ) );
		self::assertSame( 1, Sheet::estimated_pages( array( $sheet( Sheet::ROWS_PER_PAGE ) ) ) );
		self::assertSame( 2, Sheet::estimated_pages( array( $sheet( Sheet::ROWS_PER_PAGE + 1 ) ) ) );
		self::assertSame( 4, Sheet::estimated_pages( array( $sheet( 5 ), $sheet( 0 ), $sheet( 2 * Sheet::ROWS_PER_PAGE ) ) ) );
		self::assertSame( Sheet::MAX_PAGES, 60 );
	}

	public function test_group_labels_are_shared_with_the_phone_lists_and_honour_the_chosen_order(): void {
		$this->wpdb->groups[3]['label'] = 'B group';
		$this->wpdb->groups[4]['label'] = 'A group';
		$this->wpdb->groups[5]['active'] = 0;

		self::assertSame( array( 4, 3 ), array_column( \CLM\OverseerSuite\Domain\Groups::active_labels( array( 3, 4, 5, 4 ) ), 'id' ), 'By label, inactive and repeated groups dropped.' );
		self::assertSame( array( 4, 3 ), array_column( \CLM\OverseerSuite\Domain\Groups::active_labels( array( 3, 4 ), true ), 'id' ), 'By configured display order (4 is first).' );
		self::assertSame( array(), \CLM\OverseerSuite\Domain\Groups::active_labels( array() ) );
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( 'return Groups::active_labels( $group_ids );', $mobile, 'The phone lists use the same helper.' );
		self::assertStringNotContainsString( 'appointment_flags', (string) file_get_contents( dirname( __DIR__ ) . '/includes/Field_Service_Sheet_Export.php' ), 'The markers come from the same query as the rows.' );
	}

	public function test_the_list_read_returns_the_markers_only_when_asked(): void {
		$this->addPublisher( 'p1', 3, 'Ezra', 'Elder', 'none', true, 1, null, false, '', 1, 0 );

		$plain = \CLM\OverseerSuite\Domain\Field_Service::list( 9, 2026, 3, true );
		self::assertArrayNotHasKey( 'isElder', $plain[0], 'No API response carries the markers.' );
		self::assertArrayNotHasKey( 'isMinisterialServant', $plain[0] );
		$marked = \CLM\OverseerSuite\Domain\Field_Service::list( 9, 2026, 3, true, null, true );
		self::assertTrue( $marked[0]['isElder'] );
		self::assertFalse( $marked[0]['isMinisterialServant'] );
	}

	// ---- WordPress export contract --------------------------------------------

	public function test_the_export_type_uses_the_field_service_capability_and_an_optional_group(): void {
		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertSame(
			array(
				'dataset'    => 'field-service-sheets',
				'format'     => 'pdf',
				'capability' => 'clm_manage_field_service',
				'period'     => true,
			),
			$types['field-service-sheets-pdf']
		);
		self::assertSame( 'clm_export_group_data', $types['field-service-xlsx']['capability'], 'The spreadsheet keeps its own, stricter capability.' );

		$context = new ReflectionMethod( Exports::class, 'authorize_context' );
		$this->wpdb->scopes = array( 3, 4 );
		// One of the caller's groups.
		$one = $context->invoke( null, array( 'type' => 'field-service-sheets-pdf', 'groupId' => 3, 'month' => 9, 'year' => 2026 ) );
		self::assertIsArray( $one );
		self::assertSame( 3, $one['group_id'] );
		self::assertSame( 'Group 3', $one['group_label'] );
		// No group means every authorized group.
		$all = $context->invoke( null, array( 'type' => 'field-service-sheets-pdf', 'groupId' => null, 'month' => 9, 'year' => 2026 ) );
		self::assertIsArray( $all );
		self::assertNull( $all['group_id'] );
		self::assertSame( 'All authorized groups', $all['group_label'] );
		$nonce = new ReflectionMethod( Exports::class, 'nonce_action' );
		self::assertNotSame( $nonce->invoke( null, $one ), $nonce->invoke( null, $all ), 'The nonce is bound to the group selection.' );
		self::assertNotSame( $nonce->invoke( null, $all ), $nonce->invoke( null, array_merge( $all, array( 'month' => 8 ) ) ) );

		// A group outside the caller's scope, and fields that belong to other exports.
		$error = $context->invoke( null, array( 'type' => 'field-service-sheets-pdf', 'groupId' => 5, 'month' => 9, 'year' => 2026 ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_group_forbidden', $error->get_error_code() );
		foreach ( array( 'serviceYear' => 2026, 'effectiveDate' => '2026-09-01', 'participantId' => 'person-1', 'months' => 3, 'territoryIds' => array( 't1' ), 'congregationBatch' => true, 'allocationGroupId' => 3 ) as $field => $value ) {
			$error = $context->invoke( null, array( 'type' => 'field-service-sheets-pdf', 'groupId' => 3, 'month' => 9, 'year' => 2026, $field => $value ) );
			self::assertInstanceOf( WP_Error::class, $error, $field );
			self::assertSame( 'clm_invalid_export', $error->get_error_code(), $field );
		}
		$error = $context->invoke( null, array( 'type' => 'field-service-sheets-pdf', 'groupId' => 3, 'month' => 13, 'year' => 2026 ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_invalid_export_period', $error->get_error_code() );

		// The other group-less exports still insist on a group.
		$error = $context->invoke( null, array( 'type' => 'field-service-xlsx', 'groupId' => null, 'month' => 9, 'year' => 2026 ) );
		self::assertInstanceOf( WP_Error::class, $error );
	}

	public function test_the_export_type_needs_the_field_service_capability(): void {
		$this->signIn( array( Capabilities::ACCESS_CONSOLE => true ) );
		$context = new ReflectionMethod( Exports::class, 'authorize_context' );

		$error = $context->invoke( null, array( 'type' => 'field-service-sheets-pdf', 'groupId' => 3, 'month' => 9, 'year' => 2026 ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_export_forbidden', $error->get_error_code() );

		$GLOBALS['clm_test_ssl'] = false;
		$this->signIn( array( Capabilities::ACCESS_CONSOLE => true, Capabilities::MANAGE_FIELD_SERVICE => true ) );
		$error = $context->invoke( null, array( 'type' => 'field-service-sheets-pdf', 'groupId' => 3, 'month' => 9, 'year' => 2026 ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'clm_https_required', $error->get_error_code() );
	}

	public function test_the_export_builder_is_wired_to_the_sheet_class(): void {
		$exports = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Exports.php' );
		self::assertStringContainsString( "'field-service-sheets' === \$dataset", $exports );
		self::assertStringContainsString( 'Field_Service_Sheet_Export::build( (int) $context[\'month\'], (int) $context[\'year\'], $context[\'group_id\'] )', $exports );
	}

	// ---- phone route ---------------------------------------------------------

	public function test_the_phone_route_uses_the_existing_scope_and_serves_the_pdf_once_on_its_exact_route(): void {
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		// field-service:read first (administrator phones keep their recheck), then
		// assignments:self for a group leader's publisher connection (plugin 0.1.226).
		self::assertSame( 1, preg_match( "/'\\/field-service\\/report',\\s*'GET',\\s*array\\( 'field-service:read', 'assignments:self' \\),/", $routes ), 'No new device scope: older apps reject unknown scopes on refresh.' );
		self::assertStringContainsString( 'Mobile::field_service_report_pdf(', $routes );

		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertStringContainsString( 'Field_Service_Sheet_Export::build( $month, $year, $group_id, true )', $mobile );
		self::assertStringContainsString( "'mobile.field_service.report_pdf'", $mobile );
		self::assertStringContainsString( 'self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device[\'id\'] ), self::REPORT_PDF_LIMIT )', $mobile, 'The costly render has its own per-device allowance.' );
		self::assertSame( 20, ( new ReflectionClass( \CLM\OverseerSuite\Mobile::class ) )->getConstant( 'REPORT_PDF_LIMIT' ) );
		self::assertLessThan(
			strpos( $mobile, 'Field_Service_Sheet_Export::build( $month, $year, $group_id, true )' ),
			strpos( $mobile, 'self::report_pdf_request_key(' ),
			'The allowance is spent before the render starts.'
		);

		$binary = new ReflectionProperty( \CLM\OverseerSuite\Mobile::class, 'binary_response' );
		$owner  = new ReflectionProperty( \CLM\OverseerSuite\Mobile::class, 'binary_response_owner' );
		$bytes  = "%PDF-1.7\nsheet\n%%EOF";
		$response = new WP_REST_Response( null, 200 );
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		try {
			$served = \CLM\OverseerSuite\Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', '/clm-mobile/v1/field-service/report' ), null );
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
		self::assertNull( $owner->getValue() );

		// The pending bytes are never echoed for another route.
		$binary->setValue( null, $bytes );
		$owner->setValue( null, $response );
		ob_start();
		self::assertFalse( \CLM\OverseerSuite\Mobile::remove_mobile_cors_headers( false, $response, new WP_REST_Request( 'GET', '/clm-mobile/v1/field-service' ), null ) );
		self::assertSame( '', ob_get_clean() );
		self::assertNull( $binary->getValue() );
	}

	public function test_an_all_groups_request_round_trips_through_the_form_post_as_a_null_group(): void {
		$request = new WP_REST_Request( 'POST', '/clm/v1/exports/authorize' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( '{"type":"field-service-sheets-pdf","groupId":null,"month":9,"year":2026}' );
		$input = ( new ReflectionMethod( Exports::class, 'request_input' ) )->invoke( null, $request );
		self::assertIsArray( $input );
		self::assertNull( $input['groupId'] );

		// authorize() puts group_id => '' into the form the page posts; post_input() reads it back as null.
		$exports = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Exports.php' );
		self::assertStringContainsString( "\$fields['group_id'] = (string) \$context['group_id'];", $exports );
		self::assertSame( '', (string) null );
		$original = $_POST;
		$_POST    = array( 'action' => 'clm_export', 'export_type' => 'field-service-sheets-pdf', '_wpnonce' => 'n', 'group_id' => '', 'month' => '9', 'year' => '2026' );
		try {
			$posted = ( new ReflectionMethod( Exports::class, 'post_input' ) )->invoke( null );
		} finally {
			$_POST = $original;
		}
		self::assertSame( array( 'type' => 'field-service-sheets-pdf', 'month' => 9, 'year' => 2026, 'groupId' => null ), $posted );

		$context = ( new ReflectionMethod( Exports::class, 'authorize_context' ) )->invoke( null, $posted );
		self::assertIsArray( $context );
		self::assertNull( $context['group_id'] );
		self::assertSame( 9, $context['month'] );
	}

	public function test_unreported_inactive_publishers_stay_off_the_printed_pdf_while_saved_inactive_reports_print(): void {
		$this->addPublisher( 'p1', 3, 'Zelda', 'Vernon', 'regular', true, 2, '15.00', false, '', 1, 0 );
		$this->wpdb->participants['p-inactive-blank'] = array(
			'group_id'   => 3,
			'active'     => 0,
			'first_name' => 'Silent',
			'last_name'  => 'Inactive',
		);
		$this->addPublisher( 'p-inactive-reported', 3, 'Grace', 'Reported', 'none', true, 0, null, false, 'Turned in late', 0, 0 );
		$this->wpdb->participants['p-inactive-reported']['active'] = 0;

		$export = Sheet::build( 9, 2026, 3, true );

		self::assertSame( 2, $export['count'], 'Only active publishers and saved reports belong on the printed sheet.' );
		$pages = ( new Parser() )->parseContent( $export['bytes'] )->getPages();
		$text  = $pages[0]->getText();
		self::assertStringContainsString( 'VERNON ZELDA', $text );
		self::assertStringContainsString( 'REPORTED GRACE', $text );
		self::assertLessThan(
			strpos( $text, 'VERNON ZELDA' ),
			strpos( $text, 'REPORTED GRACE' ),
			'The printed sheet stays in surname order: an inactive publisher who reported is not moved to the bottom.'
		);
		self::assertStringNotContainsString( 'INACTIVE SILENT', $text );
		self::assertStringNotContainsString( 'has no saved report', $text );

		$list_queries = array_values(
			array_filter( $this->wpdb->queries, static fn( string $sql ): bool => str_contains( $sql, 'LEFT JOIN %i r ON r.participant_id = p.id' ) )
		);
		self::assertNotEmpty( $list_queries );
		self::assertStringContainsString( 'r.id IS NULL AND p.active = 1 AND p.group_id IN', $list_queries[0] );
		self::assertStringContainsString( 'ORDER BY p.last_name, p.first_name, p.id', $list_queries[0] );
	}

	// ---- helpers ---------------------------------------------------------------

	/** @return array<string,mixed> */
	private function row( string $id, string $first, string $last, bool $ministry, int $studies, ?float $hours, string $status, bool $aux, string $remarks = '', bool $reported = true, bool $elder = false ): array {
		return Sheet::row(
			array(
				'id'            => $reported ? $id : null,
				'participantId' => $id,
				'groupId'       => 3,
				'participant'   => array( 'firstName' => $first, 'lastName' => $last ),
				'pioneerStatus' => $status,
				'ministry'      => $ministry,
				'bibleStudies'  => $studies,
				'hours'         => $hours,
				'pioneerAux'    => $aux,
				'remarks'       => '' === $remarks ? null : $remarks,
				'isElder'       => $elder,
			)
		);
	}

	private function addPublisher( string $id, int $group, string $first, string $last, string $status, bool $ministry, int $studies, ?string $hours, bool $aux, string $remarks, int $elder, int $ms ): void {
		$this->wpdb->participants[ $id ] = array(
			'group_id'               => $group,
			'active'                 => 1,
			'first_name'             => $first,
			'last_name'              => $last,
			'pioneer_status'         => $status,
			'is_elder'               => $elder,
			'is_ministerial_servant' => $ms,
		);
		$report_id                       = 'report-' . $id;
		$this->wpdb->reports[ $id ]      = array(
			'id'                        => $report_id,
			'participant_id'            => $id,
			'group_id'                  => $group,
			'month'                     => 9,
			'year'                      => 2026,
			'ministry'                  => (int) $ministry,
			'bible_studies'             => $studies,
			'hours'                     => $hours,
			'pioneer_aux'               => (int) $aux,
			'remarks'                   => null,
			'private_payload_encrypted' => Security::encrypt_json( array( 'remarks' => $remarks ), 'field_service.private', $report_id, $group ),
			'created_at'                => '2026-09-30 10:00:00',
			'updated_at'                => '2026-09-30 10:00:00',
		);
	}

	/** @param array<string,bool> $caps */
	private function signIn( array $caps ): void {
		$GLOBALS['clm_test_users'][ $this->user_id ] = new WP_User( $this->user_id, array(), $caps );
		( new ReflectionProperty( Access::class, 'group_cache' ) )->setValue( null, array() );
	}
}
