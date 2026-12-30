<?php
/**
 * Draft congregation group membership planner.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Support_Digest_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Saves proposed group membership without changing live participant groups
 * until an explicit push.
 */
final class Group_Builder {
	private const ROSTER_LIMIT               = 5000;
	private const FAMILY_LIMIT               = 5000;
	private const GROUP_LIMIT                = 65535;
	private const EMERGENCY_DEPENDENCY_LIMIT = 5000;
	private const PURPOSE                    = 'group.builder.plan';
	private const DRAFT                      = 'draft';
	private const PAYLOAD_VERSION            = 3;

	/**
	 * Return the current draft or a live-seeded virtual plan.
	 *
	 * @return array<string,mixed>
	 * @throws Domain_Error When the caller lacks congregation-wide membership access.
	 * @throws \RuntimeException When the plan cannot be read safely.
	 */
	public static function get(): array {
		self::require_builder_access( false );
		$groups       = self::active_groups();
		$participants = self::participants( array_column( $groups, 'id' ) );
		$draft        = self::draft_row( false );
		$reconciled   = self::reconciled_draft( $groups, $participants, $draft );
		self::require_read_audit( $groups, $participants, $draft );
		return self::shape( $groups, $participants, $reconciled['assignments'], $reconciled['leadership'], $reconciled['retiredGroupIds'], $draft, $reconciled['conflicts'] );
	}

	/**
	 * Return one exact saved shared draft for a request-bound elders' PDF.
	 *
	 * The export layer calls this again while holding the access-provisioning
	 * mutex immediately before rendering. The expected version binds the download
	 * to the shared draft the browser reviewed; the shaped live revision lets that
	 * layer also reject an intervening topology, membership, or eligibility change.
	 * This read never creates, updates, or implicitly saves a draft.
	 *
	 * @param int $expected_version Exact positive saved-draft version.
	 * @return array<string,mixed> Reconciled, presentation-safe builder plan.
	 * @throws Domain_Error When the draft is absent, stale, or conflicted.
	 */
	public static function export_snapshot( int $expected_version ): array {
		self::require_builder_access( false );
		if ( $expected_version < 1 ) {
			throw new Domain_Error( 'Save the group builder draft before exporting it.', 409, 'group_builder_export_requires_saved_draft' );
		}

		$groups       = self::active_groups();
		$participants = self::participants( array_column( $groups, 'id' ) );
		$draft        = self::draft_row( false );
		if ( ! is_array( $draft ) ) {
			throw new Domain_Error( 'Save the group builder draft before exporting it.', 409, 'group_builder_export_requires_saved_draft' );
		}
		self::assert_expected_version( $draft, $expected_version );
		$reconciled = self::reconciled_draft( $groups, $participants, $draft );
		if ( array() !== $reconciled['conflicts'] ) {
			throw new Domain_Error( 'The saved group-builder draft conflicts with live membership or group changes. Reload, review, and save it again before exporting.', 409, 'group_builder_conflict' );
		}
		self::assert_retirement_plan( $groups, $reconciled['assignments'], $reconciled['retiredGroupIds'] );

		return self::shape(
			$groups,
			$participants,
			$reconciled['assignments'],
			$reconciled['leadership'],
			$reconciled['retiredGroupIds'],
			$draft,
			array()
		);
	}

	/**
	 * Persist proposed membership without changing live group_id rows.
	 *
	 * @param array<string,mixed> $input Validated request body.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the draft is stale or the request is invalid.
	 * @throws \RuntimeException When the draft cannot be persisted.
	 */
	public static function save( array $input ): array {
		self::require_builder_access( true );
		Input::assert_exact_keys( $input, array( 'assignments', 'leadership', 'retiredGroupIds', 'expectedVersion', 'expectedLiveRevision' ), 'builder' );
		$expected               = Input::integer( $input['expectedVersion'] ?? null, 0, 4294967295, 'expectedVersion' );
		$expected_live_revision = self::validated_live_revision( $input['expectedLiveRevision'] ?? null );
		$leadership_submitted   = array_key_exists( 'leadership', $input );
		$retirements_submitted  = array_key_exists( 'retiredGroupIds', $input );

		return Access::with_provisioning_lock(
			static function () use ( $input, $expected, $expected_live_revision, $leadership_submitted, $retirements_submitted ): array {
				Security::require_fresh_cap( 'clm_manage_group_members' );
				return Db::transaction(
					static function () use ( $input, $expected, $expected_live_revision, $leadership_submitted, $retirements_submitted ): array {
						$topology     = self::lock_group_topology();
						$groups       = $topology['active'];
						$participants = self::participants( array_column( $groups, 'id' ) );
						$draft        = self::draft_row( true );
						self::assert_expected_version( $draft, $expected );
						self::assert_live_revision( $groups, $participants, $expected_live_revision );
						$prior             = is_array( $draft ) ? self::decoded_plan( $draft ) : null;
						$reconciled        = is_array( $prior )
							? self::reconcile_plan( $prior, $groups, $participants )
							: array(
								'assignments'     => self::live_assignments( $participants ),
								'leadership'      => self::live_leadership( $groups ),
								'retiredGroupIds' => array(),
								'conflicts'       => array(),
							);
						$ignored_ids       = is_array( $prior ) ? array_fill_keys( array_keys( $prior['baseAssignments'] ), true ) : array();
						$assignments       = self::normalized_assignments( $input['assignments'] ?? null, $participants, $groups, false, $ignored_ids );
						$leadership        = $leadership_submitted
							? self::normalized_api_leadership( $input['leadership'] ?? null, $groups )
							: $reconciled['leadership'];
						$retired_group_ids = $retirements_submitted
							? self::normalized_retired_group_ids( $input['retiredGroupIds'] ?? null, $groups, $assignments )
							: $reconciled['retiredGroupIds'];
						self::assert_retirement_plan( $groups, $assignments, $retired_group_ids );
						if (
							self::has_leadership_conflict( $reconciled['conflicts'] )
							|| ( $leadership_submitted && ! self::same_leadership( $leadership, $reconciled['leadership'] ) )
							|| self::has_retirement_conflict( $reconciled['conflicts'], is_array( $prior ) ? $prior['retiredGroupIds'] : array() )
							|| ( $retirements_submitted && $retired_group_ids !== $reconciled['retiredGroupIds'] )
						) {
							Security::require_fresh_cap( 'clm_manage_access' );
						}
						$base               = self::live_assignments( $participants );
						$base_leadership    = self::live_leadership( $groups );
						$payload            = self::plan_payload( $groups, $base, $assignments, $base_leadership, $leadership, $retired_group_ids );
						$saved              = self::persist_draft( $draft, $payload );
						$leadership_changes = self::pending_leadership_changes( $groups, $leadership, $retired_group_ids );
						Security::require_audit(
							'group.builder.save',
							'group_builder_plan',
							$saved['public_id'],
							null,
							'success',
							array(
								'count'            => count( $participants ),
								'groups'           => array_column( $groups, 'id' ),
								'leadership_count' => count( $leadership_changes ),
								'retirement_count' => count( $retired_group_ids ),
							)
						);
						return self::shape( $groups, $participants, $assignments, $leadership, $retired_group_ids, $saved, array() );
					}
				);
			}
		);
	}

	/**
	 * Discard the stored draft. Live membership is unchanged.
	 *
	 * @param array<string,mixed> $input Validated request body.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the caller lacks congregation-wide membership access.
	 */
	public static function discard( array $input ): array {
		self::require_builder_access( true );
		Input::assert_exact_keys( $input, array( 'expectedVersion', 'confirm' ), 'builder discard' );
		if ( true !== Input::boolean( $input['confirm'] ?? null, 'confirm' ) ) {
			throw new Domain_Error( 'Confirm that the saved group-builder draft should be discarded.', 409, 'group_builder_confirmation_required' );
		}
		$expected = Input::integer( $input['expectedVersion'] ?? null, 0, 4294967295, 'expectedVersion' );
		return Access::with_provisioning_lock(
			static function () use ( $expected ): array {
				Security::require_fresh_cap( 'clm_manage_group_members' );
				return Db::transaction(
					static function () use ( $expected ): array {
						$topology     = self::lock_group_topology();
						$groups       = $topology['active'];
						$participants = self::participants( array_column( $groups, 'id' ) );
						$draft        = self::draft_row( true );
						self::assert_expected_version( $draft, $expected );
						if ( is_array( $draft ) ) {
							if ( self::discard_requires_access_manager( $draft ) ) {
								Security::require_fresh_cap( 'clm_manage_access' );
							}
							self::delete_draft( $draft );
							Security::require_audit(
								'group.builder.discard',
								'group_builder_plan',
								(string) $draft['public_id'],
								null,
								'success',
								array(
									'count'  => count( $participants ),
									'groups' => array_column( $groups, 'id' ),
								)
							);
						}
						$assignments = self::live_assignments( $participants );
						return self::shape( $groups, $participants, $assignments, self::live_leadership( $groups ), array(), null, array() );
					}
				);
			}
		);
	}

