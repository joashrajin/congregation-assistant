<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Service_Schedule;
use PHPUnit\Framework\TestCase;

final class ServiceScheduleMonthBoundaryWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 50;
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared = array();
	/** @var list<array{setting_key:string,setting_value:string,is_encrypted:int}> */
	public array $settings = array();

	public function prepare(string $query, mixed ...$args): string {
		$this->prepared[] = array('query' => $query, 'args' => $args);
		return $query;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $format = ARRAY_A): array {
		unset($format);
		if (str_contains($query, 'SELECT setting_key,setting_value,is_encrypted')) {
			return $this->settings;
		}
		if (str_contains($query, 'SELECT id,label FROM')) {
			return array(array('id' => 7, 'label' => 'North'));
		}
		if (str_contains($query, 'SELECT p.id,p.group_id')) {
			return array(
				$this->candidate('prior', 'Prior Boundary', null, '2029-12-31'),
				$this->candidate('january', 'January Joiner', '2030-01-01', null),
				$this->candidate('next', 'Next Boundary', '2030-02-01', null),
			);
		}
		if (str_contains($query, 'SELECT a.id,a.kind')) {
			return array(
				$this->assignment('prior-slot', '2030-W01', '2029-12-31', 'prior', 'Prior', 'Boundary', null, '2029-12-31'),
				$this->assignment('next-slot', '2030-W05', '2030-02-01', 'next', 'Next', 'Boundary', '2030-02-01', null),
			);
		}
		return array();
	}

	public function get_var(string $query): mixed {
		return str_contains($query, 'SELECT COUNT(*)') ? '0' : null;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($table, $data, $formats);
		++$this->insert_id;
		return 1;
	}

	/** @return array<string,mixed> */
	private function candidate(string $id, string $name, ?string $join, ?string $leave): array {
		[$first, $last] = explode(' ', $name, 2);
		return array(
			'id' => $id,
			'group_id' => 7,
			'first_name' => $first,
			'last_name' => $last,
			'is_elder' => 1,
			'is_ministerial_servant' => 0,
			'join_date' => $join,
			'leave_date' => $leave,
		);
	}

	/** @return array<string,mixed> */
	private function assignment(string $id, string $slot, string $date, string $participant, string $first, string $last, ?string $join, ?string $leave): array {
		return array(
			'id' => $id,
			'kind' => Service_Schedule::WEEKDAY_GROUP_LEAD,
			'slot_key' => $slot,
			'assignment_date' => $date,
			'group_id' => 7,
			'participant_id' => $participant,
			'row_version' => 1,
			'group_label' => 'North',
			'group_active' => 1,
			'group_deleted_at' => null,
			'first_name' => $first,
			'last_name' => $last,
			'participant_active' => 1,
			'is_elder' => 1,
			'is_ministerial_servant' => 0,
			'join_date' => $join,
			'leave_date' => $leave,
			'away_periods' => null,
			'private_payload_encrypted' => 'prior' === $participant
				? Security::encrypt_json(
					array(
						'notes'       => 'Private console note',
						'awayPeriods' => array(
							array(
								'start' => $date,
								'end'   => $date,
								'days'  => 'both',
								'note'  => 'Private console absence',
							),
						),
					),
					'participant.private',
					$participant,
					7
				)
				: null,
		);
	}
}

final class ServiceScheduleMonthBoundaryTest extends TestCase {
	private mixed $originalWpdb;
	private ServiceScheduleMonthBoundaryWpdb $wpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->wpdb = new ServiceScheduleMonthBoundaryWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$GLOBALS['clm_test_congregation_profile'] = array();
		Congregation_Profile::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_congregation_profile'] = array();
		Congregation_Profile::reset();
	}

	public function test_january_response_retains_prior_and_next_boundary_candidates_with_exact_windows(): void {
		$method = new ReflectionMethod(Service_Schedule::class, 'month_authorized');
		/** @var array<string,mixed> $result */
		$result = $method->invoke(null, 1, 2030);

		$candidates = array_column($result['candidates'][Service_Schedule::WEEKDAY_GROUP_LEAD], null, 'id');
		self::assertSame('2029-12-31', $candidates['prior']['eligibleFrom']);
		self::assertSame('2029-12-31', $candidates['prior']['eligibleThrough']);
		self::assertSame('2030-01-01', $candidates['january']['eligibleFrom']);
		self::assertSame('2030-02-01', $candidates['next']['eligibleFrom']);
		self::assertSame('2030-02-03', $candidates['next']['eligibleThrough']);
		self::assertSame(array('2029-12-31', '2030-02-01'), array_column($result['assignments'], 'date'));
		self::assertTrue($result['assignments'][0]['needsReview']);
		self::assertFalse($result['assignments'][1]['needsReview']);
		self::assertStringNotContainsString('Private console', wp_json_encode($result['assignments']));

		$candidate_query = array_values(array_filter(
			$this->wpdb->prepared,
			static fn(array $call): bool => str_contains($call['query'], 'SELECT p.id,p.group_id')
		));
		self::assertCount(1, $candidate_query);
		self::assertSame('2030-02-04', $candidate_query[0]['args'][2]);
		self::assertSame('2029-12-31', $candidate_query[0]['args'][3]);
	}

	public function test_month_exposes_authoritative_kind_definitions_and_cart_day(): void {
		$definitions = Congregation_Profile::defaults()['serviceScheduleKinds'];
		$definitions[Service_Schedule::CART_GROUP] = array(
			'label' => 'Public witnessing team',
			'enabled' => false,
		);
		$GLOBALS['clm_test_congregation_profile'] = array(
			'serviceScheduleKinds' => $definitions,
			'serviceCartDay' => 'wednesday',
		);

		$method = new ReflectionMethod(Service_Schedule::class, 'month_authorized');
		/** @var array<string,mixed> $result */
		$result = $method->invoke(null, 1, 2030);

		self::assertSame($definitions, $result['kinds']);
		self::assertSame('wednesday', $result['cartDay']);
	}
}
