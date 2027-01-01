<?php
/**
 * Strictly allowlisted operational settings.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Manage allowlisted global operational settings. */
final class Settings {
	private const PART_TYPES                         = array( 'talk', 'gems', 'bibleReading', 'conversation', 'followUp', 'whatWouldYouSay', 'makingDisciples', 'explainingBeliefs', 'discussion', 'cbs', 'localNeeds', 'prayer', 'chairman', 'counselor' );
	private const SHOW_PREVIOUS_MONTH_INLINE_DEFAULT = true;
	private const CLASSROOM_COUNT_DEFAULT            = 1;
	private const CURRENT_PARTICIPANT_SQL            = 'p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)';
	private const KEYS                               = array(
		'congregationName',
		'circuitOverseerName',
		'classroomCount',
		'chairmanOrder',
		'cbsConductorOrder',
		'counselorOrder',
		'partTypeMinRatings',
		'supportDefaultMonth',
		'supportSecurityContact',
		'supportSecurityPhone',
		'supportSoundContact',
		'supportSoundPhone',
		'showPreviousMonthInline',
		'scheduleArchivedMonths',
		'supportArchivedMonths',
		'serviceScheduleArchivedMonths',
		'emergencyConsentVersion',
		'participantRetentionDays',
		'auditRetentionDays',
		'mailMetadataRetentionDays',
		'inviteRetentionDays',
		'importMetadataRetentionDays',
		'talkRemindersEnabled',
		'supportDigestEnabled',
		'supportDigestRecipientUserId',
		'supportDigestHour',
		'supportDigestSections',
		'reportRemindersEnabled',
		'reportReminderDays',
		'reportReminderHour',
		'midweekMeetingDay',
		'circuitVisitMeetingDay',
		'weekendMeetingDay',
		'midweekStartTime',
		'defaultCountry',
		'supportRoles',
		'supportSectionLabels',
		'serviceScheduleKinds',
		'serviceCartDay',
		'talkReminderLeadDays',
		'supportDigestLeadDays',
		'territoryServiceYearStartMonth',
		'cancellingEventTypes',
		'hallCongregations',
		'territoryMapDefaultView',
		Request_Notices::SETTING,
	);
	private const GENERAL_WRITE_KEYS                 = array(
		'congregationName',
		'circuitOverseerName',
		'classroomCount',
		'partTypeMinRatings',
		'supportDefaultMonth',
		'supportSecurityContact',
		'supportSecurityPhone',
		'supportSoundContact',
		'supportSoundPhone',
		'showPreviousMonthInline',
		'scheduleArchivedMonths',
		'emergencyConsentVersion',
		'participantRetentionDays',
		'auditRetentionDays',
		'mailMetadataRetentionDays',
		'inviteRetentionDays',
		'importMetadataRetentionDays',
		'talkRemindersEnabled',
		'supportDigestEnabled',
		'supportDigestRecipientUserId',
		'supportDigestHour',
		'supportDigestSections',
		'reportRemindersEnabled',
		'reportReminderDays',
		'reportReminderHour',
		'midweekMeetingDay',
		'circuitVisitMeetingDay',
		'weekendMeetingDay',
		'midweekStartTime',
		'defaultCountry',
		'supportRoles',
		'supportSectionLabels',
		'serviceScheduleKinds',
		'serviceCartDay',
		'talkReminderLeadDays',
		'supportDigestLeadDays',
		'territoryServiceYearStartMonth',
		'cancellingEventTypes',
		'hallCongregations',
		'territoryMapDefaultView',
		Request_Notices::SETTING,
	);
	private const SUPPORT_CONTACT_KEYS               = array(
		'supportSecurityContact',
		'supportSecurityPhone',
		'supportSoundContact',
		'supportSoundPhone',
	);
	private const PRIVATE_KEYS                       = self::SUPPORT_CONTACT_KEYS;
	private const ARCHIVED_MONTH_KEYS                = array(
		'scheduleArchivedMonths',
		'supportArchivedMonths',
		'serviceScheduleArchivedMonths',
	);

