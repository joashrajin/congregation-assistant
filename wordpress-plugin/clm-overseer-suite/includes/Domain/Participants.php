<?php
/**
 * Participant service with strict group scoping.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Manage group-scoped participant records and private fields. */
final class Participants {
	/** Maximum away periods accepted in one participant payload. */
	public const MAX_AWAY_PERIODS = 100;

	/** Maximum Unicode code points accepted in one away-period note. */
	public const MAX_AWAY_NOTE_LENGTH = 200;

	/**
	 * Private-payload field listing the away periods the publisher added in the
	 * app, one away_period_key() each: a hash of the period's dates, meetings and
	 * note, so a copy the secretary entered or changed is never the publisher's.
	 * Each key marks one period, so duplicates are counted. A top-level field, not
	 * a fifth key inside each period: older plugins keep unknown top-level fields
	 * but refuse unknown period keys, which would make the record unreadable.
	 */
	public const APP_ADDED_AWAY_FIELD = 'appAddedAwayPeriods';

	/** Maximum complete live-group collection locked for leadership validation. */
	private const LEADERSHIP_GROUP_LOCK_LIMIT = 500;

	/** Maximum current duty rows inspected per schedule before recording departure. */
	private const DEPARTURE_ASSIGNMENT_LIMIT = 200;

	/** Student approvals restricted to male participants. */
	private const MALE_ONLY_APPROVALS = array(
		'isApprovedBibleReading' => 'is_approved_bible_reading',
		'isApprovedTalk'         => 'is_approved_talk',
	);

	/** Non-student approvals restricted to appointed brothers, with their column and name. */
	private const APPOINTED_ONLY_APPROVALS = array(
		'isApprovedWhatWouldYouSay' => array( 'is_approved_what_would_you_say', 'What Would You Say?' ),
		'isApprovedCounselor'       => array( 'is_approved_counselor', 'Auxiliary Classroom Counselor' ),
	);

	/** Public talks are given by appointed brothers. */
	private const PUBLIC_SPEAKER_APPROVAL = array(
		'isApprovedPublicSpeaker' => 'is_approved_public_speaker',
	);

	private const BOOLEAN_FIELDS = array(
		'isApprovedPrayer'            => 'is_approved_prayer',
		'isApprovedChairman'          => 'is_approved_chairman',
		'isApprovedSundayChairman'    => 'is_approved_sunday_chairman',
		'isApprovedTreasures'         => 'is_approved_treasures',
		'isApprovedGems'              => 'is_approved_gems',
		'isApprovedReader'            => 'is_approved_reader',
		'isApprovedWatchtowerReader'  => 'is_approved_watchtower_reader',
		'isApprovedBibleReading'      => 'is_approved_bible_reading',
		'isApprovedConversation'      => 'is_approved_conversation',
		'isApprovedFollowUp'          => 'is_approved_follow_up',
		'isApprovedWhatWouldYouSay'   => 'is_approved_what_would_you_say',
		'isApprovedCounselor'         => 'is_approved_counselor',
		'isApprovedTalk'              => 'is_approved_talk',
		'isApprovedExplainingBeliefs' => 'is_approved_explaining_beliefs',
		'isApprovedMakingDisciples'   => 'is_approved_making_disciples',
		'isApprovedLocalNeeds'        => 'is_approved_local_needs',
		'isApprovedCBS'               => 'is_approved_cbs',
		'isBaptized'                  => 'is_baptized',
		'isElder'                     => 'is_elder',
		'isMinisterialServant'        => 'is_ministerial_servant',
		'isApprovedPublicSpeaker'     => 'is_approved_public_speaker',
		'isApprovedHallAttendant'     => 'is_approved_hall_attendant',
		'isApprovedParkingAttendant'  => 'is_approved_parking_attendant',
		'isApprovedSoundControl'      => 'is_approved_sound_control',
		'isApprovedPlatform'          => 'is_approved_platform',
		'isApprovedRovingMic'         => 'is_approved_roving_mic',
		'isApprovedPublicWitnessing'  => 'is_approved_public_witnessing',
		'isExcludedFromMeetingParts'  => 'is_excluded_from_meeting_parts',
		'isContinuousAuxiliary'       => 'is_continuous_auxiliary',
		'active'                      => 'active',
	);

	/** Ongoing pioneer appointments recorded on the publisher record (S-21). */
	private const PIONEER_STATUSES = array( 'none', 'regular', 'special', 'field_missionary' );

	/** Publisher-record (S-21) details kept in the encrypted private payload. */
	private const PUBLISHER_RECORD_FIELDS = array( 'dateOfBirth', 'baptismDate', 'hope', 'isDeaf', 'isBlind', 'isIncarcerated' );

