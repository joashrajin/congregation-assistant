<?php
/**
 * Notices written by elders that wait for the Coordinator or Secretary.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Private_Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What an elder, or the Service Overseer, wrote for the Notice Board: a new
 * notice, or a change to one that is up.
 *
 * It has a table of its own, so nothing that lists, counts or sends notices
 * can show it before the Coordinator or Secretary approves it. Until then only
 * its author and those two can read it, and the board keeps the old text.
 *
 * What was sent is never edited. Its author takes it back and sends it again,
 * so the words that are approved are always the words that were read, and the
 * files the ones that were shown (since plugin 0.1.330 a new notice has them).
 */
final class Notice_Proposals {
	public const CONTRACT_VERSION = 1;

	/** Notices that can wait at once, all authors together. */
	public const MAX_OPEN = 50;

	/** Notices of one author that can wait at once. */
	public const MAX_OPEN_PER_AUTHOR = 10;

	/** An answered or withdrawn one is kept this many days, as a notice is after it ended. */
	public const ANSWERED_DAYS = 30;

	/** One that nobody answers is deleted after this many days. */
	private const WAITING_DAYS = 90;

	/** The files of one that was taken back are kept this long, for sending it again. */
	private const WITHDRAWN_FILES_DAYS = 1;

	private const ANSWERED_LIST_LIMIT = 20;

	/** Characters of the reason that may go with "Not approved". */
	public const MAX_DECISION_NOTE_CHARS = 300;

	/** The reason of a change that was out of date, when whoever answered wrote none. */
	private const NOTE_NOTICE_CHANGED = 'The notice was changed after this was written, so this change could not be put on it. If it is still needed, revise it and send it again.';
	private const NOTE_NOTICE_GONE    = 'The notice is no longer on the board, so it could not be changed. If this is still needed, send it as a new notice.';

	/**
	 * What the apps and WordPress send. `noticeId` and `revision` belong to a
	 * change; `revises` is the one that was not approved, when this is its text
	 * again; `attachments` are the files of a new notice, as Announcements::proposed_files()
	 * reads them.
	 *
	 * @var list<string>
	 */
	public const INPUT_KEYS = array( 'id', 'noticeId', 'revision', 'title', 'body', 'category', 'audienceType', 'audienceGroupId', 'isStanding', 'expiryDays', 'revises', 'attachments' );

	/**
	 * Who writes from a publisher's phone. From a WordPress account it is Announcements::author().
	 *
	 * @param string $participant_id The phone's publisher.
	 * @return array{participantId:string|null,userId:int|null,name:string}
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	public static function publisher_author( string $participant_id ): array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT first_name, last_name FROM %i WHERE id = %s', Tables::name( 'participants' ), $participant_id ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			throw new \RuntimeException( 'The publisher could not be read safely.' );
		}
		return array(
			'participantId' => $participant_id,
			'userId'        => null,
			'name'          => Announcements::shown_name( Announcements::plain_text( trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ), false ) ),
		);
	}

	/**
	 * Who wrote a stored one.
	 *
	 * @param array<string,mixed> $row Stored proposal.
	 * @return array{participantId:string|null,userId:int|null,name:string}
	 */
	public static function author_of( array $row ): array {
		return array(
			'participantId' => null === ( $row['author_participant_id'] ?? null ) ? null : (string) $row['author_participant_id'],
			'userId'        => null === ( $row['author_user_id'] ?? null ) ? null : (int) $row['author_user_id'],
			'name'          => (string) $row['author_name'],
		);
	}

