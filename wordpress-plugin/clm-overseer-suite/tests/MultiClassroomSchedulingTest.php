<?php
declare(strict_types=1);

use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Schedule_Export;
use PHPUnit\Framework\TestCase;

final class MultiClassroomSchedulingTest extends TestCase {
	public function test_classroom_helpers_slots_and_counselor_rotation_settings(): void {
		self::assertSame( array( 'main' ), Schedule::active_classrooms( 1 ) );
		self::assertSame( array( 'main', 'aux_1' ), Schedule::active_classrooms( 2 ) );
		self::assertSame( array( 'main', 'aux_1', 'aux_2' ), Schedule::active_classrooms( 3 ) );
		self::assertSame( array( 'main' ), Schedule::active_classrooms( 0 ) );
		self::assertSame( array( 'main', 'aux_1', 'aux_2' ), Schedule::active_classrooms( 9 ) );

		self::assertSame( 'Main hall', Schedule::classroom_label( 'main' ) );
		self::assertSame( 'Auxiliary classroom 1', Schedule::classroom_label( 'aux_1' ) );
		self::assertSame( 'Auxiliary classroom 2', Schedule::classroom_label( 'aux_2' ) );
		self::assertSame( 'Main hall', Schedule::classroom_label( 'unknown' ) );

		$bible_reading = array(
			'part_type'          => 'bibleReading',
			'section'            => 'treasures',
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$conversation  = array(
			'part_type'          => 'conversation',
			'section'            => 'ministry',
			'requires_assistant' => 1,
			'delegated'          => 0,
		);
		$ministry_talk = array(
			'part_type'          => 'talk',
			'section'            => 'ministry',
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$living_talk   = array(
			'part_type'          => 'talk',
			'section'            => 'living',
			'requires_assistant' => 0,
			'delegated'          => 0,
		);
		$chairman_part = array(
			'part_type'          => 'chairman',
			'section'            => 'treasures',
			'requires_assistant' => 0,
			'delegated'          => 0,
		);

		self::assertTrue( Schedule::is_student_classroom_part( $bible_reading ) );
		self::assertTrue( Schedule::is_student_classroom_part( $conversation ) );
		self::assertTrue( Schedule::is_student_classroom_part( $ministry_talk ) );
		self::assertFalse( Schedule::is_student_classroom_part( $living_talk ) );
		self::assertFalse( Schedule::is_student_classroom_part( $chairman_part ) );

		// Single hall: 1 student slot for Bible Reading, 2 slots (student + assistant) for Conversation, 1 chairman slot.
		self::assertSame(
			array( array( 'classroom' => 'main', 'role' => 'student' ) ),
			Schedule::slots_for_part( $bible_reading, 1 )
		);
		self::assertSame(
			array(
				array( 'classroom' => 'main', 'role' => 'student' ),
				array( 'classroom' => 'main', 'role' => 'assistant' ),
			),
			Schedule::slots_for_part( $conversation, 1 )
		);
		self::assertSame(
			array( array( 'classroom' => 'main', 'role' => 'chairman' ) ),
			Schedule::slots_for_part( $chairman_part, 1 )
		);

		// Two classrooms: chairman gets aux_1 counselor slot, student parts expand across main + aux_1.
		self::assertSame(
			array(
				array( 'classroom' => 'main', 'role' => 'chairman' ),
				array( 'classroom' => 'aux_1', 'role' => 'counselor' ),
			),
			Schedule::slots_for_part( $chairman_part, 2 )
		);
		self::assertSame(
			array(
				array( 'classroom' => 'main', 'role' => 'student' ),
				array( 'classroom' => 'aux_1', 'role' => 'student' ),
			),
			Schedule::slots_for_part( $bible_reading, 2 )
		);
		self::assertSame(
			array(
				array( 'classroom' => 'main', 'role' => 'student' ),
				array( 'classroom' => 'main', 'role' => 'assistant' ),
				array( 'classroom' => 'aux_1', 'role' => 'student' ),
				array( 'classroom' => 'aux_1', 'role' => 'assistant' ),
			),
			Schedule::slots_for_part( $conversation, 2 )
		);

		// Three classrooms: chairman gets aux_1 + aux_2 counselor slots, living talk stays main-only.
		self::assertSame(
			array(
				array( 'classroom' => 'main', 'role' => 'chairman' ),
				array( 'classroom' => 'aux_1', 'role' => 'counselor' ),
				array( 'classroom' => 'aux_2', 'role' => 'counselor' ),
			),
			Schedule::slots_for_part( $chairman_part, 3 )
		);
		self::assertSame(
			array( array( 'classroom' => 'main', 'role' => 'speaker' ) ),
			Schedule::slots_for_part( $living_talk, 3 )
		);

		// Settings supports counselor part type and normalizes counselor rotation order arrays.
		$part_types = ( new ReflectionClass( Settings::class ) )->getConstant( 'PART_TYPES' );
		self::assertIsArray( $part_types );
		self::assertContains( 'counselor', $part_types );
		$order_method = new ReflectionMethod( Settings::class, 'assignment_order_value_for_rules' );
		$order        = $order_method->invoke( null, json_encode( array( 'p-1', 'p-2' ) ) );
		self::assertSame( array( 'p-1', 'p-2' ), $order );
	}

	public function test_hard_conflict_blocking_for_parallel_classrooms_and_counselor_roles(): void {
		$prohibited = new ReflectionMethod( Schedule::class, 'prohibited_same_week_conflict' );

		$bible_reading = array( 'part_type' => 'bibleReading', 'section' => 'treasures' );
		$conversation  = array( 'part_type' => 'conversation', 'section' => 'ministry' );
		$chairman_part = array( 'part_type' => 'chairman', 'section' => 'treasures' );
		$treasures     = array( 'part_type' => 'talk', 'section' => 'treasures' );
		$cbs           = array( 'part_type' => 'cbs', 'section' => 'living' );
		$prayer        = array( 'part_type' => 'prayer', 'section' => 'treasures' );
		$student_talk  = array( 'part_type' => 'talk', 'section' => 'ministry' );

		// Two duties during the student parts in parallel rooms are hard-blocked,
		// because the rooms meet at the same time: student parts (a ministry talk
		// has a speaker, not a student), the counselor of a room, and the chairman
		// in the main hall. In one room they stay the ordinary same-week conflict
		// that an overseer may review and accept.
		foreach (
			array(
				array( $bible_reading, 'student', 'student', 'conversation', 'ministry' ),
				array( $conversation, 'assistant', 'student', 'bibleReading', 'treasures' ),
				array( $conversation, 'student', 'assistant', 'conversation', 'ministry' ),
				array( $student_talk, 'speaker', 'speaker', 'talk', 'ministry' ),
				array( $student_talk, 'speaker', 'student', 'bibleReading', 'treasures' ),
				array( $conversation, 'assistant', 'speaker', 'talk', 'ministry' ),
				array( $student_talk, 'speaker', 'counselor', 'chairman', 'treasures' ),
				array( $bible_reading, 'student', 'counselor', 'chairman', 'treasures' ),
				array( $chairman_part, 'counselor', 'assistant', 'conversation', 'ministry' ),
				array( $chairman_part, 'counselor', 'speaker', 'talk', 'ministry' ),
				array( $student_talk, 'speaker', 'chairman', 'chairman', 'treasures' ),
				array( $chairman_part, 'chairman', 'student', 'bibleReading', 'treasures' ),
			) as list( $part, $role, $duty_role, $duty_type, $duty_section )
		) {
			foreach ( Schedule::CLASSROOMS as $proposed_room ) {
				foreach ( Schedule::CLASSROOMS as $duty_room ) {
					self::assertSame(
						$proposed_room !== $duty_room,
						$prohibited->invoke(
							null,
							$part,
							$role,
							array(
								array(
									'role'      => $duty_role,
									'partType'  => $duty_type,
									'section'   => $duty_section,
									'classroom' => $duty_room,
								),
							),
							$proposed_room
						),
						"$role in $proposed_room next to $duty_role in $duty_room"
					);
				}
			}
		}

		// Everyone is in the main hall for the other parts, so those stay the ordinary conflict.
		foreach (
			array(
				array( $treasures, 'speaker' ),
				array( array( 'part_type' => 'whatWouldYouSay', 'section' => 'ministry' ), 'speaker' ),
				array( $cbs, 'reader' ),
			) as list( $part, $role )
		) {
			self::assertFalse(
				$prohibited->invoke(
					null,
					$part,
					$role,
					array(
						array(
							'role'      => 'speaker',
							'partType'  => 'talk',
							'section'   => 'ministry',
							'classroom' => 'aux_1',
						),
					),
					'main'
				),
				$part['part_type']
			);
		}

		// One person can't be counselor and chairman, or counselor of two classrooms.
		$gems       = array( 'part_type' => 'gems', 'section' => 'treasures' );
		$discussion = array( 'part_type' => 'discussion', 'section' => 'living' );
		foreach (
			array(
				array( 'counselor', 'aux_1', 'chairman', 'main' ),
				array( 'chairman', 'main', 'counselor', 'aux_1' ),
				array( 'counselor', 'aux_1', 'counselor', 'aux_2' ),
				array( 'counselor', 'aux_1', 'counselor', 'aux_1' ),
			) as list( $role, $room, $duty_role, $duty_room )
		) {
			self::assertTrue(
				$prohibited->invoke(
					null,
					$chairman_part,
					$role,
					array(
						array(
							'role'      => $duty_role,
							'partType'  => 'chairman',
							'section'   => 'treasures',
							'classroom' => $duty_room,
						),
					),
					$room
				),
				"$role next to $duty_role"
			);
		}

		// The parts before and after the student parts are in the main hall for the
		// counselor too, so they stay the ordinary conflict, as for the chairman.
		foreach (
			array(
				array( $treasures, 'speaker' ),
				array( $gems, 'speaker' ),
				array( array( 'part_type' => 'talk', 'section' => 'living' ), 'speaker' ),
				array( $discussion, 'speaker' ),
				array( $cbs, 'conductor' ),
				array( $cbs, 'reader' ),
			) as list( $part, $role )
		) {
			foreach ( array( 'counselor' => 'aux_1', 'chairman' => 'main' ) as $post => $room ) {
				$post_duty = array(
					'role'      => $post,
					'partType'  => 'chairman',
					'section'   => 'treasures',
					'classroom' => $room,
				);
				$part_duty = array(
					'role'      => $role,
					'partType'  => $part['part_type'],
					'section'   => $part['section'],
					'classroom' => 'main',
				);
				self::assertFalse( $prohibited->invoke( null, $part, $role, array( $post_duty ), 'main' ), "{$part['part_type']} $role for the $post" );
				self::assertFalse( $prohibited->invoke( null, $chairman_part, $post, array( $part_duty ), $room ), "$post for the {$part['part_type']} $role" );
			}
		}

		// Prayer + student is not hard-blocked (handled as soft same-week conflict instead).
		self::assertFalse(
			$prohibited->invoke(
				null,
				$prayer,
				'prayer',
				array( array( 'role' => 'student', 'partType' => 'bibleReading', 'section' => 'treasures' ) )
			)
		);
	}

	public function test_revision_state_hashes_preserve_format_3_and_version_classroom_in_format_4(): void {
		$month_hashes = new ReflectionMethod( Schedule::class, 'month_state_hashes' );
		$weeks        = array(
			array(
				'id'                 => 'week-1',
				'week_date'          => 'JUNE 1-7',
				'bible_reading'      => 'ISAIAH 1-2',
				'meeting_date'       => '2026-06-04',
				'is_circuit_visit'   => 0,
				'is_cancelled'       => 0,
				'cancellation_label' => null,
				'start_time'         => '19:00',
			),
		);
		$parts        = array(
			array(
				'id'                  => 'part-br',
				'meeting_week_id'     => 'week-1',
				'section'             => 'treasures',
				'part_number'         => 3,
				'title'               => 'Bible Reading',
				'duration'            => 4,
				'part_type'           => 'bibleReading',
				'requires_assistant'  => 0,
				'delegated'           => 0,
				'song_number'         => null,
				'start_time_override' => null,
			),
		);
		$main_only    = array(
			array(
				'id'                          => 'asgn-1',
				'meeting_part_id'             => 'part-br',
				'participant_id'              => 'p-1',
				'group_id'                    => 1,
				'classroom'                   => 'main',
				'role'                        => 'student',
				'same_week_conflict_override' => 0,
			),
		);
		$aux_room     = array(
			array(
				'id'                          => 'asgn-1',
				'meeting_part_id'             => 'part-br',
				'participant_id'              => 'p-1',
				'group_id'                    => 1,
				'classroom'                   => 'aux_1',
				'role'                        => 'student',
				'same_week_conflict_override' => 0,
			),
		);

		// Format 3 (include_classroom = false) hashes ignore classroom for backward-compatible verification.
		$f3_main = $month_hashes->invoke( null, $weeks, $parts, $main_only, true, true, false );
		$f3_aux  = $month_hashes->invoke( null, $weeks, $parts, $aux_room, true, true, false );
		self::assertSame( $f3_main['stateToken'], $f3_aux['stateToken'] );

		// Format 4 (include_classroom = true) versions classroom so moving a slot between rooms changes the hash.
		$f4_main = $month_hashes->invoke( null, $weeks, $parts, $main_only, true, true, true );
		$f4_aux  = $month_hashes->invoke( null, $weeks, $parts, $aux_room, true, true, true );
		self::assertNotSame( $f4_main['stateToken'], $f4_aux['stateToken'] );
	}

	public function test_s140_html_pdf_docx_and_s89_slips_for_one_two_and_three_classrooms(): void {
		$html_method        = new ReflectionMethod( Schedule_Export::class, 'html' );
		$pdf_method         = new ReflectionMethod( Schedule_Export::class, 'pdf' );
		$docx_method        = new ReflectionMethod( Schedule_Export::class, 'docx' );
		$slips_method       = new ReflectionMethod( Schedule_Export::class, 'student_slips' );
		$slips_html_method  = new ReflectionMethod( Schedule_Export::class, 'slips_pdf_html' );
		$docx_widths_method = new ReflectionMethod( Schedule_Export::class, 'docx_column_widths' );

		// 1 Classroom: zero regression (no auxiliary headers, single-hall S-89 slip).
		$doc_1  = $this->sampleDocument( 1 );
		$html_1 = (string) $html_method->invoke( null, $doc_1 );
		self::assertStringNotContainsString( 'Aux. Class 1', $html_1 );
		self::assertStringNotContainsString( 'AUXILIARY CLASSROOM COUNSELOR', $html_1 );
		self::assertStringContainsString( 'Br. Daniel Main', $html_1 );

		$slips_1 = $slips_method->invoke( null, $doc_1 );
		self::assertCount( 2, $slips_1 );
		self::assertSame( 'main', $slips_1[0]['classroom'] );
		self::assertSame( 1, $slips_1[0]['classroomCount'] );

		// 2 Classrooms: Main Hall + Aux. Class 1 + Counselor 1 + side-by-side student columns.
		$doc_2  = $this->sampleDocument( 2 );
		$html_2 = (string) $html_method->invoke( null, $doc_2 );
		self::assertStringContainsString( 'Aux. Class 1', $html_2 );
		self::assertStringContainsString( 'Main Hall', $html_2 );
		self::assertStringContainsString( 'AUXILIARY CLASSROOM COUNSELOR: Br. Counselor One', $html_2 );
		self::assertStringContainsString( 'Br. Daniel Main', $html_2 );
		self::assertStringContainsString( 'Br. David AuxOne', $html_2 );
		self::assertStringContainsString( 'Sis Sarah Main / Sis Ruth Main', $html_2 );
		self::assertStringContainsString( 'Sis Esther AuxOne / Sis Naomi AuxOne', $html_2 );

		$slips_2      = $slips_method->invoke( null, $doc_2 );
		self::assertCount( 4, $slips_2 );
		$slips_html_2 = (string) $slips_html_method->invoke( null, $slips_2 );
		self::assertStringContainsString( 'To be given in:', $slips_html_2 );
		self::assertStringContainsString( 'Auxiliary classroom 1', $slips_html_2 );
		self::assertStringContainsString( 'Br. David AuxOne', $slips_html_2 );

		// 3 Classrooms: Main Hall + Aux 1 + Aux 2 + both counselors + valid PDF & DOCX within A4 margins.
		$doc_3  = $this->sampleDocument( 3 );
		$html_3 = (string) $html_method->invoke( null, $doc_3 );
		self::assertStringContainsString( 'Aux. Class 1', $html_3 );
		self::assertStringContainsString( 'Aux. Class 2', $html_3 );
		self::assertStringContainsString( 'AUX. CLASSROOM 1 COUNSELOR: Br. Counselor One', $html_3 );
		self::assertStringContainsString( 'AUX. CLASSROOM 2 COUNSELOR: Br. Counselor Two', $html_3 );
		self::assertStringContainsString( 'Br. Samuel AuxTwo', $html_3 );

		$pdf_3 = (string) $pdf_method->invoke( null, $doc_3 );
		self::assertStringStartsWith( '%PDF-', $pdf_3 );

		$docx_3 = (string) $docx_method->invoke( null, $doc_3 );
		self::assertStringStartsWith( 'PK', $docx_3 );
		$widths_3 = $docx_widths_method->invoke( null, 3 );
		self::assertCount( 5, $widths_3['cols'] );
		self::assertSame( 11088, array_sum( $widths_3['cols'] ) );

		$slips_3 = $slips_method->invoke( null, $doc_3 );
		self::assertCount( 6, $slips_3 );
		$slips_html_3 = (string) $slips_html_method->invoke( null, $slips_3 );
		self::assertStringContainsString( 'Auxiliary classroom 2', $slips_html_3 );
		self::assertStringContainsString( 'Br. Samuel AuxTwo', $slips_html_3 );
	}

	/**
	 * The 10-minute talk, Spiritual Gems and an elder's ministry part are given to
	 * everyone in the main hall. The classroom headings start above the first
	 * student part, and below them such a speaker stands under "Main Hall".
	 */
	public function test_s140_never_prints_a_whole_congregation_speaker_under_an_auxiliary_classroom(): void {
		foreach ( array( 2, 3 ) as $classroom_count ) {
			$document = $this->sampleDocument( $classroom_count );
			$rooms    = static fn( string ...$cells ): array => array_slice( $cells, 0, $classroom_count );
			$expected = array(
				array( 'Safeguard Your Heart', 'Paul Talk' ),
				array( 'Spiritual Gems', 'John Gems' ),
				array( '', ...$rooms( 'MAIN HALL', 'AUX. CLASS 1', 'AUX. CLASS 2' ) ),
				array( 'Bible Reading', ...$rooms( 'Daniel Main', 'David AuxOne', 'Samuel AuxTwo' ) ),
				array( '', ...$rooms( 'MAIN HALL', 'AUX. CLASS 1', 'AUX. CLASS 2' ) ),
				array( 'Starting a Conversation', ...$rooms( 'Sarah Main / Ruth Main', 'Esther AuxOne / Naomi AuxOne', 'Hannah AuxTwo / Lydia AuxTwo' ) ),
				array( 'What Would You Say?', ...$rooms( 'Mark Elder', '', '' ) ),
				array( 'Congregation Bible Study', 'Elder Conduct / Brother Read (Reader)' ),
			);
			foreach (
				array(
					'html'            => array( "//div[@class='part' or @class='classroom-header']", ".//*[@class='part-title']", ".//*[@class='part-name' or @class='classroom-cell']" ),
					'pdf_html'        => array( "//tr[@class='part' or @class='classroom-subheader']", './td[2]', './td[position()>2]' ),
					// Rows of one cell are the week header, the section names and the note.
					'docx_week_table' => array( '//tr[count(tc)>1]', './tc[2]', './tc[position()>2]' ),
				) as $method => list( $rows, $title, $names )
			) {
				$render = new ReflectionMethod( Schedule_Export::class, $method );
				$markup = 'docx_week_table' === $method
					? str_replace( array( '<w:', '</w:' ), array( '<', '</' ), (string) $render->invoke( null, $document['weeks'][0], $document['congregation'], $classroom_count ) )
					: (string) $render->invoke( null, $document );
				$dom    = new DOMDocument();
				$dom->loadHTML( '<?xml encoding="UTF-8">' . $markup, LIBXML_NOERROR | LIBXML_NOWARNING );
				$xpath = new DOMXPath( $dom );
				$found = array();
				foreach ( $xpath->query( $rows ) as $row ) {
					$cells = array();
					foreach ( $xpath->query( $names, $row ) as $cell ) {
						$cells[] = (string) preg_replace( '/\b(?:Br\.|Sis) /', '', $cell->textContent );
					}
					$label   = (string) preg_replace( '/[\s\x{00A0}]*(?:\(\d+[\s\x{00A0}]min\.\))?$/u', '', $xpath->query( $title, $row )->item( 0 )->textContent );
					$found[] = array( $label, ...( '' === $label ? array_map( 'strtoupper', $cells ) : $cells ) );
				}
				self::assertSame( $expected, $found, "$method with $classroom_count classrooms" );
			}
		}
	}

	public function test_installer_schema_manifest_includes_classroom_and_approved_counselor(): void {
		self::assertSame( '1.0.95', Installer::SCHEMA_VERSION );
		$statements_method = new ReflectionMethod( Installer::class, 'schema_statements' );
		$manifest_method   = new ReflectionMethod( Installer::class, 'schema_manifest_from_statements' );
		$manifest          = $manifest_method->invoke( null, $statements_method->invoke( null, 'wp_', 'DEFAULT CHARACTER SET utf8mb4' ) );

		self::assertContains( 'is_approved_counselor', $manifest['wp_clm_participants']['columns'] );
		self::assertContains( 'classroom', $manifest['wp_clm_assignments']['columns'] );
		self::assertSame(
			array( 'unique' => true, 'columns' => array( 'meeting_part_id', 'classroom', 'role' ) ),
			$manifest['wp_clm_assignments']['indexes']['uniq_part_role']
		);
		self::assertContains( 'classroom', $manifest['wp_clm_schedule_revision_assignments']['columns'] );
		self::assertSame(
			array( 'unique' => true, 'columns' => array( 'revision_id', 'meeting_part_id', 'classroom', 'role' ) ),
			$manifest['wp_clm_schedule_revision_assignments']['indexes']['uniq_revision_slot']
		);
	}

	/**
	 * Build a synthetic schedule document for export tests.
	 *
	 * @param int $classroom_count Active classroom count (1..3).
	 * @return array<string,mixed>
	 */
	private function sampleDocument( int $classroom_count ): array {
		$person = static function ( string $gender, string $first, string $last ): array {
			return array(
				'gender'    => $gender,
				'firstName' => $first,
				'lastName'  => $last,
			);
		};

		$chairman_by_room = array(
			'main' => array( 'chairman' => $person( 'M', 'Peter', 'Chairman' ) ),
		);
		if ( $classroom_count >= 2 ) {
			$chairman_by_room['aux_1'] = array( 'counselor' => $person( 'M', 'Counselor', 'One' ) );
		}
		if ( $classroom_count >= 3 ) {
			$chairman_by_room['aux_2'] = array( 'counselor' => $person( 'M', 'Counselor', 'Two' ) );
		}

		$reading_by_room = array(
			'main' => array( 'student' => $person( 'M', 'Daniel', 'Main' ) ),
		);
		$demo_by_room    = array(
			'main' => array(
				'student'   => $person( 'F', 'Sarah', 'Main' ),
				'assistant' => $person( 'F', 'Ruth', 'Main' ),
			),
		);
		if ( $classroom_count >= 2 ) {
			$reading_by_room['aux_1'] = array( 'student' => $person( 'M', 'David', 'AuxOne' ) );
			$demo_by_room['aux_1']    = array(
				'student'   => $person( 'F', 'Esther', 'AuxOne' ),
				'assistant' => $person( 'F', 'Naomi', 'AuxOne' ),
			);
		}
		if ( $classroom_count >= 3 ) {
			$reading_by_room['aux_2'] = array( 'student' => $person( 'M', 'Samuel', 'AuxTwo' ) );
			$demo_by_room['aux_2']    = array(
				'student'   => $person( 'F', 'Hannah', 'AuxTwo' ),
				'assistant' => $person( 'F', 'Lydia', 'AuxTwo' ),
			);
		}

		$whole_congregation_part = static function ( string $id, string $section, int $number, string $title, string $type, array $speaker ): array {
			return array(
				'id'                     => $id,
				'section'                => $section,
				'partNumber'             => $number,
				'title'                  => $title,
				'duration'               => 10,
				'partType'               => $type,
				'requiresAssistant'      => false,
				'delegated'              => false,
				'songNumber'             => null,
				'startTimeOverride'      => null,
				'externalSpeaker'        => null,
				'assignments'            => array( 'speaker' => $speaker ),
				'assignmentsByClassroom' => array( 'main' => array( 'speaker' => $speaker ) ),
			);
		};

		return array(
			'congregation'   => 'Riverside Congregation',
			'month'          => 6,
			'year'           => 2026,
			'classroomCount' => $classroom_count,
			'weeks'          => array(
				array(
					'id'             => 'week-1',
					'weekDate'       => 'JUNE 1-7',
					'bibleReading'   => 'ISAIAH 1-2',
					'meetingDate'    => '2026-06-04',
					'startTime'      => '19:00',
					'noMeetingLabel' => null,
					'isCircuitVisit' => false,
					'parts'          => array(
						array(
							'id'                     => 'part-ch',
							'section'                => 'treasures',
							'partNumber'             => 0,
							'title'                  => 'Chairman',
							'duration'               => null,
							'partType'               => 'chairman',
							'requiresAssistant'      => false,
							'delegated'              => false,
							'songNumber'             => null,
							'startTimeOverride'      => null,
							'externalSpeaker'        => null,
							'assignments'            => $chairman_by_room['main'],
							'assignmentsByClassroom' => $chairman_by_room,
						),
						$whole_congregation_part( 'part-talk', 'treasures', 1, 'Safeguard Your Heart', 'talk', $person( 'M', 'Paul', 'Talk' ) ),
						$whole_congregation_part( 'part-gems', 'treasures', 2, 'Spiritual Gems', 'gems', $person( 'M', 'John', 'Gems' ) ),
						array(
							'id'                     => 'part-br',
							'section'                => 'treasures',
							'partNumber'             => 3,
							'title'                  => 'Bible Reading',
							'duration'               => 4,
							'partType'               => 'bibleReading',
							'requiresAssistant'      => false,
							'delegated'              => false,
							'songNumber'             => null,
							'startTimeOverride'      => null,
							'externalSpeaker'        => null,
							'assignments'            => $reading_by_room['main'],
							'assignmentsByClassroom' => $reading_by_room,
						),
						array(
							'id'                     => 'part-demo',
							'section'                => 'ministry',
							'partNumber'             => 4,
							'title'                  => 'Starting a Conversation',
							'duration'               => 3,
							'partType'               => 'conversation',
							'requiresAssistant'      => true,
							'delegated'              => false,
							'songNumber'             => null,
							'startTimeOverride'      => null,
							'externalSpeaker'        => null,
							'assignments'            => $demo_by_room['main'],
							'assignmentsByClassroom' => $demo_by_room,
						),
						$whole_congregation_part( 'part-elder', 'ministry', 5, 'What Would You Say?', 'whatWouldYouSay', $person( 'M', 'Mark', 'Elder' ) ),
						array(
							'id'                     => 'part-cbs',
							'section'                => 'living',
							'partNumber'             => 8,
							'title'                  => 'Congregation Bible Study',
							'duration'               => 30,
							'partType'               => 'cbs',
							'requiresAssistant'      => false,
							'delegated'              => false,
							'songNumber'             => null,
							'startTimeOverride'      => null,
							'externalSpeaker'        => null,
							'assignments'            => array(
								'conductor' => $person( 'M', 'Elder', 'Conduct' ),
								'reader'    => $person( 'M', 'Brother', 'Read' ),
							),
							'assignmentsByClassroom' => array(
								'main' => array(
									'conductor' => $person( 'M', 'Elder', 'Conduct' ),
									'reader'    => $person( 'M', 'Brother', 'Read' ),
								),
							),
						),
					),
				),
			),
		);
	}
}