	/**
	 * Return a bounded participant list within the current user's scopes.
	 *
	 * @param array<string,mixed> $query Allowlisted list filters.
	 *
	 * @return list<array<string,mixed>> Shaped participant records.
	 * @throws \RuntimeException When the authorized participant list cannot be read safely.
	 */
	public static function list( array $query ): array {
		global $wpdb;
		Security::require_cap( 'clm_access_console' );
		$table     = Tables::name( 'participants' );
		$directory = ! empty( $query['directory'] );
		if ( $directory ) {
			Security::require_cap( 'clm_view_group_members' );
			$groups = Security::current_user_groups();
			if ( array() === $groups ) {
				return array();
			}
			foreach ( $groups as $group_id ) {
				Security::require_group( $group_id, 'clm_view_group_members' );
			}
			// Current publishers only. Nothing clears the Active tick when a leave
			// date passes, and the leave date is the inclusive last day in site
			// time, so someone leaving today or later is still listed.
			$in   = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
			$args = array_merge( array( $table ), $groups, array( Input::today() ) );
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values and the site's date.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
					"SELECT id, group_id, first_name, last_name, gender, active FROM %i WHERE active = 1 AND group_id IN ($in) AND (leave_date IS NULL OR leave_date >= %s) ORDER BY last_name, first_name, id LIMIT 2000",
					...$args
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'The authorized participant list could not be read safely.' );
			}
			return array_map(
				static fn( array $row ): array => array(
					'id'        => $row['id'],
					'groupId'   => (int) $row['group_id'],
					'firstName' => $row['first_name'],
					'lastName'  => $row['last_name'],
					'gender'    => $row['gender'],
					'active'    => (bool) $row['active'],
				),
				$rows
			);
		}

		$page   = self::scoped_page( $query, true );
		$groups = $page['groups'];
		if ( array() === $groups ) {
			return array();
		}
		$limit  = $page['limit'];
		$offset = $page['offset'];
		$in     = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args   = array_merge( array( $table ), $groups, array( $limit, $offset ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				"SELECT id, group_id, first_name, last_name, gender, rating, last_assigned_date,
					recommendation_percentage, join_date, leave_date, created_at, updated_at,
					is_approved_prayer, is_approved_chairman, is_approved_sunday_chairman,
					is_approved_treasures, is_approved_gems, is_approved_reader,
					is_approved_watchtower_reader, is_approved_bible_reading, is_approved_conversation,
					is_approved_follow_up, is_approved_what_would_you_say, is_approved_counselor, is_approved_talk, is_approved_explaining_beliefs,
					is_approved_making_disciples, is_approved_local_needs, is_approved_cbs, is_baptized, is_elder,
					is_ministerial_servant, is_approved_hall_attendant, is_approved_parking_attendant,
					is_approved_sound_control, is_approved_platform, is_approved_roving_mic,
					is_approved_public_witnessing, is_excluded_from_meeting_parts, pioneer_status, is_continuous_auxiliary, is_cleaning_coordinator, is_territory_servant, active
				FROM %i WHERE group_id IN ($in) ORDER BY last_name, first_name, id LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The authorized participant list could not be read safely.' );
		}
		$out = array_map( array( self::class, 'shape_summary' ), $rows );
		if ( array() !== $out ) {
			$pending = Migration_State::pending_for_ids( array_column( $out, 'id' ) );
			foreach ( $out as &$participant ) {
				$participant['groupConfirmationPending'] = true === ( $pending[ (string) $participant['id'] ] ?? false );
			}
			unset( $participant );
		}
		Security::audit(
			'participant.list',
			'participant_collection',
			hash( 'sha256', implode( '|', $groups ) ),
			null,
			'success',
			array(
				'groups' => $groups,
				'count'  => count( $out ),
			)
		);
		return $out;
	}

	/**
	 * Return a bounded, audited participant availability page.
	 *
	 * Ordinary participant lists deliberately omit encrypted away periods. This
	 * projection is loaded only by the dedicated dates view in an authenticated
	 * WordPress browser session, and remains restricted to the current user's
	 * active group scopes.
	 *
	 * @param array<string,mixed> $query Allowlisted pagination values.
	 *
	 * @return list<array<string,mixed>> Participant availability projections.
	 * @throws \RuntimeException When the bounded read, scope, or audit cannot be completed safely.
	 */
	public static function availability_list( array $query ): array {
		global $wpdb;
		Security::require_browser_session();
		Security::require_cap( 'clm_access_console' );
		$page   = self::scoped_page( $query, false );
		$groups = $page['groups'];
		if ( array() === $groups ) {
			return array();
		}
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, 'clm_view_group_members' );
		}

		$limit      = $page['limit'];
		$offset     = $page['offset'];
		$table      = Tables::name( 'participants' );
		$in         = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args       = array_merge( array( $table ), $groups, array( $limit, $offset ) );
		$authorized = array_fill_keys( array_map( 'intval', $groups ), true );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is generated solely from %d placeholders and every value remains a prepare argument.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				"SELECT id,group_id,first_name,last_name,active,join_date,leave_date,
					private_payload_encrypted,notes,away_periods
				 FROM %i WHERE group_id IN ($in)
				 ORDER BY last_name,first_name,id LIMIT %d OFFSET %d",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Participant availability could not be read safely.' );
		}

		$out = array();
		foreach ( $rows as $row ) {
			$group_id = (int) ( $row['group_id'] ?? 0 );
			if ( ! isset( $authorized[ $group_id ] ) ) {
				throw new \RuntimeException( 'Participant availability exceeded the authorized group scope.' );
			}
			$availability_readable = true;
			$added_in_app          = array();
			try {
				[ $away_periods, $private ] = self::availability_from_row( $row );
				$added_in_app               = self::app_added_flags( $private, $away_periods );
			} catch ( \RuntimeException ) {
				// Keep the row visible but fail closed: an unreadable private
				// payload must never be presented as an empty availability list.
				$availability_readable = false;
				$away_periods          = null;
			}
			$out[] = array(
				'id'                    => (string) $row['id'],
				'groupId'               => $group_id,
				'firstName'             => (string) $row['first_name'],
				'lastName'              => (string) $row['last_name'],
				'active'                => (bool) $row['active'],
				'joinDate'              => $row['join_date'] ?? null,
				'leaveDate'             => $row['leave_date'] ?? null,
				'availabilityReadable'  => $availability_readable,
				'awayPeriods'           => $away_periods,
				// For each away period, in order: whether the publisher added it in the app.
				'awayPeriodsAddedInApp' => $added_in_app,
			);
		}

		$returned_ids = array_map( 'strval', array_column( $out, 'id' ) );
		sort( $returned_ids, SORT_STRING );
		$audit_groups = $groups;
		sort( $audit_groups, SORT_NUMERIC );
		Security::require_audit(
			'participant.availability_list_sensitive',
			'participant_collection',
			self::availability_audit_fingerprint( $returned_ids, $audit_groups, $offset, $limit ),
			null,
			'success',
			array(
				'groups' => $groups,
				'count'  => count( $out ),
				'offset' => $offset,
				'limit'  => $limit,
			)
		);
		return $out;
	}

	/**
	 * Resolve the shared group scope and bounded paging inputs for participant
	 * collection reads.
	 *
	 * @param array<string,mixed> $query              Allowlisted list filters.
	 * @param bool                $allow_group_filter Whether groupId may narrow the current scope.
	 *
	 * @return array{groups:list<int>,limit:int,offset:int} Validated collection page.
	 */
	private static function scoped_page( array $query, bool $allow_group_filter ): array {
		Security::require_cap( 'clm_view_group_members' );
		$groups = Security::current_user_groups();
		if ( $allow_group_filter && isset( $query['groupId'] ) && '' !== (string) $query['groupId'] ) {
			$group_id = Input::integer( $query['groupId'], 1, PHP_INT_MAX, 'groupId' );
			Security::require_group( $group_id, 'clm_view_group_members' );
			$groups = array( $group_id );
		}
		if ( array() === $groups ) {
			return array(
				'groups' => array(),
				'limit'  => 200,
				'offset' => 0,
			);
		}
		return array(
			'groups' => $groups,
			'limit'  => isset( $query['limit'] ) ? Input::integer( $query['limit'], 1, 200, 'limit' ) : 200,
			'offset' => isset( $query['offset'] ) ? Input::integer( $query['offset'], 0, 100000, 'offset' ) : 0,
		);
	}

	/**
	 * Create an order-independent, privacy-safe identity for one disclosed page.
	 *
	 * Participant IDs are included only in the hash input, never in audit
	 * metadata. Length prefixes keep the serialization unambiguous.
	 *
	 * @param string[] $participant_ids Sorted returned participant identifiers.
	 * @param int[]    $groups          Sorted authorized group identifiers.
	 * @param int      $offset          Requested row offset.
	 * @param int      $limit           Requested page size.
	 */
	private static function availability_audit_fingerprint( array $participant_ids, array $groups, int $offset, int $limit ): string {
		$ids = '';
		foreach ( $participant_ids as $participant_id ) {
			$ids .= strlen( $participant_id ) . ':' . $participant_id . ';';
		}
		return hash(
			'sha256',
			'groups=' . implode( ',', $groups ) . '|offset=' . $offset . '|limit=' . $limit . '|ids=' . $ids
		);
	}

	/**
	 * Return one participant including authorized private fields.
	 *
	 * @param string $id Participant identifier.
	 *
	 * @return array<string,mixed> Shaped participant record.
	 */
	public static function get( string $id ): array {
		$row = self::row( $id );
		Security::require_group( (int) $row['group_id'], 'clm_view_group_members' );
		Security::require_browser_session();
		Security::require_audit( 'participant.reveal', 'participant', $id, (int) $row['group_id'] );
		return self::shape( $row );
	}

	/**
	 * Create a participant in an authorized group.
	 *
	 * @param array<string,mixed> $input Candidate participant fields.
	 * @param bool                $mobile Whether the caller is a signed-device request.
	 *                                    Signed devices prove key possession with a
	 *                                    per-request capability recheck, so they carry
	 *                                    no browser cookie session. Group scope,
	 *                                    validation, and audit checks still apply, and
	 *                                    the response omits private fields.
	 *
	 * @return array<string,mixed> Shaped participant record, or a minimal projection for mobile.
	 */
	public static function create( array $input, bool $mobile = false ): array {
		global $wpdb;
		$group_id = Input::integer( $input['groupId'] ?? 0, 1, PHP_INT_MAX, 'groupId' );
		Security::require_group( $group_id, 'clm_manage_group_members' );
		if ( ! $mobile ) {
			Security::require_browser_session();
		}
		$id      = Input::uuid();
		$data    = self::validated( $input, true );
		$private = self::private_values( $input, array(), true );
		self::assert_baptism_consistent( $private, 1 === (int) $data['is_baptized'] );
		$data['id']                        = $id;
		$data['group_id']                  = $group_id;
		$data['private_payload_encrypted'] = Security::encrypt_json( $private, 'participant.private', $id, $group_id );
		$data['notes']                     = null;
		$data['away_periods']              = null;
		$data['created_at']                = Input::now();
		$data['updated_at']                = Input::now();
		Db::transaction(
			static function () use ( $wpdb, $data, $group_id, $id ): void {
				Security::lock_active_group_for_write( $group_id, 'clm_manage_group_members' );
				Db::assert_write( $wpdb->insert( Tables::name( 'participants' ), $data ) );
				if ( 1 === (int) $data['is_territory_servant'] ) {
					// A new publisher has no linked login yet; the tick is audited all the same.
					self::record_territory_servant_change( $id, $group_id, true, null );
				}
			}
		);
		Security::audit( 'participant.create', 'participant', $id, $group_id );
		if ( $mobile ) {
			return self::mobile_shape( $id );
		}
		return self::get( $id );
	}

	/**
	 * Validate a new participant record for CSV import with exact create parity.
	 *
	 * @param array<string,mixed> $input Candidate participant fields.
	 * @return array{data:array<string,mixed>,private:array<string,mixed>} Validated public columns and private payload.
	 * @throws Domain_Error When any participant rule or capability check fails.
	 */
	public static function prepare_import_record( array $input ): array {
		$data    = self::validated( $input, true );
		$private = self::private_values( $input, array(), true );
		self::assert_baptism_consistent( $private, 1 === (int) $data['is_baptized'] );
		return array(
			'data'    => $data,
			'private' => $private,
		);
	}

	/**
	 * Record the territory-servant audit trail for an imported participant.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param int    $group_id       Target group identifier.
	 */
	public static function record_imported_territory_servant( string $participant_id, int $group_id ): void {
		self::record_territory_servant_change( $participant_id, $group_id, true, null );
	}

	/**
	 * Update a participant and safely handle a group move.
	 *
	 * @param string              $id     Participant identifier.
	 * @param array<string,mixed> $input  Candidate participant fields.
	 * @param bool                $mobile Whether the caller is a signed-device request.
	 *
	 * @return array<string,mixed> Shaped participant record, or a minimal projection for mobile.
	 */
	public static function update( string $id, array $input, bool $mobile = false ): array {
		$id        = Input::id( $id );
		$row       = self::row( $id );
		$old_group = (int) $row['group_id'];
		Security::require_group( $old_group, 'clm_manage_group_members' );
		if ( ! $mobile ) {
			Security::require_browser_session();
		}
		// Hold the digest lock across the update so a group move or field change
		// cannot interleave between a support-digest snapshot and its mail handoff.
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $id, $input, $row, $mobile ): void {
				Security::require_fresh_cap( \CLM\OverseerSuite\Capabilities::MANAGE_GROUP_MEMBERS );
				if ( ! $mobile ) {
					Security::require_browser_session();
				}
				// Whether the publisher's linked WordPress account is a valid
				// territory servant before the change, read under the lock. The
				// tick, and also leaving, becoming inactive or moving group, can
				// end that power; its phones are then disconnected as for a tick.
				$servant_account = array() !== array_intersect_key( $input, array_flip( array( 'isTerritoryServant', 'active', 'leaveDate', 'groupId' ) ) )
					? Territory_Servants::linked_account_state( $id )
					: null;
				$sessions_closed = false;
				\CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $id, $input, $row, $mobile, $servant_account, &$sessions_closed ): void {
						Db::transaction(
							static function () use ( $id, $input, $row, $mobile, $servant_account, &$sessions_closed ): void {
								// A phone never changes whether someone is a brother or sister.
								$updated = self::update_row( $id, $input, $row, null, $mobile );
								if ( $updated['territoryServantChanged'] ) {
									$sessions_closed = self::record_territory_servant_change(
										$id,
										$updated['new'],
										Input::boolean( $input['isTerritoryServant'], 'isTerritoryServant' ),
										$servant_account
									);
								} elseif ( null !== $servant_account ) {
									$sessions_closed = Territory_Servants::revoke_after_tick_change( $servant_account );
								}
								if ( $updated['availabilityRepaired'] ) {
									Security::require_audit(
										'participant.availability_repair',
										'participant',
										$id,
										$updated['new'],
										'success',
										array( 'privatePayloadReset' => $updated['privatePayloadReset'] )
									);
								}
								$confirmation_audited = false;
								if ( $updated['new'] !== $updated['old'] ) {
									$confirmed = Migration_State::confirm_participants( array( $id ) );
									if ( $confirmed > 0 ) {
										self::require_move_confirmation_audit( $id, $updated['old'], $updated['new'] );
										$confirmation_audited = true;
									}
								}
								if ( ! $confirmation_audited ) {
									Security::require_audit(
										'participant.update',
										'participant',
										$id,
										$updated['new'],
										'success',
										array( 'movedGroup' => $updated['new'] !== $updated['old'] )
									);
								}
							}
						);
					}
				);
				if ( $sessions_closed && null !== $servant_account ) {
					Territory_Servants::close_sessions( $servant_account['userId'] );
				}
			}
		);
		if ( $mobile ) {
			return self::mobile_shape( $id );
		}
		return self::get( $id );
	}

	/**
	 * Tick or untick "Territory servant" on a publisher, and nothing else.
	 *
	 * The Service Overseer chooses territory servants but does not edit
	 * publishers, so the tick has this route of its own. Only the
	 * Coordinator or the Service Overseer, through their own role and with
	 * every active group, may use it; that is checked again under the
	 * access lock, where the publisher's row is locked and only the tick is
	 * written.
	 *
	 * @param string              $id    Participant identifier.
	 * @param array<string,mixed> $input Exactly {isTerritoryServant: bool}.
	 * @return array{id:string,isTerritoryServant:bool} The tick as saved.
	 * @throws Domain_Error When the caller may not choose, the body is wrong, or the publisher is missing.
	 */
	public static function set_territory_servant( string $id, array $input ): array {
		global $wpdb;
		$id = Input::id( $id );
		Input::assert_exact_keys( $input, array( 'isTerritoryServant' ), 'territory servant' );
		if ( ! array_key_exists( 'isTerritoryServant', $input ) ) {
			throw new Domain_Error( 'isTerritoryServant is required.' );
		}
		$servant = Input::boolean( $input['isTerritoryServant'], 'isTerritoryServant' );
		Security::require_browser_session();
		return \CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $id, $servant ): array {
				Security::require_browser_session();
				if ( ! Territory_Servants::current_user_can_choose() ) {
					throw new Domain_Error( 'Only the Coordinator or Service Overseer can choose territory servants.', 403, 'forbidden' );
				}
				$servant_account = Territory_Servants::linked_account_state( $id );
				$sessions_closed = Db::transaction(
					static function () use ( $wpdb, $id, $servant, $servant_account ): bool {
						$table = Tables::name( 'participants' );
						Db::clear_error();
						$locked = $wpdb->get_row(
							$wpdb->prepare( 'SELECT id, group_id, is_territory_servant FROM %i WHERE id = %s FOR UPDATE', $table, $id ),
							ARRAY_A
						);
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'The participant could not be locked safely.' );
						}
						if ( ! is_array( $locked ) ) {
							throw new Domain_Error( 'Participant not found.', 404, 'not_found' );
						}
						$group_id = (int) $locked['group_id'];
						Security::require_group( $group_id, \CLM\OverseerSuite\Capabilities::VIEW_GROUP_MEMBERS );
						if ( (int) $locked['is_territory_servant'] === (int) $servant ) {
							return false;
						}
						Db::assert_write(
							$wpdb->update(
								$table,
								array(
									'is_territory_servant' => (int) $servant,
									'updated_at'           => Input::now(),
								),
								array( 'id' => $id )
							)
						);
						return self::record_territory_servant_change( $id, $group_id, $servant, $servant_account );
					}
				);
				if ( $sessions_closed && null !== $servant_account ) {
					Territory_Servants::close_sessions( $servant_account['userId'] );
				}
				return array(
					'id'                 => $id,
					'isTerritoryServant' => $servant,
				);
			}
		);
	}

	/**
	 * Audit a changed tick and disconnect the linked login's phones if its power changed.
	 *
	 * Runs in the transaction that wrote the tick, so a failure undoes the
	 * tick. Every change is audited, whether or not a WordPress login is
	 * linked: a publisher's phone needs no account to use the tools.
	 *
	 * @param string                            $id              Participant identifier.
	 * @param int                               $group_id        The publisher's group.
	 * @param bool                              $servant         The new tick.
	 * @param array{userId:int,valid:bool}|null $servant_account Territory_Servants::linked_account_state() before the change.
	 * @return bool Whether the linked login's sessions must be closed after the commit.
	 * @throws \RuntimeException When the audit or the revocation cannot be written.
	 */
	private static function record_territory_servant_change( string $id, int $group_id, bool $servant, ?array $servant_account ): bool {
		Security::require_audit(
			'participant.territory_servant_changed',
			'participant',
			$id,
			$group_id,
			'success',
			array( 'assigned' => $servant )
		);
		return null !== $servant_account && Territory_Servants::revoke_after_tick_change( $servant_account );
	}

	/**
	 * Shape the mobile-safe participant projection without private fields.
	 *
	 * @param string $id Participant identifier.
	 * @return array{id:string,groupId:int,displayName:string} Minimal projection.
	 * @throws Domain_Error When the participant does not exist.
	 * @throws \RuntimeException When the projection cannot be read safely.
	 */
	private static function mobile_shape( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, group_id, first_name, last_name FROM %i WHERE id = %s',
				Tables::name( 'participants' ),
				$id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The participant projection could not be read safely.' );
			}
			throw new Domain_Error( 'Participant not found.', 404, 'not_found' );
		}
		$name = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
		return array(
			'id'          => (string) $row['id'],
			'groupId'     => (int) $row['group_id'],
			'displayName' => '' === $name ? 'Unnamed publisher' : $name,
		);
	}

	/**
	 * Persist one authorized participant update without revealing the record.
	 *
	 * The caller must require an authenticated browser session before invoking
	 * this helper. Keeping the persistence path separate lets a bulk request
	 * return only an aggregate count instead of decrypting and auditing every
	 * record as a reveal after it has already been updated.
	 *
	 * @param string                                                              $id             Validated participant identifier.
	 * @param array<string,mixed>                                                 $input          Candidate participant fields.
	 * @param array<string,mixed>|null                                            $authorized_row    Optional row already authorized by a single-record caller.
	 * @param array{primary:array<string,true>,assistant:array<string,true>}|null $leadership_refs   Complete live leadership references already locked by a bulk caller.
	 * @param bool                                                                $gender_kept       Whether gender may only be sent back unchanged (phones and the iPhone admin web app).
	 *
	 * @return array{old:int,new:int,availabilityRepaired:bool,privatePayloadReset:bool,territoryServantChanged:bool} Mutation summary.
	 * @throws Domain_Error When repair intent conflicts with the current record or requested move, or a kept gender would change.
	 */
	private static function update_row( string $id, array $input, ?array $authorized_row = null, ?array $leadership_refs = null, bool $gender_kept = false ): array {
		global $wpdb;
		$repair_availability         = array_key_exists( 'repairAvailability', $input )
			? Input::boolean( $input['repairAvailability'], 'repairAvailability' )
			: false;
		$allow_private_payload_reset = array_key_exists( 'resetUnreadablePrivatePayload', $input )
			? Input::boolean( $input['resetUnreadablePrivatePayload'], 'resetUnreadablePrivatePayload' )
			: false;
		if ( $allow_private_payload_reset && ! $repair_availability ) {
			throw new Domain_Error( 'Private-payload reset consent requires an availability repair request.' );
		}
		if ( $repair_availability && array_key_exists( 'awayPeriods', $input ) ) {
			throw new Domain_Error( 'Availability repair cannot also submit replacement away periods.' );
		}
		$row       = $authorized_row ?? self::row( $id );
		$old_group = (int) $row['group_id'];
		Security::require_group( $old_group, 'clm_manage_group_members' );
		$requested_group = array_key_exists( 'groupId', $input )
			? Input::integer( $input['groupId'], 1, PHP_INT_MAX, 'groupId' )
			: null;
		if ( null !== $requested_group ) {
			Security::require_group( $requested_group, 'clm_manage_group_members' );
		}
		$new_group                 = $old_group;
		$availability_repaired     = false;
		$private_payload_reset     = false;
		$territory_servant_changed = false;
		$needs_leadership_lock     = self::input_needs_leadership_group_lock( $input );
		$persist                   = static function () use ( $wpdb, $id, $input, $requested_group, $repair_availability, $allow_private_payload_reset, $needs_leadership_lock, $leadership_refs, $gender_kept, &$old_group, &$new_group, &$availability_repaired, &$private_payload_reset, &$territory_servant_changed ): void {
			$locked_leadership_refs = $leadership_refs;
			if ( $needs_leadership_lock && null === $locked_leadership_refs ) {
				$locked_leadership_refs = self::lock_live_group_leadership_collection();
			}
			if ( null !== $requested_group ) {
				Security::lock_active_group_for_write( $requested_group, 'clm_manage_group_members' );
			}
			$table  = Tables::name( 'participants' );
			$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
			if ( ! $locked ) {
				throw new Domain_Error( 'Participant not found.', 404, 'not_found' );
			}
			// Gender is changed only in WordPress. Older apps send the stored value
			// back with every edit, so that one is accepted and left as it is.
			if ( $gender_kept && array_key_exists( 'gender', $input ) ) {
				if ( ! is_string( $input['gender'] ) || (string) ( $locked['gender'] ?? '' ) !== $input['gender'] ) {
					throw new Domain_Error( 'Gender can only be changed in WordPress.', 403, 'gender_wordpress_only' );
				}
				unset( $input['gender'] );
			}
			$locked_group = (int) $locked['group_id'];
			$old_group    = $locked_group;
			Security::require_group( $locked_group, 'clm_manage_group_members' );
			$new_group = null !== $requested_group ? $requested_group : $locked_group;
			Security::require_group( $new_group, 'clm_manage_group_members' );
			if ( $repair_availability && $new_group !== $locked_group ) {
				throw new Domain_Error( 'Repair participant availability before moving the participant to another group.', 409, 'availability_repair_group_move' );
			}
			if ( $new_group !== $locked_group ) {
				if ( null === $locked_leadership_refs ) {
					throw new \LogicException( 'Participant leadership locks are required before a group move.' );
				}
				self::assert_group_move_is_safe( $id, $locked_leadership_refs );
			}

			// A form opened before the publisher added away dates in the app
			// must not remove them unseen: it sends the version it opened with.
			// A page from before plugin 0.1.177 sends none, so once the publisher
			// has dates from the app it must be reloaded before it can save them.
			if (
				array_key_exists( 'awayPeriods', $input )
				&& ! array_key_exists( 'expectedAwayPeriodsVersion', $input )
				&& self::has_app_added_away_periods( $locked )
			) {
				throw new Domain_Error(
					'The publisher has added away dates in the app, and this page is out of date. Reload the page, open the form again, and make your change again.',
					409,
					'away_periods_changed'
				);
			}
			if ( array_key_exists( 'awayPeriods', $input ) && array_key_exists( 'expectedAwayPeriodsVersion', $input ) ) {
				try {
					$current_away_version = self::away_periods_version( self::availability_from_row( $locked )[0] );
				} catch ( \RuntimeException ) {
					$current_away_version = null;
				}
				if ( ! is_string( $input['expectedAwayPeriodsVersion'] ) || $current_away_version !== $input['expectedAwayPeriodsVersion'] ) {
					throw new Domain_Error(
						'These away dates changed while the form was open; the publisher may have added some in the app. Close the form, open it again, and make your change again.',
						409,
						'away_periods_changed'
					);
				}
			}
			$data                      = self::validated( $input, false, $locked );
			$territory_servant_changed = array_key_exists( 'is_territory_servant', $data )
				&& (int) ( $locked['is_territory_servant'] ?? 0 ) !== (int) $data['is_territory_servant'];
			if ( self::input_loses_leadership_eligibility( $input ) ) {
				if ( null === $locked_leadership_refs ) {
					throw new \LogicException( 'Participant leadership locks are required before a status change.' );
				}
				self::assert_leadership_status_update_is_safe( $id, $input, $locked, $data, $locked_leadership_refs );
			}
			if ( array_key_exists( 'leave_date', $data ) && null !== $data['leave_date'] ) {
				self::assert_departure_assignments_reassigned( $id, (string) $data['leave_date'] );
			}
			$private_write      = $new_group !== $locked_group
				|| array_key_exists( 'notes', $input )
				|| array_key_exists( 'awayPeriods', $input )
				|| self::input_has_publisher_record( $input )
				|| $repair_availability;
			$effective_baptized = array_key_exists( 'is_baptized', $data )
				? 1 === (int) $data['is_baptized']
				: 1 === (int) ( $locked['is_baptized'] ?? 1 );
			if ( empty( $locked['private_payload_encrypted'] ) && ! $private_write ) {
				$legacy_availability_readable = true;
				try {
					self::availability_periods_from_row( $locked );
				} catch ( \RuntimeException ) {
					// Leave malformed legacy storage in place on unrelated edits. It
					// remains fail-closed and can be changed only through the explicit
					// repair path instead of being silently encrypted and discarded.
					$legacy_availability_readable = false;
				}
				if ( $legacy_availability_readable ) {
					$private_write = true;
				}
			}
			if ( $private_write ) {
				try {
					$current_private = self::private_from_row( $locked );
				} catch ( \RuntimeException | \JsonException $error ) {
					if ( ! $repair_availability ) {
						throw $error;
					}
					if ( ! $allow_private_payload_reset ) {
						throw new Domain_Error( 'The encrypted private payload is unreadable. Confirm the private-data reset and try again.', 409, 'private_payload_reset_confirmation_required' );
					}
					$current_private       = array(
						'notes'       => '',
						'awayPeriods' => array(),
					);
					$private_payload_reset = true;
				}

				if ( $repair_availability ) {
					if ( ! $private_payload_reset ) {
						$availability_invalid = false;
						try {
							self::validate_availability_periods( $current_private['awayPeriods'] ?? null );
						} catch ( \RuntimeException ) {
							$availability_invalid = true;
						}
						if ( ! $availability_invalid ) {
							throw new Domain_Error( 'Participant availability is already readable and does not need repair.', 409, 'availability_repair_not_needed' );
						}
						$current_private['awayPeriods'] = array();
					}
					$availability_repaired = true;
				}

				$private = self::private_values( $input, $current_private );
				self::assert_baptism_consistent( $private, $effective_baptized );
				$data['private_payload_encrypted'] = Security::encrypt_json( $private, 'participant.private', $id, $new_group );
				$data['notes']                     = null;
				$data['away_periods']              = null;
			} elseif ( ! empty( $locked['private_payload_encrypted'] ) ) {
				$data['notes']        = null;
				$data['away_periods'] = null;
				if ( ! $effective_baptized ) {
					// Unmarking baptism without touching private fields must still
					// not leave a recorded baptism date behind. An unreadable
					// payload cannot hold a checkable date, so it is left alone.
					try {
						$recorded = self::private_from_row( $locked );
					} catch ( \RuntimeException | \JsonException ) {
						$recorded = null;
					}
					if ( is_array( $recorded ) ) {
						self::assert_baptism_consistent( $recorded, false );
					}
				}
			}
			$data['group_id']   = $new_group;
			$data['updated_at'] = Input::now();
			Db::assert_write( $wpdb->update( $table, $data, array( 'id' => $id ) ) );
			if ( self::may_end_public_witnessing( $locked, $data ) ) {
				Public_Witnessing::end_unentitled( $id );
			}
			// A future departure date must not disconnect the phone immediately:
			// `leave_date` is the inclusive last day, so the device stays valid
			// through it and revocation starts the day after, matching the
			// per-request `leave_date >= today` grace check, both in site time.
			$today               = current_datetime()->format( 'Y-m-d' );
			$leave_now           = $data['leave_date'] ?? null;
			$leave_was_effective = isset( $locked['leave_date'] )
				&& is_string( $locked['leave_date'] )
				&& $locked['leave_date'] < $today;
			$departure_effective = is_string( $leave_now )
				&& $leave_now < $today
				&& ! $leave_was_effective;
			if ( ( isset( $data['active'] ) && 0 === (int) $data['active'] ) || $departure_effective ) {
				\CLM\OverseerSuite\Mobile::revoke_participant_devices( $id );
				// Someone who has left drops out of the chairman and CBS rotations in
				// the same transaction; a future last day is handled by the daily job.
				Settings::remove_from_rotations( array( $id ), 'participant_departure' );
			}
		};
		if ( Db::in_transaction() ) {
			$persist();
		} else {
			Db::transaction( $persist );
		}
		return array(
			'old'                     => $old_group,
			'new'                     => $new_group,
			'availabilityRepaired'    => $availability_repaired,
			'privatePayloadReset'     => $private_payload_reset,
			'territoryServantChanged' => $territory_servant_changed,
		);
	}

	/**
	 * Whether an update must lock the complete group collection before participants.
	 *
	 * Group moves always need leadership references. Status edits need them only
	 * when a submitted value can reduce eligibility.
	 *
	 * @param array<string,mixed> $input Candidate API fields.
	 * @throws Domain_Error When a submitted status value is not boolean.
	 */
	private static function input_needs_leadership_group_lock( array $input ): bool {
		return array_key_exists( 'groupId', $input ) || self::input_loses_leadership_eligibility( $input );
	}

	/**
	 * Whether submitted status fields can reduce leadership eligibility.
	 *
	 * @param array<string,mixed> $input Candidate API fields.
	 * @throws Domain_Error When a submitted status value is not boolean.
	 */
	private static function input_loses_leadership_eligibility( array $input ): bool {
		foreach ( array( 'active', 'isElder', 'isMinisterialServant' ) as $field ) {
			if ( array_key_exists( $field, $input ) && ! Input::boolean( $input[ $field ], $field ) ) {
				return true;
			}
		}
		if ( array_key_exists( 'leaveDate', $input ) && null !== Input::date( $input['leaveDate'], 'leaveDate', true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Lock and index the complete non-retired group leadership collection.
	 *
	 * This is acquired in numeric group order before any participant row. Group
	 * management uses the same group-to-participant order, avoiding a lock cycle.
	 *
	 * @return array{primary:array<string,true>,assistant:array<string,true>}
	 * @throws \RuntimeException When the complete bounded collection cannot be locked.
	 */
	private static function lock_live_group_leadership_collection(): array {
		global $wpdb;
		$limit = self::LEADERSHIP_GROUP_LOCK_LIMIT + 1;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,primary_participant_id,assistant_participant_id FROM %i WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY id LIMIT %d FOR UPDATE',
				Tables::name( 'groups' ),
				$limit
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::LEADERSHIP_GROUP_LOCK_LIMIT ) {
			throw new \RuntimeException( 'Group leadership references could not be locked within their safe limit.' );
		}
		$references = array(
			'primary'   => array(),
			'assistant' => array(),
		);
		foreach ( $rows as $row ) {
			foreach ( array(
				'primary'   => 'primary_participant_id',
				'assistant' => 'assistant_participant_id',
			) as $role => $column ) {
				$value = $row[ $column ] ?? null;
				if ( is_string( $value ) && '' !== $value ) {
					$references[ $role ][ Input::id( $value, 'group leadership participant id' ) ] = true;
				}
			}
		}
		return $references;
	}

	/**
	 * Prevent a status change from leaving an established group with ineligible leadership.
	 *
	 * The participant row is already locked by the caller. Group references are
	 * locked before the participant write so a concurrent leadership edit cannot
	 * make the validation stale. Both a primary overseer and an assistant must
	 * remain active and be either an elder or ministerial servant.
	 *
	 * @param string                                                         $id      Participant identifier.
	 * @param array<string,mixed>                                            $input   Candidate API fields.
	 * @param array<string,mixed>                                            $current Locked participant row.
	 * @param array<string,mixed>                                            $data    Validated database-column changes.
	 * @param array{primary:array<string,true>,assistant:array<string,true>} $references Complete locked leadership references.
	 * @throws Domain_Error When the status change would invalidate group leadership.
	 */
	private static function assert_leadership_status_update_is_safe( string $id, array $input, array $current, array $data, array $references ): void {
		$deactivating = array_key_exists( 'active', $input ) && 0 === (int) ( $data['active'] ?? 1 );
		$losing_elder = array_key_exists( 'isElder', $input ) && 0 === (int) ( $data['is_elder'] ?? 1 );
		$losing_ms    = array_key_exists( 'isMinisterialServant', $input ) && 0 === (int) ( $data['is_ministerial_servant'] ?? 1 );
		$departing    = array_key_exists( 'leaveDate', $input ) && null !== ( $data['leave_date'] ?? null );
		if ( ! $deactivating && ! $losing_elder && ! $losing_ms && ! $departing ) {
			return;
		}

		$active = array_key_exists( 'active', $data )
			? 1 === (int) $data['active']
			: 1 === (int) ( $current['active'] ?? 0 );
		$elder  = array_key_exists( 'is_elder', $data )
			? 1 === (int) $data['is_elder']
			: 1 === (int) ( $current['is_elder'] ?? 0 );
		$ms     = array_key_exists( 'is_ministerial_servant', $data )
			? 1 === (int) $data['is_ministerial_servant']
			: 1 === (int) ( $current['is_ministerial_servant'] ?? 0 );

		if ( ( ! $active || ( ! $elder && ! $ms ) || $departing ) && isset( $references['primary'][ $id ] ) ) {
			throw new Domain_Error(
				'Choose a different group overseer before deactivating, demoting, or recording a departure for this participant.',
				409,
				'participant_is_group_primary'
			);
		}
		if ( ( ! $active || ( ! $elder && ! $ms ) || $departing ) && isset( $references['assistant'][ $id ] ) ) {
			throw new Domain_Error(
				'Choose a different group assistant before deactivating, demoting, or recording a departure for this participant.',
				409,
				'participant_is_group_assistant'
			);
		}
	}

	/**
	 * Refuse a last day before the first one.
	 *
	 * @param string|null $join  First day (YYYY-MM-DD), if known.
	 * @param string|null $leave Last day (YYYY-MM-DD), if any.
	 * @return void
	 * @throws Domain_Error When the last day is before the first one.
	 */
	private static function require_joined_before_leaving( ?string $join, ?string $leave ): void {
		if ( null !== $join && null !== $leave && $join > $leave ) {
			throw new Domain_Error( 'A participant cannot leave before they join.' );
		}
	}

	/**
	 * What still has to be done before and after one publisher leaves.
	 *
	 * `blockers` are the duties update() refuses a departure for, read in the
	 * same way. `reminders` never refuse it: see Move_Out.
	 *
	 * @param string      $id         Participant identifier.
	 * @param string|null $leave_date Last day in the congregation (YYYY-MM-DD), today when left out.
	 * @return array<string,mixed> Readiness payload.
	 * @throws Domain_Error When the participant is missing or outside the caller's groups, or the date is invalid.
	 * @throws \RuntimeException When a duty that refuses the departure cannot be checked.
	 */
	public static function departure_readiness( string $id, ?string $leave_date = null ): array {
		$id  = Input::id( $id, 'participantId' );
		$row = self::row( $id );
		Security::require_group( (int) $row['group_id'], 'clm_manage_group_members' );

		$last_day = null === $leave_date || '' === trim( $leave_date )
			? Input::today()
			: (string) Input::date( $leave_date, 'leaveDate', false );
		// As when the departure is saved, so that the list never promises what is then refused.
		self::require_joined_before_leaving( $row['join_date'], $last_day );
		$blockers = array_merge(
			self::departure_leadership_blockers( $id ),
			self::collect_departure_duty_blockers( $id, $last_day, false )
		);

		return array(
			'participantId' => $id,
			'leaveDate'     => $last_day,
			'leaveDateText' => Support_Digests::format_date( $last_day ),
			'canDepart'     => array() === $blockers,
			'blockers'      => $blockers,
			'reminders'     => Move_Out::reminders( $row, $last_day ),
			's21'           => Move_Out::s21( $id, $last_day ),
		);
	}

	/**
	 * Collect active group overseer or assistant roles held by the participant.
	 *
	 * @param string $id Participant identifier.
	 * @return list<array<string,mixed>> Leadership blockers.
	 * @throws \RuntimeException When live groups cannot be read safely.
	 */
	private static function departure_leadership_blockers( string $id ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,label,primary_participant_id,assistant_participant_id
				 FROM %i
				 WHERE deleted_at IS NULL AND merged_into_group_id IS NULL
				   AND (primary_participant_id = %s OR assistant_participant_id = %s)
				 ORDER BY id LIMIT %d',
				Tables::name( 'groups' ),
				$id,
				$id,
				self::LEADERSHIP_GROUP_LOCK_LIMIT
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Group leadership references could not be checked before recording departure.' );
		}
		$blockers = array();
		foreach ( $rows as $row ) {
			$gid   = (int) ( $row['id'] ?? 0 );
			$label = is_string( $row['label'] ?? null ) && '' !== trim( (string) $row['label'] )
				? trim( (string) $row['label'] )
				: sprintf( 'Group %d', $gid );
			if ( (string) ( $row['primary_participant_id'] ?? '' ) === $id ) {
				$blockers[] = array(
					'kind'          => 'group_leadership',
					'role'          => 'primary',
					'date'          => null,
					'formattedDate' => null,
					'label'         => sprintf( 'Group overseer — %s', $label ),
					'linkLabel'     => 'Open groups',
					'routeKey'      => 'groups',
				);
			}
			if ( (string) ( $row['assistant_participant_id'] ?? '' ) === $id ) {
				$blockers[] = array(
					'kind'          => 'group_leadership',
					'role'          => 'assistant',
					'date'          => null,
					'formattedDate' => null,
					'label'         => sprintf( 'Group assistant — %s', $label ),
					'linkLabel'     => 'Open groups',
					'routeKey'      => 'groups',
				);
			}
		}
		return $blockers;
	}

	/**
	 * Prevent a recorded departure from leaving future operational duties behind.
	 *
	 * Historical assignments remain untouched. The caller holds the shared access
	 * and event locks plus the participant row, matching every cooperating duty
	 * writer's lock order. Reads are bounded and fail closed when absence cannot
	 * be proven.
	 *
	 * @param string $id         Participant identifier.
	 * @param string $leave_date Last day in the congregation, inclusive.
	 * @throws Domain_Error When a future duty remains. A duty that cannot be checked throws a RuntimeException.
	 */
	private static function assert_departure_assignments_reassigned( string $id, string $leave_date ): void {
		$blockers = self::collect_departure_duty_blockers( $id, $leave_date, true );
		if ( array() === $blockers ) {
			return;
		}
		$only_hospitality = true;
		foreach ( $blockers as $blocker ) {
			if ( 'visiting_speaker_hospitality' !== ( $blocker['kind'] ?? '' ) ) {
				$only_hospitality = false;
				break;
			}
		}
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
		if ( $only_hospitality ) {
			$first_date = (string) ( $blockers[0]['date'] ?? '' );
			throw new Domain_Error(
				sprintf( 'This participant is hosting the visiting speaker on %s. Choose another hospitality host for that public talk, or Unassigned, before recording departure.', Support_Digests::format_date( $first_date ) ),
				409,
				'participant_has_future_assignments',
				array( 'blockers' => $blockers )
			);
		}
		$summary_labels = array_slice(
			array_map( static fn( array $b ): string => (string) ( $b['label'] ?? '' ), $blockers ),
			0,
			5
		);
		$suffix         = count( $blockers ) > 5 ? sprintf( ' (+%d more)', count( $blockers ) - 5 ) : '';
		throw new Domain_Error(
			'Reassign every meeting, support-roster, service-schedule, and public-talk duty after this participant’s last day before recording departure: ' . implode( '; ', $summary_labels ) . $suffix . '.',
			409,
			'participant_has_future_assignments',
			array( 'blockers' => $blockers )
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Collect all future operational duty blockers after a candidate last day.
	 *
	 * When `$lock` is true, every query acquires `FOR UPDATE` locks in the exact
	 * lock order required by `assert_departure_assignments_reassigned()`.
	 *
	 * @param string $id         Participant identifier.
	 * @param string $leave_date Last day in the congregation, inclusive.
	 * @param bool   $lock       Whether to lock rows FOR UPDATE.
	 * @return list<array<string,mixed>> Itemized future duty blockers sorted by date.
	 * @throws \RuntimeException When a duty check fails or exceeds its safe bound.
	 */
	private static function collect_departure_duty_blockers( string $id, string $leave_date, bool $lock ): array {
		global $wpdb;
		$year       = (int) substr( $leave_date, 0, 4 );
		$month      = (int) substr( $leave_date, 5, 2 );
		$scan_year  = $year;
		$scan_month = $month - 1;
		if ( 0 === $scan_month ) {
			$scan_month = 12;
			--$scan_year;
		}
		$limit    = self::DEPARTURE_ASSIGNMENT_LIMIT + 1;
		$lock_sql = $lock ? ' FOR UPDATE' : '';
		$blockers = array();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Each query below appends only the fixed literal $lock_sql (' FOR UPDATE' or '') before $wpdb->prepare().
		$meeting_sql  = 'SELECT a.id,p.title,w.id AS week_id,w.week_date,w.month,w.year
				 FROM %i a
				 INNER JOIN %i p ON p.id = a.meeting_part_id
				 INNER JOIN %i w ON w.id = p.meeting_week_id
				 WHERE a.participant_id = %s
				   AND (w.year > %d OR (w.year = %d AND w.month >= %d))
				 ORDER BY w.year,w.month,BINARY w.id,BINARY a.id LIMIT %d' . $lock_sql;
		$meeting_rows = self::departure_assignment_rows(
			$wpdb->prepare(
				$meeting_sql,
				Tables::name( 'assignments' ),
				Tables::name( 'meeting_parts' ),
				Tables::name( 'meeting_weeks' ),
				$id,
				$scan_year,
				$scan_year,
				$scan_month,
				$limit
			),
			'Meeting assignments could not be checked before recording departure.'
		);

		$support_sql  = 'SELECT a.id,a.role,w.id AS week_id,w.week_date,w.month,w.year
				 FROM %i a
				 INNER JOIN %i w ON w.id = a.meeting_week_id
				 WHERE a.participant_id = %s
				   AND (w.year > %d OR (w.year = %d AND w.month >= %d))
				 ORDER BY w.year,w.month,BINARY w.id,BINARY a.id LIMIT %d' . $lock_sql;
		$support_rows = self::departure_assignment_rows(
			$wpdb->prepare(
				$support_sql,
				Tables::name( 'support_assignments' ),
				Tables::name( 'meeting_weeks' ),
				$id,
				$scan_year,
				$scan_year,
				$scan_month,
				$limit
			),
			'Support-roster assignments could not be checked before recording departure.'
		);

		$week_calendars = self::departure_week_calendars( $meeting_rows, $support_rows );

		foreach ( $meeting_rows as $index => $row ) {
			$calendar = $week_calendars['meeting'][ $index ];
			if ( is_string( $calendar['effectiveMeeting'] ) && $calendar['effectiveMeeting'] > $leave_date ) {
				$date       = $calendar['effectiveMeeting'];
				$formatted  = Support_Digests::format_date( $date );
				$part_title = trim( (string) ( $row['title'] ?? '' ) );
				$label      = '' !== $part_title
					? sprintf( 'Midweek meeting part — %s (%s)', $formatted, $part_title )
					: sprintf( 'Midweek meeting part — %s', $formatted );
				$blockers[] = array(
					'kind'          => 'meeting_part',
					'date'          => $date,
					'formattedDate' => $formatted,
					'label'         => $label,
					'detail'        => $part_title,
					'linkLabel'     => 'Open schedule',
					'routeKey'      => 'schedule',
				);
			}
		}

		foreach ( $support_rows as $index => $row ) {
			$calendar   = $week_calendars['support'][ $index ];
			$role       = (string) ( $row['role'] ?? '' );
			$role_def   = Support_Roles::definition( $role );
			$role_label = is_array( $role_def ) && '' !== trim( (string) ( $role_def['label'] ?? '' ) )
				? trim( (string) $role_def['label'] )
				: $role;
			if ( Support_Roles::applies_to( $role, 'midweek' ) && is_string( $calendar['effectiveMeeting'] ) && $calendar['effectiveMeeting'] > $leave_date ) {
				$date       = $calendar['effectiveMeeting'];
				$formatted  = Support_Digests::format_date( $date );
				$blockers[] = array(
					'kind'          => 'support_role',
					'date'          => $date,
					'formattedDate' => $formatted,
					'label'         => sprintf( 'Support roster — %s (%s)', $formatted, $role_label ),
					'detail'        => $role_label,
					'linkLabel'     => 'Open support roster',
					'routeKey'      => 'support',
				);
			}
			if ( Support_Roles::applies_to( $role, 'weekend' ) && ! $calendar['weekendCancelled'] && is_string( $calendar['weekend'] ) && $calendar['weekend'] > $leave_date ) {
				$date       = $calendar['weekend'];
				$formatted  = Support_Digests::format_date( $date );
				$blockers[] = array(
					'kind'          => 'support_role',
					'date'          => $date,
					'formattedDate' => $formatted,
					'label'         => sprintf( 'Support roster — %s (%s)', $formatted, $role_label ),
					'detail'        => $role_label,
					'linkLabel'     => 'Open support roster',
					'routeKey'      => 'support',
				);
			}
		}

		$service_sql   = 'SELECT id,kind,slot_key,assignment_date
				 FROM %i
				 WHERE participant_id = %s AND assignment_date > %s
				 ORDER BY assignment_date ASC,BINARY id ASC LIMIT %d' . $lock_sql;
		$service_rows  = self::departure_assignment_rows(
			$wpdb->prepare(
				$service_sql,
				Tables::name( 'service_schedule_assignments' ),
				$id,
				$leave_date,
				$limit
			),
			'Service-schedule assignments could not be checked before recording departure.'
		);
		$service_kinds = Congregation_Profile::service_schedule_kinds();
		foreach ( $service_rows as $row ) {
			$date       = (string) ( $row['assignment_date'] ?? '' );
			$formatted  = '' !== $date ? Support_Digests::format_date( $date ) : '';
			$kind       = (string) ( $row['kind'] ?? '' );
			$kind_label = is_array( $service_kinds[ $kind ] ?? null ) ? (string) ( $service_kinds[ $kind ]['label'] ?? $kind ) : $kind;
			$label      = '' !== $formatted
				? sprintf( 'Service schedule — %s (%s)', $formatted, $kind_label )
				: sprintf( 'Service schedule (%s)', $kind_label );
			$blockers[] = array(
				'kind'          => 'service_schedule',
				'date'          => '' !== $date ? $date : null,
				'formattedDate' => '' !== $formatted ? $formatted : null,
				'label'         => $label,
				'detail'        => $kind_label,
				'linkLabel'     => 'Open service schedule',
				'routeKey'      => 'service-schedule',
			);
		}

		$talk_sql  = 'SELECT id,date,speaker_participant_id,chairman_participant_id,watchtower_reader_participant_id,opening_prayer_participant_id,closing_prayer_participant_id
				 FROM %i
				 WHERE date > %s AND status <> %s
				   AND (speaker_participant_id = %s OR chairman_participant_id = %s OR watchtower_reader_participant_id = %s
				     OR opening_prayer_participant_id = %s OR closing_prayer_participant_id = %s)
				 ORDER BY date ASC,BINARY id ASC LIMIT %d' . $lock_sql;
		$talk_rows = self::departure_assignment_rows(
			$wpdb->prepare(
				$talk_sql,
				Tables::name( 'public_talks' ),
				$leave_date,
				'cancelled',
				$id,
				$id,
				$id,
				$id,
				$id,
				$limit
			),
			'Public-talk assignments could not be checked before recording departure.'
		);
		foreach ( $talk_rows as $row ) {
			$date      = (string) ( $row['date'] ?? '' );
			$formatted = '' !== $date ? Support_Digests::format_date( $date ) : '';
			$roles     = array();
			if ( (string) ( $row['speaker_participant_id'] ?? '' ) === $id ) {
				$roles[] = 'Public talk speaker';
			}
			if ( (string) ( $row['chairman_participant_id'] ?? '' ) === $id ) {
				$roles[] = 'Weekend chairman';
			}
			if ( (string) ( $row['watchtower_reader_participant_id'] ?? '' ) === $id ) {
				$roles[] = 'Watchtower reader';
			}
			if ( (string) ( $row['opening_prayer_participant_id'] ?? '' ) === $id ) {
				$roles[] = 'Opening prayer at the branch programme';
			}
			if ( (string) ( $row['closing_prayer_participant_id'] ?? '' ) === $id ) {
				$roles[] = 'Closing prayer at the branch programme';
			}
			if ( array() === $roles ) {
				$roles[] = 'Public talk duty';
			}
			foreach ( $roles as $role_label ) {
				$label      = '' !== $formatted
					? sprintf( '%s — %s', $role_label, $formatted )
					: $role_label;
				$blockers[] = array(
					'kind'          => 'public_talk',
					'date'          => '' !== $date ? $date : null,
					'formattedDate' => '' !== $formatted ? $formatted : null,
					'label'         => $label,
					'detail'        => $role_label,
					'linkLabel'     => 'Open public talks',
					'routeKey'      => 'talks',
				);
			}
		}

		// STRAIGHT_JOIN locks the talk before its host, as an offer, a withdrawal and a coordinator's save do.
		$host_sql  = 'SELECT talk.date FROM %i talk
				 STRAIGHT_JOIN %i host ON host.talk_id = talk.id
				 WHERE host.participant_id = %s AND talk.date > %s AND talk.date >= %s AND talk.status <> %s AND talk.is_local = 0
				 ORDER BY talk.date ASC LIMIT %d' . $lock_sql;
		$host_rows = self::departure_assignment_rows(
			$wpdb->prepare(
				$host_sql,
				Tables::name( 'public_talks' ),
				Tables::name( 'public_talk_hosts' ),
				$id,
				$leave_date,
				Input::today(),
				'cancelled',
				$limit
			),
			'Hospitality for visiting speakers could not be checked before recording departure.'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $host_rows as $row ) {
			$date       = (string) ( $row['date'] ?? '' );
			$formatted  = '' !== $date ? Support_Digests::format_date( $date ) : '';
			$blockers[] = array(
				'kind'          => 'visiting_speaker_hospitality',
				'date'          => '' !== $date ? $date : null,
				'formattedDate' => '' !== $formatted ? $formatted : null,
				'label'         => '' !== $formatted
					? sprintf( 'Visiting speaker hospitality — %s', $formatted )
					: 'Visiting speaker hospitality',
				'detail'        => 'Visiting speaker hospitality',
				'linkLabel'     => 'Open public talks',
				'routeKey'      => 'talks',
			);
		}

		usort(
			$blockers,
			static function ( array $a, array $b ): int {
				$da = is_string( $a['date'] ?? null ) ? (string) $a['date'] : '9999-12-31';
				$db = is_string( $b['date'] ?? null ) ? (string) $b['date'] : '9999-12-31';
				return $da <=> $db;
			}
		);

		return $blockers;
	}

	/**
	 * Run one already-prepared, bounded departure-duty query.
	 *
	 * @param string $query   Prepared authoritative query.
	 * @param string $message Fixed failure message.
	 * @return list<array<string,mixed>> Duty rows.
	 * @throws \RuntimeException When the read fails or exceeds its safe bound.
	 */
	private static function departure_assignment_rows( string $query, string $message ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The private caller prepares every query immediately before passing it here.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal caller message is returned as REST error text.
			throw new \RuntimeException( $message );
		}
		if ( count( $rows ) > self::DEPARTURE_ASSIGNMENT_LIMIT ) {
			throw new \RuntimeException( 'Too many participant duties exist to verify departure safely.' );
		}
		return $rows;
	}

	/**
	 * Resolve all assigned meeting and support weeks to their event-aware operational calendars in one batch.
	 *
	 * @param list<array<string,mixed>> $meeting_rows Assigned midweek meeting rows.
	 * @param list<array<string,mixed>> $support_rows Assigned support-roster rows.
	 * @return array{
	 *   meeting:array<int,array<string,mixed>>,
	 *   support:array<int,array<string,mixed>>
	 * } Operational calendar states indexed to match each input list.
	 * @throws \RuntimeException When any stored week cannot be resolved or events cannot be read safely.
	 */
	private static function departure_week_calendars( array $meeting_rows, array $support_rows ): array {
		$dates_by_start = array();
		$meeting_starts = array();
		foreach ( $meeting_rows as $index => $row ) {
			$dates = Support_Digests::resolved_dates( $row );
			if ( null === $dates ) {
				throw new \RuntimeException( 'An assigned meeting week could not be resolved before recording departure.' );
			}
			$start                    = $dates['start'];
			$meeting_starts[ $index ] = $start;
			if ( ! isset( $dates_by_start[ $start ] ) ) {
				$dates_by_start[ $start ] = $dates;
			}
		}

		$support_starts = array();
		foreach ( $support_rows as $index => $row ) {
			$dates = Support_Digests::resolved_dates( $row );
			if ( null === $dates ) {
				throw new \RuntimeException( 'An assigned meeting week could not be resolved before recording departure.' );
			}
			$start                    = $dates['start'];
			$support_starts[ $index ] = $start;
			if ( ! isset( $dates_by_start[ $start ] ) ) {
				$dates_by_start[ $start ] = $dates;
			}
		}

		if ( array() === $dates_by_start ) {
			return array(
				'meeting' => array(),
				'support' => array(),
			);
		}

		$states            = Support_Digests::operational_week_states( $dates_by_start );
		$meeting_calendars = array();
		foreach ( $meeting_starts as $index => $start ) {
			$meeting_calendars[ $index ] = $states[ $start ];
		}
		$support_calendars = array();
		foreach ( $support_starts as $index => $start ) {
			$support_calendars[ $index ] = $states[ $start ];
		}

		return array(
			'meeting' => $meeting_calendars,
			'support' => $support_calendars,
		);
	}

	/**
	 * Group-bound history cannot be reassigned implicitly. The locking reads are
	 * performed while the participant row is locked so cooperating writers
	 * cannot create a stale old-group record during a move.
	 *
	 * @param string                                                         $id         Participant identifier.
	 * @param array{primary:array<string,true>,assistant:array<string,true>} $references Complete locked leadership references.
	 *
	 * @throws Domain_Error When group-bound history prevents a move.
	 */
	private static function assert_group_move_is_safe( string $id, array $references ): void {
		$members = Tables::name( 'emergency_family_members' );
		if ( self::locked_reference_exists( $members, 'participant_id', $id ) ) {
			throw new Domain_Error(
				'Remove the participant from their emergency family before moving groups.',
				409,
				'emergency_family_membership'
			);
		}

		$history_references = array(
			array( 'field_service_reports', 'participant_id' ),
			array( 'assignments', 'participant_id' ),
			array( 'support_assignments', 'participant_id' ),
			array( 'service_schedule_assignments', 'participant_id' ),
			array( 'public_talks', 'speaker_participant_id' ),
			array( 'public_talks', 'chairman_participant_id' ),
			array( 'public_talks', 'watchtower_reader_participant_id' ),
			array( 'public_talks', 'opening_prayer_participant_id' ),
			array( 'public_talks', 'closing_prayer_participant_id' ),
			array( 'user_links', 'participant_id' ),
		);
		foreach ( $history_references as [$suffix, $column] ) {
			$table = Tables::name( $suffix );
			if ( self::locked_reference_exists( $table, $column, $id ) ) {
				throw new Domain_Error(
					'Participant group cannot change while group-bound report or assignment history exists.',
					409,
					'participant_has_history'
				);
			}
		}

		if ( isset( $references['primary'][ $id ] ) ) {
			throw new Domain_Error(
				'Choose a different group overseer before moving this person.',
				409,
				'participant_is_group_primary'
			);
		}
		if ( isset( $references['assistant'][ $id ] ) ) {
			throw new Domain_Error(
				'Choose a different group assistant before moving this person.',
				409,
				'participant_is_group_assistant'
			);
		}
	}

	/**
	 * Check one authoritative participant reference while holding its row lock.
	 *
	 * @param string $table  Internally resolved table identifier.
	 * @param string $column Internally allowlisted participant-reference column.
	 * @param string $id     Participant identifier.
	 * @throws \RuntimeException When reference absence cannot be proven.
	 */
	private static function locked_reference_exists( string $table, string $column, string $id ): bool {
		global $wpdb;

		Db::clear_error();
		// The referencing column itself is selected, so a table without an id
		// column (field_service_meeting_rotations) is checked the same way.
		$reference = $wpdb->get_var(
			$wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %s LIMIT 1 FOR UPDATE', $column, $table, $column, $id )
		);
		if ( Db::has_error() || false === $reference ) {
			throw new \RuntimeException( 'Participant references could not be verified safely.' );
		}
		return null !== $reference;
	}

	/**
	 * Delete a participant only when no history-bearing reference remains.
	 *
	 * @param string $id Participant identifier.
	 */
	public static function delete( string $id ): void {
		$id       = Input::id( $id );
		$row      = self::row( $id );
		$group_id = (int) $row['group_id'];
		Security::require_group( $group_id, 'clm_manage_group_members' );
		Security::require_browser_session();
		// Serialize participant mutations with support-digest snapshot/send so a
		// delete cannot interleave between a digest snapshot and its mail handoff.
		$result = \CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $id, $row ): array {
				Security::require_fresh_cap( \CLM\OverseerSuite\Capabilities::MANAGE_GROUP_MEMBERS );
				Security::require_browser_session();
				return \CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $id, $row ): array {
						Security::require_browser_session();
						return Db::transaction(
							static function () use ( $id, $row ): array {
								$leadership_refs = self::lock_live_group_leadership_collection();
								return self::delete_row( $id, $row, $leadership_refs );
							}
						);
					}
				);
			}
		);
		Security::audit(
			'participant.delete',
			'participant',
			$id,
			$result['groupId'],
			'success',
			array(
				'revision_count' => count( $result['scheduleRevisionIdsScrubbed'] )
					+ count( $result['supportRevisionIdsScrubbed'] )
					+ count( $result['serviceScheduleRevisionIdsScrubbed'] ),
			)
		);
	}

	/**
	 * Delete one authorized participant without writing an individual audit.
	 *
	 * The caller must require an authenticated browser session. Public
	 * single-record deletion writes its audit after this helper returns, while
	 * bulk deletion writes one mandatory privacy-safe aggregate audit in the
	 * outer transaction.
	 *
	 * @param string                                                         $id             Validated participant identifier.
	 * @param array<string,mixed>|null                                       $authorized_row Optional row already authorized by a single-record caller.
	 * @param array{primary:array<string,true>,assistant:array<string,true>} $leadership_refs Complete leadership references locked before any participant.
	 *
	 * @return array{
	 *   groupId:int,
	 *   scheduleRevisionIdsScrubbed:list<string>,
	 *   supportRevisionIdsScrubbed:list<string>,
	 *   serviceScheduleRevisionIdsScrubbed:list<string>
	 * } Deletion summary.
	 */
	private static function delete_row( string $id, ?array $authorized_row, array $leadership_refs ): array {
		global $wpdb;
		$row                                    = $authorized_row ?? self::row( $id );
		$group_id                               = (int) $row['group_id'];
		$schedule_revision_ids_scrubbed         = array();
		$support_revision_ids_scrubbed          = array();
		$service_schedule_revision_ids_scrubbed = array();
		Security::require_group( $group_id, 'clm_manage_group_members' );
		$persist = static function () use ( $wpdb, $id, $leadership_refs, &$group_id, &$schedule_revision_ids_scrubbed, &$support_revision_ids_scrubbed, &$service_schedule_revision_ids_scrubbed ): void {
			$participant_table = Tables::name( 'participants' );
			$locked            = $wpdb->get_row(
				$wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s FOR UPDATE', $participant_table, $id ),
				ARRAY_A
			);
			if ( ! $locked ) {
				throw new Domain_Error( 'Participant not found.', 404, 'not_found' );
			}
			$group_id = (int) $locked['group_id'];
			Security::require_group( $group_id, 'clm_manage_group_members' );

			// History-bearing records intentionally block hard deletion. Deactivate
			// first or use the audited privacy-erasure workflow. Other references
			// also block deletion so no family, talk, group, or account is orphaned.
			$references = array(
				array( 'assignments', 'participant_id' ),
				array( 'support_assignments', 'participant_id' ),
				array( 'service_schedule_assignments', 'participant_id' ),
				array( 'field_service_reports', 'participant_id' ),
				array( 'emergency_family_members', 'participant_id' ),
				array( 'public_talks', 'speaker_participant_id' ),
				array( 'public_talks', 'chairman_participant_id' ),
				array( 'public_talks', 'watchtower_reader_participant_id' ),
				array( 'public_talks', 'opening_prayer_participant_id' ),
				array( 'public_talks', 'closing_prayer_participant_id' ),
				array( 'public_talk_away', 'participant_id' ),
				array( 'field_service_meeting_arrangements', 'conductor_participant_id' ),
				array( 'field_service_meeting_occurrences', 'conductor_participant_id' ),
				array( 'field_service_meeting_rotations', 'participant_id' ),
				array( 'shepherding_calls', 'household_participant_id' ),
				array( 'shepherding_call_households', 'participant_id' ),
				array( 'shepherding_call_visitors', 'participant_id' ),
				array( 'user_links', 'participant_id' ),
				// A territory card held, now or before, is on the S-13 record.
				array( 'territory_assignments', 'participant_id' ),
			);
			foreach ( $references as [$suffix, $column] ) {
				$table = Tables::name( $suffix );
				if ( self::locked_reference_exists( $table, $column, $id ) ) {
					throw new Domain_Error( 'Participant has history; deactivate or process a privacy request instead.', 409, 'participant_has_history' );
				}
			}
			if ( isset( $leadership_refs['primary'][ $id ] ) || isset( $leadership_refs['assistant'][ $id ] ) ) {
				throw new Domain_Error( 'Participant has history; deactivate or process a privacy request instead.', 409, 'participant_has_history' );
			}
			$schedule_revision_ids_scrubbed         = Schedule::scrub_participant_revisions_for_delete( $id );
			$support_revision_ids_scrubbed          = Support_Roster::scrub_participant_revisions_for_delete( $id );
			$service_schedule_revision_ids_scrubbed = Service_Schedule::scrub_participant_revisions_for_delete( $id );
			\CLM\OverseerSuite\Mobile::delete_participant_device_data( $id );
			Report_Delegates::delete_for_participant( $id );
			Public_Talk_Hospitality::delete_for_participant( $id );
			Public_Talk_Outlines::delete_for_participant( $id );
			Assignment_Notices::delete_for_participant( $id );
			Notifications::delete_for_participant( $id );
			// A record that a notice was read is not history that keeps a person.
			Privacy_Notice::delete_for_participant( $id );
			// A pioneer's own hours log and auxiliary pioneer applications go with the person.
			Pioneer_Hours::delete_for_participant( $id );
			Auxiliary_Pioneer::delete_for_participant( $id );
			// Which of their reports an S-1 counted; the numbers that were sent stay.
			Branch_Report::delete_for_participant( $id );
			Shepherding_Calls::remove_skip( $id );
			// Weekends he was to conduct show "Conductor needed".
			Watchtower_Conductors::release( $id );
			// What they wrote for the Notice Board goes; a notice that is up stays, under the name it has.
			Notice_Proposals::delete_for_participant( $id );
			Announcements::release_author( $id );
			Public_Witnessing::delete_for_participant( $id );
			Maintenance::delete_for_participant( $id );
			Field_Service::release_sender( $id );
			// Attendance they counted stays; only their name on it goes.
			Meeting_Attendance::release_counts( $id );
			// Their own requests for a territory card are not history that keeps a person.
			Db::assert_write( $wpdb->delete( Tables::name( 'territory_requests' ), array( 'participant_id' => $id ), array( '%s' ) ) );
			Settings::remove_from_rotations( array( $id ), 'participant_delete' );
			Db::assert_write( $wpdb->delete( $participant_table, array( 'id' => $id ), array( '%s' ) ) );
		};
		if ( Db::in_transaction() ) {
			$persist();
		} else {
			Db::transaction( $persist );
		}
		return array(
			'groupId'                            => $group_id,
			'scheduleRevisionIdsScrubbed'        => $schedule_revision_ids_scrubbed,
			'supportRevisionIdsScrubbed'         => $support_revision_ids_scrubbed,
			'serviceScheduleRevisionIdsScrubbed' => $service_schedule_revision_ids_scrubbed,
		);
	}

	/**
	 * Apply a bounded bulk participant update or deletion.
	 *
	 * @param array<string,mixed> $input Bulk operation request.
	 *
	 * @return array<string,int> Operation count keyed by outcome.
	 * @throws Domain_Error When the bulk request is empty or unsupported.
	 */
	public static function bulk( array $input ): array {
		Input::assert_exact_keys( $input, array( 'ids', 'operation', 'patch' ), 'bulk request' );
		$ids = Input::array( $input['ids'] ?? null, 200, 'ids' );
		if ( array() === $ids ) {
			throw new Domain_Error( 'ids must not be empty.' );
		}
		$ids = array_values( array_unique( array_map( static fn( mixed $id ): string => Input::id( $id ), $ids ) ) );
		sort( $ids, SORT_STRING );
		$operation = Input::enum( $input['operation'] ?? 'update', array( 'update', 'delete', 'confirm_group' ), 'operation' );
		if ( 'confirm_group' === $operation ) {
			if ( array_key_exists( 'patch', $input ) ) {
				throw new Domain_Error( 'Group confirmation does not accept a patch.' );
			}
			Security::require_browser_session();
			return Db::transaction(
				static function () use ( $ids ): array {
					$groups    = self::lock_participants_for_confirmation( $ids );
					$confirmed = Migration_State::confirm_participants( $ids );
					self::require_bulk_audit( 'confirm_group', $ids, $groups, $confirmed );
					return array( 'confirmed' => $confirmed );
				}
			);
		}
		if ( 'delete' === $operation ) {
			if ( array_key_exists( 'patch', $input ) ) {
				throw new Domain_Error( 'Bulk delete does not accept a patch.' );
			}
			Security::require_browser_session();
			return \CLM\OverseerSuite\Access::with_provisioning_lock(
				static function () use ( $ids ): array {
					Security::require_fresh_cap( \CLM\OverseerSuite\Capabilities::MANAGE_GROUP_MEMBERS );
					Security::require_browser_session();
					return \CLM\OverseerSuite\Support_Digest_Lock::with(
						static function () use ( $ids ): array {
							Security::require_browser_session();
							return Db::transaction(
								static function () use ( $ids ): array {
									$leadership_refs                        = self::lock_live_group_leadership_collection();
									$groups                                 = array();
									$schedule_revision_ids_scrubbed         = array();
									$support_revision_ids_scrubbed          = array();
									$service_schedule_revision_ids_scrubbed = array();
									foreach ( $ids as $id ) {
										$result   = self::delete_row( $id, null, $leadership_refs );
										$groups[] = $result['groupId'];
										foreach ( $result['scheduleRevisionIdsScrubbed'] as $revision_id ) {
											$schedule_revision_ids_scrubbed[ $revision_id ] = true;
										}
										foreach ( $result['supportRevisionIdsScrubbed'] as $revision_id ) {
											$support_revision_ids_scrubbed[ $revision_id ] = true;
										}
										foreach ( $result['serviceScheduleRevisionIdsScrubbed'] as $revision_id ) {
											$service_schedule_revision_ids_scrubbed[ $revision_id ] = true;
										}
									}
									self::require_bulk_audit(
										'delete',
										$ids,
										$groups,
										null,
										array(
											'revision_count' => count( $schedule_revision_ids_scrubbed )
												+ count( $support_revision_ids_scrubbed )
												+ count( $service_schedule_revision_ids_scrubbed ),
										)
									);
									return array( 'deleted' => count( $ids ) );
								}
							);
						}
					);
				}
			);
		}
		$patch = Input::object( $input['patch'] ?? null );
		Input::assert_exact_keys( $patch, array( 'active', 'groupId', 'isBaptized', 'isExcludedFromMeetingParts', 'recommendationPercentage' ), 'patch' );
		$allowed = array_intersect_key(
			$patch,
			array(
				'active'                     => true,
				'groupId'                    => true,
				'isBaptized'                 => true,
				'isExcludedFromMeetingParts' => true,
				'recommendationPercentage'   => true,
			)
		);
		if ( array() === $allowed ) {
			throw new Domain_Error( 'Bulk update supports only active, groupId, isBaptized, isExcludedFromMeetingParts, and recommendationPercentage.' );
		}
		Security::require_browser_session();
		return \CLM\OverseerSuite\Support_Digest_Lock::with(
			static fn(): array => Db::transaction(
				static function () use ( $ids, $allowed ): array {
					$leadership_refs = self::input_needs_leadership_group_lock( $allowed )
						? self::lock_live_group_leadership_collection()
						: null;
					$groups          = array();
					$moved_ids       = array();
					foreach ( $ids as $id ) {
						$updated  = self::update_row( $id, $allowed, null, $leadership_refs );
						$groups[] = $updated['old'];
						$groups[] = $updated['new'];
						if ( $updated['new'] !== $updated['old'] ) {
							$moved_ids[] = $id;
						}
					}
					if ( array() !== $moved_ids ) {
						Migration_State::confirm_participants( $moved_ids );
					}
					self::require_bulk_audit( 'update', $ids, $groups );
					return array( 'updated' => count( $ids ) );
				}
			)
		);
	}

	/**
	 * Require one privacy-safe summary audit before a bulk transaction commits.
	 *
	 * @param string              $operation Bulk operation identifier.
	 * @param string[]            $ids       Validated, deduplicated participant identifiers.
	 * @param int[]               $groups    Authorized groups touched by the operation.
	 * @param int|null            $count    Audited affected count, or the number of IDs.
	 * @param array<string,mixed> $metadata Additional privacy-safe summary fields.
	 * @throws \RuntimeException When group context or the mandatory audit is unavailable.
	 */
	private static function require_bulk_audit( string $operation, array $ids, array $groups, ?int $count = null, array $metadata = array() ): void {
		$object_ids = $ids;
		sort( $object_ids, SORT_STRING );
		$groups = array_values( array_unique( array_filter( array_map( 'absint', $groups ) ) ) );
		sort( $groups, SORT_NUMERIC );
		if ( array() === $groups ) {
			throw new \RuntimeException( 'Bulk participant audit requires a group context.' );
		}
		foreach ( $groups as $group_id ) {
			Security::require_audit(
				'participant.bulk_' . $operation,
				'participant_collection',
				hash( 'sha256', implode( '|', $object_ids ) ),
				$group_id,
				'success',
				array_merge(
					$metadata,
					array(
						'count'  => null === $count ? count( $ids ) : max( 0, $count ),
						'groups' => $groups,
					)
				)
			);
		}
	}

	/**
	 * Require source- and destination-visible audit events for an auto-confirming move.
	 *
	 * @param string $id        Participant identifier.
	 * @param int    $old_group Original group identifier.
	 * @param int    $new_group Destination group identifier.
	 */
	private static function require_move_confirmation_audit( string $id, int $old_group, int $new_group ): void {
		$groups = array_values( array_unique( array( $old_group, $new_group ) ) );
		sort( $groups, SORT_NUMERIC );
		foreach ( $groups as $group_id ) {
			Security::require_audit(
				'participant.group_confirmation',
				'participant',
				$id,
				$group_id,
				'success',
				array(
					'method' => 'move',
					'groups' => $groups,
				)
			);
		}
	}

	/**
	 * Lock and authorize participants before confirming staged group assignments.
	 *
	 * Participant identifiers and the resulting group identifiers are sorted so
	 * concurrent confirmation requests acquire shared resources consistently.
	 * Group authorization is active-scope authorization: Access builds its
	 * authoritative scope only from active, non-deleted groups. Confirmation does
	 * not lock group rows because all participant-mutating paths use the canonical
	 * group-before-participant lock order.
	 *
	 * @param string[] $ids Validated, deduplicated participant identifiers.
	 * @return int[] Authorized active group identifiers touched by the request.
	 * @throws Domain_Error When a participant is missing or outside the active authorized scope.
	 */
	private static function lock_participants_for_confirmation( array $ids ): array {
		global $wpdb;
		$table  = Tables::name( 'participants' );
		$groups = array();
		foreach ( $ids as $id ) {
			$locked = $wpdb->get_row(
				$wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s FOR UPDATE', $table, $id ),
				ARRAY_A
			);
			if ( ! $locked ) {
				throw new Domain_Error( 'Participant not found.', 404, 'not_found' );
			}
			$group_id = (int) $locked['group_id'];
			Security::require_group( $group_id, 'clm_manage_group_members' );
			$groups[] = $group_id;
		}
		$groups = array_values( array_unique( $groups ) );
		sort( $groups, SORT_NUMERIC );
		return $groups;
	}

	/**
	 * Validate public participant columns for persistence.
	 *
	 * @param array<string,mixed> $input    Candidate participant fields.
	 * @param bool                $creating Whether defaults for a new record are required.
	 * @param array<string,mixed> $current  Current database row for partial-update validation.
	 *
	 * @return array<string,mixed> Validated database column values.
	 * @throws Domain_Error When dates or gender-restricted approvals are invalid.
	 */
	private static function validated( array $input, bool $creating, array $current = array() ): array {
		$data    = array();
		$strings = array(
			'firstName' => array( 'first_name', 100, true ),
			'lastName'  => array( 'last_name', 100, true ),
		);
		foreach ( $strings as $api => [$column, $max, $required] ) {
			if ( $creating || array_key_exists( $api, $input ) ) {
				$data[ $column ] = Input::text( $input[ $api ] ?? '', $max, $api, $required );
			}
		}
		if ( $creating || array_key_exists( 'gender', $input ) ) {
			$data['gender'] = Input::enum( $input['gender'] ?? '', array( 'M', 'F' ), 'gender' );
		}
		if ( $creating || array_key_exists( 'rating', $input ) ) {
			$data['rating'] = Input::integer( $input['rating'] ?? 1, 1, 5, 'rating' );
		}
		if ( array_key_exists( 'recommendationPercentage', $input ) || $creating ) {
			$data['recommendation_percentage'] = Input::integer( $input['recommendationPercentage'] ?? 100, 0, 100, 'recommendationPercentage' );
		}
		foreach ( array(
			'joinDate'  => 'join_date',
			'leaveDate' => 'leave_date',
		) as $api => $column ) {
			if ( array_key_exists( $api, $input ) ) {
				$data[ $column ] = Input::date( $input[ $api ], $api, true );
			}
		}
		// A partial update must also be checked against the stored opposite
		// bound. Otherwise callers could first save one date and later move only
		// the other date across it, poisoning schedule membership windows.
		if ( $creating || array_key_exists( 'joinDate', $input ) || array_key_exists( 'leaveDate', $input ) ) {
			$effective_join  = array_key_exists( 'join_date', $data ) ? $data['join_date'] : ( $current['join_date'] ?? null );
			$effective_leave = array_key_exists( 'leave_date', $data ) ? $data['leave_date'] : ( $current['leave_date'] ?? null );
			self::require_joined_before_leaving( $effective_join, $effective_leave );
		}
		foreach ( self::BOOLEAN_FIELDS as $api => $column ) {
			if ( array_key_exists( $api, $input ) ) {
				$data[ $column ] = (int) Input::boolean( $input[ $api ], $api );
			} elseif ( $creating ) {
				$data[ $column ] = in_array( $api, array( 'active', 'isBaptized' ), true ) ? 1 : 0;
			}
		}
		// "Do not use for meeting parts" keeps auto-fill at 0% (since plugin
		// 0.1.331), whatever frequency is sent with it or on its own later.
		// Clearing the tick without choosing a frequency brings back the normal
		// 100%, so nobody stays at "never" unnoticed.
		$was_excluded = ! $creating && ! empty( $current['is_excluded_from_meeting_parts'] );
		$excluded     = array_key_exists( 'is_excluded_from_meeting_parts', $data )
			? 1 === (int) $data['is_excluded_from_meeting_parts']
			: $was_excluded;
		if ( $excluded ) {
			$data['recommendation_percentage'] = 0;
		} elseif ( $was_excluded && ! array_key_exists( 'recommendation_percentage', $data ) ) {
			$data['recommendation_percentage'] = 100;
		}
		// Cleaning coordinators plan hall cleaning for the whole congregation,
		// so only someone who manages the support roster (the Coordinator) may
		// tick or clear it. Others may send it back unchanged.
		if ( array_key_exists( 'isCleaningCoordinator', $input ) ) {
			$cleaning = (int) Input::boolean( $input['isCleaningCoordinator'], 'isCleaningCoordinator' );
			if ( (int) ( $current['is_cleaning_coordinator'] ?? 0 ) !== $cleaning && ! Security::can( \CLM\OverseerSuite\Capabilities::MANAGE_SUPPORT_ROSTER ) ) {
				throw new Domain_Error( 'Only the Coordinator can choose cleaning coordinators.', 403, 'forbidden' );
			}
			$data['is_cleaning_coordinator'] = $cleaning;
		} elseif ( $creating ) {
			$data['is_cleaning_coordinator'] = 0;
		}
		// Territory servants coordinate every territory card, so only the
		// Coordinator or the Service Overseer, through their own role, may
		// tick or clear it. A territory servant cannot choose others. Anyone
		// else who edits the publisher may send it back unchanged.
		if ( array_key_exists( 'isTerritoryServant', $input ) ) {
			$servant = (int) Input::boolean( $input['isTerritoryServant'], 'isTerritoryServant' );
			if ( (int) ( $current['is_territory_servant'] ?? 0 ) !== $servant && ! Territory_Servants::current_user_can_choose() ) {
				throw new Domain_Error( 'Only the Coordinator or Service Overseer can choose territory servants.', 403, 'forbidden' );
			}
			$data['is_territory_servant'] = $servant;
		} elseif ( $creating ) {
			$data['is_territory_servant'] = 0;
		}
		if ( array_key_exists( 'active', $input ) && 1 === (int) ( $data['active'] ?? 0 ) ) {
			$effective_leave = array_key_exists( 'leave_date', $data ) ? $data['leave_date'] : ( $current['leave_date'] ?? null );
			if ( null !== $effective_leave && $effective_leave < current_datetime()->format( 'Y-m-d' ) ) {
				throw new Domain_Error(
					'Clear the recorded departure date when restoring a departed participant.',
					409,
					'participant_departure_must_be_cleared'
				);
			}
		}
		$effective_baptized            = array_key_exists( 'is_baptized', $data )
			? 1 === (int) $data['is_baptized']
			: ( array_key_exists( 'is_baptized', $current ) ? 1 === (int) $current['is_baptized'] : true );
		$effective_elder               = array_key_exists( 'is_elder', $data )
			? 1 === (int) $data['is_elder']
			: ! empty( $current['is_elder'] );
		$effective_ministerial_servant = array_key_exists( 'is_ministerial_servant', $data )
			? 1 === (int) $data['is_ministerial_servant']
			: ! empty( $current['is_ministerial_servant'] );
		if ( ! $effective_baptized && ( $effective_elder || $effective_ministerial_servant ) ) {
			throw new Domain_Error(
				'An elder or ministerial servant must be a baptized publisher.',
				400,
				'appointed_participant_must_be_baptized'
			);
		}
		if ( $creating || array_key_exists( 'pioneerStatus', $input ) ) {
			$data['pioneer_status'] = Input::enum( $input['pioneerStatus'] ?? 'none', self::PIONEER_STATUSES, 'pioneerStatus' );
		}
		$effective_pioneer    = (string) ( $data['pioneer_status'] ?? $current['pioneer_status'] ?? 'none' );
		$effective_continuous = array_key_exists( 'is_continuous_auxiliary', $data )
			? 1 === (int) $data['is_continuous_auxiliary']
			: ! empty( $current['is_continuous_auxiliary'] );
		// The month continuous auxiliary service begins is kept with the tick
		// (since schema 1.0.73): Pioneer hours opens the months from it, never
		// earlier ones. It is set when the tick goes on and cleared when it
		// goes off; a record that stays ticked keeps the start it has.
		if ( array_key_exists( 'is_continuous_auxiliary', $data ) ) {
			$was_continuous = ! $creating && ! empty( $current['is_continuous_auxiliary'] );
			if ( $effective_continuous && ! $was_continuous ) {
				$data['continuous_auxiliary_since'] = Auxiliary_Pioneer::current_period_code();
			} elseif ( ! $effective_continuous && $was_continuous ) {
				$data['continuous_auxiliary_since'] = null;
			}
		}
		if ( 'none' !== $effective_pioneer && $effective_continuous ) {
			throw new Domain_Error(
				'A regular or special pioneer or field missionary cannot also be a continuous auxiliary pioneer.',
				400,
				'pioneer_status_conflict'
			);
		}
		if ( ! $effective_baptized && ( 'none' !== $effective_pioneer || $effective_continuous ) ) {
			throw new Domain_Error(
				'A pioneer must be a baptized publisher.',
				400,
				'pioneer_must_be_baptized'
			);
		}
		$gender = (string) ( $data['gender'] ?? $current['gender'] ?? '' );
		foreach ( self::MALE_ONLY_APPROVALS as $api => $column ) {
			$approved = array_key_exists( $column, $data )
				? 1 === (int) $data[ $column ]
				: ! empty( $current[ $column ] );
			$touched  = $creating || array_key_exists( $api, $input ) || array_key_exists( 'gender', $input );
			if ( $touched && $approved && 'M' !== $gender ) {
				throw new Domain_Error(
					'Bible Reading and Student Talk approvals are available only to male participants.',
					400,
					'male_only_student_approval'
				);
			}
		}
		foreach ( self::PUBLIC_SPEAKER_APPROVAL as $api => $column ) {
			$approved = array_key_exists( $column, $data )
				? 1 === (int) $data[ $column ]
				: ! empty( $current[ $column ] );
			$touched  = $creating
				|| array_key_exists( $api, $input )
				|| array_key_exists( 'gender', $input )
				|| array_key_exists( 'isElder', $input )
				|| array_key_exists( 'isMinisterialServant', $input );
			if ( $touched && $approved && ( 'M' !== $gender || ( ! $effective_elder && ! $effective_ministerial_servant ) ) ) {
				throw new Domain_Error(
					'Public talk approval is available only to male elders and ministerial servants.',
					400,
					'public_speaker_approval'
				);
			}
			// Newly approving needs a current publisher (active, and the leave date not passed);
			// an approval already held is left alone, so other edits to his record still save.
			$effective_active = (int) ( $data['active'] ?? $current['active'] ?? 1 );
			$effective_leave  = (string) ( array_key_exists( 'leave_date', $data ) ? $data['leave_date'] : ( $current['leave_date'] ?? '' ) );
			if ( $approved && empty( $current[ $column ] ) && ( 1 !== $effective_active || ( '' !== $effective_leave && $effective_leave < Input::today() ) ) ) {
				throw new Domain_Error(
					'Public talk approval is available only to a current publisher.',
					400,
					'public_speaker_approval'
				);
			}
		}
		foreach ( self::APPOINTED_ONLY_APPROVALS as $api => list( $column, $label ) ) {
			$approved = array_key_exists( $column, $data )
				? 1 === (int) $data[ $column ]
				: ! empty( $current[ $column ] );
			$touched  = $creating
				|| array_key_exists( $api, $input )
				|| array_key_exists( 'gender', $input )
				|| array_key_exists( 'isElder', $input )
				|| array_key_exists( 'isMinisterialServant', $input );
			if ( $touched && $approved && ( 'M' !== $gender || ( ! $effective_elder && ! $effective_ministerial_servant ) ) ) {
				throw new Domain_Error(
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- One of the two fixed names above.
					$label . ' approval is available only to male elders and ministerial servants.',
					400,
					'appointed_servant_only_approval'
				);
			}
		}
		return $data;
	}

	/**
	 * Validate private participant values while preserving omitted fields.
	 *
	 * @param array<string,mixed> $input    Candidate participant fields.
	 * @param array<string,mixed> $current  Current decrypted private values.
	 * @param bool                $creating Whether a new private payload needs known-field defaults.
	 *
	 * @return array<string,mixed> Validated private values.
	 * @throws Domain_Error When an away period is malformed.
	 */
	private static function private_values( array $input, array $current, bool $creating = false ): array {
		// Preserve the complete decrypted map. Unknown top-level fields may belong
		// to a newer availability format and must survive known-field edits and
		// group-bound re-encryption unchanged.
		$out = $current;
		if ( $creating ) {
			$out += array(
				'notes'       => '',
				'awayPeriods' => array(),
			);
		}
		if ( array_key_exists( 'notes', $input ) ) {
			$out['notes'] = Input::textarea( $input['notes'], 1000, 'notes' );
		}
		if ( array_key_exists( 'awayPeriods', $input ) ) {
			$periods = Input::array( $input['awayPeriods'], self::MAX_AWAY_PERIODS, 'awayPeriods' );
			$clean   = array();
			foreach ( $periods as $period ) {
				if ( ! is_array( $period ) ) {
					throw new Domain_Error( 'Each away period must be an object.' );
				}
				Input::assert_exact_keys( $period, array( 'start', 'end', 'days', 'note' ), 'away period' );
				$start = Input::date( $period['start'] ?? '', 'awayPeriods.start' );
				$end   = Input::date( $period['end'] ?? '', 'awayPeriods.end' );
				if ( $start > $end ) {
					throw new Domain_Error( 'An away period cannot end before it starts.' );
				}
					$clean[] = array(
						'start' => $start,
						'end'   => $end,
						// Keep legacy aliases in storage/response shape for existing
						// clients; authoritative rules normalize them when comparing.
						'days'  => Input::enum( $period['days'] ?? 'both', array( 'both', 'midweek', 'weekend', 'thursday', 'sunday' ), 'awayPeriods.days' ),
						'note'  => Input::text( $period['note'] ?? '', self::MAX_AWAY_NOTE_LENGTH, 'awayPeriods.note' ),
					);
			}
			$out['awayPeriods'] = $clean;
			// A period WordPress removed or changed is no longer one the
			// publisher added in the app, so they can't remove it any more.
			if ( array_key_exists( self::APP_ADDED_AWAY_FIELD, $out ) ) {
				$out[ self::APP_ADDED_AWAY_FIELD ] = self::app_added_marks( $clean, self::app_added_flags( $out, $clean ) );
			}
		}
		foreach ( array( 'dateOfBirth', 'baptismDate' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$date = Input::date( $input[ $key ], $key, true );
				if ( null !== $date && $date > current_datetime()->format( 'Y-m-d' ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
					throw new Domain_Error( sprintf( '%s cannot be in the future.', $key ), 400, 'publisher_record_future_date' );
				}
				$out[ $key ] = $date;
			}
		}
		if ( array_key_exists( 'hope', $input ) ) {
			$out['hope'] = null === $input['hope'] || '' === $input['hope']
				? null
				: Input::enum( $input['hope'], array( 'other_sheep', 'anointed' ), 'hope' );
		}
		foreach ( array( 'isDeaf', 'isBlind', 'isIncarcerated' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = Input::boolean( $input[ $key ], $key );
			}
		}
		$birth   = $out['dateOfBirth'] ?? null;
		$baptism = $out['baptismDate'] ?? null;
		if ( is_string( $birth ) && is_string( $baptism ) && $baptism < $birth ) {
			throw new Domain_Error( 'The baptism date cannot be before the date of birth.', 400, 'publisher_record_baptism_before_birth' );
		}
		return $out;
	}

	/**
	 * Reject a recorded baptism date on someone marked unbaptized.
	 *
	 * @param array<string,mixed> $values   Decrypted private values.
	 * @param bool                $baptized Effective baptized status.
	 * @throws Domain_Error When the record contradicts itself.
	 */
	private static function assert_baptism_consistent( array $values, bool $baptized ): void {
		if ( ! $baptized && is_string( $values['baptismDate'] ?? null ) ) {
			throw new Domain_Error(
				'Clear the baptism date before marking this publisher as unbaptized.',
				400,
				'baptism_date_requires_baptized'
			);
		}
	}

	/**
	 * Whether the input changes any encrypted publisher-record detail.
	 *
	 * @param array<string,mixed> $input Candidate participant fields.
	 */
	private static function input_has_publisher_record( array $input ): bool {
		return array() !== array_intersect_key( $input, array_flip( self::PUBLISHER_RECORD_FIELDS ) );
	}

	/**
	 * Decrypt private values from a participant database row.
	 *
	 * @param array<string,mixed> $row Participant database row.
	 *
	 * @return array<string,mixed> Decrypted private values.
	 */
	private static function private_from_row( array $row ): array {
		if ( ! empty( $row['private_payload_encrypted'] ) ) {
			return Security::decrypt_json( (string) $row['private_payload_encrypted'], 'participant.private', (string) $row['id'], (int) $row['group_id'] );
		}
		$encoded_periods = trim( (string) ( $row['away_periods'] ?? '' ) );
		if ( '' === $encoded_periods ) {
			$decoded_periods = array();
		} else {
			try {
				$decoded_periods = json_decode( $encoded_periods, true, 64, JSON_THROW_ON_ERROR );
			} catch ( \JsonException ) {
				// Preserve malformed legacy storage as an unreadable scalar. Private
				// field updates must not silently replace it with an empty list.
				$decoded_periods = $encoded_periods;
			}
		}
		return array(
			'notes'       => (string) ( $row['notes'] ?? '' ),
			'awayPeriods' => $decoded_periods,
		);
	}

	/**
	 * Read and validate the availability list without converting corruption into
	 * an empty list.
	 *
	 * Empty legacy storage is the valid no-periods state. Any non-empty legacy
	 * JSON or encrypted availability value must retain the exact persisted list
	 * shape so callers can fail closed instead of reporting "Available".
	 *
	 * @param array<string,mixed> $row Participant database row.
	 * @return list<array{start:string,end:string,days:string,note:string}> Valid away periods.
	 * @throws \RuntimeException When availability storage has an invalid shape.
	 */
	private static function availability_periods_from_row( array $row ): array {
		return self::availability_from_row( $row )[0];
	}

	/**
	 * Read the validated availability list together with the decrypted private map.
	 *
	 * @param array<string,mixed> $row Participant database row.
	 * @return array{0:list<array{start:string,end:string,days:string,note:string}>,1:array<string,mixed>} Periods and private values.
	 * @throws \RuntimeException When availability storage has an invalid shape.
	 */
	private static function availability_from_row( array $row ): array {
		if ( ! empty( $row['private_payload_encrypted'] ) ) {
			try {
				$private = Security::decrypt_json( (string) $row['private_payload_encrypted'], 'participant.private', (string) $row['id'], (int) $row['group_id'] );
			} catch ( \JsonException $exception ) {
				throw new \RuntimeException( 'Participant availability contains malformed encrypted JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chained exception is not rendered.
			}
			$periods = $private['awayPeriods'] ?? null;
		} else {
			$encoded = trim( (string) ( $row['away_periods'] ?? '' ) );
			try {
				$periods = '' === $encoded ? array() : json_decode( $encoded, true, 64, JSON_THROW_ON_ERROR );
			} catch ( \JsonException $exception ) {
				throw new \RuntimeException( 'Participant availability contains malformed JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chained exception is not rendered.
			}
			$private = array();
		}
		return array( self::validate_availability_periods( $periods ), $private );
	}

	/**
	 * Identify one away period by everything stored about it: a hash of its
	 * dates, meetings and note.
	 *
	 * @param array<string,mixed> $period Away period.
	 */
	public static function away_period_key( array $period ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					(string) ( $period['start'] ?? '' ),
					(string) ( $period['end'] ?? '' ),
					(string) ( $period['days'] ?? '' ),
					(string) ( $period['note'] ?? '' ),
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			)
		);
	}

	/**
	 * A version of a validated away-period list, so a form can tell when it
	 * changed since it was opened.
	 *
	 * @param list<array<string,mixed>> $periods Validated away periods.
	 */
	public static function away_periods_version( array $periods ): string {
		return hash( 'sha256', (string) wp_json_encode( array_values( $periods ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * For each stored period, in order, whether the publisher added it in the app.
	 *
	 * Each stored key marks one period, so of two identical periods only as
	 * many count as there are marks. A period WordPress changed matches no mark.
	 *
	 * @param array<string,mixed>       $values  Decrypted private values.
	 * @param list<array<string,mixed>> $periods Validated away periods.
	 * @return list<bool>
	 */
	private static function app_added_flags( array $values, array $periods ): array {
		$stored    = $values[ self::APP_ADDED_AWAY_FIELD ] ?? array();
		$remaining = array();
		foreach ( is_array( $stored ) ? $stored : array() as $key ) {
			if ( is_string( $key ) ) {
				$remaining[ $key ] = ( $remaining[ $key ] ?? 0 ) + 1;
			}
		}
		$flags = array();
		foreach ( $periods as $period ) {
			$key = self::away_period_key( $period );
			if ( ( $remaining[ $key ] ?? 0 ) > 0 ) {
				--$remaining[ $key ];
				$flags[] = true;
			} else {
				$flags[] = false;
			}
		}
		return $flags;
	}

	/**
	 * Whether a stored participant row has away periods the publisher added
	 * in the app. Unreadable availability counts as none: it can only be
	 * replaced through the repair path, which reads nothing.
	 *
	 * @param array<string,mixed> $row Participant database row.
	 */
	private static function has_app_added_away_periods( array $row ): bool {
		try {
			[ $periods, $private ] = self::availability_from_row( $row );
		} catch ( \RuntimeException ) {
			return false;
		}
		return in_array( true, self::app_added_flags( $private, $periods ), true );
	}

	/**
	 * The marks to store for the periods flagged as added in the app.
	 *
	 * @param list<array<string,mixed>> $periods Validated away periods.
	 * @param bool[]                    $flags   One flag per period.
	 * @return list<string>
	 */
	private static function app_added_marks( array $periods, array $flags ): array {
		$marks = array();
		foreach ( $periods as $index => $period ) {
			if ( true === ( $flags[ $index ] ?? false ) ) {
				$marks[] = self::away_period_key( $period );
			}
		}
		return $marks;
	}

	/**
	 * Read one publisher's row for their own phone, without locking it.
	 *
	 * @param string $id Participant identifier.
	 * @return array<string,mixed> Participant database row.
	 * @throws Domain_Error When the device's publisher no longer exists.
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	public static function row_for_self_service( string $id ): array {
		return self::self_service_row( $id, false );
	}

	/**
	 * Lock one publisher's row for a change they make from their own phone.
	 *
	 * Runs inside the caller's transaction, which holds the access lock first,
	 * the same order WordPress's own participant edits use.
	 *
	 * @param string $id Participant identifier.
	 * @return array<string,mixed> Locked participant database row.
	 * @throws Domain_Error When the device's publisher no longer exists.
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	public static function lock_for_self_service( string $id ): array {
		return self::self_service_row( $id, true );
	}

	/**
	 * Read one publisher's row for a self-service request.
	 *
	 * The publisher must still be active and not have left, as when the phone
	 * signed the request: read again here, under the caller's lock, it also
	 * covers a publisher deactivated while the request waited.
	 *
	 * @param string $id   Participant identifier.
	 * @param bool   $lock Whether to lock the row for update.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the device's publisher no longer exists, is inactive or has left.
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	private static function self_service_row( string $id, bool $lock ): array {
		global $wpdb;
		$id    = Input::id( $id, 'participantId' );
		$query = $lock ? 'SELECT * FROM %i WHERE id = %s FOR UPDATE' : 'SELECT * FROM %i WHERE id = %s';
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both fixed queries are prepared here.
		$row = $wpdb->get_row( $wpdb->prepare( $query, Tables::name( 'participants' ), $id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The participant could not be read safely.' );
		}
		$leave_date = is_array( $row ) ? (string) ( $row['leave_date'] ?? '' ) : '';
		if (
			! is_array( $row )
			|| (int) ( $row['group_id'] ?? 0 ) < 1
			|| 1 !== (int) ( $row['active'] ?? 0 )
			|| ( '' !== $leave_date && $leave_date < Input::today() )
		) {
			throw new Domain_Error( 'This device is not linked to an active participant.', 403, 'participant_required' );
		}
		return $row;
	}

	/**
	 * One publisher's own away periods and which of them were added in the app.
	 *
	 * @param array<string,mixed> $row Participant database row.
	 * @return array{periods:list<array{start:string,end:string,days:string,note:string}>,addedInApp:list<bool>}
	 * @throws Domain_Error When the stored availability cannot be read; the secretary must repair it in WordPress.
	 */
	public static function self_away_state( array $row ): array {
		try {
			[ $periods, $private ] = self::availability_from_row( $row );
		} catch ( \RuntimeException ) {
			throw new Domain_Error( 'Your away dates can’t be read right now. Ask the secretary to check them in WordPress.', 409, 'away_dates_unreadable' );
		}
		return array(
			'periods'    => $periods,
			'addedInApp' => self::app_added_flags( $private, $periods ),
		);
	}

	/**
	 * Save a publisher's own away periods with the rules WordPress applies.
	 *
	 * Runs inside the caller's transaction, after lock_for_self_service(). Every
	 * other private field is kept exactly as stored.
	 *
	 * @param array<string,mixed>       $row          Locked participant database row.
	 * @param list<array<string,mixed>> $periods      Complete new away-period list.
	 * @param bool[]                    $added_in_app For each period, in order, whether the publisher added it in the app.
	 * @throws Domain_Error When the list breaks the WordPress rules or the record is unreadable.
	 */
	public static function write_self_away_periods( array $row, array $periods, array $added_in_app ): void {
		global $wpdb;
		$id    = (string) $row['id'];
		$group = (int) $row['group_id'];
		try {
			$current = self::private_from_row( $row );
		} catch ( \RuntimeException | \JsonException ) {
			throw new Domain_Error( 'Your away dates can’t be read right now. Ask the secretary to check them in WordPress.', 409, 'away_dates_unreadable' );
		}
		$private = self::private_values( array( 'awayPeriods' => $periods ), $current );
		// private_values() keeps the order and count, so the flags still line up.
		$private[ self::APP_ADDED_AWAY_FIELD ] = self::app_added_marks( $private['awayPeriods'], array_values( $added_in_app ) );
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'participants' ),
				array(
					'private_payload_encrypted' => Security::encrypt_json( $private, 'participant.private', $id, $group ),
					'notes'                     => null,
					'away_periods'              => null,
					'updated_at'                => Input::now(),
				),
				array( 'id' => $id )
			),
			'The away dates could not be saved.'
		);
	}

	/**
	 * Validate an already decoded availability value without normalizing damage.
	 *
	 * @param mixed $periods Candidate availability value.
	 * @return list<array{start:string,end:string,days:string,note:string}> Valid away periods.
	 * @throws \RuntimeException When availability has an invalid shape.
	 */
	public static function validate_availability_periods( mixed $periods ): array {
		if ( ! is_array( $periods ) || ! array_is_list( $periods ) ) {
			throw new \RuntimeException( 'Participant availability has an invalid list shape.' );
		}
		if ( count( $periods ) > self::MAX_AWAY_PERIODS ) {
			throw new \RuntimeException( 'Participant availability has too many periods.' );
		}

		$expected_keys = array( 'days', 'end', 'note', 'start' );
		foreach ( $periods as $period ) {
			if ( ! is_array( $period ) ) {
				throw new \RuntimeException( 'Participant availability contains an invalid period.' );
			}
			$keys = array_keys( $period );
			sort( $keys, SORT_STRING );
			if (
				$keys !== $expected_keys
				|| ! is_string( $period['start'] ?? null )
				|| ! is_string( $period['end'] ?? null )
				|| ! is_string( $period['days'] ?? null )
				|| ! is_string( $period['note'] ?? null )
				|| ! in_array( $period['days'], array( 'both', 'midweek', 'weekend', 'thursday', 'sunday' ), true )
			) {
				throw new \RuntimeException( 'Participant availability contains an invalid period.' );
			}
			if ( 1 !== preg_match( '//u', $period['note'] ) ) {
				throw new \RuntimeException( 'Participant availability contains invalid note text.' );
			}
			$note_length = mb_strlen( $period['note'], 'UTF-8' );
			if ( $note_length > self::MAX_AWAY_NOTE_LENGTH ) {
				throw new \RuntimeException( 'Participant availability contains an invalid note.' );
			}
			$start_match = array();
			$end_match   = array();
			if (
				1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $period['start'], $start_match )
				|| 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $period['end'], $end_match )
				|| ! checkdate( (int) $start_match[2], (int) $start_match[3], (int) $start_match[1] )
				|| ! checkdate( (int) $end_match[2], (int) $end_match[3], (int) $end_match[1] )
				|| $period['start'] > $period['end']
			) {
				throw new \RuntimeException( 'Participant availability contains an invalid date range.' );
			}
		}
		/**
		 * Validated availability periods.
		 *
		 * @var list<array{start:string,end:string,days:string,note:string}> $periods
		 */
		return $periods;
	}

	/**
	 * Hydrate only private fields required by authoritative assignment rules.
	 *
	 * @param array<string,mixed> $row Participant database row.
	 *
	 * @return array<string,mixed> Row with decrypted availability JSON.
	 */
	public static function rules_row( array $row ): array {
		try {
			$periods                     = self::availability_periods_from_row( $row );
			$row['availabilityReadable'] = true;
		} catch ( \RuntimeException ) {
			// Keep every authoritative scheduling read operational while failing
			// closed. A full-range absence prevents the participant from being
			// selected until an authorized manager explicitly repairs the record.
			$periods                     = array(
				array(
					'start' => '0001-01-01',
					'end'   => '9999-12-31',
					'days'  => 'both',
					'note'  => '',
				),
			);
			$row['availabilityReadable'] = false;
		}
		$row['away_periods_parsed'] = $periods;
		$row['away_periods']        = wp_json_encode( $periods, JSON_THROW_ON_ERROR );
		return $row;
	}

	/**
	 * Whether a save may take away a publisher's public witnessing shifts:
	 * the approval, the membership or the group they depend on changes.
	 *
	 * @param array<string,mixed> $before Stored row.
	 * @param array<string,mixed> $data   Columns being written.
	 */
	private static function may_end_public_witnessing( array $before, array $data ): bool {
		return 1 === (int) ( $before['is_approved_public_witnessing'] ?? 0 )
			&& (
				0 === (int) ( $data['is_approved_public_witnessing'] ?? 1 )
				|| 0 === (int) ( $data['active'] ?? 1 )
				|| null !== ( $data['leave_date'] ?? null )
				|| (int) $before['group_id'] !== (int) $data['group_id']
			);
	}

	/**
	 * Load a participant database row.
	 *
	 * @param string $id Participant identifier.
	 *
	 * @return array<string,mixed> Participant database row.
	 * @throws Domain_Error When the participant does not exist.
	 */
	private static function row( string $id ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'participants' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Participant not found.', 404, 'not_found' );
		}
		return $row;
	}

	/**
	 * Shape a participant row including private fields.
	 *
	 * @param array<string,mixed> $row Participant database row.
	 *
	 * @return array<string,mixed> Complete participant API record.
	 */
	public static function shape( array $row ): array {
		$private_readable      = true;
		$availability_readable = true;
		try {
			$private = self::private_from_row( $row );
		} catch ( \RuntimeException | \JsonException ) {
			$private               = array();
			$private_readable      = false;
			$availability_readable = false;
		}
		if ( $private_readable ) {
			try {
				$away_periods = self::validate_availability_periods( $private['awayPeriods'] ?? null );
			} catch ( \RuntimeException ) {
				$availability_readable = false;
				$away_periods          = null;
			}
		} else {
			$away_periods = null;
		}
		$out  = self::shape_summary( $row );
		$out += array(
			'privateFieldsReadable' => $private_readable,
			'notes'                 => $private_readable && '' !== (string) ( $private['notes'] ?? '' ) ? (string) $private['notes'] : null,
			'availabilityReadable'  => $availability_readable,
			'awayPeriods'           => $away_periods,
			// For each away period, in order: whether the publisher added it in the app.
			'awayPeriodsAddedInApp' => is_array( $away_periods ) ? self::app_added_flags( $private, $away_periods ) : array(),
			// Sent back with a changed list, so a form opened before the
			// publisher added dates in the app can't remove them unseen.
			'awayPeriodsVersion'    => is_array( $away_periods ) ? self::away_periods_version( $away_periods ) : null,
		);
		// Birth, baptism, hope, and disability or confinement details are
		// publisher-record (S-21) data: only roster managers for the group see them.
		$record_visible                = Security::can_group( (int) $row['group_id'], 'clm_manage_group_members' );
		$out['publisherRecordVisible'] = $record_visible;
		foreach ( self::PUBLISHER_RECORD_FIELDS as $key ) {
			$value = $record_visible && $private_readable ? ( $private[ $key ] ?? null ) : null;
			if ( in_array( $key, array( 'isDeaf', 'isBlind', 'isIncarcerated' ), true ) ) {
				$value = $record_visible && $private_readable ? (bool) $value : null;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * Return fields needed by ordinary roster and scheduling screens without
	 * decrypting private notes or availability details for every list row.
	 *
	 * @param array<string,mixed> $row Participant database row.
	 *
	 * @return array<string,mixed> Participant summary record.
	 */
	private static function shape_summary( array $row ): array {
		$out = array(
			'id'                       => $row['id'],
			'groupId'                  => (int) $row['group_id'],
			'firstName'                => $row['first_name'],
			'lastName'                 => $row['last_name'],
			'gender'                   => $row['gender'],
			'rating'                   => (int) $row['rating'],
			'lastAssignedDate'         => $row['last_assigned_date'] ?? null,
			'recommendationPercentage' => (int) ( $row['recommendation_percentage'] ?? 100 ),
			'pioneerStatus'            => in_array( (string) ( $row['pioneer_status'] ?? 'none' ), self::PIONEER_STATUSES, true ) ? (string) ( $row['pioneer_status'] ?? 'none' ) : 'none',
			'joinDate'                 => $row['join_date'] ?? null,
			'leaveDate'                => $row['leave_date'] ?? null,
			'createdAt'                => $row['created_at'] ?? null,
			'updatedAt'                => $row['updated_at'] ?? null,
		);
		foreach ( self::BOOLEAN_FIELDS as $api => $column ) {
			$out[ $api ] = (bool) ( $row[ $column ] ?? ( 'isBaptized' === $api ) );
		}
		$out['isCleaningCoordinator'] = 1 === (int) ( $row['is_cleaning_coordinator'] ?? 0 );
		$out['isTerritoryServant']    = 1 === (int) ( $row['is_territory_servant'] ?? 0 );
		return $out;
	}
}
