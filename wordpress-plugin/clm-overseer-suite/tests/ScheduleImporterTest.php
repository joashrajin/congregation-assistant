<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Schedule_Importer;
use CLM\OverseerSuite\Workbook_Parser;
use PHPUnit\Framework\TestCase;

if (! function_exists('sanitize_text_field')) {
	function sanitize_text_field(mixed $value): string {
		return trim(strip_tags((string) $value));
	}
}

final class ScheduleImporterReadDatabaseStub {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public mixed $fingerprint_result = null;
	public mixed $week_rows = array();
	public ?string $fingerprint_error = null;
	public ?string $week_error = null;
	public int $fingerprint_reads = 0;
	public int $week_reads = 0;
	/** @var list<list<mixed>> */
	public array $prepared_arguments = array();

	public function prepare(string $query, mixed ...$args): string {
		$this->prepared_arguments[] = $args;
		return $query;
	}

	public function get_var(string $query): mixed {
		unset($query);
		++$this->fingerprint_reads;
		if (null !== $this->fingerprint_error) {
			$this->last_error = $this->fingerprint_error;
		}
		return $this->fingerprint_result;
	}

	public function get_results(string $query, mixed $output = null): mixed {
		unset($query, $output);
		++$this->week_reads;
		if (null !== $this->week_error) {
			$this->last_error = $this->week_error;
		}
		return $this->week_rows;
	}
}

final class ScheduleImporterTest extends TestCase {
	/** @var string[] */
	private array $temporary_files = array();
	private object $original_database;

