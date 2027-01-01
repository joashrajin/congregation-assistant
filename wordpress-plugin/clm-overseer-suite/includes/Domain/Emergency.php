<?php
/**
 * Encrypted, explicitly group-scoped emergency administration.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/** Manages protected household emergency records and consent workflows. */
final class Emergency {
	/** Maximum lifetime of a public emergency invitation. */
	private const MAX_INVITE_DAYS = 30;
	/** Maximum historical invitations locked while deleting one family. */
	private const FAMILY_INVITE_LOCK_LIMIT = 1000;
	/** Record fields the household reads and writes on a phone. */
	private const SELF_PAYLOAD_KEYS = array( 'contactName', 'contactPhone', 'contactEmail', 'currentAddress', 'emergencyContactName', 'emergencyContactRelationship', 'emergencyContactPhone', 'emergencyContactEmail', 'emergencyAddress', 'additionalNotes' );
	/** Address fields inside currentAddress and emergencyAddress. */
	private const SELF_ADDRESS_KEYS = array( 'line1', 'line2', 'unit', 'suburb', 'city', 'province', 'postalCode', 'country', 'latitude', 'longitude' );
	/** Sources of a record the family gave itself: in the secure link's form, or on a phone or in the web app. */
	private const FAMILY_SOURCES = array( 'public_form', 'publisher_app' );
	/** Public-form consent evidence in the payload, kept when the household edits from a phone. */
	private const CONSENT_PAYLOAD_KEYS = array( 'consentName', 'consentAccepted', 'consentVersion', 'consentNoticeHash', 'consentedAt' );

	/**
	 * Authenticated mobile device id inside as_mobile_device().
	 *
	 * @var ?string
	 */
	private static ?string $authorized_device_id = null;

	/**
	 * Run an emergency read/write operation authorized for a verified mobile
	 * administrator device whose live account holds clm_manage_emergency.
	 *
	 * @param string   $device_id Authenticated mobile device id.
	 * @param callable $operation Operation to run while authorized.
	 * @return mixed The callback return value.
	 * @throws \InvalidArgumentException When $device_id is empty.
	 */
	public static function as_mobile_device( string $device_id, callable $operation ): mixed {
		if ( '' === $device_id ) {
			throw new \InvalidArgumentException( 'A mobile device ID is required.' );
		}
		$previous                   = self::$authorized_device_id;
		self::$authorized_device_id = $device_id;
		try {
			return $operation();
		} finally {
			self::$authorized_device_id = $previous;
		}
	}

	/** Require an active WordPress browser session unless running inside as_mobile_device(). */
	private static function require_session_or_mobile(): void {
		if ( null !== self::$authorized_device_id ) {
			return;
		}
		Security::require_browser_session();
	}

