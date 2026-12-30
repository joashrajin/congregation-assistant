<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Schedule_Export;
use PHPUnit\Framework\TestCase;

final class CircuitVisitProgramTest extends TestCase {
	public function test_projection_replaces_cbs_without_mutating_the_stored_program(): void {
		$stored = $this->stored_parts();
		$parts  = Schedule::project_circuit_visit_parts(
			$stored,
			array(
				'circuitOverseerName' => 'Visiting Overseer',
				'serviceTalkTitle'     => 'Remain Spiritually Awake',
				'closingSongNumber'    => null,
			)
		);

		self::assertSame(
			array( 'chairman', 'living-discussion', 'concluding', 'middle-song', 'cbs', 'closing-song', 'closing-prayer' ),
			array_column( $parts, 'id' )
		);
		$by_id        = array_column( $parts, null, 'id' );
		$service_talk = $by_id['cbs'];

		self::assertSame( 12, $by_id['concluding']['partNumber'] );
		self::assertSame( 'living', $by_id['concluding']['section'] );
		self::assertSame( 'Concluding Comments', $by_id['concluding']['title'] );
		self::assertSame( 3, $by_id['concluding']['duration'] );
		self::assertSame( '19:19', $by_id['concluding']['startTimeOverride'] );
		self::assertSame( 'concludingComments', $by_id['concluding']['circuitVisitRole'] );
		self::assertSame( 14, $service_talk['partNumber'] );
		self::assertSame( 'living', $service_talk['section'] );
		self::assertSame( 'talk', $service_talk['partType'] );
		self::assertSame( 30, $service_talk['duration'] );
		self::assertNull( $service_talk['startTimeOverride'] );
		self::assertSame( 'Remain Spiritually Awake', $service_talk['title'] );
		self::assertSame( 'Visiting Overseer', $service_talk['externalSpeakerName'] );
		self::assertSame( 'serviceTalk', $service_talk['circuitVisitRole'] );
		self::assertTrue( $service_talk['circuitVisitManaged'] );
		self::assertSame( array(), $service_talk['assignments'] );
		self::assertSame( array(), $service_talk['roles'] );
		self::assertSame( array(), Schedule::assignment_roles_for_projection( $service_talk ) );

		self::assertSame( 'Song TBD and Prayer', $by_id['closing-song']['title'] );
		self::assertSame( 'living', $by_id['closing-song']['section'] );
		self::assertNull( $by_id['closing-song']['songNumber'] );
		self::assertSame( 'closingSong', $by_id['closing-song']['circuitVisitRole'] );
		self::assertTrue( $by_id['closing-prayer']['circuitVisitManaged'] );
		self::assertSame( 'closingPrayer', $by_id['closing-prayer']['circuitVisitRole'] );

		self::assertSame( 'cbs', $stored[2]['partType'] );
		self::assertCount( 2, $stored[2]['assignments'] );
		self::assertSame( 14, $stored[4]['partNumber'] );
	}

	public function test_projection_normalizes_malformed_managed_rows_before_calculating_times(): void {
		$stored                = $this->stored_parts();
		$stored[4]['section']  = 'treasures';
		$stored[4]['title']    = 'Imported conclusion';
		$stored[4]['duration'] = 99;
		$stored[5]['section']  = 'ministry';
		$stored[6]['section']  = 'treasures';

		$parts = Schedule::project_circuit_visit_parts(
			$stored,
			array(
				'circuitOverseerName' => 'Visiting Overseer',
				'serviceTalkTitle'    => 'Remain Spiritually Awake',
				'closingSongNumber'   => null,
			)
		);
		$by_id = array_column( $parts, null, 'id' );

		self::assertSame( 'living', $by_id['concluding']['section'] );
		self::assertSame( 'Concluding Comments', $by_id['concluding']['title'] );
		self::assertSame( 3, $by_id['concluding']['duration'] );
		self::assertSame( 'living', $by_id['closing-song']['section'] );
		self::assertSame( 'living', $by_id['closing-prayer']['section'] );
		$times = ( new ReflectionMethod( Schedule_Export::class, 'start_times' ) )->invoke( null, $parts );
		self::assertSame( '19:22', $times['cbs'] );
	}

