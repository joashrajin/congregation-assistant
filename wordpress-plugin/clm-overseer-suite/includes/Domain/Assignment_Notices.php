<?php
/**
 * "I can't do this part" notices from publishers.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A publisher who can't do one of their parts tells whoever schedules that
 * kind of part, from their phone, while the part is at least three days away
 * in the congregation's time (more than two days' notice). A notice never
 * unassigns anyone. It stays open until a scheduler marks it handled or the
 * publisher withdraws it ("I can do it after all" in the app), which they can
 * do while the part is at least seven days away in the congregation's time;
 * nearer the day they tell whoever schedules it directly. While someone else
 * holds the part it is hidden from the schedulers' list, and it shows again if
 * the part goes back to the publisher. The optional reason is encrypted and
 * shown only to the people who schedule that kind of part. Notices go 30 days
 * after the part, and when the publisher is deleted. A public talk's notices
 * move with the talk's date. The people the congregation chose get an Inbox
 * item about a new notice (Request_Notices), gone again once it is handled or
 * withdrawn before they read it, and left out, like the notice itself, while
 * someone else holds the part.
 *
 * A notice names one occurrence of a part with the same identifier the
 * phone's Overview uses: meeting:{assignment}, support:{assignment}:{midweek|weekend},
 * service:{assignment} and talk:{talk}:{speaker|chairman|watchtower_reader|opening_prayer|closing_prayer}.
 *
 * Since plugin 0.1.312 the brother who conducts a meeting for field service
 * can send one too: fsm:{meeting}:{date}, where the meeting is the repeating
 * meeting, or a one-off itself (Field_Service_Meetings::notice_target()).
 * Those who look after every group's meetings see and handle it. He stays on
 * the meeting until one of them chooses another brother for that date.
 */
final class Assignment_Notices {
	/** Days between the congregation's today and the part a notice needs at least. */
	public const MIN_DAYS_NOTICE = 3;

	/**
	 * Days between the congregation's today and the part a notice needs at
	 * least to be withdrawn in the app: seven days before the part is the last day.
	 */
	public const MIN_DAYS_WITHDRAW = 7;

	/** Maximum characters in the optional reason. */
	public const MAX_REASON_LENGTH = 200;

	/** The kind of a notice about a meeting for field service. */
	public const FIELD_SERVICE = 'field_service';

	/**
	 * Who schedules each kind of part, and so who sees its notices. A notice
	 * about a meeting for field service also needs every active group
	 * (covers_kind()).
	 */
	public const KIND_CAPABILITIES = array(
		'midweek'           => Capabilities::MANAGE_MEETING_PROGRAM,
		'support'           => Capabilities::MANAGE_SUPPORT_ROSTER,
		'service'           => Capabilities::MANAGE_SERVICE_SCHEDULE,
		'public_talk'       => Capabilities::MANAGE_PUBLIC_TALKS,
		self::FIELD_SERVICE => Capabilities::MANAGE_FIELD_SERVICE,
	);

	/** Days a notice stays in the schedulers' "recently handled" list after it is marked handled. */
	public const HANDLED_HISTORY_DAYS = 14;

	/** A notice and its reason are deleted this many days after the part. */
	private const RETENTION_DAYS = 30;

	/** Most notices one list reads at once. */
	private const LIST_LIMIT = 500;

	/** Most handled notices the "recently handled" list shows. */
	private const HANDLED_LIST_LIMIT = 50;

	/** The column holding each public-talk role. */
	private const TALK_ROLE_COLUMNS = array(
		'speaker'           => 'speaker_participant_id',
		'chairman'          => 'chairman_participant_id',
		'watchtower_reader' => 'watchtower_reader_participant_id',
		'opening_prayer'    => 'opening_prayer_participant_id',
		'closing_prayer'    => 'closing_prayer_participant_id',
	);

	private const TARGET_PATTERN = '/^(meeting|support|service|talk):([A-Za-z0-9_-]{1,64})(?::(midweek|weekend|speaker|chairman|watchtower_reader|watchtower_conductor|opening_prayer|closing_prayer))?$/D';

	private const FIELD_SERVICE_TARGET_PATTERN = '/^fsm:([A-Za-z0-9_-]{1,64}):(\d{4}-\d{2}-\d{2})$/D';

