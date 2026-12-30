<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Privacy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_list_pluck' ) ) {
	/** @param list<array<string,mixed>> $list @return list<mixed> */
	function wp_list_pluck( array $list, string $field ): array {
		return array_values( array_map( static fn( array $item ): mixed => $item[ $field ] ?? null, $list ) );
	}
}

final class PrivacyTest extends TestCase {
	private object $originalWpdb;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private int $originalCurrentUserId;
	/** @var array<int,array<string,array<string,mixed>>> */
	private array $originalSessions;
	/** @var list<array<string,mixed>> */
	private array $originalSessionDestructions;
	/** @var array<int,array<string,mixed>> */
	private array $originalUserMeta;
	/** @var list<array<int,mixed>> */
	private array $originalUserMetaUpdates;
	/** @var list<array<int,mixed>> */
	private array $originalUserMetaDeletes;
	private bool $originalUserMetaWriteFailure;
	/** @var array<int,list<int>> */
	private array $originalAccessGroupCache;
	private bool $originalProvisioningLockHeld;
	private int $originalTransactionDepth;
	private mixed $originalTransactionPoison;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb                 = $GLOBALS['wpdb'];
		$this->originalUsers                = $GLOBALS['clm_test_users'];
		$this->originalCurrentUserId        = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalSessions             = $GLOBALS['clm_test_sessions'];
		$this->originalSessionDestructions  = $GLOBALS['clm_test_session_destructions'];
		$this->originalUserMeta             = $GLOBALS['clm_test_user_meta'];
		$this->originalUserMetaUpdates      = $GLOBALS['clm_test_user_meta_updates'];
		$this->originalUserMetaDeletes      = $GLOBALS['clm_test_user_meta_deletes'];
		$this->originalUserMetaWriteFailure = (bool) $GLOBALS['clm_test_user_meta_write_failure'];
		$this->originalAccessGroupCache     = (new ReflectionProperty( Access::class, 'group_cache' ))->getValue();
		$this->originalProvisioningLockHeld = (new ReflectionProperty( Access::class, 'provisioning_lock_held' ))->getValue();
		$this->originalTransactionDepth      = (new ReflectionProperty( Db::class, 'transaction_depth' ))->getValue();
		$this->originalTransactionPoison     = (new ReflectionProperty( Db::class, 'transaction_poison' ))->getValue();

