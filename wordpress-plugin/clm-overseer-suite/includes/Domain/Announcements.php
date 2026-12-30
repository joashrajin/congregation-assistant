<?php
/**
 * Congregation Notice Board notices and encrypted attachments.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Picture_Metadata;
use CLM\OverseerSuite\Private_Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Congregation Notice Board notices. The Coordinator and Secretary post, pin,
 * change and turn them off. What the other elders write waits for their
 * approval (Notice_Proposals). Supports titled notices, categories, pinning,
 * custom expiry (7 to 365 days) or standing visibility until turned off,
 * audience targeting, and encrypted attachments. A notice has a text, a file
 * or both: one that is only a title and a document is stored with an empty body.
 */
final class Announcements {
	public const MAX_TITLE_CHARS              = 120;
	public const MAX_BODY_CHARS               = 4000;
	public const LIFETIME_DAYS                = 7;
	public const MIN_LIFETIME_DAYS            = 7;
	public const MAX_LIFETIME_DAYS            = 365;
	public const MAX_ACTIVE                   = 50;
	public const STANDING_EXPIRES_AT_FALLBACK = '9999-12-31 23:59:59';
	/** What apps from before plugin 0.1.330 show as the text of a notice that has only a file. It is never stored. */
	public const FILE_ONLY_TEXT  = 'See the attached file.';
	private const RETENTION_DAYS = 30;
	/** Other titles that the alert of a web app adds to the newest. */
	private const MAX_ALERT_TITLES = 3;

	/**
	 * Fixed notice categories.
	 *
	 * @var list<string>
	 */
	public const CATEGORIES = array(
		'general',
		'letters',
		'accounts',
		'schedules',
		'field_service',
	);

	/**
	 * Fixed audience scopes.
	 *
	 * @var list<string>
	 */
	public const AUDIENCE_TYPES = array(
		'all',
		'elders',
		'ministerial_servants',
		'pioneers',
		'group',
	);

	/**
	 * Return the notices showing now, pinned first then newest first.
	 *
	 * @param array{canManage?:bool,isElder?:bool,isMinisterialServant?:bool,isPioneer?:bool,groupId?:int|null}|null $audience_context Optional viewer audience profile.
	 * @return list<array{
	 *   id:string,
	 *   title:string,
	 *   body:string,
	 *   category:string,
	 *   isPinned:bool,
	 *   isStanding:bool,
	 *   audienceType:string,
	 *   audienceGroupId:int|null,
	 *   audienceLabel:string,
	 *   authorUserId:int|null,
	 *   authorParticipantId:string|null,
	 *   authorName:string,
	 *   createdAt:string,
	 *   updatedAt:string,
	 *   revision:string,
	 *   expiresAt:string|null,
	 *   attachments:list<array{id:string,fileName:string,mimeType:string,byteSize:int}>
	 * }>
	 * @throws \RuntimeException When notices cannot be read safely.
	 */
	public static function active( ?array $audience_context = null ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, title, body, category, is_pinned, audience_type, audience_group_id, author_user_id, author_participant_id, author_name, created_at, updated_at, expires_at FROM %i
				 WHERE disabled_at IS NULL AND (expires_at IS NULL OR expires_at > %s)
				 ORDER BY is_pinned DESC, created_at DESC, id DESC LIMIT %d',
				Tables::name( 'announcements' ),
				Input::now(),
				self::MAX_ACTIVE
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Congregation messages could not be read safely.' );
		}

		$filtered = array();
		foreach ( $rows as $row ) {
			if ( null !== $audience_context && ! self::matches_audience( $row, $audience_context ) ) {
				continue;
			}
			$filtered[] = $row;
		}

		$ids         = array_map( static fn( array $row ): string => (string) $row['id'], $filtered );
		$attachments = array();
		if ( array() !== $ids ) {
			try {
				$attachments = Private_Media::list_announcement_attachments( $ids );
			} catch ( \Throwable ) {
				$attachments = array();
			}
		}

		$group_labels = self::group_labels_for_rows( $filtered );

