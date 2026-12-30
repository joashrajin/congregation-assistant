<?php
/**
 * Weekly Kingdom Hall cleaning and gardening.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each week (Monday to Sunday) has two hall duties, cleaning and gardening.
 * Each is done by one of our groups, or by one of the other congregations
 * that use the Kingdom Hall (up to four, listed under Settings & Privacy;
 * we are then not assigned). A week's duty with no row is not planned yet,
 * so one week and duty always has at most one holder.
 *
 * Two kinds of people edit the plan: anyone who manages the support roster
 * (the Coordinator), and publishers ticked as "Cleaning coordinator". Only
 * the first kind can tick that box. Until the other congregations have their
 * own sites, the same editors plan their weeks too. Everyone else only sees
 * their own group's duty on their Overview.
 */
final class Hall_Duties {
	public const DUTIES = array( 'cleaning', 'gardening' );

	/**
	 * The request value apps before 0.42.0 send for "the congregation we share
	 * the hall with". Accepted only where it is not ambiguous; see choice().
	 */
	public const SHARED = 'shared';

	public const DEFAULT_WEEKS = 26;
	public const MAX_WEEKS     = 60;

	/** Longest repeating pattern the rotation helper takes. */
	public const MAX_PATTERN = 10;

	/** Name shown for a week whose congregation is no longer listed. */
	public const SHARED_FALLBACK_LABEL = 'Other congregation';

	/**
	 * Settings row holding the highest congregation ID ever given out, so a
	 * removed congregation's ID is never given to another one.
	 */
	public const LAST_CONGREGATION_ID_KEY = 'hallCongregationLastId';

	/**
	 * What apps before 0.42.0 show for their single "other congregation"
	 * choice when the hall has several: picking it is refused unless it
	 * leaves the week unchanged, and this says why.
	 */
	public const SEVERAL_CONGREGATIONS_LABEL = 'Another congregation (update the app)';