	/**
	 * Tell whoever schedules a part that this publisher can't do it.
	 *
	 * Sending again after withdrawing reuses the withdrawn notice's row, so
	 * sending and withdrawing over and over never adds rows. It gets a new id:
	 * a scheduler's list from before can't mark it handled unseen (the old id
	 * answers 404, and their list reloads).
	 *
	 * @param string              $participant_id The device's publisher.
	 * @param array<string,mixed> $input          Exactly `target` and `reason`.
	 * @return array<string,mixed> The publisher's notices after the change.
	 * @throws Domain_Error When the part isn't theirs, it is too late, or a notice is already open.
	 */
	public static function send( string $participant_id, array $input ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'target', 'reason' ), 'notice' );
		if ( ! array_key_exists( 'target', $input ) || ! array_key_exists( 'reason', $input ) ) {
			throw new Domain_Error( 'A notice needs exactly target and reason.' );
		}
		$participant_id = Input::id( $participant_id, 'participantId' );
		$target         = self::parse_target( $input['target'] );
		if ( null === $target ) {
			throw new Domain_Error( 'Invalid target.' );
		}
		$reason = self::reason_text( $input['reason'] );
		Access::with_provisioning_lock(
			static function () use ( $wpdb, $participant_id, $target, $reason ): void {
				Db::transaction(
					static function () use ( $wpdb, $participant_id, $target, $reason ): void {
						// One publisher's notices are decided one at a time.
						Participants::lock_for_self_service( $participant_id );
						$part = self::own_part( $participant_id, $target );
						if ( $part['date'] < self::earliest_date( Input::today() ) ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
							throw new Domain_Error( self::too_late_message(), 409, 'notice_too_late' );
						}
						if ( null !== self::open_notice_id( $participant_id, $target ) ) {
							throw new Domain_Error( 'You’ve already said you can’t do this part.', 409, 'notice_exists' );
						}
						$table  = Tables::name( 'assignment_notices' );
						$id     = self::withdrawn_notice_id( $participant_id, $target );
						$values = array(
							'occurrence_date' => $part['date'],
							'created_at'      => Input::now(),
						);
						if ( null === $id ) {
							$id = Input::uuid();
							Db::assert_write(
								$wpdb->insert(
									$table,
									array(
										'id'               => $id,
										'participant_id'   => $participant_id,
										'kind'             => $target['kind'],
										'assignment_id'    => $target['assignmentId'],
										'occurrence'       => $target['occurrence'],
										'reason_encrypted' => self::encrypted_reason( $reason, $id ),
									) + $values
								),
								'The notice could not be saved.'
							);
						} else {
							// The same row again under a new id, with the new reason (encrypted
							// for that id) and time.
							$withdrawn_id = $id;
							$id           = Input::uuid();
							Db::assert_write(
								$wpdb->update(
									$table,
									array(
										'id'               => $id,
										'reason_encrypted' => self::encrypted_reason( $reason, $id ),
										'withdrawn_at'     => null,
									) + $values,
									array( 'id' => $withdrawn_id )
								),
								'The notice could not be saved.'
							);
						}
						Request_Notices::publisher_request_sent( $id );
						Security::require_audit(
							'assignment_notice.send',
							'assignment_notice',
							$id,
							null,
							'success',
							array(
								'kind'         => $target['kind'],
								'assignmentId' => $target['assignmentId'],
							)
						);
					}
				);
			}
		);
		return self::own( $participant_id );
	}

	/**
	 * Withdraw one of this publisher's open notices.
	 *
	 * Only while the part is at least MIN_DAYS_WITHDRAW days after the
	 * congregation's today, counted on the date the notice holds (which moves
	 * with a public talk). A notice already withdrawn answers quietly first,
	 * so a retry whose first answer was lost is never refused, and a handled
	 * one still answers notice_handled. The late refusal reuses
	 * notice_too_late, whose message installed apps already show as sent.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param string $notice_id      Notice identifier.
	 * @return array<string,mixed> The publisher's notices after the change.
	 * @throws Domain_Error When the notice isn't theirs, a scheduler already marked it handled, or the part is too soon.
	 */
	public static function withdraw( string $participant_id, string $notice_id ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$notice_id      = Input::id( $notice_id, 'noticeId' );
		Access::with_provisioning_lock(
			static function () use ( $wpdb, $participant_id, $notice_id ): void {
				Db::transaction(
					static function () use ( $wpdb, $participant_id, $notice_id ): void {
						// The same order as send(): the publisher first, then the notice.
						Participants::lock_for_self_service( $participant_id );
						$row = self::locked_row( $notice_id );
						if ( null === $row || $participant_id !== (string) $row['participant_id'] ) {
							throw new Domain_Error( 'Notice not found.', 404, 'not_found' );
						}
						if ( null !== $row['withdrawn_at'] ) {
							return;
						}
						if ( null !== $row['handled_at'] ) {
							throw new Domain_Error( 'They have already seen this. Please contact them directly.', 409, 'notice_handled' );
						}
						if ( (string) $row['occurrence_date'] < self::earliest_withdraw_date( Input::today() ) ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
							throw new Domain_Error( self::too_late_to_withdraw_message(), 409, 'notice_too_late' );
						}
						Db::assert_write(
							$wpdb->update( Tables::name( 'assignment_notices' ), array( 'withdrawn_at' => Input::now() ), array( 'id' => $notice_id ) ),
							'The notice could not be withdrawn.'
						);
						Request_Notices::request_closed( Notifications::PUBLISHER_REQUEST, $notice_id );
						Security::require_audit(
							'assignment_notice.withdraw',
							'assignment_notice',
							$notice_id,
							null,
							'success',
							array( 'kind' => (string) $row['kind'] )
						);
					}
				);
			}
		);
		return self::own( $participant_id );
	}

	/**
	 * Mark a notice handled, by someone who schedules that kind of part.
	 *
	 * @param string                 $notice_id  Notice identifier.
	 * @param callable(string): bool $can_manage Whether the caller schedules a kind of part.
	 * @throws Domain_Error When the notice is missing, withdrawn or not the caller's to handle.
	 */
	public static function mark_handled( string $notice_id, callable $can_manage ): void {
		global $wpdb;
		$notice_id = Input::id( $notice_id, 'noticeId' );
		Db::transaction(
			static function () use ( $wpdb, $notice_id, $can_manage ): void {
				$row = self::locked_row( $notice_id );
				if ( null === $row ) {
					throw new Domain_Error( 'Notice not found.', 404, 'not_found' );
				}
				$kind = (string) $row['kind'];
				if ( ! isset( self::KIND_CAPABILITIES[ $kind ] ) || true !== $can_manage( $kind ) ) {
					throw new Domain_Error( 'Only those who schedule this kind of part can mark it handled.', 403, 'forbidden' );
				}
				if ( null !== $row['handled_at'] ) {
					return;
				}
				if ( null !== $row['withdrawn_at'] ) {
					throw new Domain_Error( 'The publisher withdrew this notice.', 409, 'notice_withdrawn' );
				}
				$user_id = get_current_user_id();
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'assignment_notices' ),
						array(
							'handled_at' => Input::now(),
							'handled_by' => $user_id > 0 ? $user_id : null,
						),
						array( 'id' => $notice_id )
					),
					'The notice could not be marked handled.'
				);
				Request_Notices::request_closed( Notifications::PUBLISHER_REQUEST, $notice_id );
				Security::require_audit( 'assignment_notice.handled', 'assignment_notice', $notice_id, null, 'success', array( 'kind' => $kind ) );
			}
		);
	}

	/**
	 * Whether the signed-in WordPress user schedules a kind of part.
	 *
	 * @param string $kind Notice kind.
	 */
	public static function current_user_manages( string $kind ): bool {
		$capability = self::KIND_CAPABILITIES[ $kind ] ?? null;
		return null !== $capability && true === Access::permission( $capability ) && self::covers_kind( $kind );
	}

	/**
	 * Whether the signed-in account looks after enough groups for a kind of
	 * notice. One about a meeting for field service goes to those who plan
	 * every group's meetings (Coordinator, Service Overseer, Secretary): its
	 * reason is not shown to a Group Overseer's account, which holds the same
	 * capability for its own group. The other kinds ask nothing more.
	 *
	 * @param string $kind Notice kind.
	 */
	public static function covers_kind( string $kind ): bool {
		return self::FIELD_SERVICE !== $kind || Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE );
	}

	/**
	 * Whether the signed-in WordPress user schedules any kind of part.
	 */
	public static function current_user_manages_any(): bool {
		foreach ( array_keys( self::KIND_CAPABILITIES ) as $kind ) {
			if ( self::current_user_manages( $kind ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * This publisher's notices for parts from today on, newest state first.
	 *
	 * The reason is left out: the publisher wrote it and the phone needn't keep it.
	 * `withdrawUntil` is the last day an open notice can be withdrawn (null once
	 * seen); it may already have passed for a part less than a week away.
	 *
	 * @param string $participant_id The device's publisher.
	 * @return array{notices:list<array<string,mixed>>}
	 * @throws \RuntimeException When the notices cannot be read safely.
	 */
	public static function own( string $participant_id ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,kind,assignment_id,occurrence,occurrence_date,created_at,handled_at FROM %i
				 WHERE participant_id = %s AND withdrawn_at IS NULL AND occurrence_date >= %s
				 ORDER BY occurrence_date,created_at,id LIMIT %d',
				Tables::name( 'assignment_notices' ),
				Input::id( $participant_id, 'participantId' ),
				Input::today(),
				self::LIST_LIMIT + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::LIST_LIMIT ) {
			throw new \RuntimeException( 'Your notices could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'            => (string) $row['id'],
				'target'        => self::target_id( $row ),
				'date'          => (string) $row['occurrence_date'],
				'status'        => null === $row['handled_at'] ? 'sent' : 'seen',
				'sentAt'        => self::iso_utc( (string) $row['created_at'] ),
				'withdrawUntil' => null === $row['handled_at'] ? self::last_withdraw_date( (string) $row['occurrence_date'] ) : null,
			);
		}
		return array( 'notices' => $out );
	}

	/**
	 * Which of the phone's Overview parts can take a notice, and until when.
	 *
	 * Every personal, active part from today on is listed; a part whose last day
	 * has passed is too soon and the phone says to contact them directly.
	 *
	 * @param list<array<string,mixed>> $items Overview items (id, type, role, status, occurrenceDate).
	 * @param string                    $today The congregation's date.
	 * @return array<string,array{until:string}> Keyed by Overview item id.
	 */
	public static function overview_targets( array $items, string $today ): array {
		$out = array();
		foreach ( $items as $item ) {
			$id   = (string) ( $item['id'] ?? '' );
			$date = (string) ( $item['occurrenceDate'] ?? '' );
			if ( 'active' !== ( $item['status'] ?? '' ) || $date < $today || null === self::parse_target( $id ) ) {
				continue;
			}
			// The cart is a whole group's duty, not one publisher's.
			if ( 'service' === ( $item['type'] ?? '' ) && Service_Schedule::CART_GROUP === ( $item['role'] ?? '' ) ) {
				continue;
			}
			$until = self::last_notice_date( $date );
			if ( null !== $until ) {
				$out[ $id ] = array( 'until' => $until );
			}
		}
		return $out;
	}

	/**
	 * Which of the phone's field service meetings can take a notice, and until
	 * when: those the publisher conducts, which carry a noticeTarget
	 * (Field_Service_Meetings::overview_for_group()).
	 *
	 * @param array<int,array<string,mixed>> $meetings Overview field service meetings.
	 * @return array<string,array{until:string}> Keyed by noticeTarget.
	 */
	public static function field_service_targets( array $meetings ): array {
		$out = array();
		foreach ( $meetings as $meeting ) {
			$target = $meeting['noticeTarget'] ?? null;
			$until  = is_string( $target ) ? self::last_notice_date( (string) ( $meeting['date'] ?? '' ) ) : null;
			if ( is_string( $target ) && null !== $until ) {
				$out[ $target ] = array( 'until' => $until );
			}
		}
		return $out;
	}

	/**
	 * The kinds of part a viewer schedules, read once.
	 *
	 * @param callable(string): bool $can_manage Whether the viewer schedules a kind of part.
	 * @return list<string>
	 */
	public static function managed_kinds( callable $can_manage ): array {
		return array_values( array_filter( array_keys( self::KIND_CAPABILITIES ), static fn( string $kind ): bool => true === $can_manage( $kind ) ) );
	}

	/**
	 * Open notices for the kinds of part the viewer schedules.
	 *
	 * A notice is open while it is neither withdrawn nor handled and its part
	 * is today or later. It is listed while the publisher who sent it still
	 * holds the part: hidden while someone else has it, and shown again if the
	 * part goes back to them.
	 *
	 * @param callable(string): bool $can_manage Whether the viewer schedules a kind of part.
	 * @return list<array<string,mixed>> Soonest part first.
	 * @throws \RuntimeException When the notices cannot be read safely.
	 */
	public static function open_for( callable $can_manage ): array {
		global $wpdb;
		$kinds = self::managed_kinds( $can_manage );
		if ( array() === $kinds ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per kind.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per kind.
				"SELECT * FROM %i WHERE withdrawn_at IS NULL AND handled_at IS NULL AND occurrence_date >= %s AND kind IN ($placeholders)
				 ORDER BY occurrence_date,created_at,id LIMIT %d",
				Tables::name( 'assignment_notices' ),
				Input::today(),
				...array_merge( $kinds, array( self::LIST_LIMIT + 1 ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::LIST_LIMIT ) {
			throw new \RuntimeException( 'Notices from publishers could not be read safely.' );
		}
		$out = array();
		foreach ( self::with_parts( $rows ) as [ $row, $part, $name, $held ] ) {
			// Someone else holds the part now (or it is gone): hidden while that lasts.
			if ( ! $held ) {
				continue;
			}
			$out[] = array(
				'id'              => (string) $row['id'],
				'kind'            => (string) $row['kind'],
				'target'          => self::target_id( $row ),
				'date'            => (string) $row['occurrence_date'],
				'participantId'   => (string) $row['participant_id'],
				'participantName' => $name,
				'part'            => $part['part'],
				'role'            => $part['role'],
				'reason'          => self::reason( $row ),
				'sentAt'          => self::iso_utc( (string) $row['created_at'] ),
			);
		}
		return $out;
	}

	/**
	 * Some notices by id, as far as they are still open, without the reason.
	 * `held` says whether open_for() lists one now for whoever schedules its
	 * kind of part: not while someone else has the part (or it is gone).
	 *
	 * For the Inbox item that tells the schedulers (Request_Notices), so no
	 * permission is asked here: the caller has decided who may know.
	 *
	 * @param string[] $ids Notice identifiers.
	 * @return array<array-key,array{kind:string,participantId:string,participantName:string,part:string,role:string,date:string,held:bool}> Keyed by id; the part is '' when it is gone.
	 * @throws \RuntimeException When the notices cannot be read safely.
	 */
	public static function open_by_id( array $ids ): array {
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
				"SELECT id,kind,assignment_id,occurrence,occurrence_date,participant_id FROM %i WHERE withdrawn_at IS NULL AND handled_at IS NULL AND occurrence_date >= %s AND id IN ($placeholders)",
				Tables::name( 'assignment_notices' ),
				Input::today(),
				...array_values( $ids )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Notices from publishers could not be read safely.' );
		}
		$out = array();
		foreach ( self::with_parts( $rows ) as [ $row, $part, $name, $held ] ) {
			$out[ (string) $row['id'] ] = array(
				'kind'            => (string) $row['kind'],
				'participantId'   => (string) $row['participant_id'],
				'participantName' => $name,
				'part'            => $part['part'],
				'role'            => $part['role'],
				'date'            => (string) $row['occurrence_date'],
				'held'            => $held,
			);
		}
		return $out;
	}

	/**
	 * Which of some notices are still open, and whether the publisher who sent
	 * each one still holds the part now.
	 *
	 * Lightweight check for Inbox filtering: inspects only current holder IDs
	 * across the assignment tables without joining meeting_parts or
	 * querying participants.
	 *
	 * @param string[] $ids Notice identifiers.
	 * @return array<array-key,bool> Keyed by notice id: true when still held, false while hidden.
	 * @throws \RuntimeException When the notices or parts cannot be read safely.
	 */
	public static function open_held_by_id( array $ids ): array {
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
				"SELECT id,kind,assignment_id,occurrence,participant_id FROM %i WHERE withdrawn_at IS NULL AND handled_at IS NULL AND occurrence_date >= %s AND id IN ($placeholders)",
				Tables::name( 'assignment_notices' ),
				Input::today(),
				...array_values( $ids )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Notices from publishers could not be read safely.' );
		}
		if ( array() === $rows ) {
			return array();
		}
		$holders = self::part_holders( $rows );
		$out     = array();
		foreach ( $rows as $row ) {
			$holder                     = (string) $row['participant_id'];
			$out[ (string) $row['id'] ] = ( $holders[ self::target_id( $row ) ] ?? '' ) === $holder;
		}
		return $out;
	}

	/**
	 * The open notices about one public talk, as open_by_id() gives them.
	 *
	 * @param string $talk_id Talk identifier.
	 * @param string $date    The talk's date, which its notices carry.
	 * @return array<array-key,array{kind:string,participantId:string,participantName:string,part:string,role:string,date:string,held:bool}> Keyed by id.
	 * @throws \RuntimeException When the notices cannot be read safely.
	 */
	public static function open_for_talk( string $talk_id, string $date ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE occurrence_date = %s AND kind = 'public_talk' AND assignment_id = %s AND withdrawn_at IS NULL AND handled_at IS NULL",
				Tables::name( 'assignment_notices' ),
				$date,
				$talk_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Notices from publishers could not be read safely.' );
		}
		return self::open_by_id( array_map( 'strval', array_column( $rows, 'id' ) ) );
	}

	/**
	 * Some notices with their part, their publisher's name and whether that
	 * publisher still has the part. While someone else has it, or it is gone,
	 * the notice is hidden from the schedulers; it shows again if the part
	 * goes back.
	 *
	 * @param list<array<string,mixed>> $rows Notice rows.
	 * @return list<array{array<string,mixed>,array{participantId:string,part:string,role:string},string,bool}> Row, part (all '' when it is gone), name and whether it is still held.
	 * @throws \RuntimeException When the parts or names cannot be read safely.
	 */
	private static function with_parts( array $rows ): array {
		if ( array() === $rows ) {
			return array();
		}
		$parts = self::part_details( $rows );
		$names = self::participant_names( array_values( array_unique( array_map( static fn( array $row ): string => (string) $row['participant_id'], $rows ) ) ) );
		$out   = array();
		foreach ( $rows as $row ) {
			$holder = (string) $row['participant_id'];
			$part   = $parts[ self::target_id( $row ) ] ?? array(
				'participantId' => '',
				'part'          => '',
				'role'          => '',
			);
			$out[]  = array( $row, $part, $names[ $holder ] ?? 'Unnamed publisher', $holder === $part['participantId'] );
		}
		return $out;
	}

	/**
	 * Notices marked handled in the last two weeks, for the kinds of part the
	 * viewer schedules, most recently handled first.
	 *
	 * They are history, so they are listed whoever holds the part now: once a
	 * notice is handled the part has usually gone to someone else. The reason
	 * is left out once a notice is handled, and so are notices the publisher
	 * withdrew, which were never handled.
	 *
	 * @param callable(string): bool $can_manage Whether the viewer schedules a kind of part.
	 * @return list<array<string,mixed>> At most 50.
	 * @throws \RuntimeException When the notices cannot be read safely.
	 */
	public static function recently_handled_for( callable $can_manage ): array {
		global $wpdb;
		$kinds = self::managed_kinds( $can_manage );
		if ( array() === $kinds ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		$since        = gmdate( 'Y-m-d H:i:s', time() - self::HANDLED_HISTORY_DAYS * DAY_IN_SECONDS );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per kind.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per kind.
				"SELECT id,kind,assignment_id,occurrence,occurrence_date,participant_id,created_at,handled_at,handled_by FROM %i WHERE handled_at IS NOT NULL AND handled_at >= %s AND kind IN ($placeholders)
				 ORDER BY handled_at DESC,id LIMIT %d",
				Tables::name( 'assignment_notices' ),
				$since,
				...array_merge( $kinds, array( self::HANDLED_LIST_LIMIT ) )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Handled notices could not be read safely.' );
		}
		if ( array() === $rows ) {
			return array();
		}
		$rows     = array_slice( $rows, 0, self::HANDLED_LIST_LIMIT );
		$parts    = self::part_details( $rows );
		$names    = self::participant_names( array_values( array_unique( array_map( static fn( array $row ): string => (string) $row['participant_id'], $rows ) ) ) );
		$handlers = User_Display_Names::by_ids( array_map( static fn( array $row ): int => (int) ( $row['handled_by'] ?? 0 ), $rows ) );
		$out      = array();
		foreach ( $rows as $row ) {
			$part  = $parts[ self::target_id( $row ) ] ?? null;
			$out[] = array(
				'id'              => (string) $row['id'],
				'kind'            => (string) $row['kind'],
				'target'          => self::target_id( $row ),
				'date'            => (string) $row['occurrence_date'],
				'participantId'   => (string) $row['participant_id'],
				'participantName' => $names[ (string) $row['participant_id'] ] ?? 'Unnamed publisher',
				// A part removed since then keeps no title; the app names its kind instead.
				'part'            => null === $part ? '' : $part['part'],
				'role'            => null === $part ? '' : $part['role'],
				'sentAt'          => self::iso_utc( (string) $row['created_at'] ),
				'handledAt'       => self::iso_utc( (string) $row['handled_at'] ),
				'handledByName'   => $handlers[ (int) ( $row['handled_by'] ?? 0 ) ] ?? null,
			);
		}
		return $out;
	}

	/**
	 * Drop every notice a deleted publisher sent.
	 *
	 * Runs inside the caller's transaction.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @throws \RuntimeException When the notices cannot be removed.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		Db::clear_error();
		$deleted = $wpdb->delete( Tables::name( 'assignment_notices' ), array( 'participant_id' => $participant_id ), array( '%s' ) );
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'The notices could not be removed.' );
		}
	}

	/**
	 * Move a public talk's notices to the talk's new date.
	 *
	 * Notices are listed, and later deleted, by the day of their part, so they
	 * follow the talk when its date changes: an open one stays open on the new
	 * date. Every notice for a talk carries the talk's date, so the old date
	 * finds them through the open_by_date index, and the update locks only
	 * that day's talk notices, not the whole table. Runs inside the caller's
	 * transaction, which has the talk locked. An Inbox item about one that
	 * nobody has read yet gets the new day once that transaction commits.
	 *
	 * @param string $talk_id  Talk identifier.
	 * @param string $old_date The talk's date before the change.
	 * @param string $date     The talk's new date.
	 * @throws \RuntimeException When the notices cannot be moved.
	 */
	public static function move_with_talk( string $talk_id, string $old_date, string $date ): void {
		global $wpdb;
		Db::clear_error();
		$moved = $wpdb->update(
			Tables::name( 'assignment_notices' ),
			array( 'occurrence_date' => $date ),
			array(
				'occurrence_date' => $old_date,
				'kind'            => 'public_talk',
				'assignment_id'   => $talk_id,
			),
			array( '%s' ),
			array( '%s', '%s', '%s' )
		);
		if ( false === $moved || Db::has_error() ) {
			throw new \RuntimeException( 'The talk’s notices could not be moved to its new date.' );
		}
		Request_Notices::talk_moved( $talk_id, $date );
	}

	/**
	 * Delete notices, with their reasons, 30 days after the part.
	 *
	 * @throws \RuntimeException When the cleanup query fails.
	 */
	public static function purge_retention(): void {
		global $wpdb;
		$cutoff = current_datetime()->modify( '-' . self::RETENTION_DAYS . ' days' )->format( 'Y-m-d' );
		Db::clear_error();
		$wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE occurrence_date < %s', Tables::name( 'assignment_notices' ), $cutoff )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Old notices could not be removed.' );
		}
	}

	/**
	 * The last day a notice for a part on this date can be sent.
	 *
	 * @param string $date Part date.
	 */
	public static function last_notice_date( string $date ): ?string {
		return self::days_before( $date, self::MIN_DAYS_NOTICE );
	}

	/**
	 * The last day a notice for a part on this date can be withdrawn.
	 *
	 * @param string $date Part date.
	 */
	public static function last_withdraw_date( string $date ): ?string {
		return self::days_before( $date, self::MIN_DAYS_WITHDRAW );
	}

	/**
	 * Parse one Overview item id into the part it names.
	 *
	 * @param mixed $value Candidate target.
	 * @return array{kind:string,assignmentId:string,occurrence:string}|null
	 */
	public static function parse_target( mixed $value ): ?array {
		if ( is_string( $value ) && 1 === preg_match( self::FIELD_SERVICE_TARGET_PATTERN, $value, $match ) ) {
			// days_before() is null for a day that does not exist.
			return null === self::days_before( $match[2], 0 )
				? null
				: array(
					'kind'         => self::FIELD_SERVICE,
					'assignmentId' => $match[1],
					'occurrence'   => $match[2],
				);
		}
		if ( ! is_string( $value ) || 1 !== preg_match( self::TARGET_PATTERN, $value, $match ) ) {
			return null;
		}
		$suffix = $match[3] ?? '';
		$kind   = match ( $match[1] ) {
			'meeting' => 'midweek',
			'support' => 'support',
			'service' => 'service',
			default   => 'public_talk',
		};
		$valid = match ( $kind ) {
			'support'     => in_array( $suffix, array( 'midweek', 'weekend' ), true ),
			// The conductor belongs to a weekend, not to a talk: his id is its date.
			'public_talk' => isset( self::TALK_ROLE_COLUMNS[ $suffix ] )
				|| ( Watchtower_Conductors::ROLE === $suffix && null !== self::days_before( $match[2], 0 ) ),
			default       => '' === $suffix,
		};
		return $valid
			? array(
				'kind'         => $kind,
				'assignmentId' => $match[2],
				'occurrence'   => $suffix,
			)
			: null;
	}

	/**
	 * The earliest part date a notice sent today may name.
	 *
	 * @param string $today The congregation's date.
	 */
	private static function earliest_date( string $today ): string {
		return ( new \DateTimeImmutable( $today, new \DateTimeZone( 'UTC' ) ) )->modify( '+' . self::MIN_DAYS_NOTICE . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * The earliest part date whose notice can be withdrawn today.
	 *
	 * @param string $today The congregation's date.
	 */
	private static function earliest_withdraw_date( string $today ): string {
		return ( new \DateTimeImmutable( $today, new \DateTimeZone( 'UTC' ) ) )->modify( '+' . self::MIN_DAYS_WITHDRAW . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * A date some days before a part date, or null when that isn't a real date.
	 *
	 * @param string $date Part date.
	 * @param int    $days Days before it.
	 */
	private static function days_before( string $date, int $days ): ?string {
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			return null;
		}
		return $day->modify( '-' . $days . ' days' )->format( 'Y-m-d' );
	}

	/** The refusal for a part too soon to tell them in the app, worded from MIN_DAYS_NOTICE. */
	private static function too_late_message(): string {
		return sprintf(
			'This part is too soon to tell them in the app: it needs more than %d days’ notice. Please contact them directly.',
			self::MIN_DAYS_NOTICE - 1
		);
	}

	/**
	 * The refusal for a notice too near its part to withdraw in the app, worded
	 * from MIN_DAYS_WITHDRAW. It names no button, so it reads right in apps that
	 * still say "Withdraw" and in those that say "I can do it after all".
	 */
	private static function too_late_to_withdraw_message(): string {
		return sprintf(
			'This part is less than %d days away, so your notice can’t be taken back in the app. If you can do it after all, please tell whoever schedules it directly.',
			self::MIN_DAYS_WITHDRAW
		);
	}

	/**
	 * The optional reason as plain text, kept the way congregation messages
	 * are: line breaks made uniform and invisible characters removed, nothing
	 * else changed, so "can't" and "<" reach the scheduler as typed. The length
	 * is counted on that text.
	 *
	 * @param mixed $value Untrusted reason.
	 * @throws Domain_Error When the reason isn't text or is too long.
	 */
	private static function reason_text( mixed $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( ! is_string( $value ) ) {
			throw new Domain_Error( 'reason must be text.' );
		}
		$reason = Announcements::plain_text( $value, true );
		if ( mb_strlen( $reason, 'UTF-8' ) > self::MAX_REASON_LENGTH ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( 'The reason can be at most %d characters.', self::MAX_REASON_LENGTH ), 400, 'notice_reason_too_long' );
		}
		return $reason;
	}

	/**
	 * The stored form of a reason: encrypted for that notice, or null when empty.
	 *
	 * @param string $reason    Plain-text reason.
	 * @param string $notice_id Notice identifier.
	 */
	private static function encrypted_reason( string $reason, string $notice_id ): ?string {
		return '' === $reason ? null : Security::encrypt_json( array( 'reason' => $reason ), 'assignment_notice.reason', $notice_id, null );
	}

	/**
	 * The Overview item id of a stored notice.
	 *
	 * @param array<string,mixed> $row Notice row.
	 */
	private static function target_id( array $row ): string {
		$prefix = match ( (string) $row['kind'] ) {
			'midweek'           => 'meeting',
			'support'           => 'support',
			'service'           => 'service',
			self::FIELD_SERVICE => 'fsm',
			default             => 'talk',
		};
		$suffix = (string) $row['occurrence'];
		return $prefix . ':' . (string) $row['assignment_id'] . ( '' === $suffix ? '' : ':' . $suffix );
	}

	/**
	 * Lock one notice row.
	 *
	 * @param string $notice_id Notice identifier.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the notice cannot be read safely.
	 */
	private static function locked_row( string $notice_id ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'assignment_notices' ), $notice_id ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The notice could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * This publisher's open notice for one part occurrence, if any.
	 *
	 * @param string                                                   $participant_id Publisher identifier.
	 * @param array{kind:string,assignmentId:string,occurrence:string} $target         Part occurrence.
	 * @throws \RuntimeException When the notices cannot be read safely.
	 */
	private static function open_notice_id( string $participant_id, array $target ): ?string {
		global $wpdb;
		Db::clear_error();
		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE participant_id = %s AND kind = %s AND assignment_id = %s AND occurrence = %s
				 AND withdrawn_at IS NULL AND handled_at IS NULL LIMIT 1 FOR UPDATE',
				Tables::name( 'assignment_notices' ),
				$participant_id,
				$target['kind'],
				$target['assignmentId'],
				$target['occurrence']
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The notices could not be read safely.' );
		}
		return null === $id ? null : (string) $id;
	}

	/**
	 * This publisher's latest withdrawn notice for one part occurrence that no
	 * scheduler has handled, to send again instead of adding a row.
	 *
	 * @param string                                                   $participant_id Publisher identifier.
	 * @param array{kind:string,assignmentId:string,occurrence:string} $target         Part occurrence.
	 * @throws \RuntimeException When the notices cannot be read safely.
	 */
	private static function withdrawn_notice_id( string $participant_id, array $target ): ?string {
		global $wpdb;
		Db::clear_error();
		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE participant_id = %s AND kind = %s AND assignment_id = %s AND occurrence = %s
				 AND withdrawn_at IS NOT NULL AND handled_at IS NULL ORDER BY withdrawn_at DESC,BINARY id LIMIT 1 FOR UPDATE',
				Tables::name( 'assignment_notices' ),
				$participant_id,
				$target['kind'],
				$target['assignmentId'],
				$target['occurrence']
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The notices could not be read safely.' );
		}
		return null === $id ? null : (string) $id;
	}

	/**
	 * Check that the publisher holds the part and find the day it is on. One
	 * that waits to be published is not his: he does not know of it.
	 *
	 * @param string                                                   $participant_id Publisher identifier.
	 * @param array{kind:string,assignmentId:string,occurrence:string} $target         Part occurrence.
	 * @return array{date:string}
	 * @throws Domain_Error When the part isn't this publisher's or its meeting was cancelled.
	 * @throws \RuntimeException When the part cannot be read safely.
	 */
	private static function own_part( string $participant_id, array $target ): array {
		global $wpdb;
		if ( self::FIELD_SERVICE === $target['kind'] ) {
			return self::own_field_service_meeting( $participant_id, $target );
		}
		if ( Watchtower_Conductors::ROLE === $target['occurrence'] ) {
			if ( ! in_array( $participant_id, self::conductors( array( $target['assignmentId'] ), false ), true ) ) {
				throw new Domain_Error( 'This part is no longer yours. Refresh to see your parts.', 404, 'notice_part_not_found' );
			}
			return array( 'date' => $target['assignmentId'] );
		}
		$id = $target['assignmentId'];
		Db::clear_error();
		switch ( $target['kind'] ) {
			case 'midweek':
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT a.participant_id,a.is_draft,w.id AS week_id,w.week_date,w.month,w.year FROM %i a
						 INNER JOIN %i p ON p.id = a.meeting_part_id INNER JOIN %i w ON w.id = p.meeting_week_id
						 WHERE a.id = %s FOR UPDATE',
						Tables::name( 'assignments' ),
						Tables::name( 'meeting_parts' ),
						Tables::name( 'meeting_weeks' ),
						$id
					),
					ARRAY_A
				);
				break;
			case 'support':
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT a.participant_id,a.role,a.is_draft,w.id AS week_id,w.week_date,w.month,w.year FROM %i a
						 INNER JOIN %i w ON w.id = a.meeting_week_id WHERE a.id = %s FOR UPDATE',
						Tables::name( 'support_assignments' ),
						Tables::name( 'meeting_weeks' ),
						$id
					),
					ARRAY_A
				);
				break;
			case 'service':
				$row = $wpdb->get_row(
					$wpdb->prepare( 'SELECT participant_id,kind,assignment_date,is_draft FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'service_schedule_assignments' ), $id ),
					ARRAY_A
				);
				break;
			default:
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT date,status,draft_roles,speaker_participant_id,chairman_participant_id,watchtower_reader_participant_id,opening_prayer_participant_id,closing_prayer_participant_id FROM %i WHERE id = %s FOR UPDATE',
						Tables::name( 'public_talks' ),
						$id
					),
					ARRAY_A
				);
		}
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The part could not be read safely.' );
		}
		$waits = 'public_talk' === $target['kind']
			? in_array( $target['occurrence'], explode( ',', (string) ( $row['draft_roles'] ?? '' ) ), true )
			: ! empty( $row['is_draft'] );
		if ( ! is_array( $row ) || $waits ) {
			throw new Domain_Error( 'This part is no longer yours. Refresh to see your parts.', 404, 'notice_part_not_found' );
		}
		switch ( $target['kind'] ) {
			case 'midweek':
			case 'support':
				$holder = (string) $row['participant_id'];
				if ( 'support' === $target['kind'] && ! Support_Roles::applies_to( (string) $row['role'], $target['occurrence'] ) ) {
					throw new Domain_Error( 'This part is no longer yours. Refresh to see your parts.', 404, 'notice_part_not_found' );
				}
				$calendar = self::week_calendar( $row );
				$weekend  = 'support' === $target['kind'] && 'weekend' === $target['occurrence'];
				if ( $participant_id === $holder && $calendar[ $weekend ? 'weekendCancelled' : 'midweekCancelled' ] ) {
					throw new Domain_Error( 'This meeting was cancelled, so there is nothing to tell them.', 409, 'notice_part_cancelled' );
				}
				$date = $weekend ? $calendar['weekend'] : $calendar['effectiveMeeting'];
				break;
			case 'service':
				$holder = (string) ( $row['participant_id'] ?? '' );
				if ( Service_Schedule::CART_GROUP === (string) $row['kind'] ) {
					throw new Domain_Error( 'This part is no longer yours. Refresh to see your parts.', 404, 'notice_part_not_found' );
				}
				$date = (string) $row['assignment_date'];
				break;
			default:
				$holder = (string) ( $row[ self::TALK_ROLE_COLUMNS[ $target['occurrence'] ] ] ?? '' );
				if (
					$participant_id === $holder
					&& ( 'cancelled' === (string) $row['status'] || array() !== Public_Talks::dates_without_meeting( array( (string) $row['date'] ) ) )
				) {
					throw new Domain_Error( 'This meeting was cancelled, so there is nothing to tell them.', 409, 'notice_part_cancelled' );
				}
				$date = (string) $row['date'];
				if ( $participant_id === $holder && 'speaker' === $target['occurrence'] && array() !== Weekend_Meetings::talks_not_held( array( array( 'id' => $id ) + $row ) ) ) {
					throw new Domain_Error( 'The circuit overseer gives the talk on that weekend, so there is nothing to tell them.', 409, 'notice_part_cancelled' );
				}
		}
		if ( $participant_id !== $holder || ! is_string( $date ) || '' === $date ) {
			throw new Domain_Error( 'This part is no longer yours. Refresh to see your parts.', 404, 'notice_part_not_found' );
		}
		return array( 'date' => $date );
	}

	/**
	 * Check that the publisher conducts a meeting for field service. Only the
	 * days the phone's Overview lists are read, so a date far away is refused
	 * without looking for it.
	 *
	 * @param string                                                   $participant_id Publisher identifier.
	 * @param array{kind:string,assignmentId:string,occurrence:string} $target         The meeting.
	 * @return array{date:string}
	 * @throws Domain_Error When he does not conduct it, or it was cancelled.
	 */
	private static function own_field_service_meeting( string $participant_id, array $target ): array {
		$date = $target['occurrence'];
		$last = ( new \DateTimeImmutable( Input::today(), new \DateTimeZone( 'UTC' ) ) )->modify( '+' . ( Field_Service_Meetings::OVERVIEW_DAYS - 1 ) . ' days' )->format( 'Y-m-d' );
		$part = $date > $last || $date < Input::today()
			? null
			: ( Field_Service_Meetings::conductors_between( $date, $date )[ 'fsm:' . $target['assignmentId'] . ':' . $date ] ?? null );
		if ( null === $part || $participant_id !== $part['participantId'] ) {
			throw new Domain_Error( 'This part is no longer yours. Refresh to see your parts.', 404, 'notice_part_not_found' );
		}
		if ( $part['cancelled'] ) {
			throw new Domain_Error( 'This meeting was cancelled, so there is nothing to tell them.', 409, 'notice_part_cancelled' );
		}
		return array( 'date' => $date );
	}

	/**
	 * Who conducts each meeting for field service some notices name, keyed by
	 * target: nobody ('') for a cancelled one, and no entry for one that is gone.
	 *
	 * @param string[] $dates The meetings' dates, at least one.
	 * @phpstan-param non-empty-list<string> $dates
	 * @return array<string,array{participantId:string,cancelled:bool,groupId:int,startTime:string}>
	 */
	private static function field_service_parts( array $dates ): array {
		return array_map(
			static fn( array $part ): array => array( 'participantId' => $part['cancelled'] ? '' : $part['participantId'] ) + $part,
			Field_Service_Meetings::conductors_between( min( $dates ), max( $dates ) )
		);
	}

	/**
	 * The dates of the notices about meetings for field service.
	 *
	 * @param array<int,array<string,mixed>> $rows Notice rows.
	 * @return list<string>
	 */
	private static function field_service_dates( array $rows ): array {
		$dates = array();
		foreach ( $rows as $row ) {
			if ( self::FIELD_SERVICE === (string) $row['kind'] ) {
				$dates[] = (string) $row['occurrence'];
			}
		}
		return $dates;
	}

	/**
	 * The event-aware dates of one assigned meeting week.
	 *
	 * @param array<string,mixed> $week Meeting-week row.
	 * @return array{midweekCancelled:bool,weekendCancelled:bool,effectiveMeeting:string|null,weekend:string|null}
	 * @throws \RuntimeException When the week cannot be resolved.
	 */
	private static function week_calendar( array $week ): array {
		$dates = Support_Digests::resolved_dates( $week );
		if ( null === $dates ) {
			throw new \RuntimeException( 'An assigned meeting week could not be resolved.' );
		}
		$state = Support_Digests::operational_week_states( array( 'week' => $dates ) )['week'];
		return array(
			'midweekCancelled' => true === ( $state['midweekCancelled'] ?? false ),
			'weekendCancelled' => true === ( $state['weekendCancelled'] ?? false ),
			'effectiveMeeting' => is_string( $state['effectiveMeeting'] ?? null ) ? $state['effectiveMeeting'] : null,
			'weekend'          => is_string( $state['weekend'] ?? null ) ? $state['weekend'] : null,
		);
	}

	/**
	 * Who holds each noticed part now, and how to describe it.
	 *
	 * @param list<array<string,mixed>> $rows Notice rows.
	 * @return array<string,array{participantId:string,part:string,role:string}> Keyed by target.
	 * @throws \RuntimeException When the parts cannot be read safely.
	 */
	private static function part_details( array $rows ): array {
		$out = array();
		foreach ( self::conductors( self::conductor_dates( $rows ), true ) as $date => $participant_id ) {
			$out[ 'talk:' . $date . ':' . Watchtower_Conductors::ROLE ] = array(
				'participantId' => $participant_id,
				'part'          => 'Watchtower study',
				'role'          => 'Conductor',
			);
		}
		$ids = array();
		foreach ( $rows as $row ) {
			if ( Watchtower_Conductors::ROLE !== (string) ( $row['occurrence'] ?? '' ) ) {
				$ids[ (string) $row['kind'] ][ (string) $row['assignment_id'] ] = true;
			}
		}
		foreach ( self::rows_by_id( 'midweek', array_keys( $ids['midweek'] ?? array() ) ) as $id => $part ) {
			$out[ 'meeting:' . $id ] = array(
				'participantId' => (string) $part['participant_id'],
				'part'          => Schedule::assignment_title( (string) $part['role'], (string) $part['title'] ),
				'role'          => self::midweek_role_label( (string) $part['role'] ),
			);
		}
		foreach ( self::rows_by_id( 'support', array_keys( $ids['support'] ?? array() ) ) as $id => $part ) {
			$definition = Support_Roles::definition( (string) $part['role'] );
			$label      = null === $definition ? (string) $part['role'] : (string) $definition['label'];
			foreach ( array( 'midweek', 'weekend' ) as $occurrence ) {
				$out[ 'support:' . $id . ':' . $occurrence ] = array(
					'participantId' => (string) $part['participant_id'],
					'part'          => $label,
					'role'          => '',
				);
			}
		}
		$service_kinds = Congregation_Profile::service_schedule_kinds();
		foreach ( self::rows_by_id( 'service', array_keys( $ids['service'] ?? array() ) ) as $id => $part ) {
			$kind                    = (string) $part['kind'];
			$out[ 'service:' . $id ] = array(
				'participantId' => Service_Schedule::CART_GROUP === $kind ? '' : (string) ( $part['participant_id'] ?? '' ),
				'part'          => is_array( $service_kinds[ $kind ] ?? null ) ? (string) ( $service_kinds[ $kind ]['label'] ?? $kind ) : $kind,
				'role'          => '',
			);
		}
		foreach ( self::rows_by_id( 'public_talk', array_keys( $ids['public_talk'] ?? array() ) ) as $id => $talk ) {
			$title = trim( (string) ( $talk['title'] ?? '' ) );
			if ( null !== $talk['talk_number'] && '' !== (string) $talk['talk_number'] ) {
				$title = trim( 'No. ' . (string) $talk['talk_number'] . ' ' . $title );
			}
			foreach ( self::TALK_ROLE_COLUMNS as $role => $column ) {
				$out[ 'talk:' . $id . ':' . $role ] = array(
					'participantId' => 'cancelled' === (string) $talk['status'] ? '' : (string) ( $talk[ $column ] ?? '' ),
					'part'          => '' === $title ? 'Public talk' : $title,
					'role'          => self::talk_role_label( $role ),
				);
			}
		}
		$dates  = self::field_service_dates( $rows );
		$wanted = array_fill_keys( array_map( array( self::class, 'target_id' ), $rows ), true );
		foreach ( array() === $dates ? array() : self::field_service_parts( $dates ) as $target => $part ) {
			if ( isset( $wanted[ $target ] ) ) {
				$out[ $target ] = array(
					'participantId' => $part['participantId'],
					'part'          => Field_Service_Meetings::notice_label( $part['groupId'], $part['startTime'] ),
					'role'          => '',
				);
			}
		}
		return $out;
	}

	/**
	 * Who holds each noticed part now, without titles, roles, or publisher names.
	 *
	 * @param array<int,array<string,mixed>> $rows Notice rows.
	 * @return array<string,string> Current holder participant id keyed by target.
	 * @throws \RuntimeException When the parts cannot be read safely.
	 */
	private static function part_holders( array $rows ): array {
		$out = array();
		foreach ( self::conductors( self::conductor_dates( $rows ), true ) as $date => $participant_id ) {
			$out[ 'talk:' . $date . ':' . Watchtower_Conductors::ROLE ] = $participant_id;
		}
		$ids = array();
		foreach ( $rows as $row ) {
			if ( Watchtower_Conductors::ROLE !== (string) ( $row['occurrence'] ?? '' ) ) {
				$ids[ (string) $row['kind'] ][ (string) $row['assignment_id'] ] = true;
			}
		}
		foreach ( self::holder_rows_by_id( 'midweek', array_keys( $ids['midweek'] ?? array() ) ) as $id => $part ) {
			$out[ 'meeting:' . $id ] = (string) $part['participant_id'];
		}
		foreach ( self::holder_rows_by_id( 'support', array_keys( $ids['support'] ?? array() ) ) as $id => $part ) {
			foreach ( array( 'midweek', 'weekend' ) as $occurrence ) {
				$out[ 'support:' . $id . ':' . $occurrence ] = (string) $part['participant_id'];
			}
		}
		foreach ( self::holder_rows_by_id( 'service', array_keys( $ids['service'] ?? array() ) ) as $id => $part ) {
			$out[ 'service:' . $id ] = Service_Schedule::CART_GROUP === (string) $part['kind']
				? ''
				: (string) ( $part['participant_id'] ?? '' );
		}
		foreach ( self::holder_rows_by_id( 'public_talk', array_keys( $ids['public_talk'] ?? array() ) ) as $id => $talk ) {
			$cancelled = 'cancelled' === (string) $talk['status'];
			foreach ( self::TALK_ROLE_COLUMNS as $role => $column ) {
				$out[ 'talk:' . $id . ':' . $role ] = $cancelled ? '' : (string) ( $talk[ $column ] ?? '' );
			}
		}
		$dates = self::field_service_dates( $rows );
		foreach ( array() === $dates ? array() : self::field_service_parts( $dates ) as $target => $part ) {
			$out[ $target ] = $part['participantId'];
		}
		return $out;
	}

	/**
	 * The weekends whose conductor some notices are about.
	 *
	 * @param array<int,array<string,mixed>> $rows Notice rows.
	 * @return list<string>
	 */
	private static function conductor_dates( array $rows ): array {
		return array_map(
			static fn( array $row ): string => (string) $row['assignment_id'],
			array_values( array_filter( $rows, static fn( array $row ): bool => 'public_talk' === (string) $row['kind'] && Watchtower_Conductors::ROLE === (string) ( $row['occurrence'] ?? '' ) ) )
		);
	}

	/**
	 * Who conducts the Watchtower study on some weekends.
	 *
	 * @param string[] $dates       Weekend meeting dates.
	 * @param bool     $with_drafts Whether a choice that waits to be published counts, as it does for the schedulers.
	 * @return array<string,string> Publisher by date; a weekend without a conductor is left out.
	 */
	private static function conductors( array $dates, bool $with_drafts ): array {
		return array_filter( array_map( static fn( array $conductor ): string => (string) $conductor['participantId'], Watchtower_Conductors::for_dates( $dates, true, $with_drafts ) ) );
	}

	/**
	 * Read only the holder columns of one kind of part by id.
	 *
	 * @param string   $kind Notice kind.
	 * @param string[] $ids  Assignment or talk identifiers.
	 * @return array<string,array<string,mixed>> Keyed by id.
	 * @throws \RuntimeException When the parts cannot be read safely.
	 */
	private static function holder_rows_by_id( string $kind, array $ids ): array {
		global $wpdb;
		if ( array() === $ids ) {
			return array();
		}
		$placeholders      = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		[ $query, $table ] = match ( $kind ) {
			'midweek' => array(
				"SELECT id,participant_id FROM %i WHERE id IN ($placeholders)",
				Tables::name( 'assignments' ),
			),
			'support' => array(
				"SELECT id,participant_id FROM %i WHERE id IN ($placeholders)",
				Tables::name( 'support_assignments' ),
			),
			'service' => array(
				"SELECT id,participant_id,kind FROM %i WHERE id IN ($placeholders)",
				Tables::name( 'service_schedule_assignments' ),
			),
			default => array(
				"SELECT id,status,speaker_participant_id,chairman_participant_id,watchtower_reader_participant_id,opening_prayer_participant_id,closing_prayer_participant_id FROM %i WHERE id IN ($placeholders)",
				Tables::name( 'public_talks' ),
			),
		};
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed query with one %i table and one %s per id.
		$rows = $wpdb->get_results( $wpdb->prepare( $query, $table, ...$ids ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The noticed parts could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Read the parts of one kind by id.
	 *
	 * @param string   $kind Notice kind.
	 * @param string[] $ids  Assignment or talk identifiers.
	 * @return array<string,array<string,mixed>> Keyed by id.
	 * @throws \RuntimeException When the parts cannot be read safely.
	 */
	private static function rows_by_id( string $kind, array $ids ): array {
		global $wpdb;
		if ( array() === $ids ) {
			return array();
		}
		$placeholders       = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		[ $query, $tables ] = match ( $kind ) {
			'midweek' => array(
				"SELECT a.id,a.participant_id,a.role,p.title FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE a.id IN ($placeholders)",
				array( Tables::name( 'assignments' ), Tables::name( 'meeting_parts' ) ),
			),
			'support' => array(
				"SELECT id,participant_id,role FROM %i WHERE id IN ($placeholders)",
				array( Tables::name( 'support_assignments' ) ),
			),
			'service' => array(
				"SELECT id,participant_id,kind FROM %i WHERE id IN ($placeholders)",
				array( Tables::name( 'service_schedule_assignments' ) ),
			),
			default => array(
				"SELECT id,title,talk_number,status,speaker_participant_id,chairman_participant_id,watchtower_reader_participant_id,opening_prayer_participant_id,closing_prayer_participant_id FROM %i WHERE id IN ($placeholders)",
				array( Tables::name( 'public_talks' ) ),
			),
		};
		Db::clear_error();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Each fixed query has one %i per table and one %s per id.
		$rows = $wpdb->get_results( $wpdb->prepare( $query, ...array_merge( $tables, $ids ) ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The noticed parts could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Publishers' names by id.
	 *
	 * @param string[] $ids Participant identifiers.
	 * @return array<string,string>
	 * @throws \RuntimeException When the names cannot be read safely.
	 */
	private static function participant_names( array $ids ): array {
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
				"SELECT id,first_name,last_name FROM %i WHERE id IN ($placeholders)",
				Tables::name( 'participants' ),
				...$ids
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Publisher names could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$name                       = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
			$out[ (string) $row['id'] ] = '' === $name ? 'Unnamed publisher' : $name;
		}
		return $out;
	}

	/**
	 * Decrypt a notice's reason; an unreadable one shows as empty.
	 *
	 * @param array<string,mixed> $row Notice row.
	 */
	private static function reason( array $row ): string {
		$envelope = (string) ( $row['reason_encrypted'] ?? '' );
		if ( '' === $envelope ) {
			return '';
		}
		try {
			$payload = Security::decrypt_json( $envelope, 'assignment_notice.reason', (string) $row['id'], null );
		} catch ( \Throwable ) {
			return '';
		}
		return is_string( $payload['reason'] ?? null ) ? $payload['reason'] : '';
	}

	/**
	 * A stored UTC time as ISO 8601.
	 *
	 * @param string $value Database datetime in UTC.
	 */
	private static function iso_utc( string $value ): string {
		$time = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return false === $time ? $value : $time->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Plain-language midweek role.
	 *
	 * @param string $role Stored role.
	 */
	private static function midweek_role_label( string $role ): string {
		return match ( $role ) {
			'speaker' => 'Speaker',
			'student' => 'Student',
			'assistant' => 'Assistant',
			'reader' => 'Reader',
			'conductor' => 'Conductor',
			'chairman' => 'Chairman',
			// Schedule::assignment_title() has already named the part after the role.
			'counselor' => '',
			'prayer' => 'Prayer',
			default => $role,
		};
	}

	/**
	 * Plain-language public-talk role.
	 *
	 * @param string $role Stored role.
	 */
	private static function talk_role_label( string $role ): string {
		return match ( $role ) {
			'speaker' => 'Speaker',
			'chairman' => 'Chairman',
			'watchtower_reader' => 'Watchtower reader',
			'opening_prayer' => 'Opening prayer',
			'closing_prayer' => 'Closing prayer',
			default => $role,
		};
	}
}
