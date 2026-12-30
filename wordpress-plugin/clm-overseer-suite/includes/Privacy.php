<?php
/**
 * WordPress personal-data integration and overseer deprovisioning.
 *
 * Congregation participants are not necessarily WordPress users and the
 * legacy participant table has no reliable email identifier. WordPress's
 * email-keyed tools therefore cover only the WordPress overseer account, its
 * group scopes, CLM capabilities, and administrator-device metadata.
 * Congregation subject requests must
 * follow the organization's documented offline identity-verification process;
 * an email match alone does not prove ownership of a family/participant row.
 *
 * @package CLM_Overseer_Suite
 */

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Meeting_Attendance;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\User_Links;

defined( 'ABSPATH' ) || exit;

/** Integrate overseer accounts with WordPress privacy and deletion hooks. */
final class Privacy {
	/** Maximum notification metadata rows returned on one exporter page. */
	private const NOTIFICATION_EXPORT_PAGE_SIZE = 50;

	/** Register privacy and lifecycle hooks. */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
		add_action( 'delete_user', array( self::class, 'on_user_deleted' ), 10, 1 );
		add_action( 'remove_user_from_blog', array( self::class, 'on_user_removed_from_blog' ), 10, 3 );
	}

	/**
	 * Register the plugin's WordPress personal-data exporter.
	 *
	 * @param array<string,array<string,mixed>> $exporters Existing exporters.
	 * @return array<string,array<string,mixed>> Updated exporters.
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['clm-overseer-access'] = array(
			'exporter_friendly_name' => __( 'Congregation Assistant access and group scopes', 'clm-overseer-suite' ),
			'callback'               => array( self::class, 'export_overseer_access' ),
		);
		return $exporters;
	}

	/**
	 * Register the plugin's WordPress personal-data eraser.
	 *
	 * @param array<string,array<string,mixed>> $erasers Existing erasers.
	 * @return array<string,array<string,mixed>> Updated erasers.
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['clm-overseer-access'] = array(
			'eraser_friendly_name' => __( 'Congregation Assistant access and group scopes', 'clm-overseer-suite' ),
			'callback'             => array( self::class, 'erase_overseer_access' ),
		);
		return $erasers;
	}

	/**
	 * Export WordPress-user access metadata, not congregation subject records.
	 *
	 * @param string $email_address WordPress privacy-request email.
	 * @param int    $page          One-based exporter page.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export_overseer_access( string $email_address, int $page = 1 ): array {
		$page = max( 1, $page );
		$user = get_user_by( 'email', sanitize_email( $email_address ) );
		if ( ! $user instanceof \WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$groups = self::groups_for_user( (int) $user->ID );
		$caps   = array_keys(
			array_filter(
				$user->allcaps,
				static fn( $enabled, $capability ) => true === $enabled && str_starts_with( (string) $capability, 'clm_' ),
				ARRAY_FILTER_USE_BOTH
			)
		);
		$roles  = array_values( array_intersect( Capabilities::plugin_roles(), array_map( 'strval', $user->roles ) ) );

		$link           = User_Links::for_user( (int) $user->ID );
		$retention_days = self::notification_retention_days();
		$data           = array(
			array(
				'name'  => __( 'WordPress user ID', 'clm-overseer-suite' ),
				'value' => (string) $user->ID,
			),
			array(
				'name'  => __( 'Display name', 'clm-overseer-suite' ),
				'value' => $user->display_name,
			),
			array(
				'name'  => __( 'Authorized Congregation Assistant groups', 'clm-overseer-suite' ),
				'value' => implode( ', ', wp_list_pluck( $groups, 'label' ) ),
			),
			array(
				'name'  => __( 'Congregation Assistant capabilities', 'clm-overseer-suite' ),
				'value' => implode( ', ', $caps ),
			),
			array(
				'name'  => __( 'Congregation Assistant roles', 'clm-overseer-suite' ),
				'value' => implode( ', ', $roles ),
			),
			array(
				'name'  => __( 'Linked participant account association', 'clm-overseer-suite' ),
				'value' => self::participant_link_export_value( $link ),
			),
			array(
				'name'  => __( 'Participant account link last updated', 'clm-overseer-suite' ),
				'value' => is_array( $link ) ? (string) $link['updatedAt'] : '',
			),
			array(
				'name'  => __( 'Meeting attendance counts entered', 'clm-overseer-suite' ),
				'value' => self::entered_counts_export_value( $link ),
			),
			array(
				'name'  => __( 'Weekly assignment digest recipient', 'clm-overseer-suite' ),
				'value' => self::support_digest_recipient_id() === (int) $user->ID
					? __( 'This WordPress user is the currently selected recipient.', 'clm-overseer-suite' )
					: __( 'This WordPress user is not the currently selected recipient.', 'clm-overseer-suite' ),
			),
			array(
				'name'  => __( 'Weekly assignment delivery metadata retention', 'clm-overseer-suite' ),
				'value' => sprintf(
					/* translators: %d: Number of days notification metadata is retained. */
					__( 'The configured retention period for delivery metadata that references this WordPress user ID is %d days after its last update. Automated cleanup removes eligible rows in bounded batches. The metadata includes delivery state, attempts, timestamps, an internal schedule reference, sections, error codes, and a keyed content fingerprint; it does not retain the email address or message body.', 'clm-overseer-suite' ),
					$retention_days
				),
			),
		);

		$notification_page = self::notification_metadata_for_user( (int) $user->ID, $page );
		$mobile_page       = self::mobile_devices_for_user( (int) $user->ID, $page );
		$export            = array();
		if ( 1 === $page ) {
			$export[] = array(
				'group_id'    => 'clm-overseer-access',
				'group_label' => __( 'Congregation Assistant access', 'clm-overseer-suite' ),
				'item_id'     => 'clm-user-' . $user->ID,
				'data'        => $data,
			);
			self::audit( 'privacy.wordpress_export', 'wp_user', (string) $user->ID, 'success' );
		}
		foreach ( $notification_page['rows'] as $row ) {
			$export[] = array(
				'group_id'    => 'clm-overseer-notifications',
				'group_label' => __( 'Congregation Assistant notification metadata', 'clm-overseer-suite' ),
				'item_id'     => 'clm-notification-' . (int) $row['id'],
				'data'        => self::notification_export_data( $row, $retention_days ),
			);
		}
		foreach ( $mobile_page['rows'] as $row ) {
			$export[] = array(
				'group_id'    => 'clm-overseer-mobile-devices',
				'group_label' => __( 'Congregation Assistant mobile devices', 'clm-overseer-suite' ),
				'item_id'     => 'clm-mobile-device-' . (string) $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Device ID', 'clm-overseer-suite' ),
						'value' => (string) $row['id'],
					),
					array(
						'name'  => __( 'Device label', 'clm-overseer-suite' ),
						'value' => (string) $row['device_name'],
					),
					array(
						'name'  => __( 'Platform', 'clm-overseer-suite' ),
						'value' => (string) $row['platform'],
					),
					array(
						'name'  => __( 'App version', 'clm-overseer-suite' ),
						'value' => (string) $row['app_version'],
					),
					array(
						'name'  => __( 'Mobile permissions', 'clm-overseer-suite' ),
						'value' => (string) $row['scopes'],
					),
					array(
						'name'  => __( 'Public-key fingerprint', 'clm-overseer-suite' ),
						'value' => (string) $row['public_key_fingerprint'],
					),
					array(
						'name'  => __( 'Created', 'clm-overseer-suite' ),
						'value' => (string) $row['created_at'],
					),
					array(
						'name'  => __( 'Last seen', 'clm-overseer-suite' ),
						'value' => (string) ( $row['last_seen_at'] ?? '' ),
					),
					array(
						'name'  => __( 'Refresh expiry', 'clm-overseer-suite' ),
						'value' => Mobile::login_never_expires( $row['refresh_expires_at'] ?? null )
							? __( 'Never', 'clm-overseer-suite' )
							: (string) $row['refresh_expires_at'],
					),
					array(
						'name'  => __( 'Revoked', 'clm-overseer-suite' ),
						'value' => (string) ( $row['revoked_at'] ?? '' ),
					),
				),
			);
		}

		return array(
			'data' => $export,
			'done' => $notification_page['done'] && $mobile_page['done'],
		);
	}

	/**
	 * Revoke overseer access after WordPress's confirmed erasure workflow.
	 *
	 * Congregation records are deliberately retained for the organization's
	 * separately documented and verified subject-request process because an
	 * account email does not prove that the requester represents a record.
	 *
	 * @param string $email_address WordPress privacy-request email.
	 * @param int    $page          One-based eraser page.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public static function erase_overseer_access( string $email_address, int $page = 1 ): array {
		if ( $page > 1 ) {
			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$user = get_user_by( 'email', sanitize_email( $email_address ) );
		if ( ! $user instanceof \WP_User ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		return Access::with_provisioning_lock(
			static function () use ( $user ): array {
				if ( false === Audit::log( 'privacy.wordpress_access_erasure_started', 'wp_user', (string) $user->ID, null, 'success', array() ) ) {
					throw new \RuntimeException( 'The access erasure could not start because the security audit trail is unavailable.' );
				}
				// Before the link goes: afterwards nothing says whose counts they were.
				$counts_released   = self::release_entered_counts( (int) $user->ID );
				$retained_recovery = Access::is_only_effective_access_manager( (int) $user->ID );
				$outcome           = self::revoke_user_access( (int) $user->ID, $retained_recovery );
				$digest_outcome    = self::clear_support_digest_recipient( (int) $user->ID );
				self::audit(
					'privacy.wordpress_access_erased',
					'wp_user',
					(string) $user->ID,
					$outcome['verified'] && $digest_outcome['verified'] ? ( $outcome['changed'] || $digest_outcome['changed'] ? 'success' : 'no_change' ) : 'failure'
				);
				$messages = array();
				if ( $outcome['verified'] ) {
					$messages[] = __( 'Congregation Assistant group scopes, the fixed operational role profile and capabilities, the explicit participant-account link, browser/API sessions, and paired administrator devices were revoked and verified. Security audit events and bounded revoked-device metadata are retained without raw credentials for their approved security periods.', 'clm-overseer-suite' );
				} else {
					$messages[] = __( 'Congregation Assistant sessions were closed and group scopes were revoked where possible, but WordPress role/capability persistence could not be verified. Treat the account as requiring administrator repair and repeat the erasure after storage is healthy.', 'clm-overseer-suite' );
				}
				$messages[] = __( 'Participant, family, report, schedule, public-talk, and territory records are not erased solely from a WordPress account email. Follow the organization’s documented offline identity-verification and subject-request process so relationships, retention duties, and historical records can be reviewed safely.', 'clm-overseer-suite' );
				if ( $counts_released ) {
					$messages[] = __( 'The linked participant is no longer stored as the person who entered meeting attendance counts. The counts themselves are congregation records and were kept.', 'clm-overseer-suite' );
				}
				if ( $retained_recovery ) {
					$messages[] = __( 'Access-management recovery was retained because this is the last account able to provision another Congregation Assistant access manager. Provision and verify a second manager, then repeat erasure.', 'clm-overseer-suite' );
				}
				if ( $digest_outcome['changed'] ) {
					$messages[] = __( 'Weekly assignment email delivery was disabled and this WordPress user was cleared as its recipient.', 'clm-overseer-suite' );
				} elseif ( ! $digest_outcome['verified'] ) {
					$messages[] = __( 'Weekly assignment email recipient settings could not be verified. Keep delivery disabled and repeat the erasure after database storage is healthy.', 'clm-overseer-suite' );
				}
				try {
					$messages[] = sprintf(
						/* translators: %d: Number of days notification metadata is retained. */
						__( 'The approved retention period for weekly assignment delivery metadata that references this WordPress user ID is %d days after its last update. Automated cleanup removes eligible rows in bounded batches. The metadata contains no email address or message body.', 'clm-overseer-suite' ),
						self::notification_retention_days()
					);
				} catch ( \Throwable ) {
					do_action( 'clm_overseer_internal_error', 'privacy_notification_retention_read_failed', (string) $user->ID );
					$messages[] = __( 'The notification metadata retention period could not be verified because database storage is unavailable. No notification metadata was erased; repeat the privacy request after database storage is healthy.', 'clm-overseer-suite' );
				}

				return array(
					'items_removed'  => $outcome['changed'] || $digest_outcome['changed'] || $counts_released,
					'items_retained' => true,
					'messages'       => $messages,
					'done'           => true,
				);
			}
		);
	}

	/**
	 * Remove scopes and capabilities when WordPress deletes an overseer user.
	 *
	 * @param int $user_id Deleted WordPress user ID.
	 */
	public static function on_user_deleted( int $user_id ): void {
		self::deprovision_removed_user( $user_id, 'access.user_deleted' );
	}

	/**
	 * Remove site-local links and access before multisite removes membership.
	 *
	 * WordPress invokes this hook after switching into the site being changed,
	 * so the plugin's site-scoped tables resolve against the correct prefix.
	 *
	 * @param int $user_id  WordPress user ID.
	 * @param int $blog_id  Site being changed.
	 * @param int $reassign Optional post-reassignment user ID.
	 */
	public static function on_user_removed_from_blog( int $user_id, int $blog_id, int $reassign = 0 ): void {
		unset( $reassign );
		if ( 1 > $blog_id || get_current_blog_id() !== $blog_id ) {
			do_action( 'clm_overseer_internal_error', 'privacy_site_removal_context_mismatch', (string) $user_id );
			return;
		}
		self::deprovision_removed_user( $user_id, 'access.user_removed_from_site' );
	}

	/**
	 * Revoke one removed account's site-local access and delivery settings.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $action  Audit action.
	 */
	private static function deprovision_removed_user( int $user_id, string $action ): void {
		Access::with_provisioning_lock(
			static function () use ( $user_id, $action ): void {
				$outcome        = self::revoke_user_access( $user_id );
				$digest_outcome = self::clear_support_digest_recipient( $user_id );
				self::audit( $action, 'wp_user', (string) $user_id, $outcome['verified'] && $digest_outcome['verified'] ? 'success' : 'failure' );
			}
		);
	}

	/**
	 * Minimize the account export to the explicit identity association.
	 *
	 * The participant ID and all participant record fields are deliberately
	 * excluded. Congregation subject records use a separate verified process.
	 *
	 * @param array<string,mixed>|null $link Stored account link.
	 */
	private static function participant_link_export_value( ?array $link ): string {
		if ( null === $link ) {
			return __( 'No participant is linked to this WordPress account.', 'clm-overseer-suite' );
		}
		$name   = '' !== (string) $link['displayName']
			? (string) $link['displayName']
			: __( 'Unavailable participant record', 'clm-overseer-suite' );
		$group  = '' !== (string) $link['groupLabel']
			? (string) $link['groupLabel']
			: __( 'Unavailable group', 'clm-overseer-suite' );
		$status = true === $link['active']
			? __( 'active', 'clm-overseer-suite' )
			: __( 'unavailable', 'clm-overseer-suite' );

		return sprintf(
			/* translators: 1: Linked participant display name. 2: Group label. 3: Link status. */
			__( 'Linked participant: %1$s. Group: %2$s. Status: %3$s. The full participant record is not included in this WordPress account export.', 'clm-overseer-suite' ),
			$name,
			$group,
			$status
		);
	}

	/**
	 * How many attendance counts the linked participant entered, and when.
	 *
	 * @param array<string,mixed>|null $link Stored account link.
	 */
	private static function entered_counts_export_value( ?array $link ): string {
		$entered = null === $link ? null : Meeting_Attendance::counts_entered_by( (string) $link['participantId'] );
		if ( null === $entered || 0 === $entered['count'] ) {
			return __( 'No meeting attendance count is stored as entered by a participant linked to this WordPress account.', 'clm-overseer-suite' );
		}
		return sprintf(
			/* translators: 1: Number of counts. 2: First meeting date. 3: Last meeting date. */
			__( 'The linked participant is stored as the person who entered %1$d attendance counts, on meetings from %2$s to %3$s. The counts are congregation records and are not included.', 'clm-overseer-suite' ),
			$entered['count'],
			(string) $entered['first'],
			(string) $entered['last']
		);
	}

	/**
	 * Forget the linked participant as the one who entered attendance counts.
	 *
	 * @param int $user_id WordPress user ID being erased.
	 * @return bool Whether any count named them.
	 */
	private static function release_entered_counts( int $user_id ): bool {
		$link = User_Links::for_user( $user_id );
		if ( null === $link || 0 === Meeting_Attendance::counts_entered_by( (string) $link['participantId'] )['count'] ) {
			return false;
		}
		Meeting_Attendance::release_counts( (string) $link['participantId'] );
		return true;
	}

	/**
	 * Disable weekly digests and clear their recipient when it is this user.
	 *
	 * Both setting rows and the corresponding user-ID-only audit event commit in
	 * one transaction. A failed audit therefore cannot leave a partial setting
	 * update behind.
	 *
	 * @param int $user_id WordPress user ID being erased or deleted.
	 * @return array{changed:bool,verified:bool} Clearing result.
	 * @throws \RuntimeException Internally when an atomic write cannot be completed; converted to a failed result.
	 */
	private static function clear_support_digest_recipient( int $user_id ): array {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return array(
				'changed'  => false,
				'verified' => false,
			);
		}

		$table               = Installer::table( 'settings' );
		$transaction_started = false;
		try {
			if ( ! self::table_exists( $table ) ) {
				return array(
					'changed'  => false,
					'verified' => true,
				);
			}
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new \RuntimeException( 'Support digest recipient clearing transaction could not start.' );
			}
			$transaction_started = true;

			$current = self::locked_support_digest_settings( $table );
			if ( $user_id !== $current['supportDigestRecipientUserId'] ) {
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					throw new \RuntimeException( 'Support digest recipient check could not commit.' );
				}
				$transaction_started = false;
				return array(
					'changed'  => false,
					'verified' => true,
				);
			}

			$now   = current_time( 'mysql', true );
			$actor = get_current_user_id();
			foreach (
				array(
					'supportDigestEnabled'         => false,
					'supportDigestRecipientUserId' => 0,
				) as $key => $value
			) {
				$encoded = Settings::stored_json( $value );
				$result  = $wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (setting_key,setting_value,is_encrypted,key_id,updated_at,updated_by) VALUES (%s,%s,0,NULL,%s,%d) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),is_encrypted = 0,key_id = NULL,updated_at = VALUES(updated_at),updated_by = VALUES(updated_by)',
						$table,
						$key,
						$encoded,
						$now,
						$actor
					)
				);
				if ( false === $result ) {
					throw new \RuntimeException( 'Support digest recipient setting could not be cleared.' );
				}
			}

			$verified = self::locked_support_digest_settings( $table );
			if ( false !== $verified['supportDigestEnabled'] || 0 !== $verified['supportDigestRecipientUserId'] ) {
				throw new \RuntimeException( 'Support digest recipient setting could not be verified.' );
			}
			if ( false === Audit::log( 'privacy.support_digest_recipient_cleared', 'wp_user', (string) $user_id, null, 'success', array( 'status' => 'disabled' ) ) ) {
				throw new \RuntimeException( 'Support digest recipient clearing could not be audited.' );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException( 'Support digest recipient clearing could not commit.' );
			}
			$transaction_started = false;
			return array(
				'changed'  => true,
				'verified' => true,
			);
		} catch ( \Throwable $error ) {
			if ( $transaction_started ) {
				$wpdb->query( 'ROLLBACK' );
			}
			do_action( 'clm_overseer_internal_error', 'privacy_digest_recipient_clear_failed', (string) $user_id );
			return array(
				'changed'  => false,
				'verified' => false,
			);
		}
	}

	/**
	 * Read and lock the two settings changed by recipient deprovisioning.
	 *
	 * @param string $table Fully qualified settings table name.
	 * @return array{supportDigestEnabled:bool|null,supportDigestRecipientUserId:int|null} Decoded values.
	 * @throws \RuntimeException When the settings cannot be read.
	 */
	private static function locked_support_digest_settings( string $table ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT setting_key,setting_value FROM %i WHERE setting_key IN (%s,%s) FOR UPDATE',
				$table,
				'supportDigestEnabled',
				'supportDigestRecipientUserId'
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Support digest recipient settings could not be read.' );
		}

		$values = array(
			'supportDigestEnabled'         => null,
			'supportDigestRecipientUserId' => null,
		);
		foreach ( $rows as $row ) {
			$key = (string) ( $row['setting_key'] ?? '' );
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			try {
				$value = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 4, JSON_THROW_ON_ERROR );
			} catch ( \Throwable ) {
				continue;
			}
			if ( 'supportDigestEnabled' === $key && is_bool( $value ) ) {
				$values[ $key ] = $value;
			} elseif ( 'supportDigestRecipientUserId' === $key && is_int( $value ) && $value >= 0 ) {
				$values[ $key ] = $value;
			}
		}
		return $values;
	}

	/**
	 * Return the currently configured digest recipient user ID, if readable.
	 *
	 * @throws \RuntimeException When the settings table or value cannot be read.
	 */
	private static function support_digest_recipient_id(): int {
		global $wpdb;
		$table = Installer::table( 'settings' );
		if ( ! self::table_exists( $table ) ) {
			return 0;
		}
		Db::clear_error();
		$encoded = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT setting_value FROM %i WHERE setting_key = %s LIMIT 1',
				$table,
				'supportDigestRecipientUserId'
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Support digest recipient setting could not be read.' );
		}
		if ( ! is_string( $encoded ) ) {
			return 0;
		}
		try {
			$value = json_decode( $encoded, true, 4, JSON_THROW_ON_ERROR );
			return is_int( $value ) && $value > 0 ? $value : 0;
		} catch ( \Throwable ) {
			return 0;
		}
	}

	/**
	 * Return notification retention in days using the same bounds as cleanup.
	 *
	 * @throws \RuntimeException When the settings table or value cannot be read.
	 */
	private static function notification_retention_days(): int {
		global $wpdb;
		$table = Installer::table( 'settings' );
		if ( ! self::table_exists( $table ) ) {
			return 90;
		}
		Db::clear_error();
		$encoded = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT setting_value FROM %i WHERE setting_key = %s LIMIT 1',
				$table,
				'mailMetadataRetentionDays'
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Notification retention setting could not be read.' );
		}
		if ( ! is_string( $encoded ) ) {
			return 90;
		}
		try {
			$value = json_decode( $encoded, true, 4, JSON_THROW_ON_ERROR );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text; the prior throwable is preserved only for diagnostics.
			throw new \RuntimeException( 'Notification retention setting is invalid.', 0, $error );
		}
		if ( ! is_int( $value ) || $value < 90 || $value > 3650 ) {
			throw new \RuntimeException( 'Notification retention setting is invalid.' );
		}
		return $value;
	}

	/**
	 * Return one bounded page of notification metadata linked to a user ID.
	 *
	 * @param int $user_id WordPress recipient user ID.
	 * @param int $page One-based exporter page.
	 * @return array{rows:list<array<string,mixed>>,done:bool} Export page.
	 * @throws \RuntimeException When the notification table or rows cannot be read.
	 */
	private static function notification_metadata_for_user( int $user_id, int $page ): array {
		global $wpdb;
		$table = Installer::table( 'notification_log' );
		if ( ! self::table_exists( $table ) ) {
			return array(
				'rows' => array(),
				'done' => true,
			);
		}
		$limit  = self::NOTIFICATION_EXPORT_PAGE_SIZE + 1;
		$offset = ( max( 1, $page ) - 1 ) * self::NOTIFICATION_EXPORT_PAGE_SIZE;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,notification_kind,object_id,occurrence_date,recipient_user_id,section_keys,state,attempts,sent_at,last_error_code,created_at,updated_at FROM %i WHERE recipient_user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d',
				$table,
				$user_id,
				$limit,
				$offset
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || Db::has_error() ) {
			throw new \RuntimeException( 'Notification delivery metadata could not be read.' );
		}

		$rows = array_values( $rows );
		$done = count( $rows ) <= self::NOTIFICATION_EXPORT_PAGE_SIZE;
		return array(
			'rows' => array_slice( $rows, 0, self::NOTIFICATION_EXPORT_PAGE_SIZE ),
			'done' => $done,
		);
	}

	/**
	 * Format a retained notification log row for WordPress's privacy exporter.
	 *
	 * @param array<string,mixed> $row Notification metadata row.
	 * @param int                 $retention_days Approved retention period.
	 * @return list<array{name:string,value:string}> WordPress exporter fields.
	 */
	private static function notification_export_data( array $row, int $retention_days ): array {
		$sent_at    = sanitize_text_field( (string) ( $row['sent_at'] ?? '' ) );
		$error_code = sanitize_text_field( (string) ( $row['last_error_code'] ?? '' ) );
		return array(
			array(
				'name'  => __( 'Recipient WordPress user ID', 'clm-overseer-suite' ),
				'value' => (string) (int) ( $row['recipient_user_id'] ?? 0 ),
			),
			array(
				'name'  => __( 'Notification kind', 'clm-overseer-suite' ),
				'value' => sanitize_text_field( (string) ( $row['notification_kind'] ?? '' ) ),
			),
			array(
				'name'  => __( 'Internal schedule reference', 'clm-overseer-suite' ),
				'value' => sanitize_text_field( (string) ( $row['object_id'] ?? '' ) ),
			),
			array(
				'name'  => __( 'Assignment occurrence date', 'clm-overseer-suite' ),
				'value' => sanitize_text_field( (string) ( $row['occurrence_date'] ?? '' ) ),
			),
			array(
				'name'  => __( 'Included assignment sections', 'clm-overseer-suite' ),
				'value' => sanitize_text_field( (string) ( $row['section_keys'] ?? '' ) ),
			),
			array(
				'name'  => __( 'Delivery state', 'clm-overseer-suite' ),
				'value' => sanitize_text_field( (string) ( $row['state'] ?? '' ) ),
			),
			array(
				'name'  => __( 'Delivery attempts', 'clm-overseer-suite' ),
				'value' => (string) max( 0, (int) ( $row['attempts'] ?? 0 ) ),
			),
			array(
				'name'  => __( 'Accepted for delivery at', 'clm-overseer-suite' ),
				'value' => '' !== $sent_at ? $sent_at . ' UTC' : __( 'Not accepted for delivery', 'clm-overseer-suite' ),
			),
			array(
				'name'  => __( 'Last delivery error code', 'clm-overseer-suite' ),
				'value' => '' !== $error_code ? $error_code : __( 'None', 'clm-overseer-suite' ),
			),
			array(
				'name'  => __( 'Created at', 'clm-overseer-suite' ),
				'value' => sanitize_text_field( (string) ( $row['created_at'] ?? '' ) ) . ' UTC',
			),
			array(
				'name'  => __( 'Last updated at', 'clm-overseer-suite' ),
				'value' => sanitize_text_field( (string) ( $row['updated_at'] ?? '' ) ) . ' UTC',
			),
			array(
				'name'  => __( 'Eligible for retention cleanup at', 'clm-overseer-suite' ),
				'value' => self::notification_retained_until( (string) ( $row['updated_at'] ?? '' ), $retention_days ),
			),
			array(
				'name'  => __( 'Keyed content fingerprint', 'clm-overseer-suite' ),
				'value' => __( 'Retained for duplicate detection; the fingerprint value and message body are not included in this export.', 'clm-overseer-suite' ),
			),
		);
	}

	/**
	 * Return one bounded page of administrator-device metadata.
	 *
	 * Credential hashes and the full public key are intentionally excluded from
	 * the privacy export; the fingerprint identifies the enrolled key without
	 * creating a reusable authentication artifact.
	 *
	 * @param int $user_id WordPress user ID.
	 * @param int $page    One-based exporter page.
	 * @return array{rows:list<array<string,mixed>>,done:bool}
	 * @throws \RuntimeException When device metadata cannot be read safely.
	 */
	private static function mobile_devices_for_user( int $user_id, int $page ): array {
		global $wpdb;
		$table = Installer::table( 'mobile_devices' );
		if ( ! self::table_exists( $table ) ) {
			return array(
				'rows' => array(),
				'done' => true,
			);
		}
		$limit  = self::NOTIFICATION_EXPORT_PAGE_SIZE;
		$offset = ( max( 1, $page ) - 1 ) * $limit;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, device_name, platform, app_version, scopes, public_key_fingerprint, created_at, last_seen_at, refresh_expires_at, revoked_at FROM %i WHERE wp_user_id = %d ORDER BY created_at, id LIMIT %d OFFSET %d',
				$table,
				$user_id,
				$limit + 1,
				$offset
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Mobile device privacy metadata could not be read.' );
		}
		$done = count( $rows ) <= $limit;
		return array(
			'rows' => array_slice( $rows, 0, $limit ),
			'done' => $done,
		);
	}

	/**
	 * Return a notification row's scheduled UTC retention expiry.
	 *
	 * @param string $updated_at    UTC last-updated timestamp.
	 * @param int    $retention_days Approved retention period in days.
	 */
	private static function notification_retained_until( string $updated_at, int $retention_days ): string {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $updated_at, new \DateTimeZone( 'UTC' ) );
		if ( ! $date instanceof \DateTimeImmutable ) {
			return __( 'Pending the next retention cleanup after the approved period', 'clm-overseer-suite' );
		}
		return $date->modify( '+' . $retention_days . ' days' )->format( 'Y-m-d H:i:s \\U\\T\\C' );
	}

	/**
	 * Return active group labels for an overseer account.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<int,array{id:int,label:string}> Authorized groups.
	 * @throws \RuntimeException When authorized group metadata cannot be read safely.
	 */
	private static function groups_for_user( int $user_id ): array {
		global $wpdb;
		$scopes = $wpdb->prefix . 'clm_overseer_groups';
		$groups = $wpdb->prefix . 'clm_groups';
		if ( ! self::table_exists( $scopes ) || ! self::table_exists( $groups ) ) {
			return array();
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT g.id, g.label
					 FROM %i s
					 JOIN %i g ON g.id = s.group_id
					 WHERE s.user_id = %d AND s.revoked_at IS NULL AND g.active = 1 AND g.deleted_at IS NULL
					 ORDER BY g.display_order,g.id',
				$scopes,
				$groups,
				$user_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Authorized group privacy metadata could not be read.' );
		}
		return $rows;
	}

	/**
	 * Revoke a user's CLM scopes, capabilities, role, and sessions.
	 *
	 * @param int  $user_id                WordPress user ID.
	 * @param bool $retain_access_recovery Whether to retain access recovery.
	 * @return array{changed:bool,verified:bool} Revocation result.
	 */
	private static function revoke_user_access( int $user_id, bool $retain_access_recovery = false ): array {
		global $wpdb;
		$table          = $wpdb->prefix . 'clm_overseer_groups';
		$table_exists   = self::table_exists( $table );
		$had_scopes     = $table_exists && 0 < (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND revoked_at IS NULL', $table, $user_id )
		);
		$scope_verified = ! $table_exists || Access::revoke_user_groups_fail_closed( $user_id );
		$link_outcome   = User_Links::remove_for_user( $user_id );

		$user           = get_user_by( 'id', $user_id );
		$changed        = $had_scopes || $link_outcome['changed'];
		$state_verified = true;
		if ( $user instanceof \WP_User ) {
			$preserved_roles = array_values(
				array_filter(
					array_map( 'strval', $user->roles ),
					static fn( string $role ): bool => ! in_array( $role, Capabilities::plugin_roles(), true )
				)
			);
			$enabled         = $retain_access_recovery
				&& ! in_array( 'administrator', $preserved_roles, true )
					? array( Capabilities::MANAGE_ACCESS )
					: array();
			$state_verified  = Access::persist_exact_user_access_state(
				$user_id,
				$preserved_roles,
				false,
				$enabled
			);
			$changed         = true;
		}

		// Invalidate browser and API sessions even when a persistence check fails.
		Mobile::revoke_user_devices( $user_id );
		\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		if ( ! $scope_verified || ! $state_verified || ! $link_outcome['verified'] ) {
			do_action( 'clm_overseer_internal_error', 'privacy_access_compensation_failed', (string) $user_id );
		}

		return array(
			'changed'  => $changed,
			'verified' => $scope_verified && $state_verified && $link_outcome['verified'],
		);
	}

	/**
	 * Check whether a plugin table exists.
	 *
	 * @param string $table Fully qualified table name.
	 * @return bool Whether the table exists.
	 * @throws \RuntimeException When table availability cannot be determined.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		Db::clear_error();
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Plugin table availability could not be verified.' );
		}
		return $table === $found;
	}

	/**
	 * Write a best-effort privacy lifecycle audit event.
	 *
	 * @param string $action  Audit action.
	 * @param string $type    Object type.
	 * @param string $id      Object identifier.
	 * @param string $outcome Audit outcome.
	 */
	private static function audit( string $action, string $type, string $id, string $outcome ): void {
		Audit::log( $action, $type, $id, null, $outcome, array() );
	}
}
