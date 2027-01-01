<?php
/**
 * Personal notification inbox for participants and group leaders.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Web_Push;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encrypted, participant-scoped inbox notifications for assignment changes,
 * field-service report submissions, auxiliary pioneer applications, territory
 * card reminders and requests waiting for an answer.
 *
 * Recording methods never throw: a notification failure must never abort or
 * roll back the domain write that triggered it, and unit tests running with
 * partial $wpdb mocks degrade to a no-op when the notifications table is
 * absent.
 */
final class Notifications {
	/** A publisher said they can't do a part. */
	public const PUBLISHER_REQUEST = 'publisher_request';
	/** A group or a publisher asked for a territory card. */
	public const TERRITORY_REQUEST = 'territory_request';
	/** An elder wrote a notice that waits for the Coordinator or Secretary. */
	public const NOTICE_PROPOSAL        = 'notice_proposal';
	public const SCHEDULE_DRAFT         = 'schedule_draft';
	public const EMERGENCY_INFO_REQUEST = 'emergency_info_request';
	/** A task card's main assignee asked for helpers. */
	public const MAINTENANCE_HELPER_REQUEST = 'maintenance_helper_request';

	public const KINDS = array(
		'report_submitted',
		'report_reminder_nudge',
		'assignment_assigned',
		'assignment_removed',
		'assignment_moved',
		// Auxiliary pioneer applications (since plugin 0.1.240): one waiting for
		// an answer, and the answer the applicant gets.
		'auxiliary_pioneer_application',
		'auxiliary_pioneer_approved',
		'auxiliary_pioneer_declined',
		// Personal territory card reminders (since plugin 0.1.290): 90-day due soon
		// and 120-day overdue notices for the publisher and Territory Servant.
		'territory_due_soon',
		'territory_overdue',
		// The holder of a personal card is no longer a current publisher.
		'territory_holder_left',
		// A request waiting for an answer, for the people who can answer it
		// (since plugin 0.1.297; see Request_Notices).
		self::PUBLISHER_REQUEST,
		self::TERRITORY_REQUEST,
		// Public witnessing (since plugin 0.1.308): someone else booked, moved or
		// ended a publisher's shift, and a publisher cancelled at short notice,
		// for the Service Overseer and Coordinator.
		'public_witnessing_assigned',
		'public_witnessing_changed',
		'public_witnessing_cancelled',
		'public_witnessing_late_cancel',
		// The Notice Board (since plugin 0.1.322): an elder's notice waits for
		// approval, and the answer that elder gets. Never what the notice says.
		self::NOTICE_PROPOSAL,
		'notice_approved',
		'notice_declined',
		// Maintenance task cards (since plugin 0.1.346).
		'maintenance_assigned',
		'maintenance_completed',
		self::MAINTENANCE_HELPER_REQUEST,
		'maintenance_due',
		// Names still wait in a schedule that starts soon, for whoever plans it
		// (since plugin 0.1.329; see Schedule_Drafts).
		self::SCHEDULE_DRAFT,
		// Congregation-wide emergency contact review request (since plugin 0.1.336).
		self::EMERGENCY_INFO_REQUEST,
	);

	/**
	 * Items about a request someone has to answer. An unread one is deleted once
	 * the request is closed, and left out while the request is hidden.
	 */
	private const REQUEST_KINDS = array( self::PUBLISHER_REQUEST, self::TERRITORY_REQUEST, self::NOTICE_PROPOSAL, self::MAINTENANCE_HELPER_REQUEST );

	public const CATEGORIES = array(
		'field_service_report',
		'midweek_part',
		'support_duty',
		'field_service_meeting',
		'public_talk',
		'away_talk',
		'auxiliary_pioneer',
		'territory',
		'public_witnessing',
		'notice_board',
		'emergency',
		'maintenance',
	);

	public const MAX_LIST_ITEMS  = 100;
	public const MAX_TITLE_CHARS = 120;
	public const MAX_BODY_CHARS  = 480;
	private const RETENTION_DAYS = 30;
	public const AEAD_PURPOSE    = 'notifications.payload';
	// Parts of an assignment body, clipped first so the date still shows.
	private const MAX_LABEL_CHARS   = 300;
	private const MAX_CONTEXT_CHARS = 120;
	private const TARGET_TABS       = array( 'assignments', 'field_service' );
	// What a request names, clipped so the sentence always ends with its date.
	private const MAX_NAME_CHARS = 120;
	private const MAX_PART_CHARS = 220;
	/** Seconds a request waits before its alert, so several made one after the other give one alert. */
	private const REQUEST_ALERT_DELAY = 2 * MINUTE_IN_SECONDS;
	/** Maximum notification rows written per multi-row INSERT statement. */
	private const BATCH_INSERT_SIZE = 100;

	/**
	 * Kinds about what the person does or plans, which name nobody else: an
	 * alert on an iPhone may say them in full. Whether it shows while the phone
	 * is locked is the phone's setting, so an alert about somebody else, or
	 * with an answer to the person, gives only its heading (ALERT_HEADINGS).
	 */
	private const OWN_KINDS = array(
		'assignment_assigned',
		'assignment_removed',
		'assignment_moved',
		'public_witnessing_assigned',
		'public_witnessing_changed',
		'public_witnessing_cancelled',
		self::SCHEDULE_DRAFT,
	);
	/** Headings of the other kinds. One that is not here is only "an update". */
	private const ALERT_HEADINGS = array(
		'report_submitted'               => 'Field service report',
		'report_reminder_nudge'          => 'Field service report reminder',
		'auxiliary_pioneer_application'  => 'Auxiliary pioneer application',
		'auxiliary_pioneer_approved'     => 'Auxiliary pioneer application',
		'auxiliary_pioneer_declined'     => 'Auxiliary pioneer application',
		'territory_due_soon'             => 'Territory card due soon',
		self::EMERGENCY_INFO_REQUEST     => 'Emergency contact details',
		'territory_overdue'              => 'Territory card overdue',
		'territory_holder_left'          => 'Territory card to collect',
		self::PUBLISHER_REQUEST          => 'A publisher can’t do a part',
		self::TERRITORY_REQUEST          => 'Territory card request',
		'public_witnessing_late_cancel'  => 'Public witnessing place free',
		self::NOTICE_PROPOSAL            => 'A notice waits for approval',
		'notice_approved'                => 'Your notice',
		'notice_declined'                => 'Your notice',
		'maintenance_assigned'           => 'Maintenance task',
		'maintenance_completed'          => 'Maintenance task completed',
		'maintenance_due'                => 'Maintenance tasks due',
		self::MAINTENANCE_HELPER_REQUEST => 'Helpers asked for a maintenance task',
	);
	private const ALERT_HEADING  = 'Inbox update';
	private const ALERT_OPEN     = 'Open the app to read it.';
	/** An alert takes the place of the one before it, so it says what came in the last day and is still unread. */
	private const ALERT_SECONDS   = DAY_IN_SECONDS;
	private const MAX_ALERT_LINES = 4;
	private const MAX_ALERT_LINE  = 120;
	private const MAX_ALERT_BODY  = 300;
	/** Unread items an alert counts; a person with more is told "20 or more". */
	private const MAX_ALERT_ITEMS = 20;
	/** What the text of a removed assignment starts with; the rest is that of the assignment. */
	private const NO_LONGER = 'You are no longer assigned to ';

	/**
	 * Request-scoped positive cache for notifications table availability,
	 * keyed by wpdb instance ID and resolved table name.
	 *
	 * @var array<string,bool>
	 */
	private static array $table_exists_cache = array();

	/** Reset the request-scoped notifications table availability cache (for tests). */
	public static function reset_table_exists_cache(): void {
		self::$table_exists_cache = array();
	}

	/** The category a publisher's notice about a part is listed under: the part's own. */
	private const PART_CATEGORIES = array(
		'midweek'       => 'midweek_part',
		'support'       => 'support_duty',
		'service'       => 'field_service_meeting',
		'public_talk'   => 'public_talk',
		'field_service' => 'field_service_meeting',
	);

	/**
	 * Notify a group's overseer and assistant when a member's report is sent or updated.
	 *
	 * Only names the publisher and the report month; hours, studies, pioneer
	 * status, and remarks are never included. The sender and the publisher
	 * themselves are excluded if they happen to lead the group, so a group
	 * overseer whose report someone else sends is not told about his own report.
	 * When a group overseer or assistant filled in a missing report (since
	 * plugin 0.1.226), the alert names him: "Philip Palmer filled in Sipho
	 * Zulu's report for November 2026." His own report, or one he may send
	 * from his own app, is an ordinary report sent ($filled_in_by_leader false).
	 *
	 * @param string $subject_participant_id    Publisher whose report was submitted.
	 * @param int    $group_id                  Group owning the report.
	 * @param int    $month                     Report month (1-12).
	 * @param int    $year                      Report year.
	 * @param string $submitted_by_participant_id Participant who sent the report.
	 * @param bool   $is_update                 True when replacing an existing self-report.
	 * @param bool   $filled_in_by_leader       True when the sender is a group leader who filled in a missing report.
	 */
	public static function record_report_submitted(
		string $subject_participant_id,
		int $group_id,
		int $month,
		int $year,
		string $submitted_by_participant_id,
		bool $is_update = false,
		bool $filled_in_by_leader = false
	): void {
		global $wpdb;
		if ( $group_id < 1 || ! self::can_record() ) {
			return;
		}
		try {
			$group = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT primary_participant_id, assistant_participant_id FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL',
					Tables::name( 'groups' ),
					$group_id
				),
				ARRAY_A
			);
			if ( ! is_array( $group ) ) {
				return;
			}

			$candidates = array();
			foreach ( array( 'primary_participant_id', 'assistant_participant_id' ) as $col ) {
				$pid = trim( (string) ( $group[ $col ] ?? '' ) );
				if ( '' !== $pid && $pid !== $submitted_by_participant_id && $pid !== $subject_participant_id ) {
					$candidates[ $pid ] = true;
				}
			}
			if ( array() === $candidates ) {
				return;
			}

			$recipient_ids = self::active_participant_ids( array_map( 'strval', array_keys( $candidates ) ) );
			if ( array() === $recipient_ids ) {
				return;
			}

			$subject      = self::report_person( $subject_participant_id );
			$subject_name = self::report_person_name( $subject );
			$name         = '' === $subject_name ? 'A group member' : $subject_name;
			$pronoun      = match ( is_array( $subject ) ? strtoupper( (string) ( $subject['gender'] ?? '' ) ) : '' ) {
				'M' => 'his',
				'F' => 'her',
				default => 'their',
			};
			$period       = \DateTimeImmutable::createFromFormat( '!Y-n', sprintf( '%04d-%d', $year, $month ), new \DateTimeZone( 'UTC' ) );
			$period_label = false !== $period ? $period->format( 'F Y' ) : sprintf( '%04d-%02d', $year, $month );

