<?php
/**
 * A congregation with two meeting weeks in February 2030 and one in March, on
 * the plugin's own tables and SQL (SqliteWpdb), for the tests of schedules that
 * stay a draft until they are published.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Support_Digests;

require_once __DIR__ . '/SqliteWpdb.php';

/**
 * Today is Thursday 10 January 2030. The midweek meeting is on Thursday, on
 * Tuesday during a circuit visit, and the weekend meeting on Sunday.
 */
trait DraftScheduleSite {
	private SqliteWpdb $db;
	/** @var array<string,mixed> */
	private array $before = array();

	private const SITE_USER    = 993317;
	private const SITE_GLOBALS = array( 'wpdb', 'clm_test_now', 'clm_test_ssl', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_uuid_counter', 'clm_test_session_token', 'clm_test_sessions', 'clm_test_congregation_profile' );

	/** The week of 4 February, the week of 11 February and the week of 4 March. */
	private const FIRST  = 'week-feb-4';
	private const SECOND = 'week-feb-11';
	private const MARCH  = 'week-mar-4';

	private function openSite( string ...$capabilities ): void {
		foreach ( self::SITE_GLOBALS as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->db                                 = new SqliteWpdb();
		$GLOBALS['wpdb']                          = $this->db;
		$GLOBALS['clm_test_uuid_counter']         = 1;
		$GLOBALS['clm_test_now']                  = '2030-01-10 12:00:00';
		$GLOBALS['clm_test_congregation_profile'] = array();
		$GLOBALS['clm_test_users']                = array( self::SITE_USER => new WP_User( self::SITE_USER, array( Capabilities::ROLE_COORDINATOR ), array_merge( array_fill_keys( Capabilities::all(), false ), array_fill_keys( array( Capabilities::ACCESS_CONSOLE, ...$capabilities ), true ) ) ) );
		$GLOBALS['clm_test_current_user_id']      = self::SITE_USER;
		$GLOBALS['clm_test_ssl']                  = true;
		$GLOBALS['clm_test_session_token']        = 'draft-session';
		$GLOBALS['clm_test_sessions']             = array( self::SITE_USER => array( 'draft-session' => array( 'login' => time(), 'expiration' => time() + HOUR_IN_SECONDS ) ) );
		$this->forget();
		$this->put( 'groups', array( 'id' => 1, 'public_id' => 'g1', 'label' => 'Group 1', 'display_order' => 1 ) );
		$this->db->insert( 'wp_clm_overseer_groups', array( 'user_id' => self::SITE_USER, 'group_id' => 1, 'created_at' => '2030-01-01 00:00:00' ) );
		Access::refresh_user_group_cache( self::SITE_USER );
		foreach ( array( 'ann', 'ben', 'cal', 'dan', 'eli', 'fay' ) as $name ) {
			$this->person( $name );
			$this->app( $name );
		}
		$this->week( self::FIRST, 'FEBRUARY 4-10', 2 );
		$this->week( self::SECOND, 'FEBRUARY 11-17', 2 );
		$this->week( self::MARCH, 'MARCH 4-10', 3 );
	}

	private function closeSite(): void {
		foreach ( self::SITE_GLOBALS as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$this->forget();
	}

	private function forget(): void {
		Support_Digests::reset_operational_week_cache();
		Congregation_Profile::reset();
		Notifications::reset_table_exists_cache();
		$cache = new ReflectionProperty( Access::class, 'group_cache' );
		$cache->setValue( null, array_diff_key( (array) $cache->getValue(), array( self::SITE_USER => true ) ) );
	}

	/** @param array<string,mixed> $row */
	private function put( string $table, array $row, bool $updated = true ): void {
		$row += array( 'created_at' => '2030-01-01 00:00:00' ) + ( $updated ? array( 'updated_at' => '2030-01-01 00:00:00' ) : array() );
		self::assertNotFalse( $this->db->insert( 'wp_clm_' . $table, $row ), $this->db->last_error );
	}

	/**
	 * A publisher called "Ann Example", with the id "ann", who may do everything.
	 *
	 * @param array<string,mixed> $columns
	 */
	private function person( string $id, array $columns = array() ): void {
		$approvals = array_filter( array_column( $this->db->get_results( 'PRAGMA table_info(wp_clm_participants)' ), 'name' ), static fn ( string $column ): bool => str_starts_with( $column, 'is_approved_' ) );
		$this->put( 'participants', $columns + array( 'id' => $id, 'group_id' => 1, 'first_name' => ucfirst( $id ), 'last_name' => 'Example', 'gender' => 'M', 'rating' => 5, 'is_elder' => 1 ) + array_fill_keys( $approvals, 1 ) );
	}

	/** Connects a phone for each of some publishers: only they get a notice. */
	private function app( string ...$participant_ids ): void {
		foreach ( $participant_ids as $id ) {
			$this->put(
				'mobile_devices',
				array(
					'id'                     => 'phone-' . $id,
					'mode'                   => 'participant',
					'participant_id'         => $id,
					'scopes'                 => 'schedule:read session:self assignments:self',
					'public_key_der'         => 'key',
					'public_key_fingerprint' => 'phone-fingerprint-' . $id,
					'access_token_hash'      => 'phone-access-' . $id,
					'access_expires_at'      => '2099-01-01 00:00:00',
					'refresh_token_hash'     => 'phone-refresh-' . $id,
					'refresh_expires_at'     => '2099-01-01 00:00:00',
					'device_name'            => 'Phone',
					'platform'               => 'android',
					'app_version'            => '0.94.0',
					'created_by'             => 1,
				)
			);
		}
	}

	private function week( string $id, string $date, int $month ): void {
		$this->put( 'meeting_weeks', array( 'id' => $id, 'week_date' => $date, 'bible_reading' => 'PSALM ' . $id, 'month' => $month, 'year' => 2030 ) );
	}

	/** @param array<string,mixed> $columns */
	private function event( string $type, string $start, string $end, array $columns = array() ): void {
		$this->put( 'congregation_events', $columns + array( 'id' => $type . $start, 'type' => $type, 'label' => ucfirst( $type ), 'start_date' => $start, 'end_date' => $end ) );
		Support_Digests::reset_operational_week_cache();
	}

	private function publishMonth( string $kind, string $month ): void {
		$this->put( 'schedule_publications', array( 'kind' => $kind, 'month' => $month, 'published_at' => '2030-01-02 08:00:00', 'published_by' => self::SITE_USER ) );
	}

	/**
	 * What the Inbox got since the last call, as "ann: Bible Reading on Thu, 7 Feb 2030."
	 *
	 * @return list<string>
	 */
	private function told(): array {
		$told = array();
		foreach ( $this->db->get_results( 'SELECT * FROM wp_clm_notifications' ) as $row ) {
			$payload = Security::decrypt_json( (string) $row['payload_encrypted'], 'notifications.payload', (string) $row['id'], null );
			$told[]  = $row['recipient_participant_id'] . ': ' . $payload['body'];
		}
		$this->db->query( 'DELETE FROM wp_clm_notifications' );
		sort( $told );
		return $told;
	}
}
