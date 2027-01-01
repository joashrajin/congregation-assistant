<?php
/**
 * Shared transactional group-ownership reassignment for group combinations and
 * for groups that are retired or deactivated.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Re-scopes live and saved revision assignments when one group is combined into another.
 */
final class Group_Combine_Reassignment {
	/**
	 * Reassign live and saved revision assignment rows from a retiring group to its target.
	 *
	 * The caller owns the outer database transaction and group locks. This helper enforces
	 * the active-transaction and group-ID guards, locks up to 5,001 live rows and saved
	 * detail rows with FOR UPDATE, updates group ownership with exact row-count checks, and
	 * re-authenticates state tokens for revisions that bind group ownership.
	 *
	 * @param int      $source_group_id      Retiring group identifier.
	 * @param int      $target_group_id      Destination group identifier.
	 * @param string   $label                Lowercase domain label for error messages (e.g. 'meeting' or 'support').
	 * @param string   $assignments_table    Unprefixed live assignments table name.
	 * @param string   $details_table        Unprefixed revision detail table name.
	 * @param string   $revisions_table      Unprefixed revision header table name.
	 * @param callable $load_revision        Loads and optionally locks one revision header by ID.
	 * @param callable $load_revision_rows   Loads and optionally locks all detail rows for one revision.
	 * @param callable $uses_group_ownership Whether the revision's state token authenticates group ownership.
	 * @param callable $build_state_token    Computes the re-authenticated state token for a revision's rows.
	 * @phpstan-param callable(string, bool): array<string,mixed>                      $load_revision
	 * @phpstan-param callable(string, bool): list<array<string,mixed>>                $load_revision_rows
	 * @phpstan-param callable(array<string,mixed>): bool                              $uses_group_ownership
	 * @phpstan-param callable(array<string,mixed>, list<array<string,mixed>>): string $build_state_token
	 * @return array{assignments:int,revisions:int} Moved live and saved detail rows.
	 * @throws \RuntimeException When the migration cannot be completed safely.
	 */
	public static function reassign_ownership(
		int $source_group_id,
		int $target_group_id,
		string $label,
		string $assignments_table,
		string $details_table,
		string $revisions_table,
		callable $load_revision,
		callable $load_revision_rows,
		callable $uses_group_ownership,
		callable $build_state_token
	): array {
		global $wpdb;
		$title = ucfirst( $label );
		if ( ! Db::in_transaction() ) {
			self::fail( $title . ' assignment group migration requires an active transaction.' );
		}
		if ( 0 >= $source_group_id || 0 >= $target_group_id || $target_group_id === $source_group_id ) {
			self::fail( $title . ' assignment group migration received invalid groups.' );
		}

		$limit       = 5001;
		$assignments = Tables::name( $assignments_table );
		Db::clear_error();
		$live_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE',
				$assignments,
				$source_group_id,
				$limit
			)
		);
		if ( Db::has_error() || ! is_array( $live_ids ) || count( $live_ids ) >= $limit ) {
			self::fail( $title . ' assignments exceed the group-combine limit.' );
		}
		$live_count = count( $live_ids );
		if ( $live_count > 0 ) {
			$moved = Db::assert_write(
				$wpdb->update( $assignments, array( 'group_id' => $target_group_id ), array( 'group_id' => $source_group_id ) ),
				$title . ' assignments could not be re-scoped.'
			);
			if ( $moved !== $live_count ) {
				self::fail( $title . ' assignments changed during the group combination.' );
			}
		}

		$details = Tables::name( $details_table );
		Db::clear_error();
		$source_detail_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE',
				$details,
				$source_group_id,
				$limit
			)
		);
		if ( Db::has_error() || ! is_array( $source_detail_ids ) || count( $source_detail_ids ) >= $limit ) {
			self::fail( 'Saved ' . $label . ' assignments exceed the group-combine limit.' );
		}
		Db::clear_error();
		$revision_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT revision_id FROM %i WHERE group_id = %d ORDER BY BINARY revision_id LIMIT %d FOR UPDATE',
				$details,
				$source_group_id,
				$limit
			)
		);
		if ( Db::has_error() || ! is_array( $revision_ids ) || count( $revision_ids ) >= $limit ) {
			self::fail( 'Saved ' . $label . ' versions exceed the group-combine limit.' );
		}

		$moved_details = 0;
		foreach ( $revision_ids as $raw_revision_id ) {
			$revision_id = Input::id( $raw_revision_id, 'revisionId' );
			$revision    = $load_revision( $revision_id, true );
			$rows        = $load_revision_rows( $revision_id, true );
			if ( count( $rows ) !== (int) ( $revision['assignment_count'] ?? -1 ) ) {
				self::fail( 'A saved ' . $label . ' version became incomplete during the group combination.' );
			}
			$source_rows = array_values(
				array_filter( $rows, static fn( array $row ): bool => (int) ( $row['group_id'] ?? 0 ) === $source_group_id )
			);
			if ( array() === $source_rows ) {
				self::fail( 'A saved ' . $label . ' version changed during the group combination.' );
			}
			$moved = Db::assert_write(
				$wpdb->update(
					$details,
					array( 'group_id' => $target_group_id ),
					array(
						'revision_id' => $revision_id,
						'group_id'    => $source_group_id,
					)
				),
				'Saved ' . $label . ' assignments could not be re-scoped.'
			);
			if ( count( $source_rows ) !== $moved ) {
				self::fail( 'Saved ' . $label . ' assignments changed during the group combination.' );
			}
			$moved_details += $moved;

			if ( $uses_group_ownership( $revision ) ) {
				$updated = Db::assert_write(
					$wpdb->update(
						Tables::name( $revisions_table ),
						array(
							'state_token' => $build_state_token( $revision, $rows ),
						),
						array( 'id' => $revision_id )
					),
					'Saved ' . $label . ' version metadata could not be re-authenticated.'
				);
				if ( 1 !== $updated ) {
					self::fail( 'Saved ' . $label . ' version metadata changed during the group combination.' );
				}
			}
		}
		if ( count( $source_detail_ids ) !== $moved_details ) {
			self::fail( 'Saved ' . $label . ' assignments were not completely re-scoped.' );
		}

		return array(
			'assignments' => $live_count,
			'revisions'   => $moved_details,
		);
	}

	/**
	 * Give the live and saved assignments of a group that is no longer active to the groups of their people.
	 *
	 * Every reader and writer of a month asks for the rows of active groups only, so rows left with
	 * the old group would be hidden and would block the whole month. Unlike a combination the rows
	 * can go to several groups. The caller owns the transaction and has deactivated the group.
	 *
	 * @param int      $source_group_id      Group that is no longer active.
	 * @param callable $group_for            The active group for one participant identifier.
	 * @param string   $label                Lowercase domain label for error messages (e.g. 'meeting' or 'support').
	 * @param string   $assignments_table    Unprefixed live assignments table name.
	 * @param string   $details_table        Unprefixed revision detail table name.
	 * @param string   $revisions_table      Unprefixed revision header table name.
	 * @param callable $load_revision        Loads and optionally locks one revision header by ID.
	 * @param callable $load_revision_rows   Loads and optionally locks all detail rows for one revision.
	 * @param callable $uses_group_ownership Whether the revision's state token authenticates group ownership.
	 * @param callable $build_state_token    Computes the state token for a revision's rows as they are given to it.
	 * @phpstan-param callable(string): int                                            $group_for
	 * @phpstan-param callable(string, bool): array<string,mixed>                      $load_revision
	 * @phpstan-param callable(string, bool): list<array<string,mixed>>                $load_revision_rows
	 * @phpstan-param callable(array<string,mixed>): bool                              $uses_group_ownership
	 * @phpstan-param callable(array<string,mixed>, list<array<string,mixed>>): string $build_state_token
	 * @return array{assignments:int,revisions:int} Moved live and saved detail rows.
	 * @throws \RuntimeException When the rows cannot be moved completely.
	 */
	public static function reassign_to_people(
		int $source_group_id,
		callable $group_for,
		string $label,
		string $assignments_table,
		string $details_table,
		string $revisions_table,
		callable $load_revision,
		callable $load_revision_rows,
		callable $uses_group_ownership,
		callable $build_state_token
	): array {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			self::fail( ucfirst( $label ) . ' assignment group migration requires an active transaction.' );
		}
		$target_for = static function ( mixed $participant_id ) use ( $group_for, $source_group_id, $label ): int {
			$target = $group_for( (string) $participant_id );
			if ( 0 >= $target || $target === $source_group_id ) {
				self::fail( ucfirst( $label ) . ' assignment group migration received invalid groups.' );
			}
			return $target;
		};

		$assignments = Tables::name( $assignments_table );
		$live        = 0;
		foreach ( self::distinct_values( $assignments, 'participant_id', $source_group_id, $label ) as $participant_id ) {
			$live += Db::assert_write(
				$wpdb->update(
					$assignments,
					array( 'group_id' => $target_for( $participant_id ) ),
					array(
						'group_id'       => $source_group_id,
						'participant_id' => $participant_id,
					)
				),
				ucfirst( $label ) . ' assignments could not be given to the groups of their people.'
			);
		}

		$details = Tables::name( $details_table );
		$saved   = 0;
		foreach ( self::distinct_values( $details, 'revision_id', $source_group_id, $label ) as $revision_id ) {
			$revision = $load_revision( $revision_id, true );
			$rows     = $load_revision_rows( $revision_id, true );
			foreach ( $rows as $index => $row ) {
				if ( (int) ( $row['group_id'] ?? 0 ) !== $source_group_id ) {
					continue;
				}
				$rows[ $index ]['group_id'] = $target_for( $row['participant_id'] ?? '' );
				$saved                     += Db::assert_write(
					$wpdb->update( $details, array( 'group_id' => $rows[ $index ]['group_id'] ), array( 'id' => $row['id'] ) ),
					'Saved ' . $label . ' assignments could not be given to the groups of their people.'
				);
			}
			// A version whose rows are not all there stays refused: its count is checked too when it is restored.
			if ( $uses_group_ownership( $revision ) ) {
				Db::assert_write(
					$wpdb->update(
						Tables::name( $revisions_table ),
						array( 'state_token' => $build_state_token( $revision, $rows ) ),
						array( 'id' => $revision_id )
					),
					'Saved ' . $label . ' version metadata could not be re-authenticated.'
				);
			}
		}
		return array(
			'assignments' => $live,
			'revisions'   => $saved,
		);
	}

	/**
	 * The people or the saved versions that a group still has rows for.
	 *
	 * @param string $table    Prefixed table name.
	 * @param string $column   participant_id or revision_id.
	 * @param int    $group_id Group that is no longer active.
	 * @param string $label    Domain label for the error message.
	 * @return list<string>
	 */
	private static function distinct_values( string $table, string $column, int $group_id, string $label ): array {
		global $wpdb;
		Db::clear_error();
		$values = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE group_id = %d ORDER BY %i', $column, $table, $group_id, $column ) );
		if ( Db::has_error() || ! is_array( $values ) ) {
			self::fail( ucfirst( $label ) . ' assignments of a group could not be read.' );
		}
		return array_values( array_map( static fn( mixed $value ): string => Input::id( $value, $column ), $values ) );
	}

	/**
	 * Throw a RuntimeException for an internal migration invariant violation.
	 *
	 * @param string $message Internal diagnostic message composed from fixed domain labels.
	 * @return never
	 * @throws \RuntimeException Always thrown with the supplied message.
	 */
	private static function fail( string $message ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal diagnostic message; never rendered as HTML.
		throw new \RuntimeException( $message );
	}
}
