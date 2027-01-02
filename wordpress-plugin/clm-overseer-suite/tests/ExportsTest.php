<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Exports;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

final class CongregationExportWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public string $result_error = '';
	/** @var list<array<int,array<string,mixed>>> */
	public array $result_sets = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<string> */
	public array $result_entry_errors = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared_calls = array();

	public function prepare(string $query, mixed ...$args): string {
		$placeholderCount = preg_match_all('/(?<!%)%[dfis]/', $query);
		if (false === $placeholderCount || $placeholderCount !== count($args)) {
			throw new LogicException('Congregation export test query has a placeholder/argument mismatch.');
		}
		$this->prepared_calls[] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $query;
	}

	/** @return array<int,array<string,mixed>> */
	public function get_results(string $query, mixed $output = null): array {
		unset($output);
		$this->queries[] = $query;
		$this->result_entry_errors[] = $this->last_error;
		if ('' !== $this->result_error) {
			$this->last_error = $this->result_error;
			return array();
		}
		return array_shift($this->result_sets) ?? array();
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		return array(1, 2);
	}
}

final class ExportsTest extends TestCase {
	public function test_spreadsheet_formula_markers_after_whitespace_are_neutralized(): void {
		$method = new ReflectionMethod(Exports::class, 'spreadsheet_text');

		self::assertSame("'=SUM(A1:A2)", $method->invoke(null, '=SUM(A1:A2)'));
		self::assertSame("' \t@cmd", $method->invoke(null, " \t@cmd"));
		self::assertSame("'-42", $method->invoke(null, '-42'));
		self::assertSame('ordinary text', $method->invoke(null, 'ordinary text'));
	}

	public function test_xlsx_uses_inline_strings_and_contains_no_formula_nodes(): void {
		$method = new ReflectionMethod(Exports::class, 'xlsx');
		$bytes = $method->invoke(null, 'Emergency records', array('Name', 'Value'), array(array('Example', '=2+2')));
		self::assertIsString($bytes);
		self::assertStringStartsWith("PK\x03\x04", $bytes);

		$path = tempnam(sys_get_temp_dir(), 'clm-xlsx-');
		self::assertIsString($path);
		try {
			self::assertNotFalse(file_put_contents($path, $bytes));
			$zip = new ZipArchive();
			self::assertTrue($zip->open($path, ZipArchive::CHECKCONS) === true);
			self::assertGreaterThan(0, $zip->numFiles);
			$sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
			$zip->close();
			self::assertIsString($sheet);
			self::assertStringContainsString('t="inlineStr"', $sheet);
			self::assertStringContainsString('&apos;=2+2', $sheet);
			self::assertStringNotContainsString('<f', $sheet);
		} finally {
			@unlink($path);
		}
	}

