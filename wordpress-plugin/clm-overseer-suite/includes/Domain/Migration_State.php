<?php
/**
 * Persistent participant-group migration checkpoint.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Crypto;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Exception messages in this internal domain class are serialized or handled by
// command/REST boundaries; they are never emitted as unescaped HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Stores a privacy-safe, one-time checkpoint for staged participant grouping.
 *
 * Participant identifiers are never stored directly. The checkpoint contains
 * only purpose-separated keyed hashes, the exact source identity and group
 * plan, and the minimum accountability metadata needed to resume safely.
 */
final class Migration_State {
	private const SETTING_KEY        = 'migration.participant_group_stage.v1';
	private const HASH_PURPOSE       = 'migration-participant-stage';
	private const MAX_GROUPS         = 100;
	private const MAX_PARTICIPANTS   = 250000;
	private const MAX_DOCUMENT_BYTES = 40000000;
	private const DOCUMENT_KEYS      = array(
		'status',
		'sourceFingerprint',
		'sourceGroups',
		'defaultGroup',
		'participantHashes',
		'pendingHashes',
		'stagedBy',
		'stagedAt',
		'updatedAt',
	);

	/**
	 * Create the pending checkpoint or verify an idempotent staging retry.
	 *
	 * Callers own the surrounding transaction. They must lock every staged
	 * participant in deterministic order before this method locks the checkpoint.
	 * A matching pending retry preserves all participant confirmations.
	 *
	 * @param string       $fingerprint    Lowercase SHA-256 source fingerprint.
	 * @param array<mixed> $source_groups Exact source group plan.
	 * @param int          $default_group Fallback group selected for staging.
	 * @param array<mixed> $participant_ids Complete ambiguous participant set.
	 * @return array{status:string,pending:int} Checkpoint status.
	 * @throws \RuntimeException When identity, stored state, or persistence is unsafe.
	 */
	public static function stage( string $fingerprint, array $source_groups, int $default_group, array $participant_ids ): array {
		$identity = self::identity( $fingerprint, $source_groups, $default_group, $participant_ids );
		$actor    = self::actor();

		// Global lock order: participant rows first, migration checkpoint second.
		$document = self::read( true );
		if ( null !== $document ) {
			self::assert_identity( $document, $identity );
			if ( 'complete' === $document['status'] ) {
				throw new \RuntimeException( 'The participant-group migration checkpoint is already complete and cannot be restaged.' );
			}
			return self::status( $document );
		}

		$now      = Input::now();
		$document = array(
			'status'            => 'pending',
			'sourceFingerprint' => $identity['sourceFingerprint'],
			'sourceGroups'      => $identity['sourceGroups'],
			'defaultGroup'      => $identity['defaultGroup'],
			'participantHashes' => $identity['participantHashes'],
			'pendingHashes'     => $identity['participantHashes'],
			'stagedBy'          => $actor,
			'stagedAt'          => $now,
			'updatedAt'         => $now,
		);
		self::insert( $document, $actor );
		return self::status( $document );
	}

	/**
	 * Inspect a matching checkpoint without taking a database row lock.
	 *
	 * @param string       $fingerprint    Lowercase SHA-256 source fingerprint.
	 * @param array<mixed> $source_groups Exact source group plan.
	 * @param int          $default_group Fallback group selected for staging.
	 * @param array<mixed> $participant_ids Complete ambiguous participant set.
	 * @return array{status:string,pending:int} Missing, pending, or complete state.
	 * @throws \RuntimeException When identity or stored checkpoint state is unsafe.
	 */
	public static function inspect( string $fingerprint, array $source_groups, int $default_group, array $participant_ids ): array {
		$identity = self::identity( $fingerprint, $source_groups, $default_group, $participant_ids );
		$document = self::read( false );
		if ( null === $document ) {
			return array(
				'status'  => 'missing',
				'pending' => 0,
			);
		}
		self::assert_identity( $document, $identity );
		return self::status( $document );
	}

