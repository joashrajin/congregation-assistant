<?php

declare(strict_types=1);

use CLM\OverseerSuite\Jobs;
use PHPUnit\Framework\TestCase;

final class JobsTest extends TestCase {
	private mixed $originalWpdb;

	protected function setUp(): void {
		Jobs::set_clock_for_tests(null);
		$this->originalWpdb = $GLOBALS['wpdb'];
		$GLOBALS['clm_test_actions'] = array();
		$GLOBALS['clm_test_scheduled'] = array();
		$GLOBALS['clm_test_schedule_failures'] = array();
		$GLOBALS['clm_test_cron_clear_results'] = array();
		$GLOBALS['clm_test_cron_clear_attempts'] = array();
		$GLOBALS['clm_test_cron_clear_throw_on_call'] = null;
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now'] = '2030-01-01 12:00:00';
		$GLOBALS['clm_test_congregation_profile'] = array();
		unset(
			$GLOBALS['clm_test_options'][Jobs::HOURLY_HEALTH_OPTION],
			$GLOBALS['clm_test_options'][Jobs::DAILY_HEALTH_OPTION],
			$GLOBALS['clm_test_options'][Jobs::MONITOR_START_OPTION]
		);
		$GLOBALS['clm_test_option_adds'] = array();
		$GLOBALS['clm_test_option_updates'] = array();
		$GLOBALS['clm_test_option_write_failure'] = false;
		$GLOBALS['clm_test_reminder_events'] = array();
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_user_can_overrides'] = array();
		$GLOBALS['clm_test_wp_mail'] = array(
			'calls' => array(),
			'fire_failure' => false,
			'on_call' => null,
			'result' => true,
			'throw' => false,
		);
		$GLOBALS['clm_test_wp_mail_smtp'] = array(
			'api_throw' => false,
			'blocked' => false,
			'complete' => true,
			'mailer' => 'smtp',
		);
	}