	public function test_docx_is_valid_zip_and_escapes_cell_markup(): void {
		$method = new ReflectionMethod(Exports::class, 'docx');
		$bytes = $method->invoke(null, 'Schedule', 'Group 1', array('Part'), array(array('<script>alert(1)</script>')));
		self::assertIsString($bytes);

		$path = tempnam(sys_get_temp_dir(), 'clm-docx-');
		self::assertIsString($path);
		try {
			self::assertNotFalse(file_put_contents($path, $bytes));
			$zip = new ZipArchive();
			self::assertTrue($zip->open($path, ZipArchive::CHECKCONS) === true);
			self::assertGreaterThan(0, $zip->numFiles);
			$document = $zip->getFromName('word/document.xml');
			$zip->close();
			self::assertIsString($document);
			self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $document);
			self::assertStringNotContainsString('<script>', $document);
		} finally {
			@unlink($path);
		}
	}

	public function test_csv_has_utf8_bom_and_neutralized_cells(): void {
		$method = new ReflectionMethod(Exports::class, 'csv');
		$bytes = $method->invoke(null, array('Value'), array(array('+DDE')));

		self::assertIsString($bytes);
		self::assertStringStartsWith("\xEF\xBB\xBF", $bytes);
		self::assertStringContainsString("'+DDE", $bytes);
	}

	public function test_support_exports_include_every_authorized_group(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = new CongregationExportWpdb();
			$db->result_sets = array(
				array(array('id' => 'week-1', 'week_date' => 'JULY 6-12', 'month' => 7, 'year' => 2030)),
				array(array('meeting_week_id' => 'week-1', 'role' => 'platform', 'first_name' => 'Group', 'last_name' => 'Two')),
			);
			$GLOBALS['wpdb'] = $db;
			$support = (new ReflectionMethod(Exports::class, 'support_rows'))->invoke(null, array(1, 2), 7, 2030);
			self::assertContains('Group Two', $support[1][0]);
			self::assertStringContainsString('sa.group_id IN (%d,%d)', $db->queries[1]);
			self::assertStringContainsString('p.id = sa.participant_id', $db->queries[1]);
			self::assertStringNotContainsString('p.group_id', $db->queries[1]);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_support_and_service_exports_say_when_a_printed_name_waits(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$support = static function ( string $is_draft, array $events = array() ): bool {
				$db              = new CongregationExportWpdb();
				$db->result_sets = array(
					array( array( 'id' => 'week-1', 'week_date' => 'JULY 6-12', 'month' => 7, 'year' => 2030 ) ),
					array( array( 'meeting_week_id' => 'week-1', 'role' => 'platform', 'is_draft' => $is_draft, 'first_name' => 'Group', 'last_name' => 'Two' ) ),
					$events,
				);
				$GLOBALS['wpdb'] = $db;
				return ( new ReflectionMethod( Exports::class, 'support_rows' ) )->invoke( null, array( 1, 2 ), 7, 2030 )[2];
			};
			self::assertFalse( $support( '0' ) );
			self::assertTrue( $support( '1' ) );
			// The assembly cancels both meetings, so the page shows a dash instead of the name.
			self::assertFalse( $support( '1', array( array( 'id' => 'assembly', 'type' => 'assembly', 'label' => 'Circuit assembly', 'start_date' => '2030-07-08', 'end_date' => '2030-07-14' ) ) ) );

			$service = static function ( string $is_draft ): bool {
				$db              = new CongregationExportWpdb();
				$db->result_sets = array(
					array( array( 'id' => 'cart-1', 'kind' => 'cart_group', 'slot_key' => '2030-W27', 'assignment_date' => '2030-07-06', 'group_id' => 1, 'participant_id' => null, 'is_draft' => $is_draft, 'row_version' => 1, 'group_label' => 'Group 1', 'group_active' => 1, 'group_deleted_at' => null, 'first_name' => null, 'last_name' => null, 'participant_active' => null, 'is_elder' => null, 'is_ministerial_servant' => null, 'join_date' => null, 'leave_date' => null, 'away_periods' => null, 'private_payload_encrypted' => null ) ),
				);
				$GLOBALS['wpdb'] = $db;
				return ( new ReflectionMethod( Exports::class, 'service_schedule_rows' ) )->invoke( null, array( 1 ), 7, 2030 )[2];
			};
			self::assertFalse( $service( '0' ) );
			self::assertTrue( $service( '1' ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_a_draft_roster_pdf_says_so_at_the_top_of_every_page(): void {
		$rows  = array_fill( 0, 24, array( 'Cart group', 'Sat, Jul 6, 2030', 'Group 1', 'Assigned' ) );
		$build = static fn( bool $draft ): string => ( new ReflectionMethod( Exports::class, 'support_pdf' ) )->invoke( null, 'Service schedule', 'All authorized groups — 2030-07', array( 'Schedule', 'Date', 'Assignment', 'Status' ), $rows, true, null, $draft );
		$pages = ( new \Smalot\PdfParser\Parser() )->parseContent( $build( true ) )->getPages();
		self::assertGreaterThan( 1, count( $pages ) );
		foreach ( $pages as $page ) {
			self::assertStringContainsString( Exports::DRAFT_LINE, $page->getText() );
		}
		self::assertStringNotContainsString( 'Draft', ( new \Smalot\PdfParser\Parser() )->parseContent( $build( false ) )->getText() );

		$html = static fn( mixed ...$draft ): string => ( new ReflectionMethod( Exports::class, 'support_pdf_html' ) )->invoke( null, 'Support roster', 'JULY', array( 'Meeting date' ), array( array( 'JULY 11' ) ), false, null, ...$draft );
		self::assertSame( $html(), $html( false ) );
		self::assertStringNotContainsString( 'draft', $html() );
	}

	public function test_field_service_export_keeps_reports_owned_by_a_previous_group(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = new CongregationExportWpdb();
			$db->result_sets = array(
				array(
					array(
						'first_name'               => 'Moved',
						'last_name'                => 'Publisher',
						'id'                       => 'report-1',
						'group_id'                 => 1,
						'ministry'                 => 1,
						'bible_studies'            => 2,
						'hours'                    => '3.5',
						'credit_hours'             => '12.50',
						'pioneer_aux'              => 0,
						'remarks'                   => '',
						'private_payload_encrypted' => null,
					),
				),
			);
			$GLOBALS['wpdb'] = $db;

			$export = ( new ReflectionMethod( Exports::class, 'field_service_rows' ) )->invoke( null, 1, 7, 2030 );

			self::assertSame( 'Moved Publisher', $export[1][0][0] );
			self::assertSame( array( 'Hours', 'Credit hours' ), array_slice( $export[0], 5, 2 ) );
			self::assertSame( array( 3.5, 12.5 ), array_slice( $export[1][0], 5, 2 ) );
			self::assertStringContainsString( 'r.id IS NOT NULL AND r.group_id = %d', $db->queries[0] );
			self::assertStringContainsString( 'r.id IS NULL AND p.active = 1 AND p.group_id = %d', $db->queries[0] );
			self::assertStringContainsString( 'p.join_date IS NULL OR p.join_date <= %s', $db->queries[0] );
			self::assertStringContainsString( 'p.leave_date IS NULL OR p.leave_date >= %s', $db->queries[0] );
			self::assertSame( array( '2030-07-31', '2030-07-01' ), array_slice( $db->prepared_calls[0]['args'], -2 ) );
			self::assertStringNotContainsString( 'r.group_id = %d\n\t\t\t\t WHERE p.group_id', $db->queries[0] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_field_service_export_read_clears_stale_errors_and_fails_closed(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = new CongregationExportWpdb();
			$db->last_error   = 'stale export error';
			$db->result_error = 'forced field-service export failure';
			$GLOBALS['wpdb'] = $db;

			try {
				( new ReflectionMethod( Exports::class, 'field_service_rows' ) )->invoke( null, 1, 7, 2030 );
				self::fail( 'Expected a failed field-service export read to fail closed.' );
			} catch ( ReflectionException $error ) {
				self::assertInstanceOf( RuntimeException::class, $error->getPrevious() );
				self::assertSame( 'Export query failed.', $error->getPrevious()?->getMessage() );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Export query failed.', $error->getMessage() );
			}
			self::assertSame( array( '' ), $db->result_entry_errors );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_service_schedule_export_includes_assigned_and_empty_enabled_slots(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = new CongregationExportWpdb();
			$db->result_sets = array(
				array(
					array(
						'id'                      => 'cart-1',
						'kind'                    => 'cart_group',
						'slot_key'                => '2030-W27',
						'assignment_date'         => '2030-07-06',
						'group_id'                => 1,
						'participant_id'          => null,
						'row_version'             => 1,
						'group_label'             => 'Group 1',
						'group_active'            => 1,
						'group_deleted_at'        => null,
						'first_name'              => null,
						'last_name'               => null,
						'participant_active'      => null,
						'is_elder'                => null,
						'is_ministerial_servant'  => null,
						'join_date'               => null,
						'leave_date'              => null,
						'away_periods'             => null,
						'private_payload_encrypted' => null,
					),
					array(
						'id'                      => 'weekday-1',
						'kind'                    => 'weekday_group_lead',
						'slot_key'                => '2030-W27',
						'assignment_date'         => '2030-07-02',
						'group_id'                => 1,
						'participant_id'          => 'person-1',
						'row_version'             => 2,
						'group_label'             => 'Group 1',
						'group_active'            => 1,
						'group_deleted_at'        => null,
						'first_name'              => 'Alex',
						'last_name'               => 'Example',
						'participant_active'      => 1,
						'is_elder'                => 0,
						'is_ministerial_servant'  => 1,
						'join_date'               => null,
						'leave_date'              => null,
						'away_periods'             => null,
						'private_payload_encrypted' => Security::encrypt_json(
							array(
								'notes'       => 'Private export note',
								'awayPeriods' => array(
									array(
										'start' => '2030-07-02',
										'end'   => '2030-07-02',
										'days'  => 'both',
										'note'  => 'Private export absence',
									),
								),
							),
							'participant.private',
							'person-1',
							1
						),
					),
					array(
						'id'                      => 'afternoon-1',
						'kind'                    => 'first_week_afternoon_lead',
						'slot_key'                => '2030-07',
						'assignment_date'         => '2030-07-01',
						'group_id'                => 2,
						'participant_id'          => 'person-2',
						'row_version'             => 1,
						'group_label'             => 'Group 2',
						'group_active'            => 1,
						'group_deleted_at'        => null,
						'first_name'              => 'Elder',
						'last_name'               => 'Example',
						'participant_active'      => 1,
						'is_elder'                => 1,
						'is_ministerial_servant'  => 0,
						'join_date'               => null,
						'leave_date'              => null,
						'away_periods'             => '[]',
						'private_payload_encrypted' => null,
					),
				),
			);
			$GLOBALS['wpdb'] = $db;

			$service = ( new ReflectionMethod( Exports::class, 'service_schedule_rows' ) )->invoke( null, array( 1, 2 ), 7, 2030 );

			self::assertSame( array( 'Schedule', 'Date', 'Assignment', 'Status' ), $service[0] );
			self::assertCount( 11, $service[1] );
			self::assertContains( array( 'Cart group', 'Sat, Jul 6, 2030', 'Group 1', 'Assigned' ), $service[1] );
			self::assertContains( array( 'Weekday group lead', 'Tue, Jul 2, 2030', 'Alex Example — Group 1', 'Review required' ), $service[1] );
			self::assertContains( array( 'First-week afternoon lead', 'Mon, Jul 1, 2030', 'Elder Example — Group 2', 'Assigned' ), $service[1] );
			self::assertStringNotContainsString( 'Private export', wp_json_encode( $service ) );
			self::assertSame( 8, count( array_filter( $service[1], static fn( array $row ): bool => 'Unassigned' === $row[3] ) ) );
			self::assertCount( 1, $db->queries, 'Export shaping must not perform mobile archive or owner-month token reads per assignment.' );
			self::assertStringContainsString( 'a.kind = %s', $db->queries[0] );
			self::assertStringContainsString( 'p.id = a.participant_id', $db->queries[0] );
			self::assertStringNotContainsString( 'p.group_id = a.group_id', $db->queries[0] );
			self::assertSame(
				array(
					'wp_clm_service_schedule_assignments',
					'wp_clm_groups',
					'wp_clm_participants',
					'first_week_afternoon_lead',
					'2030-07-01',
					'2030-08-01',
					'cart_group',
					'weekday_group_lead',
					'2030-07-01',
					'2030-08-05',
				),
				$db->prepared_calls[0]['args']
			);

			$html = ( new ReflectionMethod( Exports::class, 'support_pdf_html' ) )->invoke(
				null,
				'Service schedule',
				'All authorized groups — 2030-07',
				$service[0],
				$service[1]
			);
			self::assertStringContainsString(
				'<div class="header"><h1>Service schedule</h1><p class="meta">All authorized groups - 2030-07</p></div>',
				$html
			);
			self::assertStringContainsString( '<div class="footer">Generated ', $html );
			self::assertStringContainsString( 'Private congregation roster', $html );
			self::assertStringNotContainsString( '<div class="contact-note">', $html );
			self::assertStringNotContainsString( 'cannot serve on the week assigned', $html );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_support_export_retains_saved_disabled_roles_with_configured_labels(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$GLOBALS['clm_test_congregation_profile']['supportRoles'] = array(
				'hallAttendant' => array(
					'label'         => 'Lobby steward',
					'enabled'       => false,
					'approvalField' => 'is_approved_hall_attendant',
					'kind'          => 'hall',
					'section'       => 'security',
					'genders'       => array( 'M', 'F' ),
					'meetingScope'  => 'both',
					'cooldownWeeks' => 2,
				),
				'platform'      => array(
					'label'         => 'Stage attendant',
					'enabled'       => true,
					'approvalField' => 'is_approved_platform',
					'kind'          => 'platform',
					'section'       => 'sound',
					'genders'       => array( 'M' ),
					'meetingScope'  => 'midweek',
					'cooldownWeeks' => 1,
				),
			);
			$db = new CongregationExportWpdb();
			$db->result_sets = array(
				array( array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'month' => 7, 'year' => 2030 ) ),
				array(
					array( 'meeting_week_id' => 'week-1', 'role' => 'hallAttendant', 'first_name' => 'Legacy', 'last_name' => 'Person' ),
					array( 'meeting_week_id' => 'week-1', 'role' => 'platform', 'first_name' => 'Current', 'last_name' => 'Person' ),
				),
			);
			$GLOBALS['wpdb'] = $db;

			$support = ( new ReflectionMethod( Exports::class, 'support_rows' ) )->invoke( null, array( 1 ), 7, 2030 );

			self::assertSame( array( 'Meeting date', 'Stage attendant', 'Lobby steward (disabled)' ), $support[0] );
			self::assertSame( array( 'JULY 4', 'Current Person', 'Legacy Person' ), $support[1][0] );
		} finally {
			$GLOBALS['wpdb']                          = $original;
			$GLOBALS['clm_test_congregation_profile'] = array();
		}
	}

	public function test_support_export_uses_monday_start_period_and_sorts_human_labels_chronologically(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = new CongregationExportWpdb();
			$db->result_sets = array(
				array(
					array( 'id' => 'august-13', 'week_date' => 'AUGUST 13', 'month' => 8, 'year' => 2026 ),
					array( 'id' => 'august-20', 'week_date' => 'AUGUST 20', 'month' => 8, 'year' => 2026 ),
					array( 'id' => 'august-27', 'week_date' => 'AUGUST 27', 'month' => 8, 'year' => 2026 ),
					array( 'id' => 'august-6', 'week_date' => 'AUGUST 6', 'month' => 8, 'year' => 2026 ),
					array( 'id' => 'september-10', 'week_date' => 'SEPTEMBER 10', 'month' => 9, 'year' => 2026 ),
					array( 'id' => 'september-3', 'week_date' => 'SEPTEMBER 3', 'month' => 9, 'year' => 2026 ),
				),
				array(
					array( 'meeting_week_id' => 'september-3', 'role' => 'platform', 'first_name' => 'Boundary', 'last_name' => 'Assignment' ),
				),
			);
			$GLOBALS['wpdb'] = $db;

			$support = ( new ReflectionMethod( Exports::class, 'support_rows' ) )->invoke( null, array( 1, 2 ), 8, 2026 );

			self::assertSame(
				array( 'AUGUST 6', 'AUGUST 13', 'AUGUST 20', 'AUGUST 27', 'SEPTEMBER 3' ),
				array_column( $support[1], 0 )
			);
			self::assertContains( 'Boundary Assignment', $support[1][4] );
			self::assertStringContainsString( 'WHERE year BETWEEN %d AND %d', $db->queries[0] );
			self::assertSame( array( 'wp_clm_meeting_weeks', 2025, 2027 ), $db->prepared_calls[0]['args'] );
			self::assertStringContainsString( 'sa.meeting_week_id IN (%s,%s,%s,%s,%s)', $db->queries[1] );
			self::assertStringNotContainsString( 'w.month = %d', $db->queries[1] );
			self::assertSame(
				array(
					'wp_clm_support_assignments',
					'wp_clm_participants',
					1,
					2,
					'august-6',
					'august-13',
					'august-20',
					'august-27',
					'september-3',
				),
				$db->prepared_calls[1]['args']
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_support_export_owns_new_year_thursday_by_december_monday_start(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = new CongregationExportWpdb();
			$db->result_sets = array(
				array(
					array( 'id' => 'january-8', 'week_date' => 'JANUARY 8', 'month' => 1, 'year' => 2026 ),
					array( 'id' => 'january-1', 'week_date' => 'JANUARY 1', 'month' => 1, 'year' => 2026 ),
					array( 'id' => 'december-25', 'week_date' => 'DECEMBER 25', 'month' => 12, 'year' => 2025 ),
				),
				array(),
			);
			$GLOBALS['wpdb'] = $db;

			$support = ( new ReflectionMethod( Exports::class, 'support_rows' ) )->invoke( null, array( 1 ), 12, 2025 );

			self::assertSame( array( 'DECEMBER 25', 'JANUARY 1' ), array_column( $support[1], 0 ) );
			self::assertSame( array( 'wp_clm_meeting_weeks', 2024, 2026 ), $db->prepared_calls[0]['args'] );
			self::assertContains( 'january-1', $db->prepared_calls[1]['args'] );
			self::assertNotContains( 'january-8', $db->prepared_calls[1]['args'] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_support_export_uses_the_circuit_visit_meeting_date(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = new CongregationExportWpdb();
			$db->result_sets = array(
				array(
					array( 'id' => 'september-3', 'week_date' => 'SEPTEMBER 3', 'month' => 9, 'year' => 2026 ),
				),
				array(),
				array(
					array(
						'id'         => 'visit-1',
						'type'       => 'circuit-visit',
						'label'      => 'Circuit visit',
						'start_date' => '2026-08-31',
						'end_date'   => '2026-09-06',
					),
				),
			);
			$GLOBALS['wpdb'] = $db;

			$support = ( new ReflectionMethod( Exports::class, 'support_rows' ) )->invoke( null, array( 1 ), 8, 2026 );

			self::assertSame( 'SEPTEMBER 1', $support[1][0][0] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_support_export_replaces_every_cancelled_week_assignment_with_a_dash(): void {
		$original = $GLOBALS['wpdb'];
		Support_Digests::reset_operational_week_cache();
		try {
			$db = new CongregationExportWpdb();
			$db->result_sets = array(
				array(
					array( 'id' => 'august-6', 'week_date' => 'AUGUST 6', 'month' => 8, 'year' => 2026 ),
					array( 'id' => 'august-13', 'week_date' => 'AUGUST 13', 'month' => 8, 'year' => 2026 ),
				),
				array(
					array( 'meeting_week_id' => 'august-13', 'role' => 'hallAttendant', 'first_name' => 'Old', 'last_name' => 'Assignment' ),
				),
				array(
					array(
						'id'         => 'assembly-1',
						'type'       => 'assembly',
						'label'      => 'Special assembly week',
						'start_date' => '2026-08-10',
						'end_date'   => '2026-08-16',
					),
				),
			);
			$GLOBALS['wpdb'] = $db;

			$support    = ( new ReflectionMethod( Exports::class, 'support_rows' ) )->invoke( null, array( 1 ), 8, 2026 );
			$role_count = count( $support[0] ) - 1;

			self::assertSame( 'AUGUST 6', $support[1][0][0] );
			self::assertSame( array_fill( 0, $role_count, '' ), array_slice( $support[1][0], 1 ) );
			self::assertSame( 'AUGUST 13', $support[1][1][0] );
			self::assertSame( array_fill( 0, $role_count, '-' ), array_slice( $support[1][1], 1 ) );

			$html = ( new ReflectionMethod( Exports::class, 'support_pdf_html' ) )->invoke(
				null,
				'Support roster',
				'August 2026',
				$support[0],
				$support[1]
			);
			self::assertSame( $role_count, substr_count( $html, '>-</td>' ) );
			self::assertSame( $role_count, substr_count( $html, '>UNASSIGNED</td>' ) );
			self::assertStringNotContainsString( 'Old Assignment', $html );
		} finally {
			Support_Digests::reset_operational_week_cache();
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_support_pdf_month_label_uses_the_owner_period_without_a_year(): void {
		$method = new ReflectionMethod( Exports::class, 'support_roster_month_label' );

		self::assertSame( 'AUGUST', $method->invoke( null, 8, 2026 ) );
		self::assertSame( 'DECEMBER', $method->invoke( null, 12, 2025 ) );
	}

	public function test_support_contact_note_uses_configured_labels_and_safe_fallbacks(): void {
		$had_profile      = array_key_exists( 'clm_test_congregation_profile', $GLOBALS );
		$original_profile = $GLOBALS['clm_test_congregation_profile'] ?? null;
		$method           = new ReflectionMethod( Exports::class, 'support_contact_note' );
		try {
			$GLOBALS['clm_test_congregation_profile'] = array(
				'supportSectionLabels' => array(
					'security' => 'Entry & Safety',
					'sound'    => 'Audio & Video',
				),
			);
			Congregation_Profile::reset();

			$full = $method->invoke(
				null,
				array(
					'supportSecurityContact' => 'Sec <Lead>',
					'supportSecurityPhone'   => '+27 & 10',
					'supportSoundContact'    => 'Sound Lead',
					'supportSoundPhone'      => '082 000 0000',
				)
			);
			self::assertSame(
				'If you cannot serve on the week assigned to you, please notify Sec <Lead> (+27 & 10) for Entry & Safety or Sound Lead (082 000 0000) for Audio & Video.',
				$full
			);

			$partial = $method->invoke(
				null,
				array(
					'supportSecurityContact' => '',
					'supportSecurityPhone'   => 'must-not-appear',
					'supportSoundContact'    => 'Sound Lead',
					'supportSoundPhone'      => '',
				)
			);
			self::assertStringContainsString( 'the brother on duty for Entry & Safety', $partial );
			self::assertStringContainsString( 'Sound Lead for Audio & Video', $partial );
			self::assertStringNotContainsString( 'must-not-appear', $partial );

			$blank = $method->invoke(
				null,
				array(
					'supportSecurityContact' => '',
					'supportSecurityPhone'   => '',
					'supportSoundContact'    => '',
					'supportSoundPhone'      => '',
				)
			);
			self::assertSame(
				'Please notify the brother on duty if you cannot serve on the week assigned to you.',
				$blank
			);

			$html = ( new ReflectionMethod( Exports::class, 'support_pdf_html' ) )->invoke(
				null,
				'Support roster',
				'AUGUST',
				array( 'Meeting date', 'Hall attendant' ),
				array( array( 'AUGUST 6', 'Example Person' ) ),
				false,
				$full
			);
			self::assertStringContainsString( '<div class="contact-note">', $html );
			self::assertStringContainsString( 'Sec &lt;Lead&gt; (+27 &amp; 10)', $html );
			self::assertStringContainsString( 'Audio &amp; Video', $html );
			self::assertStringNotContainsString( 'Sec <Lead>', $html );
		} finally {
			if ( $had_profile ) {
				$GLOBALS['clm_test_congregation_profile'] = $original_profile;
			} else {
				unset( $GLOBALS['clm_test_congregation_profile'] );
			}
			Congregation_Profile::reset();
		}
	}

	public function test_support_pdf_larger_typography_still_fits_one_landscape_a4_page(): void {
		$headers = array(
			'Meeting date',
			'Hall attendant',
			'Parking attendant 1',
			'Parking attendant 2',
			'Roving microphone - left',
			'Roving microphone - right',
			'Platform',
			'Sound operator 1',
			'Sound operator 2',
		);
		$rows    = array();
		foreach ( array( 'AUGUST 6', 'AUGUST 13', 'AUGUST 20', 'AUGUST 27', 'SEPTEMBER 3' ) as $week ) {
			$rows[] = array(
				$week,
				'Alexander Example-Surname',
				'Benjamin Longname Example',
				'Christopher Example',
				'Daniel Example',
				'Emmanuel Example',
				'Frederick Example',
				'',
				'',
			);
		}
		$html = ( new ReflectionMethod( Exports::class, 'support_pdf_html' ) )->invoke(
			null,
			'Support roster',
			'AUGUST',
			$headers,
			$rows,
			false,
			'If you cannot serve on the week assigned to you, please notify Alexander Example-Surname (+27 82 123 4567) for Security or Benjamin Longname Example (+27 82 987 6543) for Sound.'
		);
		self::assertStringContainsString( '<div class="header"><h1>Support roster</h1><p class="meta">AUGUST</p></div>', $html );
		self::assertStringNotContainsString( 'Private congregation roster', $html );
		self::assertStringContainsString( 'Alexander Example-Surname (+27 82 123 4567)', $html );
		self::assertStringContainsString( 'font-size:10pt', $html );
		self::assertStringContainsString( 'th{background:#243b53;color:#fff;font-size:9pt', $html );
		self::assertStringContainsString( '.unassigned{color:#9b1c1c;font-size:9pt', $html );

		$bytes = ( new ReflectionMethod( Exports::class, 'support_pdf' ) )->invoke(
			null,
			'Support roster',
			'AUGUST',
			$headers,
			$rows,
			false,
			'If you cannot serve on the week assigned to you, please notify Alexander Example-Surname (+27 82 123 4567) for Security or Benjamin Longname Example (+27 82 987 6543) for Sound.'
		);
		self::assertStringContainsString( '/MediaBox [0.000 0.000 841.890 595.280]', $bytes );
		$pdf = ( new Parser() )->parseContent( $bytes );
		self::assertCount( 1, $pdf->getPages() );
	}

	public function test_support_pdf_maximum_contact_values_keep_footer_on_one_page(): void {
		$had_profile      = array_key_exists( 'clm_test_congregation_profile', $GLOBALS );
		$original_profile = $GLOBALS['clm_test_congregation_profile'] ?? null;
		try {
			$GLOBALS['clm_test_congregation_profile'] = array(
				'supportSectionLabels' => array(
					'security' => str_repeat( '安', 80 ),
					'sound'    => str_repeat( '音', 80 ),
				),
			);
			Congregation_Profile::reset();

			$note = ( new ReflectionMethod( Exports::class, 'support_contact_note' ) )->invoke(
				null,
				array(
					'supportSecurityContact' => str_repeat( '守', 120 ),
					'supportSecurityPhone'   => str_repeat( '1', 40 ),
					'supportSoundContact'    => str_repeat( '響', 120 ),
					'supportSoundPhone'      => str_repeat( '2', 40 ),
				)
			);
			$headers = array(
				'Meeting date',
				'Hall attendant',
				'Parking attendant 1',
				'Parking attendant 2',
				'Roving microphone - left',
				'Roving microphone - right',
				'Platform',
				'Sound operator 1',
				'Sound operator 2',
			);
			$rows    = array();
			foreach ( array( 'AUGUST 6', 'AUGUST 13', 'AUGUST 20', 'AUGUST 27', 'SEPTEMBER 3' ) as $week ) {
				$rows[] = array(
					$week,
					'Alexander Example-Surname',
					'Benjamin Longname Example',
					'Christopher Example',
					'Daniel Example',
					'Emmanuel Example',
					'Frederick Example',
					'',
					'',
				);
			}

			$bytes = ( new ReflectionMethod( Exports::class, 'support_pdf' ) )->invoke(
				null,
				'Support roster',
				'AUGUST',
				$headers,
				$rows,
				false,
				$note
			);
			$pdf = ( new Parser() )->parseContent( $bytes );
			self::assertCount( 1, $pdf->getPages() );
			self::assertStringContainsString( 'Generated ', $pdf->getPages()[0]->getText() );

			$latin_note = str_replace(
				array( str_repeat( '守', 120 ), str_repeat( '響', 120 ), str_repeat( '安', 80 ), str_repeat( '音', 80 ) ),
				array( str_repeat( 'W', 120 ), str_repeat( 'W', 120 ), str_repeat( 'W', 80 ), str_repeat( 'W', 80 ) ),
				$note
			);
			$html       = ( new ReflectionMethod( Exports::class, 'support_pdf_html' ) )->invoke(
				null,
				'Support roster',
				'AUGUST',
				$headers,
				$rows,
				false,
				$latin_note
			);
			self::assertStringContainsString( '.contact-note{color:#364152;font-size:8.5pt;line-height:1.25;text-align:center;overflow-wrap:break-word}', $html );
			$latin_bytes = ( new ReflectionMethod( Exports::class, 'support_pdf' ) )->invoke(
				null,
				'Support roster',
				'AUGUST',
				$headers,
				$rows,
				false,
				$latin_note
			);
			self::assertCount( 1, ( new Parser() )->parseContent( $latin_bytes )->getPages() );
		} finally {
			if ( $had_profile ) {
				$GLOBALS['clm_test_congregation_profile'] = $original_profile;
			} else {
				unset( $GLOBALS['clm_test_congregation_profile'] );
			}
			Congregation_Profile::reset();
		}
	}

	public function test_support_export_is_a_single_page_landscape_a4_pdf(): void {
		$original              = $GLOBALS['wpdb'];
		$original_user_id      = (int) ( $GLOBALS['clm_test_current_user_id'] ?? 0 );
		$original_session      = (string) ( $GLOBALS['clm_test_session_token'] ?? '' );
		$original_cookie_user  = $GLOBALS['clm_test_auth_cookie_user_id'] ?? null;
		$original_ssl          = (bool) ( $GLOBALS['clm_test_ssl'] ?? false );
		$had_export_user       = array_key_exists( 9973, $GLOBALS['clm_test_users'] );
		$original_export_user  = $GLOBALS['clm_test_users'][9973] ?? null;
		try {
			$db = new CongregationExportWpdb();
			$contact_rows = array();
			foreach (
				array(
					'supportSecurityContact' => 'Philip Example',
					'supportSecurityPhone'   => '+27 82 111 2233',
					'supportSoundContact'    => 'Jonah Example',
					'supportSoundPhone'      => '+27 82 444 5566',
				) as $key => $value
			) {
				$contact_rows[] = array(
					'setting_key'   => $key,
					'setting_value' => Crypto::encrypt(
						wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
						'setting.private',
						$key,
						null
					),
					'is_encrypted'  => 1,
				);
			}
			$db->result_sets = array(
				array(
					array( 'id' => 'august-13', 'week_date' => 'AUGUST 13', 'month' => 8, 'year' => 2026 ),
					array( 'id' => 'august-20', 'week_date' => 'AUGUST 20', 'month' => 8, 'year' => 2026 ),
					array( 'id' => 'august-27', 'week_date' => 'AUGUST 27', 'month' => 8, 'year' => 2026 ),
					array( 'id' => 'august-6', 'week_date' => 'AUGUST 6', 'month' => 8, 'year' => 2026 ),
					array( 'id' => 'september-10', 'week_date' => 'SEPTEMBER 10', 'month' => 9, 'year' => 2026 ),
					array( 'id' => 'september-3', 'week_date' => 'SEPTEMBER 3', 'month' => 9, 'year' => 2026 ),
				),
				array(
					array( 'meeting_week_id' => 'august-6', 'role' => 'hallAttendant', 'first_name' => 'Alpha', 'last_name' => 'Example' ),
					array( 'meeting_week_id' => 'august-13', 'role' => 'platform', 'first_name' => 'Bravo', 'last_name' => 'Example' ),
					array( 'meeting_week_id' => 'september-3', 'role' => 'soundControl1', 'first_name' => 'Charlie', 'last_name' => 'Example' ),
				),
				array(),
				$contact_rows,
			);
			$GLOBALS['wpdb']                            = $db;
			$GLOBALS['clm_test_current_user_id']        = 9973;
			$GLOBALS['clm_test_users'][9973]            = new WP_User(
				9973,
				array(),
				array(
					Capabilities::MANAGE_SUPPORT_ROSTER => true,
				)
			);
			$GLOBALS['clm_test_ssl']                    = true;
			$GLOBALS['clm_test_session_token']          = 'support-export-session';
			$GLOBALS['clm_test_auth_cookie_user_id']    = 9973;

			$export = ( new ReflectionMethod( Exports::class, 'build_export' ) )->invoke(
				null,
				array(
					'definition'  => array(
						'dataset' => 'support',
						'format'  => 'pdf',
						'period'  => true,
					),
					'group_id'    => 1,
					'group_ids'   => array( 1, 2 ),
					'group_label' => 'Group 1',
					'month'       => 8,
					'year'        => 2026,
				)
			);

			self::assertSame( 'application/pdf', $export['mime'] );
			self::assertSame( 'clm-support-group-1-2026-08.pdf', $export['filename'] );
			self::assertSame( 5, $export['count'] );
			self::assertStringStartsWith( '%PDF-', $export['bytes'] );
			self::assertStringContainsString( '%%EOF', $export['bytes'] );
			self::assertStringContainsString( '/MediaBox [0.000 0.000 841.890 595.280]', $export['bytes'] );

			$pdf = ( new Parser() )->parseContent( $export['bytes'] );
			self::assertCount( 1, $pdf->getPages() );
			$text = preg_replace( '/\s+/', ' ', $pdf->getText() );
			self::assertIsString( $text );
			$uppercase_text = strtoupper( $text );
			self::assertStringContainsString( 'SUPPORT ROSTER AUGUST', $uppercase_text );
			self::assertStringNotContainsString( 'ALL AUTHORIZED GROUPS', $uppercase_text );
			self::assertStringNotContainsString( 'PRIVATE CONGREGATION ROSTER', $uppercase_text );
			$heading = strstr( $text, 'Meeting date', true );
			self::assertIsString( $heading );
			self::assertSame( 'SUPPORT ROSTER AUGUST ', $heading );
			self::assertMatchesRegularExpression( '/Generated \d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC$/', $text );
			self::assertStringContainsString( 'Alpha Example', $text );
			self::assertStringContainsString( 'Bravo Example', $text );
			self::assertStringContainsString( 'Charlie Example', $text );
			self::assertStringContainsString( 'Philip Example (+27 82 111 2233)', $text );
			self::assertStringContainsString( 'Jonah Example (+27 82 444 5566)', $text );
			self::assertStringNotContainsString( 'A256GCM', $text );
			self::assertStringContainsString( 'UNASSIGNED', $text );
			self::assertStringContainsString( 'SEPTEMBER 3', $text );
			self::assertStringNotContainsString( 'SEPTEMBER 10', $text );
			$week_positions = array_map(
				static fn( string $label ): int|false => strpos( $text, $label ),
				array( 'AUGUST 6', 'AUGUST 13', 'AUGUST 20', 'AUGUST 27', 'SEPTEMBER 3' )
			);
			self::assertNotContains( false, $week_positions );
			self::assertSame( $week_positions, array_values( array_unique( $week_positions ) ) );
			$chronological_positions = $week_positions;
			sort( $chronological_positions, SORT_NUMERIC );
			self::assertSame( $chronological_positions, $week_positions );
		} finally {
			$GLOBALS['wpdb']                         = $original;
			$GLOBALS['clm_test_current_user_id']     = $original_user_id;
			$GLOBALS['clm_test_session_token']       = $original_session;
			$GLOBALS['clm_test_auth_cookie_user_id'] = $original_cookie_user;
			$GLOBALS['clm_test_ssl']                 = $original_ssl;
			if ( $had_export_user ) {
				$GLOBALS['clm_test_users'][9973] = $original_export_user;
			} else {
				unset( $GLOBALS['clm_test_users'][9973] );
			}
		}
	}

	public function test_schedule_slips_pdf_enforces_capability_and_nonce_and_audits_without_names(): void {
		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertIsArray( $types );
		self::assertArrayHasKey( 'schedule-slips-pdf', $types );
		self::assertSame(
			array(
				'dataset'    => 'schedule-slips',
				'format'     => 'pdf',
				'capability' => 'clm_manage_meeting_program',
				'period'     => true,
			),
			$types['schedule-slips-pdf']
		);

		$original             = $GLOBALS['wpdb'];
		$original_user_id     = (int) ( $GLOBALS['clm_test_current_user_id'] ?? 0 );
		$original_session     = (string) ( $GLOBALS['clm_test_session_token'] ?? '' );
		$original_cookie_user = $GLOBALS['clm_test_auth_cookie_user_id'] ?? null;
		$original_ssl         = (bool) ( $GLOBALS['clm_test_ssl'] ?? false );
		$had_export_user      = array_key_exists( 9974, $GLOBALS['clm_test_users'] );
		$original_export_user = $GLOBALS['clm_test_users'][9974] ?? null;
		$original_user_meta   = $GLOBALS['clm_test_user_meta'] ?? array();
		try {
			$db = new class() {
				public string $prefix     = 'wp_';
				public string $last_error = '';
				public int $insert_id     = 1;
				/** @var list<array<int,array<string,mixed>>> */
				public array $result_sets = array();
				/** @var list<string> */
				public array $queries = array();
				/** @var list<array{table:string,data:array<string,mixed>}> */
				public array $inserts = array();

				public function prepare( string $query, mixed ...$args ): string {
					unset( $args );
					return $query;
				}

				/** @return array<int,array<string,mixed>> */
				public function get_results( string $query, mixed $output = null ): array {
					unset( $output );
					$this->queries[] = $query;
					return array_shift( $this->result_sets ) ?? array();
				}

				public function get_var( string $query ): ?string {
					$this->queries[] = $query;
					if ( str_contains( $query, 'SELECT label FROM' ) ) {
						return 'Group 1';
					}
					return null;
				}

				/** @return list<int> */
				public function get_col( string $query ): array {
					$this->queries[] = $query;
					return array( 1, 2 );
				}

				/** @param array<string,mixed> $data */
				public function insert( string $table, array $data ): int {
					$this->inserts[] = array( 'table' => $table, 'data' => $data );
					return 1;
				}
			};
			$GLOBALS['wpdb']                         = $db;
			$GLOBALS['clm_test_current_user_id']     = 9974;
			$GLOBALS['clm_test_ssl']                 = true;
			$GLOBALS['clm_test_session_token']       = 'slips-export-session';
			$GLOBALS['clm_test_auth_cookie_user_id'] = 9974;
			$GLOBALS['clm_test_user_meta'][9974]     = array( 'clm_overseer_groups' => array( 1, 2 ) );

			// Without clm_manage_meeting_program capability, authorization is denied.
			$GLOBALS['clm_test_users'][9974] = new WP_User(
				9974,
				array(),
				array( Capabilities::ACCESS_CONSOLE => true )
			);
			$authorize_context = new ReflectionMethod( Exports::class, 'authorize_context' );
			$denied            = $authorize_context->invoke(
				null,
				array( 'type' => 'schedule-slips-pdf', 'groupId' => 1, 'month' => 7, 'year' => 2030 )
			);
			self::assertInstanceOf( WP_Error::class, $denied );
			self::assertSame( 'clm_export_forbidden', $denied->get_error_code() );

			// With capability, authorization succeeds and binds nonce to type, group, and period.
			$GLOBALS['clm_test_users'][9974] = new WP_User(
				9974,
				array(),
				array(
					Capabilities::ACCESS_CONSOLE         => true,
					Capabilities::MANAGE_MEETING_PROGRAM => true,
				)
			);
			$context = $authorize_context->invoke(
				null,
				array( 'type' => 'schedule-slips-pdf', 'groupId' => 1, 'month' => 7, 'year' => 2030 )
			);
			self::assertIsArray( $context );
			self::assertSame( 'schedule-slips-pdf', $context['type'] );

			$nonce_action = new ReflectionMethod( Exports::class, 'nonce_action' );
			$slips_action = $nonce_action->invoke( null, $context );
			$s140_action  = $nonce_action->invoke( null, array_merge( $context, array( 'type' => 'schedule-pdf' ) ) );
			$other_month  = $nonce_action->invoke( null, array_merge( $context, array( 'month' => 8 ) ) );
			self::assertNotSame( $slips_action, $s140_action );
			self::assertNotSame( $slips_action, $other_month );

			// build_export() routes schedule-slips to Schedule_Export::build_slips().
			$result_sets     = array(
				array(
					array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'bible_reading' => 'PSALMS 1-3', 'month' => 7, 'year' => 2030 ),
				),
				array(
					array( 'id' => 'student', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'part_type' => 'conversation', 'requires_assistant' => 1, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				),
				array(
					array( 'meeting_part_id' => 'student', 'role' => 'student', 'first_name' => 'Amy', 'last_name' => 'Student', 'gender' => 'F' ),
					array( 'meeting_part_id' => 'student', 'role' => 'assistant', 'first_name' => 'Beth', 'last_name' => 'Helper', 'gender' => 'F' ),
				),
				array(),
			);
			$db->result_sets = $result_sets;
			$export = ( new ReflectionMethod( Exports::class, 'build_export' ) )->invoke( null, $context );
			self::assertSame( 'application/pdf', $export['mime'] );
			self::assertSame( 'S-89_2030_07.pdf', $export['filename'] );
			self::assertSame( 1, $export['count'] );
			self::assertStringStartsWith( '%PDF-', $export['bytes'] );
			self::assertStringContainsString( '%%EOF', $export['bytes'] );

			// Empty nonce is rejected before building or auditing.
			$prepare = new ReflectionMethod( Exports::class, 'prepare_stream_export' );
			$out_ctx = null;
			try {
				$prepare->invokeArgs(
					null,
					array(
						array( 'type' => 'schedule-slips-pdf', 'groupId' => 1, 'month' => 7, 'year' => 2030 ),
						'',
						&$out_ctx,
					)
				);
				self::fail( 'Expected empty nonce to be rejected.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Nonce verification failed.', $error->getMessage() );
			}
			self::assertSame( array(), $db->inserts );

			// A valid nonce streams the file and records one audit entry that names no one.
			$db->result_sets = $result_sets;
			$out_ctx         = null;
			$streamed        = $prepare->invokeArgs(
				null,
				array(
					array( 'type' => 'schedule-slips-pdf', 'groupId' => 1, 'month' => 7, 'year' => 2030 ),
					wp_create_nonce( $slips_action ),
					&$out_ctx,
				)
			);
			self::assertStringStartsWith( '%PDF-', (string) ( $streamed['bytes'] ?? $streamed['export']['bytes'] ?? '' ) );
			self::assertCount( 1, $db->inserts );
			$row = (string) wp_json_encode( $db->inserts[0]['data'] );
			self::assertStringContainsString( 'export.stream', $row );
			self::assertStringContainsString( 'schedule-slips', $row );
			foreach ( array( 'Amy', 'Student', 'Beth', 'Helper' ) as $name ) {
				self::assertStringNotContainsString( $name, $row );
			}
		} finally {
			$GLOBALS['wpdb']                         = $original;
			$GLOBALS['clm_test_current_user_id']     = $original_user_id;
			$GLOBALS['clm_test_session_token']       = $original_session;
			$GLOBALS['clm_test_auth_cookie_user_id'] = $original_cookie_user;
			$GLOBALS['clm_test_ssl']                 = $original_ssl;
			$GLOBALS['clm_test_user_meta']           = $original_user_meta;
			if ( $had_export_user ) {
				$GLOBALS['clm_test_users'][9974] = $original_export_user;
			} else {
				unset( $GLOBALS['clm_test_users'][9974] );
			}
		}
	}

	public function test_schedule_single_slip_pdf_enforces_whole_congregation_scope_request_bound_nonce_and_privacy_safe_audit(): void {
		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertIsArray( $types );
		self::assertArrayHasKey( 'schedule-single-slip-pdf', $types );
		self::assertSame(
			array(
				'dataset'    => 'schedule-single-slip',
				'format'     => 'pdf',
				'capability' => 'clm_manage_meeting_program',
				'period'     => true,
			),
			$types['schedule-single-slip-pdf']
		);

		$original             = $GLOBALS['wpdb'];
		$original_user_id     = (int) ( $GLOBALS['clm_test_current_user_id'] ?? 0 );
		$original_session     = (string) ( $GLOBALS['clm_test_session_token'] ?? '' );
		$original_cookie_user = $GLOBALS['clm_test_auth_cookie_user_id'] ?? null;
		$original_ssl         = (bool) ( $GLOBALS['clm_test_ssl'] ?? false );
		$had_export_user      = array_key_exists( 9975, $GLOBALS['clm_test_users'] );
		$original_export_user = $GLOBALS['clm_test_users'][9975] ?? null;
		$original_user_meta   = $GLOBALS['clm_test_user_meta'] ?? array();
		try {
			$db = new class() {
				public string $prefix     = 'wp_';
				public string $last_error = '';
				public int $insert_id     = 1;
				/** @var list<int> */
				public array $user_groups = array( 1, 2 );
				/** @var list<array<int,array<string,mixed>>> */
				public array $result_sets = array();
				/** @var list<string> */
				public array $queries = array();
				/** @var list<array{table:string,data:array<string,mixed>}> */
				public array $inserts = array();

				public function prepare( string $query, mixed ...$args ): string {
					unset( $args );
					return $query;
				}

				/** @return array<int,array<string,mixed>> */
				public function get_results( string $query, mixed $output = null ): array {
					unset( $output );
					$this->queries[] = $query;
					return array_shift( $this->result_sets ) ?? array();
				}

				public function get_var( string $query ): ?string {
					$this->queries[] = $query;
					if ( str_contains( $query, 'SELECT label FROM' ) ) {
						return 'Group 1';
					}
					return null;
				}

				/** @return list<int> */
				public function get_col( string $query ): array {
					$this->queries[] = $query;
					if ( str_contains( $query, 'og.user_id' ) ) {
						return $this->user_groups;
					}
					return array( 1, 2 );
				}

				/** @param array<string,mixed> $data */
				public function insert( string $table, array $data ): int {
					$this->inserts[] = array( 'table' => $table, 'data' => $data );
					return 1;
				}
			};
			$GLOBALS['wpdb']                         = $db;
			$GLOBALS['clm_test_current_user_id']     = 9975;
			$GLOBALS['clm_test_ssl']                 = true;
			$GLOBALS['clm_test_session_token']       = 'single-slip-export-session';
			$GLOBALS['clm_test_auth_cookie_user_id'] = 9975;

			$authorize_context = new ReflectionMethod( Exports::class, 'authorize_context' );
			$base_params       = array(
				'type'      => 'schedule-single-slip-pdf',
				'month'     => 7,
				'year'      => 2030,
				'weekId'    => 'week-1',
				'partId'    => 'student-part',
				'classroom' => 'main',
			);

			// Single-group overseer with clm_manage_meeting_program is denied (whole-congregation scope required).
			$db->user_groups                     = array( 1 );
			$GLOBALS['clm_test_user_meta'][9975] = array( 'clm_overseer_groups' => array( 1 ) );
			$GLOBALS['clm_test_users'][9975]     = new WP_User(
				9975,
				array(),
				array(
					Capabilities::ACCESS_CONSOLE         => true,
					Capabilities::MANAGE_MEETING_PROGRAM => true,
				)
			);
			$group_cache = new ReflectionProperty( \CLM\OverseerSuite\Access::class, 'group_cache' );
			$group_cache->setValue( null, array() );
			$single_group_denied = $authorize_context->invoke( null, $base_params );
			self::assertInstanceOf( WP_Error::class, $single_group_denied );
			self::assertSame( 'clm_congregation_scope_required', $single_group_denied->get_error_code() );
			self::assertSame( 403, $single_group_denied->get_error_data()['status'] ?? null );

			// Whole-congregation midweek manager succeeds and binds nonce to weekId, partId, and classroom.
			$db->user_groups                     = array( 1, 2 );
			$GLOBALS['clm_test_user_meta'][9975] = array( 'clm_overseer_groups' => array( 1, 2 ) );
			$group_cache->setValue( null, array() );
			$context                             = $authorize_context->invoke( null, $base_params );
			self::assertIsArray( $context );
			self::assertSame( 'schedule-single-slip-pdf', $context['type'] );
			self::assertSame( 'week-1', $context['week_id'] );
			self::assertSame( 'student-part', $context['part_id'] );
			self::assertSame( 'main', $context['classroom'] );

			$nonce_action  = new ReflectionMethod( Exports::class, 'nonce_action' );
			$action_main   = $nonce_action->invoke( null, $context );
			$action_aux    = $nonce_action->invoke( null, array_merge( $context, array( 'classroom' => 'aux_1' ) ) );
			$action_part   = $nonce_action->invoke( null, array_merge( $context, array( 'part_id' => 'other-part' ) ) );
			$action_week   = $nonce_action->invoke( null, array_merge( $context, array( 'week_id' => 'week-2' ) ) );
			self::assertNotSame( $action_main, $action_aux );
			self::assertNotSame( $action_main, $action_part );
			self::assertNotSame( $action_main, $action_week );

			$result_sets     = array(
				array(
					array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'bible_reading' => 'PSALMS 1-3', 'month' => 7, 'year' => 2030 ),
				),
				array(
					array( 'id' => 'student-part', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'part_type' => 'conversation', 'requires_assistant' => 1, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				),
				array(
					array( 'meeting_part_id' => 'student-part', 'role' => 'student', 'classroom' => 'main', 'first_name' => 'Amy', 'last_name' => 'Student', 'gender' => 'F' ),
					array( 'meeting_part_id' => 'student-part', 'role' => 'assistant', 'classroom' => 'main', 'first_name' => 'Beth', 'last_name' => 'Helper', 'gender' => 'F' ),
				),
				array(),
			);
			$db->result_sets = $result_sets;
			$prepare         = new ReflectionMethod( Exports::class, 'prepare_stream_export' );
			$out_ctx         = null;
			$streamed        = $prepare->invokeArgs(
				null,
				array(
					$base_params,
					wp_create_nonce( $action_main ),
					&$out_ctx,
				)
			);
			self::assertStringStartsWith( '%PDF-', (string) ( $streamed['bytes'] ?? '' ) );
			self::assertSame( 'S-89_2030_07_04_part_4.pdf', (string) ( $streamed['filename'] ?? '' ) );
			self::assertCount( 1, $db->inserts );
			$row = (string) wp_json_encode( $db->inserts[0]['data'] );
			self::assertStringContainsString( 'export.stream', $row );
			self::assertStringContainsString( 'schedule-single-slip', $row );
			foreach ( array( 'Amy', 'Student', 'Beth', 'Helper', 'Starting a Conversation' ) as $sensitive ) {
				self::assertStringNotContainsString( $sensitive, $row );
			}
		} finally {
			$GLOBALS['wpdb']                         = $original;
			$GLOBALS['clm_test_current_user_id']     = $original_user_id;
			$GLOBALS['clm_test_session_token']       = $original_session;
			$GLOBALS['clm_test_auth_cookie_user_id'] = $original_cookie_user;
			$GLOBALS['clm_test_ssl']                 = $original_ssl;
			$GLOBALS['clm_test_user_meta']           = $original_user_meta;
			if ( $had_export_user ) {
				$GLOBALS['clm_test_users'][9975] = $original_export_user;
			} else {
				unset( $GLOBALS['clm_test_users'][9975] );
			}
		}
	}

	public function test_zip_rejects_invalid_and_path_traversal_entry_names(): void {
		$invalid_names = array(
			'',
			'../escape.xml',
			'word/../document.xml',
			'word/file name.xml',
			'word\\document.xml',
			str_repeat( 'a', 181 ),
		);

		foreach ( $invalid_names as $name ) {
			try {
				Exports::zip( array( $name => 'content' ) );
				self::fail( 'Expected invalid archive entry name to throw: ' . $name );
			} catch ( \RuntimeException $error ) {
				self::assertSame( 'Invalid archive entry.', $error->getMessage() );
			}
		}

		$bytes = Exports::zip(
			array(
				'[Content_Types].xml'          => '<Types/>',
				'_rels/.rels'                  => '<Relationships/>',
				'word/document.xml'            => '<w:document/>',
				'word/_rels/document.xml.rels' => '<Relationships/>',
				'word/styles.xml'              => '<w:styles/>',
			)
		);
		self::assertStringStartsWith( "PK\x03\x04", $bytes );

		$path = tempnam( sys_get_temp_dir(), 'clm-zip-' );
		self::assertIsString( $path );
		try {
			self::assertNotFalse( file_put_contents( $path, $bytes ) );
			$zip = new ZipArchive();
			self::assertTrue( $zip->open( $path, ZipArchive::CHECKCONS ) === true );
			self::assertSame( 5, $zip->numFiles );
			self::assertSame( '<w:document/>', $zip->getFromName( 'word/document.xml' ) );
			$zip->close();
		} finally {
			@unlink( $path );
		}
	}

	public function test_zip_enforces_source_and_archive_size_bounds(): void {
		try {
			Exports::zip( array( 'oversized.txt' => str_repeat( 'a', 12582913 ) ) );
			self::fail( 'Expected archive source exceeding MAX_ARCHIVE_SOURCE_BYTES to throw.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Archive source is too large.', $error->getMessage() );
		}

		$many_entries = array();
		for ( $i = 0; $i < 76610; $i++ ) {
			$many_entries[ sprintf( 'd/%0178d', $i ) ] = '';
		}
		try {
			Exports::zip( $many_entries );
			self::fail( 'Expected packed archive exceeding MAX_EXPORT_BYTES to throw.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Archive export is too large.', $error->getMessage() );
		}
	}

	public function test_html_and_xml_strip_forbidden_xml_1_0_code_points_and_escape_entities(): void {
		$input = "Alpha\x00\x08\x0B\x0C\x1F\t\n\r<tag attr=\"1\" & '2'>";

		self::assertSame(
			"Alpha\t\n\r&lt;tag attr=&quot;1&quot; &amp; &apos;2&apos;&gt;",
			Exports::html( $input )
		);
		self::assertSame(
			"Alpha\t\n\r&lt;tag attr=&quot;1&quot; &amp; &apos;2&apos;&gt;",
			Exports::xml( $input )
		);
	}
}
