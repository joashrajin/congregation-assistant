<?php
/**
 * Guarded one-time territory deletion and number compaction for WP-CLI.
 *
 * Run through `wp eval-file`; this operator tool is intentionally excluded from
 * the production ZIP so it can never become a browser or persistent CLI API.
 *
 * @package CLM_Overseer_Suite
 */

// WP-CLI eval-file executes after bootstrap, so strict_types cannot be declared.

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Tables;
use CLM\OverseerSuite\Domain\Territory_Map_Cards;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Internal sentinel used only to exercise and then roll back the real write path. */
final class CLM_Territory_Compaction_Rollback extends RuntimeException {
	/**
	 * Initialize the rollback sentinel.
	 *
	 * @param array<string,mixed> $result Verified dry-run result.
	 */
	public function __construct( public readonly array $result ) {
		parent::__construct( 'Verified territory compaction dry-run rollback.' );
	}
}

/** Executes one explicit, identity-bound territory-number compaction. */
final class CLM_Territory_Compaction_Tool {
	private const MAX_TERRITORIES       = 500;
	private const MAX_ASSIGNMENTS       = 5000;
	private const MAX_ALLOCATION_CYCLES = 5000;

	/**
	 * Execute the operator command.
	 *
	 * Positional arguments are target ID, expected number, expected locality,
	 * mode (`dry-run` or `commit`), and the dry-run plan token for commit.
	 *
	 * @param array<int,string> $arguments WP-CLI eval-file arguments.
	 * @throws RuntimeException When the tool is not invoked through WP-CLI.
	 */
	public static function run( array $arguments ): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
			throw new RuntimeException( 'Run this maintenance tool through WP-CLI eval-file.' );
		}

		try {
			Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );
			$request = self::request( $arguments );
			$result  = self::execute( $request );
			\WP_CLI::line( (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
			\WP_CLI::success(
				'dry-run' === $request['mode']
					? 'The real delete-and-compact path completed and rolled back cleanly. Re-run with commit and this exact plan token.'
					: 'The territory was deleted and every later territory number was compacted atomically.'
			);
		} catch ( Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WP-CLI renders bounded plain text, never HTML.
			\WP_CLI::error( 'Territory compaction refused: ' . self::bounded_error( $error ) );
		}
	}

	/**
	 * Build a normalized request from exact positional arguments.
	 *
	 * @param array<int,string> $arguments Raw arguments.
	 * @return array{targetId:string,expectedNumber:int,expectedLocality:string,mode:string,planToken:?string}
	 * @throws InvalidArgumentException When the command arguments are invalid.
	 */
	private static function request( array $arguments ): array {
		if ( count( $arguments ) < 4 || count( $arguments ) > 5 ) {
			throw new InvalidArgumentException(
				'Usage: wp --user=<operator> eval-file <script> <target-id> <expected-number> <expected-locality> <dry-run|commit> [dry-run-plan-token]'
			);
		}

		$target_id         = Input::id( $arguments[0] ?? null, 'target territory ID' );
		$expected_number   = Input::integer( $arguments[1] ?? null, 1, 9999, 'expected territory number' );
		$expected_locality = Input::text( $arguments[2] ?? null, 190, 'expected territory locality' );
		$mode              = (string) ( $arguments[3] ?? '' );
		if ( ! in_array( $mode, array( 'dry-run', 'commit' ), true ) ) {
			throw new InvalidArgumentException( 'Mode must be exactly dry-run or commit.' );
		}

		$token = isset( $arguments[4] ) ? strtolower( trim( (string) $arguments[4] ) ) : null;
		if ( 'dry-run' === $mode && null !== $token ) {
			throw new InvalidArgumentException( 'Dry-run does not accept a plan token.' );
		}
		if ( 'commit' === $mode && ( null === $token || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) ) ) {
			throw new InvalidArgumentException( 'Commit requires the exact 64-character plan token produced by dry-run.' );
		}

		return array(
			'targetId'         => $target_id,
			'expectedNumber'   => $expected_number,
			'expectedLocality' => $expected_locality,
			'mode'             => $mode,
			'planToken'        => $token,
		);
	}

	/**
	 * Exercise or commit the exact same transaction.
	 *
	 * @param array{targetId:string,expectedNumber:int,expectedLocality:string,mode:string,planToken:?string} $request Request.
	 * @return array<string,mixed> Safe command result.
	 * @throws RuntimeException When the operation cannot be verified or committed.
	 */
	private static function execute( array $request ): array {
		$verified_dry_run = null;
		try {
			$result = Db::transaction(
				static function () use ( $request ): array {
					self::lock_unassigned_number_namespace();
					$before = self::snapshot( $request['expectedNumber'], true );
					$plan   = self::build_plan(
						$before,
						$request['targetId'],
						$request['expectedNumber'],
						$request['expectedLocality']
					);

					if ( 'commit' === $request['mode'] && ! hash_equals( $plan['token'], (string) $request['planToken'] ) ) {
						throw new RuntimeException( 'The locked live data no longer matches the dry-run plan token.' );
					}

					self::apply_plan( $plan );
					$after = self::snapshot( $request['expectedNumber'], true );
					self::verify_applied( $plan, $after );

					foreach ( $plan['moves'] as $move ) {
						Security::require_audit(
							'territory.maintenance.renumber',
							'territory',
							$move['id'],
							null,
							'success',
							array( 'offset' => -1 )
						);
					}
					Security::require_audit(
						'territory.maintenance.delete_and_compact',
						'territory',
						$request['targetId'],
						null,
						'success',
						array(
							'removed_count' => 1,
							'count'         => count( $plan['moves'] ),
						)
					);

					$safe_result = self::safe_result( $plan, $request['mode'] );
					if ( 'dry-run' === $request['mode'] ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception carries an internal array and is never rendered.
						throw new CLM_Territory_Compaction_Rollback( $safe_result );
					}
					return $safe_result;
				}
			);
		} catch ( CLM_Territory_Compaction_Rollback $rollback ) {
			$verified_dry_run = $rollback->result;
			$result           = $rollback->result;
		}

		if ( 'dry-run' === $request['mode'] ) {
			if ( ! is_array( $verified_dry_run ) ) {
				throw new RuntimeException( 'Dry-run did not reach its verified rollback boundary.' );
			}
			$restored = self::build_plan(
				self::snapshot( $request['expectedNumber'], false ),
				$request['targetId'],
				$request['expectedNumber'],
				$request['expectedLocality']
			);
			if ( ! hash_equals( (string) $result['planToken'], $restored['token'] ) ) {
				throw new RuntimeException( 'Dry-run rollback did not restore the exact preflight state.' );
			}
			return $result;
		}

		self::verify_committed( $request, $result );
		return $result;
	}

	/**
	 * Lock the same permanent anchor used by normal unassigned-number writes.
	 *
	 * @throws LogicException   When called outside a managed transaction.
	 * @throws RuntimeException When the namespace cannot be locked.
	 */
	private static function lock_unassigned_number_namespace(): void {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new LogicException( 'Territory compaction requires a managed transaction.' );
		}
		Db::clear_error();
		$anchor = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i ORDER BY id LIMIT 1 FOR UPDATE',
				Tables::name( 'groups' )
			)
		);
		if ( Db::has_error() || ! is_numeric( $anchor ) || (int) $anchor <= 0 ) {
			throw new RuntimeException( 'The shared unassigned-number namespace could not be locked.' );
		}
	}

	/**
	 * Read one bounded snapshot, using hashes instead of returning card ciphertext.
	 *
	 * @param int  $target_number Lowest affected number.
	 * @param bool $lock          Whether to take current-write locks.
	 * @return array{siteUuid:string,territories:list<array<string,mixed>>,cards:list<array<string,mixed>>,assignments:list<array<string,mixed>>,cycles:list<array<string,mixed>>}
	 * @throws RuntimeException When the bounded snapshot cannot be verified.
	 */
	private static function snapshot( int $target_number, bool $lock ): array {
		global $wpdb;
		$limit = self::MAX_TERRITORIES + 1;
		Db::clear_error();
		$query = $wpdb->prepare(
			'SELECT * FROM %i ORDER BY number,id LIMIT %d',
			Tables::name( 'territories' ),
			$limit
		);
		if ( $lock ) {
			$query .= ' FOR UPDATE';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared above and only receives a hard-coded lock clause.
		$territories = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $territories ) ) {
			throw new RuntimeException( 'Territories could not be read for compaction.' );
		}
		if ( count( $territories ) > self::MAX_TERRITORIES ) {
			throw new RuntimeException( 'Territory compaction exceeds the 500-row safety limit.' );
		}

		$cards       = self::card_fingerprints( $target_number, $lock );
		$assignments = self::assignment_fingerprints( $target_number, $lock );
		$cycles      = self::cycle_fingerprints( $target_number, $lock );
		$site_uuid   = (string) get_option( Installer::SITE_UUID_OPTION, '' );
		if ( 1 !== preg_match( '/^[a-f0-9-]{36}$/iD', $site_uuid ) ) {
			throw new RuntimeException( 'The installation identity is unavailable.' );
		}

		return array(
			'siteUuid'    => strtolower( $site_uuid ),
			'territories' => array_values( $territories ),
			'cards'       => $cards,
			'assignments' => $assignments,
			'cycles'      => $cycles,
		);
	}

	/**
	 * Hash every affected saved-card row while retaining its stable territory ID.
	 *
	 * @param int  $target_number Lowest affected number.
	 * @param bool $lock          Whether to take current-write locks.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException When the card fingerprints cannot be read safely.
	 */
	private static function card_fingerprints( int $target_number, bool $lock ): array {
		global $wpdb;
		Db::clear_error();
		$query = $wpdb->prepare(
			"SELECT c.territory_id,
				 SHA2(CONCAT(
				 IF(c.territory_id IS NULL,'N;',CONCAT('V',HEX(c.territory_id),';')),
				 IF(c.group_id IS NULL,'N;',CONCAT('V',HEX(CAST(c.group_id AS CHAR)),';')),
				 IF(c.rendered_image_encrypted IS NULL,'N;',CONCAT('V',HEX(c.rendered_image_encrypted),';')),
				 IF(c.card_payload_encrypted IS NULL,'N;',CONCAT('V',HEX(c.card_payload_encrypted),';')),
				 IF(c.renderer_provenance IS NULL,'N;',CONCAT('V',HEX(c.renderer_provenance),';')),
				 IF(c.byte_size IS NULL,'N;',CONCAT('V',HEX(CAST(c.byte_size AS CHAR)),';')),
				 IF(c.width IS NULL,'N;',CONCAT('V',HEX(CAST(c.width AS CHAR)),';')),
				 IF(c.height IS NULL,'N;',CONCAT('V',HEX(CAST(c.height AS CHAR)),';')),
				 IF(c.key_id IS NULL,'N;',CONCAT('V',HEX(c.key_id),';')),
				 IF(c.created_by IS NULL,'N;',CONCAT('V',HEX(CAST(c.created_by AS CHAR)),';')),
				 IF(c.updated_by IS NULL,'N;',CONCAT('V',HEX(CAST(c.updated_by AS CHAR)),';')),
				 IF(c.created_at IS NULL,'N;',CONCAT('V',HEX(c.created_at),';')),
				 IF(c.updated_at IS NULL,'N;',CONCAT('V',HEX(c.updated_at),';'))
				 ),256) row_digest
				 FROM %i c INNER JOIN %i t ON t.id = c.territory_id
				 WHERE t.number >= %d ORDER BY c.territory_id",
			Tables::name( 'territory_map_cards' ),
			Tables::name( 'territories' ),
			$target_number
		);
		if ( $lock ) {
			$query .= ' FOR UPDATE';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared above and only receives a hard-coded lock clause.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_TERRITORIES ) {
			throw new RuntimeException( 'Saved territory cards could not be fingerprinted safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Hash every affected assignment row while retaining stable identifiers.
	 *
	 * @param int  $target_number Lowest affected number.
	 * @param bool $lock          Whether to take current-write locks.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException When the assignment fingerprints cannot be read safely.
	 */
	private static function assignment_fingerprints( int $target_number, bool $lock ): array {
		global $wpdb;
		$limit = self::MAX_ASSIGNMENTS + 1;
		Db::clear_error();
		$query = $wpdb->prepare(
			'SELECT a.id,a.territory_id,a.group_id,a.participant_id,a.assignee_type,
				 a.allocation_purpose,a.overseer_user_id,a.overseer_name,a.service_year,
				 a.date_assigned,a.date_completed,a.external_id,a.created_at,a.updated_at
				 FROM %i a INNER JOIN %i t ON t.id = a.territory_id
				 WHERE t.number >= %d ORDER BY a.territory_id,a.id LIMIT %d',
			Tables::name( 'territory_assignments' ),
			Tables::name( 'territories' ),
			$target_number,
			$limit
		);
		if ( $lock ) {
			$query .= ' FOR UPDATE';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared above and only receives a hard-coded lock clause.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_ASSIGNMENTS ) {
			throw new RuntimeException( 'Territory assignments could not be fingerprinted safely.' );
		}

		$columns      = array(
			'id',
			'territory_id',
			'group_id',
			'participant_id',
			'assignee_type',
			'allocation_purpose',
			'overseer_user_id',
			'overseer_name',
			'service_year',
			'date_assigned',
			'date_completed',
			'external_id',
			'created_at',
			'updated_at',
		);
		$fingerprints = array();
		foreach ( $rows as $row ) {
			$fingerprints[] = array(
				'id'           => (string) ( $row['id'] ?? '' ),
				'territory_id' => (string) ( $row['territory_id'] ?? '' ),
				'row_digest'   => self::row_fingerprint( $row, $columns ),
			);
		}
		return $fingerprints;
	}

	/**
	 * Hash every affected allocation-cycle row while retaining stable identifiers.
	 *
	 * @param int  $target_number Lowest affected number.
	 * @param bool $lock          Whether to take current-write locks.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException When allocation-cycle fingerprints cannot be read safely.
	 */
	private static function cycle_fingerprints( int $target_number, bool $lock ): array {
		global $wpdb;
		$limit = self::MAX_ALLOCATION_CYCLES + 1;
		Db::clear_error();
		$query = $wpdb->prepare(
			"SELECT c.id,c.territory_id,
			 SHA2(CONCAT(
			 IF(c.id IS NULL,'N;',CONCAT('V',HEX(c.id),';')),
			 IF(c.territory_id IS NULL,'N;',CONCAT('V',HEX(c.territory_id),';')),
			 IF(c.group_id IS NULL,'N;',CONCAT('V',HEX(CAST(c.group_id AS CHAR)),';')),
			 IF(c.allocation_type IS NULL,'N;',CONCAT('V',HEX(c.allocation_type),';')),
			 IF(c.allocation_purpose IS NULL,'N;',CONCAT('V',HEX(c.allocation_purpose),';')),
			 IF(c.assigned_date IS NULL,'N;',CONCAT('V',HEX(c.assigned_date),';')),
			 IF(c.estimated_completion_date IS NULL,'N;',CONCAT('V',HEX(c.estimated_completion_date),';')),
			 IF(c.status IS NULL,'N;',CONCAT('V',HEX(c.status),';')),
			 IF(c.date_completed IS NULL,'N;',CONCAT('V',HEX(c.date_completed),';')),
			 IF(c.current_slot IS NULL,'N;',CONCAT('V',HEX(CAST(c.current_slot AS CHAR)),';')),
			 IF(c.source_revision IS NULL,'N;',CONCAT('V',HEX(c.source_revision),';')),
			 IF(c.progress_payload_encrypted IS NULL,'N;',CONCAT('V',HEX(c.progress_payload_encrypted),';')),
			 IF(c.road_count IS NULL,'N;',CONCAT('V',HEX(CAST(c.road_count AS CHAR)),';')),
			 IF(c.worked_road_count IS NULL,'N;',CONCAT('V',HEX(CAST(c.worked_road_count AS CHAR)),';')),
			 IF(c.partial_road_count IS NULL,'N;',CONCAT('V',HEX(CAST(c.partial_road_count AS CHAR)),';')),
			 IF(c.row_version IS NULL,'N;',CONCAT('V',HEX(CAST(c.row_version AS CHAR)),';')),
			 IF(c.key_id IS NULL,'N;',CONCAT('V',HEX(c.key_id),';')),
			 IF(c.created_by IS NULL,'N;',CONCAT('V',HEX(CAST(c.created_by AS CHAR)),';')),
			 IF(c.updated_by IS NULL,'N;',CONCAT('V',HEX(CAST(c.updated_by AS CHAR)),';')),
			 IF(c.completed_by IS NULL,'N;',CONCAT('V',HEX(CAST(c.completed_by AS CHAR)),';')),
			 IF(c.created_at IS NULL,'N;',CONCAT('V',HEX(c.created_at),';')),
			 IF(c.updated_at IS NULL,'N;',CONCAT('V',HEX(c.updated_at),';'))
			 ),256) row_digest
			 FROM %i c INNER JOIN %i t ON t.id = c.territory_id
			 WHERE t.number >= %d ORDER BY c.territory_id,c.id LIMIT %d",
			Tables::name( 'territory_allocation_cycles' ),
			Tables::name( 'territories' ),
			$target_number,
			$limit
		);
		if ( $lock ) {
			$query .= ' FOR UPDATE';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared above and only receives a hard-coded lock clause.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_ALLOCATION_CYCLES ) {
			throw new RuntimeException( 'Territory allocation cycles could not be fingerprinted safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Hash a fixed column sequence without conflating nulls, sentinels, or NULs.
	 *
	 * @param array<string,mixed> $row     Database row.
	 * @param array<int,string>   $columns Exact ordered columns to include.
	 * @return string Lowercase SHA-256 digest.
	 * @throws RuntimeException When a required column is absent or encoding fails.
	 */
	private static function row_fingerprint( array $row, array $columns ): string {
		$canonical = array();
		foreach ( $columns as $column ) {
			if ( ! array_key_exists( $column, $row ) ) {
				throw new RuntimeException( 'A protected child-row fingerprint column is missing.' );
			}
			$canonical[ $column ] = $row[ $column ];
		}
		$encoded = wp_json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		if ( ! is_string( $encoded ) ) {
			throw new RuntimeException( 'A protected child-row fingerprint could not be encoded.' );
		}
		return hash( 'sha256', $encoded );
	}

	/**
	 * Validate an exact target and derive the immutable-ID compaction plan.
	 *
	 * This method is public only so the excluded maintenance tool can be unit
	 * tested without exposing it through the installed plugin runtime.
	 *
	 * @param array{siteUuid:string,territories:list<array<string,mixed>>,cards:list<array<string,mixed>>,assignments:list<array<string,mixed>>,cycles:list<array<string,mixed>>} $snapshot Snapshot.
	 * @param string                                                                                                                                                              $target_id Expected stable target ID.
	 * @param int                                                                                                                                                                 $expected_number Expected current target number.
	 * @param string                                                                                                                                                              $expected_locality Expected current target locality.
	 * @return array<string,mixed> Internal plan including protected snapshots.
	 * @throws RuntimeException When the snapshot differs from the exact approved state.
	 */
	public static function build_plan( array $snapshot, string $target_id, int $expected_number, string $expected_locality ): array {
		$rows = $snapshot['territories'];
		if ( array() === $rows ) {
			throw new RuntimeException( 'There are no territories to compact.' );
		}

		$by_id      = array();
		$by_number  = array();
		$target     = null;
		$normalized = array();
		foreach ( $rows as $row ) {
			$id     = Input::id( $row['id'] ?? null, 'stored territory ID' );
			$number = Input::integer( $row['number'] ?? null, 1, 9999, 'stored territory number' );
			if ( isset( $by_id[ $id ] ) || isset( $by_number[ $number ] ) ) {
				throw new RuntimeException( 'Territory identifiers and numbers must be globally unique before compaction.' );
			}
			if ( null !== ( $row['group_id'] ?? null ) ) {
				throw new RuntimeException( 'This maintenance tool accepts only the congregation-wide unassigned number namespace.' );
			}
			$by_id[ $id ]          = true;
			$by_number[ $number ]  = true;
			$normalized[ $number ] = $row;
			if ( $id === $target_id ) {
				$target = $row;
			}
		}
		ksort( $normalized, SORT_NUMERIC );
		if ( array_keys( $normalized ) !== range( 1, count( $normalized ) ) ) {
			throw new RuntimeException( 'Territory numbers must be one contiguous sequence starting at 1 before compaction.' );
		}
		if ( ! is_array( $target ) ) {
			throw new RuntimeException( 'The exact target territory ID was not found.' );
		}
		self::assert_target(
			$target,
			$target_id,
			$expected_number,
			$expected_locality,
			$snapshot['cards'],
			$snapshot['assignments'],
			$snapshot['cycles']
		);

		$moves = array();
		foreach ( $normalized as $number => $row ) {
			if ( $number <= $expected_number ) {
				continue;
			}
			$moves[] = array(
				'id'   => (string) $row['id'],
				'from' => $number,
				'to'   => $number - 1,
			);
		}

		$token_payload = array(
			'siteUuid'         => (string) $snapshot['siteUuid'],
			'targetId'         => $target_id,
			'expectedNumber'   => $expected_number,
			'expectedLocality' => $expected_locality,
			'territories'      => array_values( $normalized ),
			'cards'            => $snapshot['cards'],
			'assignments'      => $snapshot['assignments'],
			'cycles'           => $snapshot['cycles'],
			'moves'            => $moves,
		);
		$encoded       = wp_json_encode( $token_payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		if ( ! is_string( $encoded ) ) {
			throw new RuntimeException( 'The territory compaction plan could not be encoded.' );
		}

		return array(
			'token'            => hash_hmac( 'sha256', $encoded, Crypto::data_subkey( 'territory_compaction.plan' ) ),
			'targetId'         => $target_id,
			'expectedNumber'   => $expected_number,
			'expectedLocality' => $expected_locality,
			'before'           => $snapshot,
			'moves'            => $moves,
		);
	}

	/**
	 * Require the target to remain the exact empty, unassigned territory approved for deletion.
	 *
	 * @param array<string,mixed>       $target            Locked territory row.
	 * @param string                    $target_id         Expected stable target ID.
	 * @param int                       $expected_number   Expected current target number.
	 * @param string                    $expected_locality Expected current target locality.
	 * @param list<array<string,mixed>> $cards             Protected card fingerprints.
	 * @param list<array<string,mixed>> $assignments       Protected assignment fingerprints.
	 * @param list<array<string,mixed>> $cycles            Protected allocation-cycle fingerprints.
	 * @throws RuntimeException When the target is not the exact approved empty row.
	 */
	private static function assert_target(
		array $target,
		string $target_id,
		int $expected_number,
		string $expected_locality,
		array $cards,
		array $assignments,
		array $cycles
	): void {
		if ( (int) ( $target['number'] ?? 0 ) !== $expected_number
			|| ! hash_equals( $expected_locality, (string) ( $target['locality'] ?? '' ) )
			|| 'active' !== (string) ( $target['status'] ?? '' )
			|| 0 !== (int) ( $target['is_exception'] ?? 0 )
			|| 0 !== (int) ( $target['boundaries_drawn'] ?? 0 )
			|| 'unassigned' !== (string) ( $target['allocation_type'] ?? '' )
			|| null !== ( $target['allocation_group_id'] ?? null )
			|| 'field_service' !== (string) ( $target['allocation_purpose'] ?? '' )
			|| null !== ( $target['allocation_assigned_date'] ?? null )
			|| null !== ( $target['allocation_estimated_completion_date'] ?? null )
			|| null !== ( $target['external_id'] ?? null )
		) {
			throw new RuntimeException( 'The exact target state no longer matches the approved empty unassigned territory.' );
		}

		foreach ( $cards as $card ) {
			if ( (string) ( $card['territory_id'] ?? '' ) === $target_id ) {
				throw new RuntimeException( 'The target now has a saved map card and was not deleted.' );
			}
		}
		foreach ( $assignments as $assignment ) {
			if ( (string) ( $assignment['territory_id'] ?? '' ) === $target_id ) {
				throw new RuntimeException( 'The target has assignment history and was not deleted.' );
			}
		}
		foreach ( $cycles as $cycle ) {
			if ( (string) ( $cycle['territory_id'] ?? '' ) === $target_id ) {
				throw new RuntimeException( 'The target has allocation progress history and was not deleted.' );
			}
		}

		$legacy_coordinates = self::legacy_list( $target['coordinates'] ?? null );
		$legacy_roads       = self::legacy_list( $target['highlighted_roads'] ?? null );
		$legacy_notes       = (string) ( $target['notes'] ?? '' );
		$legacy_exception   = (string) ( $target['exception_reason'] ?? '' );
		$geometry           = ! empty( $target['geometry_encrypted'] )
			? Security::decrypt_json( (string) $target['geometry_encrypted'], 'territory.geometry', $target_id, null )
			: array(
				'coordinates'      => array(),
				'highlightedRoads' => array(),
			);
		$private            = ! empty( $target['private_payload_encrypted'] )
			? Security::decrypt_json( (string) $target['private_payload_encrypted'], 'territory.private', $target_id, null )
			: array(
				'notes'           => '',
				'exceptionReason' => '',
			);

		self::require_exact_keys( $geometry, array( 'coordinates', 'highlightedRoads' ), 'geometry' );
		self::require_exact_keys( $private, array( 'notes', 'exceptionReason' ), 'private' );
		if ( ! is_array( $geometry['coordinates'] ) || ! array_is_list( $geometry['coordinates'] )
			|| ! is_array( $geometry['highlightedRoads'] ) || ! array_is_list( $geometry['highlightedRoads'] )
			|| ! is_string( $private['notes'] ) || ! is_string( $private['exceptionReason'] )
		) {
			throw new RuntimeException( 'The target encrypted payload shape is not the exact approved empty shape.' );
		}
		if ( ! empty( $geometry['coordinates'] ) || ! empty( $geometry['highlightedRoads'] )
			|| ! empty( $legacy_coordinates ) || ! empty( $legacy_roads )
			|| '' !== trim( (string) ( $private['notes'] ?? '' ) )
			|| '' !== trim( (string) ( $private['exceptionReason'] ?? '' ) )
			|| '' !== trim( $legacy_notes ) || '' !== trim( $legacy_exception )
		) {
			throw new RuntimeException( 'The target now contains geometry, highlighted roads, or private notes and was not deleted.' );
		}
	}

	/**
	 * Reject payload schema drift instead of silently ignoring unknown data.
	 *
	 * @param array<string,mixed> $payload  Decrypted payload.
	 * @param array<int,string>   $expected Exact allowed keys.
	 * @param string              $label    Internal payload label.
	 * @throws RuntimeException When the payload keys differ.
	 */
	private static function require_exact_keys( array $payload, array $expected, string $label ): void {
		$actual = array_keys( $payload );
		sort( $actual, SORT_STRING );
		sort( $expected, SORT_STRING );
		if ( $expected !== $actual ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal bounded label, never rendered directly.
			throw new RuntimeException( 'The target ' . $label . ' payload has an unexpected schema.' );
		}
	}

	/**
	 * Decode a legacy JSON list without treating malformed data as empty.
	 *
	 * @param mixed $raw Legacy column value.
	 * @return list<mixed> Decoded list.
	 * @throws RuntimeException When stored JSON is not a list.
	 */
	private static function legacy_list( mixed $raw ): array {
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			return array();
		}
		$value = json_decode( (string) $raw, true, 64, JSON_THROW_ON_ERROR );
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new RuntimeException( 'Legacy territory geometry is malformed.' );
		}
		return $value;
	}

	/**
	 * Apply exact compare-and-swap writes in ascending number order.
	 *
	 * @param array<string,mixed> $plan Locked compaction plan.
	 * @throws RuntimeException When any guarded write does not match exactly.
	 */
	private static function apply_plan( array $plan ): void {
		global $wpdb;
		$target_id     = (string) $plan['targetId'];
		$target_number = (int) $plan['expectedNumber'];

		if ( Territory_Map_Cards::delete_for_territory( $target_id, null, 'territory.map_card.delete_cascade' ) ) {
			throw new RuntimeException( 'The target acquired a saved map card after preflight and was not deleted.' );
		}
		Db::clear_error();
		$cycle_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE territory_id = %s ORDER BY id LIMIT 1 FOR UPDATE',
				Tables::name( 'territory_allocation_cycles' ),
				$target_id
			)
		);
		if ( Db::has_error() ) {
			throw new RuntimeException( 'Target allocation progress history could not be checked safely.' );
		}
		if ( null !== $cycle_id ) {
			throw new RuntimeException( 'The target acquired allocation progress history after preflight and was not deleted.' );
		}
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE id = %s AND number = %d AND group_id IS NULL',
				Tables::name( 'territories' ),
				$target_id,
				$target_number
			)
		);
		if ( 1 !== Db::assert_write( $deleted, 'The exact target territory could not be deleted.' ) ) {
			throw new RuntimeException( 'The exact target territory delete did not affect one row.' );
		}

		foreach ( $plan['moves'] as $move ) {
			Db::clear_error();
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET number = %d WHERE id = %s AND number = %d AND group_id IS NULL',
					Tables::name( 'territories' ),
					(int) $move['to'],
					(string) $move['id'],
					(int) $move['from']
				)
			);
			if ( 1 !== Db::assert_write( $updated, 'A territory number could not be compacted.' ) ) {
				throw new RuntimeException( 'A territory-number compare-and-swap did not affect one row.' );
			}
		}
	}

	/**
	 * Prove every surviving non-number field and every child row stayed byte-identical.
	 *
	 * @param array<string,mixed>                                                                                                                                                 $plan  Applied compaction plan.
	 * @param array{siteUuid:string,territories:list<array<string,mixed>>,cards:list<array<string,mixed>>,assignments:list<array<string,mixed>>,cycles:list<array<string,mixed>>} $after Locked post-write snapshot.
	 * @throws RuntimeException When any protected state differs.
	 */
	private static function verify_applied( array $plan, array $after ): void {
		$before_rows = array();
		foreach ( $plan['before']['territories'] as $row ) {
			$before_rows[ (string) $row['id'] ] = $row;
		}
		$after_rows = array();
		foreach ( $after['territories'] as $row ) {
			$after_rows[ (string) $row['id'] ] = $row;
		}
		unset( $before_rows[ $plan['targetId'] ] );
		if ( array_keys( $before_rows ) !== array_keys( $after_rows ) ) {
			throw new RuntimeException( 'The surviving territory identifier set changed unexpectedly.' );
		}

		$moves = array();
		foreach ( $plan['moves'] as $move ) {
			$moves[ $move['id'] ] = $move;
		}
		foreach ( $before_rows as $id => $before ) {
			$after_row       = $after_rows[ $id ];
			$expected_number = isset( $moves[ $id ] ) ? (int) $moves[ $id ]['to'] : (int) $before['number'];
			if ( $expected_number !== (int) $after_row['number'] ) {
				throw new RuntimeException( 'A surviving territory has the wrong compacted number.' );
			}
			unset( $before['number'], $after_row['number'] );
			if ( $before !== $after_row ) {
				throw new RuntimeException( 'A protected territory field changed during number compaction.' );
			}
		}

		if ( $plan['before']['cards'] !== $after['cards'] ) {
			throw new RuntimeException( 'A saved territory map card changed during number compaction.' );
		}
		if ( $plan['before']['assignments'] !== $after['assignments'] ) {
			throw new RuntimeException( 'Territory assignment history changed during number compaction.' );
		}
		if ( $plan['before']['cycles'] !== $after['cycles'] ) {
			throw new RuntimeException( 'Territory allocation progress history changed during number compaction.' );
		}
	}

	/**
	 * Verify the durable result once more after commit returned successfully.
	 *
	 * @param array{targetId:string,expectedNumber:int,expectedLocality:string,mode:string,planToken:?string} $request Command request.
	 * @param array<string,mixed>                                                                             $result  Commit summary.
	 * @throws RuntimeException When the durable result is inconsistent.
	 */
	private static function verify_committed( array $request, array $result ): void {
		$snapshot = self::snapshot( $request['expectedNumber'], false );
		$ids      = array_column( $snapshot['territories'], 'id' );
		if ( in_array( $request['targetId'], $ids, true ) ) {
			throw new RuntimeException( 'The deleted territory is still present after commit.' );
		}
		$numbers = array_map( 'intval', array_column( $snapshot['territories'], 'number' ) );
		sort( $numbers, SORT_NUMERIC );
		if ( range( 1, count( $numbers ) ) !== $numbers ) {
			throw new RuntimeException( 'Territory numbers are not contiguous after commit.' );
		}
		if ( count( $result['moves'] ?? array() ) !== (int) ( $result['renumberedCount'] ?? -1 ) ) {
			throw new RuntimeException( 'The committed result summary is inconsistent.' );
		}
	}

	/**
	 * Return only bounded, non-sensitive command output.
	 *
	 * @param array<string,mixed> $plan Verified compaction plan.
	 * @param string              $mode Command mode.
	 * @return array<string,mixed> Safe output.
	 */
	private static function safe_result( array $plan, string $mode ): array {
		return array(
			'mode'               => $mode,
			'targetId'           => $plan['targetId'],
			'deletedNumber'      => $plan['expectedNumber'],
			'renumberedCount'    => count( $plan['moves'] ),
			'resultingMaxNumber' => count( $plan['before']['territories'] ) - 1,
			'planToken'          => $plan['token'],
			'moves'              => $plan['moves'],
		);
	}

	/**
	 * Bound command failures to one plain-text line.
	 *
	 * @param Throwable $error Command failure.
	 * @return string Bounded one-line message.
	 */
	private static function bounded_error( Throwable $error ): string {
		$message = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $error->getMessage() ) ?? '';
		$message = trim( preg_replace( '/\s+/', ' ', $message ) ?? '' );
		return substr( '' !== $message ? $message : 'The operation failed safely.', 0, 300 );
	}
}

if ( ! defined( 'CLM_TERRITORY_COMPACTION_TESTING' ) ) {
	$clm_territory_compaction_args = isset( $args ) && is_array( $args ) ? array_map( 'strval', array_values( $args ) ) : array();
	CLM_Territory_Compaction_Tool::run( $clm_territory_compaction_args );
}
