<?php
/**
 * The congregation's privacy notice and who has confirmed reading it.
 *
 * @package CLM\OverseerSuite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Mobile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A notice the secretary writes and each connected person confirms reading.
 *
 * This is a notice that was read, not a permission that was given: the
 * record says only that a person pressed the button under one revision of
 * the text. The notice itself is one row of the settings table; each
 * confirmation is one row of privacy_notice_reads per person and revision,
 * shared by all that person's devices.
 */
final class Privacy_Notice {
	/** The settings row that holds the notice. */
	public const SETTING_KEY = 'privacyNotice';

	/**
	 * The Secretary and the Coordinator both hold it, and nobody else does by
	 * default; it is also the capability behind the publisher list this
	 * screen shows. The Secretary does not hold clm_manage_security.
	 */
	public const CAPABILITY = Capabilities::MANAGE_GROUP_MEMBERS;

	public const TEXT_MAX_LENGTH         = 6000;
	public const BUTTON_LABEL_MAX_LENGTH = 40;
	public const REVISION_MAX            = 999999;
	public const DEFAULT_BUTTON_LABEL    = 'I have read and understand';

	private const LIST_LIMIT = 2000;

	/**
	 * The notice to show on a device, or null when there is nothing to show.
	 *
	 * Null when the notice is off or has no text, when the device has no
	 * person, and when that person has already confirmed this revision.
	 *
	 * @param string $participant_id The device's person, or '' when it has none.
	 * @return array{revision:int,text:string,buttonLabel:string}|null
	 * @throws \RuntimeException When the notice or its records cannot be read safely.
	 */
	public static function pending_for_participant( string $participant_id ): ?array {
		if ( '' === $participant_id ) {
			return null;
		}
		$notice = self::stored( false );
		if ( ! self::is_shown( $notice ) || null !== self::read_row( $participant_id, $notice['revision'] ) ) {
			return null;
		}
		return array(
			'revision'    => $notice['revision'],
			'text'        => $notice['text'],
			'buttonLabel' => $notice['buttonLabel'],
		);
	}

