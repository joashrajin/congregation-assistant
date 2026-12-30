<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Security;
use PHPUnit\Framework\TestCase;

if (! defined('CLM_TERRITORY_COMPACTION_TESTING')) {
	define('CLM_TERRITORY_COMPACTION_TESTING', true);
}
require_once dirname(__DIR__) . '/bin/wp-territory-delete-and-compact.php';

final class TerritoryCompactionToolTest extends TestCase {
	private const TARGET_ID = 'f4cd142c-feeb-4dc8-ae6a-dd89a8d7b002';

	/** @return array<string,mixed> */
	private function row(string $id, int $number, string $locality): array {
		return array(
			'id' => $id,
			'group_id' => null,
			'allocation_type' => 'unassigned',
			'allocation_group_id' => null,
			'allocation_purpose' => 'field_service',
			'allocation_assigned_date' => null,
			'allocation_estimated_completion_date' => null,
			'external_id' => null,
			'number' => (string) $number,
			'locality' => $locality,
			'notes' => null,
			'coordinates' => null,
			'highlighted_roads' => null,
			'status' => 'active',
			'is_exception' => '0',
			'boundaries_drawn' => '0',
			'exception_reason' => null,
			'geometry_encrypted' => Security::encrypt_json(
				array('coordinates' => array(), 'highlightedRoads' => array()),
				'territory.geometry',
				$id,
				null
			),
			'private_payload_encrypted' => Security::encrypt_json(
				array('notes' => '', 'exceptionReason' => ''),
				'territory.private',
				$id,
				null
			),
			'key_id' => 'unit-test-key',
			'created_at' => '2030-01-01 00:00:00',
			'updated_at' => '2030-01-02 00:00:00',
		);
	}

	/** @return array{siteUuid:string,territories:list<array<string,mixed>>,cards:list<array<string,mixed>>,assignments:list<array<string,mixed>>,cycles:list<array<string,mixed>>} */
	private function snapshot(): array {
		return array(
			'siteUuid' => '123e4567-e89b-42d3-a456-426614174000',
			'territories' => array(
				$this->row('territory-1', 1, 'First'),
				$this->row('territory-2', 2, 'Second'),
				$this->row('territory-3', 3, 'Third'),
				$this->row('territory-4', 4, 'Fourth'),
				$this->row('territory-5', 5, 'Fifth'),
				$this->row(self::TARGET_ID, 6, 'Ardley East'),
				$this->row('territory-7', 7, 'Ardley Central'),
				$this->row('territory-8', 8, 'Ardley South'),
			),
			'cards' => array(
				array('territory_id' => 'territory-7', 'row_digest' => str_repeat('a', 64)),
				array('territory_id' => 'territory-8', 'row_digest' => str_repeat('b', 64)),
			),
			'assignments' => array(
				array('id' => 'assignment-7', 'territory_id' => 'territory-7', 'row_digest' => str_repeat('c', 64)),
			),
			'cycles' => array(
				array('id' => 'cycle-7', 'territory_id' => 'territory-7', 'row_digest' => str_repeat('d', 64)),
			),
		);
	}

	public function test_plan_is_identity_bound_deterministic_and_compacts_later_numbers(): void {
		$snapshot = $this->snapshot();
		$plan = CLM_Territory_Compaction_Tool::build_plan($snapshot, self::TARGET_ID, 6, 'Ardley East');

		self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $plan['token']);
		self::assertSame(
			array(
				array('id' => 'territory-7', 'from' => 7, 'to' => 6),
				array('id' => 'territory-8', 'from' => 8, 'to' => 7),
			),
			$plan['moves']
		);
		self::assertSame(
			$plan['token'],
			CLM_Territory_Compaction_Tool::build_plan($snapshot, self::TARGET_ID, 6, 'Ardley East')['token']
		);

		$changed = $snapshot;
		$changed['cards'][0]['row_digest'] = str_repeat('d', 64);
		self::assertNotSame(
			$plan['token'],
			CLM_Territory_Compaction_Tool::build_plan($changed, self::TARGET_ID, 6, 'Ardley East')['token']
		);