	protected function tearDown(): void {
		Jobs::set_clock_for_tests(null);
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_user_can_overrides'] = array();
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	public function test_talk_reminder_dates_use_the_configured_lead_days(): void {
		$GLOBALS['clm_test_congregation_profile'] = array('talkReminderLeadDays' => array(14, 2));
		$method = new ReflectionMethod(Jobs::class, 'talk_reminder_dates');

		self::assertSame(
			array(
				'7d' => '2030-01-15',
				'1d' => '2030-01-03',
			),
			$method->invoke(null, new DateTimeImmutable('2030-01-01 12:00:00', new DateTimeZone('UTC')))
		);
	}

	public function test_reminder_is_handed_to_wp_mail_without_overriding_smtp_sender(): void {
		$result = $this->deliver();

		self::assertSame(array('accepted' => true, 'error_code' => null), $result);
		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame('speaker@example.test', $GLOBALS['clm_test_wp_mail']['calls'][0]['to']);
		self::assertSame(
			array('Content-Type: text/plain; charset=UTF-8'),
			$GLOBALS['clm_test_wp_mail']['calls'][0]['headers']
		);
		self::assertArrayNotHasKey('wp_mail_failed', $GLOBALS['clm_test_actions']);
	}

	public function test_provider_failure_is_reduced_to_a_privacy_safe_code(): void {
		$GLOBALS['clm_test_wp_mail']['fire_failure'] = true;
		$GLOBALS['clm_test_wp_mail']['result'] = false;

		$result = $this->deliver();

		self::assertSame(array('accepted' => false, 'error_code' => 'wp_mail_failed'), $result);
		self::assertArrayNotHasKey('wp_mail_failed', $GLOBALS['clm_test_actions']);
	}

	public function test_false_result_without_failure_hook_is_distinguished(): void {
		$GLOBALS['clm_test_wp_mail']['result'] = false;

		self::assertSame(
			array('accepted' => false, 'error_code' => 'wp_mail_returned_false'),
			$this->deliver()
		);
	}

	public function test_transport_exception_is_contained_and_listener_is_removed(): void {
		$GLOBALS['clm_test_wp_mail']['throw'] = true;

		self::assertSame(
			array('accepted' => false, 'error_code' => 'wp_mail_exception'),
			$this->deliver()
		);
		self::assertArrayNotHasKey('wp_mail_failed', $GLOBALS['clm_test_actions']);
	}

	public function test_default_php_mailer_is_not_ready_and_is_not_called(): void {
		$GLOBALS['clm_test_wp_mail_smtp']['mailer'] = 'mail';

		self::assertFalse(Jobs::wp_mail_smtp_ready());
		self::assertSame(
			array('accepted' => false, 'error_code' => 'wp_mail_smtp_not_ready'),
			$this->deliver()
		);
		self::assertSame(array(), $GLOBALS['clm_test_wp_mail']['calls']);
	}

	public function test_incomplete_or_blocked_mailer_is_not_ready(): void {
		$GLOBALS['clm_test_wp_mail_smtp']['complete'] = false;
		self::assertFalse(Jobs::wp_mail_smtp_ready());

		$GLOBALS['clm_test_wp_mail_smtp']['complete'] = true;
		$GLOBALS['clm_test_wp_mail_smtp']['blocked'] = true;
		self::assertFalse(Jobs::wp_mail_smtp_ready());
	}

	public function test_wp_mail_smtp_api_exception_fails_closed(): void {
		$GLOBALS['clm_test_wp_mail_smtp']['api_throw'] = true;

		self::assertFalse(Jobs::wp_mail_smtp_ready());
	}

	public function test_support_digest_alone_marks_notification_mail_as_enabled(): void {
		$GLOBALS['wpdb'] = new JobsTestSettingsWpdb(array(
			'talkRemindersEnabled' => false,
			'supportDigestEnabled' => true,
		));

		self::assertFalse(Jobs::talk_reminders_enabled());
		self::assertTrue(Jobs::support_digests_enabled());
		self::assertTrue(Jobs::any_notifications_enabled());
	}

	public function test_boot_reconciles_both_missing_cron_events(): void {
		Jobs::register();
		self::assertTrue(Jobs::cron_ready());
		self::assertArrayHasKey(Jobs::HOURLY_HOOK, $GLOBALS['clm_test_scheduled']);
		self::assertArrayHasKey(Jobs::DAILY_HOOK, $GLOBALS['clm_test_scheduled']);
		self::assertArrayHasKey(Jobs::HOURLY_HOOK, $GLOBALS['clm_test_actions']);
		self::assertArrayHasKey(Jobs::DAILY_HOOK, $GLOBALS['clm_test_actions']);
	}

	public function test_deactivate_attempts_both_error_aware_clears_when_hourly_returns_false(): void {
		$GLOBALS['clm_test_scheduled'] = array(
			Jobs::HOURLY_HOOK => 100,
			Jobs::DAILY_HOOK => 200,
		);
		$GLOBALS['clm_test_cron_clear_results'][Jobs::HOURLY_HOOK] = false;

		try {
			Jobs::deactivate();
			self::fail('Expected a failed hourly cron clear to stop lifecycle deletion.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('scheduled jobs could not be cleared safely', $error->getMessage());
		}

		self::assertSame(
			array(
				array('hook' => Jobs::HOURLY_HOOK, 'args' => array(), 'wp_error' => true),
				array('hook' => Jobs::DAILY_HOOK, 'args' => array(), 'wp_error' => true),
			),
			$GLOBALS['clm_test_cron_clear_attempts']
		);
		self::assertArrayHasKey(Jobs::HOURLY_HOOK, $GLOBALS['clm_test_scheduled']);
		self::assertArrayNotHasKey(Jobs::DAILY_HOOK, $GLOBALS['clm_test_scheduled']);
	}

	public function test_deactivate_fails_closed_after_both_attempts_when_daily_returns_wp_error(): void {
		$GLOBALS['clm_test_scheduled'] = array(
			Jobs::HOURLY_HOOK => 100,
			Jobs::DAILY_HOOK => 200,
		);
		$GLOBALS['clm_test_cron_clear_results'][Jobs::DAILY_HOOK] = new WP_Error('cron_write_failed');

		try {
			Jobs::deactivate();
			self::fail('Expected a WordPress cron error to stop lifecycle deletion.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('scheduled jobs could not be cleared safely', $error->getMessage());
		}

		self::assertSame(
			array(Jobs::HOURLY_HOOK, Jobs::DAILY_HOOK),
			array_column($GLOBALS['clm_test_cron_clear_attempts'], 'hook')
		);
		self::assertTrue((bool) $GLOBALS['clm_test_cron_clear_attempts'][0]['wp_error']);
		self::assertTrue((bool) $GLOBALS['clm_test_cron_clear_attempts'][1]['wp_error']);
		self::assertArrayNotHasKey(Jobs::HOURLY_HOOK, $GLOBALS['clm_test_scheduled']);
		self::assertArrayHasKey(Jobs::DAILY_HOOK, $GLOBALS['clm_test_scheduled']);
	}

	public function test_cron_failure_remains_visible_to_health_checks(): void {
		$GLOBALS['clm_test_schedule_failures'][Jobs::HOURLY_HOOK] = true;
		$failures = array();
		add_action(
			'clm_overseer_internal_error',
			static function (string $category, string $code) use (&$failures): void {
				$failures[] = array($category, $code);
			},
			10,
			2
		);

		self::assertFalse(Jobs::ensure_scheduled());
		self::assertFalse(Jobs::cron_ready());
		self::assertArrayHasKey(Jobs::DAILY_HOOK, $GLOBALS['clm_test_scheduled']);
		self::assertContains(array('cron_schedule', 'cron_hourly_schedule_failed'), $failures);
	}

	public function test_activation_fails_closed_after_attempting_both_schedules(): void {
		$GLOBALS['clm_test_schedule_failures'][Jobs::HOURLY_HOOK] = true;

		try {
			Jobs::activate();
			self::fail('Expected an incomplete cron schedule to abort activation.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('scheduled jobs could not be created safely', $error->getMessage());
		}

		self::assertArrayNotHasKey(Jobs::HOURLY_HOOK, $GLOBALS['clm_test_scheduled']);
		self::assertArrayHasKey(Jobs::DAILY_HOOK, $GLOBALS['clm_test_scheduled']);
	}

	public function test_missing_monitor_start_after_scheduling_is_reported_unavailable(): void {
		self::assertTrue(Jobs::ensure_scheduled());
		unset($GLOBALS['clm_test_options'][Jobs::MONITOR_START_OPTION]);

		self::assertSame('monitor_state_unavailable', Jobs::cron_health_issue());
	}

	public function test_fresh_running_cycle_has_only_a_bounded_health_grace_period(): void {
		self::assertTrue(Jobs::ensure_scheduled());
		$now = current_datetime()->getTimestamp();
		$GLOBALS['clm_test_options'][Jobs::HOURLY_HEALTH_OPTION] = array(
			'last_attempt_at' => $now - Jobs::RUNNING_STALE_AFTER + 1,
			'last_success_at' => $now - HOUR_IN_SECONDS,
			'last_failure_at' => 0,
			'last_failure_code' => '',
			'last_outcome' => 'running',
		);

		self::assertNull(Jobs::cron_health_issue());

		$GLOBALS['clm_test_options'][Jobs::HOURLY_HEALTH_OPTION]['last_attempt_at'] = $now - Jobs::RUNNING_STALE_AFTER - 1;
		self::assertSame('hourly_stale', Jobs::cron_health_issue());
	}

	public function test_success_health_uses_completion_time_not_a_newer_attempt_time(): void {
		self::assertTrue(Jobs::ensure_scheduled());
		$now = current_datetime()->getTimestamp();
		$GLOBALS['clm_test_options'][Jobs::HOURLY_HEALTH_OPTION] = array(
			'last_attempt_at' => $now,
			'last_success_at' => $now - Jobs::HOURLY_STALE_AFTER - 1,
			'last_failure_at' => 0,
			'last_failure_code' => '',
			'last_outcome' => 'success',
		);

		self::assertSame('hourly_stale', Jobs::cron_health_issue());
	}

	public function test_maintenance_cycle_contains_failure_runs_later_tasks_and_records_fixed_state(): void {
		$events = array();
		$errors = array();
		add_action(
			'clm_overseer_internal_error',
			static function (string $category, string $code) use (&$errors): void {
				$errors[] = array($category, $code);
			},
			10,
			2
		);
		$cycle = new ReflectionMethod(Jobs::class, 'run_maintenance_cycle');
		$cycle->invoke(
			null,
			'daily',
			Jobs::DAILY_HEALTH_OPTION,
			array(
				'audit_cleanup' => static function () use (&$events): void {
					$events[] = 'failed_task_started';
					throw new RuntimeException('participant@example.test database detail');
				},
				'privacy_cleanup' => static function () use (&$events): void {
					$events[] = 'later_task_ran';
				},
			)
		);

		self::assertSame(array('failed_task_started', 'later_task_ran'), $events);
		self::assertContains(array('cron_task', 'daily_audit_cleanup_failed'), $errors);
		$state = $GLOBALS['clm_test_options'][Jobs::DAILY_HEALTH_OPTION];
		self::assertSame('failure', $state['last_outcome']);
		self::assertSame('daily_audit_cleanup_failed', $state['last_failure_code']);
		self::assertSame(current_datetime()->getTimestamp(), $state['last_attempt_at']);
		self::assertSame(current_datetime()->getTimestamp(), $state['last_failure_at']);
		self::assertStringNotContainsString('participant@example.test', serialize($state));
	}

	public function test_successful_cycle_recovers_health_without_discarding_last_failure_time(): void {
		self::assertTrue(Jobs::ensure_scheduled());
		$cycle = new ReflectionMethod(Jobs::class, 'run_maintenance_cycle');
		$cycle->invoke(
			null,
			'daily',
			Jobs::DAILY_HEALTH_OPTION,
			array(
				'audit_cleanup' => static function (): void {
					throw new RuntimeException('private database detail');
				},
			)
		);
		self::assertSame('daily_failed', Jobs::cron_health_issue());
		$failure_at = $GLOBALS['clm_test_options'][Jobs::DAILY_HEALTH_OPTION]['last_failure_at'];

		$cycle->invoke(
			null,
			'daily',
			Jobs::DAILY_HEALTH_OPTION,
			array('audit_cleanup' => static function (): void {}),
		);

		$state = $GLOBALS['clm_test_options'][Jobs::DAILY_HEALTH_OPTION];
		self::assertSame('success', $state['last_outcome']);
		self::assertSame($failure_at, $state['last_failure_at']);
		self::assertSame(current_datetime()->getTimestamp(), $state['last_success_at']);
		self::assertNull(Jobs::cron_health_issue());
	}

	public function test_job_health_options_are_written_without_autoload(): void {
		$cycle = new ReflectionMethod(Jobs::class, 'run_maintenance_cycle');
		$cycle->invoke(
			null,
			'hourly',
			Jobs::HOURLY_HEALTH_OPTION,
			array('session_cleanup' => static function (): void {}),
		);

		self::assertSame('success', $GLOBALS['clm_test_options'][Jobs::HOURLY_HEALTH_OPTION]['last_outcome']);
		self::assertCount(2, $GLOBALS['clm_test_option_updates']);
		self::assertSame(false, $GLOBALS['clm_test_option_updates'][0][2]);
		self::assertSame(false, $GLOBALS['clm_test_option_updates'][1][2]);
	}

	public function test_growth_prone_cleanup_queries_are_bounded_and_deterministic(): void {
		$wpdb = new JobsCleanupWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		foreach (array('purge_public_sessions', 'purge_expired_invites', 'purge_uploaded_schedules', 'purge_audit_events', 'purge_notification_log') as $method) {
			(new ReflectionMethod(Jobs::class, $method))->invoke(null);
		}

		self::assertCount(10, $wpdb->queries);
		self::assertStringContainsString('ORDER BY expires_at,id', $wpdb->queries[0]);
		self::assertStringContainsString('LIMIT 5000', $wpdb->queries[0]);
		foreach (array(1, 4) as $offset) {
			self::assertStringContainsString('disabled = 1', $wpdb->queries[$offset]);
			self::assertStringContainsString('ORDER BY updated_at,id', $wpdb->queries[$offset]);
			self::assertStringContainsString('use_count >= max_uses', $wpdb->queries[$offset + 1]);
			self::assertStringContainsString('ORDER BY last_used_at,id', $wpdb->queries[$offset + 1]);
			self::assertStringContainsString('expires_at < %s', $wpdb->queries[$offset + 2]);
			self::assertStringContainsString('ORDER BY expires_at,id', $wpdb->queries[$offset + 2]);
			for ($query = $offset; $query <= $offset + 2; ++$query) {
				self::assertStringContainsString('LIMIT 5000', $wpdb->queries[$query]);
			}
		}
		self::assertStringContainsString('ORDER BY uploaded_at,id', $wpdb->queries[7]);
		self::assertStringContainsString('LIMIT 5000', $wpdb->queries[7]);
		self::assertStringContainsString('ORDER BY occurred_at,id', $wpdb->queries[8]);
		self::assertStringContainsString('LIMIT 5000', $wpdb->queries[8]);
		self::assertStringContainsString('ORDER BY updated_at,id', $wpdb->queries[9]);
		self::assertStringContainsString('LIMIT 5000', $wpdb->queries[9]);
	}

	public function test_cleanup_database_failure_propagates_to_job_health_boundary(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->failWritesRemaining = 1;
		$GLOBALS['wpdb'] = $wpdb;

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('cleanup_query_failed');
		(new ReflectionMethod(Jobs::class, 'purge_public_sessions'))->invoke(null);
	}

	public function test_retention_cleanup_fails_closed_when_setting_storage_is_unavailable(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->failSettingRead = true;
		$GLOBALS['wpdb'] = $wpdb;

		try {
			(new ReflectionMethod(Jobs::class, 'purge_audit_events'))->invoke(null);
			self::fail('Expected retention cleanup to fail closed.');
		} catch (RuntimeException $error) {
			self::assertSame('retention_setting_unavailable', $error->getMessage());
		}
		self::assertSame(array(), $wpdb->queries);
	}

	public function test_retention_cleanup_fails_closed_for_malformed_setting(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->settingValue = '{"days":365}';
		$GLOBALS['wpdb'] = $wpdb;

		try {
			(new ReflectionMethod(Jobs::class, 'purge_notification_log'))->invoke(null);
			self::fail('Expected malformed retention configuration to fail closed.');
		} catch (RuntimeException $error) {
			self::assertSame('retention_setting_unavailable', $error->getMessage());
		}
		self::assertSame(array(), $wpdb->queries);
	}

	public function test_uploaded_schedule_cleanup_uses_its_configured_retention_period(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->settingValue = '45';
		$GLOBALS['wpdb'] = $wpdb;

		(new ReflectionMethod(Jobs::class, 'purge_uploaded_schedules'))->invoke(null);

		self::assertContains('importMetadataRetentionDays', array_merge(...$wpdb->preparedHistory));
		$cutoffs = array_values(array_filter(
			array_merge(...$wpdb->preparedHistory),
			static fn(mixed $value): bool => is_string($value) && 1 === preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $value)
		));
		self::assertCount(1, $cutoffs);
		self::assertEqualsWithDelta(time() - 45 * DAY_IN_SECONDS, strtotime($cutoffs[0]), 2);
	}

	public function test_invitation_cleanup_retention_begins_at_each_terminal_event(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->settingValue = '30';
		$GLOBALS['wpdb'] = $wpdb;

		(new ReflectionMethod(Jobs::class, 'purge_expired_invites'))->invoke(null);

		self::assertCount(6, $wpdb->queries);
		foreach (array(0, 3) as $offset) {
			$disabled = $wpdb->queries[$offset];
			self::assertStringContainsString('disabled = 1', $disabled);
			self::assertStringContainsString('updated_at < %s', $disabled);
			self::assertStringNotContainsString('expires_at < %s', $disabled);

			$consumed = $wpdb->queries[$offset + 1];
			self::assertStringContainsString('max_uses > 0', $consumed);
			self::assertStringContainsString('use_count >= max_uses', $consumed);
			self::assertStringContainsString('last_used_at < %s', $consumed);
			self::assertStringNotContainsString('updated_at < %s', $consumed);

			$expired = $wpdb->queries[$offset + 2];
			self::assertStringContainsString('expires_at < %s', $expired);
			self::assertStringNotContainsString('updated_at < %s', $expired);
		}

		$cutoffs = array_values(array_filter(
			array_merge(...$wpdb->preparedHistory),
			static fn(mixed $value): bool => is_string($value) && 1 === preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $value)
		));
		self::assertCount(6, $cutoffs);
		foreach ($cutoffs as $cutoff) {
			self::assertEqualsWithDelta(time() - 30 * DAY_IN_SECONDS, strtotime($cutoff), 2);
		}
	}

	public function test_mail_metadata_cleanup_uses_its_dedicated_retention_setting(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->settingValue = '120';
		$GLOBALS['wpdb'] = $wpdb;

		(new ReflectionMethod(Jobs::class, 'purge_notification_log'))->invoke(null);

		self::assertContains('mailMetadataRetentionDays', array_merge(...$wpdb->preparedHistory));
		self::assertNotContains('auditRetentionDays', array_merge(...$wpdb->preparedHistory));
		$cutoffs = array_values(array_filter(
			array_merge(...$wpdb->preparedHistory),
			static fn(mixed $value): bool => is_string($value) && 1 === preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $value)
		));
		self::assertCount(1, $cutoffs);
		self::assertEqualsWithDelta(time() - 120 * DAY_IN_SECONDS, strtotime($cutoffs[0]), 2);
	}

	public function test_mail_metadata_cleanup_defaults_to_ninety_days(): void {
		$wpdb = new JobsCleanupWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		(new ReflectionMethod(Jobs::class, 'purge_notification_log'))->invoke(null);

		$cutoffs = array_values(array_filter(
			array_merge(...$wpdb->preparedHistory),
			static fn(mixed $value): bool => is_string($value) && 1 === preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/', $value)
		));
		self::assertCount(1, $cutoffs);
		self::assertEqualsWithDelta(time() - 90 * DAY_IN_SECONDS, strtotime($cutoffs[0]), 2);
	}

	public function test_daily_notification_and_message_log_cleanup_share_the_mail_metadata_setting(): void {
		$wpdb = new JobsCleanupWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		Jobs::run_daily();

		$prepared = array_merge(...$wpdb->preparedHistory);
		self::assertSame(2, count(array_filter(
			$prepared,
			static fn(mixed $value): bool => 'mailMetadataRetentionDays' === $value
		)));
		self::assertSame(1, count(array_filter(
			$prepared,
			static fn(mixed $value): bool => 'auditRetentionDays' === $value
		)));
	}

	public function test_invitation_cleanup_attempts_both_tables_before_reporting_failure(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->failWritesRemaining = 1;
		$GLOBALS['wpdb'] = $wpdb;

		try {
			(new ReflectionMethod(Jobs::class, 'purge_expired_invites'))->invoke(null);
			self::fail('Expected invitation cleanup to report its failed table.');
		} catch (RuntimeException $error) {
			self::assertSame('invite_cleanup_failed', $error->getMessage());
		}
		self::assertCount(6, $wpdb->queries);
		self::assertStringContainsString('wp_clm_emergency_invites', $wpdb->queries[0]);
		self::assertStringContainsString('wp_clm_emergency_invites', $wpdb->queries[2]);
		self::assertStringContainsString('wp_clm_public_talk_invites', $wpdb->queries[3]);
		self::assertStringContainsString('wp_clm_public_talk_invites', $wpdb->queries[5]);
	}

	public function test_invitation_cleanup_reports_a_missing_required_table_and_checks_the_other_table(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->missingTables[] = 'wp_clm_emergency_invites';
		$GLOBALS['wpdb'] = $wpdb;

		try {
			(new ReflectionMethod(Jobs::class, 'purge_expired_invites'))->invoke(null);
			self::fail('Expected invitation cleanup to report the missing schema table.');
		} catch (RuntimeException $error) {
			self::assertSame('invite_cleanup_failed', $error->getMessage());
		}
		self::assertCount(3, $wpdb->queries);
		self::assertStringContainsString('wp_clm_public_talk_invites', $wpdb->queries[0]);
		self::assertStringContainsString('wp_clm_public_talk_invites', $wpdb->queries[2]);
	}

	public function test_daily_job_contains_real_cleanup_failure_and_runs_later_tasks(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->failWritesRemaining = 1;
		$GLOBALS['wpdb'] = $wpdb;
		$events = array();
		add_action(
			'clm_overseer_private_media_cleanup',
			static function () use (&$events): void {
				$events[] = 'private_media';
			}
		);
		add_action(
			'clm_overseer_privacy_retention',
			static function () use (&$events): void {
				$events[] = 'privacy';
			}
		);

		Jobs::run_daily();

		self::assertSame(array('private_media', 'privacy'), $events);
		self::assertCount(30, $wpdb->queries);
		self::assertStringContainsString('ORDER BY expires_at,nonce_hash LIMIT 5000', $wpdb->queries[1]);
		self::assertStringContainsString('WHERE ((expires_at IS NOT NULL AND expires_at < %s) OR (disabled_at IS NOT NULL AND disabled_at < %s)) AND id NOT IN (', $wpdb->queries[15]);
		// Notices sent for approval: answered or taken back 30 days ago, or never answered.
		self::assertSame("DELETE FROM %i WHERE (status <> 'open' AND resolved_at < %s) OR (status = 'open' AND created_at < %s)", $wpdb->queries[17]);
		// A talk is locked before its host; an offer whose talk is gone is found without locks.
		self::assertSame('DELETE host FROM %i talk STRAIGHT_JOIN %i host ON host.talk_id = talk.id WHERE talk.date < %s', $wpdb->queries[19]);
		self::assertStringContainsString('DELETE FROM %i WHERE occurrence_date < %s', $wpdb->queries[20]);
		// A pioneer's own hours and auxiliary monthly goals from before the previous service year, then old auxiliary pioneer applications.
		self::assertSame('DELETE FROM %i WHERE service_date < %s', $wpdb->queries[22]);
		self::assertSame('DELETE FROM %i WHERE (year * 100 + month) < %d', $wpdb->queries[23]);
		self::assertSame("DELETE FROM %i WHERE (resolved_at IS NOT NULL AND resolved_at < %s) OR (status = 'open' AND created_at < %s)", $wpdb->queries[24]);
		self::assertStringContainsString("state IN ('pending','sent','failed','manual_review')", $wpdb->queries[25]);
		// Public witnessing bookings 12 months after the shift, then the shifts of that time.
		self::assertSame('DELETE FROM %i WHERE shift_date < %s ORDER BY shift_date, id LIMIT %d', $wpdb->queries[26]);
		self::assertSame('DELETE FROM %i WHERE shift_date < %s ORDER BY shift_date, id LIMIT %d', $wpdb->queries[27]);
		self::assertStringContainsString('id NOT IN (SELECT shift_id FROM %i)', $wpdb->queries[28]);
		// Skipped visits whose last day is over.
		self::assertSame('DELETE FROM %i WHERE skipped_until < %s', $wpdb->queries[29]);
		// The same run looks for unanswered applications of past months and for continuous service that is due;
		// with none found it writes nothing, so the count above is unchanged.
		self::assertSame(
			array(
				'SELECT id FROM %i WHERE ((expires_at IS NOT NULL AND expires_at < %s) OR (disabled_at IS NOT NULL AND disabled_at < %s)) AND id IN (SELECT owner_id FROM %i WHERE owner_type = %s AND deleted_at IS NULL) ORDER BY created_at, id LIMIT 500',
				// The files of old notices for approval, and those that a lost connection left without one.
				'SELECT DISTINCT owner_id FROM %i WHERE owner_type = %s AND deleted_at IS NULL AND owner_id NOT IN (SELECT id FROM %i) LIMIT 500',
				"SELECT id FROM %i WHERE ((status <> 'open' AND resolved_at < %s) OR (status = 'open' AND created_at < %s) OR (status = 'withdrawn' AND resolved_at < %s)) AND id IN (SELECT owner_id FROM %i WHERE owner_type = %s) FOR UPDATE",
				'SELECT DISTINCT owner_id FROM %i WHERE owner_type = %s AND deleted_at IS NULL AND owner_id NOT IN (SELECT id FROM %i) LIMIT 500',
				'SELECT host.talk_id FROM %i host LEFT JOIN %i talk ON talk.id = host.talk_id WHERE talk.id IS NULL',
				"SELECT id FROM %i WHERE status = 'open' AND (year * 100 + month) < %d ORDER BY created_at, id LIMIT %d",
				"SELECT id, participant_id FROM %i WHERE status = 'approved' AND continuous = 1 AND continuous_applied_at IS NULL AND (year * 100 + month) <= %d ORDER BY year, month, id LIMIT %d",
			),
			array_slice($wpdb->reads, 0, 7)
		);
		$state = $GLOBALS['clm_test_options'][Jobs::DAILY_HEALTH_OPTION];
		self::assertSame('failure', $state['last_outcome']);
		self::assertSame('daily_public_session_cleanup_failed', $state['last_failure_code']);
	}

	public function test_talk_date_is_formatted_as_a_site_local_calendar_date(): void {
		$GLOBALS['clm_test_timezone'] = 'Pacific/Kiritimati';
		$format = new ReflectionMethod(Jobs::class, 'format_talk_date');

		self::assertSame('January 2, 2030', $format->invoke(null, '2030-01-02'));
	}

	public function test_accepted_handoff_updates_message_and_talk_timestamps(): void {
		$wpdb = new JobsTestUpdateWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		self::assertTrue($this->finishMessage('talk-1', '1d', true, null));

		self::assertCount(2, $wpdb->updates);
		self::assertSame('wp_clm_message_log', $wpdb->updates[0]['table']);
		self::assertSame('sent', $wpdb->updates[0]['data']['state']);
		self::assertNull($wpdb->updates[0]['data']['last_error_code']);
		self::assertSame('wp_clm_public_talks', $wpdb->updates[1]['table']);
		self::assertArrayHasKey('reminded1_at', $wpdb->updates[1]['data']);
	}

	public function test_provider_controlled_failure_code_is_not_persisted(): void {
		$wpdb = new JobsTestUpdateWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		self::assertTrue($this->finishMessage('talk-1', '7d', false, 'speaker@example.test'));

		self::assertCount(1, $wpdb->updates);
		self::assertSame('wp_mail_failed', $wpdb->updates[0]['data']['last_error_code']);
	}

	public function test_unavailable_talk_email_uses_only_the_fixed_local_code(): void {
		$wpdb = new JobsTestUpdateWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		self::assertTrue($this->finishMessage('talk-1', '7d', false, 'talk_email_unavailable'));
		self::assertSame('talk_email_unavailable', $wpdb->updates[0]['data']['last_error_code']);
	}

	public function test_failed_message_state_update_does_not_stamp_the_talk(): void {
		$wpdb = new JobsTestUpdateWpdb();
		$wpdb->result = false;
		$GLOBALS['wpdb'] = $wpdb;

		self::assertFalse($this->finishMessage('talk-1', '1d', true, null));
		self::assertCount(1, $wpdb->updates);
	}

	public function test_support_notification_state_stores_only_minimized_delivery_metadata(): void {
		$wpdb = new JobsTestUpdateWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$hash = str_repeat('a', 64);

		self::assertTrue($this->finishNotification('week-1', '2030-01-08', true, null, $hash));
		self::assertCount(1, $wpdb->updates);
		self::assertSame('wp_clm_notification_log', $wpdb->updates[0]['table']);
		self::assertSame('sent', $wpdb->updates[0]['data']['state']);
		self::assertSame($hash, $wpdb->updates[0]['data']['content_hash']);
		self::assertSame(
			array(
				'id' => 1,
				'attempts' => 1,
				'notification_kind' => 'support_digest',
				'object_id' => 'week-1',
				'occurrence_date' => '2030-01-08',
				'state' => 'sending',
			),
			$wpdb->updates[0]['where']
		);
		self::assertArrayNotHasKey('message', $wpdb->updates[0]['data']);
		self::assertArrayNotHasKey('email', $wpdb->updates[0]['data']);
	}

	public function test_provider_text_cannot_enter_support_notification_log(): void {
		$wpdb = new JobsTestUpdateWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		self::assertTrue($this->finishNotification('week-1', '2030-01-08', false, 'private@example.test', str_repeat('b', 64)));
		self::assertSame('wp_mail_failed', $wpdb->updates[0]['data']['last_error_code']);
	}

	public function test_support_notification_claim_is_unique_per_occurrence_and_records_sections(): void {
		$wpdb = new JobsTestClaimWpdb(array(), array(1));
		$GLOBALS['wpdb'] = $wpdb;
		$claim = new ReflectionMethod(Jobs::class, 'claim_notification');

		self::assertSame(
			array('occurrence_date' => '2030-01-08', 'id' => 7, 'attempts' => 1),
			$claim->invoke(null, 'week-1', '2030-01-08', 42, array('security'), str_repeat('c', 64))
		);
		self::assertCount(1, $wpdb->queries);
		self::assertStringContainsString('INSERT IGNORE', $wpdb->queries[0]);
		self::assertStringContainsString('occurrence_date', $wpdb->queries[0]);
		self::assertStringContainsString('section_keys', $wpdb->queries[0]);
	}

	public function test_due_support_digest_releases_both_locks_before_wp_mail_and_finalizes_under_digest_lock_only(): void {
		$GLOBALS['clm_test_now'] = '2030-01-03 12:00:00';
		$user = new WP_User(42, array(), array(
			'clm_access_console' => true,
			'clm_manage_support_roster' => true,
		));
		$user->user_email = 'overseer@example.test';
		$user->display_name = 'Support Overseer';
		$user->user_login = 'support.overseer';
		$GLOBALS['clm_test_users'][42] = $user;
		$wpdb = new JobsSupportDigestWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		Jobs::send_due_support_digest();

		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame('overseer@example.test', $GLOBALS['clm_test_wp_mail']['calls'][0]['to']);
		self::assertStringContainsString('*SECURITY*', $GLOBALS['clm_test_wp_mail']['calls'][0]['message']);
		self::assertStringNotContainsString('*MICROPHONES & SOUND*', $GLOBALS['clm_test_wp_mail']['calls'][0]['message']);
		self::assertSame('sent', $wpdb->notificationUpdates[0]['state']);
		self::assertSame('2030-01-10', $wpdb->notificationWhere[0]['occurrence_date']);
		self::assertSame(
			array(
				'access_lock_acquired',
				'digest_lock_acquired',
				'digest_lock_released',
				'access_lock_released',
				'wp_mail',
				'digest_lock_acquired',
				'notification_finished',
				'digest_lock_released',
			),
			$GLOBALS['clm_test_reminder_events']
		);
	}

	public function test_support_digest_of_a_week_that_waits_to_be_published_goes_out_and_says_so_on_top(): void {
		$wpdb = $this->supportDigestWpdbWithRecipient();
		$wpdb->rosterRows[1]['is_draft'] = '1';

		Jobs::send_due_support_digest();

		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		$message = $GLOBALS['clm_test_wp_mail']['calls'][0]['message'];
		self::assertStringStartsWith("Draft, not published yet\n\n*", $message);
		self::assertStringContainsString('Parking One', $message);
	}

	public function test_support_digest_does_not_hold_locks_during_wp_mail_and_allows_concurrent_mutations(): void {
		$GLOBALS['clm_test_now'] = '2030-01-03 12:00:00';
		$user = new WP_User(42, array(), array(
			'clm_access_console' => true,
			'clm_manage_support_roster' => true,
		));
		$user->user_email = 'overseer@example.test';
		$user->display_name = 'Support Overseer';
		$user->user_login = 'support.overseer';
		$GLOBALS['clm_test_users'][42] = $user;
		$wpdb = new JobsSupportDigestWpdb();
		$wpdb->enforceMutex = true;
		$GLOBALS['wpdb'] = $wpdb;

		$accessHeldDuringMail = true;
		$digestHeldDuringMail = true;
		$activeLocksDuringMail = array('sentinel');
		$concurrentMutationStatus = 0;
		$concurrentDigestSucceeded = false;

		$GLOBALS['clm_test_current_user_id'] = 42;
		$GLOBALS['clm_test_user_can_overrides'] = array(
			42 => array(
				'clm_access_console' => true,
				'clm_manage_support_roster' => true,
			),
		);
		$mutationCallback = \CLM\OverseerSuite\Rest\Controller::fresh_mutation(
			'clm_manage_support_roster',
			static fn(\WP_REST_Request $request): \WP_REST_Response => new \WP_REST_Response(array('ok' => true), 200)
		);

		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use (
			$wpdb,
			$mutationCallback,
			&$accessHeldDuringMail,
			&$digestHeldDuringMail,
			&$activeLocksDuringMail,
			&$concurrentMutationStatus,
			&$concurrentDigestSucceeded
		): void {
			$accessProp = new ReflectionProperty(\CLM\OverseerSuite\Access::class, 'provisioning_lock_held');
			$digestProp = new ReflectionProperty(\CLM\OverseerSuite\Support_Digest_Lock::class, 'held');
			$accessHeldDuringMail = (bool) $accessProp->getValue(null);
			$digestHeldDuringMail = (bool) $digestProp->getValue(null);
			$activeLocksDuringMail = array_keys($wpdb->activeLocks);

			$response = $mutationCallback(new \WP_REST_Request('POST', '/clm/v1/support-roster'));
			if ($response instanceof \WP_REST_Response) {
				$concurrentMutationStatus = $response->get_status();
			}
			$concurrentDigestSucceeded = \CLM\OverseerSuite\Support_Digest_Lock::with(
				static fn(): bool => true
			);
		};

		Jobs::send_due_support_digest();

		self::assertFalse($accessHeldDuringMail);
		self::assertFalse($digestHeldDuringMail);
		self::assertSame(array(), $activeLocksDuringMail);
		self::assertSame(200, $concurrentMutationStatus);
		self::assertTrue($concurrentDigestSucceeded);
		self::assertSame('sent', $wpdb->notificationRows[0]['state']);
	}

	public function test_support_digest_does_not_overwrite_manual_review_written_during_wp_mail(): void {
		$GLOBALS['clm_test_now'] = '2030-01-03 12:00:00';
		$user = new WP_User(42, array(), array(
			'clm_access_console' => true,
			'clm_manage_support_roster' => true,
		));
		$user->user_email = 'overseer@example.test';
		$user->display_name = 'Support Overseer';
		$user->user_login = 'support.overseer';
		$GLOBALS['clm_test_users'][42] = $user;
		$wpdb = new JobsSupportDigestWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($wpdb): void {
			$wpdb->notificationRows[0]['state'] = 'manual_review';
			$wpdb->notificationRows[0]['last_error_code'] = 'delivery_outcome_unknown';
		};

		Jobs::send_due_support_digest();

		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame('manual_review', $wpdb->notificationRows[0]['state']);
		self::assertSame('delivery_outcome_unknown', $wpdb->notificationRows[0]['last_error_code']);
		self::assertSame(array(), $wpdb->notificationUpdates);
		$claim = array('id' => (int) $wpdb->notificationRows[0]['id'], 'attempts' => (int) $wpdb->notificationRows[0]['attempts']);
		self::assertFalse($this->finishNotification('week-1', '2030-01-10', true, null, str_repeat('a', 64), $claim));
		self::assertSame('manual_review', $wpdb->notificationRows[0]['state']);
	}

	public function test_unavailable_support_digest_recipient_finalizes_in_claim_phase_without_wp_mail(): void {
		$GLOBALS['clm_test_now'] = '2030-01-03 12:00:00';
		$wpdb = new JobsSupportDigestWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		Jobs::send_due_support_digest();

		self::assertSame(array(), $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame('failed', $wpdb->notificationRows[0]['state']);
		self::assertSame('digest_recipient_unavailable', $wpdb->notificationRows[0]['last_error_code']);
		self::assertSame(
			array(
				'access_lock_acquired',
				'digest_lock_acquired',
				'notification_finished',
				'digest_lock_released',
				'access_lock_released',
			),
			$GLOBALS['clm_test_reminder_events']
		);
	}

	public function test_circuit_visit_removal_cannot_resend_the_same_stable_week(): void {
		$GLOBALS['clm_test_congregation_profile'] = array(
			'circuitVisitMeetingDay' => 'tuesday',
		);
		$GLOBALS['clm_test_now'] = '2030-01-01 12:00:00';
		$user = new WP_User(42, array(), array(
			'clm_access_console' => true,
			'clm_manage_support_roster' => true,
		));
		$user->user_email = 'overseer@example.test';
		$user->display_name = 'Support Overseer';
		$user->user_login = 'support.overseer';
		$GLOBALS['clm_test_users'][42] = $user;
		$wpdb = new JobsSupportDigestWpdb();
		$wpdb->events = array(
			array(
				'id' => 'event-1',
				'type' => 'circuit-visit',
				'label' => 'Circuit overseer visit',
				'start_date' => '2030-01-07',
				'end_date' => '2030-01-13',
			),
		);
		$GLOBALS['wpdb'] = $wpdb;

		Jobs::send_due_support_digest();

		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame('2030-01-10', $wpdb->notificationWhere[0]['occurrence_date']);
		self::assertSame('2030-01-10', $wpdb->notificationRows[0]['occurrence_date']);
		self::assertSame(1, $wpdb->notificationClaimReads);

		$wpdb->events = array();
		$GLOBALS['clm_test_now'] = '2030-01-03 12:00:00';
		\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
		Jobs::send_due_support_digest();

		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertCount(1, $wpdb->notificationRows);
		self::assertSame(2, $wpdb->notificationClaimReads);
	}

	public function test_disabled_support_digest_still_quarantines_stale_sending_records(): void {
		$wpdb = new JobsSupportDigestWpdb(false);
		$GLOBALS['wpdb'] = $wpdb;

		Jobs::send_due_support_digest();

		self::assertCount(1, $wpdb->queries);
		self::assertStringContainsString("state = 'manual_review'", $wpdb->queries[0]);
		self::assertStringContainsString("notification_kind = 'support_digest'", $wpdb->queries[0]);
		self::assertStringContainsString('ORDER BY updated_at,id', $wpdb->queries[0]);
		self::assertStringContainsString('LIMIT 5000', $wpdb->queries[0]);
		self::assertSame(array(), $GLOBALS['clm_test_wp_mail']['calls']);
	}

	public function test_support_digest_rejects_a_stored_hour_outside_the_retry_safe_contract(): void {
		$GLOBALS['clm_test_now'] = '2030-01-03 22:00:00';
		$wpdb = new JobsSupportDigestWpdb(true, 21);
		$GLOBALS['wpdb'] = $wpdb;

		Jobs::send_due_support_digest();

		self::assertSame(array(), $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertCount(1, $wpdb->queries);
		self::assertStringContainsString("state = 'manual_review'", $wpdb->queries[0]);
	}

	public function test_sent_legacy_operational_date_blocks_a_new_nominal_date_claim(): void {
		$wpdb = new JobsTestClaimWpdb(
			array(
				array(
					'id' => 5,
					'attempts' => 1,
					'occurrence_date' => '2030-01-08',
					'state' => 'sent',
				),
			),
			array()
		);
		$GLOBALS['wpdb'] = $wpdb;
		$claim = new ReflectionMethod(Jobs::class, 'claim_notification');

		self::assertNull($claim->invoke(null, 'week-1', '2030-01-10', 42, array('security'), str_repeat('d', 64)));
		self::assertSame(array(), $wpdb->queries);
	}

	public function test_failed_legacy_operational_date_retry_returns_its_stored_key(): void {
		$wpdb = new JobsTestClaimWpdb(
			array(
				array(
					'id' => 5,
					'attempts' => 2,
					'occurrence_date' => '2030-01-08',
					'state' => 'failed',
				),
			),
			array(1)
		);
		$GLOBALS['wpdb'] = $wpdb;
		$claim = new ReflectionMethod(Jobs::class, 'claim_notification');

		self::assertSame(
			array('occurrence_date' => '2030-01-08', 'id' => 5, 'attempts' => 3),
			$claim->invoke(null, 'week-1', '2030-01-10', 42, array('security'), str_repeat('d', 64))
		);
		self::assertCount(1, $wpdb->queries);
		self::assertStringContainsString('WHERE id = %d AND attempts = %d', $wpdb->queries[0]);
		self::assertStringContainsString("state = 'failed'", $wpdb->queries[0]);
		self::assertStringContainsString('occurrence_date', $wpdb->queries[0]);
		self::assertStringContainsString('attempts < 4', $wpdb->queries[0]);
	}

	public function test_sent_first_batch_does_not_starve_the_twenty_sixth_talk(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the candidate-query regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT, talk_id TEXT, reminder_kind TEXT, state TEXT, attempts INTEGER, sent_at TEXT, updated_at TEXT)');
		$insert = $pdo->prepare('INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name) VALUES (?, ?, ?, ?, ?, ?, ?)');
		for ($index = 1; $index <= 26; $index++) {
			$insert->execute(array(sprintf('talk-%02d', $index), '2030-01-02', 'invited', 'speaker@example.test', '', '', ''));
		}
		$insert->execute(array('talk-27', '2030-01-02', 'planned', 'speaker@example.test', '', '', ''));

		$GLOBALS['wpdb'] = new JobsTestWpdb($pdo);
		$first = $this->dueTalks();
		self::assertCount(25, $first);

		$log = $pdo->prepare("INSERT INTO messages (talk_id, reminder_kind, state, attempts, updated_at) VALUES (?, '1d', 'sent', 1, '2029-01-01 00:00:00')");
		foreach ($first as $talk) {
			$log->execute(array($talk['id']));
		}

		$second = $this->dueTalks();
		self::assertSame(array('talk-26'), array_column($second, 'id'));
	}

	/** An event cancels that weekend's meeting, so the speaker gets no reminder of the talk. */
	public function test_a_talk_on_a_cancelled_weekend_is_not_reminded(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the candidate-query regression test.');
		}
		$pdo = $this->reminderDatabase(array('talk-1'));
		$pdo->exec("UPDATE clm_public_talks SET date = '2030-01-06'");
		$pdo->exec('CREATE TABLE clm_congregation_events (id TEXT, type TEXT, label TEXT, start_date TEXT, end_date TEXT, circuit_overseer_name TEXT, service_talk_title TEXT, closing_song_number INTEGER, public_talk_title TEXT, concluding_talk_title TEXT, weekend_closing_song_number INTEGER, cancels_midweek TEXT, cancels_weekend TEXT)');
		$pdo->exec("INSERT INTO clm_congregation_events (id, type, label, start_date, end_date, cancels_midweek, cancels_weekend) VALUES ('event-1', 'other', 'Hall floor repairs', '2030-01-06', '2030-01-06', '0', '1')");
		$GLOBALS['wpdb'] = new JobsTestWpdb($pdo);
		$recheck         = new ReflectionMethod(Jobs::class, 'current_due_talk');
		$due             = static function () use ($recheck): ?string {
			\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
			return $recheck->invoke(null, 'clm_public_talks', 'talk-1', array('7d' => '2030-01-12', '1d' => '2030-01-06'), array('start' => '2000-01-01 00:00:00', 'end' => '2000-01-02 00:00:00'))['id'] ?? null;
		};
		self::assertNull($due());
		$pdo->exec("UPDATE clm_congregation_events SET cancels_midweek = '1', cancels_weekend = '0'");
		self::assertSame('talk-1', $due());
		\CLM\OverseerSuite\Domain\Support_Digests::reset_operational_week_cache();
	}

	public function test_visiting_speakers_are_never_reminded(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the candidate-query regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT, talk_id TEXT, reminder_kind TEXT, state TEXT, attempts INTEGER, sent_at TEXT, updated_at TEXT)');
		$insert = $pdo->prepare('INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, is_local) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
		$insert->execute(array('talk-local', '2030-01-02', 'confirmed', 'local@example.test', '', '', '', 1));
		$insert->execute(array('talk-visiting', '2030-01-02', 'confirmed', 'visitor@example.test', '', '', '', 0));

		$GLOBALS['wpdb'] = new JobsTestWpdb($pdo);
		self::assertSame(array('talk-local'), array_column($this->dueTalks(), 'id'));

		// The recheck before sending refuses a talk that became visiting after it was picked.
		$recheck = new ReflectionMethod(Jobs::class, 'current_due_talk');
		$dates   = array('7d' => '2030-01-08', '1d' => '2030-01-02');
		$window  = array('start' => '2000-01-01 00:00:00', 'end' => '2000-01-02 00:00:00');
		self::assertNull($recheck->invoke(null, 'talks', 'talk-visiting', $dates, $window));
		self::assertSame('talk-local', $recheck->invoke(null, 'talks', 'talk-local', $dates, $window)['id'] ?? null);
	}

	public function test_a_talk_that_waits_to_be_published_is_not_reminded_and_not_marked_as_sent(): void {
		$pdo = $this->reminderDatabase(array('talk-draft', 'talk-chairman-draft'));
		$pdo->exec("UPDATE clm_public_talks SET draft_roles = 'speaker,chairman' WHERE id = 'talk-draft'");
		// Only the chairman was chosen again since: the speaker was told of his talk.
		$pdo->exec("UPDATE clm_public_talks SET draft_roles = 'chairman' WHERE id = 'talk-chairman-draft'");
		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->useSqlitePersistence = true;
		$GLOBALS['wpdb'] = $wpdb;

		$due = new ReflectionMethod(Jobs::class, 'due_talks');
		$rows = $due->invoke(null, 'clm_public_talks', 'clm_message_log', array('1d' => '2030-01-02', '7d' => '2030-01-08'), $this->sentWindow(), 25);
		self::assertSame(array('talk-chairman-draft'), array_column($rows, 'id'));

		// Also when it is chosen again after the list was read: the talk is read once more under its lock.
		$this->processTalkCandidate('talk-draft');
		self::assertSame(array(), $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM clm_message_log')->fetchColumn());
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-draft'")->fetchColumn());

		// Published in time, it goes out as usual.
		$pdo->exec("UPDATE clm_public_talks SET draft_roles = '' WHERE id = 'talk-draft'");
		$this->processTalkCandidate('talk-draft');
		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertNotNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-draft'")->fetchColumn());
	}

	public function test_unattempted_talk_is_prioritized_over_retryable_unaddressable_batch(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the candidate-query regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT, talk_id TEXT, reminder_kind TEXT, state TEXT, attempts INTEGER, sent_at TEXT, updated_at TEXT)');
		$insert = $pdo->prepare('INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name) VALUES (?, ?, ?, ?, ?, ?, ?)');
		for ($index = 1; $index <= 26; $index++) {
			$insert->execute(array(sprintf('talk-%02d', $index), '2030-01-02', 'invited', 'speaker@example.test', '', '', ''));
		}

		$GLOBALS['wpdb'] = new JobsTestWpdb($pdo);
		$first = $this->dueTalks();
		self::assertCount(25, $first);

		$log = $pdo->prepare("INSERT INTO messages (talk_id, reminder_kind, state, attempts, updated_at) VALUES (?, '1d', 'failed', 1, '2020-01-01 00:00:00')");
		foreach ($first as $talk) {
			$log->execute(array($talk['id']));
		}

		$second = $this->dueTalks();
		self::assertCount(25, $second);
		self::assertSame('talk-26', $second[0]['id']);
	}

	public function test_stale_sending_is_not_retryable_but_explicit_failure_is(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the retry-state regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT, talk_id TEXT, reminder_kind TEXT, state TEXT, attempts INTEGER, sent_at TEXT, updated_at TEXT)');
		$pdo->exec("INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES ('talk-sending', '2030-01-02', 'invited', 'speaker@example.test', '', '', '', NULL, NULL)");
		$pdo->exec("INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES ('talk-failed', '2030-01-02', 'invited', 'speaker@example.test', '', '', '', NULL, NULL)");
		$pdo->exec("INSERT INTO messages (talk_id, reminder_kind, state, attempts, updated_at) VALUES ('talk-sending', '1d', 'sending', 1, '2020-01-01 00:00:00')");
		$pdo->exec("INSERT INTO messages (talk_id, reminder_kind, state, attempts, updated_at) VALUES ('talk-failed', '1d', 'failed', 1, '2020-01-01 00:00:00')");
		$GLOBALS['wpdb'] = new JobsTestWpdb($pdo);

		self::assertSame(array('talk-failed'), array_column($this->dueTalks(), 'id'));
	}

