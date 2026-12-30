<?php
/**
 * Small REST-facing projections and cross-domain operations.
 *
 * These methods intentionally return only the data needed by the private
 * overseer console. Domain services remain responsible for record validation,
 * encryption, group checks, and audit writes.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Rest;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Audit;
use CLM\OverseerSuite\Audit_Labels;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Tables;
use CLM\OverseerSuite\Domain\User_Links;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Sensitive_Access;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Provide privacy-minimized aggregate and access-management projections. */
final class Oversight {
	/** The Audit Log counts entries up to here, so that a big log stays quick. */
	private const AUDIT_COUNT_LIMIT = 10000;

	/**
	 * Return the current user's explicit scope and capability-bounded counts.
	 *
	 * @return array<string,mixed> Current overseer projection.
	 */
	public static function me(): array {
		global $wpdb;

		Security::require_cap( Capabilities::ACCESS_CONSOLE );
		$user      = wp_get_current_user();
		$group_ids = Security::current_user_groups();
		$groups    = array();
		if ( $group_ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
			$table        = Installer::table( 'groups' );
			// The IN fragment is a counted list containing only %d placeholders.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// The interpolated fragment contains only a counted list of %d placeholders.
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					"SELECT id, public_id, label FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL AND id IN ({$placeholders}) ORDER BY display_order,id",
					$table,
					...$group_ids
				),
				ARRAY_A
			);
			$rows = is_array( $rows ) ? $rows : array();
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$groups = array_map(
				static fn ( array $row ): array => array(
					'id'       => (int) $row['id'],
					'publicId' => (string) $row['public_id'],
					'label'    => (string) $row['label'],
				),
				$rows
			);
		}

		$capabilities = array();
		foreach ( Capabilities::all() as $capability ) {
			$capabilities[ $capability ] = Security::can( $capability );
		}

		return array(
			'id'           => (int) $user->ID,
			'login'        => (string) $user->user_login,
			'name'         => (string) $user->display_name,
			'email'        => (string) $user->user_email,
			'groupIds'     => $group_ids,
			'groups'       => $groups,
			'capabilities' => $capabilities,
			'stats'        => self::scoped_stats( $group_ids ),
		);
	}

	/**
	 * Minimal participant directory for assignment controls.
	 *
	 * Notes, ratings, approvals, away periods, and service reports are omitted.
	 * Active participants come with their leave date (the inclusive last day, in
	 * site time), so the support roster offers each role, week by week, only the
	 * people still in the congregation on the meetings that role serves at, as
	 * the server checks when saving. A week before someone's last day can still
	 * be filled in for them. The list only offers people for assignments; saved
	 * assignments carry their own names.
	 *
	 * @return list<array<string,mixed>> Scope-filtered participants.
	 * @throws Domain_Error When no assignment capability is available.
	 */
	public static function participant_directory(): array {
		global $wpdb;

		$capability = null;
		foreach (
			array(
				Capabilities::MANAGE_MEETING_PROGRAM,
				Capabilities::MANAGE_SUPPORT_ROSTER,
				Capabilities::MANAGE_PUBLIC_TALKS,
			) as $candidate
		) {
			if ( Security::can( $candidate ) ) {
				$capability = $candidate;
				break;
			}
		}
		if ( null === $capability ) {
			throw new Domain_Error( 'You are not allowed to use the assignment directory.', 403, 'forbidden' );
		}

		$groups = Security::current_user_groups();
		if ( ! $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, $capability );
		}

		$table        = Installer::table( 'participants' );
		$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		// The IN fragment is a counted list containing only %d placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// The interpolated fragment contains only a counted list of %d placeholders.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				"SELECT id, group_id, first_name, last_name, gender, leave_date
				 FROM %i
				 WHERE active = 1 AND group_id IN ({$placeholders})
				 ORDER BY last_name, first_name LIMIT 2000",
				$table,
				...$groups
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array_map(
			static fn ( array $row ): array => array(
				'id'        => (string) $row['id'],
				'groupId'   => (int) $row['group_id'],
				'firstName' => (string) $row['first_name'],
				'lastName'  => (string) $row['last_name'],
				'gender'    => (string) $row['gender'],
				'active'    => true,
				'leaveDate' => null === ( $row['leave_date'] ?? null ) ? null : (string) $row['leave_date'],
			),
			$rows
		);
	}

	/**
	 * Minimal participant directory for emergency-family membership controls.
	 *
	 * This deliberately omits ratings, approvals, notes, availability, and all
	 * emergency-record data. Inactive people remain visible so an existing
	 * family can be edited without silently dropping a member. People past
	 * their last day (the leave date is inclusive, in site time) stay listed
	 * too, marked inactive even while their Active tick is still on.
	 *
	 * @return array<int,array{id:string,groupId:int,firstName:string,lastName:string,active:bool}>
	 */
	public static function emergency_participant_directory(): array {
		global $wpdb;

		Security::require_cap( Capabilities::MANAGE_EMERGENCY );
		$groups = Security::current_user_groups();
		if ( ! $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, Capabilities::MANAGE_EMERGENCY );
		}

		$table        = Installer::table( 'participants' );
		$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		// The IN fragment is a counted list containing only %d placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// The interpolated fragment contains only a counted list of %d placeholders.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				"SELECT id, group_id, first_name, last_name, active, leave_date
				 FROM %i WHERE group_id IN ({$placeholders})
				 ORDER BY last_name, first_name LIMIT 2000",
				$table,
				...$groups
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$today = Input::today();

		return array_map(
			static fn ( array $row ): array => array(
				'id'        => (string) $row['id'],
				'groupId'   => (int) $row['group_id'],
				'firstName' => (string) $row['first_name'],
				'lastName'  => (string) $row['last_name'],
				'active'    => 1 === (int) $row['active']
					&& ( null === ( $row['leave_date'] ?? null ) || (string) $row['leave_date'] >= $today ),
			),
			$rows
		);
	}

	/**
	 * Return only overseers mapped to one of the current territory manager's
	 * groups. Emails, logins, roles, and unrelated WordPress accounts are not
	 * exposed to the operational territory screen.
	 *
	 * @return array<int,array{id:int,displayName:string,groupIds:int[]}>
	 */
	public static function territory_overseers(): array {
		global $wpdb;

		Security::require_cap( Capabilities::MANAGE_TERRITORIES );
		$groups = Security::current_user_groups();
		if ( ! $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, Capabilities::MANAGE_TERRITORIES );
		}

		$scope        = Installer::table( 'overseer_groups' );
		$users        = $wpdb->users;
		$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		// The IN fragment is a counted list containing only %d placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// The interpolated fragment contains only a counted list of %d placeholders.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				"SELECT og.user_id, og.group_id, u.display_name
				 FROM %i og INNER JOIN %i u ON u.ID = og.user_id
				 WHERE og.revoked_at IS NULL AND og.group_id IN ({$placeholders})
				 ORDER BY u.display_name, og.group_id",
				$scope,
				$users,
				...$groups
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$out            = array();
		$eligible_users = array();
		foreach ( $rows as $row ) {
			$user_id = (int) $row['user_id'];
			if ( ! array_key_exists( $user_id, $eligible_users ) ) {
				$user                       = get_user_by( 'id', $user_id );
				$eligible_users[ $user_id ] = $user instanceof \WP_User && Capabilities::is_territory_overseer( $user );
			}
			if ( ! $eligible_users[ $user_id ] ) {
				continue;
			}
			if ( ! isset( $out[ $user_id ] ) ) {
				$out[ $user_id ] = array(
					'id'          => $user_id,
					'displayName' => (string) $row['display_name'],
					'groupIds'    => array(),
				);
			}
			$out[ $user_id ]['groupIds'][] = (int) $row['group_id'];
		}
		return array_values( $out );
	}

	/**
	 * Boundary list projection that does not decrypt or return coordinates.
	 * Detail is provided only by the separately authenticated detail route.
	 *
	 * @return array<int,array{id:string,name:string,createdAt:string,updatedAt:?string}>
	 * @throws \RuntimeException When the singleton boundary cannot be read or its invariant is broken.
	 */
	public static function territory_boundary_summaries(): array {
		global $wpdb;

		Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES );
		$table = Installer::table( 'congregation_boundaries' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, name, created_at, updated_at
				 FROM %i WHERE scope_key = %s ORDER BY name LIMIT 2',
				$table,
				'congregation'
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The congregation boundary could not be read.' );
		}
		if ( count( $rows ) > 1 ) {
			throw new \RuntimeException( 'More than one congregation boundary is stored.' );
		}
		return array_map(
			static fn ( array $row ): array => array(
				'id'        => (string) $row['id'],
				'name'      => (string) $row['name'],
				'createdAt' => (string) $row['created_at'],
				'updatedAt' => null === $row['updated_at'] ? null : (string) $row['updated_at'],
			),
			$rows
		);
	}

	/**
	 * Create, replace, or clear one meeting assignment slot.
	 *
	 * @param array<string,mixed> $input Validated assignment input.
	 * @return array<string,mixed> Updated assignment slot.
	 */
	public static function upsert_assignment( array $input ): array {
		Security::require_cap( Capabilities::MANAGE_MEETING_PROGRAM );
		return array(
			'success'    => true,
			'assignment' => Schedule::revisioned_set_assignment_slot( $input ),
		);
	}

	/**
	 * Add non-sensitive confirmation state to each talk row.
	 *
	 * @return list<array<string,mixed>> Public-talk projections.
	 */
	public static function talks(): array {
		$talks    = Public_Talks::list();
		$statuses = array();
		foreach ( Public_Talks::confirmations() as $confirmation ) {
			$statuses[ (string) $confirmation['talkId'] ] = (string) $confirmation['status'];
		}
		foreach ( $talks as &$talk ) {
			$status                      = $statuses[ (string) $talk['id'] ] ?? null;
			$talk['confirmationStatus']  = $status;
			$talk['confirmationPending'] = 'pending' === $status;
			// Private notes, email, and media instructions are fetched only from
			// the separately authenticated detail route.
			unset( $talk['speakerEmail'], $talk['mediaNotes'], $talk['notes'] );
		}
		unset( $talk );
		return $talks;
	}

	/**
	 * Return a privacy-minimized, scope-aware audit projection.
	 *
	 * Every query reads one table, and none of them carries words a person
	 * typed: wpdb refuses a raw query with an accented letter on a table that
	 * has ASCII columns, as the plugin's own tables have. A search is compared
	 * with the names and labels here, and the log is then read by their ids
	 * and codes.
	 *
	 * @param int                 $per_page Maximum rows per page.
	 * @param int                 $page     One-based page number.
	 * @param array<string,mixed> $filters  Optional q, category, group_id, outcome and from (a date of the congregation).
	 * @return array<string,mixed> Paginated audit projection.
	 * @throws Domain_Error When a filter is invalid.
	 */
	public static function audit( int $per_page, int $page, array $filters = array() ): array {
		Security::require_cap( Capabilities::VIEW_AUDIT );
		$filters  = self::audit_filters( $filters );
		$per_page = max( 1, min( 100, $per_page ) );
		$page     = max( 1, min( 10000, $page ) );
		$table    = Installer::table( 'audit_log' );
		$where    = array( '1 = 1' );
		$args     = array( $table );

		// Access managers with a separate audit grant may review the complete
		// sanitized log. Other audit readers see their groups plus their own
		// global actions, never another group's global events.
		$sees_all   = current_user_can( Capabilities::MANAGE_ACCESS );
		$own_groups = $sees_all ? array() : Security::current_user_groups();
		if ( ! $sees_all ) {
			$own = '(a.actor_group_id IS NULL AND a.actor_user_id = %d)';
			if ( $own_groups ) {
				$own  = '(' . self::audit_in( 'a.actor_group_id', $own_groups, '%d' ) . " OR {$own})";
				$args = array_merge( $args, $own_groups );
			}
			$where[] = $own;
			$args[]  = get_current_user_id();
		}

		if ( 'global' === $filters['group_id'] ) {
			$where[] = 'a.actor_group_id IS NULL';
		} elseif ( null !== $filters['group_id'] ) {
			$where[] = 'a.actor_group_id = %d';
			$args[]  = $filters['group_id'];
		}
		if ( null !== $filters['outcome'] ) {
			$codes   = Audit_Labels::outcome_codes( $filters['outcome'] );
			$where[] = self::audit_in( 'a.outcome', $codes, '%s' );
			$args    = array_merge( $args, $codes );
		}
		if ( null !== $filters['from'] ) {
			$where[] = 'a.occurred_at >= %s';
			$args[]  = $filters['from'];
		}

		$groups = array_column(
			self::audit_rows( 'SELECT id, label, deleted_at, merged_into_group_id FROM %i ORDER BY display_order, id', array( Installer::table( 'groups' ) ) ),
			null,
			'id'
		);
		if ( null !== $filters['category'] || null !== $filters['q'] ) {
			$actions = self::audit_values( 'action_name' );
			if ( null !== $filters['category'] ) {
				$category = $filters['category'];
				$actions  = array_values( array_filter( $actions, static fn ( string $action ): bool => Audit_Labels::category( $action ) === $category ) );
				$where[]  = self::audit_in( 'a.action_name', $actions, '%s' );
				$args     = array_merge( $args, $actions );
			}
			if ( null !== $filters['q'] ) {
				list( $clauses, $search_args ) = self::audit_search( $filters['q'], $actions, $groups );
				$where                         = array_merge( $where, $clauses );
				$args                          = array_merge( $args, $search_args );
			}
		}

		$from  = ' FROM %i a WHERE ' . implode( ' AND ', $where );
		$count = self::audit_rows(
			"SELECT COUNT(*) total FROM (SELECT a.id{$from} LIMIT %d) counted",
			array_merge( $args, array( self::AUDIT_COUNT_LIMIT + 1 ) )
		);
		$total = (int) ( $count[0]['total'] ?? 0 );
		$rows  = self::audit_rows(
			"SELECT a.event_uuid, a.occurred_at, a.actor_user_id, a.actor_group_id, a.action_name, a.object_type, a.object_id, a.outcome{$from} ORDER BY a.occurred_at DESC, a.id DESC LIMIT %d OFFSET %d",
			array_merge( $args, array( $per_page + 1, ( $page - 1 ) * $per_page ) )
		);
		$more  = count( $rows ) > $per_page;
		$rows  = array_slice( $rows, 0, $per_page );
		$names = self::audit_actor_names( array_filter( array_map( 'intval', array_column( $rows, 'actor_user_id' ) ) ) );

		return array(
			'events'        => array_map(
				static function ( array $row ) use ( $groups, $names ): array {
					$user_id  = null === $row['actor_user_id'] ? null : (int) $row['actor_user_id'];
					$group_id = null === $row['actor_group_id'] ? null : (int) $row['actor_group_id'];
					return array(
						'id'         => (string) $row['event_uuid'],
						'createdAt'  => (string) $row['occurred_at'],
						'userId'     => $user_id,
						'actorName'  => null === $user_id ? self::audit_word( 'system' ) : ( $names[ $user_id ] ?? self::audit_word( 'no_user' ) ),
						'groupId'    => $group_id,
						'groupLabel' => null === $group_id ? self::audit_word( 'no_group' ) : (string) ( $groups[ $group_id ]['label'] ?? self::audit_word( 'gone_group' ) ),
						'action'     => (string) $row['action_name'],
						'objectType' => (string) $row['object_type'],
						'objectId'   => null === $row['object_id'] ? null : (string) $row['object_id'],
						'outcome'    => (string) $row['outcome'],
					) + Audit_Labels::describe( (string) $row['action_name'], (string) $row['object_type'], (string) $row['outcome'] );
				},
				$rows
			),
			'page'          => $page,
			'perPage'       => $per_page,
			'hasMore'       => $more,
			'total'         => min( $total, self::AUDIT_COUNT_LIMIT ),
			'moreThanTotal' => $total > self::AUDIT_COUNT_LIMIT,
			'filterOptions' => array(
				'groups'     => self::audit_group_options( $groups, $sees_all ? null : $own_groups ),
				'categories' => Audit_Labels::category_options(),
				'outcomes'   => Audit_Labels::outcome_options(),
			),
		);
	}

	/**
	 * The conditions of a search: every word has to be found somewhere in what
	 * the page shows of an entry, or in its codes.
	 *
	 * @param string                         $search  What was typed.
	 * @param array<int,string>              $actions The actions in the log.
	 * @param array<int,array<string,mixed>> $groups  All groups by id.
	 * @return array{0:list<string>,1:list<int|string>} One condition per word, and their arguments.
	 */
	private static function audit_search( string $search, array $actions, array $groups ): array {
		$names     = array_map(
			array( Audit_Labels::class, 'fold' ),
			self::audit_actor_names( array_map( 'intval', self::audit_values( 'actor_user_id' ) ), true )
		);
		$types     = self::audit_values( 'object_type' );
		$outcomes  = Audit_Labels::outcome_codes();
		$texts     = array(
			'a.action_name'    => array_combine( $actions, array_map( array( Audit_Labels::class, 'action_search_text' ), $actions ) ),
			'a.object_type'    => array_combine( $types, array_map( array( Audit_Labels::class, 'object_search_text' ), $types ) ),
			'a.outcome'        => array_combine( $outcomes, array_map( array( Audit_Labels::class, 'outcome_search_text' ), $outcomes ) ),
			'a.actor_user_id'  => $names,
			'a.actor_group_id' => array_map( static fn ( array $group ): string => Audit_Labels::fold( (string) $group['label'] ), $groups ),
		);
		$group_ids = array_keys( $groups );
		$clauses   = array();
		$args      = array();
		foreach ( array_unique( (array) preg_split( '/\s+/u', Audit_Labels::fold( $search ), -1, PREG_SPLIT_NO_EMPTY ) ) as $word ) {
			$word = (string) $word;
			$any  = array();
			foreach ( $texts as $column => $values ) {
				$found = array_keys( array_filter( $values, static fn ( string $text ): bool => str_contains( $text, $word ) ) );
				if ( $found ) {
					$any[] = self::audit_in( $column, $found, in_array( $column, array( 'a.actor_user_id', 'a.actor_group_id' ), true ) ? '%d' : '%s' );
					$args  = array_merge( $args, $found );
				}
			}
			if ( str_contains( Audit_Labels::fold( self::audit_word( 'system' ) ), $word ) ) {
				$any[] = 'a.actor_user_id IS NULL';
			}
			if ( str_contains( Audit_Labels::fold( self::audit_word( 'no_group' ) ), $word ) ) {
				$any[] = 'a.actor_group_id IS NULL';
			}
			if ( $group_ids && str_contains( Audit_Labels::fold( self::audit_word( 'gone_group' ) ), $word ) ) {
				$any[] = 'NOT ' . self::audit_in( 'a.actor_group_id', $group_ids, '%d' );
				$args  = array_merge( $args, $group_ids );
			}
			$clauses[] = $any ? '(' . implode( ' OR ', $any ) . ')' : '1 = 0';
		}
		return array( $clauses, $args );
	}

	/**
	 * The words for entries without a person or a group.
	 *
	 * @param string $key Which one.
	 */
	private static function audit_word( string $key ): string {
		return match ( $key ) {
			'no_user'    => __( 'Deleted account', 'clm-overseer-suite' ),
			'no_group'   => __( 'No group', 'clm-overseer-suite' ),
			'gone_group' => __( 'Deleted group', 'clm-overseer-suite' ),
			default      => __( 'System', 'clm-overseer-suite' ),
		};
	}

	/**
	 * An IN condition, or one that nothing fits.
	 *
	 * @param string           $column      Fixed column name.
	 * @param array<int,mixed> $values      The values, to be passed as arguments.
	 * @param string           $placeholder Placeholder of one value.
	 */
	private static function audit_in( string $column, array $values, string $placeholder ): string {
		return $values ? "{$column} IN (" . implode( ',', array_fill( 0, count( $values ), $placeholder ) ) . ')' : '1 = 0';
	}

	/**
	 * The different values of one indexed column of the log, read from the index.
	 *
	 * @param string $column Fixed column name.
	 * @return list<string>
	 */
	private static function audit_values( string $column ): array {
		$rows = self::audit_rows( 'SELECT DISTINCT %i value FROM %i', array( $column, Installer::table( 'audit_log' ) ) );
		return array_values( array_map( 'strval', array_filter( array_column( $rows, 'value' ), static fn ( mixed $value ): bool => null !== $value ) ) );
	}

	/**
	 * The names of accounts by id.
	 *
	 * @param array<int> $ids       Account ids.
	 * @param bool       $with_gone Whether a deleted account gets the words the page shows for it.
	 * @return array<int,string>
	 */
	private static function audit_actor_names( array $ids, bool $with_gone = false ): array {
		global $wpdb;
		$names = array();
		foreach ( array_chunk( array_values( array_unique( $ids ) ), 500 ) as $chunk ) {
			if ( $with_gone ) {
				$names += array_fill_keys( $chunk, '' );
			}
			foreach ( self::audit_rows( 'SELECT u.ID id, u.display_name name FROM %i u WHERE ' . self::audit_in( 'u.ID', $chunk, '%d' ), array_merge( array( $wpdb->users ), $chunk ) ) as $row ) {
				$names[ (int) $row['id'] ] = (string) $row['name'];
			}
		}
		return array_map( static fn ( string $name ): string => '' === $name ? self::audit_word( 'no_user' ) : $name, $names );
	}

	/**
	 * Read rows, and never take a failed read for an empty answer.
	 *
	 * @param string       $sql  Query of fixed clauses and placeholders.
	 * @param array<mixed> $args Its arguments.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the database refused the read.
	 */
	private static function audit_rows( string $sql, array $args ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed clauses and counted placeholders; every value is an argument.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The audit log could not be read safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Check the filters of the Audit Log.
	 *
	 * @param array<string,mixed> $filters Raw query parameters.
	 * @return array{q:?string,category:?string,group_id:int|string|null,outcome:?string,from:?string}
	 * @throws Domain_Error When one is invalid.
	 */
	private static function audit_filters( array $filters ): array {
		$valid = true;
		$out   = array();
		foreach ( array( 'q', 'category', 'group_id', 'outcome', 'from' ) as $key ) {
			$value       = $filters[ $key ] ?? '';
			$valid       = $valid && is_scalar( $value );
			$value       = is_scalar( $value ) ? trim( (string) $value ) : '';
			$out[ $key ] = '' === $value ? null : $value;
		}
		if ( null !== $out['q'] ) {
			$valid = $valid && 1 === preg_match( '//u', $out['q'] ) && 100 >= mb_strlen( $out['q'], 'UTF-8' );
		}
		if ( null !== $out['category'] ) {
			$valid = $valid && in_array( $out['category'], array_column( Audit_Labels::category_options(), 'value' ), true );
		}
		if ( null !== $out['outcome'] ) {
			$valid = $valid && array() !== Audit_Labels::outcome_codes( $out['outcome'] );
		}
		if ( null !== $out['group_id'] && 'global' !== $out['group_id'] ) {
			$out['group_id'] = (int) filter_var( $out['group_id'], FILTER_VALIDATE_INT );
			$valid           = $valid && 0 < $out['group_id'];
		}
		if ( null !== $out['from'] ) {
			// The log keeps UTC; the day asked for starts at the congregation's midnight.
			$day         = \DateTimeImmutable::createFromFormat( '!Y-m-d', $out['from'], wp_timezone() );
			$valid       = $valid && false !== $day && $day->format( 'Y-m-d' ) === $out['from'];
			$out['from'] = false === $day ? null : $day->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}
		if ( ! $valid ) {
			throw new Domain_Error( 'The search or a filter of the Audit Log is not valid.', 400, 'invalid_audit_filter' );
		}
		return $out;
	}

	/**
	 * The groups for the filter: the current ones the reader may see.
	 *
	 * @param array<int,array<string,mixed>> $groups  All groups by id, in order.
	 * @param array<int>|null                $visible The reader's groups, or null for all.
	 * @return list<array{value:string,label:string}>
	 */
	private static function audit_group_options( array $groups, ?array $visible ): array {
		$options = array(
			array(
				'value' => 'global',
				'label' => self::audit_word( 'no_group' ),
			),
		);
		foreach ( $groups as $id => $group ) {
			if ( null === $group['deleted_at'] && null === $group['merged_into_group_id'] && ( null === $visible || in_array( (int) $id, $visible, true ) ) ) {
				$options[] = array(
					'value' => (string) $id,
					'label' => (string) $group['label'],
				);
			}
		}
		return $options;
	}


	/**
	 * Group lifecycle projection for an access-only recovery administrator.
	 *
	 * This is separate from the operational groups collection so an access
	 * manager can provision or reactivate groups without record-console access.
	 *
	 * @return array<int,array{id:int,publicId:string,label:string,displayOrder:int,active:bool,createdAt:string,updatedAt:?string,deleteBlockedReason:?string}>
	 */
	public static function access_groups(): array {
		global $wpdb;

		Security::require_cap( Capabilities::MANAGE_ACCESS );
		Security::require_browser_session();
		$table          = Installer::table( 'groups' );
		$rows           = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, public_id, label, primary_participant_id, assistant_participant_id, display_order, active, created_at, updated_at FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY display_order,id', $table ),
			ARRAY_A
		);
		$rows           = is_array( $rows ) ? $rows : array();
		$reasons_by_id  = array();
		$unresolved_ids = array();
		foreach ( $rows as $row ) {
			$group_id = (int) $row['id'];
			if ( 0 !== (int) ( $row['active'] ?? 1 ) ) {
				$reasons_by_id[ $group_id ] = null;
			} elseif ( Groups::has_assigned_leader( $row ) ) {
				$reasons_by_id[ $group_id ] = Groups::DELETE_BLOCKED_HAS_RECORD;
			} else {
				$unresolved_ids[] = $group_id;
			}
		}
		$batched_reasons = array() === $unresolved_ids
			? array()
			: Groups::delete_blocked_reasons( $unresolved_ids );
		$groups          = array_map(
			static function ( array $row ) use ( $reasons_by_id, $batched_reasons ): array {
				$group_id = (int) $row['id'];
				$reason   = array_key_exists( $group_id, $reasons_by_id )
					? $reasons_by_id[ $group_id ]
					: ( $batched_reasons[ $group_id ] ?? null );
				return array(
					'id'                  => $group_id,
					'publicId'            => (string) $row['public_id'],
					'label'               => (string) $row['label'],
					'displayOrder'        => (int) $row['display_order'],
					'active'              => (bool) $row['active'],
					'createdAt'           => (string) $row['created_at'],
					'updatedAt'           => null === $row['updated_at'] ? null : (string) $row['updated_at'],
					// Since plugin 0.1.233: why Delete would be refused (null when not).
					'deleteBlockedReason' => $reason,
				);
			},
			$rows
		);
		Security::require_audit(
			'access.groups_directory.view',
			'access_directory',
			'groups',
			null,
			'success',
			array( 'count' => count( $groups ) )
		);
		return $groups;
	}

	/**
	 * Return overseers and WordPress account candidates to access managers only.
	 * No account list is exposed through any operational route.
	 *
	 * @return array<string,mixed> Access-management directory.
	 */
	public static function access_users(): array {
		Security::require_cap( Capabilities::MANAGE_ACCESS );
		Security::require_browser_session();
		$users     = get_users(
			array(
				'blog_id' => get_current_blog_id(),
				'orderby' => 'display_name',
				'order'   => 'ASC',
				'number'  => 501,
			)
		);
		$truncated = count( $users ) > 500;
		$users     = array_slice( $users, 0, 500 );
		$groups    = self::all_groups();
		$group_map = self::user_group_map( array_map( static fn ( \WP_User $user ): int => (int) $user->ID, $users ), $groups );
		$link_map  = User_Links::for_users( array_map( static fn ( \WP_User $user ): int => (int) $user->ID, $users ) );
		try {
			$assignment_map = Special_Assignments::assignments_for_users( array_map( static fn ( \WP_User $user ): int => (int) $user->ID, $users ) );
		} catch ( \Throwable ) {
			$assignment_map = array();
		}
		$visible_link_groups = array();
		foreach ( Security::current_user_groups() as $group_id ) {
			if ( Security::can_group( $group_id, Capabilities::VIEW_GROUP_MEMBERS ) ) {
				$visible_link_groups[ $group_id ] = true;
			}
		}

		$result = array(
			'users'                 => array_map(
				static function ( \WP_User $user ) use ( $group_map, $link_map, $assignment_map, $visible_link_groups ): array {
					$capabilities = array_values(
						array_filter(
							Capabilities::assignable(),
							static fn ( string $capability ): bool => user_can( $user, $capability )
						)
					);
					$groups       = $group_map[ (int) $user->ID ] ?? array();
					$plugin_roles = array_values( array_intersect( Capabilities::plugin_roles(), array_map( 'strval', $user->roles ) ) );
					$link         = $link_map[ (int) $user->ID ] ?? null;
					$can_reveal   = is_array( $link )
						&& isset( $visible_link_groups[ (int) ( $link['groupId'] ?? 0 ) ] );
					return array(
						'id'                 => (int) $user->ID,
						'displayName'        => (string) $user->display_name,
						'email'              => (string) $user->user_email,
						'groups'             => $groups,
						'clmCapabilities'    => $capabilities,
						'roles'              => $plugin_roles,
						'hasAccessRecovery'  => in_array( 'administrator', array_map( 'strval', $user->roles ), true ),
						'isOverseer'         => (bool) $plugin_roles || (bool) $groups || (bool) $capabilities,
						'participantLink'    => self::participant_link_projection( $link, $can_reveal ),
						'specialAssignments' => $assignment_map[ (int) $user->ID ] ?? array(),
					);
				},
				$users
			),
			'groups'                => array_values( $groups ),
			'availableCapabilities' => Capabilities::assignable(),
			'availableRoles'        => self::assignable_roles(),
			'truncated'             => $truncated,
		);
		Security::require_audit(
			'access.users_directory.view',
			'access_directory',
			'users',
			null,
			'success',
			array( 'count' => count( $result['users'] ) )
		);
		return $result;
	}

	/**
	 * Return current participant identities the current access manager may link.
	 *
	 * Current means active and not past the last day (the leave date is the
	 * inclusive last day, in site time). An account already linked to someone
	 * who has since left keeps that link; the console shows it as currently
	 * linked but unavailable, so it can be kept or removed.
	 *
	 * Access-recovery-only WordPress administrators receive an empty directory,
	 * preserving the documented boundary that recovery grants no congregation
	 * record access.
	 *
	 * @return array{participants:list<array<string,mixed>>,canLink:bool}
	 * @throws \RuntimeException When the bounded directory cannot be read safely.
	 */
	public static function linkable_participants(): array {
		global $wpdb;
		Security::require_cap( Capabilities::MANAGE_ACCESS );
		Security::require_browser_session();

		$groups = array_values(
			array_filter(
				Security::current_user_groups(),
				static fn ( int $group_id ): bool => Security::can_group( $group_id, Capabilities::VIEW_GROUP_MEMBERS )
			)
		);
		if ( array() === $groups ) {
			Security::require_audit(
				'access.participant_link_directory_view',
				'participant_collection',
				hash( 'sha256', 'none' ),
				null,
				'success',
				array(
					'count'       => 0,
					'group_count' => 0,
				)
			);
			return array(
				'participants' => array(),
				'canLink'      => false,
			);
		}

		$placeholders = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$arguments    = array_merge(
			array(
				Installer::table( 'participants' ),
				Installer::table( 'groups' ),
				Installer::table( 'user_links' ),
			),
			$groups,
			array( Input::today() )
		);
		Db::clear_error();
		// The interpolated IN fragment is a counted list containing only %d placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the bounded generated group list and the site's date.
			$wpdb->prepare(
				"SELECT p.id,p.group_id,p.first_name,p.last_name,g.label AS group_label,l.wp_user_id AS linked_user_id
				 FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 LEFT JOIN %i l ON l.participant_id = p.id
				 WHERE p.active = 1 AND p.group_id IN ($placeholders)
				   AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY p.last_name,p.first_name,p.id
				 LIMIT 2001",
				...$arguments
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'The linkable participant directory could not be read safely.' );
		}
		$participants = array_map(
			static fn ( array $row ): array => array(
				'id'           => (string) $row['id'],
				'displayName'  => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
				'groupId'      => (int) $row['group_id'],
				'groupLabel'   => (string) $row['group_label'],
				'linkedUserId' => null === $row['linked_user_id'] ? null : (int) $row['linked_user_id'],
			),
			$rows
		);
		Security::require_audit(
			'access.participant_link_directory_view',
			'participant_collection',
			hash( 'sha256', implode( '|', $groups ) ),
			null,
			'success',
			array(
				'count'       => count( $participants ),
				'group_count' => count( $groups ),
			)
		);
		return array(
			'participants' => $participants,
			'canLink'      => true,
		);
	}

	/**
	 * Persist one explicit account-to-participant link.
	 *
	 * @param int                 $user_id Target WordPress user ID.
	 * @param array<string,mixed> $input   Link request.
	 * @return array<string,mixed> Minimized persisted projection.
	 */
	public static function update_participant_link( int $user_id, array $input ): array {
		$link       = User_Links::update( $user_id, $input );
		$can_reveal = is_array( $link )
			&& Security::can_group( (int) ( $link['groupId'] ?? 0 ), Capabilities::VIEW_GROUP_MEMBERS );
		$revision   = is_array( $link ) ? (string) $link['revision'] : null;
		return array(
			'success'         => true,
			'userId'          => $user_id,
			'participantLink' => self::participant_link_projection( $link, $can_reveal ),
			'rePairRequired'  => ( $input['expectedRevision'] ?? null ) !== $revision,
		);
	}

	/**
	 * Replace an overseer's explicit groups and capabilities, then revoke sessions.
	 *
	 * @param int                 $user_id Target WordPress user ID.
	 * @param array<string,mixed> $input   Requested groups and capabilities.
	 * @return array<string,mixed> Persisted access projection.
	 * @throws Domain_Error When authorization state cannot be persisted safely.
	 */
	public static function update_access( int $user_id, array $input ): array {
		Security::require_cap( Capabilities::MANAGE_ACCESS );
		Security::require_browser_session();
		return Access::with_provisioning_lock(
			static function () use ( $user_id, $input ): array {
				$user = get_user_by( 'id', $user_id );
				if ( ! $user instanceof \WP_User ) {
					throw new Domain_Error( 'The selected WordPress user does not exist.', 404, 'not_found' );
				}
				$bootstrap_self_finalize = Sensitive_Access::is_first_run_bootstrap_session( $user_id );

				$groups = Input::array( $input['groups'] ?? array(), 100, 'groups' );
				$groups = array_values(
					array_unique(
						array_map(
							static fn ( mixed $group_id ): int => Input::integer( $group_id, 1, 65535, 'group' ),
							$groups
						)
					)
				);
				sort( $groups, SORT_NUMERIC );

				$requested              = Input::array( $input['capabilities'] ?? array(), 100, 'capabilities' );
				$requested_capabilities = array();
				foreach ( $requested as $capability ) {
					if ( ! is_string( $capability ) || ! in_array( $capability, Capabilities::assignable(), true ) ) {
						throw new Domain_Error( 'The request contains a capability that cannot be assigned.', 400, 'invalid_capability' );
					}
					$requested_capabilities[] = $capability;
				}
				$requested_capabilities = array_values( array_unique( $requested_capabilities ) );
				$roles_supplied         = array_key_exists( 'roles', $input );
				if ( $roles_supplied ) {
					$requested_roles = Input::array( $input['roles'], count( Capabilities::plugin_roles() ), 'roles' );
					$plugin_roles    = array();
					foreach ( $requested_roles as $role ) {
						if ( ! is_string( $role ) || ! in_array( $role, Capabilities::plugin_roles(), true ) ) {
							throw new Domain_Error( 'The request contains a role that cannot be assigned.', 400, 'invalid_role' );
						}
						$plugin_roles[] = $role;
					}
					$plugin_roles = array_values( array_unique( $plugin_roles ) );
				} else {
					$plugin_roles = array();
				}
				$active = (bool) $groups || (bool) $requested_capabilities || (bool) $plugin_roles;
				if ( $active && ! $roles_supplied ) {
					throw new Domain_Error(
						'Refresh Congregation Assistant and select one of the four current role types.',
						409,
						'role_contract_required'
					);
				}
				if ( $active && 1 !== count( $plugin_roles ) ) {
					throw new Domain_Error(
						array() === $plugin_roles
							? 'Select one Congregation Assistant role for an active account.'
							: 'Select exactly one Congregation Assistant role; role types cannot be combined.',
						400,
						array() === $plugin_roles ? 'role_required' : 'exclusive_role_required'
					);
				}
				if ( $active && ! $groups ) {
					throw new Domain_Error(
						'An operational Congregation Assistant account must be assigned to at least one active group.',
						400,
						'group_required'
					);
				}
				$selected_role     = $active ? $plugin_roles[0] : null;
				$role_capabilities = null === $selected_role ? array() : Capabilities::role_defaults( $selected_role );
				if ( $active && array() !== $requested_capabilities ) {
					$submitted = $requested_capabilities;
					$expected  = $role_capabilities;
					sort( $submitted, SORT_STRING );
					sort( $expected, SORT_STRING );
					if ( $submitted !== $expected ) {
						throw new Domain_Error(
							'Capabilities are fixed by the selected Congregation Assistant role. Refresh and choose the role again.',
							409,
							'role_capability_mismatch'
						);
					}
				}
				$preserved_roles = array_values(
					array_filter(
						array_map( 'strval', $user->roles ),
						static fn ( string $role ): bool => ! in_array( $role, Capabilities::plugin_roles(), true )
					)
				);
				$capabilities    = Capabilities::with_administrator_recovery( $preserved_roles, $role_capabilities );
				if ( null !== $selected_role && Capabilities::role_requires_all_groups( $selected_role ) ) {
					$all_group_ids = array_map( 'intval', array_keys( self::all_groups() ) );
					sort( $all_group_ids, SORT_NUMERIC );
					if ( $groups !== $all_group_ids ) {
						throw new Domain_Error(
							'This congregation-wide role requires an explicit assignment to every active group.',
							400,
							'all_groups_required'
						);
					}
				}
				User_Links::assert_access_groups_compatible( $user_id, $active ? $groups : array() );
				$is_actor                   = get_current_user_id() === $user_id;
				$has_other_manager          = Access::has_other_effective_access_manager( $user_id );
				$preserve_bootstrap_session = $bootstrap_self_finalize && array() !== $groups;
				if ( $is_actor && ! in_array( Capabilities::MANAGE_ACCESS, $capabilities, true ) ) {
					if ( ! $has_other_manager ) {
						throw new Domain_Error(
							'Grant access management to a second operator before removing it from your own account.',
							409,
							'last_access_manager'
						);
					}
				}
				$retain_recovery_on_failure = $is_actor && ! $has_other_manager;
				if ( false === Audit::log(
					'access.capabilities_change_started',
					'wp_user',
					(string) $user_id,
					null,
					'success',
					array(
						'userId'      => $user_id,
						'count'       => count( $capabilities ),
						'group_count' => count( $groups ),
						'role_count'  => count( $plugin_roles ),
					)
				) ) {
					throw new \RuntimeException( 'The access change could not start because the security audit trail is unavailable.' );
				}

				// Fail closed before changing authoritative scopes. Revoking sessions and
				// writing explicit denies first ensures an interruption cannot combine a
				// user's old high-risk caps with newly assigned groups. The current access
				// manager temporarily retains only recovery capability so this same request
				// can complete Access::set_user_groups().
				self::revoke_access_sessions( $user_id, $preserve_bootstrap_session );
				$temporary_capabilities = $is_actor
					&& ! in_array( 'administrator', $preserved_roles, true )
						? array( Capabilities::MANAGE_ACCESS )
						: array();
				if ( ! Access::persist_exact_user_access_state( $user_id, $preserved_roles, false, $temporary_capabilities ) ) {
					self::compensate_access_failure( $user_id, $preserved_roles, $retain_recovery_on_failure, $preserve_bootstrap_session, 'pre_scope_persistence' );
					throw new Domain_Error(
						'The WordPress access state could not be verified. Group scopes were revoked and all sessions were closed.',
						500,
						'access_state_persistence_failed'
					);
				}

				$scope_result = Access::set_user_groups( $user_id, $active ? $groups : array() );
				if ( is_wp_error( $scope_result ) ) {
					self::compensate_access_failure( $user_id, $preserved_roles, $retain_recovery_on_failure, $preserve_bootstrap_session, 'scope_persistence' );
					// Domain_Error text is serialized as JSON; it is not direct HTML output.
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
					throw new Domain_Error( $scope_result->get_error_message(), 400, $scope_result->get_error_code() );
				}

				if ( ! Access::persist_exact_user_access_state( $user_id, $preserved_roles, $active ? $plugin_roles : array(), $role_capabilities ) ) {
					self::compensate_access_failure( $user_id, $preserved_roles, $retain_recovery_on_failure, $preserve_bootstrap_session, 'final_persistence' );
					throw new Domain_Error(
						'The final WordPress access state could not be verified. Group scopes were revoked and all sessions were closed.',
						500,
						'access_state_persistence_failed'
					);
				}
				if ( false === Audit::log(
					'access.capabilities_updated',
					'wp_user',
					(string) $user_id,
					null,
					'success',
					array(
						'userId'      => $user_id,
						'count'       => count( $capabilities ),
						'group_count' => count( $groups ),
						'role_count'  => count( $plugin_roles ),
					)
				) ) {
					self::compensate_access_failure( $user_id, $preserved_roles, $retain_recovery_on_failure, $preserve_bootstrap_session, 'final_audit' );
					throw new \RuntimeException( 'The access change could not be written to the security audit trail.' );
				}
				if ( array() !== $groups ) {
					if ( $preserve_bootstrap_session ) {
						\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
					}
					Sensitive_Access::consume_first_run_bootstrap( $user_id );
				}

				return array(
					'success'         => true,
					'userId'          => $user_id,
					'groups'          => $active ? $groups : array(),
					'capabilities'    => $capabilities,
					'roles'           => $active ? $plugin_roles : array(),
					'sessionsRevoked' => true,
				);
			}
		);
	}

	/**
	 * List every stored supplementary servant assignment.
	 *
	 * @return array{assignments:list<array{userId:int,displayName:string,email:string,assignment:string}>,availableAssignments:list<string>}
	 * @throws Domain_Error When the directory cannot be read safely.
	 */
	public static function special_assignments(): array {
		global $wpdb;

		Security::require_cap( Capabilities::MANAGE_ACCESS );
		Security::require_browser_session();
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT user_id, assignment FROM %i ORDER BY user_id, assignment LIMIT 1001',
				Tables::name( 'special_assignments' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 1000 ) {
			throw new Domain_Error( 'The special assignments could not be read safely.', 503, 'assignment_unavailable' );
		}
		$user_ids = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && absint( $row['user_id'] ?? 0 ) > 0 ) {
				$user_ids[ absint( $row['user_id'] ?? 0 ) ] = true;
			}
		}
		$users = array();
		foreach ( array_keys( $user_ids ) as $user_id ) {
			$user = get_user_by( 'id', $user_id );
			if ( $user instanceof \WP_User ) {
				$users[ $user_id ] = $user;
			}
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$user_id    = absint( $row['user_id'] ?? 0 );
			$assignment = (string) ( $row['assignment'] ?? '' );
			$user       = $users[ $user_id ] ?? null;
			if ( $user_id <= 0 || ! in_array( $assignment, Special_Assignments::editable_assignments(), true ) || ! $user instanceof \WP_User ) {
				continue;
			}
			$out[] = array(
				'userId'      => $user_id,
				'displayName' => (string) $user->display_name,
				'email'       => (string) $user->user_email,
				'assignment'  => $assignment,
			);
		}
		Security::require_audit(
			'special_assignments.view',
			'access_directory',
			'special_assignments',
			null,
			'success',
			array( 'count' => count( $out ) )
		);
		return array(
			'assignments'          => $out,
			'availableAssignments' => Special_Assignments::editable_assignments(),
		);
	}

	/**
	 * Grant or revoke one supplementary servant assignment.
	 *
	 * The route serializes this under the provisioning mutex with a fresh
	 * access-management recheck, matching update_access(). Changing duties
	 * revokes the target's sessions and paired devices: a widened duty must
	 * re-pair before its new scopes reach a phone.
	 *
	 * @param int                 $user_id WordPress user identifier.
	 * @param array<string,mixed> $input   assignment and assigned flag.
	 * @return array{userId:int,assignment:string,assigned:bool}
	 * @throws Domain_Error When validation or persistence fails.
	 */
	public static function update_special_assignment( int $user_id, array $input ): array {
		Security::require_cap( Capabilities::MANAGE_ACCESS );
		Security::require_browser_session();
		return Access::with_provisioning_lock(
			static function () use ( $user_id, $input ): array {
				$assignment = $input['assignment'] ?? null;
				if ( ! is_string( $assignment ) || ! in_array( $assignment, Special_Assignments::assignments(), true ) ) {
					throw new Domain_Error( 'The selected special assignment is unknown.', 400, 'invalid_assignment' );
				}
				$assigned = $input['assigned'] ?? null;
				if ( ! is_bool( $assigned ) ) {
					throw new Domain_Error( 'The assignment change must state whether it is granted.', 400, 'invalid_assignment' );
				}
				$user = get_user_by( 'id', $user_id );
				if ( ! $user instanceof \WP_User ) {
					throw new Domain_Error( 'The selected WordPress user does not exist.', 404, 'not_found' );
				}
				$result = $assigned
					? Special_Assignments::assign( $user_id, $assignment )
					: Special_Assignments::unassign( $user_id, $assignment );
				// Sessions and devices cache the pre-change duties; close them
				// so widened scopes cannot linger and narrowed scopes stop now.
				\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
				Mobile::revoke_user_devices( $user_id );
				$result['assigned'] = $assigned;
				return $result;
			}
		);
	}

	/**
	 * Hide participant details from access-recovery-only operators.
	 *
	 * @param array<string,mixed>|null $link       Stored link.
	 * @param bool                     $can_reveal Whether the current actor may view the participant group.
	 * @return array<string,mixed>
	 */
	private static function participant_link_projection( ?array $link, bool $can_reveal ): array {
		if ( null === $link ) {
			return array(
				'linked'        => false,
				'restricted'    => false,
				'revision'      => null,
				'participantId' => null,
				'displayName'   => null,
				'groupId'       => null,
				'groupLabel'    => null,
				'active'        => false,
			);
		}
		return array(
			'linked'        => true,
			'restricted'    => ! $can_reveal,
			'revision'      => (string) $link['revision'],
			'participantId' => $can_reveal ? (string) $link['participantId'] : null,
			'displayName'   => $can_reveal ? (string) $link['displayName'] : null,
			'groupId'       => $can_reveal ? $link['groupId'] : null,
			'groupLabel'    => $can_reveal ? (string) $link['groupLabel'] : null,
			'active'        => $can_reveal && true === $link['active'],
		);
	}

	/**
	 * Revoke authoritative scope and browser/API sessions after any mismatch
	 * between requested and persisted WordPress access state.
	 *
	 * @param int           $user_id                Target WordPress user ID.
	 * @param array<string> $preserved_roles        Non-CLM roles to preserve.
	 * @param bool          $retain_access_recovery Whether to retain recovery access.
	 * @param bool          $preserve_bootstrap     Whether the current setup session must survive compensation.
	 * @param string        $stage                   Failed persistence stage.
	 */
	private static function compensate_access_failure(
		int $user_id,
		array $preserved_roles,
		bool $retain_access_recovery,
		bool $preserve_bootstrap,
		string $stage
	): void {
		self::revoke_access_sessions( $user_id, $preserve_bootstrap );
		$scopes_revoked      = Access::revoke_user_groups_fail_closed( $user_id );
		$history_cleared     = ! $preserve_bootstrap
			|| ( $scopes_revoked && Access::clear_failed_bootstrap_scope_history( $user_id ) );
		$scopes_revoked      = $scopes_revoked && $history_cleared;
		$denied_capabilities = $retain_access_recovery
			&& ! in_array( 'administrator', $preserved_roles, true )
				? array( Capabilities::MANAGE_ACCESS )
				: array();
		$state_verified      = Access::persist_exact_user_access_state(
			$user_id,
			$preserved_roles,
			false,
			$denied_capabilities
		);
		self::revoke_access_sessions( $user_id, $preserve_bootstrap && $history_cleared && $state_verified );
		if ( ! $scopes_revoked || ! $state_verified ) {
			do_action(
				'clm_overseer_internal_error',
				'access_compensation_failed',
				$stage
			);
		}
		Audit::log(
			'access.capabilities_change_compensated',
			'wp_user',
			(string) $user_id,
			null,
			$scopes_revoked && $state_verified ? 'failure' : 'error',
			array(
				'userId'         => $user_id,
				'status'         => $stage,
				'bootstrapRetry' => $preserve_bootstrap && $history_cleared && $state_verified,
			)
		);
	}

	/**
	 * Revoke target sessions while optionally preserving the exact setup cookie.
	 *
	 * @param int  $user_id          Target WordPress user ID.
	 * @param bool $preserve_current Whether to retain only the current cookie token.
	 */
	private static function revoke_access_sessions( int $user_id, bool $preserve_current ): void {
		\CLM\OverseerSuite\Mobile::revoke_user_devices( $user_id );
		$tokens = \WP_Session_Tokens::get_instance( $user_id );
		if ( $preserve_current && get_current_user_id() === $user_id ) {
			$current = wp_get_session_token();
			if ( '' !== $current ) {
				$tokens->destroy_others( $current );
				return;
			}
		}
		$tokens->destroy_all();
	}

	/**
	 * Count dashboard records within the current capability and group scope.
	 *
	 * @param array<int> $group_ids Authorized group IDs.
	 * @return array<string,int> Capability-bounded counts.
	 */
	private static function scoped_stats( array $group_ids ): array {
		global $wpdb;

		$stats = array();
		if ( $group_ids && Security::can( Capabilities::VIEW_GROUP_MEMBERS ) ) {
			$table        = Installer::table( 'participants' );
			$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
			// The IN fragment is a counted list containing only %d placeholders.
			// Current participants only: active and not past the last day
			// (the leave date is inclusive, in site time).
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$stats['participants'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					// The interpolated fragment contains only a counted list of %d placeholders.
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					"SELECT COUNT(*) FROM %i WHERE active = 1 AND (leave_date IS NULL OR leave_date >= %s) AND group_id IN ({$placeholders})",
					$table,
					Input::today(),
					...$group_ids
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}

		if ( Security::can( Capabilities::MANAGE_MEETING_PROGRAM ) ) {
			$table          = Installer::table( 'meeting_weeks' );
			$now            = current_datetime();
			$year           = (int) $now->format( 'Y' );
			$month          = (int) $now->format( 'n' );
			$stats['weeks'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE year > %d OR (year = %d AND month >= %d)',
					$table,
					$year,
					$year,
					$month
				)
			);
		}

		if ( $group_ids && Security::can( Capabilities::MANAGE_EMERGENCY ) ) {
			$table        = Installer::table( 'emergency_deletion_requests' );
			$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
			// The IN fragment is a counted list containing only %d placeholders.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$stats['privacyRequests'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					// The interpolated fragment contains only a counted list of %d placeholders.
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					"SELECT COUNT(*) FROM %i WHERE status = 'open' AND group_id IN ({$placeholders})",
					$table,
					...$group_ids
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}

		if ( Security::can( Capabilities::MANAGE_PUBLIC_TALKS ) ) {
			$table          = Installer::table( 'public_talks' );
			$stats['talks'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE date >= %s AND status <> 'cancelled'",
					$table,
					current_datetime()->format( 'Y-m-d' )
				)
			);
		}

		if ( $group_ids && Security::can( Capabilities::MANAGE_TERRITORIES ) ) {
			$table        = Installer::table( 'territory_assignments' );
			$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
			// The IN fragment is a counted list containing only %d placeholders.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$stats['territoriesInProgress'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					// The interpolated fragment contains only a counted list of %d placeholders.
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					"SELECT COUNT(*) FROM %i WHERE date_completed IS NULL AND group_id IN ({$placeholders})",
					$table,
					...$group_ids
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}

		return $stats;
	}

	/**
	 * Return every active group for access-management projections.
	 *
	 * @return array<int,array{id:int,publicId:string,label:string,displayOrder:int}> Active groups keyed by ID.
	 */
	private static function all_groups(): array {
		global $wpdb;

		$table = Installer::table( 'groups' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, public_id, label, display_order FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY display_order,id', $table ),
			ARRAY_A
		);
		$rows  = is_array( $rows ) ? $rows : array();
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = array(
				'id'           => (int) $row['id'],
				'publicId'     => (string) $row['public_id'],
				'label'        => (string) $row['label'],
				'displayOrder' => (int) $row['display_order'],
			);
		}
		return $out;
	}

	/**
	 * Return assignable role metadata for the access-management UI.
	 *
	 * @return list<array{slug:string,label:string,description:string,accessSummary:string,requiresAllGroups:bool,defaultCapabilities:list<string>}>
	 */
	private static function assignable_roles(): array {
		return array(
			array(
				'slug'                => Capabilities::ROLE_COORDINATOR,
				'label'               => __( 'Coordinator', 'clm-overseer-suite' ),
				'description'         => __( 'Full Congregation Assistant administration across every active group, including shepherding calls, which only this role manages. This does not grant WordPress core Administrator powers.', 'clm-overseer-suite' ),
				'accessSummary'       => __( 'All Congregation Assistant modules (Shepherding included) and access management', 'clm-overseer-suite' ),
				'requiresAllGroups'   => true,
				'defaultCapabilities' => Capabilities::coordinator_defaults(),
			),
			array(
				'slug'                => Capabilities::ROLE_SERVICE_OVERSEER,
				'label'               => __( 'Service Overseer', 'clm-overseer-suite' ),
				'description'         => __( 'Group rosters, field-service reports, territories, and the Service Schedule. Meeting Schedule and Support Roster are excluded.', 'clm-overseer-suite' ),
				'accessSummary'       => __( 'Groups, Field Service, Territories, Service Schedule', 'clm-overseer-suite' ),
				'requiresAllGroups'   => true,
				'defaultCapabilities' => Capabilities::service_overseer_defaults(),
			),
			array(
				'slug'                => Capabilities::ROLE_SECRETARY,
				'label'               => __( 'Secretary', 'clm-overseer-suite' ),
				'description'         => __( 'Group and participant records, field-service reports, emergency management and export, and the congregation Meeting and Service Schedules. Territories, Support Roster, and Public Talks are excluded.', 'clm-overseer-suite' ),
				'accessSummary'       => __( 'Groups, Participants, Field Service, Emergency management and export, Meeting and Service Schedules', 'clm-overseer-suite' ),
				'requiresAllGroups'   => true,
				'defaultCapabilities' => Capabilities::secretary_defaults(),
			),
			array(
				'slug'                => Capabilities::ROLE_GROUP_OVERSEER,
				'label'               => __( 'Group Overseer', 'clm-overseer-suite' ),
				'description'         => __( 'Roster visibility and field-service reports for explicitly assigned groups, plus read-only access to direct open territory assignments for this account and open group allocations in those groups. For cards held by another overseer or a circuit overseer, only the holder’s name and assignment date are shown when requesting a card; all territory administration remains unavailable.', 'clm-overseer-suite' ),
				'accessSummary'       => __( 'Assigned groups, Field Service, and eligible open territory cards', 'clm-overseer-suite' ),
				'requiresAllGroups'   => false,
				'defaultCapabilities' => Capabilities::overseer_defaults(),
			),
		);
	}

	/**
	 * Map access-managed users to their active group projections.
	 *
	 * @param int[]                                                                  $user_ids User IDs to map.
	 * @param array<int,array{id:int,publicId:string,label:string,displayOrder:int}> $groups Available groups keyed by ID.
	 * @return array<int,array<int,array{id:int,publicId:string,label:string,displayOrder:int}>> Group lists keyed by user ID.
	 */
	private static function user_group_map( array $user_ids, array $groups ): array {
		global $wpdb;

		if ( ! $user_ids || ! $groups ) {
			return array();
		}
		$table        = Installer::table( 'overseer_groups' );
		$groups_table = Installer::table( 'groups' );
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// The IN fragment is a counted list containing only %d placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// The interpolated fragment contains only a counted list of %d placeholders.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				"SELECT og.user_id, og.group_id FROM %i og
				 INNER JOIN %i g ON g.id = og.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE og.revoked_at IS NULL AND og.user_id IN ({$placeholders})
				 ORDER BY og.user_id,g.display_order,g.id",
				$table,
				$groups_table,
				...$user_ids
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$out = array();
		foreach ( $rows as $row ) {
			$user_id  = (int) $row['user_id'];
			$group_id = (int) $row['group_id'];
			if ( isset( $groups[ $group_id ] ) ) {
				$out[ $user_id ][] = $groups[ $group_id ];
			}
		}
		return $out;
	}
}
