<?php
/**
 * Privacy-safe append-only audit logging.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Append-only security/audit event writer.
 *
 * Audit metadata is deliberately allowlisted. Never pass names, email/phone,
 * addresses, notes, raw tokens, encrypted payloads, keys, or form contents.
 */
final class Audit {
	private const ALLOWED_METADATA = array(
		'access_mode',
		'added_count',
		'adjacent_count',
		'added_road_count',
		'asked',
		'assigned',
		'assignmentId',
		'available',
		'byteSize',
		'byte_size',
		'bytes',
		'card_count',
		'canEdit',
		'capability',
		'checkpoint',
		'count',
		'created',
		'current_count',
		'decision',
		'deleted',
		'deviceId',
		'draft',
		'duration_ms',
		'error_code',
		'expires_at',
		'expiresAt',
		'fields_changed',
		'format',
		'fromGroupId',
		'geometry_synced',
		'group_count',
		'groups',
		'hasRecord',
		'http_status',
		'history_count',
		'history_limit',
		'history_offset',
		'history_total',
		'kind',
		'leaderRole',
		'leadership_count',
		'method',
		'movedGroup',
		'keys',
		'limit',
		'maxUses',
		'month',
		'period',
		'offset',
		'partial_added_count',
		'partial_marks_removed',
		'partial_removed_count',
		'partial_road_count',
		'point_count',
		'privatePayloadReset',
		'previous_road_count',
		'record_count',
		'recordDeleted',
		'removed_count',
		'removed_road_count',
		'removed',
		'renderer_revision',
		'road_count',
		'row_version',
		'revision',
		'revision_count',
		'restored',
		'retirement_count',
		'role_count',
		'route',
		'cleared',
		'saved',
		'same_week_conflict_override',
		'shiftDate',
		'skipped',
		'source',
		'source_capability_count',
		'source_role_count',
		'stage',
		'status',
		'talkId',
		'target_role',
		'unchanged_road_count',
		'updated_fields',
		'userId',
		'variant',
		'worked_road_count',
		'worked_marks_removed',
		'weeks',
		// Who a public witnessing booking is for: a key of its own, so that no other event starts to keep a person.
		'witnessingParticipantId',
		'year',
	);