	public function test_imported_reminder_timestamps_suppress_only_the_matching_window(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the imported-reminder regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT, talk_id TEXT, reminder_kind TEXT, state TEXT, attempts INTEGER, sent_at TEXT, updated_at TEXT)');
		$insert = $pdo->prepare('INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
		$insert->execute(array('talk-1d-sent', '2030-01-02', 'invited', 'speaker@example.test', '', '', '', null, '2029-12-31 10:00:00'));
		$insert->execute(array('talk-1d-unsent', '2030-01-02', 'invited', 'speaker@example.test', '', '', '', '2029-12-25 10:00:00', null));
		$insert->execute(array('talk-7d-sent', '2030-01-08', 'confirmed', 'speaker@example.test', '', '', '', '2029-12-25 10:00:00', null));
		$insert->execute(array('talk-7d-unsent', '2030-01-08', 'confirmed', 'speaker@example.test', '', '', '', null, '2029-12-31 10:00:00'));
		$GLOBALS['wpdb'] = new JobsTestWpdb($pdo);

		self::assertSame(
			array('talk-1d-unsent', 'talk-7d-unsent'),
			array_column($this->dueTalks(), 'id')
		);
	}

	public function test_lead_day_change_cannot_reclassify_a_same_day_delivery(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-idempotency regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT, talk_id TEXT, reminder_kind TEXT, state TEXT, attempts INTEGER, sent_at TEXT, updated_at TEXT)');
		$pdo->exec("INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES ('already-sent-as-far', '2030-01-02', 'invited', 'speaker@example.test', '', '', '', '2030-01-01 08:00:00', NULL)");
		$pdo->exec("INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES ('still-due', '2030-01-02', 'invited', 'speaker@example.test', '', '', '', NULL, NULL)");
		$GLOBALS['wpdb'] = new JobsTestWpdb($pdo);

