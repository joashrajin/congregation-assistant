<?php
/**
 * Congregation-wide request asking families to review or enter their emergency details.
 *
 * Mirrors the Privacy_Notice pattern: a Coordinator or Secretary switches the
 * request on (and can ask everyone again later), bumping the revision. Each
 * connected primary contact or family reporter gets a one-time notification
 * for that revision and sees a prompt card on Overview until their family's
 * emergency record is saved or confirmed as still up to date. The Emergency
 * screen names the next step for every other family: a secure link, or asking
 * them and entering the details for them.
 *
 * @package CLM\OverseerSuite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Mobile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Manages the congregation-wide emergency info request for connected apps. */
final class Emergency_Info_Request {
	/** The settings row that holds the request state. */
	public const SETTING_KEY = 'emergencyInfoRequest';

	/** Capability required to switch the request on or ask everyone again. */
	public const CAPABILITY = 'clm_manage_emergency';

	/** Capability required to view completion status. */
	public const VIEW_CAPABILITY = 'clm_view_emergency';

	/** The notification holds the whole message: an older app shows nothing else. */
	public const MESSAGE_MAX_LENGTH = Notifications::MAX_BODY_CHARS;
	public const REVISION_MAX       = 999999;
	public const DEFAULT_MESSAGE    = 'Please review or enter your family emergency contact details.';

	private const LIST_LIMIT = 1000;

	/** The family has answered, or has a record while nobody was ever asked. */
	private const NEXT_DONE = 'done';
	/** Someone who may answer has the app. */
	private const NEXT_APP = 'app';
	/** Nobody has the app; a secure link works. */
	private const NEXT_LINK = 'link';
	/** Nobody has the app, and the link's form may not replace what an overseer entered. */
	private const NEXT_OVERSEER = 'overseer';

	/**
	 * The pending request to show on a device, or null when nothing is needed.
	 *
	 * Null when the request is off, when the device has no participant, when the
	 * participant has left, is not in a family or cannot edit it, or when the
	 * family's emergency record was already saved/confirmed at or after
	 * `requestedAt`.
	 *
	 * @param string $participant_id The device's person, or '' when it has none.
	 * @return array{revision:int,message:string,requestedAt:string,familyId:string,familyName:string,hasRecord:bool}|null
	 * @throws \RuntimeException When the request or family state cannot be read safely.
	 */
	public static function pending_for_participant( string $participant_id ): ?array {
		if ( '' === $participant_id ) {
			return null;
		}
		$request = self::stored( false );
		if ( ! self::is_active( $request ) ) {
			return null;
		}
		$summary = Emergency::get_self_household_summary( $participant_id );
		if ( null === $summary || ! $summary['canEdit'] ) {
			return null;
		}
		$record_updated_at = $summary['recordUpdatedAt'];
		if ( self::has_answered( $record_updated_at, $request['requestedAt'] ) ) {
			return null;
		}
		try {
			Participants::row_for_self_service( $participant_id );
		} catch ( Domain_Error ) {
			// Saving and confirming refuse someone who has left, so don't ask them.
			return null;
		}
		return array(
			'revision'    => $request['revision'],
			'message'     => '' !== $request['message'] ? $request['message'] : self::DEFAULT_MESSAGE,
			'requestedAt' => $request['requestedAt'],
			'familyId'    => $summary['familyId'],
			'familyName'  => $summary['familyName'],
			'hasRecord'   => null !== $record_updated_at,
		);
	}