		$changedCycle = $snapshot;
		$changedCycle['cycles'][0]['row_digest'] = str_repeat('e', 64);
		self::assertNotSame(
			$plan['token'],
			CLM_Territory_Compaction_Tool::build_plan($changedCycle, self::TARGET_ID, 6, 'Ardley East')['token']
		);
	}

	public function test_plan_rejects_wrong_identity_and_non_contiguous_or_owned_numbering(): void {
		$snapshot = $this->snapshot();
		try {
			CLM_Territory_Compaction_Tool::build_plan($snapshot, self::TARGET_ID, 6, 'Not Ardley East');
			self::fail('Wrong locality was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('exact target state', $error->getMessage());
		}

		$gap = $snapshot;
		$gap['territories'][7]['number'] = '9';
		try {
			CLM_Territory_Compaction_Tool::build_plan($gap, self::TARGET_ID, 6, 'Ardley East');
			self::fail('A numbering gap was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('contiguous sequence', $error->getMessage());
		}

		$owned = $snapshot;
		$owned['territories'][7]['group_id'] = '1';
		try {
			CLM_Territory_Compaction_Tool::build_plan($owned, self::TARGET_ID, 6, 'Ardley East');
			self::fail('A group-owned numbering set was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('unassigned number namespace', $error->getMessage());
		}
	}

	public function test_plan_refuses_target_content_card_history_or_allocation(): void {
		$withCard = $this->snapshot();
		$withCard['cards'][] = array('territory_id' => self::TARGET_ID, 'row_digest' => str_repeat('d', 64));
		try {
			CLM_Territory_Compaction_Tool::build_plan($withCard, self::TARGET_ID, 6, 'Ardley East');
			self::fail('A target saved card was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('saved map card', $error->getMessage());
		}

		$withHistory = $this->snapshot();
		$withHistory['assignments'][] = array(
			'id' => 'target-history',
			'territory_id' => self::TARGET_ID,
			'row_digest' => str_repeat('e', 64),
		);
		try {
			CLM_Territory_Compaction_Tool::build_plan($withHistory, self::TARGET_ID, 6, 'Ardley East');
			self::fail('Target assignment history was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('assignment history', $error->getMessage());
		}

		$withProgress = $this->snapshot();
		$withProgress['cycles'][] = array(
			'id' => 'target-cycle',
			'territory_id' => self::TARGET_ID,
			'row_digest' => str_repeat('f', 64),
		);
		try {
			CLM_Territory_Compaction_Tool::build_plan($withProgress, self::TARGET_ID, 6, 'Ardley East');
			self::fail('Target allocation progress history was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('allocation progress history', $error->getMessage());
		}

		$withGeometry = $this->snapshot();
		$withGeometry['territories'][5]['geometry_encrypted'] = Security::encrypt_json(
			array('coordinates' => array(array('lat' => -29.8, 'lng' => 10.8)), 'highlightedRoads' => array()),
			'territory.geometry',
			self::TARGET_ID,
			null
		);
		try {
			CLM_Territory_Compaction_Tool::build_plan($withGeometry, self::TARGET_ID, 6, 'Ardley East');
			self::fail('Target geometry was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('contains geometry', $error->getMessage());
		}

		$allocated = $this->snapshot();
		$allocated['territories'][5]['allocation_type'] = 'service_group';
		$allocated['territories'][5]['allocation_group_id'] = '1';
		try {
			CLM_Territory_Compaction_Tool::build_plan($allocated, self::TARGET_ID, 6, 'Ardley East');
			self::fail('An allocated target was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('exact target state', $error->getMessage());
		}

		$campaign = $this->snapshot();
		$campaign['territories'][5]['allocation_purpose'] = 'memorial_campaign';
		try {
			CLM_Territory_Compaction_Tool::build_plan($campaign, self::TARGET_ID, 6, 'Ardley East');
			self::fail('A target with a retained campaign purpose was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('exact target state', $error->getMessage());
		}

		$importLinked = $this->snapshot();
		$importLinked['territories'][5]['external_id'] = 'legacy-territory-6';
		try {
			CLM_Territory_Compaction_Tool::build_plan($importLinked, self::TARGET_ID, 6, 'Ardley East');
			self::fail('A target linked to an import source was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('exact target state', $error->getMessage());
		}

		$legacyGeometry = $this->snapshot();
		$legacyGeometry['territories'][5]['coordinates'] = '[{"lat":-29.8,"lng":10.8}]';
		try {
			CLM_Territory_Compaction_Tool::build_plan($legacyGeometry, self::TARGET_ID, 6, 'Ardley East');
			self::fail('Legacy geometry hidden behind an empty encrypted envelope was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('contains geometry', $error->getMessage());
		}

		$legacyPrivate = $this->snapshot();
		$legacyPrivate['territories'][5]['notes'] = 'Retained note';
		try {
			CLM_Territory_Compaction_Tool::build_plan($legacyPrivate, self::TARGET_ID, 6, 'Ardley East');
			self::fail('Legacy private data hidden behind an empty encrypted envelope was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('private notes', $error->getMessage());
		}

		$unexpectedPayload = $this->snapshot();
		$unexpectedPayload['territories'][5]['geometry_encrypted'] = Security::encrypt_json(
			array('coordinates' => array(), 'highlightedRoads' => array(), 'boundarySections' => array()),
			'territory.geometry',
			self::TARGET_ID,
			null
		);
		try {
			CLM_Territory_Compaction_Tool::build_plan($unexpectedPayload, self::TARGET_ID, 6, 'Ardley East');
			self::fail('An unknown encrypted geometry field was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('unexpected schema', $error->getMessage());
		}
	}

	public function test_child_row_fingerprints_distinguish_null_sentinels_and_nul_bytes(): void {
		$fingerprint = new ReflectionMethod(CLM_Territory_Compaction_Tool::class, 'row_fingerprint');
		$columns = array('external_id');

		$null = $fingerprint->invoke(null, array('external_id' => null), $columns);
		$sentinel = $fingerprint->invoke(null, array('external_id' => '<NULL>'), $columns);
		$nulByte = $fingerprint->invoke(null, array('external_id' => "before\0after"), $columns);

		self::assertNotSame($null, $sentinel);
		self::assertNotSame($null, $nulByte);
		self::assertNotSame($sentinel, $nulByte);
	}

	public function test_applied_verification_allows_only_the_planned_number_changes(): void {
		$snapshot = $this->snapshot();
		$plan = CLM_Territory_Compaction_Tool::build_plan($snapshot, self::TARGET_ID, 6, 'Ardley East');
		$after = $snapshot;
		array_splice($after['territories'], 5, 1);
		$after['territories'][5]['number'] = '6';
		$after['territories'][6]['number'] = '7';

		$verify = new ReflectionMethod(CLM_Territory_Compaction_Tool::class, 'verify_applied');
		$verify->invoke(null, $plan, $after);
		self::addToAssertionCount(1);

		$after['territories'][5]['boundaries_drawn'] = '1';
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('protected territory field changed');
		$verify->invoke(null, $plan, $after);
	}

	public function test_applied_verification_preserves_allocation_cycle_history(): void {
		$snapshot = $this->snapshot();
		$plan = CLM_Territory_Compaction_Tool::build_plan($snapshot, self::TARGET_ID, 6, 'Ardley East');
		$after = $snapshot;
		array_splice($after['territories'], 5, 1);
		$after['territories'][5]['number'] = '6';
		$after['territories'][6]['number'] = '7';
		$after['cycles'][0]['row_digest'] = str_repeat('0', 64);

		$verify = new ReflectionMethod(CLM_Territory_Compaction_Tool::class, 'verify_applied');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('allocation progress history changed');
		$verify->invoke(null, $plan, $after);
	}

	public function test_tool_keeps_the_destructive_path_cli_only_transactional_and_compare_and_swap_guarded(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/bin/wp-territory-delete-and-compact.php');

		self::assertStringContainsString("defined( 'WP_CLI' )", $source);
		self::assertStringContainsString('Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES )', $source);
		self::assertStringContainsString('Db::transaction(', $source);
		self::assertStringContainsString('ORDER BY id LIMIT 1 FOR UPDATE', $source);
		self::assertStringContainsString("'SELECT * FROM %i ORDER BY number,id LIMIT %d'", $source);
		self::assertMatchesRegularExpression('/MAX_ASSIGNMENTS\s*=\s*5000/', $source);
		self::assertMatchesRegularExpression('/MAX_ALLOCATION_CYCLES\s*=\s*5000/', $source);
		self::assertStringContainsString('ORDER BY a.territory_id,a.id LIMIT %d', $source);
		self::assertStringContainsString('ORDER BY c.territory_id,c.id LIMIT %d', $source);
		self::assertStringContainsString("Tables::name( 'territory_allocation_cycles' )", $source);
		self::assertStringContainsString("HEX(c.rendered_image_encrypted)", $source);
		self::assertStringContainsString("IF(c.progress_payload_encrypted IS NULL,'N;'", $source);
		self::assertStringContainsString('HEX(c.progress_payload_encrypted)', $source);
		self::assertStringContainsString('HEX(CAST(c.partial_road_count AS CHAR))', $source);
		self::assertStringContainsString('HEX(CAST(c.current_slot AS CHAR))', $source);
		self::assertStringNotContainsString('c.source_revision,c.progress_payload_encrypted', $source);
		self::assertStringContainsString('if ( Territory_Map_Cards::delete_for_territory', $source);
		self::assertStringContainsString('id = %s AND number = %d AND group_id IS NULL', $source);
		self::assertStringContainsString("'territory.maintenance.delete_and_compact'", $source);
		self::assertStringContainsString('CLM_Territory_Compaction_Rollback', $source);
		self::assertStringContainsString("Crypto::data_subkey( 'territory_compaction.plan' )", $source);
	}
}
