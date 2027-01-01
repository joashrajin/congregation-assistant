<?php
/**
 * Idempotent reminder and retention jobs.
 *
 * WP-Cron is used as the WordPress queue, but production should invoke
 * wp-cron.php from a real system scheduler because traffic-triggered cron is
 * not punctual enough for reminders.
 *
 * @package CLM_Overseer_Suite
 */

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Announcements;
use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Auxiliary_Pioneer;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Field_Service_Meetings;
use CLM\OverseerSuite\Domain\Maintenance;
use CLM\OverseerSuite\Domain\Notice_Proposals;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Pioneer_Hours;
use CLM\OverseerSuite\Domain\Public_Talk_Hospitality;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Public_Witnessing;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Shepherding_Calls;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Weekend_Meetings;

defined( 'ABSPATH' ) || exit;

/** Own the plugin's recurring reminder and privacy-retention work. */
final class Jobs {
	public const HOURLY_HOOK = 'clm_overseer_hourly';
	public const DAILY_HOOK  = 'clm_overseer_daily';

	/** Non-autoloaded, privacy-safe execution health records. */
	public const HOURLY_HEALTH_OPTION = 'clm_overseer_hourly_job_health';
	public const DAILY_HEALTH_OPTION  = 'clm_overseer_daily_job_health';
	public const MONITOR_START_OPTION = 'clm_overseer_job_monitor_started_at';

	/** Maximum healthy gaps, with room for short scheduler or traffic delays. */
	public const HOURLY_STALE_AFTER = 3 * HOUR_IN_SECONDS;
	public const DAILY_STALE_AFTER  = 2 * DAY_IN_SECONDS;

	/** Maximum time a bounded maintenance cycle may remain marked as running. */
	public const RUNNING_STALE_AFTER = 30 * MINUTE_IN_SECONDS;

	/** Seconds one hourly pass may spend sending talk reminders; the rest waits for the next pass. */
	public const TALK_REMINDER_BATCH_BUDGET = 20;

	/** Privacy-safe mail states stored in the message log. */
	private const MAIL_ERROR_CODES = array(
		'delivery_outcome_unknown',
		'talk_email_unavailable',
		'wp_mail_failed',
		'wp_mail_exception',
		'wp_mail_returned_false',
		'wp_mail_smtp_not_ready',
		'wp_mail_smtp_unavailable',
	);

	/** How many times finalization tries to take its coordination lock after the mail handoff. */
	private const FINALIZE_LOCK_ATTEMPTS = 3;

	/** Fixed local errors allowed in the generic notification log. */
	private const NOTIFICATION_ERROR_CODES = array(
		'digest_recipient_unavailable',
		'digest_roster_unavailable',
		'wp_mail_failed',
		'wp_mail_exception',
		'wp_mail_returned_false',
		'wp_mail_smtp_not_ready',
		'wp_mail_smtp_unavailable',
	);

	/**
	 * Replacement clock for the talk-reminder budget, used by the unit tests only.
	 *
	 * @var (callable():float)|null
	 */
	private static $clock = null;

	/** Register execution hooks. */
	public static function register(): void {
		add_action( self::HOURLY_HOOK, array( self::class, 'run_hourly' ) );
		add_action( self::DAILY_HOOK, array( self::class, 'run_daily' ) );
		// Queued when a congregation message is sent; the hourly job sends anything it leaves.
		add_action( Web_Push::MESSAGE_HOOK, array( Web_Push::class, 'run_message_delivery' ), 10, 0 );
		// Queued when inbox notifications are recorded; the hourly job sends anything it leaves.
		add_action( Web_Push::INBOX_HOOK, array( Web_Push::class, 'run_inbox_delivery' ), 10, 0 );
		// Queued when a push service did not take a message or inbox notice, with its kind and the number of the try.
		add_action( Web_Push::RETRY_HOOK, array( Web_Push::class, 'run_retry_delivery' ), 10, 2 );
		self::ensure_scheduled();
	}

	/**
	 * Schedule jobs once. Called by plugin activation/bootstrap.
	 *
	 * @throws \RuntimeException When either recurring event cannot be scheduled.
	 */
	public static function activate(): void {
		if ( ! self::ensure_scheduled() ) {
			throw new \RuntimeException( 'The Congregation Assistant scheduled jobs could not be created safely.' );
		}
	}

	/**
	 * Repair absent recurring events and report whether both are now present.
	 *
	 * WordPress cron options can be cleared independently of plugin activation.
	 * Running this inexpensive check during bootstrap prevents silent loss of
	 * reminders and retention work without creating duplicate events.
	 */
	public static function ensure_scheduled(): bool {
		$hourly = self::ensure_event( self::HOURLY_HOOK, 'hourly', 300, 'cron_hourly_schedule_failed' );
		$daily  = self::ensure_event( self::DAILY_HOOK, 'daily', HOUR_IN_SECONDS, 'cron_daily_schedule_failed' );
		self::ensure_monitor_started();

		return $hourly && $daily;
	}

	/** Whether both recurring jobs currently have a scheduled timestamp. */
	public static function cron_ready(): bool {
		return false !== wp_next_scheduled( self::HOURLY_HOOK )
			&& false !== wp_next_scheduled( self::DAILY_HOOK );
	}

	/**
	 * Return a fixed health code for missing, failed, or stale execution.
	 *
	 * No exception messages, row contents, or participant information are
	 * persisted or returned. A null result means both recurring jobs are
	 * scheduled and have run recently enough for their cadence.
	 *
	 * @return string|null Privacy-safe issue code, or null when healthy.
	 */
	public static function cron_health_issue(): ?string {
		if ( ! self::cron_ready() ) {
			return 'missing';
		}

		$now = self::now_timestamp();
		try {
			$monitor_started = self::positive_timestamp( get_option( self::MONITOR_START_OPTION, 0 ) );
		} catch ( \Throwable ) {
			return 'monitor_state_unavailable';
		}
		if ( 0 === $monitor_started ) {
			return 'monitor_state_unavailable';
		}
		$cadences = array(
			'hourly' => array(
				'option'      => self::HOURLY_HEALTH_OPTION,
				'stale_after' => self::HOURLY_STALE_AFTER,
			),
			'daily'  => array(
				'option'      => self::DAILY_HEALTH_OPTION,
				'stale_after' => self::DAILY_STALE_AFTER,
			),
		);

		foreach ( $cadences as $cadence => $config ) {
			try {
				$state = self::normalize_health_state( get_option( $config['option'], array() ) );
			} catch ( \Throwable ) {
				return $cadence . '_state_unavailable';
			}

			$attempt = $state['last_attempt_at'];
			$success = $state['last_success_at'];
			if ( 'failure' === $state['last_outcome'] ) {
				return $cadence . '_failed';
			}

			if ( 'running' === $state['last_outcome'] ) {
				// A fresh running marker is a bounded grace period, not proof of
				// success. If a worker dies before its final state write, Site
				// Health must surface that stuck cycle promptly.
				if (
					0 === $attempt
					|| $attempt > $now + 5 * MINUTE_IN_SECONDS
					|| $now - $attempt > min( self::RUNNING_STALE_AFTER, $config['stale_after'] )
				) {
					return $cadence . '_stale';
				}
				continue;
			}

			if ( 'success' === $state['last_outcome'] ) {
				// The completion timestamp is authoritative. A recent attempt
				// cannot conceal a missing or old successful completion.
				if (
					0 === $success
					|| $success > $now + 5 * MINUTE_IN_SECONDS
					|| $now - $success > $config['stale_after']
				) {
					return $cadence . '_stale';
				}
				continue;
			}

			if ( 0 === $success && $monitor_started > 0 && $now - $monitor_started > $config['stale_after'] ) {
				return $cadence . '_never_ran';
			}
		}

		return null;
	}

	/**
	 * Remove all queued timestamps, not just the next one.
	 *
	 * @throws \RuntimeException When either recurring event cannot be cleared.
	 */
	public static function deactivate(): void {
		$hourly_cleared = false;
		$daily_cleared  = false;
		try {
			$result         = wp_clear_scheduled_hook( self::HOURLY_HOOK, array(), true );
			$hourly_cleared = false !== $result && ! is_wp_error( $result );
		} catch ( \Throwable ) {
			$hourly_cleared = false;
		}
		try {
			$result        = wp_clear_scheduled_hook( self::DAILY_HOOK, array(), true );
			$daily_cleared = false !== $result && ! is_wp_error( $result );
		} catch ( \Throwable ) {
			$daily_cleared = false;
		}
		if ( ! $hourly_cleared || ! $daily_cleared ) {
			throw new \RuntimeException( 'The Congregation Assistant scheduled jobs could not be cleared safely.' );
		}
	}

