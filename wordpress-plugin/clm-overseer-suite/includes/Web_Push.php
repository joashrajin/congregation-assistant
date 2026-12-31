<?php
/**
 * Privacy-minimized Web Push notifications (RFC 8291 aes128gcm & RFC 8292 VAPID).
 *
 * Push services (Apple Push Service / APNs web push, FCM, Mozilla autopush)
 * never receive participant names, assignment details, or congregation message
 * text. The Android app is sent only a generic, content-free wake-up signal. An
 * alert of the web app can say what is new, inside the notice that is encrypted
 * for that one device (see payloads_with_words()).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Tables;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Manages VAPID keys, encrypted push subscriptions, and privacy-minimized delivery. */
final class Web_Push {
	public const VAPID_OPTION     = 'clm_overseer_web_push_vapid';
	public const MESSAGE_HOOK     = 'clm_overseer_web_push_message';
	public const INBOX_HOOK       = 'clm_overseer_web_push_inbox';
	public const RETRY_HOOK       = 'clm_overseer_web_push_retry';
	public const STATS_OPTION     = 'clm_overseer_web_push_stats';
	private const PURPOSE_VAPID   = 'web_push_vapid';
	private const PURPOSE_SUB     = 'web_push_subscription';
	private const MAX_ENDPOINT    = 2048;
	private const DEFAULT_TTL     = 86400;
	private const TEST_RATE_LIMIT = 5;
	private const TEST_WINDOW     = HOUR_IN_SECONDS;

	/** Rows read per query while sending to many devices. */
	private const BATCH_SIZE = 100;

	/** Maximum Web Push HTTP requests dispatched concurrently in one chunk. */
	private const CONCURRENT_BATCH_SIZE = 10;

	/** Seconds one background pass may spend sending; the rest waits for the next pass. */
	public const BATCH_BUDGET = 20;

	/** Seconds to wait for a push service: short in a background pass, longer for the test the person is watching. */
	private const BATCH_TIMEOUT = 3;
	private const TEST_TIMEOUT  = 8;

	/** Seconds a request may go on sending after its answer has reached the person who made it. */
	private const AFTER_RESPONSE_BUDGET = 10;

	/** Seconds before the WP-Cron fallback fires if an after-response worker crashes before finishing. */
	private const AFTER_RESPONSE_FALLBACK_DELAY = self::AFTER_RESPONSE_BUDGET + 5;

	/** How many times one message or inbox notice is tried when the push service does not answer or is down. */
	private const MAX_SEND_ATTEMPTS = 3;

	/** Seconds to wait before trying again after the first and the second failed try. */
	private const RETRY_DELAYS = array( 60, 300 );

	/** Bytes every notice is padded to before it is encrypted, so its size does not tell the push service what it is. */
	private const PADDED_PAYLOAD_BYTES = 128;

	/**
	 * The same for the web app, whose notices say what is new: every one of
	 * them has this size, also one that says nothing. Encrypted it is 2,662
	 * bytes. Push services take 4,096, but Mozilla sends those for Firefox on
	 * Android on through Google in base64, where 3,000 is about the most.
	 */
	private const PADDED_WEB_PAYLOAD_BYTES = 2560;

	/** What the web app's reminder of a coming part says. */
	private const REMINDER_TODAY     = array(
		'title' => 'Assignment today',
		'body'  => 'Open the app to see it.',
	);
	private const REMINDER_TOMORROW  = array(
		'title' => 'Assignment tomorrow',
		'body'  => 'Open the app to see it.',
	);
	private const REMINDER_BOTH_DAYS = array(
		'title' => 'Assignments today and tomorrow',
		'body'  => 'Open the app to see them.',
	);

	/** Days of delivery counts kept for Site Health. */
	private const STATS_DAYS = 7;

	/**
	 * The kinds of notice this request sends after its answer; empty when it has arranged nothing.
	 *
	 * @var array<string,bool>
	 */
	private static array $sends_after_response = array();

	/** A subscription the push service or this site cannot use is removed after this many refusals in a row. */
	private const MAX_FAILED_ATTEMPTS = 3;

	/**
	 * Request-scoped cache of the unlocked VAPID keypair, keyed by stored public key and ciphertext.
	 *
	 * @var array{cache_key:string,public_b64url:string,private_pem:string,private_key:\OpenSSLAsymmetricKey}|null
	 */
	private static ?array $vapid_cache = null;

	/**
	 * Replacement clock for the sending budget, used by the unit tests only.
	 *
	 * @var (callable():float)|null
	 */
	private static $clock = null;

	/**
	 * Request-scoped positive cache for web_push_subscriptions table availability,
	 * keyed by wpdb instance ID and resolved table name.
	 *
	 * @var array<string,bool>
	 */
	private static array $table_exists_cache = array();

	/**
	 * Whether this PHP request has already called spawn_cron().
	 *
	 * @var bool
	 */
	private static bool $cron_spawned = false;

	/**
	 * The kinds of notice whose delivery pass rescheduled its hook for another run.
	 *
	 * @var array<string,bool>
	 */
	private static array $delivery_rescheduled = array();

	/** Reset request-scoped table availability and cron spawn caches (for tests). */
	public static function reset_runtime_caches_for_tests(): void {
		self::$table_exists_cache   = array();
		self::$cron_spawned         = false;
		self::$delivery_rescheduled = array();
		self::$sends_after_response = array();
	}

	/** Reset the request-scoped web_push_subscriptions table availability cache (for tests). */
	public static function reset_table_exists_cache(): void {
		self::$table_exists_cache = array();
	}

	/**
	 * Fixed P-256 uncompressed SPKI DER header (RFC 5480):
	 * SEQUENCE(89) { SEQUENCE(19) { ecPublicKey, prime256v1 }, BIT STRING(66, 0 unused) }.
	 */
	private const P256_SPKI_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	/**
	 * Built-in browser push service host suffixes allowed for subscriptions.
	 *
	 * @var list<string>
	 */
	private const ALLOWED_HOST_SUFFIXES = array(
		'push.apple.com',
		'fcm.googleapis.com',
		'jmt17.google.com',
		'push.services.mozilla.com',
		'notify.windows.com',
	);

	/**
	 * Return the site's URL-safe base64 uncompressed P-256 VAPID application server key.
	 *
	 * @throws Domain_Error When encryption keys or OpenSSL EC support are unavailable.
	 */
	public static function vapid_public_key(): string {
		$keys = self::load_or_create_vapid_keys();
		return $keys['public_b64url'];
	}

	/**
	 * Return Web Push status and preferences for one authenticated device.
	 *
	 * @param string $device_id Validated device identifier.
	 * @return array{
	 *   vapidPublicKey:string,
	 *   subscribed:bool,
	 *   notifyMessages:bool,
	 *   notifyAssignments:bool,
	 *   notifyInbox:bool,
	 *   notifyReports:bool,
	 *   reportRemindersAvailable:bool
	 * }
	 * @throws \RuntimeException When the subscription status query fails.
	 */
	public static function status_for_device( string $device_id ): array {
		global $wpdb;
		$device_id  = Input::id( $device_id, 'deviceId' );
		$public_key = self::vapid_public_key();
		if ( ! self::table_exists() ) {
			return array(
				'vapidPublicKey'    => $public_key,
				'subscribed'        => false,
				'notifyMessages'    => true,
				'notifyAssignments' => true,
				'notifyInbox'       => true,
				'notifyReports'     => true,
			) + self::report_reminders_available();
		}
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT endpoint_hash, notify_messages, notify_assignments, notify_inbox, notify_reports FROM %i WHERE device_id = %s',
				Tables::name( 'web_push_subscriptions' ),
				$device_id
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Web Push status could not be read.' );
		}
		if ( ! is_array( $row ) || '' === (string) ( $row['endpoint_hash'] ?? '' ) ) {
			return array(
				'vapidPublicKey'    => $public_key,
				'subscribed'        => false,
				'notifyMessages'    => true,
				'notifyAssignments' => true,
				'notifyInbox'       => true,
				'notifyReports'     => true,
			) + self::report_reminders_available();
		}

