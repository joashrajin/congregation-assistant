<?php
/**
 * Domain authorization, encryption, and audit facade.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Audit;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Sensitive_Access;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Enforces domain authorization and centralizes protected-data operations. */
final class Security {
	/**
	 * Return active group identifiers in the current user's scope.
	 *
	 * @return list<int> Active group identifiers.
	 */
	public static function current_user_groups(): array {
		if ( ! is_callable( array( Access::class, 'current_user_groups' ) ) ) {
			return array();
		}
		$groups = Access::current_user_groups();
		return array_values( array_unique( array_filter( array_map( 'absint', $groups ) ) ) );
	}

	/**
	 * Determine whether the current user has a capability and active scope.
	 *
	 * @param string $capability CLM capability.
	 */
	public static function can( string $capability ): bool {
		if ( is_callable( array( Access::class, 'permission' ) ) ) {
			$result = Access::permission( $capability );
			if ( is_callable( $result ) ) {
				$result = $result( null );
			}
			if ( is_wp_error( $result ) ) {
				return false;
			}
			return true === $result;
		}
		return current_user_can( $capability );
	}

	/**
	 * Require a CLM capability.
	 *
	 * @param string $capability CLM capability.
	 * @throws Domain_Error When access is denied.
	 */
	public static function require_cap( string $capability ): void {
		if ( ! self::can( $capability ) ) {
			throw new Domain_Error( 'You are not allowed to perform this action.', 403, 'forbidden' );
		}
	}

	/**
	 * Require a capability plus explicit access to every active group.
	 *
	 * This guard is for individual congregation-wide domain resources whose
	 * surrounding module otherwise remains group scoped. The verified readers
	 * deliberately bypass the request cache and surface database failures so an
	 * incomplete scope read can never expand access to a global record.
	 *
	 * @param string $capability CLM capability.
	 * @throws Domain_Error When access does not cover the congregation.
	 */
	public static function require_all_active_groups( string $capability ): void {
		self::require_cap( $capability );
		if ( get_current_user_id() <= 0 ) {
			throw new Domain_Error( 'You are not allowed to perform this action.', 403, 'forbidden' );
		}
		if ( self::can_all_active_groups( $capability ) ) {
			return;
		}
		throw new Domain_Error(
			'This congregation-wide responsibility requires access to every active group.',
			403,
			'congregation_scope_required'
		);
	}

	/**
	 * Determine whether the current user has a capability and every active group.
	 *
	 * This predicate does not throw for ordinary authorization or scope denial.
	 * It is used when a group-scoped list may additionally include congregation-
	 * wide rows. The authoritative readers intentionally remain uncached and may
	 * still surface storage failures rather than treating an incomplete scope read
	 * as permission.
	 *
	 * @param string $capability CLM capability.
	 */
	public static function can_all_active_groups( string $capability ): bool {
		if ( ! self::can( $capability ) ) {
			return false;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}

		$assigned = Access::verified_user_groups( $user_id );
		$active   = Access::verified_active_group_ids();
		return array() !== $active && array() === array_diff( $active, $assigned );
	}

	/**
	 * Determine whether the current user may access an owned or global resource.
	 *
	 * A null group denotes congregation-wide scope and therefore requires every
	 * active group. A positive group retains the ordinary group authorization.
	 *
	 * @param int|null $group_id   Group identifier, or null for global scope.
	 * @param string   $capability CLM capability.
	 */
	public static function can_scope( ?int $group_id, string $capability ): bool {
		return null === $group_id
			? self::can_all_active_groups( $capability )
			: self::can_group( $group_id, $capability );
	}

	/**
	 * Require access to an owned or congregation-wide resource.
	 *
	 * @param int|null $group_id   Group identifier, or null for global scope.
	 * @param string   $capability CLM capability.
	 * @throws Domain_Error When access is denied.
	 */
	public static function require_scope( ?int $group_id, string $capability ): void {
		if ( null === $group_id ) {
			self::require_all_active_groups( $capability );
			return;
		}
		self::require_group( $group_id, $capability );
	}