	public function test_projection_rejects_equal_or_reversed_bible_study_and_conclusion_anchors(): void {
		foreach ( array( array( 14, 14 ), array( 15, 14 ) ) as [$cbs_number, $concluding_number] ) {
			$stored                  = $this->stored_parts();
			$stored[2]['partNumber'] = $cbs_number;
			$stored[4]['partNumber'] = $concluding_number;
			try {
				Schedule::project_circuit_visit_parts( $stored, array() );
				self::fail( 'Expected malformed circuit-visit anchor order to be rejected.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'must come before Concluding Comments', $error->getMessage() );
			}
		}
	}

	public function test_projection_requires_exactly_one_closing_prayer_after_the_closing_song(): void {
		$missing                    = array_values(
			array_filter(
				$this->stored_parts(),
				static fn( array $part ): bool => 'closing-prayer' !== $part['id']
			)
		);
		$duplicate                  = $this->stored_parts();
		$duplicate[]                = array_replace(
			$duplicate[6],
			array(
				'id'         => 'duplicate-closing-prayer',
				'partNumber' => 17,
			)
		);
		$misplaced                  = $this->stored_parts();
		$misplaced[6]['partNumber'] = 15;

		foreach ( array( $missing, $duplicate, $misplaced ) as $stored ) {
			try {
				Schedule::project_circuit_visit_parts( $stored, array() );
				self::fail( 'Expected malformed circuit-visit closing prayer anchors to be rejected.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'exactly one closing prayer row after the closing song', $error->getMessage() );
			}
		}
	}

	public function test_projection_uses_tbd_copy_until_program_values_are_known_and_honours_the_song_snapshot(): void {
		$tbd = Schedule::project_circuit_visit_parts(
			$this->stored_parts(),
			array(
				'circuitOverseerName' => '',
				'serviceTalkTitle'     => '',
				'closingSongNumber'    => '',
			)
		);
		$by_id = array_column( $tbd, null, 'id' );
		self::assertSame( 'Service Talk — title TBD', $by_id['cbs']['title'] );
		self::assertSame( '', $by_id['cbs']['externalSpeakerName'] );
		self::assertSame( array(), $by_id['cbs']['roles'] );
		self::assertSame( 'Song TBD and Prayer', $by_id['closing-song']['title'] );
		self::assertNull( $by_id['closing-song']['songNumber'] );

		$known = Schedule::project_circuit_visit_parts(
			$this->stored_parts(),
			array(
				'circuitOverseerName' => 'Snapshot Name',
				'serviceTalkTitle'     => 'Snapshot Talk',
				'closingSongNumber'    => 56,
			)
		);
		$known_by_id = array_column( $known, null, 'id' );
		self::assertSame( 'Song 56 and Prayer', $known_by_id['closing-song']['title'] );
		self::assertSame( 56, $known_by_id['closing-song']['songNumber'] );
	}

	public function test_null_program_is_an_exact_noop(): void {
		$stored = $this->stored_parts();
		self::assertSame( $stored, Schedule::project_circuit_visit_parts( $stored, null ) );
	}

	public function test_canonical_export_order_and_running_times_match_the_circuit_visit_program(): void {
		$parts = Schedule::project_circuit_visit_parts(
			$this->stored_parts(),
			array(
				'circuitOverseerName' => 'Visiting Overseer',
				'serviceTalkTitle'     => 'Remain Spiritually Awake',
				'closingSongNumber'    => null,
			)
		);
		self::assertSame(
			array( 'chairman', 'middle-song', 'living-discussion', 'concluding', 'cbs', 'closing-song', 'closing-prayer' ),
			array_column( Schedule_Export::canonical_part_order( $parts ), 'id' )
		);

		$document = array(
			'congregation' => 'Sample Congregation',
			'month'        => 9,
			'year'         => 2026,
			'weeks'        => array(
				array(
					'id'             => 'october-1',
					'weekDate'       => 'OCTOBER 1',
					'bibleReading'   => 'PROVERBS 1-2',
					'month'          => 10,
					'year'           => 2026,
					'scheduleMonth'  => 9,
					'scheduleYear'   => 2026,
					'parts'          => $parts,
					'noMeetingLabel' => null,
				),
			),
		);

		$renderers = array(
			'HTML' => new ReflectionMethod( Schedule_Export::class, 'html' ),
			'PDF'  => new ReflectionMethod( Schedule_Export::class, 'pdf_html' ),
			'Word' => new ReflectionMethod( Schedule_Export::class, 'docx_week_table' ),
		);
		foreach ( $renderers as $format => $renderer ) {
			$output = 'Word' === $format
				? $renderer->invoke( null, $document['weeks'][0], $document['congregation'] )
				: $renderer->invoke( null, $document );
			self::assertIsString( $output );
			$visible = strtoupper( html_entity_decode( strip_tags( $output ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
			self::assertStringNotContainsString( 'CONGREGATION BIBLE STUDY', $visible, $format );
			self::assertStringContainsString( 'REMAIN SPIRITUALLY AWAKE', $visible, $format );
			self::assertStringContainsString( 'CIRCUIT OVERSEER', $visible, $format );
			self::assertStringContainsString( 'VISITING OVERSEER', $visible, $format );
			self::assertStringContainsString( 'SONG TBD AND PRAYER', $visible, $format );
			self::assertLessThan( strpos( $visible, 'REMAIN SPIRITUALLY AWAKE' ), strpos( $visible, 'CONCLUDING COMMENTS' ), $format );
			self::assertLessThan( strpos( $visible, 'SONG TBD AND PRAYER' ), strpos( $visible, 'REMAIN SPIRITUALLY AWAKE' ), $format );
		}

		$times = ( new ReflectionMethod( Schedule_Export::class, 'start_times' ) )->invoke( null, $parts );
		self::assertSame( '19:00', $times['middle-song'] );
		self::assertSame( '19:04', $times['living-discussion'] );
		self::assertSame( '19:19', $times['concluding'] );
		self::assertSame( '19:22', $times['cbs'] );
		self::assertSame( '19:52', $times['closing-song'] );
		self::assertSame( '19:57', $times['closing-prayer'] );
	}

	/** @return list<array<string,mixed>> */
	private function stored_parts(): array {
		$male = static fn( string $first, string $last ): array => array(
			'firstName' => $first,
			'lastName'  => $last,
			'gender'    => 'M',
		);
		$part = static function (
			string $id,
			int $number,
			string $title,
			?int $duration,
			string $type,
			array $assignments = array()
		): array {
			return array(
				'id'                  => $id,
				'section'             => 'living',
				'partNumber'          => $number,
				'title'               => $title,
				'duration'            => $duration,
				'partType'             => $type,
				'requiresAssistant'    => false,
				'songNumber'           => null,
				'delegated'            => false,
				'startTimeOverride'    => null,
				'isPlaceholder'        => false,
				'assignments'          => $assignments,
			);
		};

		return array(
			array_replace(
				$part( 'chairman', 0, 'Chairman', null, 'chairman', array( 'chairman' => $male( 'Local', 'Chairman' ) ) ),
				array( 'section' => 'treasures' )
			),
			$part( 'living-discussion', 11, 'Local Needs', 15, 'discussion', array( 'speaker' => $male( 'Local', 'Speaker' ) ) ),
			array_replace(
				$part(
					'cbs',
					12,
					'Congregation Bible Study',
					30,
					'cbs',
					array(
						'conductor' => $male( 'Stored', 'Conductor' ),
						'reader'    => $male( 'Stored', 'Reader' ),
					)
				),
				array( 'startTimeOverride' => '19:19' )
			),
			$part( 'middle-song', 13, 'Song 90', null, 'song' ),
			array_replace(
				$part( 'concluding', 14, 'Concluding Comments', 3, 'concludingComments' ),
				array( 'startTimeOverride' => '19:49' )
			),
			$part( 'closing-song', 15, 'Song 56 and Prayer', null, 'song' ),
			$part( 'closing-prayer', 16, 'Closing Prayer', null, 'prayer', array( 'prayer' => $male( 'Local', 'Prayer' ) ) ),
		);
	}
}
