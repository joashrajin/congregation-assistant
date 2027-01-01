<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Workbook_Parser;
use CLM\OverseerSuite\Domain\Settings;
use PHPUnit\Framework\TestCase;

final class WorkbookRatingsWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $queries       = 0;

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	public function esc_like(string $value): string {
		return $value;
	}

	public function get_var(string $query): mixed {
		++$this->queries;
		return str_contains($query, 'SHOW TABLES') ? 'wp_clm_settings' : '{"talk":5,"gems":4}';
	}
}

final class WorkbookParserTest extends TestCase {
	public function test_parses_a_bounded_workbook_week(): void {
		$text = <<<'TEXT'
JANUARY 5-11
PSALMS 1-3
Song 1 and Prayer
TREASURES FROM GOD'S WORD
1. Treasures From God's Word (10 min.)
2. Spiritual Gems (10 min.)
3. Bible Reading (4 min.)
APPLY YOURSELF TO THE FIELD MINISTRY
4. Starting a Conversation — Demonstration (3 min.)
LIVING AS CHRISTIANS
Song 2
5. Local Needs (15 min.)
6. Congregation Bible Study (30 min.)
Concluding Comments
Song 3 and Prayer
TEXT;

		$weeks = Workbook_Parser::parse_text($text);

		self::assertCount(1, $weeks);
		self::assertSame('JANUARY 5-11', $weeks[0]['weekDate']);
		self::assertSame('PSALMS 1-3', $weeks[0]['bibleReading']);
		$types = array_column($weeks[0]['parts'], 'partType');
		self::assertContains('gems', $types);
		self::assertContains('bibleReading', $types);
		self::assertContains('conversation', $types);
		self::assertContains('cbs', $types);
		self::assertContains('concludingComments', $types);
		$part_numbers = array_column($weeks[0]['parts'], 'partNumber');
		self::assertSame(range(1, count($part_numbers)), $part_numbers);
		self::assertLessThanOrEqual(100, max($part_numbers));
	}

	public function test_parses_a_year_crossing_heading_that_carries_years(): void {
		// The EPUB's contents list comes first, in mixed case, as in mwb_E_202611.epub.
		$text = <<<'TEXT'
Our Christian Life and Ministry—Meeting Workbook, November-December 2026
December 21-27
December 28, 2026–January 3, 2027
Page Navigation
DECEMBER 21-27
EZEKIEL 7-8
Song 128 and Prayer | Opening Comments (1 min.)
TREASURES FROM GOD’S WORD
1. Jehovah’s Day Will Come on Time
(10 min.)
2. Spiritual Gems
(10 min.)
3. Bible Reading
(4 min.) Eze 7:1-13
APPLY YOURSELF TO THE FIELD MINISTRY
4. Starting a Conversation
(3 min.) HOUSE TO HOUSE.
LIVING AS CHRISTIANS
Song 139
5. Imagine the Outcome
(15 min.) Discussion.
6. Congregation Bible Study
(30 min.)
Concluding Comments (3 min.) | Song 72 and Prayer
DECEMBER 28, 2026–JANUARY 3, 2027
EZEKIEL 9-10
Song 119 and Prayer | Opening Comments (1 min.)
TREASURES FROM GOD’S WORD
1. Help Others to Survive Armageddon
(10 min.)
2. Spiritual Gems
(10 min.)
3. Bible Reading
(4 min.) Eze 9:1-11
APPLY YOURSELF TO THE FIELD MINISTRY
4. Starting a Conversation
(3 min.) HOUSE TO HOUSE.
LIVING AS CHRISTIANS
Song 60
5. Save Yourself and Those Who Listen to You
(15 min.) Discussion.
6. Congregation Bible Study
(30 min.)
Concluding Comments (3 min.) | Song 135 and Prayer
TEXT;

		$weeks = Workbook_Parser::parse_text($text);

		self::assertCount(2, $weeks);
		self::assertSame('DECEMBER 21-27', $weeks[0]['weekDate']);
		self::assertSame('DECEMBER 28–JANUARY 3', $weeks[1]['weekDate']);
		self::assertNull($weeks[0]['startYear']);
		self::assertSame(2026, $weeks[1]['startYear']);
		self::assertSame('EZEKIEL 9-10', $weeks[1]['bibleReading']);
		self::assertNotContains('Help Others to Survive Armageddon', array_column($weeks[0]['parts'], 'title'));
		self::assertContains('Help Others to Survive Armageddon', array_column($weeks[1]['parts'], 'title'));
		self::assertSame(array(128, 139, 72), array_values(array_filter(array_column($weeks[0]['parts'], 'songNumber'))));
		self::assertSame(array(119, 60, 135), array_values(array_filter(array_column($weeks[1]['parts'], 'songNumber'))));
	}

