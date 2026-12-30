<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Territories;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Answers the territory list with only the columns the statement asks for. */
final class TerritoryTypesWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** @var list<array<string,mixed>> */
	public array $territories = array();

	public function prepare( string $query, mixed ...$args ): string {
		return $query;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, mixed $output = null ): array {
		if ( ! str_contains( $query, 't.boundaries_drawn' ) ) {
			return array( array( 'id' => 7, 'group_id' => 7 ) );
		}
		$asked = array_fill_keys( preg_match_all( '/\bt\.(\w+)/', $query, $columns ) ? $columns[1] : array(), true );
		return array_map( static fn( array $row ): array => array_intersect_key( $row, $asked ), $this->territories );
	}

	/** @return list<int> */
	public function get_col( string $query ): array {
		return array( 7 );
	}

	public function get_var( string $query ): int {
		return 1;
	}

	public function get_row( string $query, mixed $output = null ): ?array {
		return null;
	}
}

final class TerritoryTypesTest extends TestCase {
	private const USER_ID = 970771;

	private mixed $wpdb;
	private int $user;

	protected function setUp(): void {
		$this->wpdb      = $GLOBALS['wpdb'] ?? null;
		$this->user      = (int) $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['wpdb'] = new TerritoryTypesWpdb();
		$GLOBALS['clm_test_users'][ self::USER_ID ] = new WP_User(
			self::USER_ID,
			array( 'clm_service_overseer' ),
			array( 'clm_access_console' => true, 'clm_manage_territories' => true )
		);
		$GLOBALS['clm_test_current_user_id'] = self::USER_ID;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                     = $this->wpdb;
		$GLOBALS['clm_test_current_user_id'] = $this->user;
		unset( $GLOBALS['clm_test_users'][ self::USER_ID ] );
	}

	public function test_the_wordpress_list_shows_each_card_s_own_type(): void {
		$GLOBALS['wpdb']->territories = array( $this->row( 'territory-1', 1, 'house_to_house' ), $this->row( 'territory-2', 2, 'business' ), $this->row( 'territory-3', 3, 'letter_writing' ) );

		self::assertSame( array( 'house_to_house', 'business', 'letter_writing' ), array_column( Territories::list(), 'territoryType' ) );
	}

	/** @return array<string,array{array<string,mixed>}> */
	public static function unusableTypes(): array {
		return array(
			'column not read' => array( array() ),
			'empty'           => array( array( 'territory_type' => '' ) ),
			'unknown'         => array( array( 'territory_type' => 'telephone' ) ),
		);
	}