		self::assertSame(array('still-due'), array_column($this->dueTalks(), 'id'));
	}

	public function test_sent_log_blocks_same_day_reclassification_when_talk_stamp_failed(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-idempotency regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec("INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES ('talk-locked', '2030-01-02', 'invited', 'current@example.test', '', '', '', NULL, NULL)");
		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->existingSentReminderId = 'prior-delivery';
		$GLOBALS['wpdb'] = $wpdb;
		$process = new ReflectionMethod(Jobs::class, 'process_talk_candidate');

		$process->invoke(
			null,
			'talk-locked',
			'talks',
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow()
		);

		self::assertSame(array('lock_acquired', 'talk_revalidated', 'lock_released'), $GLOBALS['clm_test_reminder_events']);
		self::assertSame(array(), $GLOBALS['clm_test_wp_mail']['calls']);
	}

	public function test_due_talk_list_database_error_fails_closed(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-read regression test.');
		}
		$wpdb = new JobsTestWpdb(new PDO('sqlite::memory:'));
		$wpdb->failCandidateList = true;
		$GLOBALS['wpdb'] = $wpdb;

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('reminder_candidate_list_failed');
		$this->dueTalks();
	}

	public function test_current_talk_database_error_fails_closed(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-read regression test.');
		}
		$wpdb = new JobsTestWpdb(new PDO('sqlite::memory:'));
		$wpdb->failCurrentCandidate = true;
		$GLOBALS['wpdb'] = $wpdb;
		$current = new ReflectionMethod(Jobs::class, 'current_due_talk');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('reminder_candidate_read_failed');
		$current->invoke(
			null,
			'talks',
			'talk-1',
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow()
		);
	}

	public function test_sender_releases_talk_lock_before_wp_mail_and_reacquires_for_state_finish(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-coordination regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec("INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES ('talk-locked', '2030-01-02', 'invited', 'current@example.test', '', '', '', NULL, NULL)");
		$wpdb = new JobsTestWpdb($pdo);
		$GLOBALS['wpdb'] = $wpdb;
		$process = new ReflectionMethod(Jobs::class, 'process_talk_candidate');

		$process->invoke(
			null,
			'talk-locked',
			'talks',
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow()
		);

		self::assertSame(
			array('lock_acquired', 'talk_revalidated', 'message_claimed', 'lock_released', 'wp_mail', 'lock_acquired', 'message_finished', 'talk_timestamped', 'lock_released'),
			$GLOBALS['clm_test_reminder_events']
		);
		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame('current@example.test', $GLOBALS['clm_test_wp_mail']['calls'][0]['to']);
		self::assertSame('Schedule reminder', $GLOBALS['clm_test_wp_mail']['calls'][0]['subject']);
		self::assertStringNotContainsString('current@example.test', $GLOBALS['clm_test_wp_mail']['calls'][0]['message']);
		self::assertStringNotContainsString('talk-locked', $GLOBALS['clm_test_wp_mail']['calls'][0]['message']);
		self::assertStringNotContainsString('http', $GLOBALS['clm_test_wp_mail']['calls'][0]['message']);
	}

	public function test_talk_reminder_does_not_hold_lock_during_wp_mail_and_allows_concurrent_mutations(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-coordination regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec("INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES ('talk-locked', '2030-01-02', 'invited', 'current@example.test', '', '', '', NULL, NULL)");
		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->enforceMutex = true;
		$GLOBALS['wpdb'] = $wpdb;

		$heldDuringMail = array('sentinel' => true);
		$activeLocksDuringMail = array('sentinel');
		$concurrentLockSucceeded = false;

		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use (
			$wpdb,
			&$heldDuringMail,
			&$activeLocksDuringMail,
			&$concurrentLockSucceeded
		): void {
			$heldProp = new ReflectionProperty(\CLM\OverseerSuite\Talk_Reminder_Lock::class, 'held');
			$heldDuringMail = $heldProp->getValue(null);
			$activeLocksDuringMail = array_keys($wpdb->activeLocks);
			$concurrentLockSucceeded = \CLM\OverseerSuite\Talk_Reminder_Lock::with(
				'talk-locked',
				static fn(): bool => true
			);
		};

		$process = new ReflectionMethod(Jobs::class, 'process_talk_candidate');
		$process->invoke(
			null,
			'talk-locked',
			'talks',
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow()
		);

		self::assertSame(array(), $heldDuringMail);
		self::assertSame(array(), $activeLocksDuringMail);
		self::assertTrue($concurrentLockSucceeded);
	}

	public function test_talk_reminder_skips_timestamp_when_claim_row_is_deleted_or_quarantined_during_wp_mail(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-coordination regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE clm_public_talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, updated_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec('CREATE TABLE clm_message_log (id INTEGER PRIMARY KEY AUTOINCREMENT, talk_id TEXT, reminder_kind TEXT, state TEXT, attempts INTEGER, sent_at TEXT, last_error_code TEXT, created_at TEXT, updated_at TEXT)');
		$pdo->exec("INSERT INTO clm_public_talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at, updated_at) VALUES ('talk-deleted-claim', '2030-01-02', 'invited', 'current@example.test', '', '', '', NULL, NULL, '2030-01-01 00:00:00')");
		$pdo->exec("INSERT INTO clm_public_talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at, updated_at) VALUES ('talk-quarantined', '2030-01-02', 'invited', 'current@example.test', '', '', '', NULL, NULL, '2030-01-01 00:00:00')");
		$pdo->exec("INSERT INTO clm_public_talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at, updated_at) VALUES ('talk-rescheduled', '2030-01-02', 'invited', 'current@example.test', '', '', '', NULL, NULL, '2030-01-01 00:00:00')");

		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->useSqlitePersistence = true;
		$GLOBALS['wpdb'] = $wpdb;
		$process = new ReflectionMethod(Jobs::class, 'process_talk_candidate');

		// Case 1: clm_message_log row deleted during wp_mail() (e.g., Public_Talks::delete_reminder_state()).
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($pdo): void {
			$pdo->exec("DELETE FROM clm_message_log WHERE talk_id = 'talk-deleted-claim'");
		};
		$process->invoke(
			null,
			'talk-deleted-claim',
			'clm_public_talks',
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow()
		);
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-deleted-claim'")->fetchColumn());
		self::assertFalse($this->finishMessage('talk-deleted-claim', '1d', true, null, '2030-01-02'));

		// Case 2: clm_message_log row quarantined to manual_review during wp_mail().
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($pdo): void {
			$pdo->exec("UPDATE clm_message_log SET state = 'manual_review', last_error_code = 'delivery_outcome_unknown' WHERE talk_id = 'talk-quarantined'");
		};
		$process->invoke(
			null,
			'talk-quarantined',
			'clm_public_talks',
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow()
		);
		$quarantinedLog = $pdo->query("SELECT state, last_error_code FROM clm_message_log WHERE talk_id = 'talk-quarantined'")->fetch(PDO::FETCH_ASSOC);
		self::assertSame(array('state' => 'manual_review', 'last_error_code' => 'delivery_outcome_unknown'), $quarantinedLog);
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-quarantined'")->fetchColumn());
		$quarantinedId = (int) $pdo->query("SELECT id FROM clm_message_log WHERE talk_id = 'talk-quarantined'")->fetchColumn();
		self::assertFalse($this->finishMessage('talk-quarantined', '1d', true, null, '2030-01-02', array('id' => $quarantinedId, 'attempts' => 1)));

		// Case 3: clm_public_talks.date changed during wp_mail() even if claim row still exists.
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($pdo): void {
			$pdo->exec("UPDATE clm_public_talks SET date = '2030-01-16' WHERE id = 'talk-rescheduled'");
		};
		$process->invoke(
			null,
			'talk-rescheduled',
			'clm_public_talks',
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow()
		);
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-rescheduled'")->fetchColumn());
	}

	public function test_unavailable_talk_email_finalizes_in_claim_phase_without_wp_mail(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-coordination regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec("INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES ('talk-no-email', '2030-01-02', 'invited', '', '', '', '', NULL, NULL)");
		$wpdb = new JobsTestWpdb($pdo);
		$GLOBALS['wpdb'] = $wpdb;
		$process = new ReflectionMethod(Jobs::class, 'process_talk_candidate');

		$process->invoke(
			null,
			'talk-no-email',
			'talks',
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow()
		);

		self::assertSame(array(), $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame(
			array('lock_acquired', 'talk_revalidated', 'message_claimed', 'message_finished', 'lock_released'),
			$GLOBALS['clm_test_reminder_events']
		);
	}

	public function test_no_advisory_lock_is_held_while_wp_mail_runs(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the lock-ordering test.');
		}

		// The order of lock, unlock and mail events is checked, not how long
		// anything took, so a slow or busy machine cannot change the result.

		// 1. Support digest. Another request takes both locks while the mail call runs.
		$digestWpdb = $this->supportDigestWpdbWithRecipient();
		$digestWpdb->enforceMutex = true;

		$locksHeldDuringDigestMail = array('sentinel');
		$concurrentDuringDigest = false;
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($digestWpdb, &$locksHeldDuringDigestMail, &$concurrentDuringDigest): void {
			$GLOBALS['clm_test_reminder_events'][] = 'mail_callback_started';
			$locksHeldDuringDigestMail = array_keys($digestWpdb->activeLocks);
			$concurrentDuringDigest = \CLM\OverseerSuite\Access::with_provisioning_lock(
				static fn(): bool => \CLM\OverseerSuite\Support_Digest_Lock::with(static fn(): bool => true)
			);
			$GLOBALS['clm_test_reminder_events'][] = 'mail_callback_finished';
		};

		Jobs::send_due_support_digest();

		self::assertSame(array(), $locksHeldDuringDigestMail);
		self::assertTrue($concurrentDuringDigest);
		self::assertSame(
			array(
				'access_lock_acquired',
				'digest_lock_acquired',
				'digest_lock_released',
				'access_lock_released',
				'wp_mail',
				'mail_callback_started',
				'access_lock_acquired',
				'digest_lock_acquired',
				'digest_lock_released',
				'access_lock_released',
				'mail_callback_finished',
				'digest_lock_acquired',
				'notification_finished',
				'digest_lock_released',
			),
			$GLOBALS['clm_test_reminder_events']
		);
		$this->assertNoLockHeldWhileMailRuns($GLOBALS['clm_test_reminder_events']);

		// 2. Talk reminder. A talk mutation takes the talk lock while the mail call runs.
		$GLOBALS['clm_test_reminder_events'] = array();
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec("INSERT INTO talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at) VALUES ('talk-order', '2030-01-02', 'invited', 'current@example.test', '', '', '', NULL, NULL)");
		$talkWpdb = new JobsTestWpdb($pdo);
		$talkWpdb->enforceMutex = true;
		$GLOBALS['wpdb'] = $talkWpdb;

		$locksHeldDuringTalkMail = array('sentinel');
		$concurrentDuringTalk = false;
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($talkWpdb, &$locksHeldDuringTalkMail, &$concurrentDuringTalk): void {
			$GLOBALS['clm_test_reminder_events'][] = 'mail_callback_started';
			$locksHeldDuringTalkMail = array_keys($talkWpdb->activeLocks);
			$concurrentDuringTalk = \CLM\OverseerSuite\Talk_Reminder_Lock::with('talk-order', static fn(): bool => true);
			$GLOBALS['clm_test_reminder_events'][] = 'mail_callback_finished';
		};

		$this->processTalkCandidate('talk-order', 'talks');

		self::assertSame(array(), $locksHeldDuringTalkMail);
		self::assertTrue($concurrentDuringTalk);
		self::assertSame(
			array(
				'lock_acquired',
				'talk_revalidated',
				'message_claimed',
				'lock_released',
				'wp_mail',
				'mail_callback_started',
				'lock_acquired',
				'lock_released',
				'mail_callback_finished',
				'lock_acquired',
				'message_finished',
				'talk_timestamped',
				'lock_released',
			),
			$GLOBALS['clm_test_reminder_events']
		);
		$this->assertNoLockHeldWhileMailRuns($GLOBALS['clm_test_reminder_events']);
	}

	public function test_support_digest_outcome_is_stored_without_the_lock_when_it_stays_busy_after_wp_mail(): void {
		$wpdb = $this->supportDigestWpdbWithRecipient();
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($wpdb): void {
			// A long write takes the digest lock during the SMTP call and keeps it.
			$wpdb->refuseDigestLocks = 99;
		};

		Jobs::send_due_support_digest();

		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame('sent', $wpdb->notificationRows[0]['state']);
		self::assertNull($wpdb->notificationRows[0]['last_error_code']);
		self::assertSame(
			array(
				'access_lock_acquired',
				'digest_lock_acquired',
				'digest_lock_released',
				'access_lock_released',
				'wp_mail',
				'digest_lock_refused',
				'digest_lock_refused',
				'digest_lock_refused',
				'notification_finished',
			),
			$GLOBALS['clm_test_reminder_events']
		);
		self::assertSame(
			array('support.digest_finalized_without_lock', 'support.digest_accepted'),
			$this->auditActions($wpdb->audits)
		);
		self::assertSame('{"error_code":"finalize_lock_unavailable"}', $wpdb->audits[0]['metadata']);
		self::assertSame('failure', $wpdb->audits[0]['outcome']);
	}

	public function test_support_digest_transport_failure_is_stored_without_the_lock_so_its_retry_stays_possible(): void {
		$wpdb = $this->supportDigestWpdbWithRecipient();
		$GLOBALS['clm_test_wp_mail']['result'] = false;
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($wpdb): void {
			$wpdb->refuseDigestLocks = 99;
		};

		Jobs::send_due_support_digest();

		// 'failed' is the only state a later run may claim again; a row left in
		// 'sending' would end in manual review and the digest would never go out.
		self::assertSame('failed', $wpdb->notificationRows[0]['state']);
		self::assertSame('wp_mail_returned_false', $wpdb->notificationRows[0]['last_error_code']);
		self::assertSame(
			array('support.digest_finalized_without_lock', 'support.digest_failed'),
			$this->auditActions($wpdb->audits)
		);
	}

	public function test_support_digest_finalize_retries_a_briefly_busy_lock_and_then_finishes_under_it(): void {
		$wpdb = $this->supportDigestWpdbWithRecipient();
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($wpdb): void {
			$wpdb->refuseDigestLocks = 2;
		};

		Jobs::send_due_support_digest();

		self::assertSame('sent', $wpdb->notificationRows[0]['state']);
		self::assertSame(
			array(
				'wp_mail',
				'digest_lock_refused',
				'digest_lock_refused',
				'digest_lock_acquired',
				'notification_finished',
				'digest_lock_released',
			),
			array_slice($GLOBALS['clm_test_reminder_events'], 4)
		);
		self::assertSame(array('support.digest_accepted'), $this->auditActions($wpdb->audits));
	}

	public function test_support_digest_outcome_never_lands_on_a_row_this_worker_did_not_claim(): void {
		// Case 1: the claimed row is gone and another row for the same week and
		// date is being sent by a different worker.
		$wpdb = $this->supportDigestWpdbWithRecipient();
		$GLOBALS['clm_test_wp_mail']['result'] = false;
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($wpdb): void {
			$wpdb->notificationRows[0]['id'] = 999;
		};

		Jobs::send_due_support_digest();

		self::assertSame('sending', $wpdb->notificationRows[0]['state']);
		self::assertSame(array(), $wpdb->notificationUpdates);
		self::assertSame(array('support.digest_state_failed'), $this->auditActions($wpdb->audits));

		// Case 2: the same row, but a later attempt owns it now.
		$wpdb = $this->supportDigestWpdbWithRecipient();
		$GLOBALS['clm_test_wp_mail']['calls'] = array();
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($wpdb): void {
			$wpdb->notificationRows[0]['attempts'] = 2;
		};

		Jobs::send_due_support_digest();

		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame('sending', $wpdb->notificationRows[0]['state']);
		self::assertSame(2, $wpdb->notificationRows[0]['attempts']);
		self::assertSame(array(), $wpdb->notificationUpdates);
	}

	public function test_support_digest_retry_claim_finalizes_its_own_attempt(): void {
		$wpdb = $this->supportDigestWpdbWithRecipient();
		$GLOBALS['clm_test_wp_mail']['result'] = false;
		Jobs::send_due_support_digest();
		self::assertSame('failed', $wpdb->notificationRows[0]['state']);
		self::assertSame(1, $wpdb->notificationRows[0]['attempts']);

		$GLOBALS['clm_test_wp_mail']['result'] = true;
		Jobs::send_due_support_digest();

		self::assertCount(2, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertSame('sent', $wpdb->notificationRows[0]['state']);
		self::assertSame(2, $wpdb->notificationRows[0]['attempts']);
		self::assertSame($wpdb->notificationRows[0]['id'], $wpdb->notificationWhere[1]['id']);
		self::assertSame(2, $wpdb->notificationWhere[1]['attempts']);
	}

	public function test_talk_reminder_outcome_is_stored_without_the_lock_when_it_stays_busy_after_wp_mail(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-coordination regression test.');
		}

		$pdo = $this->reminderDatabase(array('talk-busy-sent', 'talk-busy-failed', 'talk-busy-once'));
		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->useSqlitePersistence = true;
		$GLOBALS['wpdb'] = $wpdb;

		// Case 1: the mail was accepted and a talk mutation keeps the lock.
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($wpdb): void {
			$wpdb->lockAvailable = false;
		};
		$this->processTalkCandidate('talk-busy-sent');

		self::assertSame(
			array('lock_acquired', 'talk_revalidated', 'message_claimed', 'lock_released', 'wp_mail', 'lock_refused', 'lock_refused', 'lock_refused', 'message_finished', 'talk_timestamped'),
			$GLOBALS['clm_test_reminder_events']
		);
		self::assertSame('sent', $pdo->query("SELECT state FROM clm_message_log WHERE talk_id = 'talk-busy-sent'")->fetchColumn());
		self::assertNotNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-busy-sent'")->fetchColumn());
		self::assertSame(
			array('talk.reminder_finalized_without_lock', 'talk.reminder_accepted'),
			$this->auditActions($wpdb->audits)
		);
		self::assertSame('{"kind":"1d","error_code":"finalize_lock_unavailable"}', $wpdb->audits[0]['metadata']);

		// Case 2: an explicit transport failure is stored too, so it can be retried.
		$wpdb->lockAvailable = true;
		$wpdb->audits = array();
		$GLOBALS['clm_test_wp_mail']['result'] = false;
		$this->processTalkCandidate('talk-busy-failed');

		self::assertSame(
			array('state' => 'failed', 'last_error_code' => 'wp_mail_returned_false'),
			$pdo->query("SELECT state, last_error_code FROM clm_message_log WHERE talk_id = 'talk-busy-failed'")->fetch(PDO::FETCH_ASSOC)
		);
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-busy-failed'")->fetchColumn());
		self::assertSame(
			array('talk.reminder_finalized_without_lock', 'talk.reminder_failed'),
			$this->auditActions($wpdb->audits)
		);

		// Case 3: the lock is busy once and free on the second try.
		$wpdb->lockAvailable = true;
		$wpdb->audits = array();
		$GLOBALS['clm_test_reminder_events'] = array();
		$GLOBALS['clm_test_wp_mail']['result'] = true;
		$refusals = 0;
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($wpdb): void {
			$wpdb->lockAvailable = false;
		};
		$wpdb->onLockRefused = static function () use ($wpdb, &$refusals): void {
			++$refusals;
			$wpdb->lockAvailable = true;
		};
		$this->processTalkCandidate('talk-busy-once');

		self::assertSame(1, $refusals);
		self::assertSame(
			array('lock_acquired', 'talk_revalidated', 'message_claimed', 'lock_released', 'wp_mail', 'lock_refused', 'lock_acquired', 'message_finished', 'talk_timestamped', 'lock_released'),
			$GLOBALS['clm_test_reminder_events']
		);
		self::assertSame(array('talk.reminder_accepted'), $this->auditActions($wpdb->audits));
	}

	public function test_talk_reminder_outcome_never_lands_on_a_row_created_again_during_wp_mail(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-coordination regression test.');
		}

		$pdo = $this->reminderDatabase(array('talk-new-speaker-failed', 'talk-new-speaker-sent', 'talk-later-attempt'));
		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->useSqlitePersistence = true;
		$GLOBALS['wpdb'] = $wpdb;

		// A speaker change deletes the reminder row; an overlapping run then
		// claims a new row for the new speaker while the first mail is in SMTP.
		$recreate = static function (string $talkId) use ($pdo): Closure {
			return static function () use ($pdo, $talkId): void {
				$pdo->exec("DELETE FROM clm_message_log WHERE talk_id = '{$talkId}'");
				$pdo->exec("INSERT INTO clm_message_log (talk_id, reminder_kind, state, attempts, created_at, updated_at) VALUES ('{$talkId}', '1d', 'sending', 1, '2030-01-01 12:00:00', '2030-01-01 12:00:00')");
			};
		};

		// Case 1: the older worker's mail fails. The new speaker's row must not
		// be marked failed, or the new speaker would be mailed a second time.
		$GLOBALS['clm_test_wp_mail']['result'] = false;
		$GLOBALS['clm_test_wp_mail']['on_call'] = $recreate('talk-new-speaker-failed');
		$this->processTalkCandidate('talk-new-speaker-failed');

		self::assertSame(
			array('state' => 'sending', 'last_error_code' => null),
			$pdo->query("SELECT state, last_error_code FROM clm_message_log WHERE talk_id = 'talk-new-speaker-failed'")->fetch(PDO::FETCH_ASSOC)
		);
		self::assertSame(array('talk.reminder_state_failed'), $this->auditActions($wpdb->audits));

		// Case 2: the older worker's mail is accepted. The new row stays with
		// its own worker and the talk is not stamped for the old speaker's mail.
		$wpdb->audits = array();
		$GLOBALS['clm_test_wp_mail']['result'] = true;
		$GLOBALS['clm_test_wp_mail']['on_call'] = $recreate('talk-new-speaker-sent');
		$this->processTalkCandidate('talk-new-speaker-sent');

		self::assertSame('sending', $pdo->query("SELECT state FROM clm_message_log WHERE talk_id = 'talk-new-speaker-sent'")->fetchColumn());
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-new-speaker-sent'")->fetchColumn());
		self::assertSame(array('talk.reminder_state_failed'), $this->auditActions($wpdb->audits));

		// Case 3: the same row, but a later attempt owns it now.
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use ($pdo): void {
			$pdo->exec("UPDATE clm_message_log SET attempts = 2 WHERE talk_id = 'talk-later-attempt'");
		};
		$this->processTalkCandidate('talk-later-attempt');

		self::assertSame('sending', $pdo->query("SELECT state FROM clm_message_log WHERE talk_id = 'talk-later-attempt'")->fetchColumn());
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-later-attempt'")->fetchColumn());
	}

	public function test_talk_is_not_stamped_when_the_claimed_row_is_deleted_between_the_two_finalize_writes(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-coordination regression test.');
		}

		$pdo = $this->reminderDatabase(array('talk-reset-midway'));
		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->useSqlitePersistence = true;
		$GLOBALS['wpdb'] = $wpdb;
		// Without the lock a speaker change can land between the two writes.
		$wpdb->beforeTalkStamp = static function () use ($pdo): void {
			$pdo->exec("DELETE FROM clm_message_log WHERE talk_id = 'talk-reset-midway'");
		};

		$this->processTalkCandidate('talk-reset-midway');

		self::assertCount(1, $GLOBALS['clm_test_wp_mail']['calls']);
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-reset-midway'")->fetchColumn());
	}

	public function test_message_claim_returns_the_row_id_and_attempt_it_claimed(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-claim regression test.');
		}

		$pdo = $this->reminderDatabase(array('talk-first', 'talk-retry'));
		$pdo->exec("INSERT INTO clm_message_log (talk_id, reminder_kind, state, attempts, created_at, updated_at) VALUES ('talk-other', '1d', 'sent', 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
		$pdo->exec("INSERT INTO clm_message_log (talk_id, reminder_kind, state, attempts, created_at, updated_at) VALUES ('talk-retry', '1d', 'failed', 2, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->useSqlitePersistence = true;
		$GLOBALS['wpdb'] = $wpdb;
		$claim = new ReflectionMethod(Jobs::class, 'claim_message');

		// A new row: its own id, first attempt.
		$first = $claim->invoke(null, 'talk-first', '1d', $this->sentWindow());
		self::assertSame(
			array('id' => (int) $pdo->query("SELECT id FROM clm_message_log WHERE talk_id = 'talk-first'")->fetchColumn(), 'attempts' => 1),
			$first
		);
		self::assertSame(3, $first['id']);

		// A second claim of the row that is still being sent gets nothing.
		self::assertNull($claim->invoke(null, 'talk-first', '1d', $this->sentWindow()));

		// A retry of an explicit failure: the same row, the next attempt.
		self::assertSame(array('id' => 2, 'attempts' => 3), $claim->invoke(null, 'talk-retry', '1d', $this->sentWindow()));
		self::assertSame(
			array('state' => 'sending', 'attempts' => 3),
			$pdo->query("SELECT state, attempts FROM clm_message_log WHERE talk_id = 'talk-retry'")->fetch(PDO::FETCH_ASSOC)
		);

		// The outcome is stored only for that row and attempt.
		self::assertFalse($this->finishMessage('talk-retry', '1d', true, null, '2030-01-02', array('id' => 2, 'attempts' => 2)));
		self::assertFalse($this->finishMessage('talk-retry', '1d', true, null, '2030-01-02', array('id' => 3, 'attempts' => 3)));
		self::assertTrue($this->finishMessage('talk-retry', '1d', true, null, '2030-01-02', array('id' => 2, 'attempts' => 3)));
		self::assertNotNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-retry'")->fetchColumn());
		self::assertSame('sending', $pdo->query("SELECT state FROM clm_message_log WHERE talk_id = 'talk-first'")->fetchColumn());
	}

	public function test_sender_fails_closed_before_read_or_mail_when_talk_lock_is_unavailable(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-coordination regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->lockAvailable = false;
		$GLOBALS['wpdb'] = $wpdb;
		$process = new ReflectionMethod(Jobs::class, 'process_talk_candidate');

		try {
			$process->invoke(
				null,
				'talk-locked',
				'talks',
				array('1d' => '2030-01-02', '7d' => '2030-01-08'),
				$this->sentWindow()
			);
			self::fail('An unavailable talk lock must stop reminder processing.');
		} catch (RuntimeException $error) {
			self::assertSame('The public-talk coordination lock is unavailable.', $error->getMessage());
		}

		self::assertSame(array('lock_refused'), $GLOBALS['clm_test_reminder_events']);
		self::assertSame(array(), $GLOBALS['clm_test_wp_mail']['calls']);
	}

	public function test_talk_lock_is_request_reentrant_without_double_acquire_or_release(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-coordination regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$GLOBALS['wpdb'] = new JobsTestWpdb($pdo);

		\CLM\OverseerSuite\Talk_Reminder_Lock::with(
			'talk-nested',
			static function (): void {
				\CLM\OverseerSuite\Talk_Reminder_Lock::with(
					'talk-nested',
					static function (): void {
						$GLOBALS['clm_test_reminder_events'][] = 'nested_work';
					}
				);
			}
		);

		self::assertSame(array('lock_acquired', 'nested_work', 'lock_released'), $GLOBALS['clm_test_reminder_events']);
	}

	public function test_stale_sending_is_quarantined_for_manual_review(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the manual-review regression test.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT, talk_id TEXT, reminder_kind TEXT, state TEXT, attempts INTEGER, last_error_code TEXT, updated_at TEXT)');
		$pdo->exec("INSERT INTO messages (talk_id, reminder_kind, state, attempts, updated_at) VALUES ('talk-ambiguous', '1d', 'sending', 1, '2020-01-01 00:00:00')");
		$GLOBALS['wpdb'] = new JobsTestWpdb($pdo);
		$quarantine = new ReflectionMethod(Jobs::class, 'quarantine_stale_sending');

		self::assertSame(1, $quarantine->invoke(null, 'messages'));
		$row = $pdo->query("SELECT state, last_error_code FROM messages WHERE talk_id = 'talk-ambiguous'")->fetch(PDO::FETCH_ASSOC);
		self::assertSame(array('state' => 'manual_review', 'last_error_code' => 'delivery_outcome_unknown'), $row);
	}

	public function test_stale_sending_is_quarantined_while_talk_reminders_are_disabled(): void {
		$wpdb = new JobsCleanupWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		Jobs::send_due_talk_reminders();

		self::assertCount(1, $wpdb->queries);
		self::assertStringContainsString('UPDATE wp_clm_message_log', $wpdb->queries[0]);
		self::assertStringContainsString("SET state = 'manual_review'", $wpdb->queries[0]);
		self::assertStringContainsString("WHERE state = 'sending'", $wpdb->queries[0]);
		self::assertStringContainsString('ORDER BY updated_at,id', $wpdb->queries[0]);
		self::assertStringContainsString('LIMIT 5000', $wpdb->queries[0]);
		self::assertSame(array(), $GLOBALS['clm_test_wp_mail']['calls']);
	}

	public function test_stale_sending_quarantine_failure_propagates_to_job_health_boundary(): void {
		$wpdb = new JobsCleanupWpdb();
		$wpdb->failWritesRemaining = 1;
		$GLOBALS['wpdb'] = $wpdb;
		$quarantine = new ReflectionMethod(Jobs::class, 'quarantine_stale_sending');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('reminder_quarantine_failed');
		$quarantine->invoke(null, 'wp_clm_message_log');
	}

	public function test_hourly_job_runs_web_push_after_pre_push_maintenance_and_before_smtp_tasks(): void {
		$method = new ReflectionMethod(Jobs::class, 'run_hourly');
		$lines = file((string) $method->getFileName());
		self::assertIsArray($lines);
		$source = implode(
			'',
			array_slice(
				$lines,
				$method->getStartLine() - 1,
				$method->getEndLine() - $method->getStartLine() + 1
			)
		);

		preg_match_all("/'([a-z_]+)'\\s*=>/", $source, $matches);
		$tasks = $matches[1];

		self::assertSame(
			array(
				'public_session_cleanup',
				'mobile_cleanup',
				'territory_reminders',
				'schedule_drafts',
				'request_notices',
				'public_witnessing',
				'field_service_turns',
				'web_push_reminders',
				'support_digest',
				'talk_reminders',
			),
			$tasks
		);
	}

	public function test_talk_reminders_stop_when_batch_budget_expires_and_resume_on_next_run(): void {
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite is required for the reminder-budget regression test.');
		}

		$pdo = $this->reminderDatabase(array('talk-1', 'talk-2', 'talk-3', 'talk-4'));
		$wpdb = new JobsTestWpdb($pdo);
		$wpdb->useSqlitePersistence = true;
		$GLOBALS['wpdb'] = $wpdb;

		$clock = 1000.0;
		Jobs::set_clock_for_tests(
			static function () use (&$clock): float {
				return $clock;
			}
		);
		// Two mails consume the 20-second budget so the remaining talks wait for the next hourly pass.
		$GLOBALS['clm_test_wp_mail']['on_call'] = static function () use (&$clock): void {
			$clock += (float) (Jobs::TALK_REMINDER_BATCH_BUDGET / 2);
		};

		Jobs::send_due_talk_reminders(25);

		self::assertCount(2, $GLOBALS['clm_test_wp_mail']['calls']);
		$firstPassLogs = $pdo->query('SELECT talk_id, state FROM clm_message_log ORDER BY talk_id ASC')->fetchAll(PDO::FETCH_ASSOC);
		self::assertSame(
			array(
				array('talk_id' => 'talk-1', 'state' => 'sent'),
				array('talk_id' => 'talk-2', 'state' => 'sent'),
			),
			$firstPassLogs
		);
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-3'")->fetchColumn());
		self::assertNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-4'")->fetchColumn());

		// The next hourly pass resumes from the unclaimed talks without re-sending the first two.
		Jobs::send_due_talk_reminders(25);

		self::assertCount(4, $GLOBALS['clm_test_wp_mail']['calls']);
		$secondPassLogs = $pdo->query('SELECT talk_id, state FROM clm_message_log ORDER BY talk_id ASC')->fetchAll(PDO::FETCH_ASSOC);
		self::assertSame(
			array(
				array('talk_id' => 'talk-1', 'state' => 'sent'),
				array('talk_id' => 'talk-2', 'state' => 'sent'),
				array('talk_id' => 'talk-3', 'state' => 'sent'),
				array('talk_id' => 'talk-4', 'state' => 'sent'),
			),
			$secondPassLogs
		);
		self::assertNotNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-3'")->fetchColumn());
		self::assertNotNull($pdo->query("SELECT reminded1_at FROM clm_public_talks WHERE id = 'talk-4'")->fetchColumn());
	}

	/** @return array{accepted:bool,error_code:?string} */
	private function deliver(): array {
		$method = new ReflectionMethod(Jobs::class, 'deliver_text_mail');
		return $method->invoke(null, 'speaker@example.test', 'Talk reminder', 'Reminder body');
	}

	/** @return array<int,array<string,mixed>> */
	private function dueTalks(): array {
		$method = new ReflectionMethod(Jobs::class, 'due_talks');
		return $method->invoke(
			null,
			'talks',
			'messages',
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow(),
			25
		);
	}

	/** A due-today support digest database with its recipient, installed as the current $wpdb. */
	private function supportDigestWpdbWithRecipient(): JobsSupportDigestWpdb {
		$GLOBALS['clm_test_now'] = '2030-01-03 12:00:00';
		$user = new WP_User(42, array(), array(
			'clm_access_console' => true,
			'clm_manage_support_roster' => true,
		));
		$user->user_email = 'overseer@example.test';
		$user->display_name = 'Support Overseer';
		$user->user_login = 'support.overseer';
		$GLOBALS['clm_test_users'][42] = $user;
		$wpdb = new JobsSupportDigestWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	/**
	 * An SQLite database with the real table names, one unique reminder row
	 * per talk and kind as in production, and one due talk per given id.
	 *
	 * @param list<string> $talkIds
	 */
	private function reminderDatabase(array $talkIds): PDO {
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("CREATE TABLE clm_public_talks (id TEXT PRIMARY KEY, date TEXT, status TEXT, speaker_email TEXT, speaker_email_encrypted TEXT, speaker_payload_encrypted TEXT, speaker_name TEXT, reminded7_at TEXT, reminded1_at TEXT, updated_at TEXT, is_local INTEGER NOT NULL DEFAULT 1, draft_roles TEXT NOT NULL DEFAULT '')");
		$pdo->exec('CREATE TABLE clm_message_log (id INTEGER PRIMARY KEY AUTOINCREMENT, talk_id TEXT, reminder_kind TEXT, state TEXT, attempts INTEGER, sent_at TEXT, last_error_code TEXT, created_at TEXT, updated_at TEXT, UNIQUE (talk_id, reminder_kind))');
		$insert = $pdo->prepare("INSERT INTO clm_public_talks (id, date, status, speaker_email, speaker_email_encrypted, speaker_payload_encrypted, speaker_name, reminded7_at, reminded1_at, updated_at) VALUES (?, '2030-01-02', 'invited', 'current@example.test', '', '', '', NULL, NULL, '2030-01-01 00:00:00')");
		foreach ($talkIds as $talkId) {
			$insert->execute(array($talkId));
		}
		return $pdo;
	}

	private function processTalkCandidate(string $talkId, string $talksTable = 'clm_public_talks'): void {
		$process = new ReflectionMethod(Jobs::class, 'process_talk_candidate');
		$process->invoke(
			null,
			$talkId,
			$talksTable,
			array('1d' => '2030-01-02', '7d' => '2030-01-08'),
			$this->sentWindow()
		);
	}

	/** @return array{start:string,end:string} */
	private function sentWindow(): array {
		return array(
			'start' => '2030-01-01 00:00:00',
			'end' => '2030-01-02 00:00:00',
		);
	}

	/** @param array{id:int,attempts:int} $claim */
	private function finishMessage(string $talkId, string $kind, bool $sent, ?string $errorCode, string $talkDate = '2030-01-02', array $claim = array('id' => 1, 'attempts' => 1)): bool {
		$method = new ReflectionMethod(Jobs::class, 'finish_message');
		return $method->invoke(null, $talkId, $kind, $sent, $errorCode, $talkDate, $claim);
	}

	/** @param array{id:int,attempts:int} $claim */
	private function finishNotification(string $weekId, string $occurrenceDate, bool $sent, ?string $errorCode, string $contentHash, array $claim = array('id' => 1, 'attempts' => 1)): bool {
		$method = new ReflectionMethod(Jobs::class, 'finish_notification');
		return $method->invoke(null, $weekId, $occurrenceDate, $sent, $errorCode, $contentHash, $claim);
	}

	/**
	 * The audit action names a fake database recorded, in order.
	 *
	 * @param list<array<string,mixed>> $audits
	 * @return list<string>
	 */
	private function auditActions(array $audits): array {
		return array_values(array_map(static fn(array $row): string => (string) ($row['action_name'] ?? ''), $audits));
	}

	/**
	 * Fail when wp_mail() ran while any advisory lock was held.
	 *
	 * @param list<string> $events Lock and mail events in the order they happened.
	 */
	private function assertNoLockHeldWhileMailRuns(array $events): void {
		$held = 0;
		$mailCalls = 0;
		foreach ($events as $event) {
			if (str_ends_with($event, 'lock_acquired')) {
				++$held;
			} elseif (str_ends_with($event, 'lock_released')) {
				--$held;
			} elseif ('wp_mail' === $event) {
				++$mailCalls;
				self::assertSame(0, $held, 'wp_mail() ran while an advisory lock was held.');
			}
		}
		self::assertSame(1, $mailCalls);
		self::assertSame(0, $held);
	}
}