	public function test_refuses_a_week_whose_part_numbers_repeat(): void {
		$text = <<<'TEXT'
DECEMBER 21-27
EZEKIEL 7-8
Song 128 and Prayer
TREASURES FROM GOD’S WORD
1. Jehovah’s Day Will Come on Time (10 min.)
2. Spiritual Gems (10 min.)
LIVING AS CHRISTIANS
3. Congregation Bible Study (30 min.)
AN UNRECOGNIZED WEEK HEADING
TREASURES FROM GOD’S WORD
1. Help Others to Survive Armageddon (10 min.)
2. Spiritual Gems (10 min.)
TEXT;

		try {
			Workbook_Parser::parse_text($text);
			self::fail('A week that repeats part numbers must be refused.');
		} catch (Domain_Error $error) {
			self::assertSame('workbook_week_unrecognized', $error->error_code());
			self::assertSame(400, $error->status());
			self::assertSame('Nothing was imported. The DECEMBER 21-27 week repeats part 1, so the heading of the week after it was not recognized.', $error->getMessage());
		}
	}

	/**
	 * @return iterable<string,array{string,string,int}>
	 */
	public static function year_heading_provider(): iterable {
		yield 'both years' => array('DECEMBER 28, 2026–JANUARY 3, 2027', 'DECEMBER 28–JANUARY 3', 2026);
		yield 'end year only, across the new year' => array('DECEMBER 28–JANUARY 3, 2027', 'DECEMBER 28–JANUARY 3', 2026);
		yield 'end year only, same month' => array('DECEMBER 22-28, 2025', 'DECEMBER 22-28', 2025);
		yield 'start year only' => array('DECEMBER 29, 2025–JANUARY 4', 'DECEMBER 29–JANUARY 4', 2025);
		yield 'hyphen and mixed case' => array('December 28, 2026-January 3, 2027', 'DECEMBER 28–JANUARY 3', 2026);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('year_heading_provider')]
	public function test_reads_the_year_stated_in_a_heading(string $heading, string $label, int $year): void {
		$weeks = Workbook_Parser::parse_text($heading . "\nEZEKIEL 9-10\nTREASURES FROM GOD’S WORD\n1. Help Others to Survive Armageddon (10 min.)\n");

		self::assertCount(1, $weeks);
		self::assertSame($label, $weeks[0]['weekDate']);
		self::assertSame($year, $weeks[0]['startYear']);
	}

	public function test_ignores_a_heading_whose_years_do_not_fit_the_range(): void {
		self::assertSame(array(), Workbook_Parser::parse_text("DECEMBER 28, 2026–JANUARY 3, 2029\nTREASURES FROM GOD’S WORD\n1. Help Others (10 min.)\n"));
		self::assertSame(array(), Workbook_Parser::parse_text("DECEMBER 21, 2026-27, 2027\nTREASURES FROM GOD’S WORD\n1. Help Others (10 min.)\n"));
	}

	public function test_rejects_oversized_text(): void {
		$this->expectException(InvalidArgumentException::class);
		Workbook_Parser::parse_text(str_repeat('A', 20 * MB_IN_BYTES + 1));
	}

	public function test_returns_no_weeks_for_unrecognized_text(): void {
		self::assertSame(array(), Workbook_Parser::parse_text("not a workbook\njust text"));
	}

	public function test_parses_epub_parts_when_duration_and_description_are_on_the_next_line(): void {
		$text = <<<'TEXT'
JULY 6-12
THE SONG OF SOLOMON 2-4
Song 1 and Prayer
TREASURES FROM GOD'S WORD
1. Treasures From God's Word
(10 min.)
2. Spiritual Gems
(10 min.)
3. Bible Reading
(4 min.) Jer 13:1-14
APPLY YOURSELF TO THE FIELD MINISTRY
4. Explaining Your Beliefs — Talk
(5 min.) Assigned to a brother.
LIVING AS CHRISTIANS
5. Congregation Bible Study
(30 min.)
Concluding Comments
Song 2 and Prayer
TEXT;

		$weeks = Workbook_Parser::parse_text($text);
		$parts = array_column($weeks[0]['parts'], null, 'partType');

		self::assertSame('THE SONG OF SOLOMON 2-4', $weeks[0]['bibleReading']);
		self::assertSame(10, $parts['talk']['duration']);
		self::assertSame(4, $parts['bibleReading']['duration']);
		self::assertSame(5, $parts['explainingBeliefs']['duration']);
		self::assertFalse($parts['explainingBeliefs']['requiresAssistant']);
		self::assertFalse($parts['bibleReading']['isPlaceholder']);
	}