	protected function setUp(): void {
		$this->original_database = $GLOBALS['wpdb'];
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	protected function tearDown(): void {
		foreach ($this->temporary_files as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
		$this->temporary_files = array();
		$GLOBALS['wpdb'] = $this->original_database;
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	public function test_resolves_the_thursday_across_a_year_boundary(): void {
		$method = new ReflectionMethod(Schedule_Importer::class, 'meeting_date');
		$week = $method->invoke(null, 'DECEMBER 29–JANUARY 4', 2025, null);

		self::assertSame('JANUARY 1', $week['label']);
		self::assertSame('2026-01-01', $week['iso']);
		self::assertSame(12, $week['startMonth']);
		self::assertSame(2025, $week['startYear']);

		$next = $method->invoke(null, 'JANUARY 5-11', $week['startYear'], $week['startMonth']);
		self::assertSame('2026-01-08', $next['iso']);
	}

	public function test_resolves_the_configured_midweek_day(): void {
		$GLOBALS['clm_test_congregation_profile'] = array('midweekMeetingDay' => 'tuesday');
		$method = new ReflectionMethod(Schedule_Importer::class, 'meeting_date');

		$week = $method->invoke(null, 'JULY 1-7', 2030, null);

		self::assertSame('JULY 2', $week['label']);
		self::assertSame('2030-07-02', $week['iso']);
	}

	public function test_recognizes_a_legacy_normalized_year_rollover(): void {
		$method = new ReflectionMethod(Schedule_Importer::class, 'existing_meeting_iso');
		$iso = $method->invoke(null, array(
			'week_date' => 'JANUARY 1',
			'month' => 12,
			'year' => 2025,
		));

		self::assertSame('2026-01-01', $iso);
	}

	public function test_builds_a_validated_normalized_import_plan(): void {
		$method = new ReflectionMethod(Schedule_Importer::class, 'build_plan');
		$plan = $method->invoke(null, array(array(
			'weekDate' => 'JUNE 29–JULY 5',
			'bibleReading' => 'PSALMS 1-3',
			'parts' => array(
				array(
					'section' => 'treasures',
					'partNumber' => 1,
					'title' => 'Treasures From God’s Word',
					'duration' => 10,
					'partType' => 'talk',
					'requiresAssistant' => false,
					'minRating' => 4,
					'songNumber' => null,
					'isPlaceholder' => false,
				),
				array(
					'section' => 'ministry',
					'partNumber' => 6,
					'title' => 'What Would You Say?',
					'duration' => 6,
					'partType' => 'whatWouldYouSay',
					'requiresAssistant' => false,
					'minRating' => 1,
					'songNumber' => null,
					'isPlaceholder' => false,
				),
			),
		)), 2026);

		self::assertCount(1, $plan);
		self::assertSame('JULY 2', $plan[0]['weekDate']);
		self::assertSame('2026-07-02', $plan[0]['meetingDate']);
		self::assertSame(7, $plan[0]['month']);
		self::assertSame(6, $plan[0]['workbookMonth']);
		self::assertSame( 'whatWouldYouSay', $plan[0]['parts'][1]['partType'] );
		self::assertSame( 6, $plan[0]['parts'][1]['duration'] );
		self::assertFalse( $plan[0]['parts'][1]['requiresAssistant'] );
	}

	public function test_import_plan_accepts_a_heading_year_that_matches_the_entered_year(): void {
		$weeks = Workbook_Parser::parse_text(self::year_crossing_workbook());
		$plan  = (new ReflectionMethod(Schedule_Importer::class, 'build_plan'))->invoke(null, $weeks, 2026);

		self::assertSame(array('2026-12-24', '2026-12-31'), array_column($plan, 'meetingDate'));
		self::assertSame('DECEMBER 28–JANUARY 3', $plan[1]['sourceWeekDate']);
	}

	public function test_import_plan_refuses_an_entered_year_that_contradicts_a_heading(): void {
		$weeks = Workbook_Parser::parse_text(self::year_crossing_workbook());

		try {
			(new ReflectionMethod(Schedule_Importer::class, 'build_plan'))->invoke(null, $weeks, 2027);
			self::fail('A heading that states 2026 must not be imported as 2027.');
		} catch (Domain_Error $error) {
			self::assertSame('workbook_year_mismatch', $error->error_code());
			self::assertSame('The workbook puts DECEMBER 28–JANUARY 3 in 2026, but the year entered puts it in 2027. Set "Calendar year of first week" to 2026 and preview again.', $error->getMessage());
		}
	}

	public function test_import_plan_suggests_the_first_week_year_when_the_stated_year_is_later(): void {
		// A January–February workbook whose first week starts in December.
		$weeks = Workbook_Parser::parse_text("DECEMBER 29, 2025–JANUARY 4, 2026\nGENESIS 1-2\nTREASURES FROM GOD’S WORD\n1. A Talk (10 min.)\nJANUARY 5-11\nGENESIS 3-5\nTREASURES FROM GOD’S WORD\n1. Another Talk (10 min.)\n");

		try {
			(new ReflectionMethod(Schedule_Importer::class, 'build_plan'))->invoke(null, $weeks, 2026);
			self::fail('The entered year 2026 contradicts the stated 2025.');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('to 2025 and preview again', $error->getMessage());
		}
		$plan = (new ReflectionMethod(Schedule_Importer::class, 'build_plan'))->invoke(null, $weeks, 2025);
		self::assertSame(array('2026-01-01', '2026-01-08'), array_column($plan, 'meetingDate'));
	}

	private static function year_crossing_workbook(): string {
		return "DECEMBER 21-27\nEZEKIEL 7-8\nTREASURES FROM GOD’S WORD\n1. Jehovah’s Day Will Come on Time (10 min.)\n"
			. "DECEMBER 28, 2026–JANUARY 3, 2027\nEZEKIEL 9-10\nTREASURES FROM GOD’S WORD\n1. Help Others to Survive Armageddon (10 min.)\n";
	}

	public function test_import_plan_rejects_a_cross_year_week_outside_the_supported_range(): void {
		$method = new ReflectionMethod(Schedule_Importer::class, 'build_plan');

		$this->expectException(Domain_Error::class);
		$this->expectExceptionMessage('outside the supported year range');
		$method->invoke(null, array(array(
			'weekDate' => 'DECEMBER 29–JANUARY 4',
			'bibleReading' => 'REVELATION 1-3',
			'parts' => array(),
		)), 2200);
	}

	public function test_preview_allows_only_missing_weeks_and_marks_existing_dates(): void {
		$plan = array(
			array(
				'weekDate' => 'JULY 30',
				'sourceWeekDate' => 'JULY 27–AUGUST 2',
				'meetingDate' => '2026-07-30',
				'bibleReading' => 'JEREMIAH 20-21',
				'month' => 7,
				'year' => 2026,
				'workbookMonth' => 7,
				'workbookYear' => 2026,
				'partCount' => 16,
				'placeholderCount' => 0,
				'parts' => array(),
			),
			array(
				'weekDate' => 'AUGUST 6',
				'sourceWeekDate' => 'AUGUST 3-9',
				'meetingDate' => '2026-08-06',
				'bibleReading' => 'JEREMIAH 22-23',
				'month' => 8,
				'year' => 2026,
				'workbookMonth' => 7,
				'workbookYear' => 2026,
				'partCount' => 16,
				'placeholderCount' => 0,
				'parts' => array(),
			),
		);
		$state = array(
			'duplicateFile' => false,
			'conflicts' => array(
				array(
					'weekDate' => 'JULY 30',
					'meetingDate' => '2026-07-30',
					'existingId' => 'existing-week',
				),
			),
		);
		$preview = (new ReflectionMethod(Schedule_Importer::class, 'preview_response'))->invoke(
			null,
			array(
				'path' => '/tmp/workbook.epub',
				'format' => 'epub',
				'bytes' => 1234,
				'sha256' => str_repeat('a', 64),
			),
			$plan,
			$state
		);

		self::assertTrue($preview['canCommit']);
		self::assertSame(1, $preview['existingWeekCount']);
		self::assertSame(1, $preview['newWeekCount']);
		self::assertTrue($preview['weeks'][0]['alreadyExists']);
		self::assertFalse($preview['weeks'][1]['alreadyExists']);
	}

	public function test_existing_state_fails_closed_when_the_fingerprint_read_fails(): void {
		$database = new ScheduleImporterReadDatabaseStub();
		$database->fingerprint_error = 'forced fingerprint read failure';
		$GLOBALS['wpdb'] = $database;

		try {
			(new ReflectionMethod(Schedule_Importer::class, 'existing_state'))->invoke(
				null,
				array($this->existing_state_week()),
				str_repeat('a', 64),
				true
			);
			self::fail('A failed fingerprint read must stop the import state check.');
		} catch (RuntimeException $error) {
			self::assertSame('Uploaded schedule fingerprints could not be read safely.', $error->getMessage());
		}

		self::assertSame(1, $database->fingerprint_reads);
		self::assertSame(0, $database->week_reads);
	}

	public function test_existing_state_fails_closed_when_the_week_read_fails(): void {
		$database = new ScheduleImporterReadDatabaseStub();
		$database->week_error = 'forced existing-week read failure';
		$GLOBALS['wpdb'] = $database;

		try {
			(new ReflectionMethod(Schedule_Importer::class, 'existing_state'))->invoke(
				null,
				array($this->existing_state_week()),
				str_repeat('b', 64),
				true
			);
			self::fail('A failed existing-week read must stop the import state check.');
		} catch (RuntimeException $error) {
			self::assertSame('Existing meeting weeks could not be read safely for schedule import.', $error->getMessage());
		}

		self::assertSame(1, $database->fingerprint_reads);
		self::assertSame(1, $database->week_reads);
	}

	public function test_existing_state_rejects_invalid_and_overflowing_week_results(): void {
		$method = new ReflectionMethod(Schedule_Importer::class, 'existing_state');
		$database = new ScheduleImporterReadDatabaseStub();
		$database->week_rows = new stdClass();
		$GLOBALS['wpdb'] = $database;

		try {
			$method->invoke(null, array($this->existing_state_week()), str_repeat('c', 64), false);
			self::fail('A non-list existing-week result must be rejected.');
		} catch (RuntimeException $error) {
			self::assertSame('Existing meeting weeks could not be read safely for schedule import.', $error->getMessage());
		}

		$database->week_rows = array(array('id' => 'incomplete-row'));
		try {
			$method->invoke(null, array($this->existing_state_week()), str_repeat('d', 64), false);
			self::fail('An incomplete existing-week row must be rejected.');
		} catch (RuntimeException $error) {
			self::assertSame('Existing meeting weeks have an invalid database shape.', $error->getMessage());
		}

		$database->week_rows = array_fill(0, 1001, $this->stored_existing_week());
		try {
			$method->invoke(null, array($this->existing_state_week()), str_repeat('e', 64), false);
			self::fail('An overflowing existing-week result must be rejected.');
		} catch (RuntimeException $error) {
			self::assertSame('Existing meeting weeks could not be read safely for schedule import.', $error->getMessage());
		}

		$week_query_arguments = $database->prepared_arguments[array_key_last($database->prepared_arguments)];
		self::assertSame(1001, $week_query_arguments[array_key_last($week_query_arguments)]);
	}

	public function test_existing_state_detects_a_semantically_duplicate_cross_year_week(): void {
		$database = new ScheduleImporterReadDatabaseStub();
		$database->week_rows = array($this->stored_existing_week());
		$GLOBALS['wpdb'] = $database;

		$state = (new ReflectionMethod(Schedule_Importer::class, 'existing_state'))->invoke(
			null,
			array($this->existing_state_week()),
			str_repeat('f', 64),
			false
		);

		self::assertFalse($state['duplicateFile']);
		self::assertSame(
			array(
				array(
					'weekDate' => 'JANUARY 1',
					'meetingDate' => '2026-01-01',
					'existingId' => '123e4567-e89b-42d3-a456-426614174000',
				),
			),
			$state['conflicts']
		);
		$week_query_arguments = $database->prepared_arguments[array_key_last($database->prepared_arguments)];
		self::assertContains(2026, $week_query_arguments);
		self::assertContains(2025, $week_query_arguments);
	}

	public function test_uploaded_fingerprint_read_rejects_invalid_shapes_and_clears_stale_errors(): void {
		$method = new ReflectionMethod(Schedule_Importer::class, 'uploaded_fingerprint_exists');
		$database = new ScheduleImporterReadDatabaseStub();
		$database->last_error = 'stale error';
		$GLOBALS['wpdb'] = $database;

		self::assertFalse($method->invoke(null, str_repeat('f', 64), false));
		self::assertSame('', $database->last_error);

		$database->fingerprint_result = 'stored-import-1';
		self::assertTrue($method->invoke(null, str_repeat('0', 64), true));

		$database->fingerprint_result = array('invalid identifier shape');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Uploaded schedule fingerprints could not be read safely.');
		$method->invoke(null, str_repeat('1', 64), false);
	}

	public function test_partition_existing_weeks_never_returns_existing_dates_for_import(): void {
		$plan = array(
			array('weekDate' => 'JULY 30', 'meetingDate' => '2026-07-30'),
			array('weekDate' => 'AUGUST 6', 'meetingDate' => '2026-08-06'),
		);
		$conflicts = array(
			array('weekDate' => 'JULY 30', 'meetingDate' => '2026-07-30', 'existingId' => 'existing-week'),
		);
		[$import, $skipped] = (new ReflectionMethod(Schedule_Importer::class, 'partition_existing_weeks'))->invoke(null, $plan, $conflicts);

		self::assertSame(array($plan[1]), $import);
		self::assertSame(
			array(array('weekDate' => 'JULY 30', 'meetingDate' => '2026-07-30')),
			$skipped
		);
	}

	public function test_partition_archived_schedule_weeks_never_returns_immutable_months_for_import(): void {
		$plan = array(
			array(
				'weekDate'    => 'JULY 30',
				'meetingDate' => '2026-07-30',
				'month'       => 7,
				'year'        => 2026,
			),
			array(
				'weekDate'    => 'AUGUST 6',
				'meetingDate' => '2026-08-06',
				'month'       => 8,
				'year'        => 2026,
			),
			array(
				'weekDate'    => 'SEPTEMBER 3',
				'meetingDate' => '2026-09-03',
				'month'       => 9,
				'year'        => 2026,
			),
			array(
				'weekDate'    => 'SEPTEMBER 10',
				'meetingDate' => '2026-09-10',
				'month'       => 9,
				'year'        => 2026,
			),
		);

		[ $import, $skipped ] = ( new ReflectionMethod( Schedule_Importer::class, 'partition_archived_schedule_weeks' ) )->invoke(
			null,
			$plan,
			array(
				'2026-07' => true,
				'2026-08' => true,
			)
		);

		self::assertSame( array( $plan[3] ), $import );
		self::assertSame(
			array(
				array(
					'weekDate'    => 'JULY 30',
					'meetingDate' => '2026-07-30',
					'reason'      => 'archived',
				),
				array(
					'weekDate'    => 'AUGUST 6',
					'meetingDate' => '2026-08-06',
					'reason'      => 'archived',
				),
				array(
					'weekDate'    => 'SEPTEMBER 3',
					'meetingDate' => '2026-09-03',
					'reason'      => 'archived',
				),
			),
			$skipped
		);
	}

	public function test_partition_archived_schedule_weeks_uses_monday_start_across_new_year(): void {
		$plan = array(
			array(
				'weekDate'    => 'JANUARY 1',
				'meetingDate' => '2026-01-01',
				'month'       => 1,
				'year'        => 2026,
			),
			array(
				'weekDate'    => 'JANUARY 8',
				'meetingDate' => '2026-01-08',
				'month'       => 1,
				'year'        => 2026,
			),
		);

		[ $import, $skipped ] = ( new ReflectionMethod( Schedule_Importer::class, 'partition_archived_schedule_weeks' ) )->invoke(
			null,
			$plan,
			array( '2025-12' => true )
		);

		self::assertSame( array( $plan[1] ), $import );
		self::assertSame( 'JANUARY 1', $skipped[0]['weekDate'] );
		self::assertSame( 'archived', $skipped[0]['reason'] );
	}

	public function test_schedule_archive_partition_uses_monday_start_at_month_boundary(): void {
		$week = array(
			'weekDate'      => 'SEPTEMBER 3',
			'sourceWeekDate' => 'AUGUST 31–SEPTEMBER 6',
			'meetingDate'   => '2026-09-03',
			'month'         => 9,
			'year'          => 2026,
		);

		[ $schedule_import, $schedule_skipped ] = ( new ReflectionMethod( Schedule_Importer::class, 'partition_archived_schedule_weeks' ) )->invoke(
			null,
			array( $week ),
			array( '2026-08' => true )
		);
		self::assertSame( array(), $schedule_import );
		self::assertSame( 'SEPTEMBER 3', $schedule_skipped[0]['weekDate'] );

		[ $schedule_import, $schedule_skipped ] = ( new ReflectionMethod( Schedule_Importer::class, 'partition_archived_schedule_weeks' ) )->invoke(
			null,
			array( $week ),
			array( '2026-09' => true )
		);

		self::assertSame( array( $week ), $schedule_import );
		self::assertSame( array(), $schedule_skipped );
	}

	public function test_support_archive_partition_uses_monday_start_at_month_boundary(): void {
		$week = array(
			'weekDate'      => 'SEPTEMBER 3',
			'sourceWeekDate' => 'AUGUST 31–SEPTEMBER 6',
			'meetingDate'   => '2026-09-03',
			'month'         => 9,
			'year'          => 2026,
		);

		[ $support_import, $support_skipped ] = ( new ReflectionMethod( Schedule_Importer::class, 'partition_archived_support_weeks' ) )->invoke(
			null,
			array( $week ),
			array( '2026-08' => true )
		);

		self::assertSame( array(), $support_import );
		self::assertSame( 'SEPTEMBER 3', $support_skipped[0]['weekDate'] );

		[ $support_import, $support_skipped ] = ( new ReflectionMethod( Schedule_Importer::class, 'partition_archived_support_weeks' ) )->invoke(
			null,
			array( $week ),
			array( '2026-09' => true )
		);

		self::assertSame( array( $week ), $support_import );
		self::assertSame( array(), $support_skipped );
	}

	public function test_support_archive_partition_uses_monday_start_across_new_year(): void {
		$week = array(
			'weekDate'      => 'JANUARY 1',
			'sourceWeekDate' => 'DECEMBER 29–JANUARY 4',
			'meetingDate'   => '2026-01-01',
			'month'         => 1,
			'year'          => 2026,
		);

		[ $support_import, $support_skipped ] = ( new ReflectionMethod( Schedule_Importer::class, 'partition_archived_support_weeks' ) )->invoke(
			null,
			array( $week ),
			array( '2025-12' => true )
		);

		self::assertSame( array(), $support_import );
		self::assertSame( 'JANUARY 1', $support_skipped[0]['weekDate'] );

		[ $support_import, $support_skipped ] = ( new ReflectionMethod( Schedule_Importer::class, 'partition_archived_support_weeks' ) )->invoke(
			null,
			array( $week ),
			array( '2026-01' => true )
		);

		self::assertSame( array( $week ), $support_import );
		self::assertSame( array(), $support_skipped );
	}

	public function test_commit_revalidates_access_and_archive_state_under_provisioning_mutex(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Schedule_Importer.php' );
		$start  = (int) strpos( $source, 'private static function commit(' );
		$end    = (int) strpos( $source, 'private static function partition_existing_weeks(', $start );
		$commit = substr( $source, $start, $end - $start );

		$mutex       = (int) strpos( $commit, 'Access::with_provisioning_lock(' );
		$freshCap    = (int) strpos( $commit, 'Security::require_fresh_cap(', $mutex );
		$archiveRead = (int) strpos( $commit, 'Settings::ui_preferences()', $freshCap );
		$transaction = (int) strpos( $commit, 'Db::transaction(', $archiveRead );
		self::assertTrue( $mutex < $freshCap && $freshCap < $archiveRead && $archiveRead < $transaction );
		self::assertStringContainsString( "\$preferences['scheduleArchivedMonths']", $commit );
		self::assertStringContainsString( "\$preferences['supportArchivedMonths']", $commit );
		self::assertStringContainsString( 'self::partition_archived_schedule_weeks(', $commit );
		self::assertStringContainsString( 'self::partition_archived_support_weeks(', $commit );
		self::assertStringContainsString( "Db::advisory_lock_name( 'clm_schedule_', 40, 'schedule-import' )", $commit );
		self::assertStringContainsString( "'schedule_month_archived'", $commit );
		self::assertStringContainsString( "'support_month_archived'", $commit );
	}

	public function test_complete_import_preserves_the_exact_source_fingerprint(): void {
		$source_sha = str_repeat( 'a', 64 );
		$plan       = array(
			$this->fingerprint_week( '2026-07-30', 'JEREMIAH 20-21', 'Bible Reading' ),
			$this->fingerprint_week( '2026-08-06', 'JEREMIAH 22-23', 'Spiritual Gems' ),
		);
		$fingerprint = ( new ReflectionMethod( Schedule_Importer::class, 'import_fingerprint' ) )->invoke(
			null,
			$source_sha,
			$plan,
			$plan
		);

		self::assertSame( $source_sha, $fingerprint );
	}

	public function test_partial_import_fingerprint_covers_only_the_inserted_week_content(): void {
		$july   = $this->fingerprint_week( '2026-07-30', 'JEREMIAH 20-21', 'Bible Reading' );
		$august = $this->fingerprint_week( '2026-08-06', 'JEREMIAH 22-23', 'Spiritual Gems' );
		$method = new ReflectionMethod( Schedule_Importer::class, 'import_fingerprint' );

		$first = $method->invoke(
			null,
			str_repeat( 'a', 64 ),
			array( $july, $august ),
			array( $august )
		);
		$changed_skipped                  = $july;
		$changed_skipped['bibleReading'] = 'CHANGED SKIPPED CONTENT';
		$second                           = $method->invoke(
			null,
			str_repeat( 'b', 64 ),
			array( $changed_skipped, $august ),
			array( $august )
		);
		$changed_imported                  = $august;
		$changed_imported['bibleReading'] = 'CHANGED IMPORTED CONTENT';
		$third                             = $method->invoke(
			null,
			str_repeat( 'c', 64 ),
			array( $july, $changed_imported ),
			array( $changed_imported )
		);

		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $first );
		self::assertSame( $first, $second );
		self::assertNotSame( $first, $third );
		self::assertNotSame( str_repeat( 'a', 64 ), $first );
	}

	/** A week saved before there were study points is still the same week, so importing it again is still refused. */
	public function test_the_study_point_is_stored_and_stays_out_of_the_import_fingerprint(): void {
		$july                                = $this->fingerprint_week( '2026-07-30', 'JEREMIAH 20-21', 'Bible Reading' );
		$august                              = $this->fingerprint_week( '2026-08-06', 'JEREMIAH 22-23', 'Bible Reading' );
		$with_point                          = $august;
		$with_point['parts'][0]['studyPoint'] = 'th study 10';
		$method                              = new ReflectionMethod( Schedule_Importer::class, 'import_fingerprint' );
		self::assertSame(
			$method->invoke( null, str_repeat( 'a', 64 ), array( $july, $august ), array( $august ) ),
			$method->invoke( null, str_repeat( 'a', 64 ), array( $july, $with_point ), array( $with_point ) )
		);

		$normalize = new ReflectionMethod( Schedule_Importer::class, 'normalize_part' );
		self::assertSame( 'th study 10', $normalize->invoke( null, $with_point['parts'][0] )['studyPoint'] );
		self::assertNull( $normalize->invoke( null, $august['parts'][0] )['studyPoint'] );
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Schedule_Importer.php' );
		self::assertStringContainsString( "'study_point' => \$part['studyPoint']", $source );
	}

	public function test_commit_checks_and_stores_the_post_partition_fingerprint(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Schedule_Importer.php' );
		$start  = (int) strpos( $source, 'private static function commit(' );
		$end    = (int) strpos( $source, 'private static function import_fingerprint(', $start );
		$commit = substr( $source, $start, $end - $start );

		$schedule_partition = (int) strpos( $commit, 'self::partition_archived_schedule_weeks(' );
		$support_partition  = (int) strpos( $commit, 'self::partition_archived_support_weeks(', $schedule_partition );
		$fingerprint        = (int) strpos( $commit, 'self::import_fingerprint(', $support_partition );
		$duplicate          = (int) strpos( $commit, 'self::uploaded_fingerprint_exists( $import_fingerprint, true )', $fingerprint );
		$insert             = (int) strpos( $commit, "'file_sha256' => \$import_fingerprint", $duplicate );

		self::assertTrue( $schedule_partition < $support_partition && $support_partition < $fingerprint && $fingerprint < $duplicate && $duplicate < $insert );
		self::assertStringContainsString( "'sha256'             => \$source['sha256']", $commit );
	}

	public function test_extracts_only_visible_epub_spine_text(): void {
		$file = $this->epub(array(
			'OEBPS/week.xhtml' => <<<'XHTML'
<!doctype html>
<html><body>
<h1>JANUARY 5-11</h1>
<p>PSALMS 1-3</p>
<script>SECRET SCRIPT CONTENT</script>
<p>TREASURES FROM GOD'S WORD</p>
</body></html>
XHTML,
		));
		$method = new ReflectionMethod(Schedule_Importer::class, 'extract_text');
		$text = $method->invoke(null, $file, 'epub');

		self::assertStringContainsString('JANUARY 5-11', $text);
		self::assertStringContainsString('PSALMS 1-3', $text);
		self::assertStringNotContainsString('SECRET SCRIPT CONTENT', $text);
	}

	public function test_preserves_full_punctuated_titles_from_epub_xhtml(): void {
		$file = $this->epub(array(
			'OEBPS/week.xhtml' => <<<'XHTML'
<!doctype html>
<html><head><meta charset="utf-8"></head><body>
<h1>AUGUST 31–SEPTEMBER 6</h1>
<h2>JEREMIAH 31</h2>
<h3>Song 27 and Prayer | Opening Comments <span>(1 min.)</span></h3>
<h2>TREASURES FROM GOD’S WORD</h2>
<h3><strong>1. “I Will Make .&nbsp;.&nbsp;. a New Covenant”</strong></h3>
<div><p>(10 min.)</p></div>
<h3>2. Spiritual Gems</h3>
<p>(10 min.)</p>
<h3>3. Bible Reading</h3>
<p>(4 min.) Jer 31:1-11</p>
<h2>APPLY YOURSELF TO THE FIELD MINISTRY</h2>
<h3>4. Starting a Conversation</h3>
<p>(3 min.)</p>
<h2>LIVING AS CHRISTIANS</h2>
<h3>5. Be Adaptable​—Use JW.ORG</h3>
<p>(15 min.) Discussion.</p>
<h3>6. Congregation Bible Study</h3>
<p>(30 min.)</p>
</body></html>
XHTML,
		));
		$method = new ReflectionMethod(Schedule_Importer::class, 'extract_text');
		$text = $method->invoke(null, $file, 'epub');
		$weeks = Workbook_Parser::parse_text($text);
		$treasures = array_values(array_filter(
			$weeks[0]['parts'],
			static fn (array $part): bool => 'treasures' === $part['section'] && 'talk' === $part['partType']
		));
		$living = array_values(array_filter(
			$weeks[0]['parts'],
			static fn (array $part): bool => 'living' === $part['section'] && 'discussion' === $part['partType']
		));

		self::assertStringContainsString('1. “I Will Make . . . a New Covenant”', $text);
		self::assertStringContainsString('5. Be Adaptable—Use JW.ORG', str_replace("\u{200B}", '', $text));
		self::assertSame('“I Will Make . . . a New Covenant”', $treasures[0]['title']);
		self::assertSame('Be Adaptable—Use JW.ORG', $living[0]['title']);
	}

	public function test_rejects_pdf_extension_before_reading_or_parsing_the_file(): void {
		$method = new ReflectionMethod(Schedule_Importer::class, 'inspect_source');

		try {
			$method->invoke(
				null,
				array(
					'name'     => 'meeting-workbook.pdf',
					'tmp_name' => '/path/that/does/not/exist.pdf',
					'error'    => UPLOAD_ERR_OK,
					'size'     => 1,
				)
			);
			self::fail('PDF import should be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame(415, $error->status());
			self::assertSame('unsupported_media_type', $error->error_code());
			self::assertSame('PDF workbook import is not supported. Upload an EPUB workbook.', $error->getMessage());
		}
	}

	public function test_text_extraction_has_no_pdf_parser_path(): void {
		$method = new ReflectionMethod(Schedule_Importer::class, 'extract_text');

		try {
			$method->invoke(null, '/path/that/does/not/exist.pdf', 'pdf');
			self::fail('PDF extraction should be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame(415, $error->status());
			self::assertSame('unsupported_media_type', $error->error_code());
		}

		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Schedule_Importer.php');
		self::assertStringNotContainsString('Smalot\\PdfParser', $source);
	}

	public function test_rejects_an_archive_path_that_escapes_root(): void {
		$this->expectException(Domain_Error::class);
		$method = new ReflectionMethod(Schedule_Importer::class, 'archive_path');
		$method->invoke(null, '', '../../outside.xhtml');
	}

	/** @return array<string,mixed> */
	private function fingerprint_week( string $meeting_date, string $reading, string $title ): array {
		$month = (int) substr( $meeting_date, 5, 2 );
		$day   = (int) substr( $meeting_date, 8, 2 );
		return array(
			'meetingDate'  => $meeting_date,
			'weekDate'     => strtoupper( date( 'F j', strtotime( $meeting_date ) ) ),
			'bibleReading' => $reading,
			'month'        => $month,
			'year'         => (int) substr( $meeting_date, 0, 4 ),
			'parts'        => array(
				array(
					'section'           => 'treasures',
					'partNumber'        => $day,
					'title'             => $title,
					'duration'          => 4,
					'partType'          => 'bibleReading',
					'requiresAssistant' => false,
					'minRating'         => 1,
					'songNumber'        => null,
					'isPlaceholder'     => false,
				),
			),
		);
	}

	/** @return array<string,mixed> */
	private function existing_state_week(): array {
		return array(
			'weekDate' => 'JANUARY 1',
			'meetingDate' => '2026-01-01',
			'year' => 2026,
		);
	}

	/** @return array<string,mixed> */
	private function stored_existing_week(): array {
		return array(
			'id' => '123e4567-e89b-42d3-a456-426614174000',
			'week_date' => 'DECEMBER 29–JANUARY 4',
			'bible_reading' => 'ISAIAH 1-3',
			'month' => '1',
			'year' => '2025',
		);
	}

	/** @param array<string,string> $documents */
	private function epub(array $documents): string {
		$file = tempnam(sys_get_temp_dir(), 'clm-epub-test-');
		self::assertIsString($file);
		$this->temporary_files[] = $file;
		$zip = new ZipArchive();
		self::assertTrue($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE));
		$zip->addFromString('mimetype', 'application/epub+zip');
		$zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
		$zip->addFromString('META-INF/container.xml', <<<'XML'
<?xml version="1.0"?>
<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
  <rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles>
</container>
XML
		);
		$manifest = '';
		$spine = '';
		$index = 0;
		foreach ($documents as $path => $content) {
			++$index;
			$id = 'doc' . $index;
			$href = basename($path);
			$manifest .= '<item id="' . $id . '" href="' . $href . '" media-type="application/xhtml+xml"/>';
			$spine .= '<itemref idref="' . $id . '"/>';
			$zip->addFromString($path, $content);
		}
		$zip->addFromString(
			'OEBPS/content.opf',
			'<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf"><manifest>'
			. $manifest . '</manifest><spine>' . $spine . '</spine></package>'
		);
		self::assertTrue($zip->close());
		return $file;
	}
}