	/** Run short, bounded tasks. */
	public static function run_hourly(): void {
		self::run_maintenance_cycle(
			'hourly',
			self::HOURLY_HEALTH_OPTION,
			array(
				'public_session_cleanup' => array( self::class, 'purge_public_sessions' ),
				'mobile_cleanup'         => array( Mobile::class, 'purge_expired' ),
				'territory_reminders'    => static function (): void {
					\CLM\OverseerSuite\Domain\Territories::send_due_personal_reminders( 50 );
					\CLM\OverseerSuite\Domain\Territories::send_holder_left_notices( 50 );
				},
				// Before the push job too, so its alert goes out in the same run.
				'schedule_drafts'        => array( Schedule_Drafts::class, 'send_due_reminders' ),
				// Before the push job, so nobody is alerted about a request that closed.
				'request_notices'        => static function (): void {
					Notifications::retire_closed_requests();
				},
				// Also before it: a booking someone may no longer have is ended when
				// their record is saved; this ends what changed in another way.
				'public_witnessing'      => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'public_witnessing_reservations' ) ) ) {
						Access::with_provisioning_lock( static fn (): int => Public_Witnessing::end_unentitled() );
					}
				},
				// Where groups take turns at Cart Witnessing, weeks that are over are
				// left behind, so a change to one of them moves no turn to come.
				'field_service_turns'    => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'field_service_meeting_group_turns' ) ) ) {
						Access::with_provisioning_lock( static fn (): int => Field_Service_Meetings::roll_group_turns() );
					}
				},
				'web_push_reminders'     => array( Web_Push::class, 'run_hourly_job' ),
				// After web push so slow external SMTP never delays phone reminders.
				'support_digest'         => array( self::class, 'send_due_support_digest' ),
				'talk_reminders'         => static function (): void {
					self::send_due_talk_reminders( 25 );
				},
			)
		);
	}

	/** Run retention tasks. */
	public static function run_daily(): void {
		self::run_maintenance_cycle(
			'daily',
			self::DAILY_HEALTH_OPTION,
			array(
				'public_session_cleanup'  => array( self::class, 'purge_public_sessions' ),
				'mobile_cleanup'          => array( Mobile::class, 'purge_expired' ),
				'invite_cleanup'          => array( self::class, 'purge_expired_invites' ),
				'import_metadata_cleanup' => array( self::class, 'purge_uploaded_schedules' ),
				'audit_cleanup'           => array( self::class, 'purge_audit_events' ),
				'notification_cleanup'    => array( self::class, 'purge_notification_log' ),
				'announcement_cleanup'    => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'announcements' ) ) ) {
						Announcements::purge_retention();
					}
				},
				'notice_proposal_cleanup' => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'announcement_proposals' ) ) ) {
						Notice_Proposals::purge_retention();
					}
				},
				'hospitality_cleanup'     => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'public_talk_hosts' ) ) ) {
						Public_Talk_Hospitality::purge_retention();
					}
				},
				'notice_cleanup'          => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'assignment_notices' ) ) ) {
						Assignment_Notices::purge_retention();
					}
				},
				'notifications_cleanup'   => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'notifications' ) ) ) {
						Notifications::purge_retention();
					}
				},
				'pioneer_hours_cleanup'   => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'pioneer_hours' ) ) ) {
						Pioneer_Hours::purge_retention();
					}
				},
				'pioneer_goals_cleanup'   => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'pioneer_hours_goals' ) ) ) {
						Pioneer_Hours::purge_goal_retention();
					}
				},
				'auxiliary_cleanup'       => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'auxiliary_pioneer_applications' ) ) ) {
						Auxiliary_Pioneer::purge_retention();
					}
				},
				// Applications nobody answered whose month is over are closed, and
				// "Continuous auxiliary pioneer" is ticked for the approved ones
				// whose month has begun. Separate tasks: one failing never stops the other.
				'auxiliary_lapsed'        => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'auxiliary_pioneer_applications' ) ) ) {
						Auxiliary_Pioneer::close_lapsed();
					}
				},
				'auxiliary_continuous'    => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'auxiliary_pioneer_applications' ) ) ) {
						Auxiliary_Pioneer::apply_due_continuous();
					}
				},
				'rotation_departures'     => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'settings' ) ) ) {
						Settings::remove_departed_from_rotations();
					}
				},
				'message_log_cleanup'     => static function (): void {
					$days = self::retention_days( 'mailMetadataRetentionDays', 90, 90, 3650 );
					Public_Talks::purge_message_log_retention( $days, 5000 );
				},
				'public_witnessing'       => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'public_witnessing_reservations' ) ) ) {
						Public_Witnessing::purge_retention();
					}
				},
				'maintenance_reminders'   => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'maintenance_cards' ) ) ) {
						Maintenance::send_due_reminders();
					}
				},
				'maintenance_cleanup'     => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'maintenance_assignments' ) ) ) {
						Maintenance::purge_retention();
					}
				},
				'visit_skip_cleanup'      => static function (): void {
					if ( self::cleanup_table_exists( Installer::table( 'shepherding_visit_skips' ) ) ) {
						Shepherding_Calls::purge_skips();
					}
				},
				'private_media_cleanup'   => static function (): void {
					do_action( 'clm_overseer_private_media_cleanup' );
				},
				'privacy_cleanup'         => static function (): void {
					do_action( 'clm_overseer_privacy_retention' );
				},
			)
		);
	}

	/**
	 * Run independent tasks to completion and persist a bounded outcome record.
	 *
	 * @param string                 $cadence Privacy-safe cadence identifier.
	 * @param string                 $option  Dedicated non-autoloaded option.
	 * @param array<string,callable> $tasks   Fixed task codes and callbacks.
	 */
	private static function run_maintenance_cycle( string $cadence, string $option, array $tasks ): void {
		$state                    = self::load_health_state( $option );
		$state['last_attempt_at'] = self::now_timestamp();
		$state['last_outcome']    = 'running';
		self::store_health_state( $option, $state );

		$failure_code = '';
		foreach ( $tasks as $task => $callback ) {
			try {
				$callback();
			} catch ( \Throwable ) {
				$code = $cadence . '_' . $task . '_failed';
				if ( '' === $failure_code ) {
					$failure_code = $code;
				}
				self::report_internal_error( 'cron_task', $code );
			}
		}

		$finished_at = self::now_timestamp();
		if ( '' === $failure_code ) {
			$state['last_success_at'] = $finished_at;
			$state['last_outcome']    = 'success';
		} else {
			$state['last_failure_at']   = $finished_at;
			$state['last_failure_code'] = $failure_code;
			$state['last_outcome']      = 'failure';
		}
		self::store_health_state( $option, $state );
	}

	/**
	 * Whether the supported WP Mail SMTP runtime is loaded.
	 *
	 * Reminder delivery fails closed when this returns false so WordPress does
	 * not silently fall back to the host's unmanaged PHP mail transport.
	 */
	public static function wp_mail_smtp_available(): bool {
		return defined( 'WPMS_PLUGIN_VER' )
			|| function_exists( 'wp_mail_smtp' )
			|| class_exists( 'WPMailSMTP\\WP', false );
	}

	/**
	 * Whether WP Mail SMTP has a complete, non-default, unblocked mailer.
	 *
	 * WP Mail SMTP's default `mail` option can leave core PHP mail in use. The
	 * provider completeness check mirrors its own Site Health readiness test.
	 */
	public static function wp_mail_smtp_ready(): bool {
		if ( ! self::wp_mail_smtp_available() || ! function_exists( 'wp_mail_smtp' ) ) {
			return false;
		}

		try {
			$core = wp_mail_smtp();
			if ( ! is_object( $core ) || ! method_exists( $core, 'is_blocked' ) || true === $core->is_blocked() ) {
				return false;
			}
			if ( ! method_exists( $core, 'get_connections_manager' ) ) {
				return false;
			}

			$manager = $core->get_connections_manager();
			if ( ! is_object( $manager ) || ! method_exists( $manager, 'get_primary_connection' ) ) {
				return false;
			}

			$connection = $manager->get_primary_connection();
			if ( ! is_object( $connection ) || ! method_exists( $connection, 'get_mailer_slug' ) || ! method_exists( $connection, 'get_mailer' ) ) {
				return false;
			}

			$mailer_slug = $connection->get_mailer_slug();
			if ( ! is_string( $mailer_slug ) || '' === $mailer_slug || 'mail' === $mailer_slug ) {
				return false;
			}

			$mailer = $connection->get_mailer();
			return is_object( $mailer )
				&& method_exists( $mailer, 'is_mailer_complete' )
				&& true === $mailer->is_mailer_complete();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** Whether an accountable security overseer enabled automated reminders. */
	public static function talk_reminders_enabled(): bool {
		return true === self::setting( 'talkRemindersEnabled', false );
	}

	/** Whether an accountable security overseer enabled weekly support email. */
	public static function support_digests_enabled(): bool {
		return true === self::setting( 'supportDigestEnabled', false );
	}

	/** Whether any opt-in notification feature currently depends on mail. */
	public static function any_notifications_enabled(): bool {
		return self::talk_reminders_enabled() || self::support_digests_enabled();
	}

	/**
	 * Send the unique support digest on its configured lead day.
	 *
	 * The hourly worker permits same-day catch-up and bounded explicit-failure
	 * retries, but never sends on a later calendar day. The meeting date and
	 * configured hour are interpreted in the WordPress site timezone.
	 */
	public static function send_due_support_digest(): void {
		try {
			$payload = Access::with_provisioning_lock(
				static fn(): ?array => Support_Digest_Lock::with(
					static fn(): ?array => self::claim_due_support_digest()
				)
			);
		} catch ( \Throwable ) {
			self::audit(
				'support.digest_deferred',
				'notification_queue',
				'support_digest',
				'failure',
				array( 'error_code' => 'digest_coordination_unavailable' )
			);
			return;
		}
		if ( null === $payload ) {
			return;
		}

		$delivery = self::deliver_text_mail(
			$payload['email'],
			$payload['subject'],
			$payload['message']
		);

		// The mail has left this process, so its outcome must be stored even when
		// the digest lock is busy. The update names the exact claimed row and
		// attempt, which keeps it safe without the lock.
		self::finalize_after_mail(
			static function ( callable $work ): void {
				Support_Digest_Lock::with( $work );
			},
			static function () use ( $payload, $delivery ): void {
				self::finalize_support_digest( $payload, $delivery );
			},
			static function () use ( $payload ): void {
				self::audit(
					'support.digest_finalized_without_lock',
					'meeting_week',
					$payload['week_id'],
					'failure',
					array( 'error_code' => 'finalize_lock_unavailable' )
				);
			},
			static function () use ( $payload ): void {
				self::audit(
					'support.digest_state_failed',
					'meeting_week',
					$payload['week_id'],
					'failure',
					array( 'error_code' => 'notification_state_update_failed' )
				);
			}
		);
	}

	/**
	 * Store the outcome of a mail that was already handed to wp_mail().
	 *
	 * The lock is tried a bounded number of times. When it stays busy the
	 * outcome is stored without it: the finalization updates match only the
	 * exact row and attempt this worker claimed, so they cannot touch a row
	 * that was quarantined, deleted or claimed again in the meantime.
	 *
	 * @param callable $with_lock      Runs the given work while the coordination lock is held; throws when the lock is unavailable.
	 * @param callable $finalize       Stores the outcome and writes its audit event.
	 * @param callable $audit_unlocked Records that the outcome is being stored without the lock.
	 * @param callable $audit_failed   Records that the outcome could not be stored.
	 * @phpstan-param callable(callable():void):void $with_lock
	 * @phpstan-param callable():void $finalize
	 * @phpstan-param callable():void $audit_unlocked
	 * @phpstan-param callable():void $audit_failed
	 */
	private static function finalize_after_mail( callable $with_lock, callable $finalize, callable $audit_unlocked, callable $audit_failed ): void {
		$entered = false;
		for ( $attempt = 1; $attempt <= self::FINALIZE_LOCK_ATTEMPTS; $attempt++ ) {
			try {
				$with_lock(
					static function () use ( $finalize, &$entered ): void {
						$entered = true;
						$finalize();
					}
				);
				return;
			} catch ( \Throwable ) {
				if ( $entered ) {
					// The lock was held and the write itself failed.
					$audit_failed();
					return;
				}
			}
		}

		$audit_unlocked();
		try {
			$finalize();
		} catch ( \Throwable ) {
			$audit_failed();
		}
	}

	/**
	 * Revalidate and claim the due digest while both coordination locks are held.
	 *
	 * @return array{email:string,subject:string,message:string,week_id:string,occurrence_date:string,claim_id:int,claim_attempts:int,content_hash:string,recipient_id:int,assigned:int,total:int}|null
	 */
	private static function claim_due_support_digest(): ?array {
		global $wpdb;
		$log = $wpdb->prefix . 'clm_notification_log';
		if ( ! self::table_exists( $log ) ) {
			return null;
		}
		self::quarantine_stale_notifications( $log );

		if ( ! self::support_digests_enabled() || ! self::wp_mail_smtp_ready() ) {
			return null;
		}
		$hour = (int) self::setting( 'supportDigestHour', 8 );
		if ( $hour < 0 || $hour > 20 ) {
			return null;
		}
		$now = current_datetime();
		if ( (int) $now->format( 'G' ) < $hour ) {
			return null;
		}
		try {
			$profile   = Congregation_Profile::values();
			$lead_days = (int) $profile['supportDigestLeadDays'];
			$sections  = Support_Digests::normalize_sections( self::setting( 'supportDigestSections', array( 'security', 'sound' ) ) );
			$week      = Support_Digests::week_for_meeting_date( $now->modify( sprintf( '+%d days', $lead_days ) )->format( 'Y-m-d' ) );
			if ( null === $week ) {
				return null;
			}
			$snapshot = Support_Digests::load_snapshot( (string) $week['id'], $sections );
		} catch ( \Throwable ) {
			self::audit(
				'support.digest_failed',
				'meeting_week',
				isset( $week['id'] ) ? (string) $week['id'] : 'unresolved',
				'failure',
				array( 'error_code' => 'digest_roster_unavailable' )
			);
			return null;
		}
		if ( true === $snapshot['cancelled'] ) {
			return null;
		}

		$recipient_id = absint( self::setting( 'supportDigestRecipientUserId', 0 ) );
		$claim        = self::claim_notification(
			(string) $week['id'],
			(string) $snapshot['nominalMeetingDate'],
			$recipient_id,
			$sections,
			(string) $snapshot['contentHash']
		);
		if ( null === $claim ) {
			return null;
		}
		$recipient = Support_Digests::recipient( $recipient_id );
		$payload   = array(
			'email'           => null === $recipient ? '' : $recipient['email'],
			'subject'         => __( 'Weekly assignment summary', 'clm-overseer-suite' ),
			'message'         => (string) $snapshot['message'],
			'week_id'         => (string) $week['id'],
			'occurrence_date' => $claim['occurrence_date'],
			'claim_id'        => $claim['id'],
			'claim_attempts'  => $claim['attempts'],
			'content_hash'    => (string) $snapshot['contentHash'],
			'recipient_id'    => $recipient_id,
			'assigned'        => (int) $snapshot['assigned'],
			'total'           => (int) $snapshot['total'],
		);
		if ( null === $recipient ) {
			self::finalize_support_digest(
				$payload,
				array(
					'accepted'   => false,
					'error_code' => 'digest_recipient_unavailable',
				)
			);
			return null;
		}

		return $payload;
	}

	/**
	 * Persist the support-digest delivery outcome and emit its audit event.
	 *
	 * @param array{email:string,subject:string,message:string,week_id:string,occurrence_date:string,claim_id:int,claim_attempts:int,content_hash:string,recipient_id:int,assigned:int,total:int} $payload  Claimed digest metadata.
	 * @param array{accepted:bool,error_code:?string}                                                                                                                                             $delivery Mail transport outcome.
	 */
	private static function finalize_support_digest( array $payload, array $delivery ): void {
		$stored = self::finish_notification(
			$payload['week_id'],
			$payload['occurrence_date'],
			(bool) $delivery['accepted'],
			$delivery['error_code'],
			$payload['content_hash'],
			array(
				'id'       => $payload['claim_id'],
				'attempts' => $payload['claim_attempts'],
			)
		);
		if ( ! $stored ) {
			self::audit(
				'support.digest_state_failed',
				'meeting_week',
				$payload['week_id'],
				'failure',
				array( 'error_code' => 'notification_state_update_failed' )
			);
			return;
		}
		$metadata = array(
			'recipient_user_id' => $payload['recipient_id'],
			'assigned'          => $payload['assigned'],
			'total'             => $payload['total'],
		);
		if ( ! $delivery['accepted'] ) {
			$metadata['error_code'] = self::safe_notification_error_code( $delivery['error_code'] );
		}
		self::audit(
			$delivery['accepted'] ? 'support.digest_accepted' : 'support.digest_failed',
			'meeting_week',
			$payload['week_id'],
			$delivery['accepted'] ? 'success' : 'failure',
			$metadata
		);
	}

	/**
	 * Claim and send talk reminders without duplicate delivery after retries.
	 *
	 * @param int $limit Maximum talks processed per run.
	 */
	public static function send_due_talk_reminders( int $limit = 25 ): void {
		global $wpdb;
		$talks = $wpdb->prefix . 'clm_public_talks';
		$log   = $wpdb->prefix . 'clm_message_log';
		if ( ! self::table_exists( $log ) ) {
			return;
		}
		self::quarantine_stale_sending( $log );
		if ( ! self::talk_reminders_enabled() || ! self::wp_mail_smtp_ready() || ! self::table_exists( $talks ) ) {
			return;
		}

		$now         = current_datetime();
		$dates       = self::talk_reminder_dates( $now );
		$sent_window = self::talk_reminder_sent_window( $now );
		$limit       = max( 1, min( 100, $limit ) );
		$rows        = self::due_talks( $talks, $log, $dates, $sent_window, $limit );
		$deadline    = self::now() + self::TALK_REMINDER_BATCH_BUDGET;

		foreach ( $rows as $talk ) {
			if ( self::now() >= $deadline ) {
				break;
			}
			$talk_id = is_string( $talk['id'] ?? null ) ? $talk['id'] : '';
			if ( '' === $talk_id ) {
				continue;
			}
			try {
				self::process_talk_candidate( $talk_id, $talks, $dates, $sent_window );
			} catch ( \Throwable ) {
				self::audit(
					'talk.reminder_deferred',
					'public_talk',
					$talk_id,
					'failure',
					array( 'error_code' => 'talk_coordination_unavailable' )
				);
			}
		}
	}

	/**
	 * Replace the clock the talk-reminder budget is measured with. For the unit tests only.
	 *
	 * @internal
	 * @param (callable():float)|null $clock Clock that returns Unix time in seconds, or null for the real one.
	 */
	public static function set_clock_for_tests( ?callable $clock ): void {
		self::$clock = $clock;
	}

	/** Unix time in seconds, as the talk-reminder budget sees it. */
	private static function now(): float {
		return null === self::$clock ? microtime( true ) : (float) ( self::$clock )();
	}

	/**
	 * Resolve configured reminder dates into the two legacy persistence slots.
	 *
	 * Existing columns and log keys retain `7d`/`1d` as stable identifiers. Their
	 * actual lead days come from the congregation profile, in descending order.
	 *
	 * @param \DateTimeImmutable $now Current site-local time.
	 * @return array{'7d':string,'1d':string}
	 * @throws \RuntimeException When the configured lead days are invalid.
	 */
	private static function talk_reminder_dates( \DateTimeImmutable $now ): array {
		$profile = Congregation_Profile::values();
		$days    = $profile['talkReminderLeadDays'] ?? null;
		if ( ! is_array( $days ) || 2 !== count( $days ) ) {
			throw new \RuntimeException( 'The public-talk reminder lead days are invalid.' );
		}
		return array(
			'7d' => $now->modify( sprintf( '+%d days', (int) $days[0] ) )->format( 'Y-m-d' ),
			'1d' => $now->modify( sprintf( '+%d days', (int) $days[1] ) )->format( 'Y-m-d' ),
		);
	}

	/**
	 * Resolve the current site-local day to UTC database boundaries.
	 *
	 * The delivery day is part of the reminder's idempotency boundary. If lead
	 * settings are changed after a handoff, the same talk must not be delivered
	 * again later that day merely because it moved between the legacy far/near
	 * persistence slots.
	 *
	 * @param \DateTimeImmutable $now Current site-local time.
	 * @return array{start:string,end:string}
	 */
	private static function talk_reminder_sent_window( \DateTimeImmutable $now ): array {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = $now->setTime( 0, 0, 0 );
		$end   = $start->modify( '+1 day' );
		return array(
			'start' => $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'end'   => $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * Claim, deliver, and finalize one reminder candidate without holding locks across SMTP I/O.
	 *
	 * @param string                         $talk_id Public-talk identifier.
	 * @param string                         $talks   Trusted public-talk table name.
	 * @param array<string,string>           $dates   Configured reminder dates keyed by legacy storage slot.
	 * @param array{start:string,end:string} $sent_window Current site-local delivery day in UTC.
	 * @throws \RuntimeException When cross-request coordination is unavailable during claim.
	 */
	private static function process_talk_candidate( string $talk_id, string $talks, array $dates, array $sent_window ): void {
		$payload = Talk_Reminder_Lock::with(
			$talk_id,
			static function () use ( $talk_id, $talks, $dates, $sent_window ): ?array {
				// Recheck global delivery controls after waiting for the talk lock.
				if ( ! self::talk_reminders_enabled() || ! self::wp_mail_smtp_ready() ) {
					return null;
				}
				$talk = self::current_due_talk( $talks, $talk_id, $dates, $sent_window );
				if ( null === $talk ) {
					return null;
				}
				$talk_date = (string) $talk['date'];
				$kind      = $talk_date === $dates['1d'] ? '1d' : '7d';
				$claim     = self::claim_message( $talk_id, $kind, $sent_window );
				if ( null === $claim ) {
					return null;
				}

				$email = self::talk_email( $talk );
				if ( ! is_email( $email ) ) {
					self::finalize_talk_reminder(
						$talk_id,
						$talk_date,
						$kind,
						$claim,
						array(
							'accepted'   => false,
							'error_code' => 'talk_email_unavailable',
						)
					);
					return null;
				}

				$site_name = wp_specialchars_decode( Congregation_Profile::congregation_name(), ENT_QUOTES );
				$subject   = __( 'Schedule reminder', 'clm-overseer-suite' );
				$message   = sprintf(
					/* translators: 1: formatted date, 2: site name. */
					__( "This is a reminder that you are scheduled to give a public talk on %1\$s for %2\$s. Please contact the public-talk coordinator if anything has changed.\n\nThis message intentionally contains no private notes or confirmation link.", 'clm-overseer-suite' ),
					self::format_talk_date( $talk_date ),
					$site_name
				);

				return array(
					'talk_id'   => $talk_id,
					'talk_date' => $talk_date,
					'kind'      => $kind,
					'claim'     => $claim,
					'email'     => $email,
					'subject'   => $subject,
					'message'   => $message,
				);
			}
		);
		if ( null === $payload ) {
			return;
		}

		$delivery = self::deliver_text_mail( $payload['email'], $payload['subject'], $payload['message'] );

		// The mail has left this process, so its outcome must be stored even when
		// the talk lock is busy. The updates name the exact claimed row and
		// attempt, which keeps them safe without the lock.
		self::finalize_after_mail(
			static function ( callable $work ) use ( $payload ): void {
				Talk_Reminder_Lock::with( $payload['talk_id'], $work );
			},
			static function () use ( $payload, $delivery ): void {
				self::finalize_talk_reminder(
					$payload['talk_id'],
					$payload['talk_date'],
					$payload['kind'],
					$payload['claim'],
					$delivery
				);
			},
			static function () use ( $payload ): void {
				self::audit(
					'talk.reminder_finalized_without_lock',
					'public_talk',
					$payload['talk_id'],
					'failure',
					array(
						'kind'       => $payload['kind'],
						'error_code' => 'finalize_lock_unavailable',
					)
				);
			},
			static function () use ( $payload ): void {
				self::audit(
					'talk.reminder_state_failed',
					'public_talk',
					$payload['talk_id'],
					'failure',
					array(
						'kind'       => $payload['kind'],
						'error_code' => 'message_state_update_failed',
					)
				);
			}
		);
	}

	/**
	 * Persist a talk-reminder delivery outcome and emit its audit event.
	 *
	 * @param string                                  $talk_id   Public-talk identifier.
	 * @param string                                  $talk_date Claimed public-talk date.
	 * @param string                                  $kind      Reminder kind.
	 * @param array{id:int,attempts:int}              $claim     Row and attempt this worker claimed.
	 * @param array{accepted:bool,error_code:?string} $delivery  Mail transport outcome.
	 */
	private static function finalize_talk_reminder( string $talk_id, string $talk_date, string $kind, array $claim, array $delivery ): void {
		$sent     = $delivery['accepted'];
		$metadata = array( 'kind' => $kind );
		if ( ! $sent ) {
			$metadata['error_code'] = $delivery['error_code'];
		}
		$state_stored = self::finish_message( $talk_id, $kind, $sent, $delivery['error_code'], $talk_date, $claim );
		if ( ! $state_stored ) {
			self::audit(
				'talk.reminder_state_failed',
				'public_talk',
				$talk_id,
				'failure',
				array(
					'kind'       => $kind,
					'error_code' => 'message_state_update_failed',
				)
			);
			return;
		}
		self::audit( $sent ? 'talk.reminder_accepted' : 'talk.reminder_failed', 'public_talk', $talk_id, $sent ? 'success' : 'failure', $metadata );
	}

	/**
	 * Re-read and validate a reminder candidate after its advisory lock is held.
	 *
	 * @param string                         $talks   Trusted public-talk table name.
	 * @param string                         $talk_id Public-talk identifier.
	 * @param array<string,string>           $dates   Configured reminder dates keyed by legacy storage slot.
	 * @param array{start:string,end:string} $sent_window Current site-local delivery day in UTC.
	 * @return array<string,mixed>|null Current eligible talk or null.
	 * @throws \RuntimeException When the current talk cannot be read safely.
	 */
	private static function current_due_talk( string $talks, string $talk_id, array $dates, array $sent_window ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,date,status,is_local,draft_roles,speaker_email,speaker_email_encrypted,speaker_payload_encrypted,speaker_name,reminded7_at,reminded1_at FROM %i WHERE id = %s LIMIT 1',
				$talks,
				$talk_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'reminder_candidate_read_failed' );
		}
		if ( ! is_array( $row ) || ! in_array( (string) ( $row['status'] ?? '' ), array( 'invited', 'confirmed' ), true ) ) {
			return null;
		}
		// Visiting speakers are entered by hand and are never emailed.
		if ( 1 !== (int) ( $row['is_local'] ?? 0 ) ) {
			return null;
		}
		// Nobody is reminded of a talk that is not published yet (Schedule_Drafts).
		if ( in_array( 'speaker', explode( ',', (string) ( $row['draft_roles'] ?? '' ) ), true ) ) {
			return null;
		}
		foreach ( array( 'reminded7_at', 'reminded1_at' ) as $column ) {
			$sent_at = $row[ $column ] ?? null;
			if ( is_string( $sent_at ) && $sent_at >= $sent_window['start'] && $sent_at < $sent_window['end'] ) {
				return null;
			}
		}
		$date = (string) ( $row['date'] ?? '' );
		// An event cancels that weekend's meeting, or the circuit overseer speaks.
		if ( array() !== Weekend_Meetings::talks_not_held( array( $row ) ) ) {
			return null;
		}
		if ( ( $dates['1d'] ?? null ) === $date ) {
			return null === ( $row['reminded1_at'] ?? null ) ? $row : null;
		}
		if ( ( $dates['7d'] ?? null ) === $date ) {
			return null === ( $row['reminded7_at'] ?? null ) ? $row : null;
		}
		return null;
	}

	/**
	 * Select only unclaimed or currently retryable reminders before LIMIT.
	 *
	 * Excluding completed and ineligible log rows here prevents the first batch
	 * from permanently starving later due talks.
	 *
	 * @param string                         $talks Trusted public-talk table name.
	 * @param string                         $log   Trusted message-log table name.
	 * @param array<string,string>           $dates Configured reminder dates keyed by legacy storage slot.
	 * @param array{start:string,end:string} $sent_window Current site-local delivery day in UTC.
	 * @param int                            $limit Bounded candidate count.
	 * @return array<int,array<string,mixed>>
	 * @throws \RuntimeException When reminder candidates cannot be read safely.
	 */
	private static function due_talks( string $talks, string $log, array $dates, array $sent_window, int $limit ): array {
		global $wpdb;
		$stale = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted plugin table names.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT talk.id, talk.date
				 FROM {$talks} AS talk
				 LEFT JOIN {$log} AS message_log
				   ON message_log.talk_id = talk.id
				  AND message_log.reminder_kind = CASE WHEN talk.date = %s THEN '1d' ELSE '7d' END
				 WHERE talk.date IN (%s, %s)
				   AND talk.status IN ('invited', 'confirmed')
				   AND talk.is_local = 1
				   AND INSTR(talk.draft_roles, 'speaker') = 0
				   AND (
				     (talk.date = %s AND talk.reminded1_at IS NULL)
				     OR (talk.date = %s AND talk.reminded7_at IS NULL)
				   )
				   AND (talk.reminded1_at IS NULL OR talk.reminded1_at < %s OR talk.reminded1_at >= %s)
				   AND (talk.reminded7_at IS NULL OR talk.reminded7_at < %s OR talk.reminded7_at >= %s)
				   AND NOT EXISTS (
				     SELECT 1
				     FROM {$log} AS delivered_log
				     WHERE delivered_log.talk_id = talk.id
				       AND delivered_log.state = 'sent'
				       AND delivered_log.sent_at >= %s
				       AND delivered_log.sent_at < %s
				   )
				   AND (
				     message_log.id IS NULL
				     OR (
				       message_log.state = 'failed'
				       AND message_log.updated_at < %s
				       AND message_log.attempts < 4
				     )
				   )
				 ORDER BY (message_log.id IS NULL) DESC, talk.date ASC, talk.id ASC
				 LIMIT %d",
				$dates['1d'],
				$dates['1d'],
				$dates['7d'],
				$dates['1d'],
				$dates['7d'],
				$sent_window['start'],
				$sent_window['end'],
				$sent_window['start'],
				$sent_window['end'],
				$sent_window['start'],
				$sent_window['end'],
				$stale,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'reminder_candidate_list_failed' );
		}
		return $rows;
	}

	/**
	 * Hand a reminder to WordPress so WP Mail SMTP controls the transport.
	 *
	 * Provider errors can contain addresses, server names, or credentials. This
	 * listener deliberately records only a fixed local code and leaves detailed
	 * diagnostics inside the access-controlled SMTP system.
	 *
	 * @param string $email   Validated recipient address.
	 * @param string $subject Plain-text reminder subject.
	 * @param string $message Plain-text reminder body.
	 * @return array{accepted:bool,error_code:?string}
	 */
	private static function deliver_text_mail( string $email, string $subject, string $message ): array {
		if ( ! self::wp_mail_smtp_available() ) {
			return array(
				'accepted'   => false,
				'error_code' => 'wp_mail_smtp_unavailable',
			);
		}
		if ( ! self::wp_mail_smtp_ready() ) {
			return array(
				'accepted'   => false,
				'error_code' => 'wp_mail_smtp_not_ready',
			);
		}

		$failure_observed = false;
		$failure_listener = static function () use ( &$failure_observed ): void {
			$failure_observed = true;
		};

		// Accept zero hook arguments so the provider's WP_Error never enters CLM.
		add_action( 'wp_mail_failed', $failure_listener, PHP_INT_MAX, 0 );
		$error_code = null;
		try {
			$accepted = true === wp_mail(
				$email,
				$subject,
				$message,
				array( 'Content-Type: text/plain; charset=UTF-8' )
			);
		} catch ( \Throwable ) {
			$accepted   = false;
			$error_code = 'wp_mail_exception';
		} finally {
			remove_action( 'wp_mail_failed', $failure_listener, PHP_INT_MAX );
		}

		if ( $accepted && ! $failure_observed ) {
			return array(
				'accepted'   => true,
				'error_code' => null,
			);
		}

		return array(
			'accepted'   => false,
			'error_code' => $error_code ?? ( $failure_observed ? 'wp_mail_failed' : 'wp_mail_returned_false' ),
		);
	}

	/**
	 * Atomically claim a unique talk/reminder pair.
	 *
	 * @param string                         $talk_id Public-talk identifier.
	 * @param string                         $kind    Reminder kind.
	 * @param array{start:string,end:string} $sent_window Current site-local delivery day in UTC.
	 * @return array{id:int,attempts:int}|null The claimed row and attempt number when this worker owns the reminder attempt, otherwise null. Finalization must match both.
	 * @throws \RuntimeException When prior delivery state cannot be read safely.
	 */
	private static function claim_message( string $talk_id, string $kind, array $sent_window ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'clm_message_log';
		$now   = gmdate( 'Y-m-d H:i:s' );
		Db::clear_error();
		$already_sent = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE talk_id = %s AND state = 'sent'
				   AND sent_at >= %s AND sent_at < %s
				 ORDER BY sent_at,id LIMIT 1",
				$table,
				$talk_id,
				$sent_window['start'],
				$sent_window['end']
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'reminder_delivery_history_unavailable' );
		}
		if ( null !== $already_sent ) {
			return null;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
		$sql = $wpdb->prepare(
			"INSERT IGNORE INTO {$table}
			 (talk_id, reminder_kind, state, attempts, created_at, updated_at)
			 VALUES (%s, %s, 'sending', 1, %s, %s)",
			$talk_id,
			$kind,
			$now,
			$now
		);
		if ( 1 === (int) $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
			$id = (int) $wpdb->insert_id;
			if ( $id < 1 ) {
				// Without the row id the outcome could not be tied to this claim.
				throw new \RuntimeException( 'reminder_claim_identity_unavailable' );
			}
			return array(
				'id'       => $id,
				'attempts' => 1,
			);
		}

		// Only a synchronous, explicit failure is retryable. A worker that dies
		// while sending has an unknowable delivery outcome and is quarantined by
		// quarantine_stale_sending() instead of risking duplicate email.
		// The row is read first and claimed by its id and attempt count, so the
		// identity returned here is exactly the row this statement changed.
		$stale = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		Db::clear_error();
		$failed = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, attempts FROM {$table}
				 WHERE talk_id = %s AND reminder_kind = %s
				   AND state = 'failed' AND updated_at < %s AND attempts < 4
				 LIMIT 1",
				$talk_id,
				$kind,
				$stale
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'reminder_delivery_history_unavailable' );
		}
		$id       = is_array( $failed ) ? absint( $failed['id'] ?? 0 ) : 0;
		$attempts = is_array( $failed ) ? absint( $failed['attempts'] ?? 0 ) : 0;
		if ( $id < 1 ) {
			return null;
		}
		$claimed = 1 === (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET state = 'sending', attempts = attempts + 1, updated_at = %s
				 WHERE id = %d AND attempts = %d AND talk_id = %s AND reminder_kind = %s
				   AND state = 'failed' AND updated_at < %s AND attempts < 4",
				$now,
				$id,
				$attempts,
				$talk_id,
				$kind,
				$stale
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $claimed
			? array(
				'id'       => $id,
				'attempts' => $attempts + 1,
			)
			: null;
	}

	/**
	 * Claim the one automated support digest allowed for a stable meeting week.
	 *
	 * Recipient changes may update an explicitly failed retry, but a completed
	 * or ambiguous handoff stays terminal so configuration changes cannot cause
	 * a duplicate email. This method runs only while Support_Digest_Lock is held,
	 * so its bounded read-before-write sequence is serialized with every caller
	 * that can change the digest contents or operational meeting date.
	 *
	 * New rows use the nominal meeting date as a stable occurrence identifier.
	 * A pre-existing row may use an operational circuit-visit date; in that case
	 * its exact stored date is returned for a safe failed retry and final update.
	 *
	 * @param string   $week_id        Meeting-week identifier.
	 * @param string   $occurrence_date Stable nominal meeting date.
	 * @param int      $recipient_id    Current configured WordPress recipient.
	 * @param string[] $sections        Exact canonical blocks being handed off.
	 * @param string   $content_hash    Purpose-separated digest-content hash.
	 * @return array{occurrence_date:string,id:int,attempts:int}|null Exact stored occurrence date, row id and attempt number when claimed, otherwise null. Finalization must match all three.
	 * @throws \RuntimeException When the claimed row cannot be identified.
	 */
	private static function claim_notification( string $week_id, string $occurrence_date, int $recipient_id, array $sections, string $content_hash ): ?array {
		global $wpdb;
		$table        = $wpdb->prefix . 'clm_notification_log';
		$now          = gmdate( 'Y-m-d H:i:s' );
		$section_keys = implode( ',', Support_Digests::normalize_sections( $sections ) );
		Db::clear_error();
		$existing = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, attempts, occurrence_date, state
				 FROM %i
				 WHERE notification_kind = 'support_digest' AND object_id = %s
				 ORDER BY id
				 LIMIT 2",
				$table,
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $existing ) || count( $existing ) > 1 ) {
			return null;
		}

		if ( 1 === count( $existing ) ) {
			$stored_occurrence = (string) ( $existing[0]['occurrence_date'] ?? '' );
			$stored_id         = absint( $existing[0]['id'] ?? 0 );
			$stored_attempts   = absint( $existing[0]['attempts'] ?? 0 );
			if ( $stored_id < 1 || 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $stored_occurrence ) || 'failed' !== (string) ( $existing[0]['state'] ?? '' ) ) {
				return null;
			}

			$stale   = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
			$claimed = 1 === (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET state = 'sending', attempts = attempts + 1, recipient_user_id = %d,
					     section_keys = %s, content_hash = %s, last_error_code = NULL, updated_at = %s
					 WHERE id = %d AND attempts = %d
					   AND notification_kind = 'support_digest' AND object_id = %s AND occurrence_date = %s
					   AND state = 'failed' AND updated_at < %s AND attempts < 4",
					$table,
					$recipient_id,
					$section_keys,
					$content_hash,
					$now,
					$stored_id,
					$stored_attempts,
					$week_id,
					$stored_occurrence,
					$stale
				)
			);
			return $claimed
				? array(
					'occurrence_date' => $stored_occurrence,
					'id'              => $stored_id,
					'attempts'        => $stored_attempts + 1,
				)
				: null;
		}

		$sql = $wpdb->prepare(
			"INSERT IGNORE INTO %i
			 (notification_kind, object_id, occurrence_date, recipient_user_id, section_keys, content_hash, state, attempts, created_at, updated_at)
			 VALUES ('support_digest', %s, %s, %d, %s, %s, 'sending', 1, %s, %s)",
			$table,
			$week_id,
			$occurrence_date,
			$recipient_id,
			$section_keys,
			$content_hash,
			$now,
			$now
		);
		if ( 1 === (int) $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$id = (int) $wpdb->insert_id;
			if ( $id < 1 ) {
				// Without the row id the outcome could not be tied to this claim.
				throw new \RuntimeException( 'notification_claim_identity_unavailable' );
			}
			return array(
				'occurrence_date' => $occurrence_date,
				'id'              => $id,
				'attempts'        => 1,
			);
		}
		return null;
	}

	/**
	 * Move ambiguous, abandoned sends to a terminal manual-review state.
	 *
	 * Retrying a stale `sending` row could duplicate a message that the provider
	 * accepted immediately before the PHP worker or database write failed.
	 *
	 * @param string $table Trusted internal message-log table name.
	 * @return int Number of reminders moved to manual review.
	 * @throws \RuntimeException When the bounded state transition fails.
	 */
	private static function quarantine_stale_sending( string $table ): int {
		global $wpdb;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$stale = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
		$count = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET state = 'manual_review', last_error_code = 'delivery_outcome_unknown', updated_at = %s
				 WHERE id IN (
					SELECT id FROM (
						SELECT id FROM {$table}
						WHERE state = 'sending' AND updated_at < %s
						ORDER BY updated_at,id
						LIMIT 5000
					) stale_reminders
				 )",
				$now,
				$stale
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $count ) {
			self::report_internal_error( 'reminder_manual_review_transition', 'database_write_failed' );
			throw new \RuntimeException( 'reminder_quarantine_failed' );
		}
		if ( $count > 0 ) {
			self::audit(
				'talk.reminder_manual_review',
				'reminder_queue',
				'stale_sending',
				'failure',
				array( 'count' => (int) $count )
			);
		}

		return (int) $count;
	}

	/**
	 * Move abandoned notification handoffs to terminal manual review.
	 *
	 * @param string $table Trusted notification-log table name.
	 * @return int Number of notifications moved to manual review.
	 * @throws \RuntimeException When the bounded state transition fails.
	 */
	private static function quarantine_stale_notifications( string $table ): int {
		global $wpdb;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$stale = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
		$count = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET state = 'manual_review', last_error_code = 'delivery_outcome_unknown', updated_at = %s
				 WHERE id IN (
					SELECT id FROM (
						SELECT id FROM {$table}
						WHERE notification_kind = 'support_digest' AND state = 'sending' AND updated_at < %s
						ORDER BY updated_at,id
						LIMIT 5000
					) stale_notifications
				 )",
				$now,
				$stale
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $count ) {
			self::report_internal_error( 'notification_manual_review_transition', 'database_write_failed' );
			throw new \RuntimeException( 'notification_quarantine_failed' );
		}
		if ( $count > 0 ) {
			self::audit(
				'support.digest_manual_review',
				'notification_queue',
				'stale_sending',
				'failure',
				array( 'count' => (int) $count )
			);
		}
		return (int) $count;
	}

	/**
	 * Format a stored calendar date in the configured WordPress timezone.
	 *
	 * @param string $talk_date Validated public-talk calendar date.
	 * @return string Site-local display date, or the original invalid value.
	 */
	private static function format_talk_date( string $talk_date ): string {
		$timezone = wp_timezone();
		$date     = \DateTimeImmutable::createFromFormat( '!Y-m-d', $talk_date, $timezone );
		$errors   = \DateTimeImmutable::getLastErrors();
		if (
			false === $date
			|| $date->format( 'Y-m-d' ) !== $talk_date
			|| ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) )
		) {
			return $talk_date;
		}
		$format = (string) get_option( 'date_format', 'F j, Y' );
		if ( '' === $format ) {
			$format = 'F j, Y';
		}

		return wp_date( $format, $date->getTimestamp(), $timezone );
	}

	/** Persist the start of execution monitoring without autoloading the option. */
	private static function ensure_monitor_started(): void {
		try {
			$stored = get_option( self::MONITOR_START_OPTION, null );
			if ( self::positive_timestamp( $stored ) > 0 ) {
				return;
			}
			$started = self::now_timestamp();
			if ( null === $stored ) {
				$written = add_option( self::MONITOR_START_OPTION, $started, '', false );
			} else {
				$written = update_option( self::MONITOR_START_OPTION, $started, false );
			}
			if ( ! $written && self::positive_timestamp( get_option( self::MONITOR_START_OPTION, 0 ) ) !== $started ) {
				self::report_internal_error( 'cron_health', 'monitor_start_write_failed' );
			}
		} catch ( \Throwable ) {
			self::report_internal_error( 'cron_health', 'monitor_start_write_failed' );
		}
	}

	/** Return one stable timestamp suitable for comparing job executions. */
	private static function now_timestamp(): int {
		try {
			return current_datetime()->getTimestamp();
		} catch ( \Throwable ) {
			return time();
		}
	}

	/**
	 * Normalize an option value to a positive Unix timestamp.
	 *
	 * @param mixed $value Stored timestamp candidate.
	 */
	private static function positive_timestamp( mixed $value ): int {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return 0;
		}
		$value = (int) $value;
		return $value > 0 ? $value : 0;
	}

	/**
	 * Normalize the small, fixed job-health record.
	 *
	 * @param mixed $value Stored option value.
	 * @return array{last_attempt_at:int,last_success_at:int,last_failure_at:int,last_failure_code:string,last_outcome:string}
	 */
	private static function normalize_health_state( mixed $value ): array {
		$value   = is_array( $value ) ? $value : array();
		$outcome = isset( $value['last_outcome'] ) && is_string( $value['last_outcome'] )
			? $value['last_outcome']
			: '';
		if ( ! in_array( $outcome, array( '', 'running', 'success', 'failure' ), true ) ) {
			$outcome = '';
		}
		$failure_code = isset( $value['last_failure_code'] ) && is_string( $value['last_failure_code'] )
			? $value['last_failure_code']
			: '';
		if ( 1 !== preg_match( '/^[a-z0-9_]{0,100}$/', $failure_code ) ) {
			$failure_code = '';
		}

		return array(
			'last_attempt_at'   => self::positive_timestamp( $value['last_attempt_at'] ?? 0 ),
			'last_success_at'   => self::positive_timestamp( $value['last_success_at'] ?? 0 ),
			'last_failure_at'   => self::positive_timestamp( $value['last_failure_at'] ?? 0 ),
			'last_failure_code' => $failure_code,
			'last_outcome'      => $outcome,
		);
	}

	/**
	 * Read a job-health option without allowing storage faults to stop cleanup.
	 *
	 * @param string $option Dedicated job-health option name.
	 * @return array{last_attempt_at:int,last_success_at:int,last_failure_at:int,last_failure_code:string,last_outcome:string}
	 */
	private static function load_health_state( string $option ): array {
		try {
			return self::normalize_health_state( get_option( $option, array() ) );
		} catch ( \Throwable ) {
			self::report_internal_error( 'cron_health', 'health_state_read_failed' );
			return self::normalize_health_state( array() );
		}
	}

	/**
	 * Write a job-health option without allowing storage faults to stop cleanup.
	 *
	 * @param string              $option Dedicated job-health option name.
	 * @param array<string,mixed> $state Privacy-safe bounded state.
	 */
	private static function store_health_state( string $option, array $state ): void {
		$state = self::normalize_health_state( $state );
		try {
			$written = update_option( $option, $state, false );
			if ( ! $written && self::normalize_health_state( get_option( $option, array() ) ) !== $state ) {
				self::report_internal_error( 'cron_health', 'health_state_write_failed' );
			}
		} catch ( \Throwable ) {
			self::report_internal_error( 'cron_health', 'health_state_write_failed' );
		}
	}

	/**
	 * Emit only a fixed internal code and contain third-party listener faults.
	 *
	 * @param string $category Fixed internal category.
	 * @param string $code     Fixed internal failure code.
	 */
	private static function report_internal_error( string $category, string $code ): void {
		try {
			do_action( 'clm_overseer_internal_error', $category, $code );
		} catch ( \Throwable ) {
			return;
		}
	}

	/**
	 * Schedule one recurring event and surface failures through a fixed code.
	 *
	 * @param string $hook       WordPress cron hook.
	 * @param string $recurrence Registered WordPress recurrence.
	 * @param int    $delay      Initial delay in seconds.
	 * @param string $error_code Fixed privacy-safe failure code.
	 * @return bool Whether the event is scheduled.
	 */
	private static function ensure_event( string $hook, string $recurrence, int $delay, string $error_code ): bool {
		if ( false !== wp_next_scheduled( $hook ) ) {
			return true;
		}
		try {
			$result = wp_schedule_event( time() + $delay, $recurrence, $hook, array(), true );
		} catch ( \Throwable ) {
			self::report_internal_error( 'cron_schedule', $error_code );
			return false;
		}
		if ( true !== $result ) {
			self::report_internal_error( 'cron_schedule', $error_code );
			return false;
		}

		return true;
	}

	/**
	 * Store the immediate mail handoff outcome.
	 *
	 * Both updates match only the exact row and attempt this worker claimed.
	 * A row that was quarantined, deleted, created again after a speaker or
	 * date change, or claimed again by a later run is left alone, so this is
	 * safe to run without the talk lock.
	 *
	 * @param string                     $talk_id    Public-talk identifier.
	 * @param string                     $kind       Reminder kind.
	 * @param bool                       $sent       Whether wp_mail() accepted the message.
	 * @param string|null                $error_code Fixed local failure code.
	 * @param string                     $talk_date  Claimed talk date required before stamping the talk row.
	 * @param array{id:int,attempts:int} $claim      Row and attempt returned by claim_message().
	 * @return bool Whether the message-log state was persisted.
	 */
	private static function finish_message( string $talk_id, string $kind, bool $sent, ?string $error_code, string $talk_date, array $claim ): bool {
		global $wpdb;
		$table      = $wpdb->prefix . 'clm_message_log';
		$error_code = $sent ? null : self::safe_mail_error_code( $error_code );
		$now        = gmdate( 'Y-m-d H:i:s' );
		if ( $sent ) {
			$sql = $wpdb->prepare(
				"UPDATE %i
				 SET state = 'sent', sent_at = %s, last_error_code = NULL, updated_at = %s
				 WHERE id = %d
				   AND attempts = %d
				   AND talk_id = %s
				   AND reminder_kind = %s
				   AND state = 'sending'",
				$table,
				$now,
				$now,
				$claim['id'],
				$claim['attempts'],
				$talk_id,
				$kind
			);
		} else {
			$sql = $wpdb->prepare(
				"UPDATE %i
				 SET state = 'failed', sent_at = NULL, last_error_code = %s, updated_at = %s
				 WHERE id = %d
				   AND attempts = %d
				   AND talk_id = %s
				   AND reminder_kind = %s
				   AND state = 'sending'",
				$table,
				$error_code,
				$now,
				$claim['id'],
				$claim['attempts'],
				$talk_id,
				$kind
			);
		}
		$message_updated = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== $message_updated ) {
			return false;
		}

		if ( $sent ) {
			// Stamp the talk only while the claimed row still stands as sent. A
			// speaker or date change deletes that row, and its reminder must
			// then stay due for the new speaker or date.
			$column            = '1d' === $kind ? 'reminded1_at' : 'reminded7_at';
			$timestamp_updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET %i = %s, updated_at = %s
					 WHERE id = %s
					   AND date = %s
					   AND EXISTS (
						SELECT 1 FROM %i
						WHERE id = %d
						  AND attempts = %d
						  AND talk_id = %s
						  AND state = 'sent'
					   )",
					$wpdb->prefix . 'clm_public_talks',
					$column,
					$now,
					$now,
					$talk_id,
					$talk_date,
					$table,
					$claim['id'],
					$claim['attempts'],
					$talk_id
				)
			);
			if ( false === $timestamp_updated ) {
				self::audit(
					'talk.reminder_timestamp_failed',
					'public_talk',
					$talk_id,
					'failure',
					array(
						'kind'       => $kind,
						'error_code' => 'talk_timestamp_update_failed',
					)
				);
			}
		}

		return true;
	}

	/**
	 * Persist only the support digest handoff state and privacy-safe metadata.
	 *
	 * The update matches only the exact row and attempt this worker claimed, so
	 * it is safe to run without the digest lock.
	 *
	 * @param string                     $week_id         Meeting-week identifier.
	 * @param string                     $occurrence_date Exact stable or legacy occurrence key returned by claim_notification().
	 * @param bool                       $sent            Whether wp_mail() accepted the message.
	 * @param string|null                $error_code      Fixed local error code.
	 * @param string                     $content_hash    Purpose-separated current-content hash.
	 * @param array{id:int,attempts:int} $claim           Row and attempt returned by claim_notification().
	 */
	private static function finish_notification( string $week_id, string $occurrence_date, bool $sent, ?string $error_code, string $content_hash, array $claim ): bool {
		global $wpdb;
		$table      = $wpdb->prefix . 'clm_notification_log';
		$now        = gmdate( 'Y-m-d H:i:s' );
		$error_code = $sent ? null : self::safe_notification_error_code( $error_code );
		if ( $sent ) {
			$sql = $wpdb->prepare(
				"UPDATE %i
				 SET content_hash = %s, state = 'sent', sent_at = %s, last_error_code = NULL, updated_at = %s
				 WHERE id = %d
				   AND attempts = %d
				   AND notification_kind = 'support_digest'
				   AND object_id = %s
				   AND occurrence_date = %s
				   AND state = 'sending'",
				$table,
				$content_hash,
				$now,
				$now,
				$claim['id'],
				$claim['attempts'],
				$week_id,
				$occurrence_date
			);
		} else {
			$sql = $wpdb->prepare(
				"UPDATE %i
				 SET content_hash = %s, state = 'failed', sent_at = NULL, last_error_code = %s, updated_at = %s
				 WHERE id = %d
				   AND attempts = %d
				   AND notification_kind = 'support_digest'
				   AND object_id = %s
				   AND occurrence_date = %s
				   AND state = 'sending'",
				$table,
				$content_hash,
				$error_code,
				$now,
				$claim['id'],
				$claim['attempts'],
				$week_id,
				$occurrence_date
			);
		}
		$updated = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return 1 === $updated;
	}

	/**
	 * Keep provider-controlled text and identifiers out of CLM records.
	 *
	 * @param string|null $error_code Proposed local code.
	 */
	private static function safe_mail_error_code( ?string $error_code ): string {
		return in_array( $error_code, self::MAIL_ERROR_CODES, true ) ? $error_code : 'wp_mail_failed';
	}

	/**
	 * Keep arbitrary provider or exception text out of notification records.
	 *
	 * @param string|null $error_code Proposed local code.
	 */
	private static function safe_notification_error_code( ?string $error_code ): string {
		return in_array( $error_code, self::NOTIFICATION_ERROR_CODES, true ) ? $error_code : 'wp_mail_failed';
	}

	/**
	 * Extract the address without putting it in logs or message metadata.
	 *
	 * @param array<string,mixed> $talk Public-talk reminder row.
	 * @return string Sanitized recipient address, or an empty string.
	 */
	private static function talk_email( array $talk ): string {
		if ( ! empty( $talk['speaker_payload_encrypted'] ) ) {
			try {
				$payload = json_decode(
					Crypto::decrypt(
						(string) $talk['speaker_payload_encrypted'],
						'talk.speaker',
						(string) $talk['id'],
						null
					),
					true,
					16,
					JSON_THROW_ON_ERROR
				);
				return is_array( $payload ) ? sanitize_email( (string) ( $payload['speakerEmail'] ?? '' ) ) : '';
			} catch ( \Throwable $error ) {
				self::audit( 'crypto.decrypt_failed', 'public_talk', (string) $talk['id'], 'failure', array( 'field' => 'speaker_email' ) );
				return '';
			}
		}
		$email = isset( $talk['speaker_email'] ) ? sanitize_email( $talk['speaker_email'] ) : '';
		if ( $email || empty( $talk['speaker_email_encrypted'] ) ) {
			return $email;
		}
		try {
			return sanitize_email(
				Crypto::decrypt(
					(string) $talk['speaker_email_encrypted'],
					'public_talk.speaker_email',
					(string) $talk['id'],
					null
				)
			);
		} catch ( \Throwable $error ) {
			self::audit( 'crypto.decrypt_failed', 'public_talk', (string) $talk['id'], 'failure', array( 'field' => 'speaker_email' ) );
			return '';
		}
	}

	/** Delete expired short-lived public form sessions. */
	private static function purge_public_sessions(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'clm_public_sessions';
		if ( self::cleanup_table_exists( $table ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
			Db::clear_error();
			self::assert_cleanup_query(
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$table}
						 WHERE expires_at < %s
						 ORDER BY expires_at,id
						 LIMIT 5000",
						gmdate( 'Y-m-d H:i:s' )
					)
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Delete disabled, consumed, or expired invitations after their retention window.
	 *
	 * Retention begins at the terminal event: the disable update, the last
	 * successful consumption, or the expiry timestamp. This keeps the configured
	 * period independent of when the invitation was originally issued.
	 *
	 * @throws \RuntimeException When retention configuration or any cleanup query is unavailable.
	 */
	private static function purge_expired_invites(): void {
		global $wpdb;
		$days   = self::retention_days( 'inviteRetentionDays', 30, 1, 365 );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * $days );
		$failed = false;
		foreach ( array( 'clm_emergency_invites', 'clm_public_talk_invites' ) as $suffix ) {
			try {
				$table = $wpdb->prefix . $suffix;
				if ( ! self::cleanup_table_exists( $table ) ) {
					$failed = true;
					continue;
				}
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
				$queries = array(
					$wpdb->prepare(
						"DELETE FROM {$table}
						 WHERE disabled = 1
						   AND updated_at < %s
						 ORDER BY updated_at,id
						 LIMIT 5000",
						$cutoff
					),
					$wpdb->prepare(
						"DELETE FROM {$table}
						 WHERE max_uses > 0
						   AND use_count >= max_uses
						   AND last_used_at IS NOT NULL
						   AND last_used_at < %s
						 ORDER BY last_used_at,id
						 LIMIT 5000",
						$cutoff
					),
					$wpdb->prepare(
						"DELETE FROM {$table}
						 WHERE expires_at IS NOT NULL
						   AND expires_at < %s
						 ORDER BY expires_at,id
						 LIMIT 5000",
						$cutoff
					),
				);
				foreach ( $queries as $query ) {
					try {
						Db::clear_error();
						// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each bounded statement above is prepared before execution.
						self::assert_cleanup_query( $wpdb->query( $query ) );
					} catch ( \Throwable ) {
						$failed = true;
					}
				}
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			} catch ( \Throwable ) {
				$failed = true;
			}
		}
		if ( $failed ) {
			throw new \RuntimeException( 'invite_cleanup_failed' );
		}
	}

	/** Delete source-free workbook import metadata after its configured period. */
	private static function purge_uploaded_schedules(): void {
		global $wpdb;
		$table  = Installer::table( 'uploaded_schedules' );
		$days   = self::retention_days( 'importMetadataRetentionDays', 30, 1, 365 );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		if ( self::cleanup_table_exists( $table ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
			Db::clear_error();
			self::assert_cleanup_query(
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE uploaded_at < %s ORDER BY uploaded_at,id LIMIT 5000", $cutoff ) )
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/** Delete audit events beyond the configured retention window. */
	private static function purge_audit_events(): void {
		global $wpdb;
		$table  = Installer::table( 'audit_log' );
		$days   = self::retention_days( 'auditRetentionDays', 365, 90, 3650 );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * $days );
		if ( self::cleanup_table_exists( $table ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
			Db::clear_error();
			self::assert_cleanup_query(
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE occurred_at < %s ORDER BY occurred_at,id LIMIT 5000", $cutoff ) )
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/** Purge notification metadata after the approved mail-metadata retention window. */
	private static function purge_notification_log(): void {
		global $wpdb;
		$table  = $wpdb->prefix . 'clm_notification_log';
		$days   = self::retention_days( 'mailMetadataRetentionDays', 90, 90, 3650 );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * $days );
		if ( self::cleanup_table_exists( $table ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
			Db::clear_error();
			self::assert_cleanup_query(
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE updated_at < %s ORDER BY updated_at,id LIMIT 5000", $cutoff ) )
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Turn a database cleanup failure into a fixed, locally contained signal.
	 *
	 * @param int|false $result WordPress database write result.
	 * @throws \RuntimeException When the database rejected the cleanup query.
	 */
	private static function assert_cleanup_query( int|false $result ): void {
		if ( false === $result || Db::has_error() ) {
			throw new \RuntimeException( 'cleanup_query_failed' );
		}
	}

	/**
	 * Check a cleanup table without treating a database read failure as absence.
	 *
	 * @param string $table Fully prefixed internal table name.
	 * @return bool Whether the table exists.
	 * @throws \RuntimeException When table metadata cannot be read.
	 */
	private static function cleanup_table_exists( string $table ): bool {
		Db::clear_error();
		$exists = self::table_exists( $table );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'cleanup_table_check_failed' );
		}
		return $exists;
	}

	/**
	 * Check whether an internal plugin table exists.
	 *
	 * @param string $table Fully prefixed internal table name.
	 * @return bool Whether the table exists.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Read a bounded operational setting from the plugin's private table.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Value returned when the setting is unavailable.
	 * @return mixed Decoded setting value or the supplied fallback.
	 */
	private static function setting( string $key, mixed $fallback ): mixed {
		global $wpdb;
		$table = Installer::table( 'settings' );
		if ( ! self::table_exists( $table ) ) {
			return $fallback;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT setting_value FROM {$table} WHERE setting_key = %s", $key ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_string( $value ) ) {
			return $fallback;
		}
		try {
			return json_decode( $value, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \Throwable $error ) {
			return $fallback;
		}
	}

	/**
	 * Read a verified retention period before issuing an irreversible delete.
	 *
	 * A missing setting row uses the reviewed default only after the settings
	 * table and query have both been verified. Storage faults and malformed or
	 * out-of-range values fail closed so cleanup cannot silently shorten an
	 * administrator-approved retention period.
	 *
	 * @param string $key      Allowlisted retention setting key.
	 * @param int    $fallback Reviewed default used only when the row is absent.
	 * @param int    $minimum  Smallest approved value.
	 * @param int    $maximum  Largest approved value.
	 * @return int Verified retention period in days.
	 * @throws \RuntimeException When retention configuration cannot be verified.
	 */
	private static function retention_days( string $key, int $fallback, int $minimum, int $maximum ): int {
		global $wpdb;
		if ( $fallback < $minimum || $fallback > $maximum ) {
			throw new \RuntimeException( 'retention_setting_unavailable' );
		}

		try {
			$table = Installer::table( 'settings' );
			if ( ! self::cleanup_table_exists( $table ) ) {
				throw new \RuntimeException( 'retention_setting_unavailable' );
			}
			Db::clear_error();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table name.
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT setting_value FROM {$table} WHERE setting_key = %s", $key ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'retention_setting_unavailable' );
			}
		} catch ( \Throwable ) {
			throw new \RuntimeException( 'retention_setting_unavailable' );
		}

		if ( null === $value ) {
			return $fallback;
		}
		if ( ! is_string( $value ) ) {
			throw new \RuntimeException( 'retention_setting_unavailable' );
		}
		try {
			$decoded = json_decode( $value, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \Throwable ) {
			throw new \RuntimeException( 'retention_setting_unavailable' );
		}
		if ( ! is_int( $decoded ) || $decoded < $minimum || $decoded > $maximum ) {
			throw new \RuntimeException( 'retention_setting_unavailable' );
		}
		return $decoded;
	}

	/**
	 * Write a privacy-minimized operational audit event when auditing is loaded.
	 *
	 * @param string              $action   Audit action.
	 * @param string              $type     Object type.
	 * @param string              $id       Object identifier.
	 * @param string              $outcome  Success or failure outcome.
	 * @param array<string,mixed> $metadata Privacy-safe metadata.
	 */
	private static function audit( string $action, string $type, string $id, string $outcome, array $metadata ): void {
		Audit::log( $action, $type, $id, null, $outcome, $metadata );
	}
}