	/** What the workbook prints for the student, and nothing for the other parts or the references of a topic. */
	public function test_reads_the_study_point_of_each_student_part(): void {
		$text = <<<'TEXT'
JULY 6-12
PSALMS 2-4
Song 1 and Prayer
TREASURES FROM GOD'S WORD
1. A Treasure From This Week
(10 min.) An outline. (th study 1)
2. Spiritual Gems
(10 min.)
3. Bible Reading
(4 min.) Ps 2:1-12 (th study 10)
APPLY YOURSELF TO THE FIELD MINISTRY
4. Starting a Conversation
(3 min.) HOUSE TO HOUSE. Offer a study. (lmd lesson 1 point 3)
5. Following Up
(4 min.) PUBLIC WITNESSING. (lmd  lesson 9 points 4-5).
6. Making Disciples
(5 min.) lff lesson 19 summary, review, and goal
7. Explaining Your Beliefs
(5 min.) Talk. ijwbq article 12—Theme: A Question (th study 14)
8. Talk
(5 min.) lmd appendix A point 18—Theme: A Reason (see the picture)
9. What Would You Say?
(5 min.) Discussion. (lmd lesson 1 point 3)
LIVING AS CHRISTIANS
Song 2
10. Be Kind
(15 min.) Discussion. (lmd lesson 2 point 3)
11. Congregation Bible Study
(30 min.)
Concluding Comments
Song 3 and Prayer
TEXT;

		$points = array();
		foreach (Workbook_Parser::parse_text($text)[0]['parts'] as $part) {
			if (null !== $part['studyPoint']) {
				$points[$part['title']] = $part['studyPoint'];
			}
		}
		self::assertSame(
			array(
				'Bible Reading'           => 'th study 10',
				'Starting a Conversation' => 'lmd lesson 1 point 3',
				'Following Up'            => 'lmd lesson 9 points 4-5',
				'Explaining Your Beliefs' => 'th study 14',
			),
			$points
		);
	}

	public function test_explaining_beliefs_demonstration_requires_an_assistant(): void {
		$text = <<<'TEXT'
JULY 13-19
THE SONG OF SOLOMON 5-8
Song 1 and Prayer
TREASURES FROM GOD'S WORD
1. Treasures From God's Word (10 min.)
2. Spiritual Gems (10 min.)
3. Bible Reading (4 min.)
APPLY YOURSELF TO THE FIELD MINISTRY
4. Explaining Your Beliefs — Demonstration (5 min.)
LIVING AS CHRISTIANS
5. Congregation Bible Study (30 min.)
Concluding Comments
Song 2 and Prayer
TEXT;

		$weeks = Workbook_Parser::parse_text($text);
		$parts = array_column($weeks[0]['parts'], null, 'partType');

		self::assertTrue($parts['explainingBeliefs']['requiresAssistant']);
		self::assertSame('Explaining Your Beliefs', $parts['explainingBeliefs']['title']);
	}

	/** January and February 2027: the first Making Disciples part is a talk by the chairman, not a student's. */
	public function test_a_ministry_talk_by_the_chairman_is_no_student_part(): void {
		$text = <<<'TEXT'
JANUARY 25-31
ISAIAH 1-2
Song 1 and Prayer
TREASURES FROM GOD'S WORD
1. Treasures From God's Word (10 min.)
2. Spiritual Gems (10 min.)
3. Bible Reading (4 min.)
APPLY YOURSELF TO THE FIELD MINISTRY
4. Making Disciples (2 min.) Talk by chairman. Review one point of the brochure.
5. Making Disciples
(2 min.) Talk by the chairman. Review one point of the brochure.
6. Making Disciples (3 min.) Demonstration. The chairman introduces it. (lmd lesson 11 point 3)
7. Talk (4 min.) Theme: Who Is the Chairman? (th study 1)
LIVING AS CHRISTIANS
8. Discussion (15 min.) Talk by chairman.
9. Congregation Bible Study (30 min.)
Concluding Comments
Song 2 and Prayer
TEXT;

		$parts = array_values(array_filter(
			Workbook_Parser::parse_text($text)[0]['parts'],
			static fn(array $part): bool => 'ministry' === $part['section'] || 'Discussion' === $part['title']
		));
		$row   = static fn(array $part): array => array($part['title'], $part['partType'], $part['requiresAssistant'], $part['studyPoint'], $part['duration']);

		self::assertSame(
			array(
				array('Talk by chairman', 'chairmanTalk', false, null, 2),
				array('Talk by chairman', 'chairmanTalk', false, null, 2),
				array('Making Disciples', 'makingDisciples', true, 'lmd lesson 11 point 3', 3),
				array('Talk', 'talk', false, 'th study 1', 4),
				array('Discussion', 'discussion', false, null, 15),
			),
			array_map($row, $parts)
		);
	}

