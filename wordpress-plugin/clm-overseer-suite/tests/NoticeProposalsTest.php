<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Domain\Announcements;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Notice_Proposals;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Private_Media;
use CLM\OverseerSuite\Web_Push;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/SqliteWpdb.php';
require_once __DIR__ . '/support/RestRouteHarness.php';

/**
 * Notices that wait for the Coordinator or Secretary, on the plugin's own
 * tables and SQL (SqliteWpdb): who sends, who approves, and that nobody else
 * learns of one before it is approved.
 *
 * What the apps read and send is contracts/fixtures/mobile-notice-proposals-v1.json.
 */
final class NoticeProposalsTest extends TestCase {
	private const COORDINATOR    = 992001;
	private const SECRETARY      = 992002;
	private const SERVICE        = 992003;
	private const GROUP_OVERSEER = 992004;

	/** Field service group 4 is called "Group 3", as on the live site: an id is not a name. */
	private const GROUP = 4;

	/**
	 * Everybody's phones: mode, publisher and WordPress account.
	 *
	 * @var array<string,array{0:string,1:string,2:int|null}>
	 */
	private const PHONES = array(
		'cora-admin' => array( 'admin', 'p-cora', self::COORDINATOR ),
		'cora-phone' => array( 'participant', 'p-cora', null ),
		'eli-phone'  => array( 'participant', 'p-eli', null ),
		'eli-web'    => array( 'participant', 'p-eli', null ),
		'gabe-admin' => array( 'admin', 'p-gabe', self::GROUP_OVERSEER ),
		'mark-phone' => array( 'participant', 'p-mark', null ),
		'paul-phone' => array( 'participant', 'p-paul', null ),
		'sam-admin'  => array( 'admin', 'p-sam', self::SECRETARY ),
		'sam-phone'  => array( 'participant', 'p-sam', null ),
		'sol-admin'  => array( 'admin', 'p-sol', self::SERVICE ),
		'sol-phone'  => array( 'participant', 'p-sol', null ),
	);

	private const GLOBALS_USED = array( 'wpdb', 'clm_test_now', 'clm_test_ssl', 'clm_test_current_user_id', 'clm_test_users', 'clm_test_user_meta', 'clm_test_uuid_counter', 'clm_test_actions', 'clm_test_options', 'clm_test_transients', 'clm_test_scheduled', 'clm_test_single_events', 'clm_test_registered_rest_routes', 'clm_test_session_token', 'clm_test_sessions' );

	private SqliteWpdb $db;
	/** @var array<string,mixed> */
	private array $fixture;
	/** @var array<string,mixed> */
	private array $before = array();
	/** @var list<string> Failures the plugin caught and only logged. */
	private array $logged = array();
	private string $memory;