final class JobsTestWpdb {
	public string $prefix = '';
	public string $last_error = '';
	public int $insert_id = 1;
	public bool $lockAvailable = true;
	public bool $enforceMutex = false;
	public bool $useSqlitePersistence = false;
	public bool $failCandidateList = false;
	public bool $failCurrentCandidate = false;
	public ?string $existingSentReminderId = null;
	/** @var array<string,true> */
	public array $activeLocks = array();
	/** Runs after the message row is finalized and before the talk row is stamped. */
	public ?Closure $beforeTalkStamp = null;
	/** Runs each time a lock request is refused. */
	public ?Closure $onLockRefused = null;
	/** @var list<array<string,mixed>> Audit rows written through insert(). */
	public array $audits = array();
	/** @var list<mixed> */
	private array $preparedArgs = array();

	public function __construct(private readonly PDO $pdo) {}

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedArgs = $args;
		$index = 0;
		$result = preg_replace_callback(
			'/%([sdi])/',
			function (array $match) use ($args, &$index): string {
				$value = $args[$index++] ?? null;
				if ('i' === $match[1]) {
					$identifier = (string) $value;
					if (1 !== preg_match('/^[A-Za-z0-9_]+$/', $identifier)) {
						throw new RuntimeException('Unexpected SQL identifier.');
					}
					return $identifier;
				}
				return 'd' === $match[1] ? (string) (int) $value : $this->pdo->quote((string) $value);
			},
			$query
		);
		if (null === $result) {
			throw new RuntimeException('The test query could not be prepared.');
		}
		return $result;
	}

	public function esc_like(string $value): string {
		return $value;
	}

	public function get_var(string $query): mixed {
		if ('SELECT DATABASE()' === $query) {
			return 'jobs_test';
		}
		if (str_contains($query, 'GET_LOCK(')) {
			$name = (string) ($this->preparedArgs[0] ?? 'talk');
			if (! $this->lockAvailable || ($this->enforceMutex && isset($this->activeLocks[$name]))) {
				$GLOBALS['clm_test_reminder_events'][] = 'lock_refused';
				if (null !== $this->onLockRefused) {
					($this->onLockRefused)();
				}
				return '0';
			}
			$this->activeLocks[$name] = true;
			$GLOBALS['clm_test_reminder_events'][] = 'lock_acquired';
			return '1';
		}
		if (str_contains($query, 'RELEASE_LOCK(')) {
			$name = (string) ($this->preparedArgs[0] ?? 'talk');
			unset($this->activeLocks[$name]);
			$GLOBALS['clm_test_reminder_events'][] = 'lock_released';
			return '1';
		}
		if (str_starts_with($query, 'SHOW TABLES LIKE ')) {
			return trim(substr($query, strlen('SHOW TABLES LIKE ')), "'\"");
		}
		if (str_contains($query, 'SELECT setting_value FROM clm_settings')) {
			return 'true';
		}
		if (str_contains($query, 'SELECT id FROM clm_message_log')) {
			return $this->existingSentReminderId;
		}
		$statement = $this->pdo->query($query);
		if (false === $statement) {
			return null;
		}
		return $statement->fetchColumn();
	}

	public function get_row(string $query, string $output): array|null {
		if (ARRAY_A !== $output) {
			throw new RuntimeException('Unexpected output mode.');
		}
		if (str_contains($query, 'SELECT id, attempts FROM')) {
			// The read that picks an explicitly failed row for a retry claim.
			if (! $this->useSqlitePersistence) {
				return null;
			}
			$row = $this->pdo->query($query)->fetch(PDO::FETCH_ASSOC);
			return is_array($row) ? $row : null;
		}
		if ($this->failCurrentCandidate) {
			$this->last_error = 'forced current-candidate read failure';
			return null;
		}
		$GLOBALS['clm_test_reminder_events'][] = 'talk_revalidated';
		$statement = $this->pdo->query($query);
		if (false === $statement) {
			return null;
		}
		$row = $statement->fetch(PDO::FETCH_ASSOC);
		return is_array($row) ? $row : null;
	}

	/** @return array<int,array<string,mixed>> */
	public function get_results(string $query, string $output): array {
		if (ARRAY_A !== $output) {
			throw new RuntimeException('Unexpected output mode.');
		}
		if ($this->failCandidateList) {
			$this->last_error = 'forced candidate-list read failure';
			return array();
		}
		$statement = $this->pdo->query($query);
		if (false === $statement) {
			throw new RuntimeException('The test query failed.');
		}
		return $statement->fetchAll(PDO::FETCH_ASSOC);
	}

	public function query(string $query): int|false {
		if (str_starts_with(ltrim($query), 'INSERT IGNORE INTO')) {
			$GLOBALS['clm_test_reminder_events'][] = 'message_claimed';
			if ($this->useSqlitePersistence) {
				$sqliteQuery = preg_replace('/^INSERT IGNORE INTO/i', 'INSERT OR IGNORE INTO', ltrim($query));
				$inserted = null === $sqliteQuery ? false : $this->pdo->exec($sqliteQuery);
				if (1 === $inserted) {
					$this->insert_id = (int) $this->pdo->lastInsertId();
				}
				return $inserted;
			}
			return 1;
		}
		if (str_starts_with(ltrim($query), 'UPDATE clm_message_log')) {
			$GLOBALS['clm_test_reminder_events'][] = str_contains($query, "SET state = 'sending'") ? 'message_claimed' : 'message_finished';
			if ($this->useSqlitePersistence) {
				return $this->pdo->exec($query);
			}
			return 1;
		}
		if (str_starts_with(ltrim($query), 'UPDATE clm_public_talks')) {
			if (null !== $this->beforeTalkStamp) {
				($this->beforeTalkStamp)();
			}
			$GLOBALS['clm_test_reminder_events'][] = 'talk_timestamped';
			if ($this->useSqlitePersistence) {
				return $this->pdo->exec($query);
			}
			return 1;
		}
		return $this->pdo->exec($query);
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $format, array $whereFormat): int|false {
		unset($format, $whereFormat);
		$GLOBALS['clm_test_reminder_events'][] = str_ends_with($table, 'clm_message_log') ? 'message_finished' : 'talk_timestamped';
		if ($this->useSqlitePersistence) {
			$sets = array();
			$params = array();
			foreach ($data as $column => $value) {
				$sets[] = $column . ' = ?';
				$params[] = $value;
			}
			$wheres = array();
			foreach ($where as $column => $value) {
				$wheres[] = $column . ' = ?';
				$params[] = $value;
			}
			$stmt = $this->pdo->prepare('UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE ' . implode(' AND ', $wheres));
			$stmt->execute($params);
			return $stmt->rowCount();
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $format = array()): int|false {
		unset($table, $format);
		$this->audits[] = $data;
		return 1;
	}
}

