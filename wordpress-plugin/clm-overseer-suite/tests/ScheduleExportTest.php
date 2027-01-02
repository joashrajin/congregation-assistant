<?php

declare(strict_types=1);

use CLM\OverseerSuite\Schedule_Export;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

final class ScheduleExportWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<array<int,array<string,mixed>>> */
	public array $result_sets = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared_calls = array();
	public int $fail_result_call = 0;
	private int $result_calls = 0;

	public function prepare( string $query, mixed ...$args ): string {
		$placeholder_count = preg_match_all( '/(?<!%)%[dfis]/', $query );
		if ( false === $placeholder_count || $placeholder_count !== count( $args ) ) {
			throw new LogicException( 'Schedule export test query has a placeholder/argument mismatch.' );
		}
		$this->prepared_calls[] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $query;
	}

	/** @return array<int,array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		++$this->result_calls;
		$this->queries[] = $query;
		if ( $this->result_calls === $this->fail_result_call ) {
			$this->last_error = 'Simulated schedule export read failure.';
			return array();
		}
		$this->last_error = '';
		return array_shift( $this->result_sets ) ?? array();
	}

	public function get_var( string $query ): string {
		$this->queries[] = $query;
		return '"Sample Congregation"';
	}
}

final class ScheduleExportTest extends TestCase {
	/** @var array<string,mixed> */
	private array $original_profile;

	protected function setUp(): void {
		$this->original_profile = $GLOBALS['clm_test_congregation_profile'];
		$GLOBALS['clm_test_congregation_profile'] = array_merge(
			$this->original_profile,
			array( 'congregationName' => 'Sample Congregation' )
		);
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_congregation_profile'] = $this->original_profile;
	}

	public function test_running_times_start_at_the_configured_midweek_time(): void {
		$original_profile = $GLOBALS['clm_test_congregation_profile'];
		$GLOBALS['clm_test_congregation_profile'] = array('midweekStartTime' => '18:30');
		try {
			$method = new ReflectionMethod(Schedule_Export::class, 'start_times');
			self::assertSame(
				array(
					'talk' => '18:30',
					'song' => '18:40',
				),
				$method->invoke(
					null,
					array(
						array(
							'id'                => 'song',
							'partType'          => 'song',
							'section'           => 'living',
							'title'             => 'Song 1',
							'duration'          => null,
							'startTimeOverride' => null,
						),
						array(
							'id'                => 'talk',
							'partType'          => 'talk',
							'section'           => 'treasures',
							'title'             => 'Talk',
							'duration'          => 10,
							'startTimeOverride' => null,
						),
					)
				)
			);
		} finally {
			$GLOBALS['clm_test_congregation_profile'] = $original_profile;
		}
	}

	public function test_builds_local_style_s140_html_with_running_times_and_names(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = $this->database();
			$GLOBALS['wpdb'] = $db;
			$export = Schedule_Export::build( array( 1, 2 ), 7, 2030, 'html' );

			self::assertSame( 'S-140_2030_07.html', $export['filename'] );
			self::assertSame( 'text/html; charset=UTF-8', $export['mime'] );
			self::assertSame( 1, $export['count'] );
			self::assertStringContainsString( 'MIDWEEK MEETING SCHEDULE: JULY 2030', strtoupper( $export['bytes'] ) );
			self::assertStringContainsString( '#BE8900', $export['bytes'] );
			self::assertStringContainsString( '#575A5D', $export['bytes'] );
			self::assertStringContainsString( '#7E0024', $export['bytes'] );
			self::assertStringContainsString( 'CHAIRMAN: Br. Chris Chairman', $export['bytes'] );
			self::assertStringContainsString( 'Student: </span><span class="name-bold">Sis Amy Student', $export['bytes'] );
			self::assertStringContainsString( '<span class="part-time">19:11</span>', $export['bytes'] );
			self::assertStringContainsString( 'Please refer to your Life and Ministry Meeting Workbook', $export['bytes'] );
			self::assertStringContainsString( 'a.group_id IN (%d,%d)', $db->queries[2] );
			self::assertStringContainsString( 'p.id = a.participant_id', $db->queries[2] );
			self::assertStringNotContainsString( 'p.group_id', $db->queries[2] );
			self::assertSame(
				array( 'wp_clm_assignments', 'wp_clm_participants', 'wp_clm_meeting_parts', 1, 2, 'week-1' ),
				$db->prepared_calls[2]['args']
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_database_error_cannot_be_exported_as_a_blank_schedule(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db                   = $this->database();
			$db->fail_result_call = 3;
			$GLOBALS['wpdb']       = $db;

			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessage( 'Meeting schedule export data is unavailable.' );
			Schedule_Export::build( array( 1, 2 ), 7, 2030, 'pdf' );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_middle_song_is_the_first_living_part_in_every_export_format(): void {
		$document        = $this->full_pdf_document();
		$html_method     = new ReflectionMethod( Schedule_Export::class, 'html' );
		$pdf_html_method = new ReflectionMethod( Schedule_Export::class, 'pdf_html' );
		$docx_method     = new ReflectionMethod( Schedule_Export::class, 'docx_week_table' );
		$times_method    = new ReflectionMethod( Schedule_Export::class, 'start_times' );
		$html_method->setAccessible( true );
		$pdf_html_method->setAccessible( true );
		$docx_method->setAccessible( true );
		$times_method->setAccessible( true );

		$rendered = array(
			'HTML' => $html_method->invoke( null, $document ),
			'PDF'  => $pdf_html_method->invoke( null, $document ),
			'Word' => $docx_method->invoke( null, $document['weeks'][0], $document['congregation'] ),
		);

		foreach ( $rendered as $format => $output ) {
			self::assertIsString( $output );
			$uppercase = strtoupper( $output );
			$ministry        = strpos( $uppercase, 'APPLY YOURSELF TO THE FIELD MINISTRY' );
			$ministry_part   = strpos( $uppercase, 'EXPLAINING YOUR BELIEFS' );
			$living          = strpos( $uppercase, 'LIVING AS CHRISTIANS' );
			$middle          = strpos( $uppercase, 'SONG 49' );
			$living_part     = strpos( $uppercase, '“TO OBEY IS BETTER THAN A SACRIFICE”' );
			$cbs             = strpos( $uppercase, 'CONGREGATION BIBLE STUDY' );
			$concluding      = strpos( $uppercase, 'CONCLUDING COMMENTS' );
			$closing         = strpos( $uppercase, 'SONG 153 AND PRAYER' );
			$living_offset   = false === $living ? 0 : $living;
			$middle_time     = strpos( $uppercase, '19:52', $living_offset );
			$living_time     = strpos( $uppercase, '19:56', $living_offset );
			$cbs_time        = strpos( $uppercase, '20:11', $living_offset );
			$concluding_time = strpos( $uppercase, '20:41', $living_offset );
			$closing_time    = strpos( $uppercase, '20:44', $living_offset );

			self::assertNotFalse( $ministry, $format . ' export is missing the Ministry heading.' );
			self::assertNotFalse( $ministry_part, $format . ' export is missing the final Ministry part.' );
			self::assertNotFalse( $living, $format . ' export is missing the Living heading.' );
			self::assertNotFalse( $middle_time, $format . ' export is missing the middle-song time.' );
			self::assertNotFalse( $middle, $format . ' export is missing the middle song.' );
			self::assertNotFalse( $living_time, $format . ' export is missing the first numbered Living time.' );
			self::assertNotFalse( $living_part, $format . ' export is missing the first numbered Living part.' );
			self::assertNotFalse( $cbs_time, $format . ' export is missing the Congregation Bible Study time.' );
			self::assertNotFalse( $cbs, $format . ' export is missing the Congregation Bible Study.' );
			self::assertNotFalse( $concluding_time, $format . ' export is missing the concluding-comments time.' );
			self::assertNotFalse( $concluding, $format . ' export is missing the concluding comments.' );
			self::assertNotFalse( $closing_time, $format . ' export is missing the closing-song time.' );
			self::assertNotFalse( $closing, $format . ' export is missing the closing song.' );
			self::assertTrue(
				$ministry < $ministry_part
					&& $ministry_part < $living
					&& $living < $middle_time
					&& $middle_time < $middle
					&& $middle < $living_time
					&& $living_time < $living_part
					&& $living_part < $cbs_time
					&& $cbs_time < $cbs
					&& $cbs < $concluding_time
					&& $concluding_time < $concluding
					&& $concluding < $closing_time
					&& $closing_time < $closing,
				$format . ' export must place the middle song first under Living.'
			);
		}

		$start_times = $times_method->invoke( null, $document['weeks'][0]['parts'] );
		self::assertIsArray( $start_times );
		self::assertSame( '19:52', $start_times['middle-song'] );
		self::assertSame( '19:56', $start_times['living-talk'] );
		self::assertSame( '20:11', $start_times['cbs'] );
		self::assertSame( '20:41', $start_times['concluding'] );
		self::assertSame( '20:44', $start_times['closing-song'] );
		self::assertSame( '20:49', $start_times['closing-prayer'] );
	}

	public function test_only_first_plain_living_song_becomes_the_first_living_part(): void {
		$groups_method = new ReflectionMethod( Schedule_Export::class, 'part_groups' );
		$groups_method->setAccessible( true );
		$part = static fn( string $id, string $section, string $type, string $title ): array => array(
			'id'       => $id,
			'section'  => $section,
			'partType' => $type,
			'title'    => $title,
		);
		$groups = $groups_method->invoke(
			null,
			array(
				$part( 'ministry', 'ministry', 'conversation', 'Starting a Conversation' ),
				$part( 'living-talk', 'living', 'discussion', 'Local Needs' ),
				$part( 'middle-song', 'living', 'song', 'Song 49' ),
				$part( 'extra-song', 'living', 'song', 'Song 77' ),
				$part( 'closing-song', 'living', 'song', 'Song 153 and Prayer' ),
			)
		);

		self::assertIsArray( $groups );
		self::assertSame( array( 'ministry' ), array_column( $groups['ministry'], 'id' ) );
		self::assertSame( array( 'middle-song', 'living-talk', 'extra-song', 'closing-song' ), array_column( $groups['living'], 'id' ) );
	}

	public function test_august_export_includes_the_september_thursday_from_its_august_week(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = $this->boundaryDatabase(
				array(
					$this->weekRow( 'august-27', 'AUGUST 27', 8, 2026 ),
					$this->weekRow( 'september-3', 'SEPTEMBER 3', 9, 2026 ),
					$this->weekRow( 'september-10', 'SEPTEMBER 10', 9, 2026 ),
				)
			);
			$GLOBALS['wpdb'] = $db;

			$export = Schedule_Export::build( array( 1 ), 8, 2026, 'html' );

			self::assertSame( 2, $export['count'] );
			self::assertStringContainsString( 'Date: AUGUST 27', $export['bytes'] );
			self::assertStringContainsString( 'Date: SEPTEMBER 3', $export['bytes'] );
			self::assertStringNotContainsString( 'Date: SEPTEMBER 10', $export['bytes'] );
			self::assertStringContainsString( 'MIDWEEK MEETING SCHEDULE: AUGUST 2026', strtoupper( $export['bytes'] ) );
			self::assertStringNotContainsString( 'MIDWEEK MEETING SCHEDULE: SEPTEMBER 2026', strtoupper( $export['bytes'] ) );
			self::assertStringContainsString( 'WHERE year BETWEEN %d AND %d', $db->queries[0] );
			self::assertStringContainsString( 'mp.meeting_week_id IN (%s,%s)', $db->queries[1] );
			self::assertSame(
				array( 'wp_clm_meeting_weeks', 2025, 2027 ),
				$db->prepared_calls[0]['args']
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_december_export_owns_the_new_year_thursday_from_its_monday_start(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$GLOBALS['wpdb'] = $this->boundaryDatabase(
				array(
					$this->weekRow( 'december-25', 'DECEMBER 25', 12, 2025 ),
					$this->weekRow( 'january-1', 'JANUARY 1', 12, 2025 ),
					$this->weekRow( 'january-8', 'JANUARY 8', 1, 2026 ),
				)
			);

			$export = Schedule_Export::build( array( 1 ), 12, 2025, 'html' );

			self::assertSame( 2, $export['count'] );
			self::assertStringContainsString( 'Date: JANUARY 1', $export['bytes'] );
			self::assertStringNotContainsString( 'Date: JANUARY 8', $export['bytes'] );
			self::assertStringContainsString( 'MIDWEEK MEETING SCHEDULE: DECEMBER 2025', strtoupper( $export['bytes'] ) );
			self::assertLessThan(
				strpos( $export['bytes'], 'Date: JANUARY 1' ),
				strpos( $export['bytes'], 'Date: DECEMBER 25' )
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_no_meeting_event_uses_the_resolved_monday_to_sunday_range(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = $this->boundaryDatabase(
				array(
					$this->weekRow( 'september-3', 'SEPTEMBER 3', 9, 2026 ),
				),
				array(
					array(
						'id'         => 'assembly-current-week',
						'type'       => 'assembly',
						'label'      => 'Circuit assembly',
						'start_date' => '2026-08-31',
						'end_date'   => '2026-08-31',
					),
				)
			);
			$GLOBALS['wpdb'] = $db;

			$export = Schedule_Export::build( array( 1 ), 8, 2026, 'html' );

			self::assertStringContainsString( 'No meeting', $export['bytes'] );
			self::assertStringContainsString( 'Circuit assembly', $export['bytes'] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_no_meeting_event_after_the_resolved_sunday_does_not_cancel_the_week(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$GLOBALS['wpdb'] = $this->boundaryDatabase(
				array(
					$this->weekRow( 'september-3', 'SEPTEMBER 3', 9, 2026 ),
				),
				array(
					array(
						'id'         => 'assembly-next-week',
						'type'       => 'assembly',
						'label'      => 'Next week assembly',
						'start_date' => '2026-09-07',
						'end_date'   => '2026-09-07',
					),
				)
			);

			$export = Schedule_Export::build( array( 1 ), 8, 2026, 'html' );

			self::assertStringNotContainsString( 'No meeting', $export['bytes'] );
			self::assertStringNotContainsString( 'Next week assembly', $export['bytes'] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_circuit_visit_exports_the_configured_operational_day_without_cancelling(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$part            = static fn( string $id, int $number, string $title, string $type ): array => array(
				'id'                  => $id,
				'meeting_week_id'     => 'september-3',
				'section'             => 'living',
				'part_number'         => $number,
				'title'               => $title,
				'duration'            => null,
				'part_type'           => $type,
				'requires_assistant'  => 0,
				'song_number'         => null,
				'delegated'           => 0,
				'start_time_override' => null,
				'is_placeholder'      => 0,
			);
			$GLOBALS['wpdb'] = $this->boundaryDatabase(
				array(
					$this->weekRow( 'september-3', 'SEPTEMBER 3', 9, 2026 ),
				),
				array(
					array(
						'id'         => 'visit-1',
						'type'       => 'circuit-visit',
						'label'      => 'Circuit overseer visit',
						'start_date' => '2026-08-31',
						'end_date'   => '2026-09-06',
					),
				),
				array(
					$part( 'cbs', 12, 'Congregation Bible Study', 'cbs' ),
					$part( 'concluding', 14, 'Concluding Comments', 'concludingComments' ),
					$part( 'closing-song', 15, 'Song 56 and Prayer', 'song' ),
					$part( 'closing-prayer', 16, 'Closing Prayer', 'prayer' ),
				)
			);

			$export = Schedule_Export::build( array( 1 ), 8, 2026, 'html' );

			self::assertStringContainsString( 'Date: SEPTEMBER 1', $export['bytes'] );
			self::assertStringNotContainsString( 'Date: SEPTEMBER 3', $export['bytes'] );
			self::assertStringNotContainsString( 'No meeting', $export['bytes'] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_schedule_export_refuses_legacy_duplicate_circuit_visit_programs(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$GLOBALS['wpdb'] = $this->boundaryDatabase(
				array( $this->weekRow( 'october-1', 'OCTOBER 1', 10, 2026 ) ),
				array(
					array(
						'id'                    => 'visit-a',
						'type'                  => 'circuit-visit',
						'label'                 => 'First stored visit',
						'start_date'            => '2026-09-28',
						'end_date'              => '2026-10-04',
						'circuit_overseer_name' => 'First Overseer',
						'service_talk_title'    => 'First Service Talk',
						'closing_song_number'   => null,
					),
					array(
						'id'                    => 'visit-b',
						'type'                  => 'circuit-visit',
						'label'                 => 'Second stored visit',
						'start_date'            => '2026-09-28',
						'end_date'              => '2026-10-04',
						'circuit_overseer_name' => 'Second Overseer',
						'service_talk_title'    => 'Second Service Talk',
						'closing_song_number'   => null,
					),
				)
			);

			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessage( 'Resolve the duplicate circuit-visit events' );
			Schedule_Export::build( array( 1 ), 9, 2026, 'html' );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_circuit_visit_export_projects_the_external_service_talk_and_hides_stored_cbs_assignments(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$part = static fn( string $id, int $number, string $title, ?int $duration, string $type ): array => array(
				'id'                  => $id,
				'meeting_week_id'     => 'october-1',
				'section'             => 'living',
				'part_number'         => $number,
				'title'               => $title,
				'duration'            => $duration,
				'part_type'           => $type,
				'requires_assistant'  => 0,
				'song_number'         => null,
				'delegated'           => 0,
				'start_time_override' => null,
				'is_placeholder'      => 0,
			);
			$db              = new ScheduleExportWpdb();
			$db->result_sets = array(
				array( $this->weekRow( 'october-1', 'OCTOBER 1', 10, 2026 ) ),
				array(
					$part( 'living-discussion', 11, 'Local Needs', 15, 'discussion' ),
					$part( 'cbs', 12, 'Congregation Bible Study', 30, 'cbs' ),
					$part( 'middle-song', 13, 'Song 90', null, 'song' ),
					$part( 'concluding', 14, 'Concluding Comments', 3, 'concludingComments' ),
					$part( 'closing-song', 15, 'Song 56 and Prayer', null, 'song' ),
					$part( 'closing-prayer', 16, 'Closing Prayer', null, 'prayer' ),
				),
				array(
					array( 'meeting_part_id' => 'cbs', 'role' => 'conductor', 'first_name' => 'Stored', 'last_name' => 'Conductor', 'gender' => 'M' ),
					array( 'meeting_part_id' => 'cbs', 'role' => 'reader', 'first_name' => 'Stored', 'last_name' => 'Reader', 'gender' => 'M' ),
				),
				array(
					array(
						'id'                     => 'visit-1',
						'type'                   => 'circuit-visit',
						'label'                  => 'Circuit visit',
						'start_date'             => '2026-09-28',
						'end_date'               => '2026-10-04',
						'notes'                  => null,
						'circuit_overseer_name' => 'Visiting Overseer',
						'service_talk_title'     => 'Remain Spiritually Awake',
						'closing_song_number'    => null,
					),
				),
			);
			$GLOBALS['wpdb'] = $db;

			$export = Schedule_Export::build( array( 1 ), 9, 2026, 'html' );
			$visible = strtoupper( html_entity_decode( strip_tags( $export['bytes'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

			self::assertSame( 1, $export['count'] );
			self::assertStringContainsString( 'DATE: SEPTEMBER 29', $visible );
			self::assertStringContainsString( 'REMAIN SPIRITUALLY AWAKE', $visible );
			self::assertStringContainsString( 'CIRCUIT OVERSEER: VISITING OVERSEER', preg_replace( '/\s+/', ' ', $visible ) ?? $visible );
			self::assertStringContainsString( 'SONG TBD AND PRAYER', $visible );
			self::assertStringNotContainsString( 'CONGREGATION BIBLE STUDY', $visible );
			self::assertStringNotContainsString( 'STORED CONDUCTOR', $visible );
			self::assertStringNotContainsString( 'STORED READER', $visible );
			self::assertLessThan( strpos( $visible, 'REMAIN SPIRITUALLY AWAKE' ), strpos( $visible, 'CONCLUDING COMMENTS' ) );
			self::assertLessThan( strpos( $visible, 'SONG TBD AND PRAYER' ), strpos( $visible, 'REMAIN SPIRITUALLY AWAKE' ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_boundary_headers_use_requested_schedule_month_in_pdf_and_docx(): void {
		$week = array(
			'id'             => 'september-3',
			'weekDate'       => 'SEPTEMBER 3',
			'bibleReading'   => 'TEST',
			'month'          => 9,
			'year'           => 2026,
			'scheduleMonth'  => 8,
			'scheduleYear'   => 2026,
			'parts'          => array(),
			'noMeetingLabel' => 'Circuit assembly',
		);

		$pdf = ( new ReflectionMethod( Schedule_Export::class, 'pdf_header_row' ) )->invoke( null, $week, 'Sample' );
		self::assertIsString( $pdf );
		self::assertStringContainsString( 'MIDWEEK MEETING SCHEDULE: AUGUST 2026', $pdf );
		self::assertStringNotContainsString( 'SCHEDULE: SEPTEMBER 2026', $pdf );

		$docx = ( new ReflectionMethod( Schedule_Export::class, 'docx_header_rows' ) )->invoke( null, $week, 'Sample', null );
		self::assertIsString( $docx );
		self::assertStringContainsString( 'MIDWEEK MEETING SCHEDULE: AUGUST 2026', $docx );
		self::assertStringNotContainsString( 'SCHEDULE: SEPTEMBER 2026', $docx );
	}

	public function test_september_export_excludes_august_carry_over_and_includes_october_crossover(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$GLOBALS['wpdb'] = $this->boundaryDatabase(
				array(
					$this->weekRow( 'september-3', 'SEPTEMBER 3', 9, 2026 ),
					$this->weekRow( 'september-10', 'SEPTEMBER 10', 9, 2026 ),
					$this->weekRow( 'october-1', 'OCTOBER 1', 10, 2026 ),
				)
			);

			$export = Schedule_Export::build( array( 1 ), 9, 2026, 'html' );

			self::assertSame( 2, $export['count'] );
			self::assertStringNotContainsString( 'Date: SEPTEMBER 3', $export['bytes'] );
			self::assertStringContainsString( 'Date: SEPTEMBER 10', $export['bytes'] );
			self::assertStringContainsString( 'Date: OCTOBER 1', $export['bytes'] );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_builds_valid_portrait_s140_docx_with_exact_section_colours(): void {
		$original = $GLOBALS['wpdb'];
		$path = '';
		try {
			$GLOBALS['wpdb'] = $this->database();
			$export = Schedule_Export::build( array( 1, 2 ), 7, 2030, 'docx' );
			self::assertSame( 'S-140_2030_07.docx', $export['filename'] );
			self::assertStringStartsWith( "PK\x03\x04", $export['bytes'] );

			$temporary = tempnam( sys_get_temp_dir(), 'clm-s140-' );
			self::assertIsString( $temporary );
			$path = $temporary;
			self::assertNotFalse( file_put_contents( $path, $export['bytes'] ) );
			$zip = new ZipArchive();
			self::assertTrue( $zip->open( $path, ZipArchive::CHECKCONS ) === true );
			$xml = $zip->getFromName( 'word/document.xml' );
			$zip->close();
			self::assertIsString( $xml );
			self::assertStringContainsString( '<w:pgSz w:w="12240" w:h="15840"/>', $xml );
			self::assertStringContainsString( '<w:tblW w:w="11088" w:type="dxa"/>', $xml );
			self::assertStringContainsString( '<w:color w:val="BE8900"/>', $xml );
			self::assertStringContainsString( '<w:color w:val="575A5D"/>', $xml );
			self::assertStringContainsString( '<w:color w:val="7E0024"/>', $xml );
			self::assertStringContainsString( 'Br. Chris Chairman', $xml );
			self::assertStringContainsString( 'Sis Amy Student', $xml );
			self::assertStringContainsString( '19:11', $xml );
		} finally {
			$GLOBALS['wpdb'] = $original;
			if ( '' !== $path && is_file( $path ) ) {
				unlink( $path );
			}
		}
	}

	public function test_schedule_export_reuses_exports_helpers_and_strips_forbidden_xml_code_points(): void {
		$reflection = new ReflectionClass( Schedule_Export::class );
		foreach ( array( 'zip', 'html_escape', 'xml_escape', 'xml_text' ) as $method ) {
			self::assertFalse( $reflection->hasMethod( $method ), 'Schedule_Export should not duplicate ' . $method . '().' );
		}
		self::assertFalse( $reflection->hasConstant( 'MAX_ARCHIVE_SOURCE_BYTES' ) );

		$original = $GLOBALS['wpdb'];
		$path     = '';
		try {
			$db                         = $this->database();
			$db->result_sets[0][0]['bible_reading'] = "PSALMS\x00\x0B\x1F 1 & <2>";
			$GLOBALS['wpdb']            = $db;
			$html_export                = Schedule_Export::build( array( 1, 2 ), 7, 2030, 'html' );
			self::assertStringContainsString( 'PSALMS 1 &amp; &lt;2&gt;', $html_export['bytes'] );
			self::assertStringNotContainsString( "\x00", $html_export['bytes'] );
			self::assertStringNotContainsString( "\x0B", $html_export['bytes'] );
			self::assertStringNotContainsString( "\x1F", $html_export['bytes'] );

			$db                         = $this->database();
			$db->result_sets[0][0]['bible_reading'] = "PSALMS\x00\x0B\x1F 1 & <2>";
			$GLOBALS['wpdb']            = $db;
			$docx_export                = Schedule_Export::build( array( 1, 2 ), 7, 2030, 'docx' );

			$temporary = tempnam( sys_get_temp_dir(), 'clm-s140-xml-' );
			self::assertIsString( $temporary );
			$path = $temporary;
			self::assertNotFalse( file_put_contents( $path, $docx_export['bytes'] ) );
			$zip = new ZipArchive();
			self::assertTrue( $zip->open( $path, ZipArchive::CHECKCONS ) === true );
			$xml = $zip->getFromName( 'word/document.xml' );
			$zip->close();
			self::assertIsString( $xml );
			self::assertStringContainsString( 'PSALMS 1 &amp; &lt;2&gt;', $xml );
			self::assertStringNotContainsString( "\x00", $xml );
			self::assertStringNotContainsString( "\x0B", $xml );
			self::assertStringNotContainsString( "\x1F", $xml );
			self::assertNotFalse( simplexml_load_string( $xml ) );
		} finally {
			$GLOBALS['wpdb'] = $original;
			if ( '' !== $path && is_file( $path ) ) {
				unlink( $path );
			}
		}
	}

	public function test_builds_valid_portrait_s140_pdf_with_schedule_text(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$GLOBALS['wpdb'] = $this->database();
			$export          = Schedule_Export::build( array( 1, 2 ), 7, 2030, 'pdf' );

			self::assertSame( 'S-140_2030_07.pdf', $export['filename'] );
			self::assertSame( 'application/pdf', $export['mime'] );
			self::assertSame( 1, $export['count'] );
			self::assertStringStartsWith( '%PDF-', $export['bytes'] );
			self::assertStringContainsString( '%%EOF', $export['bytes'] );
			self::assertStringContainsString( '/MediaBox [0.000 0.000 595.280 841.890]', $export['bytes'] );

			$pdf = ( new Parser() )->parseContent( $export['bytes'] );
			self::assertCount( 1, $pdf->getPages() );
			$text = $pdf->getText();
			self::assertStringContainsString( 'SAMPLE CONGREGATION', strtoupper( $text ) );
			self::assertStringContainsString( 'MIDWEEK MEETING SCHEDULE: JULY 2030', strtoupper( $text ) );
			self::assertStringContainsString( "TREASURES FROM GOD'S WORD", strtoupper( $text ) );
			self::assertStringContainsString( 'Br. Chris Chairman', $text );
			self::assertStringContainsString( 'Sis Amy Student', $text );
			self::assertStringContainsString( '19:11', $text );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_a_schedule_with_a_name_that_waits_says_draft_under_every_title(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$export = function ( string $format, array $draft_roles, array $events = array() ): string {
				$db = $this->database();
				// A second week, without names.
				$db->result_sets[0][] = $this->weekRow( 'week-2', 'JULY 11', 7, 2030 );
				foreach ( $db->result_sets[2] as &$assignment ) {
					$assignment['is_draft'] = in_array( $assignment['role'], $draft_roles, true ) ? '1' : '0';
				}
				unset( $assignment );
				$db->result_sets[3] = $events;
				$GLOBALS['wpdb']    = $db;
				return Schedule_Export::build( array( 1, 2 ), 7, 2030, $format )['bytes'];
			};
			$line   = 'Draft, not published yet';

			$published = $export( 'html', array() );
			self::assertStringNotContainsString( 'Draft', $published );
			$draft = $export( 'html', array( 'student' ) );
			self::assertSame( 2, substr_count( $draft, $line ), 'Each week is a page of its own.' );
			self::assertStringContainsString( 'JULY 2030</div><div class="date draft" style="color:#9B1C1C">' . $line . '</div>', $draft );
			self::assertSame( $published, str_replace( '<div class="date draft" style="color:#9B1C1C">' . $line . '</div>', '', $draft ), 'Nothing else changes.' );

			$pages = ( new Parser() )->parseContent( $export( 'pdf', array( 'chairman' ) ) )->getPages();
			self::assertCount( 2, $pages );
			foreach ( $pages as $page ) {
				self::assertStringContainsString( $line, $page->getText() );
			}
			self::assertStringNotContainsString( 'Draft', ( new Parser() )->parseContent( $export( 'pdf', array() ) )->getText() );
			self::assertSame( 2, substr_count( $this->document_xml( $export( 'docx', array( 'chairman' ) ) ), $line ) );
			self::assertStringNotContainsString( 'Draft', $this->document_xml( $export( 'docx', array() ) ) );

			// The name is not on the page when that week has no meeting.
			$assembly = array( array( 'id' => 'assembly', 'type' => 'assembly', 'label' => 'Circuit assembly', 'start_date' => '2030-07-04', 'end_date' => '2030-07-04' ) );
			$text     = $export( 'html', array( 'student' ), $assembly );
			self::assertStringContainsString( 'No meeting', $text );
			self::assertStringNotContainsString( 'Draft', $text );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_student_slips_stay_as_the_form_is_while_the_schedule_is_a_draft(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = $this->database();
			foreach ( $db->result_sets[2] as &$assignment ) {
				$assignment['is_draft'] = '1';
			}
			unset( $assignment );
			$GLOBALS['wpdb'] = $db;
			$text            = ( new Parser() )->parseContent( Schedule_Export::build_slips( array( 1, 2 ), 7, 2030 )['bytes'] )->getText();
			self::assertStringContainsString( 'Amy Student', $text );
			self::assertStringNotContainsString( 'Draft', $text );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	/** Verify that the direct PDF uses the local tool's fixed A4 column geometry. */
	public function test_pdf_uses_local_tool_a4_table_geometry(): void {
		$style_method = new ReflectionMethod( Schedule_Export::class, 'pdf_style' );
		$style_method->setAccessible( true );
		$style = $style_method->invoke( null );

		self::assertIsString( $style );
		self::assertStringContainsString( '@page{size:A4;margin:8mm}', $style );
		self::assertStringContainsString( '.page-break{height:0;page-break-before:always}', $style );
		self::assertStringContainsString( '.time-col{width:9.5%}', $style );
		self::assertStringContainsString( '.title-col{width:40.5%}', $style );
		self::assertStringContainsString( '.name-col{width:50%}', $style );
		self::assertStringContainsString( '.column-guide td{height:0;', $style );
		self::assertStringContainsString( '.part td{padding:4.5pt 2pt;', $style );
		self::assertStringContainsString( '.paired-layout{width:100%;border-collapse:collapse;table-layout:auto}', $style );
		self::assertStringContainsString( '.part .paired-layout .name{width:auto;font-size:9.5pt}', $style );
		self::assertStringContainsString( '.part .paired-layout .name-label{font-size:8.5pt}', $style );
		self::assertStringContainsString( '.workbook-note{position:absolute;', $style );

		$row_method = new ReflectionMethod( Schedule_Export::class, 'pdf_part_row' );
		$row_method->setAccessible( true );
		$row = $row_method->invoke(
			null,
			array(
				'title'     => 'Song 1 and Prayer',
				'duration'  => null,
				'partType'  => 'song',
				'delegated' => false,
			),
			'',
			'19:00'
		);

		self::assertIsString( $row );
		self::assertStringContainsString( 'class="time" width="9.5%"', $row );
		self::assertStringContainsString( 'class="title" width="40.5%"', $row );
		self::assertStringContainsString( 'class="name" width="50%"', $row );

		$prayer_row = $row_method->invoke(
			null,
			array(
				'title'       => 'Opening Prayer',
				'duration'    => null,
				'partType'    => 'prayer',
				'delegated'   => false,
				'assignments' => array(),
			),
			'',
			'19:05'
		);
		self::assertIsString( $prayer_row );
		self::assertStringContainsString( '<td class="time" width="9.5%">Prayer</td>', $prayer_row );
		self::assertStringContainsString( '<td class="title" width="40.5%">Opening Prayer</td>', $prayer_row );

		$paired_row = $row_method->invoke(
			null,
			array(
				'title'             => 'Starting a Conversation',
				'duration'          => 4,
				'partType'          => 'conversation',
				'requiresAssistant' => true,
				'delegated'         => false,
				'assignments'       => array(
					'student'   => array( 'firstName' => 'Marie Louise', 'lastName' => 'Oyono', 'gender' => 'F' ),
					'assistant' => array( 'firstName' => 'Matilda', 'lastName' => 'Featherstone', 'gender' => 'F' ),
				),
			),
			'',
			'19:31'
		);
		self::assertIsString( $paired_row );
		self::assertStringContainsString( '<td class="paired-details" colspan="2" width="90.5%">', $paired_row );
		self::assertStringContainsString( '<table class="paired-layout">', $paired_row );
		self::assertStringContainsString( 'Sis Marie Louise Oyono / Sis Matilda Featherstone', $paired_row );
		self::assertStringNotContainsString( 'class="name" width="50%"', $paired_row );
	}

	/** Verify a standard full local-style week stays on one A4 page with its footer. */
	public function test_pdf_keeps_standard_full_week_on_one_page(): void {
		$pdf_method = new ReflectionMethod( Schedule_Export::class, 'pdf' );
		$pdf_method->setAccessible( true );
		$bytes = $pdf_method->invoke( null, $this->full_pdf_document() );

		self::assertIsString( $bytes );
		$pdf = ( new Parser() )->parseContent( $bytes );
		self::assertCount( 1, $pdf->getPages() );

		$text = $pdf->getText();
		self::assertStringContainsString( 'Opening Prayer', $text );
		self::assertStringContainsString( 'Closing Prayer', $text );
		self::assertStringContainsString( 'Student & Assistant:', $text );
		self::assertStringContainsString( 'Student & Assistant: Sis Marie Louise Oyono / Sis Matilda Featherstone', $text );
		self::assertStringContainsString( 'Student & Assistant: Sis Rosemary Ndlovu / Sis Robyn De Wet', $text );
		self::assertStringContainsString( 'Congregation Bible Study', $text );
		self::assertStringContainsString( 'Please refer to your Life and Ministry Meeting Workbook', $text );
	}

	/** Verify impossible paired names still wrap without being clipped or losing the footer. */
	public function test_pdf_allows_extreme_paired_names_to_wrap_safely(): void {
		$document = $this->full_pdf_document();
		foreach ( $document['weeks'][0]['parts'] as &$part ) {
			if ( 'conversation' !== $part['partType'] ) {
				continue;
			}
			$part['assignments']['student'] = array(
				'firstName' => 'Alexandria Catherine',
				'lastName'  => 'Montgomery-Smythe',
				'gender'    => 'F',
			);
			$part['assignments']['assistant'] = array(
				'firstName' => 'Bartholomew Johannes',
				'lastName'  => 'van der Merwe-Featherstone',
				'gender'    => 'M',
			);
		}
		unset( $part );

		$pdf_method = new ReflectionMethod( Schedule_Export::class, 'pdf' );
		$pdf_method->setAccessible( true );
		$bytes = $pdf_method->invoke( null, $document );

		self::assertIsString( $bytes );
		$pdf = ( new Parser() )->parseContent( $bytes );
		self::assertCount( 1, $pdf->getPages() );
		$text = $pdf->getText();
		$normalized = preg_replace( '/\s+/u', ' ', $text );
		self::assertIsString( $normalized );
		self::assertStringContainsString(
			'Student & Assistant: Sis Alexandria Catherine Montgomery-Smythe / Br. Bartholomew Johannes van der Merwe-Featherstone',
			$normalized
		);
		self::assertStringContainsString( 'Please refer to your Life and Ministry Meeting Workbook', $text );
	}

	/** Verify Word compacts paired runs without forcing overflow-prone no-wrap behavior. */
	public function test_docx_compacts_paired_assignment_runs_without_forcing_no_wrap(): void {
		$docx_method = new ReflectionMethod( Schedule_Export::class, 'docx' );
		$docx_method->setAccessible( true );
		$bytes = $docx_method->invoke( null, $this->full_pdf_document() );

		self::assertIsString( $bytes );
		$temporary = tempnam( sys_get_temp_dir(), 'clm-s140-paired-' );
		self::assertIsString( $temporary );
		try {
			self::assertNotFalse( file_put_contents( $temporary, $bytes ) );
			$zip = new ZipArchive();
			self::assertTrue( $zip->open( $temporary, ZipArchive::CHECKCONS ) === true );
			$xml = $zip->getFromName( 'word/document.xml' );
			$zip->close();
			self::assertIsString( $xml );
			self::assertStringContainsString(
				'<w:sz w:val="17"/><w:szCs w:val="17"/></w:rPr><w:t xml:space="preserve">Student &amp; Assistant: </w:t>',
				$xml
			);
			self::assertStringContainsString(
				'<w:sz w:val="19"/><w:szCs w:val="19"/></w:rPr><w:t xml:space="preserve">Sis Marie Louise Oyono / Sis Matilda Featherstone</w:t>',
				$xml
			);
			self::assertStringNotContainsString( '<w:noWrap', $xml );
			self::assertStringNotContainsString( '<w:fitText', $xml );
		} finally {
			if ( is_file( $temporary ) ) {
				unlink( $temporary );
			}
		}
	}

	/** Verify explicit week boundaries produce exactly one PDF page per week. */
	public function test_pdf_keeps_one_page_per_week_for_a_full_month(): void {
		$document = $this->full_pdf_document();
		$week = $document['weeks'][0];
		$week['id'] = 'july-16';
		$week['weekDate'] = 'JULY 16';
		$week['bibleReading'] = 'JEREMIAH 16-17';
		$document['weeks'][] = $week;

		$pdf_method = new ReflectionMethod( Schedule_Export::class, 'pdf' );
		$pdf_method->setAccessible( true );
		$bytes = $pdf_method->invoke( null, $document );

		self::assertIsString( $bytes );
		$pdf = ( new Parser() )->parseContent( $bytes );
		self::assertCount( 2, $pdf->getPages() );
	}

	/** Verify no-meeting weeks keep their dedicated one-page notice. */
	public function test_pdf_keeps_no_meeting_week_on_one_page(): void {
		$document = $this->full_pdf_document();
		$document['weeks'][0]['parts'] = array();
		$document['weeks'][0]['noMeetingLabel'] = 'Circuit assembly';

		$pdf_method = new ReflectionMethod( Schedule_Export::class, 'pdf' );
		$pdf_method->setAccessible( true );
		$bytes = $pdf_method->invoke( null, $document );

		self::assertIsString( $bytes );
		$pdf = ( new Parser() )->parseContent( $bytes );
		self::assertCount( 1, $pdf->getPages() );
		$text = $pdf->getText();
		self::assertStringContainsString( 'NO MEETING', $text );
		self::assertStringContainsString( 'Circuit assembly', $text );
		self::assertStringNotContainsString( 'Please refer to your Life and Ministry Meeting Workbook', $text );
	}

	/** Verify Dompdf receives a real first row that fixes the three column widths. */
	public function test_pdf_markup_places_the_column_guide_before_the_spanning_header(): void {
		$html_method = new ReflectionMethod( Schedule_Export::class, 'pdf_html' );
		$html_method->setAccessible( true );
		$html = $html_method->invoke( null, $this->full_pdf_document() );

		self::assertIsString( $html );
		$guide = '<tr class="column-guide"><td width="9.5%"></td><td width="40.5%"></td><td width="50%"></td></tr>';
		self::assertStringContainsString( $guide, $html );
		self::assertLessThan( strpos( $html, '<tr class="header">' ), strpos( $html, $guide ) );
	}

	/** Verify delegated assignments use the same wording as the local export. */
	public function test_pdf_uses_local_pending_wording(): void {
		$name_method = new ReflectionMethod( Schedule_Export::class, 'pdf_name_cell' );
		$name_method->setAccessible( true );
		$name = $name_method->invoke(
			null,
			array(
				'partType' => 'discussion',
				'delegated' => true,
			),
			''
		);

		self::assertSame( '<span class="pending">&mdash; Pending</span>', $name );
	}

	/** Verify the new ministry discussion is exported as speaker work with no counsel minute. */
	public function test_what_would_you_say_exports_as_a_six_minute_non_student_assignment(): void {
		$part = array(
			'id'                => 'what-would-you-say',
			'section'           => 'ministry',
			'partType'          => 'whatWouldYouSay',
			'duration'          => 6,
			'delegated'         => false,
			'assignments'       => array(
				'speaker' => array(
					'firstName' => 'Alex',
					'lastName'  => 'Elder',
					'gender'    => 'M',
				),
			),
		);
		$name_method  = new ReflectionMethod( Schedule_Export::class, 'pdf_name_cell' );
		$clock_method = new ReflectionMethod( Schedule_Export::class, 'clock_advance' );
		$name          = $name_method->invoke( null, $part, '' );

		self::assertStringContainsString( 'Br. Alex Elder', $name );
		self::assertStringNotContainsString( 'Student', $name );
		self::assertSame( 6, $clock_method->invoke( null, $part ) );
	}

	/** "Talk by chairman" in the ministry prints the chairman's name, without "Student" and without a minute for counsel. */
	public function test_a_ministry_talk_by_the_chairman_prints_the_chairman(): void {
		$name  = array( 'firstName' => 'Alex', 'lastName' => 'Elder', 'gender' => 'M' );
		$part  = array(
			'id'          => 'chairman-talk',
			'section'     => 'ministry',
			'partType'    => 'chairmanTalk',
			'duration'    => 2,
			'delegated'   => false,
			'assignments' => array( 'chairman' => $name ),
		);
		$empty = array( 'assignments' => array() ) + $part;
		foreach ( array( 'html_name_cell', 'pdf_name_cell', 'docx_name_runs' ) as $format ) {
			$method = new ReflectionMethod( Schedule_Export::class, $format );
			self::assertStringContainsString( 'Br. Alex Elder', $method->invoke( null, $part, '' ), $format );
			self::assertStringContainsString( 'Br. Week Chairman', $method->invoke( null, $empty, 'Br. Week Chairman' ), $format );
			self::assertStringNotContainsString( 'Student', $method->invoke( null, $part, '' ), $format );
		}
		self::assertSame( 2, ( new ReflectionMethod( Schedule_Export::class, 'clock_advance' ) )->invoke( null, $part ) );
	}

	/** Verify HTML, PDF, and DOCX preserve exact blank-slot and edge-case assignee rules via the shared resolver. */
	public function test_schedule_export_assignee_resolution_preserves_html_pdf_and_docx_blank_slot_rules(): void {
		$html = new ReflectionMethod( Schedule_Export::class, 'html_name_cell' );
		$pdf  = new ReflectionMethod( Schedule_Export::class, 'pdf_name_cell' );
		$docx = new ReflectionMethod( Schedule_Export::class, 'docx_name_runs' );

		$part = static fn( string $type, array $extra = array() ): array => array_merge(
			array(
				'partType'          => $type,
				'section'           => 'treasures',
				'delegated'         => false,
				'requiresAssistant' => false,
				'assignments'       => array(),
			),
			$extra
		);

		// Unassigned chairman-driven parts emit an empty bold span in HTML, and empty strings in PDF/DOCX.
		foreach ( array( 'openingComments', 'concludingComments', 'chairmanTalk' ) as $type ) {
			$unassigned = $part( $type );
			self::assertSame( '<span class="name-bold"></span>', $html->invoke( null, $unassigned, '' ), $type . ' HTML' );
			self::assertSame( '', $pdf->invoke( null, $unassigned, '' ), $type . ' PDF' );
			self::assertSame( '', $docx->invoke( null, $unassigned, '' ), $type . ' DOCX' );
		}

		// Empty CBS row shows underscores without (Reader) in HTML, and empty strings in PDF/DOCX.
		$empty_cbs = $part( 'cbs', array( 'section' => 'living' ) );
		self::assertSame( '<span class="name-bold">________ / ________</span>', $html->invoke( null, $empty_cbs, '' ) );
		self::assertSame( '', $pdf->invoke( null, $empty_cbs, '' ) );
		self::assertSame( '', $docx->invoke( null, $empty_cbs, '' ) );

		// Partial CBS with conductor only omits (Reader) across all formats.
		$conductor_only_cbs = $part(
			'cbs',
			array(
				'section'     => 'living',
				'assignments' => array(
					'conductor' => array( 'firstName' => 'Noah', 'lastName' => 'Example', 'gender' => 'M' ),
				),
			)
		);
		self::assertSame( '<span class="name-bold">Br. Noah Example / ________</span>', $html->invoke( null, $conductor_only_cbs, '' ) );
		self::assertSame( '<span class="name-bold">Br. Noah Example / ________</span>', $pdf->invoke( null, $conductor_only_cbs, '' ) );
		$docx_conductor_only = (string) $docx->invoke( null, $conductor_only_cbs, '' );
		self::assertStringContainsString( 'Br. Noah Example / ________', $docx_conductor_only );
		self::assertStringNotContainsString( '(Reader)', $docx_conductor_only );

		// Partial CBS with reader only includes (Reader) across all formats.
		$reader_only_cbs = $part(
			'cbs',
			array(
				'section'     => 'living',
				'assignments' => array(
					'reader' => array( 'firstName' => 'Drew', 'lastName' => 'Example', 'gender' => 'M' ),
				),
			)
		);
		self::assertSame( '<span class="name-bold">________ / Br. Drew Example</span> <span class="name-label">(Reader)</span>', $html->invoke( null, $reader_only_cbs, '' ) );
		self::assertSame( '<span class="name-bold">________ / Br. Drew Example</span> <span class="name-label">(Reader)</span>', $pdf->invoke( null, $reader_only_cbs, '' ) );
		$docx_reader_only = (string) $docx->invoke( null, $reader_only_cbs, '' );
		self::assertStringContainsString( '________ / Br. Drew Example', $docx_reader_only );
		self::assertStringContainsString( ' (Reader)', $docx_reader_only );

		// Unassigned single-role parts show underscores in HTML and empty strings in PDF/DOCX.
		$single_role_cases = array(
			array( $part( 'prayer' ), '<span class="name-bold">________</span>' ),
			array( $part( 'bibleReading' ), '<span class="name-label">Student: </span><span class="name-bold">________</span>' ),
			array( $part( 'conversation', array( 'section' => 'ministry' ) ), '<span class="name-label">Student: </span><span class="name-bold">________</span>' ),
			array( $part( 'talk', array( 'section' => 'ministry' ) ), '<span class="name-label">Student: </span><span class="name-bold">________</span>' ),
			array( $part( 'talk', array( 'section' => 'treasures' ) ), '<span class="name-bold">________</span>' ),
			array( $part( 'discussion', array( 'section' => 'living' ) ), '<span class="name-bold">________</span>' ),
		);
		foreach ( $single_role_cases as [ $single_part, $expected_html ] ) {
			self::assertSame( $expected_html, $html->invoke( null, $single_part, '' ) );
			self::assertSame( '', $pdf->invoke( null, $single_part, '' ) );
			self::assertSame( '', $docx->invoke( null, $single_part, '' ) );
		}

		// Assistant-required ministry parts always show underscores across HTML, PDF, and DOCX.
		$assistant_part = $part( 'conversation', array( 'section' => 'ministry', 'requiresAssistant' => true ) );
		self::assertSame( '<span class="name-label">Student &amp; Assistant: </span><span class="name-bold">________ / ________</span>', $html->invoke( null, $assistant_part, '' ) );
		self::assertSame( '<span class="name-label">Student &amp; Assistant: </span><span class="name-bold">________ / ________</span>', $pdf->invoke( null, $assistant_part, '' ) );
		self::assertSame( '<span class="name-bold">________ / ________</span>', $pdf->invoke( null, $assistant_part, '', 'main', false ) );
		$docx_assistant = (string) $docx->invoke( null, $assistant_part, '' );
		self::assertStringContainsString( 'Student &amp; Assistant: ', $docx_assistant );
		self::assertStringContainsString( '________ / ________', $docx_assistant );
		self::assertStringNotContainsString( 'Student &amp; Assistant: ', (string) $docx->invoke( null, $assistant_part, '', false, 'main', false ) );

		// livingVideo returns empty when neither speaker nor chairman is present, and falls back to chairman otherwise.
		$video = $part( 'livingVideo', array( 'section' => 'living' ) );
		self::assertSame( '', $html->invoke( null, $video, '' ) );
		self::assertSame( '', $pdf->invoke( null, $video, '' ) );
		self::assertSame( '', $docx->invoke( null, $video, '' ) );
		self::assertSame( '<span class="name-bold">Br. Week Chairman</span>', $html->invoke( null, $video, 'Br. Week Chairman' ) );
		self::assertSame( '<span class="name-bold">Br. Week Chairman</span>', $pdf->invoke( null, $video, 'Br. Week Chairman' ) );
		self::assertStringContainsString( 'Br. Week Chairman', (string) $docx->invoke( null, $video, 'Br. Week Chairman' ) );

		// Delegated parts keep exact HTML UTF-8 em-dash, PDF &mdash;, and DOCX gold italic pending run.
		$delegated = $part( 'discussion', array( 'delegated' => true ) );
		self::assertSame( '<span class="pending">— Pending</span>', $html->invoke( null, $delegated, '' ) );
		self::assertSame( '<span class="pending">&mdash; Pending</span>', $pdf->invoke( null, $delegated, '' ) );
		$docx_pending = (string) $docx->invoke( null, $delegated, '' );
		self::assertStringContainsString( '— Pending', $docx_pending );
		self::assertStringContainsString( 'B8860B', $docx_pending );
		self::assertStringContainsString( 'w:val="18"', $docx_pending );

		// Circuit visit serviceTalk defaults blank externalSpeakerName to NAME TBD across all formats.
		$service_talk = $part( 'talk', array( 'section' => 'living', 'circuitVisitRole' => 'serviceTalk', 'externalSpeakerName' => '   ' ) );
		self::assertSame( '<span class="name-label">Circuit overseer: </span><span class="name-bold">NAME TBD</span>', $html->invoke( null, $service_talk, '' ) );
		self::assertSame( '<span class="name-label">Circuit overseer: </span><span class="name-bold">NAME TBD</span>', $pdf->invoke( null, $service_talk, '' ) );
		$docx_service_talk = (string) $docx->invoke( null, $service_talk, '' );
		self::assertStringContainsString( 'Circuit overseer: ', $docx_service_talk );
		self::assertStringContainsString( 'NAME TBD', $docx_service_talk );
	}

	public function test_builds_four_up_s89_pdf_slips_with_pagination_assistant_and_blank_slots(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = new ScheduleExportWpdb();
			$db->result_sets = array(
				array(
					array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'bible_reading' => 'PSALMS 1-3', 'month' => 7, 'year' => 2030 ),
				),
				array(
					array( 'id' => 'chairman', 'meeting_week_id' => 'week-1', 'section' => 'treasures', 'part_number' => 0, 'title' => 'Chairman', 'duration' => null, 'part_type' => 'chairman', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
					array( 'id' => 'treasures-talk', 'meeting_week_id' => 'week-1', 'section' => 'treasures', 'part_number' => 2, 'title' => 'Treasures Talk', 'duration' => 10, 'part_type' => 'talk', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
					array( 'id' => 'bible-reading', 'meeting_week_id' => 'week-1', 'section' => 'treasures', 'part_number' => 3, 'title' => 'Bible Reading', 'duration' => 4, 'part_type' => 'bibleReading', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
					array( 'id' => 'conv', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'part_type' => 'conversation', 'requires_assistant' => 1, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
					array( 'id' => 'followup', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 5, 'title' => 'Following Up', 'duration' => 4, 'part_type' => 'followUp', 'requires_assistant' => 1, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
					array( 'id' => 'disciples', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 6, 'title' => 'Making Disciples', 'duration' => 5, 'part_type' => 'makingDisciples', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
					array( 'id' => 'student-talk', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 7, 'title' => 'Explaining Your Beliefs', 'duration' => 5, 'part_type' => 'talk', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
					array( 'id' => 'wwys', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 8, 'title' => 'What Would You Say?', 'duration' => 6, 'part_type' => 'whatWouldYouSay', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				),
				array(
					array( 'meeting_part_id' => 'bible-reading', 'role' => 'student', 'first_name' => 'Elliot', 'last_name' => 'Reader', 'gender' => 'M' ),
					array( 'meeting_part_id' => 'conv', 'role' => 'student', 'first_name' => 'Amy', 'last_name' => 'Student', 'gender' => 'F' ),
					array( 'meeting_part_id' => 'conv', 'role' => 'assistant', 'first_name' => 'Beth', 'last_name' => 'Helper', 'gender' => 'F' ),
					array( 'meeting_part_id' => 'student-talk', 'role' => 'speaker', 'first_name' => 'Logan', 'last_name' => 'Speaker', 'gender' => 'M' ),
				),
				array(),
			);
			$GLOBALS['wpdb'] = $db;

			$export = Schedule_Export::build_slips( array( 1, 2 ), 7, 2030 );

			self::assertSame( 'application/pdf', $export['mime'] );
			self::assertSame( 'S-89_2030_07.pdf', $export['filename'] );
			self::assertSame( 5, $export['count'] );
			self::assertStringStartsWith( '%PDF-', $export['bytes'] );
			self::assertStringContainsString( '%%EOF', $export['bytes'] );
			self::assertStringContainsString( 'a.group_id IN (%d,%d)', $db->queries[2] );
			self::assertSame(
				array( 'wp_clm_assignments', 'wp_clm_participants', 'wp_clm_meeting_parts', 1, 2, 'week-1' ),
				$db->prepared_calls[2]['args']
			);

			$pdf = ( new Parser() )->parseContent( $export['bytes'] );
			self::assertCount( 2, $pdf->getPages() );
			$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $pdf->getText() );
			self::assertIsString( $text );
			self::assertStringContainsString( 'SAMPLE CONGREGATION', strtoupper( $text ) );
			self::assertStringContainsString( 'JULY 4', strtoupper( $text ) );
			self::assertStringContainsString( 'Br. Elliot Reader', $text );
			self::assertStringContainsString( 'Sis Amy Student', $text );
			self::assertStringContainsString( 'Assistant: Sis Beth Helper', $text );
			self::assertStringContainsString( 'Br. Logan Speaker', $text );
			self::assertStringContainsString( '________', $text );
			self::assertStringContainsString( 'Starting a Conversation (3 min.)', $text );
			self::assertStringContainsString( 'Please refer to your Life and Ministry Meeting Workbook', $text );
			self::assertStringNotContainsString( 'Treasures Talk', $text );
			self::assertStringNotContainsString( 'What Would You Say?', $text );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_s89_slips_fit_four_per_page_and_exclude_cancelled_weeks_and_delegated_parts(): void {
		$document = $this->full_pdf_document();
		// full_pdf_document has 5 student parts (bible-reading, conversation, follow-up, making-disciples, student-talk).
		// Mark one as delegated so 4 remain, fitting on exactly 1 A4 page.
		foreach ( $document['weeks'][0]['parts'] as &$part ) {
			if ( 'making-disciples' === $part['id'] ) {
				$part['delegated'] = true;
			}
			if ( 'bible-reading' === $part['id'] ) {
				$part['title'] = 'Bible Reading <script>alert(1)</script>';
			}
		}
		unset( $part );
		// Add a cancelled week whose student parts must be skipped.
		$cancelled                   = $document['weeks'][0];
		$cancelled['id']             = 'july-16';
		$cancelled['weekDate']       = 'JULY 16';
		$cancelled['noMeetingLabel'] = 'Regional convention';
		$document['weeks'][]         = $cancelled;

		$slips_method = new ReflectionMethod( Schedule_Export::class, 'student_slips' );
		$slips        = $slips_method->invoke( null, $document );
		self::assertIsArray( $slips );
		self::assertCount( 4, $slips );

		$html_method = new ReflectionMethod( Schedule_Export::class, 'slips_pdf_html' );
		$html        = $html_method->invoke( null, $slips );
		self::assertIsString( $html );
		self::assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( 'Making Disciples', $html );
		self::assertStringNotContainsString( 'JULY 16', $html );
		self::assertStringContainsString( 'border:0.75pt dashed #888', $html );

		$pdf_method = new ReflectionMethod( Schedule_Export::class, 'slips_pdf' );
		$bytes      = $pdf_method->invoke( null, $slips );
		self::assertIsString( $bytes );
		$pdf = ( new Parser() )->parseContent( $bytes );
		self::assertCount( 1, $pdf->getPages() );
	}

	public function test_s89_slips_with_very_long_text_still_fit_four_on_a_page(): void {
		$long = str_repeat( 'Wondering about ', 32 );
		$slip = array(
			'congregation' => substr( $long, 0, 100 ),
			'date'         => 'SEPTEMBER 30',
			'student'      => 'Br. ' . substr( $long, 0, 200 ),
			'assistant'    => 'Sis ' . substr( $long, 0, 200 ),
			'title'        => substr( $long, 0, 500 ),
			'duration'     => 15,
			'partNumber'   => 10,
		);

		$bytes = ( new ReflectionMethod( Schedule_Export::class, 'slips_pdf' ) )->invoke( null, array_fill( 0, 4, $slip ) );

		self::assertCount( 1, ( new Parser() )->parseContent( $bytes )->getPages() );
	}

	public function test_s89_slips_throw_when_no_eligible_student_assignments_exist(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db = new ScheduleExportWpdb();
			$db->result_sets = array(
				array(
					array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'bible_reading' => 'PSALMS 1-3', 'month' => 7, 'year' => 2030 ),
				),
				array(
					array( 'id' => 'treasures-talk', 'meeting_week_id' => 'week-1', 'section' => 'treasures', 'part_number' => 2, 'title' => 'Treasures Talk', 'duration' => 10, 'part_type' => 'talk', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
					array( 'id' => 'delegated-student', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'part_type' => 'conversation', 'requires_assistant' => 1, 'song_number' => null, 'delegated' => 1, 'start_time_override' => null, 'is_placeholder' => 0 ),
				),
				array(),
				array(),
			);
			$GLOBALS['wpdb'] = $db;

			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessage( 'No eligible student assignments are available for this export period.' );
			Schedule_Export::build_slips( array( 1 ), 7, 2030 );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_builds_single_s89_pdf_slip_with_one_page_and_no_cut_guides(): void {
		$original = $GLOBALS['wpdb'];
		try {
			$db              = new ScheduleExportWpdb();
			$db->result_sets = array(
				array(
					array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'bible_reading' => 'PSALMS 1-3', 'month' => 7, 'year' => 2030 ),
				),
				array(
					array( 'id' => 'bible-reading', 'meeting_week_id' => 'week-1', 'section' => 'treasures', 'part_number' => 3, 'title' => 'Bible Reading', 'duration' => 4, 'part_type' => 'bibleReading', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
					array( 'id' => 'conv', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'part_type' => 'conversation', 'requires_assistant' => 1, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				),
				array(
					array( 'meeting_part_id' => 'bible-reading', 'role' => 'student', 'classroom' => 'main', 'first_name' => 'Elliot', 'last_name' => 'Reader', 'gender' => 'M' ),
					array( 'meeting_part_id' => 'conv', 'role' => 'student', 'classroom' => 'main', 'first_name' => 'Amy', 'last_name' => 'Student', 'gender' => 'F' ),
					array( 'meeting_part_id' => 'conv', 'role' => 'assistant', 'classroom' => 'main', 'first_name' => 'Beth', 'last_name' => 'Helper', 'gender' => 'F' ),
				),
				array(),
			);
			$GLOBALS['wpdb'] = $db;

			$export = Schedule_Export::build_single_slip( array( 1, 2 ), 7, 2030, 'week-1', 'conv', 'main' );

			self::assertSame( 'application/pdf', $export['mime'] );
			self::assertSame( 'S-89_2030_07_04_part_4.pdf', $export['filename'] );
			self::assertSame( 1, $export['count'] );
			self::assertStringStartsWith( '%PDF-', $export['bytes'] );
			self::assertStringContainsString( '%%EOF', $export['bytes'] );

			$pdf = ( new Parser() )->parseContent( $export['bytes'] );
			self::assertCount( 1, $pdf->getPages() );
			$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $pdf->getText() );
			self::assertIsString( $text );
			self::assertStringContainsString( 'SAMPLE CONGREGATION', strtoupper( $text ) );
			self::assertStringContainsString( 'JULY 4', strtoupper( $text ) );
			self::assertStringContainsString( 'Sis Amy Student', $text );
			self::assertStringContainsString( 'Assistant: Sis Beth Helper', $text );
			self::assertStringContainsString( 'Starting a Conversation (3 min.)', $text );
			self::assertStringContainsString( 'Please refer to your Life and Ministry Meeting Workbook', $text );
			self::assertStringNotContainsString( 'Elliot Reader', $text );

			// Single-slip HTML uses standalone card layout without 2x2 cut-guide dashed borders.
			$html_method = new ReflectionMethod( Schedule_Export::class, 'single_slip_pdf_html' );
			$html        = $html_method->invoke(
				null,
				array(
					'congregation' => 'Sample Congregation',
					'date'         => 'JULY 4',
					'student'      => 'Sis Amy Student',
					'assistant'    => 'Sis Beth Helper',
					'title'        => 'Starting a Conversation',
					'duration'     => 3,
					'partNumber'   => 4,
					'classroom'    => 'main',
				)
			);
			self::assertIsString( $html );
			self::assertStringNotContainsString( 'border:0.75pt dashed #888', $html );
			self::assertStringContainsString( 'class="slip-single-page"', $html );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_single_s89_slip_rejects_delegated_part_cancelled_week_and_invalid_classroom(): void {
		$original = $GLOBALS['wpdb'];
		try {
			// Invalid classroom is rejected immediately.
			try {
				Schedule_Export::build_single_slip( array( 1 ), 7, 2030, 'week-1', 'conv', 'aux_9' );
				self::fail( 'Expected invalid classroom to be rejected.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'The requested classroom is invalid.', $error->getMessage() );
			}

			// Delegated part is rejected.
			$db              = new ScheduleExportWpdb();
			$db->result_sets = array(
				array(
					array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'bible_reading' => 'PSALMS 1-3', 'month' => 7, 'year' => 2030 ),
				),
				array(
					array( 'id' => 'conv', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'part_type' => 'conversation', 'requires_assistant' => 1, 'song_number' => null, 'delegated' => 1, 'start_time_override' => null, 'is_placeholder' => 0 ),
				),
				array(),
				array(),
			);
			$GLOBALS['wpdb'] = $db;

			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessage( 'The requested meeting part does not produce an S-89 student assignment slip.' );
			Schedule_Export::build_single_slip( array( 1 ), 7, 2030, 'week-1', 'conv', 'main' );
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_an_administrators_phone_counts_as_connected_like_any_other(): void {
		$before = $GLOBALS['wpdb'] ?? null;
		$db     = new class() {
			public string $prefix = 'wp_';
			public string $query  = '';
			/** @var list<mixed> */
			public array $args = array();
			public function prepare( string $query, mixed ...$args ): string {
				$this->query = $query;
				$this->args  = $args;
				return $query;
			}
			/** @return list<string> */
			public function get_col( string $query ): array {
				unset( $query );
				return array( 'participant-1', 'someone-else' );
			}
		};
		$GLOBALS['wpdb'] = $db;
		try {
			$method = new ReflectionMethod( \CLM\OverseerSuite\Domain\Schedule::class, 'connected_participant_map' );
			$map    = $method->invoke( null, array( array( 'participant_id' => 'participant-1' ), array( 'participant_id' => 'participant-2' ), array( 'participant_id' => null ) ) );
		} finally {
			$GLOBALS['wpdb'] = $before;
		}
		self::assertSame( array( 'participant-1' => true ), $map );
		self::assertStringNotContainsString( 'mode', $db->query );
		self::assertStringContainsString( 'revoked_at IS NULL', $db->query );
		self::assertSame( array( 'participant-1', 'participant-2', 2 ), array_slice( $db->args, 2 ) );
	}

	public function test_student_slips_for_week_formats_copy_blocks_and_excludes_delegated_and_non_student_parts(): void {
		$slips = Schedule_Export::student_slips_for_week(
			'week-1',
			array(
				array(
					'id'                => 'treasures-talk',
					'section'           => 'treasures',
					'partNumber'        => 2,
					'title'             => 'Treasures Talk',
					'duration'          => 10,
					'partType'          => 'talk',
					'requiresAssistant' => false,
					'delegated'         => false,
				),
				array(
					'id'                => 'conv',
					'section'           => 'ministry',
					'partNumber'        => 4,
					'title'             => 'Starting a Conversation',
					'duration'          => 3,
					'partType'          => 'conversation',
					'requiresAssistant' => true,
					'delegated'         => false,
				),
				array(
					'id'                => 'delegated-part',
					'section'           => 'ministry',
					'partNumber'        => 5,
					'title'             => 'Following Up',
					'duration'          => 4,
					'partType'          => 'followUp',
					'requiresAssistant' => true,
					'delegated'         => true,
				),
			),
			array(
				'treasures-talk' => array(
					'main' => array(
						'speaker' => array( 'firstName' => 'Alex', 'lastName' => 'Elder', 'gender' => 'M' ),
					),
				),
				'conv'           => array(
					'main' => array(
						'student'   => array( 'firstName' => 'Amy', 'lastName' => 'Student', 'gender' => 'F' ),
						'assistant' => array( 'firstName' => 'Beth', 'lastName' => 'Helper', 'gender' => 'F' ),
					),
					'aux_1' => array(
						'student' => array( 'firstName' => 'Cara', 'lastName' => 'Student', 'gender' => 'F' ),
					),
				),
			),
			'2030-07-04',
			'Sample Congregation',
			3,
			7,
			2030
		);

		// Nobody has the part in the second auxiliary classroom yet, so there is no slip for it.
		self::assertCount( 2, $slips );
		self::assertSame( 'week-1', $slips[0]['weekId'] );
		self::assertSame( 'conv', $slips[0]['partId'] );
		self::assertSame( 'main', $slips[0]['classroom'] );
		self::assertSame( 'Main hall', $slips[0]['classroomLabel'] );
		self::assertSame( 'Sis Amy Student', $slips[0]['studentName'] );
		self::assertSame( 'Sis Beth Helper', $slips[0]['assistantName'] );
		self::assertSame( 7, $slips[0]['month'] );
		self::assertSame( 2030, $slips[0]['year'] );
		self::assertStringContainsString( '(S-89)', $slips[0]['message'] );
		self::assertStringContainsString( 'Name: Sis Amy Student', $slips[0]['message'] );
		self::assertStringContainsString( 'Assistant: Sis Beth Helper', $slips[0]['message'] );
		self::assertStringContainsString( 'Date: Thursday, 4 Jul 2030', $slips[0]['message'] );
		self::assertStringContainsString( 'Assignment: Part 4: Starting a Conversation (3 min.)', $slips[0]['message'] );
		self::assertStringContainsString( 'To be given in: Main hall', $slips[0]['message'] );
		self::assertSame( 'aux_1', $slips[1]['classroom'] );
		self::assertStringContainsString( 'To be given in: Auxiliary classroom 1', $slips[1]['message'] );
	}

	public function test_a_student_slip_with_a_name_that_waits_to_be_published_says_so(): void {
		$slip  = static function ( bool $student, bool $assistant ): array {
			$person = static fn( string $first, bool $draft ): array => array( 'firstName' => $first, 'lastName' => 'Example', 'gender' => 'F', 'draft' => $draft );
			return Schedule_Export::student_slips_for_week(
				'week-1',
				array( array( 'id' => 'conv', 'section' => 'ministry', 'partNumber' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'partType' => 'conversation', 'requiresAssistant' => true, 'delegated' => false ) ),
				array( 'conv' => array( 'main' => array( 'student' => $person( 'Amy', $student ), 'assistant' => $person( 'Beth', $assistant ) ) ) ),
				'2030-07-04',
				'Sample Congregation',
				1,
				7,
				2030
			)[0];
		};
		$plain = $slip( false, false );
		foreach ( array( array( true, true, 'Sis Amy Example (draft)', 'Sis Beth Example (draft)' ), array( true, false, 'Sis Amy Example (draft)', 'Sis Beth Example' ), array( false, true, 'Sis Amy Example', 'Sis Beth Example (draft)' ) ) as [ $student, $assistant, $student_name, $assistant_name ] ) {
			// Only that is added, and the slip stays the same one for its PDF.
			self::assertSame(
				array_merge( $plain, array( 'studentName' => $student_name, 'assistantName' => $assistant_name, 'message' => "Draft, not published yet\n\n" . $plain['message'] ) ),
				$slip( $student, $assistant )
			);
		}
	}

	/** The text part of a Word file. */
	private function document_xml( string $bytes ): string {
		$path = (string) tempnam( sys_get_temp_dir(), 'clm-s140-' );
		try {
			file_put_contents( $path, $bytes );
			$zip = new ZipArchive();
			self::assertTrue( $zip->open( $path ) );
			$xml = (string) $zip->getFromName( 'word/document.xml' );
			$zip->close();
			return $xml;
		} finally {
			unlink( $path );
		}
	}

	private function database(): ScheduleExportWpdb {
		$db = new ScheduleExportWpdb();
		$db->result_sets = array(
			array(
				array( 'id' => 'week-1', 'week_date' => 'JULY 4', 'bible_reading' => 'PSALMS 1-3', 'month' => 7, 'year' => 2030 ),
			),
			array(
				array( 'id' => 'chairman', 'meeting_week_id' => 'week-1', 'section' => 'treasures', 'part_number' => 0, 'title' => 'Chairman', 'duration' => null, 'part_type' => 'chairman', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				array( 'id' => 'opening', 'meeting_week_id' => 'week-1', 'section' => 'treasures', 'part_number' => 1, 'title' => 'Opening Comments', 'duration' => 1, 'part_type' => 'openingComments', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				array( 'id' => 'treasures', 'meeting_week_id' => 'week-1', 'section' => 'treasures', 'part_number' => 2, 'title' => 'Treasures Talk', 'duration' => 10, 'part_type' => 'talk', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				array( 'id' => 'bible', 'meeting_week_id' => 'week-1', 'section' => 'treasures', 'part_number' => 3, 'title' => 'Bible Reading', 'duration' => 4, 'part_type' => 'bibleReading', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				array( 'id' => 'student', 'meeting_week_id' => 'week-1', 'section' => 'ministry', 'part_number' => 4, 'title' => 'Starting a Conversation', 'duration' => 3, 'part_type' => 'conversation', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
				array( 'id' => 'living', 'meeting_week_id' => 'week-1', 'section' => 'living', 'part_number' => 5, 'title' => 'Living as Christians', 'duration' => 15, 'part_type' => 'discussion', 'requires_assistant' => 0, 'song_number' => null, 'delegated' => 0, 'start_time_override' => null, 'is_placeholder' => 0 ),
			),
			array(
				array( 'meeting_part_id' => 'chairman', 'role' => 'chairman', 'first_name' => 'Chris', 'last_name' => 'Chairman', 'gender' => 'M' ),
				array( 'meeting_part_id' => 'student', 'role' => 'student', 'first_name' => 'Amy', 'last_name' => 'Student', 'gender' => 'F' ),
			),
			array(),
		);
		return $db;
	}

	/**
	 * @param list<array<string,mixed>> $weeks
	 * @param list<array<string,mixed>> $events
	 */
	private function boundaryDatabase( array $weeks, array $events = array(), array $parts = array() ): ScheduleExportWpdb {
		$db = new ScheduleExportWpdb();
		$db->result_sets = array(
			$weeks,
			$parts,
			array(),
			$events,
		);
		return $db;
	}

	/** @return array<string,mixed> */
	private function weekRow( string $id, string $date, int $month, int $year ): array {
		return array(
			'id'            => $id,
			'week_date'     => $date,
			'bible_reading' => 'TEST READING',
			'month'         => $month,
			'year'          => $year,
		);
	}

	/**
	 * Build a normalized 17-slot week that exercises common wrapping and the footer.
	 *
	 * @return array{congregation:string,month:int,year:int,weeks:list<array<string,mixed>>}
	 */
	private function full_pdf_document(): array {
		$male   = static fn( string $first, string $last ): array => array( 'firstName' => $first, 'lastName' => $last, 'gender' => 'M' );
		$female = static fn( string $first, string $last ): array => array( 'firstName' => $first, 'lastName' => $last, 'gender' => 'F' );
		$part   = static function (
			string $id,
			string $section,
			int $number,
			string $title,
			?int $duration,
			string $type,
			array $assignments = array(),
			bool $requires_assistant = false
		): array {
			return array(
				'id'                  => $id,
				'section'             => $section,
				'partNumber'          => $number,
				'title'               => $title,
				'duration'            => $duration,
				'partType'            => $type,
				'requiresAssistant'   => $requires_assistant,
				'songNumber'          => null,
				'delegated'           => false,
				'startTimeOverride'   => null,
				'isPlaceholder'       => false,
				'assignments'         => $assignments,
			);
		};

		$parts = array(
			$part( 'chairman', 'treasures', 0, 'Chairman', null, 'chairman', array( 'chairman' => $male( 'Alex', 'Example' ) ) ),
			$part( 'opening-song', 'treasures', 1, 'Song 123 and Prayer', null, 'song' ),
			$part( 'opening-prayer', 'treasures', 2, 'Opening Prayer', null, 'prayer', array( 'prayer' => $male( 'Blake', 'Sample' ) ) ),
			$part( 'opening-comments', 'treasures', 3, 'Opening Comments', 1, 'openingComments' ),
			$part( 'treasures-talk', 'treasures', 4, 'Jehovah Deserves Our Obedience', 10, 'talk', array( 'speaker' => $male( 'Cameron', 'Long-Surname' ) ) ),
			$part( 'gems', 'treasures', 5, 'Spiritual Gems', 10, 'gems', array( 'speaker' => $male( 'Drew', 'Example' ) ) ),
			$part( 'bible-reading', 'treasures', 6, 'Bible Reading', 4, 'bibleReading', array( 'student' => $male( 'Elliot', 'Sampleton' ) ) ),
			$part(
				'conversation',
				'ministry',
				7,
				'Starting a Conversation',
				3,
				'conversation',
				array(
					'student'   => $female( 'Marie Louise', 'Oyono' ),
					'assistant' => $female( 'Matilda', 'Featherstone' ),
				),
				true
			),
			$part(
				'follow-up',
				'ministry',
				8,
				'Following Up',
				4,
				'followUp',
				array(
					'student'   => $female( 'Rosemary', 'Ndlovu' ),
					'assistant' => $female( 'Robyn', 'De Wet' ),
				),
				true
			),
			$part(
				'making-disciples',
				'ministry',
				9,
				'Making Disciples',
				5,
				'makingDisciples',
				array(
					'student'   => $female( 'Jordan', 'Example' ),
					'assistant' => $female( 'Kai', 'Sample' ),
				),
				true
			),
			$part( 'student-talk', 'ministry', 10, 'Explaining Your Beliefs', 5, 'talk', array( 'speaker' => $male( 'Logan', 'Example' ) ) ),
			// Imported weeks store numbered Living parts before the unnumbered
			// transition song, even though the song is displayed first.
			$part( 'living-talk', 'living', 11, '“To Obey Is Better Than a Sacrifice”', 15, 'discussion', array( 'speaker' => $male( 'Morgan', 'Sample' ) ) ),
			$part(
				'cbs',
				'living',
				12,
				'Congregation Bible Study',
				30,
				'cbs',
				array(
					'conductor' => $male( 'Noah', 'Example' ),
					'reader'    => $male( 'Drew', 'Example' ),
				)
			),
			$part( 'middle-song', 'living', 13, 'Song 49', null, 'song' ),
			$part( 'concluding', 'living', 14, 'Concluding Comments', 3, 'concludingComments' ),
			$part( 'closing-song', 'living', 15, 'Song 153 and Prayer', null, 'song' ),
			$part( 'closing-prayer', 'living', 16, 'Closing Prayer', null, 'prayer', array( 'prayer' => $male( 'Owen', 'Sample' ) ) ),
		);

		return array(
			'congregation' => 'Sample Congregation',
			'month'        => 7,
			'year'         => 2026,
			'weeks'        => array(
				array(
					'id'             => 'july-9',
					'weekDate'       => 'JULY 9',
					'bibleReading'   => 'JEREMIAH 13-15',
					'month'          => 7,
					'year'           => 2026,
					'parts'          => $parts,
					'noMeetingLabel' => null,
				),
			),
		);
	}
}
