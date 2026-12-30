<?php
/**
 * Territory allocation-cycle and whole-road progress service.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Crypto;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keeps progress attached to one immutable allocation identity. */
final class Territory_Allocation_Cycles {
	public const REST_BODY_MAX_BYTES   = 524288;
	public const HISTORY_DEFAULT_LIMIT = 100;
	public const HISTORY_MAX_LIMIT     = 100;

	private const PAYLOAD_PURPOSE     = 'territory.allocation_cycle.progress';
	private const STATUSES            = array( 'in_progress', 'completed', 'cancelled' );
	private const TYPES               = array( 'service_group', 'midweek_group', 'circuit_overseer' );
	private const PURPOSES            = array( 'field_service', 'convention_campaign', 'memorial_campaign' );
	private const MAX_CURRENT_CYCLES  = 500;
	private const MAX_ROADS           = 500;
	private const MAX_SECTIONS        = 20;
	private const MAX_BOUNDARY_POINTS = 1000;
	private const MAX_POINTS          = 10000;

	/**
	 * Synchronize the current cycle while the caller holds the territory lock.
	 *
	 * Identity includes responsible type, responsible service group, and purpose.
	 * Date-only edits retain the same cycle. Unassignment and identity changes
	 * archive the current row so stale browser requests cannot target a successor.
	 *
	 * @param array<string,mixed> $territory Locked post-write territory row.
	 * @throws \RuntimeException When persisted state or a write is inconsistent.
	 * @throws Domain_Error When completed-cycle dates would conflict.
	 * @return array{id:string,rowVersion:int}|null Current cycle token after synchronization.
	 */
	public static function synchronize_locked( array $territory ): ?array {
		global $wpdb;
		Db::require_transaction();
		$state        = self::territory_state( $territory );
		$territory_id = $state['id'];
		$table        = Tables::name( 'territory_allocation_cycles' );
		Db::clear_error();
		$current = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE territory_id = %s AND current_slot = 1 LIMIT 1 FOR UPDATE', $table, $territory_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The current territory allocation cycle could not be locked.' );
		}

		if ( 'unassigned' === $state['type'] || ! $state['trackable'] ) {
			if ( is_array( $current ) ) {
				self::archive_locked( $current );
			}
			return null;
		}

		if ( is_array( $current ) && ! self::cycle_identity_matches( $current, $state ) ) {
			self::archive_locked( $current );
			$current = null;
		}
		if ( ! is_array( $current ) ) {
			return self::create_locked( $state );
		}

		$status = self::stored_status( $current );
		if ( 'cancelled' === $status ) {
			throw new \RuntimeException( 'A cancelled territory allocation cycle cannot remain current.' );
		}
		$assigned_date = self::stored_date( $current['assigned_date'] ?? null, 'cycle assigned date' );
		$estimated     = self::stored_date( $current['estimated_completion_date'] ?? null, 'cycle estimated completion date' );
		if ( $assigned_date === $state['assignedDate'] && $estimated === $state['estimatedCompletionDate'] ) {
			return self::token( $current );
		}
		if ( 'completed' === $status && $assigned_date !== $state['assignedDate'] ) {
			self::archive_locked( $current );
			return self::create_locked( $state );
		}
		$date_completed = self::stored_date( $current['date_completed'] ?? null, 'cycle completion date' );
		if ( null !== $date_completed && null !== $state['assignedDate'] && $date_completed < $state['assignedDate'] ) {
			throw new Domain_Error( 'The allocation assigned date cannot be after its completion date.', 409, 'allocation_cycle_dates_conflict' );
		}
		$version = self::stored_version( $current );
		$result  = $wpdb->update(
			$table,
			array(
				'assigned_date'             => $state['assignedDate'],
				'estimated_completion_date' => $state['estimatedCompletionDate'],
				'row_version'               => $version + 1,
				'updated_by'                => self::actor_id(),
				'updated_at'                => Input::now(),
			),
			array(
				'id'           => (string) $current['id'],
				'row_version'  => $version,
				'current_slot' => 1,
			),
			array( '%s', '%s', '%d', '%d', '%s' ),
			array( '%s', '%d', '%d' )
		);
		if ( 1 !== $result ) {
			throw new \RuntimeException( 'The territory allocation-cycle dates could not be synchronized.' );
		}
		Security::require_audit(
			'territory.allocation_cycle.schedule_update',
			'territory_allocation_cycle',
			(string) $current['id'],
			$state['groupId'],
			'success',
			array( 'row_version' => $version + 1 )
		);
		return array(
			'id'         => Input::id( $current['id'] ?? null, 'cycleId' ),
			'rowVersion' => $version + 1,
		);
	}

	/**
	 * Return bounded cycle summaries in the manager's static and allocation scope.
	 *
	 * @param string|null $territory_id   Optional territory filter.
	 * @param bool        $include_history Whether one archived-cycle page is included.
	 * @param int         $history_offset  Zero-based archived-cycle offset.
	 * @param int         $history_limit   Archived-cycle page size.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When cycle rows cannot be read safely.
	 * @throws Domain_Error When the bounded result limit is exceeded.
	 */
	public static function summaries(
		?string $territory_id = null,
		bool $include_history = false,
		int $history_offset = 0,
		int $history_limit = self::HISTORY_DEFAULT_LIMIT
	): array {
		return self::dashboard( $territory_id, $include_history, $history_offset, $history_limit )['cycles'];
	}

	/**
	 * Return the progress-dashboard envelope with a site-local completion date.
	 *
	 * @param string|null $territory_id   Optional territory filter.
	 * @param bool        $include_history Whether one archived-cycle page is included.
	 * @param int         $history_offset  Zero-based archived-cycle offset.
	 * @param int         $history_limit   Archived-cycle page size.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the requested page or visible current-cycle count is invalid.
	 */
	public static function dashboard(
		?string $territory_id = null,
		bool $include_history = false,
		int $history_offset = 0,
		int $history_limit = self::HISTORY_DEFAULT_LIMIT
	): array {
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		$territory_id   = null === $territory_id ? null : Input::id( $territory_id, 'territoryId' );
		$history_offset = Input::integer( $history_offset, 0, 2147483647, 'historyOffset' );
		$history_limit  = Input::integer( $history_limit, 1, self::HISTORY_MAX_LIMIT, 'historyLimit' );
		$scope          = self::collection_scope( $territory_id );
		$current        = self::summary_page( $scope, true, 0, self::MAX_CURRENT_CYCLES + 1 );
		if ( count( $current ) > self::MAX_CURRENT_CYCLES ) {
			throw new Domain_Error( 'Current territory allocation cycles exceed the 500-row safety limit.', 409, 'list_limit_exceeded' );
		}
		$history    = $include_history ? self::summary_page( $scope, false, $history_offset, $history_limit ) : array();
		$stats      = self::aggregate_stats( $scope );
		$returned   = count( $history );
		$cycles     = array_merge( $current, $history );
		$pagination = array(
			'historyOffset'      => $history_offset,
			'historyLimit'       => $history_limit,
			'historyReturned'    => $returned,
			'historyTotal'       => $stats['historyCount'],
			'historyHasPrevious' => $history_offset > 0,
			'historyHasMore'     => $history_offset + $returned < $stats['historyCount'],
		);
		Security::require_audit(
			'territory.allocation_cycle.list',
			'territory_allocation_cycle_collection',
			hash( 'sha256', implode( '|', $scope['groups'] ) . ( $scope['global'] ? '|global' : '' ) ),
			null,
			'success',
			array(
				'count'          => count( $cycles ),
				'current_count'  => count( $current ),
				'history_count'  => $returned,
				'history_offset' => $history_offset,
				'history_limit'  => $history_limit,
				'history_total'  => $stats['historyCount'],
			)
		);
		return array(
			'today'      => wp_date( 'Y-m-d' ),
			'cycles'     => $cycles,
			'stats'      => $stats,
			'pagination' => $pagination,
		);
	}

	/**
	 * Build the exact static-territory and cycle-responsibility read scope.
	 *
	 * Congregation-wide managers may retain history for inactive groups, but an
	 * extant non-deleted group record is still required. Partially scoped users
	 * remain limited to their currently active groups.
	 *
	 * @param string|null $territory_id Optional normalized territory filter.
	 * @return array{where:list<string>,args:list<mixed>,groups:list<int>,global:bool}
	 */
	private static function collection_scope( ?string $territory_id ): array {
		$groups = Security::current_user_groups();
		$global = Security::can_all_active_groups( 'clm_manage_territories' );
		if ( $global ) {
			Security::require_all_active_groups( 'clm_manage_territories' );
		} else {
			foreach ( $groups as $group_id ) {
				Security::require_group( $group_id, 'clm_manage_territories' );
			}
		}

		$where = array();
		$args  = array();
		if ( $global ) {
			$where[] = '(c.group_id IS NULL OR (cg.id IS NOT NULL AND cg.deleted_at IS NULL))';
			$where[] = '(t.group_id IS NULL OR (tg.id IS NOT NULL AND tg.deleted_at IS NULL))';
		} elseif ( $groups ) {
			$tokens  = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
			$where[] = "c.group_id IN ({$tokens}) AND cg.active = 1 AND cg.deleted_at IS NULL";
			$args    = array_merge( $args, $groups );
			$where[] = "t.group_id IN ({$tokens}) AND tg.active = 1 AND tg.deleted_at IS NULL";
			$args    = array_merge( $args, $groups );
		} else {
			$where[] = '1 = 0';
		}
		if ( null !== $territory_id ) {
			$where[] = 'c.territory_id = %s';
			$args[]  = $territory_id;
		}
		return array(
			'where'  => $where,
			'args'   => $args,
			'groups' => $groups,
			'global' => $global,
		);
	}

	/**
	 * Read one scalar-only current or archived summary page.
	 *
	 * @param array{where:list<string>,args:list<mixed>,groups:list<int>,global:bool} $scope          Authorized query scope.
	 * @param bool                                                                    $current        Whether current rows are requested.
	 * @param int                                                                     $history_offset Archived-row offset.
	 * @param int                                                                     $limit          Bounded result limit.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When summary rows cannot be read safely.
	 */
	private static function summary_page( array $scope, bool $current, int $history_offset, int $limit ): array {
		global $wpdb;
		$where   = $scope['where'];
		$where[] = $current ? 'c.current_slot = 1' : 'c.current_slot IS NULL';
		if ( $current ) {
			$where[] = "t.status = 'active'";
			$where[] = 't.is_exception = 0';
		}
		$args = array_merge(
			array(
				Tables::name( 'territory_allocation_cycles' ),
				Tables::name( 'territories' ),
				Tables::name( 'groups' ),
				Tables::name( 'groups' ),
				Tables::name( 'territory_map_cards' ),
			),
			$scope['args'],
			array( $limit, $history_offset )
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated scope placeholders are counted and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.id,c.territory_id,c.group_id,c.allocation_type,c.allocation_purpose,'
				. 'c.assigned_date,c.estimated_completion_date,c.status,c.date_completed,c.current_slot,'
				. 'c.source_revision,c.road_count,c.worked_road_count,c.partial_road_count,c.row_version,c.created_at,c.updated_at,'
				. 't.number territory_number,t.locality territory_locality,t.territory_type,'
				. "CASE WHEN c.current_slot = 1 AND c.status = 'in_progress' AND m.territory_id IS NOT NULL THEN 1 ELSE 0 END has_map_card"
				. ' FROM %i c INNER JOIN %i t ON t.id = c.territory_id'
				. ' LEFT JOIN %i cg ON cg.id = c.group_id LEFT JOIN %i tg ON tg.id = t.group_id'
				. ' LEFT JOIN %i m ON m.territory_id = t.id AND m.group_id <=> t.group_id WHERE '
				. implode( ' AND ', $where )
				. ( $current ? ' ORDER BY t.number,c.id' : ' ORDER BY c.assigned_date DESC,c.created_at DESC,c.id DESC' )
				. ' LIMIT %d OFFSET %d',
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Territory allocation-cycle summaries could not be read.' );
		}
		return array_map( array( self::class, 'shape_summary' ), $rows );
	}

	/**
	 * Aggregate all authorized visible cycles independently of the history page.
	 *
	 * @param array{where:list<string>,args:list<mixed>,groups:list<int>,global:bool} $scope Authorized query scope.
	 * @return array<string,int>
	 * @throws \RuntimeException When aggregate statistics cannot be read safely.
	 */
	private static function aggregate_stats( array $scope ): array {
		global $wpdb;
		$where   = $scope['where'];
		$where[] = "(c.current_slot IS NULL OR (t.status = 'active' AND t.is_exception = 0))";
		$args    = array_merge(
			array(
				Tables::name( 'territory_allocation_cycles' ),
				Tables::name( 'territories' ),
				Tables::name( 'groups' ),
				Tables::name( 'groups' ),
			),
			$scope['args']
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated scope placeholders are counted and every value remains a prepare argument.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) cycle_count,'
				. 'COALESCE(SUM(CASE WHEN c.current_slot = 1 THEN 1 ELSE 0 END),0) current_count,'
				. 'COALESCE(SUM(CASE WHEN c.current_slot IS NULL THEN 1 ELSE 0 END),0) history_count,'
				. "COALESCE(SUM(CASE WHEN c.status = 'in_progress' THEN 1 ELSE 0 END),0) in_progress_count,"
				. "COALESCE(SUM(CASE WHEN c.status = 'completed' THEN 1 ELSE 0 END),0) completed_count,"
				. "COALESCE(SUM(CASE WHEN c.status = 'cancelled' THEN 1 ELSE 0 END),0) cancelled_count,"
				. 'COALESCE(SUM(c.road_count),0) road_count,COALESCE(SUM(c.worked_road_count),0) worked_road_count,'
				. 'COALESCE(SUM(c.partial_road_count),0) partial_road_count'
				. ' FROM %i c INNER JOIN %i t ON t.id = c.territory_id'
				. ' LEFT JOIN %i cg ON cg.id = c.group_id LEFT JOIN %i tg ON tg.id = t.group_id WHERE '
				. implode( ' AND ', $where ),
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $row ) ) {
			throw new \RuntimeException( 'Territory allocation-cycle statistics could not be read.' );
		}
		$stats = array(
			'count'            => self::aggregate_integer( $row['cycle_count'] ?? null, 'cycle count' ),
			'currentCount'     => self::aggregate_integer( $row['current_count'] ?? null, 'current cycle count' ),
			'historyCount'     => self::aggregate_integer( $row['history_count'] ?? null, 'history cycle count' ),
			'inProgressCount'  => self::aggregate_integer( $row['in_progress_count'] ?? null, 'in-progress cycle count' ),
			'completedCount'   => self::aggregate_integer( $row['completed_count'] ?? null, 'completed cycle count' ),
			'cancelledCount'   => self::aggregate_integer( $row['cancelled_count'] ?? null, 'cancelled cycle count' ),
			'roadCount'        => self::aggregate_integer( $row['road_count'] ?? null, 'road count' ),
			'workedRoadCount'  => self::aggregate_integer( $row['worked_road_count'] ?? null, 'worked road count' ),
			'partialRoadCount' => self::aggregate_integer( $row['partial_road_count'] ?? null, 'partial road count' ),
		);
		if (
			$stats['count'] !== $stats['currentCount'] + $stats['historyCount']
			|| $stats['count'] !== $stats['inProgressCount'] + $stats['completedCount'] + $stats['cancelledCount']
			|| $stats['workedRoadCount'] + $stats['partialRoadCount'] > $stats['roadCount']
		) {
			throw new \RuntimeException( 'Territory allocation-cycle statistics are inconsistent.' );
		}
		return $stats;
	}

	/**
	 * Normalize a non-negative SQL aggregate without narrowing it to a page bound.
	 *
	 * @param mixed  $value Persisted aggregate value.
	 * @param string $field Internal field label.
	 * @throws \RuntimeException When the aggregate is not a non-negative integer.
	 */
	private static function aggregate_integer( mixed $value, string $field ): int {
		$number = filter_var( $value, FILTER_VALIDATE_INT );
		if ( ! is_int( $number ) || $number < 0 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field labels are fixed call-site literals.
			throw new \RuntimeException( 'The stored ' . $field . ' is invalid.' );
		}
		return $number;
	}

	/**
	 * Reveal one cycle, its saved source snapshot, and worked-road identifiers.
	 *
	 * @param string $id Allocation-cycle identifier.
	 * @return array<string,mixed>
	 */
	public static function detail( string $id ): array {
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		$row = self::joined_row( Input::id( $id ) );
		self::authorize_row( $row );
		$payload                  = self::payload_from_row( $row );
		$stored_source            = $payload['source'];
		$live_source_readable     = self::live_source_readable( $row );
		$live_source              = $live_source_readable ? Territory_Map_Cards::progress_source( (string) $row['territory_id'] ) : null;
		$source                   = null !== $stored_source ? $stored_source : $live_source;
		$source_change            = $live_source_readable && null !== $stored_source
			&& ( null === $live_source || ! hash_equals( (string) $stored_source['revision'], (string) $live_source['revision'] ) );
		$item                     = self::shape_summary( $row );
		$road_count               = null === $source ? 0 : count( $source['roads'] );
		$worked_count             = count( $payload['workedRoadIds'] );
		$partial_count            = count( $payload['partialRoadIds'] );
		$item['source']           = $source;
		$item['sourceRevision']   = null === $source ? null : $source['revision'];
		$item['workedRoadIds']    = $payload['workedRoadIds'];
		$item['partialRoadIds']   = $payload['partialRoadIds'];
		$item['sourceChanged']    = $live_source_readable ? $source_change : null;
		$item['sourceRefresh']    = $source_change && null !== $stored_source && null !== $live_source
			? self::source_refresh_summary( $stored_source, $live_source, $payload['workedRoadIds'], $payload['partialRoadIds'] )
			: null;
		$item['hasMapCard']       = null !== $live_source;
		$item['sourceBound']      = null !== $stored_source;
		$item['roadCount']        = $road_count;
		$item['workedRoadCount']  = $worked_count;
		$item['partialRoadCount'] = $partial_count;
		$item['progressPercent']  = 0 === $road_count ? 0 : (int) round( ( $worked_count / $road_count ) * 100 );
		Security::require_audit(
			'territory.progress.reveal',
			'territory_allocation_cycle',
			(string) $row['id'],
			self::stored_group( $row['group_id'] ?? null, 'cycle group' ),
			'success',
			array(
				'road_count'         => $road_count,
				'worked_road_count'  => $worked_count,
				'partial_road_count' => $partial_count,
				'row_version'        => (int) $row['row_version'],
			)
		);
		return $item;
	}

	/**
	 * Replace an open allocation's captured map with the exact latest saved S-12.
	 *
	 * Progress is retained only for exact semantic road identities, with point order
	 * treated direction-independently. A changed road is deliberately treated as
	 * removed plus added so an old Worked mark cannot silently carry onto different
	 * geometry. If that would discard a Worked or Partially worked mark, the refresh
	 * fails closed; the manager can first return those affected roads to Not worked
	 * on the captured source.
	 *
	 * @param string              $id    Allocation-cycle identifier.
	 * @param array<string,mixed> $input Exact versioned source-refresh request.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the request is stale, unsafe, or no longer current.
	 */
	public static function refresh_source( string $id, array $input ): array {
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		Input::assert_exact_keys( $input, array( 'expectedVersion', 'sourceRevision', 'targetSourceRevision' ), 'progress source refresh' );
		$expected        = Input::integer( $input['expectedVersion'] ?? null, 1, 2147483647, 'expectedVersion' );
		$source_revision = self::requested_source_revision( $input['sourceRevision'] ?? null );
		$target_revision = self::requested_source_revision( $input['targetSourceRevision'] ?? null );
		if ( null === $source_revision || null === $target_revision ) {
			throw new Domain_Error( 'Both captured and latest map-source revisions are required.', 400, 'invalid_request' );
		}
		self::with_locked_current(
			Input::id( $id ),
			$expected,
			static function ( array $cycle ) use ( $expected, $source_revision, $target_revision ): void {
				global $wpdb;
				if ( 'in_progress' !== self::stored_status( $cycle ) ) {
					throw new Domain_Error( 'Completed or cancelled territory progress is read-only.', 409, 'allocation_cycle_not_open' );
				}
				$payload = self::payload_from_row( $cycle );
				$source  = self::matching_progress_source( $payload['source'], $source_revision );
				$latest  = Territory_Map_Cards::progress_source_for_locked_allocation_sync( (string) $cycle['territory_id'] );
				if ( null === $latest ) {
					throw new Domain_Error( 'The latest saved S-12 card is unavailable. The captured progress source was kept.', 409, 'progress_latest_map_required' );
				}
				if ( ! hash_equals( (string) $latest['revision'], $target_revision ) ) {
					throw new Domain_Error( 'The S-12 card changed again. Reload the allocation before updating its roads.', 409, 'progress_latest_source_changed' );
				}
				if ( hash_equals( (string) $source['revision'], (string) $latest['revision'] ) ) {
					throw new Domain_Error( 'This allocation already uses the latest saved S-12 card.', 409, 'progress_source_already_current' );
				}

				$reconciliation = self::source_refresh_reconciliation( $source, $latest, $payload['workedRoadIds'], $payload['partialRoadIds'] );
				$summary        = $reconciliation['summary'];
				if ( $summary['workedRemovedCount'] > 0 || $summary['partialRemovedCount'] > 0 ) {
					throw new Domain_Error(
						'Updating the S-12 source would remove saved road progress. Return the affected old roads to Not worked, save, and try again.',
						409,
						'progress_source_refresh_would_discard_marks'
					);
				}
				$worked  = self::canonical_progress_ids(
					self::translated_progress_ids( $payload['workedRoadIds'], $reconciliation['roadIdMap'] ),
					$latest,
					'workedRoadIds'
				);
				$partial = self::canonical_progress_ids(
					self::translated_progress_ids( $payload['partialRoadIds'], $reconciliation['roadIdMap'] ),
					$latest,
					'partialRoadIds'
				);
				self::assert_progress_sets_disjoint( $worked, $partial );
				$next     = array(
					'version'        => 2,
					'source'         => $latest,
					'workedRoadIds'  => $worked,
					'partialRoadIds' => $partial,
				);
				$group_id = self::stored_group( $cycle['group_id'] ?? null, 'cycle group' );
				$result   = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET source_revision = %s,progress_payload_encrypted = %s,road_count = %d,worked_road_count = %d,partial_road_count = %d,'
						. 'row_version = row_version + 1,key_id = %s,updated_by = %d,updated_at = %s'
						. ' WHERE id = %s AND row_version = %d AND current_slot = 1 AND status = %s',
						Tables::name( 'territory_allocation_cycles' ),
						$latest['revision'],
						Security::encrypt_json( $next, self::PAYLOAD_PURPOSE, (string) $cycle['id'], $group_id ),
						count( $latest['roads'] ),
						count( $worked ),
						count( $partial ),
						Crypto::key_id(),
						self::actor_id(),
						Input::now(),
						(string) $cycle['id'],
						$expected,
						'in_progress'
					)
				);
				if ( 1 !== $result ) {
					throw new Domain_Error( 'Territory progress changed while its S-12 source was being updated.', 409, 'allocation_cycle_changed' );
				}
				Security::require_audit(
					'territory.progress.source_refresh',
					'territory_allocation_cycle',
					(string) $cycle['id'],
					$group_id,
					'success',
					array(
						'previous_road_count'   => $summary['currentRoadCount'],
						'road_count'            => $summary['latestRoadCount'],
						'unchanged_road_count'  => $summary['unchangedRoadCount'],
						'added_road_count'      => $summary['addedRoadCount'],
						'removed_road_count'    => $summary['removedRoadCount'],
						'worked_road_count'     => count( $worked ),
						'partial_road_count'    => count( $partial ),
						'worked_marks_removed'  => 0,
						'partial_marks_removed' => 0,
						'row_version'           => $expected + 1,
					)
				);
			}
		);
		return self::detail( $id );
	}

	/**
	 * Whether a detail read may compare history with the territory's live card.
	 *
	 * A congregation-wide manager may retain an immutable historical snapshot for
	 * an inactive non-deleted group. The ordinary live-card reader intentionally
	 * requires active scope, so omit only that comparison instead of making the
	 * already-authorized historical detail unreachable.
	 *
	 * @param array<string,mixed> $row Joined allocation-cycle row.
	 */
	private static function live_source_readable( array $row ): bool {
		if ( 'in_progress' !== self::stored_status( $row ) || 1 !== (int) ( $row['current_slot'] ?? 0 ) ) {
			return false;
		}
		$group_id = self::stored_group( $row['territory_group_id'] ?? null, 'territory group' );
		return null === $group_id || 1 === (int) ( $row['territory_group_active'] ?? 0 );
	}

	/**
	 * Replace the complete set of worked whole-road identifiers.
	 *
	 * @param string              $id    Allocation-cycle identifier.
	 * @param array<string,mixed> $input Exact progress replacement request.
	 * @return array<string,mixed>
	 */
	public static function update_progress( string $id, array $input ): array {
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		$has_partial = array_key_exists( 'partialRoadIds', $input );
		Input::assert_exact_keys(
			$input,
			$has_partial
				? array( 'expectedVersion', 'sourceRevision', 'workedRoadIds', 'partialRoadIds' )
				: array( 'expectedVersion', 'sourceRevision', 'workedRoadIds' ),
			'progress update'
		);
		$expected          = Input::integer( $input['expectedVersion'] ?? null, 1, 2147483647, 'expectedVersion' );
		$requested_worked  = self::requested_road_ids( $input['workedRoadIds'] ?? null, 'workedRoadIds' );
		$requested_partial = $has_partial ? self::requested_road_ids( $input['partialRoadIds'] ?? null, 'partialRoadIds' ) : null;
		$source_revision   = self::requested_source_revision( $input['sourceRevision'] ?? null );
		self::with_locked_current(
			Input::id( $id ),
			$expected,
			static function ( array $cycle ) use ( $requested_worked, $requested_partial, $has_partial, $source_revision, $expected ): void {
				global $wpdb;
				if ( 'in_progress' !== self::stored_status( $cycle ) ) {
					throw new Domain_Error( 'Completed or cancelled territory progress is read-only.', 409, 'allocation_cycle_not_open' );
				}
				$payload = self::payload_from_row( $cycle );
				$source  = $payload['source'];
				if ( null === $source ) {
					$source = Territory_Map_Cards::progress_source( (string) $cycle['territory_id'] );
				}
				$source = self::matching_progress_source( $source, $source_revision );
				if ( ! $has_partial && $payload['partialRoadIds'] ) {
					throw new Domain_Error(
						'Reload this page before saving road progress that includes partially worked roads.',
						409,
						'progress_client_outdated'
					);
				}
				$worked  = self::canonical_worked_ids( $requested_worked, $source );
				$partial = self::canonical_progress_ids( $requested_partial ?? array(), $source, 'partialRoadIds' );
				self::assert_progress_sets_disjoint( $worked, $partial );
				$next             = array(
					'version'        => 2,
					'source'         => $source,
					'workedRoadIds'  => $worked,
					'partialRoadIds' => $partial,
				);
				$previous_worked  = $payload['workedRoadIds'];
				$previous_partial = $payload['partialRoadIds'];
				$group_id         = self::stored_group( $cycle['group_id'] ?? null, 'cycle group' );
				$result           = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET source_revision = %s,progress_payload_encrypted = %s,road_count = %d,worked_road_count = %d,partial_road_count = %d,'
						. 'row_version = row_version + 1,key_id = %s,updated_by = %d,updated_at = %s'
						. ' WHERE id = %s AND row_version = %d AND current_slot = 1 AND status = %s',
						Tables::name( 'territory_allocation_cycles' ),
						$source['revision'],
						Security::encrypt_json( $next, self::PAYLOAD_PURPOSE, (string) $cycle['id'], $group_id ),
						count( $source['roads'] ),
						count( $worked ),
						count( $partial ),
						Crypto::key_id(),
						self::actor_id(),
						Input::now(),
						(string) $cycle['id'],
						$expected,
						'in_progress'
					)
				);
				if ( 1 !== $result ) {
					throw new Domain_Error( 'Territory progress changed while it was being edited.', 409, 'allocation_cycle_changed' );
				}
				Security::require_audit(
					'territory.progress.update',
					'territory_allocation_cycle',
					(string) $cycle['id'],
					$group_id,
					'success',
					array(
						'added_count'           => count( array_diff( $worked, $previous_worked ) ),
						'removed_count'         => count( array_diff( $previous_worked, $worked ) ),
						'partial_added_count'   => count( array_diff( $partial, $previous_partial ) ),
						'partial_removed_count' => count( array_diff( $previous_partial, $partial ) ),
						'road_count'            => count( $source['roads'] ),
						'worked_road_count'     => count( $worked ),
						'partial_road_count'    => count( $partial ),
						'row_version'           => $expected + 1,
					)
				);
			}
		);
		return self::detail( $id );
	}

	/**
	 * Mark the current allocation cycle complete without unassigning its card.
	 *
	 * @param string              $id    Allocation-cycle identifier.
	 * @param array<string,mixed> $input Exact completion request.
	 * @return array<string,mixed>
	 */
	public static function complete( string $id, array $input ): array {
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		Input::assert_exact_keys( $input, array( 'expectedVersion', 'dateCompleted', 'confirmIncomplete', 'sourceRevision' ), 'cycle completion' );
		$expected           = Input::integer( $input['expectedVersion'] ?? null, 1, 2147483647, 'expectedVersion' );
		$completed          = Input::date( $input['dateCompleted'] ?? null, 'dateCompleted' );
		$confirm_incomplete = Input::boolean( $input['confirmIncomplete'] ?? null, 'confirmIncomplete' );
		$source_revision    = self::requested_source_revision( $input['sourceRevision'] ?? null );
		self::with_locked_current(
			Input::id( $id ),
			$expected,
			static function ( array $cycle ) use ( $expected, $completed, $confirm_incomplete, $source_revision ): void {
				global $wpdb;
				self::assert_cycle_completable( $cycle, $completed );
				$status   = self::stored_status( $cycle );
				$group_id = self::stored_group( $cycle['group_id'] ?? null, 'cycle group' );
				$actor_id = self::actor_id();
				if ( 'completed' === $status ) {
					$result = $wpdb->query(
						$wpdb->prepare(
							'UPDATE %i SET date_completed = %s,row_version = row_version + 1,updated_by = %d,updated_at = %s'
							. ' WHERE id = %s AND row_version = %d AND current_slot = 1 AND status = %s',
							Tables::name( 'territory_allocation_cycles' ),
							$completed,
							$actor_id,
							Input::now(),
							(string) $cycle['id'],
							$expected,
							'completed'
						)
					);
					$action = 'territory.allocation_cycle.completion_date_correct';
				} else {
					$payload = self::payload_from_row( $cycle );
					if ( null !== $payload['source'] ) {
						$latest = Territory_Map_Cards::progress_source_for_locked_allocation_sync( (string) $cycle['territory_id'] );
						if ( null === $latest ) {
							throw new Domain_Error(
								'Restore and review the latest saved S-12 card before completing this allocation.',
								409,
								'progress_latest_map_required'
							);
						}
						if ( ! hash_equals( (string) $payload['source']['revision'], (string) $latest['revision'] ) ) {
							throw new Domain_Error(
								'Update this allocation from the latest S-12 card before completing it.',
								409,
								'progress_source_refresh_required'
							);
						}
					}
					$snapshot = self::terminal_progress_snapshot( $cycle );
					if ( $snapshot['sourceRevision'] !== $source_revision ) {
						throw new Domain_Error(
							'The saved map source changed while completion was being confirmed.',
							409,
							'progress_source_changed'
						);
					}
					if ( $snapshot['workedRoadCount'] < $snapshot['roadCount'] && ! $confirm_incomplete ) {
						throw new Domain_Error(
							'Confirm that this assignment should be completed with roads still unmarked.',
							409,
							'incomplete_progress_confirmation_required'
						);
					}
					$values = array_merge(
						array(
							'status'         => 'completed',
							'date_completed' => $completed,
							'row_version'    => $expected + 1,
							'completed_by'   => $actor_id,
							'updated_by'     => $actor_id,
							'updated_at'     => Input::now(),
						),
						$snapshot['values']
					);
					$result = $wpdb->update(
						Tables::name( 'territory_allocation_cycles' ),
						$values,
						array(
							'id'           => (string) $cycle['id'],
							'row_version'  => $expected,
							'current_slot' => 1,
							'status'       => 'in_progress',
						),
						array_merge( array( '%s', '%s', '%d', '%d', '%d', '%s' ), $snapshot['formats'] ),
						array( '%s', '%d', '%d', '%s' )
					);
					$action = 'territory.allocation_cycle.complete';
				}
				if ( 1 !== $result ) {
					throw new Domain_Error( 'The allocation cycle changed before its completion could be saved.', 409, 'allocation_cycle_changed' );
				}
				Security::require_audit(
					$action,
					'territory_allocation_cycle',
					(string) $cycle['id'],
					$group_id,
					'success',
					array(
						'status'      => 'completed',
						'row_version' => $expected + 1,
					)
				);
			}
		);
		return self::detail( $id );
	}

	/**
	 * Reopen the still-current completed allocation cycle.
	 *
	 * @param string              $id    Allocation-cycle identifier.
	 * @param array<string,mixed> $input Exact reopen request.
	 * @return array<string,mixed>
	 */
	public static function reopen( string $id, array $input ): array {
		Security::require_cap( 'clm_manage_territories' );
		Security::require_browser_session();
		Input::assert_exact_keys( $input, array( 'expectedVersion' ), 'cycle reopen' );
		$expected = Input::integer( $input['expectedVersion'] ?? null, 1, 2147483647, 'expectedVersion' );
		self::with_locked_current(
			Input::id( $id ),
			$expected,
			static function ( array $cycle ) use ( $expected ): void {
				global $wpdb;
				if ( 'completed' !== self::stored_status( $cycle ) ) {
					throw new Domain_Error( 'Only a completed allocation cycle can be reopened.', 409, 'allocation_cycle_not_completed' );
				}
				$group_id = self::stored_group( $cycle['group_id'] ?? null, 'cycle group' );
				$result   = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET status = %s,date_completed = NULL,row_version = row_version + 1,completed_by = NULL,updated_by = %d,updated_at = %s'
						. ' WHERE id = %s AND row_version = %d AND current_slot = 1 AND status = %s',
						Tables::name( 'territory_allocation_cycles' ),
						'in_progress',
						self::actor_id(),
						Input::now(),
						(string) $cycle['id'],
						$expected,
						'completed'
					)
				);
				if ( 1 !== $result ) {
					throw new Domain_Error( 'The allocation cycle changed before it could be reopened.', 409, 'allocation_cycle_changed' );
				}
				Security::require_audit(
					'territory.allocation_cycle.reopen',
					'territory_allocation_cycle',
					(string) $cycle['id'],
					$group_id,
					'success',
					array(
						'status'      => 'in_progress',
						'row_version' => $expected + 1,
					)
				);
			}
		);
		return self::detail( $id );
	}

	/**
	 * Check any cycle history while the caller holds the territory lock.
	 *
	 * @param string $territory_id Territory identifier.
	 * @throws \LogicException When called outside a managed transaction.
	 * @throws \RuntimeException When cycle history cannot be checked safely.
	 */
	public static function locked_history_exists( string $territory_id ): bool {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Territory allocation-cycle history must be checked in a managed transaction.' );
		}
		$territory_id = Input::id( $territory_id, 'territoryId' );
		Db::clear_error();
		$reference = $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE territory_id = %s LIMIT 1 FOR UPDATE', Tables::name( 'territory_allocation_cycles' ), $territory_id )
		);
		if ( Db::has_error() || false === $reference ) {
			throw new \RuntimeException( 'Territory allocation-cycle history could not be verified safely.' );
		}
		return null !== $reference;
	}

	/**
	 * Create one encrypted current cycle from canonical territory state.
	 *
	 * @param array<string,mixed> $state Canonical allocation state.
	 * @return array{id:string,rowVersion:int} Created cycle token.
	 */
	private static function create_locked( array $state ): array {
		global $wpdb;
		$source   = Territory_Map_Cards::progress_source_for_locked_allocation_sync( $state['id'] );
		$id       = Input::uuid();
		$group_id = $state['groupId'];
		$now      = Input::now();
		$payload  = array(
			'version'        => 2,
			'source'         => $source,
			'workedRoadIds'  => array(),
			'partialRoadIds' => array(),
		);
		Db::assert_write(
			$wpdb->insert(
				Tables::name( 'territory_allocation_cycles' ),
				array(
					'id'                         => $id,
					'territory_id'               => $state['id'],
					'group_id'                   => $group_id,
					'allocation_type'            => $state['type'],
					'allocation_purpose'         => $state['purpose'],
					'assigned_date'              => $state['assignedDate'],
					'estimated_completion_date'  => $state['estimatedCompletionDate'],
					'status'                     => 'in_progress',
					'date_completed'             => null,
					'current_slot'               => 1,
					'source_revision'            => null === $source ? null : $source['revision'],
					'progress_payload_encrypted' => Security::encrypt_json( $payload, self::PAYLOAD_PURPOSE, $id, $group_id ),
					'road_count'                 => null === $source ? 0 : count( $source['roads'] ),
					'worked_road_count'          => 0,
					'partial_road_count'         => 0,
					'row_version'                => 1,
					'key_id'                     => Crypto::key_id(),
					'created_by'                 => self::actor_id(),
					'updated_by'                 => self::actor_id(),
					'completed_by'               => null,
					'created_at'                 => $now,
					'updated_at'                 => $now,
				)
			)
		);
		Security::require_audit(
			'territory.allocation_cycle.create',
			'territory_allocation_cycle',
			$id,
			$group_id,
			'success',
			array(
				'status'      => 'in_progress',
				'road_count'  => null === $source ? 0 : count( $source['roads'] ),
				'row_version' => 1,
			)
		);
		return array(
			'id'         => $id,
			'rowVersion' => 1,
		);
	}

	/**
	 * Freeze an unbound cycle against the authoritative card before it terminates.
	 *
	 * A null source remains explicit when no saved card exists. Terminal detail
	 * reads never consult a future live card, so either result is immutable after
	 * the transition commits.
	 *
	 * @param array<string,mixed> $cycle Locked current cycle.
	 * @return array{sourceRevision:?string,roadCount:int,workedRoadCount:int,partialRoadCount:int,values:array<string,mixed>,formats:list<string>}
	 */
	private static function terminal_progress_snapshot( array $cycle ): array {
		$payload = self::payload_from_row( $cycle );
		$source  = $payload['source'];
		$values  = array();
		$formats = array();
		if ( null === $source ) {
			$source = Territory_Map_Cards::progress_source_for_locked_allocation_sync( Input::id( $cycle['territory_id'] ?? null, 'territoryId' ) );
			if ( null !== $source ) {
				$group_id = self::stored_group( $cycle['group_id'] ?? null, 'cycle group' );
				$next     = array(
					'version'        => 2,
					'source'         => $source,
					'workedRoadIds'  => $payload['workedRoadIds'],
					'partialRoadIds' => $payload['partialRoadIds'],
				);
				$values   = array(
					'source_revision'            => $source['revision'],
					'progress_payload_encrypted' => Security::encrypt_json( $next, self::PAYLOAD_PURPOSE, (string) $cycle['id'], $group_id ),
					'road_count'                 => count( $source['roads'] ),
					'worked_road_count'          => count( $payload['workedRoadIds'] ),
					'partial_road_count'         => count( $payload['partialRoadIds'] ),
					'key_id'                     => Crypto::key_id(),
				);
				$formats  = array( '%s', '%s', '%d', '%d', '%d', '%s' );
			}
		}
		return array(
			'sourceRevision'   => null === $source ? null : (string) $source['revision'],
			'roadCount'        => null === $source ? 0 : count( $source['roads'] ),
			'workedRoadCount'  => count( $payload['workedRoadIds'] ),
			'partialRoadCount' => count( $payload['partialRoadIds'] ),
			'values'           => $values,
			'formats'          => $formats,
		);
	}

	/**
	 * Shape a cycle token from an already validated current row.
	 *
	 * @param array<string,mixed> $cycle Current cycle row.
	 * @return array{id:string,rowVersion:int}
	 */
	private static function token( array $cycle ): array {
		return array(
			'id'         => Input::id( $cycle['id'] ?? null, 'cycleId' ),
			'rowVersion' => self::stored_version( $cycle ),
		);
	}

	/**
	 * Archive a locked current cycle without deleting its progress.
	 *
	 * @param array<string,mixed> $cycle Locked current cycle.
	 * @throws \RuntimeException When the compare-and-swap update fails.
	 */
	private static function archive_locked( array $cycle ): void {
		global $wpdb;
		$status      = self::stored_status( $cycle );
		$next_status = 'in_progress' === $status ? 'cancelled' : $status;
		$version     = self::stored_version( $cycle );
		$group_id    = self::stored_group( $cycle['group_id'] ?? null, 'cycle group' );
		$snapshot    = 'in_progress' === $status
			? self::terminal_progress_snapshot( $cycle )
			: array(
				'values'  => array(),
				'formats' => array(),
			);
		$values      = array_merge(
			array(
				'status'       => $next_status,
				'current_slot' => null,
				'row_version'  => $version + 1,
				'updated_by'   => self::actor_id(),
				'updated_at'   => Input::now(),
			),
			$snapshot['values']
		);
		$result      = $wpdb->update(
			Tables::name( 'territory_allocation_cycles' ),
			$values,
			array(
				'id'           => (string) $cycle['id'],
				'row_version'  => $version,
				'current_slot' => 1,
			),
			array_merge( array( '%s', '%d', '%d', '%d', '%s' ), $snapshot['formats'] ),
			array( '%s', '%d', '%d' )
		);
		if ( 1 !== $result ) {
			throw new \RuntimeException( 'The previous territory allocation cycle could not be archived.' );
		}
		Security::require_audit(
			'in_progress' === $status ? 'territory.allocation_cycle.cancel' : 'territory.allocation_cycle.archive',
			'territory_allocation_cycle',
			(string) $cycle['id'],
			$group_id,
			'success',
			array(
				'status'      => $next_status,
				'row_version' => $version + 1,
			)
		);
	}

	/**
	 * Execute a mutation after group, territory, and cycle locks and reauthorization.
	 *
	 * @param string   $id               Allocation-cycle identifier.
	 * @param int      $expected_version Expected optimistic-lock version.
	 * @param callable $mutation         Mutation executed under locks.
	 */
	private static function with_locked_current( string $id, int $expected_version, callable $mutation ): void {
		global $wpdb;
		$preflight = self::joined_row( $id );
		self::authorize_row( $preflight );
		$territory_id             = Input::id( $preflight['territory_id'] ?? null, 'territoryId' );
		$expected_territory_group = self::stored_group( $preflight['territory_group_id'] ?? null, 'territory group' );
		$groups                   = array_values(
			array_unique(
				array_filter(
					array(
						$expected_territory_group,
						self::stored_group( $preflight['group_id'] ?? null, 'cycle group' ),
					),
					static fn( mixed $group_id ): bool => is_int( $group_id ) && $group_id > 0
				)
			)
		);
		sort( $groups, SORT_NUMERIC );
		Db::transaction(
			static function () use ( $id, $territory_id, $expected_version, $expected_territory_group, $mutation, $groups ): void {
				foreach ( $groups as $group_id ) {
					Security::lock_active_group_for_write( $group_id, 'clm_manage_territories' );
				}
				$territory              = self::locked_territory( $territory_id );
				$locked_territory_group = self::stored_group( $territory['group_id'] ?? null, 'territory group' );
				if ( $locked_territory_group !== $expected_territory_group ) {
					throw new Domain_Error( 'The territory group changed while progress was being edited. Retry the update.', 409, 'territory_group_changed' );
				}
				Security::require_scope( $locked_territory_group, 'clm_manage_territories' );
				$preflight = self::joined_row( $id, true );
				self::authorize_row( $preflight );
				if ( null === ( $preflight['current_slot'] ?? null ) || 1 !== (int) $preflight['current_slot'] ) {
					throw new Domain_Error( 'This allocation cycle is no longer current.', 409, 'allocation_cycle_not_current' );
				}
				if ( self::stored_version( $preflight ) !== $expected_version ) {
					throw new Domain_Error( 'The allocation cycle changed while it was being edited.', 409, 'allocation_cycle_changed' );
				}
				$state = self::territory_state( $territory );
				if ( ! self::cycle_identity_matches( $preflight, $state ) ) {
					throw new Domain_Error( 'Territory responsibility changed while progress was being edited.', 409, 'allocation_cycle_not_current' );
				}
				if ( 'active' !== (string) ( $territory['status'] ?? '' ) || 0 !== (int) ( $territory['is_exception'] ?? 0 ) ) {
					throw new Domain_Error( 'Only an active, non-exception territory can record progress.', 409, 'territory_not_editable' );
				}
				$mutation( $preflight, $territory );
			}
		);
	}

	/**
	 * Lock one territory by identifier.
	 *
	 * @param string $territory_id Territory identifier.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the territory cannot be locked.
	 * @throws Domain_Error When the territory does not exist.
	 */
	private static function locked_territory( string $territory_id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1 FOR UPDATE', Tables::name( 'territories' ), $territory_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory for allocation progress could not be locked.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Territory not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Load a cycle joined to its territory, optionally locking the cycle row.
	 *
	 * @param string $id         Allocation-cycle identifier.
	 * @param bool   $for_update Whether to request a current-write lock.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the joined row cannot be read.
	 * @throws Domain_Error When the cycle does not exist.
	 */
	private static function joined_row( string $id, bool $for_update = false ): array {
		global $wpdb;
		Db::clear_error();
		$sql = 'SELECT c.*,t.group_id territory_group_id,t.number territory_number,t.locality territory_locality,t.territory_type,'
			. 'cg.id cycle_group_record_id,cg.active cycle_group_active,cg.deleted_at cycle_group_deleted_at,'
			. 'tg.id territory_group_record_id,tg.active territory_group_active,tg.deleted_at territory_group_deleted_at'
			. ' FROM %i c INNER JOIN %i t ON t.id = c.territory_id'
			. ' LEFT JOIN %i cg ON cg.id = c.group_id LEFT JOIN %i tg ON tg.id = t.group_id'
			. ' WHERE c.id = %s LIMIT 1'
			. ( $for_update ? ' FOR UPDATE' : '' );
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql contains fixed placeholders plus an allowlisted lock suffix.
				$sql,
				Tables::name( 'territory_allocation_cycles' ),
				Tables::name( 'territories' ),
				Tables::name( 'groups' ),
				Tables::name( 'groups' ),
				$id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory allocation cycle could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Territory allocation cycle not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Require both static territory scope and responsible allocation scope.
	 *
	 * @param array<string,mixed> $row Joined allocation-cycle row.
	 */
	private static function authorize_row( array $row ): void {
		$groups           = Security::current_user_groups();
		$has_global_scope = Security::can_all_active_groups( 'clm_manage_territories' );
		if ( $has_global_scope ) {
			Security::require_all_active_groups( 'clm_manage_territories' );
		}
		self::authorize_group_reference( $row, 'territory', 'territory_group_id', $groups, $has_global_scope );
		self::authorize_group_reference( $row, 'cycle', 'group_id', $groups, $has_global_scope );
	}

	/**
	 * Authorize one nullable joined group reference for a history read.
	 *
	 * @param array<string,mixed> $row       Joined allocation-cycle row.
	 * @param string              $prefix    Joined metadata prefix.
	 * @param string              $group_key Referencing group column.
	 * @param array<int>          $groups           Current active user scopes.
	 * @param bool                $has_global_scope Whether all active groups are covered.
	 * @throws Domain_Error When the reference is outside readable history scope.
	 */
	private static function authorize_group_reference(
		array $row,
		string $prefix,
		string $group_key,
		array $groups,
		bool $has_global_scope
	): void {
		$group_id = self::stored_group( $row[ $group_key ] ?? null, $prefix . ' group' );
		if ( null === $group_id ) {
			if ( $has_global_scope ) {
				return;
			}
			throw new Domain_Error( 'You are not allowed to access this group.', 403, 'group_forbidden' );
		}
		$record_id = self::stored_group( $row[ $prefix . '_group_record_id' ] ?? null, $prefix . ' group record' );
		$deleted   = $row[ $prefix . '_group_deleted_at' ] ?? null;
		if ( $record_id !== $group_id || ( null !== $deleted && '' !== $deleted ) ) {
			throw new Domain_Error( 'You are not allowed to access this group.', 403, 'group_forbidden' );
		}
		if ( $has_global_scope ) {
			return;
		}
		if ( 1 !== (int) ( $row[ $prefix . '_group_active' ] ?? 0 ) || ! in_array( $group_id, $groups, true ) ) {
			throw new Domain_Error( 'You are not allowed to access this group.', 403, 'group_forbidden' );
		}
		Security::require_group( $group_id, 'clm_manage_territories' );
	}

	/**
	 * Return strict post-write territory allocation state.
	 *
	 * @param array<string,mixed> $row Locked territory row.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When persisted allocation state is inconsistent.
	 */
	private static function territory_state( array $row ): array {
		$id      = Input::id( $row['id'] ?? null, 'territoryId' );
		$type    = (string) ( $row['allocation_type'] ?? 'unassigned' );
		$purpose = (string) ( $row['allocation_purpose'] ?? 'field_service' );
		if ( ! in_array( $type, array_merge( array( 'unassigned' ), self::TYPES ), true ) || ! in_array( $purpose, self::PURPOSES, true ) ) {
			throw new \RuntimeException( 'The stored territory allocation is invalid.' );
		}
		$group_id = self::stored_group( $row['allocation_group_id'] ?? null, 'allocation group' );
		if ( ( 'service_group' === $type ) !== ( null !== $group_id ) ) {
			throw new \RuntimeException( 'The stored territory allocation is inconsistent.' );
		}
		$assigned  = self::stored_date( $row['allocation_assigned_date'] ?? null, 'allocation assigned date' );
		$estimated = self::stored_date( $row['allocation_estimated_completion_date'] ?? null, 'allocation estimated completion date' );
		if ( null !== $estimated && ( null === $assigned || $estimated < $assigned ) ) {
			throw new \RuntimeException( 'The stored territory allocation dates are inconsistent.' );
		}
		return array(
			'id'                      => $id,
			'type'                    => $type,
			'groupId'                 => $group_id,
			'purpose'                 => $purpose,
			'assignedDate'            => $assigned,
			'estimatedCompletionDate' => $estimated,
			'trackable'               => 'active' === (string) ( $row['status'] ?? '' ) && 0 === (int) ( $row['is_exception'] ?? 0 ),
		);
	}

	/**
	 * Whether a cycle belongs to the exact current allocation identity.
	 *
	 * @param array<string,mixed> $cycle Allocation-cycle row.
	 * @param array<string,mixed> $state Canonical territory allocation state.
	 */
	private static function cycle_identity_matches( array $cycle, array $state ): bool {
		return (string) ( $cycle['territory_id'] ?? '' ) === $state['id']
			&& (string) ( $cycle['allocation_type'] ?? '' ) === $state['type']
			&& self::stored_group( $cycle['group_id'] ?? null, 'cycle group' ) === $state['groupId']
			&& (string) ( $cycle['allocation_purpose'] ?? '' ) === $state['purpose'];
	}

	/**
	 * Decrypt and fully revalidate one progress payload.
	 *
	 * @param array<string,mixed> $row Allocation-cycle row.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When authenticated progress state is inconsistent.
	 */
	private static function payload_from_row( array $row ): array {
		$envelope = $row['progress_payload_encrypted'] ?? null;
		if ( null === $envelope || '' === $envelope ) {
			if (
				0 !== (int) ( $row['road_count'] ?? 0 )
				|| 0 !== (int) ( $row['worked_road_count'] ?? 0 )
				|| 0 !== (int) ( $row['partial_road_count'] ?? 0 )
			) {
				throw new \RuntimeException( 'The stored territory progress counters are inconsistent.' );
			}
			return array(
				'version'        => 2,
				'source'         => null,
				'workedRoadIds'  => array(),
				'partialRoadIds' => array(),
			);
		}
		if ( ! is_string( $envelope ) ) {
			throw new \RuntimeException( 'The stored territory progress payload is invalid.' );
		}
		$id       = Input::id( $row['id'] ?? null, 'cycleId' );
		$group_id = self::stored_group( $row['group_id'] ?? null, 'cycle group' );
		$payload  = Security::decrypt_json( $envelope, self::PAYLOAD_PURPOSE, $id, $group_id );
		$version  = (int) ( $payload['version'] ?? 0 );
		if ( 1 === $version ) {
			Input::assert_exact_keys( $payload, array( 'version', 'source', 'workedRoadIds' ), 'stored progress payload' );
			$partial = array();
		} elseif ( 2 === $version ) {
			Input::assert_exact_keys( $payload, array( 'version', 'source', 'workedRoadIds', 'partialRoadIds' ), 'stored progress payload' );
			$partial = self::requested_road_ids( $payload['partialRoadIds'] ?? null, 'partialRoadIds' );
		} else {
			throw new \RuntimeException( 'The stored territory progress payload version is invalid.' );
		}
		$source  = self::stored_source( $payload['source'] ?? null );
		$worked  = self::requested_road_ids( $payload['workedRoadIds'] ?? null, 'workedRoadIds' );
		$worked  = self::canonical_worked_ids( $worked, $source );
		$partial = self::canonical_progress_ids( $partial, $source, 'partialRoadIds' );
		self::assert_progress_sets_disjoint( $worked, $partial );
		if (
			( null === $source ? null : $source['revision'] ) !== ( $row['source_revision'] ?? null )
			|| ( null === $source ? 0 : count( $source['roads'] ) ) !== (int) ( $row['road_count'] ?? -1 )
			|| count( $worked ) !== (int) ( $row['worked_road_count'] ?? -1 )
			|| count( $partial ) !== (int) ( $row['partial_road_count'] ?? 0 )
		) {
			throw new \RuntimeException( 'The stored territory progress metadata is inconsistent.' );
		}
		return array(
			'version'        => 2,
			'source'         => $source,
			'workedRoadIds'  => $worked,
			'partialRoadIds' => $partial,
		);
	}

	/**
	 * Validate one minimized source snapshot recovered from authenticated storage.
	 *
	 * @param mixed $value Authenticated source value.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When source structure or bounds are invalid.
	 */
	private static function stored_source( mixed $value ): ?array {
		if ( null === $value ) {
			return null;
		}
		$source = Input::object( $value );
		Input::assert_exact_keys( $source, array( 'revision', 'view', 'boundarySections', 'roads' ), 'stored progress source' );
		$revision = is_string( $source['revision'] ?? null ) ? strtolower( (string) $source['revision'] ) : '';
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $revision ) ) {
			throw new \RuntimeException( 'The stored territory progress source revision is invalid.' );
		}
		$view = Input::object( $source['view'] ?? null );
		Input::assert_exact_keys( $view, array( 'center', 'zoom', 'rotation' ), 'stored progress view' );
		self::stored_point( $view['center'] ?? null );
		if ( ! is_numeric( $view['zoom'] ?? null ) || (float) $view['zoom'] < 0 || (float) $view['zoom'] > 19 ) {
			throw new \RuntimeException( 'The stored territory progress view is invalid.' );
		}
		if ( array_key_exists( 'rotation', $view ) && ( ! is_int( $view['rotation'] ) || $view['rotation'] < -180 || $view['rotation'] > 180 ) ) {
			throw new \RuntimeException( 'The stored territory progress rotation is invalid.' );
		}

		$sections = Input::array( $source['boundarySections'] ?? null, self::MAX_SECTIONS, 'stored progress boundaries' );
		if ( ! $sections ) {
			throw new \RuntimeException( 'The stored territory progress source requires a boundary.' );
		}
		$points = 0;
		foreach ( $sections as $section ) {
			$section = Input::array( $section, self::MAX_BOUNDARY_POINTS, 'stored progress boundary' );
			if ( count( $section ) < 3 ) {
				throw new \RuntimeException( 'A stored territory progress boundary requires at least three points.' );
			}
			$section_keys = array();
			foreach ( $section as $point ) {
				$key            = self::stored_point_key( $point );
				$section_keys[] = $key;
				++$points;
			}
			$vertices = $section_keys;
			if ( count( $vertices ) > 1 && $vertices[0] === $vertices[ array_key_last( $vertices ) ] ) {
				array_pop( $vertices );
			}
			if ( count( $vertices ) < 3 || count( array_unique( $vertices ) ) !== count( $vertices ) ) {
				throw new \RuntimeException( 'A stored territory progress boundary requires distinct polygon vertices.' );
			}
			if ( $points > self::MAX_BOUNDARY_POINTS ) {
				throw new \RuntimeException( 'The stored territory progress boundary is too large.' );
			}
		}
		$roads = Input::array( $source['roads'] ?? null, self::MAX_ROADS, 'stored progress roads' );
		$ids   = array();
		foreach ( $roads as $road ) {
			$road = Input::object( $road );
			Input::assert_exact_keys( $road, array( 'id', 'osmWayId', 'name', 'points' ), 'stored progress road' );
			$id = is_string( $road['id'] ?? null ) ? (string) $road['id'] : '';
			if ( 1 !== preg_match( '/^road_[a-f0-9]{40}$/D', $id ) || isset( $ids[ $id ] ) ) {
				throw new \RuntimeException( 'The stored territory progress road identifier is invalid.' );
			}
			$ids[ $id ] = true;
			if ( ! is_string( $road['name'] ?? null ) || '' === trim( (string) $road['name'] ) || mb_strlen( (string) $road['name'] ) > 300 ) {
				throw new \RuntimeException( 'The stored territory progress road name is invalid.' );
			}
			if ( null !== ( $road['osmWayId'] ?? null ) && ( ! is_string( $road['osmWayId'] ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $road['osmWayId'] ) ) ) {
				throw new \RuntimeException( 'The stored territory progress road reference is invalid.' );
			}
			$road_points = Input::array( $road['points'] ?? null, 5000, 'stored progress road points' );
			if ( count( $road_points ) < 2 ) {
				throw new \RuntimeException( 'The stored territory progress road is incomplete.' );
			}
			$road_point_keys = array();
			foreach ( $road_points as $point ) {
				$road_point_keys[] = self::stored_point_key( $point );
				++$points;
				if ( $points > self::MAX_POINTS ) {
					throw new \RuntimeException( 'The stored territory progress source is too large.' );
				}
			}
			if ( 1 === count( array_unique( $road_point_keys ) ) ) {
				throw new \RuntimeException( 'The stored territory progress road requires at least two distinct points.' );
			}
		}
		return array(
			'revision'         => $revision,
			'view'             => $view,
			'boundarySections' => $sections,
			'roads'            => $roads,
		);
	}

	/**
	 * Summarize an exact-road source reconciliation without exposing live geometry.
	 *
	 * Road IDs are keyed implementation details and can legitimately change during
	 * an offline CLM_DATA_KEY rotation. Progress is therefore reconciled by an exact,
	 * direction-independent identity over OSM way ID, name, and every point. Actual
	 * road edits still appear as removals and retain the existing fail-closed flow.
	 *
	 * @param array<string,mixed> $current          Captured allocation source.
	 * @param array<string,mixed> $latest           Latest saved S-12 source.
	 * @param array<string>       $worked_road_ids  Fully worked identifiers.
	 * @param array<string>       $partial_road_ids Partially worked identifiers.
	 * @return array{targetSourceRevision:string,currentRoadCount:int,latestRoadCount:int,unchangedRoadCount:int,addedRoadCount:int,removedRoadCount:int,workedRetainedCount:int,workedRemovedCount:int,workedRemovedRoadIds:list<string>,partialRetainedCount:int,partialRemovedCount:int,partialRemovedRoadIds:list<string>}
	 */
	private static function source_refresh_summary( array $current, array $latest, array $worked_road_ids, array $partial_road_ids ): array {
		return self::source_refresh_reconciliation( $current, $latest, $worked_road_ids, $partial_road_ids )['summary'];
	}

	/**
	 * Build the bounded exact-road mapping used by both preview and mutation.
	 *
	 * Duplicate roads with the same exact semantic identity are paired by
	 * deterministic source occurrence. This avoids ambiguous fan-out while
	 * preserving the previous ordinal behavior.
	 *
	 * @param array<string,mixed> $current          Captured allocation source.
	 * @param array<string,mixed> $latest           Latest saved S-12 source.
	 * @param array<string>       $worked_road_ids  Fully worked identifiers.
	 * @param array<string>       $partial_road_ids Partially worked identifiers.
	 * @return array{roadIdMap:array<string,string>,summary:array{targetSourceRevision:string,currentRoadCount:int,latestRoadCount:int,unchangedRoadCount:int,addedRoadCount:int,removedRoadCount:int,workedRetainedCount:int,workedRemovedCount:int,workedRemovedRoadIds:list<string>,partialRetainedCount:int,partialRemovedCount:int,partialRemovedRoadIds:list<string>}}
	 */
	private static function source_refresh_reconciliation( array $current, array $latest, array $worked_road_ids, array $partial_road_ids ): array {
		$current_order       = array_column( $current['roads'], 'id' );
		$current_ids         = array_fill_keys( $current_order, true );
		$latest_ids          = array_fill_keys( array_column( $latest['roads'], 'id' ), true );
		$road_id_map         = self::exact_road_id_map( $current['roads'], $latest['roads'] );
		$retained_ids        = array_fill_keys( array_keys( $road_id_map ), true );
		$worked              = array_fill_keys( $worked_road_ids, true );
		$partial             = array_fill_keys( $partial_road_ids, true );
		$worked_removed      = array_diff_key( $worked, $retained_ids );
		$partial_removed     = array_diff_key( $partial, $retained_ids );
		$ordered_removed_ids = static fn ( array $removed ): array => array_values(
			array_filter(
				$current_order,
				static fn ( string $road_id ): bool => isset( $removed[ $road_id ] )
			)
		);
		return array(
			'roadIdMap' => $road_id_map,
			'summary'   => array(
				'targetSourceRevision'  => (string) $latest['revision'],
				'currentRoadCount'      => count( $current_ids ),
				'latestRoadCount'       => count( $latest_ids ),
				'unchangedRoadCount'    => count( $road_id_map ),
				'addedRoadCount'        => count( $latest_ids ) - count( $road_id_map ),
				'removedRoadCount'      => count( $current_ids ) - count( $road_id_map ),
				'workedRetainedCount'   => count( array_intersect_key( $worked, $retained_ids ) ),
				'workedRemovedCount'    => count( $worked_removed ),
				'workedRemovedRoadIds'  => $ordered_removed_ids( $worked_removed ),
				'partialRetainedCount'  => count( array_intersect_key( $partial, $retained_ids ) ),
				'partialRemovedCount'   => count( $partial_removed ),
				'partialRemovedRoadIds' => $ordered_removed_ids( $partial_removed ),
			),
		);
	}

	/**
	 * Pair old and latest IDs only for exact semantic road identities.
	 *
	 * @param list<array<string,mixed>> $current_roads Captured roads.
	 * @param list<array<string,mixed>> $latest_roads  Latest roads.
	 * @return array<string,string> Captured road ID to latest road ID.
	 * @throws \RuntimeException When either source contains an invalid or duplicate road ID.
	 */
	private static function exact_road_id_map( array $current_roads, array $latest_roads ): array {
		$latest_by_identity = array();
		$latest_ids         = array();
		foreach ( $latest_roads as $road ) {
			$id = self::reconciliation_road_id( $road );
			if ( isset( $latest_ids[ $id ] ) ) {
				throw new \RuntimeException( 'The latest territory progress source contains duplicate road identifiers.' );
			}
			$identity                          = self::exact_road_key( $road );
			$latest_ids[ $id ]                 = true;
			$latest_by_identity[ $identity ][] = $id;
		}

		$map         = array();
		$occurrences = array();
		$current_ids = array();
		foreach ( $current_roads as $road ) {
			$id = self::reconciliation_road_id( $road );
			if ( isset( $current_ids[ $id ] ) ) {
				throw new \RuntimeException( 'The captured territory progress source contains duplicate road identifiers.' );
			}
			$current_ids[ $id ]       = true;
			$identity                 = self::exact_road_key( $road );
			$occurrence               = $occurrences[ $identity ] ?? 0;
			$occurrences[ $identity ] = $occurrence + 1;
			if ( isset( $latest_by_identity[ $identity ][ $occurrence ] ) ) {
				$map[ $id ] = $latest_by_identity[ $identity ][ $occurrence ];
			}
		}
		return $map;
	}

	/**
	 * Return one strict stored road ID suitable for a reconciliation map key.
	 *
	 * @param mixed $road Candidate progress road.
	 * @throws \RuntimeException When the road identifier is invalid.
	 */
	private static function reconciliation_road_id( mixed $road ): string {
		$road = Input::object( $road );
		$id   = is_string( $road['id'] ?? null ) ? (string) $road['id'] : '';
		if ( 1 !== preg_match( '/^road_[a-f0-9]{40}$/D', $id ) ) {
			throw new \RuntimeException( 'The territory progress source contains an invalid road identifier.' );
		}
		return $id;
	}

	/**
	 * Hash exact road semantics after making only point direction canonical.
	 *
	 * @param array<string,mixed> $road Validated progress road.
	 * @throws \RuntimeException When the road identity or geometry is invalid.
	 */
	private static function exact_road_key( array $road ): string {
		$osm_way_id = $road['osmWayId'] ?? null;
		$name       = $road['name'] ?? null;
		if ( ( null !== $osm_way_id && ! is_string( $osm_way_id ) ) || ! is_string( $name ) ) {
			throw new \RuntimeException( 'The territory progress source contains an invalid road identity.' );
		}
		$points     = Input::array( $road['points'] ?? null, 5000, 'progress reconciliation road points' );
		$point_keys = array_map( array( self::class, 'stored_point_key' ), $points );
		if ( count( $point_keys ) < 2 ) {
			throw new \RuntimeException( 'The territory progress source contains an incomplete road.' );
		}
		$reverse = array_reverse( $point_keys );
		if ( strcmp( implode( "\0", $reverse ), implode( "\0", $point_keys ) ) < 0 ) {
			$point_keys = $reverse;
		}
		$canonical = wp_json_encode(
			array( 'progress-road-reconciliation-v1', $osm_way_id, $name, $point_keys ),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
		);
		if ( ! is_string( $canonical ) ) {
			throw new \RuntimeException( 'The territory progress road identity could not be encoded.' );
		}
		return hash( 'sha256', $canonical );
	}

	/**
	 * Translate a retained captured ID list to the latest source identifiers.
	 *
	 * @param array<string>        $road_ids   Captured source IDs.
	 * @param array<string,string> $road_id_map Captured-to-latest exact road map.
	 * @return list<string>
	 * @throws \RuntimeException When a retained mark lacks an exact latest road.
	 */
	private static function translated_progress_ids( array $road_ids, array $road_id_map ): array {
		$translated = array();
		foreach ( $road_ids as $road_id ) {
			if ( ! isset( $road_id_map[ $road_id ] ) ) {
				throw new \RuntimeException( 'The territory progress source reconciliation is inconsistent.' );
			}
			$translated[] = $road_id_map[ $road_id ];
		}
		return $translated;
	}

	/**
	 * Normalize a bounded, duplicate-free road identifier list.
	 *
	 * @param mixed  $value Requested identifier list.
	 * @param string $field Request field name.
	 * @return list<string>
	 * @throws Domain_Error When an identifier is malformed or duplicated.
	 */
	private static function requested_road_ids( mixed $value, string $field = 'workedRoadIds' ): array {
		$values = Input::array( $value, self::MAX_ROADS, $field );
		$ids    = array();
		foreach ( $values as $value ) {
			$id = is_string( $value ) ? trim( $value ) : '';
			if ( 1 !== preg_match( '/^road_[a-f0-9]{40}$/D', $id ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field is one of two fixed internal request names.
				throw new Domain_Error( $field . ' contains an invalid road identifier.' );
			}
			if ( isset( $ids[ $id ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field is one of two fixed internal request names.
				throw new Domain_Error( $field . ' cannot contain duplicates.' );
			}
			$ids[ $id ] = true;
		}
		return array_keys( $ids );
	}

	/**
	 * Normalize the source revision echoed by the progress editor.
	 *
	 * @param mixed $value Requested source revision.
	 * @throws Domain_Error When the revision is malformed.
	 */
	private static function requested_source_revision( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $value ) ) {
			throw new Domain_Error( 'sourceRevision must identify the saved progress map source.' );
		}
		return $value;
	}

	/**
	 * Require one available source and the exact revision echoed by the editor.
	 *
	 * @param array<string,mixed>|null $source             Immutable source snapshot.
	 * @param string|null              $requested_revision Revision echoed by the editor.
	 * @return array<string,mixed>
	 * @throws Domain_Error When no source exists or its revision differs.
	 */
	private static function matching_progress_source( ?array $source, ?string $requested_revision ): array {
		if ( null === $source ) {
			throw new Domain_Error( 'Save the S-12 map card before recording road progress.', 409, 'progress_map_required' );
		}
		if ( (string) ( $source['revision'] ?? '' ) !== $requested_revision ) {
			throw new Domain_Error( 'The saved map source changed while progress was being edited.', 409, 'progress_source_changed' );
		}
		return $source;
	}

	/**
	 * Require a completable cycle and a date on or after its assigned date.
	 *
	 * @param array<string,mixed> $cycle     Allocation-cycle row.
	 * @param string              $completed Requested completion date.
	 * @throws Domain_Error When the cycle cannot be completed or the date regresses.
	 */
	private static function assert_cycle_completable( array $cycle, string $completed ): void {
		if ( ! in_array( self::stored_status( $cycle ), array( 'in_progress', 'completed' ), true ) ) {
			throw new Domain_Error( 'Only an in-progress or completed current cycle can save a completion date.', 409, 'allocation_cycle_not_open' );
		}
		$assigned = self::stored_date( $cycle['assigned_date'] ?? null, 'cycle assigned date' );
		if ( null !== $assigned && $completed < $assigned ) {
			throw new Domain_Error( 'dateCompleted cannot precede the assigned date.' );
		}
	}

	/**
	 * Order requested IDs by the immutable source and reject unknown roads.
	 *
	 * @param array<string>            $requested Requested road identifiers.
	 * @param array<string,mixed>|null $source    Immutable source snapshot.
	 * @return list<string>
	 * @throws Domain_Error When a requested road is outside the source.
	 */
	private static function canonical_worked_ids( array $requested, ?array $source ): array {
		return self::canonical_progress_ids( $requested, $source, 'workedRoadIds' );
	}

	/**
	 * Order one progress-state ID set by the immutable source.
	 *
	 * @param array<string>            $requested Requested road identifiers.
	 * @param array<string,mixed>|null $source    Immutable source snapshot.
	 * @param string                   $field     Request field name.
	 * @return list<string>
	 * @throws Domain_Error When a requested road is outside the source.
	 */
	private static function canonical_progress_ids( array $requested, ?array $source, string $field ): array {
		if ( null === $source ) {
			if ( $requested ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field is one of two fixed internal request names.
				throw new Domain_Error( $field . ' contains roads outside the saved map source.' );
			}
			return array();
		}
		$remaining = array_fill_keys( $requested, true );
		$ordered   = array();
		foreach ( $source['roads'] as $road ) {
			if ( isset( $remaining[ $road['id'] ] ) ) {
				$ordered[] = $road['id'];
				unset( $remaining[ $road['id'] ] );
			}
		}
		if ( $remaining ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field is one of two fixed internal request names.
			throw new Domain_Error( $field . ' contains roads outside the saved map source.' );
		}
		return $ordered;
	}

	/**
	 * Ensure no road is simultaneously partial and fully worked.
	 *
	 * @param array<string> $worked  Fully worked road identifiers.
	 * @param array<string> $partial Partially worked road identifiers.
	 * @throws Domain_Error When the progress sets overlap.
	 */
	private static function assert_progress_sets_disjoint( array $worked, array $partial ): void {
		if ( array_intersect( $worked, $partial ) ) {
			throw new Domain_Error( 'A road cannot be both partially and fully worked.' );
		}
	}

	/**
	 * Validate one stored WGS84 point without normalizing authenticated bytes.
	 *
	 * @param mixed $value Authenticated coordinate value.
	 * @throws \RuntimeException When the coordinate is malformed or out of bounds.
	 */
	private static function stored_point( mixed $value ): void {
		$point = Input::object( $value );
		Input::assert_exact_keys( $point, array( 'lat', 'lng' ), 'stored progress point' );
		if ( ! is_numeric( $point['lat'] ?? null ) || ! is_numeric( $point['lng'] ?? null ) ) {
			throw new \RuntimeException( 'The stored territory progress point is invalid.' );
		}
		$lat = (float) $point['lat'];
		$lng = (float) $point['lng'];
		if ( ! is_finite( $lat ) || ! is_finite( $lng ) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) {
			throw new \RuntimeException( 'The stored territory progress point is invalid.' );
		}
	}

	/**
	 * Validate and canonically identify one authenticated WGS84 point.
	 *
	 * @param mixed $value Authenticated coordinate value.
	 * @throws \RuntimeException When the point cannot be validated or encoded.
	 */
	private static function stored_point_key( mixed $value ): string {
		self::stored_point( $value );
		$point = Input::object( $value );
		$key   = wp_json_encode(
			array(
				0.0 === (float) $point['lat'] ? 0.0 : (float) $point['lat'],
				0.0 === (float) $point['lng'] ? 0.0 : (float) $point['lng'],
			),
			JSON_PRESERVE_ZERO_FRACTION
		);
		if ( ! is_string( $key ) ) {
			throw new \RuntimeException( 'A stored territory progress point could not be encoded.' );
		}
		return $key;
	}

	/**
	 * Shape a cycle row without decrypting its progress payload.
	 *
	 * @param array<string,mixed> $row Allocation-cycle row.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When stored progress counters are inconsistent.
	 */
	private static function shape_summary( array $row ): array {
		$status     = self::stored_status( $row );
		$road_count = Input::integer( $row['road_count'] ?? null, 0, self::MAX_ROADS, 'stored road count' );
		$worked     = Input::integer( $row['worked_road_count'] ?? null, 0, $road_count, 'stored worked road count' );
		$partial    = Input::integer( $row['partial_road_count'] ?? 0, 0, $road_count, 'stored partial road count' );
		if ( $worked + $partial > $road_count ) {
			throw new \RuntimeException( 'The stored territory progress counters are inconsistent.' );
		}
		return array(
			'id'                      => Input::id( $row['id'] ?? null ),
			'territoryId'             => Input::id( $row['territory_id'] ?? null, 'territoryId' ),
			'number'                  => isset( $row['territory_number'] ) ? (int) $row['territory_number'] : null,
			'locality'                => isset( $row['territory_locality'] ) ? (string) $row['territory_locality'] : null,
			'territoryNumber'         => isset( $row['territory_number'] ) ? (int) $row['territory_number'] : null,
			'territoryLocality'       => isset( $row['territory_locality'] ) ? (string) $row['territory_locality'] : null,
			'territoryType'           => Territories::stored_territory_type( $row ),
			'groupId'                 => self::stored_group( $row['group_id'] ?? null, 'cycle group' ),
			'allocationGroupId'       => self::stored_group( $row['group_id'] ?? null, 'cycle group' ),
			'allocationType'          => Input::enum( $row['allocation_type'] ?? null, self::TYPES, 'stored allocation type' ),
			'allocationPurpose'       => Input::enum( $row['allocation_purpose'] ?? null, self::PURPOSES, 'stored allocation purpose' ),
			'assignedDate'            => self::stored_date( $row['assigned_date'] ?? null, 'cycle assigned date' ),
			'estimatedCompletionDate' => self::stored_date( $row['estimated_completion_date'] ?? null, 'cycle estimated completion date' ),
			'status'                  => $status,
			'dateCompleted'           => self::stored_date( $row['date_completed'] ?? null, 'cycle completion date' ),
			'isCurrent'               => null !== ( $row['current_slot'] ?? null ) && 1 === (int) $row['current_slot'],
			'current'                 => null !== ( $row['current_slot'] ?? null ) && 1 === (int) $row['current_slot'],
			'sourceRevision'          => null === ( $row['source_revision'] ?? null ) ? null : (string) $row['source_revision'],
			'hasMapCard'              => 1 === (int) ( $row['has_map_card'] ?? 0 ),
			'sourceBound'             => null !== ( $row['source_revision'] ?? null ),
			'sourceChanged'           => null,
			'roadCount'               => $road_count,
			'workedRoadCount'         => $worked,
			'partialRoadCount'        => $partial,
			'progressPercent'         => 0 === $road_count ? 0 : (int) round( ( $worked / $road_count ) * 100 ),
			'rowVersion'              => self::stored_version( $row ),
			'createdAt'               => (string) ( $row['created_at'] ?? '' ),
			'updatedAt'               => (string) ( $row['updated_at'] ?? '' ),
		);
	}

	/**
	 * Normalize one nullable positive small group identifier.
	 *
	 * @param mixed  $value Persisted group value.
	 * @param string $field Internal field label.
	 * @throws \RuntimeException When a non-null value is not a valid group identifier.
	 */
	private static function stored_group( mixed $value, string $field ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$value = filter_var( $value, FILTER_VALIDATE_INT );
		if ( ! is_int( $value ) || $value < 1 || $value > 65535 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field labels are fixed call-site literals.
			throw new \RuntimeException( 'The stored ' . $field . ' is invalid.' );
		}
		return $value;
	}

	/**
	 * Normalize one nullable persisted UTC date.
	 *
	 * @param mixed  $value Persisted date value.
	 * @param string $field Internal field label.
	 * @throws \RuntimeException When a non-null value is not an exact ISO date.
	 */
	private static function stored_date( mixed $value, string $field ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $date || $date->format( 'Y-m-d' ) !== (string) $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal field labels are fixed call-site literals.
			throw new \RuntimeException( 'The stored ' . $field . ' is invalid.' );
		}
		return (string) $value;
	}

	/**
	 * Validate a stored cycle status and date relationship.
	 *
	 * @param array<string,mixed> $row Allocation-cycle row.
	 * @throws \RuntimeException When status and completion date disagree.
	 */
	private static function stored_status( array $row ): string {
		$status = (string) ( $row['status'] ?? '' );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new \RuntimeException( 'The stored territory allocation-cycle status is invalid.' );
		}
		$completed = self::stored_date( $row['date_completed'] ?? null, 'cycle completion date' );
		if ( ( 'completed' === $status ) !== ( null !== $completed ) ) {
			throw new \RuntimeException( 'The stored territory allocation-cycle completion is inconsistent.' );
		}
		return $status;
	}

	/**
	 * Validate a positive optimistic-concurrency version.
	 *
	 * @param array<string,mixed> $row Allocation-cycle row.
	 * @throws \RuntimeException When the version is out of bounds.
	 */
	private static function stored_version( array $row ): int {
		$value = filter_var( $row['row_version'] ?? null, FILTER_VALIDATE_INT );
		if ( ! is_int( $value ) || $value < 1 || $value > 2147483647 ) {
			throw new \RuntimeException( 'The stored territory allocation-cycle version is invalid.' );
		}
		return $value;
	}

	/**
	 * Return a positive actor identifier for non-null audit columns.
	 *
	 * @throws Domain_Error When no authenticated actor exists.
	 */
	private static function actor_id(): int {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			throw new Domain_Error( 'Authentication is required.', 401, 'not_logged_in' );
		}
		return $user_id;
	}
}