		return array(
			'vapidPublicKey'    => $public_key,
			'subscribed'        => true,
			'notifyMessages'    => 1 === (int) ( $row['notify_messages'] ?? 1 ),
			'notifyAssignments' => 1 === (int) ( $row['notify_assignments'] ?? 1 ),
			'notifyInbox'       => 1 === (int) ( $row['notify_inbox'] ?? 1 ),
			'notifyReports'     => 1 === (int) ( $row['notify_reports'] ?? 1 ),
		) + self::report_reminders_available();
	}

	/**
	 * Validate and persist an encrypted push subscription for one device.
	 *
	 * @param string              $device_id Validated device identifier.
	 * @param array<string,mixed> $input     Untrusted request payload.
	 * @return array{
	 *   vapidPublicKey:string,
	 *   subscribed:bool,
	 *   notifyMessages:bool,
	 *   notifyAssignments:bool,
	 *   notifyInbox:bool,
	 *   notifyReports:bool,
	 *   reportRemindersAvailable:bool
	 * }
	 * @throws Domain_Error When input or encryption state is invalid.
	 * @throws \RuntimeException When serialization fails.
	 */
	public static function save_subscription( string $device_id, array $input ): array {
		global $wpdb;
		$device_id = Input::id( $device_id, 'deviceId' );
		if ( ! Crypto::is_configured() ) {
			throw new Domain_Error( 'Encryption is not configured for Web Push on this site.', 503, 'web_push_unavailable' );
		}
		self::require_table();

		$validated   = self::validate_subscription_input( $input );
		$public_key  = self::vapid_public_key();
		$payload_raw = wp_json_encode(
			array(
				'endpoint' => $validated['endpoint'],
				'p256dh'   => $validated['p256dh_b64url'],
				'auth'     => $validated['auth_b64url'],
			),
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
		if ( ! is_string( $payload_raw ) ) {
			throw new \RuntimeException( 'Push subscription could not be serialized.' );
		}
		$ciphertext    = Crypto::encrypt( $payload_raw, self::PURPOSE_SUB, $device_id );
		$endpoint_hash = hash_hmac( 'sha256', $validated['endpoint'], Crypto::data_subkey( self::PURPOSE_SUB ) );
		$now           = Input::now();

		// A page cached from before report reminders does not send the choice: a
		// stored one is kept, and a new subscription starts with its assignment choice.
		$notify_reports = $validated['notifyReports'] ?? $validated['notifyAssignments'];

		Db::transaction(
			static function () use ( $wpdb, $device_id, $endpoint_hash, $ciphertext, $validated, $now, &$notify_reports ): void {
				$table = Tables::name( 'web_push_subscriptions' );
				Db::clear_error();
				$existing = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT device_id, created_at, notify_reports FROM %i WHERE device_id = %s FOR UPDATE',
						$table,
						$device_id
					),
					ARRAY_A
				);
				if ( Db::has_error() ) {
					throw new \RuntimeException( 'Web Push subscription could not be read safely.' );
				}
				if ( is_array( $existing ) ) {
					if ( null === $validated['notifyReports'] && isset( $existing['notify_reports'] ) ) {
						$notify_reports = 1 === (int) $existing['notify_reports'];
					}
					Db::assert_write(
						$wpdb->update(
							$table,
							array(
								'endpoint_hash'           => $endpoint_hash,
								'subscription_ciphertext' => $ciphertext,
								'notify_messages'         => $validated['notifyMessages'] ? 1 : 0,
								'notify_assignments'      => $validated['notifyAssignments'] ? 1 : 0,
								'notify_inbox'            => $validated['notifyInbox'] ? 1 : 0,
								'notify_reports'          => $notify_reports ? 1 : 0,
								// What the browser just sent starts with a clean record.
								'failed_attempts'         => 0,
								'updated_at'              => $now,
							),
							array( 'device_id' => $device_id ),
							array( '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s' ),
							array( '%s' )
						),
						'Web Push subscription could not be updated.'
					);
				} else {
					Db::assert_write(
						$wpdb->insert(
							$table,
							array(
								'device_id'                => $device_id,
								'endpoint_hash'            => $endpoint_hash,
								'subscription_ciphertext'  => $ciphertext,
								'notify_messages'          => $validated['notifyMessages'] ? 1 : 0,
								'notify_assignments'       => $validated['notifyAssignments'] ? 1 : 0,
								'notify_inbox'             => $validated['notifyInbox'] ? 1 : 0,
								'notify_reports'           => $notify_reports ? 1 : 0,
								'last_assignment_reminder_date' => null,
								'last_report_reminder_key' => null,
								'created_at'               => $now,
								'updated_at'               => $now,
							),
							array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
						),
						'Web Push subscription could not be stored.'
					);
				}
				Security::require_audit( 'web_push.subscribe', 'mobile_device', $device_id, null );
			}
		);

		return array(
			'vapidPublicKey'    => $public_key,
			'subscribed'        => true,
			'notifyMessages'    => $validated['notifyMessages'],
			'notifyAssignments' => $validated['notifyAssignments'],
			'notifyInbox'       => $validated['notifyInbox'],
			'notifyReports'     => $notify_reports,
		) + self::report_reminders_available();
	}

	/**
	 * Whether the congregation has switched monthly report reminders on, for the status answers.
	 *
	 * The device's own choice (notifyReports) is kept either way; this only lets the page say
	 * that nothing is sent while the congregation switch is off.
	 *
	 * @return array{reportRemindersAvailable:bool}
	 */
	private static function report_reminders_available(): array {
		return array( 'reportRemindersAvailable' => Domain\Settings::report_reminder_config()['enabled'] );
	}

	/**
	 * Delete the stored push subscription for a device.
	 *
	 * @param string $device_id Validated device identifier.
	 * @param bool   $strict    When false, silently skips if table is absent or in a unit-test mock.
	 * @throws Domain_Error When strict mode is enabled and the table is missing.
	 */
	public static function delete_subscription( string $device_id, bool $strict = true ): void {
		global $wpdb;
		$device_id = Input::id( $device_id, 'deviceId' );
		if ( ! self::table_exists() ) {
			if ( $strict ) {
				throw new Domain_Error( 'Web Push is unavailable until database upgrades complete.', 503, 'web_push_unavailable' );
			}
			return;
		}
		if ( ! $strict ) {
			if ( is_object( $wpdb ) && method_exists( $wpdb, 'delete' ) ) {
				$wpdb->delete( Tables::name( 'web_push_subscriptions' ), array( 'device_id' => $device_id ), array( '%s' ) );
			}
			return;
		}
		Db::clear_error();
		Db::assert_write(
			$wpdb->delete( Tables::name( 'web_push_subscriptions' ), array( 'device_id' => $device_id ), array( '%s' ) ),
			'Web Push subscription could not be deleted.'
		);
		Security::require_audit( 'web_push.unsubscribe', 'mobile_device', $device_id, null );
	}

	/**
	 * Send one generic test push notification to the calling device.
	 *
	 * @param string $device_id Validated device identifier.
	 * @return array{sent:bool,status:string}
	 * @throws Domain_Error When unsubscribed, rate limited, or unavailable.
	 */
	public static function send_test( string $device_id ): array {
		global $wpdb;
		$device_id = Input::id( $device_id, 'deviceId' );
		if ( ! Crypto::is_configured() || ! self::table_exists() ) {
			throw new Domain_Error( 'Web Push notifications are not available on this site.', 503, 'web_push_unavailable' );
		}
		$reservation = Abuse_Control_Store::reserve( 'web_push_test', $device_id, self::TEST_RATE_LIMIT, self::TEST_WINDOW, 60, 5 );
		if ( false === $reservation ) {
			throw new Domain_Error( 'Too many test notifications requested recently. Try again later.', 429, 'rate_limited' );
		}
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT s.*, d.platform FROM %i s INNER JOIN %i d ON d.id = s.device_id WHERE s.device_id = %s',
				Tables::name( 'web_push_subscriptions' ),
				Tables::name( 'mobile_devices' ),
				$device_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			throw new Domain_Error( 'Enable notifications on this device before sending a test.', 404, 'web_push_not_subscribed' );
		}

		$outcome = self::send_to_subscription_row( $row, 'test', self::TEST_TIMEOUT );
		if ( 'gone' === $outcome ) {
			throw new Domain_Error( 'Notifications stopped working on this device. Enable notifications again.', 410, 'web_push_subscription_gone' );
		}
		if ( 'sent' !== $outcome ) {
			throw new Domain_Error( 'The push service did not accept the test notification.', 502, 'web_push_delivery_failed' );
		}

		return array(
			'sent'   => true,
			'status' => 'sent',
		);
	}

	/**
	 * Mark every device that wants message notices as waiting for one, and ask WP-Cron to send them.
	 *
	 * Called right after a congregation message is saved. Nothing is sent inside the
	 * sender's own request: with many devices, or a slow push service, the sender
	 * would wait, see a failure, and send the message twice. Where PHP can finish
	 * the answer first, this request sends the notices once the sender has it;
	 * WP-Cron sends whatever is left. Never throws.
	 *
	 * @param int         $author_user_id        WordPress account it was posted or approved from: that account's own administrator devices need no notice of it.
	 * @param string      $audience_type         Notice audience scope ('all', 'elders', 'ministerial_servants', 'pioneers', 'group').
	 * @param int|null    $audience_group_id     Target field service group when $audience_type is 'group'.
	 * @param string|null $author_participant_id Publisher who wrote it: it is never new on their own phones, which are told of an approval instead.
	 */
	public static function queue_new_message( int $author_user_id = 0, string $audience_type = 'all', ?int $audience_group_id = null, ?string $author_participant_id = null ): void {
		global $wpdb;
		try {
			if ( ! Crypto::is_configured() || ! self::table_exists() ) {
				return;
			}
			$sub_table = Tables::name( 'web_push_subscriptions' );
			$dev_table = Tables::name( 'mobile_devices' );
			// Never equal to a device without a publisher.
			$author = (string) $author_participant_id;
			Db::clear_error();
			if ( 'all' === $audience_type ) {
				$marked = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i s INNER JOIN %i d ON d.id = s.device_id SET s.message_pending = 1 WHERE s.notify_messages = 1 AND NOT ( d.mode = 'admin' AND d.wp_user_id <=> %d ) AND NOT ( d.participant_id <=> %s )",
						$sub_table,
						$dev_table,
						$author_user_id,
						$author
					)
				);
			} else {
				$part_table = Tables::name( 'participants' );
				$today      = Input::today();
				$marked     = match ( $audience_type ) {
					'elders'               => $wpdb->query(
						$wpdb->prepare(
							"UPDATE %i s INNER JOIN %i d ON d.id = s.device_id INNER JOIN %i p ON p.id = d.participant_id AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s) SET s.message_pending = 1 WHERE s.notify_messages = 1 AND NOT ( d.mode = 'admin' AND d.wp_user_id <=> %d ) AND NOT ( d.participant_id <=> %s ) AND p.is_elder = 1",
							$sub_table,
							$dev_table,
							$part_table,
							$today,
							$author_user_id,
							$author
						)
					),
					'ministerial_servants' => $wpdb->query(
						$wpdb->prepare(
							"UPDATE %i s INNER JOIN %i d ON d.id = s.device_id INNER JOIN %i p ON p.id = d.participant_id AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s) SET s.message_pending = 1 WHERE s.notify_messages = 1 AND NOT ( d.mode = 'admin' AND d.wp_user_id <=> %d ) AND NOT ( d.participant_id <=> %s ) AND p.is_ministerial_servant = 1",
							$sub_table,
							$dev_table,
							$part_table,
							$today,
							$author_user_id,
							$author
						)
					),
					'pioneers'             => $wpdb->query(
						$wpdb->prepare(
							"UPDATE %i s INNER JOIN %i d ON d.id = s.device_id INNER JOIN %i p ON p.id = d.participant_id AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s) SET s.message_pending = 1 WHERE s.notify_messages = 1 AND NOT ( d.mode = 'admin' AND d.wp_user_id <=> %d ) AND NOT ( d.participant_id <=> %s ) AND ( (p.pioneer_status IS NOT NULL AND p.pioneer_status <> '' AND p.pioneer_status <> 'none') OR p.is_continuous_auxiliary = 1 )",
							$sub_table,
							$dev_table,
							$part_table,
							$today,
							$author_user_id,
							$author
						)
					),
					'group'                => ( null !== $audience_group_id && $audience_group_id > 0 )
						? $wpdb->query(
							$wpdb->prepare(
								"UPDATE %i s INNER JOIN %i d ON d.id = s.device_id INNER JOIN %i p ON p.id = d.participant_id AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s) SET s.message_pending = 1 WHERE s.notify_messages = 1 AND NOT ( d.mode = 'admin' AND d.wp_user_id <=> %d ) AND NOT ( d.participant_id <=> %s ) AND p.group_id = %d",
								$sub_table,
								$dev_table,
								$part_table,
								$today,
								$author_user_id,
								$author,
								$audience_group_id
							)
						)
						: 0,
					default                => 0,
				};
			}
			if ( false === $marked || Db::has_error() ) {
				do_action( 'clm_overseer_internal_error', 'web_push_message_notify', 'failed' );
				return;
			}
			self::dispatch_immediate( 'message', self::MESSAGE_HOOK );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_message_notify', 'failed' );
		}
	}

	/**
	 * Mark subscribed devices of the given participants as waiting for an inbox wake-up push.
	 *
	 * Runs asynchronously via WP-Cron so assignment or report saves never wait
	 * on push services. Never throws.
	 *
	 * With a delay, delayed updates that follow within it give one push
	 * together: the devices stay marked until the one event runs. An ordinary
	 * update in that time is not held back: it is sent at once, and takes the
	 * waiting ones along. Nothing starts WP-Cron when a delay ends; the first
	 * request WordPress gets after it does, or the server's own scheduler.
	 *
	 * @param array $participant_ids Recipients with new inbox items.
	 * @param int   $delay           Seconds to wait before sending.
	 * @phpstan-param list<string> $participant_ids
	 */
	public static function queue_inbox_updates( array $participant_ids, int $delay = 0 ): void {
		global $wpdb;
		try {
			$participant_ids = array_values( array_unique( array_filter( $participant_ids, static fn( mixed $v ): bool => is_string( $v ) && '' !== $v ) ) );
			if ( array() === $participant_ids || ! Crypto::is_configured() || ! self::table_exists() ) {
				return;
			}
			$sub_table = Tables::name( 'web_push_subscriptions' );
			$dev_table = Tables::name( 'mobile_devices' );
			$now       = Input::now();
			foreach ( array_chunk( $participant_ids, 200 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$args         = array_merge( array( $sub_table, $dev_table, $now ), $chunk );
				Db::clear_error();
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated %s placeholders.
				$marked = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i s
						 INNER JOIN %i d ON d.id = s.device_id
						 SET s.inbox_pending = 1
						 WHERE s.notify_inbox = 1
						   AND d.revoked_at IS NULL
						   AND d.refresh_expires_at >= %s
						   AND d.participant_id IN ($placeholders)",
						...$args
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				if ( false === $marked || Db::has_error() ) {
					do_action( 'clm_overseer_internal_error', 'web_push_inbox_notify', 'failed' );
					return;
				}
			}
			if ( $delay <= 0 ) {
				self::dispatch_immediate( 'inbox', self::INBOX_HOOK );
			} else {
				self::schedule_delivery( self::INBOX_HOOK, $delay );
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_inbox_notify', 'failed' );
		}
	}

	/**
	 * Take participants with nothing unread in their inbox off the waiting
	 * list, when an item was taken back before its push was sent: an alert
	 * must not open an empty inbox. Never throws.
	 *
	 * @param array $participant_ids Participants whose unread inbox items were removed or hidden.
	 * @param array $hidden_ids      Ids of unread items their inboxes leave out for now.
	 * @phpstan-param list<string> $participant_ids
	 * @phpstan-param list<string> $hidden_ids
	 */
	public static function forget_empty_inboxes( array $participant_ids, array $hidden_ids = array() ): void {
		global $wpdb;
		try {
			$participant_ids = array_values( array_unique( array_filter( $participant_ids, static fn( string $id ): bool => '' !== $id ) ) );
			if ( array() === $participant_ids || ! self::table_exists() ) {
				return;
			}
			foreach ( array_chunk( $participant_ids, 200 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$shown        = array() === $hidden_ids ? '' : ' AND n.id NOT IN (' . implode( ',', array_fill( 0, count( $hidden_ids ), '%s' ) ) . ')';
				Db::clear_error();
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN lists of validated %s placeholders.
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE %i s
						 INNER JOIN %i d ON d.id = s.device_id
						 LEFT JOIN %i n ON n.recipient_participant_id = d.participant_id AND n.read_at IS NULL$shown
						 SET s.inbox_pending = 0
						 WHERE s.inbox_pending > 0
						   AND n.id IS NULL
						   AND d.participant_id IN ($placeholders)",
						Tables::name( 'web_push_subscriptions' ),
						Tables::name( 'mobile_devices' ),
						Tables::name( 'notifications' ),
						...array_merge( $hidden_ids, $chunk )
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				if ( Db::has_error() ) {
					do_action( 'clm_overseer_internal_error', 'web_push_inbox_notify', 'failed' );
					return;
				}
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_inbox_notify', 'failed' );
		}
	}

	/**
	 * Send the generic "new message" notice to every device waiting for its first try.
	 *
	 * Runs from WP-Cron (its own event, and the hourly job as a fallback). Each
	 * device is taken off the waiting list before its notice is sent, so two runs
	 * at once, or a run that is cut short, never send the same notice twice and
	 * the next run carries on where this one stopped. Never throws.
	 *
	 * @param float|null $deadline Optional Unix timestamp budget deadline; defaults to now + BATCH_BUDGET.
	 * @return int Count of notices the push services accepted.
	 */
	public static function deliver_pending_messages( ?float $deadline = null ): int {
		return self::deliver_pending_kind( 'message', $deadline );
	}

	/**
	 * Send the generic "inbox update" notice to every device waiting for its first try.
	 *
	 * @param float|null $deadline Optional Unix timestamp budget deadline; defaults to now + BATCH_BUDGET.
	 * @return int Count of notices the push services accepted.
	 */
	public static function deliver_pending_inbox( ?float $deadline = null ): int {
		return self::deliver_pending_kind( 'inbox', $deadline );
	}

	/**
	 * The hourly job: tidy up, send what is still waiting, then send the day's assignment reminders.
	 *
	 * Message and inbox notices share one BATCH_BUDGET, because each of them asks WP-Cron for another
	 * run when its time is up. Assignment reminders are only ever sent from this job, so they keep a
	 * budget of their own: a backlog of notices must not use up the reminders' time.
	 */
	public static function run_hourly_job(): void {
		self::purge_orphaned();
		$deadline = self::now() + self::BATCH_BUDGET;
		self::deliver_pending_messages( $deadline );
		self::forget_read_inboxes();
		self::reread_scheduled_events();
		// An event that is still to come belongs to request alerts held back on purpose, and sends them itself.
		if ( (int) wp_next_scheduled( self::INBOX_HOOK ) <= time() ) {
			self::deliver_pending_inbox( $deadline );
		}
		self::send_forgotten_retries( $deadline );
		self::send_due_assignment_reminders();
		self::send_due_report_reminders();
	}

	/**
	 * Replace the clock the sending budget is measured with. For the unit tests only.
	 *
	 * @internal
	 * @param (callable():float)|null $clock Clock that returns Unix time in seconds, or null for the real one.
	 */
	public static function set_clock_for_tests( ?callable $clock ): void {
		self::$clock = $clock;
	}

	/** Unix time in seconds, as the sending budget sees it. */
	private static function now(): float {
		return null === self::$clock ? microtime( true ) : (float) ( self::$clock )();
	}

	/** WP-Cron callback for MESSAGE_HOOK: send the waiting message notices. */
	public static function run_message_delivery(): void {
		self::deliver_pending_messages();
	}

	/**
	 * WP-Cron callback for INBOX_HOOK: send the waiting inbox notices, except for requests nobody
	 * has to answer any more and for people who have read everything meanwhile.
	 *
	 * @param float|null $deadline Optional Unix timestamp budget deadline; defaults to now + BATCH_BUDGET.
	 */
	public static function run_inbox_delivery( ?float $deadline = null ): void {
		self::retire_and_forget_inboxes();
		self::deliver_pending_inbox( $deadline );
	}

	/**
	 * Retire closed requests and drop waiting alerts for participants whose inbox
	 * has nothing unread left, in one coordinated pass. Never throws.
	 */
	private static function retire_and_forget_inboxes(): void {
		Notifications::retire_closed_requests( 500, self::waiting_inbox_participants() );
	}

	/**
	 * Participants currently waiting for an inbox wake-up alert. Never throws.
	 *
	 * @return string[]
	 */
	private static function waiting_inbox_participants(): array {
		global $wpdb;
		try {
			if ( ! self::table_exists() || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) ) {
				return array();
			}
			Db::clear_error();
			$people = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT d.participant_id FROM %i s INNER JOIN %i d ON d.id = s.device_id WHERE s.inbox_pending > 0 AND d.participant_id IS NOT NULL',
					Tables::name( 'web_push_subscriptions' ),
					Tables::name( 'mobile_devices' )
				)
			);
			if ( Db::has_error() || ! is_array( $people ) ) {
				do_action( 'clm_overseer_internal_error', 'web_push_inbox_notify', 'failed' );
				return array();
			}
			return array_map( 'strval', $people );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_inbox_notify', 'failed' );
			return array();
		}
	}

	/**
	 * Take everyone with nothing unread in their inbox off the waiting list: they
	 * read it while the notice was held back or waited for another try, and an
	 * alert must not open an inbox with nothing new. Never throws.
	 */
	private static function forget_read_inboxes(): void {
		$people = self::waiting_inbox_participants();
		if ( array() !== $people ) {
			Notifications::forget_read_alerts( $people );
		}
	}

	/**
	 * Deliver one kind of pending wake-up push across active subscriptions.
	 *
	 * The pending column holds the number of the try that is due: 1 for a new
	 * notice, 2 or 3 for one the push service did not take. A pass takes one
	 * number only: the notices that wait for another try are left to their own
	 * event (schedule_retry()), or every other pass would use up their tries
	 * before the push service has had time to recover. A device goes back on the
	 * list only after the pass, so one pass never tries a device twice.
	 *
	 * @param string     $kind     `message` or `inbox`.
	 * @param float|null $deadline Optional Unix timestamp budget deadline.
	 * @param int        $attempt  Number of the try to send.
	 */
	private static function deliver_pending_kind( string $kind, ?float $deadline = null, int $attempt = 1 ): int {
		$message        = 'message' === $kind;
		$pending_col    = $message ? 'message_pending' : 'inbox_pending';
		$pref_col       = $message ? 'notify_messages' : 'notify_inbox';
		$error_category = $message ? 'web_push_message_notify' : 'web_push_inbox_notify';
		$hook           = $message ? self::MESSAGE_HOOK : self::INBOX_HOOK;
		$run_again      = static function () use ( $kind, $hook, $attempt ): void {
			if ( 1 === $attempt ) {
				self::schedule_delivery( $hook );
				self::$delivery_rescheduled[ $kind ] = true;
			} else {
				self::schedule_retry( $kind, $attempt, 0 );
			}
		};
		$sent           = 0;
		$unsent         = array();
		$stats          = array(
			'sent'    => 0,
			'failed'  => 0,
			'removed' => 0,
			'lost'    => 0,
		);
		try {
			if ( ! Crypto::is_configured() || ! self::table_exists() ) {
				return 0;
			}
			$table              = Tables::name( 'web_push_subscriptions' );
			$effective_deadline = $deadline ?? ( self::now() + self::BATCH_BUDGET );
			if ( self::now() >= $effective_deadline ) {
				if ( self::has_pending_kind( $table, $pending_col, $attempt ) ) {
					$run_again();
				}
				return 0;
			}
			$vapid              = self::load_or_create_vapid_keys();
			$vapid_header_cache = array();
			do {
				if ( self::now() >= $effective_deadline ) {
					if ( self::has_pending_kind( $table, $pending_col, $attempt ) ) {
						$run_again();
					}
					return $sent;
				}
				$claim = self::claim_pending_micro_batch( $table, $pending_col, $attempt );
				if ( 'locked' === $claim['status'] ) {
					$run_again();
					return $sent;
				}
				if ( 'ok' !== $claim['status'] || array() === $claim['rows'] ) {
					break;
				}
				$fetched     = count( $claim['rows'] );
				$deliverable = array();
				foreach ( $claim['rows'] as $row ) {
					if ( 1 === (int) ( $row[ $pref_col ] ?? 0 ) ) {
						$deliverable[] = $row;
					}
				}
				if ( array() !== $deliverable ) {
					$unsent_ids = array();
					$sent_ids   = self::send_batch( $deliverable, $kind, $vapid, $vapid_header_cache, $unsent_ids, $attempt, $stats );
					$sent      += count( $sent_ids );
					$unsent     = array_merge( $unsent, array_map( 'strval', $unsent_ids ) );
				}
			} while ( self::CONCURRENT_BATCH_SIZE === $fetched );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', $error_category, 'failed' );
		} finally {
			self::queue_retries( $kind, $pending_col, $attempt, $unsent, $stats );
			self::record_stats( $stats );
		}
		return $sent;
	}

	/**
	 * Put devices whose push service did not take the notice back on the waiting list.
	 *
	 * A timeout may hide a notice that did arrive, so a person can now and then be
	 * alerted twice (the second card takes the place of the first). That is better
	 * than never, which is what a lost notice was before. Never throws.
	 *
	 * @param string            $kind        `message` or `inbox`.
	 * @param string            $pending_col Pending column of that kind.
	 * @param int               $attempt     Number of the try that failed.
	 * @param array             $device_ids  Devices it failed for.
	 * @param array<string,int> $stats       Accumulated delivery counts for the caller's pass.
	 * @phpstan-param list<string> $device_ids
	 */
	private static function queue_retries( string $kind, string $pending_col, int $attempt, array $device_ids, array &$stats ): void {
		global $wpdb;
		if ( array() === $device_ids ) {
			return;
		}
		if ( $attempt >= self::MAX_SEND_ATTEMPTS ) {
			$stats['lost'] = ( $stats['lost'] ?? 0 ) + count( $device_ids );
			return;
		}
		try {
			$marked = 0;
			foreach ( array_chunk( $device_ids, 200 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$args         = array_merge( array( Tables::name( 'web_push_subscriptions' ), $attempt + 1 ), $chunk );
				Db::clear_error();
				// Only a device nothing new was queued for meanwhile: a newer notice starts at its own first try.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Column name is a fixed internal constant and IN list uses validated %s placeholders.
				$changed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET {$pending_col} = %d WHERE device_id IN ($placeholders) AND {$pending_col} = 0",
						...$args
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				if ( false === $changed || Db::has_error() ) {
					do_action( 'clm_overseer_internal_error', 'web_push_retry', 'failed' );
					continue;
				}
				$marked += (int) $changed;
			}
			if ( $marked > 0 ) {
				self::schedule_retry( $kind, $attempt + 1, self::RETRY_DELAYS[ $attempt - 1 ] );
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_retry', 'failed' );
		}
	}

	/**
	 * Queue the WP-Cron event for one try of one kind.
	 *
	 * Each has an event of its own (WordPress tells events apart by their
	 * arguments). All devices share it, so one that is queued for sooner is put
	 * off: a notice that has only just failed would otherwise be tried again at
	 * once, and lose its tries before the push service is back.
	 *
	 * @param string $kind    `message` or `inbox`.
	 * @param int    $attempt Number of the try: 2 or 3.
	 * @param int    $delay   Seconds from now; 0 for a run that was cut short, which only needs the event to be there.
	 */
	private static function schedule_retry( string $kind, int $attempt, int $delay ): void {
		self::reread_scheduled_events();
		$args   = array( $kind, $attempt );
		$due    = time() + $delay;
		$queued = wp_next_scheduled( self::RETRY_HOOK, $args );
		if ( false !== $queued ) {
			if ( 0 === $delay || $queued >= $due ) {
				return;
			}
			wp_unschedule_event( $queued, self::RETRY_HOOK, $args );
		}
		wp_schedule_single_event( $due, self::RETRY_HOOK, $args );
	}

	/**
	 * Have WordPress read its list of scheduled events again before it is changed.
	 *
	 * The list is one option, read once per request and written back whole. This
	 * request may have spent many seconds sending since, and its old copy would
	 * wipe out what others have queued meanwhile and bring back what has run.
	 *
	 * WordPress keeps the list among the autoloaded options. An external object
	 * cache holds those for every request, so they are read from it again and not
	 * thrown away. Without one, the only copy is this request's, and it has to go.
	 */
	private static function reread_scheduled_events(): void {
		wp_cache_delete( 'cron', 'options' );
		if ( wp_using_ext_object_cache() ) {
			wp_load_alloptions( true );
		} else {
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * WP-Cron callback for RETRY_HOOK: try the notices of one kind again that a push service did not take.
	 *
	 * Only the kind and the try the event is for: a new notice, or a request alert
	 * that is being held back on purpose (queue_inbox_updates()), is not its business.
	 *
	 * @param string     $kind     `message` or `inbox`.
	 * @param int        $attempt  Number of the try: 2 or 3.
	 * @param float|null $deadline Optional Unix timestamp budget deadline; defaults to now + BATCH_BUDGET.
	 */
	public static function run_retry_delivery( string $kind = '', int $attempt = 0, ?float $deadline = null ): void {
		if ( ! in_array( $kind, array( 'message', 'inbox' ), true ) || $attempt < 2 || $attempt > self::MAX_SEND_ATTEMPTS ) {
			return;
		}
		// WP-Cron lists what is due before it runs the first event, and that one may have put this one off.
		if ( (int) wp_next_scheduled( self::RETRY_HOOK, array( $kind, $attempt ) ) > time() ) {
			return;
		}
		if ( 'inbox' === $kind ) {
			self::retire_and_forget_inboxes();
		}
		self::deliver_pending_kind( $kind, $deadline, $attempt );
	}

	/**
	 * The hourly job's safety net: send the notices whose retry event is gone, such
	 * as after someone cleared the site's scheduled events.
	 *
	 * @param float $deadline Unix timestamp budget deadline.
	 */
	private static function send_forgotten_retries( float $deadline ): void {
		self::reread_scheduled_events();
		foreach ( array( 'message', 'inbox' ) as $kind ) {
			for ( $attempt = 2; $attempt <= self::MAX_SEND_ATTEMPTS; $attempt++ ) {
				if ( false === wp_next_scheduled( self::RETRY_HOOK, array( $kind, $attempt ) ) ) {
					self::deliver_pending_kind( $kind, $deadline, $attempt );
				}
			}
		}
	}

	/** Whether this request can finish its HTTP response and deliver pending notices on the same PHP-FPM worker. */
	private static function can_send_after_response(): bool {
		return function_exists( 'fastcgi_finish_request' )
			&& ! wp_doing_cron()
			&& ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Hand immediate delivery to one worker: post-response on PHP-FPM (with a deferred WP-Cron safety net),
	 * or immediate WP-Cron elsewhere.
	 *
	 * @param string $kind 'message' or 'inbox'.
	 * @param string $hook Corresponding WP-Cron hook name.
	 */
	private static function dispatch_immediate( string $kind, string $hook ): void {
		if ( self::can_send_after_response() ) {
			self::schedule_delivery( $hook, self::AFTER_RESPONSE_FALLBACK_DELAY );
			self::send_after_response( $kind );
			return;
		}
		self::schedule_delivery( $hook );
		// A site that runs WP-Cron itself picks the event up on its next run; the hourly job sends anything left.
		self::maybe_spawn_cron();
	}

	/**
	 * Arrange to send the waiting notices at the end of this request, once its answer has gone out.
	 *
	 * Many hosts run WP-Cron from their own scheduler, a minute or more apart, so a
	 * notice that waits for it is late. PHP-FPM can finish the answer first and keep
	 * working. Elsewhere, and in WP-Cron and WP-CLI, the queued event does the work.
	 * Only the kind just queued is sent: a message must not bring forward a request
	 * alert that is being held back on purpose (queue_inbox_updates()).
	 *
	 * @param string $kind 'message' or 'inbox'.
	 */
	private static function send_after_response( string $kind ): void {
		if ( ! self::can_send_after_response() ) {
			return;
		}
		if ( array() === self::$sends_after_response ) {
			// After everything else that runs at shutdown, so nothing of the answer is cut off.
			add_action( 'shutdown', array( self::class, 'run_after_response' ), PHP_INT_MAX, 0 );
		}
		self::$sends_after_response[ $kind ] = true;
	}

	/** Shutdown callback: hand the finished answer over, then send the waiting notices. */
	public static function run_after_response(): void {
		$kinds                      = self::$sends_after_response;
		self::$sends_after_response = array();
		if ( array() === $kinds ) {
			return;
		}
		ignore_user_abort( true );
		// False only says that the answer is out already, because another plugin was first. Nobody waits then either.
		fastcgi_finish_request();
		self::$delivery_rescheduled = array();
		$deadline                   = self::now() + self::AFTER_RESPONSE_BUDGET;
		if ( isset( $kinds['message'] ) ) {
			self::deliver_pending_messages( $deadline );
		}
		if ( isset( $kinds['inbox'] ) ) {
			self::run_inbox_delivery( $deadline );
		}
		foreach ( array_keys( array_diff_key( $kinds, self::$delivery_rescheduled ) ) as $kind ) {
			self::drop_fallback_event( $kind );
		}
		if ( array() !== self::$delivery_rescheduled ) {
			self::maybe_spawn_cron();
		}
	}

	/**
	 * Take the WP-Cron event of one kind off the list, once this request has sent all there was.
	 *
	 * A request alert queued before that event ran would otherwise count on it, and go out seconds
	 * later instead of being held back (queue_inbox_updates()).
	 *
	 * An event too many only costs an empty run, but an alert without one waits for the hourly job.
	 * So the event stays while any device waits, and comes back when one turns up just as it goes:
	 * a request marks its devices before it looks for an event (schedule_delivery()), so either it
	 * finds the event gone and queues its own, or its devices are seen here.
	 *
	 * @param string $kind 'message' or 'inbox'.
	 */
	private static function drop_fallback_event( string $kind ): void {
		$table       = Tables::name( 'web_push_subscriptions' );
		$pending_col = 'message' === $kind ? 'message_pending' : 'inbox_pending';
		$hook        = 'message' === $kind ? self::MESSAGE_HOOK : self::INBOX_HOOK;
		if ( self::has_pending_kind( $table, $pending_col, 1 ) ) {
			return;
		}
		self::reread_scheduled_events();
		$queued = wp_next_scheduled( $hook );
		if ( false === $queued ) {
			return;
		}
		wp_unschedule_event( $queued, $hook );
		if ( self::has_pending_kind( $table, $pending_col, 1 ) ) {
			self::reread_scheduled_events();
			if ( false === wp_next_scheduled( $hook ) ) {
				wp_schedule_single_event( $queued, $hook );
			}
		}
	}

	/**
	 * Add to today's delivery counts, which hold no device, person or text. Never throws.
	 *
	 * Two requests that finish together can lose a count: these numbers show
	 * whether delivery works, they are not a record of it.
	 *
	 * @param array<string,int> $counts Any of `sent`, `failed`, `removed` and `lost`.
	 */
	private static function record_stats( array $counts ): void {
		$counts = array_filter( $counts );
		if ( array() === $counts ) {
			return;
		}
		try {
			$stats = get_option( self::STATS_OPTION, array() );
			$stats = is_array( $stats ) ? $stats : array();
			$today = Input::today();
			$day   = is_array( $stats[ $today ] ?? null ) ? $stats[ $today ] : array();
			foreach ( $counts as $name => $count ) {
				$day[ $name ] = (int) ( $day[ $name ] ?? 0 ) + $count;
			}
			$stats[ $today ] = $day;
			krsort( $stats );
			update_option( self::STATS_OPTION, array_slice( $stats, 0, self::STATS_DAYS, true ), false );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_stats', 'failed' );
		}
	}

	/**
	 * Delivery counts of the last STATS_DAYS days on which anything was sent.
	 *
	 * @return array{sent:int,failed:int,removed:int,lost:int}
	 */
	public static function delivery_stats(): array {
		$totals = array(
			'sent'    => 0,
			'failed'  => 0,
			'removed' => 0,
			'lost'    => 0,
		);
		$stats  = get_option( self::STATS_OPTION, array() );
		foreach ( is_array( $stats ) ? $stats : array() as $day ) {
			foreach ( array_keys( $totals ) as $name ) {
				$totals[ $name ] += is_array( $day ) ? max( 0, (int) ( $day[ $name ] ?? 0 ) ) : 0;
			}
		}
		return $totals;
	}

	/**
	 * Check whether any live device still waits for one try of one push kind. A list that
	 * cannot be read counts as waiting: the event this queues looks again.
	 *
	 * @param string $table       Trusted `web_push_subscriptions` table name.
	 * @param string $pending_col Allowlisted pending column (`message_pending` or `inbox_pending`).
	 * @param int    $attempt     Number of the try.
	 */
	private static function has_pending_kind( string $table, string $pending_col, int $attempt ): bool {
		global $wpdb;
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column name is a fixed internal allowlisted constant.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.device_id FROM %i s
				 INNER JOIN %i d ON d.id = s.device_id
				 WHERE s.{$pending_col} = %d
				   AND d.revoked_at IS NULL
				   AND d.refresh_expires_at >= %s
				 LIMIT 1",
				$table,
				Tables::name( 'mobile_devices' ),
				$attempt,
				Input::now()
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return Db::has_error() || ( is_array( $rows ) && array() !== $rows );
	}

	/**
	 * Select and claim one micro-batch of pending subscriptions under a short MySQL advisory lock.
	 *
	 * The lock is released immediately after the batched UPDATE so network I/O never holds it.
	 *
	 * @param string $table       Trusted `web_push_subscriptions` table name.
	 * @param string $pending_col Allowlisted pending column (`message_pending` or `inbox_pending`).
	 * @param int    $attempt     Number of the try to take.
	 * @return array{status:string,rows:list<array<string,mixed>>}
	 */
	private static function claim_pending_micro_batch( string $table, string $pending_col, int $attempt ): array {
		return self::with_delivery_lock(
			$pending_col,
			static function () use ( $table, $pending_col, $attempt ): array {
				global $wpdb;
				Db::clear_error();
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column name is a fixed internal allowlisted constant.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT s.*, d.participant_id, d.platform FROM %i s
						 INNER JOIN %i d ON d.id = s.device_id
						 WHERE s.{$pending_col} = %d
						   AND d.revoked_at IS NULL
						   AND d.refresh_expires_at >= %s
						 ORDER BY s.device_id ASC
						 LIMIT %d",
						$table,
						Tables::name( 'mobile_devices' ),
						$attempt,
						Input::now(),
						self::CONCURRENT_BATCH_SIZE
					),
					ARRAY_A
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( Db::has_error() || ! is_array( $rows ) || array() === $rows ) {
					return array(
						'status' => 'done',
						'rows'   => array(),
					);
				}

				$device_ids = array();
				$valid_rows = array();
				foreach ( $rows as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$device_id = is_string( $row['device_id'] ?? null ) ? $row['device_id'] : '';
					if ( '' === $device_id ) {
						continue;
					}
					$device_ids[] = $device_id;
					$valid_rows[] = $row;
				}
				if ( array() === $device_ids ) {
					return array(
						'status' => 'done',
						'rows'   => array(),
					);
				}

				$placeholders = implode( ',', array_fill( 0, count( $device_ids ), '%s' ) );
				$args         = array_merge( array( $table ), $device_ids, array( $attempt ) );
				Db::clear_error();
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Column name is a fixed internal constant and IN list uses validated %s placeholders.
				$claimed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET {$pending_col} = 0 WHERE device_id IN ($placeholders) AND {$pending_col} = %d",
						...$args
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				if ( false === $claimed || Db::has_error() ) {
					// The waiting list cannot be updated; stop instead of sending the same notice again and again.
					return array(
						'status' => 'error',
						'rows'   => array(),
					);
				}

				return array(
					'status' => 'ok',
					'rows'   => $valid_rows,
				);
			}
		);
	}

	/**
	 * Acquire a short MySQL advisory lock around claiming one pending micro-batch.
	 *
	 * @param string   $pending_col Allowlisted pending column (`message_pending` or `inbox_pending`).
	 * @param callable $callback    Claim query executed while the lock is held.
	 * @phpstan-param callable():array{status:string,rows:list<array<string,mixed>>} $callback
	 * @return array{status:string,rows:list<array<string,mixed>>}
	 */
	private static function with_delivery_lock( string $pending_col, callable $callback ): array {
		try {
			$name = Db::advisory_lock_name( 'clm_web_push_', 40, 'deliver-' . $pending_col );
		} catch ( \Throwable ) {
			return array(
				'status' => 'locked',
				'rows'   => array(),
			);
		}
		return Db::with_advisory_lock(
			$name,
			2,
			$callback,
			static fn(): array => array(
				'status' => 'locked',
				'rows'   => array(),
			),
			static function ( string $reason ): void {
				if ( 'database_error' === $reason ) {
					do_action( 'clm_overseer_internal_error', 'web_push_delivery_lock_release', 'database_error' );
				}
			}
		);
	}

	/**
	 * Queue a WP-Cron single event unless one is already queued that is soon enough.
	 *
	 * An event held back by a delay is moved to now for a delivery that cannot
	 * wait. It is unscheduled first: WordPress refuses a second single event
	 * within ten minutes of the same one.
	 *
	 * The event this request read about when it started may have run or been
	 * dropped since (drop_fallback_event()), so the list is read again first.
	 *
	 * @param string $hook  WP-Cron hook name.
	 * @param int    $delay Seconds from now.
	 */
	private static function schedule_delivery( string $hook, int $delay = 0 ): void {
		self::reread_scheduled_events();
		$now    = time();
		$due    = $now + max( 0, $delay );
		$queued = wp_next_scheduled( $hook );
		if ( false !== $queued ) {
			if ( $queued <= $due ) {
				return;
			}
			wp_unschedule_event( $queued, $hook );
		}
		wp_schedule_single_event( $due, $hook );
	}

	/** Trigger WP-Cron immediately when loopback cron is enabled. */
	private static function maybe_spawn_cron(): void {
		if (
			self::$cron_spawned
			|| wp_doing_cron()
			|| ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON )
			|| ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON )
		) {
			return;
		}
		self::$cron_spawned = true;
		spawn_cron();
	}

	/**
	 * Send privacy-minimized assignment reminders for assignments today or tomorrow.
	 *
	 * Runs inside the hourly cron during site daytime (07:00–20:59) and stamps
	 * `last_assignment_reminder_date` per device so a participant gets at most one
	 * reminder push per site day. Only devices of people who have a part
	 * today or tomorrow are read, so a large congregation's other devices never
	 * crowd them out; what does not fit in one pass is sent by the next. An alert
	 * of the web app says which of the two days it is, as the Android app's own does.
	 *
	 * @param float|null $deadline Optional Unix timestamp budget deadline; defaults to now + BATCH_BUDGET.
	 * @return int Count of reminders sent.
	 */
	public static function send_due_assignment_reminders( ?float $deadline = null ): int {
		if ( ! Crypto::is_configured() || ! self::table_exists() ) {
			return 0;
		}
		$effective_deadline = $deadline ?? ( self::now() + self::BATCH_BUDGET );
		if ( self::now() >= $effective_deadline ) {
			return 0;
		}

		$tz   = wp_timezone();
		$now  = new \DateTimeImmutable( 'now', $tz );
		$hour = (int) $now->format( 'G' );
		if ( $hour < 7 || $hour > 20 ) {
			return 0;
		}

		$today    = $now->format( 'Y-m-d' );
		$tomorrow = $now->modify( '+1 day' )->format( 'Y-m-d' );
		$words    = array();
		foreach ( self::upcoming_assigned_participants( $today, $today ) as $participant_id => $unused ) {
			$words[ $participant_id ] = self::REMINDER_TODAY;
		}
		foreach ( self::upcoming_assigned_participants( $tomorrow, $tomorrow, $today ) as $participant_id => $unused ) {
			$words[ $participant_id ] = isset( $words[ $participant_id ] ) ? self::REMINDER_BOTH_DAYS : self::REMINDER_TOMORROW;
		}
		if ( array() === $words ) {
			return 0;
		}

		return self::send_due_reminders( 'assignment', array_map( 'strval', array_keys( $words ) ), $today, $effective_deadline, $words );
	}

	/**
	 * Send privacy-minimized monthly field service report reminders on configured milestone days.
	 *
	 * Runs inside the hourly cron during site daytime (07:00–20:59) at or after the
	 * configured local delivery hour on configured milestone days of the month. Stamps
	 * `last_report_reminder_key` (`YYYY-MM:DD`) per device so each subscribed device receives
	 * at most one generic reminder push per due period and milestone day.
	 *
	 * @param float|null $deadline Optional Unix timestamp budget deadline; defaults to now + BATCH_BUDGET.
	 * @return int Count of reminders sent.
	 */
	public static function send_due_report_reminders( ?float $deadline = null ): int {
		if ( ! Crypto::is_configured() || ! self::table_exists() ) {
			return 0;
		}
		$effective_deadline = $deadline ?? ( self::now() + self::BATCH_BUDGET );
		if ( self::now() >= $effective_deadline ) {
			return 0;
		}

		$config = Domain\Settings::report_reminder_config();
		if ( ! $config['enabled'] || array() === $config['days'] ) {
			return 0;
		}

		$now  = current_datetime();
		$hour = (int) $now->format( 'G' );
		if ( $hour < 7 || $hour > 20 || $hour < $config['hour'] ) {
			return 0;
		}
		$day = (int) $now->format( 'j' );
		if ( ! in_array( $day, $config['days'], true ) ) {
			return 0;
		}

		$due_period    = Domain\Self_Reports::latest_due_period();
		$due_month     = $due_period['month'];
		$due_year      = $due_period['year'];
		$today         = $now->format( 'Y-m-d' );
		$milestone_key = sprintf( '%04d-%02d:%02d', $due_year, $due_month, $day );
		$recipients    = self::unsubmitted_report_recipients( $due_month, $due_year, $today );
		if ( array() === $recipients ) {
			return 0;
		}

		return self::send_due_reminders( 'report_reminder', $recipients, $milestone_key, $effective_deadline );
	}

	/**
	 * Deliver due scheduled reminders for a set of participants within a deadline budget.
	 *
	 * @param string $kind               Reminder kind: `assignment` or `report_reminder`.
	 * @param array  $participant_list   Participant identifiers eligible for the reminder.
	 * @param string $stamp_value        Date (`YYYY-MM-DD`) or milestone key (`YYYY-MM:DD`) to compare and stamp.
	 * @param float  $effective_deadline Unix timestamp budget deadline.
	 * @param array  $words              What the web app's alert says, by participant; without it the generic text.
	 * @phpstan-param list<string> $participant_list
	 * @phpstan-param array<string,array{title:string,body:string}> $words
	 * @return int Count of reminders sent.
	 */
	private static function send_due_reminders( string $kind, array $participant_list, string $stamp_value, float $effective_deadline, array $words = array() ): int {
		global $wpdb;
		$config_map = array(
			'assignment'      => array(
				'opt_in_col'   => 'notify_assignments',
				'stamp_col'    => 'last_assignment_reminder_date',
				'operator'     => '<',
				'payload_kind' => 'assignment',
			),
			'report_reminder' => array(
				'opt_in_col'   => 'notify_reports',
				'stamp_col'    => 'last_report_reminder_key',
				'operator'     => '<>',
				'payload_kind' => 'report_reminder',
			),
		);
		if ( ! isset( $config_map[ $kind ] ) || array() === $participant_list ) {
			return 0;
		}

		try {
			$vapid = self::load_or_create_vapid_keys();
		} catch ( \Throwable ) {
			return 0;
		}

		$opt_in_col         = $config_map[ $kind ]['opt_in_col'];
		$stamp_col          = $config_map[ $kind ]['stamp_col'];
		$operator           = $config_map[ $kind ]['operator'];
		$payload_kind       = $config_map[ $kind ]['payload_kind'];
		$utc_now            = Input::now();
		$sent               = 0;
		$table              = Tables::name( 'web_push_subscriptions' );
		$vapid_header_cache = array();
		$stats              = array(
			'sent'    => 0,
			'failed'  => 0,
			'removed' => 0,
		);
		try {
			foreach ( array_chunk( $participant_list, 200 ) as $participant_ids ) {
				$placeholders = implode( ',', array_fill( 0, count( $participant_ids ), '%s' ) );
				$cursor       = '';
				do {
					if ( self::now() >= $effective_deadline ) {
						return $sent;
					}
					$args = array_merge(
						array( $table, Tables::name( 'mobile_devices' ), $stamp_value, $utc_now ),
						$participant_ids,
						array( $cursor, self::BATCH_SIZE )
					);
					Db::clear_error();
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Column names and operator come from a fixed internal allowlist and IN list uses validated %s placeholders.
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT s.*, d.participant_id, d.platform FROM %i s
							 INNER JOIN %i d ON d.id = s.device_id
							 WHERE s.{$opt_in_col} = 1
							   AND (s.{$stamp_col} IS NULL OR s.{$stamp_col} {$operator} %s)
							   AND d.revoked_at IS NULL
							   AND d.refresh_expires_at >= %s
							   AND d.participant_id IN ($placeholders)
							   AND s.device_id > %s
							 ORDER BY s.device_id ASC
							 LIMIT %d",
							...$args
						),
						ARRAY_A
					);
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
					if ( Db::has_error() || ! is_array( $rows ) ) {
						return $sent;
					}
					$fetched = count( $rows );
					foreach ( array_chunk( $rows, self::CONCURRENT_BATCH_SIZE ) as $chunk ) {
						if ( self::now() >= $effective_deadline ) {
							return $sent;
						}
						$last_row = end( $chunk );
						if ( is_array( $last_row ) ) {
							$cursor = (string) ( $last_row['device_id'] ?? '' );
						}
						$unsent_ids = array();
						$sent_ids   = self::send_batch( $chunk, $payload_kind, $vapid, $vapid_header_cache, $unsent_ids, null, $stats, $words );
						if ( array() !== $sent_ids ) {
							$sent += count( $sent_ids );
							// Only the reminder stamp changes: `updated_at` stays the time the person last changed the subscription.
							self::stamp_reminders_batch( $table, $stamp_col, $stamp_value, $sent_ids );
						}
					}
				} while ( self::BATCH_SIZE === $fetched && '' !== $cursor );
			}
		} finally {
			self::record_stats( $stats );
		}

		return $sent;
	}

	/** Delete push subscriptions belonging to missing, revoked, or expired mobile devices. */
	public static function purge_orphaned(): void {
		global $wpdb;
		if ( ! self::table_exists() || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return;
		}
		$now = Input::now();
		$wpdb->query(
			$wpdb->prepare(
				'DELETE s FROM %i s
				 LEFT JOIN %i d ON d.id = s.device_id
				 WHERE d.id IS NULL OR d.revoked_at IS NOT NULL OR d.refresh_expires_at < %s',
				Tables::name( 'web_push_subscriptions' ),
				Tables::name( 'mobile_devices' ),
				$now
			)
		);
	}

	/**
	 * Validate untrusted subscription JSON submitted by a paired web client.
	 *
	 * @param array<string,mixed> $input Untrusted payload.
	 * @return array{
	 *   endpoint:string,
	 *   p256dh:string,
	 *   p256dh_b64url:string,
	 *   auth:string,
	 *   auth_b64url:string,
	 *   notifyMessages:bool,
	 *   notifyAssignments:bool,
	 *   notifyInbox:bool,
	 *   notifyReports:bool|null
	 * }
	 * @throws Domain_Error On invalid URL, host, keys, or preference flags.
	 */
	public static function validate_subscription_input( array $input ): array {
		$endpoint = is_string( $input['endpoint'] ?? null ) ? trim( $input['endpoint'] ) : '';
		if ( '' === $endpoint || strlen( $endpoint ) > self::MAX_ENDPOINT ) {
			throw new Domain_Error( 'Push subscription endpoint is invalid.', 400, 'invalid_push_endpoint' );
		}
		$parts = wp_parse_url( $endpoint );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			throw new Domain_Error( 'Push subscription endpoint is invalid.', 400, 'invalid_push_endpoint' );
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'https' !== $scheme || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			throw new Domain_Error( 'Push subscription endpoint must use clean HTTPS.', 400, 'invalid_push_endpoint' );
		}
		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			throw new Domain_Error( 'Push subscription endpoint port is not permitted.', 400, 'invalid_push_endpoint' );
		}
		$host = strtolower( trim( (string) $parts['host'], '.' ) );
		if ( '' === $host || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			throw new Domain_Error( 'Push subscription host is not permitted.', 400, 'invalid_push_endpoint' );
		}

		$allowed_suffixes = apply_filters( 'clm_web_push_allowed_endpoint_hosts', self::ALLOWED_HOST_SUFFIXES );
		if ( ! is_array( $allowed_suffixes ) ) {
			$allowed_suffixes = self::ALLOWED_HOST_SUFFIXES;
		}
		$host_allowed = false;
		foreach ( $allowed_suffixes as $suffix ) {
			if ( ! is_string( $suffix ) ) {
				continue;
			}
			$clean_suffix = strtolower( trim( $suffix, ". \t\n\r\0\x0B" ) );
			if ( '' === $clean_suffix ) {
				continue;
			}
			if ( $host === $clean_suffix || str_ends_with( $host, '.' . $clean_suffix ) ) {
				$host_allowed = true;
				break;
			}
		}
		if ( ! $host_allowed ) {
			throw new Domain_Error( 'Push subscription service host is not recognized.', 400, 'untrusted_push_endpoint' );
		}

		$keys = $input['keys'] ?? null;
		if ( ! is_array( $keys ) ) {
			throw new Domain_Error( 'Push subscription keys are required.', 400, 'invalid_push_keys' );
		}
		Input::assert_exact_keys( $keys, array( 'p256dh', 'auth' ), 'push keys' );
		$p256dh_b64url = is_string( $keys['p256dh'] ?? null ) ? trim( $keys['p256dh'] ) : '';
		$auth_b64url   = is_string( $keys['auth'] ?? null ) ? trim( $keys['auth'] ) : '';
		try {
			$p256dh = self::base64url_decode_strict( $p256dh_b64url );
			$auth   = self::base64url_decode_strict( $auth_b64url );
		} catch ( \InvalidArgumentException $error ) {
			throw new Domain_Error( 'Push subscription keys are invalid.', 400, 'invalid_push_keys' );
		}
		if ( 65 !== strlen( $p256dh ) || "\x04" !== $p256dh[0] || 16 !== strlen( $auth ) ) {
			throw new Domain_Error( 'Push subscription keys have invalid lengths.', 400, 'invalid_push_keys' );
		}
		// A key of the right length that is not a point on the curve could never be sent to.
		if ( false === openssl_pkey_get_public( self::p256_uncompressed_to_pem( $p256dh ) ) ) {
			throw new Domain_Error( 'Push subscription keys are invalid.', 400, 'invalid_push_keys' );
		}

		$notify_messages = true;
		if ( array_key_exists( 'notifyMessages', $input ) ) {
			if ( ! is_bool( $input['notifyMessages'] ) ) {
				throw new Domain_Error( 'Message notification preference must be true or false.', 400, 'invalid_push_preference' );
			}
			$notify_messages = $input['notifyMessages'];
		}
		$notify_assignments = true;
		if ( array_key_exists( 'notifyAssignments', $input ) ) {
			if ( ! is_bool( $input['notifyAssignments'] ) ) {
				throw new Domain_Error( 'Assignment notification preference must be true or false.', 400, 'invalid_push_preference' );
			}
			$notify_assignments = $input['notifyAssignments'];
		}
		// A client that does not send the inbox choice (a page cached from
		// before the inbox) keeps the choice it made for assignments, as the
		// schema 1.0.69 upgrade did for existing subscriptions.
		$notify_inbox = $notify_assignments;
		if ( array_key_exists( 'notifyInbox', $input ) ) {
			if ( ! is_bool( $input['notifyInbox'] ) ) {
				throw new Domain_Error( 'Inbox notification preference must be true or false.', 400, 'invalid_push_preference' );
			}
			$notify_inbox = $input['notifyInbox'];
		}
		// Null when the client does not send the choice (see save_subscription()).
		$notify_reports = null;
		if ( array_key_exists( 'notifyReports', $input ) ) {
			if ( ! is_bool( $input['notifyReports'] ) ) {
				throw new Domain_Error( 'Report reminder preference must be true or false.', 400, 'invalid_push_preference' );
			}
			$notify_reports = $input['notifyReports'];
		}

		return array(
			'endpoint'          => $endpoint,
			'p256dh'            => $p256dh,
			'p256dh_b64url'     => self::base64url_encode( $p256dh ),
			'auth'              => $auth,
			'auth_b64url'       => self::base64url_encode( $auth ),
			'notifyMessages'    => $notify_messages,
			'notifyAssignments' => $notify_assignments,
			'notifyInbox'       => $notify_inbox,
			'notifyReports'     => $notify_reports,
		);
	}

	/**
	 * Encrypt a Web Push payload using RFC 8291 (`aes128gcm` content encoding).
	 *
	 * @param string $plaintext     JSON payload.
	 * @param string $ua_public     65-byte uncompressed P-256 subscriber public key.
	 * @param string $auth_secret   16-byte subscriber auth secret.
	 * @param int    $size          Bytes the plaintext is padded to.
	 * @return string Complete RFC 8291 `aes128gcm` binary request body.
	 * @throws \InvalidArgumentException When subscriber key or auth secret length is invalid.
	 * @throws \RuntimeException When key encoding, ECDH derivation, HKDF, or AES-GCM fails.
	 */
	public static function encrypt_payload( string $plaintext, string $ua_public, string $auth_secret, int $size = self::PADDED_PAYLOAD_BYTES ): string {
		if ( 65 !== strlen( $ua_public ) || "\x04" !== $ua_public[0] ) {
			throw new \InvalidArgumentException( 'Subscriber P-256 public key must be 65 uncompressed bytes.' );
		}
		if ( 16 !== strlen( $auth_secret ) ) {
			throw new \InvalidArgumentException( 'Subscriber auth secret must be 16 bytes.' );
		}

		$peer_pem = self::p256_uncompressed_to_pem( $ua_public );
		$peer_key = openssl_pkey_get_public( $peer_pem );
		if ( false === $peer_key ) {
			throw new \RuntimeException( 'Subscriber P-256 public key could not be loaded.' );
		}

		$as_key = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);
		if ( false === $as_key ) {
			throw new \RuntimeException( 'Ephemeral P-256 key generation failed.' );
		}

		$as_public     = self::extract_uncompressed_p256_public( $as_key );
		$shared_secret = openssl_pkey_derive( $peer_key, $as_key, 32 );
		if ( ! is_string( $shared_secret ) || '' === $shared_secret || strlen( $shared_secret ) > 32 ) {
			throw new \RuntimeException( 'Web Push ECDH shared secret derivation failed.' );
		}
		$shared_secret = str_pad( $shared_secret, 32, "\x00", STR_PAD_LEFT );

		$salt  = random_bytes( 16 );
		$ikm   = hash_hkdf( 'sha256', $shared_secret, 32, "WebPush: info\x00" . $ua_public . $as_public, $auth_secret );
		$cek   = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt );
		$nonce = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt );

		$tag = '';
		// The text, the last record's delimiter, then zeros: without them the size alone would tell the kinds of notice apart.
		$ciphertext = openssl_encrypt(
			str_pad( $plaintext . "\x02", $size, "\x00" ),
			'aes-128-gcm',
			$cek,
			OPENSSL_RAW_DATA,
			$nonce,
			$tag,
			'',
			16
		);
		if ( ! is_string( $ciphertext ) || 16 !== strlen( $tag ) ) {
			throw new \RuntimeException( 'Web Push AES-128-GCM encryption failed.' );
		}

		// Record size 4096 (uint32 BE) + keyid length 65 (0x41) + ephemeral uncompressed P-256 point.
		return $salt . pack( 'N', 4096 ) . "\x41" . $as_public . $ciphertext . $tag;
	}

	/**
	 * Build an RFC 8292 VAPID Authorization header (`vapid t=<jwt>, k=<pub>`).
	 *
	 * @param string      $endpoint      Push endpoint URL (`aud` origin is extracted from it).
	 * @param string      $public_b64url Base64url uncompressed P-256 VAPID public key.
	 * @param string      $private_pem   VAPID ES256 private key PEM.
	 * @param string|null $subject       Optional VAPID `sub` URI; defaults to home_url('/').
	 * @param int|null    $now           Optional Unix timestamp for tests.
	 * @throws \RuntimeException When VAPID key loading or JWT signing fails.
	 */
	public static function build_vapid_header(
		string $endpoint,
		string $public_b64url,
		string $private_pem,
		?string $subject = null,
		?int $now = null
	): string {
		$aud  = self::endpoint_origin( $endpoint );
		$pkey = openssl_pkey_get_private( $private_pem );
		if ( false === $pkey ) {
			throw new \RuntimeException( 'VAPID private key could not be loaded.' );
		}
		return self::build_vapid_header_with_key( $aud, $public_b64url, $pkey, $subject, $now );
	}

	/**
	 * Extract the lowercase `scheme://host` VAPID audience origin from a push endpoint URL.
	 *
	 * @param string $endpoint Push endpoint URL.
	 * @throws \InvalidArgumentException When the push endpoint is invalid.
	 */
	private static function endpoint_origin( string $endpoint ): string {
		$parts = wp_parse_url( $endpoint );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			throw new \InvalidArgumentException( 'Invalid push endpoint for VAPID.' );
		}
		return strtolower( (string) $parts['scheme'] ) . '://' . strtolower( (string) $parts['host'] );
	}

	/**
	 * Sign an RFC 8292 VAPID Authorization header using an already-parsed OpenSSL private key.
	 *
	 * @param string                $aud           Push origin (`scheme://host`).
	 * @param string                $public_b64url Base64url uncompressed P-256 VAPID public key.
	 * @param \OpenSSLAsymmetricKey $private_key   Parsed VAPID ES256 private key.
	 * @param string|null           $subject       Optional VAPID `sub` URI; defaults to home_url('/').
	 * @param int|null              $now           Optional Unix timestamp for tests.
	 * @throws \RuntimeException When JWT signing fails.
	 */
	private static function build_vapid_header_with_key(
		string $aud,
		string $public_b64url,
		\OpenSSLAsymmetricKey $private_key,
		?string $subject = null,
		?int $now = null
	): string {
		$sub = $subject;
		if ( null === $sub || '' === $sub ) {
			$sub = home_url( '/' );
		}
		$iat = $now ?? time();

		$header_b64    = self::base64url_encode(
			(string) wp_json_encode(
				array(
					'typ' => 'JWT',
					'alg' => 'ES256',
				),
				JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
			)
		);
		$claims_b64    = self::base64url_encode(
			(string) wp_json_encode(
				array(
					'aud' => $aud,
					'exp' => $iat + 43200,
					'sub' => $sub,
				),
				JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
			)
		);
		$signing_input = $header_b64 . '.' . $claims_b64;

		$der_sig = '';
		if ( ! openssl_sign( $signing_input, $der_sig, $private_key, OPENSSL_ALGO_SHA256 ) || ! is_string( $der_sig ) ) {
			throw new \RuntimeException( 'VAPID JWT signing failed.' );
		}
		$raw_sig = self::der_to_raw_ecdsa_p256( $der_sig );

		return 'vapid t=' . $signing_input . '.' . self::base64url_encode( $raw_sig ) . ', k=' . $public_b64url;
	}

	/**
	 * Return a memoized VAPID Authorization header for one push origin within a single delivery pass.
	 *
	 * @param string                                                                           $endpoint     Push endpoint URL.
	 * @param array{public_b64url:string,private_pem:string,private_key:\OpenSSLAsymmetricKey} $vapid        Unlocked VAPID keypair.
	 * @param array<string,string>                                                             $header_cache Per-pass cache keyed by `scheme://host`.
	 * @throws \InvalidArgumentException When the push endpoint is invalid.
	 * @throws \RuntimeException When JWT signing fails.
	 */
	private static function vapid_header_for_endpoint( string $endpoint, array $vapid, array &$header_cache ): string {
		$aud = self::endpoint_origin( $endpoint );
		if ( ! isset( $header_cache[ $aud ] ) ) {
			$header_cache[ $aud ] = self::build_vapid_header_with_key(
				$aud,
				$vapid['public_b64url'],
				$vapid['private_key']
			);
		}
		return $header_cache[ $aud ];
	}

	/**
	 * Build the generic wake-up JSON payload for one push notification type.
	 *
	 * The Android app gets only this, always; the web app when there is nothing
	 * more to say (see payloads_with_words()).
	 *
	 * @param string $type 'message'|'assignment'|'inbox'|'report_reminder'|'test'.
	 */
	public static function generic_payload_json( string $type ): string {
		$normalized = in_array( $type, array( 'message', 'assignment', 'inbox', 'report_reminder', 'test' ), true ) ? $type : 'test';
		$payload    = wp_json_encode(
			array(
				'type' => $normalized,
				'tag'  => 'clm-' . $normalized,
				'url'  => '/clm/app/',
			),
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
		return is_string( $payload ) ? $payload : '{"type":"test","tag":"clm-test","url":"/clm/app/"}';
	}

	/**
	 * What each device of one pass is sent, by device.
	 *
	 * The Android app gets the wake-up only: it reads what is new itself, from
	 * this site. An iPhone cannot do that before it shows an alert, so the web
	 * app gets the words inside the encrypted notice. The push service sees
	 * neither them nor, as every notice has one size, that there are any.
	 *
	 * @param array  $rows  Subscription rows with their device's participant and platform.
	 * @param string $type  Kind of notice.
	 * @param array  $words The words by participant, when the caller has them.
	 * @phpstan-param list<array<string,mixed>> $rows
	 * @phpstan-param array<string,array{title:string,body:string}> $words
	 * @return array<string,string> JSON payload by device; one that is missing gets the generic one.
	 */
	private static function payloads_with_words( array $rows, string $type, array $words = array() ): array {
		if ( 'message' !== $type && 'inbox' !== $type && array() === $words ) {
			return array();
		}
		$people = array();
		foreach ( $rows as $row ) {
			$participant_id = (string) ( $row['participant_id'] ?? '' );
			if ( self::is_web_app( $row ) && '' !== $participant_id ) {
				$people[ (string) ( $row['device_id'] ?? '' ) ] = $participant_id;
			}
		}
		if ( array() === $people ) {
			return array();
		}
		$ids = array_values( array_unique( $people ) );
		if ( 'message' === $type ) {
			$words = Domain\Announcements::alert_words( $ids );
		} elseif ( 'inbox' === $type ) {
			foreach ( $ids as $participant_id ) {
				$words[ $participant_id ] = Notifications::alert_for_participant( $participant_id );
			}
		}
		$payloads = array();
		foreach ( $people as $device_id => $participant_id ) {
			$payload = isset( $words[ $participant_id ] ) ? wp_json_encode(
				(array) json_decode( self::generic_payload_json( $type ), true ) + $words[ $participant_id ],
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			) : false;
			if ( is_string( $payload ) && strlen( $payload ) < self::PADDED_WEB_PAYLOAD_BYTES ) {
				$payloads[ $device_id ] = $payload;
			}
		}
		return $payloads;
	}

	/**
	 * Whether a subscription belongs to the web app rather than the Android app.
	 *
	 * @param array<string,mixed> $row Subscription row with its device's platform.
	 */
	private static function is_web_app( array $row ): bool {
		return 'web' === ( $row['platform'] ?? '' );
	}

	/**
	 * Decrypt one stored subscription row and send a push notification.
	 *
	 * A subscription the push service says is gone (`404`/`410`) is deleted at once,
	 * at Google too (see gone_needs_confirming()): this sends the test a person is
	 * watching, who is told and can turn notifications on again with one tap.
	 * One the push service refuses (`400`/`401`/`403`, for example made for another
	 * server key) or that this site can no longer read is deleted after
	 * MAX_FAILED_ATTEMPTS refusals in a row, so the device's card stops saying
	 * notifications are on. A timeout or a push-service outage never counts.
	 *
	 * @param array<string,mixed> $row     Subscription row from `web_push_subscriptions`.
	 * @param string              $type    'message'|'assignment'|'inbox'|'test'.
	 * @param int                 $timeout Seconds to wait for the push service.
	 * @return string 'sent'|'gone'|'failed'
	 */
	public static function send_to_subscription_row( array $row, string $type, int $timeout = self::BATCH_TIMEOUT ): string {
		$device_id = is_string( $row['device_id'] ?? null ) ? $row['device_id'] : '';
		$cipher    = is_string( $row['subscription_ciphertext'] ?? null ) ? $row['subscription_ciphertext'] : '';
		if ( '' === $device_id || '' === $cipher ) {
			return 'failed';
		}

		// The site's own key comes first: when it cannot be read the fault is the site's, not this subscription's.
		try {
			$vapid = self::load_or_create_vapid_keys();
		} catch ( \Throwable ) {
			return 'failed';
		}

		$header_cache = array();
		$prepared     = self::prepare_subscription_request( $row, self::generic_payload_json( $type ), $vapid, $header_cache );
		if ( 'refused' === $prepared['status'] ) {
			// The saved subscription cannot be read or is not one a notice could be sent to.
			return self::record_refusal( $row );
		}
		if ( 'ready' !== $prepared['status'] ) {
			return 'failed';
		}

		$response = wp_safe_remote_post(
			$prepared['endpoint'],
			array(
				'timeout'     => max( 1, $timeout ),
				'redirection' => 0,
				'blocking'    => true,
				'headers'     => $prepared['headers'],
				'body'        => $prepared['body'],
			)
		);

		$status_code    = is_wp_error( $response ) ? null : (int) wp_remote_retrieve_response_code( $response );
		$classification = self::classify_http_status( $status_code );
		if ( 'sent' === $classification ) {
			if ( (int) ( $row['failed_attempts'] ?? 0 ) > 0 ) {
				self::set_failed_attempts( $device_id, 0 );
			}
			return 'sent';
		}
		if ( 'gone' === $classification ) {
			self::delete_subscription( $device_id, false );
			return 'gone';
		}
		if ( 'refused' === $classification ) {
			return self::record_refusal( $row );
		}
		return 'failed';
	}

	/**
	 * Decrypt, SSRF-validate, encrypt payload, and sign VAPID headers for one subscription row.
	 *
	 * @param array<string,mixed>                                                              $row          Subscription row from `web_push_subscriptions`.
	 * @param string                                                                           $plaintext    Prebuilt JSON payload.
	 * @param array{public_b64url:string,private_pem:string,private_key:\OpenSSLAsymmetricKey} $vapid        Unlocked VAPID keypair.
	 * @param array<string,string>                                                             $header_cache Per-pass VAPID header cache keyed by origin.
	 * @return array{status:'ready',device_id:string,row:array<string,mixed>,endpoint:string,headers:array<string,string>,body:string}|array{status:'refused'|'failed'}
	 */
	private static function prepare_subscription_request(
		array $row,
		string $plaintext,
		array $vapid,
		array &$header_cache
	): array {
		$device_id = is_string( $row['device_id'] ?? null ) ? $row['device_id'] : '';
		$cipher    = is_string( $row['subscription_ciphertext'] ?? null ) ? $row['subscription_ciphertext'] : '';
		if ( '' === $device_id || '' === $cipher ) {
			return array( 'status' => 'failed' );
		}

		$validated = null;
		try {
			$plain = Crypto::decrypt( $cipher, self::PURPOSE_SUB, $device_id );
			$data  = json_decode( $plain, true, 8, JSON_THROW_ON_ERROR );
			if ( is_array( $data ) && is_string( $data['endpoint'] ?? null ) && is_string( $data['p256dh'] ?? null ) && is_string( $data['auth'] ?? null ) ) {
				$validated = self::validate_subscription_input(
					array(
						'endpoint' => $data['endpoint'],
						'keys'     => array(
							'p256dh' => $data['p256dh'],
							'auth'   => $data['auth'],
						),
					)
				);
			}
		} catch ( \Throwable ) {
			$validated = null;
		}
		if ( null === $validated ) {
			return array( 'status' => 'refused' );
		}

		if ( function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $validated['endpoint'] ) ) {
			return array( 'status' => 'failed' );
		}

		try {
			$body     = self::encrypt_payload(
				$plaintext,
				$validated['p256dh'],
				$validated['auth'],
				self::is_web_app( $row ) ? self::PADDED_WEB_PAYLOAD_BYTES : self::PADDED_PAYLOAD_BYTES
			);
			$auth_hdr = self::vapid_header_for_endpoint(
				$validated['endpoint'],
				$vapid,
				$header_cache
			);
		} catch ( \Throwable ) {
			return array( 'status' => 'failed' );
		}

		return array(
			'status'    => 'ready',
			'device_id' => $device_id,
			'row'       => $row,
			'endpoint'  => $validated['endpoint'],
			'headers'   => array(
				'Authorization'    => $auth_hdr,
				'Content-Encoding' => 'aes128gcm',
				'Content-Type'     => 'application/octet-stream',
				'TTL'              => (string) self::DEFAULT_TTL,
				// Every notice shows something to the person. A sleeping phone gets a `normal` one only when it next wakes.
				'Urgency'          => 'high',
			),
			'body'      => $body,
		);
	}

	/**
	 * Whether one "gone" answer from this push service is not yet proof that the subscription is.
	 *
	 * Google answers 410 now and then for an address it accepts again a moment later
	 * (seen on a new Android registration, 2026-12-20). Its addresses are removed
	 * like refused ones, after MAX_FAILED_ATTEMPTS in a row, and the notice is tried again.
	 * A message or inbox notice counts its own tries, minutes apart, so several
	 * notices in one bad moment are not taken for several answers.
	 *
	 * @param string $endpoint Push endpoint URL.
	 */
	private static function gone_needs_confirming( string $endpoint ): bool {
		return 'https://fcm.googleapis.com' === self::endpoint_origin( $endpoint );
	}

	/**
	 * Classify an HTTP status code from a push service into a normalized delivery outcome.
	 *
	 * @param int|null $status_code HTTP status code, or null on transport/timeout failure.
	 * @return string 'sent'|'gone'|'refused'|'failed'
	 */
	private static function classify_http_status( ?int $status_code ): string {
		if ( null === $status_code ) {
			return 'failed';
		}
		if ( 200 <= $status_code && $status_code < 300 ) {
			return 'sent';
		}
		if ( 404 === $status_code || 410 === $status_code ) {
			return 'gone';
		}
		if ( in_array( $status_code, array( 400, 401, 403 ), true ) ) {
			return 'refused';
		}
		return 'failed';
	}

	/**
	 * Whether a chunk may be sent with WpOrg\Requests\Requests::request_multiple() instead of the WordPress HTTP API.
	 *
	 * That call does not pass through WP_Http, so it knows nothing of the site's proxy, of
	 * WP_HTTP_BLOCK_EXTERNAL or of a `pre_http_request` filter. On a site that uses any of those the
	 * requests go through wp_safe_remote_post() one at a time instead, exactly as before.
	 */
	private static function can_dispatch_concurrently(): bool {
		if ( ! class_exists( '\WpOrg\Requests\Requests' ) || ! function_exists( 'curl_multi_init' ) ) {
			return false;
		}
		if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL ) {
			return false;
		}
		if ( false !== has_filter( 'pre_http_request' ) ) {
			return false;
		}
		$proxy_enabled = class_exists( '\WP_HTTP_Proxy' )
			? ( new \WP_HTTP_Proxy() )->is_enabled()
			: ( defined( 'WP_PROXY_HOST' ) && defined( 'WP_PROXY_PORT' ) );
		return ! $proxy_enabled;
	}

	/**
	 * Options for request_multiple() that match what WP_Http sends: the WordPress CA bundle with full TLS checks.
	 *
	 * @param int $timeout Seconds to wait per request.
	 * @return array<string,mixed>
	 */
	private static function concurrent_request_options( int $timeout ): array {
		$ca_bundle = defined( 'WPINC' ) ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : '';
		return array(
			'timeout'          => $timeout,
			'connect_timeout'  => $timeout,
			'follow_redirects' => false,
			'verify'           => '' !== $ca_bundle && is_readable( $ca_bundle ) ? $ca_bundle : true,
			'verifyname'       => true,
		);
	}

	/**
	 * Send prepared requests one at a time through the WordPress HTTP API.
	 *
	 * @param array<string,array{endpoint:string,headers:array<string,string>,body:string}> $prepared_requests Prepared requests keyed by device_id.
	 * @param int                                                                           $timeout           Seconds to wait per request.
	 * @return array<string,int|null> HTTP status code per device_id, or null on transport failure.
	 */
	private static function dispatch_sequentially( array $prepared_requests, int $timeout ): array {
		$statuses = array();
		foreach ( $prepared_requests as $key => $request ) {
			$response         = wp_safe_remote_post(
				$request['endpoint'],
				array(
					'timeout'     => $timeout,
					'redirection' => 0,
					'blocking'    => true,
					'headers'     => $request['headers'],
					'body'        => $request['body'],
				)
			);
			$statuses[ $key ] = is_wp_error( $response ) ? null : (int) wp_remote_retrieve_response_code( $response );
		}
		return $statuses;
	}

	/**
	 * Dispatch a chunk of prepared push requests concurrently when supported, or fall back to wp_safe_remote_post().
	 *
	 * Every endpoint must already have passed validate_subscription_input() and wp_http_validate_url().
	 * A chunk is never sent twice: once request_multiple() may have started sending, a failure marks
	 * the whole chunk as failed instead of sending it again.
	 *
	 * @param array<string,array{endpoint:string,headers:array<string,string>,body:string}> $prepared_requests Prepared requests keyed by device_id.
	 * @param int                                                                           $timeout           Seconds to wait per request.
	 * @return array<string,int|null> HTTP status code per device_id, or null on transport failure.
	 */
	private static function dispatch_batch( array $prepared_requests, int $timeout = self::BATCH_TIMEOUT ): array {
		if ( array() === $prepared_requests ) {
			return array();
		}

		$effective_timeout = max( 1, $timeout );
		if ( ! self::can_dispatch_concurrently() ) {
			return self::dispatch_sequentially( $prepared_requests, $effective_timeout );
		}

		$default_useragent = 'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' );
		$requests          = array();
		foreach ( $prepared_requests as $key => $request ) {
			// A site that turned TLS verification off for WordPress keeps the WordPress path: this class never turns it off itself.
			if ( true !== (bool) apply_filters( 'https_ssl_verify', true, $request['endpoint'] ) ) {
				return self::dispatch_sequentially( $prepared_requests, $effective_timeout );
			}
			$useragent        = apply_filters( 'http_headers_useragent', $default_useragent, $request['endpoint'] );
			$requests[ $key ] = array(
				'url'     => $request['endpoint'],
				'headers' => $request['headers'],
				'data'    => $request['body'],
				'type'    => 'POST',
				'options' => array(
					'useragent' => is_string( $useragent ) && '' !== $useragent ? $useragent : $default_useragent,
				),
			);
		}

		try {
			$responses = \WpOrg\Requests\Requests::request_multiple( $requests, self::concurrent_request_options( $effective_timeout ) );
		} catch ( \WpOrg\Requests\Exception\InvalidArgument ) {
			// Requests refused the arguments before it opened any connection, so nothing was sent yet.
			return self::dispatch_sequentially( $prepared_requests, $effective_timeout );
		} catch ( \Throwable ) {
			// Some of the chunk may already be on its way. Sending it again could notify a device twice.
			do_action( 'clm_overseer_internal_error', 'web_push_concurrent_dispatch', 'failed' );
			return array_fill_keys( array_keys( $prepared_requests ), null );
		}

		$statuses = array();
		foreach ( array_keys( $prepared_requests ) as $key ) {
			$response = $responses[ $key ] ?? null;
			if (
				is_object( $response )
				&& ! ( $response instanceof \Throwable )
				&& property_exists( $response, 'status_code' )
				&& is_numeric( $response->status_code )
			) {
				$statuses[ $key ] = (int) $response->status_code;
			} else {
				// A request that failed on its own comes back as an exception object in place of a response.
				$statuses[ $key ] = null;
			}
		}
		return $statuses;
	}

	/**
	 * Prepare, dispatch, and apply batched cleanup writes for one chunk of subscription rows.
	 *
	 * @param list<array<string,mixed>>                                                        $rows         Subscription rows (at most CONCURRENT_BATCH_SIZE).
	 * @param string                                                                           $push_type    'message'|'assignment'|'inbox'.
	 * @param array{public_b64url:string,private_pem:string,private_key:\OpenSSLAsymmetricKey} $vapid        Unlocked VAPID keypair.
	 * @param array<string,string>                                                             $header_cache Per-pass VAPID header cache keyed by origin.
	 * @param array                                                                            $unsent_ids   Receives the devices whose push service did not answer or is down: worth another try.
	 * @param int|null                                                                         $attempt      Number of this try, for a notice that is tried again; null for a reminder.
	 * @param array<string,int>                                                                $stats        Accumulates `sent`, `failed`, and `removed` counts across the caller's pass.
	 * @param array                                                                            $words        What the web app's alert of a reminder says, by participant.
	 * @phpstan-param list<string> $unsent_ids
	 * @phpstan-param array<string,array{title:string,body:string}> $words
	 * @return list<string> Device IDs whose push notifications were accepted (2xx).
	 */
	private static function send_batch(
		array $rows,
		string $push_type,
		array $vapid,
		array &$header_cache,
		array &$unsent_ids = array(),
		?int $attempt = null,
		array &$stats = array(),
		array $words = array()
	): array {
		$plaintext          = self::generic_payload_json( $push_type );
		$payloads           = self::payloads_with_words( $rows, $push_type, $words );
		$prepared_by_device = array();
		$rows_by_device     = array();
		$delete_ids         = array();
		$refusal_updates    = array();
		$reset_attempts_ids = array();
		$sent_ids           = array();

		foreach ( $rows as $row ) {
			$prepared = self::prepare_subscription_request( $row, $payloads[ (string) ( $row['device_id'] ?? '' ) ] ?? $plaintext, $vapid, $header_cache );
			if ( 'ready' === $prepared['status'] ) {
				$device_id                        = $prepared['device_id'];
				$prepared_by_device[ $device_id ] = array(
					'endpoint' => $prepared['endpoint'],
					'headers'  => $prepared['headers'],
					'body'     => $prepared['body'],
				);
				$rows_by_device[ $device_id ]     = $row;
				continue;
			}
			if ( 'refused' === $prepared['status'] ) {
				$device_id = is_string( $row['device_id'] ?? null ) ? $row['device_id'] : '';
				if ( '' === $device_id ) {
					continue;
				}
				$attempts = max( 0, (int) ( $row['failed_attempts'] ?? 0 ) ) + 1;
				if ( $attempts >= self::MAX_FAILED_ATTEMPTS ) {
					$delete_ids[] = $device_id;
				} else {
					$refusal_updates[ $attempts ][] = $device_id;
				}
				continue;
			}
			// The address did not resolve or the notice could not be encrypted just now.
			if ( is_string( $row['device_id'] ?? null ) && '' !== $row['device_id'] ) {
				$unsent_ids[] = $row['device_id'];
			}
		}

		if ( array() !== $prepared_by_device ) {
			$statuses = self::dispatch_batch( $prepared_by_device, self::BATCH_TIMEOUT );
			foreach ( $rows_by_device as $device_id => $row ) {
				$classification = self::classify_http_status( $statuses[ $device_id ] ?? null );
				if ( 'sent' === $classification ) {
					$sent_ids[] = $device_id;
					if ( (int) ( $row['failed_attempts'] ?? 0 ) > 0 ) {
						$reset_attempts_ids[] = $device_id;
					}
					continue;
				}
				$unconfirmed_gone = 'gone' === $classification && self::gone_needs_confirming( $prepared_by_device[ $device_id ]['endpoint'] );
				if ( 'gone' === $classification && ! $unconfirmed_gone ) {
					$delete_ids[] = $device_id;
					continue;
				}
				if ( 'refused' === $classification || $unconfirmed_gone ) {
					$before   = max( 0, (int) ( $row['failed_attempts'] ?? 0 ) );
					$attempts = $unconfirmed_gone && null !== $attempt ? max( $before, $attempt ) : $before + 1;
					if ( $attempts >= self::MAX_FAILED_ATTEMPTS ) {
						$delete_ids[] = $device_id;
					} else {
						$refusal_updates[ $attempts ][] = $device_id;
						if ( $unconfirmed_gone ) {
							$unsent_ids[] = $device_id;
						}
					}
					continue;
				}
				$unsent_ids[] = $device_id;
			}
		}
		$stats['sent']    = ( $stats['sent'] ?? 0 ) + count( $sent_ids );
		$stats['failed']  = ( $stats['failed'] ?? 0 ) + ( count( $rows ) - count( $sent_ids ) );
		$stats['removed'] = ( $stats['removed'] ?? 0 ) + count( array_unique( $delete_ids ) );

		if ( array() !== $delete_ids ) {
			self::delete_subscriptions_batch( array_values( array_unique( $delete_ids ) ) );
		}
		if ( array() !== $reset_attempts_ids ) {
			self::set_failed_attempts_batch( array_values( array_unique( $reset_attempts_ids ) ), 0 );
		}
		foreach ( $refusal_updates as $attempts => $ids ) {
			self::set_failed_attempts_batch( array_values( array_unique( $ids ) ), (int) $attempts );
		}

		return $sent_ids;
	}

	/**
	 * Delete a batch of gone or repeatedly refused subscriptions in one query.
	 *
	 * @param array $device_ids Device identifiers to delete.
	 * @phpstan-param list<string> $device_ids
	 */
	private static function delete_subscriptions_batch( array $device_ids ): void {
		global $wpdb;
		if ( array() === $device_ids || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return;
		}
		try {
			$placeholders = implode( ',', array_fill( 0, count( $device_ids ), '%s' ) );
			$args         = array_merge( array( Tables::name( 'web_push_subscriptions' ) ), $device_ids );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated %s placeholders.
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM %i WHERE device_id IN ($placeholders)",
					...$args
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_refusal_record', 'failed' );
		}
	}

	/**
	 * Update `failed_attempts` for a batch of subscriptions in one query.
	 *
	 * @param array $device_ids Device identifiers to update.
	 * @param int   $attempts   New refusal count (0 after acceptance).
	 * @phpstan-param list<string> $device_ids
	 */
	private static function set_failed_attempts_batch( array $device_ids, int $attempts ): void {
		global $wpdb;
		if ( array() === $device_ids || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return;
		}
		try {
			$placeholders = implode( ',', array_fill( 0, count( $device_ids ), '%s' ) );
			$args         = array_merge( array( Tables::name( 'web_push_subscriptions' ), $attempts ), $device_ids );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated %s placeholders.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET failed_attempts = %d WHERE device_id IN ($placeholders)",
					...$args
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_refusal_record', 'failed' );
		}
	}

	/**
	 * Stamp a reminder tracking column for all accepted devices in one chunk.
	 *
	 * @param string $table       Trusted `web_push_subscriptions` table name.
	 * @param string $stamp_col   Allowlisted stamp column (`last_assignment_reminder_date` or `last_report_reminder_key`).
	 * @param string $stamp_value Date (`YYYY-MM-DD`) or milestone key (`YYYY-MM:DD`) to record.
	 * @param array  $device_ids  Device identifiers whose reminders were accepted.
	 * @phpstan-param list<string> $device_ids
	 */
	private static function stamp_reminders_batch( string $table, string $stamp_col, string $stamp_value, array $device_ids ): void {
		global $wpdb;
		$allowed_columns = array(
			'last_assignment_reminder_date' => 'last_assignment_reminder_date',
			'last_report_reminder_key'      => 'last_report_reminder_key',
		);
		if ( ! isset( $allowed_columns[ $stamp_col ] ) || array() === $device_ids || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return;
		}
		$column       = $allowed_columns[ $stamp_col ];
		$placeholders = implode( ',', array_fill( 0, count( $device_ids ), '%s' ) );
		$args         = array_merge( array( $table, $stamp_value ), $device_ids );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Stamp column is validated against an internal allowlist and IN list uses validated %s placeholders.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET {$column} = %s WHERE device_id IN ($placeholders)",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * Count one refusal of a subscription and delete it once it has been refused too often.
	 *
	 * @param array<string,mixed> $row Subscription row from `web_push_subscriptions`.
	 * @return string 'gone' when the subscription was deleted, otherwise 'failed'.
	 */
	private static function record_refusal( array $row ): string {
		$device_id = (string) ( $row['device_id'] ?? '' );
		$attempts  = max( 0, (int) ( $row['failed_attempts'] ?? 0 ) ) + 1;
		try {
			if ( $attempts >= self::MAX_FAILED_ATTEMPTS ) {
				self::delete_subscription( $device_id, false );
				return 'gone';
			}
			self::set_failed_attempts( $device_id, $attempts );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_refusal_record', 'failed' );
		}
		return 'failed';
	}

	/**
	 * Store how many times in a row a subscription was refused.
	 *
	 * @param string $device_id Device that owns the subscription.
	 * @param int    $attempts  New count; 0 after a notice was accepted.
	 */
	private static function set_failed_attempts( string $device_id, int $attempts ): void {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'update' ) ) {
			return;
		}
		$wpdb->update(
			Tables::name( 'web_push_subscriptions' ),
			array( 'failed_attempts' => $attempts ),
			array( 'device_id' => $device_id ),
			array( '%d' ),
			array( '%s' )
		);
	}

	/**
	 * Load or create the site's persistent P-256 VAPID keypair (private key encrypted at rest).
	 *
	 * The pair is created once. Every subscription a browser makes is tied to it, so
	 * a saved pair that cannot be read is never replaced: that would silently strand
	 * every device already subscribed.
	 *
	 * @return array{public_b64url:string,private_pem:string,private_key:\OpenSSLAsymmetricKey}
	 * @throws Domain_Error When site encryption keys are unconfigured, or the saved pair cannot be read or stored.
	 */
	private static function load_or_create_vapid_keys(): array {
		if ( ! Crypto::is_configured() ) {
			throw new Domain_Error( 'Encryption is not configured for Web Push on this site.', 503, 'web_push_unavailable' );
		}

		$stored = get_option( self::VAPID_OPTION, null );
		if ( null !== $stored ) {
			return self::unlock_vapid_keys( $stored );
		}

		return self::with_vapid_lock(
			static function (): array {
				global $wpdb;
				// Another request may have created the pair while this one waited, and a failed read looks
				// like "not there" to get_option: ask the database itself before creating anything.
				Db::clear_error();
				$saved = $wpdb->get_var(
					$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::VAPID_OPTION )
				);
				if ( Db::has_error() ) {
					throw new Domain_Error( 'Stored Web Push VAPID keys could not be read.', 503, 'web_push_unavailable' );
				}
				if ( null !== $saved ) {
					return self::unlock_vapid_keys( maybe_unserialize( $saved ) );
				}

				$ec = openssl_pkey_new(
					array(
						'curve_name'       => 'prime256v1',
						'private_key_type' => OPENSSL_KEYTYPE_EC,
					)
				);
				if ( false === $ec ) {
					throw new \RuntimeException( 'VAPID P-256 key generation failed.' );
				}
				$private_pem = '';
				if ( ! openssl_pkey_export( $ec, $private_pem ) || ! is_string( $private_pem ) ) {
					throw new \RuntimeException( 'VAPID private key export failed.' );
				}
				$public_b64url = self::base64url_encode( self::extract_uncompressed_p256_public( $ec ) );
				$encrypted_pem = Crypto::encrypt( $private_pem, self::PURPOSE_VAPID, 'site' );

				$added = add_option(
					self::VAPID_OPTION,
					array(
						'public_key'  => $public_b64url,
						'private_key' => $encrypted_pem,
					),
					'',
					false
				);
				if ( ! $added ) {
					// A key that was not saved must not reach a browser: the next request would hand out another.
					throw new Domain_Error( 'Web Push VAPID keys could not be stored.', 503, 'web_push_unavailable' );
				}

				self::$vapid_cache = array(
					'cache_key'     => $public_b64url . "\0" . $encrypted_pem,
					'public_b64url' => $public_b64url,
					'private_pem'   => $private_pem,
					'private_key'   => $ec,
				);

				return array(
					'public_b64url' => $public_b64url,
					'private_pem'   => $private_pem,
					'private_key'   => $ec,
				);
			}
		);
	}

	/**
	 * Decrypt and check a saved VAPID pair, reusing the request-scoped cache when ciphertext matches.
	 *
	 * @param mixed $stored Saved option value.
	 * @return array{public_b64url:string,private_pem:string,private_key:\OpenSSLAsymmetricKey}
	 * @throws Domain_Error When the saved pair is damaged or cannot be decrypted.
	 */
	private static function unlock_vapid_keys( mixed $stored ): array {
		$cache_key = null;
		if ( is_array( $stored ) && is_string( $stored['public_key'] ?? null ) && is_string( $stored['private_key'] ?? null ) ) {
			$cache_key = $stored['public_key'] . "\0" . $stored['private_key'];
			if ( null !== self::$vapid_cache && self::$vapid_cache['cache_key'] === $cache_key ) {
				return array(
					'public_b64url' => self::$vapid_cache['public_b64url'],
					'private_pem'   => self::$vapid_cache['private_pem'],
					'private_key'   => self::$vapid_cache['private_key'],
				);
			}
		}

		$public_key  = null;
		$private_pem = null;
		$private_key = null;
		try {
			if ( is_array( $stored ) && is_string( $stored['public_key'] ?? null ) && is_string( $stored['private_key'] ?? null ) ) {
				$pem        = Crypto::decrypt( $stored['private_key'], self::PURPOSE_VAPID, 'site' );
				$public_raw = self::base64url_decode_strict( $stored['public_key'] );
				$pkey       = openssl_pkey_get_private( $pem );
				if ( 65 === strlen( $public_raw ) && "\x04" === $public_raw[0] && false !== $pkey ) {
					$public_key  = $stored['public_key'];
					$private_pem = $pem;
					$private_key = $pkey;
				}
			}
		} catch ( \Throwable ) {
			$private_pem = null;
			$private_key = null;
		}
		if ( null === $public_key || null === $private_pem || null === $private_key || null === $cache_key ) {
			throw new Domain_Error( 'Stored Web Push VAPID keys could not be unlocked.', 503, 'web_push_unavailable' );
		}

		self::$vapid_cache = array(
			'cache_key'     => $cache_key,
			'public_b64url' => $public_key,
			'private_pem'   => $private_pem,
			'private_key'   => $private_key,
		);

		return array(
			'public_b64url' => $public_key,
			'private_pem'   => $private_pem,
			'private_key'   => $private_key,
		);
	}

	/**
	 * Run the one-time creation of the VAPID pair while no other request can do the same.
	 *
	 * @param callable $callback Work done while the lock is held.
	 * @phpstan-param callable():array{public_b64url:string,private_pem:string,private_key:\OpenSSLAsymmetricKey} $callback
	 * @return array{public_b64url:string,private_pem:string,private_key:\OpenSSLAsymmetricKey}
	 * @throws Domain_Error When the lock cannot be taken.
	 */
	private static function with_vapid_lock( callable $callback ): array {
		try {
			$name = Db::advisory_lock_name( 'clm_web_push_', 40, 'vapid-keys' );
		} catch ( \Throwable ) {
			throw new Domain_Error( 'Web Push notifications are busy being set up. Try again in a moment.', 503, 'web_push_unavailable' );
		}
		return Db::with_advisory_lock(
			$name,
			5,
			$callback,
			static function (): never {
				throw new Domain_Error( 'Web Push notifications are busy being set up. Try again in a moment.', 503, 'web_push_unavailable' );
			},
			static function ( string $reason ): void {
				if ( 'database_error' === $reason ) {
					do_action( 'clm_overseer_internal_error', 'web_push_vapid_lock_release', 'database_error' );
				}
			}
		);
	}

	/**
	 * Collect all participant IDs holding at least one active assignment today or tomorrow.
	 * Nobody is reminded of one that waits to be published (Domain\Schedule_Drafts).
	 *
	 * @param string      $today    Site YYYY-MM-DD date; to ask for one day only, both are that day.
	 * @param string      $tomorrow Site YYYY-MM-DD date.
	 * @param string|null $as_of    The day on which people belong to their group, when that is not $today.
	 * @return array<string,true>
	 */
	private static function upcoming_assigned_participants( string $today, string $tomorrow, ?string $as_of = null ): array {
		global $wpdb;
		$assigned     = array();
		$anchor_month = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $today, 0, 7 ) . '-01', new \DateTimeZone( 'UTC' ) );
		$week_rows    = array();
		if ( false !== $anchor_month ) {
			$prev_month = $anchor_month->modify( '-1 month' );
			$next_month = $anchor_month->modify( '+1 month' );
			$week_rows  = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, week_date, month, year FROM %i WHERE (year = %d AND month = %d) OR (year = %d AND month = %d) OR (year = %d AND month = %d) ORDER BY year, month, week_date LIMIT 64',
					Tables::name( 'meeting_weeks' ),
					(int) $prev_month->format( 'Y' ),
					(int) $prev_month->format( 'n' ),
					(int) $anchor_month->format( 'Y' ),
					(int) $anchor_month->format( 'n' ),
					(int) $next_month->format( 'Y' ),
					(int) $next_month->format( 'n' )
				),
				ARRAY_A
			);
		}
		if ( is_array( $week_rows ) && array() !== $week_rows ) {
			$nominal_dates = array();
			foreach ( $week_rows as $week ) {
				if ( ! is_array( $week ) ) {
					continue;
				}
				$dates = Domain\Support_Digests::resolved_dates( $week );
				if ( null === $dates || $dates['start'] > $tomorrow || $dates['end'] < $today ) {
					continue;
				}
				$nominal_dates[ (string) $week['id'] ] = $dates;
			}
			$due_week_ids  = array();
			$weekend_weeks = array();
			if ( array() !== $nominal_dates ) {
				$states = Domain\Support_Digests::operational_week_states( $nominal_dates );
				foreach ( $states as $wid => $calendar ) {
					// Nobody is reminded of a meeting an event cancels.
					$wid_str = (string) $wid;
					$mid     = empty( $calendar['midweekCancelled'] ) ? (string) ( $calendar['meeting'] ?? '' ) : '';
					$wkd     = empty( $calendar['weekendCancelled'] ) ? (string) ( $calendar['weekend'] ?? '' ) : '';
					if ( $mid === $today || $mid === $tomorrow ) {
						$due_week_ids[] = $wid_str;
					}
					if ( $wkd === $today || $wkd === $tomorrow ) {
						$weekend_weeks[] = $wid_str;
					}
				}
			}
			if ( array() !== $due_week_ids ) {
				$placeholders = implode( ',', array_fill( 0, count( $due_week_ids ), '%s' ) );
				$args         = array_merge( array( Tables::name( 'assignments' ), Tables::name( 'meeting_parts' ) ), $due_week_ids );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated %s placeholders.
				$part_rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT a.participant_id FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id WHERE p.meeting_week_id IN ($placeholders) AND a.is_draft = 0", ...$args ), ARRAY_A );
				if ( is_array( $part_rows ) ) {
					foreach ( $part_rows as $r ) {
						$pid = (string) ( $r['participant_id'] ?? '' );
						if ( '' !== $pid ) {
							$assigned[ $pid ] = true;
						}
					}
				}
			}
			// A support role set to one meeting only counts on that meeting's day, as on the Overview.
			$support_scopes = array();
			foreach ( $due_week_ids as $wid ) {
				$support_scopes[ $wid ][] = 'midweek';
			}
			foreach ( $weekend_weeks as $wid ) {
				$support_scopes[ $wid ][] = 'weekend';
			}
			if ( array() !== $support_scopes ) {
				$support_weeks = array_map( 'strval', array_keys( $support_scopes ) );
				$placeholders  = implode( ',', array_fill( 0, count( $support_weeks ), '%s' ) );
				$args          = array_merge( array( Tables::name( 'support_assignments' ) ), $support_weeks );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated %s placeholders.
				$sup_rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT meeting_week_id, role, participant_id FROM %i WHERE meeting_week_id IN ($placeholders) AND is_draft = 0", ...$args ), ARRAY_A );
				if ( is_array( $sup_rows ) ) {
					foreach ( $sup_rows as $r ) {
						$pid = (string) ( $r['participant_id'] ?? '' );
						if ( '' === $pid ) {
							continue;
						}
						foreach ( $support_scopes[ (string) ( $r['meeting_week_id'] ?? '' ) ] ?? array() as $scope ) {
							if ( Domain\Support_Roles::applies_to( (string) ( $r['role'] ?? '' ), $scope ) ) {
								$assigned[ $pid ] = true;
								break;
							}
						}
					}
				}
			}
		}

		$service_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT participant_id FROM %i WHERE assignment_date IN (%s, %s) AND participant_id IS NOT NULL AND participant_id <> '' AND is_draft = 0",
				Tables::name( 'service_schedule_assignments' ),
				$today,
				$tomorrow
			),
			ARRAY_A
		);
		if ( is_array( $service_rows ) ) {
			foreach ( $service_rows as $r ) {
				$pid = (string) ( $r['participant_id'] ?? '' );
				if ( '' !== $pid ) {
					$assigned[ $pid ] = true;
				}
			}
		}

		// A talk doesn't take place when an event cancels its weekend meeting. In a
		// circuit visit the overseer speaks: the speaker and his host have no part.
		foreach ( Domain\Watchtower_Conductors::on_schedule( array( $today, $tomorrow ), array_map( 'strval', array_keys( Domain\Weekend_Meetings::visits( array( $today, $tomorrow ) ) ) ) ) as $conductor ) {
			if ( null !== $conductor['participantId'] ) {
				$assigned[ $conductor['participantId'] ] = true;
			}
		}

		$talk_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, date, draft_roles, speaker_participant_id, chairman_participant_id, watchtower_reader_participant_id,
				        opening_prayer_participant_id, closing_prayer_participant_id
				 FROM %i
				 WHERE date IN (%s, %s) AND status <> 'cancelled'",
				Tables::name( 'public_talks' ),
				$today,
				$tomorrow
			),
			ARRAY_A
		);
		if ( is_array( $talk_rows ) ) {
			$not_held = Domain\Weekend_Meetings::talks_not_held( $talk_rows );
			foreach ( $talk_rows as $r ) {
				$parts = $not_held[ (string) $r['id'] ] ?? null;
				if ( Domain\Weekend_Meetings::WHOLE_MEETING === $parts ) {
					continue;
				}
				$waiting = explode( ',', (string) ( $r['draft_roles'] ?? '' ) );
				foreach ( array_diff( array( 'speaker', 'chairman', 'watchtower_reader', 'opening_prayer', 'closing_prayer' ), $waiting ) as $role ) {
					$pid = (string) ( $r[ $role . '_participant_id' ] ?? '' );
					if ( '' !== $pid && ( 'speaker' !== $role || null === $parts ) ) {
						$assigned[ $pid ] = true;
					}
				}
			}
		}

		$host_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT h.participant_id, t.id, t.date
				 FROM %i h
				 INNER JOIN %i t ON t.id = h.talk_id
				 WHERE t.date IN (%s, %s) AND t.status <> 'cancelled' AND t.is_local = 0
				   AND FIND_IN_SET('hospitality_host', t.draft_roles) = 0",
				Tables::name( 'public_talk_hosts' ),
				Tables::name( 'public_talks' ),
				$today,
				$tomorrow
			),
			ARRAY_A
		);
		if ( is_array( $host_rows ) ) {
			$not_held = Domain\Weekend_Meetings::talks_not_held( $host_rows );
			foreach ( $host_rows as $r ) {
				$pid = (string) ( $r['participant_id'] ?? '' );
				if ( '' !== $pid && ! isset( $not_held[ (string) $r['id'] ] ) ) {
					$assigned[ $pid ] = true;
				}
			}
		}

		$hall_duty_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT p.id AS participant_id
				 FROM %i hd
				 INNER JOIN %i p ON p.group_id = hd.group_id
				 WHERE hd.week_start IN (%s, %s)
				   AND hd.group_id IS NOT NULL
				   AND p.active = 1
				   AND (p.leave_date IS NULL OR p.leave_date >= %s)',
				Tables::name( 'hall_duties' ),
				Tables::name( 'participants' ),
				$today,
				$tomorrow,
				$as_of ?? $today
			),
			ARRAY_A
		);
		if ( is_array( $hall_duty_rows ) ) {
			foreach ( $hall_duty_rows as $r ) {
				$pid = (string) ( $r['participant_id'] ?? '' );
				if ( '' !== $pid ) {
					$assigned[ $pid ] = true;
				}
			}
		}

		// Public witnessing shifts they booked (since plugin 0.1.308).
		try {
			foreach ( Domain\Public_Witnessing::people_booked_between( $today, $tomorrow ) as $pid ) {
				$assigned[ $pid ] = true;
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'web_push_reminders', 'public_witnessing_unreadable' );
		}

		return $assigned;
	}

	/**
	 * Find active publishers with no saved report for a due month, plus their authorized report delegates.
	 *
	 * @param int    $month Calendar month (1–12).
	 * @param int    $year  Calendar year.
	 * @param string $today Current site-local date (`Y-m-d`).
	 * @return list<string> Unique participant identifiers that should receive a report reminder.
	 */
	private static function unsubmitted_report_recipients( int $month, int $year, string $today ): array {
		global $wpdb;
		$month_start = sprintf( '%04d-%02d-01', $year, $month );
		$month_end   = ( new \DateTimeImmutable( $month_start, new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-t' );
		Db::clear_error();
		$unsubmitted = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT p.id
				 FROM %i p
				 LEFT JOIN %i r ON r.participant_id = p.id AND r.month = %d AND r.year = %d
				 WHERE p.active = 1
				   AND r.id IS NULL
				   AND (p.join_date IS NULL OR p.join_date <= %s)
				   AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY p.id ASC
				 LIMIT 5000',
				Tables::name( 'participants' ),
				Tables::name( 'field_service_reports' ),
				$month,
				$year,
				$month_end,
				$today
			)
		);
		if ( Db::has_error() || ! is_array( $unsubmitted ) || array() === $unsubmitted ) {
			return array();
		}
		$subject_ids = array();
		$recipients  = array();
		foreach ( $unsubmitted as $raw_id ) {
			$pid = (string) $raw_id;
			if ( '' !== $pid ) {
				$subject_ids[]      = $pid;
				$recipients[ $pid ] = true;
			}
		}
		if ( array() === $subject_ids ) {
			return array();
		}

		$participants_table = Tables::name( 'participants' );
		$delegates_table    = Tables::name( 'report_delegates' );
		$family_table       = Tables::name( 'emergency_family_members' );
		foreach ( array_chunk( $subject_ids, 200 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$direct_args  = array_merge( array( $delegates_table, $participants_table, $today ), $chunk );
			Db::clear_error();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN list of validated %s placeholders.
			$direct_delegates = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT d.delegate_participant_id
					 FROM %i d
					 INNER JOIN %i dp ON dp.id = d.delegate_participant_id
					 WHERE d.revoked_at IS NULL
					   AND dp.active = 1
					   AND (dp.leave_date IS NULL OR dp.leave_date >= %s)
					   AND d.subject_participant_id IN ($placeholders)",
					...$direct_args
				)
			);
			if ( ! Db::has_error() && is_array( $direct_delegates ) ) {
				foreach ( $direct_delegates as $raw_id ) {
					$did = (string) $raw_id;
					if ( '' !== $did ) {
						$recipients[ $did ] = true;
					}
				}
			}

			$family_args = array_merge( array( $family_table, $family_table, $participants_table, $today ), $chunk );
			Db::clear_error();
			$family_delegates = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT me.participant_id
					 FROM %i me
					 INNER JOIN %i other ON other.family_id = me.family_id AND other.participant_id <> me.participant_id
					 INNER JOIN %i dp ON dp.id = me.participant_id
					 WHERE me.can_report_for_family = 1
					   AND dp.active = 1
					   AND (dp.leave_date IS NULL OR dp.leave_date >= %s)
					   AND other.participant_id IN ($placeholders)",
					...$family_args
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( ! Db::has_error() && is_array( $family_delegates ) ) {
				foreach ( $family_delegates as $raw_id ) {
					$did = (string) $raw_id;
					if ( '' !== $did ) {
						$recipients[ $did ] = true;
					}
				}
			}
		}

		return array_map( 'strval', array_keys( $recipients ) );
	}

	/** Check whether the web_push_subscriptions table exists yet in the database. */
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
		$table     = Tables::name( 'web_push_subscriptions' );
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
	 * Require the web_push_subscriptions table before mutating subscriptions.
	 *
	 * @throws Domain_Error When the subscriptions table does not exist yet.
	 */
	private static function require_table(): void {
		if ( ! self::table_exists() ) {
			throw new Domain_Error( 'Web Push notifications are not ready until database upgrades finish.', 503, 'web_push_unavailable' );
		}
	}

	/**
	 * Extract the 65-byte uncompressed P-256 point (`0x04 || x || y`) from an OpenSSL EC key resource.
	 *
	 * @param \OpenSSLAsymmetricKey $key OpenSSL EC key.
	 * @throws \RuntimeException When EC public coordinates are missing or invalid.
	 */
	private static function extract_uncompressed_p256_public( \OpenSSLAsymmetricKey $key ): string {
		$details = openssl_pkey_get_details( $key );
		if ( ! is_array( $details ) || ! is_array( $details['ec'] ?? null ) ) {
			throw new \RuntimeException( 'OpenSSL EC public coordinates unavailable.' );
		}
		$x = $details['ec']['x'] ?? null;
		$y = $details['ec']['y'] ?? null;
		if ( ! is_string( $x ) || ! is_string( $y ) || strlen( $x ) > 32 || strlen( $y ) > 32 ) {
			throw new \RuntimeException( 'Invalid P-256 public key coordinates.' );
		}
		return "\x04" . str_pad( $x, 32, "\x00", STR_PAD_LEFT ) . str_pad( $y, 32, "\x00", STR_PAD_LEFT );
	}

	/**
	 * Convert a 65-byte uncompressed P-256 public key into an SPKI PEM string.
	 *
	 * @param string $ua_public 65-byte uncompressed P-256 public key.
	 * @throws \RuntimeException When SPKI encoding fails.
	 */
	private static function p256_uncompressed_to_pem( string $ua_public ): string {
		$prefix = hex2bin( self::P256_SPKI_PREFIX_HEX );
		if ( ! is_string( $prefix ) ) {
			throw new \RuntimeException( 'P-256 SPKI prefix invalid.' );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes standard X.509 SPKI DER public key for OpenSSL, never executable code.
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $prefix . $ua_public ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	/**
	 * Convert an ASN.1 DER ECDSA-P256 signature (`SEQUENCE { INTEGER r, INTEGER s }`) into raw 64-byte IEEE P1363 `r || s`.
	 *
	 * @param string $der ASN.1 DER-encoded ECDSA signature.
	 * @throws \RuntimeException When the DER signature structure is invalid.
	 */
	private static function der_to_raw_ecdsa_p256( string $der ): string {
		$len = strlen( $der );
		if ( $len < 8 || "\x30" !== $der[0] ) {
			throw new \RuntimeException( 'Invalid ECDSA DER signature.' );
		}
		$pos = 2;
		if ( ord( $der[1] ) > 0x80 ) {
			$pos = 2 + ( ord( $der[1] ) & 0x7f );
		}
		if ( $pos + 2 >= $len || "\x02" !== $der[ $pos ] ) {
			throw new \RuntimeException( 'Invalid ECDSA DER r element.' );
		}
		$r_len = ord( $der[ $pos + 1 ] );
		$r_pos = $pos + 2;
		if ( $r_pos + $r_len + 2 > $len ) {
			throw new \RuntimeException( 'Truncated ECDSA DER r element.' );
		}
		$r     = substr( $der, $r_pos, $r_len );
		$s_hdr = $r_pos + $r_len;
		if ( "\x02" !== $der[ $s_hdr ] ) {
			throw new \RuntimeException( 'Invalid ECDSA DER s element.' );
		}
		$s_len = ord( $der[ $s_hdr + 1 ] );
		$s_pos = $s_hdr + 2;
		if ( $s_pos + $s_len > $len ) {
			throw new \RuntimeException( 'Truncated ECDSA DER s element.' );
		}
		$s = substr( $der, $s_pos, $s_len );

		$r = ltrim( $r, "\x00" );
		$s = ltrim( $s, "\x00" );
		if ( strlen( $r ) > 32 || strlen( $s ) > 32 ) {
			throw new \RuntimeException( 'ECDSA P-256 signature component exceeds 32 bytes.' );
		}

		return str_pad( $r, 32, "\x00", STR_PAD_LEFT ) . str_pad( $s, 32, "\x00", STR_PAD_LEFT );
	}

	/**
	 * Encode raw binary bytes as unpadded URL-safe base64.
	 *
	 * @param string $bytes Binary input bytes.
	 */
	public static function base64url_encode( string $bytes ): string {
		return Base64Url::encode( $bytes );
	}

	/**
	 * Decode strict URL-safe base64 (accepting padded or unpadded input).
	 *
	 * @param string $value Base64url string.
	 * @throws \InvalidArgumentException When the string contains invalid base64url characters or padding.
	 */
	public static function base64url_decode_strict( string $value ): string {
		$decoded = Base64Url::decode( $value, true );
		if ( false === $decoded ) {
			throw new \InvalidArgumentException( 'Invalid base64url string.' );
		}
		return $decoded;
	}
}