	public function test_parses_what_would_you_say_as_a_non_student_discussion(): void {
		$text = <<<'TEXT'
SEPTEMBER 21-27
JEREMIAH 39-40
Song 1 and Prayer
TREASURES FROM GOD'S WORD
1. Treasures From God's Word
(10 min.)
2. Spiritual Gems
(10 min.)
3. Bible Reading
(4 min.)
APPLY YOURSELF TO THE FIELD MINISTRY
4. Starting a Conversation
(3 min.) PUBLIC WITNESSING.
5. Following Up
(4 min.) HOUSE TO HOUSE.
6. What Would You Say?
(6 min.) Discussion. HOUSE TO HOUSE. Briefly review lmd lesson 2 point 5.
LIVING AS CHRISTIANS
Song 2
7. Congregation Bible Study
(30 min.)
Concluding Comments
Song 3 and Prayer
TEXT;

		$weeks = Workbook_Parser::parse_text( $text );
		$parts = array_values(
			array_filter(
				$weeks[0]['parts'],
				static fn( array $part ): bool => 'whatWouldYouSay' === $part['partType']
			)
		);

		self::assertCount( 1, $parts );
		self::assertSame( 'ministry', $parts[0]['section'] );
		self::assertSame( 'What Would You Say?', $parts[0]['title'] );
		self::assertSame( 6, $parts[0]['duration'] );
		self::assertSame( 1, $parts[0]['minRating'] );
		self::assertFalse( $parts[0]['requiresAssistant'] );

		$ratings = new ReflectionMethod( Settings::class, 'ratings' );
		self::assertSame(
			array( 'whatWouldYouSay' => 3 ),
			$ratings->invoke( null, array( 'whatWouldYouSay' => 3 ) )
		);

		$classify = new ReflectionMethod( Workbook_Parser::class, 'classify' );
		self::assertSame(
			array( 'partType' => 'discussion', 'requiresAssistant' => false ),
			$classify->invoke( null, 'What Would You Say About Rising Costs?', 'living', 0 )
		);
		self::assertSame(
			array( 'partType' => 'talk', 'requiresAssistant' => false ),
			$classify->invoke( null, 'What Would You Say About Rising Costs?', 'ministry', 0 )
		);
	}

	public function test_preserves_punctuation_in_unique_weekly_titles(): void {
		$text = <<<'TEXT'
AUGUST 31–SEPTEMBER 6
JEREMIAH 31
Song 27 and Prayer
TREASURES FROM GOD'S WORD
1. “I Will Make . . . a New Covenant”
(10 min.)
2. Spiritual Gems
(10 min.)
3. Bible Reading
(4 min.)
APPLY YOURSELF TO THE FIELD MINISTRY
4. Starting a Conversation
(3 min.)
LIVING AS CHRISTIANS
Song 67
5. Be Adaptable—Use JW.ORG
(15 min.) Discussion.
6. Congregation Bible Study
(30 min.)
Concluding Comments
Song 132 and Prayer
TEXT;

		$weeks = Workbook_Parser::parse_text($text);
		$treasures = array_values(array_filter(
			$weeks[0]['parts'],
			static fn (array $part): bool => 'treasures' === $part['section'] && 'talk' === $part['partType']
		));
		$living = array_values(array_filter(
			$weeks[0]['parts'],
			static fn (array $part): bool => 'living' === $part['section'] && 'discussion' === $part['partType']
		));

		self::assertSame('“I Will Make . . . a New Covenant”', $treasures[0]['title']);
		self::assertSame('Be Adaptable—Use JW.ORG', $living[0]['title']);
	}

	public function test_stored_rating_overrides_are_loaded_once_per_request(): void {
		$original = $GLOBALS['wpdb'];
		$db = new WorkbookRatingsWpdb();
		$GLOBALS['wpdb'] = $db;
		$cache = new ReflectionProperty(Workbook_Parser::class, 'stored_ratings_cache');
		$cache->setValue(null, null);
		$rating = new ReflectionMethod(Workbook_Parser::class, 'rating');

		try {
			self::assertSame(5, $rating->invoke(null, 'talk'));
			self::assertSame(4, $rating->invoke(null, 'gems'));
			self::assertSame(2, $db->queries);
		} finally {
			$cache->setValue(null, null);
			$GLOBALS['wpdb'] = $original;
		}
	}
}