	/**
	 * What waits and what was answered lately: the reader's own, or everybody's
	 * for the two who approve. One that was not approved still has its text, and
	 * the reason when there is one, so that its author can send it again.
	 *
	 * @param array{canManage?:bool,isElder?:bool,isMinisterialServant?:bool,isPioneer?:bool,groupId?:int|null} $context     The reader's audiences.
	 * @param array{participantId:string|null,userId:int|null,name:string}                                      $reader      Who reads.
	 * @param bool                                                                                              $can_propose Whether the reader sends notices for approval.
	 * @param bool                                                                                              $can_approve Whether the reader approves.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When anything cannot be read safely.
	 */
	public static function answer( array $context, array $reader, bool $can_propose, bool $can_approve ): array {
		$showing  = Announcements::active( $context );
		$notices  = array_column( $showing, null, 'id' );
		$since    = gmdate( 'Y-m-d H:i:s', time() - self::ANSWERED_DAYS * DAY_IN_SECONDS );
		$waiting  = self::rows( "status = 'open'", array(), $reader, $can_approve, 'created_at, id', self::MAX_OPEN );
		$answered = self::rows( "status IN ('approved','declined') AND resolved_at >= %s", array( $since ), $reader, $can_approve, 'resolved_at DESC, id', self::ANSWERED_LIST_LIMIT );
		$names    = User_Display_Names::by_ids( array_map( static fn ( array $row ): int => (int) ( $row['resolved_by'] ?? 0 ), $answered ) );
		$declined = array_column( array_filter( $answered, static fn ( array $row ): bool => 'declined' === $row['status'] ), 'id' );
		$resent   = self::resent( $declined );
		$files    = Private_Media::list_announcement_attachments( array( ...array_column( $waiting, 'id' ), ...$declined ), Private_Media::OWNER_TYPE_NOTICE_PROPOSAL );
		$notice   = static fn ( array $row ): ?array => $notices[ (string) ( $row['announcement_id'] ?? '' ) ] ?? null;
		$shape    = static fn ( array $row, string $label ): array => self::shape_waiting( $row, $label, $notice( $row ), $reader, $files[ (string) $row['id'] ] ?? array() );
		return array(
			'contractVersion'      => self::CONTRACT_VERSION,
			'canPropose'           => $can_propose,
			'canApprove'           => $can_approve,
			'waiting'              => array_map( $shape, $waiting, Announcements::audience_labels( $waiting ) ),
			'answeredDays'         => self::ANSWERED_DAYS,
			'answered'             => array_map(
				static fn ( array $row, string $label ): array => array(
					'id'             => (string) $row['id'],
					'kind'           => (string) $row['kind'],
					'title'          => (string) $row['title'],
					'authorName'     => (string) $row['author_name'],
					'mine'           => self::is_by( $row, $reader ),
					'status'         => (string) $row['status'],
					'createdAt'      => (string) $row['created_at'],
					'resolvedAt'     => (string) $row['resolved_at'],
					'resolvedByName' => $names[ (int) ( $row['resolved_by'] ?? 0 ) ] ?? null,
				) + ( 'declined' !== $row['status'] ? array() : array(
					'decisionNote' => null === ( $row['decision_note'] ?? null ) ? null : (string) $row['decision_note'],
					// With this key an app knows that `revises` may be sent.
					'resent'       => in_array( (string) $row['id'], $resent, true ),
				) + $shape( $row, $label ) ),
				$answered,
				Announcements::audience_labels( $answered )
			),
			// Only for who approves. An app beside a plugin without it offers no reason, which would be lost.
			'decisionNoteMaxChars' => $can_approve ? self::MAX_DECISION_NOTE_CHARS : null,
			// What the form needs: the groups to choose from, and on which text a change is made.
			'groups'               => $can_propose ? Announcements::audience_groups() : array(),
			'notices'              => $can_propose
				? array_map(
					static fn ( array $notice ): array => array(
						'id'       => $notice['id'],
						'revision' => $notice['revision'],
					),
					$showing
				)
				: array(),
		);
	}

