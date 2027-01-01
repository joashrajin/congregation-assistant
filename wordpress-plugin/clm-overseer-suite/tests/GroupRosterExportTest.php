<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Group_Builder;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Exports;
use CLM\OverseerSuite\Group_Roster_Export;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

final class GroupRosterStreamLockWpdb {
	public string $prefix     = 'wp_';
	public string $dbname     = 'clm_test_db';
	public string $last_error = '';
	public int $insert_id     = 1;
	public bool $lock_held    = false;
	public bool $in_snapshot  = false;
	public bool $fail_audit   = false;
	/** @var list<string> */
	public array $events = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var list<int> */
	public array $group_ids = array();
	/** @var list<array<string,mixed>> */
	public array $groups = array();
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,mixed>|null */
	public ?array $builder_draft_row = null;

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/(?<!%)%[dfis]/',
			static function ( array $match ) use ( $args, &$index ): string {
				$value = $args[ $index++ ] ?? '';
				if ( '%d' === $match[0] ) {
					return (string) (int) $value;
				}
				if ( '%i' === $match[0] ) {
					return (string) $value;
				}
				return "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$query
		);
	}

	public function query( string $query ): int {
		if ( 'START TRANSACTION READ ONLY' === $query ) {
			$this->in_snapshot = true;
			$this->events[]    = 'snapshot.start';
			return 1;
		}
		if ( 'COMMIT' === $query ) {
			$this->in_snapshot = false;
			$this->events[]    = 'snapshot.commit';
			return 1;
		}
		if ( 'ROLLBACK' === $query ) {
			$this->in_snapshot = false;
			$this->events[]    = 'snapshot.rollback';
			return 1;
		}
		return 1;
	}

	public function get_var( string $query ): mixed {
		if ( str_contains( $query, 'DATABASE()' ) ) {
			return $this->dbname;
		}
		if ( str_contains( $query, 'GET_LOCK(' ) ) {
			$this->lock_held = true;
			$this->events[]  = 'lock.acquire';
			return '1';
		}
		if ( str_contains( $query, 'RELEASE_LOCK(' ) ) {
			$this->lock_held = false;
			$this->events[]  = 'lock.release';
			return '1';
		}
		$this->events[] = ( $this->in_snapshot ? 'snapshot' : 'outside' ) . '.read.var';
		return null;
	}

	/** @return list<string> */
	public function get_col( string $query ): array {
		$this->events[] = ( $this->in_snapshot ? 'snapshot' : 'outside' ) . '.read.col';
		if ( str_contains( $query, 'wp_clm_groups' ) || str_contains( $query, 'wp_clm_overseer_groups' ) ) {
			return array_map( 'strval', $this->group_ids );
		}
		return array();
	}

	/** @return array<int,array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		unset( $output );
		$this->events[] = ( $this->in_snapshot ? 'snapshot' : 'outside' ) . '.read.results';
		if ( str_contains( $query, 'wp_clm_groups' ) ) {
			return $this->groups;
		}
		if ( str_contains( $query, 'wp_clm_participants' ) ) {
			return $this->participants;
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, mixed $output = null ): ?array {
		unset( $output );
		$this->events[] = ( $this->in_snapshot ? 'snapshot' : 'outside' ) . '.read.row';
		if ( str_contains( $query, 'wp_clm_group_builder_plans' ) ) {
			return $this->builder_draft_row;
		}
		return null;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		unset( $format );
		$this->events[] = ( $this->in_snapshot ? 'snapshot' : 'outside' ) . '.audit.insert';
		if ( $this->fail_audit ) {
			return false;
		}
		$this->inserts[] = array(
			'table' => $table,
			'data'  => $data,
		);
		return 1;
	}
}

final class GroupRosterExportWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<array<int,array<string,mixed>>> */
	public array $result_sets = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared_calls = array();

	public function prepare( string $query, mixed ...$args ): string {
		$placeholder_count = preg_match_all( '/(?<!%)%[dfis]/', $query );
		if ( false === $placeholder_count || $placeholder_count !== count( $args ) ) {
			throw new LogicException( 'Group roster test query has a placeholder/argument mismatch.' );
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
		$this->queries[] = $query;
		return array_shift( $this->result_sets ) ?? array();
	}
}

final class GroupRosterExportTest extends TestCase {
	private mixed $original_db;
	private mixed $original_profile;
	private bool $had_profile;

	protected function setUp(): void {
		$this->original_db      = $GLOBALS['wpdb'];
		$this->had_profile      = array_key_exists( 'clm_test_congregation_profile', $GLOBALS );
		$this->original_profile = $GLOBALS['clm_test_congregation_profile'] ?? null;
		$GLOBALS['clm_test_congregation_profile'] = array(
			'congregationName' => 'Northbridge',
		);
		Congregation_Profile::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_db;
		if ( $this->had_profile ) {
			$GLOBALS['clm_test_congregation_profile'] = $this->original_profile;
		} else {
			unset( $GLOBALS['clm_test_congregation_profile'] );
		}
		Congregation_Profile::reset();
	}