final class JobsTestUpdateWpdb {
	public string $prefix = 'wp_';
	public int|false $result = 1;
	/** @var array<int,array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();
	/** @var list<mixed> */
	private array $preparedArgs = array();

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedArgs = $args;
		return $query;
	}

	public function query(string $query): int|false {
		$args = $this->preparedArgs;
		$table = (string) ($args[0] ?? '');
		if (str_contains($query, 'AND EXISTS')) {
			// The talk stamp, guarded by the claimed message row.
			$this->updates[] = array(
				'table' => $table,
				'data' => array(
					(string) ($args[1] ?? '') => $args[2] ?? null,
					'updated_at' => $args[3] ?? null,
				),
				'where' => array(
					'id' => $args[4] ?? null,
					'date' => $args[5] ?? null,
					'message_table' => $args[6] ?? null,
					'message_id' => $args[7] ?? null,
					'message_attempts' => $args[8] ?? null,
					'message_talk_id' => $args[9] ?? null,
					'message_state' => 'sent',
				),
			);
			return $this->result;
		}
		if (str_contains($query, 'AND reminder_kind = %s') && str_contains($query, "AND state = 'sending'")) {
			$sent = str_contains($query, "SET state = 'sent'");
			$this->updates[] = array(
				'table' => $table,
				'data' => array(
					'state' => $sent ? 'sent' : 'failed',
					'sent_at' => $sent ? ($args[1] ?? null) : null,
					'last_error_code' => $sent ? null : ($args[1] ?? null),
					'updated_at' => $args[2] ?? null,
				),
				'where' => array(
					'id' => $args[3] ?? null,
					'attempts' => $args[4] ?? null,
					'talk_id' => $args[5] ?? null,
					'reminder_kind' => $args[6] ?? null,
					'state' => 'sending',
				),
			);
			return $this->result;
		}
		if (str_contains($query, "AND notification_kind = 'support_digest'") && str_contains($query, "AND state = 'sending'")) {
			$sent = str_contains($query, "state = 'sent'");
			$this->updates[] = array(
				'table' => $table,
				'data' => array(
					'content_hash' => $args[1] ?? null,
					'state' => $sent ? 'sent' : 'failed',
					'sent_at' => $sent ? ($args[2] ?? null) : null,
					'last_error_code' => $sent ? null : ($args[2] ?? null),
					'updated_at' => $args[3] ?? null,
				),
				'where' => array(
					'id' => $args[4] ?? null,
					'attempts' => $args[5] ?? null,
					'notification_kind' => 'support_digest',
					'object_id' => $args[6] ?? null,
					'occurrence_date' => $args[7] ?? null,
					'state' => 'sending',
				),
			);
			return $this->result;
		}
		return $this->result;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $format, array $whereFormat): int|false {
		unset($format, $whereFormat);
		$this->updates[] = compact('table', 'data', 'where');
		return $this->result;
	}
}