	/**
	 * Lock and require a fully reviewed checkpoint before history import.
	 *
	 * Callers own the surrounding transaction and must lock participant rows in
	 * deterministic order before acquiring this checkpoint lock.
	 *
	 * @param string       $fingerprint    Lowercase SHA-256 source fingerprint.
	 * @param array<mixed> $source_groups Exact source group plan.
	 * @param int          $default_group Fallback group selected for staging.
	 * @param array<mixed> $participant_ids Complete ambiguous participant set.
	 * @return array{status:string,pending:int} Pending-ready or complete status.
	 * @throws \RuntimeException When the checkpoint is missing, mismatched, malformed, or pending.
	 */
	public static function require_ready( string $fingerprint, array $source_groups, int $default_group, array $participant_ids ): array {
		$identity = self::identity( $fingerprint, $source_groups, $default_group, $participant_ids );

		// Global lock order: participant rows first, migration checkpoint second.
		$document = self::read( true );
		if ( null === $document ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint is missing.' );
		}
		self::assert_identity( $document, $identity );
		$status = self::status( $document );
		if ( $status['pending'] > 0 ) {
			throw new \RuntimeException( 'Participant group assignment is still pending review.' );
		}
		return $status;
	}

	/**
	 * Mark a matching ready checkpoint complete under a row lock.
	 *
	 * Callers own the surrounding transaction. Participant locks, when needed by
	 * the caller, must be acquired before the checkpoint lock.
	 *
	 * @param string       $fingerprint    Lowercase SHA-256 source fingerprint.
	 * @param array<mixed> $source_groups Exact source group plan.
	 * @param int          $default_group Fallback group selected for staging.
	 * @param array<mixed> $participant_ids Complete ambiguous participant set.
	 * @return array{status:string,pending:int} Complete status.
	 * @throws \RuntimeException When the checkpoint cannot be validated or updated.
	 */
	public static function complete( string $fingerprint, array $source_groups, int $default_group, array $participant_ids ): array {
		$identity = self::identity( $fingerprint, $source_groups, $default_group, $participant_ids );

		// Global lock order: participant rows first, migration checkpoint second.
		$document = self::read( true );
		if ( null === $document ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint is missing.' );
		}
		self::assert_identity( $document, $identity );
		if ( array() !== $document['pendingHashes'] ) {
			throw new \RuntimeException( 'Participant group assignment is still pending review.' );
		}
		if ( 'complete' === $document['status'] ) {
			return self::status( $document );
		}

		$actor                 = self::actor();
		$document['status']    = 'complete';
		$document['updatedAt'] = self::next_timestamp( $document );
		self::update( $document, $actor );
		return self::status( $document );
	}

	/**
	 * Confirm staged participant assignments inside the caller's transaction.
	 *
	 * The caller must lock all affected participant rows first. This method then
	 * locks the shared checkpoint, removes matching pending hashes, and writes the
	 * updated document atomically with the participant changes.
	 *
	 * @param array<mixed> $participant_ids Participant identifiers to confirm.
	 * @return int Number of newly confirmed staged participants.
	 * @throws \RuntimeException When an identifier, checkpoint, or write is unsafe.
	 */
	public static function confirm_participants( array $participant_ids ): int {
		$hashed = self::participant_hashes( $participant_ids );
		if ( array() === $hashed['hashes'] ) {
			return 0;
		}

		// Global lock order: participant rows first, migration checkpoint second.
		$document = self::read( true );
		if ( null === $document || 'complete' === $document['status'] || array() === $document['pendingHashes'] ) {
			return 0;
		}

		$confirmed = array_values( array_intersect( $document['pendingHashes'], $hashed['hashes'] ) );
		if ( array() === $confirmed ) {
			return 0;
		}

		$document['pendingHashes'] = array_values( array_diff( $document['pendingHashes'], $confirmed ) );
		sort( $document['pendingHashes'], SORT_STRING );
		$document['updatedAt'] = self::next_timestamp( $document );
		self::update( $document, self::actor() );
		return count( $confirmed );
	}

	/**
	 * Return the requested identifiers that still need group confirmation.
	 *
	 * This is a non-locking display helper. Returned keys are caller-supplied raw
	 * identifiers; hashes and unrelated participant state are never exposed.
	 *
	 * @param array<mixed> $participant_ids Participant identifiers to inspect.
	 * @return array<string,bool> Pending identifiers keyed by raw participant ID.
	 * @throws \RuntimeException When an identifier or stored checkpoint is unsafe.
	 */
	public static function pending_for_ids( array $participant_ids ): array {
		$hashed = self::participant_hashes( $participant_ids );
		if ( array() === $hashed['hashes'] ) {
			return array();
		}
		$document = self::read( false );
		if ( null === $document || 'complete' === $document['status'] || array() === $document['pendingHashes'] ) {
			return array();
		}

		$pending = array_fill_keys( $document['pendingHashes'], true );
		$result  = array();
		foreach ( $hashed['byId'] as $id => $hash ) {
			if ( isset( $pending[ $hash ] ) ) {
				$result[ $id ] = true;
			}
		}
		ksort( $result, SORT_STRING );
		return $result;
	}