		return array_map(
			static function ( array $row ) use ( $attachments, $group_labels ): array {
				$id                = (string) $row['id'];
				$audience_type     = self::normalize_stored_audience_type( (string) ( $row['audience_type'] ?? 'all' ) );
				$audience_group_id = isset( $row['audience_group_id'] ) && is_numeric( $row['audience_group_id'] ) ? (int) $row['audience_group_id'] : null;
				if ( 'group' !== $audience_type ) {
					$audience_group_id = null;
				}
				$expires_at = isset( $row['expires_at'] ) && is_string( $row['expires_at'] ) && '' !== $row['expires_at']
					? $row['expires_at']
					: null;
				$created_at = (string) $row['created_at'];
				$updated_at = isset( $row['updated_at'] ) && is_string( $row['updated_at'] ) && '' !== $row['updated_at']
					? $row['updated_at']
					: $created_at;

				return array(
					'id'                  => $id,
					'title'               => (string) ( $row['title'] ?? '' ),
					'body'                => (string) $row['body'],
					'category'            => self::normalize_stored_category( (string) ( $row['category'] ?? 'general' ) ),
					'isPinned'            => 1 === (int) ( $row['is_pinned'] ?? 0 ),
					'isStanding'          => null === $expires_at,
					'audienceType'        => $audience_type,
					'audienceGroupId'     => $audience_group_id,
					'audienceLabel'       => self::audience_label( $audience_type, $audience_group_id, $group_labels ),
					'authorUserId'        => null === ( $row['author_user_id'] ?? null ) ? null : (int) $row['author_user_id'],
					'authorParticipantId' => null === ( $row['author_participant_id'] ?? null ) ? null : (string) $row['author_participant_id'],
					'authorName'          => (string) $row['author_name'],
					'createdAt'           => $created_at,
					'updatedAt'           => $updated_at,
					'revision'            => self::revision( $row, array_column( $attachments[ $id ] ?? array(), 'id' ) ),
					'expiresAt'           => $expires_at,
					'attachments'         => $attachments[ $id ] ?? array(),
				);
			},
			$filtered
		);
	}

	/**
	 * What a notice says and who it is for, as one opaque value.
	 *
	 * A change of a notice sends all of its fields, so it has to name the
	 * notice it was made on: otherwise a page opened before a notice was
	 * limited to the elders would show it to everyone again. The pin is not
	 * part of it. The files follow it after dashes: they are changed by
	 * themselves, and count only for a change of who sees the notice.
	 *
	 * @param array<string,mixed> $row   Stored notice.
	 * @param array<int,string>   $files Identifiers of its files.
	 */
	private static function revision( array $row, array $files = array() ): string {
		$parts = array();
		foreach ( array( 'id', 'title', 'body', 'category', 'audience_type', 'audience_group_id', 'expires_at' ) as $column ) {
			$parts[] = (string) ( $row[ $column ] ?? '' );
		}
		return implode( '-', array( substr( hash( 'sha256', implode( "\0", $parts ) ), 0, 32 ), ...array_map( array( self::class, 'file_mark' ), $files ) ) );
	}

	/**
	 * What stands for one file in a revision().
	 *
	 * @param string $file_id File identifier.
	 */
	private static function file_mark( string $file_id ): string {
		return substr( hash( 'sha256', $file_id ), 0, 8 );
	}

	/**
	 * Whether somebody else added a file to a notice after it was opened, so
	 * that who changes its audience cannot know whom that file is for.
	 *
	 * @param string              $id      Notice identifier, locked by the caller.
	 * @param array<string,mixed> $input   Submitted fields, with `revision` as the list gave it.
	 * @param int                 $user_id Who changes the notice.
	 */
	private static function has_unseen_file( string $id, array $input, int $user_id ): bool {
		$unseen = array();
		$seen   = explode( '-', (string) $input['revision'] );
		foreach ( Private_Media::announcement_attachment_ids_by_others( $id, $user_id ) as $file_id ) {
			if ( ! in_array( self::file_mark( $file_id ), $seen, true ) ) {
				$unseen[] = $file_id;
			}
		}
		// A file that cannot be read is in no list and opens for nobody.
		return array() !== $unseen && array() !== array_intersect( $unseen, array_column( Private_Media::list_announcement_attachments( array( $id ) )[ $id ] ?? array(), 'id' ) );
	}

	/**
	 * Whether a change was made on a notice that says something else by now.
	 *
	 * @param array<string,mixed> $row   The notice, locked by the caller.
	 * @param array<string,mixed> $input Submitted fields, with `revision` as the list gave it.
	 * @throws Domain_Error When the revision is missing.
	 */
	private static function is_stale( array $row, array $input ): bool {
		$revision = $input['revision'] ?? null;
		if ( ! is_string( $revision ) || '' === $revision ) {
			throw new Domain_Error( 'Nothing was saved. Reload this page, or update the app, and then try again.', 400, 'revision_required' );
		}
		return ! hash_equals( self::revision( $row ), explode( '-', $revision )[0] );
	}

	/**
	 * The refusal of a change made on a notice that says something else by now.
	 * An elder's change for approval and a file get it too, so its words must
	 * fit somebody who wrote nothing.
	 */
	private static function changed_since(): Domain_Error {
		return new Domain_Error( 'Someone changed this notice after you opened it, so nothing was saved. If you wrote something, copy it first. Then close the notice, open it again, and make your change.', 409, 'stale_row' );
	}

	/** The refusal for a notice that is off the board, or not for the person who asks. */
	private static function not_showing(): Domain_Error {
		return new Domain_Error( 'That notice is no longer showing.', 404, 'not_found' );
	}

	/** The refusal of a change that would leave a notice as it is. */
	private static function nothing_changed(): Domain_Error {
		return new Domain_Error( 'You did not change anything yet.', 400, 'nothing_changed' );
	}

	/**
	 * Whether a change written on an earlier revision of a notice can no longer
	 * be put on it, by the same rules as change_in_transaction().
	 *
	 * @param array<string,mixed> $notice           The notice as active() gives it.
	 * @param string              $base_revision    The revision the change was written on.
	 * @param bool                $changes_audience Whether the change also changes who sees the notice.
	 */
	public static function differs_from( array $notice, string $base_revision, bool $changes_audience ): bool {
		$now  = explode( '-', (string) $notice['revision'] );
		$then = explode( '-', $base_revision );
		return ! hash_equals( $now[0], $then[0] )
			|| ( $changes_audience && array() !== array_diff( array_slice( $now, 1 ), array_slice( $then, 1 ) ) );
	}

	/**
	 * Build an audience eligibility context for a participant and optional admin user.
	 *
	 * @param string|null   $participant_id Linked participant identifier.
	 * @param \WP_User|null $admin_user     Optional authenticated admin WordPress user.
	 * @return array{canManage:bool,isElder:bool,isMinisterialServant:bool,isPioneer:bool,groupId:int|null}
	 */
	public static function audience_context_for_participant( ?string $participant_id, ?\WP_User $admin_user = null ): array {
		global $wpdb;

		$context = array(
			'canManage'            => $admin_user instanceof \WP_User && self::can_open_board( $admin_user ),
			'isElder'              => false,
			'isMinisterialServant' => false,
			'isPioneer'            => false,
			'groupId'              => null,
		);
		$pid     = is_string( $participant_id ) ? trim( $participant_id ) : '';
		if ( '' === $pid || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) ) {
			return $context;
		}
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT group_id, is_elder, is_ministerial_servant, pioneer_status, is_continuous_auxiliary FROM %i WHERE id = %s AND active = 1 AND (leave_date IS NULL OR leave_date >= %s) LIMIT 1',
				Tables::name( 'participants' ),
				$pid,
				Input::today()
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			return $context;
		}
		return array_replace( $context, self::context_from_participant( $row ) );
	}

	/**
	 * The audiences one publisher record belongs to.
	 *
	 * @param array<string,mixed> $row Participant row.
	 * @return array{isElder:bool,isMinisterialServant:bool,isPioneer:bool,groupId:int|null}
	 */
	private static function context_from_participant( array $row ): array {
		$pioneer_status = strtolower( trim( (string) ( $row['pioneer_status'] ?? 'none' ) ) );
		return array(
			'isElder'              => 1 === (int) ( $row['is_elder'] ?? 0 ),
			'isMinisterialServant' => 1 === (int) ( $row['is_ministerial_servant'] ?? 0 ),
			'isPioneer'            => ( '' !== $pioneer_status && 'none' !== $pioneer_status )
				|| 1 === (int) ( $row['is_continuous_auxiliary'] ?? 0 ),
			'groupId'              => isset( $row['group_id'] ) && is_numeric( $row['group_id'] )
				? (int) $row['group_id']
				: null,
		);
	}

	/**
	 * What a web app's alert says of the notices posted in the last day, for
	 * each of some publishers: the title of the newest, and under it the others,
	 * as two that are posted together make one alert.
	 *
	 * Somebody gets no words, and so an alert that only says there is a new
	 * notice, when the newest has no title or is for the elders, which a phone
	 * that others can see must not name.
	 *
	 * @param array $participant_ids Publishers.
	 * @phpstan-param list<string> $participant_ids
	 * @return array<string,array{title:string,body?:string}> Words by publisher.
	 */
	public static function alert_words( array $participant_ids ): array {
		global $wpdb;
		$participant_ids = array_values( array_unique( array_filter( $participant_ids, static fn ( string $id ): bool => '' !== $id ) ) );
		if ( array() === $participant_ids ) {
			return array();
		}
		try {
			$now = Input::now();
			Db::clear_error();
			$notices = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT title, audience_type, audience_group_id, author_participant_id FROM %i
					 WHERE disabled_at IS NULL AND (expires_at IS NULL OR expires_at > %s) AND created_at >= %s
					 ORDER BY created_at DESC, id DESC LIMIT %d',
					Tables::name( 'announcements' ),
					$now,
					gmdate( 'Y-m-d H:i:s', (int) strtotime( $now . ' UTC' ) - DAY_IN_SECONDS ),
					self::MAX_ACTIVE
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $notices ) || array() === $notices ) {
				return array();
			}
			$people = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s per person.
				$wpdb->prepare(
					'SELECT id, group_id, is_elder, is_ministerial_servant, pioneer_status, is_continuous_auxiliary FROM %i
					 WHERE active = 1 AND (leave_date IS NULL OR leave_date >= %s) AND id IN (' . implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
					Tables::name( 'participants' ),
					Input::today(),
					...$participant_ids
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $people ) ) {
				return array();
			}
			$words = array();
			foreach ( $people as $person ) {
				$context = self::context_from_participant( $person );
				$titles  = array();
				foreach ( $notices as $notice ) {
					// Nobody is told of a notice of their own.
					if ( (string) ( $notice['author_participant_id'] ?? '' ) === (string) $person['id'] || ! self::matches_audience( $notice, $context ) ) {
						continue;
					}
					$elders   = 'elders' === self::normalize_stored_audience_type( (string) ( $notice['audience_type'] ?? 'all' ) );
					$titles[] = $elders ? '' : mb_substr( self::plain_text( (string) ( $notice['title'] ?? '' ), false ), 0, self::MAX_TITLE_CHARS, 'UTF-8' );
				}
				$newest = (string) array_shift( $titles );
				if ( '' === $newest ) {
					continue;
				}
				$words[ (string) $person['id'] ] = array( 'title' => $newest );
				$others                          = array_slice( array_values( array_filter( $titles ) ), 0, self::MAX_ALERT_TITLES );
				if ( array() !== $others ) {
					$more                                    = count( $titles ) - count( $others );
					$words[ (string) $person['id'] ]['body'] = "New notice on the notice board. Open the app to read it.\nAlso in the last day: " . implode( ', ', $others ) . ( $more > 0 ? sprintf( ' and %d more', $more ) : '' ) . '.';
				}
			}
			return $words;
		} catch ( \Throwable ) {
			return array();
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * Whether a viewer with the given audience context may access an active notice.
	 *
	 * @param string                                                                                            $announcement_id Notice identifier.
	 * @param array{canManage?:bool,isElder?:bool,isMinisterialServant?:bool,isPioneer?:bool,groupId?:int|null} $audience_context Viewer audience profile.
	 */
	public static function can_access_notice( string $announcement_id, array $audience_context ): bool {
		global $wpdb;
		try {
			$id = Input::id( $announcement_id, 'id' );
		} catch ( Domain_Error ) {
			return false;
		}
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, audience_type, audience_group_id FROM %i WHERE id = %s AND disabled_at IS NULL AND (expires_at IS NULL OR expires_at > %s) LIMIT 1',
				Tables::name( 'announcements' ),
				$id,
				Input::now()
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			return false;
		}
		return self::matches_audience( $row, $audience_context );
	}

	/**
	 * An opaque value that changes whenever anything on the board changes, or
	 * who sees it does. It is the same for every phone, whatever its audience.
	 *
	 * Phones read it without signing in and compare it with the one that came
	 * with their last list, so both must be this value: a value for the
	 * reader's own notices would never equal the unsigned one, and every phone
	 * with an elders notice would sign in again on each check. It is keyed: it
	 * reveals only that something changed, never what or for whom.
	 *
	 * @throws \RuntimeException When the board cannot be read.
	 */
	public static function version(): string {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, is_pinned, audience_type, audience_group_id, created_at, updated_at FROM %i WHERE disabled_at IS NULL AND (expires_at IS NULL OR expires_at > %s) ORDER BY is_pinned DESC, created_at DESC, id DESC LIMIT %d',
				Tables::name( 'announcements' ),
				Input::now(),
				self::MAX_ACTIVE
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Congregation messages could not be read safely.' );
		}
		$parts = array();
		$ids   = array();
		$types = array();
		foreach ( $rows as $row ) {
			$type    = self::normalize_stored_audience_type( (string) ( $row['audience_type'] ?? 'all' ) );
			$ids[]   = (string) $row['id'];
			$types[] = $type;
			$parts[] = implode(
				'|',
				array(
					(string) $row['id'],
					(string) ( $row['updated_at'] ?? $row['created_at'] ),
					1 === (int) ( $row['is_pinned'] ?? 0 ) ? '1' : '0',
					$type,
					(string) ( $row['audience_group_id'] ?? '' ),
				)
			);
		}
		sort( $parts, SORT_STRING );
		$files = Private_Media::announcement_attachment_ids( $ids );
		// Whoever becomes an elder may send notices for approval, which the list says too. The "2" gives every
		// phone one new value with the update that brought that.
		$types[] = 'elders';
		return substr( Crypto::token_hash( 'messages2:' . implode( ',', $parts ) . ';' . implode( ',', $files ) . ';' . self::audience_fingerprint( $types ), 'announcements.version' ), 0, 32 );
	}

	/**
	 * Who is in these audiences, so that a phone reads its list again when
	 * somebody becomes an elder, stops being one or changes group.
	 *
	 * @param array<int,string> $types Audience types.
	 * @throws \RuntimeException When the publishers cannot be read.
	 */
	private static function audience_fingerprint( array $types ): string {
		global $wpdb;
		$types = array_values( array_diff( array_unique( $types ), array( 'all' ) ) );
		if ( array() === $types ) {
			return '';
		}
		Db::clear_error();
		$people = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, group_id, is_elder, is_ministerial_servant, pioneer_status, is_continuous_auxiliary FROM %i WHERE active = 1 AND (leave_date IS NULL OR leave_date >= %s) ORDER BY id',
				Tables::name( 'participants' ),
				Input::today()
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $people ) ) {
			throw new \RuntimeException( 'Congregation messages could not be read safely.' );
		}
		$parts = array();
		foreach ( $people as $person ) {
			$context = self::context_from_participant( $person );
			$member  = array();
			foreach ( $types as $type ) {
				$value = match ( $type ) {
					'elders'               => $context['isElder'],
					'ministerial_servants' => $context['isMinisterialServant'],
					'pioneers'             => $context['isPioneer'],
					default                => $context['groupId'],
				};
				if ( false !== $value && null !== $value ) {
					$member[] = $type . '=' . (string) (int) $value;
				}
			}
			if ( array() !== $member ) {
				sort( $member, SORT_STRING );
				$parts[] = (string) $person['id'] . ':' . implode( '+', $member );
			}
		}
		return hash( 'sha256', implode( ',', $parts ) );
	}

	/**
	 * Send one notice, with its files, to the selected audience. When a file is
	 * refused nothing is posted and nobody is told, so the sender can try again.
	 *
	 * @param \WP_User            $author  Signed-in sender.
	 * @param mixed               $body    Untrusted notice body text.
	 * @param array<string,mixed> $options Optional structured notice fields (title, category, isPinned, expiryDays, isStanding, audienceType, audienceGroupId, attachments, requireTitle).
	 * @return string New notice identifier.
	 * @throws Domain_Error When the sender may not send or any field is invalid.
	 */
	public static function send( \WP_User $author, mixed $body, array $options = array() ): string {
		self::require_sender( $author );

		$files                                 = self::parse_attachments( $options['attachments'] ?? array() );
		$text                                  = self::validate_body( $body, array() !== $files );
		$require_title                         = ! empty( $options['requireTitle'] );
		$title                                 = self::validate_title( $options['title'] ?? '', $require_title );
		$category                              = self::validate_category( $options['category'] ?? 'general' );
		$is_pinned                             = self::validate_bool( $options['isPinned'] ?? false, 'isPinned' );
		$is_standing                           = self::validate_bool( $options['isStanding'] ?? false, 'isStanding' );
		$expiry_days                           = self::validate_expiry_days( $options['expiryDays'] ?? self::LIFETIME_DAYS, $is_standing );
		[ $audience_type, $audience_group_id ] = self::validate_audience(
			$options['audienceType'] ?? 'all',
			$options['audienceGroupId'] ?? null
		);

		$id     = Input::uuid();
		$writer = self::author( $author );
		$notice = array(
			'title'             => $title,
			'body'              => $text,
			'category'          => $category,
			'is_pinned'         => $is_pinned ? 1 : 0,
			'audience_type'     => $audience_type,
			'audience_group_id' => $audience_group_id,
		) + self::author_columns( $writer );
		self::with_files(
			array() !== $files,
			static function () use ( $id, $files, $notice, $is_standing, $expiry_days, $author, $audience_group_id ): void {
				self::insert_in_transaction( $id, $notice, $is_standing ? null : $expiry_days );
				if ( 1 === $notice['is_pinned'] ) {
					self::unpin_others( $id );
				}
				foreach ( $files as $file ) {
					Private_Media::store_announcement_attachment_in_transaction( $id, (int) $author->ID, $file['fileName'], $file['mimeType'], $file['bytes'] );
				}
				Security::require_audit( 'announcement.send', 'announcement', $id, $audience_group_id );
			}
		);
		// The notices go out after the answer or from WP-Cron, so sending a notice never waits for the push services.
		\CLM\OverseerSuite\Web_Push::queue_new_message( (int) $author->ID, $audience_type, $audience_group_id, $writer['participantId'] );
		return $id;
	}

	/**
	 * Put a new notice on the board, inside the caller's transaction.
	 *
	 * @param string                        $id     New notice identifier.
	 * @param array<string,int|string|null> $notice Its validated columns, with its author's.
	 * @param int|null                      $days   How many days it shows, or null until it is turned off.
	 * @throws Domain_Error When the board is full.
	 * @throws \RuntimeException When the board cannot be read.
	 */
	private static function insert_in_transaction( string $id, array $notice, ?int $days ): void {
		global $wpdb;
		$table = Tables::name( 'announcements' );
		$now   = Input::now();
		Db::clear_error();
		$showing = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE disabled_at IS NULL AND (expires_at IS NULL OR expires_at > %s) FOR UPDATE',
				$table,
				$now
			)
		);
		if ( Db::has_error() || ! is_numeric( $showing ) ) {
			throw new \RuntimeException( 'Congregation messages could not be read safely.' );
		}
		if ( (int) $showing >= self::MAX_ACTIVE ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'Up to %d notices can show at once. Turn one off first.', self::MAX_ACTIVE ), 409, 'too_many_messages' );
		}
		Db::assert_write(
			$wpdb->insert(
				$table,
				array( 'id' => $id ) + $notice + array(
					'created_at'  => $now,
					'updated_at'  => $now,
					'expires_at'  => null === $days ? null : gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) + $days * DAY_IN_SECONDS ),
					'disabled_at' => null,
					'disabled_by' => null,
				)
			),
			'The message could not be sent.'
		);
	}

	/**
	 * Post what an elder sent, with its files, inside the transaction that
	 * approves it. Its days count from now, and it is pinned only by whoever
	 * approves, afterwards.
	 *
	 * @param array<string,mixed> $proposal Stored row of Notice_Proposals.
	 * @return string New notice identifier.
	 * @throws Domain_Error When the board is full, or its group was closed meanwhile.
	 */
	public static function post_approved( array $proposal ): string {
		[ $audience_type, $audience_group_id ] = self::validate_audience(
			$proposal['audience_type'],
			null === $proposal['audience_group_id'] ? null : (int) $proposal['audience_group_id']
		);
		$id                                    = Input::uuid();
		self::insert_in_transaction(
			$id,
			array(
				'title'             => (string) $proposal['title'],
				'body'              => (string) $proposal['body'],
				'category'          => (string) $proposal['category'],
				'is_pinned'         => 0,
				'audience_type'     => $audience_type,
				'audience_group_id' => $audience_group_id,
			) + self::author_columns( Notice_Proposals::author_of( $proposal ) ),
			1 === (int) $proposal['is_standing'] ? null : (int) $proposal['expiry_days']
		);
		Private_Media::move_proposal_files_in_transaction( (string) $proposal['id'], $id );
		return $id;
	}

	/**
	 * What an elder may send for approval as a new notice.
	 *
	 * @param array<string,mixed> $input Submitted fields.
	 * @return array{title:string,body:string,category:string,audience_type:string,audience_group_id:int|null,is_standing:int,expiry_days:int|null}
	 */
	public static function proposed_notice( array $input ): array {
		return self::proposal_columns( $input, false );
	}

	/**
	 * What an elder may send for approval as a change to a notice, inside the
	 * caller's transaction. It is held to the rules of a change made at once.
	 *
	 * @param string                                                                                            $id               Notice identifier.
	 * @param array<string,mixed>                                                                               $input            Submitted fields, with `revision` as the list gave it.
	 * @param array{canManage?:bool,isElder?:bool,isMinisterialServant?:bool,isPioneer?:bool,groupId?:int|null} $audience_context The writer's audiences: a notice they cannot read is not there for them.
	 * @return array{title:string,body:string,category:string,audience_type:string,audience_group_id:int|null,is_standing:int,expiry_days:int|null}
	 * @throws Domain_Error When the notice is not showing, says something else by now, or would say the same.
	 */
	public static function proposed_change( string $id, array $input, array $audience_context ): array {
		$now     = Input::now();
		$current = self::lock_showing( $id, $now );
		if ( ! self::matches_audience( $current, $audience_context ) ) {
			throw self::not_showing();
		}
		if ( self::is_stale( $current, $input ) ) {
			throw self::changed_since();
		}
		$columns = self::proposal_columns( $input, true, is_numeric( $current['audience_group_id'] ?? null ) ? (int) $current['audience_group_id'] : null );
		$changes = self::submitted_changes( $current, $input, $now );
		if ( self::says_already( $current, $changes ) ) {
			throw self::nothing_changed();
		}
		if ( ! self::says_already( $current, self::audience_of( $changes ) ) && self::has_unseen_file( $id, $input, 0 ) ) {
			throw self::changed_since();
		}
		// Whether there is no text depends on the notice's files.
		return array( 'body' => (string) $changes['body'] ) + $columns;
	}

	/**
	 * The columns of what is sent for approval, validated. Every field has to be
	 * there: a missing audience must not come to mean everyone.
	 *
	 * @param array<string,mixed> $input         Submitted fields.
	 * @param bool                $change        Whether it changes a notice, which may keep its end date.
	 * @param int|null            $current_group Group the notice already has, which may have been closed since.
	 * @return array{title:string,body:string,category:string,audience_type:string,audience_group_id:int|null,is_standing:int,expiry_days:int|null}
	 * @throws Domain_Error When a field is missing or not valid.
	 */
	public static function proposal_columns( array $input, bool $change, ?int $current_group = null ): array {
		if ( array() !== array_diff( array( 'title', 'body', 'category', 'audienceType', 'isStanding' ), array_keys( $input ) ) ) {
			throw new Domain_Error( 'The notice is not complete. Update the app, or reload this page, and then try again.', 400, 'invalid_payload' );
		}
		[ $audience_type, $audience_group_id ] = self::validate_audience( $input['audienceType'], $input['audienceGroupId'] ?? null, $current_group );
		$is_standing                           = self::validate_bool( $input['isStanding'], 'isStanding' );
		$days                                  = $input['expiryDays'] ?? null;
		return array(
			'title'             => self::validate_title( $input['title'], true ),
			// Whether a changed notice has a file is for submitted_changes().
			'body'              => self::validate_body( $input['body'], $change || array() !== ( $input['attachments'] ?? array() ) ),
			'category'          => self::validate_category( $input['category'] ),
			'audience_type'     => $audience_type,
			'audience_group_id' => $audience_group_id,
			'is_standing'       => $is_standing ? 1 : 0,
			'expiry_days'       => $is_standing || ( $change && null === $days ) ? null : self::validate_expiry_days( $days, false ),
		);
	}

	/**
	 * Run a notice's database work, and its files with it: the storage lock is
	 * held around the transaction, and the files are kept or removed as it
	 * commits or rolls back. Notice_Proposals does the same with it.
	 *
	 * @param bool     $files Whether the work stores or removes files.
	 * @param callable $work  Transaction body.
	 * @throws Domain_Error When a file is refused.
	 * @throws Transaction_State_Uncertain When nobody can tell whether it was saved.
	 * @throws \Throwable When the work fails for another reason.
	 */
	public static function with_files( bool $files, callable $work ): void {
		if ( ! $files ) {
			Db::transaction( $work );
			return;
		}
		try {
			Private_Media::with_site_storage_lock(
				static function () use ( $work ): void {
					try {
						Db::transaction( $work );
					} catch ( Transaction_State_Uncertain $error ) {
						Private_Media::leave_filesystem_changes();
						throw $error;
					} catch ( \Throwable $error ) {
						Private_Media::rollback_filesystem_changes();
						throw $error;
					}
					Private_Media::commit_filesystem_changes();
				}
			);
		} catch ( Domain_Error | Transaction_State_Uncertain $error ) {
			throw $error;
		} catch ( \RuntimeException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain_Error is serialized as JSON.
			throw self::attachment_error( $error );
		}
	}

	/**
	 * Update an active notice's metadata or text.
	 *
	 * The end date stays as it is unless expiryDays is sent: correcting a word
	 * must not keep a notice up for another month. `revision` is the one the
	 * list gave for the notice that was changed; see is_stale().
	 *
	 * @param \WP_User            $user  Signed-in account editing the notice.
	 * @param string              $id    Notice identifier.
	 * @param array<string,mixed> $input Fields to update.
	 * @throws Domain_Error When unauthorized, not found, or invalid input.
	 */
	public static function update( \WP_User $user, string $id, array $input ): void {
		self::require_sender( $user );
		$id = Input::id( $id, 'id' );
		Db::transaction( static fn () => self::change_in_transaction( $id, $input, (int) $user->ID ) );
	}

	/**
	 * Make a change to a notice that is showing, inside the caller's
	 * transaction: at once, or when an elder's change is approved.
	 *
	 * @param string              $id      Notice identifier.
	 * @param array<string,mixed> $input   Fields to update, with the `revision` they were written on.
	 * @param int                 $user_id Whose files on the notice need no second look, or 0 for nobody's.
	 * @throws Domain_Error When the notice is not showing, says something else by now, or a field is not valid.
	 */
	public static function change_in_transaction( string $id, array $input, int $user_id ): void {
		global $wpdb;
		$now = Input::now();
		if ( ! empty( $input['isPinned'] ) ) {
			self::lock_pinned( $now );
		}
		$current = self::lock_showing( $id, $now );
		$stale   = self::is_stale( $current, $input );

		try {
			$submitted = self::submitted_changes( $current, $input, $now );
		} catch ( Domain_Error $error ) {
			throw $stale ? self::changed_since() : $error;
		}
		if ( $stale ) {
			if ( ! self::says_already( $current, $submitted ) ) {
				throw self::changed_since();
			}
			// Sent again because the answer to the first try was lost: it is
			// saved already, and at most the pin is left to set.
			$submitted = array_intersect_key( $submitted, array( 'is_pinned' => true ) );
			if ( array() === $submitted ) {
				return;
			}
		}
		if ( ! self::says_already( $current, self::audience_of( $submitted ) ) && self::has_unseen_file( $id, $input, $user_id ) ) {
			throw self::changed_since();
		}
		$group = array_key_exists( 'audience_group_id', $submitted ) ? $submitted['audience_group_id'] : ( $current['audience_group_id'] ?? null );
		Db::assert_write(
			$wpdb->update( Tables::name( 'announcements' ), array( 'updated_at' => $now ) + $submitted, array( 'id' => $id ) ),
			'The notice could not be updated.'
		);
		if ( 1 === ( $submitted['is_pinned'] ?? 0 ) ) {
			self::unpin_others( $id );
		}
		Security::require_audit( 'announcement.update', 'announcement', $id, is_numeric( $group ) ? (int) $group : null );
	}

	/**
	 * The part of a change that says who sees the notice.
	 *
	 * @param array<string,int|string|null> $changes Columns of the change.
	 * @return array<string,int|string|null>
	 */
	private static function audience_of( array $changes ): array {
		return array_intersect_key( $changes, array_flip( array( 'audience_type', 'audience_group_id' ) ) );
	}

	/**
	 * The columns a change sets, validated.
	 *
	 * @param array<string,mixed> $current The notice, locked by the caller.
	 * @param array<string,mixed> $input   Submitted fields.
	 * @param string              $now     UTC timestamp.
	 * @return array<string,int|string|null>
	 * @throws Domain_Error When a field is not valid.
	 */
	private static function submitted_changes( array $current, array $input, string $now ): array {
		$updates = array();

		if ( array_key_exists( 'title', $input ) ) {
			$updates['title'] = self::validate_title( $input['title'], true );
		}
		if ( array_key_exists( 'body', $input ) ) {
			$has_file        = array() !== Private_Media::announcement_attachment_ids( array( (string) $current['id'] ) );
			$updates['body'] = self::validate_body( $input['body'], $has_file );
		}
		if ( array_key_exists( 'category', $input ) ) {
			$updates['category'] = self::validate_category( $input['category'] );
		}
		if ( array_key_exists( 'isPinned', $input ) ) {
			$updates['is_pinned'] = self::validate_bool( $input['isPinned'], 'isPinned' ) ? 1 : 0;
		}
		if ( array_key_exists( 'isStanding', $input ) || array_key_exists( 'expiryDays', $input ) ) {
			$is_standing = array_key_exists( 'isStanding', $input )
				? self::validate_bool( $input['isStanding'], 'isStanding' )
				: null === ( $current['expires_at'] ?? null );
			if ( $is_standing ) {
				$updates['expires_at'] = null;
			} elseif ( isset( $input['expiryDays'] ) ) {
				$expiry_days           = self::validate_expiry_days( $input['expiryDays'], false );
				$updates['expires_at'] = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) + $expiry_days * DAY_IN_SECONDS );
			} elseif ( null === ( $current['expires_at'] ?? null ) ) {
				throw new Domain_Error( 'Choose how many days the notice stays up.', 400, 'expiry_invalid' );
			}
		}
		$current_group = isset( $current['audience_group_id'] ) && is_numeric( $current['audience_group_id'] )
			? (int) $current['audience_group_id']
			: null;
		if ( array_key_exists( 'audienceType', $input ) || array_key_exists( 'audienceGroupId', $input ) ) {
			$raw_type                              = $input['audienceType'] ?? ( $current['audience_type'] ?? 'all' );
			$raw_group                             = array_key_exists( 'audienceGroupId', $input )
				? $input['audienceGroupId']
				: ( 'group' === $raw_type ? $current_group : null );
			[ $audience_type, $audience_group_id ] = self::validate_audience( $raw_type, $raw_group, $current_group );
			$updates['audience_type']              = $audience_type;
			$updates['audience_group_id']          = $audience_group_id;
		}
		return $updates;
	}

	/**
	 * Whether a notice already says what a change would make it say. An end
	 * date counts from the moment of the save, so a second try is a little later.
	 *
	 * @param array<string,mixed>           $row     The notice.
	 * @param array<string,int|string|null> $changes Columns of the change.
	 */
	private static function says_already( array $row, array $changes ): bool {
		foreach ( array_diff_key( $changes, array( 'is_pinned' => true ) ) as $column => $value ) {
			$stored = $row[ $column ] ?? null;
			if ( 'expires_at' === $column && null !== $stored && null !== $value ) {
				$later = strtotime( $value . ' UTC' ) - strtotime( $stored . ' UTC' );
				if ( $later < 0 || $later > DAY_IN_SECONDS ) {
					return false;
				}
			} elseif ( (string) $stored !== (string) $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Take the pin off the other notices, inside the transaction that pins this
	 * one: one notice is pinned at a time, and the apps show it open at the top
	 * of the Overview. The others stay on the board.
	 *
	 * @param string $id Notice that is pinned.
	 */
	private static function unpin_others( string $id ): void {
		foreach ( self::keep_pin( $id ) as $other ) {
			Security::require_audit( 'announcement.unpin', 'announcement', $other, null );
		}
	}

	/**
	 * Schema 1.0.89: of several pinned notices the newest stays pinned. For the
	 * installer, in its transaction and with nobody signed in.
	 */
	public static function keep_newest_pin(): void {
		self::keep_pin( null );
	}

	/**
	 * Leave one notice pinned of those that are showing.
	 *
	 * @param string|null $id Notice whose pin stays, or null for the newest pinned one.
	 * @return list<string> The notices that lost their pin.
	 * @throws \RuntimeException When the board cannot be read or saved safely.
	 */
	private static function keep_pin( ?string $id ): array {
		global $wpdb;
		$now    = Input::now();
		$pinned = self::lock_pinned( $now );
		$others = array_values( array_diff( $pinned, array( $id ?? $pinned[0] ?? '' ) ) );
		foreach ( $others as $other ) {
			Db::assert_write(
				$wpdb->update(
					Tables::name( 'announcements' ),
					array(
						'is_pinned'  => 0,
						'updated_at' => $now,
					),
					array( 'id' => $other )
				),
				'The notice pin state could not be updated.'
			);
		}
		return $others;
	}

	/**
	 * Lock all notices that are showing, before any one of them, so that two
	 * people who pin at the same moment come one after the other.
	 *
	 * @param string $now Current UTC time.
	 * @return list<string> The pinned ones, the newest first.
	 * @throws \RuntimeException When the board cannot be read safely.
	 */
	private static function lock_pinned( string $now ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, is_pinned FROM %i WHERE disabled_at IS NULL AND (expires_at IS NULL OR expires_at > %s) ORDER BY created_at DESC, id DESC FOR UPDATE',
				Tables::name( 'announcements' ),
				$now
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Congregation messages could not be read safely.' );
		}
		return array_values( array_map( 'strval', array_column( array_filter( $rows, static fn( array $row ): bool => 1 === (int) $row['is_pinned'] ), 'id' ) ) );
	}

	/**
	 * Pin or unpin an active notice. Pinning it takes the pin off the other one.
	 *
	 * @param \WP_User $user   Signed-in account changing the pin state.
	 * @param string   $id     Notice identifier.
	 * @param bool     $pinned Whether the notice should be pinned.
	 * @throws Domain_Error When unauthorized or the notice is not showing.
	 */
	public static function set_pinned( \WP_User $user, string $id, bool $pinned ): void {
		global $wpdb;
		self::require_sender( $user );
		$id    = Input::id( $id, 'id' );
		$table = Tables::name( 'announcements' );

		Db::transaction(
			static function () use ( $wpdb, $table, $id, $pinned ): void {
				$now = Input::now();
				if ( $pinned ) {
					self::unpin_others( $id );
				}
				Db::clear_error();
				$current = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE id = %s AND disabled_at IS NULL AND (expires_at IS NULL OR expires_at > %s) FOR UPDATE',
						$table,
						$id,
						$now
					)
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'Congregation messages could not be read safely.' );
				}
				if ( ! is_string( $current ) ) {
					throw self::not_showing();
				}
				Db::assert_write(
					$wpdb->update(
						$table,
						array(
							'is_pinned'  => $pinned ? 1 : 0,
							'updated_at' => $now,
						),
						array( 'id' => $id )
					),
					'The notice pin state could not be updated.'
				);
				Security::require_audit( $pinned ? 'announcement.pin' : 'announcement.unpin', 'announcement', $id, null );
			}
		);
	}

	/**
	 * Stop one notice from showing.
	 *
	 * @param \WP_User $user Signed-in account turning it off.
	 * @param string   $id   Notice identifier.
	 * @throws Domain_Error When the account may not, or the notice is not showing.
	 */
	public static function turn_off( \WP_User $user, string $id ): void {
		global $wpdb;
		self::require_sender( $user );
		$id    = Input::id( $id, 'id' );
		$table = Tables::name( 'announcements' );
		Db::transaction(
			static function () use ( $wpdb, $table, $id, $user ): void {
				$now = Input::now();
				Db::clear_error();
				$current = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE id = %s AND disabled_at IS NULL AND (expires_at IS NULL OR expires_at > %s) FOR UPDATE',
						$table,
						$id,
						$now
					)
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'Congregation messages could not be read safely.' );
				}
				if ( ! is_string( $current ) ) {
					throw self::not_showing();
				}
				Db::assert_write(
					$wpdb->update(
						$table,
						array(
							'disabled_at' => $now,
							'disabled_by' => (int) $user->ID,
							'updated_at'  => $now,
						),
						array( 'id' => $id )
					),
					'The message could not be turned off.'
				);
				Security::require_audit( 'announcement.turn_off', 'announcement', $id, null );
			}
		);
	}

	/**
	 * Add one file to a notice that is showing.
	 *
	 * It names the notice's revision as a change does: a file for the elders
	 * must not go on a notice that is for everyone by now.
	 *
	 * @param \WP_User            $user  Signed-in account adding the file.
	 * @param string              $id    Notice identifier.
	 * @param array<string,mixed> $input Payload { fileName, mimeType, contentBase64, revision }.
	 * @throws Domain_Error When unauthorized, the notice is not showing or the file is refused.
	 */
	public static function add_attachment( \WP_User $user, string $id, array $input ): void {
		self::require_sender( $user );
		$id       = Input::id( $id, 'id' );
		$revision = array_intersect_key( $input, array( 'revision' => true ) );
		$file     = self::parse_attachment( array_diff_key( $input, $revision ) );
		self::with_files(
			true,
			static function () use ( $user, $id, $file, $revision ): void {
				if ( self::is_stale( self::touch_showing( $id ), $revision ) ) {
					throw self::changed_since();
				}
				Private_Media::store_announcement_attachment_in_transaction( $id, (int) $user->ID, $file['fileName'], $file['mimeType'], $file['bytes'] );
				Security::require_audit( 'announcement.attachment_add', 'announcement', $id, null );
			}
		);
	}

	/**
	 * Remove one file from a notice that is showing. A notice without text keeps its last one.
	 *
	 * @param \WP_User $user     Signed-in account removing the file.
	 * @param string   $id       Notice identifier.
	 * @param string   $media_id Attachment identifier.
	 * @throws Domain_Error When unauthorized, the notice is not showing or the file is gone.
	 */
	public static function remove_attachment( \WP_User $user, string $id, string $media_id ): void {
		self::require_sender( $user );
		$id    = Input::id( $id, 'id' );
		$media = Input::id( $media_id, 'mediaId' );
		self::with_files(
			true,
			static function () use ( $id, $media ): void {
				$notice = self::touch_showing( $id );
				if ( '' === (string) $notice['body'] && array( $media ) === Private_Media::announcement_attachment_ids( array( $id ) ) ) {
					throw new Domain_Error( 'This notice has no text, so it needs a file. Add the new file first, or write a text.', 409, 'file_required' );
				}
				Private_Media::tombstone_announcement_attachment_in_transaction( $id, $media );
				Security::require_audit( 'announcement.attachment_remove', 'announcement', $id, null );
			}
		);
	}

	/**
	 * Lock a notice that is showing, inside the caller's transaction.
	 *
	 * @param string $id  Notice identifier.
	 * @param string $now Database time.
	 * @return array<string,mixed> The notice as it is stored.
	 * @throws Domain_Error When the notice is not showing.
	 * @throws \RuntimeException When it cannot be read.
	 */
	private static function lock_showing( string $id, string $now ): array {
		global $wpdb;
		Db::clear_error();
		$current = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, title, body, category, is_pinned, audience_type, audience_group_id, created_at, expires_at FROM %i WHERE id = %s AND disabled_at IS NULL AND (expires_at IS NULL OR expires_at > %s) FOR UPDATE',
				Tables::name( 'announcements' ),
				$id,
				$now
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Congregation messages could not be read safely.' );
		}
		if ( ! is_array( $current ) ) {
			throw self::not_showing();
		}
		return $current;
	}

	/**
	 * Lock a notice that is showing and mark it changed, inside the caller's transaction.
	 *
	 * @param string $id Notice identifier.
	 * @return array<string,mixed> The notice as it was stored.
	 * @throws Domain_Error When the notice is not showing.
	 * @throws \RuntimeException When it cannot be read.
	 */
	private static function touch_showing( string $id ): array {
		global $wpdb;
		$now     = Input::now();
		$current = self::lock_showing( $id, $now );
		Db::assert_write( $wpdb->update( Tables::name( 'announcements' ), array( 'updated_at' => $now ), array( 'id' => $id ) ), 'The notice could not be updated.' );
		return $current;
	}

	/**
	 * The active field service groups a notice can be addressed to.
	 *
	 * @return list<array{id:int,label:string}>
	 * @throws \RuntimeException When the groups cannot be read: an empty list would look like a congregation without groups.
	 */
	public static function audience_groups(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, label FROM %i WHERE active = 1 ORDER BY display_order ASC, id ASC', Tables::name( 'groups' ) ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The field service groups could not be read safely.' );
		}
		return array_map(
			static fn( array $row ): array => array(
				'id'    => (int) $row['id'],
				'label' => self::plain_text( (string) $row['label'], false ),
			),
			array_values( $rows )
		);
	}

	/**
	 * Address the notices of a group that is being combined to the group its
	 * people move to, inside the caller's transaction.
	 *
	 * @param int    $source_id Group being combined.
	 * @param int    $target_id Group that receives its people.
	 * @param string $now       Database time.
	 */
	public static function move_group_audience( int $source_id, int $target_id, string $now ): int {
		global $wpdb;
		$moved = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET audience_group_id = %d, updated_at = %s WHERE audience_type = 'group' AND audience_group_id = %d",
				Tables::name( 'announcements' ),
				$target_id,
				$now,
				$source_id
			)
		);
		Db::assert_write( $moved, 'Notices could not be moved for the group combination.' );
		return (int) $moved;
	}

	/**
	 * Take a deleted publisher off the notices they wrote, inside the caller's
	 * transaction. The notices stay up, with the name they were posted under.
	 *
	 * @param string $participant_id Publisher identifier.
	 */
	public static function release_author( string $participant_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->update( Tables::name( 'announcements' ), array( 'author_participant_id' => null ), array( 'author_participant_id' => $participant_id ) ),
			'Notices could not be released from the publisher.'
		);
	}

	/**
	 * Whether this account runs the board: it posts, changes, pins and turns off
	 * notices, and approves what the other elders send.
	 *
	 * @param \WP_User $user WordPress account to check.
	 */
	public static function can_send( \WP_User $user ): bool {
		return $user->ID > 0 && null !== Capabilities::exact_notice_board_role( $user );
	}

	/**
	 * Whether this account opens the Notice Board page and sees every notice,
	 * whomever it is for: those who run the board, and the Service Overseer.
	 *
	 * @param \WP_User $user WordPress account to check.
	 */
	public static function can_open_board( \WP_User $user ): bool {
		return $user->ID > 0 && null !== Capabilities::exact_messaging_role( $user );
	}

	/**
	 * Runtime permission callback for the WordPress admin Notice Board screen and REST routes.
	 *
	 * @return true|\WP_Error
	 */
	public static function screen_permission(): true|\WP_Error {
		// A role outlives its last group assignment: without one the console is closed, this screen too.
		$permission = \CLM\OverseerSuite\Access::permission( Capabilities::ACCESS_CONSOLE );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		if ( self::can_open_board( wp_get_current_user() ) ) {
			return true;
		}
		return new \WP_Error(
			'clm_forbidden',
			__( 'Only the Coordinator, Secretary or Service Overseer can open the Notice Board here.', 'clm-overseer-suite' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Return the WordPress Admin Notice Board console payload. `canPost` says
	 * whether this account changes the board at once; `proposals` holds what
	 * waits for approval and what this account may do with it.
	 *
	 * @return array<string,mixed>
	 * @throws Domain_Error When the account may not open the board.
	 */
	public static function console(): array {
		$user = wp_get_current_user();
		if ( ! self::can_open_board( $user ) ) {
			throw new Domain_Error( 'Only the Coordinator, Secretary or Service Overseer can open the Notice Board here.', 403, 'forbidden' );
		}
		$can_post = self::can_send( $user );

		$notices      = self::active();
		$media_config = Private_Media::announcement_configuration();

		$notices_with_contracts = array_map(
			static function ( array $notice ): array {
				$notice = self::with_downloads( $notice, 'clm_announcement_attachment_download' );
				unset( $notice['authorParticipantId'] );
				return $notice;
			},
			$notices
		);

		$proposals = Notice_Proposals::answer( array( 'canManage' => true ), self::author( $user ), ! $can_post, $can_post );
		foreach ( array( 'waiting', 'answered' ) as $list ) {
			$proposals[ $list ] = array_map(
				static fn ( array $sent ): array => isset( $sent['attachments'] ) ? self::with_downloads( $sent, 'clm_notice_proposal_attachment_download' ) : $sent,
				$proposals[ $list ]
			);
		}

		return array(
			'canPost'                 => $can_post,
			'proposals'               => $proposals,
			'notices'                 => $notices_with_contracts,
			'groups'                  => self::audience_groups(),
			'categories'              => self::CATEGORIES,
			'audienceTypes'           => self::AUDIENCE_TYPES,
			'attachmentsEnabled'      => $media_config['enabled'],
			'attachmentsSetupMessage' => $media_config['message'],
			'attachmentMaxBytes'      => $media_config['maxBytes'],
			'attachmentMaxTotalBytes' => $media_config['maxTotalBytes'],
			'maxAttachments'          => $media_config['maxAttachments'],
			'acceptedAttachmentTypes' => $media_config['acceptedTypes'],
			'limits'                  => array(
				'titleMaxLength' => self::MAX_TITLE_CHARS,
				'bodyMaxLength'  => self::MAX_BODY_CHARS,
				'minExpiryDays'  => self::MIN_LIFETIME_DAYS,
				'maxExpiryDays'  => self::MAX_LIFETIME_DAYS,
				'maxActive'      => self::MAX_ACTIVE,
			),
		);
	}

	/**
	 * A notice for the WordPress admin screen, with the form that opens each of its files.
	 *
	 * @param array<string,mixed> $notice On the board, or waiting for approval, with its `attachments`.
	 * @param string              $action Hook of admin-post.php that streams them.
	 * @return array<string,mixed>
	 */
	private static function with_downloads( array $notice, string $action ): array {
		$notice['attachments'] = array_map(
			static fn ( array $file ): array => $file + array(
				'download' => array(
					'method' => 'POST',
					'action' => admin_url( 'admin-post.php' ),
					'fields' => array(
						'action'          => $action,
						'announcement_id' => $notice['id'],
						'media_id'        => $file['id'],
						'_wpnonce'        => wp_create_nonce( $action . '_' . $notice['id'] . '_' . $file['id'] ),
					),
				),
			),
			$notice['attachments']
		);
		return $notice;
	}

	/**
	 * Create a notice (with optional attachments) from the WordPress admin screen.
	 *
	 * @param \WP_User            $user  Signed-in admin user.
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed>
	 * @throws Domain_Error When validation or attachment storage fails.
	 */
	public static function admin_create( \WP_User $user, array $input ): array {
		self::send(
			$user,
			$input['body'] ?? '',
			array(
				'title'           => $input['title'] ?? '',
				'category'        => $input['category'] ?? 'general',
				'isPinned'        => $input['isPinned'] ?? false,
				'expiryDays'      => $input['expiryDays'] ?? self::LIFETIME_DAYS,
				'isStanding'      => $input['isStanding'] ?? false,
				'audienceType'    => $input['audienceType'] ?? 'all',
				'audienceGroupId' => $input['audienceGroupId'] ?? null,
				'attachments'     => $input['attachments'] ?? array(),
				'requireTitle'    => true,
			)
		);
		return self::console();
	}

	/**
	 * Update a notice from the WordPress admin screen.
	 *
	 * @param \WP_User            $user  Signed-in admin user.
	 * @param string              $id    Notice ID.
	 * @param array<string,mixed> $input Fields to update.
	 * @return array<string,mixed>
	 */
	public static function admin_update( \WP_User $user, string $id, array $input ): array {
		self::update( $user, $id, $input );
		return self::console();
	}

	/**
	 * Pin or unpin a notice from the WordPress admin screen.
	 *
	 * @param \WP_User            $user  Signed-in admin user.
	 * @param string              $id    Notice ID.
	 * @param array<string,mixed> $input Payload with boolean `pinned`.
	 * @return array<string,mixed>
	 * @throws Domain_Error When `pinned` is not boolean.
	 */
	public static function admin_pin( \WP_User $user, string $id, array $input ): array {
		Input::assert_exact_keys( $input, array( 'pinned' ), 'notice pin' );
		if ( ! is_bool( $input['pinned'] ?? null ) ) {
			throw new Domain_Error( 'Pinned state must be true or false.', 400, 'invalid_flag' );
		}
		self::set_pinned( $user, $id, $input['pinned'] );
		return self::console();
	}

	/**
	 * Turn off a notice from the WordPress admin screen.
	 *
	 * @param \WP_User $user Signed-in admin user.
	 * @param string   $id   Notice ID.
	 * @return array<string,mixed>
	 */
	public static function admin_turn_off( \WP_User $user, string $id ): array {
		self::turn_off( $user, $id );
		return self::console();
	}

	/**
	 * Send a notice, or a change to one, for approval from the WordPress admin
	 * screen, as the Service Overseer does.
	 *
	 * @param \WP_User            $user  Signed-in admin user.
	 * @param array<string,mixed> $input Request body; see Notice_Proposals::INPUT_KEYS.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the account posts at once itself, or may not open the board.
	 */
	public static function admin_propose( \WP_User $user, array $input ): array {
		if ( self::can_send( $user ) || ! self::can_open_board( $user ) ) {
			throw new Domain_Error( 'This account does not send notices for approval.', 403, 'forbidden' );
		}
		Notice_Proposals::create( self::author( $user ), array( 'canManage' => true ), $input );
		return self::console();
	}

	/**
	 * Take back one's own notice that waits for approval, from the WordPress admin screen.
	 *
	 * @param \WP_User $user Signed-in admin user.
	 * @param string   $id   Identifier of what waits.
	 * @return array<string,mixed>
	 */
	public static function admin_withdraw( \WP_User $user, string $id ): array {
		Notice_Proposals::withdraw( self::author( $user ), $id );
		return self::console();
	}

	/**
	 * Approve or decline what an elder sent, from the WordPress admin screen.
	 *
	 * @param \WP_User $user    Signed-in admin user.
	 * @param string   $id      Identifier of what waits.
	 * @param bool     $approve True to approve, false to decline.
	 * @param mixed    $note    The reason for declining, as it was sent.
	 * @param mixed    $files   The files that were shown with it, for approving.
	 * @return array<string,mixed>
	 */
	public static function admin_decide( \WP_User $user, string $id, bool $approve, mixed $note = null, mixed $files = null ): array {
		Notice_Proposals::decide( $user, $id, $approve, $note, $files );
		return self::console();
	}

	/**
	 * A file of what waits for approval, for the WordPress admin screen.
	 *
	 * @param \WP_User $user     Signed-in admin user, who may open the board.
	 * @param string   $id       Identifier of what waits.
	 * @param string   $media_id File identifier.
	 * @return array{id:string,fileName:string,mimeType:string,byteSize:int,bytes:string}
	 */
	public static function admin_proposed_file( \WP_User $user, string $id, string $media_id ): array {
		return Notice_Proposals::read_file( self::author( $user ), self::can_send( $user ), $id, $media_id );
	}

	/**
	 * Upload an attachment to an active notice from the WordPress admin screen.
	 *
	 * @param \WP_User            $user  Signed-in admin user.
	 * @param string              $id    Notice ID.
	 * @param array<string,mixed> $input Attachment payload.
	 * @return array<string,mixed>
	 * @throws Domain_Error When notice is missing or attachment is invalid.
	 */
	public static function admin_upload_attachment( \WP_User $user, string $id, array $input ): array {
		self::add_attachment( $user, $id, $input );
		return self::console();
	}

	/**
	 * Delete an attachment from an active notice from the WordPress admin screen.
	 *
	 * @param \WP_User $user     Signed-in admin user.
	 * @param string   $id       Notice ID.
	 * @param string   $media_id Attachment ID.
	 * @return array<string,mixed>
	 * @throws Domain_Error When deletion fails.
	 */
	public static function admin_delete_attachment( \WP_User $user, string $id, string $media_id ): array {
		self::remove_attachment( $user, $id, $media_id );
		return self::console();
	}

	/**
	 * Read the files sent with a notice that is to be approved.
	 *
	 * @param mixed $raw Untrusted list of { fileName, mimeType, contentBase64 }, or { id } for one that was sent with an earlier one.
	 * @return list<array{id:string}|array{fileName:string,mimeType:string,bytes:string}>
	 * @throws Domain_Error When the list or one of its files is invalid.
	 */
	public static function proposed_files( mixed $raw ): array {
		return self::parse_attachments( $raw, true );
	}

	/**
	 * Read the files sent with a new notice.
	 *
	 * @param mixed $raw          Untrusted list of { fileName, mimeType, contentBase64 }.
	 * @param bool  $may_be_known Whether one may be { id }, a file that is there already.
	 * @return list<array{id?:string,fileName?:string,mimeType?:string,bytes?:string}>
	 * @phpstan-return ($may_be_known is true ? list<array{id:string}|array{fileName:string,mimeType:string,bytes:string}> : list<array{fileName:string,mimeType:string,bytes:string}>)
	 * @throws Domain_Error When the list is invalid or too long.
	 * @throws Domain_Error When one of its files is invalid.
	 */
	private static function parse_attachments( mixed $raw, bool $may_be_known = false ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			throw new Domain_Error( 'Files must be a list.', 400, 'attachments_invalid' );
		}
		if ( count( $raw ) > Private_Media::MAX_ANNOUNCEMENT_ATTACHMENTS ) {
			throw new Domain_Error( 'A notice can have up to 3 files.', 400, 'too_many_attachments' );
		}
		return array_map(
			static function ( mixed $item ) use ( $may_be_known ): array {
				if ( ! is_array( $item ) ) {
					throw new Domain_Error( 'Each file must be an object.', 400, 'attachment_invalid' );
				}
				return $may_be_known && array( 'id' ) === array_keys( $item ) ? array( 'id' => Input::id( $item['id'], 'file' ) ) : self::parse_attachment( $item );
			},
			$raw
		);
	}

	/**
	 * Read one file as the apps and WordPress send it.
	 *
	 * @param array<string,mixed> $input Untrusted file object.
	 * @return array{fileName:string,mimeType:string,bytes:string}
	 * @throws Domain_Error When fields or base64 content are invalid.
	 */
	private static function parse_attachment( array $input ): array {
		Input::assert_exact_keys( $input, array( 'fileName', 'mimeType', 'contentBase64' ), 'attachment' );
		if ( ! is_string( $input['fileName'] ?? null ) || ! is_string( $input['mimeType'] ?? null ) || ! is_string( $input['contentBase64'] ?? null ) ) {
			throw new Domain_Error( 'The file name, type and content must be text.', 400, 'attachment_invalid' );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding binary attachment transport payload.
		$bytes = base64_decode( trim( $input['contentBase64'] ), true );
		if ( false === $bytes || '' === $bytes ) {
			throw new Domain_Error( 'The file is empty or could not be read.', 400, 'attachment_invalid' );
		}
		return array(
			'fileName' => $input['fileName'],
			'mimeType' => $input['mimeType'],
			// Before anything is compared or saved: the same photo sent twice is the same file.
			'bytes'    => Picture_Metadata::blank( $input['mimeType'], $bytes ),
		);
	}

	/**
	 * What to tell the person when a file is refused or cannot be read.
	 *
	 * @param \RuntimeException $error Storage or validation failure.
	 */
	public static function attachment_error( \RuntimeException $error ): Domain_Error {
		return match ( $error->getMessage() ) {
			'announcement-media-unavailable' => new Domain_Error( 'Files can’t be added yet. WordPress, Notice Board, says what the site still needs.', 503, 'attachments_unavailable' ),
			'media-type-invalid', 'media-extension-invalid', 'media-signature-invalid', 'media-name-invalid' => new Domain_Error( 'Only PDF, JPEG, PNG or WebP files can be added.', 400, 'attachment_type_invalid' ),
			'media-size-invalid'             => new Domain_Error( 'Each file can be up to 8 MB.', 400, 'attachment_too_large' ),
			'media-memory-insufficient'      => new Domain_Error( 'This site has too little memory for files this large. Add smaller ones, or fewer at a time.', 400, 'attachment_too_large' ),
			'notice-files-too-many'          => new Domain_Error( 'A notice can have up to 3 files.', 400, 'too_many_attachments' ),
			'notice-files-too-large'         => new Domain_Error( 'The files of one notice can be up to 11 MB together.', 400, 'attachment_too_large' ),
			'proposal-quota-exceeded'        => new Domain_Error( 'There is no more room for files that wait for approval. Send the notice without its file, and ask the Coordinator or Secretary to add it.', 409, 'attachment_quota_exceeded' ),
			'media-quota-exceeded'           => new Domain_Error( 'The notice board’s file storage is full. Remove files from older notices first.', 409, 'attachment_quota_exceeded' ),
			'media-quota-lock-unavailable'   => new Domain_Error( 'Another file is being saved. Try again in a moment.', 503, 'attachment_busy' ),
			'media-unavailable', 'media-file-unavailable' => new Domain_Error( 'That file is no longer available.', 404, 'not_found' ),
			default                          => new Domain_Error( 'The file could not be processed safely.', 500, 'attachment_failed' ),
		};
	}

	/**
	 * Delete notices that stopped showing more than 30 days ago, with their files.
	 *
	 * A notice with files is deleted in one transaction with them. When that
	 * fails the notice stays for the next day's run, so no file is left without
	 * a notice that says when it may go. One that a lost connection saved
	 * without its notice goes too.
	 *
	 * @throws \RuntimeException When a clean-up query or any notice's clean-up fails.
	 */
	public static function purge_retention(): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );
		$table  = Tables::name( 'announcements' );
		$media  = Tables::name( 'private_media' );

		Db::clear_error();
		$with_files = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE ((expires_at IS NOT NULL AND expires_at < %s) OR (disabled_at IS NOT NULL AND disabled_at < %s)) AND id IN (SELECT owner_id FROM %i WHERE owner_type = %s AND deleted_at IS NULL) ORDER BY created_at, id LIMIT 500',
				$table,
				$cutoff,
				$cutoff,
				$media,
				Private_Media::OWNER_TYPE_ANNOUNCEMENT
			)
		);
		if ( Db::has_error() || ! is_array( $with_files ) ) {
			throw new \RuntimeException( 'Old congregation messages could not be deleted.' );
		}
		$failed = false;
		foreach ( array( ...$with_files, ...Private_Media::unknown_notices_with_files( Private_Media::OWNER_TYPE_ANNOUNCEMENT ) ) as $id ) {
			try {
				self::with_files(
					true,
					static function () use ( $wpdb, $table, $id ): void {
						Private_Media::tombstone_announcement_in_transaction( (string) $id, 'deleted' );
						Db::assert_write( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s', $table, (string) $id ) ), 'Old congregation messages could not be deleted.' );
					}
				);
			} catch ( \Throwable ) {
				$failed = true;
			}
		}

		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE ((expires_at IS NOT NULL AND expires_at < %s) OR (disabled_at IS NOT NULL AND disabled_at < %s)) AND id NOT IN (SELECT owner_id FROM %i WHERE owner_type = %s AND deleted_at IS NULL) ORDER BY created_at, id LIMIT 5000',
				$table,
				$cutoff,
				$cutoff,
				$media,
				Private_Media::OWNER_TYPE_ANNOUNCEMENT
			)
		);
		if ( $failed || false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Old congregation messages could not be deleted.' );
		}
	}

	/**
	 * Normalize notice text exactly as the phones and web app will show it.
	 *
	 * Notices are plain text: the app shows them as text and the web app
	 * through textContent, never as HTML. WordPress's sanitize_textarea_field
	 * would turn a lone "<" into "&lt;" and drop anything that looks like a
	 * tag, so it is not used. Instead every kind of line break becomes "\n",
	 * tabs become spaces, and every other control or direction-formatting character is
	 * removed: the Android and web parsers refuse those, and one refused
	 * notice would hide every notice on every phone.
	 *
	 * @param mixed $value     Untrusted text.
	 * @param bool  $multiline Whether line breaks are kept.
	 * @throws Domain_Error When the value is not valid UTF-8 text.
	 */
	public static function plain_text( mixed $value, bool $multiline ): string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			throw new Domain_Error( 'The notice must be text.', 400, 'message_invalid' );
		}
		// Word pastes line breaks as a vertical tab; other apps use the Unicode separators.
		$value = str_replace( array( "\r\n", "\r", "\x0B", "\x0C", "\u{2028}", "\u{2029}", "\t" ), array( "\n", "\n", "\n", "\n", "\n", "\n", ' ' ), $value );
		if ( ! $multiline ) {
			$value = str_replace( "\n", ' ', $value );
		}
		$value = (string) preg_replace( '/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{00AD}\x{061C}\x{180E}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $value );
		return trim( $value );
	}

	/**
	 * Validate a notice's text.
	 *
	 * @param mixed $value        Untrusted text.
	 * @param bool  $may_be_empty Whether the notice may be only a title and a file.
	 * @throws Domain_Error When it is too long, or empty and may not be.
	 */
	private static function validate_body( mixed $value, bool $may_be_empty ): string {
		$text = self::plain_text( $value, true );
		// An older app sends back what it was given in place of a text.
		if ( $may_be_empty && ( '' === $text || self::FILE_ONLY_TEXT === $text ) ) {
			return '';
		}
		if ( mb_strlen( $text, 'UTF-8' ) > self::MAX_BODY_CHARS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'A notice can be up to %d characters.', self::MAX_BODY_CHARS ), 400, 'message_too_long' );
		}
		if ( '' === $text ) {
			throw new Domain_Error( 'Write the notice first.', 400, 'message_required' );
		}
		return $text;
	}

	/**
	 * Validate a notice title.
	 *
	 * @param mixed $value    Untrusted title.
	 * @param bool  $required Whether a non-empty title is required.
	 * @throws Domain_Error When the title is invalid or too long.
	 */
	private static function validate_title( mixed $value, bool $required ): string {
		if ( null === $value ) {
			$value = '';
		}
		$title = self::plain_text( $value, false );
		if ( mb_strlen( $title, 'UTF-8' ) > self::MAX_TITLE_CHARS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are serialized as JSON.
			throw new Domain_Error( sprintf( 'A notice title can be up to %d characters.', self::MAX_TITLE_CHARS ), 400, 'title_too_long' );
		}
		if ( $required && '' === $title ) {
			throw new Domain_Error( 'Write a notice title first.', 400, 'title_required' );
		}
		return $title;
	}

	/**
	 * Validate a notice category.
	 *
	 * @param mixed $value Untrusted category string.
	 * @throws Domain_Error When category is not in the fixed allowlist.
	 */
	private static function validate_category( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			throw new Domain_Error( 'Choose a valid notice category.', 400, 'category_invalid' );
		}
		$category = strtolower( trim( $value ) );
		if ( ! in_array( $category, self::CATEGORIES, true ) ) {
			throw new Domain_Error( 'Choose a valid notice category.', 400, 'category_invalid' );
		}
		return $category;
	}

	/**
	 * Validate a boolean flag.
	 *
	 * @param mixed  $value Untrusted boolean.
	 * @param string $field Field name for error context.
	 * @throws Domain_Error When value is not boolean.
	 */
	private static function validate_bool( mixed $value, string $field ): bool {
		if ( ! is_bool( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are serialized as JSON.
			throw new Domain_Error( sprintf( 'Invalid %s flag.', $field ), 400, 'invalid_flag' );
		}
		return $value;
	}

	/**
	 * Validate notice expiry days when not standing.
	 *
	 * @param mixed $value       Untrusted expiry days.
	 * @param bool  $is_standing Whether the notice is standing until turned off.
	 * @throws Domain_Error When expiry days are outside 7..365.
	 */
	private static function validate_expiry_days( mixed $value, bool $is_standing ): int {
		if ( $is_standing ) {
			return self::LIFETIME_DAYS;
		}
		if ( null === $value ) {
			return self::LIFETIME_DAYS;
		}
		if ( ! is_int( $value ) || $value < self::MIN_LIFETIME_DAYS || $value > self::MAX_LIFETIME_DAYS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are serialized as JSON.
			throw new Domain_Error( sprintf( 'Expiry must be between %d and %d days, or set as standing.', self::MIN_LIFETIME_DAYS, self::MAX_LIFETIME_DAYS ), 400, 'expiry_invalid' );
		}
		return $value;
	}

	/**
	 * Validate audience scope and optional group ID.
	 *
	 * @param mixed    $raw_type      Untrusted audience type.
	 * @param mixed    $raw_group     Untrusted group ID.
	 * @param int|null $current_group Group the notice already has, which may have been closed since.
	 * @return array{0:string,1:int|null}
	 * @throws Domain_Error When audience scope or group ID is invalid.
	 */
	private static function validate_audience( mixed $raw_type, mixed $raw_group, ?int $current_group = null ): array {
		if ( ! is_string( $raw_type ) ) {
			throw new Domain_Error( 'Choose a valid audience.', 400, 'audience_invalid' );
		}
		$type = strtolower( trim( $raw_type ) );
		if ( ! in_array( $type, self::AUDIENCE_TYPES, true ) ) {
			throw new Domain_Error( 'Choose a valid audience.', 400, 'audience_invalid' );
		}
		if ( 'group' === $type ) {
			if ( ! is_int( $raw_group ) || $raw_group < 1 || $raw_group > 65535 ) {
				throw new Domain_Error( 'Choose a field service group for this audience.', 400, 'audience_group_required' );
			}
			if ( $raw_group !== $current_group && ! in_array( $raw_group, array_column( self::audience_groups(), 'id' ), true ) ) {
				throw new Domain_Error( 'That field service group is no longer active. Choose another.', 400, 'audience_group_required' );
			}
			return array( 'group', $raw_group );
		}
		if ( null !== $raw_group && '' !== $raw_group ) {
			throw new Domain_Error( 'A field service group can only be set for a group audience.', 400, 'audience_group_unexpected' );
		}
		return array( $type, null );
	}

	/**
	 * Whether a database announcement row is visible to the given audience context.
	 *
	 * @param array<string,mixed>                                                                               $row              Announcement row.
	 * @param array{canManage?:bool,isElder?:bool,isMinisterialServant?:bool,isPioneer?:bool,groupId?:int|null} $audience_context Viewer audience profile.
	 */
	private static function matches_audience( array $row, array $audience_context ): bool {
		if ( ! empty( $audience_context['canManage'] ) ) {
			return true;
		}
		$type = self::normalize_stored_audience_type( (string) ( $row['audience_type'] ?? 'all' ) );
		return match ( $type ) {
			'all'                  => true,
			'elders'               => ! empty( $audience_context['isElder'] ),
			'ministerial_servants' => ! empty( $audience_context['isMinisterialServant'] ),
			'pioneers'             => ! empty( $audience_context['isPioneer'] ),
			'group'                => isset( $row['audience_group_id'], $audience_context['groupId'] )
				&& is_numeric( $row['audience_group_id'] )
				&& (int) $row['audience_group_id'] === (int) $audience_context['groupId'],
			default                => false,
		};
	}

	/**
	 * Normalize a category value read from the database.
	 *
	 * @param string $value Stored category.
	 */
	private static function normalize_stored_category( string $value ): string {
		$value = strtolower( trim( $value ) );
		return in_array( $value, self::CATEGORIES, true ) ? $value : 'general';
	}

	/**
	 * Normalize an audience_type value read from the database. A value this
	 * version doesn't know is read as the smallest audience, never as everyone.
	 *
	 * @param string $value Stored audience type.
	 */
	private static function normalize_stored_audience_type( string $value ): string {
		$value = strtolower( trim( $value ) );
		return in_array( $value, self::AUDIENCE_TYPES, true ) ? $value : 'elders';
	}

	/**
	 * Look up human-readable group labels for any group-scoped notice rows.
	 *
	 * @param list<array<string,mixed>> $rows Announcement rows.
	 * @return array<int,string>
	 */
	private static function group_labels_for_rows( array $rows ): array {
		global $wpdb;
		$group_ids = array();
		foreach ( $rows as $row ) {
			if ( 'group' === (string) ( $row['audience_type'] ?? '' ) && isset( $row['audience_group_id'] ) && is_numeric( $row['audience_group_id'] ) ) {
				$group_ids[] = (int) $row['audience_group_id'];
			}
		}
		$group_ids = array_values( array_unique( $group_ids ) );
		if ( array() === $group_ids || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$args         = array_merge( array( Tables::name( 'groups' ) ), $group_ids );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated integer group IDs.
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, label FROM %i WHERE id IN ($placeholders)",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $found ) ) {
			return array();
		}
		$labels = array();
		foreach ( $found as $group ) {
			if ( isset( $group['id'], $group['label'] ) && is_numeric( $group['id'] ) ) {
				$labels[ (int) $group['id'] ] = self::plain_text( (string) $group['label'], false );
			}
		}
		return $labels;
	}

	/**
	 * The audiences of some stored rows in words, in their order.
	 *
	 * @param list<array<string,mixed>> $rows Rows with audience_type and audience_group_id.
	 * @return list<string>
	 */
	public static function audience_labels( array $rows ): array {
		$group_labels = self::group_labels_for_rows( $rows );
		return array_map(
			static fn ( array $row ): string => self::audience_label(
				self::normalize_stored_audience_type( (string) ( $row['audience_type'] ?? 'all' ) ),
				is_numeric( $row['audience_group_id'] ?? null ) ? (int) $row['audience_group_id'] : null,
				$group_labels
			),
			$rows
		);
	}

	/**
	 * Human-readable audience label.
	 *
	 * @param string            $audience_type     Audience type.
	 * @param int|null          $audience_group_id Optional group ID.
	 * @param array<int,string> $group_labels      Map of group ID to label.
	 */
	private static function audience_label( string $audience_type, ?int $audience_group_id, array $group_labels ): string {
		return match ( $audience_type ) {
			'elders'               => 'Elders',
			'ministerial_servants' => 'Ministerial servants',
			'pioneers'             => 'Pioneers',
			'group'                => null !== $audience_group_id
				? ( $group_labels[ $audience_group_id ] ?? ( 'Group ' . $audience_group_id ) )
				: 'Field service group',
			default                => 'All publishers',
		};
	}

	/**
	 * Who writes from a WordPress account. The name is the one of the publisher
	 * the account is linked to, otherwise its WordPress display name.
	 *
	 * @param \WP_User $author Sending account.
	 * @return array{participantId:string|null,userId:int|null,name:string}
	 */
	public static function author( \WP_User $author ): array {
		$link = User_Links::active_for_user( (int) $author->ID );
		$name = is_array( $link ) ? self::plain_text( (string) ( $link['displayName'] ?? '' ), false ) : '';
		if ( '' === $name ) {
			$name = self::plain_text( (string) $author->display_name, false );
		}
		$participant_id = is_array( $link ) ? (string) ( $link['participantId'] ?? '' ) : '';
		return array(
			'participantId' => '' === $participant_id ? null : $participant_id,
			'userId'        => (int) $author->ID,
			'name'          => self::shown_name( $name ),
		);
	}

	/**
	 * An author's name as it is stored with what they write.
	 *
	 * @param string $name Name as plain text; may be empty.
	 */
	public static function shown_name( string $name ): string {
		return '' === $name ? 'Congregation' : trim( mb_substr( $name, 0, 190, 'UTF-8' ) );
	}

	/**
	 * The columns that say who wrote a notice.
	 *
	 * @param array{participantId:string|null,userId:int|null,name:string} $author See author().
	 * @return array{author_user_id:int|null,author_participant_id:string|null,author_name:string}
	 */
	public static function author_columns( array $author ): array {
		return array(
			'author_user_id'        => $author['userId'],
			'author_participant_id' => $author['participantId'],
			'author_name'           => $author['name'],
		);
	}

	/** The refusal for whoever does not post on the board at once. */
	public static function not_a_sender(): Domain_Error {
		return new Domain_Error( 'Only the Coordinator or Secretary can post on the notice board. To send a notice for their approval, update the app or reload this page.', 403, 'forbidden' );
	}

	/**
	 * Require a Coordinator or Secretary.
	 *
	 * @param \WP_User $user Signed-in account.
	 * @throws Domain_Error When the account holds neither role.
	 */
	private static function require_sender( \WP_User $user ): void {
		if ( ! self::can_send( $user ) ) {
			throw self::not_a_sender();
		}
	}
}