final class JobsTestClaimWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 7;
	/** @var list<string> */
	public array $queries = array();

	/**
	 * @param list<array<string,mixed>> $existing
	 * @param list<int>                                       $results
	 */
	public function __construct(
		private readonly array $existing,
		private array $results
	) {}

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output): array {
		unset($query, $output);
		return $this->existing;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		return array_shift($this->results) ?? 0;
	}
}

final class JobsTestSettingsWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	private string $lastArgument = '';

	/** @param array<string,mixed> $settings */
	public function __construct(private readonly array $settings) {}

	public function prepare(string $query, mixed ...$args): string {
		$this->lastArgument = (string) end($args);
		return str_replace('%i', 'wp_clm_settings', $query);
	}

	public function esc_like(string $value): string {
		return $value;
	}

	public function get_var(string $query): mixed {
		if (str_starts_with($query, 'SHOW TABLES LIKE')) {
			return 'wp_clm_settings';
		}
		return array_key_exists($this->lastArgument, $this->settings)
			? wp_json_encode($this->settings[$this->lastArgument])
			: null;
	}
}

final class JobsCleanupWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $failWritesRemaining = 0;
	public bool $failSettingRead = false;
	public ?string $settingValue = null;
	/** @var list<string> */
	public array $missingTables = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<string> Lists the daily tasks read before changing anything. */
	public array $reads = array();
	/** @var list<list<mixed>> */
	public array $preparedHistory = array();
	/** @var list<mixed> */
	private array $preparedArgs = array();

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedArgs = $args;
		$this->preparedHistory[] = $args;
		return $query;
	}

	public function esc_like(string $value): string {
		return $value;
	}

	public function get_var(string $query): mixed {
		if (str_starts_with($query, 'SHOW TABLES LIKE')) {
			$table = (string) ($this->preparedArgs[0] ?? '');
			return in_array($table, $this->missingTables, true) ? null : $table;
		}
		if (str_contains($query, 'SELECT setting_value FROM wp_clm_settings')) {
			if ($this->failSettingRead) {
				$this->last_error = 'forced settings read failure';
				return null;
			}
			return $this->settingValue;
		}
		return null;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if ($this->failWritesRemaining > 0) {
			--$this->failWritesRemaining;
			return false;
		}
		return 0;
	}

	/** @return list<mixed> */
	public function get_col(string $query): array {
		$this->reads[] = $query;
		return array();
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = 'OBJECT'): array {
		unset($output);
		$this->reads[] = $query;
		return array();
	}
}