	protected function setUp(): void {
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$this->before[ $key ] = $GLOBALS[ $key ];
			}
		}
		$this->fixture                    = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/contracts/fixtures/mobile-notice-proposals-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
		$this->memory                     = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', '-1' );
		$this->db                         = new SqliteWpdb();
		$GLOBALS['wpdb']                  = $this->db;
		$GLOBALS['clm_test_ssl']          = true;
		$GLOBALS['clm_test_uuid_counter'] = 1;
		$GLOBALS['clm_test_now']          = '2030-01-10 12:00:00';
		$GLOBALS['clm_test_users']        = array();
		$this->addAccount( self::COORDINATOR, Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults(), 'Cora Coordinator' );
		$this->addAccount( self::SECRETARY, Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults(), 'Sam Secretary' );
		$this->addAccount( self::SERVICE, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::service_overseer_defaults(), 'Sol Overseer' );
		$this->addAccount( self::GROUP_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER, Capabilities::overseer_defaults(), 'Gabe Group' );
		$this->forgetRequests();
		add_action(
			'clm_overseer_internal_error',
			function ( mixed ...$what ): void {
				$this->logged[] = implode( ' ', array_filter( $what, 'is_string' ) );
			},
			10,
			4
		);

		$this->addGroup( self::GROUP, 'Group 3' );
		$this->addPerson( 'p-cora', 'Cora', 'Coordinator', array( 'is_elder' => 1 ) );
		$this->addPerson( 'p-sam', 'Sam', 'Secretary', array( 'is_elder' => 1 ) );
		$this->addPerson( 'p-sol', 'Sol', 'Overseer', array( 'is_elder' => 1 ) );
		$this->addPerson( 'p-gabe', 'Gabe', 'Group', array( 'is_elder' => 1 ) );
		$this->addPerson( 'p-eli', 'Eli', 'Elder', array( 'is_elder' => 1 ) );
		$this->addPerson( 'p-mark', 'Mark', 'Servant', array( 'is_ministerial_servant' => 1 ) );
		$this->addPerson( 'p-paul', 'Paul', 'Publisher' );
		foreach ( self::PHONES as $id => [ $mode, $participant_id, $user_id ] ) {
			$this->addPhone( $id, $mode, $participant_id, $user_id );
			if ( null !== $user_id ) {
				$this->put(
					'user_links',
					array( 'id' => 'link-' . $user_id, 'wp_user_id' => $user_id, 'participant_id' => $participant_id )
				);
			}
		}
	}

	/** A push or an Inbox item that failed is only logged, so a test has to look. */
	protected function assertPostConditions(): void {
		self::assertSame( array(), $this->logged );
	}

	protected function tearDown(): void {
		ini_set( 'memory_limit', $this->memory );
		foreach ( self::GLOBALS_USED as $key ) {
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$this->forgetRequests();
	}

	// ----- The contract with the apps. -----

	public function test_the_elders_and_the_approvers_list_are_the_shared_fixture(): void {
		$this->board( 'notice-1', array( 'audienceType' => 'elders', 'category' => 'letters', 'title' => 'Letter from the branch', 'body' => 'Please read the letter.' ), '2030-01-24 09:00:00' );
		[ $lifts, $change, $approved ] = $this->fixture['elder']['answered'];
		$sent                          = array_flip( Notice_Proposals::INPUT_KEYS );

		$this->on( 'eli-phone' );
		Mobile::propose_notice( array_intersect_key( $approved, $sent ) + $this->fixture['sendNew'] );
		Mobile::propose_notice( array_diff_key( array_intersect_key( $lifts, $sent ), array( 'noticeId' => null ) ) );
		Mobile::propose_notice( array_intersect_key( $change, $sent ) + array( 'revision' => $this->revision( 'notice-1' ) ) );
		// The Secretary changes the notice before anybody read the change to it.
		$this->db->update( 'wp_clm_announcements', array( 'body' => $change['current']['body'] ), array( 'id' => 'notice-1' ) );
		$revision = $this->revision( 'notice-1' );
		$this->on( 'sam-admin' );
		Mobile::decide_notice( $approved['id'], true );
		$this->db->query( "UPDATE wp_clm_announcements SET disabled_at = '2030-01-04 09:00:00' WHERE id <> 'notice-1'" );
		Mobile::decide_notice( $lifts['id'], false, $lifts['decisionNote'] );
		Mobile::decide_notice( $change['id'], false );
		foreach ( array( $lifts, $change, $approved ) as $row ) {
			$this->db->update( 'wp_clm_announcement_proposals', array( 'created_at' => $row['createdAt'], 'resolved_at' => $row['resolvedAt'] ), array( 'id' => $row['id'] ) );
		}

		$this->on( 'eli-phone' );
		Mobile::propose_notice( $this->fixture['sendNew'] );
		$this->db->update( 'wp_clm_announcement_proposals', array( 'created_at' => '2030-01-10 09:00:00' ), array( 'id' => $this->fixture['sendNew']['id'] ) );
		$elder = $this->fixture['elder'];
		self::assertSame( str_repeat( '1', 32 ), $elder['notices'][0]['revision'], 'The fixture only stands for a revision.' );
		$elder['notices'][0]['revision'] = $revision;
		// PHP on this computer may take only small requests.
		$media                         = Private_Media::announcement_configuration();
		$elder['attachmentsEnabled']      = $media['enabled'];
		$elder['attachmentsSetupMessage'] = $media['enabled'] ? '' : 'Files can’t be added yet. WordPress, Notice Board, says what the site still needs.';
		$this->assertSameAnswer( $elder, Mobile::notice_proposals() );

		$sent = Mobile::propose_notice( array( 'revision' => $revision ) + $this->fixture['sendChange'] );
		self::assertCount( 2, $sent['waiting'], 'Every route answers with the list after it.' );
		$this->db->update( 'wp_clm_announcement_proposals', array( 'created_at' => '2030-01-10 10:00:00' ), array( 'id' => $this->fixture['sendChange']['id'] ) );
		$this->on( 'cora-admin' );
		$this->assertSameAnswer( $this->fixture['approver'], Mobile::notice_proposals() );
	}

	public function test_the_limits_the_routes_and_the_inbox_words_are_the_fixtures(): void {
		$limits = $this->fixture['limits'];
		$class  = new ReflectionClass( Notice_Proposals::class );
		self::assertSame( Notice_Proposals::CONTRACT_VERSION, $this->fixture['elder']['contractVersion'] );
		self::assertSame( Notice_Proposals::MAX_OPEN, $limits['waiting'] );
		self::assertSame( Notice_Proposals::MAX_OPEN_PER_AUTHOR, $limits['waitingPerAuthor'] );
		self::assertSame( Notice_Proposals::ANSWERED_DAYS, $limits['answeredDays'] );
		self::assertSame( $class->getConstant( 'ANSWERED_LIST_LIMIT' ), $limits['answered'] );
		self::assertSame( Private_Media::MAX_ANNOUNCEMENT_ATTACHMENTS, $limits['files'] );
		self::assertSame( Notice_Proposals::MAX_DECISION_NOTE_CHARS, $limits['decisionNoteMaxChars'] );
		self::assertSame( Notice_Proposals::INPUT_KEYS, $this->fixture['routes']['send']['bodyKeys'] );
		self::assertSame( $this->fixture['routes']['send']['bodyKeys'], array_values( array_intersect( Notice_Proposals::INPUT_KEYS, array( ...array_keys( $this->fixture['sendChange'] ), 'revises', ...array_keys( $this->fixture['withFile']['send'] ) ) ) ) );
		foreach ( $this->fixture['inbox']['kinds'] as $kind ) {
			self::assertContains( $kind, Notifications::KINDS );
		}
		self::assertContains( $this->fixture['inbox']['category'], Notifications::CATEGORIES );

		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Mobile_Routes.php' );
		foreach ( $this->fixture['routes'] as $name => $route ) {
			$path   = str_replace( array( '/clm-mobile/v1', '{id}', '{mediaId}' ), array( '', '(?P<id>[A-Za-z0-9_-]{1,64})', '(?P<mediaId>[A-Za-z0-9_-]{1,64})' ), $route['path'] );
			$scopes = 1 === count( $route['scopes'] ) ? "'{$route['scopes'][0]}'" : "array( '" . implode( "', '", $route['scopes'] ) . "' )";
			// No new scope: an app that does not know one refuses its renewed login.
			self::assertMatchesRegularExpression( '#' . preg_quote( "'{$path}',", '#' ) . "\\s*'{$route['method']}',\\s*" . preg_quote( $scopes, '#' ) . ',#', $source, $name );
		}
	}

	public function test_the_routes_carry_a_notice_from_the_elders_phone_to_the_board(): void {
		$db      = new SignedDeviceWpdb( $this->db );
		$scopes  = array(
			'eli-phone'  => 'schedule:read assignments:self',
			'eli-web'    => 'session:self assignments:self',
			'paul-phone' => 'schedule:read assignments:self',
			'cora-admin' => 'schedule:read assignments:self',
			'sol-admin'  => 'schedule:read assignments:self',
		);
		$devices = array();
		foreach ( self::PHONES as [ $mode, $participant_id, $user_id ] ) {
			$db->currentPublishers[] = $participant_id;
			if ( null !== $user_id ) {
				$db->links[ $user_id ]      = array( 'participant_id' => $participant_id, 'group_id' => self::GROUP, 'first_name' => 'Linked', 'last_name' => $mode );
				$db->userGroups[ $user_id ] = array( self::GROUP );
			}
		}
		$db->activeGroups        = array( self::GROUP );
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['wpdb']         = $db;
		foreach ( $scopes as $id => $scope ) {
			[ $mode, $participant_id, $user_id ] = self::PHONES[ $id ];
			$devices[ $id ]                      = RestRouteHarness::connect( $db, $id, array( 'mode' => $mode, 'participant_id' => $participant_id, 'wp_user_id' => $user_id, 'scopes' => $scope, 'platform' => 'eli-web' === $id ? 'web' : 'android' ) );
		}
		RestRouteHarness::register();
		$call   = static fn ( string $phone, string $method, string $path, array|stdClass|null $body = null ): RouteAnswer => RestRouteHarness::dispatch(
			RestRouteHarness::signed( $devices[ $phone ], $method, '/clm-mobile/v1' . $path, null === $body ? null : (string) json_encode( $body, JSON_THROW_ON_ERROR ) )
		);
		$status = static fn ( RouteAnswer $answer ): array => array( $answer->status, $answer->errorCode );
		$new    = $this->fixture['sendNew'];

		self::assertSame( array( 403, 'clm_forbidden' ), $status( $call( 'paul-phone', 'GET', '/messages/proposals' ) ) );
		self::assertSame( array( 403, 'clm_forbidden' ), $status( $call( 'paul-phone', 'POST', '/messages/proposals', $new ) ) );
		$sent = $call( 'eli-web', 'POST', '/messages/proposals', $new );
		self::assertSame( $this->fixture['routes']['send']['status'], $sent->status, $sent->errorMessage );
		self::assertSame( array_keys( $this->fixture['elder'] ), array_keys( $sent->json ) );
		self::assertSame( array( $new['id'] ), array_column( $call( 'eli-phone', 'GET', '/messages/proposals' )->json['waiting'], 'id' ), 'Their other phone shows it too.' );
		self::assertSame( array( 400, 'clm_invalid_request' ), $status( $call( 'eli-phone', 'POST', '/messages/proposals', $new + array( 'isPinned' => true ) ) ) );

		// The web app of a publisher does not reach the answers at all; the others are refused by who they are.
		foreach ( array( 'approve', 'decline' ) as $answer ) {
			foreach ( array( 'eli-web' => 'clm_mobile_scope_forbidden', 'eli-phone' => 'clm_forbidden', 'sol-admin' => 'clm_forbidden' ) as $phone => $code ) {
				self::assertSame( array( 403, $code ), $status( $call( $phone, 'POST', "/messages/proposals/{$new['id']}/{$answer}" ) ), "{$phone} {$answer}" );
			}
		}
		self::assertSame( array( 404, 'clm_not_found' ), $status( $call( 'sol-admin', 'POST', "/messages/proposals/{$new['id']}/withdraw" ) ) );

		$approved = $call( 'cora-admin', 'POST', "/messages/proposals/{$new['id']}/approve" );
		self::assertSame( 200, $approved->status, $approved->errorMessage );
		self::assertSame( array( array(), 'approved' ), array( $approved->json['waiting'], $approved->json['answered'][0]['status'] ) );
		$board = $call( 'paul-phone', 'GET', '/messages' );
		self::assertSame( array( 'Hall cleaning: ' . $new['body'] ), array_column( $board->json['messages'], 'body' ) );

		// "Not approved": with a reason, and with no body at all, as apps from before the reason send it.
		foreach ( array( 'with-a-reason-1' => array( 'note' => 'Add the time.' ), 'without-body-01' => null, 'an-empty-body-1' => array() ) as $id => $body ) {
			$id = 'a-notice-' . $id;
			self::assertSame( 201, $call( 'eli-phone', 'POST', '/messages/proposals', array( 'id' => $id ) + $new )->status );
			$declined = $call( 'cora-admin', 'POST', "/messages/proposals/{$id}/decline", array() === $body ? new stdClass() : $body );
			self::assertSame( 200, $declined->status, $declined->errorMessage );
			$answers = array_column( $declined->json['answered'], null, 'id' );
			self::assertSame( array( 'declined', $body['note'] ?? null ), array( $answers[ $id ]['status'], $answers[ $id ]['decisionNote'] ) );
		}
		$call( 'eli-phone', 'POST', '/messages/proposals', array( 'id' => 'a-notice-that-still-waits' ) + $new );
		foreach ( array( array( 'note' => array( 'x' ) ), array( 'note' => str_repeat( 'é', Notice_Proposals::MAX_DECISION_NOTE_CHARS + 1 ) ), array( 'reason' => 'x' ) ) as $body ) {
			self::assertSame( 400, $call( 'cora-admin', 'POST', '/messages/proposals/a-notice-that-still-waits/decline', $body )->status );
		}
		self::assertSame( array( 'a-notice-that-still-waits' ), array_column( $call( 'eli-phone', 'GET', '/messages/proposals' )->json['waiting'], 'id' ) );

		// The Service Overseer's older app still has the form that posts at once.
		self::assertSame( array( 403, 'clm_forbidden' ), $status( $call( 'sol-admin', 'POST', '/messages', array( 'body' => 'Hello' ) ) ) );
		self::assertCount( 1, $this->board_rows() );

		// A document without a text. Its file is the answer itself, for its author and for who approves.
		$new  = $this->fixture['withFile']['send'];
		$pdf  = base64_decode( $new['attachments'][0]['contentBase64'], true );
		$sent = $call( 'eli-web', 'POST', '/messages/proposals', $new );
		self::assertSame( 201, $sent->status, $sent->errorMessage );
		$file = array_column( $sent->json['waiting'], null, 'id' )[ $new['id'] ]['attachments'][0]['id'];
		$path = "/messages/proposals/{$new['id']}/attachments/{$file}";
		foreach ( array( 'eli-web', 'eli-phone', 'cora-admin' ) as $phone ) {
			$opened = $call( $phone, 'GET', $path );
			self::assertSame( array( 200, $pdf, 'application/pdf' ), array( $opened->status, $opened->bytes, $opened->headers['Content-Type'] ?? null ), $phone );
		}
		foreach ( array( 'paul-phone', 'sol-admin' ) as $phone ) {
			self::assertSame( array( 404, 'clm_not_found' ), $status( $call( $phone, 'GET', $path ) ), $phone );
		}
		// An app from before files sends no body with "Approve".
		self::assertSame( array( 409, 'clm_attachments_not_shown' ), $status( $call( 'cora-admin', 'POST', "/messages/proposals/{$new['id']}/approve" ) ) );
		$approved = $call( 'cora-admin', 'POST', "/messages/proposals/{$new['id']}/approve", array( 'attachmentIds' => array( $file ) ) );
		self::assertSame( 200, $approved->status, $approved->errorMessage );
		$notice = array_column( $this->board_rows(), 'id', 'title' )[ $new['title'] ];
		self::assertSame( $pdf, $call( 'paul-phone', 'GET', "/messages/{$notice}/attachments/{$file}" )->bytes );
		self::assertSame( array( 404, 'clm_not_found' ), $status( $call( 'eli-phone', 'GET', $path ) ) );
	}

	// ----- Who sends, and who does not. -----

	/** @return array<string,array{0:string,1:string,2:int|null}> Phone, the name on the notice, and the account kept with it. */
	public static function whoSends(): array {
		return array(
			'an elder on a publisher phone'          => array( 'eli-phone', 'Eli Elder', null ),
			'an elder on an administrator phone'     => array( 'gabe-admin', 'Gabe Group', self::GROUP_OVERSEER ),
			'the Service Overseer'                   => array( 'sol-admin', 'Sol Overseer', self::SERVICE ),
			'the Service Overseer as a publisher'    => array( 'sol-phone', 'Sol Overseer', null ),
			// Their administrator phone posts at once; this one only knows an elder.
			'the Coordinator on a publisher phone'   => array( 'cora-phone', 'Cora Coordinator', null ),
		);
	}

	#[DataProvider( 'whoSends' )]
	public function test_an_elder_and_the_service_overseer_send_for_approval( string $phone, string $name, ?int $user_id ): void {
		$this->on( $phone );
		self::assertTrue( Mobile::messages( '1' )['canPropose'] );
		$list = $this->propose( 'one' );
		self::assertSame( array( true, false ), array( $list['canPropose'], $list['canApprove'] ) );
		self::assertSame( array( array( $name, true ) ), array_map( static fn ( array $row ): array => array( $row['authorName'], $row['mine'] ), $list['waiting'] ) );
		$stored = $this->proposal( 'one' );
		self::assertSame( self::PHONES[ $phone ][1], $stored['author_participant_id'] );
		self::assertSame( null === $user_id ? null : (string) $user_id, $stored['author_user_id'] );
		self::assertSame( 1, $this->audits( 'announcement.propose' ) );
	}

	public function test_the_service_overseer_sends_from_wordpress_without_a_publisher_too(): void {
		$this->db->query( 'DELETE FROM wp_clm_user_links WHERE wp_user_id = ' . self::SERVICE );
		$this->on( 'sol-admin' );
		$user    = $GLOBALS['clm_test_users'][ self::SERVICE ];
		$console = Announcements::admin_propose( $user, $this->notice( 'one' ) );
		self::assertFalse( $console['canPost'] );
		self::assertSame( array( true, false ), array( $console['proposals']['canPropose'], $console['proposals']['canApprove'] ) );
		self::assertSame( array( true ), array_column( $console['proposals']['waiting'], 'mine' ) );
		self::assertNull( $this->proposal( 'one' )['author_participant_id'] );
		self::assertSame( array( 'p-cora', 'p-sam' ), $this->inboxOf( 'notice_proposal' ) );

		self::assertSame( array(), Announcements::admin_withdraw( $user, $this->id( 'one' ) )['proposals']['waiting'] );
		self::assertSame( array(), $this->inboxOf( 'notice_proposal' ) );
	}

	public function test_nobody_else_sends_reads_or_answers_one(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one' );

		foreach ( array( 'mark-phone', 'paul-phone' ) as $phone ) {
			$this->on( $phone );
			self::assertArrayNotHasKey( 'canPropose', Mobile::messages( '1' ), $phone );
			$this->assertRefused( 'notAnElder', static fn () => Mobile::notice_proposals() );
			$this->assertRefused( 'notAnElder', fn () => $this->propose( 'two' ) );
		}
		// Who approves does not wait for approval.
		foreach ( array( 'cora-admin', 'sam-admin' ) as $phone ) {
			$this->on( $phone );
			self::assertArrayNotHasKey( 'canPropose', Mobile::messages( '1' ), $phone );
			$this->assertRefused( 'notAnElder', fn () => $this->propose( 'two' ) );
			$this->assertRefused( 'notAnElder', fn () => Announcements::admin_propose( wp_get_current_user(), $this->notice( 'two' ) ) );
		}
		// An elder's administrator phone without the Notice Board in WordPress.
		$this->on( 'gabe-admin' );
		$this->assertRefused( 'notAnElder', fn () => Announcements::admin_propose( wp_get_current_user(), $this->notice( 'two' ) ) );
		self::assertSame( array(), Mobile::notice_proposals()['waiting'], 'An elder reads their own, not another elder’s.' );

		foreach ( array( 'eli-phone', 'cora-phone', 'gabe-admin', 'sol-admin' ) as $phone ) {
			$this->on( $phone );
			foreach ( array( true, false ) as $approve ) {
				$this->assertRefused( 'notAnElder', fn () => Mobile::decide_notice( $this->id( 'one' ), $approve ) );
			}
		}
		$this->assertRefused( 'notAnElder', fn () => Announcements::admin_decide( $GLOBALS['clm_test_users'][ self::SERVICE ], $this->id( 'one' ), true ) );
		self::assertSame( array( 'open' ), $this->db->get_col( 'SELECT status FROM wp_clm_announcement_proposals' ) );
		self::assertSame( array(), $this->board_rows() );
	}

	/** @return array<string,array{0:string}> A change to the publisher's record. */
	public static function noLongerAnElder(): array {
		return array(
			'no longer an elder' => array( 'is_elder = 0' ),
			'left'               => array( "leave_date = '2030-01-09'" ),
			'not active'         => array( 'active = 0' ),
		);
	}

	#[DataProvider( 'noLongerAnElder' )]
	public function test_somebody_who_stopped_being_an_elder_only_takes_back_what_waits( string $change ): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one' );
		$this->db->query( "UPDATE wp_clm_participants SET {$change} WHERE id = 'p-eli'" );

		$this->assertRefused( 'notAnElder', static fn () => Mobile::notice_proposals() );
		$this->assertRefused( 'notAnElder', fn () => $this->propose( 'two' ) );
		$list = Mobile::withdraw_notice( $this->id( 'one' ) );
		self::assertSame( array( false, array() ), array( $list['canPropose'], $list['waiting'] ) );
		self::assertSame( 'withdrawn', $this->proposal( 'one' )['status'] );
	}

	public function test_a_phone_that_was_disconnected_meanwhile_saves_nothing(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one' );
		$this->db->query( "UPDATE wp_clm_mobile_devices SET revoked_at = '2030-01-10 11:59:59'" );
		foreach ( array( fn () => $this->propose( 'two' ), fn () => Mobile::withdraw_notice( $this->id( 'one' ) ) ) as $write ) {
			self::assertSame( 401, $this->refusal( $write )->status() );
		}
		$this->on( 'cora-admin' );
		self::assertSame( 401, $this->refusal( fn () => Mobile::decide_notice( $this->id( 'one' ), true ) )->status() );
		self::assertSame( array( 'open' ), $this->db->get_col( 'SELECT status FROM wp_clm_announcement_proposals' ) );
	}

	public function test_the_service_overseer_changes_nothing_on_the_board_by_any_route(): void {
		$this->board( 'notice-1' );
		$this->addFile( 'file-1', 'notice-1' );
		$this->on( 'sol-admin' );
		$user     = $GLOBALS['clm_test_users'][ self::SERVICE ];
		$revision = $this->revision( 'notice-1' );
		$new      = array( 'title' => 'New', 'body' => 'New', 'category' => 'general', 'audienceType' => 'all', 'isStanding' => false, 'expiryDays' => 14 );
		$change   = array( 'title' => 'Changed', 'revision' => $revision );
		$file     = array( 'fileName' => 'letter.pdf', 'mimeType' => 'application/pdf', 'contentBase64' => base64_encode( "%PDF-1.7\n%%EOF" ), 'revision' => $revision );
		$board    = $this->board_rows();
		foreach (
			array(
				'post'                    => static fn () => Mobile::send_message( $new, '1' ),
				'post from an older app'  => static fn () => Mobile::send_message( array( 'body' => 'New' ) ),
				'change'                  => static fn () => Mobile::update_message( 'notice-1', $change ),
				'pin'                     => static fn () => Mobile::set_message_pinned( 'notice-1', array( 'pinned' => true ) ),
				'turn off'                => static fn () => Mobile::turn_off_message( 'notice-1' ),
				'add a file'              => static fn () => Mobile::upload_message_attachment( 'notice-1', $file ),
				'remove a file'           => static fn () => Mobile::delete_message_attachment( 'notice-1', 'file-1' ),
				'post in WordPress'       => static fn () => Announcements::admin_create( $user, $new ),
				'change in WordPress'     => static fn () => Announcements::admin_update( $user, 'notice-1', $change ),
				'pin in WordPress'        => static fn () => Announcements::admin_pin( $user, 'notice-1', array( 'pinned' => true ) ),
				'turn off in WordPress'   => static fn () => Announcements::admin_turn_off( $user, 'notice-1' ),
				'add a file in WordPress' => static fn () => Announcements::admin_upload_attachment( $user, 'notice-1', $file ),
				'remove it in WordPress'  => static fn () => Announcements::admin_delete_attachment( $user, 'notice-1', 'file-1' ),
			) as $what => $write
		) {
			$refused = $this->refusal( $write );
			self::assertSame( array( 403, 'forbidden' ), array( $refused->status(), $refused->error_code() ), $what );
			self::assertStringContainsString( 'send a notice for their approval', $refused->getMessage(), $what );
		}
		self::assertSame( $board, $this->board_rows() );
		self::assertSame( array( 'active' ), $this->db->get_col( 'SELECT status FROM wp_clm_private_media WHERE deleted_at IS NULL' ) );
	}

	// ----- Nobody learns of one before it is approved. -----

	public function test_what_waits_shows_nowhere_on_the_board(): void {
		$this->board( 'notice-1', array( 'title' => 'Old title' ) );
		$read = function (): array {
			$seen = array( 'version' => Mobile::messages_version() );
			foreach ( array_keys( self::PHONES ) as $phone ) {
				$this->on( $phone );
				foreach ( array( null, '', '0', '1', '2', 'proposals', 1, true ) as $board ) {
					$seen[ $phone ][] = Mobile::messages( $board );
				}
			}
			$this->on( 'cora-admin' );
			$console          = Announcements::console();
			$seen['wp-admin'] = $console['notices'];
			$seen['counted']  = count( Announcements::active() );
			return $seen;
		};
		$before = $read();

		foreach ( array( 'eli-phone', 'gabe-admin', 'sol-admin' ) as $n => $phone ) {
			$this->on( $phone );
			$this->propose( 'new-' . $n, array( 'title' => 'Secret words', 'body' => 'Secret words' ) );
			$this->change( 'change-' . $n, 'notice-1', array( 'title' => 'Secret words', 'body' => 'Secret words' ) );
		}
		self::assertSame( $before, $read() );
		self::assertStringNotContainsString( 'Secret words', (string) json_encode( $read() ) );
		self::assertSame( array(), $this->woken( 'message_pending' ), 'No phone hears of a new notice.' );

		// Nor when they are declined or taken back.
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'new-0' ), false );
		Mobile::decide_notice( $this->id( 'change-0' ), false );
		$this->on( 'gabe-admin' );
		Mobile::withdraw_notice( $this->id( 'new-1' ) );
		self::assertSame( $before, $read() );
		self::assertSame( array(), $this->woken( 'message_pending' ) );
	}

	// ----- Approving a new notice. -----

	public function test_an_approved_notice_is_on_the_board_as_if_its_author_posted_it_now(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one', array( 'title' => 'Hall cleaning', 'expiryDays' => 14, 'audienceType' => 'all', 'category' => 'schedules' ) );
		// It waited for five days: the days it stays up count from the approval.
		$this->db->query( "UPDATE wp_clm_announcement_proposals SET created_at = '" . gmdate( 'Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS ) . "'" );
		$version = Announcements::version();

		$this->on( 'sam-admin' );
		$list = Mobile::decide_notice( $this->id( 'one' ), true );
		self::assertSame( array( array(), array( 'approved' ), array( 'Sam Secretary' ) ), array( $list['waiting'], array_column( $list['answered'], 'status' ), array_column( $list['answered'], 'resolvedByName' ) ) );

		$rows = $this->board_rows();
		self::assertCount( 1, $rows );
		$notice = $rows[0];
		self::assertSame( array( 'Hall cleaning', 'schedules', 'all', '0' ), array( $notice['title'], $notice['category'], $notice['audience_type'], $notice['is_pinned'] ) );
		self::assertSame( array( 'Eli Elder', 'p-eli', null ), array( $notice['author_name'], $notice['author_participant_id'], $notice['author_user_id'] ) );
		self::assertEqualsWithDelta( time(), strtotime( $notice['created_at'] . ' UTC' ), 10 );
		self::assertSame( 14 * DAY_IN_SECONDS, strtotime( $notice['expires_at'] . ' UTC' ) - strtotime( $notice['created_at'] . ' UTC' ) );
		self::assertNotSame( $version, Announcements::version() );
		self::assertSame( $notice['id'], $this->proposal( 'one' )['announcement_id'], 'What was sent says which notice it became.' );
		self::assertSame( (string) self::SECRETARY, $this->proposal( 'one' )['resolved_by'] );

		foreach ( array( 'eli-phone' => true, 'eli-web' => true, 'sam-admin' => false, 'paul-phone' => false ) as $phone => $mine ) {
			$this->on( $phone );
			$shown = Mobile::messages( '1' )['messages'];
			self::assertSame( array( array( 'Eli Elder', $mine ) ), array_map( static fn ( array $row ): array => array( $row['authorName'], $row['mine'] ), $shown ), $phone );
		}

		// One entry says who approved it; no second one says that the Secretary posted something.
		self::assertSame( 1, $this->audits( 'announcement.approve' ) );
		self::assertSame( 0, $this->audits( 'announcement.send' ) );
		$entry = $this->db->get_row( "SELECT * FROM wp_clm_audit_log WHERE action_name = 'announcement.approve'" );
		self::assertSame( array( (string) self::SECRETARY, 'announcement_proposal', $this->id( 'one' ) ), array( $entry['actor_user_id'], $entry['object_type'], $entry['object_id'] ) );
	}

	public function test_an_approved_notice_stays_up_until_it_is_turned_off_when_it_was_written_so(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one', array( 'isStanding' => true, 'expiryDays' => null ) );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), true );
		self::assertNull( $this->board_rows()[0]['expires_at'] );
	}

	/** @return array<string,array{0:string,1:string,2:array<string,mixed>,3:list<string>}> Who writes, who approves, for whom, and whose phones are woken. */
	public static function audiencesAndPhones(): array {
		return array(
			'everybody'                                  => array( 'eli-phone', 'cora-admin', array( 'audienceType' => 'all' ), array( 'cora-phone', 'gabe-admin', 'mark-phone', 'paul-phone', 'sam-admin', 'sam-phone', 'sol-admin', 'sol-phone' ) ),
			'the elders'                                 => array( 'eli-web', 'sam-admin', array( 'audienceType' => 'elders' ), array( 'cora-admin', 'cora-phone', 'gabe-admin', 'sam-phone', 'sol-admin', 'sol-phone' ) ),
			'the servants'                               => array( 'eli-phone', 'cora-admin', array( 'audienceType' => 'ministerial_servants' ), array( 'mark-phone' ) ),
			'a group'                                    => array( 'gabe-admin', 'cora-admin', array( 'audienceType' => 'group', 'audienceGroupId' => self::GROUP ), array( 'cora-phone', 'eli-phone', 'eli-web', 'mark-phone', 'paul-phone', 'sam-admin', 'sam-phone', 'sol-admin', 'sol-phone' ) ),
			'the Service Overseer, on both their phones' => array( 'sol-admin', 'sam-admin', array( 'audienceType' => 'elders' ), array( 'cora-admin', 'cora-phone', 'eli-phone', 'eli-web', 'gabe-admin', 'sam-phone' ) ),
		);
	}

	/**
	 * @param array<string,mixed> $audience
	 * @param list<string>        $woken
	 */
	#[DataProvider( 'audiencesAndPhones' )]
	public function test_approving_wakes_the_audience_but_not_the_author_or_who_approved( string $author, string $approver, array $audience, array $woken ): void {
		$this->on( $author );
		$this->propose( 'one', $audience );
		$this->on( $approver );
		Mobile::decide_notice( $this->id( 'one' ), true );
		self::assertSame( $woken, $this->woken( 'message_pending' ) );
		// The answer comes in the author's Inbox instead, on every phone of theirs.
		$theirs = array_keys( array_filter( self::PHONES, static fn ( array $phone ): bool => self::PHONES[ $author ][1] === $phone[1] ) );
		self::assertSame( array(), array_diff( $theirs, $this->woken( 'inbox_pending' ) ) );
	}

	// ----- Approving a change. -----

	/** @return array<string,array{0:array<string,mixed>,1:string|null}> The change, and the end date after it: '' is the one it had, null is none. */
	public static function endDates(): array {
		return array(
			'keeps its end date'      => array( array( 'isStanding' => false, 'expiryDays' => null ), '' ),
			'30 days from now'        => array( array( 'isStanding' => false, 'expiryDays' => 30 ), '+30 days' ),
			'stays until turned off'  => array( array( 'isStanding' => true, 'expiryDays' => null ), null ),
		);
	}

	/** @param array<string,mixed> $end */
	#[DataProvider( 'endDates' )]
	public function test_an_approved_change_keeps_the_pin_the_files_and_the_end_date_as_it_said( array $end, ?string $expires ): void {
		$this->board( 'notice-1', array( 'isPinned' => true, 'audienceType' => 'elders', 'title' => 'Old title', 'body' => 'Old words' ), '2030-01-24 09:00:00' );
		$this->addFile( 'file-1', 'notice-1' );
		$before = $this->board_rows()[0];

		$this->on( 'eli-phone' );
		$list = $this->change( 'one', 'notice-1', array( 'title' => 'New title', 'body' => 'New words', 'audienceType' => 'all' ) + $end );
		self::assertSame( array( 'Old title', 'Old words', 'elders' ), array( $list['waiting'][0]['current']['title'], $list['waiting'][0]['current']['body'], $list['waiting'][0]['current']['audienceType'] ) );
		self::assertSame( array( $before ), $this->board_rows(), 'The old words stay up until somebody approves the new ones.' );

		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), true );
		$after = $this->board_rows();
		self::assertCount( 1, $after );
		self::assertSame( array( 'New title', 'New words', 'all', '1' ), array( $after[0]['title'], $after[0]['body'], $after[0]['audience_type'], $after[0]['is_pinned'] ) );
		self::assertSame( array( $before['author_name'], $before['author_user_id'], $before['created_at'] ), array( $after[0]['author_name'], $after[0]['author_user_id'], $after[0]['created_at'] ) );
		if ( '+30 days' === $expires ) {
			self::assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, strtotime( $after[0]['expires_at'] . ' UTC' ), 10 );
		} else {
			self::assertSame( '' === $expires ? '2030-01-24 09:00:00' : null, $after[0]['expires_at'] );
		}
		self::assertSame( array( 'file-1' ), array_column( Mobile::messages( '1' )['messages'][0]['attachments'], 'id' ) );
		self::assertSame( array(), $this->woken( 'message_pending' ), 'A change made at once wakes nobody either.' );
		self::assertSame( array( 1, 1 ), array( $this->audits( 'announcement.approve' ), $this->audits( 'announcement.update' ) ) );
	}

	// ----- A change, or a board, that moved on meanwhile. -----

	public function test_a_change_that_cannot_be_sent_is_refused_with_the_code_the_apps_know(): void {
		$this->board( 'notice-1', array( 'title' => 'Letter', 'audienceType' => 'elders' ) );
		$this->board( 'notice-2', array( 'title' => 'For the servants', 'audienceType' => 'ministerial_servants' ) );
		$this->on( 'eli-phone' );
		$stale = $this->revision( 'notice-1' );
		$this->db->update( 'wp_clm_announcements', array( 'body' => 'Corrected by the Secretary' ), array( 'id' => 'notice-1' ) );
		$this->assertRefused( 'noticeChanged', fn () => $this->change( 'one', 'notice-1', array( 'title' => 'Mine' ), $stale ) );
		self::assertStringContainsString( 'If you wrote something, copy it first.', $this->refusal( fn () => $this->change( 'one', 'notice-1', array( 'title' => 'Mine' ), $stale ) )->getMessage() );
		$this->assertRefused( 'nothingChanged', fn () => $this->change( 'one', 'notice-1' ) );
		// What an elder cannot read is not there for them, whatever they send.
		self::assertSame( array( 'notice-1' ), array_column( Mobile::notice_proposals()['notices'], 'id' ) );
		$this->assertRefused( 'noticeGone', fn () => $this->change( 'one', 'notice-2', array( 'title' => 'Mine' ) ) );
		$this->on( 'cora-admin' );
		Mobile::turn_off_message( 'notice-1' );
		$this->on( 'eli-phone' );
		$this->assertRefused( 'noticeGone', fn () => $this->change( 'one', 'notice-1', array( 'title' => 'Mine' ), $stale ) );
		self::assertSame( array(), $this->db->get_results( 'SELECT id FROM wp_clm_announcement_proposals' ) );
	}

	/** @return array<string,array{0:callable(self):void,1:array<string,mixed>,2:array<string,mixed>,3:bool}> What happens meanwhile, what was sent, how the notice was, and whether a change shows as outdated. */
	public static function meanwhile(): array {
		$sql = static fn ( string $statement ): callable => static function ( self $test ) use ( $statement ): void {
			$test->db->query( $statement );
		};
		return array(
			'its text was changed'                             => array( $sql( "UPDATE wp_clm_announcements SET body = 'Other words' WHERE id = 'notice-1'" ), array( 'title' => 'Mine' ), array(), true ),
			'its end date was changed'                         => array( $sql( "UPDATE wp_clm_announcements SET expires_at = NULL WHERE id = 'notice-1'" ), array( 'title' => 'Mine' ), array(), true ),
			'it was taken down'                                => array( $sql( "UPDATE wp_clm_announcements SET disabled_at = '2026-01-01 00:00:00' WHERE id = 'notice-1'" ), array( 'title' => 'Mine' ), array(), true ),
			'it ended'                                         => array( $sql( "UPDATE wp_clm_announcements SET expires_at = '2026-01-01 00:00:00' WHERE id = 'notice-1'" ), array( 'title' => 'Mine' ), array(), true ),
			// Whoever added a file for the elders did not mean it for everyone.
			'a file was added and the change shows it to more' => array( static fn ( self $test ) => $test->addFile( 'file-2', 'notice-1' ), array( 'audienceType' => 'all' ), array( 'audienceType' => 'elders' ), true ),
			'the group it is for was closed'                   => array( $sql( 'UPDATE wp_clm_groups SET active = 0 WHERE id = ' . self::GROUP ), array( 'audienceType' => 'group', 'audienceGroupId' => self::GROUP ), array(), false ),
		);
	}

	/**
	 * @param callable(self):void $happens
	 * @param array<string,mixed> $change
	 * @param array<string,mixed> $notice
	 */
	#[DataProvider( 'meanwhile' )]
	public function test_a_change_that_can_no_longer_be_made_stays_for_the_approver_to_decline( callable $happens, array $change, array $notice, bool $outdated ): void {
		$this->board( 'notice-1', $notice );
		$this->on( 'eli-phone' );
		self::assertFalse( $this->change( 'one', 'notice-1', $change )['waiting'][0]['outdated'] );
		$happens( $this );
		$board = $this->board_rows();

		$this->on( 'cora-admin' );
		self::assertSame( array( $outdated ), array_column( Mobile::notice_proposals()['waiting'], 'outdated' ) );
		$this->assertRefused( 'cannotBeMade', fn () => Mobile::decide_notice( $this->id( 'one' ), true ) );
		self::assertSame( array( 'open', null, null ), array_values( array_intersect_key( $this->proposal( 'one' ), array_flip( array( 'status', 'resolved_at', 'resolved_by' ) ) ) ) );
		self::assertSame( $board, $this->board_rows() );
		self::assertSame( array( 0, 0 ), array( $this->audits( 'announcement.approve' ), $this->audits( 'announcement.update' ) ) );
		self::assertSame( array( 'p-cora', 'p-sam' ), $this->inboxOf( 'notice_proposal' ), 'It still waits for an answer.' );

		Mobile::decide_notice( $this->id( 'one' ), false );
		self::assertSame( 'declined', $this->proposal( 'one' )['status'] );
	}

	public function test_a_file_added_to_a_notice_does_not_stop_a_change_for_the_same_people(): void {
		$this->board( 'notice-1', array( 'audienceType' => 'elders' ) );
		$this->on( 'eli-phone' );
		$this->change( 'one', 'notice-1', array( 'title' => 'Mine' ) );
		$this->addFile( 'file-1', 'notice-1' );
		$this->on( 'cora-admin' );
		self::assertSame( array( false ), array_column( Mobile::notice_proposals()['waiting'], 'outdated' ) );
		Mobile::decide_notice( $this->id( 'one' ), true );
		self::assertSame( 'Mine', $this->board_rows()[0]['title'] );
	}

	// ----- Only a title and a document. -----

	public function test_a_change_to_a_notice_that_is_only_a_document_needs_no_text(): void {
		$rules   = $this->fixture['documentOnly'];
		$current = $rules['waiting']['current'];
		$this->board( 'notice-3', array( 'title' => $current['title'], 'category' => $current['category'] ), $current['expiresAt'] );
		$this->addFile( 'file-3', 'notice-3' );
		$this->db->update( 'wp_clm_announcements', array( 'body' => '' ), array( 'id' => 'notice-3' ) );

		$this->on( 'eli-phone' );
		$list = Mobile::propose_notice( array( 'revision' => $this->revision( 'notice-3' ) ) + $rules['send'] );
		$this->db->update( 'wp_clm_announcement_proposals', array( 'created_at' => $rules['waiting']['createdAt'] ), array( 'id' => $rules['send']['id'] ) );
		self::assertSame( '', $this->db->get_row( 'SELECT body FROM wp_clm_announcement_proposals' )['body'], 'Nobody wrote a text.' );
		self::assertTrue( $list['waiting'][0]['noText'] );
		$this->assertSameAnswer( $rules['waiting'], Mobile::notice_proposals()['waiting'][0] );

		$this->on( 'cora-admin' );
		Mobile::decide_notice( $rules['send']['id'], true );
		self::assertSame( array( 'Announcements for February', '' ), array( $this->board_rows()[0]['title'], $this->board_rows()[0]['body'] ) );
	}

	public function test_a_text_that_is_taken_away_is_told_and_what_an_older_app_sends_back_is_no_text(): void {
		$this->board( 'notice-1', array( 'body' => 'Please read the letter.' ) );
		$this->addFile( 'file-1', 'notice-1' );
		$this->on( 'eli-phone' );
		$sent = $this->change( 'one', 'notice-1', array( 'body' => Announcements::FILE_ONLY_TEXT ) )['waiting'][0];
		self::assertSame( array( Announcements::FILE_ONLY_TEXT, true ), array( $sent['body'], $sent['noText'] ) );
		self::assertSame( 'Please read the letter.', $sent['current']['body'] );
		self::assertArrayNotHasKey( 'noText', $sent['current'] );

		// Not approved: its author still reads that it had no text.
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), false, 'The text is needed.' );
		$this->on( 'eli-phone' );
		$answered = Mobile::notice_proposals()['answered'][0];
		self::assertSame( array( 'declined', true ), array( $answered['status'], $answered['noText'] ) );
	}

	public function test_a_new_notice_and_a_change_to_one_without_a_file_need_a_text(): void {
		$this->board( 'notice-1' );
		$this->on( 'eli-phone' );
		foreach ( array( fn () => $this->propose( 'one', array( 'body' => '' ) ), fn () => $this->change( 'one', 'notice-1', array( 'body' => '' ) ) ) as $send ) {
			$refused = $this->refusal( $send );
			self::assertSame( array( 400, 'message_required' ), array( $refused->status(), $refused->error_code() ) );
		}
		self::assertSame( array(), $this->db->get_results( 'SELECT id FROM wp_clm_announcement_proposals' ) );
	}

	public function test_the_words_for_a_document_are_a_text_while_the_document_is_not_there_yet(): void {
		$this->board( 'notice-1', array( 'body' => Announcements::FILE_ONLY_TEXT ) );
		$this->on( 'eli-phone' );
		$this->change( 'one', 'notice-1', array( 'title' => 'Letter for January' ) );
		// Sent again, because the first answer was lost.
		$sent = $this->change( 'one', 'notice-1', array( 'title' => 'Letter for January' ) )['waiting'];
		self::assertSame( array( Announcements::FILE_ONLY_TEXT ), array_column( $sent, 'body' ) );
		self::assertArrayNotHasKey( 'noText', $sent[0] );

		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), true );
		self::assertSame( array( 'Letter for January', Announcements::FILE_ONLY_TEXT ), array( $this->board_rows()[0]['title'], $this->board_rows()[0]['body'] ) );
	}

	public function test_a_change_without_a_text_is_not_made_once_the_file_is_gone(): void {
		$this->board( 'notice-1', array( 'body' => 'Please read the letter.' ) );
		$this->addFile( 'file-1', 'notice-1' );
		$this->on( 'eli-phone' );
		self::assertFalse( $this->change( 'one', 'notice-1', array( 'body' => '' ) )['waiting'][0]['outdated'] );
		$this->db->query( "UPDATE wp_clm_private_media SET deleted_at = '2030-01-10 09:00:00'" );
		$board = $this->board_rows();

		$this->on( 'cora-admin' );
		self::assertSame( array( true ), array_column( Mobile::notice_proposals()['waiting'], 'outdated' ), 'Approve is not offered.' );
		$this->assertRefused( 'cannotBeMade', fn () => Mobile::decide_notice( $this->id( 'one' ), true ) );
		self::assertSame( $board, $this->board_rows() );
		self::assertSame( 'open', $this->proposal( 'one' )['status'], 'It still waits for an answer.' );
	}

	public function test_a_new_notice_for_a_closed_group_and_one_for_a_full_board_stay_open(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'group', array( 'audienceType' => 'group', 'audienceGroupId' => self::GROUP ) );
		$this->propose( 'all' );
		$this->db->query( 'UPDATE wp_clm_groups SET active = 0' );
		for ( $n = 1; $n <= Announcements::MAX_ACTIVE; $n++ ) {
			$this->put( 'announcements', array( 'id' => 'full-' . $n, 'body' => 'Words', 'author_name' => 'Sam Secretary', 'expires_at' => '2030-02-01 00:00:00' ) );
		}
		$this->on( 'cora-admin' );
		$this->assertRefused( 'cannotBeMade', fn () => Mobile::decide_notice( $this->id( 'group' ), true ) );
		$this->assertRefused( 'boardFull', fn () => Mobile::decide_notice( $this->id( 'all' ), true ) );
		self::assertSame( array( 'open', 'open' ), $this->db->get_col( 'SELECT status FROM wp_clm_announcement_proposals' ) );
		self::assertCount( Announcements::MAX_ACTIVE, $this->board_rows() );

		// With room again the same one is approved.
		Mobile::turn_off_message( 'full-1' );
		Mobile::decide_notice( $this->id( 'all' ), true );
		self::assertSame( 'approved', $this->proposal( 'all' )['status'] );
	}

	// ----- The same thing twice. -----

	public function test_the_same_notice_sent_again_is_one_and_other_words_are_refused(): void {
		$this->on( 'eli-phone' );
		$first = $this->propose( 'one' );
		self::assertSame( $first, $this->propose( 'one' ) );
		$this->on( 'eli-web' );
		$this->propose( 'one' );
		self::assertCount( 1, $this->db->get_results( 'SELECT id FROM wp_clm_announcement_proposals' ) );
		self::assertSame( 1, $this->audits( 'announcement.propose' ) );
		self::assertSame( array( 'p-cora', 'p-sam' ), $this->inboxOf( 'notice_proposal' ) );

		foreach ( array( array( 'title' => 'Other' ), array( 'body' => 'Other' ), array( 'category' => 'letters' ), array( 'expiryDays' => 30 ), array( 'isStanding' => true, 'expiryDays' => null ), array( 'audienceType' => 'elders' ), array( 'audienceType' => 'group', 'audienceGroupId' => self::GROUP ) ) as $other ) {
			$this->assertRefused( 'sameIdOtherWords', fn () => $this->propose( 'one', $other ) );
		}
		// Another elder's phone with the same identifier learns nothing of it.
		$this->on( 'gabe-admin' );
		$this->assertRefused( 'sameIdOtherWords', fn () => $this->propose( 'one' ) );

		// Sent again after its answer: neither a second one, nor a refusal the phone would show as a failure.
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), true );
		$this->on( 'eli-phone' );
		self::assertSame( array( 'approved' ), array_column( $this->propose( 'one' )['answered'], 'status' ) );
		self::assertCount( 1, $this->board_rows() );
		// Nothing waits under it any more, so nobody is told to take it back first.
		$this->assertRefused( 'answeredAlready', fn () => $this->propose( 'one', array( 'title' => 'Other' ) ) );
		$this->propose( 'two' );
		Mobile::withdraw_notice( $this->id( 'two' ) );
		$this->assertRefused( 'answeredAlready', fn () => $this->propose( 'two' ) );
		$this->assertRefused( 'answeredAlready', fn () => $this->propose( 'two', array( 'title' => 'Other' ) ) );
		// Still nothing of it for somebody else.
		$this->on( 'gabe-admin' );
		$this->assertRefused( 'sameIdOtherWords', fn () => $this->propose( 'two' ) );
	}

	public function test_the_same_answer_twice_is_quiet_and_the_opposite_one_is_refused(): void {
		$this->on( 'eli-phone' );
		foreach ( array( 'yes', 'no' ) as $name ) {
			$this->propose( $name );
		}
		foreach ( array( 'yes' => true, 'no' => false ) as $name => $approve ) {
			$this->on( 'cora-admin' );
			$list = Mobile::decide_notice( $this->id( $name ), $approve );
			$this->woken( 'message_pending' );
			$this->woken( 'inbox_pending' );
			self::assertSame( $list, Mobile::decide_notice( $this->id( $name ), $approve ) );
			// The Secretary was a moment later, in WordPress.
			$this->on( 'sam-admin' );
			Announcements::admin_decide( wp_get_current_user(), $this->id( $name ), $approve );
			$this->assertRefused( 'answeredAlready', fn () => Mobile::decide_notice( $this->id( $name ), ! $approve ) );
			$this->assertRefused( 'answeredAlready', fn () => Announcements::admin_decide( wp_get_current_user(), $this->id( $name ), ! $approve ) );
			self::assertSame( array( array(), array() ), array( $this->woken( 'message_pending' ), $this->woken( 'inbox_pending' ) ), 'Nobody is alerted twice.' );
			self::assertSame( (string) self::COORDINATOR, $this->proposal( $name )['resolved_by'] );
			$this->on( 'eli-phone' );
			$this->assertRefused( 'answeredAlready', fn () => Mobile::withdraw_notice( $this->id( $name ) ) );
		}
		self::assertCount( 1, $this->board_rows() );
		self::assertSame( array( 1, 1 ), array( $this->audits( 'announcement.approve' ), $this->audits( 'announcement.decline' ) ) );
	}

	public function test_only_the_author_takes_one_back_and_from_any_of_their_phones(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one' );
		foreach ( array( 'gabe-admin', 'sol-admin', 'cora-admin', 'paul-phone' ) as $phone ) {
			$this->on( $phone );
			$refused = $this->refusal( fn () => Mobile::withdraw_notice( $this->id( 'one' ) ) );
			self::assertSame( array( 404, 'not_found' ), array( $refused->status(), $refused->error_code() ), $phone );
		}
		$this->on( 'eli-web' );
		$list = Mobile::withdraw_notice( $this->id( 'one' ) );
		self::assertSame( array( array(), array() ), array( $list['waiting'], $list['answered'] ), 'One that was taken back is not listed as answered.' );
		self::assertSame( $list, Mobile::withdraw_notice( $this->id( 'one' ) ), 'A retry is quiet.' );
		self::assertSame( 1, $this->audits( 'announcement.withdraw' ) );
		$this->on( 'cora-admin' );
		$this->assertRefused( 'answeredAlready', fn () => Mobile::decide_notice( $this->id( 'one' ), true ) );
		self::assertSame( 404, $this->refusal( static fn () => Mobile::decide_notice( 'never-sent-by-anyone', true ) )->status() );
		self::assertSame( array(), $this->board_rows() );
	}

	// ----- How many wait. -----

	public function test_ten_of_one_elder_and_fifty_together_wait_at_most(): void {
		$this->on( 'eli-phone' );
		for ( $n = 1; $n <= Notice_Proposals::MAX_OPEN_PER_AUTHOR; $n++ ) {
			$this->propose( 'eli-' . $n );
		}
		$this->on( 'eli-web' );
		$this->assertRefused( 'tooMany', fn () => $this->propose( 'eli-11' ) );
		$this->propose( 'eli-10' );
		Mobile::withdraw_notice( $this->id( 'eli-1' ) );
		self::assertCount( Notice_Proposals::MAX_OPEN_PER_AUTHOR, $this->propose( 'eli-11' )['waiting'], 'There is room again.' );

		for ( $n = 1; $n <= Notice_Proposals::MAX_OPEN - Notice_Proposals::MAX_OPEN_PER_AUTHOR; $n++ ) {
			$this->put( 'announcement_proposals', array( 'id' => 'others-' . $n, 'kind' => 'new', 'author_participant_id' => 'p-other-' . ( $n % 5 ), 'author_name' => 'Another Elder', 'title' => 'T', 'body' => 'B', 'category' => 'general', 'audience_type' => 'all', 'expiry_days' => 14 ), false );
		}
		self::assertSame( Notice_Proposals::MAX_OPEN, Notice_Proposals::waiting_count() );
		$this->on( 'gabe-admin' );
		$this->assertRefused( 'tooMany', fn () => $this->propose( 'gabe-1' ) );
		$this->on( 'cora-admin' );
		self::assertCount( Notice_Proposals::MAX_OPEN, Mobile::notice_proposals()['waiting'], 'Everything that waits can be answered.' );
		Mobile::decide_notice( 'others-1', false );
		$this->on( 'gabe-admin' );
		self::assertCount( 1, $this->propose( 'gabe-1' )['waiting'] );
	}

	public function test_one_change_of_an_elder_waits_for_each_notice(): void {
		$this->board( 'notice-1' );
		$this->board( 'notice-2' );
		$this->on( 'eli-phone' );
		$this->change( 'one', 'notice-1', array( 'title' => 'First' ) );
		$this->assertRefused( 'earlierChangeWaits', fn () => $this->change( 'two', 'notice-1', array( 'title' => 'Second' ) ) );
		$this->change( 'three', 'notice-2', array( 'title' => 'Another notice' ) );
		// Another elder may send one too. Who approves chooses, and the other one is then outdated.
		$this->on( 'gabe-admin' );
		$this->change( 'four', 'notice-1', array( 'title' => 'Third' ) );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'four' ), true );
		self::assertSame( array( 'one' => true, 'three' => false ), array_combine( array( 'one', 'three' ), array_column( Mobile::notice_proposals()['waiting'], 'outdated' ) ) );
		$this->assertRefused( 'cannotBeMade', fn () => Mobile::decide_notice( $this->id( 'one' ), true ) );

		$this->on( 'eli-phone' );
		Mobile::withdraw_notice( $this->id( 'one' ) );
		$this->change( 'two', 'notice-1', array( 'title' => 'Second' ) );
		self::assertSame( 'open', $this->proposal( 'two' )['status'] );
	}

	/** @return array<string,array{0:array<string,mixed>,1:list<string>,2:string}> Fields that change, fields that are missing, and the refusal. */
	public static function notANotice(): array {
		return array(
			'an identifier too short to be its own' => array( array( 'id' => 'short' ), array(), 'invalid_input' ),
			'no title'                              => array( array( 'title' => ' ' ), array(), 'title_required' ),
			'no words'                              => array( array( 'body' => "\u{200B}" ), array(), 'message_required' ),
			'a day'                                 => array( array( 'expiryDays' => 1 ), array(), 'expiry_invalid' ),
			'a group that is not there'             => array( array( 'audienceType' => 'group', 'audienceGroupId' => 3 ), array(), 'audience_group_required' ),
			// A missing audience must not come to mean everyone.
			'no audience'                           => array( array(), array( 'audienceType' ), 'invalid_payload' ),
			'no word about how long'                => array( array(), array( 'isStanding' ), 'invalid_payload' ),
			// Who approves pins it.
			'a pin'                                 => array( array( 'isPinned' => true ), array(), 'invalid_request' ),
			'neither a text nor a file'             => array( array( 'body' => '', 'attachments' => array() ), array(), 'message_required' ),
			'files that are no list'                => array( array( 'attachments' => array( 'fileName' => 'Letter.pdf' ) ), array(), 'attachments_invalid' ),
			'a file without its content'            => array( array( 'attachments' => array( array( 'fileName' => 'Letter.pdf', 'mimeType' => 'application/pdf' ) ) ), array(), 'attachment_invalid' ),
			'a file that is no document'            => array( array( 'attachments' => array( array( 'fileName' => 'Letter.pdf', 'mimeType' => 'application/pdf', 'contentBase64' => 'SGVsbG8=' ) ) ), array(), 'attachment_type_invalid' ),
			'four files'                            => array( array( 'attachments' => array_fill( 0, 4, array( 'id' => 'file-1' ) ) ), array(), 'too_many_attachments' ),
		);
	}

	/**
	 * @param array<string,mixed> $fields
	 * @param list<string>        $missing
	 */
	#[DataProvider( 'notANotice' )]
	public function test_what_is_not_a_whole_notice_is_refused( array $fields, array $missing, string $code ): void {
		$this->on( 'eli-phone' );
		$refused = $this->refusal( fn () => Mobile::propose_notice( array_diff_key( $fields + $this->notice( 'one' ), array_flip( $missing ) ) ) );
		self::assertSame( array( 400, $code ), array( $refused->status(), $refused->error_code() ) );
		self::assertSame( 0, Notice_Proposals::waiting_count() );
	}

	// ----- The files of a new notice. -----

	public function test_a_title_and_a_document_wait_and_go_on_the_board_together(): void {
		$rules = $this->fixture['withFile'];
		$id    = $rules['send']['id'];
		$this->on( 'eli-phone' );
		$file = Mobile::propose_notice( $rules['send'] )['waiting'][0]['attachments'][0]['id'];
		$this->db->update( 'wp_clm_announcement_proposals', array( 'created_at' => $rules['waiting']['createdAt'] ), array( 'id' => $id ) );
		$waiting                         = $rules['waiting'];
		$waiting['attachments'][0]['id'] = $file;
		$this->assertSameAnswer( $waiting, Mobile::notice_proposals()['waiting'][0] );
		self::assertSame( '', $this->db->get_row( 'SELECT body FROM wp_clm_announcement_proposals' )['body'], 'Nobody wrote a text.' );
		self::assertSame( array(), $this->board_rows() );
		$this->on( 'paul-phone' );
		self::assertSame( array(), Mobile::messages( '1' )['messages'] );

		$this->on( 'cora-admin' );
		$list = Mobile::notice_proposals();
		self::assertSame( $waiting['attachments'], $list['waiting'][0]['attachments'] );
		self::assertArrayNotHasKey( 'maxAttachments', $list, 'Whoever approves sends nothing here.' );
		Mobile::decide_notice( $id, true, null, array( $file ) );
		$notice = $this->board_rows()[0];
		self::assertSame( array( 'Memorial invitation', '', 'Eli Elder' ), array( $notice['title'], $notice['body'], $notice['author_name'] ) );
		$this->assertFilesOf( array( $notice['id'] => array( 'Invitation.pdf' ) ) );
		self::assertSame( base64_decode( $rules['send']['attachments'][0]['contentBase64'], true ), Private_Media::read_announcement_attachment( $notice['id'], $file )['bytes'] );
		// Turned off, the notice takes its file along like any other.
		$this->on( 'paul-phone' );
		$shown = Mobile::messages( '1' )['messages'][0];
		self::assertSame( array( true, array( $file ) ), array( $shown['noText'], array_column( $shown['attachments'], 'id' ) ) );
		$this->db->update( 'wp_clm_announcements', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'id' => $notice['id'] ) );
		Announcements::purge_retention();
		$this->assertFilesOf( array() );
	}

	public function test_only_the_author_and_who_approves_open_a_file(): void {
		$this->on( 'eli-phone' );
		$file = $this->files( $this->propose( 'one', array( 'attachments' => array( $this->pdf( 'Letter.pdf' ) ) ) ), 'one' )['Letter.pdf'];
		$this->propose( 'two' );
		$opens = function ( array $expected ) use ( $file ): void {
			foreach ( $expected as $phone => $answer ) {
				$this->on( $phone );
				self::assertSame( $answer, $this->opened( 'one', $file ), $phone );
			}
		};
		$pdf   = base64_decode( $this->pdf( 'Letter.pdf' )['contentBase64'], true );
		$never = array( 'gabe-admin' => 404, 'sol-admin' => 404, 'cora-phone' => 404, 'mark-phone' => 404, 'paul-phone' => 404 );
		$opens( array( 'eli-phone' => $pdf, 'eli-web' => $pdf, 'cora-admin' => $pdf, 'sam-admin' => $pdf ) + $never );
		$this->on( 'cora-admin' );
		self::assertSame( 404, $this->opened( 'two', $file ), 'It is a file of another one.' );

		Mobile::decide_notice( $this->id( 'one' ), false );
		$opens( array( 'eli-phone' => $pdf, 'cora-admin' => $pdf ) + $never );
		$this->on( 'eli-phone' );
		$file = $this->files( $this->propose( 'three', array( 'attachments' => array( $this->pdf( 'Letter.pdf' ) ) ) ), 'three' )['Letter.pdf'];
		Mobile::withdraw_notice( $this->id( 'three' ) );
		self::assertSame( $pdf, $this->opened( 'three', $file ) );
		$this->on( 'cora-admin' );
		self::assertSame( 404, $this->opened( 'three', $file ), 'What was taken back is only its author’s.' );
	}

	public function test_a_file_is_approved_only_by_whoever_was_shown_it(): void {
		$this->on( 'eli-phone' );
		$files = $this->files( $this->propose( 'one', array( 'attachments' => array( $this->pdf( 'One.pdf' ), $this->pdf( 'Two.pdf' ) ) ) ), 'one' );
		$ids   = array_values( $files );
		$this->propose( 'plain' );
		$this->on( 'cora-admin' );
		foreach ( array( null, array(), 'x', array( $ids[0] ), array( $ids[0], 'another' ), array( array( $ids[0], $ids[1] ) ) ) as $shown ) {
			$this->assertRefused( 'fileNotShown', fn () => Mobile::decide_notice( $this->id( 'one' ), true, null, $shown ) );
		}
		// The page was read before the file was damaged.
		$this->assertRefused( 'cannotBeMade', fn () => Mobile::decide_notice( $this->id( 'one' ), true, null, array( ...$ids, 'another' ) ) );
		self::assertSame( array( array(), 'open' ), array( $this->board_rows(), $this->proposal( 'one' )['status'] ) );

		// The order they were shown in does not matter, and one without a file is approved as ever.
		Mobile::decide_notice( $this->id( 'one' ), true, null, array_reverse( $ids ) );
		Mobile::decide_notice( $this->id( 'plain' ), true );
		// The answer was lost, and it is sent again: the files are on the notice now.
		Mobile::decide_notice( $this->id( 'one' ), true, null, $ids );
		self::assertCount( 2, $this->board_rows() );
		$this->assertFilesOf( array( $this->proposal( 'one' )['announcement_id'] => array( 'One.pdf', 'Two.pdf' ) ) );
	}

	public function test_a_document_that_is_gone_is_not_posted_without_it(): void {
		$this->on( 'eli-phone' );
		$file = $this->files( $this->propose( 'one', array( 'body' => '', 'attachments' => array( $this->pdf( 'Letter.pdf' ) ) ) ), 'one' )['Letter.pdf'];
		$this->db->query( 'DELETE FROM wp_clm_private_media' );
		$this->on( 'cora-admin' );
		foreach ( array( null, array( $file ) ) as $shown ) {
			$this->assertRefused( 'cannotBeMade', fn () => Mobile::decide_notice( $this->id( 'one' ), true, null, $shown ) );
		}
		self::assertSame( array(), $this->board_rows() );
	}

	public function test_what_was_taken_back_or_not_approved_is_sent_again_with_its_files(): void {
		$this->on( 'eli-phone' );
		$files = $this->files( $this->propose( 'one', array( 'attachments' => array( $this->pdf( 'One.pdf' ), $this->pdf( 'Two.pdf' ) ) ) ), 'one' );
		Mobile::withdraw_notice( $this->id( 'one' ) );
		$again = array( 'body' => '', 'attachments' => array( $this->pdf( 'Three.pdf' ), array( 'id' => $files['Two.pdf'] ) ) );
		$this->propose( 'two', $again );
		// The answer to it was lost.
		$list = $this->propose( 'two', $again );
		self::assertCount( 1, $list['waiting'] );
		self::assertSame( $files['Two.pdf'], $this->files( $list, 'two' )['Two.pdf'], 'The same file, that was not sent again.' );
		$this->assertFilesOf( array( $this->id( 'one' ) => array( 'One.pdf' ), $this->id( 'two' ) => array( 'Three.pdf', 'Two.pdf' ) ) );

		$this->on( 'cora-admin' );
		$declined = Mobile::decide_notice( $this->id( 'two' ), false, 'Add the date.' )['answered'][0];
		self::assertEqualsCanonicalizing( array( 'Three.pdf', 'Two.pdf' ), array_column( $declined['attachments'], 'fileName' ) );
		// From another phone of theirs, which only knows the list.
		$this->on( 'eli-web' );
		$list = $this->propose( 'three', array( 'revises' => $this->id( 'two' ), 'attachments' => array_map( static fn ( array $file ): array => array( 'id' => $file['id'] ), $declined['attachments'] ) ) );
		self::assertSame( array( true, array() ), array( $list['answered'][0]['resent'], $list['answered'][0]['attachments'] ) );
		$this->assertFilesOf( array( $this->id( 'one' ) => array( 'One.pdf' ), $this->id( 'three' ) => array( 'Three.pdf', 'Two.pdf' ) ) );
	}

	public function test_one_that_was_not_approved_has_its_files_again_when_the_next_one_is_taken_back(): void {
		$this->on( 'eli-phone' );
		$files = $this->files( $this->propose( 'one', array( 'body' => '', 'attachments' => array( $this->pdf( 'One.pdf' ), $this->pdf( 'Two.pdf' ) ) ) ), 'one' );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), false );
		$this->db->query( "UPDATE wp_clm_private_media SET created_at = '2020-01-01 10:00:00'" );
		$this->db->query( "UPDATE wp_clm_announcement_proposals SET created_at = '2020-01-01 10:00:00', resolved_at = '" . gmdate( 'Y-m-d H:i:s', time() - 60 ) . "'" );
		$this->on( 'eli-phone' );
		$again = array( 'revises' => $this->id( 'one' ), 'body' => '', 'attachments' => array( array( 'id' => $files['Two.pdf'] ), $this->pdf( 'Three.pdf' ) ) );
		$this->propose( 'two', $again );
		$this->assertFilesOf( array( $this->id( 'one' ) => array( 'One.pdf' ), $this->id( 'two' ) => array( 'Three.pdf', 'Two.pdf' ) ) );
		$answered = Mobile::withdraw_notice( $this->id( 'two' ) )['answered'][0];
		self::assertSame( array( false, array( 'One.pdf', 'Two.pdf' ) ), array( $answered['resent'], array_column( $answered['attachments'], 'fileName' ) ) );
		$this->assertFilesOf( array( $this->id( 'one' ) => array( 'One.pdf', 'Two.pdf' ), $this->id( 'two' ) => array( 'Three.pdf' ) ) );
		// The form that is still open names the one that was taken back.
		self::assertSame( $this->opened( 'one', $files['Two.pdf'] ), $this->opened( 'two', $files['Two.pdf'] ) );
		self::assertSame( 404, $this->opened( 'two', $files['One.pdf'] . 'x' ) );
		$three = Private_Media::list_announcement_attachments( array( $this->id( 'two' ) ), Private_Media::OWNER_TYPE_NOTICE_PROPOSAL )[ $this->id( 'two' ) ][0]['id'];
		$this->propose( 'three', array( 'attachments' => array( array( 'id' => $files['Two.pdf'] ), array( 'id' => $three ) ) ) + $again );
		$this->assertFilesOf( array( $this->id( 'one' ) => array( 'One.pdf' ), $this->id( 'three' ) => array( 'Three.pdf', 'Two.pdf' ) ) );
		$this->on( 'gabe-admin' );
		self::assertSame( 404, $this->opened( 'two', $files['Two.pdf'] ) );
	}

	public function test_a_file_that_is_not_ones_own_to_send_again_is_refused(): void {
		$with = fn ( string $name ): array => array( 'attachments' => array( $this->pdf( $name . '.pdf' ) ) );
		$this->on( 'gabe-admin' );
		$files = array( 'of another elder' => $this->files( $this->propose( 'gabes', $with( 'gabes' ) ), 'gabes' )['gabes.pdf'] );
		Mobile::withdraw_notice( $this->id( 'gabes' ) );
		$this->on( 'eli-phone' );
		$files['of one that waits']   = $this->files( $this->propose( 'waits', $with( 'waits' ) ), 'waits' )['waits.pdf'];
		$files['on the notice board'] = $this->files( $this->propose( 'posted', $with( 'posted' ) ), 'posted' )['posted.pdf'];
		$this->propose( 'back', $with( 'back' ) );
		Mobile::withdraw_notice( $this->id( 'back' ) );
		$back = Private_Media::list_announcement_attachments( array( $this->id( 'back' ) ), Private_Media::OWNER_TYPE_NOTICE_PROPOSAL )[ $this->id( 'back' ) ][0]['id'];
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'posted' ), true, null, array( $files['on the notice board'] ) );
		$before = $this->storedFiles();

		$this->on( 'eli-phone' );
		foreach ( $files + array( 'unknown' => 'no-such-file' ) as $which => $file ) {
			$refused = $this->refusal( fn () => $this->propose( 'new', array( 'attachments' => array( array( 'id' => $back ), $this->pdf( 'New.pdf' ), array( 'id' => $file ) ) ) ) );
			self::assertSame( $this->fixture['errors']['fileGone'], array( 'status' => $refused->status(), 'code' => $refused->error_code() ), $which );
		}
		self::assertSame( 400, $this->refusal( fn () => $this->propose( 'new', array( 'attachments' => array( array( 'id' => $back, 'fileName' => 'x' ) ) ) ) )->status() );
		self::assertSame( $before, $this->storedFiles() );
		self::assertNull( $this->db->get_row( "SELECT id FROM wp_clm_announcement_proposals WHERE id = '{$this->id( 'new' )}'" ) );
	}

	public function test_the_same_notice_with_other_files_is_another_one(): void {
		$with = fn ( string ...$names ): array => array( 'attachments' => array_map( fn ( string $name ): array => $this->pdf( $name ), $names ) );
		$this->on( 'eli-phone' );
		$list = $this->propose( 'one', $with( 'One.pdf', 'Two.pdf' ) );
		self::assertSame( $list, $this->propose( 'one', $with( 'Two.pdf', 'One.pdf' ) ) );
		self::assertSame( 1, $this->audits( 'announcement.propose' ) );
		foreach ( array( array(), $with( 'One.pdf' ), $with( 'One.pdf', 'One.pdf' ), $with( 'One.pdf', 'Three.pdf' ), $with( 'One.pdf', 'Two.pdf', 'Three.pdf' ) ) as $other ) {
			$this->assertRefused( 'sameIdOtherWords', fn () => $this->propose( 'one', $other ) );
		}
		$files = $this->files( $list, 'one' );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), true, null, array_values( $files ) );
		// Sent again after its answer: the files are on the notice now.
		$this->on( 'eli-phone' );
		self::assertSame( array( 'approved' ), array_column( $this->propose( 'one', $with( 'One.pdf', 'Two.pdf' ) )['answered'], 'status' ) );
		self::assertCount( 1, $this->board_rows() );
		self::assertCount( 2, $this->storedFiles() );
		// Another file is not silently left out.
		$this->assertRefused( 'answeredAlready', fn () => $this->propose( 'one', $with( 'One.pdf', 'Right.pdf' ) ) );

		$this->propose( 'two', $with( 'One.pdf' ) );
		$this->propose( 'words' );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'two' ), false );
		Mobile::decide_notice( $this->id( 'words' ), true );
		$words = $this->proposal( 'words' )['announcement_id'];
		Mobile::upload_message_attachment( $words, $this->pdf( 'Added.pdf' ) + array( 'revision' => $this->revision( $words ) ) );
		$this->on( 'eli-phone' );
		$this->propose( 'two', $with( 'One.pdf' ) );
		$this->assertRefused( 'answeredAlready', fn () => $this->propose( 'two', $with( 'Right.pdf' ) ) );
		// The Coordinator added the document meanwhile.
		$this->propose( 'words' );
	}

	public function test_a_picture_goes_on_the_board_without_the_place_where_it_was_taken(): void {
		$say     = "Exif\0\0MM\0\x2A\0\0\0\x08\0\0 taken at 29.8587 S 31.0218 E";
		$photo   = static fn ( string $say ): string => "\xFF\xD8\xFF\xE1" . pack( 'n', strlen( $say ) + 2 ) . $say . "\xFF\xDB\0\x04\1\1\xFF\xD9";
		$picture = array( 'body' => '', 'attachments' => array( array( 'fileName' => 'IMG_2041.jpeg', 'mimeType' => 'image/jpeg', 'contentBase64' => base64_encode( $photo( $say ) ) ) ) );
		$left    = $photo( str_repeat( "\0", strlen( $say ) ) );
		$this->on( 'eli-phone' );
		$this->propose( 'one', $picture );
		// The answer was lost: it is the same picture, and as large as the app knows it.
		$sent = $this->propose( 'one', $picture )['waiting'];
		self::assertSame( array( 1, strlen( $photo( $say ) ) ), array( count( $sent ), $sent[0]['attachments'][0]['byteSize'] ) );
		$file = $sent[0]['attachments'][0]['id'];
		self::assertSame( $left, $this->opened( 'one', $file ) );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), true, null, array( $file ) );
		$notice = (string) $this->proposal( 'one' )['announcement_id'];
		self::assertSame( $left, Private_Media::read_announcement_attachment( $notice, $file )['bytes'] );
		Mobile::upload_message_attachment( $notice, $picture['attachments'][0] + array( 'revision' => $this->revision( $notice ) ) );
		foreach ( Private_Media::announcement_attachment_ids( array( $notice ) ) as $id ) {
			self::assertSame( $left, Private_Media::read_announcement_attachment( $notice, $id )['bytes'] );
		}
	}

	public function test_a_change_brings_no_file_and_has_none_of_its_own(): void {
		$this->board( 'notice-1' );
		$this->addFile( 'file-1', 'notice-1' );
		$this->on( 'eli-phone' );
		$this->assertRefused( 'fileWithAChange', fn () => $this->change( 'one', 'notice-1', array( 'title' => 'Mine', 'attachments' => array( $this->pdf( 'New.pdf' ) ) ) ) );
		self::assertSame( array(), $this->change( 'one', 'notice-1', array( 'title' => 'Mine', 'attachments' => array() ) )['waiting'][0]['attachments'] );
		// An app from before files sends none with "Approve", and needs none.
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), true );
		$this->assertFilesOf( array( 'notice-1' => array( 'Letter.pdf' ) ) );
	}

	public function test_a_file_that_cannot_be_saved_sends_nothing_and_leaves_nothing(): void {
		$send = fn (): array => $this->propose( 'one', array( 'attachments' => array( $this->pdf( 'Letter.pdf' ) ) ) );
		$this->on( 'eli-phone' );
		$this->db->failWritesTo = 'private_media_parts';
		self::assertSame( 500, $this->refusal( $send )->status() );
		self::assertSame( array( 0, 0, 0 ), $this->proposalCounts() );
		self::assertSame( array(), $this->inboxOf( 'notice_proposal' ) );

		$this->db->failWritesTo = '';
		$send();
		self::assertSame( array( 1, 1, 1 ), $this->proposalCounts() );

		// A notice that cannot be posted leaves the files where they are.
		$this->on( 'cora-admin' );
		$file                   = $this->files( Mobile::notice_proposals(), 'one' )['Letter.pdf'];
		$this->db->failWritesTo = 'private_media';
		try {
			Mobile::decide_notice( $this->id( 'one' ), true, null, array( $file ) );
			self::fail( 'It was not refused.' );
		} catch ( RuntimeException ) {
			$this->db->failWritesTo = '';
		}
		self::assertSame( array( array(), 'open' ), array( $this->board_rows(), $this->proposal( 'one' )['status'] ) );
		$this->assertFilesOf( array( $this->id( 'one' ) => array( 'Letter.pdf' ) ) );
	}

	public function test_a_file_stays_with_what_waits_when_the_connection_drops_before_it_is_handed_over(): void {
		$this->on( 'eli-phone' );
		$file = $this->files( $this->propose( 'one', array( 'attachments' => array( $this->pdf( 'Letter.pdf' ) ) ) ), 'one' )['Letter.pdf'];
		$back = $this->files( $this->propose( 'back', array( 'attachments' => array( $this->pdf( 'Back.pdf' ) ) ) ), 'back' )['Back.pdf'];
		Mobile::withdraw_notice( $this->id( 'back' ) );
		$drops = function ( callable $work ): void {
			$this->db->dropConnectionAt = '/UPDATE wp_clm_private_media /';
			try {
				$work();
				self::fail( 'It was reported as done.' );
			} catch ( RuntimeException ) {
				self::assertSame( '', $this->db->dropConnectionAt, 'The connection dropped.' );
			}
		};
		$drops( fn () => $this->propose( 'again', array( 'attachments' => array( array( 'id' => $back ) ) ) ) );
		$this->on( 'cora-admin' );
		$drops( fn () => Mobile::decide_notice( $this->id( 'one' ), true, null, array( $file ) ) );
		self::assertSame( array( array(), 'open' ), array( $this->board_rows(), $this->proposal( 'one' )['status'] ) );
		$this->assertFilesOf( array( $this->id( 'one' ) => array( 'Letter.pdf' ), $this->id( 'back' ) => array( 'Back.pdf' ) ) );
		Mobile::decide_notice( $this->id( 'one' ), true, null, array( $file ) );
		self::assertCount( 1, $this->board_rows() );
	}

	public function test_a_notice_that_a_lost_connection_took_is_refused_and_its_file_cleaned_up(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'kept', array( 'attachments' => array( $this->pdf( 'Kept.pdf' ) ) ) );
		$this->db->dropConnectionAt = '/INSERT INTO wp_clm_private_media /';
		try {
			$this->propose( 'one', array( 'attachments' => array( $this->pdf( 'Letter.pdf' ) ) ) );
			self::fail( 'It was reported as sent.' );
		} catch ( Domain_Error $refused ) {
			self::assertSame( 500, $refused->status() );
		}
		self::assertSame( '', $this->db->dropConnectionAt, 'The connection dropped.' );
		self::assertSame( array( $this->id( 'kept' ) ), $this->db->get_col( 'SELECT id FROM wp_clm_announcement_proposals' ) );
		Notice_Proposals::purge_retention();
		$this->assertFilesOf( array( $this->id( 'kept' ) => array( 'Kept.pdf' ) ) );
		self::assertSame( array( 1, 1, 1 ), $this->proposalCounts() );
	}

	public function test_files_go_a_day_after_a_notice_was_taken_back_and_otherwise_with_it(): void {
		$ago = static fn ( int $days, int $minutes = 0 ): string => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS + $minutes * 60 );
		$all = array(
			'back-old'      => array( 'withdrawn', $ago( 3 ), $ago( 1, -5 ) ),
			'back-kept'     => array( 'withdrawn', $ago( 3 ), $ago( 1, 5 ) ),
			'declined-old'  => array( 'declined', $ago( 80 ), $ago( 30, -5 ) ),
			'declined-kept' => array( 'declined', $ago( 80 ), $ago( 30, 5 ) ),
			'waiting-old'   => array( 'open', $ago( 90, -5 ), null ),
			'waiting-kept'  => array( 'open', $ago( 90, 5 ), null ),
		);
		foreach ( $all as $name => [ $status, $created_at, $resolved_at ] ) {
			$this->on( 'eli-phone' );
			$this->propose( $name, array( 'attachments' => array( $this->pdf( $name . '.pdf' ) ) ) );
			$this->db->update( 'wp_clm_announcement_proposals', array( 'status' => $status, 'created_at' => $created_at, 'resolved_at' => $resolved_at ), array( 'id' => $this->id( $name ) ) );
		}
		$this->board( 'notice-1', array( 'attachments' => array( $this->pdf( 'Board.pdf' ) ) ) );
		$this->db->update( 'wp_clm_private_media', array( 'owner_id' => 'notice-1' ), array( 'owner_type' => 'announcement' ) );

		Notice_Proposals::purge_retention();
		$left = array( 'back-kept', 'declined-kept', 'waiting-kept' );
		$this->assertFilesOf( array( 'notice-1' => array( 'Board.pdf' ) ) + array_combine( array_map( $this->id( ... ), $left ), array_map( static fn ( string $name ): array => array( $name . '.pdf' ), $left ) ) );
		self::assertSame( array( 4, 4, 4 ), $this->proposalCounts(), 'The text of what was taken back stays its 30 days.' );
		self::assertSame( 'withdrawn', $this->proposal( 'back-old' )['status'] );
	}

	public function test_a_deleted_publisher_takes_their_files_along_but_not_one_that_is_on_the_board(): void {
		$with = fn ( string $name ): array => array( 'attachments' => array( $this->pdf( $name . '.pdf' ) ) );
		$this->on( 'eli-phone' );
		$this->propose( 'waits', $with( 'waits' ) );
		$file = $this->files( $this->propose( 'posted', $with( 'posted' ) ), 'posted' )['posted.pdf'];
		$this->on( 'gabe-admin' );
		$this->propose( 'gabes', $with( 'gabes' ) );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'posted' ), true, null, array( $file ) );

		$this->signInToWordPress( self::COORDINATOR );
		Participants::delete( 'p-eli' );
		$this->assertFilesOf( array( $this->board_rows()[0]['id'] => array( 'posted.pdf' ), $this->id( 'gabes' ) => array( 'gabes.pdf' ) ) );
	}

	public function test_files_that_wait_never_fill_the_notice_board(): void {
		$this->on( 'eli-phone' );
		$file = $this->files( $this->propose( 'back', array( 'attachments' => array( $this->pdf( 'Back.pdf' ) ) ) ), 'back' )['Back.pdf'];
		Mobile::withdraw_notice( $this->id( 'back' ) );
		for ( $n = 1; $n < 60; $n++ ) {
			$this->addFile( 'waiting-' . $n, 'proposal-' . $n, Private_Media::OWNER_TYPE_NOTICE_PROPOSAL );
		}
		$this->assertRefused( 'noRoomForFiles', fn () => $this->propose( 'one', array( 'attachments' => array( $this->pdf( 'Letter.pdf' ) ) ) ) );
		// One that is there already takes no more room, and neither does a text.
		$this->propose( 'one', array( 'attachments' => array( array( 'id' => $file ) ) ) );
		$this->propose( 'two' );
		$this->on( 'sam-admin' );
		$this->board( 'notice-1', array( 'attachments' => array( $this->pdf( 'Board.pdf' ) ) ) );

		// Both kinds together stay within what the board may take.
		for ( $n = 1; $n < 90; $n++ ) {
			$this->addFile( 'board-' . $n, 'notice-x' . $n );
		}
		$full = fn (): Domain_Error => $this->refusal( fn () => $this->board( 'notice-2', array( 'attachments' => array( $this->pdf( 'Board.pdf' ) ) ) ) );
		self::assertSame( array( 'attachment_quota_exceeded', true ), array( $full()->error_code(), str_contains( $full()->getMessage(), 'Remove files from older notices' ) ) );
		// An elder cannot remove any from the board.
		$this->db->query( "DELETE FROM wp_clm_private_media WHERE id = 'waiting-1'" );
		$this->addFile( 'board-90', 'notice-x90' );
		$this->on( 'eli-phone' );
		self::assertStringContainsString( 'ask the Coordinator or Secretary to add it', $this->refusal( fn () => $this->propose( 'three', array( 'attachments' => array( $this->pdf( 'Letter.pdf' ) ) ) ) )->getMessage() );
	}

	public function test_wordpress_sends_shows_and_approves_a_file(): void {
		RestRouteHarness::register();
		$post = static function ( string $path, ?array $body = null ): RouteAnswer {
			$request = new WP_REST_Request( 'POST', '/clm/v1/announcements/proposals' . $path );
			if ( null !== $body ) {
				$request->set_header( 'content-type', 'application/json' );
				$request->set_body( (string) json_encode( $body ) );
			}
			return RestRouteHarness::dispatch( $request );
		};
		$this->signInToWordPress( self::SERVICE );
		$sent = $post( '', $this->notice( 'one', array( 'body' => '', 'attachments' => array( $this->pdf( 'Letter.pdf' ) ) ) ) );
		self::assertSame( 201, $sent->status, $sent->errorMessage );
		self::assertArrayHasKey( 'maxAttachments', $sent->json );
		$file = $sent->json['proposals']['waiting'][0]['attachments'][0];
		self::assertSame( array( 'Letter.pdf', 'application/pdf' ), array( $file['fileName'], $file['mimeType'] ) );
		self::assertSame( array( 'POST', 'clm_notice_proposal_attachment_download', $this->id( 'one' ), $file['id'] ), array( $file['download']['method'], $file['download']['fields']['action'], $file['download']['fields']['announcement_id'], $file['download']['fields']['media_id'] ) );
		self::assertSame( 1, wp_verify_nonce( $file['download']['fields']['_wpnonce'], "clm_notice_proposal_attachment_download_{$this->id( 'one' )}_{$file['id']}" ) );
		$reads = fn ( int $user_id ): string => Announcements::admin_proposed_file( get_user_by( 'id', $user_id ), $this->id( 'one' ), $file['id'] )['fileName'];
		self::assertSame( array( 'Letter.pdf', 'Letter.pdf' ), array( $reads( self::SERVICE ), $reads( self::SECRETARY ) ) );
		self::assertSame( 404, $this->refusal( fn () => $reads( self::GROUP_OVERSEER ) )->status() );

		$this->signInToWordPress( self::SECRETARY );
		self::assertSame( array( $file['id'] ), array_column( Announcements::console()['proposals']['waiting'][0]['attachments'], 'id' ) );
		// A page that was opened before the update.
		self::assertSame( 'clm_attachments_not_shown', $post( "/{$this->id( 'one' )}/approve" )->errorCode );
		$approved = $post( "/{$this->id( 'one' )}/approve", array( 'attachmentIds' => array( $file['id'] ) ) );
		self::assertSame( 200, $approved->status, $approved->errorMessage );
		self::assertSame( array( 'Letter.pdf' ), array_column( $approved->json['notices'][0]['attachments'], 'fileName' ) );
	}

	// ----- Groups and publishers that go, and what grows old. -----

	public function test_combining_two_groups_takes_what_waits_along(): void {
		$this->addGroup( 5, 'Group 4' );
		$this->board( 'notice-1', array( 'audienceType' => 'group', 'audienceGroupId' => self::GROUP ) );
		$this->on( 'eli-phone' );
		$this->propose( 'group', array( 'audienceType' => 'group', 'audienceGroupId' => self::GROUP ) );
		$this->propose( 'all' );
		$this->change( 'change', 'notice-1', array( 'title' => 'Mine' ) );

		$this->on( 'cora-admin' );
		$this->signInToWordPress( self::COORDINATOR );
		Groups::combine( 'g' . self::GROUP, array( 'targetPublicId' => 'g5', 'confirmed' => true, 'expectedSourceUpdatedAt' => '2030-01-01 00:00:00', 'expectedTargetUpdatedAt' => '2030-01-01 00:00:00' ) );
		self::assertSame( array( 'group', '5' ), array( $this->proposal( 'group' )['audience_type'], $this->proposal( 'group' )['audience_group_id'] ) );
		self::assertNull( $this->proposal( 'all' )['audience_group_id'] );
		// Combining disconnects the phones of everybody who moved, so this goes on in WordPress.
		$user    = wp_get_current_user();
		$waiting = array_column( Announcements::console()['proposals']['waiting'], null, 'id' );
		self::assertSame( array( 'Group 4', false ), array( $waiting[ $this->id( 'group' ) ]['audienceLabel'], $waiting[ $this->id( 'group' ) ]['outdated'] ) );
		Announcements::admin_decide( $user, $this->id( 'group' ), true );
		// The notice itself has another audience now, so a change that was written before is sent again.
		self::assertTrue( $waiting[ $this->id( 'change' ) ]['outdated'] );
		$this->assertRefused( 'cannotBeMade', fn () => Announcements::admin_decide( $user, $this->id( 'change' ), true ) );
		$this->on( 'paul-phone' );
		self::assertSame( array( 'Group 4', 'Group 4' ), array_column( Mobile::messages( '1' )['messages'], 'audienceLabel' ) );
	}

	public function test_a_deleted_publisher_takes_what_they_sent_along_but_not_a_notice_that_is_up(): void {
		$this->on( 'eli-phone' );
		foreach ( array( 'posted', 'declined', 'waiting' ) as $name ) {
			$this->propose( $name );
		}
		$this->on( 'gabe-admin' );
		$this->propose( 'gabes' );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'posted' ), true );
		Mobile::decide_notice( $this->id( 'declined' ), false );

		$this->signInToWordPress( self::COORDINATOR );
		Participants::delete( 'p-eli' );
		self::assertSame( array( $this->id( 'gabes' ) ), $this->db->get_col( 'SELECT id FROM wp_clm_announcement_proposals' ) );
		$notice = $this->board_rows();
		self::assertCount( 1, $notice );
		self::assertSame( array( 'Eli Elder', null, null ), array( $notice[0]['author_name'], $notice[0]['author_participant_id'], $notice[0]['disabled_at'] ), 'It stays up under the name it was posted with.' );
	}

	public function test_answers_go_after_thirty_days_and_what_nobody_answers_after_ninety(): void {
		$ago = static fn ( int $days, int $minutes = 0 ): string => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS + $minutes * 60 );
		foreach (
			array(
				'answered-kept'   => array( 'approved', $ago( 80 ), $ago( 30, 5 ) ),
				'answered-old'    => array( 'approved', $ago( 80 ), $ago( 30, -5 ) ),
				'declined-old'    => array( 'declined', $ago( 80 ), $ago( 31 ) ),
				'taken-back-old'  => array( 'withdrawn', $ago( 80 ), $ago( 31 ) ),
				'taken-back-kept' => array( 'withdrawn', $ago( 80 ), $ago( 29 ) ),
				'waiting-kept'    => array( 'open', $ago( 90, 5 ), null ),
				'waiting-old'     => array( 'open', $ago( 90, -5 ), null ),
			) as $id => [ $status, $created_at, $resolved_at ]
		) {
			$this->put( 'announcement_proposals', array( 'id' => $id, 'kind' => 'new', 'author_participant_id' => 'p-eli', 'author_name' => 'Eli Elder', 'title' => 'T', 'body' => 'B', 'category' => 'general', 'audience_type' => 'all', 'expiry_days' => 14, 'status' => $status, 'created_at' => $created_at, 'resolved_at' => $resolved_at ), false );
		}
		// The list already leaves out what the daily clean-up will delete.
		$this->on( 'eli-phone' );
		self::assertSame( array( 'answered-kept' ), array_column( Mobile::notice_proposals()['answered'], 'id' ) );
		Notice_Proposals::purge_retention();
		self::assertSame( array( 'answered-kept', 'taken-back-kept', 'waiting-kept' ), $this->db->get_col( 'SELECT id FROM wp_clm_announcement_proposals ORDER BY id' ) );
		self::assertSame( array( 'answered-kept' ), array_column( Mobile::notice_proposals()['answered'], 'id' ) );
	}

	public function test_the_list_holds_the_twenty_newest_answers(): void {
		for ( $n = 1; $n <= 21; $n++ ) {
			$this->put( 'announcement_proposals', array( 'id' => sprintf( 'answer-%02d', $n ), 'kind' => 'new', 'author_participant_id' => 'p-eli', 'author_name' => 'Eli Elder', 'title' => 'T', 'body' => 'B', 'category' => 'general', 'audience_type' => 'all', 'expiry_days' => 14, 'status' => 'declined', 'resolved_at' => sprintf( '2030-01-10 09:%02d:00', $n ), 'resolved_by' => self::SECRETARY ) );
		}
		$this->on( 'cora-admin' );
		$answered = array_column( Mobile::notice_proposals()['answered'], 'id' );
		self::assertCount( $this->fixture['limits']['answered'], $answered );
		self::assertSame( array( 'answer-21', 'answer-02' ), array( $answered[0], $answered[19] ) );
	}

	// ----- The Inbox. -----

	public function test_both_who_approve_are_told_and_it_leaves_their_inbox_with_the_answer(): void {
		foreach ( array( 'approve', 'decline', 'withdraw' ) as $how ) {
			$this->on( 'eli-phone' );
			$this->propose( $how );
			self::assertSame( array( 'p-cora', 'p-sam' ), $this->inboxOf( 'notice_proposal' ), $how );
			self::assertSame( array( 'cora-admin', 'cora-phone', 'sam-admin', 'sam-phone' ), $this->woken( 'inbox_pending' ), $how );
			$item = Notifications::list_for_participant( 'p-sam' )['items'][0];
			self::assertSame(
				array( 'notice_proposal', $this->fixture['inbox']['category'], 'A notice waits for approval', 'Eli Elder wrote a notice. It waits for your approval on the Notice Board.' ),
				array( $item['kind'], $item['category'], $item['title'], $item['body'] )
			);
			if ( 'withdraw' === $how ) {
				Mobile::withdraw_notice( $this->id( $how ) );
			} else {
				$this->on( 'cora-admin' );
				Mobile::decide_notice( $this->id( $how ), 'approve' === $how );
			}
			self::assertSame( array(), $this->inboxOf( 'notice_proposal' ), $how );
			self::assertSame( 0, Notifications::list_for_participant( 'p-sam' )['unreadCount'], $how );
			$this->woken( 'inbox_pending' );
		}
	}

	public function test_an_item_never_holds_the_words_of_the_notice(): void {
		$this->board( 'notice-1' );
		$this->on( 'eli-phone' );
		$this->change( 'one', 'notice-1', array( 'title' => 'Secret words', 'body' => 'Secret words' ) );
		$items = Notifications::list_for_participant( 'p-cora' )['items'];
		self::assertSame( 'Eli Elder changed a notice. It waits for your approval on the Notice Board.', $items[0]['body'] );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), false );
		$items = array_merge( $items, Notifications::list_for_participant( 'p-eli' )['items'] );
		self::assertStringNotContainsString( 'Secret words', (string) json_encode( $items ) );
	}

	/** @return array<string,array{0:bool,1:bool,2:string,3:string,4:string}> Whether it is a change, the answer, and the item. */
	public static function answers(): array {
		return array(
			'a notice, yes' => array( false, true, 'notice_approved', 'Your notice was approved', 'Your notice was approved and is on the Notice Board now.' ),
			'a notice, no'  => array( false, false, 'notice_declined', 'Your notice was not approved', 'Your notice was not approved, so it is not on the Notice Board. Speak to the coordinator or secretary.' ),
			'a change, yes' => array( true, true, 'notice_approved', 'Your change to a notice was approved', 'Your change to a notice was approved and is on the Notice Board now.' ),
			'a change, no'  => array( true, false, 'notice_declined', 'Your change to a notice was not approved', 'Your change to a notice was not approved, so it is not on the Notice Board. Speak to the coordinator or secretary.' ),
		);
	}

	#[DataProvider( 'answers' )]
	public function test_the_author_is_told_the_answer( bool $change, bool $approve, string $kind, string $title, string $body ): void {
		$this->board( 'notice-1' );
		$this->on( 'eli-phone' );
		if ( $change ) {
			$this->change( 'one', 'notice-1', array( 'title' => 'Mine' ) );
		} else {
			$this->propose( 'one' );
		}
		$this->woken( 'inbox_pending' );
		$this->on( 'sam-admin' );
		Mobile::decide_notice( $this->id( 'one' ), $approve );
		self::assertSame( array( 'p-eli' ), $this->inboxOf( $kind ) );
		self::assertSame( array( 'eli-phone', 'eli-web' ), $this->woken( 'inbox_pending' ) );
		$item = Notifications::list_for_participant( 'p-eli' )['items'][0];
		self::assertSame( array( $kind, 'notice_board', $title, $body ), array( $item['kind'], $item['category'], $item['title'], $item['body'] ) );
	}

	// ----- The reason for "Not approved". -----

	public function test_the_author_reads_why_and_has_the_whole_notice_to_send_again(): void {
		$words = array( 'title' => 'Hall cleaning', 'body' => "Saturday at 9:00.\nBring gloves.", 'category' => 'schedules', 'audienceType' => 'group', 'audienceGroupId' => self::GROUP, 'expiryDays' => 21 );
		$this->on( 'eli-phone' );
		$this->propose( 'one', $words );
		$this->woken( 'inbox_pending' );
		$this->on( 'sam-admin' );
		$list = Mobile::decide_notice( $this->id( 'one' ), false, "  Bitte schließt auch\nGroup 3 – “Ünal” – mit ein 🙂\u{202E}  " );
		$note = 'Bitte schließt auch Group 3 – “Ünal” – mit ein 🙂';
		self::assertSame( $note, $list['answered'][0]['decisionNote'], 'One paragraph, and nothing the apps would refuse.' );
		self::assertSame( $note, $this->proposal( 'one' )['decision_note'] );

		$this->on( 'eli-web' );
		$answer = Mobile::notice_proposals()['answered'][0];
		self::assertSame( array( $note, true ), array( $answer['decisionNote'], $answer['mine'] ) );
		self::assertSame( $words, array_intersect_key( $answer, $words ) );
		self::assertSame( array( null, 'Group 3', false, false, null ), array( $answer['noticeId'], $answer['audienceLabel'], $answer['isStanding'], $answer['outdated'], $answer['current'] ) );

		// It can show in a phone's notification, so the item says that there is a reason, not which.
		$item = Notifications::list_for_participant( 'p-eli' )['items'][0];
		self::assertSame( 'Your notice was not approved, so it is not on the Notice Board. Open the Notice Board to read why, or speak to the coordinator or secretary.', $item['body'] );
		self::assertSame( array( 'eli-phone', 'eli-web' ), $this->woken( 'inbox_pending' ) );
		$audit = $this->db->get_results( "SELECT * FROM wp_clm_audit_log WHERE action_name = 'announcement.decline'" );
		self::assertCount( 1, $audit );
		self::assertStringNotContainsString( 'schlie', implode( ' ', array_map( 'strval', $audit[0] ) ) );

		// The same answer again is quiet. Another reason would be lost, so whoever gives it is told.
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), false );
		Mobile::decide_notice( $this->id( 'one' ), false, " {$note}\n" );
		$this->assertRefused( 'answeredAlready', fn () => Mobile::decide_notice( $this->id( 'one' ), false, 'Another reason' ) );
		self::assertSame( $note, $this->proposal( 'one' )['decision_note'] );
		// The same words go out again, as a new notice.
		$this->on( 'eli-phone' );
		self::assertSame( array( $this->id( 'two' ) ), array_column( $this->propose( 'two', $words )['waiting'], 'id' ) );
	}

	public function test_a_blank_reason_is_none_and_one_that_is_too_long_answers_nothing(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one' );
		$this->on( 'cora-admin' );
		foreach ( array( str_repeat( 'é', Notice_Proposals::MAX_DECISION_NOTE_CHARS + 1 ), 12, array( 'x' ) ) as $wrong ) {
			self::assertSame( 400, $this->refusal( fn () => Mobile::decide_notice( $this->id( 'one' ), false, $wrong ) )->status() );
			self::assertSame( array( 'open', null ), array( $this->proposal( 'one' )['status'], $this->proposal( 'one' )['decision_note'] ) );
		}
		Mobile::decide_notice( $this->id( 'one' ), false, " \t\n " );
		self::assertNull( $this->proposal( 'one' )['decision_note'] );
		self::assertNull( Mobile::notice_proposals()['answered'][0]['decisionNote'] );
		self::assertStringEndsWith( 'Speak to the coordinator or secretary.', Notifications::list_for_participant( 'p-eli' )['items'][0]['body'] );

		$this->on( 'eli-phone' );
		$this->propose( 'two' );
		$this->on( 'cora-admin' );
		$longest = str_repeat( 'é', Notice_Proposals::MAX_DECISION_NOTE_CHARS );
		Mobile::decide_notice( $this->id( 'two' ), false, $longest );
		self::assertSame( $longest, $this->proposal( 'two' )['decision_note'] );
	}

	/** @return array<string,array{0:string,1:string|null,2:string,3:bool}> What happened to the notice, the reason that was written, what the author reads, and whether the notice is still there. */
	public static function outOfDate(): array {
		return array(
			'the notice was changed'      => array( "body = 'Other words'", null, 'The notice was changed after this was written, so this change could not be put on it. If it is still needed, revise it and send it again.', true ),
			'the notice was taken down'   => array( "disabled_at = '2026-01-01 00:00:00'", null, 'The notice is no longer on the board, so it could not be changed. If this is still needed, send it as a new notice.', false ),
			'with a reason of their own'  => array( "body = 'Other words'", 'I put it on myself.', 'I put it on myself.', true ),
		);
	}

	#[DataProvider( 'outOfDate' )]
	public function test_the_author_of_a_change_that_came_too_late_reads_that_it_did( string $meanwhile, ?string $written, string $read, bool $there ): void {
		$this->board( 'notice-1', array( 'title' => 'Letter' ) );
		$this->on( 'eli-phone' );
		$this->change( 'one', 'notice-1', array( 'body' => 'My words' ) );
		$this->db->query( "UPDATE wp_clm_announcements SET {$meanwhile} WHERE id = 'notice-1'" );
		// An app from before the reason sends none.
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), false, $written );

		$this->on( 'eli-phone' );
		$answer = Mobile::notice_proposals()['answered'][0];
		// Older apps know these two answers only, and refuse the whole list over another one.
		self::assertSame( array( 'declined', $read, 'My words', 'notice-1', true ), array( $answer['status'], $answer['decisionNote'], $answer['body'], $answer['noticeId'], $answer['outdated'] ) );
		self::assertSame( $there ? 'Other words' : null, $answer['current']['body'] ?? null );
		self::assertLessThanOrEqual( Notice_Proposals::MAX_DECISION_NOTE_CHARS, mb_strlen( $answer['decisionNote'] ) );
	}

	public function test_a_change_that_could_still_be_made_is_declined_without_words_nobody_wrote(): void {
		$this->board( 'notice-1' );
		$this->on( 'eli-phone' );
		$this->change( 'one', 'notice-1', array( 'title' => 'Mine' ) );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), false );
		$answer = Mobile::notice_proposals()['answered'][0];
		self::assertSame( array( null, false, 'On the board' ), array( $answer['decisionNote'], $answer['outdated'], $answer['current']['title'] ) );
	}

	public function test_only_the_author_and_who_approves_read_the_reason_and_the_text(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'yes', array( 'body' => 'Private words' ) );
		$this->propose( 'no', array( 'body' => 'Private words' ) );
		$this->on( 'sam-admin' );
		Mobile::decide_notice( $this->id( 'no' ), false, 'Private reason' );
		$list = Mobile::decide_notice( $this->id( 'yes' ), true, 'Not for an approval' );
		self::assertNull( $this->proposal( 'yes' )['decision_note'] );
		// An approved one is on the board: what was sent does not come a second time.
		$shown = array_column( $list['answered'], null, 'id' );
		self::assertSame( array(), array_diff( array( 'body', 'decisionNote' ), array_keys( $shown[ $this->id( 'no' ) ] ) ) );
		self::assertSame( array(), array_intersect( array( 'body', 'decisionNote' ), array_keys( $shown[ $this->id( 'yes' ) ] ) ) );

		foreach ( array( 'gabe-admin', 'sol-admin', 'sol-phone', 'cora-phone' ) as $phone ) {
			$this->on( $phone );
			self::assertSame( array( array(), null ), array( Mobile::notice_proposals()['answered'], Mobile::notice_proposals()['decisionNoteMaxChars'] ), $phone );
			self::assertStringNotContainsString( 'Private reason', (string) json_encode( Mobile::messages( '1' ) ), $phone );
		}
		foreach ( array( self::SERVICE => array(), self::COORDINATOR => array( 'Private reason' ) ) as $user_id => $reasons ) {
			$GLOBALS['clm_test_current_user_id'] = $user_id;
			self::assertSame( $reasons, array_values( array_filter( array_column( Announcements::console()['proposals']['answered'], 'decisionNote' ) ) ) );
		}
	}

	public function test_wordpress_takes_the_reason_and_older_pages_send_none(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one' );
		$this->propose( 'two' );
		RestRouteHarness::register();
		$this->signInToWordPress( self::SECRETARY );
		foreach ( array( 'one' => '{"note":"Add the start time."}', 'two' => '{}' ) as $name => $body ) {
			$request = new WP_REST_Request( 'POST', '/clm/v1/announcements/proposals/' . $this->id( $name ) . '/decline' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( $body );
			$answer = RestRouteHarness::dispatch( $request );
			self::assertSame( 200, $answer->status, $answer->errorMessage );
		}
		self::assertSame( array( 'Add the start time.', null ), array( $this->proposal( 'one' )['decision_note'], $this->proposal( 'two' )['decision_note'] ) );
	}

	public function test_a_reason_after_an_answer_without_one_is_not_lost_without_a_word(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one' );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), false );
		$this->on( 'sam-admin' );
		$this->assertRefused( 'answeredAlready', fn () => Mobile::decide_notice( $this->id( 'one' ), false, 'Too short.' ) );
		self::assertNull( $this->proposal( 'one' )['decision_note'] );
	}

	// ----- The text of one that was not approved, sent again. -----

	public function test_what_was_not_approved_is_sent_again_once_and_again_after_taking_that_back(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'one' );
		$this->on( 'sam-admin' );
		self::assertFalse( Mobile::decide_notice( $this->id( 'one' ), false )['answered'][0]['resent'] );

		$revised = array( 'body' => 'Better words', 'revises' => $this->id( 'one' ) );
		$this->on( 'eli-phone' );
		$list = $this->propose( 'two', $revised );
		self::assertSame( array( $this->id( 'one' ), true ), array( $list['waiting'][0]['revises'], $list['answered'][0]['resent'] ) );
		// The answer to it was lost: the same notice under the same id is still one.
		self::assertCount( 1, $this->propose( 'two', $revised )['waiting'] );
		// From another phone it is a second one, whatever its words are.
		$this->on( 'eli-web' );
		$this->assertRefused( 'sentAgainAlready', fn () => $this->propose( 'three', $revised ) );
		$this->assertRefused( 'sentAgainAlready', fn () => $this->propose( 'three', array( 'title' => 'Another title' ) + $revised ) );
		self::assertCount( 2, $this->db->get_col( 'SELECT id FROM wp_clm_announcement_proposals' ) );

		self::assertFalse( Mobile::withdraw_notice( $this->id( 'two' ) )['answered'][0]['resent'] );
		$list = $this->propose( 'three', $revised );
		self::assertSame( array( $this->id( 'three' ), true ), array( $list['waiting'][0]['id'], $list['answered'][0]['resent'] ) );

		// That one is not approved either: it is the one to go on with, and the first stays sent.
		$this->on( 'cora-admin' );
		$resent = array_column( Mobile::decide_notice( $this->id( 'three' ), false )['answered'], 'resent', 'id' );
		self::assertSame( array( $this->id( 'one' ) => true, $this->id( 'three' ) => false ), array( $this->id( 'one' ) => $resent[ $this->id( 'one' ) ], $this->id( 'three' ) => $resent[ $this->id( 'three' ) ] ) );
		$this->on( 'eli-phone' );
		$this->assertRefused( 'sentAgainAlready', fn () => $this->propose( 'four', $revised ) );
		self::assertCount( 1, $this->propose( 'four', array( 'revises' => $this->id( 'three' ) ) )['waiting'] );
	}

	public function test_a_change_can_be_sent_again_as_a_change_or_as_a_new_notice(): void {
		$this->board( 'notice-1' );
		$this->on( 'eli-phone' );
		$this->change( 'one', 'notice-1', array( 'title' => 'Mine' ) );
		$this->on( 'cora-admin' );
		Mobile::decide_notice( $this->id( 'one' ), false );
		$this->on( 'eli-phone' );
		$list = $this->change( 'two', 'notice-1', array( 'title' => 'Mine again', 'revises' => $this->id( 'one' ) ) );
		self::assertSame( array( 'change', true ), array( $list['waiting'][0]['kind'], $list['answered'][0]['resent'] ) );
		Mobile::withdraw_notice( $this->id( 'two' ) );
		self::assertSame( 'new', $this->propose( 'three', array( 'revises' => $this->id( 'one' ) ) )['waiting'][0]['kind'] );
	}

	public function test_only_ones_own_that_was_not_approved_is_sent_again(): void {
		$this->on( 'eli-phone' );
		$this->propose( 'waits' );
		$this->propose( 'approved' );
		$this->propose( 'back' );
		Mobile::withdraw_notice( $this->id( 'back' ) );
		$this->on( 'gabe-admin' );
		$this->propose( 'gabes' );
		$this->on( 'sam-admin' );
		Mobile::decide_notice( $this->id( 'approved' ), true );
		Mobile::decide_notice( $this->id( 'gabes' ), false );
		$this->on( 'eli-phone' );
		foreach ( array( 'waits', 'approved', 'back', 'gabes' ) as $name ) {
			$refused = $this->refusal( fn () => $this->propose( 'new', array( 'revises' => $this->id( $name ) ) ) );
			self::assertSame( array( 400, 'invalid_input' ), array( $refused->status(), $refused->error_code() ), $name );
		}
		self::assertSame( 400, $this->refusal( fn () => $this->propose( 'new', array( 'revises' => array( 'x' ) ) ) )->status() );
		// After its 30 days the old one is deleted, while its text may still be in a form.
		self::assertNull( $this->propose( 'new', array( 'revises' => $this->id( 'gone' ) ) )['waiting'][1]['revises'] );
	}

	public function test_wordpress_sends_a_text_again_too_and_older_apps_go_on_without_the_key(): void {
		RestRouteHarness::register();
		$this->signInToWordPress( self::SERVICE );
		$send = function ( string $name, array $fields = array() ): RouteAnswer {
			$request = new WP_REST_Request( 'POST', '/clm/v1/announcements/proposals' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) json_encode( $this->notice( $name, $fields ) ) );
			return RestRouteHarness::dispatch( $request );
		};
		$send( 'one' );
		Notice_Proposals::decide( get_user_by( 'id', self::SECRETARY ), $this->id( 'one' ), false );
		self::assertSame( 201, $send( 'two', array( 'revises' => $this->id( 'one' ) ) )->status );
		self::assertTrue( Announcements::console()['proposals']['answered'][0]['resent'] );
		$again = $send( 'three', array( 'revises' => $this->id( 'one' ) ) );
		self::assertSame( array( 409, 'clm_proposal_resent' ), array( $again->status, $again->errorCode ) );
		self::assertSame( 201, $send( 'three' )->status );
	}

	public function test_who_approves_is_not_told_of_a_notice_of_their_own(): void {
		// The Secretary writes on a publisher phone, like every elder.
		$this->on( 'sam-phone' );
		$this->propose( 'one' );
		self::assertSame( array( 'p-cora' ), $this->inboxOf( 'notice_proposal' ) );
		$this->propose( 'two' );
		$this->on( 'cora-admin' );
		self::assertSame( array( false, false ), array_column( Mobile::notice_proposals()['waiting'], 'mine' ) );
		Mobile::decide_notice( $this->id( 'two' ), true );
		self::assertSame( array( 'p-sam' ), $this->inboxOf( 'notice_approved' ) );

		$this->on( 'sam-admin' );
		self::assertSame( array( true ), array_column( Mobile::notice_proposals()['waiting'], 'mine' ) );
		Mobile::decide_notice( $this->id( 'one' ), true );
		self::assertSame( array( 'p-sam' ), $this->inboxOf( 'notice_approved' ), 'Whoever answers their own notice knows the answer.' );
	}

	public function test_only_an_account_that_can_approve_is_told(): void {
		// An account that no longer holds its whole role waits for Roles & Access; a publisher past their last day is gone.
		$this->addAccount( self::COORDINATOR, Capabilities::ROLE_COORDINATOR, array_slice( Capabilities::coordinator_defaults(), 1 ), 'Cora Coordinator' );
		$this->db->query( "UPDATE wp_clm_participants SET leave_date = '2030-01-09' WHERE id = 'p-sam'" );
		$this->on( 'eli-phone' );
		$this->propose( 'one' );
		self::assertSame( array(), $this->inboxOf( 'notice_proposal' ) );
		self::assertSame( 1, Notice_Proposals::waiting_count(), 'It waits all the same.' );
	}

	// ----- Helpers. -----

	/** The next calls come from this phone. */
	private function on( string $phone ): void {
		[ $mode, $participant_id, $user_id ] = self::PHONES[ $phone ];
		$GLOBALS['clm_test_current_user_id'] = (int) $user_id;
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue(
			null,
			array( 'id' => $phone, 'mode' => $mode, 'participant_id' => $participant_id, 'wp_user_id' => $user_id )
		);
	}

	/** The account's own browser, with every group assigned to it. */
	private function signInToWordPress( int $user_id ): void {
		$GLOBALS['clm_test_current_user_id'] = $user_id;
		$GLOBALS['clm_test_ssl']             = true;
		$GLOBALS['clm_test_session_token']   = 'notice-proposals-session';
		$GLOBALS['clm_test_sessions']        = array( $user_id => array( 'notice-proposals-session' => array( 'login' => time(), 'expiration' => time() + HOUR_IN_SECONDS ) ) );
		foreach ( $this->db->get_col( 'SELECT id FROM wp_clm_groups' ) as $group_id ) {
			$this->db->insert( 'wp_clm_overseer_groups', array( 'user_id' => $user_id, 'group_id' => (int) $group_id, 'created_at' => '2030-01-01 00:00:00' ) );
		}
		Access::refresh_user_group_cache( $user_id );
	}

	/** An identifier as a phone makes one, the same for the same name. */
	private function id( string $name ): string {
		return 'proposal-of-the-test-' . $name;
	}

	/**
	 * A whole new notice, as the apps send it.
	 *
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	private function notice( string $name, array $fields = array() ): array {
		return $fields + array( 'id' => $this->id( $name ), 'title' => 'Title', 'body' => 'Words', 'category' => 'general', 'audienceType' => 'all', 'audienceGroupId' => null, 'isStanding' => false, 'expiryDays' => 14 );
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed> The list after it.
	 */
	private function propose( string $name, array $fields = array() ): array {
		return Mobile::propose_notice( $this->notice( $name, $fields ) );
	}

	/**
	 * Send a change: the notice as it is now, with some fields changed.
	 *
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed> The list after it.
	 */
	private function change( string $name, string $notice_id, array $fields = array(), ?string $revision = null ): array {
		$now = $this->db->get_row( "SELECT * FROM wp_clm_announcements WHERE id = '{$notice_id}'" );
		self::assertIsArray( $now );
		if ( isset( $fields['audienceType'] ) ) {
			$fields += array( 'audienceGroupId' => null );
		}
		return Mobile::propose_notice(
			$fields + array(
				'id'              => $this->id( $name ),
				'noticeId'        => $notice_id,
				'revision'        => $revision ?? $this->revision( $notice_id ),
				'title'           => $now['title'],
				'body'            => $now['body'],
				'category'        => $now['category'],
				'audienceType'    => $now['audience_type'],
				'audienceGroupId' => null === $now['audience_group_id'] ? null : (int) $now['audience_group_id'],
				'isStanding'      => null === $now['expires_at'],
				'expiryDays'      => null,
			)
		);
	}

	private function revision( string $notice_id ): string {
		return array_column( Announcements::active(), 'revision', 'id' )[ $notice_id ];
	}

	/**
	 * A notice the Secretary posted, with an identifier and an end date of the test's own.
	 *
	 * @param array<string,mixed> $options
	 */
	private function board( string $id, array $options = array(), string $expires_at = '2030-02-01 00:00:00' ): void {
		$made = Announcements::send( $GLOBALS['clm_test_users'][ self::SECRETARY ], $options['body'] ?? 'Words on the board', $options + array( 'title' => 'On the board' ) );
		$this->db->update( 'wp_clm_announcements', array( 'id' => $id, 'expires_at' => $expires_at ), array( 'id' => $made ) );
		$this->woken( 'message_pending' );
	}

	/** @return list<array<string,string|null>> Every notice on the board, also one that was turned off. */
	private function board_rows(): array {
		return $this->db->get_results( 'SELECT * FROM wp_clm_announcements ORDER BY created_at, id' );
	}

	/** @return array<string,string|null> */
	private function proposal( string $name ): array {
		$row = $this->db->get_row( "SELECT * FROM wp_clm_announcement_proposals WHERE id = '{$this->id( $name )}'" );
		self::assertIsArray( $row );
		return $row;
	}

	private function audits( string $action ): int {
		return (int) $this->db->get_var( "SELECT COUNT(*) FROM wp_clm_audit_log WHERE action_name = '{$action}' AND outcome = 'success'" );
	}

	/** @return list<string> Publishers with an unread item of this kind; one of them twice would show twice. */
	private function inboxOf( string $kind ): array {
		return $this->db->get_col( "SELECT recipient_participant_id FROM wp_clm_notifications WHERE kind = '{$kind}' AND read_at IS NULL ORDER BY recipient_participant_id" );
	}

	/** @return list<string> Phones that wait for a push, which are then no longer waiting. */
	private function woken( string $column ): array {
		$phones = $this->db->get_col( "SELECT device_id FROM wp_clm_web_push_subscriptions WHERE {$column} = 1 ORDER BY device_id" );
		$this->db->query( "UPDATE wp_clm_web_push_subscriptions SET {$column} = 0" );
		return $phones;
	}

	private function refusal( callable $do ): Domain_Error {
		try {
			$do();
		} catch ( Domain_Error $error ) {
			return $error;
		}
		self::fail( 'It was not refused.' );
	}

	/**
	 * The same keys, values and JSON types all the way down, in any order of the keys.
	 *
	 * @param array<string,mixed> $expected
	 * @param array<string,mixed> $actual
	 */
	private function assertSameAnswer( array $expected, array $actual ): void {
		$sorted = static function ( mixed $value ) use ( &$sorted ): mixed {
			if ( is_array( $value ) ) {
				$value = array_map( $sorted, $value );
				if ( ! array_is_list( $value ) ) {
					ksort( $value );
				}
			}
			return $value;
		};
		self::assertSame( $sorted( $expected ), $sorted( $actual ) );
	}

	/** The refusal the shared fixture gives a name to. */
	private function assertRefused( string $error, callable $do ): void {
		$refused = $this->refusal( $do );
		self::assertSame( $this->fixture['errors'][ $error ], array( 'status' => $refused->status(), 'code' => $refused->error_code() ), $refused->getMessage() );
	}

	/** Nothing a request left behind may answer the next one. */
	private function forgetRequests(): void {
		( new ReflectionProperty( Mobile::class, 'device' ) )->setValue( null, null );
		Notifications::reset_table_exists_cache();
		Web_Push::reset_runtime_caches_for_tests();
		$cache  = new ReflectionProperty( Access::class, 'group_cache' );
		$groups = array_diff_key( (array) $cache->getValue(), array_flip( array( self::COORDINATOR, self::SECRETARY, self::SERVICE, self::GROUP_OVERSEER ) ) );
		$cache->setValue( null, $groups );
	}

	/** @param list<string> $defaults The role's exact profile. */
	private function addAccount( int $user_id, string $role, array $defaults, string $name ): void {
		$caps = array_fill_keys( Capabilities::all(), false );
		foreach ( $defaults as $capability ) {
			$caps[ $capability ] = true;
		}
		$GLOBALS['clm_test_users'][ $user_id ]               = new WP_User( $user_id, array( $role ), $caps );
		$GLOBALS['clm_test_users'][ $user_id ]->display_name = $name;
	}

	private function addGroup( int $id, string $label ): void {
		$this->put( 'groups', array( 'id' => $id, 'public_id' => 'g' . $id, 'label' => $label, 'display_order' => $id ) );
	}

	/** @param array<string,mixed> $columns */
	private function addPerson( string $id, string $first, string $last, array $columns = array() ): void {
		$this->put( 'participants', $columns + array( 'id' => $id, 'group_id' => self::GROUP, 'first_name' => $first, 'last_name' => $last, 'gender' => 'M' ) );
	}

	private function addPhone( string $id, string $mode, string $participant_id, ?int $user_id ): void {
		$this->put(
			'mobile_devices',
			array(
				'id'                     => $id,
				'mode'                   => $mode,
				'participant_id'         => $participant_id,
				'wp_user_id'             => $user_id,
				'scopes'                 => 'schedule:read session:self assignments:self',
				'public_key_der'         => 'key',
				'public_key_fingerprint' => 'fingerprint-' . $id,
				'access_token_hash'      => 'access-' . $id,
				'access_expires_at'      => '2099-01-01 00:00:00',
				'refresh_token_hash'     => 'refresh-' . $id,
				'refresh_expires_at'     => '2099-01-01 00:00:00',
				'device_name'            => $id,
				'platform'               => 'android',
				'app_version'            => '0.90.0',
				'created_by'             => 1,
			)
		);
		$this->put( 'web_push_subscriptions', array( 'device_id' => $id, 'endpoint_hash' => 'endpoint-' . $id, 'subscription_ciphertext' => 'x' ) );
	}

	/**
	 * A small document as the apps send it; another name is another document.
	 *
	 * @return array{fileName:string,mimeType:string,contentBase64:string}
	 */
	private function pdf( string $name ): array {
		return array( 'fileName' => $name, 'mimeType' => 'application/pdf', 'contentBase64' => base64_encode( "%PDF-1.7\n% {$name}\n%%EOF" ) );
	}

	/**
	 * @param array<string,mixed> $list An answer with what waits.
	 * @return array<string,string> Identifiers by file name.
	 */
	private function files( array $list, string $name ): array {
		return array_column( array_column( $list['waiting'], null, 'id' )[ $this->id( $name ) ]['attachments'], 'id', 'fileName' );
	}

	/** What this phone gets when it opens a file of what was sent: the file, or the status of the refusal. */
	private function opened( string $name, string $file ): string|int {
		try {
			Mobile::download_proposal_attachment( $this->id( $name ), $file );
		} catch ( Domain_Error $error ) {
			return $error->status();
		}
		$binary = new ReflectionProperty( Mobile::class, 'binary_response' );
		$bytes  = $binary->getValue();
		$binary->setValue( null, null );
		( new ReflectionProperty( Mobile::class, 'binary_response_owner' ) )->setValue( null, null );
		return $bytes;
	}

	/** @return array<string,array{0:string,1:string}> Whose each stored file is. */
	private function storedFiles(): array {
		$files = array();
		foreach ( $this->db->get_results( 'SELECT id, owner_type, owner_id FROM wp_clm_private_media ORDER BY id' ) as $row ) {
			$files[ $row['id'] ] = array( $row['owner_type'], $row['owner_id'] );
		}
		return $files;
	}

	/**
	 * Every stored file is one of these.
	 *
	 * @param array<string,list<string>> $expected File names by the notice, or what waits, that they belong to.
	 */
	private function assertFilesOf( array $expected ): void {
		$found = array();
		foreach ( array( Private_Media::OWNER_TYPE_ANNOUNCEMENT, Private_Media::OWNER_TYPE_NOTICE_PROPOSAL ) as $type ) {
			$owners = array_column( array_filter( $this->storedFiles(), static fn ( array $file ): bool => $type === $file[0] ), 1 );
			foreach ( Private_Media::list_announcement_attachments( $owners, $type ) as $owner => $files ) {
				$found[ $owner ] = array_column( $files, 'fileName' );
				sort( $found[ $owner ] );
			}
		}
		ksort( $expected );
		ksort( $found );
		self::assertSame( $expected, $found );
	}

	/** @return array{0:int,1:int,2:int} What was sent for approval, files, and files whose content is stored. */
	private function proposalCounts(): array {
		return array_map(
			fn ( string $count ): int => (int) $this->db->get_var( $count ),
			array( 'SELECT COUNT(*) FROM wp_clm_announcement_proposals', 'SELECT COUNT(*) FROM wp_clm_private_media', 'SELECT COUNT(DISTINCT media_id) FROM wp_clm_private_media_parts' )
		);
	}

	/** A file of the Secretary's on a notice, as Private_Media stores its row. */
	private function addFile( string $id, string $notice_id, string $owner_type = Private_Media::OWNER_TYPE_ANNOUNCEMENT ): void {
		$this->put(
			'private_media',
			array(
				'id'                    => $id,
				'owner_type'            => $owner_type,
				'owner_id'              => $notice_id,
				'storage_ref_encrypted' => 'x',
				'metadata_encrypted'    => Crypto::encrypt( '{"fileName":"Letter.pdf"}', 'announcement_media.metadata', $id, null ),
				'encryption_key_id'     => 'v1',
				'mime_type'             => 'application/pdf',
				'byte_size'             => 1234,
				'sha256'                => str_repeat( 'a', 64 ),
				'status'                => 'active',
				'created_by'            => self::SECRETARY,
			)
		);
	}

	/**
	 * @param array<string,mixed> $row
	 * @param bool                $updated Whether the table has an updated_at.
	 */
	private function put( string $table, array $row, bool $updated = true ): void {
		$row += array( 'created_at' => '2030-01-01 00:00:00' ) + ( $updated && 'announcement_proposals' !== $table ? array( 'updated_at' => '2030-01-01 00:00:00' ) : array() );
		self::assertNotFalse( $this->db->insert( 'wp_clm_' . $table, $row ), $this->db->last_error );
	}
}