	/**
	 * Record that a device's person has read the current notice.
	 *
	 * Safe to send twice, and from two of the person's devices at once: the
	 * person's row is locked first, the first request writes the record and
	 * the others find it. The caller holds the access lock, which saving the
	 * notice also takes, so the revision cannot change under this check.
	 *
	 * The request names only the revision, so the stored hash is of the text
	 * WordPress holds for that revision at this moment. A correction saved
	 * without "ask again" keeps the revision, and a device that loaded the
	 * notice just before it still confirms the same revision: the hash then
	 * names the corrected wording, not the one on that screen.
	 *
	 * @param array<string,mixed> $device The authenticated mobile_devices row.
	 * @param array<string,mixed> $input  Exactly `revision`.
	 * @return array{acknowledged:true,revision:int}
	 * @throws Domain_Error When the device has no person, or the notice is off or has changed.
	 */
	public static function acknowledge( array $device, array $input ): array {
		global $wpdb;
		$participant_id = (string) ( $device['participant_id'] ?? '' );
		if ( '' === $participant_id ) {
			throw new Domain_Error( 'This device is not linked to a participant.', 403, 'participant_required' );
		}
		$participant_id = Input::id( $participant_id, 'participantId' );
		Input::assert_exact_keys( $input, array( 'revision' ), 'acknowledgement' );
		if ( ! array_key_exists( 'revision', $input ) || ! is_int( $input['revision'] ) ) {
			throw new Domain_Error( 'An acknowledgement needs exactly revision, as a whole number.' );
		}
		$revision  = Input::integer( $input['revision'], 1, self::REVISION_MAX, 'revision' );
		$device_id = (string) ( $device['id'] ?? '' );
		$device_id = 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $device_id ) ? $device_id : null;
		$platform  = strtolower( (string) ( $device['platform'] ?? '' ) );
		$platform  = 1 === preg_match( '/^[a-z0-9_-]{1,32}$/', $platform ) ? $platform : 'unknown';
		Access::with_provisioning_lock(
			static function () use ( $wpdb, $participant_id, $revision, $device_id, $platform ): void {
				Db::transaction(
					static function () use ( $wpdb, $participant_id, $revision, $device_id, $platform ): void {
						// One person's devices are answered one at a time.
						Db::clear_error();
						$person = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'participants' ), $participant_id ) );
						if ( Db::has_error() ) {
							throw new \RuntimeException( 'The participant could not be read safely.' );
						}
						if ( ! is_string( $person ) || $person !== $participant_id ) {
							throw new Domain_Error( 'This device is not linked to a participant.', 403, 'participant_required' );
						}
						$notice = self::stored( false );
						if ( ! self::is_shown( $notice ) || $notice['revision'] !== $revision ) {
							throw new Domain_Error( 'The privacy notice has changed. Please read the new one.', 409, 'privacy_notice_changed' );
						}
						if ( null !== self::read_row( $participant_id, $revision ) ) {
							return;
						}
						Db::clear_error();
						$inserted = $wpdb->insert(
							Tables::name( 'privacy_notice_reads' ),
							array(
								'id'              => Input::uuid(),
								'participant_id'  => $participant_id,
								'revision'        => $revision,
								'text_hash'       => hash( 'sha256', $notice['text'] ),
								'acknowledged_at' => Input::now(),
								'device_id'       => $device_id,
								'platform'        => $platform,
							),
							array( '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
						);
						if ( false === $inserted ) {
							if ( Db::is_duplicate_error( (string) $wpdb->last_error ) ) {
								// Another of the person's devices wrote the same record first.
								return;
							}
							Db::assert_write( $inserted, 'The privacy notice record could not be saved.' );
						}
						$metadata = array( 'revision' => $revision );
						if ( null !== $device_id ) {
							$metadata['deviceId'] = $device_id;
						}
						Security::require_audit( 'privacy_notice.read', 'privacy_notice', $participant_id, null, 'success', $metadata );
					}
				);
			}
		);
		return array(
			'acknowledged' => true,
			'revision'     => $revision,
		);
	}

	/**
	 * The notice, and who has read it, for the WordPress screen.
	 *
	 * The list holds the current publishers (active and not past their leave
	 * date) of the groups the viewer may see.
	 *
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the notice or the list cannot be read safely.
	 */
	public static function console(): array {
		global $wpdb;
		Security::require_cap( self::CAPABILITY );
		Security::require_browser_session();
		$notice = self::stored( false );
		$groups = Security::current_user_groups();
		$rows   = array();
		if ( array() !== $groups ) {
			foreach ( $groups as $group_id ) {
				Security::require_group( $group_id, self::CAPABILITY );
			}
			$in   = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
			$args = array_merge(
				array( Tables::name( 'participants' ), Tables::name( 'groups' ), Tables::name( 'privacy_notice_reads' ), $notice['revision'] ),
				$groups,
				array( Input::today(), self::LIST_LIMIT )
			);
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
					"SELECT p.id, p.group_id, p.first_name, p.last_name, g.label AS group_label, r.acknowledged_at, r.platform FROM %i p LEFT JOIN %i g ON g.id = p.group_id LEFT JOIN %i r ON r.participant_id = p.id AND r.revision = %d WHERE p.active = 1 AND p.group_id IN ($in) AND (p.leave_date IS NULL OR p.leave_date >= %s) ORDER BY p.last_name, p.first_name, p.id LIMIT %d",
					...$args
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'The privacy notice list could not be read safely.' );
			}
		}
		$unread_ids = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $row['acknowledged_at'] ) || '' === (string) $row['acknowledged_at'] ) {
				$unread_ids[] = (string) $row['id'];
			}
		}
		$latest_devices = array();
		if ( array() !== $unread_ids ) {
			$device_in   = implode( ',', array_fill( 0, count( $unread_ids ), '%s' ) );
			$device_args = array_merge( array( Tables::name( 'mobile_devices' ) ), $unread_ids );
			Db::clear_error();
			$device_rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
					"SELECT participant_id, platform, app_version, last_seen_at, created_at, id FROM %i WHERE revoked_at IS NULL AND participant_id IN ($device_in) ORDER BY last_seen_at DESC, created_at DESC, id DESC",
					...$device_args
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $device_rows ) ) {
				throw new \RuntimeException( 'The connected device list could not be read safely.' );
			}
			foreach ( $device_rows as $device_row ) {
				$participant_id = (string) ( $device_row['participant_id'] ?? '' );
				if ( '' === $participant_id ) {
					continue;
				}
				$candidate_key = array(
					(string) ( $device_row['last_seen_at'] ?? '' ),
					(string) ( $device_row['created_at'] ?? '' ),
					(string) ( $device_row['id'] ?? '' ),
				);
				if ( ! isset( $latest_devices[ $participant_id ] ) || $candidate_key > $latest_devices[ $participant_id ]['key'] ) {
					$latest_devices[ $participant_id ] = array(
						'key'      => $candidate_key,
						'platform' => (string) ( $device_row['platform'] ?? '' ),
						'version'  => (string) ( $device_row['app_version'] ?? '' ),
					);
				}
			}
		}
		$publishers = array();
		$read       = 0;
		foreach ( $rows as $row ) {
			$participant_id = (string) $row['id'];
			$read_at        = isset( $row['acknowledged_at'] ) && '' !== (string) $row['acknowledged_at'] ? (string) $row['acknowledged_at'] : null;
			if ( null !== $read_at ) {
				++$read;
			}
			$device       = null === $read_at ? ( $latest_devices[ $participant_id ] ?? null ) : null;
			$publishers[] = array(
				'participantId'   => $participant_id,
				'name'            => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
				'groupId'         => (int) $row['group_id'],
				'groupLabel'      => (string) ( $row['group_label'] ?? '' ),
				'readAt'          => $read_at,
				'platform'        => null === $read_at ? null : (string) ( $row['platform'] ?? '' ),
				'connectedDevice' => null === $device ? null : array(
					'platform'        => $device['platform'],
					'appVersionLabel' => Mobile::app_version_label( $device['platform'], $device['version'] ),
				),
			);
		}
		return array(
			'notice'             => $notice,
			'defaultButtonLabel' => self::DEFAULT_BUTTON_LABEL,
			'limits'             => array(
				'textMaxLength'        => self::TEXT_MAX_LENGTH,
				'buttonLabelMaxLength' => self::BUTTON_LABEL_MAX_LENGTH,
			),
			'canSave'            => Security::can_all_active_groups( self::CAPABILITY ),
			'publishers'         => $publishers,
			'counts'             => array(
				'read'    => $read,
				'notRead' => count( $publishers ) - $read,
				'total'   => count( $publishers ),
			),
		);
	}

	/**
	 * Save the notice from the WordPress screen.
	 *
	 * The revision is the server's: it becomes 1 the first time a notice with
	 * text is saved, and goes up by one only when `askAgain` is true, so
	 * correcting a typo does not ask everyone to read the notice again.
	 *
	 * A notice written after the text had been emptied is a new notice, so it
	 * also gets a new revision: records of the old one must not hide it.
	 *
	 * `expectedRevision` is the revision the form was loaded with. When it is
	 * sent and the notice has moved on (someone else saved it, or this same
	 * request already went through once), nothing is saved.
	 *
	 * @param array<string,mixed> $input `enabled`, `text`, `buttonLabel` and optionally `askAgain` and `expectedRevision`.
	 * @return array<string,mixed> The screen's data after the change.
	 * @throws Domain_Error When the request is invalid or the account may not save the notice.
	 */
	public static function save( array $input ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'enabled', 'text', 'buttonLabel', 'askAgain', 'expectedRevision' ), 'privacy notice' );
		foreach ( array( 'enabled', 'text', 'buttonLabel' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				throw new Domain_Error( 'A privacy notice needs enabled, text and buttonLabel.' );
			}
		}
		$enabled   = Input::boolean( $input['enabled'], 'enabled' );
		$ask_again = array_key_exists( 'askAgain', $input ) ? Input::boolean( $input['askAgain'], 'askAgain' ) : false;
		$expected  = null;
		if ( array_key_exists( 'expectedRevision', $input ) ) {
			if ( ! is_int( $input['expectedRevision'] ) ) {
				throw new Domain_Error( 'expectedRevision must be a whole number.' );
			}
			$expected = Input::integer( $input['expectedRevision'], 0, self::REVISION_MAX, 'expectedRevision' );
		}
		$text  = self::plain_text( $input['text'], true, self::TEXT_MAX_LENGTH, 'text' );
		$label = self::plain_text( $input['buttonLabel'], false, self::BUTTON_LABEL_MAX_LENGTH, 'buttonLabel' );
		if ( '' === $label ) {
			$label = self::DEFAULT_BUTTON_LABEL;
		}
		if ( '' === $text && $enabled ) {
			throw new Domain_Error( 'Write the notice before you switch it on.', 400, 'privacy_notice_text_required' );
		}
		if ( '' === $text && $ask_again ) {
			throw new Domain_Error( 'Write the notice before you ask everyone to read it again.', 400, 'privacy_notice_text_required' );
		}
		Security::require_browser_session();
		Access::with_provisioning_lock(
			static function () use ( $wpdb, $enabled, $ask_again, $text, $label, $expected ): void {
				Security::require_fresh_cap( self::CAPABILITY );
				Security::require_browser_session();
				// The notice is for the whole congregation.
				Security::require_all_active_groups( self::CAPABILITY );
				Db::transaction(
					static function () use ( $wpdb, $enabled, $ask_again, $text, $label, $expected ): void {
						$current  = self::stored( true );
						$revision = $current['revision'];
						if ( null !== $expected && $expected !== $revision ) {
							throw new Domain_Error( 'The notice was changed after you opened this page. Reload the page, then make your change again.', 409, 'privacy_notice_out_of_date' );
						}
						// Text written where there was none is a new notice, even
						// when an earlier one once used this revision.
						if ( '' !== $text && ( $revision < 1 || $ask_again || '' === $current['text'] ) ) {
							++$revision;
						}
						if ( $revision > self::REVISION_MAX ) {
							throw new Domain_Error( 'The notice cannot be sent out again.', 409, 'privacy_notice_revision_limit' );
						}
						// Escaped to ASCII: wpdb refuses other characters in a raw
						// query on the settings table.
						$encoded = Settings::stored_json(
							array(
								'enabled'     => $enabled,
								'text'        => $text,
								'buttonLabel' => $label,
								'revision'    => $revision,
							)
						);
						Db::assert_write(
							$wpdb->query(
								$wpdb->prepare(
									'INSERT INTO %i (setting_key,setting_value,is_encrypted,key_id,updated_at,updated_by) VALUES (%s,%s,0,NULL,%s,%d) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_encrypted=0,key_id=NULL,updated_at=VALUES(updated_at),updated_by=VALUES(updated_by)',
									Tables::name( 'settings' ),
									self::SETTING_KEY,
									$encoded,
									Input::now(),
									get_current_user_id()
								)
							),
							'The privacy notice could not be saved.'
						);
						Security::require_audit(
							'privacy_notice.update',
							'privacy_notice',
							'global',
							null,
							'success',
							array(
								'revision' => $revision,
								'status'   => $enabled ? 'on' : 'off',
							)
						);
					}
				);
			}
		);
		return self::console();
	}

	/**
	 * Remove a deleted person's records.
	 *
	 * Runs inside the caller's participant deletion transaction. The records
	 * never block deleting a person.
	 *
	 * @param string $participant_id Deleted participant identifier.
	 * @throws \RuntimeException When deletion fails.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE participant_id = %s', Tables::name( 'privacy_notice_reads' ), $participant_id )
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Participant privacy notice records could not be removed.' );
		}
	}

	/**
	 * Read the stored notice. With no row yet, the notice is off and empty.
	 *
	 * @param bool $lock Whether to lock the row inside the caller's transaction.
	 * @return array{enabled:bool,text:string,buttonLabel:string,revision:int}
	 * @throws \RuntimeException When the row cannot be read or is not a valid notice.
	 */
	private static function stored( bool $lock ): array {
		global $wpdb;
		$query = 'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s LIMIT 1' . ( $lock ? ' FOR UPDATE' : '' );
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both fixed queries are prepared here.
		$row = $wpdb->get_row( $wpdb->prepare( $query, Tables::name( 'settings' ), self::SETTING_KEY ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The privacy notice could not be read safely.' );
		}
		if ( null === $row ) {
			return array(
				'enabled'     => false,
				'text'        => '',
				'buttonLabel' => self::DEFAULT_BUTTON_LABEL,
				'revision'    => 0,
			);
		}
		if ( ! is_array( $row ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
			throw new \RuntimeException( 'The privacy notice is not readable safely.' );
		}
		try {
			$value = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 8, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text with the prior throwable preserved only for diagnostics.
			throw new \RuntimeException( 'The stored privacy notice is invalid.', 0, $error );
		}
		if (
			! is_array( $value )
			|| ! is_bool( $value['enabled'] ?? null )
			|| ! is_string( $value['text'] ?? null )
			|| ! is_string( $value['buttonLabel'] ?? null )
			|| ! is_int( $value['revision'] ?? null )
			|| $value['revision'] < 0
			|| $value['revision'] > self::REVISION_MAX
			|| self::client_length( $value['text'] ) > self::TEXT_MAX_LENGTH
			|| '' === $value['buttonLabel']
			|| self::client_length( $value['buttonLabel'] ) > self::BUTTON_LABEL_MAX_LENGTH
		) {
			throw new \RuntimeException( 'The stored privacy notice is invalid.' );
		}
		return array(
			'enabled'     => $value['enabled'],
			'text'        => $value['text'],
			'buttonLabel' => $value['buttonLabel'],
			'revision'    => $value['revision'],
		);
	}

	/**
	 * Whether devices are shown this notice.
	 *
	 * @param array{enabled:bool,text:string,buttonLabel:string,revision:int} $notice Stored notice.
	 */
	private static function is_shown( array $notice ): bool {
		return $notice['enabled'] && '' !== $notice['text'] && $notice['revision'] >= 1;
	}

	/**
	 * One person's record for one revision, or null when there is none.
	 *
	 * @param string $participant_id Participant identifier.
	 * @param int    $revision       Notice revision.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the records cannot be read safely.
	 */
	private static function read_row( string $participant_id, int $revision ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, acknowledged_at FROM %i WHERE participant_id = %s AND revision = %d LIMIT 1',
				Tables::name( 'privacy_notice_reads' ),
				$participant_id,
				$revision
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The privacy notice records could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Plain text exactly as it was typed, apart from the tidying below.
	 *
	 * The apps show the notice and its button as plain text, so nothing is
	 * removed for looking like markup: "<" and "%20" stay what they are. The
	 * WordPress text sanitizers are not used here because they drop such
	 * characters without saying so, and the notice people confirm must be the
	 * one the Secretary wrote. Line breaks become "\n" (a space in the
	 * one-line button label), tabs become spaces, the invisible marks the apps
	 * refuse are removed, and so is everything at either end that any of the
	 * apps counts as white space (a no-break space, for one), so that text the
	 * server takes as written is never blank on a device.
	 *
	 * @param mixed  $value     Untrusted text.
	 * @param bool   $multiline Whether line breaks are kept.
	 * @param int    $max       Maximum length.
	 * @param string $field     Field label.
	 * @throws Domain_Error When the value is not valid text or is too long.
	 */
	private static function plain_text( mixed $value, bool $multiline, int $max, string $field ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must be text.', $field ) );
		}
		$value = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), $value );
		$value = Input::without_invisible_marks( $value, $multiline );
		if ( ! $multiline ) {
			$value = (string) preg_replace( '/[\s\p{Z}]+/u', ' ', $value );
		}
		$text = (string) preg_replace( '/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value );
		self::assert_client_length( $text, $max, $field );
		return $text;
	}

	/**
	 * The length this server measures: UTF-16 units, so an emoji counts as
	 * two. The apps count an emoji as one, so they accept everything that
	 * passes here.
	 *
	 * @param string $value Valid UTF-8 text.
	 */
	private static function client_length( string $value ): int {
		$length = 0;
		$bytes  = strlen( $value );
		for ( $i = 0; $i < $bytes; $i++ ) {
			$byte = ord( $value[ $i ] );
			if ( 0x80 === ( $byte & 0xC0 ) ) {
				continue;
			}
			$length += $byte >= 0xF0 ? 2 : 1;
		}
		return $length;
	}

	/**
	 * Refuse text that is too long by the server's count, which no app exceeds.
	 *
	 * @param string $value Normalized text.
	 * @param int    $max   Maximum length.
	 * @param string $field Field label.
	 * @throws Domain_Error When the limit is exceeded.
	 */
	private static function assert_client_length( string $value, int $max, string $field ): void {
		if ( self::client_length( $value ) > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s must not exceed %d characters.', $field, $max ) );
		}
	}
}