	/**
	 * Record a sanitized security event.
	 *
	 * @param string              $action        Stable action identifier.
	 * @param string              $object_type   Stable object type.
	 * @param string|null         $object_id     Privacy-safe object identifier.
	 * @param int|null            $group_id      Associated service group ID.
	 * @param string              $outcome       Stable outcome identifier.
	 * @param array<string,mixed> $metadata      Allowlisted event metadata.
	 * @param int|null            $actor_user_id Explicit actor, or current user.
	 *
	 * @return int|false Insert id or false when the event could not be recorded.
	 */
	public static function log(
		string $action,
		string $object_type = 'system',
		?string $object_id = null,
		?int $group_id = null,
		string $outcome = 'success',
		array $metadata = array(),
		?int $actor_user_id = null
	): int|false {
		global $wpdb;

		$result = $wpdb->insert(
			Installer::table( 'audit_log' ),
			self::normalised_row( $action, $object_type, $object_id, $group_id, $outcome, $metadata, $actor_user_id, current_time( 'mysql', true ), self::remote_ip_hash(), self::request_id() ),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return false === $result ? false : (int) $wpdb->insert_id;
	}

	/**
	 * Record a successful event of the current account that a page repeats by itself, once in 24 hours for
	 * each object: again only for another account, or from another address.
	 *
	 * @param string $action      Stable action identifier.
	 * @param string $object_type Stable object type.
	 * @param string $object_id   Privacy-safe object identifier.
	 */
	public static function log_daily( string $action, string $object_type, string $object_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed lookup in the plugin's own table, of what this very request adds.
		$logged = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE object_type = %s AND object_id = %s AND action_name = %s AND outcome = 'success' AND COALESCE(actor_user_id, 0) = %d AND COALESCE(ip_hash, '') = %s AND occurred_at > %s LIMIT 1",
				Installer::table( 'audit_log' ),
				$object_type,
				$object_id,
				$action,
				get_current_user_id(),
				self::remote_ip_hash() ?? '',
				gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
			)
		);
		if ( null === $logged ) {
			self::log( $action, $object_type, $object_id );
		}
	}

	/**
	 * Record a batch of sanitized security events in one query.
	 *
	 * Each event is sanitized exactly as log() sanitizes it. Every row of a
	 * batch shares one time and one request id, where separate log() calls
	 * without an X-Request-ID header would each get their own request id.
	 * The rows are written with one raw query, so every value must be ASCII
	 * (ids, identifiers and escaped JSON are); the batch is all or nothing.
	 *
	 * @param array<int,array{action:string,object_type?:string,object_id?:string|null,group_id?:int|null,outcome?:string,metadata?:array<string,mixed>,actor_user_id?:int|null}> $events Events to record.
	 *
	 * @return int|false Number of inserted rows, or false when the events could not be recorded.
	 */
	public static function log_batch( array $events ): int|false {
		global $wpdb;

		if ( array() === $events ) {
			return 0;
		}

		$occurred_at = current_time( 'mysql', true );
		$ip_hash     = self::remote_ip_hash();
		$request_id  = self::request_id();
		$formats     = array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		$tuples  = array();
		$args    = array( Installer::table( 'audit_log' ) );
		$columns = array();
		foreach ( $events as $event ) {
			$row     = self::normalised_row(
				$event['action'],
				$event['object_type'] ?? 'system',
				$event['object_id'] ?? null,
				$event['group_id'] ?? null,
				$event['outcome'] ?? 'success',
				$event['metadata'] ?? array(),
				$event['actor_user_id'] ?? null,
				$occurred_at,
				$ip_hash,
				$request_id
			);
			$columns = array_keys( $row );
			$tokens  = array();
			foreach ( array_values( $row ) as $index => $value ) {
				if ( null === $value ) {
					$tokens[] = 'NULL';
				} else {
					$tokens[] = $formats[ $index ];
					$args[]   = $value;
				}
			}
			$tuples[] = '(' . implode( ', ', $tokens ) . ')';
		}

		$columns_sql = implode( ', ', $columns );
		$values_sql  = implode( ', ', $tuples );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no multi-row insert helper; $columns_sql holds normalised_row()'s fixed column names and $values_sql only literal NULL and counted %s/%d tokens matching $args.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i ({$columns_sql}) VALUES {$values_sql}",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return false === $result ? false : (int) $result;
	}

	/**
	 * The audit_log row for one event, sanitized: the eleven columns in table
	 * order, null where the column is empty. log() and log_batch() both write
	 * exactly this, so one event is stored the same way by either.
	 *
	 * @param string              $action        Stable action identifier.
	 * @param string              $object_type   Stable object type.
	 * @param string|null         $object_id     Privacy-safe object identifier.
	 * @param int|null            $group_id      Associated service group ID.
	 * @param string              $outcome       Stable outcome identifier.
	 * @param array<string,mixed> $metadata      Allowlisted event metadata.
	 * @param int|null            $actor_user_id Explicit actor, or current user.
	 * @param string              $occurred_at   UTC time of the event.
	 * @param string|null         $ip_hash       Hashed remote address.
	 * @param string              $request_id    Request identifier.
	 *
	 * @return array{event_uuid:string,occurred_at:string,actor_user_id:int|null,actor_group_id:int|null,action_name:string,object_type:string,object_id:string|null,outcome:string,ip_hash:string|null,request_id:string,metadata:string|null}
	 */
	private static function normalised_row(
		string $action,
		string $object_type,
		?string $object_id,
		?int $group_id,
		string $outcome,
		array $metadata,
		?int $actor_user_id,
		string $occurred_at,
		?string $ip_hash,
		string $request_id
	): array {
		if ( null === $actor_user_id ) {
			$current_user_id = get_current_user_id();
			$actor_user_id   = 0 < $current_user_id ? $current_user_id : null;
		}
		$clean_metadata = self::metadata( $metadata );
		$encoded        = array() === $clean_metadata ? null : wp_json_encode( $clean_metadata, JSON_UNESCAPED_SLASHES );

		return array(
			'event_uuid'     => wp_generate_uuid4(),
			'occurred_at'    => $occurred_at,
			'actor_user_id'  => $actor_user_id,
			'actor_group_id' => null !== $group_id && 0 < $group_id ? $group_id : null,
			'action_name'    => self::identifier( $action, 100, 'unknown' ),
			'object_type'    => self::identifier( $object_type, 64, 'system' ),
			'object_id'      => null === $object_id ? null : self::plain_id( $object_id, 100 ),
			'outcome'        => self::identifier( $outcome, 32, 'unknown' ),
			'ip_hash'        => $ip_hash,
			'request_id'     => $request_id,
			'metadata'       => is_string( $encoded ) ? $encoded : null,
		);
	}

	/**
	 * Retain only allowlisted metadata values.
	 *
	 * @param array<string,mixed> $metadata Candidate metadata.
	 *
	 * @return array<string,mixed>
	 */
	private static function metadata( array $metadata ): array {
		$allowed = array_flip( self::ALLOWED_METADATA );
		$out     = array();
		foreach ( $metadata as $key => $value ) {
			if ( ! is_string( $key ) || ! isset( $allowed[ $key ] ) ) {
				continue;
			}
			$clean = self::metadata_value( $value );
			if ( null !== $clean ) {
				$out[ $key ] = $clean;
			}
		}
		return $out;
	}

	/**
	 * Normalize a scalar or shallow scalar list for audit storage.
	 *
	 * @param mixed $value Candidate metadata value.
	 *
	 * @return mixed Sanitized scalar, scalar list, or null.
	 */
	private static function metadata_value( mixed $value ): mixed {
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			// Metadata strings are codes/identifiers, never human-entered content.
			$value = preg_replace( '/[^A-Za-z0-9._:\/-]/', '', $value ) ?? '';
			return substr( $value, 0, 120 );
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( array_slice( $value, 0, 50 ) as $item ) {
				$clean = self::metadata_value( $item );
				if ( null !== $clean && ! is_array( $clean ) ) {
					$out[] = $clean;
				}
			}
			return $out;
		}
		return null;
	}

	/**
	 * Normalize a bounded audit identifier.
	 *
	 * @param string $value    Candidate identifier.
	 * @param int    $max      Maximum output length.
	 * @param string $fallback Fallback when normalization is empty.
	 *
	 * @return string
	 */
	private static function identifier( string $value, int $max, string $fallback ): string {
		$value      = strtolower( trim( $value ) );
		$value      = preg_replace( '/[^a-z0-9._:-]/', '_', $value ) ?? '';
		$value      = trim( $value, '._:-' );
		$normalized = '' !== $value ? $value : $fallback;
		return substr( $normalized, 0, $max );
	}

	/**
	 * Remove control characters and bound an object identifier.
	 *
	 * @param string $value Candidate object identifier.
	 * @param int    $max   Maximum output length.
	 *
	 * @return string
	 */
	private static function plain_id( string $value, int $max ): string {
		$value = preg_replace( '/[\x00-\x1F\x7F]/', '', trim( $value ) ) ?? '';
		return substr( $value, 0, $max );
	}

	/** Return a validated inbound request ID or create a new UUID. */
	private static function request_id(): string {
		$provided = isset( $_SERVER['HTTP_X_REQUEST_ID'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_X_REQUEST_ID'] ) )
			: '';
		if ( '' !== $provided && preg_match( '/^[A-Za-z0-9._:-]{8,64}$/', $provided ) ) {
			return $provided;
		}
		return wp_generate_uuid4();
	}

	/** Return a monthly pseudonym for a valid remote IP when keys exist. */
	private static function remote_ip_hash(): ?string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		if ( '' === $ip || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return null;
		}
		// Monthly domain separation limits long-term correlation. If the dedicated
		// token key is not provisioned yet (for example during first activation),
		// omit the IP pseudonym rather than falling back to a WordPress salt.
		try {
			return Crypto::token_hash( $ip, 'audit.ip.' . gmdate( 'Y-m' ) );
		} catch ( CryptoException ) {
			return null;
		}
	}
}