			if ( $filled_in_by_leader ) {
				// The publisher did not send it himself: say who filled it in, or
				// at least in which role when his name cannot be read.
				$sender_name = self::report_person_name( self::report_person( $submitted_by_participant_id ) );
				if ( '' === $sender_name ) {
					$sender_name = match ( $submitted_by_participant_id ) {
						trim( (string) ( $group['primary_participant_id'] ?? '' ) ) => 'The group overseer',
						trim( (string) ( $group['assistant_participant_id'] ?? '' ) ) => 'The assistant overseer',
						default => 'Someone',
					};
				}
				$text = sprintf(
					'%s filled in %s report for %s.',
					$sender_name,
					'' === $subject_name ? 'a group member\'s' : $subject_name . '\'s',
					$period_label
				);
			} else {
				$text = sprintf(
					'%s %s %s report for %s.',
					$name,
					$is_update ? 'updated' : 'sent',
					$pronoun,
					$period_label
				);
			}
			self::dispatch_rows(
				array_map(
					static fn ( string $recipient_id ): array => array(
						'recipient_id' => $recipient_id,
						'kind'         => 'report_submitted',
						'category'     => 'field_service_report',
						'subject_id'   => $subject_participant_id,
						'title'        => $is_update ? 'Field service report updated' : 'Field service report',
						'body'         => $text,
						'target_tab'   => 'field_service',
						'month'        => $month,
						'year'         => $year,
					),
					$recipient_ids
				),
				'report_failed'
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'report_failed' );
		}
	}

	/**
	 * Record a group-scoped follow-up reminder nudge for publishers whose monthly
	 * field-service report has not been submitted yet.
	 *
	 * Keeps the notification body privacy-minimized (names nobody else) and targets
	 * `field_service` under `field_service_report` so Web Push delivers a generic
	 * wake-up push. Never throws.
	 *
	 * @param array<int,string> $recipient_ids Active unreported publisher participant IDs.
	 * @param int               $month         Report month (1-12).
	 * @param int               $year          Report year.
	 */
	public static function record_report_reminder_nudge(
		array $recipient_ids,
		int $month,
		int $year
	): void {
		if ( array() === $recipient_ids || ! self::can_record() ) {
			return;
		}
		try {
			$clean_ids = array_values( array_unique( array_filter( $recipient_ids, static fn( mixed $v ): bool => is_string( $v ) && '' !== $v ) ) );
			if ( array() === $clean_ids ) {
				return;
			}
			$period       = \DateTimeImmutable::createFromFormat( '!Y-n', sprintf( '%04d-%d', $year, $month ), new \DateTimeZone( 'UTC' ) );
			$period_label = false !== $period ? $period->format( 'F Y' ) : sprintf( '%04d-%02d', $year, $month );
			$body         = sprintf( 'Please send your field service report for %s.', $period_label );

			self::dispatch_rows(
				array_map(
					static fn( string $recipient_id ): array => array(
						'recipient_id' => $recipient_id,
						'kind'         => 'report_reminder_nudge',
						'category'     => 'field_service_report',
						'subject_id'   => $recipient_id,
						'title'        => 'Field service report reminder',
						'body'         => $body,
						'target_tab'   => 'field_service',
						'month'        => $month,
						'year'         => $year,
					),
					$clean_ids
				),
				'report_nudge_failed'
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'report_nudge_failed' );
		}
	}

	/**
	 * Record a batch of 90-day or 120-day personal territory reminders in the inbox
	 * for their assigned publishers and active Territory Servants, and queue generic
	 * wake-up Web Push notices at most once for all notified participants.
	 *
	 * @param array    $reminders               Claimed reminder entries.
	 * @param string[] $servant_participant_ids Active Territory Servant participant IDs.
	 * @phpstan-param list<array{
	 *   assignmentId:string,
	 *   publisherParticipantId:string,
	 *   publisherName:string,
	 *   territoryNumber:int,
	 *   locality:string,
	 *   dateAssigned:string,
	 *   dueDate:string,
	 *   isOverdue:bool
	 * }> $reminders
	 * @return string[] Assignment IDs for which at least one inbox notice was recorded.
	 * @phpstan-return list<string>
	 */
	public static function record_territory_reminders_batch( array $reminders, array $servant_participant_ids = array() ): array {
		return self::dispatch_territory_batch(
			$reminders,
			$servant_participant_ids,
			true,
			'territory_reminder_failed',
			static function ( array $reminder, string $pub_id, array $servant_list, array $active_ids, array $active_map ): array {
				unset( $active_ids );
				$due_date   = (string) ( $reminder['dueDate'] ?? '' );
				$copy_set   = self::territory_reminder_copy(
					(int) ( $reminder['territoryNumber'] ?? 0 ),
					(string) ( $reminder['locality'] ?? '' ),
					(string) ( $reminder['dateAssigned'] ?? '' ),
					$due_date,
					(bool) ( $reminder['isOverdue'] ?? false ),
					(string) ( $reminder['publisherName'] ?? '' )
				);
				$recipients = array( $pub_id => $copy_set['publisher'] );
				foreach ( $servant_list as $servant_id ) {
					$recipients[ $servant_id ] ??= $copy_set['servant'];
				}
				$specs = array();
				foreach ( $recipients as $recipient_id => $copy ) {
					if ( ! isset( $active_map[ $recipient_id ] ) ) {
						continue;
					}
					$specs[] = array(
						'recipient_id'    => $recipient_id,
						'kind'            => $copy_set['kind'],
						'occurrence_date' => $due_date,
						'title'           => $copy['title'],
						'body'            => $copy['body'],
					);
				}
				return $specs;
			}
		);
	}

	/**
	 * Record a batch of departed-holder personal territory notices for active
	 * Territory Servants and queue generic wake-up Web Push notices at most once.
	 *
	 * @param array    $notices                 Claimed departed-holder entries.
	 * @param string[] $servant_participant_ids Active Territory Servant participant IDs.
	 * @phpstan-param list<array{
	 *   assignmentId:string,
	 *   publisherParticipantId:string,
	 *   publisherName:string,
	 *   territoryNumber:int,
	 *   locality:string,
	 *   dateAssigned:string
	 * }> $notices
	 * @return string[] Assignment IDs for which at least one inbox notice was recorded.
	 * @phpstan-return list<string>
	 */
	public static function record_territory_holder_left_batch( array $notices, array $servant_participant_ids ): array {
		$today = null;
		return self::dispatch_territory_batch(
			$notices,
			$servant_participant_ids,
			false,
			'territory_holder_left_failed',
			static function ( array $notice, string $pub_id, array $servant_list, array $active_servants, array $active_map ) use ( &$today ): array {
				unset( $servant_list, $active_map );
				$today ??= current_datetime()->format( 'Y-m-d' );
				$body    = self::territory_holder_left_body(
					(int) ( $notice['territoryNumber'] ?? 0 ),
					(string) ( $notice['locality'] ?? '' ),
					(string) ( $notice['publisherName'] ?? '' ),
					(string) ( $notice['dateAssigned'] ?? '' )
				);
				$specs   = array();
				foreach ( $active_servants as $recipient_id ) {
					if ( $recipient_id === $pub_id ) {
						continue;
					}
					$specs[] = array(
						'recipient_id'    => $recipient_id,
						'kind'            => 'territory_holder_left',
						'occurrence_date' => $today,
						'title'           => 'Territory card holder has left',
						'body'            => $body,
					);
				}
				return $specs;
			}
		);
	}

	/**
	 * Shared batch orchestration for territory notifications: sanitizes servant IDs,
	 * filters active recipients, builds encrypted rows via build_encrypted_row(),
	 * inserts in chunks via insert_territory_rows_batch(), and queues Web Push once.
	 *
	 * @param array    $entries                 Claimed territory entries.
	 * @param string[] $servant_participant_ids Active Territory Servant participant IDs.
	 * @param bool     $include_publishers      Whether entry publishers are also candidate recipients.
	 * @param string   $error_code              Internal error code emitted on failure.
	 * @param callable $build_specs             Builds row specs for one entry.
	 * @phpstan-param list<array<string,mixed>> $entries
	 * @phpstan-param callable(array<string,mixed>, string, list<string>, list<string>, array<string,true>): list<array{recipient_id:string,kind:string,occurrence_date:string,title:string,body:string}> $build_specs
	 * @return string[] Assignment IDs for which at least one inbox notice was recorded.
	 * @phpstan-return list<string>
	 */
	private static function dispatch_territory_batch(
		array $entries,
		array $servant_participant_ids,
		bool $include_publishers,
		string $error_code,
		callable $build_specs
	): array {
		if ( array() === $entries || ( ! $include_publishers && array() === $servant_participant_ids ) || ! self::can_record() ) {
			return array();
		}
		try {
			$clean_servants = array();
			foreach ( $servant_participant_ids as $servant_id ) {
				$servant_id = trim( (string) $servant_id );
				if ( '' !== $servant_id ) {
					$clean_servants[ $servant_id ] = true;
				}
			}
			$servant_list  = array_map( 'strval', array_keys( $clean_servants ) );
			$candidate_ids = $clean_servants;
			if ( $include_publishers ) {
				foreach ( $entries as $entry ) {
					$pub_id = trim( (string) ( $entry['publisherParticipantId'] ?? '' ) );
					if ( '' !== $pub_id ) {
						$candidate_ids[ $pub_id ] = true;
					}
				}
			}
			if ( array() === $candidate_ids ) {
				return array();
			}

			$active_ids = self::active_participant_ids( array_map( 'strval', array_keys( $candidate_ids ) ) );
			if ( array() === $active_ids ) {
				return array();
			}
			$active_map = array_fill_keys( $active_ids, true );
			$now        = Input::now();
			$table      = Tables::name( 'notifications' );
			$rows       = array();

			foreach ( $entries as $entry ) {
				$assignment_id = trim( (string) ( $entry['assignmentId'] ?? '' ) );
				$pub_id        = trim( (string) ( $entry['publisherParticipantId'] ?? '' ) );
				if ( '' === $assignment_id || '' === $pub_id ) {
					continue;
				}
				foreach ( $build_specs( $entry, $pub_id, $servant_list, $active_ids, $active_map ) as $spec ) {
					$rows[] = self::build_encrypted_row(
						$spec + array(
							'category'   => 'territory',
							'subject_id' => $pub_id,
							'target_tab' => 'assignments',
						),
						$now
					) + array( 'assignment_id' => $assignment_id );
				}
			}

			if ( array() === $rows ) {
				return array();
			}

			$result = self::insert_territory_rows_batch( $table, $rows );
			if ( array() !== $result['participants'] ) {
				Web_Push::queue_inbox_updates( $result['participants'] );
			}
			if ( $result['failed'] ) {
				do_action( 'clm_overseer_internal_error', 'notifications_record', $error_code );
			}
			return $result['assignments'];
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', $error_code );
			return array();
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * Build and AEAD-encrypt one notifications table row.
	 *
	 * @param array  $spec       Notification row specification.
	 * @param string $created_at UTC MySQL timestamp.
	 * @phpstan-param array{id?:?string,recipient_id:string,kind:string,category:string,subject_id?:?string,occurrence_date?:?string,title:string,body:string,target_tab:string,previous_date?:?string,month?:?int,year?:?int,request_id?:?string,assignment_id?:?string} $spec
	 * @return array<string,mixed>
	 * @phpstan-return array{id:string,recipient_participant_id:string,kind:string,category:string,subject_participant_id:?string,occurrence_date:?string,request_id?:string,payload_encrypted:string,created_at:string,read_at:null}
	 */
	private static function build_encrypted_row( array $spec, string $created_at ): array {
		$id              = isset( $spec['id'] ) && '' !== $spec['id'] ? $spec['id'] : Input::uuid();
		$occurrence_date = $spec['occurrence_date'] ?? null;
		$request_id      = $spec['request_id'] ?? null;
		$payload         = array(
			'title'          => self::clip( self::clean_text( $spec['title'] ), self::MAX_TITLE_CHARS ),
			'body'           => self::clip( self::clean_text( $spec['body'] ), self::MAX_BODY_CHARS ),
			'targetTab'      => $spec['target_tab'],
			'occurrenceDate' => $occurrence_date,
			'previousDate'   => $spec['previous_date'] ?? null,
			'month'          => $spec['month'] ?? null,
			'year'           => $spec['year'] ?? null,
		);
		if ( null !== $request_id ) {
			$payload['requestId'] = $request_id;
		}
		if ( isset( $spec['assignment_id'] ) ) {
			$payload['assignmentId'] = $spec['assignment_id'];
		}
		$row = array(
			'id'                       => $id,
			'recipient_participant_id' => $spec['recipient_id'],
			'kind'                     => $spec['kind'],
			'category'                 => $spec['category'],
			'subject_participant_id'   => $spec['subject_id'] ?? null,
			'occurrence_date'          => $occurrence_date,
			'payload_encrypted'        => Security::encrypt_json( $payload, self::AEAD_PURPOSE, $id, null ),
			'created_at'               => $created_at,
			'read_at'                  => null,
		);
		if ( null !== $request_id ) {
			$row['request_id'] = $request_id;
		}
		return $row;
	}

	/**
	 * Encrypt and insert per-row notifications, then queue deduplicated Web Push alerts.
	 *
	 * @param array  $items                    Notification row specifications.
	 * @param string $error_code               Internal error code emitted if any insert fails.
	 * @param int    $delay_seconds            Optional delay before Web Push alert dispatch.
	 * @param bool   $retry_without_request_id Retry once without `request_id` on pre-migration schema.
	 * @phpstan-param list<array{id?:?string,recipient_id:string,kind:string,category:string,subject_id?:?string,occurrence_date?:?string,title:string,body:string,target_tab:string,previous_date?:?string,month?:?int,year?:?int,request_id?:?string,assignment_id?:?string}> $items
	 * @return int How many people really got an item.
	 */
	private static function dispatch_rows(
		array $items,
		string $error_code,
		int $delay_seconds = 0,
		bool $retry_without_request_id = false
	): int {
		global $wpdb;
		if ( array() === $items ) {
			return 0;
		}
		$now    = Input::now();
		$table  = Tables::name( 'notifications' );
		$sent   = array();
		$failed = false;
		try {
			foreach ( $items as $item ) {
				$row = self::build_encrypted_row( $item, $now );
				Db::clear_error();
				$ok = $wpdb->insert( $table, $row );
				if ( $retry_without_request_id && ( false === $ok || Db::has_error() ) && self::is_missing_request_id_column_error() ) {
					unset( $row['request_id'] );
					Db::clear_error();
					$ok = $wpdb->insert( $table, $row );
				}
				if ( false !== $ok && ! Db::has_error() ) {
					$sent[ $item['recipient_id'] ] = true;
				} else {
					$failed = true;
				}
			}
			if ( array() !== $sent ) {
				Web_Push::queue_inbox_updates( array_map( 'strval', array_keys( $sent ) ), $delay_seconds );
			}
			if ( $failed ) {
				do_action( 'clm_overseer_internal_error', 'notifications_record', $error_code );
			}
			return count( $sent );
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * Build normalized title/body copy for a 90-day or 120-day territory reminder.
	 *
	 * @param int    $territory_number Territory number.
	 * @param string $locality         Territory locality.
	 * @param string $date_assigned    YYYY-MM-DD assignment date.
	 * @param string $due_date         YYYY-MM-DD 120-day due date.
	 * @param bool   $is_overdue       True for 120-day overdue, false for 90-day due soon.
	 * @param string $publisher_name   Publisher display name.
	 * @return array{kind:string,publisher:array{title:string,body:string},servant:array{title:string,body:string}}
	 */
	private static function territory_reminder_copy(
		int $territory_number,
		string $locality,
		string $date_assigned,
		string $due_date,
		bool $is_overdue,
		string $publisher_name
	): array {
		$kind         = $is_overdue ? 'territory_overdue' : 'territory_due_soon';
		$card_label   = '' !== trim( $locality )
			? sprintf( 'Territory %d (%s)', $territory_number, trim( $locality ) )
			: sprintf( 'Territory %d', $territory_number );
		$pub_title    = $is_overdue ? 'Territory card overdue' : 'Territory card due soon';
		$pub_body     = $is_overdue
			? sprintf( '%s was assigned on %s and reached its 120-day due date (%s). Please return it when finished.', $card_label, $date_assigned, $due_date )
			: sprintf( '%s was assigned on %s and is due on %s (90-day reminder).', $card_label, $date_assigned, $due_date );
		$holder_label = '' !== trim( $publisher_name ) ? trim( $publisher_name ) : 'A publisher';
		$srv_title    = $is_overdue ? 'Personal territory overdue' : 'Personal territory due soon';
		$srv_body     = $is_overdue
			? sprintf( '%s assigned to %s on %s has reached 120 days (due %s).', $card_label, $holder_label, $date_assigned, $due_date )
			: sprintf( '%s assigned to %s on %s is approaching its due date (%s).', $card_label, $holder_label, $date_assigned, $due_date );

		return array(
			'kind'      => $kind,
			'publisher' => array(
				'title' => self::clip( self::clean_text( $pub_title ), self::MAX_TITLE_CHARS ),
				'body'  => self::clip( self::clean_text( $pub_body ), self::MAX_BODY_CHARS ),
			),
			'servant'   => array(
				'title' => self::clip( self::clean_text( $srv_title ), self::MAX_TITLE_CHARS ),
				'body'  => self::clip( self::clean_text( $srv_body ), self::MAX_BODY_CHARS ),
			),
		);
	}

	/**
	 * Build normalized body copy for a departed-holder personal territory notice.
	 *
	 * @param int    $territory_number Territory number.
	 * @param string $locality         Territory locality.
	 * @param string $publisher_name   Holder's name as recorded on the card.
	 * @param string $date_assigned    YYYY-MM-DD assignment date.
	 */
	private static function territory_holder_left_body(
		int $territory_number,
		string $locality,
		string $publisher_name,
		string $date_assigned
	): string {
		$card_label   = '' !== trim( $locality )
			? sprintf( 'Territory %d (%s)', $territory_number, trim( $locality ) )
			: sprintf( 'Territory %d', $territory_number );
		$holder_label = '' !== trim( $publisher_name ) ? trim( $publisher_name ) : 'A publisher';
		$body         = sprintf( '%1$s was assigned to %2$s on %3$s. %2$s is no longer a current publisher, so nobody is reminded about the card. Please collect it and record it as returned.', $card_label, $holder_label, $date_assigned );
		return self::clip( self::clean_text( $body ), self::MAX_BODY_CHARS );
	}

	/**
	 * Insert prepared territory notification rows in chunked multi-row INSERT statements.
	 *
	 * @param string $table Notifications table name.
	 * @param array  $rows  Prepared notification rows.
	 * @phpstan-param list<array{
	 *   assignment_id:string,
	 *   id:string,
	 *   recipient_participant_id:string,
	 *   kind:string,
	 *   category:string,
	 *   subject_participant_id:?string,
	 *   occurrence_date:?string,
	 *   payload_encrypted:string,
	 *   created_at:string
	 * }> $rows
	 * @return array{assignments:list<string>,participants:list<string>,failed:bool}
	 */
	private static function insert_territory_rows_batch( string $table, array $rows ): array {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return array(
				'assignments'  => array(),
				'participants' => array(),
				'failed'       => false,
			);
		}
		$recorded_assignments  = array();
		$notified_participants = array();
		$failed                = false;

		foreach ( array_chunk( $rows, self::BATCH_INSERT_SIZE ) as $chunk ) {
			$value_groups = array();
			$args         = array( $table );
			foreach ( $chunk as $row ) {
				$value_groups[] = '(%s, %s, %s, %s, %s, %s, %s, %s, NULL)';
				$args[]         = $row['id'];
				$args[]         = $row['recipient_participant_id'];
				$args[]         = $row['kind'];
				$args[]         = $row['category'];
				$args[]         = $row['subject_participant_id'];
				$args[]         = $row['occurrence_date'];
				$args[]         = $row['payload_encrypted'];
				$args[]         = $row['created_at'];
			}
			$values_sql = implode( ', ', $value_groups );
			Db::clear_error();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic VALUES list of validated %s placeholders.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (id, recipient_participant_id, kind, category, subject_participant_id, occurrence_date, payload_encrypted, created_at, read_at) VALUES $values_sql",
					...$args
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( false === $inserted || Db::has_error() || (int) $inserted <= 0 ) {
				$failed = true;
				continue;
			}
			foreach ( $chunk as $row ) {
				$recorded_assignments[ $row['assignment_id'] ]             = true;
				$notified_participants[ $row['recipient_participant_id'] ] = true;
			}
		}

		return array(
			'assignments'  => array_map( 'strval', array_keys( $recorded_assignments ) ),
			'participants' => array_map( 'strval', array_keys( $notified_participants ) ),
			'failed'       => $failed,
		);
	}

	/**
	 * Tell the people who answer auxiliary pioneer applications that one is waiting.
	 *
	 * Names the applicant and the month, nothing else. The applicant is never
	 * told about their own application.
	 *
	 * @param string $applicant_participant_id Publisher who applied.
	 * @param int    $month                    Month applied for (1-12).
	 * @param int    $year                     Year applied for.
	 * @param array  $recipient_participant_ids Publishers linked to the accounts that answer applications.
	 * @phpstan-param list<string> $recipient_participant_ids
	 */
	public static function record_auxiliary_pioneer_application( string $applicant_participant_id, int $month, int $year, array $recipient_participant_ids ): void {
		if ( ! self::can_record() ) {
			return;
		}
		try {
			$candidates = array_values(
				array_unique(
					array_filter(
						$recipient_participant_ids,
						static fn ( mixed $id ): bool => is_string( $id ) && '' !== $id && $id !== $applicant_participant_id
					)
				)
			);
			$recipients = self::active_participant_ids( $candidates );
			if ( array() === $recipients ) {
				return;
			}
			$name = self::report_person_name( self::report_person( $applicant_participant_id ) );
			self::record_auxiliary_pioneer_items(
				'auxiliary_pioneer_application',
				$recipients,
				$applicant_participant_id,
				'Auxiliary pioneer application',
				sprintf( '%s applied to auxiliary pioneer in %s.', '' === $name ? 'A publisher' : $name, self::period_label( $month, $year ) ),
				$month,
				$year
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'auxiliary_pioneer_application_failed' );
		}
	}

	/**
	 * Tell an applicant that their auxiliary pioneer application was answered.
	 *
	 * @param string $applicant_participant_id Publisher who applied.
	 * @param int    $month                    Month applied for (1-12).
	 * @param int    $year                     Year applied for.
	 * @param bool   $approved                 Whether the application was approved.
	 */
	public static function record_auxiliary_pioneer_decision( string $applicant_participant_id, int $month, int $year, bool $approved ): void {
		if ( ! self::can_record() ) {
			return;
		}
		try {
			$recipients = self::active_participant_ids( array( $applicant_participant_id ) );
			if ( array() === $recipients ) {
				return;
			}
			$period = self::period_label( $month, $year );
			self::record_auxiliary_pioneer_items(
				$approved ? 'auxiliary_pioneer_approved' : 'auxiliary_pioneer_declined',
				$recipients,
				$applicant_participant_id,
				$approved ? 'Auxiliary pioneer application approved' : 'Auxiliary pioneer application not approved',
				$approved
					? sprintf( 'Your application to auxiliary pioneer in %s was approved.', $period )
					: sprintf( 'Your application to auxiliary pioneer in %s was not approved.', $period ),
				$month,
				$year
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'auxiliary_pioneer_decision_failed' );
		}
	}

	/**
	 * Store one auxiliary pioneer inbox item per recipient and wake their devices.
	 *
	 * @param string $kind                   One of the auxiliary pioneer kinds.
	 * @param array  $recipient_ids          Active publishers to tell.
	 * @param string $subject_participant_id Publisher who applied.
	 * @param string $title                  Item title.
	 * @param string $text                   Item text.
	 * @param int    $month                  Month applied for.
	 * @param int    $year                   Year applied for.
	 * @phpstan-param list<string> $recipient_ids
	 */
	private static function record_auxiliary_pioneer_items( string $kind, array $recipient_ids, string $subject_participant_id, string $title, string $text, int $month, int $year ): void {
		self::dispatch_rows(
			array_map(
				static fn ( string $recipient_id ): array => array(
					'recipient_id' => $recipient_id,
					'kind'         => $kind,
					'category'     => 'auxiliary_pioneer',
					'subject_id'   => $subject_participant_id,
					'title'        => $title,
					'body'         => $text,
					// The form and the answer live in the Field service area of both apps.
					'target_tab'   => 'field_service',
					'month'        => $month,
					'year'         => $year,
				),
				$recipient_ids
			),
			'auxiliary_pioneer_application' === $kind ? 'auxiliary_pioneer_application_failed' : 'auxiliary_pioneer_decision_failed'
		);
	}

	/**
	 * Tell publishers that someone else booked, moved or ended their public
	 * witnessing shifts, one item each for all the dates of a shift.
	 *
	 * Never throws, so a notice that fails never undoes the change.
	 *
	 * @param array $changes What changed, by person and shift.
	 * @phpstan-param list<array{recipientId:string,change:string,place:string,dates:list<string>,startTime:string,endTime:string,oldStartTime:string,oldEndTime:string}> $changes
	 */
	public static function record_public_witnessing_changes( array $changes ): void {
		if ( array() === $changes || ! self::can_record() ) {
			return;
		}
		try {
			$active = self::active_participant_ids( array_values( array_unique( array_column( $changes, 'recipientId' ) ) ) );
			$items  = array();
			foreach ( $changes as $change ) {
				$recipient_id = $change['recipientId'];
				if ( ! in_array( $recipient_id, $active, true ) ) {
					continue;
				}
				$dates = $change['dates'];
				sort( $dates );
				$place = self::clip( self::clean_text( $change['place'] ), self::MAX_CONTEXT_CHARS );
				$when  = self::public_witnessing_dates( $dates );
				$times = $change['startTime'] . '–' . $change['endTime'];
				$text  = match ( $change['change'] ) {
					'assigned' => sprintf( 'You are booked for public witnessing at %s on %s, %s.', $place, $when, $times ),
					'changed'  => sprintf( 'Your public witnessing at %s on %s is now %s instead of %s.', $place, $when, $times, $change['oldStartTime'] . '–' . $change['oldEndTime'] ),
					default    => sprintf( 'Your booking for public witnessing at %s on %s, %s, was cancelled.', $place, $when, $times ),
				};
				$title = match ( $change['change'] ) {
					'assigned' => 'Public witnessing shift',
					'changed'  => 'Public witnessing time changed',
					default    => 'Public witnessing shift cancelled',
				};
				$items[] = array(
					'recipient_id'    => $recipient_id,
					'kind'            => 'public_witnessing_' . $change['change'],
					'category'        => 'public_witnessing',
					'subject_id'      => $recipient_id,
					'occurrence_date' => $dates[0],
					'title'           => $title,
					'body'            => $text,
					'target_tab'      => 'field_service',
				);
			}
			self::dispatch_rows( $items, 'public_witnessing_failed' );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'public_witnessing_failed' );
		}
	}

	/**
	 * Tell the people who manage shifts that a publisher cancelled close to
	 * the start, so they can find someone else.
	 *
	 * @param array    $event      The publisher, the place and the time.
	 * @param callable $recipients Reads who is told.
	 * @phpstan-param array{participantId:string,name:string,place:string,date:string,startTime:string,endTime:string} $event
	 * @phpstan-param callable(): list<string> $recipients
	 */
	public static function record_public_witnessing_late_cancel( array $event, callable $recipients ): void {
		if ( ! self::can_record() ) {
			return;
		}
		try {
			$name = self::clip( self::clean_text( $event['name'] ), self::MAX_NAME_CHARS );
			$text = sprintf(
				'%s can’t come to public witnessing at %s on %s, %s. Their place is free again.',
				'' === $name ? 'A publisher' : $name,
				self::clip( self::clean_text( $event['place'] ), self::MAX_CONTEXT_CHARS ),
				self::format_date( $event['date'] ),
				$event['startTime'] . '–' . $event['endTime']
			);
			self::dispatch_rows(
				array_map(
					static fn ( string $recipient_id ): array => array(
						'recipient_id'    => $recipient_id,
						'kind'            => 'public_witnessing_late_cancel',
						'category'        => 'public_witnessing',
						'subject_id'      => $event['participantId'],
						'occurrence_date' => $event['date'],
						'title'           => 'Public witnessing place free',
						'body'            => $text,
						'target_tab'      => 'field_service',
					),
					self::active_participant_ids( $recipients() )
				),
				'public_witnessing_late_cancel_failed'
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'public_witnessing_late_cancel_failed' );
		}
	}

	/**
	 * Tell assigned publishers they have a maintenance task card (or were added as a helper). Never throws.
	 *
	 * @param array $event Assignment, card title, due date, and whether each recipient is the main assignee.
	 * @phpstan-param array{assignmentId:string,recipientIds:list<string>,cardTitle:string,dueDate:?string,role:string} $event
	 */
	public static function record_maintenance_assigned( array $event ): void {
		$card = self::maintenance_card_words( $event['cardTitle'], $event['dueDate'] );
		self::record_maintenance_items(
			$event['recipientIds'],
			'main' === $event['role'] ? 'Maintenance task assigned' : 'Added to maintenance task',
			sprintf( 'main' === $event['role'] ? 'You are the main assignee for %s.' : 'You were added to help with %s.', $card ),
			$event['dueDate'],
			$event['assignmentId']
		);
	}

	/**
	 * Tell the team of a maintenance task card that it was cancelled. Never throws.
	 *
	 * It names no assignment to open: the team no longer sees it.
	 *
	 * @param array $event The team without whoever cancelled it, card title and due date.
	 * @phpstan-param array{recipientIds:list<string>,cardTitle:string,dueDate:?string} $event
	 */
	public static function record_maintenance_cancelled( array $event ): void {
		self::record_maintenance_items(
			$event['recipientIds'],
			'Maintenance task cancelled',
			sprintf( 'Your assignment to %s was cancelled. You don’t need to do anything more for it.', self::maintenance_card_words( $event['cardTitle'], $event['dueDate'] ) ),
			$event['dueDate'],
			null
		);
	}

	/**
	 * Tell publishers that they were taken off the team of a maintenance task card. Never throws.
	 *
	 * It names no assignment to open: they no longer see it.
	 *
	 * @param array $event Who was taken off, card title and due date.
	 * @phpstan-param array{recipientIds:list<string>,cardTitle:string,dueDate:?string} $event
	 */
	public static function record_maintenance_removed( array $event ): void {
		self::record_maintenance_items(
			$event['recipientIds'],
			'Maintenance task changed',
			sprintf( 'You are no longer on this task: %s.', self::maintenance_card_words( $event['cardTitle'], $event['dueDate'] ) ),
			$event['dueDate'],
			null
		);
	}

	/**
	 * Tell a publisher how their request for helpers was answered. Never throws.
	 *
	 * Not MAINTENANCE_HELPER_REQUEST: that kind waits for an answer, and goes when it has one.
	 *
	 * @param array $event Assignment, who asked, card title, the answer, and whether somebody was added.
	 * @phpstan-param array{assignmentId:string,participantId:string,cardTitle:string,approved:bool,helpersAdded:bool} $event
	 */
	public static function record_maintenance_request_answer( array $event ): void {
		$answer = $event['approved'] ? 'was approved' : 'was not approved';
		self::record_maintenance_items(
			array( $event['participantId'] ),
			$event['approved'] ? 'Helper request approved' : 'Helper request not approved',
			sprintf( 'Your request for helpers with %s %s.', self::maintenance_card_words( $event['cardTitle'], null ), $answer )
				. ( $event['approved'] && $event['helpersAdded'] ? ' The card shows who helps now.' : '' ),
			null,
			$event['assignmentId']
		);
	}

	/**
	 * Delete what the Inbox says about being on a maintenance assignment, read or
	 * not, for people it is no longer true for: it was cancelled, they were taken
	 * off its team, or they have another role on it. Never throws.
	 *
	 * @param string $assignment_id Assignment identifier.
	 * @param array  $people        Whose items go, or null for everybody's.
	 * @phpstan-param list<string>|null $people
	 * @throws \RuntimeException When they can't be read (caught internally).
	 */
	public static function retire_maintenance_assigned( string $assignment_id, ?array $people = null ): void {
		global $wpdb;
		try {
			if ( ! self::can_record() ) {
				return;
			}
			$table = Tables::name( 'notifications' );
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, recipient_participant_id FROM %i WHERE kind = %s AND request_id = %s', $table, 'maintenance_assigned', $assignment_id ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'Maintenance notices could not be read safely.' );
			}
			if ( null !== $people ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => in_array( (string) $row['recipient_participant_id'], $people, true ) ) );
			}
			foreach ( $rows as $row ) {
				Db::assert_write( $wpdb->delete( $table, array( 'id' => (string) $row['id'] ) ), 'Maintenance notices could not be removed.' );
			}
			self::forget_alerts( $rows );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_retire', 'maintenance_assigned_failed' );
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * A maintenance task card as an Inbox text names it.
	 *
	 * @param string      $card_title Card title.
	 * @param string|null $due_date   Due date (Y-m-d), if any.
	 */
	private static function maintenance_card_words( string $card_title, ?string $due_date ): string {
		return sprintf(
			'maintenance task card “%s”%s',
			self::clip( self::clean_text( $card_title ), self::MAX_CONTEXT_CHARS ),
			null !== $due_date && '' !== $due_date ? ' (due ' . self::format_date( $due_date ) . ')' : ''
		);
	}

	/**
	 * Store one `maintenance_assigned` item for each publisher. Never throws.
	 *
	 * The assignment is kept as the item's request_id too, so that
	 * retire_maintenance_assigned() finds it.
	 *
	 * @param array       $recipient_ids Publishers to tell.
	 * @param string      $title         Item title.
	 * @param string      $body          Item text.
	 * @param string|null $date          Due date (Y-m-d), if any.
	 * @param string|null $assignment_id The assignment the item opens, or null for none.
	 * @phpstan-param list<string> $recipient_ids
	 */
	private static function record_maintenance_items( array $recipient_ids, string $title, string $body, ?string $date, ?string $assignment_id ): void {
		if ( array() === $recipient_ids || ! self::can_record() ) {
			return;
		}
		try {
			self::dispatch_rows(
				array_map(
					static fn ( string $recipient_id ): array => array(
						'recipient_id'    => $recipient_id,
						'kind'            => 'maintenance_assigned',
						'category'        => 'maintenance',
						'subject_id'      => $recipient_id,
						'occurrence_date' => $date,
						'title'           => $title,
						'body'            => $body,
						'target_tab'      => 'assignments',
						'request_id'      => $assignment_id,
						'assignment_id'   => $assignment_id,
					),
					self::active_participant_ids( $recipient_ids )
				),
				'maintenance_assigned_failed'
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'maintenance_assigned_failed' );
		}
	}

	/**
	 * Tell the KHC and Assistant that a maintenance task card was completed and is ready to record in the portal. Never throws.
	 *
	 * @param array    $event      Completed task details.
	 * @param callable $recipients Returns recipient participant IDs.
	 * @phpstan-param array{assignmentId:string,participantId:string,name:string,cardTitle:string,completedDate:string} $event
	 * @phpstan-param callable(): list<string> $recipients
	 */
	public static function record_maintenance_completed( array $event, callable $recipients ): void {
		if ( ! self::can_record() ) {
			return;
		}
		try {
			$who   = self::clip( self::clean_text( $event['name'] ), self::MAX_NAME_CHARS );
			$title = self::clip( self::clean_text( $event['cardTitle'] ), self::MAX_CONTEXT_CHARS );
			$body  = sprintf(
				'%s completed “%s” on %s. Open Maintenance to view the filled-in card and mark it recorded in the portal.',
				'' === $who ? 'A publisher' : $who,
				$title,
				self::format_date( $event['completedDate'] )
			);
			self::dispatch_rows(
				array_map(
					static fn ( string $recipient_id ): array => array(
						'recipient_id'    => $recipient_id,
						'kind'            => 'maintenance_completed',
						'category'        => 'maintenance',
						'subject_id'      => $event['participantId'],
						'occurrence_date' => $event['completedDate'],
						'title'           => 'Maintenance task completed',
						'body'            => $body,
						'target_tab'      => 'assignments',
						'assignment_id'   => $event['assignmentId'],
					),
					self::active_participant_ids( $recipients() )
				),
				'maintenance_completed_failed'
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'maintenance_completed_failed' );
		}
	}

	/**
	 * Tell the KHC, Assistant, Coordinator, and Secretary that a main assignee requested helpers. Never throws.
	 *
	 * @param string   $request_id Identifier of the helper request row.
	 * @param callable $read       Reads requester, card title, and recipients, or null if already handled.
	 * @phpstan-param callable(): (array{assignmentId:string,participantId:string,name:string,cardTitle:string,recipients:list<string>}|null) $read
	 */
	public static function record_maintenance_helper_request( string $request_id, callable $read ): void {
		self::record_request(
			self::MAINTENANCE_HELPER_REQUEST,
			$request_id,
			static function () use ( $read ): ?array {
				$request = $read();
				if ( null === $request ) {
					return null;
				}
				$who   = self::clip( self::clean_text( $request['name'] ), self::MAX_NAME_CHARS );
				$title = self::clip( self::clean_text( $request['cardTitle'] ), self::MAX_CONTEXT_CHARS );
				return array(
					'recipients' => self::active_participant_ids( $request['recipients'] ),
					'category'   => 'maintenance',
					'subject'    => '' === $request['participantId'] ? null : $request['participantId'],
					'title'      => 'Helpers requested for task card',
					'body'       => sprintf( '%s asked for helpers on “%s”.', '' === $who ? 'A publisher' : $who, $title ),
					'date'       => null,
					'assignment' => $request['assignmentId'],
				);
			}
		);
	}

	/**
	 * Tell the KHC and Assistant how many maintenance task cards are due this month or overdue. Never throws.
	 *
	 * @param array  $recipient_ids Active KHC/Assistant participant IDs.
	 * @phpstan-param list<string> $recipient_ids
	 * @param int    $due_count     Number of cards on the Due list, overdue ones included.
	 * @param string $month_label   Display month label (e.g. "December 2026").
	 * @param string $date          Anchor date (Y-m-d).
	 * @param int    $overdue_count How many of them are overdue from an earlier month.
	 */
	public static function record_maintenance_due( array $recipient_ids, int $due_count, string $month_label, string $date, int $overdue_count = 0 ): void {
		if ( $due_count < 1 || array() === $recipient_ids || ! self::can_record() ) {
			return;
		}
		try {
			$active = self::active_participant_ids( array_values( array_unique( $recipient_ids ) ) );
			if ( array() === $active ) {
				return;
			}
			$body = 1 === $due_count
				? sprintf( '1 maintenance task card is due for %s', $month_label )
				: sprintf( '%d maintenance task cards are due for %s', $due_count, $month_label );
			if ( $overdue_count > 0 ) {
				$body .= 1 === $due_count ? ' and overdue' : sprintf( ', %d of them overdue', min( $overdue_count, $due_count ) );
			}
			$body .= '.';
			self::dispatch_rows(
				array_map(
					static fn ( string $recipient_id ): array => array(
						'recipient_id'    => $recipient_id,
						'kind'            => 'maintenance_due',
						'category'        => 'maintenance',
						'subject_id'      => null,
						'occurrence_date' => $date,
						'title'           => 'Maintenance cards due',
						'body'            => $body,
						'target_tab'      => 'assignments',
					),
					$active
				),
				'maintenance_due_failed'
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'maintenance_due_failed' );
		}
	}

	/**
	 * The dates of one notice in words: up to three by name, more as a range.
	 *
	 * @param array $dates Dates in order (Y-m-d).
	 * @phpstan-param list<string> $dates
	 */
	private static function public_witnessing_dates( array $dates ): string {
		if ( count( $dates ) > 3 ) {
			return sprintf( '%d dates from %s to %s', count( $dates ), self::format_date( $dates[0] ), self::format_date( $dates[ count( $dates ) - 1 ] ) );
		}
		$words = array_map( static fn ( string $date ): string => self::format_date( $date ), $dates );
		$last  = (string) array_pop( $words );
		return array() === $words ? $last : implode( ', ', $words ) . ' and ' . $last;
	}

	/**
	 * Tell the people who can answer it that a publisher can't do a part.
	 *
	 * Names the publisher, the part and its day, as the Requests list does for
	 * the same people; never the reason, nor that there is one.
	 *
	 * @param string   $notice_id Notice identifier.
	 * @param callable $read      Reads the notice and who is told about it, or null when nobody is.
	 * @phpstan-param callable(): (array{kind:string,participantId:string,participantName:string,part:string,role:string,date:string,recipients:list<string>}|null) $read
	 */
	public static function record_publisher_request( string $notice_id, callable $read ): void {
		self::record_request(
			self::PUBLISHER_REQUEST,
			$notice_id,
			static function () use ( $read ): ?array {
				$notice = $read();
				if ( null === $notice ) {
					return null;
				}
				return array(
					'recipients' => $notice['recipients'],
					'category'   => self::PART_CATEGORIES[ $notice['kind'] ],
					'subject'    => $notice['participantId'],
					'title'      => 'A publisher can’t do a part',
					'body'       => self::publisher_request_body( $notice ),
					'date'       => $notice['date'],
				);
			}
		);
	}

	/**
	 * Who can't do which part, and when.
	 *
	 * @param array<string,mixed> $notice Notice with its part.
	 * @phpstan-param array{participantName:string,part:string,role:string,date:string,...} $notice
	 */
	private static function publisher_request_body( array $notice ): string {
		$part = self::clip( self::clean_text( $notice['part'] . ( '' === $notice['role'] ? '' : ' (' . $notice['role'] . ')' ) ), self::MAX_PART_CHARS );
		return sprintf( '%s can’t do %s on %s.', self::clip( self::clean_text( $notice['participantName'] ), self::MAX_NAME_CHARS ), $part, self::format_date( $notice['date'] ) );
	}

	/**
	 * Write the unread items about some publishers' notices again, when the
	 * day of their part changed. Each item stays the same item, with the same
	 * time, for the same person, so nobody is told anew; its new day changes
	 * the Inbox version, so a phone that shows the old one reads it again. One
	 * that was read keeps what it said. Never throws: the change itself was saved.
	 *
	 * @param callable $read Reads the notices as they are now, by id.
	 * @phpstan-param callable(): array<array-key,array{participantName:string,part:string,role:string,date:string,...}> $read
	 */
	public static function rewrite_publisher_requests( callable $read ): void {
		global $wpdb;
		try {
			if ( ! self::can_record() ) {
				return;
			}
			$table = Tables::name( 'notifications' );
			foreach ( $read() as $notice_id => $notice ) {
				foreach ( self::unread_copies( self::PUBLISHER_REQUEST, (string) $notice_id ) as $row ) {
					$id      = (string) $row['id'];
					$payload = Security::decrypt_json( (string) $row['payload_encrypted'], self::AEAD_PURPOSE, $id, null );
					$payload = array(
						'body'           => self::clip( self::publisher_request_body( $notice ), self::MAX_BODY_CHARS ),
						'occurrenceDate' => $notice['date'],
					) + $payload;
					Db::assert_write(
						$wpdb->update(
							$table,
							array(
								'payload_encrypted' => Security::encrypt_json( $payload, self::AEAD_PURPOSE, $id, null ),
								'occurrence_date'   => $notice['date'],
							),
							array(
								'id'      => $id,
								// Read meanwhile: it keeps what the person saw.
								'read_at' => null,
							)
						),
						'A request notice could not be written again.'
					);
				}
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_rewrite', self::PUBLISHER_REQUEST . '_failed' );
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * Tell the people who can answer it that a territory card was asked for.
	 *
	 * Names who asked (the publisher, or the group) and the card when one was
	 * named, as the Card requests list does; never the note.
	 *
	 * @param string   $request_id Request identifier.
	 * @param callable $read       Reads the request and who is told about it, or null when nobody is.
	 * @phpstan-param callable(): (array{participantId:string,requesterName:string,groupLabel:string,territoryNumber:int|null,territoryLocality:string,recipients:list<string>}|null) $read
	 */
	public static function record_territory_request( string $request_id, callable $read ): void {
		self::record_request(
			self::TERRITORY_REQUEST,
			$request_id,
			static function () use ( $read ): ?array {
				$request = $read();
				if ( null === $request ) {
					return null;
				}
				$own  = '' !== $request['participantId'];
				$who  = self::clip( self::clean_text( $own ? $request['requesterName'] : $request['groupLabel'] ), self::MAX_NAME_CHARS );
				$who  = '' !== $who ? $who : ( $own ? 'A publisher' : 'A group' );
				$card = 'a territory card';
				if ( null !== $request['territoryNumber'] ) {
					$locality = self::clip( self::clean_text( $request['territoryLocality'] ), self::MAX_PART_CHARS );
					$card     = sprintf( 'Territory %d', $request['territoryNumber'] ) . ( '' === $locality ? '' : " ($locality)" );
				}
				return array(
					'recipients' => $request['recipients'],
					'category'   => 'territory',
					'subject'    => $own ? $request['participantId'] : null,
					'title'      => 'Territory card request',
					'body'       => sprintf( '%s asked for %s.', $who, $card ),
					'date'       => null,
				);
			}
		);
	}

	/**
	 * Tell the Coordinator and Secretary that an elder's notice, or a change to
	 * one, waits for their approval.
	 *
	 * Names who wrote it and nothing else: what it says, and whom it is for, is
	 * read on the Notice Board, never in an Inbox or an alert.
	 *
	 * @param string   $proposal_id Identifier of what waits.
	 * @param callable $read        Reads who wrote it and who is told, or null when it no longer waits.
	 * @phpstan-param callable(): (array{participantId:string,authorName:string,change:bool,recipients:list<string>}|null) $read
	 */
	public static function record_notice_proposal( string $proposal_id, callable $read ): void {
		self::record_request(
			self::NOTICE_PROPOSAL,
			$proposal_id,
			static function () use ( $read ): ?array {
				$proposal = $read();
				if ( null === $proposal ) {
					return null;
				}
				$who = self::clip( self::clean_text( $proposal['authorName'] ), self::MAX_NAME_CHARS );
				$who = '' === $who ? 'An elder' : $who;
				return array(
					'recipients' => self::active_participant_ids( $proposal['recipients'] ),
					'category'   => 'notice_board',
					'subject'    => '' === $proposal['participantId'] ? null : $proposal['participantId'],
					'title'      => 'A notice waits for approval',
					'body'       => sprintf( $proposal['change'] ? '%s changed a notice. It waits for your approval on the Notice Board.' : '%s wrote a notice. It waits for your approval on the Notice Board.', $who ),
					'date'       => null,
				);
			}
		);
	}

	/**
	 * Tell an elder that the notice they sent was approved or not. Never throws.
	 *
	 * @param string $participant_id Who wrote it.
	 * @param bool   $change         Whether it was a change to a notice.
	 * @param bool   $approved       The answer.
	 * @param bool   $has_reason     Whether there is a reason to read. It is on the Notice Board only: an
	 *                               item can show in a phone's notification, and that holds no such text.
	 */
	public static function record_notice_answer( string $participant_id, bool $change, bool $approved, bool $has_reason = false ): void {
		if ( ! self::can_record() ) {
			return;
		}
		try {
			$recipients = self::active_participant_ids( array( $participant_id ) );
			if ( array() === $recipients ) {
				return;
			}
			$what  = $change ? 'Your change to a notice' : 'Your notice';
			$kind  = $approved ? 'notice_approved' : 'notice_declined';
			$title = $what . ( $approved ? ' was approved' : ' was not approved' );
			$body  = $approved
				? $what . ' was approved and is on the Notice Board now.'
				: $what . ' was not approved, so it is not on the Notice Board. ' . ( $has_reason
					? 'Open the Notice Board to read why, or speak to the coordinator or secretary.'
					: 'Speak to the coordinator or secretary.' );
			self::dispatch_rows(
				array_map(
					static fn ( string $recipient_id ): array => array(
						'recipient_id' => $recipient_id,
						'kind'         => $kind,
						'category'     => 'notice_board',
						'subject_id'   => $participant_id,
						'title'        => $title,
						'body'         => $body,
						// Apps from before this kind open the Overview; the others open the Notice Board.
						'target_tab'   => 'assignments',
					),
					$recipients
				),
				'notice_answer_failed'
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'notice_answer_failed' );
		} finally {
			// The answer itself was saved: what comes after it must not read this as its own failure.
			Db::clear_error();
		}
	}

	/**
	 * Remind whoever plans a schedule that names still wait to be published.
	 *
	 * Says which month and how many names, and names nobody.
	 *
	 * @param string $schedule   One of Schedule_Drafts::CAPABILITIES' keys.
	 * @param string $month      Month (YYYY-MM).
	 * @param int    $waiting    How many names wait.
	 * @param string $first_date The first coming date with one (Y-m-d).
	 * @param array  $recipients Publishers to tell.
	 * @phpstan-param list<string> $recipients
	 */
	public static function record_schedule_draft_reminder( string $schedule, string $month, int $waiting, string $first_date, array $recipients ): void {
		if ( ! self::can_record() ) {
			return;
		}
		try {
			[ $name, $category ] = self::schedule_name_and_category( $schedule );

			$period = self::period_label( (int) substr( $month, 5, 2 ), (int) substr( $month, 0, 4 ) );
			$title  = 'A schedule is not published yet';
			$body   = sprintf(
				1 === $waiting ? 'The %1$s for %2$s has %3$d name that nobody else can see yet. It is for %4$s. Publish it in WordPress or in the newest version of the app when it is ready.' : 'The %1$s for %2$s has %3$d names that nobody else can see yet. The first is for %4$s. Publish it in WordPress or in the newest version of the app when it is ready.',
				$name,
				$period,
				$waiting,
				gmdate( 'l j F', (int) strtotime( $first_date . ' UTC' ) )
			);
			self::dispatch_rows(
				array_map(
					static fn ( string $recipient_id ): array => array(
						'recipient_id'    => $recipient_id,
						'kind'            => self::SCHEDULE_DRAFT,
						'category'        => $category,
						'occurrence_date' => $first_date,
						'title'           => $title,
						'body'            => $body,
						// Apps from before this kind open the Overview; the others open the schedule.
						'target_tab'      => 'assignments',
						'month'           => (int) substr( $month, 5, 2 ),
						'year'            => (int) substr( $month, 0, 4 ),
					),
					self::active_participant_ids( $recipients )
				),
				'schedule_draft_failed'
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'schedule_draft_failed' );
		}
	}

	/**
	 * Send a one-time inbox notification and Web Push alert for the emergency
	 * info request.
	 *
	 * @param array<int,string> $recipient_ids Connected participant IDs who can edit their family emergency info.
	 * @param string            $message       Plain-text message shown in the request card.
	 * @return int How many people really got the notification.
	 */
	public static function record_emergency_info_request( array $recipient_ids, string $message ): int {
		try {
			if ( ! self::can_record() ) {
				return 0;
			}
			$recipients = self::active_participant_ids( array_values( $recipient_ids ) );
			$title      = 'Update family emergency details';
			$body       = '' !== trim( $message ) ? $message : Emergency_Info_Request::DEFAULT_MESSAGE;
			return self::dispatch_rows(
				array_map(
					static fn( string $recipient_id ): array => array(
						'recipient_id' => $recipient_id,
						'kind'         => self::EMERGENCY_INFO_REQUEST,
						'category'     => 'emergency',
						'title'        => $title,
						'body'         => $body,
						'target_tab'   => 'assignments',
					),
					$recipients
				),
				'emergency_info_request_failed'
			);
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'emergency_info_request_failed' );
			return 0;
		}
	}

	/**
	 * Mark the unread notifications of the emergency info request read, once
	 * nobody has to answer them any more: the family has answered, the request
	 * is switched off, or everyone is asked again and gets a new one. Never
	 * throws: what was saved stays saved whatever happens here.
	 *
	 * @param string|null $family_id The family that has answered, or null for everyone's.
	 */
	public static function retire_emergency_info_request( ?string $family_id = null ): void {
		if ( null === $family_id ) {
			self::mark_emergency_info_requests_read( '', array() );
			return;
		}
		self::mark_emergency_info_requests_read(
			'AND EXISTS (SELECT 1 FROM %i m WHERE m.participant_id = n.recipient_participant_id AND m.family_id = %s)',
			array( Tables::name( 'emergency_family_members' ), $family_id )
		);
	}

	/**
	 * Mark the request's unread notifications read of everyone who may no longer
	 * answer for a family: it was deleted, they were taken out of it, or someone
	 * else is its primary contact now. The rule is Emergency::can_edit_household().
	 * Never throws.
	 */
	public static function retire_unanswerable_emergency_info_requests(): void {
		self::mark_emergency_info_requests_read(
			'AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.participant_id = n.recipient_participant_id AND (m.is_primary_contact = 1 OR m.can_report_for_family = 1))',
			array( Tables::name( 'emergency_family_members' ) )
		);
	}

	/**
	 * Mark the request's unread notifications of some people read. Never throws.
	 *
	 * @param string            $whose Fixed SQL that narrows the notifications `n`, or '' for everyone's.
	 * @param array<int,string> $args  Its values.
	 */
	private static function mark_emergency_info_requests_read( string $whose, array $args ): void {
		global $wpdb;
		try {
			if ( ! self::can_record() ) {
				return;
			}
			$table = Tables::name( 'notifications' );
			Db::clear_error();
			$people = $wpdb->get_col(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the values of $whose.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is fixed SQL of this class.
					"SELECT DISTINCT n.recipient_participant_id FROM %i n WHERE n.kind = %s AND n.read_at IS NULL $whose",
					$table,
					self::EMERGENCY_INFO_REQUEST,
					...$args
				)
			);
			if ( Db::has_error() || ! is_array( $people ) ) {
				do_action( 'clm_overseer_internal_error', 'notifications_retire', 'emergency_info_request_failed' );
				return;
			}
			foreach ( array_chunk( array_map( 'strval', $people ), 200 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				Db::assert_write(
					$wpdb->query(
						// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated recipient list.
						$wpdb->prepare(
							// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
							"UPDATE %i SET read_at = %s WHERE kind = %s AND read_at IS NULL AND recipient_participant_id IN ($placeholders)",
							$table,
							Input::now(),
							self::EMERGENCY_INFO_REQUEST,
							...$chunk
						)
					),
					'The emergency info notifications could not be marked as read.'
				);
				self::forget_read_alerts( $chunk );
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_retire', 'emergency_info_request_failed' );
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * What a schedule is called in a reminder, and the category of its items.
	 *
	 * @param string $schedule One of Schedule_Drafts::CAPABILITIES' keys.
	 * @return array{0:string,1:string}
	 */
	private static function schedule_name_and_category( string $schedule ): array {
		return match ( $schedule ) {
			Schedule_Drafts::MIDWEEK => array( 'midweek meeting schedule', 'midweek_part' ),
			Schedule_Drafts::SUPPORT => array( 'support roster', 'support_duty' ),
			Schedule_Drafts::SERVICE => array( 'field service schedule', 'field_service_meeting' ),
			default                  => array( 'public talk schedule', 'public_talk' ),
		};
	}

	/**
	 * Take the unread reminders that a month is not published out of every
	 * Inbox once it is, before anything says so again. Never throws: the month
	 * is published whatever happens here.
	 *
	 * @param string $schedule One of Schedule_Drafts::CAPABILITIES' keys.
	 * @param string $month    Month (YYYY-MM).
	 */
	public static function retire_schedule_draft( string $schedule, string $month ): void {
		global $wpdb;
		try {
			if ( ! self::can_record() ) {
				return;
			}
			Db::clear_error();
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, recipient_participant_id, kind, category, occurrence_date, payload_encrypted, created_at, read_at FROM %i WHERE kind = %s AND category = %s AND read_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 500',
					Tables::name( 'notifications' ),
					self::SCHEDULE_DRAFT,
					self::schedule_name_and_category( $schedule )[1]
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				do_action( 'clm_overseer_internal_error', 'notifications_retire', 'schedule_draft_failed' );
				return;
			}
			$rows = array_values(
				array_filter(
					$rows,
					static function ( array $row ) use ( $month ): bool {
						$item = self::shape_row( $row );
						return null !== $item && sprintf( '%04d-%02d', (int) $item['year'], (int) $item['month'] ) === $month;
					}
				)
			);
			self::delete_unread_requests( $rows );
			self::forget_alerts( $rows );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_retire', 'schedule_draft_failed' );
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * Store one item for each person told about a request, and alert their
	 * devices together with any other request made within two minutes.
	 *
	 * Each item's id comes from the request and the person, so a request is
	 * never told to the same person twice, and every unread copy can be found
	 * when the request is answered. The request's own id is kept inside the
	 * encrypted payload, for telling later whether it still needs an answer.
	 *
	 * @param string   $kind       One of REQUEST_KINDS.
	 * @param string   $request_id Request identifier.
	 * @param callable $read       Reads what to store and for whom, or null for nobody.
	 * @phpstan-param callable(): (array{recipients:list<string>,category:string,subject:string|null,title:string,body:string,date:string|null,assignment?:string}|null) $read
	 */
	private static function record_request( string $kind, string $request_id, callable $read ): void {
		global $wpdb;
		try {
			if ( ! self::can_record() ) {
				return;
			}
			$notice = $read();
			if ( null === $notice || array() === $notice['recipients'] ) {
				return;
			}
			$table = Tables::name( 'notifications' );
			$ids   = array();
			foreach ( $notice['recipients'] as $recipient_id ) {
				$ids[ self::request_item_prefix( $kind, $request_id ) . substr( hash( 'sha256', $recipient_id ), 0, 32 ) ] = $recipient_id;
			}
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
			Db::clear_error();
			$told = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per id.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per id.
					"SELECT id FROM %i WHERE id IN ($placeholders)",
					$table,
					...array_keys( $ids )
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $told ) ) {
				// Not knowing who was told already, nobody is told twice.
				do_action( 'clm_overseer_internal_error', 'notifications_record', $kind . '_failed' );
				return;
			}
			$items = array();
			foreach ( array_diff_key( $ids, array_flip( array_column( $told, 'id' ) ) ) as $id => $recipient_id ) {
				$items[] = array(
					'id'              => (string) $id,
					'recipient_id'    => $recipient_id,
					'kind'            => $kind,
					'category'        => $notice['category'],
					'subject_id'      => $notice['subject'],
					'occurrence_date' => $notice['date'],
					'title'           => $notice['title'],
					'body'            => $notice['body'],
					// Apps from before this kind open the Overview; the others know where the request is.
					'target_tab'      => 'assignments',
					'request_id'      => $request_id,
					'assignment_id'   => $notice['assignment'] ?? null,
				);
			}
			self::dispatch_rows( $items, $kind . '_failed', self::REQUEST_ALERT_DELAY, true );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', $kind . '_failed' );
		} finally {
			// The request itself was saved: what comes after it must not read this as its own failure.
			Db::clear_error();
		}
	}

	/**
	 * Remove a request that was answered or withdrawn from every Inbox where
	 * it is still unread. What someone has already read stays with them. Never
	 * throws: the answer is saved whatever happens here, and
	 * left_out() catches what this misses.
	 *
	 * @param string $kind       One of REQUEST_KINDS.
	 * @param string $request_id Request identifier.
	 */
	public static function retire_request( string $kind, string $request_id ): void {
		try {
			if ( ! self::table_exists() ) {
				return;
			}
			$rows = self::unread_copies( $kind, $request_id );
			self::delete_unread_requests( $rows );
			self::forget_alerts( $rows );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_retire', $kind . '_failed' );
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * Remove unread requests that closed without anyone answering them (the
	 * day of the part has passed), and the waiting alerts for requests that
	 * closed or are hidden because someone else has the part now. Nothing is
	 * written when that happens, so this looks: in the hourly job and before
	 * the waiting Inbox alerts are sent. Never throws.
	 *
	 * @param int      $limit                   Maximum rows to look at per pass, newest first.
	 * @param string[] $also_check_participants Additional participants with waiting inbox alerts to clear if empty.
	 * @return int Count of items removed.
	 */
	public static function retire_closed_requests( int $limit = 500, array $also_check_participants = array() ): int {
		global $wpdb;
		try {
			if ( ! self::can_record() ) {
				return 0;
			}
			$placeholders = implode( ',', array_fill( 0, count( self::REQUEST_KINDS ), '%s' ) );
			$clamped      = max( 1, min( 500, $limit ) );
			$table        = Tables::name( 'notifications' );
			$params       = array_merge( self::REQUEST_KINDS, array( $clamped ) );
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per kind.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per kind.
					"SELECT id, recipient_participant_id, kind, request_id FROM %i WHERE read_at IS NULL AND kind IN ($placeholders) ORDER BY created_at DESC, id DESC LIMIT %d",
					$table,
					...$params
				),
				ARRAY_A
			);
			if ( ( Db::has_error() || ! is_array( $rows ) ) && self::is_missing_request_id_column_error() ) {
				Db::clear_error();
				$rows = $wpdb->get_results(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per kind.
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per kind.
						"SELECT id, recipient_participant_id, kind, payload_encrypted FROM %i WHERE read_at IS NULL AND kind IN ($placeholders) ORDER BY created_at DESC, id DESC LIMIT %d",
						$table,
						...$params
					),
					ARRAY_A
				);
			}
			if ( Db::has_error() || ! is_array( $rows ) ) {
				do_action( 'clm_overseer_internal_error', 'notifications_retire', 'closed_requests_failed' );
				return 0;
			}
			$left_out = self::not_waiting( $rows );
			self::delete_unread_requests( $left_out['closed'] );
			$people = array_values(
				array_unique(
					array_merge(
						array_map( 'strval', array_column( $left_out['closed'], 'recipient_participant_id' ) ),
						array_map( 'strval', array_column( $left_out['hidden'], 'recipient_participant_id' ) ),
						array_map( 'strval', $also_check_participants )
					)
				)
			);
			if ( array() !== $people ) {
				Web_Push::forget_empty_inboxes( $people, array_map( 'strval', array_column( $left_out['hidden'], 'id' ) ) );
			}
			return count( $left_out['closed'] );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_retire', 'closed_requests_failed' );
			return 0;
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * Drop the alerts still waiting for people who have nothing unread any more:
	 * they read it before the alert went. Never throws.
	 *
	 * @param string[] $participant_ids People with a waiting alert.
	 */
	public static function forget_read_alerts( array $participant_ids ): void {
		try {
			if ( ! self::can_record() ) {
				return;
			}
			foreach ( array_chunk( array_values( $participant_ids ), 200 ) as $chunk ) {
				self::forget_alerts( array_map( static fn( string $id ): array => array( 'recipient_participant_id' => $id ), $chunk ) );
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_retire', 'read_alerts_failed' );
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * The unread requests one Inbox leaves out, because nobody has to answer
	 * them now. None when that cannot be read, so the Inbox still opens.
	 *
	 * A closed one is gone for good, and is deleted here when the caller may
	 * write. One that is hidden because someone else has the part keeps its
	 * row, unread, and shows again if the part goes back, as the request itself
	 * does.
	 *
	 * @param string $participant_id Whose Inbox it is.
	 * @param bool   $retire         Delete the closed ones, and the alert of an Inbox left with nothing unread.
	 * @return list<string> Item ids.
	 */
	private static function left_out( string $participant_id, bool $retire = false ): array {
		$ids = array();
		try {
			$rows = self::not_waiting( self::unread_requests_of( array( $participant_id ) ) );
			$ids  = array_map( 'strval', array_column( array_merge( $rows['closed'], $rows['hidden'] ), 'id' ) );
			if ( $retire && array() !== $ids ) {
				self::delete_unread_requests( $rows['closed'] );
				Web_Push::forget_empty_inboxes( array( $participant_id ), array_map( 'strval', array_column( $rows['hidden'], 'id' ) ) );
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_retire', 'closed_requests_failed' );
		}
		return $ids;
	}

	/**
	 * The end of a WHERE that leaves some items out; '' for none. Its values follow the others'.
	 *
	 * @param string[] $ids Item ids.
	 */
	private static function except( array $ids ): string {
		return array() === $ids ? '' : ' AND id NOT IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')';
	}

	/**
	 * Some people's unread request items.
	 *
	 * @param string[] $participant_ids Recipients.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function unread_requests_of( array $participant_ids ): array {
		global $wpdb;
		$people = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
		$kinds  = implode( ',', array_fill( 0, count( self::REQUEST_KINDS ), '%s' ) );
		$table  = Tables::name( 'notifications' );
		$params = array_merge( array_values( $participant_ids ), self::REQUEST_KINDS );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per person and per kind.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per person and per kind.
				"SELECT id, recipient_participant_id, kind, request_id FROM %i WHERE recipient_participant_id IN ($people) AND read_at IS NULL AND kind IN ($kinds) ORDER BY created_at DESC, id DESC LIMIT 500",
				$table,
				...$params
			),
			ARRAY_A
		);
		if ( ( Db::has_error() || ! is_array( $rows ) ) && self::is_missing_request_id_column_error() ) {
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per person and per kind.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per person and per kind.
					"SELECT id, recipient_participant_id, kind, payload_encrypted FROM %i WHERE recipient_participant_id IN ($people) AND read_at IS NULL AND kind IN ($kinds) ORDER BY created_at DESC, id DESC LIMIT 500",
					$table,
					...$params
				),
				ARRAY_A
			);
		}
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Request notices could not be read safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * The unread items about one request, one for each person told.
	 *
	 * @param string $kind       One of REQUEST_KINDS.
	 * @param string $request_id Request identifier.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function unread_copies( string $kind, string $request_id ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, recipient_participant_id, payload_encrypted FROM %i WHERE id LIKE %s AND read_at IS NULL',
				Tables::name( 'notifications' ),
				$wpdb->esc_like( self::request_item_prefix( $kind, $request_id ) ) . '%'
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Request notices could not be read safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Which unread request items are about a request nobody has to answer now:
	 * closed for good, or hidden while someone else has the part.
	 *
	 * @param array<int,array<string,mixed>> $rows Stored rows of REQUEST_KINDS.
	 * @return array{closed:list<array<string,mixed>>,hidden:list<array<string,mixed>>}
	 * @throws \RuntimeException When the requests cannot be read safely.
	 */
	private static function not_waiting( array $rows ): array {
		$by_kind        = array();
		$legacy_rows    = array();
		$need_envelopes = array();
		foreach ( $rows as $row ) {
			$stored_request_id = $row['request_id'] ?? null;
			if ( is_string( $stored_request_id ) && '' !== $stored_request_id ) {
				if ( 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $stored_request_id ) ) {
					$by_kind[ (string) $row['kind'] ][ $stored_request_id ][] = $row;
				}
				continue;
			}
			$legacy_rows[] = $row;
			$envelope      = $row['payload_encrypted'] ?? null;
			if ( ! is_string( $envelope ) || '' === $envelope ) {
				$row_id = (string) ( $row['id'] ?? '' );
				if ( '' !== $row_id ) {
					$need_envelopes[] = $row_id;
				}
			}
		}
		if ( array() !== $legacy_rows ) {
			$fetched_envelopes = array() !== $need_envelopes ? self::payloads_by_id( $need_envelopes ) : array();
			foreach ( $legacy_rows as $row ) {
				$row_id   = (string) ( $row['id'] ?? '' );
				$envelope = is_string( $row['payload_encrypted'] ?? null ) && '' !== $row['payload_encrypted']
					? (string) $row['payload_encrypted']
					: ( $fetched_envelopes[ $row_id ] ?? '' );
				if ( '' === $envelope ) {
					continue;
				}
				try {
					$payload = Security::decrypt_json( $envelope, self::AEAD_PURPOSE, $row_id, null );
				} catch ( \Throwable ) {
					// Unreadable: shape_row() says so and leaves it out.
					continue;
				}
				$request_id = $payload['requestId'] ?? null;
				if ( is_string( $request_id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $request_id ) ) {
					$by_kind[ (string) $row['kind'] ][ $request_id ][] = $row;
				}
			}
		}
		$out = array(
			'closed' => array(),
			'hidden' => array(),
		);
		foreach ( $by_kind as $kind => $requests ) {
			$open = Request_Notices::open_requests( $kind, array_map( 'strval', array_keys( $requests ) ) );
			foreach ( $requests as $request_id => $items ) {
				if ( true !== ( $open[ $request_id ] ?? null ) ) {
					$state         = isset( $open[ $request_id ] ) ? 'hidden' : 'closed';
					$out[ $state ] = array_merge( $out[ $state ], $items );
				}
			}
		}
		return $out;
	}

	/**
	 * Fetch encrypted payloads for legacy unread request rows whose request_id is NULL.
	 *
	 * @param string[] $ids Notification identifiers.
	 * @return array<string,string> Encrypted payload keyed by notification id.
	 * @throws \RuntimeException When payloads cannot be read safely.
	 */
	private static function payloads_by_id( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( $ids ) );
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per id.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per id.
				"SELECT id, payload_encrypted FROM %i WHERE id IN ($placeholders)",
				Tables::name( 'notifications' ),
				...$ids
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Request notices could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['id'], $row['payload_encrypted'] ) && is_string( $row['payload_encrypted'] ) ) {
				$out[ (string) $row['id'] ] = $row['payload_encrypted'];
			}
		}
		return $out;
	}

	/**
	 * Whether the last database error indicates a pre-migration notifications table without request_id.
	 */
	private static function is_missing_request_id_column_error(): bool {
		global $wpdb;
		$error = is_object( $wpdb ) && isset( $wpdb->last_error ) && is_string( $wpdb->last_error )
			? strtolower( $wpdb->last_error )
			: '';
		return str_contains( $error, 'unknown column' ) && str_contains( $error, 'request_id' );
	}

	/**
	 * Delete some unread request items.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows with their id.
	 * @throws \RuntimeException When they cannot be deleted.
	 */
	private static function delete_unread_requests( array $rows ): void {
		global $wpdb;
		$ids = array_map( 'strval', array_column( $rows, 'id' ) );
		if ( array() === $ids ) {
			return;
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		$deleted = $wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per id.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per id.
				"DELETE FROM %i WHERE read_at IS NULL AND id IN ($placeholders)",
				Tables::name( 'notifications' ),
				...$ids
			)
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Request notices could not be removed.' );
		}
	}

	/**
	 * Drop the alert that waits for the recipients of some items, where their
	 * Inbox has nothing unread to show. A hidden item is nothing to show.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows with their recipient_participant_id.
	 * @throws \RuntimeException When their other items cannot be read safely.
	 */
	private static function forget_alerts( array $rows ): void {
		$people = array_values( array_unique( array_map( 'strval', array_column( $rows, 'recipient_participant_id' ) ) ) );
		if ( array() === $people ) {
			return;
		}
		$hidden = self::not_waiting( self::unread_requests_of( $people ) )['hidden'];
		Web_Push::forget_empty_inboxes( $people, array_map( 'strval', array_column( $hidden, 'id' ) ) );
	}

	/**
	 * What the id of every item about one request starts with (32 characters).
	 *
	 * @param string $kind       One of REQUEST_KINDS.
	 * @param string $request_id Request identifier.
	 */
	private static function request_item_prefix( string $kind, string $request_id ): string {
		return substr( hash( 'sha256', $kind . ':' . $request_id ), 0, 31 ) . '-';
	}

	/**
	 * A month as people read it, such as "January 2027".
	 *
	 * @param int $month Month (1-12).
	 * @param int $year  Year.
	 */
	private static function period_label( int $month, int $year ): string {
		$period = \DateTimeImmutable::createFromFormat( '!Y-n', sprintf( '%04d-%d', $year, $month ), new \DateTimeZone( 'UTC' ) );
		return false !== $period ? $period->format( 'F Y' ) : sprintf( '%04d-%02d', $year, $month );
	}

	/**
	 * Read the name and gender of a publisher named in a report alert.
	 *
	 * @param string $participant_id Publisher identifier.
	 * @return array<string,mixed>|null Row, or null when there is none.
	 */
	private static function report_person( string $participant_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT first_name, last_name, gender FROM %i WHERE id = %s',
				Tables::name( 'participants' ),
				$participant_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * A publisher's full name for a report alert, clipped; empty when unknown.
	 *
	 * @param array<string,mixed>|null $row Row from report_person().
	 */
	private static function report_person_name( ?array $row ): string {
		return null === $row
			? ''
			: self::clip( self::clean_text( trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ) ), self::MAX_LABEL_CHARS );
	}

	/**
	 * Record one or more assignment change notifications (assigned, removed, or moved).
	 *
	 * Past-only dates are skipped silently so historical edits or cleanups never
	 * alert participants.
	 *
	 * @param array $events Assignment events to record.
	 * @phpstan-param list<array{
	 *   recipientId:string,
	 *   kind:string,
	 *   category:string,
	 *   label:string,
	 *   occurrenceDate:?string,
	 *   previousDate:?string,
	 *   context?:string
	 * }> $events
	 */
	public static function record_assignment_events( array $events ): void {
		if ( array() === $events || ! self::can_record() ) {
			return;
		}
		try {
			$today = Input::today();
			$items = array();

			foreach ( $events as $event ) {
				$recipient_id = trim( (string) ( $event['recipientId'] ?? '' ) );
				$kind         = (string) ( $event['kind'] ?? '' );
				$category     = (string) ( $event['category'] ?? '' );
				$label        = self::clip( self::clean_text( (string) ( $event['label'] ?? '' ) ), self::MAX_LABEL_CHARS );
				$occ_date     = isset( $event['occurrenceDate'] ) && '' !== (string) $event['occurrenceDate'] ? (string) $event['occurrenceDate'] : null;
				$prev_date    = isset( $event['previousDate'] ) && '' !== (string) $event['previousDate'] ? (string) $event['previousDate'] : null;
				$context      = self::clip( self::clean_text( (string) ( $event['context'] ?? '' ) ), self::MAX_CONTEXT_CHARS );

				if (
					'' === $recipient_id
					|| '' === $label
					|| ! in_array( $kind, array( 'assignment_assigned', 'assignment_removed', 'assignment_moved' ), true )
					|| ! in_array( $category, self::CATEGORIES, true )
				) {
					continue;
				}

				if ( null !== $occ_date && $occ_date < $today && ( null === $prev_date || $prev_date < $today ) ) {
					continue;
				}

				[ $title, $body ] = self::format_assignment_copy( $kind, $label, $occ_date, $prev_date, $context );
				$items[]          = array(
					'recipient_id'    => $recipient_id,
					'kind'            => $kind,
					'category'        => $category,
					'occurrence_date' => $occ_date,
					'title'           => $title,
					'body'            => $body,
					'target_tab'      => 'assignments',
					'previous_date'   => 'assignment_moved' === $kind ? $prev_date : null,
				);
			}

			self::dispatch_rows( $items, 'assignment_failed' );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_record', 'assignment_failed' );
		}
	}

	/**
	 * Record assignment change notifications once the outermost transaction commits.
	 *
	 * Every domain write that emits inbox items goes through this (or its own
	 * Db::after_commit), so a batch such as a public-talk Autofill or import
	 * never inserts notifications, locks push subscriptions or writes the cron
	 * option inside its open transaction, and a rolled-back row sends nothing.
	 * Outside a transaction it records at once.
	 *
	 * @param array $events Assignment events, as record_assignment_events() takes them.
	 * @phpstan-param list<array{
	 *   recipientId:string,
	 *   kind:string,
	 *   category:string,
	 *   label:string,
	 *   occurrenceDate:?string,
	 *   previousDate:?string,
	 *   context?:string
	 * }> $events
	 */
	public static function queue_assignment_events( array $events ): void {
		if ( array() === $events ) {
			return;
		}
		Db::after_commit(
			static function () use ( $events ): void {
				self::record_assignment_events( $events );
			}
		);
	}

	/**
	 * Return the newest inbox notifications for one participant.
	 *
	 * @param string $participant_id Recipient participant identifier.
	 * @param int    $limit          Maximum rows to read.
	 * @return array{items:list<array<string,mixed>>,unreadCount:int,version:string}
	 * @throws \RuntimeException When the inbox cannot be read safely.
	 */
	public static function list_for_participant( string $participant_id, int $limit = self::MAX_LIST_ITEMS ): array {
		$participant_id = Input::id( $participant_id, 'participantId' );
		$limit          = max( 1, min( self::MAX_LIST_ITEMS, $limit ) );
		if ( ! self::table_exists() ) {
			return array(
				'items'       => array(),
				'unreadCount' => 0,
				'version'     => '',
			);
		}

		$left_out = self::left_out( $participant_id, true );
		return self::list_for_participant_with_left_out( $participant_id, $limit, $left_out );
	}

	/**
	 * Return the newest inbox notifications for one participant using already-computed left-out ids.
	 *
	 * @param string   $participant_id Recipient participant identifier.
	 * @param int      $limit          Maximum rows to read.
	 * @param string[] $left_out       Ids of unread request items left out of the inbox.
	 * @return array{items:list<array<string,mixed>>,unreadCount:int,version:string}
	 * @throws \RuntimeException When the inbox cannot be read safely.
	 */
	private static function list_for_participant_with_left_out( string $participant_id, int $limit, array $left_out ): array {
		global $wpdb;
		$table = Tables::name( 'notifications' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, kind, category, occurrence_date, payload_encrypted, created_at, read_at
				 FROM %i
				 WHERE recipient_participant_id = %s
				 ORDER BY created_at DESC, id DESC
				 LIMIT %d',
				$table,
				$participant_id,
				$limit + count( $left_out )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Inbox notifications could not be read safely.' );
		}
		$rows = array_slice( array_filter( $rows, static fn ( mixed $row ): bool => is_array( $row ) && ! in_array( $row['id'] ?? '', $left_out, true ) ), 0, $limit );

		Db::clear_error();
		$unread = $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- except() has one %s per id left out.
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE recipient_participant_id = %s AND read_at IS NULL' . self::except( $left_out ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
				$table,
				$participant_id,
				...$left_out
			)
		);
		if ( Db::has_error() || ! is_numeric( $unread ) ) {
			throw new \RuntimeException( 'Inbox unread count could not be read safely.' );
		}

		$items = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$item = self::shape_row( $row );
			if ( null !== $item ) {
				$items[] = $item;
			}
		}

		return array(
			'items'       => $items,
			'unreadCount' => max( 0, (int) $unread ),
			'version'     => self::version( $participant_id, $left_out ),
		);
	}

	/**
	 * What an alert says about the newest unread items in one person's inbox.
	 *
	 * For the encrypted text of a web app's alert only: the push service gets
	 * no part of it. A part that was taken away again is not said to be new,
	 * also when the person has read that it was. Null when nothing came in the last day, or when it cannot
	 * be read; the alert then only says that there is something new.
	 *
	 * @param string $participant_id Recipient participant identifier.
	 * @return array{title:string,body:string}|null
	 */
	public static function alert_for_participant( string $participant_id ): ?array {
		global $wpdb;
		if ( '' === $participant_id || ! self::can_record() ) {
			return null;
		}
		try {
			$left_out = self::left_out( $participant_id );
			$since    = gmdate( 'Y-m-d H:i:s', (int) strtotime( Input::now() . ' UTC' ) - self::ALERT_SECONDS );
			Db::clear_error();
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- except() has one %s per id left out.
				$wpdb->prepare(
					'SELECT id, kind, category, occurrence_date, payload_encrypted, created_at, read_at
					 FROM %i
					 WHERE recipient_participant_id = %s AND (read_at IS NULL OR kind = %s) AND created_at >= %s' . self::except( $left_out ) . ' ORDER BY created_at DESC, occurrence_date ASC, id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
					Tables::name( 'notifications' ),
					$participant_id,
					'assignment_removed',
					$since,
					...array_merge( $left_out, array( 2 * self::MAX_ALERT_ITEMS ) )
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $rows ) ) {
				return null;
			}
			// Newest first: of a part that was given and taken away, only what came last is said.
			$items = array();
			$last  = array();
			foreach ( array_filter( array_map( array( self::class, 'shape_row' ), $rows ) ) as $item ) {
				$part = match ( $item['kind'] ) {
					'assignment_assigned' => self::NO_LONGER . $item['body'],
					'assignment_removed'  => (string) $item['body'],
					default               => (string) $item['id'],
				};
				if ( null === $item['readAt'] && ! isset( $last[ $part ] ) ) {
					$items[] = $item;
				}
				$last[ $part ] = true;
			}
			return self::alert_copy( array_slice( $items, 0, self::MAX_ALERT_ITEMS ) );
		} catch ( \Throwable ) {
			return null;
		} finally {
			Db::clear_error();
		}
	}

	/**
	 * The words of an alert about some inbox items, newest first.
	 *
	 * @param array $items Shaped items.
	 * @phpstan-param list<array<string,mixed>> $items
	 * @return array{title:string,body:string}|null
	 */
	private static function alert_copy( array $items ): ?array {
		if ( array() === $items ) {
			return null;
		}
		$own     = static fn ( array $item ): bool => in_array( $item['kind'], self::OWN_KINDS, true );
		$heading = static fn ( array $item ): string => $own( $item ) ? (string) $item['title'] : ( self::ALERT_HEADINGS[ (string) $item['kind'] ] ?? self::ALERT_HEADING );
		$count   = count( $items );
		if ( 1 === $count ) {
			return array(
				'title' => $heading( $items[0] ),
				'body'  => $own( $items[0] ) ? self::clip( (string) $items[0]['body'], self::MAX_ALERT_BODY ) : self::ALERT_OPEN,
			);
		}
		// All the parts of a schedule that was published: the title says what they are, so each line is one part.
		$assigned = array() === array_filter( $items, static fn ( array $item ): bool => 'assignment_assigned' !== $item['kind'] );
		$lines    = array();
		foreach ( $items as $item ) {
			$line = $own( $item ) ? (string) $item['body'] : '';
			$line = $assigned ? $line : $heading( $item ) . ( '' === $line ? '' : ': ' . $line );
			// The reminder to publish says the month and the names first; the others end in the date.
			$lines[] = 'schedule_draft' === $item['kind'] ? self::clip( $line, self::MAX_ALERT_LINE ) : self::clip_middle( $line, self::MAX_ALERT_LINE );
		}
		$shown = array_slice( $lines, 0, self::MAX_ALERT_LINES );
		if ( $count > self::MAX_ALERT_LINES ) {
			$shown[] = $count >= self::MAX_ALERT_ITEMS ? 'And more.' : sprintf( 'And %d more.', $count - self::MAX_ALERT_LINES );
		}
		return array(
			'title' => sprintf( $assigned ? '%s new assignments' : '%s new inbox updates', $count >= self::MAX_ALERT_ITEMS ? self::MAX_ALERT_ITEMS . ' or more' : (string) $count ),
			'body'  => implode( "\n", $shown ),
		);
	}

	/**
	 * Compute an opaque version hash for one participant's inbox state.
	 *
	 * Used by the unsigned lightweight polling endpoint so Android devices
	 * refresh their one-use credentials only when something in their inbox
	 * changed (new item or read state change, a request that nobody has to
	 * answer now, or has to again, or one whose day moved). Writes nothing.
	 *
	 * @param string $participant_id Recipient participant identifier.
	 */
	public static function version_for_participant( string $participant_id ): string {
		if ( '' === $participant_id || ! Crypto::is_configured() || ! self::table_exists() ) {
			return '';
		}
		return self::version( $participant_id, self::left_out( $participant_id ) );
	}

	/**
	 * The version of one participant's inbox without the items it leaves out.
	 *
	 * An unread item counts with its day: a public talk that moves gives it
	 * another day and text under the same id (rewrite_publisher_requests()),
	 * and a phone that shows it has to read it again.
	 *
	 * @param string   $participant_id Recipient participant identifier.
	 * @param string[] $left_out       Ids of the unread items it leaves out.
	 */
	private static function version( string $participant_id, array $left_out ): string {
		global $wpdb;
		if ( ! Crypto::is_configured() ) {
			return '';
		}
		try {
			$participant_id = Input::id( $participant_id, 'participantId' );
			$table          = Tables::name( 'notifications' );
			Db::clear_error();
			$unread_rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- except() has one %s per id left out.
				$wpdb->prepare(
					'SELECT id, occurrence_date FROM %i WHERE recipient_participant_id = %s AND read_at IS NULL' . self::except( $left_out ) . ' ORDER BY created_at DESC, id DESC LIMIT 200', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
					$table,
					$participant_id,
					...$left_out
				),
				ARRAY_A
			);
			$latest_row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, created_at, read_at FROM %i WHERE recipient_participant_id = %s ORDER BY created_at DESC, id DESC LIMIT 1',
					$table,
					$participant_id
				),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $unread_rows ) ) {
				return '';
			}
			$unread_sigs = array_map(
				static fn( array $r ): string => (string) ( $r['id'] ?? '' ) . '|' . (string) ( $r['occurrence_date'] ?? '' ),
				$unread_rows
			);
			sort( $unread_sigs, SORT_STRING );
			$latest_sig = is_array( $latest_row )
				? sprintf(
					'%s|%s|%s',
					(string) ( $latest_row['id'] ?? '' ),
					(string) ( $latest_row['created_at'] ?? '' ),
					(string) ( $latest_row['read_at'] ?? '' )
				)
				: 'none';
			$signature  = implode( ',', $unread_sigs ) . ';' . $latest_sig;
			return substr( Crypto::token_hash( 'inbox:' . $participant_id . ':' . $signature, 'notifications.version' ), 0, 32 );
		} catch ( \Throwable ) {
			return '';
		}
	}

	/**
	 * Mark one notification as read for its recipient participant.
	 *
	 * Idempotent when already read; throws 404 if the row does not belong to
	 * this participant or does not exist.
	 *
	 * @param string $participant_id  Recipient participant identifier.
	 * @param string $notification_id Notification identifier.
	 * @return array{items:list<array<string,mixed>>,unreadCount:int,version:string}
	 * @throws Domain_Error When the notification does not belong to this participant.
	 */
	public static function mark_read( string $participant_id, string $notification_id ): array {
		global $wpdb;
		$participant_id  = Input::id( $participant_id, 'participantId' );
		$notification_id = Input::id( $notification_id, 'notificationId' );
		if ( ! self::table_exists() ) {
			throw new Domain_Error( 'Notification not found.', 404, 'not_found' );
		}
		$table = Tables::name( 'notifications' );
		Db::transaction(
			static function () use ( $wpdb, $table, $participant_id, $notification_id ): void {
				Db::clear_error();
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, read_at FROM %i WHERE id = %s AND recipient_participant_id = %s FOR UPDATE',
						$table,
						$notification_id,
						$participant_id
					),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'The notification could not be read safely.' );
				}
				if ( ! is_array( $row ) ) {
					throw new Domain_Error( 'Notification not found.', 404, 'not_found' );
				}
				if ( null === ( $row['read_at'] ?? null ) ) {
					Db::assert_write(
						$wpdb->update(
							$table,
							array( 'read_at' => Input::now() ),
							array(
								'id'                       => $notification_id,
								'recipient_participant_id' => $participant_id,
							),
							array( '%s' ),
							array( '%s', '%s' )
						),
						'The notification could not be marked as read.'
					);
				}
			}
		);
		return self::list_for_participant( $participant_id );
	}

	/**
	 * Mark all unread notifications as read for one participant.
	 *
	 * @param string $participant_id Recipient participant identifier.
	 * @return array{items:list<array<string,mixed>>,unreadCount:int,version:string}
	 * @throws \RuntimeException When inbox notifications cannot be updated.
	 */
	public static function mark_all_read( string $participant_id ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		if ( ! self::table_exists() ) {
			return array(
				'items'       => array(),
				'unreadCount' => 0,
				'version'     => '',
			);
		}
		$table = Tables::name( 'notifications' );
		// A request that is hidden now was not seen, so it stays unread for when it shows again.
		$left_out = self::left_out( $participant_id, true );
		Db::clear_error();
		$updated = $wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- except() has one %s per id left out.
			$wpdb->prepare(
				'UPDATE %i SET read_at = %s WHERE recipient_participant_id = %s AND read_at IS NULL' . self::except( $left_out ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
				$table,
				Input::now(),
				$participant_id,
				...$left_out
			)
		);
		if ( false === $updated || Db::has_error() ) {
			throw new \RuntimeException( 'Inbox notifications could not be marked as read.' );
		}
		return self::list_for_participant_with_left_out( $participant_id, self::MAX_LIST_ITEMS, $left_out );
	}

	/**
	 * Delete all notifications addressed to or naming a deleted participant.
	 *
	 * Runs inside the caller's participant deletion transaction.
	 *
	 * @param string $participant_id Deleted participant identifier.
	 * @throws \RuntimeException When deletion fails.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		global $wpdb;
		if ( ! self::table_exists() ) {
			return;
		}
		$table = Tables::name( 'notifications' );
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE recipient_participant_id = %s OR subject_participant_id = %s',
				$table,
				$participant_id,
				$participant_id
			)
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Participant inbox notifications could not be removed.' );
		}
	}

	/**
	 * Purge notifications older than RETENTION_DAYS.
	 *
	 * @param int $days  Retention period in days.
	 * @param int $limit Maximum rows to delete per pass.
	 * @return int Count of rows deleted.
	 * @throws \RuntimeException When cleanup fails.
	 */
	public static function purge_retention( int $days = self::RETENTION_DAYS, int $limit = 5000 ): int {
		global $wpdb;
		if ( ! self::table_exists() ) {
			return 0;
		}
		$days   = max( 1, $days );
		$limit  = max( 1, min( 5000, $limit ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE created_at < %s ORDER BY created_at ASC, id ASC LIMIT %d',
				Tables::name( 'notifications' ),
				$cutoff,
				$limit
			)
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'Expired inbox notifications could not be deleted.' );
		}
		return (int) $deleted;
	}

	/**
	 * Format concise, privacy-clean title and body copy for an assignment event.
	 *
	 * @param string      $kind            Event kind (`assignment_assigned`, `assignment_removed`, `assignment_moved`).
	 * @param string      $label           Assignment or part label.
	 * @param string|null $occurrence_date Occurrence date (Y-m-d) or null.
	 * @param string|null $previous_date   Previous date (Y-m-d) or null.
	 * @param string      $context         Optional repeating-schedule context; for a move on the same day, the new time.
	 * @return array
	 * @phpstan-return array{0:string,1:string}
	 */
	private static function format_assignment_copy(
		string $kind,
		string $label,
		?string $occurrence_date,
		?string $previous_date,
		string $context
	): array {
		$occ_text  = null !== $occurrence_date ? self::format_date( $occurrence_date ) : '';
		$prev_text = null !== $previous_date ? self::format_date( $previous_date ) : '';

		if ( 'assignment_assigned' === $kind ) {
			if ( '' !== $context && '' !== $occ_text ) {
				$body = sprintf( '%s (%s) on %s.', $label, $context, $occ_text );
			} elseif ( '' !== $occ_text ) {
				$body = sprintf( '%s on %s.', $label, $occ_text );
			} elseif ( '' !== $context ) {
				$body = sprintf( '%s (%s).', $label, $context );
			} else {
				$body = sprintf( '%s.', $label );
			}
			return array( 'New assignment', self::clip( self::clean_text( $body ), self::MAX_BODY_CHARS ) );
		}

		if ( 'assignment_removed' === $kind ) {
			if ( '' !== $context && '' !== $occ_text ) {
				$body = sprintf( self::NO_LONGER . '%s (%s) on %s.', $label, $context, $occ_text );
			} elseif ( '' !== $occ_text ) {
				$body = sprintf( self::NO_LONGER . '%s on %s.', $label, $occ_text );
			} elseif ( '' !== $context ) {
				$body = sprintf( self::NO_LONGER . '%s (%s).', $label, $context );
			} else {
				$body = sprintf( self::NO_LONGER . '%s.', $label );
			}
			return array( 'Assignment removed', self::clip( self::clean_text( $body ), self::MAX_BODY_CHARS ) );
		}

		// Moved assignment.
		if ( '' !== $prev_text && '' !== $occ_text ) {
			$body = sprintf( '%s moved from %s to %s.', $label, $prev_text, $occ_text );
		} elseif ( '' !== $occ_text && '' !== $context ) {
			// The same day, at another time.
			$body = sprintf( '%s on %s is now %s.', $label, $occ_text, $context );
		} elseif ( '' !== $occ_text ) {
			$body = sprintf( '%s moved to %s.', $label, $occ_text );
		} elseif ( '' !== $context ) {
			$body = sprintf( '%s (%s).', $label, $context );
		} else {
			$body = sprintf( '%s updated.', $label );
		}
		return array( 'Assignment moved', self::clip( self::clean_text( $body ), self::MAX_BODY_CHARS ) );
	}

	/**
	 * Shape and decrypt one stored notification row.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed>|null
	 */
	private static function shape_row( array $row ): ?array {
		$id       = (string) ( $row['id'] ?? '' );
		$envelope = (string) ( $row['payload_encrypted'] ?? '' );
		if ( '' === $id || '' === $envelope ) {
			return null;
		}
		try {
			$payload = Security::decrypt_json( $envelope, self::AEAD_PURPOSE, $id, null );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'notifications_read', 'decrypt_failed' );
			return null;
		}

		// Clipped again on read, so a row stored before these limits (or by a
		// later change that forgot them) can never break a client's whole list.
		$title = self::clip( self::clean_text( (string) ( $payload['title'] ?? '' ) ), self::MAX_TITLE_CHARS );
		$body  = self::clip( self::clean_text( (string) ( $payload['body'] ?? '' ) ), self::MAX_BODY_CHARS );
		if ( '' === $title || '' === $body ) {
			return null;
		}

		$target_tab = $payload['targetTab'] ?? null;
		if ( ! in_array( $target_tab, self::TARGET_TABS, true ) ) {
			$target_tab = 'assignments';
		}

		$occ_date = $payload['occurrenceDate'] ?? ( $row['occurrence_date'] ?? null );
		$occ_date = is_string( $occ_date ) && '' !== $occ_date ? $occ_date : null;

		$prev_date = $payload['previousDate'] ?? null;
		$prev_date = is_string( $prev_date ) && '' !== $prev_date ? $prev_date : null;

		$month = isset( $payload['month'] ) && is_numeric( $payload['month'] ) ? (int) $payload['month'] : null;
		$year  = isset( $payload['year'] ) && is_numeric( $payload['year'] ) ? (int) $payload['year'] : null;

		$read_at = $row['read_at'] ?? null;

		$item = array(
			'id'             => $id,
			'kind'           => (string) ( $row['kind'] ?? '' ),
			'category'       => (string) ( $row['category'] ?? '' ),
			'title'          => $title,
			'body'           => $body,
			'targetTab'      => $target_tab,
			'occurrenceDate' => $occ_date,
			'previousDate'   => $prev_date,
			'month'          => $month,
			'year'           => $year,
			'createdAt'      => self::iso_utc( (string) ( $row['created_at'] ?? '' ) ),
			'readAt'         => is_string( $read_at ) && '' !== $read_at ? self::iso_utc( $read_at ) : null,
		);

		// The maintenance assignment the item is about (since plugin 0.1.346); no other item has the field.
		$assignment_id = $payload['assignmentId'] ?? null;
		if ( is_string( $assignment_id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $assignment_id ) ) {
			$item['assignmentId'] = $assignment_id;
		}
		return $item;
	}

	/**
	 * Filter candidate participant IDs to active participants only.
	 *
	 * @param array $candidate_ids Candidate participant IDs.
	 * @phpstan-param list<string> $candidate_ids
	 * @return array
	 * @phpstan-return list<string>
	 */
	private static function active_participant_ids( array $candidate_ids ): array {
		global $wpdb;
		$candidate_ids = array_values( array_unique( array_filter( $candidate_ids, static fn( string $id ): bool => '' !== $id ) ) );
		if ( array() === $candidate_ids ) {
			return array();
		}
		$table = Tables::name( 'participants' );
		$out   = array();
		foreach ( array_chunk( $candidate_ids, 200 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$args         = array_merge( array( $table ), $chunk );
			Db::clear_error();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated %s placeholders.
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT id FROM %i WHERE active = 1 AND id IN ($placeholders)", ...$args ),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( Db::has_error() || ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$id = (string) ( $row['id'] ?? '' );
				if ( '' !== $id ) {
					$out[] = $id;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Whether notifications can be safely encrypted and stored on this site. */
	private static function can_record(): bool {
		return Crypto::is_configured() && self::table_exists();
	}

	/** Check whether the notifications table exists yet in the database. */
	private static function table_exists(): bool {
		global $wpdb;
		if (
			! is_object( $wpdb )
			|| ! method_exists( $wpdb, 'get_var' )
			|| ! method_exists( $wpdb, 'prepare' )
			|| ! method_exists( $wpdb, 'esc_like' )
		) {
			return false;
		}
		$table     = Tables::name( 'notifications' );
		$cache_key = spl_object_id( $wpdb ) . ':' . $table;
		if ( isset( self::$table_exists_cache[ $cache_key ] ) ) {
			return true;
		}
		Db::clear_error();
		$found  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		$exists = ! Db::has_error() && is_string( $found ) && $found === $table;
		if ( $exists ) {
			self::$table_exists_cache[ $cache_key ] = true;
		}
		return $exists;
	}

	/**
	 * Remove invisible Unicode marks and normalize whitespace.
	 *
	 * @param string $text Input text.
	 */
	private static function clean_text( string $text ): string {
		return trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', Input::without_invisible_marks( $text, false ) ) );
	}

	/**
	 * Shorten text to at most $max Unicode characters, ending with an ellipsis.
	 *
	 * Counts code points, as the web app and the Android app do.
	 *
	 * @param string $text Clean single-line text.
	 * @param int    $max  Maximum characters, ellipsis included.
	 */
	private static function clip( string $text, int $max ): string {
		if ( mb_strlen( $text, 'UTF-8' ) <= $max ) {
			return $text;
		}
		return rtrim( mb_substr( $text, 0, $max - 1, 'UTF-8' ) ) . '…';
	}

	/**
	 * Limit a line of an alert, but keep its end, which has the dates.
	 *
	 * @param string $text Text.
	 * @param int    $max  Longest result, in characters.
	 */
	private static function clip_middle( string $text, int $max ): string {
		if ( mb_strlen( $text, 'UTF-8' ) <= $max ) {
			return $text;
		}
		$end = mb_substr( $text, -52, null, 'UTF-8' );
		$end = mb_substr( $end, (int) mb_strpos( $end, ' ', 0, 'UTF-8' ), null, 'UTF-8' );
		return rtrim( mb_substr( $text, 0, $max - 1 - mb_strlen( $end, 'UTF-8' ), 'UTF-8' ) ) . '…' . $end;
	}

	/**
	 * Format YYYY-MM-DD into a concise readable date such as "Thu 10 Dec 2026".
	 *
	 * @param string $ymd Calendar date (Y-m-d).
	 */
	private static function format_date( string $ymd ): string {
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new \DateTimeZone( 'UTC' ) );
		return false !== $dt ? $dt->format( 'D j M Y' ) : $ymd;
	}

	/**
	 * Convert a stored UTC MySQL datetime into ISO-8601 UTC.
	 *
	 * @param string $value MySQL UTC datetime.
	 */
	private static function iso_utc( string $value ): string {
		$time = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return false === $time ? $value : $time->format( 'Y-m-d\TH:i:s\Z' );
	}
}
