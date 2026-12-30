<?php
/**
 * "Report for someone else" permissions.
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
 * Lets one publisher submit monthly reports for another (for example a
 * parent for a child) from their own connected device.
 *
 * Two sources grant it. A one-to-one permission here, which only roster and
 * field-service managers in every active group (Secretary, Coordinator) can
 * grant or remove; revoked rows are kept for the audit trail. Or a family:
 * a member ticked "Can send reports for this family" in the emergency family
 * editor reports for every other member (see Emergency::replace_members()).
 * Either stops working as soon as the other publisher is inactive or has
 * departed.
 */
final class Report_Delegates {
	private const MAX_ROWS = 2000;

	/**
	 * List active permissions with both publishers' names.
	 *
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When permissions cannot be read safely.
	 */
	public static function list(): array {
		global $wpdb;
		self::require_access();
		// Parent and child pairs are family information; read them like the other private lists.
		Security::require_browser_session();
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT d.id, d.delegate_participant_id, d.subject_participant_id, d.created_at,
					dp.first_name delegate_first, dp.last_name delegate_last,
					sp.first_name subject_first, sp.last_name subject_last
				 FROM %i d
				 INNER JOIN %i dp ON dp.id = d.delegate_participant_id
				 INNER JOIN %i sp ON sp.id = d.subject_participant_id
				 WHERE d.revoked_at IS NULL
				 ORDER BY dp.last_name, dp.first_name, sp.last_name, sp.first_name, d.id LIMIT %d',
				Tables::name( 'report_delegates' ),
				Tables::name( 'participants' ),
				Tables::name( 'participants' ),
				self::MAX_ROWS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_ROWS ) {
			throw new \RuntimeException( 'Report permissions could not be read safely.' );
		}
		return array_map(
			static fn( array $row ): array => array(
				'id'           => (string) $row['id'],
				'delegateId'   => (string) $row['delegate_participant_id'],
				'delegateName' => trim( (string) $row['delegate_first'] . ' ' . (string) $row['delegate_last'] ),
				'subjectId'    => (string) $row['subject_participant_id'],
				'subjectName'  => trim( (string) $row['subject_first'] . ' ' . (string) $row['subject_last'] ),
				'createdAt'    => (string) $row['created_at'],
			),
			$rows
		);
	}

	/**
	 * Allow one publisher to report for another.
	 *
	 * @param array<string,mixed> $input Exact delegateId and subjectId.
	 * @return list<array<string,mixed>> Updated permission list.
	 * @throws Domain_Error When the pair is invalid or already allowed.
	 */
	public static function create( array $input ): array {
		global $wpdb;
		self::require_access();
		Security::require_browser_session();
		Input::assert_exact_keys( $input, array( 'delegateId', 'subjectId' ), 'report permission' );
		$delegate = Input::id( $input['delegateId'] ?? '', 'delegateId' );
		$subject  = Input::id( $input['subjectId'] ?? '', 'subjectId' );
		if ( $delegate === $subject ) {
			throw new Domain_Error( 'A publisher already reports for themselves.', 400, 'report_delegate_self' );
		}
		$id    = Input::uuid();
		$table = Tables::name( 'report_delegates' );
		Db::transaction(
			static function () use ( $wpdb, $table, $id, $delegate, $subject ): void {
				foreach ( array( $delegate, $subject ) as $participant_id ) {
					if ( ! self::participant_is_current( $participant_id ) ) {
						throw new Domain_Error( 'Both publishers must be active members of the congregation.', 409, 'report_delegate_inactive' );
					}
				}
				Db::clear_error();
				$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE delegate_participant_id = %s AND subject_participant_id = %s AND revoked_at IS NULL FOR UPDATE', $table, $delegate, $subject ) );
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'Report permissions could not be read safely.' );
				}
				if ( is_string( $existing ) ) {
					throw new Domain_Error( 'That publisher can already report for this person.', 409, 'report_delegate_exists' );
				}
				Db::assert_write(
					$wpdb->insert(
						$table,
						array(
							'id'                      => $id,
							'delegate_participant_id' => $delegate,
							'subject_participant_id'  => $subject,
							'created_by'              => get_current_user_id() > 0 ? get_current_user_id() : null,
							'created_at'              => Input::now(),
							'revoked_at'              => null,
						)
					)
				);
				Security::require_audit( 'report_delegate.create', 'report_delegate', $id, null );
			}
		);
		return self::list();
	}

	/**
	 * Remove one permission.
	 *
	 * @param string $id Permission identifier.
	 * @return list<array<string,mixed>> Updated permission list.
	 * @throws Domain_Error When the permission does not exist.
	 */
	public static function revoke( string $id ): array {
		global $wpdb;
		self::require_access();
		Security::require_browser_session();
		$id    = Input::id( $id, 'id' );
		$table = Tables::name( 'report_delegates' );
		Db::transaction(
			static function () use ( $wpdb, $table, $id ): void {
				Db::clear_error();
				$current = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %s AND revoked_at IS NULL FOR UPDATE', $table, $id ) );
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'Report permissions could not be read safely.' );
				}
				if ( ! is_string( $current ) ) {
					throw new Domain_Error( 'Report permission not found.', 404, 'not_found' );
				}
				Db::assert_write( $wpdb->update( $table, array( 'revoked_at' => Input::now() ), array( 'id' => $id ) ), 'The report permission could not be removed.' );
				Security::require_audit( 'report_delegate.revoke', 'report_delegate', $id, null );
			}
		);
		return self::list();
	}

	/**
	 * Return the current publishers a device's publisher may report for.
	 *
	 * Called from signed-device requests; the device binding already proved
	 * who the delegate is. Combines one-to-one permissions with the rest of a
	 * family the delegate may report for.
	 *
	 * @param string $delegate_id Delegate participant identifier.
	 * @return list<string> Subject participant identifiers.
	 * @throws \RuntimeException When permissions cannot be read safely.
	 */
	public static function subjects_for( string $delegate_id ): array {
		global $wpdb;
		$today = current_datetime()->format( 'Y-m-d' );
		Db::clear_error();
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT u.id FROM (
					SELECT d.subject_participant_id id, p.last_name, p.first_name FROM %i d
					 INNER JOIN %i p ON p.id = d.subject_participant_id
					 WHERE d.delegate_participant_id = %s AND d.revoked_at IS NULL
						AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
					UNION
					SELECT other.participant_id id, p.last_name, p.first_name FROM %i me
					 INNER JOIN %i other ON other.family_id = me.family_id AND other.participant_id <> me.participant_id
					 INNER JOIN %i p ON p.id = other.participant_id
					 WHERE me.participant_id = %s AND me.can_report_for_family = 1
						AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ) u ORDER BY u.last_name, u.first_name, u.id LIMIT 50',
				Tables::name( 'report_delegates' ),
				Tables::name( 'participants' ),
				$delegate_id,
				$today,
				Tables::name( 'emergency_family_members' ),
				Tables::name( 'emergency_family_members' ),
				Tables::name( 'participants' ),
				$delegate_id,
				$today
			)
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Report permissions could not be read safely.' );
		}
		return array_values( array_unique( array_map( 'strval', $rows ) ) );
	}

	/**
	 * Remove every permission naming one publisher before they are deleted.
	 *
	 * Permissions are settings, not history, so a deleted publisher keeps none.
	 * Must run inside the caller's participant-deletion transaction.
	 *
	 * @param string $participant_id Participant identifier.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		$table = Tables::name( 'report_delegates' );
		Db::assert_write( $wpdb->delete( $table, array( 'delegate_participant_id' => $participant_id ), array( '%s' ) ), 'Report permissions could not be removed.' );
		Db::assert_write( $wpdb->delete( $table, array( 'subject_participant_id' => $participant_id ), array( '%s' ) ), 'Report permissions could not be removed.' );
	}

	/**
	 * Lock one participant and report whether they are active and have not departed.
	 *
	 * @param string $participant_id Participant identifier.
	 * @throws \RuntimeException When the participant cannot be read safely.
	 */
	private static function participant_is_current( string $participant_id ): bool {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT active, leave_date FROM %i WHERE id = %s FOR UPDATE',
				Tables::name( 'participants' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The publisher could not be read safely.' );
		}
		return is_array( $row )
			&& 1 === (int) $row['active']
			&& ( null === $row['leave_date'] || (string) $row['leave_date'] >= current_datetime()->format( 'Y-m-d' ) );
	}

	/**
	 * Gate permission management like Congregation Records.
	 *
	 * @throws Domain_Error When the caller lacks congregation-wide record access.
	 */
	private static function require_access(): void {
		Security::require_cap( Capabilities::MANAGE_GROUP_MEMBERS );
		Security::require_cap( Capabilities::MANAGE_FIELD_SERVICE );
		if ( ! Security::can_all_active_groups( Capabilities::MANAGE_GROUP_MEMBERS ) || ! Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE ) ) {
			throw new Domain_Error( 'Report permissions require access to every active group.', 403, 'congregation_scope_required' );
		}
	}
}