	/** @param array<string,mixed> $row Row. */
	#[DataProvider( 'unusableTypes' )]
	public function test_a_row_without_a_usable_type_is_an_error_and_never_house_to_house( array $row ): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The stored territory type is missing or invalid.' );
		Territories::stored_territory_type( $row );
	}

	public function test_a_new_card_is_house_to_house_unless_a_type_is_chosen(): void {
		$card = array( 'number' => 4, 'coordinates' => array( array( 'lat' => -29.8, 'lng' => 10.8 ), array( 'lat' => -29.8, 'lng' => 10.9 ), array( 'lat' => -29.9, 'lng' => 10.9 ) ) );

		self::assertSame( 'house_to_house', $this->values( $card, true )['territory_type'] );
		self::assertSame( 'business', $this->values( $card + array( 'territoryType' => 'business' ), true )['territory_type'] );
	}

	public function test_an_edit_changes_the_type_only_when_it_is_sent(): void {
		$current = $this->row( 'territory-1', 1, 'business' );

		self::assertArrayNotHasKey( 'territory_type', $this->values( array( 'locality' => 'Updated' ), false, $current ) );
		self::assertSame( 'letter_writing', $this->values( array( 'territoryType' => 'letter_writing' ), false, $current )['territory_type'] );
	}

	/** @return array<string,array{mixed}> */
	public static function refusedTypes(): array {
		return array( 'telephone' => array( 'telephone' ), 'empty' => array( '' ), 'null' => array( null ), 'words' => array( 'Business' ) );
	}

	#[DataProvider( 'refusedTypes' )]
	public function test_any_other_type_is_refused( mixed $type ): void {
		$this->expectException( Domain_Error::class );
		$this->values( array( 'territoryType' => $type ), false, $this->row( 'territory-1', 1, 'business' ) );
	}

	public function test_requests_assignments_and_allocation_cycles_expose_territory_type(): void {
		$shapeRequest = new ReflectionMethod( Territories::class, 'shape_request' );
		$namedRequest = $shapeRequest->invoke(
			null,
			array(
				'id'                 => 'req-biz',
				'territory_id'       => 'territory-2',
				'territory_number'   => 2,
				'territory_locality' => 'Main Street Shops',
				'territory_type'     => 'business',
				'group_id'           => 7,
				'status'             => 'open',
				'note'               => null,
				'created_at'         => '2030-01-01 09:00:00',
				'updated_at'         => '2030-01-01 09:00:00',
				'resolved_at'        => null,
			)
		);
		self::assertSame( 'business', $namedRequest['territoryType'] );

		$openEndedRequest = $shapeRequest->invoke(
			null,
			array(
				'id'                 => 'req-any',
				'territory_id'       => null,
				'territory_number'   => null,
				'territory_locality' => null,
				'territory_type'     => null,
				'group_id'           => 7,
				'status'             => 'open',
				'note'               => null,
				'created_at'         => '2030-01-01 09:00:00',
				'updated_at'         => '2030-01-01 09:00:00',
				'resolved_at'        => null,
			)
		);
		self::assertNull( $openEndedRequest['territoryType'] );

		$shapeAssignment = new ReflectionMethod( Territories::class, 'shape_assignment' );
		$assignment      = $shapeAssignment->invoke(
			null,
			array(
				'id'                 => 'asg-letter',
				'territory_id'       => 'territory-3',
				'group_id'           => 7,
				'allocation_purpose' => 'field_service',
				'territory_number'   => 3,
				'territory_locality' => 'Pinecrest Apartments',
				'territory_type'     => 'letter_writing',
				'assignee_type'      => 'group',
				'overseer_user_id'   => null,
				'overseer_name'      => 'Group 7',
				'service_year'       => '2030',
				'date_assigned'      => '2030-01-05',
				'date_completed'     => null,
				'created_at'         => '2030-01-05 09:00:00',
				'updated_at'         => '2030-01-05 09:00:00',
			)
		);
		self::assertSame( 'letter_writing', $assignment['territoryType'] );

		$shapeSummary = new ReflectionMethod( \CLM\OverseerSuite\Domain\Territory_Allocation_Cycles::class, 'shape_summary' );
		$cycle        = $shapeSummary->invoke(
			null,
			array(
				'id'                        => 'cycle-biz',
				'territory_id'              => 'territory-2',
				'territory_number'          => 2,
				'territory_locality'        => 'Main Street Shops',
				'territory_type'            => 'business',
				'group_id'                  => 7,
				'allocation_type'           => 'service_group',
				'allocation_purpose'        => 'field_service',
				'assigned_date'             => '2030-01-01',
				'estimated_completion_date' => '2030-03-01',
				'status'                    => 'in_progress',
				'date_completed'            => null,
				'current_slot'              => 1,
				'source_revision'           => null,
				'road_count'                => 10,
				'worked_road_count'         => 4,
				'partial_road_count'        => 0,
				'row_version'               => 1,
				'created_at'                => '2030-01-01 09:00:00',
				'updated_at'                => '2030-01-01 09:00:00',
			)
		);
		self::assertSame( 'business', $cycle['territoryType'] );
	}

	/** @return array<string,mixed> */
	private function row( string $id, int $number, string $type ): array {
		return array(
			'id'                                   => $id,
			'group_id'                             => 7,
			'number'                               => $number,
			'locality'                             => 'Locality ' . $number,
			'territory_type'                       => $type,
			'status'                               => 'active',
			'is_exception'                         => 0,
			'boundaries_drawn'                     => 0,
			'allocation_type'                      => 'unassigned',
			'allocation_group_id'                  => null,
			'allocation_purpose'                   => 'field_service',
			'allocation_assigned_date'             => null,
			'allocation_estimated_completion_date' => null,
			'geometry_encrypted'                   => '',
			'private_payload_encrypted'            => '',
			'coordinates'                          => null,
			'highlighted_roads'                    => null,
			'notes'                                => null,
			'exception_reason'                     => null,
			'created_at'                           => '2030-01-01 00:00:00',
			'updated_at'                           => '2030-01-01 00:00:00',
		);
	}

	/**
	 * @param array<string,mixed>      $input   Request fields.
	 * @param array<string,mixed>|null $current Stored row.
	 * @return array<string,mixed>
	 */
	private function values( array $input, bool $creating, ?array $current = null ): array {
		return ( new ReflectionMethod( Territories::class, 'values' ) )->invoke( null, $input, $creating, 'territory-1', 7, $current ?? array() );
	}
}