	public function test_builds_a_bounded_landscape_notice_board_pdf(): void {
		$db = new GroupRosterExportWpdb();
		$db->result_sets = array(
			array(
				$this->group( 1, 'Group <One>', 'elder-one', null ),
				$this->group( 2, 'Group 2', 'servant-overseer', 'servant-two' ),
				$this->group( 3, 'Group 3', null, null ),
				$this->group( 4, 'Group 4', null, null ),
				$this->group( 5, 'Group 5', 'ordinary-five', 'ordinary-five' ),
			),
			array(
				$this->participant( 'elder-one', 1, 'Alex', 'Elder', true, true, false, false ),
				$this->participant( 'servant-overseer', 2, 'Sebastian', 'Mercer', true, false, true, true ),
				$this->participant( 'servant-two', 2, 'Musa', 'Servant', true, false, true, true ),
				$this->participant( 'ubp-three', 3, 'Uma', 'Publisher', true, false, false, false ),
				array_merge( $this->participant( 'unknown-three', 3, 'Una', 'Unknown', true, false, false, true ), array( 'is_baptized' => null ) ),
				$this->participant( 'defensive-four', 4, 'Eli', 'Conflict', true, true, false, false ),
				$this->participant( 'ordinary-five', 5, 'Owen', 'Ordinary', true, false, false, true ),
				$this->participant( 'inactive', 1, 'Hidden', 'Inactive', false, false, false, false ),
				$this->participant( 'future', 2, 'Hidden', 'Future', true, false, false, true, '2026-10-01' ),
				$this->participant( 'departed', 3, 'Hidden', 'Departed', true, false, false, true, null, '2026-08-31' ),
			),
		);
		$GLOBALS['wpdb'] = $db;

		$export = Group_Roster_Export::build( '2026-09-01', array( 1, 2, 3, 4, 5 ) );

		self::assertSame( 'application/pdf', $export['mime'] );
		self::assertSame( 'clm-field-service-groups-2026-09-01.pdf', $export['filename'] );
		self::assertSame( 7, $export['count'] );
		self::assertStringStartsWith( '%PDF-', $export['bytes'] );
		self::assertStringContainsString( '%%EOF', $export['bytes'] );
		self::assertStringContainsString( '/MediaBox [0.000 0.000 841.890 595.280]', $export['bytes'] );

		$pdf = ( new Parser() )->parseContent( $export['bytes'] );
		self::assertCount( 1, $pdf->getPages() );
		$footer_positions = array_values(
			array_filter(
				$pdf->getPages()[0]->getDataTm(),
				static fn( array $item ): bool => isset( $item[0][4], $item[1] )
					&& 'Confidential: Elders Only' === $item[1]
			)
		);
		self::assertCount( 1, $footer_positions );
		self::assertEqualsWithDelta( 15 * 72 / 25.4, (float) $footer_positions[0][0][4], 0.02 );
		$text = preg_replace( '/\s+/', ' ', $pdf->getText() );
		self::assertIsString( $text );
		self::assertStringContainsString( 'NORTHBRIDGE CONGREGATION', $text );
		self::assertStringContainsString( 'FIELD SERVICE GROUPS: SEPTEMBER 2026', $text );
		self::assertStringContainsString( 'NOTICE BOARD', $text );
		self::assertStringContainsString( 'OVERSEER: ELDER ALEX', $text );
		self::assertStringContainsString( 'OVERSEER: MERCER SEBASTIAN', $text );
		self::assertStringContainsString( 'ASSISTANT: SERVANT MUSA', $text );
		self::assertStringContainsString( 'ELDER ALEX (ELDER)', $text );
		self::assertStringContainsString( 'MERCER SEBASTIAN (MS)', $text );
		self::assertStringContainsString( 'SERVANT MUSA (MS)', $text );
		self::assertStringContainsString( 'PUBLISHER UMA (UBP)', $text );
		self::assertStringContainsString( 'UNKNOWN UNA', $text );
		self::assertStringNotContainsString( 'UNKNOWN UNA (UBP)', $text );
		self::assertStringContainsString( 'CONFLICT ELI (ELDER)', $text );
		self::assertStringContainsString( 'ORDINARY OWEN', $text );
		self::assertStringNotContainsString( 'OVERSEER: ORDINARY OWEN', $text );
		self::assertStringNotContainsString( 'ASSISTANT: ORDINARY OWEN', $text );
		self::assertStringNotContainsString( 'INACTIVE', $text );
		self::assertStringNotContainsString( 'FUTURE', $text );
		self::assertStringNotContainsString( 'DEPARTED', $text );
		self::assertStringContainsString( 'Confidential: Elders Only', $text );
		self::assertStringContainsString( 'Effective: 1 September 2026', $text );

		self::assertCount( 2, $db->prepared_calls );
		self::assertStringContainsString( 'assistant_participant_id', $db->prepared_calls[0]['query'] );
		self::assertStringContainsString( 'merged_into_group_id IS NULL', $db->prepared_calls[0]['query'] );
		self::assertSame( Group_Roster_Export::MAX_GROUPS + 1, $db->prepared_calls[0]['args'][1] );
		self::assertStringContainsString( 'is_baptized', $db->prepared_calls[1]['query'] );
		self::assertSame( Group_Roster_Export::MAX_PARTICIPANTS + 1, $db->prepared_calls[1]['args'][6] );
	}

	public function test_export_heading_adds_congregation_once(): void {
		$heading = new ReflectionMethod( Group_Roster_Export::class, 'congregation_name' );
		$cases   = array(
			'Northbridge'                                 => 'NORTHBRIDGE CONGREGATION',
			'Northbridge Congregation'                    => 'NORTHBRIDGE CONGREGATION',
			"Example Congregation of Jehovah's Witnesses" => "EXAMPLE CONGREGATION OF JEHOVAH'S WITNESSES",
		);

		foreach ( $cases as $configured => $expected ) {
			$GLOBALS['clm_test_congregation_profile'] = array( 'congregationName' => $configured );
			Congregation_Profile::reset();
			self::assertSame( $expected, $heading->invoke( null ) );
		}
	}