	/**
	 * Require freshly persisted capability and scope state while the caller holds
	 * the access-provisioning mutex.
	 *
	 * @param string $capability CLM capability.
	 * @throws Domain_Error When freshly persisted access is denied.
	 */
	public static function require_fresh_cap( string $capability ): void {
		$result = Access::refresh_current_user_permission( $capability );
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) ? (int) ( $data['status'] ?? 403 ) : 403;
			$status = $status >= 400 && $status <= 599 ? $status : 403;
			$code   = preg_replace( '/^clm_/', '', $result->get_error_code() );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Status is bounded and the code is stripped to a stable internal identifier before REST serialization.
			throw new Domain_Error( 'You are not allowed to perform this action.', $status, is_string( $code ) && '' !== $code ? $code : 'forbidden' );
		}
	}

	/**
	 * Determine whether the current user may access a group.
	 *
	 * @param int    $group_id   Group identifier.
	 * @param string $capability CLM capability.
	 */
	public static function can_group( int $group_id, string $capability ): bool {
		return $group_id > 0
			&& is_callable( array( Access::class, 'user_can_group' ) )
			&& true === Access::user_can_group( $group_id, $capability );
	}

	/**
	 * Require capability access to a specific group.
	 *
	 * @param int    $group_id   Group identifier.
	 * @param string $capability CLM capability.
	 * @throws Domain_Error When access is denied.
	 */
	public static function require_group( int $group_id, string $capability ): void {
		if ( ! self::can_group( $group_id, $capability ) ) {
			throw new Domain_Error( 'You are not allowed to access this group.', 403, 'group_forbidden' );
		}
	}

	/**
	 * Lock and revalidate an active group before introducing a root owned row.
	 *
	 * The caller must already be inside a database transaction and must invoke
	 * this before writing an owned row. Root creates and uncoordinated moves use
	 * group-first order. A caller holding the provisioning mutex may first lock
	 * an existing anchor row to match a public workflow's canonical lock order,
	 * but still revalidates the target group before changing the owned row.
	 *
	 * @param int    $group_id   Target group identifier.
	 * @param string $capability Required group-scoped capability.
	 * @throws \LogicException When called outside a managed transaction.
	 * @throws Domain_Error When the group is no longer active or authorized.
	 * @throws \RuntimeException When the lock query cannot be verified.
	 */
	public static function lock_active_group_for_write( int $group_id, string $capability ): void {
		self::lock_active_group( $group_id );
		self::require_group( $group_id, $capability );
	}

	/**
	 * Lock and revalidate an active group without a capability check.
	 *
	 * Only for a caller that has authorized the write another way, such as a
	 * territory servant's phone (Territories::as_device_servant()), which has
	 * no WordPress account. Everyone else uses lock_active_group_for_write().
	 *
	 * @param int $group_id Target group identifier.
	 * @throws \LogicException When called outside a managed transaction.
	 * @throws Domain_Error When the group is no longer active.
	 * @throws \RuntimeException When the lock query cannot be verified.
	 */
	public static function lock_active_group( int $group_id ): void {
		global $wpdb;
		if ( ! Db::in_transaction() ) {
			throw new \LogicException( 'The active group write lock requires a managed transaction.' );
		}
		$table = Tables::name( 'groups' );
		Db::clear_error();
		$locked_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
				$table,
				$group_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The target group could not be locked.' );
		}
		if ( (string) $group_id !== (string) $locked_id ) {
			throw new Domain_Error( 'The target group is no longer active.', 409, 'group_inactive' );
		}
	}

	/**
	 * Encrypt a JSON object with record-bound context.
	 *
	 * @param array<string,mixed> $payload   Plain object.
	 * @param string              $purpose   Encryption purpose.
	 * @param string              $record_id Record identifier.
	 * @param int|null            $group_id  Group context.
	 */
	public static function encrypt_json( array $payload, string $purpose, string $record_id, ?int $group_id ): string {
		$json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		return Crypto::encrypt( $json, $purpose, $record_id, $group_id );
	}

	/**
	 * Decrypt a record-bound JSON object.
	 *
	 * @param string   $envelope  Encrypted envelope.
	 * @param string   $purpose   Encryption purpose.
	 * @param string   $record_id Record identifier.
	 * @param int|null $group_id  Group context.
	 * @return array<string,mixed> Decrypted object.
	 * @throws \RuntimeException When decrypted JSON is not an object.
	 */
	public static function decrypt_json( string $envelope, string $purpose, string $record_id, ?int $group_id ): array {
		$plain = Crypto::decrypt( $envelope, $purpose, $record_id, $group_id );
		$value = json_decode( $plain, true, 64, JSON_THROW_ON_ERROR );
		if ( ! is_array( $value ) ) {
			throw new \RuntimeException( 'Decrypted payload is invalid.' );
		}
		return $value;
	}

	/**
	 * Create a purpose-bound token hash.
	 *
	 * @param string $token   Secret token.
	 * @param string $purpose Token purpose.
	 */
	public static function token_hash( string $token, string $purpose ): string {
		return (string) Crypto::token_hash( $token, $purpose );
	}

	/**
	 * Require the secure WordPress cookie session that authorized the request.
	 *
	 * @throws Sensitive_Domain_Error When no valid browser session is present.
	 */
	public static function require_browser_session(): void {
		$result = Sensitive_Access::require_browser_session();
		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The WordPress error remains structured and is not rendered here.
			throw new Sensitive_Domain_Error( $result );
		}
	}

	/**
	 * Append a best-effort audit event.
	 *
	 * @param string              $action      Audit action.
	 * @param string              $object_type Object type.
	 * @param string              $object_id   Object identifier.
	 * @param int|null            $group_id    Group context.
	 * @param string              $outcome     Outcome label.
	 * @param array<string,mixed> $metadata    Non-sensitive metadata.
	 */
	public static function audit(
		string $action,
		string $object_type,
		string $object_id,
		?int $group_id = null,
		string $outcome = 'success',
		array $metadata = array()
	): void {
		Audit::log( $action, $object_type, $object_id, $group_id, $outcome, $metadata );
	}

	/**
	 * Append a mandatory audit event before disclosing protected data.
	 *
	 * @param string              $action      Audit action.
	 * @param string              $object_type Object type.
	 * @param string              $object_id   Object identifier.
	 * @param int|null            $group_id    Group context.
	 * @param string              $outcome     Outcome label.
	 * @param array<string,mixed> $metadata    Non-sensitive metadata.
	 * @throws \RuntimeException When the append-only audit trail is unavailable.
	 */
	public static function require_audit(
		string $action,
		string $object_type,
		string $object_id,
		?int $group_id = null,
		string $outcome = 'success',
		array $metadata = array()
	): void {
		if ( false === Audit::log( $action, $object_type, $object_id, $group_id, $outcome, $metadata ) ) {
			throw new \RuntimeException( 'The security audit trail is unavailable.' );
		}
	}

	/**
	 * Append a mandatory batch of audit events in one query.
	 *
	 * @param array<int,array{action:string,object_type?:string,object_id?:string|null,group_id?:int|null,outcome?:string,metadata?:array<string,mixed>,actor_user_id?:int|null}> $events Audit events.
	 * @throws \RuntimeException When the append-only audit trail is unavailable.
	 */
	public static function require_audit_batch( array $events ): void {
		if ( array() === $events ) {
			return;
		}
		if ( false === Audit::log_batch( $events ) ) {
			throw new \RuntimeException( 'The security audit trail is unavailable.' );
		}
	}
}