final class JobsSupportDigestWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	public bool $enforceMutex = false;
	/** How many of the next digest-lock requests are refused, as a busy lock would be. */
	public int $refuseDigestLocks = 0;
	/** @var array<string,true> */
	public array $activeLocks = array();
	/** @var list<array<string,mixed>> Audit rows written through insert(). */
	public array $audits = array();
	private int $nextNotificationId = 100;
	/** @var list<array<string,string>> */
	public array $events = array();
	/** @var list<array<string,mixed>> */
	public array $notificationRows = array();
	public int $notificationClaimReads = 0;
	/** @var list<array<string,mixed>> */
	public array $notificationUpdates = array();
	/** @var list<array<string,mixed>> */
	public array $notificationWhere = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<mixed> */
	private array $preparedArgs = array();

	/** @var list<array<string,string>> */
	public array $rosterRows = array(
		array('role' => 'hallAttendant', 'is_draft' => '0', 'first_name' => 'Hall', 'last_name' => 'Person'),
		array('role' => 'parkingAttendant1', 'is_draft' => '0', 'first_name' => 'Parking', 'last_name' => 'One'),
		array('role' => 'parkingAttendant2', 'is_draft' => '0', 'first_name' => 'Parking', 'last_name' => 'Two'),
	);

	/** @var array<string,mixed> */
	private array $settings = array(
		'supportDigestEnabled' => true,
		'supportDigestHour' => 8,
		'supportDigestSections' => array('security'),
		'supportDigestRecipientUserId' => 42,
	);

	public function __construct(bool $digestEnabled = true, int $digestHour = 8) {
		$this->settings['supportDigestEnabled'] = $digestEnabled;
		$this->settings['supportDigestHour'] = $digestHour;
	}

	public function prepare(string $query, mixed ...$args): string {
		$this->preparedArgs = $args;
		return $query;
	}

	public function esc_like(string $value): string {
		return $value;
	}

	public function get_var(string $query): mixed {
		if ('SELECT DATABASE()' === $query) {
			return 'jobs_support_digest_test';
		}
		if (str_contains($query, 'GET_LOCK')) {
			$name = (string) ($this->preparedArgs[0] ?? '');
			if ($this->refuseDigestLocks > 0 && ! str_starts_with($name, 'clm_access_')) {
				--$this->refuseDigestLocks;
				$GLOBALS['clm_test_reminder_events'][] = 'digest_lock_refused';
				return '0';
			}
			if ($this->enforceMutex && isset($this->activeLocks[$name])) {
				return '0';
			}
			$this->activeLocks[$name] = true;
			$GLOBALS['clm_test_reminder_events'][] = str_starts_with($name, 'clm_access_') ? 'access_lock_acquired' : 'digest_lock_acquired';
			return '1';
		}
		if (str_contains($query, 'RELEASE_LOCK')) {
			$name = (string) ($this->preparedArgs[0] ?? '');
			unset($this->activeLocks[$name]);
			$GLOBALS['clm_test_reminder_events'][] = str_starts_with($name, 'clm_access_') ? 'access_lock_released' : 'digest_lock_released';
			return '1';
		}
		if (str_starts_with($query, 'SHOW TABLES LIKE')) {
			return (string) ($this->preparedArgs[0] ?? '');
		}
		if (str_contains($query, 'SELECT setting_value FROM wp_clm_settings')) {
			$key = (string) ($this->preparedArgs[0] ?? '');
			return array_key_exists($key, $this->settings) ? wp_json_encode($this->settings[$key]) : null;
		}
		if (str_contains($query, 'congregation_events')) {
			return null;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output): array {
		unset($output);
		if (str_contains($query, "notification_kind = 'support_digest'") && str_contains($query, 'SELECT id, attempts, occurrence_date, state')) {
			++$this->notificationClaimReads;
			return array_map(
				static fn(array $row): array => array(
					'id' => $row['id'],
					'attempts' => $row['attempts'],
					'occurrence_date' => $row['occurrence_date'],
					'state' => $row['state'],
				),
				$this->notificationRows
			);
		}
		if (str_contains($query, 'SELECT id,type,label,start_date,end_date')) {
			return $this->events;
		}
		if (str_contains($query, 'year BETWEEN')) {
			return array($this->week());
		}
		if (str_contains($query, 'SELECT sa.role')) {
			return $this->rosterRows;
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output): ?array {
		unset($output);
		if (str_contains($query, 'notification_kind')) {
			return $this->notificationRows[0] ?? null;
		}
		if (str_contains($query, 'p.leave_date FROM')) {
			// The recipient has no linked participant.
			return null;
		}
		return $this->week();
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		return str_contains($query, 'og.group_id') ? array(1) : array(1);
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if (str_contains($query, 'INSERT IGNORE INTO')) {
			$occurrenceDate = (string) ($this->preparedArgs[2] ?? '');
			foreach ($this->notificationRows as $row) {
				if ('week-1' === $row['object_id'] && $occurrenceDate === $row['occurrence_date']) {
					return 0;
				}
			}
			$this->insert_id = $this->nextNotificationId++;
			$this->notificationRows[] = array(
				'id' => $this->insert_id,
				'attempts' => 1,
				'recipient_user_id' => (int) ($this->preparedArgs[3] ?? 0),
				'section_keys' => (string) ($this->preparedArgs[4] ?? ''),
				'state' => 'sending',
				'sent_at' => null,
				'content_hash' => (string) ($this->preparedArgs[5] ?? ''),
				'object_id' => (string) ($this->preparedArgs[1] ?? ''),
				'occurrence_date' => $occurrenceDate,
			);
			return 1;
		}
		if (str_contains($query, "SET state = 'sending', attempts = attempts + 1")) {
			// Retry claim of an explicitly failed row; the fake ignores the age rule.
			$claimed = 0;
			foreach ($this->notificationRows as &$row) {
				if (
					(int) ($this->preparedArgs[5] ?? 0) === (int) $row['id']
					&& (int) ($this->preparedArgs[6] ?? 0) === (int) $row['attempts']
					&& 'failed' === ($row['state'] ?? '')
				) {
					$row['state'] = 'sending';
					$row['attempts'] = (int) $row['attempts'] + 1;
					$row['last_error_code'] = null;
					++$claimed;
				}
			}
			unset($row);
			return $claimed;
		}
		if (str_contains($query, 'SET content_hash = %s') && str_contains($query, "AND state = 'sending'")) {
			$sent = str_contains($query, "state = 'sent'");
			$data = $sent
				? array(
					'content_hash' => (string) ($this->preparedArgs[1] ?? ''),
					'state' => 'sent',
					'sent_at' => (string) ($this->preparedArgs[2] ?? ''),
					'last_error_code' => null,
					'updated_at' => (string) ($this->preparedArgs[3] ?? ''),
				)
				: array(
					'content_hash' => (string) ($this->preparedArgs[1] ?? ''),
					'state' => 'failed',
					'sent_at' => null,
					'last_error_code' => (string) ($this->preparedArgs[2] ?? ''),
					'updated_at' => (string) ($this->preparedArgs[3] ?? ''),
				);
			$where = array(
				'id' => (int) ($this->preparedArgs[4] ?? 0),
				'attempts' => (int) ($this->preparedArgs[5] ?? 0),
				'notification_kind' => 'support_digest',
				'object_id' => (string) ($this->preparedArgs[6] ?? ''),
				'occurrence_date' => (string) ($this->preparedArgs[7] ?? ''),
				'state' => 'sending',
			);
			$matched = 0;
			foreach ($this->notificationRows as &$row) {
				if (
					$where['id'] === (int) $row['id']
					&& $where['attempts'] === (int) $row['attempts']
					&& $where['object_id'] === $row['object_id']
					&& $where['occurrence_date'] === $row['occurrence_date']
					&& 'sending' === ($row['state'] ?? '')
				) {
					$row = array_merge($row, $data);
					++$matched;
				}
			}
			unset($row);
			if (1 === $matched) {
				$this->notificationUpdates[] = $data;
				$this->notificationWhere[] = $where;
				$GLOBALS['clm_test_reminder_events'][] = 'notification_finished';
			}
			return $matched;
		}
		return 0;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $format, array $whereFormat): int|false {
		unset($format, $whereFormat);
		if ('wp_clm_notification_log' === $table) {
			$this->notificationUpdates[] = $data;
			$this->notificationWhere[] = $where;
			foreach ($this->notificationRows as &$row) {
				if (
					$where['object_id'] === $row['object_id']
					&& $where['occurrence_date'] === $row['occurrence_date']
				) {
					$row = array_merge($row, $data);
				}
			}
			unset($row);
			$GLOBALS['clm_test_reminder_events'][] = 'notification_finished';
		}
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $format = array()): int|false {
		unset($table, $format);
		$this->audits[] = $data;
		++$this->insert_id;
		return 1;
	}

	/** @return array<string,mixed> */
	private function week(): array {
		return array(
			'id' => 'week-1',
			'week_date' => 'JANUARY 10',
			'month' => 1,
			'year' => 2030,
		);
	}
}