	public function test_builds_a_distinct_elders_copy_with_inactive_current_members(): void {
		$db = new GroupRosterExportWpdb();
		$db->result_sets = array(
			array(
				$this->group( 1, 'Group 1', 'inactive-elder', null ),
				$this->group( 2, 'Group 2', 'active-servant', null ),
			),
			array(
				$this->participant( 'active', 1, 'Alice', 'Current', true, false, false, true ),
				$this->participant( 'inactive-elder', 1, 'Ian', 'Paused', false, true, false, true ),
				$this->participant( 'inactive-ubp', 2, 'Uma', 'Paused', false, false, false, false, null, '2026-09-01' ),
				$this->participant( 'active-servant', 2, 'Musa', 'Servant', true, false, true, true ),
				$this->participant( 'departed', 2, 'Diana', 'Departed', false, false, false, true, null, '2026-08-31' ),
				$this->participant( 'future', 2, 'Freya', 'Future', false, false, false, true, '2026-09-02' ),
			),
		);
		$GLOBALS['wpdb'] = $db;

		$export = Group_Roster_Export::build_for_elders( '2026-09-01', array( 1, 2 ) );

		self::assertSame( 'clm-field-service-groups-elders-2026-09-01.pdf', $export['filename'] );
		self::assertSame( 4, $export['count'] );
		self::assertStringContainsString( '/MediaBox [0.000 0.000 841.890 595.280]', $export['bytes'] );
		$pdf = ( new Parser() )->parseContent( $export['bytes'] );
		self::assertCount( 1, $pdf->getPages() );
		$text = preg_replace( '/\s+/', ' ', $pdf->getText() );
		self::assertIsString( $text );
		self::assertStringContainsString( "ELDERS' COPY - INCLUDES INACTIVE PARTICIPANTS", $text );
		self::assertStringNotContainsString( 'NOTICE BOARD', $text );
		self::assertStringContainsString( 'CURRENT ALICE', $text );
		self::assertStringContainsString( 'PAUSED IAN (ELDER) (INACTIVE)', $text );
		self::assertStringContainsString( 'PAUSED UMA (UBP) (INACTIVE)', $text );
		self::assertStringContainsString( 'OVERSEER: SERVANT MUSA', $text );
		self::assertStringContainsString( 'SERVANT MUSA (MS)', $text );
		self::assertStringNotContainsString( 'OVERSEER: PAUSED IAN', $text );
		self::assertStringNotContainsString( 'DEPARTED DIANA', $text );
		self::assertStringNotContainsString( 'FUTURE FREYA', $text );
		self::assertStringContainsString( 'Confidential: Elders Only - includes inactive current members', $text );
	}

	public function test_builds_a_saved_builder_draft_with_planned_leadership_inactive_people_and_unassigned_review_column(): void {
		$plan = array(
			'hasDraft'     => true,
			'hasConflicts' => false,
			'version'      => 7,
			'groups'       => array(
				array(
					'id'                             => 1,
					'label'                          => 'Proposed Group <One>',
					'proposedOverseerParticipantId'  => 'servant-one',
					'proposedAssistantParticipantId' => null,
					'retirementPlanned'              => false,
				),
				array(
					'id'                             => 2,
					'label'                          => 'Retiring Group 2',
					'proposedOverseerParticipantId'  => 'inactive-move',
					'proposedAssistantParticipantId' => null,
					'retirementPlanned'              => true,
				),
			),
			'participants' => array(
				array(
					'id'                   => 'servant-one',
					'groupId'              => 1,
					'proposedGroupId'      => 1,
					'firstName'            => 'Sam',
					'lastName'             => 'Servant',
					'active'               => true,
					'isElder'              => false,
					'isMinisterialServant' => true,
					'isBaptized'           => true,
				),
				array(
					'id'                   => 'inactive-move',
					'groupId'              => 2,
					'proposedGroupId'      => 1,
					'firstName'            => 'Ina',
					'lastName'             => 'Current',
					'active'               => false,
					'isElder'              => false,
					'isMinisterialServant' => false,
					'isBaptized'           => false,
				),
				array(
					'id'                   => 'unassigned',
					'groupId'              => 1,
					'proposedGroupId'      => null,
					'firstName'            => 'Una',
					'lastName'             => 'Placed',
					'active'               => true,
					'isElder'              => false,
					'isMinisterialServant' => false,
					'isBaptized'           => true,
				),
			),
		);

		$export = Group_Roster_Export::build_for_builder_draft( '2026-09-01', $plan );

		self::assertSame( 'application/pdf', $export['mime'] );
		self::assertSame( 'clm-field-service-groups-draft-v7-2026-09-01.pdf', $export['filename'] );
		self::assertSame( 3, $export['count'] );
		$pdf  = ( new Parser() )->parseContent( $export['bytes'] );
		$text = preg_replace( '/\s+/', ' ', $pdf->getText() );
		self::assertIsString( $text );
		self::assertStringContainsString( 'NORTHBRIDGE CONGREGATION', $text );
		self::assertStringContainsString( "ELDERS' WORKING DRAFT VERSION 7 - PROPOSED PLACEMENTS - NOT LIVE", $text );
		self::assertStringContainsString( 'GROUP BUILDER DRAFT VERSION 7 - NOT LIVE', $text );
		self::assertStringNotContainsString( 'NOTICE BOARD', $text );
		self::assertStringNotContainsString( "ELDERS' COPY", $text );
		self::assertStringContainsString( 'PROPOSED GROUP <ONE>', $text );
		self::assertStringNotContainsString( 'RETIRING GROUP 2', $text );
		self::assertStringContainsString( 'OVERSEER: SERVANT SAM', $text );
		self::assertStringContainsString( 'ASSISTANT: NOT ASSIGNED - REVIEW REQUIRED', $text );
		self::assertStringContainsString( 'CURRENT INA (UBP) (INACTIVE)', $text );
		self::assertStringContainsString( 'UNASSIGNED - REVIEW REQUIRED', $text );
		self::assertStringContainsString( 'PLACED UNA', $text );
		self::assertStringContainsString( 'Planned effective: 1 September 2026', $text );
		self::assertStringContainsString( 'includes inactive non-departed participants', $text );
	}