	/**
	 * Apply the draft to live participant current-group membership.
	 *
	 * Historical group-scoped rows keep their existing group_id.
	 *
	 * @param array<string,mixed> $input Validated request body.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the plan is incomplete, stale, or blocked.
	 * @throws \Throwable When transactional work fails before the push commits.
	 */
	public static function push( array $input ): array {
		self::require_builder_access( true );
		Input::assert_exact_keys( $input, array( 'expectedVersion', 'confirm', 'applyLeadership', 'applyRetirements' ), 'builder' );
		if ( true !== Input::boolean( $input['confirm'] ?? null, 'confirm' ) ) {
			throw new Domain_Error( 'Confirm the group-builder push before continuing.', 409, 'group_builder_confirmation_required' );
		}
		$expected              = Input::integer( $input['expectedVersion'] ?? null, 0, 4294967295, 'expectedVersion' );
		$apply_leadership      = array_key_exists( 'applyLeadership', $input )
			? Input::boolean( $input['applyLeadership'], 'applyLeadership' )
			: false;
		$apply_retirements     = array_key_exists( 'applyRetirements', $input )
			? Input::boolean( $input['applyRetirements'], 'applyRetirements' )
			: false;
		$affected_users        = array();
		$result                = array();
		$transaction_committed = false;

		try {
			Access::with_provisioning_lock(
				static function () use ( $expected, $apply_leadership, $apply_retirements, &$affected_users, &$result, &$transaction_committed ): void {
					Security::require_fresh_cap( 'clm_manage_group_members' );
					Support_Digest_Lock::with(
						static function () use ( $expected, $apply_leadership, $apply_retirements, &$affected_users, &$result, &$transaction_committed ): void {
							$result                = Db::transaction(
								static function () use ( $expected, $apply_leadership, $apply_retirements, &$affected_users ): array {
									$draft = self::draft_row( true );
									self::assert_expected_version( $draft, $expected );
									if ( ! is_array( $draft ) ) {
										throw new Domain_Error( 'Save the group builder draft before pushing changes.', 409, 'group_builder_conflict' );
									}
									$emergency    = self::lock_emergency_anchors();
									$topology     = self::lock_group_topology();
									$groups       = $topology['active'];
									$participants = self::lock_participants( array_column( $groups, 'id' ) );
									$reconciled   = self::reconcile_plan( self::decoded_plan( $draft ), $groups, $participants );
									if ( array() !== $reconciled['conflicts'] ) {
										throw new Domain_Error( 'The saved group-builder draft conflicts with live membership or group changes. Reload, review the highlighted conflicts, and save the draft again before pushing.', 409, 'group_builder_conflict' );
									}
									$assignments       = $reconciled['assignments'];
									$retired_group_ids = $reconciled['retiredGroupIds'];
									self::assert_push_complete( $participants, $assignments );
									self::assert_retirement_plan( $groups, $assignments, $retired_group_ids );
									$moved      = self::pending_moves( $participants, $assignments );
									$leadership = $reconciled['leadership'];
									self::assert_leadership_safe( $topology['all'], $moved, $assignments, $leadership, $retired_group_ids );
									$leadership_issues = self::leadership_issues( $groups, $participants, $assignments, $leadership, $retired_group_ids );
									if ( array() !== $leadership_issues ) {
										throw new Domain_Error( 'Resolve the group leadership issues in the saved draft before pushing changes.', 409, 'invalid_group_leadership' );
									}
									$leadership_changes = self::pending_leadership_changes( $groups, $leadership, $retired_group_ids );
									if ( array() !== $leadership_changes ) {
										if ( ! $apply_leadership ) {
											throw new Domain_Error( 'Confirm that the saved group leadership changes should be applied with this push.', 409, 'group_builder_leadership_confirmation_required' );
										}
										Security::require_fresh_cap( 'clm_manage_access' );
									}
									if ( array() !== $retired_group_ids ) {
										if ( ! $apply_retirements ) {
											throw new Domain_Error( 'Confirm that the saved group retirements should be applied with this push.', 409, 'group_builder_retirement_confirmation_required' );
										}
										Security::require_fresh_cap( 'clm_manage_access' );
									}
									self::assert_linked_user_scope_safe( $moved, $assignments );
									$household_moves = self::household_moves( $participants, $moved, $assignments, $groups, $emergency['families'] );
									self::migrate_households( $household_moves, $emergency['invites'] );
									self::apply_membership( $moved, $assignments );
									self::apply_leadership( $leadership_changes );
									$retiring_groups = self::groups_by_ids( $groups, $retired_group_ids );
									$affected_users  = Groups::retire_locked_from_builder( $retiring_groups );
									if ( array() !== $moved ) {
										Migration_State::confirm_participants( array_keys( $moved ) );
									}
									self::delete_draft( $draft );
									Security::require_audit(
										'group.builder.push',
										'group_builder_plan',
										(string) $draft['public_id'],
										null,
										'success',
										array(
											'count'  => count( $moved ),
											'groups' => array_column( $groups, 'id' ),
											'leadership_count' => count( $leadership_changes ),
											'retirement_count' => count( $retired_group_ids ),
										)
									);
									$fresh_groups = self::active_groups();
									$fresh        = self::participants( array_column( $fresh_groups, 'id' ) );
									return array(
										'moved'         => count( $moved ),
										'leadershipUpdated' => count( $leadership_changes ),
										'groupsRetired' => count( $retired_group_ids ),
										'plan'          => self::shape( $fresh_groups, $fresh, self::live_assignments( $fresh ), self::live_leadership( $fresh_groups ), array(), null, array() ),
									);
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
			self::report_post_commit_failure( 'group_builder_coordination_release', $error );
		}

		Groups::complete_builder_retirement_cleanup( $affected_users );
		return $result;
	}

	// phpcs:disable Squiz.Commenting.FunctionComment,Generic.Commenting.DocComment.MissingShort,Squiz.Commenting.FunctionCommentThrowTag.Missing -- Private helpers share the public method contracts above.

	/**
	 * @param bool $mutating Whether the caller writes.
	 */
	private static function require_builder_access( bool $mutating ): void {
		Security::require_all_active_groups( 'clm_manage_group_members' );
		if ( $mutating ) {
			Security::require_browser_session();
		}
	}

	private static function report_post_commit_failure( string $stage, \Throwable $error ): void {
		try {
			do_action( 'clm_overseer_internal_error', $stage, get_class( $error ) );
		} catch ( \Throwable ) {
			// Error reporting must not turn a committed builder push into a failure response.
			return;
		}
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private static function active_groups(): array {
		global $wpdb;
		$table = Tables::name( 'groups' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, public_id, label, primary_participant_id, assistant_participant_id, display_order, active, updated_at FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL AND active = 1 ORDER BY display_order,id LIMIT %d',
				$table,
				self::GROUP_LIMIT + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::GROUP_LIMIT ) {
			throw new \RuntimeException( 'Active groups could not be read for the group builder.' );
		}
		foreach ( $rows as $row ) {
			Security::require_group( (int) $row['id'], 'clm_manage_group_members' );
		}
		if ( array() === $rows ) {
			throw new Domain_Error( 'Create an active group before using the group builder.', 409, 'group_builder_conflict' );
		}
		return $rows;
	}

	/**
	 * Lock the complete non-retired group topology in canonical order.
	 *
	 * Leadership references on inactive groups remain authoritative, while only
	 * active groups are valid builder targets.
	 *
	 * @return array{active:list<array<string,mixed>>,all:list<array<string,mixed>>}
	 */
	private static function lock_group_topology(): array {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Group builder writes require a managed transaction.' );
		}
		$table = Tables::name( 'groups' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, public_id, label, primary_participant_id, assistant_participant_id, display_order, active, updated_at FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id LIMIT %d FOR UPDATE',
				$table,
				self::GROUP_LIMIT + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::GROUP_LIMIT ) {
			throw new \RuntimeException( 'The group topology could not be locked safely for the group builder.' );
		}
		$active = array();
		foreach ( $rows as $row ) {
			if ( 1 !== (int) $row['active'] ) {
				continue;
			}
			Security::lock_active_group_for_write( (int) $row['id'], 'clm_manage_group_members' );
			$active[] = $row;
		}
		if ( array() === $active ) {
			throw new Domain_Error( 'Create an active group before using the group builder.', 409, 'group_builder_conflict' );
		}
		usort(
			$active,
			static fn( array $left, array $right ): int => array( (int) $left['display_order'], (int) $left['id'] ) <=> array( (int) $right['display_order'], (int) $right['id'] )
		);
		return array(
			'active' => $active,
			'all'    => $rows,
		);
	}

	/**
	 * @param list<int> $group_ids
	 * @return list<array<string,mixed>>
	 */
	private static function participants( array $group_ids ): array {
		global $wpdb;
		if ( array() === $group_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$site_date    = current_datetime()->format( 'Y-m-d' );
		$args         = array_merge( array( Tables::name( 'participants' ) ), $group_ids, array( $site_date ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group-scope values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT id,group_id,first_name,last_name,gender,active,is_baptized,is_elder,is_ministerial_servant FROM %i WHERE group_id IN ($placeholders) AND (join_date IS NULL OR join_date <= %s) AND leave_date IS NULL ORDER BY last_name,first_name,id LIMIT %d",
				...array_merge( $args, array( self::ROSTER_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::ROSTER_LIMIT ) {
			throw new \RuntimeException( 'Group builder participants could not be read safely.' );
		}
		return $rows;
	}

	/**
	 * @param list<int> $group_ids
	 * @return list<array<string,mixed>>
	 */
	private static function lock_participants( array $group_ids ): array {
		global $wpdb;
		if ( array() === $group_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$site_date    = current_datetime()->format( 'Y-m-d' );
		$args         = array_merge( array( Tables::name( 'participants' ) ), $group_ids, array( $site_date ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group-scope values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT id,group_id,first_name,last_name,gender,active,is_baptized,is_elder,is_ministerial_servant,private_payload_encrypted,private_payload_key_id FROM %i WHERE group_id IN ($placeholders) AND (join_date IS NULL OR join_date <= %s) AND leave_date IS NULL ORDER BY BINARY id LIMIT %d FOR UPDATE",
				...array_merge( $args, array( self::ROSTER_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::ROSTER_LIMIT ) {
			throw new \RuntimeException( 'Group builder participants could not be locked safely.' );
		}
		return $rows;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function draft_row( bool $lock ): ?array {
		global $wpdb;
		$table = Tables::name( 'group_builder_plans' );
		Db::clear_error();
		$row = $lock
			? $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, public_id, status, payload_encrypted, key_id, version, updated_by, created_at, updated_at FROM %i WHERE status = %s LIMIT 1 FOR UPDATE',
					$table,
					self::DRAFT
				),
				ARRAY_A
			)
			: $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, public_id, status, payload_encrypted, key_id, version, updated_by, created_at, updated_at FROM %i WHERE status = %s LIMIT 1',
					$table,
					self::DRAFT
				),
				ARRAY_A
			);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The group builder draft could not be read.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Return a reconciled draft, or seed the planner from current membership.
	 *
	 * @param list<array<string,mixed>> $groups
	 * @param list<array<string,mixed>> $participants
	 * @param array<string,mixed>|null  $draft
	 * @return array{assignments:array<string,int|null>,leadership:list<array<string,mixed>>,retiredGroupIds:list<int>,conflicts:list<array<string,mixed>>}
	 */
	private static function reconciled_draft( array $groups, array $participants, ?array $draft ): array {
		if ( ! is_array( $draft ) ) {
			return array(
				'assignments'     => self::live_assignments( $participants ),
				'leadership'      => self::live_leadership( $groups ),
				'retiredGroupIds' => array(),
				'conflicts'       => array(),
			);
		}
		try {
			return self::reconcile_plan( self::decoded_plan( $draft ), $groups, $participants );
		} catch ( Domain_Error $error ) {
			if ( 'group_builder_conflict' !== $error->error_code() ) {
				throw $error;
			}
			return array(
				'assignments'     => self::live_assignments( $participants ),
				'leadership'      => self::live_leadership( $groups ),
				'retiredGroupIds' => array(),
				'conflicts'       => array(
					self::conflict( 'draft_unreadable', null, null, null, null, null, 'The saved group-builder draft is unreadable. Discard it and create a new draft.' ),
				),
			);
		}
	}

	/**
	 * @param list<array<string,mixed>> $participants
	 * @return array<string,int>
	 */
	private static function live_assignments( array $participants ): array {
		$assignments = array();
		foreach ( $participants as $row ) {
			$assignments[ (string) $row['id'] ] = (int) $row['group_id'];
		}
		return $assignments;
	}

	/**
	 * Return canonical active-group leadership.
	 *
	 * @param list<array<string,mixed>> $groups
	 * @return list<array{groupId:int,overseerParticipantId:?string,assistantParticipantId:?string}>
	 */
	private static function live_leadership( array $groups ): array {
		$leadership = array();
		foreach ( $groups as $group ) {
			$leadership[] = array(
				'groupId'                => (int) $group['id'],
				'overseerParticipantId'  => self::stored_leadership_id( $group['primary_participant_id'] ?? null ),
				'assistantParticipantId' => self::stored_leadership_id( $group['assistant_participant_id'] ?? null ),
			);
		}
		usort( $leadership, static fn( array $left, array $right ): int => $left['groupId'] <=> $right['groupId'] );
		return $leadership;
	}

	/**
	 * Decode and validate the versioned encrypted draft contract.
	 *
	 * @param array<string,mixed> $draft
	 * @return array{formatVersion:int,baseGroupIds:list<int>,baseAssignments:array<string,int>,assignments:array<string,int|null>,baseLeadership:?list<array<string,mixed>>,leadership:?list<array<string,mixed>>,retiredGroupIds:list<int>}
	 */
	private static function decoded_plan( array $draft ): array {
		try {
			$payload       = Security::decrypt_json( (string) $draft['payload_encrypted'], self::PURPOSE, (string) $draft['public_id'], null );
			$version       = Input::integer( $payload['formatVersion'] ?? null, 1, self::PAYLOAD_VERSION, 'formatVersion' );
			$expected_keys = match ( $version ) {
				1       => array( 'formatVersion', 'baseGroupIds', 'baseAssignments', 'assignments' ),
				2       => array( 'formatVersion', 'baseGroupIds', 'baseAssignments', 'assignments', 'baseLeadership', 'leadership' ),
				default => array( 'formatVersion', 'baseGroupIds', 'baseAssignments', 'assignments', 'baseLeadership', 'leadership', 'retiredGroupIds' ),
			};
			Input::assert_exact_keys( $payload, $expected_keys, 'saved group builder draft' );
			$groups  = self::stored_group_ids( $payload['baseGroupIds'] ?? null );
			$base    = self::stored_assignment_map( $payload['baseAssignments'] ?? null, false );
			$desired = self::stored_assignment_map( $payload['assignments'] ?? null, true );
			if ( array_keys( $base ) !== array_keys( $desired ) ) {
				throw new \RuntimeException( 'The saved group-builder participant sets differ.' );
			}
			$known_groups = array_fill_keys( $groups, true );
			foreach ( $base as $participant_id => $group_id ) {
				if ( ! isset( $known_groups[ $group_id ] ) ) {
					throw new \RuntimeException( 'The saved group-builder baseline references an unknown group.' );
				}
				$target = $desired[ $participant_id ];
				if ( is_int( $target ) && ! isset( $known_groups[ $target ] ) ) {
					throw new \RuntimeException( 'The saved group-builder proposal references an unknown group.' );
				}
			}
			$base_leadership = 1 === $version ? null : self::stored_leadership_list( $payload['baseLeadership'] ?? null, $groups );
			$leadership      = 1 === $version ? null : self::stored_leadership_list( $payload['leadership'] ?? null, $groups );
			$retired_groups  = 3 <= $version ? self::stored_retired_group_ids( $payload['retiredGroupIds'] ?? null, $groups ) : array();
			return array(
				'formatVersion'   => $version,
				'baseGroupIds'    => $groups,
				'baseAssignments' => $base,
				'assignments'     => $desired,
				'baseLeadership'  => $base_leadership,
				'leadership'      => $leadership,
				'retiredGroupIds' => $retired_groups,
			);
		} catch ( \Throwable $error ) {
			if ( $error instanceof Domain_Error && 'group_builder_conflict' === $error->error_code() ) {
				throw $error;
			}
			throw new Domain_Error( 'The saved group builder draft is unreadable. Discard it and create a new draft.', 409, 'group_builder_conflict' );
		}
	}

	/**
	 * @param mixed $raw
	 * @return list<int>
	 */
	private static function stored_group_ids( mixed $raw ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || array() === $raw || count( $raw ) > self::GROUP_LIMIT ) {
			throw new \RuntimeException( 'The saved group-builder topology is invalid.' );
		}
		$groups = array_map( static fn( mixed $id ): int => Input::integer( $id, 1, 65535, 'groupId' ), $raw );
		$copy   = $groups;
		sort( $copy, SORT_NUMERIC );
		if ( $copy !== $groups || count( array_unique( $groups ) ) !== count( $groups ) ) {
			throw new \RuntimeException( 'The saved group-builder topology is not canonical.' );
		}
		return $groups;
	}

	/**
	 * Validate the canonical retirement selection in encrypted storage.
	 *
	 * @param mixed     $raw       Stored retirement group IDs.
	 * @param list<int> $group_ids Stored active topology.
	 * @return list<int>
	 */
	private static function stored_retired_group_ids( mixed $raw, array $group_ids ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::GROUP_LIMIT ) {
			throw new \RuntimeException( 'The saved group-builder retirement plan is invalid.' );
		}
		$retired = array_map( static fn( mixed $id ): int => Input::integer( $id, 1, 65535, 'groupId' ), $raw );
		$copy    = $retired;
		sort( $copy, SORT_NUMERIC );
		if ( $copy !== $retired || count( array_unique( $retired ) ) !== count( $retired ) ) {
			throw new \RuntimeException( 'The saved group-builder retirement plan is not canonical.' );
		}
		$known = array_fill_keys( $group_ids, true );
		foreach ( $retired as $group_id ) {
			if ( ! isset( $known[ $group_id ] ) ) {
				throw new \RuntimeException( 'The saved group-builder retirement plan references an unknown group.' );
			}
		}
		if ( count( $retired ) >= count( $group_ids ) ) {
			throw new \RuntimeException( 'The saved group-builder retirement plan must keep an active group.' );
		}
		return $retired;
	}

	/**
	 * @param mixed $raw
	 * @return array<string,int|null>
	 */
	private static function stored_assignment_map( mixed $raw, bool $allow_null ): array {
		if ( ! is_array( $raw ) || ( array() !== $raw && array_is_list( $raw ) ) || count( $raw ) > self::ROSTER_LIMIT ) {
			throw new \RuntimeException( 'The saved group-builder assignments are invalid.' );
		}
		$out = array();
		foreach ( $raw as $participant_id => $group_id ) {
			$id = Input::id( (string) $participant_id, 'participant id' );
			if ( null === $group_id ) {
				if ( ! $allow_null ) {
					throw new \RuntimeException( 'The saved group-builder baseline is incomplete.' );
				}
				$out[ $id ] = null;
				continue;
			}
			$out[ $id ] = Input::integer( $group_id, 1, 65535, 'groupId' );
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Validate one canonical leadership list from encrypted storage.
	 *
	 * @param mixed     $raw
	 * @param list<int> $group_ids
	 * @return list<array{groupId:int,overseerParticipantId:?string,assistantParticipantId:?string}>
	 */
	private static function stored_leadership_list( mixed $raw, array $group_ids ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) !== count( $group_ids ) ) {
			throw new \RuntimeException( 'The saved group-builder leadership is invalid.' );
		}
		$out = array();
		foreach ( $raw as $index => $entry ) {
			if ( ! is_array( $entry ) ) {
				throw new \RuntimeException( 'The saved group-builder leadership entry is invalid.' );
			}
			Input::assert_exact_keys( $entry, array( 'groupId', 'overseerParticipantId', 'assistantParticipantId' ), 'saved group builder leadership' );
			if ( array() !== array_diff( array( 'groupId', 'overseerParticipantId', 'assistantParticipantId' ), array_keys( $entry ) ) ) {
				throw new \RuntimeException( 'The saved group-builder leadership entry is incomplete.' );
			}
			$group_id = Input::integer( $entry['groupId'] ?? null, 1, 65535, 'groupId' );
			if ( $group_id !== $group_ids[ $index ] ) {
				throw new \RuntimeException( 'The saved group-builder leadership is not canonical.' );
			}
			$out[] = array(
				'groupId'                => $group_id,
				'overseerParticipantId'  => self::validated_leadership_id( $entry['overseerParticipantId'] ?? null, 'overseerParticipantId' ),
				'assistantParticipantId' => self::validated_leadership_id( $entry['assistantParticipantId'] ?? null, 'assistantParticipantId' ),
			);
		}
		return $out;
	}

	/**
	 * Validate the REST leadership object and return its canonical stored form.
	 *
	 * @param mixed                     $raw
	 * @param list<array<string,mixed>> $groups
	 * @return list<array{groupId:int,overseerParticipantId:?string,assistantParticipantId:?string}>
	 */
	private static function normalized_api_leadership( mixed $raw, array $groups ): array {
		if ( ! is_array( $raw ) || array_is_list( $raw ) || count( $raw ) !== count( $groups ) ) {
			throw new Domain_Error( 'leadership must be a JSON object containing every active group.', 400, 'invalid_request' );
		}
		$expected = array_map( 'intval', array_column( $groups, 'id' ) );
		sort( $expected, SORT_NUMERIC );
		$out = array();
		foreach ( $raw as $raw_group_id => $entry ) {
			$group_id = Input::integer( $raw_group_id, 1, 65535, 'groupId' );
			if ( ! is_array( $entry ) ) {
				throw new Domain_Error( 'Each leadership entry must be a JSON object.', 400, 'invalid_request' );
			}
			Input::assert_exact_keys( $entry, array( 'overseerParticipantId', 'assistantParticipantId' ), 'builder leadership' );
			if ( array() !== array_diff( array( 'overseerParticipantId', 'assistantParticipantId' ), array_keys( $entry ) ) ) {
				throw new Domain_Error( 'Each leadership entry must include nullable overseerParticipantId and assistantParticipantId fields.', 400, 'invalid_request' );
			}
			$out[] = array(
				'groupId'                => $group_id,
				'overseerParticipantId'  => self::validated_leadership_id( $entry['overseerParticipantId'] ?? null, 'overseerParticipantId' ),
				'assistantParticipantId' => self::validated_leadership_id( $entry['assistantParticipantId'] ?? null, 'assistantParticipantId' ),
			);
		}
		usort( $out, static fn( array $left, array $right ): int => $left['groupId'] <=> $right['groupId'] );
		if ( array_column( $out, 'groupId' ) !== $expected ) {
			throw new Domain_Error( 'leadership must contain every active group exactly once.', 400, 'invalid_request' );
		}
		return $out;
	}

	/** Validate a nullable group-leadership identifier. */
	private static function validated_leadership_id( mixed $value, string $field ): ?string {
		return null === $value ? null : Input::id( $value, $field );
	}

	/** Canonicalize a nullable leadership identifier read from storage. */
	private static function stored_leadership_id( mixed $value ): ?string {
		return null === $value || '' === (string) $value ? null : (string) $value;
	}

	/**
	 * @param list<array<string,mixed>> $left
	 * @param list<array<string,mixed>> $right
	 */
	private static function same_leadership( array $left, array $right ): bool {
		return $left === $right;
	}

	/**
	 * Whether discarding a shared draft would clear an access-managed proposal.
	 *
	 * An unreadable draft is treated as privileged because its leadership and
	 * retirement content cannot be proven absent. Access managers retain the
	 * explicit recovery path for discarding that corrupt encrypted record.
	 *
	 * @param array<string,mixed> $draft Locked saved draft row.
	 */
	private static function discard_requires_access_manager( array $draft ): bool {
		try {
			$plan = self::decoded_plan( $draft );
		} catch ( \Throwable ) {
			return true;
		}
		if ( array() !== $plan['retiredGroupIds'] ) {
			return true;
		}
		return is_array( $plan['baseLeadership'] )
			&& is_array( $plan['leadership'] )
			&& ! self::same_leadership( $plan['baseLeadership'], $plan['leadership'] );
	}

	/**
	 * A leadership conflict can only be resolved by an access manager, even when
	 * the editor preserves the older staged choice verbatim while rebasing it.
	 *
	 * @param list<array<string,mixed>> $conflicts
	 */
	private static function has_leadership_conflict( array $conflicts ): bool {
		foreach ( $conflicts as $conflict ) {
			if ( 'leadership_changed' === ( $conflict['type'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A retirement removed outside this draft can only be rebased by an access
	 * manager because doing so changes the staged lifecycle selection.
	 *
	 * @param list<array<string,mixed>> $conflicts
	 * @param list<int>                 $retired_group_ids
	 */
	private static function has_retirement_conflict( array $conflicts, array $retired_group_ids ): bool {
		$retired = array_fill_keys( $retired_group_ids, true );
		foreach ( $conflicts as $conflict ) {
			if ( 'group_removed' === ( $conflict['type'] ?? null ) && isset( $retired[ (int) ( $conflict['groupId'] ?? 0 ) ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Three-way merge a saved baseline, proposed plan, and current membership.
	 *
	 * New participants safely retain their current group. Participants removed
	 * since the save disappear from the working set. A live-only change is kept,
	 * a matching live/draft change is accepted, and divergent edits conflict.
	 *
	 * @param array{formatVersion:int,baseGroupIds:list<int>,baseAssignments:array<string,int>,assignments:array<string,int|null>,baseLeadership:?list<array<string,mixed>>,leadership:?list<array<string,mixed>>,retiredGroupIds:list<int>} $plan
	 * @param list<array<string,mixed>> $groups
	 * @param list<array<string,mixed>> $participants
	 * @return array{assignments:array<string,int|null>,leadership:list<array<string,mixed>>,retiredGroupIds:list<int>,conflicts:list<array<string,mixed>>}
	 */
	private static function reconcile_plan( array $plan, array $groups, array $participants ): array {
		$current_groups = array_map( 'intval', array_column( $groups, 'id' ) );
		sort( $current_groups, SORT_NUMERIC );
		$active      = array_fill_keys( $current_groups, true );
		$assignments = self::live_assignments( $participants );
		$conflicts   = array();
		$removed     = array_values( array_diff( $plan['baseGroupIds'], $current_groups ) );
		$added       = array_values( array_diff( $current_groups, $plan['baseGroupIds'] ) );
		foreach ( $removed as $group_id ) {
			$conflicts[] = self::conflict( 'group_removed', null, $group_id, null, null, $group_id, 'A group in the saved draft is no longer active. Save the draft again to rebase it.' );
		}
		foreach ( $added as $group_id ) {
			$conflicts[] = self::conflict( 'group_added', null, null, $group_id, null, $group_id, 'A new active group was added after this draft was saved. Save the draft again to include it.' );
		}

		$current_ids = array();
		foreach ( $participants as $row ) {
			$id                 = (string) $row['id'];
			$live               = (int) $row['group_id'];
			$current_ids[ $id ] = true;
			if ( ! array_key_exists( $id, $plan['baseAssignments'] ) ) {
				$assignments[ $id ] = $live;
				continue;
			}
			$base     = $plan['baseAssignments'][ $id ];
			$proposed = $plan['assignments'][ $id ];
			if ( is_int( $proposed ) && ! isset( $active[ $proposed ] ) ) {
				$assignments[ $id ] = $proposed;
				$conflicts[]        = self::conflict( 'target_inactive', $id, $base, $live, $proposed, $proposed, 'The proposed target group is no longer active. Choose another active group and save again.' );
				continue;
			}
			if ( $live === $base ) {
				$assignments[ $id ] = $proposed;
				continue;
			}
			if ( $proposed === $base || $proposed === $live ) {
				$assignments[ $id ] = $live;
				continue;
			}
			$assignments[ $id ] = $proposed;
			$conflicts[]        = self::conflict( 'participant_changed', $id, $base, $live, $proposed, null, 'Live membership and the saved proposal changed this participant differently. Choose the intended group and save again.' );
		}
		foreach ( $plan['baseAssignments'] as $id => $base ) {
			if ( isset( $current_ids[ $id ] ) ) {
				continue;
			}
			$proposed = $plan['assignments'][ $id ];
			if ( $proposed !== $base ) {
				$conflicts[] = self::conflict( 'participant_removed', $id, $base, null, $proposed, null, 'A participant with a proposed move is no longer in an active group. Reload and save the draft again to remove or replace that proposal.' );
			}
		}
		$leadership = self::reconcile_leadership( $plan, $groups, $conflicts );
		$retired    = array_values( array_intersect( $plan['retiredGroupIds'], $current_groups ) );
		sort( $retired, SORT_NUMERIC );
		ksort( $assignments, SORT_STRING );
		return array(
			'assignments'     => $assignments,
			'leadership'      => $leadership,
			'retiredGroupIds' => $retired,
			'conflicts'       => $conflicts,
		);
	}

	/**
	 * Three-way merge leadership independently for each active group role.
	 *
	 * @param array<string,mixed>        $plan
	 * @param list<array<string,mixed>>  $groups
	 * @param list<array<string,mixed>> &$conflicts
	 * @return list<array<string,mixed>>
	 */
	private static function reconcile_leadership( array $plan, array $groups, array &$conflicts ): array {
		$live = self::live_leadership( $groups );
		if ( ! is_array( $plan['baseLeadership'] ?? null ) || ! is_array( $plan['leadership'] ?? null ) ) {
			return $live;
		}
		$base_by_group     = self::leadership_by_group( $plan['baseLeadership'] );
		$proposed_by_group = self::leadership_by_group( $plan['leadership'] );
		$out               = array();
		foreach ( $live as $live_entry ) {
			$group_id = (int) $live_entry['groupId'];
			if ( ! isset( $base_by_group[ $group_id ], $proposed_by_group[ $group_id ] ) ) {
				$out[] = $live_entry;
				continue;
			}
			$entry = array( 'groupId' => $group_id );
			foreach ( array(
				'overseerParticipantId'  => 'overseer',
				'assistantParticipantId' => 'assistant',
			) as $field => $role ) {
				$base_value     = $base_by_group[ $group_id ][ $field ];
				$live_value     = $live_entry[ $field ];
				$proposed_value = $proposed_by_group[ $group_id ][ $field ];
				if ( $live_value === $base_value ) {
					$entry[ $field ] = $proposed_value;
					continue;
				}
				if ( $proposed_value === $base_value || $proposed_value === $live_value ) {
					$entry[ $field ] = $live_value;
					continue;
				}
				$entry[ $field ] = $proposed_value;
				$conflicts[]     = array(
					'type'                  => 'leadership_changed',
					'groupId'               => $group_id,
					'role'                  => $role,
					'baseParticipantId'     => $base_value,
					'liveParticipantId'     => $live_value,
					'proposedParticipantId' => $proposed_value,
					'message'               => 'Live leadership and the saved proposal changed this role differently. Choose the intended participant and save again.',
				);
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * @param list<array<string,mixed>> $leadership
	 * @return array<int,array<string,mixed>>
	 */
	private static function leadership_by_group( array $leadership ): array {
		$out = array();
		foreach ( $leadership as $entry ) {
			$out[ (int) $entry['groupId'] ] = $entry;
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private static function conflict( string $type, ?string $participant_id, ?int $base_group, ?int $live_group, ?int $proposed_group, ?int $group_id, string $message ): array {
		return array(
			'type'            => $type,
			'participantId'   => $participant_id,
			'baseGroupId'     => $base_group,
			'liveGroupId'     => $live_group,
			'proposedGroupId' => $proposed_group,
			'groupId'         => $group_id,
			'message'         => $message,
		);
	}

	/**
	 * @param list<array<string,mixed>> $groups
	 * @param array<string,int>         $base
	 * @param array<string,int|null>    $assignments
	 * @param list<array<string,mixed>> $base_leadership
	 * @param list<array<string,mixed>> $leadership
	 * @param list<int>                 $retired_group_ids
	 * @return array<string,mixed>
	 */
	private static function plan_payload( array $groups, array $base, array $assignments, array $base_leadership, array $leadership, array $retired_group_ids ): array {
		$group_ids = array_map( 'intval', array_column( $groups, 'id' ) );
		sort( $group_ids, SORT_NUMERIC );
		ksort( $base, SORT_STRING );
		ksort( $assignments, SORT_STRING );
		sort( $retired_group_ids, SORT_NUMERIC );
		return array(
			'formatVersion'   => self::PAYLOAD_VERSION,
			'baseGroupIds'    => $group_ids,
			'baseAssignments' => $base,
			'assignments'     => $assignments,
			'baseLeadership'  => $base_leadership,
			'leadership'      => $leadership,
			'retiredGroupIds' => $retired_group_ids,
		);
	}

	/**
	 * @param mixed                     $raw
	 * @param list<array<string,mixed>> $participants
	 * @param list<array<string,mixed>> $groups
	 * @param bool                      $require_complete Whether every current participant must have a target.
	 * @param array<string,true>        $ignored_ids      Former draft participants that may now be absent.
	 * @return array<string,int|null>
	 */
	private static function normalized_assignments( mixed $raw, array $participants, array $groups, bool $require_complete, array $ignored_ids = array() ): array {
		if ( ! is_array( $raw ) || ( array() !== $raw && array_is_list( $raw ) ) || count( $raw ) > self::ROSTER_LIMIT ) {
			throw new Domain_Error( 'assignments must be a JSON object.', 400, 'invalid_request' );
		}
		$active = array();
		foreach ( $groups as $group ) {
			$active[ (int) $group['id'] ] = true;
		}
		$known = array();
		foreach ( $participants as $row ) {
			$known[ (string) $row['id'] ] = true;
		}
		$assignments = self::live_assignments( $participants );
		foreach ( $raw as $participant_id => $group_id ) {
			$id = Input::id( (string) $participant_id, 'participant id' );
			if ( ! isset( $known[ $id ] ) ) {
				if ( isset( $ignored_ids[ $id ] ) ) {
					continue;
				}
				throw new Domain_Error( 'The group builder includes a participant who is not in an active group.', 409, 'group_builder_conflict' );
			}
			if ( null === $group_id ) {
				$assignments[ $id ] = null;
				continue;
			}
			$target = Input::integer( $group_id, 1, 65535, 'groupId' );
			if ( ! isset( $active[ $target ] ) ) {
				throw new Domain_Error( 'The group builder can only place people in active groups.', 409, 'group_inactive' );
			}
			$assignments[ $id ] = $target;
		}
		if ( $require_complete ) {
			self::assert_push_complete( $participants, $assignments );
		}
		ksort( $assignments, SORT_STRING );
		return $assignments;
	}

	/**
	 * Validate a retirement selection submitted by the browser.
	 *
	 * @param mixed                     $raw         Submitted group IDs.
	 * @param list<array<string,mixed>> $groups      Active groups.
	 * @param array<string,int|null>    $assignments Proposed participant groups.
	 * @return list<int>
	 */
	private static function normalized_retired_group_ids( mixed $raw, array $groups, array $assignments ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::GROUP_LIMIT ) {
			throw new Domain_Error( 'retiredGroupIds must be a JSON array.', 400, 'invalid_request' );
		}
		$active  = array_fill_keys( array_map( 'intval', array_column( $groups, 'id' ) ), true );
		$retired = array_map( static fn( mixed $id ): int => Input::integer( $id, 1, 65535, 'groupId' ), $raw );
		$copy    = $retired;
		sort( $copy, SORT_NUMERIC );
		if ( $copy !== $retired || count( array_unique( $retired ) ) !== count( $retired ) ) {
			throw new Domain_Error( 'retiredGroupIds must contain unique active group IDs in ascending order.', 400, 'invalid_request' );
		}
		foreach ( $retired as $group_id ) {
			if ( ! isset( $active[ $group_id ] ) ) {
				throw new Domain_Error( 'Only active groups can be retired in the group builder.', 409, 'group_inactive' );
			}
		}
		self::assert_retirement_plan( $groups, $assignments, $retired );
		return $retired;
	}

	/**
	 * Require every retiring group to be empty in the proposal and preserve one
	 * active group. A second locked participant check runs during deactivation so
	 * future joiners excluded from the visible builder cannot be stranded.
	 *
	 * @param list<array<string,mixed>> $groups
	 * @param array<string,int|null>    $assignments
	 * @param list<int>                 $retired_group_ids
	 */
	private static function assert_retirement_plan( array $groups, array $assignments, array $retired_group_ids ): void {
		if ( array() === $retired_group_ids ) {
			return;
		}
		$active_ids = array_map( 'intval', array_column( $groups, 'id' ) );
		$retired    = array_fill_keys( $retired_group_ids, true );
		if ( count( $retired ) >= count( $active_ids ) ) {
			throw new Domain_Error( 'At least one active group must remain after this push.', 409, 'group_builder_last_group' );
		}
		foreach ( $retired_group_ids as $group_id ) {
			if ( ! in_array( $group_id, $active_ids, true ) ) {
				throw new Domain_Error( 'A group selected for retirement is no longer active.', 409, 'group_builder_conflict' );
			}
		}
		foreach ( $assignments as $group_id ) {
			if ( is_int( $group_id ) && isset( $retired[ $group_id ] ) ) {
				throw new Domain_Error( 'Move every planned participant out of a group before retiring it.', 409, 'group_builder_retirement_not_empty' );
			}
		}
	}

	/**
	 * Resolve canonical locked rows for the selected retirement IDs.
	 *
	 * @param list<array<string,mixed>> $groups
	 * @param list<int>                 $group_ids
	 * @return list<array<string,mixed>>
	 */
	private static function groups_by_ids( array $groups, array $group_ids ): array {
		$wanted = array_fill_keys( $group_ids, true );
		$out    = array();
		foreach ( $groups as $group ) {
			if ( isset( $wanted[ (int) $group['id'] ] ) ) {
				$out[] = $group;
			}
		}
		if ( count( $out ) !== count( $group_ids ) ) {
			throw new Domain_Error( 'A group selected for retirement changed before the push.', 409, 'group_builder_conflict' );
		}
		return $out;
	}

	/**
	 * @param list<array<string,mixed>> $participants
	 * @param array<string,int|null>    $assignments
	 */
	private static function assert_push_complete( array $participants, array $assignments ): void {
		foreach ( $participants as $row ) {
			$id = (string) $row['id'];
			if ( ! isset( $assignments[ $id ] ) || ! is_int( $assignments[ $id ] ) || $assignments[ $id ] <= 0 ) {
				throw new Domain_Error( 'Place every participant in an active group before pushing changes.', 409, 'group_builder_unassigned' );
			}
		}
	}

	/**
	 * @param array<string,mixed>|null $draft
	 */
	private static function assert_expected_version( ?array $draft, int $expected ): void {
		$current = is_array( $draft ) ? (int) $draft['version'] : 0;
		if ( $current !== $expected ) {
			throw new Domain_Error( 'The group builder draft changed. Reload and try again.', 409, 'group_builder_conflict' );
		}
	}

	/** Validate one client-supplied current-membership precondition. */
	private static function validated_live_revision( mixed $raw ): string {
		$revision = Input::text( $raw, 64, 'expectedLiveRevision', true );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $revision ) ) {
			throw new Domain_Error( 'expectedLiveRevision must be a SHA-256 revision.', 400, 'invalid_request' );
		}
		return $revision;
	}

	/**
	 * Refuse to reinterpret a stale browser's placements against a newer live
	 * membership baseline. Draft versioning alone cannot detect participant moves
	 * performed outside the builder.
	 *
	 * @param list<array<string,mixed>> $groups
	 * @param list<array<string,mixed>> $participants
	 */
	private static function assert_live_revision( array $groups, array $participants, string $expected ): void {
		if ( hash_equals( self::live_revision( $groups, $participants ), $expected ) ) {
			return;
		}
		throw new Domain_Error( 'Live group membership changed. Reload and review the shared draft before saving.', 409, 'group_builder_conflict' );
	}

	/**
	 * Hash active topology, live leadership, membership, and leader eligibility.
	 *
	 * @param list<array<string,mixed>> $groups
	 * @param list<array<string,mixed>> $participants
	 */
	private static function live_revision( array $groups, array $participants ): string {
		$group_ids = array_map( 'intval', array_column( $groups, 'id' ) );
		sort( $group_ids, SORT_NUMERIC );
		$leadership = self::live_leadership( $groups );
		$roster     = array();
		foreach ( $participants as $participant ) {
			$roster[ (string) $participant['id'] ] = array(
				'groupId'              => (int) $participant['group_id'],
				'active'               => 1 === (int) $participant['active'],
				'isElder'              => 1 === (int) $participant['is_elder'],
				'isMinisterialServant' => 1 === (int) $participant['is_ministerial_servant'],
			);
		}
		ksort( $roster, SORT_STRING );
		$encoded = wp_json_encode(
			array(
				'groupIds'   => $group_ids,
				'leadership' => $leadership,
				'roster'     => $roster,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'Live group membership could not be revisioned.' );
		}
		return hash( 'sha256', $encoded );
	}

	/**
	 * @param array<string,mixed>|null $draft
	 * @param array<string,mixed>      $payload
	 * @return array<string,mixed>
	 */
	private static function persist_draft( ?array $draft, array $payload ): array {
		global $wpdb;
		$now = Input::now();
		if ( is_array( $draft ) ) {
			$public_id = (string) $draft['public_id'];
			$version   = (int) $draft['version'] + 1;
			$encrypted = Security::encrypt_json( $payload, self::PURPOSE, $public_id, null );
			$updated   = $wpdb->update(
				Tables::name( 'group_builder_plans' ),
				array(
					'payload_encrypted' => $encrypted,
					'key_id'            => Crypto::key_id(),
					'version'           => $version,
					'updated_by'        => get_current_user_id(),
					'updated_at'        => $now,
				),
				array(
					'id'      => (int) $draft['id'],
					'version' => (int) $draft['version'],
				)
			);
			if ( 0 === $updated ) {
				throw new Domain_Error( 'The group builder draft changed. Reload and try again.', 409, 'group_builder_conflict' );
			}
			self::require_exact_write( $updated, 'The group builder draft could not be saved.' );
			$draft['payload_encrypted'] = $encrypted;
			$draft['version']           = $version;
			$draft['updated_at']        = $now;
			return $draft;
		}
		$public_id = Input::uuid();
		$encrypted = Security::encrypt_json( $payload, self::PURPOSE, $public_id, null );
		self::require_exact_write(
			$wpdb->insert(
				Tables::name( 'group_builder_plans' ),
				array(
					'public_id'         => $public_id,
					'status'            => self::DRAFT,
					'payload_encrypted' => $encrypted,
					'key_id'            => Crypto::key_id(),
					'version'           => 1,
					'updated_by'        => get_current_user_id(),
					'created_at'        => $now,
					'updated_at'        => $now,
				)
			),
			'The group builder draft could not be created.'
		);
		return array(
			'id'                => (int) $wpdb->insert_id,
			'public_id'         => $public_id,
			'status'            => self::DRAFT,
			'payload_encrypted' => $encrypted,
			'version'           => 1,
			'updated_at'        => $now,
		);
	}

	/**
	 * @param array<string,mixed> $draft
	 */
	private static function delete_draft( array $draft ): void {
		global $wpdb;
		self::require_exact_write(
			$wpdb->delete(
				Tables::name( 'group_builder_plans' ),
				array(
					'id'      => (int) $draft['id'],
					'status'  => self::DRAFT,
					'version' => (int) $draft['version'],
				)
			),
			'The group builder draft could not be removed.'
		);
	}

	/**
	 * @param list<array<string,mixed>> $participants
	 * @param array<string,int|null>    $assignments
	 * @return array<string,array<string,mixed>>
	 */
	private static function pending_moves( array $participants, array $assignments ): array {
		$moved = array();
		foreach ( $participants as $row ) {
			$id       = (string) $row['id'];
			$proposed = $assignments[ $id ] ?? null;
			if ( ! is_int( $proposed ) || $proposed === (int) $row['group_id'] ) {
				continue;
			}
			$moved[ $id ] = $row;
		}
		return $moved;
	}

	/**
	 * Describe final-state leadership problems without preventing draft saves.
	 *
	 * @param list<array<string,mixed>> $groups
	 * @param list<array<string,mixed>> $participants
	 * @param array<string,int|null>    $assignments
	 * @param list<array<string,mixed>> $leadership
	 * @param list<int>                 $retired_group_ids
	 * @return list<array<string,mixed>>
	 */
	private static function leadership_issues( array $groups, array $participants, array $assignments, array $leadership, array $retired_group_ids = array() ): array {
		$active  = array_fill_keys( array_map( 'intval', array_column( $groups, 'id' ) ), true );
		$retired = array_fill_keys( $retired_group_ids, true );
		$people  = array();
		foreach ( $participants as $participant ) {
			$people[ (string) $participant['id'] ] = $participant;
		}
		$unavailable_ids = array();
		foreach ( $leadership as $entry ) {
			if ( isset( $retired[ (int) ( $entry['groupId'] ?? 0 ) ] ) ) {
				continue;
			}
			foreach ( array( 'overseerParticipantId', 'assistantParticipantId' ) as $field ) {
				$participant_id = $entry[ $field ] ?? null;
				if ( is_string( $participant_id ) && ! isset( $people[ $participant_id ] ) ) {
					$unavailable_ids[ $participant_id ] = true;
				}
			}
		}
		$unavailable = self::unavailable_leadership_participants( array_keys( $unavailable_ids ) );
		$issues      = array();
		foreach ( $leadership as $entry ) {
			$group_id = (int) $entry['groupId'];
			if ( ! isset( $active[ $group_id ] ) || isset( $retired[ $group_id ] ) ) {
				continue;
			}
			$overseer  = $entry['overseerParticipantId'];
			$assistant = $entry['assistantParticipantId'];
			if ( null !== $overseer && $overseer === $assistant ) {
				$issues[] = self::leadership_issue(
					'duplicate_group_leadership',
					$group_id,
					null,
					$overseer,
					'The group overseer and assistant must be different participants.'
				);
			}
			foreach ( array(
				'overseerParticipantId'  => 'overseer',
				'assistantParticipantId' => 'assistant',
			) as $field => $role ) {
				$participant_id = $entry[ $field ];
				if ( null === $participant_id ) {
					continue;
				}
				$participant = $people[ $participant_id ] ?? null;
				if ( ! is_array( $participant ) ) {
					$unavailable_row = $unavailable[ $participant_id ] ?? null;
					$departed        = is_array( $unavailable_row ) && null !== ( $unavailable_row['leave_date'] ?? null );
					$not_joined      = is_array( $unavailable_row )
						&& null !== ( $unavailable_row['join_date'] ?? null )
						&& (string) $unavailable_row['join_date'] > current_datetime()->format( 'Y-m-d' );
					$issues[]        = self::leadership_issue(
						$departed ? 'leadership_participant_departed' : ( $not_joined ? 'leadership_participant_not_joined' : 'leadership_participant_missing' ),
						$group_id,
						$role,
						$participant_id,
						$departed
							? 'This proposed leader has a recorded departure date.'
							: ( $not_joined ? 'This proposed leader has not joined yet.' : 'This proposed leader is missing or unavailable to the active group builder.' )
					);
					continue;
				}
				if ( 1 !== (int) $participant['active'] ) {
					$issues[] = self::leadership_issue( 'leadership_participant_inactive', $group_id, $role, $participant_id, 'This proposed leader is not active.' );
				}
				if ( 1 !== (int) $participant['is_elder'] && 1 !== (int) $participant['is_ministerial_servant'] ) {
					$issues[] = self::leadership_issue( 'leadership_participant_unappointed', $group_id, $role, $participant_id, 'This proposed leader is not an elder or ministerial servant.' );
				}
				$proposed_group = $assignments[ $participant_id ] ?? null;
				if ( $group_id !== $proposed_group ) {
					$issue                    = self::leadership_issue( 'leadership_participant_wrong_group', $group_id, $role, $participant_id, 'This proposed leader is not placed in this group.' );
					$issue['proposedGroupId'] = $proposed_group;
					$issues[]                 = $issue;
				}
			}
		}
		return $issues;
	}

	/**
	 * Read limited scheduling state for referenced people excluded from the active
	 * builder roster, solely to produce an actionable draft issue.
	 *
	 * @param list<string> $participant_ids
	 * @return array<string,array<string,mixed>>
	 */
	private static function unavailable_leadership_participants( array $participant_ids ): array {
		global $wpdb;
		if ( array() === $participant_ids ) {
			return array();
		}
		if ( count( $participant_ids ) > self::ROSTER_LIMIT ) {
			throw new \RuntimeException( 'Unavailable group leadership participants exceed the group-builder safety limit.' );
		}
		sort( $participant_ids, SORT_STRING );
		$placeholders = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated participant identifiers.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT id,join_date,leave_date FROM %i WHERE id IN ($placeholders) ORDER BY BINARY id LIMIT %d",
				...array_merge( array( Tables::name( 'participants' ) ), $participant_ids, array( self::ROSTER_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::ROSTER_LIMIT ) {
			throw new \RuntimeException( 'Unavailable group leadership participants could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['id'] ] = $row;
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private static function leadership_issue( string $type, int $group_id, ?string $role, ?string $participant_id, string $message ): array {
		return array(
			'type'          => $type,
			'groupId'       => $group_id,
			'role'          => $role,
			'participantId' => $participant_id,
			'message'       => $message,
		);
	}

	/**
	 * Return active-group leadership rows whose proposal differs from live state.
	 *
	 * @param list<array<string,mixed>> $groups
	 * @param list<array<string,mixed>> $leadership
	 * @param list<int>                 $retired_group_ids
	 * @return list<array<string,mixed>>
	 */
	private static function pending_leadership_changes( array $groups, array $leadership, array $retired_group_ids = array() ): array {
		$proposed = self::leadership_by_group( $leadership );
		$retired  = array_fill_keys( $retired_group_ids, true );
		$changes  = array();
		foreach ( $groups as $group ) {
			$group_id = (int) $group['id'];
			if ( isset( $retired[ $group_id ] ) || ! isset( $proposed[ $group_id ] ) ) {
				continue;
			}
			$live_overseer      = self::stored_leadership_id( $group['primary_participant_id'] ?? null );
			$live_assistant     = self::stored_leadership_id( $group['assistant_participant_id'] ?? null );
			$proposed_overseer  = $proposed[ $group_id ]['overseerParticipantId'];
			$proposed_assistant = $proposed[ $group_id ]['assistantParticipantId'];
			$updated_fields     = array();
			if ( $live_overseer !== $proposed_overseer ) {
				$updated_fields[] = 'group_overseer';
			}
			if ( $live_assistant !== $proposed_assistant ) {
				$updated_fields[] = 'group_assistant';
			}
			if ( array() === $updated_fields ) {
				continue;
			}
			$changes[] = array(
				'group'                  => $group,
				'overseerParticipantId'  => $proposed_overseer,
				'assistantParticipantId' => $proposed_assistant,
				'updatedFields'          => $updated_fields,
			);
		}
		return $changes;
	}

	/**
	 * @param list<array<string,mixed>>         $groups
	 * @param array<string,array<string,mixed>> $moved
	 * @param array<string,int|null>            $assignments
	 * @param list<array<string,mixed>>         $leadership
	 * @param list<int>                         $retired_group_ids
	 */
	private static function assert_leadership_safe( array $groups, array $moved, array $assignments, array $leadership, array $retired_group_ids = array() ): void {
		$proposed = self::leadership_by_group( $leadership );
		$retired  = array_fill_keys( $retired_group_ids, true );
		foreach ( $groups as $group ) {
			$group_id = (int) $group['id'];
			if ( isset( $retired[ $group_id ] ) ) {
				continue;
			}
			$editable  = 1 === (int) $group['active'] && isset( $proposed[ $group_id ] );
			$overseer  = $editable ? (string) ( $proposed[ $group_id ]['overseerParticipantId'] ?? '' ) : (string) ( $group['primary_participant_id'] ?? '' );
			$assistant = $editable ? (string) ( $proposed[ $group_id ]['assistantParticipantId'] ?? '' ) : (string) ( $group['assistant_participant_id'] ?? '' );
			if ( '' !== $overseer && isset( $moved[ $overseer ] ) && ( ! $editable || ( $assignments[ $overseer ] ?? null ) !== $group_id ) ) {
				throw new Domain_Error( 'Choose a different group overseer before moving this person.', 409, 'participant_is_group_primary' );
			}
			if ( '' !== $assistant && isset( $moved[ $assistant ] ) && ( ! $editable || ( $assignments[ $assistant ] ?? null ) !== $group_id ) ) {
				throw new Domain_Error( 'Choose a different group assistant before moving this person.', 409, 'participant_is_group_assistant' );
			}
		}
	}

	/**
	 * Refuse a participant move that would strand a linked WordPress account
	 * outside its current active group scopes.
	 *
	 * Accounts with no explicit active scopes are left unchanged: those are
	 * dormant links or accounts whose congregation-wide role is authoritative.
	 *
	 * @param array<string,array<string,mixed>> $moved
	 * @param array<string,int|null>            $assignments
	 */
	private static function assert_linked_user_scope_safe( array $moved, array $assignments ): void {
		global $wpdb;
		if ( array() === $moved ) {
			return;
		}
		$participant_ids = array_keys( $moved );
		sort( $participant_ids, SORT_STRING );
		$placeholders = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		Db::clear_error();
		$links = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated participant identifiers.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT participant_id,wp_user_id FROM %i WHERE participant_id IN ($placeholders) ORDER BY BINARY participant_id LIMIT %d FOR UPDATE",
				...array_merge( array( Tables::name( 'user_links' ) ), $participant_ids, array( self::ROSTER_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $links ) || count( $links ) > self::ROSTER_LIMIT ) {
			throw new \RuntimeException( 'Linked participant accounts could not be locked safely.' );
		}
		if ( array() === $links ) {
			return;
		}
		$user_ids = array_values( array_unique( array_map( static fn( array $row ): int => (int) $row['wp_user_id'], $links ) ) );
		sort( $user_ids, SORT_NUMERIC );
		$user_placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		Db::clear_error();
		$scope_rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated WordPress user identifiers.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT user_id,group_id FROM %i WHERE user_id IN ($user_placeholders) AND revoked_at IS NULL ORDER BY user_id,group_id LIMIT %d FOR UPDATE",
				...array_merge( array( Tables::name( 'overseer_groups' ) ), $user_ids, array( self::ROSTER_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $scope_rows ) || count( $scope_rows ) > self::ROSTER_LIMIT ) {
			throw new \RuntimeException( 'Linked participant group scopes could not be locked safely.' );
		}
		$scopes = array();
		foreach ( $scope_rows as $scope ) {
			$scopes[ (int) $scope['user_id'] ][ (int) $scope['group_id'] ] = true;
		}
		foreach ( $links as $link ) {
			$participant_id = (string) $link['participant_id'];
			$user_id        = (int) $link['wp_user_id'];
			$target         = $assignments[ $participant_id ] ?? null;
			if ( ! is_int( $target ) || ! isset( $scopes[ $user_id ] ) ) {
				continue;
			}
			if ( ! isset( $scopes[ $user_id ][ $target ] ) ) {
				throw new Domain_Error( 'Update this participant’s linked account so it can access the proposed group before pushing.', 409, 'participant_link_scope' );
			}
		}
	}

	/**
	 * Lock public emergency anchors before any group row. Public intake follows
	 * invite -> family -> group -> session, so the builder must do the same.
	 *
	 * @return array{invites:list<array<string,mixed>>,families:list<array<string,mixed>>}
	 */
	private static function lock_emergency_anchors(): array {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Emergency group-builder locks require a managed transaction.' );
		}
		Db::clear_error();
		$invites = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,family_id,group_id,disabled,revoked_at FROM %i ORDER BY BINARY id LIMIT %d FOR UPDATE',
				Tables::name( 'emergency_invites' ),
				self::EMERGENCY_DEPENDENCY_LIMIT + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $invites ) || count( $invites ) > self::EMERGENCY_DEPENDENCY_LIMIT ) {
			throw new \RuntimeException( 'Emergency invitations could not be locked safely for the group builder.' );
		}
		Db::clear_error();
		$families = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,group_id,notes,private_payload_encrypted,private_payload_key_id FROM %i ORDER BY BINARY id LIMIT %d FOR UPDATE',
				Tables::name( 'emergency_families' ),
				self::FAMILY_LIMIT + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $families ) || count( $families ) > self::FAMILY_LIMIT ) {
			throw new \RuntimeException( 'Emergency families could not be locked safely for the group builder.' );
		}
		return array(
			'invites'  => $invites,
			'families' => $families,
		);
	}

	/**
	 * Validate household atomicity and emergency authorization before any write.
	 *
	 * @param list<array<string,mixed>>         $participants
	 * @param array<string,array<string,mixed>> $moved
	 * @param array<string,int|null>            $assignments
	 * @param list<array<string,mixed>>         $groups
	 * @param list<array<string,mixed>>         $families
	 * @return list<array{family:array<string,mixed>,target:int,memberIds:list<string>}>
	 */
	private static function household_moves( array $participants, array $moved, array $assignments, array $groups, array $families ): array {
		global $wpdb;
		if ( array() === $moved || array() === $families ) {
			return array();
		}
		$family_ids   = array_map( static fn( array $row ): string => Input::id( $row['id'] ?? '', 'emergency family id' ), $families );
		$placeholders = implode( ',', array_fill( 0, count( $family_ids ), '%s' ) );
		Db::clear_error();
		$members = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated family identifiers.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT id,family_id,participant_id FROM %i WHERE family_id IN ($placeholders) ORDER BY BINARY id LIMIT %d FOR UPDATE",
				...array_merge( array( Tables::name( 'emergency_family_members' ) ), $family_ids, array( self::EMERGENCY_DEPENDENCY_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $members ) || count( $members ) > self::EMERGENCY_DEPENDENCY_LIMIT ) {
			throw new \RuntimeException( 'Emergency family members could not be locked safely for the group builder.' );
		}
		$participants_by_id = array();
		foreach ( $participants as $participant ) {
			$participants_by_id[ (string) $participant['id'] ] = $participant;
		}
		$active    = array_fill_keys( array_map( 'intval', array_column( $groups, 'id' ) ), true );
		$by_family = array();
		foreach ( $members as $member ) {
			$by_family[ (string) $member['family_id'] ][] = (string) $member['participant_id'];
		}
		$moved_ids = array_fill_keys( array_keys( $moved ), true );
		$plans     = array();
		foreach ( $families as $family ) {
			$family_id  = (string) $family['id'];
			$member_ids = $by_family[ $family_id ] ?? array();
			if ( array() === $member_ids || array() === array_intersect_key( $moved_ids, array_fill_keys( $member_ids, true ) ) ) {
				continue;
			}
			$source   = (int) $family['group_id'];
			$proposed = array();
			foreach ( $member_ids as $participant_id ) {
				$participant = $participants_by_id[ $participant_id ] ?? null;
				$target      = $assignments[ $participant_id ] ?? null;
				if ( ! is_array( $participant ) || (int) $participant['group_id'] !== $source || ! is_int( $target ) ) {
					throw new Domain_Error( 'This plan cannot safely move the whole emergency family. Repair its member list, then try again.', 409, 'emergency_family_split' );
				}
				$proposed[ $target ] = true;
			}
			if ( 1 !== count( $proposed ) ) {
				throw new Domain_Error( 'This plan would split an emergency family. Place every member of that family in the same group before pushing.', 409, 'emergency_family_split' );
			}
			$target = (int) array_key_first( $proposed );
			if ( $target === $source ) {
				continue;
			}
			if ( ! isset( $active[ $target ] ) || ! isset( $active[ $source ] ) ) {
				throw new Domain_Error( 'An emergency family can only move between active groups.', 409, 'group_inactive' );
			}
			Security::require_group( $source, 'clm_manage_emergency' );
			Security::require_group( $target, 'clm_manage_emergency' );
			$plans[] = array(
				'family'    => $family,
				'target'    => $target,
				'memberIds' => $member_ids,
			);
		}
		return $plans;
	}

	/**
	 * Move and rewrap all current emergency data belonging to moved households.
	 * Existing invitations are moved only to preserve referential integrity and
	 * are revoked; all public form sessions are deleted. A legacy deletion request
	 * with neither a family reference nor a surviving record cannot be attributed
	 * safely to a household, so it remains historical data in its recorded group.
	 *
	 * @param list<array{family:array<string,mixed>,target:int,memberIds:list<string>}> $plans
	 * @param list<array<string,mixed>>                                                $locked_invites
	 */
	private static function migrate_households( array $plans, array $locked_invites ): void {
		global $wpdb;
		if ( array() === $plans ) {
			return;
		}
		$family_ids = array_map( static fn( array $plan ): string => (string) $plan['family']['id'], $plans );
		sort( $family_ids, SORT_STRING );
		$placeholders = implode( ',', array_fill( 0, count( $family_ids ), '%s' ) );

		Db::clear_error();
		$sessions = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated family identifiers.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT id,target_id,group_id FROM %i WHERE purpose = %s AND target_id IN ($placeholders) ORDER BY BINARY id LIMIT %d FOR UPDATE",
				...array_merge( array( Tables::name( 'public_sessions' ), 'emergency' ), $family_ids, array( self::EMERGENCY_DEPENDENCY_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $sessions ) || count( $sessions ) > self::EMERGENCY_DEPENDENCY_LIMIT ) {
			throw new \RuntimeException( 'Emergency public sessions could not be locked safely for the group builder.' );
		}

		// Read record identities without locking them so deletion requests can take
		// their canonical request -> record locks before the referenced records. The
		// already-locked family rows serialize every cooperating record creator and
		// editor; an uncoordinated record deletion is harmless because these hints
		// retain the request's last verifiable household association.
		Db::clear_error();
		$record_hints = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated family identifiers.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT id,family_id FROM %i WHERE family_id IN ($placeholders) ORDER BY BINARY id LIMIT %d",
				...array_merge( array( Tables::name( 'emergency_records' ) ), $family_ids, array( self::EMERGENCY_DEPENDENCY_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $record_hints ) || count( $record_hints ) > self::EMERGENCY_DEPENDENCY_LIMIT ) {
			throw new \RuntimeException( 'Emergency record ownership could not be read safely for the group builder.' );
		}

		$record_ids    = array_map( static fn( array $record ): string => Input::id( $record['id'] ?? '', 'emergency record id' ), $record_hints );
		$request_where = "family_id IN ($placeholders)";
		$request_args  = array_merge( array( Tables::name( 'emergency_deletion_requests' ) ), $family_ids );
		if ( array() !== $record_ids ) {
			$record_placeholders = implode( ',', array_fill( 0, count( $record_ids ), '%s' ) );
			$request_where      .= " OR record_id IN ($record_placeholders)";
			$request_args        = array_merge( $request_args, $record_ids );
		}
		Db::clear_error();
		$requests = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated family and record identifiers.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated condition contains only generated %s placeholder lists.
				"SELECT id,family_id,record_id,group_id,encrypted_payload FROM %i WHERE ($request_where) ORDER BY BINARY id LIMIT %d FOR UPDATE",
				...array_merge( $request_args, array( self::EMERGENCY_DEPENDENCY_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $requests ) || count( $requests ) > self::EMERGENCY_DEPENDENCY_LIMIT ) {
			throw new \RuntimeException( 'Emergency deletion requests could not be locked safely for the group builder.' );
		}

		Db::clear_error();
		$records = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated family identifiers.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT id,family_id,group_id,encrypted_payload FROM %i WHERE family_id IN ($placeholders) ORDER BY BINARY id LIMIT %d FOR UPDATE",
				...array_merge( array( Tables::name( 'emergency_records' ) ), $family_ids, array( self::EMERGENCY_DEPENDENCY_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $records ) || count( $records ) > self::EMERGENCY_DEPENDENCY_LIMIT ) {
			throw new \RuntimeException( 'Emergency records could not be locked safely for the group builder.' );
		}
		if ( count( $sessions ) + count( $records ) + count( $requests ) > self::EMERGENCY_DEPENDENCY_LIMIT ) {
			throw new \RuntimeException( 'Emergency family dependencies exceed the group-builder safety limit.' );
		}

		$invites_by_family = array();
		foreach ( $locked_invites as $invite ) {
			$invites_by_family[ (string) $invite['family_id'] ][] = $invite;
		}
		$sessions_by_family = array();
		foreach ( $sessions as $session ) {
			$sessions_by_family[ (string) $session['target_id'] ][] = $session;
		}
		$record_families = array();
		foreach ( $record_hints as $record ) {
			$record_id                     = Input::id( $record['id'] ?? '', 'emergency record id' );
			$record_families[ $record_id ] = Input::id( $record['family_id'] ?? '', 'emergency family id' );
		}
		$records_by_family = array();
		foreach ( $records as $record ) {
			$record_id = Input::id( $record['id'] ?? '', 'emergency record id' );
			$family_id = Input::id( $record['family_id'] ?? '', 'emergency family id' );
			if ( ! isset( $record_families[ $record_id ] ) || $record_families[ $record_id ] !== $family_id ) {
				throw new Domain_Error( 'An emergency record changed family while the group-builder push was being prepared.', 409, 'group_builder_conflict' );
			}
			$records_by_family[ $family_id ][] = $record;
		}
		$planned_families   = array_fill_keys( $family_ids, true );
		$requests_by_family = array();
		foreach ( $requests as $request ) {
			$family_id     = is_string( $request['family_id'] ?? null ) && '' !== $request['family_id']
				? Input::id( $request['family_id'], 'emergency request family id' )
				: null;
			$record_id     = is_string( $request['record_id'] ?? null ) && '' !== $request['record_id']
				? Input::id( $request['record_id'], 'emergency request record id' )
				: null;
			$record_family = null !== $record_id ? ( $record_families[ $record_id ] ?? null ) : null;
			if ( null !== $record_id && null === $record_family && null === $family_id ) {
				throw new Domain_Error( 'An emergency deletion request points to a record outside its family.', 409, 'group_builder_conflict' );
			}
			if ( null !== $family_id && null !== $record_family && $family_id !== $record_family ) {
				throw new Domain_Error( 'An emergency deletion request has inconsistent family and record ownership.', 409, 'group_builder_conflict' );
			}
			$authoritative_family = $family_id ?? $record_family;
			if ( null === $authoritative_family || ! isset( $planned_families[ $authoritative_family ] ) ) {
				throw new Domain_Error( 'An emergency deletion request cannot be tied safely to the moved family.', 409, 'group_builder_conflict' );
			}
			$requests_by_family[ $authoritative_family ][] = $request;
		}

		$now = Input::now();
		foreach ( $plans as $plan ) {
			$family    = $plan['family'];
			$family_id = (string) $family['id'];
			$source    = (int) $family['group_id'];
			$target    = $plan['target'];
			foreach ( $sessions_by_family[ $family_id ] ?? array() as $session ) {
				if ( (int) $session['group_id'] !== $source ) {
					throw new Domain_Error( 'An emergency public session has inconsistent group ownership.', 409, 'group_builder_conflict' );
				}
				self::require_exact_write(
					$wpdb->delete( Tables::name( 'public_sessions' ), array( 'id' => (string) $session['id'] ) ),
					'An emergency public session could not be revoked.'
				);
			}
			foreach ( $invites_by_family[ $family_id ] ?? array() as $invite ) {
				if ( (int) $invite['group_id'] !== $source ) {
					throw new Domain_Error( 'An emergency invitation has inconsistent group ownership.', 409, 'group_builder_conflict' );
				}
				self::require_exact_write(
					$wpdb->update(
						Tables::name( 'emergency_invites' ),
						array(
							'group_id'   => $target,
							'disabled'   => 1,
							'revoked_at' => $now,
							'updated_at' => $now,
						),
						array(
							'id'       => (string) $invite['id'],
							'group_id' => $source,
						)
					),
					'An emergency invitation could not be moved and revoked.'
				);
			}

			$private = is_string( $family['private_payload_encrypted'] ?? null ) && '' !== $family['private_payload_encrypted']
				? Security::decrypt_json( (string) $family['private_payload_encrypted'], 'emergency.family', $family_id, $source )
				: array( 'notes' => (string) ( $family['notes'] ?? '' ) );
			self::require_exact_write(
				$wpdb->update(
					Tables::name( 'emergency_families' ),
					array(
						'group_id'                  => $target,
						'notes'                     => null,
						'private_payload_encrypted' => Security::encrypt_json( $private, 'emergency.family', $family_id, $target ),
						'private_payload_key_id'    => Crypto::key_id(),
						'updated_at'                => $now,
					),
					array(
						'id'       => $family_id,
						'group_id' => $source,
					)
				),
				'An emergency family could not be moved with the group builder.'
			);
			foreach ( $records_by_family[ $family_id ] ?? array() as $record ) {
				self::move_emergency_envelope( 'emergency_records', 'emergency_record', $record, $source, $target );
			}
			foreach ( $requests_by_family[ $family_id ] ?? array() as $request ) {
				self::move_emergency_envelope( 'emergency_deletion_requests', 'emergency_deletion_request', $request, $source, $target );
			}
			Security::require_audit(
				'emergency.family.group_builder_move',
				'emergency_family',
				$family_id,
				$target,
				'success',
				array(
					'fromGroupId' => $source,
					'groups'      => array( $source, $target ),
					'count'       => count( $plan['memberIds'] ),
				)
			);
		}
	}

	/**
	 * Rewrap one locked emergency dependency for its household's new group.
	 *
	 * A record keeps its updated_at. That is when the family last saved or
	 * confirmed it, and Emergency_Info_Request reads it as their answer, so a
	 * move must not count as one. It is also the version a phone sends back
	 * when it saves (409 stale_row): the details are the same ones, only
	 * encrypted for another group, so that save still replaces what was read.
	 *
	 * @param string              $logical_table
	 * @param string              $purpose
	 * @param array<string,mixed> $row
	 * @param int                 $source
	 * @param int                 $target
	 */
	private static function move_emergency_envelope( string $logical_table, string $purpose, array $row, int $source, int $target ): void {
		global $wpdb;
		if ( (int) $row['group_id'] !== $source ) {
			throw new Domain_Error( 'Emergency family data has inconsistent group ownership.', 409, 'group_builder_conflict' );
		}
		$id      = Input::id( $row['id'] ?? '', 'emergency record id' );
		$payload = Security::decrypt_json( (string) $row['encrypted_payload'], $purpose, $id, $source );
		self::require_exact_write(
			$wpdb->update(
				Tables::name( $logical_table ),
				array(
					'group_id'          => $target,
					'encrypted_payload' => Security::encrypt_json( $payload, $purpose, $id, $target ),
					'key_id'            => Crypto::key_id(),
				),
				array(
					'id'       => $id,
					'group_id' => $source,
				)
			),
			'Encrypted emergency family data could not be re-scoped.'
		);
	}

	/**
	 * @param array<string,array<string,mixed>> $moved
	 * @param array<string,int|null>            $assignments
	 */
	private static function apply_membership( array $moved, array $assignments ): void {
		global $wpdb;
		$table = Tables::name( 'participants' );
		$now   = Input::now();
		foreach ( $moved as $id => $row ) {
			$target = $assignments[ $id ] ?? null;
			if ( ! is_int( $target ) ) {
				throw new Domain_Error( 'Place every participant in an active group before pushing changes.', 409, 'group_builder_unassigned' );
			}
			$data = array(
				'group_id'   => $target,
				'updated_at' => $now,
			);
			if ( is_string( $row['private_payload_encrypted'] ?? null ) && '' !== $row['private_payload_encrypted'] ) {
				try {
					$private = Security::decrypt_json( (string) $row['private_payload_encrypted'], 'participant.private', $id, (int) $row['group_id'] );
				} catch ( \Throwable ) {
					throw new Domain_Error( 'A participant private record could not be re-encrypted for the new group.', 409, 'group_builder_conflict' );
				}
				$data['private_payload_encrypted'] = Security::encrypt_json( $private, 'participant.private', $id, $target );
				$data['private_payload_key_id']    = Crypto::key_id();
			}
			self::require_exact_write(
				$wpdb->update(
					$table,
					$data,
					array(
						'id'       => $id,
						'group_id' => (int) $row['group_id'],
					)
				),
				'A participant group could not be updated by the group builder.'
			);
		}
	}

	/**
	 * Apply already validated leadership changes to already locked group rows.
	 *
	 * @param list<array<string,mixed>> $changes
	 */
	private static function apply_leadership( array $changes ): void {
		global $wpdb;
		$now = Input::now();
		foreach ( $changes as $change ) {
			$group          = $change['group'];
			$updated_fields = $change['updatedFields'];
			$data           = array( 'updated_at' => $now );
			$formats        = array( '%s' );
			if ( in_array( 'group_overseer', $updated_fields, true ) ) {
				$data['primary_participant_id'] = $change['overseerParticipantId'];
				$formats[]                      = '%s';
			}
			if ( in_array( 'group_assistant', $updated_fields, true ) ) {
				$data['assistant_participant_id'] = $change['assistantParticipantId'];
				$formats[]                        = '%s';
			}
			self::require_exact_write(
				$wpdb->update(
					Tables::name( 'groups' ),
					$data,
					array( 'id' => (int) $group['id'] ),
					$formats,
					array( '%d' )
				),
				'Group leadership could not be updated by the group builder.'
			);
			Security::require_audit(
				'group.update',
				'group',
				(string) $group['public_id'],
				(int) $group['id'],
				'success',
				array(
					'added_count'    => 0,
					'updated_fields' => $updated_fields,
					'source'         => 'group_builder',
				)
			);
			if ( in_array( 'group_overseer', $updated_fields, true ) ) {
				Groups::audit_leader_change( (int) $group['id'], 'overseer', $group['primary_participant_id'] ?? null, $change['overseerParticipantId'], 'group_builder' );
			}
			if ( in_array( 'group_assistant', $updated_fields, true ) ) {
				Groups::audit_leader_change( (int) $group['id'], 'assistant', $group['assistant_participant_id'] ?? null, $change['assistantParticipantId'], 'group_builder' );
			}
		}
	}

	/**
	 * Require a write against one previously locked row to affect exactly it.
	 *
	 * @param int|false $result  Database result.
	 * @param string    $message Failure message.
	 */
	private static function require_exact_write( int|false $result, string $message ): void {
		$written = Db::assert_write( $result, $message );
		if ( 1 !== $written ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal fixed failure messages are never rendered directly.
			throw new \RuntimeException( $message );
		}
	}

	/**
	 * @param list<array<string,mixed>> $groups
	 * @param list<array<string,mixed>> $participants
	 * @param array<string,mixed>|null  $draft
	 */
	private static function require_read_audit( array $groups, array $participants, ?array $draft ): void {
		Security::require_audit(
			'group.builder.read',
			'group_builder_plan',
			is_array( $draft ) ? (string) $draft['public_id'] : hash( 'sha256', implode( '|', array_column( $groups, 'id' ) ) ),
			null,
			'success',
			array(
				'count'  => count( $participants ),
				'groups' => array_column( $groups, 'id' ),
				'draft'  => is_array( $draft ),
			)
		);
	}

	/**
	 * @param list<array<string,mixed>> $groups
	 * @param list<array<string,mixed>> $participants
	 * @param array<string,int|null>    $assignments
	 * @param list<array<string,mixed>> $leadership
	 * @param list<int>                 $retired_group_ids
	 * @param array<string,mixed>|null  $draft
	 * @param list<array<string,mixed>> $conflicts Reconciliation conflicts for the saved draft.
	 * @return array<string,mixed>
	 */
	private static function shape( array $groups, array $participants, array $assignments, array $leadership, array $retired_group_ids, ?array $draft, array $conflicts ): array {
		$pending = 0;
		$out     = array();
		foreach ( $participants as $row ) {
			$id       = (string) $row['id'];
			$live     = (int) $row['group_id'];
			$proposed = array_key_exists( $id, $assignments ) ? $assignments[ $id ] : $live;
			if ( is_int( $proposed ) && $proposed !== $live ) {
				++$pending;
			}
			$out[] = array(
				'id'                   => $id,
				'groupId'              => $live,
				'proposedGroupId'      => $proposed,
				'firstName'            => (string) $row['first_name'],
				'lastName'             => (string) $row['last_name'],
				'gender'               => (string) $row['gender'],
				'active'               => (bool) $row['active'],
				'isBaptized'           => (bool) $row['is_baptized'],
				'isElder'              => (bool) $row['is_elder'],
				'isMinisterialServant' => (bool) $row['is_ministerial_servant'],
			);
		}
		$analysis           = self::analysis( $groups, $out, $retired_group_ids );
		$proposed           = self::leadership_by_group( $leadership );
		$leadership_changes = self::pending_leadership_changes( $groups, $leadership, $retired_group_ids );
		$leadership_issues  = self::leadership_issues( $groups, $participants, $assignments, $leadership, $retired_group_ids );
		$retired_lookup     = array_fill_keys( $retired_group_ids, true );
		return array(
			'hasDraft'                 => is_array( $draft ),
			'hasConflicts'             => array() !== $conflicts,
			'conflicts'                => $conflicts,
			'hasLeadershipIssues'      => array() !== $leadership_issues,
			'leadershipIssues'         => $leadership_issues,
			'version'                  => is_array( $draft ) ? (int) $draft['version'] : 0,
			'liveRevision'             => self::live_revision( $groups, $participants ),
			'updatedAt'                => is_array( $draft ) ? (string) $draft['updated_at'] : null,
			'pendingMoves'             => $pending,
			'pendingLeadershipChanges' => count( $leadership_changes ),
			'pendingRetirements'       => count( $retired_group_ids ),
			'retiredGroupIds'          => $retired_group_ids,
			'groups'                   => array_map(
				static function ( array $group ) use ( $proposed, $retired_lookup ): array {
					$group_id = (int) $group['id'];
					return array(
						'id'                             => $group_id,
						'publicId'                       => (string) $group['public_id'],
						'label'                          => (string) $group['label'],
						'overseerParticipantId'          => self::stored_leadership_id( $group['primary_participant_id'] ?? null ),
						'assistantParticipantId'         => self::stored_leadership_id( $group['assistant_participant_id'] ?? null ),
						'proposedOverseerParticipantId'  => $proposed[ $group_id ]['overseerParticipantId'] ?? null,
						'proposedAssistantParticipantId' => $proposed[ $group_id ]['assistantParticipantId'] ?? null,
						'retirementPlanned'              => isset( $retired_lookup[ $group_id ] ),
						'updatedAt'                      => (string) $group['updated_at'],
					);
				},
				$groups
			),
			'participants'             => $out,
			'analysis'                 => $analysis,
		);
	}

	/**
	 * @param list<array<string,mixed>> $groups
	 * @param list<array<string,mixed>> $participants
	 * @param list<int>                 $retired_group_ids
	 * @return array<string,mixed>
	 */
	private static function analysis( array $groups, array $participants, array $retired_group_ids = array() ): array {
		$retired  = array_fill_keys( $retired_group_ids, true );
		$by_group = array();
		foreach ( $groups as $group ) {
			$by_group[ (int) $group['id'] ] = array(
				'groupId'             => (int) $group['id'],
				'label'               => (string) $group['label'],
				'total'               => 0,
				'active'              => 0,
				'elders'              => 0,
				'activeElders'        => 0,
				'ministerialServants' => 0,
				'baptized'            => 0,
				'unbaptized'          => 0,
				'male'                => 0,
				'female'              => 0,
				'warnings'            => array(),
				'retirementPlanned'   => isset( $retired[ (int) $group['id'] ] ),
			);
		}
		$unassigned = 0;
		foreach ( $participants as $row ) {
			$proposed = $row['proposedGroupId'];
			if ( ! is_int( $proposed ) || ! isset( $by_group[ $proposed ] ) ) {
				++$unassigned;
				continue;
			}
			++$by_group[ $proposed ]['total'];
			if ( $row['active'] ) {
				++$by_group[ $proposed ]['active'];
			}
			if ( $row['isElder'] ) {
				++$by_group[ $proposed ]['elders'];
				if ( $row['active'] ) {
					++$by_group[ $proposed ]['activeElders'];
				}
			} elseif ( $row['isMinisterialServant'] ) {
				++$by_group[ $proposed ]['ministerialServants'];
			}
			if ( $row['isBaptized'] ) {
				++$by_group[ $proposed ]['baptized'];
			} else {
				++$by_group[ $proposed ]['unbaptized'];
			}
			if ( 'M' === $row['gender'] ) {
				++$by_group[ $proposed ]['male'];
			} elseif ( 'F' === $row['gender'] ) {
				++$by_group[ $proposed ]['female'];
			}
		}
		$groups_out = array();
		$totals     = array(
			'total'               => 0,
			'active'              => 0,
			'elders'              => 0,
			'activeElders'        => 0,
			'ministerialServants' => 0,
			'baptized'            => 0,
			'unbaptized'          => 0,
			'male'                => 0,
			'female'              => 0,
			'unassigned'          => $unassigned,
		);
		foreach ( $by_group as $bucket ) {
			if ( $bucket['retirementPlanned'] ) {
				$bucket['warnings'][] = 'retiresOnPush';
			} elseif ( 0 === $bucket['total'] ) {
				$bucket['warnings'][] = 'empty';
			} elseif ( 0 === $bucket['activeElders'] ) {
				$bucket['warnings'][] = 'noActiveElder';
			}
			foreach ( array( 'total', 'active', 'elders', 'activeElders', 'ministerialServants', 'baptized', 'unbaptized', 'male', 'female' ) as $key ) {
				$totals[ $key ] += $bucket[ $key ];
			}
			$groups_out[] = $bucket;
		}
		return array(
			'groups' => $groups_out,
			'totals' => $totals,
		);
	}
	// phpcs:enable Squiz.Commenting.FunctionComment,Generic.Commenting.DocComment.MissingShort,Squiz.Commenting.FunctionCommentThrowTag.Missing
}
