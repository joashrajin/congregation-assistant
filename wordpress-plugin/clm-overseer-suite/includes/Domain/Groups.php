<?php
/**
 * Group and overseer-scope services.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Installer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Group records and authoritative overseer-scope management. */
final class Groups {
	/** Maximum rows re-scoped from any one table by a synchronous combine. */
	private const COMBINE_ROW_LIMIT = 5000;

	/** Maximum active groups considered by automatic scope continuity. */
	private const SCOPE_CONTINUITY_GROUP_LIMIT = 500;

	/** Maximum users eligible for one automatic scope extension. */
	private const SCOPE_CONTINUITY_USER_LIMIT = 500;

	/** Maximum group IDs checked per batched IN (...) statement. */
	private const DELETE_CHECK_BATCH_SIZE = 200;

	/** Refusal shared by assigned leaders and group-owned records, in the lists and in the delete. */
	public const DELETE_BLOCKED_HAS_RECORD = 'This group has congregation records and cannot be deleted. Keep it inactive instead.';

	/**
	 * Return groups visible to the current user.
	 *
	 * @return list<array<string,mixed>> Shaped group records.
	 * @throws \RuntimeException When the authorized group list cannot be read safely.
	 *
	 * @param bool $with_delete_checks True to add deleteBlockedReason (access managers only).
	 */
	public static function all( bool $with_delete_checks = false ): array {
		global $wpdb;
		Security::require_cap( 'clm_access_console' );
		$table = Tables::name( 'groups' );
		if ( Security::can( 'clm_manage_access' ) ) {
			Db::clear_error();
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, public_id, label, primary_participant_id, assistant_participant_id, display_order, active, created_at, updated_at FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY display_order,id', $table ), ARRAY_A );
		} else {
			$ids = Security::current_user_groups();
			if ( array() === $ids ) {
				return array();
			}
			$in        = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$arguments = array_merge( array( $table ), $ids );
			Db::clear_error();
			$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
				$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
					"SELECT id, public_id, label, primary_participant_id, assistant_participant_id, display_order, active, created_at, updated_at FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL AND id IN ($in) ORDER BY display_order,id",
					...$arguments
				),
				ARRAY_A
			);
		}
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The authorized group list could not be read safely.' );
		}
		$groups = array_map( array( self::class, 'shape' ), $rows );
		if ( $with_delete_checks && Security::can( 'clm_manage_access' ) ) {
			// Since plugin 0.1.233 the console's Groups page asks for these
			// (deleteChecks=1) to grey out Delete on an inactive group that
			// would be refused, and say why. Other screens never pay for them.
			$unresolved_ids = array();
			foreach ( $rows as $index => $row ) {
				if ( 0 !== (int) ( $row['active'] ?? 1 ) ) {
					$groups[ $index ]['deleteBlockedReason'] = null;
				} elseif ( self::has_assigned_leader( $row ) ) {
					$groups[ $index ]['deleteBlockedReason'] = self::DELETE_BLOCKED_HAS_RECORD;
				} else {
					$unresolved_ids[] = (int) $row['id'];
				}
			}
			$batched_reasons = array() === $unresolved_ids
				? array()
				: self::delete_blocked_reasons( $unresolved_ids );
			foreach ( $rows as $index => $row ) {
				if ( array_key_exists( 'deleteBlockedReason', $groups[ $index ] ) ) {
					continue;
				}
				$group_id                                = (int) $row['id'];
				$groups[ $index ]['deleteBlockedReason'] = $batched_reasons[ $group_id ] ?? null;
			}
		}
		return $groups;
	}

	/**
	 * Read the label of each given group that is still active, bounded to 100 rows.
	 *
	 * Used by the phone group lists and the printable report sheets, so both agree on
	 * which groups exist. The order is a fixed choice, never caller text.
	 *
	 * @param array<int,int> $group_ids Group identifiers.
	 * @param bool           $by_display_order True for the configured display order, false for label.
	 * @return list<array{id:int,label:string}> Active groups with their labels.
	 * @throws Domain_Error When more than 100 groups would be returned.
	 * @throws \RuntimeException When the labels cannot be read safely.
	 */
	public static function active_labels( array $group_ids, bool $by_display_order = false ): array {
		global $wpdb;
		$group_ids = array_values( array_unique( array_map( 'intval', $group_ids ) ) );
		if ( array() === $group_ids ) {
			return array();
		}
		$in    = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$order = $by_display_order ? 'display_order, label, id' : 'label, id';
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %d tokens, $order is one of two fixed strings, and values remain prepare arguments.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, label FROM %i WHERE id IN ({$in}) AND active = 1 AND deleted_at IS NULL ORDER BY {$order} LIMIT 101",
				Tables::name( 'groups' ),
				...$group_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Group labels could not be read safely.' );
		}
		if ( count( $rows ) > 100 ) {
			throw new Domain_Error( 'There are too many groups to display safely.', 413, 'too_many_groups' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'], $row['label'] ) || ! is_string( $row['label'] ) || '' === trim( $row['label'] ) ) {
				throw new \RuntimeException( 'Group labels could not be read safely.' );
			}
			$out[] = array(
				'id'    => (int) $row['id'],
				'label' => (string) $row['label'],
			);
		}
		return $out;
	}

	/**
	 * Every group's label, and the active groups an editor can choose, in
	 * display order. A group without a label is "Group <id>". Used where a
	 * plan names groups for everyone: hall duties and public-talk hospitality.
	 *
	 * @return array{labels:array<int,string>,choices:list<array{id:int,label:string}>}
	 * @throws \RuntimeException When groups cannot be read safely.
	 */
	public static function labels_and_choices(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, label, active, deleted_at FROM %i ORDER BY display_order, id LIMIT 201',
				Tables::name( 'groups' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 200 ) {
			throw new \RuntimeException( 'Groups could not be read safely.' );
		}
		$labels  = array();
		$choices = array();
		foreach ( $rows as $row ) {
			$id            = (int) $row['id'];
			$label         = trim( (string) ( $row['label'] ?? '' ) );
			$labels[ $id ] = '' === $label ? 'Group ' . $id : $label;
			if ( 1 === (int) $row['active'] && null === $row['deleted_at'] ) {
				$choices[] = array(
					'id'    => $id,
					'label' => $labels[ $id ],
				);
			}
		}
		return array(
			'labels'  => $labels,
			'choices' => $choices,
		);
	}

	/**
	 * The groups a publisher leads now, as overseer or assistant, read live.
	 *
	 * Leadership is checked only when it is saved (leadership_participant_id()),
	 * so everything is read again here: the group is active, not deleted and
	 * not merged; the publisher is its primary_participant_id (overseer) or
	 * assistant_participant_id (assistant); and the publisher is active, has
	 * not passed their last day in the congregation (site time), still belongs
	 * to that group, and is still an elder or a ministerial servant. Because a
	 * leader must be a member of the group he leads, this is at most one group
	 * in practice.
	 *
	 * Used for group overseers' reports on their ordinary publisher connection
	 * (since plugin 0.1.226). A database error throws, so the field-service
	 * routes answer 500 and refuse nothing for good: only a read that worked
	 * can say he no longer leads a group (403 group_leader_required).
	 *
	 * @param string $participant_id Publisher identifier.
	 * @return list<array{id:int,label:string,role:string}> Led groups in display order; role is overseer or assistant.
	 * @throws \RuntimeException When group leadership cannot be read safely.
	 */
	public static function led_groups( string $participant_id ): array {
		global $wpdb;
		if ( '' === $participant_id ) {
			return array();
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT g.id, g.label, g.primary_participant_id, g.assistant_participant_id FROM %i g
				 INNER JOIN %i p ON p.id = %s AND p.group_id = g.id
				 WHERE g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
					AND (g.primary_participant_id = %s OR g.assistant_participant_id = %s)
					AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
					AND (p.is_elder = 1 OR p.is_ministerial_servant = 1)
				 ORDER BY g.display_order, g.label, g.id LIMIT 101',
				Tables::name( 'groups' ),
				Tables::name( 'participants' ),
				$participant_id,
				$participant_id,
				$participant_id,
				current_datetime()->format( 'Y-m-d' )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 100 ) {
			throw new \RuntimeException( 'Group leadership could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \RuntimeException( 'Group leadership could not be read safely.' );
			}
			$id = (int) ( $row['id'] ?? 0 );
			if ( $id < 1 ) {
				continue;
			}
			$primary   = (string) ( $row['primary_participant_id'] ?? '' );
			$assistant = (string) ( $row['assistant_participant_id'] ?? '' );
			if ( $participant_id === $primary ) {
				$role = 'overseer';
			} elseif ( $participant_id === $assistant ) {
				$role = 'assistant';
			} else {
				continue;
			}
			$label = trim( (string) ( $row['label'] ?? '' ) );
			$out[] = array(
				'id'    => $id,
				'label' => '' === $label ? 'Group ' . $id : $label,
				'role'  => $role,
			);
		}
		return $out;
	}

	/**
	 * Return the minimal participant projection used by group roster cards.
	 *
	 * @return list<array<string,mixed>> Authorized roster summaries.
	 * @throws \RuntimeException When the bounded roster projection cannot be read safely.
	 */
	public static function participant_rosters(): array {
		global $wpdb;
		Security::require_cap( 'clm_view_group_members' );
		$group_ids = Security::current_user_groups();
		if ( array() === $group_ids ) {
			return array();
		}
		foreach ( $group_ids as $group_id ) {
			Security::require_group( $group_id, 'clm_view_group_members' );
		}
		$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$args         = array_merge( array( Tables::name( 'participants' ) ), $group_ids );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group-scope values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT id,group_id,first_name,last_name,active,is_baptized,is_elder,is_ministerial_servant,join_date,leave_date FROM %i WHERE group_id IN ($placeholders) ORDER BY group_id,last_name,first_name,id LIMIT 5001",
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 5000 ) {
			throw new \RuntimeException( 'The group participant rosters could not be read safely.' );
		}
		$pending = array() === $rows ? array() : Migration_State::pending_for_ids( array_column( $rows, 'id' ) );
		$out     = array_map(
			static fn( array $row ): array => array(
				'id'                       => (string) $row['id'],
				'groupId'                  => (int) $row['group_id'],
				'firstName'                => (string) $row['first_name'],
				'lastName'                 => (string) $row['last_name'],
				'active'                   => (bool) $row['active'],
				'isBaptized'               => (bool) $row['is_baptized'],
				'isElder'                  => (bool) $row['is_elder'],
				'isMinisterialServant'     => (bool) $row['is_ministerial_servant'],
				'joinDate'                 => $row['join_date'] ?? null,
				'leaveDate'                => $row['leave_date'] ?? null,
				'groupConfirmationPending' => true === ( $pending[ (string) $row['id'] ] ?? false ),
			),
			$rows
		);
		Security::audit(
			'group.participant_rosters',
			'participant_collection',
			hash( 'sha256', implode( '|', $group_ids ) ),
			null,
			'success',
			array(
				'groups' => $group_ids,
				'count'  => count( $out ),
			)
		);
		return $out;
	}

	/**
	 * Create a group.
	 *
	 * @param array<string,mixed> $input Validated request fields.
	 *
	 * @return array<string,mixed> Shaped group record.
	 */
	public static function create( array $input ): array {
		Security::require_cap( 'clm_manage_access' );
		Security::require_browser_session();
		return self::create_by_operator( $input );
	}

	/**
	 * Create a group for a WP-CLI command, which has no browser login to ask for.
	 *
	 * Everything that answers a web request or a phone uses create().
	 *
	 * @param array<string,mixed> $input Validated request fields.
	 *
	 * @return array<string,mixed> Shaped group record.
	 */
	public static function create_by_operator( array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_access' );
		$id          = Input::uuid();
		$now         = Input::now();
		$active      = array_key_exists( 'active', $input ) ? (int) Input::boolean( $input['active'], 'active' ) : 1;
		$group_id    = 0;
		$scope_users = array();
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $input, $id, $now, $active, &$group_id, &$scope_users ): void {
				Db::transaction(
					static function () use ( $wpdb, $input, $id, $now, $active, &$group_id, &$scope_users ): void {
						$table = Tables::name( 'groups' );
						Db::clear_error();
						$last_order = $wpdb->get_var(
							$wpdb->prepare( 'SELECT display_order FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY display_order DESC,id DESC LIMIT 1 FOR UPDATE', $table )
						);
						if (
							Db::has_error()
							|| ( null !== $last_order && ( ! is_numeric( $last_order ) || (int) $last_order < 0 || (int) $last_order >= 4294967295 ) )
						) {
							throw new \RuntimeException( 'The group order could not be read.' );
						}
						$display_order = null === $last_order ? 1 : (int) $last_order + 1;
						$scope_users   = 1 === $active ? self::complete_congregation_wide_scope_users() : array();
						Db::assert_write(
							$wpdb->insert(
								$table,
								array(
									'public_id'     => $id,
									'label'         => Input::text( $input['label'] ?? '', 120, 'label', true ),
									'display_order' => $display_order,
									'active'        => $active,
									'created_at'    => $now,
									'updated_at'    => $now,
								),
								array( '%s', '%s', '%d', '%d', '%s', '%s' )
							)
						);
						$group_id = (int) $wpdb->insert_id;
						self::grant_congregation_wide_scope( $group_id, $scope_users, $now );
						Security::require_audit(
							'group.create',
							'group',
							$id,
							$group_id,
							'success',
							array( 'added_count' => count( $scope_users ) )
						);
					}
				);
				self::refresh_congregation_wide_scope_users( $scope_users );
			}
		);
		$row = self::by_public_id( $id, true );
		return $row;
	}

	/**
	 * Update a group.
	 *
	 * @param string              $public_id Public group identifier.
	 * @param array<string,mixed> $input     Validated request fields.
	 *
	 * @return array<string,mixed> Shaped group record.
	 */
	public static function update( string $public_id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_access' );
		Security::require_browser_session();
		$public_id     = Input::id( $public_id, 'group id' );
		$preconditions = array();
		if ( array_key_exists( 'expectedUpdatedAt', $input ) ) {
			$preconditions['updated_at'] = self::group_update_precondition( $input['expectedUpdatedAt'] );
		}
		if ( array_key_exists( 'expectedOverseerParticipantId', $input ) ) {
			$preconditions['primary_participant_id'] = self::leadership_precondition( $input['expectedOverseerParticipantId'], 'expectedOverseerParticipantId' );
		}
		if ( array_key_exists( 'expectedAssistantParticipantId', $input ) ) {
			$preconditions['assistant_participant_id'] = self::leadership_precondition( $input['expectedAssistantParticipantId'], 'expectedAssistantParticipantId' );
		}
		if ( array_key_exists( 'expectedActive', $input ) ) {
			$preconditions['active'] = Input::boolean( $input['expectedActive'], 'expectedActive' );
		}

		$data    = array(
			'setup_placeholder' => 0,
			'updated_at'        => Input::now(),
		);
		$formats = array( '%d', '%s' );
		if ( array_key_exists( 'label', $input ) ) {
			$data['label'] = Input::text( $input['label'], 120, 'label', true );
			$formats[]     = '%s';
		}
		if ( array_key_exists( 'active', $input ) ) {
			$data['active'] = (int) Input::boolean( $input['active'], 'active' );
			$formats[]      = '%d';
		}
		$updates_overseer  = array_key_exists( 'overseerParticipantId', $input );
		$updates_assistant = array_key_exists( 'assistantParticipantId', $input );

		$affected_users = array();
		$scope_users    = array();
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $input, $data, $formats, $public_id, $preconditions, $updates_overseer, $updates_assistant, &$affected_users, &$scope_users ): void {
				Db::transaction(
					static function () use ( $wpdb, $input, $data, $formats, $public_id, $preconditions, $updates_overseer, $updates_assistant, &$affected_users, &$scope_users ): void {
						$deactivating = isset( $data['active'] ) && 0 === $data['active'];
						if ( $deactivating ) {
							$group_id = (int) self::live_row( $public_id, false )['id'];
							self::lock_public_emergency_invitations( $group_id );
							$row = self::locked_live_row( $public_id );
							if ( $group_id !== (int) $row['id'] ) {
								throw new \RuntimeException( 'The group identity changed while it was being deactivated.' );
							}
							self::assert_group_update_preconditions( $row, $preconditions );
							self::revoke_public_emergency_invitations( $group_id );
							self::assert_no_territory_allocation_responsibility( $group_id );
							self::delete_public_emergency_sessions( $group_id );
							$scope_table = Tables::name( 'overseer_groups' );
							Db::clear_error();
							$scope_rows = $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE group_id = %d AND revoked_at IS NULL FOR UPDATE', $scope_table, $group_id ) );
							if ( Db::has_error() ) {
								throw new \RuntimeException( 'Group scopes could not be locked.' );
							}
							$affected_users = array_map( 'absint', is_array( $scope_rows ) ? $scope_rows : array() );
							Db::assert_write( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE group_id = %d AND revoked_at IS NULL', $scope_table, Input::now(), $group_id ) ), 'Group scopes could not be revoked.' );
						} else {
							$row      = self::locked_live_row( $public_id );
							$group_id = (int) $row['id'];
							if ( isset( $data['active'] ) && 1 === $data['active'] && 0 === (int) $row['active'] ) {
								$scope_users = self::complete_congregation_wide_scope_users();
							}
							self::assert_group_update_preconditions( $row, $preconditions );
						}
						if ( $updates_overseer ) {
							$data['primary_participant_id'] = self::leadership_participant_id( $input['overseerParticipantId'], $group_id, 'overseer' );
							$formats[]                      = '%s';
						}
						if ( $updates_assistant ) {
							$data['assistant_participant_id'] = self::leadership_participant_id( $input['assistantParticipantId'], $group_id, 'assistant' );
							$formats[]                        = '%s';
						}
						$overseer_id  = $data['primary_participant_id'] ?? $row['primary_participant_id'] ?? null;
						$assistant_id = $data['assistant_participant_id'] ?? $row['assistant_participant_id'] ?? null;
						if ( null !== $overseer_id && null !== $assistant_id && (string) $overseer_id === (string) $assistant_id ) {
							throw new Domain_Error( 'The group overseer and assistant must be different participants.', 409, 'duplicate_group_leadership' );
						}
						$updated_fields = self::changed_group_update_fields( $row, $data, $updates_overseer, $updates_assistant );
						if ( isset( $data['active'] ) && $data['active'] !== (int) $row['active'] ) {
							Field_Service_Meetings::leave_past_turns( $group_id );
						}
						Db::assert_write( $wpdb->update( Tables::name( 'groups' ), $data, array( 'id' => $group_id ), $formats, array( '%d' ) ) );
						if ( $deactivating ) {
							self::hand_over_schedule_assignments( $group_id );
						}
						self::grant_congregation_wide_scope( $group_id, $scope_users, (string) $data['updated_at'] );
						Security::require_audit(
							'group.update',
							'group',
							$public_id,
							$group_id,
							'success',
							array(
								'added_count'    => count( $scope_users ),
								'updated_fields' => $updated_fields,
							)
						);
						if ( $updates_overseer ) {
							self::audit_leader_change( $group_id, 'overseer', $row['primary_participant_id'] ?? null, $data['primary_participant_id'] ?? null );
						}
						if ( $updates_assistant ) {
							self::audit_leader_change( $group_id, 'assistant', $row['assistant_participant_id'] ?? null, $data['assistant_participant_id'] ?? null );
						}
					}
				);
				self::refresh_congregation_wide_scope_users( $scope_users );
				foreach ( $affected_users as $user_id ) {
					\CLM\OverseerSuite\Mobile::revoke_user_devices( $user_id );
					\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
				}
			}
		);
		return self::by_public_id( $public_id, true );
	}

	/**
	 * Validate one optional optimistic group-update precondition.
	 *
	 * @param mixed $value Candidate database timestamp.
	 * @throws Domain_Error When the timestamp is not canonical UTC database form.
	 */
	private static function group_update_precondition( mixed $value ): string {
		$timestamp = Input::text( $value, 19, 'expectedUpdatedAt', true );
		$date      = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $timestamp, new \DateTimeZone( 'UTC' ) );
		if ( ! $date instanceof \DateTimeImmutable || $date->format( 'Y-m-d H:i:s' ) !== $timestamp ) {
			throw new Domain_Error( 'expectedUpdatedAt must be a valid database timestamp.', 400, 'invalid_request' );
		}
		return $timestamp;
	}

	/**
	 * Validate an exact nullable leadership precondition.
	 *
	 * @param mixed  $value Candidate participant identifier or explicit null.
	 * @param string $field Request field name for validation errors.
	 */
	private static function leadership_precondition( mixed $value, string $field ): ?string {
		return null === $value ? null : Input::id( $value, $field );
	}

	/**
	 * Compare optional client preconditions against an already locked group row.
	 *
	 * @param array<string,mixed> $row           Locked database row.
	 * @param array<string,mixed> $preconditions Validated expected values.
	 * @throws Domain_Error When the group changed after the editor loaded it.
	 */
	private static function assert_group_update_preconditions( array $row, array $preconditions ): void {
		$live_overseer  = self::stored_leadership_id( $row['primary_participant_id'] ?? null );
		$live_assistant = self::stored_leadership_id( $row['assistant_participant_id'] ?? null );
		$conflict       = array_key_exists( 'updated_at', $preconditions )
			&& (string) ( $row['updated_at'] ?? '' ) !== $preconditions['updated_at'];
		$conflict       = $conflict || (
			array_key_exists( 'primary_participant_id', $preconditions )
			&& $live_overseer !== $preconditions['primary_participant_id']
		);
		$conflict       = $conflict || (
			array_key_exists( 'assistant_participant_id', $preconditions )
			&& $live_assistant !== $preconditions['assistant_participant_id']
		);
		$conflict       = $conflict || (
			array_key_exists( 'active', $preconditions )
			&& ( 1 === (int) $row['active'] ) !== $preconditions['active']
		);
		if ( $conflict ) {
			throw new Domain_Error( 'This group changed while the editor was open. Reload it and try again.', 409, 'group_update_conflict' );
		}
	}

	/**
	 * Canonicalize one nullable leadership identifier read from storage.
	 *
	 * @param mixed $value Stored participant identifier.
	 */
	private static function stored_leadership_id( mixed $value ): ?string {
		return null === $value || '' === (string) $value ? null : (string) $value;
	}

	/**
	 * Audit who lost and who gained a group's overseer or assistant role.
	 *
	 * Naming a group's overseer or assistant gives his publisher connection
	 * the group's field-service reports (since plugin 0.1.226), so, as for the
	 * territory servant tick, each publisher is audited as the object of his
	 * own event: assigned false for the one who lost the role, true for the
	 * one who gained it. Nothing is written when the role did not change.
	 * Runs in the caller's transaction, so a failure undoes the change.
	 *
	 * @param int         $group_id Group whose leadership changed.
	 * @param string      $role     overseer or assistant.
	 * @param mixed       $before   Stored participant ID before the change.
	 * @param mixed       $after    Participant ID after the change.
	 * @param string|null $source   group_builder when the Group Builder applied it.
	 * @throws \RuntimeException When an audit event cannot be written.
	 */
	public static function audit_leader_change( int $group_id, string $role, mixed $before, mixed $after, ?string $source = null ): void {
		$before = self::stored_leadership_id( $before );
		$after  = self::stored_leadership_id( $after );
		if ( $before === $after ) {
			return;
		}
		$changes = array();
		if ( null !== $before ) {
			$changes[ $before ] = false;
		}
		if ( null !== $after ) {
			$changes[ $after ] = true;
		}
		foreach ( $changes as $participant_id => $assigned ) {
			Security::require_audit(
				'participant.group_leader_changed',
				'participant',
				(string) $participant_id,
				$group_id,
				'success',
				array(
					'assigned'   => $assigned,
					'leaderRole' => $role,
				) + ( null === $source ? array() : array( 'source' => $source ) )
			);
		}
	}

	/**
	 * Describe only requested fields whose normalized value differs from storage.
	 *
	 * @param array<string,mixed> $row               Locked database row.
	 * @param array<string,mixed> $data              Validated update values.
	 * @param bool                $updates_overseer  Whether overseer was submitted.
	 * @param bool                $updates_assistant Whether assistant was submitted.
	 * @return list<string> Privacy-safe changed-field codes.
	 */
	private static function changed_group_update_fields( array $row, array $data, bool $updates_overseer, bool $updates_assistant ): array {
		$updated_fields = array();
		if ( array_key_exists( 'label', $data ) && (string) ( $row['label'] ?? '' ) !== (string) $data['label'] ) {
			$updated_fields[] = 'label';
		}
		if ( array_key_exists( 'active', $data ) && (int) ( $row['active'] ?? 0 ) !== (int) $data['active'] ) {
			$updated_fields[] = 'active';
		}
		if ( $updates_overseer && self::stored_leadership_id( $row['primary_participant_id'] ?? null ) !== self::stored_leadership_id( $data['primary_participant_id'] ?? null ) ) {
			$updated_fields[] = 'group_overseer';
		}
		if ( $updates_assistant && self::stored_leadership_id( $row['assistant_participant_id'] ?? null ) !== self::stored_leadership_id( $data['assistant_participant_id'] ?? null ) ) {
			$updated_fields[] = 'group_assistant';
		}
		return $updated_fields;
	}

	/**
	 * Find healthy congregation-wide accounts covering the complete active set.
	 *
	 * The caller holds the provisioning mutex and a transaction. Active group
	 * rows are locked before their scope coverage is measured, so the users
	 * returned here had an exact all-active-groups scope before the new group was
	 * introduced. Role and capability drift is deliberately excluded.
	 *
	 * @return list<int> Eligible WordPress user IDs in canonical order.
	 * @throws \RuntimeException When coverage cannot be verified within bounds.
	 */
	private static function complete_congregation_wide_scope_users(): array {
		global $wpdb;

		$group_limit = self::SCOPE_CONTINUITY_GROUP_LIMIT + 1;
		Db::clear_error();
		$active_rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id LIMIT %d FOR UPDATE',
				Tables::name( 'groups' ),
				$group_limit
			)
		);
		if ( Db::has_error() || ! is_array( $active_rows ) || count( $active_rows ) > self::SCOPE_CONTINUITY_GROUP_LIMIT ) {
			throw new \RuntimeException( 'Congregation-wide group coverage could not be verified.' );
		}
		$active_groups = array();
		foreach ( $active_rows as $active_row ) {
			if ( ! is_int( $active_row ) && ( ! is_string( $active_row ) || ! ctype_digit( $active_row ) ) ) {
				throw new \RuntimeException( 'Congregation-wide group coverage returned an invalid group.' );
			}
			$group_id = absint( $active_row );
			if ( $group_id <= 0 ) {
				throw new \RuntimeException( 'Congregation-wide group coverage returned an invalid group.' );
			}
			$active_groups[ $group_id ] = true;
		}
		$active_group_ids = array_map( 'intval', array_keys( $active_groups ) );
		sort( $active_group_ids, SORT_NUMERIC );
		$user_limit = self::SCOPE_CONTINUITY_USER_LIMIT + 1;
		if ( array() === $active_group_ids ) {
			Db::clear_error();
			$candidate_rows = get_users(
				array(
					'blog_id'     => get_current_blog_id(),
					'role__in'    => array(
						Capabilities::ROLE_COORDINATOR,
						Capabilities::ROLE_SERVICE_OVERSEER,
						Capabilities::ROLE_SECRETARY,
					),
					'fields'      => 'ID',
					'number'      => $user_limit,
					'orderby'     => 'ID',
					'order'       => 'ASC',
					'count_total' => false,
				)
			);
		} else {
			$placeholders = implode( ',', array_fill( 0, count( $active_group_ids ), '%d' ) );
			$arguments    = array_merge(
				array( Tables::name( 'overseer_groups' ) ),
				$active_group_ids,
				array( count( $active_group_ids ), $user_limit )
			);
			Db::clear_error();
			$candidate_rows = $wpdb->get_col(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated active-group IN list.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
					"SELECT user_id FROM %i WHERE revoked_at IS NULL AND group_id IN ($placeholders) GROUP BY user_id HAVING COUNT(DISTINCT group_id) = %d ORDER BY user_id LIMIT %d",
					...$arguments
				)
			);
		}
		if ( Db::has_error() || ! is_array( $candidate_rows ) || count( $candidate_rows ) > self::SCOPE_CONTINUITY_USER_LIMIT ) {
			throw new \RuntimeException( 'Congregation-wide user coverage could not be verified.' );
		}

		$eligible = array();
		foreach ( $candidate_rows as $candidate_row ) {
			if ( ! is_int( $candidate_row ) && ( ! is_string( $candidate_row ) || ! ctype_digit( $candidate_row ) ) ) {
				throw new \RuntimeException( 'Congregation-wide user coverage returned an invalid account.' );
			}
			$user_id = absint( $candidate_row );
			clean_user_cache( $user_id );
			$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
			if ( $user instanceof \WP_User && null !== Capabilities::exact_congregation_wide_role( $user ) ) {
				$eligible[ $user_id ] = true;
			}
		}
		$eligible = array_map( 'intval', array_keys( $eligible ) );
		sort( $eligible, SORT_NUMERIC );
		return $eligible;
	}

	/**
	 * Extend verified congregation-wide users to one new active group.
	 *
	 * @param int    $group_id  New or reactivated internal group ID.
	 * @param array  $user_ids  Previously verified congregation-wide users.
	 * @param string $timestamp Transaction timestamp.
	 * @phpstan-param list<int> $user_ids
	 */
	private static function grant_congregation_wide_scope( int $group_id, array $user_ids, string $timestamp ): void {
		global $wpdb;

		if ( $group_id <= 0 || array() === $user_ids ) {
			return;
		}
		$actor = get_current_user_id();
		foreach ( $user_ids as $user_id ) {
			Db::assert_write(
				$wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (user_id,group_id,assigned_at,revoked_at,assigned_by,created_at) VALUES (%d,%d,%s,NULL,%d,%s) ON DUPLICATE KEY UPDATE assigned_at=VALUES(assigned_at),revoked_at=NULL,assigned_by=VALUES(assigned_by)',
						Tables::name( 'overseer_groups' ),
						$user_id,
						$group_id,
						$timestamp,
						$actor,
						$timestamp
					)
				),
				'Congregation-wide group scope could not be extended.'
			);
		}
	}

	/**
	 * Rebuild request-local scope state and compatibility mirrors after commit.
	 *
	 * The authoritative write has already committed. A compatibility-usermeta
	 * failure is therefore reported internally instead of making the successful
	 * group mutation look rolled back to the caller. Refreshing the request cache
	 * first ensures authorization observes the committed scope even when that
	 * non-authoritative mirror needs later repair.
	 *
	 * @param array $user_ids Users whose authoritative scope was extended.
	 * @phpstan-param list<int> $user_ids
	 */
	private static function refresh_congregation_wide_scope_users( array $user_ids ): void {
		foreach ( $user_ids as $user_id ) {
			try {
				\CLM\OverseerSuite\Access::refresh_user_group_cache( $user_id );
			} catch ( \Throwable $error ) {
				do_action( 'clm_overseer_internal_error', 'group_scope_cache_refresh', get_class( $error ) );
				continue;
			}
			try {
				\CLM\OverseerSuite\Access::refresh_user_groups_verified( $user_id );
			} catch ( \Throwable $error ) {
				do_action( 'clm_overseer_internal_error', 'group_scope_mirror_refresh', get_class( $error ) );
			}
		}
	}

	/**
	 * Replace the visible group order with an exact collection permutation.
	 *
	 * @param array<string,mixed> $input Validated request object.
	 * @throws Domain_Error When the requested order is invalid or stale.
	 */
	public static function reorder( array $input ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_access' );
		Security::require_browser_session();
		$raw_ids = $input['publicIds'] ?? null;
		if ( ! is_array( $raw_ids ) || ! array_is_list( $raw_ids ) ) {
			throw new Domain_Error( 'publicIds must be a JSON list.', 400, 'invalid_request' );
		}
		$public_ids = array();
		$seen       = array();
		foreach ( $raw_ids as $raw_id ) {
			$public_id = Input::id( $raw_id, 'group id' );
			if ( isset( $seen[ $public_id ] ) ) {
				throw new Domain_Error( 'The group order contains a duplicate identifier.', 400, 'invalid_request' );
			}
			$seen[ $public_id ] = true;
			$public_ids[]       = $public_id;
		}

		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $public_ids ): void {
				Db::transaction(
					static function () use ( $wpdb, $public_ids ): void {
						$table = Tables::name( 'groups' );
						Db::clear_error();
						$rows = $wpdb->get_results(
							$wpdb->prepare( 'SELECT id,public_id,display_order FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id FOR UPDATE', $table ),
							ARRAY_A
						);
						if ( ! is_array( $rows ) || Db::has_error() ) {
							throw new \RuntimeException( 'The groups could not be locked for ordering.' );
						}
						$by_public_id = array();
						foreach ( $rows as $row ) {
							$by_public_id[ (string) $row['public_id'] ] = $row;
						}
						if ( count( $public_ids ) !== count( $rows ) || array_diff( $public_ids, array_keys( $by_public_id ) ) ) {
							throw new Domain_Error( 'The group collection changed. Refresh and try the order again.', 409, 'group_order_conflict' );
						}

						$now = Input::now();
						foreach ( $public_ids as $index => $public_id ) {
							$row      = $by_public_id[ $public_id ];
							$position = $index + 1;
							if ( $position === (int) $row['display_order'] ) {
								continue;
							}
							Db::assert_write(
								$wpdb->update(
									$table,
									array(
										'display_order' => $position,
										'updated_at'    => $now,
									),
									array( 'id' => (int) $row['id'] ),
									array( '%d', '%s' ),
									array( '%d' )
								),
								'The group order could not be saved.'
							);
						}

						Db::clear_error();
						$stored = $wpdb->get_col(
							$wpdb->prepare( 'SELECT public_id FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY display_order,id FOR UPDATE', $table )
						);
						if ( Db::has_error() || ! is_array( $stored ) || array_map( 'strval', $stored ) !== $public_ids ) {
							throw new \RuntimeException( 'The stored group order could not be verified.' );
						}
						Security::require_audit( 'group.reorder', 'group_order', 'groups', null, 'success', array( 'count' => count( $public_ids ) ) );
					}
				);
			}
		);
	}

	/**
	 * Combine one established group into another without reusing either identity.
	 *
	 * The source group becomes a hidden retirement tombstone. Every mutable
	 * group-owned record is moved to the destination and every AEAD envelope whose
	 * context contains group_id is opened under the source context and sealed under
	 * the destination context in the same transaction. Audit rows remain immutable.
	 *
	 * @param string              $source_public_id Public identifier of the retiring group.
	 * @param array<string,mixed> $input            Confirmed target and concurrency fields.
	 * @return array{group:array<string,mixed>,summary:array<string,int>}
	 * @throws Domain_Error When validation, concurrency, or safe migration checks fail.
	 * @throws \Throwable When transactional work fails before the combine commits.
	 */
	public static function combine( string $source_public_id, array $input ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_access' );
		Security::require_browser_session();
		$source_public_id = Input::id( $source_public_id, 'source group id' );
		$target_public_id = Input::id( $input['targetPublicId'] ?? '', 'targetPublicId' );
		if ( $source_public_id === $target_public_id ) {
			throw new Domain_Error( 'A group cannot be combined into itself.', 400, 'invalid_group_combine' );
		}
		if ( ! array_key_exists( 'confirmed', $input ) || ! Input::boolean( $input['confirmed'], 'confirmed' ) ) {
			throw new Domain_Error( 'Confirm the permanent group combination before continuing.', 409, 'group_combine_confirmation_required' );
		}
		$expected_source       = Input::text( $input['expectedSourceUpdatedAt'] ?? '', 19, 'expectedSourceUpdatedAt', true );
		$expected_target       = Input::text( $input['expectedTargetUpdatedAt'] ?? '', 19, 'expectedTargetUpdatedAt', true );
		$affected_users        = array();
		$moved_people          = array();
		$summary               = array();
		$result_group          = array();
		$transaction_committed = false;

		try {
			\CLM\OverseerSuite\Access::with_provisioning_lock(
				static function () use ( $wpdb, $source_public_id, $target_public_id, $expected_source, $expected_target, &$affected_users, &$moved_people, &$summary, &$result_group, &$transaction_committed ): void {
					Security::require_fresh_cap( 'clm_manage_access' );
					Security::require_browser_session();
					\CLM\OverseerSuite\Support_Digest_Lock::with(
						static function () use ( $wpdb, $source_public_id, $target_public_id, $expected_source, $expected_target, &$affected_users, &$moved_people, &$summary, &$result_group, &$transaction_committed ): void {
							Db::transaction(
								static function () use ( $wpdb, $source_public_id, $target_public_id, $expected_source, $expected_target, &$affected_users, &$moved_people, &$summary, &$result_group ): void {
									$source_hint = self::live_row( $source_public_id, false );
									$target_hint = self::live_row( $target_public_id, false );
									$source_id   = (int) $source_hint['id'];
									$target_id   = (int) $target_hint['id'];

									// Public emergency writers lock invitation -> family -> group -> session.
									// Match that order before taking the two group lifecycle locks.
									self::lock_combine_rows( 'emergency_invites', $source_id );
									self::lock_combine_rows( 'emergency_families', $source_id );
									$groups = self::locked_combine_groups( $source_id, $target_id );
									$source = $groups[ $source_id ] ?? null;
									$target = $groups[ $target_id ] ?? null;
									if ( ! is_array( $source ) || ! is_array( $target ) ) {
										throw new Domain_Error( 'One of the selected groups no longer exists.', 409, 'group_combine_conflict' );
									}
									if ( 1 !== (int) $source['active'] || 1 !== (int) $target['active'] ) {
										throw new Domain_Error( 'Only two active groups can be combined.', 409, 'group_inactive' );
									}
									if ( (string) $source['updated_at'] !== $expected_source || (string) $target['updated_at'] !== $expected_target ) {
										throw new Domain_Error( 'One of the groups changed while the warning was open. Reload and try again.', 409, 'group_combine_conflict' );
									}

									self::assert_combine_supported( $source_id, $target_id );
									$now     = Input::now();
									$summary = self::move_group_owned_records( $source_id, $target_id, $now, $moved_people );
									if ( array() !== $moved_people ) {
										Migration_State::confirm_participants( $moved_people );
									}

									$affected_users = array_values(
										array_unique(
											array_merge(
												self::revoke_source_scopes( $source_id, $now ),
												self::linked_users_for_participants( $moved_people )
											)
										)
									);
									sort( $affected_users, SORT_NUMERIC );
									self::revoke_combine_mobile_bindings( $moved_people, $affected_users, $now );
									Db::assert_write(
										$wpdb->update(
											Tables::name( 'groups' ),
											array(
												'primary_participant_id' => null,
												'assistant_participant_id' => null,
												'display_order' => 0,
												'active' => 0,
												'merged_into_group_id' => $target_id,
												'merged_at' => $now,
												'merged_by' => get_current_user_id(),
												'updated_at' => $now,
											),
											array( 'id' => $source_id )
										),
										'The source group could not be retired.'
									);
									Db::assert_write(
										$wpdb->update(
											Tables::name( 'groups' ),
											array(
												'setup_placeholder' => 0,
												'updated_at' => $now,
											),
											array( 'id' => $target_id )
										),
										'The destination group could not be finalized.'
									);
									self::compact_visible_group_order( $now );
									$groups_touched = array( $source_id, $target_id );
									foreach ( $groups_touched as $audit_group_id ) {
										Security::require_audit(
											'group.combine',
											'group',
											$source_public_id,
											$audit_group_id,
											'success',
											array(
												'fromGroupId' => $source_id,
												'groups' => $groups_touched,
												'count'  => (int) ( $summary['participants'] ?? 0 ),
											)
										);
									}
									$result_group = self::shape( self::live_row( $target_public_id, false ) );
								}
							);
							$transaction_committed = true;
						}
					);
				}
			);
		} catch ( \Throwable $error ) {
			if ( ! $transaction_committed ) {
				throw $error;
			}
			self::report_combine_cleanup_failure( 'group_combine_coordination_release', $error );
		}

		foreach ( $affected_users as $user_id ) {
			try {
				\CLM\OverseerSuite\Access::refresh_user_groups_verified( $user_id );
			} catch ( \Throwable $error ) {
				self::report_combine_cleanup_failure( 'group_combine_scope_refresh', $error );
			}
			try {
				\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
			} catch ( \Throwable $error ) {
				self::report_combine_cleanup_failure( 'group_combine_session_destroy', $error );
			}
		}

		return array(
			'group'   => $result_group,
			'summary' => $summary,
		);
	}

	/**
	 * Retire already locked active groups as part of one Group Builder push.
	 *
	 * The builder owns the canonical invite -> family -> group lock order and calls
	 * this only after moving every non-departed participant out. Historical rows
	 * retain their group IDs, except the parts and duties of the midweek and
	 * support schedules: those go to the groups of their people, or their months
	 * could no longer be read or changed. This method never deletes, merges,
	 * renames, or reorders a group.
	 *
	 * @param list<array<string,mixed>> $groups Locked active group rows.
	 * @return list<int> WordPress user IDs whose active group scopes were revoked.
	 * @throws \LogicException When called outside the builder transaction.
	 * @throws Domain_Error When retirement is no longer safe or authorized.
	 * @throws \RuntimeException When locked retirement state cannot be written safely.
	 */
	public static function retire_locked_from_builder( array $groups ): array {
		global $wpdb;
		if ( array() === $groups ) {
			return array();
		}
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Group Builder retirement requires a managed transaction.' );
		}
		Security::require_fresh_cap( 'clm_manage_access' );
		usort( $groups, static fn( array $left, array $right ): int => (int) $left['id'] <=> (int) $right['id'] );
		$affected_users = array();
		$now            = Input::now();
		foreach ( $groups as $group ) {
			$group_id  = Input::integer( $group['id'] ?? null, 1, 65535, 'groupId' );
			$public_id = Input::id( $group['public_id'] ?? '', 'group id' );
			if ( 1 !== (int) ( $group['active'] ?? 0 ) ) {
				throw new Domain_Error( 'A group selected for retirement is no longer active.', 409, 'group_builder_conflict' );
			}

			Db::clear_error();
			$remaining = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE group_id = %d ORDER BY BINARY id LIMIT 1 FOR UPDATE',
					Tables::name( 'participants' ),
					$group_id
				)
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'Retiring group membership could not be verified.' );
			}
			if ( null !== $remaining ) {
				throw new Domain_Error( 'A group can be retired only after every current, future, and departed participant record has been safely resolved.', 409, 'group_builder_retirement_not_empty' );
			}

			self::assert_no_territory_allocation_responsibility( $group_id );
			self::revoke_public_emergency_invitations( $group_id );
			self::delete_public_emergency_sessions( $group_id );

			$scope_table = Tables::name( 'overseer_groups' );
			$limit       = self::SCOPE_CONTINUITY_USER_LIMIT + 1;
			Db::clear_error();
			$scope_rows = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT user_id FROM %i WHERE group_id = %d AND revoked_at IS NULL ORDER BY user_id LIMIT %d FOR UPDATE',
					$scope_table,
					$group_id,
					$limit
				)
			);
			if ( Db::has_error() || ! is_array( $scope_rows ) || count( $scope_rows ) > self::SCOPE_CONTINUITY_USER_LIMIT ) {
				throw new \RuntimeException( 'Retiring group scopes could not be locked within the safety limit.' );
			}
			$affected_users = array_merge( $affected_users, array_map( 'absint', $scope_rows ) );

			Field_Service_Meetings::leave_past_turns( $group_id );
			$updated = $wpdb->update(
				Tables::name( 'groups' ),
				array(
					'primary_participant_id'   => null,
					'assistant_participant_id' => null,
					'active'                   => 0,
					'updated_at'               => $now,
				),
				array(
					'id'     => $group_id,
					'active' => 1,
				)
			);
			if ( 1 !== Db::assert_write( $updated, 'The group could not be retired by the Group Builder.' ) ) {
				throw new \RuntimeException( 'The group changed while it was being retired.' );
			}
			$revoked_scope_count = Db::assert_write(
				$wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET revoked_at = %s WHERE group_id = %d AND revoked_at IS NULL',
						$scope_table,
						$now,
						$group_id
					)
				),
				'Retiring group scopes could not be revoked.'
			);
			if ( count( $scope_rows ) !== $revoked_scope_count ) {
				throw new \RuntimeException( 'Retiring group scopes changed while they were being revoked.' );
			}
			Security::require_audit(
				'group.deactivate',
				'group',
				$public_id,
				$group_id,
				'success',
				array(
					'groups' => array( $group_id ),
					'source' => 'group_builder',
				)
			);
		}
		// After all of them: nobody's parts may go to a group that is retired in the same push.
		foreach ( $groups as $group ) {
			self::hand_over_schedule_assignments( (int) $group['id'] );
		}
		$affected_users = array_values( array_unique( array_filter( $affected_users ) ) );
		sort( $affected_users, SORT_NUMERIC );
		return $affected_users;
	}

	/**
	 * Give a deactivated group's midweek parts and support duties to the groups its people are in.
	 *
	 * Somebody who is still in the deactivated group has no other, so theirs go to the
	 * congregation's first active group: a part belongs to the meeting, and its month could
	 * otherwise no longer be assigned, cleared, auto-filled or printed whole. Past months go
	 * along, as when groups are combined. Nobody's own group changes here.
	 *
	 * @param int $group_id Group that has just been deactivated.
	 * @throws \RuntimeException When the groups or their people cannot be read.
	 */
	private static function hand_over_schedule_assignments( int $group_id ): void {
		global $wpdb;
		Db::clear_error();
		$active = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL AND merged_into_group_id IS NULL AND id <> %d ORDER BY display_order,id',
				Tables::name( 'groups' ),
				$group_id
			)
		);
		if ( Db::has_error() || ! is_array( $active ) ) {
			throw new \RuntimeException( 'The active groups could not be read.' );
		}
		$active = array_map( 'intval', $active );
		if ( array() === $active ) {
			return;
		}
		$people = $wpdb->get_results( $wpdb->prepare( 'SELECT id,group_id FROM %i WHERE group_id <> %d', Tables::name( 'participants' ), $group_id ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $people ) ) {
			throw new \RuntimeException( 'The groups of the publishers could not be read.' );
		}
		$current   = array_column( $people, 'group_id', 'id' );
		$group_for = static function ( string $participant_id ) use ( $active, $current ): int {
			$own = (int) ( $current[ $participant_id ] ?? 0 );
			return in_array( $own, $active, true ) ? $own : $active[0];
		};
		Schedule::reassign_group_ownership_to_people( $group_id, $group_for );
		Support_Roster::reassign_group_ownership_to_people( $group_id, $group_for );
	}

	/**
	 * Refresh and revoke access after a committed Group Builder retirement.
	 *
	 * Cleanup failures are reported internally so a successful irreversible push
	 * is never returned to the browser as a retryable transaction failure. After
	 * a verified scope refresh, the actor's current browser session is preserved
	 * long enough to receive the successful response; their other sessions and all
	 * affected mobile devices are still revoked.
	 *
	 * @param array $user_ids List of affected WordPress user IDs.
	 * @phpstan-param list<int> $user_ids
	 */
	public static function complete_builder_retirement_cleanup( array $user_ids ): void {
		$user_ids        = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
		$current_user_id = get_current_user_id();
		foreach ( $user_ids as $user_id ) {
			$scope_refreshed = false;
			try {
				\CLM\OverseerSuite\Access::refresh_user_groups_verified( $user_id );
				$scope_refreshed = true;
			} catch ( \Throwable $error ) {
				self::report_combine_cleanup_failure( 'group_builder_retirement_scope_refresh', $error );
			}
			try {
				\CLM\OverseerSuite\Mobile::revoke_user_devices( $user_id );
			} catch ( \Throwable $error ) {
				self::report_combine_cleanup_failure( 'group_builder_retirement_mobile_revoke', $error );
			}
			try {
				$sessions = \WP_Session_Tokens::get_instance( $user_id );
				if ( $scope_refreshed && $user_id === $current_user_id ) {
					$current_token = wp_get_session_token();
					if ( '' === $current_token ) {
						$sessions->destroy_all();
					} else {
						$sessions->destroy_others( $current_token );
					}
				} else {
					$sessions->destroy_all();
				}
			} catch ( \Throwable $error ) {
				self::report_combine_cleanup_failure( 'group_builder_retirement_session_destroy', $error );
			}
		}
	}

	/**
	 * Deactivate a group and revoke its active access paths.
	 *
	 * @param string $public_id Public group identifier.
	 */
	public static function delete( string $public_id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_access' );
		Security::require_browser_session();
		$public_id      = Input::id( $public_id, 'group id' );
		$affected_users = array();
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $public_id, &$affected_users ): void {
				Db::transaction(
					static function () use ( $wpdb, $public_id, &$affected_users ): void {
						$group_id = (int) self::live_row( $public_id, false )['id'];
						$now      = Input::now();
						self::lock_public_emergency_invitations( $group_id );
						$row = self::locked_live_row( $public_id );
						if ( $group_id !== (int) $row['id'] ) {
							throw new \RuntimeException( 'The group identity changed while it was being deactivated.' );
						}
						self::revoke_public_emergency_invitations( $group_id );
						self::assert_no_territory_allocation_responsibility( $group_id );
						self::delete_public_emergency_sessions( $group_id );
						$scope_table = Tables::name( 'overseer_groups' );
						Db::clear_error();
						$scope_rows = $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE group_id = %d AND revoked_at IS NULL FOR UPDATE', $scope_table, $group_id ) );
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'Group scopes could not be locked.' );
						}
						$affected_users = array_map( 'absint', is_array( $scope_rows ) ? $scope_rows : array() );
						if ( 1 === (int) $row['active'] ) {
							Field_Service_Meetings::leave_past_turns( $group_id );
						}
						Db::assert_write(
							$wpdb->update(
								Tables::name( 'groups' ),
								array(
									'active'     => 0,
									'updated_at' => $now,
								),
								array( 'id' => $group_id )
							)
						);
						self::hand_over_schedule_assignments( $group_id );
						$result = $wpdb->query(
							$wpdb->prepare(
								'UPDATE %i SET revoked_at = %s WHERE group_id = %d AND revoked_at IS NULL',
								$scope_table,
								$now,
								$group_id
							)
						);
						Db::assert_write( $result, 'Group scopes could not be revoked.' );
						Security::require_audit( 'group.deactivate', 'group', $public_id, $group_id );
					}
				);
				foreach ( $affected_users as $user_id ) {
					\CLM\OverseerSuite\Mobile::revoke_user_devices( $user_id );
					\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
				}
			}
		);
	}

	/**
	 * Delete an unused inactive group from the visible collection.
	 *
	 * The stable identifiers remain as a minimal tombstone so legacy imports and
	 * AUTO_INCREMENT can never reuse an identity already present in audit history.
	 * Any operational/privacy row, primary participant, or active overseer scope
	 * blocks the operation. Root group-owned writers lock and revalidate the
	 * active group row before writing, so a request authorized before deactivation
	 * cannot attach data after the tombstone. Revoked scope and audit history stay.
	 *
	 * @param string $public_id Public group identifier.
	 */
	public static function delete_unused( string $public_id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_access' );
		Security::require_browser_session();
		$public_id = Input::id( $public_id, 'group id' );

		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $public_id ): void {
				Db::transaction(
					static function () use ( $wpdb, $public_id ): void {
						$table = Tables::name( 'groups' );
						Db::clear_error();
						$row      = self::locked_live_row( $public_id );
						$group_id = (int) $row['id'];
						$blocker  = self::delete_blocker( $row, true );
						if ( null !== $blocker ) {
							throw $blocker;
						}

						$now = Input::now();
						Db::assert_write(
							$wpdb->update(
								$table,
								array(
									'label'             => 'Deleted group',
									'primary_participant_id' => null,
									'assistant_participant_id' => null,
									'setup_placeholder' => 0,
									'display_order'     => 0,
									'active'            => 0,
									'updated_at'        => $now,
									'deleted_at'        => $now,
								),
								array(
									'id'         => $group_id,
									'deleted_at' => null,
								),
								array( '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' ),
								array( '%d', '%s' )
							),
							'The group could not be deleted.'
						);
						Security::require_audit( 'group.delete', 'group', $public_id, $group_id );
					}
				);
			}
		);
	}

	/**
	 * Whether a group row still names a primary or assistant participant.
	 *
	 * @param array<string,mixed> $row Live group row with leader participant columns.
	 */
	public static function has_assigned_leader( array $row ): bool {
		return ( null !== ( $row['primary_participant_id'] ?? null ) && '' !== (string) $row['primary_participant_id'] )
			|| ( null !== ( $row['assistant_participant_id'] ?? null ) && '' !== (string) $row['assistant_participant_id'] );
	}

	/**
	 * Why deleting each given inactive group would be refused, keyed by group ID.
	 *
	 * Batched read-only counterpart to delete_blocker() for the console's group
	 * lists. Checks tables in the exact same precedence order, querying only
	 * unresolved group IDs per table and stopping early once every ID resolves.
	 * Database errors fail open so list endpoints return null for unresolved IDs
	 * while delete_unused() still checks again under its locks.
	 *
	 * @param array<int,int> $inactive_group_ids Internal IDs of inactive groups without assigned leaders.
	 * @return array<int,?string> Map of group ID => refusal message or null when allowed/unverifiable.
	 */
	public static function delete_blocked_reasons( array $inactive_group_ids ): array {
		$unresolved = array();
		foreach ( $inactive_group_ids as $group_id ) {
			$id = (int) $group_id;
			if ( $id > 0 ) {
				$unresolved[ $id ] = $id;
			}
		}
		if ( array() === $unresolved ) {
			return array();
		}

		$reasons = array_fill_keys( array_values( $unresolved ), null );
		$checks  = array(
			array( 'allocation', '', 'Reassign this group\'s territories before deactivating or deleting it.' ),
			array( 'cycle', '', 'This group has territory progress history and cannot be deleted. Keep it inactive instead.' ),
			array( 'scope', '', 'This group still has active overseer access. Deactivate it and try again.' ),
		);
		foreach ( Installer::group_owned_tables() as $logical_table ) {
			$checks[] = array( 'owned', $logical_table, self::DELETE_BLOCKED_HAS_RECORD );
		}

		try {
			foreach ( $checks as $check ) {
				if ( array() === $unresolved ) {
					break;
				}
				$matched_ids = self::referenced_group_ids( $check[0], $check[1], array_values( $unresolved ) );
				foreach ( $matched_ids as $matched_id ) {
					if ( isset( $unresolved[ $matched_id ] ) ) {
						$reasons[ $matched_id ] = $check[2];
						unset( $unresolved[ $matched_id ] );
					}
				}
			}
		} catch ( \RuntimeException $error ) {
			unset( $error );
			return $reasons;
		}

		return $reasons;
	}

	/**
	 * Which of the given group IDs are referenced by a CLM table (read-only batch).
	 *
	 * @param string         $kind          allocation, cycle, scope, or owned.
	 * @param string         $logical_table CLM table without prefix (owned only).
	 * @param array<int,int> $group_ids     Non-empty list of internal group identifiers.
	 * @return array<int,int> Referenced group IDs.
	 * @throws \RuntimeException When the table cannot be read safely.
	 */
	private static function referenced_group_ids( string $kind, string $logical_table, array $group_ids ): array {
		global $wpdb;

		$matched = array();
		foreach ( array_chunk( $group_ids, self::DELETE_CHECK_BATCH_SIZE ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %d tokens and all values remain prepare arguments.
			switch ( $kind ) {
				case 'allocation':
					$table   = Tables::name( 'territories' );
					$failure = 'Territory allocation responsibility could not be verified.';
					$sql     = $wpdb->prepare(
						"SELECT DISTINCT allocation_group_id FROM %i WHERE allocation_group_id IN ({$in})",
						$table,
						...$chunk
					);
					break;
				case 'cycle':
					$table   = Tables::name( 'territory_allocation_cycles' );
					$failure = 'Territory allocation-cycle history could not be verified.';
					$sql     = $wpdb->prepare(
						"SELECT DISTINCT group_id FROM %i WHERE group_id IN ({$in})",
						$table,
						...$chunk
					);
					break;
				case 'scope':
					$table   = Tables::name( 'overseer_groups' );
					$failure = 'Group access history could not be verified.';
					$sql     = $wpdb->prepare(
						"SELECT DISTINCT group_id FROM %i WHERE group_id IN ({$in}) AND revoked_at IS NULL",
						$table,
						...$chunk
					);
					break;
				default:
					$table   = Tables::name( $logical_table );
					$failure = 'Group ownership could not be verified.';
					$sql     = $wpdb->prepare(
						"SELECT DISTINCT group_id FROM %i WHERE group_id IN ({$in})",
						$table,
						...$chunk
					);
			}
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			Db::clear_error();
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared just above.
			$found = $wpdb->get_col( $sql );
			if ( Db::has_error() || ! is_array( $found ) ) {
				throw new \RuntimeException( $failure ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message.
			}
			foreach ( $found as $id ) {
				$matched[ (int) $id ] = true;
			}
		}

		return array_keys( $matched );
	}

	/**
	 * Why an unused-group delete would be refused, or null when it would not.
	 *
	 * Used by delete_unused(), which locks every row it reads. The console's
	 * group lists grey out Delete with delete_blocked_reasons(), which reads
	 * without locks for many groups at once: keep the checks, their order and
	 * their words the same in both, so the list and the refusal agree.
	 *
	 * @param array<string,mixed> $row  Live group row (id, active and leaders).
	 * @param bool                $lock True to read with FOR UPDATE.
	 * @throws \RuntimeException When a reference cannot be checked safely.
	 */
	private static function delete_blocker( array $row, bool $lock ): ?Domain_Error {
		$group_id = (int) $row['id'];
		if ( 0 !== (int) $row['active'] ) {
			return new Domain_Error( 'Deactivate the group before deleting it.', 409, 'group_active' );
		}
		if ( self::has_assigned_leader( $row ) ) {
			return new Domain_Error( self::DELETE_BLOCKED_HAS_RECORD, 409, 'group_not_empty' );
		}
		if ( self::group_reference_exists( 'allocation', '', $group_id, $lock ) ) {
			return new Domain_Error( 'Reassign this group\'s territories before deactivating or deleting it.', 409, 'group_not_empty' );
		}
		if ( self::group_reference_exists( 'cycle', '', $group_id, $lock ) ) {
			return new Domain_Error( 'This group has territory progress history and cannot be deleted. Keep it inactive instead.', 409, 'group_not_empty' );
		}
		if ( self::group_reference_exists( 'scope', '', $group_id, $lock ) ) {
			return new Domain_Error( 'This group still has active overseer access. Deactivate it and try again.', 409, 'group_has_access' );
		}
		foreach ( Installer::group_owned_tables() as $logical_table ) {
			if ( self::group_reference_exists( 'owned', $logical_table, $group_id, $lock ) ) {
				return new Domain_Error( self::DELETE_BLOCKED_HAS_RECORD, 409, 'group_not_empty' );
			}
		}
		return null;
	}

	/**
	 * Whether any row of a CLM table points at the group. Each kind keeps its
	 * own literal query and failure message, as the delete always had.
	 *
	 * @param string $kind          allocation (territories.allocation_group_id), cycle
	 *                              (territory_allocation_cycles), scope (unrevoked
	 *                              overseer_groups) or owned (a group-owned table).
	 * @param string $logical_table CLM table without prefix (owned only).
	 * @param int    $group_id      Internal group identifier.
	 * @param bool   $lock          True to read with FOR UPDATE.
	 * @throws \RuntimeException When the table cannot be read safely.
	 */
	private static function group_reference_exists( string $kind, string $logical_table, int $group_id, bool $lock ): bool {
		global $wpdb;
		switch ( $kind ) {
			case 'allocation':
				$table   = Tables::name( 'territories' );
				$failure = 'Territory allocation responsibility could not be verified.';
				$sql     = $lock
					? $wpdb->prepare( 'SELECT 1 FROM %i WHERE allocation_group_id = %d LIMIT 1 FOR UPDATE', $table, $group_id )
					: $wpdb->prepare( 'SELECT 1 FROM %i WHERE allocation_group_id = %d LIMIT 1', $table, $group_id );
				break;
			case 'cycle':
				$table   = Tables::name( 'territory_allocation_cycles' );
				$failure = 'Territory allocation-cycle history could not be verified.';
				$sql     = $lock
					? $wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1 FOR UPDATE', $table, $group_id )
					: $wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1', $table, $group_id );
				break;
			case 'scope':
				$table   = Tables::name( 'overseer_groups' );
				$failure = 'Group access history could not be verified.';
				$sql     = $lock
					? $wpdb->prepare( 'SELECT id FROM %i WHERE group_id = %d AND revoked_at IS NULL LIMIT 1 FOR UPDATE', $table, $group_id )
					: $wpdb->prepare( 'SELECT id FROM %i WHERE group_id = %d AND revoked_at IS NULL LIMIT 1', $table, $group_id );
				break;
			default:
				$table   = Tables::name( $logical_table );
				$failure = 'Group ownership could not be verified.';
				$sql     = $lock
					? $wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1 FOR UPDATE', $table, $group_id )
					: $wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1', $table, $group_id );
		}
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared just above.
		$reference = $wpdb->get_var( $sql );
		if ( Db::has_error() ) {
			throw new \RuntimeException( $failure ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message.
		}
		return null !== $reference;
	}

	/**
	 * Prevent a responsibility group from becoming unavailable.
	 *
	 * The territory's allocation group is independent of its geometry/security
	 * owner, so the generic group_id ownership scan cannot see this reference.
	 * Callers already hold the live group row lock before this lookup, matching
	 * allocation writers' group-before-territory lock order.
	 *
	 * @param int $group_id Locked internal group identifier.
	 * @throws Domain_Error When a territory is currently allocated to the group.
	 * @throws \RuntimeException When responsibility cannot be checked safely.
	 */
	private static function assert_no_territory_allocation_responsibility( int $group_id ): void {
		global $wpdb;

		Db::clear_error();
		$reference = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE allocation_group_id = %d LIMIT 1 FOR UPDATE',
				Tables::name( 'territories' ),
				$group_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Territory allocation responsibility could not be verified.' );
		}
		if ( null !== $reference ) {
			throw new Domain_Error( 'Reassign this group\'s territories before deactivating or deleting it.', 409, 'group_not_empty' );
		}
	}

	/**
	 * Lock public invitations before the group lifecycle row is locked.
	 *
	 * @param int $group_id Internal group ID.
	 * @throws \RuntimeException When intake records cannot be locked.
	 */
	private static function lock_public_emergency_invitations( int $group_id ): void {
		global $wpdb;
		$invites = Tables::name( 'emergency_invites' );
		// Public workflows lock invite, then family/group, then session. Lifecycle
		// callers use the same order and lock the group immediately after this step.
		Db::clear_error();
		$wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE group_id = %d ORDER BY id FOR UPDATE', $invites, $group_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Emergency invitations could not be locked.' );
		}
	}

	/**
	 * Disable public invitations after both invitation and group rows are locked.
	 *
	 * @param int $group_id Internal group ID.
	 * @throws \RuntimeException When intake records cannot be revoked.
	 */
	private static function revoke_public_emergency_invitations( int $group_id ): void {
		global $wpdb;
		$now     = Input::now();
		$invites = Tables::name( 'emergency_invites' );
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET disabled = 1, revoked_at = %s, updated_at = %s WHERE group_id = %d AND disabled = 0',
					$invites,
					$now,
					$now,
					$group_id
				)
			),
			'Emergency invitations could not be revoked.'
		);
	}

	/**
	 * Delete emergency form sessions after the invitation and group locks.
	 *
	 * @param int $group_id Internal group ID.
	 * @throws \RuntimeException When sessions cannot be removed.
	 */
	private static function delete_public_emergency_sessions( int $group_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM %i WHERE purpose = 'emergency' AND group_id = %d",
					Tables::name( 'public_sessions' ),
					$group_id
				)
			),
			'Emergency form sessions could not be removed.'
		);
	}

	/**
	 * Return active overseers for a group.
	 *
	 * @param string $public_id Public group identifier.
	 *
	 * @return list<array<string,mixed>> Shaped overseer directory records.
	 */
	public static function overseers( string $public_id ): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_access' );
		Security::require_browser_session();
		$group     = self::by_public_id( $public_id, true );
		$table     = Tables::name( 'overseer_groups' );
		$users     = $wpdb->users;
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT og.user_id, og.assigned_by, og.assigned_at, u.user_login, u.display_name, u.user_email
				 FROM %i og INNER JOIN %i u ON u.ID = og.user_id
				 WHERE og.group_id = %d AND og.revoked_at IS NULL ORDER BY u.display_name',
				$table,
				$users,
				(int) $group['id']
			),
			ARRAY_A
		);
		$overseers = array_map(
			static fn( array $row ): array => array(
				'userId'     => (int) $row['user_id'],
				'login'      => $row['user_login'],
				'name'       => $row['display_name'],
				'email'      => $row['user_email'],
				'assignedBy' => null !== $row['assigned_by'] ? (int) $row['assigned_by'] : null,
				'assignedAt' => $row['assigned_at'],
			),
			is_array( $rows ) ? $rows : array()
		);
		Security::require_audit(
			'group.overseers_directory.view',
			'group',
			(string) $group['publicId'],
			(int) $group['id'],
			'success',
			array( 'count' => count( $overseers ) )
		);
		return $overseers;
	}

	/**
	 * Assign an eligible overseer to a group.
	 *
	 * @param string $public_id Public group identifier.
	 * @param int    $user_id   WordPress user ID.
	 */
	public static function assign_overseer( string $public_id, int $user_id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_access' );
		Security::require_browser_session();
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $public_id, $user_id ): void {
				$group = self::by_public_id( $public_id, true );
				if ( empty( $group['active'] ) ) {
					throw new Domain_Error( 'An inactive group cannot receive overseer assignments.', 409, 'group_inactive' );
				}
				$user = get_user_by( 'id', $user_id );
				if ( ! $user instanceof \WP_User || ! user_can( $user, 'clm_access_console' ) ) {
					throw new Domain_Error( 'The selected user is not an active Congregation Assistant overseer.', 400, 'invalid_overseer' );
				}
				Db::transaction(
					static function () use ( $wpdb, $public_id, $user_id, $group ): void {
						Db::assert_write(
							$wpdb->update(
								Tables::name( 'groups' ),
								array(
									'setup_placeholder' => 0,
									'updated_at'        => Input::now(),
								),
								array(
									'id'                => (int) $group['id'],
									'setup_placeholder' => 1,
								),
								array( '%d', '%s' ),
								array( '%d', '%d' )
							)
						);
						$result = $wpdb->query(
							$wpdb->prepare(
								'INSERT INTO %i (user_id, group_id, assigned_by, assigned_at, revoked_at, created_at) VALUES (%d, %d, %d, %s, NULL, %s) ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by), assigned_at = VALUES(assigned_at), revoked_at = NULL',
								Tables::name( 'overseer_groups' ),
								$user_id,
								(int) $group['id'],
								get_current_user_id(),
								Input::now(),
								Input::now()
							)
						);
						Db::assert_write( $result );
						Security::require_audit( 'group.overseer.assign', 'group', $public_id, (int) $group['id'], 'success', array( 'userId' => $user_id ) );
					}
				);
			}
		);
		\CLM\OverseerSuite\Sensitive_Access::consume_first_run_bootstrap( $user_id );
	}

	/**
	 * Revoke an overseer's active assignment to a group.
	 *
	 * @param string $public_id Public group identifier.
	 * @param int    $user_id   WordPress user ID.
	 */
	public static function revoke_overseer( string $public_id, int $user_id ): void {
		global $wpdb;
		Security::require_cap( 'clm_manage_access' );
		Security::require_browser_session();
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $public_id, $user_id ): void {
				$group = self::by_public_id( $public_id, true );
				Db::transaction(
					static function () use ( $wpdb, $public_id, $user_id, $group ): void {
						Db::assert_write(
							$wpdb->update(
								Tables::name( 'overseer_groups' ),
								array( 'revoked_at' => Input::now() ),
								array(
									'user_id'  => $user_id,
									'group_id' => (int) $group['id'],
								),
								array( '%s' ),
								array( '%d', '%d' )
							)
						);
						Security::require_audit( 'group.overseer.revoke', 'group', $public_id, (int) $group['id'], 'success', array( 'userId' => $user_id ) );
					}
				);
			}
		);
		\CLM\OverseerSuite\Mobile::revoke_user_devices( $user_id );
		\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
	}

	/**
	 * Find a group by its public identifier and enforce its read scope.
	 *
	 * @param string $public_id Public group identifier.
	 * @param bool   $manage    Whether the caller is using management authorization.
	 *
	 * @return array<string,mixed> Shaped group record.
	 * @throws Domain_Error When the group does not exist.
	 */
	public static function by_public_id( string $public_id, bool $manage = false ): array {
		global $wpdb;
		$public_id = Input::id( $public_id, 'group id' );
		$table     = Tables::name( 'groups' );
		$row       = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE public_id = %s AND deleted_at IS NULL AND merged_into_group_id IS NULL', $table, $public_id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Group not found.', 404, 'not_found' );
		}
		if ( ! $manage ) {
			Security::require_group( (int) $row['id'], 'clm_view_group_members' );
		}
		return self::shape( $row );
	}

	/**
	 * Lock and return one live group inside a caller-owned transaction.
	 *
	 * @param string $public_id Validated public group identifier.
	 * @return array<string,mixed> Raw database row.
	 * @throws Domain_Error When the group no longer exists.
	 * @throws \RuntimeException When the group cannot be locked.
	 */
	private static function locked_live_row( string $public_id ): array {
		return self::live_row( $public_id, true );
	}

	/**
	 * Return one live group, optionally locking it inside a managed transaction.
	 *
	 * Non-locking reads are used only while the provisioning mutex is held so
	 * lifecycle work can acquire public-intake locks before the group row.
	 *
	 * @param string $public_id Validated public group identifier.
	 * @param bool   $lock      Whether to lock the row for update.
	 * @return array<string,mixed> Raw database row.
	 * @throws Domain_Error When the group no longer exists.
	 * @throws \RuntimeException When the group cannot be read or locked.
	 */
	private static function live_row( string $public_id, bool $lock ): array {
		global $wpdb;
		$table = Tables::name( 'groups' );
		Db::clear_error();
		$row = $lock
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE public_id = %s AND deleted_at IS NULL AND merged_into_group_id IS NULL FOR UPDATE', $table, $public_id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE public_id = %s AND deleted_at IS NULL AND merged_into_group_id IS NULL', $table, $public_id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( $lock ? 'The group could not be locked.' : 'The group could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Group not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Lock a bounded group-owned collection used by the combine lock order.
	 *
	 * @param string $logical_table Internal table name.
	 * @param int    $group_id     Source group ID.
	 * @throws \RuntimeException When the collection cannot be locked within bounds.
	 */
	private static function lock_combine_rows( string $logical_table, int $group_id ): void {
		global $wpdb;
		$limit = self::COMBINE_ROW_LIMIT + 1;
		Db::clear_error();
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE',
				Tables::name( $logical_table ),
				$group_id,
				$limit
			)
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'The group combination exceeds its safe row limit.' );
		}
	}

	/**
	 * Lock and index the two group rows in canonical numeric order.
	 *
	 * @param int $source_id Source group ID.
	 * @param int $target_id Destination group ID.
	 * @return array<int,array<string,mixed>>
	 * @throws \RuntimeException When the group rows cannot be locked.
	 */
	private static function locked_combine_groups( int $source_id, int $target_id ): array {
		global $wpdb;
		$ids = array( $source_id, $target_id );
		sort( $ids, SORT_NUMERIC );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id IN (%d,%d) AND deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id FOR UPDATE',
				Tables::name( 'groups' ),
				$ids[0],
				$ids[1]
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The selected groups could not be locked.' );
		}
		$indexed = array();
		foreach ( $rows as $row ) {
			$indexed[ (int) $row['id'] ] = $row;
		}
		return $indexed;
	}

	/**
	 * Reject relationships that cannot be safely re-scoped synchronously.
	 *
	 * @param int $source_id Source group ID.
	 * @param int $target_id Destination group ID.
	 * @throws Domain_Error When a relationship cannot be migrated safely.
	 * @throws \RuntimeException When relationship absence cannot be proven.
	 */
	private static function assert_combine_supported( int $source_id, int $target_id ): void {
		global $wpdb;
		foreach ( array( 'private_media', 'privacy_requests' ) as $logical_table ) {
			Db::clear_error();
			$found = $wpdb->get_var(
				$wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1 FOR UPDATE', Tables::name( $logical_table ), $source_id )
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'Private group ownership could not be verified.' );
			}
			if ( null !== $found ) {
				throw new Domain_Error(
					'This group has private media or privacy-request records that require a dedicated rekey migration before it can be combined.',
					409,
					'group_combine_rekey_required'
				);
			}
		}

		Db::clear_error();
		$legacy_boundary = $wpdb->get_var(
			$wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1 FOR UPDATE', Tables::name( 'congregation_boundaries' ), $source_id )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Congregation boundary scope could not be verified.' );
		}
		if ( null !== $legacy_boundary ) {
			throw new Domain_Error( 'Repair the legacy congregation boundary before combining this group.', 409, 'group_combine_rekey_required' );
		}

		Db::clear_error();
		$number_conflict = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT s.id FROM %i s INNER JOIN %i t ON t.group_id = %d AND t.number = s.number WHERE s.group_id = %d LIMIT 1 FOR UPDATE',
				Tables::name( 'territories' ),
				Tables::name( 'territories' ),
				$target_id,
				$source_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Territory number conflicts could not be verified.' );
		}
		if ( null !== $number_conflict ) {
			throw new Domain_Error( 'The two groups use the same territory number. Renumber one territory before combining them.', 409, 'territory_number_conflict' );
		}

		Db::clear_error();
		$orphaned_map_card = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT c.territory_id FROM %i c LEFT JOIN %i t ON t.id = c.territory_id WHERE c.group_id = %d AND (t.id IS NULL OR t.group_id IS NULL OR t.group_id <> %d) LIMIT 1 FOR UPDATE',
				Tables::name( 'territory_map_cards' ),
				Tables::name( 'territories' ),
				$source_id,
				$source_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Territory map-card ownership could not be verified.' );
		}
		if ( null !== $orphaned_map_card ) {
			throw new Domain_Error( 'Repair the source group’s territory map-card ownership before combining it.', 409, 'group_combine_integrity_conflict' );
		}

		Db::clear_error();
		$external_leadership = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT g.id FROM %i g INNER JOIN %i p ON p.group_id = %d AND (g.primary_participant_id = p.id OR g.assistant_participant_id = p.id) WHERE g.id <> %d AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL LIMIT 1 FOR UPDATE',
				Tables::name( 'groups' ),
				Tables::name( 'participants' ),
				$source_id,
				$source_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Group leadership references could not be verified.' );
		}
		if ( null !== $external_leadership ) {
			throw new Domain_Error( 'A participant in the source group leads another group. Update that leadership assignment first.', 409, 'group_combine_leadership_conflict' );
		}
	}

	/**
	 * Move every supported group-owned collection and rewrap encrypted values.
	 *
	 * @param int      $source_id   Retiring group ID.
	 * @param int      $target_id   Destination group ID.
	 * @param string   $now         Transaction timestamp.
	 * @param string[] $moved_people Receives moved participant IDs.
	 * @phpstan-param list<string> $moved_people
	 * @param-out list<string> $moved_people
	 * @return array<string,int> Aggregate moved/deleted counts.
	 */
	private static function move_group_owned_records( int $source_id, int $target_id, string $now, array &$moved_people ): array {
		global $wpdb;
		$summary                        = array();
		$summary['participants']        = self::move_json_rows(
			'participants',
			'private_payload_encrypted',
			'private_payload_key_id',
			'participant.private',
			$source_id,
			$target_id,
			$moved_people
		);
		$summary['fieldServiceReports'] = self::move_json_rows( 'field_service_reports', 'private_payload_encrypted', 'private_payload_key_id', 'field_service.private', $source_id, $target_id );
		$summary['emergencyFamilies']   = self::move_json_rows( 'emergency_families', 'private_payload_encrypted', 'private_payload_key_id', 'emergency.family', $source_id, $target_id );
		$summary['emergencyRecords']    = self::move_json_rows( 'emergency_records', 'encrypted_payload', 'key_id', 'emergency_record', $source_id, $target_id );
		$summary['deletionRequests']    = self::move_json_rows( 'emergency_deletion_requests', 'encrypted_payload', 'key_id', 'emergency_deletion_request', $source_id, $target_id );

		$summary['publicSessions'] = self::count_group_rows( 'public_sessions', $source_id, true );
		Db::assert_write(
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', Tables::name( 'public_sessions' ), $source_id ) ),
			'Public sessions could not be revoked for the group combination.'
		);
		$summary['emergencyInvites'] = self::count_group_rows( 'emergency_invites', $source_id, false );
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET group_id = %d, disabled = 1, revoked_at = %s, updated_at = %s WHERE group_id = %d',
					Tables::name( 'emergency_invites' ),
					$target_id,
					$now,
					$now,
					$source_id
				)
			),
			'Emergency invitations could not be revoked for the group combination.'
		);

		$summary['territories'] = self::move_territories( $source_id, $target_id, $now );
		self::move_territory_allocation_responsibility( $source_id, $target_id, $now );
		$summary['territoryAssignments'] = self::move_plain_group_rows( 'territory_assignments', $source_id, $target_id, $now );
		$summary['allocationCycles']     = self::move_allocation_cycles( $source_id, $target_id, $now );
		$summary['serviceAssignments']   = self::move_service_schedule_assignments( $source_id, $target_id, $now );
		$summary['serviceRevisions']     = self::move_service_schedule_revisions( $source_id, $target_id );
		$meeting                         = Schedule::reassign_group_ownership_for_combine( $source_id, $target_id );
		$summary['meetingAssignments']   = $meeting['assignments'];
		$summary['meetingRevisions']     = $meeting['revisions'];
		$support                         = Support_Roster::reassign_group_ownership_for_combine( $source_id, $target_id );
		$summary['supportAssignments']   = $support['assignments'];
		$summary['supportRevisions']     = $support['revisions'];
		$summary['messageLog']           = self::move_plain_group_rows( 'message_log', $source_id, $target_id, $now );
		$summary['hallDuties']           = self::move_plain_group_rows( 'hall_duties', $source_id, $target_id, $now );
		$summary['notices']              = Announcements::move_group_audience( $source_id, $target_id, $now );
		Notice_Proposals::move_group_audience( $source_id, $target_id );
		// Meetings for field service keep their ids; their encrypted details are
		// bound to no group, so only the owner and the row version change.
		// Where groups take turns the old group's place goes to the one it joined,
		// counted before the dates that were given to the old group move.
		$turns                               = Field_Service_Meetings::combine_group_turns( $source_id, $target_id, $now );
		$summary['fieldServiceMeetings']     = $turns + self::move_versioned_group_rows( 'field_service_meeting_arrangements', $source_id, $target_id, $now );
		$summary['fieldServiceMeetingDates'] = self::move_versioned_group_rows( 'field_service_meeting_occurrences', $source_id, $target_id, $now );
		$summary['groupVisits']              = self::move_versioned_group_rows( 'service_overseer_group_visits', $source_id, $target_id, $now );
		// Shifts for the old group are for the one it joined; its people keep their bookings.
		$summary['publicWitnessingShifts'] = self::move_versioned_group_rows( 'public_witnessing_shifts', $source_id, $target_id, $now );
		// Talks that named the old group for hospitality name the one it joined.
		$summary['publicTalkHospitality'] = Public_Talks::reassign_hospitality_groups_for_combine( $source_id, $target_id );
		return $summary;
	}

	/**
	 * Move one JSON envelope column to a new group-bound AEAD context.
	 *
	 * @param string   $logical_table  Internal table name.
	 * @param string   $payload_column Encrypted payload column.
	 * @param string   $key_column     Envelope key-ID column.
	 * @param string   $purpose        AEAD purpose.
	 * @param int      $source_id      Source group ID.
	 * @param int      $target_id      Destination group ID.
	 * @param string[] &$moved_ids Optional moved record-ID collector.
	 * @phpstan-param list<string> $moved_ids
	 * @param-out list<string> $moved_ids
	 * @return int Moved row count.
	 * @throws \RuntimeException When a row cannot be locked, decrypted, or written.
	 */
	private static function move_json_rows(
		string $logical_table,
		string $payload_column,
		string $key_column,
		string $purpose,
		int $source_id,
		int $target_id,
		array &$moved_ids = array()
	): int {
		global $wpdb;
		$table = Tables::name( $logical_table );
		$limit = self::COMBINE_ROW_LIMIT + 1;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,%i FROM %i WHERE group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE',
				$payload_column,
				$table,
				$source_id,
				$limit
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'An encrypted group collection could not be locked within its safe limit.' );
		}
		foreach ( $rows as $row ) {
			$id   = Input::id( $row['id'] ?? '', 'stored record id' );
			$data = array( 'group_id' => $target_id );
			if ( is_string( $row[ $payload_column ] ?? null ) && '' !== $row[ $payload_column ] ) {
				$private                 = Security::decrypt_json( (string) $row[ $payload_column ], $purpose, $id, $source_id );
				$data[ $payload_column ] = Security::encrypt_json( $private, $purpose, $id, $target_id );
				$data[ $key_column ]     = Crypto::key_id();
			}
			Db::assert_write(
				$wpdb->update( $table, $data, array( 'id' => $id ) ),
				'An encrypted group record could not be re-scoped.'
			);
			$moved_ids[] = $id;
		}
		return count( $rows );
	}

	/**
	 * Move territory ciphertext and its saved map-card envelope together.
	 *
	 * @param int    $source_id Source group ID.
	 * @param int    $target_id Destination group ID.
	 * @param string $now       Transaction timestamp.
	 * @return int Moved territory count.
	 * @throws \RuntimeException When territory data cannot be rewrapped safely.
	 */
	private static function move_territories( int $source_id, int $target_id, string $now ): int {
		global $wpdb;
		$table = Tables::name( 'territories' );
		$limit = self::COMBINE_ROW_LIMIT + 1;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,geometry_encrypted,private_payload_encrypted FROM %i WHERE group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE',
				$table,
				$source_id,
				$limit
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Territories could not be locked within the group-combine limit.' );
		}
		foreach ( $rows as $row ) {
			$id   = Input::id( $row['id'] ?? '', 'territory id' );
			$data = array(
				'group_id'   => $target_id,
				'updated_at' => $now,
			);
			Territory_Map_Cards::rewrap_for_group_move( $id, $source_id, $target_id );
			if ( is_string( $row['geometry_encrypted'] ?? null ) && '' !== $row['geometry_encrypted'] ) {
				$geometry                   = Security::decrypt_json( (string) $row['geometry_encrypted'], 'territory.geometry', $id, $source_id );
				$data['geometry_encrypted'] = Security::encrypt_json( $geometry, 'territory.geometry', $id, $target_id );
				$data['key_id']             = Crypto::key_id();
			}
			if ( is_string( $row['private_payload_encrypted'] ?? null ) && '' !== $row['private_payload_encrypted'] ) {
				$private                           = Security::decrypt_json( (string) $row['private_payload_encrypted'], 'territory.private', $id, $source_id );
				$data['private_payload_encrypted'] = Security::encrypt_json( $private, 'territory.private', $id, $target_id );
				$data['key_id']                    = Crypto::key_id();
			}
			Db::assert_write( $wpdb->update( $table, $data, array( 'id' => $id ) ), 'A territory could not be re-scoped.' );
		}
		return count( $rows );
	}

	/**
	 * Move every territory for which the source is the responsible allocation group.
	 *
	 * @param int    $source_id Source group ID.
	 * @param int    $target_id Destination group ID.
	 * @param string $now       Transaction timestamp.
	 * @throws \RuntimeException When the complete bounded collection cannot be moved exactly.
	 */
	private static function move_territory_allocation_responsibility( int $source_id, int $target_id, string $now ): void {
		global $wpdb;
		$table = Tables::name( 'territories' );
		$limit = self::COMBINE_ROW_LIMIT + 1;
		Db::clear_error();
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE allocation_group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE',
				$table,
				$source_id,
				$limit
			)
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Territory allocation responsibility exceeds the group-combine limit.' );
		}
		$moved = Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET allocation_group_id = %d, updated_at = %s WHERE allocation_group_id = %d',
					$table,
					$target_id,
					$now,
					$source_id
				)
			),
			'Territory allocation responsibility could not be transferred.'
		);
		if ( count( $rows ) !== $moved ) {
			throw new \RuntimeException( 'Territory allocation responsibility changed during the group combination.' );
		}
	}

	/**
	 * Move an unencrypted group column while preserving all stable row IDs.
	 *
	 * @param string $logical_table Internal table name.
	 * @param int    $source_id     Source group ID.
	 * @param int    $target_id     Destination group ID.
	 * @param string $now           Transaction timestamp.
	 * @return int Moved row count.
	 */
	private static function move_plain_group_rows( string $logical_table, int $source_id, int $target_id, string $now ): int {
		global $wpdb;
		$table = Tables::name( $logical_table );
		$count = self::count_group_rows( $logical_table, $source_id, true );
		$data  = array( 'group_id' => $target_id );
		if ( in_array( $logical_table, array( 'territory_assignments', 'message_log', 'hall_duties' ), true ) ) {
			$data['updated_at'] = $now;
		}
		Db::assert_write( $wpdb->update( $table, $data, array( 'group_id' => $source_id ) ), 'A group-owned collection could not be re-scoped.' );
		return $count;
	}

	/**
	 * Move a group column on rows that carry an optimistic row version, so a
	 * screen that read a row before the move must reload it before saving.
	 *
	 * @param string $logical_table Internal table name with group_id, row_version and updated_at.
	 * @param int    $source_id     Source group ID.
	 * @param int    $target_id     Destination group ID.
	 * @param string $now           Transaction timestamp.
	 * @return int Moved row count.
	 */
	private static function move_versioned_group_rows( string $logical_table, int $source_id, int $target_id, string $now ): int {
		global $wpdb;
		$count = self::count_group_rows( $logical_table, $source_id, true );
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET group_id = %d, row_version = row_version + 1, updated_at = %s WHERE group_id = %d',
					Tables::name( $logical_table ),
					$target_id,
					$now,
					$source_id
				)
			),
			'A group-owned collection could not be re-scoped.'
		);
		return $count;
	}

	/**
	 * Move optimistic territory-cycle state and invalidate every stale client copy.
	 *
	 * @param int    $source_id Source group ID.
	 * @param int    $target_id Destination group ID.
	 * @param string $now       Transaction timestamp.
	 * @return int Moved cycle count.
	 * @throws \RuntimeException When a cycle cannot be locked, rewrapped, or versioned.
	 */
	private static function move_allocation_cycles( int $source_id, int $target_id, string $now ): int {
		global $wpdb;
		$table = Tables::name( 'territory_allocation_cycles' );
		$limit = self::COMBINE_ROW_LIMIT + 1;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,progress_payload_encrypted,row_version FROM %i WHERE group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE',
				$table,
				$source_id,
				$limit
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Territory allocation cycles could not be locked within the group-combine limit.' );
		}
		$actor = get_current_user_id();
		foreach ( $rows as $row ) {
			$id      = Input::id( $row['id'] ?? '', 'territory allocation cycle id' );
			$version = filter_var( $row['row_version'] ?? null, FILTER_VALIDATE_INT );
			if ( ! is_int( $version ) || $version < 1 || $version >= 4294967295 ) {
				throw new \RuntimeException( 'A territory allocation cycle can no longer be versioned safely.' );
			}
			$data = array(
				'group_id'    => $target_id,
				'row_version' => $version + 1,
				'updated_by'  => $actor > 0 ? $actor : null,
				'updated_at'  => $now,
			);
			if ( is_string( $row['progress_payload_encrypted'] ?? null ) && '' !== $row['progress_payload_encrypted'] ) {
				$progress                           = Security::decrypt_json( (string) $row['progress_payload_encrypted'], 'territory.allocation_cycle.progress', $id, $source_id );
				$data['progress_payload_encrypted'] = Security::encrypt_json( $progress, 'territory.allocation_cycle.progress', $id, $target_id );
				$data['key_id']                     = Crypto::key_id();
			}
			$updated = $wpdb->update(
				$table,
				$data,
				array(
					'id'          => $id,
					'row_version' => $version,
				)
			);
			if ( 1 !== Db::assert_write( $updated, 'A territory allocation cycle could not be re-scoped.' ) ) {
				throw new \RuntimeException( 'A territory allocation cycle changed during the group combination.' );
			}
		}
		return count( $rows );
	}

	/**
	 * Move live service assignments while incrementing their optimistic versions.
	 *
	 * @param int    $source_id Source group ID.
	 * @param int    $target_id Destination group ID.
	 * @param string $now       Transaction timestamp.
	 * @return int Moved assignment count.
	 * @throws \RuntimeException When assignments cannot be locked or versioned atomically.
	 */
	private static function move_service_schedule_assignments( int $source_id, int $target_id, string $now ): int {
		global $wpdb;
		$table = Tables::name( 'service_schedule_assignments' );
		$limit = self::COMBINE_ROW_LIMIT + 1;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,row_version FROM %i WHERE group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE',
				$table,
				$source_id,
				$limit
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Service assignments could not be locked within the group-combine limit.' );
		}
		foreach ( $rows as $row ) {
			Input::id( $row['id'] ?? '', 'service assignment id' );
			$version = filter_var( $row['row_version'] ?? null, FILTER_VALIDATE_INT );
			if ( ! is_int( $version ) || $version < 1 || $version >= 4294967295 ) {
				throw new \RuntimeException( 'A service assignment can no longer be versioned safely.' );
			}
		}
		$actor = get_current_user_id();
		if ( $actor < 1 ) {
			throw new \RuntimeException( 'The service assignment migration actor is unavailable.' );
		}
		$moved = Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET group_id = %d, row_version = row_version + 1, updated_by = %d, updated_at = %s WHERE group_id = %d',
					$table,
					$target_id,
					$actor,
					$now,
					$source_id
				)
			),
			'Service assignments could not be re-scoped.'
		);
		if ( count( $rows ) !== $moved ) {
			throw new \RuntimeException( 'Service assignments changed during the group combination.' );
		}
		return $moved;
	}

	/**
	 * Count and optionally lock a bounded group-owned collection.
	 *
	 * @param string $logical_table Internal table name.
	 * @param int    $group_id     Source group ID.
	 * @param bool   $lock         Whether to lock the selected rows.
	 * @return int Bounded row count.
	 * @throws \RuntimeException When the collection cannot be read within bounds.
	 */
	private static function count_group_rows( string $logical_table, int $group_id, bool $lock ): int {
		global $wpdb;
		$table = Tables::name( $logical_table );
		$limit = self::COMBINE_ROW_LIMIT + 1;
		Db::clear_error();
		$rows = $lock
			? $wpdb->get_col( $wpdb->prepare( 'SELECT group_id FROM %i WHERE group_id = %d LIMIT %d FOR UPDATE', $table, $group_id, $limit ) )
			: $wpdb->get_col( $wpdb->prepare( 'SELECT group_id FROM %i WHERE group_id = %d LIMIT %d', $table, $group_id, $limit ) );
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'A group-owned collection exceeds the combine limit.' );
		}
		return count( $rows );
	}

	/**
	 * Re-scope service-schedule checkpoints and recompute their authenticated state tokens.
	 *
	 * @param int $source_id Source group ID.
	 * @param int $target_id Destination group ID.
	 * @return int Moved revision-assignment count.
	 * @throws \RuntimeException When a revision cannot be migrated and re-authenticated.
	 */
	private static function move_service_schedule_revisions( int $source_id, int $target_id ): int {
		global $wpdb;
		$details = Tables::name( 'service_schedule_revision_assignments' );
		$headers = Tables::name( 'service_schedule_revisions' );
		$limit   = self::COMBINE_ROW_LIMIT + 1;
		Db::clear_error();
		$source_rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE group_id = %d ORDER BY BINARY id LIMIT %d FOR UPDATE',
				$details,
				$source_id,
				$limit
			)
		);
		if ( Db::has_error() || ! is_array( $source_rows ) || count( $source_rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Service-schedule version details exceed the global group-combine limit.' );
		}
		Db::clear_error();
		$revision_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT revision_id FROM %i WHERE group_id = %d ORDER BY BINARY revision_id LIMIT %d FOR UPDATE',
				$details,
				$source_id,
				$limit
			)
		);
		if ( Db::has_error() || ! is_array( $revision_ids ) || count( $revision_ids ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Service-schedule versions could not be locked within the combine limit.' );
		}
		$moved = 0;
		foreach ( $revision_ids as $raw_revision_id ) {
			$revision_id = Input::id( $raw_revision_id, 'service schedule revision id' );
			Db::clear_error();
			$header = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $headers, $revision_id ), ARRAY_A );
			if ( Db::has_error() || ! is_array( $header ) || 1 !== (int) ( $header['format_version'] ?? 0 ) ) {
				throw new \RuntimeException( 'A service-schedule version cannot be migrated safely.' );
			}
			$result = $wpdb->update(
				$details,
				array( 'group_id' => $target_id ),
				array(
					'revision_id' => $revision_id,
					'group_id'    => $source_id,
				)
			);
			$moved += Db::assert_write( $result, 'Service-schedule version details could not be re-scoped.' );
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE revision_id = %s ORDER BY kind,slot_key LIMIT %d FOR UPDATE', $details, $revision_id, $limit ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::COMBINE_ROW_LIMIT || count( $rows ) !== (int) $header['assignment_count'] ) {
				throw new \RuntimeException( 'A service-schedule version became incomplete during the group combination.' );
			}
			$slots = array_map(
				static fn( array $row ): array => array(
					'kind'            => (string) $row['kind'],
					'slot_key'        => (string) $row['slot_key'],
					'assignment_date' => (string) $row['assignment_date'],
					'group_id'        => (int) $row['group_id'],
					'participant_id'  => null === $row['participant_id'] ? null : (string) $row['participant_id'],
					'row_version'     => (int) $row['row_version'],
					'created_by'      => null === $row['assignment_created_by'] ? null : (int) $row['assignment_created_by'],
					'updated_by'      => null === $row['assignment_updated_by'] ? null : (int) $row['assignment_updated_by'],
					'created_at'      => (string) $row['assignment_created_at'],
					'updated_at'      => (string) $row['assignment_updated_at'],
				),
				$rows
			);
			usort( $slots, static fn( array $left, array $right ): int => strcmp( $left['kind'] . "\0" . $left['slot_key'], $right['kind'] . "\0" . $right['slot_key'] ) );
			$encoded = wp_json_encode(
				array(
					'structureHash' => (string) $header['structure_hash'],
					'assignments'   => $slots,
				),
				JSON_UNESCAPED_SLASHES
			);
			if ( false === $encoded ) {
				throw new \RuntimeException( 'A service-schedule version token could not be encoded.' );
			}
			Db::assert_write(
				$wpdb->update( $headers, array( 'state_token' => hash( 'sha256', $encoded ) ), array( 'id' => $revision_id ) ),
				'A service-schedule version token could not be updated.'
			);
		}
		if ( count( $source_rows ) !== $moved ) {
			throw new \RuntimeException( 'Service-schedule version details changed during the group combination.' );
		}
		return $moved;
	}

	/**
	 * Revoke source overseer access without implicitly granting destination access.
	 *
	 * @param int    $source_id Source group ID.
	 * @param string $now       Transaction timestamp.
	 * @return list<int> Affected WordPress user IDs.
	 * @throws \RuntimeException When source access cannot be revoked within bounds.
	 */
	private static function revoke_source_scopes( int $source_id, string $now ): array {
		global $wpdb;
		$table = Tables::name( 'overseer_groups' );
		$limit = self::SCOPE_CONTINUITY_USER_LIMIT + 1;
		Db::clear_error();
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT user_id FROM %i WHERE group_id = %d AND revoked_at IS NULL ORDER BY user_id LIMIT %d FOR UPDATE',
				$table,
				$source_id,
				$limit
			)
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::SCOPE_CONTINUITY_USER_LIMIT ) {
			throw new \RuntimeException( 'Source overseer access could not be revoked within its safe limit.' );
		}
		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', $rows ) ) ) );
		Db::assert_write(
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE group_id = %d AND revoked_at IS NULL', $table, $now, $source_id ) ),
			'Source overseer access could not be revoked.'
		);
		return $user_ids;
	}

	/**
	 * Revoke every participant and administrator mobile binding affected by a combine.
	 *
	 * Pairing rows are locked first and device rows second, each as one bounded
	 * collection spanning both identity types. Exact update counts make concurrent
	 * changes fail closed and avoid a pairing -> device -> pairing lock inversion.
	 *
	 * @param string[] $participant_ids Moved participant IDs.
	 * @param int[]    $user_ids        Affected WordPress user IDs.
	 * @param string   $now             Transaction timestamp.
	 * @phpstan-param list<string> $participant_ids
	 * @phpstan-param list<int> $user_ids
	 * @throws \RuntimeException When the complete bounded collections cannot be revoked exactly.
	 */
	private static function revoke_combine_mobile_bindings( array $participant_ids, array $user_ids, string $now ): void {
		global $wpdb;
		$participant_ids = array_values( array_unique( array_map( static fn( mixed $id ): string => Input::id( $id, 'participant id' ), $participant_ids ) ) );
		sort( $participant_ids, SORT_STRING );
		$normalized_users = array();
		foreach ( $user_ids as $user_id ) {
			$user_id = absint( $user_id );
			if ( $user_id < 1 ) {
				throw new \RuntimeException( 'An affected mobile account identifier is invalid.' );
			}
			$normalized_users[ $user_id ] = true;
		}
		$user_ids = array_map( 'intval', array_keys( $normalized_users ) );
		sort( $user_ids, SORT_NUMERIC );
		if ( count( $participant_ids ) + count( $user_ids ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Affected mobile identities exceed the group-combine limit.' );
		}
		if ( array() === $participant_ids && array() === $user_ids ) {
			return;
		}

		$grant_conditions  = array();
		$grant_values      = array();
		$device_conditions = array();
		$device_values     = array();
		if ( array() !== $participant_ids ) {
			$participant_placeholders = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
			$grant_conditions[]       = "participant_id IN ($participant_placeholders)";
			$device_conditions[]      = "participant_id IN ($participant_placeholders)";
			$grant_values             = array_merge( $grant_values, $participant_ids );
			$device_values            = array_merge( $device_values, $participant_ids );
		}
		if ( array() !== $user_ids ) {
			$user_placeholders   = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
			$grant_conditions[]  = "(wp_user_id IN ($user_placeholders) OR created_by IN ($user_placeholders))";
			$device_conditions[] = "wp_user_id IN ($user_placeholders)";
			$grant_values        = array_merge( $grant_values, $user_ids, $user_ids );
			$device_values       = array_merge( $device_values, $user_ids );
		}
		$grant_predicate  = '(' . implode( ' OR ', $grant_conditions ) . ')';
		$device_predicate = '(' . implode( ' OR ', $device_conditions ) . ')';
		$grant_table      = Tables::name( 'mobile_pairing_grants' );
		$device_table     = Tables::name( 'mobile_devices' );
		$limit            = self::COMBINE_ROW_LIMIT + 1;

		$grant_lock_args = array_merge( array( $grant_table ), $grant_values, array( $limit ) );
		Db::clear_error();
		$grant_rows = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain generated participant/user predicates.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Predicates contain only fixed columns and generated placeholders.
				"SELECT id FROM %i WHERE $grant_predicate AND consumed_at IS NULL AND revoked_at IS NULL ORDER BY BINARY id LIMIT %d FOR UPDATE",
				...$grant_lock_args
			)
		);
		if ( Db::has_error() || ! is_array( $grant_rows ) || count( $grant_rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Affected mobile pairings could not be locked within the group-combine limit.' );
		}

		$device_lock_args = array_merge( array( $device_table ), $device_values, array( $limit ) );
		Db::clear_error();
		$device_rows = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain generated participant/user predicates.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Predicates contain only fixed columns and generated placeholders.
				"SELECT id FROM %i WHERE $device_predicate AND revoked_at IS NULL ORDER BY BINARY id LIMIT %d FOR UPDATE",
				...$device_lock_args
			)
		);
		if ( Db::has_error() || ! is_array( $device_rows ) || count( $device_rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Affected mobile devices could not be locked within the group-combine limit.' );
		}

		$grant_update_args = array_merge( array( $grant_table, $now ), $grant_values );
		$revoked_grants    = Db::assert_write(
			$wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain generated participant/user predicates.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Predicates contain only fixed columns and generated placeholders.
					"UPDATE %i SET revoked_at = %s WHERE $grant_predicate AND consumed_at IS NULL AND revoked_at IS NULL",
					...$grant_update_args
				)
			),
			'Affected mobile pairings could not be revoked for the group combination.'
		);
		if ( count( $grant_rows ) !== $revoked_grants ) {
			throw new \RuntimeException( 'Affected mobile pairings changed during the group combination.' );
		}

		$device_update_args = array_merge( array( $device_table, $now, $now ), $device_values );
		$revoked_devices    = Db::assert_write(
			$wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain generated participant/user predicates.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Predicates contain only fixed columns and generated placeholders.
					"UPDATE %i SET revoked_at = %s, updated_at = %s WHERE $device_predicate AND revoked_at IS NULL",
					...$device_update_args
				)
			),
			'Affected mobile devices could not be revoked for the group combination.'
		);
		if ( count( $device_rows ) !== $revoked_devices ) {
			throw new \RuntimeException( 'Affected mobile devices changed during the group combination.' );
		}
	}

	/**
	 * Return linked WordPress accounts whose participant group changed.
	 *
	 * @param string[] $participant_ids Moved participant IDs.
	 * @return list<int> Linked WordPress user IDs.
	 * @throws \RuntimeException When account links cannot be locked within bounds.
	 */
	private static function linked_users_for_participants( array $participant_ids ): array {
		global $wpdb;
		if ( array() === $participant_ids ) {
			return array();
		}
		$participant_ids = array_values( array_unique( array_map( static fn( mixed $id ): string => Input::id( $id, 'participant id' ), $participant_ids ) ) );
		$placeholders    = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$args            = array_merge( array( Tables::name( 'user_links' ) ), $participant_ids );
		Db::clear_error();
		$rows = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated participant IN-list.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT wp_user_id FROM %i WHERE participant_id IN ($placeholders) ORDER BY wp_user_id FOR UPDATE",
				...$args
			)
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::COMBINE_ROW_LIMIT ) {
			throw new \RuntimeException( 'Participant account links could not be locked within the group-combine limit.' );
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $rows ) ) ) );
	}

	/**
	 * Report post-commit combine cleanup without changing the successful result.
	 *
	 * @param string     $stage Stage identifier for internal diagnostics.
	 * @param \Throwable $error Cleanup failure.
	 */
	private static function report_combine_cleanup_failure( string $stage, \Throwable $error ): void {
		try {
			do_action( 'clm_overseer_internal_error', $stage, get_class( $error ) );
		} catch ( \Throwable ) {
			// Error reporting itself must not turn a committed combine into a failure response.
			return;
		}
	}

	/**
	 * Compact visible positions and rename only labels proven to be generated defaults.
	 *
	 * @param string $now Transaction timestamp.
	 * @throws \RuntimeException When the visible collection cannot be compacted safely.
	 */
	private static function compact_visible_group_order( string $now ): void {
		global $wpdb;
		$table = Tables::name( 'groups' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id,label,display_order FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY display_order,id FOR UPDATE', $table ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::SCOPE_CONTINUITY_GROUP_LIMIT ) {
			throw new \RuntimeException( 'The visible group order could not be compacted safely.' );
		}
		foreach ( $rows as $index => $row ) {
			$position  = $index + 1;
			$old_order = (int) $row['display_order'];
			$old_label = (string) $row['label'];
			$new_label = in_array( $old_label, array( 'Group ' . $old_order, 'Group ' . (int) $row['id'] ), true )
				? 'Group ' . $position
				: $old_label;
			if ( $position === $old_order && $new_label === $old_label ) {
				continue;
			}
			Db::assert_write(
				$wpdb->update(
					$table,
					array(
						'label'         => $new_label,
						'display_order' => $position,
						'updated_at'    => $now,
					),
					array( 'id' => (int) $row['id'] )
				),
				'The visible group order could not be compacted.'
			);
		}
	}

	/**
	 * Shape a database group row for API output.
	 *
	 * @param array<string,mixed> $row Database row.
	 *
	 * @return array<string,mixed> Shaped group record.
	 */
	private static function shape( array $row ): array {
		return array(
			'id'                     => (int) $row['id'],
			'publicId'               => $row['public_id'],
			'label'                  => $row['label'],
			'overseerParticipantId'  => null === ( $row['primary_participant_id'] ?? null ) ? null : (string) $row['primary_participant_id'],
			'assistantParticipantId' => null === ( $row['assistant_participant_id'] ?? null ) ? null : (string) $row['assistant_participant_id'],
			'displayOrder'           => (int) $row['display_order'],
			'active'                 => (bool) $row['active'],
			'createdAt'              => $row['created_at'],
			'updatedAt'              => $row['updated_at'],
		);
	}

	/**
	 * Resolve and validate a group leadership participant.
	 *
	 * @param mixed  $value    Candidate participant identifier or an explicit empty value.
	 * @param int    $group_id Internal group identifier.
	 * @param string $role     Leadership role, used for validation labels and errors.
	 * @throws Domain_Error When the participant is not eligible for the role.
	 * @throws \LogicException When an unknown internal role is supplied.
	 * @throws \RuntimeException When the participant cannot be verified.
	 */
	private static function leadership_participant_id( mixed $value, int $group_id, string $role ): ?string {
		global $wpdb;
		if ( ! in_array( $role, array( 'overseer', 'assistant' ), true ) ) {
			throw new \LogicException( 'Unknown group leadership role.' );
		}
		if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
			return null;
		}
		$id = Input::id( $value, 'overseer' === $role ? 'overseerParticipantId' : 'assistantParticipantId' );
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,group_id,active,is_elder,is_ministerial_servant,leave_date FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
				Tables::name( 'participants' ),
				$id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Group leadership could not be verified.' );
		}
		$qualified = is_array( $row )
			&& $group_id === (int) $row['group_id']
			&& 1 === (int) $row['active']
			&& null === ( $row['leave_date'] ?? null )
			&& ( 1 === (int) $row['is_elder'] || 1 === (int) $row['is_ministerial_servant'] );
		if ( ! $qualified ) {
			throw new Domain_Error(
				'overseer' === $role
					? 'The group overseer must be an active elder or ministerial servant in this group.'
					: 'The group assistant must be an active elder or ministerial servant in this group.',
				409,
				'invalid_group_leadership'
			);
		}
		return $id;
	}
}