	public function test_builder_draft_refuses_a_participant_left_in_a_retirement_planned_group(): void {
		$plan = array(
			'hasDraft'     => true,
			'hasConflicts' => false,
			'version'      => 3,
			'groups'       => array(
				array( 'id' => 1, 'label' => 'Group 1', 'retirementPlanned' => false ),
				array( 'id' => 2, 'label' => 'Group 2', 'retirementPlanned' => true ),
			),
			'participants' => array(
				array(
					'id'                   => 'stranded',
					'groupId'              => 2,
					'proposedGroupId'      => 2,
					'firstName'            => 'Still',
					'lastName'             => 'Assigned',
					'active'               => true,
					'isElder'              => false,
					'isMinisterialServant' => false,
					'isBaptized'           => true,
				),
			),
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'invalid proposed placement' );
		Group_Roster_Export::build_for_builder_draft( '2026-09-01', $plan );
	}

	public function test_group_collection_change_fails_closed_before_participants_are_read(): void {
		$db = new GroupRosterExportWpdb();
		$db->result_sets = array(
			array( $this->group( 1, 'Group 1', null, null ) ),
		);
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'collection changed' );
		try {
			Group_Roster_Export::build( '2026-09-01', array( 1, 2 ) );
		} finally {
			self::assertCount( 1, $db->queries );
		}
	}

	public function test_roster_rejects_a_group_over_its_member_limit(): void {
		$db = new GroupRosterExportWpdb();
		$participants = array();
		for ( $index = 1; $index <= 101; ++$index ) {
			$participants[] = $this->participant( 'person-' . $index, 1, 'Person', (string) $index, true, false, false, true );
		}
		$db->result_sets = array(
			array( $this->group( 1, 'Group 1', null, null ) ),
			$participants,
		);
		$GLOBALS['wpdb'] = $db;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'member limit' );
		Group_Roster_Export::build( '2026-09-01', array( 1 ) );
	}

	public function test_pdf_source_chunks_more_than_five_groups_and_escapes_values(): void {
		$groups = array();
		for ( $index = 1; $index <= 6; ++$index ) {
			$groups[] = array(
				'id'        => $index,
				'label'     => 1 === $index ? 'GROUP <ONE>' : 'GROUP ' . $index,
				'overseer'  => 1 === $index ? 'LEAD & NAME' : '',
				'assistant' => '',
				'members'   => array( 'EXAMPLE PERSON' ),
			);
		}
		$html = ( new ReflectionMethod( Group_Roster_Export::class, 'pdf_html' ) )->invoke(
			null,
			'EXAMPLE <CONGREGATION>',
			new DateTimeImmutable( '2026-09-01', new DateTimeZone( 'UTC' ) ),
			$groups
		);

		self::assertSame( 2, substr_count( $html, '<section class="sheet' ) );
		self::assertSame( 2, substr_count( $html, '<colgroup><col style="width:3%">' ) );
		self::assertSame( 2, substr_count( $html, '<tr class="column-sizer" aria-hidden="true"><th style="width:3%"></th>' ) );
		self::assertStringContainsString( 'table-layout:fixed', $html );
		self::assertStringContainsString( '.number{width:3%;max-width:3%', $html );
		self::assertStringContainsString( '@page{size:A4 landscape;margin:8mm 15mm}', $html );
		self::assertStringNotContainsString( 'html,body{margin:0', $html );
		self::assertStringContainsString( 'EXAMPLE &lt;CONGREGATION&gt;', $html );
		self::assertStringContainsString( 'GROUP &lt;ONE&gt;', $html );
		self::assertStringContainsString( 'LEAD &amp; NAME', $html );
		self::assertStringNotContainsString( 'EXAMPLE <CONGREGATION>', $html );
	}

	public function test_elders_copy_repeats_its_warning_on_automatic_continuation_pages(): void {
		$groups = array();
		for ( $group = 1; $group <= 5; ++$group ) {
			$members = array();
			for ( $member = 1; $member <= 36; ++$member ) {
				$members[] = sprintf( 'LONGSURNAME%02d LONGGIVENNAME%02d (INACTIVE)', $member, $member );
			}
			$groups[] = array(
				'id'        => $group,
				'label'     => 'GROUP ' . $group,
				'overseer'  => '',
				'assistant' => '',
				'members'   => $members,
			);
		}

		$bytes = ( new ReflectionMethod( Group_Roster_Export::class, 'pdf' ) )->invoke(
			null,
			'EXAMPLE CONGREGATION',
			new DateTimeImmutable( '2026-09-01', new DateTimeZone( 'UTC' ) ),
			$groups,
			true
		);
		$pdf   = ( new Parser() )->parseContent( $bytes );
		$pages = $pdf->getPages();
		self::assertGreaterThan( 1, count( $pages ) );
		foreach ( $pages as $page ) {
			$text = preg_replace( '/\s+/', ' ', $page->getText() );
			self::assertIsString( $text );
			self::assertStringContainsString( "ELDERS' COPY - INCLUDES INACTIVE PARTICIPANTS", $text );
		}
	}

	public function test_export_contract_validates_and_binds_the_effective_date_and_group_set(): void {
		$types = ( new ReflectionClass( Exports::class ) )->getConstant( 'TYPES' );
		self::assertIsArray( $types );
		self::assertSame(
			array(
				'dataset'    => 'group-roster',
				'format'     => 'pdf',
				'capability' => 'clm_export_group_data',
				'period'     => false,
			),
			$types['group-roster-pdf']
		);
		self::assertSame( $types['group-roster-pdf'], $types['group-roster-elders-pdf'] );
		self::assertSame( $types['group-roster-pdf'], $types['group-roster-builder-draft-pdf'] );

		$date = new ReflectionMethod( Exports::class, 'canonical_effective_date' );
		self::assertSame( '2028-02-29', $date->invoke( null, '2028-02-29' ) );
		self::assertNull( $date->invoke( null, '2027-02-29' ) );
		self::assertNull( $date->invoke( null, '2026-9-1' ) );

		$nonce = new ReflectionMethod( Exports::class, 'nonce_action' );
		$base  = array(
			'type'           => 'group-roster-pdf',
			'definition'     => array( 'dataset' => 'group-roster' ),
			'group_id'       => null,
			'group_ids'      => array( 1, 2 ),
			'month'          => null,
			'year'           => null,
			'effective_date' => '2026-09-01',
		);
		$other_date = array_merge( $base, array( 'effective_date' => '2026-10-01' ) );
		$other_set  = array_merge( $base, array( 'group_ids' => array( 1, 2, 3 ) ) );
		$elders     = array_merge( $base, array( 'type' => 'group-roster-elders-pdf' ) );
		$builder    = array_merge(
			$base,
			array(
				'type'             => 'group-roster-builder-draft-pdf',
				'builder_version'  => 7,
				'builder_revision' => str_repeat( 'a', 64 ),
			)
		);
		$new_version = array_merge( $builder, array( 'builder_version' => 8 ) );
		$new_revision = array_merge( $builder, array( 'builder_revision' => str_repeat( 'b', 64 ) ) );
		self::assertNotSame( $nonce->invoke( null, $base ), $nonce->invoke( null, $other_date ) );
		self::assertNotSame( $nonce->invoke( null, $base ), $nonce->invoke( null, $other_set ) );
		self::assertNotSame( $nonce->invoke( null, $base ), $nonce->invoke( null, $elders ) );
		self::assertNotSame( $nonce->invoke( null, $base ), $nonce->invoke( null, $builder ) );
		self::assertNotSame( $nonce->invoke( null, $builder ), $nonce->invoke( null, $new_version ) );
		self::assertNotSame( $nonce->invoke( null, $builder ), $nonce->invoke( null, $new_revision ) );

		$version = new ReflectionMethod( Exports::class, 'canonical_builder_version' );
		self::assertSame( 7, $version->invoke( null, 7 ) );
		self::assertSame( 7, $version->invoke( null, '7' ) );
		self::assertNull( $version->invoke( null, 0 ) );
		$revision = new ReflectionMethod( Exports::class, 'canonical_builder_revision' );
		self::assertSame( str_repeat( 'a', 64 ), $revision->invoke( null, str_repeat( 'a', 64 ) ) );
		self::assertNull( $revision->invoke( null, str_repeat( 'A', 64 ) ) );
	}

	public function test_builder_export_snapshot_is_read_only_version_bound_and_conflict_checked(): void {
		$method = new ReflectionMethod( Group_Builder::class, 'export_snapshot' );
		$lines  = file( (string) $method->getFileName() );
		self::assertIsArray( $lines );
		$source = implode(
			'',
			array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 )
		);

		self::assertStringContainsString( 'self::require_builder_access( false )', $source );
		self::assertStringContainsString( 'self::draft_row( false )', $source );
		self::assertStringContainsString( 'self::assert_expected_version( $draft, $expected_version )', $source );
		self::assertStringContainsString( '$reconciled[\'conflicts\']', $source );
		self::assertStringContainsString( 'self::assert_retirement_plan(', $source );
		self::assertStringNotContainsString( 'persist_draft', $source );
		self::assertStringNotContainsString( 'Db::transaction', $source );
	}

	public function test_builder_export_contract_emits_and_revalidates_version_and_live_revision(): void {
		$authorize = new ReflectionMethod( Exports::class, 'authorize' );
		$context   = new ReflectionMethod( Exports::class, 'authorize_context' );
		$post      = new ReflectionMethod( Exports::class, 'post_input' );
		$build     = new ReflectionMethod( Exports::class, 'build_export' );
		$sources   = array();
		foreach ( array( 'authorize' => $authorize, 'context' => $context, 'post' => $post, 'build' => $build ) as $key => $method ) {
			$lines = file( (string) $method->getFileName() );
			self::assertIsArray( $lines );
			$sources[ $key ] = implode(
				'',
				array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 )
			);
		}

		self::assertStringContainsString( '$fields[\'builder_version\']', $sources['authorize'] );
		self::assertStringContainsString( '$fields[\'builder_revision\']', $sources['authorize'] );
		self::assertStringContainsString( '} elseif ( \'group-roster\' === $context[\'definition\'][\'dataset\'] ) {', $sources['authorize'] );
		self::assertStringContainsString( "'builder_version'", $sources['post'] );
		self::assertStringContainsString( "'builder_revision'", $sources['post'] );
		self::assertStringContainsString( 'Group_Builder::export_snapshot( (int) $builder_version )', $sources['context'] );
		self::assertStringContainsString( 'hash_equals( $current_revision, $builder_revision )', $sources['context'] );
		self::assertStringContainsString( 'Group_Roster_Export::build_for_builder_draft(', $sources['build'] );

		$allowed_metadata = ( new ReflectionClass( CLM\OverseerSuite\Audit::class ) )->getConstant( 'ALLOWED_METADATA' );
		self::assertIsArray( $allowed_metadata );
		self::assertContains( 'variant', $allowed_metadata );
		self::assertContains( 'revision', $allowed_metadata );
	}

	public function test_stream_build_uses_lock_free_fresh_access_read_and_snapshot(): void {
		$stream_source   = $this->method_source( Exports::class, 'stream' );
		$prepare_source  = $this->method_source( Exports::class, 'prepare_group_roster_stream_export' );
		$snapshot_source = $this->method_source( Exports::class, 'prepare_group_roster_snapshot' );

		// Exports::stream() routes all group-roster types through prepare_group_roster_stream_export().
		$type_check = strpos( $stream_source, 'self::is_group_roster_type(' );
		$dispatch   = strpos( $stream_source, 'self::prepare_group_roster_stream_export(', is_int( $type_check ) ? $type_check : 0 );
		self::assertIsInt( $type_check );
		self::assertIsInt( $dispatch );
		self::assertTrue( $type_check < $dispatch );

		// Inside prepare_group_roster_stream_export(), fresh read authorization + read-only snapshot
		// capture run without acquiring the global provisioning lock, then close before rendering and audit logging.
		self::assertStringNotContainsString( 'Access::with_provisioning_lock(', $prepare_source );
		$fresh_read = strpos( $prepare_source, 'Access::with_fresh_read_permission(' );
		$read_tx    = strpos( $prepare_source, 'Db::read_snapshot(', is_int( $fresh_read ) ? $fresh_read : 0 );
		$snapshot   = strpos( $prepare_source, 'self::prepare_group_roster_snapshot(', is_int( $read_tx ) ? $read_tx : 0 );
		$render     = strpos( $prepare_source, 'Group_Roster_Export::render_snapshot(', is_int( $snapshot ) ? $snapshot : 0 );
		$audit      = strpos( $prepare_source, 'self::audit_stream_export(', is_int( $render ) ? $render : 0 );
		self::assertIsInt( $fresh_read );
		self::assertIsInt( $read_tx );
		self::assertIsInt( $snapshot );
		self::assertIsInt( $render );
		self::assertIsInt( $audit );
		self::assertTrue( $fresh_read < $read_tx && $read_tx < $snapshot && $snapshot < $render && $render < $audit );

		// Inside the snapshot helper, authorization, nonce check, and all three snapshot readers run without rendering or auditing.
		$auth  = strpos( $snapshot_source, 'self::authorize_context(' );
		$nonce = strpos( $snapshot_source, 'wp_verify_nonce(' );
		self::assertIsInt( $auth );
		self::assertIsInt( $nonce );
		self::assertTrue( $auth < $nonce );
		self::assertStringContainsString( 'Group_Roster_Export::snapshot(', $snapshot_source );
		self::assertStringContainsString( 'Group_Roster_Export::snapshot_for_elders(', $snapshot_source );
		self::assertStringContainsString( 'Group_Roster_Export::snapshot_for_builder_draft(', $snapshot_source );
		self::assertStringNotContainsString( 'render_snapshot(', $snapshot_source );
		self::assertStringNotContainsString( 'Form_Pdf::render(', $snapshot_source );
		self::assertStringNotContainsString( 'Audit::log(', $snapshot_source );
	}

	public function test_form_pdf_render_is_not_called_inside_provisioning_lock(): void {
		// Regression guard: none of the snapshot readers may invoke PDF rendering.
		foreach ( array( 'snapshot', 'snapshot_for_elders', 'snapshot_for_builder_draft', 'snapshot_variant' ) as $method_name ) {
			$source = $this->method_source( Group_Roster_Export::class, $method_name );
			self::assertStringNotContainsString( 'self::pdf(', $source, $method_name . ' must not render PDFs inside the provisioning lock.' );
			self::assertStringNotContainsString( 'Form_Pdf::render(', $source, $method_name . ' must not call Form_Pdf::render() inside the provisioning lock.' );
			self::assertStringNotContainsString( 'pdf_html(', $source, $method_name . ' must not assemble PDF HTML inside the provisioning lock.' );
		}

		// render_snapshot() must perform PDF rendering with zero database access.
		$db              = new GroupRosterExportWpdb();
		$db->result_sets = array(
			array( $this->group( 1, 'Group 1', 'elder-one', null ) ),
			array( $this->participant( 'elder-one', 1, 'Alex', 'Elder', true, true, false, true ) ),
		);
		$GLOBALS['wpdb'] = $db;
		$snapshot        = Group_Roster_Export::snapshot( '2026-09-01', array( 1 ) );

		$GLOBALS['wpdb'] = new class() {
			public function __call( string $name, array $arguments ): never {
				unset( $arguments );
				throw new LogicException( 'Unexpected database call after lock release: ' . $name );
			}
		};
		$export = Group_Roster_Export::render_snapshot( $snapshot );
		self::assertSame( 'application/pdf', $export['mime'] );
		self::assertSame( 'clm-field-service-groups-2026-09-01.pdf', $export['filename'] );
		self::assertSame( 1, $export['count'] );
		self::assertStringStartsWith( '%PDF-', $export['bytes'] );
		self::assertStringContainsString( '%%EOF', $export['bytes'] );
	}

	public function test_group_roster_stream_releases_provisioning_lock_before_pdf_render_and_audit(): void {
		if ( ! function_exists( 'wp_create_nonce' ) || ! function_exists( 'wp_verify_nonce' ) ) {
			self::markTestSkipped( 'Nonce test helpers are unavailable.' );
		}

		$original_user_id     = $GLOBALS['clm_test_current_user_id'] ?? null;
		$original_session     = $GLOBALS['clm_test_session_token'] ?? null;
		$original_cookie_user = $GLOBALS['clm_test_auth_cookie_user_id'] ?? null;
		$original_ssl         = $GLOBALS['clm_test_is_ssl'] ?? null;
		$original_users       = $GLOBALS['clm_test_users'] ?? null;

		$user_id = 741;
		try {
			$GLOBALS['clm_test_current_user_id']     = $user_id;
			$GLOBALS['clm_test_session_token']       = 'group-roster-lock-session';
			$GLOBALS['clm_test_auth_cookie_user_id'] = $user_id;
			$GLOBALS['clm_test_is_ssl']              = true;
			$GLOBALS['clm_test_users']               = array(
				$user_id => new WP_User(
					$user_id,
					array( 'clm_overseer' ),
					array(
						Capabilities::EXPORT_GROUP_DATA    => true,
						Capabilities::MANAGE_GROUP_MEMBERS => true,
					)
				),
			);

			$db               = new GroupRosterStreamLockWpdb();
			$db->group_ids    = array( 1 );
			$db->groups       = array(
				array_merge(
					$this->group( 1, 'Group 1', 'elder-one', null ),
					array(
						'display_order' => 1,
						'public_id'     => 'group-pub-1',
						'updated_at'    => '2026-09-01 00:00:00',
					)
				),
			);
			$db->participants = array(
				array_merge(
					$this->participant( 'elder-one', 1, 'Alex', 'Elder', true, true, false, true ),
					array( 'gender' => 'M' )
				),
				array_merge(
					$this->participant( 'inactive-one', 1, 'Ian', 'Paused', false, false, false, true ),
					array( 'gender' => 'M' )
				),
			);

			$draft_public_id        = 'draft-public-0001';
			$encrypted_draft        = Security::encrypt_json(
				array(
					'formatVersion'   => 1,
					'baseGroupIds'    => array( 1 ),
					'baseAssignments' => array(
						'elder-one'    => 1,
						'inactive-one' => 1,
					),
					'assignments'     => array(
						'elder-one'    => 1,
						'inactive-one' => 1,
					),
				),
				'group.builder.plan',
				$draft_public_id,
				null
			);
			$db->builder_draft_row = array(
				'id'                => 1,
				'public_id'         => $draft_public_id,
				'status'            => 'draft',
				'payload_encrypted' => $encrypted_draft,
				'key_id'            => 'test',
				'version'           => 4,
				'updated_by'        => $user_id,
				'created_at'        => '2026-09-01 00:00:00',
				'updated_at'        => '2026-09-01 00:00:00',
			);

			$GLOBALS['wpdb'] = $db;
			Access::refresh_user_group_cache( $user_id );

			$authorize = new ReflectionMethod( Exports::class, 'authorize_context' );
			$nonce_act = new ReflectionMethod( Exports::class, 'nonce_action' );
			$prepare   = new ReflectionMethod( Exports::class, 'prepare_group_roster_stream_export' );

			$cases = array(
				array(
					'input'    => array(
						'type'          => 'group-roster-pdf',
						'effectiveDate' => '2026-09-01',
					),
					'filename' => 'clm-field-service-groups-2026-09-01.pdf',
					'count'    => 1,
					'variant'  => 'notice_board',
				),
				array(
					'input'    => array(
						'type'          => 'group-roster-elders-pdf',
						'effectiveDate' => '2026-09-01',
					),
					'filename' => 'clm-field-service-groups-elders-2026-09-01.pdf',
					'count'    => 2,
					'variant'  => 'elders_all_current',
				),
				array(
					'input'    => array(
						'type'           => 'group-roster-builder-draft-pdf',
						'effectiveDate'  => '2026-09-01',
						'builderVersion' => 4,
					),
					'filename' => 'clm-field-service-groups-draft-v4-2026-09-01.pdf',
					'count'    => 2,
					'variant'  => 'builder_draft',
				),
			);

			foreach ( $cases as $case ) {
				$initial_context = $authorize->invoke( null, $case['input'] );
				self::assertIsArray( $initial_context );
				$input = $case['input'];
				if ( 'group-roster-builder-draft-pdf' === $input['type'] ) {
					$input['builderRevision'] = $initial_context['builder_revision'];
				}
				$nonce = wp_create_nonce( $nonce_act->invoke( null, $initial_context ) );

				$db->events  = array();
				$db->inserts = array();
				$out_context = null;
				$export      = $prepare->invokeArgs( null, array( $input, $nonce, &$out_context ) );

				self::assertSame( 'application/pdf', $export['mime'] );
				self::assertSame( $case['filename'], $export['filename'] );
				self::assertSame( $case['count'], $export['count'] );
				self::assertStringStartsWith( '%PDF-', $export['bytes'] );
				self::assertStringContainsString( '%%EOF', $export['bytes'] );
				self::assertFalse( $db->lock_held );
				self::assertFalse( $db->in_snapshot );
				self::assertNotContains( 'lock.acquire', $db->events );
				self::assertNotContains( 'lock.release', $db->events );

				$start_index  = array_search( 'snapshot.start', $db->events, true );
				$commit_index = array_search( 'snapshot.commit', $db->events, true );
				$audit_index  = array_search( 'outside.audit.insert', $db->events, true );
				self::assertIsInt( $start_index );
				self::assertIsInt( $commit_index );
				self::assertIsInt( $audit_index );
				self::assertTrue( $start_index < $commit_index && $commit_index < $audit_index );

				foreach ( array_slice( $db->events, $commit_index + 1 ) as $event ) {
					self::assertStringStartsNotWith( 'outside.read.', $event, 'No database reads may occur after closing the read-only snapshot.' );
					self::assertNotSame( 'snapshot.audit.insert', $event, 'Audit::log() must run after closing the read-only snapshot.' );
				}

				self::assertCount( 1, $db->inserts );
				$audit_json = (string) wp_json_encode( $db->inserts[0]['data'] );
				self::assertStringContainsString( 'export.stream', $audit_json );
				self::assertStringContainsString( $case['variant'], $audit_json );
			}

			// Fail closed if Audit::log() returns false after lock release.
			$notice_input   = array(
				'type'          => 'group-roster-pdf',
				'effectiveDate' => '2026-09-01',
			);
			$notice_context = $authorize->invoke( null, $notice_input );
			self::assertIsArray( $notice_context );
			$notice_nonce   = wp_create_nonce( $nonce_act->invoke( null, $notice_context ) );
			$db->fail_audit = true;
			$db->events     = array();
			$out_context    = null;
			try {
				$prepare->invokeArgs( null, array( $notice_input, $notice_nonce, &$out_context ) );
				self::fail( 'Expected RuntimeException when Audit::log() fails.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Required audit write failed.', $error->getMessage() );
			}
			self::assertFalse( $db->lock_held );
			self::assertFalse( $db->in_snapshot );
			self::assertContains( 'outside.audit.insert', $db->events );
		} finally {
			Access::refresh_user_group_cache( $user_id );
			if ( null === $original_user_id ) {
				unset( $GLOBALS['clm_test_current_user_id'] );
			} else {
				$GLOBALS['clm_test_current_user_id'] = $original_user_id;
			}
			if ( null === $original_session ) {
				unset( $GLOBALS['clm_test_session_token'] );
			} else {
				$GLOBALS['clm_test_session_token'] = $original_session;
			}
			if ( null === $original_cookie_user ) {
				unset( $GLOBALS['clm_test_auth_cookie_user_id'] );
			} else {
				$GLOBALS['clm_test_auth_cookie_user_id'] = $original_cookie_user;
			}
			if ( null === $original_ssl ) {
				unset( $GLOBALS['clm_test_is_ssl'] );
			} else {
				$GLOBALS['clm_test_is_ssl'] = $original_ssl;
			}
			if ( null === $original_users ) {
				unset( $GLOBALS['clm_test_users'] );
			} else {
				$GLOBALS['clm_test_users'] = $original_users;
			}
		}
	}

	private function method_source( string $class_name, string $method_name ): string {
		$method = new ReflectionMethod( $class_name, $method_name );
		$lines  = file( (string) $method->getFileName() );
		self::assertIsArray( $lines );
		return implode(
			'',
			array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 )
		);
	}

	/** @return array<string,mixed> */
	private function group( int $id, string $label, ?string $overseer, ?string $assistant ): array {
		return array(
			'id'                       => $id,
			'label'                    => $label,
			'primary_participant_id'   => $overseer,
			'assistant_participant_id' => $assistant,
		);
	}

	/** @return array<string,mixed> */
	private function participant(
		string $id,
		int $group_id,
		string $first_name,
		string $last_name,
		bool $active,
		bool $elder,
		bool $servant,
		bool $baptized,
		?string $join_date = null,
		?string $leave_date = null
	): array {
		return array(
			'id'                      => $id,
			'group_id'                => $group_id,
			'first_name'              => $first_name,
			'last_name'               => $last_name,
			'active'                  => $active ? 1 : 0,
			'is_elder'                => $elder ? 1 : 0,
			'is_ministerial_servant'  => $servant ? 1 : 0,
			'is_baptized'             => $baptized ? 1 : 0,
			'join_date'               => $join_date,
			'leave_date'              => $leave_date,
		);
	}
}