	/**
	 * List emergency families visible to the current overseer.
	 *
	 * @param int|null $group_id Optional group filter.
	 * @return list<array<string,mixed>> Family summaries.
	 * @throws \RuntimeException When the families cannot be read safely.
	 */
	public static function list_families( ?int $group_id = null ): array {
		global $wpdb;
		$groups = Security::current_user_groups();
		if ( null !== $group_id ) {
			Security::require_group( $group_id, 'clm_view_emergency' );
			$groups = array( $group_id );
		}
		if ( ! $groups ) {
			return array();
		}
		foreach ( $groups as $id ) {
			Security::require_group( $id, 'clm_view_emergency' );
		}
		$families = Tables::name( 'emergency_families' );
		$records  = Tables::name( 'emergency_records' );
		$members  = Tables::name( 'emergency_family_members' );
		$invites  = Tables::name( 'emergency_invites' );
		$in       = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %d tokens and values remain prepare arguments.
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT f.*, COUNT(DISTINCT m.id) member_count, MAX(r.updated_at) record_updated_at,
			 MAX(CASE WHEN i.disabled = 0 AND i.expires_at > UTC_TIMESTAMP() AND i.use_count < i.max_uses THEN 1 ELSE 0 END) has_active_invite
			 FROM %i f LEFT JOIN %i m ON m.family_id = f.id LEFT JOIN %i r ON r.family_id = f.id
			 LEFT JOIN %i i ON i.family_id = f.id WHERE f.group_id IN ({$in})
			 GROUP BY f.id ORDER BY f.name LIMIT 1000",
				$families,
				$members,
				$records,
				$invites,
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Emergency families could not be read safely.' );
		}
		return array_map(
			static fn( array $r ): array => array(
				'id'              => $r['id'],
				'groupId'         => (int) $r['group_id'],
				'name'            => $r['name'],
				'memberCount'     => (int) $r['member_count'],
				'hasRecord'       => null !== $r['record_updated_at'],
				'recordUpdatedAt' => $r['record_updated_at'],
				'hasActiveInvite' => (bool) $r['has_active_invite'],
				'createdAt'       => $r['created_at'],
				'updatedAt'       => $r['updated_at'],
			),
			$rows
		);
	}

	/**
	 * List families for the Families tab.
	 *
	 * Reads no emergency record, invitation or deletion request, and no notes:
	 * only the families, their group and their members. The groups are in the
	 * congregation's own order and the families of a group are by name.
	 *
	 * @param int|null $group_id Optional group filter.
	 * @return list<array<string,mixed>> Families with their members.
	 * @throws \RuntimeException When the families or members cannot be read safely.
	 */
	public static function list_family_directory( ?int $group_id = null ): array {
		global $wpdb;
		$groups = self::directory_family_groups( $group_id );
		if ( ! $groups ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %d tokens.
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT f.id, f.group_id, f.name, f.created_at, f.updated_at, g.label AS group_label
				 FROM %i f
				 LEFT JOIN %i g ON g.id = f.group_id
				 WHERE f.group_id IN ({$in})
				 ORDER BY g.display_order, g.label, g.id, f.name, f.id
				 LIMIT 1000",
				Tables::name( 'emergency_families' ),
				Tables::name( 'groups' ),
				...$groups
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Families could not be read safely.' );
		}
		$members = self::directory_family_members( array_map( static fn( array $row ): string => (string) $row['id'], $rows ) );
		return array_map(
			static fn( array $row ): array => self::directory_family_entry( $row, $members[ (string) $row['id'] ] ?? array() ),
			$rows
		);
	}

	/**
	 * The groups whose families the current account may manage, for the Families tab.
	 *
	 * @param int|null $group_id One group to ask for, or null for all of them.
	 * @return list<int> Group identifiers.
	 */
	public static function directory_family_groups( ?int $group_id = null ): array {
		Security::require_cap( 'clm_manage_emergency' );
		if ( null !== $group_id ) {
			Security::require_group( $group_id, 'clm_manage_emergency' );
			return array( $group_id );
		}
		return array_values(
			array_filter(
				Security::current_user_groups(),
				static fn( int $id ): bool => Security::can_group( $id, 'clm_manage_emergency' )
			)
		);
	}

	/**
	 * Return one family for the Families tab: its members and its private
	 * notes, without reading an emergency record or invitation.
	 *
	 * @param string $id Family identifier.
	 * @return array<string,mixed> Family entry with `notes` (null when there are none).
	 * @throws \RuntimeException When the group or members cannot be read safely.
	 */
	public static function get_directory_family( string $id ): array {
		global $wpdb;
		$row      = self::get_family_row( $id );
		$id       = (string) $row['id'];
		$group_id = (int) $row['group_id'];
		Security::require_group( $group_id, 'clm_manage_emergency' );
		self::require_session_or_mobile();
		Db::clear_error();
		$label = $wpdb->get_var( $wpdb->prepare( 'SELECT label FROM %i WHERE id = %d', Tables::name( 'groups' ), $group_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The group of this family could not be read safely.' );
		}
		$row['group_label'] = $label;
		$members            = self::directory_family_members( array( $id ) )[ $id ] ?? array();
		$notes              = (string) ( self::get_family_private( $row )['notes'] ?? '' );
		// The notes are private, so opening them is audited as get_family() is.
		Security::require_audit( 'emergency.family.reveal', 'emergency_family', $id, $group_id );
		return self::directory_family_entry( $row, $members ) + array(
			'notes'         => '' === $notes ? null : $notes,
			'checksVersion' => true,
		);
	}

	/**
	 * Read the members of some families, the primary contact first.
	 *
	 * @param array<int,string> $family_ids Family identifiers.
	 * @return array<string,list<array<string,mixed>>> Members by family identifier.
	 * @throws \RuntimeException When the members cannot be read safely.
	 */
	private static function directory_family_members( array $family_ids ): array {
		global $wpdb;
		if ( array() === $family_ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $family_ids ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %s tokens.
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.id, m.family_id, m.participant_id, m.relationship, m.is_primary_contact, m.can_report_for_family, p.first_name, p.last_name, p.active, p.leave_date
				 FROM %i m
				 INNER JOIN %i p ON p.id = m.participant_id
				 WHERE m.family_id IN ({$in})
				 ORDER BY m.is_primary_contact DESC, p.last_name, p.first_name, m.id",
				Tables::name( 'emergency_family_members' ),
				Tables::name( 'participants' ),
				...$family_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Family members could not be read safely.' );
		}
		$today     = Input::today();
		$by_family = array();
		foreach ( $rows as $row ) {
			$relationship                              = (string) ( $row['relationship'] ?? '' );
			$by_family[ (string) $row['family_id'] ][] = array(
				'id'                 => (string) $row['id'],
				'participantId'      => (string) $row['participant_id'],
				'firstName'          => (string) $row['first_name'],
				'lastName'           => (string) $row['last_name'],
				'relationship'       => '' === $relationship ? null : $relationship,
				'isPrimaryContact'   => (bool) $row['is_primary_contact'],
				'canReportForFamily' => (bool) $row['can_report_for_family'],
				'current'            => self::is_current_person( $row, $today ),
			);
		}
		return $by_family;
	}

	/**
	 * Shape one family for the Families tab.
	 *
	 * @param array<string,mixed>       $row     Family row with its group_label.
	 * @param list<array<string,mixed>> $members Members from directory_family_members().
	 * @return array<string,mixed>
	 */
	private static function directory_family_entry( array $row, array $members ): array {
		return array(
			'id'          => (string) $row['id'],
			'groupId'     => (int) $row['group_id'],
			'groupLabel'  => (string) ( $row['group_label'] ?? '' ),
			'name'        => (string) $row['name'],
			'memberCount' => count( $members ),
			'members'     => $members,
			'createdAt'   => (string) $row['created_at'],
			'updatedAt'   => (string) $row['updated_at'],
		);
	}

	/**
	 * Whether a person is in the congregation today: active, and their last
	 * day has not passed.
	 *
	 * @param array<string,mixed> $person Row with `active` and `leave_date`.
	 * @param string              $today  Site date.
	 */
	public static function is_current_person( array $person, string $today ): bool {
		$leave_date = (string) ( $person['leave_date'] ?? '' );
		return 1 === (int) ( $person['active'] ?? 0 ) && ( '' === $leave_date || $leave_date >= $today );
	}

	/**
	 * Return one authenticated emergency family projection.
	 *
	 * @param string $id Family identifier.
	 * @return array<string,mixed> Family detail.
	 */
	public static function get_family( string $id ): array {
		global $wpdb;
		$row      = self::get_family_row( $id );
		$group_id = (int) $row['group_id'];
		Security::require_group( $group_id, 'clm_view_emergency' );
		self::require_session_or_mobile();
		$members        = Tables::name( 'emergency_family_members' );
		$participants   = Tables::name( 'participants' );
		$member_rows    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT m.*, p.first_name, p.last_name FROM %i m INNER JOIN %i p ON p.id = m.participant_id WHERE m.family_id = %s ORDER BY p.last_name, p.first_name',
				$members,
				$participants,
				$id
			),
			ARRAY_A
		) ?? array();
		$record_table   = Tables::name( 'emergency_records' );
		$record         = $wpdb->get_row( $wpdb->prepare( 'SELECT id, source, consent_version, consent_hash, consented_at, submitted_at, created_at, updated_at FROM %i WHERE family_id = %s', $record_table, $id ), ARRAY_A );
		$invite_table   = Tables::name( 'emergency_invites' );
		$invites        = $wpdb->get_results( $wpdb->prepare( 'SELECT id, label, expires_at, disabled, max_uses, use_count, last_used_at, created_at FROM %i WHERE family_id = %s ORDER BY created_at DESC LIMIT 100', $invite_table, $id ), ARRAY_A ) ?? array();
		$family_private = self::get_family_private( $row );
		Security::require_audit( 'emergency.family.reveal', 'emergency_family', $id, $group_id );
		return array(
			'id'            => $row['id'],
			'groupId'       => (int) $row['group_id'],
			'name'          => $row['name'],
			'notes'         => '' === (string) ( $family_private['notes'] ?? '' ) ? null : $family_private['notes'],
			'createdAt'     => $row['created_at'],
			'updatedAt'     => $row['updated_at'],
			// A change and a record may say which version they change (expectedUpdatedAt). An app asks only a plugin that says so.
			'checksVersion' => true,
			'members'       => array_map(
				static fn( array $m ): array => array(
					'id'                 => $m['id'],
					'participantId'      => $m['participant_id'],
					'firstName'          => $m['first_name'],
					'lastName'           => $m['last_name'],
					'relationship'       => $m['relationship'],
					'isPrimaryContact'   => (bool) $m['is_primary_contact'],
					'canReportForFamily' => (bool) ( $m['can_report_for_family'] ?? false ),
				),
				$member_rows
			),
			'record'        => $record ? array(
				'id'             => $record['id'],
				'source'         => $record['source'],
				'consentVersion' => $record['consent_version'],
				'consentHash'    => $record['consent_hash'],
				'consentedAt'    => $record['consented_at'],
				'submittedAt'    => $record['submitted_at'],
				'createdAt'      => $record['created_at'],
				'updatedAt'      => $record['updated_at'],
			) : null,
			'invites'       => array_map(
				static fn( array $i ): array => array(
					'id'         => $i['id'],
					'label'      => $i['label'],
					'expiresAt'  => $i['expires_at'],
					'disabled'   => (bool) $i['disabled'],
					'maxUses'    => (int) $i['max_uses'],
					'useCount'   => (int) $i['use_count'],
					'lastUsedAt' => $i['last_used_at'],
					'createdAt'  => $i['created_at'],
				),
				$invites
			),
		);
	}

	/**
	 * Create an emergency family.
	 *
	 * @param array<string,mixed> $input Family values and members.
	 * @return array<string,mixed> Created family detail.
	 */
	public static function create_family( array $input ): array {
		return self::get_family( self::store_new_family( $input ) );
	}

	/**
	 * Create a family from the Families tab: the same rules as create_family(),
	 * and an answer without emergency details.
	 *
	 * @param array<string,mixed> $input Family values and members.
	 * @return array<string,mixed> Created family with its notes.
	 */
	public static function create_directory_family( array $input ): array {
		return self::get_directory_family( self::store_new_family( $input ) );
	}

	/**
	 * Check and store a new family.
	 *
	 * @param array<string,mixed> $input Family values and members.
	 * @return string The new family's identifier.
	 */
	private static function store_new_family( array $input ): string {
		global $wpdb;
		$group_id = Input::integer( $input['groupId'] ?? 0, 1, PHP_INT_MAX, 'groupId' );
		Security::require_group( $group_id, 'clm_manage_emergency' );
		self::require_session_or_mobile();
		$id  = Input::uuid();
		$now = Input::now();
		Db::transaction(
			static function () use ( $wpdb, $input, $group_id, $id, $now ): void {
				Security::lock_active_group_for_write( $group_id, 'clm_manage_emergency' );
				$notes = Input::textarea( $input['notes'] ?? '', 1000, 'notes' );
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'emergency_families' ),
						array(
							'id'                        => $id,
							'group_id'                  => $group_id,
							'name'                      => Input::text( $input['name'] ?? '', 140, 'name', true ),
							'notes'                     => null,
							'private_payload_encrypted' => Security::encrypt_json( array( 'notes' => $notes ), 'emergency.family', $id, $group_id ),
							'created_at'                => $now,
							'updated_at'                => $now,
						)
					)
				);
				self::replace_members( $id, $group_id, $input['members'] ?? array() );
			}
		);
		Security::audit( 'emergency.family.create', 'emergency_family', $id, $group_id );
		return $id;
	}

	/**
	 * Update an emergency family.
	 *
	 * @param string              $id    Family identifier.
	 * @param array<string,mixed> $input Changed family values.
	 * @return array<string,mixed> Updated family detail.
	 */
	public static function update_family( string $id, array $input ): array {
		return self::get_family( self::store_family_changes( $id, $input ) );
	}

	/**
	 * Update a family from the Families tab: the same rules as update_family(),
	 * and an answer without emergency details.
	 *
	 * @param string              $id    Family identifier.
	 * @param array<string,mixed> $input Changed family values; notes that are left out stay as they are.
	 * @return array<string,mixed> Updated family with its notes.
	 */
	public static function update_directory_family( string $id, array $input ): array {
		return self::get_directory_family( self::store_family_changes( $id, $input ) );
	}

	/**
	 * Check and store changes to a family.
	 *
	 * With expectedUpdatedAt, the updatedAt the editor read, a family somebody
	 * changed since is left as it is (409 stale_row). Apps from before plugin
	 * 0.1.342 do not send it.
	 *
	 * @param string              $id    Family identifier.
	 * @param array<string,mixed> $input Changed family values.
	 * @return string The family's identifier.
	 * @throws Domain_Error When the family was changed since, or the change is not allowed.
	 */
	private static function store_family_changes( string $id, array $input ): string {
		global $wpdb;
		$id        = Input::id( $id );
		$row       = self::get_family_row( $id );
		$old_group = (int) $row['group_id'];
		Security::require_group( $old_group, 'clm_manage_emergency' );
		self::require_session_or_mobile();
		if ( array_key_exists( 'expectedUpdatedAt', $input ) ) {
			$input['expectedUpdatedAt'] = Input::expected_updated_at( $input['expectedUpdatedAt'] );
		}
		$requested_group = isset( $input['groupId'] )
			? Input::integer( $input['groupId'], 1, PHP_INT_MAX, 'groupId' )
			: null;
		if ( null !== $requested_group ) {
			Security::require_group( $requested_group, 'clm_manage_emergency' );
		}
		$new_group = $old_group;
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $id, $input, $requested_group, &$old_group, &$new_group ): void {
				Db::transaction(
					static function () use ( $wpdb, $id, $input, $requested_group, &$old_group, &$new_group ): void {
						$table = Tables::name( 'emergency_families' );
						Db::clear_error();
						$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'The emergency family could not be locked.' );
						}
						if ( ! $locked ) {
							throw new Domain_Error( 'Emergency family not found.', 404, 'not_found' );
						}
						$old_group = (int) $locked['group_id'];
						Security::require_group( $old_group, 'clm_manage_emergency' );
						$new_group = null !== $requested_group ? $requested_group : $old_group;
						Security::require_group( $new_group, 'clm_manage_emergency' );
						Security::lock_active_group_for_write( $new_group, 'clm_manage_emergency' );
						if ( array_key_exists( 'expectedUpdatedAt', $input ) && $input['expectedUpdatedAt'] !== (string) $locked['updated_at'] ) {
							throw new Domain_Error( 'This family was changed after you opened it, so nothing was saved. If you wrote something, copy it first. Then close this, open the family again, and make your change.', 409, 'stale_row' );
						}
						if ( $new_group !== $old_group && self::has_group_bound_data( $id ) ) {
							throw new Domain_Error( 'A family with members or emergency information cannot change its group here. To move the whole family, go to Groups in WordPress, choose Group builder and move all its members together.', 409, 'rekey_required' );
						}
						$data = array(
							'group_id'   => $new_group,
							'updated_at' => Input::now_after( (string) $locked['updated_at'] ),
						);
						if ( array_key_exists( 'name', $input ) ) {
							$data['name'] = Input::text( $input['name'], 140, 'name', true );
						}
						if ( array_key_exists( 'notes', $input ) || $new_group !== $old_group ) {
							$private = self::get_family_private( $locked );
							if ( array_key_exists( 'notes', $input ) ) {
								$private['notes'] = Input::textarea( $input['notes'], 1000, 'notes' );
							}
							$data['private_payload_encrypted'] = Security::encrypt_json( $private, 'emergency.family', $id, $new_group );
						}
						$data['notes'] = null;
						Db::assert_write( $wpdb->update( $table, $data, array( 'id' => $id ) ) );
						if ( array_key_exists( 'members', $input ) ) {
							self::replace_members( $id, $new_group, $input['members'] );
						}
					}
				);
			}
		);
		Security::audit( 'emergency.family.update', 'emergency_family', $id, $new_group, 'success', array( 'movedGroup' => $new_group !== $old_group ) );
		return $id;
	}

	/**
	 * Delete a family and all dependent emergency workflow data.
	 *
	 * @param string $id Family identifier.
	 */
	public static function delete_family( string $id ): void {
		global $wpdb;
		$id       = Input::id( $id );
		$row      = self::get_family_row( $id );
		$group_id = (int) $row['group_id'];
		Security::require_group( $group_id, 'clm_manage_emergency' );
		self::require_session_or_mobile();
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $id ): void {
				Db::transaction(
					static function () use ( $wpdb, $id ): void {
						self::lock_family_invitation_range( $id );
						$family_table = Tables::name( 'emergency_families' );
						Db::clear_error();
						$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s FOR UPDATE', $family_table, $id ), ARRAY_A );
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'The emergency family could not be locked.' );
						}
						if ( ! $locked ) {
							throw new Domain_Error( 'Emergency family not found.', 404, 'not_found' );
						}
						$group_id = (int) $locked['group_id'];
						Security::require_fresh_cap( \CLM\OverseerSuite\Capabilities::MANAGE_EMERGENCY );
						Security::require_group( $group_id, 'clm_manage_emergency' );
						self::require_session_or_mobile();
						$sessions = Tables::name( 'public_sessions' );
						Db::assert_write( $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE purpose = 'emergency' AND target_id = %s", $sessions, $id ) ), 'Public form sessions could not be removed.' );
						foreach ( array( 'emergency_deletion_requests', 'emergency_invites', 'emergency_records', 'emergency_family_members' ) as $suffix ) {
							Db::assert_write( $wpdb->delete( Tables::name( $suffix ), array( 'family_id' => $id ), array( '%s' ) ), 'Dependent emergency data could not be removed.' );
						}
						$deleted = Db::assert_write(
							$wpdb->delete(
								$family_table,
								array(
									'id'       => $id,
									'group_id' => $group_id,
								),
								array( '%s', '%d' )
							),
							'Emergency family could not be removed.'
						);
						if ( 1 !== $deleted ) {
							throw new \RuntimeException( 'Emergency family could not be removed exactly once.' );
						}
						Security::require_audit( 'emergency.family.delete', 'emergency_family', $id, $group_id );
						Emergency_Info_Request::note_family_change();
					}
				);
			}
		);
	}

	/**
	 * Whether the secure link's form may replace a family's record.
	 *
	 * It may when there is none, or when the family gave the details itself.
	 * What an overseer entered, or what was imported, must first be reviewed
	 * or deleted by an authorized overseer.
	 *
	 * @param string|null $source The record's source, or null when there is no record.
	 */
	public static function link_form_may_replace( ?string $source ): bool {
		return null === $source || in_array( $source, self::FAMILY_SOURCES, true );
	}

	/**
	 * Create or update a manual emergency record.
	 *
	 * With expectedUpdatedAt, the updatedAt of the record the editor opened (null
	 * when there was none), what the family itself or another overseer saved since
	 * is never replaced (409 stale_row). Apps from before plugin 0.1.342 do not
	 * send it.
	 *
	 * @param string              $family_id Family identifier.
	 * @param array<string,mixed> $input     Protected record values.
	 * @return array<string,mixed> Record write result.
	 * @throws Domain_Error When the record was changed since, or holds the family's own consent.
	 */
	public static function upsert_record( string $family_id, array $input ): array {
		global $wpdb;
		$family_id = Input::id( $family_id, 'familyId' );
		$family    = self::get_family_row( $family_id );
		$group_id  = (int) $family['group_id'];
		Security::require_group( $group_id, 'clm_manage_emergency' );
		self::require_session_or_mobile();
		$versioned = array_key_exists( 'expectedUpdatedAt', $input );
		$expected  = Input::expected_updated_at( $input['expectedUpdatedAt'] ?? null );
		unset( $input['expectedUpdatedAt'] );
		$payload = self::overseer_payload( $input['payload'] ?? $input );
		$table   = Tables::name( 'emergency_records' );
		return Db::transaction(
			static function () use ( $wpdb, $family_id, &$group_id, $payload, $table, $versioned, $expected ): array {
				$families      = Tables::name( 'emergency_families' );
				$locked_family = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s FOR UPDATE', $families, $family_id ), ARRAY_A );
				if ( ! $locked_family ) {
					throw new Domain_Error( 'Emergency family not found.', 404, 'not_found' );
				}
				$group_id = (int) $locked_family['group_id'];
				Security::require_group( $group_id, 'clm_manage_emergency' );
				$existing = self::locked_record_for_manual_update( $family_id );
				if ( $versioned && ! self::is_record_version( $existing, $expected ) ) {
					throw new Domain_Error( 'The family, or another overseer, saved newer emergency details after you opened these, so nothing was saved. If you wrote something, copy it first. Then close this, open the details again, and make your change.', 409, 'stale_row' );
				}
				$id                     = $existing ? (string) $existing['id'] : Input::uuid();
				$now                    = Input::now_after( $existing ? (string) $existing['updated_at'] : null );
				$payload['entrySource'] = 'overseer_entry';
				$payload['receivedAt']  = gmdate( DATE_ATOM );
				$encrypted              = Security::encrypt_json( $payload, 'emergency_record', $id, $group_id );
				$values                 = array(
					'family_id'         => $family_id,
					'group_id'          => $group_id,
					'encrypted_payload' => $encrypted,
					'source'            => 'overseer_entry',
					'consent_version'   => null,
					'consent_hash'      => null,
					'consented_at'      => null,
					'submitted_at'      => $now,
					// Entered again, so a row that waited for deletion is shown again.
					'deleted_at'        => null,
					'updated_at'        => $now,
				);
				if ( $existing ) {
					Db::assert_write( $wpdb->update( $table, $values, array( 'id' => $id ) ) );
				} else {
					$values += array(
						'id'         => $id,
						'created_at' => $now,
					);
					Db::assert_write( $wpdb->insert( $table, $values ) );
				}
				Security::audit( 'emergency.record.write', 'emergency_record', $id, $group_id );
				Emergency_Info_Request::note_family_answer( $family_id );
				return array(
					'id'        => $id,
					'familyId'  => $family_id,
					'updatedAt' => $now,
				);
			}
		);
	}

	/**
	 * Reveal one encrypted emergency record after browser-session authorization.
	 *
	 * @param string $id Record identifier.
	 * @return array<string,mixed> Decrypted record projection.
	 * @throws Domain_Error When the record does not exist.
	 * @throws \RuntimeException When decryption fails.
	 */
	public static function reveal_record( string $id ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'emergency_records' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Emergency record not found.', 404, 'not_found' );
		}
		$group_id = (int) $row['group_id'];
		Security::require_group( $group_id, 'clm_view_emergency' );
		self::require_session_or_mobile();
		try {
			$payload = Security::decrypt_json( $row['encrypted_payload'], 'emergency_record', $id, $group_id );
		} catch ( \Throwable $error ) {
			Security::audit( 'emergency.record.reveal', 'emergency_record', $id, $group_id, 'failure' );
			throw new \RuntimeException( 'Emergency record could not be opened.' );
		}
		Security::require_audit( 'emergency.record.reveal', 'emergency_record', $id, $group_id );
		return array(
			'id'             => $id,
			'familyId'       => $row['family_id'],
			'groupId'        => $group_id,
			'source'         => $row['source'],
			'payload'        => $payload,
			'consentVersion' => $row['consent_version'],
			'consentHash'    => $row['consent_hash'],
			'consentedAt'    => $row['consented_at'],
			'submittedAt'    => $row['submitted_at'],
			'createdAt'      => $row['created_at'],
			'updatedAt'      => $row['updated_at'],
		);
	}

	/**
	 * Return only the contacts in a family's emergency record, for a signed
	 * administrator phone to show read-only.
	 *
	 * Names, the emergency contact's relationship, and phone numbers. Emails,
	 * addresses and notes stay in WordPress. The phone's signed request
	 * (device, emergency:read scope, signature, timestamp and nonce) stands in
	 * for the browser session the full record needs; the live group permission
	 * is still checked and every read is audited.
	 *
	 * @param string $id Family identifier.
	 * @return array{familyId:string,familyName:string,household:?array<string,string>,emergency:?array<string,?string>,updatedAt:?string}
	 * @throws \RuntimeException When the record cannot be read or opened safely.
	 */
	public static function mobile_contacts( string $id ): array {
		global $wpdb;
		$id       = Input::id( $id );
		$family   = self::get_family_row( $id );
		$group_id = (int) $family['group_id'];
		Security::require_group( $group_id, 'clm_view_emergency' );
		Db::clear_error();
		$record = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, encrypted_payload, updated_at FROM %i WHERE family_id = %s AND group_id = %d AND deleted_at IS NULL',
				Tables::name( 'emergency_records' ),
				$id,
				$group_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The emergency record could not be read safely.' );
		}
		$contacts = array(
			'familyId'   => $id,
			'familyName' => (string) $family['name'],
			'household'  => null,
			'emergency'  => null,
			'updatedAt'  => null,
		);
		if ( is_array( $record ) ) {
			$record_id = (string) $record['id'];
			try {
				$payload = Security::decrypt_json( (string) $record['encrypted_payload'], 'emergency_record', $record_id, $group_id );
			} catch ( \Throwable $error ) {
				Security::audit( 'mobile.emergency.contacts', 'emergency_record', $record_id, $group_id, 'failure' );
				throw new \RuntimeException( 'Emergency record could not be opened.' );
			}
			$contacts['household'] = self::mobile_contact( $payload['contactName'] ?? '', $payload['contactPhone'] ?? '' );
			$contacts['emergency'] = self::mobile_contact( $payload['emergencyContactName'] ?? '', $payload['emergencyContactPhone'] ?? '', $payload['emergencyContactRelationship'] ?? '' );
			$contacts['updatedAt'] = (string) $record['updated_at'];
		}
		Security::require_audit( 'mobile.emergency.contacts', 'emergency_family', $id, $group_id, 'success', array( 'hasRecord' => is_array( $record ) ) );
		return $contacts;
	}

	/**
	 * Shape one contact for the phone, or null when the record has none.
	 *
	 * @param mixed $name         Stored name.
	 * @param mixed $phone        Stored phone number.
	 * @param mixed $relationship Stored relationship, for the emergency contact only.
	 * @return array{name:string,phone:string,relationship?:?string}|null
	 */
	private static function mobile_contact( mixed $name, mixed $phone, mixed $relationship = null ): ?array {
		$name  = is_string( $name ) ? trim( $name ) : '';
		$phone = is_string( $phone ) ? trim( $phone ) : '';
		if ( '' === $name && '' === $phone ) {
			return null;
		}
		$contact = array(
			'name'  => $name,
			'phone' => $phone,
		);
		if ( null !== $relationship ) {
			$relationship            = is_string( $relationship ) ? trim( $relationship ) : '';
			$contact['relationship'] = '' === $relationship ? null : $relationship;
		}
		return $contact;
	}

	/**
	 * Return the signed device's household emergency record.
	 *
	 * Only the family's primary contact, or a member ticked to report for the
	 * family, sees the record (canEdit). Other members learn only whether a
	 * family and a record exist. A publisher in no family gets hasFamily false.
	 * Contract: contracts/fixtures/mobile-self-emergency-info-v1.json.
	 *
	 * @param string $participant_id Participant identifier.
	 * @return array{familyId:?string,familyName:?string,hasFamily:bool,canEdit:bool,hasRecord:bool,payload:?array<string,mixed>,updatedAt:?string}
	 * @throws \RuntimeException When the emergency family or record cannot be read or opened safely.
	 */
	public static function get_self_emergency_info( string $participant_id ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		Participants::row_for_self_service( $participant_id );
		$member = self::self_household( $participant_id, false );
		if ( null === $member ) {
			return self::self_response( null, false, null );
		}
		$family_id = (string) $member['family_id'];
		$group_id  = (int) $member['group_id'];
		Db::clear_error();
		$record = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, encrypted_payload, updated_at FROM %i WHERE family_id = %s AND group_id = %d AND deleted_at IS NULL',
				Tables::name( 'emergency_records' ),
				$family_id,
				$group_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The emergency record could not be read safely.' );
		}
		$record   = is_array( $record ) ? $record : null;
		$can_edit = self::can_edit_household( $member );
		if ( ! $can_edit || null === $record ) {
			Security::require_audit(
				'mobile.emergency.self_read',
				'emergency_family',
				$family_id,
				$group_id,
				'success',
				array(
					'hasRecord' => null !== $record,
					'canEdit'   => $can_edit,
				)
			);
			return self::self_response( $member, null !== $record, null );
		}
		$record_id = (string) $record['id'];
		try {
			$payload = Security::decrypt_json( (string) $record['encrypted_payload'], 'emergency_record', $record_id, $group_id );
		} catch ( \Throwable $error ) {
			Security::audit( 'mobile.emergency.self_read', 'emergency_record', $record_id, $group_id, 'failure' );
			throw new \RuntimeException( 'Self emergency record could not be opened.' );
		}
		Security::require_audit(
			'mobile.emergency.self_read',
			'emergency_family',
			$family_id,
			$group_id,
			'success',
			array(
				'hasRecord' => true,
				'canEdit'   => true,
			)
		);
		return self::self_response( $member, true, $payload, (string) $record['updated_at'] );
	}

	/**
	 * Save the signed device's household emergency record.
	 *
	 * The phone never creates a family (409 emergency_no_family), only the
	 * primary contact or a member ticked to report for the family may save
	 * (403 emergency_not_primary), and the body names the updatedAt it read
	 * (null when there was no record; 409 stale_row otherwise). The record is
	 * stamped source=publisher_app; consent evidence already on it (from the
	 * public invitation form) is kept, both the columns and the payload copy,
	 * so the console still shows it and correction invitations still work.
	 *
	 * @param string              $participant_id Participant identifier.
	 * @param array<string,mixed> $input          The ten payload fields plus expectedUpdatedAt.
	 * @return array{familyId:?string,familyName:?string,hasFamily:bool,canEdit:bool,hasRecord:bool,payload:?array<string,mixed>,updatedAt:?string}
	 * @throws Domain_Error When the publisher, household, version or payload is not acceptable.
	 */
	public static function save_self_emergency_info( string $participant_id, array $input ): array {
		$participant_id = Input::id( $participant_id, 'participantId' );
		if ( ! array_key_exists( 'expectedUpdatedAt', $input ) ) {
			throw new Domain_Error( 'expectedUpdatedAt is required.' );
		}
		$expected = Input::expected_updated_at( $input['expectedUpdatedAt'] );
		unset( $input['expectedUpdatedAt'] );
		return \CLM\OverseerSuite\Access::with_provisioning_lock(
			static fn(): array => Db::transaction(
				static function () use ( $participant_id, $input, $expected ): array {
					global $wpdb;
					Participants::lock_for_self_service( $participant_id );
					$member = self::self_household( $participant_id, true );
					if ( null === $member ) {
						throw new Domain_Error( 'Ask your group overseer to add your family first.', 409, 'emergency_no_family' );
					}
					if ( ! self::can_edit_household( $member ) ) {
						throw new Domain_Error( "Only your family's primary contact can change this. Ask them or your group overseer.", 403, 'emergency_not_primary' );
					}
					$family_id = (string) $member['family_id'];
					$group_id  = (int) $member['group_id'];
					$table     = Tables::name( 'emergency_records' );
					Db::clear_error();
					$existing = $wpdb->get_row(
						$wpdb->prepare( 'SELECT id, group_id, encrypted_payload, source, consent_version, consent_hash, consented_at, deleted_at, updated_at FROM %i WHERE family_id = %s FOR UPDATE', $table, $family_id ),
						ARRAY_A
					);
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The emergency record could not be locked.' );
					}
					$existing = is_array( $existing ) ? $existing : null;
					if ( null !== $existing && (int) $existing['group_id'] !== $group_id ) {
						throw new \RuntimeException( 'The emergency record does not belong to the family group.' );
					}
					// A row waiting for deletion is not shown, so it counts as no record.
					$current = null !== $existing && null === $existing['deleted_at'] ? $existing : null;
					if ( ( null === $current ? null : (string) $current['updated_at'] ) !== $expected ) {
						throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
					}
					$payload = self::overseer_payload( $input );
					$id      = null !== $existing ? (string) $existing['id'] : Input::uuid();
					$now     = Input::now_after( null === $existing ? null : (string) $existing['updated_at'] );
					$consent = array(
						'consent_version' => null,
						'consent_hash'    => null,
						'consented_at'    => null,
					);
					if ( null !== $current && ( 'public_form' === (string) $current['source'] || null !== $current['consent_hash'] ) ) {
						$consent = array(
							'consent_version' => $current['consent_version'],
							'consent_hash'    => $current['consent_hash'],
							'consented_at'    => $current['consented_at'],
						);
						try {
							$previous = Security::decrypt_json( (string) $current['encrypted_payload'], 'emergency_record', $id, $group_id );
						} catch ( \Throwable $error ) {
							Security::audit( 'mobile.emergency.self_write', 'emergency_record', $id, $group_id, 'failure' );
							throw new \RuntimeException( 'Self emergency record could not be opened.' );
						}
						foreach ( self::CONSENT_PAYLOAD_KEYS as $key ) {
							if ( array_key_exists( $key, $previous ) ) {
								$payload[ $key ] = $previous[ $key ];
							}
						}
					}
					$payload['entrySource'] = 'publisher_app';
					$payload['receivedAt']  = gmdate( DATE_ATOM );
					$values                 = array(
						'family_id'         => $family_id,
						'group_id'          => $group_id,
						'encrypted_payload' => Security::encrypt_json( $payload, 'emergency_record', $id, $group_id ),
						'source'            => 'publisher_app',
						'submitted_at'      => $now,
						'deleted_at'        => null,
						'updated_at'        => $now,
					) + $consent;
					if ( null !== $existing ) {
						Db::assert_write( $wpdb->update( $table, $values, array( 'id' => $id ) ) );
					} else {
						$values += array(
							'id'         => $id,
							'created_at' => $now,
						);
						Db::assert_write( $wpdb->insert( $table, $values ) );
					}
					Security::require_audit( 'mobile.emergency.self_write', 'emergency_record', $id, $group_id, 'success', array( 'created' => null === $existing ) );
					Emergency_Info_Request::note_family_answer( $family_id );
					return self::self_response( $member, true, $payload, $now );
				}
			)
		);
	}

	/**
	 * Lightweight household summary for the signed device without decrypting the record.
	 *
	 * @param string $participant_id Participant identifier.
	 * @return array{familyId:string,familyName:string,canEdit:bool,recordUpdatedAt:?string}|null
	 * @throws \RuntimeException When the household or record metadata cannot be read safely.
	 */
	public static function get_self_household_summary( string $participant_id ): ?array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$member         = self::self_household( $participant_id, false );
		if ( null === $member ) {
			return null;
		}
		$family_id = (string) $member['family_id'];
		$group_id  = (int) $member['group_id'];
		Db::clear_error();
		$updated_at = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT updated_at FROM %i WHERE family_id = %s AND group_id = %d AND deleted_at IS NULL LIMIT 1',
				Tables::name( 'emergency_records' ),
				$family_id,
				$group_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The emergency record status could not be read safely.' );
		}
		return array(
			'familyId'        => $family_id,
			'familyName'      => (string) $member['family_name'],
			'canEdit'         => self::can_edit_household( $member ),
			'recordUpdatedAt' => is_string( $updated_at ) && '' !== $updated_at ? $updated_at : null,
		);
	}

	/**
	 * Confirm that the family's existing emergency details are still up to date.
	 *
	 * Bumps `updated_at` on the active record so any pending congregation-wide
	 * emergency info request is marked complete across all of the family's devices.
	 *
	 * @param string              $participant_id Participant identifier.
	 * @param array<string,mixed> $input          Must contain `expectedUpdatedAt` matching the current record.
	 * @return array{confirmed:true,familyId:string,updatedAt:string}
	 * @throws Domain_Error When the publisher has no family, cannot edit, has no record, or the record changed.
	 */
	public static function confirm_self_emergency_info( string $participant_id, array $input ): array {
		$participant_id = Input::id( $participant_id, 'participantId' );
		if ( ! array_key_exists( 'expectedUpdatedAt', $input ) || ! is_string( $input['expectedUpdatedAt'] ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $input['expectedUpdatedAt'] ) ) {
			throw new Domain_Error( 'expectedUpdatedAt is required.' );
		}
		$expected = $input['expectedUpdatedAt'];
		return \CLM\OverseerSuite\Access::with_provisioning_lock(
			static fn(): array => Db::transaction(
				static function () use ( $participant_id, $expected ): array {
					global $wpdb;
					Participants::lock_for_self_service( $participant_id );
					$member = self::self_household( $participant_id, true );
					if ( null === $member ) {
						throw new Domain_Error( 'Ask your group overseer to add your family first.', 409, 'emergency_no_family' );
					}
					if ( ! self::can_edit_household( $member ) ) {
						throw new Domain_Error( "Only your family's primary contact can confirm this. Ask them or your group overseer.", 403, 'emergency_not_primary' );
					}
					$family_id = (string) $member['family_id'];
					$group_id  = (int) $member['group_id'];
					$table     = Tables::name( 'emergency_records' );
					Db::clear_error();
					$existing = $wpdb->get_row(
						$wpdb->prepare( 'SELECT id, group_id, deleted_at, updated_at FROM %i WHERE family_id = %s FOR UPDATE', $table, $family_id ),
						ARRAY_A
					);
					if ( Db::has_error() ) {
						throw new \RuntimeException( 'The emergency record could not be locked.' );
					}
					if ( ! is_array( $existing ) || null !== $existing['deleted_at'] ) {
						throw new Domain_Error( 'Enter your family emergency details before confirming them.', 409, 'emergency_record_missing' );
					}
					if ( (int) $existing['group_id'] !== $group_id ) {
						throw new \RuntimeException( 'The emergency record does not belong to the family group.' );
					}
					if ( (string) $existing['updated_at'] !== $expected ) {
						throw new Domain_Error( 'Someone else changed this. Refresh and try again.', 409, 'stale_row' );
					}
					$id  = (string) $existing['id'];
					$now = Input::now_after( (string) $existing['updated_at'] );
					Db::assert_write( $wpdb->update( $table, array( 'updated_at' => $now ), array( 'id' => $id ) ) );
					Security::require_audit( 'mobile.emergency.self_confirm', 'emergency_record', $id, $group_id, 'success' );
					Emergency_Info_Request::note_family_answer( $family_id );
					return array(
						'confirmed' => true,
						'familyId'  => $family_id,
						'updatedAt' => $now,
					);
				}
			)
		);
	}

	/**
	 * Find the household a publisher belongs to, with their rights in it.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param bool   $lock           Whether to lock the member and family rows.
	 * @return array<string,mixed>|null Member row joined with its family, or null when in no family.
	 * @throws \RuntimeException When the membership cannot be read safely.
	 */
	private static function self_household( string $participant_id, bool $lock ): ?array {
		global $wpdb;
		$query = 'SELECT m.family_id, m.is_primary_contact, m.can_report_for_family, f.name AS family_name, f.group_id FROM %i m INNER JOIN %i f ON f.id = m.family_id WHERE m.participant_id = %s' . ( $lock ? ' FOR UPDATE' : '' );
		Db::clear_error();
		$row = $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both fixed queries are prepared here.
			$wpdb->prepare( $query, Tables::name( 'emergency_family_members' ), Tables::name( 'emergency_families' ), $participant_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Participant emergency family could not be checked safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether this member may see and change the household record on a phone,
	 * and so answer a request to look at it.
	 *
	 * @param array<string,mixed> $member Member row with `is_primary_contact` and `can_report_for_family`.
	 */
	public static function can_edit_household( array $member ): bool {
		return 1 === (int) ( $member['is_primary_contact'] ?? 0 ) || 1 === (int) ( $member['can_report_for_family'] ?? 0 );
	}

	/**
	 * Shape the self emergency response; payload only for a member who may edit.
	 *
	 * @param array<string,mixed>|null $member     Member row, or null when in no family.
	 * @param bool                     $has_record Whether the family has a record.
	 * @param array<string,mixed>|null $payload    Decrypted payload, or null to withhold it.
	 * @param string|null              $updated_at Record version, sent only with the payload.
	 * @return array{familyId:?string,familyName:?string,hasFamily:bool,canEdit:bool,hasRecord:bool,payload:?array<string,mixed>,updatedAt:?string}
	 */
	private static function self_response( ?array $member, bool $has_record, ?array $payload, ?string $updated_at = null ): array {
		return array(
			'familyId'   => null === $member ? null : (string) $member['family_id'],
			'familyName' => null === $member ? null : (string) $member['family_name'],
			'hasFamily'  => null !== $member,
			'canEdit'    => null !== $member && self::can_edit_household( $member ),
			'hasRecord'  => null !== $member && $has_record,
			'payload'    => null === $payload ? null : self::self_payload( $payload ),
			'updatedAt'  => null === $payload ? null : $updated_at,
		);
	}

	/**
	 * Keep only the household's own fields; consent evidence and stamps stay in WordPress.
	 *
	 * Every key is always present, and an empty field is null, as the contract
	 * fixture shows it.
	 *
	 * @param array<string,mixed> $payload Decrypted payload.
	 * @return array<string,mixed>
	 */
	private static function self_payload( array $payload ): array {
		$blank = static fn( mixed $value ): mixed => '' === $value ? null : $value;
		$out   = array();
		foreach ( self::SELF_PAYLOAD_KEYS as $key ) {
			$value = $payload[ $key ] ?? null;
			if ( 'currentAddress' === $key || 'emergencyAddress' === $key ) {
				$address = is_array( $value ) ? $value : array();
				$value   = array();
				foreach ( self::SELF_ADDRESS_KEYS as $part ) {
					$value[ $part ] = $blank( $address[ $part ] ?? null );
				}
			}
			$out[ $key ] = $blank( $value );
		}
		return $out;
	}

	/**
	 * Delete an emergency record after browser-session authorization.
	 *
	 * @param string $id Record identifier.
	 * @throws Domain_Error When the record does not exist.
	 * @throws \RuntimeException When the row or mandatory audit cannot be verified.
	 */
	public static function delete_record( string $id ): void {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'emergency_records' );
		Db::clear_error();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The emergency record could not be read.' );
		}
		if ( ! $row ) {
			throw new Domain_Error( 'Emergency record not found.', 404, 'not_found' );
		}
		$group_id = (int) $row['group_id'];
		Security::require_group( $group_id, 'clm_manage_emergency' );
		self::require_session_or_mobile();
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $id, $table ): void {
				Db::transaction(
					static function () use ( $wpdb, $id, $table ): void {
						Db::clear_error();
						$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'The emergency record could not be locked.' );
						}
						if ( ! $locked ) {
							throw new Domain_Error( 'Emergency record not found.', 404, 'not_found' );
						}
						$group_id = (int) $locked['group_id'];
						Security::require_fresh_cap( \CLM\OverseerSuite\Capabilities::MANAGE_EMERGENCY );
						Security::require_group( $group_id, 'clm_manage_emergency' );
						self::require_session_or_mobile();
						$deleted = Db::assert_write(
							$wpdb->delete(
								$table,
								array(
									'id'       => $id,
									'group_id' => $group_id,
								),
								array( '%s', '%d' )
							),
							'Emergency record could not be removed.'
						);
						if ( 1 !== $deleted ) {
							throw new \RuntimeException( 'Emergency record could not be removed exactly once.' );
						}
						Security::require_audit( 'emergency.record.delete', 'emergency_record', $id, $group_id );
					}
				);
			}
		);
	}

	/**
	 * Issue an expiring emergency public-form invitation.
	 *
	 * @param string              $family_id Family identifier.
	 * @param array<string,mixed> $input     Invitation options.
	 * @return array<string,mixed> One-time invitation details.
	 * @throws Domain_Error When the expiry is outside policy or another invitation is active.
	 */
	public static function issue_invite( string $family_id, array $input ): array {
		global $wpdb;
		$family_id = Input::id( $family_id, 'familyId' );
		$family    = self::get_family_row( $family_id );
		$group_id  = (int) $family['group_id'];
		Security::require_group( $group_id, 'clm_manage_emergency' );
		try {
			\CLM\OverseerSuite\Public_Forms::require_privacy_policy_url();
		} catch ( \Throwable ) {
			throw new Domain_Error( 'Publish a same-origin HTTPS Privacy Policy before issuing invitations.', 409, 'privacy_policy_required' );
		}
		$secret  = \CLM\OverseerSuite\Public_Forms::generate_invite_secret();
		$id      = Input::uuid();
		$link    = \CLM\OverseerSuite\Public_Forms::emergency_invite_url( $secret['token'] );
		$now     = current_datetime();
		$expires = isset( $input['expiresAt'] ) ? Input::date( $input['expiresAt'], 'expiresAt' ) : $now->modify( '+14 days' )->format( 'Y-m-d' );
		$today   = $now->format( 'Y-m-d' );
		$latest  = $now->modify( '+' . self::MAX_INVITE_DAYS . ' days' )->format( 'Y-m-d' );
		if ( $expires < $today || $expires > $latest ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'Emergency invitations must expire between today and %d days from now.', self::MAX_INVITE_DAYS ), 400, 'invalid_expiry' );
		}
		$max = isset( $input['maxUses'] ) ? Input::integer( $input['maxUses'], 1, 10, 'maxUses' ) : 1;
		Db::transaction(
			static function () use ( $wpdb, $family_id, &$group_id, $secret, $id, $expires, $max, $input ): void {
				self::lock_family_invitation_range( $family_id );
				$families = Tables::name( 'emergency_families' );
				Db::clear_error();
				$locked_family = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s FOR UPDATE', $families, $family_id ), ARRAY_A );
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The emergency family could not be locked.' );
				}
				if ( ! $locked_family ) {
					throw new Domain_Error( 'Emergency family not found.', 404, 'not_found' );
				}
				$group_id = (int) $locked_family['group_id'];
				Security::require_group( $group_id, 'clm_manage_emergency' );
				$invites = Tables::name( 'emergency_invites' );
				Db::clear_error();
				$active_invite = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE family_id = %s AND disabled = 0 AND expires_at > UTC_TIMESTAMP() AND use_count < max_uses ORDER BY created_at DESC LIMIT 1 FOR UPDATE',
						$invites,
						$family_id
					)
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'Active emergency invitations could not be checked.' );
				}
				if ( null !== $active_invite ) {
					throw new Domain_Error( 'An active emergency invitation already exists. Revoke it before creating another.', 409, 'active_invite_exists' );
				}
				Db::assert_write(
					$wpdb->insert(
						$invites,
						array(
							'id'           => $id,
							'family_id'    => $family_id,
							'group_id'     => $group_id,
							'token_hash'   => $secret['token_hash'],
							'label'        => Input::text( $input['label'] ?? '', 120, 'label' ),
							'expires_at'   => $expires . ' 23:59:59',
							'disabled'     => 0,
							'max_uses'     => $max,
							'use_count'    => 0,
							'last_used_at' => null,
							'created_at'   => Input::now(),
							'updated_at'   => Input::now(),
						)
					)
				);
				$groups = Tables::name( 'groups' );
				Db::clear_error();
				$active_group = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
						$groups,
						$group_id
					)
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The invitation group could not be locked.' );
				}
				if ( null === $active_group || (int) $active_group !== $group_id ) {
					throw new Domain_Error( 'The family group is no longer active.', 409, 'group_inactive' );
				}
				Security::require_audit(
					'emergency.invite.issue',
					'emergency_invite',
					$id,
					$group_id,
					'success',
					array(
						'expiresAt' => $expires,
						'maxUses'   => $max,
					)
				);
			}
		);
		return array(
			'id'        => $id,
			'token'     => $secret['token'],
			'link'      => $link,
			'expiresAt' => $expires,
			'maxUses'   => $max,
		);
	}

	/**
	 * Lock the complete invitation range for one family before locking the family.
	 *
	 * Public intake and the group builder use invite -> family ordering. Acquiring
	 * the indexed family range, including its insertion gap, gives invitation
	 * issuance and family deletion the same order and prevents new credentials
	 * from appearing between validation and mutation.
	 *
	 * @param string $family_id Validated family identifier.
	 * @return list<string> Locked invitation identifiers.
	 * @throws \LogicException When called outside a managed transaction.
	 * @throws \RuntimeException When the range cannot be proven complete.
	 */
	private static function lock_family_invitation_range( string $family_id ): array {
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'Emergency family invitation locks require a managed transaction.' );
		}
		global $wpdb;
		Db::clear_error();
		$locked = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE family_id = %s ORDER BY BINARY id LIMIT %d FOR UPDATE',
				Tables::name( 'emergency_invites' ),
				$family_id,
				self::FAMILY_INVITE_LOCK_LIMIT + 1
			)
		);
		if ( Db::has_error() || ! is_array( $locked ) || count( $locked ) > self::FAMILY_INVITE_LOCK_LIMIT ) {
			throw new \RuntimeException( 'Emergency family invitations could not be locked.' );
		}
		return array_map( 'strval', $locked );
	}

	/**
	 * Revoke an emergency invitation.
	 *
	 * @param string $id Invitation identifier.
	 * @throws Domain_Error When the invitation does not exist.
	 * @throws \RuntimeException When the row or mandatory audit cannot be verified.
	 */
	public static function revoke_invite( string $id ): void {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'emergency_invites' );
		Db::clear_error();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The emergency invitation could not be read.' );
		}
		if ( ! $row ) {
			throw new Domain_Error( 'Invite not found.', 404, 'not_found' );
		}
		$group_id = (int) $row['group_id'];
		Security::require_group( $group_id, 'clm_manage_emergency' );
		self::require_session_or_mobile();
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $id, $table ): void {
				Db::transaction(
					static function () use ( $wpdb, $id, $table ): void {
						Db::clear_error();
						$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id, disabled, revoked_at FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'The emergency invitation could not be locked.' );
						}
						if ( ! $locked ) {
							throw new Domain_Error( 'Invite not found.', 404, 'not_found' );
						}
						$group_id = (int) $locked['group_id'];
						Security::require_fresh_cap( \CLM\OverseerSuite\Capabilities::MANAGE_EMERGENCY );
						Security::require_group( $group_id, 'clm_manage_emergency' );
						self::require_session_or_mobile();
						if ( 0 !== (int) ( $locked['disabled'] ?? 0 ) ) {
							return;
						}
						$now     = Input::now();
						$updated = Db::assert_write(
							$wpdb->update(
								$table,
								array(
									'disabled'   => 1,
									'revoked_at' => $now,
									'updated_at' => $now,
								),
								array(
									'id'       => $id,
									'group_id' => $group_id,
									'disabled' => 0,
								),
								array( '%d', '%s', '%s' ),
								array( '%s', '%d', '%d' )
							),
							'Emergency invitation could not be revoked.'
						);
						if ( 1 !== $updated ) {
							throw new \RuntimeException( 'Emergency invitation could not be revoked exactly once.' );
						}
						Security::require_audit( 'emergency.invite.revoke', 'emergency_invite', $id, $group_id );
					}
				);
			}
		);
	}

	/**
	 * List deletion requests in authorized groups.
	 *
	 * @param int|null $group_id Optional group filter.
	 * @return list<array<string,mixed>> Deletion-request summaries.
	 */
	public static function deletion_requests( ?int $group_id = null ): array {
		global $wpdb;
		$groups = Security::current_user_groups();
		if ( null !== $group_id ) {
			Security::require_group( $group_id, 'clm_manage_emergency' );
			$groups = array( $group_id );
		}
		if ( ! $groups ) {
			return array();
		}
		foreach ( $groups as $id ) {
			Security::require_group( $id, 'clm_manage_emergency' );
		}
		$table = Tables::name( 'emergency_deletion_requests' );
		$in    = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $in is generated solely from %d tokens and values remain prepare arguments.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, family_id, group_id, status, requested_at, created_at, resolved_at, resolved_by FROM %i WHERE group_id IN ({$in}) ORDER BY requested_at DESC LIMIT 500", $table, ...$groups ), ARRAY_A ) ?? array();
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return array_map(
			static fn( array $r ): array => array(
				'id'          => $r['id'],
				'familyId'    => $r['family_id'],
				'groupId'     => (int) $r['group_id'],
				'status'      => $r['status'],
				'requestedAt' => $r['requested_at'],
				'createdAt'   => $r['created_at'],
				'resolvedAt'  => $r['resolved_at'],
				'resolvedBy'  => null === $r['resolved_by'] ? null : (int) $r['resolved_by'],
			),
			$rows
		);
	}

	/**
	 * Reveal one encrypted data-subject deletion request.
	 *
	 * @param string $id Request identifier.
	 * @return array<string,mixed> Decrypted request projection.
	 * @throws Domain_Error When the request does not exist.
	 * @throws \RuntimeException When decryption fails.
	 */
	public static function reveal_deletion_request( string $id ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'emergency_deletion_requests' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( ! $row ) {
			throw new Domain_Error( 'Deletion request not found.', 404, 'not_found' );
		}
		$group_id = (int) $row['group_id'];
		Security::require_group( $group_id, 'clm_manage_emergency' );
		self::require_session_or_mobile();
		try {
			$payload = Security::decrypt_json( $row['encrypted_payload'], 'emergency_deletion_request', $id, $group_id );
		} catch ( \Throwable $error ) {
			Security::audit( 'emergency.deletion_request.reveal', 'emergency_deletion_request', $id, $group_id, 'failure' );
			throw new \RuntimeException( 'Deletion request could not be opened.' );
		}
		Security::require_audit( 'emergency.deletion_request.reveal', 'emergency_deletion_request', $id, $group_id );
		return array(
			'id'          => $id,
			'familyId'    => $row['family_id'],
			'groupId'     => $group_id,
			'status'      => $row['status'],
			'payload'     => $payload,
			'requestedAt' => $row['requested_at'],
			'createdAt'   => $row['created_at'],
			'resolvedAt'  => $row['resolved_at'],
		);
	}

	/**
	 * Resolve a deletion request and optionally delete the family record.
	 *
	 * @param string $id            Request identifier.
	 * @param bool   $delete_record Whether to delete the current emergency record.
	 * @return array<string,mixed> Resolution result.
	 */
	public static function resolve_deletion_request( string $id, bool $delete_record ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'emergency_deletion_requests' );
		self::require_session_or_mobile();
		return Db::transaction(
			static function () use ( $wpdb, $id, $delete_record, $table ): array {
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A );
				if ( ! $row ) {
					throw new Domain_Error( 'Deletion request not found.', 404, 'not_found' );
				}
				$group_id = (int) $row['group_id'];
				Security::require_group( $group_id, 'clm_manage_emergency' );
				if ( 'open' !== $row['status'] ) {
					throw new Domain_Error( 'Deletion request has already been resolved.', 409, 'already_resolved' );
				}
				if ( $delete_record && $row['family_id'] ) {
					Db::assert_write( $wpdb->delete( Tables::name( 'emergency_records' ), array( 'family_id' => $row['family_id'] ), array( '%s' ) ), 'The emergency record could not be deleted.' );
				}
				Db::assert_write(
					$wpdb->update(
						$table,
						array(
							'status'      => 'resolved',
							'resolved_at' => Input::now(),
							'resolved_by' => get_current_user_id(),
						),
						array( 'id' => $id )
					)
				);
				Security::audit( 'emergency.deletion_request.resolve', 'emergency_deletion_request', $id, $group_id, 'success', array( 'recordDeleted' => $delete_record ) );
				return array(
					'success'       => true,
					'recordDeleted' => $delete_record,
				);
			}
		);
	}

	/**
	 * Replace a family's group-scoped participant membership.
	 *
	 * @param string $family_id Family identifier.
	 * @param int    $group_id  Family group identifier.
	 * @param mixed  $raw       Untrusted member list.
	 * @throws Domain_Error When member ownership or primary-contact rules fail.
	 */
	private static function replace_members( string $family_id, int $group_id, mixed $raw ): void {
		global $wpdb;
		$members           = Input::array( $raw, 50, 'members' );
		$participant_table = Tables::name( 'participants' );
		$member_table      = Tables::name( 'emergency_family_members' );
		$stored_reporting  = self::stored_report_permissions( $family_id );
		$clean             = array();
		$primary           = 0;
		foreach ( $members as $raw_member ) {
			$m = Input::object( $raw_member );
			Input::assert_exact_keys( $m, array( 'participantId', 'relationship', 'isPrimaryContact', 'canReportForFamily' ), 'family member' );
			$participant_id    = Input::id( $m['participantId'] ?? '', 'participantId' );
			$participant_group = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE id = %s FOR UPDATE', $participant_table, $participant_id ) );
			if ( $participant_group !== $group_id ) {
				throw new Domain_Error( 'Every family member must belong to the family group.', 409, 'member_group_mismatch' );
			}
			$is_primary = isset( $m['isPrimaryContact'] ) ? Input::boolean( $m['isPrimaryContact'], 'isPrimaryContact' ) : false;
			if ( $is_primary ) {
				++$primary;
			}
			// A screen that does not send the choice keeps the stored one.
			$can_report = array_key_exists( 'canReportForFamily', $m )
				? Input::boolean( $m['canReportForFamily'], 'canReportForFamily' )
				: ( $stored_reporting[ $participant_id ] ?? false );
			$clean[]    = array(
				'id'                    => Input::uuid(),
				'family_id'             => $family_id,
				'participant_id'        => $participant_id,
				'relationship'          => Input::text( $m['relationship'] ?? '', 80, 'relationship' ),
				'is_primary_contact'    => (int) $is_primary,
				'can_report_for_family' => (int) $can_report,
				'created_at'            => Input::now(),
			);
		}
		if ( $primary > 1 ) {
			throw new Domain_Error( 'Only one primary family contact is allowed.' );
		}
		$requested_reporting = array();
		foreach ( $clean as $member ) {
			$requested_reporting[ $member['participant_id'] ] = 1 === $member['can_report_for_family'];
		}
		// Who may send whose report is a field-service decision. Removing it is
		// always allowed; anything that lets someone report for a person they
		// could not before (a new tick, or a new member in a family where
		// someone already reports) needs field-service access to the group.
		if ( self::grants_new_reporting( $requested_reporting, $stored_reporting ) ) {
			Security::require_group( $group_id, 'clm_manage_field_service' );
		}
		Db::assert_write( $wpdb->delete( $member_table, array( 'family_id' => $family_id ), array( '%s' ) ), 'Existing emergency family members could not be replaced.' );
		foreach ( $clean as $member ) {
			Db::assert_write( $wpdb->insert( $member_table, $member ) );
		}
		Emergency_Info_Request::note_family_change();
	}

	/**
	 * Return each current member's "can send reports for this family" choice.
	 *
	 * @param string $family_id Family identifier.
	 * @return array<string,bool> Choices keyed by participant identifier.
	 * @throws \RuntimeException When the members cannot be read safely.
	 */
	private static function stored_report_permissions( string $family_id ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT participant_id, can_report_for_family FROM %i WHERE family_id = %s FOR UPDATE',
				Tables::name( 'emergency_family_members' ),
				$family_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Emergency family members could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['participant_id'] ] = 1 === (int) $row['can_report_for_family'];
		}
		return $out;
	}

	/**
	 * Whether a member edit lets someone report for a person they could not before.
	 *
	 * @param array<string,bool> $requested Choices after the edit, keyed by participant.
	 * @param array<string,bool> $stored    Choices before it.
	 */
	private static function grants_new_reporting( array $requested, array $stored ): bool {
		return array() !== array_diff( self::report_pairs( $requested ), self::report_pairs( $stored ) );
	}

	/**
	 * Return every "reporter→subject" pair a family's choices allow.
	 *
	 * @param array<string,bool> $reporting Choices keyed by participant identifier.
	 * @return list<string>
	 */
	private static function report_pairs( array $reporting ): array {
		$pairs = array();
		foreach ( $reporting as $reporter => $can_report ) {
			if ( ! $can_report ) {
				continue;
			}
			foreach ( array_keys( $reporting ) as $subject ) {
				if ( (string) $subject !== (string) $reporter ) {
					$pairs[] = $reporter . '>' . $subject;
				}
			}
		}
		return $pairs;
	}

	/**
	 * Validate an overseer-entered emergency payload.
	 *
	 * @param mixed $raw Untrusted payload.
	 * @return array<string,mixed> Validated payload.
	 */
	private static function overseer_payload( mixed $raw ): array {
		$input = Input::object( $raw );
		Input::assert_exact_keys( $input, array( 'contactName', 'contactPhone', 'contactEmail', 'currentAddress', 'emergencyContactName', 'emergencyContactRelationship', 'emergencyContactPhone', 'emergencyContactEmail', 'emergencyAddress', 'additionalNotes' ), 'manual emergency payload' );
		$address = static function ( mixed $raw, string $field ): array {
			$a = Input::object( $raw );
			Input::assert_exact_keys( $a, array( 'line1', 'line2', 'unit', 'suburb', 'city', 'province', 'postalCode', 'country', 'latitude', 'longitude' ), $field );
			$lat = $a['latitude'] ?? null;
			$lng = $a['longitude'] ?? null;
			if ( ( null === $lat ) !== ( null === $lng ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( $field . ' coordinates must be supplied together.' );
			}
			if ( null !== $lat && ( ! is_numeric( $lat ) || (float) $lat < -90 || (float) $lat > 90 ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( $field . ' latitude is invalid.' );
			}
			if ( null !== $lng && ( ! is_numeric( $lng ) || (float) $lng < -180 || (float) $lng > 180 ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
				throw new Domain_Error( $field . ' longitude is invalid.' );
			}
			return array(
				'line1'      => Input::text( $a['line1'] ?? '', 160, $field . '.line1', true ),
				'line2'      => Input::text( $a['line2'] ?? '', 160, $field . '.line2' ),
				'unit'       => Input::text( $a['unit'] ?? '', 80, $field . '.unit' ),
				'suburb'     => Input::text( $a['suburb'] ?? '', 80, $field . '.suburb' ),
				'city'       => Input::text( $a['city'] ?? '', 80, $field . '.city', true ),
				'province'   => Input::text( $a['province'] ?? '', 80, $field . '.province' ),
				'postalCode' => Input::text( $a['postalCode'] ?? '', 20, $field . '.postalCode' ),
				'country'    => Input::text( $a['country'] ?? '', 80, $field . '.country', true ),
				'latitude'   => null === $lat ? null : (float) $lat,
				'longitude'  => null === $lng ? null : (float) $lng,
			);
		};
		return array(
			'contactName'                  => Input::text( $input['contactName'] ?? '', 120, 'contactName', true ),
			'contactPhone'                 => Input::text( $input['contactPhone'] ?? '', 40, 'contactPhone', true ),
			'contactEmail'                 => self::email( $input['contactEmail'] ?? '' ),
			'currentAddress'               => $address( $input['currentAddress'] ?? null, 'currentAddress' ),
			'emergencyContactName'         => Input::text( $input['emergencyContactName'] ?? '', 120, 'emergencyContactName', true ),
			'emergencyContactRelationship' => Input::text( $input['emergencyContactRelationship'] ?? '', 80, 'emergencyContactRelationship' ),
			'emergencyContactPhone'        => Input::text( $input['emergencyContactPhone'] ?? '', 40, 'emergencyContactPhone', true ),
			'emergencyContactEmail'        => self::email( $input['emergencyContactEmail'] ?? '' ),
			'emergencyAddress'             => $address( $input['emergencyAddress'] ?? null, 'emergencyAddress' ),
			'additionalNotes'              => Input::textarea( $input['additionalNotes'] ?? '', 2000, 'additionalNotes' ),
		);
	}

	/**
	 * Normalize an optional email address.
	 *
	 * @param mixed $value Untrusted value.
	 * @throws Domain_Error When the address is invalid.
	 */
	private static function email( mixed $value ): string {
		$email = Input::text( $value, 254, 'email' );
		if ( $email && ! is_email( $email ) ) {
			throw new Domain_Error( 'Email address is invalid.' );
		}
		return strtolower( $email );
	}

	/**
	 * Return decrypted family-private fields.
	 *
	 * @param array<string,mixed> $row Family row.
	 * @return array<string,mixed> Private values.
	 */
	private static function get_family_private( array $row ): array {
		if ( ! empty( $row['private_payload_encrypted'] ) ) {
			return Security::decrypt_json( (string) $row['private_payload_encrypted'], 'emergency.family', (string) $row['id'], (int) $row['group_id'] );
		}
		return array( 'notes' => (string) ( $row['notes'] ?? '' ) );
	}

	/**
	 * Load a family row.
	 *
	 * @param string $id Family identifier.
	 * @return array<string,mixed> Family row.
	 * @throws Domain_Error When the family does not exist.
	 * @throws \RuntimeException When the family row cannot be read.
	 */
	private static function get_family_row( string $id ): array {
		global $wpdb;
		$id    = Input::id( $id );
		$table = Tables::name( 'emergency_families' );
		Db::clear_error();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The emergency family could not be read.' );
		}
		if ( ! $row ) {
			throw new Domain_Error( 'Emergency family not found.', 404, 'not_found' );
		}
		return $row;
	}
	/**
	 * Determine whether a family has group-bound dependent data.
	 *
	 * The caller holds the family row and the provisioning mutex, so dependent
	 * creators cannot pass their family/lifecycle checks while these non-locking
	 * reads run. Avoiding dependent row locks preserves the public workflow's
	 * invitation -> family -> group -> session lock order.
	 *
	 * @param string $family_id Family identifier.
	 * @throws \RuntimeException When a dependency read cannot be verified.
	 */
	private static function has_group_bound_data( string $family_id ): bool {
		global $wpdb;
		foreach ( array( 'emergency_family_members', 'emergency_records', 'emergency_invites', 'emergency_deletion_requests' ) as $suffix ) {
			$table = Tables::name( $suffix );
			Db::clear_error();
			$dependent_id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE family_id = %s LIMIT 1', $table, $family_id ) );
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'Emergency family dependencies could not be checked.' );
			}
			if ( null !== $dependent_id ) {
				return true;
			}
		}
		$sessions = Tables::name( 'public_sessions' );
		Db::clear_error();
		$session_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE purpose = 'emergency' AND target_id = %s LIMIT 1", $sessions, $family_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Emergency family sessions could not be checked.' );
		}
		return null !== $session_id;
	}

	/**
	 * Lock the current record and prevent a manual write from erasing consent provenance.
	 *
	 * The manual editor never overwrites a record that carries consent
	 * evidence: a public-form record, or a household's phone edit of one
	 * (source=publisher_app with the consent columns kept). A phone record
	 * without consent evidence (it replaced a manual record, or the household
	 * had none) stays editable here, like a manual record.
	 *
	 * @param string $family_id Emergency-family identifier.
	 * @return array<string,mixed>|null Locked record, or null when none exists.
	 * @throws Domain_Error When the existing record carries consent evidence.
	 */
	private static function locked_record_for_manual_update( string $family_id ): ?array {
		global $wpdb;
		$table = Tables::name( 'emergency_records' );
		$row   = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, source, consent_hash, updated_at, deleted_at FROM %i WHERE family_id = %s FOR UPDATE', $table, $family_id ),
			ARRAY_A
		);
		if ( $row && ( 'public_form' === (string) $row['source'] || null !== ( $row['consent_hash'] ?? null ) ) ) {
			throw new Domain_Error(
				'A public-form emergency record cannot be overwritten. Delete it explicitly or issue a new invitation for corrections.',
				409,
				'public_record_immutable'
			);
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether a record is still the one an editor opened.
	 *
	 * @param array<string,mixed>|null $row      The locked record, or null when there is none.
	 * @param string|null              $expected The updatedAt the editor read, or null when it saw no record.
	 */
	private static function is_record_version( ?array $row, ?string $expected ): bool {
		if ( null === $row ) {
			return null === $expected;
		}
		// A row that waits for deletion is no record to the apps, though the family's detail still names it.
		return (string) $row['updated_at'] === $expected || ( null === $expected && null !== $row['deleted_at'] );
	}
}
