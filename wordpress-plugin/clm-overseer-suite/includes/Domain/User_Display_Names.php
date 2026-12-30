<?php
/**
 * Shared WordPress user display-name lookup helpers.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Resolves WordPress user display names for batch listings and revision history. */
final class User_Display_Names {
	/**
	 * Read trimmed non-empty WordPress display names for positive user IDs in one query.
	 *
	 * @param int[] $user_ids WordPress user IDs; non-positive values and duplicates are ignored.
	 * @return array<int,string> Display name keyed by WordPress user ID.
	 */
	public static function by_ids( array $user_ids ): array {
		$ids = array_values( array_unique( array_filter( $user_ids, static fn ( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$users = get_users(
			array(
				'include' => $ids,
				'number'  => count( $ids ),
				'fields'  => array( 'ID', 'display_name' ),
			)
		);
		$names = array();
		foreach ( is_array( $users ) ? $users : array() as $user ) {
			$name = trim( (string) ( $user->display_name ?? '' ) );
			if ( '' !== $name ) {
				$names[ (int) $user->ID ] = $name;
			}
		}
		return $names;
	}

	/**
	 * Resolve a revision actor without exposing login or contact fields.
	 *
	 * @param array<string,mixed> $row Revision header.
	 */
	public static function revision_actor_name( array $row ): string {
		$user_id = null === ( $row['created_by'] ?? null ) ? 0 : (int) $row['created_by'];
		if ( $user_id <= 0 ) {
			return __( 'System', 'clm-overseer-suite' );
		}
		$user = get_user_by( 'id', $user_id );
		if ( is_object( $user ) && is_string( $user->display_name ?? null ) && '' !== trim( $user->display_name ) ) {
			return (string) $user->display_name;
		}
		return sprintf(
			/* translators: %d is a deleted WordPress user ID retained in revision history. */
			__( 'Former user #%d', 'clm-overseer-suite' ),
			$user_id
		);
	}
}