	/**
	 * Whether the signed-in WordPress account may open the Hall cleaning screen.
	 *
	 * @return bool|\WP_Error
	 */
	public static function screen_permission(): bool|\WP_Error {
		$permission = \CLM\OverseerSuite\Access::permission( Capabilities::ACCESS_CONSOLE );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		try {
			return self::current_user_can_edit()
				? true
				: new \WP_Error( 'clm_forbidden', __( 'Only the Coordinator and cleaning coordinators can plan hall cleaning.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
		} catch ( \RuntimeException ) {
			return new \WP_Error( 'clm_unavailable', __( 'Hall cleaning access could not be checked.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
		}
	}

	/**
	 * Whether the signed-in WordPress account may change the plan.
	 *
	 * @throws \RuntimeException When the account's publisher cannot be read safely.
	 */
	public static function current_user_can_edit(): bool {
		if ( Security::can( Capabilities::MANAGE_SUPPORT_ROSTER ) ) {
			return true;
		}
		$user_id = get_current_user_id();
		return $user_id > 0 && self::linked_participant_is_coordinator( $user_id );
	}

	/**
	 * Whether a WordPress account is linked to a current cleaning coordinator.
	 *
	 * WordPress and a Group Overseer's territory-only phone, which carries no
	 * publisher of its own, both go by the account's publisher link.
	 *
	 * @param int $user_id WordPress user ID.
	 * @throws \RuntimeException When the link cannot be read safely.
	 */
	public static function linked_participant_is_coordinator( int $user_id ): bool {
		global $wpdb;
		Db::clear_error();
		$participant_id = $wpdb->get_var(
			$wpdb->prepare( 'SELECT participant_id FROM %i WHERE wp_user_id = %d LIMIT 1', Tables::name( 'user_links' ), $user_id )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The account link could not be read safely.' );
		}
		return is_string( $participant_id ) && '' !== $participant_id && self::participant_is_coordinator( $participant_id );
	}

	/**
	 * Whether a publisher is a current cleaning coordinator.
	 *
	 * A departed or inactive publisher loses it without anyone unticking the box.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	public static function participant_is_coordinator( string $participant_id ): bool {
		global $wpdb;
		Db::clear_error();
		$flag = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT is_cleaning_coordinator FROM %i WHERE id = %s AND active = 1 AND (leave_date IS NULL OR leave_date >= %s)',
				Tables::name( 'participants' ),
				$participant_id,
				self::today()->format( 'Y-m-d' )
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The cleaning coordinator could not be read safely.' );
		}
		return null !== $flag && 1 === (int) $flag;
	}


	/**
	 * The plan for a run of weeks, with the choices an editor can make.
	 *
	 * Each planned duty says who does it: `{groupId, shared, label,
	 * congregationId}`. One of our groups has its id and `shared` false;
	 * another congregation has `groupId` null, `shared` true and its own
	 * `congregationId`, which is how apps before 0.42.0 still show its name.
	 * `sharedCongregation` is the name those apps give their single "other
	 * congregation" choice.
	 *
	 * @param mixed $from  Any date in the first week; this week when empty.
	 * @param mixed $weeks Number of weeks; DEFAULT_WEEKS when empty.
	 * @return array{from:string,thisWeek:string,weeks:list<array{weekStart:string,cleaning:array<string,mixed>|null,gardening:array<string,mixed>|null}>,groups:list<array{id:int,label:string}>,congregations:list<array{id:int,name:string}>,sharedCongregation:string}
	 * @throws \RuntimeException When the plan cannot be read safely.
	 */
	public static function plan( mixed $from = null, mixed $weeks = null ): array {
		$range         = self::range( $from, $weeks );
		$groups        = self::groups();
		$congregations = self::congregations();
		$names         = array_column( $congregations, 'name', 'id' );
		$saved         = self::stored_between( $range['first'], $range['last'] );
		$out           = array();
		for ( $week = $range['first']; $week <= $range['last']; $week = $week->modify( '+1 week' ) ) {
			$key   = $week->format( 'Y-m-d' );
			$entry = array( 'weekStart' => $key );
			foreach ( self::DUTIES as $duty ) {
				$entry[ $duty ] = isset( $saved[ $key ][ $duty ] )
					? self::assignee( $saved[ $key ][ $duty ], $groups['labels'], $names )
					: null;
			}
			$out[] = $entry;
		}
		return array(
			'from'               => $range['first']->format( 'Y-m-d' ),
			'thisWeek'           => self::week_start( self::today() )->format( 'Y-m-d' ),
			'weeks'              => $out,
			'groups'             => $groups['choices'],
			'congregations'      => $congregations,
			'sharedCongregation' => self::legacy_shared_label( $congregations ),
		);
	}

	/**
	 * The rota as another congregation may see it: each week's two duties as
	 * a congregation's name, never a group's. Our own groups' weeks show our
	 * congregation's name.
	 *
	 * @param mixed $from  Any date in the first week; this week when empty.
	 * @param mixed $weeks Number of weeks; DEFAULT_WEEKS when empty.
	 * @return array{congregation:string,congregations:list<string>,from:string,thisWeek:string,weeks:list<array{weekStart:string,cleaning:string|null,gardening:string|null}>}
	 * @throws \RuntimeException When the rota cannot be read safely.
	 */
	public static function rota( mixed $from = null, mixed $weeks = null ): array {
		$range         = self::range( $from, $weeks );
		$own           = Congregation_Profile::congregation_name();
		$congregations = self::congregations();
		$names         = array_column( $congregations, 'name', 'id' );
		$saved         = self::stored_between( $range['first'], $range['last'] );
		$out           = array();
		for ( $week = $range['first']; $week <= $range['last']; $week = $week->modify( '+1 week' ) ) {
			$key   = $week->format( 'Y-m-d' );
			$entry = array( 'weekStart' => $key );
			foreach ( self::DUTIES as $duty ) {
				$holder         = $saved[ $key ][ $duty ] ?? null;
				$entry[ $duty ] = null === $holder
					? null
					: ( null !== $holder['group'] ? $own : ( $names[ (int) $holder['congregation'] ] ?? self::SHARED_FALLBACK_LABEL ) );
			}
			$out[] = $entry;
		}
		return array(
			'congregation'  => $own,
			'congregations' => array_merge( array( $own ), array_values( $names ) ),
			'from'          => $range['first']->format( 'Y-m-d' ),
			'thisWeek'      => self::week_start( self::today() )->format( 'Y-m-d' ),
			'weeks'         => $out,
		);
	}

	/**
	 * Save some weeks of the plan. Callers have already checked who may edit.
	 *
	 * Each week sends both duties: a group id, `{"congregationId": n}` for
	 * another congregation, null for not planned, or (from apps before
	 * 0.42.0) "shared"; see choice().
	 *
	 * @param array<string,mixed> $input Exactly `weeks`.
	 * @return int Number of weeks saved.
	 * @throws Domain_Error When a week or a choice is invalid.
	 */
	public static function save( array $input ): int {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'weeks' ), 'hall duties' );
		if ( ! array_key_exists( 'weeks', $input ) ) {
			throw new Domain_Error( 'weeks is required.', 400, 'invalid_weeks' );
		}
		$weeks = Input::array( $input['weeks'], self::MAX_WEEKS, 'weeks' );
		if ( array() === $weeks ) {
			throw new Domain_Error( 'Choose at least one week to save.', 400, 'invalid_weeks' );
		}
		$requested = array();
		foreach ( $weeks as $week ) {
			if ( ! is_array( $week ) || array_is_list( $week ) ) {
				throw new Domain_Error( 'Each week must be an object.', 400, 'invalid_weeks' );
			}
			Input::assert_exact_keys( $week, array_merge( array( 'weekStart' ), self::DUTIES ), 'week' );
			foreach ( array_merge( array( 'weekStart' ), self::DUTIES ) as $key ) {
				if ( ! array_key_exists( $key, $week ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
					throw new Domain_Error( sprintf( '%s is required for each week.', $key ), 400, 'invalid_weeks' );
				}
			}
			$start = self::monday( $week['weekStart'], 'weekStart' )->format( 'Y-m-d' );
			if ( isset( $requested[ $start ] ) ) {
				throw new Domain_Error( 'Each week can be saved only once at a time.', 400, 'duplicate_week' );
			}
			$requested[ $start ] = $week;
		}
		$table = Tables::name( 'hall_duties' );
		return (int) Db::transaction(
			static function () use ( $wpdb, $table, $requested ): int {
				// Checked under the congregation list's lock, so a Settings save
				// cannot remove a congregation while a week is given to it.
				$congregations = array_column( self::locked_congregations(), 'id' );
				$active        = array_column( self::groups()['choices'], 'id' );
				// Editors send both duties of a week, so a group that has since closed
				// (or a congregation no longer listed) may come back unchanged while
				// only the other duty changes.
				$stored  = self::stored_in( array_keys( $requested ) );
				$changes = array();
				foreach ( $requested as $start => $week ) {
					foreach ( self::DUTIES as $duty ) {
						$changes[ $start ][ $duty ] = self::choice( $week[ $duty ], $duty, $active, $congregations, $stored[ $start ][ $duty ] ?? null );
					}
				}
				foreach ( $changes as $start => $duties ) {
					foreach ( $duties as $duty => $holder ) {
						Db::clear_error();
						if ( null === $holder ) {
							$deleted = $wpdb->delete(
								$table,
								array(
									'week_start' => $start,
									'duty'       => $duty,
								),
								array( '%s', '%s' )
							);
							if ( false === $deleted || Db::has_error() ) {
								throw new \RuntimeException( 'The hall cleaning plan could not be saved.' );
							}
							continue;
						}
						Db::assert_write(
							$wpdb->replace(
								$table,
								array(
									'week_start'      => $start,
									'duty'            => $duty,
									'group_id'        => $holder['group'],
									'congregation_id' => $holder['congregation'],
									'updated_at'      => Input::now(),
								),
								array( '%s', '%s', '%d', '%d', '%s' )
							),
							'The hall cleaning plan could not be saved.'
						);
					}
				}
				Security::require_audit(
					'hall_duties.update',
					'hall_duties',
					(string) array_key_first( $changes ),
					null,
					'success',
					array( 'weeks' => count( $changes ) )
				);
				return count( $changes );
			}
		);
	}

	/**
	 * The rotation helper: fill a run of weeks with a repeating pattern of
	 * groups and congregations. Callers have already checked who may edit.
	 *
	 * Week n of the run gets the pattern's n-th entry (round and round), so
	 * the pattern keeps to the calendar. Only duties nobody planned yet are
	 * filled; a duty already planned keeps its holder, even one saved at the
	 * same moment from another phone.
	 *
	 * @param array<string,mixed> $input Exactly `from` (a Monday), `weeks` (1 to 60), `duties` (cleaning, gardening or both) and `pattern` (1 to 10 entries: a group id or `{"congregationId": n}`).
	 * @return int How many duties were filled.
	 * @throws Domain_Error When the request is invalid.
	 */
	public static function fill( array $input ): int {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'from', 'weeks', 'duties', 'pattern' ), 'rotation' );
		foreach ( array( 'from', 'weeks', 'duties', 'pattern' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( sprintf( '%s is required.', $key ), 400, 'invalid_rotation' );
			}
		}
		$first     = self::monday( $input['from'], 'from' );
		$count     = Input::integer( $input['weeks'], 1, self::MAX_WEEKS, 'weeks' );
		$duty_list = Input::array( $input['duties'], count( self::DUTIES ), 'duties' );
		$duties    = array();
		foreach ( $duty_list as $duty ) {
			$duties[ Input::enum( $duty, self::DUTIES, 'duty' ) ] = true;
		}
		if ( array() === $duties || count( $duties ) !== count( $duty_list ) ) {
			throw new Domain_Error( 'Choose cleaning, gardening, or both, once each.', 400, 'invalid_rotation' );
		}
		$pattern_list = Input::array( $input['pattern'], self::MAX_PATTERN, 'pattern' );
		if ( array() === $pattern_list ) {
			throw new Domain_Error( 'Choose at least one group or congregation for the pattern.', 400, 'invalid_rotation' );
		}
		foreach ( $pattern_list as $entry ) {
			if ( null === $entry || self::SHARED === $entry ) {
				throw new Domain_Error( 'Each pattern entry must be a group or a congregation.', 400, 'invalid_rotation' );
			}
		}
		return (int) Db::transaction(
			static function () use ( $wpdb, $pattern_list, $duties, $first, $count ): int {
				// Checked under the congregation list's lock, as in save().
				$congregations = array_column( self::locked_congregations(), 'id' );
				$active        = array_column( self::groups()['choices'], 'id' );
				$pattern       = array();
				foreach ( $pattern_list as $entry ) {
					$pattern[] = self::choice( $entry, 'the pattern', $active, $congregations, null );
				}
				$values = array();
				$args   = array( Tables::name( 'hall_duties' ) );
				$now    = Input::now();
				for ( $index = 0; $index < $count; $index++ ) {
					$week   = $first->modify( '+' . $index . ' weeks' )->format( 'Y-m-d' );
					$holder = $pattern[ $index % count( $pattern ) ];
					foreach ( self::DUTIES as $duty ) {
						if ( ! isset( $duties[ $duty ] ) ) {
							continue;
						}
						$values[] = null === $holder['group'] ? '(%s, %s, NULL, %d, %s)' : '(%s, %s, %d, NULL, %s)';
						array_push( $args, $week, $duty, $holder['group'] ?? $holder['congregation'], $now );
					}
				}
				Db::clear_error();
				// A duty already planned keeps its row: the primary key is (week, duty).
				$filled = $wpdb->query(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments hold four values per row.
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fixed placeholder rows only.
						'INSERT IGNORE INTO %i (week_start, duty, group_id, congregation_id, updated_at) VALUES ' . implode( ', ', $values ),
						...$args
					)
				);
				if ( false === $filled || Db::has_error() ) {
					throw new \RuntimeException( 'The hall cleaning plan could not be filled.' );
				}
				Security::require_audit(
					'hall_duties.fill',
					'hall_duties',
					$first->format( 'Y-m-d' ),
					null,
					'success',
					array(
						'weeks'  => $count,
						'filled' => (int) $filled,
					)
				);
				return (int) $filled;
			}
		);
	}

