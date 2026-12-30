<?php

declare(strict_types=1);

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Rest\Mobile_Routes;
use PHPUnit\Framework\TestCase;

/**
 * In-memory wpdb double for Notifications and Mobile inbox endpoints.
 */
final class NotificationsFakeWpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	/** The inbox row of this recipient cannot be stored. */
	public string $fail_insert_for_recipient = '';
	public int $insert_id     = 1;

	/** @var array<string,array<string,mixed>> */
	public array $notifications = array();
	/** @var array<int,array<string,mixed>> */
	public array $groups = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,array<string,mixed>> */
	public array $devices = array();
	/** @var array<string,array<string,mixed>> */
	public array $reports = array();
	/** @var list<string> */
	public array $queries = array();

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%[isd]/',
			static function ( array $match ) use ( &$index, $args ): string {
				$value = $args[ $index++ ] ?? '';
				return match ( $match[0] ) {
					'%i'    => (string) $value,
					'%d'    => (string) (int) $value,
					default => "'" . (string) $value . "'",
				};
			},
			$query
		);
	}

	public function esc_like( string $value ): string {
		return $value;
	}

	public function get_var( string $query ): mixed {
		$this->queries[] = $query;
		if ( str_contains( $query, 'SHOW TABLES LIKE' ) ) {
			return 1 === preg_match( "/LIKE '([^']+)'/", $query, $match ) ? $match[1] : null;
		}
		if ( str_contains( $query, 'SELECT DATABASE()' ) ) {
			return 'clm_test';
		}
		if ( str_contains( $query, 'GET_LOCK' ) || str_contains( $query, 'RELEASE_LOCK' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'SELECT COUNT(*)' ) && str_contains( $query, 'clm_notifications' ) ) {
			$pid = 1 === preg_match( "/recipient_participant_id = '([^']+)'/", $query, $m ) ? $m[1] : '';
			return count(
				array_filter(
					$this->notifications,
					static fn( array $row ): bool => $row['recipient_participant_id'] === $pid && null === $row['read_at']
				)
			);
		}
		if ( str_contains( $query, 'SELECT inbox_check_token' ) && 1 === preg_match( "/WHERE id = '([^']+)'/", $query, $m ) ) {
			return $this->devices[ $m[1] ]['inbox_check_token'] ?? null;
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $query, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$this->queries[] = $query;
		if ( str_contains( $query, 'clm_groups' ) && 1 === preg_match( '/WHERE id = (\d+)/', $query, $m ) ) {
			$row = $this->groups[ (int) $m[1] ] ?? null;
			if ( ! is_array( $row ) || 1 !== (int) ( $row['active'] ?? 1 ) || null !== ( $row['deleted_at'] ?? null ) ) {
				return null;
			}
			return $row;
		}
		if ( str_contains( $query, 'clm_participants' ) && 1 === preg_match( "/WHERE id = '([^']+)'/", $query, $m ) ) {
			return $this->participants[ $m[1] ] ?? null;
		}
		if ( str_contains( $query, 'clm_field_service_reports' ) && 1 === preg_match( "/participant_id = '([^']+)' AND month = (\d+) AND year = (\d+)/", $query, $m ) ) {
			foreach ( $this->reports as $row ) {
				if ( $row['participant_id'] === $m[1] && (int) $row['month'] === (int) $m[2] && (int) $row['year'] === (int) $m[3] ) {
					return $row;
				}
			}
			return null;
		}
		if ( str_contains( $query, 'clm_notifications' ) ) {
			if ( 1 === preg_match( "/id = '([^']+)' AND recipient_participant_id = '([^']+)'/", $query, $m ) ) {
				$row = $this->notifications[ $m[1] ] ?? null;
				return is_array( $row ) && $row['recipient_participant_id'] === $m[2] ? $row : null;
			}
			if ( 1 === preg_match( "/recipient_participant_id = '([^']+)' ORDER BY/", $query, $m ) ) {
				$rows = array_values(
					array_filter(
						$this->notifications,
						static fn( array $row ): bool => $row['recipient_participant_id'] === $m[1]
					)
				);
				usort(
					$rows,
					static fn( array $a, array $b ): int => strcmp( (string) $b['created_at'], (string) $a['created_at'] )
						?: strcmp( (string) $b['id'], (string) $a['id'] )
				);
				return $rows[0] ?? null;
			}
		}
		if ( str_contains( $query, 'clm_mobile_devices' ) && 1 === preg_match( "/inbox_check_token = '([^']+)'/", $query, $m ) ) {
			$now = gmdate( 'Y-m-d H:i:s' );
			foreach ( $this->devices as $dev ) {
				if (
					( $dev['inbox_check_token'] ?? null ) === $m[1]
					&& null === ( $dev['revoked_at'] ?? null )
					&& (string) ( $dev['refresh_expires_at'] ?? '' ) >= $now
				) {
					return $dev;
				}
			}
			return null;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $query, string $output = 'OBJECT' ): array {
		unset( $output );
		$this->queries[] = $query;
		if ( str_contains( $query, 'clm_participants' ) && 1 === preg_match( '/id IN \(([^)]+)\)/', $query, $m ) ) {
			$ids = self::quotedList( $m[1] );
			$out = array();
			foreach ( $ids as $id ) {
				$p = $this->participants[ $id ] ?? null;
				if ( is_array( $p ) && 1 === (int) ( $p['active'] ?? 1 ) ) {
					$out[] = array( 'id' => $id );
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'clm_notifications' ) && 1 === preg_match( "/recipient_participant_id = '([^']+)'/", $query, $m ) ) {
			$pid         = $m[1];
			$unread_only = str_contains( $query, 'AND read_at IS NULL' );
			$limit       = 1 === preg_match( '/LIMIT (\d+)/', $query, $lm ) ? (int) $lm[1] : 100;
			$rows        = array_values(
				array_filter(
					$this->notifications,
					static fn( array $row ): bool => $row['recipient_participant_id'] === $pid && ( ! $unread_only || null === $row['read_at'] )
				)
			);
			usort(
				$rows,
				static fn( array $a, array $b ): int => strcmp( (string) $b['created_at'], (string) $a['created_at'] )
					?: strcmp( (string) $b['id'], (string) $a['id'] )
			);
			return array_slice( $rows, 0, $limit );
		}
		return array();
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		unset( $format );
		$this->queries[] = 'INSERT ' . $table;
		if ( str_ends_with( $table, 'clm_notifications' ) ) {
			if ( '' !== $this->fail_insert_for_recipient && $data['recipient_participant_id'] === $this->fail_insert_for_recipient ) {
				$this->last_error = 'forced failure';
				return false;
			}
			$this->notifications[ (string) $data['id'] ] = $data;
			return 1;
		}
		if ( str_ends_with( $table, 'clm_field_service_reports' ) ) {
			$this->reports[ (string) $data['id'] ] = $data;
			return 1;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int|false {
		unset( $format, $where_format );
		$this->queries[] = 'UPDATE ' . $table;
		if ( str_ends_with( $table, 'clm_notifications' ) ) {
			$id = (string) ( $where['id'] ?? '' );
			if ( ! isset( $this->notifications[ $id ] ) ) {
				return 0;
			}
			if ( isset( $where['recipient_participant_id'] ) && $this->notifications[ $id ]['recipient_participant_id'] !== $where['recipient_participant_id'] ) {
				return 0;
			}
			$this->notifications[ $id ] = array_merge( $this->notifications[ $id ], $data );
			return 1;
		}
		if ( str_ends_with( $table, 'clm_field_service_reports' ) ) {
			$id = (string) ( $where['id'] ?? '' );
			if ( ! isset( $this->reports[ $id ] ) ) {
				return 0;
			}
			$this->reports[ $id ] = array_merge( $this->reports[ $id ], $data );
			return 1;
		}
		return 0;
	}

	public function query( string $query ): int|false {
		$this->queries[] = $query;
		if ( in_array( $query, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) || str_contains( $query, 'SAVEPOINT' ) ) {
			return 0;
		}
		if ( str_contains( $query, 'UPDATE' ) && str_contains( $query, 'clm_notifications' ) && 1 === preg_match( "/SET read_at = '([^']+)' WHERE recipient_participant_id = '([^']+)' AND read_at IS NULL/", $query, $m ) ) {
			$count = 0;
			foreach ( $this->notifications as $id => $row ) {
				if ( $row['recipient_participant_id'] === $m[2] && null === $row['read_at'] ) {
					$this->notifications[ $id ]['read_at'] = $m[1];
					++$count;
				}
			}
			return $count;
		}
		if ( str_contains( $query, 'DELETE FROM' ) && str_contains( $query, 'clm_notifications' ) ) {
			if ( 1 === preg_match( "/recipient_participant_id = '([^']+)' OR subject_participant_id = '([^']+)'/", $query, $m ) ) {
				$count = 0;
				foreach ( $this->notifications as $id => $row ) {
					if ( $row['recipient_participant_id'] === $m[1] || $row['subject_participant_id'] === $m[2] ) {
						unset( $this->notifications[ $id ] );
						++$count;
					}
				}
				return $count;
			}
			if ( 1 === preg_match( "/created_at < '([^']+)'/", $query, $m ) ) {
				$count = 0;
				foreach ( $this->notifications as $id => $row ) {
					if ( (string) $row['created_at'] < $m[1] ) {
						unset( $this->notifications[ $id ] );
						++$count;
					}
				}
				return $count;
			}
		}
		if ( str_contains( $query, 'SET inbox_check_token = ' ) && 1 === preg_match( "/SET inbox_check_token = '([^']+)' WHERE id = '([^']+)'$/", $query, $m ) ) {
			$did = $m[2];
			if ( isset( $this->devices[ $did ] ) ) {
				$this->devices[ $did ]['inbox_check_token'] = $m[1];
				return 1;
			}
			return 0;
		}
		if ( str_contains( $query, 'SET inbox_check_token = NULL' ) && 1 === preg_match( "/WHERE id = '([^']+)'/", $query, $m ) ) {
			if ( isset( $this->devices[ $m[1] ] ) ) {
				$this->devices[ $m[1] ]['inbox_check_token'] = null;
				return 1;
			}
			return 0;
		}
		return 0;
	}

	/** @return list<string> */
	private static function quotedList( string $sql ): array {
		preg_match_all( "/'([^']*)'/", $sql, $m );
		return $m[1];
	}
}

final class NotificationsTest extends TestCase {
	private mixed $originalWpdb;
	private mixed $originalCryptoKey;
	private mixed $originalMobileDevice;
	private mixed $originalUuidCounter;
	private mixed $originalScheduled;
	private mixed $originalSingleEvents;
	private mixed $originalCronSpawns;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb         = $GLOBALS['wpdb'] ?? null;
		$this->originalCryptoKey    = defined( 'CLM_OVERSEER_ENCRYPTION_KEY' ) ? CLM_OVERSEER_ENCRYPTION_KEY : null;
		$this->originalMobileDevice = ( new ReflectionProperty( Mobile::class, 'device' ) )->getValue();
		$this->originalUuidCounter  = $GLOBALS['clm_test_uuid_counter'] ?? null;
		$this->originalScheduled    = $GLOBALS['clm_test_scheduled'] ?? null;
		$this->originalSingleEvents = $GLOBALS['clm_test_single_events'] ?? null;
		$this->originalCronSpawns   = $GLOBALS['clm_test_cron_spawns'] ?? null;
		$GLOBALS['clm_test_uuid_counter'] = 0;
		if ( ! defined( 'CLM_OVERSEER_ENCRYPTION_KEY' ) ) {
			define( 'CLM_OVERSEER_ENCRYPTION_KEY', str_repeat( "\x37", 32 ) );
		}
		$GLOBALS['clm_test_scheduled']     = array();
		$GLOBALS['clm_test_single_events'] = array();
		$GLOBALS['clm_test_cron_spawns']   = 0;
		Notifications::reset_table_exists_cache();
		\CLM\OverseerSuite\Web_Push::reset_runtime_caches_for_tests();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, $this->originalMobileDevice );
		if ( null === $this->originalUuidCounter ) {
			unset( $GLOBALS['clm_test_uuid_counter'] );
		} else {
			$GLOBALS['clm_test_uuid_counter'] = $this->originalUuidCounter;
		}
		$GLOBALS['clm_test_scheduled']     = $this->originalScheduled;
		$GLOBALS['clm_test_single_events'] = $this->originalSingleEvents;
		$GLOBALS['clm_test_cron_spawns']   = $this->originalCronSpawns;
		Notifications::reset_table_exists_cache();
		\CLM\OverseerSuite\Web_Push::reset_runtime_caches_for_tests();
		parent::tearDown();
	}

	public function test_schema_contract_and_contract_fixture_match(): void {
		self::assertSame( 'wp_clm_notifications', Installer::table( 'notifications' ) );
		$installer = file_get_contents( __DIR__ . '/../src/Installer.php' );
		self::assertIsString( $installer );
		self::assertStringContainsString( "CREATE TABLE {\$tables['notifications']} (", $installer );
		self::assertStringContainsString( 'request_id varchar(64) NULL,', $installer );
		self::assertStringContainsString( 'KEY kind_request_unread (kind,request_id,read_at),', $installer );
		self::assertStringContainsString( "'notifications'                         => array( 'id', 'recipient_participant_id', 'subject_participant_id', 'request_id' ),", $installer );
		self::assertStringContainsString( 'inbox_check_token char(64) NULL', $installer );
		self::assertStringContainsString( 'notify_inbox tinyint(1) unsigned NOT NULL DEFAULT 1', $installer );
		self::assertStringContainsString( 'inbox_pending tinyint(1) unsigned NOT NULL DEFAULT 0', $installer );

		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../../../contracts/fixtures/mobile-inbox-v1.json' ), true );
		self::assertIsArray( $fixture );
		self::assertCount( 4, $fixture['inbox']['items'] );
		self::assertSame( 3, $fixture['inbox']['unreadCount'] );
		self::assertSame( $fixture['inbox']['version'], $fixture['versionResponse']['version'] );
	}

	public function test_field_service_report_notifies_overseer_and_assistant_without_figures_and_excludes_self(): void {
		$db               = new NotificationsFakeWpdb();
		$GLOBALS['wpdb']  = $db;
		$db->groups[1]    = array(
			'id'                       => 1,
			'active'                   => 1,
			'deleted_at'               => null,
			'primary_participant_id'   => 'p-overseer',
			'assistant_participant_id' => 'p-assistant',
		);
		$db->participants = array(
			'p-overseer'  => array( 'id' => 'p-overseer', 'first_name' => 'Sam', 'last_name' => 'Overseer', 'gender' => 'M', 'active' => 1 ),
			'p-assistant' => array( 'id' => 'p-assistant', 'first_name' => 'Alex', 'last_name' => 'Assistant', 'gender' => 'M', 'active' => 1 ),
			'p-member'    => array( 'id' => 'p-member', 'first_name' => 'Jane', 'last_name' => 'Smith', 'gender' => 'F', 'active' => 1 ),
		);

		Notifications::record_report_submitted( 'p-member', 1, 11, 2026, 'p-member', false );

		self::assertCount( 2, $db->notifications );
		$overseer_inbox  = Notifications::list_for_participant( 'p-overseer' );
		$assistant_inbox = Notifications::list_for_participant( 'p-assistant' );
		self::assertSame( 1, $overseer_inbox['unreadCount'] );
		self::assertSame( 1, $assistant_inbox['unreadCount'] );
		self::assertSame( 'Field service report', $overseer_inbox['items'][0]['title'] );
		self::assertSame( 'Jane Smith sent her report for November 2026.', $overseer_inbox['items'][0]['body'] );
		self::assertSame( 'field_service', $overseer_inbox['items'][0]['targetTab'] );
		self::assertSame( 11, $overseer_inbox['items'][0]['month'] );
		self::assertSame( 2026, $overseer_inbox['items'][0]['year'] );

		// Encrypted at rest: name and month text must not appear in ciphertext.
		foreach ( $db->notifications as $raw_row ) {
			self::assertStringNotContainsString( 'Jane Smith', (string) $raw_row['payload_encrypted'] );
			self::assertStringNotContainsString( 'November 2026', (string) $raw_row['payload_encrypted'] );
		}

		// When the assistant submits their own report, only the primary overseer is notified.
		Notifications::record_report_submitted( 'p-assistant', 1, 11, 2026, 'p-assistant', true );
		$overseer_inbox  = Notifications::list_for_participant( 'p-overseer' );
		$assistant_inbox = Notifications::list_for_participant( 'p-assistant' );
		self::assertSame( 2, $overseer_inbox['unreadCount'] );
		self::assertSame( 1, $assistant_inbox['unreadCount'] );
		$titles = array_column( $overseer_inbox['items'], 'title' );
		$bodies = array_column( $overseer_inbox['items'], 'body' );
		self::assertContains( 'Field service report updated', $titles );
		self::assertContains( 'Alex Assistant updated his report for November 2026.', $bodies );
	}

	public function test_field_service_submit_for_participant_notifies_only_when_report_created_or_adjusted(): void {
		$db               = new NotificationsFakeWpdb();
		$GLOBALS['wpdb']  = $db;
		$db->groups[1]    = array(
			'id'                       => 1,
			'active'                   => 1,
			'deleted_at'               => null,
			'primary_participant_id'   => 'p-overseer',
			'assistant_participant_id' => 'p-assistant',
		);
		$db->participants = array(
			'p-overseer'  => array(
				'id'             => 'p-overseer',
				'group_id'       => 1,
				'first_name'     => 'Sam',
				'last_name'      => 'Overseer',
				'gender'         => 'M',
				'active'         => 1,
				'join_date'      => null,
				'leave_date'     => null,
				'pioneer_status' => 'none',
			),
			'p-assistant' => array(
				'id'             => 'p-assistant',
				'group_id'       => 1,
				'first_name'     => 'Alex',
				'last_name'      => 'Assistant',
				'gender'         => 'M',
				'active'         => 1,
				'join_date'      => null,
				'leave_date'     => null,
				'pioneer_status' => 'none',
			),
			'p-member'    => array(
				'id'             => 'p-member',
				'group_id'       => 1,
				'first_name'     => 'Jane',
				'last_name'      => 'Smith',
				'gender'         => 'F',
				'active'         => 1,
				'join_date'      => null,
				'leave_date'     => null,
				'pioneer_status' => 'none',
			),
		);

		$initial = array(
			'ministry'     => true,
			'bibleStudies' => 1,
			'hours'        => null,
			'pioneerAux'   => false,
			'remarks'      => 'First study',
		);
		Field_Service::submit_for_participant( 'p-member', 11, 2026, $initial, 'p-member' );
		self::assertCount( 2, $db->notifications );
		$overseer_inbox = Notifications::list_for_participant( 'p-overseer' );
		self::assertSame( 1, $overseer_inbox['unreadCount'] );
		self::assertSame( 'Field service report', $overseer_inbox['items'][0]['title'] );
		self::assertSame( 'Jane Smith sent her report for November 2026.', $overseer_inbox['items'][0]['body'] );

		// Re-saving identical values does not spam another notification.
		Field_Service::submit_for_participant( 'p-member', 11, 2026, $initial, 'p-member' );
		self::assertCount( 2, $db->notifications );

		// Adjusting the report notifies overseer and assistant without disclosing report figures.
		Field_Service::submit_for_participant(
			'p-member',
			11,
			2026,
			array(
				'ministry'     => true,
				'bibleStudies' => 2,
				'hours'        => 15,
				'pioneerAux'   => true,
				'remarks'      => 'Auxiliary pioneer this month',
			),
			'p-member'
		);
		self::assertCount( 4, $db->notifications );
		$overseer_inbox  = Notifications::list_for_participant( 'p-overseer' );
		$assistant_inbox = Notifications::list_for_participant( 'p-assistant' );
		self::assertSame( 2, $overseer_inbox['unreadCount'] );
		self::assertSame( 2, $assistant_inbox['unreadCount'] );
		$titles = array_column( $overseer_inbox['items'], 'title' );
		$bodies = array_column( $overseer_inbox['items'], 'body' );
		self::assertContains( 'Field service report updated', $titles );
		self::assertContains( 'Jane Smith updated her report for November 2026.', $bodies );
		foreach ( $overseer_inbox['items'] as $item ) {
			self::assertStringNotContainsString( '15', (string) $item['body'] );
			self::assertStringNotContainsString( 'Auxiliary pioneer', (string) $item['body'] );
		}
	}

	public function test_a_group_overseer_is_not_told_about_his_own_report_sent_by_a_delegate(): void {
		$db               = new NotificationsFakeWpdb();
		$GLOBALS['wpdb']  = $db;
		$db->groups[1]    = array(
			'id'                       => 1,
			'active'                   => 1,
			'deleted_at'               => null,
			'primary_participant_id'   => 'p-overseer',
			'assistant_participant_id' => 'p-assistant',
		);
		$db->participants = array(
			'p-overseer'  => array( 'id' => 'p-overseer', 'first_name' => 'Tom', 'last_name' => 'Overseer', 'gender' => 'M', 'active' => 1 ),
			'p-assistant' => array( 'id' => 'p-assistant', 'first_name' => 'Alex', 'last_name' => 'Assistant', 'gender' => 'M', 'active' => 1 ),
			'p-family'    => array( 'id' => 'p-family', 'first_name' => 'Mary', 'last_name' => 'Overseer', 'gender' => 'F', 'active' => 1 ),
		);

		// His wife's device reports for him (Report_Delegates / family head).
		Notifications::record_report_submitted( 'p-overseer', 1, 10, 2026, 'p-family', false );

		self::assertSame( 0, Notifications::list_for_participant( 'p-overseer' )['unreadCount'] );
		$assistant_inbox = Notifications::list_for_participant( 'p-assistant' );
		self::assertSame( 1, $assistant_inbox['unreadCount'] );
		self::assertSame( 'Tom Overseer sent his report for October 2026.', $assistant_inbox['items'][0]['body'] );
		self::assertCount( 1, $db->notifications );
	}

	public function test_a_group_leader_s_fill_in_names_him_in_the_other_leader_s_alert(): void {
		$db               = new NotificationsFakeWpdb();
		$GLOBALS['wpdb']  = $db;
		$db->groups[1]    = array(
			'id'                       => 1,
			'active'                   => 1,
			'deleted_at'               => null,
			'primary_participant_id'   => 'p-overseer',
			'assistant_participant_id' => 'p-assistant',
		);
		$db->participants = array(
			'p-overseer'  => array( 'id' => 'p-overseer', 'first_name' => 'Philip', 'last_name' => 'Palmer', 'gender' => 'M', 'active' => 1 ),
			'p-assistant' => array( 'id' => 'p-assistant', 'first_name' => 'Alex', 'last_name' => 'Assistant', 'gender' => 'M', 'active' => 1 ),
			'p-sipho'     => array( 'id' => 'p-sipho', 'first_name' => 'Sipho', 'last_name' => 'Zulu', 'gender' => 'M', 'active' => 1 ),
		);

		Notifications::record_report_submitted( 'p-sipho', 1, 11, 2026, 'p-overseer', false, true );

		self::assertSame( 0, Notifications::list_for_participant( 'p-overseer' )['unreadCount'], 'Never the leader who filled it in.' );
		self::assertSame( 0, Notifications::list_for_participant( 'p-sipho' )['unreadCount'] );
		$item = Notifications::list_for_participant( 'p-assistant' )['items'][0];
		self::assertSame( 'report_submitted', $item['kind'] );
		self::assertSame( 'Field service report', $item['title'] );
		self::assertSame( 'Philip Palmer filled in Sipho Zulu\'s report for November 2026.', $item['body'] );
		self::assertSame( array( 11, 2026 ), array( $item['month'], $item['year'] ) );

		// Names that cannot be read still give a plain sentence, with the leader's role.
		$db->notifications = array();
		unset( $db->participants['p-overseer'] );
		$db->participants['p-sipho']['first_name'] = '';
		$db->participants['p-sipho']['last_name']  = '';
		Notifications::record_report_submitted( 'p-sipho', 1, 11, 2026, 'p-overseer', false, true );
		self::assertSame( 'The group overseer filled in a group member\'s report for November 2026.', Notifications::list_for_participant( 'p-assistant' )['items'][0]['body'] );

		$db->notifications                         = array();
		$db->participants['p-overseer']            = array( 'id' => 'p-overseer', 'first_name' => 'Philip', 'last_name' => 'Palmer', 'gender' => 'M', 'active' => 1 );
		$db->participants['p-assistant']['first_name'] = '';
		$db->participants['p-assistant']['last_name']  = '';
		Notifications::record_report_submitted( 'p-sipho', 1, 11, 2026, 'p-assistant', false, true );
		self::assertSame( 'The assistant overseer filled in a group member\'s report for November 2026.', Notifications::list_for_participant( 'p-overseer' )['items'][0]['body'] );

		// Someone who no longer leads the group by the time the alert is written.
		$db->notifications = array();
		Notifications::record_report_submitted( 'p-sipho', 1, 11, 2026, 'p-former', false, true );
		self::assertSame( 'Someone filled in a group member\'s report for November 2026.', Notifications::list_for_participant( 'p-overseer' )['items'][0]['body'] );
	}

	public function test_event_writes_record_no_inbox_items(): void {
		// WordPress refuses an event change that would cancel, reinstate or move a week holding
		// assignments or support duties (calendar_assignments_locked), so events notify nobody.
		$source = (string) file_get_contents( __DIR__ . '/../includes/Domain/Events.php' );
		self::assertStringContainsString( 'calendar_assignments_locked', $source );
		self::assertStringNotContainsString( 'Notifications::', $source );
	}

	public function test_assignment_events_cover_assigned_removed_moved_and_skip_past_only(): void {
		$db              = new NotificationsFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$today           = new DateTimeImmutable( \CLM\OverseerSuite\Domain\Input::today() );
		$future_1        = $today->modify( '+7 days' )->format( 'Y-m-d' );
		$future_2        = $today->modify( '+14 days' )->format( 'Y-m-d' );
		$past            = $today->modify( '-7 days' )->format( 'Y-m-d' );

		Notifications::record_assignment_events(
			array(
				array(
					'recipientId'    => 'p-1',
					'kind'           => 'assignment_assigned',
					'category'       => 'midweek_part',
					'label'          => 'Bible Reading',
					'occurrenceDate' => $future_1,
					'previousDate'   => null,
				),
				array(
					'recipientId'    => 'p-1',
					'kind'           => 'assignment_moved',
					'category'       => 'public_talk',
					'label'          => 'Public talk speaker',
					'occurrenceDate' => $future_2,
					'previousDate'   => $future_1,
					'context'        => 'No. 12 — Living in Peace',
				),
				array(
					'recipientId'    => 'p-1',
					'kind'           => 'assignment_removed',
					'category'       => 'support_duty',
					'label'          => 'Audio',
					'occurrenceDate' => $future_1,
					'previousDate'   => null,
				),
				array(
					'recipientId'    => 'p-1',
					'kind'           => 'assignment_assigned',
					'category'       => 'field_service_meeting',
					'label'          => 'Midweek — Group 1',
					'occurrenceDate' => null,
					'previousDate'   => null,
					'context'        => 'Wednesdays at 09:00',
				),
				array(
					'recipientId'    => 'p-1',
					'kind'           => 'assignment_assigned',
					'category'       => 'away_talk',
					'label'          => 'Away talk at Pastville',
					'occurrenceDate' => $past,
					'previousDate'   => null,
				),
			)
		);

		$inbox = Notifications::list_for_participant( 'p-1' );
		self::assertCount( 4, $inbox['items'] );
		self::assertSame( 4, $inbox['unreadCount'] );
		$kinds = array_column( $inbox['items'], 'kind' );
		self::assertContains( 'assignment_assigned', $kinds );
		self::assertContains( 'assignment_moved', $kinds );
		self::assertContains( 'assignment_removed', $kinds );
		foreach ( $inbox['items'] as $item ) {
			self::assertStringNotContainsString( 'Pastville', $item['body'] );
		}
	}

	public function test_a_notice_that_could_not_be_stored_is_reported_and_the_others_are_still_sent(): void {
		$db               = new NotificationsFakeWpdb();
		$GLOBALS['wpdb']  = $db;
		$future           = ( new DateTimeImmutable( \CLM\OverseerSuite\Domain\Input::today() ) )->modify( '+7 days' )->format( 'Y-m-d' );
		$event            = static fn( string $pid ): array => array(
			'recipientId'    => $pid,
			'kind'           => 'assignment_assigned',
			'category'       => 'midweek_part',
			'label'          => 'Bible Reading',
			'occurrenceDate' => $future,
			'previousDate'   => null,
		);
		$db->participants = array();
		foreach ( array( 'p-first', 'p-second', 'p-third' ) as $pid ) {
			$db->participants[ $pid ] = array( 'id' => $pid, 'active' => 1 );
		}
		$db->fail_insert_for_recipient = 'p-second';

		$reports  = array();
		$listener = static function ( mixed $stage, mixed $source ) use ( &$reports ): void {
			$reports[] = array( $stage, $source );
		};
		add_action( 'clm_overseer_internal_error', $listener, 10, 2 );
		try {
			Notifications::record_assignment_events( array_map( $event, array( 'p-first', 'p-second', 'p-third' ) ) );
		} finally {
			remove_action( 'clm_overseer_internal_error', $listener, 10 );
		}

		self::assertSame( array( 'p-first', 'p-third' ), array_values( array_column( $db->notifications, 'recipient_participant_id' ) ) );
		self::assertSame( array( array( 'notifications_record', 'assignment_failed' ) ), $reports );

		// Nobody is told after the refused person here, so only the clean-up at the end can clear the error.
		Notifications::record_assignment_events( array( $event( 'p-second' ) ) );
		self::assertSame( '', $db->last_error );
	}

	public function test_mark_read_isolation_version_token_and_cleanup(): void {
		$db              = new NotificationsFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$future          = ( new DateTimeImmutable( \CLM\OverseerSuite\Domain\Input::today() ) )->modify( '+5 days' )->format( 'Y-m-d' );

		Notifications::record_assignment_events(
			array(
				array(
					'recipientId'    => 'p-a',
					'kind'           => 'assignment_assigned',
					'category'       => 'midweek_part',
					'label'          => 'Initial Call',
					'occurrenceDate' => $future,
					'previousDate'   => null,
				),
				array(
					'recipientId'    => 'p-b',
					'kind'           => 'assignment_assigned',
					'category'       => 'away_talk',
					'label'          => 'Away talk at South',
					'occurrenceDate' => $future,
					'previousDate'   => null,
				),
			)
		);

		$db->devices['dev-a'] = array(
			'id'                 => 'dev-a',
			'participant_id'     => 'p-a',
			'mode'               => 'participant',
			'scopes'             => 'session:self assignments:self',
			'inbox_check_token'  => null,
			'revoked_at'         => null,
			'refresh_expires_at' => '2999-01-01 00:00:00',
		);
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, $db->devices['dev-a'] );

		$inbox_a = Mobile::inbox();
		self::assertSame( 1, $inbox_a['unreadCount'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', (string) $inbox_a['versionToken'] );

		$token = (string) $inbox_a['versionToken'];
		// Only a keyed hash of the token is kept, and the device gets the same token every time.
		self::assertNotSame( $token, $db->devices['dev-a']['inbox_check_token'] );
		self::assertSame( Crypto::token_hash( $token, 'mobile.inbox-check' ), $db->devices['dev-a']['inbox_check_token'] );
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, $db->devices['dev-a'] );
		self::assertSame( $token, Mobile::inbox()['versionToken'] );
		self::assertSame( array( 'version' => '' ), Mobile::inbox_version( array( 'token' => (string) $db->devices['dev-a']['inbox_check_token'] ) ) );

		$ver_res = Mobile::inbox_version( array( 'token' => $token ) );
		self::assertSame( $inbox_a['version'], $ver_res['version'] );
		self::assertSame( array( 'version' => '' ), Mobile::inbox_version( array( 'token' => str_repeat( '0', 64 ) ) ) );

		$b_list = Notifications::list_for_participant( 'p-b' );
		$b_id   = (string) $b_list['items'][0]['id'];
		try {
			Mobile::mark_inbox_read( $b_id );
			self::fail( 'Expected cross-participant mark_inbox_read to throw 404.' );
		} catch ( Domain_Error $e ) {
			self::assertSame( 404, $e->status() );
		}

		$after_read = Mobile::mark_inbox_read( (string) $inbox_a['items'][0]['id'] );
		self::assertSame( 0, $after_read['unreadCount'] );
		self::assertNotSame( $inbox_a['version'], $after_read['version'] );
		self::assertSame( $after_read['version'], Mobile::inbox_version( array( 'token' => $token ) )['version'] );

		// Participant deletion removes p-b's inbox notifications.
		Notifications::delete_for_participant( 'p-b' );
		self::assertCount( 0, Notifications::list_for_participant( 'p-b' )['items'] );

		// Retention purges rows older than 30 days.
		$a_id                                     = (string) $inbox_a['items'][0]['id'];
		$db->notifications[ $a_id ]['created_at'] = '2020-01-01 00:00:00';
		self::assertSame( 1, Notifications::purge_retention() );
		self::assertCount( 0, Notifications::list_for_participant( 'p-a' )['items'] );

		// Revoked device token yields empty version.
		$db->devices['dev-a']['revoked_at'] = '2026-12-01 00:00:00';
		self::assertSame( array( 'version' => '' ), Mobile::inbox_version( array( 'token' => $token ) ) );
	}

	public function test_queued_events_wait_for_commit_and_a_rolled_back_row_sends_nothing(): void {
		$db              = new NotificationsFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$future          = ( new DateTimeImmutable( \CLM\OverseerSuite\Domain\Input::today() ) )->modify( '+5 days' )->format( 'Y-m-d' );
		$event           = static fn( string $pid ): array => array(
			'recipientId'    => $pid,
			'kind'           => 'assignment_assigned',
			'category'       => 'public_talk',
			'label'          => 'Public talk speaker',
			'occurrenceDate' => $future,
			'previousDate'   => null,
		);

		// An Autofill or import: one outer transaction, a savepoint per talk.
		Db::transaction(
			static function () use ( $db, $event ): void {
				Db::transaction( static fn() => Notifications::queue_assignment_events( array( $event( 'p-kept' ) ) ) );
				try {
					Db::transaction(
						static function () use ( $event ): never {
							Notifications::queue_assignment_events( array( $event( 'p-dropped' ) ) );
							throw new RuntimeException( 'row failed' );
						}
					);
				} catch ( RuntimeException ) {
					// The batch records a row error and carries on.
				}
				self::assertSame( array(), $db->notifications, 'Inbox rows were written inside the open batch transaction.' );
			}
		);

		self::assertSame( array( 'p-kept' ), array_values( array_column( $db->notifications, 'recipient_participant_id' ) ) );

		// Outside a transaction the events are recorded at once.
		Notifications::queue_assignment_events( array( $event( 'p-direct' ) ) );
		self::assertCount( 1, Notifications::list_for_participant( 'p-direct' )['items'] );
	}

	public function test_every_inbox_emitter_records_only_after_the_outermost_commit(): void {
		$root  = __DIR__ . '/../includes';
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		$found = 0;
		foreach ( $files as $file ) {
			$path = (string) $file;
			if ( ! str_ends_with( $path, '.php' ) || str_ends_with( $path, '/Domain/Notifications.php' ) ) {
				continue;
			}
			$lines = file( $path );
			self::assertIsArray( $lines );
			foreach ( $lines as $index => $line ) {
				if ( ! str_contains( $line, 'Notifications::record_' ) ) {
					continue;
				}
				++$found;
				$before = implode( '', array_slice( $lines, max( 0, $index - 3 ), min( 3, $index ) ) );
				self::assertStringContainsString(
					'Db::after_commit(',
					$before,
					sprintf( '%s:%d records inbox items directly; use Notifications::queue_assignment_events() or Db::after_commit().', basename( $path ), $index + 1 )
				);
			}
		}
		self::assertGreaterThan( 0, $found );
	}

	public function test_long_copy_is_clipped_within_the_client_limits_and_keeps_the_date(): void {
		$db              = new NotificationsFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$future          = ( new DateTimeImmutable( \CLM\OverseerSuite\Domain\Input::today() ) )->modify( '+6 days' );

		Notifications::record_assignment_events(
			array(
				array(
					'recipientId'    => 'p-long',
					'kind'           => 'assignment_removed',
					'category'       => 'midweek_part',
					'label'          => str_repeat( 'Lección — ', 60 ),
					'occurrenceDate' => $future->format( 'Y-m-d' ),
					'previousDate'   => null,
					'context'        => str_repeat( 'Ünterwegs ', 30 ),
				),
			)
		);
		$item = Notifications::list_for_participant( 'p-long' )['items'][0];
		self::assertLessThanOrEqual( Notifications::MAX_BODY_CHARS, mb_strlen( $item['body'], 'UTF-8' ) );
		self::assertStringStartsWith( 'You are no longer assigned to Lección — ', $item['body'] );
		self::assertStringContainsString( '…', $item['body'] );
		self::assertStringEndsWith( ' on ' . $future->format( 'D j M Y' ) . '.', $item['body'] );
		self::assertTrue( mb_check_encoding( $item['body'], 'UTF-8' ) );

		$db->groups[3]    = array(
			'id'                       => 3,
			'active'                   => 1,
			'deleted_at'               => null,
			'primary_participant_id'   => 'p-overseer',
			'assistant_participant_id' => null,
		);
		$db->participants = array(
			'p-overseer' => array( 'id' => 'p-overseer', 'first_name' => 'Sam', 'last_name' => 'Overseer', 'gender' => 'M', 'active' => 1 ),
			'p-member'   => array( 'id' => 'p-member', 'first_name' => str_repeat( 'Ñame ', 120 ), 'last_name' => 'Smith', 'gender' => 'F', 'active' => 1 ),
		);
		Notifications::record_report_submitted( 'p-member', 3, 11, 2026, 'p-member' );
		$report = Notifications::list_for_participant( 'p-overseer' )['items'][0];
		self::assertLessThanOrEqual( Notifications::MAX_BODY_CHARS, mb_strlen( $report['body'], 'UTF-8' ) );
		self::assertStringEndsWith( ' sent her report for November 2026.', $report['body'] );
	}

	public function test_stored_rows_are_clipped_and_an_unknown_target_tab_reads_as_assignments(): void {
		$db              = new NotificationsFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		$fixture         = json_decode( (string) file_get_contents( __DIR__ . '/../../../contracts/fixtures/mobile-inbox-edge-v1.json' ), true );
		self::assertIsArray( $fixture );
		self::assertSame( Notifications::MAX_TITLE_CHARS, $fixture['serverLimits']['title'] );
		self::assertSame( Notifications::MAX_BODY_CHARS, $fixture['serverLimits']['body'] );

		$stored = array(
			'n-target-null'    => array( 'targetTab' => null ),
			'n-target-unknown' => array( 'targetTab' => 'territories' ),
			'n-too-long'       => array(
				'targetTab' => 'assignments',
				'title'     => str_repeat( 'T', 200 ),
				'body'      => str_repeat( 'é', 600 ),
			),
		);
		$minute = 0;
		foreach ( $stored as $id => $override ) {
			$payload                    = $override + array(
				'title'          => 'New assignment',
				'body'           => 'Bible Reading on Thu 10 Dec 2026.',
				'occurrenceDate' => null,
				'previousDate'   => null,
				'month'          => null,
				'year'           => null,
			);
			$db->notifications[ $id ] = array(
				'id'                       => $id,
				'recipient_participant_id' => 'p-edge',
				'kind'                     => 'assignment_assigned',
				'category'                 => 'midweek_part',
				'subject_participant_id'   => null,
				'occurrence_date'          => null,
				'payload_encrypted'        => Security::encrypt_json( $payload, 'notifications.payload', $id, null ),
				'created_at'               => sprintf( '2026-12-01 08:%02d:00', $minute++ ),
				'read_at'                  => null,
			);
		}

		$items = array_column( Notifications::list_for_participant( 'p-edge' )['items'], null, 'id' );
		self::assertCount( 3, $items );
		self::assertSame( 'assignments', $items['n-target-null']['targetTab'] );
		self::assertSame( 'assignments', $items['n-target-unknown']['targetTab'] );
		self::assertSame( Notifications::MAX_TITLE_CHARS, mb_strlen( $items['n-too-long']['title'], 'UTF-8' ) );
		self::assertSame( Notifications::MAX_BODY_CHARS, mb_strlen( $items['n-too-long']['body'], 'UTF-8' ) );
		self::assertStringEndsWith( '…', $items['n-too-long']['body'] );

		// The edge fixture's at-the-limit item is exactly what the server can send.
		$at_limit = array_column( $fixture['inbox']['items'], null, 'id' )['notif-at-limit'];
		self::assertSame( Notifications::MAX_TITLE_CHARS, mb_strlen( $at_limit['title'], 'UTF-8' ) );
		self::assertSame( Notifications::MAX_BODY_CHARS, mb_strlen( $at_limit['body'], 'UTF-8' ) );
	}

	public function test_report_reminder_nudge_records_privacy_minimized_inbox_row_and_queues_push(): void {
		$db              = new NotificationsFakeWpdb();
		$GLOBALS['wpdb'] = $db;
		Notifications::reset_table_exists_cache();
		self::assertContains( 'report_reminder_nudge', Notifications::KINDS );

		Notifications::record_report_reminder_nudge( array( 'p-sipho', 'p-sipho', 'p-naledi', '' ), 11, 2026 );

		self::assertCount( 2, $db->notifications );
		$sipho = Notifications::list_for_participant( 'p-sipho' );
		self::assertSame( 1, $sipho['unreadCount'] );
		self::assertSame( 'report_reminder_nudge', $sipho['items'][0]['kind'] );
		self::assertSame( 'field_service_report', $sipho['items'][0]['category'] );
		self::assertSame( 'field_service', $sipho['items'][0]['targetTab'] );
		self::assertSame( 11, $sipho['items'][0]['month'] );
		self::assertSame( 2026, $sipho['items'][0]['year'] );
		self::assertSame( 'Field service report reminder', $sipho['items'][0]['title'] );
		self::assertSame( 'Please send your field service report for November 2026.', $sipho['items'][0]['body'] );

		$naledi = Notifications::list_for_participant( 'p-naledi' );
		self::assertSame( 1, $naledi['unreadCount'] );
		self::assertSame( 'report_reminder_nudge', $naledi['items'][0]['kind'] );

		$push_queries = array_values(
			array_filter(
				$db->queries,
				static fn( string $q ): bool => str_contains( $q, 'SET s.inbox_pending = 1' )
			)
		);
		self::assertNotEmpty( $push_queries, 'Expected Web_Push::queue_inbox_updates() to mark subscribed devices.' );
	}

	public function test_mobile_routes_registers_inbox_endpoints(): void {
		$source = (string) file_get_contents( __DIR__ . '/../includes/Rest/Mobile_Routes.php' );
		self::assertStringContainsString( "'/inbox'", $source );
		self::assertStringContainsString( "'/inbox/(?P<id>[A-Za-z0-9_-]{1,64})/read'", $source );
		self::assertStringContainsString( "'/inbox/read-all'", $source );
		self::assertStringContainsString( "'/inbox/version'", $source );
		self::assertStringContainsString( "'notifyInbox'", $source );
		self::assertTrue( method_exists( Mobile_Routes::class, 'routes' ) );
	}
}