	/**
	 * Normalize and hash the complete checkpoint identity.
	 *
	 * @param string       $fingerprint    Lowercase SHA-256 source fingerprint.
	 * @param array<mixed> $source_groups Exact source group plan.
	 * @param int          $default_group Fallback group selected for staging.
	 * @param array<mixed> $participant_ids Complete ambiguous participant set.
	 * @return array{sourceFingerprint:string,sourceGroups:list<int>,defaultGroup:int,participantHashes:list<string>}
	 * @throws \RuntimeException When any identity component is invalid.
	 */
	private static function identity( string $fingerprint, array $source_groups, int $default_group, array $participant_ids ): array {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
			throw new \RuntimeException( 'The migration source fingerprint is invalid.' );
		}
		$groups = self::group_ids( $source_groups );
		if ( $default_group <= 0 || $default_group > 65535 || ! in_array( $default_group, $groups, true ) ) {
			throw new \RuntimeException( 'The migration default group is not part of the exact source group plan.' );
		}
		$participants = self::participant_hashes( $participant_ids );
		return array(
			'sourceFingerprint' => $fingerprint,
			'sourceGroups'      => $groups,
			'defaultGroup'      => $default_group,
			'participantHashes' => $participants['hashes'],
		);
	}

	/**
	 * Normalize a bounded group set to sorted unique integers.
	 *
	 * @param array<mixed> $source_groups Candidate source group list.
	 * @return list<int> Sorted group identifiers.
	 * @throws \RuntimeException When the group list is invalid.
	 */
	private static function group_ids( array $source_groups ): array {
		if ( ! array_is_list( $source_groups ) || array() === $source_groups || count( $source_groups ) > self::MAX_GROUPS ) {
			throw new \RuntimeException( 'The migration source group plan is invalid.' );
		}
		$groups = array();
		foreach ( $source_groups as $value ) {
			if ( ! is_int( $value ) || $value <= 0 || $value > 65535 ) {
				throw new \RuntimeException( 'The migration source group plan contains an invalid group.' );
			}
			$groups[ $value ] = true;
		}
		$ids = array_map( 'intval', array_keys( $groups ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Validate participant identifiers and compute their private checkpoint hashes.
	 *
	 * @param array<mixed> $participant_ids Candidate participant identifiers.
	 * @return array{hashes:list<string>,byId:array<string,string>} Canonical hashes and raw-to-hash lookup.
	 * @throws \RuntimeException When an identifier or hash is invalid.
	 */
	private static function participant_hashes( array $participant_ids ): array {
		if ( ! array_is_list( $participant_ids ) || count( $participant_ids ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( 'The migration participant identifier set is invalid.' );
		}
		$by_id      = array();
		$hash_owner = array();
		foreach ( $participant_ids as $value ) {
			if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 64 || 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $value ) ) {
				throw new \RuntimeException( 'A migration participant identifier is invalid.' );
			}
			if ( isset( $by_id[ $value ] ) ) {
				continue;
			}
			$hash = Crypto::token_hash( $value, self::HASH_PURPOSE );
			if ( isset( $hash_owner[ $hash ] ) && $hash_owner[ $hash ] !== $value ) {
				throw new \RuntimeException( 'A migration participant hash collision was detected.' );
			}
			$by_id[ $value ]     = $hash;
			$hash_owner[ $hash ] = $value;
		}
		ksort( $by_id, SORT_STRING );
		$hashes = array_values( $by_id );
		sort( $hashes, SORT_STRING );
		return array(
			'hashes' => $hashes,
			'byId'   => $by_id,
		);
	}

	/**
	 * Read and strictly validate the checkpoint document.
	 *
	 * @param bool $for_update Whether to lock the setting row for mutation.
	 * @return array{status:string,sourceFingerprint:string,sourceGroups:list<int>,defaultGroup:int,participantHashes:list<string>,pendingHashes:list<string>,stagedBy:int,stagedAt:string,updatedAt:string}|null
	 * @throws \RuntimeException When the read or stored checkpoint is unsafe.
	 */
	private static function read( bool $for_update ): ?array {
		global $wpdb;
		$table = Tables::name( 'settings' );
		$sql   = 'SELECT setting_value,is_encrypted,key_id FROM %i WHERE setting_key = %s LIMIT 1';
		if ( $for_update ) {
			$sql .= ' FOR UPDATE';
		}
		Db::clear_error();
		// The SQL contains only fixed clauses selected above and is prepared here.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $table, self::SETTING_KEY ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint could not be read.' );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		if ( ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) || null !== ( $row['key_id'] ?? null ) || ! is_string( $row['setting_value'] ?? null ) ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint storage format is invalid.' );
		}
		return self::parse( $row['setting_value'] );
	}

	/**
	 * Decode and validate every field of a checkpoint document.
	 *
	 * @param string $encoded JSON checkpoint document.
	 * @return array{status:string,sourceFingerprint:string,sourceGroups:list<int>,defaultGroup:int,participantHashes:list<string>,pendingHashes:list<string>,stagedBy:int,stagedAt:string,updatedAt:string}
	 * @throws \RuntimeException When the document is malformed or inconsistent.
	 */
	private static function parse( string $encoded ): array {
		if ( '' === $encoded || strlen( $encoded ) > self::MAX_DOCUMENT_BYTES ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint has an invalid size.' );
		}
		try {
			$document = json_decode( $encoded, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint is not valid JSON.', 0, $error );
		}
		if ( ! is_array( $document ) || array_is_list( $document ) ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint is not an object.' );
		}
		$keys = array_keys( $document );
		sort( $keys, SORT_STRING );
		$expected = self::DOCUMENT_KEYS;
		sort( $expected, SORT_STRING );
		if ( $keys !== $expected ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint shape is invalid.' );
		}
		if ( ! in_array( $document['status'], array( 'pending', 'complete' ), true ) ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint status is invalid.' );
		}
		if ( ! is_string( $document['sourceFingerprint'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $document['sourceFingerprint'] ) ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint fingerprint is invalid.' );
		}

		$groups = self::stored_group_ids( $document['sourceGroups'] );
		if ( ! is_int( $document['defaultGroup'] ) || ! in_array( $document['defaultGroup'], $groups, true ) ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint default group is invalid.' );
		}
		$participants = self::stored_hashes( $document['participantHashes'], 'participant' );
		$pending      = self::stored_hashes( $document['pendingHashes'], 'pending participant' );
		if ( array_diff( $pending, $participants ) !== array() ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint pending set is invalid.' );
		}
		if ( 'complete' === $document['status'] && array() !== $pending ) {
			throw new \RuntimeException( 'A completed participant-group migration checkpoint still has pending participants.' );
		}
		if ( ! is_int( $document['stagedBy'] ) || $document['stagedBy'] <= 0 ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint actor is invalid.' );
		}
		if ( ! self::valid_timestamp( $document['stagedAt'] ) || ! self::valid_timestamp( $document['updatedAt'] ) || $document['updatedAt'] < $document['stagedAt'] ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint timestamp is invalid.' );
		}

		return array(
			'status'            => $document['status'],
			'sourceFingerprint' => $document['sourceFingerprint'],
			'sourceGroups'      => $groups,
			'defaultGroup'      => $document['defaultGroup'],
			'participantHashes' => $participants,
			'pendingHashes'     => $pending,
			'stagedBy'          => $document['stagedBy'],
			'stagedAt'          => $document['stagedAt'],
			'updatedAt'         => $document['updatedAt'],
		);
	}

	/**
	 * Validate the canonical sorted group list stored in JSON.
	 *
	 * @param mixed $value Stored source group list.
	 * @return list<int> Validated group identifiers.
	 * @throws \RuntimeException When the stored group list is not canonical.
	 */
	private static function stored_group_ids( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint group plan is invalid.' );
		}
		$groups = self::group_ids( $value );
		if ( $groups !== $value ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint group plan is not canonical.' );
		}
		return $groups;
	}

	/**
	 * Validate a canonical sorted list of stored participant hashes.
	 *
	 * @param mixed  $value Stored hash list.
	 * @param string $field Privacy-safe field label.
	 * @return list<string> Validated hash list.
	 * @throws \RuntimeException When the stored hash list is not canonical.
	 */
	private static function stored_hashes( mixed $value, string $field ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_PARTICIPANTS ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint ' . $field . ' set is invalid.' );
		}
		$hashes = array();
		foreach ( $value as $hash ) {
			if ( ! is_string( $hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $hash ) || isset( $hashes[ $hash ] ) ) {
				throw new \RuntimeException( 'The participant-group migration checkpoint ' . $field . ' set is invalid.' );
			}
			$hashes[ $hash ] = true;
		}
		$canonical = array_keys( $hashes );
		sort( $canonical, SORT_STRING );
		if ( $canonical !== $value ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint ' . $field . ' set is not canonical.' );
		}
		return $canonical;
	}

	/**
	 * Require the stored checkpoint to match the exact caller-supplied identity.
	 *
	 * @param array<string,mixed> $document Parsed checkpoint document.
	 * @param array<string,mixed> $identity Canonical caller identity.
	 * @throws \RuntimeException When the identities differ.
	 */
	private static function assert_identity( array $document, array $identity ): void {
		if ( ! hash_equals( $document['sourceFingerprint'], $identity['sourceFingerprint'] )
			|| $document['sourceGroups'] !== $identity['sourceGroups']
			|| $document['defaultGroup'] !== $identity['defaultGroup']
			|| $document['participantHashes'] !== $identity['participantHashes']
		) {
			throw new \RuntimeException( 'The participant-group migration checkpoint does not match the exact source, group plan, and participant set.' );
		}
	}

	/**
	 * Insert the first checkpoint row.
	 *
	 * @param array<string,mixed> $document Validated checkpoint document.
	 * @param int                 $actor    Accountable WordPress user ID.
	 * @throws \RuntimeException When the insert does not affect exactly one row.
	 */
	private static function insert( array $document, int $actor ): void {
		global $wpdb;
		$result = $wpdb->insert(
			Tables::name( 'settings' ),
			array(
				'setting_key'   => self::SETTING_KEY,
				'setting_value' => self::encode( $document ),
				'is_encrypted'  => 0,
				'key_id'        => null,
				'updated_by'    => $actor,
				'updated_at'    => $document['updatedAt'],
			)
		);
		if ( 1 !== $result ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint could not be created.' );
		}
	}

	/**
	 * Update the existing checkpoint row.
	 *
	 * @param array<string,mixed> $document Validated checkpoint document.
	 * @param int                 $actor    Accountable WordPress user ID.
	 * @throws \RuntimeException When the update does not affect exactly one row.
	 */
	private static function update( array $document, int $actor ): void {
		global $wpdb;
		$result = $wpdb->update(
			Tables::name( 'settings' ),
			array(
				'setting_value' => self::encode( $document ),
				'is_encrypted'  => 0,
				'key_id'        => null,
				'updated_by'    => $actor,
				'updated_at'    => $document['updatedAt'],
			),
			array( 'setting_key' => self::SETTING_KEY )
		);
		if ( 1 !== $result ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint could not be updated.' );
		}
	}

	/**
	 * Serialize a checkpoint document without silent encoding failure.
	 *
	 * @param array<string,mixed> $document Checkpoint document.
	 * @throws \RuntimeException When encoding fails or exceeds its bound.
	 */
	private static function encode( array $document ): string {
		$encoded = wp_json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_DOCUMENT_BYTES ) {
			throw new \RuntimeException( 'The participant-group migration checkpoint could not be encoded safely.' );
		}
		return $encoded;
	}

	/**
	 * Return the accountable current WordPress user for a checkpoint write.
	 *
	 * @throws \RuntimeException When no authenticated user is selected.
	 */
	private static function actor(): int {
		$actor = get_current_user_id();
		if ( $actor <= 0 ) {
			throw new \RuntimeException( 'An authenticated WordPress user is required to update the participant-group migration checkpoint.' );
		}
		return $actor;
	}

	/**
	 * Return a monotonic checkpoint update timestamp.
	 *
	 * @param array<string,mixed> $document Existing checkpoint document.
	 */
	private static function next_timestamp( array $document ): string {
		$now = Input::now();
		return $now < $document['updatedAt'] ? $document['updatedAt'] : $now;
	}

	/**
	 * Validate a strict UTC database timestamp.
	 *
	 * @param mixed $value Candidate timestamp.
	 */
	private static function valid_timestamp( mixed $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
			return false;
		}
		$date   = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		$errors = \DateTimeImmutable::getLastErrors();
		return $date instanceof \DateTimeImmutable
			&& ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) )
			&& $date->format( 'Y-m-d H:i:s' ) === $value;
	}

	/**
	 * Shape a parsed checkpoint for callers without exposing its hash sets.
	 *
	 * @param array<string,mixed> $document Parsed checkpoint document.
	 * @return array{status:string,pending:int} Public checkpoint status.
	 */
	private static function status( array $document ): array {
		return array(
			'status'  => $document['status'],
			'pending' => count( $document['pendingHashes'] ),
		);
	}
}