	/**
	 * Settle the list of other congregations at the hall before Settings
	 * saves it.
	 *
	 * An entry without an `id` is new and gets an ID above every one given
	 * out before (kept in the LAST_CONGREGATION_ID_KEY row), so a removed
	 * congregation's ID never comes back for another one that a screen still
	 * showing the old list could then pick by mistake. An entry with an `id`
	 * must already be listed; renaming it keeps its weeks. A congregation left
	 * out of the list is removed only when it holds no week from this week on
	 * (its weeks must move first); its earlier weeks then show as not planned.
	 * Settings::put() calls this inside its transaction; it holds the list's
	 * lock (see locked_congregations()) until that transaction ends.
	 *
	 * @param mixed $value The list Settings received: `{id?, name}` entries.
	 * @return list<array{id:int,name:string}> The list to store, each with its ID.
	 * @throws Domain_Error When an entry is invalid, or a removed congregation still holds weeks.
	 * @throws \RuntimeException When the plan cannot be read or changed safely.
	 */
	public static function settle_congregations( mixed $value ): array {
		global $wpdb;
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new Domain_Error( 'The congregations at the hall must be a list.', 400, 'invalid_hall_congregations' );
		}
		$current = array_column( self::locked_congregations(), 'name', 'id' );
		$table   = Tables::name( 'hall_duties' );
		$last    = self::last_congregation_id();
		Db::clear_error();
		$used = $wpdb->get_col(
			$wpdb->prepare( 'SELECT DISTINCT congregation_id FROM %i WHERE congregation_id IS NOT NULL LIMIT 300', $table )
		);
		if ( Db::has_error() || ! is_array( $used ) ) {
			throw new \RuntimeException( 'The hall cleaning plan could not be read safely.' );
		}
		// Sites from before the high-water mark still never reuse an ID that is
		// listed or that a week carries.
		$taken = array_merge( array( $last ), array_keys( $current ), array_map( 'intval', $used ) );
		$next  = max( $taken ) + 1;
		$out   = array();
		$kept  = array();
		foreach ( $value as $entry ) {
			if ( ! is_array( $entry ) || array_is_list( $entry ) ) {
				throw new Domain_Error( 'Each congregation at the hall needs a name.', 400, 'invalid_hall_congregations' );
			}
			Input::assert_exact_keys( $entry, array( 'id', 'name' ), 'congregation at the hall' );
			$id = $entry['id'] ?? null;
			if ( null === $id ) {
				if ( $next > Congregation_Profile::MAX_HALL_CONGREGATION_ID ) {
					throw new Domain_Error( 'No more congregations can be added to the hall.', 409, 'hall_congregation_ids_used' );
				}
				$id = $next++;
			} elseif ( ! is_int( $id ) || ! array_key_exists( $id, $current ) ) {
				throw new Domain_Error( 'That congregation is no longer listed. Reload Settings and try again.', 409, 'stale_hall_congregation' );
			}
			$kept[ $id ] = true;
			$out[]       = array(
				'id'   => $id,
				'name' => $entry['name'] ?? null,
			);
		}
		$this_week = self::week_start( self::today() )->format( 'Y-m-d' );
		foreach ( $current as $id => $name ) {
			if ( isset( $kept[ $id ] ) ) {
				continue;
			}
			Db::clear_error();
			$upcoming = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT COUNT(*) AS weeks, MIN(week_start) AS first_week FROM %i WHERE congregation_id = %d AND week_start >= %s FOR UPDATE',
					$table,
					$id,
					$this_week
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $upcoming ) ) {
				throw new \RuntimeException( 'The hall cleaning plan could not be read safely.' );
			}
			$weeks = (int) ( $upcoming['weeks'] ?? 0 );
			if ( $weeks > 0 ) {
				$message = sprintf(
					'%1$s still has %2$s from the week of %3$s. Give them to someone else in Hall Cleaning before removing %1$s.',
					$name,
					1 === $weeks ? '1 duty' : $weeks . ' duties',
					(string) $upcoming['first_week']
				);
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( $message, 409, 'hall_congregation_has_weeks' );
			}
			Db::clear_error();
			$cleared = $wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE congregation_id = %d', $table, $id )
			);
			if ( false === $cleared || Db::has_error() ) {
				throw new \RuntimeException( 'The hall cleaning plan could not be changed safely.' );
			}
			Security::require_audit(
				'hall_duties.congregation_removed',
				'hall_duties',
				(string) $id,
				null,
				'success',
				array( 'earlierDutiesCleared' => (int) $cleared )
			);
		}
		$highest = max( $next - 1, $last );
		if ( $highest > $last ) {
			$encoded = Settings::stored_json( $highest );
			Db::clear_error();
			Db::assert_write(
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (setting_key, setting_value, is_encrypted, key_id, updated_at, updated_by) VALUES (%s, %s, 0, NULL, %s, %d) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_encrypted = VALUES(is_encrypted), key_id = VALUES(key_id), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
						Tables::name( 'settings' ),
						self::LAST_CONGREGATION_ID_KEY,
						$encoded,
						Input::now(),
						get_current_user_id()
					)
				),
				'The congregations at the hall could not be saved.'
			);
		}
		return $out;
	}

	/**
	 * Take the lock on the hall's congregation list, held until the
	 * transaction ends, and read the list as it is now.
	 *
	 * Settings saves (settle_congregations()) and plan saves (save(), fill())
	 * all take it first, so a congregation cannot be removed while a week is
	 * being given to it, and a week is never saved for a congregation that a
	 * Settings save has just removed.
	 *
	 * @return list<array{id:int,name:string}>
	 * @throws \RuntimeException When the list cannot be read safely.
	 */
	private static function locked_congregations(): array {
		global $wpdb;
		Db::clear_error();
		$wpdb->get_var(
			$wpdb->prepare( 'SELECT setting_key FROM %i WHERE setting_key = %s FOR UPDATE', Tables::name( 'settings' ), 'hallCongregations' )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The congregations at the hall could not be read safely.' );
		}
		// The list may have changed while this waited for the lock.
		Congregation_Profile::reset();
		return self::congregations();
	}

	/**
	 * The highest congregation ID ever given out, locked until the
	 * transaction ends; 0 before the first one.
	 *
	 * @throws \RuntimeException When it cannot be read safely.
	 */
	private static function last_congregation_id(): int {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT setting_value FROM %i WHERE setting_key = %s FOR UPDATE', Tables::name( 'settings' ), self::LAST_CONGREGATION_ID_KEY ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The congregations at the hall could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			return 0;
		}
		$value = json_decode( (string) ( $row['setting_value'] ?? '' ), true );
		if ( ! is_int( $value ) || $value < 0 ) {
			throw new \RuntimeException( 'The congregations at the hall are not stored safely.' );
		}
		return $value;
	}

	/**
	 * The other congregations at the hall, in their Settings order.
	 *
	 * @return list<array{id:int,name:string}>
	 * @throws \RuntimeException When settings cannot be read safely.
	 */
	public static function congregations(): array {
		$list = Congregation_Profile::values()['hallCongregations'] ?? array();
		return is_array( $list ) ? array_values( $list ) : array();
	}

	/**
	 * The duties one group has in a run of weeks, for that group's publishers.
	 *
	 * @param int    $group_id The publisher's group.
	 * @param string $from     First week's Monday.
	 * @param string $to       Last week's Monday.
	 * @return list<array{weekStart:string,duty:string}>
	 * @throws \RuntimeException When the plan cannot be read safely.
	 */
	public static function for_group( int $group_id, string $from, string $to ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT week_start, duty FROM %i WHERE group_id = %d AND week_start BETWEEN %s AND %s ORDER BY week_start, duty',
				Tables::name( 'hall_duties' ),
				$group_id,
				$from,
				$to
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The hall cleaning plan could not be read safely.' );
		}
		return array_values(
			array_filter(
				array_map(
					static fn( array $row ): array => array(
						'weekStart' => (string) $row['week_start'],
						'duty'      => (string) $row['duty'],
					),
					$rows
				),
				static fn( array $row ): bool => in_array( $row['duty'], self::DUTIES, true )
			)
		);
	}

	/**
	 * The Monday that starts the week containing a date.
	 *
	 * @param \DateTimeImmutable $date Any day of the week.
	 */
	public static function week_start( \DateTimeImmutable $date ): \DateTimeImmutable {
		return $date->setTime( 0, 0 )->setISODate( (int) $date->format( 'o' ), (int) $date->format( 'W' ), 1 );
	}

	/** The congregation's current date. */
	public static function today(): \DateTimeImmutable {
		return new \DateTimeImmutable( current_datetime()->format( 'Y-m-d' ), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * The name apps before 0.42.0 give their single "other congregation"
	 * choice: the only one listed, the old fallback when none is, and a
	 * request to update the app when the hall has several.
	 *
	 * @param list<array{id:int,name:string}> $congregations The other congregations at the hall.
	 */
	private static function legacy_shared_label( array $congregations ): string {
		return match ( count( $congregations ) ) {
			0 => self::SHARED_FALLBACK_LABEL,
			1 => (string) $congregations[0]['name'],
			default => self::SEVERAL_CONGREGATIONS_LABEL,
		};
	}

	/**
	 * The first and last Monday of a run of weeks.
	 *
	 * @param mixed $from  Any date in the first week; this week when empty.
	 * @param mixed $weeks Number of weeks; DEFAULT_WEEKS when empty.
	 * @return array{first:\DateTimeImmutable,last:\DateTimeImmutable}
	 * @throws Domain_Error When the date or the number of weeks is invalid.
	 */
	private static function range( mixed $from, mixed $weeks ): array {
		$first = null === $from || '' === $from
			? self::week_start( self::today() )
			: self::week_start( new \DateTimeImmutable( (string) Input::date( $from, 'from' ), new \DateTimeZone( 'UTC' ) ) );
		$count = null === $weeks || '' === $weeks ? self::DEFAULT_WEEKS : Input::integer( $weeks, 1, self::MAX_WEEKS, 'weeks' );
		return array(
			'first' => $first,
			'last'  => $first->modify( '+' . ( $count - 1 ) . ' weeks' ),
		);
	}

	/**
	 * A date that must be a Monday.
	 *
	 * @param mixed  $value Candidate date.
	 * @param string $field Field name, for the message.
	 * @throws Domain_Error When it is not a valid Monday.
	 */
	private static function monday( mixed $value, string $field ): \DateTimeImmutable {
		$date = new \DateTimeImmutable( (string) Input::date( $value, $field ), new \DateTimeZone( 'UTC' ) );
		if ( '1' !== $date->format( 'N' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be a Monday.', $field ), 400, 'invalid_week_start' );
		}
		return $date;
	}

	/**
	 * Who holds each planned duty in a run of weeks.
	 *
	 * @param \DateTimeImmutable $first First Monday.
	 * @param \DateTimeImmutable $last  Last Monday.
	 * @return array<string,array<string,array{group:int|null,congregation:int|null}>> By week, then duty.
	 * @throws \RuntimeException When the plan cannot be read safely.
	 */
	private static function stored_between( \DateTimeImmutable $first, \DateTimeImmutable $last ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT week_start, duty, group_id, congregation_id FROM %i WHERE week_start BETWEEN %s AND %s ORDER BY week_start, duty',
				Tables::name( 'hall_duties' ),
				$first->format( 'Y-m-d' ),
				$last->format( 'Y-m-d' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The hall cleaning plan could not be read safely.' );
		}
		return self::holders( $rows );
	}

	/**
	 * Who holds each planned duty in some weeks.
	 *
	 * @param string[] $weeks Mondays.
	 * @return array<string,array<string,array{group:int|null,congregation:int|null}>> By week, then duty.
	 * @throws \RuntimeException When the plan cannot be read safely.
	 */
	private static function stored_in( array $weeks ): array {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $weeks ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per week.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per week.
				"SELECT week_start, duty, group_id, congregation_id FROM %i WHERE week_start IN ($placeholders)",
				Tables::name( 'hall_duties' ),
				...$weeks
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The hall cleaning plan could not be read safely.' );
		}
		return self::holders( $rows );
	}

	/**
	 * Index stored rows by week and duty. A row with neither holder (saved
	 * before schema 1.0.63 and somehow not migrated) belongs to nobody.
	 *
	 * @param list<array<string,mixed>> $rows Stored rows.
	 * @return array<string,array<string,array{group:int|null,congregation:int|null}>>
	 */
	private static function holders( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$group        = null === ( $row['group_id'] ?? null ) ? null : (int) $row['group_id'];
			$congregation = null === ( $row['congregation_id'] ?? null ) ? null : (int) $row['congregation_id'];
			if ( null === $group && null === $congregation ) {
				continue;
			}
			$out[ (string) $row['week_start'] ][ (string) $row['duty'] ] = array(
				'group'        => $group,
				'congregation' => null === $group ? $congregation : null,
			);
		}
		return $out;
	}

	/**
	 * Validate one duty's choice.
	 *
	 * "shared" comes from apps before 0.42.0, which know one other
	 * congregation. It keeps a week another congregation already holds, and
	 * otherwise means the only congregation listed; with several listed the
	 * app cannot say which, so the app is asked to update.
	 *
	 * @param mixed                                            $value         A group id, `{"congregationId": n}`, "shared", or null.
	 * @param string                                           $duty          Duty name, for the message.
	 * @param int[]                                            $active        Active group ids.
	 * @param int[]                                            $congregations Listed congregation ids.
	 * @param array{group:int|null,congregation:int|null}|null $stored      Who holds this duty now, if anyone.
	 * @return array{group:int|null,congregation:int|null}|null The holder, or null for not planned.
	 * @throws Domain_Error When the choice is not one of those.
	 */
	private static function choice( mixed $value, string $duty, array $active, array $congregations, ?array $stored ): ?array {
		if ( null === $value ) {
			return null;
		}
		if ( self::SHARED === $value ) {
			if ( null !== $stored && null !== $stored['congregation'] ) {
				return $stored;
			}
			if ( 1 === count( $congregations ) ) {
				return array(
					'group'        => null,
					'congregation' => (int) $congregations[0],
				);
			}
			if ( array() === $congregations ) {
				throw new Domain_Error( 'No other congregation is listed for the hall. Add it under Settings & Privacy in WordPress first.', 409, 'no_hall_congregation' );
			}
			throw new Domain_Error( 'Several congregations use the hall. Update Congregation Assistant to choose which one does this week.', 409, 'app_update_required' );
		}
		if ( is_array( $value ) && ! array_is_list( $value ) && array( 'congregationId' ) === array_keys( $value ) ) {
			$id = $value['congregationId'];
			// A congregation no longer listed may stay where it is, as a closed group may.
			if ( is_int( $id ) && ( in_array( $id, $congregations, true ) || ( null !== $stored && $id === $stored['congregation'] ) ) ) {
				return array(
					'group'        => null,
					'congregation' => $id,
				);
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'Choose a congregation listed for the hall for %s.', $duty ), 400, 'invalid_hall_duty' );
		}
		if ( is_int( $value ) && ( in_array( $value, $active, true ) || ( null !== $stored && $value === $stored['group'] ) ) ) {
			return array(
				'group'        => $value,
				'congregation' => null,
			);
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
		throw new Domain_Error( sprintf( 'Choose an active group, a congregation at the hall, or nobody for %s.', $duty ), 400, 'invalid_hall_duty' );
	}

	/**
	 * Describe who does a duty.
	 *
	 * @param array{group:int|null,congregation:int|null} $holder Who holds it.
	 * @param array<int,string>                           $labels Every group's label, active or not.
	 * @param array<int,string>                           $names  Listed congregations' names by ID.
	 * @return array{groupId:int|null,shared:bool,label:string,congregationId:int|null}
	 */
	private static function assignee( array $holder, array $labels, array $names ): array {
		if ( null === $holder['group'] ) {
			$id = (int) $holder['congregation'];
			return array(
				'groupId'        => null,
				'shared'         => true,
				'label'          => $names[ $id ] ?? self::SHARED_FALLBACK_LABEL,
				'congregationId' => $id,
			);
		}
		return array(
			'groupId'        => $holder['group'],
			'shared'         => false,
			'label'          => $labels[ $holder['group'] ] ?? 'Group ' . $holder['group'],
			'congregationId' => null,
		);
	}

	/**
	 * Group labels, and the active groups an editor can choose.
	 *
	 * @return array{labels:array<int,string>,choices:list<array{id:int,label:string}>}
	 * @throws \RuntimeException When groups cannot be read safely.
	 */
	private static function groups(): array {
		return Groups::labels_and_choices();
	}
}