	/**
	 * Send a new notice, or a change to one that is up, for approval.
	 *
	 * The identifier comes from the phone. The same notice sent again, because
	 * the answer to the first try was lost, is therefore not a second one.
	 *
	 * @param array{participantId:string|null,userId:int|null,name:string}                                      $author  Who writes; the caller checked that they may.
	 * @param array{canManage?:bool,isElder?:bool,isMinisterialServant?:bool,isPioneer?:bool,groupId?:int|null} $context Their audiences: only a notice they can read can be changed.
	 * @param array<string,mixed>                                                                               $input   See INPUT_KEYS.
	 * @throws Domain_Error When a field or file is not valid, the notice changed meanwhile, or too many wait already.
	 */
	public static function create( array $author, array $context, array $input ): void {
		Input::assert_exact_keys( $input, self::INPUT_KEYS, 'notice' );
		$id = Input::id( $input['id'] ?? null, 'id' );
		if ( strlen( $id ) < 16 ) {
			throw new Domain_Error( 'The notice needs an identifier of its own.', 400, 'invalid_input' );
		}
		$notice_id = isset( $input['noticeId'] ) ? Input::id( $input['noticeId'], 'noticeId' ) : null;
		$revises   = isset( $input['revises'] ) ? Input::id( $input['revises'], 'revises' ) : null;
		$files     = Announcements::proposed_files( $input['attachments'] ?? array() );
		if ( null !== $notice_id && array() !== $files ) {
			throw new Domain_Error( 'A change can’t bring a file. Send a new notice with the file.', 400, 'invalid_input' );
		}
		Announcements::with_files(
			array() !== $files,
			static function () use ( $author, $context, $input, $id, $notice_id, $revises, $files ): void {
				global $wpdb;
				$sent = self::row( $id );
				if ( null !== $sent ) {
					if ( ! self::is_by( $sent, $author ) || ! self::says( $sent, $input, $notice_id ) || ! self::brings( $sent, $files ) ) {
						// One that no longer waits can't be taken back first: it needs an identifier of its own.
						if ( self::is_by( $sent, $author ) && 'open' !== $sent['status'] ) {
							throw self::not_open();
						}
						throw new Domain_Error( 'This notice was already sent for approval, with other words. Take it back first, then send it again.', 409, 'proposal_exists' );
					}
					if ( 'withdrawn' === $sent['status'] ) {
						throw self::not_open();
					}
					return;
				}
				$revises = null === $revises ? null : self::revisable( $revises, $author );
				$fields  = null === $notice_id
					? Announcements::proposed_notice( $input )
					: Announcements::proposed_change( $notice_id, $input, $context );
				self::require_room( $author, $notice_id );
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'announcement_proposals' ),
						array(
							'id'              => $id,
							'kind'            => null === $notice_id ? 'new' : 'change',
							'announcement_id' => $notice_id,
							'base_revision'   => null === $notice_id ? null : self::revision( $input ),
							'revises'         => $revises,
							'status'          => 'open',
							'created_at'      => Input::now(),
						) + Announcements::author_columns( $author ) + $fields
					),
					'The notice could not be sent for approval.'
				);
				self::store_files( $id, $author, $files );
				Security::require_audit( 'announcement.propose', 'announcement_proposal', $id, $fields['audience_group_id'] );
				Request_Notices::notice_proposed( $id );
			}
		);
	}

	/**
	 * Save the files of a new notice, inside the caller's transaction and under
	 * the storage lock. One that was sent with an earlier one of the same author,
	 * which was taken back or not approved, is taken along and not sent again.
	 *
	 * @param string                                                                     $id     The new one.
	 * @param array{participantId:string|null,userId:int|null,name:string}               $author Who sends it.
	 * @param list<array{id:string}|array{fileName:string,mimeType:string,bytes:string}> $files  See Announcements::proposed_files().
	 * @throws Domain_Error When a file to take along is no longer there.
	 */
	private static function store_files( string $id, array $author, array $files ): void {
		// Those first: a new file is refused by the size of all of them together.
		foreach ( array_column( $files, 'id' ) as $media_id ) {
			$from = Private_Media::proposal_of_file( $media_id );
			$row  = null === $from ? null : self::row( $from, true );
			if ( null === $row || ! self::is_by( $row, $author ) || ! in_array( $row['status'], array( 'withdrawn', 'declined' ), true ) ) {
				throw new Domain_Error( 'A file of this notice is no longer there. Remove it, and add it again.', 409, 'attachment_gone' );
			}
			Private_Media::take_proposal_file_in_transaction( $media_id, (string) $from, $id );
		}
		foreach ( $files as $file ) {
			if ( isset( $file['bytes'] ) ) {
				Private_Media::store_announcement_attachment_in_transaction( $id, (int) $author['userId'], $file['fileName'], $file['mimeType'], $file['bytes'], Private_Media::OWNER_TYPE_NOTICE_PROPOSAL );
			}
		}
	}

	/**
	 * Read a file of one that waits or was not approved, for who approves, or
	 * of any of one's own. The files of an approved one are on the notice.
	 *
	 * @param array{participantId:string|null,userId:int|null,name:string} $reader      Who reads.
	 * @param bool                                                         $can_approve Whether the reader approves.
	 * @param string                                                       $id          Identifier.
	 * @param string                                                       $media_id    File identifier.
	 * @return array{id:string,fileName:string,mimeType:string,byteSize:int,bytes:string}
	 * @throws Domain_Error When it is not there for them.
	 */
	public static function read_file( array $reader, bool $can_approve, string $id, string $media_id ): array {
		$id       = Input::id( $id, 'id' );
		$media_id = Input::id( $media_id, 'mediaId' );
		$row      = self::row( $id );
		if ( null === $row || ! ( self::is_by( $row, $reader ) || ( $can_approve && in_array( $row['status'], array( 'open', 'declined' ), true ) ) ) ) {
			throw new Domain_Error( 'That file is no longer available.', 404, 'not_found' );
		}
		if ( 'withdrawn' === $row['status'] && null !== ( $row['revises'] ?? null ) && Private_Media::proposal_of_file( $media_id ) === $row['revises'] ) {
			// The form of one that was just taken back still names it; see withdraw().
			$id = (string) $row['revises'];
		}
		return Private_Media::read_announcement_attachment( $id, $media_id, Private_Media::OWNER_TYPE_NOTICE_PROPOSAL );
	}

	/**
	 * Take back one's own notice while it waits. One already taken back answers
	 * quietly, so a retry is never refused.
	 *
	 * @param array{participantId:string|null,userId:int|null,name:string} $author Who wrote it.
	 * @param string                                                       $id     Identifier.
	 * @throws Domain_Error When it is not theirs, or was already answered.
	 */
	public static function withdraw( array $author, string $id ): void {
		$id = Input::id( $id, 'id' );
		Db::transaction(
			static function () use ( $author, $id ): void {
				$row = self::row( $id, true );
				if ( null === $row || ! self::is_by( $row, $author ) ) {
					throw self::not_found();
				}
				if ( 'withdrawn' === $row['status'] ) {
					return;
				}
				if ( 'open' !== $row['status'] ) {
					throw self::not_open();
				}
				self::resolve( $id, 'withdrawn', $author['userId'] );
				// The one that was not approved can be sent again now, with the files it had.
				$declined = null === ( $row['revises'] ?? null ) ? null : self::row( (string) $row['revises'], true );
				if ( null !== $declined && 'declined' === $declined['status'] ) {
					Private_Media::return_proposal_files_in_transaction( $id, (string) $declined['id'], (string) $declined['resolved_at'] );
				}
				Security::require_audit( 'announcement.withdraw', 'announcement_proposal', $id, null );
			}
		);
	}

	/**
	 * Approve or decline. Approving puts the notice on the board as if it was
	 * posted now, under its author's name, or makes the change to the one that
	 * is up. The same answer again is quiet, for example after a lost one; with
	 * another reason it is refused, because that reason would not be kept.
	 *
	 * @param \WP_User $user    The Coordinator or Secretary.
	 * @param string   $id      Identifier.
	 * @param bool     $approve True to approve, false to decline.
	 * @param mixed    $note    The reason for declining, as it was sent; null or blank for none.
	 * @param mixed    $files   For approving, the identifiers of the files that were shown with it; an app from before them sends none.
	 * @throws Domain_Error When the account may not, it no longer waits, the reason is too long, a file was not shown, or the notice cannot be posted or changed as it was sent.
	 */
	public static function decide( \WP_User $user, string $id, bool $approve, mixed $note = null, mixed $files = null ): void {
		if ( ! Announcements::can_send( $user ) ) {
			throw new Domain_Error( 'Only the Coordinator or Secretary can approve notices.', 403, 'forbidden' );
		}
		$id     = Input::id( $id, 'id' );
		$target = $approve ? 'approved' : 'declined';
		$note   = $approve ? null : self::decision_note( $note );
		Db::transaction(
			static function () use ( $user, $id, $approve, $target, $note, $files ): void {
				$row = self::row( $id, true );
				if ( null === $row ) {
					throw self::not_found();
				}
				if ( $target === $row['status'] && ( null === $note || ( $row['decision_note'] ?? null ) === $note ) ) {
					return;
				}
				if ( 'open' !== $row['status'] ) {
					throw self::not_open();
				}
				if ( $approve ) {
					self::require_shown_files( $row, $files );
				} elseif ( null === $note ) {
					$note = self::outdated_note( $row );
				}
				self::resolve( $id, $target, (int) $user->ID, $approve ? self::put_on_board( $row ) : null, $note );
				Security::require_audit( $approve ? 'announcement.approve' : 'announcement.decline', 'announcement_proposal', $id, null );
				$change = 'change' === $row['kind'];
				$author = (string) ( $row['author_participant_id'] ?? '' );
				if ( $approve && ! $change ) {
					$group = null === $row['audience_group_id'] ? null : (int) $row['audience_group_id'];
					Db::after_commit( static fn () => \CLM\OverseerSuite\Web_Push::queue_new_message( (int) $user->ID, (string) $row['audience_type'], $group, $author ) );
				}
				// Whoever answers their own notice knows the answer.
				if ( '' !== $author && ( User_Links::for_user( (int) $user->ID )['participantId'] ?? null ) !== $author ) {
					Db::after_commit(
						static function () use ( $author, $change, $approve, $note ): void {
							Notifications::record_notice_answer( $author, $change, $approve, null !== $note );
						}
					);
				}
			}
		);
	}

	/**
	 * Refuse to approve a file that whoever approves was not shown: an app from
	 * before plugin 0.1.330 lists a notice without saying that it has one.
	 *
	 * @param array<string,mixed> $row   Stored proposal, locked by the caller.
	 * @param mixed               $shown Untrusted list of file identifiers, or null.
	 * @throws Domain_Error When the files are not the ones that were shown, or are gone.
	 */
	private static function require_shown_files( array $row, mixed $shown ): void {
		if ( 'new' !== $row['kind'] ) {
			return;
		}
		$id    = (string) $row['id'];
		$files = array_column( Private_Media::list_announcement_attachments( array( $id ), Private_Media::OWNER_TYPE_NOTICE_PROPOSAL )[ $id ] ?? array(), 'id' );
		$shown = is_array( $shown ) ? array_filter( $shown, 'is_string' ) : array();
		if ( array() !== array_diff( $files, $shown ) ) {
			throw new Domain_Error( 'This notice has a file that was not shown to you. Update the app, or reload this page, and look at the file before you approve the notice.', 409, 'attachments_not_shown' );
		}
		if ( array() !== array_diff( $shown, $files ) || ( '' === (string) $row['body'] && array() === $files ) || ! Private_Media::proposal_has_files( $id, array_map( static fn ( string $file ): array => array( 'id' => $file ), $files ) ) ) {
			throw new Domain_Error( 'A file of this notice can’t be read any more. Post the notice yourself, or ask for it to be sent again.', 409, 'proposal_outdated' );
		}
	}

	/**
	 * The reason for "Not approved" as the author will read it: one paragraph of plain text.
	 *
	 * @param mixed $value Untrusted text, or null.
	 * @return string|null Null when nothing was written.
	 * @throws Domain_Error When it is not text, or too long.
	 */
	private static function decision_note( mixed $value ): ?string {
		$note = null === $value ? '' : Announcements::plain_text( $value, false );
		if ( mb_strlen( $note, 'UTF-8' ) > self::MAX_DECISION_NOTE_CHARS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'The reason can be up to %d characters.', self::MAX_DECISION_NOTE_CHARS ), 400, 'invalid_input' );
		}
		return '' === $note ? null : $note;
	}

	/**
	 * Why a change can no longer be made, for its author. Without it a change
	 * that only came too late would read as one that nobody wanted.
	 *
	 * @param array<string,mixed> $row Stored proposal.
	 * @return string|null Null for a new notice, and for a change that could still be made.
	 */
	private static function outdated_note( array $row ): ?string {
		if ( 'change' !== $row['kind'] ) {
			return null;
		}
		$notice = array_column( Announcements::active( array( 'canManage' => true ) ), null, 'id' )[ (string) $row['announcement_id'] ] ?? null;
		if ( null === $notice ) {
			return self::NOTE_NOTICE_GONE;
		}
		return self::is_outdated( $row, $notice ) ? self::NOTE_NOTICE_CHANGED : null;
	}

	/**
	 * Whether one that is there already was sent with these files, so that the
	 * same one sent twice, because the first answer was lost, is known again.
	 *
	 * @param array<string,mixed>     $sent  Stored proposal.
	 * @param array<int,array<mixed>> $files See Announcements::proposed_files().
	 * @phpstan-param list<array{id?:string,bytes?:string,...}> $files
	 */
	private static function brings( array $sent, array $files ): bool {
		if ( 'approved' !== $sent['status'] ) {
			return Private_Media::proposal_has_files( (string) $sent['id'], $files );
		}
		// They are on the notice it became, which may have got one since.
		return array() === $files || Private_Media::proposal_has_files( (string) $sent['announcement_id'], $files, Private_Media::OWNER_TYPE_ANNOUNCEMENT );
	}

	/**
	 * Whether a change was written on something else than the notice says now,
	 * or would leave the notice with neither a text nor a file.
	 *
	 * @param array<string,mixed> $row    Stored change.
	 * @param array<string,mixed> $notice The notice as Announcements::active() gives it.
	 */
	private static function is_outdated( array $row, array $notice ): bool {
		if ( '' === (string) $row['body'] && array() === $notice['attachments'] ) {
			return true;
		}
		$group = null === $row['audience_group_id'] ? null : (int) $row['audience_group_id'];
		return Announcements::differs_from(
			$notice,
			(string) $row['base_revision'],
			$notice['audienceType'] !== $row['audience_type'] || $notice['audienceGroupId'] !== $group
		);
	}

	/**
	 * How many wait for the Coordinator or Secretary.
	 *
	 * @throws \RuntimeException When they cannot be counted safely.
	 */
	public static function waiting_count(): int {
		return self::count_open( '1 = 1', array() );
	}

	/**
	 * Which of some notices still wait for an answer.
	 *
	 * @param string[] $ids Identifiers.
	 * @return list<string>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	public static function open_ids( array $ids ): array {
		global $wpdb;
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per id.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per id.
				"SELECT id FROM %i WHERE status = 'open' AND id IN ($placeholders)",
				Tables::name( 'announcement_proposals' ),
				...array_values( $ids )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw self::unreadable();
		}
		return array_map( static fn ( array $row ): string => (string) ( $row['id'] ?? '' ), array_values( $rows ) );
	}

	/**
	 * Who is told that one waits: the publishers behind the accounts that
	 * approve, without its author. Null when it no longer waits.
	 *
	 * @param string $id Identifier.
	 * @return array{participantId:string,authorName:string,change:bool,recipients:list<string>}|null
	 * @throws \RuntimeException When it or the accounts cannot be read safely.
	 */
	public static function waiting_for_approvers( string $id ): ?array {
		$row = self::row( $id );
		if ( null === $row || 'open' !== $row['status'] ) {
			return null;
		}
		$author = (string) ( $row['author_participant_id'] ?? '' );
		return array(
			'participantId' => $author,
			'authorName'    => (string) $row['author_name'],
			'change'        => 'change' === $row['kind'],
			'recipients'    => array_values(
				array_diff(
					User_Links::publishers_of_roles(
						array( Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY ),
						Announcements::can_send( ... )
					),
					array( $author )
				)
			),
		);
	}

	/**
	 * Address what waits for a group that is being combined to the group its
	 * people move to, inside the caller's transaction.
	 *
	 * @param int $source_id Group being combined.
	 * @param int $target_id Group that receives its people.
	 */
	public static function move_group_audience( int $source_id, int $target_id ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET audience_group_id = %d WHERE audience_type = 'group' AND audience_group_id = %d",
					Tables::name( 'announcement_proposals' ),
					$target_id,
					$source_id
				)
			),
			'Notices waiting for approval could not be moved for the group combination.'
		);
	}

	/**
	 * Drop what a deleted publisher sent, inside the caller's transaction. A
	 * notice that was approved stays up; see Announcements::release_author().
	 *
	 * @param string $participant_id Publisher identifier.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		Private_Media::delete_proposal_files_in_transaction( self::ids_with_files( 'author_participant_id = %s', array( $participant_id ) ) );
		Db::assert_write(
			$wpdb->delete( Tables::name( 'announcement_proposals' ), array( 'author_participant_id' => $participant_id ), array( '%s' ) ),
			'Notices waiting for approval could not be removed.'
		);
	}

	/**
	 * Delete what was answered or taken back 30 days ago, and what nobody
	 * answered in 90 days, with its files. Those of one that was taken back go
	 * after a day: by then it was sent again with them, or it was not meant to be.
	 *
	 * @throws \RuntimeException When the clean-up fails.
	 */
	public static function purge_retention(): void {
		$before = static fn ( int $days ): string => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$old    = "(status <> 'open' AND resolved_at < %s) OR (status = 'open' AND created_at < %s)";
		$dates  = array( $before( self::ANSWERED_DAYS ), $before( self::WAITING_DAYS ) );
		Db::transaction(
			static function () use ( $before, $old, $dates ): void {
				global $wpdb;
				Private_Media::delete_proposal_files_in_transaction(
					array(
						...self::ids_with_files( "({$old} OR (status = 'withdrawn' AND resolved_at < %s))", array( ...$dates, $before( self::WITHDRAWN_FILES_DAYS ) ) ),
						...Private_Media::unknown_notices_with_files( Private_Media::OWNER_TYPE_NOTICE_PROPOSAL ),
					)
				);
				Db::clear_error();
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $old is the fixed condition above.
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE {$old}", Tables::name( 'announcement_proposals' ), ...$dates ) );
				if ( false === $deleted || Db::has_error() ) {
					throw new \RuntimeException( 'Old notices for approval could not be deleted.' );
				}
			}
		);
	}

	/**
	 * Those that meet a condition and still have files, locked for the caller's transaction.
	 *
	 * @param string           $where A fixed condition, with placeholders for $args.
	 * @param array<int,mixed> $args  Values for the condition's placeholders.
	 * @return list<string>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function ids_with_files( string $where, array $args ): array {
		global $wpdb;
		Db::clear_error();
		$ids = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include every value of $where.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is a fixed fragment written in this class.
				"SELECT id FROM %i WHERE {$where} AND id IN (SELECT owner_id FROM %i WHERE owner_type = %s) FOR UPDATE",
				Tables::name( 'announcement_proposals' ),
				...array( ...$args, Tables::name( 'private_media' ), Private_Media::OWNER_TYPE_NOTICE_PROPOSAL )
			)
		);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw self::unreadable();
		}
		return array_map( 'strval', array_values( $ids ) );
	}

	/**
	 * Post an approved notice, or make an approved change, inside the caller's transaction.
	 *
	 * @param array<string,mixed> $row Stored proposal, locked by the caller.
	 * @return string The notice it is about now.
	 * @throws Domain_Error When the board is full, or the notice is off the board or says something else by now.
	 */
	private static function put_on_board( array $row ): string {
		try {
			if ( 'change' !== $row['kind'] ) {
				return Announcements::post_approved( $row );
			}
			$notice_id = (string) $row['announcement_id'];
			Announcements::change_in_transaction(
				$notice_id,
				array(
					'revision'        => (string) $row['base_revision'],
					'title'           => (string) $row['title'],
					'body'            => (string) $row['body'],
					'category'        => (string) $row['category'],
					'audienceType'    => (string) $row['audience_type'],
					'audienceGroupId' => null === $row['audience_group_id'] ? null : (int) $row['audience_group_id'],
					'isStanding'      => 1 === (int) $row['is_standing'],
					'expiryDays'      => null === $row['expiry_days'] ? null : (int) $row['expiry_days'],
				),
				0
			);
			return $notice_id;
		} catch ( Domain_Error $error ) {
			throw match ( $error->error_code() ) {
				'stale_row'               => new Domain_Error( 'The notice was changed after this was written, so this change can’t be put on it any more. Change the notice yourself, or ask for the change to be sent again.', 409, 'proposal_outdated' ),
				'not_found'               => new Domain_Error( 'The notice this change is for is no longer on the board.', 409, 'proposal_outdated' ),
				'audience_group_required' => new Domain_Error( 'The field service group this notice is for is no longer active. Post the notice yourself, or ask for it to be sent again.', 409, 'proposal_outdated' ),
				'message_required'        => new Domain_Error( 'The notice has no file any more, so this change can’t take its text away. Change the notice yourself, or ask for the change to be sent again.', 409, 'proposal_outdated' ),
				'expiry_invalid'          => new Domain_Error( 'The notice has no end date any more, so this change can’t keep it. Change the notice yourself, or ask for the change to be sent again.', 409, 'proposal_outdated' ),
				default                   => $error,
			};
		}
	}

	/**
	 * The one whose text is sent again, inside the caller's transaction. It is
	 * locked, so that two phones cannot send the same text again at once.
	 *
	 * @param string                                                       $id     Identifier of what was not approved.
	 * @param array{participantId:string|null,userId:int|null,name:string} $author Who sends it again.
	 * @return string|null Null when it was deleted meanwhile, after its 30 days: nothing is left to send twice.
	 * @throws Domain_Error When it is not theirs, was not declined, or was sent again already.
	 */
	private static function revisable( string $id, array $author ): ?string {
		$row = self::row( $id, true );
		if ( null === $row ) {
			return null;
		}
		if ( ! self::is_by( $row, $author ) || 'declined' !== $row['status'] ) {
			throw new Domain_Error( 'Only a notice of your own that was not approved can be sent again.', 400, 'invalid_input' );
		}
		if ( array() !== self::resent( array( $id ), true ) ) {
			throw new Domain_Error( 'You have already sent this notice again, perhaps from another device. If it still waits, you can take it back and correct it.', 409, 'proposal_resent' );
		}
		return $id;
	}

	/**
	 * Which of some that were not approved were sent again. One that was sent
	 * again and then taken back can be sent once more.
	 *
	 * @param string[] $ids  Identifiers.
	 * @param bool     $lock Whether to read what is committed by now, for the caller's transaction.
	 * @return list<string>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function resent( array $ids, bool $lock = false ): array {
		global $wpdb;
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$for_update   = $lock ? ' FOR UPDATE' : '';
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per id.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per id, and a fixed ending.
				"SELECT revises FROM %i WHERE status <> 'withdrawn' AND revises IN ($placeholders){$for_update}",
				Tables::name( 'announcement_proposals' ),
				...array_values( $ids )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw self::unreadable();
		}
		return array_values( array_unique( array_map( static fn ( array $row ): string => (string) ( $row['revises'] ?? '' ), $rows ) ) );
	}

	/**
	 * Refuse one more when too many wait already.
	 *
	 * @param array{participantId:string|null,userId:int|null,name:string} $author    Who writes.
	 * @param string|null                                                  $notice_id The notice a change is for.
	 * @throws Domain_Error When there is no room.
	 */
	private static function require_room( array $author, ?string $notice_id ): void {
		$own = array( (string) $author['participantId'], (int) $author['userId'] );
		if ( null !== $notice_id && self::count_open( '(author_participant_id = %s OR author_user_id = %d) AND announcement_id = %s', array( ...$own, $notice_id ) ) > 0 ) {
			throw new Domain_Error( 'Your earlier change to this notice still waits for approval. Take it back first.', 409, 'proposal_waiting' );
		}
		if ( self::count_open( '(author_participant_id = %s OR author_user_id = %d)', $own ) >= self::MAX_OPEN_PER_AUTHOR ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain errors are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%d of your notices wait for approval already. Take one back, or wait for an answer.', self::MAX_OPEN_PER_AUTHOR ), 409, 'too_many_proposals' );
		}
		if ( self::waiting_count() >= self::MAX_OPEN ) {
			throw new Domain_Error( 'Too many notices wait for approval already. Try again once some are answered.', 409, 'too_many_proposals' );
		}
	}

	/**
	 * How many waiting notices meet a condition.
	 *
	 * @param string           $where A fixed condition, with placeholders for $args.
	 * @param array<int,mixed> $args  Values for the condition's placeholders.
	 * @throws \RuntimeException When they cannot be counted safely.
	 */
	private static function count_open( string $where, array $args ): int {
		global $wpdb;
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where is a fixed fragment written in this class; every value remains a prepare argument.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'open' AND {$where}", Tables::name( 'announcement_proposals' ), ...$args ) );
		if ( Db::has_error() || ! is_numeric( $count ) ) {
			throw self::unreadable();
		}
		return (int) $count;
	}

	/**
	 * Read the author's own, or everybody's for who approves.
	 *
	 * @param string                                                       $where      A fixed condition, with placeholders for $args.
	 * @param array<int,mixed>                                             $args       Values for the condition's placeholders.
	 * @param array{participantId:string|null,userId:int|null,name:string} $author     Whose, unless everybody's.
	 * @param bool                                                         $everybodys Whether to read everybody's.
	 * @param string                                                       $order      A fixed ORDER BY list.
	 * @param int                                                          $limit      Most rows to read.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function rows( string $where, array $args, array $author, bool $everybodys, string $order, int $limit ): array {
		global $wpdb;
		if ( ! $everybodys ) {
			$where .= ' AND (author_participant_id = %s OR author_user_id = %d)';
			$args[] = (string) $author['participantId'];
			$args[] = (int) $author['userId'];
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include every value of $where.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where and $order are fixed fragments written in this class.
				"SELECT * FROM %i WHERE {$where} ORDER BY {$order} LIMIT %d",
				Tables::name( 'announcement_proposals' ),
				...array( ...$args, $limit )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw self::unreadable();
		}
		return array_values( $rows );
	}

	/**
	 * Read one, or null when there is none.
	 *
	 * @param string $id   Identifier.
	 * @param bool   $lock Whether to lock it for the caller's transaction.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When it cannot be read safely.
	 */
	private static function row( string $id, bool $lock = false ): ?array {
		global $wpdb;
		$table = Tables::name( 'announcement_proposals' );
		Db::clear_error();
		$row = $lock
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw self::unreadable();
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether one was written by this author, on whichever of their phones.
	 *
	 * @param array<string,mixed>                                          $row    Stored proposal.
	 * @param array{participantId:string|null,userId:int|null,name:string} $author Who asks.
	 */
	private static function is_by( array $row, array $author ): bool {
		return ( null !== $author['participantId'] && ( $row['author_participant_id'] ?? null ) === $author['participantId'] )
			|| ( null !== $author['userId'] && (int) ( $row['author_user_id'] ?? 0 ) === $author['userId'] );
	}

	/**
	 * Whether one says what is being sent again.
	 *
	 * @param array<string,mixed> $row       Stored proposal.
	 * @param array<string,mixed> $input     What is sent.
	 * @param string|null         $notice_id The notice a change is for.
	 */
	private static function says( array $row, array $input, ?string $notice_id ): bool {
		if ( ( 'change' === $row['kind'] ? (string) $row['announcement_id'] : null ) !== $notice_id ) {
			return false;
		}
		$columns = Announcements::proposal_columns( $input, null !== $notice_id, null === $row['audience_group_id'] ? null : (int) $row['audience_group_id'] );
		foreach ( $columns as $column => $value ) {
			$stored = $row[ $column ] ?? null;
			if ( 'body' === $column && '' === $value && Announcements::FILE_ONLY_TEXT === $stored ) {
				// The words of a notice without a file; see Announcements::proposed_change().
				continue;
			}
			if ( ( null === $value ) !== ( null === $stored ) || (string) $value !== (string) $stored ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The revision a change was written on, as the list gave it.
	 *
	 * @param array<string,mixed> $input What is sent; its first part was compared with the notice already.
	 * @throws Domain_Error When it is not a revision.
	 */
	private static function revision( array $input ): string {
		$revision = $input['revision'] ?? null;
		if ( ! is_string( $revision ) || 1 !== preg_match( '/^[0-9a-f]{32}(?:-[0-9a-f]{8}){0,20}$/D', $revision ) ) {
			throw new Domain_Error( 'The notice’s revision is not valid.', 400, 'invalid_input' );
		}
		return $revision;
	}

	/**
	 * Move one out of `open`, and take it out of every Inbox where it is still unread.
	 *
	 * @param string      $id        Identifier, locked by the caller.
	 * @param string      $status    New status.
	 * @param int|null    $user_id   Account that answered or took it back.
	 * @param string|null $notice_id The notice it became.
	 * @param string|null $note      Why it was not approved.
	 */
	private static function resolve( string $id, string $status, ?int $user_id, ?string $notice_id = null, ?string $note = null ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'announcement_proposals' ),
				array(
					'status'        => $status,
					'resolved_at'   => Input::now(),
					'resolved_by'   => $user_id,
					'decision_note' => $note,
				) + ( null !== $notice_id ? array( 'announcement_id' => $notice_id ) : array() ),
				array( 'id' => $id )
			),
			'The answer could not be saved.'
		);
		Request_Notices::request_closed( Notifications::NOTICE_PROPOSAL, $id );
	}

	/**
	 * One that waits or was not approved, for its author and for who approves
	 * it. A change comes with what the notice says now; `outdated` when that is
	 * not what the change was written on, or the notice is off the board.
	 *
	 * @param array<string,mixed>                                          $row    Stored proposal.
	 * @param string                                                       $label  Its audience in words.
	 * @param array<string,mixed>|null                                     $notice The notice a change is for, when it is up and the reader sees it.
	 * @param array{participantId:string|null,userId:int|null,name:string} $reader Who reads.
	 * @param list<array<string,mixed>>                                    $files  The files it was sent with.
	 * @return array<string,mixed>
	 */
	private static function shape_waiting( array $row, string $label, ?array $notice, array $reader, array $files ): array {
		$change = 'change' === $row['kind'];
		$group  = null === $row['audience_group_id'] ? null : (int) $row['audience_group_id'];
		return array(
			'id'              => (string) $row['id'],
			'kind'            => $change ? 'change' : 'new',
			'noticeId'        => $change ? (string) $row['announcement_id'] : null,
			'title'           => (string) $row['title'],
			'body'            => (string) $row['body'],
			'category'        => (string) $row['category'],
			'audienceType'    => (string) $row['audience_type'],
			'audienceGroupId' => $group,
			'audienceLabel'   => $label,
			'isStanding'      => 1 === (int) $row['is_standing'],
			// Null for a notice without an end, and for a change that keeps the end date.
			'expiryDays'      => null === $row['expiry_days'] ? null : (int) $row['expiry_days'],
			// Of a new notice; what a change is for keeps its own files.
			'attachments'     => $files,
			'authorName'      => (string) $row['author_name'],
			'mine'            => self::is_by( $row, $reader ),
			'createdAt'       => (string) $row['created_at'],
			// Goes with its text when that is taken back and sent again.
			'revises'         => null === ( $row['revises'] ?? null ) ? null : (string) $row['revises'],
			'outdated'        => $change && ( null === $notice || self::is_outdated( $row, $notice ) ),
			'current'         => ! $change || null === $notice ? null : array_intersect_key(
				$notice,
				array_flip( array( 'title', 'body', 'category', 'audienceType', 'audienceGroupId', 'audienceLabel', 'isStanding', 'expiresAt' ) )
			),
		);
	}

	/** The refusal for one that is not there, or not the author's. */
	private static function not_found(): Domain_Error {
		return new Domain_Error( 'That notice no longer waits for approval.', 404, 'not_found' );
	}

	/** The refusal for one that was answered or taken back meanwhile. */
	private static function not_open(): Domain_Error {
		return new Domain_Error( 'That notice was already answered or taken back.', 409, 'proposal_not_open' );
	}

	/** The failure to read them. */
	private static function unreadable(): \RuntimeException {
		return new \RuntimeException( 'Notices waiting for approval could not be read safely.' );
	}
}