		$GLOBALS['clm_test_users']                = array();
		$GLOBALS['clm_test_current_user_id']      = 0;
		$GLOBALS['clm_test_sessions']             = array();
		$GLOBALS['clm_test_session_destructions'] = array();
		$GLOBALS['clm_test_user_meta']            = array();
		$GLOBALS['clm_test_user_meta_updates']    = array();
		$GLOBALS['clm_test_user_meta_deletes']    = array();
		$GLOBALS['clm_test_user_meta_write_failure'] = false;
		$this->resetStaticState();
	}

	protected function tearDown(): void {
		(new ReflectionProperty( Access::class, 'group_cache' ))->setValue( null, $this->originalAccessGroupCache );
		(new ReflectionProperty( Access::class, 'provisioning_lock_held' ))->setValue( null, $this->originalProvisioningLockHeld );
		(new ReflectionProperty( Db::class, 'transaction_depth' ))->setValue( null, $this->originalTransactionDepth );
		(new ReflectionProperty( Db::class, 'transaction_poison' ))->setValue( null, $this->originalTransactionPoison );
		$GLOBALS['wpdb']                          = $this->originalWpdb;
		$GLOBALS['clm_test_users']                = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id']      = $this->originalCurrentUserId;
		$GLOBALS['clm_test_sessions']             = $this->originalSessions;
		$GLOBALS['clm_test_session_destructions'] = $this->originalSessionDestructions;
		$GLOBALS['clm_test_user_meta']            = $this->originalUserMeta;
		$GLOBALS['clm_test_user_meta_updates']    = $this->originalUserMetaUpdates;
		$GLOBALS['clm_test_user_meta_deletes']    = $this->originalUserMetaDeletes;
		$GLOBALS['clm_test_user_meta_write_failure'] = $this->originalUserMetaWriteFailure;
		parent::tearDown();
	}

	public function test_group_lookup_does_not_normalize_a_database_failure_to_no_authorized_groups(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';

			public function prepare( string $query, mixed ...$args ): string {
				return $query . '|' . implode( '|', array_map( 'strval', $args ) );
			}

			public function esc_like( string $value ): string {
				return $value;
			}

			public function get_var( string $query ): string {
				$parts = explode( '|', $query );
				return (string) end( $parts );
			}

			public function get_results( string $query, string $output ): ?array {
				unset( $query, $output );
				return null;
			}
		};

		$method = new ReflectionMethod( Privacy::class, 'groups_for_user' );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Authorized group privacy metadata could not be read.' );
		$method->invoke( null, 7 );
	}

	public function test_mobile_device_export_fails_closed_when_device_metadata_cannot_be_read(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';

			public function prepare( string $query, mixed ...$args ): string {
				return $query . '|' . implode( '|', array_map( 'strval', $args ) );
			}

			public function esc_like( string $value ): string {
				return $value;
			}

			public function get_var( string $query ): string {
				$parts = explode( '|', $query );
				return (string) end( $parts );
			}

			public function get_results( string $query, string $output ): ?array {
				unset( $query, $output );
				$this->last_error = 'forced mobile privacy read failure';
				return null;
			}
		};

		$method = new ReflectionMethod( Privacy::class, 'mobile_devices_for_user' );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Mobile device privacy metadata could not be read.' );
		$method->invoke( null, 7, 1 );
	}

	public function test_table_lookup_database_failure_is_not_reported_as_a_missing_table(): void {
		$db                  = new PrivacyLifecycleWpdb();
		$db->failTableLookup = true;
		$GLOBALS['wpdb']     = $db;

		$method = new ReflectionMethod( Privacy::class, 'table_exists' );
		$this->expectException( RuntimeException::class );
		$method->invoke( null, 'wp_clm_notification_log' );
	}

	public function test_digest_recipient_cleanup_preserves_eraser_result_when_table_lookup_fails(): void {
		$db                  = new PrivacyLifecycleWpdb();
		$db->failTableLookup = true;
		$GLOBALS['wpdb']     = $db;

		$method = new ReflectionMethod( Privacy::class, 'clear_support_digest_recipient' );
		self::assertSame(
			array(
				'changed'  => false,
				'verified' => false,
			),
			$method->invoke( null, 42 )
		);
		self::assertSame( array(), $db->transactionQueries );
	}

	public function test_digest_recipient_cleanup_rolls_back_when_locked_settings_read_fails(): void {
		$db                         = new PrivacyLifecycleWpdb();
		$db->tables                 = array( 'wp_clm_settings' );
		$db->failLockedSettingsRead = true;
		$GLOBALS['wpdb']            = $db;

		$method = new ReflectionMethod( Privacy::class, 'clear_support_digest_recipient' );
		self::assertSame(
			array(
				'changed'  => false,
				'verified' => false,
			),
			$method->invoke( null, 42 )
		);
		self::assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $db->transactionQueries );
	}

	public function test_matching_digest_recipient_is_disabled_cleared_and_audited_atomically(): void {
		$db              = new PrivacyLifecycleWpdb();
		$db->tables      = array( 'wp_clm_settings' );
		$db->settings    = array(
			'supportDigestEnabled'         => 'true',
			'supportDigestRecipientUserId' => '42',
		);
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod( Privacy::class, 'clear_support_digest_recipient' );
		self::assertSame(
			array(
				'changed'  => true,
				'verified' => true,
			),
			$method->invoke( null, 42 )
		);
		self::assertSame( 'false', $db->settings['supportDigestEnabled'] );
		self::assertSame( '0', $db->settings['supportDigestRecipientUserId'] );
		self::assertSame( array( 'START TRANSACTION', 'COMMIT' ), $db->transactionQueries );
		self::assertCount( 1, $db->auditInserts );
		self::assertSame( 'privacy.support_digest_recipient_cleared', $db->auditInserts[0]['action_name'] );
		self::assertSame( 'wp_user', $db->auditInserts[0]['object_type'] );
		self::assertSame( '42', $db->auditInserts[0]['object_id'] );
		self::assertStringNotContainsString( '@', json_encode( $db->auditInserts, JSON_THROW_ON_ERROR ) );
	}

	public function test_digest_recipient_settings_roll_back_when_the_required_audit_fails(): void {
		$db              = new PrivacyLifecycleWpdb();
		$db->tables      = array( 'wp_clm_settings' );
		$db->settings    = array(
			'supportDigestEnabled'         => 'true',
			'supportDigestRecipientUserId' => '42',
		);
		$db->failAudit   = true;
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod( Privacy::class, 'clear_support_digest_recipient' );
		self::assertSame(
			array(
				'changed'  => false,
				'verified' => false,
			),
			$method->invoke( null, 42 )
		);
		self::assertSame( 'true', $db->settings['supportDigestEnabled'] );
		self::assertSame( '42', $db->settings['supportDigestRecipientUserId'] );
		self::assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $db->transactionQueries );
		self::assertSame( array(), $db->auditInserts );
	}

	public function test_export_discloses_retained_notification_metadata_and_retention_without_email_or_body(): void {
		$db                            = new PrivacyLifecycleWpdb();
		$db->tables                    = array( 'wp_clm_settings', 'wp_clm_notification_log' );
		$db->enteredCounts             = 3;
		$db->userLink                  = array(
			'id'                 => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
			'wp_user_id'         => 42,
			'participant_id'     => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
			'updated_at'         => '2030-01-01 09:30:00',
			'group_id'           => 7,
			'first_name'         => 'Example',
			'last_name'          => 'Participant',
			'participant_active' => 1,
			'group_label'        => 'Group 7',
			'group_active'       => 1,
			'group_deleted_at'   => null,
		);
		$db->settings                  = array(
			'mailMetadataRetentionDays'    => '120',
			'supportDigestRecipientUserId' => '42',
		);
		$db->notificationRows          = array(
			array(
				'id'                => 9,
				'notification_kind' => 'support_digest',
				'object_id'         => '2030-W01',
				'occurrence_date'   => '2030-01-03',
				'recipient_user_id' => 42,
				'section_keys'      => 'security,sound',
				'state'             => 'sent',
				'attempts'          => 1,
				'sent_at'           => '2030-01-02 08:00:00',
				'last_error_code'   => null,
				'created_at'        => '2030-01-02 08:00:00',
				'updated_at'        => '2030-01-02 08:00:00',
			),
		);
		$GLOBALS['wpdb']               = $db;
		$user                          = new WP_User( 42, array(), array( 'clm_manage_support_roster' => true ) );
		$user->user_email              = 'overseer@example.test';
		$user->display_name            = 'Example Overseer';
		$GLOBALS['clm_test_users'][42] = $user;

		$result = Privacy::export_overseer_access( 'overseer@example.test' );
		self::assertTrue( $result['done'] );
		self::assertCount( 2, $result['data'] );
		self::assertSame( 'clm-overseer-notifications', $result['data'][1]['group_id'] );
		$access = array_column( $result['data'][0]['data'], 'value', 'name' );
		self::assertSame( 'This WordPress user is the currently selected recipient.', $access['Weekly assignment digest recipient'] );
		self::assertStringContainsString( '120 days', $access['Weekly assignment delivery metadata retention'] );
		self::assertStringContainsString( 'Example Participant', $access['Linked participant account association'] );
		self::assertStringContainsString( 'Group 7', $access['Linked participant account association'] );
		self::assertStringContainsString( 'active', $access['Linked participant account association'] );
		self::assertSame( '2030-01-01 09:30:00', $access['Participant account link last updated'] );
		self::assertSame(
			'The linked participant is stored as the person who entered 3 attendance counts, on meetings from 2030-01-03 to 2030-01-10. The counts are congregation records and are not included.',
			$access['Meeting attendance counts entered']
		);
		$notification = array_column( $result['data'][1]['data'], 'value', 'name' );
		self::assertSame( '42', $notification['Recipient WordPress user ID'] );
		self::assertSame( '2030-W01', $notification['Internal schedule reference'] );
		self::assertSame( '2030-01-03', $notification['Assignment occurrence date'] );
		self::assertSame( 'security,sound', $notification['Included assignment sections'] );
		self::assertSame( '2030-05-02 08:00:00 UTC', $notification['Eligible for retention cleanup at'] );
		self::assertStringNotContainsString( 'overseer@example.test', json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertStringNotContainsString( 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertArrayNotHasKey( 'Message body', $notification );
	}

	public function test_notification_metadata_export_is_bounded_and_paginated(): void {
		$db           = new PrivacyLifecycleWpdb();
		$db->tables   = array( 'wp_clm_settings', 'wp_clm_notification_log' );
		$db->settings = array( 'mailMetadataRetentionDays' => '365' );
		for ( $id = 1; $id <= 51; ++$id ) {
			$db->notificationRows[] = array(
				'id'                => $id,
				'notification_kind' => 'support_digest',
				'object_id'         => 'week-' . $id,
				'occurrence_date'   => '2030-01-03',
				'recipient_user_id' => 42,
				'section_keys'      => 'security,sound',
				'state'             => 'sent',
				'attempts'          => 1,
				'sent_at'           => '2030-01-02 08:00:00',
				'last_error_code'   => null,
				'created_at'        => '2030-01-02 08:00:00',
				'updated_at'        => '2030-01-02 08:00:00',
			);
		}
		$GLOBALS['wpdb']               = $db;
		$user                          = new WP_User( 42 );
		$user->user_email              = 'overseer@example.test';
		$GLOBALS['clm_test_users'][42] = $user;

		$first  = Privacy::export_overseer_access( 'overseer@example.test', 1 );
		$access = array_column( $first['data'][0]['data'], 'value', 'name' );
		self::assertStringStartsWith( 'No meeting attendance count is stored', $access['Meeting attendance counts entered'] );
		$second = Privacy::export_overseer_access( 'overseer@example.test', 2 );
		self::assertFalse( $first['done'] );
		self::assertCount( 51, $first['data'] );
		self::assertTrue( $second['done'] );
		self::assertCount( 1, $second['data'] );
		self::assertSame( 'clm-notification-51', $second['data'][0]['item_id'] );
	}

	public function test_notification_metadata_retention_defaults_to_ninety_days(): void {
		$db             = new PrivacyLifecycleWpdb();
		$db->tables     = array( 'wp_clm_settings' );
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod( Privacy::class, 'notification_retention_days' );
		self::assertSame( 90, $method->invoke( null ) );
	}

	public function test_notification_metadata_retention_rejects_invalid_stored_values_like_cleanup(): void {
		$db             = new PrivacyLifecycleWpdb();
		$db->tables     = array( 'wp_clm_settings' );
		$db->settings   = array( 'mailMetadataRetentionDays' => '{"days":90}' );
		$GLOBALS['wpdb'] = $db;

		$method = new ReflectionMethod( Privacy::class, 'notification_retention_days' );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Notification retention setting is invalid.' );
		$method->invoke( null );
	}

	public function test_notification_metadata_read_failure_does_not_report_an_empty_completed_page(): void {
		$db                       = new PrivacyLifecycleWpdb();
		$db->tables               = array( 'wp_clm_notification_log' );
		$db->failNotificationRead = true;
		$GLOBALS['wpdb']          = $db;

		$method = new ReflectionMethod( Privacy::class, 'notification_metadata_for_user' );
		$this->expectException( RuntimeException::class );
		$method->invoke( null, 42, 1 );
	}

	/** @return array<string,array{string}> */
	public static function notification_setting_reader_provider(): array {
		return array(
			'digest recipient' => array( 'support_digest_recipient_id' ),
			'retention days'   => array( 'notification_retention_days' ),
		);
	}

	#[DataProvider( 'notification_setting_reader_provider' )]
	public function test_notification_setting_read_failure_is_not_treated_as_an_unset_value( string $method_name ): void {
		$db                       = new PrivacyLifecycleWpdb();
		$db->tables               = array( 'wp_clm_settings' );
		$db->failSettingValueRead = true;
		$GLOBALS['wpdb']          = $db;

		$method = new ReflectionMethod( Privacy::class, $method_name );
		$this->expectException( RuntimeException::class );
		$method->invoke( null );
	}

	public function test_privacy_registration_wires_both_user_removal_lifecycle_hooks(): void {
		$actions = $GLOBALS['clm_test_actions'];
		$filters = $GLOBALS['clm_test_filters'];
		try {
			$GLOBALS['clm_test_actions'] = array();
			$GLOBALS['clm_test_filters'] = array();

			Privacy::register();

			self::assertSame(
				array(
					'accepted_args' => 1,
					'callback'      => array( Privacy::class, 'on_user_deleted' ),
				),
				$GLOBALS['clm_test_actions']['delete_user'][10][0]
			);
			self::assertSame(
				array(
					'accepted_args' => 3,
					'callback'      => array( Privacy::class, 'on_user_removed_from_blog' ),
				),
				$GLOBALS['clm_test_actions']['remove_user_from_blog'][10][0]
			);
			self::assertSame(
				array( Privacy::class, 'register_exporter' ),
				$GLOBALS['clm_test_filters']['wp_privacy_personal_data_exporters'][10][0]['callback']
			);
			self::assertSame(
				array( Privacy::class, 'register_eraser' ),
				$GLOBALS['clm_test_filters']['wp_privacy_personal_data_erasers'][10][0]['callback']
			);
		} finally {
			$GLOBALS['clm_test_actions'] = $actions;
			$GLOBALS['clm_test_filters'] = $filters;
		}
	}

	public function test_confirmed_erasure_executes_and_verifies_participant_link_cleanup(): void {
		$db = $this->installLifecycleFixture();

		$result = Privacy::erase_overseer_access( 'overseer@example.test' );

		self::assertTrue( $result['items_removed'] );
		self::assertTrue( $result['items_retained'] );
		self::assertTrue( $result['done'] );
		self::assertNull( $db->userLink );
		self::assertSame( array( 42 ), $db->linkDeleteUserIds );
		$this->assertAccountSessionsAndDevicesRevoked( $db );
		self::assertSame(
			array(
				'privacy.wordpress_access_erasure_started',
				'privacy.support_digest_recipient_cleared',
				'privacy.wordpress_access_erased',
			),
			array_column( $db->auditInserts, 'action_name' )
		);
		self::assertSame( 'success', $db->auditInserts[2]['outcome'] );
		self::assertStringContainsString( 'explicit participant-account link', implode( ' ', $result['messages'] ) );
		self::assertSame( array(), $db->attendanceUpdates );
		self::assertStringNotContainsString( 'attendance', implode( ' ', $result['messages'] ) );
	}

	public function test_confirmed_erasure_forgets_who_entered_attendance_counts_and_keeps_the_counts(): void {
		$db                = $this->installLifecycleFixture();
		$db->enteredCounts = 3;

		$result = Privacy::erase_overseer_access( 'overseer@example.test' );

		$person = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
		self::assertSame(
			array(
				array( array( 'in_person_participant_id' => null ), array( 'in_person_participant_id' => $person ) ),
				array( array( 'online_participant_id' => null ), array( 'online_participant_id' => $person ) ),
			),
			$db->attendanceUpdates
		);
		self::assertTrue( $result['items_removed'] );
		self::assertStringContainsString( 'no longer stored as the person who entered meeting attendance counts', implode( ' ', $result['messages'] ) );
	}

	public function test_wordpress_user_deletion_executes_participant_link_cleanup(): void {
		$db = $this->installLifecycleFixture();

		Privacy::on_user_deleted( 42 );

		self::assertNull( $db->userLink );
		self::assertSame( array( 42 ), $db->linkDeleteUserIds );
		$this->assertAccountSessionsAndDevicesRevoked( $db );
		self::assertSame(
			array( 'privacy.support_digest_recipient_cleared', 'access.user_deleted' ),
			array_column( $db->auditInserts, 'action_name' )
		);
		self::assertSame( 'success', $db->auditInserts[1]['outcome'] );
	}

	public function test_site_user_removal_executes_participant_link_cleanup_in_the_matching_site_context(): void {
		$db = $this->installLifecycleFixture();

		Privacy::on_user_removed_from_blog( 42, 1, 0 );

		self::assertNull( $db->userLink );
		self::assertSame( array( 42 ), $db->linkDeleteUserIds );
		$this->assertAccountSessionsAndDevicesRevoked( $db );
		self::assertSame(
			array( 'privacy.support_digest_recipient_cleared', 'access.user_removed_from_site' ),
			array_column( $db->auditInserts, 'action_name' )
		);
		self::assertSame( 'success', $db->auditInserts[1]['outcome'] );
	}

	public function test_site_user_removal_from_another_blog_preserves_the_site_local_link(): void {
		$db     = $this->installLifecycleFixture();
		$before = $db->userLink;
		$before_settings = $db->settings;

		Privacy::on_user_removed_from_blog( 42, 2, 0 );

		self::assertSame( $before, $db->userLink );
		self::assertSame( $before_settings, $db->settings );
		self::assertSame( array(), $db->linkDeleteUserIds );
		self::assertSame( array(), $db->mobilePairingRevokedUserIds );
		self::assertSame( array(), $db->mobileDeviceRevokedUserIds );
		self::assertSame( array(), $GLOBALS['clm_test_session_destructions'] );
		self::assertSame( array(), $db->auditInserts );
	}

	public function test_user_deletion_retains_the_link_and_audits_failure_when_storage_rejects_its_deletion(): void {
		$db                     = $this->installLifecycleFixture();
		$before                 = $db->userLink;
		$db->failUserLinkDelete = true;

		Privacy::on_user_deleted( 42 );

		self::assertSame( $before, $db->userLink );
		self::assertSame( array( 42 ), $db->linkDeleteUserIds );
		$this->assertAccountSessionsAndDevicesRevoked( $db );
		self::assertSame(
			array( 'privacy.support_digest_recipient_cleared', 'access.user_deleted' ),
			array_column( $db->auditInserts, 'action_name' )
		);
		self::assertSame( 'failure', $db->auditInserts[1]['outcome'] );
		self::assertContains( 'ROLLBACK', $db->transactionQueries );
	}

	private function installLifecycleFixture(): PrivacyLifecycleWpdb {
		$db           = new PrivacyLifecycleWpdb();
		$db->tables   = array( 'wp_clm_settings' );
		$db->settings = array(
			'supportDigestEnabled'         => 'true',
			'supportDigestRecipientUserId' => '42',
		);
		$db->userLink = array(
			'id'                 => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
			'wp_user_id'         => 42,
			'participant_id'     => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
			'updated_at'         => '2030-01-01 09:30:00',
			'group_id'           => 7,
			'first_name'         => 'Example',
			'last_name'          => 'Participant',
			'participant_active' => 1,
			'group_label'        => 'Group 7',
			'group_active'       => 1,
			'group_deleted_at'   => null,
		);
		$GLOBALS['wpdb'] = $db;

		$user                          = new WP_User( 42 );
		$user->user_email              = 'overseer@example.test';
		$user->display_name            = 'Example Overseer';
		$GLOBALS['clm_test_users'][42] = $user;
		$GLOBALS['clm_test_sessions'][42]['privacy-session'] = array( 'expiration' => time() + HOUR_IN_SECONDS );
		return $db;
	}

	private function assertAccountSessionsAndDevicesRevoked( PrivacyLifecycleWpdb $db ): void {
		self::assertSame( array( 42 ), $db->mobilePairingRevokedUserIds );
		self::assertSame( array( 42 ), $db->mobileDeviceRevokedUserIds );
		self::assertSame( 'false', $db->settings['supportDigestEnabled'] );
		self::assertSame( '0', $db->settings['supportDigestRecipientUserId'] );
		self::assertSame(
			array(
				array(
					'user_id' => 42,
					'method'  => 'destroy_all',
				),
			),
			$GLOBALS['clm_test_session_destructions']
		);
		self::assertSame( array(), $GLOBALS['clm_test_sessions'][42] );
	}

	private function resetStaticState(): void {
		(new ReflectionProperty( Access::class, 'group_cache' ))->setValue( null, array() );
		(new ReflectionProperty( Access::class, 'provisioning_lock_held' ))->setValue( null, false );
		(new ReflectionProperty( Db::class, 'transaction_depth' ))->setValue( null, 0 );
		(new ReflectionProperty( Db::class, 'transaction_poison' ))->setValue( null, null );
	}
}

final class PrivacyLifecycleWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public int $insert_id     = 1;
	/** @var list<string> */
	public array $tables = array();
	/** @var array<string,string> */
	public array $settings = array();
	/** @var list<array<string,mixed>> */
	public array $notificationRows = array();
	/** @var array<string,mixed>|null */
	public ?array $userLink = null;
	/** @var list<array<string,mixed>> */
	public array $auditInserts = array();
	/** @var list<string> */
	public array $transactionQueries = array();
	/** @var list<int> */
	public array $linkDeleteUserIds = array();
	/** Attendance counts stored as entered by the linked participant. */
	public int $enteredCounts = 0;
	/** @var list<array{array<string,mixed>,array<string,mixed>}> Attendance updates: data and where. */
	public array $attendanceUpdates = array();
	/** @var list<int> */
	public array $mobilePairingRevokedUserIds = array();
	/** @var list<int> */
	public array $mobileDeviceRevokedUserIds = array();
	public bool $failAudit              = false;
	public bool $failTableLookup        = false;
	public bool $failLockedSettingsRead = false;
	public bool $failNotificationRead   = false;
	public bool $failSettingValueRead   = false;
	public bool $failUserLinkDelete     = false;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();
	private int $preparedId = 0;
	/** @var array{settings:array<string,string>,userLink:array<string,mixed>|null}|null */
	private ?array $transactionSnapshot = null;

	public function prepare( string $query, mixed ...$args ): string {
		$key                    = 'privacy-prepared-' . ++$this->preparedId;
		$this->prepared[ $key ] = array(
			'query' => $query,
			'args'  => array_values( $args ),
		);
		return $key;
	}

	public function esc_like( string $value ): string {
		return $value;
	}

	public function get_var( string $prepared ): mixed {
		[$query, $args] = $this->resolve( $prepared );
		$this->last_error = '';
		if ( 'SELECT DATABASE()' === $query ) {
			return 'privacy_lifecycle_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'SHOW TABLES LIKE' ) ) {
			if ( $this->failTableLookup ) {
				$this->last_error = 'Table lookup failed.';
				return null;
			}
			$table = (string) ( $args[0] ?? '' );
			return in_array( $table, $this->tables, true ) ? $table : null;
		}
		if ( str_contains( $query, 'SELECT setting_value' ) ) {
			if ( $this->failSettingValueRead ) {
				$this->last_error = 'Setting read failed.';
				return null;
			}
			return $this->settings[ (string) ( $args[1] ?? '' ) ] ?? null;
		}
		if (
			str_contains( $query, 'SELECT id FROM %i WHERE wp_user_id' )
			&& str_ends_with( (string) ( $args[0] ?? '' ), 'clm_user_links' )
		) {
			$userId = (int) ( $args[1] ?? 0 );
			return is_array( $this->userLink ) && $userId === (int) ( $this->userLink['wp_user_id'] ?? 0 )
				? (string) ( $this->userLink['id'] ?? '' )
				: null;
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $prepared, string $output ): ?array {
		unset( $output );
		[$query] = $this->resolve( $prepared );
		if ( str_contains( $query, 'FROM %i l' ) && str_contains( $query, 'l.wp_user_id' ) ) {
			return $this->userLink;
		}
		if ( str_contains( $query, 'online_participant_id' ) ) {
			return array(
				'counts'     => (string) $this->enteredCounts,
				'first_date' => $this->enteredCounts > 0 ? '2030-01-03' : null,
				'last_date'  => $this->enteredCounts > 0 ? '2030-01-10' : null,
			);
		}
		return null;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update( string $table, array $data, array $where ): int {
		if ( str_ends_with( $table, 'clm_meeting_attendance' ) ) {
			$this->attendanceUpdates[] = array( $data, $where );
			$this->enteredCounts       = 0;
		}
		return 1;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $prepared, string $output ): array {
		unset( $output );
		[$query, $args] = $this->resolve( $prepared );
		if ( str_contains( $query, 'SELECT setting_key,setting_value' ) ) {
			if ( $this->failLockedSettingsRead ) {
				$this->last_error = 'Locked settings read failed.';
				return array();
			}
			$rows = array();
			foreach ( array_slice( $args, 1 ) as $key ) {
				if ( array_key_exists( (string) $key, $this->settings ) ) {
					$rows[] = array(
						'setting_key'   => (string) $key,
						'setting_value' => $this->settings[ (string) $key ],
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'FROM %i WHERE recipient_user_id' ) ) {
			if ( $this->failNotificationRead ) {
				$this->last_error = 'Notification metadata read failed.';
				return array();
			}
			$userId = (int) ( $args[1] ?? 0 );
			$limit  = (int) ( $args[2] ?? 0 );
			$offset = (int) ( $args[3] ?? 0 );
			$rows   = array_values(
				array_filter(
					$this->notificationRows,
					static fn( array $row ): bool => $userId === (int) ( $row['recipient_user_id'] ?? 0 )
				)
			);
			return array_slice( $rows, $offset, $limit );
		}
		return array();
	}

	public function query( string $prepared ): int|false {
		[$query, $args] = $this->resolve( $prepared );
		$this->last_error = '';
		if ( in_array( $query, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ) {
			$this->transactionQueries[] = $query;
			if ( 'START TRANSACTION' === $query ) {
				$this->transactionSnapshot = array(
					'settings' => $this->settings,
					'userLink' => $this->userLink,
				);
			} elseif ( 'ROLLBACK' === $query && is_array( $this->transactionSnapshot ) ) {
				$this->settings            = $this->transactionSnapshot['settings'];
				$this->userLink            = $this->transactionSnapshot['userLink'];
				$this->transactionSnapshot = null;
			} elseif ( 'COMMIT' === $query ) {
				$this->transactionSnapshot = null;
			}
			return 1;
		}
		if ( str_starts_with( $query, 'INSERT INTO %i (setting_key' ) ) {
			$this->settings[ (string) ( $args[1] ?? '' ) ] = (string) ( $args[2] ?? '' );
			return 1;
		}
		if (
			str_starts_with( $query, 'UPDATE %i SET revoked_at = %s WHERE (wp_user_id = %d OR created_by = %d)' )
			&& str_ends_with( (string) ( $args[0] ?? '' ), 'clm_mobile_pairing_grants' )
		) {
			$this->mobilePairingRevokedUserIds[] = (int) ( $args[2] ?? 0 );
			return 1;
		}
		if (
			str_starts_with( $query, 'UPDATE %i SET revoked_at = %s, updated_at = %s WHERE wp_user_id = %d' )
			&& str_ends_with( (string) ( $args[0] ?? '' ), 'clm_mobile_devices' )
		) {
			$this->mobileDeviceRevokedUserIds[] = (int) ( $args[3] ?? 0 );
			return 1;
		}
		return 1;
	}

	/** @param array<string,mixed> $where @param list<string> $whereFormat */
	public function delete( string $table, array $where, array $whereFormat = array() ): int|false {
		unset( $whereFormat );
		if ( ! str_ends_with( $table, 'clm_user_links' ) ) {
			return 0;
		}
		$userId                    = (int) ( $where['wp_user_id'] ?? 0 );
		$this->linkDeleteUserIds[] = $userId;
		if ( $this->failUserLinkDelete ) {
			$this->last_error = 'Forced participant-link deletion failure.';
			return false;
		}
		if ( ! is_array( $this->userLink ) || $userId !== (int) ( $this->userLink['wp_user_id'] ?? 0 ) ) {
			return 0;
		}
		$this->userLink = null;
		return 1;
	}

	/** @param array<string,mixed> $data @param list<string> $format */
	public function insert( string $table, array $data, array $format = array() ): int|false {
		unset( $table, $format );
		if ( $this->failAudit ) {
			return false;
		}
		$this->auditInserts[] = $data;
		++$this->insert_id;
		return 1;
	}

	/** @return array{0:string,1:list<mixed>} */
	private function resolve( string $value ): array {
		if ( isset( $this->prepared[ $value ] ) ) {
			return array( $this->prepared[ $value ]['query'], $this->prepared[ $value ]['args'] );
		}
		return array( $value, array() );
	}
}