	/**
	 * The request, and what is next for every family, for the WordPress screen.
	 *
	 * `next` is the one thing that remains for a family: nothing (done), waiting
	 * for the person with the app in `contact` (app), sending a secure link
	 * (link), or asking them and entering it for them (overseer), because the
	 * link's form does not replace details that an overseer entered. The counts
	 * add up the same way. A family whose members have all left has nobody to
	 * ask, so it is in neither; one without any members yet is.
	 *
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the request or family list cannot be read safely.
	 */
	public static function console(): array {
		Security::require_cap( self::VIEW_CAPABILITY );
		Security::require_browser_session();
		$request = self::stored( false );
		$groups  = Security::current_user_groups();
		foreach ( $groups as $group_id ) {
			Security::require_group( $group_id, self::VIEW_CAPABILITY );
		}
		$rows     = self::list_families( $groups );
		$people   = self::people_by_family( $groups );
		$families = array();
		$counts   = array(
			'total'     => count( $rows ),
			'completed' => 0,
			'app'       => 0,
			'link'      => 0,
			'overseer'  => 0,
		);
		foreach ( $rows as $row ) {
			$family_id         = (string) $row['id'];
			$record_updated_at = (string) ( $row['record_updated_at'] ?? '' );
			$record_updated_at = '' === $record_updated_at ? null : $record_updated_at;
			$record_source     = null === $record_updated_at ? null : (string) $row['record_source'];
			$contact           = $people[ $family_id ]['connected'][0] ?? null;
			$next              = match ( true ) {
				self::has_answered( $record_updated_at, $request['requestedAt'] ) => self::NEXT_DONE,
				null !== $contact => self::NEXT_APP,
				Emergency::link_form_may_replace( $record_source ) => self::NEXT_LINK,
				default => self::NEXT_OVERSEER,
			};
			++$counts[ self::NEXT_DONE === $next ? 'completed' : $next ];
			$families[] = array(
				'familyId'           => $family_id,
				'name'               => (string) $row['name'],
				'groupId'            => (int) $row['group_id'],
				'groupLabel'         => (string) ( $row['group_label'] ?? '' ),
				'hasRecord'          => null !== $record_updated_at,
				'recordUpdatedAt'    => $record_updated_at,
				'completed'          => self::NEXT_DONE === $next,
				'next'               => $next,
				'hasActiveInvite'    => (bool) $row['has_active_invite'],
				'primaryContactName' => $people[ $family_id ]['primaryName'] ?? null,
				'contact'            => self::NEXT_APP === $next ? $contact : null,
			);
		}

		return array(
			'request'         => $request,
			'defaultMessage'  => self::DEFAULT_MESSAGE,
			'limits'          => array(
				'messageMaxLength' => self::MESSAGE_MAX_LENGTH,
			),
			'canSave'         => Security::can_all_active_groups( self::CAPABILITY ),
			'families'        => $families,
			'unassignedCount' => self::count_unassigned_publishers( $groups ),
			'counts'          => $counts,
		);
	}