	/**
	 * Return all configured allowlisted settings.
	 *
	 * @return array<string,mixed> Decoded setting values.
	 * @throws \RuntimeException When settings cannot be read safely.
	 */
	public static function get(): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_security' );
		$profile = Congregation_Profile::values();
		$keys    = array_values( array_diff( self::KEYS, Congregation_Profile::keys() ) );
		$table   = Tables::name( 'settings' );
		$in      = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$args    = array_merge( array( $table ), $keys );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT setting_key, setting_value, is_encrypted FROM %i WHERE setting_key IN ($in)",
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Settings could not be read safely.' );
		}
		$out = array_merge(
			$profile,
			array(
				'classroomCount'            => self::CLASSROOM_COUNT_DEFAULT,
				'counselorOrder'            => array(),
				'showPreviousMonthInline'   => self::SHOW_PREVIOUS_MONTH_INLINE_DEFAULT,
				'mailMetadataRetentionDays' => 90,
				'reportRemindersEnabled'    => false,
				'reportReminderDays'        => array( 1, 8, 15 ),
				'reportReminderHour'        => 19,
			)
		);
		foreach ( $rows as $row ) {
			try {
				$encoded = (string) $row['setting_value'];
				if ( ! empty( $row['is_encrypted'] ) ) {
					$encoded = \CLM\OverseerSuite\Crypto::decrypt( $encoded, 'setting.private', (string) $row['setting_key'], null );
				}
				$key         = (string) $row['setting_key'];
				$decoded     = json_decode( $encoded, true, 64, JSON_THROW_ON_ERROR );
				$out[ $key ] = $decoded;
			} catch ( \Throwable $error ) {
				Security::audit( 'settings.decrypt_failed', 'setting', (string) $row['setting_key'], null, 'failure' );
			}
		}
		try {
			$data_key             = \CLM\OverseerSuite\Crypto::configured_key( 'CLM_DATA_KEY' );
			$token_key            = \CLM\OverseerSuite\Crypto::configured_key( 'CLM_TOKEN_KEY' );
			$out['keyConfigured'] = ! hash_equals( $data_key, $token_key );
		} catch ( \Throwable $error ) {
			$out['keyConfigured'] = false;
		}
		$out[ Request_Notices::SETTING ]     = Request_Notices::stored_or_default( $out[ Request_Notices::SETTING ] ?? null );
		$out['requestNoticeRecipients']      = Request_Notices::recipient_counts();
		$out['supportDigestRecipients']      = Support_Digests::recipient_options();
		$out['assignmentRotationCandidates'] = self::assignment_rotation_candidates(
			$out['chairmanOrder'] ?? array(),
			$out['cbsConductorOrder'] ?? array(),
			$out['counselorOrder'] ?? array()
		);
		$out['assignmentRotationRevision']   = self::assignment_rotation_revision(
			self::revision_order_value( $out['chairmanOrder'] ?? array() ),
			self::revision_order_value( $out['cbsConductorOrder'] ?? array() ),
			self::revision_order_value( $out['counselorOrder'] ?? array() )
		);
		$out['siteTimezone']                 = wp_timezone()->getName();
		$out['siteTime']                     = current_datetime()->format( 'Y-m-d H:i' );
		$out['supportDigestMailReady']       = \CLM\OverseerSuite\Jobs::wp_mail_smtp_ready();
		return $out;
	}

	/**
	 * Read the congregation's monthly report reminder settings safely for background jobs and mobile devices.
	 *
	 * @return array{enabled:bool,days:list<int>,hour:int}
	 */
	public static function report_reminder_config(): array {
		global $wpdb;
		$defaults = array(
			'enabled' => false,
			'days'    => array( 1, 8, 15 ),
			'hour'    => 19,
		);
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return $defaults;
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT setting_key, setting_value, is_encrypted FROM %i WHERE setting_key IN (%s, %s, %s)',
				Tables::name( 'settings' ),
				'reportRemindersEnabled',
				'reportReminderDays',
				'reportReminderHour'
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			return $defaults;
		}
		$config = $defaults;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
				continue;
			}
			$key = (string) ( $row['setting_key'] ?? '' );
			try {
				$decoded = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 8, JSON_THROW_ON_ERROR );
				if ( 'reportRemindersEnabled' === $key && is_bool( $decoded ) ) {
					$config['enabled'] = $decoded;
				} elseif ( 'reportReminderDays' === $key && is_array( $decoded ) ) {
					$config['days'] = self::validate_report_reminder_days( $decoded );
				} elseif ( 'reportReminderHour' === $key && is_int( $decoded ) && $decoded >= 7 && $decoded <= 20 ) {
					$config['hour'] = $decoded;
				}
			} catch ( \Throwable ) {
				continue;
			}
		}
		return $config;
	}

	/**
	 * Return the encrypted support contacts for an authorized roster export.
	 *
	 * This deliberately exposes only the four contact values needed by the
	 * support roster. It must not be replaced with get(), which requires the
	 * broader security-settings capability and reveals unrelated settings.
	 *
	 * @return array{
	 *     supportSecurityContact:string,
	 *     supportSecurityPhone:string,
	 *     supportSoundContact:string,
	 *     supportSoundPhone:string
	 * }
	 * @throws \RuntimeException When authorization fails or a stored contact cannot be read safely.
	 */
	public static function support_contacts_for_roster(): array {
		global $wpdb;
		Security::require_cap( \CLM\OverseerSuite\Capabilities::MANAGE_SUPPORT_ROSTER );
		Security::require_browser_session();

		$keys = self::SUPPORT_CONTACT_KEYS;
		$out  = array_fill_keys( $keys, '' );
		$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$args = array_merge( array( Tables::name( 'settings' ) ), $keys );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the fixed four-key allowlist.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value contains only generated %s placeholders.
				"SELECT setting_key,setting_value,is_encrypted FROM %i WHERE setting_key IN ($in) LIMIT 5",
				...$args
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > count( $keys ) ) {
			throw new \RuntimeException( 'Support contacts could not be read safely.' );
		}

		$seen = array();
		foreach ( $rows as $row ) {
			$key       = is_array( $row ) && is_string( $row['setting_key'] ?? null ) ? $row['setting_key'] : '';
			$audit_key = in_array( $key, $keys, true ) ? $key : 'support_contacts';
			try {
				if ( ! array_key_exists( $key, $out ) || isset( $seen[ $key ] ) ) {
					throw new \RuntimeException( 'Unexpected support contact setting row.' );
				}
				$seen[ $key ] = true;
				if ( ! in_array( $row['is_encrypted'] ?? null, array( 1, '1' ), true ) ) {
					throw new \RuntimeException( 'Support contact setting is not encrypted.' );
				}
				$stored = $row['setting_value'] ?? null;
				if ( ! is_string( $stored ) ) {
					throw new \RuntimeException( 'Support contact setting is malformed.' );
				}
				$decoded = json_decode(
					\CLM\OverseerSuite\Crypto::decrypt( $stored, 'setting.private', $key, null ),
					true,
					4,
					JSON_THROW_ON_ERROR
				);
				if ( ! is_string( $decoded ) ) {
					throw new \RuntimeException( 'Support contact setting must be text.' );
				}
				$out[ $key ] = self::validate( $key, $decoded );
			} catch ( \Throwable $error ) {
				Security::audit( 'settings.decrypt_failed', 'setting', $audit_key, null, 'failure' );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The prior exception is chained for diagnostics and is never rendered directly.
				throw new \RuntimeException( 'Support contacts could not be read safely.', 0, $error );
			}
		}

		return $out;
	}

	/**
	 * Return non-sensitive display preferences to console modules.
	 *
	 * Schedule and support overseers may not hold the security-settings
	 * capability, but the preferences configured by a security manager still
	 * need to control their screens. Only non-sensitive display settings are
	 * exposed here.
	 *
	 * @return array<string,mixed>
	 * @throws \RuntimeException When display preferences cannot be read safely.
	 */
	public static function ui_preferences(): array {
		global $wpdb;
		Security::require_cap( 'clm_access_console' );
		$profile    = Congregation_Profile::values();
		$latest_due = Self_Reports::latest_due_period();
		$defaults   = array_merge(
			$profile,
			array(
				'classroomCount'                => self::CLASSROOM_COUNT_DEFAULT,
				'supportDefaultMonth'           => 'current',
				'showPreviousMonthInline'       => self::SHOW_PREVIOUS_MONTH_INLINE_DEFAULT,
				'scheduleArchivedMonths'        => array(),
				'supportArchivedMonths'         => array(),
				'serviceScheduleArchivedMonths' => array(),
				'siteDate'                      => current_datetime()->format( 'Y-m-d' ),
				// YYYY-MM the Field Service screen opens on: the latest month whose reports are due.
				'latestDueReportMonth'          => sprintf( '%04d-%02d', $latest_due['year'], $latest_due['month'] ),
			)
		);
		$keys     = array( 'classroomCount', 'supportDefaultMonth', 'showPreviousMonthInline', 'scheduleArchivedMonths', 'supportArchivedMonths', 'serviceScheduleArchivedMonths' );
		$archives = array( 'scheduleArchivedMonths', 'supportArchivedMonths', 'serviceScheduleArchivedMonths' );
		$in       = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT setting_key, setting_value, is_encrypted FROM %i WHERE setting_key IN ($in)",
				Tables::name( 'settings' ),
				...$keys
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Console display preferences could not be read safely.' );
		}
		foreach ( $rows as $row ) {
			$key = (string) ( $row['setting_key'] ?? '' );
			if ( ! in_array( $key, $keys, true ) ) {
				continue;
			}
			if ( ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
				if ( in_array( $key, $archives, true ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The label is selected from fixed internal archive keys.
					throw new \RuntimeException( self::archive_error_label( $key ) . ' is not readable safely.' );
				}
				continue;
			}
			try {
				$value            = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 16, JSON_THROW_ON_ERROR );
				$defaults[ $key ] = self::validate( $key, $value );
			} catch ( \Throwable $error ) {
				if ( in_array( $key, $archives, true ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text with the prior throwable preserved only for diagnostics.
					throw new \RuntimeException( self::archive_error_label( $key ) . ' is invalid.', 0, $error );
				}
				// A corrupt optional preference retains its safe default.
				continue;
			}
		}
		return $defaults;
	}

	/**
	 * Read and strictly validate one allowlisted archived-month setting lazily.
	 *
	 * Callers enforce their own domain or connected-device authorization and
	 * query only the single archive key they need.
	 *
	 * @param string $setting_key Allowlisted archive-setting key.
	 * @return list<string> Deduplicated, SORT_STRING-sorted YYYY-MM month identifiers.
	 * @throws \RuntimeException When the key is not allowlisted or archive state is unreadable or invalid.
	 */
	public static function archived_months( string $setting_key ): array {
		global $wpdb;
		if ( ! in_array( $setting_key, self::ARCHIVED_MONTH_KEYS, true ) ) {
			throw new \RuntimeException( 'Archive setting key is not allowed.' );
		}
		$label = self::archive_error_label( $setting_key );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s LIMIT 2',
				Tables::name( 'settings' ),
				$setting_key
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 1 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The label is selected from fixed internal archive keys.
			throw new \RuntimeException( $label . ' could not be read safely.' );
		}
		if ( array() === $rows ) {
			return array();
		}
		$row = $rows[0];
		if ( ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The label is selected from fixed internal archive keys.
			throw new \RuntimeException( $label . ' is not readable safely.' );
		}
		try {
			$months = self::months(
				json_decode( (string) ( $row['setting_value'] ?? '' ), true, 16, JSON_THROW_ON_ERROR ),
				$setting_key
			);
			sort( $months, SORT_STRING );
			return $months;
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text with the prior throwable preserved only for diagnostics.
			throw new \RuntimeException( $label . ' is invalid.', 0, $error );
		}
	}

	/**
	 * Archive or restore one meeting-schedule month without exposing security settings.
	 *
	 * @param string $month    YYYY-MM schedule month.
	 * @param bool   $archived Whether the month should be archived.
	 * @return array{scheduleArchivedMonths:list<string>} Updated archive state.
	 * @throws Domain_Error When authorization or validation fails.
	 */
	public static function update_schedule_archive( string $month, bool $archived ): array {
		return array(
			'scheduleArchivedMonths' => self::update_month_archive(
				$month,
				$archived,
				'scheduleArchivedMonths',
				\CLM\OverseerSuite\Capabilities::MANAGE_MEETING_PROGRAM,
				'schedule'
			),
		);
	}

	/**
	 * Archive or restore one support-roster month.
	 *
	 * @param string $month    YYYY-MM roster month.
	 * @param bool   $archived Whether the month should be archived.
	 * @return array{supportArchivedMonths:list<string>} Updated archive state.
	 * @throws Domain_Error When authorization or validation fails.
	 */
	public static function update_support_archive( string $month, bool $archived ): array {
		return array(
			'supportArchivedMonths' => self::update_month_archive(
				$month,
				$archived,
				'supportArchivedMonths',
				\CLM\OverseerSuite\Capabilities::MANAGE_SUPPORT_ROSTER,
				'support'
			),
		);
	}

	/**
	 * Archive or restore one service-schedule month.
	 *
	 * @param string $month    YYYY-MM service-schedule month.
	 * @param bool   $archived Whether the month should be archived.
	 * @return array{serviceScheduleArchivedMonths:list<string>} Updated archive state.
	 * @throws Domain_Error When authorization or validation fails.
	 */
	public static function update_service_schedule_archive( string $month, bool $archived ): array {
		return array(
			'serviceScheduleArchivedMonths' => self::update_month_archive(
				$month,
				$archived,
				'serviceScheduleArchivedMonths',
				\CLM\OverseerSuite\Capabilities::MANAGE_SERVICE_SCHEDULE,
				'service_schedule'
			),
		);
	}

	/**
	 * Persist one bounded month archive behind the shared authorization mutex.
	 *
	 * @param string $month       YYYY-MM month.
	 * @param bool   $archived    Whether the month should be archived.
	 * @param string $setting_key Allowlisted archive-setting key.
	 * @param string $capability  Required module capability.
	 * @param string $audit_scope Audit action and object prefix.
	 * @return list<string> Updated archive months.
	 */
	private static function update_month_archive( string $month, bool $archived, string $setting_key, string $capability, string $audit_scope ): array {
		global $wpdb;
		$month  = self::months( array( $month ), $setting_key )[0];
		$table  = Tables::name( 'settings' );
		$months = \CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $table, $month, $archived, $setting_key, $capability, $audit_scope ): array {
				Security::require_fresh_cap( $capability );
				$groups = Security::current_user_groups();
				if ( array() === $groups ) {
					throw new Domain_Error( 'An active group assignment is required.', 403, 'group_forbidden' );
				}
				foreach ( $groups as $group_id ) {
					Security::require_group( $group_id, $capability );
				}
				return Db::transaction(
					static function () use ( $wpdb, $table, $month, $archived, $setting_key, $audit_scope ): array {
						Db::clear_error();
						$row = $wpdb->get_row(
							$wpdb->prepare( 'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s LIMIT 1 FOR UPDATE', $table, $setting_key ),
							ARRAY_A
						);
						if ( Db::has_error() ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The label is selected from fixed internal archive keys.
							throw new \RuntimeException( self::archive_error_label( $setting_key ) . ' could not be locked safely.' );
						}
						$current = array();
						if ( null !== $row ) {
							if ( ! is_array( $row ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
								// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The label is selected from fixed internal archive keys.
								throw new \RuntimeException( self::archive_error_label( $setting_key ) . ' is not readable safely.' );
							}
							try {
								$current = self::months( json_decode( (string) ( $row['setting_value'] ?? '' ), true, 16, JSON_THROW_ON_ERROR ), $setting_key );
							} catch ( \Throwable $error ) {
								// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text with the prior throwable preserved only for diagnostics.
								throw new \RuntimeException( self::archive_error_label( $setting_key ) . ' is invalid.', 0, $error );
							}
						}
						if ( $archived ) {
							$current[] = $month;
							$current   = array_values( array_unique( $current ) );
						} else {
							$current = array_values( array_filter( $current, static fn( string $value ): bool => $value !== $month ) );
						}
						$current = self::months( $current, $setting_key );
						sort( $current, SORT_STRING );
						$encoded = self::stored_json( $current );
						Db::assert_write(
							$wpdb->query(
								$wpdb->prepare(
									'INSERT INTO %i (setting_key,setting_value,is_encrypted,key_id,updated_at,updated_by) VALUES (%s,%s,0,NULL,%s,%d) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_encrypted=0,key_id=NULL,updated_at=VALUES(updated_at),updated_by=VALUES(updated_by)',
									$table,
									$setting_key,
									$encoded,
									Input::now(),
									get_current_user_id()
								)
							),
							self::archive_error_label( $setting_key ) . ' could not be saved.'
						);
						Security::require_audit(
							$archived ? $audit_scope . '.month.archive' : $audit_scope . '.month.restore',
							$audit_scope . '_month',
							$month
						);
						return $current;
					}
				);
			}
		);
		return $months;
	}

	/**
	 * Read the configured midweek classroom count (1, 2, or 3) safely for domain, export, and mobile layers.
	 */
	public static function classroom_count(): int {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return self::CLASSROOM_COUNT_DEFAULT;
		}
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT setting_value, is_encrypted FROM %i WHERE setting_key = %s',
				Tables::name( 'settings' ),
				'classroomCount'
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
			return self::CLASSROOM_COUNT_DEFAULT;
		}
		try {
			$decoded = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 4, JSON_THROW_ON_ERROR );
			if ( is_int( $decoded ) && $decoded >= 1 && $decoded <= 3 ) {
				return $decoded;
			}
		} catch ( \Throwable ) {
			return self::CLASSROOM_COUNT_DEFAULT;
		}
		return self::CLASSROOM_COUNT_DEFAULT;
	}

	/**
	 * Return non-sensitive configured rotations used by assignment rules.
	 *
	 * This deliberately bypasses the settings-screen capability because schedule
	 * managers need the configured orders while filling the meeting program.
	 * Missing rows retain the generic fair rotation default. Unreadable,
	 * duplicate, encrypted, or malformed rows fail closed so storage damage
	 * cannot silently bypass an administrator's configured rotation.
	 *
	 * @return array{chairman:list<string>,cbsConductor:list<string>,counselor:list<string>} Valid participant identifiers in configured order.
	 * @throws \RuntimeException When assignment rotation storage cannot be read safely.
	 */
	public static function assignment_orders_for_rules(): array {
		global $wpdb;
		Security::require_cap( 'clm_manage_meeting_program' );
		$keys = array( 'chairmanOrder', 'cbsConductorOrder', 'counselorOrder' );
		$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$args = array_merge( array( Tables::name( 'settings' ) ), $keys );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %s placeholders.
				"SELECT setting_key,setting_value,is_encrypted FROM %i WHERE setting_key IN ($in) LIMIT 4",
				...$args
			),
			ARRAY_A
		);
		$out = array(
			'chairman'     => array(),
			'cbsConductor' => array(),
			'counselor'    => array(),
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > count( $keys ) ) {
			throw new \RuntimeException( 'Assignment rotations could not be read safely.' );
		}

		$seen = array();
		foreach ( $rows as $row ) {
			$key = (string) ( $row['setting_key'] ?? '' );
			if (
				! in_array( $key, $keys, true )
				|| isset( $seen[ $key ] )
				|| ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true )
			) {
				throw new \RuntimeException( 'Assignment rotation storage is invalid.' );
			}
			$seen[ $key ] = true;
			$target       = match ( $key ) {
				'chairmanOrder' => 'chairman',
				'cbsConductorOrder' => 'cbsConductor',
				default => 'counselor',
			};
			$out[ $target ] = self::assignment_order_value_for_rules( $row['setting_value'] ?? null );
		}
		return $out;
	}

	/**
	 * Backward-compatible chairman-only accessor.
	 *
	 * @return list<string> Valid participant identifiers in configured order.
	 */
	public static function chairman_order_for_rules(): array {
		return self::assignment_orders_for_rules()['chairman'];
	}

	/**
	 * Decode one non-sensitive assignment order without consulting participant data.
	 *
	 * Eligibility is deliberately re-evaluated against the locked schedule
	 * participant pool. This decoder therefore validates only the bounded storage
	 * shape. Corrupt storage throws instead of weakening the configured order.
	 *
	 * @param mixed $encoded Stored JSON value.
	 * @return list<string> Valid participant identifiers in configured order.
	 * @throws \RuntimeException When persisted rotation state is malformed.
	 */
	private static function assignment_order_value_for_rules( mixed $encoded ): array {
		try {
			$value = json_decode( (string) $encoded, true, 4, JSON_THROW_ON_ERROR );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text; the prior throwable is preserved only for diagnostics.
			throw new \RuntimeException( 'Assignment rotation storage is invalid.', 0, $error );
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > 100 ) {
			throw new \RuntimeException( 'Assignment rotation storage is invalid.' );
		}
		$out = array();
		foreach ( $value as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) ) {
				throw new \RuntimeException( 'Assignment rotation storage is invalid.' );
			}
			if ( in_array( $id, $out, true ) ) {
				throw new \RuntimeException( 'Assignment rotation storage is invalid.' );
			}
			$out[] = $id;
		}
		return $out;
	}

	/**
	 * Return the minimal active-group directory needed to configure rotations.
	 *
	 * Someone past their departure date is not selectable: a departure date is
	 * the inclusive last day, as for connected devices. Departures, deactivations
	 * and deletions also remove the person from the stored orders (see
	 * remove_from_rotations()), so normally only a lost approval or a closed
	 * group leaves a stored entry here.
	 *
	 * Configured IDs that are no longer selectable are retained as anonymous
	 * placeholders so an administrator can deliberately remove them without the
	 * response revealing an inactive or deleted participant's name.
	 *
	 * @param mixed $chairman_order  Configured chairman order.
	 * @param mixed $cbs_order       Configured CBS-conductor order.
	 * @param mixed $counselor_order Configured auxiliary counselor order.
	 * @return list<array{id:string,firstName:string,lastName:string,groupLabel:string,active:bool,isApprovedChairman:bool,isApprovedCbs:bool,isApprovedCounselor:bool}>
	 * @throws \RuntimeException When the candidate directory cannot be read completely.
	 */
	private static function assignment_rotation_candidates( mixed $chairman_order, mixed $cbs_order, mixed $counselor_order = array() ): array {
		global $wpdb;
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- CURRENT_PARTICIPANT_SQL is a fixed internal fragment whose one %s placeholder receives Input::today().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.id,p.first_name,p.last_name,g.label group_label,p.is_approved_chairman,p.is_approved_cbs,p.is_approved_counselor
				 FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id
				 WHERE ' . self::CURRENT_PARTICIPANT_SQL . '
				   AND g.active = 1 AND g.deleted_at IS NULL
				   AND (p.is_approved_chairman = 1 OR p.is_approved_cbs = 1 OR p.is_approved_counselor = 1)
				 ORDER BY g.display_order,g.id,p.last_name,p.first_name,BINARY p.id
				 LIMIT 3001',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				Input::today()
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Assignment rotation candidates could not be read safely.' );
		}
		if ( count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The assignment rotation candidate list is too large to display safely.' );
		}

		$out     = array();
		$present = array();
		foreach ( $rows as $row ) {
			$id             = Input::id( $row['id'] ?? '', 'rotation participant' );
			$present[ $id ] = true;
			$out[]          = array(
				'id'                  => $id,
				'firstName'           => (string) ( $row['first_name'] ?? '' ),
				'lastName'            => (string) ( $row['last_name'] ?? '' ),
				'groupLabel'          => (string) ( $row['group_label'] ?? '' ),
				'active'              => true,
				'isApprovedChairman'  => ! empty( $row['is_approved_chairman'] ),
				'isApprovedCbs'       => ! empty( $row['is_approved_cbs'] ),
				'isApprovedCounselor' => ! empty( $row['is_approved_counselor'] ),
			);
		}

		$configured = array();
		foreach ( array( $chairman_order, $cbs_order, $counselor_order ) as $order ) {
			if ( ! is_array( $order ) ) {
				continue;
			}
			foreach ( array_slice( $order, 0, 100 ) as $id ) {
				if ( is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) ) {
					$configured[ $id ] = true;
				}
			}
		}
		foreach ( array_keys( $configured ) as $id ) {
			if ( isset( $present[ $id ] ) ) {
				continue;
			}
			$out[] = array(
				'id'                  => $id,
				'firstName'           => '',
				'lastName'            => '',
				'groupLabel'          => '',
				'active'              => false,
				'isApprovedChairman'  => false,
				'isApprovedCbs'       => false,
				'isApprovedCounselor' => false,
			);
		}
		return $out;
	}

	// phpcs:disable Squiz.Commenting.FunctionComment.IncorrectTypeHint -- Native PHP has no list type; PHPStan uses the narrower PHPDoc type.
	/**
	 * Remove participants from both stored rotations, keeping everyone else in order.
	 *
	 * Called when a participant is deactivated, departs or is deleted, and by the
	 * daily job for departure dates that pass later. Runs inside the caller's
	 * transaction when there is one. The stored revision changes, so a Settings
	 * page opened earlier is told to refresh instead of saving the old list.
	 * Damaged storage is left alone for an administrator to repair.
	 *
	 * @param list<string> $participant_ids Participants to remove.
	 * @param string       $source          Fixed audit source code.
	 * @throws \RuntimeException When the rotations cannot be read or saved safely.
	 */
	public static function remove_from_rotations( array $participant_ids, string $source ): void {
		$remove = array();
		foreach ( $participant_ids as $id ) {
			if ( is_string( $id ) && '' !== $id ) {
				$remove[ $id ] = true;
			}
		}
		if ( array() === $remove ) {
			return;
		}
		$persist = static function () use ( $remove, $source ): void {
			$stored   = self::stored_rotation_orders( true );
			$next     = $stored;
			$changed  = array();
			$removed  = 0;
			$saved_at = Input::now();
			foreach ( $stored as $key => $order ) {
				$kept = array_values( array_filter( $order, static fn( string $id ): bool => ! isset( $remove[ $id ] ) ) );
				if ( count( $kept ) === count( $order ) ) {
					continue;
				}
				$removed     += count( $order ) - count( $kept );
				$next[ $key ] = $kept;
				$changed[]    = $key;
				self::write_rotation_order( $key, $kept, $saved_at );
			}
			if ( 0 === $removed ) {
				return;
			}
			Security::require_audit(
				'settings.assignment_rotations.cleanup',
				'settings',
				'assignment_rotations',
				null,
				'success',
				array(
					'keys'          => $changed,
					'removed_count' => $removed,
					'source'        => $source,
					'revision'      => self::assignment_rotation_revision(
						$next['chairmanOrder'] ?? array(),
						$next['cbsConductorOrder'] ?? array(),
						$next['counselorOrder'] ?? array()
					),
				)
			);
		};
		if ( Db::in_transaction() ) {
			$persist();
		} else {
			Db::transaction( $persist );
		}
	}
	// phpcs:enable Squiz.Commenting.FunctionComment.IncorrectTypeHint

	/**
	 * Daily: remove people whose departure date has passed, or who were
	 * deactivated or deleted outside the Participants page, from both rotations.
	 *
	 * A closed group or a lost approval is not a departure, so those entries stay
	 * for an administrator to decide.
	 *
	 * @throws \RuntimeException When the rotations or participants cannot be read safely.
	 */
	public static function remove_departed_from_rotations(): void {
		global $wpdb;
		$stored = self::stored_rotation_orders( false );
		$ids    = array_values( array_unique( array_merge( ...array_values( $stored ) ) ) );
		if ( array() === $ids ) {
			return;
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$args = array_merge( array( Tables::name( 'participants' ) ), $ids, array( Input::today() ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $in contains generated %s placeholders and CURRENT_PARTICIPANT_SQL is a fixed internal fragment; all values remain prepare arguments.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				"SELECT p.id FROM %i p WHERE p.id IN ($in) AND " . self::CURRENT_PARTICIPANT_SQL . ' LIMIT 201',
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Rotation participants could not be read safely.' );
		}
		$current = array_fill_keys( array_map( static fn( array $row ): string => (string) ( $row['id'] ?? '' ), $rows ), true );
		$gone    = array_values( array_filter( $ids, static fn( string $id ): bool => ! isset( $current[ $id ] ) ) );
		self::remove_from_rotations( $gone, 'daily_departures' );
	}

	/**
	 * Read both stored rotation orders, optionally locking their rows.
	 *
	 * Only a key whose stored value is a clean list is returned, so a caller that
	 * rewrites an order can never turn damaged storage into an empty rotation.
	 *
	 * @param bool $lock Whether to lock the rows for an update.
	 * @return array<string,list<string>> Clean stored orders keyed by setting key.
	 * @throws \RuntimeException When the rows cannot be read safely.
	 */
	private static function stored_rotation_orders( bool $lock ): array {
		global $wpdb;
		$table = Tables::name( 'settings' );
		Db::clear_error();
		$rows = $lock
			? $wpdb->get_results( $wpdb->prepare( 'SELECT setting_key, setting_value, is_encrypted FROM %i WHERE setting_key IN (%s, %s, %s) FOR UPDATE', $table, 'chairmanOrder', 'cbsConductorOrder', 'counselorOrder' ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT setting_key, setting_value, is_encrypted FROM %i WHERE setting_key IN (%s, %s, %s)', $table, 'chairmanOrder', 'cbsConductorOrder', 'counselorOrder' ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Assignment rotations could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$key = (string) ( $row['setting_key'] ?? '' );
			if ( ! in_array( $key, array( 'chairmanOrder', 'cbsConductorOrder', 'counselorOrder' ), true ) || isset( $out[ $key ] ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
				continue;
			}
			try {
				$value = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 16, JSON_THROW_ON_ERROR );
			} catch ( \JsonException ) {
				continue;
			}
			$order = self::revision_order_value( $value );
			// revision_order_value() empties a damaged list; leave that storage alone.
			if ( array() === $order && array() !== $value ) {
				continue;
			}
			$out[ $key ] = $order;
		}
		return $out;
	}

	// phpcs:disable Squiz.Commenting.FunctionComment.IncorrectTypeHint -- Native PHP has no list type; PHPStan uses the narrower PHPDoc type.
	/**
	 * Write one rotation order.
	 *
	 * @param string       $key      Setting key: chairmanOrder or cbsConductorOrder.
	 * @param list<string> $order    Participant IDs in rotation order.
	 * @param string       $saved_at UTC write time.
	 * @throws \RuntimeException When the order cannot be saved.
	 */
	private static function write_rotation_order( string $key, array $order, string $saved_at ): void {
		global $wpdb;
		$encoded = self::stored_json( array_values( $order ) );
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (setting_key, setting_value, is_encrypted, key_id, updated_at, updated_by) VALUES (%s, %s, 0, NULL, %s, %d) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_encrypted = 0, key_id = NULL, updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
					Tables::name( 'settings' ),
					$key,
					$encoded,
					$saved_at,
					get_current_user_id()
				)
			),
			'Assignment rotations could not be saved.'
		);
	}
	// phpcs:enable Squiz.Commenting.FunctionComment.IncorrectTypeHint

	/**
	 * Persist assignment rotations as one revision-checked unit.
	 *
	 * Rotation orders deliberately have a dedicated write path so the broad
	 * settings form cannot overwrite a newer order from another tab or fail the
	 * write because an unrelated setting is invalid.
	 *
	 * @param array<string,mixed> $input Rotation orders and expected revision.
	 * @return array{chairmanOrder:list<string>,cbsConductorOrder:list<string>,counselorOrder:list<string>,assignmentRotationRevision:string,savedAt:string}
	 * @throws Domain_Error When input is invalid or another session changed the orders.
	 */
	public static function put_assignment_rotations( array $input ): array {
		$required = array( 'chairmanOrder', 'cbsConductorOrder', 'expectedRevision' );
		$allowed  = array( 'chairmanOrder', 'cbsConductorOrder', 'counselorOrder', 'expectedRevision' );
		if ( array_diff( $required, array_keys( $input ) ) || array_diff( array_keys( $input ), $allowed ) ) {
			throw new Domain_Error( 'Both rotation orders and their revision are required.' );
		}
		$expected_revision = Input::text( $input['expectedRevision'], 64, 'expectedRevision', true );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $expected_revision ) ) {
			throw new Domain_Error( 'Rotation revision is invalid.' );
		}
		$table = Tables::name( 'settings' );

		/**
		 * Saved revision-checked rotation result.
		 *
		 * @var array{chairmanOrder:list<string>,cbsConductorOrder:list<string>,counselorOrder:list<string>,assignmentRotationRevision:string,savedAt:string} $saved
		 */
		$saved = \CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $input, $table, $expected_revision ): array {
				Security::require_fresh_cap( \CLM\OverseerSuite\Capabilities::MANAGE_SECURITY );
				Security::require_browser_session();
				return Db::transaction(
					static function () use ( $input, $table, $expected_revision ): array {
						$current          = self::locked_assignment_rotations( $table );
						$current_revision = self::assignment_rotation_revision(
							$current['chairmanOrder'],
							$current['cbsConductorOrder'],
							$current['counselorOrder']
						);
						if ( ! hash_equals( $current_revision, $expected_revision ) ) {
							throw new Domain_Error(
								'Rotation orders changed in another browser session. Refresh the page before saving again.',
								409,
								'rotation_revision_conflict'
							);
						}

						$chairman_order  = self::chairman_order( $input['chairmanOrder'] );
						$cbs_order       = self::cbs_conductor_order( $input['cbsConductorOrder'] );
						$counselor_order = array_key_exists( 'counselorOrder', $input )
							? self::counselor_order( $input['counselorOrder'] )
							: $current['counselorOrder'];
						$saved_at        = Input::now();
						self::write_rotation_order( 'chairmanOrder', $chairman_order, $saved_at );
						self::write_rotation_order( 'cbsConductorOrder', $cbs_order, $saved_at );
						if ( array_key_exists( 'counselorOrder', $input ) ) {
							self::write_rotation_order( 'counselorOrder', $counselor_order, $saved_at );
						}
						$next_revision = self::assignment_rotation_revision( $chairman_order, $cbs_order, $counselor_order );
						$audit_keys    = array_key_exists( 'counselorOrder', $input )
							? array( 'chairmanOrder', 'cbsConductorOrder', 'counselorOrder' )
							: array( 'chairmanOrder', 'cbsConductorOrder' );
						Security::require_audit(
							'settings.assignment_rotations.update',
							'settings',
							'assignment_rotations',
							null,
							'success',
							array(
								'keys'     => $audit_keys,
								'revision' => $next_revision,
							)
						);
						return array(
							'chairmanOrder'              => $chairman_order,
							'cbsConductorOrder'          => $cbs_order,
							'counselorOrder'             => $counselor_order,
							'assignmentRotationRevision' => $next_revision,
							'savedAt'                    => $saved_at,
						);
					}
				);
			}
		);
		return $saved;
	}

	/**
	 * Validate and persist allowlisted settings.
	 *
	 * @param array<string,mixed> $input Setting keys and candidate values.
	 *
	 * @return array<string,mixed> Complete decoded settings after persistence.
	 * @throws Domain_Error When the request contains an unknown setting key.
	 */
	public static function put( array $input ): array {
		global $wpdb;
		$unknown = array_diff( array_keys( $input ), self::GENERAL_WRITE_KEYS );
		if ( $unknown ) {
			throw new Domain_Error( 'Unknown or independently managed setting key.' );
		}
		$table = Tables::name( 'settings' );
		\CLM\OverseerSuite\Access::with_provisioning_lock(
			static function () use ( $wpdb, $input, $table ): void {
				Security::require_fresh_cap( \CLM\OverseerSuite\Capabilities::MANAGE_SECURITY );
				Security::require_browser_session();
				\CLM\OverseerSuite\Support_Digest_Lock::with(
					static function () use ( $wpdb, $input, $table ): void {
							// Discard profile state read before waiting on the
							// provisioning/digest mutexes. Calendar guards below
							// must resolve weeks against committed current settings.
							Congregation_Profile::reset();
							Db::transaction(
								static function () use ( $wpdb, $input, $table ): void {
									if ( array_key_exists( 'hallCongregations', $input ) ) {
										// New congregations get their stable ID here, and one
										// that still holds weeks stays listed.
										$input['hallCongregations'] = Hall_Duties::settle_congregations( $input['hallCongregations'] );
										Maintenance::assert_congregations_removable( $input['hallCongregations'] );
									}
									self::assert_profile_update_valid( $input );
									self::assert_support_role_scope_change_allowed( $input, $table );
									self::assert_calendar_day_change_allowed( $input, $table );
									self::assert_classroom_count_change_allowed( $input, $table );
									$notification_state         = self::locked_notification_state( $table, $input );
									$previous_reminders_enabled = $notification_state['previousRemindersEnabled'];
									$previous_digest_enabled    = $notification_state['previousDigestEnabled'];
									$digest_config              = $notification_state['digestConfig'];
									$next_reminders_enabled     = null;
									foreach ( $input as $key => $raw ) {
										$value   = self::validate( $key, $raw );
										$encoded = self::stored_json( $value );
										if ( 'talkRemindersEnabled' === $key ) {
											$next_reminders_enabled = $value;
										}
										if ( array_key_exists( $key, $digest_config ) ) {
											$digest_config[ $key ] = $value;
										}
										$is_private = in_array( $key, self::PRIVATE_KEYS, true );
										$stored     = $is_private ? \CLM\OverseerSuite\Crypto::encrypt( $encoded, 'setting.private', $key, null ) : $encoded;
										$key_id     = $is_private ? \CLM\OverseerSuite\Crypto::key_id() : null;
										$result     = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (setting_key, setting_value, is_encrypted, key_id, updated_at, updated_by) VALUES (%s, %s, %d, %s, %s, %d) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_encrypted = VALUES(is_encrypted), key_id = VALUES(key_id), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)', $table, $key, $stored, (int) $is_private, $key_id, Input::now(), get_current_user_id() ) );
										Db::assert_write( $result );
									}
									if ( true === $digest_config['supportDigestEnabled'] ) {
										$recipient = Support_Digests::recipient( (int) $digest_config['supportDigestRecipientUserId'] );
										if ( null === $recipient ) {
											throw new Domain_Error( 'Select an active support overseer with access to every active group before enabling weekly digests.', 409, 'digest_recipient_unavailable' );
										}
										Support_Digests::normalize_sections( $digest_config['supportDigestSections'] );
									}
									Security::require_audit( 'settings.update', 'settings', 'global', null, 'success', array( 'keys' => array_keys( $input ) ) );
									if ( is_bool( $next_reminders_enabled ) && $next_reminders_enabled !== $previous_reminders_enabled ) {
										Security::require_audit(
											$next_reminders_enabled ? 'talk.reminders_enabled' : 'talk.reminders_disabled',
											'settings',
											'talk_reminders',
											null,
											'success',
											array( 'status' => $next_reminders_enabled ? 'enabled' : 'disabled' )
										);
									}
									$next_digest_enabled = true === $digest_config['supportDigestEnabled'];
									if ( $next_digest_enabled !== $previous_digest_enabled ) {
										Security::require_audit(
											$next_digest_enabled ? 'support.digests_enabled' : 'support.digests_disabled',
											'settings',
											'support_digests',
											null,
											'success',
											array( 'status' => $next_digest_enabled ? 'enabled' : 'disabled' )
										);
									}
								}
							);
					}
				);
			}
		);
		Congregation_Profile::reset();
		return self::get();
	}

	/**
	 * Encode a setting value for a raw settings-table write as pure-ASCII JSON.
	 *
	 * Non-ASCII text is escaped, so "—" is stored as \u2014. The settings
	 * table has an ascii_bin key_id column beside its text columns, and wpdb
	 * classifies a table with mixed character sets as ASCII. It then refuses
	 * any raw query on that table containing another character ("Could not
	 * perform query because it contains invalid data"). The default
	 * support-role labels contain an em dash, so every full save of the
	 * settings page failed. Every reader decodes the JSON, so escaped values
	 * read back unchanged, as do rows saved before this escaping. Use this for
	 * every raw INSERT or UPDATE of setting_value.
	 *
	 * @param mixed $value Setting value.
	 * @return string JSON text containing only ASCII characters.
	 * @throws \JsonException When the value cannot be encoded.
	 */
	public static function stored_json( mixed $value ): string {
		return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
	}

	/**
	 * Lock the persisted notification state used by a partial settings merge.
	 *
	 * @param string              $table Trusted settings table name.
	 * @param array<string,mixed> $input Partial settings request.
	 * @return array{
	 *     previousRemindersEnabled:bool,
	 *     previousDigestEnabled:bool,
	 *     digestConfig:array{
	 *         supportDigestEnabled:bool,
	 *         supportDigestRecipientUserId:int,
	 *         supportDigestHour:int,
	 *         supportDigestSections:list<string>
	 *     }
	 * }
	 * @throws \RuntimeException When notification settings cannot be read safely.
	 */
	private static function locked_notification_state( string $table, array $input ): array {
		$previous_reminders_enabled = array_key_exists( 'talkRemindersEnabled', $input )
			? self::locked_notification_setting( $table, 'talkRemindersEnabled', false )
			: false;
		$previous_digest_enabled    = self::locked_notification_setting( $table, 'supportDigestEnabled', false );
		$digest_config              = array(
			'supportDigestEnabled'         => array_key_exists( 'supportDigestEnabled', $input )
				? self::validate( 'supportDigestEnabled', $input['supportDigestEnabled'] )
				: $previous_digest_enabled,
			'supportDigestRecipientUserId' => 0,
			'supportDigestHour'            => 8,
			'supportDigestSections'        => array( 'security', 'sound' ),
		);
		foreach ( array( 'supportDigestRecipientUserId', 'supportDigestHour', 'supportDigestSections' ) as $digest_key ) {
			if ( array_key_exists( $digest_key, $input ) ) {
				self::locked_notification_row( $table, $digest_key );
				$digest_config[ $digest_key ] = self::validate( $digest_key, $input[ $digest_key ] );
			} else {
				$digest_config[ $digest_key ] = self::locked_notification_setting( $table, $digest_key, $digest_config[ $digest_key ] );
			}
		}

		return array(
			'previousRemindersEnabled' => true === $previous_reminders_enabled,
			'previousDigestEnabled'    => true === $previous_digest_enabled,
			'digestConfig'             => $digest_config,
		);
	}

	/**
	 * Lock one notification setting row without interpreting a replaced value.
	 *
	 * Explicitly submitted digest fields are validated from the input and replace
	 * the old row. The row still must be read successfully under the lock, but an
	 * obsolete stored value does not prevent the same transaction from repairing
	 * it.
	 *
	 * @param string $table Trusted settings table name.
	 * @param string $key   Allowlisted notification setting key.
	 * @return array<string,mixed>|null Locked row, or null when absent.
	 * @throws \LogicException When the setting key is not allowlisted.
	 * @throws \RuntimeException When the row cannot be read safely.
	 */
	private static function locked_notification_row( string $table, string $key ): ?array {
		global $wpdb;
		$allowed = array(
			'talkRemindersEnabled',
			'supportDigestEnabled',
			'supportDigestRecipientUserId',
			'supportDigestHour',
			'supportDigestSections',
		);
		if ( ! in_array( $key, $allowed, true ) ) {
			throw new \LogicException( 'Unknown notification setting lock.' );
		}

		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s LIMIT 1 FOR UPDATE',
				$table,
				$key
			),
			ARRAY_A
		);
		if ( Db::has_error() || ( null !== $row && ! is_array( $row ) ) ) {
			throw new \RuntimeException( 'Notification settings could not be locked safely.' );
		}
		return $row;
	}

	/**
	 * Read and validate one non-sensitive notification setting under a row lock.
	 *
	 * A missing row may use its reviewed default. Database faults, encrypted
	 * storage, malformed JSON, and values outside the setting contract abort the
	 * surrounding transaction so a partial update cannot be merged with invented
	 * defaults and leave an enabled notification workflow invalid.
	 *
	 * @param string $table    Trusted settings table name.
	 * @param string $key      Allowlisted notification setting key.
	 * @param mixed  $fallback Reviewed default for an absent row.
	 * @return mixed Validated stored value or the supplied fallback.
	 * @throws \RuntimeException When the stored setting cannot be read safely.
	 */
	private static function locked_notification_setting( string $table, string $key, mixed $fallback ): mixed {
		$row = self::locked_notification_row( $table, $key );
		if ( null === $row ) {
			return $fallback;
		}
		if ( ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
			throw new \RuntimeException( 'A stored notification setting is invalid.' );
		}

		try {
			$decoded             = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 8, JSON_THROW_ON_ERROR );
			$valid_storage_shape = match ( $key ) {
				'talkRemindersEnabled', 'supportDigestEnabled' => is_bool( $decoded ),
				'supportDigestRecipientUserId', 'supportDigestHour' => is_int( $decoded ),
				'supportDigestSections' => is_array( $decoded ) && array_is_list( $decoded ),
			};
			if ( ! $valid_storage_shape ) {
				throw new \RuntimeException( 'Invalid notification setting storage shape.' );
			}
			return self::validate( $key, $decoded );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text; the prior throwable is preserved only for diagnostics.
			throw new \RuntimeException( 'A stored notification setting is invalid.', 0, $error );
		}
	}

	/**
	 * Validate a partial profile update against fresh authoritative stored values.
	 *
	 * Settings are stored independently, so validating only submitted keys could
	 * accept a pair which is invalid once merged with the untouched profile. The
	 * provisioning mutex serializes supported settings writers; resetting the
	 * request cache here ensures this transaction does not rely on bootstrap state
	 * read before that mutex was acquired.
	 *
	 * @param array<string,mixed> $input Partial settings request.
	 */
	private static function assert_profile_update_valid( array $input ): void {
		$profile_keys = Congregation_Profile::keys();
		$updates      = array_intersect_key( $input, array_flip( $profile_keys ) );
		if ( array() === $updates ) {
			return;
		}

		Congregation_Profile::reset();
		$merged = Congregation_Profile::values();
		foreach ( $updates as $key => $value ) {
			$merged[ $key ] = Congregation_Profile::validate( $key, $value );
		}
		Congregation_Profile::assert_invariants( $merged );
	}

	/**
	 * Prevent role-scope settings from reinterpreting persisted support duties.
	 *
	 * Saved assignments contain the stable role ID but not a copy of its meeting
	 * scope. Changing that scope would therefore move an existing duty between the
	 * midweek and weekend conflict domains without either assignment writer
	 * rechecking its cross-domain invariants. Omitted shipped roles and unknown
	 * historical custom roles both retain the conservative effective scope `both`.
	 *
	 * The surrounding provisioning/support mutexes serialize every supported
	 * settings and assignment writer. This method additionally locks the current
	 * setting row and any exact matching assignment row inside the transaction.
	 *
	 * @param array<string,mixed> $input          Partial settings request.
	 * @param string              $settings_table Trusted settings table name.
	 * @throws Domain_Error When an assigned role's effective scope would change.
	 * @throws \RuntimeException When current settings or assignments cannot be read safely.
	 */
	private static function assert_support_role_scope_change_allowed( array $input, string $settings_table ): void {
		global $wpdb;
		if ( ! array_key_exists( 'supportRoles', $input ) ) {
			return;
		}

		$proposed = self::validate( 'supportRoles', $input['supportRoles'] );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s LIMIT 2 FOR UPDATE',
				$settings_table,
				'supportRoles'
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 1 ) {
			throw new \RuntimeException( 'Support-role settings could not be locked safely.' );
		}

		$current = Congregation_Profile::defaults()['supportRoles'] ?? array();
		if ( array() !== $rows ) {
			$row = $rows[0];
			if ( ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
				throw new \RuntimeException( 'Support-role settings are not stored safely.' );
			}
			try {
				$decoded = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 64, JSON_THROW_ON_ERROR );
				$current = self::validate( 'supportRoles', $decoded );
			} catch ( \Throwable $error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text; the prior throwable is preserved only for diagnostics.
				throw new \RuntimeException( 'Stored support-role settings are invalid.', 0, $error );
			}
		}
		if ( ! is_array( $current ) ) {
			throw new \RuntimeException( 'Stored support-role settings are invalid.' );
		}

		$defaults = Congregation_Profile::defaults()['supportRoles'] ?? array();
		$role_ids = array_values(
			array_unique(
				array_merge(
					array_keys( $current ),
					array_keys( $proposed ),
					is_array( $defaults ) ? array_keys( $defaults ) : array()
				)
			)
		);
		$changed  = array();
		foreach ( $role_ids as $role_id ) {
			$current_scope  = self::effective_support_role_scope( $current, $role_id, $defaults );
			$proposed_scope = self::effective_support_role_scope( $proposed, $role_id, $defaults );
			if ( $current_scope !== $proposed_scope ) {
				$changed[] = $role_id;
			}
		}
		if ( array() === $changed ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $changed ), '%s' ) );
		$args         = array_merge( array( Tables::name( 'support_assignments' ) ), $changed );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholder list with validated exact role IDs.
		$assigned_role = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT role FROM %i WHERE BINARY role IN ($placeholders) ORDER BY BINARY role,id LIMIT 1 FOR UPDATE",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Support-role assignments could not be checked safely.' );
		}
		if ( null !== $assigned_role ) {
			throw new Domain_Error(
				'Meeting scope cannot be changed for a support role that already has saved assignments. Clear those assignments first or keep the current scope.',
				409,
				'support_role_scope_locked'
			);
		}
	}

	/**
	 * Resolve the conflict scope used for one stored support-role ID.
	 *
	 * @param array<string,array<string,mixed>> $configured Configured definitions.
	 * @param string                            $role_id    Exact stable role ID.
	 * @param mixed                             $defaults   Shipped role definitions.
	 */
	private static function effective_support_role_scope( array $configured, string $role_id, mixed $defaults ): string {
		if ( isset( $configured[ $role_id ] ) && is_array( $configured[ $role_id ] ) ) {
			return (string) $configured[ $role_id ]['meetingScope'];
		}
		if ( is_array( $defaults ) && isset( $defaults[ $role_id ] ) && is_array( $defaults[ $role_id ] ) ) {
			return (string) $defaults[ $role_id ]['meetingScope'];
		}
		return 'both';
	}

	/**
	 * Prevent calendar configuration from reinterpreting persisted schedules.
	 *
	 * The settings rows are locked before comparison. Schedule mutations share the
	 * surrounding access/support mutexes where the current architecture permits,
	 * while the row probes protect existing data inside this transaction. Ordinary
	 * meeting weekdays remain immutable after structural schedule data exists. The
	 * separately introduced circuit-visit day and cancellation policy may change
	 * only when affected weeks have no saved assignments.
	 *
	 * @param array<string,mixed> $input          Partial settings request.
	 * @param string              $settings_table Trusted settings table name.
	 * @throws Domain_Error When a changed day would reinterpret persisted data.
	 * @throws \RuntimeException When current settings or dependent data cannot be read safely.
	 */
	private static function assert_calendar_day_change_allowed( array $input, string $settings_table ): void {
		global $wpdb;
		$day_keys      = array( 'midweekMeetingDay', 'circuitVisitMeetingDay', 'weekendMeetingDay' );
		$calendar_keys = array_merge( $day_keys, array( 'cancellingEventTypes' ) );
		$proposed      = array();
		foreach ( $calendar_keys as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$proposed[ $key ] = self::validate( $key, $input[ $key ] );
			}
		}
		if ( array() === $proposed ) {
			return;
		}

		Db::clear_error();
		$calendar_in = implode( ',', array_fill( 0, count( $calendar_keys ), '%s' ) );
		$rows        = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The generated placeholder list is paired with the complete fixed key list.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolation contains only generated %s placeholders.
				"SELECT setting_key,setting_value,is_encrypted FROM %i WHERE setting_key IN ($calendar_in) FOR UPDATE",
				$settings_table,
				...$calendar_keys
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Meeting-day settings could not be locked safely.' );
		}

		$current = array_intersect_key( Congregation_Profile::defaults(), array_flip( $calendar_keys ) );
		$seen    = array();
		foreach ( $rows as $row ) {
			$key = (string) ( $row['setting_key'] ?? '' );
			if (
				! in_array( $key, $calendar_keys, true )
				|| isset( $seen[ $key ] )
				|| ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true )
			) {
				throw new \RuntimeException( 'Meeting-day settings are not stored safely.' );
			}
			try {
				$decoded         = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 4, JSON_THROW_ON_ERROR );
				$current[ $key ] = self::validate( $key, $decoded );
			} catch ( \Throwable $error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text with the prior throwable preserved for diagnostics.
				throw new \RuntimeException( 'A stored meeting-day setting is invalid.', 0, $error );
			}
			$seen[ $key ] = true;
		}
		$current = Congregation_Profile::legacy_circuit_day_fallback(
			$current,
			isset( $seen['circuitVisitMeetingDay'] )
		);

		$changed = array();
		foreach ( $proposed as $key => $value ) {
			if ( $value !== $current[ $key ] ) {
				$changed[] = $key;
			}
		}
		if ( array() === $changed ) {
			return;
		}

		$next = array_replace( $current, $proposed );
		if (
			in_array( 'circuitVisitMeetingDay', $changed, true )
			|| in_array( 'cancellingEventTypes', $changed, true )
		) {
			Events::assert_profile_calendar_change_allowed(
				(string) $current['circuitVisitMeetingDay'],
				(string) $next['circuitVisitMeetingDay'],
				(array) $current['cancellingEventTypes'],
				(array) $next['cancellingEventTypes']
			);
		}

		$changed = array_values(
			array_intersect(
				$changed,
				array( 'midweekMeetingDay', 'weekendMeetingDay' )
			)
		);
		if ( array() === $changed ) {
			return;
		}

		$dependent_tables = array( 'meeting_weeks', 'support_assignments' );
		if ( in_array( 'weekendMeetingDay', $changed, true ) ) {
			$dependent_tables[] = 'public_talks';
		}
		foreach ( $dependent_tables as $suffix ) {
			Db::clear_error();
			$existing_id = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i ORDER BY id LIMIT 1 FOR UPDATE',
					Tables::name( $suffix )
				)
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'Schedule-dependent data could not be checked safely.' );
			}
			if ( null !== $existing_id ) {
				throw new Domain_Error(
					'Meeting days cannot be changed after schedules or related assignments exist. Keep the current days or migrate the existing schedule data first.',
					409,
					'meeting_days_locked'
				);
			}
		}
	}

	/**
	 * Keep a classroom while someone is still assigned in it.
	 *
	 * With fewer classrooms the schedule would no longer show those people, who
	 * still see the assignment and are reminded of it. Weeks that are over stay
	 * as they are. Every schedule change takes the access and support mutexes
	 * that surround this transaction, so none can come between this check and
	 * the save.
	 *
	 * @param array<string,mixed> $input          Partial settings request.
	 * @param string              $settings_table Trusted settings table name.
	 * @throws Domain_Error When this or a coming week still uses a classroom that would go.
	 * @throws \RuntimeException When the current setting or the assignments cannot be read.
	 */
	private static function assert_classroom_count_change_allowed( array $input, string $settings_table ): void {
		global $wpdb;
		if ( ! array_key_exists( 'classroomCount', $input ) ) {
			return;
		}
		$proposed = self::validate( 'classroomCount', $input['classroomCount'] );

		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT setting_value,is_encrypted FROM %i WHERE setting_key = %s FOR UPDATE',
				$settings_table,
				'classroomCount'
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 1 ) {
			throw new \RuntimeException( 'The classroom setting could not be locked safely.' );
		}
		// An unusable row counts as the default, as in classroom_count(), so a save can repair it.
		$stored  = in_array( $rows[0]['is_encrypted'] ?? null, array( 0, '0' ), true ) ? json_decode( (string) ( $rows[0]['setting_value'] ?? '' ), true, 4 ) : null;
		$current = is_int( $stored ) && $stored >= 1 && $stored <= 3 ? $stored : self::CLASSROOM_COUNT_DEFAULT;
		if ( $proposed >= $current ) {
			return;
		}

		$closing    = array_slice( Schedule::CLASSROOMS, $proposed, $current - $proposed );
		$closing_in = implode( ',', array_fill( 0, count( $closing ), '%s' ) );
		Db::clear_error();
		$weeks = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The generated placeholder list is paired with the complete fixed classroom list.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Interpolation contains only generated %s placeholders.
				"SELECT DISTINCT w.id,w.week_date,w.month,w.year FROM %i a INNER JOIN %i p ON p.id = a.meeting_part_id INNER JOIN %i w ON w.id = p.meeting_week_id WHERE a.classroom IN ($closing_in) ORDER BY w.year,w.month,w.id LIMIT 3001",
				Tables::name( 'assignments' ),
				Tables::name( 'meeting_parts' ),
				Tables::name( 'meeting_weeks' ),
				...$closing
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $weeks ) || count( $weeks ) > 3000 ) {
			throw new \RuntimeException( 'The assignments in auxiliary classrooms could not be checked safely.' );
		}
		$today  = Input::today();
		$in_use = array();
		foreach ( $weeks as $week ) {
			$dates = Support_Digests::resolved_dates( $week );
			// The schedule refuses to clear a week whose dates cannot be read, so it
			// must not hold the setting; its names show again once the date is right.
			if ( null !== $dates && $dates['end'] >= $today ) {
				$in_use[ $dates['start'] . '|' . (string) $week['id'] ] = (string) $week['week_date'];
			}
		}
		if ( array() === $in_use ) {
			return;
		}
		ksort( $in_use, SORT_STRING );
		$named = implode( ', ', array_slice( $in_use, 0, 8 ) );
		if ( count( $in_use ) > 8 ) {
			$named .= ' and ' . ( count( $in_use ) - 8 ) . ' more';
		}
		$message = sprintf(
			'There are still assignments in a classroom you are removing, in the %1$s of %2$s. Clear them in the schedule first, then choose fewer classrooms.',
			1 === count( $in_use ) ? 'week' : 'weeks',
			$named
		);
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
		throw new Domain_Error( $message, 409, 'classrooms_in_use' );
	}

	/**
	 * Validate a setting value according to its allowlisted key.
	 *
	 * @param string $key   Allowlisted setting key.
	 * @param mixed  $value Candidate setting value.
	 *
	 * @return mixed Normalized setting value.
	 * @throws Domain_Error When the key or value is invalid.
	 */
	private static function validate( string $key, mixed $value ): mixed {
		return match ( $key ) {
			'congregationName', 'circuitOverseerName' => Congregation_Profile::validate( $key, $value ),
			'supportDefaultMonth' => Input::enum( $value, array( 'current', 'next' ), $key ),
			'supportSecurityContact', 'supportSoundContact' => Input::text( $value, 120, $key ),
			'supportSecurityPhone', 'supportSoundPhone' => Input::text( $value, 40, $key ),
			'showPreviousMonthInline', 'talkRemindersEnabled', 'supportDigestEnabled', 'reportRemindersEnabled' => Input::boolean( $value, $key ),
			'supportDigestRecipientUserId' => Input::integer( $value, 0, PHP_INT_MAX, $key ),
			// Leave at least three hourly opportunities for same-day delivery and
			// explicit-failure retries before the target date rolls forward.
			'supportDigestHour' => Input::integer( $value, 0, 20, $key ),
			'supportDigestSections' => Support_Digests::normalize_sections( $value ),
			'reportReminderDays' => self::validate_report_reminder_days( $value ),
			Request_Notices::SETTING => Request_Notices::validate( $value ),
			'reportReminderHour' => Input::integer( $value, 7, 20, $key ),
			'midweekMeetingDay', 'circuitVisitMeetingDay', 'weekendMeetingDay', 'midweekStartTime', 'defaultCountry',
			'supportRoles', 'supportSectionLabels', 'serviceScheduleKinds', 'serviceCartDay', 'talkReminderLeadDays',
			'supportDigestLeadDays', 'territoryServiceYearStartMonth' => Congregation_Profile::validate( $key, $value ),
			'cancellingEventTypes', 'hallCongregations', 'territoryMapDefaultView' => Congregation_Profile::validate( $key, $value ),
			'emergencyConsentVersion' => Input::text( $value, 80, $key, true ),
			'participantRetentionDays' => Input::integer( $value, 30, 3650, $key ),
			'auditRetentionDays' => Input::integer( $value, 90, 3650, $key ),
			'mailMetadataRetentionDays' => Input::integer( $value, 90, 3650, $key ),
			'inviteRetentionDays' => Input::integer( $value, 1, 365, $key ),
			'importMetadataRetentionDays' => Input::integer( $value, 1, 365, $key ),
			'classroomCount' => Input::integer( $value, 1, 3, $key ),
			'chairmanOrder' => self::chairman_order( $value ),
			'cbsConductorOrder' => self::cbs_conductor_order( $value ),
			'counselorOrder' => self::counselor_order( $value ),
			'partTypeMinRatings' => self::ratings( $value ),
			'scheduleArchivedMonths', 'supportArchivedMonths', 'serviceScheduleArchivedMonths' => self::months( $value, $key ),
			default => throw new Domain_Error( 'Unknown setting.' ),
		};
	}

	/**
	 * Validate monthly field service report reminder milestone days of the month.
	 *
	 * Days are constrained to 1..28 so every calendar month (including February)
	 * matches every configured milestone day.
	 *
	 * @param mixed $value Candidate list of day-of-month integers.
	 * @return list<int> Sorted, deduplicated day numbers.
	 * @throws Domain_Error When the list is empty, too long, or contains invalid days.
	 */
	private static function validate_report_reminder_days( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new Domain_Error( 'Report reminder milestone days must be a list of days between 1 and 28.', 400, 'invalid_input' );
		}
		$days = array();
		foreach ( $value as $item ) {
			$day          = Input::integer( $item, 1, 28, 'reportReminderDays' );
			$days[ $day ] = $day;
		}
		if ( array() === $days || count( $days ) > 10 ) {
			throw new Domain_Error( 'Choose between 1 and 10 report reminder days of the month (1–28).', 400, 'invalid_input' );
		}
		ksort( $days, SORT_NUMERIC );
		return array_values( $days );
	}

	/**
	 * Lock and decode the stored rotation orders.
	 *
	 * @param string $table Fully qualified settings table.
	 * @return array{chairmanOrder:list<string>,cbsConductorOrder:list<string>,counselorOrder:list<string>}
	 * @throws \RuntimeException When stored state cannot be read safely.
	 */
	private static function locked_assignment_rotations( string $table ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT setting_key, setting_value, is_encrypted FROM %i WHERE setting_key IN (%s, %s, %s) FOR UPDATE',
				$table,
				'chairmanOrder',
				'cbsConductorOrder',
				'counselorOrder'
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Assignment rotations could not be locked safely.' );
		}
		$out = array(
			'chairmanOrder'     => array(),
			'cbsConductorOrder' => array(),
			'counselorOrder'    => array(),
		);
		foreach ( $rows as $row ) {
			$key = (string) ( $row['setting_key'] ?? '' );
			if ( ! array_key_exists( $key, $out ) || ! in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
				throw new \RuntimeException( 'Assignment rotation state is invalid.' );
			}
			try {
				$value = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 16, JSON_THROW_ON_ERROR );
			} catch ( \Throwable $error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal exception text; the prior throwable is retained only for diagnostics.
				throw new \RuntimeException( 'Assignment rotation state is invalid.', 0, $error );
			}
			if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				throw new \RuntimeException( 'Assignment rotation state is invalid.' );
			}
			$out[ $key ] = self::revision_order_value( $value );
		}
		return $out;
	}

	/**
	 * Normalize a decoded order for revision calculation.
	 *
	 * @param mixed $value Candidate decoded order.
	 * @return list<string>
	 */
	private static function revision_order_value( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $id ) ) {
				return array();
			}
			$out[] = $id;
		}
		return array_values( array_unique( $out ) );
	}

	// phpcs:disable Squiz.Commenting.FunctionComment.IncorrectTypeHint -- Native PHP has no list type; PHPStan uses the narrower PHPDoc type.
	/**
	 * Return a stable revision for the exact ordered rotation set.
	 *
	 * @param list<string> $chairman_order  Chairman order.
	 * @param list<string> $cbs_order       CBS conductor order.
	 * @param list<string> $counselor_order Auxiliary classroom counselor order.
	 */
	private static function assignment_rotation_revision( array $chairman_order, array $cbs_order, array $counselor_order = array() ): string {
		$payload = array(
			'chairmanOrder'     => array_values( $chairman_order ),
			'cbsConductorOrder' => array_values( $cbs_order ),
		);
		if ( array() !== $counselor_order ) {
			$payload['counselorOrder'] = array_values( $counselor_order );
		}
		$encoded = wp_json_encode(
			$payload,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);
		return hash( 'sha256', $encoded );
	}
	// phpcs:enable Squiz.Commenting.FunctionComment.IncorrectTypeHint

	/**
	 * Validate the preferred chairman order.
	 *
	 * @param mixed $value Candidate participant ID list.
	 *
	 * @return list<string> Unique eligible participant IDs.
	 * @throws Domain_Error When a participant is invalid or ineligible.
	 */
	private static function chairman_order( mixed $value ): array {
		return self::participant_order( $value, 'chairmanOrder', 'is_approved_chairman', 'The chairman rotation includes someone who is no longer available. Refresh the page, then save again.' );
	}

	/**
	 * Validate the preferred Congregation Bible Study conductor order.
	 *
	 * @param mixed $value Candidate participant ID list.
	 * @return list<string> Unique eligible participant IDs.
	 */
	private static function cbs_conductor_order( mixed $value ): array {
		return self::participant_order( $value, 'cbsConductorOrder', 'is_approved_cbs', 'The CBS conductor rotation includes someone who is no longer available. Refresh the page, then save again.' );
	}

	/**
	 * Validate the preferred Auxiliary Classroom Counselor order.
	 *
	 * @param mixed $value Candidate participant ID list.
	 * @return list<string> Unique eligible participant IDs.
	 */
	private static function counselor_order( mixed $value ): array {
		return self::participant_order( $value, 'counselorOrder', 'is_approved_counselor', 'The auxiliary classroom counselor rotation includes someone who is no longer available. Refresh the page, then save again.' );
	}

	/**
	 * Validate one active-group assignment order in a bounded query.
	 *
	 * @param mixed  $value           Candidate participant ID list.
	 * @param string $field           Public setting field.
	 * @param string $approval_column Internally allowlisted approval column.
	 * @param string $error_message   Fixed validation error.
	 * @return list<string> Unique eligible participant IDs.
	 * @throws Domain_Error When a participant is invalid or ineligible.
	 * @throws \LogicException When the private caller supplies an unsupported approval.
	 * @throws \RuntimeException When eligibility cannot be read safely.
	 */
	private static function participant_order( mixed $value, string $field, string $approval_column, string $error_message ): array {
		global $wpdb;
		$approval_column = match ( $approval_column ) {
			'is_approved_chairman' => 'is_approved_chairman',
			'is_approved_cbs' => 'is_approved_cbs',
			'is_approved_counselor' => 'is_approved_counselor',
			default => throw new \LogicException( 'Unsupported assignment-order approval.' ),
		};
		$ids = Input::array( $value, 100, $field );
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = Input::id( $id, $field . ' participant' );
		}
		$out = array_values( array_unique( $out ) );
		if ( array() === $out ) {
			return array();
		}

		$in   = implode( ',', array_fill( 0, count( $out ), '%s' ) );
		$args = array_merge( array( Tables::name( 'participants' ), Tables::name( 'groups' ) ), $out, array( Input::today() ) );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The approval column is selected from the fixed internal match above, CURRENT_PARTICIPANT_SQL is a fixed internal fragment, and $in contains generated %s placeholders; all values remain prepare arguments.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated IN-list values.
			$wpdb->prepare(
				"SELECT p.id FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id
				 WHERE p.id IN ($in) AND p.$approval_column = 1
				   AND " . self::CURRENT_PARTICIPANT_SQL . '
				   AND g.active = 1 AND g.deleted_at IS NULL
				 ORDER BY BINARY p.id LIMIT 101',
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Assignment order eligibility could not be read safely.' );
		}
		$eligible = array_fill_keys(
			array_map( static fn( array $row ): string => (string) ( $row['id'] ?? '' ), $rows ),
			true
		);
		foreach ( $out as $id ) {
			if ( ! isset( $eligible[ $id ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal validation text supplied only by the two private wrappers.
				throw new Domain_Error( $error_message );
			}
		}
		return $out;
	}

	/**
	 * Validate minimum participant ratings by part type.
	 *
	 * @param mixed $value Candidate type-to-rating map.
	 *
	 * @return array<string,int> Normalized ratings by part type.
	 * @throws Domain_Error When a part type or rating is invalid.
	 */
	private static function ratings( mixed $value ): array {
		$value = Input::object( $value );
		$out   = array();
		foreach ( $value as $type => $rating ) {
			if ( ! in_array( $type, self::PART_TYPES, true ) ) {
				throw new Domain_Error( 'Unknown part type in ratings.' );
			}
			$out[ $type ] = Input::integer( $rating, 1, 5, 'rating' );
		}
		return $out;
	}

	/**
	 * Validate archived month identifiers.
	 *
	 * @param mixed  $value Candidate month list.
	 * @param string $field Allowlisted archive-setting field.
	 *
	 * @return list<string> Unique YYYY-MM month identifiers.
	 * @throws Domain_Error When a month is not in YYYY-MM format.
	 */
	private static function months( mixed $value, string $field = 'scheduleArchivedMonths' ): array {
		$months = Input::array( $value, 120, $field );
		foreach ( $months as $month ) {
			$matches = array();
			if (
				! is_string( $month )
				|| 1 !== preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $matches )
				|| (int) $matches[1] < 2000
				|| (int) $matches[1] > 2200
			) {
				throw new Domain_Error( 'Archived months must use YYYY-MM.' );
			}
		}
		return array_values( array_unique( $months ) );
	}

	/**
	 * Return a fixed diagnostic label for an archive setting.
	 *
	 * @param string $setting_key Archive-setting key.
	 */
	private static function archive_error_label( string $setting_key ): string {
		return match ( $setting_key ) {
			'supportArchivedMonths' => 'Support roster archive state',
			'serviceScheduleArchivedMonths' => 'Service schedule archive state',
			default => 'Archived schedule state',
		};
	}
}
