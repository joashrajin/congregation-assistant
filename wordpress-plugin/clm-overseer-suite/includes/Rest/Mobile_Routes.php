<?php
/**
 * REST routes for WordPress-managed pairing and the device-bound mobile API.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Rest;

use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Notice_Proposals;
use CLM\OverseerSuite\Mobile;

defined( 'ABSPATH' ) || exit;

/** Register the isolated mobile API surface. */
final class Mobile_Routes {
	private const ADMIN_NS  = 'clm/v1';
	private const MOBILE_NS = 'clm-mobile/v1';

	/** Bind the route registry. */
	public static function register(): void {
		require_once __DIR__ . '/Controller.php';
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** Register administrator enrollment routes and signed device routes. */
	public static function routes(): void {
		// WordPress supplies a request object even to callbacks whose domain call
		// has no request parameters.
		// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found
		// One-time codes: made here, they work once for 24 hours. The list
		// shows only waiting codes the account may revoke (checked in Mobile);
		// a phone never sees them.
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/pairings',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( Mobile::class, 'admin_permission' ),
					'callback'            => static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::waiting_pairing_codes() ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( Mobile::class, 'admin_permission' ),
					'callback'            => static fn( \WP_REST_Request $request ) => Controller::run(
						static fn() => Mobile::with_fresh_admin_access(
							static fn(): array => Mobile::create_pairing( Controller::body( $request, array( 'mode', 'participantId', 'clientType', 'wpUserId' ), 4096 ) )
						),
						201
					),
				),
			)
		);
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/pairings/(?P<id>[A-Za-z0-9_-]{1,64})',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => array( Mobile::class, 'admin_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run(
					static fn() => Mobile::with_fresh_admin_access(
						static function () use ( $request ): array {
							Mobile::revoke_pairing_code( (string) $request['id'] );
							return array( 'success' => true );
						}
					)
				),
				'args'                => Controller::id_arg(),
			)
		);
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/pairing-targets',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( Mobile::class, 'admin_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::pairing_targets() ),
			)
		);
		// The people "Create one-time code" offers, each with the kind WordPress
		// decides from the person (since plugin 0.1.230); creating then sends
		// {mode: "auto"} with the person and the device.
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/pairing-people',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( Mobile::class, 'admin_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::pairing_people() ),
			)
		);
		// Connect links: 24-hour, single-use participant links that only an
		// exact Coordinator or Secretary may create or revoke (checked in Mobile).
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/connect-links',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( Mobile::class, 'admin_permission' ),
					'callback'            => static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::connect_links_overview() ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( Mobile::class, 'admin_permission' ),
					'callback'            => static fn( \WP_REST_Request $request ) => Controller::run(
						static fn() => Mobile::with_fresh_admin_access(
							static fn(): array => Mobile::create_connect_link( Controller::body( $request, array( 'participantId', 'clientType' ), 1024 ) )
						),
						201
					),
				),
			)
		);
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/connect-links/(?P<id>[A-Za-z0-9_-]{1,64})',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => array( Mobile::class, 'admin_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run(
					static fn() => Mobile::with_fresh_admin_access(
						static function () use ( $request ): array {
							Mobile::revoke_connect_link( (string) $request['id'] );
							return array( 'success' => true );
						}
					)
				),
				'args'                => Controller::id_arg(),
			)
		);
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/devices',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( Mobile::class, 'admin_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::devices() ),
			)
		);
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/participants',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( Mobile::class, 'schedule_admin_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::pairing_participants() ),
			)
		);
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/devices/clear-disconnected',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( Mobile::class, 'admin_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run(
					static fn() => Mobile::with_fresh_admin_access( static fn(): array => Mobile::clear_disconnected_devices() )
				),
			)
		);
		register_rest_route(
			self::ADMIN_NS,
			'/mobile/devices/(?P<id>[A-Za-z0-9_-]{1,64})',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => array( Mobile::class, 'admin_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run(
					static fn() => Mobile::with_fresh_admin_access(
						static function () use ( $request ): array {
							Mobile::revoke_device( (string) $request['id'] );
							return array( 'success' => true );
						}
					)
				),
				'args'                => Controller::id_arg(),
			)
		);

		register_rest_route(
			self::MOBILE_NS,
			'/pair',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( Mobile::class, 'public_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run(
					static fn(): array => Mobile::pair( Controller::body( $request, array( 'pairingCode', 'pairingVersion', 'mode', 'publicKey', 'deviceName', 'platform', 'appVersion' ), 8192 ), $request ),
					201
				),
			)
		);
		self::mobile_route( '/token/refresh', 'POST', array( 'schedule:read', 'session:self' ), static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::refresh() ), true );
		self::mobile_route(
			'/disconnect',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static function (): array {
					Mobile::disconnect();
					return array( 'success' => true );
				}
			)
		);
		self::mobile_route( '/me', 'GET', array( 'schedule:read', 'session:self' ), static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::me() ) );
		// The person confirms they have read the privacy notice GET /me carried
		// (since plugin 0.1.239). Every connected device may send it, under the
		// same existing scopes as /me. No new scope: older apps reject refreshed
		// credentials that carry an unknown one.
		self::mobile_route(
			'/privacy-notice/acknowledgement',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::acknowledge_privacy_notice( Controller::body( $request, array( 'revision' ), 256 ) )
			)
		);
		// Congregation Notice Board notices. Every device reads them;
		// sending, editing, pinning, attaching files, and turning off need an
		// administrator device whose account is the Coordinator or Secretary
		// (checked in Mobile). No new scope: older apps reject refreshed
		// credentials that carry an unknown one. board=1 comes from an app that
		// knows titles, files and long notices; without it the answer is one an
		// older app accepts.
		self::mobile_route( '/messages', 'GET', array( 'schedule:read', 'session:self' ), static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::messages( $request->get_query_params()['board'] ?? null ) ) );
		self::mobile_route(
			'/messages',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::send_message(
					Controller::body(
						$request,
						array( 'body', 'title', 'category', 'isPinned', 'expiryDays', 'isStanding', 'audienceType', 'audienceGroupId', 'attachments' ),
						15728640
					),
					$request->get_query_params()['board'] ?? null
				),
				201
			)
		);
		self::mobile_route(
			'/messages/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_message(
					(string) $request['id'],
					Controller::body(
						$request,
						array( 'title', 'body', 'category', 'isPinned', 'expiryDays', 'isStanding', 'audienceType', 'audienceGroupId', 'revision' ),
						32768
					)
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/messages/(?P<id>[A-Za-z0-9_-]{1,64})/pin',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::set_message_pinned(
					(string) $request['id'],
					Controller::body( $request, array( 'pinned' ), 256 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/messages/(?P<id>[A-Za-z0-9_-]{1,64})/attachments',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::upload_message_attachment(
					(string) $request['id'],
					Controller::body( $request, array( 'fileName', 'mimeType', 'contentBase64', 'revision' ), 12582912 )
				),
				201
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/messages/(?P<id>[A-Za-z0-9_-]{1,64})/attachments/(?P<mediaId>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::delete_message_attachment( (string) $request['id'], (string) $request['mediaId'] )
			),
			false,
			array_merge(
				Controller::id_arg(),
				array(
					'mediaId' => array(
						'required'          => true,
						'validate_callback' => static fn( mixed $value ): bool => is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $value ),
					),
				)
			)
		);
		self::mobile_route(
			'/messages/(?P<id>[A-Za-z0-9_-]{1,64})/attachments/(?P<mediaId>[A-Za-z0-9_-]{1,64})',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::download_message_attachment( (string) $request['id'], (string) $request['mediaId'] )
			),
			false,
			array_merge(
				Controller::id_arg(),
				array(
					'mediaId' => array(
						'required'          => true,
						'validate_callback' => static fn( mixed $value ): bool => is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $value ),
					),
				)
			)
		);
		self::mobile_route(
			'/messages/(?P<id>[A-Za-z0-9_-]{1,64})/turn-off',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::turn_off_message( (string) $request['id'], $request->get_query_params()['board'] ?? null ) ),
			false,
			Controller::id_arg()
		);
		// Connect links from the Coordinator's or Secretary's phone, and since
		// plugin 0.1.230 one-time codes for the iPhone/iPad web app
		// ({participantId, clientType: "web"}). Every administrator phone holds
		// schedule:read; Mobile refuses participant phones and every other
		// role, so no scope is added.
		self::mobile_route( '/connect-links', 'GET', 'schedule:read', static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::device_connect_links() ) );
		self::mobile_route(
			'/connect-links',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::device_create_connect_link( Controller::body( $request, array( 'participantId', 'clientType' ), 1024 ) ),
				201
			)
		);
		self::mobile_route(
			'/connect-links/(?P<id>[A-Za-z0-9_-]{1,64})/revoke',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::device_revoke_connect_link( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		// The background check asks only "did anything change?", unsigned, so
		// it never spends a phone's one-use refresh credential. One value for
		// every phone, the same as in its list; see Announcements::version().
		register_rest_route(
			self::MOBILE_NS,
			'/messages/version',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( Mobile::class, 'public_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::messages_version() ),
			)
		);
		// Notices the other elders write (since plugin 0.1.322). They wait for
		// the Coordinator or Secretary, who answer from an administrator device.
		// An elder sends from any connected device; that they are one now is
		// checked in Mobile. No new scope, as for messages.
		self::mobile_route( '/messages/proposals', 'GET', array( 'schedule:read', 'session:self' ), static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::notice_proposals() ) );
		self::mobile_route(
			'/messages/proposals',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::propose_notice( Controller::body( $request, Notice_Proposals::INPUT_KEYS, 15728640 ) ),
				201
			)
		);
		self::mobile_route(
			'/messages/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/attachments/(?P<mediaId>[A-Za-z0-9_-]{1,64})',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): \WP_REST_Response => Mobile::download_proposal_attachment( (string) $request['id'], (string) $request['mediaId'] ) ),
			false,
			array_merge( Controller::id_arg(), Controller::id_arg( 'mediaId' ) )
		);
		self::mobile_route(
			'/messages/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/withdraw',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::withdraw_notice( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/messages/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/approve',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::decide_notice( (string) $request['id'], true, null, Controller::optional_body( $request, array( 'attachmentIds' ), 4096 )['attachmentIds'] ?? null ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/messages/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/decline',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::decide_notice( (string) $request['id'], false, Controller::optional_body( $request, array( 'note' ), 4096 )['note'] ?? null ) ),
			false,
			Controller::id_arg()
		);
		// Personal notification inbox. Reuses `assignments:self` so existing paired
		// participant phones and linked administrator phones keep working without re-pairing.
		self::mobile_route( '/inbox', 'GET', 'assignments:self', static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::inbox() ) );
		self::mobile_route(
			'/inbox/(?P<id>[A-Za-z0-9_-]{1,64})/read',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::mark_inbox_read( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/inbox/read-all',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::mark_all_inbox_read() )
		);
		// Unsigned per-device inbox version check (token in POST body, never URL).
		register_rest_route(
			self::MOBILE_NS,
			'/inbox/version',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( Mobile::class, 'public_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run(
					static fn(): array => Mobile::inbox_version( Controller::body( $request, array( 'token' ), 256 ) )
				),
			)
		);
		// Hall cleaning and gardening. Every phone and web app reads the plan;
		// changes need the Coordinator's phone or a cleaning coordinator's
		// device (checked in Mobile). No new scope, as for messages.
		self::mobile_route(
			'/hall-duties',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::hall_duties( $request->get_param( 'from' ), $request->get_param( 'weeks' ) )
			)
		);
		self::mobile_route(
			'/hall-duties',
			'PUT',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_hall_duties( Controller::body( $request, array( 'weeks' ), 65536 ) )
			)
		);
		// The rotation helper: fill unplanned weeks with a repeating pattern.
		self::mobile_route(
			'/hall-duties/fill',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::fill_hall_duties( Controller::body( $request, array( 'from', 'weeks', 'duties', 'pattern' ), 8192 ) )
			)
		);
		// The rota as a PDF (congregation names only), for hall editors to share.
		self::mobile_route(
			'/hall-duties/rota-pdf',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::hall_rota_pdf( $request->get_param( 'from' ), $request->get_param( 'weeks' ) )
			)
		);
		// The view-only link's page (/clm/hall-rota/#k=<key>) reads the rota
		// here. Unsigned: the key in the body is the credential.
		register_rest_route(
			self::MOBILE_NS,
			'/hall-rota',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( Mobile::class, 'public_permission' ),
				'callback'            => static fn( \WP_REST_Request $request ) => Controller::run(
					static fn(): \WP_REST_Response => Mobile::hall_rota_view( Controller::body( $request, array( 'key' ), 1024 ) )
				),
			)
		);
		// The iPhone/iPad participant web app reads the same schedule under its
		// session:self login (since plugin 0.1.221). No new scope: a new one
		// would erase older logins on refresh. Mobile::schedule_response()
		// allows session:self only for a participant web device, so a
		// territory-only Group Overseer device still gets 403. schedule:read
		// stays first, so a phone holding it matches as before.
		// classrooms=1 asks for the auxiliary classrooms' slots (older apps and
		// pages show no room and would save them into the main hall).
		// meetings=1 says that the app knows an event can cancel one of a week's
		// two meetings (since schema 1.0.85); any other is told so in words.
		// drafts=1 says that it knows names can wait to be published (since
		// schema 1.0.89); any other reads it in the names and the week's text.
		self::mobile_route(
			'/schedule',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::schedule_response( $request->get_param( 'from' ), $request->get_param( 'to' ), $request->get_param( 'classrooms' ), $request->get_param( 'slips' ), $request->get_param( 'meetings' ), $request->get_param( 'drafts' ) )
			)
		);
		// Names that wait to be published, and Publish (since plugin 0.1.329).
		// No new scope: Mobile allows only an administrator's phone that may
		// change the schedule in question, by its own swap scope, so a phone
		// that holds another of the four is refused there.
		self::mobile_route(
			'/schedule-drafts',
			'GET',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::schedule_drafts( $request->get_param( 'kind' ), $request->get_param( 'month' ) )
			)
		);
		self::mobile_route(
			'/schedule-drafts/publish',
			'POST',
			array( 'schedule:swap', 'support-roster:swap', 'service-schedule:swap', 'public-talks:swap' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::publish_schedule_draft( Controller::body( $request, array( 'kind', 'month', 'expectedToken' ), 2048 ) )
			)
		);
		// Single-page S-89 student assignment slip PDF (since plugin 0.1.321).
		// Uses existing schedule:swap scope so paired admin devices need not re-pair;
		// participant devices lack schedule:swap and receive HTTP 403.
		self::mobile_route(
			'/schedule/slip-pdf',
			'GET',
			'schedule:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::schedule_slip_pdf(
					$request->get_param( 'month' ),
					$request->get_param( 'year' ),
					$request->get_param( 'weekId' ),
					$request->get_param( 'partId' ),
					$request->get_param( 'classroom' ),
					$request->get_param( 'fingerprint' )
				)
			)
		);
		// The numbers on an administrator's Overview and More screens. No new
		// scope: schedule:read is on every administrator's device except a
		// territory-only Group Overseer's, which has session:self. Publishers'
		// devices hold these too, so Mobile::admin_overview() refuses them, and
		// decides per block what the account may have.
		self::mobile_route(
			'/overview/admin',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn() => Controller::run( static fn(): array => Mobile::admin_overview() )
		);
		// undated=1 adds the Date TBD shepherding visits (since plugin 0.1.232;
		// older apps and pages cannot read a visit with no date).
		// compact=1 omits the 5 legacy raw arrays already replaced by overview.
		self::mobile_route(
			'/assignments',
			'GET',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::self_assignments(
					$request->get_param( 'from' ),
					$request->get_param( 'to' ),
					$request->get_param( 'undated' ),
					$request->get_param( 'compact' )
				)
			)
		);
		// Away dates and "can't do this part" notices from the publisher's own
		// phone (since plugin 0.1.177). They reuse `assignments:self`, like
		// /reports: participant clients pin their exact scope set, so a new
		// scope would disconnect existing installs. Mobile acts only for the
		// device's own publisher.
		self::mobile_route(
			'/away-dates',
			'GET',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::away_dates() )
		);
		self::mobile_route(
			'/away-dates',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::add_away_date( Controller::body( $request, array( 'start', 'end', 'days', 'note' ), 4096 ) ),
				201
			)
		);
		self::mobile_route(
			'/away-dates/remove',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::remove_away_date( Controller::body( $request, array( 'key' ), 1024 ) )
			)
		);
		self::mobile_route(
			'/assignment-notices',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::send_assignment_notice( Controller::body( $request, array( 'target', 'reason' ), 4096 ) ),
				201
			)
		);
		self::mobile_route(
			'/assignment-notices/(?P<id>[A-Za-z0-9_-]{1,64})/withdraw',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::withdraw_assignment_notice( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		// An administrator phone marks a notice handled. Every administrator
		// phone holds schedule:read; Mobile checks that its account schedules
		// that kind of part, so no scope is added.
		self::mobile_route(
			'/assignment-notices/(?P<id>[A-Za-z0-9_-]{1,64})/handled',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::handle_assignment_notice( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		// The Requests screen on an administrator phone (since plugin 0.1.188):
		// open notices and those marked handled lately. Gated in Mobile exactly
		// like marking one handled, so no scope is added.
		self::mobile_route(
			'/assignment-notices',
			'GET',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::publisher_requests() )
		);
		// App connections on an administrator phone (since plugin 0.1.188) or
		// web app (since 0.1.345): the
		// devices its account may manage on WordPress's Mobile App page, and
		// Disconnect. Mobile refuses participant devices and checks the account
		// as WordPress does; every administrator device holds schedule:read, or
		// session:self when it is territory-only, so no scope is added.
		self::mobile_route(
			'/devices',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::device_connections() )
		);
		self::mobile_route(
			'/devices/(?P<id>[A-Za-z0-9_-]{1,64})/revoke',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array|\WP_Error => Mobile::device_revoke_connection( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		// Monthly reports reuse `assignments:self`: the scope already proves a
		// device belongs to one publisher, and participant clients pin their
		// exact scope set, so a new scope would disconnect existing installs.
		self::mobile_route(
			'/reports',
			'GET',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::self_reports() )
		);
		self::mobile_route(
			'/reports',
			'PUT',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::submit_self_report(
					Controller::body( $request, array( 'participantId', 'month', 'year', 'sharedInMinistry', 'bibleStudies', 'auxiliaryPioneer', 'hours', 'creditHours', 'remarks' ), 8192 )
				)
			)
		);
		// A regular pioneer's own day-by-day hours (since plugin 0.1.240), and
		// an auxiliary pioneer's for their approved months (since plugin
		// 0.1.269). They reuse `assignments:self` like the monthly report: the
		// scope already proves a device belongs to one publisher, and Mobile
		// lets only a current regular or auxiliary pioneer read or write, and
		// only their own log. No new scope: older apps reject refreshed
		// credentials that carry an unknown one. `auxiliary=1` on the read says
		// the client can read the auxiliary answer; without it only a regular
		// pioneer is answered, as before 0.1.269. `totals=1` says the same for
		// the answer without a goal of a special pioneer or field missionary.
		self::mobile_route(
			'/pioneer-hours',
			'GET',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::pioneer_hours(
					$request->get_param( 'serviceYear' ),
					$request->get_param( 'auxiliary' ),
					$request->get_param( 'totals' )
				)
			)
		);
		self::mobile_route(
			'/pioneer-hours/(?P<date>\d{4}-\d{2}-\d{2})',
			'PUT',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_pioneer_hours(
					(string) $request['date'],
					Controller::body( $request, array( 'minutes', 'creditMinutes', 'creditKind', 'note' ), 2048 )
				)
			)
		);
		self::mobile_route(
			'/pioneer-hours/(?P<date>\d{4}-\d{2}-\d{2})',
			'DELETE',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::delete_pioneer_hours( (string) $request['date'] ) )
		);
		self::mobile_route(
			'/pioneer-hours/goal/(?P<period>\d{4}-\d{2})',
			'PUT',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_pioneer_hours_goal(
					(string) $request['period'],
					Controller::body( $request, array( 'goalHours' ), 512 )
				)
			)
		);
		self::mobile_route(
			'/pioneer-hours/carry-forward',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::carry_forward_pioneer_hours(
					Controller::body( $request, array( 'year', 'month', 'separateCredit' ), 1024 )
				)
			)
		);
		// Applications for auxiliary pioneer service (since plugin 0.1.240). A
		// publisher applies and withdraws for themselves under
		// `assignments:self`. The Coordinator, Secretary or Service Overseer
		// answers from an administrator phone: every administrator phone holds
		// schedule:read and Mobile checks the account's exact role, so no scope
		// is added.
		self::mobile_route(
			'/auxiliary-pioneer',
			'GET',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::auxiliary_pioneer() )
		);
		self::mobile_route(
			'/auxiliary-pioneer',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::apply_auxiliary_pioneer( Controller::body( $request, array( 'year', 'month', 'continuous', 'declared' ), 1024 ) ),
				201
			)
		);
		self::mobile_route(
			'/auxiliary-pioneer/(?P<id>[A-Za-z0-9_-]{1,64})/withdraw',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::withdraw_auxiliary_pioneer( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/auxiliary-pioneer/applications',
			'GET',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::auxiliary_pioneer_applications() )
		);
		self::mobile_route(
			'/auxiliary-pioneer/applications/(?P<id>[A-Za-z0-9_-]{1,64})/approve',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::decide_auxiliary_pioneer( (string) $request['id'], true ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/auxiliary-pioneer/applications/(?P<id>[A-Za-z0-9_-]{1,64})/decline',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::decide_auxiliary_pioneer( (string) $request['id'], false ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/territory-cards',
			'GET',
			'territories:cards:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::territory_cards() )
		);
		self::mobile_route(
			'/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			'territories:cards:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::territory_card( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})/preview',
			'GET',
			'territories:cards:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): \WP_REST_Response => Mobile::territory_card_preview( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/territory-cards/(?P<id>[A-Za-z0-9_-]{1,64})/complete',
			'POST',
			'territories:complete',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::complete_territory_card(
					(string) $request['id'],
					Controller::body( $request, array( 'dateCompleted' ), 4096 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/territory-requests',
			'GET',
			'territories:request',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::territory_requests() )
		);
		self::mobile_route(
			'/territory-requests',
			'POST',
			'territories:request',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_territory_request(
					Controller::body( $request, array( 'territoryId', 'groupId', 'note' ), 4096 )
				),
				201
			)
		);
		self::mobile_route(
			'/territory-requests/(?P<id>[A-Za-z0-9_-]{1,64})/approve',
			'POST',
			'territories:manage',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::approve_territory_request(
					(string) $request['id'],
					Controller::body( $request, array( 'assigneeType', 'overseerUserId', 'circuitOverseerName', 'serviceYear', 'dateAssigned' ), 4096 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/territory-requests/(?P<id>[A-Za-z0-9_-]{1,64})/decline',
			'POST',
			'territories:manage',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::decline_territory_request( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		// Territory servant tools (since plugin 0.1.184). Every phone and web app
		// may ask, on the existing schedule:read / session:self scopes: a new
		// scope would erase older apps' pairings. Mobile rechecks the
		// "Territory servant" tick (or the Coordinator's or Service Overseer's
		// territory management) on every request; everyone else gets
		// isTerritoryServant false from the first route and 403
		// territory_servant_required from the rest.
		self::mobile_route(
			'/territory-servant',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::territory_servant_state() )
		);
		// The S-13 Territory Assignment Record as a PDF, as WordPress exports it.
		self::mobile_route(
			'/territory-servant/record',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::territory_servant_record( $request->get_param( 'serviceYear' ) )
			)
		);
		self::mobile_route(
			'/territory-servant/cards/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::territory_servant_card( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/territory-servant/cards/(?P<id>[A-Za-z0-9_-]{1,64})/preview',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): \WP_REST_Response => Mobile::territory_servant_card_preview( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/territory-servant/cards/(?P<id>[A-Za-z0-9_-]{1,64})/issue',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::territory_servant_issue(
					(string) $request['id'],
					Controller::body( $request, array( 'assigneeType', 'circuitOverseerName', 'participantId', 'dateAssigned' ), 4096 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/territory-servant/cards/(?P<id>[A-Za-z0-9_-]{1,64})/return',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::territory_servant_return(
					(string) $request['id'],
					Controller::body( $request, array( 'dateCompleted' ), 4096 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/territory-servant/requests/(?P<id>[A-Za-z0-9_-]{1,64})/approve',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::territory_servant_approve(
					(string) $request['id'],
					Controller::body( $request, array( 'assigneeType', 'circuitOverseerName', 'participantId', 'dateAssigned', 'territoryId' ), 4096 )
				)
			),
			false,
			Controller::id_arg()
		);
		// Decline takes no body, as the manager phone's decline does.
		self::mobile_route(
			'/territory-servant/requests/(?P<id>[A-Za-z0-9_-]{1,64})/decline',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::territory_servant_decline( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		// Participant-scoped personal territory cards (since plugin 0.1.290).
		// Uses existing schedule:read / session:self scopes so paired phones
		// and web apps work without re-pairing; Mobile verifies an active
		// participant and ownership of each open personal card on every call.
		self::mobile_route(
			'/my-territories',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::my_territories() )
		);
		self::mobile_route(
			'/my-territories/requests',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				// The note is optional, and every client sends {} without one.
				static fn(): array => Mobile::my_territory_create_request(
					Controller::body( $request, array( 'note' ), 4096, true )
				),
				201
			)
		);
		self::mobile_route(
			'/my-territories/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::my_territory_card( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/my-territories/(?P<id>[A-Za-z0-9_-]{1,64})/preview',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): \WP_REST_Response => Mobile::my_territory_card_preview( (string) $request['id'] ) ),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/my-territories/(?P<id>[A-Za-z0-9_-]{1,64})/return',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				// The date is optional (today), so {} is a valid body here too.
				static fn(): array => Mobile::my_territory_return(
					(string) $request['id'],
					Controller::body( $request, array( 'dateCompleted' ), 4096, true )
				)
			),
			false,
			Controller::id_arg()
		);
		// Inactive publishers who have not reported are listed only with
		// includeInactive=1 (since plugin 0.1.223, app 0.61.0): older apps
		// show no Inactive label. No new scope on purpose.
		// Since plugin 0.1.226 the three report routes also accept
		// assignments:self, so a group overseer or assistant overseer reads
		// his group's month, shares its PDF and fills in missing reports on
		// his ordinary publisher connection: a new scope would erase older
		// apps' pairings. The field-service scope stays first, so an
		// administrator phone holding it keeps matching it and keeps the
		// clm_manage_field_service recheck. Mobile checks live group
		// leadership on every request; an administrator phone that matched
		// only assignments:self, and a publisher who leads no group, get 403
		// group_leader_required.
		self::mobile_route(
			'/field-service',
			'GET',
			array( 'field-service:read', 'assignments:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::field_service( $request->get_param( 'month' ), $request->get_param( 'year' ), $request->get_param( 'groupId' ), $request->get_param( 'includeInactive' ) )
			)
		);
		// Printable PDF of the same month (one page per group). Existing
		// field-service:read scope on purpose: a new scope would erase older
		// apps' pairings on refresh.
		self::mobile_route(
			'/field-service/report',
			'GET',
			array( 'field-service:read', 'assignments:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::field_service_report_pdf( $request->get_param( 'month' ), $request->get_param( 'year' ), $request->get_param( 'groupId' ) )
			)
		);
		self::mobile_route(
			'/field-service',
			'PUT',
			array( 'field-service:write', 'assignments:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_field_service(
					Controller::body( $request, array( 'month', 'year', 'reports' ), 262144 )
				)
			)
		);
		self::mobile_route(
			'/field-service/remind',
			'POST',
			array( 'field-service:write', 'assignments:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::remind_field_service(
					Controller::body( $request, array( 'month', 'year', 'participantIds' ), 65536 )
				)
			)
		);
		// Meetings for field service (since plugin 0.1.204). The existing
		// field-service scopes on purpose: a new scope would erase older apps'
		// pairings on refresh. Mobile and Field_Service_Meetings recheck
		// clm_manage_field_service and the group on every call. Since plugin
		// 0.1.219 the bundle lists monthly meetings only when asked (monthly=1:
		// apps before 0.59.0 read every arrangement as weekly), a save may
		// carry type, repeat and monthWeek, and the schedule PDF has a route.
		// Since plugin 0.1.334 groups may take turns on a repeating Cart
		// Witnessing meeting, listed only when asked too (groupTurns=1).
		self::mobile_route(
			'/field-service-meetings',
			'GET',
			'field-service:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::field_service_meetings( $request->get_param( 'from' ), $request->get_param( 'to' ), $request->get_param( 'wholeCongregation' ), $request->get_param( 'monthly' ), $request->get_param( 'groupTurns' ) )
			)
		);
		self::mobile_route(
			'/field-service-meetings/arrangements',
			'PUT',
			'field-service:write',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_field_service_meeting_arrangement(
					Controller::body( $request, array( 'id', 'rowVersion', 'groupId', 'weekday', 'startTime', 'locationLabel', 'conductorParticipantId', 'zoomUrl', 'locationNotes', 'conductorRotation', 'rotationStartDate', 'type', 'repeat', 'monthWeek', 'groupTurns', 'groupTurnsStartDate' ), 16384 )
				)
			)
		);
		self::mobile_route(
			'/field-service-meetings/arrangements/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'field-service:write',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::retire_field_service_meeting_arrangement(
					(string) $request['id'],
					Controller::body( $request, array( 'rowVersion' ), 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/field-service-meetings/dates',
			'PUT',
			'field-service:write',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_field_service_meeting_date(
					Controller::body( $request, array( 'overrideId', 'rowVersion', 'arrangementId', 'date', 'status', 'groupId', 'startTime', 'locationLabel', 'conductorParticipantId', 'zoomUrl', 'locationNotes', 'type', 'turnMovesOn', 'turnGroupId' ), 16384 )
				)
			)
		);
		self::mobile_route(
			'/field-service-meetings/dates/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'field-service:write',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::remove_field_service_meeting_date(
					(string) $request['id'],
					Controller::body( $request, array( 'rowVersion', 'turnGroupId' ), 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		// The coming meetings of one to three months as a PDF (since plugin
		// 0.1.219), the one WordPress's Field Service Meetings page downloads.
		// The existing field-service:read scope; Mobile requires an
		// administrator phone whose account holds clm_manage_field_service.
		self::mobile_route(
			'/field-service-meetings/schedule-pdf',
			'GET',
			'field-service:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::field_service_meeting_schedule_pdf( $request->get_param( 'month' ), $request->get_param( 'year' ), $request->get_param( 'months' ) )
			)
		);
		// Shepherding calls (since plugin 0.1.204) under schedule:read or
		// session:self: Mobile allows a Coordinator admin phone or any
		// connected active elder (403 shepherding_forbidden otherwise).
		// Deletion stays Coordinator-only under schedule:read.
		// Calls with no date only with undated=1 (since 0.1.232; older apps
		// cannot read them).
		self::mobile_route(
			'/shepherding-calls',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::shepherding_calls( $request->get_param( 'from' ), $request->get_param( 'to' ), $request->get_param( 'undated' ) )
			)
		);
		// When each publisher was last visited (since 0.1.323), read when that
		// view is opened: the same scopes and checks as the calls, no notes.
		self::mobile_route(
			'/shepherding-calls/overview',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::shepherding_overview() )
		);
		// Skip a publisher who is due there for 12 months, or undo it: the same scopes and checks.
		self::mobile_route(
			'/shepherding-calls/skips/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::skip_shepherding_visit(
					(string) $request['id'],
					Controller::body( $request, array( 'skip', 'skippedUntil' ), 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/shepherding-calls',
			'PUT',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_shepherding_call(
					Controller::body( $request, array( 'id', 'rowVersion', 'visitDate', 'householdParticipantId', 'householdParticipantIds', 'status', 'visitorParticipantIds', 'notes' ), 32768 )
				)
			)
		);
		self::mobile_route(
			'/shepherding-calls/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::delete_shepherding_call(
					(string) $request['id'],
					Controller::body( $request, array( 'rowVersion' ), 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		// Congregation special events & weeks (since plugin 0.1.234) under
		// schedule:read, no new scope: Mobile allows only an administrator
		// phone whose account is a Coordinator (clm_manage_shepherding and
		// clm_manage_meeting_program; 403 special_events_forbidden otherwise).
		$special_event_keys = array(
			'type',
			'label',
			'startDate',
			'endDate',
			'notes',
			'circuitOverseerName',
			'serviceTalkTitle',
			'closingSongNumber',
			'cancelsMidweek',
			'cancelsWeekend',
			// The weekend programme of a circuit visit, since plugin 0.1.325.
			'publicTalkTitle',
			'concludingTalkTitle',
			'weekendClosingSongNumber',
		);
		self::mobile_route(
			'/special-events',
			'GET',
			'schedule:read',
			static fn() => Controller::run( static fn(): array => Mobile::special_events() )
		);
		self::mobile_route(
			'/special-events',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_special_event(
					Controller::body( $request, $special_event_keys, 16384 )
				)
			)
		);
		self::mobile_route(
			'/special-events/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_special_event(
					(string) $request['id'],
					Controller::body( $request, $special_event_keys, 16384 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/special-events/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::delete_special_event( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		// Service Overseer group visits (since plugin 0.1.206) under
		// schedule:read, no new scope: Mobile allows only an administrator
		// phone whose account is an exact Coordinator or Service Overseer
		// holding all active groups (403 group_visits_forbidden).
		self::mobile_route(
			'/group-visits',
			'GET',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::group_visits( $request->get_param( 'from' ), $request->get_param( 'to' ) )
			)
		);
		self::mobile_route(
			'/group-visits',
			'PUT',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_group_visit(
					Controller::body( $request, array( 'id', 'rowVersion', 'groupId', 'startDate', 'endDate', 'status', 'notes' ), 32768 )
				)
			)
		);
		self::mobile_route(
			'/group-visits/generate',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::generate_group_visits(
					Controller::body( $request, array( 'startDate', 'interval', 'count', 'groupIds', 'skipCongregationEvents', 'save' ), 8192 )
				)
			)
		);
		self::mobile_route(
			'/group-visits/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::delete_group_visit(
					(string) $request['id'],
					Controller::body( $request, array( 'rowVersion' ), 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/group-visits/schedule-pdf',
			'GET',
			'schedule:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::group_visits_schedule_pdf( $request->get_param( 'from' ), $request->get_param( 'to' ) )
			)
		);
		// Attendance: Congregation Records administrators (attendance:read / write)
		// and all active elders, and for this week's and last week's counts the
		// approved hall attendants and sound operators (all checked in Mobile).
		// Accepts schedule:read or session:self so existing participant and Group
		// Overseer pairings work without issuing new scopes.
		self::mobile_route(
			'/attendance',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::attendance( $request->get_param( 'month' ), $request->get_param( 'year' ) )
			)
		);
		self::mobile_route(
			'/attendance',
			'PUT',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_attendance(
					Controller::body( $request, array( 'month', 'year', 'meetings' ), 32768 )
				)
			)
		);
		// The Memorial's attendance and partakers, one record a year, apart from
		// the meetings above and for the same people (since schema 1.0.85).
		self::mobile_route(
			'/attendance/memorial',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::memorial_attendance( $request->get_param( 'year' ) )
			)
		);
		self::mobile_route(
			'/attendance/memorial',
			'PUT',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_memorial_attendance(
					Controller::body( $request, array( 'year', 'date', 'inPersonAttendance', 'onlineAttendance', 'partakers', 'expected' ), 4096 )
				)
			)
		);
		// Attendance graphs: a service year's monthly averages and every meeting
		// of the last 12 months, one request per view. Accepts schedule:read or
		// session:self, as for /attendance above.
		self::mobile_route(
			'/attendance/service-year',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::attendance_service_year( $request->get_param( 'serviceYear' ) )
			)
		);
		self::mobile_route(
			'/attendance/recent',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::attendance_recent() )
		);
		self::mobile_route(
			'/participants',
			'GET',
			'participants:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::participants() )
		);
		self::mobile_route(
			'/participants',
			'POST',
			'participants:write',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_participant(
					Controller::body( $request, array( 'firstName', 'lastName', 'groupId', 'gender' ), 4096 )
				),
				201
			)
		);
		self::mobile_route(
			'/participants/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'participants:write',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_participant(
					(string) $request['id'],
					Controller::body( $request, array( 'firstName', 'lastName', 'groupId', 'gender' ), 4096 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/support-roster/candidates',
			'GET',
			'support-roster:candidates',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::support_candidates( $request->get_param( 'weekId' ), $request->get_param( 'role' ) )
			)
		);
		self::mobile_route(
			'/support-roster/assignment-slots',
			'PUT',
			'support-roster:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::swap_support(
					Controller::body( $request, array( 'meetingWeekId', 'role', 'participantId', 'expectedParticipantId' ), 4096 )
				)
			)
		);
		self::mobile_route(
			'/emergency-families',
			'GET',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::emergency_families() )
		);
		// Contacts only: names, relationship and phone numbers, read-only and audited.
		self::mobile_route(
			'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})/contacts',
			'GET',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::emergency_contacts( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-participants',
			'GET',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::emergency_participants() )
		);
		self::mobile_route(
			'/emergency-families',
			'POST',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_emergency_family(
					Controller::body( $request, array( 'groupId', 'name', 'notes', 'members' ), 65536 )
				),
				201
			)
		);
		self::mobile_route(
			'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::emergency_family( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_emergency_family(
					(string) $request['id'],
					Controller::body( $request, array( 'groupId', 'name', 'notes', 'members', 'expectedUpdatedAt' ), 65536 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::delete_emergency_family( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		// The Families tab: members, primary contact and who can send reports,
		// never an emergency record or invitation. Contract: mobile-families-v1.json.
		self::mobile_route(
			'/families',
			'GET',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::list_families() )
		);
		self::mobile_route(
			'/families',
			'POST',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_family(
					Controller::body( $request, array( 'groupId', 'name', 'notes', 'members' ), 65536 )
				),
				201
			)
		);
		self::mobile_route(
			'/families/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::get_family( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/families/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_family(
					(string) $request['id'],
					Controller::body( $request, array( 'groupId', 'name', 'notes', 'members', 'expectedUpdatedAt' ), 65536 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/families/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::delete_emergency_family( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})/record',
			'PUT',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::upsert_emergency_record(
					(string) $request['id'],
					Controller::body( $request, array( 'payload', 'expectedUpdatedAt' ), 131072 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-records/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::reveal_emergency_record( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-records/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::delete_emergency_record( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-families/(?P<id>[A-Za-z0-9_-]{1,64})/invites',
			'POST',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::issue_emergency_invite(
					(string) $request['id'],
					Controller::body( $request, array( 'label', 'expiresAt', 'maxUses' ), 16384 )
				),
				201
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-invites/(?P<id>[A-Za-z0-9_-]{1,64})/revoke',
			'POST',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::revoke_emergency_invite( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-deletion-requests',
			'GET',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::emergency_deletion_requests() )
		);
		self::mobile_route(
			'/emergency-deletion-requests/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::reveal_emergency_deletion_request( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/emergency-deletion-requests/(?P<id>[A-Za-z0-9_-]{1,64})/resolve',
			'POST',
			'emergency:read',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::resolve_emergency_deletion_request(
					(string) $request['id'],
					Controller::body( $request, array( 'deleteRecord' ), 4096 )
				)
			),
			false,
			Controller::id_arg()
		);
		// The household emergency record for the device's own publisher: only the
		// family's primary contact (or a member ticked to report for the family)
		// sees or changes it. Contract: mobile-self-emergency-info-v1.json.
		self::mobile_route(
			'/self-emergency-info',
			'GET',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run( static fn(): array => Mobile::self_emergency_info() )
		);
		self::mobile_route(
			'/self-emergency-info',
			'PUT',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::submit_self_emergency_info(
					Controller::body(
						$request,
						array( 'contactName', 'contactPhone', 'contactEmail', 'currentAddress', 'emergencyContactName', 'emergencyContactRelationship', 'emergencyContactPhone', 'emergencyContactEmail', 'emergencyAddress', 'additionalNotes', 'expectedUpdatedAt' ),
						16384
					)
				)
			)
		);
		self::mobile_route(
			'/self-emergency-info/confirm',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::confirm_self_emergency_info(
					Controller::body( $request, array( 'expectedUpdatedAt' ), 256 )
				)
			)
		);
		self::mobile_route(
			'/parts/(?P<id>[A-Za-z0-9_-]{1,64})/candidates',
			'GET',
			'schedule:candidates',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => array(
					'candidates' => Mobile::candidates(
						(string) $request['id'],
						(string) $request->get_param( 'role' ),
						null === $request->get_param( 'includeSameWeekConflicts' )
							? false
							: Input::boolean( $request->get_param( 'includeSameWeekConflicts' ), 'includeSameWeekConflicts' ),
						null === $request->get_param( 'classroom' ) ? null : (string) $request->get_param( 'classroom' )
					),
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/assignment-slots',
			'PUT',
			'schedule:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static function () use ( $request ): array {
					$receipt    = null;
					$assignment = Mobile::swap(
						Controller::body( $request, array( 'meetingPartId', 'role', 'classroom', 'participantId', 'expectedAssignmentId', 'expectedParticipantId', 'allowSameWeekConflict', 'sameWeekConflictToken' ), 4096 ),
						$receipt
					);
					return array(
						'assignment' => $assignment,
						'undo'       => $receipt,
					);
				}
			)
		);
		// Saved versions behind each swap scope. A restore from the app keeps
		// every WordPress guard except the browser cookie, which the signed
		// administrator request replaces.
		self::mobile_route(
			'/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions',
			'GET',
			'schedule:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::week_revisions( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore',
			'POST',
			'schedule:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::restore_week_revision(
					(string) $request['id'],
					(string) $request['revision_id'],
					Controller::body( $request, array( 'expectedToken' ), 2048 )
				)
			),
			false,
			Controller::id_arg() + Controller::id_arg( 'revision_id' )
		);
		self::mobile_route(
			'/service-schedule/revisions',
			'GET',
			'service-schedule:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::service_revisions( $request->get_param( 'month' ), $request->get_param( 'year' ) )
			)
		);
		self::mobile_route(
			'/service-schedule/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore',
			'POST',
			'service-schedule:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::restore_service_revision(
					(string) $request['revision_id'],
					Controller::body( $request, array( 'expectedToken' ), 2048 )
				)
			),
			false,
			Controller::id_arg( 'revision_id' )
		);
		self::mobile_route(
			'/support-roster/revisions',
			'GET',
			'support-roster:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::support_revisions( $request->get_param( 'month' ), $request->get_param( 'year' ) )
			)
		);
		self::mobile_route(
			'/support-roster/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore',
			'POST',
			'support-roster:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::restore_support_revision(
					(string) $request['revision_id'],
					Controller::body( $request, array( 'expectedToken' ), 2048 )
				)
			),
			false,
			Controller::id_arg( 'revision_id' )
		);
		self::mobile_route(
			'/service-schedule/candidates',
			'GET',
			'service-schedule:candidates',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => array(
					'candidates' => Mobile::service_candidates( (string) $request->get_param( 'kind' ), $request->get_param( 'date' ) ),
				)
			)
		);
		self::mobile_route(
			'/service-schedule/assignment-slots',
			'PUT',
			'service-schedule:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::swap_service(
					Controller::body( $request, array( 'kind', 'date', 'groupId', 'participantId', 'expectedVersion', 'expectedToken', 'clear' ), 4096 )
				)
			)
		);
		// Who may give, chair and read at a talk added on one date.
		self::mobile_route(
			'/public-talks/speakers',
			'GET',
			'public-talks:candidates',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::public_talk_people_for_date( $request->get_param( 'date' ), $request->get_param( 'talkId' ) )
			)
		);
		// Who conducts the Watchtower study on one weekend (since plugin
		// 0.1.325), under the scopes of the other weekend parts.
		self::mobile_route(
			'/public-talks/conductor-candidates',
			'GET',
			'public-talks:candidates',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::watchtower_conductor_candidates( $request->get_param( 'date' ) )
			)
		);
		self::mobile_route(
			'/public-talks/conductor',
			'PUT',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => array(
					'conductor' => Mobile::choose_watchtower_conductor(
						Controller::body( $request, array( 'date', 'participantId', 'expectedVersion' ), 1024 )
					),
				)
			)
		);
		// The talk schedule PDF for one to three months, as WordPress exports it
		// (since plugin 0.1.182). Existing public-talks:swap scope on purpose: a
		// new scope would erase older apps' pairings on refresh.
		self::mobile_route(
			'/public-talks/schedule-pdf',
			'GET',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::public_talk_schedule_pdf( $request->get_param( 'month' ), $request->get_param( 'year' ), $request->get_param( 'months' ) )
			)
		);
		self::mobile_route(
			'/public-talks/(?P<id>[A-Za-z0-9_-]{1,64})/candidates',
			'GET',
			'public-talks:candidates',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => array(
					'candidates' => Mobile::public_talk_candidates( (string) $request['id'], (string) $request->get_param( 'role' ) ),
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/public-talks/(?P<id>[A-Za-z0-9_-]{1,64})/assignment-slot',
			'PUT',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => array(
					'assignment' => Mobile::swap_public_talk(
						(string) $request['id'],
						Controller::body( $request, array( 'role', 'participantId', 'expectedVersion' ), 4096 )
					),
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/public-talks/(?P<id>[A-Za-z0-9_-]{1,64})/hospitality',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => array(
					'hospitality' => Mobile::public_talk_hospitality(
						(string) $request['id'],
						Controller::body( $request, array( 'offer' ), 1024 )
					),
				)
			),
			false,
			Controller::id_arg()
		);
		// Add a talk from an administrator phone that manages public talks.
		self::mobile_route(
			'/public-talks',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => array(
					'talk' => Mobile::create_public_talk( Controller::body( $request, array( ...Mobile::PUBLIC_TALK_CREATE_KEYS, ...Mobile::PUBLIC_TALK_LIVESTREAM_KEYS ), 4096 ) ),
				),
				201
			)
		);
		self::mobile_route(
			'/public-talks/(?P<id>[A-Za-z0-9_-]{1,64})/details',
			'PUT',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => array(
					'talk' => Mobile::update_public_talk_details(
						(string) $request['id'],
						Controller::body( $request, array( ...Mobile::PUBLIC_TALK_DETAIL_KEYS, ...Mobile::PUBLIC_TALK_LIVESTREAM_KEYS ), 4096 )
					),
				)
			),
			false,
			Controller::id_arg()
		);
		// Delete a talk, as WordPress's Delete does (since app 0.26.0).
		self::mobile_route(
			'/public-talks/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::delete_public_talk(
					(string) $request['id'],
					Controller::body( $request, Mobile::PUBLIC_TALK_DELETE_KEYS, 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/public-talk-programme',
			'GET',
			'public-talks:swap',
			static fn() => Controller::run( static fn(): array => Mobile::public_talk_programme() )
		);
		self::mobile_route(
			'/public-talk-outlines',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_public_talk_outline( Controller::body( $request, array( 'number', 'title' ), 4096 ) ),
				201
			)
		);
		self::mobile_route(
			'/public-talk-outlines/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_public_talk_outline( (string) $request['id'], Controller::body( $request, array( 'number', 'title', 'active' ), 4096 ) )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/public-talk-speakers/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::save_public_talk_speaker( (string) $request['id'], Controller::body( $request, array( 'approved', 'outlineIds' ), 16384 ) )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/public-talk-visiting-speakers',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_visiting_speaker( Controller::body( $request, array( 'name', 'congregation', 'contact', 'outlineIds' ), 16384 ) ),
				201
			)
		);
		self::mobile_route(
			'/public-talk-visiting-speakers/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_visiting_speaker( (string) $request['id'], Controller::body( $request, array( 'name', 'congregation', 'contact', 'active', 'outlineIds' ), 16384 ) )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/public-talk-away/schedule-pdf',
			'GET',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::away_talk_schedule_pdf( $request->get_param( 'from' ), $request->get_param( 'to' ) )
			)
		);
		self::mobile_route(
			'/public-talk-away',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_away_talk( Controller::body( $request, array( 'date', 'participantId', 'outlineId', 'customOutline', 'customTitle', 'title', 'destination', 'notes' ), 8192 ) ),
				201
			)
		);
		self::mobile_route(
			'/public-talk-away/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_away_talk( (string) $request['id'], Controller::body( $request, array( 'date', 'participantId', 'outlineId', 'customOutline', 'customTitle', 'title', 'destination', 'notes', 'expectedVersion' ), 8192 ) )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/public-talk-away/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::delete_away_talk( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/public-talk-auto-fill/preview',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::preview_public_talk_autofill( Controller::body( $request, array( 'from', 'weeks', 'repeatWeeks', 'replaceUnlocked' ), 4096 ) )
			)
		);
		self::mobile_route(
			'/public-talk-auto-fill/apply',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::apply_public_talk_autofill( Controller::body( $request, array( 'from', 'weeks', 'repeatWeeks', 'replaceUnlocked', 'proposals' ), 65536 ) )
			)
		);
		self::mobile_route(
			'/public-talk-import',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::import_public_talks( Controller::body( $request, array( 'csv', 'mode', 'conflictPolicy' ), 262144 ) )
			)
		);
		self::mobile_route(
			'/public-talk-outline-suggestions/setting',
			'PUT',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::set_outline_suggestions_enabled( Controller::body( $request, array( 'enabled' ), 1024 ) )
			)
		);
		self::mobile_route(
			'/public-talk-outline-suggestions/(?P<id>[A-Za-z0-9_-]{1,64})/review',
			'POST',
			'public-talks:swap',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::review_outline_suggestion( (string) $request['id'], Controller::body( $request, array( 'decision' ), 1024 ) )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/my-public-talk-outlines',
			'GET',
			'assignments:self',
			static fn() => Controller::run( static fn(): array => Mobile::own_public_talk_outlines() )
		);
		self::mobile_route(
			'/my-public-talk-outlines',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::submit_own_public_talk_outlines( Controller::body( $request, array( 'outlineIds' ), 16384 ) )
			)
		);
		// Privacy-minimized Web Push subscriptions and generic reminders (iOS 16.4+ Home Screen PWA & desktop).
		self::mobile_route(
			'/web-push/subscription',
			'GET',
			array( 'schedule:read', 'session:self' ),
			static fn(): \WP_REST_Response|\WP_Error => Controller::run( static fn(): array => Mobile::web_push_status() )
		);
		self::mobile_route(
			'/web-push/subscription',
			'PUT',
			array( 'schedule:read', 'session:self' ),
			static fn( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error => Controller::run(
				static fn(): array => Mobile::save_web_push_subscription(
					Controller::body( $request, array( 'endpoint', 'keys', 'notifyMessages', 'notifyAssignments', 'notifyInbox', 'notifyReports' ), 4096 )
				)
			)
		);
		self::mobile_route(
			'/web-push/subscription',
			'DELETE',
			array( 'schedule:read', 'session:self' ),
			static fn(): \WP_REST_Response|\WP_Error => Controller::run(
				static function (): array {
					Mobile::delete_web_push_subscription();
					return array( 'deleted' => true );
				}
			)
		);
		self::mobile_route(
			'/web-push/test',
			'POST',
			array( 'schedule:read', 'session:self' ),
			static fn(): \WP_REST_Response|\WP_Error => Controller::run( static fn(): array => Mobile::send_test_web_push() )
		);
		// Public witnessing (since plugin 0.1.308): the shifts an approved
		// publisher may book, and booking and cancelling their own place.
		self::mobile_route(
			'/public-witnessing',
			'GET',
			array( 'assignments:self', 'session:self' ),
			static fn(): \WP_REST_Response|\WP_Error => Controller::run( static fn(): array => Mobile::public_witnessing() )
		);
		self::mobile_route(
			'/public-witnessing/shifts/(?P<id>[A-Za-z0-9_-]{1,64})/book',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::book_public_witnessing(
					(string) $request['id'],
					Controller::body( $request, array( 'date', 'awayConfirmed' ), 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/public-witnessing/shifts/(?P<id>[A-Za-z0-9_-]{1,64})/cancel',
			'POST',
			'assignments:self',
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::cancel_public_witnessing(
					(string) $request['id'],
					Controller::body( $request, array( 'date' ), 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		// Maintenance task cards: KHC/Assistant manage in-app (no WP login needed);
		// main assignees and helpers tick checklists, request help, complete, and view PDFs.
		$maintenance_scopes = array( 'assignments:self', 'schedule:read', 'session:self' );
		self::mobile_route(
			'/maintenance',
			'GET',
			$maintenance_scopes,
			static fn(): \WP_REST_Response|\WP_Error => Controller::run( static fn(): array => Mobile::maintenance_overview() )
		);
		self::mobile_route(
			'/maintenance/candidates',
			'GET',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::maintenance_candidates( $request->get_param( 'assignmentId' ) )
			)
		);
		self::mobile_route(
			'/maintenance/assignments',
			'POST',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_maintenance_assignment(
					Controller::body( $request, array( 'cardId', 'mainAssigneeId', 'congregationId', 'helperIds', 'dueDate', 'scheduledMonth', 'instructionsNote' ), 8192 )
				),
				201
			)
		);
		self::mobile_route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_maintenance_assignment(
					(string) $request['id'],
					Controller::body( $request, array( 'mainAssigneeId', 'congregationId', 'helperIds', 'dueDate', 'scheduledMonth', 'instructionsNote', 'rowVersion' ), 8192 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/checklist',
			'POST',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::update_maintenance_checklist(
					(string) $request['id'],
					Controller::body( $request, array( 'itemId', 'status' ), 2048 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/complete',
			'POST',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::complete_maintenance_assignment(
					(string) $request['id'],
					Controller::body( $request, array( 'completedDate', 'durationMinutes', 'volunteerCount', 'repairNotes', 'rowVersion' ), 16384 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/record',
			'POST',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::record_maintenance_assignment( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/cancel',
			'POST',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::cancel_maintenance_assignment(
					(string) $request['id'],
					Controller::optional_body( $request, array( 'rowVersion' ), 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/helper-requests',
			'POST',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::create_maintenance_helper_request(
					(string) $request['id'],
					Controller::body( $request, array( 'requestedParticipantIds', 'note' ), 4096 )
				),
				201
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/helper-requests/(?P<id>[A-Za-z0-9_-]{1,64})/handle',
			'POST',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::handle_maintenance_helper_request(
					(string) $request['id'],
					Controller::body( $request, array( 'decision', 'addHelperIds' ), 4096 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/pdf',
			'GET',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::maintenance_assignment_pdf( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/cards/(?P<id>[A-Za-z0-9_-]{1,64})/skip-month',
			'POST',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): array => Mobile::skip_maintenance_month(
					(string) $request['id'],
					Controller::body( $request, array( 'month', 'rowVersion' ), 1024 )
				)
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/cards/(?P<id>[A-Za-z0-9_-]{1,64})/pdf',
			'GET',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::maintenance_card_pdf( (string) $request['id'] )
			),
			false,
			Controller::id_arg()
		);
		self::mobile_route(
			'/maintenance/yearly-schedule/pdf',
			'GET',
			$maintenance_scopes,
			static fn( \WP_REST_Request $request ) => Controller::run(
				static fn(): \WP_REST_Response => Mobile::maintenance_yearly_schedule_pdf( $request->get_param( 'year' ) )
			)
		);
		// phpcs:enable Generic.CodeAnalysis.UnusedFunctionParameter.Found
	}

	/**
	 * Register one signed mobile route.
	 *
	 * @param string              $path     Route path.
	 * @param string              $methods  Accepted HTTP method.
	 * @param string|list<string> $scope    Required mobile scope or allowed set.
	 * @param callable            $callback REST callback.
	 * @param bool                $refresh  Whether the refresh token authenticates the route.
	 * @param array<string,mixed> $args     REST argument schema.
	 */
	private static function mobile_route( string $path, string $methods, string|array $scope, callable $callback, bool $refresh = false, array $args = array() ): void {
		register_rest_route(
			self::MOBILE_NS,
			$path,
			array(
				'methods'             => $methods,
				'permission_callback' => Mobile::permission( $scope, $refresh ),
				'callback'            => $callback,
				'args'                => $args,
			)
		);
	}
}
