<?php
/**
 * Explicit WordPress-user to participant identity links.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Mobile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps login authority and congregation identity separate until an access
 * manager explicitly links them.
 */
final class User_Links {
	/**
	 * Return stored links for a bounded WordPress-user directory.
	 *
	 * Missing or null participant links are omitted. Callers remain responsible
	 * for deciding whether the current operator may see participant details.
	 *
	 * @param array<int,int> $user_ids WordPress user IDs.
	 * @return array<int,array<string,mixed>> Links keyed by WordPress user ID.
	 * @throws \RuntimeException When the bounded directory cannot be read safely.
	 */
	public static function for_users( array $user_ids ): array {
		global $wpdb;

		$user_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $user_ids ),
					static fn ( int $user_id ): bool => $user_id > 0
				)
			)
		);
		if ( array() === $user_ids ) {
			return array();
		}
		if ( count( $user_ids ) > 500 ) {
			throw new \RuntimeException( 'The account-link directory request is too large.' );
		}

		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		$arguments    = array_merge(
			array(
				Tables::name( 'user_links' ),
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
			),
			$user_ids
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated fragment is a counted list of %d placeholders.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the bounded generated user-ID list.
			$wpdb->prepare(
				"SELECT l.id,l.wp_user_id,l.participant_id,l.updated_at,
					p.group_id,p.first_name,p.last_name,p.active AS participant_active,
					g.label AS group_label,g.active AS group_active,g.deleted_at AS group_deleted_at
				 FROM %i l
				 LEFT JOIN %i p ON p.id = l.participant_id
				 LEFT JOIN %i g ON g.id = p.group_id
				 WHERE l.participant_id IS NOT NULL AND l.wp_user_id IN ($placeholders)
				 ORDER BY l.wp_user_id
				 LIMIT 501",
				...$arguments
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 500 ) {
			throw new \RuntimeException( 'The account-link directory could not be read safely.' );
		}

		$out = array();
		foreach ( $rows as $row ) {
			$link = self::shape( $row );
			if ( null !== $link ) {
				$out[ (int) $link['wpUserId'] ] = $link;
			}
		}
		return $out;
	}

	/**
	 * Return one stored link, including inactive or dangling state.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string,mixed>|null Stored link.
	 */
	public static function for_user( int $user_id ): ?array {
		return self::read_user_link( $user_id, false );
	}

	/**
	 * Return one active link suitable for a new administrator pairing.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string,mixed>|null Active link.
	 */
	public static function active_for_user( int $user_id ): ?array {
		$link = self::for_user( $user_id );
		return is_array( $link ) && true === $link['active'] ? $link : null;
	}

	/**
	 * The publishers behind the accounts of some roles, to tell them something.
	 *
	 * @param string[] $roles Plugin roles to look through.
	 * @param callable $may   Whether an account may do what the message is about.
	 * @phpstan-param callable(\WP_User): bool $may
	 * @return list<string> Publisher ids of active links.
	 * @throws \RuntimeException When the links cannot be read safely.
	 */
	public static function publishers_of_roles( array $roles, callable $may ): array {
		$users = get_users(
			array(
				'role__in' => $roles,
				'number'   => 200,
			)
		);
		$ids   = array();
		foreach ( is_array( $users ) ? $users : array() as $user ) {
			if ( $user instanceof \WP_User && $user->ID > 0 && $may( $user ) ) {
				$ids[] = (int) $user->ID;
			}
		}
		$out = array();
		foreach ( self::for_users( $ids ) as $link ) {
			if ( true === ( $link['active'] ?? false ) && '' !== (string) ( $link['participantId'] ?? '' ) ) {
				$out[] = (string) $link['participantId'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Require an administrator device/grant identity to match the current link.
	 *
	 * An inactive or dangling stored link never degrades to an unlinked identity.
	 * This makes link changes fail closed even if proactive device cleanup fails.
	 *
	 * @param int         $user_id              WordPress user ID.
	 * @param string|null $stored_participant_id Participant ID snapshotted on the device/grant.
	 */
	public static function admin_binding_matches( int $user_id, ?string $stored_participant_id ): bool {
		return true === self::admin_binding_state( $user_id, $stored_participant_id )['matches'];
	}

	/**
	 * Return the current link and whether it matches a stored admin identity.
	 *
	 * @param int         $user_id               WordPress user ID.
	 * @param string|null $stored_participant_id Participant ID stored on a grant/device.
	 * @return array{matches:bool,link:array<string,mixed>|null}
	 */
	public static function admin_binding_state( int $user_id, ?string $stored_participant_id ): array {
		$link = self::for_user( $user_id );
		if ( null === $link ) {
			return array(
				'matches' => null === $stored_participant_id,
				'link'    => null,
			);
		}
		if ( true !== $link['active'] || null === $stored_participant_id ) {
			return array(
				'matches' => false,
				'link'    => $link,
			);
		}
		return array(
			'matches' => hash_equals( (string) $link['participantId'], $stored_participant_id ),
			'link'    => $link,
		);
	}

	/**
	 * Reject an access profile that excludes its linked participant's group.
	 *
	 * A dormant account with no operational group scope may keep its explicit
	 * link, but any active role must include the linked participant's active group.
	 *
	 * @param int            $user_id  WordPress user ID.
	 * @param array<int,int> $group_ids Prospective active group scopes.
	 * @throws Domain_Error When the stored link is inactive or outside the prospective scope.
	 */
	public static function assert_access_groups_compatible( int $user_id, array $group_ids ): void {
		if ( array() === $group_ids ) {
			return;
		}
		$link = self::for_user( $user_id );
		if ( null === $link ) {
			return;
		}
		if ( true !== $link['active'] ) {
			throw new Domain_Error(
				'Unlink the unavailable participant before activating this account.',
				409,
				'participant_link_inactive'
			);
		}
		if ( ! in_array( (int) $link['groupId'], $group_ids, true ) ) {
			throw new Domain_Error(
				'The linked participant must belong to one of this account’s authorized groups.',
				409,
				'participant_link_scope'
			);
		}
	}

	/**
	 * Link, switch, or unlink one WordPress account.
	 *
	 * @param int                 $user_id Target WordPress user ID.
	 * @param array<string,mixed> $input   participantId and optimistic revision.
	 * @return array<string,mixed>|null Persisted link, or null after unlinking.
	 * @throws Domain_Error When authorization, validation, concurrency, or uniqueness fails.
	 */
	public static function update( int $user_id, array $input ): ?array {
		global $wpdb;

		Security::require_cap( Capabilities::MANAGE_ACCESS );
		Security::require_browser_session();
		Input::assert_exact_keys( $input, array( 'participantId', 'expectedRevision' ), 'participant link' );

		if ( ! array_key_exists( 'participantId', $input ) || ! array_key_exists( 'expectedRevision', $input ) ) {
			throw new Domain_Error( 'The participant-link request is incomplete.' );
		}
		$participant_id = null;
		if ( null !== $input['participantId'] ) {
			$participant_id = Input::id( $input['participantId'], 'participantId' );
		}
		$expected_revision = $input['expectedRevision'];
		if (
			null !== $expected_revision
			&& (
				! is_string( $expected_revision )
				|| 1 !== preg_match( '/^[a-f0-9]{64}$/', $expected_revision )
			)
		) {
			throw new Domain_Error( 'The participant-link revision is invalid.', 400, 'invalid_revision' );
		}

		Access::with_provisioning_lock(
			static function () use ( $wpdb, $user_id, $participant_id, $expected_revision ): void {
				Security::require_fresh_cap( Capabilities::MANAGE_ACCESS );
				Security::require_browser_session();
				$user = get_user_by( 'id', $user_id );
				if (
					! $user instanceof \WP_User
					|| ! is_user_member_of_blog( $user_id, get_current_blog_id() )
				) {
					throw new Domain_Error( 'The selected WordPress user does not belong to this site.', 404, 'not_found' );
				}

				Db::transaction(
					static function () use ( $wpdb, $user_id, $participant_id, $expected_revision ): void {
						$before = self::read_user_link( $user_id, false );

						// Participant updates lock their row before checking account
						// links. Keep the same participant -> link ordering here. The
						// locked link read below deliberately projects participant and
						// group display fields with a separate non-locking query, so it
						// cannot add a participant -> group lock edge.
						$participant_ids = array_values(
							array_unique(
								array_filter(
									array(
										is_array( $before ) ? (string) $before['participantId'] : null,
										$participant_id,
									),
									static fn ( mixed $id ): bool => is_string( $id ) && '' !== $id
								)
							)
						);
						sort( $participant_ids, SORT_STRING );
						$locked_participants = array();
						foreach ( $participant_ids as $locked_participant_id ) {
							Db::clear_error();
							$row = $wpdb->get_row(
								$wpdb->prepare(
									'SELECT id,group_id,first_name,last_name,active AS participant_active,leave_date
									 FROM %i
									 WHERE id = %s
									 FOR UPDATE',
									Tables::name( 'participants' ),
									$locked_participant_id
								),
								ARRAY_A
							);
							if ( Db::has_error() ) {
								throw new \RuntimeException( 'The participant link target could not be locked.' );
							}
							if ( is_array( $row ) ) {
								Db::clear_error();
								$group = $wpdb->get_row(
									$wpdb->prepare(
										'SELECT label AS group_label,active AS group_active,deleted_at AS group_deleted_at
										 FROM %i
										 WHERE id = %d
										 LIMIT 1',
										Tables::name( 'groups' ),
										(int) $row['group_id']
									),
									ARRAY_A
								);
								if ( Db::has_error() ) {
									throw new \RuntimeException( 'The participant link group could not be read safely.' );
								}
								if ( is_array( $group ) ) {
									$row = array_merge( $row, $group );
								}
								$locked_participants[ $locked_participant_id ] = $row;
							}
						}

						$current = self::read_user_link( $user_id, true );
						Db::clear_error();
						$stored_link_id = $wpdb->get_var(
							$wpdb->prepare(
								'SELECT id FROM %i WHERE wp_user_id = %d LIMIT 1 FOR UPDATE',
								Tables::name( 'user_links' ),
								$user_id
							)
						);
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'The account-link row could not be locked.' );
						}
						if ( ! hash_equals( self::revision_or_empty( $current ), (string) ( $expected_revision ?? '' ) ) ) {
							throw new Domain_Error(
								'This participant link changed after the page loaded. Refresh and review it before saving.',
								409,
								'participant_link_changed'
							);
						}
						$current_id = is_array( $current ) ? (string) $current['participantId'] : null;
						if ( $current_id === $participant_id ) {
							return;
						}

						$group_id = null;
						if ( null !== $participant_id ) {
							// A new link needs a current participant: active and not past
							// the last day (inclusive, site time). Keeping or removing an
							// existing link to someone who has left returns above or
							// skips this block.
							$target     = $locked_participants[ $participant_id ] ?? null;
							$leave_date = is_array( $target ) ? (string) ( $target['leave_date'] ?? '' ) : '';
							if (
								! is_array( $target )
								|| 1 !== (int) ( $target['participant_active'] ?? 0 )
								|| ( '' !== $leave_date && $leave_date < Input::today() )
								|| 1 !== (int) ( $target['group_active'] ?? 0 )
								|| ! empty( $target['group_deleted_at'] )
							) {
								throw new Domain_Error( 'Choose an active participant in an active group.', 409, 'participant_inactive' );
							}
							$group_id = (int) $target['group_id'];
							Security::require_group( $group_id, Capabilities::VIEW_GROUP_MEMBERS );
							$target_groups = Access::user_groups( $user_id );
							if ( array() !== $target_groups && ! in_array( $group_id, $target_groups, true ) ) {
								throw new Domain_Error(
									'The linked participant must belong to one of this account’s authorized groups.',
									409,
									'participant_link_scope'
								);
							}

							Db::clear_error();
							$other_user = $wpdb->get_var(
								$wpdb->prepare(
									'SELECT wp_user_id FROM %i WHERE participant_id = %s AND wp_user_id <> %d LIMIT 1 FOR UPDATE',
									Tables::name( 'user_links' ),
									$participant_id,
									$user_id
								)
							);
							if ( Db::has_error() ) {
								throw new \RuntimeException( 'The participant link could not be checked safely.' );
							}
							if ( null !== $other_user ) {
								throw new Domain_Error(
									'That participant is already linked to another WordPress account.',
									409,
									'participant_already_linked'
								);
							}
						}

						$now = Input::now();
						if ( is_string( $stored_link_id ) && '' !== $stored_link_id ) {
							$result = $wpdb->update(
								Tables::name( 'user_links' ),
								array(
									'id'             => Input::uuid(),
									'participant_id' => $participant_id,
									'updated_at'     => $now,
								),
								array( 'wp_user_id' => $user_id ),
								array( '%s', '%s', '%s' ),
								array( '%d' )
							);
						} else {
							$result = $wpdb->insert(
								Tables::name( 'user_links' ),
								array(
									'id'             => Input::uuid(),
									'wp_user_id'     => $user_id,
									'participant_id' => $participant_id,
									'legacy_email'   => null,
									'legacy_name'    => null,
									'created_at'     => $now,
									'updated_at'     => $now,
								),
								array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
							);
						}
						if ( false === $result ) {
							if ( Db::is_duplicate_error( (string) $wpdb->last_error ) ) {
								throw new Domain_Error(
									'That participant is already linked to another WordPress account.',
									409,
									'participant_already_linked'
								);
							}
							throw new \RuntimeException( 'The participant link could not be saved.' );
						}

						$status         = null === $participant_id
							? 'unlinked'
							: ( null === $current_id ? 'linked' : 'relinked' );
						$audit_group_id = $group_id;
						if (
							null === $audit_group_id
							&& is_array( $current )
							&& is_int( $current['groupId'] ?? null )
							&& $current['groupId'] > 0
						) {
							$audit_group_id = $current['groupId'];
						}
						Security::require_audit(
							'access.participant_link_updated',
							'wp_user',
							(string) $user_id,
							$audit_group_id,
							'success',
							array( 'status' => $status )
						);
						// Pairing is serialized by the same provisioning mutex.
						// Revoke in this transaction so a failed cleanup rolls back
						// the link and its audit event together.
						Mobile::revoke_admin_user_devices( $user_id );
					}
				);
			}
		);

		return self::for_user( $user_id );
	}

	/**
	 * Remove an account link during WordPress privacy erasure/deletion.
	 *
	 * The caller owns authorization, audit, and the provisioning mutex.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{changed:bool,verified:bool}
	 */
	public static function remove_for_user( int $user_id ): array {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return array(
				'changed'  => false,
				'verified' => false,
			);
		}
		try {
			$changed = Db::transaction(
				static function () use ( $wpdb, $user_id ): bool {
					$table = Tables::name( 'user_links' );
					Db::clear_error();
					$existing = $wpdb->get_var(
						$wpdb->prepare( 'SELECT id FROM %i WHERE wp_user_id = %d LIMIT 1 FOR UPDATE', $table, $user_id )
					);
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The participant link could not be read for erasure.' );
					}
					if ( null === $existing ) {
						return false;
					}
					Db::assert_write(
						$wpdb->delete( $table, array( 'wp_user_id' => $user_id ), array( '%d' ) ),
						'The participant link could not be erased.'
					);
					return true;
				}
			);
			return array(
				'changed'  => true === $changed,
				'verified' => true,
			);
		} catch ( \Throwable ) {
			return array(
				'changed'  => false,
				'verified' => false,
			);
		}
	}

	/**
	 * Read one link, optionally locking the user-link row.
	 *
	 * @param int  $user_id WordPress user ID.
	 * @param bool $lock    Whether to lock the link row for update.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the stored link cannot be read safely.
	 */
	private static function read_user_link( int $user_id, bool $lock ): ?array {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( $lock ) {
			Db::clear_error();
			$link_row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id,wp_user_id,participant_id,updated_at
					 FROM %i
					 WHERE wp_user_id = %d
					 LIMIT 1 FOR UPDATE',
					Tables::name( 'user_links' ),
					$user_id
				),
				ARRAY_A
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The participant link could not be read safely.' );
			}
			if ( ! is_array( $link_row ) || '' === (string) ( $link_row['participant_id'] ?? '' ) ) {
				return null;
			}

			// FOR UPDATE OF is not portable across the supported MariaDB versions.
			// Lock only the identity row above; display state is not an authorization
			// decision here and is projected with a normal consistent read.
			Db::clear_error();
			$projection = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT p.group_id,p.first_name,p.last_name,p.active AS participant_active,
						g.label AS group_label,g.active AS group_active,g.deleted_at AS group_deleted_at
					 FROM %i p
					 LEFT JOIN %i g ON g.id = p.group_id
					 WHERE p.id = %s
					 LIMIT 1',
					Tables::name( 'participants' ),
					Tables::name( 'groups' ),
					(string) $link_row['participant_id']
				),
				ARRAY_A
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The participant link could not be read safely.' );
			}
			if ( is_array( $projection ) ) {
				$link_row = array_merge( $link_row, $projection );
			}
			return self::shape( $link_row );
		}

		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT l.id,l.wp_user_id,l.participant_id,l.updated_at,
					p.group_id,p.first_name,p.last_name,p.active AS participant_active,
					g.label AS group_label,g.active AS group_active,g.deleted_at AS group_deleted_at
				 FROM %i l
				 LEFT JOIN %i p ON p.id = l.participant_id
				 LEFT JOIN %i g ON g.id = p.group_id
				 WHERE l.wp_user_id = %d AND l.participant_id IS NOT NULL
				 LIMIT 1',
				Tables::name( 'user_links' ),
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$user_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The participant link could not be read safely.' );
		}
		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Shape one internal link row.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed>|null
	 */
	private static function shape( array $row ): ?array {
		$participant_id = (string) ( $row['participant_id'] ?? '' );
		if ( '' === $participant_id ) {
			return null;
		}
		$group_id         = isset( $row['group_id'] ) && is_numeric( $row['group_id'] )
			? (int) $row['group_id']
			: null;
		$active           = null !== $group_id
			&& 1 === (int) ( $row['participant_active'] ?? 0 )
			&& 1 === (int) ( $row['group_active'] ?? 0 )
			&& empty( $row['group_deleted_at'] );
		$link             = array(
			'linkId'            => (string) $row['id'],
			'wpUserId'          => (int) $row['wp_user_id'],
			'participantId'     => $participant_id,
			'groupId'           => $group_id,
			'displayName'       => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
			'groupLabel'        => null === $group_id ? '' : (string) ( $row['group_label'] ?? '' ),
			'participantActive' => 1 === (int) ( $row['participant_active'] ?? 0 ),
			'groupActive'       => 1 === (int) ( $row['group_active'] ?? 0 ) && empty( $row['group_deleted_at'] ),
			'active'            => $active,
			'updatedAt'         => (string) ( $row['updated_at'] ?? '' ),
		);
		$link['revision'] = self::revision( $link );
		return $link;
	}

	/**
	 * Return an opaque optimistic-concurrency revision for one link.
	 *
	 * @param array<string,mixed> $link Shaped account link.
	 */
	private static function revision( array $link ): string {
		return hash(
			'sha256',
			(string) $link['linkId']
				. '|'
				. (string) $link['participantId']
				. '|'
				. (string) $link['updatedAt']
		);
	}

	/**
	 * Normalize a missing link to the empty optimistic revision.
	 *
	 * @param array<string,mixed>|null $link Shaped account link.
	 */
	private static function revision_or_empty( ?array $link ): string {
		return is_array( $link ) ? (string) $link['revision'] : '';
	}
}
