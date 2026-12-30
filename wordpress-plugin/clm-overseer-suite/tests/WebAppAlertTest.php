<?php

declare(strict_types=1);

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/DraftScheduleSite.php';

/**
 * What an alert says on an iPhone, an iPad or a computer: the words that are
 * inside the encrypted notice, read here as only the device can, and who gets
 * none. The tables and the queries are the plugin's own.
 */
final class WebAppAlertTest extends TestCase {
	use DraftScheduleSite {
		openSite as private openDraftSite;
	}

	private const AUTH  = "\x44";
	private const EMPTY = array( 'message' => array( 'type' => 'message', 'tag' => 'clm-message', 'url' => '/clm/app/' ), 'inbox' => array( 'type' => 'inbox', 'tag' => 'clm-inbox', 'url' => '/clm/app/' ) );

	private OpenSSLAsymmetricKey $deviceKey;
	private string $devicePublic = '';
	/** @var array<string,mixed> */
	private array $http = array();
	/** @var array<string,mixed> */
	private array $also = array();

	protected function setUp(): void {
		foreach ( array( 'clm_test_http', 'clm_test_options', 'clm_test_single_events', 'clm_test_actions' ) as $key ) {
			$this->also[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$this->openDraftSite();
		Web_Push::reset_table_exists_cache();
		$this->http                          = $GLOBALS['clm_test_http'];
		$GLOBALS['clm_test_http']['calls']   = array();
		$GLOBALS['clm_test_http']['response'] = array( 'response' => array( 'code' => 201 ), 'headers' => array(), 'body' => '' );
		$key = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
		self::assertNotFalse( $key );
		$this->deviceKey    = $key;
		$this->devicePublic = $this->point( $key );
	}

	protected function tearDown(): void {
		$this->closeSite();
		Web_Push::reset_table_exists_cache();
		Web_Push::reset_runtime_caches_for_tests();
		$GLOBALS['clm_test_http'] = $this->http;
		foreach ( $this->also as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
	}

	private function point( OpenSSLAsymmetricKey $key ): string {
		$ec = openssl_pkey_get_details( $key )['ec'];
		return "\x04" . str_pad( $ec['x'], 32, "\x00", STR_PAD_LEFT ) . str_pad( $ec['y'], 32, "\x00", STR_PAD_LEFT );
	}

	/** Somebody's device, with notifications on. */
	private function device( string $id, ?string $participant, string $platform = 'web', string $mode = 'participant' ): void {
		$this->put(
			'mobile_devices',
			array(
				'id'                     => $id,
				'mode'                   => $mode,
				'participant_id'         => $participant,
				'wp_user_id'             => 'admin' === $mode ? self::SITE_USER : null,
				'scopes'                 => 'schedule:read session:self assignments:self',
				'public_key_der'         => 'key',
				'public_key_fingerprint' => 'fingerprint-' . $id,
				'access_token_hash'      => 'access-' . $id,
				'access_expires_at'      => '2099-01-01 00:00:00',
				'refresh_token_hash'     => 'refresh-' . $id,
				'refresh_expires_at'     => '2099-01-01 00:00:00',
				'device_name'            => $id,
				'platform'               => $platform,
				'app_version'            => '0.94.0',
				'created_by'             => 1,
			)
		);
		$endpoint = 'https://web.push.apple.com/' . $id;
		$this->put(
			'web_push_subscriptions',
			array(
				'device_id'               => $id,
				'endpoint_hash'           => hash( 'sha256', $endpoint ),
				'subscription_ciphertext' => Crypto::encrypt( (string) wp_json_encode( array( 'endpoint' => $endpoint, 'p256dh' => Web_Push::base64url_encode( $this->devicePublic ), 'auth' => Web_Push::base64url_encode( str_repeat( self::AUTH, 16 ) ) ) ), 'web_push_subscription', $id ),
				'notify_messages'         => 1,
				'notify_assignments'      => 1,
				'notify_inbox'            => 1,
				'notify_reports'          => 1,
			)
		);
	}

	/**
	 * What each device was sent since the last call, opened with its own key.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function opened(): array {
		$opened = array();
		foreach ( $GLOBALS['clm_test_http']['calls'] as $call ) {
			$body     = (string) $call['args']['body'];
			$public   = substr( $body, 21, 65 );
			$pem      = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . $public ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
			$secret   = str_pad( (string) openssl_pkey_derive( openssl_pkey_get_public( $pem ), $this->deviceKey, 32 ), 32, "\x00", STR_PAD_LEFT );
			$ikm      = hash_hkdf( 'sha256', $secret, 32, "WebPush: info\x00" . $this->devicePublic . $public, str_repeat( self::AUTH, 16 ) );
			$text     = openssl_decrypt( substr( $body, 86, -16 ), 'aes-128-gcm', hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", substr( $body, 0, 16 ) ), OPENSSL_RAW_DATA, hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\x00", substr( $body, 0, 16 ) ), substr( $body, -16 ) );
			self::assertIsString( $text );
			$opened[ basename( $call['url'] ) ] = json_decode( rtrim( rtrim( $text, "\x00" ), "\x02" ), true, 8, JSON_THROW_ON_ERROR ) + array( 'size' => strlen( $body ) );
		}
		$GLOBALS['clm_test_http']['calls'] = array();
		ksort( $opened );
		return $opened;
	}

	/** The title and text of the one device's alert, or null when it has none of its own. */
	private function said( string $device = 'ann-iphone' ): ?array {
		$opened = $this->opened();
		self::assertArrayHasKey( $device, $opened );
		return isset( $opened[ $device ]['title'] ) ? array( $opened[ $device ]['title'], $opened[ $device ]['body'] ?? null ) : null;
	}

	private function assign( string $person, string $label, string $date, string $kind = 'assignment_assigned', ?string $previous = null ): void {
		Notifications::record_assignment_events( array( array( 'recipientId' => $person, 'kind' => $kind, 'category' => 'midweek_part', 'label' => $label, 'occurrenceDate' => $date, 'previousDate' => $previous ) ) );
	}

	private function notice( string $id, string $title, string $audience = 'all', ?int $group = null, string $posted = '' ): void {
		$posted = '' === $posted ? gmdate( 'Y-m-d H:i:s' ) : $posted;
		$this->put( 'announcements', array( 'id' => $id, 'title' => $title, 'body' => 'The text of the notice.', 'author_user_id' => self::SITE_USER, 'author_name' => 'Fay Example', 'audience_type' => $audience, 'audience_group_id' => $group, 'created_at' => $posted, 'updated_at' => $posted, 'expires_at' => '2099-01-01 00:00:00' ) );
	}

	public function test_a_new_part_is_named_on_the_iphone_and_not_on_the_way_to_the_android_phone(): void {
		$this->device( 'ann-iphone', 'ann' );
		$this->device( 'ann-android', 'ann', 'android' );
		$this->device( 'ann-ipad-admin', 'ann', 'web', 'admin' );
		$this->device( 'ben-iphone', 'ben' );
		$this->assign( 'ann', 'Bible Reading', '2030-02-07' );
		self::assertSame( 3, Web_Push::deliver_pending_inbox() );

		$opened = $this->opened();
		$named  = self::EMPTY['inbox'] + array( 'title' => 'New assignment', 'body' => 'Bible Reading on Thu 7 Feb 2030.', 'size' => 86 + 2560 + 16 );
		self::assertSame(
			array(
				'ann-android'    => self::EMPTY['inbox'] + array( 'size' => 86 + 128 + 16 ),
				'ann-ipad-admin' => $named,
				'ann-iphone'     => $named,
			),
			$opened
		);
	}

	public function test_the_parts_of_a_published_schedule_are_one_alert_with_a_line_each(): void {
		$this->device( 'ann-iphone', 'ann' );
		foreach ( array( 5 => '2030-03-07', 1 => '2030-02-07', 3 => '2030-02-21', 2 => '2030-02-14', 4 => '2030-02-28' ) as $number => $date ) {
			$this->assign( 'ann', 'Part ' . $number, $date );
		}
		// One Publish writes all its items at one time.
		$this->db->query( "UPDATE wp_clm_notifications SET created_at = '" . gmdate( 'Y-m-d H:i:s' ) . "'" );
		Web_Push::deliver_pending_inbox();
		self::assertSame( array( '5 new assignments', "Part 1 on Thu 7 Feb 2030.\nPart 2 on Thu 14 Feb 2030.\nPart 3 on Thu 21 Feb 2030.\nPart 4 on Thu 28 Feb 2030.\nAnd 1 more." ), $this->said() );
	}

	public function test_different_updates_each_say_what_they_are(): void {
		$this->device( 'ann-iphone', 'ann' );
		$this->assign( 'ann', 'Bible Reading', '2030-02-14', 'assignment_moved', '2030-02-07' );
		$this->assign( 'ann', 'Talk', '2030-02-21', 'assignment_removed' );
		$this->db->query( "UPDATE wp_clm_notifications SET created_at = '" . gmdate( 'Y-m-d H:i:s' ) . "'" );
		Web_Push::deliver_pending_inbox();
		self::assertSame( array( '2 new inbox updates', "Assignment moved: Bible Reading moved from Thu 7 Feb 2030 to Thu 14 Feb 2030.\nAssignment removed: You are no longer assigned to Talk on Thu 21 Feb 2030." ), $this->said() );
	}

	public function test_a_part_that_was_taken_away_again_is_not_said_to_be_new(): void {
		$this->device( 'ann-iphone', 'ann' );
		$at     = fn( int $minutes ): bool => false !== $this->db->query( "UPDATE wp_clm_notifications SET created_at = '" . gmdate( 'Y-m-d H:i:s', time() - 60 * $minutes ) . "' WHERE created_at > '" . gmdate( 'Y-m-d H:i:s', time() - 60 ) . "'" );
		$said   = function (): ?array {
			Web_Push::queue_inbox_updates( array( 'ann' ) );
			Web_Push::deliver_pending_inbox();
			return $this->said();
		};
		$this->assign( 'ann', 'Bible Reading', '2030-02-07' );
		$at( 30 );
		$this->assign( 'ann', 'Bible Reading', '2030-02-07', 'assignment_removed' );
		$at( 20 );
		self::assertSame( array( 'Assignment removed', 'You are no longer assigned to Bible Reading on Thu 7 Feb 2030.' ), $said() );
		// She read only that it was removed; then comes another part.
		$this->db->query( "UPDATE wp_clm_notifications SET read_at = '2030-01-10 00:00:00' WHERE kind = 'assignment_removed'" );
		$this->assign( 'ann', 'Talk', '2030-02-14' );
		$at( 10 );
		self::assertSame( array( 'New assignment', 'Talk on Thu 14 Feb 2030.' ), $said() );
		// Given to her again after all.
		$this->assign( 'ann', 'Bible Reading', '2030-02-07' );
		self::assertSame( array( '2 new assignments', "Bible Reading on Thu 7 Feb 2030.\nTalk on Thu 14 Feb 2030." ), $said() );
	}

	public function test_no_alert_says_that_a_schedule_waits_once_it_is_published(): void {
		$this->device( 'fay-iphone', 'fay' );
		$this->device( 'ben-iphone', 'ben' );
		Notifications::record_schedule_draft_reminder( Schedule_Drafts::MIDWEEK, '2030-02', 2, '2030-02-07', array( 'fay', 'ben' ) );
		Notifications::record_schedule_draft_reminder( Schedule_Drafts::MIDWEEK, '2030-03', 1, '2030-03-07', array( 'fay' ) );
		Notifications::record_schedule_draft_reminder( Schedule_Drafts::SUPPORT, '2030-02', 1, '2030-02-07', array( 'fay' ) );
		Notifications::retire_schedule_draft( Schedule_Drafts::MIDWEEK, '2030-02' );
		$left = array_map( static fn( array $item ): string => $item['category'] . ' ' . $item['month'], Notifications::list_for_participant( 'fay' )['items'] );
		sort( $left );
		self::assertSame( array( 'midweek_part 3', 'support_duty 2' ), $left );
		self::assertSame( array(), Notifications::list_for_participant( 'ben' )['items'] );
		// Ben has nothing left to be alerted of.
		self::assertSame( 1, Web_Push::deliver_pending_inbox() );
		self::assertStringNotContainsString( 'midweek meeting schedule for February', (string) $this->said( 'fay-iphone' )[1] );
		// What somebody has read stays with them, and a table that cannot be read stops nothing.
		$this->db->query( "UPDATE wp_clm_notifications SET read_at = '2030-01-10 00:00:00'" );
		Notifications::retire_schedule_draft( Schedule_Drafts::MIDWEEK, '2030-03' );
		self::assertCount( 2, Notifications::list_for_participant( 'fay' )['items'] );
		$this->db->query( 'ALTER TABLE wp_clm_notifications RENAME TO wp_clm_notifications_gone' );
		Notifications::retire_schedule_draft( Schedule_Drafts::MIDWEEK, '2030-03' );
		self::assertSame( '', $this->db->last_error );
	}

	public function test_what_was_read_or_is_older_than_a_day_is_not_said_again(): void {
		$this->device( 'ann-iphone', 'ann' );
		$this->assign( 'ann', 'Old part', '2030-02-07' );
		$this->assign( 'ann', 'Read part', '2030-02-14' );
		$ids = array_column( $this->db->get_results( 'SELECT id FROM wp_clm_notifications' ), 'id' );
		foreach ( $ids as $id ) {
			$label = str_contains( Notifications::list_for_participant( 'ann' )['items'][ array_search( $id, array_column( Notifications::list_for_participant( 'ann' )['items'], 'id' ), true ) ]['body'], 'Old' );
			$this->db->query( $label ? "UPDATE wp_clm_notifications SET created_at = '" . gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) . "' WHERE id = '$id'" : "UPDATE wp_clm_notifications SET read_at = '2030-01-10 00:00:00' WHERE id = '$id'" );
		}
		$this->assign( 'ann', 'New part', '2030-02-21' );
		Web_Push::deliver_pending_inbox();
		self::assertSame( array( 'New assignment', 'New part on Thu 21 Feb 2030.' ), $this->said() );

		// Only the old one is left unread: the alert says that there is something, as before.
		$this->db->query( "UPDATE wp_clm_notifications SET read_at = '2030-01-10 00:00:00' WHERE created_at > '" . gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) . "'" );
		Web_Push::queue_inbox_updates( array( 'ann' ) );
		Web_Push::deliver_pending_inbox();
		self::assertNull( $this->said() );
	}

	/** @return array<string,array{0:callable,1:string}> */
	public static function updatesAboutSomebodyElse(): array {
		return array(
			'a report'                 => array( static fn () => Notifications::record_report_submitted( 'cal', 1, 1, 2030, 'cal' ), 'Field service report' ),
			'an application'           => array( static fn () => Notifications::record_auxiliary_pioneer_application( 'cal', 2, 2030, array( 'ann' ) ), 'Auxiliary pioneer application' ),
			'an application answered'  => array( static fn () => Notifications::record_auxiliary_pioneer_decision( 'ann', 2, 2030, false ), 'Auxiliary pioneer application' ),
			'a shift given up'         => array( static fn () => Notifications::record_public_witnessing_late_cancel( array( 'participantId' => 'cal', 'name' => 'Cal Example', 'place' => 'Station', 'date' => '2030-01-11', 'startTime' => '09:00', 'endTime' => '11:00' ), static fn (): array => array( 'ann' ) ), 'Public witnessing place free' ),
			'a notice not approved'    => array( static fn () => Notifications::record_notice_answer( 'ann', false, false ), 'Your notice' ),
		);
	}

	#[DataProvider( 'updatesAboutSomebodyElse' )]
	public function test_an_alert_names_nobody_else_and_gives_no_answer( callable $happens, string $heading ): void {
		$this->db->query( "UPDATE wp_clm_groups SET primary_participant_id = 'ann'" );
		$this->device( 'ann-iphone', 'ann' );
		$happens();
		Web_Push::deliver_pending_inbox();
		self::assertSame( array( $heading, 'Open the app to read it.' ), $this->said() );

		// Beside a part of the person's own, still only its heading.
		$this->assign( 'ann', 'Talk', '2030-02-21' );
		Web_Push::deliver_pending_inbox();
		$said = $this->said();
		self::assertSame( '2 new inbox updates', $said[0] );
		$lines = explode( "\n", $said[1] );
		sort( $lines );
		$expected = array( $heading, 'New assignment: Talk on Thu 21 Feb 2030.' );
		sort( $expected );
		self::assertSame( $expected, $lines );
	}

	public function test_every_kind_is_either_the_persons_own_or_has_a_heading(): void {
		$class = new ReflectionClass( Notifications::class );
		$own   = $class->getConstant( 'OWN_KINDS' );
		$other = array_keys( $class->getConstant( 'ALERT_HEADINGS' ) );
		$kinds = array_merge( $own, $other );
		sort( $kinds );
		$all = Notifications::KINDS;
		sort( $all );
		self::assertSame( $all, $kinds, 'A new kind says in one of the two lists whether an alert may give its text.' );
	}

	public function test_a_planner_is_told_which_schedule_waits(): void {
		$this->device( 'fay-iphone', 'fay' );
		Notifications::record_schedule_draft_reminder( Schedule_Drafts::SUPPORT, '2030-02', 3, '2030-02-07', array( 'fay' ) );
		Web_Push::deliver_pending_inbox();
		self::assertSame( array( 'A schedule is not published yet', 'The support roster for February 2030 has 3 names that nobody else can see yet. The first is for Thursday 7 February. Publish it in WordPress or in the newest version of the app when it is ready.' ), $this->said( 'fay-iphone' ) );
	}

	public function test_a_schedule_that_waits_keeps_its_month_and_its_names_in_a_list(): void {
		$this->device( 'fay-iphone', 'fay' );
		Notifications::record_schedule_draft_reminder( Schedule_Drafts::SUPPORT, '2030-02', 3, '2030-02-07', array( 'fay' ) );
		Notifications::record_schedule_draft_reminder( Schedule_Drafts::MIDWEEK, '2030-02', 2, '2030-02-07', array( 'fay' ) );
		Web_Push::deliver_pending_inbox();
		$lines = explode( "\n", $this->said( 'fay-iphone' )[1] );
		self::assertCount( 2, $lines );
		foreach ( array( 'support roster for February 2030 has 3 names', 'midweek meeting schedule for February 2030 has 2 names' ) as $words ) {
			self::assertCount( 1, preg_grep( '/' . $words . '.*…$/u', $lines ), implode( "\n", $lines ) );
		}
	}

	public function test_a_notice_is_named_only_for_who_sees_it_and_never_one_for_the_elders(): void {
		$this->put( 'groups', array( 'id' => 2, 'public_id' => 'g2', 'label' => 'Group 2', 'display_order' => 2 ) );
		$this->db->query( "UPDATE wp_clm_participants SET is_elder = 0 WHERE id IN ('ben','cal')" );
		$this->db->query( "UPDATE wp_clm_participants SET group_id = 2 WHERE id = 'cal'" );
		foreach ( array( 'ann', 'ben', 'cal' ) as $name ) {
			$this->device( $name . '-iphone', $name );
		}
		$this->device( 'ben-android', 'ben', 'android' );
		$this->device( 'office-ipad', null, 'web', 'admin' );
		$titles = function (): array {
			Web_Push::queue_new_message();
			Web_Push::deliver_pending_messages();
			return array_map( static fn ( array $payload ): ?string => isset( $payload['title'] ) ? $payload['title'] . ( isset( $payload['body'] ) ? ': ' . str_replace( "\n", ' / ', $payload['body'] ) : '' ) : null, $this->opened() );
		};
		$at = static fn ( int $minutes ): string => gmdate( 'Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS );

		// Nothing in the last day.
		$this->notice( 'n-old', 'Last week', posted: $at( 3 * 24 * 60 ) );
		self::assertSame( array( 'ann-iphone' => null, 'ben-android' => null, 'ben-iphone' => null, 'cal-iphone' => null, 'office-ipad' => null ), $titles() );
		$this->notice( 'n-1', 'Big clean', posted: $at( 30 ) );
		self::assertSame( array( 'ann-iphone' => 'Big clean', 'ben-android' => null, 'ben-iphone' => 'Big clean', 'cal-iphone' => 'Big clean', 'office-ipad' => null ), $titles() );
		// One for a group: who sees both reads the newest, and the other under it.
		$this->notice( 'n-2', 'Group 2 meets', 'group', 2, $at( 20 ) );
		$other = ': New notice on the notice board. Open the app to read it. / Also in the last day: ';
		self::assertSame( array( 'ann-iphone' => 'Big clean', 'ben-android' => null, 'ben-iphone' => 'Big clean', 'cal-iphone' => 'Group 2 meets' . $other . 'Big clean.', 'office-ipad' => null ), $titles() );
		// One for the elders: the alert of Ann, an elder, says nothing.
		$this->notice( 'n-3', 'Private matter', 'elders', posted: $at( 10 ) );
		self::assertSame( array( 'ann-iphone' => null, 'ben-android' => null, 'ben-iphone' => 'Big clean', 'cal-iphone' => 'Group 2 meets' . $other . 'Big clean.', 'office-ipad' => null ), $titles() );
		// A notice that was taken down, and one without a title.
		$this->db->query( "UPDATE wp_clm_announcements SET disabled_at = '2030-01-10 00:00:00' WHERE id = 'n-2'" );
		$this->notice( 'n-4', '', posted: $at( 5 ) );
		self::assertSame( array( 'ann-iphone' => null, 'ben-android' => null, 'ben-iphone' => null, 'cal-iphone' => null, 'office-ipad' => null ), $titles() );
		// Then five more, the last of them Ben's own. What cannot be named is only counted.
		foreach ( array( 'One', 'Two', 'Three', 'Four', 'Five' ) as $number => $title ) {
			$this->notice( 'm-' . $number, $title, posted: $at( 4 - $number ) );
		}
		$this->db->query( "UPDATE wp_clm_announcements SET author_participant_id = 'ben' WHERE id = 'm-4'" );
		$said = $titles();
		self::assertSame( 'Five' . $other . 'Four, Three, Two and 4 more.', $said['ann-iphone'] );
		self::assertSame( 'Four' . $other . 'Three, Two, One and 2 more.', $said['ben-iphone'] );
		$this->db->query( "UPDATE wp_clm_announcements SET disabled_at = '2030-01-10 00:00:00' WHERE id IN ('n-1','m-0','m-1','m-2','m-3')" );
		self::assertSame( 'Five', $titles()['cal-iphone'], 'nothing else to name' );
	}

	public function test_a_long_part_in_a_list_keeps_its_date(): void {
		$this->device( 'ann-iphone', 'ann' );
		$long = 'How Parents Can Help Their Children to Build a Strong Relationship With Jehovah';
		$this->assign( 'ann', $long, '2030-02-14', 'assignment_moved', '2030-02-07' );
		$this->assign( 'ann', $long, '2030-02-21', 'assignment_removed' );
		$this->db->query( "UPDATE wp_clm_notifications SET created_at = '" . gmdate( 'Y-m-d H:i:s' ) . "'" );
		Web_Push::deliver_pending_inbox();
		$lines = explode( "\n", (string) $this->said()[1] );
		self::assertStringStartsWith( 'Assignment moved: How Parents Can Help Their Children', $lines[0] );
		self::assertStringEndsWith( ' moved from Thu 7 Feb 2030 to Thu 14 Feb 2030.', $lines[0] );
		self::assertStringStartsWith( 'Assignment removed: You are no longer assigned to How Parents Can', $lines[1] );
		self::assertStringEndsWith( ' on Thu 21 Feb 2030.', $lines[1] );
		self::assertLessThanOrEqual( 120, max( array_map( 'mb_strlen', $lines ) ) );
	}

	public function test_the_longest_words_fit_and_every_web_notice_has_one_size(): void {
		$this->device( 'ann-iphone', 'ann' );
		$sizes = array();
		foreach ( array( str_repeat( '"', 400 ), str_repeat( '😀', 400 ), str_repeat( '聖', 400 ), 'Talk' ) as $label ) {
			for ( $count = 0; $count < 6; $count++ ) {
				$this->assign( 'ann', $count . $label, '2030-02-0' . ( 7 + $count % 2 ) );
			}
			Web_Push::deliver_pending_inbox();
			$opened  = $this->opened()['ann-iphone'];
			$sizes[] = $opened['size'];
			self::assertSame( '6 new assignments', $opened['title'] );
			self::assertLessThanOrEqual( 4 * 120 + 4 + strlen( 'And 2 more.' ), mb_strlen( $opened['body'] ) );
			$this->db->query( 'DELETE FROM wp_clm_notifications' );
		}
		// A test, and one with no words.
		self::assertSame( 'sent', Web_Push::send_test( 'ann-iphone' )['status'] );
		$sizes[] = $this->opened()['ann-iphone']['size'];
		Web_Push::queue_new_message();
		Web_Push::deliver_pending_messages();
		$sizes[] = $this->opened()['ann-iphone']['size'];
		self::assertSame( array_fill( 0, 6, 86 + 2560 + 16 ), $sizes );
		// Mozilla passes it on to Firefox on Android in base64, with the channel and more around it, in at most 4,096 bytes.
		self::assertLessThan( 4096 - 300, (int) ( ceil( ( 86 + 2560 + 16 ) / 3 ) * 4 ) );
	}

	public function test_a_reminder_says_which_day_the_assignment_is_and_an_android_phone_reads_it_itself(): void {
		$zone = $GLOBALS['clm_test_timezone'];
		try {
			// Noon at the site, whatever the time is where the tests run.
			$offset                       = 12 - (int) gmdate( 'G' );
			$GLOBALS['clm_test_timezone'] = sprintf( '%s%02d:00', $offset < 0 ? '-' : '+', abs( $offset ) );
			$today                        = new DateTimeImmutable( 'now', new DateTimeZone( $GLOBALS['clm_test_timezone'] ) );
			$tomorrow                     = $today->modify( '+1 day' );
			foreach ( array( array( 'ann', $today, 0 ), array( 'ben', $tomorrow, 0 ), array( 'cal', $today, 0 ), array( 'cal', $tomorrow, 0 ), array( 'dan', $today, 0 ), array( 'dan', $tomorrow, 1 ), array( 'eli', $tomorrow, 1 ) ) as $index => list( $person, $day, $waits ) ) {
				$this->put(
					'service_schedule_assignments',
					array( 'id' => 'duty-' . $index, 'kind' => 'service_day', 'slot_key' => 'slot-' . $index, 'assignment_date' => $day->format( 'Y-m-d' ), 'group_id' => 1, 'participant_id' => $person, 'is_draft' => $waits )
				);
			}
			foreach ( array( 'ann', 'ben', 'cal', 'dan', 'eli' ) as $person ) {
				$this->device( $person . '-iphone', $person );
			}
			$this->device( 'ann-android', 'ann', 'android' );
			self::assertSame( 5, Web_Push::send_due_assignment_reminders() );
			$opened = $this->opened();
			self::assertSame( array( 'ann-android', 'ann-iphone', 'ben-iphone', 'cal-iphone', 'dan-iphone' ), array_keys( $opened ), 'Nobody is reminded of what waits.' );
			$generic = array( 'type' => 'assignment', 'tag' => 'clm-assignment', 'url' => '/clm/app/' );
			self::assertSame( $generic, array_diff_key( $opened['ann-android'], array( 'size' => 0 ) ) );
			self::assertSame( $generic + array( 'title' => 'Assignment today', 'body' => 'Open the app to see it.' ), array_diff_key( $opened['ann-iphone'], array( 'size' => 0 ) ) );
			self::assertSame( 'Assignment tomorrow', $opened['ben-iphone']['title'] );
			self::assertSame( array( 'Assignments today and tomorrow', 'Open the app to see them.' ), array( $opened['cal-iphone']['title'], $opened['cal-iphone']['body'] ) );
			self::assertSame( 'Assignment today', $opened['dan-iphone']['title'], 'What waits tomorrow is not hinted at either.' );
			self::assertSame( 0, Web_Push::send_due_assignment_reminders(), 'Once a day.' );
		} finally {
			$GLOBALS['clm_test_timezone'] = $zone;
		}
	}

	public function test_words_that_cannot_be_read_leave_the_alert_as_it_was(): void {
		$this->device( 'ann-iphone', 'ann' );
		$this->assign( 'ann', 'Talk', '2030-02-07' );
		$this->db->query( "UPDATE wp_clm_notifications SET payload_encrypted = 'broken'" );
		self::assertSame( 1, Web_Push::deliver_pending_inbox() );
		self::assertNull( $this->said() );
		$this->notice( 'n-1', 'Big clean' );
		$this->db->query( 'ALTER TABLE wp_clm_announcements RENAME TO wp_clm_announcements_gone' );
		Web_Push::queue_new_message();
		self::assertSame( 1, Web_Push::deliver_pending_messages() );
		self::assertNull( $this->said() );
		self::assertSame( '', $this->db->last_error );
	}
}
