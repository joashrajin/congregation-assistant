<?php
/**
 * Territory servants: a tick on the publisher record.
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
 * A publisher ticked as "Territory servant" gives out territory cards, marks
 * them returned, answers card requests and prepares the S-13 for the whole
 * congregation, on their phone or in the iPhone/iPad web app. No WordPress
 * account is needed. A WordPress account linked to a ticked publisher also
 * manages territories in WordPress while it holds every active group
 * (Special_Assignments::TERRITORY_SERVANT is derived from the tick).
 *
 * Only the Coordinator and the Service Overseer, through their own role,
 * tick the box. Every check here is a live read: a departed or inactive
 * publisher, or one whose group closed, loses the duty without anyone
 * unticking it. None of these checks consult WordPress capabilities except
 * current_user_can_choose(), so Access may delegate here without recursion.
 * reminder_recipient_participant_ids() reads stored roles and group scopes
 * only when nobody is ticked, and is called from the hourly job alone.
 */
final class Territory_Servants {
	/**
	 * Whether a publisher is a current territory servant.
	 *
	 * Ticked, active, not past their last day in the congregation (site
	 * time), and in an active group.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	public static function participant_is_servant( string $participant_id ): bool {
		global $wpdb;
		if ( '' === $participant_id ) {
			return false;
		}
		Db::clear_error();
		$flag = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT p.is_territory_servant FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE p.id = %s AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 LIMIT 1',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$participant_id,
				current_datetime()->format( 'Y-m-d' )
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The territory servant could not be read safely.' );
		}
		return null !== $flag && 1 === (int) $flag;
	}

	/**
	 * Return active, non-departed participant IDs currently ticked as Territory Servant.
	 *
	 * @return list<string> Active territory servant participant IDs.
	 * @throws \RuntimeException When territory servants cannot be read safely.
	 */
	public static function active_servant_participant_ids(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT p.id FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE p.is_territory_servant = 1 AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY p.id LIMIT 100',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				current_datetime()->format( 'Y-m-d' )
			)
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Active territory servants could not be read safely.' );
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $rows ), static fn( string $id ): bool => '' !== $id ) ) );
	}

	/**
	 * Who is told about publishers' own territory cards: the 90-day and 120-day
	 * reminders and a card whose holder has left.
	 *
	 * The ticked territory servants. When nobody is ticked, the publishers
	 * linked to the accounts that manage territories for every group through
	 * their own role (Coordinator, Service Overseer), who give out cards in
	 * that case.
	 *
	 * @return list<string> Publisher IDs.
	 * @throws \RuntimeException When the recipients cannot be read safely.
	 */
	public static function reminder_recipient_participant_ids(): array {
		$servants = self::active_servant_participant_ids();
		return array() !== $servants ? $servants : self::congregation_manager_participant_ids();
	}

	/**
	 * Active publishers linked to the accounts whose own role manages
	 * territories in every active group.
	 *
	 * Decided from what WordPress already holds: one exact Coordinator or
	 * Service Overseer profile, which carries territory management, and a
	 * current scope over every active group.
	 *
	 * @return list<string> Publisher IDs.
	 * @throws \RuntimeException When the accounts, scopes or links cannot be read safely.
	 */
	private static function congregation_manager_participant_ids(): array {
		$users    = get_users(
			array(
				'role__in' => array( Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER ),
				'number'   => 200,
			)
		);
		$user_ids = array();
		foreach ( is_array( $users ) ? $users : array() as $user ) {
			if ( ! $user instanceof \WP_User || $user->ID <= 0 ) {
				continue;
			}
			$role = Capabilities::exact_congregation_wide_role( $user );
			if (
				in_array( $role, array( Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER ), true )
				&& in_array( Capabilities::MANAGE_TERRITORIES, Capabilities::role_defaults( $role ), true )
			) {
				$user_ids[] = (int) $user->ID;
			}
		}
		if ( array() === $user_ids ) {
			return array();
		}
		$active_groups = Access::verified_active_group_ids();
		if ( array() === $active_groups ) {
			return array();
		}
		$scopes   = Access::verified_user_groups_for_users( $user_ids );
		$user_ids = array_values(
			array_filter(
				$user_ids,
				static fn ( int $user_id ): bool => array() === array_diff( $active_groups, $scopes[ $user_id ] ?? array() )
			)
		);
		$out      = array();
		foreach ( User_Links::for_users( $user_ids ) as $link ) {
			if ( true === ( $link['active'] ?? false ) && '' !== (string) ( $link['participantId'] ?? '' ) ) {
				$out[] = (string) $link['participantId'];
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Whether a WordPress account's active linked publisher is a current territory servant.
	 *
	 * This is the publisher side only; Special_Assignments adds the
	 * every-active-group condition for territory power in WordPress.
	 *
	 * @param int $user_id WordPress user ID.
	 * @throws \RuntimeException When the link or publisher cannot be read safely.
	 */
	public static function linked_participant_is_servant( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$link = User_Links::active_for_user( $user_id );
		return is_array( $link ) && self::participant_is_servant( (string) ( $link['participantId'] ?? '' ) );
	}

	/**
	 * Return the accounts in a bounded directory whose active linked publisher is a current territory servant.
	 *
	 * @param array<int,int> $user_ids WordPress user IDs (at most 500).
	 * @return list<int> Matching user IDs, ascending.
	 * @throws \RuntimeException When the directory cannot be read safely.
	 */
	public static function linked_servant_user_ids( array $user_ids ): array {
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
			throw new \RuntimeException( 'The territory servant directory request is too large.' );
		}
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated fragment is a counted list of %d placeholders.
		$rows = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the bounded generated user-ID list.
			$wpdb->prepare(
				"SELECT l.wp_user_id FROM %i l
				 INNER JOIN %i p ON p.id = l.participant_id
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE l.wp_user_id IN ($placeholders) AND p.is_territory_servant = 1 AND p.active = 1
					AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY l.wp_user_id LIMIT 501",
				...array_merge(
					array( Tables::name( 'user_links' ), Tables::name( 'participants' ), Tables::name( 'groups' ) ),
					$user_ids,
					array( current_datetime()->format( 'Y-m-d' ) )
				)
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 500 ) {
			throw new \RuntimeException( 'The territory servant directory could not be read safely.' );
		}
		$out = array_values( array_unique( array_filter( array_map( 'absint', $rows ) ) ) );
		sort( $out, SORT_NUMERIC );
		return $out;
	}

	/**
	 * Whether the signed-in account may tick or untick territory servants.
	 *
	 * Only an account that manages territories through its own role (the
	 * Coordinator or the Service Overseer) and holds every active group. A
	 * territory servant's power comes from the tick (Access::user_has()), which
	 * WordPress's own user_can() never sees, so a servant cannot choose others.
	 */
	public static function current_user_can_choose(): bool {
		$user = wp_get_current_user();
		if ( ! $user instanceof \WP_User || (int) $user->ID <= 0 || ! self::role_manages_territories( $user ) ) {
			return false;
		}
		try {
			$assigned = Access::verified_user_groups( (int) $user->ID );
			$active   = Access::verified_active_group_ids();
		} catch ( \RuntimeException ) {
			return false;
		}
		return array() !== $active && array() === array_diff( $active, $assigned );
	}

	/**
	 * Whether an account manages territories through its role or stored capabilities.
	 *
	 * WordPress's user_can() reads roles and stored capabilities only; the
	 * plugin adds no user_has_cap filter, and the tick reaches capabilities
	 * only through Access::user_has(). So this is false for a login whose
	 * territory power comes from the tick alone.
	 *
	 * @param \WP_User $user WordPress account.
	 */
	public static function role_manages_territories( \WP_User $user ): bool {
		if ( user_can( $user, Capabilities::MANAGE_TERRITORIES ) ) {
			return true;
		}
		foreach ( Capabilities::aliases_for( Capabilities::MANAGE_TERRITORIES ) as $legacy ) {
			if ( user_can( $user, $legacy ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The WordPress account linked to a publisher whose territory power follows the tick.
	 *
	 * Null when no account is linked, or when the account manages territories
	 * through its role anyway (ticking changes nothing for it). Called under
	 * the access-provisioning lock before the tick changes.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @return array{userId:int,valid:bool}|null The account and whether it is a valid territory servant now.
	 * @throws \RuntimeException When the link cannot be read safely.
	 */
	public static function linked_account_state( string $participant_id ): ?array {
		global $wpdb;
		Db::clear_error();
		$user_id = $wpdb->get_var(
			$wpdb->prepare( 'SELECT wp_user_id FROM %i WHERE participant_id = %s LIMIT 1', Tables::name( 'user_links' ), $participant_id )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The account link could not be read safely.' );
		}
		$user_id = absint( $user_id );
		$user    = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( ! $user instanceof \WP_User || self::role_manages_territories( $user ) ) {
			return null;
		}
		Special_Assignments::clear_cache();
		return array(
			'userId' => $user_id,
			'valid'  => Special_Assignments::user_has_valid_assignment( $user_id, Special_Assignments::TERRITORY_SERVANT ),
		);
	}

	/**
	 * Disconnect the linked account's phones when the tick changed its territory power.
	 *
	 * Mirrors a special-duty change in Roles & Access: admin phones and
	 * pairing links hold the old powers and scopes, so they are revoked and
	 * the account pairs again. Runs inside the transaction that wrote the
	 * tick, after the write (the same connection reads the new tick), so a
	 * failure here undoes the tick and saving again tries again. The
	 * publisher's own participant phones are left connected; they learn the
	 * change on their next request. The caller closes the account's browser
	 * sessions with close_sessions() after the commit.
	 *
	 * @param array{userId:int,valid:bool} $before linked_account_state() before the change.
	 * @return bool Whether the account's power changed and its phones were revoked.
	 * @throws \LogicException When called outside the tick's transaction.
	 */
	public static function revoke_after_tick_change( array $before ): bool {
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'A territory servant tick change is revoked inside its own transaction.' );
		}
		$user_id = (int) $before['userId'];
		Special_Assignments::clear_cache();
		$valid = Special_Assignments::user_has_valid_assignment( $user_id, Special_Assignments::TERRITORY_SERVANT );
		// The validity read must not outlive the transaction: it may still roll back.
		Special_Assignments::clear_cache();
		if ( $user_id <= 0 || $valid === $before['valid'] ) {
			return false;
		}
		Mobile::revoke_user_devices( $user_id );
		Security::require_audit(
			'access.territory_servant_changed',
			'wp_user',
			(string) $user_id,
			null,
			'success',
			array( 'assigned' => $valid )
		);
		return true;
	}

	/**
	 * Close a WordPress account's browser sessions after its territory power changed.
	 *
	 * Called after the tick's transaction committed, when
	 * revoke_after_tick_change() reported a change: the sessions hold the old
	 * powers, so the account signs in again.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	public static function close_sessions( int $user_id ): void {
		if ( $user_id > 0 ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		}
	}
}