	/**
	 * Save or re-send the congregation-wide emergency info request.
	 *
	 * Switching the request on (when previously off or with no revision yet) or
	 * passing `askAgain: true` increments `revision`, records `requestedAt`, and
	 * sends a one-time inbox/push notification to every connected primary
	 * contact or family reporter.
	 *
	 * `expectedVersion` is the request's `version` the form was loaded with.
	 * Every save changes it, so a page that is older than somebody else's save,
	 * or a save that is sent twice, changes nothing and asks nobody again.
	 *
	 * @param array<string,mixed> $input `enabled`, `message`, `expectedVersion` and optional `askAgain`.
	 * @return array<string,mixed> Updated console payload, and how many people were `notified`.
	 * @throws Domain_Error When input or permissions are invalid.
	 */
	public static function save( array $input ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'enabled', 'message', 'askAgain', 'expectedVersion' ), 'emergency info request' );
		if ( ! array_key_exists( 'enabled', $input ) || ! array_key_exists( 'message', $input ) ) {
			throw new Domain_Error( 'An emergency info request needs enabled and message.' );
		}
		$enabled   = Input::boolean( $input['enabled'], 'enabled' );
		$ask_again = array_key_exists( 'askAgain', $input ) ? Input::boolean( $input['askAgain'], 'askAgain' ) : false;
		$expected  = $input['expectedVersion'] ?? null;
		if ( ! is_string( $expected ) || '' === $expected ) {
			throw new Domain_Error( 'expectedVersion is required.' );
		}
		$message = self::clean_message( $input['message'] );
		if ( '' === $message ) {
			$message = self::DEFAULT_MESSAGE;
		}
		Security::require_browser_session();

		$asked = false;
		Access::with_provisioning_lock(
			static function () use ( $wpdb, $enabled, $ask_again, $message, $expected, &$asked ): void {
				Security::require_fresh_cap( self::CAPABILITY );
				Security::require_browser_session();
				Security::require_all_active_groups( self::CAPABILITY );
				Db::transaction(
					static function () use ( $wpdb, $enabled, $ask_again, $message, $expected, &$asked ): void {
						$current  = self::stored( true );
						$revision = $current['revision'];
						if ( $expected !== $current['version'] ) {
							throw new Domain_Error( 'The emergency info request was changed after you opened this page. Reload the page, then make your change again.', 409, 'emergency_info_request_out_of_date' );
						}
						$requested_at = $current['requestedAt'];
						$asked        = $enabled && ( $revision < 1 || ! $current['enabled'] || $ask_again );
						if ( $asked ) {
							++$revision;
							$requested_at = Input::now();
						}
						if ( $revision > self::REVISION_MAX ) {
							throw new Domain_Error( 'The emergency info request cannot be sent out again.', 409, 'emergency_info_request_revision_limit' );
						}
						$encoded = Settings::stored_json(
							array(
								'enabled'     => $enabled,
								'message'     => $message,
								'revision'    => $revision,
								'requestedAt' => $requested_at,
								'version'     => (int) $current['version'] + 1,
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
							'The emergency info request could not be saved.'
						);
						Security::require_audit(
							'emergency_info_request.update',
							'emergency_info_request',
							'global',
							null,
							'success',
							array(
								'revision' => $revision,
								'status'   => $enabled ? 'on' : 'off',
								'asked'    => $asked,
							)
						);
					}
				);
			}
		);

		if ( ! $enabled || $asked ) {
			// Nobody has to answer any more, or the new notification takes the old one's place.
			Notifications::retire_emergency_info_request();
		}
		$notified           = $asked ? self::notify( $message ) : 0;
		$result             = self::console();
		$result['notified'] = $notified;
		return $result;
	}

	/**
	 * Mark the request's unread notifications of a family read, once it has
	 * answered: saved or confirmed in the app, sent the secure form, or an
	 * overseer entered the details.
	 *
	 * Runs after the answer is stored, and never throws: the answer stays saved
	 * whatever happens here.
	 *
	 * @param string $family_id Family identifier.
	 */
	public static function note_family_answer( string $family_id ): void {
		Db::after_commit(
			static function () use ( $family_id ): void {
				Notifications::retire_emergency_info_request( $family_id );
			}
		);
	}

	/**
	 * Mark the request's unread notifications read of everyone who may no longer
	 * answer, once a family was deleted or has other members.
	 *
	 * Runs after the change is stored, and never throws: the change stays saved
	 * whatever happens here.
	 */
	public static function note_family_change(): void {
		Db::after_commit(
			static function (): void {
				Notifications::retire_unanswerable_emergency_info_requests();
			}
		);
	}

	/**
	 * Tell everyone who may answer and has the app.
	 *
	 * The request is saved already, so a problem here is reported and never
	 * makes the save look failed.
	 *
	 * @param string $message Plain-text request message.
	 * @return int How many people really got the notification.
	 */
	private static function notify( string $message ): int {
		$notified = 0;
		Db::after_commit(
			static function () use ( $message, &$notified ): void {
				$notified = Notifications::record_emergency_info_request( self::connected_editor_ids(), $message );
			}
		);
		return $notified;
	}

	/**
	 * Everyone in the congregation who may answer and has the app.
	 *
	 * @return list<string> Participant IDs.
	 */
	private static function connected_editor_ids(): array {
		$ids = array();
		foreach ( self::people_by_family( Security::current_user_groups() ) as $family ) {
			$ids = array_merge( $ids, array_column( $family['connected'], 'participantId' ) );
		}
		return $ids;
	}

	/**
	 * Whether a family's record answers the request.
	 *
	 * Before anybody was ever asked, a family with a record is up to date.
	 *
	 * @param string|null $record_updated_at When the family's record was last saved or confirmed, or null without one.
	 * @param string      $requested_at      When everyone was last asked, or '' for never.
	 */
	private static function has_answered( ?string $record_updated_at, string $requested_at ): bool {
		return null !== $record_updated_at && $record_updated_at >= $requested_at;
	}

	/**
	 * The families of some groups with their record's state, in the
	 * congregation's own group order and then by name. A family whose members
	 * have all left is left out: nobody in it can answer.
	 *
	 * @param array<int,int> $groups Group IDs.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the families cannot be read safely.
	 */
	private static function list_families( array $groups ): array {
		global $wpdb;
		if ( array() === $groups ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args = array_merge(
			array(
				Tables::name( 'emergency_invites' ),
				Input::now(),
				Tables::name( 'emergency_families' ),
				Tables::name( 'groups' ),
				Tables::name( 'emergency_records' ),
			),
			$groups,
			array(
				Tables::name( 'emergency_family_members' ),
				Tables::name( 'emergency_family_members' ),
				Tables::name( 'participants' ),
				Input::today(),
				self::LIST_LIMIT,
			)
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated %d IN-list placeholders with variadic arguments.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT f.id, f.group_id, f.name, g.label AS group_label, r.updated_at AS record_updated_at, r.source AS record_source,
				 EXISTS (SELECT 1 FROM %i i WHERE i.family_id = f.id AND i.disabled = 0 AND i.expires_at > %s AND i.use_count < i.max_uses) AS has_active_invite
				 FROM %i f
				 LEFT JOIN %i g ON g.id = f.group_id
				 LEFT JOIN %i r ON r.family_id = f.id AND r.deleted_at IS NULL
				 WHERE f.group_id IN ({$in})
				   AND (
				     NOT EXISTS (SELECT 1 FROM %i m WHERE m.family_id = f.id)
				     OR EXISTS (
				       SELECT 1 FROM %i m INNER JOIN %i p ON p.id = m.participant_id
				       WHERE m.family_id = f.id AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				     )
				   )
				 ORDER BY g.display_order, g.label, g.id, f.name, f.id
				 LIMIT %d",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The emergency info request list could not be read safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * For every family of some groups: the name of its primary contact, and who
	 * can answer in a connected app, the primary contact first.
	 *
	 * Who may answer is the rule the app itself uses (can_edit_household). Only
	 * people who are in the congregation today count, also for the name.
	 *
	 * @param array<int,int> $groups Group IDs.
	 * @return array<string,array{primaryName:?string,connected:list<array{participantId:string,name:string,role:string,platform:string,appVersionLabel:string}>}>
	 * @throws \RuntimeException When the members or devices cannot be read safely.
	 */
	private static function people_by_family( array $groups ): array {
		global $wpdb;
		if ( array() === $groups ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args = array_merge(
			array(
				Tables::name( 'emergency_family_members' ),
				Tables::name( 'emergency_families' ),
				Tables::name( 'participants' ),
			),
			$groups
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated %d IN-list placeholders with variadic arguments.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.family_id, m.participant_id, m.is_primary_contact, m.can_report_for_family, p.first_name, p.last_name, p.active, p.leave_date
				 FROM %i m
				 INNER JOIN %i f ON f.id = m.family_id
				 INNER JOIN %i p ON p.id = m.participant_id
				 WHERE f.group_id IN ({$in}) AND (m.is_primary_contact = 1 OR m.can_report_for_family = 1)
				 ORDER BY m.is_primary_contact DESC, p.last_name, p.first_name, p.id",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The family contacts could not be read safely.' );
		}
		$today   = Input::today();
		$editors = array_filter( $rows, static fn( array $row ): bool => Emergency::can_edit_household( $row ) && Emergency::is_current_person( $row, $today ) );
		$devices = self::latest_devices_for( array_values( array_map( 'strval', array_column( $editors, 'participant_id' ) ) ) );
		$people  = array();
		foreach ( $rows as $index => $row ) {
			$family_id              = (string) $row['family_id'];
			$participant_id         = (string) $row['participant_id'];
			$name                   = trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] );
			$is_primary             = (bool) $row['is_primary_contact'];
			$people[ $family_id ] ??= array(
				'primaryName' => null,
				'connected'   => array(),
			);
			if ( $is_primary && isset( $editors[ $index ] ) ) {
				$people[ $family_id ]['primaryName'] = $name;
			}
			if ( isset( $editors[ $index ], $devices[ $participant_id ] ) ) {
				$people[ $family_id ]['connected'][] = array(
					'participantId'   => $participant_id,
					'name'            => $name,
					'role'            => $is_primary ? 'primary' : 'reporter',
					'platform'        => $devices[ $participant_id ]['platform'],
					'appVersionLabel' => Mobile::app_version_label( $devices[ $participant_id ]['platform'], $devices[ $participant_id ]['version'] ),
				);
			}
		}
		return $people;
	}

	/**
	 * Read the stored request settings.
	 *
	 * @param bool $lock Whether to lock the row inside the caller's transaction.
	 * @return array{enabled:bool,message:string,revision:int,requestedAt:string,version:string} `version` is another one after every save.
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	private static function stored( bool $lock ): array {
		global $wpdb;
		$query = 'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s LIMIT 1' . ( $lock ? ' FOR UPDATE' : '' );
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed query prepared here.
		$row = $wpdb->get_row( $wpdb->prepare( $query, Tables::name( 'settings' ), self::SETTING_KEY ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The emergency info request could not be read safely.' );
		}
		if ( null === $row ) {
			return array(
				'enabled'     => false,
				'message'     => self::DEFAULT_MESSAGE,
				'revision'    => 0,
				'requestedAt' => '',
				'version'     => '0',
			);
		}
		if ( ! is_array( $row ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
			throw new \RuntimeException( 'The emergency info request is not readable safely.' );
		}
		try {
			$value = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 8, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text.
			throw new \RuntimeException( 'The stored emergency info request is invalid.', 0, $error );
		}
		if (
			! is_array( $value )
			|| ! is_bool( $value['enabled'] ?? null )
			|| ! is_string( $value['message'] ?? null )
			|| ! is_int( $value['revision'] ?? null )
			|| ! is_string( $value['requestedAt'] ?? null )
			|| ! is_int( $value['version'] ?? null )
			|| $value['revision'] < 0
			|| $value['revision'] > self::REVISION_MAX
		) {
			throw new \RuntimeException( 'The stored emergency info request is invalid.' );
		}
		return array(
			'enabled'     => $value['enabled'],
			'message'     => $value['message'],
			'revision'    => $value['revision'],
			'requestedAt' => $value['requestedAt'],
			'version'     => (string) $value['version'],
		);
	}

	/**
	 * Whether devices should be prompted for this request.
	 *
	 * @param array{enabled:bool,message:string,revision:int,requestedAt:string,version:string} $request Request state.
	 */
	private static function is_active( array $request ): bool {
		return $request['enabled'] && $request['revision'] >= 1 && '' !== $request['requestedAt'];
	}

	/**
	 * Normalize a request message as plain text.
	 *
	 * @param mixed $value Raw input value.
	 * @throws Domain_Error When invalid or too long.
	 */
	private static function clean_message( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			throw new Domain_Error( 'message must be text.' );
		}
		$text = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), $value );
		$text = trim( $text );
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
		if ( $len > self::MESSAGE_MAX_LENGTH ) {
			throw new Domain_Error( 'The message is too long. Keep it under ' . absint( self::MESSAGE_MAX_LENGTH ) . ' characters.' );
		}
		return $text;
	}

	/**
	 * Latest connected device metadata per participant ID: a login that was not
	 * revoked and has not run out.
	 *
	 * @param array<int,string> $participant_ids Participant IDs.
	 * @return array<string,array{platform:string,version:string}>
	 * @throws \RuntimeException When the connected device list cannot be read safely.
	 */
	private static function latest_devices_for( array $participant_ids ): array {
		global $wpdb;
		if ( array() === $participant_ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$args = array_merge( array( Tables::name( 'mobile_devices' ), Input::now() ), $participant_ids );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated %s IN-list placeholders.
		$device_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT participant_id, platform, app_version, last_seen_at, created_at, id FROM %i WHERE revoked_at IS NULL AND refresh_expires_at >= %s AND participant_id IN ({$in}) ORDER BY last_seen_at DESC, created_at DESC, id DESC",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $device_rows ) ) {
			throw new \RuntimeException( 'The connected device list could not be read safely.' );
		}
		$latest = array();
		foreach ( $device_rows as $device_row ) {
			$pid = (string) ( $device_row['participant_id'] ?? '' );
			if ( '' === $pid || isset( $latest[ $pid ] ) ) {
				continue;
			}
			$latest[ $pid ] = array(
				'platform' => (string) ( $device_row['platform'] ?? '' ),
				'version'  => (string) ( $device_row['app_version'] ?? '' ),
			);
		}
		return $latest;
	}

	/**
	 * Count active publishers in the given groups who are not in any family yet.
	 *
	 * @param array<int,int> $groups Group IDs.
	 * @throws \RuntimeException When they cannot be counted safely.
	 */
	private static function count_unassigned_publishers( array $groups ): int {
		global $wpdb;
		if ( array() === $groups ) {
			return 0;
		}
		$in   = implode( ',', array_fill( 0, count( $groups ), '%d' ) );
		$args = array_merge(
			array(
				Tables::name( 'participants' ),
				Tables::name( 'emergency_family_members' ),
			),
			$groups,
			array( Input::today() )
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated %d IN-list placeholders.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i p
				 LEFT JOIN %i m ON m.participant_id = p.id
				 WHERE m.id IS NULL
				   AND p.active = 1
				   AND p.group_id IN ({$in})
				   AND (p.leave_date IS NULL OR p.leave_date >= %s)",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The publishers without a family could not be counted safely.' );
		}
		return max( 0, (int) $count );
	}
}
